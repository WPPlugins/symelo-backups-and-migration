<?php
/**
 * The restorer web app: authentication, actions and responses.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

use Symelo\Backups\Format\Manifest;

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink -- Shared with the recovery file, which runs without WordPress, so WP_Filesystem isn't available.

/**
 * Entry point of both modes. Config keys:
 *
 * - mode:     "handoff" (restore or recovery: a sealed plan)
 * - base:     restore: the restore's folder in the storage folder; recovery
 *             file: the folder of the file
 * - script:   file name of the entry script ('' inside WordPress)
 * - data:     name of the working folder in base ("data" for restores; a
 *             random name built into the recovery file)
 * - endpoint: address the page sends its requests to (default: its own path)
 * - host:     restore only: a Host (WordPress, see Restore\Gateway)
 * - envelope: recovery file only: the sealed plan built into the file
 * - input:    restore only: the raw request body
 *
 * GET shows the page. Restore and recovery pages need the token in the
 * address; wrong, expired or used tokens get a 403 page that says what to do
 * next, and a lockout gets a 429 page that says how long to wait (both
 * static, without the app). Everything else is a JSON
 * POST with the token or key in the X-Symelo-Key header:
 * status, select (recovery), check, start, run, retry, back (recovery)
 * and cancel (restore, before it starts).
 *
 * The recovery file runs without WordPress and restores files only: it
 * contains no database code (the Format classes for databases are left out
 * of it, see Recovery\FileBuilder).
 */
final class App {

	const VERSION = '1.0.9';

	/**
	 * A started restore may continue this long after the link was created.
	 */
	const RESTORE_MAX_AGE = 172800;

	/**
	 * Config.
	 *
	 * @var array<string, mixed>
	 */
	private array $config;

	private float $started;
	private string $mode      = '';
	private ?Context $context = null;
	private bool $closed      = false;
	private int $log_from     = 0;

	/**
	 * State.
	 *
	 * @var array<string, mixed>
	 */
	private array $state = array();

	/**
	 * Run the restorer.
	 *
	 * @param array<string, mixed> $config Config (see the class description).
	 */
	public static function main( array $config ): void {
		$app = new self( $config );
		register_shutdown_function( array( $app, 'shutdown' ) );
		$app->handle();
	}

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $config Config.
	 */
	private function __construct( array $config ) {
		$this->config  = $config;
		$this->started = microtime( true );
	}

