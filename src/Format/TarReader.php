<?php
/**
 * Reads and safely extracts .tar.gz archive parts across many requests.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.WP.AlternativeFunctions.unlink_unlink -- Also runs without WordPress (in the recovery file); streams files that can be several GB.

/**
 * Tar reader on top of a BlockReader (formats: see TarHeader).
 *
 * Extraction rules:
 * - Every name goes through PathGuard; unsafe names are skipped with a warning.
 * - Only regular files and directories are created: directories with mode
 *   0755, files with mode 0644 (modes in the archive are ignored). Symbolic
 *   links, hard links, devices, FIFOs and sparse files are skipped with a
 *   warning.
 * - Entries under "symelo-meta/" are never extracted (use read_file()).
 * - Files are written to a temporary file with a random 128-bit name
 *   ("{32 hex}.part") in the caller's private working folder ($work, e.g.
 *   the restore's protected data folder; never next to the target) and
 *   moved over the target when complete (FileMover). On the same file system
 *   the move is a rename, so the target is replaced atomically; across file
 *   systems the file is copied over the target, after checking the free
 *   space. A copy that fails (a full disk) stops the extraction with an IO
 *   error and keeps the temporary file; continuing from the last saved state
 *   writes the target again. A symbolic link at the target is
 *   removed first, so nothing is written through it. A large file can span
 *   many slices; the temporary file is kept between them. The caller
 *   deletes $work when the extraction is done (a slice that dies before
 *   its state is saved can leave a temporary file there).
 * - Files that couldn't be created or replaced (permissions) are skipped
 *   with a warning and counted ("failed" in the state).
 * - The archive must end with the end-of-archive blocks; an archive without
 *   them is reported as incomplete.
 *
 * Crash safety: when a slice dies before its state is saved, the next one
 * starts from the previous state: files completed in the lost slice are
 * extracted again (replaced as above), and a partly written temporary
 * file is cut back to the saved length before writing continues.
 *
 * One TarReader is used for one task: extract(), list_entries() or
 * read_file(). Between slices, save state() and continue with
 * TarReader::open( $path, $password, $state ) (or create the BlockReader
 * with $state['in'] yourself).
 */
final class TarReader {

	/**
	 * Bytes written to disk per step (deadline checks happen in between).
	 */
	const PIECE = 1048576;

	/**
	 * Warnings kept in the state (further ones are only counted).
	 */
	const MAX_WARNINGS = 100;

	/**
	 * Entries below this folder hold metadata and are never extracted.
	 */
	const META_PREFIX = 'symelo-meta/';

	private BlockReader $in;
	private string $buffer = '';
	private int $pos       = 0;
	private bool $eof      = false;
	private string $root   = '';

	/**
	 * Folder for staged entries ('' for none) and the callback that picks them (see extract()).
	 */
	private string $stage = '';

	/**
	 * Private working folder for temporary files.
	 *
	 * @var string
	 */
	private string $work = '';

	/**
	 * Callback deciding which entries are staged.
	 *
	 * @var callable|null
	 */
	private $staged = null;

	/**
	 * Output handle of the file being extracted.
	 *
	 * @var resource|null
	 */
	private $output = null;

	/**
	 * Entry whose data is being read: n (name), s (size), d (bytes done),
	 * m (mtime), x (true = extract to disk, false = skip).
	 *
	 * @var array{n: string, s: int, d: int, m: int, x: bool}|null
	 */
	private ?array $entry = null;

	private int $pad     = 0;
	private bool $ended  = false;
	private bool $done   = false;
	private int $entries = 0;
	private int $bytes   = 0;
	private int $more    = 0;
	private int $failed  = 0;

	/**
	 * Warnings.
	 *
	 * @var string[]
	 */
	private array $warnings = array();

