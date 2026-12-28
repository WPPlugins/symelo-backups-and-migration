<?php
/**
 * Reads files written by BlockWriter.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Also runs without WordPress (in the recovery file); streams files that can be several GB.

/**
 * Streams the decompressed (and decrypted) content of a block file in chunks
 * of at most CHUNK bytes, with a resume point that survives between requests.
 *
 * Plain files are read gzip member by member with inflate_init(),
 * inflate_add() and inflate_get_read_len(), feeding PIECE bytes at a time so
 * memory stays bounded even for highly compressed data. Encrypted files are
 * read frame by frame; each frame is authenticated before it is used.
 *
 * Errors (all FormatException):
 * - CORRUPT: invalid gzip data, a CRC mismatch, a file that ends inside a
 *   block, a missing final frame, a frame that fails authentication (damaged,
 *   modified, reordered or from another file), data after the final frame,
 *   or a resume position that doesn't match the file.
 * - WRONG_PASSWORD: the file is encrypted and the password is missing or
 *   wrong (checked when the reader is created, before any data is read).
 * - IO: the file can't be opened.
 *
 * Position: array{o: int, s: int, e: bool, f?: int} — o is the file offset of
 * the current gzip member (plain) or frame (encrypted), s the bytes of that
 * member's output already returned, e whether the file is encrypted and f
 * the frame index. Each chunk returned by next() comes from a single member,
 * so a caller that consumed only part of the last chunk can ask for
 * position( $unread ) as long as $unread <= rewindable().
 *
 * Note: plain .gz files have no end marker, so a plain file cut exactly at a
 * block boundary reads as complete. The formats on top detect that (the tar
 * end-of-archive blocks, the SQL completion marker, the file index trailer),
 * and the manifest's SHA-256 covers the whole file.
 */
final class BlockReader {

	/**
	 * Largest chunk returned by next().
	 */
	const CHUNK = 4194304;

	/**
	 * next() collects at least this much before returning, unless the block
	 * ends first.
	 */
	const MIN_CHUNK = 1048576;

	/**
	 * Compressed bytes fed to zlib per call. Deflate expands at most about
	 * 1032:1, so one call produces at most ~16 MB.
	 */
	const PIECE = 16384;

	private string $path;

	/**
	 * Open file handle.
	 *
	 * @var resource|null
	 */
	private $handle;

	private int $file_size;
	private bool $encrypted;
	private ?string $key    = null;
	private string $file_id = '';

	// Resume position.
	private int $offset;
	private int $frame    = 0;
	private int $returned = 0;

	/**
	 * Inflate context of the current member.
	 *
	 * @var resource|object|null
	 */
	private $inflate = null;

	private int $produced    = 0;
	private bool $member_end = false;
	private int $next_offset = 0;
	private int $read_at     = 0;
	private string $member   = '';
	private int $member_pos  = 0;
	private string $pending  = '';
	private bool $done       = false;

	/**
	 * Open a file.
	 *
	 * @param string               $path     File path.
	 * @param string|null          $password Password for encrypted files (ignored for plain files).
	 * @param array<string, mixed> $position Resume point from position(), or [] for the start.
	 * @throws FormatException IO, CORRUPT, WRONG_PASSWORD or UNSUPPORTED.
	 */
	public function __construct( string $path, ?string $password = null, array $position = array() ) {
		if ( ! function_exists( 'inflate_init' ) ) {
			throw new FormatException( 'Reading backups needs the PHP zlib extension (PHP 7.2 or newer).', FormatException::UNSUPPORTED );
		}

		$this->path = $path;
		clearstatcache( true, $path );
		$handle = is_file( $path ) ? @fopen( $path, 'rb' ) : false;
		if ( ! $handle ) {
			throw new FormatException( sprintf( 'Couldn\'t open the file %s.', basename( $path ) ), FormatException::IO );
		}
		$this->handle    = $handle;
		$this->file_size = (int) filesize( $path );

		$head            = (string) fread( $handle, Cipher::HEADER_LENGTH );
		$this->encrypted = Cipher::MAGIC === substr( $head, 0, strlen( Cipher::MAGIC ) );
		$start           = 0;

		if ( $this->encrypted ) {
			$header        = Cipher::parse_header( $head );
			$this->key     = Cipher::open( $header, (string) $password );
			$this->file_id = $header['file_id'];
			$start         = Cipher::HEADER_LENGTH;
		} elseif ( '' !== $head && "\x1f\x8b" !== substr( $head, 0, 2 ) ) {
			throw new FormatException( sprintf( 'The file %s isn\'t a backup file, or it is damaged.', basename( $path ) ), FormatException::CORRUPT );
		}

		$this->offset = $start;
		if ( $position ) {
			$this->seek( $position, $start );
		}
	}

