<?php
/**
 * Writes backup files as a sequence of independent blocks.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Also runs without WordPress (in the recovery file); streams files that can be several GB.

/**
 * A data file written across many requests.
 *
 * - Plain files: every block is one complete gzip member, so the file is a
 *   standard .gz file.
 * - Encrypted files: the Cipher header, then one frame per block, then a
 *   final frame written by finish().
 *
 * Between slices, save state() and continue with resume(). resume()
 * truncates the file to the size recorded in the state, so a block that was
 * written after the state was saved (a crash in the middle of a slice) is
 * discarded and the file matches the state again.
 *
 * Typical use:
 *
 *     $out = BlockWriter::create( $path, $password, 6 );
 *     $out->write_block( $data );
 *     $state = $out->state();                 // save with the job
 *     $out   = BlockWriter::resume( $path, $state, $password );
 *     $out->finish();
 */
final class BlockWriter {

	/**
	 * Largest amount of uncompressed data per block. Bigger writes are split.
	 */
	const BLOCK_SIZE = 4194304;

	private string $path;

	/**
	 * Open file handle.
	 *
	 * @var resource|null
	 */
	private $handle;

	private int $level;
	private int $size       = 0;
	private int $frame      = 0;
	private bool $finished  = false;
	private ?string $key    = null;
	private string $file_id = '';

	/**
	 * Use create() or resume().
	 *
	 * @param string   $path   File path.
	 * @param resource $handle Open handle.
	 * @param int      $level  Compression level.
	 */
	private function __construct( string $path, $handle, int $level ) {
		$this->path   = $path;
		$this->handle = $handle;
		$this->level  = max( 0, min( 9, $level ) );
	}

	/**
	 * Close the handle when the object goes away.
	 */
	public function __destruct() {
		$this->close_handle();
	}

	/**
	 * Start a new file (an existing file is replaced).
	 *
	 * @param string               $path     File path.
	 * @param string|null          $password Encryption password, or null for a plain file.
	 * @param int                  $level    gzip level 0-9.
	 * @param array<string, mixed> $params   Optional KDF parameters from Cipher::params(). Files that share
	 *                                       them (all files of one backup) need only one key derivation.
	 * @throws FormatException IO when the file can't be written; UNSUPPORTED when encryption isn't available.
	 */
	public static function create( string $path, ?string $password, int $level, array $params = array() ): self {
		if ( null !== $password ) {
			if ( '' === $password ) {
				throw new FormatException( 'The encryption password is empty.', FormatException::WRONG_PASSWORD );
			}
			Cipher::require_available();
		}

		$handle = @fopen( $path, 'wb' );
		if ( ! $handle ) {
			throw new FormatException( sprintf( 'Couldn\'t create the file %s. Check the folder permissions and free disk space.', basename( $path ) ), FormatException::IO );
		}

		$writer = new self( $path, $handle, $level );
		if ( null !== $password ) {
			$params          = $params ? $params : Cipher::params();
			$writer->key     = Cipher::derive( $password, $params );
			$header          = Cipher::header( $params, $writer->key );
			$writer->file_id = $header['file_id'];
			$writer->write( $header['header'] );
		}

		return $writer;
	}

	/**
	 * Continue a file from a saved state.
	 *
	 * @param string               $path     File path.
	 * @param array<string, mixed> $state    From state().
	 * @param string|null          $password Password (needed when the file is encrypted).
	 * @throws FormatException IO when the file is missing or shorter than the state, CORRUPT when it doesn't
	 *                         match the state, WRONG_PASSWORD for a wrong password.
	 */
	public static function resume( string $path, array $state, ?string $password ): self {
		$size      = (int) ( $state['size'] ?? -1 );
		$encrypted = ! empty( $state['encrypted'] );
		if ( 1 !== (int) ( $state['v'] ?? 0 ) || $size < 0 ) {
			throw new FormatException( 'The saved state of a backup file is invalid.', FormatException::CORRUPT );
		}

		clearstatcache( true, $path );
		$actual = is_file( $path ) ? (int) filesize( $path ) : -1;
		if ( $actual < $size ) {
			throw new FormatException( sprintf( 'The file %s is missing or shorter than expected. It may have been deleted while the backup was running.', basename( $path ) ), FormatException::IO );
		}

		$handle = @fopen( $path, 'r+b' );
		if ( ! $handle ) {
			throw new FormatException( sprintf( 'Couldn\'t open the file %s for writing.', basename( $path ) ), FormatException::IO );
		}

		$writer           = new self( $path, $handle, (int) ( $state['level'] ?? 6 ) );
		$writer->size     = $size;
		$writer->frame    = max( 0, (int) ( $state['frame'] ?? 0 ) );
		$writer->finished = ! empty( $state['finished'] );

		if ( $encrypted ) {
			if ( null === $password ) {
				throw new FormatException( 'This backup file is encrypted. The encryption password is needed to continue it.', FormatException::WRONG_PASSWORD );
			}
			$header = Cipher::parse_header( (string) fread( $handle, Cipher::HEADER_LENGTH ) );
			if ( bin2hex( $header['file_id'] ) !== (string) ( $state['file_id'] ?? '' ) ) {
				throw new FormatException( sprintf( 'The file %s doesn\'t match the saved backup state.', basename( $path ) ), FormatException::CORRUPT );
			}
			$writer->key     = Cipher::open( $header, $password );
			$writer->file_id = $header['file_id'];
		}

		if ( $actual > $size && ( $writer->finished || ! ftruncate( $handle, $size ) ) ) {
			throw new FormatException( sprintf( 'Couldn\'t restore the file %s to its saved state.', basename( $path ) ), FormatException::IO );
		}
		fseek( $handle, 0, SEEK_END );

		return $writer;
	}

