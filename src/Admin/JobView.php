<?php
/**
 * How background jobs look on the admin screen.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Migration\DomainChange;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the live progress card of a job (updated by admin.js) and the
 * message shown once a job has finished. Only whitelisted job fields are
 * ever printed or sent to the browser: job options can hold a backup
 * password, so they are never shown.
 */
final class JobView {

	/**
	 * Whether a job still has work to do.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function is_active( array $job ): bool {
		return in_array( $job['status'] ?? '', array( 'queued', 'running' ), true );
	}

	/**
	 * Whether a backup job is a migration export.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function is_export( array $job ): bool {
		$options = is_array( $job['options'] ?? null ) ? $job['options'] : array();
		$result  = self::result( $job );
		return 'backup' === ( $job['type'] ?? '' ) && ( 'migration' === ( $options['trigger'] ?? '' ) || 'migration' === ( $result['type'] ?? '' ) || isset( $result['installer_key'] ) );
	}

	/**
	 * Whether a domain job only counts (a dry run).
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function is_dry_run( array $job ): bool {
		return 'domain' === ( $job['type'] ?? '' ) && ! empty( $job['options']['dry_run'] );
	}

	/**
	 * Where to log in after a domain change ('' for other jobs). Built from
	 * the job's own options, which were checked when it was created.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function login_url( array $job ): string {
		if ( 'domain' !== ( $job['type'] ?? '' ) || self::is_dry_run( $job ) ) {
			return '';
		}
		$site = DomainChange::clean_url( (string) ( $job['options']['to_siteurl'] ?? '' ) );
		return '' !== $site ? DomainChange::login_url( $site ) : '';
	}

	/**
	 * The job's result (always an array).
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	public static function result( array $job ): array {
		return is_array( $job['result'] ?? null ) ? $job['result'] : array();
	}

	/**
	 * Texts per job type: [while running, name, when done, short label].
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array{0: string, 1: string, 2: string, 3: string}
	 */
	private static function texts( array $job ): array {
		if ( self::is_export( $job ) ) {
			return array( __( 'Creating the migration package', 'symelo-backups-and-migration' ), __( 'The migration package', 'symelo-backups-and-migration' ), __( 'Your migration package is ready.', 'symelo-backups-and-migration' ), __( 'Migration package', 'symelo-backups-and-migration' ) );
		}
		switch ( $job['type'] ?? '' ) {
			case 'backup':
				return array( __( 'Backing up', 'symelo-backups-and-migration' ), __( 'The backup', 'symelo-backups-and-migration' ), __( 'The backup is finished.', 'symelo-backups-and-migration' ), __( 'Backup', 'symelo-backups-and-migration' ) );
			case 'restore':
				return array( __( 'Preparing the restore', 'symelo-backups-and-migration' ), __( 'Preparing the restore', 'symelo-backups-and-migration' ), __( 'The backup is ready to restore.', 'symelo-backups-and-migration' ), __( 'Restore', 'symelo-backups-and-migration' ) );
			case 'import':
				return array( __( 'Preparing the import', 'symelo-backups-and-migration' ), __( 'Preparing the import', 'symelo-backups-and-migration' ), __( 'The package is ready to import.', 'symelo-backups-and-migration' ), __( 'Import', 'symelo-backups-and-migration' ) );
			case 'pull':
				return array( __( 'Downloading the package from the other site', 'symelo-backups-and-migration' ), __( 'Downloading the package', 'symelo-backups-and-migration' ), __( 'The package was downloaded to this site. Nothing has been imported yet: the next step is on the Migration tab, under "A package is ready to import".', 'symelo-backups-and-migration' ), __( 'Package download', 'symelo-backups-and-migration' ) );
			case 'download':
				return array( __( 'Downloading the backup', 'symelo-backups-and-migration' ), __( 'Downloading the backup', 'symelo-backups-and-migration' ), __( 'The backup was downloaded to this server.', 'symelo-backups-and-migration' ), __( 'Download', 'symelo-backups-and-migration' ) );
			case 'delete':
				return array( __( 'Deleting the backup', 'symelo-backups-and-migration' ), __( 'Deleting the backup', 'symelo-backups-and-migration' ), __( 'The backup was deleted.', 'symelo-backups-and-migration' ), __( 'Delete', 'symelo-backups-and-migration' ) );
			case 'retention':
				return array( __( 'Removing old backups', 'symelo-backups-and-migration' ), __( 'Removing old backups', 'symelo-backups-and-migration' ), __( 'Old backups were removed.', 'symelo-backups-and-migration' ), __( 'Cleanup', 'symelo-backups-and-migration' ) );
			case 'refresh':
				return array( __( 'Looking for backups at your destinations', 'symelo-backups-and-migration' ), __( 'Checking the destinations', 'symelo-backups-and-migration' ), __( 'Your destinations were checked for backups.', 'symelo-backups-and-migration' ), __( 'Destination check', 'symelo-backups-and-migration' ) );
			case 'domain':
				if ( self::is_dry_run( $job ) ) {
					return array( __( 'Dry run: counting what the domain change updates', 'symelo-backups-and-migration' ), __( 'The dry run', 'symelo-backups-and-migration' ), __( 'The dry run is finished. Nothing was changed.', 'symelo-backups-and-migration' ), __( 'Domain dry run', 'symelo-backups-and-migration' ) );
				}
				return array( __( 'Changing the domain', 'symelo-backups-and-migration' ), __( 'The domain change', 'symelo-backups-and-migration' ), __( 'The domain was changed.', 'symelo-backups-and-migration' ), __( 'Domain change', 'symelo-backups-and-migration' ) );
		}
		return array( __( 'Working', 'symelo-backups-and-migration' ), __( 'The job', 'symelo-backups-and-migration' ), __( 'The job is finished.', 'symelo-backups-and-migration' ), __( 'Job', 'symelo-backups-and-migration' ) );
	}

