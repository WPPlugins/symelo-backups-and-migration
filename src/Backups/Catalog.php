<?php
/**
 * Which backups exist, where, and how they depend on each other.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Backups;

use Symelo\Backups\Files\Fs;
use Symelo\Backups\Format\Manifest;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * The catalog is built from manifest files, never from database rows:
 * local manifests in backups/{id}/manifest.json, and for destinations the
 * listing cached in the option symelo_backups_remote_index by the refresh
 * job (and updated after uploads and deletions):
 *
 *     destination id => {
 *         updated: time, error: "",
 *         backups: { backup id => { complete: bool, files: {name: size}, manifest: slim manifest|null,
 *                                   foreign: bool, site_key: folder it was found in,
 *                                   delete: {tries, last}|missing } }
 *     }
 *
 * "delete" marks a copy that should be gone but couldn't be deleted
 * (Deleter): it counts as incomplete, so nothing builds on it, and the
 * daily retention tries again (Retention::unfinished_deletions()).
 *
 * Backups found in another site's folder (an older address of this site,
 * see BackupService::refresh_remote()) keep that folder in site_key, count
 * as foreign, and are downloaded and deleted there (site_key_of()).
 *
 * A backup is complete at a location when its manifest is there and every
 * file the manifest lists is there too. A chain (incremental backups and
 * the full backup they build on) is usable at a location when every member
 * is complete there.
 */
final class Catalog {

	const REMOTE_OPTION = 'symelo_backups_remote_index';

	/**
	 * Longest chain before a new full backup starts.
	 */
	const MAX_CHAIN = 50;

	private Plugin $plugin;

	/**
	 * Complete local backups: id => manifest.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $local = null;

	/**
	 * Local folders without a manifest: id => folder mtime.
	 *
	 * @var array<string, int>|null
	 */
	private ?array $incomplete = null;

	/**
	 * Cached remote index.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $remote = null;

	/**
	 * Signature check results: id => foreign.
	 *
	 * @var array<string, bool>
	 */
	private array $foreign = array();

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Forget cached data (after backups were added or removed).
	 */
	public function invalidate(): void {
		$this->local      = null;
		$this->incomplete = null;
		$this->remote     = null;
	}

	/**
	 * Complete local backups, newest first.
	 *
	 * @return array<string, array<string, mixed>> id => manifest.
	 */
	public function local(): array {
		if ( null !== $this->local ) {
			return $this->local;
		}

		$this->local      = array();
		$this->incomplete = array();
		foreach ( (array) glob( Storage::path( 'backups' ) . '/*', GLOB_ONLYDIR ) as $dir ) {
			$dir = (string) $dir;
			$id  = basename( $dir );
			if ( ! Storage::is_backup_id( $id ) ) {
				continue;
			}
			$manifest = is_file( $dir . '/manifest.json' ) ? self::read_manifest( $dir . '/manifest.json' ) : null;
			if ( null !== $manifest && $manifest['id'] === $id ) {
				$this->local[ $id ] = $manifest;
			} else {
				$this->incomplete[ $id ] = (int) filemtime( $dir );
			}
		}
		uasort( $this->local, array( __CLASS__, 'newest_first' ) );
		return $this->local;
	}

	/**
	 * Local folders of backups that never finished: id => folder mtime.
	 *
	 * @return array<string, int>
	 */
	public function local_incomplete(): array {
		$this->local();
		return (array) $this->incomplete;
	}

	/**
	 * Manifest of a complete local backup.
	 *
	 * @param string $id Backup ID.
	 * @return array<string, mixed>|null
	 */
	public function local_manifest( string $id ): ?array {
		return $this->local()[ $id ] ?? null;
	}

