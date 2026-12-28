<?php
/**
 * The job that lists the backups on destinations.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Backups\Catalog;
use Symelo\Backups\Destinations\DestinationManager;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Lists this site's folder on every destination that can list files,
 * downloads manifests it hasn't seen yet, and stores the result in the
 * remote index (Catalog::REMOTE_OPTION). A destination that fails keeps its
 * previous listing, with the error recorded.
 *
 * Option site_key: list another site folder instead (e.g. this site's old
 * address after a domain change). Its backups are added to what is known
 * about the destination, each with the folder it was found in (site_key),
 * so they can be downloaded from there; backups of other folders stay.
 */
final class RefreshJob implements HandlerInterface {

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
	 * Work until the slice ends.
	 *
	 * @param Context $context Job context.
	 */
	public function run( Context $context ): bool {
		$manager  = $this->plugin->destinations();
		$catalog  = $this->plugin->backups()->catalog();
		$site_key = (string) $context->option( 'site_key', '' );
		if ( '' !== $site_key && ! DestinationManager::is_site_key( $site_key ) ) {
			throw new JobException( esc_html__( 'The site folder name isn\'t valid.', 'symelo-backups-and-migration' ) );
		}
		$folder = '' !== $site_key ? $site_key : $manager->site_key();

		$destinations = $context->get( 'destinations' );
		if ( ! is_array( $destinations ) ) {
			$destinations = array();
			foreach ( $manager->all() as $id => $config ) {
				$type = $manager->type_of( $config );
				if ( 'local' !== $id && $config->enabled() && null !== $type && $type->is_available() && ! empty( $type->capabilities()['list'] ) ) {
					$destinations[] = (string) $id;
				}
			}
			$context->set( 'destinations', $destinations );
			$context->set( 'index', 0 );
		}

		$total = count( $destinations );
		while ( (int) $context->get( 'index', 0 ) < $total ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}
			$position    = (int) $context->get( 'index', 0 );
			$destination = (string) $destinations[ $position ];
			$config      = $manager->get( $destination );
			$type        = null === $config ? null : $manager->type_of( $config );
			if ( null === $config || null === $type ) {
				$context->set( 'index', $position + 1 );
				continue;
			}

			$context->progress(
				100 * $position / max( 1, $total ),
				'refresh',
				sprintf(
					/* translators: %s: destination name */
					__( 'Checking the backups on %s', 'symelo-backups-and-migration' ),
					$config->label()
				)
			);

			$work_file = $context->tmp( 'refresh-' . $position . '.json' );
			$work      = Fs::read_json( $work_file );

			if ( empty( $work['listed'] ) ) {
				$work = $this->list_destination( $context, $catalog, $type, $config, $destination, $folder );
				$context->worked();
				if ( null === $work ) {
					$context->set( 'index', $position + 1 );
					continue;
				}
				Fs::write_json( $work_file, $work );
			}

			// Manifests not seen before.
			while ( $work['pending'] ) {
				if ( $context->has_worked() && $context->should_stop() ) {
					Fs::write_json( $work_file, $work );
					return false;
				}
				$id   = (string) $work['pending'][0];
				$path = $context->tmp( 'manifest-' . $id . '.json' );
				try {
					$download = Transfer::download( $type, $config, $manager->remote_name( $id, 'manifest.json', $site_key ), $path, -1, (array) $context->get( 'download', array() ), $context->deadline() );
				} catch ( \Throwable $e ) {
					$context->log( sprintf( 'The manifest of %1$s on %2$s could not be read: %3$s', $id, $config->label(), Message::of( $e ) ), 'warning' );
					array_shift( $work['pending'] );
					$context->set( 'download', array() );
					continue;
				}
				$context->worked();
				if ( empty( $download['done'] ) ) {
					$context->set( 'download', $download );
					if ( Transfer::retry_at( $download ) > microtime( true ) ) {
						$context->delay_until( Transfer::retry_at( $download ) );
						Fs::write_json( $work_file, $work );
						return false;
					}
					continue;
				}

				$manifest = Catalog::read_manifest( $path );
				Fs::delete( $path );
				if ( null !== $manifest && $manifest['id'] === $id ) {
					$work['entries'][ $id ]['manifest'] = Catalog::slim( $manifest );
					$work['entries'][ $id ]['foreign']  = $catalog->is_foreign( $manifest );
				} else {
					$context->log( sprintf( 'The manifest of %1$s on %2$s is invalid and was ignored.', $id, $config->label() ), 'warning' );
				}
				array_shift( $work['pending'] );
				$context->set( 'download', array() );
			}

			// Complete = manifest there and every file it lists, with the right size.
			foreach ( $work['entries'] as $id => $entry ) {
				$work['entries'][ $id ]['complete'] = self::complete( $entry );
				if ( $work['entries'][ $id ]['complete'] ) {
					// Nothing of it was deleted: an ordinary backup again.
					unset( $work['entries'][ $id ]['delete'] );
				}
			}
			$previous = (array) ( $catalog->remote()[ $destination ]['backups'] ?? array() );
			$catalog->set_remote_destination(
				$destination,
				array(
					'updated' => time(),
					'error'   => '',
					'backups' => self::merge( $previous, $work['entries'], $folder, $manager->site_key() ),
				)
			);
			$context->log( sprintf( '%1$s: %2$d backups found in the folder %3$s.', $config->label(), count( $work['entries'] ), $folder ) );
			Fs::delete( $work_file );
			$context->set( 'index', $position + 1 );
			$context->checkpoint();
		}

