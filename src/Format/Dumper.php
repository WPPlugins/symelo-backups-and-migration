<?php
/**
 * Dumps database tables to a gzipped SQL file across many requests.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.

/**
 * Writes the database dump format (one statement per line):
 *
 *     -- symelo-backup sql 1
 *     -- prefix: wp_
 *     SET NAMES utf8mb4;
 *     SET foreign_key_checks = 0;
 *     SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';
 *     SET time_zone = '+00:00';
 *     -- table: wp_posts
 *     DROP TABLE IF EXISTS `wp_posts`;
 *     CREATE TABLE `wp_posts` (...);
 *     INSERT INTO `wp_posts` (`ID`,...) VALUES (1,'Hello',...),(2,...);
 *     -- view: wp_some_view
 *     CREATE OR REPLACE VIEW `wp_some_view` AS select ...;
 *     -- symelo:complete
 *
 * - Values: NULL; binary, blob, bit and geometry columns as 0x... hex (''
 *   when empty; BIT is read with HEX() on the server because mysqlnd returns
 *   it as decimal text); numbers unquoted; everything else quoted with
 *   Db::escape() (newlines are escaped, so a value never spans lines).
 * - SHOW CREATE output is flattened to one line (newlines inside quoted
 *   strings become \n escapes).
 * - INSERT statements stay below min( 1 MB, max_allowed_packet / 2 ); a single
 *   row bigger than that gets an INSERT of its own.
 * - TIMESTAMP values are read and written in UTC, so a server in another time
 *   zone (or a daylight saving change) doesn't shift them. Dumps made before
 *   1.0.16 have no time_zone line; their values are in the old server's zone.
 * - sql_mode is empty while reading, so a mode of the site (ANSI_QUOTES,
 *   PAD_CHAR_TO_FULL_LENGTH, ...) can't change the output.
 * - Rows are read in chunks sized by their average length: keyset pagination
 *   on the primary key, or on a unique key without NULLs (all its columns),
 *   when the values can be compared exactly (KEY_TYPES), so rows added or
 *   deleted meanwhile never shift the others. Otherwise LIMIT/OFFSET, ordered
 *   by the primary key when there is one.
 * - Generated columns are left out (the server recomputes them).
 * - Views come after all tables, without DEFINER, ALGORITHM or SQL SECURITY,
 *   and without the database name, ordered so views that use other views
 *   come later. Triggers, routines and events are not dumped; a warning names
 *   the tables with triggers.
 * - Blocks always end at a line boundary.
 *
 * The dump's text is written here, with identifiers quoted by quote() and
 * values escaped by Db::escape(); nothing of it runs while backing up. The
 * queries that read the tables are prepared: names go in as %i, key values
 * and limits as %s and %d placeholders (Db with $args).
 *
 * Crash safety: run() writes its output only in whole blocks and returns
 * the BlockWriter state with its own. When a slice dies before that state is
 * saved, BlockWriter::resume() cuts the file back to the saved size and the
 * dump continues from the saved key, so nothing is lost or written twice.
 */
final class Dumper {

	const HEADER = '-- symelo-backup sql 1';
	const FOOTER = '-- symelo:complete';

	/**
	 * Tables whose name contains this are temporary self-test tables and
	 * are never backed up.
	 */
	const SELFTEST_MARK = 'symelo_selftest';

	/**
	 * Uncompressed bytes collected before a block is written.
	 */
	const BUFFER = 4194304;

	/**
	 * Option names (site option names on multisite) under which WordPress
	 * keeps the authentication keys and salts it generates when wp-config.php
	 * doesn't define them (wp_salt(); secret_key for any other scheme).
	 * Backups leave these rows out.
	 */
	const SALT_NAMES = array( 'auth_key', 'auth_salt', 'secure_auth_key', 'secure_auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secret_key' );

	/**
	 * Target bytes of row data per SELECT.
	 */
	const CHUNK_BYTES = 4194304;

	const MIN_ROWS     = 10;
	const MAX_ROWS     = 5000;
	const DEFAULT_ROWS = 1000;
	const MAX_WARNINGS = 50;

	/**
	 * Binary and geometry columns, read as raw bytes and written as 0x hex.
	 */
	const HEX_TYPES = '/^(?:binary|varbinary|tinyblob|blob|mediumblob|longblob|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection|geomcollection)\b/i';

	/**
	 * BIT columns are read as HEX() on the server, because PHP's mysqlnd
	 * driver returns them as decimal text ("165") while libmysqlclient
	 * returns the raw bytes. They are written as 0x hex too.
	 */
	const BIT_TYPES = '/^bit\b/i';

	const NUMERIC_TYPES = '/^(?:tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real)\b/i';
	const INTEGER_TYPES = '/^(?:tinyint|smallint|mediumint|int|integer|bigint)\b/i';
	const DECIMAL_TYPES = '/^(?:decimal|numeric)\b/i';

