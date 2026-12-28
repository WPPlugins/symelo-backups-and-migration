<?php
/**
 * The work of each restore step.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

use Symelo\Backups\Format\BlockReader;
use Symelo\Backups\Format\Db;
use Symelo\Backups\Format\FileIndex;
use Symelo\Backups\Format\FormatException;
use Symelo\Backups\Format\PathGuard;
use Symelo\Backups\Format\SearchReplace;
use Symelo\Backups\Format\SqlImporter;
use Symelo\Backups\Format\TarReader;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shared with the recovery file, which runs without WordPress; messages are plain text, caught by Restorer\App and sent as JSON or escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Shared with the recovery file, which runs without WordPress; streams files that can be several GB.

/**
 * Every step works until the deadline, keeps its progress in $st (saved by
 * the Runner between requests) and returns true when it's finished. Running
 * a step again from its saved state continues where it stopped; starting it
 * over (empty state) is always safe too.
 *
 * Steps: verify (checksums), maintenance, files (extract, then each
 * incremental's deleted list), cleanup (delete_extra), database, replace
 * (search-replace), finish (permalinks, maintenance off). complete() then
 * removes the restorer itself.
 *
 * Inside WordPress (a Host, see Host): core files, must-use plugins and
 * drop-ins are extracted into the restore's staging folder and the
 * database into staged tables (SqlImporter's stage option); finish moves
 * the staged files into place and swaps the tables in (SqlImporter::swap()).
 * The database steps only run with a host: the recovery file restores
 * files only (verify, files, cleanup, finish) and has no database code.
 */
final class Steps {

	const HASH_CHUNK = 8388608;

	/**
	 * Prefix of staged tables ("sbt" + 6 hex characters of the site's table
	 * prefix + "_"), so sites sharing a database never touch each other's.
	 *
	 * @param string $table_prefix The site's table prefix.
	 */
	public static function stage_prefix( string $table_prefix ): string {
		return 'sbt' . substr( md5( $table_prefix ), 0, 6 ) . '_';
	}

	/**
	 * Prefix of replaced tables until they are dropped (see stage_prefix()).
	 *
	 * @param string $table_prefix The site's table prefix.
	 */
	public static function old_prefix( string $table_prefix ): string {
		return 'sbo' . substr( md5( $table_prefix ), 0, 6 ) . '_';
	}

	/**
	 * The option names (site option names on multisite) of WordPress's
	 * stored keys and salts, which backups leave out (Format\Dumper::SALT_NAMES).
	 */
	const SALT_NAMES   = array( 'auth_key', 'auth_salt', 'secure_auth_key', 'secure_auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secret_key' );
	const MAX_WARNINGS = 200;

	private Runner $runner;
	private Context $context;

	/**
	 * Job.
	 *
	 * @var array<string, mixed>
	 */
	private array $job;

	private ?Paths $paths = null;
	private ?Db $db       = null;

	/**
	 * Whether the database server ignores the case of table names (null: not asked yet).
	 */
	private ?bool $ignores_case = null;

	/**
	 * Path => whether the file is encrypted.
	 *
	 * @var array<string, bool>
	 */
	private array $encrypted = array();

	/**
	 * Constructor.
	 *
	 * @param Runner               $runner  Runner (log, progress, memory).
	 * @param Context              $context Request context.
	 * @param array<string, mixed> $job     Job.
	 */
	public function __construct( Runner $runner, Context $context, array $job ) {
		$this->runner  = $runner;
		$this->context = $context;
		$this->job     = $job;
	}

	/**
	 * Work on a step until it's done or the deadline passes.
	 *
	 * @param string               $step     Step ID.
	 * @param array<string, mixed> $st       Step state (updated).
	 * @param float                $deadline microtime(true) to stop by.
	 * @return bool Whether the step is finished.
	 * @throws RestorerException For an unknown step.
	 */
	public function run( string $step, array &$st, float $deadline ): bool {
		switch ( $step ) {
			case 'verify':
				return $this->verify( $st, $deadline );
			case 'maintenance':
				return $this->maintenance_on();
			case 'files':
				return $this->files( $st, $deadline );
			case 'cleanup':
				return $this->cleanup( $st, $deadline );
			case 'database':
				return $this->database( $st, $deadline );
			case 'replace':
				return $this->replace( $st, $deadline );
			case 'finish':
				return $this->finish( $st, $deadline );
		}
		throw new RestorerException( 'Unknown step: ' . $step );
	}

	/**
	 * Refresh the maintenance mode while the restore runs: the host's ends
	 * 15 minutes after the last step.
	 */
	public function keep_maintenance(): void {
		if ( $this->runner->recall( 'maintenance' ) && null !== $this->context->host ) {
			$this->context->host->maintenance();
		}
	}

	/**
	 * After the last step: remove the restorer (restore) or the recovery
	 * file and its working folder (recovery).
	 *
	 * @return array{url: string, notes: string[]} What the done page shows.
	 */
	public function complete(): array {
		$notes = array(
			in_array( 'database', $this->job['components'], true )
				? 'If WordPress asks you to log in, use your login from the time of the backup.'
				: 'The database wasn\'t changed: logins, posts and settings are as they were. If the site needs the database of this backup too, restore it on the Backups screen now that WordPress loads again.',
		);

		$failed = (int) $this->runner->recall( 'failed_files' ) + (int) $this->runner->recall( 'failed_late' );
		if ( $failed > 0 ) {
			array_unshift( $notes, sprintf( '%s couldn\'t be written. Copy the log below, correct the permissions of the folders it names, then restore the files again.', 1 === $failed ? 'One file' : number_format( $failed ) . ' files' ) );
		}

		if ( 'restore' === $this->context->mode ) {
			$this->mark_imported();
			$this->remove_restorer();
		} else {
			$notes = array_merge( $notes, $this->finish_recovery() );
		}

		return array(
			'url'      => (string) $this->job['return_url'],
			'notes'    => $notes,
			'failed'   => $failed,
			'warnings' => (int) $this->runner->recall( 'warned' ),
		);
	}

	/**
	 * Restore mode: note in each package folder of the import folder that
	 * the import finished (import/{id}/.imported with the time), so
	 * WordPress deletes the package a week later. Paths come from the plan.
	 */
	private function mark_imported(): void {
		foreach ( $this->job['backups'] as $backup ) {
			$dir   = $this->job['storage'] . '/import/' . (string) $backup['id'];
			$files = array_merge( array( $backup['files']['database'] ), (array) $backup['files']['parts'] );
			foreach ( $files as $file ) {
				if ( is_string( $file ) && 0 === strpos( Fs::normalize( $file ), $dir . '/' ) && is_dir( $dir ) ) {
					@file_put_contents( $dir . '/.imported', (string) time() );
					break;
				}
			}
		}
	}

