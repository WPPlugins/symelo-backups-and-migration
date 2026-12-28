<?php
/**
 * The job that prepares a restore or an import.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Jobs;

use Symelo\Backups\Backups\BackupService;
use Symelo\Backups\Backups\Catalog;
use Symelo\Backups\Files\Fs;
use Symelo\Backups\Files\Scanner;
use Symelo\Backups\Format\BlockReader;
use Symelo\Backups\Format\SearchReplace;
use Symelo\Backups\Plugin;
use Symelo\Backups\Restore\Gateway;
use Symelo\Backups\Restore\Handoff;
use Symelo\Backups\Restore\RestoreService;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Gets everything ready for the restorer (restorer/, run inside WordPress by Restore\Gateway):
 *
 * 1. manifests  the backup's manifest and those of the backups it builds
 *               on (its chain), from this server, the chosen destination or
 *               any destination that has them; signatures checked
 * 2. fetch      download the files the restore needs (only the newest
 *               backup's database; archives and indexes of the whole chain)
 * 3. verify     SHA-256 of every file; the encryption password
 * 4. handoff    Restore\Handoff::create() with the plan; the result's
 *               restorer_url is where the admin's browser goes next
 *
 * Options: backup_id, source ("local", a destination ID or "import"),
 * components, password_enc (Crypto-encrypted, optional), replace_urls
 * (bool or null = when the home URL differs), delete_extra, confirm_foreign.
 * Type "import" restores a package from import/ with the URLs of this site.
 */
