<?php
/**
 * Dropbox through the Dropbox API v2 with OAuth 2.0.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\OAuth\AbstractOAuthDestination;
use Symelo\Backups\OAuth\ApiException;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Works with "App folder" apps (paths start in Apps/{app name}) and "Full
 * Dropbox" apps (paths start at the root); the plugin's paths are the same
 * for both.
 *
 * Sign-in: authorization code + PKCE with token_access_type=offline, so a
 * long-lived refresh token is issued. The app secret is optional with PKCE.
 * Uploads: upload_session/start (empty), append_v2 in chunks of 8 MiB with
 * the offset kept in the state, then finish with an empty body (mode
 * overwrite). A session lasts 48 hours. An incorrect_offset error carries
 * the offset Dropbox has, which is where the upload continues. Downloads:
 * files/download with Range.
 *
 * @link https://docs.dropboxapi.com/dropbox-api/docs/oauth
 * @link https://www.dropbox.com/developers/documentation/http/documentation
 * @link https://github.com/dropbox/dropbox-api-spec/blob/master/files.stone
 * @link https://github.com/dropbox/dropbox-api-spec/blob/master/auth.stone
 */
final class Dropbox extends AbstractOAuthDestination {

	const API     = 'https://api.dropboxapi.com/2';
	const CONTENT = 'https://content.dropboxapi.com/2';

	protected int $chunk_unit = 1048576;
	protected int $chunk_size = 8388608;

	public function type(): string {
		return 'dropbox';
	}

	public function label(): string {
		return 'Dropbox';
	}

	public function provider(): string {
		return 'Dropbox';
	}

	public function description(): string {
		return __( 'Store backups in Dropbox, in an app folder or anywhere in your Dropbox. You sign in with Dropbox; no password is stored.', 'symelo-backups-and-migration' );
	}

	protected function app_fields(): array {
		return array(
			self::field(
				'client_id',
				__( 'App key', 'symelo-backups-and-migration' ),
				'text',
				array(
					'required' => true,
					'help'     => sprintf(
						/* translators: %s: redirect URI */
						__( 'Create your own Dropbox app at dropbox.com/developers/apps → Create app → "Scoped access", then "App folder" (backups go to Apps/<app name>) or "Full Dropbox". On the Permissions tab, turn on files.metadata.read, files.content.write and files.content.read and click Submit. On the Settings tab, add this redirect URI: %s, then copy the App key.', 'symelo-backups-and-migration' ),
						$this->redirect_uri()
					) . $this->redirect_warning(),
				)
			),
			self::field(
				'client_secret',
				__( 'App secret', 'symelo-backups-and-migration' ),
				'secret',
				array(
					'help' => __( 'Optional: sign-in uses PKCE, which doesn\'t need the app secret. If you enter it, it\'s stored encrypted.', 'symelo-backups-and-migration' ),
				)
			),
		);
	}

	protected function folder_help(): string {
		return __( 'Folder in your Dropbox for the backups, e.g. SymeloBackups. Use / for subfolders. With an "App folder" app it\'s inside Apps/<app name>/.', 'symelo-backups-and-migration' );
	}

	/*
	 * ------------------------------------------------------------------
	 * OAuth
	 * ------------------------------------------------------------------
	 */

	public function authorize_endpoint( DestinationConfig $config ): string {
		return 'https://www.dropbox.com/oauth2/authorize';
	}

	public function token_endpoint( DestinationConfig $config ): string {
		return 'https://api.dropboxapi.com/oauth2/token';
	}

	/**
	 * No scope parameter: the token gets the permissions set on the app's
	 * Permissions tab, and required_scopes() checks the ones backups need.
	 */
	public function scopes(): array {
		return array();
	}

	public function required_scopes(): array {
		return array( 'files.metadata.read', 'files.content.write', 'files.content.read' );
	}

	public function authorize_params(): array {
		return array( 'token_access_type' => 'offline' );
	}

	public function requires_secret(): bool {
		return false;
	}

	/**
	 * Account email (or name) from users/get_current_account.
	 *
	 * @param DestinationConfig    $config Config.
	 * @param array<string, mixed> $tokens Token response.
	 */
	public function account( DestinationConfig $config, array $tokens ): string {
		$response = $this->http(
			'POST',
			self::API . '/users/get_current_account',
			array(
				'Authorization' => 'Bearer ' . (string) ( $tokens['access_token'] ?? '' ),
				'Content-Type'  => 'application/json',
			),
			'null'
		);
		if ( 200 !== $response['status'] || ! is_array( $response['json'] ) ) {
			return '';
		}

		$email = (string) ( $response['json']['email'] ?? '' );
		return '' !== $email ? sanitize_email( $email ) : sanitize_text_field( (string) ( $response['json']['name']['display_name'] ?? '' ) );
	}

