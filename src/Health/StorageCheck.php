<?php
/**
 * Checks that the storage folder can't be downloaded, and moves it out of
 * the web root when it can.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Health;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Files\Scanner;
use Symelo\Backups\Jobs\JobManager;
use Symelo\Backups\Plugin;
use Symelo\Backups\Restore\Gateway;
use Symelo\Backups\Support\Lock;
use Symelo\Backups\Support\PrivateFolder;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * The storage folder in uploads is protected by .htaccess and web.config,
 * which nginx and some other servers ignore. This check requests a test
 * file from it the way anyone could; when the file loads, the folder moves
 * next to the web root (Storage::relocate()), where no web server
 * configuration serves it.
 *
 * Runs daily, from Site Health, and in the background soon after
 * activation, updates and visits to the plugin's screens when the last
 * result is old. The move waits until no job or restore is running.
 */
final class StorageCheck {

	const OPTION = 'symelo_backups_storage_check';
	const HOOK   = 'symelo_backups_storage_check';

	/**
	 * How long a result counts, by status.
	 */
	const TTL = array(
		'protected' => DAY_IN_SECONDS,
		'outside'   => DAY_IN_SECONDS,
		'unknown'   => 6 * HOUR_IN_SECONDS,
		'open'      => HOUR_IN_SECONDS,
	);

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
	 * Hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Run the check in the background soon (when the last result is old).
	 */
	public static function schedule(): void {
		if ( self::is_fresh( self::stored() ) || wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + 30, self::HOOK );
	}

	/**
	 * The last result, checked again when it's old.
	 *
	 * @return array{status: string, checked: int, problem: string, moved: int, from: string, to: string}
	 */
	public function status(): array {
		$stored = self::stored();
		return self::is_fresh( $stored ) ? $stored : $this->run();
	}

