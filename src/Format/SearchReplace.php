<?php
/**
 * Search and replace that understands PHP serialized data.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.

/**
 * Replaces old URLs and paths with new ones after a migration, in plain
 * text, JSON and PHP serialized values.
 *
 * Serialized values are never passed to unserialize() (that could create
 * objects of any class). A small parser walks the serialize format (N; b: i:
 * d: s: a: O: C: r: R: E:), replaces inside string values and rebuilds them
 * with corrected byte lengths. Strings that hold serialized data themselves
 * (double-serialized options) are handled recursively. Array keys and
 * property names are kept, and C: (Serializable) payloads and enums are
 * copied unchanged.
 *
 * - A value that parses as serialized data is rebuilt.
 * - A value that looks serialized (same test as WordPress's is_serialized())
 *   but doesn't parse is left unchanged, so broken data isn't made worse.
 * - Anything else gets a plain replacement.
 *
 * Plain replacement is a single pass (replaced text is never searched
 * again), tries longer search strings first, and:
 * - doesn't match where the text continues a host name or path segment, when
 *   the search string ends with a letter, digit, "_" or "-": replacing
 *   "https://old.com" leaves "https://old.com.au" and "https://old.company"
 *   alone (turn off with $boundaries = false);
 * - doesn't match text that is already the replacement, when the replacement
 *   contains the search string (old "https://example.com", new
 *   "https://example.com/staging"), so running it twice changes nothing.
 */
final class SearchReplace {

	/**
	 * Deepest nesting of serialized arrays, objects and strings followed.
	 */
	const MAX_DEPTH = 512;

	const MAX_WARNINGS = 50;

	/**
	 * Target bytes of text per chunk in run_table().
	 */
	const CHUNK_BYTES  = 4194304;
	const MIN_ROWS     = 10;
	const MAX_ROWS     = 2000;
	const DEFAULT_ROWS = 200;

	/**
	 * Times rows are read again after the connection was lost (in a row).
	 */
	const MAX_REDO = 3;

	const TEXT_TYPES = '/^(?:char|varchar|tinytext|text|mediumtext|longtext|json)\b/i';

	/**
	 * Largest table without a primary key or unique index that run_table()
	 * updates (by scanning it, see there).
	 */
	const SCAN_MAX_ROWS = 20000;

	/**
	 * Passes over such a table: the later ones change rows the first one
	 * missed (rows with equal values, rows that moved while it was read).
	 */
	const SCAN_PASSES = 3;

	/**
	 * Search => replacement, longest first.
	 *
	 * @var array<string, string>
	 */
	private array $pairs = array();

	private string $pattern = '';

	/**
	 * Replacement callback for preg_replace_callback().
	 *
	 * @var callable
	 */
	private $callback;

	/**
	 * Search and replace.
	 *
	 * @param array<int|string, mixed> $pairs      Search => replacement, or a list of [search, replacement] pairs.
	 * @param bool                     $boundaries Don't match inside longer host names and path segments.
	 */
	public function __construct( array $pairs, bool $boundaries = true ) {
		foreach ( $pairs as $from => $to ) {
			if ( is_array( $to ) && is_int( $from ) ) {
				$from = (string) ( $to[0] ?? '' );
				$to   = (string) ( $to[1] ?? '' );
			}
			$from = (string) $from;
			$to   = (string) $to;
			if ( '' !== $from && $from !== $to ) {
				$this->pairs[ $from ] = $to;
			}
		}

		uksort(
			$this->pairs,
			static function ( $a, $b ) {
				$length = strlen( (string) $b ) - strlen( (string) $a );
				return 0 !== $length ? $length : strcmp( (string) $a, (string) $b );
			}
		);

		$alternatives = array();
		foreach ( $this->pairs as $from => $to ) {
			$from        = (string) $from;
			$alternative = preg_quote( $from, '/' );

			$at = strpos( $to, $from );
			if ( false !== $at ) {
				$before = substr( $to, 0, $at );
				$after  = substr( $to, $at + strlen( $from ) );
				if ( '' !== $before ) {
					$alternative = '(?<!' . preg_quote( $before, '/' ) . ')' . $alternative;
				}
				if ( '' !== $after ) {
					$alternative .= '(?!' . preg_quote( $after, '/' ) . ')';
				}
			}
			if ( $boundaries && preg_match( '/[A-Za-z0-9_-]$/', $from ) ) {
				$alternative .= '(?![A-Za-z0-9_-]|\.[A-Za-z0-9])';
			}
			$alternatives[] = $alternative;
		}
		$this->pattern = $alternatives ? '/' . implode( '|', $alternatives ) . '/' : '';

		$map            = $this->pairs;
		$this->callback = static function ( $found ) use ( $map ) {
			return $map[ $found[0] ] ?? $found[0];
		};
	}

	/**
	 * The search => replacement pairs in use, longest first.
	 *
	 * @return array<string, string>
	 */
	public function pairs(): array {
		return $this->pairs;
	}

	/**
	 * Replace in a value (serialization-aware).
	 *
	 * @param string $value Value.
	 */
	public function replace( string $value ): string {
		if ( '' === $this->pattern ) {
			return $value;
		}
		return $this->replace_value( $value, 0 );
	}

	/**
	 * Pairs for a site URL change: http and https, scheme-relative,
	 * JSON-escaped (\/) and URL-encoded variants. The old URL is matched with
	 * either scheme; it becomes the new URL as given.
	 *
	 * @param string $old_home Old URL, e.g. https://old.example.
	 * @param string $new_home New URL, e.g. https://new.example/blog.
	 * @return array<string, string>
	 */
	public static function url_pairs( string $old_home, string $new_home ): array {
		$old = rtrim( trim( $old_home ), '/' );
		$new = rtrim( trim( $new_home ), '/' );
		if ( '' === $old || '' === $new || $old === $new ) {
			return array();
		}

		$old_rest = (string) preg_replace( '#^(?:[a-z][a-z0-9+.-]*:)?//#i', '', $old );
		$new_rest = (string) preg_replace( '#^(?:[a-z][a-z0-9+.-]*:)?//#i', '', $new );
		if ( '' === $old_rest ) {
			return array();
		}

		$base = array(
			'http://' . $old_rest  => $new,
			'https://' . $old_rest => $new,
			'//' . $old_rest       => '//' . $new_rest,
		);

		$pairs = array();
		foreach ( $base as $from => $to ) {
			$variants = array(
				$from                            => $to,
				str_replace( '/', '\\/', $from ) => str_replace( '/', '\\/', $to ),
				self::url_encode( $from, false ) => self::url_encode( $to, false ),
				self::url_encode( $from, true )  => self::url_encode( $to, true ),
			);
			foreach ( $variants as $variant_from => $variant_to ) {
				if ( (string) $variant_from !== (string) $variant_to ) {
					$pairs[ (string) $variant_from ] = (string) $variant_to;
				}
			}
		}
		return $pairs;
	}

