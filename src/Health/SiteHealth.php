<?php
/**
 * Site Health tests and debug information.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Health;

use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\PrivateFolder;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Adds backup checks to Tools → Site Health: a recent successful backup,
 * the backups folder not reachable from the web, destinations without
 * errors, enough free disk space, background jobs that keep moving, and a
 * signing key that wasn't replaced (which makes older backups look foreign).
 */
final class SiteHealth {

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
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
		add_filter( 'debug_information', array( $this, 'debug_information' ) );
	}

	/**
	 * Register the tests.
	 *
	 * @param mixed $tests Tests.
	 * @return array<string, mixed>
	 */
	public function tests( $tests ): array {
		$tests = (array) $tests;

		$tests['direct']['symelo_backups_recent']       = array(
			'label' => __( 'Your site has a recent backup', 'symelo-backups-and-migration' ),
			'test'  => array( $this, 'test_recent' ),
		);
		$tests['direct']['symelo_backups_protection']   = array(
			'label' => __( 'Backups can\'t be downloaded from the web', 'symelo-backups-and-migration' ),
			'test'  => array( $this, 'test_protection' ),
		);
		$tests['direct']['symelo_backups_destinations'] = array(
			'label' => __( 'Backup destinations work', 'symelo-backups-and-migration' ),
			'test'  => array( $this, 'test_destinations' ),
		);
		$tests['direct']['symelo_backups_disk']         = array(
			'label' => __( 'There is enough disk space for backups', 'symelo-backups-and-migration' ),
			'test'  => array( $this, 'test_disk' ),
		);
		$tests['direct']['symelo_backups_runner']       = array(
			'label' => __( 'Backups run in the background', 'symelo-backups-and-migration' ),
			'test'  => array( $this, 'test_runner' ),
		);
		$tests['direct']['symelo_backups_signing_key']  = array(
			'label' => __( 'This site can recognize its own backups', 'symelo-backups-and-migration' ),
			'test'  => array( $this, 'test_signing_key' ),
		);
		if ( $this->plugin->recovery()->status()['legacy'] ) {
			$tests['direct']['symelo_backups_recovery_link'] = array(
				'label' => __( 'The recovery link of an earlier version no longer works', 'symelo-backups-and-migration' ),
				'test'  => array( $this, 'test_recovery_link' ),
			);
		}
		return $tests;
	}

	/**
	 * A recovery link of version 1.0.13 or older, which no longer works.
	 *
	 * @return array<string, mixed>
	 */
	public function test_recovery_link(): array {
		return $this->result(
			'symelo_backups_recovery_link',
			'recommended',
			__( 'The recovery link of an earlier version no longer works', 'symelo-backups-and-migration' ),
			__( 'Symelo Backups and Migration no longer keeps a restore tool on the server. Set up a recovery file on the Backups screen\'s Recovery tab, download it and keep it with its key: it restores this site from a backup even when WordPress doesn\'t load.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Age of the last successful backup.
	 *
	 * @return array<string, mixed>
	 */
	public function test_recent(): array {
		$last     = $this->plugin->backups()->last_success();
		$interval = $this->plugin->schedules()->shortest_interval();

		if ( null === $last ) {
			return $this->result(
				'symelo_backups_recent',
				'recommended',
				__( 'Your site has no backup yet', 'symelo-backups-and-migration' ),
				__( 'A backup lets you restore your site after a failed update, a hack or a mistake. Make one now and set up a schedule so it happens automatically.', 'symelo-backups-and-migration' )
			);
		}

		$age = time() - (int) $last['created'];
		if ( $interval > 0 && $age > 2 * $interval * HOUR_IN_SECONDS ) {
			return $this->result(
				'symelo_backups_recent',
				'critical',
				__( 'Scheduled backups aren\'t running', 'symelo-backups-and-migration' ),
				sprintf(
					/* translators: %s: time since the last backup, e.g. "3 days" */
					__( 'The last successful backup was %s ago, although a schedule should have made newer ones. Check the Backups screen for failed jobs, and make sure WP-Cron runs (or run "wp symelo-backups run" from a system cron job).', 'symelo-backups-and-migration' ),
					human_time_diff( (int) $last['created'] )
				)
			);
		}

		return $this->result(
			'symelo_backups_recent',
			'good',
			__( 'Your site has a recent backup', 'symelo-backups-and-migration' ),
			sprintf(
				/* translators: %s: time since the last backup */
				__( 'The last successful backup was %s ago.', 'symelo-backups-and-migration' ),
				human_time_diff( (int) $last['created'] )
			)
		);
	}

	/**
	 * Request a test file in the storage folder over HTTP; it must not load.
	 *
	 * @return array<string, mixed>
	 */
	public function test_protection(): array {
		$check  = $this->plugin->storage_check()->status();
		$status = $check['status'];

		if ( 'open' === $status ) {
			$reason = '' !== $check['problem'] ? PrivateFolder::describe( $check['problem'], $check['to'] ) : '';
			return $this->result(
				'symelo_backups_protection',
				'critical',
				__( 'The backups folder can be opened from the web', 'symelo-backups-and-migration' ),
				sprintf(
					/* translators: 1: folder path, 2: why it couldn't be moved, 3: wp-config.php constant */
					__( 'Your web server ignores the protection files in %1$s, so anyone who knows or guesses its address could download your backups. The folder has a random name, which helps. The plugin tried to move it to a folder outside the web root, but couldn\'t: %2$s Set %3$s in wp-config.php to a folder outside the web root that PHP can write to, or block the folder in the server configuration. On nginx, add "location ~ /symelo-backups- { deny all; }" to the site\'s configuration (your host can help).', 'symelo-backups-and-migration' ),
					$this->storage_label(),
					$reason,
					Storage::CONSTANT
				)
			);
		}
		if ( 'unknown' === $status ) {
			return $this->result(
				'symelo_backups_protection',
				'recommended',
				__( 'The protection of the backups folder couldn\'t be checked', 'symelo-backups-and-migration' ),
				__( 'This site couldn\'t request a test file from itself, or the answer (a login page, for example) didn\'t show whether the file can be opened. The backups folder has protection files and a random name; if you use nginx, make sure the server denies access to folders starting with "symelo-backups-".', 'symelo-backups-and-migration' )
			);
		}
		if ( 'outside' === $status ) {
			return $this->result(
				'symelo_backups_protection',
				'good',
				__( 'Backups can\'t be downloaded from the web', 'symelo-backups-and-migration' ),
				sprintf(
					/* translators: %s: folder path */
					__( 'The backups are in %s, outside the folders the web server serves.', 'symelo-backups-and-migration' ),
					$this->storage_label()
				)
			);
		}
		return $this->result(
			'symelo_backups_protection',
			'good',
			__( 'Backups can\'t be downloaded from the web', 'symelo-backups-and-migration' ),
			__( 'The web server refuses requests for files in the backups folder.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Destinations with errors.
	 *
	 * @return array<string, mixed>
	 */
	public function test_destinations(): array {
		$problems = array();
		foreach ( $this->plugin->backups()->catalog()->remote() as $id => $entry ) {
			if ( ! empty( $entry['error'] ) ) {
				$config     = $this->plugin->destinations()->get( (string) $id );
				$problems[] = sprintf( '%s: %s', null !== $config ? $config->label() : (string) $id, (string) $entry['error'] );
			}
		}
		foreach ( $this->plugin->jobs()->recent( 10 ) as $job ) {
			if ( 'backup' !== $job['type'] || 'done' !== $job['status'] || 'pre-update' === ( $job['options']['trigger'] ?? '' ) ) {
				continue; // Backups before updates never go to a destination.
			}
			foreach ( (array) ( $job['result']['destinations'] ?? array() ) as $id => $result ) {
				if ( empty( $result['ok'] ) ) {
					$problems[] = sprintf( '%s: %s', (string) ( $result['label'] ?? $id ), (string) ( $result['error'] ?? '' ) );
				}
			}
			break; // The latest finished backup is what matters.
		}

		if ( $problems ) {
			return $this->result(
				'symelo_backups_destinations',
				'recommended',
				__( 'A backup destination has problems', 'symelo-backups-and-migration' ),
				__( 'Backups couldn\'t be copied to or listed on some destinations, so they may only be on this server:', 'symelo-backups-and-migration' ) . ' ' . implode( ' ', array_unique( $problems ) )
			);
		}
		return $this->result(
			'symelo_backups_destinations',
			'good',
			__( 'Backup destinations work', 'symelo-backups-and-migration' ),
			__( 'No destination reported an error recently.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Free disk space compared with the size of the last backup.
	 *
	 * @return array<string, mixed>
	 */
	public function test_disk(): array {
		$free = Storage::free_space();
		$last = $this->plugin->backups()->last_success();
		$size = null === $last ? 0 : (int) $last['size'];

		if ( null === $free || 0 === $size ) {
			return $this->result(
				'symelo_backups_disk',
				'good',
				__( 'There is enough disk space for backups', 'symelo-backups-and-migration' ),
				null === $free ? __( 'This server doesn\'t report its free disk space.', 'symelo-backups-and-migration' ) : sprintf(
					/* translators: %s: free space */
					__( '%s of disk space is free.', 'symelo-backups-and-migration' ),
					size_format( $free )
				)
			);
		}

		$text = sprintf(
			/* translators: 1: free space, 2: size of the last backup */
			__( '%1$s of disk space is free; the last backup needed %2$s.', 'symelo-backups-and-migration' ),
			size_format( $free ),
			size_format( $size )
		);
		if ( $free < $size ) {
			return $this->result( 'symelo_backups_disk', 'critical', __( 'There isn\'t enough disk space for the next backup', 'symelo-backups-and-migration' ), $text . ' ' . __( 'Remove old backups, keep fewer copies on this server, or ask your host for more space.', 'symelo-backups-and-migration' ) );
		}
		if ( $free < 2 * $size ) {
			return $this->result( 'symelo_backups_disk', 'recommended', __( 'Disk space for backups is running low', 'symelo-backups-and-migration' ), $text );
		}
		return $this->result( 'symelo_backups_disk', 'good', __( 'There is enough disk space for backups', 'symelo-backups-and-migration' ), $text );
	}

	/**
	 * Jobs that stopped moving.
	 *
	 * @return array<string, mixed>
	 */
	public function test_runner(): array {
		foreach ( $this->plugin->jobs()->active() as $job ) {
			$updated = (int) ( $job['updated'] ?? 0 );
			$wait    = (int) ( $job['runner']['wait_until'] ?? 0 );
			if ( $updated < time() - 30 * MINUTE_IN_SECONDS && $wait < time() ) {
				return $this->result(
					'symelo_backups_runner',
					'critical',
					__( 'A backup job is stuck', 'symelo-backups-and-migration' ),
					sprintf(
						/* translators: %s: time since the last progress */
						__( 'A job hasn\'t made progress for %s. The site may block requests to itself and WP-Cron may be disabled. Open the Backups screen (it continues jobs while open), or run "wp symelo-backups run" from a system cron job.', 'symelo-backups-and-migration' ),
						human_time_diff( $updated )
					)
				);
			}
		}
		return $this->result(
			'symelo_backups_runner',
			'good',
			__( 'Backups run in the background', 'symelo-backups-and-migration' ),
			__( 'No backup job is stuck.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Whether the key that signs this site's backups had to be replaced.
	 *
	 * @return array<string, mixed>
	 */
	public function test_signing_key(): array {
		$reset = $this->plugin->settings()->signing_key_reset();
		if ( $reset > 0 ) {
			return $this->result(
				'symelo_backups_signing_key',
				'recommended',
				__( 'Older backups show as made by another site', 'symelo-backups-and-migration' ),
				sprintf(
					/* translators: %s: date and time */
					__( 'On %s the key that marks backups as made by this site couldn\'t be read anymore, so a new one was created. This happens when the security keys in wp-config.php change, when SYMELO_BACKUPS_KEY is added or changed, or after importing the database of another site. Backups made before then still restore normally, but they show as made by another site, so you\'ll be asked to confirm before restoring them. New backups are recognized again.', 'symelo-backups-and-migration' ),
					wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $reset )
				)
			);
		}
		return $this->result(
			'symelo_backups_signing_key',
			'good',
			__( 'This site can recognize its own backups', 'symelo-backups-and-migration' ),
			__( 'The key that marks backups as made by this site is intact, so restores can check that a backup wasn\'t changed.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Info for Tools → Site Health → Info (no secrets).
	 *
	 * @param mixed $info Info.
	 * @return array<string, mixed>
	 */
	public function debug_information( $info ): array {
		$info     = (array) $info;
		$settings = $this->plugin->settings();
		$backups  = $this->plugin->backups()->list();
		$last     = $this->plugin->backups()->last_success();
		$runner   = $this->plugin->jobs()->runner_state();
		$free     = Storage::free_space();
		$format   = (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' );

		$destinations = array();
		foreach ( $this->plugin->destinations()->all() as $id => $config ) {
			$destinations[] = sprintf( '%s (%s%s)', $config->label(), $config->type(), $config->enabled() ? '' : ', off' );
		}

		$local = 0;
		foreach ( $backups as $backup ) {
			if ( ! empty( $backup['locations']['local'] ) ) {
				++$local;
			}
		}

		$fields = array(
			'version'      => array(
				'label' => __( 'Version', 'symelo-backups-and-migration' ),
				'value' => SYMELO_BACKUPS_VERSION,
			),
			'storage'      => array(
				'label'   => __( 'Backups folder', 'symelo-backups-and-migration' ),
				'value'   => $this->storage_label(),
				'private' => true, // Its random name protects the backups where the web server ignores .htaccess.
			),
			'free_space'   => array(
				'label' => __( 'Free disk space', 'symelo-backups-and-migration' ),
				'value' => null === $free ? __( 'Unknown', 'symelo-backups-and-migration' ) : size_format( $free ),
			),
			'backups'      => array(
				'label' => __( 'Backups', 'symelo-backups-and-migration' ),
				'value' => sprintf(
					/* translators: 1: number of backups (on this server and at destinations), 2: how many of them are on this server */
					__( '%1$d, %2$d of them on this server', 'symelo-backups-and-migration' ),
					count( $backups ),
					$local
				),
			),
			'last_backup'  => array(
				'label' => __( 'Last successful backup', 'symelo-backups-and-migration' ),
				'value' => null === $last ? __( 'None', 'symelo-backups-and-migration' ) : sprintf( '%s (%s, %s)', wp_date( $format, (int) $last['created'] ), $last['type'], size_format( (int) $last['size'] ) ),
			),
			'schedules'    => array(
				'label' => __( 'Schedules', 'symelo-backups-and-migration' ),
				'value' => (string) count( $this->plugin->schedules()->all() ),
			),
			'destinations' => array(
				'label' => __( 'Destinations', 'symelo-backups-and-migration' ),
				'value' => implode( ', ', $destinations ),
			),
			'encryption'   => array(
				'label' => __( 'Encryption', 'symelo-backups-and-migration' ),
				'value' => (string) $settings->get( 'encryption' ),
			),
			'speed'        => array(
				'label' => __( 'Speed', 'symelo-backups-and-migration' ),
				'value' => (string) $settings->get( 'speed' ),
			),
			'pre_update'   => array(
				'label' => __( 'Backup before updates', 'symelo-backups-and-migration' ),
				'value' => $settings->get( 'pre_update' ) ? __( 'On', 'symelo-backups-and-migration' ) : __( 'Off', 'symelo-backups-and-migration' ),
			),
			'recovery'     => array(
				'label' => __( 'Recovery file', 'symelo-backups-and-migration' ),
				'value' => $this->plugin->recovery()->status()['enabled'] ? __( 'On', 'symelo-backups-and-migration' ) : __( 'Off', 'symelo-backups-and-migration' ),
			),
			'runner'       => array(
				'label' => __( 'Background runner', 'symelo-backups-and-migration' ),
				'value' => sprintf(
					'last run %s, last loopback %s, last cron %s%s',
					self::when( (int) ( $runner['last_run'] ?? 0 ) ),
					self::when( (int) ( $runner['last_loopback'] ?? 0 ) ),
					self::when( (int) ( $runner['last_cron'] ?? 0 ) ),
					empty( $runner['dispatch_error'] ) ? '' : '; dispatch error: ' . (string) $runner['dispatch_error']
				),
			),
			'cron'         => array(
				'label' => __( 'Scheduler event', 'symelo-backups-and-migration' ),
				'value' => wp_next_scheduled( \Symelo\Backups\Schedules\ScheduleManager::CRON_HOOK ) ? __( 'Scheduled', 'symelo-backups-and-migration' ) : __( 'Missing', 'symelo-backups-and-migration' ),
			),
		);

		$info['symelo-backups'] = array(
			'label'  => __( 'Symelo Backups and Migration', 'symelo-backups-and-migration' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * The storage folder relative to the WordPress folder.
	 */
	private function storage_label(): string {
		$relative = Fs::relative( Storage::root() );
		return null === $relative ? Storage::root() : $relative;
	}

	/**
	 * A time for the debug info.
	 *
	 * @param int $time Timestamp.
	 */
	private static function when( int $time ): string {
		return $time > 0 ? gmdate( 'Y-m-d H:i:s', $time ) . ' UTC' : 'never';
	}

	/**
	 * Build a test result.
	 *
	 * @param string $test        Test ID.
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Label.
	 * @param string $description Description.
	 * @return array<string, mixed>
	 */
	private function result( string $test, string $status, string $label, string $description ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Backups', 'symelo-backups-and-migration' ),
				'color' => 'good' === $status ? 'blue' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( BackupService::admin_url() ), esc_html__( 'Open Backups', 'symelo-backups-and-migration' ) ),
			'test'        => $test,
		);
	}
}
