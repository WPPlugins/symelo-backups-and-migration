<?php
/**
 * Settings tab.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Database\WpDb;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Format\Dumper;
use Symelo\Backups\Plugin;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Updates\PreUpdate;

defined( 'ABSPATH' ) || exit;

/**
 * One form per section of Settings::SECTIONS, each with its own handler,
 * plus the encryption password.
 */
final class SettingsTab {

	const MIN_PASSWORD = 8;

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
	 * Register form handlers: save_{section} for each settings section.
	 */
	public function register(): void {
		foreach ( array_keys( Settings::SECTIONS ) as $section ) {
			add_action(
				'admin_post_symelo_backups_save_' . $section,
				function () use ( $section ) {
					$this->handle_save( $section );
				}
			);
		}
		add_action( 'admin_post_symelo_backups_remove_password', array( $this, 'handle_remove_password' ) );
	}

	/**
	 * Section titles (also the in-page navigation).
	 *
	 * @return array<string, string>
	 */
	private static function titles(): array {
		return array(
			'content'       => __( 'What to back up', 'symelo-backups-and-migration' ),
			'security'      => __( 'Encryption', 'symelo-backups-and-migration' ),
			'retention'     => __( 'Retention', 'symelo-backups-and-migration' ),
			'notifications' => __( 'Notifications', 'symelo-backups-and-migration' ),
			'updates'       => __( 'Before updates', 'symelo-backups-and-migration' ),
			'advanced'      => __( 'Advanced', 'symelo-backups-and-migration' ),
		);
	}

	/**
	 * Render the tab.
	 */
	public function render(): void {
		?>
		<nav class="symelo-subnav" aria-label="<?php esc_attr_e( 'Settings sections', 'symelo-backups-and-migration' ); ?>">
			<?php foreach ( self::titles() as $section => $title ) : ?>
				<a href="#symelo-settings-<?php echo esc_attr( $section ); ?>"><?php echo esc_html( $title ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
		$this->render_content();
		$this->render_security();
		$this->render_retention();
		$this->render_notifications();
		$this->render_updates();
		$this->render_advanced();
	}

	/**
	 * Opening of a section form.
	 *
	 * @param string $section Section.
	 */
	private function open( string $section ): void {
		Ui::form( 'save_' . $section, 'symelo-card symelo-settings-section' . ( 'content' === $section ? ' symelo-show-scope' : '' ) );
		echo '<h2 id="symelo-settings-' . esc_attr( $section ) . '">' . esc_html( self::titles()[ $section ] ) . '</h2>';
	}

	/**
	 * Save button and the end of a section form.
	 */
	private function close(): void {
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'symelo-backups-and-migration' ) . '</button></p></form>';
	}

