<?php
/**
 * The manifest of a backup (manifest.json).
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- Also runs without WordPress (in the recovery file), so WP_Filesystem isn't available; the manifest is written atomically.

/**
 * Validation, signing and file access for manifest.json (format: see
 * docs/architecture.md, section 5).
 *
 * The signature is HMAC-SHA256 over the canonical JSON of the manifest
 * without its "signature" key: objects with their keys sorted recursively
 * (byte order), lists in their order, encoded with JSON_UNESCAPED_SLASHES |
 * JSON_UNESCAPED_UNICODE. The same data always gives the same text, also
 * after a write() and read() round trip.
 *
 * validate() is strict, because restores use the manifest to find files and
 * to delete files that were removed since the parent backup: file names
 * must be exactly the names this backup's ID gives, paths must pass
 * PathGuard, and every field must have the right type.
 */
final class Manifest {

	const FORMAT  = 'symelo-backup';
	const VERSION = 1;

	/**
	 * Backup IDs: 20261012-191500-full-a1b2c3 (same as Support\Storage::ID_PATTERN).
	 */
	const ID_PATTERN = '/^\d{8}-\d{6}-[a-z][a-z-]{1,20}-[a-z0-9]{6}$/';

	const TYPES      = array( 'full', 'incremental', 'database', 'files', 'pre-update', 'migration' );
	const COMPONENTS = array( 'database', 'plugins', 'themes', 'uploads', 'others', 'core' );

	/**
	 * Largest manifest file read (32 MB).
	 */
	const MAX_SIZE = 33554432;

