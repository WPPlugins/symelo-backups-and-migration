<?php
/**
 * Self-test of the backup formats on this server.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Health;

use Symelo\Backups\Database\WpDb;
use Symelo\Backups\Destinations\Support\SigV4;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Format\Diagnostics as FormatDiagnostics;
use Symelo\Backups\Format\SearchReplace;
use Symelo\Backups\Restorer\Paths;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Runs Format\Diagnostics (path checks, encryption, blocks, damage
 * detection, archives, the file index and manifest, search-replace, and a
 * dump and import of temporary tables), the restorer's folder layouts
 * (layout_and_config) and the AWS Signature V4 self-test,
 * for the REST API (POST /symelo-backups/v1/self-test) and WP-CLI
 * (wp symelo-backups self-test). Takes 10 to 30 seconds.
 */
final class Diagnostics {

	/**
	 * Run every check.
	 *
	 * @return array{passed: bool, checks: array<int, array{check: string, ok: bool, message: string, ms: int}>, sigv4: bool|null, errors: string[]}
	 */
	public static function self_test(): array {
		global $wpdb;

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- The self-test can take a few minutes; the function may be disabled.
		}
		wp_raise_memory_limit( 'symelo_backups' );

		$errors = array();
		$checks = array();
		if ( class_exists( FormatDiagnostics::class ) ) {
			try {
				$checks = FormatDiagnostics::run( Storage::path( 'tmp' ), new WpDb(), (string) $wpdb->base_prefix );
			} catch ( \Throwable $e ) {
				$errors[] = Message::of( $e );
			}
		} else {
			$errors[] = __( 'The format self-test isn\'t available in this copy of the plugin.', 'symelo-backups-and-migration' );
		}

		$checks[] = self::check( 'layout_and_config', array( __CLASS__, 'test_layout_and_config' ) );

		$sigv4 = null;
		if ( class_exists( SigV4::class ) && method_exists( SigV4::class, 'self_test' ) ) {
			try {
				$sigv4 = (bool) SigV4::self_test();
			} catch ( \Throwable $e ) {
				$sigv4    = false;
				$errors[] = Message::of( $e );
			}
			if ( ! $sigv4 ) {
				$errors[] = __( 'The Amazon S3 request signing check failed.', 'symelo-backups-and-migration' );
			}
		}

		$passed = ! $errors && (bool) $checks;
		foreach ( $checks as $check ) {
			if ( empty( $check['ok'] ) ) {
				$passed = false;
			}
		}

		return array(
			'passed' => $passed,
			'checks' => array_values( $checks ),
			'sigv4'  => $sigv4,
			'errors' => $errors,
		);
	}

	/**
	 * Run one check (the same result shape as Format\Diagnostics).
	 *
	 * @param string   $name Check name.
	 * @param callable $test Returns a message; throws on failure.
	 * @return array{check: string, ok: bool, message: string, ms: int}
	 */
	private static function check( string $name, callable $test ): array {
		$start = microtime( true );
		try {
			$message = (string) $test();
			$ok      = true;
		} catch ( \Throwable $e ) {
			$message = Message::of( $e );
			$ok      = false;
		}
		return array(
			'check'   => $name,
			'ok'      => $ok,
			'message' => $message,
			'ms'      => (int) round( ( microtime( true ) - $start ) * 1000 ),
		);
	}

	/**
	 * The restorer maps a Bedrock-style layout.
	 *
	 * @throws \RuntimeException When a check fails.
	 */
	public static function test_layout_and_config(): string {
		$paths = new Paths(
			'/srv/site/web/wp',
			array(
				'core_dir'    => 'wp',
				'content_dir' => 'app',
				'plugins_dir' => 'app/plugins',
				'themes_dir'  => 'app/themes',
				'uploads_dir' => 'app/uploads',
			)
		);
		self::assert( $paths->fits() && '/srv/site/web' === $paths->root() && '/srv/site/web/wp' === $paths->wp(), 'The restorer misplaces a Bedrock-style layout.' );
		$expect = array(
			'wp/wp-admin/index.php'  => 'core',
			'wp/index.php'           => 'core',
			'wp/wp-config.php'       => 'config',
			'app/plugins/a/a.php'    => 'plugins',
			'app/uploads/2026/a.jpg' => 'uploads',
			'app/mu-plugins/m.php'   => 'others',
			'index.php'              => '',
			'config/application.php' => '',
		);
		foreach ( $expect as $rel => $component ) {
			self::assert( $component === $paths->component( $rel ), 'The restorer sorts ' . $rel . ' wrongly.' );
		}
		self::assert( $paths->is_protected( 'wp/wp-config.php' ) && ! ( new Paths( '/srv/site/web', array( 'core_dir' => 'wp' ) ) )->fits(), 'The restorer protects or checks the layout wrongly.' );
		$usual = new Paths( '/var/www/html', array() );
		self::assert( '/var/www/html' === $usual->root() && 'core' === $usual->component( 'wp-admin/a.php' ) && 'config' === $usual->component( 'wp-config.php' ) && 'plugins' === $usual->component( 'wp-content/plugins/a/a.php' ) && 'others' === $usual->component( 'old/x.php' ), 'The usual layout is sorted wrongly.' );
		self::assert( '/srv/site/web/' === SearchReplace::file_root( '/srv/site/web/wp/', 'wp' ) && '/var/www/' === SearchReplace::file_root( '/var/www/', '' ), 'file_root() is wrong.' );

		if ( '' === Fs::core_dir() ) {
			return sprintf( 'Archive paths start in the WordPress folder (%s). The restorer\'s layouts check out.', Fs::root() );
		}
		return sprintf( 'Archive paths start in %1$s, with WordPress in its "%2$s" folder. The restorer\'s layouts check out.', Fs::root(), Fs::core_dir() );
	}

	/**
	 * Throw unless the condition holds.
	 *
	 * @param bool   $condition Condition.
	 * @param string $message   Failure message.
	 * @throws \RuntimeException When it doesn't.
	 */
	private static function assert( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new \RuntimeException( esc_html( $message ) );
		}
	}
}
