<?php
/**
 * Resumable uploads and downloads through a destination.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Destinations\DestinationConfig;
use Symelo\Backups\Destinations\DestinationInterface;
use Symelo\Backups\Files\Fs;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps DestinationInterface::upload()/download() with the checks a job
 * needs: a call that makes no progress several times in a row is a failure
 * (so a broken connection can't keep a job busy forever), downloads land in
 * a ".part" file that is renamed only when complete and of the expected size.
 *
 * Destinations throw \RuntimeException for failures that retrying won't
 * fix; those propagate to the caller.
 */
final class Transfer {

	/**
	 * Calls in a row without progress before giving up.
	 */
	const MAX_STALLS = 8;

	/**
	 * Upload (part of) a file. Check retry_at() when it isn't done.
	 *
	 * @param DestinationInterface $type     Destination type.
	 * @param DestinationConfig    $config   Destination.
	 * @param string               $local    Local file.
	 * @param string               $remote   Relative remote name.
	 * @param array<string, mixed> $state    State ([] at first).
	 * @param float                $deadline microtime(true) to stop by.
	 * @return array<string, mixed> State; 'done' => true when finished.
	 * @throws \RuntimeException When the upload fails.
	 */
	public static function upload( DestinationInterface $type, DestinationConfig $config, string $local, string $remote, array $state, float $deadline ): array {
		if ( ! is_file( $local ) ) {
			throw new \RuntimeException( esc_html( sprintf( 'The file %s is missing locally.', basename( $local ) ) ) );
		}

		$inner  = (array) ( $state['inner'] ?? array() );
		$before = (int) ( $inner['bytes'] ?? 0 );
		$result = $type->upload( $config, $local, $remote, $inner, $deadline );
		if ( ! is_array( $result ) ) {
			throw new \RuntimeException( 'The destination returned an invalid upload state.' );
		}

		return self::track( $state, $result, $before, 'upload' );
	}

	/**
	 * Download (part of) a file into "{local}.part"; renamed to $local when
	 * complete.
	 *
	 * @param DestinationInterface $type     Destination type.
	 * @param DestinationConfig    $config   Destination.
	 * @param string               $remote   Relative remote name.
	 * @param string               $local    Local file (final name).
	 * @param int                  $size     Expected size (-1 when unknown).
	 * @param array<string, mixed> $state    State ([] at first).
	 * @param float                $deadline microtime(true) to stop by.
	 * @return array<string, mixed> State; 'done' => true when finished.
	 * @throws \RuntimeException When the download fails.
	 */
	public static function download( DestinationInterface $type, DestinationConfig $config, string $remote, string $local, int $size, array $state, float $deadline ): array {
		$part = $local . '.part';
		if ( ! $state ) {
			// Start over: a previous attempt may have left an unknown state behind.
			self::discard_download( $local );
		}

		$inner  = (array) ( $state['inner'] ?? array() );
		$before = (int) ( $inner['bytes'] ?? 0 );
		try {
			$result = $type->download( $config, $remote, $part, $inner, $deadline );
			if ( ! is_array( $result ) ) {
				throw new \RuntimeException( 'The destination returned an invalid download state.' );
			}
			$state = self::track( $state, $result, $before, 'download' );
		} catch ( \Throwable $e ) {
			self::discard_download( $local );
			throw $e;
		}
		if ( empty( $state['done'] ) ) {
			return $state;
		}

		$actual = Fs::size( $part );
		if ( $size >= 0 && $actual !== $size ) {
			Fs::delete( $part );
			throw new \RuntimeException( esc_html( sprintf( 'The downloaded file %1$s has %2$d bytes instead of %3$d. It may have been changed or damaged on the destination.', basename( $local ), $actual, $size ) ) );
		}
		Fs::delete( $local );
		if ( ! Fs::rename( $part, $local ) ) {
			throw new \RuntimeException( esc_html( sprintf( 'The downloaded file %s could not be saved.', basename( $local ) ) ) );
		}
		return $state;
	}

	/**
	 * Stop an upload that won't be finished (job cancelled, destination
	 * failed): aborts S3/B2 multipart uploads and removes partial SFTP/FTP
	 * files, for destinations that support it. Never throws.
	 *
	 * @param DestinationInterface $type   Destination type.
	 * @param DestinationConfig    $config Destination.
	 * @param string               $remote Relative remote name.
	 * @param array<string, mixed> $state  State from upload().
	 */
	public static function abort_upload( DestinationInterface $type, DestinationConfig $config, string $remote, array $state ): void {
		$inner = (array) ( $state['inner'] ?? array() );
		if ( ! $inner || ! method_exists( $type, 'abort_upload' ) ) {
			return;
		}
		try {
			$type->abort_upload( $config, $remote, $inner );
		} catch ( \Throwable $e ) {
			unset( $e ); // Best effort.
		}
	}

	/**
	 * Remove what an abandoned download left behind.
	 *
	 * @param string $local Local file (final name).
	 */
	public static function discard_download( string $local ): void {
		Fs::delete( $local . '.part' );
		Fs::delete( $local . '.part.chunk' );
	}

	/**
	 * When the destination wants the next attempt (microtime), or 0.
	 * Destinations report temporary failures as retries/retry_at/error in
	 * their state; callers must not call again before retry_at.
	 *
	 * @param array<string, mixed> $state State from upload() or download().
	 */
	public static function retry_at( array $state ): float {
		return (float) ( $state['inner']['retry_at'] ?? 0 );
	}

	/**
	 * The destination's last temporary error ('' when none).
	 *
	 * @param array<string, mixed> $state State from upload() or download().
	 */
	public static function last_error( array $state ): string {
		return (string) ( $state['inner']['error'] ?? '' );
	}

	/**
	 * Record progress and detect stalls.
	 *
	 * A destination that reports its own retries (temporary failures) gives
	 * up by itself after repeated failures, so it gets a much higher limit;
	 * one that silently makes no progress fails after MAX_STALLS calls.
	 *
	 * @param array<string, mixed> $state     Outer state.
	 * @param array<string, mixed> $result    Destination state.
	 * @param int                  $before    Bytes before the call.
	 * @param string               $direction upload or download.
	 * @return array<string, mixed>
	 * @throws \RuntimeException After too many calls without progress.
	 */
	private static function track( array $state, array $result, int $before, string $direction ): array {
		$done  = ! empty( $result['done'] );
		$bytes = (int) ( $result['bytes'] ?? 0 );

		$stalls = (int) ( $state['stalls'] ?? 0 );
		$stalls = ( $done || $bytes > $before ) ? 0 : $stalls + 1;
		$limit  = isset( $result['retries'] ) || isset( $result['retry_at'] ) ? self::MAX_STALLS * 8 : self::MAX_STALLS;
		if ( $stalls >= $limit ) {
			$error = (string) ( $result['error'] ?? '' );
			throw new \RuntimeException(
				esc_html(
					sprintf( 'The %s made no progress after %d attempts. The connection to the destination may be blocked or too slow.', $direction, $stalls )
					. ( '' !== $error ? ' Last error: ' . $error : '' )
				)
			);
		}

		return array(
			'inner'  => $result,
			'stalls' => $stalls,
			'bytes'  => $bytes,
			'done'   => $done,
		);
	}
}
