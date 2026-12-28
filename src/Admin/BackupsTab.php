<?php
/**
 * Backups tab: status, "Back up now", the list of backups, restores.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Destinations\DestinationManager;
use Symelo\Backups\Plugin;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Backups tab and handles its forms.
 */
final class BackupsTab {

	const MAX_ROWS = 200;

	private Plugin $plugin;

	/**
	 * Backup summaries for this request.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private ?array $backups = null;

	/**
	 * Whether backups can be copied back from a location: location => bool.
	 *
	 * @var array<string, bool>
	 */
	private array $downloadable = array();

	/**
	 * IDs of backups that running jobs use, for this request.
	 *
	 * @var string[]|null
	 */
	private ?array $busy = null;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register form handlers.
	 */
	public function register(): void {
		foreach ( array( 'backup_now', 'cancel_job', 'delete_backup', 'restore', 'refresh_remote', 'fetch_backup' ) as $action ) {
			add_action( 'admin_post_symelo_backups_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Backup summaries, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function backups(): array {
		if ( null === $this->backups ) {
			$this->backups = array_values( array_filter( (array) $this->plugin->backups()->list(), 'is_array' ) );
		}
		return $this->backups;
	}

	/**
	 * One backup summary by ID.
	 *
	 * @param string $id Backup ID.
	 * @return array<string, mixed>|null
	 */
	private function find( string $id ): ?array {
		foreach ( $this->backups() as $backup ) {
			if ( ( $backup['id'] ?? '' ) === $id ) {
				return $backup;
			}
		}
		return null;
	}

	/**
	 * Names of the places backups are kept: ID => name.
	 *
	 * @param Plugin $plugin Plugin.
	 * @return array<string, string>
	 */
	public static function location_names( Plugin $plugin ): array {
		$names = array( 'local' => __( 'This server', 'symelo-backups-and-migration' ) );
		foreach ( $plugin->destinations()->all() as $id => $config ) {
			if ( 'local' !== $id ) {
				$names[ (string) $id ] = '' !== $config->label() ? $config->label() : (string) $id;
			}
		}
		return $names;
	}

	/**
	 * Locations that hold a backup.
	 *
	 * @param array<string, mixed> $backup Backup summary.
	 * @return string[]
	 */
	public static function present( array $backup ): array {
		$present = array();
		foreach ( (array) ( $backup['locations'] ?? array() ) as $id => $here ) {
			if ( $here ) {
				$present[] = (string) $id;
			}
		}
		return $present;
	}

	/**
	 * Destinations that still hold files of a backup, but not all of it
	 * (for example after a deletion that failed halfway).
	 *
	 * @param array<string, mixed> $backup Backup summary.
	 * @return string[]
	 */
	private static function remains( array $backup ): array {
		$remains = array();
		foreach ( (array) ( $backup['locations'] ?? array() ) as $id => $here ) {
			if ( ! $here && 'local' !== (string) $id ) {
				$remains[] = (string) $id;
			}
		}
		return $remains;
	}

	/**
	 * Whether a backup can be copied back from a location: this server, or a
	 * destination whose type can download (Email can't).
	 *
	 * @param string $location "local" or a destination ID.
	 */
	private function can_download_from( string $location ): bool {
		if ( 'local' === $location ) {
			return true;
		}
		if ( ! isset( $this->downloadable[ $location ] ) ) {
			$config = $this->plugin->destinations()->get( $location );
			$type   = $config ? $this->plugin->destinations()->type_of( $config ) : null;
			$caps   = $type ? (array) $type->capabilities() : array();

			$this->downloadable[ $location ] = ! empty( $caps['download'] );
		}
		return $this->downloadable[ $location ];
	}

	/**
	 * Locations a backup can be restored or copied from.
	 *
	 * @param array<string, mixed> $backup Backup summary.
	 * @return string[]
	 */
	private function sources( array $backup ): array {
		$sources = array();
		foreach ( self::present( $backup ) as $location ) {
			if ( $this->can_download_from( $location ) ) {
				$sources[] = $location;
			}
		}
		return $sources;
	}

	/**
	 * Why a stored backup can't be restored from here (none of its
	 * locations can send it back).
	 *
	 * @param array<string, mixed> $backup Backup summary.
	 */
	private function not_restorable_note( array $backup ): string {
		foreach ( self::present( $backup ) as $location ) {
			$config = 'local' === $location ? null : $this->plugin->destinations()->get( $location );
			if ( $config && 'email' === $config->type() ) {
				return __( 'Stored by email only: download the attachments and upload them on the Migration tab to restore.', 'symelo-backups-and-migration' );
			}
		}
		return __( 'It can\'t be copied back from where it is stored, so it can\'t be restored from here.', 'symelo-backups-and-migration' );
	}

	/**
	 * Backups that running jobs are reading or writing.
	 *
	 * @return string[]
	 */
	private function busy(): array {
		if ( null === $this->busy ) {
			$backups    = $this->plugin->backups();
			$this->busy = method_exists( $backups, 'busy_ids' ) ? array_map( 'strval', (array) $backups->busy_ids() ) : array();
		}
		return $this->busy;
	}

	/**
	 * Whether this server holds an unfinished copy of a backup (a folder
	 * without a manifest) that no running job is using.
	 *
	 * @param string   $id      Backup ID.
	 * @param string[] $present Locations with a complete copy.
	 */
	private function has_leftover( string $id, array $present ): bool {
		return ! in_array( 'local', $present, true )
			&& Storage::is_backup_id( $id )
			&& is_dir( Storage::backup_dir( $id ) )
			&& ! in_array( $id, $this->busy(), true );
	}

	/**
	 * A site folder name on destinations, as typed: "old-domain.com", or a
	 * whole address, which is turned into its folder name. '' when empty,
	 * null when it isn't a usable folder name.
	 *
	 * @param string $raw Typed value.
	 */
	public static function clean_site_key( string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( false !== strpos( $raw, '/' ) || false !== strpos( $raw, ':' ) ) {
			$raw = DestinationManager::site_key_for( ( false === strpos( $raw, '://' ) ? 'http://' : '' ) . $raw );
		}
		$key = strtolower( $raw );
		if ( strlen( $key ) > 100 || ! preg_match( '/^[a-z0-9_][a-z0-9._-]*$/', $key ) || false !== strpos( $key, '..' ) ) {
			return null;
		}
		return $key;
	}

	/**
	 * Render the tab.
	 */
	public function render(): void {
		$restore = Ui::query( 'restore' );
		if ( '' !== $restore ) {
			Ui::safely(
				function () use ( $restore ) {
					$this->render_restore( $restore );
				},
				__( 'The restore form', 'symelo-backups-and-migration' )
			);
		}

		Ui::safely(
			function () {
				$this->render_summary();
			},
			__( 'The status summary', 'symelo-backups-and-migration' )
		);
		Ui::safely(
			function () {
				$this->render_backup_now();
			},
			__( 'The backup form', 'symelo-backups-and-migration' )
		);
		Ui::safely(
			function () {
				$this->render_list();
			},
			__( 'The list of backups', 'symelo-backups-and-migration' )
		);
		Ui::safely(
			function () {
				$this->render_jobs();
			},
			__( 'The recent jobs', 'symelo-backups-and-migration' )
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Status
	 * ------------------------------------------------------------------
	 */

	/**
	 * Last backup, next scheduled backup, where backups go.
	 */
	private function render_summary(): void {
		$backups = $this->backups();
		$last    = null;
		$bytes   = 0;
		foreach ( $backups as $backup ) {
			$bytes += (int) ( $backup['size'] ?? 0 );
			// Backups before updates hold only part of the site, so they don't count.
			if ( null === $last && ! empty( $backup['complete'] ) && empty( $backup['foreign'] ) && 'pre-update' !== ( $backup['type'] ?? '' ) ) {
				$last = $backup;
			}
		}

		$next      = 0;
		$scheduled = 0;
		foreach ( (array) $this->plugin->schedules()->all() as $schedule ) {
			if ( is_array( $schedule ) && ! empty( $schedule['enabled'] ) ) {
				++$scheduled;
				$run = (int) ( $schedule['next_run'] ?? 0 );
				if ( $run > 0 && ( 0 === $next || $run < $next ) ) {
					$next = $run;
				}
			}
		}

		$failed = null;
		foreach ( (array) $this->plugin->jobs()->recent( 10 ) as $job ) {
			if ( is_array( $job ) && 'backup' === ( $job['type'] ?? '' ) && in_array( $job['status'] ?? '', array( 'done', 'failed' ), true ) ) {
				$newer  = ! $last || (int) ( $job['created'] ?? 0 ) >= (int) ( $last['created'] ?? 0 );
				$failed = 'failed' === $job['status'] && $newer ? $job : null;
				break;
			}
		}

		$remote = count( $this->plugin->destinations()->all() ) - 1;
		$ok     = $last && ! $failed;
		?>
		<div class="symelo-card symelo-summary <?php echo esc_attr( $ok ? 'symelo-summary--ok' : 'symelo-summary--warn' ); ?>">
			<div class="symelo-summary__text">
				<p class="symelo-summary__status">
					<span>
						<?php
						if ( $failed ) {
							echo esc_html(
								sprintf(
									/* translators: %s: error message */
									__( 'The last backup failed: %s', 'symelo-backups-and-migration' ),
									'' !== (string) ( $failed['error'] ?? '' ) ? (string) $failed['error'] : __( 'unknown error', 'symelo-backups-and-migration' )
								)
							);
							echo wp_kses( ' ' . JobView::log_link( Ui::id( $failed['id'] ?? '' ) ), Ui::allowed_html() );
						} elseif ( $last ) {
							printf(
								/* translators: 1: relative time, e.g. "3 hours ago", 2: date and time */
								esc_html__( 'Your last backup was %1$s (%2$s).', 'symelo-backups-and-migration' ),
								'<strong>' . esc_html( Ui::relative( (int) $last['created'] ) ) . '</strong>',
								esc_html( Ui::time( (int) $last['created'] ) )
							);
						} else {
							esc_html_e( 'No backups yet. Make your first one below: it runs in the background and takes a few minutes.', 'symelo-backups-and-migration' );
						}
						?>
					</span>
				</p>
				<p class="description">
					<?php
					if ( $next > 0 ) {
						printf(
							/* translators: 1: date and time, 2: relative time, e.g. "in 3 hours" */
							esc_html__( 'Next scheduled backup: %1$s (%2$s).', 'symelo-backups-and-migration' ),
							esc_html( Ui::time( $next ) ),
							esc_html( Ui::relative( $next ) )
						);
					} elseif ( $scheduled > 0 ) {
						esc_html_e( 'A schedule is on; its next run time is being worked out.', 'symelo-backups-and-migration' );
					} else {
						esc_html_e( 'No schedule yet, so backups only happen when you start them.', 'symelo-backups-and-migration' );
						echo ' <a href="' . esc_url( Ui::url( array( 'tab' => 'schedules' ) ) ) . '" data-tab-link="schedules">' . esc_html__( 'Set up a schedule', 'symelo-backups-and-migration' ) . '</a>';
					}
					?>
				</p>
				<?php if ( $remote < 1 ) : ?>
					<p class="description">
						<?php esc_html_e( 'Backups are only kept on this server. If the server fails, they are lost with it.', 'symelo-backups-and-migration' ); ?>
						<a href="<?php echo esc_url( Ui::url( array( 'tab' => 'destinations' ) ) ); ?>" data-tab-link="destinations"><?php esc_html_e( 'Add a destination', 'symelo-backups-and-migration' ); ?></a>
					</p>
				<?php endif; ?>
			</div>
			<p><a class="button button-primary" href="#symelo-backup-now"><?php esc_html_e( 'Back up now', 'symelo-backups-and-migration' ); ?></a></p>
		</div>

		<div class="symelo-stats">
			<div class="symelo-stat">
				<span class="symelo-stat__value"><?php echo esc_html( $last ? Ui::relative( (int) $last['created'] ) : '—' ); ?></span>
				<span class="symelo-stat__label"><?php esc_html_e( 'Last backup', 'symelo-backups-and-migration' ); ?></span>
			</div>
			<div class="symelo-stat">
				<span class="symelo-stat__value"><?php echo esc_html( $next > 0 ? Ui::relative( $next ) : '—' ); ?></span>
				<span class="symelo-stat__label"><?php esc_html_e( 'Next scheduled', 'symelo-backups-and-migration' ); ?></span>
			</div>
			<div class="symelo-stat">
				<span class="symelo-stat__value"><?php echo esc_html( number_format_i18n( count( $backups ) ) ); ?></span>
				<span class="symelo-stat__label">
					<?php
					/* translators: %s: total size */
					echo esc_html( sprintf( __( 'Backups (%s)', 'symelo-backups-and-migration' ), Ui::bytes( $bytes ) ) );
					?>
				</span>
			</div>
			<div class="symelo-stat">
				<span class="symelo-stat__value"><?php echo esc_html( number_format_i18n( max( 0, $remote ) ) ); ?></span>
				<span class="symelo-stat__label"><?php esc_html_e( 'Destinations', 'symelo-backups-and-migration' ); ?></span>
			</div>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 * Back up now
	 * ------------------------------------------------------------------
	 */

	/**
	 * The "Back up now" form.
	 */
	private function render_backup_now(): void {
		$settings     = $this->plugin->settings();
		$all          = $settings->all();
		$destinations = $this->plugin->destinations()->all();
		$busy         = $this->plugin->jobs()->current();
		?>
		<div class="symelo-card" id="symelo-backup-now">
			<h2><?php esc_html_e( 'Back up now', 'symelo-backups-and-migration' ); ?></h2>
			<?php Ui::form( 'backup_now', 'symelo-backup-form' ); ?>
				<div class="symelo-columns">
					<fieldset class="symelo-fieldset">
						<legend><?php esc_html_e( 'What to back up', 'symelo-backups-and-migration' ); ?></legend>
						<?php Ui::component_checkboxes( 'components', (array) $settings->get( 'components' ) ); ?>
					</fieldset>

					<fieldset class="symelo-fieldset">
						<legend><?php esc_html_e( 'Where to keep it', 'symelo-backups-and-migration' ); ?></legend>
						<div class="symelo-choices">
							<label class="symelo-choice">
								<input type="checkbox" checked disabled>
								<span><strong><?php esc_html_e( 'This server', 'symelo-backups-and-migration' ); ?></strong><span class="description"><?php esc_html_e( 'Always. Needed for quick restores and the recovery file; old copies are removed as set under Settings → Retention.', 'symelo-backups-and-migration' ); ?></span></span>
							</label>
							<?php foreach ( $destinations as $id => $config ) : ?>
								<?php
								if ( 'local' === $id ) {
									continue;
								}
								// Manual backups refuse destinations that are off or can't run here.
								$type   = $this->plugin->registry()->get( $config->type() );
								$usable = $type && $type->is_available() && $config->enabled();
								$note   = $type ? $type->label() : $config->type();
								if ( ! $type || ! $type->is_available() ) {
									$note = __( 'Not available on this server', 'symelo-backups-and-migration' );
								} elseif ( ! $config->enabled() ) {
									/* translators: %s: destination type, e.g. Amazon S3 */
									$note = sprintf( __( '%s (turned off)', 'symelo-backups-and-migration' ), $type->label() );
								}
								?>
								<label class="symelo-choice<?php echo $usable ? '' : ' is-disabled'; ?>">
									<input type="checkbox" name="destinations[]" value="<?php echo esc_attr( (string) $id ); ?>" <?php checked( $usable ); ?> <?php disabled( ! $usable ); ?>>
									<span class="symelo-choice__logo"><?php Ui::destination_logo( $config->type(), $type ? $type->label() : $config->type() ); ?></span>
									<span><strong><?php echo esc_html( '' !== $config->label() ? $config->label() : (string) $id ); ?></strong><span class="description"><?php echo esc_html( $note ); ?></span></span>
								</label>
							<?php endforeach; ?>
						</div>
						<?php if ( count( $destinations ) < 2 ) : ?>
							<p class="description">
								<?php esc_html_e( 'Keep copies somewhere else too, like Google Drive or Amazon S3, so a server failure can\'t take your backups with it.', 'symelo-backups-and-migration' ); ?>
								<a href="<?php echo esc_url( Ui::url( array( 'tab' => 'destinations' ) ) ); ?>" data-tab-link="destinations"><?php esc_html_e( 'Add a destination', 'symelo-backups-and-migration' ); ?></a>
							</p>
						<?php endif; ?>
					</fieldset>
				</div>

				<fieldset class="symelo-fieldset">
					<legend><?php esc_html_e( 'Type', 'symelo-backups-and-migration' ); ?></legend>
					<div class="symelo-options symelo-options--row">
						<label class="symelo-option">
							<input type="radio" name="type" value="auto" checked>
							<span><strong><?php esc_html_e( 'Automatic (recommended)', 'symelo-backups-and-migration' ); ?></strong><span class="description"><?php esc_html_e( 'Makes an incremental backup when a recent full one exists: only files that changed since the last backup are saved, which is much faster and smaller. Otherwise everything is saved. The database is always saved in full.', 'symelo-backups-and-migration' ); ?></span></span>
						</label>
						<label class="symelo-option">
							<input type="radio" name="type" value="full">
							<span><strong><?php esc_html_e( 'Full', 'symelo-backups-and-migration' ); ?></strong><span class="description"><?php esc_html_e( 'Saves every file again. Takes longer, but doesn\'t depend on earlier backups.', 'symelo-backups-and-migration' ); ?></span></span>
						</label>
					</div>
				</fieldset>

				<?php if ( ! empty( $all['has_encryption_password'] ) ) : ?>
					<?php Ui::checkbox( 'encrypt', 'off' !== $all['encryption'], __( 'Encrypt this backup', 'symelo-backups-and-migration' ), __( 'Uses the password from Settings → Encryption.', 'symelo-backups-and-migration' ) ); ?>
				<?php endif; ?>

				<p class="symelo-field-line">
					<label for="symelo-note"><?php esc_html_e( 'Note', 'symelo-backups-and-migration' ); ?></label>
					<input type="text" class="regular-text" id="symelo-note" name="note" maxlength="200" placeholder="<?php esc_attr_e( 'Optional, e.g. "Before the redesign"', 'symelo-backups-and-migration' ); ?>">
				</p>

				<p class="symelo-button-row">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Back up now', 'symelo-backups-and-migration' ); ?></button>
					<?php if ( $busy ) : ?>
						<span class="description"><?php esc_html_e( 'Another job is running. This backup starts as soon as it is done.', 'symelo-backups-and-migration' ); ?></span>
					<?php endif; ?>
				</p>
			</form>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 * List
	 * ------------------------------------------------------------------
	 */

	/**
	 * The backups table.
	 */
	private function render_list(): void {
		$backups = $this->backups();
		$names   = self::location_names( $this->plugin );
		$logs    = $this->jobs_by_backup();
		?>
		<div class="symelo-card symelo-backups">
			<div class="symelo-card__head">
				<h2><?php esc_html_e( 'Backups', 'symelo-backups-and-migration' ); ?></h2>
				<?php
				if ( count( $names ) > 1 ) {
					$this->render_refresh();
				}
				?>
			</div>

			<?php if ( ! $backups ) : ?>
				<p class="symelo-empty"><?php esc_html_e( 'No backups yet. They appear here as soon as the first one is finished.', 'symelo-backups-and-migration' ); ?></p>
			<?php else : ?>
				<table class="widefat striped symelo-table symelo-table--stack">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Date', 'symelo-backups-and-migration' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', 'symelo-backups-and-migration' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Size', 'symelo-backups-and-migration' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Contents', 'symelo-backups-and-migration' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Stored at', 'symelo-backups-and-migration' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Note', 'symelo-backups-and-migration' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'symelo-backups-and-migration' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( array_slice( $backups, 0, self::MAX_ROWS ) as $backup ) {
							$this->render_row( $backup, $names, $logs );
						}
						?>
					</tbody>
				</table>
				<?php if ( count( $backups ) > self::MAX_ROWS ) : ?>
					<p class="description">
						<?php
						/* translators: %d: number of backups shown */
						echo esc_html( sprintf( __( 'Showing the newest %d backups.', 'symelo-backups-and-migration' ), self::MAX_ROWS ) );
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * "Look for backups at destinations", optionally in another site's
	 * folder (after moving to a new address). The folders found at the
	 * destinations are offered as suggestions, loaded on request.
	 */
	private function render_refresh(): void {
		$manager  = $this->plugin->destinations();
		$site_key = (string) $manager->site_key();
		$listable = array();
		if ( method_exists( $this->plugin->backups(), 'remote_sites' ) ) {
			foreach ( $manager->all() as $id => $config ) {
				$type = 'local' === $id ? null : $manager->type_of( $config );
				$caps = $type ? (array) $type->capabilities() : array();
				if ( $type && $type->is_available() && $config->enabled() && ! empty( $caps['list'] ) ) {
					$listable[] = (string) $id;
				}
			}
		}
		?>
		<details class="symelo-menu symelo-refresh">
			<summary class="button"><?php esc_html_e( 'Look for backups at destinations', 'symelo-backups-and-migration' ); ?></summary>
			<div class="symelo-menu__panel">
				<?php Ui::form( 'refresh_remote' ); ?>
					<p>
						<label for="symelo-refresh-site"><strong><?php esc_html_e( 'Site folder', 'symelo-backups-and-migration' ); ?></strong> <span class="description"><?php esc_html_e( '(optional)', 'symelo-backups-and-migration' ); ?></span></label>
						<input type="text" class="code" id="symelo-refresh-site" name="site_key" maxlength="200" placeholder="<?php echo esc_attr( $site_key ); ?>" spellcheck="false" autocomplete="off" list="symelo-site-folders">
						<datalist id="symelo-site-folders"></datalist>
						<span class="description symelo-block"><?php esc_html_e( 'After moving to a new address, enter the old one\'s folder, e.g. old-domain.com', 'symelo-backups-and-migration' ); ?></span>
					</p>
					<?php if ( $listable ) : ?>
						<p class="symelo-js-only">
							<button type="button" class="button-link" data-remote-sites="<?php echo esc_attr( (string) wp_json_encode( $listable ) ); ?>" data-current="<?php echo esc_attr( $site_key ); ?>" data-input="#symelo-refresh-site" data-list="#symelo-site-folders" data-chips="#symelo-site-chips" data-status="#symelo-site-status"><?php esc_html_e( 'Show the folders at my destinations', 'symelo-backups-and-migration' ); ?></button>
							<span class="description symelo-block" id="symelo-site-status" aria-live="polite"></span>
						</p>
						<p class="symelo-chips" id="symelo-site-chips" hidden></p>
					<?php endif; ?>
					<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Look for backups', 'symelo-backups-and-migration' ); ?></button></p>
				</form>
			</div>
		</details>
		<?php
	}

	/**
	 * One row of the backups table.
	 *
	 * @param array<string, mixed>  $backup Backup summary.
	 * @param array<string, string> $names  Location names.
	 * @param array<string, string> $logs   Backup ID => job ID.
	 */
	private function render_row( array $backup, array $names, array $logs ): void {
		$id          = (string) ( $backup['id'] ?? '' );
		$created     = (int) ( $backup['created'] ?? 0 );
		$complete    = ! empty( $backup['complete'] );
		$present     = self::present( $backup );
		$remains     = self::remains( $backup );
		$components  = array_map( array( Ui::class, 'component_label' ), array_map( 'strval', (array) ( $backup['components'] ?? array() ) ) );
		$trigger     = (string) ( $backup['trigger'] ?? '' );
		$dependents  = $this->dependents( $id );
		$args        = array(
			'tab'     => 'backups',
			'restore' => $id,
		);
		$restore_url = Ui::url( $args ) . '#symelo-restore';
		$is_package  = 'migration' === ( $backup['type'] ?? '' );
		$sources     = $this->sources( $backup );
		$leftover    = $this->has_leftover( $id, $present );
		?>
		<tr>
			<td data-label="<?php esc_attr_e( 'Date', 'symelo-backups-and-migration' ); ?>">
				<strong><?php echo esc_html( Ui::time( $created ) ); ?></strong>
				<?php if ( ! empty( $backup['encrypted'] ) ) : ?>
					<span class="dashicons dashicons-lock symelo-lock" title="<?php esc_attr_e( 'Encrypted', 'symelo-backups-and-migration' ); ?>" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Encrypted', 'symelo-backups-and-migration' ); ?></span>
				<?php endif; ?>
				<span class="description symelo-block"><?php echo esc_html( Ui::relative( $created ) ); ?></span>
				<?php if ( ! empty( $backup['foreign'] ) ) : ?>
					<span class="description symelo-block">
						<?php
						/* translators: %s: site address */
						echo esc_html( sprintf( __( 'From %s', 'symelo-backups-and-migration' ), (string) ( $backup['site_home'] ?? '' ) ) );
						?>
					</span>
				<?php endif; ?>
			</td>
			<td data-label="<?php esc_attr_e( 'Type', 'symelo-backups-and-migration' ); ?>">
				<?php
				echo wp_kses( Ui::backup_type_badge( (string) ( $backup['type'] ?? '' ) ), Ui::allowed_html() );
				if ( ! $complete ) {
					echo wp_kses( ' ' . Ui::badge( 'bad', __( 'Incomplete', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
				}
				if ( 0 === strpos( $trigger, 'schedule:' ) ) {
					echo '<span class="description symelo-block">' . esc_html__( 'Scheduled', 'symelo-backups-and-migration' ) . '</span>';
				}
				?>
			</td>
			<td class="symelo-nowrap" data-label="<?php esc_attr_e( 'Size', 'symelo-backups-and-migration' ); ?>"><?php echo esc_html( Ui::bytes( (int) ( $backup['size'] ?? 0 ) ) ); ?></td>
			<td data-label="<?php esc_attr_e( 'Contents', 'symelo-backups-and-migration' ); ?>"><?php echo esc_html( implode( ', ', $components ) ); ?></td>
			<td data-label="<?php esc_attr_e( 'Stored at', 'symelo-backups-and-migration' ); ?>">
				<?php
				foreach ( $present as $location ) {
					echo wp_kses( Ui::badge( 'local' === $location ? 'info' : 'muted', $names[ $location ] ?? $location ) . ' ', Ui::allowed_html() );
				}
				foreach ( $remains as $location ) {
					/* translators: %s: destination name */
					echo wp_kses( Ui::badge( 'warn', sprintf( __( '%s (incomplete copy)', 'symelo-backups-and-migration' ), $names[ $location ] ?? $location ) ) . ' ', Ui::allowed_html() );
				}
				if ( ! $present && ! $remains ) {
					echo '—';
				}
				?>
			</td>
			<td data-label="<?php esc_attr_e( 'Note', 'symelo-backups-and-migration' ); ?>"><?php echo esc_html( (string) ( $backup['note'] ?? '' ) ); ?></td>
			<td class="symelo-actions">
				<div class="symelo-row-actions">
				<?php if ( $complete && $sources ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( $restore_url ); ?>"><?php esc_html_e( 'Restore', 'symelo-backups-and-migration' ); ?></a>
				<?php endif; ?>

				<?php if ( in_array( 'local', $present, true ) ) : ?>
					<?php BackupFiles::render_menu( $this->plugin, $id ); ?>
				<?php elseif ( $sources && $complete ) : ?>
					<?php Ui::form( 'fetch_backup', 'symelo-inline-form' ); ?>
						<?php Ui::hidden( 'backup', $id ); ?>
						<button type="submit" class="button" title="<?php esc_attr_e( 'Copies the backup from its destination to this server, so you can download it. Restoring doesn\'t need this.', 'symelo-backups-and-migration' ); ?>"><?php esc_html_e( 'Copy to this server', 'symelo-backups-and-migration' ); ?></button>
					</form>
				<?php elseif ( $present && $complete ) : ?>
					<span class="description symelo-actions__note"><?php echo esc_html( $this->not_restorable_note( $backup ) ); ?></span>
				<?php endif; ?>

				<?php if ( $present || $remains ) : ?>
					<details class="symelo-menu symelo-delete-menu">
						<summary class="button symelo-button-danger"><?php esc_html_e( 'Delete', 'symelo-backups-and-migration' ); ?></summary>
						<div class="symelo-menu__panel">
							<?php Ui::form( 'delete_backup', '', __( 'Delete this backup from the selected places? This can\'t be undone.', 'symelo-backups-and-migration' ) ); ?>
								<?php Ui::hidden( 'backup', $id ); ?>
								<p><strong><?php esc_html_e( 'Delete it from:', 'symelo-backups-and-migration' ); ?></strong></p>
								<?php foreach ( $present as $location ) : ?>
									<label class="symelo-block"><input type="checkbox" name="locations[]" value="<?php echo esc_attr( $location ); ?>" checked> <?php echo esc_html( $names[ $location ] ?? $location ); ?></label>
								<?php endforeach; ?>
								<?php foreach ( $remains as $location ) : ?>
									<label class="symelo-block"><input type="checkbox" name="locations[]" value="<?php echo esc_attr( $location ); ?>" checked>
										<?php
										/* translators: %s: destination name */
										echo esc_html( sprintf( __( '%s (incomplete copy)', 'symelo-backups-and-migration' ), $names[ $location ] ?? $location ) );
										?>
									</label>
								<?php endforeach; ?>
								<?php if ( $leftover ) : ?>
									<label class="symelo-block"><input type="checkbox" name="locations[]" value="local" checked> <?php esc_html_e( 'This server (unfinished copy)', 'symelo-backups-and-migration' ); ?></label>
								<?php endif; ?>
								<?php if ( $dependents > 0 ) : ?>
									<p class="symelo-unsupported">
										<?php
										/* translators: %d: number of backups */
										echo esc_html( sprintf( _n( '%d newer incremental backup builds on this one and can\'t be restored without it. Delete it first.', '%d newer incremental backups build on this one and can\'t be restored without it. Delete them first.', $dependents, 'symelo-backups-and-migration' ), $dependents ) );
										?>
									</p>
								<?php endif; ?>
								<p><button type="submit" class="button symelo-button-danger"><?php esc_html_e( 'Delete backup', 'symelo-backups-and-migration' ); ?></button></p>
							</form>
						</div>
					</details>
				<?php elseif ( $leftover ) : ?>
					<?php Ui::form( 'delete_backup', 'symelo-inline-form', __( 'Delete this incomplete backup from this server? It can\'t be restored, and this can\'t be undone.', 'symelo-backups-and-migration' ) ); ?>
						<?php Ui::hidden( 'backup', $id ); ?>
						<?php Ui::hidden( 'locations[]', 'local' ); ?>
						<button type="submit" class="button symelo-button-danger"><?php esc_html_e( 'Delete', 'symelo-backups-and-migration' ); ?></button>
					</form>
				<?php endif; ?>

				<?php
				if ( isset( $logs[ $id ] ) ) {
					echo wp_kses( JobView::log_link( $logs[ $id ], __( 'Log', 'symelo-backups-and-migration' ) ), Ui::allowed_html() );
				}
				?>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * Number of other backups whose chain needs this one.
	 *
	 * @param string $id Backup ID.
	 */
	private function dependents( string $id ): int {
		$count = 0;
		foreach ( $this->backups() as $backup ) {
			if ( ( $backup['id'] ?? '' ) !== $id && in_array( $id, (array) ( $backup['chain'] ?? array() ), true ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Which job made each backup (for the log links).
	 *
	 * @return array<string, string> Backup ID => job ID.
	 */
	private function jobs_by_backup(): array {
		$map = array();
		foreach ( (array) $this->plugin->jobs()->recent( 100 ) as $job ) {
			$backup_id = is_array( $job ) ? (string) ( JobView::result( $job )['backup_id'] ?? '' ) : '';
			if ( '' !== $backup_id && ! isset( $map[ $backup_id ] ) ) {
				$map[ $backup_id ] = Ui::id( $job['id'] ?? '' );
			}
		}
		return $map;
	}

	/**
	 * Recent jobs.
	 */
	private function render_jobs(): void {
		$jobs = array_values( array_filter( (array) $this->plugin->jobs()->recent( 12 ), 'is_array' ) );
		if ( ! $jobs ) {
			return;
		}
		?>
		<div class="symelo-card">
			<h2><?php esc_html_e( 'Recent activity', 'symelo-backups-and-migration' ); ?></h2>
			<table class="widefat striped symelo-table symelo-table--stack">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Started', 'symelo-backups-and-migration' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Job', 'symelo-backups-and-migration' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'symelo-backups-and-migration' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Details', 'symelo-backups-and-migration' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Log', 'symelo-backups-and-migration' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $jobs as $job ) : ?>
						<?php
						$started  = (int) ( $job['started'] ?? 0 );
						$started  = $started > 0 ? $started : (int) ( $job['created'] ?? 0 );
						$finished = (int) ( $job['finished'] ?? 0 );
						$error    = trim( (string) ( $job['error'] ?? '' ) );
						$waiting  = JobView::waiting_restore( $job );
						?>
						<tr>
							<td data-label="<?php esc_attr_e( 'Started', 'symelo-backups-and-migration' ); ?>"><?php echo esc_html( Ui::time( $started ) ); ?></td>
							<td data-label="<?php esc_attr_e( 'Job', 'symelo-backups-and-migration' ); ?>"><?php echo esc_html( JobView::kind( $job ) ); ?></td>
							<td data-label="<?php esc_attr_e( 'Status', 'symelo-backups-and-migration' ); ?>"><?php echo wp_kses( JobView::status_badge( $job ), Ui::allowed_html() ); ?></td>
							<td data-label="<?php esc_attr_e( 'Details', 'symelo-backups-and-migration' ); ?>">
								<?php
								if ( '' !== $error ) {
									echo '<span class="symelo-inline-error">' . esc_html( $error ) . '</span>';
								} elseif ( JobView::is_active( $job ) ) {
									echo esc_html( number_format_i18n( JobView::percent( $job ) ) . '% · ' . JobView::label( $job ) );
								} elseif ( $finished > 0 && $started > 0 ) {
									/* translators: %s: duration, e.g. "3 mins" */
									echo esc_html( sprintf( __( 'Took %s', 'symelo-backups-and-migration' ), human_time_diff( $started, max( $started, $finished ) ) ) );
								}
								$warnings = count( (array) ( $job['warnings'] ?? array() ) );
								if ( $warnings ) {
									/* translators: %d: number of warnings */
									echo ' <span class="description">' . esc_html( sprintf( _n( '%d warning', '%d warnings', $warnings, 'symelo-backups-and-migration' ), $warnings ) ) . '</span>';
								}
								if ( $waiting ) {
									echo '<span class="description symelo-block">';
									if ( $waiting['expires'] > 0 ) {
										/* translators: %s: date and time */
										echo esc_html( sprintf( __( 'Ready to restore. The link works until %s.', 'symelo-backups-and-migration' ), Ui::time( $waiting['expires'] ) ) );
									} else {
										esc_html_e( 'Ready to restore.', 'symelo-backups-and-migration' );
									}
									echo '</span>';
								}
								?>
							</td>
							<td class="symelo-actions">
								<div class="symelo-row-actions">
									<?php if ( $waiting ) : ?>
										<a class="button button-primary" href="<?php echo esc_url( $waiting['url'] ); ?>"><?php esc_html_e( 'Continue to the restore', 'symelo-backups-and-migration' ); ?></a>
									<?php endif; ?>
									<?php echo wp_kses( JobView::log_link( Ui::id( $job['id'] ?? '' ) ), Ui::allowed_html() ); ?>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 * Restore
	 * ------------------------------------------------------------------
	 */

	/**
	 * What restoring a component replaces.
	 *
	 * @param string $component Component.
	 * @param string $date      Date of the backup.
	 */
	private static function replaces( string $component, string $date ): string {
		switch ( $component ) {
			case 'database':
				/* translators: %s: date of the backup */
				return sprintf( __( 'Replaces all posts, pages, comments, users, orders and settings with their state on %s. Anything added or changed since then is lost, and you may have to log in again.', 'symelo-backups-and-migration' ), $date );
			case 'plugins':
				return __( 'Replaces the plugins in wp-content/plugins with the versions in the backup.', 'symelo-backups-and-migration' );
			case 'themes':
				return __( 'Replaces the themes in wp-content/themes with the versions in the backup.', 'symelo-backups-and-migration' );
			case 'uploads':
				return __( 'Puts back the media files from the backup. Files uploaded since then are kept.', 'symelo-backups-and-migration' );
			case 'others':
				return __( 'Replaces the other files in wp-content, like must-use plugins and translations.', 'symelo-backups-and-migration' );
			case 'core':
				return __( 'Replaces wp-admin, wp-includes and the files in the main folder. wp-config.php is never overwritten.', 'symelo-backups-and-migration' );
		}
		return '';
	}

	/**
	 * Confirmation panel for restoring one backup.
	 *
	 * @param string $id Backup ID.
	 */
	private function render_restore( string $id ): void {
		$backup = Storage::is_backup_id( $id ) ? $this->find( $id ) : null;
		if ( ! $backup ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'That backup doesn\'t exist any more.', 'symelo-backups-and-migration' ) . '</p></div>';
			return;
		}
		if ( empty( $backup['complete'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This backup is incomplete, so it can\'t be restored.', 'symelo-backups-and-migration' ) . '</p></div>';
			return;
		}
		$present = $this->sources( $backup );
		if ( ! $present ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $this->not_restorable_note( $backup ) ) . '</p></div>';
			return;
		}

		$date       = Ui::time( (int) ( $backup['created'] ?? 0 ) );
		$components = array_values( array_intersect( Settings::COMPONENTS, array_map( 'strval', (array) ( $backup['components'] ?? array() ) ) ) );
		$pre_update = 'pre-update' === ( $backup['type'] ?? '' );
		$names      = self::location_names( $this->plugin );
		$foreign    = ! empty( $backup['foreign'] );
		$encrypted  = ! empty( $backup['encrypted'] );
		$saved      = ! empty( $this->plugin->settings()->all()['has_encryption_password'] );
		$needs_pass = $encrypted && ( $foreign || ! $saved );
		$old_home   = untrailingslashit( (string) ( $backup['site_home'] ?? '' ) );
		$new_home   = untrailingslashit( home_url() );
		$chain      = count( (array) ( $backup['chain'] ?? array() ) );
		$source     = in_array( 'local', $present, true ) ? 'local' : (string) ( $present[0] ?? 'local' );
		?>
		<div class="symelo-card symelo-restore" id="symelo-restore">
			<h2>
				<?php
				/* translators: %s: date and time of the backup */
				echo esc_html( sprintf( __( 'Restore the backup from %s', 'symelo-backups-and-migration' ), $date ) );
				?>
			</h2>

			<div class="symelo-callout symelo-callout--warn">
				<p><strong><?php esc_html_e( 'Your site will be in maintenance mode during the restore.', 'symelo-backups-and-migration' ); ?></strong></p>
				<p><?php esc_html_e( 'Visitors see a short "back in a moment" message. Most restores take a few minutes; large sites take longer. Keep this browser tab open until it says it\'s done.', 'symelo-backups-and-migration' ); ?></p>
			</div>

			<?php if ( $foreign ) : ?>
				<div class="symelo-callout symelo-callout--bad">
					<p><strong>
						<?php
						/* translators: %s: site address */
						echo esc_html( sprintf( __( 'This backup was made by another site (%s).', 'symelo-backups-and-migration' ), $old_home ) );
						?>
					</strong></p>
					<p><?php esc_html_e( 'Backups are signed by the site that made them, and this signature can\'t be checked here, so there is no way to tell whether the backup was changed. Only restore it if you trust where it came from.', 'symelo-backups-and-migration' ); ?></p>
				</div>
			<?php endif; ?>

			<?php Ui::form( 'restore', 'symelo-restore-form', __( 'Restore this backup now? The parts you selected are replaced.', 'symelo-backups-and-migration' ) ); ?>
				<?php Ui::hidden( 'backup', $id ); ?>

				<fieldset class="symelo-fieldset">
					<legend><?php esc_html_e( 'What to restore', 'symelo-backups-and-migration' ); ?></legend>
					<div class="symelo-choices">
						<?php foreach ( $components as $component ) : ?>
							<label class="symelo-choice">
								<input type="checkbox" name="components[]" value="<?php echo esc_attr( $component ); ?>" checked>
								<span><strong><?php echo esc_html( Ui::component_label( $component ) ); ?></strong><span class="description"><?php echo esc_html( self::replaces( $component, $date ) ); ?></span></span>
							</label>
						<?php endforeach; ?>
					</div>
				</fieldset>

				<?php if ( ! $pre_update && array_intersect( array( 'plugins', 'themes' ), $components ) ) : ?>
					<?php if ( ! empty( $backup['can_clean'] ) ) : ?>
						<?php Ui::checkbox( 'delete_extra', false, __( 'Remove plugins and themes installed after the backup was made', 'symelo-backups-and-migration' ), __( 'Leave this off to keep them. Files and folders the backup left out are never removed.', 'symelo-backups-and-migration' ) ); ?>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'Plugins and themes installed after the backup was made are kept. Backups made with version 1.0.17 or later can remove them.', 'symelo-backups-and-migration' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>

				<?php if ( '' !== $old_home && $old_home !== $new_home ) : ?>
					<p>
						<?php
						printf(
							/* translators: 1: old site address, 2: this site's address */
							esc_html__( 'Links are changed from %1$s to %2$s.', 'symelo-backups-and-migration' ),
							'<code>' . esc_html( $old_home ) . '</code>',
							'<code>' . esc_html( $new_home ) . '</code>'
						);
						?>
					</p>
				<?php endif; ?>

				<?php if ( $chain > 1 ) : ?>
					<p class="description">
						<?php
						/* translators: %d: number of earlier backups */
						echo esc_html( sprintf( _n( 'This incremental backup builds on %d earlier backup, which is used automatically.', 'This incremental backup builds on %d earlier backups, which are used automatically.', $chain - 1, 'symelo-backups-and-migration' ), $chain - 1 ) );
						?>
					</p>
				<?php endif; ?>

				<?php if ( count( $present ) > 1 ) : ?>
					<p class="symelo-field-line">
						<label for="symelo-restore-source"><?php esc_html_e( 'Restore from', 'symelo-backups-and-migration' ); ?></label>
						<select id="symelo-restore-source" name="source">
							<?php foreach ( $present as $location ) : ?>
								<option value="<?php echo esc_attr( $location ); ?>" <?php selected( $source, $location ); ?>><?php echo esc_html( $names[ $location ] ?? $location ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
				<?php else : ?>
					<?php Ui::hidden( 'source', $source ); ?>
				<?php endif; ?>

				<?php if ( $encrypted ) : ?>
					<p class="symelo-field-line">
						<label for="symelo-restore-password"><?php esc_html_e( 'Encryption password', 'symelo-backups-and-migration' ); ?><?php echo $needs_pass ? ' <span class="symelo-required" aria-hidden="true">*</span>' : ''; ?></label>
						<input type="password" class="regular-text" id="symelo-restore-password" name="password" value="" autocomplete="off" spellcheck="false"<?php echo $needs_pass ? ' required' : ''; ?>>
					</p>
					<p class="description">
						<?php
						if ( $foreign ) {
							esc_html_e( 'This backup is encrypted. Enter the password the other site used for its backups.', 'symelo-backups-and-migration' );
						} elseif ( ! $saved ) {
							esc_html_e( 'This backup is encrypted, and no encryption password is saved on this site any more. Enter the password it was made with.', 'symelo-backups-and-migration' );
						} else {
							esc_html_e( 'Leave this blank to use the password saved in Settings. Enter a password only if this backup was made with an older one.', 'symelo-backups-and-migration' );
						}
						?>
					</p>
				<?php endif; ?>

				<?php if ( $foreign ) : ?>
					<div class="symelo-check">
						<label for="symelo-confirm-foreign">
							<input type="checkbox" id="symelo-confirm-foreign" name="confirm_foreign" value="1" required>
							<span><?php esc_html_e( 'I trust this backup and want to replace this site with it.', 'symelo-backups-and-migration' ); ?></span>
						</label>
					</div>
				<?php endif; ?>

				<p class="symelo-button-row">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Restore now', 'symelo-backups-and-migration' ); ?></button>
					<a href="<?php echo esc_url( Ui::url( array( 'tab' => 'backups' ) ) ); ?>"><?php esc_html_e( 'Cancel', 'symelo-backups-and-migration' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 * Form handlers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Start a manual backup.
	 */
	public function handle_backup_now(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_backup_now' );

		$components   = Request::components( 'components' );
		$known        = array_map( 'strval', array_keys( $this->plugin->destinations()->all() ) );
		$destinations = array_values( array_diff( array_intersect( Request::ids( 'destinations' ), $known ), array( 'local' ) ) );
		$type         = Request::text( 'type', 20 );

		if ( ! $components ) {
			Notices::flash( 'error', __( 'Choose at least one thing to back up.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups' );
		}

		$options = array(
			'components'   => $components,
			'destinations' => $destinations,
			'type'         => in_array( $type, array( 'auto', 'full' ), true ) ? $type : 'auto',
			'note'         => Request::text( 'note', 200 ),
			'trigger'      => 'manual',
		);
		if ( Request::has( 'encrypt' ) ) {
			$options['encrypt'] = Request::flag( 'encrypt' );
		}

		Admin::started(
			$this->plugin->backups()->start( $options ),
			__( 'Backup started. It runs in the background, so you can close this page.', 'symelo-backups-and-migration' ),
			'backups'
		);
	}

	/**
	 * Cancel a job.
	 */
	public function handle_cancel_job(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_cancel_job' );

		$id = Request::id( 'job' );
		if ( '' !== $id && $this->plugin->jobs()->cancel( $id ) ) {
			Notices::flash( 'info', __( 'The job was cancelled.', 'symelo-backups-and-migration' ) );
		} else {
			Notices::flash( 'warning', __( 'The job had already finished, so there was nothing to cancel.', 'symelo-backups-and-migration' ) );
		}
		Admin::to_tab( 'backups' );
	}

	/**
	 * Delete a backup from some or all of its locations.
	 */
	public function handle_delete_backup(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_delete_backup' );

		$id        = Request::id( 'backup' );
		$locations = Request::ids( 'locations' );
		if ( ! Storage::is_backup_id( $id ) ) {
			Notices::flash( 'error', __( 'That backup doesn\'t exist any more.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups' );
		}
		if ( ! $locations ) {
			Notices::flash( 'error', __( 'Choose where to delete the backup from.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups' );
		}

		$result = $this->plugin->backups()->delete( $id, $locations );
		if ( is_wp_error( $result ) ) {
			Notices::flash( 'error', $result->get_error_message() );
		} else {
			Notices::flash( 'success', __( 'The backup is being deleted in the background.', 'symelo-backups-and-migration' ) );
		}
		Admin::to_tab( 'backups' );
	}

	/**
	 * Prepare a restore. The job fetches and checks the backup; when it is
	 * done, the browser continues to the restorer.
	 */
	public function handle_restore(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_restore' );

		$id     = Request::id( 'backup' );
		$retry  = array( 'restore' => $id );
		$backup = Storage::is_backup_id( $id ) ? $this->find( $id ) : null;
		if ( ! $backup || empty( $backup['complete'] ) ) {
			Notices::flash( 'error', __( 'That backup doesn\'t exist any more or is incomplete.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups' );
		}

		$components = array_values( array_intersect( Request::components( 'components' ), array_map( 'strval', (array) ( $backup['components'] ?? array() ) ) ) );
		if ( ! $components ) {
			Notices::flash( 'error', __( 'Choose at least one part to restore.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups', $retry );
		}

		$present = $this->sources( $backup );
		if ( ! $present ) {
			Notices::flash( 'error', $this->not_restorable_note( $backup ) );
			Admin::to_tab( 'backups' );
		}
		$source = Request::id( 'source' );
		if ( ! in_array( $source, $present, true ) ) {
			$source = in_array( 'local', $present, true ) ? 'local' : (string) ( $present[0] ?? 'local' );
		}

		$foreign = ! empty( $backup['foreign'] );
		if ( $foreign && ! Request::flag( 'confirm_foreign' ) ) {
			Notices::flash( 'error', __( 'This backup comes from another site. Confirm that you trust it to continue.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups', $retry );
		}

		$password = Request::secret( 'password' );
		$saved    = ! empty( $this->plugin->settings()->all()['has_encryption_password'] );
		if ( ! empty( $backup['encrypted'] ) && '' === $password && ( $foreign || ! $saved ) ) {
			Notices::flash( 'error', __( 'This backup is encrypted. Enter its password.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups', $retry );
		}

		$options = array(
			'components'   => $components,
			'source'       => $source,
			'delete_extra' => 'pre-update' !== ( $backup['type'] ?? '' ) && ! empty( $backup['can_clean'] ) && Request::flag( 'delete_extra' ) && (bool) array_intersect( array( 'plugins', 'themes' ), $components ),
		);
		if ( '' !== $password ) {
			$options['password'] = $password;
		}
		if ( $foreign ) {
			$options['confirm_foreign'] = true;
		}

		Admin::started(
			$this->plugin->restore()->prepare( $id, $options ),
			__( 'Getting the backup ready. The restore starts as soon as it has been checked.', 'symelo-backups-and-migration' ),
			'backups',
			$retry
		);
	}

	/**
	 * Copy a backup that is only at a destination to this server, so it can
	 * be downloaded.
	 */
	public function handle_fetch_backup(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_fetch_backup' );

		$id      = Request::id( 'backup' );
		$backups = $this->plugin->backups();
		$backup  = Storage::is_backup_id( $id ) ? $this->find( $id ) : null;
		if ( $backup && ! $this->sources( $backup ) ) {
			Notices::flash( 'error', $this->not_restorable_note( $backup ) );
			Admin::to_tab( 'backups' );
		}
		Admin::started(
			Storage::is_backup_id( $id ) && is_callable( array( $backups, 'fetch' ) ) ? $backups->fetch( $id ) : null,
			__( 'Copying the backup to this server. Its download links appear when it is done.', 'symelo-backups-and-migration' ),
			'backups'
		);
	}

	/**
	 * Look for backups at the destinations (e.g. after moving servers).
	 */
	public function handle_refresh_remote(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_refresh_remote' );

		$backups  = $this->plugin->backups();
		$site_key = self::clean_site_key( Request::text( 'site_key', 200 ) );
		if ( null === $site_key ) {
			Notices::flash( 'error', __( 'A site folder name can only contain letters, digits, dots, dashes and underscores, e.g. old-domain.com.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups' );
		}
		if ( (string) $this->plugin->destinations()->site_key() === $site_key ) {
			$site_key = '';
		}

		if ( '' === $site_key ) {
			Admin::started(
				$backups->refresh_remote(),
				__( 'Looking for backups at your destinations…', 'symelo-backups-and-migration' ),
				'backups'
			);
		}

		if ( ! self::refresh_takes_site_key( $backups ) ) {
			Notices::flash( 'error', __( 'Looking in another site\'s folder isn\'t possible with this version of the plugin.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'backups' );
		}
		Admin::started(
			$backups->refresh_remote( $site_key ),
			sprintf(
				/* translators: %s: folder name, e.g. old-domain.com */
				__( 'Looking for backups in the folder %s at your destinations…', 'symelo-backups-and-migration' ),
				$site_key
			),
			'backups'
		);
	}

	/**
	 * Whether BackupService::refresh_remote() can look in another site's
	 * folder (it takes the folder name).
	 *
	 * @param object $backups Backup service.
	 */
	private static function refresh_takes_site_key( $backups ): bool {
		try {
			return ( new \ReflectionMethod( $backups, 'refresh_remote' ) )->getNumberOfParameters() > 0;
		} catch ( \ReflectionException $e ) {
			return false;
		}
	}
}
