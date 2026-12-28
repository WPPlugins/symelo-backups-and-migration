<?php
/**
 * Switching a migrated site to its final domain.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Migration;

use Symelo\Backups\Admin\Admin;
use Symelo\Backups\Format\SearchReplace;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * After an import (or another restore that moved the site to a new
 * address), the restorer stores the facts in the option
 * symelo_backups_migration (JSON: v, from, to, package, kind, time; see
 * Restorer\Steps::remember_migration()). This service reads them for the
 * "This site was migrated" notice and runs the domain change: a "domain"
 * job (Jobs\DomainJob) that replaces every form of the current address
 * with the final one, like the import replaced the old one
 * (Format\SearchReplace::site_pairs()), first as a dry run that only
 * counts, then for real. The record is removed when the domain changes or
 * the admin keeps this domain.
 */
final class DomainChange {

	const OPTION = 'symelo_backups_migration';

	/**
	 * User meta: the notice is hidden for this user until this time.
	 */
	const HIDDEN_META = 'symelo_backups_migration_hidden';

	/**
	 * A dry run allows the change for this long.
	 */
	const DRY_RUN_TTL = DAY_IN_SECONDS;

	/**
	 * Options rows the replacement leaves alone: the addresses change last,
	 * in one step (changing them earlier would move the site while the job
	 * still runs), and this service's own record is removed.
	 */
	const SKIP_OPTIONS = array( 'home', 'siteurl', self::OPTION );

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
	 * The stored facts of the last move to another address, or null.
	 *
	 * @return array{from: string, to: string, package: string, kind: string, time: int}|null
	 */
	public function record(): ?array {
		$raw  = get_option( self::OPTION, '' );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		if ( ! is_array( $data ) ) {
			return null;
		}
		$from = self::clean_url( (string) ( $data['from'] ?? '' ) );
		$to   = self::clean_url( (string) ( $data['to'] ?? '' ) );
		if ( '' === $from || '' === $to ) {
			return null;
		}
		$package = (string) ( $data['package'] ?? '' );
		return array(
			'from'    => $from,
			'to'      => $to,
			'package' => Storage::is_backup_id( $package ) ? $package : '',
			'kind'    => sanitize_key( (string) ( $data['kind'] ?? '' ) ),
			'time'    => max( 0, (int) ( $data['time'] ?? 0 ) ),
		);
	}

	/**
	 * Whether the "This site was migrated" notice is due: a record exists,
	 * the site still has the address it was moved to (or another one than
	 * it came from), and it isn't a network.
	 */
	public function pending(): bool {
		$record = $this->record();
		return null !== $record && ! is_multisite() && self::same_url( $record['to'], $this->current()['home'] );
	}