	/**
	 * Close the file.
	 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * Whether a file is encrypted (starts with the Cipher magic).
	 *
	 * @param string $path File path.
	 * @throws FormatException IO when the file can't be read.
	 */
	public static function is_encrypted( string $path ): bool {
		return Cipher::MAGIC === substr( self::head( $path ), 0, strlen( Cipher::MAGIC ) );
	}

	/**
	 * Whether a password opens a file. Plain files open with any password.
	 *
	 * @param string $path     File path.
	 * @param string $password Password.
	 * @throws FormatException IO or CORRUPT when the file can't be read or its header is damaged.
	 */
	public static function check_password( string $path, string $password ): bool {
		$head = self::head( $path );
		if ( Cipher::MAGIC !== substr( $head, 0, strlen( Cipher::MAGIC ) ) ) {
			return true;
		}
		try {
			Cipher::open( Cipher::parse_header( $head ), $password );
		} catch ( FormatException $e ) {
			if ( FormatException::WRONG_PASSWORD === $e->getCode() ) {
				return false;
			}
			throw $e;
		}
		return true;
	}

	/**
	 * The next chunk of content, or null at the end of the file. A chunk
	 * comes from a single block and holds at most CHUNK bytes (usually
	 * MIN_CHUNK or more, or the rest of the block).
	 *
	 * @throws FormatException CORRUPT when the file is damaged or truncated.
	 */
	public function next(): ?string {
		while ( true ) {
			if ( '' !== $this->pending && ( null === $this->inflate || strlen( $this->pending ) >= self::MIN_CHUNK ) ) {
				if ( strlen( $this->pending ) <= self::CHUNK ) {
					$chunk         = $this->pending;
					$this->pending = '';
				} else {
					$chunk         = substr( $this->pending, 0, self::CHUNK );
					$this->pending = substr( $this->pending, self::CHUNK );
				}
				$this->returned += strlen( $chunk );
				return $chunk;
			}

			if ( $this->done ) {
				return null;
			}

			if ( null !== $this->inflate ) {
				$this->feed();
			} elseif ( $this->member_end ) {
				$this->advance();
			} else {
				$this->start_member();
			}
		}
	}

	/**
	 * Resume point.
	 *
	 * @param int $unread Bytes at the end of the last chunk that the caller didn't use (at most rewindable()).
	 * @return array{o: int, s: int, e: bool, f?: int}
	 */
	public function position( int $unread = 0 ): array {
		if ( $unread < 0 || $unread > $this->returned ) {
			throw new \LogicException( 'Can\'t rewind the backup reader past the start of the current block.' );
		}
		$position = array(
			'o' => $this->offset,
			's' => $this->returned - $unread,
			'e' => $this->encrypted,
		);
		if ( $this->encrypted ) {
			$position['f'] = $this->frame;
		}
		return $position;
	}

	/**
	 * Move to a position from position(), also backwards (e.g. to read a
	 * section of the file again). The file stays open and the key is kept.
	 *
	 * @param array<string, mixed> $position Position, or [] for the start.
	 * @throws FormatException CORRUPT when the position doesn't fit the file.
	 */
	public function seek_to( array $position ): void {
		$this->inflate    = null;
		$this->member     = '';
		$this->member_pos = 0;
		$this->member_end = false;
		$this->pending    = '';
		$this->produced   = 0;
		$this->returned   = 0;
		$this->frame      = 0;
		$this->done       = false;
		$this->offset     = $this->encrypted ? Cipher::HEADER_LENGTH : 0;
		if ( $position ) {
			$this->seek( $position, $this->offset );
		}
	}

	/**
	 * How many bytes position() can rewind: the output of the current block
	 * returned so far.
	 */
	public function rewindable(): int {
		return $this->returned;
	}

	/**
	 * Whether the end of the file was reached (and verified).
	 */
	public function is_done(): bool {
		return $this->done && '' === $this->pending;
	}

	/**
	 * Whether the file is encrypted.
	 */
	public function encrypted(): bool {
		return $this->encrypted;
	}