	/**
	 * Compare the backup files with the checksums in the manifest.
	 *
	 * @param array<string, mixed> $st       Step state.
	 * @param float                $deadline Deadline.
	 * @throws RestorerException When a file doesn't match.
	 */
	private function verify( array &$st, float $deadline ): bool {
		$files = Planner::file_list( $this->job );
		$total = 0;
		foreach ( $files as $file ) {
			$total += max( 0, $file['size'] );
		}
		$count = count( $files );

		while ( (int) ( $st['i'] ?? 0 ) < $count ) {
			$i    = (int) ( $st['i'] ?? 0 );
			$file = $files[ $i ];
			$name = basename( $file['path'] );

			if ( '' === $file['sha256'] ) {
				$this->runner->log( sprintf( '%s has no checksum in the backup, so it was not checked.', $name ), 'warning' );
			} elseif ( isset( $st['oneshot'] ) && $st['oneshot'] === $i ) {
				// The previous request ran out of time checking this file in one go.
				$this->runner->log( sprintf( 'The checksum of %s could not be checked within the server\'s time limit. Its size is correct, so the restore continues.', $name ), 'warning' );
			} else {
				$hash = $this->hash_file( $file['path'], $i, $st, $deadline );
				if ( null === $hash ) {
					$this->runner->progress( ( (int) ( $st['bytes'] ?? 0 ) + (int) ( $st['offset'] ?? 0 ) ) / max( 1, $total ), sprintf( 'Checking %s', $name ) );
					return false;
				}
				if ( ! hash_equals( $file['sha256'], $hash ) ) {
					// "Try again" checks the file (a new copy, perhaps) from its start.
					unset( $st['offset'], $st['ctx'], $st['oneshot'] );
					throw new RestorerException(
						sprintf( 'The backup file %s is damaged: its checksum doesn\'t match.', $name ),
						'Download this backup to the server again, or choose another backup.'
					);
				}
				$this->runner->log( sprintf( 'Checked %s.', $name ) );
			}

			$st['bytes'] = (int) ( $st['bytes'] ?? 0 ) + max( 0, $file['size'] );
			$st['i']     = $i + 1;
			unset( $st['offset'], $st['ctx'], $st['oneshot'] );
			$this->runner->progress( $st['bytes'] / max( 1, $total ), sprintf( 'Checking %s', $name ) );
		}
		return true;
	}

	/**
	 * SHA-256 of a file, across requests where PHP allows it.
	 *
	 * @param string               $path     File.
	 * @param int                  $index    Index of the file in the list.
	 * @param array<string, mixed> $st       Step state (offset, ctx, oneshot).
	 * @param float                $deadline Deadline.
	 * @return string|null Hex hash, or null when it continues in the next request.
	 * @throws RestorerException When the file can't be read.
	 */
	private function hash_file( string $path, int $index, array &$st, float $deadline ): ?string {
		$context = null;
		$offset  = (int) ( $st['offset'] ?? 0 );
		if ( $offset > 0 && is_string( $st['ctx'] ?? null ) ) {
			// A paused SHA-256 (PHP 8.0+ can serialize HashContext). Only HashContext is allowed, and the state comes from the restore's own encrypted state file.
			$context = @unserialize( (string) base64_decode( $st['ctx'] ), array( 'allowed_classes' => array( 'HashContext' ) ) );
		}
		if ( ! $context instanceof \HashContext ) {
			$context = hash_init( 'sha256' );
			$offset  = 0;
		}

		$handle = @fopen( $path, 'rb' );
		if ( ! $handle ) {
			throw new RestorerException( sprintf( 'The backup file %s could not be opened.', basename( $path ) ), 'Check that the web server can read it.' );
		}
		if ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) {
			$context = hash_init( 'sha256' );
			$offset  = 0;
		}

		while ( ! feof( $handle ) ) {
			$data = fread( $handle, self::HASH_CHUNK );
			if ( false === $data ) {
				fclose( $handle );
				throw new RestorerException( sprintf( 'The backup file %s could not be read.', basename( $path ) ), 'Check the file and try again.' );
			}
			hash_update( $context, $data );
			$offset += strlen( $data );

			if ( microtime( true ) >= $deadline && ! feof( $handle ) ) {
				if ( self::hash_resumable() ) {
					fclose( $handle );
					$st['ctx']    = base64_encode( serialize( $context ) );
					$st['offset'] = $offset;
					return null;
				}
				if ( ! isset( $st['oneshot'] ) ) {
					// PHP 7 can't pause a checksum. Remember the attempt, then finish the file in this request.
					$st['oneshot'] = $index;
					$this->runner->checkpoint( $st );
				}
				if ( function_exists( 'set_time_limit' ) ) {
					@set_time_limit( 60 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- PHP 7 can't pause a checksum, so this file is finished in one request: each further 8 MB chunk gets 60 seconds (a bounded limit, renewed only while reading); the function may be disabled.
				}
			}
		}
		fclose( $handle );
		return hash_final( $context );
	}

	/**
	 * Turn on the host's maintenance mode (restores inside WordPress only;
	 * Runner::plan_steps() plans this step only for them).
	 */
	private function maintenance_on(): bool {
		if ( null === $this->context->host ) {
			return true;
		}
		$this->context->host->maintenance();
		$this->runner->remember( 'maintenance', true );
		$this->runner->log( 'Maintenance mode is on: visitors see a short "briefly unavailable" message, and only this restore runs on the site.' );
		return true;
	}

