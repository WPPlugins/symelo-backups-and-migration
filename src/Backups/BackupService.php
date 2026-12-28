<?php
/**
 * Starting, listing, downloading and deleting backups.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Backups;

use Symelo\Backups\Database\WpDb;
use Symelo\Backups\Destinations\DestinationManager;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Files\Scanner;
use Symelo\Backups\Installer;
use Symelo\Backups\Plugin;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Service behind the Backups screen, the REST API and WP-CLI. The work
 * itself happens in jobs (BackupJob, DeleteJob, RefreshJob, …).
 */
final class BackupService {

	const DOWNLOAD_ACTION = 'symelo_backups_download';
	const DOWNLOAD_NONCE  = 'symelo_backups_download';

	/**
	 * Refuse to start below this much free disk space.
	 */
	const MIN_FREE_SPACE = 52428800;

	/**
	 * In a prepared restore's folder: the backups it reads (JSON list of IDs).
	 */
	const RESTORE_LIST = 'backups.json';

	private Plugin $plugin;
	private ?Catalog $catalog = null;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register daily retention. (The download handlers are admin form
	 * handlers: Admin\BackupFiles.)
	 */
	public function register(): void {
		add_action( Installer::CRON_HOOK, array( $this, 'daily' ) );
	}

	/**
	 * The backup catalog.
	 */
	public function catalog(): Catalog {
		if ( null === $this->catalog ) {
			$this->catalog = new Catalog( $this->plugin );
		}
		return $this->catalog;
	}

