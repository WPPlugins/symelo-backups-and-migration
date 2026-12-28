<?php
/**
 * Admin menu, assets and request guards.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Migration\Pull;
use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Backups screen: a top-level menu in the regular admin. On
 * multisite it lives in the main site's admin only (backups cover the whole
 * network, and OAuth sign-ins return there).
 */
final class Admin {

	const PAGE = 'symelo-backups';

	private Plugin $plugin;
	private Screen $screen;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
		$this->screen = new Screen( $plugin );
	}

	/**
	 * Register hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SYMELO_BACKUPS_FILE ), array( $this, 'action_links' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( SYMELO_BACKUPS_FILE ), array( $this, 'action_links' ) );
		add_filter( 'admin_footer_text', array( $this, 'footer_text' ) );

		$this->screen->register();
		( new BackupFiles( $this->plugin ) )->register();
		( new Ajax( $this->plugin ) )->register();
		( new Notices( $this->plugin ) )->register();
	}

	/**
	 * Top-level menu entry.
	 */
	public function menu(): void {
		if ( is_multisite() && ! is_main_site() ) {
			return;
		}
		add_menu_page(
			__( 'Symelo Backups and Migration', 'symelo-backups-and-migration' ),
			__( 'Backups', 'symelo-backups-and-migration' ),
			Plugin::capability(),
			self::PAGE,
			array( $this->screen, 'render' ),
			'dashicons-backup',
			80
		);
	}

	/**
	 * CSS and JS, on our screen only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, self::PAGE ) ) {
			return;
		}

		// Check (in the background) that the backups can't be downloaded.
		\Symelo\Backups\Health\StorageCheck::schedule();

		$chunk = MB_IN_BYTES;
		try {
			$chunk = (int) $this->plugin->migration()->max_chunk_size();
		} catch ( \Throwable $e ) {
			$chunk = MB_IN_BYTES;
		}

		wp_enqueue_style( 'symelo-backups-admin', SYMELO_BACKUPS_URL . 'assets/admin.css', array(), self::asset_version( 'assets/admin.css' ) );
		wp_enqueue_script( 'symelo-backups-admin', SYMELO_BACKUPS_URL . 'assets/admin.js', array(), self::asset_version( 'assets/admin.js' ), true );
		wp_localize_script(
			'symelo-backups-admin',
			'symeloBackups',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( Ajax::NONCE ),
				'uploadNonce' => wp_create_nonce( 'symelo_backups_upload' ),
				'chunkSize'   => max( 64 * KB_IN_BYTES, min( 8 * MB_IN_BYTES, $chunk ) ),
				'pageUrl'     => Ui::url(),
				'origins'     => array_values( array_unique( array_filter( array( self::origin( home_url() ), self::origin( site_url() ), self::origin( content_url() ), self::origin( admin_url() ) ) ) ) ),
				'i18n'        => array(
					'confirm'        => __( 'Are you sure? This can\'t be undone.', 'symelo-backups-and-migration' ),
					'copy'           => __( 'Copy', 'symelo-backups-and-migration' ),
					'copied'         => __( 'Copied', 'symelo-backups-and-migration' ),
					'link'           => Pull::messages(),
					'failed'         => __( 'Something went wrong. Reload the page and try again.', 'symelo-backups-and-migration' ),
					'offline'        => __( 'Can\'t reach the site right now. Trying again…', 'symelo-backups-and-migration' ),
					'opening'        => __( 'Opening the restore…', 'symelo-backups-and-migration' ),
					'finishing'      => __( 'Finished. Updating the page…', 'symelo-backups-and-migration' ),
					'loading'        => __( 'Loading…', 'symelo-backups-and-migration' ),
					'logEmpty'       => __( 'The log is empty.', 'symelo-backups-and-migration' ),
					'mismatch'       => __( 'The passwords don\'t match.', 'symelo-backups-and-migration' ),
					/* translators: 1: bytes uploaded, 2: file size */
					'uploaded'       => __( '%1$s of %2$s', 'symelo-backups-and-migration' ),
					'waiting'        => __( 'Waiting', 'symelo-backups-and-migration' ),
					'reading'        => __( 'Reading the manifest…', 'symelo-backups-and-migration' ),
					'uploading'      => __( 'Uploading', 'symelo-backups-and-migration' ),
					'paused'         => __( 'Paused', 'symelo-backups-and-migration' ),
					'done'           => __( 'Uploaded', 'symelo-backups-and-migration' ),
					/* translators: %s: seconds */
					'retrying'       => __( 'Connection problem. Trying again in %s s…', 'symelo-backups-and-migration' ),
					'notPackage'     => __( 'Not a backup package file. Choose manifest.json and the .gz or .enc files of a backup.', 'symelo-backups-and-migration' ),
					'badManifest'    => __( 'This doesn\'t look like a backup manifest.', 'symelo-backups-and-migration' ),
					'uploadFailed'   => __( 'The upload stopped. Click Resume to continue where it stopped.', 'symelo-backups-and-migration' ),
					'sessionExpired' => __( 'Your login session expired. Reload the page and choose the files again: the upload continues where it stopped.', 'symelo-backups-and-migration' ),
					'tooLarge'       => __( 'The server refused the upload because it is too large. Ask your host to raise upload_max_filesize and post_max_size, or upload the files by FTP.', 'symelo-backups-and-migration' ),
					'leave'          => __( 'An upload is running. If you leave, you can continue it later by choosing the same files again.', 'symelo-backups-and-migration' ),
					/* translators: %s: backup ID */
					'packageReady'   => __( 'Package %s is complete.', 'symelo-backups-and-migration' ),
					/* translators: %s: list of file names */
					'packageMissing' => __( 'Still missing: %s', 'symelo-backups-and-migration' ),
					'importNow'      => __( 'Import this package', 'symelo-backups-and-migration' ),
					'searching'      => __( 'Looking at your destinations…', 'symelo-backups-and-migration' ),
					'sitesFound'     => __( 'Folders of other sites: click one to use it.', 'symelo-backups-and-migration' ),
					'noSites'        => __( 'No folders of other sites were found.', 'symelo-backups-and-migration' ),
					'switching'      => __( 'Switching to the new address…', 'symelo-backups-and-migration' ),
					'watching'       => __( 'Your login at this address ended. The change goes on on the server, and this page keeps showing its progress.', 'symelo-backups-and-migration' ),
					'domainStopped'  => __( 'The domain change stopped before it finished, and the site still answers at this address. Reload this page and log in again to see why.', 'symelo-backups-and-migration' ),
				),
			)
		);
	}

	/**
	 * Scheme, host and port of a URL ("https://example.com").
	 *
	 * @param string $url URL.
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
	}

	/**
	 * Version string for an asset URL: the plugin version plus the file's
	 * modification time, so browsers and CDNs fetch changed files at once.
	 *
	 * @param string $file Path relative to the plugin folder.
	 */
	private static function asset_version( string $file ): string {
		$modified = @filemtime( SYMELO_BACKUPS_DIR . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing files fall back to the plugin version.
		return SYMELO_BACKUPS_VERSION . ( $modified ? '.' . $modified : '' );
	}

	/**
	 * Quiet credit in the admin footer, on our screen only.
	 *
	 * @param string $text Default footer text.
	 */
	public function footer_text( $text ): string {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, self::PAGE ) ) {
			return (string) $text;
		}

		return sprintf(
			/* translators: 1: plugin version, 2: link to symelo.com */
			esc_html__( 'Symelo Backups and Migration %1$s, made by %2$s', 'symelo-backups-and-migration' ),
			esc_html( SYMELO_BACKUPS_VERSION ),
			'<a href="' . esc_url( SupportPage::website_url( 'footer' ) ) . '" target="_blank" rel="noopener">Symelo LTD</a>'
		);
	}

	/**
	 * "Backups" and "Settings" links on the Plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		array_unshift(
			$links,
			'<a href="' . esc_url( Ui::url() ) . '">' . esc_html__( 'Backups', 'symelo-backups-and-migration' ) . '</a>',
			'<a href="' . esc_url( Ui::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'symelo-backups-and-migration' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Stop unless the current user may manage backups. Every form handler
	 * calls this and then check_admin_referer() with its own action.
	 */
	public static function authorize(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'symelo-backups-and-migration' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Redirect back after a form post.
	 *
	 * @param string $url Target URL.
	 */
	public static function redirect( string $url ): void {
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Redirect to a tab of our screen.
	 *
	 * @param string               $tab  Tab.
	 * @param array<string, mixed> $args More query args.
	 */
	public static function to_tab( string $tab, array $args = array() ): void {
		self::redirect( Ui::url( array_merge( array( 'tab' => $tab ), $args ) ) );
	}

	/**
	 * After starting a job: show its progress, or the error.
	 *
	 * @param mixed                $job     Job array or \WP_Error.
	 * @param string               $message Success message ('' for none).
	 * @param string               $tab     Tab to return to.
	 * @param array<string, mixed> $retry   Query args to return to on errors (e.g. the form).
	 */
	public static function started( $job, string $message, string $tab, array $retry = array() ): void {
		if ( is_wp_error( $job ) ) {
			Notices::flash( 'error', $job->get_error_message() );
			self::to_tab( $tab, $retry );
		}
		if ( ! is_array( $job ) || empty( $job['id'] ) ) {
			Notices::flash( 'error', __( 'The job couldn\'t be started. Try again, and check the Support tab if it keeps happening.', 'symelo-backups-and-migration' ) );
			self::to_tab( $tab, $retry );
		}
		if ( '' !== $message ) {
			Notices::flash( 'success', $message );
		}
		self::to_tab( $tab, array( 'job' => Ui::id( $job['id'] ) ) );
	}
}
