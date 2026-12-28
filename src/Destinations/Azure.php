<?php
/**
 * Microsoft Azure Blob Storage.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\Redactor;
use Symelo\Backups\Destinations\Support\TransientException;
use Symelo\Backups\Destinations\Support\Xml;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Blob Storage REST API with Shared Key authorization or a SAS token.
 *
 * - Files up to 8 MiB: Put Blob. Larger files: Put Block (8 MiB blocks, more
 *   when a file would need over 50,000 blocks) and Put Block List. Block IDs
 *   are base64 of a six-digit counter, so they all have the same length and
 *   the state only needs the number of blocks sent. Uncommitted blocks expire
 *   after a week.
 * - Every body carries Content-MD5, which the service verifies.
 * - Downloads: Get Blob with x-ms-range, streamed to disk. Listing: List
 *   Blobs with prefix and marker. Deleting: Delete Blob (with snapshots).
 * - Shared Key string to sign (version 2015-02-21 and later): VERB,
 *   Content-Encoding, Content-Language, Content-Length (empty when 0),
 *   Content-MD5, Content-Type, Date (empty, x-ms-date is used),
 *   If-Modified-Since, If-Match, If-None-Match, If-Unmodified-Since, Range,
 *   then the x-ms-* headers (lowercase, sorted) and the canonicalized
 *   resource (/account/path plus lowercase query names with decoded values).
 *
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/authorize-with-shared-key
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/versioning-for-the-azure-storage-services
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/put-blob
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/put-block
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/put-block-list
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/list-blobs
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/get-blob
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/delete-blob
 * @link https://learn.microsoft.com/en-us/rest/api/storageservices/create-service-sas
 */
final class Azure extends AbstractDestination {

	/**
	 * REST API version (latest fully deployed version as of September 2026).
	 */
	const VERSION = '2026-04-06';

	/**
	 * Largest number of committed blocks in a blob.
	 */
	const MAX_BLOCKS = 50000;

	/**
	 * Most pages read for one listing (5,000 blobs each).
	 */
	const MAX_LIST_PAGES = 200;

	/**
	 * Endpoint suffixes of the Azure clouds.
	 */
	const CLOUDS = array(
		'public' => 'core.windows.net',
		'china'  => 'core.chinacloudapi.cn',
		'usgov'  => 'core.usgovcloudapi.net',
	);

	public function type(): string {
		return 'azure';
	}

	public function label(): string {
		return 'Microsoft Azure Blob Storage';
	}

	public function description(): string {
		return __( 'Store backups in a container of an Azure storage account.', 'symelo-backups-and-migration' );
	}

	public function docs_url(): string {
		return 'https://learn.microsoft.com/en-us/azure/storage/common/storage-account-keys-manage';
	}

