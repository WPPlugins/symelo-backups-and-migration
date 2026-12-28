<?php
/**
 * AWS Signature Version 4 for S3 and S3-compatible services.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Signs requests with the Authorization header (AWS4-HMAC-SHA256).
 *
 * - Canonical URI: every byte URI-encoded except A-Z a-z 0-9 - . _ ~ and the
 *   "/" between key segments; S3 doesn't normalise or double-encode paths.
 * - Canonical query: names and values URI-encoded, sorted by encoded name,
 *   "name=" for empty values.
 * - Canonical headers: lowercase names, sorted, values trimmed with inner
 *   whitespace collapsed; always host, x-amz-content-sha256 and x-amz-date.
 * - Payload: hex SHA-256 of the body, or UNSIGNED-PAYLOAD.
 * - Signing key: HMAC chain over date, region, service and "aws4_request".
 *
 * @link https://docs.aws.amazon.com/IAM/latest/UserGuide/reference_sigv-create-signed-request.html
 * @link https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html (examples used by self_test())
 */
final class SigV4 {

	const ALGORITHM = 'AWS4-HMAC-SHA256';

	/**
	 * SHA-256 of the empty string (requests without a body).
	 */
	const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	const UNSIGNED = 'UNSIGNED-PAYLOAD';

	/**
	 * Signing keys by date/region/service for this request (HMAC chain is
	 * the same for every request of a day).
	 *
	 * @var array<string, string>
	 */
	private static array $keys = array();

	/**
	 * Headers that sign a request.
	 *
	 * @param string                $method       HTTP method.
	 * @param string                $host         Host header value (with ":port" when not the default port).
	 * @param string                $path         Raw path, e.g. "/bucket/folder/file name.gz" (encoded here).
	 * @param array<string, string> $query        Raw query parameters (encoded here).
	 * @param array<string, string> $headers      Other headers to sign and send (e.g. Range, Content-Type, x-amz-*).
	 * @param string                $payload_hash Hex SHA-256 of the body, or self::UNSIGNED.
	 * @param string                $access_key   Access key ID.
	 * @param string                $secret_key   Secret access key.
	 * @param string                $region       Signing region, e.g. "us-east-1" ("auto" for R2).
	 * @param string                $service      Service, "s3".
	 * @param int                   $time         Unix time of the request (0 = now).
	 * @return array<string, string> Headers to send: $headers plus Host, X-Amz-Date, X-Amz-Content-Sha256 and Authorization.
	 */
	public static function sign( string $method, string $host, string $path, array $query, array $headers, string $payload_hash, string $access_key, string $secret_key, string $region, string $service = 's3', int $time = 0 ): array {
		$time     = $time > 0 ? $time : time();
		$amz_date = gmdate( 'Ymd\THis\Z', $time );
		$date     = substr( $amz_date, 0, 8 );

		$headers['Host']                 = $host;
		$headers['X-Amz-Date']           = $amz_date;
		$headers['X-Amz-Content-Sha256'] = $payload_hash;

		list( $canonical_headers, $signed_headers ) = self::canonical_headers( $headers );

		$canonical = implode(
			"\n",
			array(
				strtoupper( $method ),
				self::encode_path( $path ),
				self::canonical_query( $query ),
				$canonical_headers,
				$signed_headers,
				$payload_hash,
			)
		);

		$scope          = $date . '/' . $region . '/' . $service . '/aws4_request';
		$string_to_sign = self::ALGORITHM . "\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical );
		$signature      = hash_hmac( 'sha256', $string_to_sign, self::signing_key( $secret_key, $date, $region, $service ) );

		$headers['Authorization'] = self::ALGORITHM . ' Credential=' . $access_key . '/' . $scope . ',SignedHeaders=' . $signed_headers . ',Signature=' . $signature;

		return $headers;
	}

	/**
	 * Derived signing key.
	 *
	 * @param string $secret_key Secret access key.
	 * @param string $date       YYYYMMDD.
	 * @param string $region     Region.
	 * @param string $service    Service.
	 */
	public static function signing_key( string $secret_key, string $date, string $region, string $service ): string {
		$cache = hash( 'sha256', $secret_key . "\0" . $date . "\0" . $region . "\0" . $service );
		if ( ! isset( self::$keys[ $cache ] ) ) {
			$key                  = hash_hmac( 'sha256', $date, 'AWS4' . $secret_key, true );
			$key                  = hash_hmac( 'sha256', $region, $key, true );
			$key                  = hash_hmac( 'sha256', $service, $key, true );
			self::$keys[ $cache ] = hash_hmac( 'sha256', 'aws4_request', $key, true );
		}
		return self::$keys[ $cache ];
	}

