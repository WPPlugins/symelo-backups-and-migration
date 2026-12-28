<?php
/**
 * Checks before anything is changed.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

use Symelo\Backups\Format\BlockReader;
use Symelo\Backups\Format\Cipher;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shared with the recovery file, which runs without WordPress; messages are plain text, caught by Restorer\App and sent as JSON or escaped where they are shown.

/**
 * Each check: {id, label, status: ok|warn|fail, message, confirm}. A "fail"
 * blocks the start; a check with a "confirm" value (overwrite, unverified)
 * needs the matching confirmation from the person first.
 */
final class Preflight {

	/**
	 * Run every check for a job.
	 *
	 * @param array<string, mixed> $job     Job.
	 * @param Context              $context Request context.
	 * @return array<int, array<string, string>>
	 */
	public static function run( array $job, Context $context ): array {
		$checks   = array();
		$checks[] = self::check(
			'php',
			'PHP',
			'ok',
			sprintf( 'PHP %s.', PHP_VERSION )
		);
		$checks[] = self::extensions();

		$files     = self::files( $job );
		$checks[]  = $files['check'];
		$encrypted = $files['encrypted'];
		if ( $encrypted ) {
			$checks[] = self::password( $job, $encrypted );
		}

		$checks[] = self::database( $job, $context );
		$checks[] = self::writable( $job, $context );
		$checks[] = self::disk( $job );

		if ( empty( $job['verified'] ) ) {
			$checks[] = self::check(
				'signature',
				'Backup signature',
				'warn',
				'This backup can\'t be verified: it wasn\'t made by this site, or it was changed after it was made. Only restore it if you trust where it came from.',
				'unverified'
			);
		}

		$max      = (int) ini_get( 'max_execution_time' );
		$checks[] = self::check( 'time', 'Time limit', 'ok', $max > 0 ? sprintf( 'The work is done in short steps to stay within the server\'s %d-second limit.', $max ) : 'The work is done in short steps.' );
		return $checks;
	}

	/**
	 * Why the job can't start yet ('' when it can).
	 *
	 * @param array<int, array<string, string>> $checks  Checks.
	 * @param array<string, bool>               $confirm Confirmations given.
	 */
	public static function blocking( array $checks, array $confirm ): string {
		foreach ( $checks as $check ) {
			if ( 'fail' === $check['status'] ) {
				return 'Fix the problems in the server check first, then check again.';
			}
			if ( '' !== $check['confirm'] && empty( $confirm[ $check['confirm'] ] ) ) {
				return 'Confirm the warnings in the server check to continue.';
			}
		}
		return '';
	}

	/**
	 * Needed PHP extensions.
	 *
	 * @return array<string, string>
	 */
	private static function extensions(): array {
		$missing = array();
		if ( ! function_exists( 'inflate_init' ) ) {
			$missing[] = 'zlib';
		}
		if ( ! function_exists( 'hash_hkdf' ) || ! function_exists( 'json_decode' ) ) {
			$missing[] = 'hash/json';
		}
		if ( $missing ) {
			return self::check( 'extensions', 'PHP extensions', 'fail', sprintf( 'This server is missing the PHP extensions: %s. Ask your hosting provider to turn them on.', implode( ', ', $missing ) ) );
		}
		return self::check( 'extensions', 'PHP extensions', 'ok', 'Everything needed is available.' );
	}

