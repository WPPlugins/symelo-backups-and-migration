<?php
/**
 * Small file helpers for the engine.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Files;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Local files in our own storage folder; WP_Filesystem can't append, seek or truncate.

/**
 * Helpers for the temporary list files jobs write across requests.
 *
 * List files are append-only. A job saves each file's size with its state;
 * when a request dies after writing more than it saved, the next request
 * opens the file with open_append(), which cuts it back to the saved size,
 * so no line is ever written twice. A file that is missing or shorter than
 * its saved size (deleted by a cleanup tool, a full disk) is an error: going
 * on would leave files out of the backup.
 */
final class Fs {

	/**
	 * Size of a file in bytes (0 when missing), without the stat cache.
	 *
	 * @param string $path File.
	 */
	public static function size( string $path ): int {
		clearstatcache( true, $path );
		if ( ! is_file( $path ) ) {
			return 0;
		}
		$size = filesize( $path );
		return false === $size ? 0 : (int) $size;
	}

	/**
	 * Open a list file for appending at a known size.
	 *
	 * @param string $path File (created when missing).
	 * @param int    $size Size saved with the job state.
	 * @return resource
	 * @throws \RuntimeException When the file can't be opened, or has less than $size bytes.
	 */
	public static function open_append( string $path, int $size ) {
		$handle = fopen( $path, 'c+b' );
		if ( false === $handle ) {
			throw new \RuntimeException( 'A temporary file could not be opened for writing. Check the free disk space and the permissions of the uploads folder.' );
		}
		$actual = (int) fstat( $handle )['size'];
		if ( $actual < $size ) {
			fclose( $handle );
			throw new \RuntimeException( 'A temporary file was deleted or cut off while the job was running. Please start it again.' );
		}
		if ( $actual > $size ) {
			ftruncate( $handle, $size );
		}
		fseek( $handle, 0, SEEK_END );
		return $handle;
	}

	/**
	 * Append an uploaded chunk to a file in the plugin's storage folder, at
	 * the offset the browser sent it for, under an exclusive lock (two
	 * requests for the same file can't interleave). Both are local files:
	 * the target is in Storage's folder, the chunk is the temporary file PHP
	 * received (the caller checked it with is_uploaded_file()).
	 *
	 * @param string $path   Target file (created when missing).
	 * @param int    $offset Where the chunk belongs.
	 * @param string $chunk  The uploaded temporary file.
	 * @return array{status: string, size: int} status "ok" (size: the new size),
	 *         "moved" (the file isn't $offset bytes long: size is its length, where
	 *         the browser continues), "short" (the chunk wasn't copied completely)
	 *         or "failed" (the file can't be opened or locked).
	 */
	public static function append_chunk( string $path, int $offset, string $chunk ): array {
		$root = \Symelo\Backups\Support\Storage::root();
		if ( ! stream_is_local( $path ) || ! stream_is_local( $chunk ) || 0 !== strpos( wp_normalize_path( $path ), $root . '/' ) ) {
			return array(
				'status' => 'failed',
				'size'   => 0,
			);
		}
		$out = fopen( $path, 'c+b' );
		if ( false === $out || ! flock( $out, LOCK_EX ) ) {
			if ( false !== $out ) {
				fclose( $out );
			}
			return array(
				'status' => 'failed',
				'size'   => 0,
			);
		}
		clearstatcache( true, $path );
		$now = (int) fstat( $out )['size'];
		if ( $now !== $offset ) {
			flock( $out, LOCK_UN );
			fclose( $out );
			return array(
				'status' => 'moved',
				'size'   => $now,
			);
		}
		fseek( $out, $offset );
		$in     = fopen( $chunk, 'rb' );
		$copied = false === $in ? false : stream_copy_to_stream( $in, $out );
		if ( false !== $in ) {
			fclose( $in );
		}
		fflush( $out );
		flock( $out, LOCK_UN );
		fclose( $out );
		$bytes = (int) filesize( $chunk );
		return array(
			'status' => $copied === $bytes ? 'ok' : 'short',
			'size'   => $offset + ( false === $copied ? 0 : (int) $copied ),
		);
	}

