<?php
/**
 * Removes secrets from error messages before they are shown or logged.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Masks known secret values (passwords, keys, tokens remembered for this
 * request), signed query parameters (SAS tokens, presigned URLs) and
 * Authorization headers in any text.
 */
final class Redactor {

	const MASK = '[hidden]';

	/**
	 * Secret values seen in this request.
	 *
	 * @var array<string, bool>
	 */
	private static array $secrets = array();

	/**
	 * Remember a secret so it is masked wherever it shows up.
	 *
	 * @param string|null $secret Secret value.
	 */
	public static function remember( ?string $secret ): void {
		if ( null === $secret || strlen( $secret ) < 4 ) {
			return;
		}
		self::$secrets[ $secret ]                  = true;
		self::$secrets[ rawurlencode( $secret ) ]  = true;
		self::$secrets[ urlencode( $secret ) ]     = true; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- Matching form encoding of the secret.
		self::$secrets[ base64_encode( $secret ) ] = true; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Matching Basic auth encoding.
	}

	/**
	 * Mask secrets in a text.
	 *
	 * @param string $text Text that may contain secrets.
	 */
	public static function clean( string $text ): string {
		// Longest first, so a secret that contains another is masked whole.
		$secrets = array_keys( self::$secrets );
		usort(
			$secrets,
			static function ( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);
		foreach ( $secrets as $secret ) {
			$text = str_replace( (string) $secret, self::MASK, $text );
		}

		$patterns = array(
			// Authorization headers: "Authorization: Bearer xyz", "SharedKey account:signature", AWS4 signatures.
			'/(Authorization:\s*(?:Bearer|Basic|SharedKey|AWS4-HMAC-SHA256)\s+)[^\r\n]+/i' => '$1' . self::MASK,
			'/(Signature=)[0-9a-f]{16,}/i' => '$1' . self::MASK,
			// Signed URLs and tokens in query strings (SAS "sig", presigned "X-Amz-Signature", OAuth codes and tokens).
			'/([?&](?:sig|signature|x-amz-signature|x-amz-credential|x-amz-security-token|token|access_token|refresh_token|code|key|client_secret|password)=)[^&\s"\'<>]+/i' => '$1' . self::MASK,
			// JSON fields with secret names.
			'/("(?:password|secret|client_secret|access_token|refresh_token|token|api_key|apikey|key)"\s*:\s*")[^"]*"/i' => '$1' . self::MASK . '"',
		);

		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $text );
	}

	/**
	 * Forget remembered secrets (for long-running processes such as WP-CLI).
	 */
	public static function reset(): void {
		self::$secrets = array();
	}
}
