<?php
/**
 * The file index of a backup.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.

/**
 * JSON lines, one per file of the backup's complete file set:
 *
 *     {"p":"wp-content/uploads/a.jpg","s":1234,"m":1791818000,"b":"20261012-191500-full-a1b2c3"}
 *
 * p = path, s = size, m = modification time, b = ID of the backup that holds
 * this version. Paths that aren't valid UTF-8 are stored hex-encoded as
 * "px" instead of "p". The last line is a trailer, {"end":<number of
 * entries>}, so a truncated index is detected.
 *
 * Writing works across slices like TarWriter: add(), then state() at the end
 * of each slice and resume() in the next one; close() at the end.
 */
final class FileIndex {

	/**
	 * Uncompressed bytes collected before a block is written.
	 */
	const BUFFER = 4194304;

	/**
	 * Longest accepted line when reading.
	 */
	const MAX_LINE = 65536;

	private BlockWriter $out;
	private string $buffer = '';
	private int $count     = 0;
	private bool $closed   = false;

	/**
	 * Use writer() or resume().
	 *
	 * @param BlockWriter $out Output.
	 */
	private function __construct( BlockWriter $out ) {
		$this->out = $out;
	}

	/**
	 * Start a new index.
	 *
	 * @param BlockWriter $out Output (a new file).
	 */
	public static function writer( BlockWriter $out ): self {
		return new self( $out );
	}

	/**
	 * Continue an index.
	 *
	 * @param BlockWriter          $out   Output, resumed from $state['out'].
	 * @param array<string, mixed> $state From state().
	 */
	public static function resume( BlockWriter $out, array $state ): self {
		$index         = new self( $out );
		$index->count  = max( 0, (int) ( $state['count'] ?? 0 ) );
		$index->closed = ! empty( $state['closed'] );
		return $index;
	}