	/**
	 * Column types keyset pagination works with: a literal compares with them
	 * in the order ORDER BY sorts them. Not BIT, FLOAT and DOUBLE (inexact as
	 * text), ENUM and SET (sorted by number, compared as text).
	 */
	const KEY_TYPES = '/^(?:tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|char|varchar|tinytext|text|mediumtext|longtext|binary|varbinary|tinyblob|blob|mediumblob|longblob|date|datetime|timestamp|time|year|uuid|inet4|inet6)\b/i';

	/**
	 * Tables named in the warning about triggers.
	 */
	const MAX_NAMED = 20;

	const NUMBER = '/^-?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/';

	private Db $db;
	private BlockWriter $out;
	private string $prefix;
	private int $chunk_rows;
	private int $statement_bytes;
	private string $buffer = '';

	/**
	 * Rows left out of the dump: table => [column, values as keys] (see the constructor's omit_rows).
	 *
	 * @var array<string, array{0: string, 1: array<string, true>}>
	 */
	private array $omit = array();

	/**
	 * Tables in dump order (tables, then views).
	 *
	 * @var array<int, array{name: string, type: string, rows: int}>
	 */
	private array $tables = array();

	/**
	 * Column details of the table being dumped.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $info = null;

	/**
	 * Tables and views to back up.
	 *
	 * Modes: "prefix" = every table and view whose name starts with $prefix.
	 * On multisite, the network tables and every subsite's tables
	 * (wp_blogs, wp_2_posts, ...) share the base prefix, so they are all
	 * included. On a single site, other installs in the same database whose
	 * prefix starts with this one (e.g. "wp_" and "wp_shop_") are included too;
	 * use "custom" for those. "all" = every table and view in the database.
	 * "custom" = the names in $custom that exist.
	 *
	 * System views and sequences are left out, and so are self-test tables.
	 *
	 * @param Db       $db     Connection.
	 * @param string   $prefix Table prefix.
	 * @param string   $mode   prefix, all or custom.
	 * @param string[] $custom Table names for the custom mode.
	 * @return array<int, array{name: string, type: string, rows: int, bytes: int}> Tables sorted by name, then views.
	 *               rows and bytes are estimates from information_schema (0 for views).
	 * @throws FormatException DATABASE.
	 */
	public static function tables( Db $db, string $prefix, string $mode, array $custom = array() ): array {
		$info = array();
		try {
			foreach ( $db->rows( 'SELECT TABLE_NAME AS table_name, TABLE_ROWS AS table_rows, DATA_LENGTH + INDEX_LENGTH AS table_bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()' ) as $row ) {
				$info[ (string) $row['table_name'] ] = $row;
			}
		} catch ( FormatException $e ) {
			$info = array();
		}

		$wanted = array_flip( array_map( 'strval', $custom ) );
		$tables = array();
		$views  = array();
		foreach ( $db->rows( 'SHOW FULL TABLES' ) as $row ) {
			$values = array_values( $row );
			$name   = (string) ( $values[0] ?? '' );
			$type   = strtoupper( (string) ( $values[1] ?? 'BASE TABLE' ) );

			if ( '' === $name || false !== strpos( $name, self::SELFTEST_MARK ) || ( 'BASE TABLE' !== $type && 'VIEW' !== $type ) ) {
				continue;
			}
			if ( 'all' !== $mode && 'custom' !== $mode && '' !== $prefix && 0 !== strpos( $name, $prefix ) ) {
				continue;
			}
			if ( 'custom' === $mode && ! isset( $wanted[ $name ] ) ) {
				continue;
			}

			$entry = array(
				'name'  => $name,
				'type'  => 'VIEW' === $type ? 'view' : 'table',
				'rows'  => 'VIEW' === $type ? 0 : max( 0, (int) ( $info[ $name ]['table_rows'] ?? 0 ) ),
				'bytes' => 'VIEW' === $type ? 0 : max( 0, (int) ( $info[ $name ]['table_bytes'] ?? 0 ) ),
			);
			if ( 'VIEW' === $type ) {
				$views[ $name ] = $entry;
			} else {
				$tables[ $name ] = $entry;
			}
		}

		ksort( $tables, SORT_STRING );
		ksort( $views, SORT_STRING );
		return array_merge( array_values( $tables ), array_values( $views ) );
	}

