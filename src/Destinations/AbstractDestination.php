<?php
/**
 * Shared behaviour of backup destinations.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\Redactor;
use Symelo\Backups\Destinations\Support\TransientException;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Base class: field helpers, remote path handling, deadline checks,
 * bounded-memory file access, retry bookkeeping and a generic connection
 * test that goes through upload(), list_files(), download() and delete().
 *
 * Transfer state written by the helpers (all JSON-serialisable):
 * - done (bool), bytes (int, transferred so far), size (int, total)
 * - retries (int), retry_at (float), error (string): set after a transient
 *   failure; cleared again on progress.
 */
abstract class AbstractDestination implements DestinationInterface {

	/**
	 * Upload chunk / part size: 8 MiB.
	 */
	const CHUNK_SIZE = 8388608;

	/**
	 * Download chunk size (streamed to disk): 16 MiB.
	 */
	const DOWNLOAD_CHUNK_SIZE = 16777216;

	/**
	 * Transient failures in a row before a transfer gives up.
	 */
	const MAX_RETRIES = 6;

	/**
	 * Seconds the connection test may take.
	 */
	const TEST_SECONDS = 60;

	public function description(): string {
		return '';
	}

	/**
	 * Link to setup help ('' = none).
	 */
	public function docs_url(): string {
		return '';
	}

	/**
	 * Default: listing, downloads and deletes are supported.
	 *
	 * @return array{list: bool, download: bool, delete: bool}
	 */
	public function capabilities(): array {
		return array(
			'list'     => true,
			'download' => true,
			'delete'   => true,
		);
	}

	public function is_available(): bool {
		return '' === $this->unavailable_reason();
	}

	public function unavailable_reason(): string {
		return '';
	}

	/**
	 * Default test: write, list, read back and delete a small file.
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	public function test( DestinationConfig $config ) {
		return $this->run_test( $config );
	}

	/**
	 * Fields every remote destination has: the folder.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function common_fields(): array {
		return array(
			self::field(
				'folder',
				__( 'Folder', 'symelo-backups-and-migration' ),
				'text',
				array(
					'default'     => 'SymeloBackups',
					'placeholder' => 'SymeloBackups',
					'format'      => 'folder',
					'help'        => __( 'Backups are stored in this folder, in a subfolder named after this site (for example SymeloBackups/example.com/), so several sites can share one destination. Use slashes for subfolders.', 'symelo-backups-and-migration' ),
				)
			),
		);
	}

	/**
	 * Field definition helper (same shape as Symelo SMTP's mailer fields).
	 *
	 * Keys: key, label, type (text|secret|select|checkbox|number|textarea),
	 * required, default, options (select: value => label), help, placeholder,
	 * show_if (key => expected value), and optionally min/max (number),
	 * format (text validation: folder, host, url, emails, region, bucket,
	 * fingerprint, slug), multiline (secret shown as an empty textarea).
	 *
	 * @param string               $key   Setting key.
	 * @param string               $label Label.
	 * @param string               $type  Field type.
	 * @param array<string, mixed> $extra Other properties.
	 * @return array<string, mixed>
	 */
	protected static function field( string $key, string $label, string $type = 'text', array $extra = array() ): array {
		return array_merge(
			array(
				'key'      => $key,
				'label'    => $label,
				'type'     => $type,
				'required' => false,
				'default'  => 'checkbox' === $type ? false : '',
			),
			$extra
		);
	}

