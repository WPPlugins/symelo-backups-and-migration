<?php
/**
 * Thin HTTP client for destination APIs.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\Redactor;
use Symelo\Backups\Destinations\Support\TransientException;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps wp_remote_request() for storage APIs:
 *
 * - Binary-safe: no automatic decompression, no redirects (so credentials
 *   never follow a redirect to another host), TLS verification always on.
 * - Bodies always get an explicit Content-Type (otherwise cURL adds a form
 *   type that would end up in signatures and object metadata).
 * - Responses: status, lowercase headers and body; with 'stream_to' the body
 *   goes straight to a file, so downloads use little memory.
 * - Errors are classified: transport errors (timeouts, resets), 408, 425,
 *   429 and 5xx are retryable; everything else is permanent.
 * - Nothing is logged. Error texts pass through Support\Redactor.
 *
 * Usage (also for the OAuth destinations):
 *
 *     $response = HttpClient::request( 'PUT', $url, array( 'Authorization' => 'Bearer …' ), $data );
 *     if ( ! HttpClient::is_success( $response ) ) {
 *         HttpClient::fail( $response, __( 'Uploading to Example failed.', 'symelo-backups-and-migration' ) );
 *     }
 */
final class HttpClient {

	/**
	 * Default timeout per request, in seconds.
	 */
	const TIMEOUT = 60;

	/**
	 * Largest error body kept in memory (bytes).
	 */
	const ERROR_BODY_BYTES = 65536;

	/**
	 * Send a request.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $url     URL (https).
	 * @param array<string, string> $headers Request headers.
	 * @param string                $body    Request body ('' for none).
	 * @param array<string, mixed>  $options timeout (int seconds), stream_to (absolute file path for the
	 *                                       response body of a successful request), redirection (int, default 0),
	 *                                       max_bytes (int, limit the response body).
	 * @return array{status: int, headers: array<string, string>, body: string, file: string}|\WP_Error
	 *         WP_Error data: array{status: 0, retryable: bool}.
	 */
	public static function request( string $method, string $url, array $headers = array(), string $body = '', array $options = array() ) {
		$method = strtoupper( $method );

		if ( '' !== $body && ! self::has_header( $headers, 'Content-Type' ) ) {
			$headers['Content-Type'] = 'application/octet-stream';
		}
		if ( '' === $body && in_array( $method, array( 'PUT', 'POST', 'PATCH' ), true ) && ! self::has_header( $headers, 'Content-Length' ) ) {
			$headers['Content-Length'] = '0';
		}

		/**
		 * Timeout for requests to backup destinations, in seconds.
		 *
		 * @param int    $timeout Seconds.
		 * @param string $method  HTTP method.
		 * @param string $host    Host name.
		 */
		$timeout = (int) apply_filters( 'symelo_backups_http_timeout', (int) ( $options['timeout'] ?? self::TIMEOUT ), $method, (string) wp_parse_url( $url, PHP_URL_HOST ) );

		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'body'        => $body,
			'timeout'     => max( 5, $timeout ),
			'redirection' => (int) ( $options['redirection'] ?? 0 ),
			'sslverify'   => true,
			'decompress'  => false,
			'user-agent'  => 'SymeloBackups/' . ( defined( 'SYMELO_BACKUPS_VERSION' ) ? SYMELO_BACKUPS_VERSION : '1' ) . '; ' . home_url( '/' ),
		);

		$stream_to = (string) ( $options['stream_to'] ?? '' );
		if ( '' !== $stream_to ) {
			$args['stream']   = true;
			$args['filename'] = $stream_to;
		}
		if ( ! empty( $options['max_bytes'] ) ) {
			$args['limit_response_size'] = (int) $options['max_bytes'];
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			if ( '' !== $stream_to && file_exists( $stream_to ) ) {
				wp_delete_file( $stream_to );
			}
			$message = Redactor::clean( $response->get_error_message() );
			return new \WP_Error(
				'symelo_backups_http',
				/* translators: %s: error from the HTTP library */
				sprintf( __( 'The server could not be reached: %s', 'symelo-backups-and-migration' ), $message ),
				array(
					'status'    => 0,
					'retryable' => self::is_retryable_transport( $message ),
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$result = array(
			'status'  => $status,
			'headers' => self::normalize_headers( wp_remote_retrieve_headers( $response ) ),
			'body'    => '' === $stream_to ? (string) wp_remote_retrieve_body( $response ) : '',
			'file'    => '',
		);

		if ( '' !== $stream_to ) {
			if ( $status >= 200 && $status < 300 ) {
				$result['file'] = $stream_to;
			} else {
				// Error responses are small documents; keep them for the message and drop the file.
				$result['body'] = self::read_head( $stream_to, self::ERROR_BODY_BYTES );
				wp_delete_file( $stream_to );
			}
		}

		return $result;
	}

	/**
	 * Whether a response is a 2xx.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response from request().
	 */
	public static function is_success( $response ): bool {
		return is_array( $response ) && $response['status'] >= 200 && $response['status'] < 300;
	}

	/**
	 * Whether trying again later may succeed.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response from request().
	 */
	public static function is_retryable( $response ): bool {
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			return is_array( $data ) && ! empty( $data['retryable'] );
		}
		$status = (int) ( $response['status'] ?? 0 );
		return in_array( $status, array( 408, 425, 429 ), true ) || $status >= 500;
	}

	/**
	 * A response header ('' when missing).
	 *
	 * @param array<string, mixed> $response Response from request().
	 * @param string               $name     Header name (any case).
	 */
	public static function header( array $response, string $name ): string {
		return (string) ( $response['headers'][ strtolower( $name ) ] ?? '' );
	}

	/**
	 * Decoded JSON body, or null.
	 *
	 * @param array<string, mixed> $response Response from request().
	 * @return array<mixed>|null
	 */
	public static function json( array $response ): ?array {
		$data = json_decode( (string) $response['body'], true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Seconds the server asked us to wait (Retry-After), or 0.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response from request().
	 */
	public static function retry_after( $response ): int {
		if ( ! is_array( $response ) ) {
			return 0;
		}
		$value = trim( self::header( $response, 'retry-after' ) );
		if ( '' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return min( 300, (int) $value );
		}
		$time = strtotime( $value );
		return $time ? max( 0, min( 300, $time - time() ) ) : 0;
	}

	/**
	 * Short plain-text excerpt of a response body for error messages.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response from request().
	 * @param int                            $length   Maximum characters.
	 */
	public static function excerpt( $response, int $length = 300 ): string {
		if ( is_wp_error( $response ) ) {
			return $response->get_error_message();
		}
		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $response['body'] ) ) );
		if ( strlen( $text ) > $length ) {
			$text = substr( $text, 0, $length ) . '…';
		}
		return Redactor::clean( $text );
	}

