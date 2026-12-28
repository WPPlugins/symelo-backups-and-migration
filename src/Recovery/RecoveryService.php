<?php
/**
 * The recovery file for broken sites.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Recovery;

use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Files\Scanner;
use Symelo\Backups\Plugin;
use Symelo\Backups\Restore\Handoff;
use Symelo\Backups\Restorer\Vault;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * The recovery file (symelo-recovery.php) restores this site from a backup
 * on this server when WordPress itself no longer loads. The admin downloads
 * it and keeps it with its key; when the site breaks, they upload it to the
 * site's main folder and open it. The plugin never puts it on the server.
 *
 * The file is the standalone restorer (Recovery\FileBuilder::recovery())
 * with a sealed plan built in: the paths, the storage folder, the signing
 * key and the encryption password, encrypted with a key derived from the
 * recovery key. It restores files only (plugins, themes, uploads, core and
 * other files): it contains no database code and no database login, and
 * the database is restored from the dashboard once WordPress loads again. The key is shown once; only a
 * Crypto-encrypted copy is kept (option OPTION: enabled, created, key_enc,
 * data = the file's working folder, fingerprint of the details in the last
 * downloaded file, downloaded), so the file can be downloaded again with the
 * same key, and the Recovery tab says when the details in a downloaded file
 * are out of date. A marker in the storage folder (mark_active()) names the
 * current key: copies with another key, or any copy after the file was
 * turned off, refuse to run.
 */
final class RecoveryService {

	const OPTION = 'symelo_backups_recovery';
	const FILE   = 'symelo-recovery.php';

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
	 * Nothing to hook: the recovery file is only built when downloaded.
	 */
	public function register(): void {
	}

	/**
	 * Status for the admin screen and the REST API.
	 *
	 * @return array{enabled: bool, created: int, downloaded: int, outdated: bool, legacy: bool}
	 */
	public function status(): array {
		$stored = $this->stored();
		$on     = ! empty( $stored['enabled'] ) && ! empty( $stored['data'] );
		return array(
			'enabled'    => $on,
			'created'    => (int) ( $stored['created'] ?? 0 ),
			'downloaded' => (int) ( $stored['downloaded'] ?? 0 ),
			'outdated'   => $on && ! empty( $stored['downloaded'] ) && ! hash_equals( (string) ( $stored['fingerprint'] ?? '' ), $this->fingerprint() ),
			// A recovery link of version 1.0.13 or older: it no longer works.
			'legacy'     => ! empty( $stored['enabled'] ) && empty( $stored['data'] ),
		);
	}

	/**
	 * After an update from 1.0.13 or older: the recovery link of those
	 * versions (a restorer in wp-content) is removed; the Recovery tab asks
	 * for a recovery file instead.
	 *
	 * @param string $previous Version before the update.
	 */
	public static function note_update( string $previous ): void {
		if ( '' === $previous || version_compare( $previous, '1.0.14', '>=' ) ) {
			return;
		}
		Handoff::cleanup_legacy();
	}

	/**
	 * Set up a new recovery file (an older one stops working).
	 *
	 * @return array{key: string, url: string, created: int}|\WP_Error The key and the address the file
	 *         answers at once uploaded to the site's main folder (with the key), shown once.
	 */
	public function create() {
		$key  = Crypto::token( 32 );
		$data = 'symelo-recovery-data-' . strtolower( wp_generate_password( 16, false ) );
		$code = $this->build( $key, $data );
		if ( is_wp_error( $code ) ) {
			return $code;
		}
		if ( ! self::mark_active( $key ) ) {
			return new \WP_Error( 'symelo_backups_recovery_failed', __( 'The recovery file could not be set up: its marker can\'t be written to the backup folder. Check the folder permissions.', 'symelo-backups-and-migration' ), array( 'status' => 500 ) );
		}
		$now = time();
		$this->store(
			array(
				'enabled'     => true,
				'created'     => $now,
				'key_enc'     => Crypto::encrypt( $key ),
				'data'        => $data,
				'fingerprint' => '',
				'downloaded'  => 0,
			)
		);
		return array(
			'key'     => $key,
			'url'     => self::address() . '#key=' . $key,
			'created' => $now,
		);
	}

