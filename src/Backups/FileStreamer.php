<?php
/**
 * Sends a local file (or a generated stream) to the browser or another site.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Backups;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams large files in chunks; WP_Filesystem would read them into memory.

/**
 * Streams a file in 1 MB chunks with the right headers, without output
 * buffering (which would hold the whole file in memory) or compression,
 * each chunk with its own time limit, and with support for a single HTTP
 * Range (with If-Range), so browsers can resume interrupted downloads.
 *
 * Callers check permissions and validate the file before calling send().
 */
final class FileStreamer {

	const CHUNK = 1048576;

	/**
	 * Seconds one chunk of a file may take to send.
	 */
	const CHUNK_TIME = 120;

	/**
	 * Send a file and end the request.
	 *
	 * @param string $path         Absolute path (already validated).
	 * @param string $name         File name for the browser.
	 * @param string $content_type Content type.
	 */
	public static function send( string $path, string $name, string $content_type = 'application/octet-stream' ): void {
		clearstatcache( true, $path );
		$size = is_file( $path ) ? (int) filesize( $path ) : -1;
		if ( $size < 0 || ! is_readable( $path ) ) {
			status_header( 404 );
			exit;
		}
		$modified = (int) filemtime( $path );

		self::send_stream(
			$size,
			$name,
			$content_type,
			'"' . substr( hash( 'sha256', $path . '|' . $size . '|' . $modified ), 0, 32 ) . '"',
			$modified,
			static function ( int $start, int $end ) use ( $path ): bool {
				return self::copy_file( $path, $start, $end - $start + 1 );
			}
		);
	}

	/**
	 * Send generated content of a known size and end the request: headers,
	 * Range handling, then $emit( $start, $end ) writes those bytes with
	 * write() / copy_file() and returns false when the client went away.
	 *
	 * @param int      $size         Total size in bytes.
	 * @param string   $name         File name for the browser.
	 * @param string   $content_type Content type.
	 * @param string   $etag         Strong ETag (quoted) that changes when the content does.
	 * @param int      $modified     Last modification time.
	 * @param callable $emit         function ( int $start, int $end ): bool.
	 */
	public static function send_stream( int $size, string $name, string $content_type, string $etag, int $modified, callable $emit ): void {
		list( $start, $end, $partial ) = self::range( $size, $etag, $modified );

		self::prepare();
		if ( headers_sent() ) {
			// Something printed output before this point; the file would be corrupted.
			exit;
		}
		status_header( $partial ? 206 : 200 );
		nocache_headers();
		header( 'Content-Type: ' . $content_type );
		header( 'Content-Disposition: attachment; filename="' . self::header_name( $name ) . '"' );
		header( 'Content-Length: ' . ( $size > 0 ? $end - $start + 1 : 0 ) );
		header( 'Accept-Ranges: bytes' );
		header( 'ETag: ' . $etag );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $modified > 0 ? $modified : time() ) . ' GMT' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Accel-Buffering: no' );
		header( 'Content-Security-Policy: sandbox' );
		if ( $partial ) {
			header( sprintf( 'Content-Range: bytes %d-%d/%d', $start, $end, $size ) );
		}

		if ( 'HEAD' === self::method() || 0 === $size ) {
			exit;
		}
		flush();

