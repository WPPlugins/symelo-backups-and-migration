<?php
/**
 * Safe relative paths for archive entries.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.

/**
 * Every path that comes from a backup (archive entry names, the manifest's
 * list of deleted files) goes through this class before it touches the disk.
 *
 * The checks are lexical: a normalised name never starts with "/", never
 * contains a ".." segment, a backslash, a NUL or another control character,
 * and never starts with a drive letter. join() can therefore never produce a
 * path outside its root. Symbolic links that already exist on the server
 * (for example an uploads folder linked to another disk) are followed on
 * purpose: they belong to the server, while archives can't create links (the
 * tar reader skips link entries).
 */
final class PathGuard {

	/**
	 * Longest accepted name, in bytes (PATH_MAX on Linux).
	 */
	const MAX_LENGTH = 4096;

	/**
	 * Longest accepted path segment, in bytes (NAME_MAX on Linux).
	 */
	const MAX_SEGMENT = 255;

	/**
	 * Normalise a relative name: forward slashes only, no "." segments, no
	 * empty segments, no leading "./" and no trailing slash.
	 *
	 * Returns null for names that are absolute, contain "..", NUL or other
	 * control characters, backslashes or a drive letter, are too long, or are
	 * empty after normalisation.
	 *
	 * @param string $name Name, e.g. "wp-content/uploads/2026/10/a.jpg".
	 */
	public static function relative( string $name ): ?string {
		if ( '' === $name || strlen( $name ) > self::MAX_LENGTH ) {
			return null;
		}
		if ( '/' === $name[0] || false !== strpos( $name, '\\' ) ) {
			return null;
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $name ) || preg_match( '/^[A-Za-z]:/', $name ) ) {
			return null;
		}

		$segments = array();
		foreach ( explode( '/', $name ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment || strlen( $segment ) > self::MAX_SEGMENT ) {
				return null;
			}
			$segments[] = $segment;
		}

		return $segments ? implode( '/', $segments ) : null;
	}

	/**
	 * Absolute path of a relative name below a root folder.
	 *
	 * @param string $root     Root folder (absolute; a trailing slash is ignored).
	 * @param string $relative Relative name (normalised with relative()).
	 * @throws FormatException With code UNSAFE_PATH when the name is unsafe or the root is empty.
	 */
	public static function join( string $root, string $relative ): string {
		$root = rtrim( $root, '/' );
		if ( '' === $root || false !== strpos( $root, "\0" ) ) {
			throw new FormatException( 'The target folder is missing or invalid.', FormatException::UNSAFE_PATH );
		}

		$safe = self::relative( $relative );
		if ( null === $safe ) {
			throw new FormatException( sprintf( 'The path "%s" is unsafe and was refused.', self::printable( $relative ) ), FormatException::UNSAFE_PATH );
		}

		return $root . '/' . $safe;
	}

	/**
	 * A name made safe for messages and logs: control characters replaced,
	 * invalid UTF-8 replaced, and shortened.
	 *
	 * @param string $name Any name.
	 */
	public static function printable( string $name ): string {
		$name = (string) preg_replace( '/[\x00-\x1F\x7F]/', '?', $name );
		if ( ! preg_match( '//u', $name ) ) {
			$name = (string) preg_replace( '/[\x80-\xFF]/', '?', $name );
		}
		if ( strlen( $name ) > 300 ) {
			// Cut, then drop a trailing partial UTF-8 character.
			$name = (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', substr( $name, 0, 300 ) ) . '...';
		}
		return $name;
	}
}
