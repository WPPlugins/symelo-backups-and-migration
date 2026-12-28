<?php
/**
 * OAuth 2.0 authorization code flow with PKCE, token storage and refresh.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\OAuth;

use Symelo\Backups\Destinations\DestinationConfig;
use Symelo\Backups\Installer;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * Connects Google Drive, Dropbox and OneDrive destinations to an account.
 * The admin creates their own OAuth app; its client ID and secret are
 * destination fields.
 *
 * Flow:
 * 1. start_url() links to admin-post.php (capability + nonce). handle_start()
 *    stores a random, single-use state bound to the user and destination,
 *    plus the PKCE verifier (S256), in a 10-minute transient and redirects
 *    to the provider.
 * 2. The provider redirects to a query-less REST URL (Microsoft forbids
 *    query strings in redirect URIs for personal accounts). That endpoint
 *    only forwards code and state to wp-admin.
 * 3. handle_callback(), inside wp-admin as the logged-in admin, checks the
 *    capability and the state (the CSRF token of this request: it must exist,
 *    is deleted on first use and must belong to the current user), exchanges
 *    the code and stores the tokens encrypted with Support\Crypto.
 *
 * Access tokens are refreshed shortly before they expire; rotated refresh
 * tokens (Microsoft) are saved; a refresh token the provider rejects marks
 * the connection as needing a reconnect, with a message that says so.
 */
final class OAuthManager {

	const REST_NS       = 'symelo-backups/v1';
	const REST_ROUTE    = '/oauth';
	const STATE_PREFIX  = 'symelo_backups_oauth_state_';
	const STATE_TTL     = 600;
	const REFRESH_SKEW  = 120;
	const KEEPALIVE_AGE = 7 * DAY_IN_SECONDS;
	const FLASH_PREFIX  = 'symelo_backups_flash_';

	const ACTION_START      = 'symelo_backups_oauth_start';
	const ACTION_DISCONNECT = 'symelo_backups_oauth_disconnect';
	const ACTION_CALLBACK   = 'symelo_backups_oauth_callback';

	/**
	 * Token endpoint errors after which only signing in again helps.
	 */
	const RECONNECT_ERRORS = array( 'invalid_grant', 'interaction_required', 'consent_required', 'login_required' );