	/**
	 * Backup files present with the expected sizes.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array{check: array<string, string>, encrypted: string}
	 */
	private static function files( array $job ): array {
		$missing   = array();
		$wrong     = array();
		$encrypted = '';
		$total     = 0;
		$count     = 0;
		foreach ( Planner::file_list( $job ) as $file ) {
			++$count;
			if ( ! is_file( $file['path'] ) || ! is_readable( $file['path'] ) ) {
				$missing[] = basename( $file['path'] );
				continue;
			}
			$size   = (int) filesize( $file['path'] );
			$total += $size;
			if ( $file['size'] >= 0 && $size !== $file['size'] ) {
				$wrong[] = basename( $file['path'] );
				continue;
			}
			if ( '' === $encrypted && BlockReader::is_encrypted( $file['path'] ) ) {
				$encrypted = $file['path'];
			}
		}

		if ( 0 === $count ) {
			$check = self::check( 'files', 'Backup files', 'fail', 'There is nothing to restore with the parts you chose.' );
		} elseif ( $missing ) {
			$check = self::check( 'files', 'Backup files', 'fail', sprintf( 'These backup files are missing: %s.', self::names( $missing ) ) . ' Download them to this server again, or choose another backup.' );
		} elseif ( $wrong ) {
			$check = self::check( 'files', 'Backup files', 'fail', sprintf( 'These backup files don\'t have the expected size, so they are incomplete or damaged: %s. Upload or download them again (in binary mode when you use FTP).', self::names( $wrong ) ) );
		} else {
			$check = self::check( 'files', 'Backup files', 'ok', sprintf( 1 === $count ? '%d file, %s.' : '%d files, %s.', $count, Fs::size( $total ) ) );
		}
		return array(
			'check'     => $check,
			'encrypted' => $encrypted,
		);
	}

	/**
	 * The encryption password.
	 *
	 * @param array<string, mixed> $job  Job.
	 * @param string               $file An encrypted file.
	 * @return array<string, string>
	 */
	private static function password( array $job, string $file ): array {
		if ( ! Cipher::available() ) {
			return self::check( 'password', 'Encryption', 'fail', 'This backup is encrypted, and this server\'s PHP has no sodium extension to decrypt it. Ask your hosting provider to turn on the PHP sodium extension.' );
		}
		try {
			$params = Cipher::parse_header( (string) Fs::read( $file, Cipher::HEADER_LENGTH ) );
		} catch ( \Throwable $e ) {
			return self::check( 'password', 'Encryption', 'fail', 'The encrypted backup could not be opened: ' . $e->getMessage() );
		}
		if ( Cipher::KDF_ARGON2ID === (int) ( $params['kdf'] ?? 0 ) && ! Cipher::has_argon2() ) {
			return self::check( 'password', 'Encryption', 'fail', 'This backup\'s password is protected with Argon2id, which needs PHP\'s own sodium extension (the compatibility library WordPress ships can\'t do it). Ask your hosting provider to turn on the PHP sodium extension, then check again.' );
		}
		if ( '' === (string) $job['password'] ) {
			return self::check( 'password', 'Encryption', 'fail', 'This backup is encrypted. Enter its encryption password.' );
		}
		try {
			$ok = BlockReader::check_password( $file, (string) $job['password'] );
		} catch ( \Throwable $e ) {
			return self::check( 'password', 'Encryption', 'fail', 'The encrypted backup could not be opened: ' . $e->getMessage() );
		}
		return $ok
			? self::check( 'password', 'Encryption', 'ok', 'The encryption password is correct.' )
			: self::check( 'password', 'Encryption', 'fail', 'The encryption password isn\'t correct. It\'s the package key for migration packages encrypted with it (the default), or else the password set in the backup settings of the site the backup comes from.' );
	}

	/**
	 * Database permissions, through WordPress's connection (restores from
	 * the dashboard; the recovery file never restores the database).
	 *
	 * @param array<string, mixed> $job     Job.
	 * @param Context              $context Context (its host is WordPress's connection).
	 * @return array<string, string>
	 */
	private static function database( array $job, Context $context ): array {
		if ( ! in_array( 'database', $job['components'], true ) ) {
			return self::check( 'database', 'Database', 'ok', 'The database isn\'t part of this restore.' );
		}
		if ( null === $context->host ) {
			return self::check( 'database', 'Database', 'fail', 'The database can only be restored from the Backups screen in WordPress.' );
		}
		try {
			$db    = $context->host->db();
			$table = Steps::stage_prefix( (string) $job['new_prefix'] ) . $job['new_prefix'] . 'symelo_check';
			$db->execute( 'DROP TABLE IF EXISTS %i', array( $table ) );
			$db->execute( 'CREATE TABLE %i ( id INT NOT NULL )', array( $table ) );
			$db->execute( 'DROP TABLE %i', array( $table ) );
			$version = $db->server_version();
		} catch ( \Throwable $e ) {
			return self::check( 'database', 'Database', 'fail', 'The database user can\'t create and delete tables: ' . $e->getMessage() . ' Give the user all privileges on this database.' );
		}
		return self::check( 'database', 'Database', 'ok', sprintf( 'Connected to %s. Tables can be created and replaced.', '' !== $version ? $version : 'the database server' ) );
	}