	/**
	 * Extract the archive parts of every backup in the chain, each followed by
	 * its list of deleted files.
	 *
	 * @param array<string, mixed> $st       Step state.
	 * @param float                $deadline Deadline.
	 */
	private function files( array &$st, float $deadline ): bool {
		$paths    = $this->paths();
		$selected = array_flip( array_intersect( Planner::FILE_PARTS, $this->job['components'] ) );
		$filter   = static function ( string $name ) use ( $paths, $selected ): bool {
			$rel = PathGuard::relative( $name );
			if ( null === $rel ) {
				return false;
			}
			$component = $paths->component( $rel );
			return isset( $selected[ $component ] ) && ! $paths->is_protected( $rel );
		};

		$backups = $this->job['backups'];
		$chain   = count( $backups );
		$total   = $this->total_entries();
		$stage   = $this->stage_dir();
		$fresh   = 0 === (int) ( $st['b'] ?? 0 ) && 0 === (int) ( $st['p'] ?? 0 ) && ! isset( $st['tar'] );
		$work    = $this->context->store->parts( $fresh );
		$late    = null;
		if ( '' !== $stage ) {
			// Inside WordPress: code it loads on every request waits in the staging folder.
			$late = function ( string $name ) use ( $paths ): bool {
				$rel = PathGuard::relative( $name );
				if ( null === $rel || ! $paths->is_late( $rel ) ) {
					return false;
				}
				$this->late_restore( $rel );
				return true;
			};
		}
		if ( $fresh ) {
			$this->runner->remember( 'failed_files', 0 );
			$this->runner->remember( 'late_deleted', array() );
		}

		while ( (int) ( $st['b'] ?? 0 ) < $chain ) {
			$b      = (int) ( $st['b'] ?? 0 );
			$backup = $backups[ $b ];
			$parts  = $backup['files']['parts'];
			$p      = (int) ( $st['p'] ?? 0 );

			if ( $p < count( $parts ) ) {
				if ( microtime( true ) >= $deadline ) {
					return false;
				}
				$path      = $parts[ $p ];
				$tar       = TarReader::open( $path, $this->secret( $path ), is_array( $st['tar'] ?? null ) ? $st['tar'] : array() );
				$result    = $tar->extract( $paths->root(), $work, $deadline, $filter, $stage, $late );
				$st['tar'] = $result;
				$this->warnings( $tar->warnings(), $st );

				$label = $chain > 1
					? sprintf( 'Restoring files: backup %1$d of %2$d, part %3$d of %4$d', $b + 1, $chain, $p + 1, count( $parts ) )
					: sprintf( 'Restoring files: part %1$d of %2$d', $p + 1, count( $parts ) );
				$this->runner->progress( ( (int) ( $st['entries'] ?? 0 ) + (int) ( $result['entries'] ?? 0 ) ) / max( 1, $total ), $label );

				if ( empty( $result['done'] ) ) {
					return false;
				}
				$listed        = (int) ( $backup['manifest']['files']['parts'][ $p ]['entries'] ?? 0 );
				$st['entries'] = (int) ( $st['entries'] ?? 0 ) + max( $listed, (int) ( $result['entries'] ?? 0 ) );
				$st['p']       = $p + 1;
				$this->runner->remember( 'failed_files', (int) $this->runner->recall( 'failed_files' ) + (int) ( $result['failed'] ?? 0 ) );
				unset( $st['tar'] );
				$this->runner->log( sprintf( 'Restored %s.', basename( $path ) ) );
				continue;
			}

			if ( ! $this->apply_deleted( $backup, $st, $deadline ) ) {
				return false;
			}
			$st['b'] = $b + 1;
			$st['p'] = 0;
			$st['d'] = 0;
		}
		// Temporary files of slices that ended before their state was saved.
		Fs::delete_tree( $work );
		return true;
	}

	/**
	 * Delete the files an incremental backup recorded as removed.
	 *
	 * @param array<string, mixed> $backup   Backup of the chain.
	 * @param array<string, mixed> $st       Step state (d = position in the list).
	 * @param float                $deadline Deadline.
	 */
	private function apply_deleted( array $backup, array &$st, float $deadline ): bool {
		$deleted = $backup['manifest']['files']['deleted'] ?? array();
		$deleted = is_array( $deleted ) ? array_values( $deleted ) : array();
		$count   = count( $deleted );
		$paths   = $this->paths();
		$removed = 0;

		for ( $i = (int) ( $st['d'] ?? 0 ); $i < $count; $i++ ) {
			if ( 0 === $i % 200 && microtime( true ) >= $deadline ) {
				$st['d'] = $i;
				return false;
			}
			$rel = is_string( $deleted[ $i ] ) ? PathGuard::relative( $deleted[ $i ] ) : null;
			if ( null === $rel || '' === $rel || $paths->is_protected( $rel ) ) {
				continue;
			}
			$component = $paths->component( $rel );
			if ( ! in_array( $component, $this->job['components'], true ) ) {
				continue;
			}
			if ( '' !== $this->stage_dir() && $paths->is_late( $rel ) ) {
				// Staged: drop the staged copy; finish deletes the live file.
				$this->late_delete( $rel );
				continue;
			}
			try {
				$file = $paths->absolute( $rel );
			} catch ( FormatException $e ) {
				continue;
			}
			if ( ! is_file( $file ) && ! is_link( $file ) ) {
				continue;
			}
			if ( @unlink( $file ) ) {
				++$removed;
				$this->prune( dirname( $file ), $component );
			} else {
				$this->warnings( array( sprintf( 'Couldn\'t delete %s, which isn\'t part of the backup any more (check the folder permissions).', $rel ) ), $st );
			}
		}
		$st['d'] = $count;
		if ( $removed > 0 ) {
			$this->runner->log( sprintf( 'Removed %1$d files that were deleted before backup %2$s.', $removed, $backup['id'] ) );
		}
		return true;
	}

	/**
	 * Remove plugins and themes installed after the backup was made
	 * (delete_extra): whole ones only, never anything inside a plugin or theme
	 * of the backup, and never what the backup left out. The backup lists
	 * everything that was in the two folders (files.present); without that
	 * list (made before 1.0.17) nothing is removed.
	 *
	 * @param array<string, mixed> $st       Step state (queue = paths still to remove).
	 * @param float                $deadline Deadline.
	 */
	private function cleanup( array &$st, float $deadline ): bool {
		$paths = $this->paths();
		if ( ! isset( $st['queue'] ) ) {
			$st['queue']   = $this->installed_later();
			$st['removed'] = 0;
			// A plugin half removed can't be recognized as one: the list is made once.
			$this->runner->checkpoint( $st );
		}

		while ( $st['queue'] ) {
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
			$rel = (string) end( $st['queue'] );
			if ( Fs::delete_tree( $paths->absolute( $rel ), $deadline ) ) {
				++$st['removed'];
				$this->runner->log( sprintf( 'Removed %s (installed after the backup was made).', $rel ) );
			} elseif ( microtime( true ) >= $deadline ) {
				return false;
			} else {
				$this->runner->log( sprintf( 'Could not remove %s.', $rel ), 'warning' );
			}
			array_pop( $st['queue'] );
		}

		$this->runner->log( sprintf( 'Removed %d plugins and themes installed after the backup was made.', (int) $st['removed'] ) );
		return true;
	}

