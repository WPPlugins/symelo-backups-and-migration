<?php
/**
 * Writes .tar.gz archive parts across many requests.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Also runs without WordPress (in the recovery file); streams files that can be several GB.

/**
 * A tar archive written into a BlockWriter (see TarHeader for the exact
 * header format). Every part is a standalone archive that GNU tar, bsdtar
 * and `tar -xzf` open.
 *
 * Only regular files, directories and in-memory strings are written, with
 * modes 0644 and 0755. Symbolic links and unreadable files are skipped with a
 * warning (see take_warnings()).
 *
 * Large files are written across slices:
 *
 *     $offset = $tar->add_file( $abs, $name, 0, $deadline );       // header + first bytes
 *     while ( null !== $tar->entry_size( $name ) ) {                 // not finished yet
 *         $state = $tar->state();                                    // end of slice: save
 *         // ... next slice: $tar = TarWriter::resume( BlockWriter::resume( ... $state['out'] ... ), $state );
 *         $offset = $tar->add_file( $abs, $name, $offset, $deadline );
 *     }
 *
 * The size is recorded when the header is written. If the file shrinks
 * meanwhile, the missing bytes are written as zeros; if it grows, only the
 * recorded size is written. Both add a warning.
 */
final class TarWriter {

	/**
	 * Uncompressed bytes collected before a block is written.
	 */
	const BUFFER = 4194304;

	/**
	 * Bytes read from a source file at a time.
	 */
	const READ = 1048576;

	/**
	 * Warnings kept in the state (further ones are only counted).
	 */
	const MAX_WARNINGS = 50;

	private BlockWriter $out;
	private string $buffer = '';
	private int $written   = 0;
	private int $entries   = 0;
	private bool $closed   = false;

	/**
	 * Unfinished entry: n (name), s (recorded size), w (bytes written), z (source ended early).
	 *
	 * @var array{n: string, s: int, w: int, z: bool}|null
	 */
	private ?array $entry = null;

	/**
	 * Warnings not taken yet.
	 *
	 * @var string[]
	 */
	private array $warnings = array();

	private int $more_warnings = 0;

	/**
	 * Start a new archive.
	 *
	 * @param BlockWriter $out Where the archive goes.
	 */
	public function __construct( BlockWriter $out ) {
		$this->out = $out;
	}

