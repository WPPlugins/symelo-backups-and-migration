<?php
/**
 * Starting restores.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restore;

use Symelo\Backups\Backups\Catalog;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Format\BlockReader;
use Symelo\Backups\Migration\MigrationService;
use Symelo\Backups\Plugin;
use Symelo\Backups\Settings\Settings;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a restore request right away (so the admin sees mistakes at once:
 * unknown backup, an unconfirmed backup from another site, a wrong
 * password) and queues the job that prepares it (Jobs\RestoreJob). The
 * job's result.restorer_url is where the admin's browser goes next; the
 * standalone restorer does the actual work.
 */
final class RestoreService {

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
	 * Nothing to hook: restores run in jobs and in the restorer.
	 */
	public function register(): void {
	}

	/**
	 * Prepare a restore (a job).
	 *
	 * @param string               $backup_id Backup ID.
	 * @param array<string, mixed> $options   components, source ("local" or a destination ID),
	 *                                        password (for backups encrypted with another password),
	 *                                        replace_urls (default: when the home URL differs),
	 *                                        delete_extra (plugins/themes), confirm_foreign.
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	public function prepare( string $backup_id, array $options ) {
		if ( ! Storage::is_backup_id( $backup_id ) ) {
			return self::error( 'symelo_backups_not_found', __( 'Backup not found.', 'symelo-backups-and-migration' ), 404 );
		}

		$catalog = $this->plugin->backups()->catalog();
		$catalog->invalidate();
		$local    = $catalog->local_manifest( $backup_id );
		$manifest = null !== $local ? $local : $catalog->manifest( $backup_id );
		if ( null === $manifest ) {
			return self::error( 'symelo_backups_not_found', __( 'Backup not found. Refresh the backup list and try again.', 'symelo-backups-and-migration' ), 404 );
		}

		// Where to take it from.
		$source = isset( $options['source'] ) ? (string) $options['source'] : '';
		if ( '' === $source ) {
			$source = null !== $local ? 'local' : '';
			foreach ( $catalog->locations( $backup_id ) as $location => $complete ) {
				if ( '' === $source && $complete ) {
					$source = (string) $location;
				}
			}
		}
		if ( '' === $source || ! $catalog->complete_at( $backup_id, $source ) ) {
			return self::error( 'symelo_backups_not_found', __( 'This backup isn\'t complete at the chosen location. Choose another copy or refresh the backup list.', 'symelo-backups-and-migration' ), 400 );
		}
		if ( ! $catalog->chain_complete_at( $manifest, $source ) && ! $this->chain_available( $catalog, $manifest ) ) {
			return self::error( 'symelo_backups_chain_missing', __( 'An earlier backup that this incremental backup builds on is missing, so it can\'t be restored.', 'symelo-backups-and-migration' ), 409 );
		}

		$components = $this->components( $manifest, $options );
		if ( is_wp_error( $components ) ) {
			return $components;
		}
		$mismatch = self::site_mismatch( $manifest, $components, false );
		if ( null !== $mismatch ) {
			return $mismatch;
		}

		$confirm = ! empty( $options['confirm_foreign'] );
		$foreign = null !== $local ? $catalog->is_foreign( $local ) : $this->remote_foreign( $catalog, $backup_id );
		if ( $foreign && ! $confirm ) {
			return self::foreign_error();
		}

		$options  = self::with_package_key( $options, $backup_id );
		$password = $this->password( $manifest, $options, null !== $local ? Storage::backup_dir( $backup_id ) : '' );
		if ( is_wp_error( $password ) ) {
			return $password;
		}

		return $this->queue(
			'restore',
			array(
				'backup_id'       => $backup_id,
				'source'          => $source,
				'components'      => $components,
				'password_enc'    => isset( $options['password'] ) && '' !== (string) $options['password'] ? Crypto::encrypt( (string) $options['password'] ) : '',
				'replace_urls'    => array_key_exists( 'replace_urls', $options ) && null !== $options['replace_urls'] ? (bool) $options['replace_urls'] : null,
				'delete_extra'    => ! empty( $options['delete_extra'] ),
				'confirm_foreign' => $confirm,
				'requested_by'    => get_current_user_id(),
			)
		);
	}

	/**
	 * Prepare the import of an uploaded or pulled migration package (used by
	 * MigrationService::import()). The old site's URLs and paths are
	 * replaced with this site's; core files and wp-config.php are never
	 * restored. Multisite packages only go into a multisite network at the
	 * same address, single-site packages only into a single site (see
	 * site_mismatch()). When the package was made with a newer WordPress,
	 * the job gets a warning.
	 *
	 * @param string               $backup_id Package ID (folder in import/).
	 * @param array<string, mixed> $options   components, password, confirm_foreign.
	 * @return array<string, mixed>|\WP_Error The job.
	 */
	public function prepare_import( string $backup_id, array $options ) {
		if ( ! Storage::is_backup_id( $backup_id ) ) {
			return self::error( 'symelo_backups_not_found', __( 'Package not found.', 'symelo-backups-and-migration' ), 404 );
		}
		$dir      = Storage::path( 'import' ) . '/' . $backup_id;
		$manifest = Catalog::read_manifest( $dir . '/manifest.json' );
		if ( null === $manifest || $manifest['id'] !== $backup_id ) {
			return self::error( 'symelo_backups_incomplete', __( 'This package isn\'t complete yet: its manifest.json is missing or invalid.', 'symelo-backups-and-migration' ), 400 );
		}
		foreach ( Catalog::chain_of( $manifest ) as $member ) {
			if ( $member !== $backup_id && ! is_file( Storage::path( 'import' ) . '/' . $member . '/manifest.json' ) ) {
				return self::error(
					'symelo_backups_chain_missing',
					sprintf(
						/* translators: %s: backup ID */
						__( 'This package builds on the backup %s, which isn\'t on this server. Upload it too.', 'symelo-backups-and-migration' ),
						$member
					),
					409
				);
			}
		}

		$options['components'] = array_values( array_diff( (array) ( $options['components'] ?? $manifest['components'] ?? array() ), array( 'core' ) ) );
		$components            = $this->components( $manifest, $options );
		if ( is_wp_error( $components ) ) {
			return $components;
		}
		$mismatch = self::site_mismatch( $manifest, $components, true );
		if ( null !== $mismatch ) {
			return $mismatch;
		}

		$confirm = ! empty( $options['confirm_foreign'] );
		if ( $this->plugin->backups()->catalog()->is_foreign( $manifest ) && ! $confirm ) {
			return self::foreign_error();
		}

		$options  = self::with_package_key( $options, $backup_id );
		$password = $this->password( $manifest, $options, $dir );
		if ( is_wp_error( $password ) ) {
			return $password;
		}

		return $this->queue(
			'import',
			array(
				'backup_id'       => $backup_id,
				'source'          => 'import',
				'components'      => $components,
				'password_enc'    => isset( $options['password'] ) && '' !== (string) $options['password'] ? Crypto::encrypt( (string) $options['password'] ) : '',
				'replace_urls'    => true,
				'delete_extra'    => false,
				'confirm_foreign' => $confirm,
				'requested_by'    => get_current_user_id(),
			)
		);
	}

