<?php
/**
 * Ajax endpoints for the admin screen.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Pace;

defined( 'ABSPATH' ) || exit;

/**
 * Job progress, job logs, the list of packages to import and the site
 * folders at a destination. Every request needs the nonce and the capability.
 *
 * While the screen is open, progress requests also run short job slices,
 * which keeps jobs moving on hosts that block background requests (the
 * page helps, but is never required: the loopback runner and WP-Cron do
 * the same work).
 */
final class Ajax {

	const NONCE = 'symelo_backups_ajax';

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
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'wp_ajax_symelo_backups_progress', array( $this, 'progress' ) );
		add_action( 'wp_ajax_symelo_backups_job_log', array( $this, 'job_log' ) );
		add_action( 'wp_ajax_symelo_backups_imports', array( $this, 'imports' ) );
		add_action( 'wp_ajax_symelo_backups_remote_sites', array( $this, 'remote_sites' ) );
	}

	/**
	 * Check the nonce and the capability.
	 */
	private function guard(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'symelo-backups-and-migration' ) ), 403 );
		}
	}

	/**
	 * Progress of a job (and a short work slice while it is active).
	 */
	public function progress(): void {
		$this->guard();

		$jobs    = $this->plugin->jobs();
		$id      = Request::id( 'job' );
		$problem = '';

		try {
			$job = '' !== $id ? $jobs->get( $id ) : $jobs->current();
			if ( is_array( $job ) && JobView::is_active( $job ) ) {
				// The page showed "switch" after the last poll: the switch may run now.
				$this->switch_seen( $job );
				// Keep the slice short so the page stays responsive; the job
				// lock makes sure only one slice runs at a time.
				$profile = Pace::profile( (string) $this->plugin->settings()->get( 'speed' ) );
				$jobs->run( max( 3, min( 8, (int) $profile['budget'] ) ) );
				$job = '' !== $id ? $jobs->get( $id ) : $jobs->current();
			}
		} catch ( \Throwable $e ) {
			$problem = Message::of( $e );
			$job     = '' !== $id ? $jobs->get( $id ) : null;
		}

		$data = array(
			'job'     => is_array( $job ) ? JobView::data( $job ) : null,
			'problem' => $problem,
		);
		// A running domain change ends this session when the site switches:
		// the page asks once for a token to keep reading the progress.
		if ( is_array( $job ) && JobView::is_active( $job ) && '' !== JobView::login_url( $job ) && Request::flag( 'status_token' ) ) {
			$data['statusToken'] = $jobs->issue_status_token( (string) $job['id'] );
		}
		if ( is_array( $job ) ) {
			$this->switch_seen( $job );
		}
		wp_send_json_success( $data );
	}

	/**
	 * A domain change waits with its switch until the page knows that it
	 * begins (Jobs\DomainJob::ready_to_switch()): this page is shown the
	 * step "switch" now.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	private function switch_seen( array $job ): void {
		if ( JobView::is_active( $job ) && '' !== JobView::login_url( $job ) && 'switch' === ( $job['progress']['step'] ?? '' ) ) {
			$this->plugin->jobs()->mark_seen( (string) $job['id'], 'switch' );
		}
	}

	/**
	 * The log of a job (plain text; the browser shows it with textContent).
	 */
	public function job_log(): void {
		$this->guard();

		$id  = Request::id( 'job' );
		$job = '' !== $id ? $this->plugin->jobs()->get( $id ) : null;
		if ( ! is_array( $job ) ) {
			wp_send_json_error( array( 'message' => __( 'This log isn\'t available any more. Logs are kept for 30 days.', 'symelo-backups-and-migration' ) ), 404 );
		}

		wp_send_json_success(
			array(
				/* translators: 1: job, e.g. "Backup", 2: date and time */
				'title' => sprintf( __( 'Log: %1$s, %2$s', 'symelo-backups-and-migration' ), JobView::kind( $job ), Ui::time( (int) ( $job['created'] ?? 0 ) ) ),
				'log'   => (string) $this->plugin->jobs()->log( $id ),
			)
		);
	}

	/**
	 * Site folders found at one destination (suggestions for "Look for
	 * backups at destinations" after a move to a new address).
	 */
	public function remote_sites(): void {
		$this->guard();

		$backups = $this->plugin->backups();
		$id      = Request::id( 'destination' );
		$config  = '' !== $id && 'local' !== $id ? $this->plugin->destinations()->get( $id ) : null;
		if ( ! $config || ! method_exists( $backups, 'remote_sites' ) ) {
			wp_send_json_error( array( 'message' => __( 'That destination doesn\'t exist any more.', 'symelo-backups-and-migration' ) ), 404 );
		}

		try {
			$found = $backups->remote_sites( $id );
		} catch ( \Throwable $e ) {
			$found = new \WP_Error( 'symelo_backups_remote_sites', Message::of( $e ) );
		}
		if ( is_wp_error( $found ) ) {
			wp_send_json_error(
				array(
					/* translators: 1: destination name, 2: error message */
					'message' => sprintf( __( '%1$s: %2$s', 'symelo-backups-and-migration' ), $config->label(), $found->get_error_message() ),
				)
			);
		}

		// A list of folder names, or folder name => details.
		$sites = array();
		foreach ( (array) $found as $key => $item ) {
			$name = '';
			if ( is_string( $item ) ) {
				$name = $item;
			} elseif ( is_array( $item ) ) {
				$name = (string) ( $item['site_key'] ?? ( $item['folder'] ?? ( $item['name'] ?? '' ) ) );
			}
			if ( '' === $name && is_string( $key ) ) {
				$name = $key;
			}
			$name = '' !== $name ? BackupsTab::clean_site_key( $name ) : null;
			if ( null !== $name && '' !== $name ) {
				$sites[ $name ] = $name;
			}
		}
		ksort( $sites );

		wp_send_json_success( array( 'sites' => array_values( array_slice( $sites, 0, 200 ) ) ) );
	}

	/**
	 * The table of packages in the import folder, rendered on the server.
	 */
	public function imports(): void {
		$this->guard();

		ob_start();
		Ui::safely(
			function () {
				( new MigrationTab( $this->plugin ) )->render_imports();
			},
			__( 'The packages to import', 'symelo-backups-and-migration' )
		);
		wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
	}
}