	/**
	 * Validate a manifest.
	 *
	 * @param array<string, mixed> $data              Manifest data.
	 * @param bool                 $require_signature Whether "signature" must be present.
	 * @return array<string, mixed> The same data.
	 * @throws FormatException CORRUPT naming the first invalid field; UNSUPPORTED for newer format versions.
	 */
	public static function validate( array $data, bool $require_signature = true ): array {
		self::check( self::FORMAT === ( $data['format'] ?? null ), 'format' );
		self::check( is_int( $data['format_version'] ?? null ) && $data['format_version'] >= 1, 'format_version' );
		if ( $data['format_version'] > self::VERSION ) {
			throw new FormatException( 'This backup was made by a newer version of the plugin. Update the plugin to use it.', FormatException::UNSUPPORTED );
		}

		$id = $data['id'] ?? null;
		self::check( is_string( $id ) && preg_match( self::ID_PATTERN, $id ), 'id' );
		self::check( is_int( $data['created'] ?? null ) && $data['created'] > 0, 'created' );
		self::check( in_array( $data['type'] ?? null, self::TYPES, true ), 'type' );
		self::check( self::is_text( $data['trigger'] ?? null, 200 ), 'trigger' );
		self::check( self::is_text( $data['note'] ?? null, 10000 ), 'note' );

		// Parent and chain.
		$parent = $data['parent'] ?? null;
		self::check( array_key_exists( 'parent', $data ) && ( null === $parent || ( is_string( $parent ) && preg_match( self::ID_PATTERN, $parent ) && $parent !== $id ) ), 'parent' );
		self::check( 'incremental' !== $data['type'] || null !== $parent, 'parent' );

		$chain = $data['chain'] ?? null;
		self::check( self::is_list( $chain ) && $chain && count( $chain ) <= 10000, 'chain' );
		foreach ( $chain as $link ) {
			self::check( is_string( $link ) && preg_match( self::ID_PATTERN, $link ), 'chain' );
		}
		$count = count( $chain );
		self::check( count( array_unique( $chain ) ) === $count && end( $chain ) === $id, 'chain' );
		self::check( null === $parent ? 1 === $count : ( $count >= 2 && $chain[ $count - 2 ] === $parent ), 'chain' );

		// Site.
		$site = $data['site'] ?? null;
		self::check( is_array( $site ) && ! self::is_list( $site ), 'site' );
		foreach ( array( 'home', 'siteurl' ) as $key ) {
			self::check( is_string( $site[ $key ] ?? null ) && preg_match( '#^https?://[^\s]+$#i', $site[ $key ] ), 'site.' . $key );
		}
		foreach ( array( 'abspath', 'content_dir', 'uploads_dir', 'plugins_dir', 'themes_dir', 'name', 'wp_version', 'php_version', 'db_version', 'charset', 'collate', 'plugin_version' ) as $key ) {
			self::check( self::is_text( $site[ $key ] ?? null, 4096 ), 'site.' . $key );
		}
		// Since 1.0.13: the WordPress folder relative to the folder entry names
		// start from ('' or missing: they start from the WordPress folder).
		self::check( ! isset( $site['core_dir'] ) || self::is_text( $site['core_dir'], 4096 ), 'site.core_dir' );
		self::check( is_string( $site['table_prefix'] ?? null ) && preg_match( '/^[A-Za-z0-9_]{1,64}$/', $site['table_prefix'] ), 'site.table_prefix' );
		self::check( is_bool( $site['multisite'] ?? null ), 'site.multisite' );

		// Components.
		$components = $data['components'] ?? null;
		self::check( self::is_list( $components ) && $components, 'components' );
		foreach ( $components as $component ) {
			self::check( in_array( $component, self::COMPONENTS, true ), 'components' );
		}
		self::check( count( array_unique( $components ) ) === count( $components ), 'components' );

		// Encryption.
		$encryption = $data['encryption'] ?? null;
		self::check( array_key_exists( 'encryption', $data ), 'encryption' );
		self::check( null === $encryption || ( is_array( $encryption ) && in_array( $encryption['files'] ?? null, array( 'database', 'all' ), true ) ), 'encryption' );
		$encrypt_database = null !== $encryption;
		$encrypt_files    = null !== $encryption && 'all' === $encryption['files'];

		// Database.
		self::check( array_key_exists( 'database', $data ), 'database' );
		$database = $data['database'];
		self::check( ( null !== $database ) === in_array( 'database', $components, true ), 'database' );
		if ( null !== $database ) {
			self::check( is_array( $database ), 'database' );
			self::check( self::is_file( $database, $id . '.database.sql.gz', $encrypt_database ), 'database.file' );
			self::check( ( $database['encrypted'] ?? null ) === $encrypt_database, 'database.encrypted' );
			self::check( self::is_list( $database['tables'] ?? null ), 'database.tables' );
			foreach ( $database['tables'] as $table ) {
				self::check( is_array( $table ) && self::is_text( $table['name'] ?? null, 64 ) && '' !== $table['name'] && is_int( $table['rows'] ?? null ) && $table['rows'] >= 0, 'database.tables' );
			}
		}

		// Files.
		self::check( array_key_exists( 'files', $data ), 'files' );
		$files = $data['files'];
		self::check( null !== $files || ! array_diff( $components, array( 'database' ) ), 'files' );
		if ( null !== $files ) {
			self::check( is_array( $files ) && self::is_list( $files['parts'] ?? null ), 'files.parts' );
			foreach ( $files['parts'] as $number => $part ) {
				self::check( is_array( $part ) && self::is_file( $part, $id . '.files.' . ( $number + 1 ) . '.tar.gz', $encrypt_files ), 'files.parts' );
				self::check( is_int( $part['entries'] ?? null ) && $part['entries'] >= 0, 'files.parts' );
			}
			$index = $files['index'] ?? null;
			self::check( array_key_exists( 'index', $files ) && ( null === $index || ( is_array( $index ) && self::is_file( $index, $id . '.index.gz', $encrypt_files ) ) ), 'files.index' );
			self::check( is_int( $files['count'] ?? null ) && $files['count'] >= 0, 'files.count' );
			self::check( is_int( $files['bytes'] ?? null ) && $files['bytes'] >= 0, 'files.bytes' );
			self::check( is_bool( $files['wp_config'] ?? null ), 'files.wp_config' );
			self::check( self::is_list( $files['deleted'] ?? null ), 'files.deleted' );
			foreach ( $files['deleted'] as $path ) {
				self::check( is_string( $path ) && PathGuard::relative( $path ) === $path, 'files.deleted' );
			}
			// Since 1.0.17 (missing in older backups).
			$present = $files['present'] ?? array();
			self::check( is_array( $present ) && ! array_diff( array_keys( $present ), array( 'plugins', 'themes' ) ), 'files.present' );
			foreach ( $present as $paths ) {
				self::check( self::is_list( $paths ), 'files.present' );
				foreach ( $paths as $path ) {
					self::check( is_string( $path ) && PathGuard::relative( $path ) === $path, 'files.present' );
				}
			}
		}

		// Signature.
		$signature = $data['signature'] ?? null;
		self::check( ( ! $require_signature && null === $signature ) || ( is_string( $signature ) && preg_match( '/^[0-9a-f]{64}$/', $signature ) ), 'signature' );

		return $data;
	}

	/**
	 * Signature of a manifest (any existing "signature" is ignored).
	 *
	 * @param array<string, mixed> $data Manifest data.
	 * @param string               $key  Signing key.
	 * @throws FormatException CORRUPT when the data can't be encoded.
	 */
	public static function sign( array $data, string $key ): string {
		return hash_hmac( 'sha256', self::canonical( $data ), $key );
	}

