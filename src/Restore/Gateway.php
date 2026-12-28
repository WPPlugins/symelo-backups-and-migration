<?php
/**
 * Answers the restorer's requests inside WordPress, and keeps visitors out
 * while a restore runs.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restore;

use Symelo\Backups\Restorer\App;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Restores run inside WordPress, from the plugin's own folder: the restore
 * page lives at the site's address with ?symelo-restore={id}. Restoring
 * replaces plugin files and the database, so these requests are answered
 * while WordPress loads this plugin (boot() runs when the plugin's main file
 * is included), before the theme, the other plugins and the init hooks.
 * During a restore this plugin is moved to the front of the active plugins
 * (on a network it is the only network-active plugin until the restore
 * ends), so none of the files being restored is loaded. WordPress core
 * files, must-use plugins and drop-ins, which always load, are staged by the
 * restorer and replaced in its last step, together with the database.
 *
 * The restore's state is the option OPTION (a network option on multisite,
 * so maintenance mode covers every site of the network):
 * id (the restore's folder in the storage folder, restore/{id}), created,
 * until (end of the maintenance mode; 0 = off) and sitewide (the network's
 * active plugins while they are set aside). While "until" lies ahead, every
 * other request gets a 503 maintenance page here, before other plugins run.
 * Each restore step renews it; 15 minutes without one end it.
 *
 * The page and its requests authenticate with the restore's token (see
 * Handoff and Restorer\App), never with a login: the database is replaced
 * during the restore.
 */
final class Gateway {

	const OPTION = 'symelo_backups_restore';
	const PARAM  = 'symelo-restore';

	/**
	 * Seconds the maintenance mode lasts after the last restore step.
	 */
	const LEASE = 900;

	/**
	 * Restore IDs: the name of the restore's folder.
	 */
	const ID_PATTERN = '/^[a-f0-9]{24}$/';

	/**
	 * Called by the plugin's main file, while WordPress loads plugins.
	 */
	public static function boot(): void {
		$id = self::requested();
		if ( '' !== $id ) {
			self::serve( $id );
		}

		$session = self::session();
		if ( null === $session ) {
			return;
		}
		$until = (int) ( $session['until'] ?? 0 );
		if ( $until > time() ) {
			self::maintenance_page();
		} elseif ( $until > 0 ) {
			self::end_maintenance( $session );
		}
	}

	/**
	 * The current restore, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function session(): ?array {
		$session = get_site_option( self::OPTION );
		return is_array( $session ) && preg_match( self::ID_PATTERN, (string) ( $session['id'] ?? '' ) ) ? $session : null;
	}

	/**
	 * Address of a restore's page.
	 *
	 * @param string $id Restore ID.
	 */
	public static function endpoint( string $id ): string {
		$home = is_multisite() ? get_home_url( get_main_site_id(), '/' ) : home_url( '/' );
		return add_query_arg( self::PARAM, $id, $home );
	}

	/**
	 * Folder of a restore in the storage folder ('' when there is no storage folder).
	 *
	 * @param string $id Restore ID.
	 */
	public static function dir( string $id ): string {
		$root = Storage::locate();
		return null === $root || ! preg_match( self::ID_PATTERN, $id ) ? '' : $root . '/restore/' . $id;
	}

	/**
	 * Whether a restore is running (its maintenance mode is on). A process
	 * that runs for long (WP-CLI) has WordPress's options in memory from
	 * before the restore started: it asks the database ($fresh).
	 *
	 * @param bool $fresh Read the option from the database.
	 */
	public static function active( bool $fresh = false ): bool {
		global $wpdb;

		if ( ! $fresh ) {
			$session = self::session();
		} elseif ( is_multisite() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cached value may be older than the restore.
			$session = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", self::OPTION, get_current_network_id() ) ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cached value may be older than the restore.
			$session = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ) );
		}
		if ( ! is_array( $session ) ) {
			return false;
		}
		return (int) ( $session['until'] ?? 0 ) > time();
	}

	/**
	 * End the maintenance mode: put the network's active plugins back (when
	 * the restore set them aside) and turn the mode off. The restore can
	 * still continue later; its next step turns the mode on again.
	 *
	 * @param array<string, mixed> $session Session.
	 */
	public static function end_maintenance( array $session ): void {
		if ( is_multisite() && is_array( $session['sitewide'] ?? null ) ) {
			update_site_option( 'active_sitewide_plugins', $session['sitewide'] );
		}
		unset( $session['sitewide'] );
		$session['until'] = 0;
		self::save( $session );
	}

	/**
	 * Save the restore's state (a network option on multisite, so every
	 * site of the network sees the maintenance mode).
	 *
	 * @param array<string, mixed> $session Session.
	 */
	public static function save( array $session ): void {
		update_site_option( self::OPTION, $session );
	}

	/**
	 * Delete the restore's state.
	 */
	public static function delete(): void {
		delete_site_option( self::OPTION );
	}

	/**
	 * Forget a restore (after it finished or was cancelled): maintenance off,
	 * option deleted.
	 *
	 * @param string $id Restore ID ('' for whichever is current).
	 */
	public static function forget( string $id = '' ): void {
		$session = self::session();
		if ( null === $session || ( '' !== $id && $session['id'] !== $id ) ) {
			return;
		}
		if ( is_multisite() && is_array( $session['sitewide'] ?? null ) ) {
			update_site_option( 'active_sitewide_plugins', $session['sitewide'] );
		}
		self::delete();
	}

	/**
	 * The restore ID in the address, or ''.
	 */
	private static function requested(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects the restore; every request is authenticated with the restore's token (Restorer\App).
		$id = isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::PARAM ] ) ) : '';
		return preg_match( self::ID_PATTERN, $id ) ? $id : '';
	}

	/**
	 * Answer a restore's request and stop. Addresses of unknown restores get
	 * WordPress's usual page.
	 *
	 * @param string $id Restore ID.
	 */
	private static function serve( string $id ): void {
		$dir = self::dir( $id );
		if ( '' === $dir || ! is_file( $dir . '/data/plan.json' ) ) {
			return;
		}
		App::main(
			array(
				'mode'     => 'handoff',
				'base'     => $dir,
				'script'   => '',
				'data'     => 'data',
				// Relative, so the page posts to the address it was opened at (http or https).
				'endpoint' => (string) wp_parse_url( self::endpoint( $id ), PHP_URL_PATH ) . '?' . self::PARAM . '=' . $id,
				'host'     => new WpHost( $id, $dir ),
				'input'    => \WP_REST_Server::get_raw_data(),
			)
		);
		exit;
	}

	/**
	 * The 503 page visitors see during a restore (WP-CLI keeps working).
	 */
	private static function maintenance_page(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		if ( wp_doing_cron() ) {
			exit;
		}
		status_header( 503 );
		nocache_headers();
		header( 'Retry-After: 600' );
		header( 'Content-Type: text/html; charset=utf-8' );
		// Plain text: translations load later than this, which runs before the other plugins.
		echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>Maintenance</title></head>'
			. '<body style="font-family: system-ui, sans-serif; max-width: 36rem; margin: 15vh auto; padding: 0 1rem; color: #1d2327;">'
			. '<h1 style="font-size: 1.4rem;">Briefly unavailable for scheduled maintenance.</h1><p>Check back in a minute.</p></body></html>';
		exit;
	}
}
