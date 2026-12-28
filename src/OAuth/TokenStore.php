<?php
/**
 * Storage for OAuth tokens, encrypted and kept out of autoloaded options.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\OAuth;

use Symelo\Backups\Support\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * One encrypted token set per destination, in the option
 * symelo_backups_oauth_{destination id} (autoload off).
 *
 * Keys: access_token, refresh_token, expires_at, scope, account, client
 * (the client ID the tokens belong to), connected_at, refreshed_at, error
 * (set when the provider revoked access, so the admin must reconnect).
 */
final class TokenStore {

	const OPTION_PREFIX = 'symelo_backups_oauth_';

	/**
	 * Token data for a destination ([] when not connected or unreadable).
	 *
	 * @param string $destination_id Destination ID.
	 * @return array<string, mixed>
	 */
	public function get( string $destination_id ): array {
		$stored = get_option( self::option( $destination_id ), '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return array();
		}

		$json = Crypto::decrypt( $stored );
		$data = null !== $json ? json_decode( $json, true ) : null;

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Whether a token set is stored but can't be read anymore (the site's
	 * security keys or SYMELO_BACKUPS_KEY changed since it was saved, or
	 * the database came from another site).
	 *
	 * @param string $destination_id Destination ID.
	 */
	public function unreadable( string $destination_id ): bool {
		$stored = get_option( self::option( $destination_id ), '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return false;
		}
		$json = Crypto::decrypt( $stored );
		return null === $json || ! is_array( json_decode( $json, true ) );
	}

	/**
	 * Save token data.
	 *
	 * @param string               $destination_id Destination ID.
	 * @param array<string, mixed> $tokens         Token data.
	 */
	public function set( string $destination_id, array $tokens ): void {
		update_option( self::option( $destination_id ), Crypto::encrypt( (string) wp_json_encode( $tokens ) ), false );
	}

	/**
	 * Remove token data.
	 *
	 * @param string $destination_id Destination ID.
	 */
	public function delete( string $destination_id ): void {
		delete_option( self::option( $destination_id ) );
	}

	/**
	 * Option name for a destination.
	 *
	 * @param string $destination_id Destination ID.
	 */
	public static function option( string $destination_id ): string {
		return self::OPTION_PREFIX . substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $destination_id ), 0, 64 );
	}
}