	/**
	 * Dumper for a list of tables.
	 *
	 * @param Db                   $db      Connection.
	 * @param BlockWriter          $out     Where the dump goes.
	 * @param array<int, mixed>    $tables  Entries from tables() (or plain table names). Pass the same list in every slice.
	 * @param string               $prefix  The site's table prefix (written to the header).
	 * @param array<string, mixed> $options chunk_rows (fixed rows per SELECT) and statement_bytes (smaller INSERTs), for tests;
	 *                                      omit_rows: table => [column, [values]]: rows whose column holds one of the
	 *                                      values are left out (WordPress's stored keys and salts, see SALT_NAMES).
	 * @throws FormatException DATABASE.
	 */
	public function __construct( Db $db, BlockWriter $out, array $tables, string $prefix, array $options = array() ) {
		$this->db              = $db;
		$this->out             = $out;
		$this->prefix          = $prefix;
		$this->chunk_rows      = max( 0, (int) ( $options['chunk_rows'] ?? 0 ) );
		$limit                 = (int) min( 1048576, (int) floor( $db->max_packet() / 2 ) );
		$this->statement_bytes = max( 1024, min( $limit, (int) ( $options['statement_bytes'] ?? $limit ) ) );
		foreach ( is_array( $options['omit_rows'] ?? null ) ? $options['omit_rows'] : array() as $table => $rule ) {
			if ( is_array( $rule ) && isset( $rule[0], $rule[1] ) && is_string( $rule[0] ) && is_array( $rule[1] ) ) {
				$this->omit[ (string) $table ] = array( $rule[0], array_fill_keys( array_map( 'strval', $rule[1] ), true ) );
			}
		}

		$known  = null;
		$tables = array_values( $tables );
		$views  = array();
		$list   = array();
		foreach ( $tables as $table ) {
			$name = is_array( $table ) ? (string) ( $table['name'] ?? '' ) : (string) $table;
			if ( '' === $name ) {
				continue;
			}
			$type = is_array( $table ) ? (string) ( $table['type'] ?? '' ) : '';
			if ( 'table' !== $type && 'view' !== $type ) {
				if ( null === $known ) {
					$known = array();
					foreach ( $db->rows( 'SHOW FULL TABLES' ) as $row ) {
						$values                       = array_values( $row );
						$known[ (string) $values[0] ] = 'VIEW' === strtoupper( (string) ( $values[1] ?? '' ) ) ? 'view' : 'table';
					}
				}
				$type = $known[ $name ] ?? 'table';
			}

			$entry = array(
				'name' => $name,
				'type' => $type,
				'rows' => is_array( $table ) ? max( 0, (int) ( $table['rows'] ?? 0 ) ) : 0,
			);
			if ( 'view' === $type ) {
				$views[] = $entry;
			} else {
				$list[] = $entry;
			}
		}
		$this->tables = array_merge( $list, $views );
	}

	/**
	 * Dump until the deadline or the end (at least one step is always done).
	 * When everything is dumped, the footer is written and the BlockWriter is
	 * finished.
	 *
	 * @param array<string, mixed> $state    State from the previous call ([] at first).
	 * @param float                $deadline microtime( true ) to stop by.
	 * @return array<string, mixed> State: done, table, rows_done, rows_total (estimate), tables_done,
	 *                              tables_total, statements, warnings, out (the BlockWriter state), ...
	 * @throws FormatException DATABASE or IO.
	 */
	public function run( array $state, float $deadline ): array {
		$state = array_merge(
			array(
				'v'            => 1,
				'done'         => false,
				'header'       => false,
				'i'            => 0,
				'phase'        => 'create',
				'key'          => null,
				'key_hex'      => false,
				'offset'       => 0,
				'utc'          => false,
				'chunk'        => 0,
				'table'        => '',
				'rows_done'    => 0,
				'rows_total'   => 0,
				'tables_done'  => 0,
				'tables_total' => count( $this->tables ),
				'statements'   => 0,
				'warnings'     => array(),
			),
			$state
		);

		if ( count( $this->tables ) !== (int) $state['tables_total'] || (int) $state['i'] < 0 ) {
			throw new \LogicException( 'The table list changed between slices of the database backup.' );
		}
		if ( 'rows' === $state['phase'] && ( $this->tables[ (int) $state['i'] ]['name'] ?? '' ) !== $state['table'] ) {
			throw new \LogicException( 'The table list changed between slices of the database backup.' );
		}

		if ( ! $state['done'] ) {
			$saved = DbSession::save( $this->db, array( 'sql_mode', 'time_zone' ) );
			try {
				$saved += DbSession::use_utf8mb4( $this->db );
				$this->dump( $state, $deadline );
			} finally {
				DbSession::restore( $this->db, $saved );
			}
		}

		$state['out'] = $this->out->state();
		return $state;
	}