	/**
	 * Revoke the token (and with it the refresh token) at Dropbox.
	 *
	 * @param DestinationConfig    $config Config.
	 * @param array<string, mixed> $tokens Stored tokens with a fresh access token.
	 */
	public function revoke( DestinationConfig $config, array $tokens ): void {
		if ( empty( $tokens['access_token'] ) ) {
			return;
		}
		$this->http(
			'POST',
			self::API . '/auth/token/revoke',
			array(
				'Authorization' => 'Bearer ' . (string) $tokens['access_token'],
				'Content-Type'  => 'application/json',
			),
			'null',
			10
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Transfers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Upload (part of) a file through an upload session.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $local_file  Absolute path.
	 * @param string               $remote_name Relative remote name.
	 * @param array<string, mixed> $state       State from the previous call ([] at first).
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws ApiException On a failure that retrying won't fix.
	 */
	public function upload( DestinationConfig $config, string $local_file, string $remote_name, array $state, float $deadline ): array {
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}

		$path  = self::path( $this->remote_segments( $config, $remote_name ) );
		$size  = self::local_size( $local_file );
		$state = $this->begin_upload( $state, $size );

		return $this->transfer(
			$state,
			$deadline,
			function ( array $state ) use ( $config, $local_file, $path, $size ) {
				return $this->upload_step( $config, $local_file, $path, $size, $state );
			}
		);
	}

	/**
	 * One request of an upload.
	 *
	 * @param DestinationConfig    $config     Config.
	 * @param string               $local_file Absolute path.
	 * @param string               $path       Dropbox path.
	 * @param int                  $size       File size.
	 * @param array<string, mixed> $state      State.
	 * @return array<string, mixed>
	 */
	private function upload_step( DestinationConfig $config, string $local_file, string $path, int $size, array $state ): array {
		// Dropbox reports the right offset itself, so no status check is needed.
		unset( $state['check'] );

		if ( empty( $state['session'] ) ) {
			$response = $this->content( $config, '/files/upload_session/start', array( 'close' => false ), '' );
			if ( 200 !== $response['status'] || empty( $response['json']['session_id'] ) ) {
				$exception = $this->error( $response );
				throw $exception;
			}
			$state['session'] = (string) $response['json']['session_id'];
			$state['bytes']   = 0;
			return $state;
		}

		$cursor = array(
			'session_id' => (string) $state['session'],
			'offset'     => (int) $state['bytes'],
		);

		if ( (int) $state['bytes'] < $size ) {
			$length   = min( (int) $state['chunk'], $size - (int) $state['bytes'] );
			$data     = self::read_chunk( $local_file, (int) $state['bytes'], $length );
			$started  = microtime( true );
			$response = $this->content(
				$config,
				'/files/upload_session/append_v2',
				array(
					'cursor' => $cursor,
					'close'  => false,
				),
				$data
			);
			unset( $data );

			if ( 200 === $response['status'] ) {
				$state['bytes'] = (int) $state['bytes'] + $length;
				return $this->adapt_chunk( $state, $length, microtime( true ) - $started );
			}
			return $this->session_error( $config, $response, $state, $path, $size );
		}

		// Everything is appended: commit the file.
		$response = $this->content(
			$config,
			'/files/upload_session/finish',
			array(
				'cursor' => $cursor,
				'commit' => array(
					'path'       => $path,
					'mode'       => 'overwrite',
					'autorename' => false,
					'mute'       => true,
				),
			),
			''
		);

		if ( 200 === $response['status'] ) {
			unset( $state['session'] );
			$state['done'] = true;
			return $state;
		}
		return $this->session_error( $config, $response, $state, $path, $size );
	}

	/**
	 * Recover from an upload session error where possible.
	 *
	 * @param DestinationConfig    $config   Config.
	 * @param array<string, mixed> $response Response.
	 * @param array<string, mixed> $state    State.
	 * @param string               $path     Dropbox path.
	 * @param int                  $size     File size.
	 * @return array<string, mixed>
	 */
	private function session_error( DestinationConfig $config, array $response, array $state, string $path, int $size ): array {
		if ( 409 !== $response['status'] || ! is_array( $response['json'] ) ) {
			$exception = $this->error( $response );
			throw $exception;
		}

		$error = (array) ( $response['json']['error'] ?? array() );

		// A request arrived but its answer got lost: continue where Dropbox is.
		$offset = self::find_tag( $error, 'incorrect_offset' );
		if ( $offset && isset( $offset['correct_offset'] ) ) {
			$correct = (int) $offset['correct_offset'];
			if ( $correct >= 0 && $correct <= $size ) {
				$state['bytes'] = $correct;
				return $state;
			}
			return $this->restart( $state );
		}

		// The session expired (48 hours) or was already committed.
		if ( self::find_tag( $error, 'not_found' ) || self::find_tag( $error, 'closed' ) ) {
			if ( (int) $state['bytes'] >= $size && $this->remote_size( $config, $path ) === $size ) {
				// The finish went through; only its answer was lost.
				unset( $state['session'] );
				$state['done'] = true;
				return $state;
			}
			return $this->restart( $state );
		}

		$exception = $this->error( $response );
		throw $exception;
	}

	protected function download_start( DestinationConfig $config, array $segments, array $state, array &$context ): array {
		$size = $this->remote_size( $config, self::path( $segments ) );
		if ( null === $size ) {
			$exception = $this->not_found( $segments );
			throw $exception;
		}
		$state['size'] = $size;
		return $state;
	}

	protected function download_range( DestinationConfig $config, array $segments, array $state, int $start, int $end, array &$context ): string {
		$response = $this->api(
			$config,
			'POST',
			self::CONTENT . '/files/download',
			array(
				'Dropbox-API-Arg' => self::arg( array( 'path' => self::path( $segments ) ) ),
				'Range'           => sprintf( 'bytes=%d-%d', $start, $end ),
				// Download endpoints take no body and want no Content-Type.
				'Content-Type'    => '',
			),
			'',
			self::TRANSFER_TIMEOUT,
			$end - $start + 65536
		);
		if ( 409 === $response['status'] && false !== strpos( (string) ( $response['json']['error_summary'] ?? '' ), 'not_found' ) ) {
			$exception = $this->not_found( $segments );
			throw $exception;
		}
		return $this->range_body( $response, $start, $end, (int) $state['size'] );
	}

	/*
	 * ------------------------------------------------------------------
	 * List and delete
	 * ------------------------------------------------------------------
	 */

	/**
	 * Files under a relative prefix (list_folder recursive, then continue).
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix.
	 * @return array<int, array{name: string, size: int, modified: int}>|\WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix ) {
		try {
			list( $dir, $dir_path, $prefix ) = self::split_prefix( $prefix );

			$base     = self::path( array_merge( $this->base_segments( $config ), $dir ) );
			$response = $this->rpc(
				$config,
				'/files/list_folder',
				array(
					'path'            => $base,
					'recursive'       => true,
					'limit'           => 2000,
					'include_deleted' => false,
				)
			);
			if ( 409 === $response['status'] && false !== strpos( (string) ( $response['json']['error_summary'] ?? '' ), 'not_found' ) ) {
				return array();
			}

			$files = array();
			$depth = substr_count( $base, '/' );
			for ( $page = 0; $page < 1000; $page++ ) {
				if ( 200 !== $response['status'] || ! is_array( $response['json'] ) ) {
					$exception = $this->error( $response );
					throw $exception;
				}

				foreach ( (array) ( $response['json']['entries'] ?? array() ) as $entry ) {
					if ( ! is_array( $entry ) || 'file' !== ( $entry['.tag'] ?? '' ) ) {
						continue;
					}
					// Every entry is below the listed folder: drop its segments
					// (Dropbox paths are case-insensitive, so compare by depth).
					$parts = explode( '/', ltrim( (string) ( $entry['path_display'] ?? $entry['path_lower'] ?? '' ), '/' ) );
					if ( count( $parts ) <= $depth ) {
						continue;
					}
					$name = $dir_path . implode( '/', array_slice( $parts, $depth ) );
					if ( '' === $prefix || 0 === strpos( $name, $prefix ) ) {
						$modified = strtotime( (string) ( $entry['server_modified'] ?? '' ) );
						$files[]  = array(
							'name'     => $name,
							'size'     => (int) ( $entry['size'] ?? 0 ),
							'modified' => false === $modified ? 0 : $modified,
						);
					}
				}

				if ( empty( $response['json']['has_more'] ) || empty( $response['json']['cursor'] ) ) {
					break;
				}
				$response = $this->rpc( $config, '/files/list_folder/continue', array( 'cursor' => (string) $response['json']['cursor'] ) );
			}
			return $files;
		} catch ( ApiException $e ) {
			return new \WP_Error( 'symelo_backups_dropbox', Message::of( $e ) );
		}
	}

	/**
	 * Delete a remote file (missing files count as deleted), then its folder
	 * if that is now empty.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative remote name.
	 * @return true|\WP_Error
	 */
	public function delete( DestinationConfig $config, string $remote_name ) {
		try {
			$segments = $this->remote_segments( $config, $remote_name );
			$response = $this->rpc( $config, '/files/delete_v2', array( 'path' => self::path( $segments ) ) );
			if ( 200 !== $response['status'] && ! ( 409 === $response['status'] && false !== strpos( (string) ( $response['json']['error_summary'] ?? '' ), 'not_found' ) ) ) {
				$exception = $this->error( $response );
				throw $exception;
			}

			// Remove the backup's folder once it's empty (never the configured folder).
			if ( false !== strpos( trim( $remote_name, '/' ), '/' ) ) {
				$this->remove_if_empty( $config, self::path( array_slice( $segments, 0, -1 ) ) );
			}
			return true;
		} catch ( ApiException $e ) {
			return new \WP_Error( 'symelo_backups_dropbox', Message::of( $e ) );
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Dropbox helpers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Size of a remote file, or null when there is no file at the path.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $path   Dropbox path.
	 */
	private function remote_size( DestinationConfig $config, string $path ): ?int {
		$response = $this->rpc( $config, '/files/get_metadata', array( 'path' => $path ) );
		if ( 409 === $response['status'] && false !== strpos( (string) ( $response['json']['error_summary'] ?? '' ), 'not_found' ) ) {
			return null;
		}
		if ( 200 !== $response['status'] || ! is_array( $response['json'] ) ) {
			$exception = $this->error( $response );
			throw $exception;
		}
		return 'file' === ( $response['json']['.tag'] ?? '' ) ? (int) ( $response['json']['size'] ?? 0 ) : null;
	}

	/**
	 * Delete a folder when it has no entries left. Best effort.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $path   Dropbox path of the folder.
	 */
	private function remove_if_empty( DestinationConfig $config, string $path ): void {
		try {
			$response = $this->rpc(
				$config,
				'/files/list_folder',
				array(
					'path'  => $path,
					'limit' => 1,
				)
			);
			if ( 200 === $response['status'] && is_array( $response['json'] ) && empty( $response['json']['entries'] ) && empty( $response['json']['has_more'] ) ) {
				$this->rpc( $config, '/files/delete_v2', array( 'path' => $path ) );
			}
		} catch ( ApiException $e ) {
			// The folder stays; that's harmless.
			unset( $e );
		}
	}

	/**
	 * Call an RPC endpoint (JSON in, JSON out).
	 *
	 * @param DestinationConfig    $config   Config.
	 * @param string               $endpoint Endpoint, e.g. "/files/list_folder".
	 * @param array<string, mixed> $args     Arguments.
	 * @return array<string, mixed> Response.
	 */
	private function rpc( DestinationConfig $config, string $endpoint, array $args ): array {
		return $this->api( $config, 'POST', self::API . $endpoint, array( 'Content-Type' => 'application/json' ), (string) wp_json_encode( $args ) );
	}

	/**
	 * Call a content-upload endpoint (arguments in the Dropbox-API-Arg header).
	 *
	 * @param DestinationConfig    $config   Config.
	 * @param string               $endpoint Endpoint.
	 * @param array<string, mixed> $args     Arguments.
	 * @param string               $data     Bytes to upload.
	 * @return array<string, mixed> Response.
	 */
	private function content( DestinationConfig $config, string $endpoint, array $args, string $data ): array {
		return $this->api(
			$config,
			'POST',
			self::CONTENT . $endpoint,
			array(
				'Content-Type'    => 'application/octet-stream',
				'Dropbox-API-Arg' => self::arg( $args ),
			),
			$data,
			self::TRANSFER_TIMEOUT
		);
	}

	/**
	 * JSON for the Dropbox-API-Arg header: HTTP headers must be ASCII, so
	 * every non-ASCII character (and DEL) is escaped as \uXXXX.
	 *
	 * @param array<string, mixed> $args Arguments.
	 */
	private static function arg( array $args ): string {
		return str_replace( "\x7f", '\u007f', (string) wp_json_encode( $args ) );
	}

	/**
	 * Dropbox path ("/a/b/c") from segments.
	 *
	 * @param string[] $segments Segments.
	 */
	private static function path( array $segments ): string {
		return '/' . implode( '/', $segments );
	}

	/**
	 * The first union value tagged $tag in an error (searched recursively,
	 * since finish nests lookup errors in lookup_failed).
	 *
	 * @param array<string, mixed> $error Error object.
	 * @param string               $tag   Tag, e.g. "incorrect_offset".
	 * @param int                  $depth Recursion depth.
	 * @return array<string, mixed>|null
	 */
	private static function find_tag( array $error, string $tag, int $depth = 0 ): ?array {
		if ( ( $error['.tag'] ?? '' ) === $tag ) {
			return $error;
		}
		if ( $depth < 4 ) {
			foreach ( $error as $value ) {
				if ( is_array( $value ) ) {
					$found = self::find_tag( $value, $tag, $depth + 1 );
					if ( null !== $found ) {
						return $found;
					}
				}
			}
		}
		return null;
	}

	/**
	 * Dropbox errors: error_summary (409), the error tag (401), or plain
	 * text (400), with advice.
	 *
	 * @param array<string, mixed> $response Response.
	 */
	protected function error( array $response ): ApiException {
		$status  = (int) $response['status'];
		$json    = is_array( $response['json'] ) ? $response['json'] : array();
		$summary = is_string( $json['error_summary'] ?? null ) ? $json['error_summary'] : '';
		$error   = is_array( $json['error'] ?? null ) ? $json['error'] : array();
		$detail  = '' !== $summary ? $summary : wp_strip_all_tags( substr( (string) $response['body'], 0, 300 ) );

		if ( 401 === $status ) {
			$scope = self::find_tag( $error, 'missing_scope' );
			if ( $scope ) {
				return $this->exception(
					$response,
					sprintf(
						/* translators: %s: Dropbox permission, e.g. files.content.write */
						__( 'Your Dropbox app is missing the "%s" permission. Turn it on in the app\'s Permissions tab in the Dropbox App Console, click Submit, then reconnect Dropbox on the Destinations tab.', 'symelo-backups-and-migration' ),
						(string) ( $scope['required_scope'] ?? '' )
					),
					false
				);
			}
			return $this->generic_error( $response, $detail );
		}

		if ( 409 === $status ) {
			if ( false !== strpos( $summary, 'insufficient_space' ) ) {
				return $this->exception( $response, __( 'Your Dropbox is full. Free up space or upgrade your plan, then run the backup again.', 'symelo-backups-and-migration' ), false );
			}
			if ( false !== strpos( $summary, 'too_many_write_operations' ) ) {
				return $this->exception( $response, __( 'Dropbox is busy with other changes in your account right now.', 'symelo-backups-and-migration' ), true );
			}
			if ( false !== strpos( $summary, 'no_write_permission' ) ) {
				return $this->exception( $response, __( 'The app may not write to this Dropbox folder. Choose another folder.', 'symelo-backups-and-migration' ), false );
			}
			if ( false !== strpos( $summary, 'disallowed_name' ) || false !== strpos( $summary, 'malformed_path' ) ) {
				return $this->exception( $response, __( 'Dropbox doesn\'t allow this folder or file name. Choose another folder.', 'symelo-backups-and-migration' ), false );
			}
			/* translators: %s: error summary from Dropbox */
			return $this->exception( $response, sprintf( __( 'Dropbox refused the request: %s', 'symelo-backups-and-migration' ), $detail ), false );
		}

		if ( 400 === $status ) {
			/* translators: %s: error message from Dropbox */
			return $this->exception( $response, sprintf( __( 'Dropbox rejected the request: %s', 'symelo-backups-and-migration' ), $detail ), false );
		}

		if ( 403 === $status ) {
			/* translators: %s: error summary from Dropbox */
			return $this->exception( $response, sprintf( __( 'Dropbox refused access: %s', 'symelo-backups-and-migration' ), $detail ), false );
		}

		return $this->generic_error( $response, $detail );
	}
}
