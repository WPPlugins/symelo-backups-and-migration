<?php
/**
 * The job that removes old backups.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Backups\Deleter;
use Symelo\Backups\Backups\Retention;
use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the retention rules (option scopes, see Retention::plan()).
 */
final class RetentionJob implements HandlerInterface {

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
		$catalog = $this->plugin->backups()->catalog();
		$items   = $context->get( 'items' );
		if ( ! is_array( $items ) ) {
			$catalog->invalidate();
			$scopes = array_map( 'strval', (array) $context->option( 'scopes', array( 'all' ) ) );
			$items  = ( new Retention( $this->plugin, $catalog ) )->plan( $scopes ? $scopes : array( 'all' ) );
			$context->set( 'items', $items );
			$context->log( sprintf( 'Retention (%1$s): %2$d backup copies to remove.', implode( ', ', $scopes ), count( $items ) ) );
			$context->checkpoint();
		}

		$state = ( new Deleter( $this->plugin, $catalog ) )->run( $context, $items, (array) $context->get( 'deleter', array() ) );
		$context->set( 'deleter', $state );
		$context->worked();
		if ( empty( $state['done'] ) ) {
			return false;
		}

		$context->result(
			array(
				'deleted' => (int) $state['deleted'],
				'errors'  => (array) $state['errors'],
			)
		);
		$context->progress( 100, 'done', __( 'Old backups removed', 'symelo-backups-and-migration' ) );
		return true;
	}

	/**
	 * Nothing to clean up.
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void {
	}
}
