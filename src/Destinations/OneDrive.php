<?php
/**
 * OneDrive and OneDrive for Business through Microsoft Graph with OAuth 2.0.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\OAuth\AbstractOAuthDestination;
use Symelo\Backups\OAuth\ApiException;
use Symelo\Backups\OAuth\Redactor;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Backups go to a folder path in the signed-in user's OneDrive
 * (/me/drive/root:/{path}), addressed by path.
 *
 * Sign-in: Microsoft identity platform (tenant: the app's Directory ID,
 * organizations, common or consumers, matching the app's supported account
 * types; no default), scopes Files.ReadWrite offline_access
 * User.Read; refresh tokens rotate and the new one is saved.
 * Uploads: createUploadSession (conflict behavior "replace"), then PUT byte
 * ranges of 10 MiB (a multiple of 320 KiB) to the pre-authenticated upload
 * URL, without the Authorization header. nextExpectedRanges says where to
 * continue; a GET on the upload URL returns it after an interruption, and a
 * 404 means the session expired. Downloads: the item's pre-authenticated
 * download URL (where /content redirects) with Range.
 *
 * @link https://learn.microsoft.com/en-us/graph/api/driveitem-createuploadsession?view=graph-rest-1.0
 * @link https://learn.microsoft.com/en-us/graph/api/driveitem-get-content?view=graph-rest-1.0
 * @link https://learn.microsoft.com/en-us/graph/api/driveitem-put-content?view=graph-rest-1.0
 * @link https://learn.microsoft.com/en-us/graph/api/driveitem-list-children?view=graph-rest-1.0
 * @link https://learn.microsoft.com/en-us/graph/api/driveitem-delete?view=graph-rest-1.0
 * @link https://learn.microsoft.com/en-us/graph/errors
 * @link https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-auth-code-flow
 */
final class OneDrive extends AbstractOAuthDestination {

	const GRAPH = 'https://graph.microsoft.com/v1.0';

	protected int $chunk_unit = 327680;
	protected int $chunk_size = 10485760;

	public function type(): string {
		return 'onedrive';
	}

	public function label(): string {
		return 'OneDrive / Microsoft 365';
	}

	public function provider(): string {
		return 'OneDrive';
	}

	public function description(): string {
		return __( 'Store backups in OneDrive or OneDrive for Business (Microsoft 365). You sign in with Microsoft; no password is stored.', 'symelo-backups-and-migration' );
	}

	protected function app_fields(): array {
		return array(
			self::field(
				'client_id',
				__( 'Application (client) ID', 'symelo-backups-and-migration' ),
				'text',
				array(
					'required' => true,
					'help'     => sprintf(
						/* translators: %s: redirect URI */
						__( 'Create your own app in the Microsoft Entra admin center (entra.microsoft.com) → App registrations → New registration. Choose who may sign in (for a personal OneDrive, include personal Microsoft accounts), and add this redirect URI with the platform "Web": %s. Then API permissions → Add a permission → Microsoft Graph → Delegated permissions: Files.ReadWrite, offline_access and User.Read.', 'symelo-backups-and-migration' ),
						$this->redirect_uri()
					) . $this->redirect_warning(),
				)
			),
			self::field(
				'client_secret',
				__( 'Client secret', 'symelo-backups-and-migration' ),
				'secret',
				array(
					'required' => true,
					'help'     => __( 'Certificates & secrets → New client secret. Copy the Value, not the Secret ID. Secrets expire (after 24 months at most): add a new one before then. Stored encrypted.', 'symelo-backups-and-migration' ),
				)
			),
			self::field(
				'tenant',
				__( 'Tenant', 'symelo-backups-and-migration' ),
				'text',
				array(
					'required'    => true,
					// No default: new apps are single-tenant, and "common" fails
					// for them (AADSTS50194), so the tenant is chosen on purpose.
					// Saved destinations keep their stored value.
					'default'     => '',
					'placeholder' => __( 'Directory (tenant) ID', 'symelo-backups-and-migration' ),
					'format'      => 'tenant',
					'help'        => __( 'Depends on the app\'s "Supported account types" (on its Authentication page). Single tenant, the default for new apps: the Directory (tenant) ID from the app\'s Overview page. Multiple Entra ID tenants (multitenant): organizations. Multitenant and personal Microsoft accounts: common. Personal Microsoft accounts only: consumers.', 'symelo-backups-and-migration' ),
				)
			),
		);
	}

