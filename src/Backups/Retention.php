<?php
/**
 * Which old backups to remove.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Backups;

use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Retention rules:
 *
 * - local:      keep the keep_local newest local backups and those younger
 *               than keep_local_days (0 = no limit for either; backups
 *               before updates have their own rule).
 * - pre-update: keep the backups of the pre_update_keep newest update runs.
 *               Updating several plugins in one request makes one backup
 *               each, but only the first holds the database, so they stay
 *               and go together (manifest key update_run; a backup without
 *               it, from 1.0.15 or earlier, is a run of its own).
 * - schedule:   keep/keep_days per schedule, for its backups on each of its
 *               destinations.
 *
 * Rules are chain-aware: a backup that a remaining incremental backup at
 * the same location builds on is never removed. The newest backup a rule
 * covers is always kept, so an age limit can't remove everything when
 * backups stop for a while. Local backups that a prepared or unfinished
 * restore reads are never removed.
 *
 * The scope "schedules" also tries again to delete copies at destinations
 * that couldn't be deleted before.
 */
final class Retention {

	/**
	 * Automatic attempts to delete a copy at a destination, at most one per
	 * day. After that it stays listed as incomplete until the admin deletes
	 * it or looks for backups at the destinations.
	 */
	const DELETE_TRIES = 7;

	private Plugin $plugin;
	private Catalog $catalog;

	/**
	 * Constructor.
	 *
	 * @param Plugin  $plugin  Plugin.
	 * @param Catalog $catalog Catalog.
	 */
	public function __construct( Plugin $plugin, Catalog $catalog ) {
		$this->plugin  = $plugin;
		$this->catalog = $catalog;
	}

	/**
	 * Backups to remove.
	 *
	 * @param string[] $scopes "all", "local", "pre-update", "schedules" or "schedule:{id}".
	 * @return array<int, array{id: string, location: string, created: int}> Newest first (incremental
	 *                                                                     backups go before what they build on).
	 */
	public function plan( array $scopes ): array {
		$scopes = in_array( 'all', $scopes, true ) ? array( 'local', 'pre-update', 'schedules' ) : $scopes;
		$delete = array();

		foreach ( $scopes as $scope ) {
			if ( 'local' === $scope ) {
				$this->merge( $delete, 'local', $this->local_plan() );
			} elseif ( 'pre-update' === $scope ) {
				$this->merge( $delete, 'local', $this->pre_update_plan() );
			} elseif ( 'schedules' === $scope ) {
				foreach ( array_keys( $this->plugin->schedules()->all() ) as $schedule_id ) {
					foreach ( $this->schedule_plan( (string) $schedule_id ) as $location => $ids ) {
						$this->merge( $delete, $location, $ids );
					}
				}
				foreach ( $this->unfinished_deletions() as $location => $ids ) {
					$this->merge( $delete, $location, $ids );
				}
			} elseif ( 0 === strpos( $scope, 'schedule:' ) ) {
				foreach ( $this->schedule_plan( substr( $scope, 9 ) ) as $location => $ids ) {
					$this->merge( $delete, $location, $ids );
				}
			}
		}

		$items = array();
		foreach ( $delete as $location => $ids ) {
			foreach ( $this->protect( $ids, (string) $location ) as $id => $created ) {
				$items[] = array(
					'id'       => (string) $id,
					'location' => (string) $location,
					'created'  => (int) $created,
				);
			}
		}
		usort(
			$items,
			static function ( $a, $b ) {
				return array( $b['created'], $b['id'] ) <=> array( $a['created'], $a['id'] );
			}
		);
		return $items;
	}

	/**
	 * Local copies to remove.
	 *
	 * @return array<string, int> id => created.
	 */
	private function local_plan(): array {
		$settings   = $this->plugin->settings();
		$keep       = (int) $settings->get( 'keep_local' );
		$keep_days  = (int) $settings->get( 'keep_local_days' );
		$candidates = array();
		foreach ( $this->catalog->local() as $id => $manifest ) {
			if ( 'pre-update' !== ( $manifest['type'] ?? '' ) ) {
				$candidates[ $id ] = (int) $manifest['created'];
			}
		}

		return self::select( $candidates, $keep, $keep_days );
	}

	/**
	 * Backups before updates to remove: whole update runs.
	 *
	 * @return array<string, int> id => created.
	 */
	private function pre_update_plan(): array {
		$runs = array();
		foreach ( $this->catalog->local() as $id => $manifest ) {
			if ( 'pre-update' === ( $manifest['type'] ?? '' ) ) {
				$run = (string) ( $manifest['update_run'] ?? '' );
				$runs[ '' !== $run ? 'run ' . $run : 'backup ' . $id ][ (string) $id ] = (int) $manifest['created'];
			}
		}

		$delete = array();
		foreach ( self::select( array_map( 'max', $runs ), max( 1, (int) $this->plugin->settings()->get( 'pre_update_keep' ) ), 0 ) as $run => $created ) {
			$delete += $runs[ $run ];
		}
		return $delete;
	}

