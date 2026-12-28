<?php
/**
 * Email notifications.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Notifications;

use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Emails the admin (Settings → Notifications) when a backup or a package
 * download fails or finishes with problems, and on success when that is
 * turned on. Plain text with what happened, the details that help and a
 * link to the Backups screen. Sent with wp_mail(), so it goes through the
 * site's mail setup (e.g. Symelo SMTP).
 */
final class Notifier {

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
	 * Listen for finished jobs.
	 */
	public function register(): void {
		add_action( 'symelo_backups_job_finished', array( $this, 'job_finished' ), 20 );
	}

	/**
	 * Email about a finished job when the settings ask for it.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public function job_finished( $job ): void {
		if ( ! is_array( $job ) || ! in_array( $job['type'] ?? '', array( 'backup', 'pull' ), true ) || 'cancelled' === ( $job['status'] ?? '' ) ) {
			return;
		}

		$settings = $this->plugin->settings();
		$failed   = 'failed' === $job['status'];
		$problems = $this->failed_destinations( $job );
		$trigger  = (string) ( $job['options']['trigger'] ?? '' );

		if ( $failed || $problems ) {
			if ( ! $settings->get( 'notify_failure' ) ) {
				return;
			}
		} elseif ( ! $settings->get( 'notify_success' ) || 'pre-update' === $trigger ) {
			return;
		}

		try {
			$this->send( $this->subject( $job, $failed, (bool) $problems ), $this->body( $job, $failed, $problems ) );
		} catch ( \Throwable $e ) {
			unset( $e ); // A mail problem must never break the job runner.
		}
	}

	/**
	 * Email that a scheduled backup couldn't start.
	 *
	 * @param array<string, mixed> $schedule Schedule.
	 * @param string               $message  Why.
	 */
	public function schedule_failed( array $schedule, string $message ): void {
		if ( ! $this->plugin->settings()->get( 'notify_failure' ) ) {
			return;
		}
		$lines = array(
			sprintf(
				/* translators: 1: schedule name, 2: site name */
				__( 'The scheduled backup "%1$s" of %2$s couldn\'t start.', 'symelo-backups-and-migration' ),
				(string) ( $schedule['label'] ?? '' ),
				$this->site_name()
			),
			'',
			/* translators: %s: error message */
			sprintf( __( 'Reason: %s', 'symelo-backups-and-migration' ), $message ),
			'',
			/* translators: %s: link to the admin screen */
			sprintf( __( 'Check the settings: %s', 'symelo-backups-and-migration' ), BackupService::admin_url( array( 'tab' => 'schedules' ) ) ),
		);
		try {
			/* translators: %s: site name */
			$this->send( sprintf( __( '[%s] Scheduled backup couldn\'t start', 'symelo-backups-and-migration' ), $this->site_name() ), implode( "\n", $lines ) );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Destinations a backup couldn't be uploaded to.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<int, array<string, string>> label, error.
	 */
	private function failed_destinations( array $job ): array {
		$failed = array();
		foreach ( (array) ( $job['result']['destinations'] ?? array() ) as $id => $result ) {
			if ( is_array( $result ) && empty( $result['ok'] ) ) {
				$failed[] = array(
					'label' => (string) ( $result['label'] ?? $id ),
					'error' => (string) ( $result['error'] ?? '' ),
				);
			}
		}
		return $failed;
	}

	/**
	 * Subject line.
	 *
	 * @param array<string, mixed> $job      Job.
	 * @param bool                 $failed   Whether the job failed.
	 * @param bool                 $problems Whether uploads failed.
	 */
	private function subject( array $job, bool $failed, bool $problems ): string {
		$site = $this->site_name();
		if ( 'pull' === $job['type'] ) {
			return $failed
				/* translators: %s: site name */
				? sprintf( __( '[%s] Migration package download failed', 'symelo-backups-and-migration' ), $site )
				/* translators: %s: site name */
				: sprintf( __( '[%s] Migration package downloaded', 'symelo-backups-and-migration' ), $site );
		}
		if ( $failed ) {
			/* translators: %s: site name */
			return sprintf( __( '[%s] Backup failed', 'symelo-backups-and-migration' ), $site );
		}
		if ( $problems ) {
			/* translators: %s: site name */
			return sprintf( __( '[%s] Backup finished, but an upload failed', 'symelo-backups-and-migration' ), $site );
		}
		/* translators: %s: site name */
		return sprintf( __( '[%s] Backup complete', 'symelo-backups-and-migration' ), $site );
	}

	/**
	 * Plain-text body.
	 *
	 * @param array<string, mixed>              $job      Job.
	 * @param bool                              $failed   Whether the job failed.
	 * @param array<int, array<string, string>> $problems Failed uploads.
	 */
	private function body( array $job, bool $failed, array $problems ): string {
		$result  = (array) ( $job['result'] ?? array() );
		$options = (array) ( $job['options'] ?? array() );
		$lines   = array();

		if ( 'pull' === $job['type'] ) {
			$lines[] = $failed
				/* translators: 1: other site's address, 2: this site's name */
				? sprintf( __( 'Downloading the migration package from %1$s to %2$s failed.', 'symelo-backups-and-migration' ), (string) ( $options['site'] ?? '' ), $this->site_name() )
				/* translators: 1: other site's address, 2: this site's name */
				: sprintf( __( 'The migration package from %1$s was downloaded to %2$s. You can import it in the Migration tab.', 'symelo-backups-and-migration' ), (string) ( $options['site'] ?? '' ), $this->site_name() );
		} elseif ( $failed ) {
			/* translators: %s: site name */
			$lines[] = sprintf( __( 'The backup of %s failed. No new backup was saved; your earlier backups are not affected.', 'symelo-backups-and-migration' ), $this->site_name() );
		} elseif ( $problems ) {
			/* translators: %s: site name */
			$lines[] = sprintf( __( 'The backup of %s is complete and saved on this server, but it couldn\'t be copied to every destination.', 'symelo-backups-and-migration' ), $this->site_name() );
		} else {
			/* translators: %s: site name */
			$lines[] = sprintf( __( 'The backup of %s is complete.', 'symelo-backups-and-migration' ), $this->site_name() );
		}
		$lines[] = '';

		if ( $failed && '' !== (string) $job['error'] ) {
			/* translators: %s: error message */
			$lines[] = sprintf( __( 'What went wrong: %s', 'symelo-backups-and-migration' ), (string) $job['error'] );
			$lines[] = '';
		}

		$rows = array();
		if ( ! empty( $result['backup_id'] ) ) {
			$rows[ __( 'Backup', 'symelo-backups-and-migration' ) ] = (string) $result['backup_id'];
		}
		if ( 'backup' === $job['type'] ) {
			$rows[ __( 'Started by', 'symelo-backups-and-migration' ) ] = $this->trigger_label( (string) ( $options['trigger'] ?? 'manual' ) );
			$rows[ __( 'Contents', 'symelo-backups-and-migration' ) ]   = implode( ', ', array_map( 'strval', (array) ( $options['components'] ?? array() ) ) );
		}
		if ( ! empty( $job['started'] ) ) {
			$rows[ __( 'Started', 'symelo-backups-and-migration' ) ] = wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), (int) $job['started'] );
		}
		if ( ! empty( $job['started'] ) && ! empty( $job['finished'] ) ) {
			$rows[ __( 'Duration', 'symelo-backups-and-migration' ) ] = human_time_diff( (int) $job['started'], max( (int) $job['started'] + 1, (int) $job['finished'] ) );
		}
		if ( ! empty( $result['size'] ) ) {
			$rows[ __( 'Size', 'symelo-backups-and-migration' ) ] = size_format( (int) $result['size'] );
		}
		foreach ( $rows as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}

		$destinations = (array) ( $result['destinations'] ?? array() );
		if ( $destinations ) {
			$lines[] = '';
			$lines[] = __( 'Destinations:', 'symelo-backups-and-migration' );
			foreach ( $destinations as $id => $destination ) {
				$label   = (string) ( $destination['label'] ?? $id );
				$lines[] = empty( $destination['ok'] )
					/* translators: 1: destination name, 2: error message */
					? sprintf( __( '- %1$s: failed (%2$s)', 'symelo-backups-and-migration' ), $label, (string) ( $destination['error'] ?? '' ) )
					/* translators: %s: destination name */
					: sprintf( __( '- %s: uploaded', 'symelo-backups-and-migration' ), $label );
			}
		}

		$warnings = array_values( (array) ( $job['warnings'] ?? array() ) );
		if ( $warnings ) {
			$total   = count( $warnings ) + (int) ( $result['more_warnings'] ?? 0 );
			$lines[] = '';
			/* translators: %d: number of warnings */
			$lines[] = sprintf( _n( '%d warning:', '%d warnings:', $total, 'symelo-backups-and-migration' ), $total );
			foreach ( array_slice( $warnings, 0, 10 ) as $warning ) {
				$lines[] = '- ' . (string) $warning;
			}
			if ( count( $warnings ) > 10 || ! empty( $result['more_warnings'] ) ) {
				$lines[] = __( '- … the job log on the Backups screen has the rest.', 'symelo-backups-and-migration' );
			}
		}

		$lines[] = '';
		/* translators: %s: link to the admin screen */
		$lines[] = sprintf( __( 'Details and the full log: %s', 'symelo-backups-and-migration' ), BackupService::admin_url() );
		$lines[] = '';
		$lines[] = '-- ';
		$lines[] = __( 'Symelo Backups and Migration', 'symelo-backups-and-migration' );

		return implode( "\n", $lines );
	}

