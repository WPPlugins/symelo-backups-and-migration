<?php
/**
 * WordPress's side of a restore that runs inside it.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restore;

use Symelo\Backups\Database\WpDb;
use Symelo\Backups\Format\Db;
use Symelo\Backups\Restorer\Host;
use Symelo\Backups\Restorer\Paths;

defined( 'ABSPATH' ) || exit;

/**
 * See Restorer\Host and Gateway. Created by Gateway for each request of a
 * restore.
 */
final class WpHost implements Host {

	private string $id;
	private string $dir;

	/**
	 * The restore's option when this request started (before the database
	 * may be replaced).
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $before;

	/**
	 * Constructor.
	 *
	 * @param string $id  Restore ID.
	 * @param string $dir The restore's folder.
	 */
	public function __construct( string $id, string $dir ) {
		$this->id     = $id;
		$this->dir    = $dir;
		$this->before = Gateway::session();
	}

	/**
	 * WordPress's database connection.
	 */
	public function db(): Db {
		return new WpDb();
	}

	/**
	 * Turn the maintenance mode on (or renew it), and make sure only this
	 * plugin loads before Gateway answers: it goes to the front of the
	 * active plugins, and on a network it is the only network-active plugin
	 * until the restore ends (the list is kept in the option and put back).
	 */
	public function maintenance(): void {
		$session = Gateway::session();
		if ( null === $session || $session['id'] !== $this->id ) {
			$session = array(
				'id'      => $this->id,
				'created' => time(),
			);
		}
		$session['until'] = time() + Gateway::LEASE;

		$mine = plugin_basename( SYMELO_BACKUPS_FILE );
		if ( is_multisite() && ! isset( $session['sitewide'] ) ) {
			$sitewide            = get_site_option( 'active_sitewide_plugins', array() );
			$session['sitewide'] = is_array( $sitewide ) ? $sitewide : array();
			update_site_option( 'active_sitewide_plugins', array( $mine => time() ) );
		}
		$active = get_option( 'active_plugins', array() );
		if ( is_array( $active ) && in_array( $mine, $active, true ) && reset( $active ) !== $mine ) {
			$active = array_merge( array( $mine ), array_values( array_diff( $active, array( $mine ) ) ) );
			update_option( 'active_plugins', $active );
		}
		Gateway::save( $session );
	}

	/**
	 * End the maintenance mode. When the database was replaced, its options
	 * (the active plugins too) are the backup's: only the option is removed.
	 *
	 * @param bool $database_replaced Whether the database was replaced.
	 */
	public function release( bool $database_replaced ): void {
		if ( $database_replaced ) {
			// A restore without the network's settings table still has only this plugin network-active.
			// Its list is in the option then, also when the whole restore ran in this one request.
			$session = Gateway::session();
			$saved   = $session['sitewide'] ?? $this->before['sitewide'] ?? null;
			$current = is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : null;
			if ( is_array( $saved ) && is_array( $current ) && array( plugin_basename( SYMELO_BACKUPS_FILE ) ) === array_keys( $current ) ) {
				update_site_option( 'active_sitewide_plugins', $saved );
			}
			Gateway::delete();
			return;
		}
		Gateway::forget( $this->id );
	}

	/**
	 * Empty WordPress's caches after the database was replaced.
	 */
	public function flush(): void {
		wp_cache_flush();
	}

	/**
	 * The plugin's own folder is never restored over: the running restore
	 * keeps working, and the site keeps this version of the plugin.
	 *
	 * @param Paths $paths Paths.
	 */
	public function protect( Paths $paths ): void {
		$paths->protect_absolute( untrailingslashit( wp_normalize_path( SYMELO_BACKUPS_DIR ) ), true );
		// Also by name in the backup's plugins folder (the folder may be a symbolic link).
		$paths->protect_prefix( $paths->folder_of( 'plugins' ) . '/' . basename( untrailingslashit( SYMELO_BACKUPS_DIR ) ) );
	}

	/**
	 * Delete the restore's folder and forget the restore.
	 */
	public function remove(): bool {
		Gateway::forget( $this->id );
		return Handoff::delete_tree( $this->dir );
	}
}
