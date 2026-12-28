<?php
/**
 * Reading posted form values.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sanitized access to $_POST for the form handlers and Ajax endpoints.
 *
 * Every caller checks the capability and the nonce first
 * (Admin::authorize() + check_admin_referer(), or check_ajax_referer()).
 */
final class Request {

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Callers verify the nonce first (see the class comment).

	/**
	 * Whether a field was posted.
	 *
	 * @param string $key Field name.
	 */
	public static function has( string $key ): bool {
		return isset( $_POST[ $key ] );
	}

	/**
	 * A single-line text value.
	 *
	 * @param string $key Field name.
	 * @param int    $max Maximum length.
	 */
	public static function text( string $key, int $max = 200 ): string {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		return mb_substr( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ), 0, $max );
	}

	/**
	 * An ID (letters, digits, dashes, underscores).
	 *
	 * @param string $key Field name.
	 */
	public static function id( string $key ): string {
		return Ui::id( self::text( $key, 100 ) );
	}

	/**
	 * A list of IDs (checkbox groups).
	 *
	 * @param string $key Field name (without []).
	 * @return string[]
	 */
	public static function ids( string $key ): array {
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
			return array();
		}
		$ids = array();
		foreach ( array_map( 'sanitize_text_field', wp_unslash( $_POST[ $key ] ) ) as $value ) {
			$id = Ui::id( $value );
			if ( '' !== $id ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * Backup components from a checkbox group, in the canonical order.
	 *
	 * @param string $key Field name (without []).
	 * @return string[]
	 */
	public static function components( string $key ): array {
		return array_values( array_intersect( Settings::COMPONENTS, array_map( 'sanitize_key', self::ids( $key ) ) ) );
	}

	/**
	 * A checkbox (Ui::checkbox() posts a hidden 0 before the 1).
	 *
	 * @param string $key Field name.
	 */
	public static function flag( string $key ): bool {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return false;
		}
		$value = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		return '' !== $value && '0' !== $value;
	}

	/**
	 * A whole number.
	 *
	 * @param string $key      Field name.
	 * @param int    $fallback Value when missing or not numeric.
	 */
	public static function int( string $key, int $fallback = 0 ): int {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return $fallback;
		}
		$value = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		return is_numeric( $value ) ? (int) $value : $fallback;
	}

	/**
	 * A password or key, sanitized by sanitize_secret(). Never echo it.
	 *
	 * @param string $key Field name.
	 */
	public static function secret( string $key ): string {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		return self::sanitize_secret( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_secret(); see why there.
	}

	/**
	 * A URL (http or https only).
	 *
	 * @param string $key Field name.
	 */
	public static function url( string $key ): string {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		return trim( esc_url_raw( wp_unslash( $_POST[ $key ] ), array( 'http', 'https' ) ) );
	}

	/**
	 * A code pasted from elsewhere, such as a migration link
	 * ("symelo-migrate:…", not a web address): unslashed, without tags,
	 * control characters or whitespace (copying from e-mails and chats often
	 * adds line breaks), at most $max characters. Angle brackets around it
	 * ("<symelo-migrate:…>") are dropped first, so they aren't taken for a
	 * tag. Callers check the format (Migration\Pull::parse()).
	 *
	 * @param string $key Field name.
	 * @param int    $max Maximum length.
	 */
	public static function link( string $key, int $max = 4000 ): string {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		$value = sanitize_textarea_field( str_replace( array( '<', '>' ), ' ', wp_unslash( (string) $_POST[ $key ] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_textarea_field(); angle brackets are replaced first so "<link>" isn't stripped as a tag.
		return mb_substr( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/', '', $value ), 0, $max );
	}

	/**
	 * A nested array of strings (e.g. config[s3][...]), unslashed and
	 * sanitized by sanitize_value() (passwords and private keys must stay as
	 * typed). Callers then sanitize each value again by its field type
	 * (DestinationsTab::raw_values()).
	 *
	 * @param string $key Field name.
	 * @return array<string|int, mixed>
	 */
	public static function map( string $key ): array {
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
			return array();
		}
		return map_deep( wp_unslash( $_POST[ $key ] ), array( self::class, 'sanitize_value' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by sanitize_value(), then by field type in the caller.
	}

	/**
	 * A value as posted (string or array of strings), unslashed and
	 * sanitized as plain text (line breaks kept). Callers then validate it.
	 *
	 * @param string $key Field name.
	 * @return mixed
	 */
	public static function value( string $key ) {
		if ( ! isset( $_POST[ $key ] ) ) {
			return null;
		}
		return map_deep( wp_unslash( $_POST[ $key ] ), 'sanitize_textarea_field' );
	}

	// phpcs:enable

	/**
	 * Sanitize a single-line password or key.
	 *
	 * Backup and destination passwords may contain characters that
	 * sanitize_text_field() would change (for example "<", "%20" or several
	 * spaces in a row), and a changed password no longer opens a backup or
	 * signs in. So this keeps the printable characters (and tabs) as typed
	 * and validates the rest: other control characters (NUL, line breaks,
	 * DEL) are removed, invalid UTF-8 is rejected and the length is capped.
	 * The result is only stored encrypted or used as a key; it is never
	 * printed.
	 *
	 * @param mixed $value Value.
	 */
	public static function sanitize_secret( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		if ( '' === wp_check_invalid_utf8( $value ) ) {
			return '';
		}
		return mb_substr( (string) preg_replace( '/[\x00-\x08\x0A-\x1F\x7F]/', '', $value ), 0, 4096 );
	}

	/**
	 * Sanitize one posted destination value, which may be a password or a
	 * multi-line private key (see sanitize_secret() for why those can't go
	 * through sanitize_text_field()): line endings normalised, control
	 * characters other than tabs and line breaks removed, invalid UTF-8
	 * rejected, length capped. Callers sanitize it again by field type.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function sanitize_value( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = str_replace( array( "\r\n", "\r" ), "\n", (string) $value );
		if ( '' === wp_check_invalid_utf8( $value ) ) {
			return '';
		}
		return mb_substr( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '', $value ), 0, 65536 );
	}
}
