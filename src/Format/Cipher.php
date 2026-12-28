<?php
/**
 * Password-based encryption of backup files.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.

/**
 * Key derivation, the encrypted file header and frame encryption.
 *
 * An encrypted file is a header followed by frames. The header (all
 * integers big-endian, HEADER_LENGTH = 96 bytes):
 *
 * | Offset | Bytes | Field                                                   |
 * |--------|-------|---------------------------------------------------------|
 * | 0      | 8     | magic "SYMBKENC"                                        |
 * | 8      | 1     | version, 1                                              |
 * | 9      | 1     | KDF: 1 = Argon2id (sodium_crypto_pwhash), 2 = PBKDF2-SHA256 |
 * | 10     | 4     | Argon2 opslimit, or PBKDF2 iterations                   |
 * | 14     | 4     | Argon2 memlimit in KiB (0 for PBKDF2)                   |
 * | 18     | 16    | salt                                                    |
 * | 34     | 16    | file ID (random)                                        |
 * | 50     | 24    | password check nonce                                    |
 * | 74     | 22    | password check: XChaCha20-Poly1305 of "symelo" (6 bytes + 16-byte tag), additional data = bytes 0-49 |
 *
 * The password check authenticates the KDF parameters, salt and file ID, and
 * tells a wrong password apart from damaged data before any frame is read.
 *
 * Frames: [4-byte length L][24-byte nonce][L - 24 bytes of ciphertext incl.
 * the 16-byte tag]. Each frame's plaintext is one gzip member. AEAD is
 * XChaCha20-Poly1305 (IETF) with additional data = file ID (16) || frame
 * index (8, big-endian) || final flag (1). The last frame has the final flag
 * set and an empty plaintext (L = 40); a file without it is truncated.
 *
 * The derived key is the same for every file that shares a salt and KDF
 * parameters; each file has its own random file ID and every frame its own
 * random 192-bit nonce. Derived keys are cached for the request.
 *
 * Works with ext-sodium or the sodium_compat functions WordPress loads (same
 * names). Argon2id needs ext-sodium; without it new files use PBKDF2-SHA256.
 */
final class Cipher {

	const MAGIC          = 'SYMBKENC';
	const VERSION        = 1;
	const KDF_ARGON2ID   = 1;
	const KDF_PBKDF2     = 2;
	const HEADER_LENGTH  = 96;
	const PREFIX_LENGTH  = 50;
	const KEY_LENGTH     = 32;
	const SALT_LENGTH    = 16;
	const FILE_ID_LENGTH = 16;
	const NONCE_LENGTH   = 24;
	const TAG_LENGTH     = 16;

	/**
	 * PBKDF2-SHA256 iterations for new files (OWASP 2023 recommendation).
	 */
	const PBKDF2_ITERATIONS = 600000;

	/**
	 * Argon2id memory for new files, in KiB: 256 MiB, or 64 MiB on servers
	 * whose PHP memory_limit is below 512 MB.
	 */
	const ARGON2_MEMORY       = 262144;
	const ARGON2_MEMORY_SMALL = 65536;

	/**
	 * Plaintext of the password check.
	 */
	const CHECK = 'symelo';

	/**
	 * Frame length field of the final frame (nonce + tag, empty plaintext).
	 */
	const FINAL_LENGTH = 40;

	/**
	 * Largest accepted frame length field (16 MiB). Writers make frames of
	 * about 4 MiB of compressed data.
	 */
	const MAX_FRAME = 16777216;

	/**
	 * Derived keys of this request: hash of (params, password) => key.
	 *
	 * @var array<string, string>
	 */
	private static array $keys = array();

