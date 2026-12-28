<?php
/**
 * The job that deletes a backup.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Backups\Deleter;
use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes one backup from the chosen locations (options: backup_id,
 * locations). Remote copies go first, the local copy last, so an
 * interrupted deletion never leaves the backup only on a destination that
 * was about to lose it. A location where newer incremental backups build on
 * the backup is left alone: one may have finished since the request.
 */
final class DeleteJob implements HandlerInterface {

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
		$id        = (string) $context->option( 'backup_id', '' );
		$locations = $context->get( 'locations' );
		if ( ! is_array( $locations ) ) {
			$locations = $this->locations( $context, $id );
			$context->set( 'locations', $locations );
		}

		$items = array();
		foreach ( $locations as $location ) {
			$items[] = array(
				'id'       => $id,
				'location' => $location,
			);
		}

		$deleter = new Deleter( $this->plugin, $this->plugin->backups()->catalog() );
		$state   = $deleter->run( $context, $items, (array) $context->get( 'deleter', array() ) );
		$context->set( 'deleter', $state );
		$context->worked();
		if ( empty( $state['done'] ) ) {
			return false;
		}

		$context->result(
			array(
				'backup_id' => $id,
				'deleted'   => (int) $state['deleted'],
				'errors'    => (array) $state['errors'],
			)
		);
		$context->progress( 100, 'done', __( 'Backup deleted', 'symelo-backups-and-migration' ) );
		return true;
	}

	/**
	 * Where to delete the backup, destinations first.
	 *
	 * @param Context $context Job context.
	 * @param string  $id      Backup ID.
	 * @return string[]
	 * @throws JobException When newer backups need it everywhere.
	 */
	private function locations( Context $context, string $id ): array {
		$locations = array_map( 'strval', (array) $context->option( 'locations', array() ) );
		usort(
			$locations,
			static function ( $a, $b ) {
				return ( 'local' === $a ? 1 : 0 ) <=> ( 'local' === $b ? 1 : 0 );
			}
		);
		if ( null !== $context->get( 'deleter' ) ) {
			return $locations; // Already deleting.
		}

		$backups = $this->plugin->backups();
		$backups->catalog()->invalidate();
		$free     = array();
		$problems = array();
		foreach ( $locations as $location ) {
			$problem = $backups->dependents_problem( $id, $location );
			if ( '' === $problem ) {
				$free[] = $location;
			} else {
				$problems[] = $problem;
			}
		}
		if ( $problems && ! $free ) {
			throw new JobException( esc_html( $problems[0] ) );
		}
		foreach ( array_unique( $problems ) as $problem ) {
			$context->warn( $problem );
		}
		return $free;
	}

	/**
	 * Nothing to clean up.
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void {
	}
}
