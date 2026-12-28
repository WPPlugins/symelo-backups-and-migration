<?php
/**
 * A ZIP archive of existing files, streamed without building it on disk.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * "Download all" for a backup: a store-only ZIP (no compression: the files
 * are already gzip-compressed or encrypted) of files on disk, generated
 * while it is sent.
 *
 * The archive's bytes depend only on the file names, sizes, CRC-32s and one
 * fixed timestamp, so its size is known before the first byte is sent
 * (Content-Length) and any byte range can be produced again (HTTP Range,
 * resumed downloads). Each entry's CRC-32 is written in its local header,
 * before its data, so no data descriptors are needed: every unzip tool,
 * including streaming readers, can open it. The CRC-32 of a file is asked
 * from the $crc callback only when its header (or the central directory)
 * is sent; the caller caches them.
 *
 * ZIP64 records are added only where a value doesn't fit 32 bits (files of
 * 4 GiB or more, offsets past 4 GiB, more than 65,534 entries).
 *
 * Layout: [local header 1][data 1] … [local header n][data n]
 *         [central directory][ZIP64 end record + locator][end record]
 */
final class ZipStream {

	const LIMIT = 0xFFFFFFFF;

	/**
	 * Entries: name, path, size, offset, zip64 (data needs ZIP64 sizes).
	 *
	 * @var array<int, array{name: string, path: string, size: int, offset: int, zip64: bool}>
	 */
	private array $entries = array();

	/**
	 * Segments in archive order: [start, length, kind (header|data|end), entry index].
	 *
	 * @var array<int, array{0: int, 1: int, 2: string, 3: int}>
	 */
	private array $segments = array();

	/**
	 * CRC-32 callback: function ( int $index, string $path ): int.
	 *
	 * @var callable
	 */
	private $crc;

	/**
	 * CRC-32s asked so far.
	 *
	 * @var array<int, int>
	 */
	private array $crcs = array();

	private int $size         = 0;
	private int $dos_time     = 0;
	private int $dos_date     = 0;
	private bool $force_zip64 = false;
	private int $central_offset;
	private int $central_size;

	/**
	 * Constructor.
	 *
	 * @param array<int, array{name: string, path: string, size: int}> $files       Files in archive order (names: ASCII, no slashes needed).
	 * @param callable                                                 $crc         function ( int $index, string $path ): int, the file's CRC-32.
	 * @param int                                                      $time        Timestamp stored for every entry (UTC).
	 * @param bool                                                     $force_zip64 Write ZIP64 records everywhere (tests).
	 */
	public function __construct( array $files, callable $crc, int $time, bool $force_zip64 = false ) {
		$this->crc         = $crc;
		$this->force_zip64 = $force_zip64;

		$time           = max( 315532800, $time ); // DOS dates start in 1980.
		$parts          = explode( ' ', gmdate( 'Y n j G i s', $time ) );
		$this->dos_time = ( (int) $parts[3] << 11 ) | ( (int) $parts[4] << 5 ) | ( (int) $parts[5] >> 1 );
		$this->dos_date = ( ( (int) $parts[0] - 1980 ) << 9 ) | ( (int) $parts[1] << 5 ) | (int) $parts[2];

		$offset = 0;
		foreach ( array_values( $files ) as $index => $file ) {
			$entry                   = array(
				'name'   => (string) $file['name'],
				'path'   => (string) $file['path'],
				'size'   => max( 0, (int) $file['size'] ),
				'offset' => $offset,
				'zip64'  => $force_zip64 || (int) $file['size'] >= self::LIMIT,
			);
			$this->entries[ $index ] = $entry;
			$header                  = 30 + strlen( $entry['name'] ) + ( $entry['zip64'] ? 20 : 0 );
			$this->segments[]        = array( $offset, $header, 'header', $index );
			$offset                 += $header;
			$this->segments[]        = array( $offset, $entry['size'], 'data', $index );
			$offset                 += $entry['size'];
		}

		$this->central_offset = $offset;
		$central              = 0;
		foreach ( $this->entries as $entry ) {
			$central += 46 + strlen( $entry['name'] ) + self::central_extra_length( $entry, $force_zip64 );
		}
		$this->central_size = $central;
		$end                = $central + ( $this->needs_zip64_end() ? 56 + 20 : 0 ) + 22;
		$this->segments[]   = array( $offset, $end, 'end', -1 );
		$this->size         = $offset + $end;
	}

	/**
	 * Size of the whole archive in bytes.
	 */
	public function size(): int {
		return $this->size;
	}

