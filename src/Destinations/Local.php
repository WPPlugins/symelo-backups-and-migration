<?php
/**
 * The plugin's own storage folder on this server.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Backups are created in Support\Storage (backups/{id}/{file}), so upload()
 * normally only confirms the file is already there. Remote names
 * ("{site_key}/{id}/{file}") map to backups/{id}/{file}; nothing outside
 * that folder is ever read, written or deleted.
 */
final class Local extends AbstractDestination {

	const ID = 'local';

	/**
	 * File names inside a backup folder.
	 */
	const FILE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}$/';

	public function type(): string {
		return 'local';
	}

	public function label(): string {
		return __( 'This server', 'symelo-backups-and-migration' );
	}

	public function description(): string {
		return __( 'Keeps backups in a protected folder on this server. Restores are fast, but these copies are lost if the server fails, so also send backups to a remote destination.', 'symelo-backups-and-migration' );
	}

	/**
	 * No settings (retention for local copies is in the plugin settings).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		return array();
	}

	/**
	 * The built-in configuration.
	 */
	public static function config(): DestinationConfig {
		return new DestinationConfig( self::ID, self::ID, __( 'This server', 'symelo-backups-and-migration' ), array(), true );
	}

	/**
	 * Check that the storage folder can be written, read and cleaned up.
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	public function test( DestinationConfig $config ) {
		try {
			$file    = self::temp_file( '.txt' );
			$content = 'Symelo Backups storage test ' . wp_generate_password( 16, false );
			if ( false === file_put_contents( $file, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test file in our own folder.
				return self::wp_error( __( 'The backup folder on this server can\'t be written. Check the file permissions of wp-content/uploads and the free disk space.', 'symelo-backups-and-migration' ), 'test' );
			}
			$read = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test file in our own folder.
			wp_delete_file( $file );
			if ( $read !== $content || file_exists( $file ) ) {
				return self::wp_error( __( 'The backup folder on this server doesn\'t keep files correctly. Check the file permissions of wp-content/uploads.', 'symelo-backups-and-migration' ), 'test' );
			}

			$free = Storage::free_space();
			if ( null !== $free && $free < 100 * MB_IN_BYTES ) {
				/* translators: %s: free disk space */
				return self::wp_error( sprintf( __( 'Only %s of disk space is free on this server. Backups need room for at least one full copy of the site.', 'symelo-backups-and-migration' ), size_format( $free ) ), 'test' );
			}
		} catch ( \Throwable $e ) {
			return self::wp_error( Message::of( $e ), 'test' );
		}
		return true;
	}

	/**
	 * Make sure the file is in the storage folder (copies it when it isn't).
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $local_file  Absolute path.
	 * @param string               $remote_name "{site_key}/{id}/{file}".
	 * @param array<string, mixed> $state       State.
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException On failure.
	 */
	public function upload( DestinationConfig $config, string $local_file, string $remote_name, array $state, float $deadline ): array {
		$target = self::path_for( $remote_name );
		$size   = self::local_size( $local_file );

		if ( self::same_file( $local_file, $target ) ) {
			return self::progress( $state, $size, $size, true );
		}

		$dir = dirname( $target );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( esc_html__( 'The backup folder on this server can\'t be created. Check the file permissions of wp-content/uploads.', 'symelo-backups-and-migration' ) );
		}

		$partial = $target . '.part';
		$resume  = isset( $state['size'] ) && (int) $state['size'] === $size ? (int) ( $state['bytes'] ?? 0 ) : 0;
		$offset  = self::prepare_local( $partial, $resume );
		$offset  = self::copy_range( $local_file, $partial, $offset, $size, $deadline );

		if ( $offset < $size ) {
			return self::progress( $state, $offset, $size, false );
		}

		if ( ! rename( $partial, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same folder, atomic.
			throw new \RuntimeException( esc_html__( 'The copied backup file couldn\'t be moved into place. Check the file permissions of wp-content/uploads.', 'symelo-backups-and-migration' ) );
		}
		return self::progress( $state, $size, $size, true );
	}

	/**
	 * Copy a stored backup file to another local path.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $remote_name "{site_key}/{id}/{file}".
	 * @param string               $local_file  Absolute target path.
	 * @param array<string, mixed> $state       State.
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException On failure.
	 */
	public function download( DestinationConfig $config, string $remote_name, string $local_file, array $state, float $deadline ): array {
		$source = self::path_for( $remote_name );
		$size   = self::local_size( $source );

		if ( self::same_file( $source, $local_file ) ) {
			return self::progress( $state, $size, $size, true );
		}

		$resume = isset( $state['size'] ) && (int) $state['size'] === $size ? (int) ( $state['bytes'] ?? 0 ) : 0;
		$offset = self::prepare_local( $local_file, $resume );
		$offset = self::copy_range( $source, $local_file, $offset, $size, $deadline );

		return self::progress( $state, $offset, $size, $offset >= $size );
	}

	/**
	 * Files of the stored backups, named "{site_key}/{id}/{file}".
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix.
	 * @return array<int, array{name: string, size: int, modified: int}>|\WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix ) {
		$site_key = DestinationManager::site_key_for( DestinationManager::home() );
		$root     = Storage::path( 'backups' );
		$files    = array();

		$dirs = glob( $root . '/*', GLOB_ONLYDIR );
		foreach ( $dirs ? $dirs : array() as $dir ) {
			$id = basename( $dir );
			if ( ! Storage::is_backup_id( $id ) || is_link( $dir ) ) {
				continue;
			}
			$entries = scandir( $dir );
			foreach ( $entries ? $entries : array() as $file ) {
				$path = $dir . '/' . $file;
				if ( ! self::is_backup_file_name( $file ) || ! is_file( $path ) || is_link( $path ) ) {
					continue;
				}
				$name = $site_key . '/' . $id . '/' . $file;
				if ( '' !== $prefix && 0 !== strpos( $name, ltrim( $prefix, '/' ) ) ) {
					continue;
				}
				$files[] = array(
					'name'     => $name,
					'size'     => (int) filesize( $path ),
					'modified' => (int) filemtime( $path ),
				);
			}
		}

		return $files;
	}

	/**
	 * Delete a stored backup file (and its folder once it's empty).
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name "{site_key}/{id}/{file}".
	 * @return true|\WP_Error
	 */
	public function delete( DestinationConfig $config, string $remote_name ) {
		try {
			$path = self::path_for( $remote_name );
		} catch ( \RuntimeException $e ) {
			return self::wp_error( Message::of( $e ), 'delete' );
		}

		$dir  = dirname( $path );
		$real = realpath( $dir );
		$root = realpath( Storage::path( 'backups' ) );
		if ( false === $real ) {
			return true; // Already gone.
		}
		if ( false === $root || wp_normalize_path( dirname( $real ) ) !== wp_normalize_path( $root ) || is_link( $dir ) ) {
			return self::wp_error( __( 'That file isn\'t inside the backup folder, so it wasn\'t deleted.', 'symelo-backups-and-migration' ), 'delete' );
		}

		if ( file_exists( $path ) || is_link( $path ) ) {
			wp_delete_file( $path );
			clearstatcache( true, $path );
			if ( file_exists( $path ) ) {
				/* translators: %s: file name */
				return self::wp_error( sprintf( __( 'The backup file %s couldn\'t be deleted. Check the file permissions.', 'symelo-backups-and-migration' ), basename( $path ) ), 'delete' );
			}
		}

		// Remove the backup folder when nothing (or only leftovers of interrupted copies) is left.
		$left = array_diff( (array) scandir( $real ), array( '.', '..' ) );
		foreach ( $left as $file ) {
			if ( preg_match( '/\.(part|tmp)$/', (string) $file ) && is_file( $real . '/' . $file ) ) {
				wp_delete_file( $real . '/' . $file );
			}
		}
		if ( ! array_diff( (array) scandir( $real ), array( '.', '..' ) ) ) {
			@rmdir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty backup folder inside our storage.
		}

		return true;
	}

	/**
	 * Absolute path of a remote name inside the storage folder.
	 *
	 * @param string $remote_name "{site_key}/{id}/{file}" (or "{id}/{file}").
	 * @throws \RuntimeException When the name doesn't address a backup file.
	 */
	public static function path_for( string $remote_name ): string {
		$parts = explode( '/', trim( str_replace( '\\', '/', $remote_name ), '/' ) );
		$count = count( $parts );
		$file  = $parts[ $count - 1 ] ?? '';
		$id    = $count >= 2 ? $parts[ $count - 2 ] : '';

		if ( ! Storage::is_backup_id( $id ) || ! self::is_backup_file_name( $file ) ) {
			throw new \RuntimeException( esc_html__( 'That isn\'t a backup file name, so it can\'t be stored on this server.', 'symelo-backups-and-migration' ) );
		}
		return Storage::backup_dir( $id ) . '/' . $file;
	}

	/**
	 * Whether a name is an acceptable file name inside a backup folder.
	 *
	 * @param string $file File name.
	 */
	private static function is_backup_file_name( string $file ): bool {
		return (bool) preg_match( self::FILE_PATTERN, $file ) && ! preg_match( '/\.(part|tmp)$/', $file );
	}

	/**
	 * Whether two paths are the same existing file.
	 *
	 * @param string $a Path.
	 * @param string $b Path.
	 */
	private static function same_file( string $a, string $b ): bool {
		$real_a = realpath( $a );
		$real_b = realpath( $b );
		return false !== $real_a && false !== $real_b && wp_normalize_path( $real_a ) === wp_normalize_path( $real_b );
	}

	/**
	 * Copy bytes from $offset on, chunk by chunk, until done or out of time.
	 * Returns the new offset.
	 *
	 * @param string $source   Source file.
	 * @param string $target   Target file (already $offset bytes long).
	 * @param int    $offset   Start byte.
	 * @param int    $size     Source size.
	 * @param float  $deadline microtime(true) to stop by.
	 * @throws \RuntimeException When a file can't be read or written.
	 */
	private static function copy_range( string $source, string $target, int $offset, int $size, float $deadline ): int {
		$in  = @fopen( $source, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local backup files.
		$out = @fopen( $target, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local backup files.
		if ( ! $in || ! $out || ( $offset > 0 && 0 !== fseek( $in, $offset ) ) ) {
			if ( $in ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			if ( $out ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			throw new \RuntimeException( esc_html__( 'Copying the backup file on this server failed. Check the free disk space and file permissions.', 'symelo-backups-and-migration' ) );
		}

		$start = $offset;
		$last  = 0.0;
		do {
			$started = microtime( true );
			$copied  = stream_copy_to_stream( $in, $out, (int) min( self::CHUNK_SIZE, $size - $offset ) );
			if ( false === $copied || 0 === $copied ) {
				break;
			}
			$offset += (int) $copied;
			$last    = microtime( true ) - $started;
		} while ( $offset < $size && self::has_time( $deadline, $last ) );

		$closed = fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		clearstatcache( true, $target );
		if ( ! $closed || (int) filesize( $target ) !== $offset ) {
			throw new \RuntimeException( esc_html__( 'Copying the backup file on this server failed. Check the free disk space.', 'symelo-backups-and-migration' ) );
		}
		if ( $offset === $start && $offset < $size ) {
			/* translators: %s: file name */
			throw new \RuntimeException( esc_html( sprintf( __( 'The file %s got shorter while it was being copied. Run the backup again.', 'symelo-backups-and-migration' ), basename( $source ) ) ) );
		}
		return $offset;
	}
}