	/**
	 * Reader for an archive.
	 *
	 * @param BlockReader          $in    Reader, created with $state['in'] as its position when resuming.
	 * @param array<string, mixed> $state From state(), or [] to start.
	 * @throws FormatException CORRUPT when the state is invalid.
	 * @throws \LogicException When the reader isn't at the state's position.
	 */
	public function __construct( BlockReader $in, array $state = array() ) {
		$this->in = $in;
		if ( ! $state ) {
			return;
		}

		if ( 1 !== (int) ( $state['v'] ?? 0 ) ) {
			throw new FormatException( 'The saved state of an archive is invalid.', FormatException::CORRUPT );
		}
		$expected = (array) ( $state['in'] ?? array() );
		$actual   = $in->position();
		if ( (int) ( $expected['o'] ?? -1 ) !== $actual['o'] || (int) ( $expected['s'] ?? -1 ) !== $actual['s'] ) {
			throw new \LogicException( 'Create the BlockReader with $state["in"] as its position, or use TarReader::open().' );
		}

		$entry = $state['entry'] ?? null;
		if ( null !== $entry ) {
			$valid = is_array( $entry ) && isset( $entry['n'], $entry['s'], $entry['d'] )
				&& (int) $entry['d'] >= 0 && (int) $entry['d'] <= (int) $entry['s']
				&& ( empty( $entry['x'] ) || ( null !== PathGuard::relative( (string) $entry['n'] ) && 1 === preg_match( '/^[0-9a-f]{32}$/', (string) ( $entry['t'] ?? '' ) ) ) );
			if ( ! $valid ) {
				throw new FormatException( 'The saved state of an archive is invalid.', FormatException::CORRUPT );
			}
			$this->entry = array(
				'n' => (string) $entry['n'],
				's' => (int) $entry['s'],
				'd' => (int) $entry['d'],
				'm' => (int) ( $entry['m'] ?? 0 ),
				'x' => ! empty( $entry['x'] ),
				'a' => ! empty( $entry['a'] ),
				't' => (string) ( $entry['t'] ?? '' ),
			);
		}

		$this->pad      = max( 0, min( TarHeader::BLOCK - 1, (int) ( $state['pad'] ?? 0 ) ) );
		$this->ended    = ! empty( $state['ended'] );
		$this->done     = ! empty( $state['done'] );
		$this->entries  = max( 0, (int) ( $state['entries'] ?? 0 ) );
		$this->bytes    = max( 0, (int) ( $state['bytes'] ?? 0 ) );
		$this->warnings = array_slice( array_map( 'strval', (array) ( $state['warnings'] ?? array() ) ), 0, self::MAX_WARNINGS );
		$this->more     = max( 0, (int) ( $state['more_warnings'] ?? 0 ) );
		$this->failed   = max( 0, (int) ( $state['failed'] ?? 0 ) );
	}

	/**
	 * Close the output file when the object goes away.
	 */
	public function __destruct() {
		$this->close_output();
	}

	/**
	 * Open an archive file, resuming from a state.
	 *
	 * @param string               $path     Archive path.
	 * @param string|null          $password Password for encrypted parts.
	 * @param array<string, mixed> $state    From state(), or [] to start.
	 * @throws FormatException IO, CORRUPT or WRONG_PASSWORD.
	 */
	public static function open( string $path, ?string $password, array $state = array() ): self {
		$position = isset( $state['in'] ) && is_array( $state['in'] ) ? $state['in'] : array();
		return new self( new BlockReader( $path, $password, $position ), $state );
	}

