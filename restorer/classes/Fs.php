<?php
/**
 * File system helpers for the restorer.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

use Symelo\Backups\Format\FileMover;
use Symelo\Backups\Format\FormatException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shared with the recovery file, which runs without WordPress; messages are plain text, caught by Restorer\App and sent as JSON or escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- The restorer's file helpers; also used by the recovery file, which runs without WordPress, so WP_Filesystem isn't available.

/**
 * Small wrappers around PHP's file functions. Paths use forward slashes;
 * nothing here follows symbolic links when deleting.
 */
final class Fs {

	/**
	 * Forward slashes, no repeated slashes.
	 *
	 * @param string $path Path.
	 */
	public static function normalize( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		return (string) preg_replace( '#(?<!^)/{2,}#', '/', $path );
	}

	/**
	 * Path without a trailing slash (except for the file system root).
	 *
	 * @param string $path Path.
	 */
	public static function untrail( string $path ): string {
		$trimmed = rtrim( $path, '/' );
		return '' === $trimmed ? '/' : $trimmed;
	}

	/**
	 * Canonical absolute path: realpath() for existing paths, the real
	 * parent folder plus the name for paths that don't exist yet, '' when
	 * neither can be resolved.
	 *
	 * @param string $path Path.
	 */
	public static function real( string $path ): string {
		if ( '' === $path ) {
			return '';
		}
		$real = realpath( $path );
		if ( false !== $real ) {
			return self::normalize( $real );
		}
		$name = basename( $path );
		if ( '' === $name || '.' === $name || '..' === $name ) {
			return '';
		}
		$parent = realpath( dirname( $path ) );
		return false === $parent ? '' : self::untrail( self::normalize( $parent ) ) . '/' . $name;
	}

	/**
	 * Whether a path is a folder or lies inside it (symbolic links resolved).
	 *
	 * @param string $dir  Folder.
	 * @param string $path Path to test.
	 */
	public static function inside( string $dir, string $path ): bool {
		$dir  = self::real( $dir );
		$path = self::real( $path );
		if ( '' === $dir || '' === $path ) {
			return false;
		}
		$dir = self::untrail( $dir );
		return $path === $dir || 0 === strpos( $path, '/' === $dir ? '/' : $dir . '/' );
	}

	/**
	 * Write one of the restorer's working files (its encrypted state, in
	 * its private working folder), then move it into place, so readers never
	 * see it half written. The restorer writes no other files: everything
	 * else it puts in place comes from the backup.
	 *
	 * @param string $path     Destination, in the working folder.
	 * @param string $contents Contents (JSON data).
	 * @param int    $mode     Mode of the finished file.
	 * @throws RestorerException When the file can't be written.
	 */
	public static function write_atomic( string $path, string $contents, int $mode = 0644 ): void {
		$tmp    = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		$handle = @fopen( $tmp, 'xb' );
		if ( $handle ) {
			@chmod( $tmp, 0600 );
		}
		$written = $handle && flock( $handle, LOCK_EX ) && strlen( $contents ) === @fwrite( $handle, $contents ) && fflush( $handle );
		if ( $handle ) {
			fclose( $handle );
		}
		if ( ! $written ) {
			@unlink( $tmp );
			throw new RestorerException(
				sprintf( 'The file %s could not be written.', basename( $path ) ),
				'Check that the web server can write to the folder and that the disk isn\'t full.'
			);
		}
		@chmod( $tmp, $mode );
		try {
			$replaced = self::replace( $tmp, $path );
		} catch ( FormatException $e ) {
			@unlink( $tmp );
			throw new RestorerException( $e->getMessage(), 'Free up disk space, then try again.' );
		}
		if ( ! $replaced ) {
			@unlink( $tmp );
			throw new RestorerException(
				sprintf( 'The file %s could not be replaced.', basename( $path ) ),
				'Check the file permissions of the folder.'
			);
		}
	}

	/**
	 * Read at most $max bytes of a file.
	 *
	 * @param string $path File.
	 * @param int    $max  Maximum bytes.
	 */
	public static function read( string $path, int $max ): ?string {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$data = @file_get_contents( $path, false, null, 0, $max );
		return false === $data ? null : $data;
	}

