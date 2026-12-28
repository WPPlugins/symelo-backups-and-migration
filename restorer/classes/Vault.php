<?php
/**
 * Keys and encryption for the restorer's files.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

/**
 * The restore plan and the restorer's state are encrypted with keys derived
 * (HKDF-SHA256) from the secret in the link or the recovery key, so the
 * files on disk reveal nothing without it.
 *
 * Envelope: {"alg": "secretbox"|"aes-256-gcm", "nonce": base64, "box": base64}.
 * Restore\Handoff writes "secretbox" envelopes for restores, and AES-256-GCM
 * ones for the recovery file when openssl offers it (it runs without
 * WordPress's sodium_compat); seal() prefers sodium. The restorer reads both.
 */
final class Vault {

	const KEY_BYTES = 32;

	/**
	 * Content of the recovery file's activation marker
	 * ({storage}/recovery/active): proves which key is current without
	 * storing it. The plugin writes it when the recovery file is set up and
	 * deletes it when it's turned off; a recovery file whose key doesn't
	 * match refuses to run.
	 *
	 * @param string $secret Key bytes.
	 */
	public static function marker( string $secret ): string {
		return hash_hmac( 'sha256', 'symelo-recovery-active', $secret );
	}

	/**
	 * A 32-byte key for one purpose.
	 *
	 * @param string $secret  Token bytes or recovery key.
	 * @param string $purpose verify, plan or state.
	 * @param string $salt    Random salt stored next to the data.
	 */
	public static function derive( string $secret, string $purpose, string $salt ): string {
		return hash_hkdf( 'sha256', $secret, self::KEY_BYTES, 'symelo-restorer:' . $purpose, $salt );
	}

	/**
	 * The 32 random bytes of a URL token (43 base64url characters), or null.
	 *
	 * @param string $token Token from the link.
	 */
	public static function token_bytes( string $token ): ?string {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) ) {
			return null;
		}
		$raw = base64_decode( strtr( $token, '-_', '+/' ) . '=', true );
		return false === $raw || self::KEY_BYTES !== strlen( $raw ) ? null : $raw;
	}

	/**
	 * Whether this server can encrypt the restorer's state.
	 */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) || self::has_gcm();
	}

	/**
	 * Encrypt.
	 *
	 * @param string $plain Plaintext.
	 * @param string $key   32-byte key.
	 * @return array{alg: string, nonce: string, box: string}
	 * @throws RestorerException When neither sodium nor openssl is available.
	 */
	public static function seal( string $plain, string $key ): array {
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( 24 );
			return array(
				'alg'   => 'secretbox',
				'nonce' => base64_encode( $nonce ),
				'box'   => base64_encode( sodium_crypto_secretbox( $plain, $nonce, $key ) ),
			);
		}
		if ( self::has_gcm() ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$box = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
			if ( false !== $box ) {
				return array(
					'alg'   => 'aes-256-gcm',
					'nonce' => base64_encode( $iv ),
					'box'   => base64_encode( $box . $tag ),
				);
			}
		}
		throw new RestorerException(
			'This server can\'t encrypt the restorer\'s working files.',
			'PHP needs the sodium or the openssl extension. Ask your hosting provider to turn one of them on.'
		);
	}

	/**
	 * Decrypt, or null when the key is wrong or the data was changed.
	 *
	 * @param mixed  $envelope Envelope from seal().
	 * @param string $key      32-byte key.
	 */
	public static function open( $envelope, string $key ): ?string {
		if ( ! is_array( $envelope ) || ! isset( $envelope['alg'], $envelope['nonce'], $envelope['box'] ) ) {
			return null;
		}
		$nonce = base64_decode( (string) $envelope['nonce'], true );
		$box   = base64_decode( (string) $envelope['box'], true );
		if ( false === $nonce || false === $box ) {
			return null;
		}

		if ( 'secretbox' === $envelope['alg'] && 24 === strlen( $nonce ) && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			try {
				$plain = sodium_crypto_secretbox_open( $box, $nonce, $key );
			} catch ( \Throwable $e ) {
				return null;
			}
			return false === $plain ? null : $plain;
		}

		if ( 'aes-256-gcm' === $envelope['alg'] && 12 === strlen( $nonce ) && strlen( $box ) >= 16 && self::has_gcm() ) {
			$plain = openssl_decrypt( substr( $box, 0, -16 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr( $box, -16 ) );
			return false === $plain ? null : $plain;
		}

		return null;
	}

	/**
	 * Whether openssl offers AES-256-GCM.
	 */
	private static function has_gcm(): bool {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_get_cipher_methods' )
			&& in_array( 'aes-256-gcm', array_map( 'strtolower', openssl_get_cipher_methods() ), true );
	}
}
