<?php
/**
 * Imports a database dump across many requests.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.

/**
 * Executes the statements of a dump written by Dumper (one per line). Lines
 * that don't end with ";" are joined with the next ones, so multi-line
 * statements of older or foreign dumps work as long as no line inside a
 * quoted value ends with ";".
 *
 * Completeness: the dump must end with "-- symelo:complete". Statements are
 * executed as they are read, so a truncated dump has already replaced the
 * tables it reached when the importer reports it as incomplete (CORRUPT).
 * Verify the file's SHA-256 from the manifest before importing to catch that
 * up front; the encrypted format and the gzip checksums also detect damage
 * as soon as the damaged block is read.
 *
 * Safety: only statements a dump needs are executed, each on a single table
 * of the current database, also inside /*!...*\/ version comments: SET
 * (only what dumps write, see check_set()), DROP TABLE/VIEW, CREATE TABLE with column
 * definitions, CREATE VIEW (rebuilt without DEFINER, ALGORITHM and SQL
 * SECURITY), INSERT/REPLACE with a VALUES list, and ALTER TABLE ...
 * DISABLE/ENABLE KEYS. LOCK/UNLOCK TABLES, transactions and autocommit
 * changes are ignored; anything else (GRANT, USE, INSERT ... SELECT,
 * triggers, procedures, ...) is skipped with a warning. Values inside a
 * VALUES list are not parsed.
 *
 * Prefix change: with old_prefix and new_prefix, the leading table name of
 * DROP, CREATE, INSERT, ALTER and VIEW statements is renamed when it starts
 * with old_prefix, as are REFERENCES/CONSTRAINT names in CREATE TABLE and
 * every backticked identifier that starts with old_prefix inside a view
 * definition. Data is never changed.
 *
 * Staging (option stage, used by restores inside WordPress): every table is
 * created under a temporary name, stage + its final name (staged_name()),
 * so the live tables stay untouched until swap() renames all of them at
 * once. Foreign keys point at the staged tables, constraint names get or
 * lose the stage prefix (so they never clash with the live ones), and views
 * are collected in the state's "views" (with their final names) instead of
 * being created, to be created after the swap. The state's "staged" maps
 * staged names to final names.
 *
 * SET statements are replayed at the start of every slice, because each
 * slice may use a new connection. run() puts the connection's own values
 * (time zone, sql_mode, ...) back at the end of the slice, so WordPress never
 * works with the dump's. Failures of CREATE VIEW are warnings (a
 * view may depend on a table that was skipped).
 *
 * Crash safety: if PHP dies during a slice (time limit, fatal error), the
 * state saved before that slice points before statements that already ran,
 * and running the same INSERTs again would fail or duplicate rows. The state
 * therefore remembers where the current table starts in the dump
 * ("section": its "-- table:" line, or its DROP/CREATE in dumps without
 * those comments). SET, DROP and CREATE OR REPLACE VIEW are idempotent;
 * only a table's rows need this. Two ways to recover:
 *
 * 1. Checkpoint (recommended, covers every table): pass $checkpoint to
 *    run(). It is called once per slice, before any statement runs, with
 *    the state marked "in_slice"; save it the same way as run()'s result
 *    (which has in_slice = false). When run() is given a state that still
 *    has in_slice set, the previous slice never returned: the import goes
 *    back to the start of the current section, drops that table (unless it
 *    is in skip_tables) and imports it again from its first statement.
 *
 *        $importer = SqlImporter::open( $db, $file, $password, $options, $state );
 *        $state    = $importer->run( $state, $deadline, function ( $state ) use ( $job ) { $job->save( $state ); } );
 *        $job->save( $state );
 *
 * 2. Without a checkpoint: when the first INSERT into the current table
 *    after a resume fails with a duplicate key, the table is imported again
 *    from its start (once per table). Tables without a primary or unique key
 *    can't be checked this way and could get duplicate rows, so callers
 *    should use the checkpoint.
 *
 * Either way a warning says which table was imported again. Restarting
 * needs BlockReader::seek_to(), which SqlImporter calls itself.
 *
 * Queries: the statements of the dump (and the SET statements replayed
 * from it) run as they are written in the backup, only checked and with
 * their table names rewritten as described above. Every statement the
 * importer builds itself (listing, dropping, renaming and fixing tables)
 * is a prepared query: names go in as %i, values as %s and %d (Db with
 * $args).
 */
final class SqlImporter {

	const MAX_WARNINGS = 50;

	/**
	 * Most SET statements remembered for replaying.
	 */
	const MAX_SESSION = 30;

	const IDENTIFIER = '(`(?:[^`]|``)+`|[A-Za-z0-9_$]+)';

	/**
	 * Session variables a dump may set (see check_set()).
	 */
	const SESSION_VARIABLES = array( 'foreign_key_checks', 'unique_checks', 'sql_mode', 'time_zone', 'sql_notes', 'check_constraint_checks', 'sql_require_primary_key', 'character_set_client', 'character_set_results', 'character_set_connection', 'collation_connection' );

	/**
	 * Those of them that take a character set or collation.
	 */
	const CHARSET_VARIABLES = array( 'character_set_client', 'character_set_results', 'character_set_connection', 'collation_connection' );

	/**
	 * Character sets and collations SET may choose (single-byte or UTF-8).
	 */
	const SAFE_CHARSET = '/^(?:default|binary|(?:utf8mb4|utf8mb3|utf8|latin1|ascii)(?:_[a-z0-9_]+)?)$/';

	private Db $db;
	private BlockReader $in;
	private string $old_prefix;
	private string $new_prefix;
	private string $stage = '';
	private int $max_line;
	private string $buffer = '';
	private int $pos       = 0;
	private bool $eof      = false;

	/**
	 * Bytes of the dump the last line took (with its newline).
	 */
	private int $line_bytes = 0;

	/**
	 * Whether an INSERT into the current section's table worked in this slice.
	 */
	private bool $section_inserted = false;

	/**
	 * Names of tables (as in the dump) to leave out.
	 *
	 * @var array<string, int>
	 */
	private array $skip;

