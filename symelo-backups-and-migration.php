<?php
/**
 * Plugin Name:       Symelo Backups and Migration
 * Plugin URI:        https://symelo.com/wordpress/plugins/symelo-backups-and-migration
 * Description:       Scheduled and manual backups of your files and database to Google Drive, Dropbox, OneDrive, Amazon S3, Backblaze B2, Azure, FTP, SFTP or email. Incremental and encrypted backups, one-click restore, a recovery file for broken sites, and migration to a new domain.
 * Version:           1.0.18
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Symelo LTD
 * Author URI:        https://symelo.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       symelo-backups-and-migration
 * Domain Path:       /languages
 *
 * @package Symelo\Backups
 */

defined( 'ABSPATH' ) || exit;

define( 'SYMELO_BACKUPS_VERSION', '1.0.18' );
define( 'SYMELO_BACKUPS_FILE', __FILE__ );
define( 'SYMELO_BACKUPS_DIR', plugin_dir_path( __FILE__ ) );
define( 'SYMELO_BACKUPS_URL', plugin_dir_url( __FILE__ ) );
define( 'SYMELO_BACKUPS_MIN_PHP', '7.4' );

if ( version_compare( PHP_VERSION, SYMELO_BACKUPS_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
				return;
			}
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: current PHP version */
						__( 'Symelo Backups and Migration needs PHP %1$s or newer. This site runs PHP %2$s, so the plugin is inactive.', 'symelo-backups-and-migration' ),
						SYMELO_BACKUPS_MIN_PHP,
						PHP_VERSION
					)
				)
			);
		}
	);
	return;
}

require_once SYMELO_BACKUPS_DIR . 'src/Autoloader.php';
\Symelo\Backups\Autoloader::register();

// A restore answers its own requests here, before other plugins and the
// theme load, and keeps visitors out while it runs (see Restore\Gateway).
\Symelo\Backups\Restore\Gateway::boot();

register_activation_hook( __FILE__, array( \Symelo\Backups\Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Symelo\Backups\Installer::class, 'deactivate' ) );

\Symelo\Backups\Plugin::instance()->boot();