	/**
	 * Extract entries below a folder until the deadline or the end of the
	 * archive (at least one step is always done).
	 *
	 * @param string        $root     Existing target folder (e.g. the WordPress folder).
	 * @param string        $work     Existing private folder for the temporary files (protected from
	 *                                web access, e.g. the restore's data folder). Pass the same one
	 *                                when resuming.
	 * @param float         $deadline microtime( true ) to stop by.
	 * @param callable|null $filter   function( string $name ): bool, called with the normalised name of each
	 *                                file and directory; false skips it.
	 * @param string        $stage    Existing folder for staged entries ('' for none).
	 * @param callable|null $staged   function( string $name ): bool, true puts the entry below $stage
	 *                                (same relative name) instead of $root. Pass the same $stage when
	 *                                resuming.
	 * @return array<string, mixed> The state: done, entries (extracted so far), failed (files that
	 *                              couldn't be written), bytes, warnings, ...
	 * @throws FormatException CORRUPT for damaged or truncated archives, IO for write errors (e.g. a full disk).
	 */
	public function extract( string $root, string $work, float $deadline, ?callable $filter = null, string $stage = '', ?callable $staged = null ): array {
		$this->root  = rtrim( $root, '/' );
		$this->work  = rtrim( $work, '/' );
		$this->stage = rtrim( $stage, '/' );
		if ( '' === $this->root || ! is_dir( $this->root ) || ( '' !== $this->stage && ! is_dir( $this->stage ) ) ) {
			throw new FormatException( 'The folder to restore into doesn\'t exist.', FormatException::IO );
		}
		if ( '' === $this->work || ! is_dir( $this->work ) ) {
			throw new FormatException( 'The working folder for temporary files doesn\'t exist.', FormatException::IO );
		}
		if ( null !== $this->entry && $this->entry['a'] && '' === $this->stage ) {
			throw new FormatException( 'The saved state of an archive is invalid.', FormatException::CORRUPT );
		}
		$this->staged = '' !== $this->stage ? $staged : null;

		$start = $this->progress_key();
		$first = true;
		while ( ! $this->done ) {
			if ( ! $first && microtime( true ) >= $deadline && $this->can_pause() ) {
				break;
			}
			$first = false;

			if ( null !== $this->entry ) {
				$this->stream( $deadline );
			} elseif ( $this->ended ) {
				$this->drain();
			} else {
				$header = $this->next_header();
				if ( null !== $header ) {
					$this->begin_extract( $header, $filter );
				}
			}
		}

		$this->close_output();
		$this->require_progress( $start );
		return $this->state();
	}

	/**
	 * List entries (names normalised; unsafe names are left out with a
	 * warning) until the deadline, the limit or the end of the archive.
	 * Content is skipped. Call again to continue.
	 *
	 * @param float $deadline microtime( true ) to stop by.
	 * @param int   $limit    Most entries to return in this call.
	 * @return array{done: bool, entries: array<int, array{name: string, type: string, size: int, mtime: int}>}
	 *               type: file, dir, symlink, link or other.
	 * @throws FormatException CORRUPT for damaged or truncated archives.
	 */
	public function list_entries( float $deadline, int $limit = 5000 ): array {
		$found = array();
		$first = true;
		$limit = max( 1, $limit );
		$count = 0;
		$start = $this->progress_key();
		while ( ! $this->done ) {
			// Stop only where the state can be saved (the limit is approximate).
			if ( ( $count >= $limit || ( ! $first && microtime( true ) >= $deadline ) ) && $this->can_pause() ) {
				break;
			}
			$first = false;

			if ( null !== $this->entry ) {
				$this->stream( $deadline );
			} elseif ( $this->ended ) {
				$this->drain();
			} else {
				$header = $this->next_header();
				if ( null === $header ) {
					continue;
				}
				$name = PathGuard::relative( $header['name'] );
				if ( null === $name ) {
					$this->warn( sprintf( 'Skipped "%s": the path is unsafe.', PathGuard::printable( $header['name'] ) ) );
				} else {
					++$count;
					$found[] = array(
						'name'  => $name,
						'type'  => self::kind( $header ),
						'size'  => $header['size'],
						'mtime' => $header['mtime'],
					);
				}
				$this->skip_entry( $header );
			}
		}

		$this->require_progress( $start );
		return array(
			'done'    => $this->done,
			'entries' => $found,
		);
	}

