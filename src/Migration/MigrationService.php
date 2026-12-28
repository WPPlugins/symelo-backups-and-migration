<?php
/**
 * Moving a site: export packages, upload or pull them, import them.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Migration;

use Symelo\Backups\Backups\Catalog;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Plugin;
use Symelo\Backups\Restore\RestoreService;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Appends uploaded chunks to large files in our own storage folder.

/**
 * A migration package is a "migration" backup: every component (never
 * wp-config.php). The new site is a WordPress installation with this
 * plugin, set up first; the package reaches it in one of these ways:
 *
 * - browser upload: chunks of at most max_chunk_size() bytes to
 *   admin-ajax.php?action=symelo_backups_upload_chunk (protocol in
 *   docs/architecture.md, section 9.2), into import/{backup id}/;
 * - migration link: the new site pulls the files from the old one
 *   (Migration\Pull).
 *
 * Files placed in import/{backup id}/ by FTP work the same way. import()
 * restores a package with this site's URLs and paths.
 */
final class MigrationService {

	const UPLOAD_ACTION = 'symelo_backups_upload_chunk';
	const UPLOAD_NONCE  = 'symelo_backups_upload';
	const MAX_CHUNK     = 8388608;
	const MAX_MANIFEST  = 52428800;

	/**
	 * Imported packages (and their working files) are deleted this many days
	 * after the import finished.
	 */
	const KEEP_IMPORTED_DAYS = 7;

	/**
	 * Marker file in import/{id}/ that the restorer writes when an import of
	 * the package has finished (content: the time).
	 */
	const IMPORTED_MARKER = '.imported';

	/**
	 * File in import/{id}/ with the package key of a pulled package, when
	 * the migration link carried it ({"key_enc": Crypto-encrypted key}).
	 */
	const KEY_FILE = '.package-key.json';

	/**
	 * Option: when the import folder was last cleaned up (also done on an
	 * admin visit, for sites where WP-Cron doesn't run).
	 */
	const CLEANUP_OPTION = 'symelo_backups_imports_cleaned';

