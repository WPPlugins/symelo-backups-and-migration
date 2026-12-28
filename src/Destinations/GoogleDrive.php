<?php
/**
 * Google Drive through the Drive API v3 with OAuth 2.0.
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
 * Backups go to a folder path in the user's Drive, created on demand.
 *
 * Scope drive.file (only files and folders the app created; non-sensitive,
 * so Google doesn't require app verification) plus openid/email for the
 * account name. Uploads use resumable sessions in chunks of 8 MiB (a multiple
 * of 256 KiB); a session URI lasts a week and its status is checked with an
 * empty PUT ("bytes *\/size", answered by 308 + Range). An existing file with
 * the same name is updated (PATCH) instead of duplicated. Downloads use
 * alt=media with Range.
 *
 * @link https://developers.google.com/workspace/drive/api/guides/manage-uploads
 * @link https://developers.google.com/workspace/drive/api/reference/rest/v3/files/update
 * @link https://developers.google.com/workspace/drive/api/reference/rest/v3/files/list
 * @link https://developers.google.com/workspace/drive/api/guides/search-files
 * @link https://developers.google.com/workspace/drive/api/guides/manage-downloads
 * @link https://developers.google.com/workspace/drive/api/guides/handle-errors
 * @link https://developers.google.com/identity/protocols/oauth2/web-server
 */
final class GoogleDrive extends AbstractOAuthDestination {

	const API         = 'https://www.googleapis.com/drive/v3';
	const UPLOAD      = 'https://www.googleapis.com/upload/drive/v3';
	const SCOPE       = 'https://www.googleapis.com/auth/drive.file';
	const FOLDER_MIME = 'application/vnd.google-apps.folder';

	protected int $chunk_unit = 262144;
	protected int $chunk_size = 8388608;

