<?php
/**
 * FTP and explicit FTPS through PHP's FTP extension.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations\Support;

defined( 'ABSPATH' ) || exit;

/**
 * FTP with ext/ftp, the way WordPress's own FTP filesystem does it.
 *
 * - FTPS ($tls): ftp_ssl_connect(), so ftp_login() sends AUTH TLS, then
 *   PBSZ 0 and PROT P, before USER/PASS. A server that refuses AUTH makes
 *   the login fail before the password is sent (no fallback to plain FTP);
 *   a fresh connection that only asks AUTH TLS then tells "TLS refused"
 *   from other failures. PHP would carry on with unencrypted data
 *   connections when PROT P is refused, so PROT P is sent again after the
 *   login and anything but a 2xx reply ends the connection. PHP can't check
 *   the server's certificate here.
 * - Passive mode ignores the address in the server's PASV reply and uses the
 *   server's own address (FTP_USEPASVADDRESS off), which also blocks PASV
 *   replies that point elsewhere.
 * - Uploads: ftp_nb_fput() from an offset (REST + STOR), stopped at the
 *   deadline by closing the connection; the server keeps what it received.
 * - Downloads: ftp_nb_fget() with a resume position (REST + RETR).
 * - Listing: MLSD (ftp_mlsd()), falling back to LIST.
 *
 * @link https://www.php.net/manual/en/book.ftp.php
 * @link https://www.php.net/manual/en/function.ftp-ssl-connect.php
 * @link https://www.php.net/manual/en/function.ftp-raw.php
 * @link https://www.php.net/manual/en/function.ftp-nb-fput.php
 * @link https://www.php.net/manual/en/function.ftp-nb-fget.php
 * @link https://www.php.net/manual/en/function.ftp-mlsd.php
 * @link https://www.php.net/manual/en/function.ftp-set-option.php
 */
final class FtpExtConnection implements FtpConnection {

	/**
	 * Connection.
	 *
	 * @var resource|\FTP\Connection|null
	 */
	private $conn;

	/**
	 * Connect, log in, set passive mode.
	 *
	 * @param string $host     Server.
	 * @param int    $port     Port.
	 * @param string $username Username.
	 * @param string $password Password.
	 * @param bool   $passive  Passive mode.
	 * @param int    $timeout  Seconds to wait for the server.
	 * @param bool   $tls      Explicit FTPS (AUTH TLS, PROT P).
	 * @throws \RuntimeException|TransientException When connecting or logging in fails, or the server refuses TLS.
	 */
	public function __construct( string $host, int $port, string $username, string $password, bool $passive, int $timeout, bool $tls = false ) {
		if ( $tls && ! function_exists( 'ftp_ssl_connect' ) ) {
			throw new \RuntimeException( esc_html__( 'This server\'s PHP has its FTP extension, but without OpenSSL, so FTPS (FTP with TLS) can\'t be used. Ask your host to enable PHP\'s FTP extension with OpenSSL, or use SFTP.', 'symelo-backups-and-migration' ) );
		}

		$warning = '';
		$conn    = self::capture(
			static function () use ( $host, $port, $timeout, $tls ) {
				return $tls ? ftp_ssl_connect( $host, $port, $timeout ) : ftp_connect( $host, $port, $timeout );
			},
			$warning
		);
		if ( ! $conn ) {
			throw new TransientException(
				esc_html(
					sprintf(
						/* translators: 1: host, 2: port */
						__( 'Couldn\'t connect to %1$s on port %2$d. Check the server name and port, and that the server allows connections from this site\'s IP address.', 'symelo-backups-and-migration' ),
						$host,
						$port
					) . ( '' !== $warning ? ' (' . $warning . ')' : '' )
				)
			);
		}

		$warnings  = array();
		$logged_in = self::capture(
			static function () use ( $conn, $username, $password ) {
				return ftp_login( $conn, $username, $password );
			},
			$warning,
			$warnings
		);
		if ( ! $logged_in ) {
			self::quiet( 'ftp_close', $conn );
			if ( $tls ) {
				self::tls_login_problem( $host, $port, $timeout, $warnings );
			}
			throw new \RuntimeException( esc_html( __( 'Logging in failed. Check the username and password.', 'symelo-backups-and-migration' ) . ( '' !== $warning ? ' (' . Redactor::clean( $warning ) . ')' : '' ) ) );
		}

		if ( $tls && ! self::protects_data( $conn ) ) {
			self::quiet( 'ftp_close', $conn );
			throw new \RuntimeException( esc_html__( 'The server accepted TLS for the login but refused to encrypt the file transfers, so the plugin stopped before sending any file. Ask your host to allow encrypted data connections (PROT P), or use SFTP.', 'symelo-backups-and-migration' ) );
		}

		ftp_set_option( $conn, FTP_TIMEOUT_SEC, $timeout );
		ftp_set_option( $conn, FTP_USEPASVADDRESS, false );
		if ( $passive ) {
			self::quiet( 'ftp_pasv', $conn, true );
		}
		$this->conn = $conn;
	}