	/**
	 * Title while the job runs, e.g. "Backing up".
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function title( array $job ): string {
		return self::texts( $job )[0];
	}

	/**
	 * Short name of what a job does, for lists.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function name( array $job ): string {
		return self::texts( $job )[1];
	}

	/**
	 * Short label for job lists, e.g. "Backup".
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function kind( array $job ): string {
		return self::texts( $job )[3];
	}

	/**
	 * Status label.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function status_label( array $job ): string {
		$labels = array(
			'queued'    => __( 'Waiting to start', 'symelo-backups-and-migration' ),
			'running'   => __( 'Running', 'symelo-backups-and-migration' ),
			'done'      => __( 'Finished', 'symelo-backups-and-migration' ),
			'failed'    => __( 'Failed', 'symelo-backups-and-migration' ),
			'cancelled' => __( 'Cancelled', 'symelo-backups-and-migration' ),
		);
		$status = (string) ( $job['status'] ?? '' );
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Status badge.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function status_badge( array $job ): string {
		$styles = array(
			'queued'    => 'muted',
			'running'   => 'info',
			'done'      => 'ok',
			'failed'    => 'bad',
			'cancelled' => 'muted',
		);
		$status = (string) ( $job['status'] ?? '' );
		if ( 'done' === $status && ! empty( $job['warnings'] ) ) {
			return Ui::badge( 'warn', __( 'Finished with warnings', 'symelo-backups-and-migration' ) );
		}
		return Ui::badge( $styles[ $status ] ?? 'muted', self::status_label( $job ) );
	}

	/**
	 * Progress in percent.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function percent( array $job ): int {
		$progress = is_array( $job['progress'] ?? null ) ? $job['progress'] : array();
		return max( 0, min( 100, (int) ( $progress['percent'] ?? 0 ) ) );
	}

	/**
	 * What the job is doing right now.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function label( array $job ): string {
		$progress = is_array( $job['progress'] ?? null ) ? $job['progress'] : array();
		$label    = trim( (string) ( $progress['label'] ?? '' ) );
		if ( '' !== $label ) {
			return $label;
		}
		return 'queued' === ( $job['status'] ?? '' ) ? __( 'Waiting for the job before it to finish…', 'symelo-backups-and-migration' ) : __( 'Starting…', 'symelo-backups-and-migration' );
	}

	/**
	 * The restorer URL of a finished restore or import, if it points to
	 * this site ('' otherwise).
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function restorer_url( array $job ): string {
		$url = (string) ( self::result( $job )['restorer_url'] ?? '' );
		if ( 'done' !== ( $job['status'] ?? '' ) || '' === $url ) {
			return '';
		}
		$scheme  = wp_parse_url( $url, PHP_URL_SCHEME );
		$host    = wp_parse_url( $url, PHP_URL_HOST );
		$allowed = array_filter(
			array(
				wp_parse_url( home_url(), PHP_URL_HOST ),
				wp_parse_url( site_url(), PHP_URL_HOST ),
				wp_parse_url( content_url(), PHP_URL_HOST ),
			)
		);
		return in_array( $scheme, array( 'http', 'https' ), true ) && in_array( $host, $allowed, true ) ? $url : '';
	}

	/**
	 * A prepared restore or import that is still waiting to be continued by
	 * the current user: its restorer URL and when it stops working, or null.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array{url: string, expires: int}|null
	 */
	public static function waiting_restore( array $job ): ?array {
		if ( ! in_array( $job['type'] ?? '', array( 'restore', 'import' ), true ) ) {
			return null;
		}
		$result = self::result( $job );
		if ( empty( $result['restorer_ready'] ) ) {
			return null;
		}
		$expires = (int) ( $result['expires'] ?? 0 );
		if ( $expires > 0 && $expires <= time() ) {
			return null;
		}
		$url = self::restorer_url( $job );
		return '' !== $url ? array(
			'url'     => $url,
			'expires' => $expires,
		) : null;
	}

