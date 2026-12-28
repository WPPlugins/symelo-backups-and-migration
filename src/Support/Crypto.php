<?php
/**
 * Encryption for secrets stored in the database (destination passwords, API keys, OAuth tokens, the encryption password).
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticated encryption with libsodium (XSalsa20-Poly1305).
 *
 * The key comes from the SYMELO_BACKUPS_KEY constant when it is defined in
 * wp-config.php (recommended: then a database dump alone can't reveal secrets).
 * Otherwise it is derived from the site's secure-auth salt.
 */
final class Crypto {

	const PREFIX = 'symelo:v1:';

	/**
	 * Whether a dedicated key is defined in wp-config.php.
	 */
	public static function has_dedicated_key(): bool {
		return defined( 'SYMELO_BACKUPS_KEY' ) && is_string( SYMELO_BACKUPS_KEY ) && strlen( SYMELO_BACKUPS_KEY ) >= 32;
	}

	/**
	 * Encrypt a string. Empty strings stay empty.
	 *
	 * @param string $plaintext Value to encrypt.
	 */
	public static function encrypt( string $plaintext ): string {
		if ( '' === $plaintext ) {
			return '';
		}

		$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = sodium_crypto_secretbox( $plaintext, $nonce, self::key() );

		return self::PREFIX . base64_encode( $nonce . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe storage of ciphertext.
	}

	/**
	 * Decrypt a value produced by encrypt().
	 *
	 * Returns null when the value can't be decrypted (tampered with, or the key
	 * changed since it was saved), so callers can ask the admin to re-enter it.
	 *
	 * @param string $value Stored value.
	 */
	public static function decrypt( string $value ): ?string {
		if ( '' === $value ) {
			return '';
		}
		if ( ! self::is_encrypted( $value ) ) {
			return null;
		}

		$raw = base64_decode( substr( $value, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Counterpart of encrypt().
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$nonce      = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plaintext  = sodium_crypto_secretbox_open( $ciphertext, $nonce, self::key() );

		return false === $plaintext ? null : $plaintext;
	}

	/**
	 * Whether a stored value looks like our ciphertext.
	 *
	 * @param string $value Stored value.
	 */
	public static function is_encrypted( string $value ): bool {
		return 0 === strpos( $value, self::PREFIX );
	}

	/**
	 * Random URL-safe token, e.g. for OAuth state.
	 *
	 * @param int $bytes Number of random bytes.
	 */
	public static function token( int $bytes = 32 ): string {
		return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe random token.
	}

	/**
	 * The 32-byte encryption key.
	 */
	private static function key(): string {
		$material = self::has_dedicated_key() ? SYMELO_BACKUPS_KEY : wp_salt( 'secure_auth' );
		return hash_hmac( 'sha256', 'symelo-backups-encryption', $material, true );
	}
}
