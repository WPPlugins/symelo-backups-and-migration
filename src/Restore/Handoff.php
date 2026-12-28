<?php
/**
 * Hands a restore over to the restorer.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restore;

use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Database\WpDb;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Files\Scanner;
use Symelo\Backups\Format\SqlImporter;
use Symelo\Backups\Restorer\Steps;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Restores run inside WordPress, from the plugin's folder (see Gateway).
 * The handoff writes only data, into the storage folder:
 *
 *     {storage}/restore/{id}/data/plan.json   the plan, encrypted (sodium_crypto_secretbox)
 *     {storage}/restore/{id}/data/state.json  the restorer's progress (written by it)
 *     {storage}/restore/{id}/stage/           files staged by the restorer
 *
 * The plan key, and a verifier for the token, are derived with HKDF-SHA256
 * from a 32-byte random token that only goes into the returned URL; no file
 * contains the token. The restorer refuses expired or used plans and
 * deletes the folder when it's done.
 *
 * seal() also builds the plan of the recovery file (Recovery\RecoveryService),
 * which the admin downloads and keeps.
 */
final class Handoff {

	const FORMAT = 'symelo-restorer-plan';

	/**
	 * A restore link must be opened within this many seconds.
	 */
	const TTL = 3600;

	/**
	 * Restore folders untouched for this long are deleted (a started
	 * restore can continue for two days).
	 */
	const LEFTOVER_AGE = 259200;

	/**
	 * Folders older versions wrote into wp-content (1.0.13 and earlier).
	 */
	const LEGACY_PREFIX   = 'symelo-restore-';
	const LEGACY_PATTERN  = '/^symelo-restore-[a-f0-9]{24}$/';
	const LEGACY_RECOVERY = 'symelo-recovery';

	/**
	 * Prepare a one-time restore.
	 *
	 * Plan keys (see docs/architecture.md, section 10): paths {abspath,
	 * content_dir, storage}, db {charset, prefix}, backups [{id, manifest,
	 * files {database, parts, index}}] in chain order, password, components,
	 * replace [[from, to]], skip_columns, new_prefix, options {delete_extra},
	 * return_url. Missing paths default to this site's; mode, created and
	 * expires are set here. The restore uses WordPress's own database
	 * connection, so the plan holds no database login.
	 *
	 * @param array<string, mixed> $plan Plan.
	 * @return array{url: string, token: string, expires: int} Where the admin's browser goes next.
	 * @throws \InvalidArgumentException When the plan is incomplete.
	 * @throws \RuntimeException When the plan can't be saved.
	 */
	public static function create( array $plan ): array {
		if ( Gateway::active() ) {
			throw new \RuntimeException( esc_html__( 'Another restore is running on this site. Finish it first.', 'symelo-backups-and-migration' ) );
		}
		self::cleanup();

		$plan  = self::normalize( $plan, 'restore' );
		$token = Crypto::token( 32 );
		$id    = bin2hex( random_bytes( 12 ) );
		$dir   = Storage::path( 'restore' ) . '/' . $id;
		$json  = wp_json_encode( self::seal( $plan, $token ) );

		if ( false === $json || ! wp_mkdir_p( $dir . '/data' ) ) {
			throw new \RuntimeException( esc_html__( 'The restore could not be prepared in the backup folder. Check the free disk space and the folder permissions.', 'symelo-backups-and-migration' ) );
		}
		Storage::protect( $dir );
		Storage::protect( $dir . '/data' );
		if ( ! Storage::write_atomic( $dir . '/data/plan.json', $json ) ) {
			self::delete_tree( $dir );
			throw new \RuntimeException( esc_html__( 'The restore plan could not be saved. Check the free disk space.', 'symelo-backups-and-migration' ) );
		}

		// An older restore is replaced: its link stops working and its folder goes.
		Gateway::forget();
		$found = glob( Storage::path( 'restore' ) . '/*', GLOB_ONLYDIR );
		foreach ( is_array( $found ) ? $found : array() as $other ) {
			if ( basename( $other ) !== $id && preg_match( Gateway::ID_PATTERN, basename( $other ) ) && ! is_link( $other ) ) {
				self::delete_tree( $other );
			}
		}
		Gateway::save(
			array(
				'id'      => $id,
				'created' => time(),
				'until'   => 0,
			)
		);

		return array(
			// In the fragment, which browsers never send: not in server, proxy or CDN logs.
			'url'     => Gateway::endpoint( $id ) . '#token=' . $token,
			'token'   => $token,
			'expires' => (int) $plan['expires'],
		);
	}