	/**
	 * What to back up: components, exclusions, tables.
	 */
	private function render_content(): void {
		$settings = $this->plugin->settings();
		$tables   = (string) $settings->get( 'tables' );
		$list     = $this->table_list();
		$custom   = array_map( 'strval', (array) $settings->get( 'custom_tables' ) );
		$prefix   = $this->prefix();
		$this->open( 'content' );
		?>
		<p class="description"><?php esc_html_e( 'Used by "Back up now" and new schedules. Each schedule keeps its own choice.', 'symelo-backups-and-migration' ); ?></p>
		<?php Ui::component_checkboxes( 'components', array_map( 'strval', (array) $settings->get( 'components' ) ) ); ?>

		<p class="description"><?php esc_html_e( 'wp-config.php is never backed up: it holds the database password and the security keys of your site. A restore or import keeps the current file of the site it runs on.', 'symelo-backups-and-migration' ); ?></p>

		<h3><?php esc_html_e( 'Leave out', 'symelo-backups-and-migration' ); ?></h3>
		<p>
			<label for="symelo-exclude-paths"><strong><?php esc_html_e( 'Folders and files', 'symelo-backups-and-migration' ); ?></strong></label>
			<textarea id="symelo-exclude-paths" name="exclude_paths" class="large-text code" rows="8" spellcheck="false"><?php echo esc_textarea( implode( "\n", array_map( 'strval', (array) $settings->get( 'exclude_paths' ) ) ) ); ?></textarea>
			<span class="description">
				<?php
				if ( '' === Fs::core_dir() ) {
					esc_html_e( 'One per line, relative to the WordPress folder. * matches anything, so */node_modules leaves out every node_modules folder. The defaults skip caches and other backup plugins\' archives.', 'symelo-backups-and-migration' );
				} else {
					echo esc_html(
						sprintf(
							/* translators: %s: folder path */
							__( 'One per line, relative to %s (the folder that holds WordPress and wp-content on this site). * matches anything, so */node_modules leaves out every node_modules folder. The defaults skip caches and other backup plugins\' archives.', 'symelo-backups-and-migration' ),
							Fs::root()
						)
					);
				}
				?>
			</span>
		</p>
		<p class="symelo-js-only">
			<button type="button" class="button" data-fill="#symelo-exclude-paths" data-value="<?php echo esc_attr( implode( "\n", Settings::DEFAULT_EXCLUDES ) ); ?>"><?php esc_html_e( 'Use the defaults', 'symelo-backups-and-migration' ); ?></button>
		</p>
		<p class="symelo-inline-fields symelo-inline-fields--flush">
			<label><?php esc_html_e( 'File types', 'symelo-backups-and-migration' ); ?> <input type="text" class="regular-text" name="exclude_extensions" value="<?php echo esc_attr( implode( ', ', array_map( 'strval', (array) $settings->get( 'exclude_extensions' ) ) ) ); ?>" placeholder="log, tmp" spellcheck="false"></label>
			<label><?php esc_html_e( 'Files larger than', 'symelo-backups-and-migration' ); ?> <input type="number" class="small-text" name="exclude_larger_than" min="0" max="1048576" value="<?php echo esc_attr( (string) (int) $settings->get( 'exclude_larger_than' ) ); ?>"> MB</label>
		</p>
		<p class="description"><?php esc_html_e( 'File types are extensions without the dot, separated by commas. A size of 0 means no limit.', 'symelo-backups-and-migration' ); ?></p>

		<h3><?php esc_html_e( 'Database tables', 'symelo-backups-and-migration' ); ?></h3>
		<div class="symelo-options" data-key="tables">
			<?php
			$modes = array(
				/* translators: %s: table prefix, e.g. "wp_" */
				'prefix' => array( sprintf( __( 'This site\'s tables (starting with %s)', 'symelo-backups-and-migration' ), $prefix ), __( 'Recommended. Tables from other software in the same database are left out.', 'symelo-backups-and-migration' ) ),
				'all'    => array( __( 'All tables in the database', 'symelo-backups-and-migration' ), __( 'Includes tables that don\'t belong to WordPress.', 'symelo-backups-and-migration' ) ),
				'custom' => array( __( 'Only the tables I choose', 'symelo-backups-and-migration' ), __( 'For special setups. Leaving out WordPress tables can make a restore incomplete.', 'symelo-backups-and-migration' ) ),
			);
			foreach ( $modes as $value => $text ) :
				?>
				<label class="symelo-option">
					<input type="radio" name="tables" value="<?php echo esc_attr( $value ); ?>" <?php checked( $tables, $value ); ?>>
					<span><strong><?php echo esc_html( $text[0] ); ?></strong><span class="description"><?php echo esc_html( $text[1] ); ?></span></span>
				</label>
			<?php endforeach; ?>
		</div>
		<div class="symelo-custom-tables" data-show-if="<?php echo esc_attr( (string) wp_json_encode( array( 'tables' => 'custom' ) ) ); ?>">
			<?php if ( null !== $list ) : ?>
				<p class="description"><?php esc_html_e( 'Choose the tables to back up:', 'symelo-backups-and-migration' ); ?></p>
				<div class="symelo-table-list">
					<?php foreach ( $list as $table ) : ?>
						<?php
						$name    = (string) ( $table['name'] ?? '' );
						$checked = $custom ? in_array( $name, $custom, true ) : 0 === strpos( $name, $prefix );
						$details = 'view' === ( $table['type'] ?? '' ) ? __( 'view', 'symelo-backups-and-migration' ) : Ui::bytes( (int) ( $table['bytes'] ?? 0 ) );
						?>
						<label><input type="checkbox" name="custom_tables[]" value="<?php echo esc_attr( $name ); ?>" <?php checked( $checked ); ?>> <code><?php echo esc_html( $name ); ?></code> <span class="description"><?php echo esc_html( $details ); ?></span></label>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<p>
					<label for="symelo-custom-tables"><strong><?php esc_html_e( 'Tables to back up', 'symelo-backups-and-migration' ); ?></strong></label>
					<textarea id="symelo-custom-tables" name="custom_tables" class="large-text code" rows="6" spellcheck="false"><?php echo esc_textarea( implode( "\n", $custom ) ); ?></textarea>
					<span class="description"><?php esc_html_e( 'One table name per line.', 'symelo-backups-and-migration' ); ?></span>
				</p>
			<?php endif; ?>
		</div>
		<?php
		$this->close();
	}

