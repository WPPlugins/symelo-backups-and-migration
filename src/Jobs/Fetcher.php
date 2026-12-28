<?php
/**
 * Copies backup files from a destination to this server.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Backups\Catalog;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable download of a backup's manifest and data files, each checked
 * against the size and SHA-256 checksum in the manifest. Files that are
 * already there and intact are not downloaded again.
 */
final class Fetcher {

	/**
	 * Hashing speed assumed when deciding whether a file still fits in the slice.
	 */
	const HASH_SPEED = 157286400;

	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Download a backup's manifest into $path.
	 *
	 * @param Context              $context     Context.
	 * @param string               $destination Destination ID.
	 * @param string               $id          Backup ID.
	 * @param string               $path        Local file.
	 * @param array<string, mixed> $state       State ([] at first).
	 * @return array<string, mixed> State; 'done' => true when the file is there.
	 * @throws JobException When the destination is unusable or the download fails.
	 */
	public function manifest( Context $context, string $destination, string $id, string $path, array $state ): array {
		list( $type, $config ) = $this->destination( $destination );
		$remote                = $this->plugin->destinations()->remote_name( $id, 'manifest.json', $this->plugin->backups()->catalog()->site_key_of( $id, $destination ) );

		while ( empty( $state['done'] ) ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return $state;
			}
			try {
				$state = Transfer::download( $type, $config, $remote, $path, -1, $state, $context->deadline() );
			} catch ( \Throwable $e ) {
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: 1: backup ID, 2: destination name, 3: error message */
							__( 'The description (manifest) of backup %1$s could not be downloaded from %2$s: %3$s', 'symelo-backups-and-migration' ),
							$id,
							$config->label(),
							Message::of( $e )
						)
					)
				);
			}
			$context->worked();
			if ( empty( $state['done'] ) && Transfer::retry_at( $state ) > microtime( true ) ) {
				$context->delay_until( Transfer::retry_at( $state ) );
				return $state;
			}
		}
		return $state;
	}

	/**
	 * Download and check files.
	 *
	 * @param Context                                       $context     Context.
	 * @param string                                        $destination Destination ID.
	 * @param string                                        $id          Backup ID.
	 * @param array<string, array{size: int, sha256: string}> $files     name => expected size and checksum.
	 * @param string                                        $dir         Local folder.
	 * @param array<string, mixed>                          $state       State ([] at first).
	 * @return array<string, mixed> State; 'done' => true when every file is there and intact.
	 * @throws JobException When a download fails or a file is damaged.
	 */
	public function files( Context $context, string $destination, string $id, array $files, string $dir, array $state ): array {
		list( $type, $config ) = $this->destination( $destination );
		$manager               = $this->plugin->destinations();
		$site_key              = $this->plugin->backups()->catalog()->site_key_of( $id, $destination );

		$state += array(
			'queue'      => array_keys( $files ),
			'transfer'   => array(),
			'downloaded' => false,
			'done'       => false,
			'bytes'      => 0,
		);
		if ( ! Fs::mkdir( $dir ) ) {
			throw new JobException( esc_html__( 'A folder for the downloaded backup could not be created. Check the free disk space and permissions.', 'symelo-backups-and-migration' ) );
		}

		while ( $state['queue'] ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return $state;
			}
			$name     = (string) $state['queue'][0];
			$expected = $files[ $name ] ?? array(
				'size'   => -1,
				'sha256' => '',
			);
			$local    = $dir . '/' . $name;

			// Downloaded: check it (now, or at the start of the next slice).
			if ( ! empty( $state['downloaded'] ) ) {
				if ( ! $this->hash_fits( $context, $local ) ) {
					return $state;
				}
				if ( ! self::intact( $local, $expected ) ) {
					Fs::delete( $local );
					throw new JobException(
						esc_html(
							sprintf(
								/* translators: 1: file name, 2: destination name */
								__( 'The file %1$s on %2$s is damaged (its checksum doesn\'t match). This backup can\'t be used from there.', 'symelo-backups-and-migration' ),
								$name,
								$config->label()
							)
						)
					);
				}
				$context->worked();
				$state['bytes'] += max( 0, (int) $expected['size'] );
				$this->next_file( $state );
				continue;
			}

			// Already there and intact from an earlier attempt?
			if ( ! $state['transfer'] && is_file( $local ) ) {
				if ( Fs::size( $local ) === (int) $expected['size'] ) {
					if ( ! $this->hash_fits( $context, $local ) ) {
						return $state;
					}
					if ( self::intact( $local, $expected ) ) {
						$context->worked();
						$this->next_file( $state );
						continue;
					}
				}
				Fs::delete( $local );
			}

			$context->progress(
				(float) ( $context->job()['progress']['percent'] ?? 0 ),
				'fetch',
				sprintf(
					/* translators: 1: file name, 2: destination name */
					__( 'Downloading %1$s from %2$s', 'symelo-backups-and-migration' ),
					$name,
					$config->label()
				)
			);

			try {
				$state['transfer'] = Transfer::download( $type, $config, $manager->remote_name( $id, $name, $site_key ), $local, (int) $expected['size'], (array) $state['transfer'], $context->deadline() );
			} catch ( \Throwable $e ) {
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: 1: file name, 2: destination name, 3: error message */
							__( 'Downloading %1$s from %2$s failed: %3$s', 'symelo-backups-and-migration' ),
							$name,
							$config->label(),
							Message::of( $e )
						)
					)
				);
			}
			$context->worked();
			if ( ! empty( $state['transfer']['done'] ) ) {
				$state['downloaded'] = true;
			} elseif ( Transfer::retry_at( $state['transfer'] ) > microtime( true ) ) {
				$context->log( sprintf( 'Download from %1$s will be retried: %2$s', $config->label(), Transfer::last_error( $state['transfer'] ) ), 'warning' );
				$context->delay_until( Transfer::retry_at( $state['transfer'] ) );
				return $state;
			}
		}

		$state['done'] = true;
		return $state;
	}

	/**
	 * Whether a file matches its expected size and checksum.
	 *
	 * @param string                             $path     File.
	 * @param array{size: int, sha256: string} $expected Expected values.
	 */
	public static function intact( string $path, array $expected ): bool {
		if ( (int) $expected['size'] >= 0 && Fs::size( $path ) !== (int) $expected['size'] ) {
			return false;
		}
		if ( '' === (string) $expected['sha256'] ) {
			return true;
		}
		return hash_equals( strtolower( (string) $expected['sha256'] ), (string) hash_file( 'sha256', $path ) );
	}

	/**
	 * Whether hashing a file fits in the rest of this slice (always true at
	 * the start of a slice).
	 *
	 * @param Context $context Context.
	 * @param string  $path    File.
	 */
	public function hash_fits( Context $context, string $path ): bool {
		return ! $context->has_worked() || $context->time_left() > 1 + Fs::size( $path ) / self::HASH_SPEED;
	}

	/**
	 * Expected sizes and checksums of the files a manifest lists.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param string[]             $only     Limit to these names ([] = all).
	 * @return array<string, array{size: int, sha256: string}>
	 */
	public static function expected( array $manifest, array $only = array() ): array {
		$info = Catalog::file_info( $manifest );
		return $only ? array_intersect_key( $info, array_flip( $only ) ) : $info;
	}

	/**
	 * Move on to the next file.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function next_file( array &$state ): void {
		array_shift( $state['queue'] );
		$state['transfer']   = array();
		$state['downloaded'] = false;
	}

	/**
	 * Destination type and config.
	 *
	 * @param string $destination Destination ID.
	 * @return array{0: \Symelo\Backups\Destinations\DestinationInterface, 1: \Symelo\Backups\Destinations\DestinationConfig}
	 * @throws JobException When the destination can't be used.
	 */
	private function destination( string $destination ): array {
		$manager = $this->plugin->destinations();
		$config  = $manager->get( $destination );
		$type    = null === $config ? null : $manager->type_of( $config );
		if ( null === $config || null === $type || ! $type->is_available() ) {
			throw new JobException(
				esc_html(
					sprintf(
						/* translators: %s: destination ID */
						__( 'The destination "%s" isn\'t available, so the backup can\'t be downloaded from it.', 'symelo-backups-and-migration' ),
						$destination
					)
				)
			);
		}
		if ( empty( $type->capabilities()['download'] ) ) {
			throw new JobException(
				esc_html(
					sprintf(
						/* translators: %s: destination name */
						__( '%s can\'t send files back to this server. Download the backup files there and upload them in the Migration tab instead.', 'symelo-backups-and-migration' ),
						$config->label()
					)
				)
			);
		}
		return array( $type, $config );
	}
}
