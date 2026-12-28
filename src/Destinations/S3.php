<?php
/**
 * Amazon S3 and S3-compatible object storage.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\Redactor;
use Symelo\Backups\Destinations\Support\SigV4;
use Symelo\Backups\Destinations\Support\TransientException;
use Symelo\Backups\Destinations\Support\Xml;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * S3 REST API with AWS Signature Version 4 (no SDK).
 *
 * - Files up to 8 MiB: one PutObject. Larger files: multipart upload
 *   (CreateMultipartUpload, UploadPart with equal 8 MiB parts, more when a
 *   file would need over 10,000 parts, CompleteMultipartUpload). The upload
 *   ID and the parts' ETags are kept in the state, so an upload continues
 *   where it stopped; permanent failures abort the multipart upload.
 * - Every request body is signed with its real SHA-256
 *   (x-amz-content-sha256) and carries Content-MD5, so the provider rejects
 *   anything damaged on the way.
 * - Downloads: GetObject with Range, streamed to disk.
 * - Listing: ListObjectsV2 with continuation tokens. Deleting: DeleteObject.
 * - CompleteMultipartUpload can answer 200 OK with an <Error> body; that is
 *   treated as a failure.
 *
 * Provider notes (Cloudflare R2 is CloudflareR2, which extends this class):
 * R2 signs with region "auto", has no x-amz-server-side-encryption and
 * wants equal part sizes (we always use them). DigitalOcean Spaces,
 * Wasabi and Scaleway sign with their region slug. Buckets whose names
 * contain dots always use path-style URLs (their TLS certificates don't
 * cover virtual-hosted names).
 *
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/API_PutObject.html
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/API_CreateMultipartUpload.html
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/API_UploadPart.html
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/API_CompleteMultipartUpload.html
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/API_AbortMultipartUpload.html
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListObjectsV2.html
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/API_GetObject.html
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/API_DeleteObject.html
 * @link https://developers.cloudflare.com/r2/api/s3/api/
 * @link https://developers.cloudflare.com/r2/objects/upload-objects/
 * @link https://developers.cloudflare.com/r2/reference/data-location/ (jurisdiction endpoints)
 * @link https://docs.digitalocean.com/products/spaces/reference/s3-compatibility/
 * @link https://www.scaleway.com/en/docs/object-storage/api-cli/object-storage-aws-cli/
 */
class S3 extends AbstractDestination {

	/**
	 * Largest number of parts in a multipart upload.
	 */
	const MAX_PARTS = 10000;

	/**
	 * Most pages read for one listing (1,000 keys each).
	 */
	const MAX_LIST_PAGES = 500;

	/**
	 * S3 error codes worth retrying even though the HTTP status is 4xx.
	 */
	const RETRYABLE_CODES = array( 'RequestTimeout', 'InternalError', 'SlowDown', 'ServiceUnavailable', 'XAmzContentSHA256Mismatch', 'BadDigest', 'OperationAborted' );

	public function type(): string {
		return 's3';
	}

	public function label(): string {
		return __( 'Amazon S3 and S3-compatible', 'symelo-backups-and-migration' );
	}

	public function description(): string {
		return __( 'Amazon S3, Wasabi, DigitalOcean Spaces, Scaleway, MinIO and other S3-compatible storage. Cloudflare R2 has its own destination.', 'symelo-backups-and-migration' );
	}

	public function docs_url(): string {
		return 'https://docs.aws.amazon.com/AmazonS3/latest/userguide/create-bucket-overview.html';
	}