	/**
	 * Find a file from the current position on and return its content, e.g.
	 * read_file( 'symelo-meta/wp-config.php', 1048576, $deadline ). Reads up to
	 * the end of the archive when the file isn't there, so such entries
	 * belong at the start of the first part.
	 *
	 * With a deadline, the search stops when it passes (after at least one
	 * step) with a DeadlineException. The reader is then at a point where
	 * state() can be saved: continue with TarReader::open( $path, $password,
	 * $state )->read_file( ... ) in the next request.
	 *
	 * @param string $name      Entry name.
	 * @param int    $max_bytes Largest accepted size.
	 * @param float  $deadline  microtime( true ) to stop by, or 0 for no limit.
	 * @return string|null Content, or null when the archive has no such file.
	 * @throws FormatException CORRUPT for damaged archives, UNSUPPORTED when the file is larger than $max_bytes.
	 * @throws DeadlineException When the deadline passes before the file is found.
	 */
	public function read_file( string $name, int $max_bytes, float $deadline = 0.0 ): ?string {
		$wanted = PathGuard::relative( $name );
		if ( null === $wanted ) {
			return null;
		}
		$limit = $deadline > 0 ? $deadline : INF;
		$start = $this->progress_key();

		$first = true;
		while ( ! $this->done ) {
			if ( ! $first && microtime( true ) >= $limit && $this->can_pause() ) {
				$this->require_progress( $start );
				throw new DeadlineException( sprintf( 'Looking for %s in the backup took longer than this step allows. It continues in the next step.', PathGuard::printable( $wanted ) ) );
			}
			$first = false;

			if ( null !== $this->entry ) {
				$this->stream( $limit );
				continue;
			}
			if ( $this->ended ) {
				$this->drain();
				continue;
			}

			$header = $this->next_header();
			if ( null === $header ) {
				continue;
			}
			if ( 'file' === self::kind( $header ) && PathGuard::relative( $header['name'] ) === $wanted ) {
				if ( $header['size'] > $max_bytes ) {
					throw new FormatException( sprintf( 'The file %s in the backup is larger than expected.', PathGuard::printable( $wanted ) ), FormatException::UNSUPPORTED );
				}
				if ( ! $this->fill( $header['size'] ) ) {
					throw $this->truncated();
				}
				$data      = $this->take( $header['size'] );
				$this->pad = TarHeader::padding( $header['size'] );
				return $data;
			}
			$this->skip_entry( $header );
		}

		return null;
	}

	/**
	 * State to save between slices (valid after extract() or list_entries()
	 * returned, or read_file() threw a DeadlineException). "in" is the
	 * BlockReader position.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		return array(
			'v'             => 1,
			'in'            => $this->in->position( $this->available() ),
			'entry'         => $this->entry,
			'pad'           => $this->pad,
			'ended'         => $this->ended,
			'done'          => $this->done,
			'entries'       => $this->entries,
			'bytes'         => $this->bytes,
			'warnings'      => $this->warnings,
			'more_warnings' => $this->more,
			'failed'        => $this->failed,
		);
	}

	/**
	 * Warnings collected so far (also in the state).
	 *
	 * @return string[]
	 */
	public function warnings(): array {
		$warnings = $this->warnings;
		if ( $this->more > 0 ) {
			$warnings[] = sprintf( '%d more warnings were not listed.', $this->more );
		}
		return $warnings;
	}

	/**
	 * Internal details for diagnostics and error reports.
	 *
	 * @return array<string, mixed>
	 */
	public function debug(): array {
		return array(
			'entry'      => null === $this->entry ? null : array(
				'name' => PathGuard::printable( $this->entry['n'] ),
				'done' => $this->entry['d'],
				'size' => $this->entry['s'],
				'disk' => $this->entry['x'],
			),
			'pad'        => $this->pad,
			'buffer'     => strlen( $this->buffer ),
			'pos'        => $this->pos,
			'unread'     => $this->available(),
			'rewindable' => $this->in->rewindable(),
			'block'      => $this->in->position(),
			'eof'        => $this->eof,
			'ended'      => $this->ended,
			'done'       => $this->done,
			'entries'    => $this->entries,
			'bytes'      => $this->bytes,
		);
	}

	/**
	 * Everything that changes when reading makes progress.
	 */
	private function progress_key(): string {
		$unread   = $this->available();
		$position = $unread <= $this->in->rewindable() ? $this->in->position( $unread ) : array( 'unread' => $unread );
		return serialize( array( $position, $this->entry, $this->pad, $this->ended, $this->done ) );
	}

