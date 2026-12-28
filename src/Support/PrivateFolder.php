<?php
/**
 * Folders outside the web root, for files the web server must never send.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Support;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Files\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Finds a place for private files where no web server configuration can
 * serve them: the folder that contains the site's web root (for example
 * /home/user above /home/user/public_html), or a folder the admin names in
 * wp-config.php.
 *
 * Folders created there carry a tag derived from the WordPress folder and
 * the site ID, so several sites that share the same parent folder never
 * pick up each other's files. They are found by name, never by a database
 * option, so restoring an older database doesn't lose them.
 */
final class PrivateFolder {

	/**
	 * Files that mean a folder is served by a web server itself.
	 */
	const WEB_ROOT_FILES = array( 'index.php', 'index.html', 'index.htm', 'wp-load.php', 'wp-settings.php' );

	/**
	 * Parent folders to use, the admin's choice (a constant) first.
	 *
	 * @param string $constant Name of the wp-config.php constant.
	 * @return string[] Normalized absolute folders without trailing slash.
	 */
	public static function parents( string $constant ): array {
		$parents = array();
		$chosen  = self::chosen( $constant );
		if ( '' !== $chosen ) {
			$parents[] = $chosen;
		}
		$automatic = self::automatic_parent();
		if ( null !== $automatic && ! in_array( $automatic, $parents, true ) ) {
			$parents[] = $automatic;
		}
		return $parents;
	}