	/**
	 * Flatten SQL to one line: newlines outside quotes become spaces, newlines
	 * inside quoted strings become \n and \r escapes.
	 *
	 * @param string $sql SQL.
	 * @throws FormatException UNSUPPORTED when an identifier contains a newline.
	 */
	public static function flatten( string $sql ): string {
		if ( false === strpbrk( $sql, "\r\n" ) ) {
			return $sql;
		}

		$out    = '';
		$quote  = '';
		$length = strlen( $sql );
		for ( $i = 0; $i < $length; ++$i ) {
			$char = $sql[ $i ];

			if ( '' === $quote ) {
				if ( "'" === $char || '"' === $char || '`' === $char ) {
					$quote = $char;
				} elseif ( "\n" === $char || "\r" === $char ) {
					$char = ' ';
				}
				$out .= $char;
				continue;
			}

			if ( '\\' === $char && '`' !== $quote && $i + 1 < $length ) {
				$next = $sql[ ++$i ];
				if ( "\n" === $next ) {
					$next = 'n';
				} elseif ( "\r" === $next ) {
					$next = 'r';
				}
				$out .= '\\' . $next;
				continue;
			}
			if ( $char === $quote ) {
				$quote = '';
			} elseif ( "\n" === $char || "\r" === $char ) {
				if ( '`' === $quote ) {
					throw new FormatException( 'A table or column name contains a line break, which can\'t be backed up.', FormatException::UNSUPPORTED );
				}
				$char = "\n" === $char ? '\\n' : '\\r';
			}
			$out .= $char;
		}

		return $out;
	}

