<?php
/**
 * Backblaze B2 through its S3-compatible API.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Same protocol as S3 (Signature Version 4 only, HTTPS only), with the
 * endpoint https://s3.{region}.backblazeb2.com. The application key ID is
 * the access key ID and the application key the secret key; the account's
 * master application key doesn't work with the S3 API. Multipart uploads
 * and ListObjectsV2 are supported; parts inherit the encryption chosen when
 * the upload starts (x-amz-server-side-encryption: AES256 = SSE-B2). Both
 * virtual-hosted and path-style URLs work. Storage classes don't exist on
 * B2, so none is sent.
 *
 * @link https://www.backblaze.com/docs/cloud-storage-s3-compatible-api
 * @link https://www.backblaze.com/docs/cloud-storage-call-the-s3-compatible-api
 * @link https://www.backblaze.com/docs/cloud-storage-s3-compatible-app-keys
 * @link https://www.backblaze.com/apidocs/s3-put-object
 * @link https://www.backblaze.com/apidocs/s3-upload-part
 */
final class BackblazeB2 extends S3 {

	public function type(): string {
		return 'b2';
	}

	public function label(): string {
		return 'Backblaze B2';
	}

	public function description(): string {
		return __( 'Low-cost cloud storage from Backblaze, through its S3-compatible API.', 'symelo-backups-and-migration' );
	}

	public function docs_url(): string {
		return 'https://www.backblaze.com/docs/cloud-storage-s3-compatible-app-keys';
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
					'key_id',
					__( 'Application key ID', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required' => true,
						'help'     => __( 'Create an application key in Backblaze under Application Keys, limited to this bucket with read and write access. The master application key doesn\'t work with this connection.', 'symelo-backups-and-migration' ),
					)
				),
				self::field( 'application_key', __( 'Application key', 'symelo-backups-and-migration' ), 'secret', array( 'required' => true ) ),
				self::field(
					'bucket',
					__( 'Bucket', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required' => true,
						'format'   => 'bucket',
						'help'     => __( 'A private bucket that already exists.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'region',
					__( 'Endpoint region', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required'    => true,
						'format'      => 'region',
						'placeholder' => 'us-west-004',
						'help'        => __( 'The part between "s3." and ".backblazeb2.com" in the bucket\'s endpoint, shown on the Buckets page (for example us-west-004 or eu-central-003).', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'sse',
					__( 'Server-side encryption', 'symelo-backups-and-migration' ),
					'checkbox',
					array(
						'help' => __( 'Ask Backblaze to encrypt the files at rest (SSE-B2). Buckets can also do this by default. For end-to-end protection, also turn on backup encryption in the plugin settings.', 'symelo-backups-and-migration' ),
					)
				),
			),
			self::common_fields()
		);
	}

	/**
	 * The region must look like a B2 endpoint region.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return string[]
	 */
	public function validate( array $values ): array {
		if ( ! preg_match( '/^[a-z]{2}-[a-z]+-\d{3}$/', (string) ( $values['region'] ?? '' ) ) ) {
			return array( __( 'Enter the endpoint region as shown on the Backblaze Buckets page, for example us-west-004.', 'symelo-backups-and-migration' ) );
		}
		return array();
	}

	/**
	 * Connection details for the B2 S3 endpoint.
	 *
	 * @param DestinationConfig $config Config.
	 * @return array{scheme: string, host: string, port: int, bucket: string, region: string, path_style: bool, access_key: string, secret_key: string, sse: bool, storage_class: string, provider: string}
	 * @throws \RuntimeException When settings are missing or invalid.
	 */
	protected function connection( DestinationConfig $config ): array {
		$errors = $this->check( $config );
		$region = strtolower( trim( (string) $config->get( 'region' ) ) );
		if ( ! preg_match( '/^[a-z]{2}-[a-z]+-\d{3}$/', $region ) ) {
			$errors[] = __( 'Enter the endpoint region as shown on the Backblaze Buckets page, for example us-west-004.', 'symelo-backups-and-migration' );
		}
		if ( $errors ) {
			throw new \RuntimeException( esc_html( implode( ' ', $errors ) ) );
		}

		$bucket = trim( (string) $config->get( 'bucket' ) );
		$secret = (string) $config->get( 'application_key' );
		Redactor::remember( $secret );

		return array(
			'scheme'        => 'https',
			'host'          => 's3.' . $region . '.backblazeb2.com',
			'port'          => 0,
			'bucket'        => $bucket,
			'region'        => $region,
			'path_style'    => false !== strpos( $bucket, '.' ) || strtolower( $bucket ) !== $bucket || false !== strpos( $bucket, '_' ),
			'access_key'    => trim( (string) $config->get( 'key_id' ) ),
			'secret_key'    => $secret,
			'sse'           => (bool) $config->get( 'sse', false ),
			'storage_class' => '',
			'provider'      => 'b2',
		);
	}
}