	protected function folder_help(): string {
		return __( 'Folder in your OneDrive for the backups, e.g. SymeloBackups. Use / for subfolders. It is created when needed.', 'symelo-backups-and-migration' );
	}

	/*
	 * ------------------------------------------------------------------
	 * OAuth
	 * ------------------------------------------------------------------
	 */

	public function authorize_endpoint( DestinationConfig $config ): string {
		return 'https://login.microsoftonline.com/' . self::tenant( $config ) . '/oauth2/v2.0/authorize';
	}

	public function token_endpoint( DestinationConfig $config ): string {
		return 'https://login.microsoftonline.com/' . self::tenant( $config ) . '/oauth2/v2.0/token';
	}

	public function scopes(): array {
		return array( 'Files.ReadWrite', 'offline_access', 'User.Read' );
	}

	public function required_scopes(): array {
		return array( 'Files.ReadWrite' );
	}

	public function authorize_params(): array {
		return array( 'prompt' => 'select_account' );
	}

	public function requires_secret(): bool {
		return true;
	}

	/**
	 * Advice for Microsoft's tenant errors: a single-tenant app used with
	 * common, organizations or consumers (AADSTS50194), or a tenant that
	 * doesn't exist (AADSTS90002).
	 *
	 * @param string $message Error code and description from Microsoft.
	 */
	public function sign_in_hint( string $message ): string {
		if ( preg_match( '/\bAADSTS(?:50194|90002)\b/i', $message ) ) {
			return __( 'Microsoft needs this app\'s own tenant. Copy the Directory (tenant) ID from the app\'s Overview page in Microsoft Entra into the destination\'s Tenant field, save, and click "Connect" again.', 'symelo-backups-and-migration' );
		}
		return '';
	}

	/**
	 * Account email (mail, else userPrincipalName, else name) from GET /me.
	 *
	 * @param DestinationConfig    $config Config.
	 * @param array<string, mixed> $tokens Token response.
	 */
	public function account( DestinationConfig $config, array $tokens ): string {
		$response = $this->http( 'GET', self::GRAPH . '/me?$select=displayName,mail,userPrincipalName', array( 'Authorization' => 'Bearer ' . (string) ( $tokens['access_token'] ?? '' ) ) );
		if ( 200 !== $response['status'] || ! is_array( $response['json'] ) ) {
			return '';
		}

		foreach ( array( 'mail', 'userPrincipalName', 'displayName' ) as $key ) {
			if ( ! empty( $response['json'][ $key ] ) && is_string( $response['json'][ $key ] ) ) {
				return sanitize_text_field( $response['json'][ $key ] );
			}
		}
		return '';
	}

	/**
	 * Microsoft has no endpoint to revoke a single app's refresh token; the
	 * tokens are deleted here, and the user can remove the app's access in
	 * their account settings.
	 *
	 * @param DestinationConfig    $config Config.
	 * @param array<string, mixed> $tokens Stored tokens.
	 */
	public function revoke( DestinationConfig $config, array $tokens ): void {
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

		$segments = $this->remote_segments( $config, $remote_name );
		$size     = self::local_size( $local_file );
		$state    = $this->begin_upload( $state, $size );

		return $this->transfer(
			$state,
			$deadline,
			function ( array $state ) use ( $config, $local_file, $segments, $size ) {
				return $this->upload_step( $config, $local_file, $segments, $size, $state );
			}
		);
	}

