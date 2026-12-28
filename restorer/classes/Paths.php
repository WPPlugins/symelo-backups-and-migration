<?php
/**
 * Which part of the site a path belongs to, and which paths are off limits.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

use Symelo\Backups\Format\PathGuard;

/**
 * Archive entry names are relative to the site's file root with forward
 * slashes: the WordPress folder (ABSPATH), or, when the backed-up site kept
 * wp-content or other component folders outside it, the folder holding both
 * (the manifest's core_dir is then the WordPress folder's path inside it,
 * e.g. "wp"). Components map to path prefixes, using the folder names
 * recorded in the manifest:
 *
 * - plugins, themes, uploads: their folders (plugins_dir, themes_dir, uploads_dir)
 * - others:   everything else in wp-content (must-use plugins too), and other
 *             folders in the WordPress folder
 * - core:     wp-admin/, wp-includes/ and the files directly in the WordPress folder
 * - config:   wp-config.php itself, never extracted
 * - meta:     symelo-meta/ (wp-config.php of the old site in backups before 1.0.14, never extracted)
 *
 * The backup side (src/Files/Scanner.php) assigns files to components by
 * the same rule, so a component is restored exactly as it was backed up.
 *
 * Protected paths (the restorer's own files, the backup storage folder,
 * .maintenance and wp-config.php) are never
 * extracted over or deleted. Comparisons ignore case, so a differently cased
 * name can't slip past on case-insensitive file systems.
 */
final class Paths {

	/**
	 * Component => manifest site key of its folder.
	 */
	const FOLDERS = array(
		'plugins' => 'plugins_dir',
		'themes'  => 'themes_dir',
		'uploads' => 'uploads_dir',
	);

	const DEFAULTS = array(
		'content_dir' => 'wp-content',
		'plugins_dir' => 'wp-content/plugins',
		'themes_dir'  => 'wp-content/themes',
		'uploads_dir' => 'wp-content/uploads',
	);

	private string $root;

	/**
	 * The WordPress folder relative to the root ('' when they are the same).
	 */
	private string $core;

	/**
	 * Component => folder relative to the root (as recorded), longest first.
	 *
	 * @var array<string, string>
	 */
	private array $folders = array();

	private string $content;

	/**
	 * Protected names (lowercase).
	 *
	 * @var array<string, true>
	 */
	private array $exact = array();

	/**
	 * Protected prefixes (lowercase); a folder prefix ends with "/".
	 *
	 * @var string[]
	 */
	private array $prefixes = array();

	/**
	 * Whether the backup's layout fits this WordPress folder (see fits()).
	 */
	private bool $fits = true;

	/**
	 * Constructor.
	 *
	 * @param string               $wp   WordPress folder (absolute).
	 * @param array<string, mixed> $site The manifest's "site" object.
	 */
	public function __construct( string $wp, array $site ) {
		$wp   = Fs::untrail( Fs::normalize( $wp ) );
		$core = isset( $site['core_dir'] ) && is_string( $site['core_dir'] ) ? trim( Fs::normalize( $site['core_dir'] ), '/' ) : '';
		$core = '' === $core ? '' : PathGuard::relative( $core );
		$tail = '/' . (string) $core;

		$this->root = $wp;
		$this->core = '';
		if ( null === $core ) {
			$this->fits = false;
		} elseif ( '' !== $core ) {
			// The files start in the folder that holds WordPress: strip the
			// WordPress folder's path inside it from this site's folder.
			if ( strtolower( substr( $wp, -strlen( $tail ) ) ) === strtolower( $tail ) && strlen( $wp ) > strlen( $tail ) + 1 ) {
				$this->root = substr( $wp, 0, -strlen( $tail ) );
				$this->core = $core;
			} else {
				$this->fits = false;
			}
		}
		$this->content = self::folder( $site, 'content_dir' );
		foreach ( self::FOLDERS as $component => $key ) {
			$this->folders[ $component ] = self::folder( $site, $key );
		}
		uasort(
			$this->folders,
			static function ( string $a, string $b ): int {
				return strlen( $b ) - strlen( $a );
			}
		);

		$prefix                                   = '' === $this->core ? '' : strtolower( $this->core ) . '/';
		$this->exact[ $prefix . 'wp-config.php' ] = true;
		$this->exact[ $prefix . '.maintenance' ]  = true;
		$content                                  = strtolower( $this->content );
		$this->prefixes[]                         = $content . '/symelo-restore-';
		$this->prefixes[]                         = $content . '/symelo-recovery/';
		$this->prefixes[]                         = strtolower( $this->folders['uploads'] ) . '/symelo-backups-';
	}

	/**
	 * Whether the backup's files can be restored here: false when the backup
	 * kept WordPress in a subfolder (core_dir) that this site's WordPress
	 * folder doesn't end with. component() then places nothing.
	 */
	public function fits(): bool {
		return $this->fits;
	}

	/**
	 * The folder archive entry names start from (no trailing slash): the
	 * WordPress folder, or the folder that holds it (see the class comment).
	 */
	public function root(): string {
		return $this->root;
	}

	/**
	 * The WordPress folder (no trailing slash).
	 */
	public function wp(): string {
		return '' === $this->core ? $this->root : $this->root . '/' . $this->core;
	}

	/**
	 * Folder of a component relative to the root (core: the WordPress folder, usually '').
	 *
	 * @param string $component Component.
	 */
	public function folder_of( string $component ): string {
		if ( 'others' === $component ) {
			return $this->content;
		}
		if ( 'core' === $component ) {
			return $this->core;
		}
		return $this->folders[ $component ] ?? '';
	}