	/**
	 * Continue an archive from a saved state.
	 *
	 * @param BlockWriter          $out   The BlockWriter, resumed from $state['out'].
	 * @param array<string, mixed> $state From state().
	 * @throws FormatException CORRUPT when the state is invalid.
	 */
	public static function resume( BlockWriter $out, array $state ): self {
		if ( 1 !== (int) ( $state['v'] ?? 0 ) || ! isset( $state['pos'] ) || (int) $state['pos'] < 0 ) {
			throw new FormatException( 'The saved state of an archive is invalid.', FormatException::CORRUPT );
		}

		$writer                = new self( $out );
		$writer->written       = (int) $state['pos'];
		$writer->entries       = max( 0, (int) ( $state['entries'] ?? 0 ) );
		$writer->closed        = ! empty( $state['closed'] );
		$writer->warnings      = array_slice( array_map( 'strval', (array) ( $state['warnings'] ?? array() ) ), 0, self::MAX_WARNINGS );
		$writer->more_warnings = max( 0, (int) ( $state['more_warnings'] ?? 0 ) );

		$entry = $state['entry'] ?? null;
		if ( null !== $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['n'], $entry['s'], $entry['w'] ) || (int) $entry['w'] > (int) $entry['s'] || null === PathGuard::relative( (string) $entry['n'] ) ) {
				throw new FormatException( 'The saved state of an archive is invalid.', FormatException::CORRUPT );
			}
			$writer->entry = array(
				'n' => (string) $entry['n'],
				's' => (int) $entry['s'],
				'w' => (int) $entry['w'],
				'z' => ! empty( $entry['z'] ),
			);
		}

		return $writer;
	}

	/**
	 * Add (part of) a regular file.
	 *
	 * With $offset 0 the header is written (with the size at this moment) and
	 * copying starts; with the offset this method returned before, copying
	 * continues. It stops when the file is complete or $deadline has passed
	 * (after copying at least one piece).
	 *
	 * The entry is complete when entry_size( $name ) returns null afterwards;
	 * the return value then equals the recorded size. Symbolic links and
	 * unreadable files are skipped: nothing is written, a warning is added,
	 * 0 is returned and entry_size() returns null.
	 *
	 * @param string $absolute Absolute path of the source file.
	 * @param string $name     Entry name relative to the WordPress folder.
	 * @param int    $offset   0 to start, or the value returned by the previous call.
	 * @param float  $deadline microtime( true ) to stop by.
	 * @return int Bytes of the file's content written so far.
	 * @throws FormatException UNSAFE_PATH for invalid names, IO on write errors.
	 * @throws \LogicException When $offset doesn't match the unfinished entry.
	 */
	public function add_file( string $absolute, string $name, int $offset, float $deadline ): int {
		$this->require_open();
		$name = $this->safe_name( $name );

		if ( 0 === $offset ) {
			if ( null !== $this->entry ) {
				throw new \LogicException( 'Another file is still being added to the archive.' );
			}

			clearstatcache( true, $absolute );
			if ( is_link( $absolute ) ) {
				$this->warn( sprintf( 'Skipped %s: symbolic links aren\'t backed up.', PathGuard::printable( $name ) ) );
				return 0;
			}
			$handle = is_file( $absolute ) && is_readable( $absolute ) ? @fopen( $absolute, 'rb' ) : false;
			$stat   = $handle ? fstat( $handle ) : false;
			if ( ! $handle || ! $stat ) {
				if ( $handle ) {
					fclose( $handle );
				}
				$this->warn( sprintf( 'Skipped %s: the file can\'t be read.', PathGuard::printable( $name ) ) );
				return 0;
			}

			$size = max( 0, (int) $stat['size'] );
			$this->append( TarHeader::encode( $name, TarHeader::TYPE_FILE, $size, (int) $stat['mtime'], 0644 ) );
			$this->entry = array(
				'n' => $name,
				's' => $size,
				'w' => 0,
				'z' => false,
			);
			++$this->entries;
		} else {
			if ( null === $this->entry || $this->entry['n'] !== $name || $this->entry['w'] !== $offset ) {
				throw new \LogicException( 'The archive state doesn\'t match the file being continued.' );
			}
			$handle = false;
			if ( ! $this->entry['z'] && is_file( $absolute ) && ! is_link( $absolute ) ) {
				$handle = @fopen( $absolute, 'rb' );
				if ( $handle && 0 !== fseek( $handle, $offset ) ) {
					fclose( $handle );
					$handle = false;
				}
			}
		}

		$written = $this->copy( $handle, $deadline );
		if ( $handle ) {
			fclose( $handle );
		}
		return $written;
	}

	/**
	 * Recorded size of an unfinished entry, or null when $name isn't being
	 * written (finished, skipped or never started).
	 *
	 * @param string $name Entry name.
	 */
	public function entry_size( string $name ): ?int {
		if ( null === $this->entry || PathGuard::relative( $name ) !== $this->entry['n'] ) {
			return null;
		}
		return $this->entry['s'];
	}

	/**
	 * Add a directory entry.
	 *
	 * @param string $name Directory name relative to the WordPress folder.
	 * @throws FormatException UNSAFE_PATH or IO.
	 */
	public function add_directory( string $name ): void {
		$this->require_open();
		$this->require_no_entry();
		$this->append( TarHeader::encode( $this->safe_name( $name ) . '/', TarHeader::TYPE_DIRECTORY, 0, time(), 0755 ) );
		++$this->entries;
	}

	/**
	 * Add a file from memory, e.g. symelo-meta/wp-config.php.
	 *
	 * @param string $name     Entry name.
	 * @param string $contents Contents.
	 * @throws FormatException UNSAFE_PATH or IO.
	 */
	public function add_string( string $name, string $contents ): void {
		$this->require_open();
		$this->require_no_entry();
		$size = strlen( $contents );
		$this->append( TarHeader::encode( $this->safe_name( $name ), TarHeader::TYPE_FILE, $size, time(), 0644 ) );
		$this->append( $contents );
		$this->append( str_repeat( "\0", TarHeader::padding( $size ) ) );
		++$this->entries;
	}

	/**
	 * Write the buffered bytes as a block. Call it at the end of every slice
	 * (state() does it too).
	 *
	 * @throws FormatException IO.
	 */
	public function flush(): void {
		if ( '' !== $this->buffer ) {
			$this->out->write_block( $this->buffer );
			$this->buffer = '';
		}
	}

	/**
	 * Finish the archive: end-of-archive blocks, padding to a full record,
	 * flush and BlockWriter::finish().
	 *
	 * @throws FormatException IO.
	 * @throws \LogicException When a file is still unfinished.
	 */
	public function close(): void {
		if ( $this->closed ) {
			return;
		}
		$this->require_no_entry();
		$this->append( str_repeat( "\0", 2 * TarHeader::BLOCK ) );
		$this->append( str_repeat( "\0", ( TarHeader::RECORD - $this->written % TarHeader::RECORD ) % TarHeader::RECORD ) );
		$this->flush();
		$this->out->finish();
		$this->closed = true;
	}

	/**
	 * State to save between slices. Flushes first; includes the BlockWriter's
	 * state under "out".
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		if ( ! $this->closed ) {
			$this->flush();
		}
		return array(
			'v'             => 1,
			'pos'           => $this->written,
			'entries'       => $this->entries,
			'entry'         => $this->entry,
			'closed'        => $this->closed,
			'warnings'      => $this->warnings,
			'more_warnings' => $this->more_warnings,
			'out'           => $this->out->state(),
		);
	}

	/**
	 * Warnings since the last call (and how many more were dropped), cleared
	 * afterwards so each is logged once.
	 *
	 * @return string[]
	 */
	public function take_warnings(): array {
		$warnings = $this->warnings;
		if ( $this->more_warnings > 0 ) {
			$warnings[] = sprintf( '%d more warnings were not listed.', $this->more_warnings );
		}
		$this->warnings      = array();
		$this->more_warnings = 0;
		return $warnings;
	}

	/**
	 * Entries added so far (files, directories, strings).
	 */
	public function entries(): int {
		return $this->entries;
	}

	/**
	 * Bytes of the uncompressed tar stream so far.
	 */
	public function bytes(): int {
		return $this->written;
	}

	/**
	 * Size of the compressed file so far, including buffered bytes not yet
	 * written (estimated as uncompressed).
	 */
	public function size(): int {
		return $this->out->size() + strlen( $this->buffer );
	}

	/**
	 * Copy file content of the unfinished entry until it is complete or the
	 * deadline passes.
	 *
	 * @param resource|false $handle   Source positioned at the entry's offset, or false when it can't be read.
	 * @param float          $deadline microtime( true ) to stop by.
	 * @return int Bytes written so far.
	 */
	private function copy( $handle, float $deadline ): int {
		$size    = $this->entry['s'];
		$written = $this->entry['w'];

		while ( $written < $size ) {
			$want = (int) min( self::READ, $size - $written );
			$data = '';
			if ( $handle && ! $this->entry['z'] ) {
				$data = (string) fread( $handle, $want );
			}
			if ( '' === $data ) {
				if ( ! $this->entry['z'] ) {
					$this->entry['z'] = true;
					$this->warn( sprintf( '%1$s got smaller or disappeared while it was backed up. The missing %2$d bytes were filled with zeros.', PathGuard::printable( $this->entry['n'] ), $size - $written ) );
				}
				$data = str_repeat( "\0", $want );
			}

			$this->append( $data );
			$written         += strlen( $data );
			$this->entry['w'] = $written;

			if ( $written < $size && microtime( true ) >= $deadline ) {
				return $written;
			}
		}

		if ( $handle && ! $this->entry['z'] && '' !== (string) fread( $handle, 1 ) ) {
			$this->warn( sprintf( '%1$s grew while it was backed up. Only its first %2$d bytes were saved.', PathGuard::printable( $this->entry['n'] ), $size ) );
		}
		$this->append( str_repeat( "\0", TarHeader::padding( $size ) ) );
		$this->entry = null;

		return $written;
	}

	/**
	 * Add bytes to the tar stream.
	 *
	 * @param string $bytes Bytes.
	 */
	private function append( string $bytes ): void {
		$this->buffer  .= $bytes;
		$this->written += strlen( $bytes );
		if ( strlen( $this->buffer ) >= self::BUFFER ) {
			$this->flush();
		}
	}

	/**
	 * Normalised entry name.
	 *
	 * @param string $name Name.
	 * @throws FormatException UNSAFE_PATH.
	 */
	private function safe_name( string $name ): string {
		$safe = PathGuard::relative( $name );
		if ( null === $safe ) {
			throw new FormatException( sprintf( 'The name "%s" can\'t be stored in a backup.', PathGuard::printable( $name ) ), FormatException::UNSAFE_PATH );
		}
		return $safe;
	}

	/**
	 * Record a warning.
	 *
	 * @param string $message Message.
	 */
	private function warn( string $message ): void {
		if ( count( $this->warnings ) < self::MAX_WARNINGS ) {
			$this->warnings[] = $message;
		} else {
			++$this->more_warnings;
		}
	}

	/**
	 * Fail when the archive was closed.
	 *
	 * @throws \LogicException When closed.
	 */
	private function require_open(): void {
		if ( $this->closed ) {
			throw new \LogicException( 'The archive is already closed.' );
		}
	}

	/**
	 * Fail while a file is unfinished.
	 *
	 * @throws \LogicException When a file is unfinished.
	 */
	private function require_no_entry(): void {
		if ( null !== $this->entry ) {
			throw new \LogicException( 'A file is still being added to the archive.' );
		}
	}
}
