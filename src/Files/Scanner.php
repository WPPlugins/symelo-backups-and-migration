<?php
/**
 * Finds the files a backup contains.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Files;

use Symelo\Backups\Format\PathGuard;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable walk over the folders of the selected components.
 *
 * Components and their folders:
 * - plugins: WP_PLUGIN_DIR
 * - themes:  every registered theme root
 * - uploads: the uploads folder of the main site
 * - others:  everything else in WP_CONTENT_DIR, including must-use plugins
 *            (WPMU_PLUGIN_DIR, also when it lives elsewhere)
 * - core:    wp-admin, wp-includes and the files directly in ABSPATH
 *
 * Paths are relative to Fs::root(): the WordPress folder, or the folder
 * that holds it and the component folders when those were moved out of it.
 *
 * The restorer sorts archive entries into components the same way
 * (restorer/classes/Paths.php), so what a backup lists as one component is
 * restored as that component. Keep the two in step.
 *
 * The walk is breadth-first. Folders still to visit wait in a queue file,
 * found files go to a list file as JSON lines; the state only holds byte
 * offsets and counters, so memory and state stay small on sites with
 * hundreds of thousands of files. A folder with a huge number of entries
 * is resumed after the entry where the previous request stopped (by name:
 * files added or deleted in between don't shift the others).
 *
 * List lines:
 * - {"p":"wp-content/a.jpg","s":1234,"m":1791818000}  a file to back up
 * - {"p":"wp-content/cache","d":1}                    an empty folder
 * - {"p":"wp-content/link","x":1}                     exists, but was skipped (link, unreadable)
 *
 * Symbolic links are never stored, and only followed when they are the
 * folder of a component itself (uploads on another disk, for example; see
 * can_follow()): its files are listed under the usual path, where a restore
 * puts them back through the link. Unreadable files and folders are skipped
 * with a warning.
 *
 * The state's "lost" names the folders whose files may exist although the
 * walk didn't find them: unreadable folders, links to folders, and component
 * folders that are missing or empty (a disk that isn't mounted). An
 * incremental backup keeps the previous backup's files there instead of
 * recording them as deleted (lost_folder(), BackupJob::diff()).
 */
final class Scanner {

	/**
	 * Stop collecting warning texts after this many (they are still counted).
	 */
	const MAX_WARNINGS = 500;

	/**
	 * File components (database excluded).
	 *
	 * @var string[]
	 */
	private array $components;

	/**
	 * Admin exclusions as one regular expression ('' for none).
	 */
	private string $pattern;

	/**
	 * Excluded extensions (lowercase) as keys.
	 *
	 * @var array<string, bool>
	 */
	private array $extensions;

	private int $max_bytes;

	/**
	 * Relative paths that limit the walk (empty = whole components).
	 *
	 * @var string[]
	 */
	private array $only;

	/**
	 * Always excluded, as one regular expression over relative paths.
	 */
	private string $always;

	/**
	 * Absolute folders that are component roots (normalized) as keys.
	 *
	 * @var array<string, bool>|null
	 */
	private ?array $root_set = null;

	/**
	 * Component roots relative to the file root (Fs::root()) (cached for this request).
	 *
	 * @var array<string, string[]>|null
	 */
	private static ?array $relative_roots = null;

	/**
	 * Listing of the folder being walked (cached for this request).
	 *
	 * @var array{dir: string, entries: string[]|null}|null
	 */
	private ?array $listing = null;