	/**
	 * Pairs for a folder change (e.g. ABSPATH): the path and its
	 * JSON-escaped form, without trailing slashes.
	 *
	 * @param string $old_abspath Old folder.
	 * @param string $new_abspath New folder.
	 * @return array<string, string>
	 */
	public static function path_pairs( string $old_abspath, string $new_abspath ): array {
		$old = rtrim( str_replace( '\\', '/', trim( $old_abspath ) ), '/' );
		$new = rtrim( str_replace( '\\', '/', trim( $new_abspath ) ), '/' );
		if ( strlen( $old ) < 2 || '' === $new || $old === $new ) {
			return array();
		}
		return array(
			$old                            => $new,
			str_replace( '/', '\\/', $old ) => str_replace( '/', '\\/', $new ),
		);
	}

	/**
	 * The folder that holds WordPress and the folders moved out of it (with
	 * a trailing slash), when the WordPress folder $abspath is $core_dir
	 * inside it; $abspath otherwise. Replacing that folder also moves paths
	 * to wp-content and uploads kept next to WordPress (Bedrock-style sites).
	 *
	 * @param string $abspath  WordPress folder.
	 * @param string $core_dir Its path in the site's file root ('' when they are the same).
	 */
	public static function file_root( string $abspath, string $core_dir ): string {
		$path = rtrim( $abspath, '/' );
		$tail = '/' . trim( $core_dir, '/' );
		if ( '/' === $tail || '' === $path || strlen( $path ) <= strlen( $tail ) + 1 || substr( $path, -strlen( $tail ) ) !== $tail ) {
			return $abspath;
		}
		return substr( $path, 0, -strlen( $tail ) ) . '/';
	}

	/**
	 * Pairs for moving a site: its home URL, its WordPress address when that
	 * isn't the home URL, and its folder. The same rules for imports,
	 * restores of another site's backup and the domain change after a
	 * migration, so they all replace the same forms of an address.
	 *
	 * Keys of $from and $to: home, siteurl, abspath ('' or missing = no change),
	 * core_dir (see file_root()).
	 *
	 * @param array<string, string> $from Old addresses and folder.
	 * @param array<string, string> $to   New addresses and folder.
	 * @return array<string, string> Search => replacement, longest first.
	 */
	public static function site_pairs( array $from, array $to ): array {
		$old_home = rtrim( (string) ( $from['home'] ?? '' ), '/' );
		$new_home = rtrim( (string) ( $to['home'] ?? '' ), '/' );
		$old_site = rtrim( (string) ( $from['siteurl'] ?? '' ), '/' );
		$new_site = rtrim( (string) ( $to['siteurl'] ?? '' ), '/' );
		$old_path = (string) ( $from['abspath'] ?? '' );
		$new_path = (string) ( $to['abspath'] ?? '' );
		$old_core = (string) ( $from['core_dir'] ?? '' );
		if ( '' !== $old_core && (string) ( $to['core_dir'] ?? '' ) === $old_core ) {
			// Same layout on both sides: move the folder that holds it all.
			$old_root = self::file_root( $old_path, $old_core );
			$new_root = self::file_root( $new_path, $old_core );
			if ( $old_root !== $old_path && $new_root !== $new_path ) {
				$old_path = $old_root;
				$new_path = $new_root;
			}
		}

		$pairs = array();
		if ( '' !== $old_home && '' !== $new_home && $old_home !== $new_home ) {
			$pairs += self::url_pairs( $old_home, $new_home );
		}
		if ( '' !== $old_site && '' !== $new_site && $old_site !== $old_home && $old_site !== $new_site ) {
			$pairs += self::url_pairs( $old_site, $new_site );
		}
		if ( '' !== $old_path && '' !== $new_path && rtrim( $old_path, '/' ) !== rtrim( $new_path, '/' ) ) {
			$pairs += self::path_pairs( $old_path, $new_path );
		}
		uksort(
			$pairs,
			static function ( $a, $b ) {
				return strlen( (string) $b ) <=> strlen( (string) $a );
			}
		);
		return $pairs;
	}