	/**
	 * Plugins and themes on the site that weren't there when the backup was
	 * made. Anything in doubt stays: links, protected paths, names the backup
	 * can't record, and files or folders that aren't a plugin or theme.
	 *
	 * @return string[] Paths relative to the root.
	 */
	private function installed_later(): array {
		$paths   = $this->paths();
		$last    = end( $this->job['backups'] );
		$index   = $last['files']['index'];
		$targets = array_intersect( array( 'plugins', 'themes' ), Planner::available( $last['manifest'] ), $this->job['components'] );
		if ( null === $index || ! is_file( $index ) ) {
			$this->runner->log( 'The backup has no file list, so no plugins or themes were removed.', 'warning' );
			return array();
		}

		// Lowercase paths directly in the two folders that the backup holds.
		$held = array_fill_keys( $targets, array() );
		foreach ( array_keys( FileIndex::load( $index, $this->secret( $index ) ) ) as $path ) {
			$rel       = PathGuard::relative( (string) $path );
			$component = null === $rel ? '' : $paths->component( $rel );
			if ( ! isset( $held[ $component ] ) ) {
				continue;
			}
			$depth = substr_count( $paths->folder_of( $component ), '/' ) + 2;
			$top   = implode( '/', array_slice( explode( '/', strtolower( (string) $rel ) ), 0, $depth ) );

			$held[ $component ][ $top ] = 1;
		}

		$extra = array();
		foreach ( $targets as $component ) {
			$present = $last['manifest']['files']['present'][ $component ] ?? null;
			$folder  = $paths->folder_of( $component );
			if ( ! is_array( $present ) || ! $present || ! $held[ $component ] ) {
				$this->runner->log( sprintf( 'The backup doesn\'t say which %s were installed when it was made, so none were removed.', $component ), 'warning' );
				continue;
			}
			$dir = $paths->absolute( $folder );
			if ( is_link( $dir ) ) {
				// Other sites may use the folder it points to.
				$this->runner->log( sprintf( '%s is a symbolic link, so nothing was removed there.', $folder ), 'warning' );
				continue;
			}
			$present = array_flip( array_map( 'strtolower', array_filter( $present, 'is_string' ) ) );
			$items   = is_dir( $dir ) ? @scandir( $dir ) : false;
			foreach ( false === $items ? array() : $items as $item ) {
				$rel   = $folder . '/' . $item;
				$lower = strtolower( $rel );
				if ( '.' === $item || '..' === $item || isset( $held[ $component ][ $lower ] ) ) {
					continue;
				}
				if ( isset( $present[ $lower ] ) ) {
					$this->runner->log( sprintf( 'Kept %s: it was there when the backup was made, but the backup left it out.', $rel ) );
					continue;
				}
				if ( ! preg_match( '//u', $rel ) || PathGuard::relative( $rel ) !== $rel || $paths->is_protected( $rel ) || is_link( $dir . '/' . $item ) ) {
					continue;
				}
				if ( self::is_extension( $component, $dir . '/' . $item ) ) {
					$extra[] = $rel;
				} else {
					$this->runner->log( sprintf( 'Kept %s: it isn\'t in the backup, but it isn\'t a plugin or theme either.', $rel ) );
				}
			}
		}
		return $extra;
	}

