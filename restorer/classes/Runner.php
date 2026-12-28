<?php
/**
 * Runs the restore steps in slices.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

use Symelo\Backups\Format\FormatException;

/**
 * The state machine. State (saved encrypted in state.json between requests):
 *
 *     v, phase (choose|ready|running|failed|blocked|done), job, checks,
 *     steps [ids], current (index), step_state, progress {fraction, label},
 *     error {step, label, message, hint}, done {url, notes, failed, warnings}, started, finished,
 *     memo {maintenance, database, warnings, warned (warnings in the log), failed_files,
 *     failed_late (files that couldn't be written), ...}, log [[time, level, text]], log_base
 *
 * A failed step keeps its state, so "Try again" continues where it stopped
 * and "Start this step over" begins it afresh.
 */
final class Runner {

	/**
	 * Share of the progress bar per step.
	 */
	const WEIGHTS = array(
		'verify'      => 8,
		'maintenance' => 1,
		'files'       => 45,
		'cleanup'     => 4,
		'database'    => 30,
		'replace'     => 10,
		'finish'      => 2,
	);

	const LABELS = array(
		'verify'      => 'Checking the backup files',
		'maintenance' => 'Turning on maintenance mode',
		'files'       => 'Restoring files',
		'cleanup'     => 'Removing plugins and themes installed after the backup',
		'database'    => 'Restoring the database',
		'replace'     => 'Updating addresses in the database',
		'finish'      => 'Finishing up',
	);

	const MAX_LOG = 1000;

	private Context $context;

	/**
	 * State.
	 *
	 * @var array<string, mixed>
	 */
	private array $state;

	private bool $closed = false;

	/**
	 * Constructor.
	 *
	 * @param Context              $context Request context.
	 * @param array<string, mixed> $state   State.
	 */
	public function __construct( Context $context, array $state ) {
		$this->context = $context;
		$this->state   = $state;
	}

	/**
	 * A fresh state.
	 *
	 * @param string $mode restore or recovery.
	 * @return array<string, mixed>
	 */
	public static function new_state( string $mode ): array {
		$phases = array(
			'restore'  => 'ready',
			'recovery' => 'choose',
		);
		return array(
			'v'          => 1,
			'phase'      => $phases[ $mode ] ?? 'ready',
			'job'        => null,
			'checks'     => array(),
			'steps'      => array(),
			'current'    => 0,
			'step_state' => array(),
			'progress'   => array(
				'fraction' => 0,
				'label'    => '',
			),
			'error'      => null,
			'done'       => null,
			'started'    => 0,
			'finished'   => 0,
			'memo'       => array(),
			'log'        => array(),
			'log_base'   => 0,
		);
	}

	/**
	 * Steps a job needs, in order.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return string[]
	 */
	public static function plan_steps( array $job ): array {
		$steps = array();
		if ( ! empty( $job['verify'] ) ) {
			$steps[] = 'verify';
		}
		// The recovery file restores files only and has no maintenance mode of its own:
		// it is used when the site doesn't load anyway.
		if ( 'recovery' !== $job['mode'] ) {
			$steps[] = 'maintenance';
		}
		$has_parts = false;
		foreach ( $job['backups'] as $backup ) {
			$has_parts = $has_parts || (bool) $backup['files']['parts'];
		}
		if ( $has_parts && array_intersect( Planner::FILE_PARTS, $job['components'] ) ) {
			$steps[] = 'files';
		}
		if ( ! empty( $job['delete_extra'] ) && array_intersect( array( 'plugins', 'themes' ), $job['components'] ) ) {
			$steps[] = 'cleanup';
		}
		if ( 'recovery' !== $job['mode'] && in_array( 'database', $job['components'], true ) && null !== Planner::database_backup( $job ) ) {
			$steps[] = 'database';
			if ( Planner::pairs( $job['replace'] ) ) {
				$steps[] = 'replace';
			}
		}
		$steps[] = 'finish';
		return $steps;
	}

	/**
	 * Label of a step.
	 *
	 * @param string $step Step ID.
	 * @param string $mode Mode.
	 */
	public static function label( string $step, string $mode = '' ): string {
		unset( $mode ); // Same labels in both modes.
		return self::LABELS[ $step ] ?? $step;
	}

