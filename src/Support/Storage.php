<?php
/**
 * Where backups, job state, logs and uploads are kept on this server.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The private storage folder: wp-content/uploads/symelo-backups-{random}/,
 * or symelo-backups-{site tag}-{random}/ outside the web root.
 *
 * In uploads, .htaccess, web.config and an empty index.html deny access, and the
 * random suffix keeps the folder unguessable. When the web server ignores
 * those files (nginx), Health\StorageCheck moves the folder next to the web
 * root (PrivateFolder). With SYMELO_BACKUPS_STORAGE_DIR in wp-config.php, the folder
 * lives in that folder (and moves there). The folder is found by its name
 * rather than by a database option, so restoring an older database never
 * "loses" newer backups.
 *
 * Layout:
 * - backups/{backup-id}/  manifest.json and the archive files of one backup
 * - jobs/                 job state files (JSON) and the runner lock
 * - logs/                 one log file per job
 * - tmp/                  scratch space, cleaned daily
 * - import/               migration packages uploaded for import
 * - recovery/             leftovers of older versions' recovery link (emptied)
 * - restore/{id}/         a prepared or running restore: data/ (encrypted plan, progress), stage/
 */
final class Storage {

	const PREFIX     = 'symelo-backups-';
	const CONSTANT   = 'SYMELO_BACKUPS_STORAGE_DIR';
	const SUBFOLDERS = array( 'backups', 'jobs', 'logs', 'tmp', 'import', 'recovery', 'restore' );

	/**
	 * Backup IDs: 20261012-191500-full-a1b2c3 (UTC time, type, random).
	 */
	const ID_PATTERN = '/^\d{8}-\d{6}-[a-z][a-z-]{1,20}-[a-z0-9]{6}$/';

	/**
	 * Cached root for this request.
	 *
	 * @var string|null
	 */
	private static ?string $root = null;

	/**
	 * The storage folder (created and protected on first use).
	 */
	public static function root(): string {
		if ( null !== self::$root ) {
			return self::$root;
		}

		$root = self::locate();
		if ( null === $root ) {
			$chosen = PrivateFolder::chosen( self::CONSTANT );
			$parent = '' !== $chosen && '' === PrivateFolder::problem( $chosen, false ) ? $chosen : self::uploads_dir();
			$root   = $parent . '/' . ( $parent === $chosen ? self::private_prefix() : self::PREFIX ) . strtolower( wp_generate_password( 20, false ) );
		}

		wp_mkdir_p( $root );
		self::protect( $root );
		self::$root = wp_normalize_path( $root );

		return self::$root;
	}

	/**
	 * The existing storage folder, or null when there is none yet. Creates
	 * nothing, so it also works before WordPress has loaded all its functions
	 * (Restore\Gateway).
	 */
	public static function locate(): ?string {
		if ( null !== self::$root ) {
			return self::$root;
		}
		$root = PrivateFolder::find( PrivateFolder::parents( self::CONSTANT ), self::private_prefix() );
		if ( null === $root ) {
			$found = glob( self::uploads_dir() . '/' . self::PREFIX . '*', GLOB_ONLYDIR );
			if ( $found ) {
				sort( $found );
				$root = $found[0];
			}
		}
		return null === $root ? null : wp_normalize_path( $root );
	}

	/**
	 * Whether the storage folder is outside uploads (moved or chosen).
	 */
	public static function is_private(): bool {
		return 0 !== strpos( self::root(), self::uploads_dir() . '/' );
	}

	/**
	 * Whether SYMELO_BACKUPS_STORAGE_DIR is set but the folder isn't in it yet.
	 */
	public static function wants_chosen_folder(): bool {
		$chosen = PrivateFolder::chosen( self::CONSTANT );
		return '' !== $chosen && 0 !== strpos( self::root(), $chosen . '/' );
	}

