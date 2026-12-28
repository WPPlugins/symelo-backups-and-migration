<?php
/**
 * Job files.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Small marker files in our own storage folder.

/**
 * Stores each job as jobs/{id}.json (written atomically), so restoring an
 * older database never loses track of running work.
 *
 * Two marker files avoid read-modify-write races between the runner and
 * admin requests:
 * - {id}.active exists while the job is queued or running, so finding the
 *   current job only lists markers instead of reading every job file;
 * - {id}.cancel is a cancellation request the runner picks up.
 *
 * {id}.tokens holds the SHA-256 hashes of the job's status tokens (with
 * when each expires), never the tokens themselves; see
 * JobManager::issue_status_token(). {id}.seen names the last step an admin
 * page has shown (a domain change waits for its page to see "switch").
 *
 * Job IDs sort by creation time: job-{Ymd}-{His}-{microseconds}-{random}.
 */
final class JobStore {

	const ID_PATTERN = '/^job-\d{8}-\d{6}-\d{6}-[a-z0-9]{4}$/';

	/**
	 * Status tokens kept per job (one per page that asked).
	 */
	const MAX_STATUS_TOKENS = 5;

	/**
	 * A new job ID.
	 */
	public static function new_id(): string {
		$now = microtime( true );
		return sprintf(
			'job-%s-%06d-%s',
			gmdate( 'Ymd-His', (int) $now ),
			(int) ( ( $now - floor( $now ) ) * 1000000 ),
			strtolower( wp_generate_password( 4, false ) )
		);
	}

	/**
	 * Whether a string is a job ID.
	 *
	 * @param string $id Candidate.
	 */
	public static function is_id( string $id ): bool {
		return (bool) preg_match( self::ID_PATTERN, $id );
	}

	/**
	 * The jobs folder.
	 */
	public function dir(): string {
		return Storage::path( 'jobs' );
	}

	/**
	 * Read a job.
	 *
	 * @param string $id Job ID.
	 * @return array<string, mixed>|null
	 */
	public function read( string $id ): ?array {
		if ( ! self::is_id( $id ) ) {
			return null;
		}
		$job = Fs::read_json( $this->dir() . '/' . $id . '.json', 10485760 );
		return isset( $job['id'] ) && $job['id'] === $id ? $job : null;
	}

	/**
	 * Save a job.
	 *
	 * @param array<string, mixed> $job Job.
	 * @throws \RuntimeException When the file can't be written.
	 */
	public function write( array $job ): void {
		$job['updated'] = time();
		if ( ! Fs::write_json( $this->dir() . '/' . $job['id'] . '.json', $job ) ) {
			throw new \RuntimeException( 'The job status could not be saved. Check the free disk space and the permissions of the uploads folder.' );
		}
	}