	/**
	 * Data for admin.js (whitelisted, no options or internal state).
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	public static function data( array $job ): array {
		return array(
			'id'           => Ui::id( $job['id'] ?? '' ),
			'type'         => sanitize_key( (string) ( $job['type'] ?? '' ) ),
			'status'       => sanitize_key( (string) ( $job['status'] ?? '' ) ),
			'active'       => self::is_active( $job ),
			'title'        => self::title( $job ),
			'statusLabel'  => self::status_label( $job ),
			'percent'      => self::percent( $job ),
			'step'         => sanitize_key( (string) ( $job['progress']['step'] ?? '' ) ),
			'label'        => self::label( $job ),
			'error'        => (string) ( $job['error'] ?? '' ),
			'warnings'     => count( (array) ( $job['warnings'] ?? array() ) ),
			'restorerUrl'  => self::restorer_url( $job ),
			'handsOff'     => in_array( $job['type'] ?? '', array( 'restore', 'import' ), true ),
			'isExport'     => self::is_export( $job ),
			'finishedText' => self::texts( $job )[2],
			'dryRun'       => self::is_dry_run( $job ),
			'loginUrl'     => self::login_url( $job ),
		);
	}

	/**
	 * URL that shows a job's log.
	 *
	 * @param string $job_id Job ID.
	 */
	public static function log_url( string $job_id ): string {
		return Ui::url(
			array(
				'tab' => 'backups',
				'log' => Ui::id( $job_id ),
			)
		) . '#symelo-log';
	}

	/**
	 * Link that opens a job's log (in place with JavaScript).
	 *
	 * @param string $job_id Job ID.
	 * @param string $text   Link text ('' for "View log").
	 */
	public static function log_link( string $job_id, string $text = '' ): string {
		return sprintf(
			'<a href="%1$s" data-log="%2$s">%3$s</a>',
			esc_url( self::log_url( $job_id ) ),
			esc_attr( Ui::id( $job_id ) ),
			esc_html( '' !== $text ? $text : __( 'View log', 'symelo-backups-and-migration' ) )
		);
	}

