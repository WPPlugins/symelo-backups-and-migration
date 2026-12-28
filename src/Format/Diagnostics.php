<?php
/**
 * Self-test of the backup formats on this server.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Format;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Runs without WordPress; messages are plain text and are escaped where they are shown.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.WP.AlternativeFunctions.unlink_unlink -- WordPress-independent like all of src/Format; the self-test writes and reads test files of several MB.

/**
 * Round-trips every format of the Format library on this server and reports
 * pass/fail per check. It is how this library is tested, so it is thorough:
 *
 * - blocks (plain and encrypted): write with a resume (and a simulated crash),
 *   read back, resume the reader inside and between blocks;
 * - damage: truncation, flipped bytes, reordered and duplicated frames,
 *   trailing data, wrong passwords;
 * - tar (plain and encrypted): ustar, prefix-split and PAX names, multibyte
 *   names, a large file written and extracted across many slices, a file
 *   that shrinks and one that grows while it is archived, symlinks and
 *   unreadable files, the extraction filter, modes and modification times;
 * - unsafe archives: path traversal, absolute names, links, devices, GNU long
 *   names and PAX paths that point outside the target, bad checksums and
 *   missing end markers;
 * - interoperability with PHP's own tar reader (PharData), when available;
 * - the file index, the manifest (signing, validation of unsafe values);
 * - search and replace on serialized samples;
 * - with a database: dump and import of temporary {prefix}symelo_selftest*
 *   tables with tricky data (NULL, binary, newlines, quotes, backslashes,
 *   emoji, empty strings, zero dates, a row bigger than one INSERT), resumed
 *   after every step, with a prefix change, a skipped table, a view, a
 *   truncated dump, fix_prefix_keys(), and search-replace in tables.
 *
 * Every state is passed through JSON between steps, like the job runner
 * does. Temporary files and tables are removed at the end, and the database
 * session settings are restored.
 */
final class Diagnostics {

	const PASSWORD = 'Self-test pässwörd 🔑';
	const WRONG    = 'not the password';
	const CONFIG   = "<?php\n// wp-config.php of the self-test.\ndefine( 'DB_NAME', 'example' );\n";
	const MTIME    = 1700000000;
	const OLD_URL  = 'http://old.example';
	const NEW_URL  = 'https://new.example/sub';

	private string $dir;
	private ?Db $db;
	private string $prefix;
	private bool $encryption = false;

	/**
	 * Results.
	 *
	 * @var array<int, array{check: string, ok: bool, message: string, ms: int}>
	 */
	private array $results = array();

	/**
	 * KDF parameters shared by the encrypted test files (one key derivation).
	 *
	 * @var array<string, mixed>
	 */
	private array $params = array();

	/**
	 * Use run().
	 *
	 * @param string  $dir    Private temporary folder.
	 * @param Db|null $db     Connection.
	 * @param string  $prefix Table prefix.
	 */
	private function __construct( string $dir, ?Db $db, string $prefix ) {
		$this->dir    = $dir;
		$this->db     = $db;
		$this->prefix = $prefix;
	}

	/**
	 * Run all checks.
	 *
	 * @param string  $tmp_dir      Writable folder for temporary files (a private subfolder is created and removed).
	 * @param Db|null $db           Connection for the database checks, or null to skip them.
	 * @param string  $table_prefix Table prefix for the temporary tables.
	 * @return array<int, array{check: string, ok: bool, message: string, ms: int}>
	 */
	public static function run( string $tmp_dir, ?Db $db, string $table_prefix ): array {
		$root = rtrim( $tmp_dir, '/' );
		$dir  = $root . '/symelo-selftest-' . bin2hex( random_bytes( 6 ) );
		if ( '' === $root || ! is_dir( $root ) || ! @mkdir( $dir, 0755 ) ) {
			return array(
				array(
					'check'   => 'setup',
					'ok'      => false,
					'message' => 'The temporary folder doesn\'t exist or isn\'t writable.',
					'ms'      => 0,
				),
			);
		}

		$diagnostics = new self( $dir, $db, $table_prefix );
		$diagnostics->run_all();
		return $diagnostics->results;
	}

	/**
	 * All checks in order.
	 */
	private function run_all(): void {
		$this->check( 'environment', array( $this, 'test_environment' ) );
		$this->check( 'path_guard', array( $this, 'test_path_guard' ) );
		$this->check( 'encryption', array( $this, 'test_encryption' ) );
		$this->check(
			'blocks_plain',
			function () {
				return $this->test_blocks( null );
			}
		);
		if ( $this->encryption ) {
			$this->check(
				'blocks_encrypted',
				function () {
					return $this->test_blocks( self::PASSWORD );
				}
			);
		}
		$this->check( 'blocks_damage', array( $this, 'test_damage' ) );
		$this->check(
			'tar_plain',
			function () {
				return $this->test_tar( null );
			}
		);
		if ( $this->encryption ) {
			$this->check(
				'tar_encrypted',
				function () {
					return $this->test_tar( self::PASSWORD );
				}
			);
		}
		$this->check( 'tar_unsafe', array( $this, 'test_tar_unsafe' ) );
		$this->check( 'tar_interop', array( $this, 'test_tar_interop' ) );
		$this->check( 'file_index', array( $this, 'test_file_index' ) );
		$this->check( 'manifest', array( $this, 'test_manifest' ) );
		$this->check( 'search_replace', array( $this, 'test_search_replace' ) );

		if ( null === $this->db ) {
			$this->results[] = array(
				'check'   => 'database',
				'ok'      => true,
				'message' => 'Skipped: no database connection was given.',
				'ms'      => 0,
			);
		} else {
			$this->check( 'database_dump_import', array( $this, 'test_database' ) );
			$this->check( 'search_replace_table', array( $this, 'test_search_replace_table' ) );
		}

		$this->check( 'cleanup', array( $this, 'test_cleanup' ) );
	}