	/**
	 * IDs of queued and running jobs, oldest first.
	 *
	 * @return string[]
	 */
	public function active_ids(): array {
		$ids = array();
		foreach ( (array) glob( $this->dir() . '/job-*.active' ) as $file ) {
			$id = basename( (string) $file, '.active' );
			if ( self::is_id( $id ) ) {
				$ids[] = $id;
			}
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * Mark a job as queued or running.
	 *
	 * @param string $id Job ID.
	 */
	public function mark_active( string $id ): void {
		file_put_contents( $this->dir() . '/' . $id . '.active', '' );
	}

	/**
	 * Mark a job as finished.
	 *
	 * @param string $id Job ID.
	 */
	public function unmark_active( string $id ): void {
		Fs::delete( $this->dir() . '/' . $id . '.active' );
	}

	/**
	 * Ask the runner to cancel a job.
	 *
	 * @param string $id Job ID.
	 */
	public function request_cancel( string $id ): void {
		file_put_contents( $this->dir() . '/' . $id . '.cancel', (string) time() );
	}

	/**
	 * Whether cancellation was requested.
	 *
	 * @param string $id Job ID.
	 */
	public function cancel_requested( string $id ): bool {
		clearstatcache( true, $this->dir() . '/' . $id . '.cancel' );
		return is_file( $this->dir() . '/' . $id . '.cancel' );
	}

	/**
	 * Forget a cancellation request.
	 *
	 * @param string $id Job ID.
	 */
	public function clear_cancel( string $id ): void {
		Fs::delete( $this->dir() . '/' . $id . '.cancel' );
	}

	/**
	 * Remember a status token's hash. Expired entries are dropped, and only
	 * the newest MAX_STATUS_TOKENS are kept.
	 *
	 * @param string $id      Job ID.
	 * @param string $hash    SHA-256 of the token (hex).
	 * @param int    $expires Timestamp.
	 */
	public function add_status_token( string $id, string $hash, int $expires ): void {
		if ( ! self::is_id( $id ) || ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
			return;
		}
		$tokens   = $this->status_tokens( $id );
		$tokens[] = array(
			'hash'    => $hash,
			'expires' => $expires,
		);
		Fs::write_json( $this->dir() . '/' . $id . '.tokens', array_slice( $tokens, -self::MAX_STATUS_TOKENS ) );
	}

	/**
	 * The job's status tokens that haven't expired.
	 *
	 * @param string $id Job ID.
	 * @return array<int, array{hash: string, expires: int}>
	 */
	public function status_tokens( string $id ): array {
		if ( ! self::is_id( $id ) ) {
			return array();
		}
		$tokens = array();
		foreach ( Fs::read_json( $this->dir() . '/' . $id . '.tokens', 65536 ) as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['hash'] ?? null ) && (int) ( $entry['expires'] ?? 0 ) > time() ) {
				$tokens[] = array(
					'hash'    => $entry['hash'],
					'expires' => (int) $entry['expires'],
				);
			}
		}
		return $tokens;
	}

	/**
	 * Note that an admin page has shown this step of the job.
	 *
	 * @param string $id   Job ID.
	 * @param string $step Step (a key).
	 */
	public function mark_seen( string $id, string $step ): void {
		if ( self::is_id( $id ) && '' !== sanitize_key( $step ) ) {
			file_put_contents( $this->dir() . '/' . $id . '.seen', sanitize_key( $step ) );
		}
	}

	/**
	 * The last step an admin page has shown ('' when none).
	 *
	 * @param string $id Job ID.
	 */
	public function seen( string $id ): string {
		$file = $this->dir() . '/' . $id . '.seen';
		clearstatcache( true, $file );
		if ( ! self::is_id( $id ) || ! is_file( $file ) ) {
			return '';
		}
		return sanitize_key( (string) file_get_contents( $file, false, null, 0, 64 ) );
	}

	/**
	 * All job IDs, newest first.
	 *
	 * @return string[]
	 */
	public function all_ids(): array {
		$ids = array();
		foreach ( (array) glob( $this->dir() . '/job-*.json' ) as $file ) {
			$id = basename( (string) $file, '.json' );
			if ( self::is_id( $id ) ) {
				$ids[] = $id;
			}
		}
		rsort( $ids );
		return $ids;
	}

	/**
	 * Delete a job file and its markers.
	 *
	 * @param string $id Job ID.
	 */
	public function delete( string $id ): void {
		if ( ! self::is_id( $id ) ) {
			return;
		}
		foreach ( array( '.json', '.active', '.cancel', '.tokens', '.seen' ) as $suffix ) {
			Fs::delete( $this->dir() . '/' . $id . $suffix );
		}
	}

	/**
	 * Scratch folder of a job (tmp/{id}).
	 *
	 * @param string $id     Job ID.
	 * @param bool   $create Create it.
	 */
	public static function tmp_dir( string $id, bool $create = true ): string {
		$dir = Storage::path( 'tmp' ) . '/' . $id;
		if ( $create ) {
			Fs::mkdir( $dir );
		}
		return $dir;
	}
}