		$emit( $start, $end );
		exit;
	}

	/**
	 * Send a file built in memory (the recovery file) as a
	 * download, then stop.
	 *
	 * @param string $bytes        Content.
	 * @param string $name         File name for the browser.
	 * @param string $content_type Content type.
	 */
	public static function send_string( string $bytes, string $name, string $content_type = 'application/octet-stream' ): void {
		self::send_stream(
			strlen( $bytes ),
			$name,
			$content_type,
			'"' . substr( hash( 'sha256', $bytes ), 0, 32 ) . '"',
			time(),
			static function ( int $start, int $end ) use ( $bytes ): bool {
				return self::write( (string) substr( $bytes, $start, $end - $start + 1 ) );
			}
		);
	}

	/**
	 * Write bytes to the client.
	 *
	 * @param string $bytes Bytes.
	 * @return bool False once the client has gone away.
	 */
	public static function write( string $bytes ): bool {
		if ( connection_aborted() ) {
			return false;
		}
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file contents.
		flush();
		return ! connection_aborted();
	}

	/**
	 * Write part of a file to the client in chunks.
	 *
	 * @param string $path   Path.
	 * @param int    $offset First byte.
	 * @param int    $length Number of bytes.
	 * @return bool False when the client went away or the file couldn't be read.
	 */
	public static function copy_file( string $path, int $offset, int $length ): bool {
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return false;
		}
		if ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) {
			fclose( $handle );
			return false;
		}
		$left = $length;
		while ( $left > 0 && ! feof( $handle ) ) {
			self::extend_time();
			$chunk = fread( $handle, (int) min( self::CHUNK, $left ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$left -= strlen( $chunk );
			if ( ! self::write( $chunk ) ) {
				break;
			}
		}
		fclose( $handle );
		return 0 === $left;
	}

	/**
	 * Give the next chunk of a file its own time limit. Only called while
	 * file data is being sent (never for HEAD requests or files built in
	 * memory), so a download of several GB finishes, a stalled one still
	 * stops, and nothing else in the request runs without a limit.
	 */
	private static function extend_time(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::CHUNK_TIME ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Bounded limit for sending one 1 MB chunk of a backup file, renewed only while data flows; the function may be disabled.
		}
	}

	/**
	 * The byte range to send: [start, end, partial]. A single "bytes=" range
	 * is honoured (also "-N" for the last N bytes); several ranges, a
	 * malformed header or an If-Range that doesn't match get the whole file,
	 * as RFC 9110 allows. A range that starts past the end gets 416.
	 *
	 * @param int    $size     Size.
	 * @param string $etag     ETag.
	 * @param int    $modified Last modification time.
	 * @return array{0: int, 1: int, 2: bool}
	 */
	private static function range( int $size, string $etag, int $modified ): array {
		$whole = array( 0, max( 0, $size - 1 ), false );
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) ) : '';
		if ( '' === $range || $size <= 0 || ! in_array( self::method(), array( 'GET', 'HEAD' ), true ) ) {
			return $whole;
		}

		$if_range = isset( $_SERVER['HTTP_IF_RANGE'] ) ? trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_RANGE'] ) ) ) : '';
		if ( '' !== $if_range ) {
			$matches_etag = $if_range === $etag;
			$date         = strtotime( $if_range );
			$matches_date = false !== $date && $modified > 0 && $date >= $modified && '"' !== $if_range[0];
			if ( ! $matches_etag && ! $matches_date ) {
				return $whole;
			}
		}

		if ( ! preg_match( '/^bytes=\s*(\d*)\s*-\s*(\d*)$/i', $range, $matches ) || ( '' === $matches[1] && '' === $matches[2] ) ) {
			return $whole;
		}
		if ( '' === $matches[1] ) {
			// Suffix range: the last N bytes.
			$length = (int) $matches[2];
			if ( $length <= 0 ) {
				self::unsatisfiable( $size );
			}
			return array( max( 0, $size - $length ), $size - 1, true );
		}

		$start = (int) $matches[1];
		$end   = '' === $matches[2] ? $size - 1 : min( $size - 1, (int) $matches[2] );
		if ( $start >= $size ) {
			self::unsatisfiable( $size );
		}
		if ( $start > $end ) {
			return $whole;
		}
		return array( $start, $end, true );
	}

	/**
	 * No output buffers or compression while streaming.
	 */
	private static function prepare(): void {
		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_apache_setenv -- Apache only: no compression of archives.
		}
		@ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- Compressing archives wastes CPU and breaks Content-Length.

		// Discard everything buffered so far (whitespace, notices); stop at a
		// buffer that can't be removed instead of looping forever.
		$level = ob_get_level();
		while ( $level > 0 ) {
			@ob_end_clean(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A buffer started without PHP_OUTPUT_HANDLER_REMOVABLE raises a notice.
			$now = ob_get_level();
			if ( $now >= $level ) {
				break;
			}
			$level = $now;
		}
	}

	/**
	 * The request method.
	 */
	private static function method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/**
	 * A file name that is safe inside a quoted header value.
	 *
	 * @param string $name File name.
	 */
	private static function header_name( string $name ): string {
		$name = (string) preg_replace( '/[^A-Za-z0-9._ -]/', '', $name );
		return '' !== $name ? $name : 'download';
	}

	/**
	 * Answer 416 Range Not Satisfiable.
	 *
	 * @param int $size File size.
	 */
	private static function unsatisfiable( int $size ): void {
		status_header( 416 );
		header( 'Content-Range: bytes */' . $size );
		exit;
	}
}