	/**
	 * Write one block (at most BLOCK_SIZE of data; bigger data is split into
	 * several blocks). Empty data writes nothing.
	 *
	 * @param string $data Uncompressed data.
	 * @throws FormatException IO on write errors.
	 */
	public function write_block( string $data ): void {
		if ( $this->finished ) {
			throw new FormatException( 'The backup file is already complete.', FormatException::IO );
		}

		$length = strlen( $data );
		for ( $offset = 0; $offset < $length; $offset += self::BLOCK_SIZE ) {
			$piece  = $length <= self::BLOCK_SIZE ? $data : substr( $data, $offset, self::BLOCK_SIZE );
			$member = gzencode( $piece, $this->level );
			if ( false === $member ) {
				throw new FormatException( 'Compressing backup data failed.', FormatException::IO );
			}
			if ( null !== $this->key ) {
				$member = Cipher::encrypt_frame( $member, $this->key, $this->file_id, $this->frame, false );
				++$this->frame;
			}
			$this->write( $member );
		}
	}

	/**
	 * Complete the file: the final frame for encrypted files. Closes the file.
	 * Calling it again does nothing.
	 *
	 * @throws FormatException IO on write errors.
	 */
	public function finish(): void {
		if ( $this->finished ) {
			$this->close_handle();
			return;
		}
		if ( null !== $this->key ) {
			$this->write( Cipher::encrypt_frame( '', $this->key, $this->file_id, $this->frame, true ) );
		}
		$this->finished = true;
		$this->close_handle();
	}

	/**
	 * State to save between slices (flushes the file first).
	 *
	 * @return array{v: int, size: int, frame: int, level: int, encrypted: bool, file_id: string, finished: bool}
	 */
	public function state(): array {
		if ( $this->handle ) {
			fflush( $this->handle );
		}
		return array(
			'v'         => 1,
			'size'      => $this->size,
			'frame'     => $this->frame,
			'level'     => $this->level,
			'encrypted' => null !== $this->key,
			'file_id'   => bin2hex( $this->file_id ),
			'finished'  => $this->finished,
		);
	}

	/**
	 * Bytes written so far.
	 */
	public function size(): int {
		return $this->size;
	}

	/**
	 * Whether the file is encrypted.
	 */
	public function is_encrypted(): bool {
		return null !== $this->key;
	}

	/**
	 * Whether finish() was called.
	 */
	public function is_finished(): bool {
		return $this->finished;
	}

	/**
	 * The file path.
	 */
	public function path(): string {
		return $this->path;
	}

	/**
	 * Write bytes, failing loudly on short writes (full disk, quota).
	 *
	 * @param string $bytes Bytes.
	 * @throws FormatException IO.
	 */
	private function write( string $bytes ): void {
		$total = strlen( $bytes );
		$done  = 0;
		while ( $done < $total ) {
			$written = $this->handle ? @fwrite( $this->handle, 0 === $done ? $bytes : substr( $bytes, $done ) ) : false;
			if ( ! $written ) {
				throw new FormatException( sprintf( 'Couldn\'t write to %s. The disk may be full.', basename( $this->path ) ), FormatException::IO );
			}
			$done += $written;
		}
		$this->size += $total;
	}

	/**
	 * Flush and close the handle.
	 */
	private function close_handle(): void {
		if ( $this->handle ) {
			fflush( $this->handle );
			fclose( $this->handle );
		}
		$this->handle = null;
	}
}