	/**
	 * Keep this domain: the notice goes away for good.
	 */
	public function keep(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Hide the notice for the current user for a while.
	 *
	 * @param int $days Days.
	 */
	public function hide_for_user( int $days ): void {
		update_user_meta( get_current_user_id(), self::HIDDEN_META, time() + max( 1, $days ) * DAY_IN_SECONDS );
	}

	/**
	 * Whether the current user hid the notice.
	 */
	public function hidden_for_user(): bool {
		return (int) get_user_meta( get_current_user_id(), self::HIDDEN_META, true ) > time();
	}

	/**
	 * The site's addresses now.
	 *
	 * @return array{home: string, siteurl: string}
	 */
	public function current(): array {
		return array(
			'home'    => untrailingslashit( home_url() ),
			'siteurl' => untrailingslashit( site_url() ),
		);
	}

	/**
	 * Why the domain can't be changed here ([] when it can).
	 *
	 * @return string[]
	 */
	public function blockers(): array {
		$problems = array();
		if ( is_multisite() ) {
			$problems[] = __( 'This is a multisite network. Its domain can\'t be changed here: change the network\'s domain with WP-CLI (wp search-replace) or your hosting provider\'s tools.', 'symelo-backups-and-migration' );
		}
		if ( defined( 'WP_HOME' ) || defined( 'WP_SITEURL' ) ) {
			$problems[] = __( 'wp-config.php sets the site\'s address (WP_HOME or WP_SITEURL), so WordPress ignores the address saved in the database. Remove those lines from wp-config.php first, then come back here.', 'symelo-backups-and-migration' );
		}
		$current = $this->current();
		if ( 0 !== strpos( $current['siteurl'] . '/', $current['home'] . '/' ) ) {
			$problems[] = sprintf(
				/* translators: 1: WordPress address, 2: site address */
				__( 'The WordPress address (%1$s) isn\'t inside the site address (%2$s), so the change can\'t work out the new WordPress address. Change the addresses under Settings → General instead.', 'symelo-backups-and-migration' ),
				$current['siteurl'],
				$current['home']
			);
		}
		return $problems;
	}

	/**
	 * Check a new address: https, a host name, no user, query or fragment,
	 * and not the current address.
	 *
	 * @param string $url Address as entered.
	 * @return string|\WP_Error The address without a trailing slash.
	 */
	public function check_target( string $url ) {
		$url   = trim( $url );
		$clean = self::clean_url( $url );
		if ( '' === $url ) {
			return new \WP_Error( 'symelo_backups_domain_empty', __( 'Enter the site\'s new address, starting with https://.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}
		if ( '' === $clean || 0 !== strpos( $clean, 'https://' ) ) {
			return new \WP_Error( 'symelo_backups_domain_invalid', __( 'Enter a full address that starts with https://, for example https://example.com. Addresses with a user name, "?" or "#" aren\'t possible.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}
		if ( self::same_url( $clean, $this->current()['home'] ) ) {
			return new \WP_Error( 'symelo_backups_domain_same', __( 'That is the site\'s current address. Enter the address it should have.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}
		return $clean;
	}

	/**
	 * The new WordPress address: the new home plus the part of the current
	 * WordPress address below the current home (e.g. "/wp").
	 *
	 * @param string $new_home New site address.
	 */
	public function new_siteurl( string $new_home ): string {
		$current = $this->current();
		return $new_home . substr( $current['siteurl'], strlen( $current['home'] ) );
	}

	/**
	 * Search => replacement pairs for a change from the current address.
	 *
	 * @param string $from_home Current site address.
	 * @param string $from_site Current WordPress address.
	 * @param string $to_home   New site address.
	 * @param string $to_site   New WordPress address.
	 * @return array<string, string>
	 */
	public static function pairs( string $from_home, string $from_site, string $to_home, string $to_site ): array {
		return SearchReplace::site_pairs(
			array(
				'home'    => $from_home,
				'siteurl' => $from_site,
			),
			array(
				'home'    => $to_home,
				'siteurl' => $to_site,
			)
		);
	}

	/**
	 * Start a dry run (counts only) or the change itself (a "domain" job).
	 * The change needs a finished dry run for the same addresses from the
	 * last 24 hours.
	 *
	 * @param string $target  New address.
	 * @param bool   $dry_run Only count.
	 * @param string $dry_job ID of the dry run (for the change).
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	public function start( string $target, bool $dry_run, string $dry_job = '' ) {
		$blockers = $this->blockers();
		if ( $blockers ) {
			return new \WP_Error( 'symelo_backups_domain_blocked', implode( ' ', $blockers ), array( 'status' => 409 ) );
		}
		$target = $this->check_target( $target );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		$current = $this->current();
		if ( ! $dry_run ) {
			$dry = '' !== $dry_job ? $this->plugin->jobs()->get( $dry_job ) : null;
			if ( ! is_array( $dry ) || ! $this->valid_dry_run( $dry, $target ) ) {
				return new \WP_Error( 'symelo_backups_domain_dry_run', __( 'Run the dry run for this address first (again, if it is older than a day or the address changed).', 'symelo-backups-and-migration' ), array( 'status' => 409 ) );
			}
		}
		foreach ( $this->plugin->jobs()->active() as $job ) {
			if ( 'domain' === ( $job['type'] ?? '' ) ) {
				return new \WP_Error( 'symelo_backups_domain_busy', __( 'A domain change or dry run is already running. Wait until it has finished.', 'symelo-backups-and-migration' ), array( 'status' => 409 ) );
			}
		}

		try {
			return $this->plugin->jobs()->create(
				'domain',
				array(
					'dry_run'      => $dry_run,
					'from_home'    => $current['home'],
					'from_siteurl' => $current['siteurl'],
					'to_home'      => $target,
					'to_siteurl'   => $this->new_siteurl( $target ),
					'dry_job'      => $dry_run ? '' : $dry_job,
					'requested_by' => get_current_user_id(),
				)
			);
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'symelo_backups_job_failed', __( 'The job couldn\'t be started. Try again, and check the Support tab if it keeps happening.', 'symelo-backups-and-migration' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Whether a job is a finished dry run that allows changing to $target now.
	 *
	 * @param array<string, mixed> $job    Job.
	 * @param string               $target New address.
	 */
	public function valid_dry_run( array $job, string $target ): bool {
		$options = (array) ( $job['options'] ?? array() );
		$current = $this->current();
		return 'domain' === ( $job['type'] ?? '' )
			&& 'done' === ( $job['status'] ?? '' )
			&& ! empty( $options['dry_run'] )
			&& (int) ( $job['finished'] ?? 0 ) >= time() - self::DRY_RUN_TTL
			&& self::same_url( (string) ( $options['from_home'] ?? '' ), $current['home'] )
			&& self::same_url( (string) ( $options['to_home'] ?? '' ), $target );
	}

	/**
	 * Domain jobs of the last 40 jobs, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function jobs(): array {
		$found = array();
		foreach ( $this->plugin->jobs()->recent( 40 ) as $job ) {
			if ( 'domain' === ( $job['type'] ?? '' ) ) {
				$found[] = $job;
			}
		}
		return $found;
	}

	/**
	 * The newest finished dry run that still allows the change, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function last_dry_run(): ?array {
		foreach ( $this->jobs() as $job ) {
			if ( ! empty( $job['options']['dry_run'] ) && 'done' === ( $job['status'] ?? '' ) ) {
				return $this->valid_dry_run( $job, (string) ( $job['options']['to_home'] ?? '' ) ) ? $job : null;
			}
		}
		return null;
	}

	/**
	 * The newest domain change (not a dry run) of the last 7 days, or null.
	 *
	 * @return array<string, mixed>|null
	 */
	public function last_change(): ?array {
		foreach ( $this->jobs() as $job ) {
			if ( empty( $job['options']['dry_run'] ) ) {
				$time = (int) ( $job['finished'] ?? 0 ) > 0 ? (int) $job['finished'] : (int) ( $job['created'] ?? 0 );
				return $time >= time() - WEEK_IN_SECONDS ? $job : null;
			}
		}
		return null;
	}

	/**
	 * Where to log in after the change: the new address's login page, back
	 * to the Migration tab, which shows the change's result and log.
	 *
	 * @param string $siteurl New WordPress address.
	 */
	public static function login_url( string $siteurl ): string {
		$admin = $siteurl . '/wp-admin/admin.php?page=' . Admin::PAGE . '&tab=migration#symelo-domain';
		return $siteurl . '/wp-login.php?redirect_to=' . rawurlencode( $admin );
	}

	/**
	 * An address without a trailing slash, or '' when it isn't a plain
	 * http(s) address of a host (with optional port and path).
	 *
	 * @param string $url Address.
	 */
	public static function clean_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path   = untrailingslashit( (string) ( $parts['path'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host ) ) {
			return '';
		}
		if ( '' !== $path && ! preg_match( '#^(?:/[A-Za-z0-9._~!$&\'()*+,;=:@%-]+)+$#', $path ) ) {
			return '';
		}
		return $scheme . '://' . $host . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . $path;
	}

	/**
	 * Whether two addresses are the same (host without case, no trailing slash).
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 */
	public static function same_url( string $a, string $b ): bool {
		$first  = self::clean_url( $a );
		$second = self::clean_url( $b );
		return '' !== $first && 0 === strcmp( $first, $second );
	}
}