	/**
	 * Size of the file in bytes.
	 */
	public function file_size(): int {
		return $this->file_size;
	}

	/**
	 * Compressed offset of the current block (for progress).
	 */
	public function offset(): int {
		return $this->offset;
	}

	/**
	 * Close the file.
	 */
	public function close(): void {
		if ( $this->handle ) {
			fclose( $this->handle );
		}
		$this->handle  = null;
		$this->inflate = null;
	}

	/**
	 * Apply a resume position.
	 *
	 * @param array<string, mixed> $position Position.
	 * @param int                  $start    First valid offset.
	 * @throws FormatException CORRUPT when it doesn't fit the file.
	 */
	private function seek( array $position, int $start ): void {
		$offset   = $position['o'] ?? null;
		$returned = $position['s'] ?? null;
		$frame    = $position['f'] ?? 0;

		$valid = is_numeric( $offset ) && is_numeric( $returned ) && is_numeric( $frame )
			&& (int) $offset >= $start && (int) $offset <= $this->file_size
			&& (int) $returned >= 0 && (int) $frame >= 0
			&& ( ! isset( $position['e'] ) || (bool) $position['e'] === $this->encrypted );
		if ( ! $valid ) {
			throw new FormatException( 'The saved reading position doesn\'t match this file.', FormatException::CORRUPT );
		}

		$this->offset   = (int) $offset;
		$this->returned = (int) $returned;
		$this->frame    = $this->encrypted ? (int) $frame : 0;
	}

	/**
	 * Start decoding the block at the current offset.
	 *
	 * @throws FormatException CORRUPT.
	 */
	private function start_member(): void {
		$this->produced = 0;

		if ( $this->encrypted ) {
			$plain = $this->read_frame();
			if ( null === $plain ) {
				$this->done = true;
				return;
			}
			$this->member     = $plain;
			$this->member_pos = 0;
		} else {
			if ( $this->offset >= $this->file_size ) {
				if ( $this->returned > 0 ) {
					throw new FormatException( 'The saved reading position doesn\'t match this file.', FormatException::CORRUPT );
				}
				$this->done = true;
				return;
			}
			fseek( $this->handle, $this->offset );
			$this->read_at = $this->offset;
		}

		$inflate = inflate_init( ZLIB_ENCODING_GZIP );
		if ( false === $inflate ) {
			throw new FormatException( 'The PHP zlib extension couldn\'t start decompressing.', FormatException::UNSUPPORTED );
		}
		$this->inflate    = $inflate;
		$this->member_end = false;
	}

	/**
	 * Feed the next piece of compressed data to zlib.
	 *
	 * @throws FormatException CORRUPT.
	 */
	private function feed(): void {
		if ( $this->encrypted ) {
			$piece             = (string) substr( $this->member, $this->member_pos, self::PIECE );
			$this->member_pos += strlen( $piece );
			if ( '' === $piece ) {
				throw new FormatException( sprintf( 'The file %s is damaged: a block has incomplete compressed data.', basename( $this->path ) ), FormatException::CORRUPT );
			}
		} else {
			$piece = $this->read_at < $this->file_size ? (string) fread( $this->handle, (int) min( self::PIECE, $this->file_size - $this->read_at ) ) : '';
			if ( '' === $piece ) {
				throw new FormatException( sprintf( 'The file %s is incomplete: it ends in the middle of a block.', basename( $this->path ) ), FormatException::CORRUPT );
			}
			$this->read_at += strlen( $piece );
		}

		$out = @inflate_add( $this->inflate, $piece, ZLIB_SYNC_FLUSH );
		if ( false === $out ) {
			throw new FormatException( sprintf( 'The file %s is damaged: its compressed data is invalid.', basename( $this->path ) ), FormatException::CORRUPT );
		}

		if ( ZLIB_STREAM_END === inflate_get_status( $this->inflate ) ) {
			$used = (int) inflate_get_read_len( $this->inflate );
			if ( $this->encrypted ) {
				if ( strlen( $this->member ) !== $used ) {
					throw new FormatException( sprintf( 'The file %s is damaged: a block contains unexpected data.', basename( $this->path ) ), FormatException::CORRUPT );
				}
				$this->member = '';
			} else {
				$this->next_offset = $this->offset + $used;
				fseek( $this->handle, $this->next_offset );
			}
			$this->inflate    = null;
			$this->member_end = true;
		}

		$this->collect( (string) $out );
	}