final class RestoreJob implements HandlerInterface {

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
	 * Work until the slice ends.
	 *
	 * @param Context $context Job context.
	 */
	public function run( Context $context ): bool {
		while ( true ) {
			$step = (string) $context->get( 'step', 'manifests' );
			if ( 'done' === $step ) {
				return true;
			}
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}

			switch ( $step ) {
				case 'manifests':
					$finished = $this->manifests( $context );
					break;
				case 'fetch':
					$finished = $this->fetch( $context );
					break;
				case 'verify':
					$finished = $this->verify( $context );
					break;
				case 'handoff':
					$finished = $this->handoff( $context );
					break;
				default:
					throw new JobException( esc_html__( 'The restore job is in an unknown state. Please start again.', 'symelo-backups-and-migration' ) );
			}
			$context->worked();
			if ( ! $finished ) {
				return false;
			}
			$context->checkpoint();
		}
	}

	/**
	 * Remove unfinished downloads (complete ones stay so a new attempt can
	 * reuse them; the daily cleanup removes them after a day).
	 *
	 * @param Context $context Job context.
	 */
	public function abort( Context $context ): void {
		foreach ( (array) $context->get( 'members', array() ) as $member ) {
			if ( ! is_array( $member ) || in_array( $member['location'] ?? '', array( 'local', 'import' ), true ) ) {
				continue;
			}
			foreach ( (array) glob( (string) $member['dir'] . '/*.part*' ) as $file ) {
				Fs::delete( (string) $file );
			}
		}
	}

	/**
	 * Step 1: find and check the manifests of the whole chain.
	 *
	 * @param Context $context Context.
	 */
	private function manifests( Context $context ): bool {
		$id      = (string) $context->option( 'backup_id', '' );
		$source  = (string) $context->option( 'source', 'local' );
		$import  = 'import' === $context->type() || 'import' === $source;
		$catalog = $this->plugin->backups()->catalog();
		$catalog->invalidate();

		if ( ! Storage::is_backup_id( $id ) ) {
			throw new JobException( esc_html__( 'Backup not found.', 'symelo-backups-and-migration' ) );
		}
		$context->set( 'backup_id', $id );

		$members = (array) $context->get( 'members', array() );
		$chain   = (array) $context->get( 'chain', array() );

		$context->progress( 2, 'manifests', __( 'Reading the backup description', 'symelo-backups-and-migration' ) );

		// The target first; its chain tells which other backups are needed.
		if ( ! $chain ) {
			$member = $this->locate( $context, $catalog, $id, $source, $import );
			if ( null === $member ) {
				return false; // Manifest download continues in the next slice.
			}
			$manifest = Catalog::read_manifest( $member['manifest'] );
			if ( null === $manifest || $manifest['id'] !== $id ) {
				throw new JobException( esc_html__( 'The backup\'s description (manifest) is missing or invalid.', 'symelo-backups-and-migration' ) );
			}
			$chain = Catalog::chain_of( $manifest );
			$context->set( 'chain', $chain );
			$members[ $id ] = $member;
			$context->set( 'members', $members );
			$context->set( 'locate', array() );
		}

		foreach ( $chain as $member_id ) {
			if ( isset( $members[ $member_id ] ) ) {
				continue;
			}
			$member = $this->locate( $context, $catalog, (string) $member_id, $source, $import );
			if ( null === $member ) {
				return false;
			}
			$members[ $member_id ] = $member;
			$context->set( 'members', $members );
			$context->set( 'locate', array() );
		}

		// Check every member: valid, consistent with the chain, signed by this site.
		$foreign = false;
		foreach ( $chain as $position => $member_id ) {
			$manifest = Catalog::read_manifest( (string) $members[ $member_id ]['manifest'] );
			if ( null === $manifest || $manifest['id'] !== $member_id || array_slice( $chain, 0, $position + 1 ) !== Catalog::chain_of( $manifest ) ) {
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: %s: backup ID */
							__( 'The backup %s doesn\'t match the chain it belongs to. It may have been changed; it can\'t be restored safely.', 'symelo-backups-and-migration' ),
							$member_id
						)
					)
				);
			}
			if ( $catalog->is_foreign( $manifest ) ) {
				$foreign = true;
			}
		}
		if ( $foreign && ! $context->option( 'confirm_foreign' ) ) {
			throw new JobException( esc_html__( 'This backup wasn\'t made by this site, or it was changed after it was made, so it can\'t be verified. Confirm that you trust it to restore it anyway.', 'symelo-backups-and-migration' ) );
		}
		if ( $foreign ) {
			$context->log( 'The backup is not signed by this site; the admin confirmed the restore.', 'warning' );
		}

		// Checked when the restore was requested too; the manifest read here is the one restored.
		$target   = (array) Catalog::read_manifest( (string) $members[ $id ]['manifest'] );
		$mismatch = RestoreService::site_mismatch( $target, $this->components( $context, $target ), $import );
		if ( null !== $mismatch ) {
			throw new JobException( esc_html( $mismatch->get_error_message() ) );
		}
		if ( $import && RestoreService::newer_wordpress( $target ) ) {
			$context->warn(
				sprintf(
					/* translators: 1: WordPress version of the package, 2: WordPress version of this site */
					__( 'This package was made with WordPress %1$s, but this site runs WordPress %2$s. An import doesn\'t change WordPress itself, so plugins, themes and the database from the newer version may not work here. Update WordPress on this site first (Dashboard → Updates), then import.', 'symelo-backups-and-migration' ),
					(string) $target['site']['wp_version'],
					(string) get_bloginfo( 'version' )
				)
			);
		}

		$context->log( sprintf( 'Restoring %1$s (chain of %2$d).', $id, count( $chain ) ) );
		$context->set( 'step', 'fetch' );
		return true;
	}

	/**
	 * Where a chain member is, with its manifest on this server.
	 *
	 * @param Context $context   Context.
	 * @param Catalog $catalog   Catalog.
	 * @param string  $member_id Backup ID.
	 * @param string  $source    Preferred source.
	 * @param bool    $import    Import from import/.
	 * @return array{location: string, manifest: string, dir: string}|null Null while the manifest is downloading.
	 * @throws JobException When the backup can't be found.
	 */
	private function locate( Context $context, Catalog $catalog, string $member_id, string $source, bool $import ): ?array {
		if ( $import ) {
			$dir = Storage::path( 'import' ) . '/' . $member_id;
			if ( ! is_file( $dir . '/manifest.json' ) ) {
				throw new JobException(
					esc_html(
						sprintf(
							/* translators: %s: backup ID */
							__( 'The package %s isn\'t complete on this server. Upload all its files first.', 'symelo-backups-and-migration' ),
							$member_id
						)
					)
				);
			}
			return array(
				'location' => 'import',
				'manifest' => $dir . '/manifest.json',
				'dir'      => $dir,
			);
		}

		if ( null !== $catalog->local_manifest( $member_id ) ) {
			$dir = Storage::backup_dir( $member_id );
			return array(
				'location' => 'local',
				'manifest' => $dir . '/manifest.json',
				'dir'      => $dir,
			);
		}

		$location = '';
		if ( 'local' !== $source && '' !== $source && $catalog->complete_at( $member_id, $source ) ) {
			$location = $source;
		} else {
			foreach ( $catalog->locations( $member_id ) as $candidate => $complete ) {
				if ( 'local' !== $candidate && $complete ) {
					$location = (string) $candidate;
					break;
				}
			}
		}
		if ( '' === $location ) {
			throw new JobException(
				esc_html(
					sprintf(
						/* translators: %s: backup ID */
						__( 'The backup %s isn\'t complete on this server or on any destination, so it can\'t be restored. Refresh the backup list and try again.', 'symelo-backups-and-migration' ),
						$member_id
					)
				)
			);
		}

		$path  = Storage::path( 'tmp' ) . '/fetch-' . $member_id . '.manifest.json';
		$state = ( new Fetcher( $this->plugin ) )->manifest( $context, $location, $member_id, $path, (array) $context->get( 'locate', array() ) );
		$context->set( 'locate', $state );
		if ( empty( $state['done'] ) ) {
			return null;
		}

		return array(
			'location' => $location,
			'manifest' => $path,
			'dir'      => Storage::path( 'tmp' ) . '/fetch-' . $member_id,
		);
	}

	/**
	 * Step 2: download what isn't on this server.
	 *
	 * @param Context $context Context.
	 */
	private function fetch( Context $context ): bool {
		$members = (array) $context->get( 'members' );
		$chain   = (array) $context->get( 'chain' );
		$fetcher = new Fetcher( $this->plugin );
		$index   = (int) $context->get( 'fetch_index', 0 );

		$length = count( $chain );
		while ( $index < $length ) {
			if ( $context->has_worked() && $context->should_stop() ) {
				return false;
			}
			$member_id = (string) $chain[ $index ];
			$member    = (array) $members[ $member_id ];
			if ( in_array( $member['location'], array( 'local', 'import' ), true ) ) {
				++$index;
				$context->set( 'fetch_index', $index );
				continue;
			}

			$manifest = (array) Catalog::read_manifest( (string) $member['manifest'] );
			$needed   = $this->needed_files( $context, $manifest, end( $chain ) === $member_id );
			$context->progress(
				5 + 75 * $index / max( 1, count( $chain ) ),
				'fetch',
				sprintf(
					/* translators: %s: backup ID */
					__( 'Downloading backup %s', 'symelo-backups-and-migration' ),
					$member_id
				)
			);
			$state = $fetcher->files( $context, (string) $member['location'], $member_id, Fetcher::expected( $manifest, $needed ), (string) $member['dir'], (array) $context->get( 'fetch', array() ) );
			$context->set( 'fetch', $state );
			if ( empty( $state['done'] ) ) {
				return false;
			}
			$context->set( 'fetch', array() );
			++$index;
			$context->set( 'fetch_index', $index );
			$context->checkpoint();
		}

		$context->set( 'step', 'verify' );
		return true;
	}

	/**
	 * Step 3: checksums of local copies, and the password.
	 *
	 * @param Context $context Context.
	 */
	private function verify( Context $context ): bool {
		$members = (array) $context->get( 'members' );
		$chain   = (array) $context->get( 'chain' );
		$fetcher = new Fetcher( $this->plugin );
		$checked = (array) $context->get( 'checked', array() );

		// Downloaded files were checked while fetching; check the local ones.
		foreach ( $chain as $position => $member_id ) {
			$member = (array) $members[ $member_id ];
			if ( ! in_array( $member['location'], array( 'local', 'import' ), true ) ) {
				continue;
			}
			$manifest = (array) Catalog::read_manifest( (string) $member['manifest'] );
			foreach ( Fetcher::expected( $manifest, $this->needed_files( $context, $manifest, end( $chain ) === $member_id ) ) as $name => $expected ) {
				$key = $member_id . '/' . $name;
				if ( isset( $checked[ $key ] ) ) {
					continue;
				}
				$path = (string) $member['dir'] . '/' . $name;
				if ( ! is_file( $path ) ) {
					throw new JobException(
						esc_html(
							sprintf(
								/* translators: 1: file name, 2: backup ID */
								__( 'The file %1$s of backup %2$s is missing on this server.', 'symelo-backups-and-migration' ),
								$name,
								$member_id
							)
						)
					);
				}
				if ( ! $fetcher->hash_fits( $context, $path ) ) {
					$context->set( 'checked', $checked );
					return false;
				}
				$context->progress(
					80 + 15 * $position / max( 1, count( $chain ) ),
					'verify',
					sprintf(
						/* translators: %s: file name */
						__( 'Checking %s', 'symelo-backups-and-migration' ),
						$name
					)
				);
				if ( ! Fetcher::intact( $path, $expected ) ) {
					throw new JobException(
						esc_html(
							sprintf(
								/* translators: 1: file name, 2: backup ID */
								__( 'The file %1$s of backup %2$s is damaged (its checksum doesn\'t match), so the backup can\'t be restored safely.', 'symelo-backups-and-migration' ),
								$name,
								$member_id
							)
						)
					);
				}
				$checked[ $key ] = true;
				$context->set( 'checked', $checked );
				$context->worked();
			}
		}

		// The encryption password must open every encrypted file.
		$password = $this->password( $context );
		foreach ( $chain as $member_id ) {
			$member   = (array) $members[ $member_id ];
			$manifest = (array) Catalog::read_manifest( (string) $member['manifest'] );
			if ( empty( $manifest['encryption'] ) ) {
				continue;
			}
			foreach ( $this->needed_files( $context, $manifest, end( $chain ) === $member_id ) as $name ) {
				$path = (string) $member['dir'] . '/' . $name;
				if ( BlockReader::is_encrypted( $path ) && ( '' === $password || ! BlockReader::check_password( $path, $password ) ) ) {
					throw new JobException( esc_html__( 'The encryption password is wrong, so this backup can\'t be opened. Enter the password it was made with.', 'symelo-backups-and-migration' ) );
				}
				break; // One file per backup is enough: all files of a backup share the password.
			}
		}

		$context->set( 'step', 'handoff' );
		return true;
	}

	/**
	 * Step 4: hand over to the restorer.
	 *
	 * @param Context $context Context.
	 */
	private function handoff( Context $context ): bool {
		global $wpdb;

		$members = (array) $context->get( 'members' );
		$chain   = (array) $context->get( 'chain' );
		$target  = (array) Catalog::read_manifest( (string) $members[ end( $chain ) ]['manifest'] );
		$import  = 'import' === $context->type();

		$components = $this->components( $context, $target );
		$backups    = array();
		foreach ( $chain as $member_id ) {
			$member   = (array) $members[ $member_id ];
			$manifest = (array) Catalog::read_manifest( (string) $member['manifest'] );
			$is_last  = end( $chain ) === $member_id;
			$parts    = array();
			foreach ( (array) ( $manifest['files']['parts'] ?? array() ) as $part ) {
				$parts[] = (string) $member['dir'] . '/' . $part['file'];
			}
			$has_files = (bool) Catalog::file_components( $components );
			$backups[] = array(
				'id'       => $member_id,
				'manifest' => $manifest,
				'files'    => array(
					'database' => $is_last && in_array( 'database', $components, true ) && ! empty( $manifest['database']['file'] ) ? (string) $member['dir'] . '/' . $manifest['database']['file'] : null,
					'parts'    => $has_files ? $parts : array(),
					'index'    => $has_files && ! empty( $manifest['files']['index']['file'] ) ? (string) $member['dir'] . '/' . $manifest['files']['index']['file'] : null,
				),
			);
		}

		$site      = $this->plugin->backups()->site_info();
		$prefix    = (string) $wpdb->base_prefix;
		$replace   = array();
		$old_home  = untrailingslashit( (string) ( $target['site']['home'] ?? '' ) );
		$old_site  = untrailingslashit( (string) ( $target['site']['siteurl'] ?? '' ) );
		$old_path  = (string) ( $target['site']['abspath'] ?? '' );
		$replace_u = $context->option( 'replace_urls' );
		$replace_u = null === $replace_u ? ( '' !== $old_home && $old_home !== $site['home'] ) : (bool) $replace_u;
		if ( $import ) {
			$replace_u = true;
		}

		$migration = null;
		if ( in_array( 'database', $components, true ) ) {
			// The same builder as the domain change after a migration (Migration\DomainChange).
			$pairs = SearchReplace::site_pairs(
				array(
					'home'     => $replace_u ? $old_home : '',
					'siteurl'  => $replace_u ? $old_site : '',
					'abspath'  => $old_path,
					'core_dir' => (string) ( $target['site']['core_dir'] ?? '' ),
				),
				array(
					'home'     => $site['home'],
					'siteurl'  => $site['siteurl'],
					'abspath'  => $site['abspath'],
					'core_dir' => (string) ( $site['core_dir'] ?? '' ),
				)
			);
			foreach ( $pairs as $from => $to ) {
				if ( (string) $from !== (string) $to ) {
					$replace[] = array( (string) $from, (string) $to );
				}
			}
			// The restorer stores these facts in the restored database for the
			// "This site was migrated" notice and the domain change: after an
			// import or a restore of another site's backup, not after restoring
			// this site's own backup from before a domain change.
			$moved = $import || $this->plugin->backups()->catalog()->is_foreign( $target );
			if ( $moved && $replace_u && '' !== $old_home && $old_home !== $site['home'] && ! is_multisite() ) {
				$migration = array(
					'from'    => $old_home,
					'to'      => $site['home'],
					'package' => (string) end( $chain ),
					'kind'    => $import ? 'import' : 'restore',
				);
			}
		}

		$skip = array( $prefix . 'posts' => array( 'guid' ) );
		if ( is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $blog_id ) {
				if ( (int) $blog_id > 1 ) {
					$skip[ $prefix . (int) $blog_id . '_posts' ] = array( 'guid' );
				}
			}
		}

		$delete_extra = (bool) $context->option( 'delete_extra', false );
		if ( 'pre-update' === ( $target['type'] ?? '' ) ) {
			// Backups before updates hold one plugin or theme only.
			$delete_extra = false;
		}

		$plan = array(
			'mode'         => 'restore',
			'created'      => time(),
			'expires'      => time() + HOUR_IN_SECONDS,
			'paths'        => array(
				'abspath'     => trailingslashit( Fs::wp_dir() ),
				'content_dir' => Scanner::content_dir(),
				'storage'     => Storage::root(),
			),
			// The restore runs inside WordPress and uses its database connection.
			'db'           => array(
				'charset' => (string) $wpdb->charset,
				'prefix'  => $prefix,
			),
			'backups'      => $backups,
			'password'     => $this->password( $context ),
			'components'   => $components,
			'replace'      => $replace,
			'skip_columns' => $skip,
			'new_prefix'   => $prefix,
			'options'      => array( 'delete_extra' => $delete_extra ),
			'return_url'   => BackupService::admin_url(),
			'migration'    => $migration,
		);

		try {
			$handoff = Handoff::create( $plan );
		} catch ( \Throwable $e ) {
			throw new JobException(
				esc_html(
					sprintf(
						/* translators: %s: error message */
						__( 'The restore tool could not be set up: %s', 'symelo-backups-and-migration' ),
						Message::of( $e )
					)
				)
			);
		}
		unset( $plan );

		if ( ! is_array( $handoff ) || empty( $handoff['url'] ) ) {
			throw new JobException( esc_html__( 'The restore tool could not be set up. Check that the backup folder is writable.', 'symelo-backups-and-migration' ) );
		}

		// Retention keeps these backups as long as the restore's folder exists
		// (BackupService::restoring_ids()).
		$session = Gateway::session();
		$folder  = null === $session ? '' : Gateway::dir( (string) $session['id'] );
		if ( '' !== $folder && is_dir( $folder ) ) {
			Storage::write_atomic( $folder . '/' . BackupService::RESTORE_LIST, (string) wp_json_encode( array_values( $chain ) ) );
		}

		// The address carries the restorer's token: never in the job file.
		$expires = (int) ( $handoff['expires'] ?? time() + HOUR_IN_SECONDS );
		JobManager::stash_restorer_url( $context->id(), (int) $context->option( 'requested_by', 0 ), (string) $handoff['url'], $expires );
		$context->result(
			array(
				'backup_id'      => (string) end( $chain ),
				'restorer_ready' => true,
				'expires'        => $expires,
				'components'     => $components,
				'replace_urls'   => (bool) $replace,
			)
		);
		$context->log( sprintf( 'Restore prepared: %s. The restore tool takes over now.', implode( ', ', $components ) ) );
		$context->progress( 100, 'done', __( 'Ready to restore', 'symelo-backups-and-migration' ) );
		$context->set( 'step', 'done' );
		return true;
	}

	/**
	 * Components to restore.
	 *
	 * @param Context              $context Context.
	 * @param array<string, mixed> $target  Manifest of the backup to restore.
	 * @return string[]
	 */
	private function components( Context $context, array $target ): array {
		$available = array_values( (array) ( $target['components'] ?? array() ) );
		$requested = $context->option( 'components' );
		$chosen    = is_array( $requested ) && $requested ? array_values( array_intersect( $available, array_map( 'strval', $requested ) ) ) : $available;
		if ( 'import' === $context->type() ) {
			$chosen = array_values( array_diff( $chosen, array( 'core' ) ) );
		}
		if ( ! $chosen ) {
			throw new JobException( esc_html__( 'None of the chosen parts are in this backup.', 'symelo-backups-and-migration' ) );
		}
		return $chosen;
	}

	/**
	 * Files of a chain member the restore needs.
	 *
	 * @param Context              $context  Context.
	 * @param array<string, mixed> $manifest Manifest.
	 * @param bool                 $is_last  Whether it is the backup being restored (the others only give files).
	 * @return string[]
	 */
	private function needed_files( Context $context, array $manifest, bool $is_last ): array {
		$chain      = (array) $context->get( 'chain', array() );
		$members    = (array) $context->get( 'members', array() );
		$target     = $is_last ? $manifest : (array) Catalog::read_manifest( (string) ( $members[ (string) end( $chain ) ]['manifest'] ?? '' ) );
		$components = $this->components( $context, $target );
		$files      = array();
		if ( $is_last && in_array( 'database', $components, true ) && ! empty( $manifest['database']['file'] ) ) {
			$files[] = (string) $manifest['database']['file'];
		}
		if ( Catalog::file_components( $components ) ) {
			foreach ( (array) ( $manifest['files']['parts'] ?? array() ) as $part ) {
				$files[] = (string) $part['file'];
			}
			if ( ! empty( $manifest['files']['index']['file'] ) ) {
				$files[] = (string) $manifest['files']['index']['file'];
			}
		}
		return $files;
	}

	/**
	 * The encryption password: the one given for this restore, or the site's.
	 *
	 * @param Context $context Context.
	 */
	private function password( Context $context ): string {
		$given = (string) $context->option( 'password_enc', '' );
		if ( '' !== $given ) {
			$plain = Crypto::decrypt( $given );
			if ( null !== $plain && '' !== $plain ) {
				return $plain;
			}
		}
		return $this->plugin->settings()->encryption_password();
	}
}
