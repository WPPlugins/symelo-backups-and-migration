<?php
/**
 * Turns a plan or a chosen backup into a restore job.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

use Symelo\Backups\Format\Manifest;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Shared with the recovery file, which runs without WordPress; messages are plain text, caught by Restorer\App and sent as JSON or escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Shared with the recovery file, which runs without WordPress, so wp_parse_url() isn't available.

/**
 * A job is the normalized description every step works from, the same in
 * both modes:
 *
 *     mode, abspath, content_dir, storage, new_prefix,
 *     backups [{id, manifest, files {database, parts[], index}}] (chain order),
 *     password, components, replace [[from, to]], skip_columns {table: [columns]},
 *     delete_extra, verify (checksums), verified (signatures), return_url,
 *     confirm {overwrite, unverified},
 *     migration (null or {from, to, package, kind}: stored for WordPress when the database is restored)
 *
 * The recovery file restores files only: its jobs never contain the
 * database component (WordPress isn't running, and the recovery file has no
 * database code).
 *
 * Paths only ever come from the plan (written by WordPress) or the backup
 * storage folder, never from a request. Backup file names are checked
 * against the backup ID.
 */
final class Planner {

	const COMPONENTS     = array( 'database', 'plugins', 'themes', 'uploads', 'others', 'core' );
	const FILE_PARTS     = array( 'plugins', 'themes', 'uploads', 'others', 'core' );
	const ID_PATTERN     = '/^\d{8}-\d{6}-[a-z][a-z-]{1,20}-[a-z0-9]{6}$/';
	const PREFIX_PATTERN = '/^[A-Za-z0-9_]{1,32}$/';
	const MAX_LISTED     = 200;

	/**
	 * The job of a dashboard restore.
	 *
	 * @param array<string, mixed> $plan Decrypted plan.
	 * @return array<string, mixed>
	 * @throws RestorerException When the plan is incomplete.
	 */
	public static function from_plan( array $plan ): array {
		$job     = self::base_job( $plan );
		$storage = $job['storage'];

		foreach ( is_array( $plan['backups'] ?? null ) ? $plan['backups'] : array() as $item ) {
			if ( ! is_array( $item ) ) {
				throw self::bad_plan();
			}
			$id       = (string) ( $item['id'] ?? '' );
			$manifest = Manifest::validate( is_array( $item['manifest'] ?? null ) ? $item['manifest'] : array(), false );
			if ( ! preg_match( self::ID_PATTERN, $id ) || ( $manifest['id'] ?? '' ) !== $id ) {
				throw self::bad_plan();
			}
			$files = is_array( $item['files'] ?? null ) ? $item['files'] : array();
			$parts = array();
			foreach ( is_array( $files['parts'] ?? null ) ? $files['parts'] : array() as $part ) {
				$parts[] = (string) self::plan_file( $part, $storage );
			}
			$job['backups'][] = array(
				'id'       => $id,
				'manifest' => $manifest,
				'files'    => array(
					'database' => self::plan_file( $files['database'] ?? null, $storage ),
					'parts'    => $parts,
					'index'    => self::plan_file( $files['index'] ?? null, $storage ),
				),
			);
		}
		if ( ! $job['backups'] ) {
			throw self::bad_plan();
		}

		$last                = end( $job['backups'] );
		$requested           = is_array( $plan['components'] ?? null ) && $plan['components'] ? $plan['components'] : self::available( $last['manifest'] );
		$job['components']   = self::components( $requested, $last['manifest'] );
		$job['replace']      = self::pairs( $plan['replace'] ?? array() );
		$job['skip_columns'] = self::skip_columns( $plan['skip_columns'] ?? array(), $job['new_prefix'] );
		$job['delete_extra'] = ! empty( $plan['options']['delete_extra'] );
		$job['verify']       = false; // The dashboard checked the files before handing over.
		$job['migration']    = self::migration( $plan['migration'] ?? null, $last['manifest'] );
		self::check_layout( $job );
		return $job;
	}

	/**
	 * Backups in the storage folder, newest first (recovery).
	 *
	 * @param array<string, mixed> $plan Decrypted plan.
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_backups( array $plan ): array {
		$storage = Fs::untrail( Fs::normalize( (string) ( $plan['paths']['storage'] ?? '' ) ) );
		$found   = '' !== $storage ? glob( $storage . '/backups/*/manifest.json' ) : array();
		if ( ! is_array( $found ) ) {
			return array();
		}
		rsort( $found );