	/**
	 * Whether a path is a plugin (a PHP file with a "Plugin Name" header, or a
	 * folder with one) or a theme (a folder whose style.css has a "Theme Name").
	 *
	 * @param string $component plugins or themes.
	 * @param string $path      Absolute path.
	 */
	private static function is_extension( string $component, string $path ): bool {
		if ( 'themes' === $component ) {
			return self::has_header( $path . '/style.css', 'Theme Name' );
		}
		$files = array( $path );
		if ( is_dir( $path ) ) {
			$files = array();
			$items = @scandir( $path );
			foreach ( false === $items ? array() : $items as $item ) {
				$files[] = $path . '/' . $item;
			}
		}
		foreach ( $files as $file ) {
			if ( '.php' === strtolower( substr( $file, -4 ) ) && self::has_header( $file, 'Plugin Name' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a file has a WordPress header, looked for like get_file_data()
	 * does (in the first 8 KB).
	 *
	 * @param string $file File.
	 * @param string $name Header name.
	 */
	private static function has_header( string $file, string $name ): bool {
		$start = is_file( $file ) ? @file_get_contents( $file, false, null, 0, 8192 ) : false;
		return false !== $start && 1 === preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':[ \t]*\S/mi', str_replace( "\r", "\n", $start ) );
	}

	/**
	 * Import the newest database dump of the chain.
	 *
	 * @param array<string, mixed> $st       Step state.
	 * @param float                $deadline Deadline.
	 */
	private function database( array &$st, float $deadline ): bool {
		$backup = Planner::database_backup( $this->job );
		if ( null === $backup ) {
			return true;
		}
		$path       = (string) $backup['files']['database'];
		$old_prefix = (string) ( $backup['manifest']['site']['table_prefix'] ?? '' );
		$new_prefix = (string) $this->job['new_prefix'];
		$db         = $this->db();
		$state      = is_array( $st['importer'] ?? null ) ? $st['importer'] : array();

		if ( empty( $state['done'] ) ) {
			if ( ! $state ) {
				$this->runner->log( sprintf( 'Importing %s.', basename( $path ) ) );
				if ( '' !== $old_prefix && $old_prefix !== $new_prefix ) {
					$this->runner->log( sprintf( 'Table prefix: %1$s becomes %2$s.', $old_prefix, $new_prefix ) );
				}
				if ( '' !== $this->stage() ) {
					$dropped = SqlImporter::drop_staged( $db, $this->stage() );
					if ( $dropped > 0 ) {
						$this->runner->log( sprintf( 'Removed %d unfinished tables of an earlier restore.', $dropped ) );
					}
					$this->runner->log( 'The tables are imported next to the current ones; they replace them in the last step.' );
				}
			}
			$importer = SqlImporter::open(
				$db,
				$path,
				$this->secret( $path ),
				array(
					'old_prefix'  => '' !== $old_prefix ? $old_prefix : $new_prefix,
					'new_prefix'  => $new_prefix,
					'skip_tables' => array(),
					'stage'       => $this->stage(),
				),
				$state
			);
			$runner   = $this->runner;
			$state    = $importer->run(
				$state,
				$deadline,
				// Saved before any statement of this slice runs: if PHP dies during the slice, the
				// importer sees "in_slice" next time and imports the current table again from its start.
				static function ( array $saved ) use ( &$st, $runner ): void {
					$st['importer'] = $saved;
					$runner->checkpoint( $st );
				}
			);
			$st['importer'] = $state;
			$this->warnings( $state['warnings'] ?? array(), $st );

			$this->database_progress( $backup, (string) ( $state['table'] ?? '' ), $old_prefix, $new_prefix );
			if ( empty( $state['done'] ) ) {
				return false;
			}
			$this->runner->log( sprintf( 'Imported the database (%d statements).', (int) ( $state['statements'] ?? 0 ) ) );
		}

		if ( empty( $st['keys'] ) && '' !== $old_prefix && $old_prefix !== $new_prefix ) {
			SqlImporter::fix_prefix_keys( $db, $old_prefix, $new_prefix, $this->stage() );
			$this->runner->log( 'Renamed the user roles and user settings for the new table prefix.' );
		}
		$st['keys'] = true;
		if ( '' !== $this->stage() ) {
			$this->runner->remember( 'staged', (array) ( $state['staged'] ?? array() ) );
			$this->runner->remember( 'views', array_values( (array) ( $state['views'] ?? array() ) ) );
		}
		$this->runner->remember( 'database', true );
		return true;
	}

	/**
	 * Replace old addresses and paths in the restored tables.
	 *
	 * Progress counts rows (the manifest's row counts), so the bar and the
	 * label move inside a big table too, and every table with changes gets a
	 * log line: a long table no longer looks like a stalled page.
	 *
	 * @param array<string, mixed> $st       Step state.
	 * @param float                $deadline Deadline.
	 */
	private function replace( array &$st, float $deadline ): bool {
		$db    = $this->db();
		$pairs = Planner::pairs( $this->job['replace'] );

		if ( $pairs ) {
			if ( ! isset( $st['tables'] ) ) {
				$sizes           = $this->manifest_tables();
				$st['tables']    = $this->replace_tables( $db, $sizes );
				$st['sizes']     = array();
				$st['i']         = 0;
				$st['changed']   = 0;
				$st['done_rows'] = 0;
				foreach ( $st['tables'] as $table ) {
					$st['sizes'][ $table ] = (int) ( $sizes[ $table ] ?? 0 );
				}
				foreach ( $pairs as $pair ) {
					$this->runner->log( sprintf( 'Replacing "%1$s" with "%2$s".', $pair[0], $pair[1] ) );
				}
			}

			$map = array();
			foreach ( $pairs as $pair ) {
				$map[ $pair[0] ] = $pair[1];
			}
			$search = new SearchReplace( $map );
			$skip   = $this->job['skip_columns'];
			$tables = (array) $st['tables'];
			$count  = count( $tables );
			$total  = (int) array_sum( (array) ( $st['sizes'] ?? array() ) );

			while ( $st['i'] < $count ) {
				if ( microtime( true ) >= $deadline ) {
					return false;
				}
				$table  = (string) $tables[ $st['i'] ];
				$actual = $this->actual_table( $table );
				$size   = (int) ( $st['sizes'][ $table ] ?? 0 );
				if ( ! isset( $st['table'] ) ) {
					$st['table_started'] = time();
				}
				$state       = $search->run_table( $db, $actual, is_array( $st['table'] ?? null ) ? $st['table'] : array(), $deadline, $skip[ $table ] ?? array() );
				$st['table'] = $state;
				$this->warnings( $state['warnings'] ?? array(), $st );
				$this->replace_progress( $st, $table, $state, $size, $total, $count );
				if ( empty( $state['done'] ) ) {
					return false;
				}

				$changed          = (int) ( $state['changed'] ?? 0 );
				$took             = time() - (int) ( $st['table_started'] ?? time() );
				$st['changed']   += $changed;
				$st['done_rows'] += $size;
				if ( $changed > 0 || $took >= 30 ) {
					$this->runner->log(
						sprintf(
							'%1$s: updated %2$s of %3$s rows%4$s.',
							$table,
							number_format( $changed ),
							number_format( (int) ( $state['rows'] ?? 0 ) ),
							$took >= 10 ? sprintf( ' in %s', self::duration( $took ) ) : ''
						)
					);
				}
				++$st['i'];
				unset( $st['table'], $st['table_started'] );
			}
			if ( empty( $st['logged'] ) ) {
				$this->runner->log( sprintf( 'Updated %1$d rows in %2$d tables.', (int) $st['changed'], $count ) );
				$st['logged'] = true;
			}
		}

		return true;
	}

	/**
	 * Progress of the address update: by rows when the manifest knows them,
	 * otherwise by tables.
	 *
	 * @param array<string, mixed> $st    Step state.
	 * @param string               $table Current table.
	 * @param array<string, mixed> $state Its search-replace state.
	 * @param int                  $size  Its rows (0 = unknown).
	 * @param int                  $total Rows of all tables.
	 * @param int                  $count Number of tables.
	 */
	private function replace_progress( array $st, string $table, array $state, int $size, int $total, int $count ): void {
		$rows   = (int) ( $state['rows'] ?? 0 );
		$number = (int) $st['i'] + 1;
		if ( $total > 0 ) {
			$fraction = ( (int) $st['done_rows'] + min( $rows, $size ) ) / $total;
		} else {
			$fraction = (int) $st['i'] / max( 1, $count );
		}
		if ( $size > 0 ) {
			$label = sprintf( 'Updating addresses: %1$s (table %2$d of %3$d), %4$s of %5$s rows', $table, $number, $count, number_format( min( $rows, $size ) ), number_format( $size ) );
		} elseif ( $rows > 0 ) {
			$label = sprintf( 'Updating addresses: %1$s (table %2$d of %3$d), %4$s rows checked', $table, $number, $count, number_format( $rows ) );
		} else {
			$label = sprintf( 'Updating addresses: %1$s (table %2$d of %3$d)', $table, $number, $count );
		}
		$this->runner->progress( $fraction, $label );
	}

	/**
	 * "2 min 5 s".
	 *
	 * @param int $seconds Seconds.
	 */
	private static function duration( int $seconds ): string {
		$minutes = intdiv( $seconds, 60 );
		return $minutes > 0 ? sprintf( '%1$d min %2$d s', $minutes, $seconds % 60 ) : sprintf( '%d s', $seconds );
	}

	/**
	 * Last changes to the site, then maintenance off. Inside WordPress also
	 * the staged files go into place and the staged tables are swapped in;
	 * running this step again after an interruption is safe (the swap only
	 * renames tables that are still staged).
	 *
	 * @param array<string, mixed> $st       Step state.
	 * @param float                $deadline Deadline.
	 */
	private function finish( array &$st, float $deadline ): bool {
		if ( empty( $st['options'] ) && $this->runner->recall( 'database' ) ) {
			$this->reset_options();
			$st['options'] = true;
			$this->runner->checkpoint( $st );
		}

		$host = $this->context->host;
		if ( null !== $host ) {
			if ( ! $this->place( $st, $deadline ) ) {
				return false;
			}
			$replaced = (bool) $this->runner->recall( 'database' );
			if ( $replaced && empty( $st['swapped'] ) ) {
				$db = $this->db();
				$this->keep_salts( $db );
				$warnings      = SqlImporter::swap( $db, (array) $this->runner->recall( 'staged' ), (array) $this->runner->recall( 'views' ), self::old_prefix( (string) $this->job['new_prefix'] ) );
				$st['swapped'] = true;
				$this->runner->checkpoint( $st );
				$this->warnings( $warnings, $st );
				$this->runner->log( 'Replaced the database tables with the restored ones.' );
				$host->flush();
			}
			if ( function_exists( 'opcache_reset' ) ) {
				@opcache_reset();
			}
			$host->release( $replaced );
			$this->runner->remember( 'maintenance', false );
			$this->runner->log( 'Maintenance mode is off.' );
			return true;
		}

		// Recovery file: hosts that don't check file times would otherwise run the old code.
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset();
		}
		return true;
	}

	/**
	 * Inside WordPress: move the staged files (core, must-use plugins,
	 * drop-ins) into place (Fs::place(): a rename, atomic when the storage
	 * folder is on the same file system), then delete the ones the backup
	 * chain recorded as deleted. Safe to repeat: files that aren't staged any
	 * more are in place already.
	 *
	 * @param array<string, mixed> $st       Step state (place = position, placed = count).
	 * @param float                $deadline Deadline.
	 * @throws FormatException IO when a file couldn't be written completely (it stays staged).
	 */
	private function place( array &$st, float $deadline ): bool {
		$stage = $this->stage_dir();
		if ( '' === $stage || ! empty( $st['place_done'] ) || $this->runner->recall( 'place_done' ) ) {
			return true;
		}
		$store = $this->context->store;
		$key   = $this->context->key;
		if ( ! isset( $st['place'] ) ) {
			$files = array();
			if ( is_dir( $stage ) ) {
				$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $stage, \FilesystemIterator::SKIP_DOTS ) );
				foreach ( $items as $item ) {
					if ( $item->isLink() || ! $item->isFile() ) {
						continue;
					}
					$files[] = substr( Fs::normalize( $item->getPathname() ), strlen( $stage ) + 1 );
				}
			}
			sort( $files );
			$store->write( 'place', array( 'files' => $files ), $key );
			$st['place']  = 0;
			$st['placed'] = 0;
			$this->runner->remember( 'failed_late', 0 );
			$this->runner->checkpoint( $st );
		}

		$list  = $store->read( 'place', $key );
		$files = is_array( $list['files'] ?? null ) ? $list['files'] : array();
		$paths = $this->paths();
		$count = count( $files );
		$start = (int) $st['place'];
		for ( $i = $start; $i < $count; $i++ ) {
			$st['place'] = $i; // Where "Try again" continues when a file can't be written.
			if ( 0 === $i % 100 && $i > $start && microtime( true ) >= $deadline ) {
				$this->runner->progress( $i / max( 1, $count ), sprintf( 'Moving WordPress core files and must-use plugins into place: %1$d of %2$d', $i, $count ) );
				return false;
			}
			$rel = PathGuard::relative( (string) $files[ $i ] );
			if ( null === $rel || $paths->is_protected( $rel ) || ! $paths->is_late( $rel ) ) {
				continue;
			}
			try {
				$target = $paths->absolute( $rel );
			} catch ( FormatException $e ) {
				continue;
			}
			if ( ! is_file( $stage . '/' . $rel ) ) {
				continue; // Moved by a slice that ended before its state was saved.
			}
			if ( Fs::place( $stage . '/' . $rel, $target ) ) {
				++$st['placed'];
			} else {
				$this->runner->remember( 'failed_late', (int) $this->runner->recall( 'failed_late' ) + 1 );
				$this->warnings( array( sprintf( 'Couldn\'t replace %s (check the file permissions).', $rel ) ), $st );
			}
		}
		$st['place'] = $count;

		$staged  = array_flip( array_map( 'strtolower', $files ) );
		$removed = 0;
		foreach ( (array) $this->runner->recall( 'late_deleted' ) as $rel ) {
			$rel = PathGuard::relative( (string) $rel );
			if ( null === $rel || isset( $staged[ strtolower( $rel ) ] ) || $paths->is_protected( $rel ) ) {
				continue;
			}
			try {
				$file = $paths->absolute( $rel );
			} catch ( FormatException $e ) {
				continue;
			}
			if ( ! is_file( $file ) ) {
				continue;
			}
			if ( @unlink( $file ) ) {
				++$removed;
				$this->prune( dirname( $file ), $paths->component( $rel ) );
			} else {
				$this->warnings( array( sprintf( 'Couldn\'t delete %s, which isn\'t part of the backup any more (check the folder permissions).', $rel ) ), $st );
			}
		}

		$store->delete( 'place' );
		Fs::delete_tree( $stage );
		$this->runner->remember( 'place_done', true );
		$this->runner->log( sprintf( 'Moved %d core files, must-use plugins and drop-ins into place.', (int) $st['placed'] ) . ( $removed > 0 ? sprintf( ' Removed %d that were deleted before the backup.', $removed ) : '' ) );
		$this->runner->checkpoint( $st );
		return true;
	}