	/**
	 * Produce bytes $start to $end (inclusive) of the archive.
	 *
	 * @param int      $start First byte.
	 * @param int      $end   Last byte.
	 * @param callable $write function ( string $bytes ): bool, false stops (client gone).
	 * @param callable $copy  function ( string $path, int $offset, int $length ): bool, writes part of a file.
	 * @return bool Whether everything was written.
	 */
	public function emit( int $start, int $end, callable $write, callable $copy ): bool {
		$end = min( $end, $this->size - 1 );
		foreach ( $this->segments as $segment ) {
			list( $seg_start, $seg_length, $kind, $index ) = $segment;
			$seg_end                                       = $seg_start + $seg_length - 1;
			if ( $seg_length <= 0 || $seg_end < $start || $seg_start > $end ) {
				continue;
			}
			$from = max( $start, $seg_start ) - $seg_start;
			$to   = min( $end, $seg_end ) - $seg_start;

			if ( 'data' === $kind ) {
				if ( ! $copy( $this->entries[ $index ]['path'], $from, $to - $from + 1 ) ) {
					return false;
				}
				continue;
			}

			$bytes = 'header' === $kind ? $this->local_header( $index ) : $this->end_records();
			if ( ! $write( (string) substr( $bytes, $from, $to - $from + 1 ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * CRC-32 of an entry (asked once).
	 *
	 * @param int $index Entry index.
	 */
	private function crc( int $index ): int {
		if ( ! isset( $this->crcs[ $index ] ) ) {
			$this->crcs[ $index ] = (int) call_user_func( $this->crc, $index, $this->entries[ $index ]['path'] ) & 0xFFFFFFFF;
		}
		return $this->crcs[ $index ];
	}

	/**
	 * Local file header of an entry.
	 *
	 * @param int $index Entry index.
	 */
	private function local_header( int $index ): string {
		$entry  = $this->entries[ $index ];
		$zip64  = $entry['zip64'];
		$size32 = $zip64 ? self::LIMIT : $entry['size'];
		$extra  = $zip64 ? pack( 'vvPP', 0x0001, 16, $entry['size'], $entry['size'] ) : '';
		return pack(
			'VvvvvvVVVvv',
			0x04034b50,
			$zip64 ? 45 : 10,
			0,
			0,
			$this->dos_time,
			$this->dos_date,
			$this->crc( $index ),
			$size32,
			$size32,
			strlen( $entry['name'] ),
			strlen( $extra )
		) . $entry['name'] . $extra;
	}

	/**
	 * Central directory and end records.
	 */
	private function end_records(): string {
		$central = '';
		foreach ( $this->entries as $index => $entry ) {
			$big_size   = $this->force_zip64 || $entry['size'] >= self::LIMIT;
			$big_offset = $this->force_zip64 || $entry['offset'] >= self::LIMIT;
			$extra      = '';
			if ( $big_size ) {
				$extra .= pack( 'PP', $entry['size'], $entry['size'] );
			}
			if ( $big_offset ) {
				$extra .= pack( 'P', $entry['offset'] );
			}
			if ( '' !== $extra ) {
				$extra = pack( 'vv', 0x0001, strlen( $extra ) ) . $extra;
			}
			$central .= pack(
				'VvvvvvvVVVvvvvvVV',
				0x02014b50,
				( 3 << 8 ) | 45,
				$big_size || $big_offset ? 45 : 10,
				0,
				0,
				$this->dos_time,
				$this->dos_date,
				$this->crc( $index ),
				$big_size ? self::LIMIT : $entry['size'],
				$big_size ? self::LIMIT : $entry['size'],
				strlen( $entry['name'] ),
				strlen( $extra ),
				0,
				0,
				0,
				0x81A40000,
				$big_offset ? self::LIMIT : $entry['offset']
			) . $entry['name'] . $extra;
		}

		$count = count( $this->entries );
		$end   = '';
		if ( $this->needs_zip64_end() ) {
			$record = $this->central_offset + $this->central_size;
			$end   .= pack( 'VPvvVVPPPP', 0x06064b50, 44, ( 3 << 8 ) | 45, 45, 0, 0, $count, $count, $this->central_size, $this->central_offset );
			$end   .= pack( 'VVPV', 0x07064b50, 0, $record, 1 );
		}
		$zip64 = $this->needs_zip64_end();
		$end  .= pack(
			'VvvvvVVv',
			0x06054b50,
			0,
			0,
			$zip64 && ( $this->force_zip64 || $count >= 0xFFFF ) ? 0xFFFF : $count,
			$zip64 && ( $this->force_zip64 || $count >= 0xFFFF ) ? 0xFFFF : $count,
			$zip64 && ( $this->force_zip64 || $this->central_size >= self::LIMIT ) ? self::LIMIT : $this->central_size,
			$zip64 && ( $this->force_zip64 || $this->central_offset >= self::LIMIT ) ? self::LIMIT : $this->central_offset,
			0
		);
		return $central . $end;
	}

	/**
	 * Whether the end of the archive needs the ZIP64 end records.
	 */
	private function needs_zip64_end(): bool {
		return $this->force_zip64 || count( $this->entries ) >= 0xFFFF || $this->central_offset >= self::LIMIT || $this->central_size >= self::LIMIT;
	}

	/**
	 * Length of an entry's ZIP64 extra field in the central directory.
	 *
	 * @param array{size: int, offset: int} $entry       Entry.
	 * @param bool                          $force_zip64 ZIP64 everywhere.
	 */
	private static function central_extra_length( array $entry, bool $force_zip64 ): int {
		$length = 0;
		if ( $force_zip64 || $entry['size'] >= self::LIMIT ) {
			$length += 16;
		}
		if ( $force_zip64 || $entry['offset'] >= self::LIMIT ) {
			$length += 8;
		}
		return $length > 0 ? $length + 4 : 0;
	}
}