	/**
	 * The cached remote index.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function remote(): array {
		if ( null === $this->remote ) {
			$stored       = get_option( self::REMOTE_OPTION, array() );
			$this->remote = is_array( $stored ) ? $stored : array();

			// Forget destinations that no longer exist.
			$destinations = $this->plugin->destinations()->all();
			foreach ( array_keys( $this->remote ) as $destination ) {
				if ( 'local' === $destination || ! isset( $destinations[ $destination ] ) ) {
					unset( $this->remote[ $destination ] );
				}
			}
		}
		return $this->remote;
	}

	/**
	 * Replace the cached listing of a destination.
	 *
	 * @param string               $destination Destination ID.
	 * @param array<string, mixed> $entry       {updated, error, backups}.
	 */
	public function set_remote_destination( string $destination, array $entry ): void {
		$remote                 = $this->fresh_remote();
		$remote[ $destination ] = $entry;
		$this->save_remote( $remote );
	}

	/**
	 * Forget what is known about a destination: its settings now lead to
	 * another place, so the listed backups aren't there.
	 *
	 * @param string $destination Destination ID.
	 */
	public function forget_destination( string $destination ): void {
		$remote = $this->fresh_remote();
		if ( isset( $remote[ $destination ] ) ) {
			unset( $remote[ $destination ] );
			$this->save_remote( $remote );
		}
	}

	/**
	 * Record a copy at a destination that couldn't be deleted (completely):
	 * it stays listed as incomplete, and the daily retention tries again.
	 *
	 * @param string                    $destination Destination ID.
	 * @param string                    $id          Backup ID.
	 * @param array<string, int>        $files       Files that may still be there (name => size), when the copy isn't listed yet.
	 * @param array<string, mixed>|null $manifest    Slim manifest, when the copy isn't listed yet.
	 * @param bool                      $tried       Whether a deletion was tried and failed.
	 */
	public function mark_undeleted( string $destination, string $id, array $files = array(), ?array $manifest = null, bool $tried = true ): void {
		$entry  = $this->remote_backup( $destination, $id ) ?? array();
		$entry += array(
			'files'    => $files,
			'manifest' => $manifest,
			'foreign'  => false,
			'site_key' => $this->plugin->destinations()->site_key(),
		);

		$entry['complete'] = false;
		$entry['delete']   = array(
			'tries' => (int) ( $entry['delete']['tries'] ?? 0 ) + ( $tried ? 1 : 0 ),
			'last'  => $tried ? time() : 0,
		);
		$this->set_remote_backup( $destination, $id, $entry );
	}

	/**
	 * Record (or with null, forget) one backup on a destination.
	 *
	 * @param string                    $destination Destination ID.
	 * @param string                    $id          Backup ID.
	 * @param array<string, mixed>|null $entry       {complete, files, manifest, foreign}.
	 */
	public function set_remote_backup( string $destination, string $id, ?array $entry ): void {
		$remote = $this->fresh_remote();
		if ( ! isset( $remote[ $destination ] ) ) {
			$remote[ $destination ] = array(
				'updated' => 0,
				'error'   => '',
				'backups' => array(),
			);
		}
		if ( null === $entry ) {
			unset( $remote[ $destination ]['backups'][ $id ] );
		} else {
			$remote[ $destination ]['backups'][ $id ] = $entry;
		}
		$this->save_remote( $remote );
	}

	/**
	 * Folder of a backup at a destination when it was found under another
	 * site's folder (an older address of this site, or another site), or ''
	 * for this site's own folder and for local backups. Pass it to
	 * DestinationManager::remote_name().
	 *
	 * @param string $id       Backup ID.
	 * @param string $location "local" or a destination ID.
	 */
	public function site_key_of( string $id, string $location ): string {
		if ( 'local' === $location ) {
			return '';
		}
		$entry = $this->remote_backup( $location, $id );
		$key   = null !== $entry ? (string) ( $entry['site_key'] ?? '' ) : '';
		return '' === $key || $key === $this->plugin->destinations()->site_key() ? '' : $key;
	}