	/**
	 * Open a file for reading at an offset.
	 *
	 * @param string $path   File.
	 * @param int    $offset Byte offset.
	 * @return resource|null Null when the file doesn't exist.
	 */
	public static function open_read( string $path, int $offset = 0 ) {
		if ( ! is_file( $path ) ) {
			return null;
		}
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return null;
		}
		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}
		return $handle;
	}

	/**
	 * Write a string completely.
	 *
	 * @param resource $handle Handle.
	 * @param string   $data   Data.
	 * @throws \RuntimeException When the disk is full or the write fails.
	 */
	public static function write( $handle, string $data ): void {
		$length  = strlen( $data );
		$written = 0;
		while ( $written < $length ) {
			$bytes = fwrite( $handle, 0 === $written ? $data : substr( $data, $written ) );
			if ( false === $bytes || 0 === $bytes ) {
				throw new \RuntimeException( 'Writing a temporary file failed. The disk may be full.' );
			}
			$written += $bytes;
		}
	}

	/**
	 * Close a handle (ignores null).
	 *
	 * @param resource|null $handle Handle.
	 */
	public static function close( $handle ): void {
		if ( is_resource( $handle ) ) {
			fclose( $handle );
		}
	}

	/**
	 * One JSON line.
	 *
	 * @param array<mixed> $data Data.
	 */
	public static function json_line( array $data ): string {
		return (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
	}

	/**
	 * Read a JSON file into an array ([] when missing or invalid).
	 *
	 * @param string $path     File.
	 * @param int    $max_size Refuse bigger files.
	 * @return array<mixed>
	 */
	public static function read_json( string $path, int $max_size = 52428800 ): array {
		if ( ! is_file( $path ) || self::size( $path ) > $max_size ) {
			return array();
		}
		$raw  = file_get_contents( $path );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Write an array as JSON atomically.
	 *
	 * @param string       $path File.
	 * @param array<mixed> $data Data.
	 */
	public static function write_json( string $path, array $data ): bool {
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $json ) && \Symelo\Backups\Support\Storage::write_atomic( $path, $json );
	}

	/**
	 * Create a folder (and parents).
	 *
	 * @param string $dir Folder.
	 */
	public static function mkdir( string $dir ): bool {
		return is_dir( $dir ) || wp_mkdir_p( $dir );
	}

	/**
	 * Delete a folder and everything in it, but only inside $base, and
	 * without following symbolic links.
	 *
	 * @param string $dir  Folder to delete.
	 * @param string $base Folder it must be inside.
	 * @return bool Whether the folder is gone.
	 */
	public static function delete_tree( string $dir, string $base ): bool {
		$dir  = untrailingslashit( wp_normalize_path( $dir ) );
		$base = untrailingslashit( wp_normalize_path( $base ) );
		if ( '' === $base || $dir === $base || 0 !== strpos( $dir . '/', $base . '/' ) || false !== strpos( $dir, '/../' ) ) {
			return false;
		}
		if ( is_link( $dir ) ) {
			return @unlink( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A link inside our folder.
		}
		if ( ! is_dir( $dir ) ) {
			return true;
		}

		try {
			$items = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $items as $item ) {
				$path = $item->getPathname();
				if ( $item->isDir() && ! $item->isLink() ) {
					@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best effort.
				} else {
					@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best effort.
				}
			}
		} catch ( \Exception $e ) {
			return false;
		}

		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best effort.
		return ! is_dir( $dir );
	}

	/**
	 * Delete a single file (ignores missing files).
	 *
	 * @param string $path File.
	 */
	public static function delete( string $path ): void {
		if ( is_file( $path ) || is_link( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best effort.
		}
	}

	/**
	 * Rename within the same filesystem.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 */
	public static function rename( string $from, string $to ): bool {
		return @rename( $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Result checked by the caller.
	}

	/**
	 * The site's file root (cached), see root().
	 *
	 * @var string|null
	 */
	private static ?string $root = null;

	/**
	 * The folder archive entry names are relative to: the WordPress folder,
	 * or the closest folder that holds it and every component folder when
	 * wp-content, plugins, themes, uploads or must-use plugins were moved
	 * out of it (wp-config.php constants, Bedrock-style layouts). Falls back
	 * to the WordPress folder when that common folder would be the file
	 * system root; components outside it are then left out with a warning.
	 * No trailing slash.
	 */
	public static function root(): string {
		if ( null !== self::$root ) {
			return self::$root;
		}
		$abspath = self::wp_dir();
		$root    = $abspath;
		foreach ( Scanner::component_dirs() as $dir ) {
			$dir = untrailingslashit( wp_normalize_path( $dir ) );
			while ( '' !== $root && $dir !== $root && 0 !== strpos( $dir, $root . '/' ) ) {
				$parent = dirname( $root );
				$root   = ( $parent === $root || '.' === $parent ) ? '' : untrailingslashit( $parent );
			}
		}
		// "/", "C:" or nothing in common: keep the WordPress folder.
		if ( '' === $root || 1 !== preg_match( '#^(?:[A-Za-z]:)?/[^/]#', $root ) ) {
			$root = $abspath;
		}
		self::$root = $root;
		return $root;
	}

	/**
	 * The WordPress folder (ABSPATH) relative to root(): '' on usual sites.
	 */
	public static function core_dir(): string {
		$root    = self::root();
		$abspath = self::wp_dir();
		return $abspath === $root ? '' : substr( $abspath, strlen( $root ) + 1 );
	}

	/**
	 * The WordPress folder (ABSPATH), normalized, without trailing slash.
	 */
	public static function wp_dir(): string {
		return untrailingslashit( wp_normalize_path( ABSPATH ) );
	}

	/**
	 * Path relative to the site's file root (root(): the WordPress folder on
	 * usual sites), or null when the path is outside it.
	 *
	 * @param string $absolute Absolute path.
	 */
	public static function relative( string $absolute ): ?string {
		$root     = self::root();
		$absolute = untrailingslashit( wp_normalize_path( $absolute ) );
		if ( $absolute === $root ) {
			return '';
		}
		if ( 0 !== strpos( $absolute, $root . '/' ) ) {
			return null;
		}
		return substr( $absolute, strlen( $root ) + 1 );
	}
}
