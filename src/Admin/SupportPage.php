<?php
/**
 * Support tab: getting help, system information and a little about Symelo LTD.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Support tab.
 */
final class SupportPage {

	const WEBSITE = 'https://symelo.com/';
	const EMAIL   = 'office@symelo.com';

	/**
	 * The plugin's page: new versions, the changelog and (under docs/) the user guide.
	 */
	const PLUGIN_PAGE = 'https://symelo.com/wordpress/plugins/symelo-backups-and-migration';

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
	 * Link to symelo.com with campaign parameters.
	 *
	 * @param string $content Where the link sits.
	 */
	public static function website_url( string $content ): string {
		return add_query_arg(
			array(
				'utm_source'  => 'symelo-backups',
				'utm_medium'  => 'plugin',
				'utm_content' => $content,
			),
			self::WEBSITE
		);
	}

	/**
	 * Link to the plugin's page on symelo.com, or one of its sub-pages, with
	 * campaign parameters.
	 *
	 * @param string $content Where the link sits, e.g. "support-tab".
	 * @param string $path    Sub-page, e.g. "docs/user-guide" ('' for the page itself).
	 */
	public static function plugin_url( string $content, string $path = '' ): string {
		return add_query_arg(
			array(
				'utm_source'  => 'symelo-backups',
				'utm_medium'  => 'plugin',
				'utm_content' => $content,
			),
			self::PLUGIN_PAGE . ( '' !== $path ? '/' . $path : '' )
		);
	}

	/**
	 * Other plugins and services by Symelo LTD, shown in the sidebar when not empty.
	 *
	 * @return array<int, array{title: string, description: string, url: string}>
	 */
	public static function products(): array {
		/**
		 * Products listed under "More from Symelo LTD".
		 *
		 * @param array<int, array{title: string, description: string, url: string}> $products Products.
		 */
		return (array) apply_filters( 'symelo_backups_more_from_symelo', array() );
	}

