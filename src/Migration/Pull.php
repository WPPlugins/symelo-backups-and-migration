<?php
/**
 * Migration links: one site downloads a migration package from another.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Migration;

use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Backups\Catalog;
use Symelo\Backups\Backups\FileStreamer;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Jobs\Context;
use Symelo\Backups\Jobs\HandlerInterface;
use Symelo\Backups\Jobs\JobException;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Appends downloaded chunks to large local files.

/**
 * A migration link is one string the admin copies from the old site and
 * pastes into the new one:
 *
 *     symelo-migrate:{base64url JSON {v, site, url, id, expires, sig}}
 *
 * - On the old site, serve() answers admin-ajax.php?action=symelo_backups_pull
 *   (no login) with the files of that migration backup, with HTTP Range
 *   support. Each request carries a signature over (backup ID, file,
 *   expiry) derived from the link's signature, which is an HMAC with a key
 *   only the old site knows. Links expire after 48 hours, only migration
 *   backups are served, and only the files their manifest lists.
 * - On the new site, the "pull" job (run()) downloads the manifest and then
 *   every file in ranges into import/{id}/, resuming where it stopped,
 *   checks each file's SHA-256 and writes manifest.json last.
 */
final class Pull implements HandlerInterface {

	const ACTION = 'symelo_backups_pull';
	const PREFIX = 'symelo-migrate:';
	const TTL    = 172800;

	/**
	 * Bytes per request.
	 */
	const CHUNK = 16777216;

	/**
	 * Smallest request after errors: each one halves the size (a slow link
	 * may not get 16 MB through before the time limit), and requests that
	 * work let it grow again.
	 */
	const MIN_CHUNK = 262144;