		$items = array();
		foreach ( array_slice( $found, 0, self::MAX_LISTED ) as $file ) {
			$id = basename( dirname( $file ) );
			if ( ! preg_match( self::ID_PATTERN, $id ) ) {
				continue;
			}
			try {
				$items[] = self::describe( $plan, $storage, self::read_manifest( $storage, $id ) );
			} catch ( \Throwable $e ) {
				continue; // Unreadable or incomplete manifest: not a usable backup.
			}
		}
		return $items;
	}

	/**
	 * The job for a backup chosen on the recovery page.
	 *
	 * @param array<string, mixed> $plan  Decrypted plan.
	 * @param array<string, mixed> $input Request: backup, components, password, delete_extra, confirm_unverified.
	 * @return array<string, mixed>
	 * @throws RestorerException When the choice isn't valid.
	 */
	public static function from_selection( array $plan, array $input ): array {
		$id = is_string( $input['backup'] ?? null ) ? $input['backup'] : '';
		if ( ! preg_match( self::ID_PATTERN, $id ) ) {
			throw new RestorerException( 'Choose a backup from the list.' );
		}

		$job      = self::base_job( $plan );
		$storage  = $job['storage'];
		$manifest = self::read_manifest( $storage, $id );
		$verified = true;
		foreach ( self::chain( $manifest ) as $chain_id ) {
			$item             = $chain_id === $id ? $manifest : self::read_manifest( $storage, $chain_id );
			$job['backups'][] = array(
				'id'       => $chain_id,
				'manifest' => $item,
				'files'    => self::local_files( $storage . '/backups/' . $chain_id, $item ),
			);
			$verified         = $verified && self::verified( $plan, $item );
		}

		$job['components'] = array_values( array_diff( self::components( $input['components'] ?? array(), $manifest ), array( 'database' ) ) );
		if ( ! $job['components'] ) {
			throw new RestorerException( 'Choose at least one part of the backup to restore.', 'The recovery file restores files: plugins, themes, uploads, WordPress itself and other files. Restore the database from the Backups screen once WordPress works again.' );
		}
		self::check_layout( $job );

		$password = is_string( $input['password'] ?? null ) ? $input['password'] : '';
		if ( '' !== $password ) {
			$job['password'] = $password;
		}
		$job['verified']              = $verified;
		$job['confirm']['unverified'] = ! empty( $input['confirm_unverified'] );
		$job['delete_extra']          = ! empty( $input['delete_extra'] );
		$job['selection']             = $id;
		return $job;
	}

	/**
	 * What the page shows about the backup being restored.
	 *
	 * @param array<string, mixed>      $manifest Manifest of the last backup in the chain.
	 * @param array<string, mixed>|null $job      Job, when there is one.
	 * @return array<string, mixed>
	 */
	public static function summary( array $manifest, ?array $job ): array {
		$site = is_array( $manifest['site'] ?? null ) ? $manifest['site'] : array();
		$size = 0;
		if ( is_array( $job ) ) {
			foreach ( self::file_list( $job, false ) as $file ) {
				$size += max( 0, $file['size'] );
			}
		} else {
			foreach ( self::manifest_files( $manifest ) as $file ) {
				$size += max( 0, (int) ( $file['size'] ?? 0 ) );
			}
		}
		return array(
			'id'         => (string) ( $manifest['id'] ?? '' ),
			'created'    => (int) ( $manifest['created'] ?? 0 ),
			'type'       => (string) ( $manifest['type'] ?? '' ),
			'note'       => (string) ( $manifest['note'] ?? '' ),
			'home'       => (string) ( $site['home'] ?? '' ),
			'name'       => (string) ( $site['name'] ?? '' ),
			'wp_version' => (string) ( $site['wp_version'] ?? '' ),
			'components' => is_array( $job ) ? $job['components'] : self::available( $manifest ),
			'chain'      => is_array( $job ) ? count( $job['backups'] ) : 1,
			'size'       => $size,
			'encrypted'  => ! empty( $manifest['encryption'] ),
		);
	}

	/**
	 * The backup files a job uses, with the sizes and checksums from the manifests.
	 *
	 * @param array<string, mixed> $job         Job.
	 * @param bool                 $needed_only Only the files the selected components need.
	 * @return array<int, array{path: string, size: int, sha256: string, role: string}>
	 */
	public static function file_list( array $job, bool $needed_only = true ): array {
		$with_db    = ! $needed_only || in_array( 'database', $job['components'], true );
		$with_files = ! $needed_only || (bool) array_intersect( self::FILE_PARTS, $job['components'] );
		$with_index = ! $needed_only || ! empty( $job['delete_extra'] );
		$last       = count( $job['backups'] ) - 1;
		$database   = self::database_backup( $job );
		$out        = array();

		foreach ( $job['backups'] as $number => $backup ) {
			$manifest = $backup['manifest'];
			$files    = $backup['files'];
			// Only the newest database dump of a chain is imported.
			if ( $with_db && null !== $files['database'] && ( ! $needed_only || ( $database['id'] ?? '' ) === $backup['id'] ) ) {
				$out[] = self::entry( $files['database'], $manifest['database'] ?? array(), 'database' );
			}
			if ( $with_files ) {
				foreach ( $files['parts'] as $i => $path ) {
					$out[] = self::entry( $path, $manifest['files']['parts'][ $i ] ?? array(), 'part' );
				}
			}
			if ( $with_index && null !== $files['index'] && ( ! $needed_only || $number === $last ) ) {
				$out[] = self::entry( $files['index'], $manifest['files']['index'] ?? array(), 'index' );
			}
		}
		return $out;
	}

	/**
	 * The newest backup of the chain with a database dump.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>|null
	 */
	public static function database_backup( array $job ): ?array {
		for ( $i = count( $job['backups'] ) - 1; $i >= 0; $i-- ) {
			if ( null !== $job['backups'][ $i ]['files']['database'] ) {
				return $job['backups'][ $i ];
			}
		}
		return null;
	}

	/**
	 * Replacement pairs as [[from, to], …], from either [[from, to]] or {from: to}.
	 * Empty and unchanged pairs and repeated "from" values are dropped.
	 *
	 * @param mixed $raw Pairs.
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function pairs( $raw ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $value ) {
			if ( is_array( $value ) && isset( $value[0], $value[1] ) ) {
				$from = $value[0];
				$to   = $value[1];
			} elseif ( is_string( $key ) && is_string( $value ) ) {
				$from = $key;
				$to   = $value;
			} else {
				continue;
			}
			if ( ! is_string( $from ) || ! is_string( $to ) || '' === $from || $from === $to || isset( $seen[ $from ] ) ) {
				continue;
			}
			$seen[ $from ] = true;
			$out[]         = array( $from, $to );
		}
		return $out;
	}

	/**
	 * Components a backup actually contains.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return string[]
	 */
	public static function available( array $manifest ): array {
		$listed = is_array( $manifest['components'] ?? null ) ? $manifest['components'] : array();
		$out    = array();
		foreach ( self::COMPONENTS as $component ) {
			if ( ! in_array( $component, $listed, true ) ) {
				continue;
			}
			if ( 'database' === $component ? empty( $manifest['database'] ) : empty( $manifest['files'] ) ) {
				continue;
			}
			$out[] = $component;
		}
		return $out;
	}

	/**
	 * Read and check a manifest from the storage folder.
	 *
	 * @param string $storage Storage folder.
	 * @param string $id      Backup ID.
	 * @return array<string, mixed>
	 * @throws RestorerException When it's missing or doesn't match its folder.
	 */
	public static function read_manifest( string $storage, string $id ): array {
		if ( ! preg_match( self::ID_PATTERN, $id ) ) {
			throw new RestorerException( 'Invalid backup ID.' );
		}
		$file = $storage . '/backups/' . $id . '/manifest.json';
		if ( ! is_file( $file ) ) {
			throw new RestorerException(
				sprintf( 'The backup %s isn\'t on this server.', $id ),
				'Incremental backups need every backup they build on. Download the missing ones to this server again from the Backups screen, or choose a full backup.'
			);
		}
		$manifest = Manifest::read( $file );
		if ( ( $manifest['id'] ?? '' ) !== $id ) {
			throw new RestorerException( sprintf( 'The details of backup %s don\'t match its folder.', $id ), 'Choose another backup.' );
		}
		return $manifest;
	}

	/**
	 * IDs of the chain a backup belongs to, oldest first, ending with it.
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return string[]
	 * @throws RestorerException When the chain is malformed.
	 */
	public static function chain( array $manifest ): array {
		$id    = (string) $manifest['id'];
		$chain = is_array( $manifest['chain'] ?? null ) && $manifest['chain'] ? array_values( $manifest['chain'] ) : array( $id );
		foreach ( $chain as $item ) {
			if ( ! is_string( $item ) || ! preg_match( self::ID_PATTERN, $item ) ) {
				throw new RestorerException( 'The backup\'s list of earlier backups isn\'t valid.' );
			}
		}
		if ( end( $chain ) !== $id || count( $chain ) !== count( array_unique( $chain ) ) ) {
			throw new RestorerException( 'The backup\'s list of earlier backups isn\'t valid.' );
		}
		return $chain;
	}

	/**
	 * Absolute paths of a backup's files in a folder, names checked.
	 *
	 * @param string               $dir      Folder holding the files.
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array{database: string|null, parts: string[], index: string|null}
	 */
	public static function local_files( string $dir, array $manifest ): array {
		$id    = (string) $manifest['id'];
		$parts = array();
		foreach ( is_array( $manifest['files']['parts'] ?? null ) ? $manifest['files']['parts'] : array() as $part ) {
			$parts[] = $dir . '/' . self::file_name( $part['file'] ?? '', $id );
		}
		return array(
			'database' => is_array( $manifest['database'] ?? null ) ? $dir . '/' . self::file_name( $manifest['database']['file'] ?? '', $id ) : null,
			'parts'    => $parts,
			'index'    => is_array( $manifest['files']['index'] ?? null ) ? $dir . '/' . self::file_name( $manifest['files']['index']['file'] ?? '', $id ) : null,
		);
	}

	/**
	 * File entries of a manifest (database, parts, index).
	 *
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<int, array<string, mixed>>
	 */
	public static function manifest_files( array $manifest ): array {
		$out = array();
		if ( is_array( $manifest['database'] ?? null ) ) {
			$out[] = $manifest['database'];
		}
		foreach ( is_array( $manifest['files']['parts'] ?? null ) ? $manifest['files']['parts'] : array() as $part ) {
			$out[] = (array) $part;
		}
		if ( is_array( $manifest['files']['index'] ?? null ) ) {
			$out[] = $manifest['files']['index'];
		}
		return $out;
	}

	/**
	 * A normalized http(s) address without trailing slash, or ''.
	 *
	 * @param mixed $raw Address.
	 */
	public static function clean_url( $raw ): string {
		$url   = is_string( $raw ) ? trim( $raw ) : '';
		$parts = '' !== $url ? parse_url( $url ) : false;
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		$path   = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! preg_match( '/^([a-z0-9-]+\.)*[a-z0-9-]+$|^\[[0-9a-f:.]+\]$/', $host ) ) {
			return '';
		}
		if ( '' !== $path && ! preg_match( '#^(/[A-Za-z0-9._~!$&\'()*+,;=:@%-]+)+$#', $path ) ) {
			return '';
		}
		return $scheme . '://' . $host . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . $path;
	}

	/**
	 * The parts of the plan shared by every mode.
	 *
	 * @param array<string, mixed> $plan Decrypted plan.
	 * @return array<string, mixed>
	 * @throws RestorerException When required values are missing.
	 */
	private static function base_job( array $plan ): array {
		$paths   = is_array( $plan['paths'] ?? null ) ? $plan['paths'] : array();
		$abspath = Fs::untrail( Fs::normalize( (string) ( $paths['abspath'] ?? '' ) ) );
		$storage = Fs::untrail( Fs::normalize( (string) ( $paths['storage'] ?? '' ) ) );
		$content = Fs::untrail( Fs::normalize( (string) ( $paths['content_dir'] ?? '' ) ) );
		if ( '' === $abspath || '/' === $abspath || ! is_dir( $abspath ) || '' === $storage || '/' === $storage ) {
			throw self::bad_plan();
		}

		$db     = is_array( $plan['db'] ?? null ) ? $plan['db'] : array();
		$prefix = (string) ( $plan['new_prefix'] ?? $db['prefix'] ?? '' );
		if ( ! preg_match( self::PREFIX_PATTERN, $prefix ) ) {
			throw self::bad_plan();
		}

		return array(
			'mode'         => (string) ( $plan['mode'] ?? 'restore' ),
			'abspath'      => $abspath,
			'content_dir'  => '' !== $content && '/' !== $content ? $content : $abspath . '/wp-content',
			'storage'      => $storage,
			'new_prefix'   => $prefix,
			'backups'      => array(),
			'password'     => is_string( $plan['password'] ?? null ) ? $plan['password'] : '',
			'components'   => array(),
			'replace'      => array(),
			'skip_columns' => array(),
			'delete_extra' => false,
			'verify'       => true,
			'verified'     => true,
			'return_url'   => self::clean_return_url( $plan['return_url'] ?? '' ),
			'confirm'      => array(
				'overwrite'  => false,
				'unverified' => false,
			),
			'migration'    => null,
		);
	}

	/**
	 * Facts about a move to another address, which the finish step stores in
	 * the restored database for WordPress (the "This site was migrated"
	 * notice and the domain change after a migration), or null: same
	 * address, invalid values, or a multisite network.
	 *
	 * @param mixed                $raw      {from, to, package, kind}.
	 * @param array<string, mixed> $manifest Manifest of the restored backup.
	 * @return array{from: string, to: string, package: string, kind: string}|null
	 */
	private static function migration( $raw, array $manifest ): ?array {
		if ( ! is_array( $raw ) || ! empty( $manifest['site']['multisite'] ) ) {
			return null;
		}
		$from    = self::clean_url( $raw['from'] ?? '' );
		$to      = self::clean_url( $raw['to'] ?? '' );
		$package = (string) ( $raw['package'] ?? '' );
		$kind    = (string) ( $raw['kind'] ?? '' );
		if ( '' === $from || '' === $to || $from === $to ) {
			return null;
		}
		return array(
			'from'    => $from,
			'to'      => $to,
			'package' => preg_match( self::ID_PATTERN, $package ) ? $package : '',
			'kind'    => in_array( $kind, array( 'import', 'restore', 'recovery', 'installer' ), true ) ? $kind : 'restore',
		);
	}

	/**
	 * Summary of one backup for the recovery list.
	 *
	 * @param array<string, mixed> $plan     Plan.
	 * @param string               $storage  Storage folder.
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<string, mixed>
	 */
	private static function describe( array $plan, string $storage, array $manifest ): array {
		$id       = (string) $manifest['id'];
		$complete = true;
		$verified = true;
		$size     = 0;
		try {
			$chain = self::chain( $manifest );
		} catch ( RestorerException $e ) {
			$chain    = array( $id );
			$complete = false;
		}
		foreach ( $chain as $chain_id ) {
			try {
				$item  = $chain_id === $id ? $manifest : self::read_manifest( $storage, $chain_id );
				$files = self::local_files( $storage . '/backups/' . $chain_id, $item );
			} catch ( \Throwable $e ) {
				$complete = false;
				continue;
			}
			foreach ( array_merge( array( $files['database'], $files['index'] ), $files['parts'] ) as $path ) {
				if ( null === $path ) {
					continue;
				}
				if ( is_file( $path ) ) {
					$size += (int) filesize( $path );
				} else {
					$complete = false;
				}
			}
			$verified = $verified && self::verified( $plan, $item );
		}

		$site      = is_array( $manifest['site'] ?? null ) ? $manifest['site'] : array();
		$home      = self::clean_url( $plan['home'] ?? '' );
		$encrypted = ! empty( $manifest['encryption'] );
		return array(
			'id'             => $id,
			'created'        => (int) ( $manifest['created'] ?? 0 ),
			'type'           => (string) ( $manifest['type'] ?? '' ),
			'note'           => (string) ( $manifest['note'] ?? '' ),
			// The recovery file restores files only.
			'components'     => array_values( array_diff( self::available( $manifest ), array( 'database' ) ) ),
			'size'           => $size,
			'encrypted'      => $encrypted,
			'needs_password' => $encrypted && '' === (string) ( $plan['password'] ?? '' ),
			'verified'       => $verified,
			'complete'       => $complete,
			'chain'          => count( $chain ),
			'can_clean'      => ! empty( $manifest['files']['present'] ),
			'home'           => (string) ( $site['home'] ?? '' ),
			'foreign'        => '' !== $home && rtrim( (string) ( $site['home'] ?? '' ), '/' ) !== $home,
		);
	}

	/**
	 * Whether a manifest carries this site's signature.
	 *
	 * @param array<string, mixed> $plan     Plan (signing_key).
	 * @param array<string, mixed> $manifest Manifest.
	 */
	private static function verified( array $plan, array $manifest ): bool {
		$key = is_string( $plan['signing_key'] ?? null ) ? $plan['signing_key'] : '';
		if ( '' === $key || empty( $manifest['signature'] ) ) {
			return false;
		}
		try {
			return Manifest::verify( $manifest, $key );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Selected components the backup contains.
	 *
	 * @param mixed                $requested Requested components.
	 * @param array<string, mixed> $manifest  Manifest.
	 * @return string[]
	 */
	private static function components( $requested, array $manifest ): array {
		$requested = is_array( $requested ) ? array_map( 'strval', array_filter( $requested, 'is_scalar' ) ) : array();
		return array_values( array_intersect( self::available( $manifest ), $requested ) );
	}

	/**
	 * Columns search-replace must leave alone, by table.
	 *
	 * @param mixed  $raw    {table: [columns]}; "{prefix}" in a table name is the new prefix.
	 * @param string $prefix New table prefix.
	 * @return array<string, string[]>
	 */
	private static function skip_columns( $raw, string $prefix ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $table => $columns ) {
			$table = str_replace( '{prefix}', $prefix, (string) $table );
			if ( ! preg_match( '/^[A-Za-z0-9_$]{1,64}$/', $table ) || ! is_array( $columns ) ) {
				continue;
			}
			foreach ( $columns as $column ) {
				if ( is_string( $column ) && preg_match( '/^[A-Za-z0-9_$]{1,64}$/', $column ) ) {
					$out[ $table ][] = $column;
				}
			}
		}
		return $out;
	}

	/**
	 * A backup file name from a manifest: a plain name starting with the backup ID.
	 *
	 * @param mixed  $name Name.
	 * @param string $id   Backup ID.
	 * @throws RestorerException For anything else.
	 */
	private static function file_name( $name, string $id ): string {
		if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}$/', $name ) || 0 !== strpos( $name, $id . '.' ) || false !== strpos( $name, '..' ) ) {
			throw new RestorerException( 'The backup lists a file name that isn\'t allowed.', 'The backup may have been changed. Choose another backup.' );
		}
		return $name;
	}

	/**
	 * A file path from the plan, which must lie in the storage folder.
	 *
	 * @param mixed  $path    Path.
	 * @param string $storage Storage folder.
	 * @throws RestorerException When it lies elsewhere.
	 */
	private static function plan_file( $path, string $storage ): ?string {
		if ( null === $path || '' === $path ) {
			return null;
		}
		if ( ! is_string( $path ) ) {
			throw self::bad_plan();
		}
		$path = Fs::normalize( $path );
		$safe = false === strpos( '/' . $path . '/', '/../' ) && 0 === strpos( $path, $storage . '/' );
		if ( ! $safe || ( '' !== Fs::real( $path ) && ! Fs::inside( $storage, $path ) ) ) {
			throw self::bad_plan();
		}
		return $path;
	}

	/**
	 * Refuse to restore files whose folder layout doesn't fit this site (see
	 * Paths::fits()).
	 *
	 * @param array<string, mixed> $job Job.
	 * @throws RestorerException When the layouts differ.
	 */
	private static function check_layout( array $job ): void {
		if ( ! array_intersect( self::FILE_PARTS, $job['components'] ) ) {
			return;
		}
		$last = end( $job['backups'] );
		$site = is_array( $last['manifest']['site'] ?? null ) ? $last['manifest']['site'] : array();
		if ( ! ( new Paths( $job['abspath'], $site ) )->fits() ) {
			throw new RestorerException(
				sprintf( 'This backup comes from a site that kept WordPress in the folder "%1$s", next to its wp-content folder, but WordPress is in %2$s here. Its files can only be restored into the same layout.', is_string( $site['core_dir'] ?? null ) ? $site['core_dir'] : '', $job['abspath'] ),
				'Restore only the database, or set up the same folders first.'
			);
		}
	}

	/**
	 * Return address from the plan: an http(s) URL, or ''.
	 *
	 * @param mixed $raw Address.
	 */
	private static function clean_return_url( $raw ): string {
		$url = is_string( $raw ) ? trim( $raw ) : '';
		return preg_match( '#^https?://[^\s"\'<>]+$#i', $url ) ? $url : '';
	}

	/**
	 * One file entry.
	 *
	 * @param string               $path Absolute path.
	 * @param array<string, mixed> $meta Manifest entry (size, sha256).
	 * @param string               $role database, part or index.
	 * @return array{path: string, size: int, sha256: string, role: string}
	 */
	private static function entry( string $path, $meta, string $role ): array {
		$meta = is_array( $meta ) ? $meta : array();
		return array(
			'path'   => $path,
			'size'   => isset( $meta['size'] ) ? (int) $meta['size'] : -1,
			'sha256' => strtolower( (string) ( $meta['sha256'] ?? '' ) ),
			'role'   => $role,
		);
	}

	/**
	 * Error for a plan that can't be used.
	 */
	private static function bad_plan(): RestorerException {
		return new RestorerException(
			'The restore instructions are incomplete or damaged.',
			'Go back to the Backups screen in WordPress and start the restore again.'
		);
	}
}