	/**
	 * The folder the admin set in wp-config.php ('' when none).
	 *
	 * @param string $constant Constant name.
	 */
	public static function chosen( string $constant ): string {
		if ( ! defined( $constant ) ) {
			return '';
		}
		$value = constant( $constant );
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return '';
		}
		return untrailingslashit( wp_normalize_path( trim( $value ) ) );
	}

	/**
	 * The folder that contains the web root, or null when it can't be
	 * worked out (WordPress served through an alias, the web root is the
	 * file system root).
	 */
	public static function automatic_parent(): ?string {
		$web_root = self::web_root();
		if ( null === $web_root ) {
			return null;
		}
		$parent = wp_normalize_path( dirname( $web_root ) );
		if ( '' === $parent || '.' === $parent || $parent === $web_root || '/' === $parent || preg_match( '#^[a-z]:/?$#i', $parent ) ) {
			return null;
		}
		return untrailingslashit( $parent );
	}

	/**
	 * The site's web root: the WordPress folder, minus the path of the
	 * WordPress address (WordPress in its own sub-folder).
	 */
	public static function web_root(): ?string {
		$abspath = Fs::wp_dir();
		$url     = is_multisite() ? get_site_url( get_main_site_id() ) : get_site_url();
		$path    = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' === $path ) {
			return '' === $abspath ? null : $abspath;
		}
		$suffix = '/' . $path;
		if ( strlen( $abspath ) <= strlen( $suffix ) || substr( $abspath, -strlen( $suffix ) ) !== $suffix ) {
			return null;
		}
		return substr( $abspath, 0, -strlen( $suffix ) );
	}

	/**
	 * Why a parent folder can't take private files ('' when it can).
	 *
	 * @param string $folder    Folder.
	 * @param bool   $automatic Found automatically (checked more strictly than the admin's choice).
	 * @return string missing, not_writable, web_root or ''.
	 */
	public static function problem( string $folder, bool $automatic ): string {
		$parent = untrailingslashit( wp_normalize_path( $folder ) );
		if ( '' === $parent || ! path_is_absolute( $parent ) || preg_match( '#(^|/)\.\.?(/|$)#', $parent ) || ! @is_dir( $parent ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid the check.
			return 'missing';
		}
		if ( ! wp_is_writable( $parent ) ) {
			return 'not_writable';
		}
		if ( ! $automatic ) {
			return '';
		}

		$real = wp_normalize_path( (string) realpath( $parent ) );
		foreach ( self::web_folders() as $web ) {
			if ( $real === $web || 0 === strpos( $real . '/', $web . '/' ) ) {
				return 'web_root';
			}
		}
		foreach ( self::WEB_ROOT_FILES as $file ) {
			if ( @file_exists( $parent . '/' . $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid the check.
				return 'web_root';
			}
		}
		return '';
	}

	/**
	 * Whether a path is outside every folder the web server is known to
	 * serve (the WordPress folder, wp-content, uploads, the document root).
	 *
	 * @param string $path Folder or file.
	 */
	public static function is_outside_web( string $path ): bool {
		$real = realpath( $path );
		$real = wp_normalize_path( false === $real ? $path : $real );
		foreach ( self::web_folders() as $web ) {
			if ( $real === $web || 0 === strpos( $real, $web . '/' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A tag for this site (WordPress folder and site ID).
	 *
	 * @param int $site Site ID (0: none, for network-wide files).
	 */
	public static function tag( int $site = 0 ): string {
		return substr( hash( 'sha256', Fs::wp_dir() . '|' . $site ), 0, 8 );
	}

	/**
	 * The first existing folder named {prefix}* in one of the parents.
	 *
	 * @param string[] $parents Parent folders.
	 * @param string   $prefix  Name prefix (with the site tag).
	 */
	public static function find( array $parents, string $prefix ): ?string {
		foreach ( $parents as $parent ) {
			$found = @glob( $parent . '/' . $prefix . '*', GLOB_ONLYDIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid the parent.
			if ( ! is_array( $found ) || ! $found ) {
				continue;
			}
			sort( $found );
			foreach ( $found as $dir ) {
				if ( ! is_link( $dir ) ) {
					return untrailingslashit( wp_normalize_path( $dir ) );
				}
			}
		}
		return null;
	}

	/**
	 * Where to move private files: the admin's folder when set, else the
	 * automatic one when it passes the checks.
	 *
	 * @param string $constant Constant name.
	 * @return array{parent: string, problem: string} parent '' when there is none.
	 */
	public static function target( string $constant ): array {
		$chosen = self::chosen( $constant );
		if ( '' !== $chosen ) {
			return array(
				'parent'  => $chosen,
				'problem' => self::problem( $chosen, false ),
			);
		}
		$automatic = self::automatic_parent();
		if ( null === $automatic ) {
			return array(
				'parent'  => '',
				'problem' => 'no_parent',
			);
		}
		return array(
			'parent'  => $automatic,
			'problem' => self::problem( $automatic, true ),
		);
	}

	/**
	 * Move a folder (same file system only: rename() is atomic, a copy of
	 * gigabytes in a web request isn't).
	 *
	 * @param string $from Existing folder.
	 * @param string $to   New path (must not exist).
	 */
	public static function move( string $from, string $to ): bool {
		if ( ! is_dir( $from ) || is_link( $from ) || file_exists( $to ) ) {
			return false;
		}
		return @rename( $from, $to ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- Atomic move of our own folder; fails across file systems.
	}

	/**
	 * A plain-language reason for a problem code.
	 *
	 * @param string $problem Code from problem() or target().
	 * @param string $folder  The folder.
	 */
	public static function describe( string $problem, string $folder ): string {
		$parent = $folder;
		switch ( $problem ) {
			case 'no_parent':
				return __( 'The folder above the site\'s web root couldn\'t be worked out.', 'symelo-backups-and-migration' );
			case 'missing':
				/* translators: %s: folder path */
				return sprintf( __( '%s doesn\'t exist or PHP isn\'t allowed to use it (open_basedir).', 'symelo-backups-and-migration' ), $parent );
			case 'not_writable':
				/* translators: %s: folder path */
				return sprintf( __( 'PHP can\'t write to %s.', 'symelo-backups-and-migration' ), $parent );
			case 'web_root':
				/* translators: %s: folder path */
				return sprintf( __( '%s looks like a folder the web server serves too.', 'symelo-backups-and-migration' ), $parent );
			case 'move_failed':
				/* translators: %s: folder path */
				return sprintf( __( 'The folder couldn\'t be moved to %s (it may be on another disk).', 'symelo-backups-and-migration' ), $parent );
			case 'busy':
				return __( 'A backup, restore or other task was running; the move is tried again later.', 'symelo-backups-and-migration' );
		}
		return '';
	}

	/**
	 * Real paths of the folders the web server serves.
	 *
	 * @return string[]
	 */
	private static function web_folders(): array {
		$folders = array( Fs::wp_dir(), Scanner::content_dir() );
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['basedir'] ) ) {
			$folders[] = (string) $uploads['basedir'];
		}
		$web_root = self::web_root();
		if ( null !== $web_root ) {
			$folders[] = $web_root;
		}
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$folders[] = sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) );
		}

		$real = array();
		foreach ( $folders as $folder ) {
			$resolved = realpath( $folder );
			$path     = untrailingslashit( wp_normalize_path( false === $resolved ? $folder : $resolved ) );
			if ( '' !== $path ) {
				$real[] = $path;
			}
		}
		return array_values( array_unique( $real ) );
	}
}
