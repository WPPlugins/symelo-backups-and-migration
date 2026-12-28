<?php
/**
 * Activation, upgrades and deactivation.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Jobs\JobManager;
use Symelo\Backups\Schedules\ScheduleManager;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the storage folder and the signing key, and schedules the daily
 * maintenance and the scheduler. Backups cover the whole network, so on
 * multisite all of this happens on the main site only (or on the one site
 * where the plugin is active when it isn't network-activated).
 */
final class Installer {

	const VERSION_OPTION = 'symelo_backups_version';
	const CRON_HOOK      = 'symelo_backups_daily';

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Whether the plugin is network-activated.
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			switch_to_blog( get_main_site_id() );
			self::install_site();
			restore_current_blog();
			return;
		}
		self::install_site();
	}

	/**
	 * Deactivation: stop all scheduled work and release locks. Backups,
	 * settings and running jobs' state stay; jobs continue when the plugin
	 * is activated again.
	 *
	 * A restore that is still running keeps its maintenance mode until its
	 * next step or for 15 minutes (Restore\Gateway); when the plugin is
	 * inactive, nothing blocks the site.
	 *
	 * @param bool $network_wide Whether the plugin is network-deactivated.
	 */
	public static function deactivate( $network_wide = false ): void {
		self::clear_cron();
		if ( is_multisite() && ( $network_wide || ! is_main_site() ) ) {
			switch_to_blog( get_main_site_id() );
			self::clear_cron();
			restore_current_blog();
		}
		self::clear_locks();
	}

	/**
	 * Set up the current site.
	 */
	public static function install_site(): void {
		Storage::root();
		foreach ( Storage::SUBFOLDERS as $sub ) {
			Storage::path( $sub );
		}

		$settings = new Settings();
		$settings->signing_key();
		JobManager::token();

		// Can the web server send the storage folder? (Moves it if so.)
		\Symelo\Backups\Health\StorageCheck::schedule();

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
		// The five-minute interval comes from ScheduleManager::register(), which
		// runs before activation hooks; ScheduleManager::ensure_cron() repairs it otherwise.
		if ( ! wp_next_scheduled( ScheduleManager::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, ScheduleManager::CRON_SCHEDULE, ScheduleManager::CRON_HOOK );
		}

		update_option( self::VERSION_OPTION, SYMELO_BACKUPS_VERSION, true );
	}

	/**
	 * After a plugin update: the same setup again (it is idempotent).
	 */
	public static function maybe_upgrade(): void {
		$previous = (string) get_option( self::VERSION_OPTION, '' );
		if ( SYMELO_BACKUPS_VERSION === $previous || ! self::is_primary_site() ) {
			return;
		}
		\Symelo\Backups\Recovery\RecoveryService::note_update( $previous );
		self::install_site();
	}

	/**
	 * Whether this site runs the backups: always on single sites; on
	 * multisite the main site when the plugin is network-active, otherwise
	 * the site where it is active.
	 */
	public static function is_primary_site(): bool {
		if ( ! is_multisite() ) {
			return true;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_main_site() || ! is_plugin_active_for_network( plugin_basename( SYMELO_BACKUPS_FILE ) );
	}

	/**
	 * Remove every scheduled event of the plugin on the current site.
	 */
	public static function clear_cron(): void {
		foreach ( array( self::CRON_HOOK, ScheduleManager::CRON_HOOK, JobManager::CRON_HOOK, JobManager::NEXT_HOOK, \Symelo\Backups\Health\StorageCheck::HOOK ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * Remove the lock files (flock locks; the files only mark them).
	 */
	public static function clear_locks(): void {
		$dir = Storage::path( 'jobs' );
		foreach ( (array) glob( $dir . '/*.lock' ) as $file ) {
			Fs::delete( (string) $file );
		}
	}
}