	/**
	 * Whether a manifest's signature was made with this key.
	 *
	 * @param array<string, mixed> $data Manifest data with "signature".
	 * @param string               $key  Signing key.
	 */
	public static function verify( array $data, string $key ): bool {
		$signature = $data['signature'] ?? null;
		if ( ! is_string( $signature ) || '' === $signature ) {
			return false;
		}
		try {
			return hash_equals( self::sign( $data, $key ), $signature );
		} catch ( FormatException $e ) {
			return false;
		}
	}

	/**
	 * Canonical JSON of a manifest without its signature.
	 *
	 * @param array<string, mixed> $data Manifest data.
	 * @throws FormatException CORRUPT when the data can't be encoded (e.g. invalid UTF-8).
	 */
	public static function canonical( array $data ): string {
		unset( $data['signature'] );
		$json = json_encode( self::sort_keys( $data ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			throw new FormatException( 'The backup\'s manifest contains data that can\'t be encoded.', FormatException::CORRUPT );
		}
		return $json;
	}

	/**
	 * Read and validate a manifest file.
	 *
	 * @param string $path File path.
	 * @return array<string, mixed>
	 * @throws FormatException IO, CORRUPT or UNSUPPORTED.
	 */
	public static function read( string $path ): array {
		clearstatcache( true, $path );
		if ( ! is_file( $path ) ) {
			throw new FormatException( 'The backup\'s manifest file is missing.', FormatException::IO );
		}
		if ( (int) filesize( $path ) > self::MAX_SIZE ) {
			throw new FormatException( 'The backup\'s manifest file is too large.', FormatException::CORRUPT );
		}
		$json = @file_get_contents( $path );
		if ( false === $json ) {
			throw new FormatException( 'The backup\'s manifest file can\'t be read.', FormatException::IO );
		}
		$data = json_decode( $json, true, 64 );
		if ( ! is_array( $data ) ) {
			throw new FormatException( 'The backup\'s manifest file is damaged (invalid JSON).', FormatException::CORRUPT );
		}
		return self::validate( $data );
	}

	/**
	 * Validate and write a manifest file atomically.
	 *
	 * @param string               $path File path.
	 * @param array<string, mixed> $data Manifest data with signature.
	 * @throws FormatException CORRUPT for invalid data, IO for write errors.
	 */
	public static function write( string $path, array $data ): void {
		self::validate( $data );
		$json = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			throw new FormatException( 'The backup\'s manifest contains data that can\'t be encoded.', FormatException::CORRUPT );
		}

		$temp = $path . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( false === @file_put_contents( $temp, $json . "\n", LOCK_EX ) ) {
			throw new FormatException( 'Couldn\'t write the backup\'s manifest file. The disk may be full.', FormatException::IO );
		}
		if ( ! @rename( $temp, $path ) ) {
			@unlink( $temp );
			throw new FormatException( 'Couldn\'t save the backup\'s manifest file.', FormatException::IO );
		}
	}

	/**
	 * Sort object keys recursively; lists keep their order.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function sort_keys( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( ! self::is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::sort_keys( $item );
		}
		return $value;
	}

	/**
	 * Whether a value is a list (array with keys 0..n-1 in order).
	 *
	 * @param mixed $value Value.
	 */
	private static function is_list( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Whether a value is a string of valid UTF-8 up to a length.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Maximum bytes.
	 */
	private static function is_text( $value, int $max ): bool {
		return is_string( $value ) && strlen( $value ) <= $max && preg_match( '//u', $value );
	}

	/**
	 * Whether a file entry ({file, size, sha256}) has the expected name.
	 *
	 * @param array<string, mixed> $entry     Entry.
	 * @param string               $name      Expected name without ".enc".
	 * @param bool                 $encrypted Whether the file must be encrypted.
	 */
	private static function is_file( array $entry, string $name, bool $encrypted ): bool {
		return ( $entry['file'] ?? null ) === $name . ( $encrypted ? '.enc' : '' )
			&& is_int( $entry['size'] ?? null ) && $entry['size'] >= 0
			&& is_string( $entry['sha256'] ?? null ) && preg_match( '/^[0-9a-f]{64}$/', $entry['sha256'] );
	}

	/**
	 * Throw when a field is invalid.
	 *
	 * @param mixed  $condition Truthy when valid.
	 * @param string $field     Field name for the message.
	 * @throws FormatException CORRUPT.
	 */
	private static function check( $condition, string $field ): void {
		if ( ! $condition ) {
			throw new FormatException( sprintf( 'The backup\'s manifest is invalid (field "%s").', $field ), FormatException::CORRUPT );
		}
	}
}
