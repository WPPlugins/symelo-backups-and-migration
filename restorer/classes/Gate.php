<?php
/**
 * Lockout after repeated wrong keys.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Shared with the recovery file, which runs without WordPress, so WP_Filesystem isn't available; the counter file needs flock().

/**
 * A file-based counter of wrong tokens and keys: at most LIMIT failures per
 * client address and GLOBAL_LIMIT in total within WINDOW seconds. Client
 * addresses are stored as hashes. Only REMOTE_ADDR counts (Http::client_ip());
 * forwarded headers are easy to fake, so they're never trusted.
 *
 * The tokens and keys can't be guessed anyway (restore and recovery keys are
 * 256-bit random values),
 * so the lockout only reduces noise. That's why it fails open: when the
 * counter file can't be read or written, nobody is locked out, and the
 * problem goes to PHP's error log.
 */
final class Gate {

	const LIMIT        = 10;
	const GLOBAL_LIMIT = 100;
	const WINDOW       = 900;
	const MAX_CLIENTS  = 1000;

	private string $file;

	/**
	 * Whether a counter problem was logged in this request.
	 */
	private static bool $reported = false;

	/**
	 * Constructor.
	 *
	 * @param string $file Counter file (JSON).
	 */
	public function __construct( string $file ) {
		$this->file = $file;
	}

	/**
	 * Seconds until the client may try again (0 = may try now).
	 *
	 * @param string $ip Client address.
	 */
	public function wait( string $ip ): int {
		$data = $this->update( null );
		if ( null === $data ) {
			return 0; // Fail open (see the class description).
		}
		$now  = time();
		$wait = 0;
		foreach ( array( array( $data['ip'][ self::hash( $ip ) ] ?? array(), self::LIMIT ), array( $data['all'], self::GLOBAL_LIMIT ) ) as $check ) {
			list( $times, $limit ) = $check;
			if ( count( $times ) >= $limit ) {
				sort( $times );
				$oldest = (int) $times[ count( $times ) - $limit ];
				$wait   = max( $wait, $oldest + self::WINDOW - $now );
			}
		}
		return max( 0, $wait );
	}

	/**
	 * Tries left for a client before the lockout (0 when the counter can't be
	 * read, so no number is shown).
	 *
	 * @param string $ip Client address.
	 */
	public function remaining( string $ip ): int {
		$data = $this->update( null );
		if ( null === $data ) {
			return 0;
		}
		return max( 0, self::LIMIT - count( $data['ip'][ self::hash( $ip ) ] ?? array() ) );
	}

	/**
	 * Count a wrong token or key.
	 *
	 * @param string $ip Client address.
	 */
	public function fail( string $ip ): void {
		$hash = self::hash( $ip );
		$this->update(
			static function ( array $data ) use ( $hash ): array {
				$data['ip'][ $hash ][] = time();
				$data['all'][]         = time();
				return $data;
			}
		);
	}

	/**
	 * Forget the failures of a client after a correct key.
	 *
	 * @param string $ip Client address.
	 */
	public function clear( string $ip ): void {
		$hash = self::hash( $ip );
		$this->update(
			static function ( array $data ) use ( $hash ): array {
				unset( $data['ip'][ $hash ] );
				return $data;
			}
		);
	}

	/**
	 * Read (and optionally change) the counter under an exclusive lock.
	 *
	 * @param callable|null $change Receives and returns the data; null to only read.
	 * @return array{ip: array<string, int[]>, all: int[]}|null Null when the file can't be used.
	 */
	private function update( ?callable $change ): ?array {
		$handle = @fopen( $this->file, 'c+' );
		if ( ! $handle ) {
			$this->report( 'can\'t be opened' );
			return null;
		}
		// Never wait long: on some file systems a lock can hang, and the gate
		// fails open anyway (two seconds, then the request goes on).
		$tries = 0;
		while ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			if ( ++$tries > 40 ) {
				fclose( $handle );
				$this->report( 'can\'t be locked' );
				return null;
			}
			usleep( 50000 );
		}

		$raw = stream_get_contents( $handle );
		if ( false === $raw ) {
			flock( $handle, LOCK_UN );
			fclose( $handle );
			$this->report( 'can\'t be read' );
			return null;
		}
		$data = '' !== $raw ? json_decode( $raw, true ) : null;
		$data = self::prune( is_array( $data ) ? $data : array() );

		if ( null !== $change ) {
			$data    = self::prune( $change( $data ) );
			$json    = (string) json_encode( $data );
			$written = ftruncate( $handle, 0 ) && rewind( $handle ) && strlen( $json ) === fwrite( $handle, $json ) && fflush( $handle );
			if ( ! $written ) {
				$this->report( 'can\'t be written' );
			}
		}

		flock( $handle, LOCK_UN );
		fclose( $handle );
		return $data;
	}

	/**
	 * Log a counter problem once per request (the gate then lets requests
	 * through).
	 *
	 * @param string $what What went wrong.
	 */
	private function report( string $what ): void {
		if ( self::$reported ) {
			return;
		}
		self::$reported = true;
		error_log( 'Symelo Backups restorer: the counter of wrong keys (' . $this->file . ') ' . $what . ', so wrong keys aren\'t limited right now. Check that the restorer\'s data folder is writable for the web server.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The restorer runs without WordPress; this is its only log for problems outside a restore.
	}

	/**
	 * Drop entries older than the window, and all but the newest ones wait()
	 * looks at, so a flood of wrong keys can't grow the file without bounds.
	 *
	 * @param array<string, mixed> $data Raw data.
	 * @return array{ip: array<string, int[]>, all: int[]}
	 */
	private static function prune( array $data ): array {
		$since = time() - self::WINDOW;
		$keep  = static function ( $times, int $limit ) use ( $since ): array {
			$out = array();
			foreach ( is_array( $times ) ? $times : array() as $time ) {
				if ( is_int( $time ) && $time > $since ) {
					$out[] = $time;
				}
			}
			sort( $out );
			return array_slice( $out, -$limit );
		};

		$ips = array();
		foreach ( is_array( $data['ip'] ?? null ) ? $data['ip'] : array() as $hash => $times ) {
			$times = $keep( $times, self::LIMIT );
			if ( $times && preg_match( '/^[a-f0-9]{64}$/', (string) $hash ) ) {
				$ips[ (string) $hash ] = $times;
			}
		}

		return array(
			'ip'  => array_slice( $ips, -self::MAX_CLIENTS, null, true ),
			'all' => $keep( $data['all'] ?? array(), self::GLOBAL_LIMIT ),
		);
	}

	/**
	 * Hashed client address.
	 *
	 * @param string $ip Client address.
	 */
	private static function hash( string $ip ): string {
		return hash( 'sha256', 'symelo-restorer|' . $ip );
	}
}