	/**
	 * Whether a remote entry counts as made by another site: its manifest
	 * isn't signed by this site, or it lies in another site's folder.
	 * Those need a confirmation to restore and never start an incremental chain.
	 *
	 * @param array<string, mixed> $entry Remote entry.
	 */
	public function remote_entry_foreign( array $entry ): bool {
		$key = (string) ( $entry['site_key'] ?? '' );
		return ! empty( $entry['foreign'] ) || ( '' !== $key && $key !== $this->plugin->destinations()->site_key() );
	}

	/**
	 * Remote entry of a backup.
	 *
	 * @param string $destination Destination ID.
	 * @param string $id          Backup ID.
	 * @return array<string, mixed>|null
	 */
	public function remote_backup( string $destination, string $id ): ?array {
		$entry = $this->remote()[ $destination ]['backups'][ $id ] ?? null;
		return is_array( $entry ) ? $entry : null;
	}

	/**
	 * Best known manifest of a backup (the full local one, or the slim
	 * cached copy of a remote one).
	 *
	 * @param string $id Backup ID.
	 * @return array<string, mixed>|null
	 */
	public function manifest( string $id ): ?array {
		$local = $this->local_manifest( $id );
		if ( null !== $local ) {
			return $local;
		}
		foreach ( $this->remote() as $entry ) {
			$backup = $entry['backups'][ $id ] ?? null;
			if ( is_array( $backup ) && ! empty( $backup['manifest'] ) && is_array( $backup['manifest'] ) ) {
				return $backup['manifest'];
			}
		}
		return null;
	}

	/**
	 * Where a backup is: location => complete there. "local" is always listed.
	 *
	 * @param string $id Backup ID.
	 * @return array<string, bool>
	 */
	public function locations( string $id ): array {
		$locations = array( 'local' => isset( $this->local()[ $id ] ) );
		foreach ( $this->remote() as $destination => $entry ) {
			if ( isset( $entry['backups'][ $id ] ) ) {
				$locations[ $destination ] = ! empty( $entry['backups'][ $id ]['complete'] );
			}
		}
		return $locations;
	}

	/**
	 * Whether a backup is complete at a location.
	 *
	 * @param string $id       Backup ID.
	 * @param string $location "local" or a destination ID.
	 */
	public function complete_at( string $id, string $location ): bool {
		if ( 'local' === $location ) {
			return isset( $this->local()[ $id ] );
		}
		return ! empty( $this->remote()[ $location ]['backups'][ $id ]['complete'] );
	}

