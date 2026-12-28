<?php
/**
 * Keeps tokens and upload URLs out of error messages.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\OAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers the secrets used in this request (tokens, client secrets,
 * pre-authenticated upload URLs) and masks them in any text that may end up
 * in a job log, a job state file or on screen.
 */
final class Redactor {

	const MASK = '[hidden]';

	/**
	 * Secrets seen in this request.
	 *
	 * @var array<string, bool>
	 */
	private static array $secrets = array();

	/**
	 * Remember a secret so clean() masks it.
	 *
	 * @param string $secret Secret value.
	 */
	public static function remember( string $secret ): void {
		if ( strlen( $secret ) >= 8 ) {
			self::$secrets[ $secret ] = true;
		}
	}

	/**
	 * Text with known secrets and bearer tokens masked, on one line, shortened.
	 *
	 * @param string $text Text.
	 * @param int    $max  Maximum length in characters.
	 */
	public static function clean( string $text, int $max = 500 ): string {
		if ( self::$secrets ) {
			// Longest first, so a secret that contains another is masked whole.
			$secrets = array_keys( self::$secrets );
			usort(
				$secrets,
				static function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
			$text = str_replace( $secrets, self::MASK, $text );
		}

		$text = (string) preg_replace( '/\b(Bearer)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 ' . self::MASK, $text );
		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );

		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > $max ) {
			$text = rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
		} elseif ( strlen( $text ) > $max ) {
			$text = rtrim( substr( $text, 0, $max - 1 ) ) . '…';
		}
		return $text;
	}
}
