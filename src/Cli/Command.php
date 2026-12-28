<?php
/**
 * WP-CLI commands.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Cli;

use Symelo\Backups\Health\Diagnostics;
use Symelo\Backups\Jobs\JobManager;
use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI passes positional and named arguments to every command.

/**
 * Back up, list, prepare restores and run background jobs from the command
 * line (also a reliable replacement for WP-Cron: run "wp symelo-backups run"
 * from a system cron job).
 */
final class Command {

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
	 * Make a backup now and wait until it is finished.
	 *
	 * ## OPTIONS
	 *
	 * [--components=<list>]
	 * : Comma-separated: database, plugins, themes, uploads, others, core. Default: from the settings.
	 *
	 * [--destinations=<list>]
	 * : Comma-separated destination IDs (see "wp symelo-backups destinations list"). Default: this server only.
	 *
	 * [--type=<type>]
	 * : full, incremental or auto.
	 * ---
	 * default: full
	 * options:
	 *   - full
	 *   - incremental
	 *   - auto
	 * ---
	 *
	 * [--note=<note>]
	 * : A note to remember the backup by.
	 *
	 * [--no-wait]
	 * : Queue the backup and return at once.
	 *
	 * ## EXAMPLES
	 *
	 *     wp symelo-backups backup
	 *     wp symelo-backups backup --components=database --note="Before the launch"
	 *     wp symelo-backups backup --destinations=s3-a1b2c3 --type=auto
	 *
	 * @param string[]             $args       Arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function backup( $args, $assoc_args ): void {
		$options = array(
			'trigger' => 'manual',
			'type'    => (string) ( $assoc_args['type'] ?? 'full' ),
			'note'    => (string) ( $assoc_args['note'] ?? '' ),
		);
		if ( isset( $assoc_args['components'] ) ) {
			$options['components'] = self::split( (string) $assoc_args['components'] );
		}
		if ( isset( $assoc_args['destinations'] ) ) {
			$options['destinations'] = self::split( (string) $assoc_args['destinations'] );
		}

		$job = $this->plugin->backups()->start( $options );
		if ( is_wp_error( $job ) ) {
			\WP_CLI::error( $job->get_error_message() );
		}
		\WP_CLI::log( sprintf( 'Backup queued (job %s).', $job['id'] ) );
		if ( ! empty( $assoc_args['no-wait'] ) ) {
			return;
		}

		$job = $this->wait( (string) $job['id'] );
		$this->print_warnings( $job );
		if ( 'done' !== $job['status'] ) {
			\WP_CLI::error( '' !== (string) $job['error'] ? (string) $job['error'] : 'The backup did not finish.' );
		}
		foreach ( (array) ( $job['result']['destinations'] ?? array() ) as $id => $destination ) {
			if ( empty( $destination['ok'] ) ) {
				\WP_CLI::warning( sprintf( 'Upload to %s failed: %s', $destination['label'] ?? $id, $destination['error'] ?? '' ) );
			}
		}
		\WP_CLI::success( sprintf( 'Backup %1$s is complete (%2$s).', $job['result']['backup_id'] ?? '', size_format( (int) ( $job['result']['size'] ?? 0 ) ) ) );
	}