	/**
	 * Whether this server can encrypt and decrypt (XChaCha20-Poly1305 from
	 * ext-sodium or sodium_compat).
	 */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
			&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' );
	}

	/**
	 * Whether Argon2id is available (needs the native sodium extension;
	 * sodium_compat defines the function but can't run it).
	 */
	public static function has_argon2(): bool {
		return extension_loaded( 'sodium' ) && function_exists( 'sodium_crypto_pwhash' ) && defined( 'SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13' );
	}

	/**
	 * Which implementation is in use: "sodium" (native), "sodium_compat" or "".
	 */
	public static function implementation(): string {
		if ( ! self::available() ) {
			return '';
		}
		return extension_loaded( 'sodium' ) ? 'sodium' : 'sodium_compat';
	}

	/**
	 * New random KDF parameters for this server.
	 *
	 * @param bool $portable PBKDF2 even where Argon2id is available, so the
	 *                       files open on servers without the sodium
	 *                       extension's Argon2id (packages for other servers).
	 * @return array{kdf: int, ops: int, mem: int, salt: string} Salt as hex.
	 */
	public static function params( bool $portable = false ): array {
		if ( ! $portable && self::has_argon2() ) {
			return array(
				'kdf'  => self::KDF_ARGON2ID,
				'ops'  => (int) SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE,
				'mem'  => self::large_memory() ? self::ARGON2_MEMORY : self::ARGON2_MEMORY_SMALL,
				'salt' => bin2hex( random_bytes( self::SALT_LENGTH ) ),
			);
		}
		return array(
			'kdf'  => self::KDF_PBKDF2,
			'ops'  => self::PBKDF2_ITERATIONS,
			'mem'  => 0,
			'salt' => bin2hex( random_bytes( self::SALT_LENGTH ) ),
		);
	}

	/**
	 * Derive the 32-byte key for a password (cached for the request).
	 *
	 * @param string               $password Password (not empty).
	 * @param array<string, mixed> $params   From params() or a file header.
	 * @throws FormatException CORRUPT for invalid parameters, UNSUPPORTED when the KDF isn't available here.
	 */
	public static function derive( string $password, array $params ): string {
		$params = self::check_params( $params );
		$id     = hash( 'sha256', $params['kdf'] . '|' . $params['ops'] . '|' . $params['mem'] . '|' . $params['salt'] . '|' . $password );
		if ( isset( self::$keys[ $id ] ) ) {
			return self::$keys[ $id ];
		}
		if ( '' === $password ) {
			throw new FormatException( 'The encryption password is empty.', FormatException::WRONG_PASSWORD );
		}

		$salt = (string) hex2bin( $params['salt'] );
		if ( self::KDF_ARGON2ID === $params['kdf'] ) {
			if ( ! self::has_argon2() ) {
				throw new FormatException( 'This file was encrypted with Argon2id, which needs the PHP sodium extension. This server doesn\'t have it, so the file can\'t be decrypted here.', FormatException::UNSUPPORTED );
			}
			try {
				$key = sodium_crypto_pwhash( self::KEY_LENGTH, $password, $salt, $params['ops'], $params['mem'] * 1024, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13 );
			} catch ( \Throwable $e ) {
				throw new FormatException( 'The server couldn\'t derive the encryption key (Argon2id needs ' . (int) ( $params['mem'] / 1024 ) . ' MB of memory): ' . $e->getMessage(), FormatException::UNSUPPORTED );
			}
		} else {
			$key = hash_pbkdf2( 'sha256', $password, $salt, $params['ops'], self::KEY_LENGTH, true );
		}

		if ( count( self::$keys ) >= 16 ) {
			self::$keys = array();
		}
		self::$keys[ $id ] = $key;

		return $key;
	}

	/**
	 * Build the header of a new encrypted file.
	 *
	 * @param array<string, mixed> $params KDF parameters.
	 * @param string               $key    Key from derive() with the same parameters.
	 * @return array{header: string, file_id: string} Header bytes and the binary file ID.
	 */
	public static function header( array $params, string $key ): array {
		self::require_available();
		$params  = self::check_params( $params );
		$file_id = random_bytes( self::FILE_ID_LENGTH );
		$prefix  = self::MAGIC . chr( self::VERSION ) . chr( $params['kdf'] ) . pack( 'N', $params['ops'] ) . pack( 'N', $params['mem'] ) . hex2bin( $params['salt'] ) . $file_id;
		$nonce   = random_bytes( self::NONCE_LENGTH );
		$check   = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( self::CHECK, $prefix, $nonce, $key );

		return array(
			'header'  => $prefix . $nonce . $check,
			'file_id' => $file_id,
		);
	}

	/**
	 * Parse and validate a header.
	 *
	 * @param string $bytes The first HEADER_LENGTH bytes of a file.
	 * @return array{kdf: int, ops: int, mem: int, salt: string, file_id: string, prefix: string, nonce: string, check: string}
	 * @throws FormatException CORRUPT when it isn't a valid header.
	 */
	public static function parse_header( string $bytes ): array {
		if ( strlen( $bytes ) < self::HEADER_LENGTH || self::MAGIC !== substr( $bytes, 0, 8 ) ) {
			throw new FormatException( 'This isn\'t an encrypted backup file, or its header is damaged.', FormatException::CORRUPT );
		}
		if ( self::VERSION !== ord( $bytes[8] ) ) {
			throw new FormatException( 'This encrypted file was made by a newer version of the plugin. Update the plugin to open it.', FormatException::UNSUPPORTED );
		}

		$numbers = unpack( 'Nops/Nmem', substr( $bytes, 10, 8 ) );
		$params  = self::check_params(
			array(
				'kdf'  => ord( $bytes[9] ),
				'ops'  => (int) $numbers['ops'],
				'mem'  => (int) $numbers['mem'],
				'salt' => bin2hex( substr( $bytes, 18, self::SALT_LENGTH ) ),
			)
		);

		return $params + array(
			'file_id' => substr( $bytes, 34, self::FILE_ID_LENGTH ),
			'prefix'  => substr( $bytes, 0, self::PREFIX_LENGTH ),
			'nonce'   => substr( $bytes, self::PREFIX_LENGTH, self::NONCE_LENGTH ),
			'check'   => substr( $bytes, self::PREFIX_LENGTH + self::NONCE_LENGTH, self::HEADER_LENGTH - self::PREFIX_LENGTH - self::NONCE_LENGTH ),
		);
	}

	/**
	 * Derive the key for a parsed header and verify the password.
	 *
	 * @param array<string, mixed> $header   From parse_header().
	 * @param string               $password Password.
	 * @return string The key.
	 * @throws FormatException WRONG_PASSWORD when the password is wrong.
	 */
	public static function open( array $header, string $password ): string {
		self::require_available();
		if ( '' === $password ) {
			throw new FormatException( 'This backup is encrypted. Enter its encryption password.', FormatException::WRONG_PASSWORD );
		}
		$key   = self::derive( $password, $header );
		$plain = self::aead_decrypt( (string) $header['check'], (string) $header['prefix'], (string) $header['nonce'], $key );
		if ( self::CHECK !== $plain ) {
			throw new FormatException( 'The encryption password is wrong.', FormatException::WRONG_PASSWORD );
		}
		return $key;
	}

	/**
	 * Encrypt one frame.
	 *
	 * @param string $plaintext Plaintext (one gzip member, or '' for the final frame).
	 * @param string $key       Key.
	 * @param string $file_id   Binary file ID.
	 * @param int    $index     Frame index (0, 1, ...).
	 * @param bool   $is_final  Whether this is the final frame.
	 * @return string The complete frame, including its length field.
	 */
	public static function encrypt_frame( string $plaintext, string $key, string $file_id, int $index, bool $is_final ): string {
		self::require_available();
		$nonce      = random_bytes( self::NONCE_LENGTH );
		$ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plaintext, self::frame_ad( $file_id, $index, $is_final ), $nonce, $key );
		return pack( 'N', self::NONCE_LENGTH + strlen( $ciphertext ) ) . $nonce . $ciphertext;
	}

	/**
	 * Decrypt one frame.
	 *
	 * @param string $body     Frame without its length field (nonce + ciphertext).
	 * @param string $key      Key.
	 * @param string $file_id  Binary file ID.
	 * @param int    $index    Frame index.
	 * @param bool   $is_final Whether this should be the final frame.
	 * @return string|null Plaintext, or null when authentication fails.
	 */
	public static function decrypt_frame( string $body, string $key, string $file_id, int $index, bool $is_final ): ?string {
		if ( strlen( $body ) < self::NONCE_LENGTH + self::TAG_LENGTH ) {
			return null;
		}
		return self::aead_decrypt( substr( $body, self::NONCE_LENGTH ), self::frame_ad( $file_id, $index, $is_final ), substr( $body, 0, self::NONCE_LENGTH ), $key );
	}

	/**
	 * Forget cached keys (for tests and after a restore finishes).
	 */
	public static function forget_keys(): void {
		self::$keys = array();
	}

	/**
	 * Throw when no XChaCha20-Poly1305 implementation is loaded.
	 *
	 * @throws FormatException UNSUPPORTED.
	 */
	public static function require_available(): void {
		if ( ! self::available() ) {
			throw new FormatException( 'Encryption needs the PHP sodium extension (or the sodium_compat library that WordPress includes). This server has neither.', FormatException::UNSUPPORTED );
		}
	}

	/**
	 * Additional data of a frame.
	 *
	 * @param string $file_id  Binary file ID.
	 * @param int    $index    Frame index.
	 * @param bool   $is_final Final flag.
	 */
	private static function frame_ad( string $file_id, int $index, bool $is_final ): string {
		return $file_id . pack( 'J', $index ) . ( $is_final ? "\x01" : "\x00" );
	}

	/**
	 * AEAD decryption that never throws (sodium_compat throws on a bad tag,
	 * ext-sodium returns false).
	 *
	 * @param string $ciphertext Ciphertext with tag.
	 * @param string $ad         Additional data.
	 * @param string $nonce      Nonce.
	 * @param string $key        Key.
	 */
	private static function aead_decrypt( string $ciphertext, string $ad, string $nonce, string $key ): ?string {
		self::require_available();
		try {
			$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( $ciphertext, $ad, $nonce, $key );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_string( $plain ) ? $plain : null;
	}

	/**
	 * Validate KDF parameters, so a crafted header can't demand absurd work
	 * or memory.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return array{kdf: int, ops: int, mem: int, salt: string}
	 * @throws FormatException CORRUPT when out of range.
	 */
	private static function check_params( array $params ): array {
		$kdf  = (int) ( $params['kdf'] ?? 0 );
		$ops  = (int) ( $params['ops'] ?? 0 );
		$mem  = (int) ( $params['mem'] ?? -1 );
		$salt = strtolower( (string) ( $params['salt'] ?? '' ) );

		$valid = (bool) preg_match( '/^[0-9a-f]{32}$/', $salt );
		if ( self::KDF_ARGON2ID === $kdf ) {
			// 1 to 10 passes, 8 MiB to 1 GiB.
			$valid = $valid && $ops >= 1 && $ops <= 10 && $mem >= 8192 && $mem <= 1048576;
		} elseif ( self::KDF_PBKDF2 === $kdf ) {
			$valid = $valid && $ops >= 100000 && $ops <= 10000000 && 0 === $mem;
		} else {
			$valid = false;
		}

		if ( ! $valid ) {
			throw new FormatException( 'The encryption settings in this file are invalid or damaged.', FormatException::CORRUPT );
		}

		return array(
			'kdf'  => $kdf,
			'ops'  => $ops,
			'mem'  => $mem,
			'salt' => $salt,
		);
	}

	/**
	 * Whether PHP's memory_limit is unlimited or at least 512 MB.
	 */
	private static function large_memory(): bool {
		$limit = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $limit || '-1' === $limit ) {
			return true;
		}
		$value = (int) $limit;
		switch ( strtolower( substr( $limit, -1 ) ) ) {
			case 'g':
				$value *= 1024;
				// Fall through.
			case 'm':
				$value *= 1024;
				// Fall through.
			case 'k':
				$value *= 1024;
		}
		return $value <= 0 || $value >= 536870912;
	}
}