	/**
	 * Quote an identifier with backticks.
	 *
	 * @param string $name Name.
	 */
	public static function quote( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * The dump loop.
	 *
	 * @param array<string, mixed> $state    State (updated).
	 * @param float                $deadline Deadline.
	 */
	private function dump( array &$state, float $deadline ): void {
		if ( ! $state['header'] ) {
			// A dump begun by a version before 1.0.16 has no time_zone line, so it stays in the server's zone.
			$state['utc'] = true;
			$this->pin_session( $state );
			$this->emit(
				self::HEADER . "\n"
				. '-- prefix: ' . self::comment( $this->prefix ) . "\n"
				. "SET NAMES utf8mb4;\n"
				. "SET foreign_key_checks = 0;\n"
				. "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n"
				. "SET time_zone = '+00:00';\n"
			);
			$state['header']      = true;
			$state['statements'] += 4;
			$this->warn_triggers( $state );
		}

		$count = count( $this->tables );
		$first = true;
		while ( $state['i'] < $count ) {
			if ( ! $first && microtime( true ) >= $deadline ) {
				break;
			}
			$first = false;

			$this->pin_session( $state );
			$table = $this->tables[ $state['i'] ];
			if ( 'view' === $table['type'] ) {
				$this->dump_views( $state );
			} elseif ( 'create' === $state['phase'] ) {
				$this->dump_create( $table, $state );
			} else {
				$this->dump_rows( $table, $state );
			}
		}

		if ( $state['i'] >= $count ) {
			$this->emit( self::FOOTER . "\n" );
			$this->flush();
			$this->out->finish();
			$state['done']  = true;
			$state['table'] = '';
		}
		$this->flush();
	}

	/**
	 * Set the session variables the dump is read with. Repeated before every
	 * step: $wpdb reconnects by itself after a lost connection, and the new
	 * one has the server's settings again. run() restores the old values.
	 *
	 * @param array<string, mixed> $state State.
	 */
	private function pin_session( array $state ): void {
		$this->db->execute( "SET SESSION sql_mode = ''" . ( $state['utc'] ? ", time_zone = '+00:00'" : '' ) );
	}

	/**
	 * Warn about tables with triggers, which the dump doesn't contain.
	 *
	 * @param array<string, mixed> $state State (updated).
	 */
	private function warn_triggers( array &$state ): void {
		$known = array_flip( array_column( $this->tables, 'name' ) );
		$found = array();
		try {
			foreach ( $this->db->rows( 'SHOW TRIGGERS' ) as $row ) {
				$table = (string) ( $row['Table'] ?? '' );
				if ( isset( $known[ $table ] ) ) {
					$found[ $table ] = $table;
				}
			}
		} catch ( FormatException $e ) {
			return; // Only a hint: the backup doesn't depend on it.
		}
		if ( ! $found ) {
			return;
		}
		$more = count( $found ) - self::MAX_NAMED;
		$this->warn(
			$state,
			sprintf(
				'These tables have triggers, which backups don\'t contain: %1$s%2$s. A restore replaces the tables without them, so keep a copy of the triggers and create them again after a restore.',
				implode( ', ', array_slice( $found, 0, self::MAX_NAMED ) ),
				$more > 0 ? sprintf( ' and %d more', $more ) : ''
			)
		);
	}

	/**
	 * Write the DROP and CREATE statements of a table.
	 *
	 * @param array<string, mixed> $table Table.
	 * @param array<string, mixed> $state State (updated).
	 * @throws FormatException DATABASE.
	 */
	private function dump_create( array $table, array &$state ): void {
		$name = $table['name'];
		try {
			$rows = $this->db->rows( 'SHOW CREATE TABLE %i', array( $name ) );
		} catch ( FormatException $e ) {
			if ( ! $this->exists( $name ) ) {
				$this->warn( $state, sprintf( 'Skipped the table %s: it was deleted while the backup was running.', $name ) );
				$this->next_table( $state );
				return;
			}
			throw $e;
		}

		$create = (string) ( $rows[0]['Create Table'] ?? '' );
		if ( '' === $create ) {
			throw new FormatException( sprintf( 'Couldn\'t read the structure of the table %s.', $name ), FormatException::DATABASE );
		}

		$this->emit(
			'-- table: ' . self::comment( $name ) . "\n"
			. 'DROP TABLE IF EXISTS ' . self::quote( $name ) . ";\n"
			. self::flatten( $create ) . ";\n"
		);

		$state['statements'] += 2;
		$state['phase']       = 'rows';
		$state['table']       = $name;
		$state['key']         = null;
		$state['key_hex']     = false;
		$state['offset']      = 0;
		$state['rows_done']   = 0;
		$state['rows_total']  = $table['rows'];
		$this->info           = null;
	}

	/**
	 * Write the next chunk of rows of a table.
	 *
	 * @param array<string, mixed> $table Table.
	 * @param array<string, mixed> $state State (updated).
	 * @throws FormatException DATABASE.
	 */
	private function dump_rows( array $table, array &$state ): void {
		$name  = $table['name'];
		$info  = $this->columns( $name );
		$limit = $this->chunk_rows > 0 ? $this->chunk_rows : ( (int) $state['chunk'] > 0 ? (int) $state['chunk'] : self::DEFAULT_ROWS );

		$keys = $info['keys'];
		if ( $keys && null === $state['key'] && (int) $state['offset'] > 0 ) {
			$keys = array(); // Begun with OFFSET by a version before 1.0.16: this table is finished the same way.
		} elseif ( ! $keys && null !== $state['key'] ) {
			// The other way round (an ENUM or FLOAT key): the rows read so far are the offset.
			$state['offset'] = (int) $state['rows_done'];
			$state['key']    = null;
		}

		$sql  = 'SELECT ' . $info['select'] . ' FROM %i';
		$args = array_merge( $info['select_args'], array( $name ) );
		if ( $keys ) {
			if ( null !== $state['key'] ) {
				$sql .= ' WHERE ' . $this->after( $keys, $state, $args );
			}
			$order = array_column( $keys, 'name' );
			$sql  .= ' ORDER BY ' . self::identifiers( count( $order ) ) . ' LIMIT %d';
			$args  = array_merge( $args, $order, array( $limit ) );
		} else {
			if ( $info['order'] ) {
				$sql .= ' ORDER BY ' . self::identifiers( count( $info['order'] ) );
				$args = array_merge( $args, $info['order'] );
			}
			$sql   .= ' LIMIT %d OFFSET %d';
			$args[] = $limit;
			$args[] = max( 0, (int) $state['offset'] );
		}

		$rows = $this->db->rows( $sql, $args );
		if ( ! $rows ) {
			$this->next_table( $state );
			return;
		}

		$omit   = $this->omit[ $name ] ?? null;
		$room   = $this->statement_bytes - strlen( $info['insert'] ) - 2;
		$values = array();
		$size   = 0;
		$bytes  = 0;
		foreach ( $rows as $row ) {
			if ( null !== $omit && isset( $row[ $omit[0] ], $omit[1][ (string) $row[ $omit[0] ] ] ) ) {
				continue;
			}
			$tuple  = $this->tuple( $row, $info['columns'] );
			$length = strlen( $tuple );
			$bytes += $length;
			if ( $values && $size + $length + 1 > $room ) {
				$this->emit( $info['insert'] . implode( ',', $values ) . ";\n" );
				++$state['statements'];
				$values = array();
				$size   = 0;
			}
			$values[] = $tuple;
			$size    += $length + 1;
		}
		if ( $values ) {
			$this->emit( $info['insert'] . implode( ',', $values ) . ";\n" );
			++$state['statements'];
		}

		$count               = count( $rows );
		$state['rows_done'] += $count;
		$state['rows_total'] = max( (int) $state['rows_total'], (int) $state['rows_done'] );
		$state['chunk']      = (int) max( self::MIN_ROWS, min( self::MAX_ROWS, floor( self::CHUNK_BYTES / max( 1, $bytes / $count ) ) ) );

		if ( $keys ) {
			$last = array();
			foreach ( $keys as $key ) {
				$value  = (string) $rows[ $count - 1 ][ $key['name'] ];
				$hex    = $key['hex'] || ! preg_match( '//u', $value );
				$last[] = array( $hex ? bin2hex( $value ) : $value, $hex );
			}
			$state['key'] = $last;
		} else {
			$state['offset'] = (int) $state['offset'] + $count;
		}

		if ( $count < $limit ) {
			$this->next_table( $state );
		}
	}

	/**
	 * Write all remaining views, ordered by their dependencies.
	 *
	 * @param array<string, mixed> $state State (updated).
	 */
	private function dump_views( array &$state ): void {
		$database    = (string) $this->db->value( 'SELECT DATABASE()' );
		$definitions = array();
		$count       = count( $this->tables );

		for ( $i = (int) $state['i']; $i < $count; ++$i ) {
			$name = $this->tables[ $i ]['name'];
			try {
				$rows = $this->db->rows( 'SHOW CREATE VIEW %i', array( $name ) );
				$sql  = (string) ( $rows[0]['Create View'] ?? '' );
			} catch ( FormatException $e ) {
				$sql = '';
			}
			$clean = '' === $sql ? null : self::clean_view( $sql, $name, $database );
			if ( null === $clean ) {
				$this->warn( $state, sprintf( 'Skipped the view %s: its definition couldn\'t be read.', $name ) );
				continue;
			}
			$definitions[ $name ] = $clean;
		}

		foreach ( self::view_order( $definitions ) as $name ) {
			$this->emit( '-- view: ' . self::comment( $name ) . "\n" . $definitions[ $name ] . ";\n" );
			++$state['statements'];
		}

		$state['tables_done'] += $count - (int) $state['i'];
		$state['i']            = $count;
	}

	/**
	 * Rebuild a view definition as CREATE OR REPLACE VIEW without DEFINER,
	 * ALGORITHM, SQL SECURITY and the database name.
	 *
	 * @param string $sql      SHOW CREATE VIEW output.
	 * @param string $name     View name.
	 * @param string $database Current database name.
	 * @return string|null One line, or null when it can't be parsed.
	 */
	private static function clean_view( string $sql, string $name, string $database ): ?string {
		$identifier = '`(?:[^`]|``)+`';
		if ( ! preg_match( '/\bVIEW\s+' . $identifier . '(?:\s*\.\s*' . $identifier . ')?(\s*\((?:' . $identifier . '|[^`()])*\))?\s+AS\s/is', $sql, $match, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$select = substr( $sql, $match[0][1] + strlen( $match[0][0] ) );
		if ( '' !== $database ) {
			$select = str_replace( self::quote( $database ) . '.`', '`', $select );
		}
		$columns = isset( $match[1] ) && '' !== $match[1][0] ? ' ' . trim( $match[1][0] ) : '';

		return self::flatten( 'CREATE OR REPLACE VIEW ' . self::quote( $name ) . $columns . ' AS ' . $select );
	}

	/**
	 * Order views so that views used by other views come first.
	 *
	 * @param array<string, string> $definitions Name => definition.
	 * @return string[]
	 */
	private static function view_order( array $definitions ): array {
		$order   = array();
		$pending = $definitions;
		while ( $pending ) {
			$progress = false;
			foreach ( $pending as $name => $sql ) {
				$blocked = false;
				foreach ( array_keys( $pending ) as $other ) {
					if ( $other !== $name && false !== strpos( $sql, self::quote( (string) $other ) ) ) {
						$blocked = true;
						break;
					}
				}
				if ( ! $blocked ) {
					$order[] = (string) $name;
					unset( $pending[ $name ] );
					$progress = true;
				}
			}
			if ( ! $progress ) {
				// Circular references: keep the remaining order.
				$order = array_merge( $order, array_map( 'strval', array_keys( $pending ) ) );
				break;
			}
		}
		return $order;
	}

	/**
	 * Column details of a table (cached while it is being dumped).
	 *
	 * @param string $name Table name.
	 * @return array<string, mixed>
	 * @throws FormatException DATABASE.
	 */
	private function columns( string $name ): array {
		if ( null !== $this->info && $this->info['table'] === $name ) {
			return $this->info;
		}

		$columns = array();
		$types   = array();
		foreach ( $this->db->rows( 'SHOW FULL COLUMNS FROM %i', array( $name ) ) as $row ) {
			$field           = (string) $row['Field'];
			$type            = (string) $row['Type'];
			$types[ $field ] = $type;
			if ( preg_match( '/\b(?:VIRTUAL|STORED|PERSISTENT)\b/i', (string) ( $row['Extra'] ?? '' ) ) ) {
				continue;
			}
			$columns[] = array(
				'name'    => $field,
				'hex'     => (bool) preg_match( self::HEX_TYPES, $type ),
				'bit'     => (bool) preg_match( self::BIT_TYPES, $type ),
				'numeric' => (bool) preg_match( self::NUMERIC_TYPES, $type ),
			);
		}
		if ( ! $columns ) {
			throw new FormatException( sprintf( 'Couldn\'t read the columns of the table %s.', $name ), FormatException::DATABASE );
		}

		$names   = array_column( $columns, 'name' );
		$primary = self::primary_key( $this->db, $name );
		$keys    = array();
		foreach ( $primary ? $primary : $this->unique_key( $name ) as $column ) {
			if ( ! in_array( $column, $names, true ) || ! preg_match( self::KEY_TYPES, $types[ $column ] ) ) {
				$keys = array(); // Not read (generated) or not exactly comparable: ORDER BY with OFFSET.
				break;
			}
			$keys[] = array(
				'name' => $column,
				'hex'  => (bool) preg_match( self::HEX_TYPES, $types[ $column ] ),
				'int'  => (bool) preg_match( self::INTEGER_TYPES, $types[ $column ] ),
				'dec'  => (bool) preg_match( self::DECIMAL_TYPES, $types[ $column ] ),
			);
		}

		$select      = array();
		$select_args = array();
		foreach ( $columns as $column ) {
			if ( $column['bit'] ) {
				$select[]      = 'HEX(%i) AS %i';
				$select_args[] = $column['name'];
			} else {
				$select[] = '%i';
			}
			$select_args[] = $column['name'];
		}

		$quoted     = implode( ',', array_map( array( self::class, 'quote' ), $names ) );
		$this->info = array(
			'table'       => $name,
			'columns'     => $columns,
			'select'      => implode( ',', $select ),
			'select_args' => $select_args,
			'insert'      => 'INSERT INTO ' . self::quote( $name ) . ' (' . $quoted . ') VALUES ',
			'keys'        => $keys,
			'order'       => $primary,
		);
		return $this->info;
	}

	/**
	 * Columns of a table's primary key, in key order.
	 *
	 * @param Db     $db    Connection.
	 * @param string $table Table.
	 * @return string[]
	 * @throws FormatException DATABASE.
	 */
	public static function primary_key( Db $db, string $table ): array {
		$keys = array();
		foreach ( $db->rows( 'SHOW KEYS FROM %i WHERE Key_name = %s', array( $table, 'PRIMARY' ) ) as $row ) {
			$keys[ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
		}
		ksort( $keys );
		return array_values( $keys );
	}

	/**
	 * Columns of the unique key with the fewest columns, in key order; only
	 * keys whose columns can't be NULL (NULLs aren't unique).
	 *
	 * @param string $table Table.
	 * @return string[] Empty when there is none.
	 * @throws FormatException DATABASE.
	 */
	private function unique_key( string $table ): array {
		$indexes = array();
		$unfit   = array();
		foreach ( $this->db->rows( 'SHOW KEYS FROM %i', array( $table ) ) as $row ) {
			$index = (string) $row['Key_name'];
			if ( '0' !== (string) $row['Non_unique'] || 'YES' === strtoupper( (string) ( $row['Null'] ?? '' ) ) || ! isset( $row['Column_name'] ) ) {
				$unfit[ $index ] = true;
				continue;
			}
			$indexes[ $index ][ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
		}
		$best = array();
		foreach ( array_diff_key( $indexes, $unfit ) as $columns ) {
			if ( ! $best || count( $columns ) < count( $best ) ) {
				ksort( $columns );
				$best = array_values( $columns );
			}
		}
		return $best;
	}

	/**
	 * One row as a VALUES tuple.
	 *
	 * @param array<string, string|null>       $row     Row.
	 * @param array<int, array<string, mixed>> $columns Columns.
	 */
	private function tuple( array $row, array $columns ): string {
		$parts = array();
		foreach ( $columns as $column ) {
			$value = $row[ $column['name'] ] ?? null;
			if ( null === $value ) {
				$parts[] = 'NULL';
			} elseif ( $column['hex'] ) {
				$parts[] = '' === $value ? "''" : '0x' . bin2hex( $value );
			} elseif ( $column['bit'] ) {
				// HEX() of the value: digits only, padded to whole bytes.
				$hex     = strtolower( (string) preg_replace( '/[^0-9A-Fa-f]/', '', $value ) );
				$parts[] = '0x' . ( 1 === strlen( $hex ) % 2 ? '0' : '' ) . ( '' === $hex ? '0' : $hex );
			} elseif ( $column['numeric'] && preg_match( self::NUMBER, $value ) ) {
				$parts[] = $value;
			} else {
				$parts[] = "'" . $this->escape( $value ) . "'";
			}
		}
		return '(' . implode( ',', $parts ) . ')';
	}

	/**
	 * Escape a value; newlines are always escaped so values stay on one line.
	 *
	 * @param string $value Value.
	 */
	private function escape( string $value ): string {
		return strtr(
			$this->db->escape( $value ),
			array(
				"\n" => '\\n',
				"\r" => '\\r',
			)
		);
	}

	/**
	 * Condition for the rows after the last one read, in key order:
	 * (a > x) OR (a = x AND b > y) ... Columns compare with their own
	 * collation, the one ORDER BY and the unique index use.
	 *
	 * @param array<int, array<string, mixed>> $keys  Key columns.
	 * @param array<string, mixed>             $state State. Its key is a list of [value, hex] per column,
	 *                                                or a string with key_hex (saved before 1.0.16).
	 * @param array<int, mixed>                $args  Query arguments (the condition's are appended).
	 * @return string The condition, with placeholders.
	 * @throws FormatException CORRUPT for an invalid saved key.
	 */
	private function after( array $keys, array $state, array &$args ): string {
		$last = is_array( $state['key'] ) ? array_values( $state['key'] ) : array( array( $state['key'], $state['key_hex'] ) );
		if ( count( $last ) !== count( $keys ) ) {
			throw new FormatException( 'The saved state of the database backup is invalid.', FormatException::CORRUPT );
		}
		$equal      = '';
		$equal_args = array();
		$parts      = array();
		foreach ( $keys as $i => $key ) {
			$literal    = $this->key_literal( $key, (string) ( $last[ $i ][0] ?? '' ), ! empty( $last[ $i ][1] ) );
			$parts[]    = '(' . $equal . '%i > ' . $literal['sql'] . ')';
			$args       = array_merge( $args, $equal_args, array( $key['name'] ), $literal['args'] );
			$equal     .= '%i = ' . $literal['sql'] . ' AND ';
			$equal_args = array_merge( $equal_args, array( $key['name'] ), $literal['args'] );
		}
		return implode( ' OR ', $parts );
	}

	/**
	 * Placeholder of a key value for keyset pagination, and its arguments.
	 * Integers and decimals are compared as numbers, not as strings (a
	 * DECIMAL compared with a string is compared as an inexact float).
	 *
	 * @param array<string, mixed> $key   Key column details.
	 * @param string               $value Value (hex digits when $hex is set).
	 * @param bool                 $hex   Whether the value is hex.
	 * @return array{sql: string, args: array<int, int|string>}
	 * @throws FormatException CORRUPT for an invalid saved key.
	 */
	private function key_literal( array $key, string $value, bool $hex ): array {
		if ( $hex ) {
			if ( ! preg_match( '/^(?:[0-9a-f]{2})*$/', $value ) ) {
				throw new FormatException( 'The saved state of the database backup is invalid.', FormatException::CORRUPT );
			}
			return array(
				'sql'  => 'UNHEX(%s)',
				'args' => array( $value ),
			);
		}
		if ( $key['int'] && preg_match( '/^-?\d+$/', $value ) ) {
			if ( (string) (int) $value === $value ) {
				return array(
					'sql'  => '%d',
					'args' => array( (int) $value ),
				);
			}
			// Beyond PHP's integers (BIGINT UNSIGNED above PHP_INT_MAX).
			return array(
				'sql'  => '-' === $value[0] ? 'CAST(%s AS SIGNED)' : 'CAST(%s AS UNSIGNED)',
				'args' => array( $value ),
			);
		}
		if ( $key['dec'] && preg_match( '/^-?(\d+)(?:\.(\d+))?$/', $value, $match ) ) {
			// Exactly the value's digits, so the cast neither rounds nor overflows.
			$scale = isset( $match[2] ) ? strlen( $match[2] ) : 0;
			return array(
				'sql'  => 'CAST(%s AS DECIMAL(%d,%d))',
				'args' => array( $value, min( 65, max( 1, strlen( $match[1] ) + $scale ) ), min( 30, $scale ) ),
			);
		}
		return array(
			'sql'  => '%s',
			'args' => array( $value ),
		);
	}

	/**
	 * Comma-separated %i placeholders.
	 *
	 * @param int $count How many.
	 */
	private static function identifiers( int $count ): string {
		return implode( ',', array_fill( 0, $count, '%i' ) );
	}

	/**
	 * Move to the next table.
	 *
	 * @param array<string, mixed> $state State (updated).
	 */
	private function next_table( array &$state ): void {
		++$state['i'];
		++$state['tables_done'];
		$state['phase']     = 'create';
		$state['key']       = null;
		$state['key_hex']   = false;
		$state['offset']    = 0;
		$state['table']     = '';
		$state['rows_done'] = 0;
		$this->info         = null;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $name Name.
	 */
	private function exists( string $name ): bool {
		try {
			foreach ( $this->db->rows( 'SHOW TABLES' ) as $row ) {
				if ( (string) reset( $row ) === $name ) {
					return true;
				}
			}
		} catch ( FormatException $e ) {
			return true;
		}
		return false;
	}

	/**
	 * Add text to the output (always complete lines).
	 *
	 * @param string $text Text.
	 */
	private function emit( string $text ): void {
		// Blocks end at line boundaries and stay within one BlockWriter block when possible.
		if ( '' !== $this->buffer && strlen( $this->buffer ) + strlen( $text ) > self::BUFFER ) {
			$this->flush();
		}
		$this->buffer .= $text;
		if ( strlen( $this->buffer ) >= self::BUFFER ) {
			$this->flush();
		}
	}

	/**
	 * Write buffered lines as a block.
	 */
	private function flush(): void {
		if ( '' !== $this->buffer ) {
			$this->out->write_block( $this->buffer );
			$this->buffer = '';
		}
	}

	/**
	 * Record a warning in the state.
	 *
	 * @param array<string, mixed> $state   State (updated).
	 * @param string               $message Message.
	 */
	private function warn( array &$state, string $message ): void {
		if ( count( $state['warnings'] ) < self::MAX_WARNINGS ) {
			$state['warnings'][] = $message;
		}
	}

	/**
	 * Text safe for a comment line.
	 *
	 * @param string $text Text.
	 */
	private static function comment( string $text ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]/', ' ', $text );
	}
}