	/**
	 * The last result without checking.
	 *
	 * @return array{status: string, checked: int, problem: string, moved: int, from: string, to: string}
	 */
	public static function stored(): array {
		$stored = get_site_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'status'  => (string) ( $stored['status'] ?? '' ),
			'checked' => (int) ( $stored['checked'] ?? 0 ),
			'problem' => (string) ( $stored['problem'] ?? '' ),
			'moved'   => (int) ( $stored['moved'] ?? 0 ),
			'from'    => (string) ( $stored['from'] ?? '' ),
			'to'      => (string) ( $stored['to'] ?? '' ),
		);
	}

	/**
	 * Check the folder, move it when it's open (or when wp-config.php
	 * names another folder), and store the result.
	 *
	 * @return array{status: string, checked: int, problem: string, moved: int, from: string, to: string}
	 */
	public function run(): array {
		$result            = self::stored();
		$result['problem'] = '';

		if ( Storage::wants_chosen_folder() ) {
			$this->move( $result );
		}

		$result['status'] = $this->probe();
		if ( 'open' === $result['status'] && $this->move( $result ) ) {
			$result['status'] = $this->probe();
		}

		$result['checked'] = time();
		update_site_option( self::OPTION, $result );
		return $result;
	}

	/**
	 * Move the folder when nothing is using it.
	 *
	 * @param array<string, mixed> $result Result to update.
	 */
	private function move( array &$result ): bool {
		// A prepared or running restore reads its plan from the storage folder.
		if ( $this->plugin->jobs()->active() || null !== Gateway::session() ) {
			$result['problem'] = 'busy';
			return false;
		}

		$lock = new Lock( JobManager::LOCK_NAME );
		if ( ! $lock->acquire() ) {
			$result['problem'] = 'busy';
			return false;
		}
		$move = Storage::relocate();
		$lock->release();

		$result['problem'] = $move['problem'];
		if ( ! $move['moved'] ) {
			if ( '' !== $move['problem'] ) {
				$result['to'] = $move['to'];
			}
			return false;
		}

		$result['moved'] = time();
		$result['from']  = $move['from'];
		$result['to']    = $move['to'];

		/**
		 * Fires after the storage folder moved out of the web root.
		 *
		 * @param string $from Old folder.
		 * @param string $to   New folder.
		 */
		do_action( 'symelo_backups_storage_moved', $move['from'], $move['to'] );
		return true;
	}

	/**
	 * Request a test file from the storage folder.
	 *
	 * @return string protected, open, outside or unknown.
	 */
	private function probe(): string {
		$root = Storage::root();
		if ( Storage::is_private() && PrivateFolder::is_outside_web( $root ) ) {
			return 'outside';
		}

		$dir   = Storage::path( 'tmp' );
		$name  = 'access-test-' . strtolower( wp_generate_password( 12, false ) ) . '.txt';
		$token = wp_generate_password( 32, false );
		$url   = self::url( $dir . '/' . $name );
		if ( '' === $url || false === file_put_contents( $dir . '/' . $name, $token ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test file in our own folder.
			return '' === $url ? 'outside' : 'unknown';
		}

		$status = 'unknown';
		for ( $hop = 0; $hop < 4 && '' !== $url; $hop++ ) {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => 5,
					'redirection' => 0,
					'sslverify'   => false,
				)
			);
			if ( is_wp_error( $response ) ) {
				break;
			}
			$status = self::verdict( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ), $token );
			if ( 'redirect' !== $status ) {
				break;
			}
			// http to https, with or without www: ask again at the new address.
			$location = wp_remote_retrieve_header( $response, 'location' );
			$url      = self::redirect_target( $url, is_array( $location ) ? (string) end( $location ) : (string) $location );
			$status   = 'unknown';
		}
		wp_delete_file( $dir . '/' . $name );
		return $status;
	}

	/**
	 * What an answer to the request for the test file says. Only a clear
	 * refusal counts as protected: a login page, a maintenance page or a
	 * server error doesn't show what happens to the file otherwise.
	 *
	 * @param int    $code  HTTP status.
	 * @param string $body  Body.
	 * @param string $token Content of the test file.
	 * @return string open, protected, redirect or unknown.
	 */
	public static function verdict( int $code, string $body, string $token ): string {
		if ( $code >= 200 && $code < 300 && false !== strpos( $body, $token ) ) {
			return 'open';
		}
		if ( in_array( $code, array( 403, 404, 410 ), true ) ) {
			return 'protected';
		}
		return in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ? 'redirect' : 'unknown';
	}

	/**
	 * Where a redirect of the test file leads: the same file on the same
	 * site (the scheme and "www." may change), or '' for anything else.
	 *
	 * @param string $url      Address that was requested.
	 * @param string $location Location header.
	 */
	public static function redirect_target( string $url, string $location ): string {
		$from = wp_parse_url( $url );
		$to   = wp_parse_url( \WP_Http::make_absolute_url( $location, $url ) );
		if ( ! is_array( $from ) || ! is_array( $to ) || ! in_array( $to['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
			return '';
		}
		$host = static function ( array $parts ): string {
			return (string) preg_replace( '/^www\./', '', strtolower( (string) ( $parts['host'] ?? '' ) ) );
		};
		if ( '' === $host( $to ) || $host( $from ) !== $host( $to ) || basename( (string) ( $from['path'] ?? '' ) ) !== basename( (string) ( $to['path'] ?? '' ) ) ) {
			return '';
		}
		return $to['scheme'] . '://' . $to['host'] . ( isset( $to['port'] ) ? ':' . (int) $to['port'] : '' ) . $to['path'];
	}

	/**
	 * Public URL of a file in uploads, wp-content or the WordPress folder
	 * ('' when it has none).
	 *
	 * @param string $path File.
	 */
	private static function url( string $path ): string {
		if ( is_multisite() && ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			$uploads = wp_get_upload_dir();
			$site    = site_url();
			restore_current_blog();
		} else {
			$uploads = wp_get_upload_dir();
			$site    = site_url();
		}
		$path  = wp_normalize_path( $path );
		$pairs = array(
			array( (string) ( $uploads['basedir'] ?? '' ), (string) ( $uploads['baseurl'] ?? '' ) ),
			array( Scanner::content_dir(), content_url() ),
			array( Fs::wp_dir(), $site ),
		);
		foreach ( $pairs as $pair ) {
			$base = untrailingslashit( wp_normalize_path( $pair[0] ) );
			if ( '' !== $base && '' !== $pair[1] && 0 === strpos( $path, $base . '/' ) ) {
				return untrailingslashit( $pair[1] ) . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', substr( $path, strlen( $base ) + 1 ) ) ) );
			}
		}
		return '';
	}

	/**
	 * Whether a stored result is recent enough.
	 *
	 * @param array<string, mixed> $stored Result.
	 */
	private static function is_fresh( array $stored ): bool {
		$status = (string) ( $stored['status'] ?? '' );
		if ( ! isset( self::TTL[ $status ] ) ) {
			return false;
		}
		// Retry a move that waited for a job sooner.
		$ttl = 'open' === $status && 'busy' === ( $stored['problem'] ?? '' ) ? 10 * MINUTE_IN_SECONDS : self::TTL[ $status ];
		return time() - (int) ( $stored['checked'] ?? 0 ) < $ttl;
	}
}
