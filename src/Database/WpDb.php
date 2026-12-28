<?php
/**
 * Database access for the format code, through WordPress's own connection.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Database;

use Symelo\Backups\Format\Db;
use Symelo\Backups\Format\FormatException;

defined( 'ABSPATH' ) || exit;

/**
 * Implements Format\Db with the $wpdb API.
 *
 * Queries with $args go through $wpdb->prepare(). Queries without them run
 * as they are: the statements of a backup's SQL dump, which the importer
 * reads from the backup file and can't be split into placeholders, and
 * fixed statements without any value. Errors never print; they become
 * FormatException with the message "Database error {errno}: {message}"
 * (SqlImporter looks for the number). With SAVEQUERIES on, the statements
 * are left out of $wpdb's query log, so a dump of a big site doesn't keep
 * them all in memory.
 */
final class WpDb implements Db {

	/**
	 * WordPress database object.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Constructor.
	 *
	 * @param \wpdb|null $wpdb Database object (default: the global one).
	 */
	public function __construct( $wpdb = null ) {
		if ( null === $wpdb ) {
			$wpdb = $GLOBALS['wpdb'];
		}
		$this->wpdb = $wpdb;
	}

	/**
	 * Run a statement.
	 *
	 * @param string            $query SQL, with placeholders when $args is given.
	 * @param array<int, mixed> $args  Values for the placeholders.
	 * @throws FormatException When the server reports an error.
	 */
	public function execute( string $query, array $args = array() ): void {
		$this->query( $query, $args, '' );
	}

	/**
	 * Rows as associative arrays.
	 *
	 * @param string            $query SQL, with placeholders when $args is given.
	 * @param array<int, mixed> $args  Values for the placeholders.
	 * @return array<int, array<string, string|null>>
	 * @throws FormatException When the server reports an error.
	 */
	public function rows( string $query, array $args = array() ): array {
		return array_map( array( __CLASS__, 'strings' ), $this->query( $query, $args, ARRAY_A ) );
	}

	/**
	 * First column of the first row, or null.
	 *
	 * Not $wpdb->get_var(): it returns null for an empty string, and an
	 * empty value (e.g. an empty sql_mode) must stay ''.
	 *
	 * @param string            $query SQL, with placeholders when $args is given.
	 * @param array<int, mixed> $args  Values for the placeholders.
	 * @throws FormatException When the server reports an error.
	 */
	public function value( string $query, array $args = array() ): ?string {
		$rows  = $this->query( $query, $args, ARRAY_N );
		$first = isset( $rows[0] ) && is_array( $rows[0] ) && array_key_exists( 0, $rows[0] ) ? $rows[0][0] : null;
		return null === $first ? null : (string) $first;
	}

	/**
	 * Escape a string for use between single quotes in a dump file.
	 *
	 * esc_sql() replaces "%" with $wpdb's placeholder escape; that is undone
	 * here, so dumps and search-replace never contain the placeholder hash.
	 *
	 * @param string $value Value.
	 */
	public function escape( string $value ): string {
		return $this->wpdb->remove_placeholder_escape( esc_sql( $value ) );
	}

	/**
	 * Server version, e.g. "10.11.6-MariaDB" or "8.0.39".
	 */
	public function server_version(): string {
		try {
			$version = (string) $this->value( 'SELECT VERSION()' );
		} catch ( FormatException $e ) {
			$version = '';
		}
		if ( '' === $version && method_exists( $this->wpdb, 'db_server_info' ) ) {
			$version = (string) $this->wpdb->db_server_info();
		}
		// MariaDB reports "5.5.5-10.11.6-MariaDB-…" to old clients.
		$version = (string) preg_replace( '/^5\.5\.5-/', '', $version );
		// Keep "10.11.6-MariaDB" from "10.11.6-MariaDB-1:10.11.6+maria~ubu2204".
		if ( preg_match( '/^(\d+\.\d+\.\d+(?:-MariaDB)?)/i', $version, $matches ) ) {
			return $matches[1];
		}
		return $version;
	}

	/**
	 * The server's max_allowed_packet in bytes (1 MB when unknown).
	 */
	public function max_packet(): int {
		try {
			$packet = (int) $this->value( 'SELECT @@max_allowed_packet' );
		} catch ( FormatException $e ) {
			$packet = 0;
		}
		return $packet > 0 ? $packet : 1048576;
	}