	/**
	 * Importer.
	 *
	 * @param Db                   $db      Connection.
	 * @param BlockReader          $in      The dump, positioned at $state['position'] when resuming.
	 * @param array<string, mixed> $options old_prefix and new_prefix (letters, digits and underscores; both
	 *                                      needed to rename), skip_tables (names as in the dump), stage
	 *                                      (prefix of the temporary names, see the class description).
	 * @throws \InvalidArgumentException For invalid prefixes.
	 */
	public function __construct( Db $db, BlockReader $in, array $options ) {
		$this->db         = $db;
		$this->in         = $in;
		$this->old_prefix = (string) ( $options['old_prefix'] ?? '' );
		$this->new_prefix = (string) ( $options['new_prefix'] ?? '' );
		$this->stage      = (string) ( $options['stage'] ?? '' );
		$this->skip       = array_flip( array_map( 'strval', (array) ( $options['skip_tables'] ?? array() ) ) );

		if ( '' !== $this->stage && ! preg_match( '/^[A-Za-z0-9]{2,16}_$/', $this->stage ) ) {
			throw new \InvalidArgumentException( 'The staging prefix may only contain letters and digits, followed by an underscore.' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_]*$/', $this->old_prefix ) || ! preg_match( '/^[A-Za-z0-9_]*$/', $this->new_prefix ) ) {
			throw new \InvalidArgumentException( 'Table prefixes may only contain letters, digits and underscores.' );
		}
		if ( '' === $this->old_prefix || '' === $this->new_prefix ) {
			$this->old_prefix = '';
			$this->new_prefix = '';
		}

		$this->max_line = (int) min( 1073741824, max( 16777216, $db->max_packet() + 1048576 ) );
	}

	/**
	 * Open a dump file, resuming from a state.
	 *
	 * @param Db                   $db       Connection.
	 * @param string               $path     Dump file.
	 * @param string|null          $password Password for encrypted dumps.
	 * @param array<string, mixed> $options  See the constructor.
	 * @param array<string, mixed> $state    State from run(), or [].
	 * @throws FormatException IO, CORRUPT or WRONG_PASSWORD.
	 */
	public static function open( Db $db, string $path, ?string $password, array $options, array $state = array() ): self {
		$position = isset( $state['position'] ) && is_array( $state['position'] ) ? $state['position'] : array();
		return new self( $db, new BlockReader( $path, $password, $position ), $options );
	}

	/**
	 * Import until the deadline or the end (at least one line is always
	 * processed).
	 *
	 * @param array<string, mixed> $state      State from the previous call ([] at first).
	 * @param float                $deadline   microtime( true ) to stop by.
	 * @param callable|null        $checkpoint function( array $state ): void, called once at the start of the
	 *                                         slice, before any statement runs. Save the state it gets
	 *                                         exactly like the state run() returns (see the class
	 *                                         description: crash safety).
	 * @return array<string, mixed> State: done, statements, table (current table, new name), position
	 *                              (BlockReader position), complete, skipped, warnings, session, section,
	 *                              in_slice (false), staged (staged name => final name) and views (final name => CREATE VIEW), both while staging.
	 * @throws FormatException CORRUPT for incomplete or damaged dumps, DATABASE when a statement fails,
	 *                         UNSUPPORTED for statements larger than the server accepts.
	 */
	public function run( array $state, float $deadline, ?callable $checkpoint = null ): array {
		$state = array_merge(
			array(
				'v'          => 1,
				'done'       => false,
				'statements' => 0,
				'table'      => '',
				'position'   => array(),
				'complete'   => false,
				'skipped'    => 0,
				'warnings'   => array(),
				'session'    => array(),
				'section'    => null,
				'restarted'  => '',
				'in_slice'   => false,
				'staged'     => array(),
				'views'      => array(),
			),
			$state
		);
		if ( $state['done'] ) {
			return $state;
		}

		$resumed = (bool) $state['position'];
		if ( $resumed ) {
			$actual = $this->in->position();
			if ( (int) ( $state['position']['o'] ?? -1 ) !== $actual['o'] || (int) ( $state['position']['s'] ?? -1 ) !== $actual['s'] ) {
				throw new \LogicException( 'Create the BlockReader with $state["position"], or use SqlImporter::open().' );
			}
		}

		$saved = DbSession::save( $this->db );
		try {
			return $this->import( $state, $deadline, $checkpoint, $resumed );
		} finally {
			DbSession::restore( $this->db, $saved );
		}
	}

