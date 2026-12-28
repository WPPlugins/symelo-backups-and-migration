<?php
/**
 * Builds the recovery file (symelo-recovery.php).
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Recovery;

use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * The recovery file = the restorer classes (restorer/classes/) and the
 * Format classes it needs for files (src/Format/, without the database
 * classes and the self-test: the recovery file restores files only and
 * contains no database code) concatenated, each file's opening tag and
 * file docblock removed and its code wrapped in a bracketed
 * `namespace X { … }` block. The order is derived from the code: parents,
 * interfaces and traits come before the classes that use them. A first
 * block returns when WordPress is loaded (the file never runs inside
 * WordPress) and defines SYMELO_RESTORER as "recovery"; a last block starts
 * Restorer\App in recovery mode, only when the constant has that value,
 * with the sealed plan and the random name of its working folder.
 *
 * recovery() returns the code; nothing is written to the server (the admin
 * downloads it). It checks that every source exists, parses the result
 * with token_get_all( TOKEN_PARSE ), checks that every extends/implements/use
 * target is declared earlier in the file or built into PHP, and refuses
 * anything that fails. To check a generated file by hand, download it from
 * the Recovery tab, then:
 *
 *     php -l symelo-recovery.php
 *     php -r 'define( "SYMELO_RESTORER", "load-test" ); require "symelo-recovery.php"; echo "classes ok\n";'
 *
 * The last command declares every class without starting the restorer.
 */
final class FileBuilder {

	/**
	 * Source folders, relative to the plugin folder, in output order.
	 */
	const SOURCES = array( 'src/Format', 'restorer/classes' );

	/**
	 * Source files left out: the database classes (the recovery file
	 * restores files only, the database is restored from the dashboard)
	 * and the Format self-test.
	 */
	const EXCLUDE = array(
		'src/Format/Db.php',
		'src/Format/DbSession.php',
		'src/Format/Diagnostics.php',
		'src/Format/Dumper.php',
		'src/Format/SearchReplace.php',
		'src/Format/SqlImporter.php',
	);

	/**
	 * Classes the recovery file can't run without.
	 */
	const REQUIRED = array(
		'Symelo\\Backups\\Restorer\\App',
		'Symelo\\Backups\\Format\\BlockReader',
		'Symelo\\Backups\\Format\\TarReader',
		'Symelo\\Backups\\Format\\PathGuard',
		'Symelo\\Backups\\Format\\Manifest',
		'Symelo\\Backups\\Format\\FileIndex',
		'Symelo\\Backups\\Format\\Cipher',
		'Symelo\\Backups\\Format\\TarHeader',
		'Symelo\\Backups\\Format\\FileMover',
		'Symelo\\Backups\\Format\\FormatException',
		'Symelo\\Backups\\Format\\DeadlineException',
	);