	/**
	 * Copies at destinations that couldn't be deleted before and are due
	 * for another attempt.
	 *
	 * @return array<string, array<string, int>> location => (id => created).
	 */
	private function unfinished_deletions(): array {
		$due = array();
		foreach ( $this->catalog->remote() as $location => $entry ) {
			$config = $this->plugin->destinations()->get( (string) $location );
			if ( null === $config || ! $config->enabled() ) {
				continue;
			}
			foreach ( (array) ( $entry['backups'] ?? array() ) as $id => $backup ) {
				$delete = $backup['delete'] ?? null;
				if ( is_array( $delete ) && (int) $delete['tries'] < self::DELETE_TRIES && (int) $delete['last'] < time() - 20 * HOUR_IN_SECONDS ) {
					$due[ (string) $location ][ (string) $id ] = (int) ( $backup['manifest']['created'] ?? 0 );
				}
			}
		}
		return $due;
	}

	/**
	 * Backups of one schedule to remove, per location.
	 *
	 * @param string $schedule_id Schedule ID.
	 * @return array<string, array<string, int>> location => (id => created).
	 */
	private function schedule_plan( string $schedule_id ): array {
		$schedule = $this->plugin->schedules()->get( $schedule_id );
		if ( null === $schedule ) {
			return array();
		}
		$keep      = (int) ( $schedule['keep'] ?? 0 );
		$keep_days = (int) ( $schedule['keep_days'] ?? 0 );
		if ( 0 === $keep && 0 === $keep_days ) {
			return array();
		}

		$locations = array_values( array_unique( array_map( 'strval', (array) ( $schedule['destinations'] ?? array() ) ) ) );
		if ( ! $locations ) {
			$locations = array( 'local' );
		}

		$plan = array();
		foreach ( $locations as $location ) {
			$candidates = array();
			foreach ( $this->catalog->backups_at( $location ) as $id => $manifest ) {
				// Backups in another site's folder (an older address) are never removed automatically.
				if ( '' !== $this->catalog->site_key_of( (string) $id, $location ) ) {
					continue;
				}
				if ( ( $manifest['trigger'] ?? '' ) === 'schedule:' . $schedule_id ) {
					$candidates[ $id ] = (int) $manifest['created'];
				}
			}
			$plan[ $location ] = self::select( $candidates, $keep, $keep_days );
		}
		return $plan;
	}

	/**
	 * Apply count and age limits.
	 *
	 * @param array<string, int> $candidates id => created.
	 * @param int                $keep       Keep this many (0 = no count limit).
	 * @param int                $keep_days  Keep those younger than this (0 = no age limit).
	 * @return array<string, int> id => created, to remove.
	 */
	private static function select( array $candidates, int $keep, int $keep_days ): array {
		if ( ( $keep <= 0 && $keep_days <= 0 ) || count( $candidates ) < 2 ) {
			return array();
		}
		arsort( $candidates );

		$cutoff   = time() - $keep_days * DAY_IN_SECONDS;
		$delete   = array();
		$position = 0;
		foreach ( $candidates as $id => $created ) {
			++$position;
			if ( 1 === $position ) {
				continue; // The newest one always stays.
			}
			if ( ( $keep > 0 && $position > $keep ) || ( $keep_days > 0 && $created < $cutoff ) ) {
				$delete[ (string) $id ] = $created;
			}
		}
		return $delete;
	}

	/**
	 * Remove from a deletion list every backup a remaining backup at the
	 * same location builds on, and local ones a restore reads.
	 *
	 * @param array<string, int> $delete   id => created.
	 * @param string             $location Location.
	 * @return array<string, int>
	 */
	private function protect( array $delete, string $location ): array {
		foreach ( $this->catalog->backups_at( $location ) as $id => $manifest ) {
			if ( isset( $delete[ $id ] ) ) {
				continue;
			}
			foreach ( Catalog::chain_of( $manifest ) as $member ) {
				unset( $delete[ $member ] );
			}
		}
		if ( 'local' === $location && $delete ) {
			$delete = array_diff_key( $delete, array_flip( $this->plugin->backups()->restoring_ids() ) );
		}
		return $delete;
	}

	/**
	 * Add IDs to the plan of a location.
	 *
	 * @param array<string, array<string, int>> $delete   Plan.
	 * @param string                            $location Location.
	 * @param array<string, int>                $ids      id => created.
	 */
	private function merge( array &$delete, string $location, array $ids ): void {
		$delete[ $location ] = ( $delete[ $location ] ?? array() ) + $ids;
	}
}
