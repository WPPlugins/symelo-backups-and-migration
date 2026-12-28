<?php
/**
 * Cloudflare R2 through its S3-compatible API.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Same protocol as S3 (Signature Version 4, HTTPS only) with the endpoint
 * https://{account id}[.eu].r2.cloudflarestorage.com, region "auto" and
 * path-style URLs. R2 has no x-amz-server-side-encryption (objects are
 * always encrypted at rest), and its Infrequent Access class isn't covered
 * by the free tier, so neither is offered. Multipart uploads need equal
 * part sizes except the last, which is how S3 uploads anyway.
 *
 * @link https://developers.cloudflare.com/r2/api/s3/api/
 * @link https://developers.cloudflare.com/r2/api/tokens/
 * @link https://developers.cloudflare.com/r2/objects/upload-objects/
 * @link https://developers.cloudflare.com/r2/reference/data-location/
 * @link https://developers.cloudflare.com/r2/pricing/
 */
final class CloudflareR2 extends S3 {

	const ACCOUNT_PATTERN = '/^[a-f0-9]{32}$/';

	public function type(): string {
		return 'r2';
	}

	public function label(): string {
		return 'Cloudflare R2';
	}

	public function description(): string {
		return __( 'Object storage from Cloudflare with no download fees, through its S3-compatible API.', 'symelo-backups-and-migration' );
	}

	public function docs_url(): string {
		return 'https://developers.cloudflare.com/r2/api/tokens/'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Documentation link, not an offloaded asset.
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
					'account_id',
					__( 'Account ID', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required' => true,
						'format'   => 'slug',
						'help'     => __( 'Shown in the Cloudflare dashboard on the R2 overview page (Account details), 32 letters and digits.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'access_key',
					__( 'Access key ID', 'symelo-backups-and-migration' ),
					'text',
					array(
						'required' => true,
						'help'     => __( 'In the Cloudflare dashboard, open R2, then Manage API tokens, and create an R2 API token with the "Object Read & Write" permission, limited to this bucket. Copy the Access Key ID and Secret Access Key it shows (only once).', 'symelo-backups-and-migration' ),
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
						'help'     => __( 'A bucket you created in R2. Leave public access off.', 'symelo-backups-and-migration' ),
					)
				),
				self::field(
					'r2_jurisdiction',
					__( 'Jurisdiction', 'symelo-backups-and-migration' ),
					'select',
					array(
						'default' => 'default',
						'options' => array(
							'default' => __( 'Default (automatic location)', 'symelo-backups-and-migration' ),
							'eu'      => __( 'European Union (EU)', 'symelo-backups-and-migration' ),
						),
						'help'    => __( 'Choose EU only for buckets created with the EU jurisdiction, which keeps the data inside the European Union.', 'symelo-backups-and-migration' ),
					)
				),
			),
			self::common_fields()
		);
	}

	/**
	 * The account ID must look like one.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return string[]
	 */
	public function validate( array $values ): array {
		if ( ! preg_match( self::ACCOUNT_PATTERN, strtolower( trim( (string) ( $values['account_id'] ?? '' ) ) ) ) ) {
			return array( __( 'Enter your Cloudflare account ID (32 letters and digits).', 'symelo-backups-and-migration' ) );
		}
		return array();
	}

	/**
	 * Test the connection. Cloudflare doesn't complete the TLS handshake for
	 * an account ID that doesn't exist, so a connection error usually means
	 * a mistyped account ID.
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	public function test( DestinationConfig $config ) {
		$result = parent::test( $config );
		if ( is_wp_error( $result ) && false !== stripos( $result->get_error_message(), 'TLS' ) ) {
			return new \WP_Error(
				$result->get_error_code(),
				$result->get_error_message() . ' ' . __( 'Check the account ID: Cloudflare doesn\'t answer for an account ID that doesn\'t exist.', 'symelo-backups-and-migration' ),
				$result->get_error_data()
			);
		}
		return $result;
	}

	/**
	 * Connection details for the R2 endpoint.
	 *
	 * @param DestinationConfig $config Config.
	 * @return array{scheme: string, host: string, port: int, bucket: string, region: string, path_style: bool, access_key: string, secret_key: string, sse: bool, storage_class: string, provider: string}
	 * @throws \RuntimeException When settings are missing or invalid.
	 */
	protected function connection( DestinationConfig $config ): array {
		$errors  = $this->check( $config );
		$account = strtolower( trim( (string) $config->get( 'account_id' ) ) );
		if ( ! preg_match( self::ACCOUNT_PATTERN, $account ) ) {
			$errors[] = __( 'Enter your Cloudflare account ID (32 letters and digits).', 'symelo-backups-and-migration' );
		}
		if ( $errors ) {
			throw new \RuntimeException( esc_html( implode( ' ', array_unique( $errors ) ) ) );
		}

		$secret = (string) $config->get( 'secret_key' );
		Redactor::remember( $secret );

		return array(
			'scheme'        => 'https',
			'host'          => $account . ( 'eu' === $config->get( 'r2_jurisdiction', 'default' ) ? '.eu' : '' ) . '.r2.cloudflarestorage.com',
			'port'          => 0,
			'bucket'        => trim( (string) $config->get( 'bucket' ) ),
			'region'        => 'auto',
			'path_style'    => true,
			'access_key'    => trim( (string) $config->get( 'access_key' ) ),
			'secret_key'    => $secret,
			'sse'           => false,
			'storage_class' => '',
			'provider'      => 'r2',
		);
	}
}
