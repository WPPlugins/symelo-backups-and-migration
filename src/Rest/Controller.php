<?php
/**
 * REST API for automation and remote management.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Rest;

use Symelo\Backups\Admin\JobView;
use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Backups\FileStreamer;
use Symelo\Backups\Health\Diagnostics;
use Symelo\Backups\Plugin;
use Symelo\Backups\Recovery\RecoveryService;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under /wp-json/symelo-backups/v1, for the plugin's own screens and
 * an administrator's scripts. Every route needs the plugin's capability
 * (WordPress's own REST authentication); the plugin has no remote control
 * panel and no service of ours calls these routes. Inputs are validated by
 * their schemas.
 * Responses never contain secrets: destination secrets only say whether
 * they are set, the package key and migration links are left out of jobs.
 * (A prepared restore's restorer_url is included: it is what the caller
 * opens next, and it expires after an hour.)
 *
 * The OAuth callback route in this namespace belongs to OAuth\OAuthManager.
 */
final class Controller {

	const REST_NAMESPACE = 'symelo-backups/v1';

	const BACKUP_ID      = '(?P<id>\d{8}-\d{6}-[a-z][a-z-]{1,20}-[a-z0-9]{6})';
	const JOB_ID         = '(?P<id>job-\d{8}-\d{6}-\d{6}-[a-z0-9]{4})';
	const DESTINATION_ID = '(?P<id>[a-z0-9][a-z0-9_-]{0,60})';
	const SCHEDULE_ID    = '(?P<id>[a-z0-9][a-z0-9-]{0,40})';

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
	 * Register the routes.
	 */
	public function register_routes(): void {
		$admin = array( $this, 'can_manage' );

		register_rest_route(
			self::REST_NAMESPACE,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'status' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backups',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_backups' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'start_backup' ),
					'permission_callback' => $admin,
					'args'                => array(
						'components'   => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => Settings::COMPONENTS,
							),
						),
						'destinations' => array(
							'type'  => 'array',
							'items' => array(
								'type'    => 'string',
								'pattern' => '^[a-z0-9][a-z0-9_-]{0,60}$',
							),
						),
						'type'         => array(
							'type'    => 'string',
							'enum'    => array( 'full', 'incremental', 'auto' ),
							'default' => 'full',
						),
						'note'         => array(
							'type'      => 'string',
							'maxLength' => 500,
						),
						'encrypt'      => array( 'type' => 'boolean' ),
					),
				),
				'schema' => array( $this, 'backup_schema' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backups/' . self::BACKUP_ID,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_backup' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_backup' ),
					'permission_callback' => $admin,
					'args'                => array(
						'locations' => array(
							'description' => __( '"local" and/or destination IDs. Default: everywhere the backup is.', 'symelo-backups-and-migration' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
						),
					),
				),
				'schema' => array( $this, 'backup_schema' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/jobs/current',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'current_job' ),
				'permission_callback' => $admin,
				'schema'              => array( $this, 'job_schema' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/jobs/' . self::JOB_ID,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_job' ),
				'permission_callback' => $admin,
				'args'                => array(
					'log' => array(
						'description' => __( 'Include the end of the job log.', 'symelo-backups-and-migration' ),
						'type'        => 'boolean',
						'default'     => false,
					),
				),
				'schema'              => array( $this, 'job_schema' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/jobs/' . self::JOB_ID . '/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'cancel_job' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/run',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'run' ),
				'permission_callback' => $admin,
				'args'                => array(
					'seconds' => array(
						'type'    => 'integer',
						'minimum' => 5,
						'maximum' => 60,
						'default' => 20,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/restore',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restore' ),
				'permission_callback' => $admin,
				'args'                => array(
					'backup_id'       => array(
						'type'     => 'string',
						'pattern'  => '^\d{8}-\d{6}-[a-z][a-z-]{1,20}-[a-z0-9]{6}$',
						'required' => true,
					),
					'components'      => array(
						'type'  => 'array',
						'items' => array(
							'type' => 'string',
							'enum' => Settings::COMPONENTS,
						),
					),
					'source'          => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9][a-z0-9_-]{0,60}$',
					),
					'password'        => array(
						'description' => __( 'Encryption password, when the backup was made with another one (never returned).', 'symelo-backups-and-migration' ),
						'type'        => 'string',
					),
					'replace_urls'    => array( 'type' => array( 'boolean', 'null' ) ),
					'delete_extra'    => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'confirm_foreign' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => $admin,
					'args'                => array(
						'encryption_password' => array(
							'description' => __( 'New encryption password ("" removes it). Write-only.', 'symelo-backups-and-migration' ),
							'type'        => 'string',
						),
					),
				),
				'schema' => array( $this, 'settings_schema' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/destinations',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_destinations' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_destination' ),
					'permission_callback' => $admin,
					'args'                => array(
						'id'     => array(
							'description' => __( 'Destination to change; leave out to add one.', 'symelo-backups-and-migration' ),
							'type'        => 'string',
							'pattern'     => '^[a-z0-9][a-z0-9_-]{0,60}$',
						),
						'type'   => array(
							'type'     => 'string',
							'pattern'  => '^[a-z0-9-]{1,40}$',
							'required' => true,
						),
						'label'  => array(
							'type'      => 'string',
							'maxLength' => 200,
							'default'   => '',
						),
						'values' => array(
							'description' => __( 'Field values by key (blank secrets keep the stored value).', 'symelo-backups-and-migration' ),
							'type'        => 'object',
							'default'     => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/destinations/' . self::DESTINATION_ID,
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete_destination' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/destinations/' . self::DESTINATION_ID . '/test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'test_destination' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/schedules',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_schedules' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_schedule' ),
					'permission_callback' => $admin,
					'args'                => array(
						'id'           => array(
							'type'    => 'string',
							'pattern' => '^[a-z0-9][a-z0-9-]{0,40}$',
						),
						'label'        => array(
							'type'      => 'string',
							'maxLength' => 100,
						),
						'enabled'      => array( 'type' => 'boolean' ),
						'frequency'    => array(
							'type' => 'string',
							'enum' => array( 'hourly', 'every6h', 'every12h', 'daily', 'weekly', 'monthly' ),
						),
						'time'         => array(
							'type'    => 'string',
							'pattern' => '^\d{1,2}:\d{2}$',
						),
						'weekday'      => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 6,
						),
						'monthday'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 28,
						),
						'type'         => array(
							'type' => 'string',
							'enum' => array( 'full', 'incremental' ),
						),
						'full_every'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 365,
						),
						'components'   => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => Settings::COMPONENTS,
							),
						),
						'destinations' => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'keep'         => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 1000,
						),
						'keep_days'    => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 3650,
						),
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/schedules/' . self::SCHEDULE_ID,
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete_schedule' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backups/' . self::BACKUP_ID . '/files/(?P<file>[A-Za-z0-9][A-Za-z0-9._-]{0,120})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'download_file' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/backups/' . self::BACKUP_ID . '/archive',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'download_archive' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/recovery',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'recovery_status' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'recovery_create' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'recovery_disable' ),
					'permission_callback' => $admin,
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/recovery/file',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'recovery_file' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/migration/export',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'migration_export' ),
				'permission_callback' => $admin,
				'args'                => array(
					'encrypt' => array( 'type' => 'boolean' ),
					'note'    => array(
						'type'      => 'string',
						'maxLength' => 500,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/migration/' . self::BACKUP_ID . '/link',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'migration_link' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/migration/imports',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'migration_imports' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/migration/imports/' . self::BACKUP_ID,
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'migration_delete_import' ),
				'permission_callback' => $admin,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/migration/pull',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'migration_pull' ),
				'permission_callback' => $admin,
				'args'                => array(
					'link' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 4000,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/migration/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'migration_import' ),
				'permission_callback' => $admin,
				'args'                => array(
					'backup_id'       => array(
						'type'     => 'string',
						'pattern'  => '^\\d{8}-\\d{6}-[a-z][a-z-]{1,20}-[a-z0-9]{6}$',
						'required' => true,
					),
					'password'        => array(
						'description' => __( 'Encryption password of the package (never returned).', 'symelo-backups-and-migration' ),
						'type'        => 'string',
					),
					'confirm_foreign' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/migration/domain',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'domain_status' ),
					'permission_callback' => $admin,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'domain_start' ),
					'permission_callback' => $admin,
					'args'                => array(
						'new_home'    => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 2000,
						),
						'dry_run'     => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'dry_run_job' => array(
							'type'    => 'string',
							'pattern' => '^(job-\\d{8}-\\d{6}-\\d{6}-[a-z0-9]{4})?$',
							'default' => '',
						),
						'confirm'     => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'domain_keep' ),
					'permission_callback' => $admin,
				),
			)
		);

		// No login: the job's status token is the permission (see domain_progress()).
		register_rest_route(
			self::REST_NAMESPACE,
			'/migration/domain/status',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'domain_progress' ),
				'permission_callback' => array( $this, 'can_read_domain_progress' ),
				'args'                => array(
					'job'   => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^job-\\d{8}-\\d{6}-\\d{6}-[a-z0-9]{4}$',
					),
					'token' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[A-Za-z0-9_-]{43}$',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/self-test',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'self_test' ),
				'permission_callback' => $admin,
			)
		);
	}

	/**
	 * GET /backups/{id}/files/{file}: stream a file of a backup stored on
	 * this server (Range requests work), then end the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error Only on failure; on success the file is sent.
	 */
	public function download_file( \WP_REST_Request $request ) {
		$file = (string) $request['file'];
		$path = $this->plugin->backups()->local_file( (string) $request['id'], $file );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		BackupService::send_file( $path, $file );
		exit;
	}

	/**
	 * GET /backups/{id}/archive: stream every file of a backup stored on
	 * this server as one ZIP archive ({id}.zip, Range requests work), then
	 * end the request. With chain=1, also the files of the earlier backups an
	 * incremental backup builds on, each backup in its own folder
	 * ({id}-chain.zip).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error Only on failure; on success the archive is sent.
	 */
	public function download_archive( \WP_REST_Request $request ) {
		return $this->plugin->backups()->send_archive( (string) $request['id'], ! empty( $request['chain'] ) );
	}

	/**
	 * GET /recovery.
	 */
	public function recovery_status(): \WP_REST_Response {
		return rest_ensure_response( $this->plugin->recovery()->status() );
	}

	/**
	 * POST /recovery: set up the recovery file with a new key. The response
	 * (key, url = the file's address with the key) is the only place the key
	 * is shown.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function recovery_create() {
		$result = $this->plugin->recovery()->create();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * DELETE /recovery.
	 */
	public function recovery_disable(): \WP_REST_Response {
		$this->plugin->recovery()->disable();
		return rest_ensure_response( $this->plugin->recovery()->status() );
	}

	/**
	 * GET /recovery/file: download the recovery file (symelo-recovery.php).
	 *
	 * @return \WP_Error Only on failure; on success the file is sent.
	 */
	public function recovery_file() {
		$code = $this->plugin->recovery()->file();
		if ( is_wp_error( $code ) ) {
			return $code;
		}
		FileStreamer::send_string( $code, RecoveryService::FILE, 'application/octet-stream' );
		exit;
	}

	/**
	 * POST /migration/export: start a migration package. The package key
	 * is in this response only (result.installer_key, its name from earlier
	 * versions).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function migration_export( \WP_REST_Request $request ) {
		$options = array();
		foreach ( array( 'encrypt', 'note' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$options[ $key ] = $request[ $key ];
			}
		}
		$job = $this->plugin->migration()->export( $options );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$key                             = (string) ( $job['result']['installer_key'] ?? '' );
		$view                            = $this->job_view( $job );
		$view['result']['installer_key'] = $key;
		$response                        = new \WP_REST_Response( $view, 202 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * POST /migration/{id}/link: a new migration link for a package.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function migration_link( \WP_REST_Request $request ) {
		$link = $this->plugin->migration()->migration_link( (string) $request['id'] );
		if ( is_wp_error( $link ) ) {
			return $link;
		}
		$response = rest_ensure_response( $link );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * GET /migration/imports.
	 */
	public function migration_imports(): \WP_REST_Response {
		return rest_ensure_response( $this->plugin->migration()->imports() );
	}

	/**
	 * DELETE /migration/imports/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function migration_delete_import( \WP_REST_Request $request ) {
		$result = $this->plugin->migration()->delete_import( (string) $request['id'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * POST /migration/pull: download a package from another site's
	 * migration link (a job).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function migration_pull( \WP_REST_Request $request ) {
		$job = $this->plugin->migration()->pull( (string) $request['link'] );
		return is_wp_error( $job ) ? $job : new \WP_REST_Response( $this->job_view( $job ), 202 );
	}

	/**
	 * POST /migration/import: prepare the import of a package (a job, like
	 * POST /restore; result.restorer_url is where to go next).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function migration_import( \WP_REST_Request $request ) {
		$options = array( 'confirm_foreign' => (bool) $request['confirm_foreign'] );
		if ( $request->has_param( 'password' ) ) {
			$options['password'] = (string) $request['password'];
		}
		$job = $this->plugin->migration()->import( (string) $request['backup_id'], $options );
		return is_wp_error( $job ) ? $job : new \WP_REST_Response( $this->job_view( $job ), 202 );
	}

	/**
	 * GET /migration/domain: the migration record, the site's addresses,
	 * what blocks a domain change, the dry run that allows one and the last
	 * change.
	 */
	public function domain_status(): \WP_REST_Response {
		$domain = $this->plugin->domain();
		$dry    = $domain->last_dry_run();
		$change = $domain->last_change();
		return rest_ensure_response(
			array(
				'record'      => $domain->record(),
				'pending'     => $domain->pending(),
				'current'     => $domain->current(),
				'blockers'    => $domain->blockers(),
				'dry_run'     => null !== $dry ? $this->job_view( $dry ) : null,
				'last_change' => null !== $change ? $this->job_view( $change ) : null,
			)
		);
	}

	/**
	 * POST /migration/domain: a dry run (default) or the change. The change
	 * needs confirm = true and dry_run_job, the ID of a finished dry run for
	 * the same address from the last 24 hours. Afterwards the site answers
	 * only at new_home.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function domain_start( \WP_REST_Request $request ) {
		$dry = (bool) $request['dry_run'];
		if ( ! $dry && ! $request['confirm'] ) {
			return new \WP_Error( 'symelo_backups_confirm', __( 'Set confirm to true: afterwards the site answers only at the new address, and you are logged out.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}
		$job = $this->plugin->domain()->start( (string) $request['new_home'], $dry, (string) $request['dry_run_job'] );
		return is_wp_error( $job ) ? $job : new \WP_REST_Response( $this->job_view( $job ), 202 );
	}

	/**
	 * DELETE /migration/domain: keep this domain (the notice goes away).
	 */
	public function domain_keep(): \WP_REST_Response {
		$this->plugin->domain()->keep();
		return rest_ensure_response( array( 'kept' => true ) );
	}

	/**
	 * Permission of POST migration/domain/status: a status token of that
	 * job (JobManager::issue_status_token()), which only a real domain
	 * change hands out. Unknown jobs and wrong tokens get the same answer.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function can_read_domain_progress( \WP_REST_Request $request ) {
		$jobs = $this->plugin->jobs();
		$id   = (string) $request['job'];
		$job  = $jobs->check_status_token( $id, (string) $request['token'] ) ? $jobs->get( $id ) : null;
		if ( ! is_array( $job ) || '' === JobView::login_url( $job ) ) {
			return new \WP_Error( 'symelo_backups_status_denied', __( 'This status link isn\'t valid (any more).', 'symelo-backups-and-migration' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * POST migration/domain/status ({job, token}): the progress of a domain
	 * change for a page whose login ended when the site switched to its new
	 * address. Only the state, percent, step and the new login URL; no
	 * cookies needed, nothing cached.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function domain_progress( \WP_REST_Request $request ): \WP_REST_Response {
		$job      = (array) $this->plugin->jobs()->get( (string) $request['job'] );
		$response = new \WP_REST_Response(
			array(
				'status'    => sanitize_key( (string) ( $job['status'] ?? '' ) ),
				'percent'   => JobView::percent( $job ),
				'step'      => sanitize_key( (string) ( $job['progress']['step'] ?? '' ) ),
				'login_url' => JobView::login_url( $job ),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Permission: manage backups.
	 */
	public function can_manage(): bool {
		return current_user_can( Plugin::capability() );
	}

	/**
	 * GET /status.
	 */
	public function status(): \WP_REST_Response {
		$backups = $this->plugin->backups();
		$jobs    = $this->plugin->jobs();
		$current = $jobs->current();
		$last    = $backups->last_success();
		$runner  = $jobs->runner_state();
		unset( $runner['dispatch_error'] );

		return rest_ensure_response(
			array(
				'version'      => SYMELO_BACKUPS_VERSION,
				'free_space'   => Storage::free_space(),
				'current_job'  => null === $current ? null : $this->job_view( $current ),
				'active_jobs'  => count( $jobs->active() ),
				'last_backup'  => $last,
				'backups'      => count( $backups->list() ),
				'schedules'    => count( $this->plugin->schedules()->all() ),
				'destinations' => count( $this->plugin->destinations()->all() ),
				'recovery'     => $this->plugin->recovery()->status(),
				'runner'       => $runner,
			)
		);
	}

	/**
	 * GET /backups.
	 */
	public function list_backups(): \WP_REST_Response {
		return rest_ensure_response( $this->plugin->backups()->list() );
	}

	/**
	 * POST /backups.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start_backup( \WP_REST_Request $request ) {
		$options = array(
			'trigger' => 'manual',
			'type'    => (string) $request['type'],
		);
		foreach ( array( 'components', 'destinations', 'note', 'encrypt' ) as $key ) {
			if ( null !== $request[ $key ] ) {
				$options[ $key ] = $request[ $key ];
			}
		}
		$job = $this->plugin->backups()->start( $options );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		return new \WP_REST_Response( $this->job_view( $job ), 202 );
	}

	/**
	 * GET /backups/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_backup( \WP_REST_Request $request ) {
		$backup = $this->plugin->backups()->get( (string) $request['id'] );
		if ( null === $backup ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Backup not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $backup );
	}

	/**
	 * DELETE /backups/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_backup( \WP_REST_Request $request ) {
		$id        = (string) $request['id'];
		$locations = $request['locations'];
		if ( ! is_array( $locations ) || ! $locations ) {
			$locations = array();
			foreach ( $this->plugin->backups()->catalog()->locations( $id ) as $location => $complete ) {
				if ( $complete || 'local' !== $location ) {
					$locations[] = (string) $location;
				}
			}
			if ( is_dir( Storage::backup_dir( $id ) ) && ! in_array( 'local', $locations, true ) ) {
				$locations[] = 'local';
			}
		}
		$result = $this->plugin->backups()->delete( $id, array_map( 'strval', $locations ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response(
			array(
				'deleting'  => true,
				'locations' => array_values( $locations ),
				'job'       => $this->latest_job( 'delete' ),
			),
			202
		);
	}

	/**
	 * GET /jobs/current.
	 */
	public function current_job(): \WP_REST_Response {
		$job = $this->plugin->jobs()->current();
		return rest_ensure_response( null === $job ? null : $this->job_view( $job ) );
	}

	/**
	 * GET /jobs/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_job( \WP_REST_Request $request ) {
		$job = $this->plugin->jobs()->get( (string) $request['id'] );
		if ( null === $job ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Job not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		$view = $this->job_view( $job );
		if ( $request['log'] ) {
			$view['log'] = $this->plugin->jobs()->log( (string) $job['id'], 100000 );
		}
		return rest_ensure_response( $view );
	}

	/**
	 * POST /jobs/{id}/cancel.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_job( \WP_REST_Request $request ) {
		$jobs = $this->plugin->jobs();
		$id   = (string) $request['id'];
		if ( ! $jobs->cancel( $id ) ) {
			return new \WP_Error( 'symelo_backups_not_cancellable', __( 'This job isn\'t running or waiting, so there is nothing to cancel.', 'symelo-backups-and-migration' ), array( 'status' => 409 ) );
		}
		$job = $jobs->get( $id );
		return rest_ensure_response( null === $job ? null : $this->job_view( $job ) );
	}

	/**
	 * POST /run: start the scheduled backups that are due, then one slice
	 * of background work in this request. The response adds "started":
	 * schedule ID => job ID of the backups started now.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function run( \WP_REST_Request $request ): \WP_REST_Response {
		$started           = $this->plugin->schedules()->tick();
		$result            = $this->plugin->jobs()->run( (int) $request['seconds'], false );
		$result['started'] = (object) $started;
		if ( null !== $result['job'] ) {
			$result['job'] = $this->job_view( $result['job'] );
		}
		return rest_ensure_response( $result );
	}

	/**
	 * POST /restore: prepare a restore.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore( \WP_REST_Request $request ) {
		$options = array(
			'delete_extra'    => (bool) $request['delete_extra'],
			'confirm_foreign' => (bool) $request['confirm_foreign'],
		);
		foreach ( array( 'components', 'source', 'password', 'replace_urls' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$options[ $key ] = $request[ $key ];
			}
		}
		$job = $this->plugin->restore()->prepare( (string) $request['backup_id'], $options );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		return new \WP_REST_Response( $this->job_view( $job ), 202 );
	}

	/**
	 * GET /settings (no secrets).
	 */
	public function get_settings(): \WP_REST_Response {
		return rest_ensure_response( $this->plugin->settings()->all() );
	}

	/**
	 * POST /settings: change some settings, validated like the settings
	 * screen. Keys that aren't sent keep their values.
	 *
	 * Encryption follows the screen's rules: a new password needs at least
	 * Settings::MIN_PASSWORD characters, and encryption can't be turned on
	 * without a password (both refused with a 400, nothing changed).
	 * Removing the password ("") turns encryption off, like the screen's
	 * "Remove password" button; "messages" says so.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_settings( \WP_REST_Request $request ) {
		$input    = (array) $request->get_json_params();
		$input    = $input ? $input : (array) $request->get_body_params();
		$settings = $this->plugin->settings();
		$current  = $settings->all();
		$errors   = array();
		$messages = array();
		$changed  = array();

		foreach ( Settings::SECTIONS as $section => $keys ) {
			if ( ! array_intersect( $keys, array_keys( $input ) ) ) {
				continue;
			}
			$merged = array();
			foreach ( $keys as $key ) {
				$merged[ $key ] = array_key_exists( $key, $input ) ? $input[ $key ] : $current[ $key ];
			}
			$result  = Settings::sanitize_section( $section, $merged );
			$errors  = array_merge( $errors, $result['errors'] );
			$changed = array_merge( $changed, array_intersect_key( $result['values'], $input ) );
		}

		// Check the encryption rules before anything is saved.
		$password = null;
		if ( array_key_exists( 'encryption_password', $input ) ) {
			if ( ! is_string( $input['encryption_password'] ) ) {
				return new \WP_Error( 'symelo_backups_invalid_password', __( 'The encryption password must be text.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
			}
			$password = $input['encryption_password'];
			if ( '' !== $password && mb_strlen( $password ) < Settings::MIN_PASSWORD ) {
				return new \WP_Error(
					'symelo_backups_short_password',
					/* translators: %d: minimum number of characters */
					sprintf( __( 'The password needs at least %d characters, so nothing was changed.', 'symelo-backups-and-migration' ), Settings::MIN_PASSWORD ),
					array( 'status' => 400 )
				);
			}
		}
		$has_password = null !== $password ? '' !== $password : '' !== $settings->encryption_password();
		$turns_on     = array_key_exists( 'encryption', $changed ) && 'off' !== $changed['encryption'];
		if ( $turns_on && ! $has_password ) {
			return new \WP_Error(
				'symelo_backups_no_password',
				sprintf(
					/* translators: %d: minimum number of characters */
					__( 'Set a password to turn on encryption: send "encryption_password" (at least %d characters) together with "encryption". Nothing was changed.', 'symelo-backups-and-migration' ),
					Settings::MIN_PASSWORD
				),
				array( 'status' => 400 )
			);
		}
		if ( '' === $password && ! $turns_on && 'off' !== (string) $current['encryption'] ) {
			// The password is being removed: like the settings screen, turn encryption off.
			$changed['encryption'] = 'off';
			$messages[]            = __( 'The encryption password was removed. New backups are not encrypted.', 'symelo-backups-and-migration' );
		}

		if ( $changed ) {
			$settings->update( $changed );
		}
		if ( null !== $password ) {
			$settings->set_encryption_password( $password );
			if ( '' !== $password ) {
				$messages[] = __( 'Encryption password saved. Keep it somewhere safe: without it, encrypted backups can\'t be restored.', 'symelo-backups-and-migration' );
			}
		}
		$settings->refresh();

		return rest_ensure_response(
			array(
				'settings' => $settings->all(),
				'errors'   => $errors,
				'messages' => $messages,
			)
		);
	}

	/**
	 * GET /destinations (secrets only as "set").
	 */
	public function list_destinations(): \WP_REST_Response {
		$manager = $this->plugin->destinations();
		$list    = array();
		foreach ( $manager->all() as $config ) {
			$list[] = $manager->describe( $config );
		}
		return rest_ensure_response( $list );
	}

	/**
	 * POST /destinations: add or change a destination.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_destination( \WP_REST_Request $request ) {
		$manager = $this->plugin->destinations();
		$id      = $request['id'];
		$result  = $manager->save( is_string( $id ) && '' !== $id ? $id : null, (string) $request['type'], (string) $request['label'], (array) $request['values'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$config = $manager->get( (string) $result );
		return rest_ensure_response( null === $config ? array( 'id' => $result ) : $manager->describe( $config ) );
	}

	/**
	 * POST /destinations/{id}/test.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function test_destination( \WP_REST_Request $request ): \WP_REST_Response {
		$result = $this->plugin->destinations()->test( (string) $request['id'] );
		return rest_ensure_response(
			array(
				'ok'      => true === $result,
				'message' => is_wp_error( $result ) ? $result->get_error_message() : __( 'The connection works.', 'symelo-backups-and-migration' ),
			)
		);
	}

	/**
	 * DELETE /destinations/{id}: stop using a destination (backups stored
	 * there stay there; sign-ins are revoked or forgotten).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_destination( \WP_REST_Request $request ) {
		$id      = (string) $request['id'];
		$manager = $this->plugin->destinations();
		if ( 'local' === $id ) {
			return new \WP_Error( 'symelo_backups_local', __( 'This server is always a destination and can\'t be removed.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}
		if ( null === $manager->get( $id ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Destination not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		$manager->delete( $id );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * GET /schedules.
	 */
	public function list_schedules(): \WP_REST_Response {
		return rest_ensure_response( array_values( $this->plugin->schedules()->all() ) );
	}

	/**
	 * POST /schedules: add or change a schedule.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_schedule( \WP_REST_Request $request ) {
		$schedules = $this->plugin->schedules();
		$id        = $request['id'];
		$id        = is_string( $id ) && '' !== $id ? $id : null;
		$raw       = null !== $id ? (array) $schedules->get( $id ) : array();
		foreach ( array( 'label', 'enabled', 'frequency', 'time', 'weekday', 'monthday', 'type', 'full_every', 'components', 'destinations', 'keep', 'keep_days' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$raw[ $key ] = $request[ $key ];
			}
		}
		$result = $schedules->save( $id, $raw );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( $schedules->get( (string) $result ) );
	}

	/**
	 * DELETE /schedules/{id} (its backups stay).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_schedule( \WP_REST_Request $request ) {
		$schedules = $this->plugin->schedules();
		$id        = (string) $request['id'];
		if ( null === $schedules->get( $id ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Schedule not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		$schedules->delete( $id );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * POST /self-test.
	 */
	public function self_test(): \WP_REST_Response {
		return rest_ensure_response( Diagnostics::self_test() );
	}

	/**
	 * A job for REST responses: no internal state, no secrets.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	private function job_view( array $job ): array {
		unset( $job['state'], $job['runner'], $job['result']['installer_key'], $job['result']['migration_link'] );
		return $job;
	}

	/**
	 * The newest active job of a type.
	 *
	 * @param string $type Job type.
	 * @return array<string, mixed>|null
	 */
	private function latest_job( string $type ): ?array {
		$found = null;
		foreach ( $this->plugin->jobs()->active() as $job ) {
			if ( $type === $job['type'] ) {
				$found = $job;
			}
		}
		return null === $found ? null : $this->job_view( $found );
	}

	/**
	 * Schema of a backup summary.
	 *
	 * @return array<string, mixed>
	 */
	public function backup_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'symelo-backup',
			'type'       => 'object',
			'properties' => array(
				'id'         => array( 'type' => 'string' ),
				'created'    => array( 'type' => 'integer' ),
				'type'       => array(
					'type' => 'string',
					'enum' => array( 'full', 'incremental', 'database', 'files', 'pre-update', 'migration' ),
				),
				'trigger'    => array( 'type' => 'string' ),
				'note'       => array( 'type' => 'string' ),
				'components' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'size'       => array( 'type' => 'integer' ),
				'encrypted'  => array( 'type' => 'boolean' ),
				'complete'   => array( 'type' => 'boolean' ),
				'chain'      => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'parent'     => array( 'type' => array( 'string', 'null' ) ),
				'locations'  => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'boolean' ),
				),
				'site_home'  => array( 'type' => 'string' ),
				'foreign'    => array( 'type' => 'boolean' ),
			),
		);
	}

	/**
	 * Schema of a job.
	 *
	 * @return array<string, mixed>
	 */
	public function job_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'symelo-backups-job',
			'type'       => 'object',
			'properties' => array(
				'id'       => array( 'type' => 'string' ),
				'type'     => array(
					'type' => 'string',
					'enum' => array( 'backup', 'restore', 'import', 'pull', 'download', 'delete', 'retention', 'refresh' ),
				),
				'status'   => array(
					'type' => 'string',
					'enum' => array( 'queued', 'running', 'done', 'failed', 'cancelled' ),
				),
				'created'  => array( 'type' => 'integer' ),
				'updated'  => array( 'type' => 'integer' ),
				'started'  => array( 'type' => 'integer' ),
				'finished' => array( 'type' => 'integer' ),
				'progress' => array(
					'type'       => 'object',
					'properties' => array(
						'percent' => array( 'type' => 'number' ),
						'step'    => array( 'type' => 'string' ),
						'label'   => array( 'type' => 'string' ),
					),
				),
				'options'  => array( 'type' => 'object' ),
				'result'   => array( 'type' => 'object' ),
				'error'    => array( 'type' => 'string' ),
				'warnings' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
		);
	}

	/**
	 * Schema of the settings.
	 *
	 * @return array<string, mixed>
	 */
	public function settings_schema(): array {
		$properties = array();
		foreach ( Settings::defaults() as $key => $default ) {
			if ( is_bool( $default ) ) {
				$type = 'boolean';
			} elseif ( is_int( $default ) ) {
				$type = 'integer';
			} elseif ( is_array( $default ) ) {
				$type = 'array';
			} else {
				$type = 'string';
			}
			$properties[ $key ] = array( 'type' => $type );
		}
		$properties['has_encryption_password'] = array(
			'type'     => 'boolean',
			'readonly' => true,
		);
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'symelo-backups-settings',
			'type'       => 'object',
			'properties' => $properties,
		);
	}
}