	public function unavailable_reason(): string {
		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return __( 'This destination needs the PHP SimpleXML extension. Ask your host to enable it.', 'symelo-backups-and-migration' );
		}
		return '';
	}

	/**
	 * Settings fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		return array_merge(
			array(
				self::field(
					'account',
					__( 'Storage account name', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required' => true,
						'format'   => 'slug',
						'help'     => __( 'The name of the storage account (3 to 24 lowercase letters and digits).', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'auth',
					__( 'Sign in with', 'symelo-backups-and-migration' ),
					'select',
					array(
						'default' => 'key',
						'options' => array(
							'key' => __( 'Access key', 'symelo-backups-and-migration' ),
							'sas' => __( 'Shared access signature (SAS token)', 'symelo-backups-and-migration' ),
						),
						'help'    => __( 'A SAS token limited to one container is safer than the account\'s access key.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'account_key',
					__( 'Access key', 'symelo-backups-and-migration' ),
					'secret',
					array(
						'required' => true,
						'show_if'  => array( 'auth' => 'key' ),
						'help'     => __( 'In the Azure portal: storage account → Security + networking → Access keys.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'sas_token',
					__( 'SAS token', 'symelo-backups-and-migration' ),
					'secret',
					array(
						'required' => true,
						'show_if'  => array( 'auth' => 'sas' ),
						'help'     => __( 'Create it for this container (or for the Blob service with container and object access) with the Read, Write, Delete and List permissions, HTTPS only, and a far-away expiry date. Paste the part after the "?".', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'container',
					__( 'Container', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required' => true,
						'format'   => 'bucket',
						'help'     => __( 'A private container that already exists.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'cloud',
					__( 'Azure cloud', 'symelo-backups-and-migration' ),
					'select',
					array(
						'default' => 'public',
						'options' => array(
							'public' => __( 'Azure (global)', 'symelo-backups-and-migration' ),
							'china'  => __( 'Azure operated by 21Vianet (China)', 'symelo-backups-and-migration' ),
							'usgov'  => __( 'Azure Government (US)', 'symelo-backups-and-migration' ),
						),
					)
				),
				self::field(
					'access_tier',
					__( 'Access tier', 'symelo-backups-and-migration' ),
					'select',
					array(
						'default' => '',
						'options' => array(
							''     => __( 'Account default', 'symelo-backups-and-migration' ),
							'Hot'  => __( 'Hot', 'symelo-backups-and-migration' ),
							'Cool' => __( 'Cool (cheaper storage, fee per download, 30-day minimum)', 'symelo-backups-and-migration' ),
							'Cold' => __( 'Cold (cheaper still, 90-day minimum)', 'symelo-backups-and-migration' ),
						),
						'help'    => __( 'The Archive tier isn\'t offered: archived backups can\'t be restored without rehydrating them first.', 'symelo-backups-and-migration' ),
					)
				),
			),
			self::common_fields()
		);
	}

	/**
	 * Account and container names, key and SAS format.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return string[]
	 */
	public function validate( array $values ): array {
		$errors = array();
		if ( ! preg_match( '/^[a-z0-9]{3,24}$/', (string) ( $values['account'] ?? '' ) ) ) {
			$errors[] = __( 'The storage account name has 3 to 24 lowercase letters and digits.', 'symelo-backups-and-migration' );
		}
		if ( ! preg_match( '/^(?!.*--)[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', (string) ( $values['container'] ?? '' ) ) && '$root' !== ( $values['container'] ?? '' ) ) {
			$errors[] = __( 'The container name has 3 to 63 lowercase letters, digits and single hyphens.', 'symelo-backups-and-migration' );
		}
		if ( 'sas' === ( $values['auth'] ?? 'key' ) ) {
			$sas = ltrim( trim( (string) ( $values['sas_token'] ?? '' ) ), '?' );
			if ( '' !== $sas && false === strpos( $sas, 'sig=' ) ) {
				$errors[] = __( 'That doesn\'t look like a SAS token: it should contain "sig=".', 'symelo-backups-and-migration' );
			}
		} else {
			$key = trim( (string) ( $values['account_key'] ?? '' ) );
			if ( '' !== $key && false === base64_decode( $key, true ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Azure keys are base64.
				$errors[] = __( 'That doesn\'t look like an access key. Copy the "Key" value (not the connection string).', 'symelo-backups-and-migration' );
			}
		}
		return $errors;
	}

	/**
	 * Upload a file (Put Blob, or blocks and a block list).
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $local_file  Absolute path.
	 * @param string               $remote_name Relative name.
	 * @param array<string, mixed> $state       State.
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException On permanent failure.
	 */
	public function upload( DestinationConfig $config, string $local_file, string $remote_name, array $state, float $deadline ): array {
		return $this->guarded(
			$state,
			$deadline,
			function ( array $state ) use ( $config, $local_file, $remote_name, $deadline ) {
				$conn = $this->connection( $config );
				$blob = $this->remote_path( $config, $remote_name );
				$size = self::local_size( $local_file );

				if ( isset( $state['size'] ) && (int) $state['size'] !== $size ) {
					$state = array();
				}

				if ( $size <= self::CHUNK_SIZE && empty( $state['block_size'] ) ) {
					$data = self::read_chunk( $local_file, 0, $size );
					if ( strlen( $data ) !== $size ) {
						throw new \RuntimeException( esc_html__( 'The backup file changed while it was being uploaded. Run the backup again.', 'symelo-backups-and-migration' ) );
					}
					$headers = array(
						'x-ms-blob-type' => 'BlockBlob',
						'Content-Type'   => self::content_type( $blob ),
						'Content-MD5'    => base64_encode( md5( $data, true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Content-MD5 is base64 by definition.
					);
					if ( '' !== $conn['tier'] ) {
						$headers['x-ms-access-tier'] = $conn['tier'];
					}
					$response = $this->request( $conn, 'PUT', $blob, array(), $headers, $data );
					if ( ! HttpClient::is_success( $response ) ) {
						$this->fail( $response, __( 'Uploading the backup file failed.', 'symelo-backups-and-migration' ) );
					}
					return self::progress( $state, $size, $size, true );
				}

				return $this->upload_blocks( $conn, $blob, $local_file, $size, $state, $deadline );
			}
		);
	}

	/**
	 * Download a blob in ranges.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $remote_name Relative name.
	 * @param string               $local_file  Absolute target path.
	 * @param array<string, mixed> $state       State.
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException On permanent failure.
	 */
	public function download( DestinationConfig $config, string $remote_name, string $local_file, array $state, float $deadline ): array {
		return $this->guarded(
			$state,
			$deadline,
			function ( array $state ) use ( $config, $remote_name, $local_file, $deadline ) {
				$conn = $this->connection( $config );
				$blob = $this->remote_path( $config, $remote_name );

				return $this->download_ranges(
					$local_file,
					$state,
					$deadline,
					function ( int $start, int $end, string $chunk ) use ( $conn, $blob ) {
						return $this->request( $conn, 'GET', $blob, array(), array( 'x-ms-range' => 'bytes=' . $start . '-' . $end ), '', array( 'stream_to' => $chunk ) );
					},
					function ( $response ) {
						$this->fail( $response, __( 'Downloading the backup file failed.', 'symelo-backups-and-migration' ) );
					}
				);
			}
		);
	}

	/**
	 * Blobs under a relative prefix.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix.
	 * @return array<int, array{name: string, size: int, modified: int}>|\WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix ) {
		try {
			$conn   = $this->connection( $config );
			$full   = $this->remote_prefix( $config, $prefix );
			$files  = array();
			$marker = '';

			for ( $page = 0; $page < self::MAX_LIST_PAGES; $page++ ) {
				$query = array(
					'restype'    => 'container',
					'comp'       => 'list',
					'prefix'     => $full,
					'maxresults' => '5000',
				);
				if ( '' !== $marker ) {
					$query['marker'] = $marker;
				}

				$response = $this->request( $conn, 'GET', '', $query, array(), '' );
				$data     = HttpClient::is_success( $response ) ? Xml::parse( (string) $response['body'] ) : null;
				if ( null === $data || ! isset( $data['EnumerationResults'] ) ) {
					return self::wp_error( $this->message( $response, __( 'Listing the backups failed.', 'symelo-backups-and-migration' ) ), 'list' );
				}

				$result = (array) $data['EnumerationResults'];
				$blobs  = is_array( $result['Blobs'] ?? null ) ? $result['Blobs'] : array();
				foreach ( Xml::items( $blobs['Blob'] ?? null ) as $blob ) {
					$name = $this->relative_name( $config, Xml::text( $blob['Name'] ?? '' ) );
					if ( null === $name ) {
						continue;
					}
					$properties = is_array( $blob['Properties'] ?? null ) ? $blob['Properties'] : array();
					$files[]    = array(
						'name'     => $name,
						'size'     => (int) Xml::text( $properties['Content-Length'] ?? 0 ),
						'modified' => (int) strtotime( Xml::text( $properties['Last-Modified'] ?? '' ) ),
					);
				}

				$marker = Xml::text( $result['NextMarker'] ?? '' );
				if ( '' === $marker ) {
					break;
				}
			}

			return $files;
		} catch ( \Exception $e ) {
			return self::wp_error( Message::of( $e ), 'list' );
		}
	}

	/**
	 * Delete a blob (and its snapshots). Missing blobs count as deleted.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative name.
	 * @return true|\WP_Error
	 */
	public function delete( DestinationConfig $config, string $remote_name ) {
		try {
			$conn     = $this->connection( $config );
			$response = $this->request( $conn, 'DELETE', $this->remote_path( $config, $remote_name ), array(), array( 'x-ms-delete-snapshots' => 'include' ), '' );
			if ( HttpClient::is_success( $response ) || ( is_array( $response ) && 404 === $response['status'] ) ) {
				return true;
			}
			return self::wp_error( $this->message( $response, __( 'Deleting the backup file failed.', 'symelo-backups-and-migration' ) ), 'delete' );
		} catch ( \Exception $e ) {
			return self::wp_error( Message::of( $e ), 'delete' );
		}
	}

	/**
	 * Upload blocks until done or out of time, then commit the block list.
	 *
	 * @param array<string, mixed> $conn       Connection.
	 * @param string               $blob       Blob name.
	 * @param string               $local_file Absolute path.
	 * @param int                  $size       File size.
	 * @param array<string, mixed> $state      State.
	 * @param float                $deadline   microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException|TransientException On failure.
	 */
	private function upload_blocks( array $conn, string $blob, string $local_file, int $size, array $state, float $deadline ): array {
		if ( empty( $state['block_size'] ) ) {
			$state = array(
				'done'       => false,
				'bytes'      => 0,
				'size'       => $size,
				// 8 MiB blocks, or bigger (whole MiB) when the file would need more than 50,000.
				'block_size' => max( self::CHUNK_SIZE, (int) ceil( $size / self::MAX_BLOCKS / MB_IN_BYTES ) * MB_IN_BYTES ),
				'blocks'     => 0,
			);
		}

		$block_size = (int) $state['block_size'];
		$total      = (int) ceil( $size / $block_size );
		$sent       = (int) $state['blocks'];
		$last       = 0.0;

		try {
			while ( $sent < $total ) {
				$started = microtime( true );
				$offset  = $sent * $block_size;
				$length  = min( $block_size, $size - $offset );
				$data    = self::read_chunk( $local_file, $offset, $length );
				if ( strlen( $data ) !== $length ) {
					throw new \RuntimeException( esc_html__( 'The backup file changed while it was being uploaded. Run the backup again.', 'symelo-backups-and-migration' ) );
				}

				$response = $this->request(
					$conn,
					'PUT',
					$blob,
					array(
						'comp'    => 'block',
						'blockid' => self::block_id( $sent ),
					),
					array(
						'Content-Type' => 'application/octet-stream',
						'Content-MD5'  => base64_encode( md5( $data, true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Content-MD5 is base64 by definition.
					),
					$data
				);
				$data     = null;
				if ( ! HttpClient::is_success( $response ) ) {
					$this->fail( $response, __( 'Uploading part of the backup file failed.', 'symelo-backups-and-migration' ) );
				}

				++$sent;
				$state           = self::progress( $state, min( $size, $sent * $block_size ), $size, false );
				$state['blocks'] = $sent;
				$last            = microtime( true ) - $started;

				if ( $sent < $total && ! self::has_time( $deadline, $last ) ) {
					return $state;
				}
			}

			$xml = '<?xml version="1.0" encoding="utf-8"?><BlockList>';
			for ( $i = 0; $i < $total; $i++ ) {
				$xml .= '<Latest>' . self::block_id( $i ) . '</Latest>';
			}
			$xml .= '</BlockList>';

			$headers = array(
				'Content-Type'           => 'application/xml',
				'Content-MD5'            => base64_encode( md5( $xml, true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Content-MD5 is base64 by definition.
				'x-ms-blob-content-type' => self::content_type( $blob ),
			);
			if ( '' !== $conn['tier'] ) {
				$headers['x-ms-access-tier'] = $conn['tier'];
			}
			$response = $this->request( $conn, 'PUT', $blob, array( 'comp' => 'blocklist' ), $headers, $xml );
			if ( ! HttpClient::is_success( $response ) ) {
				if ( is_array( $response ) && 400 === $response['status'] && 'InvalidBlockList' === HttpClient::header( $response, 'x-ms-error-code' ) ) {
					// Uncommitted blocks expired (after a week): send everything again.
					$state['blocks'] = 0;
					$state['bytes']  = 0;
					throw new TransientException( esc_html__( 'Parts uploaded earlier have expired on Azure, so the upload starts again.', 'symelo-backups-and-migration' ) );
				}
				$this->fail( $response, __( 'Finishing the upload failed.', 'symelo-backups-and-migration' ) );
			}
		} catch ( TransientException $e ) {
			// Keep the blocks sent so far; retry later.
			return $this->transient( $state, $e, (int) $e->getCode() );
		}

		$state = self::progress( $state, $size, $size, true );
		unset( $state['blocks'], $state['block_size'] );
		return $state;
	}

	/**
	 * Block ID n: base64 of a six-digit counter (always 8 characters).
	 *
	 * @param int $index Zero-based block number.
	 */
	private static function block_id( int $index ): string {
		return base64_encode( sprintf( '%06d', $index ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Block IDs are base64 by definition.
	}

	/**
	 * Content type for a blob name.
	 *
	 * @param string $blob Blob name.
	 */
	private static function content_type( string $blob ): string {
		return '.json' === substr( $blob, -5 ) ? 'application/json' : 'application/octet-stream';
	}

	/**
	 * Connection details from the settings.
	 *
	 * @param DestinationConfig $config Config.
	 * @return array{account: string, container: string, host: string, key: string, sas: string, tier: string}
	 * @throws \RuntimeException When settings are missing or invalid.
	 */
	private function connection( DestinationConfig $config ): array {
		$errors = $this->check( $config );
		if ( $errors ) {
			throw new \RuntimeException( esc_html( implode( ' ', $errors ) ) );
		}

		$account   = strtolower( trim( (string) $config->get( 'account' ) ) );
		$container = trim( (string) $config->get( 'container' ) );
		$cloud     = (string) $config->get( 'cloud', 'public' );
		$tier      = (string) $config->get( 'access_tier', '' );
		$key       = '';
		$sas       = '';

		if ( ! preg_match( '/^[a-z0-9]{3,24}$/', $account ) ) {
			throw new \RuntimeException( esc_html__( 'The storage account name has 3 to 24 lowercase letters and digits.', 'symelo-backups-and-migration' ) );
		}

		if ( 'sas' === $config->get( 'auth', 'key' ) ) {
			$sas = ltrim( trim( (string) $config->get( 'sas_token' ) ), '?' );
			Redactor::remember( $sas );
			parse_str( $sas, $params );
			if ( empty( $params['sig'] ) ) {
				throw new \RuntimeException( esc_html__( 'The SAS token isn\'t complete: it should contain "sig=". Paste the whole token again.', 'symelo-backups-and-migration' ) );
			}
			Redactor::remember( (string) $params['sig'] );
			$expires = isset( $params['se'] ) ? strtotime( (string) $params['se'] ) : false;
			if ( $expires && $expires < time() ) {
				/* translators: %s: expiry date */
				throw new \RuntimeException( esc_html( sprintf( __( 'The SAS token expired on %s. Create a new one and save it.', 'symelo-backups-and-migration' ), gmdate( 'Y-m-d H:i', $expires ) . ' UTC' ) ) );
			}
		} else {
			$encoded = trim( (string) $config->get( 'account_key' ) );
			Redactor::remember( $encoded );
			$key = (string) base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Azure keys are base64.
			if ( '' === $key ) {
				throw new \RuntimeException( esc_html__( 'The access key isn\'t valid. Copy the "Key" value from the Azure portal again.', 'symelo-backups-and-migration' ) );
			}
		}

		return array(
			'account'   => $account,
			'container' => $container,
			'host'      => $account . '.blob.' . ( self::CLOUDS[ $cloud ] ?? self::CLOUDS['public'] ),
			'key'       => $key,
			'sas'       => $sas,
			'tier'      => in_array( $tier, array( 'Hot', 'Cool', 'Cold' ), true ) ? $tier : '',
		);
	}

	/**
	 * Authorized request.
	 *
	 * @param array<string, mixed>  $conn    Connection.
	 * @param string                $method  HTTP method.
	 * @param string                $blob    Blob name ('' for the container).
	 * @param array<string, string> $query   Query parameters (raw).
	 * @param array<string, string> $headers Extra headers.
	 * @param string                $body    Body.
	 * @param array<string, mixed>  $options HttpClient options.
	 * @return array{status: int, headers: array<string, string>, body: string, file: string}|\WP_Error
	 */
	private function request( array $conn, string $method, string $blob, array $query, array $headers, string $body, array $options = array() ) {
		$path = '/' . rawurlencode( $conn['container'] );
		if ( '' !== $blob ) {
			$path .= '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $blob ) ) );
		}

		/**
		 * Azure Storage REST API version (x-ms-version). Lower it for Azure Stack Hub or emulators.
		 *
		 * @param string $version Version date.
		 */
		$headers['x-ms-version'] = (string) apply_filters( 'symelo_backups_azure_version', self::VERSION );
		$headers['x-ms-date']    = gmdate( 'D, d M Y H:i:s' ) . ' GMT';

		$pairs = array();
		foreach ( $query as $name => $value ) {
			$pairs[] = rawurlencode( (string) $name ) . '=' . rawurlencode( (string) $value );
		}

		if ( '' !== $conn['sas'] ) {
			$pairs[] = $conn['sas'];
		} else {
			$headers['Authorization'] = 'SharedKey ' . $conn['account'] . ':' . self::signature( $conn, $method, $path, $query, $headers, $body );
		}

		$url = 'https://' . $conn['host'] . $path . ( $pairs ? '?' . implode( '&', $pairs ) : '' );
		return HttpClient::request( $method, $url, $headers, $body, $options );
	}

	/**
	 * Shared Key signature (base64 HMAC-SHA256 of the string to sign).
	 *
	 * @param array<string, mixed>  $conn    Connection.
	 * @param string                $method  HTTP method.
	 * @param string                $path    Encoded path ("/container/blob").
	 * @param array<string, string> $query   Query parameters (raw).
	 * @param array<string, string> $headers Request headers.
	 * @param string                $body    Body.
	 */
	public static function signature( array $conn, string $method, string $path, array $query, array $headers, string $body ): string {
		$standard = array();
		$ms       = array();
		foreach ( $headers as $name => $value ) {
			$lower = strtolower( (string) $name );
			if ( 0 === strpos( $lower, 'x-ms-' ) ) {
				$ms[ $lower ] = trim( (string) preg_replace( '/\s+/', ' ', (string) $value ) );
			} else {
				$standard[ $lower ] = (string) $value;
			}
		}
		ksort( $ms, SORT_STRING );

		$length = strlen( $body );
		$lines  = array(
			strtoupper( $method ),
			$standard['content-encoding'] ?? '',
			$standard['content-language'] ?? '',
			$length > 0 ? (string) $length : '',
			$standard['content-md5'] ?? '',
			$standard['content-type'] ?? '',
			'', // Date: x-ms-date is used.
			$standard['if-modified-since'] ?? '',
			$standard['if-match'] ?? '',
			$standard['if-none-match'] ?? '',
			$standard['if-unmodified-since'] ?? '',
			$standard['range'] ?? '',
		);

		$canonical_headers = '';
		foreach ( $ms as $name => $value ) {
			$canonical_headers .= $name . ':' . $value . "\n";
		}

		$params = array();
		foreach ( $query as $name => $value ) {
			$params[ strtolower( (string) $name ) ][] = (string) $value;
		}
		ksort( $params, SORT_STRING );
		$resource = '/' . $conn['account'] . $path;
		foreach ( $params as $name => $values ) {
			sort( $values, SORT_STRING );
			$resource .= "\n" . $name . ':' . implode( ',', $values );
		}

		$string_to_sign = implode( "\n", $lines ) . "\n" . $canonical_headers . $resource;

		return base64_encode( hash_hmac( 'sha256', $string_to_sign, $conn['key'], true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Shared Key signatures are base64.
	}

	/**
	 * Throw a friendly exception for a failed response.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response.
	 * @param string                         $what     What failed.
	 * @throws \RuntimeException|TransientException Always.
	 */
	private function fail( $response, string $what ): void {
		$message = $this->message( $response, $what );
		if ( HttpClient::is_retryable( $response ) ) {
			throw new TransientException( esc_html( $message ), (int) HttpClient::retry_after( $response ) );
		}
		throw new \RuntimeException( esc_html( $message ) );
	}

	/**
	 * Friendly message for a failed response.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response.
	 * @param string                         $what     What failed.
	 */
	private function message( $response, string $what ): string {
		if ( is_wp_error( $response ) ) {
			return $what . ' ' . $response->get_error_message();
		}

		$code = HttpClient::header( $response, 'x-ms-error-code' );
		$data = Xml::parse( (string) $response['body'] );
		$err  = is_array( $data['Error'] ?? null ) ? $data['Error'] : array();
		if ( '' === $code ) {
			$code = Xml::text( $err['Code'] ?? '' );
		}

		switch ( $code ) {
			case 'AuthenticationFailed':
				$hint = __( 'Azure didn\'t accept the access key or SAS token. Check that it belongs to this storage account and hasn\'t expired or been regenerated, and that this server\'s clock is correct.', 'symelo-backups-and-migration' );
				break;
			case 'AuthorizationPermissionMismatch':
			case 'AuthorizationFailure':
			case 'AuthorizationResourceTypeMismatch':
			case 'AuthorizationServiceMismatch':
				$hint = __( 'The SAS token doesn\'t allow this. It needs the Read, Write, Delete and List permissions for the container and its blobs (and this server\'s IP address, if the token or the account firewall limits it).', 'symelo-backups-and-migration' );
				break;
			case 'ContainerNotFound':
				$hint = __( 'The container doesn\'t exist. Check its name, or create it in the Azure portal first.', 'symelo-backups-and-migration' );
				break;
			case 'BlobNotFound':
				$hint = __( 'The file doesn\'t exist on Azure (any more).', 'symelo-backups-and-migration' );
				break;
			case 'BlobArchived':
				$hint = __( 'The file is in the Archive tier. Rehydrate it in the Azure portal first.', 'symelo-backups-and-migration' );
				break;
			case 'InvalidHeaderValue':
				$hint = __( 'Azure rejected a request header. If you use Azure Stack or an emulator, it may need an older API version.', 'symelo-backups-and-migration' );
				break;
			case 'AccountIsDisabled':
				$hint = __( 'The storage account is disabled.', 'symelo-backups-and-migration' );
				break;
			default:
				$hint = '';
		}

		$detail = Xml::text( $err['Message'] ?? '' );
		$detail = trim( (string) strtok( $detail, "\n" ) );
		$detail = '' !== $code ? $code . ( '' !== $detail ? ': ' . $detail : '' ) : HttpClient::excerpt( $response, 200 );

		return Redactor::clean(
			trim(
				$what . ' ' . ( '' !== $hint ? $hint . ' ' : '' ) . sprintf(
					/* translators: 1: HTTP status code, 2: error from Azure */
					__( '(HTTP %1$d: %2$s)', 'symelo-backups-and-migration' ),
					(int) $response['status'],
					'' !== $detail ? $detail : __( 'no details', 'symelo-backups-and-migration' )
				)
			)
		);
	}
}
