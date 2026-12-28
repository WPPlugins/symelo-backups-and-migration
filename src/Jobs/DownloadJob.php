<?php
/**
 * The job that copies a backup from a destination to this server.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Backups\Catalog;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads every file of a backup and of the backups it builds on
 * (options: backup_id, source) into backups/{id}/, checks each against its
 * manifest and writes the manifest last, so each becomes a complete local
 * copy (to download in the browser or restore without a destination).
 */
final class DownloadJob implements HandlerInterface {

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
		$id = (string) $context->option( 'backup_id', '' );
		if ( ! Storage::is_backup_id( $id ) ) {
			throw new JobException( esc_html__( 'Backup not found.', 'symelo-backups-and-migration' ) );
		}

		$catalog = $this->plugin->backups()->catalog();
		$catalog->invalidate();

		// The whole chain: an incremental backup needs the ones it builds on.
		$chain = $context->get( 'chain' );
		if ( ! is_array( $chain ) ) {
			$known = $catalog->manifest( $id );
			if ( null === $known ) {
				throw new JobException( esc_html__( 'Backup not found. Refresh the backup list and try again.', 'symelo-backups-and-migration' ) );
			}
			$chain = Catalog::chain_of( $known );
			$context->set( 'chain', $chain );
			$context->set( 'index', 0 );
		}

		$fetcher = new Fetcher( $this->plugin );
		$length  = count( $chain );
		while ( (int) $context->get( 'index', 0 ) < $length ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}
			$position  = (int) $context->get( 'index', 0 );
			$member_id = (string) $chain[ $position ];
			$context->set( 'backup_id', $member_id );

			if ( null === $catalog->local_manifest( $member_id ) ) {
				$finished = $this->copy_backup( $context, $fetcher, $catalog, $member_id, $position, $length );
				if ( ! $finished ) {
					return false;
				}
				$catalog->invalidate();
			}

			$context->set( 'index', $position + 1 );
			$context->set( 'source', '' );
			$context->set( 'manifest', array() );
			$context->set( 'files', array() );
			$context->checkpoint();
		}

		$context->set( 'backup_id', $id );
		$context->result(
			array(
				'backup_id' => $id,
				'chain'     => $chain,
			)
		);
		$context->progress( 100, 'done', __( 'Backup copied to this server', 'symelo-backups-and-migration' ) );
		return true;
	}

	/**
	 * Copy one backup of the chain.
	 *
	 * @param Context $context   Context.
	 * @param Fetcher $fetcher   Fetcher.
	 * @param Catalog $catalog   Catalog.
	 * @param string  $id        Backup ID.
	 * @param int     $position  Position in the chain.
	 * @param int     $count     Chain length.
	 * @return bool Whether it is complete on this server now.
	 * @throws JobException When it can't be copied.
	 */
	private function copy_backup( Context $context, Fetcher $fetcher, Catalog $catalog, string $id, int $position, int $count ): bool {
		$source = (string) $context->get( 'source', '' );
		if ( '' === $source ) {
			$source = $this->source( $catalog, $id, (string) $context->option( 'source', '' ) );
			$context->set( 'source', $source );
		}

		$manifest = $context->tmp( $id . '.manifest.json' );
		$state    = $fetcher->manifest( $context, $source, $id, $manifest, (array) $context->get( 'manifest', array() ) );
		$context->set( 'manifest', $state );
		if ( empty( $state['done'] ) ) {
			return false;
		}

		$data = Catalog::read_manifest( $manifest );
		if ( null === $data || $data['id'] !== $id ) {
			throw new JobException( esc_html__( 'The backup\'s description (manifest) on the destination is invalid.', 'symelo-backups-and-migration' ) );
		}

		$dir   = Storage::backup_dir( $id );
		$files = $fetcher->files( $context, $source, $id, Fetcher::expected( $data ), $dir, (array) $context->get( 'files', array() ) );
		$context->set( 'files', $files );
		$total = max( 1, Catalog::size_of( $data ) );
		$context->progress(
			min( 99, 100 * ( $position + min( 1, (int) $files['bytes'] / $total ) ) / max( 1, $count ) ),
			'fetch',
			(string) ( $context->job()['progress']['label'] ?? '' )
		);
		if ( empty( $files['done'] ) ) {
			return false;
		}

		// Manifest last: the copy is complete now.
		if ( ! copy( $manifest, $dir . '/manifest.json.tmp' ) || ! Fs::rename( $dir . '/manifest.json.tmp', $dir . '/manifest.json' ) ) {
			throw new JobException( esc_html__( 'The downloaded backup could not be saved. Check the free disk space.', 'symelo-backups-and-migration' ) );
		}
		$context->log( sprintf( 'Backup %s copied to this server.', $id ) );
		return true;
	}

	/**
	 * Remove a partial copy.
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void {
		$id = (string) $context->get( 'backup_id', '' );
		if ( Storage::is_backup_id( $id ) ) {
			$dir = Storage::backup_dir( $id );
			if ( is_dir( $dir ) && ! is_file( $dir . '/manifest.json' ) ) {
				Fs::delete_tree( $dir, Storage::path( 'backups' ) );
			}
		}
	}

	/**
	 * A destination that has the complete backup.
	 *
	 * @param Catalog $catalog   Catalog.
	 * @param string  $id        Backup ID.
	 * @param string  $preferred Destination asked for ('' = any).
	 * @throws JobException When no destination has it.
	 */
	private function source( Catalog $catalog, string $id, string $preferred ): string {
		if ( '' !== $preferred && 'local' !== $preferred && $catalog->complete_at( $id, $preferred ) ) {
			return $preferred;
		}
		foreach ( $catalog->locations( $id ) as $location => $complete ) {
			if ( 'local' !== $location && $complete ) {
				return (string) $location;
			}
		}
		throw new JobException( esc_html__( 'No destination has a complete copy of this backup. Refresh the backup list and try again.', 'symelo-backups-and-migration' ) );
	}
}