	/**
	 * Where a page reads a domain change's progress without a login
	 * (Rest\Controller::domain_progress()), at this page's address. The
	 * plain ?rest_route= form works without permalink rules, which the
	 * change deletes.
	 */
	public static function status_url(): string {
		return add_query_arg( 'rest_route', '/symelo-backups/v1/migration/domain/status', home_url( '/' ) );
	}

	/**
	 * Live progress card of a queued or running job. admin.js polls and
	 * updates it; without JavaScript, reloading the page shows the progress.
	 *
	 * A domain change also gets its status address and two hidden panels
	 * that admin.js shows: "The domain change is complete" (when it is, or
	 * when the session ended after the switch began) and the "Open the new
	 * admin" button while the page has lost contact.
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function render_card( array $job ): void {
		$id        = Ui::id( $job['id'] ?? '' );
		$percent   = self::percent( $job );
		$hands_off = in_array( $job['type'] ?? '', array( 'restore', 'import' ), true );
		$login     = self::login_url( $job );
		?>
		<div class="symelo-card symelo-job" data-job="<?php echo esc_attr( $id ); ?>" data-status="<?php echo esc_attr( sanitize_key( (string) ( $job['status'] ?? '' ) ) ); ?>"
			data-login="<?php echo esc_url( $login ); ?>"
			data-domain-change="<?php echo esc_attr( '' !== $login ? '1' : '' ); ?>"
			data-status-url="<?php echo esc_url( '' !== $login ? self::status_url() : '' ); ?>"
			data-step="<?php echo esc_attr( sanitize_key( (string) ( $job['progress']['step'] ?? '' ) ) ); ?>">
			<div class="symelo-job__head">
				<h2 class="symelo-job__title"><?php echo esc_html( self::title( $job ) ); ?></h2>
				<span class="symelo-job__status"><?php echo wp_kses( self::status_badge( $job ), Ui::allowed_html() ); ?></span>
			</div>
			<div class="symelo-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $percent ); ?>" aria-label="<?php echo esc_attr( self::title( $job ) ); ?>">
				<span class="symelo-progress__bar" style="width: <?php echo esc_attr( (string) $percent ); ?>%"></span>
			</div>
			<p class="symelo-job__label" aria-live="polite">
				<span class="symelo-job__percent"><?php echo esc_html( number_format_i18n( $percent ) . '%' ); ?></span>
				<span class="symelo-job__text"><?php echo esc_html( self::label( $job ) ); ?></span>
			</p>
			<p class="description symelo-job__hint">
				<?php
				if ( $hands_off ) {
					esc_html_e( 'Getting the backup ready and checking it. Your site stays online for now. When everything is ready, this page continues to the restore screen, and your site goes into maintenance mode while the files and database are replaced.', 'symelo-backups-and-migration' );
				} elseif ( 'pull' === ( $job['type'] ?? '' ) ) {
					esc_html_e( 'This only downloads the package to this site; nothing on this site changes. It runs in the background, so you can close this page. When it\'s done, the package appears at the top of the Migration tab, and you decide there whether to import it.', 'symelo-backups-and-migration' );
				} elseif ( self::is_dry_run( $job ) ) {
					esc_html_e( 'This only counts the rows the domain change would update; nothing changes. The result appears on the Migration tab.', 'symelo-backups-and-migration' );
				} elseif ( 'domain' === ( $job['type'] ?? '' ) ) {
					echo esc_html(
						sprintf(
							/* translators: %s: new address */
							__( 'The change runs on the server, also if this page loses contact. When it is done, the site answers at %s, and this page shows a button to its admin.', 'symelo-backups-and-migration' ),
							(string) ( $job['options']['to_home'] ?? '' )
						)
					);
				} else {
					esc_html_e( 'This runs in the background, so you can close this page.', 'symelo-backups-and-migration' );
				}
				?>
				<noscript><?php esc_html_e( 'Reload the page to see the progress.', 'symelo-backups-and-migration' ); ?></noscript>
			</p>
			<p class="symelo-job__problem symelo-inline-error" hidden></p>
			<?php
			if ( '' !== $login ) {
				self::render_domain_panels( $job, $login );
			}
			?>
			<div class="symelo-button-row symelo-job__actions">
				<?php Ui::form( 'cancel_job', 'symelo-inline-form', __( 'Cancel this job? Work done so far is discarded.', 'symelo-backups-and-migration' ) ); ?>
					<?php Ui::hidden( 'job', $id ); ?>
					<button type="submit" class="button symelo-button-danger"><?php esc_html_e( 'Cancel', 'symelo-backups-and-migration' ); ?></button>
				</form>
				<?php echo wp_kses( self::log_link( $id ), Ui::allowed_html() ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The two hidden panels of a domain change's card (see render_card()).
	 *
	 * @param array<string, mixed> $job   Domain change job.
	 * @param string               $login Login URL at the new address.
	 */
	private static function render_domain_panels( array $job, string $login ): void {
		$options  = is_array( $job['options'] ?? null ) ? $job['options'] : array();
		$new_home = DomainChange::clean_url( (string) ( $options['to_home'] ?? '' ) );
		$old_home = DomainChange::clean_url( (string) ( $options['from_home'] ?? '' ) );
		$old_site = DomainChange::clean_url( (string) ( $options['from_siteurl'] ?? '' ) );
		$config   = "define( 'WP_HOME', '" . $old_home . "' );\ndefine( 'WP_SITEURL', '" . ( '' !== $old_site ? $old_site : $old_home ) . "' );";
		?>
		<div class="symelo-domain-done" hidden tabindex="-1">
			<h2 class="symelo-domain-done__title"><?php esc_html_e( 'The domain change is complete.', 'symelo-backups-and-migration' ); ?></h2>
			<p class="symelo-domain-done__lead">
				<?php
				/* translators: %s: new address */
				echo wp_kses( sprintf( esc_html__( 'This site now answers at %s.', 'symelo-backups-and-migration' ), '<code>' . esc_html( $new_home ) . '</code>' ), array( 'code' => array() ) );
				?>
			</p>
			<p class="symelo-button-row">
				<a class="button button-primary button-hero" href="<?php echo esc_url( $login ); ?>"><?php esc_html_e( 'Open the new admin', 'symelo-backups-and-migration' ); ?></a>
				<a class="button button-hero" href="<?php echo esc_url( $new_home . '/' ); ?>"><?php esc_html_e( 'Open the site', 'symelo-backups-and-migration' ); ?></a>
			</p>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: new address, 2: old address */
						__( 'If %1$s doesn\'t lead to this server yet, these buttons open whatever it leads to now. To reach this site at %2$s until then, add these two lines to its wp-config.php, and remove them once the new address works. To undo the change, restore the database backup you made before it.', 'symelo-backups-and-migration' ),
						$new_home,
						$old_home
					)
				);
				?>
			</p>
			<pre class="symelo-domain-done__config"><code><?php echo esc_html( $config ); ?></code></pre>
		</div>
		<div class="symelo-domain-lost" hidden>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: new address */
						__( 'This page can\'t follow the change any more: the site doesn\'t answer here, or your login at this address ended. The change keeps running on the server. Once it has finished, the site answers at %s, and you log in there.', 'symelo-backups-and-migration' ),
						$new_home
					)
				);
				?>
			</p>
			<p class="symelo-button-row">
				<a class="button button-primary button-hero" href="<?php echo esc_url( $login ); ?>"><?php esc_html_e( 'Open the new admin', 'symelo-backups-and-migration' ); ?></a>
				<a class="button button-hero" href="<?php echo esc_url( Ui::url( array( 'tab' => 'migration' ) ) . '#symelo-domain' ); ?>"><?php esc_html_e( 'Reload this page', 'symelo-backups-and-migration' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Message about a job that has finished (shown after the page reloads).
	 *
	 * @param array<string, mixed> $job Job.
	 */
	public static function render_result( array $job ): void {
		$id     = Ui::id( $job['id'] ?? '' );
		$status = (string) ( $job['status'] ?? '' );
		$log    = self::log_link( $id );

		$partly = 'domain' === ( $job['type'] ?? '' ) && ! self::is_dry_run( $job ) && in_array( $status, array( 'failed', 'cancelled' ), true )
			? ' ' . __( 'Some rows may already use the new address while the site still answers at the old one. Run the change again to finish it, or restore the backup you made before it.', 'symelo-backups-and-migration' )
			: '';

		if ( 'failed' === $status ) {
			$error = trim( (string) ( $job['error'] ?? '' ) ) . $partly;
			printf(
				'<div class="notice notice-error inline symelo-job-result"><p>%1$s %2$s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: what failed, e.g. "The backup", 2: error message */
						__( '%1$s failed: %2$s', 'symelo-backups-and-migration' ),
						self::name( $job ),
						'' !== $error ? $error : __( 'unknown error', 'symelo-backups-and-migration' )
					)
				),
				wp_kses( $log, Ui::allowed_html() )
			);
			return;
		}

		if ( 'cancelled' === $status ) {
			printf(
				'<div class="notice notice-info inline symelo-job-result"><p>%1$s %2$s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: what was cancelled, e.g. "The backup" */
						__( '%s was cancelled.', 'symelo-backups-and-migration' ),
						self::name( $job )
					) . $partly
				),
				wp_kses( $log, Ui::allowed_html() )
			);
			return;
		}

		if ( 'done' !== $status ) {
			return;
		}

		$warnings = count( (array) ( $job['warnings'] ?? array() ) );
		$restorer = self::restorer_url( $job );
		?>
		<div class="notice notice-<?php echo esc_attr( $warnings ? 'warning' : 'success' ); ?> inline symelo-job-result">
			<p>
				<?php
				echo esc_html( self::texts( $job )[2] ) . ' ';
				if ( 'domain' === ( $job['type'] ?? '' ) ) {
					$result = self::result( $job );
					$rows   = (int) ( $result['rows'] ?? 0 );
					echo esc_html(
						sprintf(
							self::is_dry_run( $job )
								/* translators: 1: number of rows, 2: number of tables */
								? _n( '%1$s row in %2$s tables would change.', '%1$s rows in %2$s tables would change.', $rows, 'symelo-backups-and-migration' )
								/* translators: 1: number of rows, 2: number of tables */
								: _n( '%1$s row in %2$s tables was updated.', '%1$s rows in %2$s tables were updated.', $rows, 'symelo-backups-and-migration' ),
							number_format_i18n( $rows ),
							number_format_i18n( (int) ( $result['tables'] ?? 0 ) )
						)
					) . ' ';
				}
				if ( $warnings ) {
					/* translators: %d: number of warnings */
					echo esc_html( sprintf( _n( 'There was %d warning.', 'There were %d warnings.', $warnings, 'symelo-backups-and-migration' ), $warnings ) ) . ' ';
				}
				echo wp_kses( $log, Ui::allowed_html() );
				?>
			</p>
			<?php if ( '' !== $restorer ) : ?>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( $restorer ); ?>"<?php echo (int) ( $job['finished'] ?? 0 ) > time() - 2 * MINUTE_IN_SECONDS ? ' data-autostart' : ''; ?>><?php esc_html_e( 'Continue to the restore', 'symelo-backups-and-migration' ); ?></a>
					<span class="description"><?php esc_html_e( 'The link works for one hour. Your site is in maintenance mode while the restore runs.', 'symelo-backups-and-migration' ); ?></span>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