	/**
	 * Run one check and record the result.
	 *
	 * @param string   $name Check name.
	 * @param callable $test Returns a message; throws on failure.
	 */
	private function check( string $name, callable $test ): void {
		$start = microtime( true );
		try {
			$message = (string) $test();
			$ok      = true;
		} catch ( \Throwable $e ) {
			$message = get_class( $e ) . ': ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')';
			$ok      = false;
		}
		$this->results[] = array(
			'check'   => $name,
			'ok'      => $ok,
			'message' => $message,
			'ms'      => (int) round( ( microtime( true ) - $start ) * 1000 ),
		);
	}

	/**
	 * PHP features the formats need.
	 */
	private function test_environment(): string {
		$zlib           = function_exists( 'inflate_init' ) && function_exists( 'inflate_get_read_len' ) && function_exists( 'gzencode' );
		$implementation = Cipher::implementation();
		$facts          = array(
			'PHP ' . PHP_VERSION . ( PHP_INT_SIZE >= 8 ? ' (64-bit)' : ' (32-bit)' ),
			'zlib ' . ( $zlib ? 'yes' : 'missing' ),
			'encryption ' . ( '' === $implementation ? 'not available' : $implementation . ' with ' . ( Cipher::has_argon2() ? 'Argon2id' : 'PBKDF2-SHA256' ) ),
			'mysqli ' . ( function_exists( 'mysqli_init' ) ? 'yes' : 'missing' ),
			'mbstring ' . ( function_exists( 'mb_strlen' ) ? 'yes' : 'missing' ),
			'PharData ' . ( class_exists( 'PharData' ) ? 'yes' : 'no' ),
			'memory_limit ' . ini_get( 'memory_limit' ),
			'max_execution_time ' . ini_get( 'max_execution_time' ),
		);

		$this->assert( $zlib, 'The PHP zlib functions (inflate_init, PHP 7.2+) are missing. ' . implode( '; ', $facts ) );
		$this->assert( PHP_INT_SIZE >= 8, 'Files over 2 GB need 64-bit PHP. ' . implode( '; ', $facts ) );
		return implode( '; ', $facts );
	}

	/**
	 * PathGuard normalisation and refusals.
	 */
	private function test_path_guard(): string {
		$cases = array(
			'a/b.txt'                            => 'a/b.txt',
			'./a//b/./c/'                        => 'a/b/c',
			'wp-content/uploads/ünï 🎉.jpg'       => 'wp-content/uploads/ünï 🎉.jpg',
			'..foo/bar..'                        => '..foo/bar..',
			'../a'                               => null,
			'a/../b'                             => null,
			'a/..'                               => null,
			'/etc/passwd'                        => null,
			'C:/Windows'                         => null,
			'c:x'                                => null,
			'a\\b'                               => null,
			"a\0b"                               => null,
			"a\nb"                               => null,
			''                                   => null,
			'.'                                  => null,
			'./'                                 => null,
			str_repeat( 'a', 256 )               => null,
			'x/' . str_repeat( 'a', 255 ) . '/y' => 'x/' . str_repeat( 'a', 255 ) . '/y',
		);
		foreach ( $cases as $input => $expected ) {
			$actual = PathGuard::relative( (string) $input );
			$this->assert( $expected === $actual, sprintf( 'relative( "%1$s" ) returned %2$s.', PathGuard::printable( (string) $input ), null === $actual ? 'null' : '"' . PathGuard::printable( $actual ) . '"' ) );
		}

		$this->assert( '/root/a/b' === PathGuard::join( '/root/', 'a/b' ), 'join() built a wrong path.' );
		foreach ( array( '../x', '/x', 'a/../../x', '' ) as $unsafe ) {
			$this->expect_error(
				static function () use ( $unsafe ) {
					PathGuard::join( '/root', $unsafe );
				},
				FormatException::UNSAFE_PATH,
				'join( "' . $unsafe . '" )'
			);
		}
		$this->expect_error(
			static function () {
				PathGuard::join( '', 'a' );
			},
			FormatException::UNSAFE_PATH,
			'join() with an empty root'
		);

		return sprintf( '%d names checked.', count( $cases ) + 6 );
	}

	/**
	 * Key derivation, header and frames.
	 */
	private function test_encryption(): string {
		Cipher::require_available();

		$this->params = Cipher::params();
		Cipher::forget_keys();
		$start = microtime( true );
		$key   = Cipher::derive( self::PASSWORD, $this->params );
		$ms    = (int) round( ( microtime( true ) - $start ) * 1000 );
		$this->assert( Cipher::KEY_LENGTH === strlen( $key ), 'The derived key has a wrong length.' );

		Cipher::forget_keys();
		$this->assert( Cipher::derive( self::PASSWORD, $this->params ) === $key, 'Key derivation isn\'t deterministic.' );
		$other         = $this->params;
		$other['salt'] = bin2hex( random_bytes( Cipher::SALT_LENGTH ) );
		$this->assert( Cipher::derive( self::PASSWORD, $other ) !== $key, 'A different salt gave the same key.' );

		$header = Cipher::header( $this->params, $key );
		$this->assert( Cipher::HEADER_LENGTH === strlen( $header['header'] ), 'The header has a wrong length.' );
		$parsed = Cipher::parse_header( $header['header'] );
		$this->assert( $parsed['file_id'] === $header['file_id'] && $parsed['ops'] === $this->params['ops'] && $parsed['mem'] === $this->params['mem'], 'The header doesn\'t parse back.' );
		$this->assert( Cipher::open( $parsed, self::PASSWORD ) === $key, 'The right password was refused.' );
		$this->expect_error(
			static function () use ( $parsed ) {
				Cipher::open( $parsed, self::WRONG );
			},
			FormatException::WRONG_PASSWORD,
			'Wrong password'
		);

		// A modified header (here the file ID) fails the password check.
		$tampered       = $header['header'];
		$tampered[40]   = chr( ord( $tampered[40] ) ^ 1 );
		$tampered_parts = Cipher::parse_header( $tampered );
		$this->expect_error(
			static function () use ( $tampered_parts ) {
				Cipher::open( $tampered_parts, self::PASSWORD );
			},
			FormatException::WRONG_PASSWORD,
			'Modified header'
		);

		$file_id = $header['file_id'];
		$frame   = Cipher::encrypt_frame( 'frame data', $key, $file_id, 5, false );
		$this->assert( Cipher::NONCE_LENGTH + 10 + Cipher::TAG_LENGTH === unpack( 'N', substr( $frame, 0, 4 ) )[1], 'The frame length field is wrong.' );
		$body = substr( $frame, 4 );
		$this->assert( 'frame data' === Cipher::decrypt_frame( $body, $key, $file_id, 5, false ), 'A frame doesn\'t decrypt.' );
		$this->assert( null === Cipher::decrypt_frame( $body, $key, $file_id, 6, false ), 'A frame decrypted with a wrong index.' );
		$this->assert( null === Cipher::decrypt_frame( $body, $key, $file_id, 5, true ), 'A frame decrypted with a wrong final flag.' );
		$this->assert( null === Cipher::decrypt_frame( $body, $key, random_bytes( 16 ), 5, false ), 'A frame decrypted with another file ID.' );
		$flipped     = $body;
		$flipped[30] = chr( ord( $flipped[30] ) ^ 1 );
		$this->assert( null === Cipher::decrypt_frame( $flipped, $key, $file_id, 5, false ), 'A modified frame decrypted.' );

		$this->encryption = true;
		return sprintf(
			'%1$s via %2$s; one key derivation took %3$d ms (%4$s).',
			Cipher::KDF_ARGON2ID === $this->params['kdf'] ? 'Argon2id' : 'PBKDF2-SHA256',
			Cipher::implementation(),
			$ms,
			Cipher::KDF_ARGON2ID === $this->params['kdf'] ? sprintf( '%d MB, %d passes', $this->params['mem'] / 1024, $this->params['ops'] ) : sprintf( '%d iterations', $this->params['ops'] )
		);
	}

	/**
	 * Block files: write with resumes, read back, resume the reader.
	 *
	 * @param string|null $password Password, or null for a plain file.
	 */
	private function test_blocks( ?string $password ): string {
		$path   = $this->dir . '/blocks-' . ( null === $password ? 'plain' : 'encrypted' ) . '.gz';
		$pieces = array( 'Hello, blocks.', random_bytes( 300000 ), $this->text( 5 * 1048576 + 12345 ) );
		for ( $i = 0; $i < 60; ++$i ) {
			$pieces[] = random_bytes( 1 + ( $i * 997 ) % 4000 );
		}
		$expected = implode( '', $pieces );

		$writer = BlockWriter::create( $path, $password, 6, null === $password ? array() : $this->params );
		$writer->write_block( $pieces[0] );
		$writer->write_block( $pieces[1] );
		$state  = $this->json( $writer->state() );
		$writer = null;

		// A crash after the state was saved: bytes written later must disappear on resume.
		file_put_contents( $path, 'garbage after the saved state', FILE_APPEND );
		$writer = BlockWriter::resume( $path, $state, $password );
		$this->assert( $writer->size() === $state['size'], 'The resumed writer has a wrong size.' );

		$count = count( $pieces );
		for ( $i = 2; $i < $count; ++$i ) {
			$writer->write_block( $pieces[ $i ] );
			if ( 30 === $i ) {
				$state  = $this->json( $writer->state() );
				$writer = BlockWriter::resume( $path, $state, $password );
			}
		}
		$writer->write_block( '' );
		$writer->finish();
		$writer->finish();
		clearstatcache();
		$size = (int) filesize( $path );
		$this->assert( $size === $writer->size(), 'The file size doesn\'t match the writer.' );

		$this->assert( $this->read_all( $path, $password ) === $expected, 'The content read back differs from what was written.' );
		$this->assert( BlockReader::is_encrypted( $path ) === ( null !== $password ), 'is_encrypted() is wrong.' );
		if ( null === $password ) {
			$this->assert( BlockReader::check_password( $path, 'anything' ), 'check_password() refused a plain file.' );
		} else {
			$this->assert( BlockReader::check_password( $path, $password ), 'check_password() refused the right password.' );
			$this->assert( ! BlockReader::check_password( $path, self::WRONG ), 'check_password() accepted a wrong password.' );
		}

		// Resume the reader in the middle of a block, at a block's end, and later.
		$reader  = new BlockReader( $path, $password );
		$offset  = 0;
		$index   = 0;
		$resumes = 0;
		while ( true ) {
			$chunk = $reader->next();
			if ( null === $chunk ) {
				break;
			}
			$length = strlen( $chunk );
			$this->assert( $length > 0 && $length <= BlockReader::CHUNK, 'A chunk has an invalid size.' );

			// 0: inside the first block; 1: at the end of a block; 3 and 10: inside later blocks.
			if ( in_array( $index, array( 0, 1, 3, 10 ), true ) ) {
				$unread   = 1 === $index ? 0 : intdiv( $length, 3 );
				$position = $this->json( $reader->position( $unread ) );
				$rest     = $this->read_all( $path, $password, $position );
				$this->assert( substr( $expected, $offset + $length - $unread ) === $rest, sprintf( 'Resuming the reader after chunk %d gave wrong content.', $index + 1 ) );
				++$resumes;
			}
			$offset += $length;
			++$index;
		}
		$this->assert( strlen( $expected ) === $offset && $reader->is_done(), 'The reader stopped early.' );

		return sprintf( '%1$d bytes in %2$d chunks (%3$d bytes on disk); writer resumed twice, reader resumed at %4$d positions.', strlen( $expected ), $index, $size, $resumes );
	}

	/**
	 * Damaged, truncated and tampered files are refused.
	 */
	private function test_damage(): string {
		$cases = 0;

		$plain  = $this->dir . '/damage.gz';
		$writer = BlockWriter::create( $plain, null, 6 );
		for ( $i = 0; $i < 3; ++$i ) {
			$writer->write_block( random_bytes( 20000 ) );
		}
		$writer->finish();
		$size = (int) filesize( $plain );

		$plain_cases = array(
			'cut inside the last block' => static function ( $data ) {
				return substr( $data, 0, -7 );
			},
			'cut in the middle'         => static function ( $data ) {
				return substr( $data, 0, (int) ( strlen( $data ) / 2 ) );
			},
			'flipped byte'              => static function ( $data ) {
				$data[ (int) ( strlen( $data ) / 2 ) ] = chr( ord( $data[ (int) ( strlen( $data ) / 2 ) ] ) ^ 0x55 );
				return $data;
			},
			'data after the end'        => static function ( $data ) {
				return $data . 'garbage';
			},
		);
		foreach ( $plain_cases as $label => $mutation ) {
			$file = $this->mutate( $plain, $mutation );
			$this->expect_error(
				function () use ( $file ) {
					$this->read_all( $file, null );
				},
				FormatException::CORRUPT,
				'Plain file, ' . $label
			);
			++$cases;
		}

		$text = $this->dir . '/not-a-backup.gz';
		file_put_contents( $text, 'Hello, this is not a backup.' );
		$this->expect_error(
			function () use ( $text ) {
				$this->read_all( $text, null );
			},
			FormatException::CORRUPT,
			'A text file'
		);
		++$cases;

		$this->expect_error(
			function () use ( $plain ) {
				$this->read_all(
					$plain,
					null,
					array(
						'o' => 0,
						's' => 10000000,
						'e' => false,
					)
				);
			},
			FormatException::CORRUPT,
			'A resume position past the block'
		);
		++$cases;

		if ( ! $this->encryption ) {
			return sprintf( '%d damaged plain files refused (encryption isn\'t available, so encrypted cases were skipped).', $cases );
		}

		$encrypted = $this->dir . '/damage.gz.enc';
		$writer    = BlockWriter::create( $encrypted, self::PASSWORD, 6, $this->params );
		for ( $i = 0; $i < 3; ++$i ) {
			$writer->write_block( random_bytes( 20000 ) );
		}
		$writer->finish();
		$frames = self::frames( (string) file_get_contents( $encrypted ) );
		$this->assert( 4 === count( $frames ), 'The encrypted file doesn\'t have 3 frames and a final frame.' );

		$encrypted_cases = array(
			'final frame missing'        => static function ( $data ) {
				return substr( $data, 0, -( Cipher::FINAL_LENGTH + 4 ) );
			},
			'cut inside a frame'         => static function ( $data ) {
				return substr( $data, 0, -100 );
			},
			'flipped byte'               => static function ( $data ) use ( $frames ) {
				$at          = $frames[1][0] + 100;
				$data[ $at ] = chr( ord( $data[ $at ] ) ^ 1 );
				return $data;
			},
			'frames swapped'             => static function ( $data ) use ( $frames ) {
				return substr( $data, 0, $frames[0][0] ) . substr( $data, $frames[1][0], $frames[1][1] ) . substr( $data, $frames[0][0], $frames[0][1] ) . substr( $data, $frames[2][0] );
			},
			'frame repeated'             => static function ( $data ) use ( $frames ) {
				return substr( $data, 0, $frames[1][0] ) . substr( $data, $frames[0][0], $frames[0][1] ) . substr( $data, $frames[1][0] );
			},
			'frame removed'              => static function ( $data ) use ( $frames ) {
				return substr( $data, 0, $frames[1][0] ) . substr( $data, $frames[2][0] );
			},
			'data after the final frame' => static function ( $data ) {
				return $data . 'garbage';
			},
		);
		foreach ( $encrypted_cases as $label => $mutation ) {
			$file = $this->mutate( $encrypted, $mutation );
			$this->expect_error(
				function () use ( $file ) {
					$this->read_all( $file, self::PASSWORD );
				},
				FormatException::CORRUPT,
				'Encrypted file, ' . $label
			);
			++$cases;
		}

		foreach ( array( self::WRONG, null ) as $password ) {
			$this->expect_error(
				function () use ( $encrypted, $password ) {
					$this->read_all( $encrypted, $password );
				},
				FormatException::WRONG_PASSWORD,
				null === $password ? 'No password' : 'Wrong password'
			);
			++$cases;
		}

		$this->expect_error(
			function () use ( $encrypted ) {
				$this->read_all(
					$encrypted,
					self::PASSWORD,
					array(
						'o' => 5,
						's' => 0,
						'e' => true,
						'f' => 0,
					)
				);
			},
			FormatException::CORRUPT,
			'A resume position inside the header'
		);
		++$cases;

		return sprintf( '%1$d damaged, truncated or tampered files refused (original sizes %2$d and %3$d bytes).', $cases, $size, (int) filesize( $encrypted ) );
	}

	/**
	 * Tar round trip with slices on both sides.
	 *
	 * @param string|null $password Password, or null for a plain archive.
	 */
	private function test_tar( ?string $password ): string {
		$suffix   = null === $password ? 'plain' : 'encrypted';
		$source   = $this->dir . '/src-' . $suffix;
		$archive  = $this->dir . '/archive-' . $suffix . ( null === $password ? '.tar.gz' : '.tar.gz.enc' );
		$expected = $this->source_tree( $source );

		touch( $source . '/wp-content/plugins/demo/demo.php', self::MTIME );

		$shrink      = $source . '/shrink.bin';
		$grow        = $source . '/grow.bin';
		$shrink_data = random_bytes( 3 * 1048576 );
		$grow_data   = random_bytes( 2 * 1048576 );
		file_put_contents( $shrink, $shrink_data );
		file_put_contents( $grow, $grow_data );
		$expected['wp-content/uploads/shrink.bin'] = hash( 'sha256', substr( $shrink_data, 0, 1572864 ) . str_repeat( "\0", 3 * 1048576 - 1572864 ) );
		$expected['wp-content/uploads/grow.bin']   = hash( 'sha256', $grow_data );
		unset( $shrink_data );

		$out = BlockWriter::create( $archive, $password, 6, null === $password ? array() : $this->params );
		$tar = new TarWriter( $out );
		$tar->add_string( 'symelo-meta/wp-config.php', self::CONFIG );
		$tar->add_directory( 'wp-content' );
		$tar->add_directory( 'wp-content/uploads/emptydir' );

		$slices = 0;
		foreach ( array_keys( $expected ) as $name ) {
			if ( 'wp-content/uploads/shrink.bin' === $name || 'wp-content/uploads/grow.bin' === $name ) {
				continue;
			}
			$slices += $this->add_in_slices( $tar, $out, $archive, $password, $source . '/' . $name, $name );
		}
		$slices += $this->add_in_slices(
			$tar,
			$out,
			$archive,
			$password,
			$shrink,
			'wp-content/uploads/shrink.bin',
			static function () use ( $shrink ) {
				$handle = fopen( $shrink, 'r+b' );
				ftruncate( $handle, 1572864 );
				fclose( $handle );
			}
		);
		$slices += $this->add_in_slices(
			$tar,
			$out,
			$archive,
			$password,
			$grow,
			'wp-content/uploads/grow.bin',
			static function () use ( $grow ) {
				file_put_contents( $grow, random_bytes( 1048576 ), FILE_APPEND );
			}
		);

		$has_link = function_exists( 'symlink' ) && @symlink( $source . '/wp-content/plugins/demo/demo.php', $source . '/link.php' );
		if ( $has_link ) {
			$this->assert( 0 === $tar->add_file( $source . '/link.php', 'wp-content/link.php', 0, INF ) && null === $tar->entry_size( 'wp-content/link.php' ), 'A symbolic link wasn\'t skipped.' );
		}
		$this->assert( 0 === $tar->add_file( $source . '/missing.txt', 'wp-content/missing.txt', 0, INF ), 'A missing file wasn\'t skipped.' );
		$this->expect_error(
			static function () use ( $tar, $source ) {
				$tar->add_file( $source . '/grow.bin', '../evil.txt', 0, INF );
			},
			FormatException::UNSAFE_PATH,
			'An unsafe entry name'
		);

		$tar->close();
		$warnings = implode( "\n", $tar->take_warnings() );
		foreach ( array( 'got smaller', 'grew', 'can\'t be read' ) as $needle ) {
			$this->assert( false !== strpos( $warnings, $needle ), 'Missing warning: ' . $needle );
		}
		if ( $has_link ) {
			$this->assert( false !== strpos( $warnings, 'symbolic link' ), 'Missing warning: symbolic link' );
		}

		// Listing.
		$listing = TarReader::open( $archive, $password )->list_entries( INF, 100000 );
		$this->assert( $listing['done'], 'Listing didn\'t reach the end.' );
		$listed = array();
		foreach ( $listing['entries'] as $entry ) {
			$listed[ $entry['name'] ] = $entry;
		}
		foreach ( array_keys( $expected ) as $name ) {
			$this->assert( isset( $listed[ $name ] ) && 'file' === $listed[ $name ]['type'], 'Not listed: ' . $name );
		}
		$this->assert( isset( $listed['symelo-meta/wp-config.php'], $listed['wp-content/uploads/emptydir'] ) && 'dir' === $listed['wp-content/uploads/emptydir']['type'], 'The listing misses entries.' );
		$this->assert( 9 * 1048576 === $listed['wp-content/uploads/big.bin']['size'] && self::MTIME === $listed['wp-content/plugins/demo/demo.php']['mtime'], 'The listing has wrong sizes or times.' );
		$this->assert( count( $listing['entries'] ) === count( $expected ) + 3, sprintf( 'The listing has %d entries instead of %d.', count( $listing['entries'] ), count( $expected ) + 3 ) );

		// Reading one file.
		$this->assert( self::CONFIG === TarReader::open( $archive, $password )->read_file( 'symelo-meta/wp-config.php', 65536 ), 'read_file() returned wrong content.' );
		$this->assert( null === TarReader::open( $archive, $password )->read_file( 'symelo-meta/none.php', 65536 ), 'read_file() found a missing file.' );

		// read_file() with a deadline that has passed: one step per call, continued from the state.
		$state = array();
		$stops = 0;
		$found = null;
		while ( null === $found ) {
			$reader = TarReader::open( $archive, $password, $state );
			try {
				$found = $reader->read_file( 'wp-content/uploads/exact-512.bin', 4096, 1.0 );
				$this->assert( null !== $found, 'read_file() with a deadline didn\'t find the file.' );
			} catch ( DeadlineException $e ) {
				$state = $this->json( $reader->state() );
				++$stops;
				$this->assert( $stops < 100000, 'read_file() doesn\'t make progress.' );
			}
			$reader = null;
		}
		$this->assert( $stops > 0 && hash( 'sha256', $found ) === $expected['wp-content/uploads/exact-512.bin'], 'read_file() with a deadline returned wrong content.' );

		// Extraction in slices, with a filter.
		$dest = $this->dir . '/extract-' . $suffix;
		mkdir( $dest, 0755 );
		$skip  = 'wp-content/uploads/skipped.txt';
		$state = $this->extract_in_slices(
			$archive,
			$password,
			$dest,
			static function ( string $name ) use ( $skip ) {
				return $skip !== $name;
			}
		);
		$this->assert( $state['slices'] > 10, 'Extraction finished in too few slices to test resuming.' );

		foreach ( $expected as $name => $hash ) {
			$file = $dest . '/' . $name;
			if ( $skip === $name ) {
				$this->assert( ! file_exists( $file ), 'The filter didn\'t skip ' . $name );
				continue;
			}
			$this->assert( is_file( $file ) && hash_file( 'sha256', $file ) === $hash, 'Wrong content after extraction: ' . PathGuard::printable( $name ) );
			$this->assert( 0644 === ( fileperms( $file ) & 0777 ), 'Wrong mode: ' . PathGuard::printable( $name ) );
		}
		clearstatcache();
		$this->assert( self::MTIME === filemtime( $dest . '/wp-content/plugins/demo/demo.php' ), 'The modification time wasn\'t restored.' );
		$this->assert( is_dir( $dest . '/wp-content/uploads/emptydir' ) && 0755 === ( fileperms( $dest . '/wp-content/uploads/emptydir' ) & 0777 ), 'An empty folder wasn\'t restored with mode 0755.' );
		$this->assert( ! file_exists( $dest . '/symelo-meta' ), 'symelo-meta was extracted.' );
		$this->assert( ! file_exists( $dest . '/wp-content/link.php' ), 'A symbolic link was extracted.' );
		$this->assert( ! $this->leftovers( $dest ) && ! $this->leftovers( $state['work'] ), 'Temporary files were left behind.' );

		return sprintf(
			'%1$d entries (%2$d bytes on disk); written in %3$d slices, extracted in %4$d slices; %5$d files restored; warnings: %6$s',
			count( $listing['entries'] ),
			(int) filesize( $archive ),
			$slices,
			$state['slices'],
			$state['entries'],
			str_replace( "\n", ' | ', $warnings )
		);
	}

	/**
	 * Hand-made archives with unsafe entries, damage and truncation.
	 */
	private function test_tar_unsafe(): string {
		$long        = 'long/' . str_repeat( 'l', 120 ) . '.txt';
		$unsafe_long = '../' . str_repeat( 'u', 120 ) . '.txt';

		$tar     = self::raw_entry( '../evil.txt', '0', 'evil' );
		$tar    .= self::raw_entry( '/abs-evil.txt', '0', 'evil' );
		$tar    .= self::raw_entry( 'safe/../../evil2.txt', '0', 'evil' );
		$tar    .= self::raw_entry( 'link-evil', '2', '' );
		$tar    .= self::raw_entry( 'hard-evil', '1', '' );
		$tar    .= self::raw_entry( 'device-evil', '3', '' );
		$tar    .= self::raw_entry( '././@LongLink', 'L', $long . "\0" ) . self::raw_entry( substr( $long, 0, 100 ), '0', 'long name' );
		$tar    .= self::raw_entry( '././@LongLink', 'L', $unsafe_long . "\0" ) . self::raw_entry( 'harmless.txt', '0', 'evil' );
		$tar    .= self::raw_entry( 'PaxHeader/evil', 'x', TarHeader::pax_record( 'path', '../pax-evil.txt' ) ) . self::raw_entry( 'pax-evil.txt', '0', 'evil' );
		$tar    .= self::raw_entry( 'symelo-meta/wp-config.php', '0', 'secret' );
		$safe_at = strlen( $tar );
		$tar    .= self::raw_entry( 'safe.txt', '0', 'safe content' );
		$entries = $tar;
		$tar    .= str_repeat( "\0", 2 * TarHeader::BLOCK );

		$root = $this->dir . '/unsafe/a/root';
		mkdir( $root, 0755, true );
		$archive = $this->dir . '/unsafe.tar.gz';
		file_put_contents( $archive, gzencode( $tar ) );

		$state = TarReader::open( $archive, null )->extract( $root, $this->work( 'unsafe' ), INF );
		$this->assert( $state['done'], 'The unsafe archive wasn\'t read to the end.' );
		$this->assert( 'safe content' === @file_get_contents( $root . '/safe.txt' ), 'The safe file wasn\'t extracted.' );
		$this->assert( 'long name' === @file_get_contents( $root . '/' . $long ), 'The GNU long name wasn\'t applied.' );
		foreach ( array( $this->dir . '/unsafe/a/evil.txt', $this->dir . '/unsafe/evil2.txt', $root . '/abs-evil.txt', $this->dir . '/unsafe/a/pax-evil.txt', $root . '/pax-evil.txt', $root . '/harmless.txt', $this->dir . '/unsafe/a/' . str_repeat( 'u', 120 ) . '.txt', $root . '/link-evil', $root . '/hard-evil', $root . '/device-evil', $root . '/symelo-meta' ) as $forbidden ) {
			$this->assert( ! file_exists( $forbidden ) && ! is_link( $forbidden ), 'Created: ' . str_replace( $this->dir, '', $forbidden ) );
		}
		$this->assert( count( $state['warnings'] ) >= 8, sprintf( 'Only %d warnings for 8 unsafe entries.', count( $state['warnings'] ) ) );

		// Large sizes: PAX size record plus base-256 in the ustar field.
		$big    = TarHeader::encode( 'big.bin', TarHeader::TYPE_FILE, 9663676416, self::MTIME, 0644 );
		$pax    = TarHeader::decode( substr( $big, 0, TarHeader::BLOCK ) );
		$record = TarHeader::parse_pax( substr( $big, TarHeader::BLOCK, $pax['size'] ) );
		$main   = TarHeader::decode( substr( $big, -TarHeader::BLOCK ) );
		$this->assert( 'x' === $pax['type'] && '9663676416' === $record['size'] && 9663676416 === $main['size'], 'Sizes over 8 GB aren\'t encoded correctly.' );

		// Damage.
		$bad_checksum                 = $tar;
		$bad_checksum[ $safe_at + 5 ] = 'X';
		$broken                       = array(
			'a wrong header checksum' => $bad_checksum,
			'a missing end marker'    => $entries,
			'data cut short'          => substr( $entries, 0, $safe_at + TarHeader::BLOCK + 4 ),
		);
		foreach ( $broken as $label => $data ) {
			$file = $this->dir . '/broken.tar.gz';
			file_put_contents( $file, gzencode( $data ) );
			$target = $this->dir . '/unsafe/broken-' . md5( $label );
			mkdir( $target, 0755, true );
			$work = $this->work( 'broken-' . md5( $label ) );
			$this->expect_error(
				static function () use ( $file, $target, $work ) {
					TarReader::open( $file, null )->extract( $target, $work, INF );
				},
				FormatException::CORRUPT,
				'An archive with ' . $label
			);
		}

		return sprintf( '%d unsafe entries skipped with warnings; 3 damaged archives refused; 9 GB sizes encoded.', count( $state['warnings'] ) );
	}

	/**
	 * Independent readers open a plain part: zlib's own gzread() (through
	 * compress.zlib://, which follows concatenated gzip members like gzip and
	 * tar -z do) for the gzip layer, then PHP's PharData for the tar layer.
	 * (PharData can't read multi-member .tar.gz files itself: PHP's
	 * zlib.inflate filter stops after the first member.)
	 */
	private function test_tar_interop(): string {
		$files  = array(
			'wp-content/plugins/demo/demo.php' => "<?php\n// Demo.\n",
			'wp-content/uploads/empty.txt'     => '',
			'wp-content/uploads/' . str_repeat( 'p', 70 ) . '/' . str_repeat( 'q', 70 ) . '.txt' => 'prefix split',
			'wp-content/uploads/large.bin'     => random_bytes( 9 * 1048576 ),
		);
		$source = $this->dir . '/interop-src';
		foreach ( $files as $name => $contents ) {
			$this->make_file( $source . '/' . $name, $contents );
		}

		$archive = $this->dir . '/interop.tar.gz';
		$out     = BlockWriter::create( $archive, null, 6 );
		$tar     = new TarWriter( $out );
		$tar->add_directory( 'wp-content' );
		foreach ( array_keys( $files ) as $name ) {
			$this->add_in_slices( $tar, $out, $archive, null, $source . '/' . $name, (string) $name );
		}
		$tar->close();

		// The gzip layer, read by zlib itself.
		$plain  = $this->dir . '/interop.tar';
		$input  = @fopen( 'compress.zlib://' . $archive, 'rb' );
		$output = fopen( $plain, 'wb' );
		$this->assert( false !== $input && false !== $output, 'compress.zlib:// isn\'t available.' );
		stream_copy_to_stream( $input, $output );
		fclose( $input );
		fclose( $output );
		$this->assert( hash_file( 'sha256', $plain ) === hash( 'sha256', $this->read_all( $archive, null ) ), 'zlib\'s gzread() and BlockReader read different content.' );
		$this->assert( 0 === (int) filesize( $plain ) % TarHeader::RECORD, 'The archive isn\'t padded to whole 10 KB records.' );

		if ( ! class_exists( 'PharData' ) ) {
			return 'zlib\'s gzread() reads the multi-block part identically; PharData isn\'t available, so the tar layer wasn\'t cross-checked.';
		}

		$path  = (string) realpath( $plain );
		$phar  = new \PharData( $path );
		$found = 0;
		foreach ( new \RecursiveIteratorIterator( $phar ) as $file ) {
			$name = substr( $file->getPathname(), strlen( 'phar://' . $path . '/' ) );
			$this->assert( array_key_exists( $name, $files ), 'PharData lists an unexpected entry: ' . PathGuard::printable( $name ) );
			$this->assert( hash( 'sha256', (string) file_get_contents( $file->getPathname() ) ) === hash( 'sha256', $files[ $name ] ), 'PharData reads wrong content for ' . PathGuard::printable( $name ) );
			++$found;
		}
		unset( $phar );
		$this->assert( count( $files ) === $found, sprintf( 'PharData found %1$d of %2$d files.', $found, count( $files ) ) );

		return sprintf( 'zlib\'s gzread() reads the multi-block part identically, and PharData lists and reads all %d files.', $found );
	}

	/**
	 * File index: write with a resume, load, stream, detect truncation.
	 */
	private function test_file_index(): string {
		$id     = '20261012-191500-full-a1b2c3';
		$path   = $this->dir . '/index.gz';
		$out    = BlockWriter::create( $path, null, 6 );
		$index  = FileIndex::writer( $out );
		$latin1 = "wp-content/uploads/latin1-\xE9.txt";
		for ( $i = 0; $i < 5000; ++$i ) {
			$index->add( 'wp-content/uploads/file-' . $i . '.jpg', $i, self::MTIME + $i, $id );
			if ( 2500 === $i ) {
				$state = $this->json( $index->state() );
				$out   = BlockWriter::resume( $path, $state['out'], null );
				$index = FileIndex::resume( $out, $state );
			}
		}
		$index->add( $latin1, 7, self::MTIME, $id );
		$index->close();

		$loaded = FileIndex::load( $path, null );
		$this->assert( 5001 === count( $loaded ), sprintf( 'The index has %d entries instead of 5001.', count( $loaded ) ) );
		$this->assert( array( 4999, self::MTIME + 4999, $id ) === $loaded['wp-content/uploads/file-4999.jpg'] && isset( $loaded[ $latin1 ] ), 'The index content is wrong.' );
		$this->assert(
			5001 === FileIndex::each(
				$path,
				null,
				static function () {
				}
			),
			'each() counted wrong.'
		);

		if ( $this->encryption ) {
			$encrypted = $this->dir . '/index.gz.enc';
			$index     = FileIndex::writer( BlockWriter::create( $encrypted, self::PASSWORD, 6, $this->params ) );
			$index->add( 'wp-config.php', 1, 2, $id );
			$index->close();
			$this->assert( array( 'wp-config.php' => array( 1, 2, $id ) ) === FileIndex::load( $encrypted, self::PASSWORD ), 'The encrypted index is wrong.' );
		}

		// Without its trailer, the index is incomplete.
		$truncated = $this->dir . '/index-truncated.gz';
		$out       = BlockWriter::create( $truncated, null, 6 );
		$index     = FileIndex::writer( $out );
		$index->add( 'a.txt', 1, 2, $id );
		$index->flush();
		$out->finish();
		$this->expect_error(
			static function () use ( $truncated ) {
				FileIndex::load( $truncated, null );
			},
			FormatException::CORRUPT,
			'An index without its trailer'
		);
		$this->expect_error(
			static function () use ( $index ) {
				$index->add( '../a.txt', 1, 2, '20261012-191500-full-a1b2c3' );
			},
			FormatException::UNSAFE_PATH,
			'An unsafe path in the index'
		);

		return 'Wrote 5001 entries with a resume, loaded and streamed them; a truncated index was refused.';
	}

	/**
	 * Manifest validation, signing and file round trip.
	 */
	private function test_manifest(): string {
		$id     = '20261012-191500-incremental-a1b2c3';
		$parent = '20261010-030000-full-zz9y8x';
		$hash   = hash( 'sha256', 'x' );
		$data   = array(
			'format'         => Manifest::FORMAT,
			'format_version' => Manifest::VERSION,
			'id'             => $id,
			'created'        => 1791818000,
			'type'           => 'incremental',
			'trigger'        => 'schedule:daily-1',
			'note'           => 'Ünïcødé note 🎉 with "quotes" / slashes',
			'parent'         => $parent,
			'chain'          => array( $parent, $id ),
			'site'           => array(
				'home'           => 'https://example.com',
				'siteurl'        => 'https://example.com',
				'abspath'        => '/var/www/html/',
				'content_dir'    => 'wp-content',
				'uploads_dir'    => 'wp-content/uploads',
				'plugins_dir'    => 'wp-content/plugins',
				'themes_dir'     => 'wp-content/themes',
				'table_prefix'   => 'wp_',
				'multisite'      => false,
				'name'           => 'Example',
				'wp_version'     => '7.1.3',
				'php_version'    => '8.3.35',
				'db_version'     => '10.11.6-MariaDB',
				'charset'        => 'utf8mb4',
				'collate'        => 'utf8mb4_unicode_ci',
				'plugin_version' => '1.0.0',
			),
			'components'     => array( 'database', 'plugins', 'themes', 'uploads', 'others' ),
			'database'       => array(
				'file'      => $id . '.database.sql.gz',
				'size'      => 123,
				'sha256'    => $hash,
				'tables'    => array(
					array(
						'name' => 'wp_posts',
						'rows' => 120,
					),
				),
				'encrypted' => false,
			),
			'files'          => array(
				'parts'     => array(
					array(
						'file'    => $id . '.files.1.tar.gz',
						'size'    => 123,
						'sha256'  => $hash,
						'entries' => 1500,
					),
				),
				'index'     => array(
					'file'   => $id . '.index.gz',
					'size'   => 1,
					'sha256' => $hash,
				),
				'count'     => 1500,
				'bytes'     => 123456789,
				'deleted'   => array( 'wp-content/uploads/old.jpg' ),
				'wp_config' => true,
				'present'   => array(
					'plugins' => array( 'wp-content/plugins/akismet', 'wp-content/plugins/hello.php' ),
					'themes'  => array( 'wp-content/themes/ünïcødé' ),
				),
			),
			'encryption'     => null,
		);

		Manifest::validate( $data, false );
		$key               = bin2hex( random_bytes( 32 ) );
		$data['signature'] = Manifest::sign( $data, $key );
		$this->assert( Manifest::verify( $data, $key ), 'A signed manifest doesn\'t verify.' );
		$this->assert( ! Manifest::verify( $data, bin2hex( random_bytes( 32 ) ) ), 'A manifest verified with another key.' );

		$reordered         = array_reverse( $data, true );
		$reordered['site'] = array_reverse( $data['site'], true );
		$this->assert( Manifest::verify( $reordered, $key ), 'The signature depends on key order.' );

		$tampered         = $data;
		$tampered['note'] = 'changed';
		$this->assert( ! Manifest::verify( $tampered, $key ), 'A modified manifest verified.' );

		$path = $this->dir . '/manifest.json';
		Manifest::write( $path, $data );
		$read = Manifest::read( $path );
		$this->assert( Manifest::verify( $read, $key ) && Manifest::canonical( $read ) === Manifest::canonical( $data ), 'The manifest changed in a write and read round trip.' );

		$invalid = array(
			'an invalid ID'                         => array( 'id' => '../../x' ),
			'an unsafe deleted path'                => array(
				'files' => array( 'deleted' => array( '../wp-config.php' ) ) + $data['files'],
			),
			'a wrong database file name'            => array(
				'database' => array( 'file' => '../../x.sql.gz' ) + $data['database'],
			),
			'a chain that doesn\'t end with the ID' => array( 'chain' => array( $id, $parent ) ),
			'encryption without .enc names'         => array( 'encryption' => array( 'files' => 'all' ) ),
			'an incremental without parent'         => array(
				'parent' => null,
				'chain'  => array( $id ),
			),
			'a missing home URL'                    => array( 'site' => array( 'home' => '' ) + $data['site'] ),
			'a string where a number belongs'       => array( 'created' => '1791818000' ),
		);
		foreach ( $invalid as $label => $change ) {
			$broken = array_merge( $data, $change );
			$this->expect_error(
				static function () use ( $broken ) {
					Manifest::validate( $broken );
				},
				FormatException::CORRUPT,
				'A manifest with ' . $label
			);
		}
		$newer = array_merge( $data, array( 'format_version' => Manifest::VERSION + 1 ) );
		$this->expect_error(
			static function () use ( $newer ) {
				Manifest::validate( $newer );
			},
			FormatException::UNSUPPORTED,
			'A manifest from a newer version'
		);

		return sprintf( 'Signed, verified, written and read; %d invalid manifests refused.', count( $invalid ) + 1 );
	}

	/**
	 * Search and replace on plain, JSON and serialized samples.
	 */
	private function test_search_replace(): string {
		$pairs = SearchReplace::url_pairs( self::OLD_URL, self::NEW_URL ) + SearchReplace::path_pairs( '/var/www/old/', '/srv/new' );
		$this->assert( count( $pairs ) >= 10, 'url_pairs() returned too few pairs.' );
		$replacer = new SearchReplace( $pairs );

		$old_https  = 'https://old.example';
		$object     = static function ( string $private_value, string $protected_value ): string {
			return 'O:3:"Foo":3:{' . self::s( "\0Foo\0priv" ) . self::s( $private_value ) . self::s( "\0*\0prot" ) . self::s( $protected_value ) . self::s( 'pub' ) . 'i:7;}';
		};
		$nested_old = self::OLD_URL;
		$nested_new = self::NEW_URL;
		for ( $i = 0; $i < 100; ++$i ) {
			$nested_old = array( $nested_old );
			$nested_new = array( $nested_new );
		}
		$reference_old      = array( 'x' => $old_https );
		$reference_old['y'] = &$reference_old['x'];
		$reference_new      = array( 'x' => self::NEW_URL );
		$reference_new['y'] = &$reference_new['x'];
		$custom             = 'C:11:"ArrayObject":21:{x:i:0;a:0:{};m:a:0:{}}';

		$cases = array(
			'plain text'            => array( 'Visit http://old.example/page and https://old.example.', 'Visit https://new.example/sub/page and https://new.example/sub.' ),
			'other hosts'           => array( 'https://old.example.com/x https://old.examples/y http://old.example-cdn.net', 'https://old.example.com/x https://old.examples/y http://old.example-cdn.net' ),
			'scheme-relative'       => array( '<img src="//old.example/a.jpg">', '<img src="//new.example/sub/a.jpg">' ),
			'JSON'                  => array( '{"u":"https:\/\/old.example\/a"}', '{"u":"https:\/\/new.example\/sub\/a"}' ),
			'URL-encoded'           => array( 'u=https%3A%2F%2Fold.example%2Fa&v=http%3a%2f%2fold.example', 'u=https%3A%2F%2Fnew.example%2Fsub%2Fa&v=https%3a%2f%2fnew.example%2fsub' ),
			'paths'                 => array( '/var/www/old/wp-content /var/www/old2/x \/var\/www\/old\/y', '/srv/new/wp-content /var/www/old2/x \/srv\/new\/y' ),
			'serialized array'      => array(
				serialize(
					array(
						'url'  => 'http://old.example/x',
						'list' => array( 1, 2.5, true, null, $old_https ),
						'n'    => 5,
					)
				),
				serialize(
					array(
						'url'  => 'https://new.example/sub/x',
						'list' => array( 1, 2.5, true, null, self::NEW_URL ),
						'n'    => 5,
					)
				),
			),
			'double-serialized'     => array( serialize( serialize( array( 'home' => $old_https ) ) ), serialize( serialize( array( 'home' => self::NEW_URL ) ) ) ),
			'object properties'     => array( $object( 'https://old.example/p', '/var/www/old/wp-content' ), $object( 'https://new.example/sub/p', '/srv/new/wp-content' ) ),
			'multibyte'             => array( serialize( array( 'title' => 'Ünïcødé 🎉 https://old.example/ü' ) ), serialize( array( 'title' => 'Ünïcødé 🎉 https://new.example/sub/ü' ) ) ),
			'references'            => array( serialize( $reference_old ), serialize( $reference_new ) ),
			'ArrayObject'           => array( serialize( new \ArrayObject( array( 'u' => $old_https ) ) ), serialize( new \ArrayObject( array( 'u' => self::NEW_URL ) ) ) ),
			'floats'                => array( serialize( array( INF, -INF, NAN, 1.0E+25, 0.1, $old_https ) ), serialize( array( INF, -INF, NAN, 1.0E+25, 0.1, self::NEW_URL ) ) ),
			'enum and Serializable' => array( 'a:3:{i:0;E:11:"Suit:Hearts";i:1;' . $custom . 'i:2;' . self::s( $old_https ) . '}', 'a:3:{i:0;E:11:"Suit:Hearts";i:1;' . $custom . 'i:2;' . self::s( self::NEW_URL ) . '}' ),
			'deep nesting'          => array( serialize( $nested_old ), serialize( $nested_new ) ),
			'whitespace around'     => array( ' ' . serialize( array( $old_https ) ) . "\n", ' ' . serialize( array( self::NEW_URL ) ) . "\n" ),
			'broken nested value'   => array( serialize( array( 'a:1:{broken https://old.example' ) ), serialize( array( 'a:1:{broken ' . self::NEW_URL ) ) ),
			'malformed serialized'  => array( 'a:1:{s:3:"url";s:99:"https://old.example";}', 'a:1:{s:3:"url";s:99:"https://old.example";}' ),
			'not serialized'        => array( 'i: think https://old.example is great', 'i: think https://new.example/sub is great' ),
		);
		foreach ( $cases as $label => $case ) {
			$actual = $replacer->replace( $case[0] );
			$this->assert( $case[1] === $actual, sprintf( 'Search and replace failed for %1$s: got %2$s', $label, PathGuard::printable( $actual ) ) );
		}

		// Running twice changes nothing, also when the new URL contains the old one.
		$staging = new SearchReplace( SearchReplace::url_pairs( 'https://example.com', 'https://example.com/staging' ) );
		$once    = $staging->replace( serialize( array( 'https://example.com/page', 'Go to https://example.com.' ) ) );
		$this->assert( serialize( array( 'https://example.com/staging/page', 'Go to https://example.com/staging.' ) ) === $once, 'Replacing with a longer URL failed.' );
		$this->assert( $staging->replace( $once ) === $once, 'Replacing twice changed the value again.' );

		return sprintf( '%d samples replaced correctly; replacing twice is harmless.', count( $cases ) + 2 );
	}

	/**
	 * Dump and import of temporary tables with tricky data.
	 */
	private function test_database(): string {
		$db = $this->db;
		$this->assert( (bool) preg_match( '/^[A-Za-z0-9_]{1,40}$/', $this->prefix ), 'The table prefix is invalid.' );

		$p          = $this->prefix;
		$t_int      = $p . 'symelo_selftest';
		$t_str      = $p . 'symelo_selftest_s';
		$t_nopk     = $p . 'symelo_selftest_n';
		$t_types    = $p . 'symelo_selftest_t';
		$t_pair     = $p . 'symelo_selftest_k';
		$view       = $p . 'symelo_selftest_v';
		$new_prefix = $p . 'symelo_selftest_x_';
		$rename     = static function ( string $table ) use ( $p, $new_prefix ): string {
			return $new_prefix . substr( $table, strlen( $p ) );
		};

		$session = DbSession::save( $db );
		try {
			$this->drop_selftest_tables();
			$db->execute( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
			DbSession::use_utf8mb4( $db );

			$db->execute( "CREATE TABLE %i (`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `txt` longtext NULL, `vc` varchar(191) NOT NULL DEFAULT '', `bin` longblob NULL, `num` int(11) NULL, `price` decimal(12,2) NULL, `flt` double NULL, `flag` bit(8) NULL, `kind` enum('a','b','c') NULL, `dt` datetime NULL, PRIMARY KEY (`id`), KEY `vc` (`vc`)) DEFAULT CHARSET=utf8mb4", array( $t_int ) );
			$db->execute( 'CREATE TABLE %i (`k` varchar(64) NOT NULL, `val` text NULL, PRIMARY KEY (`k`)) DEFAULT CHARSET=utf8mb4', array( $t_str ) );
			$db->execute( 'CREATE TABLE %i (`a` int(11) NULL, `b` text NULL) DEFAULT CHARSET=utf8mb4', array( $t_nopk ) );
			$db->execute( 'CREATE TABLE %i (`grp` varchar(20) NOT NULL, `num` int(11) NOT NULL, `at` timestamp NULL DEFAULT NULL, PRIMARY KEY (`grp`, `num`)) DEFAULT CHARSET=utf8mb4', array( $t_pair ) );
			// One column of every common type.
			$db->execute( "CREATE TABLE %i (`id` int(11) NOT NULL, `ti` tinyint(4) NULL, `si` smallint(6) NULL, `mi` mediumint(9) NULL, `bi` bigint(20) NULL, `bu` bigint(20) unsigned NULL, `de` decimal(30,10) NULL, `fl` float NULL, `do` double NULL, `bt1` bit(1) NULL, `bt64` bit(64) NULL, `dt` date NULL, `dtm` datetime NULL, `ts` timestamp NULL DEFAULT NULL, `tm` time NULL, `yr` year NULL, `ch` char(10) NULL, `vc` varchar(100) NULL, `tt` tinytext NULL, `mt` mediumtext NULL, `bn` binary(4) NULL, `vb` varbinary(16) NULL, `tb` tinyblob NULL, `en` enum('a','b') NULL, `st` set('x','y','z') NULL, `pt` point NULL, PRIMARY KEY (`id`)) DEFAULT CHARSET=utf8mb4", array( $t_types ) );
			$has_view = true;
			try {
				$db->execute( 'CREATE VIEW %i AS SELECT `id`, `vc` FROM %i', array( $view, $t_int ) );
			} catch ( FormatException $e ) {
				$has_view = false;
			}

			$packet = $db->max_packet();
			$big    = (int) min( 1572864, $packet / 4 );
			$blob   = (int) min( 307200, $packet / 8 );
			$bytes  = '';
			for ( $i = 0; $i < 256; ++$i ) {
				$bytes .= chr( $i );
			}

			$columns = array( 'id', 'txt', 'vc', 'bin', 'num', 'price', 'flt', 'flag', 'kind', 'dt' );
			$rows    = array(
				array( '0', "Row zero\n", 'zero', null, '0', null, null, null, null, null ),
				array( null, null, '', null, null, null, null, null, null, null ),
				array( null, "line1\nline2\r\nline3\ttab\0nul\x1a", "quote ' double \" backtick ` backslash \\ end\\", $bytes, '-2147483648', '1234567890.12', '1.5', "\xA5", 'b', '2026-10-12 19:15:00' ),
				array( null, 'Emoji 🎉 ünïcødé 漢字 ✓', '😀', '', '0', '0.00', '-0.25', "\x00", 'a', '0000-00-00 00:00:00' ),
				array( null, '', '', '', null, null, null, null, null, null ),
				array( null, "x');\nDROP TABLE `" . $t_int . "`; --\n-- symelo:complete\n", ';', "\n;\n", '7', null, null, null, 'c', null ),
				array( null, $this->text( $big ), 'big', random_bytes( $blob ), null, null, null, null, null, null ),
			);
			for ( $i = 0; $i < 2500; ++$i ) {
				$rows[] = array( null, 'row ' . $i . ' ' . str_repeat( 'x', $i % 50 ), 'k' . $i, null, (string) $i, null, (string) ( $i / 4 ), null, null, '2026-01-01 00:00:00' );
			}
			$this->insert( $t_int, $columns, $rows, array( 'bin', 'flag' ) );

			$rows = array( array( "it's", 'quote in the key' ) );
			for ( $i = 0; $i < 300; ++$i ) {
				$rows[] = array( $i < 250 ? sprintf( 'key-%04d', $i ) : 'ключ-' . $i, 'value ' . $i );
			}
			$this->insert( $t_str, array( 'k', 'val' ), $rows );

			$rows = array();
			for ( $i = 0; $i < 700; ++$i ) {
				$rows[] = array( (string) ( $i % 7 ), 'text ' . ( $i % 13 ) );
			}
			$this->insert( $t_nopk, array( 'a', 'b' ), $rows );

			// A key of two columns, longer than one chunk per group.
			$rows = array();
			for ( $i = 0; $i < 1200; ++$i ) {
				$rows[] = array( array( 'b', 'A', 'É' )[ $i % 2 + ( $i > 1100 ? 1 : 0 ) ], (string) ( 600 - $i ), '2026-07-01 12:00:00' );
			}
			$this->insert( $t_pair, array( 'grp', 'num', 'at' ), $rows );

			$this->insert(
				$t_types,
				array( 'id', 'ti', 'si', 'mi', 'bi', 'bu', 'de', 'fl', 'do', 'bt1', 'bt64', 'dt', 'dtm', 'ts', 'tm', 'yr', 'ch', 'vc', 'tt', 'mt', 'bn', 'vb', 'tb', 'en', 'st' ),
				array(
					array( '1', '-128', '-32768', '-8388608', '-9223372036854775808', '18446744073709551615', '-12345678901234567890.0123456789', '1.5', '-1.25e-300', "\x01", str_repeat( "\xFF", 8 ), '2026-10-12', '2026-10-12 19:15:00', '2026-10-12 19:15:00', '-838:59:59', '2026', 'ab', "Ünïcødé 🎉 'q' \"d\" \\b", 'tiny', "multi\nline", "\x00\x01\x02\x03", "\x00\xFF", "\x80\x81", 'b', 'x,z' ),
					array( '2', '0', '0', '0', '0', '0', '0', '0', '0', "\x00", "\x00", '0000-00-00', '0000-00-00 00:00:00', null, '00:00:00', '0000', '', '', '', '', '', '', '', 'a', '' ),
					array( '3', null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null, null ),
				),
				array( 'bt1', 'bt64', 'bn', 'vb', 'tb' )
			);
			$geometry = false;
			foreach ( array( 'ST_GeomFromText', 'GeomFromText' ) as $function ) {
				try {
					$db->execute( 'UPDATE %i SET `pt` = ' . $function . '(%s) WHERE `id` = 1', array( $t_types, 'POINT(1.5 -2.25)' ) );
					$geometry = true;
					break;
				} catch ( FormatException $e ) {
					continue;
				}
			}

			// Every value of every table, compared column by column after each import.
			$keys   = array(
				$t_int   => 'id',
				$t_str   => 'k',
				$t_nopk  => null,
				$t_types => 'id',
				$t_pair  => null,
			);
			$before = array();
			foreach ( $keys as $table => $key ) {
				$before[ $table ] = $this->snapshot( $table, $key );
			}

			// Tables as tables() lists them; self-test tables are never listed.
			foreach ( Dumper::tables( $db, $p, 'prefix', array() ) as $listed ) {
				$this->assert( false === strpos( $listed['name'], Dumper::SELFTEST_MARK ), 'tables() lists a self-test table.' );
			}
			$tables = array(
				array(
					'name' => $t_int,
					'type' => 'table',
					'rows' => 2507,
				),
				$t_str,
				array(
					'name' => $t_nopk,
					'type' => 'table',
					'rows' => 700,
				),
				array(
					'name' => $t_types,
					'type' => 'table',
					'rows' => 3,
				),
				$t_pair,
			);
			if ( $has_view ) {
				array_unshift(
					$tables,
					array(
						'name' => $view,
						'type' => 'view',
						'rows' => 0,
					)
				);
			}

			// Dump, resumed after every step.
			$dump   = $this->dir . '/dump.sql.gz';
			$result = $this->dump( $dump, null, $tables, 0.0 );
			$this->assert( $result['slices'] > 10, 'The dump finished in too few slices to test resuming.' );
			$this->check_dump_text( $this->read_all( $dump, null ), count( $tables ) );

			// Import over the original tables.
			$this->drop_selftest_tables();
			$import = $this->import(
				$dump,
				null,
				array(
					'old_prefix' => $p,
					'new_prefix' => $p,
				)
			);
			$this->assert( $import['slices'] > 10, 'The import finished in too few slices to test resuming.' );
			foreach ( $before as $table => $snapshot ) {
				$this->compare( $snapshot, $this->snapshot( $table, $keys[ $table ] ), $table, 'dump and import' );
			}
			if ( $has_view ) {
				$this->assert( '2507' === $db->value( 'SELECT COUNT(*) FROM %i', array( $view ) ), 'The view wasn\'t restored.' );
			}

			// A slice that dies after running more statements than its saved state shows, with and
			// without the checkpoint. Both times the table is imported again from its start.
			foreach ( array( true, false ) as $use_checkpoint ) {
				$this->drop_selftest_tables();
				$this->import_with_crash(
					$dump,
					array(
						'old_prefix' => $p,
						'new_prefix' => $p,
					),
					$t_int,
					$use_checkpoint
				);
				foreach ( $before as $table => $snapshot ) {
					$this->compare( $snapshot, $this->snapshot( $table, $keys[ $table ] ), $table, $use_checkpoint ? 'interrupted import, with checkpoint' : 'interrupted import, without checkpoint' );
				}
			}

			// Encrypted (when available) dump, imported with a new prefix and a skipped table.
			$password = $this->encryption ? self::PASSWORD : null;
			$second   = $this->dir . '/dump-2.sql.gz';
			$this->dump( $second, $password, $tables, INF );
			$import = $this->import(
				$second,
				$password,
				array(
					'old_prefix'  => $p,
					'new_prefix'  => $new_prefix,
					'skip_tables' => array( $t_nopk ),
				)
			);
			foreach ( array( $t_int, $t_str, $t_types ) as $table ) {
				$this->compare( $before[ $table ], $this->snapshot( $rename( $table ), $keys[ $table ] ), $rename( $table ), 'import with a new prefix' );
			}
			$this->assert( ! $this->table_exists( $rename( $t_nopk ) ), 'A skipped table was imported.' );
			if ( $has_view ) {
				$definition = (string) ( $db->rows( 'SHOW CREATE VIEW %i', array( $rename( $view ) ) )[0]['Create View'] ?? '' );
				$this->assert( false !== strpos( $definition, Dumper::quote( $rename( $t_int ) ) ), 'The view doesn\'t use the renamed table.' );
			}

			// A dump without its end marker is refused (after importing what it has).
			$lines  = explode( "\n", $this->read_all( $dump, null ) );
			$lines  = array_values(
				array_filter(
					$lines,
					static function ( $line ) {
						return Dumper::FOOTER !== $line;
					}
				)
			);
			$cut    = $this->dir . '/dump-truncated.sql.gz';
			$writer = BlockWriter::create( $cut, null, 6 );
			$writer->write_block( implode( "\n", $lines ) );
			$writer->finish();
			$this->expect_error(
				function () use ( $cut, $p, $new_prefix ) {
					$this->import(
						$cut,
						null,
						array(
							'old_prefix' => $p,
							'new_prefix' => $new_prefix,
						)
					);
				},
				FormatException::CORRUPT,
				'A dump without its end marker'
			);

			$prefix_keys = $this->test_prefix_keys( $p, $new_prefix );

			return sprintf(
				'%1$d rows in 5 tables (every column type%8$s)%2$s, compared column by column: dumped in %3$d slices (%4$d statements), imported in %5$d slices; interrupted imports recovered with and without a checkpoint; import with a new prefix, a skipped table and %6$s; truncated dump refused; %7$s',
				2507 + 301 + 700 + 3 + 1200,
				$has_view ? ' and a view' : ' (no view: CREATE VIEW isn\'t allowed)',
				$result['slices'],
				$result['statements'],
				$import['slices'],
				$this->encryption ? 'encryption' : 'no encryption',
				$prefix_keys,
				$geometry ? ', geometry included' : ', without geometry: the server has no GeomFromText'
			);
		} finally {
			$this->drop_selftest_tables();
			DbSession::restore( $db, $session );
		}
	}

	/**
	 * SqlImporter::fix_prefix_keys() on temporary options and usermeta tables.
	 *
	 * @param string $old_prefix Old prefix.
	 * @param string $new_prefix New prefix (extends the old one, the harder case).
	 */
	private function test_prefix_keys( string $old_prefix, string $new_prefix ): string {
		$db       = $this->db;
		$options  = $new_prefix . 'options';
		$options2 = $new_prefix . '2_options';
		$usermeta = $new_prefix . 'usermeta';

		foreach ( array( $options, $options2 ) as $table ) {
			$db->execute( 'CREATE TABLE %i (`option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `option_name` varchar(191) NOT NULL, `option_value` longtext NOT NULL, PRIMARY KEY (`option_id`), UNIQUE KEY `option_name` (`option_name`)) DEFAULT CHARSET=utf8mb4', array( $table ) );
		}
		$db->execute( 'CREATE TABLE %i (`umeta_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `user_id` bigint(20) unsigned NOT NULL, `meta_key` varchar(255) NULL, `meta_value` longtext NULL, PRIMARY KEY (`umeta_id`)) DEFAULT CHARSET=utf8mb4', array( $usermeta ) );
		$this->insert( $new_prefix . 'options', array( 'option_name', 'option_value' ), array( array( $old_prefix . 'user_roles', 'roles' ), array( 'siteurl', 'x' ) ) );
		$this->insert( $new_prefix . '2_options', array( 'option_name', 'option_value' ), array( array( $old_prefix . '2_user_roles', 'roles 2' ) ) );
		$this->insert(
			$new_prefix . 'usermeta',
			array( 'user_id', 'meta_key', 'meta_value' ),
			array(
				array( '1', $old_prefix . 'capabilities', 'a:0:{}' ),
				array( '1', $old_prefix . '2_capabilities', 'a:0:{}' ),
				array( '1', 'nickname', 'admin' ),
				array( '1', strtoupper( $old_prefix ) . 'upper', 'x' ),
				array( '1', null, 'null key' ),
			)
		);

		SqlImporter::fix_prefix_keys( $db, $old_prefix, $new_prefix );
		SqlImporter::fix_prefix_keys( $db, $old_prefix, $new_prefix );

		$this->assert( 'roles' === $db->value( 'SELECT option_value FROM %i WHERE option_name = %s', array( $options, $new_prefix . 'user_roles' ) ), 'user_roles wasn\'t renamed.' );
		$this->assert( 'roles 2' === $db->value( 'SELECT option_value FROM %i WHERE option_name = %s', array( $options2, $new_prefix . '2_user_roles' ) ), 'A subsite\'s user_roles wasn\'t renamed.' );
		$keys = array_column( $db->rows( 'SELECT meta_key FROM %i ORDER BY umeta_id', array( $usermeta ) ), 'meta_key' );
		$this->assert( array( $new_prefix . 'capabilities', $new_prefix . '2_capabilities', 'nickname', strtoupper( $old_prefix ) . 'upper', null ) === $keys, 'Usermeta keys were renamed wrongly: ' . PathGuard::printable( (string) json_encode( $keys ) ) );

		return 'prefixed option and usermeta keys renamed (twice, without double renaming).';
	}

	/**
	 * Search and replace in tables.
	 */
	private function test_search_replace_table(): string {
		$db       = $this->db;
		$table    = $this->prefix . 'symelo_selftest_r';
		$compound = $this->prefix . 'symelo_selftest_c';
		$no_key   = $this->prefix . 'symelo_selftest_n';
		$session  = DbSession::save( $db );

		try {
			$this->drop_selftest_tables();
			$db->execute( 'CREATE TABLE %i (`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `txt` longtext NULL, `vc` varchar(30) NULL, `guid` varchar(255) NULL, `kind` enum(\'a\',\'b\') NULL, PRIMARY KEY (`id`)) DEFAULT CHARSET=utf8mb4', array( $table ) );
			$db->execute( 'CREATE TABLE %i (`a` int(11) NOT NULL, `b` varchar(20) NOT NULL, `txt` text NULL, PRIMARY KEY (`a`, `b`)) DEFAULT CHARSET=utf8mb4', array( $compound ) );
			$db->execute( 'CREATE TABLE %i (`txt` text NULL) DEFAULT CHARSET=utf8mb4', array( $no_key ) );

			$rows     = array();
			$expected = 0;
			for ( $i = 0; $i < 1200; ++$i ) {
				$has       = 0 === $i % 2;
				$txt       = $has ? ( 0 === $i % 4 ? serialize(
					array(
						'u' => self::OLD_URL . '/p' . $i,
						'e' => '🎉',
					)
				) : 'See ' . self::OLD_URL . '/p' . $i ) : 'Nothing ' . $i;
				$rows[]    = array( $txt, null, self::OLD_URL . '/g' . $i, 'a' );
				$expected += $has ? 1 : 0;
			}
			$rows[] = array( null, self::OLD_URL, null, null );
			$rows[] = array( null, self::OLD_URL . '/abcd', null, null );
			$rows[] = array( null, self::OLD_URL . '/abcdefgh', null, null );
			$this->insert( $table, array( 'txt', 'vc', 'guid', 'kind' ), $rows );
			$expected += 2;

			$rows = array();
			for ( $i = 0; $i < 300; ++$i ) {
				$rows[] = array( (string) ( $i % 10 ), 'b-' . $i, 0 === $i % 3 ? self::OLD_URL : 'none' );
			}
			$this->insert( $compound, array( 'a', 'b', 'txt' ), $rows );
			$this->insert( $no_key, array( 'txt' ), array( array( self::OLD_URL ), array( self::OLD_URL ), array( 'none' ) ) );

			$replacer = new SearchReplace( SearchReplace::url_pairs( self::OLD_URL, self::NEW_URL ) );
			$slices   = 0;
			$state    = array();
			do {
				$state = $this->json( $replacer->run_table( $db, $table, $state, 0.0, array( 'guid' ) ) );
				++$slices;
				$this->assert( $slices < 100000, 'Search and replace doesn\'t make progress.' );
			} while ( empty( $state['done'] ) );

			$this->assert( 1203 === $state['rows'] && $expected === $state['changed'], sprintf( 'Search and replace read %1$d rows and changed %2$d (expected 1203 and %3$d).', $state['rows'], $state['changed'], $expected ) );
			$this->assert( 1 === count( $state['warnings'] ), 'A too long value wasn\'t reported.' );
			$this->assert(
				serialize(
					array(
						'u' => self::NEW_URL . '/p0',
						'e' => '🎉',
					)
				) === $db->value( 'SELECT txt FROM %i WHERE id = 1', array( $table ) ),
				'A serialized value wasn\'t replaced correctly.'
			);
			$this->assert( '0' === $db->value( 'SELECT COUNT(*) FROM %i WHERE guid NOT LIKE %s', array( $table, self::like( self::OLD_URL . '/' ) . '%' ) ), 'A skipped column was changed.' );
			$this->assert( self::OLD_URL . '/abcdefgh' === $db->value( 'SELECT vc FROM %i WHERE vc LIKE %s', array( $table, '%' . self::like( 'abcdefgh' ) ) ), 'A too long value was changed.' );

			$state = $replacer->run_table( $db, $compound, array(), INF );
			$this->assert( 300 === $state['rows'] && 100 === $state['changed'], 'Search and replace on a table with a compound key failed.' );
			$again = $replacer->run_table( $db, $compound, array(), INF );
			$this->assert( 0 === $again['changed'], 'Running search and replace twice changed rows again.' );

			$state = $replacer->run_table( $db, $no_key, array(), INF );
			$this->assert( $state['done'] && ! $state['warnings'] && 2 === $state['changed'] && '0' === $db->value( 'SELECT COUNT(*) FROM %i WHERE txt LIKE %s', array( $no_key, '%' . self::like( 'old.example' ) . '%' ) ), 'A table without a primary key wasn\'t updated by value.' );
			$dry = ( new SearchReplace( SearchReplace::url_pairs( self::NEW_URL, self::OLD_URL ) ) )->run_table( $db, $no_key, array(), INF, array(), array( 'dry_run' => true ) );
			$this->assert( 2 === $dry['changed'] && '2' === $db->value( 'SELECT COUNT(*) FROM %i WHERE txt LIKE %s', array( $no_key, '%' . self::like( 'new.example' ) . '%' ) ), 'A dry run changed rows or counted them wrong.' );

			return sprintf( 'Updated %1$d of 1203 rows in %2$d slices (one too long value skipped, guid kept); compound keys work; tables without a primary key are updated by value; dry runs only count.', $expected, $slices );
		} finally {
			$this->drop_selftest_tables();
			DbSession::restore( $db, $session );
		}
	}

	/**
	 * Remove the temporary folder.
	 */
	private function test_cleanup(): string {
		$this->remove( $this->dir );
		clearstatcache();
		$this->assert( ! file_exists( $this->dir ), 'The temporary folder couldn\'t be removed.' );
		if ( null !== $this->db ) {
			$this->drop_selftest_tables();
			$this->assert( ! $this->selftest_tables(), 'Temporary tables couldn\'t be removed.' );
		}
		return 'Temporary files' . ( null !== $this->db ? ' and tables' : '' ) . ' removed.';
	}

	/**
	 * Dump tables, resuming after every step when $deadline is 0.
	 *
	 * @param string            $path     Dump file.
	 * @param string|null       $password Password.
	 * @param array<int, mixed> $tables   Tables.
	 * @param float             $deadline 0.0 for one step per slice, INF for one slice.
	 * @return array<string, mixed> Final state plus slices.
	 */
	private function dump( string $path, ?string $password, array $tables, float $deadline ): array {
		$out    = BlockWriter::create( $path, $password, 6, null === $password ? array() : $this->params );
		$state  = array();
		$slices = 0;
		while ( true ) {
			$dumper = new Dumper(
				$this->db,
				$out,
				$tables,
				$this->prefix,
				array(
					'chunk_rows'      => 400,
					'statement_bytes' => 65536,
				)
			);
			$state  = $this->json( $dumper->run( $state, $deadline ) );
			$dumper = null;
			++$slices;
			if ( ! empty( $state['done'] ) ) {
				break;
			}
			$this->assert( $slices < 100000, 'The dump doesn\'t make progress.' );
			$out = BlockWriter::resume( $path, $state['out'], $password );
		}
		$this->assert( empty( $state['warnings'] ), 'The dump reported warnings: ' . implode( ' ', (array) $state['warnings'] ) );
		$state['slices'] = $slices;
		return $state;
	}

	/**
	 * Import a dump in slices (one line per slice).
	 *
	 * @param string               $path     Dump file.
	 * @param string|null          $password Password.
	 * @param array<string, mixed> $options  Importer options.
	 * @return array<string, mixed> Final state plus slices.
	 */
	private function import( string $path, ?string $password, array $options ): array {
		$state  = array();
		$slices = 0;
		do {
			$importer = SqlImporter::open( $this->db, $path, $password, $options, $state );
			$state    = $this->json( $importer->run( $state, 0.0 ) );
			$importer = null;
			++$slices;
			$this->assert( $slices < 100000, 'The import doesn\'t make progress.' );
		} while ( empty( $state['done'] ) );
		$this->assert( empty( $state['warnings'] ), 'The import reported warnings: ' . implode( ' ', (array) $state['warnings'] ) );
		$state['slices'] = $slices;
		return $state;
	}

	/**
	 * Import in slices of one line, simulating a slice that dies after it ran
	 * the statements of three more slices: the importer is given the state
	 * saved before that slice (the checkpoint state, or without a checkpoint
	 * the previous result) and must import the table again from its start.
	 *
	 * @param string               $path           Dump file (plain).
	 * @param array<string, mixed> $options        Importer options.
	 * @param string               $table          Table in which the slice dies.
	 * @param bool                 $use_checkpoint Whether to use run()'s checkpoint.
	 * @return array<string, mixed> Final state.
	 */
	private function import_with_crash( string $path, array $options, string $table, bool $use_checkpoint ): array {
		$state   = array();
		$slices  = 0;
		$seen    = 0;
		$rewind  = null;
		$replay  = -1;
		$crashed = false;
		do {
			$saved    = null;
			$previous = $state;
			$importer = SqlImporter::open( $this->db, $path, null, $options, $state );
			$callback = null;
			if ( $use_checkpoint ) {
				$callback = function ( array $checkpoint ) use ( &$saved ) {
					$saved = $this->json( $checkpoint );
				};
				$result   = $importer->run( $state, 0.0, $callback );
				$this->assert( is_array( $saved ) && ! empty( $saved['in_slice'] ), 'The checkpoint wasn\'t called.' );
			} else {
				$result = $importer->run( $state, 0.0 );
			}
			$result   = $this->json( $result );
			$importer = null;
			++$slices;
			$this->assert( $slices < 100000, 'The import doesn\'t make progress.' );

			if ( null === $rewind && $table === $result['table'] && ++$seen >= 5 ) {
				$rewind = $use_checkpoint ? $saved : $previous;
				$replay = $slices + 3;
			}
			if ( $slices === $replay ) {
				// The slice that started from $rewind "died" here, after running everything up to now.
				$state   = $rewind;
				$replay  = -1;
				$crashed = true;
				continue;
			}
			$state = $result;
		} while ( empty( $state['done'] ) );

		$this->assert( $crashed, 'The simulated crash didn\'t happen.' );
		$this->assert( 1 === count( $state['warnings'] ) && false !== strpos( (string) $state['warnings'][0], 'imported again' ), 'The interrupted import wasn\'t reported: ' . implode( ' ', (array) $state['warnings'] ) );
		return $state;
	}

	/**
	 * Check the dump's text format.
	 *
	 * @param string $text   Dump text.
	 * @param int    $tables Number of tables and views.
	 */
	private function check_dump_text( string $text, int $tables ): void {
		$lines = explode( "\n", rtrim( $text, "\n" ) );
		$this->assert( Dumper::HEADER === $lines[0] && '-- prefix: ' . $this->prefix === $lines[1], 'The dump header is wrong.' );
		$this->assert( array( 'SET NAMES utf8mb4;', 'SET foreign_key_checks = 0;', "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';", "SET time_zone = '+00:00';" ) === array_slice( $lines, 2, 4 ), 'The dump\'s SET statements are wrong.' );
		$this->assert( Dumper::FOOTER === end( $lines ), 'The dump doesn\'t end with the completion marker.' );

		$footers  = 0;
		$sections = 0;
		foreach ( $lines as $line ) {
			if ( Dumper::FOOTER === $line ) {
				++$footers;
			} elseif ( 0 === strpos( $line, '-- table: ' ) || 0 === strpos( $line, '-- view: ' ) ) {
				++$sections;
			} elseif ( 0 !== strpos( $line, '-- ' ) ) {
				$this->assert( ';' === substr( $line, -1 ), 'A dump line isn\'t a complete statement: ' . PathGuard::printable( substr( $line, 0, 80 ) ) );
			}
		}
		$this->assert( 1 === $footers && $tables === $sections, 'The dump has a wrong number of sections or markers.' );
	}

	/**
	 * Insert rows with a prepared query (null => NULL; columns in $hex go in
	 * as UNHEX() of their hex).
	 *
	 * @param string                        $table   Table.
	 * @param string[]                      $columns Columns.
	 * @param array<int, array<int, mixed>> $rows    Rows.
	 * @param string[]                      $hex     Binary columns.
	 */
	private function insert( string $table, array $columns, array $rows, array $hex = array() ): void {
		$prefix = 'INSERT INTO %i (' . implode( ',', array_fill( 0, count( $columns ), '%i' ) ) . ') VALUES ';
		$start  = array_merge( array( $table ), array_values( $columns ) );
		$values = array();
		$args   = $start;
		$size   = 0;
		foreach ( $rows as $row ) {
			$parts = array();
			foreach ( $columns as $i => $column ) {
				$value = $row[ $i ];
				if ( null === $value ) {
					$parts[] = 'NULL';
				} elseif ( in_array( $column, $hex, true ) ) {
					$parts[] = 'UNHEX(%s)';
					$args[]  = bin2hex( (string) $value );
					$size   += 2 * strlen( (string) $value );
				} else {
					$parts[] = '%s';
					$args[]  = (string) $value;
					$size   += strlen( (string) $value );
				}
			}
			$values[] = '(' . implode( ',', $parts ) . ')';
			if ( $size > 262144 ) {
				$this->db->execute( $prefix . implode( ',', $values ), $args );
				$values = array();
				$args   = $start;
				$size   = 0;
			}
		}
		if ( $values ) {
			$this->db->execute( $prefix . implode( ',', $values ), $args );
		}
	}

	/**
	 * Text with the wildcards of LIKE escaped.
	 *
	 * @param string $text Text.
	 */
	private static function like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * Every value of a table by primary key (or row number), with binary,
	 * bit and geometry columns as HEX() from the server.
	 *
	 * @param string      $table Table.
	 * @param string|null $key   Primary key column, or null to order by all columns.
	 * @return array{types: array<string, string>, key: string|null, rows: array<string, array<string, string|null>>}
	 */
	private function snapshot( string $table, ?string $key ): array {
		$types  = array();
		$select = array();
		$args   = array();
		foreach ( $this->db->rows( 'SHOW FULL COLUMNS FROM %i', array( $table ) ) as $column ) {
			$name           = (string) $column['Field'];
			$types[ $name ] = (string) $column['Type'];
			if ( preg_match( Dumper::HEX_TYPES, $types[ $name ] ) || preg_match( Dumper::BIT_TYPES, $types[ $name ] ) ) {
				$select[] = 'HEX(%i) AS %i';
				$args[]   = $name;
			} else {
				$select[] = '%i';
			}
			$args[] = $name;
		}
		$args[] = $table;
		$order  = null === $key ? array_map( 'strval', array_keys( $types ) ) : array( $key );
		$args   = array_merge( $args, $order );

		$rows = array();
		foreach ( $this->db->rows( 'SELECT ' . implode( ',', $select ) . ' FROM %i ORDER BY ' . implode( ',', array_fill( 0, count( $order ), '%i' ) ), $args ) as $index => $row ) {
			$rows[ null === $key ? (string) $index : (string) $row[ $key ] ] = $row;
		}

		return array(
			'types' => $types,
			'key'   => $key,
			'rows'  => $rows,
		);
	}

	/**
	 * Compare two snapshots column by column; on a difference, fail with
	 * every differing column, its first differing row and value excerpts.
	 *
	 * @param array<string, mixed> $expected Snapshot before.
	 * @param array<string, mixed> $actual   Snapshot after.
	 * @param string               $table    Table (for the message).
	 * @param string               $context  What was done (for the message).
	 * @throws \RuntimeException On differences.
	 */
	private function compare( array $expected, array $actual, string $table, string $context ): void {
		$problems = array();
		foreach ( $expected['types'] as $column => $type ) {
			if ( ( $actual['types'][ $column ] ?? null ) !== $type ) {
				$problems[] = sprintf( 'column %1$s is %2$s instead of %3$s', $column, $actual['types'][ $column ] ?? 'missing', $type );
			}
		}

		$label = null === $expected['key'] ? 'row number' : $expected['key'];
		foreach ( array(
			'missing' => array_diff_key( $expected['rows'], $actual['rows'] ),
			'extra'   => array_diff_key( $actual['rows'], $expected['rows'] ),
		) as $kind => $rows ) {
			if ( $rows ) {
				$problems[] = sprintf( '%1$d rows %2$s (%3$s %4$s)', count( $rows ), $kind, $label, implode( ', ', array_map( array( PathGuard::class, 'printable' ), array_map( 'strval', array_slice( array_keys( $rows ), 0, 5 ) ) ) ) );
			}
		}

		$columns = array();
		foreach ( $expected['rows'] as $id => $row ) {
			if ( ! isset( $actual['rows'][ $id ] ) ) {
				continue;
			}
			foreach ( $row as $column => $value ) {
				$other = $actual['rows'][ $id ][ $column ] ?? null;
				if ( $value === $other ) {
					continue;
				}
				if ( ! isset( $columns[ $column ] ) ) {
					$columns[ $column ] = array(
						'count' => 0,
						'first' => sprintf( '%1$s %2$s: expected %3$s, got %4$s', $label, PathGuard::printable( (string) $id ), self::excerpt( $value ), self::excerpt( $other ) ),
					);
				}
				++$columns[ $column ]['count'];
			}
		}
		foreach ( $columns as $column => $difference ) {
			$problems[] = sprintf( 'column %1$s (%2$s) differs in %3$d rows, first at %4$s', $column, $expected['types'][ $column ] ?? '?', $difference['count'], $difference['first'] );
		}

		if ( $problems ) {
			throw new \RuntimeException( sprintf( 'The data of %1$s changed (%2$s): %3$s.', $table, $context, implode( '; ', $problems ) ) );
		}
	}

	/**
	 * A short, printable description of a value with a hex excerpt.
	 *
	 * @param string|null $value Value.
	 */
	private static function excerpt( ?string $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		$length = strlen( $value );
		return sprintf( '%1$d bytes "%2$s" (hex %3$s%4$s)', $length, PathGuard::printable( substr( $value, 0, 40 ) ), bin2hex( substr( $value, 0, 16 ) ), $length > 16 ? '...' : '' );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table.
	 */
	private function table_exists( string $table ): bool {
		foreach ( $this->db->rows( 'SHOW TABLES' ) as $row ) {
			if ( (string) reset( $row ) === $table ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Temporary tables and views of the self-test: name => type.
	 *
	 * @return array<string, string>
	 */
	private function selftest_tables(): array {
		$found = array();
		foreach ( $this->db->rows( 'SHOW FULL TABLES' ) as $row ) {
			$values = array_values( $row );
			$name   = (string) $values[0];
			if ( 0 === strpos( $name, $this->prefix . Dumper::SELFTEST_MARK ) ) {
				$found[ $name ] = strtoupper( (string) ( $values[1] ?? '' ) );
			}
		}
		return $found;
	}

	/**
	 * Drop the temporary tables and views (views first).
	 */
	private function drop_selftest_tables(): void {
		$tables = $this->selftest_tables();
		foreach ( $tables as $name => $type ) {
			if ( 'VIEW' === $type ) {
				$this->db->execute( 'DROP VIEW IF EXISTS %i', array( $name ) );
			}
		}
		foreach ( $tables as $name => $type ) {
			if ( 'VIEW' !== $type ) {
				$this->db->execute( 'DROP TABLE IF EXISTS %i', array( $name ) );
			}
		}
	}

	/**
	 * Create the source files of the tar test.
	 *
	 * @param string $source Folder.
	 * @return array<string, string> Name => SHA-256 of the expected extracted content.
	 */
	private function source_tree( string $source ): array {
		$files = array(
			'wp-content/plugins/demo/demo.php'         => "<?php\n// Demo plugin.\n",
			'wp-content/uploads/empty.txt'             => '',
			'wp-content/uploads/2026/10/ünïcødé 🎉.txt' => "Multibyte name.\n",
			'wp-content/uploads/exact-512.bin'         => random_bytes( 512 ),
			'wp-content/uploads/skipped.txt'           => 'Skipped by the filter.',
			'wp-content/uploads/' . str_repeat( 'd', 60 ) . '/' . str_repeat( 'e', 60 ) . '/split.txt' => 'ustar prefix and name',
			'wp-content/uploads/' . str_repeat( 'x', 100 ) . '/' . str_repeat( 'y', 100 ) . '/' . str_repeat( 'z', 60 ) . '.txt' => 'PAX path',
			'wp-content/uploads/' . str_repeat( 'n', 120 ) . '.txt' => 'Long last segment',
		);

		$expected = array();
		foreach ( $files as $name => $contents ) {
			$this->make_file( $source . '/' . $name, $contents );
			$expected[ (string) $name ] = hash( 'sha256', $contents );
		}

		$big     = $source . '/wp-content/uploads/big.bin';
		$handle  = fopen( $big, 'wb' );
		$context = hash_init( 'sha256' );
		for ( $i = 0; $i < 9; ++$i ) {
			$piece = random_bytes( 1048576 );
			fwrite( $handle, $piece );
			hash_update( $context, $piece );
		}
		fclose( $handle );
		$expected['wp-content/uploads/big.bin'] = hash_final( $context );

		return $expected;
	}

	/**
	 * Add a file to an archive one piece per slice, saving and resuming the
	 * writer between pieces like the job runner does.
	 *
	 * @param TarWriter     $tar         Writer (replaced by the resumed one).
	 * @param BlockWriter   $out         Output (replaced by the resumed one).
	 * @param string        $archive     Archive path.
	 * @param string|null   $password    Password.
	 * @param string        $absolute    Source file.
	 * @param string        $name        Entry name.
	 * @param callable|null $after_first Called after the first piece.
	 * @return int Number of slices.
	 */
	private function add_in_slices( TarWriter &$tar, BlockWriter &$out, string $archive, ?string $password, string $absolute, string $name, ?callable $after_first = null ): int {
		$offset = 0;
		$calls  = 0;
		while ( true ) {
			$offset = $tar->add_file( $absolute, $name, $offset, 0.0 );
			++$calls;
			if ( 1 === $calls && null !== $after_first ) {
				$after_first();
			}

			$state = $this->json( $tar->state() );
			$out   = BlockWriter::resume( $archive, $state['out'], $password );
			$tar   = TarWriter::resume( $out, $state );
			if ( null === $tar->entry_size( $name ) ) {
				return $calls;
			}
			$this->assert( $calls < 100000, 'Archiving doesn\'t make progress.' );
		}
	}

	/**
	 * Extract an archive one step per slice.
	 *
	 * @param string        $archive  Archive path.
	 * @param string|null   $password Password.
	 * @param string        $dest     Target folder.
	 * @param callable|null $filter   Filter.
	 * @return array<string, mixed> Final state plus slices and work (the folder of the temporary files).
	 */
	private function extract_in_slices( string $archive, ?string $password, string $dest, ?callable $filter ): array {
		$work    = $this->work( basename( $dest ) );
		$state   = array();
		$slices  = 0;
		$best    = array( -1, -1, -1, -1 );
		$stalled = 0;
		do {
			$reader = TarReader::open( $archive, $password, $state );
			$state  = $this->json( $reader->extract( $dest, $work, 0.0, $filter ) );
			++$slices;

			// Progress: entries, bytes and the reading position only grow.
			$now = array( (int) $state['entries'], (int) $state['bytes'], (int) $state['in']['o'], (int) $state['in']['s'] + ( null === $state['entry'] ? 0 : (int) $state['entry']['d'] ) );
			if ( $now > $best ) {
				$best    = $now;
				$stalled = 0;
			} else {
				++$stalled;
			}
			$this->assert( $stalled < 50, sprintf( 'Extraction made no progress in %1$d slices (after %2$d slices in total). Reader: %3$s', $stalled, $slices, (string) json_encode( $reader->debug(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
			$reader = null;
		} while ( empty( $state['done'] ) );
		$state['slices'] = $slices;
		$state['work']   = $work;
		return $state;
	}

	/**
	 * Read a whole block file.
	 *
	 * @param string               $path     File.
	 * @param string|null          $password Password.
	 * @param array<string, mixed> $position Start position.
	 */
	private function read_all( string $path, ?string $password, array $position = array() ): string {
		$reader = new BlockReader( $path, $password, $position );
		$data   = '';
		while ( true ) {
			$chunk = $reader->next();
			if ( null === $chunk ) {
				return $data;
			}
			$data .= $chunk;
		}
	}

	/**
	 * Frames of an encrypted file: [offset, length] each.
	 *
	 * @param string $data File content.
	 * @return array<int, array{0: int, 1: int}>
	 */
	private static function frames( string $data ): array {
		$frames = array();
		$offset = Cipher::HEADER_LENGTH;
		$total  = strlen( $data );
		while ( $offset + 4 <= $total ) {
			$length   = (int) unpack( 'N', substr( $data, $offset, 4 ) )[1];
			$frames[] = array( $offset, 4 + $length );
			$offset  += 4 + $length;
		}
		return $frames;
	}

	/**
	 * A modified copy of a file.
	 *
	 * @param string   $source   File.
	 * @param callable $mutation function( string $data ): string.
	 * @return string Path of the copy.
	 */
	private function mutate( string $source, callable $mutation ): string {
		$copy = $this->dir . '/mutated-' . bin2hex( random_bytes( 4 ) ) . '.bin';
		file_put_contents( $copy, $mutation( (string) file_get_contents( $source ) ) );
		return $copy;
	}

	/**
	 * Raw tar entry (header, data, padding).
	 *
	 * @param string $name Name.
	 * @param string $type Type flag.
	 * @param string $data Data.
	 */
	private static function raw_entry( string $name, string $type, string $data ): string {
		return TarHeader::block( $name, '', $type, strlen( $data ), self::MTIME, 0644 ) . $data . str_repeat( "\0", TarHeader::padding( strlen( $data ) ) );
	}

	/**
	 * A serialized string.
	 *
	 * @param string $value Value.
	 */
	private static function s( string $value ): string {
		return 's:' . strlen( $value ) . ':"' . $value . '";';
	}

	/**
	 * Compressible text of a given length.
	 *
	 * @param int $length Bytes.
	 */
	private function text( int $length ): string {
		$line = "Lorem ipsum dolor sit amet, ünïcødé 🎉 0123456789 'quotes' \"double\" \\backslash\n";
		$text = substr( str_repeat( $line, (int) ceil( $length / strlen( $line ) ) ), 0, $length );
		// Don't end in the middle of a character (a database would cut the value there).
		$text = (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', $text );
		return str_pad( $text, $length, '.' );
	}

	/**
	 * Create a file and its folders.
	 *
	 * @param string $path     Path.
	 * @param string $contents Contents.
	 */
	private function make_file( string $path, string $contents ): void {
		$parent = dirname( $path );
		if ( ! is_dir( $parent ) ) {
			mkdir( $parent, 0755, true );
		}
		$this->assert( false !== file_put_contents( $path, $contents ), 'Couldn\'t create a test file.' );
	}

	/**
	 * A new folder for TarReader's temporary files.
	 *
	 * @param string $name Folder name (letters, digits, dashes).
	 */
	private function work( string $name ): string {
		$work = $this->dir . '/work-' . $name;
		if ( ! is_dir( $work ) ) {
			mkdir( $work, 0755, true );
		}
		return $work;
	}

	/**
	 * Whether temporary "*.part" files are left in a folder.
	 *
	 * @param string $folder Folder.
	 */
	private function leftovers( string $folder ): bool {
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( '.part' === substr( $file->getFilename(), -5 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Delete a folder recursively (links are removed, never followed).
	 *
	 * @param string $path Path.
	 */
	private function remove( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			@unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( (array) scandir( $path ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove( $path . '/' . $entry );
			}
		}
		@rmdir( $path );
	}

	/**
	 * A state passed through JSON, like the job runner stores it. Also
	 * checks that states stay small.
	 *
	 * @param array<string, mixed> $state State.
	 * @return array<string, mixed>
	 */
	private function json( array $state ): array {
		$json = json_encode( $state );
		$this->assert( false !== $json, 'A state isn\'t JSON-serialisable: ' . json_last_error_msg() );
		$this->assert( strlen( (string) $json ) < 65536, sprintf( 'A state is too large (%d bytes).', strlen( (string) $json ) ) );
		$decoded = json_decode( (string) $json, true );
		$this->assert( is_array( $decoded ), 'A state doesn\'t decode.' );
		return $decoded;
	}

	/**
	 * Fail unless a condition holds.
	 *
	 * @param bool   $condition Condition.
	 * @param string $message   Failure message.
	 * @throws \RuntimeException When the condition is false.
	 */
	private function assert( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new \RuntimeException( $message );
		}
	}

	/**
	 * Expect a FormatException with a code.
	 *
	 * @param callable $test  Code that should fail.
	 * @param int      $code  Expected FormatException code.
	 * @param string   $label What is tested.
	 * @throws \RuntimeException When it doesn't fail as expected.
	 */
	private function expect_error( callable $test, int $code, string $label ): void {
		try {
			$test();
		} catch ( FormatException $e ) {
			if ( $e->getCode() !== $code ) {
				throw new \RuntimeException( sprintf( '%1$s: expected error %2$d, got %3$d (%4$s).', $label, $code, $e->getCode(), $e->getMessage() ) );
			}
			return;
		}
		throw new \RuntimeException( $label . ' wasn\'t refused.' );
	}
}
