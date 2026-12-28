<?php
/**
 * Background jobs: queue, runner and maintenance.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Backups\BackupJob;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Format\FormatException;
use Symelo\Backups\Migration\Pull;
use Symelo\Backups\Plugin;
use Symelo\Backups\Restore\Gateway;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Lock;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Pace;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Runs jobs in short slices, one at a time, without the browser tab open.
 *
 * A slice starts in four ways: a non-blocking request the site sends to
 * itself when a job is queued (and again after each slice while work
 * remains), a WP-Cron event every minute as a fallback while jobs are
 * active, the admin screen's progress polling, and WP-CLI / the REST API.
 * A file lock (Support\Lock) makes sure only one slice runs at a time.
 *
 * The self-request carries a random per-site token and can do nothing but
 * continue queued work.
 *
 * If PHP dies during a slice (memory, time limit, a killed process), the
 * next slice notices and continues from the last saved state with a
 * shorter time budget; after three interruptions in a row the job fails
 * with an explanation.
 */
final class JobManager {

	const TYPES = array( 'backup', 'restore', 'import', 'pull', 'download', 'delete', 'retention', 'refresh', 'domain' );

	const CRON_HOOK         = 'symelo_backups_runner';
	const NEXT_HOOK         = 'symelo_backups_runner_next';
	const CRON_SCHEDULE     = 'symelo_backups_minute';
	const TOKEN_OPTION      = 'symelo_backups_runner_token';
	const AJAX_ACTION       = 'symelo_backups_runner';
	const LOCK_NAME         = 'runner';
	const MAX_INTERRUPTIONS = 3;

	/**
	 * Days finished jobs and their logs are kept.
	 */
	const KEEP_DAYS = 30;

	/**
	 * How long a finished migration export still shows its package key.
	 */
	const INSTALLER_KEY_TTL = 7200;

	/**
	 * Transient (per job) that holds a prepared restore's address.
	 */
	const RESTORER_TRANSIENT = 'symelo_backups_restorer_';

	/**
	 * How long a status token works (issue_status_token()).
	 */
	const STATUS_TOKEN_TTL = DAY_IN_SECONDS;

	private Plugin $plugin;
	private JobStore $store;
	private bool $kick = false;

	/**
	 * ID of the job whose slice is running in this request.
	 */
	private ?string $active = null;

	private bool $shutdown_registered = false;

	/**
	 * No more requests to the site's own address from this request (see quiet()).
	 */
	private bool $quiet = false;