	/**
	 * Canonical headers block (each line ends with "\n") and the signed header list.
	 *
	 * @param array<string, string> $headers Headers.
	 * @return array{0: string, 1: string}
	 */
	public static function canonical_headers( array $headers ): array {
		$canonical = array();
		foreach ( $headers as $name => $value ) {
			$name = strtolower( trim( (string) $name ) );
			if ( '' === $name ) {
				continue;
			}
			$canonical[ $name ] = trim( (string) preg_replace( '/\s+/', ' ', (string) $value ) );
		}
		ksort( $canonical, SORT_STRING );

		$lines = '';
		foreach ( $canonical as $name => $value ) {
			$lines .= $name . ':' . $value . "\n";
		}

		return array( $lines, implode( ';', array_keys( $canonical ) ) );
	}

	/**
	 * Canonical query string.
	 *
	 * @param array<string, string> $query Raw parameters.
	 */
	public static function canonical_query( array $query ): string {
		$encoded = array();
		foreach ( $query as $name => $value ) {
			$encoded[ self::encode( (string) $name ) ] = self::encode( (string) $value );
		}
		ksort( $encoded, SORT_STRING );

		$pairs = array();
		foreach ( $encoded as $name => $value ) {
			$pairs[] = $name . '=' . $value;
		}
		return implode( '&', $pairs );
	}

	/**
	 * Query string to append to the URL (same encoding as the signature).
	 *
	 * @param array<string, string> $query Raw parameters.
	 */
	public static function query_string( array $query ): string {
		return self::canonical_query( $query );
	}

	/**
	 * URI-encode a path, keeping the slashes.
	 *
	 * @param string $path Raw path.
	 */
	public static function encode_path( string $path ): string {
		if ( '' === $path ) {
			return '/';
		}
		return implode( '/', array_map( array( __CLASS__, 'encode' ), explode( '/', $path ) ) );
	}

	/**
	 * URI-encode a value: everything except A-Z a-z 0-9 - . _ ~ (RFC 3986,
	 * uppercase hex; rawurlencode() does exactly this since PHP 5.3).
	 *
	 * @param string $value Raw value.
	 */
	public static function encode( string $value ): string {
		return rawurlencode( $value );
	}

	/**
	 * Check the implementation against the worked examples in the Amazon S3
	 * documentation (GET Object with a Range header, PUT Object with a "$"
	 * in the key and a storage class, GET with an empty sub-resource, and a
	 * listing with sorted query parameters).
	 *
	 * @return bool True when all four signatures match.
	 */
	public static function self_test(): bool {
		$access = 'AKIAIOSFODNN7EXAMPLE';
		$secret = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
		$host   = 'examplebucket.s3.amazonaws.com'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- AWS's published Signature V4 test vector, not an offloaded asset.
		$time   = 1369353600; // 20130524T000000Z.

		$cases = array(
			array(
				'GET',
				'/test.txt',
				array(),
				array( 'Range' => 'bytes=0-9' ),
				self::EMPTY_HASH,
				'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
			),
			array(
				'PUT',
				'/test$file.text',
				array(),
				array(
					'Date'                => 'Fri, 24 May 2013 00:00:00 GMT',
					'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
				),
				hash( 'sha256', 'Welcome to Amazon S3.' ),
				'98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd',
			),
			array(
				'GET',
				'/',
				array( 'lifecycle' => '' ),
				array(),
				self::EMPTY_HASH,
				'fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543',
			),
			array(
				'GET',
				'/',
				array(
					'prefix'   => 'J',
					'max-keys' => '2',
				),
				array(),
				self::EMPTY_HASH,
				'34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7',
			),
		);

		foreach ( $cases as $case ) {
			$headers = self::sign( $case[0], $host, $case[1], $case[2], $case[3], $case[4], $access, $secret, 'us-east-1', 's3', $time );
			if ( ! hash_equals( $case[5], (string) substr( $headers['Authorization'], -64 ) ) ) {
				return false;
			}
		}

		return true;
	}
}
