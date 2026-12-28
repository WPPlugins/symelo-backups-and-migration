<?php
/**
 * What a job handler gets for one slice.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * The job being worked on, its deadline and helpers for state, progress,
 * logs and warnings. checkpoint() saves the job file at once; the runner
 * also saves it at the end of the slice.
 */
final class Context {

	/**
	 * Job warnings kept in the job file; more go to the log only.
	 */
	const MAX_WARNINGS = 50;

	private Plugin $plugin;
	private JobStore $store;

	/**
	 * The job.
	 *
	 * @var array<string, mixed>
	 */
	private array $job;

	private float $deadline;
	private float $started;
	private bool $worked       = false;
	private float $cancel_seen = 0.0;
	private bool $cancelled    = false;

	/**
	 * Constructor.
	 *
	 * @param Plugin               $plugin   Plugin.
	 * @param JobStore             $store    Job files.
	 * @param array<string, mixed> $job      Job.
	 * @param float                $deadline microtime(true) to stop by.
	 */
	public function __construct( Plugin $plugin, JobStore $store, array $job, float $deadline ) {
		$this->plugin   = $plugin;
		$this->store    = $store;
		$this->job      = $job;
		$this->deadline = $deadline;
		$this->started  = microtime( true );
	}

	public function plugin(): Plugin {
		return $this->plugin;
	}

	public function id(): string {
		return (string) $this->job['id'];
	}

	public function type(): string {
		return (string) $this->job['type'];
	}

	/**
	 * The job as it is now.
	 *
	 * @return array<string, mixed>
	 */
	public function job(): array {
		return $this->job;
	}

	/**
	 * A job option.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Value when missing.
	 * @return mixed
	 */
	public function option( string $key, $fallback = null ) {
		return array_key_exists( $key, (array) $this->job['options'] ) ? $this->job['options'][ $key ] : $fallback;
	}

	/**
	 * A state value.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Value when missing.
	 * @return mixed
	 */
	public function get( string $key, $fallback = null ) {
		$state = (array) $this->job['state'];
		return array_key_exists( $key, $state ) ? $state[ $key ] : $fallback;
	}

	/**
	 * Set a state value.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value (JSON-serialisable; keep it small).
	 */
	public function set( string $key, $value ): void {
		$state         = (array) $this->job['state'];
		$state[ $key ] = $value;

		$this->job['state'] = $state;
	}

	/**
	 * Add values to the job result.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	public function result( array $values ): void {
		$this->job['result'] = array_merge( (array) $this->job['result'], $values );
	}

	/**
	 * Update the progress shown to admins.
	 *
	 * @param float  $percent 0-100.
	 * @param string $step    Machine name of the step.
	 * @param string $label   What is happening, for admins.
	 */
	public function progress( float $percent, string $step, string $label ): void {
		$this->job['progress'] = array(
			'percent' => round( max( 0.0, min( 100.0, $percent ) ), 1 ),
			'step'    => $step,
			'label'   => Message::plain( $label ),
		);
	}

	/**
	 * Add a line to the job log.
	 *
	 * @param string $message Message.
	 * @param string $level   info, warning or error.
	 */
	public function log( string $message, string $level = 'info' ): void {
		JobLog::write( $this->id(), $message, $level );
	}

	/**
	 * Add a warning (shown with the job and in the log).
	 *
	 * @param string $message Message for admins.
	 */
	public function warn( string $message ): void {
		$message = Message::plain( $message ); // Warnings may carry escaped exception messages.
		$this->log( $message, 'warning' );

		$warnings = (array) $this->job['warnings'];
		$more     = (int) ( $this->job['result']['more_warnings'] ?? 0 );
		if ( count( $warnings ) < self::MAX_WARNINGS ) {
			$warnings[]            = $message;
			$this->job['warnings'] = $warnings;
		} else {
			$this->result( array( 'more_warnings' => $more + 1 ) );
		}
	}

	/**
	 * Save the job file now (call after state changes that must survive a
	 * crash of this request).
	 */
	public function checkpoint(): void {
		$this->store->write( $this->job );
	}

	public function deadline(): float {
		return $this->deadline;
	}

	/**
	 * Seconds left in this slice.
	 */
	public function time_left(): float {
		return $this->deadline - microtime( true );
	}

	/**
	 * Whether the slice's time is up.
	 */
	public function expired(): bool {
		return microtime( true ) >= $this->deadline;
	}

	/**
	 * Note that this slice made progress (see has_worked()).
	 */
	public function worked(): void {
		$this->worked = true;
	}

	/**
	 * Whether this slice already made progress. Long single operations
	 * (hashing a big file) start only in a fresh slice, so they get the
	 * whole budget.
	 */
	public function has_worked(): bool {
		return $this->worked;
	}

	/**
	 * Seconds since the slice started.
	 */
	public function elapsed(): float {
		return microtime( true ) - $this->started;
	}

	/**
	 * Whether PHP is close to its memory limit.
	 */
	public function low_memory(): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit > 0 && memory_get_usage( true ) > $limit * 0.75;
	}

	/**
	 * Whether the admin asked to cancel this job (checked at most once a second).
	 */
	public function cancel_requested(): bool {
		if ( $this->cancelled ) {
			return true;
		}
		$now = microtime( true );
		if ( $now - $this->cancel_seen >= 1.0 ) {
			$this->cancel_seen = $now;
			$this->cancelled   = $this->store->cancel_requested( $this->id() );
		}
		return $this->cancelled;
	}

	/**
	 * Whether the handler should save its state and return: time is up,
	 * the job was cancelled, or memory is short after some progress (a
	 * slice that starts short on memory still does one unit of work).
	 */
	public function should_stop(): bool {
		return $this->expired() || $this->cancel_requested() || ( $this->worked && $this->low_memory() );
	}

	/**
	 * Don't run the next slice before this time (a destination asked to
	 * retry later). The runner schedules the next slice for then instead of
	 * starting it at once.
	 *
	 * @param float $timestamp microtime(true) value.
	 */
	public function delay_until( float $timestamp ): void {
		$this->job['runner']['wait_until'] = (int) ceil( $timestamp );
	}

	/**
	 * Scratch folder of this job (deleted when the job finishes).
	 *
	 * @param string $name File name inside it ('' for the folder).
	 */
	public function tmp( string $name = '' ): string {
		$dir = JobStore::tmp_dir( $this->id() );
		return '' === $name ? $dir : $dir . '/' . $name;
	}
}
