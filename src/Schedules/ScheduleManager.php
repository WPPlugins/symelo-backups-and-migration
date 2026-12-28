<?php
/**
 * Backup schedules.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Schedules;

use Symelo\Backups\Installer;
use Symelo\Backups\Plugin;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Support\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules live in the option symelo_backups_schedules (id => schedule).
 * A WP-Cron event every five minutes starts the schedules that are due.
 * Times are in the site's timezone. A run that was missed (no visitors, cron
 * off, server down) runs once when the site wakes up, then the schedule
 * continues at its normal times; missed runs never pile up.
 *
 * Schedule: id, label, enabled, frequency (hourly|every6h|every12h|daily|
 * weekly|monthly), time ("HH:MM"), weekday (0 = Sunday … 6), monthday
 * (1-28), type (full|incremental), full_every (days), components,
 * destinations, keep (count, 0 = no limit), keep_days (0 = no limit),
 * last_run, next_run, last_status, last_backup (plus last_job, last_error).
 * New schedules start from defaults().
 */
final class ScheduleManager {

	const OPTION        = 'symelo_backups_schedules';
	const CRON_HOOK     = 'symelo_backups_schedules';
	const CRON_SCHEDULE = 'symelo_backups_five_minutes';
	const LOCK_NAME     = 'schedules';
	const FREQUENCIES   = array( 'hourly', 'every6h', 'every12h', 'daily', 'weekly', 'monthly' );

