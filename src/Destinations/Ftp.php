<?php
/**
 * FTP and explicit FTPS.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\FtpConnection;
use Symelo\Backups\Destinations\Support\FtpExtConnection;
use Symelo\Backups\Destinations\Support\Redactor;
use Symelo\Backups\Destinations\Support\TransientException;
use Symelo\Backups\Support\Message;

defined( 'ABSPATH' ) || exit;

/**
 * FTP / FTPS destination.
 *
 * - Both modes use PHP's FTP extension (Support\FtpExtConnection), like
 *   WordPress's own FTP filesystem: WordPress's HTTP API has no FTP.
 * - FTPS is explicit TLS (AUTH TLS) through ftp_ssl_connect(): the control
 *   connection and the data connections (PROT P) are encrypted. PHP can't
 *   check the server's certificate there, so FTPS protects against
 *   eavesdropping but not against an impostor; the settings say so and
 *   point to SFTP for a verified connection. A server that refuses TLS
 *   gets no password, one that refuses encrypted transfers (PROT P) no
 *   files: there is no fallback to plain FTP. Without ftp_ssl_connect()
 *   (PHP built without OpenSSL), FTPS is unavailable (check(), validate()).
 * - Plain FTP must be chosen explicitly: the password travels unencrypted.
 * - Uploads continue from the size the server reports (SIZE) and stop at the
 *   deadline; servers without SIZE or resuming get a complete upload in one
 *   go instead. Downloads continue with a resume position (REST + RETR).
 * - Listing: MLSD, falling back to LIST (Unix and Windows formats).
 * - Implicit FTPS (port 990) isn't supported.
 *
 * @link https://datatracker.ietf.org/doc/html/rfc4217 (FTP over TLS)
 * @link https://datatracker.ietf.org/doc/html/rfc3659 (SIZE, REST, MLSD)
 */
final class Ftp extends AbstractDestination {

	const MAX_DEPTH   = 8;
	const MAX_ENTRIES = 100000;

	public function type(): string {
		return 'ftp';
	}

	public function label(): string {
		return 'FTP / FTPS';
	}

	public function description(): string {
		return __( 'A web host or NAS that offers FTP, ideally with TLS encryption (FTPS).', 'symelo-backups-and-migration' );
	}

	/**
	 * Unavailable only when neither FTPS nor plain FTP can work here.
	 */
	public function unavailable_reason(): string {
		if ( '' === self::mode_problem( 'tls' ) || '' === self::mode_problem( 'none' ) ) {
			return '';
		}
		return self::mode_problem( 'none' );
	}

	/**
	 * Settings fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		$folder         = self::common_fields()[0];
		$folder['help'] = __( 'Folder for the backups, relative to the folder you land in after logging in. Start with / for an absolute path. Each site gets a subfolder. Keep it outside the public web folder.', 'symelo-backups-and-migration' );

		return array(
			self::field(
				'host',
				__( 'Server', 'symelo-backups-and-migration' ),
				'text',
				array(
					'required'    => true,
					'format'      => 'host',
					'placeholder' => 'ftp.example.com',
				)
			),
			self::field(
				'port',
				__( 'Port', 'symelo-backups-and-migration' ),
				'number',
				array(
					'default' => 21,
					'min'     => 1,
					'max'     => 65535,
				)
			),
			self::field( 'username', __( 'Username', 'symelo-backups-and-migration' ), 'text', array( 'required' => true ) ),
			self::field( 'password', __( 'Password', 'symelo-backups-and-migration' ), 'secret', array( 'required' => true ) ),
			self::field(
				'encryption',
				__( 'Encryption', 'symelo-backups-and-migration' ),
				'select',
				array(
					'default' => 'tls',
					'options' => array(
						'tls'  => __( 'Require TLS (explicit FTPS)', 'symelo-backups-and-migration' ),
						'none' => __( 'None: plain FTP (not recommended)', 'symelo-backups-and-migration' ),
					),
					'help'    => __( 'With TLS (FTPS), your password, the file names and the backups travel encrypted. FTPS encrypts the connection but, like WordPress\'s own FTP updates, can\'t check the server\'s certificate: for a verified connection, use SFTP. With plain FTP, your password and the backups travel unencrypted and can be read on the way: only choose it for a server in your own network.', 'symelo-backups-and-migration' ),
				)
			),
			self::field(
				'passive',
				__( 'Passive mode', 'symelo-backups-and-migration' ),
				'checkbox',
				array(
					'default' => true,
					'help'    => __( 'Leave this on unless your host tells you otherwise; it works through most firewalls.', 'symelo-backups-and-migration' ),
				)
			),
			$folder,
		);
	}

	/**
	 * Saved settings that can't work on this server count as problems.
	 *
	 * @param DestinationConfig $config Config.
	 * @return string[]
	 */
	public function check( DestinationConfig $config ): array {
		$errors  = parent::check( $config );
		$problem = self::mode_problem( (string) $config->get( 'encryption', 'tls' ) );
		if ( '' !== $problem ) {
			$errors[] = $problem;
		}
		return $errors;
	}

