<?php
/**
 * One-time messages and site-wide warnings.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * Flash messages after form posts (the OAuth flow writes to the same
 * transient), values shown only once (recovery and migration links), a
 * warning on the Plugins screen when the last backup failed, and the notice
 * after the signing key was replaced.
 */
final class Notices {

	const FLASH  = 'symelo_backups_flash_';
	const SECRET = 'symelo_backups_once_';
	const TYPES  = array( 'success', 'error', 'warning', 'info' );

	/**
	 * User meta: the failed backup job whose notice the user dismissed.
	 */
	const DISMISSED_FAILURE = 'symelo_backups_dismissed_failure';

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
		add_action( 'admin_notices', array( $this, 'site_notices' ) );
		add_action( 'network_admin_notices', array( $this, 'site_notices' ) );
		add_action( 'admin_post_symelo_backups_dismiss_signing_key', array( $this, 'handle_dismiss_signing_key' ) );
		add_action( 'admin_post_symelo_backups_dismiss_failure', array( $this, 'handle_dismiss_failure' ) );
	}

	/**
	 * Queue a message for the current user's next page load.
	 *
	 * @param string   $type    success, error, warning or info.
	 * @param string   $message Plain-text message.
	 * @param string[] $details Plain-text lines shown as a list under it.
	 */
	public static function flash( string $type, string $message, array $details = array() ): void {
		$key      = self::FLASH . get_current_user_id();
		$messages = get_transient( $key );
		$messages = is_array( $messages ) ? $messages : array();

		$notice = array(
			'type'    => in_array( $type, self::TYPES, true ) ? $type : 'info',
			'message' => $message,
		);
		if ( $details ) {
			$notice['details'] = array_values( array_map( 'strval', $details ) );
		}
		$messages[] = $notice;
		set_transient( $key, $messages, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Queue an error. Validation errors that carry a list of problems
	 * (data: errors) are shown as a list under the introduction.
	 *
	 * @param \WP_Error $error Error.
	 * @param string    $intro Introduction for a list, e.g. "The destination wasn't saved:".
	 */
	public static function flash_error( \WP_Error $error, string $intro ): void {
		$data   = $error->get_error_data();
		$errors = is_array( $data ) && ! empty( $data['errors'] ) ? array_values( array_filter( array_map( 'strval', (array) $data['errors'] ) ) ) : array();
		if ( count( $errors ) > 1 ) {
			self::flash( 'error', $intro, $errors );
		} else {
			self::flash( 'error', $errors ? $errors[0] : $error->get_error_message() );
		}
	}

	/**
	 * Print and clear queued messages.
	 */
	public static function render_flash(): void {
		$key      = self::FLASH . get_current_user_id();
		$messages = get_transient( $key );
		if ( ! is_array( $messages ) ) {
			return;
		}
		delete_transient( $key );

		foreach ( $messages as $notice ) {
			if ( ! is_array( $notice ) || ! isset( $notice['message'] ) ) {
				continue;
			}
			$type    = in_array( $notice['type'] ?? '', self::TYPES, true ) ? $notice['type'] : 'info';
			$details = (array) ( $notice['details'] ?? array() );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p>', esc_attr( $type ), esc_html( (string) $notice['message'] ) );
			if ( $details ) {
				echo '<ul class="symelo-notice-list">';
				foreach ( $details as $line ) {
					echo '<li>' . esc_html( (string) $line ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div>';
		}
	}

	/**
	 * Keep a secret (the recovery file's key) for the current user's next page load
	 * only. Stored encrypted and deleted when read.
	 *
	 * @param string $name  Name (letters and underscores).
	 * @param string $value Secret.
	 */
	public static function keep_secret( string $name, string $value ): void {
		set_transient( self::SECRET . sanitize_key( $name ) . '_' . get_current_user_id(), Crypto::encrypt( $value ), 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Take a secret kept with keep_secret() ('' when there is none).
	 *
	 * @param string $name Name.
	 */
	public static function take_secret( string $name ): string {
		$key    = self::SECRET . sanitize_key( $name ) . '_' . get_current_user_id();
		$stored = get_transient( $key );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		delete_transient( $key );
		$plain = Crypto::decrypt( $stored );
		return null === $plain ? '' : $plain;
	}

	/**
	 * When the signing key had to be replaced (the site's security keys
	 * changed, so the old key couldn't be decrypted): older backups now look
	 * like they come from another site. Shown on our screen until dismissed.
	 *
	 * @param string $tab Tab to return to after dismissing.
	 */
	public function signing_key_notice( string $tab ): void {
		$settings = $this->plugin->settings();
		if ( ! method_exists( $settings, 'signing_key_reset' ) ) {
			return;
		}
		$reset = (int) $settings->signing_key_reset();
		if ( $reset <= 0 ) {
			return;
		}
		?>
		<div class="notice notice-warning symelo-signing-notice">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: date and time the key was replaced */
						__( 'The key that signs your backups had to be replaced (the site\'s security keys changed). Backups made before %s will show as "from another site", and restoring them needs one extra confirmation.', 'symelo-backups-and-migration' ),
						Ui::time( $reset )
					)
				);
				?>
			</p>
			<?php Ui::form( 'dismiss_signing_key', 'symelo-notice-form' ); ?>
				<?php Ui::hidden( 'tab', $tab ); ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Dismiss', 'symelo-backups-and-migration' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Dismiss the signing key notice.
	 */
	public function handle_dismiss_signing_key(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_dismiss_signing_key' );

		$settings = $this->plugin->settings();
		if ( method_exists( $settings, 'clear_signing_key_reset' ) ) {
			$settings->clear_signing_key_reset();
		}
		$tab = Request::id( 'tab' );
		Admin::to_tab( array_key_exists( $tab, Ui::tab_labels() ) ? $tab : 'backups' );
	}

	/**
	 * On the Plugins screen: "This site was migrated…" (see
	 * DomainCard::notice()), and a warning when the last backup failed, so
	 * problems don't go unnoticed until a restore is needed. The warning can
	 * be dismissed until another backup fails.
	 */
	public function site_notices(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->base, array( 'plugins', 'plugins-network' ), true ) ) {
			return;
		}

		try {
			( new DomainCard( $this->plugin ) )->notice( 'plugins' );
		} catch ( \Throwable $e ) {
			unset( $e ); // A notice must never break the screen.
		}

		$failed = $this->last_failed();
		if ( ! $failed || (string) get_user_meta( get_current_user_id(), self::DISMISSED_FAILURE, true ) === (string) ( $failed['id'] ?? '' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a> · <a href="%4$s">%5$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: 1: date and time, 2: error message */
					__( 'Symelo Backups: the last backup (%1$s) failed: %2$s', 'symelo-backups-and-migration' ),
					Ui::time( (int) ( $failed['created'] ?? 0 ) ),
					'' !== (string) ( $failed['error'] ?? '' ) ? (string) $failed['error'] : __( 'unknown error', 'symelo-backups-and-migration' )
				)
			),
			esc_url(
				Ui::url(
					array(
						'tab' => 'backups',
						'log' => Ui::id( $failed['id'] ?? '' ),
					)
				)
			),
			esc_html__( 'See what happened', 'symelo-backups-and-migration' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=symelo_backups_dismiss_failure' ), 'symelo_backups_dismiss_failure' ) ),
			esc_html__( 'Dismiss', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Hide the failed-backup notice until another backup fails.
	 */
	public function handle_dismiss_failure(): void {
		Admin::authorize();
		check_admin_referer( 'symelo_backups_dismiss_failure' );

		$failed = $this->last_failed();
		if ( $failed ) {
			update_user_meta( get_current_user_id(), self::DISMISSED_FAILURE, (string) ( $failed['id'] ?? '' ) );
		}
		Admin::redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
	}

	/**
	 * The last finished backup job when it failed.
	 *
	 * @return array<string, mixed>|null
	 */
	private function last_failed(): ?array {
		try {
			foreach ( $this->plugin->jobs()->recent( 10 ) as $job ) {
				if ( 'backup' !== ( $job['type'] ?? '' ) || ! in_array( $job['status'] ?? '', array( 'done', 'failed' ), true ) ) {
					continue;
				}
				return 'failed' === $job['status'] ? $job : null;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return null;
	}
}
