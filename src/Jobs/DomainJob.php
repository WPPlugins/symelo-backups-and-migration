<?php
/**
 * The job that switches the site to another domain (or counts what that changes).
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Database\WpDb;
use Symelo\Backups\Format\Dumper;
use Symelo\Backups\Format\SearchReplace;
use Symelo\Backups\Migration\DomainChange;
use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Options: dry_run, from_home, from_siteurl, to_home, to_siteurl, dry_job,
 * requested_by (see Migration\DomainChange::start()).
 *
 * Steps:
 * 1. prepare  the site's tables (this site's prefix, no views) and their rows;
 *             stops when the site's address isn't from_home any more.
 * 2. replace  Format\SearchReplace::run_table() on every table, sliced, with
 *             the import's pairs (DomainChange::pairs()); guid columns of the
 *             posts table are left alone. A dry run only counts (the options
 *             table too, without home, siteurl and the migration record).
 *             The change leaves the options table for step 3: every request
 *             reads it, and plugins keep copies of the address there (SSL,
 *             security, cache, multilingual or "force domain" settings). One
 *             that redirects to its copy would send the admin page, the
 *             loopback runner and WP-Cron to the new address while the site
 *             still runs at the old one, and the job would stop half-way.
 * 3. switch   (not for a dry run) announced first (progress step "switch"),
 *             then, once the admin page has shown it or after SWITCH_GRACE
 *             seconds, a slice of its own, in one database
 *             transaction: the options table, the migration record, siteurl
 *             and home, the permalink rules. Then the object cache is
 *             emptied and the job is done in the same request, so nothing
 *             has to reach either address afterwards. If PHP dies in it, the
 *             database rolls the transaction back and the next slice starts
 *             the step again; if it died after the commit, the next slice
 *             only finishes the job.
 *
 * Result: dry_run, from, to, rows (changed or would change), tables (with
 * changes), top (up to 10 {table, rows}), login_url (after the change).
 */
final class DomainJob implements HandlerInterface {

	/**
	 * Seconds the switch waits for the admin page to show that it begins.
	 */
	const SWITCH_GRACE = 20;

	private Plugin $plugin;

	/**
	 * The connection while the switch's transaction is open.
	 */
	private ?WpDb $transaction = null;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Work until the slice ends.
	 *
	 * @param Context $context Job context.
	 * @throws JobException When the site changed meanwhile.
	 */
	public function run( Context $context ): bool {
		$dry   = (bool) $context->option( 'dry_run', true );
		$from  = (string) $context->option( 'from_home', '' );
		$to    = (string) $context->option( 'to_home', '' );
		$step  = (string) $context->get( 'step', 'prepare' );
		$db    = new WpDb();
		$label = $dry ? __( 'Counting the changes', 'symelo-backups-and-migration' ) : __( 'Changing addresses', 'symelo-backups-and-migration' );

		if ( 'prepare' === $step ) {
			$this->prepare( $context, $db, $from, $to, $dry );
			$step = 'replace';
		}

		if ( 'replace' === $step ) {
			if ( ! $this->replace( $context, $db, $dry, $label ) ) {
				return false;
			}
			if ( ! $dry ) {
				// The switch gets a slice of its own, which starts with the whole time budget.
				$context->set( 'step', 'switch' );
				$context->set( 'switch_announced', time() );
				$context->progress( 95, 'switch', __( 'Switching to the new address', 'symelo-backups-and-migration' ) );
				$context->log( 'The other tables are done. Next, in one step: the options table and the site address.' );
				$context->checkpoint();
				return false;
			}
			$step = 'done';
			$context->set( 'step', $step );
		}

		if ( 'switch' === $step ) {
			if ( ! $this->ready_to_switch( $context ) ) {
				return false;
			}
			$this->switch_address( $context, $db );
		}

		$context->result( $this->summary( $context, $dry, $from, $to ) );
		$context->progress( 100, 'done', $dry ? __( 'Dry run finished', 'symelo-backups-and-migration' ) : __( 'The domain was changed', 'symelo-backups-and-migration' ) );
		return true;
	}

