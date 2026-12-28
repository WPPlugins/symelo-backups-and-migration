<?php
/**
 * Database access used by the dumper, importer and search-replace.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

/**
 * Implemented by Database\WpDb, through WordPress's connection ($wpdb).
 * Database work only ever runs inside WordPress: backups, dashboard
 * restores and imports (Restore\Gateway), the domain change and the
 * self-test. The recovery file restores files only and contains no
 * database code.
 *
 * Queries with values or names in them use placeholders and $args, filled
 * in by $wpdb->prepare(): %i for table and column names, %s for strings,
 * %d for integers and %f for numbers (a literal % is written %%). Without
 * $args a query runs as it is: only for the statements of a backup's SQL
 * dump (SqlImporter) and fixed statements that hold no value or name.
 */
interface Db {

	/**
	 * Run a statement.
	 *
	 * @param string            $query SQL, with placeholders when $args is given.
	 * @param array<int, mixed> $args  Values for the placeholders.
	 * @throws FormatException When the server reports an error.
	 */
	public function execute( string $query, array $args = array() ): void;

	/**
	 * Rows as associative arrays (column => string|null).
	 *
	 * @param string            $query SQL, with placeholders when $args is given.
	 * @param array<int, mixed> $args  Values for the placeholders.
	 * @return array<int, array<string, string|null>>
	 * @throws FormatException When the server reports an error.
	 */
	public function rows( string $query, array $args = array() ): array;

	/**
	 * First column of the first row, or null.
	 *
	 * @param string            $query SQL, with placeholders when $args is given.
	 * @param array<int, mixed> $args  Values for the placeholders.
	 * @throws FormatException When the server reports an error.
	 */
	public function value( string $query, array $args = array() ): ?string;

	/**
	 * Escape a string for use between single quotes in a dump file (the
	 * dumper writes INSERT statements into the backup; it doesn't run them).
	 *
	 * @param string $value Value.
	 */
	public function escape( string $value ): string;

	/**
	 * Server version, e.g. "10.11.6-MariaDB" or "8.0.39".
	 */
	public function server_version(): string;

	/**
	 * The server's max_allowed_packet in bytes.
	 */
	public function max_packet(): int;
}