	/**
	 * Overall progress, 0-100.
	 *
	 * @param array<string, mixed> $state State.
	 */
	public static function percent( array $state ): int {
		if ( 'done' === $state['phase'] ) {
			return 100;
		}
		$steps = (array) $state['steps'];
		$total = 0;
		$done  = 0.0;
		foreach ( $steps as $i => $step ) {
			$weight = self::WEIGHTS[ $step ] ?? 1;
			$total += $weight;
			if ( $i < $state['current'] ) {
				$done += $weight;
			} elseif ( $i === $state['current'] ) {
				$done += $weight * max( 0.0, min( 1.0, (float) ( $state['progress']['fraction'] ?? 0 ) ) );
			}
		}
		return $total > 0 ? (int) min( 99, floor( 100 * $done / $total ) ) : 0;
	}

	/**
	 * Steps with their status, for the page.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<int, array<string, string>>
	 */
	public static function steps_view( array $state ): array {
		$mode = (string) ( $state['job']['mode'] ?? '' );
		$out  = array();
		foreach ( (array) $state['steps'] as $i => $step ) {
			if ( 'done' === $state['phase'] || $i < $state['current'] ) {
				$status = 'done';
			} elseif ( $i === $state['current'] ) {
				$status = 'failed' === $state['phase'] ? 'failed' : 'running';
			} else {
				$status = 'pending';
			}
			$out[] = array(
				'id'     => $step,
				'label'  => self::label( $step, $mode ),
				'status' => $status,
			);
		}
		return $out;
	}

	/**
	 * Log entries from an absolute position on.
	 *
	 * @param array<string, mixed> $state State.
	 * @param int                  $from  First entry wanted.
	 * @return array{entries: array<int, array<string, mixed>>, next: int}
	 */
	public static function log_since( array $state, int $from ): array {
		$base    = (int) $state['log_base'];
		$entries = array();
		foreach ( array_slice( (array) $state['log'], max( 0, $from - $base ) ) as $entry ) {
			$entries[] = array(
				't' => (int) $entry[0],
				'l' => (string) $entry[1],
				'm' => (string) $entry[2],
			);
		}
		return array(
			'entries' => $entries,
			'next'    => $base + count( (array) $state['log'] ),
		);
	}

	/**
	 * Message and hint for an error.
	 *
	 * @param \Throwable $e Error.
	 * @return array{message: string, hint: string}
	 */
	public static function describe( \Throwable $e ): array {
		if ( $e instanceof RestorerException ) {
			return array(
				'message' => $e->getMessage(),
				'hint'    => $e->hint(),
			);
		}
		if ( $e instanceof FormatException ) {
			$hints = array(
				FormatException::CORRUPT        => 'The backup file is damaged or incomplete. Copy it to the server again, or choose another backup.',
				FormatException::WRONG_PASSWORD => 'Check the encryption password. It\'s the one set in the backup settings of the site the backup comes from.',
				FormatException::DATABASE       => 'The message above comes from the database server. Check that it\'s running and that the database user has all privileges, then try again.',
				FormatException::UNSAFE_PATH    => 'The backup contains a file path outside the site folder, which was not restored. The backup may have been changed; choose another one.',
				FormatException::UNSUPPORTED    => 'This backup needs something this server doesn\'t offer. Ask your hosting provider about the PHP extensions zlib and sodium.',
				FormatException::IO             => 'Check that the web server can write to the site\'s folders and that the disk isn\'t full, then try again.',
			);
			return array(
				'message' => $e->getMessage(),
				'hint'    => $hints[ $e->getCode() ] ?? 'Try again. If it keeps happening, copy the log and contact support.',
			);
		}
		return array(
			'message' => sprintf( 'Unexpected error: %1$s (%2$s line %3$d)', $e->getMessage(), basename( $e->getFile() ), $e->getLine() ),
			'hint'    => 'Try again. If it keeps happening, copy the log and contact support.',
		);
	}

	/**
	 * The current state.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		return $this->state;
	}

	/**
	 * Whether the restorer's files are gone (nothing may be saved any more).
	 */
	public function closed(): bool {
		return $this->closed;
	}

	/**
	 * Start the job.
	 */
	public function start(): void {
		$job                       = (array) $this->state['job'];
		$this->state['steps']      = self::plan_steps( $job );
		$this->state['current']    = 0;
		$this->state['step_state'] = array();
		$this->state['phase']      = 'running';
		$this->state['started']    = time();
		$this->state['error']      = null;
		$this->state['memo']       = array();
		$this->log( sprintf( 'Started: %s.', implode( ', ', (array) $job['components'] ) ) );
	}