	/**
	 * Folders the restore writes to.
	 *
	 * @param array<string, mixed> $job     Job.
	 * @param Context              $context Context.
	 * @return array<string, string>
	 */
	private static function writable( array $job, Context $context ): array {
		$last  = end( $job['backups'] );
		$paths = new Paths( $job['abspath'], is_array( $last['manifest']['site'] ?? null ) ? $last['manifest']['site'] : array() );
		$dirs  = array( $context->store->dir() => 'the restorer\'s working folder' );
		foreach ( $job['components'] as $component ) {
			if ( 'database' === $component ) {
				continue;
			}
			$rel = $paths->folder_of( $component );
			$dirs[ $paths->root() . ( '' !== $rel ? '/' . $rel : '' ) ] = '' !== $rel ? $rel : 'the WordPress folder';
		}
		$blocked = array();
		foreach ( $dirs as $dir => $label ) {
			if ( ! Fs::writable( $dir ) ) {
				$blocked[] = $label;
			}
		}
		if ( $blocked ) {
			return self::check( 'writable', 'Folders', 'fail', sprintf( 'The web server can\'t write to %s. Fix the folder permissions (usually 755 for folders, owned by the web server user) and check again.', self::names( $blocked ) ) );
		}
		return self::check( 'writable', 'Folders', 'ok', 'The folders that will be restored can be written.' );
	}

	/**
	 * Free disk space.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, string>
	 */
	private static function disk( array $job ): array {
		$needed = 0;
		if ( array_intersect( Planner::FILE_PARTS, $job['components'] ) ) {
			foreach ( $job['backups'] as $backup ) {
				$needed = max( $needed, (int) ( $backup['manifest']['files']['bytes'] ?? 0 ) );
			}
		}
		$free = Fs::free_space( $job['abspath'] );
		if ( null === $free || 0 === $needed ) {
			return self::check( 'disk', 'Disk space', 'ok', null === $free ? 'The server doesn\'t report its free space.' : sprintf( '%s free.', Fs::size( $free ) ) );
		}
		$margin = 50 * 1048576;
		if ( $free < $needed + $margin ) {
			return self::check( 'disk', 'Disk space', 'warn', sprintf( 'The backup holds about %1$s of files and %2$s is free. That\'s enough when most files already exist, but it may run out otherwise.', Fs::size( $needed ), Fs::size( $free ) ) );
		}
		return self::check( 'disk', 'Disk space', 'ok', sprintf( '%1$s free, about %2$s needed.', Fs::size( $free ), Fs::size( $needed ) ) );
	}

	/**
	 * One check.
	 *
	 * @param string $id      ID.
	 * @param string $label   Label.
	 * @param string $status  ok, warn or fail.
	 * @param string $message Message.
	 * @param string $confirm Confirmation needed (overwrite, unverified) or ''.
	 * @return array<string, string>
	 */
	private static function check( string $id, string $label, string $status, string $message, string $confirm = '' ): array {
		return array(
			'id'      => $id,
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
			'confirm' => $confirm,
		);
	}

	/**
	 * Names for a sentence, at most ten.
	 *
	 * @param string[] $names Names.
	 */
	private static function names( array $names ): string {
		$more  = count( $names ) - 10;
		$names = array_slice( $names, 0, 10 );
		return implode( ', ', $names ) . ( $more > 0 ? sprintf( ' and %d more', $more ) : '' );
	}
}