	/**
	 * Handlers by job type.
	 *
	 * @var array<string, HandlerInterface>
	 */
	private array $handlers = array();

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->store  = new JobStore();
	}

	/**
	 * Register the runner hooks.
	 */
	public function register(): void {
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Once a minute, only while jobs are active.
		add_action( self::CRON_HOOK, array( $this, 'cron' ) );
		add_action( self::NEXT_HOOK, array( $this, 'cron' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'loopback' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'loopback' ) );
		add_action( 'shutdown', array( $this, 'maybe_dispatch' ), 20 );
	}

	/**
	 * Add the one-minute cron schedule.
	 *
	 * @param mixed $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public function cron_schedules( $schedules ): array {
		$schedules                        = (array) $schedules;
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Symelo Backups, while a backup or restore is running)', 'symelo-backups-and-migration' ),
		);
		return $schedules;
	}

	/**
	 * Queue a job.
	 *
	 * @param string               $type    One of self::TYPES.
	 * @param array<string, mixed> $options Options for the handler (no plain-text secrets).
	 * @return array<string, mixed> The job.
	 * @throws \InvalidArgumentException For an unknown type.
	 * @throws \RuntimeException When the job file can't be written.
	 */
	public function create( string $type, array $options ): array {
		if ( ! in_array( $type, self::TYPES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown job type.' );
		}

		$now = time();
		$job = array(
			'id'       => JobStore::new_id(),
			'type'     => $type,
			'status'   => 'queued',
			'created'  => $now,
			'updated'  => $now,
			'started'  => 0,
			'finished' => 0,
			'progress' => array(
				'percent' => 0,
				'step'    => 'queued',
				'label'   => __( 'Waiting to start…', 'symelo-backups-and-migration' ),
			),
			'options'  => $options,
			'state'    => array(),
			'result'   => array(),
			'error'    => '',
			'warnings' => array(),
			'runner'   => array(
				'slices'        => 0,
				'interruptions' => 0,
				'in_slice'      => false,
			),
		);

		$this->store->write( $job );
		$this->store->mark_active( $job['id'] );
		JobLog::write( $job['id'], sprintf( 'Queued a %s job (Symelo Backups %s, PHP %s).', $type, SYMELO_BACKUPS_VERSION, PHP_VERSION ) );

		$this->kick();
		return $this->present( $job );
	}

	/**
	 * The running job, or the next queued one.
	 *
	 * @return array<string, mixed>|null
	 */
	public function current(): ?array {
		$job = $this->current_raw();
		return null === $job ? null : $this->present( $job );
	}

	/**
	 * Every queued or running job, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function active(): array {
		$jobs = array();
		foreach ( $this->store->active_ids() as $id ) {
			$job = $this->store->read( $id );
			if ( null !== $job && self::is_active( $job ) ) {
				$jobs[] = $this->present( $job );
			}
		}
		return $jobs;
	}

	/**
	 * A job.
	 *
	 * @param string $id Job ID.
	 * @return array<string, mixed>|null
	 */
	public function get( string $id ): ?array {
		$job = $this->store->read( $id );
		return null === $job ? null : $this->present( $job );
	}

	/**
	 * The newest jobs.
	 *
	 * @param int $limit Maximum number.
	 * @return array<int, array<string, mixed>>
	 */
	public function recent( int $limit = 20 ): array {
		$jobs = array();
		foreach ( array_slice( $this->store->all_ids(), 0, max( 1, $limit ) ) as $id ) {
			$job = $this->store->read( $id );
			if ( null !== $job ) {
				$jobs[] = $this->present( $job );
			}
		}
		return $jobs;
	}

	/**
	 * Cancel a queued or running job. A running slice stops at its next
	 * check (within a few seconds); partial files are removed.
	 *
	 * @param string $id Job ID.
	 */
	public function cancel( string $id ): bool {
		$job = $this->store->read( $id );
		if ( null === $job || ! self::is_active( $job ) ) {
			return false;
		}

		$this->store->request_cancel( $id );
		JobLog::write( $id, 'Cancellation requested.' );

		// When no slice is running, finish the cancellation right away.
		$lock = new Lock( self::LOCK_NAME );
		if ( $lock->acquire() ) {
			try {
				$job = $this->store->read( $id );
				if ( null !== $job && self::is_active( $job ) ) {
					$this->finish_cancelled( $job );
				}
			} finally {
				$lock->release();
			}
		}
		return true;
	}

	/**
	 * Run one slice of the current job.
	 *
	 * @param int|null $budget Seconds (null: from the speed setting).
	 * @param bool     $paced  Respect the pause between slices and the
	 *                         busy-server check (false for WP-CLI, REST and
	 *                         explicit admin actions).
	 * @return array{ran: bool, more: bool, job: array<string, mixed>|null, wait: int}
	 */
	public function run( ?int $budget = null, bool $paced = true ): array {
		$profile = Pace::profile( (string) $this->plugin->settings()->get( 'speed' ) );
		$budget  = max( 2, null === $budget ? (int) $profile['budget'] : $budget );

		$job = $this->current_raw();
		if ( null === $job ) {
			return array(
				'ran'  => false,
				'more' => false,
				'job'  => null,
				'wait' => 0,
			);
		}

		// A restore replaces files and tables: WP-CLI, which its maintenance
		// mode doesn't stop, waits until it has finished.
		if ( Gateway::active( true ) ) {
			return array(
				'ran'  => false,
				'more' => true,
				'job'  => $this->present( $job ),
				'wait' => MINUTE_IN_SECONDS,
			);
		}

		// A destination asked to retry later.
		$wait_until = (int) ( $job['runner']['wait_until'] ?? 0 );
		if ( $wait_until > time() ) {
			return array(
				'ran'  => false,
				'more' => true,
				'job'  => $this->present( $job ),
				'wait' => $wait_until - time(),
			);
		}

		if ( $paced ) {
			$since = time() - (int) ( $this->runner_state()['last_run'] ?? 0 );
			$pause = (int) $profile['pause'];
			if ( $since < $pause ) {
				return array(
					'ran'  => false,
					'more' => true,
					'job'  => $this->present( $job ),
					'wait' => $pause - $since,
				);
			}
			if ( Pace::busy( $profile ) ) {
				$this->remember( 'last_busy', time() );
				return array(
					'ran'  => false,
					'more' => true,
					'job'  => $this->present( $job ),
					'wait' => MINUTE_IN_SECONDS,
				);
			}
		}

		$lock = new Lock( self::LOCK_NAME );
		if ( ! $lock->acquire() ) {
			return array(
				'ran'  => false,
				'more' => true,
				'job'  => $this->present( $job ),
				'wait' => 0,
			);
		}

		try {
			// Read again under the lock: another slice may have just finished it.
			$job = $this->current_raw();
			if ( null !== $job ) {
				$job = $this->slice( $job, $budget );
			}
		} finally {
			$lock->release();
			$this->remember( 'last_run', time() );
		}

		$next = $this->current_raw();
		$wait = $paced && null !== $next ? (int) $profile['pause'] : 0;
		if ( null !== $next ) {
			$wait = max( $wait, (int) ( $next['runner']['wait_until'] ?? 0 ) - time() );
		}
		return array(
			'ran'  => null !== $job,
			'more' => null !== $next,
			'job'  => null === $job ? null : $this->present( $job ),
			'wait' => max( 0, $wait ),
		);
	}

	/**
	 * Run one specific job in this request until it finishes or the time is
	 * up (used for the backup before updates, which can't wait in the queue).
	 *
	 * @param string $id      Job ID.
	 * @param int    $seconds Time limit.
	 * @return array<string, mixed>|null The job afterwards, or null when another
	 *                                   slice is running and the job couldn't start.
	 */
	public function run_job( string $id, int $seconds ): ?array {
		$lock = new Lock( self::LOCK_NAME );
		if ( ! $lock->acquire() ) {
			return null;
		}

		$end = microtime( true ) + max( 1, $seconds );
		try {
			while ( true ) {
				$job = $this->store->read( $id );
				if ( null === $job || ! self::is_active( $job ) ) {
					break;
				}
				$left = (int) floor( $end - microtime( true ) );
				if ( $left < 1 ) {
					break;
				}
				$this->slice( $job, min( $left, 30 ) );
			}
		} finally {
			$lock->release();
		}

		return $this->get( $id );
	}

	/**
	 * The end of a job's log.
	 *
	 * @param string $id        Job ID.
	 * @param int    $max_bytes Maximum bytes.
	 */
	public function log( string $id, int $max_bytes = 200000 ): string {
		return JobLog::tail( $id, $max_bytes );
	}

	/**
	 * Daily maintenance: scratch files, old jobs and logs, leftovers of
	 * failed backups and abandoned uploads. Backups themselves are only
	 * removed by retention rules or the admin.
	 */
	public function cleanup(): void {
		$now    = time();
		$active = $this->store->active_ids();
		$busy   = array();

		// Stale markers and the backups active jobs are working on.
		foreach ( $active as $id ) {
			$job = $this->store->read( $id );
			if ( null === $job || ! self::is_active( $job ) ) {
				$this->store->unmark_active( $id );
				continue;
			}
			$ids = array_merge( array( $job['options']['backup_id'] ?? '', $job['state']['backup_id'] ?? '' ), (array) ( $job['state']['chain'] ?? array() ) );
			foreach ( $ids as $backup_id ) {
				if ( is_string( $backup_id ) && '' !== $backup_id ) {
					$busy[ $backup_id ] = true;
				}
			}
		}
		// A prepared or interrupted restore still needs its downloads.
		foreach ( $this->plugin->backups()->restoring_ids() as $backup_id ) {
			$busy[ $backup_id ] = true;
		}
		$active = array_flip( $this->store->active_ids() );

		// Finished jobs and their logs.
		foreach ( $this->store->all_ids() as $id ) {
			if ( isset( $active[ $id ] ) ) {
				continue;
			}
			$job = $this->store->read( $id );
			if ( null === $job ) {
				continue;
			}
			$finished = (int) ( $job['finished'] ?? 0 );
			if ( $finished > 0 && $finished < $now - self::KEEP_DAYS * DAY_IN_SECONDS ) {
				$this->store->delete( $id );
				JobLog::delete( $id );
			} elseif ( isset( $job['result']['installer_key_enc'] ) && $finished > 0 && $finished < $now - self::INSTALLER_KEY_TTL ) {
				unset( $job['result']['installer_key_enc'] );
				$this->store->write( $job );
			}
		}

		// Orphaned logs.
		foreach ( (array) glob( Storage::path( 'logs' ) . '/job-*.log' ) as $file ) {
			$id = basename( (string) $file, '.log' );
			if ( ! isset( $active[ $id ] ) && (int) filemtime( (string) $file ) < $now - self::KEEP_DAYS * DAY_IN_SECONDS ) {
				Fs::delete( (string) $file );
			}
		}

		// Scratch files older than a day, unless a job still uses them.
		$tmp = Storage::path( 'tmp' );
		foreach ( (array) glob( $tmp . '/*' ) as $entry ) {
			$entry = (string) $entry;
			$name  = basename( $entry );
			if ( in_array( $name, array( 'index.php', '.htaccess', 'web.config' ), true ) || isset( $active[ $name ] ) ) {
				continue;
			}
			// Downloads of a restore that isn't finished: tmp/fetch-{backup id}[.manifest.json].
			if ( preg_match( '/^fetch-(.+?)(?:\.manifest\.json)?$/', $name, $matches ) && isset( $busy[ $matches[1] ] ) ) {
				continue;
			}
			if ( (int) filemtime( $entry ) < $now - DAY_IN_SECONDS ) {
				if ( is_dir( $entry ) && ! is_link( $entry ) ) {
					Fs::delete_tree( $entry, $tmp );
				} else {
					Fs::delete( $entry );
				}
			}
		}

		// Folders of backups that never finished (no manifest).
		$backups = Storage::path( 'backups' );
		foreach ( (array) glob( $backups . '/*', GLOB_ONLYDIR ) as $dir ) {
			$dir = (string) $dir;
			$id  = basename( $dir );
			if ( ! Storage::is_backup_id( $id ) || isset( $busy[ $id ] ) || is_file( $dir . '/manifest.json' ) ) {
				continue;
			}
			if ( (int) filemtime( $dir ) < $now - 2 * DAY_IN_SECONDS ) {
				Fs::delete_tree( $dir, $backups );
			}
		}

		// Uploads of migration packages abandoned for a week.
		$import = Storage::path( 'import' );
		foreach ( (array) glob( $import . '/*/*.part' ) as $part ) {
			if ( (int) filemtime( (string) $part ) < $now - WEEK_IN_SECONDS ) {
				Fs::delete( (string) $part );
			}
		}

		// Restore tools nobody finished using.
		if ( class_exists( \Symelo\Backups\Restore\Handoff::class ) ) {
			\Symelo\Backups\Restore\Handoff::cleanup();
		}

		/**
		 * Fires after the daily cleanup.
		 *
		 * @param JobManager $jobs Job manager.
		 */
		do_action( 'symelo_backups_cleanup', $this );
	}

	/**
	 * Ask for a background slice at the end of this request.
	 */
	public function kick(): void {
		$this->kick = true;
	}

	/**
	 * End of request: start a slice when work was queued.
	 */
	public function maybe_dispatch(): void {
		if ( ! $this->kick ) {
			return;
		}
		$this->kick = false;
		$this->ensure_cron();
		$this->dispatch();
	}

	/**
	 * Keep the one-minute fallback scheduled while jobs are active.
	 */
	public function ensure_cron(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Send the non-blocking request that runs a slice.
	 */
	public function dispatch(): void {
		if ( $this->quiet || ( new Lock( self::LOCK_NAME ) )->is_locked() ) {
			return;
		}

		$url = add_query_arg( 'action', self::AJAX_ACTION, admin_url( 'admin-ajax.php' ) );

		/**
		 * Arguments of the request the site sends to itself to continue
		 * backups in the background.
		 *
		 * @param array<string, mixed> $args wp_remote_post() arguments.
		 */
		$args = (array) apply_filters(
			'symelo_backups_dispatch_args',
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
				'body'      => array( 'token' => self::token() ),
			)
		);

		$response = wp_remote_post( $url, $args );
		$this->remember( 'last_dispatch', time() );
		if ( is_wp_error( $response ) ) {
			$this->remember( 'dispatch_error', $response->get_error_message() );
		}
	}

	/**
	 * Send no more requests to the site's own address from this request.
	 * After a domain change, admin_url() is the new address, which may not
	 * reach this server yet (and the runner's token must not go there).
	 * The next slice starts from WP-Cron or a visit instead.
	 */
	public function quiet(): void {
		$this->quiet = true;
	}

	/**
	 * A new status token for a job: random, shown once, stored only as a
	 * SHA-256 hash, valid for STATUS_TOKEN_TTL. Whoever holds it can read
	 * the job's progress without a login (Rest\Controller::domain_progress()),
	 * which a page needs after a domain change ended its session.
	 *
	 * @param string $id Job ID.
	 * @return string The token ('' for an unknown job).
	 */
	public function issue_status_token( string $id ): string {
		if ( null === $this->store->read( $id ) ) {
			return '';
		}
		$token = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of a random token.
		$this->store->add_status_token( $id, hash( 'sha256', $token ), time() + self::STATUS_TOKEN_TTL );
		return $token;
	}

	/**
	 * Whether a status token belongs to a job and hasn't expired.
	 *
	 * @param string $id    Job ID.
	 * @param string $token Token.
	 */
	public function check_status_token( string $id, string $token ): bool {
		if ( ! JobStore::is_id( $id ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) ) {
			return false;
		}
		$hash  = hash( 'sha256', $token );
		$found = false;
		foreach ( $this->store->status_tokens( $id ) as $entry ) {
			$found = hash_equals( $entry['hash'], $hash ) || $found;
		}
		return $found;
	}

	/**
	 * Note that an admin page has shown a job's current step (see
	 * DomainJob: the switch waits until the page knows it begins).
	 *
	 * @param string $id   Job ID.
	 * @param string $step Step.
	 */
	public function mark_seen( string $id, string $step ): void {
		$this->store->mark_seen( $id, $step );
	}

	/**
	 * The last step of a job an admin page has shown ('' when none).
	 *
	 * @param string $id Job ID.
	 */
	public function seen( string $id ): string {
		return $this->store->seen( $id );
	}

	/**
	 * The self-request: check the token, let the caller go, work.
	 */
	public function loopback(): void {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authenticated by the per-site token instead of a nonce (there is no user).
		if ( '' === $token || ! hash_equals( self::token(), $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}

		$this->remember( 'last_loopback', time() );
		$result = $this->run();
		$this->continue_later( $result );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * WP-Cron fallback.
	 */
	public function cron(): void {
		$this->remember( 'last_cron', time() );
		$result = $this->run();
		if ( ! $result['more'] ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}
		$this->continue_later( $result );
	}

	/**
	 * After a slice: start the next one now, or after a pause.
	 *
	 * @param array<string, mixed> $result Result of run().
	 */
	private function continue_later( array $result ): void {
		if ( empty( $result['more'] ) ) {
			return;
		}
		$this->ensure_cron();
		$wait = (int) ( $result['wait'] ?? 0 );
		if ( $wait > 0 ) {
			if ( ! wp_next_scheduled( self::NEXT_HOOK ) ) {
				wp_schedule_single_event( time() + $wait, self::NEXT_HOOK );
			}
			return;
		}
		$this->dispatch();
	}

	/**
	 * The per-site secret for the self-request.
	 */
	public static function token(): string {
		$token = get_option( self::TOKEN_OPTION );
		if ( ! is_string( $token ) || strlen( $token ) < 32 ) {
			$token = bin2hex( random_bytes( 24 ) );
			update_option( self::TOKEN_OPTION, $token, false );
		}
		return $token;
	}

	/**
	 * Diagnostics: when the runner last ran, dispatched, was busy.
	 *
	 * @return array<string, mixed>
	 */
	public function runner_state(): array {
		return Fs::read_json( $this->store->dir() . '/runner.json' );
	}

	/**
	 * Whether a slice is running right now.
	 */
	public function is_running(): bool {
		return ( new Lock( self::LOCK_NAME ) )->is_locked();
	}

	/**
	 * Handler for a job type.
	 *
	 * @param string $type Job type.
	 * @throws \InvalidArgumentException For an unknown type.
	 */
	public function handler( string $type ): HandlerInterface {
		if ( ! isset( $this->handlers[ $type ] ) ) {
			switch ( $type ) {
				case 'backup':
					$handler = new BackupJob( $this->plugin );
					break;
				case 'restore':
				case 'import':
					$handler = new RestoreJob( $this->plugin );
					break;
				case 'pull':
					$handler = new Pull( $this->plugin );
					break;
				case 'download':
					$handler = new DownloadJob( $this->plugin );
					break;
				case 'delete':
					$handler = new DeleteJob( $this->plugin );
					break;
				case 'retention':
					$handler = new RetentionJob( $this->plugin );
					break;
				case 'refresh':
					$handler = new RefreshJob( $this->plugin );
					break;
				case 'domain':
					$handler = new DomainJob( $this->plugin );
					break;
				default:
					throw new \InvalidArgumentException( 'Unknown job type.' );
			}
			$this->handlers[ $type ] = $handler;
		}
		return $this->handlers[ $type ];
	}

	/**
	 * A job as callers see it: internal secrets removed, the package key of
	 * a fresh migration export decrypted.
	 *
	 * @param array<string, mixed> $job Stored job.
	 * @return array<string, mixed>
	 */
	public function present( array $job ): array {
		foreach ( array_keys( (array) ( $job['options'] ?? array() ) ) as $key ) {
			if ( '_enc' === substr( (string) $key, -4 ) ) {
				unset( $job['options'][ $key ] );
			}
		}

		if ( isset( $job['result']['installer_key_enc'] ) ) {
			$finished = (int) ( $job['finished'] ?? 0 );
			if ( $finished > 0 && $finished >= time() - self::INSTALLER_KEY_TTL ) {
				$key = Crypto::decrypt( (string) $job['result']['installer_key_enc'] );
				if ( null !== $key && '' !== $key ) {
					$job['result']['installer_key'] = $key;
				}
			}
			unset( $job['result']['installer_key_enc'] );
		}

		// Migration links are passwords for the package: stored encrypted.
		if ( isset( $job['result']['migration_link_enc'] ) ) {
			$link = Crypto::decrypt( (string) $job['result']['migration_link_enc'] );
			if ( null !== $link && '' !== $link ) {
				$job['result']['migration_link'] = $link;
			}
			unset( $job['result']['migration_link_enc'] );
		}

		// A prepared restore's address (it holds the restorer's token) is only
		// in a short-lived transient, for the user who asked for the restore.
		if ( ! empty( $job['result']['restorer_ready'] ) ) {
			$url = self::restorer_url( (string) $job['id'] );
			if ( '' !== $url ) {
				$job['result']['restorer_url'] = $url;
			}
		}

		unset( $job['runner']['last_error'] );
		return $job;
	}

	/**
	 * Keep a prepared restore's address for the user who asked for it.
	 *
	 * @param string $job_id  Job ID.
	 * @param int    $user_id User ID (0 for WP-CLI without --user).
	 * @param string $url     Restorer address with its token.
	 * @param int    $expires When the restorer stops accepting it.
	 */
	public static function stash_restorer_url( string $job_id, int $user_id, string $url, int $expires ): void {
		set_transient(
			self::RESTORER_TRANSIENT . $job_id,
			array(
				'user' => $user_id,
				'url'  => Crypto::encrypt( $url ),
			),
			max( 60, $expires - time() )
		);
	}

	/**
	 * A prepared restore's address, for the user who asked for it ('' otherwise).
	 *
	 * @param string $job_id Job ID.
	 */
	public static function restorer_url( string $job_id ): string {
		$stash = get_transient( self::RESTORER_TRANSIENT . $job_id );
		if ( ! is_array( $stash ) || (int) ( $stash['user'] ?? -1 ) !== get_current_user_id() ) {
			return '';
		}
		$url = Crypto::decrypt( (string) ( $stash['url'] ?? '' ) );
		return null === $url ? '' : $url;
	}

	/**
	 * Whether a job is queued or running.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function is_active( array $job ): bool {
		return in_array( $job['status'] ?? '', array( 'queued', 'running' ), true );
	}

	/**
	 * The running job, or the oldest queued one (stored form).
	 *
	 * @return array<string, mixed>|null
	 */
	private function current_raw(): ?array {
		$queued = null;
		foreach ( $this->store->active_ids() as $id ) {
			$job = $this->store->read( $id );
			if ( null === $job || ! self::is_active( $job ) ) {
				$this->store->unmark_active( $id );
				continue;
			}
			if ( 'running' === $job['status'] ) {
				return $job;
			}
			if ( null === $queued ) {
				$queued = $job;
			}
		}
		return $queued;
	}

	/**
	 * Work on a job for one slice (the caller holds the lock).
	 *
	 * @param array<string, mixed> $job    Job.
	 * @param int                  $budget Seconds.
	 * @return array<string, mixed> The job afterwards.
	 */
	private function slice( array $job, int $budget ): array {
		$id = (string) $job['id'];

		if ( $this->store->cancel_requested( $id ) ) {
			return $this->finish_cancelled( $job );
		}

		$runner  = (array) ( $job['runner'] ?? array() );
		$runner += array(
			'slices'        => 0,
			'interruptions' => 0,
			'in_slice'      => false,
		);

		// The previous slice never reached its end: PHP died.
		if ( ! empty( $runner['in_slice'] ) ) {
			$interruptions = (int) $runner['interruptions'] + 1;
			$reason        = (string) ( $runner['last_error'] ?? '' );
			JobLog::write( $id, 'The previous step stopped before it finished' . ( '' !== $reason ? ': ' . $reason : ' (the server ended the request).' ), 'error' );

			if ( $interruptions >= self::MAX_INTERRUPTIONS ) {
				$job['runner'] = $runner;
				$this->abort_quietly( $job, $budget );
				return $this->finish( $job, 'failed', self::interruption_message( $reason ) );
			}

			$runner['interruptions'] = $interruptions;
			JobLog::write( $id, sprintf( 'Continuing from the last saved point with shorter steps (attempt %d of %d).', $interruptions + 1, self::MAX_INTERRUPTIONS ) );
		}

		// Shorter slices after interruptions.
		if ( (int) $runner['interruptions'] > 0 ) {
			$budget = max( 3, intdiv( $budget, 2 ** min( 4, (int) $runner['interruptions'] ) ) );
		}

		if ( 'queued' === $job['status'] ) {
			$job['status']  = 'running';
			$job['started'] = time();
			JobLog::write( $id, 'Started.' );
		}

		$runner['in_slice']      = true;
		$runner['slice_started'] = time();
		$runner['last_error']    = '';
		$runner['wait_until']    = 0;
		++$runner['slices'];
		$job['runner'] = $runner;
		$failure       = $this->save( $job );
		if ( null !== $failure ) {
			return $failure;
		}

		$this->active = $id;
		if ( ! $this->shutdown_registered ) {
			register_shutdown_function( array( $this, 'on_shutdown' ) );
			$this->shutdown_registered = true;
		}
		$this->raise_limits( $budget );

		$context = new Context( $this->plugin, $this->store, $job, microtime( true ) + $budget );
		$handler = null;
		try {
			$handler = $this->handler( (string) $job['type'] );
			$done    = $handler->run( $context );
			$job     = $context->job();

			if ( $context->cancel_requested() || $this->store->cancel_requested( $id ) ) {
				$this->active = null;
				return $this->finish_cancelled( $job );
			}
			if ( $done ) {
				$this->active = null;
				return $this->finish( $job, 'done' );
			}
		} catch ( \Throwable $e ) {
			$job          = $context->job();
			$this->active = null;
			$message      = self::error_message( $e );
			JobLog::write( $id, sprintf( '%s: %s (%s:%d)', get_class( $e ), Message::of( $e ), basename( $e->getFile() ), $e->getLine() ), 'error' );
			if ( null !== $handler ) {
				try {
					$handler->abort( $context );
				} catch ( \Throwable $cleanup ) {
					JobLog::write( $id, 'Cleaning up after the failure failed too: ' . Message::of( $cleanup ), 'error' );
				}
			}
			return $this->finish( $job, 'failed', $message );
		}

		$this->active                   = null;
		$job['runner']['in_slice']      = false;
		$job['runner']['interruptions'] = 0;
		return $this->save( $job ) ?? $job;
	}

	/**
	 * Save a job between its steps. When that isn't possible (a full disk),
	 * the job can't continue: it fails like any other, so its partial output
	 * goes, the admin hears about it and the next job gets its turn.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>|null The failed job, or null when it was saved.
	 */
	private function save( array $job ): ?array {
		try {
			$this->store->write( $job );
			return null;
		} catch ( \RuntimeException $e ) {
			$message = self::error_message( $e );
			JobLog::write( (string) $job['id'], $message, 'error' );
			$this->abort_quietly( $job, 10 );
			return $this->finish( $job, 'failed', $message );
		}
	}

	/**
	 * Finish a job.
	 *
	 * @param array<string, mixed> $job    Job.
	 * @param string               $status done, failed or cancelled.
	 * @param string               $error  Error for admins.
	 * @return array<string, mixed>
	 */
	private function finish( array $job, string $status, string $error = '' ): array {
		$id = (string) $job['id'];

		$job['status']             = $status;
		$job['finished']           = time();
		$job['error']              = $error;
		$job['runner']['in_slice'] = false;
		if ( 'done' === $status ) {
			$job['progress']['percent'] = 100;
		}
		$labels                   = array(
			'done'      => __( 'Finished', 'symelo-backups-and-migration' ),
			'failed'    => __( 'Failed', 'symelo-backups-and-migration' ),
			'cancelled' => __( 'Cancelled', 'symelo-backups-and-migration' ),
		);
		$job['progress']['label'] = $labels[ $status ] ?? $status;
		$job['progress']['step']  = $status;

		try {
			$this->store->write( $job );
		} catch ( \RuntimeException $e ) {
			JobLog::write( $id, Message::of( $e ), 'error' );
		}
		$this->store->unmark_active( $id );
		$this->store->clear_cancel( $id );
		Fs::delete_tree( JobStore::tmp_dir( $id, false ), Storage::path( 'tmp' ) );

		$seconds = max( 0, (int) $job['finished'] - (int) ( $job['started'] ? $job['started'] : $job['created'] ) );
		JobLog::write( $id, sprintf( 'Job %s after %d seconds.', $status, $seconds ) . ( '' !== $error ? ' Error: ' . $error : '' ), 'failed' === $status ? 'error' : 'info' );

		/**
		 * Fires when a job is done, failed or cancelled.
		 *
		 * @param array<string, mixed> $job The job.
		 */
		do_action( 'symelo_backups_job_finished', $this->present( $job ) );

		return $job;
	}

	/**
	 * Finish a cancelled job (partial output removed).
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	private function finish_cancelled( array $job ): array {
		$this->abort_quietly( $job, 10 );
		return $this->finish( $job, 'cancelled' );
	}

	/**
	 * Let the handler remove partial output, ignoring errors.
	 *
	 * @param array<string, mixed> $job    Job.
	 * @param int                  $budget Seconds.
	 */
	private function abort_quietly( array $job, int $budget ): void {
		try {
			$this->handler( (string) $job['type'] )->abort( new Context( $this->plugin, $this->store, $job, microtime( true ) + $budget ) );
		} catch ( \Throwable $e ) {
			JobLog::write( (string) $job['id'], 'Cleaning up failed: ' . Message::of( $e ), 'error' );
		}
	}

	/**
	 * If PHP dies during a slice, record why (the next slice counts it).
	 */
	public function on_shutdown(): void {
		if ( null === $this->active ) {
			return;
		}
		$id           = $this->active;
		$this->active = null;

		$error   = error_get_last();
		$fatal   = is_array( $error ) && in_array( $error['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true );
		$message = $fatal ? substr( (string) $error['message'], 0, 300 ) : 'PHP stopped before the step finished.';

		$job = $this->store->read( $id );
		if ( null !== $job ) {
			$job['runner']['last_error'] = $message;
			try {
				$this->store->write( $job );
			} catch ( \RuntimeException $e ) {
				unset( $e ); // Nothing more we can do while PHP shuts down.
			}
		}
		JobLog::write( $id, 'The request stopped during this step: ' . $message, 'error' );
		// PHP closes the lock file (and so releases the lock) when the request ends.
	}

	/**
	 * More time and memory for a slice.
	 *
	 * @param int $budget Seconds.
	 */
	private function raise_limits( int $budget ): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $budget + 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- A slice needs its time budget plus a margin; the function may be disabled.
		}
		ignore_user_abort( true );
		wp_raise_memory_limit( 'symelo_backups' );
	}

	/**
	 * Store a diagnostic value.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	private function remember( string $key, $value ): void {
		$state         = $this->runner_state();
		$state[ $key ] = $value;
		Fs::write_json( $this->store->dir() . '/runner.json', $state );
	}

	/**
	 * Error for admins from an exception.
	 *
	 * @param \Throwable $e Exception.
	 */
	private static function error_message( \Throwable $e ): string {
		if ( $e instanceof JobException || $e instanceof FormatException || $e instanceof \RuntimeException ) {
			return JobLog::redact( Message::of( $e ) );
		}
		if ( $e instanceof \Exception ) {
			/* translators: %s: error message */
			return sprintf( __( 'Something went wrong: %s', 'symelo-backups-and-migration' ), JobLog::redact( Message::of( $e ) ) );
		}
		return __( 'An internal error stopped the job. The job log has the details; please include them when you contact support.', 'symelo-backups-and-migration' );
	}

	/**
	 * Explanation after repeated interruptions.
	 *
	 * @param string $reason Last PHP error.
	 */
	private static function interruption_message( string $reason ): string {
		if ( false !== stripos( $reason, 'memory' ) ) {
			return __( 'The job stopped three times in a row because PHP ran out of memory. Ask your host to raise the PHP memory limit, or exclude very large files or folders in Settings, then try again.', 'symelo-backups-and-migration' );
		}
		if ( false !== stripos( $reason, 'execution time' ) ) {
			return __( 'The job stopped three times in a row because PHP ran out of time. Choose the speed "Gentle, for small servers" in Settings → Advanced (it works in shorter steps), or ask your host to raise max_execution_time, then try again.', 'symelo-backups-and-migration' );
		}
		return sprintf(
			/* translators: %s: last PHP error, or a generic note */
			__( 'The job stopped three times in a row before a step could finish (the server ended the request). Try the speed "Gentle, for small servers" in Settings → Advanced and check the PHP error log. Last error: %s', 'symelo-backups-and-migration' ),
			'' !== $reason ? $reason : __( 'none recorded', 'symelo-backups-and-migration' )
		);
	}
}