	/**
	 * Start a backup.
	 *
	 * @param array<string, mixed> $options components, destinations, type (full|incremental|auto),
	 *                                      note, trigger (manual|schedule:{id}|pre-update|migration),
	 *                                      encrypt, full_every (days), update_run (pre-update: the same
	 *                                      for every backup of one update request).
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	public function start( array $options ) {
		$settings = $this->plugin->settings();

		$trigger = (string) ( $options['trigger'] ?? 'manual' );
		if ( ! preg_match( '/^(manual|pre-update|migration|schedule:[a-z0-9-]{1,40})$/', $trigger ) ) {
			return new \WP_Error( 'symelo_backups_invalid_trigger', __( 'Unknown backup trigger.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}

		$components = isset( $options['components'] ) ? (array) $options['components'] : (array) $settings->get( 'components' );
		$components = array_values( array_intersect( Settings::COMPONENTS, array_map( 'sanitize_key', array_map( 'strval', $components ) ) ) );
		if ( ! $components ) {
			return new \WP_Error( 'symelo_backups_no_components', __( 'Choose at least one thing to back up.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}

		$type = (string) ( $options['type'] ?? 'full' );
		if ( ! in_array( $type, array( 'full', 'incremental', 'auto' ), true ) ) {
			return new \WP_Error( 'symelo_backups_invalid_type', __( 'The backup type must be full, incremental or auto.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}

		$destinations = $this->check_destinations( (array) ( $options['destinations'] ?? array() ) );
		if ( $destinations['problems'] && 'manual' === $trigger ) {
			return new \WP_Error( 'symelo_backups_invalid_destination', implode( ' ', $destinations['problems'] ), array( 'status' => 400 ) );
		}

		$encrypt = array_key_exists( 'encrypt', $options ) ? (bool) $options['encrypt'] : 'off' !== $settings->get( 'encryption' );
		$mode    = 'off';
		// A migration package locked with its package key: everything, whatever the settings.
		$with_key = $encrypt && 'migration' === $trigger && ! empty( $options['encrypt_with_key'] ) && ! empty( $options['installer_key_enc'] );
		if ( $with_key ) {
			$mode = 'all';
		} elseif ( $encrypt ) {
			$mode = 'off' !== $settings->get( 'encryption' ) ? (string) $settings->get( 'encryption' ) : 'all';
			if ( '' === $settings->encryption_password() ) {
				return new \WP_Error( 'symelo_backups_no_password', __( 'Set a backup encryption password in Settings → Encryption first, or turn encryption off for this backup.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
			}
		}

		$free = Storage::free_space();
		if ( null !== $free && $free < self::MIN_FREE_SPACE ) {
			return new \WP_Error(
				'symelo_backups_disk_full',
				sprintf(
					/* translators: %s: free disk space, e.g. "20 MB" */
					__( 'There is only %s of free disk space on this server, which isn\'t enough to make a backup. Free up space or remove old backups first.', 'symelo-backups-and-migration' ),
					size_format( $free )
				),
				array( 'status' => 507 )
			);
		}

		$note = sanitize_textarea_field( (string) ( $options['note'] ?? '' ) );
		$note = function_exists( 'mb_substr' ) ? mb_substr( $note, 0, 500 ) : substr( $note, 0, 500 );

		$job_options = array(
			'components'     => $components,
			'type'           => $type,
			'destinations'   => $destinations['ids'],
			'note'           => $note,
			'trigger'        => $trigger,
			'encryption'     => $mode,
			'full_every'     => max( 0, min( 365, (int) ( $options['full_every'] ?? 7 ) ) ),
			'paths'          => array(),
			'start_warnings' => $destinations['problems'],
		);
		if ( $destinations['failed'] ) {
			$job_options['failed_destinations'] = $destinations['failed'];
		}

		// Internal options of the backup before updates and the migration export.
		if ( 'pre-update' === $trigger && ! empty( $options['paths'] ) ) {
			$job_options['paths'] = array_values( array_filter( array_map( 'strval', (array) $options['paths'] ) ) );
		}
		if ( 'pre-update' === $trigger && preg_match( '/^[a-z0-9]{8,32}$/', (string) ( $options['update_run'] ?? '' ) ) ) {
			$job_options['update_run'] = (string) $options['update_run'];
		}
		if ( 'migration' === $trigger ) {
			foreach ( array( 'installer_key_hash', 'installer_key_enc' ) as $key ) {
				if ( isset( $options[ $key ] ) ) {
					$job_options[ $key ] = (string) $options[ $key ];
				}
			}
			if ( $with_key ) {
				$job_options['password_source'] = BackupJob::KEY_PASSWORD;
			}
		}

		try {
			return $this->plugin->jobs()->create( 'backup', $job_options );
		} catch ( \Exception $e ) {
			return new \WP_Error( 'symelo_backups_job', Message::of( $e ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Backups, newest first: id, created, type, trigger, note, components,
	 * size, encrypted, complete, chain, parent, locations (id => complete),
	 * site_home, foreign (made by another site), files, wp_version.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function list(): array {
		$this->catalog()->invalidate();
		return $this->catalog()->summaries( $this->busy_ids() );
	}

	/**
	 * Manifest of a backup plus "locations" and "foreign".
	 *
	 * @param string $id Backup ID.
	 * @return array<string, mixed>|null
	 */
	public function get( string $id ): ?array {
		if ( ! Storage::is_backup_id( $id ) ) {
			return null;
		}
		$catalog  = $this->catalog();
		$manifest = $catalog->manifest( $id );
		if ( null === $manifest ) {
			return null;
		}

		$local = $catalog->local_manifest( $id );
		unset( $manifest['signature'] );
		$manifest['locations'] = $catalog->locations( $id );
		$manifest['foreign']   = null !== $local ? $catalog->is_foreign( $local ) : $this->remote_foreign( $id );
		return $manifest;
	}

	/**
	 * Delete a backup from some locations (in a job). "local" also works for
	 * an unfinished local folder (no manifest), whether or not the backup is
	 * complete elsewhere, unless a running job uses it; only that folder is
	 * removed then.
	 *
	 * @param string   $id        Backup ID.
	 * @param string[] $locations "local" and/or destination IDs.
	 * @return true|\WP_Error
	 */
	public function delete( string $id, array $locations ) {
		if ( ! Storage::is_backup_id( $id ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Backup not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}

		$catalog = $this->catalog();
		$catalog->invalidate();
		$known = $catalog->locations( $id );
		if ( is_dir( Storage::backup_dir( $id ) ) ) {
			$known['local'] = true;
		}

		$locations = array_values( array_unique( array_map( 'strval', $locations ) ) );
		if ( ! $locations ) {
			return new \WP_Error( 'symelo_backups_no_location', __( 'Choose where to delete the backup from.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}
		if ( in_array( $id, $this->busy_ids(), true ) || in_array( $id, $this->parent_ids(), true ) ) {
			return new \WP_Error( 'symelo_backups_busy', __( 'This backup is being used by a running job. Try again when it has finished.', 'symelo-backups-and-migration' ), array( 'status' => 409 ) );
		}

		foreach ( $locations as $location ) {
			if ( ! isset( $known[ $location ] ) || ( 'local' === $location && ! is_dir( Storage::backup_dir( $id ) ) ) ) {
				return new \WP_Error(
					'symelo_backups_no_location',
					/* translators: %s: location ID */
					sprintf( __( 'The backup isn\'t stored at "%s".', 'symelo-backups-and-migration' ), $location ),
					array( 'status' => 400 )
				);
			}
			$problem = $this->dependents_problem( $id, $location );
			if ( '' !== $problem ) {
				return new \WP_Error( 'symelo_backups_has_dependents', $problem, array( 'status' => 409 ) );
			}
		}

		try {
			$this->plugin->jobs()->create(
				'delete',
				array(
					'backup_id' => $id,
					'locations' => $locations,
				)
			);
		} catch ( \Exception $e ) {
			return new \WP_Error( 'symelo_backups_job', Message::of( $e ), array( 'status' => 500 ) );
		}
		return true;
	}

	/**
	 * Why a backup can't be deleted from a location because newer
	 * incremental backups there build on it ('' when none do). Checked when
	 * the deletion is requested, and again when its job starts: a backup
	 * that was running then may have finished since.
	 *
	 * @param string $id       Backup ID.
	 * @param string $location "local" or a destination ID.
	 */
	public function dependents_problem( string $id, string $location ): string {
		$catalog = $this->catalog();
		// An unfinished local copy (no manifest) is never needed by other backups.
		$dependents = 'local' === $location && ! $catalog->complete_at( $id, 'local' ) ? array() : $catalog->dependents( $id, $location );
		if ( ! $dependents ) {
			return '';
		}
		return sprintf(
			/* translators: %s: list of backup IDs */
			__( 'Newer incremental backups build on this one (%s). Delete them first, otherwise they can\'t be restored.', 'symelo-backups-and-migration' ),
			implode( ', ', $dependents )
		);
	}

	/**
	 * Link that streams a file of a local backup (admins only): an
	 * admin-post.php request checked by Admin\BackupFiles::handle_download()
	 * (capability and the nonce symelo_backups_download).
	 *
	 * @param string $id   Backup ID.
	 * @param string $file File name (a file the manifest lists, or manifest.json).
	 */
	public function download_url( string $id, string $file ): string {
		return add_query_arg(
			array(
				'action'   => self::DOWNLOAD_ACTION,
				'backup'   => rawurlencode( $id ),
				'file'     => rawurlencode( $file ),
				'_wpnonce' => wp_create_nonce( self::DOWNLOAD_NONCE ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Link that streams every file of a local backup as one ZIP archive
	 * ("Download all", see archive()), or with $chain every file of the
	 * backup and of the earlier backups it builds on (all=chain).
	 *
	 * @param string $id    Backup ID.
	 * @param bool   $chain Also the earlier backups of an incremental backup.
	 */
	public function archive_url( string $id, bool $chain = false ): string {
		return add_query_arg(
			array(
				'action'   => self::DOWNLOAD_ACTION,
				'backup'   => rawurlencode( $id ),
				'all'      => $chain ? 'chain' : 1,
				'_wpnonce' => wp_create_nonce( self::DOWNLOAD_NONCE ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Whether a string can be the name of a backup file (manifest.json or a
	 * data file such as {id}.files.2.tar.gz.enc). Names are compared with the
	 * manifest as they are: sanitize_file_name() would change them.
	 *
	 * @param string $file File name.
	 */
	public static function is_file_name( string $file ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/', $file ) && false === strpos( $file, '..' );
	}

	/**
	 * The files of a local backup in archive order (manifest.json first):
	 * name, path and size.
	 *
	 * @param string $id Backup ID.
	 * @return array<int, array{name: string, path: string, size: int}>|\WP_Error
	 */
	public function archive_files( string $id ) {
		$manifest = Storage::is_backup_id( $id ) ? $this->catalog()->local_manifest( $id ) : null;
		if ( null === $manifest ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'This backup isn\'t stored on this server. If the backup is on a destination, copy it to this server first.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}

		$files = array();
		foreach ( array_merge( array( 'manifest.json' ), Catalog::files_of( $manifest ) ) as $name ) {
			$name = (string) $name;
			$path = self::is_file_name( $name ) ? $this->local_file( $id, $name ) : null;
			if ( ! is_string( $path ) ) {
				return new \WP_Error(
					'symelo_backups_file_missing',
					sprintf(
						/* translators: %s: file name */
						__( 'The backup file %s is missing on this server, so the backup can\'t be downloaded as a whole.', 'symelo-backups-and-migration' ),
						$name
					),
					array( 'status' => 404 )
				);
			}
			$files[] = array(
				'name' => $name,
				'path' => $path,
				'size' => Fs::size( $path ),
			);
		}
		return $files;
	}

	/**
	 * The files of a local backup and of the earlier backups it builds on
	 * (its chain, oldest first), each backup in a folder named after its ID:
	 * "{id}/manifest.json", … Unzipped, the folders are what the import
	 * folder expects (import/{id}/), and Upload from your computer takes
	 * their files together (it reads each manifest's ID).
	 *
	 * @param string $id Backup ID.
	 * @return array<int, array{name: string, path: string, size: int}>|\WP_Error
	 */
	public function chain_archive_files( string $id ) {
		$manifest = Storage::is_backup_id( $id ) ? $this->catalog()->local_manifest( $id ) : null;
		if ( null === $manifest ) {
			return $this->archive_files( $id );
		}

		$files = array();
		foreach ( Catalog::chain_of( $manifest ) as $member ) {
			if ( null === $this->catalog()->local_manifest( $member ) ) {
				return new \WP_Error(
					'symelo_backups_chain_missing',
					sprintf(
						/* translators: %s: backup ID */
						__( 'The earlier backup %s that this incremental backup builds on isn\'t stored on this server, so they can\'t be downloaded together. Download this backup on its own, and the earlier one from where it is stored.', 'symelo-backups-and-migration' ),
						$member
					),
					array( 'status' => 404 )
				);
			}
			$member_files = $this->archive_files( $member );
			if ( is_wp_error( $member_files ) ) {
				return $member_files;
			}
			foreach ( $member_files as $file ) {
				$file['name'] = $member . '/' . $file['name'];
				$files[]      = $file;
			}
		}
		return $files;
	}

	/**
	 * Every file of a local backup as one store-only ZIP archive, made while
	 * it is sent (ZipStream; why a ZIP: docs/architecture.md, section 9.2.1).
	 * With $chain, the files of the earlier backups an incremental backup
	 * builds on too (chain_archive_files(), "{id}-chain.zip").
	 * The CRC-32 of each file is computed once and cached in
	 * tmp/zip-crc-{backup id}.json, so resumed downloads don't read the
	 * files again.
	 *
	 * @param string $id    Backup ID.
	 * @param bool   $chain Also the earlier backups of an incremental backup.
	 * @return array{zip: ZipStream, name: string, etag: string, modified: int}|\WP_Error
	 */
	public function archive( string $id, bool $chain = false ) {
		$files = $chain ? $this->chain_archive_files( $id ) : $this->archive_files( $id );
		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$manifest = (array) $this->catalog()->local_manifest( $id );
		$modified = 0;
		$tag      = $id . ( $chain ? '|chain' : '' );
		foreach ( $files as $file ) {
			$mtime    = (int) @filemtime( $file['path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked just before; may race with a delete.
			$modified = max( $modified, $mtime );
			$tag     .= '|' . $file['name'] . '|' . $file['size'] . '|' . $mtime;
		}

		// One cache per backup (the folder of the file), shared by both archives.
		$caches = array();
		$crc    = static function ( int $index, string $path ) use ( &$caches ): int {
			$member     = basename( dirname( $path ) );
			$cache_file = Storage::is_backup_id( $member ) ? Storage::path( 'tmp' ) . '/zip-crc-' . $member . '.json' : '';
			if ( ! isset( $caches[ $member ] ) ) {
				$caches[ $member ] = '' !== $cache_file ? Fs::read_json( $cache_file, 1048576 ) : array();
			}
			$name  = basename( $path );
			$size  = Fs::size( $path );
			$mtime = (int) @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The file may disappear while it is sent.
			$entry = is_array( $caches[ $member ][ $name ] ?? null ) ? $caches[ $member ][ $name ] : array();
			if ( (int) ( $entry['size'] ?? -1 ) === $size && (int) ( $entry['mtime'] ?? -1 ) === $mtime && isset( $entry['crc'] ) ) {
				return (int) $entry['crc'];
			}
			$hex = hash_file( 'crc32b', $path );
			$crc = is_string( $hex ) ? (int) hexdec( $hex ) : 0;
			if ( is_string( $hex ) && '' !== $cache_file ) {
				$caches[ $member ][ $name ] = array(
					'size'  => $size,
					'mtime' => $mtime,
					'crc'   => $crc,
				);
				Fs::write_json( $cache_file, $caches[ $member ] );
			}
			return $crc;
		};

		return array(
			'zip'      => new ZipStream( $files, $crc, (int) ( $manifest['created'] ?? $modified ) ),
			'name'     => $id . ( $chain ? '-chain' : '' ) . '.zip',
			'etag'     => '"' . substr( hash( 'sha256', $tag ), 0, 32 ) . '"',
			'modified' => $modified,
		);
	}

	/**
	 * Stream a backup as one ZIP archive and end the request (Range requests
	 * work), or return why it can't be sent.
	 *
	 * @param string $id    Backup ID.
	 * @param bool   $chain Also the earlier backups of an incremental backup.
	 * @return \WP_Error Only on failure.
	 */
	public function send_archive( string $id, bool $chain = false ): \WP_Error {
		$archive = $this->archive( $id, $chain );
		if ( is_wp_error( $archive ) ) {
			return $archive;
		}
		$zip = $archive['zip'];
		FileStreamer::send_stream(
			$zip->size(),
			$archive['name'],
			'application/zip',
			$archive['etag'],
			$archive['modified'],
			static function ( int $start, int $end ) use ( $zip ): bool {
				return $zip->emit( $start, $end, array( FileStreamer::class, 'write' ), array( FileStreamer::class, 'copy_file' ) );
			}
		);
		exit;
	}

	/**
	 * Path of a file of a backup stored on this server, checked against its
	 * manifest and kept inside the backup's folder.
	 *
	 * @param string $id   Backup ID.
	 * @param string $file File name (as listed in the manifest).
	 * @return string|\WP_Error
	 */
	public function local_file( string $id, string $file ) {
		$manifest = Storage::is_backup_id( $id ) ? $this->catalog()->local_manifest( $id ) : null;
		if ( null === $manifest || ! self::is_file_name( $file ) || ! Catalog::has_file( $manifest, $file ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'This backup file isn\'t stored on this server. If the backup is on a destination, copy it to this server first.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}

		$dir  = Storage::backup_dir( $id );
		$path = $dir . '/' . $file;
		$real = realpath( $path );
		if ( is_link( $path ) || false === $real || 0 !== strpos( wp_normalize_path( $real ), wp_normalize_path( (string) realpath( $dir ) ) . '/' ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Backup file not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		return $path;
	}

	/**
	 * Stream a backup file (path from local_file()) and end the request.
	 *
	 * @param string $path Path.
	 * @param string $file File name.
	 */
	public static function send_file( string $path, string $file ): void {
		FileStreamer::send( $path, $file, self::content_type( $file ) );
	}

	/**
	 * Content type of a backup file.
	 *
	 * @param string $file File name.
	 */
	public static function content_type( string $file ): string {
		if ( '.json' === substr( $file, -5 ) ) {
			return 'application/json';
		}
		if ( '.gz' === substr( $file, -3 ) ) {
			return 'application/gzip';
		}
		return 'application/octet-stream';
	}

	/**
	 * Refresh the cached list of backups on destinations (a job).
	 *
	 * Without a site folder, this site's folder is listed on every
	 * destination that can list files. With another one (for example the
	 * folder of this site's old address after a domain change, see
	 * remote_sites()), that folder is listed and its backups are added to
	 * the list: they count as made by another site (a restore asks for
	 * confirmation and replaces the old address), are downloaded from that
	 * folder, and are never removed by retention rules.
	 *
	 * @param string $site_key Site folder on the destinations ('' = this site's).
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	public function refresh_remote( string $site_key = '' ) {
		$site_key = strtolower( trim( $site_key ) );
		if ( $site_key === $this->plugin->destinations()->site_key() ) {
			$site_key = '';
		}
		if ( '' === $site_key ) {
			return $this->unique_job( 'refresh', array() );
		}
		if ( ! DestinationManager::is_site_key( $site_key ) ) {
			return new \WP_Error( 'symelo_backups_invalid_site_key', __( 'A site folder name can only contain lowercase letters, digits, dots, dashes and underscores, e.g. old-domain.com.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}
		return $this->unique_job( 'refresh', array( 'site_key' => $site_key ) );
	}

	/**
	 * A destination's settings (or its account) now lead to another place:
	 * forget the backups listed there and list the new place, which may hold
	 * backups of this site too. Nothing to do while none were listed.
	 *
	 * @param string $id Destination ID.
	 */
	public function destination_moved( string $id ): void {
		$this->catalog()->invalidate();
		if ( isset( $this->catalog()->remote()[ $id ] ) ) {
			$this->catalog()->forget_destination( $id );
			$this->refresh_remote();
		}
	}

	/**
	 * Site folders at a destination: the folders under its backup folder
	 * that hold at least one backup (this site's own folder included).
	 * Lists every file there, so it may take a while on big destinations.
	 *
	 * @param string $destination_id Destination ID.
	 * @return string[]|\WP_Error Folder names, sorted.
	 */
	public function remote_sites( string $destination_id ) {
		$manager = $this->plugin->destinations();
		$config  = 'local' !== $destination_id ? $manager->get( $destination_id ) : null;
		$type    = null === $config ? null : $manager->type_of( $config );
		if ( null === $config || null === $type ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'That destination doesn\'t exist.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		if ( empty( $type->capabilities()['list'] ) || ! $type->is_available() ) {
			return new \WP_Error( 'symelo_backups_cannot_list', __( 'This destination can\'t list its files, so its folders can\'t be searched.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}

		try {
			$listing = $type->list_files( $config, '' );
		} catch ( \Throwable $e ) {
			$listing = new \WP_Error( 'symelo_backups_list', Message::of( $e ) );
		}
		if ( is_wp_error( $listing ) ) {
			return $listing;
		}

		$sites = array();
		foreach ( (array) $listing as $file ) {
			$parts = explode( '/', trim( str_replace( '\\', '/', (string) ( is_array( $file ) ? ( $file['name'] ?? '' ) : '' ) ), '/' ) );
			if ( count( $parts ) >= 3 && DestinationManager::is_site_key( $parts[0] ) && Storage::is_backup_id( $parts[1] ) ) {
				$sites[ $parts[0] ] = true;
			}
		}
		$sites = array_keys( $sites );
		sort( $sites );
		return array_map( 'strval', $sites );
	}

	/**
	 * Copy a backup (with the backups it builds on) from a destination to
	 * this server (a job), e.g. to download it in the browser.
	 *
	 * @param string $id     Backup ID.
	 * @param string $source Destination ID ('' = a destination that has it complete).
	 * @return array<string, mixed>|\WP_Error
	 */
	public function fetch( string $id, string $source = '' ) {
		if ( ! Storage::is_backup_id( $id ) || null === $this->catalog()->manifest( $id ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Backup not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		return $this->unique_job(
			'download',
			array(
				'backup_id' => $id,
				'source'    => $source,
			)
		);
	}

	/**
	 * Apply the retention rules now (a job).
	 *
	 * @param string[] $scopes See Retention::plan().
	 * @return array<string, mixed>|\WP_Error
	 */
	public function apply_retention( array $scopes = array( 'all' ) ) {
		return $this->unique_job( 'retention', array( 'scopes' => array_values( array_map( 'strval', $scopes ) ) ) );
	}

	/**
	 * Daily: queue retention when local rules would remove something.
	 */
	public function daily(): void {
		if ( ! Installer::is_primary_site() ) {
			return;
		}
		$plan = ( new Retention( $this->plugin, $this->catalog() ) )->plan( array( 'all' ) );
		if ( $plan ) {
			$this->apply_retention( array( 'all' ) );
		}
	}

	/**
	 * The newest complete backup of the whole site or part of it (backups
	 * before updates don't count).
	 *
	 * @return array<string, mixed>|null Summary.
	 */
	public function last_success(): ?array {
		foreach ( $this->list() as $backup ) {
			if ( $backup['complete'] && 'pre-update' !== $backup['type'] && ! $backup['foreign'] ) {
				return $backup;
			}
		}
		return null;
	}

	/**
	 * Facts about this site for the manifest.
	 *
	 * @return array<string, mixed>
	 */
	public function site_info(): array {
		global $wpdb;

		$main = is_multisite() ? get_main_site_id() : 0;
		$home = $main ? get_home_url( $main ) : home_url();
		$site = $main ? get_site_url( $main ) : site_url();
		$name = $main ? (string) get_blog_option( $main, 'blogname' ) : (string) get_bloginfo( 'name' );

		return array(
			'home'              => untrailingslashit( $home ),
			'siteurl'           => untrailingslashit( $site ),
			'abspath'           => trailingslashit( Fs::wp_dir() ),
			'core_dir'          => Fs::core_dir(),
			'content_dir'       => self::relative_dir( Scanner::content_dir() ),
			'uploads_dir'       => self::relative_dir( Scanner::uploads_dir() ),
			'plugins_dir'       => self::relative_dir( Scanner::plugins_dir() ),
			'themes_dir'        => self::relative_dir( get_theme_root() ),
			'table_prefix'      => (string) $wpdb->base_prefix,
			'multisite'         => is_multisite(),
			// Since 1.0.14 (used by the standalone installer of 1.0.14 to 1.0.17).
			'subdomain_install' => is_multisite() && is_subdomain_install(),
			'name'              => wp_specialchars_decode( $name, ENT_QUOTES ),
			'wp_version'        => (string) get_bloginfo( 'version' ),
			'php_version'       => PHP_VERSION,
			'db_version'        => ( new WpDb() )->server_version(),
			'charset'           => (string) $wpdb->charset,
			'collate'           => (string) $wpdb->collate,
			'plugin_version'    => SYMELO_BACKUPS_VERSION,
		);
	}

	/**
	 * URL of the plugin's admin screen.
	 *
	 * @param array<string, string> $args Query arguments (e.g. tab).
	 */
	public static function admin_url( array $args = array() ): string {
		// On multisite the screen is in the main site's admin.
		$base = is_multisite() ? get_admin_url( get_main_site_id(), 'admin.php?page=symelo-backups' ) : admin_url( 'admin.php?page=symelo-backups' );
		return $args ? add_query_arg( $args, $base ) : $base;
	}

	/**
	 * Backups that running jobs are writing or reading.
	 *
	 * @return string[]
	 */
	public function busy_ids(): array {
		$ids = array();
		foreach ( $this->plugin->jobs()->active() as $job ) {
			foreach ( array( $job['options']['backup_id'] ?? '', $job['state']['backup_id'] ?? '' ) as $id ) {
				if ( is_string( $id ) && '' !== $id ) {
					$ids[] = $id;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Earlier backups that a running incremental backup builds on.
	 *
	 * @return string[]
	 */
	private function parent_ids(): array {
		$ids = array();
		foreach ( $this->plugin->jobs()->active() as $job ) {
			$ids = array_merge( $ids, array_map( 'strval', (array) ( $job['state']['parent']['chain'] ?? array() ) ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Backups a restore reads: one being prepared, and one that is prepared
	 * or was interrupted and can still continue (RestoreJob lists them in
	 * restore/{id}/backups.json, which goes with the restore's folder).
	 * Retention leaves them alone.
	 *
	 * @return string[]
	 */
	public function restoring_ids(): array {
		$ids = array();
		foreach ( $this->plugin->jobs()->active() as $job ) {
			if ( in_array( $job['type'], array( 'restore', 'import' ), true ) ) {
				$ids = array_merge( $ids, array( $job['options']['backup_id'] ?? '' ), (array) ( $job['state']['chain'] ?? array() ) );
			}
		}
		$files = glob( Storage::path( 'restore' ) . '/*/' . self::RESTORE_LIST );
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			$ids = array_merge( $ids, array_values( Fs::read_json( (string) $file, 1048576 ) ) );
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $ids ), array( Storage::class, 'is_backup_id' ) ) ) );
	}

	/**
	 * Validate destination IDs.
	 *
	 * @param array<int, mixed> $raw Requested IDs.
	 * @return array{ids: string[], problems: string[], failed: array<string, array{ok: bool, label: string, error: string}>}
	 *         Usable remote destinations, messages, and the results of those that are missing or can't be used here
	 *         (a destination that is turned off is only skipped).
	 */
	private function check_destinations( array $raw ): array {
		$ids      = array();
		$problems = array();
		$failed   = array();
		$manager  = $this->plugin->destinations();

		foreach ( array_unique( array_map( 'strval', $raw ) ) as $id ) {
			if ( 'local' === $id || '' === $id ) {
				continue;
			}
			$config = $manager->get( $id );
			$type   = null === $config ? null : $manager->type_of( $config );
			if ( null === $config || null === $type ) {
				/* translators: %s: destination ID */
				$problems[]    = sprintf( __( 'The destination "%s" doesn\'t exist anymore, so the backup stays on this server only.', 'symelo-backups-and-migration' ), $id );
				$failed[ $id ] = array(
					'ok'    => false,
					'label' => null === $config ? $id : $config->label(),
					'error' => __( 'The destination isn\'t available anymore.', 'symelo-backups-and-migration' ),
				);
			} elseif ( ! $config->enabled() ) {
				/* translators: %s: destination name */
				$problems[] = sprintf( __( 'The destination "%s" is turned off and was skipped.', 'symelo-backups-and-migration' ), $config->label() );
			} elseif ( ! $type->is_available() ) {
				/* translators: 1: destination name, 2: reason */
				$problems[]    = sprintf( __( 'The destination "%1$s" can\'t be used on this server: %2$s', 'symelo-backups-and-migration' ), $config->label(), $type->unavailable_reason() );
				$failed[ $id ] = array(
					'ok'    => false,
					'label' => $config->label(),
					'error' => $type->unavailable_reason(),
				);
			} else {
				$ids[] = $id;
			}
		}
		return array(
			'ids'      => $ids,
			'problems' => $problems,
			'failed'   => $failed,
		);
	}

	/**
	 * Whether a remote-only backup is foreign (from the refresh results).
	 *
	 * @param string $id Backup ID.
	 */
	private function remote_foreign( string $id ): bool {
		foreach ( $this->catalog()->remote() as $entry ) {
			if ( isset( $entry['backups'][ $id ] ) ) {
				return $this->catalog()->remote_entry_foreign( (array) $entry['backups'][ $id ] );
			}
		}
		return false;
	}

	/**
	 * Queue a job unless the same one is already waiting.
	 *
	 * @param string               $type    Job type.
	 * @param array<string, mixed> $options Options.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function unique_job( string $type, array $options ) {
		$jobs = $this->plugin->jobs();
		foreach ( $jobs->active() as $job ) {
			if ( $type === $job['type'] && 'queued' === $job['status'] && $options === $job['options'] ) {
				return $job;
			}
		}
		try {
			return $jobs->create( $type, $options );
		} catch ( \Exception $e ) {
			return new \WP_Error( 'symelo_backups_job', Message::of( $e ), array( 'status' => 500 ) );
		}
	}

	/**
	 * A folder relative to the file root (Fs::root(); absolute when it is outside).
	 *
	 * @param string $dir Folder.
	 */
	private static function relative_dir( string $dir ): string {
		$relative = Fs::relative( untrailingslashit( wp_normalize_path( $dir ) ) );
		return null === $relative ? untrailingslashit( wp_normalize_path( $dir ) ) : $relative;
	}
}
