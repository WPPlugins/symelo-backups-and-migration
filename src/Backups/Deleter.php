<?php
/**
 * Removes backups locally and on destinations.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Backups;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Jobs\Context;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Works through a list of {id, location} deletions across slices.
 *
 * The manifest goes first, so a deletion that stops halfway leaves an
 * incomplete backup rather than one that looks complete but lacks files.
 * A copy at a destination that can't be deleted (completely) stays in the
 * catalog as incomplete (Catalog::mark_undeleted()) and the next deletion
 * goes on; the daily retention tries it again.
 */
final class Deleter {

	private Plugin $plugin;
	private Catalog $catalog;

	/**
	 * Constructor.
	 *
	 * @param Plugin  $plugin  Plugin.
	 * @param Catalog $catalog Catalog.
	 */
	public function __construct( Plugin $plugin, Catalog $catalog ) {
		$this->plugin  = $plugin;
		$this->catalog = $catalog;
	}

	/**
	 * Delete until done or the slice ends.
	 *
	 * @param Context                                        $context Job context.
	 * @param array<int, array{id: string, location: string}> $items   Deletions.
	 * @param array<string, mixed>                           $state   State ([] at first).
	 * @return array<string, mixed> State: done, index, deleted, errors (messages).
	 */
	public function run( Context $context, array $items, array $state ): array {
		$state += array(
			'index'   => 0,
			'files'   => null,
			'failed'  => false,
			'deleted' => 0,
			'errors'  => array(),
			'done'    => false,
		);

		$count = count( $items );
		while ( $state['index'] < $count ) {
			if ( $context->should_stop() ) {
				return $state;
			}

			$item     = $items[ $state['index'] ];
			$id       = (string) $item['id'];
			$location = (string) $item['location'];

			if ( ! Storage::is_backup_id( $id ) ) {
				++$state['index'];
				continue;
			}

			$context->progress(
				$count > 0 ? 100 * $state['index'] / $count : 0,
				'delete',
				sprintf(
					/* translators: 1: backup ID, 2: location name */
					__( 'Deleting %1$s from %2$s', 'symelo-backups-and-migration' ),
					$id,
					$this->location_label( $location )
				)
			);

			if ( 'local' === $location ) {
				$this->delete_local( $context, $id, $state );
				$state['files'] = null;
				++$state['index'];
				continue;
			}

			$finished = $this->delete_remote( $context, $id, $location, $state );
			if ( ! $finished ) {
				return $state;
			}
			$state['files']  = null;
			$state['failed'] = false;
			++$state['index'];
		}

		$state['done'] = true;
		$this->catalog->invalidate();
		return $state;
	}

	/**
	 * Delete a local backup folder.
	 *
	 * @param Context              $context Context.
	 * @param string               $id      Backup ID.
	 * @param array<string, mixed> $state   State.
	 */
	private function delete_local( Context $context, string $id, array &$state ): void {
		$base = Storage::path( 'backups' );
		$dir  = $base . '/' . $id;
		if ( ! is_dir( $dir ) ) {
			return;
		}

		Fs::delete( $dir . '/manifest.json' );
		if ( Fs::delete_tree( $dir, $base ) ) {
			++$state['deleted'];
			$context->log( sprintf( 'Deleted the local copy of %s.', $id ) );
		} else {
			$message = sprintf(
				/* translators: %s: backup ID */
				__( 'The local copy of %s could not be deleted completely. Check the folder permissions.', 'symelo-backups-and-migration' ),
				$id
			);
			$state['errors'][] = $message;
			$context->warn( $message );
		}
		$this->catalog->invalidate();
	}

	/**
	 * Delete a backup's files on a destination.
	 *
	 * @param Context              $context  Context.
	 * @param string               $id       Backup ID.
	 * @param string               $location Destination ID.
	 * @param array<string, mixed> $state    State.
	 * @return bool Whether this backup is done.
	 */
	private function delete_remote( Context $context, string $id, string $location, array &$state ): bool {
		$manager = $this->plugin->destinations();
		$config  = $manager->get( $location );
		$type    = null === $config ? null : $manager->type_of( $config );
		if ( null === $config || null === $type ) {
			$message = sprintf(
				/* translators: %s: backup ID */
				__( 'The destination of %s no longer exists, so its copy there was not deleted.', 'symelo-backups-and-migration' ),
				$id
			);
			$state['errors'][] = $message;
			$context->warn( $message );
			$this->catalog->set_remote_backup( $location, $id, null );
			return true;
		}
		if ( empty( $type->capabilities()['delete'] ) ) {
			$message = sprintf(
				/* translators: 1: backup ID, 2: destination name */
				__( '%2$s can\'t delete files, so %1$s stays there. Delete it there yourself if you need the space.', 'symelo-backups-and-migration' ),
				$id,
				$config->label()
			);
			$context->warn( $message );
			$this->catalog->set_remote_backup( $location, $id, null );
			return true;
		}

		if ( null === $state['files'] ) {
			$state['files'] = $this->remote_files( $id, $location );
		}
		// Backups found under an older address are deleted in that folder.
		$site_key = $this->catalog->site_key_of( $id, $location );

		while ( $state['files'] ) {
			if ( $context->should_stop() ) {
				return false;
			}
			$file = (string) array_shift( $state['files'] );
			try {
				$result = $type->delete( $config, $manager->remote_name( $id, $file, $site_key ) );
			} catch ( \Throwable $e ) {
				$result = new \WP_Error( 'symelo_backups_delete', Message::of( $e ) );
			}
			if ( is_wp_error( $result ) ) {
				$message = sprintf(
					/* translators: 1: file name, 2: destination name, 3: error message */
					__( 'Deleting %1$s from %2$s failed: %3$s', 'symelo-backups-and-migration' ),
					$file,
					$config->label(),
					$result->get_error_message()
				);
				$state['errors'][] = $message;
				$state['failed']   = true;
				$context->warn( $message );
				if ( 'manifest.json' === $file ) {
					// Probably the whole destination: leave the copy whole.
					$state['files'] = array();
				}
			}
			$context->worked();
		}

		if ( $state['failed'] ) {
			$this->catalog->mark_undeleted( $location, $id );
			return true;
		}

		$context->log( sprintf( 'Deleted %1$s from %2$s.', $id, $config->label() ) );
		++$state['deleted'];
		$this->catalog->set_remote_backup( $location, $id, null );
		return true;
	}

	/**
	 * Files of a backup on a destination, manifest first.
	 *
	 * @param string $id       Backup ID.
	 * @param string $location Destination ID.
	 * @return string[]
	 */
	private function remote_files( string $id, string $location ): array {
		$entry = $this->catalog->remote_backup( $location, $id );
		$files = array();
		if ( null !== $entry && ! empty( $entry['files'] ) ) {
			$files = array_map( 'strval', array_keys( (array) $entry['files'] ) );
		}
		$manifest = $this->catalog->manifest( $id );
		if ( null !== $manifest ) {
			$files = array_merge( $files, Catalog::files_of( $manifest ) );
		}
		$files = array_values( array_unique( array_diff( $files, array( 'manifest.json' ) ) ) );
		array_unshift( $files, 'manifest.json' );
		return $files;
	}

	/**
	 * Name of a location for messages.
	 *
	 * @param string $location Location.
	 */
	private function location_label( string $location ): string {
		if ( 'local' === $location ) {
			return __( 'this server', 'symelo-backups-and-migration' );
		}
		$config = $this->plugin->destinations()->get( $location );
		return null === $config ? $location : $config->label();
	}
}