	/**
	 * A cancelled change leaves rows that already use the new address.
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void {
		if ( ! $context->option( 'dry_run', true ) && (int) $context->get( 'changed', 0 ) + (int) ( $context->get( 'table', array() )['changed'] ?? 0 ) > 0 ) {
			$context->log( 'Stopped after some rows were changed. The site still answers at its old address; run the change again to finish it, or restore the backup made before it.', 'warning' );
		}
	}

	/**
	 * Step 1: check the site and list its tables.
	 *
	 * @param Context $context Job context.
	 * @param WpDb    $db      Database.
	 * @param string  $from    Address the job was started for.
	 * @param string  $to      New address.
	 * @param bool    $dry     Dry run.
	 * @throws JobException When the address changed or this is a network.
	 */
	private function prepare( Context $context, WpDb $db, string $from, string $to, bool $dry ): void {
		global $wpdb;

		$change = new DomainChange( $this->plugin );
		if ( ! DomainChange::same_url( $from, $change->current()['home'] ) || '' === DomainChange::clean_url( $to ) ) {
			throw new JobException( esc_html__( 'The site\'s address changed after this was started. Start it again.', 'symelo-backups-and-migration' ) );
		}
		$blockers = $change->blockers();
		if ( $blockers ) {
			throw new JobException( esc_html( implode( ' ', $blockers ) ) );
		}

		$tables = array();
		foreach ( Dumper::tables( $db, (string) $wpdb->prefix, 'prefix' ) as $table ) {
			if ( 'table' === ( $table['type'] ?? '' ) ) {
				$tables[ (string) $table['name'] ] = max( 0, (int) ( $table['rows'] ?? 0 ) );
			}
		}
		$context->set( 'tables', array_keys( $tables ) );
		$context->set( 'sizes', $tables );
		$context->set( 'i', 0 );
		$context->set( 'changed', 0 );
		$context->set( 'done_rows', 0 );
		$context->set( 'per_table', array() );
		$context->set( 'step', 'replace' );

		$context->log(
			sprintf(
				'%1$s %2$s to %3$s (%4$d tables).',
				$dry ? 'Dry run: counting what changes from' : 'Changing the domain from',
				$from,
				$to,
				count( $tables )
			)
		);
		foreach ( $this->pairs( $context ) as $search => $replacement ) {
			$context->log( sprintf( 'Replacing "%1$s" with "%2$s".', $search, $replacement ) );
		}
	}