	/**
	 * Whether every member of a backup's chain is complete at a location.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param string               $location Location.
	 */
	public function chain_complete_at( array $manifest, string $location ): bool {
		foreach ( self::chain_of( $manifest ) as $member ) {
			if ( ! $this->complete_at( $member, $location ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Files of a destination listing by backup: …/{backup id}/{file}.
	 *
	 * @param array<int, array<string, mixed>> $listing Result of DestinationInterface::list_files().
	 * @return array<string, array<string, int>> id => (file name => size).
	 */
	public static function files_by_backup( array $listing ): array {
		$backups = array();
		foreach ( $listing as $file ) {
			$parts = explode( '/', trim( str_replace( '\\', '/', (string) ( $file['name'] ?? '' ) ), '/' ) );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			$name = (string) array_pop( $parts );
			$id   = (string) array_pop( $parts );
			if ( Storage::is_backup_id( $id ) && '' !== $name ) {
				$backups[ $id ][ $name ] = (int) ( $file['size'] ?? 0 );
			}
		}
		return $backups;
	}

	/**
	 * Whether every data file of a backup is among the listed ones.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param array<string, int>   $files    Listed files (name => size).
	 */
	public static function has_all_files( array $manifest, array $files ): bool {
		foreach ( self::file_info( $manifest ) as $name => $info ) {
			if ( ! isset( $files[ $name ] ) ) {
				return false;
			}
			// Some services report 0 for sizes they don't know.
			if ( $files[ $name ] > 0 && $info['size'] >= 0 && $files[ $name ] !== $info['size'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a destination listing holds every backup of a chain completely.
	 *
	 * @param string[]                         $chain   Backup IDs.
	 * @param array<int, array<string, mixed>> $listing Listing of this site's folder.
	 */
	public function chain_listed( array $chain, array $listing ): bool {
		$listed = self::files_by_backup( $listing );
		foreach ( $chain as $member ) {
			$manifest = $this->manifest( (string) $member );
			$files    = $listed[ (string) $member ] ?? array();
			if ( null === $manifest || ! isset( $files['manifest.json'] ) || ! self::has_all_files( $manifest, $files ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Complete backups at a location, newest first.
	 *
	 * @param string $location Location.
	 * @return array<string, array<string, mixed>> id => manifest (slim for remote ones).
	 */
	public function backups_at( string $location ): array {
		if ( 'local' === $location ) {
			return $this->local();
		}
		$backups = array();
		foreach ( (array) ( $this->remote()[ $location ]['backups'] ?? array() ) as $id => $entry ) {
			if ( ! empty( $entry['complete'] ) && ! empty( $entry['manifest'] ) && is_array( $entry['manifest'] ) ) {
				$backups[ (string) $id ] = $entry['manifest'];
			}
		}
		uasort( $backups, array( __CLASS__, 'newest_first' ) );
		return $backups;
	}

	/**
	 * Backups at a location whose chain includes $id (they need it).
	 *
	 * @param string $id       Backup ID.
	 * @param string $location Location.
	 * @return string[]
	 */
	public function dependents( string $id, string $location ): array {
		$dependents = array();
		foreach ( $this->backups_at( $location ) as $other => $manifest ) {
			if ( $other !== $id && in_array( $id, self::chain_of( $manifest ), true ) ) {
				$dependents[] = (string) $other;
			}
		}
		return $dependents;
	}

	/**
	 * Summaries for the backups list, newest first.
	 *
	 * @param string[] $skip Backup IDs to leave out (being written right now).
	 * @return array<int, array<string, mixed>>
	 */
	public function summaries( array $skip = array() ): array {
		$all  = array();
		$skip = array_flip( $skip );

		foreach ( $this->local() as $id => $manifest ) {
			$all[ $id ] = $this->summary( $manifest, $this->is_foreign( $manifest ), true );
		}

		foreach ( $this->local_incomplete() as $id => $mtime ) {
			if ( ! isset( $skip[ $id ] ) ) {
				$all[ $id ] = $this->stub( $id );
			}
		}

		foreach ( $this->remote() as $destination => $entry ) {
			foreach ( (array) ( $entry['backups'] ?? array() ) as $id => $backup ) {
				$id = (string) $id;
				if ( isset( $skip[ $id ] ) ) {
					continue;
				}
				$complete = ! empty( $backup['complete'] );
				if ( ! isset( $all[ $id ] ) || ( ! $all[ $id ]['complete'] && $complete && ! empty( $backup['manifest'] ) ) ) {
					$locations  = $all[ $id ]['locations'] ?? array( 'local' => false );
					$all[ $id ] = ! empty( $backup['manifest'] ) && is_array( $backup['manifest'] )
						? $this->summary( $backup['manifest'], $this->remote_entry_foreign( (array) $backup ), $complete )
						: $this->stub( $id );

					$all[ $id ]['locations'] = $locations;
				}
				$all[ $id ]['locations'][ $destination ] = $complete;
				if ( $complete ) {
					$all[ $id ]['complete'] = true;
				}
			}
		}

		$list = array_values( $all );
		usort(
			$list,
			static function ( $a, $b ) {
				return array( $b['created'], $b['id'] ) <=> array( $a['created'], $a['id'] );
			}
		);
		return $list;
	}

	/**
	 * Whether a manifest wasn't signed by this site (another site's backup,
	 * or one that was changed).
	 *
	 * @param array<string, mixed> $manifest Full manifest.
	 */
	public function is_foreign( array $manifest ): bool {
		$id = (string) ( $manifest['id'] ?? '' );
		if ( ! isset( $this->foreign[ $id ] ) ) {
			try {
				$this->foreign[ $id ] = ! Manifest::verify( $manifest, $this->plugin->settings()->signing_key() );
			} catch ( \Exception $e ) {
				$this->foreign[ $id ] = true;
			}
		}
		return $this->foreign[ $id ];
	}

	/**
	 * Find the backup an incremental backup can build on.
	 *
	 * @param string[] $components File components of the new backup.
	 * @param string   $trigger    Trigger of the new backup (chains stay within one schedule, or among manual backups).
	 * @param string[] $locations  Locations where the whole chain must be complete.
	 * @param int      $full_every Start a new full backup when the chain's full backup is older than this many days (0 = never).
	 * @return array{id: string, manifest: array<string, mixed>, source: string}|null
	 */
	public function find_parent( array $components, string $trigger, array $locations, int $full_every ): ?array {
		$wanted = self::file_components( $components );
		if ( ! $wanted || ! $locations ) {
			return null;
		}

		$candidates = $this->local();
		foreach ( $this->remote() as $entry ) {
			foreach ( (array) ( $entry['backups'] ?? array() ) as $id => $backup ) {
				if ( ! isset( $candidates[ $id ] ) && ! empty( $backup['complete'] ) && ! empty( $backup['manifest'] ) && ! $this->remote_entry_foreign( (array) $backup ) ) {
					$candidates[ (string) $id ] = $backup['manifest'];
				}
			}
		}
		uasort( $candidates, array( __CLASS__, 'newest_first' ) );

		foreach ( $candidates as $id => $manifest ) {
			$id = (string) $id;
			if ( in_array( $manifest['type'] ?? '', array( 'pre-update', 'migration' ), true ) || empty( $manifest['files']['index'] ) ) {
				continue;
			}
			if ( self::trigger_group( (string) ( $manifest['trigger'] ?? '' ) ) !== self::trigger_group( $trigger ) ) {
				continue;
			}
			if ( self::file_components( (array) ( $manifest['components'] ?? array() ) ) !== $wanted ) {
				continue;
			}
			if ( isset( $this->local()[ $id ] ) ? $this->is_foreign( $manifest ) : false ) {
				continue;
			}

			$chain = self::chain_of( $manifest );
			if ( count( $chain ) >= self::MAX_CHAIN ) {
				return null;
			}

			// The chain's full backup.
			$root = $chain[0] === $id ? $manifest : $this->manifest( $chain[0] );
			if ( null === $root ) {
				continue;
			}
			if ( $full_every > 0 && (int) $root['created'] < time() - $full_every * DAY_IN_SECONDS ) {
				return null;
			}

			$usable = true;
			foreach ( $locations as $location ) {
				if ( ! $this->chain_complete_at( $manifest, $location ) ) {
					$usable = false;
					break;
				}
			}
			if ( ! $usable ) {
				continue;
			}

			$source = '';
			foreach ( array_keys( $this->locations( $id ) ) as $location ) {
				if ( $this->complete_at( $id, $location ) ) {
					$source = $location;
					break;
				}
			}
			if ( '' === $source ) {
				continue;
			}

			return array(
				'id'       => $id,
				'manifest' => $manifest,
				'source'   => $source,
			);
		}
		return null;
	}

	/**
	 * A manifest without the parts that can be big (table list, deleted
	 * paths), for the remote index.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<string, mixed>
	 */
	public static function slim( array $manifest ): array {
		if ( isset( $manifest['database'] ) && is_array( $manifest['database'] ) ) {
			$manifest['database']['table_count'] = count( (array) ( $manifest['database']['tables'] ?? array() ) );
			unset( $manifest['database']['tables'] );
		}
		if ( isset( $manifest['files'] ) && is_array( $manifest['files'] ) ) {
			$manifest['files']['deleted_count'] = count( (array) ( $manifest['files']['deleted'] ?? array() ) );
			$manifest['files']['has_present']   = self::can_clean( $manifest );
			unset( $manifest['files']['deleted'], $manifest['files']['present'] );
		}
		unset( $manifest['signature'] );
		return $manifest;
	}

	/**
	 * Whether a restore can tell plugins and themes installed later from ones
	 * the backup left out (the list files.present, since 1.0.17).
	 *
	 * @param array<string, mixed> $manifest Manifest (full or slim).
	 */
	public static function can_clean( array $manifest ): bool {
		return ! empty( $manifest['files']['present'] ) || ! empty( $manifest['files']['has_present'] );
	}

	/**
	 * Data file names of a backup (manifest.json not included), in upload order.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return string[]
	 */
	public static function files_of( array $manifest ): array {
		$files = array();
		if ( ! empty( $manifest['database']['file'] ) ) {
			$files[] = (string) $manifest['database']['file'];
		}
		foreach ( (array) ( $manifest['files']['parts'] ?? array() ) as $part ) {
			if ( ! empty( $part['file'] ) ) {
				$files[] = (string) $part['file'];
			}
		}
		if ( ! empty( $manifest['files']['index']['file'] ) ) {
			$files[] = (string) $manifest['files']['index']['file'];
		}
		return $files;
	}

	/**
	 * Expected size and checksum of each data file: name => {size, sha256}.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<string, array{size: int, sha256: string}>
	 */
	public static function file_info( array $manifest ): array {
		$info    = array();
		$entries = array();
		if ( ! empty( $manifest['database']['file'] ) ) {
			$entries[] = $manifest['database'];
		}
		foreach ( (array) ( $manifest['files']['parts'] ?? array() ) as $part ) {
			$entries[] = $part;
		}
		if ( ! empty( $manifest['files']['index']['file'] ) ) {
			$entries[] = $manifest['files']['index'];
		}
		foreach ( $entries as $entry ) {
			$info[ (string) $entry['file'] ] = array(
				'size'   => (int) ( $entry['size'] ?? -1 ),
				'sha256' => strtolower( (string) ( $entry['sha256'] ?? '' ) ),
			);
		}
		return $info;
	}

	/**
	 * Whether a file name belongs to a backup (data file or manifest).
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @param string               $file     File name.
	 */
	public static function has_file( array $manifest, string $file ): bool {
		return 'manifest.json' === $file || in_array( $file, self::files_of( $manifest ), true );
	}

	/**
	 * Total size of a backup's data files.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 */
	public static function size_of( array $manifest ): int {
		$size = 0;
		foreach ( self::file_info( $manifest ) as $info ) {
			$size += max( 0, $info['size'] );
		}
		return $size;
	}

	/**
	 * The chain of a backup (oldest first, ending with the backup itself).
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return string[]
	 */
	public static function chain_of( array $manifest ): array {
		$id    = (string) ( $manifest['id'] ?? '' );
		$chain = array_values( array_filter( array_map( 'strval', (array) ( $manifest['chain'] ?? array() ) ), array( Storage::class, 'is_backup_id' ) ) );
		if ( ! $chain || end( $chain ) !== $id ) {
			$chain[] = $id;
		}
		return $chain;
	}

	/**
	 * Read and validate a manifest file.
	 *
	 * @param string $path File.
	 * @return array<string, mixed>|null
	 */
	public static function read_manifest( string $path ): ?array {
		if ( ! is_file( $path ) || Fs::size( $path ) > 52428800 ) {
			return null;
		}
		try {
			$manifest = Manifest::validate( Manifest::read( $path ) );
		} catch ( \Exception $e ) {
			return null;
		}
		return isset( $manifest['id'] ) && Storage::is_backup_id( (string) $manifest['id'] ) ? $manifest : null;
	}

	/**
	 * Sorted file components (database left out).
	 *
	 * @param string[] $components Components.
	 * @return string[]
	 */
	public static function file_components( array $components ): array {
		$files = array_values( array_diff( array_map( 'strval', $components ), array( 'database' ) ) );
		sort( $files );
		return $files;
	}

	/**
	 * Chains never mix triggers: one chain per schedule, one for manual backups.
	 *
	 * @param string $trigger Trigger.
	 */
	private static function trigger_group( string $trigger ): string {
		return 0 === strpos( $trigger, 'schedule:' ) ? $trigger : 'manual';
	}

	/**
	 * Summary of a manifest for the list.
	 *
	 * @param array<string, mixed> $manifest Manifest (full or slim).
	 * @param bool                 $foreign  Made by another site.
	 * @param bool                 $complete Complete somewhere.
	 * @return array<string, mixed>
	 */
	private function summary( array $manifest, bool $foreign, bool $complete ): array {
		$id = (string) $manifest['id'];
		return array(
			'id'         => $id,
			'created'    => (int) ( $manifest['created'] ?? 0 ),
			'type'       => (string) ( $manifest['type'] ?? '' ),
			'trigger'    => (string) ( $manifest['trigger'] ?? '' ),
			'note'       => (string) ( $manifest['note'] ?? '' ),
			'components' => array_values( (array) ( $manifest['components'] ?? array() ) ),
			'size'       => self::size_of( $manifest ),
			'encrypted'  => ! empty( $manifest['encryption'] ),
			'complete'   => $complete,
			'chain'      => self::chain_of( $manifest ),
			'parent'     => isset( $manifest['parent'] ) && is_string( $manifest['parent'] ) ? $manifest['parent'] : null,
			'locations'  => $this->locations( $id ),
			'site_home'  => (string) ( $manifest['site']['home'] ?? '' ),
			'foreign'    => $foreign,
			'files'      => (int) ( $manifest['files']['count'] ?? 0 ),
			'can_clean'  => self::can_clean( $manifest ),
			'wp_version' => (string) ( $manifest['site']['wp_version'] ?? '' ),
		);
	}

	/**
	 * Summary of a backup known only by its folder or remote files.
	 *
	 * @param string $id Backup ID.
	 * @return array<string, mixed>
	 */
	private function stub( string $id ): array {
		$created = 0;
		$type    = '';
		if ( preg_match( '/^(\d{8})-(\d{6})-([a-z-]+)-[a-z0-9]{6}$/', $id, $matches ) ) {
			$time    = \DateTime::createFromFormat( 'Ymd His', $matches[1] . ' ' . $matches[2], new \DateTimeZone( 'UTC' ) );
			$created = $time ? $time->getTimestamp() : 0;
			$type    = $matches[3];
		}
		return array(
			'id'         => $id,
			'created'    => $created,
			'type'       => $type,
			'trigger'    => '',
			'note'       => '',
			'components' => array(),
			'size'       => 0,
			'encrypted'  => false,
			'complete'   => false,
			'chain'      => array( $id ),
			'parent'     => null,
			'locations'  => $this->locations( $id ),
			'site_home'  => '',
			'foreign'    => false,
			'files'      => 0,
			'can_clean'  => false,
			'wp_version' => '',
		);
	}

	/**
	 * Sort callback: newest manifest first.
	 *
	 * @param array<string, mixed> $a Manifest.
	 * @param array<string, mixed> $b Manifest.
	 */
	private static function newest_first( array $a, array $b ): int {
		return array( (int) ( $b['created'] ?? 0 ), (string) ( $b['id'] ?? '' ) ) <=> array( (int) ( $a['created'] ?? 0 ), (string) ( $a['id'] ?? '' ) );
	}

	/**
	 * The stored remote index, read again (another request may have changed it).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function fresh_remote(): array {
		wp_cache_delete( self::REMOTE_OPTION, 'options' );
		$this->remote = null;
		return $this->remote();
	}

	/**
	 * Store the remote index.
	 *
	 * @param array<string, array<string, mixed>> $remote Index.
	 */
	private function save_remote( array $remote ): void {
		$this->remote = $remote;
		update_option( self::REMOTE_OPTION, $remote, false );
	}
}