	/**
	 * A backup of the chain has a path that an earlier one deleted: it stays.
	 *
	 * @param string $rel Relative path.
	 */
	private function late_restore( string $rel ): void {
		$list = (array) $this->runner->recall( 'late_deleted' );
		if ( isset( $list[ $rel ] ) ) {
			unset( $list[ $rel ] );
			$this->runner->remember( 'late_deleted', $list );
		}
	}

	/**
	 * A staged path was deleted by a later backup of the chain: drop the
	 * staged copy and note the path, so place() deletes the live file
	 * (unless an even later backup brings it back).
	 *
	 * @param string $rel Relative path.
	 */
	private function late_delete( string $rel ): void {
		$copy = $this->stage_dir() . '/' . $rel;
		if ( is_file( $copy ) ) {
			@unlink( $copy );
		}
		$list         = (array) $this->runner->recall( 'late_deleted' );
		$list[ $rel ] = $rel;
		$this->runner->remember( 'late_deleted', $list );
	}

	/**
	 * Inside WordPress: the stored keys and salts are never in backups, so
	 * the site keeps its current ones (copied into the staged options), and
	 * logins and the plugin's encrypted settings keep working.
	 *
	 * @param Db $db Database.
	 */
	private function keep_salts( Db $db ): void {
		$prefix = (string) $this->job['new_prefix'];
		$tables = $this->restored_tables( $db );
		$names  = implode( ', ', array_fill( 0, count( self::SALT_NAMES ), '%s' ) );
		$kept   = 0;
		// Fixed column lists of WordPress's own tables; the table names and salt names are placeholders.
		$queries = array(
			'options'  => array(
				'DELETE FROM %i WHERE option_name IN (' . $names . ')',
				'INSERT INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name IN (' . $names . ')',
			),
			'sitemeta' => array(
				'DELETE FROM %i WHERE meta_key IN (' . $names . ')',
				'INSERT INTO %i (site_id, meta_key, meta_value) SELECT site_id, meta_key, meta_value FROM %i WHERE meta_key IN (' . $names . ')',
			),
		);
		foreach ( $queries as $suffix => $sql ) {
			$final = $prefix . $suffix;
			if ( ! isset( $tables[ $final ] ) || $tables[ $final ] === $final || ! in_array( $this->fold( $final ), array_map( array( $this, 'fold' ), $this->base_tables( $db, $final ) ), true ) ) {
				continue;
			}
			try {
				$db->execute( $sql[0], array_merge( array( $tables[ $final ] ), self::SALT_NAMES ) );
				$db->execute( $sql[1], array_merge( array( $tables[ $final ], $final ), self::SALT_NAMES ) );
				++$kept;
			} catch ( FormatException $e ) {
				$this->runner->log( 'The site\'s stored security keys couldn\'t be kept (' . $e->getMessage() . '). Everybody has to log in again.', 'warning' );
			}
		}
		if ( $kept > 0 ) {
			$this->runner->log( 'Kept this site\'s security keys stored in the database (backups never contain them).' );
		}
	}

