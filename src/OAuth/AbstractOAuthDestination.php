<?php
/**
 * Shared code for cloud drives that sign in with OAuth (Google Drive, Dropbox, OneDrive).
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\OAuth;

use Symelo\Backups\Destinations\DestinationConfig;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Implements the parts of DestinationInterface the three drives share:
 *
 * - Requests through the WordPress HTTP API with the account's access token,
 *   refreshed once when the provider answers 401.
 * - A resumable transfer loop: one step (a request) at a time until done or
 *   until the next step wouldn't fit before the deadline. Temporary failures
 *   (rate limits, server errors, network problems) are recorded in the state
 *   with a backoff, using the same keys as Destinations\AbstractDestination:
 *   retries (failures in a row), retry_at (microtime of the next attempt)
 *   and error (message), cleared again on progress. The job simply calls
 *   again in the next slice; after MAX_FAILURES in a row without progress
 *   the transfer fails for good with a \RuntimeException.
 * - Chunked reads from the local file and Range downloads appended to the
 *   local file, so memory use stays at about one chunk.
 *
 * Transfer state (JSON, kept by the job between slices): done, bytes, size,
 * chunk (current chunk size), last (seconds the last step took), retries,
 * retry_at, error, stalled, check (verify the remote progress first),
 * restarts, plus provider keys. Upload URLs that work without a token are
 * stored encrypted with Support\Crypto.
 */
abstract class AbstractOAuthDestination implements OAuthDestinationInterface {

	const TIMEOUT          = 30;
	const TRANSFER_TIMEOUT = 60;
	const MAX_FAILURES     = 8;
	const MAX_WAIT         = 60;
	const MAX_RESTARTS     = 3;
	const MAX_STALLED      = 20;

	// A chunk that takes longer than SLOW_STEP seconds halves the chunk size;
	// one faster than FAST_STEP doubles it again (up to $chunk_size).
	const SLOW_STEP = 20;
	const FAST_STEP = 5;

	/**
	 * Chunk sizes must be a multiple of this (bytes).
	 *
	 * @var int
	 */
	protected int $chunk_unit = 1048576;

	/**
	 * Default and largest chunk size (bytes).
	 *
	 * @var int
	 */
	protected int $chunk_size = 8388608;

	/**
	 * Fields of the provider's app (client ID and secret, tenant…).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	abstract protected function app_fields(): array;

	/**
	 * Help text of the folder field.
	 */
	abstract protected function folder_help(): string;

	/**
	 * Turn an unsuccessful response into an exception with a helpful message.
	 *
	 * @param array<string, mixed> $response Response from http().
	 */
	abstract protected function error( array $response ): ApiException;

	/**
	 * Find the remote file and record its size in $state['size'] (plus any
	 * IDs needed later). Throws when the file doesn't exist.
	 *
	 * @param DestinationConfig    $config   Config.
	 * @param string[]             $segments Full remote path.
	 * @param array<string, mixed> $state    State.
	 * @param array<string, mixed> $context  Per-request cache (not saved).
	 * @return array<string, mixed> State.
	 */
	abstract protected function download_start( DestinationConfig $config, array $segments, array $state, array &$context ): array;

	/**
	 * Bytes $start to $end (inclusive) of the remote file.
	 *
	 * @param DestinationConfig    $config   Config.
	 * @param string[]             $segments Full remote path.
	 * @param array<string, mixed> $state    State.
	 * @param int                  $start    First byte.
	 * @param int                  $end      Last byte.
	 * @param array<string, mixed> $context  Per-request cache (not saved).
	 */
	abstract protected function download_range( DestinationConfig $config, array $segments, array $state, int $start, int $end, array &$context ): string;

	public function fields(): array {
		return array_merge(
			$this->app_fields(),
			array(
				self::field(
					'folder',
					__( 'Folder', 'symelo-backups-and-migration' ),
					'text',
					array(
						'default'     => 'SymeloBackups',
						'placeholder' => 'SymeloBackups',
						'format'      => 'folder',
						'help'        => $this->folder_help(),
					)
				),
			)
		);
	}

	public function capabilities(): array {
		return array(
			'list'     => true,
			'download' => true,
			'delete'   => true,
		);
	}

	/**
	 * Only the WordPress HTTP API is needed.
	 */
	public function is_available(): bool {
		return true;
	}

	public function unavailable_reason(): string {
		return '';
	}