	/**
	 * Who or what started a backup, for people.
	 *
	 * @param string $trigger Trigger.
	 */
	private function trigger_label( string $trigger ): string {
		if ( 0 === strpos( $trigger, 'schedule:' ) ) {
			$schedule = $this->plugin->schedules()->get( substr( $trigger, 9 ) );
			/* translators: %s: schedule name */
			return sprintf( __( 'the schedule "%s"', 'symelo-backups-and-migration' ), null !== $schedule ? (string) $schedule['label'] : substr( $trigger, 9 ) );
		}
		$labels = array(
			'manual'     => __( 'an administrator', 'symelo-backups-and-migration' ),
			'pre-update' => __( 'an update (automatic backup before updating)', 'symelo-backups-and-migration' ),
			'migration'  => __( 'a migration export', 'symelo-backups-and-migration' ),
		);
		return $labels[ $trigger ] ?? $trigger;
	}

	/**
	 * The site name for subjects and text.
	 */
	private function site_name(): string {
		$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		return '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Send an email to the notification addresses.
	 *
	 * @param string $subject Subject.
	 * @param string $body    Plain-text body.
	 */
	private function send( string $subject, string $body ): void {
		$recipients = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $this->plugin->settings()->get( 'notify_email' ), -1, PREG_SPLIT_NO_EMPTY ) as $email ) {
			if ( is_email( $email ) ) {
				$recipients[] = $email;
			}
		}
		if ( ! $recipients ) {
			return;
		}

		/**
		 * Filters a notification before it is sent.
		 *
		 * @param array{to: string[], subject: string, body: string} $mail Email.
		 */
		$mail = (array) apply_filters(
			'symelo_backups_notification',
			array(
				'to'      => $recipients,
				'subject' => $subject,
				'body'    => $body,
			)
		);
		if ( empty( $mail['to'] ) ) {
			return;
		}
		// Plain text even when another plugin switches all emails to HTML:
		// file names and error messages in the body aren't escaped.
		$plain = static function () {
			return 'text/plain';
		};
		add_filter( 'wp_mail_content_type', $plain, PHP_INT_MAX );
		try {
			wp_mail( $mail['to'], (string) $mail['subject'], (string) $mail['body'], array( 'Content-Type: text/plain; charset=UTF-8' ) );
		} finally {
			remove_filter( 'wp_mail_content_type', $plain, PHP_INT_MAX );
		}
	}
}