	/**
	 * Constructor.
	 *
	 * @param string[] $components File components.
	 * @param string[] $patterns   Glob patterns relative to the file root (Fs::root()) (* matches across folders).
	 * @param string[] $extensions File extensions to leave out.
	 * @param int      $max_bytes  Leave out bigger files (0 = no limit).
	 * @param string[] $only       Limit the walk to these relative paths (files or folders).
	 */
	public function __construct( array $components, array $patterns, array $extensions, int $max_bytes, array $only = array() ) {
		$this->components = array_values( array_intersect( array( 'plugins', 'themes', 'uploads', 'others', 'core' ), $components ) );
		$this->pattern    = self::compile( $patterns );
		$this->extensions = array();
		foreach ( $extensions as $extension ) {
			$extension = strtolower( ltrim( (string) $extension, '.' ) );
			if ( '' !== $extension ) {
				$this->extensions[ $extension ] = true;
			}
		}
		$this->max_bytes = max( 0, $max_bytes );
		$this->only      = array_values( array_filter( array_map( array( __CLASS__, 'clean_relative' ), $only ) ) );
		$this->always    = self::compile( self::always_excluded() );
	}

	/**
	 * A scanner with the admin's exclusions.
	 *
	 * @param Settings $settings   Settings.
	 * @param string[] $components File components.
	 * @param string[] $only       Limit to these relative paths.
	 */
	public static function from_settings( Settings $settings, array $components, array $only = array() ): self {
		return new self(
			$components,
			(array) $settings->get( 'exclude_paths' ),
			(array) $settings->get( 'exclude_extensions' ),
			(int) $settings->get( 'exclude_larger_than' ) * 1048576,
			$only
		);
	}

	/**
	 * Absolute root folders of each file component.
	 *
	 * @return array<string, string[]>
	 */
	public static function component_roots(): array {
		$content = self::content_dir();
		$abspath = Fs::wp_dir();

		$themes = array();
		foreach ( (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) as $dir ) {
			$themes[] = untrailingslashit( wp_normalize_path( (string) $dir ) );
		}
		if ( ! $themes ) {
			$themes[] = untrailingslashit( wp_normalize_path( get_theme_root() ) );
		}

		$roots = array(
			'core'    => array( $abspath, $abspath . '/wp-admin', $abspath . '/wp-includes' ),
			'plugins' => array( self::plugins_dir() ),
			'themes'  => $themes,
			'uploads' => array( self::uploads_dir() ),
			'others'  => array( $content ),
		);

		// Must-use plugins are "Other content". Inside wp-content (the usual
		// place) the walk of wp-content finds them; elsewhere they need their
		// own root, unless they sit in another component's folder, which then
		// covers them (the restorer would sort them there too).
		$mu      = self::mu_plugins_dir();
		$covered = array_merge( array( $content ), $roots['plugins'], $roots['themes'], $roots['uploads'], array_slice( $roots['core'], 1 ) );
		$inside  = '';
		foreach ( $covered as $dir ) {
			if ( strlen( $dir ) > strlen( $inside ) && ( $mu === $dir || 0 === strpos( $mu, $dir . '/' ) ) ) {
				$inside = $dir;
			}
		}
		// A symbolic link in wp-content also needs its own: the walk only follows component folders.
		if ( '' !== $mu && ( '' === $inside || ( $content === $inside && is_link( $mu ) ) ) ) {
			$roots['others'][] = $mu;
		}

		foreach ( $roots as $component => $dirs ) {
			$roots[ $component ] = array_values( array_unique( array_filter( $dirs ) ) );
		}
		return $roots;
	}