	/**
	 * Why a backup can't go into this site, or null when it can.
	 *
	 * Files from a site with another folder layout (core_dir) don't fit.
	 * A multisite network's database doesn't work in a single site and the
	 * other way round, so both are refused. A network's database also holds
	 * the network's domain and path (wp_site, wp_blogs), which must match
	 * wp-config.php: a dashboard restore or import keeps this site's
	 * wp-config.php and can't move them, so a network backup from another
	 * address is refused too. Refusing is the safe
	 * choice here: a network whose domain doesn't match can't be opened,
	 * not even to log in. Restores without the database only need a fitting layout.
	 *
	 * @param array<string, mixed> $manifest   Manifest of the backup to restore.
	 * @param string[]             $components Components to restore.
	 * @param bool                 $import     Whether it's a migration package (for the wording).
	 */
	public static function site_mismatch( array $manifest, array $components, bool $import ): ?\WP_Error {
		// Files of a site that kept WordPress in a subfolder next to
		// wp-content (Fs::root()) only fit the same layout.
		$core = trim( (string) ( $manifest['site']['core_dir'] ?? '' ), '/' );
		if ( '' !== $core && array_diff( $components, array( 'database' ) ) ) {
			$wp = strtolower( Fs::wp_dir() );
			if ( strtolower( substr( $wp, -strlen( $core ) - 1 ) ) !== '/' . strtolower( $core ) ) {
				return self::error(
					'symelo_backups_layout_mismatch',
					sprintf(
						/* translators: 1: folder name, 2: folder path */
						__( 'This backup comes from a site that kept WordPress in the folder "%1$s", next to its wp-content folder, but WordPress is in %2$s here. Its files only fit the same layout: restore the database on its own, or set up WordPress the same way first.', 'symelo-backups-and-migration' ),
						$core,
						Fs::wp_dir()
					),
					409
				);
			}
		}

		if ( ! in_array( 'database', $components, true ) ) {
			return null;
		}
		$network = ! empty( $manifest['site']['multisite'] );

		if ( $network && ! is_multisite() ) {
			return self::error(
				'symelo_backups_multisite_mismatch',
				$import
					? __( 'This package comes from a multisite network, but this site is a single site. Importing it here would break the site. Set up a network at the same address first (Tools → Network Setup), with this plugin network-activated, then import the package there.', 'symelo-backups-and-migration' )
					: __( 'This backup comes from a multisite network, but this site is a single site. Restoring its database here would break the site. Set up a network at the same address first (Tools → Network Setup), with this plugin network-activated, then restore it there.', 'symelo-backups-and-migration' ),
				409
			);
		}
		if ( ! $network && is_multisite() ) {
			return self::error(
				'symelo_backups_multisite_mismatch',
				$import
					? __( 'This package comes from a single site, but this site is a multisite network. Importing it would replace the whole network with one site. Import it into a single-site WordPress instead.', 'symelo-backups-and-migration' )
					: __( 'This backup comes from a single site, but this site is a multisite network. Restoring its database would replace the whole network with one site. Restore it into a single-site WordPress instead.', 'symelo-backups-and-migration' ),
				409
			);
		}

		if ( $network ) {
			$old = self::network_address( (string) ( $manifest['site']['home'] ?? '' ) );
			$new = self::network_address( get_home_url( get_main_site_id() ) );
			if ( '' !== $old && '' !== $new && $old !== $new ) {
				return self::error(
					'symelo_backups_network_moved',
					sprintf(
						$import
							/* translators: 1: old network address, 2: this network's address */
							? __( 'This network package was made at %1$s, but this network is at %2$s. An import can\'t move a network to another domain or path: import it into a network set up at %1$s.', 'symelo-backups-and-migration' )
							/* translators: 1: old network address, 2: this network's address */
							: __( 'This network backup was made at %1$s, but this network is at %2$s. A restore can\'t move a network to another domain or path: restore it into a network set up at %1$s.', 'symelo-backups-and-migration' ),
						$old,
						$new
					),
					409
				);
			}
		}
		return null;
	}