	/**
	 * The sealed plan of a recovery file: the plan without backups (the
	 * recovery file lists the backups in paths.storage and restores the one
	 * chosen). Defaults: home (this site's address, for backups of another
	 * address). The caller adds the database login, the signing key and the
	 * encryption password.
	 *
	 * @param array<string, mixed> $plan Plan.
	 * @param string               $key  Key (43 URL-safe characters) the plan is sealed with.
	 * @return array<string, mixed> The envelope (see seal()).
	 * @throws \InvalidArgumentException When the plan or key isn't valid.
	 * @throws \RuntimeException When the plan can't be sealed.
	 */
	public static function recovery_envelope( array $plan, string $key ): array {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $key ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The recovery key isn\'t valid.', 'symelo-backups-and-migration' ) );
		}
		$plan = self::normalize( $plan, 'recovery' );
		if ( empty( $plan['home'] ) ) {
			$plan['home'] = is_multisite() ? get_home_url( get_main_site_id() ) : home_url();
		}
		return self::seal( $plan, $key );
	}

	/**
	 * Delete restore folders nobody has used for a while, the folders of
	 * older versions in wp-content, and staged tables no restore needs.
	 *
	 * @param int $max_age Seconds since the last activity.
	 * @return int Folders deleted.
	 */
	public static function cleanup( int $max_age = self::LEFTOVER_AGE ): int {
		$removed = self::cleanup_legacy();
		$session = Gateway::session();
		$current = null !== $session ? (string) $session['id'] : '';
		$root    = Storage::locate();

		$found = null !== $root ? glob( $root . '/restore/*', GLOB_ONLYDIR ) : array();
		foreach ( is_array( $found ) ? $found : array() as $dir ) {
			$id = basename( $dir );
			if ( is_link( $dir ) || ! preg_match( Gateway::ID_PATTERN, $id ) ) {
				continue;
			}
			$latest = (int) filemtime( $dir );
			foreach ( array( '/data/state.json', '/data/plan.json' ) as $file ) {
				if ( file_exists( $dir . $file ) ) {
					$latest = max( $latest, (int) filemtime( $dir . $file ) );
				}
			}
			if ( time() - $latest < $max_age || ( $id === $current && Gateway::active() ) ) {
				continue;
			}
			if ( self::delete_tree( $dir ) ) {
				++$removed;
				if ( $id === $current ) {
					Gateway::forget( $id );
					$current = '';
				}
			}
		}

		// Tables an abandoned restore staged (only while none is open).
		if ( '' === $current || ! is_dir( (string) $root . '/restore/' . $current ) ) {
			try {
				global $wpdb;
				$db = new WpDb();
				SqlImporter::drop_staged( $db, Steps::stage_prefix( (string) $wpdb->base_prefix ) );
				SqlImporter::drop_staged( $db, Steps::old_prefix( (string) $wpdb->base_prefix ) );
			} catch ( \Throwable $e ) {
				unset( $e ); // Tried again next time.
			}
		}
		return $removed;
	}

	/**
	 * Delete what versions 1.0.13 and earlier wrote into wp-content: restore
	 * folders (symelo-restore-*) and the recovery link (symelo-recovery).
	 *
	 * @return int Folders deleted.
	 */
	public static function cleanup_legacy(): int {
		$content = Scanner::content_dir();
		$removed = 0;
		$found   = glob( $content . '/' . self::LEGACY_PREFIX . '*', GLOB_ONLYDIR );
		foreach ( is_array( $found ) ? $found : array() as $dir ) {
			if ( ! is_link( $dir ) && preg_match( self::LEGACY_PATTERN, basename( $dir ) ) && self::delete_tree( $dir ) ) {
				++$removed;
			}
		}
		$recovery = $content . '/' . self::LEGACY_RECOVERY;
		if ( is_dir( $recovery ) && ! is_link( $recovery ) && is_file( $recovery . '/data/plan.json' ) && self::delete_tree( $recovery ) ) {
			++$removed;
		}
		return $removed;
	}

	/**
	 * Delete a folder tree without following symbolic links.
	 *
	 * @param string $dir Folder.
	 * @return bool Whether it's gone.
	 */
	public static function delete_tree( string $dir ): bool {
		if ( is_link( $dir ) || is_file( $dir ) ) {
			wp_delete_file( $dir );
			return ! file_exists( $dir ) && ! is_link( $dir );
		}
		if ( ! is_dir( $dir ) ) {
			return true;
		}
		$items = scandir( $dir );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( '.' !== $item && '..' !== $item ) {
				self::delete_tree( $dir . '/' . $item );
			}
		}
		return @rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Our own folder; may already be gone.
	}

	/**
	 * Fill in defaults and check the plan.
	 *
	 * @param array<string, mixed> $plan Plan.
	 * @param string               $mode restore or recovery.
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException When the plan is incomplete.
	 */
	private static function normalize( array $plan, string $mode ): array {
		global $wpdb;

		$paths = is_array( $plan['paths'] ?? null ) ? $plan['paths'] : array();
		$db    = is_array( $plan['db'] ?? null ) ? $plan['db'] : array();
		$now   = time();

		$plan['mode']    = $mode;
		$plan['created'] = $now;
		$plan['expires'] = 'restore' === $mode ? $now + self::TTL : 0;
		$plan['paths']   = array(
			'abspath'     => trailingslashit( wp_normalize_path( (string) ( $paths['abspath'] ?? Fs::wp_dir() ) ) ),
			'content_dir' => untrailingslashit( wp_normalize_path( (string) ( $paths['content_dir'] ?? Scanner::content_dir() ) ) ),
			'storage'     => untrailingslashit( wp_normalize_path( (string) ( $paths['storage'] ?? Storage::root() ) ) ),
		);
		// No plan holds a database login: restores use WordPress's connection, and the
		// recovery file restores files only.
		$plan['db'] = array(
			'charset' => (string) ( $db['charset'] ?? ( '' !== (string) $wpdb->charset ? $wpdb->charset : 'utf8mb4' ) ),
			'prefix'  => (string) ( $db['prefix'] ?? $wpdb->base_prefix ),
		);

		$plan['new_prefix']   = (string) ( $plan['new_prefix'] ?? $plan['db']['prefix'] );
		$plan['backups']      = array_values( is_array( $plan['backups'] ?? null ) ? $plan['backups'] : array() );
		$plan['password']     = (string) ( $plan['password'] ?? '' );
		$plan['components']   = array_values( array_map( 'strval', (array) ( $plan['components'] ?? array() ) ) );
		$plan['replace']      = is_array( $plan['replace'] ?? null ) ? $plan['replace'] : array();
		$plan['skip_columns'] = is_array( $plan['skip_columns'] ?? null ) ? $plan['skip_columns'] : array();
		$plan['options']      = array( 'delete_extra' => ! empty( $plan['options']['delete_extra'] ) );
		$plan['return_url']   = esc_url_raw( (string) ( $plan['return_url'] ?? BackupService::admin_url() ) );

		if ( ! preg_match( '/^[A-Za-z0-9_]{1,32}$/', $plan['new_prefix'] ) || ! preg_match( '/^[A-Za-z0-9_]{1,32}$/', $plan['db']['prefix'] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The table prefix isn\'t valid.', 'symelo-backups-and-migration' ) );
		}
		if ( ! is_dir( $plan['paths']['abspath'] ) || ! is_dir( $plan['paths']['storage'] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The site folder or the backup folder doesn\'t exist.', 'symelo-backups-and-migration' ) );
		}
		if ( 'restore' === $mode && ! $plan['backups'] ) {
			throw new \InvalidArgumentException( esc_html__( 'No backup was chosen to restore.', 'symelo-backups-and-migration' ) );
		}
		foreach ( $plan['backups'] as $backup ) {
			if ( ! is_array( $backup ) || ! Storage::is_backup_id( (string) ( $backup['id'] ?? '' ) ) || ! is_array( $backup['manifest'] ?? null ) || ! is_array( $backup['files'] ?? null ) ) {
				throw new \InvalidArgumentException( esc_html__( 'The restore plan lists a backup without its details.', 'symelo-backups-and-migration' ) );
			}
		}
		return $plan;
	}

	/**
	 * The encrypted plan with what the restorer needs to check the token.
	 * Restores use sodium_crypto_secretbox (WordPress always has it); the
	 * recovery file, which runs without WordPress, uses AES-256-GCM when the
	 * openssl extension offers it, so it also works where PHP lacks sodium.
	 *
	 * @param array<string, mixed> $plan  Plan.
	 * @param string               $token Token (43 URL-safe characters).
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the plan can't be encoded.
	 */
	private static function seal( array $plan, string $token ): array {
		$raw  = base64_decode( strtr( $token, '-_', '+/' ) . '=', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Token bytes.
		$json = wp_json_encode( $plan );
		$salt = random_bytes( 16 );
		if ( false === $raw || 32 !== strlen( $raw ) || false === $json ) {
			throw new \RuntimeException( esc_html__( 'The restore plan could not be prepared.', 'symelo-backups-and-migration' ) );
		}
		$key = self::derive( $raw, 'plan', $salt );

		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe storage of ciphertext.
		$gcm = 'recovery' === $plan['mode'] && function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', array_map( 'strtolower', (array) openssl_get_cipher_methods() ), true );
		$box = null;
		if ( $gcm ) {
			$iv     = random_bytes( 12 );
			$tag    = '';
			$cipher = openssl_encrypt( $json, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
			if ( false !== $cipher ) {
				$box = array(
					'alg'   => 'aes-256-gcm',
					'nonce' => base64_encode( $iv ),
					'box'   => base64_encode( $cipher . $tag ),
				);
			}
		}
		if ( null === $box ) {
			$nonce = random_bytes( 24 );
			$box   = array(
				'alg'   => 'secretbox',
				'nonce' => base64_encode( $nonce ),
				'box'   => base64_encode( sodium_crypto_secretbox( $json, $nonce, $key ) ),
			);
		}

		return array(
			'format'   => self::FORMAT,
			'version'  => 1,
			'mode'     => $plan['mode'],
			'created'  => $plan['created'],
			'expires'  => $plan['expires'],
			'salt'     => base64_encode( $salt ),
			'verifier' => bin2hex( self::derive( $raw, 'verify', $salt ) ),
			'plan'     => $box,
		);
		// phpcs:enable
	}

	/**
	 * A 32-byte key for one purpose (same derivation as Restorer\Vault::derive()).
	 *
	 * @param string $secret  Token bytes.
	 * @param string $purpose verify or plan.
	 * @param string $salt    Salt.
	 */
	private static function derive( string $secret, string $purpose, string $salt ): string {
		return hash_hkdf( 'sha256', $secret, 32, 'symelo-restorer:' . $purpose, $salt );
	}
}