	/**
	 * Package ID => when its import finished (see imported()).
	 *
	 * @var array<string, int>|null
	 */
	private ?array $imported = null;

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
	 * Register the upload and pull endpoints.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::UPLOAD_ACTION, array( $this, 'handle_upload' ) );
		add_action( 'admin_init', array( $this, 'maybe_cleanup_imports' ) );
		( new Pull( $this->plugin ) )->register();
	}

	/**
	 * When packages were imported: package ID => time the import finished.
	 * Only the restorer's marker (import/{id}/.imported) counts, written when
	 * the restore of the package finished. A finished "import" job only says
	 * that the restore was prepared: when it never ran, the package is still
	 * needed. Packages imported by versions before 1.0.3 have no marker and
	 * stay until the admin deletes them.
	 *
	 * @return array<string, int>
	 */
	public function imported(): array {
		if ( null !== $this->imported ) {
			return $this->imported;
		}
		$found = array();
		foreach ( (array) glob( Storage::path( 'import' ) . '/*/' . self::IMPORTED_MARKER ) as $marker ) {
			$id   = basename( dirname( (string) $marker ) );
			$time = (int) trim( (string) file_get_contents( (string) $marker, false, null, 0, 32 ) );
			if ( Storage::is_backup_id( $id ) && $time > 0 ) {
				$found[ $id ] = $time;
			}
		}
		$this->imported = $found;
		return $found;
	}

	/**
	 * When an imported package is deleted automatically (0: not imported, kept).
	 *
	 * @param string $backup_id Package ID.
	 */
	public function deleted_on( string $backup_id ): int {
		$imported = $this->imported()[ $backup_id ] ?? 0;
		return $imported > 0 ? $imported + self::KEEP_IMPORTED_DAYS * DAY_IN_SECONDS : 0;
	}

	/**
	 * Delete packages imported more than KEEP_IMPORTED_DAYS days ago (daily,
	 * and on an admin visit when the daily run is late). Packages a running
	 * job uses are kept for the next run.
	 *
	 * @return string[] IDs of the deleted packages.
	 */
	public function cleanup_imports(): array {
		update_option( self::CLEANUP_OPTION, time(), false );
		$this->imported = null;
		$deleted        = array();
		foreach ( $this->imported() as $id => $time ) {
			$due = $this->deleted_on( (string) $id );
			if ( $due <= 0 || $due > time() || ! is_dir( Storage::path( 'import' ) . '/' . $id ) ) {
				continue;
			}
			if ( true === $this->delete_import( (string) $id ) ) {
				$deleted[] = (string) $id;
			}
		}
		$this->imported = null;
		return $deleted;
	}

	/**
	 * On an admin screen: clean up the import folder when the daily run
	 * hasn't for 12 hours (WP-Cron turned off or never triggered).
	 */
	public function maybe_cleanup_imports(): void {
		if ( wp_doing_ajax() || ! current_user_can( Plugin::capability() ) ) {
			return;
		}
		if ( (int) get_option( self::CLEANUP_OPTION, 0 ) > time() - 12 * HOUR_IN_SECONDS ) {
			return;
		}
		try {
			$this->cleanup_imports();
		} catch ( \Throwable $e ) {
			update_option( self::CLEANUP_OPTION, time(), false );
		}
	}

	/**
	 * Bytes per upload request: below upload_max_filesize and post_max_size
	 * (with room for the other fields), at most 8 MB.
	 */
	public function max_chunk_size(): int {
		$upload = wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) );
		$post   = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$limits = array( self::MAX_CHUNK );
		if ( $upload > 0 ) {
			$limits[] = $upload;
		}
		if ( $post > 0 ) {
			$limits[] = $post - 65536;
		}
		return max( 65536, (int) min( $limits ) );
	}

	/**
	 * Make a migration package (a job). The package key (24 random letters
	 * and digits; called installer_key in job data and installer.json, from
	 * versions that also offered a standalone installer) is in the returned
	 * job's result.installer_key now, and in the finished job's result for
	 * two hours (stored encrypted); installer.json keeps its bcrypt hash and,
	 * when the key encrypts the package (encrypt, on by default), the key
	 * itself encrypted (key_enc), for restores here and migration links.
	 *
	 * @param array<string, mixed> $options encrypt (bool, default true: with the package key), note.
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	public function export( array $options ) {
		$key  = wp_generate_password( 24, false );
		$args = array(
			'components'         => Settings::COMPONENTS,
			'trigger'            => 'migration',
			'type'               => 'full',
			'destinations'       => array(),
			'note'               => isset( $options['note'] ) ? (string) $options['note'] : __( 'Migration package', 'symelo-backups-and-migration' ),
			'installer_key_hash' => self::key_hash( $key ),
			'installer_key_enc'  => Crypto::encrypt( $key ),
			// Package files may sit on a web server until they are imported:
			// encrypted with the key, they are useless without it.
			'encrypt'            => ! array_key_exists( 'encrypt', $options ) || (bool) $options['encrypt'],
			'encrypt_with_key'   => true,
		);

		$job = $this->plugin->backups()->start( $args );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$job['result']['installer_key'] = $key;
		return $job;
	}

	/**
	 * The package key that encrypts a package, when this site knows it: a
	 * package made here (installer.json) or one pulled with a migration link
	 * that carried it (import/{id}/.package-key.json). '' otherwise.
	 *
	 * @param string $backup_id Package ID.
	 */
	public static function package_key( string $backup_id ): string {
		if ( ! Storage::is_backup_id( $backup_id ) ) {
			return '';
		}
		$enc = (string) ( Fs::read_json( Storage::backup_dir( $backup_id ) . '/installer.json' )['key_enc'] ?? '' );
		if ( '' === $enc ) {
			$enc = (string) ( Fs::read_json( Storage::path( 'import' ) . '/' . $backup_id . '/' . self::KEY_FILE )['key_enc'] ?? '' );
		}
		$key = '' !== $enc ? Crypto::decrypt( $enc ) : null;
		return is_string( $key ) ? $key : '';
	}

	/**
	 * Hash of a package key as stored in installer.json (bcrypt).
	 *
	 * @param string $key Package key.
	 */
	public static function key_hash( string $key ): string {
		return password_hash( $key, PASSWORD_BCRYPT, array( 'cost' => 10 ) );
	}

	/**
	 * A fresh migration link for a migration package of this site.
	 *
	 * @param string $backup_id Backup ID.
	 * @return array{link: string, expires: int}|\WP_Error
	 */
	public function migration_link( string $backup_id ) {
		$manifest = Storage::is_backup_id( $backup_id ) ? $this->plugin->backups()->catalog()->local_manifest( $backup_id ) : null;
		if ( null === $manifest || 'migration' !== ( $manifest['type'] ?? '' ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Migration package not found on this server.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		return ( new Pull( $this->plugin ) )->create( $backup_id );
	}

	/**
	 * Packages in import/: id, created, site_home, size, complete, missing,
	 * encrypted, foreign, type, components, wp_version, newer_wp (made with
	 * a newer WordPress than this site runs), multisite. Newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function imports(): array {
		$packages = array();
		foreach ( (array) glob( Storage::path( 'import' ) . '/*', GLOB_ONLYDIR ) as $dir ) {
			$id = basename( (string) $dir );
			if ( Storage::is_backup_id( $id ) ) {
				$packages[] = $this->package( $id );
			}
		}
		usort(
			$packages,
			static function ( $a, $b ) {
				return array( $b['created'], $b['id'] ) <=> array( $a['created'], $a['id'] );
			}
		);
		return $packages;
	}

	/**
	 * Status of one package in import/.
	 *
	 * @param string $backup_id Backup ID.
	 * @return array<string, mixed>
	 */
	public function package( string $backup_id ): array {
		$dir      = Storage::path( 'import' ) . '/' . $backup_id;
		$manifest = Catalog::read_manifest( $dir . '/manifest.json' );
		if ( null !== $manifest && $manifest['id'] !== $backup_id ) {
			$manifest = null;
		}

		$size = 0;
		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			if ( is_file( (string) $file ) ) {
				$size += Fs::size( (string) $file );
			}
		}

		$missing = array();
		if ( null === $manifest ) {
			$missing[] = 'manifest.json';
		} else {
			foreach ( Catalog::file_info( $manifest ) as $name => $info ) {
				if ( ! is_file( $dir . '/' . $name ) || ( $info['size'] >= 0 && Fs::size( $dir . '/' . $name ) !== $info['size'] ) ) {
					$missing[] = $name;
				}
			}
		}

		$created = (int) ( $manifest['created'] ?? 0 );
		if ( 0 === $created && preg_match( '/^(\d{8})-(\d{6})-/', $backup_id, $matches ) ) {
			$time    = \DateTime::createFromFormat( 'Ymd His', $matches[1] . ' ' . $matches[2], new \DateTimeZone( 'UTC' ) );
			$created = $time ? $time->getTimestamp() : 0;
		}

		return array(
			'id'         => $backup_id,
			'created'    => $created,
			'site_home'  => (string) ( $manifest['site']['home'] ?? '' ),
			'size'       => $size,
			'complete'   => null !== $manifest && ! $missing,
			'missing'    => $missing,
			'encrypted'  => null !== $manifest && ! empty( $manifest['encryption'] ),
			// Its package key came with the migration link: nothing to enter.
			'key_known'  => null !== $manifest && ! empty( $manifest['encryption'] ) && '' !== self::package_key( $backup_id ),
			'foreign'    => null !== $manifest && $this->plugin->backups()->catalog()->is_foreign( $manifest ),
			'type'       => (string) ( $manifest['type'] ?? '' ),
			'components' => array_values( (array) ( $manifest['components'] ?? array() ) ),
			'wp_version' => (string) ( $manifest['site']['wp_version'] ?? '' ),
			// Made with a newer WordPress than this site runs (an import doesn't update WordPress).
			'newer_wp'   => null !== $manifest && RestoreService::newer_wordpress( $manifest ),
			'multisite'  => null !== $manifest && ! empty( $manifest['site']['multisite'] ),
		);
	}

	/**
	 * Remove a package from import/.
	 *
	 * @param string $backup_id Backup ID.
	 * @return true|\WP_Error
	 */
	public function delete_import( string $backup_id ) {
		if ( ! Storage::is_backup_id( $backup_id ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Package not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		$base = Storage::path( 'import' );
		$dir  = $base . '/' . $backup_id;
		if ( ! is_dir( $dir ) ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'Package not found.', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		if ( in_array( $backup_id, $this->plugin->backups()->busy_ids(), true ) ) {
			return new \WP_Error( 'symelo_backups_busy', __( 'This package is being used by a running job. Try again when it has finished.', 'symelo-backups-and-migration' ), array( 'status' => 409 ) );
		}
		if ( ! Fs::delete_tree( $dir, $base ) ) {
			return new \WP_Error( 'symelo_backups_delete_failed', __( 'The package could not be deleted completely. Check the folder permissions.', 'symelo-backups-and-migration' ), array( 'status' => 500 ) );
		}
		return true;
	}

	/**
	 * Download a package from another site's migration link (a job).
	 *
	 * @param string $migration_link Link as pasted.
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	public function pull( string $migration_link ) {
		$link = Pull::parse( $migration_link );
		if ( is_wp_error( $link ) ) {
			return $link;
		}
		if ( untrailingslashit( $link['site'] ) === $this->plugin->backups()->site_info()['home'] && null !== $this->plugin->backups()->catalog()->local_manifest( $link['id'] ) ) {
			return new \WP_Error( 'symelo_backups_same_site', __( 'This migration link is from this site. Paste it into the site you are moving to.', 'symelo-backups-and-migration' ), array( 'status' => 400 ) );
		}

		$jobs = $this->plugin->jobs();
		foreach ( $jobs->active() as $job ) {
			if ( 'pull' === $job['type'] && ( $job['options']['id'] ?? '' ) === $link['id'] ) {
				return $job;
			}
		}

		// Ask the other site first, so a refused link or an unreachable site
		// is reported now instead of failing the job later.
		$check = Pull::check( $link );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		try {
			return $jobs->create(
				'pull',
				array(
					'site'    => $link['site'],
					'url'     => $link['url'],
					'id'      => $link['id'],
					'expires' => $link['expires'],
					'sig_enc' => Crypto::encrypt( $link['sig'] ),
					'key_enc' => '' !== $link['key'] ? Crypto::encrypt( $link['key'] ) : '',
				)
			);
		} catch ( \Exception $e ) {
			return new \WP_Error( 'symelo_backups_job', Message::of( $e ), array( 'status' => 500 ) );
		}
	}

	/**
	 * Import a package (a job, like RestoreService::prepare()): the old
	 * site's URLs and paths are replaced with this site's; core files and
	 * wp-config.php are never restored.
	 *
	 * @param string               $backup_id Package ID.
	 * @param array<string, mixed> $options   components, password, confirm_foreign.
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	public function import( string $backup_id, array $options ) {
		$package = Storage::is_backup_id( $backup_id ) ? $this->package( $backup_id ) : null;
		if ( null === $package || ! $package['complete'] ) {
			return new \WP_Error(
				'symelo_backups_incomplete',
				null === $package
					? __( 'Package not found.', 'symelo-backups-and-migration' )
					/* translators: %s: list of file names */
					: sprintf( __( 'This package isn\'t complete yet. Missing: %s', 'symelo-backups-and-migration' ), implode( ', ', $package['missing'] ) ),
				array( 'status' => 400 )
			);
		}
		return $this->plugin->restore()->prepare_import( $backup_id, $options );
	}

	/**
	 * Receive one chunk of an uploaded package file (admin-ajax handler).
	 */
	public function handle_upload(): void {
		check_ajax_referer( self::UPLOAD_NONCE );
		if ( ! current_user_can( Plugin::capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to upload packages.', 'symelo-backups-and-migration' ) ), 403 );
		}

		$name      = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';
		$size      = isset( $_POST['size'] ) ? (int) $_POST['size'] : -1;
		$offset    = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : -1;

		if ( ! Storage::is_backup_id( $backup_id ) || ! self::valid_name( $name, $backup_id ) ) {
			self::upload_error( __( 'Only the files of a Symelo Backups package can be uploaded here (manifest.json and the .sql.gz, .tar.gz and .index.gz files).', 'symelo-backups-and-migration' ), 400 );
		}
		if ( $size < 0 || $offset < 0 || $offset > $size || ( 'manifest.json' === $name && $size > self::MAX_MANIFEST ) ) {
			self::upload_error( __( 'The upload request is invalid.', 'symelo-backups-and-migration' ), 400 );
		}

		$dir = Storage::path( 'import' ) . '/' . $backup_id;
		if ( ! Fs::mkdir( $dir ) ) {
			self::upload_error( __( 'The import folder could not be created. Check the free disk space and permissions.', 'symelo-backups-and-migration' ), 500 );
		}
		$final = $dir . '/' . $name;
		$part  = $final . '.part';

		// Already complete?
		if ( is_file( $final ) ) {
			if ( Fs::size( $final ) === $size ) {
				self::upload_response( $size, true, $this->package( $backup_id ) );
			}
			if ( 0 !== $offset ) {
				self::upload_response( 0, false, null );
			}
			Fs::delete( $final ); // A different file with the same name: start over.
		}

		$current = Fs::size( $part );
		if ( $offset !== $current ) {
			// Out of order: tell the browser where to continue.
			self::upload_response( $current, false, null );
		}

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- The uploaded temporary file is only read after is_uploaded_file().
		$chunk = isset( $_FILES['chunk'] ) && is_array( $_FILES['chunk'] ) ? $_FILES['chunk'] : null;
		$tmp   = is_array( $chunk ) && isset( $chunk['tmp_name'] ) ? (string) $chunk['tmp_name'] : '';
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput
		$bytes = is_array( $chunk ) && isset( $chunk['size'] ) ? (int) $chunk['size'] : 0;
		$error = is_array( $chunk ) && isset( $chunk['error'] ) ? (int) $chunk['error'] : UPLOAD_ERR_NO_FILE;

		if ( $size > 0 && ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) ) {
			self::upload_error( __( 'The chunk didn\'t arrive. The server may limit upload sizes; try again.', 'symelo-backups-and-migration' ), 400 );
		}
		if ( $bytes > $this->max_chunk_size() || $offset + $bytes > $size || ( $bytes <= 0 && $size > 0 ) ) {
			self::upload_error( __( 'The chunk has the wrong size.', 'symelo-backups-and-migration' ), 400 );
		}
		if ( 0 === $offset ) {
			$free = Storage::free_space();
			if ( null !== $free && $free < $size + 52428800 ) {
				self::upload_error(
					sprintf(
						/* translators: 1: file size, 2: free space */
						__( 'There isn\'t enough free disk space for this file: it needs %1$s and %2$s is free.', 'symelo-backups-and-migration' ),
						size_format( $size ),
						size_format( $free )
					),
					507
				);
			}
		}

		// Append under a lock, so two requests for the same file can't interleave.
		$received = $current;
		if ( $bytes > 0 ) {
			$appended = Fs::append_chunk( $part, $offset, $tmp );
			if ( 'failed' === $appended['status'] ) {
				self::upload_error( __( 'The file could not be written. Check the free disk space and permissions.', 'symelo-backups-and-migration' ), 500 );
			}
			if ( 'moved' === $appended['status'] ) {
				self::upload_response( $appended['size'], false, null );
			}
			if ( 'ok' !== $appended['status'] || $appended['size'] !== $offset + $bytes ) {
				// Cut back to the last good offset; the browser resends the chunk.
				$handle = Fs::open_append( $part, $offset );
				Fs::close( $handle );
				self::upload_error( __( 'Writing the file failed. The disk may be full.', 'symelo-backups-and-migration' ), 500 );
			}
			$received = $offset + $bytes;
		} elseif ( ! is_file( $part ) ) {
			touch( $part ); // An empty file.
		}

		if ( $received < $size ) {
			self::upload_response( $received, false, null );
		}

		// Complete.
		if ( ! Fs::rename( $part, $final ) ) {
			self::upload_error( __( 'The uploaded file could not be saved.', 'symelo-backups-and-migration' ), 500 );
		}
		if ( 'manifest.json' === $name ) {
			$manifest = Catalog::read_manifest( $final );
			if ( null === $manifest || $manifest['id'] !== $backup_id ) {
				Fs::delete( $final );
				self::upload_error( __( 'This manifest.json isn\'t a valid Symelo Backups package description, or it belongs to another package.', 'symelo-backups-and-migration' ), 400 );
			}
		}
		self::upload_response( $size, true, $this->package( $backup_id ) );
	}

	/**
	 * Whether a file name belongs to a package (section 4 of the architecture).
	 *
	 * @param string $name      File name.
	 * @param string $backup_id Backup ID.
	 */
	private static function valid_name( string $name, string $backup_id ): bool {
		if ( 'manifest.json' === $name ) {
			return true;
		}
		return (bool) preg_match( '/^' . preg_quote( $backup_id, '/' ) . '\.(?:database\.sql\.gz|files\.[1-9]\d{0,4}\.tar\.gz|index\.gz)(?:\.enc)?$/', $name );
	}

	/**
	 * Send the upload response and end the request.
	 *
	 * @param int                       $received Bytes on the server.
	 * @param bool                      $complete Whether the file is complete.
	 * @param array<string, mixed>|null $package  Package status when complete.
	 */
	private static function upload_response( int $received, bool $complete, ?array $package ): void {
		wp_send_json_success(
			array(
				'received' => $received,
				'complete' => $complete,
				'package'  => null === $package ? null : array(
					'id'       => $package['id'],
					'complete' => $package['complete'],
					'missing'  => $package['missing'],
				),
			)
		);
	}

	/**
	 * Send an upload error and end the request.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function upload_error( string $message, int $status ): void {
		wp_send_json_error( array( 'message' => $message ), $status );
	}
}