	/**
	 * Every call must move forward; a call that doesn't would make a
	 * restore loop forever, so it fails instead.
	 *
	 * @param string $start progress_key() at the start of the call.
	 * @throws FormatException CORRUPT when nothing changed.
	 */
	private function require_progress( string $start ): void {
		if ( $this->done || $this->progress_key() !== $start ) {
			return;
		}
		$debug = $this->debug();
		throw new FormatException(
			sprintf(
				'Reading the archive made no progress (block at offset %1$d, %2$d bytes into it; %3$s; %4$d bytes buffered, end marker %5$s). The archive may be damaged.',
				(int) $debug['block']['o'],
				(int) $debug['block']['s'],
				null === $debug['entry'] ? 'between entries' : sprintf( 'entry "%1$s" at %2$d of %3$d bytes', $debug['entry']['name'], $debug['entry']['done'], $debug['entry']['size'] ),
				(int) $debug['unread'],
				$this->ended ? 'seen' : 'not seen'
			),
			FormatException::CORRUPT
		);
	}

	/**
	 * Read headers until the next real entry, applying GNU long names and
	 * PAX records. Returns null (and marks the archive as ended) at the
	 * end-of-archive block.
	 *
	 * @return array{name: string, type: string, size: int, mtime: int, mode: int, linkname: string, sparse: bool}|null
	 * @throws FormatException CORRUPT.
	 */
	private function next_header(): ?array {
		$extended = array();

		while ( true ) {
			if ( $this->pad > 0 ) {
				if ( ! $this->fill( $this->pad ) ) {
					throw $this->truncated();
				}
				$this->pos += $this->pad;
				$this->pad  = 0;
			}

			if ( ! $this->fill( TarHeader::BLOCK ) ) {
				if ( 0 === $this->available() && ! $extended ) {
					throw new FormatException( 'The archive is incomplete: its end marker is missing.', FormatException::CORRUPT );
				}
				throw $this->truncated();
			}

			$header = TarHeader::decode( $this->take( TarHeader::BLOCK ) );
			if ( null === $header ) {
				if ( $extended ) {
					throw new FormatException( 'The archive is damaged: an extended header isn\'t followed by a file.', FormatException::CORRUPT );
				}
				$this->ended = true;
				return null;
			}

			$type = $header['type'];
			if ( 'L' === $type || 'K' === $type || 'x' === $type || 'g' === $type ) {
				if ( $header['size'] > TarHeader::MAX_META ) {
					throw new FormatException( 'The archive is damaged: an extended header is too large.', FormatException::CORRUPT );
				}
				if ( ! $this->fill( $header['size'] ) ) {
					throw $this->truncated();
				}
				$data      = $this->take( $header['size'] );
				$this->pad = TarHeader::padding( $header['size'] );

				if ( 'L' === $type ) {
					$nul              = strpos( $data, "\0" );
					$extended['path'] = false === $nul ? $data : substr( $data, 0, $nul );
				} elseif ( 'x' === $type ) {
					$extended = array_merge( $extended, self::pax_values( TarHeader::parse_pax( $data ) ) );
				}
				continue;
			}

			if ( isset( $extended['path'] ) ) {
				$header['name'] = $extended['path'];
			}
			if ( isset( $extended['size'] ) ) {
				$header['size'] = $extended['size'];
			}
			if ( isset( $extended['mtime'] ) ) {
				$header['mtime'] = $extended['mtime'];
			}
			$header['sparse'] = ! empty( $extended['sparse'] ) || 'S' === $type;

			return $header;
		}
	}

	/**
	 * The PAX records we use.
	 *
	 * @param array<string, string> $records Records.
	 * @return array<string, mixed>
	 * @throws FormatException CORRUPT for invalid values.
	 */
	private static function pax_values( array $records ): array {
		$values = array();
		foreach ( $records as $key => $value ) {
			if ( 'path' === $key ) {
				$values['path'] = $value;
			} elseif ( 'size' === $key ) {
				if ( ! preg_match( '/^\d{1,18}$/', $value ) ) {
					throw new FormatException( 'The archive is damaged: an extended header has an invalid size.', FormatException::CORRUPT );
				}
				$values['size'] = (int) $value;
			} elseif ( 'mtime' === $key && preg_match( '/^\d{1,15}(\.\d*)?$/', $value ) ) {
				$values['mtime'] = (int) $value;
			} elseif ( 0 === strpos( (string) $key, 'GNU.sparse.' ) ) {
				$values['sparse'] = true;
			}
		}
		return $values;
	}

