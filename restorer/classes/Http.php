<?php
/**
 * Requests and responses of the restorer.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

/**
 * Security headers, JSON in and out, and a few facts about the request.
 *
 * Every response is private (no-store), not indexable, can't be framed and
 * runs only the inline script and style that carry this request's nonce.
 */
final class Http {

	/**
	 * Largest JSON request body accepted.
	 */
	const MAX_INPUT = 1048576;

	/**
	 * CSP nonce of this request.
	 *
	 * @var string
	 */
	private static string $nonce = '';

	/**
	 * Whether a response has been sent.
	 *
	 * @var bool
	 */
	private static bool $sent = false;

	/**
	 * Keep PHP notices out of the responses. The restorer opens no output
	 * buffer and leaves PHP's error settings alone (WordPress sets them from
	 * WP_DEBUG and WP_DEBUG_DISPLAY): when the server shows errors, warnings,
	 * notices and deprecations of the restorer's own requests are swallowed
	 * instead, so they can't break the JSON answers or reveal paths.
	 * Elsewhere PHP logs them as usual.
	 */
	public static function prepare(): void {
		if ( function_exists( 'ignore_user_abort' ) ) {
			// Finish (and save) the current slice even when the browser goes away.
			@ignore_user_abort( true );
		}
		$shown = in_array( strtolower( trim( (string) ini_get( 'display_errors' ) ) ), array( '1', 'on', 'yes', 'true', 'stdout' ), true );
		if ( $shown ) {
			set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Keeps PHP notices out of the restorer's JSON answers when the server shows errors; it changes no setting.
				static function (): bool {
					return true;
				}
			);
		}
	}

	/**
	 * The CSP nonce for inline script and style.
	 */
	public static function nonce(): string {
		if ( '' === self::$nonce ) {
			self::$nonce = rtrim( strtr( base64_encode( random_bytes( 18 ) ), '+/', '-_' ), '=' );
		}
		return self::$nonce;
	}

	/**
	 * Whether a response was already sent.
	 */
	public static function sent(): bool {
		return self::$sent;
	}

	/**
	 * Send the security headers.
	 *
	 * @param string $type Content type.
	 */
	public static function headers( string $type ): void {
		if ( headers_sent() ) {
			return;
		}
		$nonce = self::nonce();
		header( 'Content-Type: ' . $type );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		// no-transform: proxies and optimizers (Cloudflare Rocket Loader,
		// PageSpeed) must not rewrite the page; their rewritten scripts would
		// be blocked by the policy below and the page would never start.
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, no-transform' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: no-referrer' );
		// Tells the page that an answer comes from the restorer, not from a firewall in front of it.
		header( 'X-Symelo-Restorer: 1' );
		header( 'Cross-Origin-Opener-Policy: same-origin' );
		header( 'Cross-Origin-Resource-Policy: same-origin' );
		header( "Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'nonce-" . $nonce . "'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
	}

	/**
	 * Send JSON and stop.
	 *
	 * @param array<string, mixed> $data        Data.
	 * @param int                  $status      HTTP status.
	 * @param int                  $retry_after Seconds for the Retry-After header of a 429 (0 = 900).
	 */
	public static function json( array $data, int $status = 200, int $retry_after = 0 ): void {
		self::finish( $status, 'application/json; charset=utf-8', self::encode( $data ), $retry_after );
	}

	/**
	 * Send an HTML page and stop.
	 *
	 * @param string $html        Page.
	 * @param int    $status      HTTP status.
	 * @param int    $retry_after Seconds for the Retry-After header of a 429 (0 = 900).
	 */
	public static function html( string $html, int $status = 200, int $retry_after = 0 ): void {
		self::finish( $status, 'text/html; charset=utf-8', $html, $retry_after );
	}

	/**
	 * Refuse the request with a bare status and nothing else.
	 *
	 * @param int $status 403, 404, 405 or 429.
	 */
	public static function deny( int $status = 403 ): void {
		$texts = array(
			403 => 'Forbidden',
			404 => 'Not Found',
			405 => 'Method Not Allowed',
			429 => 'Too Many Requests',
			503 => 'Service Unavailable',
		);
		self::finish( $status, 'text/plain; charset=utf-8', $texts[ $status ] ?? 'Forbidden' );
	}

	/**
	 * JSON that survives invalid UTF-8 (file names from old servers).
	 *
	 * @param mixed $data Data.
	 */
	public static function encode( $data ): string {
		$json = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE );
		return false === $json ? '{}' : $json;
	}

	/**
	 * The JSON request body, sanitized: see clean(). Each field is then
	 * validated where it is used (Planner).
	 *
	 * @param string|null $raw The body, when the caller has read it (inside WordPress:
	 *                         WP_REST_Server::get_raw_data()); null reads it here (the
	 *                         recovery file, which runs without WordPress).
	 * @return array<string, mixed>
	 */
	public static function input( ?string $raw = null ): array {
		if ( null === $raw ) {
			$raw = @file_get_contents( 'php://input', false, null, 0, self::MAX_INPUT );
		} elseif ( strlen( $raw ) > self::MAX_INPUT ) {
			return array();
		}
		if ( ! is_string( $raw ) || '' === $raw ) {
			return array();
		}
		$data = json_decode( $raw, true, 8 );
		return is_array( $data ) ? self::clean( $data, 0 ) : array();
	}

	/**
	 * Sanitize decoded input: keys are short names, strings are valid UTF-8
	 * without control characters and length-capped, numbers and booleans stay,
	 * anything else is dropped.
	 *
	 * @param array<mixed> $data  Decoded JSON.
	 * @param int          $depth Nesting level.
	 * @return array<string|int, mixed>
	 */
	public static function clean( array $data, int $depth ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			if ( count( $out ) >= 500 || ( is_string( $key ) && 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $key ) ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				if ( $depth < 3 ) {
					$out[ $key ] = self::clean( $value, $depth + 1 );
				}
			} elseif ( is_string( $value ) ) {
				$value       = 1 === preg_match( '//u', $value ) ? $value : '';
				$out[ $key ] = (string) preg_replace( '/[\x00-\x1f\x7f]/', '', substr( $value, 0, 4096 ) );
			} elseif ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Request method (HEAD is answered like GET).
	 */
	public static function method(): string {
		$method = strtoupper( self::server( 'REQUEST_METHOD', '/^[A-Za-z]{1,16}$/' ) );
		return '' === $method || 'HEAD' === $method ? 'GET' : $method;
	}

	/**
	 * The token or key sent with a JSON request (never in the URL).
	 */
	public static function request_key(): string {
		return trim( self::server( 'HTTP_X_SYMELO_KEY', '/^[\x20-\x7e]{1,512}$/' ) );
	}

	/**
	 * The token or key in the address of the page (restore links and the recovery file's address).
	 */
	public static function query_key(): string {
		foreach ( array( 'token', 'key' ) as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Shared with the recovery file, which runs without WordPress; inside WordPress this runs while the plugin is loaded, before wp_magic_quotes(), so nothing has added slashes. No nonces: the token is the authentication and must match the pattern below.
			$value = isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? trim( $_GET[ $name ] ) : '';
			if ( '' !== $value ) {
				return 1 === preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $value ) ? $value : '';
			}
		}
		return '';
	}

	/**
	 * Whether a JSON request comes from the restorer's own page.
	 *
	 * Requests carry the key in a custom header with a JSON content type, so a
	 * cross-site page can't send them without a CORS preflight, which is never
	 * granted. Browsers that send Sec-Fetch-Site are checked too.
	 */
	public static function is_own_request(): bool {
		$site = self::server( 'HTTP_SEC_FETCH_SITE', '/^[\x20-\x7e]{1,64}$/' );
		if ( '' !== $site && 'same-origin' !== $site && 'none' !== $site ) {
			return false;
		}
		$type = self::server( 'CONTENT_TYPE', '/^[\x20-\x7e]{1,255}$/' );
		if ( '' === $type ) {
			$type = self::server( 'HTTP_CONTENT_TYPE', '/^[\x20-\x7e]{1,255}$/' );
		}
		return 0 === stripos( $type, 'application/json' );
	}

	/**
	 * Client address for the lockout counter. Only REMOTE_ADDR: forwarded
	 * headers are easy to fake. Behind a proxy all visitors may share one
	 * address; that's acceptable because the lockout only reduces noise
	 * (see Gate).
	 */
	public static function client_ip(): string {
		$ip = self::server( 'REMOTE_ADDR', '/^[0-9A-Fa-f:.]{2,45}$/' );
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
	}

	/**
	 * Whether the request came over HTTPS (directly or through a proxy that says so).
	 */
	public static function is_https(): bool {
		$https = strtolower( self::server( 'HTTPS', '/^[A-Za-z0-9]{1,16}$/' ) );
		if ( '' !== $https && 'off' !== $https ) {
			return true;
		}
		if ( 443 === (int) self::server( 'SERVER_PORT', '/^\d{1,5}$/' ) ) {
			return true;
		}
		$proto = strtolower( self::server( 'HTTP_X_FORWARDED_PROTO', '/^[A-Za-z, ]{1,64}$/' ) );
		return 'https' === trim( explode( ',', $proto )[0] );
	}

	/**
	 * Clean the buffers, send headers and body, stop.
	 *
	 * @param int    $status      HTTP status.
	 * @param string $type        Content type.
	 * @param string $body        Body.
	 * @param int    $retry_after Seconds for the Retry-After header of a 429 (0 = 900).
	 */
	private static function finish( int $status, string $type, string $body, int $retry_after = 0 ): void {
		// Drop what was printed so far into buffers PHP or the host opened
		// (output_buffering in php.ini), so the answer is only the body. A
		// buffer that can't be removed stays: looping until the level is 0
		// would never end.
		$levels = ob_get_level();
		while ( $levels-- > 0 && ob_get_level() > 0 ) {
			if ( ! @ob_end_clean() ) {
				break;
			}
		}
		self::$sent = true;
		if ( ! headers_sent() ) {
			http_response_code( $status );
			self::headers( $type );
			if ( 429 === $status ) {
				header( 'Retry-After: ' . ( $retry_after > 0 ? $retry_after : 900 ) );
			}
		}
		if ( 'HEAD' !== strtoupper( self::server( 'REQUEST_METHOD', '/^[A-Za-z]{1,16}$/' ) ) ) {
			echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON from json_encode(), or a page from View, which escapes every value with htmlspecialchars().
		}
		exit;
	}

	/**
	 * A server or request-header value that matches $pattern completely, or ''.
	 *
	 * The restorer runs without WordPress: nothing adds slashes to $_SERVER,
	 * so there is nothing to unslash, and WordPress's sanitizing functions
	 * don't exist. Every value is checked against a strict pattern instead.
	 *
	 * @param string $name    Key in $_SERVER.
	 * @param string $pattern Regular expression for the whole value.
	 */
	private static function server( string $name, string $pattern ): string {
		$value = isset( $_SERVER[ $name ] ) && is_string( $_SERVER[ $name ] ) ? $_SERVER[ $name ] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Shared with the recovery file, which runs without WordPress; inside WordPress this runs before wp_magic_quotes(), so nothing has added slashes; checked against $pattern on the next line.
		return 1 === preg_match( $pattern, $value ) ? $value : '';
	}
}
