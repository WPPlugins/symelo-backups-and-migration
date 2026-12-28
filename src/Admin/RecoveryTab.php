<?php
/**
 * Recovery tab: the recovery file for broken sites.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Backups\FileStreamer;
use Symelo\Backups\Plugin;
use Symelo\Backups\Recovery\RecoveryService;

defined( 'ABSPATH' ) || exit;

/**
 * Sets up, downloads and turns off the recovery file, and explains how to
 * restore without this server (destinations or a migration package).
 */
final class RecoveryTab {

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
		foreach ( array( 'recovery_create', 'recovery_file', 'recovery_disable' ) as $action ) {
			add_action( 'admin_post_symelo_backups_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Render the tab.
	 */
	public function render(): void {
		$status = (array) $this->plugin->recovery()->status();
		$on     = ! empty( $status['enabled'] );
		$local  = array();
		foreach ( (array) $this->plugin->backups()->list() as $backup ) {
			if ( is_array( $backup ) && ! empty( $backup['complete'] ) && in_array( 'local', BackupsTab::present( $backup ), true ) ) {
				$local[] = $backup;
			}
		}
		$file = RecoveryService::FILE;
		// Taken last, so an error above can't swallow the only copy.
		$url = Notices::take_secret( 'recovery_url' );
		?>
		<div class="symelo-intro">
			<h2><?php esc_html_e( 'Recovery file', 'symelo-backups-and-migration' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: %s: file name */
					esc_html__( 'A file you keep on your computer that restores the files of this site from a backup on this server, even when WordPress itself is broken: a white screen after an update, a crashed plugin or theme, or damaged files. When you need it, upload %s to the site\'s main folder (with FTP or your host\'s file manager) and open it with its secret key. It restores plugins, themes, uploads and WordPress itself without WordPress; once the site loads again, you can restore the database too on the Backups tab. The plugin never puts it on the server.', 'symelo-backups-and-migration' ),
					'<code>' . esc_html( $file ) . '</code>'
				);
				?>
			</p>
		</div>

		<?php if ( '' !== $url ) : ?>
			<div class="symelo-card symelo-callout symelo-callout--warn">
				<p><strong><?php esc_html_e( 'Save this address with its key in your password manager now.', 'symelo-backups-and-migration' ); ?></strong> <?php esc_html_e( 'It is shown only this once. It opens the recovery file once you have uploaded it; without the key nobody can use the file. If you lose it, set up a new recovery file.', 'symelo-backups-and-migration' ); ?></p>
				<?php Ui::copy_field( 'symelo-recovery-url', $url, __( 'Recovery address and key', 'symelo-backups-and-migration' ) ); ?>
			</div>
		<?php endif; ?>

		<div class="symelo-card symelo-summary <?php echo esc_attr( $on && ! empty( $status['downloaded'] ) && empty( $status['outdated'] ) ? 'symelo-summary--ok' : 'symelo-summary--warn' ); ?>">
			<div class="symelo-summary__text">
				<p class="symelo-summary__status">
					<span>
						<?php
						if ( $on && ! empty( $status['downloaded'] ) ) {
							printf(
								/* translators: %s: date and time */
								esc_html__( 'The recovery file is set up. You last downloaded it on %s.', 'symelo-backups-and-migration' ),
								esc_html( Ui::time( (int) $status['downloaded'] ) )
							);
						} elseif ( $on ) {
							esc_html_e( 'The recovery file is set up, but you haven\'t downloaded it yet.', 'symelo-backups-and-migration' );
						} else {
							esc_html_e( 'No recovery file is set up.', 'symelo-backups-and-migration' );
						}
						?>
					</span>
				</p>
				<?php if ( ! empty( $status['legacy'] ) ) : ?>
					<p class="symelo-inline-error"><?php esc_html_e( 'The recovery link of earlier versions no longer works: the plugin doesn\'t keep a restore tool on the server any more. Set up a recovery file instead and keep it with your other important files.', 'symelo-backups-and-migration' ); ?></p>
				<?php endif; ?>
				<?php if ( ! empty( $status['outdated'] ) ) : ?>
					<p class="symelo-inline-error"><?php esc_html_e( 'The folders or the encryption password changed since you downloaded the recovery file, or it was made by an earlier version of the plugin. Download it again and replace your copy.', 'symelo-backups-and-migration' ); ?></p>
				<?php endif; ?>
				<p class="description">
					<?php
					if ( $local ) {
						/* translators: %d: number of backups */
						echo esc_html( sprintf( _n( '%d backup on this server can be restored with it.', '%d backups on this server can be restored with it.', count( $local ), 'symelo-backups-and-migration' ), count( $local ) ) );
					} else {
						esc_html_e( 'There are no backups on this server yet, so the recovery file has nothing to restore. Keep at least one copy on this server.', 'symelo-backups-and-migration' );
					}
					?>
				</p>
			</div>
			<div class="symelo-button-row">
				<?php if ( $on ) : ?>
					<?php Ui::form( 'recovery_file', 'symelo-inline-form symelo-download-form' ); ?>
						<button type="submit" class="button<?php echo empty( $status['downloaded'] ) || ! empty( $status['outdated'] ) ? ' button-primary' : ''; ?>">
							<?php
							/* translators: %s: file name */
							echo esc_html( sprintf( __( 'Download %s', 'symelo-backups-and-migration' ), $file ) );
							?>
						</button>
					</form>
					<?php Ui::form( 'recovery_create', 'symelo-inline-form', __( 'Set up a new recovery file? Recovery files you downloaded before stop working with the new key, so replace your copy.', 'symelo-backups-and-migration' ) ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'New key', 'symelo-backups-and-migration' ); ?></button>
					</form>
					<?php Ui::form( 'recovery_disable', 'symelo-inline-form', __( 'Turn off the recovery file? Copies you downloaded stop working.', 'symelo-backups-and-migration' ) ); ?>
						<button type="submit" class="button symelo-button-danger"><?php esc_html_e( 'Turn off', 'symelo-backups-and-migration' ); ?></button>
					</form>
				<?php else : ?>
					<?php Ui::form( 'recovery_create', 'symelo-inline-form' ); ?>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Set up a recovery file', 'symelo-backups-and-migration' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		</div>

		<div class="symelo-columns symelo-columns--wide">
			<div class="symelo-card">
				<h2><?php esc_html_e( 'When your site is broken', 'symelo-backups-and-migration' ); ?></h2>
				<ol class="symelo-steps">
					<li>
						<?php
						/* translators: %s: file name */
						echo esc_html( sprintf( __( 'Upload %s to the site\'s main folder, where wp-config.php is (with FTP or your host\'s file manager).', 'symelo-backups-and-migration' ), $file ) );
						?>
					</li>
					<li><?php esc_html_e( 'Open the recovery address with its key from your password manager.', 'symelo-backups-and-migration' ); ?></li>
					<li><?php esc_html_e( 'Choose the newest backup from before the problem started and the files to restore, and follow the steps. The file deletes itself when it\'s done.', 'symelo-backups-and-migration' ); ?></li>
					<li><?php esc_html_e( 'When the site loads again, log in. If it needs the database of that backup too, restore it on the Backups tab.', 'symelo-backups-and-migration' ); ?></li>
				</ol>
				<p class="description"><?php esc_html_e( 'While WordPress still loads, restore from the Backups tab instead. The recovery file only uses backups stored on this server. If the server itself is gone, install WordPress and this plugin on a new server, add the same destination, click "Look for backups at destinations" on the Backups tab (enter the old site folder if the address changed) and restore from there, or import a migration package there.', 'symelo-backups-and-migration' ); ?></p>
			</div>
		</div>
		<?php
	}

	/*
	 * ------------------------------------------------------------------
	 * Form handlers
	 * ------------------------------------------------------------------
	 */

	/**
	 * Set up a recovery file (a new key) and show its address and key once.
	 */
	public function handle_recovery_create(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_recovery_create' );

		$result = $this->plugin->recovery()->create();
		if ( is_wp_error( $result ) ) {
			Notices::flash( 'error', $result->get_error_message() );
		} elseif ( ! is_array( $result ) || empty( $result['url'] ) ) {
			Notices::flash( 'error', __( 'The recovery file couldn\'t be set up.', 'symelo-backups-and-migration' ) );
		} else {
			Notices::keep_secret( 'recovery_url', (string) $result['url'] );
			Notices::flash( 'success', __( 'The recovery file is set up. Save the address and key below, then download the file.', 'symelo-backups-and-migration' ) );
		}
		Admin::to_tab( 'recovery' );
	}

	/**
	 * Download the recovery file.
	 */
	public function handle_recovery_file(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_recovery_file' );

		$code = $this->plugin->recovery()->file();
		if ( is_wp_error( $code ) ) {
			Notices::flash( 'error', $code->get_error_message() );
			Admin::to_tab( 'recovery' );
			return;
		}
		FileStreamer::send_string( $code, RecoveryService::FILE, 'application/octet-stream' );
	}

	/**
	 * Turn the recovery file off.
	 */
	public function handle_recovery_disable(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_recovery_disable' );

		$this->plugin->recovery()->disable();
		Notices::flash( 'success', __( 'The recovery file is turned off. Delete the copies you downloaded.', 'symelo-backups-and-migration' ) );
		Admin::to_tab( 'recovery' );
	}
}