	/**
	 * Decide what to do with an entry while extracting.
	 *
	 * @param array<string, mixed> $header  Header from next_header().
	 * @param callable|null        $filter  Filter.
	 */
	private function begin_extract( array $header, ?callable $filter ): void {
		$kind = self::kind( $header );
		$name = PathGuard::relative( $header['name'] );
		$show = PathGuard::printable( null === $name ? $header['name'] : $name );

		if ( null === $name ) {
			$this->warn( sprintf( 'Skipped "%s": the path is unsafe.', $show ) );
			$this->skip_entry( $header );
			return;
		}
		if ( 'file' !== $kind && 'dir' !== $kind ) {
			$this->warn( sprintf( 'Skipped %1$s: %2$s entries aren\'t restored.', $show, 'symlink' === $kind ? 'symbolic link' : ( 'link' === $kind ? 'hard link' : 'special file' ) ) );
			$this->skip_entry( $header );
			return;
		}
		if ( 0 === strpos( $name . '/', self::META_PREFIX ) || ( null !== $filter && ! $filter( $name ) ) ) {
			$this->skip_entry( $header );
			return;
		}
		if ( $header['sparse'] ) {
			$this->warn( sprintf( 'Skipped %s: sparse files aren\'t supported.', $show ) );
			$this->skip_entry( $header );
			return;
		}

		$alternate = null !== $this->staged && ( $this->staged )( $name );
		$root      = $alternate ? $this->stage : $this->root;
		if ( 'dir' === $kind ) {
			if ( $this->ensure_dir( $name, $root ) ) {
				++$this->entries;
			}
			$this->skip_entry( $header );
			return;
		}

		$extract = false;
		$parent  = dirname( $name );
		if ( '.' === $parent || $this->ensure_dir( $parent, $root ) ) {
			$target = PathGuard::join( $root, $name );
			if ( is_dir( $target ) && ! is_link( $target ) ) {
				$this->warn( sprintf( 'Skipped %s: a folder with that name exists.', $show ) );
			} else {
				$extract = true;
			}
		}
		if ( ! $extract ) {
			++$this->failed;
		}

		$this->entry = array(
			'n' => $name,
			's' => $header['size'],
			'd' => 0,
			'm' => $header['mtime'],
			'x' => $extract,
			'a' => $alternate,
			't' => $extract ? bin2hex( random_bytes( 16 ) ) : '',
		);
	}

	/**
	 * Skip an entry's data.
	 *
	 * @param array<string, mixed> $header Header.
	 */
	private function skip_entry( array $header ): void {
		$this->entry = array(
			'n' => '',
			's' => (int) $header['size'],
			'd' => 0,
			'm' => 0,
			'x' => false,
			'a' => false,
			't' => '',
		);
	}

	/**
	 * Read the current entry's data (to disk or skipped) until it is done or
	 * the deadline passes.
	 *
	 * @param float $deadline microtime( true ) to stop by.
	 * @throws FormatException CORRUPT or IO.
	 */
	private function stream( float $deadline ): void {
		$entry = &$this->entry;

		if ( $entry['x'] && null === $this->output ) {
			$this->open_output();
		}

		while ( $entry['d'] < $entry['s'] ) {
			if ( 0 === $this->available() && ! $this->fill( 1 ) ) {
				$this->close_output();
				throw $this->truncated();
			}
			$length = (int) min( $entry['s'] - $entry['d'], $this->available(), self::PIECE );
			if ( $entry['x'] ) {
				$this->write_output( substr( $this->buffer, $this->pos, $length ) );
				$this->bytes += $length;
			}
			$this->pos  += $length;
			$entry['d'] += $length;

			if ( $entry['d'] < $entry['s'] && microtime( true ) >= $deadline && $this->can_pause() ) {
				return;
			}
		}

		if ( $entry['x'] ) {
			$this->finish_output();
		}
		$this->pad   = TarHeader::padding( $entry['s'] );
		$this->entry = null;
	}