	/**
	 * Delete a file or folder tree. Symbolic links are removed, never followed.
	 *
	 * @param string $path     File or folder.
	 * @param float  $deadline microtime(true) to stop by (0 = no limit).
	 * @return bool True when the path is gone; false when something couldn't be deleted or time ran out.
	 */
	public static function delete_tree( string $path, float $deadline = 0.0 ): bool {
		if ( is_link( $path ) || is_file( $path ) ) {
			return @unlink( $path ) || ! file_exists( $path );
		}
		if ( ! is_dir( $path ) ) {
			return true;
		}
		$items = @scandir( $path );
		if ( false === $items ) {
			return false;
		}
		$ok = true;
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			if ( $deadline > 0 && microtime( true ) >= $deadline ) {
				return false;
			}
			if ( ! self::delete_tree( $path . '/' . $item, $deadline ) ) {
				$ok = false;
			}
		}
		return $ok && @rmdir( $path );
	}

	/**
	 * Whether a folder is empty (or missing).
	 *
	 * @param string $dir Folder.
	 */
	public static function is_empty_dir( string $dir ): bool {
		$items = @scandir( $dir );
		return false === $items || count( $items ) <= 2;
	}

	/**
	 * Whether files can be created in a folder. For a folder that doesn't
	 * exist yet, its nearest existing parent is checked. Nothing is written:
	 * PHP's is_writable() asks the file system.
	 *
	 * @param string $dir Folder.
	 */
	public static function writable( string $dir ): bool {
		$probe = self::untrail( self::normalize( $dir ) );
		while ( ! is_dir( $probe ) ) {
			$parent = dirname( $probe );
			if ( $parent === $probe ) {
				return false;
			}
			$probe = $parent;
		}
		return is_writable( $probe );
	}

	/**
	 * Move a file over another one with self::replace(). Missing parent
	 * folders are created (0755); the modification time is kept.
	 *
	 * @param string $from Source file.
	 * @param string $to   Target file.
	 * @return bool Whether the target now has the source's content.
	 * @throws FormatException IO when the target couldn't be written completely; the source is kept.
	 */
	public static function place( string $from, string $to ): bool {
		$parent = dirname( $to );
		if ( ! is_dir( $parent ) && ! @mkdir( $parent, 0755, true ) && ! is_dir( $parent ) ) {
			return false;
		}
		if ( is_dir( $to ) && ! is_link( $to ) ) {
			return false;
		}
		$mtime = @filemtime( $from );
		if ( ! self::replace( $from, $to ) ) {
			return false;
		}
		if ( false !== $mtime && @filemtime( $to ) !== $mtime ) {
			@touch( $to, $mtime );
		}
		return true;
	}

	/**
	 * Move a file over another one (FileMover): within one file system a
	 * rename(), which is atomic; across file systems a copy, checked against
	 * the free space first and by size afterwards. Nothing is written next to
	 * the target either way, nor through a symbolic link at the target.
	 *
	 * @param string $from Source file.
	 * @param string $to   Target file.
	 * @return bool False when the target can't be replaced (permissions); it is unchanged then.
	 * @throws FormatException IO when the target couldn't be written completely; the source is kept.
	 */
	public static function replace( string $from, string $to ): bool {
		return FileMover::move( $from, $to );
	}

	/**
	 * Free disk space in bytes, or null when unknown.
	 *
	 * @param string $dir Folder on the disk to check.
	 */
	public static function free_space( string $dir ): ?int {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$free = @disk_free_space( $dir );
		return false === $free ? null : (int) $free;
	}

	/**
	 * Human-readable size.
	 *
	 * @param float $bytes Bytes.
	 */
	public static function size( float $bytes ): string {
		$units = array( 'bytes', 'KB', 'MB', 'GB', 'TB' );
		$last  = count( $units ) - 1;
		$unit  = 0;
		while ( $bytes >= 1024 && $unit < $last ) {
			$bytes /= 1024;
			++$unit;
		}
		return ( 0 === $unit ? (string) (int) $bytes : number_format( $bytes, 1 ) ) . ' ' . $units[ $unit ];
	}
}