	/**
	 * Work until the deadline.
	 *
	 * @param float $deadline microtime(true) to stop by.
	 */
	public function slice( float $deadline ): void {
		if ( 'running' !== $this->state['phase'] ) {
			return;
		}
		$job   = (array) $this->state['job'];
		$steps = new Steps( $this, $this->context, $job );

		while ( 'running' === $this->state['phase'] ) {
			$index = (int) $this->state['current'];
			if ( $index >= count( $this->state['steps'] ) ) {
				$this->complete( $steps );
				return;
			}

			$step = (string) $this->state['steps'][ $index ];
			$st   = is_array( $this->state['step_state'] ) ? $this->state['step_state'] : array();
			if ( ! isset( $st['_'] ) ) {
				$st['_'] = 1;
				$this->log( self::label( $step, (string) $job['mode'] ) . '…' );
			}

			try {
				$steps->keep_maintenance();
				$done = $steps->run( $step, $st, $deadline );
			} catch ( \Throwable $e ) {
				$this->state['step_state'] = $st;
				$this->fail( $step, $e );
				return;
			}

			$this->state['step_state'] = $st;
			if ( ! $done ) {
				return;
			}
			$this->state['current']    = $index + 1;
			$this->state['step_state'] = array();
			$this->state['progress']   = array(
				'fraction' => 0,
				'label'    => '',
			);
			// After the last step the restore completes in this request: the
			// next one may already run with the restored database and plugins.
			if ( microtime( true ) >= $deadline && $index + 1 < count( $this->state['steps'] ) ) {
				return;
			}
		}
	}

	/**
	 * Continue after a failed step.
	 *
	 * @param bool $restart Start the step over instead of continuing it.
	 */
	public function retry( bool $restart ): void {
		if ( 'failed' !== $this->state['phase'] ) {
			return;
		}
		$this->state['phase'] = 'running';
		$this->state['error'] = null;
		if ( $restart ) {
			$this->state['step_state'] = array();
			$this->log( 'Starting the step over.' );
		} else {
			$this->log( 'Trying again.' );
		}
	}

	/**
	 * Add a log line. Never pass secrets.
	 *
	 * @param string $message Text.
	 * @param string $level   info, warning or error.
	 */
	public function log( string $message, string $level = 'info' ): void {
		$this->state['log'][] = array( time(), $level, $message );
		if ( 'warning' === $level ) {
			$this->remember( 'warned', (int) $this->recall( 'warned' ) + 1 );
		}
		$over = count( $this->state['log'] ) - self::MAX_LOG;
		if ( $over > 0 ) {
			$this->state['log']       = array_slice( $this->state['log'], $over );
			$this->state['log_base'] += $over;
		}
	}

	/**
	 * Progress within the current step.
	 *
	 * @param float  $fraction 0 to 1.
	 * @param string $label    What is happening.
	 */
	public function progress( float $fraction, string $label ): void {
		$this->state['progress'] = array(
			'fraction' => max( 0.0, min( 1.0, $fraction ) ),
			'label'    => $label,
		);
	}

	/**
	 * Keep a value for later steps.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function remember( string $key, $value ): void {
		$this->state['memo'][ $key ] = $value;
	}

	/**
	 * A value kept by an earlier step.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function recall( string $key ) {
		return $this->state['memo'][ $key ] ?? null;
	}

	/**
	 * Save the state now, with the step's progress so far.
	 *
	 * @param array<string, mixed> $st Step state.
	 */
	public function checkpoint( array $st ): void {
		$this->state['step_state'] = $st;
		if ( ! $this->closed ) {
			$this->context->store->write( 'state', $this->state, $this->context->key );
		}
	}

	/**
	 * Record a failed step.
	 *
	 * @param string     $step Step ID.
	 * @param \Throwable $e    Error.
	 */
	private function fail( string $step, \Throwable $e ): void {
		$info                 = self::describe( $e );
		$this->state['phase'] = 'failed';
		$this->state['error'] = array(
			'step'    => $step,
			'label'   => self::label( $step, (string) ( $this->state['job']['mode'] ?? '' ) ),
			'message' => $info['message'],
			'hint'    => $info['hint'],
		);
		$this->log( $info['message'], 'error' );
	}

	/**
	 * All steps done: clean up and report.
	 *
	 * @param Steps $steps Steps.
	 */
	private function complete( Steps $steps ): void {
		$this->state['phase']    = 'done';
		$this->state['finished'] = time();
		$this->state['progress'] = array(
			'fraction' => 1,
			'label'    => '',
		);
		$this->log( 'The restore is complete.' );
		// From here on the working files are removed; nothing is saved any more.
		$this->closed        = true;
		$this->state['done'] = $steps->complete();
	}
}