	/**
	 * Replace in the text columns of a table until the deadline or the end.
	 *
	 * Each call processes at least MIN_ROWS rows (fewer at the end of the
	 * table) and checks the deadline after every row, so it ends close to
	 * the deadline even when single rows are slow to update.
	 *
	 * Only char, varchar, the text types and json are searched (not enum,
	 * set, blobs, or the key columns). Rows are read in key order (keyset
	 * pagination): by the primary key or, in a table without one, by a
	 * unique index whose columns can't be NULL. Changed rows are updated by
	 * that key, and the updates of a chunk run in one transaction: one disk
	 * flush per chunk instead of one per row (with one flush per row, an
	 * import with 15,000 changed rows took 7 minutes on a slow disk).
	 *
	 * A table without such a key and with up to SCAN_MAX_ROWS rows is read in
	 * passes instead: a changed row is updated by its old values (LIMIT 1;
	 * rows with the same old values get the same new values, so it doesn't
	 * matter which one is hit), and another pass follows while a pass still
	 * changes rows (at most SCAN_PASSES). Bigger tables without a key are
	 * skipped with a warning that says what to do.
	 *
	 * A replacement that would be longer than its column allows is skipped
	 * with a warning that names the table, column and row. When a slice dies
	 * before its state is saved, the next one processes some rows again,
	 * which is harmless: replacing twice changes nothing (see the class
	 * description).
	 *
	 * @param Db                   $db           Connection.
	 * @param string               $table        Table name.
	 * @param array<string, mixed> $state        State from the previous call ([] at first).
	 * @param float                $deadline     microtime( true ) to stop by.
	 * @param string[]             $skip_columns Columns to leave alone (e.g. guid).
	 * @param array<string, mixed> $options      dry_run (bool: only count the rows that would
	 *                                           change), skip_rows (column => values: rows with
	 *                                           one of these values are left alone), transaction
	 *                                           (bool, default true: one transaction per chunk;
	 *                                           false when the caller holds one around the whole
	 *                                           table and commits or rolls it back itself).
	 * @return array<string, mixed> State: done, rows (read), changed (rows updated, or that would
	 *                              be), key (primary, unique, scan or none), last_key (hex values),
	 *                              warnings; scanned tables also total, offset, pass, pass_changed.
	 * @throws FormatException DATABASE.
	 */
	public function run_table( Db $db, string $table, array $state, float $deadline, array $skip_columns = array(), array $options = array() ): array {
		$state = array_merge(
			array(
				'done'     => false,
				'rows'     => 0,
				'changed'  => 0,
				'key'      => '',
				'last_key' => null,
				'chunk'    => 0,
				'warnings' => array(),
			),
			$state
		);
		if ( $state['done'] ) {
			return $state;
		}
		if ( ! $this->pairs ) {
			$state['done'] = true;
			return $state;
		}

		$plan = $this->table_plan( $db, $table, $skip_columns, $options );
		if ( ! $plan['text'] ) {
			$state['done'] = true;
			return $state;
		}

		$saved = DbSession::use_utf8mb4( $db );
		try {
			if ( $plan['keys'] ) {
				$state['key'] = $plan['kind'];
				$this->run_keyed( $db, $table, $plan, $state, $deadline );
			} else {
				$state['key'] = 'scan';
				$this->run_scan( $db, $table, $plan, $state, $deadline );
			}
		} finally {
			if ( $saved ) {
				DbSession::restore( $db, $saved );
			}
		}
		return $state;
	}

	/**
	 * Columns of a table and how its rows are found.
	 *
	 * @param Db                   $db           Connection.
	 * @param string               $table        Table.
	 * @param string[]             $skip_columns Columns to leave alone.
	 * @param array<string, mixed> $options      run_table() options.
	 * @return array<string, mixed> kind (primary, unique or ''), keys, text, extra (other columns
	 *                              read for skip_rows), skip_rows, dry, transaction.
	 */
	private function table_plan( Db $db, string $table, array $skip_columns, array $options ): array {
		$info = array();
		foreach ( $db->rows( 'SHOW FULL COLUMNS FROM %i', array( $table ) ) as $row ) {
			$info[ (string) $row['Field'] ] = array(
				'type'  => strtolower( (string) $row['Type'] ),
				'null'  => 'NO' !== strtoupper( (string) ( $row['Null'] ?? 'YES' ) ),
				'extra' => (string) ( $row['Extra'] ?? '' ),
			);
		}

		$key  = self::table_key( $db, $table, $info );
		$keys = array();
		foreach ( $key['columns'] as $column ) {
			$type   = $info[ $column ]['type'];
			$keys[] = array(
				'name' => $column,
				'hex'  => (bool) preg_match( Dumper::HEX_TYPES, $type ),
				'bit'  => (bool) preg_match( Dumper::BIT_TYPES, $type ),
				'int'  => (bool) preg_match( Dumper::INTEGER_TYPES, $type ),
			);
		}

		$text = array();
		foreach ( $info as $field => $column ) {
			$field = (string) $field;
			if ( in_array( $field, $key['columns'], true ) || in_array( $field, $skip_columns, true ) ) {
				continue;
			}
			if ( preg_match( self::TEXT_TYPES, $column['type'] ) && ! preg_match( '/\b(?:VIRTUAL|STORED|PERSISTENT)\b/i', $column['extra'] ) ) {
				$text[] = array(
					'name'  => $field,
					'limit' => self::column_limit( $column['type'] ),
					'json'  => 0 === strpos( $column['type'], 'json' ),
				);
			}
		}

		$skip_rows = array();
		$extra     = array();
		$names     = array_column( $text, 'name' );
		foreach ( is_array( $options['skip_rows'] ?? null ) ? $options['skip_rows'] : array() as $column => $values ) {
			$column = (string) $column;
			if ( ! isset( $info[ $column ] ) || ! is_array( $values ) || ! $values ) {
				continue;
			}
			$skip_rows[ $column ] = array_map( 'strval', array_values( $values ) );
			if ( ! in_array( $column, $key['columns'], true ) && ! in_array( $column, $names, true ) ) {
				$extra[] = $column;
			}
		}

		return array(
			'kind'        => $key['kind'],
			'keys'        => $keys,
			'text'        => $text,
			'extra'       => $extra,
			'skip_rows'   => $skip_rows,
			'dry'         => ! empty( $options['dry_run'] ),
			'transaction' => ! array_key_exists( 'transaction', $options ) || ! empty( $options['transaction'] ),
		);
	}

	/**
	 * The key that identifies a row: the primary key, otherwise the unique
	 * index with the fewest columns, none of which may be NULL.
	 *
	 * @param Db                                  $db    Connection.
	 * @param string                              $table Table.
	 * @param array<string, array<string, mixed>> $info  Columns (null: whether NULL is allowed).
	 * @return array{kind: string, columns: string[]} kind primary, unique or '' (none).
	 */
	private static function table_key( Db $db, string $table, array $info ): array {
		$indexes = array();
		foreach ( $db->rows( 'SHOW KEYS FROM %i', array( $table ) ) as $row ) {
			$name   = (string) ( $row['Key_name'] ?? '' );
			$column = isset( $row['Column_name'] ) ? (string) $row['Column_name'] : '';
			if ( ! isset( $indexes[ $name ] ) ) {
				$indexes[ $name ] = array(
					'unique'  => '0' === (string) ( $row['Non_unique'] ?? '1' ),
					'usable'  => true,
					'columns' => array(),
				);
			}
			// Functional key parts and columns the server doesn't list (MySQL's invisible
			// primary key) can't be read. A prefix part is fine: unique prefixes mean
			// unique whole values.
			if ( '' === $column || ! isset( $info[ $column ] ) ) {
				$indexes[ $name ]['usable'] = false;
			}
			$indexes[ $name ]['columns'][ (int) ( $row['Seq_in_index'] ?? 0 ) ] = $column;
		}

		if ( isset( $indexes['PRIMARY'] ) && $indexes['PRIMARY']['usable'] ) {
			$columns = $indexes['PRIMARY']['columns'];
			ksort( $columns );
			return array(
				'kind'    => 'primary',
				'columns' => array_values( $columns ),
			);
		}

		$best = null;
		ksort( $indexes );
		foreach ( $indexes as $index ) {
			if ( ! $index['unique'] || ! $index['usable'] ) {
				continue;
			}
			$columns = $index['columns'];
			ksort( $columns );
			$columns = array_values( $columns );
			foreach ( $columns as $column ) {
				if ( $info[ $column ]['null'] ) {
					continue 2;
				}
			}
			if ( null === $best || count( $columns ) < count( $best ) ) {
				$best = $columns;
			}
		}
		return null === $best ? array(
			'kind'    => '',
			'columns' => array(),
		) : array(
			'kind'    => 'unique',
			'columns' => $best,
		);
	}