	/**
	 * Render the tab.
	 */
	public function render_panel(): void {
		$products = self::products();
		$subject  = rawurlencode( 'Symelo Backups support: ' . wp_parse_url( home_url(), PHP_URL_HOST ) );
		?>
		<div class="symelo-support">
			<div class="symelo-support__main">
				<div class="symelo-card">
					<h2><?php esc_html_e( 'Get help', 'symelo-backups-and-migration' ); ?></h2>
					<p><?php esc_html_e( 'Most problems come down to disk space, a destination\'s login details, or background requests being blocked by the host. The log of a failed job usually says exactly what went wrong.', 'symelo-backups-and-migration' ); ?></p>
					<ul class="symelo-help-links">
						<li><a href="<?php echo esc_url( Ui::url( array( 'tab' => 'backups' ) ) ); ?>" data-tab-link="backups"><?php esc_html_e( 'Recent activity and logs', 'symelo-backups-and-migration' ); ?></a></li>
						<li><a href="<?php echo esc_url( Ui::url( array( 'tab' => 'destinations' ) ) ); ?>" data-tab-link="destinations"><?php esc_html_e( 'Test your destinations', 'symelo-backups-and-migration' ); ?></a></li>
						<li><a href="<?php echo esc_url( admin_url( 'site-health.php' ) ); ?>"><?php esc_html_e( 'Check Site Health', 'symelo-backups-and-migration' ); ?></a></li>
					</ul>
					<p><?php esc_html_e( 'Still stuck? Write to us and paste the system information below, so we can help faster.', 'symelo-backups-and-migration' ); ?></p>
					<p><a class="button button-primary" href="<?php echo esc_url( 'mailto:' . self::EMAIL . '?subject=' . $subject ); ?>"><?php esc_html_e( 'Email support', 'symelo-backups-and-migration' ); ?></a> <span class="description"><?php echo esc_html( self::EMAIL ); ?></span></p>
				</div>

				<div class="symelo-card">
					<h2><?php esc_html_e( 'System information', 'symelo-backups-and-migration' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Versions and settings that help with troubleshooting. It never includes passwords, keys, tokens or links.', 'symelo-backups-and-migration' ); ?></p>
					<textarea id="symelo-system-info" class="large-text code symelo-system-info" rows="22" readonly><?php echo esc_textarea( $this->system_info() ); ?></textarea>
					<p><button type="button" class="button" data-copy="#symelo-system-info"><?php esc_html_e( 'Copy system information', 'symelo-backups-and-migration' ); ?></button></p>
				</div>
			</div>

			<aside class="symelo-support__aside" aria-label="<?php esc_attr_e( 'About Symelo LTD', 'symelo-backups-and-migration' ); ?>">
				<div class="symelo-card symelo-updates">
					<h3><?php esc_html_e( 'Updates and user guide', 'symelo-backups-and-migration' ); ?></h3>
					<p>
						<?php
						/* translators: %s: version number */
						echo esc_html( sprintf( __( 'You have version %s. New versions, the changelog and the user guide are on the plugin\'s page at symelo.com.', 'symelo-backups-and-migration' ), SYMELO_BACKUPS_VERSION ) );
						?>
					</p>
					<p><a href="<?php echo esc_url( self::plugin_url( 'support-tab' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Plugin page on symelo.com', 'symelo-backups-and-migration' ); ?> &rarr;</a></p>
					<p><a href="<?php echo esc_url( self::plugin_url( 'support-tab', 'docs/user-guide' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'User guide', 'symelo-backups-and-migration' ); ?> &rarr;</a></p>
				</div>

				<div class="symelo-card symelo-about">
					<p class="symelo-about__brand"><span class="symelo-logo" aria-hidden="true">S</span> Symelo LTD</p>
					<p><?php esc_html_e( 'Symelo Backups and Migration is made by Symelo LTD, a small studio building WordPress plugins and websites.', 'symelo-backups-and-migration' ); ?></p>
					<p><a href="<?php echo esc_url( self::website_url( 'support-tab' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Visit symelo.com', 'symelo-backups-and-migration' ); ?> &rarr;</a></p>
				</div>

				<?php if ( $products ) : ?>
					<div class="symelo-card symelo-more">
						<h3><?php esc_html_e( 'More from Symelo LTD', 'symelo-backups-and-migration' ); ?></h3>
						<ul>
							<?php foreach ( $products as $product ) : ?>
								<li>
									<a href="<?php echo esc_url( (string) ( $product['url'] ?? '' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( (string) ( $product['title'] ?? '' ) ); ?></a>
									<?php if ( ! empty( $product['description'] ) ) : ?>
										<span class="description"><?php echo esc_html( (string) $product['description'] ); ?></span>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>
			</aside>
		</div>
		<?php
	}

	/**
	 * Plain-text report for support requests. No secrets: no passwords,
	 * keys, tokens, recovery or migration links, and the random part of the
	 * storage folder is masked.
	 */
	public function system_info(): string {
		global $wpdb;

		$sections = array(
			'Symelo Backups and Migration' => $this->section( array( $this, 'plugin_info' ) ),
			'Destinations'                 => $this->section( array( $this, 'destination_info' ) ),
			'WordPress'                    => $this->section( array( $this, 'wordpress_info' ) ),
			'Server'                       => array(
				'PHP'                 => PHP_VERSION . ' (' . PHP_SAPI . ', ' . ( PHP_INT_SIZE * 8 ) . '-bit)',
				'Web server'          => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown',
				'Database'            => is_object( $wpdb ) && method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : 'unknown',
				'Extensions'          => $this->extensions(),
				'Memory limit'        => (string) ini_get( 'memory_limit' ),
				'Max execution time'  => (string) ini_get( 'max_execution_time' ),
				'Upload max filesize' => (string) ini_get( 'upload_max_filesize' ),
				'Post max size'       => (string) ini_get( 'post_max_size' ),
				'open_basedir'        => '' !== (string) ini_get( 'open_basedir' ) ? 'set' : 'not set',
				'Disabled functions'  => $this->disabled_functions(),
				'Load average'        => function_exists( 'sys_getloadavg' ) && is_array( sys_getloadavg() ) ? implode( ', ', array_map( 'strval', array_slice( (array) sys_getloadavg(), 0, 3 ) ) ) : 'unknown',
			),
		);

		$lines = array();
		foreach ( $sections as $title => $rows ) {
			$lines[] = '### ' . $title;
			foreach ( $rows as $label => $value ) {
				$lines[] = $label . ': ' . $value;
			}
			$lines[] = '';
		}

		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Run a report section, turning errors into a line instead of breaking
	 * the whole report.
	 *
	 * @param callable $build Returns label => value.
	 * @return array<string, string>
	 */
	private function section( callable $build ): array {
		try {
			return (array) call_user_func( $build );
		} catch ( \Throwable $e ) {
			return array( 'Error' => Message::of( $e ) );
		}
	}

	/**
	 * Plugin state.
	 *
	 * @return array<string, string>
	 */
	public function plugin_info(): array {
		$settings  = $this->plugin->settings()->all();
		$backups   = array_values( array_filter( (array) $this->plugin->backups()->list(), 'is_array' ) );
		$schedules = array_values( array_filter( (array) $this->plugin->schedules()->all(), 'is_array' ) );
		$current   = $this->plugin->jobs()->current();
		$recovery  = (array) $this->plugin->recovery()->status();
		$root      = Storage::root();
		$free      = Storage::free_space();

		$last   = null;
		$bytes  = 0;
		$failed = 0;
		foreach ( $backups as $backup ) {
			$bytes += (int) ( $backup['size'] ?? 0 );
			if ( null === $last && ! empty( $backup['complete'] ) ) {
				$last = $backup;
			}
		}
		$jobs = array();
		foreach ( (array) $this->plugin->jobs()->recent( 10 ) as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			if ( 'failed' === ( $job['status'] ?? '' ) ) {
				++$failed;
			}
			if ( count( $jobs ) < 5 ) {
				$jobs[] = gmdate( 'Y-m-d H:i', (int) ( $job['created'] ?? 0 ) ) . ' ' . ( $job['type'] ?? '?' ) . ' ' . ( $job['status'] ?? '?' ) . ( ! empty( $job['error'] ) ? ' (' . $job['error'] . ')' : '' );
			}
		}

		$enabled = 0;
		foreach ( $schedules as $schedule ) {
			$enabled += empty( $schedule['enabled'] ) ? 0 : 1;
		}

		$wp       = trailingslashit( Fs::wp_dir() );
		$relative = 0 === strpos( $root, $wp ) ? substr( $root, strlen( $wp ) ) : $root;
		$masked   = (string) preg_replace( '/(' . preg_quote( Storage::PREFIX, '/' ) . '[a-z0-9]{4})[a-z0-9-]+/i', '$1…', $relative );

		return array(
			'Version'          => SYMELO_BACKUPS_VERSION,
			'Storage'          => $masked . ( wp_is_writable( $root ) ? ' (writable)' : ' (NOT writable)' ),
			'Free disk space'  => null === $free ? 'unknown' : size_format( $free, 1 ),
			'Backups'          => count( $backups ) . ', ' . size_format( $bytes, 1 ) . ( $last ? ', last complete ' . gmdate( 'Y-m-d H:i', (int) ( $last['created'] ?? 0 ) ) . ' UTC (' . ( $last['type'] ?? '?' ) . ')' : ', none complete' ),
			'Schedules'        => count( $schedules ) . ' (' . $enabled . ' on)',
			'Current job'      => is_array( $current ) ? ( $current['type'] ?? '?' ) . ' ' . ( $current['status'] ?? '?' ) . ' ' . JobView::percent( $current ) . '%' : 'none',
			'Recent jobs'      => $jobs ? implode( '; ', $jobs ) : 'none',
			'Failed (last 10)' => (string) $failed,
			'Components'       => implode( ', ', array_map( 'strval', (array) $settings['components'] ) ),
			'Tables'           => (string) $settings['tables'],
			'Exclusions'       => count( (array) $settings['exclude_paths'] ) . ' paths; extensions ' . implode( ', ', array_map( 'strval', (array) $settings['exclude_extensions'] ) ) . '; max file ' . ( (int) $settings['exclude_larger_than'] > 0 ? (int) $settings['exclude_larger_than'] . ' MB' : 'no limit' ),
			'Encryption'       => (string) $settings['encryption'] . ( ! empty( $settings['has_encryption_password'] ) ? ', password set' : ', no password' ),
			'Secrets key'      => Crypto::has_dedicated_key() ? 'SYMELO_BACKUPS_KEY' : 'site salt',
			'Retention'        => 'keep ' . (int) $settings['keep_local'] . ', ' . (int) $settings['keep_local_days'] . ' days',
			'Before updates'   => ! empty( $settings['pre_update'] ) ? 'on, keep ' . (int) $settings['pre_update_keep'] : 'off',
			'Notifications'    => ( ! empty( $settings['notify_failure'] ) ? 'failure' : '' ) . ( ! empty( $settings['notify_success'] ) ? ' success' : '' ),
			'Speed'            => (string) $settings['speed'] . ( $this->plugin->settings()->is_locked( 'speed' ) ? ' (constant)' : '' ),
			'Archives'         => 'split ' . (int) $settings['split_size'] . ' MB, compression ' . (int) $settings['compression'],
			'Recovery file'    => ! empty( $recovery['enabled'] ) ? ( ! empty( $recovery['downloaded'] ) ? 'downloaded' . ( ! empty( $recovery['outdated'] ) ? ', outdated' : '' ) : 'set up, not downloaded' ) : 'off',
			'WP-Cron'          => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled (DISABLE_WP_CRON)' : 'on' . ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ? ', alternate' : '' ),
		);
	}

	/**
	 * Configured destinations (names and types only).
	 *
	 * @return array<string, string>
	 */
	public function destination_info(): array {
		$rows = array();
		foreach ( $this->plugin->destinations()->all() as $id => $config ) {
			if ( 'local' === $id ) {
				continue;
			}
			$type  = $this->plugin->registry()->get( $config->type() );
			$state = array( $config->type() );
			if ( ! $config->enabled() ) {
				$state[] = 'off';
			}
			if ( ! $type ) {
				$state[] = 'unknown type';
			} elseif ( ! $type->is_available() ) {
				$state[] = 'not available: ' . $type->unavailable_reason();
			}
			if ( Ui::is_oauth( $config->type() ) ) {
				$status  = (array) $this->plugin->oauth()->status( $config->id() );
				$state[] = ! empty( $status['error'] ) ? 'reconnect needed' : ( empty( $status['connected'] ) ? 'not connected' : 'connected' );
			}
			if ( $type ) {
				$problems = (array) ( $this->plugin->destinations()->describe( $config )['problems'] ?? array() );
				if ( $problems ) {
					$state[] = count( $problems ) . ' problem(s)';
				}
			}
			$rows[ '' !== $config->label() ? $config->label() : (string) $id ] = implode( ', ', $state );
		}

		$types = array();
		foreach ( $this->plugin->registry()->all() as $type_id => $type ) {
			if ( ! $type->is_available() ) {
				$types[] = $type_id;
			}
		}
		$rows['Unavailable types'] = $types ? implode( ', ', $types ) : 'none';

		return $rows ? $rows : array( 'Configured' => 'none' );
	}

	/**
	 * WordPress details.
	 *
	 * @return array<string, string>
	 */
	public function wordpress_info(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			if ( is_plugin_active( $file ) ) {
				$plugins[] = $data['Name'] . ' ' . $data['Version'];
			}
		}

		return array(
			'Version'     => get_bloginfo( 'version' ),
			'Site URL'    => home_url( '/' ),
			'Multisite'   => is_multisite() ? 'yes' : 'no',
			'Environment' => wp_get_environment_type(),
			'Language'    => get_locale(),
			'Timezone'    => wp_timezone_string(),
			'Theme'       => wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' ),
			'Plugins'     => implode( ', ', $plugins ),
		);
	}

	/**
	 * Extensions the plugin uses, and whether they are loaded.
	 */
	private function extensions(): string {
		$list = array();
		foreach ( array( 'zlib', 'sodium', 'mysqli', 'curl', 'openssl', 'ftp', 'zip', 'mbstring', 'json' ) as $extension ) {
			$list[] = $extension . ' ' . ( extension_loaded( $extension ) ? 'yes' : 'no' );
		}
		if ( ! extension_loaded( 'sodium' ) ) {
			$list[] = 'sodium_compat ' . ( function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ? 'yes' : 'no' );
		}
		$list[] = 'argon2id ' . ( function_exists( 'sodium_crypto_pwhash' ) && defined( 'SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13' ) ? 'yes' : 'no' );
		return implode( ', ', $list );
	}

	/**
	 * Disabled functions that matter for backups.
	 */
	private function disabled_functions(): string {
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		$relevant = array_intersect( array( 'set_time_limit', 'ignore_user_abort', 'disk_free_space', 'sys_getloadavg', 'fsockopen', 'ftp_connect', 'ftp_ssl_connect' ), $disabled );
		return $relevant ? implode( ', ', $relevant ) : 'none that matter';
	}
}
