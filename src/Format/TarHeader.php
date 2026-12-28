<?php
/**
 * Tar header blocks (ustar, PAX and the GNU extensions).
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.

/**
 * Encodes and decodes 512-byte tar headers. Used by TarWriter and TarReader.
 *
 * Writing (POSIX.1-2001 "pax" interchange format, readable by GNU tar,
 * bsdtar/libarchive, Python's tarfile and 7-Zip):
 * - Names up to 100 bytes go in the ustar name field; up to 256 bytes they
 *   are split into prefix + name at a slash.
 * - Longer names get a PAX extended header ('x') with a "path" record (plus
 *   "hdrcharset=BINARY" when the name isn't valid UTF-8), and a truncated
 *   name in the ustar header.
 * - Sizes of 8 GiB and more get a PAX "size" record, and the ustar size field
 *   holds the size in GNU base-256 encoding.
 *
 * Reading accepts ustar, GNU ("ustar  ") and old v7 headers, GNU long names
 * ('L') and long link names ('K'), PAX extended ('x') and global ('g')
 * headers, octal and base-256 numbers, and unsigned or signed checksums.
 *
 * Layout of a header block (offset, length): name 0/100, mode 100/8,
 * uid 108/8, gid 116/8, size 124/12, mtime 136/12, chksum 148/8,
 * typeflag 156/1, linkname 157/100, magic 257/6, version 263/2,
 * uname 265/32, gname 297/32, devmajor 329/8, devminor 337/8,
 * prefix 345/155, padding 500/12.
 */
final class TarHeader {

	const BLOCK = 512;

	/**
	 * Archives end on a multiple of this (GNU tar's default record size).
	 */
	const RECORD = 10240;

	/**
	 * Largest size an 11-digit octal field holds (8 GiB - 1).
	 */
	const MAX_OCTAL = 8589934591;

	/**
	 * Largest accepted size of a long name or extended header's data.
	 */
	const MAX_META = 1048576;

	const TYPE_FILE      = '0';
	const TYPE_DIRECTORY = '5';
	const TYPE_PAX       = 'x';

	/**
	 * Header block(s) for one entry: a PAX extended header first when the
	 * name or size needs one, then the ustar header.
	 *
	 * @param string $name  Entry name (directories end with "/").
	 * @param string $type  Type flag (TYPE_FILE or TYPE_DIRECTORY).
	 * @param int    $size  Size of the data that follows.
	 * @param int    $mtime Modification time.
	 * @param int    $mode  Permission bits.
	 */
	public static function encode( string $name, string $type, int $size, int $mtime, int $mode ): string {
		$records = '';
		$split   = self::split( $name );

		if ( null === $split ) {
			if ( ! preg_match( '//u', $name ) ) {
				$records .= self::pax_record( 'hdrcharset', 'BINARY' );
			}
			$records .= self::pax_record( 'path', $name );
			$split    = array( '', substr( $name, 0, 100 ) );
		}
		if ( $size > self::MAX_OCTAL ) {
			$records .= self::pax_record( 'size', (string) $size );
		}

		$out = '';
		if ( '' !== $records ) {
			$base = basename( rtrim( $name, '/' ) );
			$out .= self::block( 'PaxHeader/' . substr( '' === $base ? 'entry' : $base, 0, 80 ), '', self::TYPE_PAX, strlen( $records ), $mtime, 0644 );
			$out .= $records . str_repeat( "\0", self::padding( strlen( $records ) ) );
		}

		return $out . self::block( $split[1], $split[0], $type, $size, $mtime, $mode );
	}