	/**
	 * Read past the end-of-archive blocks to the end of the file, so the
	 * BlockReader verifies the rest (final frame, gzip trailers).
	 */
	private function drain(): void {
		$this->pos = strlen( $this->buffer );
		if ( ! $this->fill( 1 ) ) {
			$this->done = true;
			return;
		}
		// Consume the chunk now, so a saved state never points before it.
		$this->pos = strlen( $this->buffer );
	}

	/**
	 * Open the temporary file of the entry being extracted (truncated to the
	 * bytes already written when resuming). Skips the entry with a warning
	 * when the file can't be created, and silently when a slice that never
	 * returned had completed it already.
	 *
	 * @throws FormatException IO when a partly written file disappeared.
	 */
	private function open_output(): void {
		$name = $this->entry['n'];
		$temp = $this->temp_path();
		$done = $this->entry['d'];

		if ( 0 === $done ) {
			$handle = @fopen( $temp, 'wb' );
			if ( $handle ) {
				@chmod( $temp, 0600 );
			}
		} else {
			clearstatcache( true, $temp );
			if ( ! file_exists( $temp ) && $this->was_moved() ) {
				$this->entry['x'] = false;
				++$this->entries;
				return;
			}
			if ( ! is_file( $temp ) || filesize( $temp ) < $done ) {
				throw new FormatException( sprintf( 'The partly restored file %s disappeared. Start the restore again.', PathGuard::printable( $name ) ), FormatException::IO );
			}
			$handle = @fopen( $temp, 'r+b' );
			if ( $handle && ( ! ftruncate( $handle, $done ) || 0 !== fseek( $handle, 0, SEEK_END ) ) ) {
				fclose( $handle );
				$handle = false;
			}
		}

		if ( ! $handle ) {
			if ( $done > 0 ) {
				throw new FormatException( sprintf( 'Couldn\'t continue writing %s.', PathGuard::printable( $name ) ), FormatException::IO );
			}
			$this->warn( sprintf( 'Skipped %s: the file couldn\'t be created (check the folder permissions).', PathGuard::printable( $name ) ) );
			$this->entry['x'] = false;
			++$this->failed;
			return;
		}
		$this->output = $handle;
	}

	/**
	 * Whether the current entry is in place already: its target has the size
	 * and the modification time that finish_output() gives complete files.
	 */
	private function was_moved(): bool {
		$target = PathGuard::join( $this->entry_root(), $this->entry['n'] );
		clearstatcache( true, $target );
		return $this->entry['m'] > 0 && is_file( $target ) && ! is_link( $target ) && filesize( $target ) === $this->entry['s'] && filemtime( $target ) === $this->entry['m'];
	}

	/**
	 * Write to the output file.
	 *
	 * @param string $data Data.
	 * @throws FormatException IO on short writes.
	 */
	private function write_output( string $data ): void {
		$total = strlen( $data );
		$done  = 0;
		while ( $done < $total ) {
			$written = @fwrite( $this->output, 0 === $done ? $data : substr( $data, $done ) );
			if ( ! $written ) {
				$name = $this->entry['n'];
				$this->close_output();
				throw new FormatException( sprintf( 'Couldn\'t write %s. The disk may be full.', PathGuard::printable( $name ) ), FormatException::IO );
			}
			$done += $written;
		}
	}

	/**
	 * Complete the extracted file: mode 0644, modification time, move it
	 * over the target.
	 *
	 * @throws FormatException IO when the target couldn't be written completely (the temporary file stays).
	 */
	private function finish_output(): void {
		$name = $this->entry['n'];
		$temp = $this->temp_path();
		$this->close_output();

		$target = PathGuard::join( $this->entry_root(), $name );
		if ( is_dir( $target ) && ! is_link( $target ) ) {
			@unlink( $temp );
			++$this->failed;
			$this->warn( sprintf( 'Skipped %s: a folder with that name exists.', PathGuard::printable( $name ) ) );
			return;
		}

		// Before the move, so was_moved() recognises the file right after it.
		@chmod( $temp, 0644 );
		if ( $this->entry['m'] > 0 ) {
			@touch( $temp, $this->entry['m'] );
		}
		if ( ! FileMover::move( $temp, $target ) ) {
			@unlink( $temp );
			++$this->failed;
			$this->warn( sprintf( 'Couldn\'t replace %s (check the file permissions).', PathGuard::printable( $name ) ) );
			return;
		}
		@chmod( $target, 0644 );
		if ( $this->entry['m'] > 0 ) {
			@touch( $target, $this->entry['m'] );
		}
		++$this->entries;
	}