	/**
	 * Whether a field's show_if condition is met by a set of values.
	 *
	 * @param array<string, mixed> $field  Field definition.
	 * @param array<string, mixed> $values Values by key (plain, not encrypted).
	 */
	public static function field_applies_to( array $field, array $values ): bool {
		if ( empty( $field['show_if'] ) ) {
			return true;
		}
		foreach ( (array) $field['show_if'] as $key => $expected ) {
			$value = $values[ $key ] ?? null;
			if ( is_bool( $expected ) ? (bool) $value !== $expected : (string) $value !== (string) $expected ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a field's show_if condition is met by a saved config.
	 *
	 * @param array<string, mixed> $field  Field definition.
	 * @param DestinationConfig    $config Config.
	 */
	public function field_applies( array $field, DestinationConfig $config ): bool {
		$values = array();
		foreach ( array_keys( (array) ( $field['show_if'] ?? array() ) ) as $key ) {
			$values[ $key ] = $config->get( (string) $key, null );
		}
		return self::field_applies_to( $field, $values );
	}

	/**
	 * Problems with a saved config: required fields that are empty and
	 * secrets that can no longer be decrypted.
	 *
	 * @param DestinationConfig $config Config.
	 * @return string[]
	 */
	public function check( DestinationConfig $config ): array {
		$errors = array();
		foreach ( $this->fields() as $field ) {
			if ( ! $this->field_applies( $field, $config ) ) {
				continue;
			}
			if ( 'secret' === $field['type'] && $config->is_unreadable( $field['key'] ) ) {
				/* translators: %s: field label */
				$errors[] = sprintf( __( '%s can no longer be decrypted (the site\'s security keys changed). Enter it again and save.', 'symelo-backups-and-migration' ), $field['label'] );
				continue;
			}
			if ( ! empty( $field['required'] ) && '' === trim( (string) $config->get( $field['key'] ) ) ) {
				/* translators: %s: field label */
				$errors[] = sprintf( __( '%s is required.', 'symelo-backups-and-migration' ), $field['label'] );
			}
		}
		return $errors;
	}

	/**
	 * Rules that involve several fields, checked when settings are saved.
	 * Values are sanitized; secrets are plain text here (new or decrypted).
	 *
	 * @param array<string, mixed> $values Values by key.
	 * @return string[] Errors.
	 */
	public function validate( array $values ): array {
		return array();
	}

	/**
	 * A remote name or folder made safe: forward slashes, no empty, "." or
	 * ".." segments, no control characters or characters most storage
	 * services reject.
	 *
	 * @param string $name Relative name.
	 * @throws \InvalidArgumentException When the name isn't usable.
	 */
	public static function clean_name( string $name ): string {
		$name = trim( $name, '/' );
		if ( '' === $name || strlen( $name ) > 1024 || preg_match( '/[\x00-\x1F\x7F\\\\<>:"|?*]/', $name ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The file or folder name contains characters that can\'t be used.', 'symelo-backups-and-migration' ) );
		}
		foreach ( explode( '/', $name ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment || trim( $segment ) !== $segment ) {
				throw new \InvalidArgumentException( esc_html__( 'The file or folder name contains an empty, "." or ".." part, or spaces at the start or end of a part.', 'symelo-backups-and-migration' ) );
			}
		}
		return $name;
	}

	/**
	 * Full remote path: folder + "/" + relative name.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative name ("site/backup-id/file").
	 * @throws \RuntimeException When the folder or name is invalid.
	 */
	protected function remote_path( DestinationConfig $config, string $remote_name ): string {
		try {
			return self::clean_name( $config->folder() ) . '/' . self::clean_name( $remote_name );
		} catch ( \InvalidArgumentException $e ) {
			throw new \RuntimeException( esc_html( Message::of( $e ) ) );
		}
	}

	/**
	 * Full remote prefix for a listing ("" = the whole folder). Keeps a
	 * trailing slash when the relative prefix has one.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix ("" or "site/" or "site/id/").
	 * @throws \RuntimeException When the folder or prefix is invalid.
	 */
	protected function remote_prefix( DestinationConfig $config, string $prefix ): string {
		try {
			$base = self::clean_name( $config->folder() ) . '/';
			$rel  = ltrim( $prefix, '/' );
			if ( '' === $rel ) {
				return $base;
			}
			return $base . self::clean_name( $rel ) . ( '/' === substr( $rel, -1 ) ? '/' : '' );
		} catch ( \InvalidArgumentException $e ) {
			throw new \RuntimeException( esc_html( Message::of( $e ) ) );
		}
	}

	/**
	 * Relative name of a full remote path, or null when it isn't inside the folder.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $path   Full remote path (folder/…).
	 */
	protected function relative_name( DestinationConfig $config, string $path ): ?string {
		$base = trim( $config->folder(), '/' ) . '/';
		$path = ltrim( $path, '/' );
		if ( 0 !== strpos( $path, $base ) || strlen( $path ) === strlen( $base ) ) {
			return null;
		}
		return substr( $path, strlen( $base ) );
	}

	/**
	 * Seconds left until a deadline (negative when past).
	 *
	 * @param float $deadline microtime(true) value.
	 */
	protected static function time_left( float $deadline ): float {
		return $deadline - microtime( true );
	}

	/**
	 * Whether another step that takes about $needed seconds fits before the deadline.
	 *
	 * @param float $deadline microtime(true) value.
	 * @param float $needed   Expected duration of the next step (e.g. the last chunk's).
	 */
	protected static function has_time( float $deadline, float $needed = 1.0 ): bool {
		return microtime( true ) + max( 0.25, $needed ) < $deadline;
	}

	/**
	 * Size of a local file.
	 *
	 * @param string $path Absolute path.
	 * @throws \RuntimeException When the file can't be read.
	 */
	protected static function local_size( string $path ): int {
		clearstatcache( true, $path );
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			/* translators: %s: file name */
			throw new \RuntimeException( esc_html( sprintf( __( 'The backup file %s is missing or can\'t be read.', 'symelo-backups-and-migration' ), basename( $path ) ) ) );
		}
		$size = filesize( $path );
		if ( false === $size ) {
			/* translators: %s: file name */
			throw new \RuntimeException( esc_html( sprintf( __( 'The size of %s can\'t be read.', 'symelo-backups-and-migration' ), basename( $path ) ) ) );
		}
		return (int) $size;
	}

	/**
	 * Read part of a file (memory use is bounded by $length).
	 *
	 * @param string $path   Absolute path.
	 * @param int    $offset Start byte.
	 * @param int    $length Maximum bytes.
	 * @throws \RuntimeException When the file can't be read.
	 */
	protected static function read_chunk( string $path, int $offset, int $length ): string {
		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Reading a local backup file in parts.
		if ( ! $handle ) {
			/* translators: %s: file name */
			throw new \RuntimeException( esc_html( sprintf( __( 'The backup file %s can\'t be opened.', 'symelo-backups-and-migration' ), basename( $path ) ) ) );
		}
		if ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			/* translators: %s: file name */
			throw new \RuntimeException( esc_html( sprintf( __( 'Could not move to the right position in %s.', 'symelo-backups-and-migration' ), basename( $path ) ) ) );
		}

		$data = '';
		$read = 0;
		while ( $read < $length && ! feof( $handle ) ) {
			$part = fread( $handle, min( 1048576, $length - $read ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $part || '' === $part ) {
				break;
			}
			$data .= $part;
			$read += strlen( $part );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $data;
	}

	/**
	 * Get a local download target ready to continue at $bytes: creates the
	 * folder, creates or truncates the file. Returns where to continue, which
	 * is less than $bytes when the file is shorter than the state says.
	 *
	 * @param string $path  Absolute path.
	 * @param int    $bytes Bytes already downloaded according to the state.
	 * @throws \RuntimeException When the file can't be written.
	 */
	protected static function prepare_local( string $path, int $bytes ): int {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			/* translators: %s: folder path */
			throw new \RuntimeException( esc_html( sprintf( __( 'The folder %s can\'t be created. Check the file permissions.', 'symelo-backups-and-migration' ), $dir ) ) );
		}

		clearstatcache( true, $path );
		$size = is_file( $path ) ? (int) filesize( $path ) : 0;
		if ( $bytes > 0 && $size >= $bytes ) {
			if ( $size > $bytes ) {
				self::truncate( $path, $bytes );
			}
			return $bytes;
		}
		if ( $bytes > 0 && $size > 0 ) {
			return $size;
		}

		self::truncate( $path, 0 );
		return 0;
	}

	/**
	 * Truncate (or create) a local file.
	 *
	 * @param string $path  Absolute path.
	 * @param int    $bytes New size.
	 * @throws \RuntimeException When the file can't be written.
	 */
	protected static function truncate( string $path, int $bytes ): void {
		$handle = @fopen( $path, is_file( $path ) ? 'r+b' : 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local download target.
		if ( ! $handle || ! ftruncate( $handle, $bytes ) ) {
			if ( $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			/* translators: %s: file name */
			throw new \RuntimeException( esc_html( sprintf( __( 'The file %s can\'t be written. Check the free disk space and file permissions.', 'symelo-backups-and-migration' ), basename( $path ) ) ) );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/**
	 * Append one file to another (bounded memory). Returns the bytes appended.
	 *
	 * @param string $target Absolute path of the file to extend.
	 * @param string $source Absolute path of the data.
	 * @throws \RuntimeException When a file can't be read or written.
	 */
	protected static function append_file( string $target, string $source ): int {
		$in  = @fopen( $source, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local files.
		$out = @fopen( $target, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local files.
		if ( ! $in || ! $out ) {
			if ( $in ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			if ( $out ) {
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			/* translators: %s: file name */
			throw new \RuntimeException( esc_html( sprintf( __( 'The file %s can\'t be written. Check the free disk space and file permissions.', 'symelo-backups-and-migration' ), basename( $target ) ) ) );
		}
		$copied = stream_copy_to_stream( $in, $out );
		$closed = fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		clearstatcache( true, $source );
		if ( false === $copied || ! $closed || (int) filesize( $source ) !== (int) $copied ) {
			/* translators: %s: file name */
			throw new \RuntimeException( esc_html( sprintf( __( 'Writing to %s failed. Check the free disk space.', 'symelo-backups-and-migration' ), basename( $target ) ) ) );
		}
		return (int) $copied;
	}

	/**
	 * Download over HTTP in Range requests, streamed to disk, until done or
	 * out of time. Call it inside guarded().
	 *
	 * $fetch( int $start, int $end, string $chunk_file ) sends a GET with
	 * "Range: bytes=$start-$end" (or the service's equivalent) through
	 * HttpClient::request() with the option 'stream_to' => $chunk_file, and
	 * returns the response. $fail( $response ) throws for a failed response
	 * (TransientException or \RuntimeException).
	 *
	 * Handles 206 (with Content-Range), 200 (server ignored the range: the
	 * whole file) and 416 at the end of the file.
	 *
	 * @param string               $local_file Absolute target path.
	 * @param array<string, mixed> $state      State.
	 * @param float                $deadline   microtime(true) to stop by.
	 * @param callable             $fetch      Sends one range request.
	 * @param callable             $fail       Throws for a failed response.
	 * @return array<string, mixed>
	 * @throws \RuntimeException|TransientException On failure.
	 */
	protected function download_ranges( string $local_file, array $state, float $deadline, callable $fetch, callable $fail ): array {
		$offset = self::prepare_local( $local_file, isset( $state['size'] ) ? (int) ( $state['bytes'] ?? 0 ) : 0 );
		$size   = (int) ( $state['size'] ?? -1 );
		$chunk  = $local_file . '.chunk';
		$last   = 0.0;

		try {
			do {
				$started  = microtime( true );
				$response = $fetch( $offset, $offset + self::DOWNLOAD_CHUNK_SIZE - 1, $chunk );

				if ( is_array( $response ) && 416 === $response['status'] && self::range_total( HttpClient::header( $response, 'content-range' ) ) === $offset ) {
					// Nothing left to read: the file ends exactly here (or is empty).
					$size = $offset;
					break;
				}
				if ( ! HttpClient::is_success( $response ) ) {
					$fail( $response );
					throw new \RuntimeException( esc_html__( 'Downloading the backup file failed.', 'symelo-backups-and-migration' ) );
				}

				if ( 206 === $response['status'] ) {
					$size = self::range_total( HttpClient::header( $response, 'content-range' ) );
					if ( $size < 0 ) {
						wp_delete_file( $chunk );
						throw new \RuntimeException( esc_html__( 'The storage service didn\'t say how big the file is, so the download can\'t continue safely.', 'symelo-backups-and-migration' ) );
					}
				} elseif ( $offset > 0 ) {
					// 200: the whole file again (the server ignored the range).
					self::truncate( $local_file, 0 );
					$offset = 0;
					$size   = -1;
				}

				$received = is_file( $chunk ) ? self::append_file( $local_file, $chunk ) : 0;
				if ( is_file( $chunk ) ) {
					wp_delete_file( $chunk );
				}
				$offset += $received;
				if ( 206 !== $response['status'] ) {
					$size = $offset;
				} elseif ( 0 === $received && $offset < $size ) {
					throw new TransientException( esc_html__( 'The storage service sent no data.', 'symelo-backups-and-migration' ) );
				}
				$last = microtime( true ) - $started;
			} while ( $offset < $size && self::has_time( $deadline, $last ) );
		} catch ( TransientException $e ) {
			// Keep what arrived so far; retry later.
			return $this->transient( self::progress( $state, $offset, max( 0, $size ), false ), $e, (int) $e->getCode() );
		}

		return self::progress( $state, $offset, max( 0, $size ), $offset >= $size );
	}

	/**
	 * Total size from a Content-Range header ("bytes 0-99/1234", "bytes *\/1234"), or -1.
	 *
	 * @param string $header Header value.
	 */
	protected static function range_total( string $header ): int {
		return preg_match( '#/(\d+)\s*$#', $header, $match ) ? (int) $match[1] : -1;
	}

	/**
	 * A new path in the plugin's temporary folder (not created).
	 *
	 * @param string $suffix File name suffix.
	 */
	protected static function temp_file( string $suffix = '' ): string {
		return Storage::path( 'tmp' ) . '/dest-' . strtolower( wp_generate_password( 12, false ) ) . $suffix;
	}

	/**
	 * Record progress: bytes, size and done; clears retry bookkeeping.
	 *
	 * @param array<string, mixed> $state State.
	 * @param int                  $bytes Bytes transferred so far.
	 * @param int                  $size  Total bytes (0 = unknown).
	 * @param bool                 $done  Whether the transfer is complete.
	 * @return array<string, mixed>
	 */
	protected static function progress( array $state, int $bytes, int $size, bool $done ): array {
		unset( $state['retries'], $state['retry_at'], $state['error'] );
		$state['bytes'] = $bytes;
		$state['size']  = $size;
		$state['done']  = $done;
		return $state;
	}

	/**
	 * Record a transient failure so the next call tries again after a pause
	 * (2, 4, 8 … seconds, or what the server asked for). Gives up with a
	 * \RuntimeException after MAX_RETRIES failures in a row.
	 *
	 * @param array<string, mixed> $state State.
	 * @param \Throwable           $error The failure.
	 * @param int                  $wait  Seconds the server asked to wait (0 = default backoff).
	 * @return array<string, mixed>
	 * @throws \RuntimeException When retrying makes no sense any more.
	 */
	protected function transient( array $state, \Throwable $error, int $wait = 0 ): array {
		$retries = (int) ( $state['retries'] ?? 0 ) + 1;
		$message = Redactor::clean( Message::of( $error ) );

		if ( $retries >= self::MAX_RETRIES ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: 1: error message, 2: number of attempts */
						__( '%1$s It still failed after %2$d attempts. Check the destination and your server\'s connection, then try again.', 'symelo-backups-and-migration' ),
						$message,
						$retries
					)
				)
			);
		}

		$state['retries']  = $retries;
		$state['retry_at'] = microtime( true ) + max( $wait, min( 60, 2 ** $retries ) );
		$state['error']    = $message;
		$state['done']     = false;
		$state['bytes']    = (int) ( $state['bytes'] ?? 0 );
		return $state;
	}

	/**
	 * Wait (within the deadline) until a scheduled retry may run. Returns
	 * false when the retry time is still ahead; the caller then returns its
	 * state unchanged.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline microtime(true) value.
	 */
	protected static function ready_to_retry( array $state, float $deadline ): bool {
		$retry_at = (float) ( $state['retry_at'] ?? 0 );
		$now      = microtime( true );
		if ( $retry_at <= $now ) {
			return true;
		}
		$sleep = min( $retry_at, $deadline - 1 ) - $now;
		if ( $sleep > 0 ) {
			usleep( (int) ( $sleep * 1000000 ) );
		}
		return microtime( true ) >= $retry_at;
	}

	/**
	 * Run a transfer step and turn transient failures into retry state.
	 *
	 * @param array<string, mixed> $state    State.
	 * @param float                $deadline microtime(true) value.
	 * @param callable             $step     function( array $state ): array.
	 * @return array<string, mixed>
	 * @throws \RuntimeException On permanent failures.
	 */
	protected function guarded( array $state, float $deadline, callable $step ): array {
		if ( ! self::ready_to_retry( $state, $deadline ) ) {
			return $state;
		}
		try {
			return $step( $state );
		} catch ( TransientException $e ) {
			return $this->transient( $state, $e, (int) $e->getCode() );
		} catch ( \Exception $e ) {
			// Library exceptions (\UnexpectedValueException, \LogicException …) become the interface's
			// \RuntimeException. The original isn't chained: its message may contain secrets.
			throw new \RuntimeException( esc_html( Redactor::clean( Message::of( $e ) ) ) );
		}
	}

	/**
	 * WP_Error with the plugin's error code.
	 *
	 * @param string               $message Message for admins.
	 * @param string               $code    Error code suffix.
	 * @param array<string, mixed> $data    Error data.
	 */
	protected static function wp_error( string $message, string $code = 'destination', array $data = array() ): \WP_Error {
		return new \WP_Error( 'symelo_backups_' . $code, Redactor::clean( $message ), $data );
	}

	/**
	 * Error for operations this destination can't do.
	 */
	protected function unsupported(): \WP_Error {
		return self::wp_error(
			/* translators: %s: destination type name */
			sprintf( __( '%s can\'t list, download or delete backups. Use another destination for restores.', 'symelo-backups-and-migration' ), $this->label() ),
			'unsupported'
		);
	}

	/**
	 * Connection test through the public methods: upload a small file, find
	 * it in the listing, download and compare it, delete it.
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	protected function run_test( DestinationConfig $config ) {
		$errors = $this->check( $config );
		if ( $errors ) {
			return self::wp_error( implode( ' ', $errors ), 'incomplete' );
		}

		$capabilities = $this->capabilities();
		$name         = 'symelo-test-' . strtolower( wp_generate_password( 10, false ) ) . '.txt';
		$content      = 'Symelo Backups connection test, ' . gmdate( 'Y-m-d H:i:s' ) . " UTC.\nThis file is deleted right after the test; if it is still here, you can delete it.\n";
		$local        = self::temp_file( '.txt' );
		$copy         = self::temp_file( '.txt' );
		$deadline     = microtime( true ) + self::TEST_SECONDS;
		$uploaded     = false;

		try {
			if ( false === file_put_contents( $local, $content ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small temporary file in our own folder.
				return self::wp_error( __( 'The test file couldn\'t be created in the plugin\'s temporary folder. Check the free disk space and file permissions.', 'symelo-backups-and-migration' ), 'test' );
			}

			// 1. Upload.
			$state = array();
			do {
				$state = $this->upload( $config, $local, $name, $state, $deadline );
				if ( empty( $state['done'] ) && ! empty( $state['error'] ) ) {
					/* translators: %s: error message */
					return self::wp_error( sprintf( __( 'Uploading a test file failed: %s', 'symelo-backups-and-migration' ), $state['error'] ), 'test' );
				}
			} while ( empty( $state['done'] ) && microtime( true ) < $deadline );
			if ( empty( $state['done'] ) ) {
				return self::wp_error( __( 'Uploading a small test file took too long. The server may be slow or blocking the connection.', 'symelo-backups-and-migration' ), 'test' );
			}
			$uploaded = true;

			// 2. List.
			if ( ! empty( $capabilities['list'] ) ) {
				$files = $this->list_files( $config, $name );
				if ( is_wp_error( $files ) ) {
					/* translators: %s: error message */
					return self::wp_error( sprintf( __( 'The test file was uploaded, but listing the folder failed: %s', 'symelo-backups-and-migration' ), $files->get_error_message() ), 'test' );
				}
				if ( ! in_array( $name, array_column( $files, 'name' ), true ) ) {
					return self::wp_error( __( 'The test file was uploaded but doesn\'t show up in the folder listing. Check that the account may list files in this folder.', 'symelo-backups-and-migration' ), 'test' );
				}
			}

			// 3. Download and compare.
			if ( ! empty( $capabilities['download'] ) ) {
				$state = array();
				do {
					$state = $this->download( $config, $name, $copy, $state, $deadline );
					if ( empty( $state['done'] ) && ! empty( $state['error'] ) ) {
						/* translators: %s: error message */
						return self::wp_error( sprintf( __( 'The test file was uploaded, but downloading it failed: %s', 'symelo-backups-and-migration' ), $state['error'] ), 'test' );
					}
				} while ( empty( $state['done'] ) && microtime( true ) < $deadline );
				$downloaded = is_file( $copy ) ? (string) file_get_contents( $copy ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Small local file.
				if ( empty( $state['done'] ) || $downloaded !== $content ) {
					return self::wp_error( __( 'The test file was uploaded, but the downloaded copy doesn\'t match. Something between this site and the destination changes files.', 'symelo-backups-and-migration' ), 'test' );
				}
			}

			// 4. Delete.
			if ( ! empty( $capabilities['delete'] ) ) {
				$deleted  = $this->delete( $config, $name );
				$uploaded = false;
				if ( is_wp_error( $deleted ) ) {
					/* translators: %s: error message */
					return self::wp_error( sprintf( __( 'Uploading and reading work, but deleting the test file failed: %s Old backups can\'t be removed automatically until this works.', 'symelo-backups-and-migration' ), $deleted->get_error_message() ), 'test' );
				}
			}

			return true;
		} catch ( \Throwable $e ) {
			return self::wp_error( Message::of( $e ), 'test' );
		} finally {
			// Remove the test file when a later step failed.
			if ( $uploaded && ! empty( $capabilities['delete'] ) ) {
				try {
					$this->delete( $config, $name );
				} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Best-effort cleanup.
				}
			}
			foreach ( array( $local, $copy, $copy . '.chunk' ) as $file ) {
				if ( file_exists( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}
	}
}