	private Plugin $plugin;
	private TokenStore $tokens;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->tokens = new TokenStore();
	}

	/**
	 * Register the callback route, the admin-post actions and the keep-alive.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_action( 'admin_post_' . self::ACTION_START, array( $this, 'handle_start' ) );
		add_action( 'admin_post_' . self::ACTION_DISCONNECT, array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_' . self::ACTION_CALLBACK, array( $this, 'handle_callback' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION_CALLBACK, array( $this, 'handle_callback_logged_out' ) );
		add_action( Installer::CRON_HOOK, array( $this, 'keep_alive' ) );
	}

	/**
	 * REST route that forwards the provider's redirect into wp-admin.
	 */
	public function register_route(): void {
		register_rest_route(
			self::REST_NS,
			self::REST_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_callback' ),
				// Public by necessity (the provider redirects here). It only forwards
				// to wp-admin, where the logged-in admin and the state are verified.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * The redirect URI to add to the provider's app (on multisite: the main site's).
	 */
	public function redirect_uri(): string {
		$site = is_multisite() ? get_main_site_id() : null;

		// get_rest_url() needs $wp_rewrite, which exists from "setup_theme" on.
		if ( ! ( $GLOBALS['wp_rewrite'] ?? null ) instanceof \WP_Rewrite ) {
			return get_home_url( $site, rest_get_url_prefix() . '/' . self::REST_NS . self::REST_ROUTE );
		}
		return get_rest_url( $site, self::REST_NS . self::REST_ROUTE );
	}

	/**
	 * URL (raw, escape it with esc_url() on output) that starts connecting a
	 * destination: admin-post.php with the nonce.
	 *
	 * @param string $destination_id Destination ID.
	 */
	public function start_url( string $destination_id ): string {
		return $this->action_url( self::ACTION_START, $destination_id );
	}

	/**
	 * URL (raw) that disconnects a destination: revokes access where the
	 * provider supports it and deletes the stored tokens.
	 *
	 * @param string $destination_id Destination ID.
	 */
	public function disconnect_url( string $destination_id ): string {
		return $this->action_url( self::ACTION_DISCONNECT, $destination_id );
	}

	/**
	 * Whether a destination type signs in with OAuth.
	 *
	 * @param string $type Type ID, e.g. "gdrive".
	 */
	public function supports( string $type ): bool {
		return $this->plugin->registry()->get( $type ) instanceof OAuthDestinationInterface;
	}

	/**
	 * Connection status of a destination.
	 *
	 * @param string $destination_id Destination ID.
	 * @return array{connected: bool, account: string, error: string}
	 */
	public function status( string $destination_id ): array {
		$tokens = $this->tokens->get( $destination_id );
		$error  = (string) ( $tokens['error'] ?? '' );
		if ( ! $tokens && $this->tokens->unreadable( $destination_id ) ) {
			$error = self::unreadable_message();
		}

		return array(
			'connected' => ! empty( $tokens['refresh_token'] ) && empty( $tokens['error'] ),
			'account'   => (string) ( $tokens['account'] ?? '' ),
			'error'     => $error,
		);
	}

	/**
	 * The message for a saved sign-in that can't be decrypted anymore.
	 */
	private static function unreadable_message(): string {
		return __( 'The saved sign-in can\'t be read anymore (the site\'s security keys changed). Connect again.', 'symelo-backups-and-migration' );
	}

	/**
	 * Delete a destination's tokens (when the destination is deleted). Doesn't
	 * contact the provider; use disconnect() to revoke access as well.
	 *
	 * @param string $destination_id Destination ID.
	 */
	public function forget( string $destination_id ): void {
		$this->tokens->delete( $destination_id );
	}

	/**
	 * Revoke access at the provider (where supported) and delete the tokens.
	 *
	 * @param DestinationConfig $config Config.
	 */
	public function disconnect( DestinationConfig $config ): void {
		$type   = $this->type( $config );
		$tokens = $this->tokens->get( $config->id() );

		if ( $type && ! empty( $tokens['refresh_token'] ) && empty( $tokens['error'] ) ) {
			$token                  = $this->access_token( $config );
			$tokens                 = $this->tokens->get( $config->id() );
			$tokens['access_token'] = is_string( $token ) ? $token : '';
			$type->revoke( $config, $tokens );
		}

		$this->tokens->delete( $config->id() );
	}

	/**
	 * A valid access token, refreshed when it expires within two minutes.
	 *
	 * The WP_Error codes: symelo_backups_oauth_not_connected,
	 * symelo_backups_oauth_reconnect (access revoked or expired; the admin
	 * must connect again), symelo_backups_oauth_client (client ID or secret
	 * rejected), symelo_backups_oauth_http and symelo_backups_oauth_error.
	 * Error data: array( 'retryable' => bool ).
	 *
	 * @param DestinationConfig $config Config.
	 * @param bool              $force  Refresh even if the current token is still valid.
	 * @return string|\WP_Error
	 */
	public function access_token( DestinationConfig $config, bool $force = false ) {
		$type = $this->type( $config );
		if ( ! $type ) {
			return new \WP_Error( 'symelo_backups_oauth', __( 'This destination doesn\'t use sign-in.', 'symelo-backups-and-migration' ), array( 'retryable' => false ) );
		}

		$provider = $type->provider();
		$tokens   = $this->tokens->get( $config->id() );

		if ( ! $tokens && $this->tokens->unreadable( $config->id() ) ) {
			return new \WP_Error( 'symelo_backups_oauth_reconnect', self::unreadable_message(), array( 'retryable' => false ) );
		}
		if ( empty( $tokens['refresh_token'] ) ) {
			return new \WP_Error(
				'symelo_backups_oauth_not_connected',
				/* translators: 1: service name, 2: button text, e.g. "Connect Google Drive" */
				sprintf( __( '%1$s isn\'t connected yet. Open the destination on the Destinations tab and click "%2$s".', 'symelo-backups-and-migration' ), $provider, $type->connect_label() ),
				array( 'retryable' => false )
			);
		}
		if ( ! empty( $tokens['error'] ) ) {
			return new \WP_Error( 'symelo_backups_oauth_reconnect', (string) $tokens['error'], array( 'retryable' => false ) );
		}
		$client_id = trim( (string) $config->get( 'client_id' ) );
		if ( isset( $tokens['client'] ) && $client_id !== (string) $tokens['client'] ) {
			return new \WP_Error(
				'symelo_backups_oauth_reconnect',
				/* translators: %s: service name, e.g. Google Drive */
				sprintf( __( 'The client ID changed after %1$s was connected. Reconnect %1$s on the Destinations tab.', 'symelo-backups-and-migration' ), $provider ),
				array( 'retryable' => false )
			);
		}

		if ( ! $force && ! empty( $tokens['access_token'] ) && (int) ( $tokens['expires_at'] ?? 0 ) > time() + self::REFRESH_SKEW ) {
			Redactor::remember( (string) $tokens['access_token'] );
			return (string) $tokens['access_token'];
		}

		$fresh = $this->token_request(
			$type,
			$config,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => (string) $tokens['refresh_token'],
			)
		);

		if ( is_wp_error( $fresh ) ) {
			if ( 'symelo_backups_oauth_reconnect' === $fresh->get_error_code() ) {
				$tokens['error'] = $fresh->get_error_message();
				$this->tokens->set( $config->id(), $tokens );
			}
			return $fresh;
		}

		$tokens['access_token'] = (string) $fresh['access_token'];
		$tokens['expires_at']   = time() + max( 60, (int) ( $fresh['expires_in'] ?? 3600 ) );
		$tokens['refreshed_at'] = time();
		$tokens['error']        = '';
		// Microsoft rotates refresh tokens on every use; Google and Dropbox keep the old one.
		if ( ! empty( $fresh['refresh_token'] ) && is_string( $fresh['refresh_token'] ) ) {
			$tokens['refresh_token'] = $fresh['refresh_token'];
		}
		$this->tokens->set( $config->id(), $tokens );

		return $tokens['access_token'];
	}

	/**
	 * Refresh tokens that haven't been used for a week, so providers don't
	 * expire them for inactivity (Google: 6 months, Microsoft: 90 days).
	 * Runs on the plugin's daily cron event.
	 */
	public function keep_alive(): void {
		foreach ( $this->plugin->destinations()->all() as $config ) {
			if ( ! $config instanceof DestinationConfig || ! $this->type( $config ) ) {
				continue;
			}
			$tokens = $this->tokens->get( $config->id() );
			if ( ! empty( $tokens['refresh_token'] ) && empty( $tokens['error'] ) && (int) ( $tokens['refreshed_at'] ?? 0 ) < time() - self::KEEPALIVE_AGE ) {
				$this->access_token( $config, true );
			}
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Request handlers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Provider redirect target: forward code, state and error into wp-admin.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function rest_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$args = array( 'action' => self::ACTION_CALLBACK );
		foreach ( array( 'code', 'state', 'error', 'error_description' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && '' !== $value ) {
				$args[ $key ] = rawurlencode( substr( sanitize_text_field( $value ), 0, 4096 ) );
			}
		}

		return new \WP_REST_Response(
			null,
			302,
			array(
				'Location'        => add_query_arg( $args, admin_url( 'admin-post.php' ) ),
				'Cache-Control'   => 'no-store',
				'Referrer-Policy' => 'no-referrer',
			)
		);
	}

	/**
	 * admin-post: redirect to the provider's sign-in page.
	 */
	public function handle_start(): void {
		$this->authorize();
		check_admin_referer( self::ACTION_START );

		$id     = isset( $_REQUEST['destination'] ) ? self::clean_id( sanitize_text_field( wp_unslash( $_REQUEST['destination'] ) ) ) : '';
		$config = '' !== $id ? $this->plugin->destinations()->get( $id ) : null;
		$type   = $config ? $this->type( $config ) : null;

		if ( ! $config || ! $type ) {
			$this->back( 'error', __( 'That destination doesn\'t exist or doesn\'t use sign-in.', 'symelo-backups-and-migration' ) );
			return;
		}

		$url = $this->authorization_url( $config, $type );
		if ( is_wp_error( $url ) ) {
			$this->back( 'error', $url->get_error_message() );
			return;
		}

		// Allow this one redirect to the provider's sign-in host.
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * admin-post: disconnect a destination.
	 */
	public function handle_disconnect(): void {
		$this->authorize();
		check_admin_referer( self::ACTION_DISCONNECT );

		$id     = isset( $_REQUEST['destination'] ) ? self::clean_id( sanitize_text_field( wp_unslash( $_REQUEST['destination'] ) ) ) : '';
		$config = '' !== $id ? $this->plugin->destinations()->get( $id ) : null;
		$type   = $config ? $this->type( $config ) : null;

		if ( $config && $type ) {
			$this->disconnect( $config );
			/* translators: %s: service name, e.g. Google Drive */
			$this->back( 'success', sprintf( __( 'Disconnected from %s.', 'symelo-backups-and-migration' ), $type->provider() ) );
			return;
		}

		if ( '' !== $id ) {
			$this->forget( $id );
		}
		$this->back( 'success', __( 'Disconnected.', 'symelo-backups-and-migration' ) );
	}

	/**
	 * admin-post (not logged in): log in first, then come back here.
	 */
	public function handle_callback_logged_out(): void {
		auth_redirect();
	}

	/**
	 * admin-post: finish signing in, as the logged-in admin.
	 */
	public function handle_callback(): void {
		$this->authorize();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The OAuth state is this request's CSRF token: random, single-use, bound to the current user, verified below.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		$desc  = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';
		// phpcs:enable

		$key    = self::STATE_PREFIX . hash( 'sha256', $state );
		$record = '' !== $state ? get_transient( $key ) : false;
		if ( '' !== $state ) {
			delete_transient( $key );
		}

		if ( ! is_array( $record ) || get_current_user_id() !== (int) ( $record['user'] ?? 0 ) ) {
			$this->back( 'error', __( 'The sign-in link expired or was already used. Click "Connect" again.', 'symelo-backups-and-migration' ) );
			return;
		}

		$config = $this->plugin->destinations()->get( (string) ( $record['destination'] ?? '' ) );
		$type   = $config ? $this->type( $config ) : null;
		if ( ! $config || ! $type || $config->type() !== (string) ( $record['type'] ?? '' ) ) {
			$this->back( 'error', __( 'That destination no longer exists.', 'symelo-backups-and-migration' ) );
			return;
		}

		$provider = $type->provider();

		if ( '' !== $error ) {
			if ( 'access_denied' === $error ) {
				/* translators: %s: service name, e.g. Google Drive */
				$this->back( 'warning', sprintf( __( 'Sign-in was cancelled, so %s isn\'t connected.', 'symelo-backups-and-migration' ), $provider ) );
				return;
			}
			/* translators: 1: service name, 2: error message from the service */
			$this->back( 'error', sprintf( __( 'Signing in to %1$s didn\'t finish: %2$s', 'symelo-backups-and-migration' ), $provider, Redactor::clean( '' !== $desc ? $desc : $error, 300 ) ) . self::hint( $type, $error . ' ' . $desc ) );
			return;
		}

		if ( '' === $code ) {
			/* translators: %s: service name */
			$this->back( 'error', sprintf( __( '%s didn\'t return an authorization code. Click "Connect" again.', 'symelo-backups-and-migration' ), $provider ) );
			return;
		}

		$tokens = $this->token_request(
			$type,
			$config,
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => $this->redirect_uri(),
				'code_verifier' => (string) Crypto::decrypt( (string) ( $record['verifier'] ?? '' ) ),
			)
		);

		if ( is_wp_error( $tokens ) ) {
			$message = $tokens->get_error_message();
			if ( 'symelo_backups_oauth_reconnect' === $tokens->get_error_code() ) {
				$data    = $tokens->get_error_data();
				$detail  = is_array( $data ) ? (string) ( $data['description'] ?? '' ) : '';
				$message = trim(
					/* translators: %s: service name */
					sprintf( __( '%s didn\'t accept the sign-in code (it may have expired). Click "Connect" again.', 'symelo-backups-and-migration' ), $provider ) . ' ' . $detail
				);
			}
			$this->back( 'error', $message );
			return;
		}

		if ( empty( $tokens['refresh_token'] ) || ! is_string( $tokens['refresh_token'] ) ) {
			/* translators: %s: service name */
			$this->back( 'error', sprintf( __( '%s didn\'t send a refresh token, so backups would stop working within hours. Remove this app\'s access in your account\'s security settings, then click "Connect" again.', 'symelo-backups-and-migration' ), $provider ) );
			return;
		}

		$missing = self::missing_scopes( $type, $tokens );
		if ( $missing ) {
			/* translators: 1: service name, 2: list of permissions */
			$this->back( 'error', sprintf( __( '%1$s didn\'t grant every permission backups need (missing: %2$s). Check the app\'s permissions, click "Connect" again and allow access to files.', 'symelo-backups-and-migration' ), $provider, implode( ', ', $missing ) ) );
			return;
		}

		$account = Redactor::clean( $type->account( $config, $tokens ), 200 );
		$client  = trim( (string) $config->get( 'client_id' ) );
		$before  = $this->tokens->get( $config->id() );
		$this->tokens->set(
			$config->id(),
			array(
				'access_token'  => (string) $tokens['access_token'],
				'refresh_token' => $tokens['refresh_token'],
				'expires_at'    => time() + max( 60, (int) ( $tokens['expires_in'] ?? 3600 ) ),
				'scope'         => is_string( $tokens['scope'] ?? null ) ? $tokens['scope'] : '',
				'account'       => $account,
				'client'        => $client,
				'connected_at'  => time(),
				'refreshed_at'  => time(),
				'error'         => '',
			)
		);

		// Another account, or another app (which may only see its own files):
		// the backups listed so far aren't there. The same when it can't be told.
		if ( '' === $account || (string) ( $before['account'] ?? '' ) !== $account || (string) ( $before['client'] ?? '' ) !== $client ) {
			$this->plugin->backups()->destination_moved( $config->id() );
		}

		$this->back(
			'success',
			'' !== $account
				/* translators: 1: service name, 2: account email or name */
				? sprintf( __( 'Connected to %1$s as %2$s.', 'symelo-backups-and-migration' ), $provider, $account )
				/* translators: %s: service name */
				: sprintf( __( 'Connected to %s.', 'symelo-backups-and-migration' ), $provider )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------
	 */

	/**
	 * Provider sign-in URL with a fresh state and PKCE challenge.
	 *
	 * @param DestinationConfig         $config Config.
	 * @param OAuthDestinationInterface $type   Destination type.
	 * @return string|\WP_Error
	 */
	private function authorization_url( DestinationConfig $config, OAuthDestinationInterface $type ) {
		$provider  = $type->provider();
		$client_id = trim( (string) $config->get( 'client_id' ) );

		if ( '' === $client_id ) {
			/* translators: %s: service name */
			return new \WP_Error( 'symelo_backups_oauth', sprintf( __( 'Enter the client ID of your %s app and save the destination first.', 'symelo-backups-and-migration' ), $provider ) );
		}
		if ( $config->is_unreadable( 'client_secret' ) ) {
			return new \WP_Error( 'symelo_backups_oauth', __( 'The client secret can\'t be read anymore because the site\'s security keys changed. Enter it again and save the destination.', 'symelo-backups-and-migration' ) );
		}
		if ( $type->requires_secret() && '' === (string) $config->get( 'client_secret' ) ) {
			/* translators: %s: service name */
			return new \WP_Error( 'symelo_backups_oauth', sprintf( __( 'Enter the client secret of your %s app and save the destination first.', 'symelo-backups-and-migration' ), $provider ) );
		}

		$state    = Crypto::token( 32 );
		$verifier = Crypto::token( 48 );

		set_transient(
			self::STATE_PREFIX . hash( 'sha256', $state ),
			array(
				'user'        => get_current_user_id(),
				'destination' => $config->id(),
				'type'        => $config->type(),
				'verifier'    => Crypto::encrypt( $verifier ),
			),
			self::STATE_TTL
		);

		$params = array(
			'client_id'             => $client_id,
			'redirect_uri'          => $this->redirect_uri(),
			'response_type'         => 'code',
			'state'                 => $state,
			'code_challenge'        => self::challenge( $verifier ),
			'code_challenge_method' => 'S256',
		);
		if ( $type->scopes() ) {
			$params['scope'] = implode( ' ', $type->scopes() );
		}

		return $type->authorize_endpoint( $config ) . '?' . http_build_query( array_merge( $params, $type->authorize_params() ), '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * POST to the token endpoint.
	 *
	 * @param OAuthDestinationInterface $type   Destination type.
	 * @param DestinationConfig         $config Config.
	 * @param array<string, string>     $params Grant parameters.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function token_request( OAuthDestinationInterface $type, DestinationConfig $config, array $params ) {
		$provider = $type->provider();
		$secret   = (string) $config->get( 'client_secret' );

		Redactor::remember( $secret );
		Redactor::remember( (string) ( $params['refresh_token'] ?? '' ) );
		Redactor::remember( (string) ( $params['code'] ?? '' ) );

		$body = array( 'client_id' => trim( (string) $config->get( 'client_id' ) ) );
		if ( '' !== $secret ) {
			$body['client_secret'] = $secret;
		}

		$response = wp_remote_post(
			$type->token_endpoint( $config ),
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array( 'Accept' => 'application/json' ),
				'body'        => $body + $params,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'symelo_backups_oauth_http',
				/* translators: 1: service name, 2: error message */
				sprintf( __( 'Could not reach the %1$s sign-in service: %2$s', 'symelo-backups-and-migration' ), $provider, Redactor::clean( $response->get_error_message(), 300 ) ),
				array( 'retryable' => true )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $status >= 200 && $status < 300 && is_array( $data ) && ! empty( $data['access_token'] ) && is_string( $data['access_token'] ) ) {
			Redactor::remember( $data['access_token'] );
			Redactor::remember( is_string( $data['refresh_token'] ?? null ) ? $data['refresh_token'] : '' );
			return $data;
		}

		$error       = is_array( $data ) && is_string( $data['error'] ?? null ) ? $data['error'] : '';
		$description = is_array( $data ) && is_string( $data['error_description'] ?? null ) ? Redactor::clean( $data['error_description'], 300 ) : '';

		if ( in_array( $error, self::RECONNECT_ERRORS, true ) ) {
			return new \WP_Error(
				'symelo_backups_oauth_reconnect',
				/* translators: %s: service name, e.g. Google Drive */
				sprintf( __( 'Access to %1$s was revoked or has expired. Reconnect %1$s on the Destinations tab.', 'symelo-backups-and-migration' ), $provider ),
				array(
					'retryable'   => false,
					'description' => $description,
				)
			);
		}

		$hint = self::hint( $type, $error . ' ' . $description );

		if ( 'invalid_client' === $error || 'unauthorized_client' === $error ) {
			return new \WP_Error(
				'symelo_backups_oauth_client',
				/* translators: %s: service name */
				trim( sprintf( __( '%s didn\'t accept the client ID or client secret. Check both on the destination (client secrets can expire), save, and connect again.', 'symelo-backups-and-migration' ), $provider ) . ' ' . $description ) . $hint,
				array( 'retryable' => false )
			);
		}

		return new \WP_Error(
			'symelo_backups_oauth_error',
			/* translators: 1: service name, 2: error code, 3: description */
			trim( sprintf( __( 'The %1$s sign-in service refused the request (%2$s). %3$s', 'symelo-backups-and-migration' ), $provider, '' !== $error ? $error : 'HTTP ' . $status, $description ) ) . $hint,
			array( 'retryable' => 429 === $status || $status >= 500 )
		);
	}

	/**
	 * The destination type's advice for a sign-in error, with a leading
	 * space ('' when it has none). For example OneDrive explains
	 * AADSTS50194 and AADSTS90002 (wrong tenant).
	 *
	 * @param OAuthDestinationInterface $type Destination type.
	 * @param string                    $text Error code and description.
	 */
	private static function hint( OAuthDestinationInterface $type, string $text ): string {
		$hint = $type instanceof AbstractOAuthDestination ? $type->sign_in_hint( $text ) : '';
		return '' !== $hint ? ' ' . $hint : '';
	}

	/**
	 * Required scopes the provider reports as not granted.
	 *
	 * @param OAuthDestinationInterface $type   Destination type.
	 * @param array<string, mixed>      $tokens Token response.
	 * @return string[]
	 */
	private static function missing_scopes( OAuthDestinationInterface $type, array $tokens ): array {
		$scope = $tokens['scope'] ?? '';
		if ( ! is_string( $scope ) || '' === trim( $scope ) ) {
			return array();
		}

		$granted = array_map( array( self::class, 'normalize_scope' ), (array) preg_split( '/[\s,]+/', $scope, -1, PREG_SPLIT_NO_EMPTY ) );
		$missing = array();
		foreach ( $type->required_scopes() as $required ) {
			if ( ! in_array( self::normalize_scope( $required ), $granted, true ) ) {
				$missing[] = $required;
			}
		}
		return $missing;
	}

	/**
	 * Scope in comparable form (Microsoft may prefix Graph scopes with their resource).
	 *
	 * @param string $scope Scope.
	 */
	private static function normalize_scope( string $scope ): string {
		$scope = strtolower( trim( $scope ) );
		return 0 === strpos( $scope, 'https://graph.microsoft.com/' ) ? substr( $scope, strlen( 'https://graph.microsoft.com/' ) ) : $scope;
	}

	/**
	 * The OAuth destination type of a config.
	 *
	 * @param DestinationConfig $config Config.
	 */
	private function type( DestinationConfig $config ): ?OAuthDestinationInterface {
		$type = $this->plugin->registry()->get( $config->type() );
		return $type instanceof OAuthDestinationInterface ? $type : null;
	}

	/**
	 * admin-post.php URL for an action, with its nonce.
	 *
	 * @param string $action         Action.
	 * @param string $destination_id Destination ID.
	 */
	private function action_url( string $action, string $destination_id ): string {
		return add_query_arg(
			array(
				'action'      => $action,
				'destination' => rawurlencode( self::clean_id( $destination_id ) ),
				'_wpnonce'    => wp_create_nonce( $action ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Stop unless the current user may manage backups.
	 */
	private function authorize(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'symelo-backups-and-migration' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Queue a one-time message and go back to the Destinations tab.
	 *
	 * @param string $type    success, error, warning or info.
	 * @param string $message Plain-text message.
	 */
	private function back( string $type, string $message ): void {
		$key      = self::FLASH_PREFIX . get_current_user_id();
		$messages = get_transient( $key );
		$messages = is_array( $messages ) ? $messages : array();

		$messages[] = array(
			'type'    => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info',
			'message' => $message,
		);
		set_transient( $key, $messages, 5 * MINUTE_IN_SECONDS );

		wp_safe_redirect( admin_url( 'admin.php?page=symelo-backups&tab=destinations' ) );
		exit;
	}

	/**
	 * Destination ID with only safe characters.
	 *
	 * @param string $id Raw ID.
	 */
	private static function clean_id( string $id ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $id ), 0, 64 );
	}

	/**
	 * PKCE S256 code challenge.
	 *
	 * @param string $verifier Code verifier.
	 */
	private static function challenge( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE requires base64url.
	}
}