	/**
	 * Close the output handle (the temporary file stays for a resume).
	 */
	private function close_output(): void {
		if ( $this->output ) {
			fflush( $this->output );
			fclose( $this->output );
		}
		$this->output = null;
	}

	/**
	 * Temporary file of the current entry: a random name in the private
	 * working folder.
	 */
	private function temp_path(): string {
		return $this->work . '/' . $this->entry['t'] . '.part';
	}

	/**
	 * Folder the current entry is extracted into.
	 */
	private function entry_root(): string {
		return null !== $this->entry && $this->entry['a'] ? $this->stage : $this->root;
	}

	/**
	 * Create a folder (and its parents) below the root with mode 0755.
	 *
	 * @param string $relative Normalised relative folder.
	 * @param string $root     Folder it is relative to.
	 */
	private function ensure_dir( string $relative, string $root ): bool {
		$path = $root;
		foreach ( explode( '/', $relative ) as $segment ) {
			$path .= '/' . $segment;
			if ( is_dir( $path ) ) {
				continue;
			}
			if ( file_exists( $path ) || is_link( $path ) ) {
				$this->warn( sprintf( 'Couldn\'t create the folder %s: a file with that name exists.', PathGuard::printable( $relative ) ) );
				return false;
			}
			if ( ! @mkdir( $path, 0755 ) && ! is_dir( $path ) ) {
				$this->warn( sprintf( 'Couldn\'t create the folder %s (check the folder permissions).', PathGuard::printable( $relative ) ) );
				return false;
			}
			@chmod( $path, 0755 );
		}
		return true;
	}

	/**
	 * Kind of entry: file, dir, symlink, link or other.
	 *
	 * @param array<string, mixed> $header Header.
	 */
	private static function kind( array $header ): string {
		switch ( $header['type'] ) {
			case '0':
			case "\0":
			case '7':
				return '/' === substr( $header['name'], -1 ) ? 'dir' : 'file';
			case '5':
				return 'dir';
			case '2':
				return 'symlink';
			case '1':
				return 'link';
			default:
				return 'other';
		}
	}

	/**
	 * Whether the state can be saved now: the unread buffered bytes must all
	 * come from the BlockReader's current block.
	 */
	private function can_pause(): bool {
		return $this->available() <= $this->in->rewindable();
	}

	/**
	 * Make sure at least $need unread bytes are buffered.
	 *
	 * @param int $need Bytes.
	 * @return bool False when the archive ends first.
	 */
	private function fill( int $need ): bool {
		while ( $this->available() < $need ) {
			if ( $this->eof ) {
				return false;
			}
			$chunk = $this->in->next();
			if ( null === $chunk ) {
				$this->eof = true;
				return false;
			}
			if ( $this->pos > 0 ) {
				$this->buffer = (string) substr( $this->buffer, $this->pos );
				$this->pos    = 0;
			}
			$this->buffer .= $chunk;
		}
		return true;
	}

	/**
	 * Unread buffered bytes.
	 */
	private function available(): int {
		return strlen( $this->buffer ) - $this->pos;
	}

	/**
	 * Consume bytes from the buffer.
	 *
	 * @param int $length Bytes.
	 */
	private function take( int $length ): string {
		$data       = (string) substr( $this->buffer, $this->pos, $length );
		$this->pos += strlen( $data );
		return $data;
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
			++$this->more;
		}
	}

	/**
	 * The exception for an archive that ends too early.
	 */
	private function truncated(): FormatException {
		return new FormatException( 'The archive is incomplete: it ends in the middle of a file.', FormatException::CORRUPT );
	}
}