	/**
	 * FTP needs PHP's FTP extension; FTPS also needs it built with OpenSSL.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return string[]
	 */
	public function validate( array $values ): array {
		$problem = self::mode_problem( (string) ( $values['encryption'] ?? 'tls' ) );
		return '' !== $problem ? array( $problem ) : array();
	}

	/**
	 * Upload from the offset the server confirms until done or out of time.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $local_file  Absolute path.
	 * @param string               $remote_name Relative name.
	 * @param array<string, mixed> $state       State.
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException On permanent failure.
	 */
	public function upload( DestinationConfig $config, string $local_file, string $remote_name, array $state, float $deadline ): array {
		return $this->guarded(
			$state,
			$deadline,
			function ( array $state ) use ( $config, $local_file, $remote_name, $deadline ) {
				$size = self::local_size( $local_file );
				if ( isset( $state['size'] ) && (int) $state['size'] !== $size ) {
					$state = array();
				}
				$resumable = empty( $state['no_resume'] );

				$conn = $this->connect( $config );
				try {
					$path = $this->path( $config, $conn, $remote_name );

					$offset = 0;
					if ( $resumable && ! empty( $state['bytes'] ) ) {
						$remote = $conn->size( $path );
						if ( $remote < 0 ) {
							// No SIZE support (or the partial file is gone): start over, in one go.
							$resumable          = false;
							$state['no_resume'] = true;
						} else {
							$offset = min( $remote, $size );
						}
					}
					if ( 0 === $offset ) {
						$conn->make_dirs( dirname( $path ) );
					}

					$handle = @fopen( $local_file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Streaming a local backup file.
					if ( ! $handle || ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) ) {
						if ( $handle ) {
							fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						}
						/* translators: %s: file name */
						throw new \RuntimeException( esc_html( sprintf( __( 'The backup file %s can\'t be opened.', 'symelo-backups-and-migration' ), basename( $local_file ) ) ) );
					}
					try {
						$result   = $conn->put( $path, $handle, $offset, $deadline, $resumable );
						$position = (int) ftell( $handle );
					} finally {
						fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					}

					if ( 'stopped' === $result['status'] ) {
						// The server keeps what it received; the next call continues from its size.
						return self::progress( $state, max( $offset, $position ), $size, false );
					}
					if ( 'done' !== $result['status'] ) {
						if ( $offset > 0 && $result['resume_refused'] ) {
							// No REST support: next time, send the whole file in one go.
							$state['no_resume'] = true;
							$state['bytes']     = 0;
						}
						return $this->transient( $state, $this->ftp_error( $result['error'], __( 'Uploading the backup file failed.', 'symelo-backups-and-migration' ) ) );
					}

					$remote = $conn->size( $path );
					if ( $remote >= 0 && $remote !== $size ) {
						$state['bytes'] = 0;
						return $this->transient( $state, new TransientException( __( 'The uploaded file on the server has the wrong size, so it is sent again.', 'symelo-backups-and-migration' ) ) );
					}

					unset( $state['no_resume'] );
					return self::progress( $state, $size, $size, true );
				} finally {
					$conn->close();
				}
			}
		);
	}

	/**
	 * Remove the partial file of an unfinished upload (e.g. when a job is cancelled).
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $remote_name Relative name.
	 * @param array<string, mixed> $state       State from upload().
	 */
	public function abort_upload( DestinationConfig $config, string $remote_name, array $state ): void {
		if ( empty( $state['done'] ) && ! empty( $state['bytes'] ) ) {
			$this->delete( $config, $remote_name );
		}
	}