	public function home(): string {
		$home = (string) self::quiet( 'ftp_pwd', $this->conn );
		return '' !== $home ? $home : '/';
	}

	/**
	 * Size of a remote file, or -1.
	 *
	 * @param string $path Absolute path.
	 */
	public function size( string $path ): int {
		return (int) self::quiet( 'ftp_size', $this->conn, $path );
	}

	/**
	 * Create a folder and its parents (mkdir -p).
	 *
	 * @param string $dir Absolute folder.
	 * @throws \RuntimeException When a folder can't be created.
	 */
	public function make_dirs( string $dir ): void {
		$conn    = $this->conn;
		$home    = (string) self::quiet( 'ftp_pwd', $conn );
		$current = '';
		foreach ( explode( '/', trim( $dir, '/' ) ) as $segment ) {
			$current .= '/' . $segment;
			if ( self::quiet( 'ftp_chdir', $conn, $current ) ) {
				continue;
			}
			$warning = '';
			$made    = self::capture(
				static function () use ( $conn, $current ) {
					return ftp_mkdir( $conn, $current );
				},
				$warning
			);
			if ( false === $made && ! self::quiet( 'ftp_chdir', $conn, $current ) ) {
				if ( '' !== $home ) {
					self::quiet( 'ftp_chdir', $conn, $home );
				}
				/* translators: 1: folder, 2: error from the server */
				throw new \RuntimeException( esc_html( sprintf( __( 'The folder %1$s couldn\'t be created on the server: %2$s Check the folder setting and the account\'s permissions.', 'symelo-backups-and-migration' ), $current, $warning ) ) );
			}
		}
		if ( '' !== $home ) {
			self::quiet( 'ftp_chdir', $conn, $home );
		}
	}

	/**
	 * Upload (REST + STOR from the offset). Stopping closes the connection,
	 * so the object can't be used afterwards.
	 *
	 * @param string   $path     Absolute path.
	 * @param resource $handle   Local file.
	 * @param int      $offset   Bytes already on the server.
	 * @param float    $deadline microtime(true) to stop by.
	 * @param bool     $may_stop Whether to stop at the deadline.
	 * @return array{status: string, error: string, resume_refused: bool}
	 */
	public function put( string $path, $handle, int $offset, float $deadline, bool $may_stop ): array {
		$conn    = $this->conn;
		$warning = '';
		$result  = self::capture(
			static function () use ( $conn, $path, $handle, $offset ) {
				return ftp_nb_fput( $conn, $path, $handle, FTP_BINARY, $offset );
			},
			$warning
		);
		while ( FTP_MOREDATA === $result ) {
			if ( $may_stop && microtime( true ) >= $deadline ) {
				// Closing the connection ends the transfer; the server keeps what it received.
				$this->close();
				return self::result( 'stopped' );
			}
			$result = self::capture(
				static function () use ( $conn ) {
					return ftp_nb_continue( $conn );
				},
				$warning
			);
		}
		if ( FTP_FINISHED !== $result ) {
			// Without more to go on, a failure after an offset is taken as "no REST support".
			return self::result( 'failed', $warning, $offset > 0 );
		}
		return self::result( 'done' );
	}

	/**
	 * Download (REST + RETR from the offset). Stopping closes the connection.
	 *
	 * @param string   $path     Absolute path.
	 * @param resource $handle   Local file.
	 * @param int      $offset   Bytes already received.
	 * @param float    $deadline microtime(true) to stop by.
	 * @param bool     $may_stop Whether to stop at the deadline.
	 * @return array{status: string, error: string, resume_refused: bool}
	 */
	public function get( string $path, $handle, int $offset, float $deadline, bool $may_stop ): array {
		$conn    = $this->conn;
		$warning = '';
		$result  = self::capture(
			static function () use ( $conn, $path, $handle, $offset ) {
				return ftp_nb_fget( $conn, $handle, $path, FTP_BINARY, $offset );
			},
			$warning
		);
		while ( FTP_MOREDATA === $result ) {
			if ( $may_stop && microtime( true ) >= $deadline ) {
				$this->close();
				return self::result( 'stopped' );
			}
			$result = self::capture(
				static function () use ( $conn ) {
					return ftp_nb_continue( $conn );
				},
				$warning
			);
		}
		if ( FTP_FINISHED !== $result ) {
			return self::result( 'failed', $warning, $offset > 0 );
		}
		return self::result( 'done' );
	}

	/**
	 * MLSD entries, or LIST lines when the server has no MLSD.
	 *
	 * @param string $dir Absolute folder.
	 * @return array<int, array<string, string>|string>
	 */
	public function listing( string $dir ): array {
		$mlsd = function_exists( 'ftp_mlsd' ) ? self::quiet( 'ftp_mlsd', $this->conn, $dir ) : false;
		if ( is_array( $mlsd ) ) {
			$entries = array();
			foreach ( $mlsd as $item ) {
				$entries[] = array_change_key_case( array_map( 'strval', (array) $item ), CASE_LOWER );
			}
			return $entries;
		}
		$lines = self::quiet( 'ftp_rawlist', $this->conn, $dir );
		return is_array( $lines ) ? array_map( 'strval', $lines ) : array();
	}

