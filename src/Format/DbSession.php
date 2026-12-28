<?php
/**
 * Session settings of a database connection.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

/**
 * Saves, changes and restores session variables, so code that shares
 * WordPress's connection ($wpdb) leaves it as it found it.
 *
 * Only the variables in VARIABLES are read or set: their names are written
 * into the statements, the values go in as placeholders.
 */
final class DbSession {

	/**
	 * Session variables that save() captures.
	 */
	const VARIABLES = array( 'character_set_client', 'character_set_results', 'collation_connection', 'sql_mode', 'foreign_key_checks', 'time_zone' );

	/**
	 * Current values of the session variables.
	 *
	 * @param Db       $db        Connection.
	 * @param string[] $variables Which ones (names from VARIABLES; others are ignored).
	 * @return array<string, string> Variable => value (missing ones are left out).
	 */
	public static function save( Db $db, array $variables = self::VARIABLES ): array {
		$saved = array();
		foreach ( $variables as $variable ) {
			if ( ! in_array( $variable, self::VARIABLES, true ) ) {
				continue;
			}
			try {
				$value = $db->value( 'SELECT @@SESSION.' . $variable );
			} catch ( FormatException $e ) {
				$value = null;
			}
			if ( null !== $value ) {
				$saved[ $variable ] = $value;
			}
		}
		return $saved;
	}

	/**
	 * Restore values from save(). Errors are ignored (best effort).
	 *
	 * @param Db                   $db    Connection.
	 * @param array<string, mixed> $saved From save().
	 */
	public static function restore( Db $db, array $saved ): void {
		foreach ( self::VARIABLES as $variable ) {
			if ( ! isset( $saved[ $variable ] ) ) {
				continue;
			}
			$value = (string) $saved[ $variable ];
			try {
				if ( preg_match( '/^\d+$/', $value ) ) {
					$db->execute( 'SET SESSION ' . $variable . ' = %d', array( (int) $value ) );
				} else {
					$db->execute( 'SET SESSION ' . $variable . ' = %s', array( $value ) );
				}
			} catch ( FormatException $e ) {
				continue;
			}
		}
	}

	/**
	 * Make the connection exchange text as utf8mb4, so 4-byte characters
	 * (emoji) survive reading and writing.
	 *
	 * @param Db $db Connection.
	 * @return array<string, string> Previous character set values for restore(), or [] when nothing changed.
	 */
	public static function use_utf8mb4( Db $db ): array {
		try {
			$rows = $db->rows( 'SELECT @@SESSION.character_set_client AS character_set_client, @@SESSION.character_set_results AS character_set_results, @@SESSION.collation_connection AS collation_connection' );
		} catch ( FormatException $e ) {
			return array();
		}
		$current = $rows[0] ?? array();
		if ( 'utf8mb4' === ( $current['character_set_client'] ?? '' ) && 'utf8mb4' === ( $current['character_set_results'] ?? '' ) && 0 === strpos( (string) ( $current['collation_connection'] ?? '' ), 'utf8mb4' ) ) {
			return array();
		}

		try {
			$db->execute( 'SET NAMES utf8mb4' );
		} catch ( FormatException $e ) {
			// The server predates utf8mb4, so its tables can't hold 4-byte characters either.
			return array();
		}

		return array_filter(
			array_map( 'strval', $current ),
			static function ( $value ) {
				return '' !== $value;
			}
		);
	}
}