	/**
	 * Add a file.
	 *
	 * @param string $path      Path relative to the WordPress folder.
	 * @param int    $size      Size in bytes.
	 * @param int    $mtime     Modification time.
	 * @param string $backup_id Backup that holds this version.
	 * @throws FormatException UNSAFE_PATH for paths that aren't normalised relative paths, IO on write errors.
	 */
	public function add( string $path, int $size, int $mtime, string $backup_id ): void {
		if ( $this->closed ) {
			throw new \LogicException( 'The file index is already closed.' );
		}
		if ( PathGuard::relative( $path ) !== $path ) {
			throw new FormatException( sprintf( 'The path "%s" can\'t be stored in the file index.', PathGuard::printable( $path ) ), FormatException::UNSAFE_PATH );
		}
		if ( ! preg_match( Manifest::ID_PATTERN, $backup_id ) ) {
			throw new \InvalidArgumentException( 'Invalid backup ID.' );
		}

		$entry = preg_match( '//u', $path ) ? array( 'p' => $path ) : array( 'px' => bin2hex( $path ) );
		$line  = json_encode(
			$entry + array(
				's' => $size,
				'm' => $mtime,
				'b' => $backup_id,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		if ( false === $line ) {
			throw new FormatException( 'Couldn\'t encode the file index.', FormatException::IO );
		}

		$this->buffer .= $line . "\n";
		++$this->count;
		if ( strlen( $this->buffer ) >= self::BUFFER ) {
			$this->flush();
		}
	}

	/**
	 * Write buffered lines as a block.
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
	 * State to save between slices (flushes first).
	 *
	 * @return array{count: int, closed: bool, out: array<string, mixed>}
	 */
	public function state(): array {
		if ( ! $this->closed ) {
			$this->flush();
		}
		return array(
			'count'  => $this->count,
			'closed' => $this->closed,
			'out'    => $this->out->state(),
		);
	}

	/**
	 * Write the trailer and finish the file.
	 *
	 * @throws FormatException IO.
	 */
	public function close(): void {
		if ( $this->closed ) {
			return;
		}
		$this->buffer .= '{"end":' . $this->count . "}\n";
		$this->flush();
		$this->out->finish();
		$this->closed = true;
	}

	/**
	 * Entries added so far.
	 */
	public function count(): int {
		return $this->count;
	}

	/**
	 * Load a whole index for diffing.
	 *
	 * Memory grows with the number of files (roughly 300 bytes each); use
	 * each() to stream very large indexes.
	 *
	 * @param string      $path     Index file.
	 * @param string|null $password Password when encrypted.
	 * @return array<string, array{0: int, 1: int, 2: string}> Path => [size, mtime, backup ID].
	 * @throws FormatException CORRUPT, IO or WRONG_PASSWORD.
	 */
	public static function load( string $path, ?string $password ): array {
		$files = array();
		self::each(
			$path,
			$password,
			static function ( string $file, int $size, int $mtime, string $backup_id ) use ( &$files ) {
				$files[ $file ] = array( $size, $mtime, $backup_id );
			}
		);
		return $files;
	}

	/**
	 * Stream an index: calls $callback( string $path, int $size, int $mtime,
	 * string $backup_id ) for every entry.
	 *
	 * @param string      $path     Index file.
	 * @param string|null $password Password when encrypted.
	 * @param callable    $callback Callback.
	 * @return int Number of entries.
	 * @throws FormatException CORRUPT (also when the trailer is missing), IO or WRONG_PASSWORD.
	 */
	public static function each( string $path, ?string $password, callable $callback ): int {
		$reader  = new BlockReader( $path, $password );
		$buffer  = '';
		$count   = 0;
		$trailer = null;

		while ( true ) {
			$chunk = $reader->next();
			if ( null !== $chunk ) {
				$buffer .= $chunk;
			}

			$lines  = explode( "\n", $buffer );
			$buffer = null === $chunk ? '' : (string) array_pop( $lines );
			if ( strlen( $buffer ) > self::MAX_LINE ) {
				throw self::corrupt();
			}

			foreach ( $lines as $line ) {
				if ( '' === $line ) {
					continue;
				}
				if ( null !== $trailer ) {
					throw self::corrupt();
				}
				$entry = json_decode( $line, true );
				if ( ! is_array( $entry ) ) {
					throw self::corrupt();
				}
				if ( array_key_exists( 'end', $entry ) ) {
					$trailer = $entry['end'];
					continue;
				}

				$file = self::entry_path( $entry );
				if ( null === $file || ! is_int( $entry['s'] ?? null ) || ! is_int( $entry['m'] ?? null ) || $entry['s'] < 0 || ! is_string( $entry['b'] ?? null ) || ! preg_match( Manifest::ID_PATTERN, $entry['b'] ) ) {
					throw self::corrupt();
				}
				$callback( $file, $entry['s'], $entry['m'], $entry['b'] );
				++$count;
			}

			if ( null === $chunk ) {
				break;
			}
		}

		if ( $trailer !== $count ) {
			throw new FormatException( sprintf( 'The file index %s is incomplete.', basename( $path ) ), FormatException::CORRUPT );
		}
		return $count;
	}

	/**
	 * Path of an entry, validated.
	 *
	 * @param array<string, mixed> $entry Entry.
	 */
	private static function entry_path( array $entry ): ?string {
		if ( isset( $entry['p'] ) && is_string( $entry['p'] ) ) {
			$file = $entry['p'];
		} elseif ( isset( $entry['px'] ) && is_string( $entry['px'] ) && preg_match( '/^(?:[0-9a-f]{2})+$/', $entry['px'] ) ) {
			$file = (string) hex2bin( $entry['px'] );
		} else {
			return null;
		}
		return PathGuard::relative( $file ) === $file ? $file : null;
	}

	/**
	 * Exception for a damaged index.
	 */
	private static function corrupt(): FormatException {
		return new FormatException( 'The file index of the backup is damaged.', FormatException::CORRUPT );
	}
}
