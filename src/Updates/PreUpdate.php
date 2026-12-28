<?php
/**
 * A backup right before updates.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Updates;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Files\Scanner;
use Symelo\Backups\Jobs\JobLog;
use Symelo\Backups\Jobs\JobManager;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Before WordPress downloads a plugin, theme or core update (manual and
 * automatic updates alike, through the upgrader_pre_download filter), makes
 * a "pre-update" backup on this server: the database and the folder being
 * updated (for core: wp-admin, wp-includes and the files in the WordPress
 * folder).
 *
 * It runs in the same request, within about 60 seconds in total. Bulk
 * updates back up the database once, with the first item. When the backup
 * can't finish in time, or another backup is busy, it is skipped and
 * logged: the update always goes ahead. The backups of the pre_update_keep
 * newest requests are kept (option update_run, see Retention).
 */
final class PreUpdate {

	/**
	 * Seconds a request may spend on backups before updates.
	 */
	const TIME_LIMIT = 60;

	const STATUS_OPTION = 'symelo_backups_pre_update_last';

	private Plugin $plugin;
	private float $spent    = 0.0;
	private bool $database  = false;
	private array $finished = array();

	/**
	 * Marks the backups of this request ('' before the first).
	 */
	private string $run = '';

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hook into updates.
	 */
	public function register(): void {
		add_filter( 'upgrader_pre_download', array( $this, 'before_download' ), 10, 4 );
	}

	/**
	 * Back up, then let the download continue.
	 *
	 * @param mixed      $reply      false, or another filter's result (left alone).
	 * @param mixed      $package    Package URL.
	 * @param mixed      $upgrader   WP_Upgrader instance.
	 * @param array|null $hook_extra Details of the update.
	 * @return mixed The unchanged $reply.
	 */
	public function before_download( $reply, $package = '', $upgrader = null, $hook_extra = array() ) {
		unset( $package );
		if ( false !== $reply ) {
			return $reply;
		}
		try {
			$this->maybe_backup( is_array( $hook_extra ) ? $hook_extra : array(), $upgrader );
		} catch ( \Throwable $e ) {
			// Never break an update.
			$this->remember(
				'failed',
				'',
				sprintf(
					/* translators: %s: error message */
					__( 'The backup before the update failed: %s The update went ahead.', 'symelo-backups-and-migration' ),
					Message::of( $e )
				)
			);
		}
		return $reply;
	}

	/**
	 * The result of the last backup before an update (for the admin screen):
	 * time (timestamp), status (done|skipped|failed), backup_id ('' unless
	 * done) and message (a translated sentence for the admin). An empty
	 * array when none was attempted yet.
	 *
	 * @return array{time: int, status: string, backup_id: string, message: string}|array{}
	 */
	public static function last(): array {
		$last = get_option( self::STATUS_OPTION, array() );
		if ( ! is_array( $last ) || empty( $last['time'] ) ) {
			return array();
		}
		$status = (string) ( $last['status'] ?? '' );
		return array(
			'time'      => (int) $last['time'],
			'status'    => in_array( $status, array( 'done', 'skipped', 'failed' ), true ) ? $status : 'failed',
			'backup_id' => (string) ( $last['backup_id'] ?? '' ),
			'message'   => (string) ( $last['message'] ?? '' ),
		);
	}

	/**
	 * Make the backup when the update is one we cover.
	 *
	 * @param array<string, mixed> $extra    Details of the update.
	 * @param mixed                $upgrader Upgrader.
	 */
	private function maybe_backup( array $extra, $upgrader ): void {
		if ( ! $this->plugin->settings()->get( 'pre_update' ) ) {
			return;
		}
		$target = $this->target( $extra, $upgrader );
		if ( null === $target || isset( $this->finished[ $target['key'] ] ) ) {
			return;
		}
		$this->finished[ $target['key'] ] = true;

		$available = (int) floor( min( self::TIME_LIMIT - $this->spent, $this->time_left() ) );
		if ( $available < 5 ) {
			$this->remember(
				'skipped',
				'',
				sprintf(
					/* translators: %s: what is being updated, e.g. "the plugin Akismet" */
					__( 'No backup was made before updating %s: there wasn\'t enough time left in this request.', 'symelo-backups-and-migration' ),
					$target['label']
				)
			);
			return;
		}

		$components = array( $target['component'] );
		if ( ! $this->database ) {
			array_unshift( $components, 'database' );
		}

		if ( '' === $this->run ) {
			$this->run = bin2hex( random_bytes( 6 ) );
		}
		$job = $this->plugin->backups()->start(
			array(
				'update_run'   => $this->run,
				'components'   => $components,
				'paths'        => $target['paths'],
				'trigger'      => 'pre-update',
				'type'         => 'full',
				'destinations' => array(),
				/* translators: %s: what is being updated, e.g. "the plugin Akismet" */
				'note'         => sprintf( __( 'Before updating %s', 'symelo-backups-and-migration' ), $target['label'] ),
			)
		);
		if ( is_wp_error( $job ) ) {
			$this->remember(
				'failed',
				'',
				sprintf(
					/* translators: 1: what is being updated, e.g. "the plugin Akismet", 2: error message */
					__( 'No backup was made before updating %1$s: %2$s The update went ahead.', 'symelo-backups-and-migration' ),
					$target['label'],
					$job->get_error_message()
				)
			);
			return;
		}

		$jobs         = $this->plugin->jobs();
		$start        = microtime( true );
		$after        = $jobs->run_job( (string) $job['id'], $available );
		$this->spent += microtime( true ) - $start;

		if ( null === $after ) {
			$jobs->cancel( (string) $job['id'] );
			$this->remember(
				'skipped',
				'',
				sprintf(
					/* translators: %s: what is being updated */
					__( 'No backup was made before updating %s because another backup was running. The update went ahead.', 'symelo-backups-and-migration' ),
					$target['label']
				)
			);
			return;
		}

		if ( 'done' === $after['status'] ) {
			if ( in_array( 'database', $components, true ) ) {
				$this->database = true;
			}
			$this->remember(
				'done',
				(string) ( $after['result']['backup_id'] ?? '' ),
				sprintf(
					/* translators: %s: what was updated, e.g. "the plugin Akismet" */
					__( 'Backed up before updating %s.', 'symelo-backups-and-migration' ),
					$target['label']
				)
			);
			return;
		}

		if ( JobManager::is_active( $after ) ) {
			$jobs->cancel( (string) $job['id'] );
			$message = sprintf(
				/* translators: 1: what is being updated, 2: seconds */
				__( 'The backup before updating %1$s didn\'t finish within %2$d seconds, so it was skipped and the update went ahead. Make a full backup to be safe.', 'symelo-backups-and-migration' ),
				$target['label'],
				$available
			);
			JobLog::write( (string) $job['id'], $message, 'warning' );
			$this->remember( 'skipped', '', $message );
			return;
		}

		$this->remember(
			'failed',
			'',
			sprintf(
				/* translators: 1: what is being updated, 2: error message */
				__( 'The backup before updating %1$s failed: %2$s The update went ahead.', 'symelo-backups-and-migration' ),
				$target['label'],
				'' !== (string) $after['error'] ? (string) $after['error'] : __( 'no reason was recorded.', 'symelo-backups-and-migration' )
			)
		);
	}