	/**
	 * After a fatal error (time or memory limit): note it in the log and
	 * answer with JSON, so the page can try again.
	 */
	public function shutdown(): void {
		if ( Http::sent() ) {
			return;
		}
		$error = error_get_last();
		if ( ! is_array( $error ) || ! in_array( (int) $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
			return;
		}
		$message = 'The server stopped this step: ' . $error['message'];
		if ( null !== $this->context && ! $this->closed ) {
			try {
				$state = $this->context->store->read( 'state', $this->context->key );
				if ( is_array( $state ) ) {
					$state['log'][] = array( time(), 'warning', $message . ' The restore continues from the last saved point.' );
					$this->context->store->write( 'state', $state, $this->context->key );
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // Nothing more can be done in a dying request.
			}
		}
		Http::json(
			array(
				'ok'      => false,
				'retry'   => true,
				'message' => $message,
			),
			500
		);
	}

	/**
	 * Handle the request.
	 */
	private function handle(): void {
		Http::prepare();
		$method = Http::method();
		if ( 'GET' !== $method && 'POST' !== $method ) {
			Http::deny( 405 );
		}
		$this->handoff( 'POST' === $method );
	}

	/**
	 * Restore and recovery: the folder written by Restore\Handoff.
	 *
	 * @param bool $post Whether this is a JSON request.
	 */
	private function handoff( bool $post ): void {
		$base     = Fs::untrail( Fs::normalize( (string) ( $this->config['base'] ?? '' ) ) );
		$store    = new Store( $base . '/' . $this->data_folder( 'data' ) );
		$embedded = is_array( $this->config['envelope'] ?? null );
		$envelope = $embedded ? $this->config['envelope'] : $store->envelope();
		$mode     = is_array( $envelope ) ? (string) ( $envelope['mode'] ?? '' ) : '';
		$host     = $this->config['host'] ?? null;
		// Restores run inside WordPress (a host); the recovery file runs on its own.
		if ( ! ( 'restore' === $mode && $host instanceof Host && ! $embedded ) && ! ( 'recovery' === $mode && $embedded && null === $host ) ) {
			Http::deny( 404 );
		}
		$this->mode = $mode;

		if ( $embedded && $store->finished() ) {
			if ( $post ) {
				Http::json(
					array(
						'ok'      => false,
						'code'    => 'finished',
						'message' => 'This recovery file has already restored the site. Delete it from your server.',
					),
					410
				);
			}
			$this->page( 'finished' );
		}
		if ( $embedded && $post && ! $store->ensure() ) {
			$this->unavailable( true, sprintf( 'The recovery file can\'t create its working folder %s next to it. Make the folder it is in writable for the web server, then try again.', basename( $store->dir() ) ) );
		}

		if ( $post && ! Http::is_own_request() ) {
			Http::deny( 403 );
		}
		$secret = $post ? Http::request_key() : Http::query_key();
		if ( '' === $secret ) {
			if ( ! $post ) {
				// Links carry the key in the fragment (#token=, #key=), which the
				// browser keeps to itself: the page reads it and sends it with
				// each request. Links with ?token= or ?key= still work.
				$this->page();
			}
			$this->forbidden( $post );
		}

		$gate = $store->gate();
		$ip   = Http::client_ip();
		$raw  = Vault::token_bytes( $secret );
		$salt = base64_decode( (string) ( $envelope['salt'] ?? '' ), true );
		if ( null === $raw || ! is_string( $salt ) || ! hash_equals( (string) ( $envelope['verifier'] ?? '' ), bin2hex( Vault::derive( $raw, 'verify', $salt ) ) ) ) {
			$this->refuse( $gate, $ip, $post );
		}
		if ( 'secretbox' === ( $envelope['plan']['alg'] ?? '' ) && ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$this->unavailable( $post, 'This server\'s PHP has no sodium extension, which the restorer needs. Ask your hosting provider to turn on the PHP sodium extension.' );
		}

		$plain = Vault::open( $envelope['plan'] ?? null, Vault::derive( $raw, 'plan', $salt ) );
		$plan  = null === $plain ? null : json_decode( $plain, true );
		if ( ! is_array( $plan ) || ( $plan['mode'] ?? '' ) !== $mode ) {
			$this->refuse( $gate, $ip, $post );
		}
		$gate->clear( $ip );
		if ( $embedded && ! self::recovery_active( $plan, $raw ) ) {
			$this->revoked( $post );
		}

		$this->context = new Context( $mode, $base, (string) ( $this->config['script'] ?? '' ), $store, Vault::derive( $raw, 'state', $salt ), $plan, $host instanceof Host ? $host : null );
		$this->state   = $this->load_state();
		if ( ! $this->usable( $plan ) ) {
			$this->forbidden( $post );
		}

		if ( ! $post ) {
			$this->page();
		}
		$this->dispatch( Http::input( isset( $this->config['input'] ) && is_string( $this->config['input'] ) ? $this->config['input'] : null ) );
	}

	/**
	 * Whether the recovery file's key is still the current one: the plugin
	 * keeps a marker for it in the storage folder (see Vault::marker()), and
	 * removes or replaces it when the recovery file is turned off or gets a
	 * new key.
	 *
	 * @param array<string, mixed> $plan Plan.
	 * @param string               $raw  Key bytes.
	 */
	private static function recovery_active( array $plan, string $raw ): bool {
		$storage = Fs::untrail( Fs::normalize( (string) ( $plan['paths']['storage'] ?? '' ) ) );
		$marker  = '' !== $storage ? Fs::read( $storage . '/recovery/active', 128 ) : null;
		return null !== $marker && hash_equals( Vault::marker( $raw ), trim( $marker ) );
	}

	/**
	 * A recovery file that was turned off or replaced by one with a new key.
	 *
	 * @param bool $post Whether this is a JSON request.
	 */
	private function revoked( bool $post ): void {
		$message = 'This recovery file was turned off or replaced by one with a new key in the plugin, so it won\'t run. Use your newest recovery file, or download a new one under Backups → Recovery while WordPress still works.';
		if ( $post ) {
			Http::json(
				array(
					'ok'      => false,
					'code'    => 'revoked',
					'message' => $message,
				),
				403
			);
		}
		Http::html( View::notice( $this->mode, 'This recovery file no longer works', array( $message, 'If the backup folder was moved, download a new recovery file too: this one looks for the backups in the old place.' ), Http::nonce(), self::VERSION ), 403 );
	}

	/**
	 * Name of the working folder (config key data): letters, digits and
	 * dashes only.
	 *
	 * @param string $fallback Name when none is configured.
	 */
	private function data_folder( string $fallback ): string {
		$name = (string) ( $this->config['data'] ?? '' );
		return preg_match( '/^[A-Za-z0-9-]{4,64}$/', $name ) ? $name : $fallback;
	}

	/**
	 * Run one action and answer with the state.
	 *
	 * @param array<string, mixed> $input Request.
	 */
	private function dispatch( array $input ): void {
		$action         = is_string( $input['action'] ?? null ) ? $input['action'] : 'status';
		$this->log_from = max( 0, (int) ( $input['log_from'] ?? 0 ) );

		try {
			switch ( $action ) {
				case 'status':
					break;
				case 'select':
					$this->select( $input );
					break;
				case 'check':
					$this->check();
					break;
				case 'start':
					$this->start( $input );
					break;
				case 'run':
					$this->run();
					break;
				case 'retry':
					$this->retry( ! empty( $input['restart'] ) );
					break;
				case 'back':
					$this->back();
					break;
				case 'cancel':
					$this->cancel();
					break;
				default:
					$this->reply( 400, 'Unknown request.' );
			}
		} catch ( \Throwable $e ) {
			$this->context->store->unlock();
			$info = Runner::describe( $e );
			$this->reply( $e instanceof RestorerException ? 422 : 500, $info['message'], $info['hint'] );
		}
		$this->reply();
	}

	/**
	 * Recovery: choose a backup.
	 *
	 * @param array<string, mixed> $input Request.
	 * @throws RestorerException In another mode or after the start.
	 */
	private function select( array $input ): void {
		$this->require_mode( 'recovery' );
		$this->require_not_started();
		$job                   = Planner::from_selection( $this->context->plan, $input );
		$this->state['job']    = $job;
		$this->state['phase']  = 'ready';
		$this->state['checks'] = Preflight::run( $job, $this->context );
		$this->save();
	}

	/**
	 * Run the server check again.
	 *
	 * @throws RestorerException When there's nothing to check.
	 */
	private function check(): void {
		if ( 'ready' !== $this->state['phase'] || ! is_array( $this->state['job'] ) ) {
			throw new RestorerException( 'There is nothing to check yet.' );
		}
		$this->state['checks'] = Preflight::run( $this->state['job'], $this->context );
		$this->save();
	}

	/**
	 * Start the restore after a fresh check.
	 *
	 * @param array<string, mixed> $input Request (confirm.overwrite, confirm.unverified).
	 * @throws RestorerException When it can't start.
	 */
	private function start( array $input ): void {
		if ( 'ready' !== $this->state['phase'] || ! is_array( $this->state['job'] ) ) {
			throw new RestorerException( 'The restore can\'t be started now.' );
		}
		if ( ! $this->context->store->lock() ) {
			$this->busy();
		}

		$confirm                      = is_array( $input['confirm'] ?? null ) ? $input['confirm'] : array();
		$job                          = $this->state['job'];
		$job['confirm']['overwrite']  = ! empty( $confirm['overwrite'] );
		$job['confirm']['unverified'] = ! empty( $confirm['unverified'] ) || ! empty( $job['confirm']['unverified'] );
		$this->state['job']           = $job;
		$this->state['checks']        = Preflight::run( $job, $this->context );
		$problem                      = Preflight::blocking( $this->state['checks'], $job['confirm'] );
		if ( '' !== $problem ) {
			$this->save();
			$this->context->store->unlock();
			$this->reply( 409, $problem );
		}

		$runner = new Runner( $this->context, $this->state );
		$runner->start();
		$this->state = $runner->state();
		$this->save();
		$this->context->store->unlock();
	}

	/**
	 * One slice of work.
	 */
	private function run(): void {
		if ( 'running' !== $this->state['phase'] ) {
			return;
		}
		if ( ! $this->context->store->lock() ) {
			$this->busy();
		}
		// Another request may have saved newer progress meanwhile.
		$this->state = $this->load_state();
		if ( 'running' === $this->state['phase'] ) {
			$runner = new Runner( $this->context, $this->state );
			$runner->slice( $this->started + self::budget() );
			$this->state  = $runner->state();
			$this->closed = $runner->closed();
			$this->save();
		}
		$this->context->store->unlock();
	}

	/**
	 * Continue (or start over) a failed step.
	 *
	 * @param bool $restart Start the step over.
	 */
	private function retry( bool $restart ): void {
		if ( ! $this->context->store->lock() ) {
			$this->busy();
		}
		$this->state = $this->load_state();
		$runner      = new Runner( $this->context, $this->state );
		$runner->retry( $restart );
		$this->state = $runner->state();
		$this->save();
		$this->context->store->unlock();
	}

	/**
	 * Back to choosing a backup (recovery).
	 *
	 * @throws RestorerException After the start, or in restore mode.
	 */
	private function back(): void {
		$this->require_not_started();
		if ( 'recovery' !== $this->mode ) {
			throw new RestorerException( 'There is nothing to go back to.' );
		}
		$this->state['job']    = null;
		$this->state['phase']  = 'choose';
		$this->state['checks'] = array();
		$this->save();
	}

	/**
	 * Restore mode, before the start: remove the restorer and go back.
	 *
	 * @throws RestorerException After the start.
	 */
	private function cancel(): void {
		$this->require_mode( 'restore' );
		$this->require_not_started();
		$url = (string) ( $this->state['job']['return_url'] ?? '' );
		@unlink( $this->context->store->dir() . '/' . Store::PLAN );
		if ( null !== $this->context->host ) {
			$this->context->host->remove();
		}
		$this->closed = true;
		Http::json(
			array(
				'ok'        => true,
				'cancelled' => true,
				'url'       => $url,
			)
		);
	}

	/**
	 * Answer with the state for the page.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Message for the person ('' on success).
	 * @param string $hint    What to do next.
	 */
	private function reply( int $status = 200, string $message = '', string $hint = '' ): void {
		Http::json(
			array(
				'ok'      => 200 === $status,
				'message' => $message,
				'hint'    => $hint,
				'state'   => $this->view(),
			),
			$status
		);
	}

	/**
	 * What the page needs to know.
	 *
	 * @return array<string, mixed>
	 */
	private function view(): array {
		$state    = $this->state;
		$job      = is_array( $state['job'] ?? null ) ? $state['job'] : null;
		$manifest = null;
		if ( null !== $job ) {
			$last     = end( $job['backups'] );
			$manifest = $last['manifest'];
		}
		$log = Runner::log_since( $state, $this->log_from );

		$view = array(
			'mode'     => $this->mode,
			'phase'    => (string) $state['phase'],
			'summary'  => null !== $manifest ? Planner::summary( $manifest, $job ) : null,
			'checks'   => (array) $state['checks'],
			'confirm'  => null !== $job ? $job['confirm'] : array(),
			'steps'    => Runner::steps_view( $state ),
			'percent'  => Runner::percent( $state ),
			'label'    => (string) ( $state['progress']['label'] ?? '' ),
			'error'    => $state['error'],
			'done'     => $state['done'],
			'started'  => (int) $state['started'],
			'now'      => time(),
			'saved'    => null !== $this->context ? $this->context->store->modified( 'state' ) : 0,
			'log'      => $log['entries'],
			'log_next' => $log['next'],
		);

		if ( 'recovery' === $this->mode ) {
			if ( 'choose' === $state['phase'] ) {
				$view['backups'] = Planner::list_backups( $this->context->plan );
			}
			$view['selection'] = null !== $job ? (string) ( $job['selection'] ?? '' ) : '';
		}
		if ( 'restore' === $this->mode ) {
			$view['return_url'] = null !== $job ? (string) $job['return_url'] : '';
		}
		return $view;
	}

	/**
	 * The saved state, or a fresh one.
	 *
	 * @return array<string, mixed>
	 */
	private function load_state(): array {
		$state = $this->context->store->read( 'state', $this->context->key );
		if ( ! is_array( $state ) || 1 !== (int) ( $state['v'] ?? 0 ) ) {
			$state = Runner::new_state( $this->mode );
		}
		if ( 'restore' === $this->mode && null === $state['job'] && 'ready' === $state['phase'] ) {
			try {
				$state['job'] = Planner::from_plan( $this->context->plan );
			} catch ( \Throwable $e ) {
				$state['phase'] = 'blocked';
				$state['error'] = array(
					'step'  => '',
					'label' => '',
				) + Runner::describe( $e );
			}
		}
		return $state;
	}

	/**
	 * Save the state (unless the restorer has removed itself).
	 */
	private function save(): void {
		if ( ! $this->closed && null !== $this->context ) {
			$this->context->store->write( 'state', $this->state, $this->context->key );
		}
	}

	/**
	 * Whether a restore link may still be used: unused, and either not
	 * started within its hour or started and not older than two days.
	 *
	 * @param array<string, mixed> $plan Plan.
	 */
	private function usable( array $plan ): bool {
		if ( 'restore' !== $this->mode ) {
			return true;
		}
		$now     = time();
		$created = (int) ( $plan['created'] ?? 0 );
		$expires = (int) ( $plan['expires'] ?? 0 );
		if ( 'done' === $this->state['phase'] || $now > $created + self::RESTORE_MAX_AGE ) {
			return false;
		}
		return ! empty( $this->state['started'] ) || 0 === $expires || $now <= $expires;
	}

	/**
	 * Show the page.
	 *
	 * @param string $variant '' or "finished" (recovery file).
	 */
	private function page( string $variant = '' ): void {
		Http::html( View::page( $this->mode, $variant, Http::nonce(), self::VERSION, $this->initial(), (string) ( $this->config['endpoint'] ?? '' ) ) );
	}

	/**
	 * Where a restore stands, for the page before its script has loaded the
	 * state.
	 *
	 * @return array<string, mixed>
	 */
	private function initial(): array {
		if ( null === $this->context || ! in_array( $this->mode, array( 'restore', 'recovery' ), true ) ) {
			return array();
		}
		$state = $this->state;
		$steps = array_values( (array) ( $state['steps'] ?? array() ) );
		$index = (int) ( $state['current'] ?? 0 );
		$mode  = (string) ( $state['job']['mode'] ?? '' );
		$error = is_array( $state['error'] ?? null ) ? (string) ( $state['error']['message'] ?? '' ) : '';
		return array(
			'phase'   => (string) ( $state['phase'] ?? '' ),
			'step'    => isset( $steps[ $index ] ) ? Runner::label( (string) $steps[ $index ], $mode ) : '',
			'number'  => $index + 1,
			'count'   => count( $steps ),
			'percent' => Runner::percent( $state ),
			'started' => (int) ( $state['started'] ?? 0 ),
			'error'   => $error,
		);
	}

	/**
	 * Wrong, expired or used token or key: 403. JSON requests get the code
	 * only; the page says what to do next, without telling why exactly.
	 *
	 * @param bool $post Whether this is a JSON request.
	 */
	private function forbidden( bool $post ): void {
		if ( $post ) {
			Http::json(
				array(
					'ok'   => false,
					'code' => 'forbidden',
				),
				403
			);
		}
		if ( 'recovery' === $this->mode ) {
			$heading    = 'This key doesn\'t open the recovery file';
			$paragraphs = array(
				'The key is wrong or incomplete.',
				'Open the recovery file with the address and key you saved when you set it up: the address ends with "#key=" and a long code. If WordPress still works, you can set up a new recovery file under Backups → Recovery. If it doesn\'t and you have no key, ask your hosting provider for help, or install WordPress and this plugin again and import a backup.',
			);
		} else {
			$heading    = 'This restore link doesn\'t work';
			$paragraphs = array(
				'The link is wrong or incomplete, it has expired, or it was already used. A restore link has to be opened within an hour, and works for one restore only.',
				'Go back to the Backups screen in WordPress and start the restore again. If WordPress doesn\'t load anymore, use your recovery file instead.',
			);
		}
		Http::html( View::notice( $this->mode, $heading, $paragraphs, Http::nonce(), self::VERSION ), 403 );
	}

	/**
	 * Wrong token or key: say how long to wait when this client (or everyone)
	 * tried too often, otherwise count it and refuse. The lockout only ever
	 * answers wrong keys, so wrong keys from others never block the right one.
	 *
	 * @param Gate   $gate Lockout counter.
	 * @param string $ip   Client address.
	 * @param bool   $post Whether this is a JSON request.
	 */
	private function refuse( Gate $gate, string $ip, bool $post ): void {
		$wait = $gate->wait( $ip );
		if ( $wait > 0 ) {
			$this->locked( $post, $wait );
		}
		$gate->fail( $ip );
		$this->forbidden( $post );
	}

	/**
	 * Too many wrong keys.
	 *
	 * @param bool $post Whether this is a JSON request.
	 * @param int  $wait Seconds to wait.
	 */
	private function locked( bool $post, int $wait ): void {
		$minutes = max( 1, (int) ceil( $wait / 60 ) );
		$when    = 1 === $minutes ? 'a minute' : $minutes . ' minutes';
		if ( ! $post ) {
			Http::html(
				View::notice(
					$this->mode,
					'Please wait a moment',
					array(
						'This page was opened with a wrong link too often, so it is locked for a while to keep your site safe.',
						sprintf( 'Try again in %s, and make sure you copy the whole link: it ends with a long code.', $when ),
					),
					Http::nonce(),
					self::VERSION
				),
				429,
				$wait
			);
		}
		Http::json(
			array(
				'ok'      => false,
				'code'    => 'locked',
				'message' => sprintf( 'Too many wrong keys. For your security, try again in %s.', $when ),
			),
			429,
			$wait
		);
	}

	/**
	 * The server lacks something the restorer needs.
	 *
	 * @param bool   $post    Whether this is a JSON request.
	 * @param string $message Message.
	 */
	private function unavailable( bool $post, string $message ): void {
		if ( ! $post ) {
			Http::html( View::notice( $this->mode, 'The restore can\'t run on this server', array( $message ), Http::nonce(), self::VERSION ), 503 );
		}
		Http::json(
			array(
				'ok'      => false,
				'code'    => 'unavailable',
				'message' => $message,
			),
			503
		);
	}

	/**
	 * Another request holds the run lock.
	 */
	private function busy(): void {
		Http::json(
			array(
				'ok'      => false,
				'busy'    => true,
				'message' => 'Another step is still running.',
			),
			409
		);
	}

	/**
	 * Refuse actions of another mode.
	 *
	 * @param string $mode Mode the action belongs to.
	 * @throws RestorerException In another mode.
	 */
	private function require_mode( string $mode ): void {
		if ( $mode !== $this->mode ) {
			throw new RestorerException( 'This action isn\'t available here.' );
		}
	}

	/**
	 * Refuse changes after the start.
	 *
	 * @throws RestorerException After the start.
	 */
	private function require_not_started(): void {
		if ( ! empty( $this->state['started'] ) || ! in_array( $this->state['phase'], array( 'choose', 'ready', 'blocked' ), true ) ) {
			throw new RestorerException( 'The restore has already started.' );
		}
	}

	/**
	 * Seconds a slice may work: 15, less when PHP's time limit is short.
	 */
	private static function budget(): float {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A restore slice may need up to two minutes; the function may be disabled.
		}
		$max = (int) ini_get( 'max_execution_time' );
		return $max > 0 ? min( 15.0, max( 3.0, $max - 10.0 ) ) : 15.0;
	}
}