	/**
	 * Keyset pass over a table with a key.
	 *
	 * @param Db                   $db       Connection.
	 * @param string               $table    Table.
	 * @param array<string, mixed> $plan     From table_plan().
	 * @param array<string, mixed> $state    State (updated).
	 * @param float                $deadline Deadline.
	 * @throws \Throwable Database errors, after the open transaction was rolled back.
	 */
	private function run_keyed( Db $db, string $table, array $plan, array &$state, float $deadline ): void {
		$ordered = $plan['keys'];
		$select  = array();
		$names   = array();
		foreach ( $ordered as $key ) {
			// BIT keys as HEX() text (mysqlnd returns BIT as decimal text, libmysqlclient as bytes).
			if ( $key['bit'] ) {
				$select[] = 'HEX(%i) AS %i';
				$names[]  = $key['name'];
			} else {
				$select[] = '%i';
			}
			$names[] = $key['name'];
		}
		foreach ( array_merge( array_column( $plan['text'], 'name' ), $plan['extra'] ) as $name ) {
			$select[] = '%i';
			$names[]  = (string) $name;
		}
		$select = implode( ',', $select );
		$keys   = array_column( $ordered, 'name' );
		$order  = self::identifiers( count( $keys ) );

		$open       = false;
		$connection = '';
		$redone     = 0;
		try {
			$first = true;
			while ( true ) {
				if ( ! $first && microtime( true ) >= $deadline ) {
					break;
				}
				$first  = false;
				$before = $state;

				$limit = (int) $state['chunk'] > 0 ? (int) $state['chunk'] : self::DEFAULT_ROWS;
				$args  = array_merge( $names, array( $table ) );
				$where = null === $state['last_key'] ? '' : ' WHERE ' . $this->after( $ordered, (array) $state['last_key'], $args );
				$args  = array_merge( $args, $keys, array( $limit ) );
				$rows  = $db->rows( 'SELECT ' . $select . ' FROM %i' . $where . ' ORDER BY ' . $order . ' LIMIT %d', $args );
				if ( ! $rows ) {
					$state['done'] = true;
					break;
				}

				$bytes     = 0;
				$processed = 0;
				$stopped   = false;
				$last      = null;
				foreach ( $rows as $row ) {
					if ( $processed >= self::MIN_ROWS && microtime( true ) >= $deadline ) {
						$stopped = true;
						break;
					}
					++$processed;
					$last = $row;
					if ( self::skip_row( $row, $plan['skip_rows'] ) ) {
						continue;
					}
					$changes = $this->row_changes( $table, $plan, $row, $state, $bytes, $this->row_label( $ordered, $row ) );
					if ( ! $changes ) {
						continue;
					}
					++$state['changed'];
					if ( $plan['dry'] ) {
						continue;
					}
					if ( ! $open && $plan['transaction'] ) {
						$db->execute( 'START TRANSACTION' );
						$open       = true;
						$connection = self::connection( $db );
					}
					$args  = array( $table );
					$set   = $this->assignments( $changes, $args );
					$match = $this->match_row( $ordered, $row, $args );
					$db->execute( 'UPDATE %i SET ' . $set . ' WHERE ' . $match, $args );
				}
				if ( $open ) {
					$kept = self::connection( $db ) === $connection;
					$db->execute( 'COMMIT' );
					$open = false;
					if ( ! $kept && $redone < self::MAX_REDO ) {
						// $wpdb reconnected on its own, and the server undid the changes made before
						// that. Read the rows again: changed ones aren't changed twice.
						++$redone;
						$state = $before;
						continue;
					}
				}
				$redone = 0;

				$state['rows'] += $processed;
				$state['chunk'] = self::next_chunk( $bytes, $processed );
				if ( null !== $last ) {
					$key = array();
					foreach ( $ordered as $column ) {
						$key[] = bin2hex( (string) $last[ $column['name'] ] );
					}
					$state['last_key'] = $key;
				}

				if ( $stopped ) {
					break;
				}
				if ( count( $rows ) < $limit ) {
					$state['done'] = true;
					break;
				}
			}
		} catch ( \Throwable $e ) {
			self::rollback( $db, $open );
			throw $e;
		}
	}