	/**
	 * Run a statement through $wpdb with errors suppressed, then free
	 * $wpdb's copy of the result and drop the statement from the query log.
	 *
	 * @param string            $query  SQL, with placeholders when $args is given.
	 * @param array<int, mixed> $args   Values for the placeholders ($wpdb->prepare()).
	 * @param string            $output '' to run a statement, ARRAY_A or ARRAY_N for rows.
	 * @return array<int, mixed> Rows (empty for statements).
	 * @throws FormatException When the server reports an error.
	 */
	private function query( string $query, array $args, string $output ): array {
		$logged   = defined( 'SAVEQUERIES' ) && SAVEQUERIES ? count( (array) $this->wpdb->queries ) : -1;
		$suppress = $this->wpdb->suppress_errors( true );
		$limit    = null;
		try {
			if ( $args ) {
				// The prepared statement is about as long as the query and its values together.
				$limit = self::raise_backtrack_limit( $query . implode( '', array_map( 'strval', array_filter( $args, 'is_scalar' ) ) ) );
				if ( '' === $output ) {
					$result = $this->wpdb->query( $this->wpdb->prepare( $query, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared here: $query holds only placeholders for its values and names, which $args fill in; the restore and the domain change work on whole tables, which no cache covers.
					$rows   = array();
				} else {
					$rows   = $this->wpdb->get_results( $this->wpdb->prepare( $query, $args ), $output ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared here: $query holds only placeholders for its values and names, which $args fill in; the backup and the restore read whole tables, which no cache covers.
					$result = is_array( $rows );
				}
			} else {
				$limit = self::raise_backtrack_limit( $query );
				if ( '' === $output ) {
					$result = $this->wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only statements of the backup's own SQL dump (SqlImporter restores them as written) and fixed statements without values; everything else passes $args and is prepared above.
					$rows   = array();
				} else {
					$rows   = $this->wpdb->get_results( $query, $output ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Only fixed statements without values (such as SELECT VERSION()); everything else passes $args and is prepared above.
					$result = is_array( $rows );
				}
			}
			$error = (string) $this->wpdb->last_error;
			$errno = '' !== $error ? $this->errno( $error ) : 0;
		} catch ( \RuntimeException $e ) {
			// Only when another plugin switched mysqli_report() to exceptions (mysqli_sql_exception).
			$result = false;
			$rows   = array();
			$error  = '' !== $e->getMessage() ? $e->getMessage() : 'Unknown error.';
			$errno  = (int) $e->getCode();
		} finally {
			$this->wpdb->suppress_errors( $suppress );
			if ( null !== $limit ) {
				ini_set( 'pcre.backtrack_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- Puts back the limit raise_backtrack_limit() changed for one statement.
			}
		}

		if ( $logged >= 0 && is_array( $this->wpdb->queries ) && count( $this->wpdb->queries ) > $logged ) {
			array_splice( $this->wpdb->queries, $logged );
		}
		$this->wpdb->flush();

		if ( false === $result || '' !== $error ) {
			throw new FormatException( esc_html( self::message( '' !== $error ? $error : 'Unknown error.', $errno ) ), (int) FormatException::DATABASE );
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * $wpdb looks for the table name of statements with non-ASCII text with a
	 * regular expression whose backtracking grows with the statement's length;
	 * from about 1 MB on, PHP's default pcre.backtrack_limit (1,000,000) stops
	 * it and WordPress logs "preg_replace(): Passing null to parameter #3".
	 * Raise the limit for this statement only.
	 *
	 * @param string $sql SQL.
	 * @return string|null The previous limit to put back, or null when unchanged.
	 */
	private static function raise_backtrack_limit( string $sql ): ?string {
		$previous = ini_get( 'pcre.backtrack_limit' );
		$needed   = strlen( $sql ) * 2 + 1000;
		if ( false === $previous || (int) $previous >= $needed || ! preg_match( '/[^\x00-\x7F]/', $sql ) ) {
			return null;
		}
		return false !== ini_set( 'pcre.backtrack_limit', (string) $needed ) ? $previous : null; // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- Only for one large statement, put back right after it; otherwise WordPress's table-name check fails on it.
	}

	/**
	 * The server's error number for $wpdb's last error, when its connection is
	 * mysqli and reports that same error (0 otherwise: database drop-ins, or
	 * errors $wpdb raised itself without asking the server).
	 *
	 * @param string $error $wpdb->last_error.
	 */
	private function errno( string $error ): int {
		$dbh = $this->wpdb->dbh; // Protected, but readable through wpdb::__get().
		if ( ! is_object( $dbh ) || ! isset( $dbh->errno, $dbh->error ) || ! is_int( $dbh->errno ) || $dbh->error !== $error ) {
			return 0;
		}
		return $dbh->errno;
	}

	/**
	 * Error message with the server's error number, e.g. "Database error
	 * 1062: Duplicate entry …".
	 *
	 * @param string $error Server error.
	 * @param int    $errno Error number (0 when unknown).
	 */
	private static function message( string $error, int $errno = 0 ): string {
		return ( $errno > 0 ? 'Database error ' . $errno . ': ' : 'Database error: ' ) . substr( trim( $error ), 0, 500 );
	}

	/**
	 * A row with every value as a string or null.
	 *
	 * @param mixed $row Row.
	 * @return array<string, string|null>
	 */
	private static function strings( $row ): array {
		$clean = array();
		foreach ( (array) $row as $column => $value ) {
			$clean[ (string) $column ] = null === $value ? null : (string) $value;
		}
		return $clean;
	}
}