	/**
	 * Move the storage folder to a folder outside the web root. The caller
	 * makes sure no job, restore or upload is using it.
	 *
	 * @return array{moved: bool, problem: string, from: string, to: string}
	 */
	public static function relocate(): array {
		$from   = self::root();
		$target = PrivateFolder::target( self::CONSTANT );
		$result = array(
			'moved'   => false,
			'problem' => $target['problem'],
			'from'    => $from,
			'to'      => $target['parent'],
		);
		if ( '' !== $target['problem'] || 0 === strpos( $from, $target['parent'] . '/' . self::private_prefix() ) ) {
			return $result;
		}

		// Keep the random part of the name.
		$suffix = substr( basename( $from ), strlen( self::PREFIX ) );
		$suffix = preg_match( '/^[a-z0-9]{8}-([a-z0-9]{20})$/', $suffix, $match ) ? $match[1] : $suffix;
		$to     = $target['parent'] . '/' . self::private_prefix() . ( preg_match( '/^[a-z0-9]{8,40}$/', $suffix ) ? $suffix : strtolower( wp_generate_password( 20, false ) ) );

		if ( ! PrivateFolder::move( $from, $to ) ) {
			$result['problem'] = 'move_failed';
			return $result;
		}
		self::$root      = wp_normalize_path( $to );
		$result['moved'] = true;
		$result['to']    = self::$root;
		return $result;
	}

	/**
	 * Name prefix of this site's folder outside uploads.
	 */
	public static function private_prefix(): string {
		return self::PREFIX . PrivateFolder::tag() . '-';
	}

	/**
	 * A subfolder of the storage folder, created and protected.
	 *
	 * @param string $sub One of self::SUBFOLDERS.
	 */
	public static function path( string $sub ): string {
		if ( ! in_array( $sub, self::SUBFOLDERS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown storage folder.' );
		}
		$dir = self::root() . '/' . $sub;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			self::protect( $dir );
		}
		return $dir;
	}

	/**
	 * Folder of one backup (not created).
	 *
	 * @param string $backup_id Backup ID.
	 */
	public static function backup_dir( string $backup_id ): string {
		if ( ! self::is_backup_id( $backup_id ) ) {
			throw new \InvalidArgumentException( 'Invalid backup ID.' );
		}
		return self::path( 'backups' ) . '/' . $backup_id;
	}

	/**
	 * Whether a string is a valid backup ID.
	 *
	 * @param string $id Candidate.
	 */
	public static function is_backup_id( string $id ): bool {
		return (bool) preg_match( self::ID_PATTERN, $id );
	}

	/**
	 * A new backup ID.
	 *
	 * @param string $type full, incremental, database, files, pre-update, migration.
	 */
	public static function new_backup_id( string $type ): string {
		$type = preg_replace( '/[^a-z-]/', '', strtolower( $type ) );
		return gmdate( 'Ymd-His' ) . '-' . ( '' !== $type ? $type : 'backup' ) . '-' . strtolower( wp_generate_password( 6, false ) );
	}

	/**
	 * Free disk space in the storage folder, in bytes (null when unknown).
	 */
	public static function free_space(): ?int {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$free = @disk_free_space( self::root() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- May be disabled.
		return false === $free ? null : (int) $free;
	}

	/**
	 * Deny web access to a folder (Apache, LiteSpeed, IIS) and hide listings.
	 *
	 * @param string $dir Folder.
	 */
	public static function protect( string $dir ): void {
		$files = array(
			'index.html' => '',
			'.htaccess'  => "# Symelo Backups: private files.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\nOptions -Indexes\n",
			// IIS: request filtering (installed by default) refuses every file with an extension.
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
		);
		foreach ( $files as $name => $contents ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local file in our own folder.
			}
		}
	}

	/**
	 * Write a file atomically (temporary file, then rename).
	 *
	 * @param string $path     Destination.
	 * @param string $contents Contents.
	 */
	public static function write_atomic( string $path, string $contents ): bool {
		$tmp = $path . '.' . wp_generate_password( 8, false ) . '.tmp';
		if ( false === file_put_contents( $tmp, $contents, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local file in our own folder.
			return false;
		}
		if ( ! rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same folder, atomic.
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}

	/**
	 * The uploads folder of the main site (backups are network-wide).
	 */
	public static function uploads_dir(): string {
		if ( is_multisite() && ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			$uploads = wp_get_upload_dir();
			restore_current_blog();
		} else {
			$uploads = wp_get_upload_dir();
		}
		return untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
	}
}