	/**
	 * Passes over a table without a key (see run_table()).
	 *
	 * @param Db                   $db       Connection.
	 * @param string               $table    Table.
	 * @param array<string, mixed> $plan     From table_plan().
	 * @param array<string, mixed> $state    State (updated).
	 * @param float                $deadline Deadline.
	 * @throws \Throwable Database errors, after the open transaction was rolled back.
	 */
	private function run_scan( Db $db, string $table, array $plan, array &$state, float $deadline ): void {
		if ( ! isset( $state['total'] ) ) {
			$total = self::count_rows( $db, $table );
			if ( $total > self::SCAN_MAX_ROWS ) {
				$this->warn(
					$state,
					sprintf(
						'The table %1$s has no primary key or unique index and about %2$s rows, too many to update its addresses safely without one, so they weren\'t changed. If a plugin keeps addresses there, change them in that plugin\'s settings, or with a search-and-replace tool.',
						$table,
						number_format( $total )
					)
				);
				$state['key']  = 'none';
				$state['done'] = true;
				return;
			}
			$state['total']        = $total;
			$state['offset']       = 0;
			$state['pass']         = 1;
			$state['pass_changed'] = 0;
		}

		$names      = array_map( 'strval', array_merge( array_column( $plan['text'], 'name' ), $plan['extra'] ) );
		$select     = self::identifiers( count( $names ) );
		$open       = false;
		$redone     = 0;
		$connection = '';
		try {
			$first = true;
			while ( true ) {
				if ( ! $first && microtime( true ) >= $deadline ) {
					break;
				}
				$first  = false;
				$before = $state;

				$limit = (int) $state['chunk'] > 0 ? (int) $state['chunk'] : self::DEFAULT_ROWS;
				// No ORDER BY: without a key there is nothing stable to sort by. Rows that move while
				// the table is read are caught by the next pass.
				$rows = $db->rows( 'SELECT ' . $select . ' FROM %i LIMIT %d OFFSET %d', array_merge( $names, array( $table, $limit, (int) $state['offset'] ) ) );

				$bytes     = 0;
				$processed = 0;
				$stopped   = false;
				foreach ( $rows as $row ) {
					if ( $processed >= self::MIN_ROWS && microtime( true ) >= $deadline ) {
						$stopped = true;
						break;
					}
					++$processed;
					if ( self::skip_row( $row, $plan['skip_rows'] ) ) {
						continue;
					}
					$changes = $this->row_changes( $table, $plan, $row, $state, $bytes, '' );
					if ( ! $changes ) {
						continue;
					}
					++$state['pass_changed'];
					// Rows a later pass changes were missed by the earlier ones: they count too.
					++$state['changed'];
					if ( $plan['dry'] ) {
						continue;
					}
					if ( ! $open && $plan['transaction'] ) {
						$db->execute( 'START TRANSACTION' );
						$open       = true;
						$connection = self::connection( $db );
					}
					$args  = array( $table );
					$set   = $this->assignments( $changes, $args );
					$match = array();
					foreach ( array_keys( $changes ) as $name ) {
						$match[] = $this->match_value( $plan, (string) $name, (string) $row[ $name ], $args );
					}
					$db->execute( 'UPDATE %i SET ' . $set . ' WHERE ' . implode( ' AND ', $match ) . ' LIMIT 1', $args );
				}
				if ( $open ) {
					$kept = self::connection( $db ) === $connection;
					$db->execute( 'COMMIT' );
					$open = false;
					if ( ! $kept && $redone < self::MAX_REDO ) {
						// $wpdb reconnected on its own, and the server undid the changes made before
						// that. Read the rows again: changed ones aren't changed twice.
						++$redone;
						$state = $before;
						continue;
					}
				}
				$redone = 0;

				$state['offset'] += $processed;
				if ( 1 === (int) $state['pass'] ) {
					$state['rows'] += $processed;
				}
				$state['chunk'] = self::next_chunk( $bytes, $processed );

				if ( $stopped ) {
					break;
				}
				if ( count( $rows ) < $limit ) {
					if ( ! $plan['dry'] && $state['pass_changed'] > 0 && $state['pass'] < self::SCAN_PASSES ) {
						++$state['pass'];
						$state['offset']       = 0;
						$state['pass_changed'] = 0;
						continue;
					}
					$state['done'] = true;
					break;
				}
			}
		} catch ( \Throwable $e ) {
			self::rollback( $db, $open );
			throw $e;
		}
	}

	/**
	 * The new values of a row's text columns that change and fit.
	 *
	 * @param string               $table Table (for warnings).
	 * @param array<string, mixed> $plan  From table_plan().
	 * @param array<string, mixed> $row   Row.
	 * @param array<string, mixed> $state State (warnings).
	 * @param int                  $bytes Bytes read so far in this chunk (updated).
	 * @param string               $label Which row this is, for warnings ('' = describe by value).
	 * @return array<string, string> Column => new value.
	 */
	private function row_changes( string $table, array $plan, array $row, array &$state, int &$bytes, string $label ): array {
		$changes = array();
		foreach ( $plan['text'] as $column ) {
			$value = $row[ $column['name'] ] ?? null;
			if ( null === $value || '' === $value ) {
				continue;
			}
			$value  = (string) $value;
			$bytes += strlen( $value );
			$new    = $this->replace( $value );
			if ( $new === $value ) {
				continue;
			}
			// Characters are never more than bytes: only long values need counting.
			if ( null !== $column['limit'] && strlen( $new ) > $column['limit'][1] && self::measure( $new, $column['limit'][0] ) > $column['limit'][1] ) {
				$unit = 'bytes' === $column['limit'][0] ? 'bytes' : 'characters';
				$this->warn(
					$state,
					sprintf(
						$plan['dry']
							? 'Can\'t change %1$s.%2$s in %3$s: the new value would be %4$s %6$s long, but the column holds at most %5$s %6$s. It would keep the old address.'
							: 'Skipped %1$s.%2$s in %3$s: the new value would be %4$s %6$s long, but the column holds at most %5$s %6$s, so it keeps the old address. Change it by hand if it matters.',
						$table,
						$column['name'],
						'' !== $label ? $label : self::value_label( $column['name'], $value ),
						number_format( self::measure( $new, $column['limit'][0] ) ),
						number_format( $column['limit'][1] ),
						$unit
					)
				);
				continue;
			}
			$changes[ $column['name'] ] = $new;
		}
		return $changes;
	}

	/**
	 * SET clause with placeholders.
	 *
	 * @param array<string, string> $changes Column => new value.
	 * @param array<int, mixed>     $args    Query arguments (the clause's are appended).
	 */
	private function assignments( array $changes, array &$args ): string {
		$sets = array();
		foreach ( $changes as $name => $value ) {
			$sets[] = '%i = %s';
			$args[] = (string) $name;
			$args[] = (string) $value;
		}
		return implode( ', ', $sets );
	}

	/**
	 * Condition that matches a column's exact old value in a table without a
	 * key: an equality the server can check quickly (and use an index for),
	 * plus an MD5 of the value that makes it exact (equality ignores case
	 * and trailing spaces in most collations).
	 *
	 * @param array<string, mixed> $plan  From table_plan().
	 * @param string               $name  Column.
	 * @param string               $value Old value as read (utf8mb4).
	 * @param array<int, mixed>    $args  Query arguments (the condition's are appended).
	 */
	private function match_value( array $plan, string $name, string $value, array &$args ): string {
		$exact = 'MD5(CONVERT(%i USING utf8mb4)) = %s';
		foreach ( $plan['text'] as $column ) {
			if ( $column['name'] === $name && ! empty( $column['json'] ) ) {
				// MySQL compares JSON columns as JSON, not as text.
				$args[] = $name;
				$args[] = md5( $value );
				return $exact;
			}
		}
		$args[] = $name;
		$args[] = $value;
		$args[] = $name;
		$args[] = md5( $value );
		return '(%i = %s AND ' . $exact . ')';
	}