	/**
	 * Component of a normalized relative path.
	 *
	 * @param string $rel Relative path (from PathGuard::relative()).
	 */
	public function component( string $rel ): string {
		if ( ! $this->fits ) {
			return '';
		}
		$lower = strtolower( $rel );
		if ( self::under( $lower, 'symelo-meta' ) ) {
			return 'meta';
		}
		$core = strtolower( $this->core );
		if ( '' !== $core ) {
			// Inside the WordPress folder, the same rules as below apply to
			// the rest of the path; outside it only the component folders count.
			$in_wp = self::under( $lower, $core );
			$lower = $in_wp ? ltrim( (string) substr( $lower, strlen( $core ) ), '/' ) : $lower;
		} else {
			$in_wp = true;
		}
		if ( $in_wp && 'wp-config.php' === $lower ) {
			return 'config';
		}
		$full = strtolower( $rel );
		foreach ( $this->folders as $component => $folder ) {
			if ( self::under( $full, strtolower( $folder ) ) ) {
				return $component;
			}
		}
		if ( self::under( $full, strtolower( $this->content ) ) ) {
			return 'others';
		}
		if ( ! $in_wp || '' === $lower ) {
			return '';
		}
		if ( false === strpos( $lower, '/' ) || self::under( $lower, 'wp-admin' ) || self::under( $lower, 'wp-includes' ) ) {
			return 'core';
		}
		return 'others';
	}

	/**
	 * Whether a path holds code WordPress loads on every request: core files,
	 * must-use plugins and drop-ins (PHP files directly in wp-content). A
	 * restore inside WordPress stages these and moves them into place at the
	 * end, so its own requests never load a half-restored mix.
	 *
	 * @param string $rel Normalized relative path.
	 */
	public function is_late( string $rel ): bool {
		$component = $this->component( $rel );
		if ( 'core' === $component ) {
			return true;
		}
		if ( 'others' !== $component ) {
			return false;
		}
		$lower   = strtolower( $rel );
		$content = strtolower( $this->content );
		if ( self::under( $lower, $content . '/mu-plugins' ) ) {
			return true;
		}
		if ( 0 !== strpos( $lower, $content . '/' ) ) {
			return false;
		}
		$name = (string) substr( $lower, strlen( $content ) + 1 );
		return false === strpos( $name, '/' ) && '.php' === substr( $name, -4 );
	}

	/**
	 * Protect a single relative name.
	 *
	 * @param string $rel Relative path.
	 */
	public function protect_name( string $rel ): void {
		$rel = trim( Fs::normalize( $rel ), '/' );
		if ( '' !== $rel ) {
			$this->exact[ strtolower( $rel ) ] = true;
		}
	}

	/**
	 * Protect a folder (and everything below it) given relative to the root.
	 *
	 * @param string $rel Relative folder.
	 */
	public function protect_prefix( string $rel ): void {
		$rel = trim( Fs::normalize( $rel ), '/' );
		if ( '' !== $rel && null !== PathGuard::relative( $rel ) ) {
			$this->prefixes[] = strtolower( $rel ) . '/';
		}
	}

	/**
	 * Protect an absolute file or folder when it lies inside the root.
	 *
	 * @param string $absolute Absolute path.
	 * @param bool   $folder   Whether it's a folder (protects everything below it).
	 */
	public function protect_absolute( string $absolute, bool $folder ): void {
		$rel = $this->relative( $absolute );
		if ( null === $rel || '' === $rel ) {
			return;
		}
		if ( $folder ) {
			$this->prefixes[] = strtolower( $rel ) . '/';
		} else {
			$this->exact[ strtolower( $rel ) ] = true;
		}
	}

	/**
	 * Whether a relative path must not be written or deleted.
	 *
	 * @param string $rel Relative path.
	 */
	public function is_protected( string $rel ): bool {
		$lower = strtolower( trim( $rel, '/' ) );
		if ( isset( $this->exact[ $lower ] ) ) {
			return true;
		}
		foreach ( $this->prefixes as $prefix ) {
			if ( 0 === strpos( $lower . '/', $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Absolute path of a relative one, refusing anything outside the root.
	 *
	 * @param string $rel Relative path.
	 */
	public function absolute( string $rel ): string {
		return PathGuard::join( $this->root, $rel );
	}

	/**
	 * Path relative to the root, or null when outside it.
	 *
	 * @param string $absolute Absolute path.
	 */
	public function relative( string $absolute ): ?string {
		$root = Fs::real( $this->root );
		$path = Fs::real( $absolute );
		if ( '' === $root || '' === $path ) {
			return null;
		}
		if ( $path === $root ) {
			return '';
		}
		$root = Fs::untrail( $root ) . '/';
		return 0 === strpos( $path, $root ) ? substr( $path, strlen( $root ) ) : null;
	}

	/**
	 * A folder from the manifest, validated, relative to the root.
	 *
	 * @param array<string, mixed> $site Manifest site.
	 * @param string               $key  Key.
	 */
	private static function folder( array $site, string $key ): string {
		$value = isset( $site[ $key ] ) && is_string( $site[ $key ] ) ? trim( Fs::normalize( $site[ $key ] ), '/' ) : '';
		$value = '' !== $value ? PathGuard::relative( $value ) : null;
		return null !== $value && '' !== $value ? $value : self::DEFAULTS[ $key ];
	}

	/**
	 * Whether a lowercase path is a folder or lies inside it.
	 *
	 * @param string $path   Lowercase relative path.
	 * @param string $folder Lowercase relative folder.
	 */
	private static function under( string $path, string $folder ): bool {
		return '' !== $folder && ( $path === $folder || 0 === strpos( $path, $folder . '/' ) );
	}
}
