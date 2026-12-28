<?php
/**
 * Per-job log files.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Log files in our own storage folder.

/**
 * logs/{job id}.log, one line per event:
 * "2026-10-12 19:15:00 UTC  INFO   Backing up the database".
 *
 * Lines pass through redact() so tokens, signatures and passwords that
 * might appear in error messages (URLs of cloud APIs, for example) never
 * reach the log. A log stops growing at MAX_BYTES (errors are still added).
 */
final class JobLog {

	const MAX_BYTES = 5242880;

	/**
	 * Log file of a job.
	 *
	 * @param string $job_id Job ID.
	 */
	public static function path( string $job_id ): string {
		return Storage::path( 'logs' ) . '/' . $job_id . '.log';
	}

	/**
	 * Add a line.
	 *
	 * @param string $job_id  Job ID.
	 * @param string $message Message.
	 * @param string $level   info, warning or error.
	 */
	public static function write( string $job_id, string $message, string $level = 'info' ): void {
		if ( ! JobStore::is_id( $job_id ) ) {
			return;
		}
		$path = self::path( $job_id );
		if ( 'error' !== $level && Fs::size( $path ) > self::MAX_BYTES ) {
			return;
		}

		// Plain text: messages of exceptions thrown inside WordPress are HTML-escaped.
		$message = self::redact( Message::plain( str_replace( array( "\r\n", "\r", "\n" ), ' | ', trim( $message ) ) ) );
		$line    = sprintf( "%s UTC  %-7s %s\n", gmdate( 'Y-m-d H:i:s' ), strtoupper( $level ), $message );
		file_put_contents( $path, $line, FILE_APPEND | LOCK_EX );
	}

	/**
	 * The end of a log.
	 *
	 * @param string $job_id    Job ID.
	 * @param int    $max_bytes Maximum bytes to return.
	 */
	public static function tail( string $job_id, int $max_bytes = 200000 ): string {
		if ( ! JobStore::is_id( $job_id ) ) {
			return '';
		}
		$path = self::path( $job_id );
		$size = Fs::size( $path );
		if ( 0 === $size ) {
			return '';
		}

		$max_bytes = max( 1024, $max_bytes );
		$handle    = Fs::open_read( $path, max( 0, $size - $max_bytes ) );
		if ( null === $handle ) {
			return '';
		}
		$text = (string) stream_get_contents( $handle );
		Fs::close( $handle );

		// Start at a full line.
		if ( $size > $max_bytes ) {
			$newline = strpos( $text, "\n" );
			$text    = false === $newline ? $text : substr( $text, $newline + 1 );
		}
		return $text;
	}

	/**
	 * Mask secrets in a message.
	 *
	 * @param string $text Text.
	 */
	public static function redact( string $text ): string {
		$patterns = array(
			// Query parameters and fields that carry credentials.
			'/((?:access_token|refresh_token|client_secret|password|passwd|token|key|sig|signature|code|secret|X-Amz-Signature|X-Amz-Credential|X-Amz-Security-Token|se|sp|sv)=)[^&\s"\']+/i' => '$1***',
			// Authorization headers.
			'/(Authorization:\s*(?:Bearer|Basic|AWS4-HMAC-SHA256|SharedKey)?\s*)[^\s"\']+/i' => '$1***',
			'/("(?:access_token|refresh_token|client_secret|password|token|secret)"\s*:\s*")[^"]*"/i' => '$1***"',
			// user:password@ in URLs.
			'#(\w+://[^:/\s@]+:)[^@\s/]+@#' => '$1***@',
		);
		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $text );
	}

	/**
	 * Delete a job's log.
	 *
	 * @param string $job_id Job ID.
	 */
	public static function delete( string $job_id ): void {
		if ( JobStore::is_id( $job_id ) ) {
			Fs::delete( self::path( $job_id ) );
		}
	}
}
