<?php
/**
 * A destination that signs in to an account with OAuth 2.0 (authorization code + PKCE).
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\OAuth;

use Symelo\Backups\Destinations\DestinationConfig;
use Symelo\Backups\Destinations\DestinationInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Provider details used by OAuthManager. The client ID and secret are the
 * destination fields "client_id" and "client_secret".
 */
interface OAuthDestinationInterface extends DestinationInterface {

	/**
	 * Service name used in messages, e.g. "Google Drive" ("Reconnect Google Drive").
	 */
	public function provider(): string;

	/**
	 * Button text, e.g. "Connect Google Drive".
	 */
	public function connect_label(): string;

	/**
	 * Authorization endpoint.
	 *
	 * @param DestinationConfig $config Config.
	 */
	public function authorize_endpoint( DestinationConfig $config ): string;

	/**
	 * Token endpoint.
	 *
	 * @param DestinationConfig $config Config.
	 */
	public function token_endpoint( DestinationConfig $config ): string;

	/**
	 * Scopes to request (empty: the scopes configured on the app).
	 *
	 * @return string[]
	 */
	public function scopes(): array;

	/**
	 * Scopes that must be granted for backups to work (checked when the
	 * provider reports the granted scopes).
	 *
	 * @return string[]
	 */
	public function required_scopes(): array;

	/**
	 * Extra authorization parameters (offline access, prompt).
	 *
	 * @return array<string, string>
	 */
	public function authorize_params(): array;

	/**
	 * Whether the token endpoint needs the client secret.
	 */
	public function requires_secret(): bool;

	/**
	 * Email address or name of the signed-in account ('' when unknown).
	 *
	 * @param DestinationConfig    $config Config.
	 * @param array<string, mixed> $tokens Token endpoint response.
	 */
	public function account( DestinationConfig $config, array $tokens ): string;

	/**
	 * Revoke the grant at the provider, where supported. Best effort.
	 *
	 * @param DestinationConfig    $config Config.
	 * @param array<string, mixed> $tokens Stored tokens (access_token is fresh when possible).
	 */
	public function revoke( DestinationConfig $config, array $tokens ): void;
}