	/**
	 * The source of a recovery file (Recovery\RecoveryService): the
	 * restorer, started in recovery mode with a sealed plan built in. Its
	 * key isn't in the file.
	 *
	 * @param array<string, mixed> $envelope Sealed plan (Restore\Handoff::recovery_envelope()).
	 * @param string               $data     Name of its working folder (letters, digits and dashes).
	 * @param string               $home     The site's address (for the file's comment).
	 * @throws \InvalidArgumentException When the envelope or folder name can't be used.
	 * @throws \RuntimeException When sources are missing or the result isn't valid PHP.
	 */
	public static function recovery( array $envelope, string $data, string $home ): string {
		if ( 'recovery' !== ( $envelope['mode'] ?? '' ) || ! preg_match( '/^[A-Za-z0-9-]{4,64}$/', $data ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The recovery file can\'t be built from these details.', 'symelo-backups-and-migration' ) );
		}
		$json = wp_json_encode( $envelope );
		if ( false === $json ) {
			throw new \RuntimeException( esc_html__( 'The recovery details could not be encoded.', 'symelo-backups-and-migration' ) );
		}
		$home   = self::comment( $home );
		$header = "<?php\n/**\n * Symelo Backups and Migration: recovery file of " . $home . ".\n *\n"
			. ' * Set up ' . gmdate( 'Y-m-d H:i' ) . " UTC. When the site doesn't load any more, upload this\n"
			. " * file to the site's main folder, open it in your browser with the key you saved,\n"
			. " * and restore the files of a backup from the server. Generated file: don't edit.\n"
			. " *\n * @package Symelo\\Backups\n */\n\n"
			. self::guard( 'recovery' );
		// Servers without the sodium extension: WordPress's sodium_compat next to it, for older plans.
		$footer = "namespace {\n\tif ( 'recovery' === SYMELO_RESTORER ) {\n"
			. "\t\tif ( ! function_exists( 'sodium_crypto_secretbox_open' ) && is_file( __DIR__ . '/wp-includes/sodium_compat/autoload.php' ) ) {\n"
			. "\t\t\trequire_once __DIR__ . '/wp-includes/sodium_compat/autoload.php';\n\t\t}\n"
			. "\t\t\\Symelo\\Backups\\Restorer\\App::main(\n\t\t\tarray(\n"
			. "\t\t\t\t'mode'     => 'handoff',\n"
			. "\t\t\t\t'base'     => __DIR__,\n"
			. "\t\t\t\t'script'   => basename( __FILE__ ),\n"
			. "\t\t\t\t'data'     => " . self::literal( $data ) . ",\n"
			. "\t\t\t\t'envelope' => json_decode( base64_decode( " . self::literal( base64_encode( $json ) ) . " ), true ),\n" // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Keeps the embedded JSON free of quoting issues.
			. "\t\t\t)\n\t\t);\n\t}\n}\n";
		return self::assemble( $header, $footer );
	}

	/**
	 * Concatenate the sources between a header and a footer, and check the result.
	 *
	 * @param string $header Opening tag, file comment and constant block.
	 * @param string $footer The block that starts the restorer.
	 * @throws \RuntimeException When sources are missing or the result isn't valid PHP.
	 */
	private static function assemble( string $header, string $footer ): string {
		$units = array();
		foreach ( self::sources() as $file ) {
			$units[] = self::unit( $file );
		}
		$units = self::order( $units );

		$declared = array();
		foreach ( $units as $unit ) {
			foreach ( $unit['declares'] as $name ) {
				if ( isset( $declared[ strtolower( $name ) ] ) ) {
					/* translators: %s: class name */
					throw new \RuntimeException( esc_html( sprintf( __( 'The class %s is declared twice in the sources of the recovery file.', 'symelo-backups-and-migration' ), $name ) ) );
				}
				$declared[ strtolower( $name ) ] = true;
			}
		}
		foreach ( self::REQUIRED as $name ) {
			if ( ! isset( $declared[ strtolower( $name ) ] ) ) {
				/* translators: %s: class name */
				throw new \RuntimeException( esc_html( sprintf( __( 'The recovery file can\'t be built: the class %s is missing. Reinstall Symelo Backups and Migration.', 'symelo-backups-and-migration' ), $name ) ) );
			}
		}

		$code = $header;
		foreach ( $units as $unit ) {
			$code .= 'namespace ' . $unit['namespace'] . " {\n" . $unit['body'] . "\n}\n\n";
		}
		$code .= $footer;

		if ( strlen( $code ) < 20000 ) {
			throw new \RuntimeException( esc_html__( 'The recovery file can\'t be built: its source files are incomplete.', 'symelo-backups-and-migration' ) );
		}
		try {
			token_get_all( $code, TOKEN_PARSE );
		} catch ( \ParseError $e ) {
			/* translators: 1: PHP error message, 2: line number */
			throw new \RuntimeException( esc_html( sprintf( __( 'The recovery file would not be valid PHP: %1$s (line %2$d).', 'symelo-backups-and-migration' ), Message::of( $e ), $e->getLine() ) ) );
		}
		self::check_order( $code );
		return $code;
	}

	/**
	 * The first block: never inside WordPress, and the mode constant.
	 *
	 * @param string $mode recovery.
	 */
	private static function guard( string $mode ): string {
		return "namespace {\n\tif ( defined( 'ABSPATH' ) ) {\n\t\treturn;\n\t}\n\tif ( ! defined( 'SYMELO_RESTORER' ) ) {\n\t\tdefine( 'SYMELO_RESTORER', " . self::literal( $mode ) . " );\n\t}\n}\n\n";
	}

	/**
	 * The files that go into the recovery file.
	 *
	 * @return string[] Absolute paths.
	 * @throws \RuntimeException When a source folder is missing.
	 */
	public static function sources(): array {
		$plugin = untrailingslashit( wp_normalize_path( SYMELO_BACKUPS_DIR ) );
		$files  = array();
		foreach ( self::SOURCES as $folder ) {
			$found = glob( $plugin . '/' . $folder . '/*.php' );
			if ( ! is_array( $found ) || ! $found ) {
				/* translators: %s: folder name */
				throw new \RuntimeException( esc_html( sprintf( __( 'The recovery file can\'t be built: the folder %s is missing. Reinstall Symelo Backups and Migration.', 'symelo-backups-and-migration' ), $folder ) ) );
			}
			sort( $found );
			foreach ( $found as $file ) {
				if ( in_array( $folder . '/' . basename( $file ), self::EXCLUDE, true ) ) {
					continue;
				}
				if ( ! is_readable( $file ) ) {
					/* translators: %s: file name */
					throw new \RuntimeException( esc_html( sprintf( __( 'The recovery file can\'t be built: %s can\'t be read.', 'symelo-backups-and-migration' ), basename( $file ) ) ) );
				}
				$files[] = wp_normalize_path( $file );
			}
		}
		return $files;
	}

	/**
	 * One source file: its namespace, code without the opening tag and file
	 * docblock, the classes it declares and the ones they extend or implement.
	 *
	 * @param string $file Absolute path.
	 * @return array{file: string, namespace: string, body: string, declares: string[], needs: string[]}
	 * @throws \RuntimeException For files that can't be concatenated safely.
	 */
	private static function unit( string $file ): array {
		$code   = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Plugin source file.
		$tokens = token_get_all( $code );
		$count  = count( $tokens );
		$fail   = static function ( string $why ) use ( $file ): \RuntimeException {
			/* translators: 1: file name, 2: reason */
			return new \RuntimeException( esc_html( sprintf( __( 'The recovery file can\'t include %1$s: %2$s', 'symelo-backups-and-migration' ), basename( $file ), $why ) ) );
		};

		if ( ! $count || ! is_array( $tokens[0] ) || T_OPEN_TAG !== $tokens[0][0] ) {
			throw $fail( 'it doesn\'t start with <?php.' );
		}

		// Skip the opening tag, then the file docblock.
		$i = self::skip( $tokens, 1, false );
		if ( $i < $count && is_array( $tokens[ $i ] ) && T_DOC_COMMENT === $tokens[ $i ][0] ) {
			$i = self::skip( $tokens, $i + 1, true );
		}

		// The namespace statement.
		$namespace = '';
		if ( $i < $count && is_array( $tokens[ $i ] ) && T_NAMESPACE === $tokens[ $i ][0] ) {
			for ( $j = $i + 1; $j < $count && ';' !== $tokens[ $j ]; $j++ ) {
				if ( '{' === $tokens[ $j ] ) {
					throw $fail( 'bracketed namespaces aren\'t supported.' );
				}
				$namespace .= is_array( $tokens[ $j ] ) ? trim( $tokens[ $j ][1] ) : '';
			}
			if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $namespace ) ) {
				throw $fail( 'its namespace can\'t be read.' );
			}
			$i = $j + 1;
		}

		// Body: everything else, which must be plain PHP code.
		$body_tokens = array_slice( $tokens, $i );
		while ( $body_tokens ) {
			$last = end( $body_tokens );
			if ( is_array( $last ) && in_array( $last[0], array( T_WHITESPACE, T_CLOSE_TAG ), true ) ) {
				array_pop( $body_tokens );
				continue;
			}
			break;
		}
		$body = '';
		foreach ( $body_tokens as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_INLINE_HTML, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_HALT_COMPILER, T_DECLARE ), true ) ) {
				throw $fail( 'it contains inline HTML, extra PHP tags or declare().' );
			}
			if ( is_array( $token ) && T_NAMESPACE === $token[0] ) {
				throw $fail( 'it has more than one namespace.' );
			}
			$body .= is_array( $token ) ? $token[1] : $token;
		}

		$structure = self::structure( $body_tokens, $namespace );
		return array(
			'file'      => $file,
			'namespace' => $namespace,
			'body'      => $body,
			'declares'  => $structure['declares'],
			'needs'     => $structure['needs'],
		);
	}

	/**
	 * Classes, interfaces and traits declared at the top level, and the names
	 * they extend, implement or use.
	 *
	 * @param array<int, mixed> $tokens Body tokens.
	 * @param string            $scope  Namespace.
	 * @return array{declares: string[], needs: string[]}
	 */
	private static function structure( array $tokens, string $scope ): array {
		$imports  = array();
		$declares = array();
		$needs    = array();
		$depth    = 0;
		$class_at = -1;
		$count    = count( $tokens );
		$kinds    = array( T_CLASS, T_INTERFACE, T_TRAIT );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			$text  = is_array( $token ) ? $token[1] : $token;

			if ( '{' === $text || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
				continue;
			}
			if ( '}' === $text ) {
				--$depth;
				if ( $depth <= $class_at ) {
					$class_at = -1;
				}
				continue;
			}
			if ( ! is_array( $token ) ) {
				continue;
			}

			// use X\Y [as Z]; at the top level.
			if ( T_USE === $token[0] && 0 === $depth ) {
				list( $names, $i ) = self::names( $tokens, $i + 1, array( ';' ) );
				foreach ( $names as $name ) {
					if ( preg_match( '/^(function|const)\s/i', $name ) ) {
						continue; // Functions and constants don't affect the class order.
					}
					$parts = preg_split( '/\s+as\s+/i', $name );
					$full  = ltrim( trim( $parts[0] ), '\\' );
					$alias = isset( $parts[1] ) ? trim( $parts[1] ) : substr( (string) strrchr( '\\' . $full, '\\' ), 1 );

					$imports[ strtolower( $alias ) ] = $full;
				}
				continue;
			}

			// Traits used inside a class body.
			if ( T_USE === $token[0] && $class_at >= 0 && $depth === $class_at + 1 ) {
				list( $names, $i ) = self::names( $tokens, $i + 1, array( ';', '{' ) );
				foreach ( $names as $name ) {
					$needs[] = self::resolve( $name, $scope, $imports );
				}
				continue;
			}

			if ( 0 === $depth && in_array( $token[0], $kinds, true ) && ! self::is_class_constant( $tokens, $i ) ) {
				$name_at = self::skip( $tokens, $i + 1, true );
				if ( ! isset( $tokens[ $name_at ] ) || ! is_array( $tokens[ $name_at ] ) || T_STRING !== $tokens[ $name_at ][0] ) {
					continue;
				}
				$declares[] = ( '' !== $scope ? $scope . '\\' : '' ) . $tokens[ $name_at ][1];
				$class_at   = 0;
				for ( $j = $name_at + 1; $j < $count && '{' !== $tokens[ $j ]; $j++ ) {
					if ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_EXTENDS, T_IMPLEMENTS ), true ) ) {
						list( $names, $j ) = self::names( $tokens, $j + 1, array( '{' ), array( T_IMPLEMENTS ) );
						foreach ( $names as $name ) {
							$needs[] = self::resolve( $name, $scope, $imports );
						}
						--$j;
					}
				}
				$i = $j - 1;
			}
		}

		return array(
			'declares' => $declares,
			'needs'    => array_values( array_unique( $needs ) ),
		);
	}

	/**
	 * Comma-separated names from $i up to a stop token.
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @param int               $i      Start.
	 * @param string[]          $stops  Characters that end the list.
	 * @param int[]             $kinds  Token types that also end it.
	 * @return array{0: string[], 1: int} Names and the index of the stop token.
	 */
	private static function names( array $tokens, int $i, array $stops, array $kinds = array() ): array {
		$names   = array();
		$current = '';
		$count   = count( $tokens );
		for ( ; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) && in_array( $token, $stops, true ) ) {
				break;
			}
			if ( is_array( $token ) && in_array( $token[0], $kinds, true ) ) {
				break;
			}
			if ( ',' === $token ) {
				$names[] = trim( $current );
				$current = '';
				continue;
			}
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$current .= is_array( $token ) ? ( T_WHITESPACE === $token[0] ? ' ' : $token[1] ) : $token;
		}
		if ( '' !== trim( $current ) ) {
			$names[] = trim( $current );
		}
		$names = array_map(
			static function ( string $name ): string {
				return (string) preg_replace( '/\s+/', ' ', trim( $name ) );
			},
			$names
		);
		return array( array_values( array_filter( $names ) ), $i );
	}

	/**
	 * Fully qualified class name.
	 *
	 * @param string                $name    Name as written.
	 * @param string                $scope   Current namespace.
	 * @param array<string, string> $imports Lowercase alias => full name.
	 */
	private static function resolve( string $name, string $scope, array $imports ): string {
		$name = trim( $name );
		if ( '\\' === substr( $name, 0, 1 ) ) {
			return ltrim( $name, '\\' );
		}
		$first = strtolower( explode( '\\', $name )[0] );
		if ( isset( $imports[ $first ] ) ) {
			$rest = substr( $name, strlen( $first ) );
			return $imports[ $first ] . $rest;
		}
		return ( '' !== $scope ? $scope . '\\' : '' ) . $name;
	}

	/**
	 * Check the generated file the way PHP will run it: every class it
	 * extends, interface it implements or trait it uses must be declared in
	 * an earlier namespace block (or the same one) or be built into PHP.
	 * php -l doesn't catch a wrong order; including the file would fail.
	 *
	 * @param string $code Generated file.
	 * @throws \RuntimeException When a declaration comes before what it needs.
	 */
	private static function check_order( string $code ): void {
		$tokens   = token_get_all( $code );
		$count    = count( $tokens );
		$declared = array();

		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_NAMESPACE !== $tokens[ $i ][0] ) {
				continue;
			}
			$scope = '';
			for ( $j = $i + 1; $j < $count && '{' !== $tokens[ $j ]; $j++ ) {
				$scope .= is_array( $tokens[ $j ] ) ? trim( $tokens[ $j ][1] ) : '';
			}
			$depth = 0;
			for ( $k = $j; $k < $count; $k++ ) {
				$text = is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
				if ( '{' === $text || '${' === $text ) {
					++$depth;
				} elseif ( '}' === $text && 0 === --$depth ) {
					break;
				}
			}

			$block = self::structure( array_slice( $tokens, $j + 1, $k - $j - 1 ), $scope );
			foreach ( $block['declares'] as $name ) {
				$declared[ strtolower( $name ) ] = true;
			}
			foreach ( $block['needs'] as $name ) {
				if ( ! isset( $declared[ strtolower( $name ) ] ) && ! self::is_builtin( $name ) ) {
					/* translators: %s: class name */
					throw new \RuntimeException( esc_html( sprintf( __( 'The recovery file can\'t be built: %s is used before it is declared.', 'symelo-backups-and-migration' ), $name ) ) );
				}
			}
			$i = $k;
		}
	}

	/**
	 * Whether a class, interface or trait is built into PHP.
	 *
	 * @param string $name Fully qualified name.
	 */
	private static function is_builtin( string $name ): bool {
		if ( ! class_exists( $name, false ) && ! interface_exists( $name, false ) && ! trait_exists( $name, false ) ) {
			return false;
		}
		return ( new \ReflectionClass( $name ) )->isInternal();
	}

	/**
	 * Order units so each comes after the units declaring what it needs.
	 *
	 * @param array<int, array<string, mixed>> $units Units in source order.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException For circular dependencies.
	 */
	private static function order( array $units ): array {
		$owner = array();
		foreach ( $units as $index => $unit ) {
			foreach ( $unit['declares'] as $name ) {
				$owner[ strtolower( $name ) ] = $index;
			}
		}

		$ordered = array();
		$state   = array();
		$visit   = static function ( int $index ) use ( &$visit, &$ordered, &$state, $units, $owner ): void {
			if ( 2 === ( $state[ $index ] ?? 0 ) ) {
				return;
			}
			if ( 1 === ( $state[ $index ] ?? 0 ) ) {
				throw new \RuntimeException( esc_html__( 'The recovery file can\'t be built: its classes depend on each other in a circle.', 'symelo-backups-and-migration' ) );
			}
			$state[ $index ] = 1;
			foreach ( $units[ $index ]['needs'] as $name ) {
				$dependency = $owner[ strtolower( $name ) ] ?? null;
				if ( null !== $dependency && $dependency !== $index ) {
					$visit( $dependency );
				}
			}
			$state[ $index ] = 2;
			$ordered[]       = $units[ $index ];
		};
		foreach ( array_keys( $units ) as $index ) {
			$visit( $index );
		}
		return $ordered;
	}

	/**
	 * Whether T_CLASS at $i is "Foo::class" or "new class" rather than a declaration.
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @param int               $i      Index.
	 */
	private static function is_class_constant( array $tokens, int $i ): bool {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			$token = $tokens[ $j ];
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			return is_array( $token ) && in_array( $token[0], array( T_DOUBLE_COLON, T_NEW ), true );
		}
		return false;
	}

	/**
	 * Index of the next token that isn't whitespace (or a comment, when asked).
	 *
	 * @param array<int, mixed> $tokens   Tokens.
	 * @param int               $i        Start.
	 * @param bool              $comments Skip comments too.
	 */
	private static function skip( array $tokens, int $i, bool $comments ): int {
		$count = count( $tokens );
		$skip  = $comments ? array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ) : array( T_WHITESPACE );
		while ( $i < $count && is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], $skip, true ) ) {
			++$i;
		}
		return $i;
	}

	/**
	 * Text for the file's comment: printable ASCII that can't end the
	 * comment (every asterisk is left out).
	 *
	 * @param string $text Text.
	 */
	private static function comment( string $text ): string {
		return (string) preg_replace( '/[^\x20-\x7e]|\*/', '', $text );
	}

	/**
	 * A PHP single-quoted string literal.
	 *
	 * @param string $value Value.
	 */
	private static function literal( string $value ): string {
		return "'" . strtr(
			$value,
			array(
				'\\' => '\\\\',
				"'"  => "\\'",
			)
		) . "'";
	}
}
