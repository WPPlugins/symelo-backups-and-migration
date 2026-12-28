<?php
/**
 * How hard background work may use the server.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Speed profiles for background jobs.
 *
 * - budget:   seconds a slice works before saving its state and handing over.
 * - pause:    seconds between slices (0 = start the next one at once).
 * - max_load: wait while the 1-minute load average per CPU core is at least
 *             this (0 = never wait).
 */
final class Pace {

	const SPEEDS = array( 'fast', 'normal', 'gentle' );

	const PROFILES = array(
		'fast'   => array(
			'budget'   => 25,
			'pause'    => 0,
			'max_load' => 0.0,
		),
		'normal' => array(
			'budget'   => 15,
			'pause'    => 0,
			'max_load' => 2.0,
		),
		'gentle' => array(
			'budget'   => 6,
			'pause'    => 20,
			'max_load' => 0.7,
		),
	);

	/**
	 * Profile for a speed, with the budget capped by max_execution_time.
	 *
	 * @param string $speed fast, normal or gentle.
	 * @return array{budget: int, pause: int, max_load: float}
	 */
	public static function profile( string $speed ): array {
		$profile = self::PROFILES[ $speed ] ?? self::PROFILES['normal'];

		$max = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$profile['budget'] = min( $profile['budget'], max( 5, $max - 10 ) );
		}

		/**
		 * Background job profile.
		 *
		 * @param array  $profile Profile (see Pace).
		 * @param string $speed   fast, normal or gentle.
		 */
		return (array) apply_filters( 'symelo_backups_pace', $profile, $speed ) + self::PROFILES['normal'];
	}

	/**
	 * Number of CPU cores (1 when unknown).
	 */
	public static function cpu_count(): int {
		static $count = null;
		if ( null === $count ) {
			$count   = 1;
			$cpuinfo = @file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Linux only; open_basedir may forbid it.
			if ( is_string( $cpuinfo ) && preg_match_all( '/^processor\s*:/m', $cpuinfo, $matches ) ) {
				$count = max( 1, count( $matches[0] ) );
			}
		}
		return $count;
	}

	/**
	 * Whether the server is too busy for background work under a profile.
	 *
	 * @param array<string, mixed> $profile Profile.
	 */
	public static function busy( array $profile ): bool {
		$max = (float) ( $profile['max_load'] ?? 0 );
		if ( $max <= 0 || ! function_exists( 'sys_getloadavg' ) ) {
			return false;
		}
		$load = @sys_getloadavg(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available everywhere.
		return is_array( $load ) && isset( $load[0] ) && ( (float) $load[0] / self::cpu_count() ) >= $max;
	}
}