	/**
	 * Delete a file.
	 *
	 * @param string $path Absolute path.
	 */
	public function delete( string $path ): string {
		$conn    = $this->conn;
		$warning = '';
		$deleted = self::capture(
			static function () use ( $conn, $path ) {
				return ftp_delete( $conn, $path );
			},
			$warning
		);
		return $deleted ? '' : ( '' !== $warning ? $warning : __( 'The server refused to delete the file.', 'symelo-backups-and-migration' ) );
	}

	public function close(): void {
		if ( null !== $this->conn ) {
			self::quiet( 'ftp_close', $this->conn );
			$this->conn = null;
		}
	}

	/**
	 * Transfer result.
	 *
	 * @param string $status         done, stopped or failed.
	 * @param string $error          Server reply.
	 * @param bool   $resume_refused Whether the server seems not to support resuming.
	 * @return array{status: string, error: string, resume_refused: bool}
	 */
	private static function result( string $status, string $error = '', bool $resume_refused = false ): array {
		return array(
			'status'         => $status,
			'error'          => $error,
			'resume_refused' => $resume_refused,
		);
	}

	/**
	 * After a failed FTPS login, throw the TLS problem behind it, if any:
	 * a failed TLS handshake, or a server that doesn't accept AUTH TLS
	 * (asked on a new connection that sends nothing else). Returns when the
	 * failure wasn't about TLS.
	 *
	 * @param string   $host     Server.
	 * @param int      $port     Port.
	 * @param int      $timeout  Seconds to wait for the server.
	 * @param string[] $warnings Warnings ftp_login() raised.
	 * @throws \RuntimeException When TLS is the problem.
	 */
	private static function tls_login_problem( string $host, int $port, int $timeout, array $warnings ): void {
		foreach ( $warnings as $text ) {
			if ( preg_match( '/\b(?:SSL|TLS)\b/i', $text ) ) {
				throw new \RuntimeException(
					esc_html(
						sprintf(
							/* translators: %s: error from PHP or the server */
							__( 'The encrypted connection (TLS) to the server couldn\'t be set up, so the plugin didn\'t send your password: %s. Check that the server offers FTP over TLS (explicit FTPS) on this port, or use SFTP.', 'symelo-backups-and-migration' ),
							rtrim( Redactor::clean( $text ), '.' )
						)
					)
				);
			}
		}

		$probe = self::quiet( 'ftp_connect', $host, $port, $timeout );
		if ( ! $probe ) {
			return;
		}
		$reply = self::quiet( 'ftp_raw', $probe, 'AUTH TLS' );
		self::quiet( 'ftp_close', $probe );
		$first = is_array( $reply ) && isset( $reply[0] ) ? (string) $reply[0] : '';
		if ( '' !== $first && '234' !== substr( $first, 0, 3 ) ) {
			throw new \RuntimeException( esc_html__( 'The server doesn\'t accept TLS encryption (FTPS), so the plugin didn\'t send your password. Ask your host to turn on FTP over TLS (explicit FTPS), or use SFTP. Choose plain FTP only for a server in your own network.', 'symelo-backups-and-migration' ) );
		}
	}

	/**
	 * Whether the server encrypts data connections: PROT P again on the
	 * logged-in FTPS connection, answered with 2xx. PHP doesn't say whether
	 * its own PROT P (sent during ftp_login()) was accepted.
	 *
	 * @param resource|\FTP\Connection $conn Connection.
	 */
	private static function protects_data( $conn ): bool {
		self::quiet( 'ftp_raw', $conn, 'PBSZ 0' );
		$reply = self::quiet( 'ftp_raw', $conn, 'PROT P' );
		return is_array( $reply ) && isset( $reply[0] ) && '2' === substr( (string) $reply[0], 0, 1 );
	}

	/**
	 * Run a callback and keep the last PHP warning it raised (the FTP
	 * extension reports server replies as warnings) instead of printing it.
	 *
	 * @param callable      $callback Callback.
	 * @param string        $warning  Receives the last warning text ('' when none).
	 * @param string[]|null $warnings Receives every warning, when given.
	 * @return mixed
	 */
	private static function capture( callable $callback, string &$warning, ?array &$warnings = null ) {
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capturing FTP server replies.
			static function ( $errno, $errstr ) use ( &$warning, &$warnings ) {
				$warning = trim( (string) preg_replace( '/^ftp_\w+\(\):\s*/', '', (string) $errstr ) );
				if ( is_array( $warnings ) ) {
					$warnings[] = $warning;
				}
				return true;
			}
		);
		try {
			return $callback();
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Call an FTP function, ignoring its warnings.
	 *
	 * @param string $function_name FTP function.
	 * @param mixed  ...$args       Arguments.
	 * @return mixed
	 */
	private static function quiet( string $function_name, ...$args ) {
		$warning = '';
		return self::capture(
			static function () use ( $function_name, $args ) {
				return call_user_func_array( $function_name, $args );
			},
			$warning
		);
	}
}