	/**
	 * The recovery file with the current details, for download.
	 *
	 * @return string|\WP_Error The file's content.
	 */
	public function file() {
		$stored = $this->stored();
		if ( empty( $stored['enabled'] ) || empty( $stored['data'] ) ) {
			return new \WP_Error( 'symelo_backups_recovery_off', __( 'Set up the recovery file first.', 'symelo-backups-and-migration' ), array( 'status' => 409 ) );
		}
		$key = Crypto::decrypt( (string) ( $stored['key_enc'] ?? '' ) );
		if ( null === $key || '' === $key ) {
			return new \WP_Error( 'symelo_backups_recovery_key', __( 'The recovery key can\'t be read any more (the site\'s security keys changed). Set up a new recovery file.', 'symelo-backups-and-migration' ), array( 'status' => 409 ) );
		}
		$code = $this->build( $key, (string) $stored['data'] );
		if ( is_wp_error( $code ) ) {
			return $code;
		}
		// Written again in case the backup folder moved since the key was made.
		self::mark_active( $key );
		$stored['fingerprint'] = $this->fingerprint();
		$stored['downloaded']  = time();
		$this->store( $stored );
		return $code;
	}

	/**
	 * Turn the recovery file off: the marker goes, so copies downloaded
	 * before refuse to run (Restorer\App::recovery_active()).
	 */
	public function disable(): void {
		delete_option( self::OPTION );
		Handoff::cleanup_legacy();

		// The marker, and leftovers of older versions' recovery configuration.
		$root = Storage::locate();
		foreach ( null !== $root ? (array) glob( $root . '/recovery/*' ) : array() as $file ) {
			$name = basename( (string) $file );
			if ( is_file( (string) $file ) && ! in_array( $name, array( 'index.php', '.htaccess', 'web.config' ), true ) ) {
				wp_delete_file( (string) $file );
			}
		}
	}

	/**
	 * Write the marker of the current key ({storage}/recovery/active, see
	 * Restorer\Vault::marker()). A recovery file only runs while the marker
	 * matches its key, so a new key or turning it off revokes older copies.
	 *
	 * @param string $key Recovery key.
	 */
	private static function mark_active( string $key ): bool {
		$raw = Vault::token_bytes( $key );
		return null !== $raw && Storage::write_atomic( Storage::path( 'recovery' ) . '/active', Vault::marker( $raw ) );
	}

	/**
	 * Address of the recovery file once uploaded to the site's main folder.
	 */
	public static function address(): string {
		$site = is_multisite() ? get_site_url( get_main_site_id() ) : site_url();
		return untrailingslashit( $site ) . '/' . self::FILE;
	}

	/**
	 * Build the file.
	 *
	 * @param string $key  Recovery key.
	 * @param string $data Name of its working folder.
	 * @return string|\WP_Error
	 */
	private function build( string $key, string $data ) {
		global $wpdb;

		$settings = $this->plugin->settings();
		$home     = $this->plugin->backups()->site_info()['home'];
		$plan     = array(
			'paths'       => array(
				'abspath'     => trailingslashit( Fs::wp_dir() ),
				'content_dir' => Scanner::content_dir(),
				'storage'     => Storage::root(),
			),
			'new_prefix'  => (string) $wpdb->base_prefix,
			'home'        => $home,
			'signing_key' => $settings->signing_key(),
			'password'    => $settings->encryption_password(),
			'return_url'  => BackupService::admin_url(),
		);

		try {
			$envelope = Handoff::recovery_envelope( $plan, $key );
			return FileBuilder::recovery( $envelope, $data, $home );
		} catch ( \Throwable $e ) {
			return new \WP_Error(
				'symelo_backups_recovery_failed',
				sprintf(
					/* translators: %s: error message */
					__( 'The recovery file could not be built: %s', 'symelo-backups-and-migration' ),
					Message::of( $e )
				),
				array( 'status' => 500 )
			);
		}
	}

	/**
	 * Fingerprint of the details a recovery file holds (paths, storage
	 * folder, encryption password). Files built before 1.0.18 also held the
	 * database login and restored the database: their fingerprint differs,
	 * so the Recovery tab asks for a new download.
	 */
	private function fingerprint(): string {
		global $wpdb;
		$parts = array( 'files-only', (string) $wpdb->base_prefix, Fs::wp_dir(), Scanner::content_dir(), (string) Storage::locate(), $this->plugin->settings()->encryption_password() );
		return hash_hmac( 'sha256', implode( "\n", $parts ), $this->plugin->settings()->signing_key() );
	}

	/**
	 * Stored data.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Save data.
	 *
	 * @param array<string, mixed> $data Data.
	 */
	private function store( array $data ): void {
		update_option( self::OPTION, $data, false );
	}
}