	/**
	 * Step 2: every table, until the slice ends.
	 *
	 * @param Context $context Job context.
	 * @param WpDb    $db      Database.
	 * @param bool    $dry     Dry run.
	 * @param string  $label   Progress label prefix.
	 * @return bool Whether all tables are done.
	 */
	private function replace( Context $context, WpDb $db, bool $dry, string $label ): bool {
		global $wpdb;

		$tables  = array_map( 'strval', (array) $context->get( 'tables', array() ) );
		$sizes   = (array) $context->get( 'sizes', array() );
		$total   = max( 1, (int) array_sum( $sizes ) );
		$count   = count( $tables );
		$search  = new SearchReplace( $this->pairs( $context ) );
		$posts   = (string) $wpdb->prefix . 'posts';
		$options = (string) $wpdb->prefix . 'options';

		while ( (int) $context->get( 'i', 0 ) < $count ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}
			$i     = (int) $context->get( 'i', 0 );
			$table = $tables[ $i ];
			$size  = (int) ( $sizes[ $table ] ?? 0 );
			if ( ! $dry && $options === $table ) {
				$context->log( sprintf( '%s: changed in the last step, together with the site address.', $table ) );
				$context->set( 'done_rows', (int) $context->get( 'done_rows', 0 ) + $size );
				$context->set( 'i', $i + 1 );
				continue;
			}
			$state = $search->run_table(
				$db,
				$table,
				(array) $context->get( 'table', array() ),
				$context->deadline(),
				$posts === $table ? array( 'guid' ) : array(),
				array(
					'dry_run'   => $dry,
					'skip_rows' => $options === $table ? array( 'option_name' => DomainChange::SKIP_OPTIONS ) : array(),
				)
			);
			$context->worked();
			$this->warnings( $context, (array) ( $state['warnings'] ?? array() ) );

			$rows = min( (int) ( $state['rows'] ?? 0 ), $size );
			$context->progress(
				95 * ( (int) $context->get( 'done_rows', 0 ) + $rows ) / $total,
				'replace',
				sprintf(
					/* translators: 1: "Counting the changes" or "Changing addresses", 2: table, 3: table number, 4: number of tables */
					__( '%1$s: %2$s (table %3$d of %4$d)', 'symelo-backups-and-migration' ),
					$label,
					$table,
					$i + 1,
					$count
				)
			);

			if ( empty( $state['done'] ) ) {
				$context->set( 'table', $state );
				$context->checkpoint();
				continue;
			}

			$changed = (int) ( $state['changed'] ?? 0 );
			if ( $changed > 0 ) {
				$per_table           = (array) $context->get( 'per_table', array() );
				$per_table[ $table ] = $changed;
				$context->set( 'per_table', $per_table );
				$context->log( sprintf( '%1$s: %2$s %3$d of %4$d rows.', $table, $dry ? 'would change' : 'changed', $changed, (int) ( $state['rows'] ?? 0 ) ) );
			}
			$context->set( 'changed', (int) $context->get( 'changed', 0 ) + $changed );
			$context->set( 'done_rows', (int) $context->get( 'done_rows', 0 ) + $size );
			$context->set( 'i', $i + 1 );
			$context->set( 'table', array() );
			$context->checkpoint();
		}
		return true;
	}

	/**
	 * Whether the switch may run now: once the admin page has shown that it
	 * begins (Admin\Ajax::progress() marks the step seen), or SWITCH_GRACE
	 * seconds after it was announced (no page open). A page that knows the
	 * switch began can tell its admin that the change is complete when its
	 * login ends and the old address stops answering for it.
	 *
	 * @param Context $context Job context.
	 */
	private function ready_to_switch( Context $context ): bool {
		// Waits in this slice (holding the job lock; the page's polls still
		// answer and mark the step seen), so no WP-Cron or loopback request
		// is needed for it. A slice that runs out of time leaves the waiting
		// to the next one.
		$until = (int) $context->get( 'switch_announced', 0 ) + self::SWITCH_GRACE;
		while ( 'switch' !== $this->plugin->jobs()->seen( $context->id() ) && time() < $until ) {
			if ( $context->time_left() < 1.5 ) {
				return false;
			}
			sleep( 1 );
		}
		return true;
	}

	/**
	 * Step 3: the options table and the new addresses in one transaction,
	 * then fresh permalinks and caches.
	 *
	 * @param Context $context Job context.
	 * @param WpDb    $db      Database.
	 * @throws JobException When the site's address changed meanwhile.
	 * @throws \Throwable    Database errors, after the transaction was rolled back.
	 */
	private function switch_address( Context $context, WpDb $db ): void {
		global $wpdb;

		$home    = (string) $context->option( 'to_home', '' );
		$site    = (string) $context->option( 'to_siteurl', $home );
		$current = ( new DomainChange( $this->plugin ) )->current()['home'];

		// The site already answers at the new address: the switch was
		// committed, but the request ended before the job was marked done.
		if ( DomainChange::same_url( $home, $current ) ) {
			$this->plugin->jobs()->quiet();
			wp_cache_flush();
			$context->set( 'step', 'done' );
			$context->log( 'The site already uses the new address: the switch was saved before the previous step ended.' );
			return;
		}
		if ( ! DomainChange::same_url( (string) $context->option( 'from_home', '' ), $current ) ) {
			throw new JobException( esc_html__( 'The site\'s address changed while the domain change was running. Check Settings → General, then start the change again.', 'symelo-backups-and-migration' ) );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- One step that must not be cut short; the function may be disabled.
		}
		// From here on, admin_url() may point to the new address: no loopback requests.
		$this->plugin->jobs()->quiet();

		$table  = (string) $wpdb->prefix . 'options';
		$search = new SearchReplace( $this->pairs( $context ) );
		$state  = array();

		$this->transaction = $db;
		add_action( 'shutdown', array( $this, 'rollback_open' ), -1000 );
		$db->execute( 'START TRANSACTION' );
		try {
			do {
				$state = $search->run_table(
					$db,
					$table,
					$state,
					microtime( true ) + HOUR_IN_SECONDS,
					array(),
					array(
						'skip_rows'   => array( 'option_name' => DomainChange::SKIP_OPTIONS ),
						'transaction' => false,
					)
				);
			} while ( empty( $state['done'] ) );

			// The record goes too: the site isn't told to change its domain again.
			delete_option( DomainChange::OPTION );
			update_option( 'siteurl', $site );
			update_option( 'home', $home );
			delete_option( 'rewrite_rules' );
			$db->execute( 'COMMIT' );
			$this->transaction = null;
		} catch ( \Throwable $e ) {
			$this->rollback_open();
			wp_cache_flush();
			throw $e;
		}
		wp_cache_flush();

		$this->warnings( $context, (array) ( $state['warnings'] ?? array() ) );
		$changed = (int) ( $state['changed'] ?? 0 );
		if ( $changed > 0 ) {
			$per_table           = (array) $context->get( 'per_table', array() );
			$per_table[ $table ] = $changed;
			$context->set( 'per_table', $per_table );
			$context->set( 'changed', (int) $context->get( 'changed', 0 ) + $changed );
			$context->log( sprintf( '%1$s: changed %2$d of %3$d rows.', $table, $changed, (int) ( $state['rows'] ?? 0 ) ) );
		}
		$context->set( 'step', 'done' );
		$context->log( sprintf( 'The site now uses %1$s (WordPress address %2$s). Permalinks are rebuilt on the first visit.', $home, $site ) );
	}

	/**
	 * Roll back the switch's transaction if it is still open (an error, or
	 * PHP ending the request in the middle of it).
	 */
	public function rollback_open(): void {
		if ( null === $this->transaction ) {
			return;
		}
		$db                = $this->transaction;
		$this->transaction = null;
		try {
			$db->execute( 'ROLLBACK' );
		} catch ( \Throwable $e ) {
			unset( $e ); // The connection ends the transaction anyway.
		}
	}

	/**
	 * The job's result.
	 *
	 * @param Context $context Job context.
	 * @param bool    $dry     Dry run.
	 * @param string  $from    Old address.
	 * @param string  $to      New address.
	 * @return array<string, mixed>
	 */
	private function summary( Context $context, bool $dry, string $from, string $to ): array {
		$per_table = array_map( 'intval', (array) $context->get( 'per_table', array() ) );
		arsort( $per_table );
		$top = array();
		foreach ( array_slice( $per_table, 0, 10, true ) as $table => $rows ) {
			$top[] = array(
				'table' => (string) $table,
				'rows'  => $rows,
			);
		}
		$result = array(
			'dry_run' => $dry,
			'from'    => $from,
			'to'      => $to,
			'rows'    => (int) $context->get( 'changed', 0 ),
			'tables'  => count( $per_table ),
			'top'     => $top,
		);
		if ( ! $dry ) {
			$result['login_url'] = DomainChange::login_url( (string) $context->option( 'to_siteurl', $to ) );
		}
		return $result;
	}

	/**
	 * The search => replacement pairs of this job.
	 *
	 * @param Context $context Job context.
	 * @return array<string, string>
	 */
	private function pairs( Context $context ): array {
		return DomainChange::pairs(
			(string) $context->option( 'from_home', '' ),
			(string) $context->option( 'from_siteurl', '' ),
			(string) $context->option( 'to_home', '' ),
			(string) $context->option( 'to_siteurl', '' )
		);
	}

	/**
	 * Report each new warning of the search-replace once.
	 *
	 * @param Context  $context  Job context.
	 * @param string[] $warnings Warnings of the current table (cumulative).
	 */
	private function warnings( Context $context, array $warnings ): void {
		$seen = (array) $context->get( 'seen', array() );
		foreach ( $warnings as $warning ) {
			$hash = md5( (string) $warning );
			if ( isset( $seen[ $hash ] ) ) {
				continue;
			}
			$seen[ $hash ] = 1;
			$context->warn( (string) $warning );
		}
		$context->set( 'seen', $seen );
	}
}