	/**
	 * The table prefix backups use (the network's base prefix on multisite).
	 */
	private function prefix(): string {
		global $wpdb;
		return (string) $wpdb->base_prefix;
	}

	/**
	 * Tables in the database, or null when they can't be listed here.
	 *
	 * @return array<int, array<string, mixed>>|null
	 */
	private function table_list(): ?array {
		if ( ! class_exists( WpDb::class ) || ! class_exists( Dumper::class ) ) {
			return null;
		}
		try {
			$tables = Dumper::tables( new WpDb(), $this->prefix(), 'all', array() );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_array( $tables ) ? array_values( array_filter( $tables, 'is_array' ) ) : null;
	}

	/**
	 * Encryption mode and password.
	 */
	private function render_security(): void {
		$all  = $this->plugin->settings()->all();
		$mode = (string) $all['encryption'];
		$has  = ! empty( $all['has_encryption_password'] );
		$this->open( 'security' );
		?>
		<p><?php esc_html_e( 'Encrypted backups can only be opened with your password, so a leaked or stolen backup reveals nothing. They are encrypted before they leave this server.', 'symelo-backups-and-migration' ); ?></p>
		<div class="symelo-options">
			<?php
			$modes = array(
				'off'      => array( __( 'Off', 'symelo-backups-and-migration' ), __( 'Backups can be opened with ordinary tools.', 'symelo-backups-and-migration' ) ),
				'database' => array( __( 'Encrypt the database', 'symelo-backups-and-migration' ), __( 'Protects user accounts, orders and settings. Other files stay readable.', 'symelo-backups-and-migration' ) ),
				'all'      => array( __( 'Encrypt everything', 'symelo-backups-and-migration' ), __( 'The database and all files. The safest choice when backups are stored with a cloud provider.', 'symelo-backups-and-migration' ) ),
			);
			foreach ( $modes as $value => $text ) :
				?>
				<label class="symelo-option">
					<input type="radio" name="encryption" value="<?php echo esc_attr( $value ); ?>" <?php checked( $mode, $value ); ?>>
					<span><strong><?php echo esc_html( $text[0] ); ?></strong><span class="description"><?php echo esc_html( $text[1] ); ?></span></span>
				</label>
			<?php endforeach; ?>
		</div>

		<h3><?php echo esc_html( $has ? __( 'Change the password', 'symelo-backups-and-migration' ) : __( 'Password', 'symelo-backups-and-migration' ) ); ?></h3>
		<?php if ( $has ) : ?>
			<p><?php echo wp_kses( Ui::badge( 'ok', __( 'A password is set', 'symelo-backups-and-migration' ) ), Ui::allowed_html() ); ?> <span class="description"><?php esc_html_e( 'Leave the fields blank to keep it.', 'symelo-backups-and-migration' ); ?></span></p>
		<?php elseif ( 'off' !== $mode ) : ?>
			<p class="symelo-inline-error"><?php esc_html_e( 'Encryption is chosen but no password is set, so backups are not encrypted yet.', 'symelo-backups-and-migration' ); ?></p>
		<?php endif; ?>
		<div class="symelo-callout symelo-callout--bad">
			<p><strong><?php esc_html_e( 'If you lose this password, your encrypted backups can\'t be restored by anyone, including us.', 'symelo-backups-and-migration' ); ?></strong> <?php esc_html_e( 'Save it in your password manager. You also need it to restore a backup on another site or server.', 'symelo-backups-and-migration' ); ?></p>
		</div>
		<p class="symelo-inline-fields symelo-inline-fields--flush symelo-password-pair">
			<label><?php esc_html_e( 'New password', 'symelo-backups-and-migration' ); ?> <input type="password" class="regular-text" name="password" value="" autocomplete="new-password" spellcheck="false" minlength="<?php echo esc_attr( (string) self::MIN_PASSWORD ); ?>"></label>
			<label><?php esc_html_e( 'Repeat it', 'symelo-backups-and-migration' ); ?> <input type="password" class="regular-text" name="password_confirm" value="" autocomplete="new-password" spellcheck="false"></label>
		</p>
		<p class="description">
			<?php
			/* translators: %d: minimum number of characters */
			echo esc_html( sprintf( __( 'At least %d characters; a long passphrase is best. Changing it applies to new backups only: older ones still need the password they were made with.', 'symelo-backups-and-migration' ), self::MIN_PASSWORD ) );
			?>
		</p>
		<p class="symelo-inline-error symelo-password-mismatch" hidden></p>
		<?php
		$this->close();

		if ( $has ) :
			?>
			<div class="symelo-card">
				<h3><?php esc_html_e( 'Remove the password', 'symelo-backups-and-migration' ); ?></h3>
				<p><?php esc_html_e( 'New backups are no longer encrypted. Existing encrypted backups keep needing the password, so don\'t forget it.', 'symelo-backups-and-migration' ); ?></p>
				<?php Ui::form( 'remove_password', '', __( 'Remove the encryption password? New backups won\'t be encrypted.', 'symelo-backups-and-migration' ) ); ?>
					<p><button type="submit" class="button symelo-button-danger"><?php esc_html_e( 'Remove password', 'symelo-backups-and-migration' ); ?></button></p>
				</form>
			</div>
			<?php
		endif;
	}

	/**
	 * Local copies.
	 */
	private function render_retention(): void {
		$settings = $this->plugin->settings();
		$this->open( 'retention' );
		?>
		<p><?php esc_html_e( 'How many backups stay on this server. Copies at destinations follow each schedule\'s own setting.', 'symelo-backups-and-migration' ); ?></p>
		<p class="symelo-inline-fields symelo-inline-fields--flush">
			<label><?php esc_html_e( 'Keep the newest', 'symelo-backups-and-migration' ); ?> <input type="number" class="small-text" name="keep_local" min="0" max="1000" value="<?php echo esc_attr( (string) (int) $settings->get( 'keep_local' ) ); ?>"> <?php esc_html_e( 'backups', 'symelo-backups-and-migration' ); ?></label>
			<label><?php esc_html_e( 'and delete them after', 'symelo-backups-and-migration' ); ?> <input type="number" class="small-text" name="keep_local_days" min="0" max="3650" value="<?php echo esc_attr( (string) (int) $settings->get( 'keep_local_days' ) ); ?>"> <?php esc_html_e( 'days', 'symelo-backups-and-migration' ); ?></label>
		</p>
		<p class="description"><?php esc_html_e( '0 means no limit. Backups take disk space, so keep only what you need; the full backups that newer incremental ones build on are kept automatically.', 'symelo-backups-and-migration' ); ?></p>
		<?php
		$free = \Symelo\Backups\Support\Storage::free_space();
		if ( null !== $free ) {
			/* translators: %s: free disk space */
			echo '<p class="description">' . esc_html( sprintf( __( 'Free disk space on this server: %s.', 'symelo-backups-and-migration' ), Ui::bytes( $free ) ) ) . '</p>';
		}
		$this->close();
	}

	/**
	 * Emails about backups.
	 */
	private function render_notifications(): void {
		$settings = $this->plugin->settings();
		$this->open( 'notifications' );
		Ui::checkbox( 'notify_failure', (bool) $settings->get( 'notify_failure' ), __( 'Email me when a backup fails', 'symelo-backups-and-migration' ) );
		Ui::checkbox( 'notify_success', (bool) $settings->get( 'notify_success' ), __( 'Also email me when a backup succeeds', 'symelo-backups-and-migration' ) );
		?>
		<p>
			<label for="symelo-notify-email"><strong><?php esc_html_e( 'Send to', 'symelo-backups-and-migration' ); ?></strong></label>
			<input type="text" class="regular-text" id="symelo-notify-email" name="notify_email" value="<?php echo esc_attr( (string) $settings->get( 'notify_email' ) ); ?>" spellcheck="false">
			<span class="description symelo-block"><?php esc_html_e( 'Separate several addresses with commas. Emails are sent with wp_mail(), so an SMTP plugin like Symelo SMTP improves delivery.', 'symelo-backups-and-migration' ); ?></span>
		</p>
		<?php
		$this->close();
	}

	/**
	 * Backups before plugin, theme and core updates.
	 */
	private function render_updates(): void {
		$settings = $this->plugin->settings();
		$this->open( 'updates' );
		Ui::checkbox( 'pre_update', (bool) $settings->get( 'pre_update' ), __( 'Back up before updates', 'symelo-backups-and-migration' ), __( 'Before WordPress updates a plugin, a theme or itself (also automatic updates), a quick backup of the database and of what is being updated is made, so a bad update can be undone. It adds a few seconds to each update.', 'symelo-backups-and-migration' ) );
		?>
		<p class="symelo-inline-fields">
			<label><?php esc_html_e( 'Keep the newest', 'symelo-backups-and-migration' ); ?> <input type="number" class="small-text" name="pre_update_keep" min="1" max="50" value="<?php echo esc_attr( (string) (int) $settings->get( 'pre_update_keep' ) ); ?>"> <?php esc_html_e( 'of these backups', 'symelo-backups-and-migration' ); ?></label>
			<span class="description"><?php esc_html_e( 'Plugins or themes updated together from Dashboard → Updates, or automatically in one go, count as one.', 'symelo-backups-and-migration' ); ?></span>
		</p>
		<?php
		$this->render_pre_update_last();
		$this->close();
	}

	/**
	 * The outcome of the last backup before an update.
	 */
	private function render_pre_update_last(): void {
		$last    = class_exists( PreUpdate::class ) && method_exists( PreUpdate::class, 'last' ) ? (array) PreUpdate::last() : array();
		$time    = (int) ( $last['time'] ?? 0 );
		$status  = (string) ( $last['status'] ?? '' );
		$message = trim( (string) ( $last['message'] ?? '' ) );
		if ( $time <= 0 ) {
			echo '<p class="description">' . esc_html__( 'No backup has been made before an update yet.', 'symelo-backups-and-migration' ) . '</p>';
			return;
		}

		$badges = array(
			'done'    => array( 'ok', __( 'Done', 'symelo-backups-and-migration' ) ),
			'skipped' => array( 'warn', __( 'Skipped', 'symelo-backups-and-migration' ) ),
			'failed'  => array( 'bad', __( 'Failed', 'symelo-backups-and-migration' ) ),
		);
		$badge  = $badges[ $status ] ?? array( 'muted', '' !== $status ? $status : __( 'Unknown', 'symelo-backups-and-migration' ) );
		?>
		<p class="symelo-pre-update-last">
			<?php
			printf(
				/* translators: 1: date and time, 2: relative time, e.g. "3 hours ago" */
				esc_html__( 'Last backup before an update: %1$s (%2$s)', 'symelo-backups-and-migration' ),
				esc_html( Ui::time( $time ) ),
				esc_html( Ui::relative( $time ) )
			);
			echo wp_kses( ' ' . Ui::badge( $badge[0], $badge[1] ), Ui::allowed_html() );
			?>
		</p>
		<?php if ( 'done' !== $status && '' !== $message ) : ?>
			<div class="symelo-callout symelo-callout--warn"><p><?php echo esc_html( $message ); ?></p></div>
		<?php elseif ( '' !== $message ) : ?>
			<p class="description"><?php echo esc_html( $message ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Speed, archive size, compression, uninstall.
	 */
	private function render_advanced(): void {
		$settings = $this->plugin->settings();
		$speed    = (string) $settings->get( 'speed' );
		$locked   = $settings->is_locked( 'speed' );
		$level    = (int) $settings->get( 'compression' );
		$this->open( 'advanced' );
		?>
		<h3><?php esc_html_e( 'Speed', 'symelo-backups-and-migration' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Backups run in short steps in the background. This sets how hard they may use the server.', 'symelo-backups-and-migration' ); ?></p>
		<?php if ( $locked ) : ?>
			<p class="description"><?php esc_html_e( 'Set by SYMELO_BACKUPS_SPEED in wp-config.php.', 'symelo-backups-and-migration' ); ?></p>
		<?php endif; ?>
		<div class="symelo-options">
			<?php
			$speeds = array(
				'fast'   => array( __( 'Fast', 'symelo-backups-and-migration' ), __( 'Long steps, one after another. For dedicated servers, or quiet times.', 'symelo-backups-and-migration' ) ),
				'normal' => array( __( 'Normal (recommended)', 'symelo-backups-and-migration' ), __( 'Steady work that pauses when the server is overloaded.', 'symelo-backups-and-migration' ) ),
				'gentle' => array( __( 'Gentle, for small servers', 'symelo-backups-and-migration' ), __( 'Short steps with pauses in between, and waits whenever the server is busy. Backups take longer, but visitors won\'t notice.', 'symelo-backups-and-migration' ) ),
			);
			foreach ( $speeds as $value => $text ) :
				?>
				<label class="symelo-option">
					<input type="radio" name="speed" value="<?php echo esc_attr( $value ); ?>" <?php checked( $speed, $value ); ?> <?php disabled( $locked ); ?>>
					<span><strong><?php echo esc_html( $text[0] ); ?></strong><span class="description"><?php echo esc_html( $text[1] ); ?></span></span>
				</label>
			<?php endforeach; ?>
		</div>

		<h3><?php esc_html_e( 'Archives', 'symelo-backups-and-migration' ); ?></h3>
		<p class="symelo-inline-fields symelo-inline-fields--flush">
			<label><?php esc_html_e( 'Split archives into parts of', 'symelo-backups-and-migration' ); ?> <input type="number" class="small-text" name="split_size" min="10" max="4096" value="<?php echo esc_attr( (string) (int) $settings->get( 'split_size' ) ); ?>"> MB</label>
		</p>
		<p class="description"><?php esc_html_e( 'Smaller parts upload more reliably to some destinations and fit email size limits. A single large file can still make a part bigger.', 'symelo-backups-and-migration' ); ?></p>
		<p class="symelo-quality">
			<label for="symelo-compression"><?php esc_html_e( 'Compression', 'symelo-backups-and-migration' ); ?></label>
			<input type="range" id="symelo-compression" name="compression" min="1" max="9" step="1" value="<?php echo esc_attr( (string) $level ); ?>" data-output="#symelo-compression-out">
			<output id="symelo-compression-out" for="symelo-compression"><?php echo esc_html( (string) $level ); ?></output>
		</p>
		<p class="description"><?php esc_html_e( '1 is fastest, 9 makes the smallest files. 6 is a good balance. Images and videos hardly shrink at any level.', 'symelo-backups-and-migration' ); ?></p>

		<h3><?php esc_html_e( 'When the plugin is deleted', 'symelo-backups-and-migration' ); ?></h3>
		<?php Ui::checkbox( 'delete_on_uninstall', (bool) $settings->get( 'delete_on_uninstall' ), __( 'Also delete its data', 'symelo-backups-and-migration' ), __( 'Removes the settings, schedules, destinations and sign-ins when you delete the plugin. Backups are never deleted: the ones on this server and at your destinations stay where they are, so you can still restore them.', 'symelo-backups-and-migration' ) ); ?>
		<?php
		$this->close();
	}

	/*
	 * ------------------------------------------------------------------
	 * Form handlers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Save one section.
	 *
	 * @param string $section Section from Settings::SECTIONS.
	 */
	public function handle_save( string $section ): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_save_' . $section );

		if ( ! isset( Settings::SECTIONS[ $section ] ) ) {
			Admin::to_tab( 'settings' );
		}

		$back   = Ui::url( array( 'tab' => 'settings' ) ) . '#symelo-settings-' . $section;
		$posted = array();
		foreach ( Settings::SECTIONS[ $section ] as $key ) {
			if ( Request::has( $key ) ) {
				$posted[ $key ] = Request::value( $key );
			}
		}

		$result   = Settings::sanitize_section( $section, $posted );
		$values   = $result['values'];
		$settings = $this->plugin->settings();

		if ( 'security' === $section ) {
			$password = Request::secret( 'password' );
			$confirm  = Request::secret( 'password_confirm' );
			if ( '' !== $password || '' !== $confirm ) {
				if ( $password !== $confirm ) {
					Notices::flash( 'error', __( 'The passwords don\'t match, so nothing was changed.', 'symelo-backups-and-migration' ) );
					Admin::redirect( $back );
				}
				if ( mb_strlen( $password ) < self::MIN_PASSWORD ) {
					/* translators: %d: minimum number of characters */
					Notices::flash( 'error', sprintf( __( 'The password needs at least %d characters, so nothing was changed.', 'symelo-backups-and-migration' ), self::MIN_PASSWORD ) );
					Admin::redirect( $back );
				}
				$settings->set_encryption_password( $password );
				Notices::flash( 'success', __( 'Encryption password saved. Keep it somewhere safe: without it, encrypted backups can\'t be restored.', 'symelo-backups-and-migration' ) );
			}
			if ( 'off' !== ( $values['encryption'] ?? 'off' ) && '' === $settings->encryption_password() ) {
				$values['encryption'] = 'off';
				Notices::flash( 'error', __( 'Set a password to turn on encryption.', 'symelo-backups-and-migration' ) );
			}
		}

		$settings->update( $values );
		foreach ( $result['errors'] as $error ) {
			Notices::flash( 'warning', $error );
		}
		Notices::flash( 'success', __( 'Settings saved.', 'symelo-backups-and-migration' ) );
		Admin::redirect( $back );
	}

	/**
	 * Remove the encryption password (new backups are not encrypted).
	 */
	public function handle_remove_password(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_remove_password' );

		$settings = $this->plugin->settings();
		$settings->set_encryption_password( '' );
		$settings->update( array( 'encryption' => 'off' ) );
		Notices::flash( 'success', __( 'The encryption password was removed. New backups are not encrypted.', 'symelo-backups-and-migration' ) );
		Admin::redirect( Ui::url( array( 'tab' => 'settings' ) ) . '#symelo-settings-security' );
	}
}