	/**
	 * One slice of run(), with the dump's session settings.
	 *
	 * @param array<string, mixed> $state      State with all its keys.
	 * @param float                $deadline   microtime( true ) to stop by.
	 * @param callable|null        $checkpoint See run().
	 * @param bool                 $resumed    Whether this slice continues a saved state.
	 * @return array<string, mixed> State.
	 * @throws FormatException See run().
	 */
	private function import( array $state, float $deadline, ?callable $checkpoint, bool $resumed ): array {
		foreach ( (array) $state['session'] as $sql ) {
			// SET statements of the backup's SQL dump, checked by classify() when they were read.
			$this->db->execute( (string) $sql );
		}

		if ( $state['in_slice'] ) {
			// The state was saved by a checkpoint and the slice never returned.
			$this->restart( $state, 'The previous step was interrupted before it finished.' );
		}
		$state['in_slice'] = true;
		if ( null !== $checkpoint ) {
			$state['position'] = $this->in->position();
			$checkpoint( $state );
		}

		$pending = '';
		$mark    = null;
		$first   = true;
		while ( true ) {
			if ( ! $first && '' === $pending && microtime( true ) >= $deadline && $this->available() <= $this->in->rewindable() ) {
				break;
			}
			$first = false;

			$line = $this->next_line();
			if ( null === $line ) {
				if ( '' !== $pending ) {
					throw new FormatException( 'The database backup is incomplete: it ends in the middle of a statement.', FormatException::CORRUPT );
				}
				if ( ! $state['complete'] ) {
					throw new FormatException( 'The database backup is incomplete: its end marker is missing. The tables imported so far may be incomplete.', FormatException::CORRUPT );
				}
				$state['done'] = true;
				break;
			}

			if ( '' === $pending ) {
				// Where this line starts in the dump, for restarting a table.
				$unread  = $this->available() + $this->line_bytes;
				$trimmed = trim( $line );
				if ( '' === $trimmed ) {
					continue;
				}
				if ( $state['complete'] ) {
					throw new FormatException( 'The database backup is damaged: there is data after its end marker.', FormatException::CORRUPT );
				}
				if ( 0 === strpos( $trimmed, '--' ) ) {
					$this->comment( $trimmed, $state, $unread );
					continue;
				}
				if ( '#' === $trimmed[0] || ( 0 === strpos( $trimmed, '/*' ) && 0 !== strpos( $trimmed, '/*!' ) && '*/' === substr( $trimmed, -2 ) ) ) {
					continue;
				}
				$mark = $this->mark( $unread );
			}

			$pending .= ( '' === $pending ? '' : "\n" ) . $line;
			if ( strlen( $pending ) > $this->max_line ) {
				throw new FormatException( sprintf( 'A statement in the database backup is larger than this database server accepts (max_allowed_packet is %d MB).', (int) ( $this->db->max_packet() / 1048576 ) ), FormatException::UNSUPPORTED );
			}

			$statement = rtrim( $pending );
			if ( ';' !== substr( $statement, -1 ) ) {
				continue;
			}
			$pending = '';
			if ( ! $this->statement( rtrim( substr( $statement, 0, -1 ) ), $state, $mark, $resumed ) ) {
				// Rows of this table were already imported by a slice that never returned: import it again (once).
				$state['restarted'] = (string) $state['section']['table'];
				$this->restart( $state, sprintf( 'Some rows of the table %s had already been imported by an interrupted step.', $state['section']['table'] ) );
			}
		}

		$state['in_slice'] = false;
		$state['position'] = $this->in->position( $state['done'] ? 0 : $this->available() );
		return $state;
	}