	/**
	 * WP_Error for a failed response.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response from request().
	 * @param string                         $message  What failed, in plain words (detail is appended).
	 * @param string                         $detail   Provider error text ('' = taken from the body).
	 */
	public static function error( $response, string $message, string $detail = '' ): \WP_Error {
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'symelo_backups_http', trim( $message . ' ' . $response->get_error_message() ), $response->get_error_data() );
		}

		$detail = '' !== $detail ? Redactor::clean( $detail ) : self::excerpt( $response );
		$text   = trim(
			$message . ' ' . sprintf(
				/* translators: 1: HTTP status code, 2: error text from the server */
				__( '(HTTP %1$d: %2$s)', 'symelo-backups-and-migration' ),
				(int) $response['status'],
				'' !== $detail ? $detail : __( 'no details', 'symelo-backups-and-migration' )
			)
		);

		return new \WP_Error(
			'symelo_backups_http',
			$text,
			array(
				'status'    => (int) $response['status'],
				'retryable' => self::is_retryable( $response ),
			)
		);
	}

	/**
	 * Throw for a failed response: TransientException when retrying may help
	 * (its code is the Retry-After delay in seconds, or 0), \RuntimeException
	 * otherwise.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response from request().
	 * @param string                         $message  What failed, in plain words.
	 * @param string                         $detail   Provider error text ('' = taken from the body).
	 * @throws TransientException|\RuntimeException Always.
	 */
	public static function fail( $response, string $message, string $detail = '' ): void {
		$error = self::error( $response, $message, $detail );
		if ( self::is_retryable( $response ) ) {
			throw new TransientException( esc_html( $error->get_error_message() ), (int) self::retry_after( $response ) );
		}
		throw new \RuntimeException( esc_html( $error->get_error_message() ) );
	}

	/**
	 * Transport errors worth retrying: timeouts, resets, refused or dropped
	 * connections, DNS hiccups. Certificate problems and malformed URLs are not.
	 *
	 * @param string $message Error message from the HTTP library.
	 */
	private static function is_retryable_transport( string $message ): bool {
		if ( preg_match( '/cURL error (\d+)/', $message, $match ) ) {
			// 6 resolve host, 7 connect, 18 partial file, 28 timeout, 35 TLS handshake, 52 empty reply, 55/56 send/recv, 92 HTTP/2 stream.
			return in_array( (int) $match[1], array( 5, 6, 7, 18, 28, 35, 52, 55, 56, 92 ), true );
		}
		return (bool) preg_match( '/timed? ?out|reset|refused|temporar|could not resolve|connection/i', $message );
	}

	/**
	 * Whether a header is present (case-insensitive).
	 *
	 * @param array<string, string> $headers Headers.
	 * @param string                $name    Name.
	 */
	private static function has_header( array $headers, string $name ): bool {
		foreach ( array_keys( $headers ) as $key ) {
			if ( 0 === strcasecmp( (string) $key, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lowercase header names, string values.
	 *
	 * @param mixed $headers Headers from wp_remote_retrieve_headers().
	 * @return array<string, string>
	 */
	private static function normalize_headers( $headers ): array {
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$headers = $headers->getAll();
		}
		$out = array();
		foreach ( (array) $headers as $name => $value ) {
			$out[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}
		return $out;
	}

	/**
	 * First bytes of a file.
	 *
	 * @param string $path  File.
	 * @param int    $bytes Maximum bytes.
	 */
	private static function read_head( string $path, int $bytes ): string {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Our own temporary download file.
		if ( ! $handle ) {
			return '';
		}
		$data = fread( $handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return false === $data ? '' : $data;
	}
}