	/**
	 * What is being updated.
	 *
	 * @param array<string, mixed> $extra    Details of the update.
	 * @param mixed                $upgrader Upgrader.
	 * @return array{key: string, label: string, component: string, paths: string[]}|null
	 */
	private function target( array $extra, $upgrader ): ?array {
		// Fresh installs and translations have nothing to back up.
		if ( 'install' === ( $extra['action'] ?? '' ) || isset( $extra['language_update'] ) || isset( $extra['language_update_type'] ) ) {
			return null;
		}

		if ( ! empty( $extra['plugin'] ) && is_string( $extra['plugin'] ) ) {
			$plugin = wp_normalize_path( $extra['plugin'] );
			$folder = dirname( $plugin );
			$rel    = Fs::relative( Scanner::plugins_dir() . '/' . ( '.' === $folder ? $plugin : $folder ) );
			if ( null === $rel || false !== strpos( $plugin, '..' ) ) {
				return null;
			}
			return array(
				'key'       => 'plugin:' . $plugin,
				/* translators: %s: plugin name */
				'label'     => sprintf( __( 'the plugin %s', 'symelo-backups-and-migration' ), $this->plugin_name( $plugin ) ),
				'component' => 'plugins',
				'paths'     => array( $rel ),
			);
		}

		if ( ! empty( $extra['theme'] ) && is_string( $extra['theme'] ) ) {
			$theme = sanitize_file_name( $extra['theme'] );
			$rel   = Fs::relative( wp_normalize_path( get_theme_root( $theme ) . '/' . $theme ) );
			if ( null === $rel || '' === $theme ) {
				return null;
			}
			$object = wp_get_theme( $theme );
			return array(
				'key'       => 'theme:' . $theme,
				/* translators: %s: theme name */
				'label'     => sprintf( __( 'the theme %s', 'symelo-backups-and-migration' ), $object->exists() ? $object->get( 'Name' ) : $theme ),
				'component' => 'themes',
				'paths'     => array( $rel ),
			);
		}

		if ( is_object( $upgrader ) && class_exists( 'Core_Upgrader', false ) && $upgrader instanceof \Core_Upgrader ) {
			return array(
				'key'       => 'core',
				'label'     => __( 'WordPress', 'symelo-backups-and-migration' ),
				'component' => 'core',
				'paths'     => array(),
			);
		}
		return null;
	}

	/**
	 * Name of a plugin for messages.
	 *
	 * @param string $plugin Plugin file, e.g. akismet/akismet.php.
	 */
	private function plugin_name( string $plugin ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		return isset( $plugins[ $plugin ]['Name'] ) && '' !== $plugins[ $plugin ]['Name'] ? (string) $plugins[ $plugin ]['Name'] : dirname( $plugin );
	}

	/**
	 * Seconds left in this request when PHP's time limit can't be raised.
	 */
	private function time_left(): float {
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max <= 0 || $this->can_raise_time_limit() ) {
			return (float) self::TIME_LIMIT;
		}
		$started = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		// Keep 20 seconds for the update itself.
		return $max - ( microtime( true ) - $started ) - 20;
	}

	/**
	 * Whether set_time_limit() is available.
	 */
	private function can_raise_time_limit(): bool {
		if ( ! function_exists( 'set_time_limit' ) ) {
			return false;
		}
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		return ! in_array( 'set_time_limit', $disabled, true );
	}

	/**
	 * Remember the outcome.
	 *
	 * @param string $status    done, skipped or failed.
	 * @param string $backup_id Backup ID (done).
	 * @param string $message   Message.
	 */
	private function remember( string $status, string $backup_id, string $message ): void {
		update_option(
			self::STATUS_OPTION,
			array(
				'time'      => time(),
				'status'    => $status,
				'backup_id' => $backup_id,
				'message'   => $message,
			),
			false
		);
	}
}