	/**
	 * A network's domain (with port) and path from its main site's address,
	 * compared as WordPress does ('' when unknown).
	 *
	 * @param string $home Main site address.
	 */
	private static function network_address( string $home ): string {
		$parts = wp_parse_url( untrailingslashit( $home ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . rtrim( (string) ( $parts['path'] ?? '' ), '/' ) . '/';
	}

	/**
	 * Whether a package was made with a newer WordPress than this site runs.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	public static function newer_wordpress( array $manifest ): bool {
		$version = (string) ( $manifest['site']['wp_version'] ?? '' );
		return '' !== $version && version_compare( $version, (string) get_bloginfo( 'version' ), '>' );
	}

	/**
	 * Components to restore (all of the backup's by default).
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param array<string, mixed> $options  Options.
	 * @return string[]|\WP_Error
	 */
	private function components( array $manifest, array $options ) {
		$available = array_values( array_intersect( Settings::COMPONENTS, (array) ( $manifest['components'] ?? array() ) ) );
		if ( empty( $options['components'] ) ) {
			return $available;
		}
		$chosen = array_values( array_intersect( $available, array_map( 'strval', (array) $options['components'] ) ) );
		if ( ! $chosen ) {
			return self::error( 'symelo_backups_no_components', __( 'None of the chosen parts are in this backup.', 'symelo-backups-and-migration' ), 400 );
		}
		return $chosen;
	}

	/**
	 * Options with the package key as the password, when none
	 * was given and the package is encrypted with a key this site knows.
	 *
	 * @param array<string, mixed> $options   Options.
	 * @param string               $backup_id Backup or package ID.
	 * @return array<string, mixed>
	 */
	private static function with_package_key( array $options, string $backup_id ): array {
		if ( '' === (string) ( $options['password'] ?? '' ) ) {
			$key = MigrationService::package_key( $backup_id );
			if ( '' !== $key ) {
				$options['password'] = $key;
			}
		}
		return $options;
	}

	/**
	 * Check the encryption password when the files are on this server (for
	 * remote backups the job checks it after downloading).
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param array<string, mixed> $options  Options (password).
	 * @param string               $dir      Folder with the files ('' when remote).
	 * @return true|\WP_Error
	 */
	private function password( array $manifest, array $options, string $dir ) {
		if ( empty( $manifest['encryption'] ) ) {
			return true;
		}
		$password = isset( $options['password'] ) ? (string) $options['password'] : '';
		if ( '' === $password ) {
			$password = $this->plugin->settings()->encryption_password();
		}
		if ( '' === $password ) {
			return self::error( 'symelo_backups_password_required', __( 'This backup is encrypted. Enter the password it was made with.', 'symelo-backups-and-migration' ), 400 );
		}
		if ( '' === $dir ) {
			return true;
		}

		foreach ( Catalog::files_of( $manifest ) as $file ) {
			$path = $dir . '/' . $file;
			if ( '.enc' !== substr( $file, -4 ) || ! is_file( $path ) ) {
				continue;
			}
			try {
				$ok = BlockReader::check_password( $path, $password );
			} catch ( \Exception $e ) {
				return self::error( 'symelo_backups_damaged', Message::of( $e ), 409 );
			}
			if ( ! $ok ) {
				return self::error( 'symelo_backups_wrong_password', __( 'The encryption password is wrong. Enter the password this backup was made with.', 'symelo-backups-and-migration' ), 400 );
			}
			break; // All files of a backup share the password.
		}
		return true;
	}

	/**
	 * Whether every chain member is complete somewhere (here or on any destination).
	 *
	 * @param Catalog              $catalog  Catalog.
	 * @param array<string, mixed> $manifest Manifest.
	 */
	private function chain_available( Catalog $catalog, array $manifest ): bool {
		foreach ( Catalog::chain_of( $manifest ) as $member ) {
			if ( ! in_array( true, $catalog->locations( $member ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a remote-only backup was made by another site.
	 *
	 * @param Catalog $catalog Catalog.
	 * @param string  $id      Backup ID.
	 */
	private function remote_foreign( Catalog $catalog, string $id ): bool {
		foreach ( $catalog->remote() as $entry ) {
			if ( isset( $entry['backups'][ $id ] ) ) {
				return $catalog->remote_entry_foreign( (array) $entry['backups'][ $id ] );
			}
		}
		return true;
	}

	/**
	 * Queue the job.
	 *
	 * @param string               $type    restore or import.
	 * @param array<string, mixed> $options Options.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function queue( string $type, array $options ) {
		try {
			return $this->plugin->jobs()->create( $type, $options );
		} catch ( \Exception $e ) {
			return self::error( 'symelo_backups_job', Message::of( $e ), 500 );
		}
	}

	/**
	 * The error for an unconfirmed backup from another site.
	 */
	private static function foreign_error(): \WP_Error {
		return self::error(
			'symelo_backups_foreign',
			__( 'This backup wasn\'t made by this site, or it was changed after it was made, so its origin can\'t be verified. Only restore it if you trust where it came from, and confirm to continue.', 'symelo-backups-and-migration' ),
			409
		);
	}

	/**
	 * A WP_Error with an HTTP status.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