	/**
	 * List the backups.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or ids.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function list_backups( $args, $assoc_args ): void {
		$rows = array();
		foreach ( $this->plugin->backups()->list() as $backup ) {
			$where = array();
			foreach ( (array) $backup['locations'] as $location => $complete ) {
				$where[] = $location . ( $complete ? '' : ' (incomplete)' );
			}
			$rows[] = array(
				'id'         => $backup['id'],
				'created'    => $backup['created'] ? wp_date( 'Y-m-d H:i', (int) $backup['created'] ) : '',
				'type'       => $backup['type'],
				'size'       => size_format( (int) $backup['size'] ),
				'components' => implode( ',', (array) $backup['components'] ),
				'complete'   => $backup['complete'] ? 'yes' : 'no',
				'encrypted'  => $backup['encrypted'] ? 'yes' : 'no',
				'where'      => implode( ', ', $where ),
				'note'       => $backup['note'],
			);
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'ids' === $format ) {
			\WP_CLI::log( implode( ' ', wp_list_pluck( $rows, 'id' ) ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'created', 'type', 'size', 'components', 'complete', 'encrypted', 'where', 'note' ) );
	}

	/**
	 * Prepare a restore and print the address of the restore tool.
	 *
	 * Nothing changes on the site until the address is opened in a browser
	 * (within an hour) and the restore is confirmed there.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Backup ID.
	 *
	 * [--components=<list>]
	 * : Comma-separated parts to restore. Default: everything in the backup.
	 *
	 * [--source=<id>]
	 * : "local" or a destination ID. Default: this server when the backup is here.
	 *
	 * [--ask-password]
	 * : Ask for the encryption password (when the backup was made with another one).
	 *
	 * [--confirm-foreign]
	 * : Allow a backup this site didn't make (or that was changed).
	 *
	 * [--no-replace-urls]
	 * : Keep the backup's addresses even when they differ from this site's.
	 *
	 * ## EXAMPLES
	 *
	 *     wp symelo-backups restore 20261012-191500-full-a1b2c3
	 *
	 * @param string[]             $args       Arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function restore( $args, $assoc_args ): void {
		$options = array(
			'confirm_foreign' => ! empty( $assoc_args['confirm-foreign'] ),
		);
		if ( isset( $assoc_args['components'] ) ) {
			$options['components'] = self::split( (string) $assoc_args['components'] );
		}
		if ( isset( $assoc_args['source'] ) ) {
			$options['source'] = (string) $assoc_args['source'];
		}
		if ( isset( $assoc_args['replace-urls'] ) && ! $assoc_args['replace-urls'] ) {
			$options['replace_urls'] = false;
		}
		if ( ! empty( $assoc_args['ask-password'] ) ) {
			$options['password'] = (string) \cli\prompt( 'Encryption password', false, ': ', true );
		}

		$job = $this->plugin->restore()->prepare( (string) ( $args[0] ?? '' ), $options );
		if ( is_wp_error( $job ) ) {
			\WP_CLI::error( $job->get_error_message() );
		}
		$job = $this->wait( (string) $job['id'] );
		$this->print_warnings( $job );
		if ( 'done' !== $job['status'] || empty( $job['result']['restorer_url'] ) ) {
			\WP_CLI::error( '' !== (string) $job['error'] ? (string) $job['error'] : 'The restore could not be prepared.' );
		}
		\WP_CLI::success( 'The restore is ready. Open this address in a browser within an hour to start it:' );
		\WP_CLI::line( (string) $job['result']['restorer_url'] );
	}

	/**
	 * Start the scheduled backups that are due, then work on queued jobs
	 * until none are left. Run it every five minutes from a system cron job
	 * to replace WP-Cron.
	 *
	 * ## OPTIONS
	 *
	 * [--max-seconds=<seconds>]
	 * : Stop after this long. Default: no limit.
	 *
	 * ## EXAMPLES
	 *
	 *     wp symelo-backups run --max-seconds=600
	 *
	 * @param string[]             $args       Arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function run( $args, $assoc_args ): void {
		$max   = isset( $assoc_args['max-seconds'] ) ? max( 10, (int) $assoc_args['max-seconds'] ) : 0;
		$start = time();
		$jobs  = $this->plugin->jobs();
		$label = '';
		$count = 0;

		foreach ( $this->plugin->schedules()->tick() as $schedule => $job ) {
			\WP_CLI::log( sprintf( 'Started the scheduled backup "%1$s" (job %2$s).', $schedule, $job ) );
		}

		while ( true ) {
			$result = $jobs->run( 60, false );
			if ( null !== $result['job'] ) {
				$line = $this->progress_line( $result['job'] );
				if ( $line !== $label ) {
					\WP_CLI::log( $line );
					$label = $line;
				}
				if ( ! JobManager::is_active( $result['job'] ) ) {
					++$count;
				}
			}
			if ( ! $result['more'] ) {
				break;
			}
			if ( $max > 0 && time() - $start >= $max ) {
				\WP_CLI::log( 'Time limit reached; the remaining work continues in the background.' );
				break;
			}
			if ( ! $result['ran'] ) {
				sleep( max( 1, min( 30, (int) $result['wait'] > 0 ? (int) $result['wait'] : 5 ) ) );
			}
		}
		\WP_CLI::success( sprintf( '%d jobs finished.', $count ) );
	}

	/**
	 * List the schedules.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]             $args       Arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function schedules( $args, $assoc_args ): void {
		$rows = array();
		foreach ( $this->plugin->schedules()->all() as $schedule ) {
			$rows[] = array(
				'id'           => $schedule['id'],
				'label'        => $schedule['label'],
				'enabled'      => $schedule['enabled'] ? 'yes' : 'no',
				'frequency'    => $schedule['frequency'],
				'time'         => $schedule['time'],
				'type'         => $schedule['type'],
				'components'   => implode( ',', (array) $schedule['components'] ),
				'destinations' => implode( ',', (array) $schedule['destinations'] ),
				'next_run'     => $schedule['next_run'] ? wp_date( 'Y-m-d H:i', (int) $schedule['next_run'] ) : '',
				'last_status'  => $schedule['last_status'],
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'id', 'label', 'enabled', 'frequency', 'time', 'type', 'components', 'destinations', 'next_run', 'last_status' ) );
	}

	/**
	 * List destinations or test one.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list or test.
	 * ---
	 * options:
	 *   - list
	 *   - test
	 * ---
	 *
	 * [<id>]
	 * : Destination ID (for test).
	 *
	 * ## EXAMPLES
	 *
	 *     wp symelo-backups destinations list
	 *     wp symelo-backups destinations test s3-a1b2c3
	 *
	 * @param string[]             $args       Arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function destinations( $args, $assoc_args ): void {
		$manager = $this->plugin->destinations();
		if ( 'test' === ( $args[0] ?? 'list' ) ) {
			$id = (string) ( $args[1] ?? '' );
			if ( '' === $id ) {
				\WP_CLI::error( 'Give the destination ID: wp symelo-backups destinations test <id>' );
			}
			$result = $manager->test( $id );
			if ( is_wp_error( $result ) ) {
				\WP_CLI::error( $result->get_error_message() );
			}
			\WP_CLI::success( 'The connection works.' );
			return;
		}

		$rows = array();
		foreach ( $manager->all() as $id => $config ) {
			$type   = $manager->type_of( $config );
			$rows[] = array(
				'id'        => $id,
				'label'     => $config->label(),
				'type'      => $config->type(),
				'enabled'   => $config->enabled() ? 'yes' : 'no',
				'available' => null !== $type && $type->is_available() ? 'yes' : 'no',
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'label', 'type', 'enabled', 'available' ) );
	}

	/**
	 * Check that backups, encryption, database dumps and imports work on
	 * this server.
	 *
	 * @subcommand self-test
	 *
	 * @param string[]             $args       Arguments.
	 * @param array<string, mixed> $assoc_args Options.
	 */
	public function self_test( $args, $assoc_args ): void {
		$result = Diagnostics::self_test();
		$rows   = array();
		foreach ( $result['checks'] as $check ) {
			$rows[] = array(
				'check'   => (string) ( $check['check'] ?? '' ),
				'result'  => empty( $check['ok'] ) ? 'FAILED' : 'ok',
				'ms'      => (int) ( $check['ms'] ?? 0 ),
				'message' => (string) ( $check['message'] ?? '' ),
			);
		}
		if ( $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'result', 'ms', 'message' ) );
		}
		if ( null !== $result['sigv4'] ) {
			\WP_CLI::log( 'Amazon S3 request signing: ' . ( $result['sigv4'] ? 'ok' : 'FAILED' ) );
		}
		foreach ( $result['errors'] as $error ) {
			\WP_CLI::warning( $error );
		}
		if ( ! $result['passed'] ) {
			\WP_CLI::error( 'Some checks failed.' );
		}
		\WP_CLI::success( 'All checks passed.' );
	}

	/**
	 * Run slices until a job is finished, showing its progress.
	 *
	 * @param string $id Job ID.
	 * @return array<string, mixed> The finished job.
	 */
	private function wait( string $id ): array {
		$jobs  = $this->plugin->jobs();
		$label = '';
		while ( true ) {
			$job = $jobs->get( $id );
			if ( null === $job ) {
				\WP_CLI::error( 'The job disappeared.' );
			}
			if ( ! JobManager::is_active( $job ) ) {
				return $job;
			}
			$result = $jobs->run( 60, false );
			$job    = $jobs->get( $id );
			if ( null !== $job ) {
				$line = $this->progress_line( $job );
				if ( $line !== $label ) {
					\WP_CLI::log( $line );
					$label = $line;
				}
			}
			if ( ! $result['ran'] ) {
				if ( (int) $result['wait'] <= 0 ) {
					\WP_CLI::log( 'Another job is running; waiting…' );
				}
				sleep( max( 1, min( 30, (int) $result['wait'] > 0 ? (int) $result['wait'] : 5 ) ) );
			}
		}
	}

	/**
	 * One progress line.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	private function progress_line( array $job ): string {
		return sprintf( '[%3d%%] %s', (int) ( $job['progress']['percent'] ?? 0 ), (string) ( $job['progress']['label'] ?? '' ) );
	}

	/**
	 * Print a job's warnings.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	private function print_warnings( array $job ): void {
		foreach ( (array) ( $job['warnings'] ?? array() ) as $warning ) {
			\WP_CLI::warning( (string) $warning );
		}
	}

	/**
	 * Split a comma-separated list.
	 *
	 * @param string $text Comma-separated values.
	 * @return string[]
	 */
	private static function split( string $text ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $text ) ) ) );
	}
}
