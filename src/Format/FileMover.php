<?php
/**
 * Moves a finished file over a live one.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- Also runs without WordPress (in the recovery file), so WP_Filesystem isn't available; moves files that can be several GB.

/**
 * Within one file system a move is a rename(), which is atomic. Across file
 * systems (uploads on another disk, a bind mount) the content has to be
 * copied over the target, which can fail half-way on a full disk. PHP's own
 * rename() then leaves the target cut off and only returns false, like for
 * missing permissions. Here the two are told apart:
 *
 * - false: the target couldn't be opened or replaced (permissions). It is
 *   unchanged, and so is the source.
 * - An IO exception: there isn't enough space (checked first, the target is
 *   unchanged), or the copy failed. The source is kept, so doing the move
 *   again repairs the target.
 *
 * Nothing is written next to the target.
 */
final class FileMover {

	/**
	 * Move a file over another one. A symbolic link at the target is
	 * replaced, never written through. Mode and modification time are kept.
	 *
	 * @param string $from Source file.
	 * @param string $to   Target file; its folder exists.
	 * @return bool Whether the target now has the source's content (see the class description).
	 * @throws FormatException IO when the target couldn't be written completely.
	 */
	public static function move( string $from, string $to ): bool {
		clearstatcache();
		$size = is_file( $from ) ? filesize( $from ) : false;
		if ( false === $size ) {
			return false;
		}

		if ( ! self::same_disk( dirname( $from ), dirname( $to ) ) ) {
			return self::copy( $from, $to, $size );
		}

		if ( is_link( $to ) && ! @unlink( $to ) ) {
			return false;
		}
		// Bind mounts of one disk look like the same one, but rename() can't
		// cross them either: PHP copies then, so check what it left behind.
		$before = self::fingerprint( $to );
		$moved  = @rename( $from, $to );
		$after  = self::fingerprint( $to );
		if ( $moved ) {
			if ( null === $after || $after[0] !== $size ) {
				throw self::incomplete( $to );
			}
			return true;
		}
		if ( $after === $before ) {
			return false;
		}
		if ( null === $before ) {
			@unlink( $to );
		}
		throw self::incomplete( $to );
	}

	/**
	 * Copy a file over a target on another file system, then delete it.
	 *
	 * @param string $from Source file.
	 * @param string $to   Target file.
	 * @param int    $size Size of the source.
	 * @throws FormatException IO, see move().
	 */
	private static function copy( string $from, string $to, int $size ): bool {
		$existed = is_file( $to ) && ! is_link( $to );
		$free    = function_exists( 'disk_free_space' ) ? @disk_free_space( dirname( $to ) ) : false;
		if ( false !== $free && $size - ( $existed ? (int) filesize( $to ) : 0 ) > $free ) {
			throw new FormatException( sprintf( 'There isn\'t enough free disk space to write %s.', PathGuard::printable( basename( $to ) ) ), FormatException::IO );
		}
		if ( is_link( $to ) && ! @unlink( $to ) ) {
			return false;
		}

		$in = @fopen( $from, 'rb' );
		if ( ! $in ) {
			return false;
		}
		$out = @fopen( $to, 'cb' ); // Doesn't empty the file yet: without permission it stays as it is.
		if ( ! $out ) {
			fclose( $in );
			return false;
		}
		$copied = ftruncate( $out, 0 ) ? @stream_copy_to_stream( $in, $out ) : false;
		$done   = @fflush( $out ) && $copied === $size;
		$done   = fclose( $out ) && $done;
		fclose( $in );
		clearstatcache( true, $to );
		if ( ! $done || filesize( $to ) !== $size ) {
			if ( ! $existed ) {
				@unlink( $to ); // Better no file than half of one.
			}
			throw self::incomplete( $to );
		}

		$mode  = fileperms( $from );
		$mtime = filemtime( $from );
		if ( false !== $mode ) {
			@chmod( $to, $mode & 0777 );
		}
		if ( false !== $mtime ) {
			@touch( $to, $mtime );
		}
		@unlink( $from );
		return true;
	}

	/**
	 * Whether two folders are on the same file system, as far as PHP can
	 * tell. Folders, not files: container file systems (overlayfs) report
	 * other device numbers for files.
	 *
	 * @param string $a Folder.
	 * @param string $b Folder.
	 */
	private static function same_disk( string $a, string $b ): bool {
		$a = @stat( $a );
		$b = @stat( $b );
		return ! $a || ! $b || $a['dev'] === $b['dev'];
	}

	/**
	 * What tells a changed file from an unchanged one (null: no file).
	 *
	 * @param string $path File.
	 * @return int[]|null Size, modification time and inode.
	 */
	private static function fingerprint( string $path ): ?array {
		clearstatcache( true, $path );
		$stat = @stat( $path );
		return $stat ? array( (int) $stat['size'], (int) $stat['mtime'], (int) $stat['ino'] ) : null;
	}

	/**
	 * The error for a target that wasn't written completely.
	 *
	 * @param string $to Target file.
	 */
	private static function incomplete( string $to ): FormatException {
		return new FormatException( sprintf( 'Couldn\'t write %s completely. The disk may be full.', PathGuard::printable( basename( $to ) ) ), FormatException::IO );
	}
}