	/**
	 * Add decompressed output to the pending buffer, skipping what was
	 * already returned before a resume.
	 *
	 * @param string $out Output.
	 */
	private function collect( string $out ): void {
		$length = strlen( $out );
		if ( 0 === $length ) {
			return;
		}
		$start           = $this->produced;
		$this->produced += $length;
		if ( $this->produced <= $this->returned ) {
			return;
		}
		$this->pending .= $start < $this->returned ? substr( $out, $this->returned - $start ) : $out;
	}

	/**
	 * Move to the next block after the current one was fully returned.
	 *
	 * @throws FormatException CORRUPT when a resume position pointed past the block.
	 */
	private function advance(): void {
		if ( $this->produced < $this->returned ) {
			throw new FormatException( 'The saved reading position doesn\'t match this file.', FormatException::CORRUPT );
		}
		$this->offset     = $this->next_offset;
		$this->returned   = 0;
		$this->produced   = 0;
		$this->member_end = false;
		if ( $this->encrypted ) {
			++$this->frame;
		}
	}

	/**
	 * Read and authenticate the frame at the current offset.
	 *
	 * @return string|null The plaintext (a gzip member), or null for the final frame.
	 * @throws FormatException CORRUPT.
	 */
	private function read_frame(): ?string {
		$name = basename( $this->path );
		fseek( $this->handle, $this->offset );

		$length_field = $this->read_exactly( 4 );
		if ( '' === $length_field ) {
			throw new FormatException( sprintf( 'The file %s is incomplete: its final block is missing.', $name ), FormatException::CORRUPT );
		}
		if ( 4 !== strlen( $length_field ) ) {
			throw new FormatException( sprintf( 'The file %s is incomplete: it ends in the middle of a block.', $name ), FormatException::CORRUPT );
		}

		$length = (int) unpack( 'N', $length_field )[1];
		if ( $length < Cipher::FINAL_LENGTH || $length > Cipher::MAX_FRAME ) {
			throw new FormatException( sprintf( 'The file %s is damaged: a block has an invalid length.', $name ), FormatException::CORRUPT );
		}

		$body = $this->read_exactly( $length );
		if ( strlen( $body ) !== $length ) {
			throw new FormatException( sprintf( 'The file %s is incomplete: it ends in the middle of a block.', $name ), FormatException::CORRUPT );
		}

		$is_final = Cipher::FINAL_LENGTH === $length;
		$plain    = Cipher::decrypt_frame( $body, (string) $this->key, $this->file_id, $this->frame, $is_final );
		if ( null === $plain ) {
			throw new FormatException( sprintf( 'The file %1$s is damaged or was modified: block %2$d failed verification.', $name, $this->frame + 1 ), FormatException::CORRUPT );
		}

		$this->next_offset = $this->offset + 4 + $length;
		if ( $is_final ) {
			if ( $this->next_offset !== $this->file_size ) {
				throw new FormatException( sprintf( 'The file %s is damaged: there is unexpected data after its end.', $name ), FormatException::CORRUPT );
			}
			if ( $this->returned > 0 ) {
				throw new FormatException( 'The saved reading position doesn\'t match this file.', FormatException::CORRUPT );
			}
			return null;
		}
		if ( '' === $plain ) {
			throw new FormatException( sprintf( 'The file %s is damaged: block %d is empty.', $name, $this->frame + 1 ), FormatException::CORRUPT );
		}
		return $plain;
	}

	/**
	 * Read up to $length bytes, looping over short reads.
	 *
	 * @param int $length Bytes wanted.
	 */
	private function read_exactly( int $length ): string {
		$data = '';
		$have = 0;
		while ( $have < $length ) {
			$piece = fread( $this->handle, $length - $have );
			if ( false === $piece || '' === $piece ) {
				break;
			}
			$data .= $piece;
			$have += strlen( $piece );
		}
		return $data;
	}

	/**
	 * The first bytes of a file.
	 *
	 * @param string $path File path.
	 * @throws FormatException IO.
	 */
	private static function head( string $path ): string {
		$handle = is_file( $path ) ? @fopen( $path, 'rb' ) : false;
		if ( ! $handle ) {
			throw new FormatException( sprintf( 'Couldn\'t open the file %s.', basename( $path ) ), FormatException::IO );
		}
		$head = (string) fread( $handle, Cipher::HEADER_LENGTH );
		fclose( $handle );
		return $head;
	}
}