		$catalog->invalidate();
		$context->result(
			array(
				'destinations' => $total,
				'site_key'     => $folder,
			)
		);
		$context->progress( 100, 'done', __( 'Backup list updated', 'symelo-backups-and-migration' ) );
		return true;
	}

	/**
	 * Nothing to clean up (the scratch folder goes with the job).
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void {
	}

	/**
	 * List a destination and work out which manifests are new.
	 *
	 * @param Context                                           $context     Context.
	 * @param Catalog                                           $catalog     Catalog.
	 * @param \Symelo\Backups\Destinations\DestinationInterface $type        Type.
	 * @param \Symelo\Backups\Destinations\DestinationConfig    $config      Destination.
	 * @param string                                            $destination Destination ID.
	 * @param string                                            $folder      Site folder to list.
	 * @return array<string, mixed>|null Work data, or null when listing failed.
	 */
	private function list_destination( Context $context, Catalog $catalog, $type, $config, string $destination, string $folder ): ?array {
		$current = $this->plugin->destinations()->site_key();
		try {
			$listing = $type->list_files( $config, $folder . '/' );
		} catch ( \Throwable $e ) {
			$listing = new \WP_Error( 'symelo_backups_list', Message::of( $e ) );
		}

		$previous = (array) ( $catalog->remote()[ $destination ] ?? array() );
		if ( is_wp_error( $listing ) || ! is_array( $listing ) ) {
			$message = is_wp_error( $listing ) ? $listing->get_error_message() : __( 'The destination returned an invalid file list.', 'symelo-backups-and-migration' );
			$context->warn(
				sprintf(
					/* translators: 1: destination name, 2: error message */
					__( 'The backups on %1$s could not be listed: %2$s', 'symelo-backups-and-migration' ),
					$config->label(),
					$message
				)
			);
			$catalog->set_remote_destination(
				$destination,
				array(
					'updated' => (int) ( $previous['updated'] ?? 0 ),
					'error'   => $message,
					'backups' => (array) ( $previous['backups'] ?? array() ),
				)
			);
			return null;
		}

		$entries = array();
		foreach ( Catalog::files_by_backup( $listing ) as $id => $files ) {
			$entries[ $id ] = array(
				'complete' => false,
				'files'    => $files,
				'manifest' => null,
				'foreign'  => false,
				'site_key' => $folder,
			);
		}

		// Reuse manifests we already know (same size); download the others.
		$known   = (array) ( $previous['backups'] ?? array() );
		$pending = array();
		foreach ( $entries as $id => $entry ) {
			$old = $known[ $id ] ?? null;
			if ( is_array( $old ) && ! empty( $old['delete'] ) && self::folder_of( $old, $current ) === $folder ) {
				// Leftovers of an unfinished deletion: seen again, so worth new attempts.
				$entries[ $id ]['delete'] = array(
					'tries' => 0,
					'last'  => 0,
				);
			}
			if ( ! isset( $entry['files']['manifest.json'] ) ) {
				continue;
			}
			if ( is_array( $old ) && self::folder_of( $old, $current ) === $folder && ! empty( $old['manifest'] ) && ( $old['files']['manifest.json'] ?? -1 ) === $entry['files']['manifest.json'] ) {
				$entries[ $id ]['manifest'] = $old['manifest'];
				$entries[ $id ]['foreign']  = ! empty( $old['foreign'] );
			} else {
				$pending[] = (string) $id;
			}
		}

		return array(
			'listed'  => true,
			'entries' => $entries,
			'pending' => $pending,
		);
	}

	/**
	 * The destination's known backups after listing one folder: those of
	 * other folders stay, the listed folder's are replaced. A backup that
	 * is in this site's own folder too keeps that copy.
	 *
	 * @param array<string, array<string, mixed>> $previous Known backups of the destination.
	 * @param array<string, array<string, mixed>> $found    Backups found in the folder.
	 * @param string                              $folder   Folder that was listed.
	 * @param string                              $current  This site's folder.
	 * @return array<string, array<string, mixed>>
	 */
	private static function merge( array $previous, array $found, string $folder, string $current ): array {
		$merged = array();
		foreach ( $previous as $id => $entry ) {
			if ( is_array( $entry ) && self::folder_of( $entry, $current ) !== $folder ) {
				$merged[ (string) $id ] = $entry;
			}
		}
		foreach ( $found as $id => $entry ) {
			if ( isset( $merged[ (string) $id ] ) && $folder !== $current && self::folder_of( $merged[ (string) $id ], $current ) === $current ) {
				continue;
			}
			$merged[ (string) $id ] = $entry;
		}
		return $merged;
	}

	/**
	 * Folder of a known backup (entries from before folders were recorded
	 * are in this site's folder).
	 *
	 * @param array<string, mixed> $entry   Remote entry.
	 * @param string               $current This site's folder.
	 */
	private static function folder_of( array $entry, string $current ): string {
		$key = (string) ( $entry['site_key'] ?? '' );
		return '' !== $key ? $key : $current;
	}

	/**
	 * Whether a listed backup has its manifest and every file it lists.
	 *
	 * @param array<string, mixed> $entry Entry.
	 */
	private static function complete( array $entry ): bool {
		if ( empty( $entry['manifest'] ) || ! is_array( $entry['manifest'] ) ) {
			return false;
		}
		return Catalog::has_all_files( $entry['manifest'], (array) $entry['files'] );
	}
}