	/**
	 * Everything directly in the plugins or themes folders right now, also
	 * what a backup leaves out (exclusions, links, unreadable files). The
	 * manifest keeps this list (files.present), so a restore can tell a plugin
	 * installed later from one the backup skipped.
	 *
	 * Names the manifest can't hold (not UTF-8, control characters) are left
	 * out: the restorer never deletes those.
	 *
	 * @param string $component plugins or themes.
	 * @return string[]|null Paths relative to the file root (Fs::root()); null when a folder can't be read.
	 */
	public static function installed( string $component ): ?array {
		$found = array();
		foreach ( self::component_roots()[ $component ] ?? array() as $dir ) {
			$folder = Fs::relative( $dir );
			$items  = null !== $folder && is_dir( $dir ) ? @scandir( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable folder returns null.
			if ( false === $items ) {
				return null;
			}
			foreach ( $items as $item ) {
				$path = '' === $folder ? $item : $folder . '/' . $item;
				if ( '.' !== $item && '..' !== $item && preg_match( '//u', $path ) && PathGuard::relative( $path ) === $path ) {
					$found[] = $path;
				}
			}
		}
		return $found;
	}

	/**
	 * Every component folder (absolute), for Fs::root().
	 *
	 * @return string[]
	 */
	public static function component_dirs(): array {
		$dirs = array();
		foreach ( self::component_roots() as $roots ) {
			foreach ( $roots as $dir ) {
				$dirs[] = $dir;
			}
		}
		return $dirs;
	}

	/**
	 * The content folder (WP_CONTENT_DIR, the only way WordPress exposes it), normalized.
	 */
	public static function content_dir(): string {
		return untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
	}

	/**
	 * The plugins folder (WP_PLUGIN_DIR: every plugin's folder, not only
	 * this one's, so plugin_dir_path() doesn't apply), normalized.
	 */
	public static function plugins_dir(): string {
		return untrailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
	}

	/**
	 * The must-use plugins folder (WPMU_PLUGIN_DIR), normalized.
	 */
	public static function mu_plugins_dir(): string {
		return untrailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
	}

	/**
	 * The component a path belongs to: the one whose folder holds it most
	 * specifically ('' when no component covers it). Matches how the walk
	 * assigns files and how the restorer sorts them.
	 *
	 * @param string $relative Path relative to the file root (Fs::root()).
	 */
	public static function component_of( string $relative ): string {
		$core   = Fs::core_dir();
		$best   = '';
		$length = -1;
		foreach ( self::relative_roots() as $component => $dirs ) {
			foreach ( $dirs as $index => $dir ) {
				if ( 'core' === $component && 0 === $index ) {
					// The WordPress folder only holds core's own files directly.
					$name = '' === $core ? $relative : ( 0 === strpos( $relative, $core . '/' ) ? substr( $relative, strlen( $core ) + 1 ) : '/' );
					if ( false === strpos( $name, '/' ) && $length < 0 ) {
						$best   = $component;
						$length = 0;
					}
					continue;
				}
				if ( strlen( $dir ) > $length && ( $relative === $dir || 0 === strpos( $relative, $dir . '/' ) ) ) {
					$best   = $component;
					$length = strlen( $dir );
				}
			}
		}
		return $best;
	}

	/**
	 * Component roots relative to the file root (Fs::root()).
	 *
	 * @return array<string, string[]>
	 */
	private static function relative_roots(): array {
		if ( null === self::$relative_roots ) {
			self::$relative_roots = array();
			foreach ( self::component_roots() as $component => $dirs ) {
				foreach ( $dirs as $dir ) {
					$rel = Fs::relative( $dir );
					if ( null !== $rel ) {
						self::$relative_roots[ $component ][] = $rel;
					}
				}
			}
		}
		return self::$relative_roots;
	}

	/**
	 * Whether a path lies in the folders of this scanner's components (so a
	 * file missing from the walk was really deleted, rather than being part
	 * of a component this backup doesn't include).
	 *
	 * @param string $relative Path relative to the file root (Fs::root()).
	 */
	public function covers( string $relative ): bool {
		if ( $this->only ) {
			foreach ( $this->only as $path ) {
				if ( $relative === $path || 0 === strpos( $relative, $path . '/' ) ) {
					return true;
				}
			}
			return false;
		}
		return in_array( self::component_of( $relative ), $this->components, true );
	}

	/**
	 * Uploads folder of the main site (absolute, normalized).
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

	/**
	 * Walk until the deadline.
	 *
	 * @param array<string, mixed> $state     State from the previous call ([] at first).
	 * @param string               $list_file List file to append to.
	 * @param float                $deadline  microtime(true) to stop by.
	 * @return array<string, mixed> State: done, files, bytes, dirs, skipped, warnings (new since
	 *                              the last call; the caller empties it), warned (total), lost
	 *                              (folder => whether its subfolders are lost too, see lost_folder()).
	 */
	public function run( array $state, string $list_file, float $deadline ): array {
		$state += array(
			'started'      => false,
			'done'         => false,
			'queue_size'   => 0,
			'queue_offset' => 0,
			'list_size'    => 0,
			'current'      => null,
			'files'        => 0,
			'bytes'        => 0,
			'dirs'         => 0,
			'skipped'      => 0,
			'warnings'     => array(),
			'warned'       => 0,
			'lost'         => array(),
		);
		if ( $state['done'] ) {
			return $state;
		}

		$queue_file = $list_file . '.queue';
		$queue      = Fs::open_append( $queue_file, (int) $state['queue_size'] );
		$out        = Fs::open_append( $list_file, (int) $state['list_size'] );

		try {
			if ( ! $state['started'] ) {
				foreach ( $this->start_items( $state ) as $item ) {
					Fs::write( $queue, Fs::json_line( $item ) );
				}
				$state['started'] = true;
			}

			$this->walk( $state, $queue, $out, $queue_file, $deadline );
		} finally {
			fflush( $queue );
			fflush( $out );
			$state['queue_size'] = (int) ftell( $queue );
			$state['list_size']  = (int) ftell( $out );
			Fs::close( $queue );
			Fs::close( $out );
		}

		if ( $state['done'] ) {
			Fs::delete( $queue_file );
		}
		return $state;
	}

	/**
	 * The folder in a finished walk's "lost" list that a path belongs to.
	 * Component folders are walked on their own: the plugins folder isn't
	 * lost because wp-content around it is.
	 *
	 * @param array<string, mixed> $lost     Folder => whether its subfolders are lost too.
	 * @param string               $relative Path relative to the file root (Fs::root()).
	 * @return string|null The folder ('' is the file root), or null when the walk covered the path.
	 */
	public static function lost_folder( array $lost, string $relative ): ?string {
		$folder = $relative;
		$direct = true;
		$roots  = $lost ? array_merge( ...array_values( self::relative_roots() ) ) : array();
		while ( $lost && '' !== $folder ) {
			$cut    = strrpos( $folder, '/' );
			$folder = false === $cut ? '' : substr( $folder, 0, $cut );
			if ( isset( $lost[ $folder ] ) && ( $direct || $lost[ $folder ] ) ) {
				return $folder;
			}
			if ( in_array( $folder, $roots, true ) ) {
				return null;
			}
			$direct = false;
		}
		return null;
	}

	/**
	 * Whether a relative path is left out by the exclusions.
	 *
	 * @param string $relative      Path relative to the file root (Fs::root()).
	 * @param bool   $is_dir        Whether it is a folder.
	 * @param int    $size          File size (files only).
	 * @param bool   $check_parents Also test each parent folder (when the path
	 *                              didn't come from a walk that already did).
	 */
	public function excluded( string $relative, bool $is_dir, int $size = 0, bool $check_parents = false ): bool {
		$paths = array( $relative );
		if ( $check_parents ) {
			$parent = $relative;
			while ( false !== strpos( $parent, '/' ) ) {
				$parent  = substr( $parent, 0, (int) strrpos( $parent, '/' ) );
				$paths[] = $parent;
			}
		}

		foreach ( $paths as $path ) {
			if ( ( '' !== $this->always && preg_match( $this->always, $path ) ) || ( '' !== $this->pattern && preg_match( $this->pattern, $path ) ) ) {
				return true;
			}
		}

		if ( $is_dir ) {
			return false;
		}

		if ( $this->extensions ) {
			$dot = strrpos( $relative, '.' );
			if ( false !== $dot && isset( $this->extensions[ strtolower( substr( $relative, $dot + 1 ) ) ] ) ) {
				return true;
			}
		}

		return $this->max_bytes > 0 && $size > $this->max_bytes;
	}

	/**
	 * Paths that are never backed up: the backups themselves, restore and
	 * recovery tools, and files that would break a restored site.
	 *
	 * @return string[] Glob patterns relative to the file root (Fs::root()).
	 */
	public static function always_excluded(): array {
		// Working folders of installers from versions before 1.0.18, wherever they are, and a recovery file with its working folder.
		$core     = Fs::core_dir();
		$core     = '' === $core ? '' : $core . '/';
		$patterns = array( $core . 'wp-config.php', $core . '.maintenance', 'symelo-installer-data*', '*/symelo-installer-data*', $core . 'symelo-recovery*.php', $core . 'symelo-recovery-data-*' );

		$storage = Fs::relative( Storage::root() );
		if ( null !== $storage && '' !== $storage ) {
			$patterns[] = $storage;
		}

		$uploads = Fs::relative( self::uploads_dir() );
		if ( null !== $uploads && '' !== $uploads ) {
			$patterns[] = $uploads . '/' . Storage::PREFIX . '*';
		}

		$content = Fs::relative( self::content_dir() );
		if ( null !== $content && '' !== $content ) {
			$patterns[] = $content . '/symelo-restore-*';
			$patterns[] = $content . '/symelo-recovery';
		}

		return $patterns;
	}

	/**
	 * The first queue items: component roots (or the "only" paths).
	 *
	 * @param array<string, mixed> $state State (warnings are added).
	 * @return array<int, array<string, mixed>>
	 */
	private function start_items( array &$state ): array {
		$items = array();
		$root  = Fs::root();

		if ( $this->only ) {
			foreach ( $this->only as $relative ) {
				$absolute = $root . '/' . $relative;
				if ( is_link( $absolute ) ) {
					$this->warn_link( $state, $relative );
					continue;
				}
				if ( ! is_dir( $absolute ) && ! is_file( $absolute ) ) {
					continue;
				}
				$items[] = array(
					'd'    => $absolute,
					'rel'  => $relative,
					'r'    => true,
					'root' => true,
					'f'    => is_file( $absolute ),
				);
			}
			return $items;
		}

		$roots = self::component_roots();
		foreach ( $this->components as $component ) {
			foreach ( $roots[ $component ] as $index => $dir ) {
				$relative = Fs::relative( $dir );
				if ( null === $relative ) {
					$this->warn(
						$state,
						sprintf(
							/* translators: %s: folder path */
							__( 'The folder %s shares no parent folder with the WordPress folder, so it was not backed up.', 'symelo-backups-and-migration' ),
							$dir
						)
					);
					continue;
				}
				// The WordPress folder itself only contributes its own files.
				$recursive = ! ( 'core' === $component && 0 === $index );
				// Linked wp-admin and wp-includes belong to a WordPress shared by several sites: not this one's to restore.
				if ( is_link( $dir ) && ( ( 'core' === $component && $recursive ) || ! $this->can_follow( $dir ) ) ) {
					$this->warn(
						$state,
						sprintf(
							/* translators: %s: folder path */
							__( 'The folder %s was not backed up: it is a symbolic link to a folder that is missing, shared, or also holds other parts of the site.', 'symelo-backups-and-migration' ),
							'' !== $relative ? $relative : $dir
						)
					);
					$state['lost'][ $relative ] = $recursive;
					continue;
				}
				if ( ! is_dir( $dir ) ) {
					$state['lost'][ $relative ] = $recursive;
					continue;
				}
				$items[] = array(
					'd'    => $dir,
					'rel'  => $relative,
					'r'    => $recursive,
					'root' => true,
				);
			}
		}
		return $items;
	}

	/**
	 * Whether a component folder that is a symbolic link can be walked: not
	 * when it is broken, nor when the folder it points to also holds another
	 * component's folder or the backups, which would then be stored twice
	 * under names the exclusions don't know.
	 *
	 * @param string $dir Component folder (absolute, normalized).
	 */
	private function can_follow( string $dir ): bool {
		$target = realpath( $dir );
		if ( false === $target || ! is_dir( $target ) ) {
			return false;
		}
		$target = untrailingslashit( wp_normalize_path( $target ) );
		$others = array_map( 'strval', array_keys( $this->root_set() ) );
		foreach ( array_merge( $others, array( untrailingslashit( wp_normalize_path( Storage::root() ) ) ) ) as $other ) {
			if ( $other === $dir || 0 === strpos( $other, $dir . '/' ) ) {
				continue; // Below the link itself: known by its usual path.
			}
			$real = realpath( $other );
			$real = false === $real ? '' : untrailingslashit( wp_normalize_path( $real ) );
			if ( '' !== $real && ( $real === $target || 0 === strpos( $real, $target . '/' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Process queue items until the deadline or the end.
	 *
	 * @param array<string, mixed> $state      State.
	 * @param resource             $queue      Queue (append handle).
	 * @param resource             $out        List (append handle).
	 * @param string               $queue_file Queue file (for reading).
	 * @param float                $deadline   Deadline.
	 */
	private function walk( array &$state, $queue, $out, string $queue_file, float $deadline ): void {
		$reader = Fs::open_read( $queue_file );
		if ( null === $reader ) {
			throw new \RuntimeException( 'The list of folders to scan could not be read.' );
		}

		$checked = 0;
		try {
			while ( true ) {
				if ( null === $state['current'] ) {
					if ( microtime( true ) >= $deadline ) {
						return;
					}
					fflush( $queue );
					fseek( $reader, (int) $state['queue_offset'] );
					$line = fgets( $reader );
					if ( false === $line || "\n" !== substr( $line, -1 ) ) {
						$state['done'] = true;
						return;
					}
					$state['queue_offset'] += strlen( $line );
					$item                   = json_decode( $line, true );
					if ( ! is_array( $item ) || empty( $item['d'] ) ) {
						continue;
					}

					if ( ! empty( $item['f'] ) ) {
						// A single file given in "only".
						$this->add_file( $state, $out, (string) $item['d'], (string) $item['rel'] );
						continue;
					}

					$state['current'] = array(
						'dir'  => (string) $item['d'],
						'rel'  => (string) $item['rel'],
						'r'    => ! empty( $item['r'] ),
						'root' => ! empty( $item['root'] ),
						'i'    => 0,
						'last' => '',
						'kept' => 0,
					);
				}

				$current = $state['current'];
				$entries = $this->entries( $current['dir'] );
				if ( null === $entries ) {
					$this->warn(
						$state,
						sprintf(
							/* translators: %s: folder path */
							__( 'The folder %s could not be read and was skipped.', 'symelo-backups-and-migration' ),
							'' !== $current['rel'] ? $current['rel'] : '/'
						)
					);
					clearstatcache( true, $current['dir'] );
					if ( is_dir( $current['dir'] ) || ( $current['root'] && ! $this->only ) ) {
						$state['lost'][ $current['rel'] ] = $current['r'];
					}
					$state['current'] = null;
					continue;
				}

				$count = count( $entries );
				for ( $i = self::resume_at( $entries, $current ); $i < $count; $i++ ) {
					++$checked;
					if ( 0 === $checked % 200 && microtime( true ) >= $deadline ) {
						$state['current']['i']    = $i;
						$state['current']['last'] = $i > 0 ? bin2hex( $entries[ $i - 1 ] ) : ''; // Hex: names may not be UTF-8.
						return;
					}
					$kept = $this->entry( $state, $queue, $out, $current, $entries[ $i ] );
					if ( $kept ) {
						++$state['current']['kept'];
					}
				}

				// Folder finished. Keep empty folders, so they exist after a restore.
				if ( 0 === (int) $state['current']['kept'] && ! $current['root'] && '' !== $current['rel'] ) {
					Fs::write(
						$out,
						Fs::json_line(
							array(
								'p' => $current['rel'],
								'd' => 1,
							)
						)
					);
				}
				if ( 0 === (int) $state['current']['kept'] && $current['root'] && ! $this->only ) {
					// Emptied, or a disk that isn't mounted: nobody can tell from here.
					$state['lost'][ $current['rel'] ] = $current['r'];
				}
				++$state['dirs'];
				$state['current'] = null;
				$this->listing    = null;
			}
		} finally {
			Fs::close( $reader );
		}
	}

	/**
	 * Where to continue in a folder's entries.
	 *
	 * @param string[]             $entries Entries, sorted by bytes.
	 * @param array<string, mixed> $current Folder being walked: last (the last entry handled, hex) and i
	 *                                      (its position, all that versions before 1.0.16 saved).
	 */
	private static function resume_at( array $entries, array $current ): int {
		$last = (string) hex2bin( (string) ( $current['last'] ?? '' ) );
		if ( '' === $last ) {
			return (int) $current['i'];
		}
		$found = array_search( $last, $entries, true );
		if ( false !== $found ) {
			return (int) $found + 1;
		}
		// Deleted since: the first one after it.
		foreach ( $entries as $i => $name ) {
			if ( strcmp( $name, $last ) > 0 ) {
				return (int) $i;
			}
		}
		return count( $entries );
	}

	/**
	 * Handle one folder entry.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param resource             $queue   Queue handle.
	 * @param resource             $out    List handle.
	 * @param array<string, mixed> $current Folder being walked.
	 * @param string               $name    Entry name.
	 * @return bool Whether something was kept (file listed or folder queued).
	 */
	private function entry( array &$state, $queue, $out, array $current, string $name ): bool {
		$absolute = $current['dir'] . '/' . $name;
		$relative = '' !== $current['rel'] ? $current['rel'] . '/' . $name : $name;

		if ( ! self::valid_name( $name ) || PathGuard::relative( $relative ) !== $relative ) {
			$this->warn(
				$state,
				sprintf(
					/* translators: %s: file path */
					__( 'Skipped %s: its name contains characters that can\'t be stored safely.', 'symelo-backups-and-migration' ),
					self::printable( $relative )
				)
			);
			return false;
		}

		if ( is_link( $absolute ) ) {
			if ( isset( $this->root_set()[ $absolute ] ) ) {
				return false; // A component's folder: start_items() follows it.
			}
			if ( ! $this->excluded( $relative, false ) ) {
				$this->warn_link( $state, $relative );
				if ( is_dir( $absolute ) ) {
					$state['lost'][ $relative ] = true;
				}
				Fs::write(
					$out,
					Fs::json_line(
						array(
							'p' => $relative,
							'x' => 1,
						)
					)
				);
			}
			return false;
		}

		if ( is_dir( $absolute ) ) {
			if ( ! $current['r'] || isset( $this->root_set()[ $absolute ] ) ) {
				return false;
			}
			if ( $this->excluded( $relative, true ) ) {
				++$state['skipped'];
				return false;
			}
			Fs::write(
				$queue,
				Fs::json_line(
					array(
						'd'   => $absolute,
						'rel' => $relative,
						'r'   => true,
					)
				)
			);
			return true;
		}

		return $this->add_file( $state, $out, $absolute, $relative );
	}

	/**
	 * List a file (after the exclusion checks).
	 *
	 * @param array<string, mixed> $state    State.
	 * @param resource             $out     List handle.
	 * @param string               $absolute Absolute path.
	 * @param string               $relative Relative path.
	 * @return bool Whether it was listed.
	 */
	private function add_file( array &$state, $out, string $absolute, string $relative ): bool {
		if ( ! is_file( $absolute ) ) {
			return false; // Sockets, pipes, vanished files.
		}

		$size  = (int) @filesize( $absolute ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked below.
		$mtime = (int) @filemtime( $absolute ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked below.

		if ( $this->excluded( $relative, false, $size ) ) {
			++$state['skipped'];
			return false;
		}

		if ( ! is_readable( $absolute ) ) {
			$this->warn(
				$state,
				sprintf(
					/* translators: %s: file path */
					__( 'Skipped %s: the web server isn\'t allowed to read it.', 'symelo-backups-and-migration' ),
					$relative
				)
			);
			Fs::write(
				$out,
				Fs::json_line(
					array(
						'p' => $relative,
						'x' => 1,
					)
				)
			);
			return false;
		}

		Fs::write(
			$out,
			Fs::json_line(
				array(
					'p' => $relative,
					's' => $size,
					'm' => $mtime,
				)
			)
		);
		++$state['files'];
		$state['bytes'] += $size;
		return true;
	}

	/**
	 * Sorted entries of a folder (null when unreadable).
	 *
	 * @param string $dir Folder.
	 * @return string[]|null
	 */
	private function entries( string $dir ): ?array {
		if ( null !== $this->listing && $this->listing['dir'] === $dir ) {
			return $this->listing['entries'];
		}

		$entries = is_readable( $dir ) ? @scandir( $dir, SCANDIR_SORT_ASCENDING ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable folders become a warning.
		if ( false === $entries ) {
			$entries = null;
		} else {
			$entries = array_values(
				array_filter(
					$entries,
					static function ( $name ) {
						return '.' !== $name && '..' !== $name;
					}
				)
			);
			sort( $entries, SORT_STRING ); // By bytes, whatever the locale: resume_at() compares the same way.
		}

		$this->listing = array(
			'dir'     => $dir,
			'entries' => $entries,
		);
		return $entries;
	}

	/**
	 * Every component root (absolute, normalized) as keys.
	 *
	 * @return array<string, bool>
	 */
	private function root_set(): array {
		if ( null === $this->root_set ) {
			$this->root_set = array();
			foreach ( self::component_roots() as $dirs ) {
				foreach ( $dirs as $dir ) {
					$this->root_set[ $dir ] = true;
				}
			}
		}
		return $this->root_set;
	}

	/**
	 * Warn about a symbolic link that isn't followed.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param string               $relative Relative path.
	 */
	private function warn_link( array &$state, string $relative ): void {
		$this->warn(
			$state,
			sprintf(
				/* translators: %s: file or folder path */
				__( 'Skipped %s: it is a symbolic link. Links aren\'t backed up; back up what they point to separately if needed.', 'symelo-backups-and-migration' ),
				$relative
			)
		);
	}

	/**
	 * Record a warning.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param string               $message Message.
	 */
	private function warn( array &$state, string $message ): void {
		++$state['warned'];
		if ( $state['warned'] <= self::MAX_WARNINGS ) {
			$state['warnings'][] = $message;
		}
	}

	/**
	 * Whether a file name can be stored (valid UTF-8, no control characters
	 * or backslashes, which archives and restores can't handle safely).
	 *
	 * @param string $name File name.
	 */
	private static function valid_name( string $name ): bool {
		return '' !== $name && 1 === preg_match( '//u', $name ) && ! preg_match( '/[\x00-\x1F\x7F\\\\]/', $name );
	}

	/**
	 * A path made safe to show in a message.
	 *
	 * @param string $path Path.
	 */
	private static function printable( string $path ): string {
		return (string) preg_replace( '/[^\x20-\x7E]/', '?', $path );
	}

	/**
	 * Normalize a relative path ('' when unsafe).
	 *
	 * @param mixed $path Path.
	 */
	private static function clean_relative( $path ): string {
		$path = trim( wp_normalize_path( (string) $path ), '/' );
		if ( '' === $path || false !== strpos( $path, '..' ) || false !== strpos( $path, "\0" ) ) {
			return '';
		}
		return $path;
	}

	/**
	 * Turn glob patterns into one anchored regular expression. "*" matches
	 * any characters including "/", "?" one character.
	 *
	 * @param string[] $patterns Patterns.
	 */
	private static function compile( array $patterns ): string {
		$parts = array();
		foreach ( $patterns as $pattern ) {
			$pattern = trim( wp_normalize_path( (string) $pattern ), '/' );
			if ( '' === $pattern ) {
				continue;
			}
			$parts[] = str_replace( array( '\*', '\?' ), array( '.*', '.' ), preg_quote( $pattern, '#' ) );
		}
		return $parts ? '#^(?:' . implode( '|', $parts ) . ')$#' : '';
	}
}