	/**
	 * Network errors in a row before the pull fails.
	 */
	const MAX_ERRORS = 6;

	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register the download endpoint.
	 */
	public function register(): void {
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'serve' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'serve' ) );
	}

	/**
	 * A new migration link for a migration backup of this site.
	 *
	 * @param string $backup_id Backup ID.
	 * @return array{link: string, expires: int}
	 */
	public function create( string $backup_id ): array {
		$expires = time() + self::TTL;
		$data    = array(
			'v'       => 1,
			'site'    => $this->plugin->backups()->site_info()['home'],
			'url'     => admin_url( 'admin-ajax.php' ),
			'id'      => $backup_id,
			'expires' => $expires,
			'sig'     => $this->link_signature( $backup_id, $expires ),
		);
		// The package key of a package it encrypts: the link already gives
		// the whole package, and with the key the other site imports it
		// without asking. Older versions ignore it.
		$key = MigrationService::package_key( $backup_id );
		if ( '' !== $key ) {
			$data['key'] = $key;
		}
		$json = (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES );
		return array(
			'link'    => self::PREFIX . rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of the link.
			'expires' => $expires,
		);
	}

	/**
	 * A new migration link (string only).
	 *
	 * @param string $backup_id Backup ID.
	 */
	public function link( string $backup_id ): string {
		return $this->create( $backup_id )['link'];
	}

	/**
	 * Why a pasted link can't be used (also shown by admin.js before the
	 * form is sent): empty, url, notLink, damaged, expired (with %s: date).
	 *
	 * @return array<string, string>
	 */
	public static function messages(): array {
		return array(
			'empty'   => __( 'Paste the migration link from the other site. It starts with "symelo-migrate:".', 'symelo-backups-and-migration' ),
			'url'     => __( 'This is a web address, not a migration link. On the other site, open Backups → Migration, create a migration package (or click "Get link" next to one) and copy the link that starts with "symelo-migrate:".', 'symelo-backups-and-migration' ),
			'notLink' => __( 'This isn\'t a migration link. A migration link starts with "symelo-migrate:": copy it from Backups → Migration on the other site.', 'symelo-backups-and-migration' ),
			'damaged' => __( 'This migration link is incomplete or damaged: the part after "symelo-migrate:" can\'t be read. It was probably cut off while copying. Copy the whole link again with the Copy button on the other site.', 'symelo-backups-and-migration' ),
			/* translators: %s: date and time */
			'expired' => __( 'This migration link expired on %s (links work for 48 hours). On the other site, click "Get link" next to the package under Migration → Packages on this server, and paste the new link.', 'symelo-backups-and-migration' ),
		);
	}

	/**
	 * Clean a link as pasted: whitespace and invisible characters that
	 * copying adds (line breaks, non-breaking and zero-width spaces), quotes,
	 * angle brackets or punctuation around it, and the prefix in any case.
	 *
	 * @param string $link Link as pasted.
	 */
	public static function normalize( string $link ): string {
		$clean = preg_replace( '/[\s\x{00A0}\x{1680}\x{180E}\x{2000}-\x{200D}\x{2028}\x{2029}\x{202F}\x{205F}\x{2060}\x{3000}\x{FEFF}]+/u', '', $link );
		if ( ! is_string( $clean ) ) {
			// Not valid UTF-8: plain ASCII whitespace only.
			$clean = (string) preg_replace( '/\s+/', '', $link );
		}
		$trimmed = preg_replace( '/^[\p{Pi}\p{Pf}"\'`<(\[{]+|[\p{Pi}\p{Pf}"\'`>)\]}.,;!?]+$/u', '', $clean );
		if ( is_string( $trimmed ) ) {
			$clean = $trimmed;
		}
		if ( 0 === stripos( $clean, self::PREFIX ) ) {
			$clean = self::PREFIX . substr( $clean, strlen( self::PREFIX ) );
		}
		return $clean;
	}

	/**
	 * Decode and check a migration link. Accepts the link as made by
	 * create() ("symelo-migrate:" and base64url JSON), with the clean-ups of
	 * normalize(), and the encoded part alone. Errors say what is wrong:
	 * symelo_backups_no_link, symelo_backups_not_a_link, symelo_backups_link_damaged,
	 * symelo_backups_link_expired.
	 *
	 * @param string $link Link as pasted.
	 * @return array{site: string, url: string, id: string, expires: int, sig: string, key: string}|\WP_Error key: the package key of an encrypted package, or ''.
	 */
	public static function parse( string $link ) {
		$messages = self::messages();
		$link     = self::normalize( $link );
		if ( '' === $link ) {
			return new \WP_Error( 'symelo_backups_no_link', $messages['empty'], array( 'status' => 400 ) );
		}

		if ( 0 === strpos( $link, self::PREFIX ) ) {
			$encoded = substr( $link, strlen( self::PREFIX ) );
		} elseif ( preg_match( '/^[A-Za-z0-9_+\/-]{40,}={0,2}$/', $link ) ) {
			$encoded = $link; // Only the part after "symelo-migrate:" was copied.
		} elseif ( preg_match( '#^https?://#i', $link ) ) {
			return new \WP_Error( 'symelo_backups_not_a_link', $messages['url'], array( 'status' => 400 ) );
		} else {
			return new \WP_Error( 'symelo_backups_not_a_link', $messages['notLink'], array( 'status' => 400 ) );
		}

		$damaged = $messages['damaged'];
		$encoded = rtrim( strtr( $encoded, '-_', '+/' ), '=' );
		$json    = '' !== $encoded ? base64_decode( $encoded . str_repeat( '=', ( 4 - strlen( $encoded ) % 4 ) % 4 ), true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Counterpart of create().
		$data    = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'symelo_backups_link_damaged', $damaged, array( 'status' => 400 ) );
		}

		$url  = (string) ( $data['url'] ?? '' );
		$site = (string) ( $data['site'] ?? '' );
		$id   = (string) ( $data['id'] ?? '' );
		$sig  = (string) ( $data['sig'] ?? '' );
		if ( 1 !== (int) ( $data['v'] ?? 1 ) ) {
			return new \WP_Error( 'symelo_backups_link_damaged', __( 'This migration link was made by a newer version of Symelo Backups and Migration. Update the plugin on this site, then paste the link again.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}
		// The form of the address only; whether it can be reached is check()'s job.
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) || '' === (string) ( $parts['host'] ?? '' ) || '/admin-ajax.php' !== substr( (string) ( $parts['path'] ?? '' ), -15 ) ) {
			return new \WP_Error(
				'symelo_backups_link_damaged',
				sprintf(
					/* translators: %s: address found in the link */
					__( 'The address of the other site in this migration link isn\'t valid (%s). Copy the whole link again, or make a new one on the other site.', 'symelo-backups-and-migration' ),
					'' !== $url ? $url : '—'
				),
				array( 'status' => 400 )
			);
		}
		if ( ! Storage::is_backup_id( $id ) || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
			return new \WP_Error( 'symelo_backups_link_damaged', $damaged, array( 'status' => 400 ) );
		}

		$key = is_string( $data['key'] ?? null ) ? (string) $data['key'] : '';
		if ( '' !== $key && ! preg_match( '/^[A-Za-z0-9]{16,128}$/', $key ) ) {
			return new \WP_Error( 'symelo_backups_link_damaged', $damaged, array( 'status' => 400 ) );
		}

		$expires = (int) ( $data['expires'] ?? 0 );
		if ( $expires < time() ) {
			return new \WP_Error(
				'symelo_backups_link_expired',
				sprintf( $messages['expired'], (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $expires ) ),
				array( 'status' => 400 )
			);
		}

		return array(
			'site'    => esc_url_raw( '' !== $site ? $site : (string) preg_replace( '#/wp-admin/admin-ajax\.php$#', '', $url ) ),
			'url'     => $url,
			'id'      => $id,
			'expires' => $expires,
			'sig'     => $sig,
			'key'     => $key,
		);
	}

	/**
	 * Ask the other site for the first byte of the package's manifest, so a
	 * link it refuses or a site that can't be reached is reported before a
	 * pull starts.
	 *
	 * @param array{site: string, url: string, id: string, expires: int, sig: string} $link Parsed link.
	 * @return true|\WP_Error
	 */
	public static function check( array $link ) {
		$url  = self::file_url( $link['url'], $link['id'], 'manifest.json', $link['expires'], $link['sig'] );
		$args = array(
			'timeout'             => 20,
			'redirection'         => 2,
			'headers'             => array( 'Range' => 'bytes=0-0' ),
			'limit_response_size' => 65536,
		);
		$host = (string) wp_parse_url( $link['url'], PHP_URL_HOST );
		if ( ! wp_http_validate_url( $link['url'] ) && ! apply_filters( 'symelo_backups_pull_allow_private_urls', false, $url ) ) {
			return new \WP_Error(
				'symelo_backups_site_unreachable',
				sprintf(
					/* translators: %s: host name of the other site */
					__( 'This site can\'t reach %s: the name can\'t be found, or it points to a private network address. Check that the other site is online at that address. (Between two sites on the same private network, a developer can allow this with the symelo_backups_pull_allow_private_urls filter.)', 'symelo-backups-and-migration' ),
					$host
				),
				array( 'status' => 400 )
			);
		}

		$response = self::remote_get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'symelo_backups_site_unreachable',
				sprintf(
					/* translators: 1: host name of the other site, 2: error message */
					__( 'This site couldn\'t connect to %1$s to download the package: %2$s Check that the other site is online and that this server can reach it (a firewall, a security plugin or a "coming soon" page can block it).', 'symelo-backups-and-migration' ),
					$host,
					rtrim( $response->get_error_message(), '.' ) . '.'
				),
				array( 'status' => 400 )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code || 206 === $code ) {
			return true;
		}
		$error = self::refusal( $code, (string) wp_remote_retrieve_header( $response, 'x-symelo-pull-error' ), trim( (string) wp_remote_retrieve_body( $response ) ), $host );
		return new \WP_Error( 'symelo_backups_link_refused', $error, array( 'status' => 400 ) );
	}

	/**
	 * What an answer of the other site that isn't a file means.
	 *
	 * @param int    $code   HTTP status.
	 * @param string $reason X-Symelo-Pull-Error (sites with version 1.0.1 or newer).
	 * @param string $body   Response body.
	 * @param string $host   Host of the other site.
	 */
	private static function refusal( int $code, string $reason, string $body, string $host ): string {
		if ( 'expired' === $reason ) {
			return __( 'The other site says this migration link has expired (links work for 48 hours). On the other site, click "Get link" next to the package under Migration → Packages on this server, and paste the new link.', 'symelo-backups-and-migration' );
		}
		if ( 403 === $code && '' === $reason && '' !== $body ) {
			// Our refusals have no body: this 403 page comes from a firewall or security plugin.
			/* translators: %s: host name of the other site */
			return sprintf( __( '%s (or a firewall or security plugin in front of it) blocked the request with HTTP status 403. Allow requests to wp-admin/admin-ajax.php?action=symelo_backups_pull during the move, or download the package files there and upload them here instead.', 'symelo-backups-and-migration' ), $host );
		}
		if ( 403 === $code ) {
			return __( 'The other site refused this migration link because its signature doesn\'t match. The link was changed or cut off while copying, or the other site\'s security keys changed after the link was made. On the other site, click "Get link" next to the package and paste the new link.', 'symelo-backups-and-migration' );
		}
		if ( 404 === $code ) {
			return __( 'The other site doesn\'t have this migration package any more. Create a new migration package there and paste its link.', 'symelo-backups-and-migration' );
		}
		if ( 400 === $code && '0' === $body ) {
			/* translators: %s: host name of the other site */
			return sprintf( __( '%s didn\'t recognise the request. Check that Symelo Backups and Migration is installed and active on the other site.', 'symelo-backups-and-migration' ), $host );
		}
		if ( 401 === $code ) {
			/* translators: %s: host name of the other site */
			return sprintf( __( '%s asks for a password (HTTP authentication), so this site can\'t download from it. Allow wp-admin/admin-ajax.php without the password during the move, or upload the package files instead.', 'symelo-backups-and-migration' ), $host );
		}
		if ( 503 === $code ) {
			/* translators: %s: host name of the other site */
			return sprintf( __( '%s is in maintenance mode or overloaded (HTTP status 503). Try again in a few minutes.', 'symelo-backups-and-migration' ), $host );
		}
		/* translators: 1: host name of the other site, 2: HTTP status code */
		return sprintf( __( '%1$s answered with HTTP status %2$d instead of the package.', 'symelo-backups-and-migration' ), $host, $code );
	}

	/**
	 * URL of one file of the package on the other site.
	 *
	 * @param string $endpoint       admin-ajax.php of the other site.
	 * @param string $id             Backup ID.
	 * @param string $name           File name.
	 * @param int    $expires        Expiry.
	 * @param string $link_signature Link signature.
	 */
	private static function file_url( string $endpoint, string $id, string $name, int $expires, string $link_signature ): string {
		return add_query_arg(
			array(
				'action'  => self::ACTION,
				'id'      => rawurlencode( $id ),
				'file'    => rawurlencode( $name ),
				'expires' => $expires,
				'sig'     => self::file_signature( $link_signature, $id, $name, $expires ),
			),
			$endpoint
		);
	}

	/**
	 * GET a URL of the other site (filters: symelo_backups_pull_request_args,
	 * symelo_backups_pull_allow_private_urls).
	 *
	 * @param string               $url  URL.
	 * @param array<string, mixed> $args wp_remote_get() arguments.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function remote_get( string $url, array $args ) {
		/**
		 * Arguments of the requests that pull a migration package.
		 *
		 * @param array<string, mixed> $args wp_remote_get() arguments.
		 * @param string               $url  Request URL.
		 */
		$args = (array) apply_filters( 'symelo_backups_pull_request_args', $args, $url );

		/**
		 * Whether pulls may reach private and local addresses (e.g. between two
		 * sites on the same internal network). Off by default.
		 *
		 * @param bool   $allow Allow.
		 * @param string $url   Request URL.
		 */
		if ( apply_filters( 'symelo_backups_pull_allow_private_urls', false, $url ) ) {
			return wp_remote_get( $url, $args );
		}
		return wp_safe_remote_get( $url, $args );
	}

	/**
	 * Serve a file of a migration backup to another site.
	 */
	public function serve(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authenticated by the link's HMAC signature (the requester is another site, not a user).
		$id      = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$file    = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
		$expires = isset( $_GET['expires'] ) ? absint( $_GET['expires'] ) : 0;
		$sig     = isset( $_GET['sig'] ) ? sanitize_text_field( wp_unslash( $_GET['sig'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		nocache_headers();
		// Refusals say why in X-Symelo-Pull-Error (expired, signature,
		// not_found, invalid), so the other site can explain the problem.
		if ( ! Storage::is_backup_id( $id ) || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) || ! BackupService::is_file_name( $file ) ) {
			self::refuse( 403, 'invalid' );
		}
		if ( $expires < time() ) {
			self::refuse( 403, 'expired' );
		}
		$expected = self::file_signature( $this->link_signature( $id, $expires ), $id, $file, $expires );
		if ( $expires > time() + self::TTL + 300 || ! hash_equals( $expected, $sig ) ) {
			self::refuse( 403, 'signature' );
		}

		$manifest = $this->plugin->backups()->catalog()->local_manifest( $id );
		if ( null === $manifest || 'migration' !== ( $manifest['type'] ?? '' ) || ! Catalog::has_file( $manifest, $file ) ) {
			self::refuse( 404, 'not_found' );
		}

		$path = Storage::backup_dir( $id ) . '/' . $file;
		if ( is_link( $path ) || ! is_file( $path ) ) {
			self::refuse( 404, 'not_found' );
		}
		FileStreamer::send( $path, $file, 'manifest.json' === $file ? 'application/json' : 'application/octet-stream' );
	}

	/**
	 * Pull job: work until the slice ends.
	 *
	 * @param Context $context Job context.
	 */
	public function run( Context $context ): bool {
		$id = (string) $context->option( 'id', '' );
		if ( ! Storage::is_backup_id( $id ) ) {
			throw new JobException( esc_html__( 'The migration link is invalid.', 'symelo-backups-and-migration' ) );
		}
		$context->set( 'backup_id', $id );
		$dir = Storage::path( 'import' ) . '/' . $id;
		if ( ! Fs::mkdir( $dir ) ) {
			throw new JobException( esc_html__( 'The import folder could not be created. Check the free disk space and permissions.', 'symelo-backups-and-migration' ) );
		}

		// 1. The manifest.
		$manifest_tmp = $context->tmp( 'manifest.json' );
		if ( ! $context->get( 'manifest_ok' ) ) {
			$done = $this->download( $context, 'manifest.json', $manifest_tmp, -1, 52428800 );
			if ( ! $done ) {
				return false;
			}
			$manifest = Catalog::read_manifest( $manifest_tmp );
			if ( null === $manifest || $manifest['id'] !== $id ) {
				throw new JobException( esc_html__( 'The other site sent an invalid package description (manifest).', 'symelo-backups-and-migration' ) );
			}

			$needed = 0;
			foreach ( Catalog::file_info( $manifest ) as $name => $info ) {
				$needed += max( 0, $info['size'] - ( is_file( $dir . '/' . $name ) ? Fs::size( $dir . '/' . $name ) : Fs::size( $dir . '/' . $name . '.part' ) ) );
			}
			$free = Storage::free_space();
			if ( null !== $free && $free < $needed + 52428800 ) {
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: 1: size needed, 2: free space */
							__( 'There isn\'t enough free disk space for the package: %1$s is needed and %2$s is free.', 'symelo-backups-and-migration' ),
							size_format( $needed ),
							size_format( $free )
						)
					)
				);
			}

			$context->set( 'manifest_ok', true );
			$context->set( 'files', array_keys( Catalog::file_info( $manifest ) ) );
			$context->set( 'file_count', count( Catalog::file_info( $manifest ) ) );
			$context->set( 'total', Catalog::size_of( $manifest ) );
			$context->set( 'transfer', array() );
			$context->log( sprintf( 'Pulling package %1$s from %2$s (%3$s).', $id, (string) $context->option( 'site', '' ), size_format( Catalog::size_of( $manifest ) ) ) );
			$context->checkpoint();
		}

		$manifest = Catalog::read_manifest( $manifest_tmp );
		if ( null === $manifest ) {
			throw new JobException( esc_html__( 'The package description was lost. Please start the pull again.', 'symelo-backups-and-migration' ) );
		}
		$info = Catalog::file_info( $manifest );

		// 2. The data files.
		$files = (array) $context->get( 'files', array() );
		while ( $files ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}
			$name     = (string) $files[0];
			$expected = $info[ $name ];
			$final    = $dir . '/' . $name;

			if ( is_file( $final ) && Fs::size( $final ) === $expected['size'] ) {
				array_shift( $files );
				$context->set( 'files', $files );
				continue;
			}

			$done = $this->download( $context, $name, $final, $expected['size'], 0 );
			if ( ! $done ) {
				return false;
			}

			// Check it at the start of a slice when it is big.
			if ( $context->time_left() < 1 + Fs::size( $final . '.part' ) / 157286400 && $context->elapsed() > 1 ) {
				return false;
			}
			if ( '' !== $expected['sha256'] && ! hash_equals( $expected['sha256'], (string) hash_file( 'sha256', $final . '.part' ) ) ) {
				Fs::delete( $final . '.part' );
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: %s: file name */
							__( 'The downloaded file %s is damaged (its checksum doesn\'t match). Please pull the package again.', 'symelo-backups-and-migration' ),
							$name
						)
					)
				);
			}
			Fs::delete( $final );
			if ( ! Fs::rename( $final . '.part', $final ) ) {
				throw new JobException( esc_html__( 'A downloaded file could not be saved. Check the free disk space.', 'symelo-backups-and-migration' ) );
			}
			$context->worked();
			array_shift( $files );
			$context->set( 'files', $files );
			$context->set( 'transfer', array() );
			$context->checkpoint();
		}

		// 3. The package key from the link, then the manifest last: the package is complete.
		$key_enc = (string) $context->option( 'key_enc', '' );
		if ( '' !== $key_enc && ! Fs::write_json( $dir . '/' . MigrationService::KEY_FILE, array( 'key_enc' => $key_enc ) ) ) {
			throw new JobException( esc_html__( 'The package could not be saved. Check the free disk space.', 'symelo-backups-and-migration' ) );
		}
		if ( ! copy( $manifest_tmp, $dir . '/manifest.json.tmp' ) || ! Fs::rename( $dir . '/manifest.json.tmp', $dir . '/manifest.json' ) ) {
			throw new JobException( esc_html__( 'The package could not be saved. Check the free disk space.', 'symelo-backups-and-migration' ) );
		}

		$context->result(
			array(
				'backup_id' => $id,
				'site_home' => (string) ( $manifest['site']['home'] ?? '' ),
				'size'      => Catalog::size_of( $manifest ),
				'encrypted' => ! empty( $manifest['encryption'] ),
			)
		);
		$context->log( 'Package complete.' );
		$context->progress( 100, 'done', __( 'Package downloaded', 'symelo-backups-and-migration' ) );
		return true;
	}

	/**
	 * Partial downloads stay in import/ so a new pull can resume them.
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void {
	}

	/**
	 * Download (more of) a file into "{$local}.part" (or $local directly
	 * for small files with $max_size > 0).
	 *
	 * @param Context $context  Context.
	 * @param string  $name     Remote file name.
	 * @param string  $local    Local file.
	 * @param int     $size     Expected size (-1: unknown, read the whole file at once).
	 * @param int     $max_size Maximum size for whole-file downloads.
	 * @return bool Whether the file is complete (in .part for sized files).
	 * @throws JobException On errors.
	 */
	private function download( Context $context, string $name, string $local, int $size, int $max_size ): bool {
		$part     = $size < 0 ? $local : $local . '.part';
		$received = $size < 0 ? 0 : Fs::size( $part );
		if ( $size >= 0 && $received > $size ) {
			Fs::delete( $part );
			$received = 0;
		}

		while ( $size < 0 || $received < $size ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}
			if ( $context->time_left() < 3 && $context->has_worked() ) {
				return false;
			}

			$end   = $size < 0 ? -1 : min( $size - 1, $received + $this->chunk_size( $context ) - 1 );
			$chunk = $context->tmp( 'chunk' );
			Fs::delete( $chunk );

			$count  = (int) $context->get( 'file_count', 0 );
			$number = $count - count( (array) $context->get( 'files', array() ) ) + 1;
			$label  = $size >= 0 && $count > 0 && $number >= 1 && $number <= $count
				? sprintf(
					/* translators: 1: file number, 2: number of files, 3: file name, 4: bytes received, 5: file size */
					__( 'Downloading file %1$d of %2$d: %3$s (%4$s of %5$s)', 'symelo-backups-and-migration' ),
					$number,
					$count,
					$name,
					size_format( $received ),
					size_format( $size )
				)
				: sprintf(
					/* translators: 1: file name, 2: bytes received, 3: total size */
					__( 'Downloading %1$s (%2$s of %3$s)', 'symelo-backups-and-migration' ),
					$name,
					size_format( $received ),
					size_format( max( 0, $size ) )
				);
			$context->progress( $this->percent( $context, $received ), 'pull', $label );

			$started  = microtime( true );
			$response = $this->request( $context, $name, $chunk, $received, $end, $size >= 0 ? $size : $max_size );
			$context->worked();
			if ( is_wp_error( $response ) ) {
				$this->network_error( $context, $response->get_error_message() );
				return false;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 403 === $code || 404 === $code ) {
				throw new JobException( esc_html( self::refusal( $code, (string) wp_remote_retrieve_header( $response, 'x-symelo-pull-error' ), '', (string) wp_parse_url( (string) $context->option( 'url', '' ), PHP_URL_HOST ) ) ) );
			}
			if ( 206 !== $code && 200 !== $code ) {
				/* translators: %d: HTTP status code */
				$this->network_error( $context, sprintf( __( 'The other site answered with HTTP status %d.', 'symelo-backups-and-migration' ), $code ) );
				return false;
			}

			if ( $size < 0 ) {
				// Whole small file (the manifest).
				if ( 200 !== $code && 206 !== $code ) {
					return false;
				}
				if ( ! Fs::rename( $chunk, $local ) ) {
					throw new JobException( esc_html__( 'A downloaded file could not be saved. Check the free disk space.', 'symelo-backups-and-migration' ) );
				}
				$context->set( 'errors', 0 );
				return true;
			}

			// A server that ignores Range sends the whole file: only usable from the start.
			if ( 200 === $code && 0 !== $received ) {
				throw new JobException( esc_html__( 'The other site doesn\'t support resuming downloads. Pull the package again from the start.', 'symelo-backups-and-migration' ) );
			}
			if ( 206 === $code ) {
				$range = (string) wp_remote_retrieve_header( $response, 'content-range' );
				if ( ! preg_match( '#^bytes (\d+)-(\d+)/(\d+)$#', trim( $range ), $matches ) || (int) $matches[1] !== $received || (int) $matches[2] > $end || (int) $matches[3] !== $size ) {
					throw new JobException( esc_html__( 'The file on the other site changed during the download. Create a new migration package there and pull again.', 'symelo-backups-and-migration' ) );
				}
			}

			$bytes = Fs::size( $chunk );
			if ( 0 === $bytes ) {
				$this->network_error( $context, __( 'The other site sent no data.', 'symelo-backups-and-migration' ) );
				return false;
			}
			$this->append( $part, $chunk, $received );
			Fs::delete( $chunk );
			$received = Fs::size( $part );
			$context->set( 'errors', 0 );
			if ( $context->get( 'chunk' ) && microtime( true ) - $started < 10 ) {
				$context->set( 'chunk', min( self::CHUNK, 2 * $this->chunk_size( $context ) ) );
			}
		}
		return true;
	}

	/**
	 * Bytes to ask for in one request.
	 *
	 * @param Context $context Context.
	 */
	private function chunk_size( Context $context ): int {
		return max( self::MIN_CHUNK, min( self::CHUNK, (int) $context->get( 'chunk', self::CHUNK ) ) );
	}

	/**
	 * Request a byte range of a file.
	 *
	 * @param Context $context  Context.
	 * @param string  $name     File name.
	 * @param string  $target   File to stream the body into.
	 * @param int     $start    First byte.
	 * @param int     $end      Last byte (-1: whole file).
	 * @param int     $max_size Size of the whole file (ranges from the start may get it all), or the limit for a whole-file download (0: none).
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( Context $context, string $name, string $target, int $start, int $end, int $max_size ) {
		$expires = (int) $context->option( 'expires', 0 );
		$id      = (string) $context->option( 'id', '' );
		$link    = Crypto::decrypt( (string) $context->option( 'sig_enc', '' ) );
		if ( null === $link || '' === $link ) {
			throw new JobException( esc_html__( 'The migration link can\'t be read anymore (the site\'s security keys changed). Paste the link again.', 'symelo-backups-and-migration' ) );
		}

		$url  = self::file_url( (string) $context->option( 'url', '' ), $id, $name, $expires, $link );
		$args = array(
			'timeout'     => max( 10, min( 300, (int) floor( $context->time_left() ) + 30 ) ),
			'redirection' => 2,
			'stream'      => true,
			'filename'    => $target,
			'headers'     => $end >= 0 ? array( 'Range' => sprintf( 'bytes=%d-%d', $start, $end ) ) : array(),
		);
		if ( $end >= 0 ) {
			// Never more than the range asked for (from the start, the whole
			// file, for sources that ignore Range): a hostile source could
			// otherwise stream without end and fill this server's disk.
			$args['limit_response_size'] = 0 === $start ? max( $end + 1, $max_size ) : $end - $start + 1;
		} elseif ( $max_size > 0 ) {
			$args['limit_response_size'] = $max_size;
		}
		return self::remote_get( $url, $args );
	}

	/**
	 * Append a downloaded chunk to the partial file.
	 *
	 * @param string $part     Partial file.
	 * @param string $chunk    Chunk file.
	 * @param int    $received Bytes the partial file has.
	 * @throws JobException On write errors.
	 */
	private function append( string $part, string $chunk, int $received ): void {
		$out = Fs::open_append( $part, $received );
		$in  = Fs::open_read( $chunk );
		try {
			if ( null === $in ) {
				throw new JobException( esc_html__( 'A downloaded chunk could not be read.', 'symelo-backups-and-migration' ) );
			}
			$copied = stream_copy_to_stream( $in, $out );
			if ( false === $copied || Fs::size( $chunk ) !== $copied ) {
				throw new JobException( esc_html__( 'Writing the downloaded package failed. The disk may be full.', 'symelo-backups-and-migration' ) );
			}
			fflush( $out );
		} finally {
			Fs::close( $in );
			Fs::close( $out );
		}
	}

	/**
	 * A temporary network problem: retry later, fail after several.
	 *
	 * @param Context $context Context.
	 * @param string  $message Error.
	 * @throws JobException After too many errors in a row.
	 */
	private function network_error( Context $context, string $message ): void {
		$errors = (int) $context->get( 'errors', 0 ) + 1;
		$context->set( 'errors', $errors );
		$context->set( 'chunk', max( self::MIN_CHUNK, intdiv( $this->chunk_size( $context ), 2 ) ) );
		if ( $errors >= self::MAX_ERRORS ) {
			throw new JobException(
				esc_html(
					sprintf(
						/* translators: %s: error message */
						__( 'The package could not be downloaded from the other site: %s', 'symelo-backups-and-migration' ),
						$message
					)
				)
			);
		}
		$wait = min( 120, 2 ** $errors );
		$context->log( sprintf( 'Download error (%1$s); retrying in %2$d seconds.', $message, $wait ), 'warning' );
		$context->delay_until( microtime( true ) + $wait );
	}

	/**
	 * Overall progress.
	 *
	 * @param Context $context  Context.
	 * @param int     $received Bytes of the current file.
	 */
	private function percent( Context $context, int $received ): float {
		$total = (int) $context->get( 'total', 0 );
		if ( $total <= 0 ) {
			return 1;
		}
		$id   = (string) $context->option( 'id', '' );
		$dir  = Storage::path( 'import' ) . '/' . $id;
		$done = 0;
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			if ( '.part' !== substr( (string) $file, -5 ) && 'manifest.json' !== basename( (string) $file ) ) {
				$done += Fs::size( (string) $file );
			}
		}
		return min( 99, 100 * ( $done + $received ) / $total );
	}

	/**
	 * The link signature: HMAC over (backup ID, expiry) with a key derived
	 * from this site's signing key.
	 *
	 * @param string $backup_id Backup ID.
	 * @param int    $expires   Expiry.
	 */
	private function link_signature( string $backup_id, int $expires ): string {
		$key = hash_hmac( 'sha256', 'symelo-backups-pull', $this->plugin->settings()->signing_key(), true );
		return hash_hmac( 'sha256', 'pull|' . $backup_id . '|' . $expires, $key );
	}

	/**
	 * The signature of one request: HMAC over (backup ID, file, expiry)
	 * keyed with the link signature, so a request URL that ends up in a log
	 * can't be used for another file.
	 *
	 * @param string $link_signature Link signature.
	 * @param string $backup_id      Backup ID.
	 * @param string $file           File name.
	 * @param int    $expires        Expiry.
	 */
	private static function file_signature( string $link_signature, string $backup_id, string $file, int $expires ): string {
		return hash_hmac( 'sha256', $backup_id . '|' . $file . '|' . $expires, $link_signature );
	}

	/**
	 * End the request with an error status and its reason, nothing else.
	 *
	 * @param int    $status HTTP status.
	 * @param string $reason expired, signature, not_found or invalid.
	 */
	private static function refuse( int $status, string $reason ): void {
		status_header( $status );
		header( 'X-Symelo-Pull-Error: ' . $reason );
		exit;
	}
}