	/**
	 * One raw ustar header block.
	 *
	 * @param string $name   Name field (at most 100 bytes are kept).
	 * @param string $prefix Prefix field (at most 155 bytes are kept).
	 * @param string $type   Type flag.
	 * @param int    $size   Size.
	 * @param int    $mtime  Modification time.
	 * @param int    $mode   Permission bits.
	 */
	public static function block( string $name, string $prefix, string $type, int $size, int $mtime, int $mode ): string {
		if ( $size > self::MAX_OCTAL ) {
			$size_field = "\x80\0\0\0" . pack( 'J', $size );
		} else {
			$size_field = sprintf( '%011o', max( 0, $size ) ) . "\0";
		}
		$zero_number = sprintf( '%07o', 0 ) . "\0";

		$header = implode(
			'',
			array(
				self::field( $name, 100 ),
				sprintf( '%07o', $mode & 07777 ) . "\0",
				$zero_number,
				$zero_number,
				$size_field,
				sprintf( '%011o', max( 0, min( $mtime, self::MAX_OCTAL ) ) ) . "\0",
				str_repeat( ' ', 8 ),
				substr( $type, 0, 1 ),
				str_repeat( "\0", 100 ),
				"ustar\0",
				'00',
				str_repeat( "\0", 64 ),
				$zero_number,
				$zero_number,
				self::field( $prefix, 155 ),
				str_repeat( "\0", 12 ),
			)
		);

		$sum = array_sum( unpack( 'C*', $header ) );
		return substr_replace( $header, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}

	/**
	 * Decode a header block.
	 *
	 * @param string $block 512 bytes.
	 * @return array{name: string, type: string, size: int, mtime: int, mode: int, linkname: string}|null Null for a zero block (end of archive).
	 * @throws FormatException CORRUPT when the block isn't a valid header.
	 */
	public static function decode( string $block ): ?array {
		if ( self::BLOCK !== strlen( $block ) ) {
			throw new FormatException( 'The archive ends in the middle of a file header.', FormatException::CORRUPT );
		}
		if ( str_repeat( "\0", self::BLOCK ) === $block ) {
			return null;
		}

		$stored   = self::number( substr( $block, 148, 8 ) );
		$unsigned = 0;
		$signed   = 0;
		foreach ( unpack( 'C*', substr_replace( $block, str_repeat( ' ', 8 ), 148, 8 ) ) as $byte ) {
			$unsigned += $byte;
			$signed   += $byte > 127 ? $byte - 256 : $byte;
		}
		if ( $stored !== $unsigned && $stored !== $signed ) {
			throw new FormatException( 'The archive is damaged: a file header has a wrong checksum.', FormatException::CORRUPT );
		}

		$name = self::string( substr( $block, 0, 100 ) );
		if ( "ustar\0" === substr( $block, 257, 6 ) ) {
			$prefix = self::string( substr( $block, 345, 155 ) );
			if ( '' !== $prefix ) {
				$name = $prefix . '/' . $name;
			}
		}

		$size = self::number( substr( $block, 124, 12 ) );
		if ( $size < 0 ) {
			throw new FormatException( 'The archive is damaged: a file header has a negative size.', FormatException::CORRUPT );
		}

		return array(
			'name'     => $name,
			'type'     => $block[156],
			'size'     => $size,
			'mtime'    => max( 0, self::number( substr( $block, 136, 12 ) ) ),
			'mode'     => max( 0, self::number( substr( $block, 100, 8 ) ) ) & 07777,
			'linkname' => self::string( substr( $block, 157, 100 ) ),
		);
	}

	/**
	 * Parse the records of a PAX extended header ("%d %s=%s\n" each).
	 *
	 * @param string $data Data of the 'x' or 'g' entry.
	 * @return array<string, string> Keyword => value.
	 * @throws FormatException CORRUPT for malformed records.
	 */
	public static function parse_pax( string $data ): array {
		$records = array();
		$length  = strlen( $data );
		$pos     = 0;

		while ( $pos < $length ) {
			if ( "\0" === $data[ $pos ] ) {
				break;
			}
			$space = strpos( $data, ' ', $pos );
			if ( false === $space || $space - $pos > 20 || ! preg_match( '/^\d+$/', substr( $data, $pos, $space - $pos ) ) ) {
				throw new FormatException( 'The archive is damaged: an extended header is malformed.', FormatException::CORRUPT );
			}
			$record_length = (int) substr( $data, $pos, $space - $pos );
			if ( $record_length < 5 || $pos + $record_length > $length || "\n" !== $data[ $pos + $record_length - 1 ] ) {
				throw new FormatException( 'The archive is damaged: an extended header is malformed.', FormatException::CORRUPT );
			}

			$record = substr( $data, $space + 1, $pos + $record_length - $space - 2 );
			$equals = strpos( $record, '=' );
			if ( false === $equals || 0 === $equals ) {
				throw new FormatException( 'The archive is damaged: an extended header is malformed.', FormatException::CORRUPT );
			}
			$records[ substr( $record, 0, $equals ) ] = (string) substr( $record, $equals + 1 );

			$pos += $record_length;
		}

		return $records;
	}

	/**
	 * One PAX record: "<length> <key>=<value>\n", where the length counts
	 * the whole record including its own digits.
	 *
	 * @param string $key   Keyword.
	 * @param string $value Value.
	 */
	public static function pax_record( string $key, string $value ): string {
		$payload = ' ' . $key . '=' . $value . "\n";
		$length  = strlen( $payload );
		$total   = $length + strlen( (string) $length );
		$digits  = strlen( (string) $total );
		// Adding the length's own digits can add a digit (e.g. 98 + 2 = 100).
		while ( $total !== $length + $digits ) {
			$total  = $length + $digits;
			$digits = strlen( (string) $total );
		}
		return $total . $payload;
	}

	/**
	 * Bytes of zero padding after data of a given size.
	 *
	 * @param int $size Data size.
	 */
	public static function padding( int $size ): int {
		return ( self::BLOCK - $size % self::BLOCK ) % self::BLOCK;
	}

	/**
	 * Split a name into the ustar prefix and name fields.
	 *
	 * @param string $name Name.
	 * @return array{0: string, 1: string}|null Prefix and name, or null when it needs a PAX path.
	 */
	public static function split( string $name ): ?array {
		$length = strlen( $name );
		if ( $length <= 100 ) {
			return array( '', $name );
		}
		if ( $length > 256 ) {
			return null;
		}

		// The prefix is at most 155 bytes and the rest at most 100.
		$last = min( 155, $length - 2 );
		for ( $pos = max( 1, $length - 101 ); $pos <= $last; ++$pos ) {
			if ( '/' === $name[ $pos ] ) {
				return array( substr( $name, 0, $pos ), substr( $name, $pos + 1 ) );
			}
		}
		return null;
	}

	/**
	 * A numeric field: octal text or GNU base-256 binary.
	 *
	 * @param string $field Raw field.
	 * @return int The value, or -1 for negative base-256 numbers.
	 * @throws FormatException CORRUPT for invalid or too large numbers.
	 */
	public static function number( string $field ): int {
		if ( '' === $field ) {
			return 0;
		}

		$first = ord( $field[0] );
		if ( $first & 0x80 ) {
			if ( 0xFF === $first ) {
				return -1;
			}
			$value = $first & 0x7F;
			$count = strlen( $field );
			for ( $i = 1; $i < $count; ++$i ) {
				if ( $value > ( PHP_INT_MAX >> 8 ) ) {
					throw new FormatException( 'The archive is damaged: a number in a file header is too large.', FormatException::CORRUPT );
				}
				$value = ( $value << 8 ) | ord( $field[ $i ] );
			}
			return $value;
		}

		$text = trim( $field, " \0" );
		if ( '' === $text ) {
			return 0;
		}
		if ( ! preg_match( '/^[0-7]{1,21}$/', $text ) ) {
			throw new FormatException( 'The archive is damaged: a file header has an invalid number.', FormatException::CORRUPT );
		}
		return (int) octdec( $text );
	}

	/**
	 * A NUL-terminated string field.
	 *
	 * @param string $field Raw field.
	 */
	private static function string( string $field ): string {
		$nul = strpos( $field, "\0" );
		return false === $nul ? $field : substr( $field, 0, $nul );
	}

	/**
	 * Pad or cut a value to a fixed-width field.
	 *
	 * @param string $value  Value.
	 * @param int    $length Field width.
	 */
	private static function field( string $value, int $length ): string {
		return substr( str_pad( $value, $length, "\0" ), 0, $length );
	}
}
