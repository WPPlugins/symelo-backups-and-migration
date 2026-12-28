<?php
/**
 * Wires the plugin together.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups;

use Symelo\Backups\Admin\Admin;
use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Cli\Command;
use Symelo\Backups\Destinations\DestinationManager;
use Symelo\Backups\Destinations\Registry;
use Symelo\Backups\Health\SiteHealth;
use Symelo\Backups\Health\StorageCheck;
use Symelo\Backups\Jobs\JobManager;
use Symelo\Backups\Migration\DomainChange;
use Symelo\Backups\Migration\MigrationService;
use Symelo\Backups\Notifications\Notifier;
use Symelo\Backups\OAuth\OAuthManager;
use Symelo\Backups\Recovery\RecoveryService;
use Symelo\Backups\Rest\Controller;
use Symelo\Backups\Restore\RestoreService;
use Symelo\Backups\Schedules\ScheduleManager;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Updates\PreUpdate;

defined( 'ABSPATH' ) || exit;

/**
 * Service container. Services are created on first use; every service
 * takes the Plugin instance and reaches other services through it.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	/**
	 * Created services by class name.
	 *
	 * @var array<string, object>
	 */
	private array $services = array();

	/**
	 * The plugin instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		add_action( 'init', array( $this, 'init' ) );
		add_action( Installer::CRON_HOOK, array( $this, 'daily' ) );

		$this->jobs()->register();
		$this->backups()->register();
		$this->restore()->register();
		$this->schedules()->register();
		$this->pre_update()->register();
		$this->recovery()->register();
		$this->storage_check()->register();
		$this->oauth()->register();
		$this->migration()->register();
		$this->notifier()->register();

		add_action( 'rest_api_init', array( new Controller( $this ), 'register_routes' ) );
		( new SiteHealth( $this ) )->register();

		if ( is_admin() ) {
			( new Admin( $this ) )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'symelo-backups', new Command( $this ) );
		}

		/**
		 * Fires when Symelo Backups and Migration has loaded.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'symelo_backups_loaded', $this );
	}

	/**
	 * Upgrades. (WordPress loads the translations itself.)
	 */
	public function init(): void {
		Installer::maybe_upgrade();
	}

	/**
	 * Daily maintenance: temporary files, old job files and logs,
	 * migration packages imported more than a week ago, and the check that
	 * the storage folder can't be downloaded.
	 */
	public function daily(): void {
		$this->jobs()->cleanup();
		$this->migration()->cleanup_imports();
		$this->storage_check()->status();
	}

	/**
	 * Capability needed to manage backups.
	 */
	public static function capability(): string {
		/**
		 * Capability required for backups, restores, destinations and settings.
		 *
		 * @param string $capability Capability.
		 */
		return (string) apply_filters( 'symelo_backups_capability', is_multisite() ? 'manage_network_options' : 'manage_options' );
	}

	/**
	 * A service, created on first use.
	 *
	 * @param string $class_name Class name.
	 * @return object
	 */
	private function service( string $class_name ) {
		if ( ! isset( $this->services[ $class_name ] ) ) {
			$this->services[ $class_name ] = new $class_name( $this );
		}
		return $this->services[ $class_name ];
	}

	public function settings(): Settings {
		if ( ! isset( $this->services[ Settings::class ] ) ) {
			$this->services[ Settings::class ] = new Settings();
		}
		return $this->services[ Settings::class ];
	}

	public function registry(): Registry {
		if ( ! isset( $this->services[ Registry::class ] ) ) {
			$this->services[ Registry::class ] = new Registry();
		}
		return $this->services[ Registry::class ];
	}

	public function destinations(): DestinationManager {
		return $this->service( DestinationManager::class );
	}

	public function oauth(): OAuthManager {
		return $this->service( OAuthManager::class );
	}

	public function jobs(): JobManager {
		return $this->service( JobManager::class );
	}

	public function storage_check(): StorageCheck {
		return $this->service( StorageCheck::class );
	}

	public function backups(): BackupService {
		return $this->service( BackupService::class );
	}

	public function restore(): RestoreService {
		return $this->service( RestoreService::class );
	}

	public function migration(): MigrationService {
		return $this->service( MigrationService::class );
	}

	public function domain(): DomainChange {
		return $this->service( DomainChange::class );
	}

	public function schedules(): ScheduleManager {
		return $this->service( ScheduleManager::class );
	}

	public function pre_update(): PreUpdate {
		return $this->service( PreUpdate::class );
	}

	public function recovery(): RecoveryService {
		return $this->service( RecoveryService::class );
	}

	public function notifier(): Notifier {
		return $this->service( Notifier::class );
	}
}