	/**
	 * One request of an upload.
	 *
	 * @param DestinationConfig    $config     Config.
	 * @param string               $local_file Absolute path.
	 * @param string[]             $segments   Full remote path.
	 * @param int                  $size       File size.
	 * @param array<string, mixed> $state      State.
	 * @return array<string, mixed>
	 */
	private function upload_step( DestinationConfig $config, string $local_file, array $segments, int $size, array $state ): array {
		$session = empty( $state['session'] ) ? null : Crypto::decrypt( (string) $state['session'] );
		if ( null === $session || '' === $session ) {
			return $this->start_session( $config, $segments, $size, $state );
		}
		Redactor::remember( $session );

		$start  = (int) $state['bytes'];
		$length = min( (int) $state['chunk'], $size - $start );

		if ( ! empty( $state['check'] ) || $length <= 0 ) {
			// Ask which bytes OneDrive still expects.
			unset( $state['check'] );
			$response = $this->http( 'GET', $session );
			if ( 200 === $response['status'] && is_array( $response['json'] ) ) {
				$next = self::next_expected( $response['json'] );
				if ( null === $next ) {
					/* translators: %s: service name */
					throw new ApiException( esc_html( sprintf( __( '%s didn\'t say which part of the file it expects next.', 'symelo-backups-and-migration' ), $this->provider() ) ), 200, true );
				}
				$state['bytes'] = min( $size, $next );
				return $state;
			}
			return $this->session_gone( $config, $response, $state, $segments, $size );
		}

		// The upload URL is pre-authenticated: no Authorization header.
		$data     = self::read_chunk( $local_file, $start, $length );
		$started  = microtime( true );
		$response = $this->http(
			'PUT',
			$session,
			array(
				'Content-Type'  => 'application/octet-stream',
				'Content-Range' => sprintf( 'bytes %d-%d/%d', $start, $start + $length - 1, $size ),
			),
			$data,
			self::TRANSFER_TIMEOUT
		);
		unset( $data );

		$status = (int) $response['status'];
		if ( 200 === $status || 201 === $status ) {
			unset( $state['session'] );
			$state['bytes'] = $size;
			$state['done']  = true;
			return $state;
		}
		if ( 202 === $status ) {
			$next           = is_array( $response['json'] ) ? self::next_expected( $response['json'] ) : null;
			$state['bytes'] = null === $next ? $start + $length : min( $size, $next );
			return $this->adapt_chunk( $state, $length, microtime( true ) - $started );
		}
		if ( 416 === $status ) {
			// OneDrive already has this range: ask where to continue.
			$state['check'] = true;
			return $state;
		}
		return $this->session_gone( $config, $response, $state, $segments, $size );
	}

	/**
	 * Create an upload session (or upload an empty file directly), creating
	 * the folders when OneDrive reports them missing.
	 *
	 * @param DestinationConfig    $config   Config.
	 * @param string[]             $segments Full remote path.
	 * @param int                  $size     File size.
	 * @param array<string, mixed> $state    State.
	 * @return array<string, mixed>
	 */
	private function start_session( DestinationConfig $config, array $segments, int $size, array $state ): array {
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			if ( 0 === $size ) {
				// Upload sessions don't take empty files.
				$response = $this->api(
					$config,
					'PUT',
					self::item_url( $segments, 'content' ) . '?@microsoft.graph.conflictBehavior=replace',
					array(
						'Content-Type'   => 'text/plain',
						'Content-Length' => '0',
					),
					''
				);
				if ( 200 === $response['status'] || 201 === $response['status'] ) {
					$state['done']  = true;
					$state['bytes'] = 0;
					return $state;
				}
			} else {
				$response = $this->api(
					$config,
					'POST',
					self::item_url( $segments, 'createUploadSession' ),
					array( 'Content-Type' => 'application/json' ),
					(string) wp_json_encode( array( 'item' => array( '@microsoft.graph.conflictBehavior' => 'replace' ) ) )
				);
				$url      = is_array( $response['json'] ) ? (string) ( $response['json']['uploadUrl'] ?? '' ) : '';
				if ( 200 === $response['status'] && 0 === strpos( $url, 'https://' ) ) {
					Redactor::remember( $url );
					unset( $state['check'] );
					$state['session'] = Crypto::encrypt( $url );
					$state['bytes']   = 0;
					return $state;
				}
			}

			if ( 404 !== $response['status'] || $attempt > 0 ) {
				break;
			}
			$this->create_folders( $config, array_slice( $segments, 0, -1 ) );
		}

