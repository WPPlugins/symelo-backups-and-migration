<?php
/**
 * The domain change after a migration: card, notice and form handlers.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * "This site was migrated from … to …": a notice on the Dashboard, the
 * Plugins screen and this plugin's screen, and on the Migration tab a card
 * with the three steps of the switch to the final domain: dry run, backup,
 * change (Migration\DomainChange). Without a migration record the card is
 * reached with ?tab=migration&domain=1 ("Change this site's domain").
 */
final class DomainCard {

	const ACTIONS = array( 'domain_dry_run', 'domain_change', 'domain_keep', 'domain_later', 'domain_backup' );

	/**
	 * Where the notice's forms return to.
	 */
	const BACK = array( 'dashboard', 'plugins', 'screen' );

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
	 * Register the form handlers.
	 */
	public function register(): void {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_symelo_backups_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * URL of the card.
	 *
	 * @param bool $ask Show the card even without a migration record.
	 */
	public static function url( bool $ask = false ): string {
		$args = array( 'tab' => 'migration' );
		if ( $ask ) {
			$args['domain'] = '1';
		}
		return Ui::url( $args ) . '#symelo-domain';
	}

	/*
	 * ------------------------------------------------------------------
	 * Notice
	 * ------------------------------------------------------------------
	 */

	/**
	 * "This site was migrated…" with Change domain, Keep this domain and Not
	 * now (hides it for this user for a week). For administrators, while
	 * the migration record is pending.
	 *
	 * @param string $back Where the forms return to: dashboard, plugins or screen.
	 */
	public function notice( string $back ): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		$domain = $this->plugin->domain();
		$record = $domain->record();
		if ( null === $record || ! $domain->pending() || $domain->hidden_for_user() ) {
			return;
		}
		?>
		<div class="notice notice-info symelo-migrated-notice">
			<p>
				<strong><?php esc_html_e( 'Symelo Backups:', 'symelo-backups-and-migration' ); ?></strong>
				<?php echo wp_kses( $this->migrated_text( $record ), array( 'code' => array() ) ); ?>
			</p>
			<div style="align-items:center;display:flex;flex-wrap:wrap;gap:8px;margin:0 0 10px">
				<a class="button button-primary" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Change domain', 'symelo-backups-and-migration' ); ?></a>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;margin:0">
					<?php Ui::form_action( 'domain_keep' ); ?>
					<?php Ui::hidden( 'back', $back ); ?>
					<button type="submit" class="button"><?php esc_html_e( 'Keep this domain', 'symelo-backups-and-migration' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;margin:0">
					<?php Ui::form_action( 'domain_later' ); ?>
					<?php Ui::hidden( 'back', $back ); ?>
					<button type="submit" class="button-link"><?php esc_html_e( 'Not now', 'symelo-backups-and-migration' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * "This site was migrated from <code>…</code> to <code>…</code>. When
	 * you've checked …" (HTML with <code> only).
	 *
	 * @param array<string, mixed> $record Migration record.
	 */
	private function migrated_text( array $record ): string {
		return sprintf(
			/* translators: 1: address the site came from, 2: its current address */
			esc_html__( 'This site was migrated from %1$s to %2$s. When you\'ve checked that everything works, you can switch it to its final domain.', 'symelo-backups-and-migration' ),
			'<code>' . esc_html( (string) $record['from'] ) . '</code>',
			'<code>' . esc_html( $this->plugin->domain()->current()['home'] ) . '</code>'
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Card
	 * ------------------------------------------------------------------
	 */

	/**
	 * The card on the Migration tab, when there is something to show.
	 */
	public function render(): void {
		$domain  = $this->plugin->domain();
		$pending = $domain->pending();
		$asked   = '1' === Ui::query( 'domain' );
		$dry     = $domain->last_dry_run();
		$change  = $domain->last_change();
		$running = false;
		foreach ( $this->plugin->jobs()->active() as $job ) {
			if ( 'domain' !== ( $job['type'] ?? '' ) ) {
				continue;
			}
			$running = true;
			if ( ! JobView::is_dry_run( $job ) ) {
				$this->render_running( $job );
				return;
			}
		}

		if ( null !== $change && 'done' === ( $change['status'] ?? '' ) && ! $pending && ! $asked && ! $running ) {
			$this->render_changed( $change );
			return;
		}
		if ( ! $pending && ! $asked && null === $dry && ! $running ) {
			return;
		}

		$record   = $domain->record();
		$current  = $domain->current();
		$blockers = $domain->blockers();
		$target   = null !== $dry ? (string) ( $dry['options']['to_home'] ?? '' ) : ( $pending && null !== $record ? $record['from'] : '' );
		?>
		<div class="symelo-card symelo-domain" id="symelo-domain">
			<h2><?php echo esc_html( $pending ? __( 'Switch to the final domain', 'symelo-backups-and-migration' ) : __( 'Change this site\'s domain', 'symelo-backups-and-migration' ) ); ?></h2>
			<?php if ( $pending && null !== $record ) : ?>
				<p class="symelo-domain__intro">
					<?php
					echo wp_kses( $this->migrated_text( $record ), array( 'code' => array() ) );
					if ( $record['time'] > 0 ) {
						/* translators: %s: date and time */
						echo ' ' . esc_html( sprintf( __( 'The import finished on %s.', 'symelo-backups-and-migration' ), Ui::time( $record['time'] ) ) );
					}
					?>
				</p>
			<?php else : ?>
				<p class="symelo-domain__intro">
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: the site's current address */
							esc_html__( 'Moves this site to another address: every link, image and setting that uses %s is updated, the same way an import updates them, and WordPress answers at the new address afterwards.', 'symelo-backups-and-migration' ),
							'<code>' . esc_html( $current['home'] ) . '</code>'
						),
						array( 'code' => array() )
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( $blockers ) : ?>
				<div class="symelo-callout symelo-callout--bad">
					<?php foreach ( $blockers as $blocker ) : ?>
						<p><?php echo esc_html( $blocker ); ?></p>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<ol class="symelo-domain__steps">
					<li class="symelo-domain__step">
						<h3><?php esc_html_e( 'Check the new address (dry run)', 'symelo-backups-and-migration' ); ?></h3>
						<?php $this->render_dry_run_form( $target, null !== $dry ); ?>
						<?php
						if ( null !== $dry ) {
							$this->render_dry_run( $dry );
						}
						?>
					</li>
					<li class="symelo-domain__step">
						<h3><?php esc_html_e( 'Make a backup', 'symelo-backups-and-migration' ); ?></h3>
						<?php $this->render_backup(); ?>
					</li>
					<li class="symelo-domain__step">
						<h3><?php esc_html_e( 'Change the domain', 'symelo-backups-and-migration' ); ?></h3>
						<?php
						if ( null !== $dry ) {
							$this->render_change_form( $dry );
						} else {
							echo '<p class="description">' . esc_html__( 'Run the dry run first: it shows what the change updates, and nothing changes yet.', 'symelo-backups-and-migration' ) . '</p>';
						}
						?>
					</li>
				</ol>
			<?php endif; ?>

			<?php if ( $pending ) : ?>
				<div class="symelo-domain__keep">
					<?php Ui::form( 'domain_keep', 'symelo-inline-form' ); ?>
						<?php Ui::hidden( 'back', 'screen' ); ?>
						<span class="description">
							<?php
							/* translators: %s: the site's current address */
							echo esc_html( sprintf( __( 'Is %s already the final address?', 'symelo-backups-and-migration' ), $current['home'] ) );
							?>
						</span>
						<button type="submit" class="button"><?php esc_html_e( 'Keep this domain', 'symelo-backups-and-migration' ); ?></button>
					</form>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * While the change runs: its progress card is at the top of the screen.
	 *
	 * @param array<string, mixed> $job Domain change job.
	 */
	private function render_running( array $job ): void {
		?>
		<div class="symelo-card symelo-domain" id="symelo-domain">
			<h2><?php esc_html_e( 'Changing the domain', 'symelo-backups-and-migration' ); ?></h2>
			<p class="symelo-domain__intro">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: current address, 2: new address */
						esc_html__( 'The site is moving from %1$s to %2$s. The progress is shown at the top of this page.', 'symelo-backups-and-migration' ),
						'<code>' . esc_html( (string) ( $job['options']['from_home'] ?? '' ) ) . '</code>',
						'<code>' . esc_html( (string) ( $job['options']['to_home'] ?? '' ) ) . '</code>'
					),
					array( 'code' => array() )
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Step 1: the new address and the dry run button.
	 *
	 * @param string $target Prefilled address.
	 * @param bool   $again  A dry run exists already.
	 */
	private function render_dry_run_form( string $target, bool $again ): void {
		Ui::form( 'domain_dry_run', 'symelo-domain__form' );
		?>
			<p class="symelo-field-line">
				<label for="symelo-domain-target"><?php esc_html_e( 'Final address', 'symelo-backups-and-migration' ); ?></label>
				<input type="url" class="regular-text code" id="symelo-domain-target" name="new_home" value="<?php echo esc_attr( $target ); ?>" required pattern="https://.+" placeholder="https://example.com" spellcheck="false" autocomplete="off" aria-describedby="symelo-domain-target-help">
				<button type="submit" class="button<?php echo $again ? '' : ' button-primary'; ?>"><?php echo esc_html( $again ? __( 'Run the dry run again', 'symelo-backups-and-migration' ) : __( 'Dry run', 'symelo-backups-and-migration' ) ); ?></button>
			</p>
			<p class="description" id="symelo-domain-target-help"><?php esc_html_e( 'The full address, starting with https://. The dry run counts the rows the change would update and changes nothing.', 'symelo-backups-and-migration' ); ?></p>
		</form>
		<?php
	}

	/**
	 * The dry run's result.
	 *
	 * @param array<string, mixed> $dry Dry run job.
	 */
	private function render_dry_run( array $dry ): void {
		$result   = JobView::result( $dry );
		$rows     = (int) ( $result['rows'] ?? 0 );
		$warnings = count( (array) ( $dry['warnings'] ?? array() ) );
		?>
		<div class="symelo-callout symelo-domain__result">
			<p>
				<strong>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: date and time, 2: new address */
							__( 'Dry run of %1$s for %2$s', 'symelo-backups-and-migration' ),
							Ui::time( (int) ( $dry['finished'] ?? 0 ) ),
							(string) ( $dry['options']['to_home'] ?? '' )
						)
					);
					?>
				</strong>
			</p>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of rows, 2: number of tables */
						_n( 'The change updates %1$s row in %2$s tables, plus the site address and the WordPress address under Settings → General. Nothing has changed yet.', 'The change updates %1$s rows in %2$s tables, plus the site address and the WordPress address under Settings → General. Nothing has changed yet.', $rows, 'symelo-backups-and-migration' ),
						number_format_i18n( $rows ),
						number_format_i18n( (int) ( $result['tables'] ?? 0 ) )
					)
				);
				?>
			</p>
			<?php if ( ! empty( $result['top'] ) && is_array( $result['top'] ) ) : ?>
				<ul class="symelo-domain__tables">
					<?php foreach ( $result['top'] as $item ) : ?>
						<li><code><?php echo esc_html( (string) ( $item['table'] ?? '' ) ); ?></code> <span><?php echo esc_html( number_format_i18n( (int) ( $item['rows'] ?? 0 ) ) ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $warnings > 0 ) : ?>
				<p class="symelo-domain__warn">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of values */
							_n( '%d value can\'t be changed (for example, the new address is too long for its column) and keeps the old address.', '%d values can\'t be changed (for example, the new address is too long for their column) and keep the old address.', $warnings, 'symelo-backups-and-migration' ),
							$warnings
						)
					);
					?>
				</p>
			<?php endif; ?>
			<p><?php echo wp_kses( JobView::log_link( Ui::id( $dry['id'] ?? '' ), __( 'See the details in the log', 'symelo-backups-and-migration' ) ), Ui::allowed_html() ); ?></p>
		</div>
		<?php
	}

	/**
	 * Step 2: the last backup and a button for a database backup now.
	 */
	private function render_backup(): void {
		$last = null;
		try {
			$last = $this->plugin->backups()->last_success();
		} catch ( \Throwable $e ) {
			$last = null;
		}
		$current = $this->plugin->domain()->current()['home'];
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: the site's current address */
					__( 'If anything goes wrong, restoring a backup brings %s back. The change only touches the database, so a database backup is enough.', 'symelo-backups-and-migration' ),
					$current
				)
			);
			if ( is_array( $last ) ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %s: e.g. "3 hours ago" */
						__( 'Your last backup was made %s.', 'symelo-backups-and-migration' ),
						Ui::relative( (int) ( $last['created'] ?? 0 ) )
					)
				);
			}
			?>
		</p>
		<?php Ui::form( 'domain_backup', 'symelo-inline-form' ); ?>
			<button type="submit" class="button"><span class="dashicons dashicons-database" aria-hidden="true"></span> <?php esc_html_e( 'Back up the database now', 'symelo-backups-and-migration' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Step 3: what happens, the confirmation and the button.
	 *
	 * @param array<string, mixed> $dry Dry run job.
	 */
	private function render_change_form( array $dry ): void {
		$to      = (string) ( $dry['options']['to_home'] ?? '' );
		$current = $this->plugin->domain()->current()['home'];
		?>
		<div class="symelo-callout symelo-callout--warn">
			<p>
				<strong>
					<?php
					/* translators: %s: new address */
					echo esc_html( sprintf( __( 'Afterwards this site answers only at %s.', 'symelo-backups-and-migration' ), $to ) );
					?>
				</strong>
			</p>
			<ul class="symelo-steps">
				<li>
					<?php
					/* translators: %s: new address */
					echo esc_html( sprintf( __( 'The domain name (DNS) and your hosting must already send %s to this server, with a valid HTTPS certificate. Otherwise nobody can reach the site, you included, until they do.', 'symelo-backups-and-migration' ), $to ) );
					?>
				</li>
				<li><?php esc_html_e( 'You are logged out here. When the change is done, this page shows a button to the admin at the new address: log in there with the same username and password.', 'symelo-backups-and-migration' ); ?></li>
				<li>
					<?php
					/* translators: %s: the site's current address */
					echo esc_html( sprintf( __( '%s stops showing the site unless your hosting redirects it to the new address.', 'symelo-backups-and-migration' ), $current ) );
					?>
				</li>
				<li><?php esc_html_e( 'It takes a few seconds to a few minutes and finishes on the server even if this page loses contact.', 'symelo-backups-and-migration' ); ?></li>
			</ul>
		</div>
		<?php
		/* translators: %s: new address */
		Ui::form( 'domain_change', 'symelo-domain__form', sprintf( __( 'Change the domain to %s now? You will be logged out and continue at the new address.', 'symelo-backups-and-migration' ), $to ) );
		Ui::hidden( 'new_home', $to );
		Ui::hidden( 'dry_run_job', Ui::id( $dry['id'] ?? '' ) );
		?>
			<div class="symelo-check">
				<label for="symelo-domain-confirm">
					<input type="checkbox" id="symelo-domain-confirm" name="confirm" value="1" required>
					<span>
						<?php
						/* translators: %s: new address */
						echo esc_html( sprintf( __( 'I understand: the site moves to %s, and I will log in again there.', 'symelo-backups-and-migration' ), $to ) );
						?>
					</span>
				</label>
			</div>
			<p class="symelo-button-row">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Change the domain now', 'symelo-backups-and-migration' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * After a change: what to check.
	 *
	 * @param array<string, mixed> $change Domain change job.
	 */
	private function render_changed( array $change ): void {
		$result   = JobView::result( $change );
		$id       = Ui::id( $change['id'] ?? '' );
		$warnings = count( (array) ( $change['warnings'] ?? array() ) );
		$log      = '';
		try {
			$log = $this->plugin->jobs()->log( $id, 60000 );
		} catch ( \Throwable $e ) {
			$log = '';
		}
		?>
		<div class="symelo-card symelo-domain" id="symelo-domain">
			<h2><?php esc_html_e( 'The domain was changed', 'symelo-backups-and-migration' ); ?></h2>
			<p class="symelo-domain__intro">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: old address, 2: new address, 3: date and time, 4: number of rows */
						esc_html__( 'This site moved from %1$s to %2$s on %3$s; %4$s rows were updated.', 'symelo-backups-and-migration' ),
						'<code>' . esc_html( (string) ( $result['from'] ?? '' ) ) . '</code>',
						'<code>' . esc_html( (string) ( $result['to'] ?? '' ) ) . '</code>',
						esc_html( Ui::time( (int) ( $change['finished'] ?? 0 ) ) ),
						esc_html( number_format_i18n( (int) ( $result['rows'] ?? 0 ) ) )
					),
					array( 'code' => array() )
				);
				?>
			</p>
			<ul class="symelo-steps">
				<li><?php esc_html_e( 'Open a few pages, a post with images and a form: links and images should use the new address.', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'Ask your hosting to redirect the old address to the new one, so old links and search results keep working.', 'symelo-backups-and-migration' ); ?></li>
				<li><?php esc_html_e( 'Update the address where it is set outside WordPress: search engines (such as Google Search Console), a CDN or caching service, and payment or email services that call this site.', 'symelo-backups-and-migration' ); ?></li>
			</ul>
			<?php if ( $warnings > 0 ) : ?>
				<p class="symelo-domain__warn">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of values */
							_n( '%d value couldn\'t be changed and keeps the old address: the log says which.', '%d values couldn\'t be changed and keep the old address: the log says which.', $warnings, 'symelo-backups-and-migration' ),
							$warnings
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( '' !== trim( $log ) ) : ?>
				<details class="symelo-domain__log"<?php echo (int) ( $change['finished'] ?? 0 ) > time() - HOUR_IN_SECONDS ? ' open' : ''; ?>>
					<summary><?php esc_html_e( 'The log of the change', 'symelo-backups-and-migration' ); ?></summary>
					<pre class="symelo-log__text" tabindex="0"><?php echo esc_html( $log ); ?></pre>
				</details>
			<?php else : ?>
				<p><?php echo wp_kses( JobView::log_link( $id, __( 'See the details in the log', 'symelo-backups-and-migration' ) ), Ui::allowed_html() ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 * Form handlers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Step 1: start the dry run.
	 */
	public function handle_domain_dry_run(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_domain_dry_run' );

		$this->started(
			$this->plugin->domain()->start( Request::url( 'new_home' ), true ),
			__( 'Counting what the domain change would update. Nothing changes; the result appears here when it is done.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Step 3: start the change.
	 */
	public function handle_domain_change(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_domain_change' );

		if ( ! Request::flag( 'confirm' ) ) {
			Notices::flash( 'error', __( 'Confirm that the site may move to the new address.', 'symelo-backups-and-migration' ) );
			Admin::redirect( self::url( true ) );
		}
		$this->started(
			$this->plugin->domain()->start( Request::url( 'new_home' ), false, Request::id( 'dry_run_job' ) ),
			__( 'Changing the domain. It runs on the server; when it is done, this page shows a button to the admin at the new address.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Step 2: a database backup before the change.
	 */
	public function handle_domain_backup(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_domain_backup' );

		$this->started(
			$this->plugin->backups()->start(
				array(
					'components' => array( 'database' ),
					'type'       => 'full',
					'trigger'    => 'manual',
					'note'       => __( 'Before the domain change', 'symelo-backups-and-migration' ),
				)
			),
			__( 'Backing up the database. When it is done, continue with the domain change below.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Keep this domain: the notice goes away for good.
	 */
	public function handle_domain_keep(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_domain_keep' );

		$this->plugin->domain()->keep();
		Notices::flash(
			'success',
			sprintf(
				/* translators: %s: the site's address */
				__( 'OK: the site keeps %s. You can still change its domain on the Migration tab ("Change this site\'s domain").', 'symelo-backups-and-migration' ),
				$this->plugin->domain()->current()['home']
			)
		);
		$this->back();
	}

	/**
	 * Not now: hide the notice for this user for a week.
	 */
	public function handle_domain_later(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_domain_later' );

		$this->plugin->domain()->hide_for_user( 7 );
		$this->back();
	}

	/**
	 * After starting a job: back to the card, which shows its progress, or the error.
	 *
	 * @param mixed  $job     Job array or \WP_Error.
	 * @param string $message Success message.
	 */
	private function started( $job, string $message ): void {
		if ( is_wp_error( $job ) ) {
			Notices::flash( 'error', $job->get_error_message() );
			Admin::redirect( self::url( true ) );
		}
		if ( ! is_array( $job ) || empty( $job['id'] ) ) {
			Notices::flash( 'error', __( 'The job couldn\'t be started. Try again, and check the Support tab if it keeps happening.', 'symelo-backups-and-migration' ) );
			Admin::redirect( self::url( true ) );
		}
		// The top of the tab, where the job's progress card is; admin.js
		// reloads at #symelo-domain when a dry run is done.
		Notices::flash( 'success', $message );
		Admin::redirect(
			Ui::url(
				array(
					'tab'    => 'migration',
					'domain' => '1',
					'job'    => Ui::id( $job['id'] ),
				)
			)
		);
	}

	/**
	 * Back to where the notice was.
	 */
	private function back(): void {
		$back = Request::id( 'back' );
		if ( 'dashboard' === $back ) {
			Admin::redirect( admin_url( 'index.php' ) );
		}
		if ( 'plugins' === $back ) {
			Admin::redirect( admin_url( 'plugins.php' ) );
		}
		Admin::to_tab( 'migration' );
	}
}