	public function connect_label(): string {
		/* translators: %s: service name, e.g. Google Drive */
		return sprintf( __( 'Connect %s', 'symelo-backups-and-migration' ), $this->provider() );
	}

	/**
	 * Advice to add to a failed sign-in, from the provider's error code and
	 * description ('' when there's nothing specific to say).
	 *
	 * @param string $message Error code and description from the provider.
	 */
	public function sign_in_hint( string $message ): string {
		unset( $message );
		return '';
	}

	/**
	 * Connection test through the public methods: upload a small file, find
	 * it in the listing, download and compare it, delete it.
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	public function test( DestinationConfig $config ) {
		$token = Plugin::instance()->oauth()->access_token( $config );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$provider = $this->provider();
		$local    = Storage::path( 'tmp' ) . '/connection-test-' . strtolower( wp_generate_password( 12, false ) ) . '.txt';
		$remote   = 'symelo-connection-test-' . strtolower( wp_generate_password( 8, false ) ) . '.txt';
		$contents = "Symelo Backups connection test.\nThis file is deleted right away. If it is still here, you can delete it.\n" . wp_generate_password( 32, false ) . "\n";

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary file in our own folder.
		if ( false === file_put_contents( $local, $contents ) ) {
			return new \WP_Error( 'symelo_backups_test', __( 'Could not write a temporary file in the backup storage folder. Check that the uploads folder is writable.', 'symelo-backups-and-migration' ) );
		}

		$error    = '';
		$uploaded = false;
		try {
			$deadline = microtime( true ) + 20;
			$state    = $this->until_done(
				function ( array $state ) use ( $config, $local, $remote, $deadline ) {
					return $this->upload( $config, $local, $remote, $state, $deadline );
				},
				$deadline
			);

			if ( empty( $state['done'] ) ) {
				/* translators: 1: service name, 2: error message */
				$error = sprintf( __( 'Uploading a test file to %1$s didn\'t finish: %2$s', 'symelo-backups-and-migration' ), $provider, (string) ( $state['error'] ?? __( 'no answer in time.', 'symelo-backups-and-migration' ) ) );
			} else {
				$uploaded = true;
				$error    = $this->read_back( $config, $remote, $contents, $local . '.copy' );
			}
		} catch ( \RuntimeException $e ) {
			if ( $uploaded ) {
				/* translators: 1: service name, 2: error message */
				$error = sprintf( __( 'Reading the test file back from %1$s failed: %2$s', 'symelo-backups-and-migration' ), $provider, Message::of( $e ) );
			} else {
				/* translators: 1: service name, 2: error message */
				$error = sprintf( __( 'Uploading a test file to %1$s failed: %2$s', 'symelo-backups-and-migration' ), $provider, Message::of( $e ) );
			}
		} finally {
			wp_delete_file( $local );
			wp_delete_file( $local . '.copy' );
		}

		if ( $uploaded ) {
			$deleted = $this->delete( $config, $remote );
			if ( is_wp_error( $deleted ) && '' === $error ) {
				/* translators: 1: service name, 2: error message */
				$error = sprintf( __( 'A test file was uploaded to %1$s but couldn\'t be deleted, so old backups can\'t be removed automatically: %2$s', 'symelo-backups-and-migration' ), $provider, $deleted->get_error_message() );
			}
		}

		return '' === $error ? true : new \WP_Error( 'symelo_backups_test', $error );
	}

	/**
	 * Check that an uploaded test file is listed and downloads unchanged.
	 *
	 * @param DestinationConfig $config   Config.
	 * @param string            $remote   Relative remote name.
	 * @param string            $contents Expected contents.
	 * @param string            $copy     Local path for the downloaded copy.
	 * @return string Error message, '' when everything worked.
	 */
	private function read_back( DestinationConfig $config, string $remote, string $contents, string $copy ): string {
		$provider = $this->provider();

		$listed = $this->list_files( $config, $remote );
		if ( is_wp_error( $listed ) ) {
			/* translators: 1: service name, 2: error message */
			return sprintf( __( 'Listing the files on %1$s failed: %2$s', 'symelo-backups-and-migration' ), $provider, $listed->get_error_message() );
		}

		$found = false;
		foreach ( $listed as $file ) {
			if ( $remote === $file['name'] && strlen( $contents ) === (int) $file['size'] ) {
				$found = true;
			}
		}
		if ( ! $found ) {
			/* translators: %s: service name */
			return sprintf( __( 'A test file was uploaded to %s but didn\'t appear in the file list.', 'symelo-backups-and-migration' ), $provider );
		}

		$deadline = microtime( true ) + 15;
		$state    = $this->until_done(
			function ( array $state ) use ( $config, $remote, $copy, $deadline ) {
				return $this->download( $config, $remote, $copy, $state, $deadline );
			},
			$deadline
		);
		if ( empty( $state['done'] ) ) {
			/* translators: 1: service name, 2: error message */
			return sprintf( __( 'Downloading the test file from %1$s didn\'t finish: %2$s', 'symelo-backups-and-migration' ), $provider, (string) ( $state['error'] ?? __( 'no answer in time.', 'symelo-backups-and-migration' ) ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temporary file.
		if ( file_get_contents( $copy ) !== $contents ) {
			/* translators: %s: service name */
			return sprintf( __( 'The test file downloaded from %s didn\'t match the one uploaded.', 'symelo-backups-and-migration' ), $provider );
		}
		return '';
	}

	/**
	 * Call a resumable transfer until it's done, a few times at most.
	 *
	 * @param callable $call     function ( array $state ): array.
	 * @param float    $deadline microtime(true) to stop by.
	 * @return array<string, mixed> Last state.
	 */
	private function until_done( callable $call, float $deadline ): array {
		$state = array();
		for ( $attempt = 0; $attempt < 5 && empty( $state['done'] ); $attempt++ ) {
			if ( $attempt > 0 && microtime( true ) >= $deadline ) {
				break;
			}
			$state = $call( $state );
		}
		return $state;
	}

	/**
	 * Download (part of) a remote file with Range requests, appending to the
	 * local file.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $remote_name Relative remote name.
	 * @param string               $local_file  Absolute path.
	 * @param array<string, mixed> $state       State from the previous call ([] at first).
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws ApiException On a failure that retrying won't fix.
	 */
	public function download( DestinationConfig $config, string $remote_name, string $local_file, array $state, float $deadline ): array {
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}

		$segments = $this->remote_segments( $config, $remote_name );
		$state    = $this->begin_download( $local_file, $state );
		$context  = array();

		return $this->transfer(
			$state,
			$deadline,
			function ( array $state ) use ( $config, $segments, $local_file, &$context ) {
				if ( ! isset( $state['size'] ) ) {
					$state         = $this->download_start( $config, $segments, $state, $context );
					$state['size'] = (int) ( $state['size'] ?? 0 );
					$state['done'] = 0 === $state['size'];
					return $state;
				}

				$start   = (int) $state['bytes'];
				$end     = min( (int) $state['size'], $start + (int) $state['chunk'] ) - 1;
				$started = microtime( true );
				$data    = $this->download_range( $config, $segments, $state, $start, $end, $context );

				self::write_chunk( $local_file, $start, $data );
				$state['bytes'] = $start + strlen( $data );
				$state['done']  = $state['bytes'] >= (int) $state['size'];

				return $this->adapt_chunk( $state, strlen( $data ), microtime( true ) - $started );
			}
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * HTTP
	 * ------------------------------------------------------------------
	 */

	/**
	 * A request without authentication. Redirects are never followed (so a
	 * token is never sent to another host, and Google's 308 comes back as is).
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $url     URL.
	 * @param array<string, string> $headers Headers.
	 * @param string|null           $body    Body.
	 * @param int                   $timeout Timeout in seconds.
	 * @param int                   $limit   Maximum response size in bytes (0 = no limit).
	 * @return array{status: int, body: string, json: mixed, raw: array|null, error: string}
	 */
	protected function http( string $method, string $url, array $headers = array(), ?string $body = null, int $timeout = self::TIMEOUT, int $limit = 0 ): array {
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => $headers,
			'user-agent'  => 'SymeloBackups/' . SYMELO_BACKUPS_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		if ( $limit > 0 ) {
			$args['limit_response_size'] = $limit;
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 0,
				'body'   => '',
				'json'   => null,
				'raw'    => null,
				'error'  => Redactor::clean( $response->get_error_message(), 300 ),
			);
		}

		$text  = (string) wp_remote_retrieve_body( $response );
		$json  = null;
		$start = ltrim( substr( $text, 0, 32 ) );
		if ( '' !== $start && ( '{' === $start[0] || '[' === $start[0] ) && strlen( $text ) <= 4194304 ) {
			$json = json_decode( $text, true );
		}

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => $text,
			'json'   => $json,
			'raw'    => $response,
			'error'  => '',
		);
	}

	/**
	 * A request with the account's access token. On 401 the token is
	 * refreshed and the request sent once more.
	 *
	 * @param DestinationConfig     $config  Config.
	 * @param string                $method  HTTP method.
	 * @param string                $url     URL.
	 * @param array<string, string> $headers Headers.
	 * @param string|null           $body    Body.
	 * @param int                   $timeout Timeout in seconds.
	 * @param int                   $limit   Maximum response size in bytes (0 = no limit).
	 * @return array{status: int, body: string, json: mixed, raw: array|null, error: string}
	 * @throws ApiException When no access token can be obtained.
	 */
	protected function api( DestinationConfig $config, string $method, string $url, array $headers = array(), ?string $body = null, int $timeout = self::TIMEOUT, int $limit = 0 ): array {
		$response = $this->http( $method, $url, array( 'Authorization' => 'Bearer ' . $this->token( $config, false ) ) + $headers, $body, $timeout, $limit );

		if ( 401 === $response['status'] ) {
			// Revoked or expired early: refresh once and try again.
			$response = $this->http( $method, $url, array( 'Authorization' => 'Bearer ' . $this->token( $config, true ) ) + $headers, $body, $timeout, $limit );
		}

		return $response;
	}

	/**
	 * The account's access token.
	 *
	 * @param DestinationConfig $config Config.
	 * @param bool              $force  Refresh even if the current one is still valid.
	 * @throws ApiException When the account isn't connected or the token can't be refreshed.
	 */
	protected function token( DestinationConfig $config, bool $force ): string {
		$token = Plugin::instance()->oauth()->access_token( $config, $force );
		if ( is_wp_error( $token ) ) {
			$data = $token->get_error_data();
			throw new ApiException( esc_html( $token->get_error_message() ), 0, (bool) ( is_array( $data ) && ! empty( $data['retryable'] ) ) );
		}
		return $token;
	}

	/**
	 * A response header ('' when missing).
	 *
	 * @param array<string, mixed> $response Response from http().
	 * @param string               $name     Header name.
	 */
	protected static function header( array $response, string $name ): string {
		if ( empty( $response['raw'] ) ) {
			return '';
		}
		$value = wp_remote_retrieve_header( $response['raw'], $name );
		if ( is_array( $value ) ) {
			$value = end( $value );
		}
		return trim( (string) $value );
	}

	/**
	 * Seconds from the Retry-After header (0 when absent), at most an hour.
	 *
	 * @param array<string, mixed> $response Response from http().
	 */
	protected static function retry_after( array $response ): int {
		$value = self::header( $response, 'retry-after' );
		if ( '' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return min( HOUR_IN_SECONDS, (int) $value );
		}
		$time = strtotime( $value );
		return false === $time ? 0 : max( 0, min( HOUR_IN_SECONDS, $time - time() ) );
	}

	/**
	 * Query string (RFC 3986 encoding).
	 *
	 * @param array<string, mixed> $params Parameters.
	 */
	protected static function query( array $params ): string {
		return http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/*
	 * ------------------------------------------------------------------
	 * Errors
	 * ------------------------------------------------------------------
	 */

	/**
	 * Exception for a response, with the provider's Retry-After hint.
	 *
	 * @param array<string, mixed> $response  Response from http().
	 * @param string               $message   Message for admins.
	 * @param bool                 $retryable Whether trying again later can succeed.
	 */
	protected function exception( array $response, string $message, bool $retryable ): ApiException {
		return new ApiException( esc_html( Redactor::clean( $message ) ), (int) $response['status'], $retryable, $retryable ? self::retry_after( $response ) : 0 );
	}

	/**
	 * Exception for the HTTP statuses every provider uses the same way.
	 *
	 * @param array<string, mixed> $response Response from http().
	 * @param string               $detail   The provider's own error text.
	 */
	protected function generic_error( array $response, string $detail ): ApiException {
		$status   = (int) $response['status'];
		$provider = $this->provider();
		$detail   = Redactor::clean( $detail, 300 );

		if ( 0 === $status ) {
			/* translators: 1: service name, 2: error message */
			return new ApiException( esc_html( sprintf( __( 'Could not reach %1$s: %2$s', 'symelo-backups-and-migration' ), $provider, '' !== $response['error'] ? $response['error'] : __( 'no response.', 'symelo-backups-and-migration' ) ) ), 0, true );
		}
		if ( 401 === $status ) {
			/* translators: %s: service name, e.g. Google Drive */
			return $this->exception( $response, sprintf( __( '%1$s didn\'t accept the connection. Reconnect %1$s on the Destinations tab.', 'symelo-backups-and-migration' ), $provider ), false );
		}
		if ( 408 === $status || 429 === $status ) {
			/* translators: %s: service name */
			return $this->exception( $response, sprintf( __( '%s is limiting requests right now.', 'symelo-backups-and-migration' ), $provider ), true );
		}
		if ( $status >= 500 ) {
			/* translators: 1: service name, 2: HTTP status code */
			return $this->exception( $response, trim( sprintf( __( '%1$s is having a temporary problem (HTTP %2$d).', 'symelo-backups-and-migration' ), $provider, $status ) . ' ' . $detail ), true );
		}

		/* translators: 1: service name, 2: HTTP status code, 3: error message from the service */
		return $this->exception( $response, sprintf( __( '%1$s returned an error (HTTP %2$d): %3$s', 'symelo-backups-and-migration' ), $provider, $status, '' !== $detail ? $detail : __( 'no details.', 'symelo-backups-and-migration' ) ), false );
	}

	/**
	 * Exception for a remote file that doesn't exist.
	 *
	 * @param string[] $segments Full remote path.
	 */
	protected function not_found( array $segments ): ApiException {
		/* translators: 1: file path, 2: service name */
		return new ApiException( esc_html( sprintf( __( '%1$s wasn\'t found on %2$s.', 'symelo-backups-and-migration' ), implode( '/', $segments ), $this->provider() ) ), 404 );
	}

	/*
	 * ------------------------------------------------------------------
	 * Transfers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Run $step until the transfer is done or the next step wouldn't fit
	 * before the deadline. Runs at least one step, unless it is still
	 * backing off after a temporary failure.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline microtime(true) to stop by.
	 * @param callable             $step     function ( array $state ): array, one request.
	 * @return array<string, mixed>
	 * @throws ApiException On a failure that retrying won't fix.
	 */
	protected function transfer( array $state, float $deadline, callable $step ): array {
		// Still backing off after a temporary failure?
		$retry_at = (float) ( $state['retry_at'] ?? 0 );
		if ( $retry_at > microtime( true ) ) {
			if ( $retry_at >= $deadline ) {
				return $state;
			}
			usleep( (int) ( ( $retry_at - microtime( true ) ) * 1000000 ) );
		}
		unset( $state['retry_at'] );

		$first = true;
		while ( empty( $state['done'] ) ) {
			$started = microtime( true );
			if ( ! $first && $started + (float) ( $state['last'] ?? 0 ) >= $deadline ) {
				break;
			}
			$first  = false;
			$before = (int) ( $state['bytes'] ?? 0 );

			try {
				$state         = $step( $state );
				$state['last'] = round( microtime( true ) - $started, 2 );

				// Only real progress resets the counters, so a step that keeps
				// failing after a successful status check still gives up, and
				// a server that keeps answering without taking data can't keep
				// the job busy forever.
				if ( ! empty( $state['done'] ) || (int) ( $state['bytes'] ?? 0 ) > $before ) {
					unset( $state['retries'], $state['error'], $state['stalled'] );
				} else {
					$state['stalled'] = (int) ( $state['stalled'] ?? 0 ) + 1;
					if ( $state['stalled'] > self::MAX_STALLED ) {
						/* translators: %s: service name */
						throw new ApiException( esc_html( sprintf( __( 'The transfer with %s stopped making progress, so it was stopped. Try again later.', 'symelo-backups-and-migration' ), $this->provider() ) ) );
					}
				}
			} catch ( ApiException $e ) {
				if ( ! $e->retryable() ) {
					throw $e;
				}

				$retries = (int) ( $state['retries'] ?? 0 ) + 1;
				if ( $retries > self::MAX_FAILURES ) {
					/* translators: 1: error message, 2: number of attempts */
					throw new ApiException( esc_html( sprintf( __( '%1$s It still failed after %2$d attempts. Try again later.', 'symelo-backups-and-migration' ), Message::of( $e ), $retries ) ), (int) $e->status() );
				}

				$state['retries'] = $retries;
				$state['error']   = Message::of( $e );
				$state['check']   = true;

				$pause = max( $e->retry_after(), min( self::MAX_WAIT, 2 ** $retries ) );
				if ( microtime( true ) + $pause >= $deadline ) {
					$state['retry_at'] = round( microtime( true ) + $pause, 3 );
					break;
				}
				sleep( $pause );
			}
		}

		$state['done']  = ! empty( $state['done'] );
		$state['bytes'] = (int) ( $state['bytes'] ?? 0 );
		return $state;
	}

	/**
	 * Initial or resumed upload state for a file of $size bytes.
	 *
	 * @param array<string, mixed> $state State from the previous call.
	 * @param int                  $size Local file size.
	 * @return array<string, mixed>
	 */
	protected function begin_upload( array $state, int $size ): array {
		if ( ! isset( $state['size'] ) || (int) $state['size'] !== $size ) {
			// New upload, or the file changed since the last slice: start over.
			$state = array(
				'done'  => false,
				'bytes' => 0,
				'size'  => $size,
			);
		}

		$state['chunk'] = $this->valid_chunk( (int) ( $state['chunk'] ?? 0 ) );

		// A slice may have been cut off after sending data: ask the server
		// how much it has before sending more.
		if ( ! empty( $state['session'] ) ) {
			$state['check'] = true;
		}
		return $state;
	}

	/**
	 * Drop the upload session and start the file again from the beginning.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 * @throws ApiException After too many restarts.
	 */
	protected function restart( array $state ): array {
		$restarts = (int) ( $state['restarts'] ?? 0 ) + 1;
		if ( $restarts > self::MAX_RESTARTS ) {
			/* translators: %s: service name */
			throw new ApiException( esc_html( sprintf( __( 'The upload session at %s kept expiring, so the upload was stopped. Run the backup again.', 'symelo-backups-and-migration' ), $this->provider() ) ) );
		}

		unset( $state['session'], $state['check'] );
		$state['bytes']    = 0;
		$state['restarts'] = $restarts;
		return $state;
	}

	/**
	 * Adjust the chunk size to the connection: halve it after a slow chunk,
	 * double it after a fast one.
	 *
	 * @param array<string, mixed> $state   State.
	 * @param int                  $sent    Bytes in the chunk.
	 * @param float                $seconds Seconds it took.
	 * @return array<string, mixed>
	 */
	protected function adapt_chunk( array $state, int $sent, float $seconds ): array {
		$chunk = $this->valid_chunk( (int) ( $state['chunk'] ?? 0 ) );

		if ( $sent >= $chunk && $seconds > self::SLOW_STEP ) {
			$chunk = $this->valid_chunk( max( $this->chunk_unit, intdiv( $chunk, 2 ) ) );
		} elseif ( $sent >= $chunk && $seconds < self::FAST_STEP ) {
			$chunk = $this->valid_chunk( min( $this->chunk_size, $chunk * 2 ) );
		}

		$state['chunk'] = $chunk;
		return $state;
	}

	/**
	 * A chunk size between one unit and $chunk_size, in whole units.
	 *
	 * @param int $chunk Requested size.
	 */
	protected function valid_chunk( int $chunk ): int {
		if ( $chunk < $this->chunk_unit || $chunk > $this->chunk_size ) {
			return $this->chunk_size;
		}
		return intdiv( $chunk, $this->chunk_unit ) * $this->chunk_unit;
	}

	/**
	 * Body of a Range response, checked against the request.
	 *
	 * @param array<string, mixed> $response Response from http().
	 * @param int                  $start    First byte requested.
	 * @param int                  $end      Last byte requested.
	 * @param int                  $size     Size of the whole file.
	 * @throws ApiException When the response isn't the requested part.
	 */
	protected function range_body( array $response, int $start, int $end, int $size ): string {
		$status = (int) $response['status'];
		$body   = (string) $response['body'];

		if ( 206 === $status ) {
			if ( preg_match( '#bytes\s+(\d+)-(\d+)/(\d+|\*)#i', self::header( $response, 'content-range' ), $match ) ) {
				if ( '*' !== $match[3] && (int) $match[3] !== $size ) {
					/* translators: %s: service name */
					throw new ApiException( esc_html( sprintf( __( 'The file on %s changed during the download. Start again.', 'symelo-backups-and-migration' ), $this->provider() ) ), 206 );
				}
				if ( (int) $match[1] !== $start ) {
					/* translators: %s: service name */
					throw new ApiException( esc_html( sprintf( __( '%s sent a different part of the file than requested.', 'symelo-backups-and-migration' ), $this->provider() ) ), 206, true );
				}
			}
			if ( '' === $body ) {
				/* translators: %s: service name */
				throw new ApiException( esc_html( sprintf( __( '%s sent an empty part of the file.', 'symelo-backups-and-migration' ), $this->provider() ) ), 206, true );
			}
			return strlen( $body ) > $end - $start + 1 ? substr( $body, 0, $end - $start + 1 ) : $body;
		}

		if ( 200 === $status ) {
			// Some servers answer with the whole file; fine when that's what we need.
			if ( 0 === $start && strlen( $body ) === $size ) {
				return $body;
			}
			/* translators: %s: service name */
			throw new ApiException( esc_html( sprintf( __( '%s didn\'t send the requested part of the file.', 'symelo-backups-and-migration' ), $this->provider() ) ), 200, true );
		}

		$exception = $this->error( $response );
		throw $exception;
	}

	/*
	 * ------------------------------------------------------------------
	 * Local files
	 * ------------------------------------------------------------------
	 */

	/**
	 * Size of a local file.
	 *
	 * @param string $file Absolute path.
	 * @throws ApiException When it's missing or unreadable.
	 */
	protected static function local_size( string $file ): int {
		clearstatcache( true, $file );
		$size = is_file( $file ) && is_readable( $file ) ? filesize( $file ) : false;
		if ( false === $size ) {
			/* translators: %s: file name */
			throw new ApiException( esc_html( sprintf( __( 'The local file %s is missing or can\'t be read.', 'symelo-backups-and-migration' ), basename( $file ) ) ) );
		}
		return (int) $size;
	}

	/**
	 * Read part of a local file.
	 *
	 * @param string $file   Absolute path.
	 * @param int    $offset Start.
	 * @param int    $length Bytes to read.
	 * @throws ApiException When it can't be read completely.
	 */
	protected static function read_chunk( string $file, int $offset, int $length ): string {
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Chunked read of a local backup file.
		$data   = '';
		$read   = 0;
		if ( $handle ) {
			if ( 0 === fseek( $handle, $offset ) ) {
				while ( $read < $length && ! feof( $handle ) ) {
					$part = fread( $handle, $length - $read ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					if ( false === $part || '' === $part ) {
						break;
					}
					$data .= $part;
					$read += strlen( $part );
				}
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		if ( $read !== $length ) {
			/* translators: %s: file name */
			throw new ApiException( esc_html( sprintf( __( 'Could not read the local file %s.', 'symelo-backups-and-migration' ), basename( $file ) ) ) );
		}
		return $data;
	}

	/**
	 * Write $data at $offset and cut the file there (anything after a partly
	 * received chunk is discarded).
	 *
	 * @param string $file   Absolute path.
	 * @param int    $offset Start.
	 * @param string $data   Bytes.
	 * @throws ApiException When the file can't be written.
	 */
	protected static function write_chunk( string $file, int $offset, string $data ): void {
		$handle = fopen( $file, 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Appending a download to a local file.
		$ok     = false;
		if ( $handle ) {
			$ok = ftruncate( $handle, $offset ) && 0 === fseek( $handle, $offset );
			if ( $ok && '' !== $data ) {
				$ok = fwrite( $handle, $data ) === strlen( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}
			$ok = fclose( $handle ) && $ok; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		if ( ! $ok ) {
			/* translators: %s: file name */
			throw new ApiException( esc_html( sprintf( __( 'Could not write %s. Check the free disk space and the folder permissions.', 'symelo-backups-and-migration' ), basename( $file ) ) ) );
		}
	}

	/**
	 * Initial or resumed download state; the local file is created, or cut
	 * back to the bytes the state says were received.
	 *
	 * @param string               $local_file Absolute path.
	 * @param array<string, mixed> $state      State from the previous call.
	 * @return array<string, mixed>
	 */
	protected function begin_download( string $local_file, array $state ): array {
		$dir = dirname( $local_file );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		clearstatcache( true, $local_file );
		$bytes  = (int) ( $state['bytes'] ?? 0 );
		$actual = file_exists( $local_file ) ? (int) filesize( $local_file ) : -1;

		if ( ! isset( $state['bytes'] ) || $actual < 0 ) {
			$bytes = 0;
			self::write_chunk( $local_file, 0, '' );
		} elseif ( $actual !== $bytes ) {
			$bytes = min( $bytes, $actual );
			self::write_chunk( $local_file, $bytes, '' );
		}

		$state['done']  = false;
		$state['bytes'] = $bytes;
		$state['chunk'] = $this->valid_chunk( (int) ( $state['chunk'] ?? 0 ) );
		return $state;
	}

	/*
	 * ------------------------------------------------------------------
	 * Remote paths
	 * ------------------------------------------------------------------
	 */

	/**
	 * Segments of the configured folder (never empty).
	 *
	 * @param DestinationConfig $config Config.
	 * @return string[]
	 */
	protected function base_segments( DestinationConfig $config ): array {
		$segments = array();
		foreach ( explode( '/', $config->folder() ) as $segment ) {
			$segment = trim( $segment );
			if ( '' !== $segment && '.' !== $segment && '..' !== $segment && ! preg_match( '/[\x00-\x1f\x7f]/', $segment ) ) {
				$segments[] = $segment;
			}
		}
		return $segments ? $segments : array( 'SymeloBackups' );
	}

	/**
	 * Full path of a remote file: folder segments plus the relative name.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative name, e.g. "site/backup-id/file.tar.gz".
	 * @return string[]
	 * @throws ApiException For empty names, "..", backslashes or control characters.
	 */
	protected function remote_segments( DestinationConfig $config, string $remote_name ): array {
		$relative = self::relative_segments( $remote_name );
		if ( ! $relative ) {
			/* translators: %s: file name */
			throw new ApiException( esc_html( sprintf( __( '"%s" isn\'t a valid file name for a backup destination.', 'symelo-backups-and-migration' ), Redactor::clean( $remote_name, 200 ) ) ) );
		}
		return array_merge( $this->base_segments( $config ), $relative );
	}

	/**
	 * Segments of a relative path ([] for '', null when unsafe).
	 *
	 * @param string $path Relative path.
	 * @return string[]|null
	 */
	protected static function relative_segments( string $path ): ?array {
		$path = trim( $path, '/' );
		if ( '' === $path ) {
			return array();
		}
		if ( false !== strpos( $path, '\\' ) || preg_match( '/[\x00-\x1f\x7f]/', $path ) ) {
			return null;
		}

		$segments = explode( '/', $path );
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		return $segments;
	}

	/**
	 * Split a list_files() prefix into its folder part and the text that
	 * names must start with.
	 *
	 * @param string $prefix Relative prefix, e.g. "site/" or "site/2026".
	 * @return array{0: string[], 1: string, 2: string} Folder segments, folder as "a/b/" (or ''), normalised prefix.
	 * @throws ApiException For unsafe prefixes.
	 */
	protected static function split_prefix( string $prefix ): array {
		$prefix = ltrim( $prefix, '/' );
		$cut    = strrpos( $prefix, '/' );
		$dir    = false === $cut ? '' : substr( $prefix, 0, $cut );

		$segments = self::relative_segments( $dir );
		if ( null === $segments || false !== strpos( $prefix, '\\' ) ) {
			throw new ApiException( esc_html__( 'Invalid folder name.', 'symelo-backups-and-migration' ) );
		}

		return array( $segments, $segments ? implode( '/', $segments ) . '/' : '', $prefix );
	}

	/*
	 * ------------------------------------------------------------------
	 * Fields
	 * ------------------------------------------------------------------
	 */

	/**
	 * A field definition with every key set.
	 *
	 * @param string               $key   Key.
	 * @param string               $label Label.
	 * @param string               $type  text, secret, select, checkbox, number or textarea.
	 * @param array<string, mixed> $extra Other keys (required, default, help, placeholder…).
	 * @return array<string, mixed>
	 */
	protected static function field( string $key, string $label, string $type, array $extra = array() ): array {
		return array_merge(
			array(
				'key'         => $key,
				'label'       => $label,
				'type'        => $type,
				'required'    => false,
				'default'     => '',
				'options'     => array(),
				'help'        => '',
				'placeholder' => '',
				'show_if'     => array(),
			),
			$extra
		);
	}

	/**
	 * The redirect URI to add to the provider's app.
	 */
	protected function redirect_uri(): string {
		return Plugin::instance()->oauth()->redirect_uri();
	}

	/**
	 * A warning when the redirect URI has a query string (plain permalinks),
	 * which Microsoft rejects for personal accounts.
	 */
	protected function redirect_warning(): string {
		if ( false === strpos( $this->redirect_uri(), '?' ) ) {
			return '';
		}
		return ' ' . __( 'This site uses plain permalinks, so the redirect URI contains "?", which sign-in services may reject. Choose another structure under Settings → Permalinks first.', 'symelo-backups-and-migration' );
	}
}