	/**
	 * Whether a row is one the caller wants left alone (skip_rows).
	 *
	 * @param array<string, mixed>    $row       Row.
	 * @param array<string, string[]> $skip_rows Column => values.
	 */
	private static function skip_row( array $row, array $skip_rows ): bool {
		foreach ( $skip_rows as $column => $values ) {
			if ( isset( $row[ $column ] ) && in_array( (string) $row[ $column ], $values, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Rows per SELECT for the next chunk, from the bytes of text per row.
	 *
	 * @param int $bytes     Text bytes read.
	 * @param int $processed Rows processed.
	 */
	private static function next_chunk( int $bytes, int $processed ): int {
		if ( $processed <= 0 ) {
			return self::DEFAULT_ROWS;
		}
		return (int) max( self::MIN_ROWS, min( self::MAX_ROWS, floor( self::CHUNK_BYTES / max( 1, $bytes / $processed ) ) ) );
	}

	/**
	 * Rows in a table: the server's estimate when it's far above the scan
	 * limit (counting a huge table takes long), otherwise an exact count.
	 *
	 * @param Db     $db    Connection.
	 * @param string $table Table.
	 */
	private static function count_rows( Db $db, string $table ): int {
		try {
			$estimate = (int) $db->value( 'SELECT TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', array( $table ) );
		} catch ( FormatException $e ) {
			$estimate = 0;
		}
		if ( $estimate > 4 * self::SCAN_MAX_ROWS ) {
			return $estimate;
		}
		return (int) $db->value( 'SELECT COUNT(*) FROM %i', array( $table ) );
	}

	/**
	 * The connection's ID ('' when the server doesn't tell). Asked inside a
	 * transaction, so a proxy in between can't switch connections.
	 *
	 * @param Db $db Connection.
	 */
	private static function connection( Db $db ): string {
		try {
			return (string) $db->value( 'SELECT CONNECTION_ID()' );
		} catch ( FormatException $e ) {
			return '';
		}
	}

	/**
	 * End an open transaction after an error (best effort).
	 *
	 * @param Db   $db   Connection.
	 * @param bool $open Whether a transaction is open.
	 */
	private static function rollback( Db $db, bool $open ): void {
		if ( ! $open ) {
			return;
		}
		try {
			$db->execute( 'ROLLBACK' );
		} catch ( \Throwable $e ) {
			unset( $e ); // The original error matters more; the connection ends the transaction anyway.
		}
	}

	/**
	 * "the row with id 12" (key values, shortened), for warnings.
	 *
	 * @param array<int, array<string, mixed>> $keys Key columns.
	 * @param array<string, mixed>             $row  Row.
	 */
	private function row_label( array $keys, array $row ): string {
		$parts = array();
		foreach ( $keys as $key ) {
			$value   = (string) ( $row[ $key['name'] ] ?? '' );
			$value   = $key['hex'] ? '0x' . bin2hex( substr( $value, 0, 16 ) ) : self::shorten( $value, 60 );
			$parts[] = $key['name'] . ' ' . ( $key['int'] || $key['hex'] || $key['bit'] ? $value : '"' . $value . '"' );
		}
		return 'the row with ' . implode( ', ', $parts );
	}

	/**
	 * "a row whose referrer starts with "https://…"", for tables without a key.
	 *
	 * @param string $column Column.
	 * @param string $value  Old value.
	 */
	private static function value_label( string $column, string $value ): string {
		return sprintf( 'a row whose %1$s starts with "%2$s"', $column, self::shorten( $value, 60 ) );
	}

	/**
	 * Printable start of a value.
	 *
	 * @param string $value Value.
	 * @param int    $max   Characters.
	 */
	private static function shorten( string $value, int $max ): string {
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
		if ( function_exists( 'mb_substr' ) && function_exists( 'mb_strlen' ) && preg_match( '//u', $value ) ) {
			return mb_strlen( $value, 'UTF-8' ) > $max ? mb_substr( $value, 0, $max, 'UTF-8' ) . '…' : $value;
		}
		return strlen( $value ) > $max ? substr( $value, 0, $max ) . '…' : $value;
	}

	/**
	 * Replace in a value at some nesting depth.
	 *
	 * @param string $value Value.
	 * @param int    $depth Depth.
	 */
	private function replace_value( string $value, int $depth ): string {
		// Nothing to replace anywhere in it (also inside nested strings, which are parts of it).
		if ( '' === $value || 0 === preg_match( $this->pattern, $value ) ) {
			return $value;
		}

		$trimmed = trim( $value );
		if ( $depth <= self::MAX_DEPTH && self::maybe_serialized( $trimmed ) ) {
			$start   = strlen( $value ) - strlen( ltrim( $value ) );
			$end     = strlen( rtrim( $value ) );
			$pos     = $start;
			$rebuilt = $this->walk( $value, $pos, $depth );
			if ( null !== $rebuilt && $pos === $end ) {
				return substr( $value, 0, $start ) . $rebuilt . substr( $value, $end );
			}
		}
		if ( self::looks_serialized( $trimmed ) ) {
			return $value;
		}
		return $this->replace_plain( $value );
	}

	/**
	 * Plain single-pass replacement.
	 *
	 * @param string $value Value.
	 */
	private function replace_plain( string $value ): string {
		$result = preg_replace_callback( $this->pattern, $this->callback, $value );
		return null === $result ? strtr( $value, $this->pairs ) : $result;
	}

	/**
	 * Parse one serialized value at $pos and return it rebuilt with
	 * replacements, or null when the data is malformed.
	 *
	 * @param string $data  Data.
	 * @param int    $pos   Position (advanced past the value).
	 * @param int    $depth Nesting depth.
	 */
	private function walk( string $data, int &$pos, int $depth ): ?string {
		if ( $depth > self::MAX_DEPTH || ! isset( $data[ $pos ] ) ) {
			return null;
		}

		switch ( $data[ $pos ] ) {
			case 'N':
				if ( 'N;' !== substr( $data, $pos, 2 ) ) {
					return null;
				}
				$pos += 2;
				return 'N;';

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				return self::scalar( $data, $pos );

			case 's':
				if ( ! preg_match( '/\Gs:(\d{1,10}):"/', $data, $match, 0, $pos ) ) {
					return null;
				}
				$length = (int) $match[1];
				$start  = $pos + strlen( $match[0] );
				if ( '";' !== substr( $data, $start + $length, 2 ) || $start + $length + 2 > strlen( $data ) ) {
					return null;
				}
				$new = $this->replace_value( substr( $data, $start, $length ), $depth + 1 );
				$pos = $start + $length + 2;
				return 's:' . strlen( $new ) . ':"' . $new . '";';

			case 'a':
				if ( ! preg_match( '/\Ga:(\d{1,10}):\{/', $data, $match, 0, $pos ) ) {
					return null;
				}
				$pos += strlen( $match[0] );
				return $this->members( $data, $pos, (int) $match[1], $match[0], $depth );

			case 'O':
				if ( ! preg_match( '/\GO:(\d{1,10}):"/', $data, $match, 0, $pos ) ) {
					return null;
				}
				$name_end = $pos + strlen( $match[0] ) + (int) $match[1];
				if ( ! preg_match( '/\G":(\d{1,10}):\{/', $data, $count, 0, $name_end ) ) {
					return null;
				}
				$head = substr( $data, $pos, $name_end - $pos ) . $count[0];
				$pos  = $name_end + strlen( $count[0] );
				return $this->members( $data, $pos, (int) $count[1], $head, $depth );

			case 'C':
				if ( ! preg_match( '/\GC:(\d{1,10}):"/', $data, $match, 0, $pos ) ) {
					return null;
				}
				$name_end = $pos + strlen( $match[0] ) + (int) $match[1];
				if ( ! preg_match( '/\G":(\d{1,10}):\{/', $data, $count, 0, $name_end ) ) {
					return null;
				}
				$end = $name_end + strlen( $count[0] ) + (int) $count[1];
				if ( '}' !== substr( $data, $end, 1 ) ) {
					return null;
				}
				$token = substr( $data, $pos, $end + 1 - $pos );
				$pos   = $end + 1;
				return $token;

			case 'E':
				if ( ! preg_match( '/\GE:(\d{1,10}):"/', $data, $match, 0, $pos ) ) {
					return null;
				}
				$end = $pos + strlen( $match[0] ) + (int) $match[1];
				if ( '";' !== substr( $data, $end, 2 ) ) {
					return null;
				}
				$token = substr( $data, $pos, $end + 2 - $pos );
				$pos   = $end + 2;
				return $token;
		}

		return null;
	}

	/**
	 * Members of an array or object: key, value pairs, then "}".
	 *
	 * @param string $data  Data.
	 * @param int    $pos   Position after "{" (advanced past "}").
	 * @param int    $count Number of members.
	 * @param string $head  Text up to and including "{".
	 * @param int    $depth Nesting depth.
	 */
	private function members( string $data, int &$pos, int $count, string $head, int $depth ): ?string {
		$out = $head;
		for ( $i = 0; $i < $count; ++$i ) {
			$key = self::key( $data, $pos );
			if ( null === $key ) {
				return null;
			}
			$value = $this->walk( $data, $pos, $depth + 1 );
			if ( null === $value ) {
				return null;
			}
			$out .= $key . $value;
		}
		if ( '}' !== substr( $data, $pos, 1 ) ) {
			return null;
		}
		++$pos;
		return $out . '}';
	}

	/**
	 * An array key or property name (i: or s:), copied unchanged.
	 *
	 * @param string $data Data.
	 * @param int    $pos  Position (advanced).
	 */
	private static function key( string $data, int &$pos ): ?string {
		$type = substr( $data, $pos, 1 );
		if ( 'i' === $type ) {
			return self::scalar( $data, $pos );
		}
		if ( 's' !== $type || ! preg_match( '/\Gs:(\d{1,10}):"/', $data, $match, 0, $pos ) ) {
			return null;
		}
		$end = $pos + strlen( $match[0] ) + (int) $match[1];
		if ( '";' !== substr( $data, $end, 2 ) ) {
			return null;
		}
		$token = substr( $data, $pos, $end + 2 - $pos );
		$pos   = $end + 2;
		return $token;
	}

	/**
	 * A scalar token (b:, i:, d:, r:, R:), validated and copied unchanged.
	 *
	 * @param string $data Data.
	 * @param int    $pos  Position (advanced).
	 */
	private static function scalar( string $data, int &$pos ): ?string {
		$patterns = array(
			'b' => '/\Gb:[01];/',
			'i' => '/\Gi:[+-]?\d{1,20};/',
			'd' => '/\Gd:(?:[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?|-?INF|NAN);/',
			'r' => '/\Gr:\d{1,10};/',
			'R' => '/\GR:\d{1,10};/',
		);
		$type     = substr( $data, $pos, 1 );
		if ( ! isset( $patterns[ $type ] ) || ! preg_match( $patterns[ $type ], $data, $match, 0, $pos ) ) {
			return null;
		}
		$pos += strlen( $match[0] );
		return $match[0];
	}

	/**
	 * Quick test before parsing.
	 *
	 * @param string $data Trimmed value.
	 */
	private static function maybe_serialized( string $data ): bool {
		if ( 'N;' === $data ) {
			return true;
		}
		return strlen( $data ) >= 4 && ':' === $data[1] && false !== strpos( 'aOCsibdE', $data[0] );
	}

	/**
	 * Whether a value looks like serialized data (WordPress's strict
	 * is_serialized() test, plus C: and E:).
	 *
	 * @param string $data Trimmed value.
	 */
	private static function looks_serialized( string $data ): bool {
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}
		$last = substr( $data, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}

		$token = $data[0];
		switch ( $token ) {
			case 's':
				if ( '"' !== substr( $data, -2, 1 ) ) {
					return false;
				}
				// Fall through.
			case 'a':
			case 'O':
			case 'C':
			case 'E':
				return (bool) preg_match( '/^' . $token . ':[0-9]+:/s', $data );
			case 'b':
			case 'i':
			case 'd':
				return (bool) preg_match( '/^' . $token . ':[0-9.E+-]+;$/', $data );
		}
		return false;
	}

	/**
	 * WHERE condition for rows after a key (keyset pagination, also for
	 * composite keys), with placeholders.
	 *
	 * @param array<int, array<string, mixed>> $keys Key columns in order.
	 * @param array<int, mixed>                $last Hex values of the last key.
	 * @param array<int, mixed>                $args Query arguments (the condition's are appended).
	 * @throws FormatException CORRUPT for an invalid saved key.
	 */
	private function after( array $keys, array $last, array &$args ): string {
		if ( count( $last ) !== count( $keys ) ) {
			throw new FormatException( 'The saved search and replace position is invalid.', FormatException::CORRUPT );
		}
		$values = array();
		foreach ( $keys as $i => $key ) {
			$values[ $i ] = $this->literal( $key, (string) $last[ $i ] );
		}

		$alternatives = array();
		foreach ( $keys as $i => $key ) {
			$parts = array();
			for ( $j = 0; $j < $i; ++$j ) {
				$parts[] = '%i = ' . $values[ $j ]['sql'];
				$args    = array_merge( $args, array( $keys[ $j ]['name'] ), $values[ $j ]['args'] );
			}
			$parts[]        = '%i > ' . $values[ $i ]['sql'];
			$args           = array_merge( $args, array( $key['name'] ), $values[ $i ]['args'] );
			$alternatives[] = '(' . implode( ' AND ', $parts ) . ')';
		}
		return '(' . implode( ' OR ', $alternatives ) . ')';
	}

	/**
	 * WHERE condition that matches one row by its key, with placeholders.
	 *
	 * @param array<int, array<string, mixed>> $keys Key columns.
	 * @param array<string, string|null>       $row  Row.
	 * @param array<int, mixed>                $args Query arguments (the condition's are appended).
	 */
	private function match_row( array $keys, array $row, array &$args ): string {
		$parts = array();
		foreach ( $keys as $key ) {
			$value   = $this->literal( $key, bin2hex( (string) $row[ $key['name'] ] ) );
			$parts[] = '%i = ' . $value['sql'];
			$args    = array_merge( $args, array( $key['name'] ), $value['args'] );
		}
		return implode( ' AND ', $parts );
	}

	/**
	 * Placeholder of a key value, and its arguments: binary keys as
	 * UNHEX(%s), BIT keys as a number (CONV() of their hex digits), integers
	 * as %d (or a CAST() of the digits when they don't fit in a PHP integer),
	 * anything else as %s.
	 *
	 * @param array<string, mixed> $key Key column.
	 * @param string               $hex Hex of the value.
	 * @return array{sql: string, args: array<int, int|string>}
	 * @throws FormatException CORRUPT for invalid hex.
	 */
	private function literal( array $key, string $hex ): array {
		if ( ! preg_match( '/^(?:[0-9a-f]{2})*$/', $hex ) ) {
			throw new FormatException( 'The saved search and replace position is invalid.', FormatException::CORRUPT );
		}
		if ( $key['hex'] ) {
			return array(
				'sql'  => 'UNHEX(%s)',
				'args' => array( $hex ),
			);
		}
		$value = (string) hex2bin( $hex );
		if ( ! empty( $key['bit'] ) ) {
			$digits = strtolower( (string) preg_replace( '/[^0-9A-Fa-f]/', '', $value ) );
			return array(
				'sql'  => 'CAST(CONV(%s, 16, 10) AS UNSIGNED)',
				'args' => array( '' === $digits ? '0' : $digits ),
			);
		}
		if ( $key['int'] && preg_match( '/^-?\d+$/', $value ) ) {
			return self::integer( $value );
		}
		return array(
			'sql'  => '%s',
			'args' => array( $value ),
		);
	}

	/**
	 * Placeholder of an integer given as digits: %d, or a CAST() of the
	 * digits beyond PHP's integers (BIGINT UNSIGNED above PHP_INT_MAX).
	 *
	 * @param string $digits Digits, maybe with a minus sign.
	 * @return array{sql: string, args: array<int, int|string>}
	 */
	private static function integer( string $digits ): array {
		if ( (string) (int) $digits === $digits ) {
			return array(
				'sql'  => '%d',
				'args' => array( (int) $digits ),
			);
		}
		return array(
			'sql'  => '-' === $digits[0] ? 'CAST(%s AS SIGNED)' : 'CAST(%s AS UNSIGNED)',
			'args' => array( $digits ),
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
	 * Largest value of a column: array( unit, size ) with unit "chars" or
	 * "bytes", or null when practically unlimited.
	 *
	 * @param string $type Column type (lowercase).
	 * @return array{0: string, 1: int}|null
	 */
	private static function column_limit( string $type ): ?array {
		if ( preg_match( '/^(?:var)?char\((\d+)\)/', $type, $match ) ) {
			return array( 'chars', (int) $match[1] );
		}
		if ( 0 === strpos( $type, 'tinytext' ) ) {
			return array( 'bytes', 255 );
		}
		if ( 0 === strpos( $type, 'mediumtext' ) ) {
			return array( 'bytes', 16777215 );
		}
		if ( 0 === strpos( $type, 'text' ) ) {
			return array( 'bytes', 65535 );
		}
		return null;
	}

	/**
	 * Length of a value in a column limit's unit ("bytes" or "chars").
	 *
	 * @param string $value Value.
	 * @param string $unit  bytes or chars.
	 */
	private static function measure( string $value, string $unit ): int {
		if ( 'bytes' === $unit ) {
			return strlen( $value );
		}
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $value, 'UTF-8' );
		}
		$chars = preg_match_all( '/./su', $value );
		return false === $chars ? strlen( $value ) : (int) $chars;
	}

	/**
	 * URL-encode the ":" and "/" of a URL.
	 *
	 * @param string $url   URL.
	 * @param bool   $lower Use lowercase hex digits.
	 */
	private static function url_encode( string $url, bool $lower ): string {
		return str_replace( array( ':', '/' ), $lower ? array( '%3a', '%2f' ) : array( '%3A', '%2F' ), $url );
	}

	/**
	 * Record a warning in the state.
	 *
	 * @param array<string, mixed> $state   State (updated).
	 * @param string               $message Message.
	 */
	private function warn( array &$state, string $message ): void {
		if ( count( (array) $state['warnings'] ) < self::MAX_WARNINGS && ! in_array( $message, (array) $state['warnings'], true ) ) {
			$state['warnings'][] = $message;
		}
	}
}
