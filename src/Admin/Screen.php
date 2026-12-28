<?php
/**
 * The Backups screen.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Admin;

use Symelo\Backups\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders every tab at once (they switch in the browser, see admin.js),
 * the live progress of the current job above them, and the log viewer.
 */
final class Screen {

	private Plugin $plugin;
	private BackupsTab $backups;
	private SchedulesTab $schedules;
	private DestinationsTab $destinations;
	private MigrationTab $migration;
	private RecoveryTab $recovery;
	private SettingsTab $settings;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin       = $plugin;
		$this->backups      = new BackupsTab( $plugin );
		$this->schedules    = new SchedulesTab( $plugin );
		$this->destinations = new DestinationsTab( $plugin );
		$this->migration    = new MigrationTab( $plugin );
		$this->recovery     = new RecoveryTab( $plugin );
		$this->settings     = new SettingsTab( $plugin );
	}

	/**
	 * Register the form handlers of every tab.
	 */
	public function register(): void {
		$this->backups->register();
		$this->schedules->register();
		$this->destinations->register();
		$this->migration->register();
		$this->recovery->register();
		$this->settings->register();
	}

	/**
	 * Render the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'symelo-backups-and-migration' ) );
		}

		$tab = Ui::query( 'tab' );
		if ( ! array_key_exists( $tab, Ui::tab_labels() ) ) {
			$tab = 'backups';
		}

		echo '<div class="wrap symelo-wrap">';
		Ui::header();
		Ui::safely(
			function () use ( $tab ) {
				( new Notices( $this->plugin ) )->signing_key_notice( $tab );
				if ( 'migration' !== $tab ) {
					( new DomainCard( $this->plugin ) )->notice( 'screen' );
				}
			},
			__( 'A notice', 'symelo-backups-and-migration' )
		);
		Ui::tabs( $tab );

		Ui::safely(
			function () {
				$this->render_jobs();
			},
			__( 'The job progress', 'symelo-backups-and-migration' )
		);
		Ui::safely(
			function () {
				$this->render_log();
			},
			__( 'The log', 'symelo-backups-and-migration' )
		);

		foreach ( array_keys( Ui::tab_labels() ) as $panel ) {
			printf( '<div class="symelo-panel" id="symelo-panel-%1$s" data-panel="%1$s"%2$s>', esc_attr( $panel ), $panel === $tab ? '' : ' hidden' );
			switch ( $panel ) {
				case 'backups':
					$this->backups->render();
					break;
				case 'schedules':
					$this->panel( array( $this->schedules, 'render' ), __( 'The schedules', 'symelo-backups-and-migration' ) );
					break;
				case 'destinations':
					$this->panel( array( $this->destinations, 'render' ), __( 'The destinations', 'symelo-backups-and-migration' ) );
					break;
				case 'migration':
					$this->migration->render();
					break;
				case 'recovery':
					$this->panel( array( $this->recovery, 'render' ), __( 'The recovery settings', 'symelo-backups-and-migration' ) );
					break;
				case 'settings':
					$this->panel( array( $this->settings, 'render' ), __( 'The settings', 'symelo-backups-and-migration' ) );
					break;
				case 'guide':
					$this->panel( array( new Guide(), 'render_panel' ), __( 'The user guide', 'symelo-backups-and-migration' ) );
					break;
				case 'support':
					$this->panel( array( new SupportPage( $this->plugin ), 'render_panel' ), __( 'The support information', 'symelo-backups-and-migration' ) );
					break;
			}
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * Render a whole panel safely.
	 *
	 * @param callable $render Renderer.
	 * @param string   $what   What it shows.
	 */
	private function panel( callable $render, string $what ): void {
		Ui::safely( $render, $what );
	}

	/**
	 * The result of the job the admin just started (after a reload), and
	 * the live progress of the job that is running now.
	 */
	private function render_jobs(): void {
		$jobs      = $this->plugin->jobs();
		$requested = Ui::query( 'job' );
		$job       = '' !== $requested ? $jobs->get( $requested ) : null;
		$live      = null;

		if ( is_array( $job ) ) {
			if ( JobView::is_active( $job ) ) {
				$live = $job;
			} else {
				JobView::render_result( $job );
			}
		}

		if ( null === $live ) {
			$current = $jobs->current();
			$live    = is_array( $current ) && JobView::is_active( $current ) ? $current : null;
		}

		if ( $live ) {
			JobView::render_card( $live );
		}
	}

	/**
	 * Log viewer. Filled here when the URL asks for a log (no JavaScript);
	 * admin.js fills it in place otherwise.
	 */
	private function render_log(): void {
		$id   = Ui::query( 'log' );
		$job  = '' !== $id ? $this->plugin->jobs()->get( $id ) : null;
		$text = is_array( $job ) ? (string) $this->plugin->jobs()->log( $id ) : '';
		?>
		<div class="symelo-card symelo-log" id="symelo-log"<?php echo '' !== $id ? '' : ' hidden'; ?>>
			<div class="symelo-card__head">
				<h2 class="symelo-log__title">
					<?php
					if ( is_array( $job ) ) {
						/* translators: 1: job, e.g. "Backup", 2: date and time */
						echo esc_html( sprintf( __( 'Log: %1$s, %2$s', 'symelo-backups-and-migration' ), JobView::kind( $job ), Ui::time( (int) ( $job['created'] ?? 0 ) ) ) );
					} else {
						esc_html_e( 'Log', 'symelo-backups-and-migration' );
					}
					?>
				</h2>
				<a class="symelo-log__close" href="<?php echo esc_url( Ui::url( array( 'tab' => 'backups' ) ) ); ?>"><?php esc_html_e( 'Close', 'symelo-backups-and-migration' ); ?></a>
			</div>
			<?php if ( '' !== $id && ! is_array( $job ) ) : ?>
				<p class="description symelo-log__missing"><?php esc_html_e( 'This log isn\'t available any more. Logs are kept for 30 days.', 'symelo-backups-and-migration' ); ?></p>
			<?php endif; ?>
			<pre class="symelo-log__text" tabindex="0"<?php echo is_array( $job ) || '' === $id ? '' : ' hidden'; ?>><?php echo esc_html( '' !== $text ? $text : __( 'The log is empty.', 'symelo-backups-and-migration' ) ); ?></pre>
		</div>
		<?php
	}
}