	/**
	 * Prefix of staged tables ('' when the restore doesn't run inside WordPress).
	 */
	private function stage(): string {
		return null !== $this->context->host ? self::stage_prefix( (string) $this->job['new_prefix'] ) : '';
	}

	/**
	 * Staging folder for files ('' when the restore doesn't run inside WordPress).
	 */
	private function stage_dir(): string {
		if ( null === $this->context->host ) {
			return '';
		}
		$dir = $this->context->base . '/stage';
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}
		return $dir;
	}

	/**
	 * Recovery file: delete it and its working folder.
	 *
	 * @return string[] Notes for the done page.
	 */
	private function finish_recovery(): array {
		$store  = $this->context->store;
		$script = $this->context->script;
		Fs::delete_tree( $store->dir() );
		$self = $this->context->base . '/' . $script;
		if ( preg_match( '/\.php$/i', $script ) && is_file( $self ) && ! @unlink( $self ) ) {
			// Without its working folder, the file would offer the restore again.
			if ( $store->ensure() ) {
				$store->mark_finished();
			}
			return array( sprintf( 'Delete %s from your server now: it couldn\'t be removed automatically.', $script ) );
		}
		return array( 'The recovery file was deleted from the server. Download a new one on the Recovery tab of the plugin when you need it again.' );
	}

	/**
	 * Delete the stored permalink rules (WordPress rebuilds them).
	 */
	private function reset_options(): void {
		$db     = $this->db();
		$prefix = (string) $this->job['new_prefix'];
		foreach ( $this->restored_tables( $db ) as $table => $actual ) {
			if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . '(\d+_)?options$/', $table ) ) {
				$db->execute( 'DELETE FROM %i WHERE option_name = %s', array( $actual, 'rewrite_rules' ) );
			}
		}
		$this->runner->log( 'Permalinks will be rebuilt on the first visit.' );
		$this->remember_migration( $db, $prefix );
	}

	/**
	 * After a move to another address, store where the site came from in the
	 * restored database (option symelo_backups_migration, JSON, not
	 * autoloaded). WordPress shows "This site was migrated from … to …" and
	 * offers the domain change with it; the plugin removes the option when
	 * the domain is changed or the admin keeps this one. A restore at the
	 * same address leaves whatever the backup holds.
	 *
	 * @param Db     $db     Database.
	 * @param string $prefix Table prefix.
	 */
	private function remember_migration( Db $db, string $prefix ): void {
		$migration = $this->job['migration'] ?? null;
		$tables    = $this->restored_tables( $db );
		if ( ! is_array( $migration ) || ! isset( $tables[ $prefix . 'options' ] ) ) {
			return;
		}
		$value   = Http::encode(
			array(
				'v'       => 1,
				'from'    => (string) $migration['from'],
				'to'      => (string) $migration['to'],
				'package' => (string) $migration['package'],
				'kind'    => (string) $migration['kind'],
				'time'    => time(),
			)
		);
		$options = $tables[ $prefix . 'options' ];
		$db->execute( 'DELETE FROM %i WHERE option_name = %s', array( $options, 'symelo_backups_migration' ) );
		$db->execute( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', array( $options, 'symelo_backups_migration', $value, 'no' ) );
		$this->runner->log( sprintf( 'Noted the move from %1$s to %2$s. When the site is ready, Backups → Migration can switch it to its final domain.', $migration['from'], $migration['to'] ) );
	}

	/**
	 * Tables of the restored dump with their row counts from the manifest,
	 * under their new names.
	 *
	 * @return array<string, int> Table => rows.
	 */
	private function manifest_tables(): array {
		$prefix = (string) $this->job['new_prefix'];
		$backup = Planner::database_backup( $this->job );
		$old    = (string) ( $backup['manifest']['site']['table_prefix'] ?? '' );
		$listed = array();
		foreach ( (array) ( $backup['manifest']['database']['tables'] ?? array() ) as $table ) {
			$name = is_array( $table ) ? (string) ( $table['name'] ?? '' ) : (string) $table;
			if ( '' !== $old && 0 === strpos( $name, $old ) ) {
				$name = $prefix . substr( $name, strlen( $old ) );
			}
			$listed[ $name ] = is_array( $table ) ? max( 0, (int) ( $table['rows'] ?? 0 ) ) : 0;
		}
		return $listed;
	}

	/**
	 * Tables to search-replace: the restored tables (with the new prefix) that exist.
	 *
	 * @param Db                 $db     Database.
	 * @param array<string, int> $listed Tables of the dump (manifest_tables()).
	 * @return string[]
	 */
	private function replace_tables( Db $db, array $listed ): array {
		$existing = array_keys( $this->restored_tables( $db ) );
		if ( ! $listed ) {
			return $existing;
		}
		$known = array_flip( array_map( array( $this, 'fold' ), array_map( 'strval', array_keys( $listed ) ) ) );
		return array_values(
			array_filter(
				$existing,
				function ( string $table ) use ( $known ): bool {
					return isset( $known[ $this->fold( $table ) ] );
				}
			)
		);
	}

	/**
	 * The restored tables with the new prefix: final name => the name they
	 * have now (the staged name inside WordPress until finish swaps them in).
	 *
	 * @param Db $db Database.
	 * @return array<string, string>
	 */
	private function restored_tables( Db $db ): array {
		$prefix = (string) $this->job['new_prefix'];
		$out    = array();
		if ( '' === $this->stage() ) {
			foreach ( $this->base_tables( $db, $prefix ) as $name ) {
				$out[ $prefix . substr( $name, strlen( $prefix ) ) ] = $name;
			}
			return $out;
		}
		$existing = array_flip( array_map( array( $this, 'fold' ), $this->base_tables( $db, $this->stage() ) ) );
		foreach ( (array) $this->runner->recall( 'staged' ) as $actual => $final ) {
			$final = (string) $final;
			if ( isset( $existing[ $this->fold( (string) $actual ) ] ) && 0 === strpos( $this->fold( $final ), $this->fold( $prefix ) ) ) {
				$out[ $prefix . substr( $final, strlen( $prefix ) ) ] = (string) $actual;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * The name a restored table has now (see restored_tables()).
	 *
	 * @param string $name Final name.
	 */
	private function actual_table( string $name ): string {
		if ( '' === $this->stage() ) {
			return $name;
		}
		$actual = array_search( $name, (array) $this->runner->recall( 'staged' ), true );
		return false !== $actual ? (string) $actual : SqlImporter::staged_name( $this->stage(), $name );
	}

	/**
	 * A table name for comparing: lowercase when the server ignores case (it
	 * may list a table under another case than it was created with).
	 *
	 * @param string $name Name.
	 */
	private function fold( string $name ): string {
		if ( null === $this->ignores_case ) {
			$this->ignores_case = SqlImporter::ignores_case( $this->db() );
		}
		return $this->ignores_case ? strtolower( $name ) : $name;
	}

	/**
	 * Base tables (not views) whose names start with a prefix.
	 *
	 * @param Db     $db     Database.
	 * @param string $prefix Prefix (letters, digits, underscores).
	 * @return string[]
	 */
	private function base_tables( Db $db, string $prefix ): array {
		$rows = $db->rows( 'SHOW FULL TABLES LIKE %s', array( addcslashes( $prefix, '_%\\' ) . '%' ) );
		$out  = array();
		foreach ( $rows as $row ) {
			$values = array_values( $row );
			$name   = (string) ( $values[0] ?? '' );
			$type   = strtoupper( (string) ( $values[1] ?? 'BASE TABLE' ) );
			if ( 'BASE TABLE' === $type && 0 === strpos( $this->fold( $name ), $this->fold( $prefix ) ) ) {
				$out[] = $name;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Progress of the import, from the table the importer is at.
	 *
	 * @param array<string, mixed> $backup     Backup with the dump.
	 * @param string               $table      Current table (old or new prefix).
	 * @param string               $old_prefix Old prefix.
	 * @param string               $new_prefix New prefix.
	 */
	private function database_progress( array $backup, string $table, string $old_prefix, string $new_prefix ): void {
		$tables = (array) ( $backup['manifest']['database']['tables'] ?? array() );
		$count  = count( $tables );
		$at     = 0;
		foreach ( $tables as $i => $item ) {
			$name = is_array( $item ) ? (string) ( $item['name'] ?? '' ) : (string) $item;
			$new  = '' !== $old_prefix && 0 === strpos( $name, $old_prefix ) ? $new_prefix . substr( $name, strlen( $old_prefix ) ) : $name;
			if ( '' !== $table && ( $name === $table || $new === $table ) ) {
				$at = (int) $i;
				break;
			}
		}
		$this->runner->progress(
			$at / max( 1, $count ),
			'' !== $table && $count > 0 ? sprintf( 'Restoring the database: %1$s (%2$d of %3$d)', $table, $at + 1, $count ) : 'Restoring the database'
		);
	}

	/**
	 * Log new warnings of the archive reader, importer or search-replace
	 * (each once, up to a limit).
	 *
	 * @param mixed                $warnings Warnings (cumulative lists from the Format states).
	 * @param array<string, mixed> $st       Step state (seen).
	 */
	private function warnings( $warnings, array &$st ): void {
		foreach ( is_array( $warnings ) ? $warnings : array() as $warning ) {
			$text = is_scalar( $warning ) ? (string) $warning : Http::encode( $warning );
			$hash = md5( $text );
			if ( isset( $st['seen'][ $hash ] ) ) {
				continue;
			}
			$st['seen'][ $hash ] = 1;
			$logged              = (int) $this->runner->recall( 'warnings' );
			if ( $logged < self::MAX_WARNINGS ) {
				$this->runner->log( $text, 'warning' );
			} elseif ( self::MAX_WARNINGS === $logged ) {
				$this->runner->log( 'More warnings were left out of this log.', 'warning' );
			}
			$this->runner->remember( 'warnings', $logged + 1 );
		}
	}

	/**
	 * Remove folders emptied by deletions, up to the component's folder.
	 *
	 * @param string $dir       Folder of a deleted file.
	 * @param string $component Its component.
	 */
	private function prune( string $dir, string $component ): void {
		$paths  = $this->paths();
		$folder = $paths->folder_of( $component );
		$stop   = $paths->root() . ( '' !== $folder ? '/' . $folder : '' ) . '/';
		for ( $i = 0; $i < 20; $i++ ) {
			if ( 0 !== strpos( $dir, $stop ) || ! Fs::is_empty_dir( $dir ) || ! @rmdir( $dir ) ) {
				return;
			}
			$dir = dirname( $dir );
		}
	}

	/**
	 * Entries in all archive parts of the chain (for the progress bar).
	 */
	private function total_entries(): int {
		$total = 0;
		foreach ( $this->job['backups'] as $backup ) {
			foreach ( (array) ( $backup['manifest']['files']['parts'] ?? array() ) as $part ) {
				$total += (int) ( $part['entries'] ?? 0 );
			}
		}
		return $total;
	}

	/**
	 * Delete the restore's working folder (restore mode), through the host.
	 */
	private function remove_restorer(): bool {
		$this->context->store->delete( 'state' );
		return null !== $this->context->host && $this->context->host->remove();
	}

	/**
	 * The encryption password for a file, or null when it's not encrypted.
	 *
	 * @param string $path File.
	 */
	private function secret( string $path ): ?string {
		if ( ! isset( $this->encrypted[ $path ] ) ) {
			$this->encrypted[ $path ] = BlockReader::is_encrypted( $path );
		}
		return $this->encrypted[ $path ] ? (string) $this->job['password'] : null;
	}

	/**
	 * Path rules for this job, with the restorer's own files protected.
	 */
	private function paths(): Paths {
		if ( null !== $this->paths ) {
			return $this->paths;
		}
		$last  = end( $this->job['backups'] );
		$paths = new Paths( $this->job['abspath'], is_array( $last['manifest']['site'] ?? null ) ? $last['manifest']['site'] : array() );
		$paths->protect_absolute( $this->context->base, true );
		$paths->protect_absolute( $this->context->store->dir(), true );
		$paths->protect_absolute( $this->job['storage'], true );
		if ( null !== $this->context->host ) {
			$this->context->host->protect( $paths );
		} else {
			$paths->protect_absolute( $this->context->base . '/' . $this->context->script, false );
		}
		$this->paths = $paths;
		return $paths;
	}

	/**
	 * WordPress's database connection (restores inside WordPress only).
	 *
	 * @throws RestorerException Without a host (the recovery file restores files only).
	 */
	private function db(): Db {
		if ( null === $this->context->host ) {
			throw new RestorerException( 'The database can only be restored from the Backups screen in WordPress.' );
		}
		if ( null === $this->db ) {
			$this->db = $this->context->host->db();
			try {
				// A statement that waits for a table another program holds fails after two
				// minutes (the step then stops with Try again) instead of waiting for a year.
				$this->db->execute( 'SET SESSION lock_wait_timeout = 120' );
			} catch ( \Throwable $e ) {
				unset( $e ); // Older servers: their default applies.
			}
		}
		return $this->db;
	}

	/**
	 * Whether this PHP can save a checksum in progress (PHP 8 and later).
	 */
	private static function hash_resumable(): bool {
		static $resumable = null;
		if ( null === $resumable ) {
			try {
				serialize( hash_init( 'sha256' ) );
				$resumable = true;
			} catch ( \Throwable $e ) {
				$resumable = false;
			}
		}
		return $resumable;
	}
}