	/**
	 * Download from the saved offset until done or out of time.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $remote_name Relative name.
	 * @param string               $local_file  Absolute target path.
	 * @param array<string, mixed> $state       State.
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException On permanent failure.
	 */
	public function download( DestinationConfig $config, string $remote_name, string $local_file, array $state, float $deadline ): array {
		return $this->guarded(
			$state,
			$deadline,
			function ( array $state ) use ( $config, $remote_name, $local_file, $deadline ) {
				$conn = $this->connect( $config );
				try {
					$path = $this->path( $config, $conn, $remote_name );
					$size = $conn->size( $path );

					$resume = isset( $state['size'] ) && (int) $state['size'] === $size && empty( $state['no_resume'] ) ? (int) ( $state['bytes'] ?? 0 ) : 0;
					$offset = self::prepare_local( $local_file, $resume );

					$handle = @fopen( $local_file, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local download target.
					if ( ! $handle || ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) ) {
						if ( $handle ) {
							fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						}
						/* translators: %s: file name */
						throw new \RuntimeException( esc_html( sprintf( __( 'The file %s can\'t be written. Check the free disk space and file permissions.', 'symelo-backups-and-migration' ), basename( $local_file ) ) ) );
					}
					try {
						$result = $conn->get( $path, $handle, $offset, $deadline, $size >= 0 );
					} finally {
						fflush( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fflush
						fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
					}
				} finally {
					$conn->close();
				}

				clearstatcache( true, $local_file );
				$bytes = (int) filesize( $local_file );

				if ( 'stopped' === $result['status'] ) {
					return self::progress( $state, $bytes, $size, false );
				}
				if ( 'done' !== $result['status'] ) {
					if ( $offset > 0 && $result['resume_refused'] ) {
						// No REST support: next time, download the whole file in one go.
						$state['no_resume'] = true;
						$state['bytes']     = 0;
					}
					return $this->transient( $state, $this->ftp_error( $result['error'], __( 'Downloading the backup file failed.', 'symelo-backups-and-migration' ) ) );
				}
				if ( $size >= 0 && $bytes !== $size ) {
					$state['bytes'] = 0;
					return $this->transient( $state, new TransientException( __( 'The downloaded file has the wrong size, so it is downloaded again.', 'symelo-backups-and-migration' ) ) );
				}

				return self::progress( $state, $bytes, $bytes, true );
			}
		);
	}

	/**
	 * Files under a relative prefix (recursive).
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix.
	 * @return array<int, array{name: string, size: int, modified: int}>|\WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix ) {
		try {
			$conn = $this->connect( $config );
			try {
				$base   = $this->base( $config, $conn );
				$prefix = ltrim( $prefix, '/' );
				$start  = false !== strrpos( $prefix, '/' ) ? self::clean_name( substr( $prefix, 0, strrpos( $prefix, '/' ) ) ) : '';

				$files = array();
				$queue = array( array( $start, 0 ) );
				$count = 0;
				while ( $queue ) {
					list( $relative, $depth ) = array_shift( $queue );
					$entries                  = $this->list_dir( $conn, $base . ( '' !== $relative ? '/' . $relative : '' ) );
					foreach ( $entries as $entry ) {
						if ( ++$count > self::MAX_ENTRIES ) {
							break 2;
						}
						$child = ( '' !== $relative ? $relative . '/' : '' ) . $entry['name'];
						if ( 'dir' === $entry['type'] ) {
							if ( $depth < self::MAX_DEPTH && ( 0 === strpos( $child . '/', $prefix ) || 0 === strpos( $prefix, $child . '/' ) ) ) {
								$queue[] = array( $child, $depth + 1 );
							}
						} elseif ( 'file' === $entry['type'] && ( '' === $prefix || 0 === strpos( $child, $prefix ) ) ) {
							$files[] = array(
								'name'     => $child,
								'size'     => $entry['size'],
								'modified' => $entry['modified'],
							);
						}
					}
				}
			} finally {
				$conn->close();
			}

			return $files;
		} catch ( \Exception $e ) {
			return self::wp_error( Redactor::clean( Message::of( $e ) ), 'list' );
		}
	}

	/**
	 * Delete a file. Missing files count as deleted.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative name.
	 * @return true|\WP_Error
	 */
	public function delete( DestinationConfig $config, string $remote_name ) {
		try {
			$conn = $this->connect( $config );
			try {
				$path   = $this->path( $config, $conn, $remote_name );
				$error  = $conn->delete( $path );
				$exists = '' !== $error && $conn->size( $path ) >= 0;
			} finally {
				$conn->close();
			}
			if ( $exists ) {
				/* translators: %s: error from the server */
				return self::wp_error( sprintf( __( 'Deleting the backup file failed: %s', 'symelo-backups-and-migration' ), $error ), 'delete' );
			}
			return true;
		} catch ( \Exception $e ) {
			return self::wp_error( Redactor::clean( Message::of( $e ) ), 'delete' );
		}
	}

	/**
	 * Why a mode can't be used on this server, or ''.
	 *
	 * @param string $encryption tls or none.
	 */
	private static function mode_problem( string $encryption ): string {
		if ( ! function_exists( 'ftp_connect' ) ) {
			return 'none' === $encryption
				? __( 'This server\'s PHP doesn\'t have its FTP extension, so FTP can\'t be used. Ask your host to enable PHP\'s FTP extension, or use SFTP.', 'symelo-backups-and-migration' )
				: __( 'This server\'s PHP doesn\'t have its FTP extension, so FTPS can\'t be used. Ask your host to enable PHP\'s FTP extension with OpenSSL, or use SFTP.', 'symelo-backups-and-migration' );
		}
		if ( 'none' !== $encryption && ! function_exists( 'ftp_ssl_connect' ) ) {
			return __( 'This server\'s PHP has its FTP extension, but without OpenSSL, so FTPS (FTP with TLS) can\'t be used. Ask your host to enable PHP\'s FTP extension with OpenSSL, or use SFTP.', 'symelo-backups-and-migration' );
		}
		return '';
	}

	/**
	 * Whether the destination uses FTPS.
	 *
	 * @param DestinationConfig $config Config.
	 */
	private static function uses_tls( DestinationConfig $config ): bool {
		return 'none' !== $config->get( 'encryption', 'tls' );
	}

	/**
	 * Server name.
	 *
	 * @param DestinationConfig $config Config.
	 */
	private static function host( DestinationConfig $config ): string {
		return trim( (string) $config->get( 'host' ) );
	}

	/**
	 * Port (21 when the setting isn't usable).
	 *
	 * @param DestinationConfig $config Config.
	 */
	private static function port( DestinationConfig $config ): int {
		$port = (int) $config->get( 'port', 21 );
		return $port > 0 && $port < 65536 ? $port : 21;
	}

	/**
	 * Seconds to wait for the server.
	 */
	private static function timeout(): int {
		/**
		 * Seconds to wait for the FTP server (connecting and each reply).
		 *
		 * @param int $timeout Seconds.
		 */
		return max( 5, (int) apply_filters( 'symelo_backups_ftp_timeout', 30 ) );
	}

	/**
	 * Connect and log in through PHP's FTP extension: explicit FTPS
	 * (ftp_ssl_connect(), no fallback to plain FTP) or plain FTP.
	 *
	 * @param DestinationConfig $config Config.
	 * @throws \RuntimeException|TransientException When the settings can't work or connecting fails.
	 */
	private function connect( DestinationConfig $config ): FtpConnection {
		$errors = $this->check( $config );
		if ( $errors ) {
			throw new \RuntimeException( esc_html( implode( ' ', $errors ) ) );
		}

		$password = (string) $config->get( 'password' );
		Redactor::remember( $password );
		$username = trim( (string) $config->get( 'username' ) );
		$passive  = (bool) $config->get( 'passive', true );

		return new FtpExtConnection( self::host( $config ), self::port( $config ), $username, $password, $passive, self::timeout(), self::uses_tls( $config ) );
	}

	/**
	 * Folder that holds the site folders: relative to the login folder, or
	 * absolute when the setting starts with "/".
	 *
	 * @param DestinationConfig $config Config.
	 * @param FtpConnection     $conn   Connection.
	 * @throws \RuntimeException When the folder setting is invalid.
	 */
	private function base( DestinationConfig $config, FtpConnection $conn ): string {
		try {
			$folder = self::clean_name( $config->folder() );
		} catch ( \InvalidArgumentException $e ) {
			throw new \RuntimeException( esc_html( Message::of( $e ) ) );
		}
		if ( '/' === substr( trim( (string) $config->get( 'folder', '' ) ), 0, 1 ) ) {
			return '/' . $folder;
		}
		return rtrim( $conn->home(), '/' ) . '/' . $folder;
	}

	/**
	 * Remote path of a relative name.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param FtpConnection     $conn        Connection.
	 * @param string            $remote_name Relative name.
	 * @throws \RuntimeException When the name is invalid.
	 */
	private function path( DestinationConfig $config, FtpConnection $conn, string $remote_name ): string {
		try {
			return $this->base( $config, $conn ) . '/' . self::clean_name( $remote_name );
		} catch ( \InvalidArgumentException $e ) {
			throw new \RuntimeException( esc_html( Message::of( $e ) ) );
		}
	}

	/**
	 * Entries of one folder.
	 *
	 * @param FtpConnection $conn Connection.
	 * @param string        $dir  Absolute folder.
	 * @return array<int, array{name: string, type: string, size: int, modified: int}>
	 */
	private function list_dir( FtpConnection $conn, string $dir ): array {
		$entries = array();
		foreach ( $conn->listing( $dir ) as $item ) {
			$entry = is_array( $item ) ? self::parse_mlsd_entry( $item ) : self::parse_list_line( (string) $item );
			if ( null !== $entry ) {
				$entries[] = $entry;
			}
		}
		return $entries;
	}

	/**
	 * One MLSD entry (facts with lowercase keys, plus "name").
	 *
	 * @param array<string, string> $item Facts.
	 * @return array{name: string, type: string, size: int, modified: int}|null
	 */
	private static function parse_mlsd_entry( array $item ): ?array {
		$type = strtolower( (string) ( $item['type'] ?? '' ) );
		$name = basename( (string) ( $item['name'] ?? '' ) );
		if ( '' === $name || ! in_array( $type, array( 'file', 'dir' ), true ) ) {
			return null;
		}
		$modify = (string) ( $item['modify'] ?? '' );
		return array(
			'name'     => $name,
			'type'     => $type,
			'size'     => (int) ( $item['size'] ?? 0 ),
			'modified' => preg_match( '/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})/', $modify, $m ) ? (int) gmmktime( (int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1] ) : 0,
		);
	}

	/**
	 * One LIST line (Unix "ls -l" or Windows/IIS format).
	 *
	 * @param string $line Line.
	 * @return array{name: string, type: string, size: int, modified: int}|null
	 */
	private static function parse_list_line( string $line ): ?array {
		// Unix: "-rw-r--r-- 1 owner group 1234 Oct 12 19:15 name" (or a year instead of the time).
		if ( preg_match( '/^([\-dl])\S{9}\S*\s+\d+\s+\S+\s+\S+\s+(\d+)\s+(\w{3}\s+\d{1,2}\s+(?:\d{1,2}:\d{2}|\d{4}))\s+(.+)$/', $line, $m ) ) {
			$name = $m[4];
			if ( 'l' === $m[1] || '.' === $name || '..' === $name ) {
				return null;
			}
			$time = strtotime( $m[3] . ' UTC' );
			if ( $time && $time > time() + DAY_IN_SECONDS ) {
				$time = strtotime( '-1 year', $time ); // "Mon DD HH:MM" means within the last year.
			}
			return array(
				'name'     => $name,
				'type'     => 'd' === $m[1] ? 'dir' : 'file',
				'size'     => (int) $m[2],
				'modified' => (int) $time,
			);
		}

		// Windows: "10-12-26  07:15PM       <DIR>          name" or "...  1234 name".
		if ( preg_match( '/^(\d{2}-\d{2}-\d{2,4})\s+(\d{1,2}:\d{2}[AP]M)\s+(<DIR>|\d+)\s+(.+)$/i', $line, $m ) ) {
			$time = strtotime( $m[1] . ' ' . $m[2] . ' UTC' );
			return array(
				'name'     => $m[4],
				'type'     => '<DIR>' === strtoupper( $m[3] ) ? 'dir' : 'file',
				'size'     => '<DIR>' === strtoupper( $m[3] ) ? 0 : (int) $m[3],
				'modified' => (int) $time,
			);
		}

		return null;
	}

	/**
	 * Exception for a failed transfer: thrown at once for permission, path
	 * and space problems (FTP 5xx replies); returned as a TransientException
	 * (to be retried) otherwise.
	 *
	 * @param string $reply Server reply (or transport error).
	 * @param string $what  What failed.
	 * @throws \RuntimeException For permanent problems.
	 */
	private function ftp_error( string $reply, string $what ): TransientException {
		$message = Redactor::clean( trim( $what . ' ' . $reply ) );
		if ( preg_match( '/\b(550|551|552|553|530|532)\b|permission|denied|quota|space|not allowed/i', $reply ) ) {
			throw new \RuntimeException( esc_html( $message ) );
		}
		return new TransientException( esc_html( $message ) );
	}
}