	/**
	 * Rename prefixed keys after importing with a new table prefix: the
	 * {old}user_roles option (also {old}{N}_user_roles of multisite subsites)
	 * and usermeta keys starting with {old} ({old}capabilities, ...). Run it
	 * once, after the import.
	 *
	 * @param Db     $db         Connection.
	 * @param string $old_prefix Prefix in the dump.
	 * @param string $new_prefix New prefix.
	 * @param string $stage      Staging prefix the tables were imported with ('' for none).
	 * @throws \InvalidArgumentException For invalid prefixes.
	 * @throws FormatException DATABASE.
	 */
	public static function fix_prefix_keys( Db $db, string $old_prefix, string $new_prefix, string $stage = '' ): void {
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $old_prefix ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $new_prefix ) || ! preg_match( '/^[A-Za-z0-9_]*$/', $stage ) ) {
			throw new \InvalidArgumentException( 'Table prefixes may only contain letters, digits and underscores.' );
		}
		if ( $old_prefix === $new_prefix ) {
			return;
		}

		$tables = array();
		$start  = $stage . $new_prefix;
		$fold   = self::ignores_case( $db );
		foreach ( $db->rows( 'SHOW TABLES LIKE %s', array( self::like_prefix( $start ) ) ) as $row ) {
			$name     = (string) reset( $row );
			$tables[] = $fold && 0 === stripos( $name, $start ) ? $start . substr( $name, strlen( $start ) ) : $name;
		}

		foreach ( $tables as $table ) {
			if ( ! preg_match( '/^' . preg_quote( $stage . $new_prefix, '/' ) . '(\d+_)?options$/', $table, $match ) ) {
				continue;
			}
			$site    = $match[1] ?? '';
			$old_key = $old_prefix . $site . 'user_roles';
			$new_key = $new_prefix . $site . 'user_roles';
			if ( null !== $db->value( 'SELECT option_name FROM %i WHERE option_name = %s', array( $table, $old_key ) ) ) {
				$db->execute( 'DELETE FROM %i WHERE option_name = %s', array( $table, $new_key ) );
				$db->execute( 'UPDATE %i SET option_name = %s WHERE option_name = %s', array( $table, $new_key, $old_key ) );
			}
		}

		if ( in_array( $stage . $new_prefix . 'usermeta', $tables, true ) ) {
			$length = strlen( $old_prefix );
			$sql    = 'UPDATE %i SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE CAST(LEFT(meta_key, %d) AS BINARY) = CAST(%s AS BINARY)';
			$args   = array( $stage . $new_prefix . 'usermeta', $new_prefix, $length + 1, $length, $old_prefix );
			if ( 0 === strpos( $new_prefix, $old_prefix ) ) {
				// Don't rename keys twice when the new prefix extends the old one.
				$sql   .= ' AND CAST(LEFT(meta_key, %d) AS BINARY) <> CAST(%s AS BINARY)';
				$args[] = strlen( $new_prefix );
				$args[] = $new_prefix;
			}
			$db->execute( $sql, $args );
		}
	}

	/**
	 * LIKE pattern for names that start with a prefix.
	 *
	 * @param string $prefix Prefix.
	 */
	private static function like_prefix( string $prefix ): string {
		return addcslashes( $prefix, '_%\\' ) . '%';
	}

	/**
	 * Comma-separated %i placeholders.
	 *
	 * @param int $count How many.
	 */
	private static function identifiers( int $count ): string {
		return implode( ', ', array_fill( 0, $count, '%i' ) );
	}

	/**
	 * Temporary name of a table while it is staged: stage + final name, or,
	 * when that is longer than MySQL allows (64 characters), stage + "h" + a
	 * hash of the final name.
	 *
	 * @param string $stage Staging prefix.
	 * @param string $name  Final name.
	 */
	public static function staged_name( string $stage, string $name ): string {
		$staged = $stage . $name;
		return strlen( $staged ) <= 64 ? $staged : $stage . 'h' . substr( hash( 'sha256', $name ), 0, 32 );
	}

	/**
	 * Drop every table and view whose name starts with a staging prefix
	 * (leftovers of an earlier attempt).
	 *
	 * @param Db     $db    Connection.
	 * @param string $stage Staging prefix (letters and digits, then an underscore).
	 * @return int Tables and views dropped.
	 * @throws \InvalidArgumentException For an invalid prefix.
	 * @throws FormatException DATABASE.
	 */
	public static function drop_staged( Db $db, string $stage ): int {
		if ( ! preg_match( '/^[A-Za-z0-9]{2,16}_$/', $stage ) ) {
			throw new \InvalidArgumentException( 'The staging prefix may only contain letters and digits, followed by an underscore.' );
		}
		$tables = array();
		$views  = array();
		foreach ( $db->rows( 'SHOW FULL TABLES LIKE %s', array( self::like_prefix( $stage ) ) ) as $row ) {
			$values = array_values( $row );
			$name   = (string) ( $values[0] ?? '' );
			if ( 0 !== strpos( $name, $stage ) ) {
				continue;
			}
			if ( 'VIEW' === strtoupper( (string) ( $values[1] ?? '' ) ) ) {
				$views[] = $name;
			} else {
				$tables[] = $name;
			}
		}
		if ( $views ) {
			$db->execute( 'DROP VIEW IF EXISTS ' . self::identifiers( count( $views ) ), $views );
		}
		if ( $tables ) {
			$db->execute( 'SET foreign_key_checks = 0' );
			$db->execute( 'DROP TABLE IF EXISTS ' . self::identifiers( count( $tables ) ), $tables );
		}
		return count( $tables ) + count( $views );
	}

	/**
	 * Whether this server ignores the case of table names (Windows and macOS
	 * servers, some hosts). It may then list a table as "wp_foo" that was
	 * created as "wp_Foo".
	 *
	 * @param Db $db Connection.
	 */
	public static function ignores_case( Db $db ): bool {
		try {
			return (int) $db->value( 'SELECT @@lower_case_table_names' ) > 0;
		} catch ( FormatException $e ) {
			return false;
		}
	}

	/**
	 * Replace the live tables with the staged ones in one statement
	 * (RENAME TABLE is atomic), drop the replaced tables, then create the
	 * collected views. Calling it again after the tables were replaced only
	 * creates the views again.
	 *
	 * @param Db                    $db     Connection.
	 * @param array<string, string> $staged Staged name => final name (the import's state "staged").
	 * @param string[]              $views  CREATE VIEW statements with final names (the state's "views").
	 * @param string                $old    Prefix for the replaced tables until they are dropped.
	 * @return string[] Warnings (views that couldn't be created).
	 * @throws \InvalidArgumentException For an invalid prefix.
	 * @throws FormatException DATABASE when the tables can't be renamed, or some of the staged ones are
	 *                         missing (nothing is replaced then).
	 */
	public static function swap( Db $db, array $staged, array $views, string $old ): array {
		if ( ! preg_match( '/^[A-Za-z0-9]{2,16}_$/', $old ) ) {
			throw new \InvalidArgumentException( 'The prefix may only contain letters and digits, followed by an underscore.' );
		}
		self::drop_staged( $db, $old );

		$fold  = self::ignores_case( $db );
		$kinds = array();
		foreach ( $db->rows( 'SHOW FULL TABLES' ) as $row ) {
			$values         = array_values( $row );
			$name           = $fold ? strtolower( (string) $values[0] ) : (string) $values[0];
			$kinds[ $name ] = 'VIEW' === strtoupper( (string) ( $values[1] ?? '' ) ) ? 'view' : 'table';
		}

		$pairs   = array();
		$dropped = array();
		$replace = array();
		$missing = array();
		$lost    = array();
		$seen    = array();
		foreach ( $staged as $temporary => $final ) {
			$temporary = (string) $temporary;
			$final     = (string) $final;
			$key       = $fold ? strtolower( $temporary ) : $temporary;
			$kind      = $kinds[ $fold ? strtolower( $final ) : $final ] ?? '';
			if ( '' === $final || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			if ( 'table' !== ( $kinds[ $key ] ?? '' ) ) {
				$missing[] = $final;
				if ( '' === $kind ) {
					$lost[] = $final;
				}
				continue;
			}
			if ( 'view' === $kind ) {
				$replace[] = $final;
			} elseif ( 'table' === $kind ) {
				$moved     = self::staged_name( $old, $final );
				$pairs[]   = array( $final, $moved );
				$dropped[] = $moved;
			}
			$pairs[] = array( $temporary, $final );
		}
		// The rename moves all tables or none: a mix means that staged tables
		// disappeared, and replacing the rest would leave half of each site.
		if ( $missing && $pairs ) {
			throw new FormatException( sprintf( 'The imported table %s disappeared before the tables could be replaced. The site still has its current database. Start the restore again.', $missing[0] ), FormatException::DATABASE );
		}
		$warnings = array();
		foreach ( $lost as $final ) {
			$warnings[] = sprintf( 'The table %s wasn\'t restored: its imported copy is missing.', $final );
		}
		if ( $replace ) {
			$db->execute( 'DROP VIEW IF EXISTS ' . self::identifiers( count( $replace ) ), $replace );
		}
		if ( $pairs ) {
			$db->execute( 'RENAME TABLE ' . implode( ', ', array_fill( 0, count( $pairs ), '%i TO %i' ) ), array_merge( ...$pairs ) );
		}
		try {
			if ( $dropped ) {
				$db->execute( 'SET foreign_key_checks = 0' );
				$db->execute( 'DROP TABLE IF EXISTS ' . self::identifiers( count( $dropped ) ), $dropped );
			}
		} catch ( FormatException $e ) {
			$warnings[] = 'The replaced tables couldn\'t all be deleted: ' . $e->getMessage();
		}
		foreach ( $views as $sql ) {
			try {
				// A CREATE VIEW statement of the backup's SQL dump (see classify()).
				$db->execute( (string) $sql );
			} catch ( FormatException $e ) {
				$warnings[] = 'A view couldn\'t be created: ' . $e->getMessage();
			}
		}
		return $warnings;
	}

	/**
	 * Handle a comment line.
	 *
	 * @param string               $line   Trimmed line.
	 * @param array<string, mixed> $state  State (updated).
	 * @param int                  $unread Bytes from the start of the line to the reader's position.
	 */
	private function comment( string $line, array &$state, int $unread ): void {
		if ( Dumper::FOOTER === $line ) {
			$state['complete'] = true;
		} elseif ( preg_match( '/^-- (table|view): (.+)$/', $line, $match ) ) {
			$name           = trim( $match[2] );
			$state['table'] = $this->rename( $name );
			$this->start_section( $state, $match[1], $name, $this->mark( $unread ) );
		}
	}

	/**
	 * Remember where a table (or the views) start in the dump.
	 *
	 * @param array<string, mixed> $state     State (updated).
	 * @param string               $kind      table or view.
	 * @param string               $dump_name Name in the dump.
	 * @param array|null           $mark      Position of the section's first line, or null when it can't be
	 *                                        rewound to (the earlier section start is kept; restarting there
	 *                                        is still correct, only slower).
	 */
	private function start_section( array &$state, string $kind, string $dump_name, ?array $mark ): void {
		$this->section_inserted = false;
		if ( null === $mark ) {
			return;
		}
		$table = 'table' === $kind ? $this->target( $this->rename( $dump_name ) ) : $this->rename( $dump_name );
		if ( $state['restarted'] !== $table ) {
			$state['restarted'] = '';
		}
		$state['section'] = array(
			'position'   => $mark,
			'kind'       => 'table' === $kind ? 'table' : 'view',
			'table'      => $table,
			'final'      => $this->rename( $dump_name ),
			'dump'       => $dump_name,
			'statements' => (int) $state['statements'],
		);
	}

	/**
	 * Go back to the start of the current section after an interrupted slice:
	 * drop its table (unless skipped) so it is imported again from the start.
	 * Without a section, only idempotent statements (SET, comments) ran before
	 * the saved position, so the import simply continues there.
	 *
	 * @param array<string, mixed> $state  State (updated).
	 * @param string               $reason Why (for the warning).
	 * @throws FormatException CORRUPT for an invalid saved section, DATABASE when the table can't be dropped.
	 */
	private function restart( array &$state, string $reason ): void {
		$section = $state['section'];
		if ( ! is_array( $section ) || ! is_array( $section['position'] ?? null ) ) {
			return;
		}

		$this->in->seek_to( $section['position'] );
		$this->buffer           = '';
		$this->pos              = 0;
		$this->eof              = false;
		$this->line_bytes       = 0;
		$this->section_inserted = false;

		$table               = (string) ( $section['table'] ?? '' );
		$state['statements'] = (int) ( $section['statements'] ?? 0 );
		$state['complete']   = false;
		$state['table']      = (string) ( $section['final'] ?? $table );

		if ( 'table' === ( $section['kind'] ?? '' ) && '' !== $table && ! isset( $this->skip[ (string) ( $section['dump'] ?? '' ) ] ) ) {
			$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $table ) );
			$this->warn( $state, sprintf( '%1$s The table %2$s is imported again from its start.', $reason, $table ) );
		} else {
			$this->warn( $state, $reason . ' The import continues from the views.' );
		}
	}

	/**
	 * Position of the dump where a line started, when the reader can go
	 * back there.
	 *
	 * @param int $unread Bytes from the start of the line to the reader's position.
	 * @return array<string, mixed>|null
	 */
	private function mark( int $unread ): ?array {
		return $unread <= $this->in->rewindable() ? $this->in->position( $unread ) : null;
	}

	/**
	 * Execute (or skip) one statement.
	 *
	 * @param string                    $sql     Statement without the trailing semicolon.
	 * @param array<string, mixed>      $state   State (updated).
	 * @param array<string, mixed>|null $mark    Position where the statement starts.
	 * @param bool                      $resumed Whether this slice continues a saved state.
	 * @return bool False when the table must be imported again (rows of an interrupted slice).
	 * @throws FormatException DATABASE.
	 */
	private function statement( string $sql, array &$state, ?array $mark, bool $resumed ): bool {
		$plan = $this->classify( $sql );

		if ( 'skip' === $plan['action'] ) {
			++$state['skipped'];
			if ( '' !== $plan['reason'] ) {
				$this->warn( $state, $plan['reason'] );
			}
			return true;
		}
		if ( 'ignore' === $plan['action'] ) {
			return true;
		}
		if ( '' !== $plan['table'] ) {
			$state['table'] = '' !== $plan['final'] ? $plan['final'] : $plan['table'];
		}
		if ( 'defer' === $plan['action'] ) {
			// Staging: the view is created after the swap, over the final tables.
			$views                   = (array) $state['views'];
			$views[ $plan['final'] ] = $plan['sql'];
			$state['views']          = $views;
			++$state['statements'];
			return true;
		}
		if ( '' !== $this->stage && 'create' === $plan['kind'] ) {
			$staged                   = (array) $state['staged'];
			$staged[ $plan['table'] ] = $plan['final'];
			$state['staged']          = $staged;
		}

		// Dumps without "-- table:" comments: a table starts at its DROP or CREATE.
		$section = $state['section'];
		if ( ( 'drop' === $plan['kind'] || 'create' === $plan['kind'] ) && ( ! is_array( $section ) || 'table' !== ( $section['kind'] ?? '' ) || ( $section['table'] ?? '' ) !== $plan['table'] ) ) {
			$this->start_section( $state, 'table', $plan['dump'], $mark );
		}

		try {
			// A statement of the backup's SQL dump, run as written there (classify() checked it and
			// renamed its tables): the restore's own data, which can't be split into placeholders.
			$this->db->execute( $plan['sql'] );
		} catch ( FormatException $e ) {
			if ( 'view' === $plan['kind'] ) {
				++$state['skipped'];
				$this->warn( $state, sprintf( 'The view %1$s couldn\'t be created: %2$s', $plan['table'], $e->getMessage() ) );
				return true;
			}
			$section = $state['section'];
			if ( 'insert' === $plan['kind'] && $resumed && ! $this->section_inserted && preg_match( '/\b1062\b|Duplicate entry/i', $e->getMessage() )
				&& is_array( $section ) && 'table' === ( $section['kind'] ?? '' ) && ( $section['table'] ?? '' ) === $plan['table'] && $state['restarted'] !== $plan['table'] ) {
				return false;
			}
			if ( 'create' !== $plan['kind'] || ! $this->retry_create( $plan, $e, $state ) ) {
				throw new FormatException( sprintf( 'Importing the database failed (%1$s): %2$s', $plan['describe'], $e->getMessage() ), FormatException::DATABASE );
			}
		}
		++$state['statements'];

		if ( 'insert' === $plan['kind'] ) {
			$this->section_inserted = true;
		} elseif ( 'set' === $plan['kind'] && strlen( $plan['sql'] ) <= 1024 ) {
			$session   = array_values( array_diff( (array) $state['session'], array( $plan['sql'] ) ) );
			$session[] = $plan['sql'];
			// Keep the latest ones.
			$state['session'] = array_slice( $session, -self::MAX_SESSION );
		}
		return true;
	}

	/**
	 * Retry a CREATE TABLE that failed because of a collation or character
	 * set this server doesn't know (MySQL 8 and MariaDB 11 dumps on older
	 * servers).
	 *
	 * @param array<string, string> $plan  Plan.
	 * @param FormatException       $error Original error.
	 * @param array<string, mixed>  $state State (updated).
	 * @return bool Whether the retry worked.
	 */
	private function retry_create( array $plan, FormatException $error, array &$state ): bool {
		if ( ! preg_match( '/collation|character set/i', $error->getMessage() ) ) {
			return false;
		}
		$fixed = (string) preg_replace( '/\b(utf8mb4|utf8mb3|utf8)_(?:0900|uca1400)_\w+/i', '$1_unicode_520_ci', $plan['sql'] );
		$fixed = (string) preg_replace( '/\butf8mb3\b/i', 'utf8', $fixed );
		if ( $fixed === $plan['sql'] ) {
			return false;
		}
		try {
			$this->db->execute( $fixed ); // The dump's CREATE TABLE statement with another collation.
		} catch ( FormatException $e ) {
			return false;
		}
		$this->warn( $state, sprintf( 'The table %s uses a collation this database server doesn\'t know. It was created with a compatible one (utf8mb4_unicode_520_ci).', $plan['table'] ) );
		return true;
	}

	/**
	 * Decide what to do with a statement and rewrite table names.
	 *
	 * @param string $sql Statement.
	 * @return array{action: string, kind: string, sql: string, table: string, dump: string, final: string, reason: string, describe: string}
	 *               action: run, skip (counted), ignore or defer (a view while staging); kind: set, drop, dropv,
	 *               create, insert, alter or view; table: the name it is created under (staged while
	 *               staging); final: the name it ends up with; dump: name in the dump.
	 */
	private function classify( string $sql ): array {
		$plan = array(
			'action'   => 'skip',
			'kind'     => '',
			'sql'      => $sql,
			'table'    => '',
			'dump'     => '',
			'final'    => '',
			'reason'   => '',
			'describe' => '',
		);

		$version = null;
		$body    = $sql;
		if ( preg_match( '#^/\*!(\d*)\s*(.*?)\s*\*/$#s', $sql, $match ) ) {
			$version = $match[1];
			$body    = $match[2];
		}
		$head = strtoupper( (string) preg_replace( '/\s+/', ' ', substr( $body, 0, 60 ) ) );

		if ( preg_match( '/^(?:LOCK TABLES?|UNLOCK TABLES?|START TRANSACTION|BEGIN|COMMIT|ROLLBACK|SET AUTOCOMMIT\b|SET @@AUTOCOMMIT\b)/', $head ) ) {
			$plan['action'] = 'ignore';
			return $plan;
		}

		if ( 0 === strpos( $head, 'SET ' ) ) {
			list( $plan['action'], $plan['reason'], $parts ) = self::check_set( $body );
			if ( 'resolve' === $plan['action'] ) {
				$plan = $this->resolve_set( $plan, $parts );
			}
			$plan['kind']     = 'set';
			$plan['describe'] = 'SET';
			return $plan;
		}

		// Each pattern matches the statement head up to the leading table name.
		$patterns = array(
			'drop'   => '/^(DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?)' . self::IDENTIFIER . '/i',
			'dropv'  => '/^(DROP\s+VIEW\s+(?:IF\s+EXISTS\s+)?)' . self::IDENTIFIER . '/i',
			'create' => '/^(CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?)' . self::IDENTIFIER . '/i',
			'insert' => '/^((?:INSERT|REPLACE)\s+(?:LOW_PRIORITY\s+|DELAYED\s+|HIGH_PRIORITY\s+)?(?:IGNORE\s+)?INTO\s+)' . self::IDENTIFIER . '/i',
			'alter'  => '/^(ALTER\s+TABLE\s+)' . self::IDENTIFIER . '/i',
			'view'   => '/^CREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*(?:`[^`]*`|\'[^\']*\'|[^\s@]+)(?:@(?:`[^`]*`|\'[^\']*\'|\S+))?\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?(VIEW\s+)' . self::IDENTIFIER . '/i',
		);

		foreach ( $patterns as $kind => $pattern ) {
			if ( ! preg_match( $pattern, $body, $match ) ) {
				continue;
			}

			$name = self::unquote( $match[2] );
			$rest = (string) substr( $body, strlen( $match[0] ) );
			if ( '.' === substr( ltrim( $rest ), 0, 1 ) ) {
				$plan['reason'] = 'Skipped a statement that refers to another database.';
				return $plan;
			}
			$shapes = array(
				'drop'   => '/^\s*$/',
				'dropv'  => '/^\s*$/',
				// Column definitions, not CREATE TABLE ... SELECT or LIKE.
				'create' => '/^\s*\(/',
				// A plain list of values, not INSERT ... SELECT or SET.
				'insert' => '/^\s*(?:\((?:`(?:[^`]|``)*`|[^`()])*\)\s*)?VALUES?\s*\(/i',
				// Only what mysqldump writes.
				'alter'  => '/^\s*(?:DISABLE|ENABLE)\s+KEYS\s*$/i',
				'view'   => '/^\s*(?:\((?:`(?:[^`]|``)*`|[^`()])*\)\s*)?AS\s/i',
			);
			if ( ! preg_match( $shapes[ $kind ], $rest ) ) {
				$plan['reason'] = sprintf( 'Skipped an unusual statement for the table %s.', $name );
				return $plan;
			}
			if ( isset( $this->skip[ $name ] ) ) {
				return $plan;
			}
			if ( 'dropv' === $kind && '' !== $this->stage ) {
				// Staging: views are replaced after the swap.
				$plan['action'] = 'ignore';
				return $plan;
			}

			$final    = $this->rename( $name );
			$new_name = 'view' === $kind ? $final : $this->target( $final );
			if ( 'create' === $kind ) {
				$rest = (string) preg_replace_callback(
					'/\b(REFERENCES|CONSTRAINT)(\s+)' . self::IDENTIFIER . '/i',
					function ( $found ) {
						$name = $this->rename( self::unquote( $found[3] ) );
						$name = 'REFERENCES' === strtoupper( $found[1] ) ? $this->target( $name ) : $this->constraint( $name );
						return $found[1] . $found[2] . Dumper::quote( $name );
					},
					$rest
				);
			} elseif ( 'view' === $kind ) {
				$rest = (string) preg_replace_callback(
					'/`((?:[^`]|``)+)`/',
					function ( $found ) {
						return Dumper::quote( $this->rename( str_replace( '``', '`', $found[1] ) ) );
					},
					$rest
				);
			}

			$rebuilt = ( 'view' === $kind ? 'CREATE OR REPLACE VIEW ' : $match[1] ) . Dumper::quote( $new_name ) . $rest;
			if ( null !== $version ) {
				$rebuilt = '/*!' . $version . ' ' . $rebuilt . ' */';
			}

			$plan['action']   = 'view' === $kind && '' !== $this->stage ? 'defer' : 'run';
			$plan['kind']     = $kind;
			$plan['sql']      = $rebuilt;
			$plan['table']    = $new_name;
			$plan['final']    = $final;
			$plan['dump']     = $name;
			$plan['describe'] = strtoupper( (string) preg_replace( '/\s+/', ' ', trim( 'view' === $kind ? 'CREATE VIEW' : $match[1] ) ) ) . ' ' . Dumper::quote( $new_name );
			return $plan;
		}

		$plan['reason'] = sprintf( 'Skipped an unsupported statement (%s ...).', (string) preg_replace( '/[^A-Z0-9_ @.=]/', '', substr( $head, 0, 30 ) ) );
		return $plan;
	}

	/**
	 * What to do with a SET statement. Only what dumps write runs: SET NAMES
	 * (or CHARACTER SET) with a character set from SAFE_CHARSET, and
	 * assignments of a literal or a variable to user variables (@name) and to
	 * the session variables in SESSION_VARIABLES. Anything else (SET STATEMENT
	 * ... FOR, functions, subqueries, server-wide variables) is skipped.
	 *
	 * The character set variables take literal names from SAFE_CHARSET, or a
	 * variable (character_set_client = @saved_cs_client, which mysqldump
	 * writes after each CREATE TABLE): then the action is "resolve", and
	 * resolve_set() runs it with the variable's value if that is safe too.
	 *
	 * @param string $body Statement without its version comment.
	 * @return array{0: string, 1: string, 2: array<int, array<string, string>>} Action (run, resolve or skip),
	 *         the reason for skipping, and the assignments: {sql} as written, or {name, variable} to resolve.
	 */
	private static function check_set( string $body ): array {
		$literal  = '\x27(?:[^\x27\\\\]|\\\\.|\x27\x27)*\x27|\x22(?:[^\x22\\\\]|\\\\.|\x22\x22)*\x22|-?\d+(?:\.\d+)?|[A-Za-z0-9_]+';
		$variable = '@[A-Za-z0-9_.$]+|@@(?:SESSION\.|LOCAL\.)?[A-Za-z0-9_]+';
		$unusual  = array( 'skip', 'Skipped an unusual SET statement.', array() );
		$charset  = array( 'skip', 'Skipped a SET statement with a character set this restore doesn\'t use.', array() );
		$parts    = array();
		$resolve  = false;
		$rest     = (string) substr( ltrim( $body ), 3 );
		while ( true ) {
			$rest = ltrim( $rest );
			if ( preg_match( '/^(?:NAMES|CHARACTER\s+SET|CHARSET)\s+(' . $literal . ')(?:\s+COLLATE\s+(' . $literal . '))?/i', $rest, $match ) ) {
				if ( ! self::safe_charset( $match[1] ) || ( isset( $match[2] ) && ! self::safe_charset( $match[2] ) ) ) {
					return $charset;
				}
				$parts[] = array( 'sql' => $match[0] );
			} elseif ( preg_match( '/^(@[A-Za-z0-9_.$]+|(?:(?:SESSION|LOCAL)\s+|@@(?:SESSION\.|LOCAL\.)?)?([A-Za-z_]+))\s*:?=\s*(' . $variable . '|' . $literal . ')/i', $rest, $match ) ) {
				$name = strtolower( $match[2] ?? '' );
				if ( '' !== $name && ! in_array( $name, self::SESSION_VARIABLES, true ) ) {
					return array( 'skip', 'Skipped a statement that changes server-wide settings.', array() );
				}
				if ( '' === $name || ! in_array( $name, self::CHARSET_VARIABLES, true ) ) {
					$parts[] = array( 'sql' => $match[0] ); // A user variable or another session variable.
				} elseif ( '@' === $match[3][0] ) {
					$parts[] = array(
						'name'     => $name,
						'variable' => $match[3],
					);
					$resolve = true;
				} elseif ( self::safe_charset( $match[3] ) ) {
					$parts[] = array( 'sql' => $match[0] );
				} else {
					return $charset;
				}
			} else {
				return $unusual;
			}

			$rest = ltrim( (string) substr( $rest, strlen( $match[0] ) ) );
			if ( '' === $rest ) {
				break;
			}
			if ( ',' !== $rest[0] ) {
				return $unusual;
			}
			$rest = substr( $rest, 1 );
		}

		return array( $resolve ? 'resolve' : 'run', '', $parts );
	}

	/**
	 * Turn a SET statement that takes a character set from a variable into
	 * one with the variable's value, which must be a safe character set too
	 * (a dump could have put "gbk" into the variable). A variable without a
	 * value is left out: the connection keeps its character set.
	 *
	 * @param array<string, string>             $plan  Plan of the statement.
	 * @param array<int, array<string, string>> $parts Assignments from check_set().
	 * @return array<string, string> The plan: run with the rewritten statement, ignore or skip.
	 */
	private function resolve_set( array $plan, array $parts ): array {
		$assignments = array();
		foreach ( $parts as $part ) {
			if ( isset( $part['sql'] ) ) {
				$assignments[] = $part['sql'];
				continue;
			}
			// The variable the dump's SET statement names: only @name or @@name (check_set()), which
			// can't be a placeholder (%i would make it a column).
			if ( ! preg_match( '/^@@?[A-Za-z0-9_.$]+$/', $part['variable'] ) ) {
				continue;
			}
			$value = $this->db->value( 'SELECT ' . $part['variable'] );
			if ( null === $value ) {
				continue;
			}
			if ( ! self::safe_charset( $value ) ) {
				$plan['action'] = 'skip';
				$plan['reason'] = 'Skipped a SET statement with a character set this restore doesn\'t use.';
				return $plan;
			}
			$assignments[] = $part['name'] . " = '" . strtolower( $value ) . "'";
		}
		if ( ! $assignments ) {
			$plan['action'] = 'ignore';
			return $plan;
		}
		$plan['action'] = 'run';
		$plan['sql']    = 'SET ' . implode( ', ', $assignments );
		return $plan;
	}

	/**
	 * Whether a character set or collation name (maybe quoted) is one whose
	 * bytes can't hide a quote or backslash from the escaping of later queries.
	 *
	 * @param string $name Name.
	 */
	private static function safe_charset( string $name ): bool {
		return (bool) preg_match( self::SAFE_CHARSET, strtolower( trim( $name, '\'"' ) ) );
	}

	/**
	 * Name a table is created under: its staged name while staging.
	 *
	 * @param string $name Final name.
	 */
	private function target( string $name ): string {
		return '' === $this->stage ? $name : self::staged_name( $this->stage, $name );
	}

	/**
	 * Name of a constraint while staging: constraint names must be unique in
	 * the database, so the stage prefix is added, or removed when the name
	 * already has it (a site restored before). Names alternate between the
	 * two forms instead of growing.
	 *
	 * @param string $name Constraint name.
	 */
	private function constraint( string $name ): string {
		if ( '' === $this->stage ) {
			return $name;
		}
		if ( 0 === strpos( $name, $this->stage ) && strlen( $name ) > strlen( $this->stage ) ) {
			return (string) substr( $name, strlen( $this->stage ) );
		}
		return self::staged_name( $this->stage, $name );
	}

	/**
	 * Apply the prefix change to a table name.
	 *
	 * @param string $name Name in the dump.
	 */
	private function rename( string $name ): string {
		if ( '' === $this->old_prefix || $this->old_prefix === $this->new_prefix || 0 !== strpos( $name, $this->old_prefix ) ) {
			return $name;
		}
		return $this->new_prefix . substr( $name, strlen( $this->old_prefix ) );
	}

	/**
	 * Name from a quoted or bare identifier.
	 *
	 * @param string $identifier Identifier.
	 */
	private static function unquote( string $identifier ): string {
		if ( '`' === substr( $identifier, 0, 1 ) ) {
			return str_replace( '``', '`', substr( $identifier, 1, -1 ) );
		}
		return $identifier;
	}

	/**
	 * The next line (without its newline), or null at the end.
	 *
	 * @throws FormatException CORRUPT or UNSUPPORTED.
	 */
	private function next_line(): ?string {
		while ( true ) {
			$newline = strpos( $this->buffer, "\n", $this->pos );
			if ( false !== $newline ) {
				$line             = substr( $this->buffer, $this->pos, $newline - $this->pos );
				$this->line_bytes = $newline + 1 - $this->pos;
				$this->pos        = $newline + 1;
				return $line;
			}
			if ( $this->available() > $this->max_line ) {
				throw new FormatException( sprintf( 'A statement in the database backup is larger than this database server accepts (max_allowed_packet is %d MB).', (int) ( $this->db->max_packet() / 1048576 ) ), FormatException::UNSUPPORTED );
			}
			if ( $this->eof ) {
				if ( 0 === $this->available() ) {
					return null;
				}
				$line             = substr( $this->buffer, $this->pos );
				$this->line_bytes = strlen( $line );
				$this->pos        = strlen( $this->buffer );
				return $line;
			}

			$chunk = $this->in->next();
			if ( null === $chunk ) {
				$this->eof = true;
				continue;
			}
			if ( $this->pos > 0 ) {
				$this->buffer = (string) substr( $this->buffer, $this->pos );
				$this->pos    = 0;
			}
			$this->buffer .= $chunk;
		}
	}

	/**
	 * Unread buffered bytes.
	 */
	private function available(): int {
		return strlen( $this->buffer ) - $this->pos;
	}

	/**
	 * Record a warning in the state.
	 *
	 * @param array<string, mixed> $state   State (updated).
	 * @param string               $message Message.
	 */
	private function warn( array &$state, string $message ): void {
		if ( count( (array) $state['warnings'] ) < self::MAX_WARNINGS ) {
			$state['warnings'][] = $message;
		}
	}
}