		$exception = $this->error( $response );
		throw $exception;
	}

	/**
	 * Handle an upload answer that isn't progress: a missing session means
	 * it expired (start over), unless the file is already complete.
	 *
	 * @param DestinationConfig    $config   Config.
	 * @param array<string, mixed> $response Response.
	 * @param array<string, mixed> $state    State.
	 * @param string[]             $segments Full remote path.
	 * @param int                  $size     File size.
	 * @return array<string, mixed>
	 */
	private function session_gone( DestinationConfig $config, array $response, array $state, array $segments, int $size ): array {
		if ( 404 !== $response['status'] && 410 !== $response['status'] ) {
			$exception = $this->error( $response );
			throw $exception;
		}

		if ( (int) $state['bytes'] > 0 ) {
			// The last chunk may have completed the file before the answer got lost.
			$item = $this->item( $config, $segments );
			if ( $item && (int) ( $item['size'] ?? -1 ) === $size && isset( $item['file'] ) ) {
				unset( $state['session'] );
				$state['bytes'] = $size;
				$state['done']  = true;
				return $state;
			}
		}
		return $this->restart( $state );
	}

	protected function download_start( DestinationConfig $config, array $segments, array $state, array &$context ): array {
		$item = $this->item( $config, $segments );
		if ( ! $item || ! isset( $item['file'] ) ) {
			$exception = $this->not_found( $segments );
			throw $exception;
		}
		$context['url'] = (string) ( $item['@microsoft.graph.downloadUrl'] ?? '' );
		$state['size']  = (int) ( $item['size'] ?? 0 );
		return $state;
	}

	protected function download_range( DestinationConfig $config, array $segments, array $state, int $start, int $end, array &$context ): string {
		if ( empty( $context['url'] ) ) {
			// Download URLs are short-lived, so each slice gets a fresh one.
			$item           = $this->item( $config, $segments );
			$context['url'] = $item ? (string) ( $item['@microsoft.graph.downloadUrl'] ?? '' ) : '';
			if ( ! $item ) {
				$exception = $this->not_found( $segments );
				throw $exception;
			}
		}

		$url = (string) $context['url'];
		if ( 0 !== strpos( $url, 'https://' ) ) {
			/* translators: %s: service name */
			throw new ApiException( esc_html( sprintf( __( '%s didn\'t provide a download link for the file.', 'symelo-backups-and-migration' ), $this->provider() ) ), 0, true );
		}
		Redactor::remember( $url );

		// Pre-authenticated URL: no Authorization header.
		$response = $this->http( 'GET', $url, array( 'Range' => sprintf( 'bytes=%d-%d', $start, $end ) ), null, self::TRANSFER_TIMEOUT, $end - $start + 65536 );
		if ( in_array( $response['status'], array( 401, 403, 404, 410 ), true ) ) {
			// The link expired: get a new one and try again.
			unset( $context['url'] );
			/* translators: %s: service name */
			throw new ApiException( esc_html( sprintf( __( 'The %s download link expired.', 'symelo-backups-and-migration' ), $this->provider() ) ), (int) $response['status'], true );
		}
		return $this->range_body( $response, $start, $end, (int) $state['size'] );
	}

	/*
	 * ------------------------------------------------------------------
	 * List and delete
	 * ------------------------------------------------------------------
	 */

	/**
	 * Files under a relative prefix (children listed folder by folder).
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix.
	 * @return array<int, array{name: string, size: int, modified: int}>|\WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix ) {
		try {
			list( $dir, $dir_path, $prefix ) = self::split_prefix( $prefix );

			$base   = array_merge( $this->base_segments( $config ), $dir );
			$queue  = array( array( $dir_path, self::children_url( $base ) ) );
			$files  = array();
			$budget = 5000;

			while ( $queue && $budget > 0 ) {
				list( $path, $url ) = array_shift( $queue );

				while ( '' !== $url && $budget-- > 0 ) {
					$response = $this->api( $config, 'GET', $url );
					if ( 404 === $response['status'] ) {
						// The folder doesn't exist (yet), or was removed meanwhile.
						break;
					}
					if ( 200 !== $response['status'] || ! is_array( $response['json'] ) ) {
						$exception = $this->error( $response );
						throw $exception;
					}

					foreach ( (array) ( $response['json']['value'] ?? array() ) as $child ) {
						if ( ! is_array( $child ) || ! isset( $child['name'] ) ) {
							continue;
						}
						$name = $path . (string) $child['name'];
						if ( isset( $child['folder'] ) ) {
							// Only descend where names matching the prefix can be.
							$sub = $name . '/';
							if ( '' === $prefix || 0 === strpos( $sub, $prefix ) || 0 === strpos( $prefix, $sub ) ) {
								$queue[] = array( $sub, self::children_url( array_merge( $base, explode( '/', substr( $name, strlen( $dir_path ) ) ) ) ) );
							}
						} elseif ( isset( $child['file'] ) && ( '' === $prefix || 0 === strpos( $name, $prefix ) ) ) {
							$modified = strtotime( (string) ( $child['lastModifiedDateTime'] ?? '' ) );
							$files[]  = array(
								'name'     => $name,
								'size'     => (int) ( $child['size'] ?? 0 ),
								'modified' => false === $modified ? 0 : $modified,
							);
						}
					}

					// Follow paging links only to Graph itself (they carry no token, but the request will).
					$next = (string) ( $response['json']['@odata.nextLink'] ?? '' );
					$url  = 0 === strpos( $next, self::GRAPH . '/' ) ? $next : '';
				}
			}
			return $files;
		} catch ( ApiException $e ) {
			return new \WP_Error( 'symelo_backups_onedrive', Message::of( $e ) );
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
			$response = $this->api( $config, 'DELETE', self::item_url( $segments ) );
			if ( ! in_array( $response['status'], array( 200, 204, 404 ), true ) ) {
				$exception = $this->error( $response );
				throw $exception;
			}

			// Remove the backup's folder once it's empty (never the configured folder).
			if ( false !== strpos( trim( $remote_name, '/' ), '/' ) ) {
				$this->remove_if_empty( $config, array_slice( $segments, 0, -1 ) );
			}
			return true;
		} catch ( ApiException $e ) {
			return new \WP_Error( 'symelo_backups_onedrive', Message::of( $e ) );
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Graph helpers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Metadata of the item at a path, or null when there is none.
	 *
	 * @param DestinationConfig $config   Config.
	 * @param string[]          $segments Full path.
	 * @return array<string, mixed>|null
	 */
	private function item( DestinationConfig $config, array $segments ): ?array {
		$response = $this->api( $config, 'GET', self::item_url( $segments ) );
		if ( 404 === $response['status'] ) {
			return null;
		}
		if ( 200 !== $response['status'] || ! is_array( $response['json'] ) ) {
			$exception = $this->error( $response );
			throw $exception;
		}
		return $response['json'];
	}

	/**
	 * Create each folder of a path that doesn't exist yet.
	 *
	 * @param DestinationConfig $config   Config.
	 * @param string[]          $segments Folder path.
	 */
	private function create_folders( DestinationConfig $config, array $segments ): void {
		$count = count( $segments );
		for ( $i = 0; $i < $count; $i++ ) {
			$parent   = array_slice( $segments, 0, $i );
			$url      = $parent ? self::item_url( $parent, 'children' ) : self::GRAPH . '/me/drive/root/children';
			$response = $this->api(
				$config,
				'POST',
				$url,
				array( 'Content-Type' => 'application/json' ),
				(string) wp_json_encode(
					array(
						'name'   => $segments[ $i ],
						'folder' => new \stdClass(),
						'@microsoft.graph.conflictBehavior' => 'fail',
					)
				)
			);
			// 409: the folder exists already.
			if ( ! in_array( $response['status'], array( 200, 201, 409 ), true ) ) {
				$exception = $this->error( $response );
				throw $exception;
			}
		}
	}

	/**
	 * Delete a folder when it has no children left. Best effort.
	 *
	 * @param DestinationConfig $config   Config.
	 * @param string[]          $segments Folder path.
	 */
	private function remove_if_empty( DestinationConfig $config, array $segments ): void {
		try {
			$item = $this->item( $config, $segments );
			if ( $item && isset( $item['folder'] ) && 0 === (int) ( $item['folder']['childCount'] ?? -1 ) ) {
				$this->api( $config, 'DELETE', self::item_url( $segments ) );
			}
		} catch ( ApiException $e ) {
			// The folder stays; that's harmless.
			unset( $e );
		}
	}

	/**
	 * URL of an item addressed by path, e.g. /me/drive/root:/a/b.txt:/content.
	 *
	 * @param string[] $segments Path segments.
	 * @param string   $action   Optional action after the path.
	 */
	private static function item_url( array $segments, string $action = '' ): string {
		$url = self::GRAPH . '/me/drive/root:/' . implode( '/', array_map( 'rawurlencode', $segments ) );
		return '' !== $action ? $url . ':/' . $action : $url;
	}

	/**
	 * First page URL of a folder's children.
	 *
	 * @param string[] $segments Folder path.
	 */
	private static function children_url( array $segments ): string {
		return self::item_url( $segments, 'children' ) . '?$select=name,size,lastModifiedDateTime,file,folder&$top=200';
	}

	/**
	 * Start of the first range in nextExpectedRanges ("26-" or "26-100").
	 *
	 * @param array<string, mixed> $json Upload session status.
	 */
	private static function next_expected( array $json ): ?int {
		$ranges = (array) ( $json['nextExpectedRanges'] ?? array() );
		$first  = isset( $ranges[0] ) ? (string) $ranges[0] : '';
		return preg_match( '/^(\d+)-/', $first, $match ) ? (int) $match[1] : null;
	}

	/**
	 * Tenant path segment (letters, digits, dots and dashes only).
	 *
	 * @param DestinationConfig $config Config.
	 */
	private static function tenant( DestinationConfig $config ): string {
		$tenant = strtolower( (string) preg_replace( '/[^A-Za-z0-9.\-]/', '', (string) $config->get( 'tenant', 'common' ) ) );
		return '' !== $tenant ? $tenant : 'common';
	}

	/**
	 * Graph errors: error.code and error.message, with advice.
	 *
	 * @param array<string, mixed> $response Response.
	 */
	protected function error( array $response ): ApiException {
		$status = (int) $response['status'];
		$json   = is_array( $response['json'] ) ? $response['json'] : array();
		$code   = is_string( $json['error']['code'] ?? null ) ? $json['error']['code'] : '';
		$detail = is_string( $json['error']['message'] ?? null ) ? $json['error']['message'] : wp_strip_all_tags( substr( (string) $response['body'], 0, 300 ) );

		if ( 0 === $status ) {
			return $this->generic_error( $response, '' );
		}
		if ( 507 === $status || in_array( $code, array( 'quotaLimitReached', 'insufficientStorage' ), true ) ) {
			return $this->exception( $response, __( 'Your OneDrive is full. Free up space or buy more storage, then run the backup again.', 'symelo-backups-and-migration' ), false );
		}
		if ( in_array( $status, array( 429, 503, 509 ), true ) || in_array( $code, array( 'activityLimitReached', 'serviceNotAvailable' ), true ) ) {
			return $this->exception( $response, __( 'OneDrive is limiting requests right now.', 'symelo-backups-and-migration' ), true );
		}
		if ( 423 === $status || 'resourceLocked' === $code ) {
			return $this->exception( $response, __( 'The file is locked on OneDrive right now.', 'symelo-backups-and-migration' ), true );
		}
		if ( 'ResourceNotFound' === $code || false !== stripos( $detail, 'mysite' ) || false !== stripos( $detail, 'SPO license' ) ) {
			return $this->exception( $response, __( 'This Microsoft account has no OneDrive yet. Open OneDrive in a browser once with this account (work accounts need a license that includes OneDrive), then try again.', 'symelo-backups-and-migration' ), false );
		}
		if ( 403 === $status ) {
			/* translators: %s: error message from Microsoft */
			return $this->exception( $response, sprintf( __( 'OneDrive refused access: %s Check that the app has the Files.ReadWrite permission, then reconnect OneDrive.', 'symelo-backups-and-migration' ), $detail ), false );
		}

		return $this->generic_error( $response, '' !== $code ? $code . ': ' . $detail : $detail );
	}
}