	/**
	 * Hours between runs per frequency (for monthly: about a month).
	 */
	const INTERVALS = array(
		'hourly'   => 1,
		'every6h'  => 6,
		'every12h' => 12,
		'daily'    => 24,
		'weekly'   => 168,
		'monthly'  => 744,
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
	 * Register the scheduler hooks.
	 */
	public function register(): void {
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Only checks which schedules are due.
		add_action( self::CRON_HOOK, array( $this, 'tick' ) );
		add_action( 'symelo_backups_job_finished', array( $this, 'job_finished' ) );
		add_action( 'init', array( $this, 'ensure_cron' ), 20 );
	}

	/**
	 * Add the five-minute cron schedule.
	 *
	 * @param mixed $schedules Schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public function cron_schedules( $schedules ): array {
		$schedules                        = (array) $schedules;
		$schedules[ self::CRON_SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (Symelo Backups schedules)', 'symelo-backups-and-migration' ),
		);
		return $schedules;
	}

	/**
	 * Keep the scheduler event (a deploy or another plugin may clear it).
	 */
	public function ensure_cron(): void {
		if ( ( ! is_admin() && ! wp_doing_cron() ) || ! Installer::is_primary_site() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * All schedules.
	 *
	 * @return array<string, array<string, mixed>> id => schedule.
	 */
	public function all(): array {
		$schedules = array();
		foreach ( $this->stored() as $id => $schedule ) {
			$schedules[ (string) $id ] = $this->normalize( (string) $id, (array) $schedule );
		}
		return $schedules;
	}

	/**
	 * One schedule.
	 *
	 * @param string $id Schedule ID.
	 * @return array<string, mixed>|null
	 */
	public function get( string $id ): ?array {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * Values of a new schedule: the single source of defaults for the
	 * schedule form, REST and WP-CLI. Daily at 03:00, incremental with a
	 * full backup every 7 days, the components chosen in the settings, this
	 * server only, keep the newest 7.
	 *
	 * @return array<string, mixed> label, enabled, frequency, time, weekday, monthday, type,
	 *                              full_every, components, destinations, keep, keep_days.
	 */
	public static function defaults(): array {
		$components = array_values( array_intersect( Settings::COMPONENTS, array_map( 'strval', (array) Plugin::instance()->settings()->get( 'components' ) ) ) );
		return array(
			'label'        => '',
			'enabled'      => true,
			'frequency'    => 'daily',
			'time'         => '03:00',
			'weekday'      => 1,
			'monthday'     => 1,
			'type'         => 'incremental',
			'full_every'   => 7,
			'components'   => $components ? $components : array( 'database' ),
			'destinations' => array( 'local' ),
			'keep'         => 7,
			'keep_days'    => 0,
		);
	}

	/**
	 * Create or update a schedule. Keys missing from $raw take their value
	 * from defaults().
	 *
	 * @param string|null          $id  Schedule ID (null for a new one).
	 * @param array<string, mixed> $raw Values (unslashed).
	 * @return string|\WP_Error The ID.
	 */
	public function save( ?string $id, array $raw ) {
		$raw   += self::defaults();
		$errors = array();

		$frequency = (string) $raw['frequency'];
		if ( ! in_array( $frequency, self::FREQUENCIES, true ) ) {
			$errors[]  = __( 'Choose how often the backup runs.', 'symelo-backups-and-migration' );
			$frequency = 'daily';
		}

		$time = trim( (string) $raw['time'] );
		if ( preg_match( '/^(\d{1,2}):(\d{2})$/', $time, $matches ) && (int) $matches[1] < 24 && (int) $matches[2] < 60 ) {
			$time = sprintf( '%02d:%02d', (int) $matches[1], (int) $matches[2] );
		} else {
			$errors[] = __( 'Enter the time as HH:MM, for example 03:00.', 'symelo-backups-and-migration' );
			$time     = '03:00';
		}

		$type = (string) $raw['type'];
		if ( ! in_array( $type, array( 'full', 'incremental' ), true ) ) {
			$errors[] = __( 'The backup type must be full or incremental.', 'symelo-backups-and-migration' );
		}

		$components = array_values( array_intersect( Settings::COMPONENTS, array_map( 'strval', (array) $raw['components'] ) ) );
		if ( ! $components ) {
			$errors[] = __( 'Choose at least one thing to back up.', 'symelo-backups-and-migration' );
		}

		$destinations = array();
		$manager      = $this->plugin->destinations();
		foreach ( array_unique( array_map( 'strval', (array) $raw['destinations'] ) ) as $destination ) {
			if ( '' === $destination ) {
				continue;
			}
			if ( 'local' !== $destination && null === $manager->get( $destination ) ) {
				/* translators: %s: destination ID */
				$errors[] = sprintf( __( 'The destination "%s" doesn\'t exist.', 'symelo-backups-and-migration' ), $destination );
				continue;
			}
			$destinations[] = $destination;
		}

		if ( $errors ) {
			return new \WP_Error(
				'symelo_backups_invalid_schedule',
				implode( ' ', $errors ),
				array(
					'status' => 400,
					'errors' => $errors,
				)
			);
		}

		$label = sanitize_text_field( (string) $raw['label'] );
		$label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 100 ) : substr( $label, 0, 100 );

		$result = $this->locked(
			function () use ( $id, $raw, $frequency, $time, $type, $components, $destinations, $label ) {
				$stored = $this->stored();
				if ( null === $id || '' === $id ) {
					$id = $this->new_id( $frequency, $stored );
				} elseif ( ! isset( $stored[ $id ] ) ) {
					return new \WP_Error( 'symelo_backups_not_found', __( 'Schedule not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
				}

				$old                  = (array) ( $stored[ $id ] ?? array() );
				$schedule             = array(
					'id'           => $id,
					'label'        => '' !== $label ? $label : self::frequency_label( $frequency ),
					'enabled'      => (bool) $raw['enabled'],
					'frequency'    => $frequency,
					'time'         => $time,
					'weekday'      => self::int_between( $raw['weekday'], 0, 6, 1 ),
					'monthday'     => self::int_between( $raw['monthday'], 1, 28, 1 ),
					'type'         => $type,
					'full_every'   => self::int_between( $raw['full_every'], 1, 365, 7 ),
					'components'   => $components,
					'destinations' => $destinations,
					'keep'         => self::int_between( $raw['keep'], 0, 1000, 7 ),
					'keep_days'    => self::int_between( $raw['keep_days'], 0, 3650, 0 ),
					'last_run'     => (int) ( $old['last_run'] ?? 0 ),
					'last_status'  => (string) ( $old['last_status'] ?? '' ),
					'last_backup'  => (string) ( $old['last_backup'] ?? '' ),
					'last_job'     => (string) ( $old['last_job'] ?? '' ),
					'last_error'   => (string) ( $old['last_error'] ?? '' ),
				);
				$schedule['next_run'] = $this->next_run( $schedule, time() );

				$stored[ $id ] = $schedule;
				$this->store( $stored );
				return $id;
			}
		);

		if ( ! is_wp_error( $result ) ) {
			$this->ensure_cron_now();
		}
		return $result;
	}

	/**
	 * Delete a schedule (its backups stay).
	 *
	 * @param string $id Schedule ID.
	 */
	public function delete( string $id ): void {
		$this->locked(
			function () use ( $id ) {
				$stored = $this->stored();
				unset( $stored[ $id ] );
				$this->store( $stored );
				return true;
			}
		);
	}

	/**
	 * Run a schedule now (its next regular run stays as it is).
	 *
	 * @param string $id Schedule ID.
	 * @return array<string, mixed>|\WP_Error The backup job.
	 */
	public function run_now( string $id ) {
		$schedule = $this->get( $id );
		if ( null === $schedule ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Schedule not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		if ( $this->has_active_job( $id ) ) {
			return new \WP_Error( 'symelo_backups_schedule_busy', __( 'A backup for this schedule is already running.', 'symelo-backups-and-migration' ), array( 'status' => 409 ) );
		}
		$job = $this->start( $schedule );
		$this->update(
			$id,
			is_wp_error( $job )
				? array(
					'last_status' => 'failed',
					'last_error'  => $job->get_error_message(),
				)
				: array(
					'last_run'    => time(),
					'last_status' => 'running',
					'last_job'    => (string) $job['id'],
					'last_error'  => '',
				)
		);
		return $job;
	}

	/**
	 * Start the schedules that are due. Runs from WP-Cron every five
	 * minutes, and at the start of "wp symelo-backups run" and REST
	 * POST /run, so a system cron job can replace WP-Cron.
	 *
	 * @return array<string, string> Schedule ID => job ID of each backup started.
	 */
	public function tick(): array {
		$started = array();
		if ( ! Installer::is_primary_site() ) {
			return $started;
		}
		$lock = new Lock( self::LOCK_NAME );
		if ( ! $lock->acquire() ) {
			return $started;
		}

		try {
			wp_cache_delete( self::OPTION, 'options' );
			$stored  = $this->stored();
			$now     = time();
			$changed = false;

			foreach ( $stored as $id => $raw ) {
				$schedule = $this->normalize( (string) $id, (array) $raw );
				if ( ! $schedule['enabled'] ) {
					continue;
				}
				if ( (int) $schedule['next_run'] > $now ) {
					continue;
				}

				$schedule['next_run'] = $this->next_run( $schedule, $now );
				if ( $this->has_active_job( (string) $id ) ) {
					// The previous run is still busy: skip this one rather than queue up.
					$schedule['last_status'] = 'skipped';
					$schedule['last_error']  = __( 'Skipped: the previous backup of this schedule was still running.', 'symelo-backups-and-migration' );
				} else {
					$job                  = $this->start( $schedule );
					$schedule['last_run'] = $now;
					if ( is_wp_error( $job ) ) {
						$schedule['last_status'] = 'failed';
						$schedule['last_error']  = $job->get_error_message();
						$this->notify_start_failure( $schedule, $job );
					} else {
						$schedule['last_status'] = 'running';
						$schedule['last_job']    = (string) $job['id'];
						$schedule['last_error']  = '';
						$started[ (string) $id ] = (string) $job['id'];
					}
				}
				$stored[ $id ] = $schedule;
				$changed       = true;
			}

			if ( $changed ) {
				$this->store( $stored );
			}
		} finally {
			$lock->release();
		}
		return $started;
	}

	/**
	 * Record the outcome of a scheduled backup.
	 *
	 * @param array<string, mixed> $job Finished job.
	 */
	public function job_finished( $job ): void {
		if ( ! is_array( $job ) || 'backup' !== ( $job['type'] ?? '' ) ) {
			return;
		}
		$trigger = (string) ( $job['options']['trigger'] ?? '' );
		if ( 0 !== strpos( $trigger, 'schedule:' ) ) {
			return;
		}

		$status = (string) $job['status'];
		if ( 'done' === $status ) {
			foreach ( (array) ( $job['result']['destinations'] ?? array() ) as $destination ) {
				if ( empty( $destination['ok'] ) ) {
					$status = 'warning';
				}
			}
		}
		$this->update(
			substr( $trigger, 9 ),
			array(
				'last_status' => $status,
				'last_backup' => (string) ( $job['result']['backup_id'] ?? '' ),
				'last_job'    => (string) $job['id'],
				'last_error'  => (string) ( $job['error'] ?? '' ),
			)
		);
	}

	/**
	 * When a schedule runs next after a moment (a timestamp).
	 *
	 * @param array<string, mixed> $schedule Schedule.
	 * @param int                  $after    Timestamp.
	 */
	public function next_run( array $schedule, int $after ): int {
		$zone                  = wp_timezone();
		$now                   = ( new \DateTimeImmutable( '@' . $after ) )->setTimezone( $zone );
		list( $hour, $minute ) = array_map( 'intval', explode( ':', (string) ( $schedule['time'] ?? '03:00' ) ) + array( 0, 0 ) );

		switch ( (string) ( $schedule['frequency'] ?? 'daily' ) ) {
			case 'hourly':
				$next = $now->setTime( (int) $now->format( 'G' ), $minute );
				while ( $next->getTimestamp() <= $after ) {
					$next = $next->setTimestamp( $next->getTimestamp() + HOUR_IN_SECONDS );
				}
				return $next->getTimestamp();

			case 'every6h':
			case 'every12h':
				$step = 'every6h' === $schedule['frequency'] ? 6 : 12;
				$best = 0;
				for ( $day = 0; $day <= 1; $day++ ) {
					$date = $now->modify( '+' . $day . ' day' );
					for ( $slot = 0; $slot < 24 / $step; $slot++ ) {
						$time = $date->setTime( ( $hour + $slot * $step ) % 24, $minute )->getTimestamp();
						if ( $time > $after && ( 0 === $best || $time < $best ) ) {
							$best = $time;
						}
					}
				}
				return $best;

			case 'weekly':
				$weekday = (int) ( $schedule['weekday'] ?? 0 );
				$days    = ( $weekday - (int) $now->format( 'w' ) + 7 ) % 7;
				$next    = $now->modify( '+' . $days . ' day' )->setTime( $hour, $minute );
				if ( $next->getTimestamp() <= $after ) {
					$next = $next->modify( '+7 day' )->setTime( $hour, $minute );
				}
				return $next->getTimestamp();

			case 'monthly':
				$monthday = max( 1, min( 28, (int) ( $schedule['monthday'] ?? 1 ) ) );
				$next     = $now->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), $monthday )->setTime( $hour, $minute );
				if ( $next->getTimestamp() <= $after ) {
					$next = $now->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ) + 1, $monthday )->setTime( $hour, $minute );
				}
				return $next->getTimestamp();

			default:
				$next = $now->setTime( $hour, $minute );
				if ( $next->getTimestamp() <= $after ) {
					$next = $now->modify( '+1 day' )->setTime( $hour, $minute );
				}
				return $next->getTimestamp();
		}
	}

	/**
	 * Hours between runs of the most frequent enabled schedule (0 = none).
	 */
	public function shortest_interval(): int {
		$shortest = 0;
		foreach ( $this->all() as $schedule ) {
			if ( $schedule['enabled'] ) {
				$hours    = self::INTERVALS[ $schedule['frequency'] ] ?? 24;
				$shortest = 0 === $shortest ? $hours : min( $shortest, $hours );
			}
		}
		return $shortest;
	}

	/**
	 * A label for a frequency.
	 *
	 * @param string $frequency Frequency.
	 */
	public static function frequency_label( string $frequency ): string {
		$labels = array(
			'hourly'   => __( 'Hourly backup', 'symelo-backups-and-migration' ),
			'every6h'  => __( 'Backup every 6 hours', 'symelo-backups-and-migration' ),
			'every12h' => __( 'Backup every 12 hours', 'symelo-backups-and-migration' ),
			'daily'    => __( 'Daily backup', 'symelo-backups-and-migration' ),
			'weekly'   => __( 'Weekly backup', 'symelo-backups-and-migration' ),
			'monthly'  => __( 'Monthly backup', 'symelo-backups-and-migration' ),
		);
		return $labels[ $frequency ] ?? __( 'Scheduled backup', 'symelo-backups-and-migration' );
	}

	/**
	 * Start the backup of a schedule.
	 *
	 * @param array<string, mixed> $schedule Schedule.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function start( array $schedule ) {
		return $this->plugin->backups()->start(
			array(
				'components'   => (array) $schedule['components'],
				'destinations' => (array) $schedule['destinations'],
				'type'         => 'incremental' === $schedule['type'] ? 'auto' : 'full',
				'full_every'   => (int) $schedule['full_every'],
				'trigger'      => 'schedule:' . $schedule['id'],
			)
		);
	}

	/**
	 * Tell the admin when a scheduled backup couldn't even start.
	 *
	 * @param array<string, mixed> $schedule Schedule.
	 * @param \WP_Error            $error    Error.
	 */
	private function notify_start_failure( array $schedule, \WP_Error $error ): void {
		$this->plugin->notifier()->schedule_failed( $schedule, $error->get_error_message() );
	}

	/**
	 * Whether a backup of this schedule is queued or running.
	 *
	 * @param string $id Schedule ID.
	 */
	private function has_active_job( string $id ): bool {
		foreach ( $this->plugin->jobs()->active() as $job ) {
			if ( 'backup' === $job['type'] && ( $job['options']['trigger'] ?? '' ) === 'schedule:' . $id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Change some fields of a stored schedule.
	 *
	 * @param string               $id     Schedule ID.
	 * @param array<string, mixed> $fields Fields.
	 */
	private function update( string $id, array $fields ): void {
		$this->locked(
			function () use ( $id, $fields ) {
				$stored = $this->stored();
				if ( isset( $stored[ $id ] ) ) {
					$stored[ $id ] = array_merge( (array) $stored[ $id ], $fields );
					$this->store( $stored );
				}
				return true;
			}
		);
	}

	/**
	 * Fill in defaults and the next run.
	 *
	 * @param string               $id  ID.
	 * @param array<string, mixed> $raw Stored schedule.
	 * @return array<string, mixed>
	 */
	private function normalize( string $id, array $raw ): array {
		$schedule = array_merge(
			array( 'id' => $id ),
			self::defaults(),
			array(
				'last_run'    => 0,
				'next_run'    => 0,
				'last_status' => '',
				'last_backup' => '',
				'last_job'    => '',
				'last_error'  => '',
			),
			$raw
		);

		$schedule['id']      = $id;
		$schedule['enabled'] = (bool) $schedule['enabled'];
		if ( '' === $schedule['label'] ) {
			$schedule['label'] = self::frequency_label( (string) $schedule['frequency'] );
		}
		if ( $schedule['enabled'] && (int) $schedule['next_run'] <= 0 ) {
			$schedule['next_run'] = $this->next_run( $schedule, time() );
		}
		return $schedule;
	}

	/**
	 * A new schedule ID: "{frequency}-{n}".
	 *
	 * @param string                              $frequency Frequency.
	 * @param array<string, array<string, mixed>> $stored    Existing schedules.
	 */
	private function new_id( string $frequency, array $stored ): string {
		$number = 1;
		while ( isset( $stored[ $frequency . '-' . $number ] ) ) {
			++$number;
		}
		return $frequency . '-' . $number;
	}

	/**
	 * Run a change with the schedules lock (waits up to five seconds).
	 *
	 * @param callable $change Callback returning the result.
	 * @return mixed
	 */
	private function locked( callable $change ) {
		$lock  = new Lock( self::LOCK_NAME );
		$tries = 0;
		while ( ! $lock->acquire() && $tries < 50 ) {
			usleep( 100000 );
			++$tries;
		}
		try {
			wp_cache_delete( self::OPTION, 'options' );
			return $change();
		} finally {
			$lock->release();
		}
	}

	/**
	 * Schedule the cron event right away (after the first schedule is saved).
	 */
	private function ensure_cron_now(): void {
		if ( Installer::is_primary_site() && ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * The stored option.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Save the option.
	 *
	 * @param array<string, array<string, mixed>> $schedules Schedules.
	 */
	private function store( array $schedules ): void {
		update_option( self::OPTION, $schedules, false );
	}

	/**
	 * Integer within bounds.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $min      Minimum.
	 * @param int   $max      Maximum.
	 * @param int   $fallback Value when not numeric.
	 */
	private static function int_between( $value, int $min, int $max, int $fallback ): int {
		return is_numeric( $value ) ? max( $min, min( $max, (int) $value ) ) : $fallback;
	}
}