	public function unavailable_reason(): string {
		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return __( 'This destination needs the PHP SimpleXML extension. Ask your host to enable it.', 'symelo-backups-and-migration' );
		}
		return '';
	}

	/**
	 * Providers with their own endpoint rules.
	 *
	 * @return array<string, string>
	 */
	public static function providers(): array {
		return array(
			'aws'          => 'Amazon S3',
			'wasabi'       => 'Wasabi',
			'digitalocean' => 'DigitalOcean Spaces',
			'scaleway'     => 'Scaleway Object Storage',
			'custom'       => __( 'MinIO or another S3-compatible service (custom endpoint)', 'symelo-backups-and-migration' ),
		);
	}

	/**
	 * Amazon S3 storage classes offered for backups.
	 *
	 * @return array<string, string>
	 */
	public static function storage_classes(): array {
		return array(
			'STANDARD'            => __( 'Standard', 'symelo-backups-and-migration' ),
			'STANDARD_IA'         => __( 'Standard-Infrequent Access (cheaper storage, fee per download)', 'symelo-backups-and-migration' ),
			'ONEZONE_IA'          => __( 'One Zone-Infrequent Access (one data center only)', 'symelo-backups-and-migration' ),
			'INTELLIGENT_TIERING' => __( 'Intelligent-Tiering', 'symelo-backups-and-migration' ),
			'GLACIER_IR'          => __( 'Glacier Instant Retrieval (cheapest with instant restores)', 'symelo-backups-and-migration' ),
			'GLACIER'             => __( 'Glacier Flexible Retrieval (can\'t be restored directly)', 'symelo-backups-and-migration' ),
			'DEEP_ARCHIVE'        => __( 'Glacier Deep Archive (can\'t be restored directly)', 'symelo-backups-and-migration' ),
		);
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
					'provider',
					__( 'Provider', 'symelo-backups-and-migration' ),
					'select',
					array(
						'default' => 'aws',
						'options' => self::providers(),
					)
				),
				self::field(
					'access_key',
					__( 'Access key ID', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required' => true,
						'help'     => __( 'Create a key that may only list, read, write and delete objects in this bucket (for AWS: s3:ListBucket, s3:GetObject, s3:PutObject, s3:DeleteObject and s3:AbortMultipartUpload).', 'symelo-backups-and-migration' ),
					)
				),
				self::field( 'secret_key', __( 'Secret access key', 'symelo-backups-and-migration' ), 'secret', array( 'required' => true ) ),
				self::field(
					'bucket',
					__( 'Bucket', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required' => true,
						'format'   => 'bucket',
						'help'     => __( 'The bucket must exist already. Keep it private.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'region',
					__( 'Region', 'symelo-backups-and-migration' ),
					'text',
					array(
						'format'      => 'region',
						'placeholder' => 'us-east-1',
						'help'        => __( 'Where the bucket is. Amazon S3 and Wasabi: for example us-east-1 or eu-central-1. DigitalOcean Spaces: for example nyc3, ams3 or fra1. Scaleway: fr-par, nl-ams, pl-waw or it-mil. Other services: as they document it, usually us-east-1.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'endpoint',
					__( 'Endpoint URL', 'symelo-backups-and-migration' ),
					'text',
					array(
						'format'      => 'url',
						'placeholder' => 'https://s3.example.com',
						'show_if'     => array( 'provider' => 'custom' ),
						'help'        => __( 'The service\'s S3 API address, starting with https://, with the port if it isn\'t the default (for MinIO often https://your-server:9000). Plain http:// only works for a server in your own network (localhost, a private IP address or a name without dots), because backups would travel unencrypted.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'path_style',
					__( 'Path-style URLs', 'symelo-backups-and-migration' ),
					'checkbox',
					array(
						'help' => __( 'Puts the bucket name in the path (https://endpoint/bucket/…) instead of the host name. Always used for custom endpoints and bucket names with dots.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'storage_class',
					__( 'Storage class', 'symelo-backups-and-migration' ),
					'select',
					array(
						'default' => 'STANDARD',
						'options' => self::storage_classes(),
						'show_if' => array( 'provider' => 'aws' ),
						'help'    => __( 'Glacier Flexible Retrieval and Deep Archive are the cheapest, but their files must be restored in the AWS console (hours) before this plugin can download them, and early deletion is charged. Infrequent Access and Glacier classes charge minimum storage periods.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'sse',
					__( 'Server-side encryption', 'symelo-backups-and-migration' ),
					'checkbox',
					array(
						'show_if' => array( 'provider' => 'aws' ),
						'help'    => __( 'Ask Amazon S3 to encrypt the files at rest with SSE-S3 (AES-256). New buckets do this by default; turn it on when a bucket policy requires the header. For end-to-end protection, also turn on backup encryption in the plugin settings.', 'symelo-backups-and-migration' ),
					)
				),
			),
			self::common_fields()
		);
	}

	/**
	 * Provider-specific required fields.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return string[]
	 */
	public function validate( array $values ): array {
		$errors   = array();
		$provider = (string) ( $values['provider'] ?? 'aws' );

		if ( 'custom' === $provider && '' === (string) ( $values['endpoint'] ?? '' ) ) {
			$errors[] = __( 'Enter the endpoint URL of your S3-compatible service.', 'symelo-backups-and-migration' );
		}
		if ( in_array( $provider, array( 'wasabi', 'digitalocean', 'scaleway' ), true ) && '' === (string) ( $values['region'] ?? '' ) ) {
			$errors[] = __( 'Enter the region of the bucket.', 'symelo-backups-and-migration' );
		}
		return $errors;
	}

	/**
	 * Check signing, then write, list, read and delete a test file.
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	public function test( DestinationConfig $config ) {
		if ( ! SigV4::self_test() ) {
			return self::wp_error( __( 'Request signing doesn\'t work on this server (the built-in AWS Signature Version 4 check failed). Please contact support.', 'symelo-backups-and-migration' ), 'test' );
		}
		return $this->run_test( $config );
	}

	/**
	 * Upload a file (single request or multipart).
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
				$key  = $this->remote_path( $config, $remote_name );
				$size = self::local_size( $local_file );

				// The file changed since the last slice: start over.
				if ( isset( $state['size'] ) && (int) $state['size'] !== $size ) {
					$this->abort( $conn, $key, (string) ( $state['upload_id'] ?? '' ) );
					$state = array();
				}

				if ( $size <= self::CHUNK_SIZE && empty( $state['upload_id'] ) ) {
					$this->put_object( $conn, $key, $local_file, $size );
					return self::progress( $state, $size, $size, true );
				}

				return $this->upload_parts( $conn, $key, $local_file, $size, $state, $deadline );
			}
		);
	}

	/**
	 * Abort an unfinished multipart upload (e.g. when a job is cancelled).
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $remote_name Relative name.
	 * @param array<string, mixed> $state       State from upload().
	 */
	public function abort_upload( DestinationConfig $config, string $remote_name, array $state ): void {
		if ( empty( $state['upload_id'] ) || ! empty( $state['done'] ) ) {
			return;
		}
		try {
			$this->abort( $this->connection( $config ), $this->remote_path( $config, $remote_name ), (string) $state['upload_id'] );
		} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best effort; unfinished uploads can also be expired with a lifecycle rule.
		}
	}

	/**
	 * Download a file in ranges.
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
				$key  = $this->remote_path( $config, $remote_name );

				return $this->download_ranges(
					$local_file,
					$state,
					$deadline,
					function ( int $start, int $end, string $chunk ) use ( $conn, $key ) {
						return $this->request( $conn, 'GET', $key, array(), array( 'Range' => 'bytes=' . $start . '-' . $end ), '', array( 'stream_to' => $chunk ) );
					},
					function ( $response ) use ( $conn ) {
						$this->fail( $response, __( 'Downloading the backup file failed.', 'symelo-backups-and-migration' ), $conn );
					}
				);
			}
		);
	}

	/**
	 * Files under a relative prefix.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix.
	 * @return array<int, array{name: string, size: int, modified: int}>|\WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix ) {
		try {
			$conn  = $this->connection( $config );
			$full  = $this->remote_prefix( $config, $prefix );
			$files = array();
			$token = '';

			for ( $page = 0; $page < self::MAX_LIST_PAGES; $page++ ) {
				$query = array(
					'list-type' => '2',
					'prefix'    => $full,
					'max-keys'  => '1000',
				);
				if ( '' !== $token ) {
					$query['continuation-token'] = $token;
				}

				$response = $this->request( $conn, 'GET', '', $query, array(), '' );
				$data     = HttpClient::is_success( $response ) ? Xml::parse( (string) $response['body'] ) : null;
				if ( null === $data || ! isset( $data['ListBucketResult'] ) ) {
					return self::wp_error( $this->message( $response, __( 'Listing the backups failed.', 'symelo-backups-and-migration' ), $conn ), 'list' );
				}

				$result = (array) $data['ListBucketResult'];
				foreach ( Xml::items( $result['Contents'] ?? null ) as $item ) {
					$name = $this->relative_name( $config, Xml::text( $item['Key'] ?? '' ) );
					if ( null === $name || '/' === substr( $name, -1 ) ) {
						continue;
					}
					$files[] = array(
						'name'     => $name,
						'size'     => (int) Xml::text( $item['Size'] ?? 0 ),
						'modified' => (int) strtotime( Xml::text( $item['LastModified'] ?? '' ) ),
					);
				}

				$token = Xml::text( $result['NextContinuationToken'] ?? '' );
				if ( 'true' !== strtolower( Xml::text( $result['IsTruncated'] ?? '' ) ) || '' === $token ) {
					break;
				}
			}

			return $files;
		} catch ( \Exception $e ) {
			return self::wp_error( Message::of( $e ), 'list' );
		}
	}

	/**
	 * Delete a file. Missing files count as deleted.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative name.
	 * @return true|\WP_Error
	 */
	public function delete( DestinationConfig $config, string $remote_name ) {
		try {
			$conn     = $this->connection( $config );
			$response = $this->request( $conn, 'DELETE', $this->remote_path( $config, $remote_name ), array(), array(), '' );
			if ( HttpClient::is_success( $response ) || ( is_array( $response ) && 404 === $response['status'] ) ) {
				return true;
			}
			return self::wp_error( $this->message( $response, __( 'Deleting the backup file failed.', 'symelo-backups-and-migration' ), $conn ), 'delete' );
		} catch ( \Exception $e ) {
			return self::wp_error( Message::of( $e ), 'delete' );
		}
	}

	/**
	 * Connection details from the settings.
	 *
	 * @param DestinationConfig $config Config.
	 * @return array{scheme: string, host: string, port: int, bucket: string, region: string, path_style: bool, access_key: string, secret_key: string, sse: bool, storage_class: string, provider: string}
	 * @throws \RuntimeException When settings are missing or invalid.
	 */
	protected function connection( DestinationConfig $config ): array {
		$errors = $this->check( $config );
		if ( $errors ) {
			throw new \RuntimeException( esc_html( implode( ' ', $errors ) ) );
		}

		$provider   = (string) $config->get( 'provider', 'aws' );
		$bucket     = trim( (string) $config->get( 'bucket' ) );
		$region     = strtolower( trim( (string) $config->get( 'region' ) ) );
		$path_style = (bool) $config->get( 'path_style', false ) || false !== strpos( $bucket, '.' ) || strtolower( $bucket ) !== $bucket || false !== strpos( $bucket, '_' );
		$scheme     = 'https';
		$port       = 0;

		switch ( $provider ) {
			case 'wasabi':
				$host = 's3.' . $region . '.wasabisys.com';
				break;

			case 'digitalocean':
				$host = $region . '.digitaloceanspaces.com';
				break;

			case 'scaleway':
				$host = 's3.' . $region . '.scw.cloud';
				break;

			case 'custom':
				$parts = wp_parse_url( trim( (string) $config->get( 'endpoint' ) ) );
				if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
					throw new \RuntimeException( esc_html__( 'The endpoint URL isn\'t valid. Enter it like https://s3.example.com or https://your-server:9000.', 'symelo-backups-and-migration' ) );
				}
				$scheme     = strtolower( (string) $parts['scheme'] );
				$host       = strtolower( (string) $parts['host'] );
				$port       = (int) ( $parts['port'] ?? 0 );
				$region     = '' !== $region ? $region : 'us-east-1';
				$path_style = true;
				break;

			default:
				$provider = 'aws';
				$region   = '' !== $region ? $region : 'us-east-1';
				$host     = 's3.' . $region . '.amazonaws.com' . ( 0 === strpos( $region, 'cn-' ) ? '.cn' : '' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- API endpoint of the admin's own S3 bucket, not an offloaded asset.
		}

		if ( ! preg_match( '/^[a-z0-9-]{2,40}$/', $region ) || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			throw new \RuntimeException( esc_html__( 'The region isn\'t valid. Use the code the provider shows, for example us-east-1.', 'symelo-backups-and-migration' ) );
		}

		$secret = (string) $config->get( 'secret_key' );
		Redactor::remember( $secret );

		$class = 'aws' === $provider ? (string) $config->get( 'storage_class', 'STANDARD' ) : '';

		return array(
			'scheme'        => $scheme,
			'host'          => $host,
			'port'          => $port,
			'bucket'        => $bucket,
			'region'        => $region,
			'path_style'    => $path_style,
			'access_key'    => trim( (string) $config->get( 'access_key' ) ),
			'secret_key'    => $secret,
			'sse'           => 'aws' === $provider && (bool) $config->get( 'sse', false ),
			'storage_class' => isset( self::storage_classes()[ $class ] ) && 'STANDARD' !== $class ? $class : '',
			'provider'      => $provider,
		);
	}

	/**
	 * Signed request to the bucket.
	 *
	 * @param array<string, mixed>  $conn    Connection from connection().
	 * @param string                $method  HTTP method.
	 * @param string                $key     Object key ('' for the bucket).
	 * @param array<string, string> $query   Query parameters (raw).
	 * @param array<string, string> $headers Extra headers.
	 * @param string                $body    Body.
	 * @param array<string, mixed>  $options HttpClient options.
	 * @return array{status: int, headers: array<string, string>, body: string, file: string}|\WP_Error
	 */
	protected function request( array $conn, string $method, string $key, array $query, array $headers, string $body, array $options = array() ) {
		$default_port = 'https' === $conn['scheme'] ? 443 : 80;
		$host         = $conn['path_style'] ? $conn['host'] : $conn['bucket'] . '.' . $conn['host'];
		$host_header  = $host . ( $conn['port'] && $conn['port'] !== $default_port ? ':' . $conn['port'] : '' );

		if ( $conn['path_style'] ) {
			$path = '/' . $conn['bucket'] . ( '' !== $key ? '/' . $key : '' );
		} else {
			$path = '/' . $key;
		}

		$signed = SigV4::sign( $method, $host_header, $path, $query, $headers, '' === $body ? SigV4::EMPTY_HASH : hash( 'sha256', $body ), $conn['access_key'], $conn['secret_key'], $conn['region'] );
		$query  = SigV4::query_string( $query );
		$url    = $conn['scheme'] . '://' . $host_header . SigV4::encode_path( $path ) . ( '' !== $query ? '?' . $query : '' );

		return HttpClient::request( $method, $url, $signed, $body, $options );
	}

	/**
	 * Headers for new objects (type, storage class, encryption).
	 *
	 * @param array<string, mixed> $conn Connection.
	 * @param string               $key  Object key.
	 * @return array<string, string>
	 */
	protected function object_headers( array $conn, string $key ): array {
		$headers = array( 'Content-Type' => '.json' === substr( $key, -5 ) ? 'application/json' : 'application/octet-stream' );
		if ( '' !== $conn['storage_class'] ) {
			$headers['x-amz-storage-class'] = $conn['storage_class'];
		}
		if ( $conn['sse'] ) {
			$headers['x-amz-server-side-encryption'] = 'AES256';
		}
		return $headers;
	}

	/**
	 * Upload a small file with one PutObject.
	 *
	 * @param array<string, mixed> $conn       Connection.
	 * @param string               $key        Object key.
	 * @param string               $local_file Absolute path.
	 * @param int                  $size       File size.
	 * @throws \RuntimeException|TransientException On failure.
	 */
	private function put_object( array $conn, string $key, string $local_file, int $size ): void {
		$data = self::read_chunk( $local_file, 0, $size );
		if ( strlen( $data ) !== $size ) {
			throw new \RuntimeException( esc_html__( 'The backup file changed while it was being uploaded. Run the backup again.', 'symelo-backups-and-migration' ) );
		}

		$headers                = $this->object_headers( $conn, $key );
		$headers['Content-MD5'] = base64_encode( md5( $data, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Content-MD5 is base64 by definition.

		$response = $this->request( $conn, 'PUT', $key, array(), $headers, $data );
		if ( ! HttpClient::is_success( $response ) ) {
			$this->fail( $response, __( 'Uploading the backup file failed.', 'symelo-backups-and-migration' ), $conn );
		}
	}

	/**
	 * Multipart upload: create (once), upload parts until done or out of
	 * time, complete.
	 *
	 * @param array<string, mixed> $conn       Connection.
	 * @param string               $key        Object key.
	 * @param string               $local_file Absolute path.
	 * @param int                  $size       File size.
	 * @param array<string, mixed> $state      State.
	 * @param float                $deadline   microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException|TransientException On failure.
	 */
	private function upload_parts( array $conn, string $key, string $local_file, int $size, array $state, float $deadline ): array {
		if ( empty( $state['upload_id'] ) ) {
			$state = $this->create_upload( $conn, $key, $size );
		}

		$upload_id = (string) $state['upload_id'];
		$part_size = (int) $state['part_size'];
		$etags     = array_values( (array) ( $state['etags'] ?? array() ) );
		$parts     = (int) ceil( $size / $part_size );
		$last      = 0.0;
		$expired   = false;

		try {
			$uploaded = count( $etags );
			while ( $uploaded < $parts ) {
				$started = microtime( true );
				$number  = $uploaded + 1;
				$offset  = ( $number - 1 ) * $part_size;
				$data    = self::read_chunk( $local_file, $offset, min( $part_size, $size - $offset ) );
				if ( strlen( $data ) !== min( $part_size, $size - $offset ) ) {
					throw new \RuntimeException( esc_html__( 'The backup file changed while it was being uploaded. Run the backup again.', 'symelo-backups-and-migration' ) );
				}

				$response = $this->request(
					$conn,
					'PUT',
					$key,
					array(
						'partNumber' => (string) $number,
						'uploadId'   => $upload_id,
					),
					array(
						'Content-Type' => 'application/octet-stream',
						'Content-MD5'  => base64_encode( md5( $data, true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Content-MD5 is base64 by definition.
					),
					$data
				);
				$data     = null;

				if ( is_array( $response ) && 404 === $response['status'] && 'NoSuchUpload' === self::error_code( $response ) ) {
					// The unfinished upload expired or was cleaned up: start again.
					$expired = true;
					throw new TransientException( esc_html__( 'The unfinished upload expired on the server, so it starts again.', 'symelo-backups-and-migration' ) );
				}
				$etag = trim( HttpClient::header( (array) $response, 'etag' ), '"' );
				if ( ! HttpClient::is_success( $response ) || '' === $etag ) {
					$this->fail( $response, __( 'Uploading part of the backup file failed.', 'symelo-backups-and-migration' ), $conn );
				}

				$etags[] = $etag;
				++$uploaded;
				$state          = self::progress( $state, min( $size, $uploaded * $part_size ), $size, false );
				$state['etags'] = $etags;
				$last           = microtime( true ) - $started;

				if ( $uploaded < $parts && ! self::has_time( $deadline, $last ) ) {
					return $state;
				}
			}

			$this->complete_upload( $conn, $key, $upload_id, $etags, $size );
		} catch ( TransientException $e ) {
			// Keep the parts uploaded so far (or forget an expired upload), then retry later.
			if ( $expired ) {
				$state = array(
					'retries' => (int) ( $state['retries'] ?? 0 ),
					'size'    => $size,
				);
			} else {
				$state['etags'] = $etags;
			}
			try {
				return $this->transient( $state, $e, (int) $e->getCode() );
			} catch ( \RuntimeException $give_up ) {
				$this->abort( $conn, $key, $expired ? '' : $upload_id );
				throw $give_up;
			}
		} catch ( \RuntimeException $e ) {
			$this->abort( $conn, $key, $upload_id );
			throw $e;
		}

		$state = self::progress( $state, $size, $size, true );
		unset( $state['etags'], $state['upload_id'] );
		return $state;
	}

	/**
	 * Start a multipart upload; returns the initial state.
	 *
	 * @param array<string, mixed> $conn Connection.
	 * @param string               $key  Object key.
	 * @param int                  $size File size.
	 * @return array<string, mixed>
	 * @throws \RuntimeException|TransientException On failure.
	 */
	private function create_upload( array $conn, string $key, int $size ): array {
		$response = $this->request( $conn, 'POST', $key, array( 'uploads' => '' ), $this->object_headers( $conn, $key ), '' );
		$data     = HttpClient::is_success( $response ) ? Xml::parse( (string) $response['body'] ) : null;
		$id       = Xml::text( $data['InitiateMultipartUploadResult']['UploadId'] ?? '' );
		if ( '' === $id ) {
			$this->fail( $response, __( 'Starting the upload failed.', 'symelo-backups-and-migration' ), $conn );
		}

		// 8 MiB parts, or bigger (whole MiB) when the file would need more than 10,000.
		$part_size = max( self::CHUNK_SIZE, (int) ceil( $size / self::MAX_PARTS / MB_IN_BYTES ) * MB_IN_BYTES );

		return array(
			'done'      => false,
			'bytes'     => 0,
			'size'      => $size,
			'upload_id' => $id,
			'part_size' => $part_size,
			'etags'     => array(),
		);
	}

	/**
	 * Finish a multipart upload.
	 *
	 * @param array<string, mixed> $conn      Connection.
	 * @param string               $key       Object key.
	 * @param string               $upload_id Upload ID.
	 * @param string[]             $etags     ETags by part number - 1.
	 * @param int                  $size      File size.
	 * @throws \RuntimeException|TransientException On failure.
	 */
	private function complete_upload( array $conn, string $key, string $upload_id, array $etags, int $size ): void {
		$xml = '<CompleteMultipartUpload xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- XML namespace of the S3 API, not an offloaded asset.
		foreach ( $etags as $index => $etag ) {
			$xml .= '<Part><PartNumber>' . ( $index + 1 ) . '</PartNumber><ETag>' . Xml::escape( '"' . $etag . '"' ) . '</ETag></Part>';
		}
		$xml .= '</CompleteMultipartUpload>';

		$response = $this->request(
			$conn,
			'POST',
			$key,
			array( 'uploadId' => $upload_id ),
			array(
				'Content-Type' => 'application/xml',
				'Content-MD5'  => base64_encode( md5( $xml, true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Content-MD5 is base64 by definition.
			),
			$xml
		);

		// Gone: an earlier attempt may have finished it without its answer
		// arriving. Then the whole file is there.
		if ( is_array( $response ) && 404 === $response['status'] && 'NoSuchUpload' === self::error_code( $response ) ) {
			$object = $this->request( $conn, 'HEAD', $key, array(), array(), '' );
			if ( is_array( $object ) && HttpClient::is_success( $object ) && HttpClient::header( $object, 'content-length' ) === (string) $size ) {
				return;
			}
		}

		// A 200 response may still carry an <Error> document.
		$data = HttpClient::is_success( $response ) ? Xml::parse( (string) $response['body'] ) : null;
		if ( null === $data || ! isset( $data['CompleteMultipartUploadResult'] ) ) {
			if ( is_array( $response ) && 200 === $response['status'] ) {
				$response['status'] = in_array( self::error_code( $response ), self::RETRYABLE_CODES, true ) ? 503 : 400;
			}
			$this->fail( $response, __( 'Finishing the upload failed.', 'symelo-backups-and-migration' ), $conn );
		}
	}

	/**
	 * Abort a multipart upload (best effort).
	 *
	 * @param array<string, mixed> $conn      Connection.
	 * @param string               $key       Object key.
	 * @param string               $upload_id Upload ID ('' = nothing to do).
	 */
	private function abort( array $conn, string $key, string $upload_id ): void {
		if ( '' !== $upload_id ) {
			$this->request( $conn, 'DELETE', $key, array( 'uploadId' => $upload_id ), array(), '' );
		}
	}

	/**
	 * Throw a friendly exception for a failed response.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response.
	 * @param string                         $what     What failed.
	 * @param array<string, mixed>           $conn     Connection.
	 * @throws \RuntimeException|TransientException Always.
	 */
	protected function fail( $response, string $what, array $conn ): void {
		$message = $this->message( $response, $what, $conn );
		if ( HttpClient::is_retryable( $response ) || ( is_array( $response ) && in_array( self::error_code( $response ), self::RETRYABLE_CODES, true ) ) ) {
			throw new TransientException( esc_html( $message ), (int) HttpClient::retry_after( $response ) );
		}
		throw new \RuntimeException( esc_html( $message ) );
	}

	/**
	 * Friendly message for a failed response.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response.
	 * @param string                         $what     What failed.
	 * @param array<string, mixed>           $conn     Connection.
	 */
	protected function message( $response, string $what, array $conn ): string {
		if ( is_wp_error( $response ) ) {
			return $what . ' ' . $response->get_error_message();
		}

		$code   = self::error_code( $response );
		$data   = Xml::parse( (string) $response['body'] );
		$error  = is_array( $data['Error'] ?? null ) ? $data['Error'] : array();
		$region = Xml::text( $error['Region'] ?? '' );
		if ( '' === $region ) {
			$region = HttpClient::header( $response, 'x-amz-bucket-region' );
		}

		switch ( $code ) {
			case 'InvalidAccessKeyId':
				$hint = __( 'The access key ID isn\'t known to the provider. Check it, and check that the right provider is selected.', 'symelo-backups-and-migration' );
				break;
			case 'SignatureDoesNotMatch':
				$hint = __( 'The secret access key doesn\'t match the access key ID. Copy it again, without spaces.', 'symelo-backups-and-migration' );
				break;
			case 'AuthorizationHeaderMalformed':
			case 'PermanentRedirect':
			case 'IllegalLocationConstraintException':
				$hint = '' !== $region
					/* translators: %s: region code */
					? sprintf( __( 'The bucket is in another region: %s. Change the region setting to it.', 'symelo-backups-and-migration' ), $region )
					: __( 'The bucket is in another region. Check the region setting.', 'symelo-backups-and-migration' );
				break;
			case 'NoSuchBucket':
				/* translators: %s: bucket name */
				$hint = sprintf( __( 'The bucket "%s" doesn\'t exist. Check its name (and the region), or create it first.', 'symelo-backups-and-migration' ), $conn['bucket'] );
				break;
			case 'AccessDenied':
			case 'AllAccessDisabled':
				$hint = __( 'The key isn\'t allowed to do this. It needs permission to list, read, write and delete objects in this bucket.', 'symelo-backups-and-migration' );
				break;
			case 'RequestTimeTooSkewed':
				$hint = __( 'This server\'s clock is off by more than 15 minutes. Ask your host to synchronise it (NTP).', 'symelo-backups-and-migration' );
				break;
			case 'InvalidStorageClass':
				$hint = __( 'The provider doesn\'t support the selected storage class. Choose Standard.', 'symelo-backups-and-migration' );
				break;
			case 'NotImplemented':
				$hint = __( 'The provider doesn\'t support a feature this request used (for example server-side encryption or the storage class). Turn it off and try again.', 'symelo-backups-and-migration' );
				break;
			case 'NoSuchKey':
				$hint = __( 'The file doesn\'t exist on the destination (any more).', 'symelo-backups-and-migration' );
				break;
			case 'InvalidObjectState':
				$hint = __( 'The file is archived (Glacier). Restore it in the AWS console first, then try again.', 'symelo-backups-and-migration' );
				break;
			case 'EntityTooLarge':
				$hint = __( 'The file is larger than the provider allows. Lower the archive split size in the plugin settings.', 'symelo-backups-and-migration' );
				break;
			default:
				if ( 301 === $response['status'] ) {
					$hint = '' !== $region
						/* translators: %s: region code */
						? sprintf( __( 'The bucket is in another region: %s. Change the region setting to it.', 'symelo-backups-and-migration' ), $region )
						: __( 'The bucket is in another region or needs a different endpoint. Check the region setting.', 'symelo-backups-and-migration' );
				} elseif ( 403 === $response['status'] ) {
					$hint = __( 'Access was denied. Check the keys and their permissions for this bucket.', 'symelo-backups-and-migration' );
				} else {
					$hint = '';
				}
		}

		$detail = Xml::text( $error['Message'] ?? '' );
		$detail = '' !== $code ? $code . ( '' !== $detail ? ': ' . $detail : '' ) : HttpClient::excerpt( $response, 200 );

		return Redactor::clean(
			trim(
				$what . ' ' . ( '' !== $hint ? $hint . ' ' : '' ) . sprintf(
					/* translators: 1: HTTP status code, 2: error from the provider */
					__( '(HTTP %1$d: %2$s)', 'symelo-backups-and-migration' ),
					(int) $response['status'],
					'' !== $detail ? $detail : __( 'no details', 'symelo-backups-and-migration' )
				)
			)
		);
	}

	/**
	 * S3 error code from an error document ('' when none).
	 *
	 * @param array<string, mixed> $response Response.
	 */
	protected static function error_code( array $response ): string {
		$data = Xml::parse( (string) ( $response['body'] ?? '' ) );
		return is_array( $data['Error'] ?? null ) ? Xml::text( $data['Error']['Code'] ?? '' ) : '';
	}
}