	/**
	 * Folder IDs found in this request: destination ID => path => folder ID.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $folders = array();

	public function type(): string {
		return 'gdrive';
	}

	public function label(): string {
		return 'Google Drive';
	}

	public function provider(): string {
		return 'Google Drive';
	}

	public function description(): string {
		return __( 'Store backups in Google Drive (personal or Google Workspace). You sign in with Google; no password is stored.', 'symelo-backups-and-migration' );
	}

	protected function app_fields(): array {
		return array(
			self::field(
				'client_id',
				__( 'Client ID', 'symelo-backups-and-migration' ),
				'text',
				array(
					'required'    => true,
					'placeholder' => '….apps.googleusercontent.com', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Placeholder showing the format of a Google OAuth client ID, not an offloaded asset.
					'help'        => sprintf(
						/* translators: %s: redirect URI */
						__( 'Create your own Google app: in the Google Cloud Console, enable the Google Drive API, then go to Google Auth platform → Clients → Create client → "Web application" and add this authorized redirect URI: %s. Google Workspace: set the audience to Internal. Personal Google account: External, then "Publish app" (in Testing mode Google ends the access after 7 days). The plugin only asks for access to the files it creates, so Google doesn\'t require an app review.', 'symelo-backups-and-migration' ),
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
					'help'     => __( 'Shown when you create the client (Clients → your client → Client secrets). Stored encrypted.', 'symelo-backups-and-migration' ),
				)
			),
		);
	}

	protected function folder_help(): string {
		return __( 'Folder in your Google Drive for the backups, e.g. SymeloBackups. Use / for subfolders. The plugin creates it: it can only see folders and files it created itself, not ones you made by hand.', 'symelo-backups-and-migration' );
	}

	/*
	 * ------------------------------------------------------------------
	 * OAuth
	 * ------------------------------------------------------------------
	 */

	public function authorize_endpoint( DestinationConfig $config ): string {
		return 'https://accounts.google.com/o/oauth2/v2/auth';
	}

	public function token_endpoint( DestinationConfig $config ): string {
		return 'https://oauth2.googleapis.com/token';
	}

	public function scopes(): array {
		return array( 'openid', 'email', self::SCOPE );
	}

	public function required_scopes(): array {
		return array( self::SCOPE );
	}

	public function authorize_params(): array {
		// offline + consent: always get a refresh token.
		return array(
			'access_type' => 'offline',
			'prompt'      => 'consent',
		);
	}

	public function requires_secret(): bool {
		return true;
	}

	/**
	 * Account email from the ID token (received directly from Google over
	 * TLS), or from the Drive "about" resource.
	 *
	 * @param DestinationConfig    $config Config.
	 * @param array<string, mixed> $tokens Token response.
	 */
	public function account( DestinationConfig $config, array $tokens ): string {
		$parts = explode( '.', (string) ( $tokens['id_token'] ?? '' ) );
		if ( 3 === count( $parts ) ) {
			$claims = json_decode( (string) base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- JWT payload.
			if ( is_array( $claims ) && ! empty( $claims['email'] ) && is_string( $claims['email'] ) ) {
				return sanitize_email( $claims['email'] );
			}
		}

		$response = $this->http( 'GET', self::API . '/about?fields=' . rawurlencode( 'user(displayName,emailAddress)' ), array( 'Authorization' => 'Bearer ' . (string) ( $tokens['access_token'] ?? '' ) ) );
		$user     = 200 === $response['status'] && is_array( $response['json'] ) ? (array) ( $response['json']['user'] ?? array() ) : array();

		return sanitize_text_field( (string) ( $user['emailAddress'] ?? $user['displayName'] ?? '' ) );
	}

	/**
	 * Revoke the grant at Google.
	 *
	 * @param DestinationConfig    $config Config.
	 * @param array<string, mixed> $tokens Stored tokens.
	 */
	public function revoke( DestinationConfig $config, array $tokens ): void {
		if ( empty( $tokens['refresh_token'] ) ) {
			return;
		}
		wp_remote_post(
			'https://oauth2.googleapis.com/revoke',
			array(
				'timeout' => 10,
				'body'    => array( 'token' => (string) $tokens['refresh_token'] ),
			)
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Transfers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Upload (part of) a file through a resumable upload session.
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
			// Ask how much Google has received.
			unset( $state['check'] );
			$response = $this->api(
				$config,
				'PUT',
				$session,
				array(
					'Content-Range'  => 'bytes */' . $size,
					'Content-Length' => '0',
				),
				''
			);
			$state    = $this->session_response( $response, $state, $size );
			if ( empty( $state['done'] ) && (int) $state['bytes'] >= $size ) {
				/* translators: %s: service name */
				throw new ApiException( esc_html( sprintf( __( '%s hasn\'t confirmed the finished upload yet.', 'symelo-backups-and-migration' ), $this->provider() ) ), 308, true );
			}
			return $state;
		}

		$data     = self::read_chunk( $local_file, $start, $length );
		$started  = microtime( true );
		$response = $this->api(
			$config,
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

		$state = $this->session_response( $response, $state, $size );
		return $this->adapt_chunk( $state, $length, microtime( true ) - $started );
	}

	/**
	 * Create the folders if needed and open a resumable session (or create
	 * an empty file directly).
	 *
	 * @param DestinationConfig    $config   Config.
	 * @param string[]             $segments Full remote path.
	 * @param int                  $size     File size.
	 * @param array<string, mixed> $state    State.
	 * @return array<string, mixed>
	 */
	private function start_session( DestinationConfig $config, array $segments, int $size, array $state ): array {
		$cache            = (array) ( $state['folders'] ?? array() );
		$parent           = (string) $this->folder_id( $config, array_slice( $segments, 0, -1 ), true, $cache );
		$state['folders'] = $cache;

		$name     = (string) end( $segments );
		$existing = $this->find( $config, $parent, $name, false );

		if ( 0 === $size ) {
			if ( $existing ) {
				$this->delete_id( $config, (string) $existing['id'] );
			}
			$response = $this->api(
				$config,
				'POST',
				self::API . '/files?fields=id',
				array( 'Content-Type' => 'application/json; charset=UTF-8' ),
				(string) wp_json_encode(
					array(
						'name'    => $name,
						'parents' => array( $parent ),
					)
				)
			);
			if ( 200 !== $response['status'] ) {
				$exception = $this->error( $response );
				throw $exception;
			}
			$state['done']  = true;
			$state['bytes'] = 0;
			return $state;
		}

		$headers = array(
			'Content-Type'            => 'application/json; charset=UTF-8',
			'X-Upload-Content-Type'   => 'application/octet-stream',
			'X-Upload-Content-Length' => (string) $size,
		);
		if ( $existing ) {
			// Replace the content of the existing file, so there are no duplicates.
			$response = $this->api( $config, 'PATCH', self::UPLOAD . '/files/' . rawurlencode( (string) $existing['id'] ) . '?uploadType=resumable&fields=id', $headers, '{}' );
		} else {
			$response = $this->api(
				$config,
				'POST',
				self::UPLOAD . '/files?uploadType=resumable&fields=id',
				$headers,
				(string) wp_json_encode(
					array(
						'name'    => $name,
						'parents' => array( $parent ),
					)
				)
			);
		}

		if ( 404 === $response['status'] ) {
			// A cached folder was deleted meanwhile: look the path up again.
			unset( $state['folders'], $this->folders[ $config->id() ] );
			return $this->restart( $state );
		}

		$location = self::header( $response, 'location' );
		if ( 200 !== $response['status'] || 0 !== strpos( $location, 'https://' ) ) {
			$exception = $this->error( $response );
			throw $exception;
		}

		Redactor::remember( $location );
		unset( $state['check'] );
		$state['session'] = Crypto::encrypt( $location );
		$state['bytes']   = 0;
		return $state;
	}

	/**
	 * Apply the answer to a chunk or a status check.
	 *
	 * @param array<string, mixed> $response Response.
	 * @param array<string, mixed> $state    State.
	 * @param int                  $size     File size.
	 * @return array<string, mixed>
	 */
	private function session_response( array $response, array $state, int $size ): array {
		$status = (int) $response['status'];

		if ( 200 === $status || 201 === $status ) {
			unset( $state['session'], $state['check'] );
			$state['bytes'] = $size;
			$state['done']  = true;
			return $state;
		}

		if ( 308 === $status ) {
			// "Range: bytes=0-42" means bytes 0 to 42 arrived; no header means none did.
			$state['bytes'] = preg_match( '/bytes=0-(\d+)/', self::header( $response, 'range' ), $match ) ? min( $size, (int) $match[1] + 1 ) : 0;
			return $state;
		}

		if ( 404 === $status || 410 === $status ) {
			// The session expired: start the file over.
			return $this->restart( $state );
		}

		$exception = $this->error( $response );
		throw $exception;
	}

	protected function download_start( DestinationConfig $config, array $segments, array $state, array &$context ): array {
		$cache  = array();
		$parent = $this->folder_id( $config, array_slice( $segments, 0, -1 ), false, $cache );
		$file   = null !== $parent ? $this->find( $config, $parent, (string) end( $segments ), false ) : null;
		if ( ! $file ) {
			$exception = $this->not_found( $segments );
			throw $exception;
		}

		$state['file_id'] = (string) $file['id'];
		$state['size']    = (int) ( $file['size'] ?? 0 );
		return $state;
	}

	protected function download_range( DestinationConfig $config, array $segments, array $state, int $start, int $end, array &$context ): string {
		$response = $this->api(
			$config,
			'GET',
			self::API . '/files/' . rawurlencode( (string) $state['file_id'] ) . '?alt=media',
			array( 'Range' => sprintf( 'bytes=%d-%d', $start, $end ) ),
			null,
			self::TRANSFER_TIMEOUT,
			$end - $start + 65536
		);
		if ( 404 === $response['status'] ) {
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
	 * Files under a relative prefix. Lists every folder and file the app can
	 * see (two paged queries instead of one per folder) and keeps those below
	 * the configured folder.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix.
	 * @return array<int, array{name: string, size: int, modified: int}>|\WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix ) {
		try {
			list( $dir, $dir_path, $prefix ) = self::split_prefix( $prefix );

			$cache = array();
			$base  = $this->folder_id( $config, array_merge( $this->base_segments( $config ), $dir ), false, $cache );
			if ( null === $base ) {
				return array();
			}

			$folders = array();
			foreach ( $this->all( $config, sprintf( "mimeType = '%s' and trashed = false", self::FOLDER_MIME ), 'id,name,parents' ) as $folder ) {
				$folders[ (string) $folder['id'] ] = array(
					'name'   => (string) ( $folder['name'] ?? '' ),
					'parent' => (string) ( $folder['parents'][0] ?? '' ),
				);
			}

			$paths = array( $base => $dir_path );
			$files = array();
			foreach ( $this->all( $config, sprintf( "mimeType != '%s' and trashed = false", self::FOLDER_MIME ), 'id,name,size,modifiedTime,parents' ) as $file ) {
				$path = self::folder_path( (string) ( $file['parents'][0] ?? '' ), $folders, $paths );
				if ( null === $path ) {
					continue;
				}
				$name = $path . (string) ( $file['name'] ?? '' );
				if ( '' === $prefix || 0 === strpos( $name, $prefix ) ) {
					$modified = strtotime( (string) ( $file['modifiedTime'] ?? '' ) );
					$files[]  = array(
						'name'     => $name,
						'size'     => (int) ( $file['size'] ?? 0 ),
						'modified' => false === $modified ? 0 : $modified,
					);
				}
			}
			return $files;
		} catch ( ApiException $e ) {
			return new \WP_Error( 'symelo_backups_gdrive', Message::of( $e ) );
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
			$cache    = array();
			$parent   = $this->folder_id( $config, array_slice( $segments, 0, -1 ), false, $cache );
			if ( null === $parent ) {
				return true;
			}

			// Delete duplicates too (Drive allows several files with one name).
			for ( $i = 0; $i < 10; $i++ ) {
				$file = $this->find( $config, $parent, (string) end( $segments ), false );
				if ( ! $file ) {
					break;
				}
				$this->delete_id( $config, (string) $file['id'] );
			}

			// Remove the backup's folder once it's empty (never the configured folder).
			if ( false !== strpos( trim( $remote_name, '/' ), '/' ) ) {
				$this->remove_if_empty( $config, $parent );
			}
			return true;
		} catch ( ApiException $e ) {
			return new \WP_Error( 'symelo_backups_gdrive', Message::of( $e ) );
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Drive helpers
	 * ------------------------------------------------------------------
	 */

	/**
	 * ID of a folder path below My Drive, created when $create is true.
	 *
	 * @param DestinationConfig     $config   Config.
	 * @param string[]              $segments Folder path.
	 * @param bool                  $create   Create missing folders.
	 * @param array<string, string> $cache    Known path => ID (updated).
	 * @return string|null Null when missing and not created.
	 */
	private function folder_id( DestinationConfig $config, array $segments, bool $create, array &$cache ): ?string {
		$known  = $this->folders[ $config->id() ] ?? array();
		$cache  = $cache + $known;
		$parent = 'root';
		$path   = '';

		foreach ( $segments as $segment ) {
			$path = '' === $path ? $segment : $path . '/' . $segment;
			if ( isset( $cache[ $path ] ) ) {
				$parent = (string) $cache[ $path ];
				continue;
			}

			$folder = $this->find( $config, $parent, $segment, true );
			if ( $folder ) {
				$id = (string) $folder['id'];
			} elseif ( $create ) {
				$id = $this->create_folder( $config, $parent, $segment );
			} else {
				return null;
			}

			$cache[ $path ] = $id;
			$parent         = $id;
		}

		$this->folders[ $config->id() ] = $cache;
		return $parent;
	}

	/**
	 * The oldest file or folder with this name in a folder.
	 *
	 * @param DestinationConfig $config    Config.
	 * @param string            $parent_id Parent folder ID ("root" for My Drive).
	 * @param string            $name      Name.
	 * @param bool              $folder    Look for a folder (true) or a file.
	 * @return array<string, mixed>|null
	 */
	private function find( DestinationConfig $config, string $parent_id, string $name, bool $folder ): ?array {
		$query = sprintf(
			"name = '%s' and '%s' in parents and trashed = false and mimeType %s '%s'",
			self::quote( $name ),
			self::quote( $parent_id ),
			$folder ? '=' : '!=',
			self::FOLDER_MIME
		);

		$response = $this->api(
			$config,
			'GET',
			self::API . '/files?' . self::query(
				array(
					'q'        => $query,
					'fields'   => 'files(id,size,modifiedTime)',
					'pageSize' => 10,
					'spaces'   => 'drive',
					'orderBy'  => 'createdTime',
				)
			)
		);
		if ( 200 !== $response['status'] ) {
			$exception = $this->error( $response );
			throw $exception;
		}

		$files = is_array( $response['json'] ) ? (array) ( $response['json']['files'] ?? array() ) : array();
		return isset( $files[0]['id'] ) && is_array( $files[0] ) ? $files[0] : null;
	}

	/**
	 * Every item matching a query (all pages).
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $query  Search query.
	 * @param string            $fields File fields.
	 * @return array<int, array<string, mixed>>
	 */
	private function all( DestinationConfig $config, string $query, string $fields ): array {
		$items = array();
		$page  = '';

		for ( $i = 0; $i < 500; $i++ ) {
			$params = array(
				'q'        => $query,
				'fields'   => 'nextPageToken,files(' . $fields . ')',
				'pageSize' => 1000,
				'spaces'   => 'drive',
			);
			if ( '' !== $page ) {
				$params['pageToken'] = $page;
			}

			$response = $this->api( $config, 'GET', self::API . '/files?' . self::query( $params ) );
			if ( 200 !== $response['status'] || ! is_array( $response['json'] ) ) {
				$exception = $this->error( $response );
				throw $exception;
			}

			foreach ( (array) ( $response['json']['files'] ?? array() ) as $item ) {
				if ( is_array( $item ) && isset( $item['id'] ) ) {
					$items[] = $item;
				}
			}

			$page = (string) ( $response['json']['nextPageToken'] ?? '' );
			if ( '' === $page ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * Path of a folder relative to the listed folder ("a/b/"), or null when
	 * it isn't below it.
	 *
	 * @param string                               $id      Folder ID.
	 * @param array<string, array<string, string>> $folders ID => name, parent.
	 * @param array<string, string|null>           $paths   Known ID => path (updated).
	 */
	private static function folder_path( string $id, array $folders, array &$paths ): ?string {
		if ( array_key_exists( $id, $paths ) ) {
			return $paths[ $id ];
		}
		if ( ! isset( $folders[ $id ] ) ) {
			$paths[ $id ] = null;
			return null;
		}

		$paths[ $id ] = null; // Guards against cycles.
		$parent       = self::folder_path( $folders[ $id ]['parent'], $folders, $paths );
		$paths[ $id ] = null === $parent ? null : $parent . $folders[ $id ]['name'] . '/';
		return $paths[ $id ];
	}

	/**
	 * Create a folder.
	 *
	 * @param DestinationConfig $config    Config.
	 * @param string            $parent_id Parent folder ID.
	 * @param string            $name      Name.
	 */
	private function create_folder( DestinationConfig $config, string $parent_id, string $name ): string {
		$response = $this->api(
			$config,
			'POST',
			self::API . '/files?fields=id',
			array( 'Content-Type' => 'application/json; charset=UTF-8' ),
			(string) wp_json_encode(
				array(
					'name'     => $name,
					'mimeType' => self::FOLDER_MIME,
					'parents'  => array( $parent_id ),
				)
			)
		);
		if ( 200 !== $response['status'] || empty( $response['json']['id'] ) ) {
			$exception = $this->error( $response );
			throw $exception;
		}
		return (string) $response['json']['id'];
	}

	/**
	 * Permanently delete a file or folder by ID (missing counts as deleted).
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $id     File ID.
	 */
	private function delete_id( DestinationConfig $config, string $id ): void {
		$response = $this->api( $config, 'DELETE', self::API . '/files/' . rawurlencode( $id ) );
		if ( ! in_array( $response['status'], array( 200, 204, 404 ), true ) ) {
			$exception = $this->error( $response );
			throw $exception;
		}
	}

	/**
	 * Delete a folder when it has no children left. Best effort.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $id     Folder ID.
	 */
	private function remove_if_empty( DestinationConfig $config, string $id ): void {
		try {
			$response = $this->api(
				$config,
				'GET',
				self::API . '/files?' . self::query(
					array(
						'q'        => sprintf( "'%s' in parents and trashed = false", self::quote( $id ) ),
						'fields'   => 'files(id)',
						'pageSize' => 1,
						'spaces'   => 'drive',
					)
				)
			);
			if ( 200 === $response['status'] && is_array( $response['json'] ) && empty( $response['json']['files'] ) ) {
				$this->delete_id( $config, $id );
				foreach ( $this->folders[ $config->id() ] ?? array() as $path => $folder_id ) {
					if ( $folder_id === $id ) {
						unset( $this->folders[ $config->id() ][ $path ] );
					}
				}
			}
		} catch ( ApiException $e ) {
			// The folder stays; that's harmless.
			unset( $e );
		}
	}

	/**
	 * A value for a single-quoted string in a Drive query.
	 *
	 * @param string $value Value.
	 */
	private static function quote( string $value ): string {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $value );
	}

	/**
	 * Drive errors: error.errors[0].reason and error.message, with advice.
	 *
	 * @param array<string, mixed> $response Response.
	 */
	protected function error( array $response ): ApiException {
		$status = (int) $response['status'];
		$json   = is_array( $response['json'] ) ? $response['json'] : array();
		$error  = is_array( $json['error'] ?? null ) ? $json['error'] : array();
		$reason = (string) ( $error['errors'][0]['reason'] ?? '' );
		$detail = is_string( $error['message'] ?? null ) ? $error['message'] : wp_strip_all_tags( substr( (string) $response['body'], 0, 300 ) );

		foreach ( (array) ( $error['details'] ?? array() ) as $item ) {
			if ( '' === $reason && is_array( $item ) && ! empty( $item['reason'] ) && is_string( $item['reason'] ) ) {
				$reason = $item['reason'];
			}
		}

		if ( 0 === $status ) {
			return $this->generic_error( $response, '' );
		}
		if ( in_array( $reason, array( 'rateLimitExceeded', 'userRateLimitExceeded' ), true ) ) {
			return $this->exception( $response, __( 'Google Drive is limiting requests right now.', 'symelo-backups-and-migration' ), true );
		}
		if ( 'storageQuotaExceeded' === $reason ) {
			return $this->exception( $response, __( 'Your Google Drive is full. Free up space or buy more storage, then run the backup again.', 'symelo-backups-and-migration' ), false );
		}
		if ( in_array( $reason, array( 'accessNotConfigured', 'SERVICE_DISABLED' ), true ) ) {
			return $this->exception( $response, __( 'The Google Drive API isn\'t enabled for your Google Cloud project. Enable it in the Google Cloud Console (APIs & Services → Library → Google Drive API), wait a few minutes, then try again.', 'symelo-backups-and-migration' ), false );
		}
		if ( in_array( $reason, array( 'insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT' ), true ) ) {
			return $this->exception( $response, __( 'The plugin doesn\'t have permission to use your Google Drive. Reconnect Google Drive on the Destinations tab and allow access to files.', 'symelo-backups-and-migration' ), false );
		}
		if ( 'domainPolicy' === $reason ) {
			return $this->exception( $response, __( 'Your Google Workspace administrator doesn\'t allow this app. Ask them to allow it, or use another account.', 'symelo-backups-and-migration' ), false );
		}
		if ( 'dailyLimitExceeded' === $reason ) {
			return $this->exception( $response, __( 'Your Google Cloud project reached its daily Google Drive limit. Try again tomorrow or raise the quota in the Google Cloud Console.', 'symelo-backups-and-migration' ), false );
		}

		return $this->generic_error( $response, $detail );
	}
}
