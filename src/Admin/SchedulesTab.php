<?php
/**
 * Schedules tab.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Lists backup schedules and edits them.
 */
final class SchedulesTab {

	/**
	 * Fields the form edits (the schedule manager keeps the rest).
	 */
	const EDITABLE = array( 'label', 'enabled', 'frequency', 'time', 'weekday', 'monthday', 'type', 'full_every', 'components', 'destinations', 'keep', 'keep_days' );

	const FREQUENCIES = array( 'hourly', 'every6h', 'every12h', 'daily', 'weekly', 'monthly' );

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
	 * Register form handlers.
	 */
	public function register(): void {
		foreach ( array( 'save_schedule', 'delete_schedule', 'toggle_schedule', 'run_schedule' ) as $action ) {
			add_action( 'admin_post_symelo_backups_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Frequency labels.
	 *
	 * @return array<string, string>
	 */
	private static function frequencies(): array {
		return array(
			'hourly'   => __( 'Every hour', 'symelo-backups-and-migration' ),
			'every6h'  => __( 'Every 6 hours', 'symelo-backups-and-migration' ),
			'every12h' => __( 'Every 12 hours', 'symelo-backups-and-migration' ),
			'daily'    => __( 'Every day', 'symelo-backups-and-migration' ),
			'weekly'   => __( 'Every week', 'symelo-backups-and-migration' ),
			'monthly'  => __( 'Every month', 'symelo-backups-and-migration' ),
		);
	}

	/**
	 * A new schedule's values: the schedule manager's defaults when it has
	 * them, with fallbacks for anything they leave out.
	 *
	 * @return array<string, mixed>
	 */
	private function defaults(): array {
		$fallback = array(
			'id'           => '',
			'label'        => '',
			'enabled'      => true,
			'frequency'    => 'daily',
			'time'         => '03:00',
			'weekday'      => 1,
			'monthday'     => 1,
			'type'         => 'incremental',
			'full_every'   => 7,
			'components'   => (array) $this->plugin->settings()->get( 'components' ),
			'destinations' => array_values( array_diff( array_map( 'strval', array_keys( $this->plugin->destinations()->all() ) ), array( 'local' ) ) ),
			'keep'         => 10,
			'keep_days'    => 0,
		);

		$schedules = $this->plugin->schedules();
		$defaults  = method_exists( $schedules, 'defaults' ) ? $schedules->defaults() : array();
		$defaults  = is_array( $defaults ) ? array_intersect_key( $defaults, $fallback ) : array();
		foreach ( $defaults as $key => $value ) {
			// Keep the fallback when a value has the wrong shape.
			if ( is_array( $fallback[ $key ] ) !== is_array( $value ) || ( ! is_array( $value ) && ! is_scalar( $value ) ) ) {
				unset( $defaults[ $key ] );
			}
		}
		$defaults['id'] = '';
		return array_merge( $fallback, $defaults );
	}

	/**
	 * Badge and label of a schedule's last run: [badge style, label].
	 *
	 * @param string $status Last status.
	 * @return array{0: string, 1: string}
	 */
	private static function status_badge( string $status ): array {
		switch ( $status ) {
			case 'done':
			case 'ok':
			case 'success':
				return array( 'ok', __( 'Done', 'symelo-backups-and-migration' ) );
			case 'warning':
				return array( 'warn', __( 'Done with warnings', 'symelo-backups-and-migration' ) );
			case 'running':
				return array( 'info', __( 'Running', 'symelo-backups-and-migration' ) );
			case 'skipped':
				return array( 'warn', __( 'Skipped', 'symelo-backups-and-migration' ) );
			case 'cancelled':
				return array( 'muted', __( 'Cancelled', 'symelo-backups-and-migration' ) );
			case 'failed':
			case 'error':
				return array( 'bad', __( 'Failed', 'symelo-backups-and-migration' ) );
		}
		return array( 'muted', __( 'Unknown', 'symelo-backups-and-migration' ) );
	}

	/**
	 * Render the tab.
	 */
	public function render(): void {
		$edit      = Ui::query( 'schedule' );
		$schedules = array_values( array_filter( (array) $this->plugin->schedules()->all(), 'is_array' ) );
		?>
		<div class="symelo-intro">
			<h2><?php esc_html_e( 'Automatic backups', 'symelo-backups-and-migration' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: %s: timezone, e.g. "Europe/Berlin" */
					esc_html__( 'Schedules make backups for you. Times are in the site\'s timezone (%s). WordPress starts them when the site gets visits, so on very quiet sites a backup can start a few minutes late.', 'symelo-backups-and-migration' ),
					esc_html( wp_timezone_string() )
				);
				?>
			</p>
		</div>
		<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'WP-Cron is turned off on this site (DISABLE_WP_CRON). Make sure your server calls wp-cron.php every few minutes, otherwise schedules don\'t run.', 'symelo-backups-and-migration' ); ?></p></div>
		<?php endif; ?>
		<?php

		if ( '' !== $edit && 'new' !== $edit ) {
			$schedule = $this->plugin->schedules()->get( $edit );
			echo '<p><a href="' . esc_url( Ui::url( array( 'tab' => 'schedules' ) ) ) . '">&larr; ' . esc_html__( 'All schedules', 'symelo-backups-and-migration' ) . '</a></p>';
			if ( ! is_array( $schedule ) ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html__( 'That schedule doesn\'t exist any more.', 'symelo-backups-and-migration' ) . '</p></div>';
				return;
			}
			$this->render_form( array_merge( $this->defaults(), $schedule ) );
			return;
		}

		$open = 'new' === $edit || ! $schedules;
		if ( $schedules ) {
			$this->render_list( $schedules );
		} else {
			echo '<p class="symelo-empty">' . esc_html__( 'No schedules yet, so backups only happen when you click "Back up now". Add one below.', 'symelo-backups-and-migration' ) . '</p>';
		}
		?>
		<?php
		$new_url = Ui::url(
			array(
				'tab'      => 'schedules',
				'schedule' => 'new',
			)
		) . '#symelo-schedule-new';
		?>
		<p<?php echo $open ? ' hidden' : ''; ?>>
			<a class="button button-primary" href="<?php echo esc_url( $new_url ); ?>" data-reveal="#symelo-schedule-new"><?php esc_html_e( 'Add schedule', 'symelo-backups-and-migration' ); ?></a>
		</p>
		<div id="symelo-schedule-new"<?php echo $open ? '' : ' hidden'; ?>>
			<?php $this->render_form( $this->defaults() ); ?>
		</div>
		<?php
	}

	/**
	 * Schedules table.
	 *
	 * @param array<int, array<string, mixed>> $schedules Schedules.
	 */
	private function render_list( array $schedules ): void {
		$names = BackupsTab::location_names( $this->plugin );
		?>
		<table class="widefat striped symelo-table symelo-table--stack">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Schedule', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'When', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Backs up', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Next run', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last run', 'symelo-backups-and-migration' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'symelo-backups-and-migration' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $schedules as $schedule ) : ?>
					<?php
					$id       = Ui::id( $schedule['id'] ?? '' );
					$enabled  = ! empty( $schedule['enabled'] );
					$next     = (int) ( $schedule['next_run'] ?? 0 );
					$last     = (int) ( $schedule['last_run'] ?? 0 );
					$status   = sanitize_key( (string) ( $schedule['last_status'] ?? '' ) );
					$error    = trim( (string) ( $schedule['last_error'] ?? '' ) );
					$last_job = Ui::id( $schedule['last_job'] ?? '' );
					$where    = array();
					$edit_url = Ui::url(
						array(
							'tab'      => 'schedules',
							'schedule' => $id,
						)
					);
					foreach ( (array) ( $schedule['destinations'] ?? array() ) as $destination ) {
						$where[] = $names[ (string) $destination ] ?? (string) $destination;
					}
					?>
					<tr>
						<td data-label="<?php esc_attr_e( 'Schedule', 'symelo-backups-and-migration' ); ?>">
							<strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( '' !== (string) ( $schedule['label'] ?? '' ) ? (string) $schedule['label'] : self::describe( $schedule ) ); ?></a></strong>
							<?php echo wp_kses( $enabled ? '' : ' ' . Ui::badge( 'muted', __( 'Off', 'symelo-backups-and-migration' ) ), Ui::allowed_html() ); ?>
						</td>
						<td data-label="<?php esc_attr_e( 'When', 'symelo-backups-and-migration' ); ?>">
							<?php echo esc_html( self::describe( $schedule ) ); ?>
							<span class="description symelo-block">
								<?php
								if ( 'full' === ( $schedule['type'] ?? '' ) ) {
									esc_html_e( 'Full backups', 'symelo-backups-and-migration' );
								} else {
									/* translators: %d: number of days */
									echo esc_html( sprintf( _n( 'Incremental, full every %d day', 'Incremental, full every %d days', max( 1, (int) ( $schedule['full_every'] ?? 7 ) ), 'symelo-backups-and-migration' ), max( 1, (int) ( $schedule['full_every'] ?? 7 ) ) ) );
								}
								?>
							</span>
						</td>
						<td data-label="<?php esc_attr_e( 'Backs up', 'symelo-backups-and-migration' ); ?>">
							<?php echo esc_html( implode( ', ', array_map( array( Ui::class, 'component_label' ), array_map( 'strval', (array) ( $schedule['components'] ?? array() ) ) ) ) ); ?>
							<span class="description symelo-block">
								<?php
								/* translators: %s: list of places */
								echo esc_html( sprintf( __( 'To: %s', 'symelo-backups-and-migration' ), $where ? implode( ', ', $where ) : __( 'This server', 'symelo-backups-and-migration' ) ) );
								?>
							</span>
							<span class="description symelo-block"><?php echo esc_html( self::describe_keep( $schedule ) ); ?></span>
						</td>
						<td data-label="<?php esc_attr_e( 'Next run', 'symelo-backups-and-migration' ); ?>">
							<?php
							if ( $enabled && $next > 0 ) {
								echo esc_html( Ui::time( $next ) ) . '<span class="description symelo-block">' . esc_html( Ui::relative( $next ) ) . '</span>';
							} else {
								echo '—';
							}
							?>
						</td>
						<td data-label="<?php esc_attr_e( 'Last run', 'symelo-backups-and-migration' ); ?>">
							<?php
							if ( $last > 0 ) {
								echo esc_html( Ui::time( $last ) ) . ' ';
							} elseif ( '' === $status ) {
								esc_html_e( 'Not yet', 'symelo-backups-and-migration' );
							}
							if ( '' !== $status ) {
								$badge = self::status_badge( $status );
								echo wp_kses( Ui::badge( $badge[0], $badge[1] ), Ui::allowed_html() );
							}
							if ( '' !== $error ) {
								printf(
									'<span class="%1$s symelo-block">%2$s</span>',
									esc_attr( 'failed' === $status || 'error' === $status ? 'symelo-inline-error' : 'description' ),
									esc_html( $error )
								);
							}
							if ( '' !== $last_job ) {
								echo wp_kses( '<span class="symelo-block">' . JobView::log_link( $last_job ) . '</span>', Ui::allowed_html() );
							}
							?>
						</td>
						<td class="symelo-actions">
							<div class="symelo-row-actions">
								<?php Ui::form( 'run_schedule', 'symelo-inline-form' ); ?>
									<?php Ui::hidden( 'schedule', $id ); ?>
									<button type="submit" class="button button-primary"><?php esc_html_e( 'Run now', 'symelo-backups-and-migration' ); ?></button>
								</form>
								<a class="button" href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'symelo-backups-and-migration' ); ?></a>
								<?php Ui::form( 'toggle_schedule', 'symelo-inline-form' ); ?>
									<?php Ui::hidden( 'schedule', $id ); ?>
									<button type="submit" class="button"><?php echo esc_html( $enabled ? __( 'Turn off', 'symelo-backups-and-migration' ) : __( 'Turn on', 'symelo-backups-and-migration' ) ); ?></button>
								</form>
								<?php Ui::form( 'delete_schedule', 'symelo-inline-form', __( 'Delete this schedule? Backups it made are kept.', 'symelo-backups-and-migration' ) ); ?>
									<?php Ui::hidden( 'schedule', $id ); ?>
									<button type="submit" class="button symelo-button-danger"><?php esc_html_e( 'Delete', 'symelo-backups-and-migration' ); ?></button>
								</form>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * "Every day at 3:00 am".
	 *
	 * @param array<string, mixed> $schedule Schedule.
	 */
	private static function describe( array $schedule ): string {
		global $wp_locale;

		$time = self::time_label( (string) ( $schedule['time'] ?? '03:00' ) );
		switch ( $schedule['frequency'] ?? 'daily' ) {
			case 'hourly':
				/* translators: %s: minutes past the hour, e.g. "15" */
				return sprintf( __( 'Every hour at minute %s', 'symelo-backups-and-migration' ), substr( (string) ( $schedule['time'] ?? '00:00' ), 3, 2 ) );
			case 'every6h':
				/* translators: %s: time of day */
				return sprintf( __( 'Every 6 hours from %s', 'symelo-backups-and-migration' ), $time );
			case 'every12h':
				/* translators: %s: time of day */
				return sprintf( __( 'Every 12 hours from %s', 'symelo-backups-and-migration' ), $time );
			case 'weekly':
				$day = $wp_locale ? $wp_locale->get_weekday( max( 0, min( 6, (int) ( $schedule['weekday'] ?? 1 ) ) ) ) : '';
				/* translators: 1: weekday, 2: time of day */
				return sprintf( __( 'Every %1$s at %2$s', 'symelo-backups-and-migration' ), $day, $time );
			case 'monthly':
				/* translators: 1: day of the month, 2: time of day */
				return sprintf( __( 'Monthly on day %1$d at %2$s', 'symelo-backups-and-migration' ), max( 1, min( 28, (int) ( $schedule['monthday'] ?? 1 ) ) ), $time );
		}
		/* translators: %s: time of day */
		return sprintf( __( 'Every day at %s', 'symelo-backups-and-migration' ), $time );
	}

	/**
	 * How many backups a schedule keeps.
	 *
	 * @param array<string, mixed> $schedule Schedule.
	 */
	private static function describe_keep( array $schedule ): string {
		$keep = (int) ( $schedule['keep'] ?? 0 );
		$days = (int) ( $schedule['keep_days'] ?? 0 );
		if ( $keep > 0 && $days > 0 ) {
			/* translators: 1: number of backups, 2: number of days */
			return sprintf( __( 'Keeps the newest %1$d, for up to %2$d days', 'symelo-backups-and-migration' ), $keep, $days );
		}
		if ( $keep > 0 ) {
			/* translators: %d: number of backups */
			return sprintf( _n( 'Keeps the newest %d', 'Keeps the newest %d', $keep, 'symelo-backups-and-migration' ), $keep );
		}
		if ( $days > 0 ) {
			/* translators: %d: number of days */
			return sprintf( _n( 'Keeps them for %d day', 'Keeps them for %d days', $days, 'symelo-backups-and-migration' ), $days );
		}
		return __( 'Keeps all of them', 'symelo-backups-and-migration' );
	}

	/**
	 * "HH:MM" in the site's time format.
	 *
	 * @param string $time Time.
	 */
	private static function time_label( string $time ): string {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', $time, $match ) ) {
			return $time;
		}
		return (string) wp_date( (string) get_option( 'time_format' ), (int) gmmktime( (int) $match[1], (int) $match[2], 0, 1, 1, 2000 ), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Add/edit form.
	 *
	 * @param array<string, mixed> $schedule Schedule (or defaults).
	 */
	private function render_form( array $schedule ): void {
		global $wp_locale;

		$id           = Ui::id( $schedule['id'] ?? '' );
		$is_new       = '' === $id;
		$prefix       = 'symelo-schedule-' . ( $is_new ? 'new' : $id );
		$destinations = $this->plugin->destinations()->all();
		$chosen       = array_map( 'strval', (array) $schedule['destinations'] );
		?>
		<div class="symelo-card">
			<h2><?php echo esc_html( $is_new ? __( 'New schedule', 'symelo-backups-and-migration' ) : __( 'Edit schedule', 'symelo-backups-and-migration' ) ); ?></h2>
			<?php Ui::form( 'save_schedule', 'symelo-show-scope' ); ?>
				<?php Ui::hidden( 'schedule', $is_new ? 'new' : $id ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $prefix ); ?>-label"><?php esc_html_e( 'Name', 'symelo-backups-and-migration' ); ?></label></th>
						<td><input type="text" class="regular-text" id="<?php echo esc_attr( $prefix ); ?>-label" name="label" maxlength="100" value="<?php echo esc_attr( (string) $schedule['label'] ); ?>" placeholder="<?php esc_attr_e( 'Optional, e.g. "Nightly"', 'symelo-backups-and-migration' ); ?>"></td>
					</tr>
					<tr data-key="frequency">
						<th scope="row"><label for="<?php echo esc_attr( $prefix ); ?>-frequency"><?php esc_html_e( 'How often', 'symelo-backups-and-migration' ); ?></label></th>
						<td>
							<select id="<?php echo esc_attr( $prefix ); ?>-frequency" name="frequency">
								<?php foreach ( self::frequencies() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( (string) $schedule['frequency'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr data-key="weekday" data-show-if="<?php echo esc_attr( (string) wp_json_encode( array( 'frequency' => 'weekly' ) ) ); ?>">
						<th scope="row"><label for="<?php echo esc_attr( $prefix ); ?>-weekday"><?php esc_html_e( 'Day of the week', 'symelo-backups-and-migration' ); ?></label></th>
						<td>
							<select id="<?php echo esc_attr( $prefix ); ?>-weekday" name="weekday">
								<?php for ( $day = 0; $day < 7; $day++ ) : ?>
									<option value="<?php echo esc_attr( (string) $day ); ?>" <?php selected( (int) $schedule['weekday'], $day ); ?>><?php echo esc_html( $wp_locale ? $wp_locale->get_weekday( $day ) : (string) $day ); ?></option>
								<?php endfor; ?>
							</select>
						</td>
					</tr>
					<tr data-key="monthday" data-show-if="<?php echo esc_attr( (string) wp_json_encode( array( 'frequency' => 'monthly' ) ) ); ?>">
						<th scope="row"><label for="<?php echo esc_attr( $prefix ); ?>-monthday"><?php esc_html_e( 'Day of the month', 'symelo-backups-and-migration' ); ?></label></th>
						<td>
							<input type="number" class="small-text" id="<?php echo esc_attr( $prefix ); ?>-monthday" name="monthday" min="1" max="28" value="<?php echo esc_attr( (string) (int) $schedule['monthday'] ); ?>">
							<p class="description"><?php esc_html_e( '1 to 28, so the day exists in every month.', 'symelo-backups-and-migration' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $prefix ); ?>-time"><?php esc_html_e( 'Time', 'symelo-backups-and-migration' ); ?></label></th>
						<td>
							<input type="time" id="<?php echo esc_attr( $prefix ); ?>-time" name="time" value="<?php echo esc_attr( (string) $schedule['time'] ); ?>" step="60">
							<p class="description"><?php esc_html_e( 'A quiet time of day is best. For hourly backups only the minutes count; every 6 or 12 hours counts from this time.', 'symelo-backups-and-migration' ); ?></p>
						</td>
					</tr>
					<tr data-key="type">
						<th scope="row"><?php esc_html_e( 'Type', 'symelo-backups-and-migration' ); ?></th>
						<td>
							<div class="symelo-options">
								<label class="symelo-option">
									<input type="radio" name="type" value="incremental" <?php checked( 'full' !== $schedule['type'] ); ?>>
									<span>
										<strong><?php esc_html_e( 'Incremental (recommended)', 'symelo-backups-and-migration' ); ?></strong>
										<span class="description"><?php esc_html_e( 'Saves only the files that changed since the last backup, which is fast and small, and makes a full backup now and then. The database is always saved in full.', 'symelo-backups-and-migration' ); ?></span>
									</span>
								</label>
								<label class="symelo-option">
									<input type="radio" name="type" value="full" <?php checked( 'full', $schedule['type'] ); ?>>
									<span>
										<strong><?php esc_html_e( 'Full every time', 'symelo-backups-and-migration' ); ?></strong>
										<span class="description"><?php esc_html_e( 'Every backup stands on its own. Uses more time and space.', 'symelo-backups-and-migration' ); ?></span>
									</span>
								</label>
							</div>
						</td>
					</tr>
					<tr data-key="full_every" data-show-if="<?php echo esc_attr( (string) wp_json_encode( array( 'type' => 'incremental' ) ) ); ?>">
						<th scope="row"><label for="<?php echo esc_attr( $prefix ); ?>-full-every"><?php esc_html_e( 'Full backup every', 'symelo-backups-and-migration' ); ?></label></th>
						<td>
							<input type="number" class="small-text" id="<?php echo esc_attr( $prefix ); ?>-full-every" name="full_every" min="1" max="365" value="<?php echo esc_attr( (string) max( 1, (int) $schedule['full_every'] ) ); ?>"> <?php esc_html_e( 'days', 'symelo-backups-and-migration' ); ?>
							<p class="description"><?php esc_html_e( 'Restoring an incremental backup needs the full backup it builds on, so those are kept too.', 'symelo-backups-and-migration' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'What to back up', 'symelo-backups-and-migration' ); ?></th>
						<td><?php Ui::component_checkboxes( 'components', array_map( 'strval', (array) $schedule['components'] ), array(), false ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Where to keep it', 'symelo-backups-and-migration' ); ?></th>
						<td>
							<div class="symelo-choices">
								<?php foreach ( $destinations as $destination_id => $config ) : ?>
									<?php if ( 'local' === $destination_id ) : ?>
										<label class="symelo-choice">
											<input type="checkbox" checked disabled>
											<span><strong><?php esc_html_e( 'This server', 'symelo-backups-and-migration' ); ?></strong><span class="description"><?php esc_html_e( 'Always', 'symelo-backups-and-migration' ); ?></span></span>
										</label>
										<?php
										continue;
									endif;
									$type = $this->plugin->registry()->get( $config->type() );
									?>
									<label class="symelo-choice">
										<input type="checkbox" name="destinations[]" value="<?php echo esc_attr( (string) $destination_id ); ?>" <?php checked( in_array( (string) $destination_id, $chosen, true ) ); ?>>
										<span>
											<strong><?php echo esc_html( '' !== $config->label() ? $config->label() : (string) $destination_id ); ?></strong>
											<?php if ( $type ) : ?>
												<span class="description">
													<?php
													/* translators: %s: destination type, e.g. Amazon S3 */
													echo esc_html( $config->enabled() ? $type->label() : sprintf( __( '%s (turned off: skipped until you turn it on)', 'symelo-backups-and-migration' ), $type->label() ) );
													?>
												</span>
											<?php endif; ?>
										</span>
									</label>
								<?php endforeach; ?>
							</div>
							<?php if ( count( $destinations ) < 2 ) : ?>
								<p class="description">
									<?php esc_html_e( 'Only this server so far.', 'symelo-backups-and-migration' ); ?>
									<a href="<?php echo esc_url( Ui::url( array( 'tab' => 'destinations' ) ) ); ?>" data-tab-link="destinations"><?php esc_html_e( 'Add a destination', 'symelo-backups-and-migration' ); ?></a>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'How many to keep', 'symelo-backups-and-migration' ); ?></th>
						<td>
							<p class="symelo-inline-fields symelo-inline-fields--flush">
								<label><?php esc_html_e( 'Keep the newest', 'symelo-backups-and-migration' ); ?> <input type="number" class="small-text" name="keep" min="0" max="1000" value="<?php echo esc_attr( (string) (int) $schedule['keep'] ); ?>"> <?php esc_html_e( 'backups', 'symelo-backups-and-migration' ); ?></label>
								<label><?php esc_html_e( 'and delete them after', 'symelo-backups-and-migration' ); ?> <input type="number" class="small-text" name="keep_days" min="0" max="3650" value="<?php echo esc_attr( (string) (int) $schedule['keep_days'] ); ?>"> <?php esc_html_e( 'days', 'symelo-backups-and-migration' ); ?></label>
							</p>
							<p class="description"><?php esc_html_e( '0 means no limit. Older backups from this schedule are removed after each new one.', 'symelo-backups-and-migration' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Status', 'symelo-backups-and-migration' ); ?></th>
						<td><?php Ui::checkbox( 'enabled', ! empty( $schedule['enabled'] ), __( 'On', 'symelo-backups-and-migration' ) ); ?></td>
					</tr>
				</table>
				<p class="symelo-button-row">
					<button type="submit" class="button button-primary"><?php echo esc_html( $is_new ? __( 'Add schedule', 'symelo-backups-and-migration' ) : __( 'Save schedule', 'symelo-backups-and-migration' ) ); ?></button>
					<?php if ( ! $is_new ) : ?>
						<a href="<?php echo esc_url( Ui::url( array( 'tab' => 'schedules' ) ) ); ?>"><?php esc_html_e( 'Cancel', 'symelo-backups-and-migration' ); ?></a>
					<?php endif; ?>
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
	 * Add or update a schedule.
	 */
	public function handle_save_schedule(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_save_schedule' );

		$id     = Request::id( 'schedule' );
		$is_new = '' === $id || 'new' === $id;
		$retry  = array( 'schedule' => $is_new ? 'new' : $id );
		$known  = array_map( 'strval', array_keys( $this->plugin->destinations()->all() ) );
		$time   = Request::text( 'time', 8 );

		$raw = array(
			'label'        => Request::text( 'label', 100 ),
			'enabled'      => Request::flag( 'enabled' ),
			'frequency'    => in_array( Request::text( 'frequency', 20 ), self::FREQUENCIES, true ) ? Request::text( 'frequency', 20 ) : 'daily',
			'time'         => preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', substr( $time, 0, 5 ) ) ? substr( $time, 0, 5 ) : '03:00',
			'weekday'      => max( 0, min( 6, Request::int( 'weekday', 1 ) ) ),
			'monthday'     => max( 1, min( 28, Request::int( 'monthday', 1 ) ) ),
			'type'         => 'full' === Request::text( 'type', 20 ) ? 'full' : 'incremental',
			'full_every'   => max( 1, min( 365, Request::int( 'full_every', 7 ) ) ),
			'components'   => Request::components( 'components' ),
			'destinations' => array_values( array_diff( array_intersect( Request::ids( 'destinations' ), $known ), array( 'local' ) ) ),
			'keep'         => max( 0, min( 1000, Request::int( 'keep', 10 ) ) ),
			'keep_days'    => max( 0, min( 3650, Request::int( 'keep_days', 0 ) ) ),
		);

		if ( ! $raw['components'] ) {
			Notices::flash( 'error', __( 'Choose at least one thing to back up.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'schedules', $retry );
		}

		$result = $this->plugin->schedules()->save( $is_new ? null : $id, $raw );
		if ( is_wp_error( $result ) ) {
			Notices::flash( 'error', $result->get_error_message() );
			Admin::to_tab( 'schedules', $retry );
		}

		Notices::flash( 'success', $is_new ? __( 'Schedule added.', 'symelo-backups-and-migration' ) : __( 'Schedule saved.', 'symelo-backups-and-migration' ) );
		Admin::to_tab( 'schedules' );
	}

	/**
	 * Delete a schedule.
	 */
	public function handle_delete_schedule(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_delete_schedule' );

		$id = Request::id( 'schedule' );
		if ( '' !== $id ) {
			$this->plugin->schedules()->delete( $id );
			Notices::flash( 'success', __( 'Schedule deleted. The backups it made are kept.', 'symelo-backups-and-migration' ) );
		}
		Admin::to_tab( 'schedules' );
	}

	/**
	 * Turn a schedule on or off.
	 */
	public function handle_toggle_schedule(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_toggle_schedule' );

		$id       = Request::id( 'schedule' );
		$schedule = '' !== $id ? $this->plugin->schedules()->get( $id ) : null;
		if ( ! is_array( $schedule ) ) {
			Notices::flash( 'error', __( 'That schedule doesn\'t exist any more.', 'symelo-backups-and-migration' ) );
			Admin::to_tab( 'schedules' );
		}

		$raw            = array_intersect_key( $schedule, array_flip( self::EDITABLE ) );
		$raw['enabled'] = empty( $schedule['enabled'] );
		$result         = $this->plugin->schedules()->save( $id, $raw );
		if ( is_wp_error( $result ) ) {
			Notices::flash( 'error', $result->get_error_message() );
		} else {
			Notices::flash( 'success', $raw['enabled'] ? __( 'Schedule turned on.', 'symelo-backups-and-migration' ) : __( 'Schedule turned off.', 'symelo-backups-and-migration' ) );
		}
		Admin::to_tab( 'schedules' );
	}

	/**
	 * Run a schedule now.
	 */
	public function handle_run_schedule(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_run_schedule' );

		$id = Request::id( 'schedule' );
		Admin::started(
			'' !== $id ? $this->plugin->schedules()->run_now( $id ) : null,
			__( 'Backup started. It runs in the background, so you can close this page.', 'symelo-backups-and-migration' ),
			'schedules'
		);
	}
}
