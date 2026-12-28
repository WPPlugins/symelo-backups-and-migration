<?php
/**
 * SFTP (SSH File Transfer Protocol).
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\Redactor;
use Symelo\Backups\Destinations\Support\TransientException;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Vendor\phpseclib3\Crypt\PublicKeyLoader;
use Symelo\Backups\Vendor\phpseclib3\Exception\ConnectionClosedException;
use Symelo\Backups\Vendor\phpseclib3\Exception\NoKeyLoadedException;
use Symelo\Backups\Vendor\phpseclib3\Exception\TimeoutException;
use Symelo\Backups\Vendor\phpseclib3\Net\SFTP as SftpClient;

defined( 'ABSPATH' ) || exit;

/**
 * SFTP through the bundled phpseclib 3 (pure PHP, prefixed namespace).
 *
 * Security: the server's host key is pinned by its SHA-256 fingerprint
 * (the "SHA256:…" form OpenSSH prints). Before anything is sent, the key is
 * fetched (phpseclib verifies the server's signature over the key exchange)
 * and compared; credentials are only sent to a server whose key matches.
 * With no fingerprint saved, test() connects without logging in and reports
 * the fingerprint so the admin can check and save it (trust on first use,
 * confirmed by a person). Transfers refuse to run without a pinned key.
 *
 * Transfers: uploads write from the saved offset (the remote file is
 * truncated only at the start) and stream from the local file through a
 * callback that stops at the deadline; downloads read ranges with an offset.
 * Listing walks folders recursively.
 *
 * @link https://phpseclib.com/docs/sftp
 * @link https://phpseclib.com/docs/connect (host key verification)
 * @link https://api.phpseclib.com/3.0/phpseclib3/Net/SFTP.html
 * @link https://datatracker.ietf.org/doc/html/draft-ietf-secsh-filexfer-02
 */
final class Sftp extends AbstractDestination {

	/**
	 * SFTP file types (draft-ietf-secsh-filexfer-02 permissions, as phpseclib reports them).
	 */
	const TYPE_FILE = 1;
	const TYPE_DIR  = 2;

	/**
	 * Limits for the recursive listing.
	 */
	const MAX_DEPTH   = 8;
	const MAX_ENTRIES = 100000;

	/**
	 * SFTP status codes that won't change by retrying.
	 */
	const PERMANENT_ERRORS = array( 'PERMISSION_DENIED', 'NO_SUCH_FILE', 'NO_SUCH_PATH', 'WRITE_PROTECT', 'NO_SPACE_ON_FILESYSTEM', 'QUOTA_EXCEEDED', 'INVALID_FILENAME', 'FILE_IS_A_DIRECTORY', 'NOT_A_DIRECTORY', 'OP_UNSUPPORTED' );

	public function type(): string {
		return 'sftp';
	}

	public function label(): string {
		return 'SFTP';
	}

	public function description(): string {
		return __( 'Any server you can reach over SSH: a storage box, a VPS or a NAS. Encrypted, with the server\'s identity checked.', 'symelo-backups-and-migration' );
	}

	public function unavailable_reason(): string {
		if ( ! class_exists( SftpClient::class ) ) {
			return __( 'The bundled SFTP library is missing. Reinstall the plugin.', 'symelo-backups-and-migration' );
		}
		if ( PHP_VERSION_ID < 80000 && ( (int) ini_get( 'mbstring.func_overload' ) & 2 ) ) { // phpcs:ignore PHPCompatibility.IniDirectives.RemovedIniDirectives.mbstring_func_overloadDeprecated -- Only checked on PHP 7, where phpseclib can't work with it.
			return __( 'SFTP doesn\'t work while the PHP setting mbstring.func_overload is on. Ask your host to turn it off.', 'symelo-backups-and-migration' );
		}
		return '';
	}

	/**
	 * Settings fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		$fields = array(
			self::field(
				'host',
				__( 'Server', 'symelo-backups-and-migration' ),
				'text',
				array(
					'required'    => true,
					'format'      => 'host',
					'placeholder' => 'backup.example.com',
				)
			),
			self::field(
				'port',
				__( 'Port', 'symelo-backups-and-migration' ),
				'number',
				array(
					'default' => 22,
					'min'     => 1,
					'max'     => 65535,
				)
			),
			self::field( 'username', __( 'Username', 'symelo-backups-and-migration' ), 'text', array( 'required' => true ) ),
			self::field(
				'auth',
				__( 'Sign in with', 'symelo-backups-and-migration' ),
				'select',
				array(
					'default' => 'password',
					'options' => array(
						'password' => __( 'Password', 'symelo-backups-and-migration' ),
						'key'      => __( 'Private key', 'symelo-backups-and-migration' ),
					),
					'help'    => __( 'A private key that is used only for backups is the safest choice.', 'symelo-backups-and-migration' ),
				)
			),
			self::field(
				'password',
				__( 'Password', 'symelo-backups-and-migration' ),
				'secret',
				array(
					'required' => true,
					'show_if'  => array( 'auth' => 'password' ),
				)
			),
			self::field(
				'private_key',
				__( 'Private key', 'symelo-backups-and-migration' ),
				'secret',
				array(
					'required'    => true,
					'multiline'   => true,
					'show_if'     => array( 'auth' => 'key' ),
					'placeholder' => '-----BEGIN OPENSSH PRIVATE KEY-----',
					'help'        => __( 'Paste the whole private key (OpenSSH, PEM or PuTTY format). Add its public key to ~/.ssh/authorized_keys on the server.', 'symelo-backups-and-migration' ),
				)
			),
			self::field(
				'passphrase',
				__( 'Key passphrase', 'symelo-backups-and-migration' ),
				'secret',
				array(
					'show_if' => array( 'auth' => 'key' ),
					'help'    => __( 'Only if the private key is protected with a passphrase.', 'symelo-backups-and-migration' ),
				)
			),
			self::field(
				'fingerprint',
				__( 'Host key fingerprint', 'symelo-backups-and-migration' ),
				'text',
				array(
					'format'      => 'fingerprint',
					'placeholder' => 'SHA256:…',
					'help'        => __( 'Proves that the plugin talks to your server and not an impostor. Leave it empty and click Test: the plugin shows the server\'s fingerprint without logging in. Compare it with the one from your host (or run ssh-keyscan host | ssh-keygen -lf - on a trusted computer), then save it.', 'symelo-backups-and-migration' ),
				)
			),
		);

		$folder         = self::common_fields()[0];
		$folder['help'] = __( 'Folder for the backups, relative to the folder you land in after logging in (usually your home folder). Start with / for an absolute path. Each site gets a subfolder.', 'symelo-backups-and-migration' );
		$fields[]       = $folder;

		return $fields;
	}

	/**
	 * Without a pinned key: report the fingerprint (no login). With one:
	 * write, list, read back and delete a test file.
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	public function test( DestinationConfig $config ) {
		$errors = $this->check( $config );
		if ( $errors ) {
			return self::wp_error( implode( ' ', $errors ), 'incomplete' );
		}

		if ( '' === self::normalize_fingerprint( (string) $config->get( 'fingerprint' ) ) ) {
			try {
				$sftp        = $this->open( $config );
				$host_key    = $sftp->getServerPublicHostKey();
				$fingerprint = is_string( $host_key ) ? self::fingerprint( $host_key ) : '';
				$sftp->disconnect();
			} catch ( \Throwable $e ) {
				return self::wp_error( $this->connect_message( $e, $config ), 'test' );
			}
			if ( '' === $fingerprint ) {
				return self::wp_error( __( 'The server\'s identity couldn\'t be verified (its key exchange signature is invalid). Don\'t use this server until your host has checked it.', 'symelo-backups-and-migration' ), 'test' );
			}
			return self::wp_error(
				sprintf(
					/* translators: 1: key type, e.g. ssh-ed25519, 2: fingerprint */
					__( 'The server answered with a %1$s host key with the fingerprint %2$s. Check that it matches the fingerprint your host gives you, then save it as the host key fingerprint and test again. The plugin hasn\'t logged in yet.', 'symelo-backups-and-migration' ),
					strtok( (string) $host_key, ' ' ),
					$fingerprint
				),
				'sftp_fingerprint',
				array(
					'fingerprint' => $fingerprint,
					'key_type'    => (string) strtok( (string) $host_key, ' ' ),
				)
			);
		}

		return $this->run_test( $config );
	}

	/**
	 * Upload from the saved offset until done or out of time.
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

				$sftp = $this->connect( $config );
				$path = $this->path( $config, $remote_name );

				// Where to continue: what we sent and the server confirmed.
				$offset = 0;
				if ( ! empty( $state['bytes'] ) ) {
					$stat   = $sftp->stat( $path );
					$offset = is_array( $stat ) ? min( (int) $state['bytes'], (int) ( $stat['size'] ?? 0 ) ) : 0;
				}
				if ( 0 === $offset ) {
					$this->make_dirs( $sftp, dirname( $path ) );
				}

				$handle = @fopen( $local_file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Streaming a local backup file.
				if ( ! $handle || ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) ) {
					/* translators: %s: file name */
					throw new \RuntimeException( esc_html( sprintf( __( 'The backup file %s can\'t be opened.', 'symelo-backups-and-migration' ), basename( $local_file ) ) ) );
				}

				$sent   = 0;
				$reader = static function ( $length ) use ( $handle, $deadline, &$sent ) {
					// Stop at the deadline (after sending something) so the slice can end.
					if ( $sent > 0 && microtime( true ) >= $deadline ) {
						return null;
					}
					$data = fread( $handle, max( 1, (int) $length ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					if ( false === $data || '' === $data ) {
						return null;
					}
					$sent += strlen( $data );
					return $data;
				};

				try {
					// Offset 0 truncates the remote file; later calls write from the offset.
					$ok = 0 === $offset
						? $sftp->put( $path, $reader, SftpClient::SOURCE_CALLBACK )
						: $sftp->put( $path, $reader, SftpClient::SOURCE_CALLBACK, $offset );
				} catch ( ConnectionClosedException | TimeoutException $e ) {
					throw new TransientException( esc_html( __( 'The connection to the server broke off during the upload.', 'symelo-backups-and-migration' ) . ' ' . Message::of( $e ) ) );
				} finally {
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}

				if ( ! $ok ) {
					$this->fail_sftp( $sftp, __( 'Uploading the backup file failed.', 'symelo-backups-and-migration' ) );
				}

				$bytes = $offset + $sent;
				if ( $bytes >= $size ) {
					$stat = $sftp->stat( $path );
					if ( ! is_array( $stat ) || (int) ( $stat['size'] ?? -1 ) !== $size ) {
						$sftp->disconnect();
						$state['bytes'] = 0;
						return $this->transient( $state, new TransientException( __( 'The uploaded file on the server has the wrong size, so it is sent again.', 'symelo-backups-and-migration' ) ) );
					}
				}
				$sftp->disconnect();

				return self::progress( $state, $bytes, $size, $bytes >= $size );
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
		if ( ! empty( $state['done'] ) || empty( $state['bytes'] ) ) {
			return;
		}
		$this->delete( $config, $remote_name );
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
				$sftp = $this->connect( $config );
				$path = $this->path( $config, $remote_name );
				$stat = $sftp->stat( $path );
				if ( ! is_array( $stat ) ) {
					$this->fail_sftp( $sftp, __( 'The backup file wasn\'t found on the server.', 'symelo-backups-and-migration' ) );
				}
				$size = (int) ( $stat['size'] ?? 0 );

				$resume = isset( $state['size'] ) && (int) $state['size'] === $size ? (int) ( $state['bytes'] ?? 0 ) : 0;
				$offset = self::prepare_local( $local_file, $resume );

				$out = @fopen( $local_file, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local download target.
				if ( ! $out ) {
					/* translators: %s: file name */
					throw new \RuntimeException( esc_html( sprintf( __( 'The file %s can\'t be written. Check the free disk space and file permissions.', 'symelo-backups-and-migration' ), basename( $local_file ) ) ) );
				}

				$written = 0;
				$writer  = static function ( $data ) use ( $out, &$written ) {
					$written += (int) fwrite( $out, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				};
				$last    = 0.0;

				try {
					while ( $offset < $size ) {
						$started = microtime( true );
						$length  = (int) min( self::DOWNLOAD_CHUNK_SIZE, $size - $offset );
						$written = 0;
						$result  = $sftp->get( $path, $writer, $offset, $length );
						$offset += $written;
						if ( false === $result || 0 === $written ) {
							$this->fail_sftp( $sftp, __( 'Downloading the backup file failed.', 'symelo-backups-and-migration' ) );
						}
						$last = microtime( true ) - $started;
						if ( ! self::has_time( $deadline, $last ) ) {
							break;
						}
					}
				} catch ( TransientException | ConnectionClosedException | TimeoutException $e ) {
					// Keep what arrived so far; retry later.
					return $this->transient( self::progress( $state, $offset, $size, false ), $e );
				} finally {
					fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				}
				$sftp->disconnect();

				return self::progress( $state, $offset, $size, $offset >= $size );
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
			$sftp   = $this->connect( $config );
			$base   = $this->base( $config );
			$prefix = ltrim( $prefix, '/' );
			$start  = false !== strrpos( $prefix, '/' ) ? substr( $prefix, 0, strrpos( $prefix, '/' ) ) : '';
			if ( '' !== $start ) {
				$start = self::clean_name( $start );
			}

			$files = array();
			$queue = array( array( $start, 0 ) );
			$count = 0;
			while ( $queue ) {
				list( $relative, $depth ) = array_shift( $queue );
				$entries                  = $sftp->rawlist( $base . ( '' !== $relative ? '/' . $relative : '' ) );
				if ( ! is_array( $entries ) ) {
					if ( '' === $relative && '' === $start ) {
						break; // The folder doesn't exist yet: no backups.
					}
					continue;
				}
				foreach ( $entries as $name => $attributes ) {
					$name = (string) $name;
					if ( '.' === $name || '..' === $name || ++$count > self::MAX_ENTRIES ) {
						continue;
					}
					$child = ( '' !== $relative ? $relative . '/' : '' ) . $name;
					$type  = (int) ( $attributes['type'] ?? 0 );
					if ( self::TYPE_DIR === $type ) {
						if ( $depth < self::MAX_DEPTH && ( 0 === strpos( $child . '/', $prefix ) || 0 === strpos( $prefix, $child . '/' ) ) ) {
							$queue[] = array( $child, $depth + 1 );
						}
					} elseif ( self::TYPE_FILE === $type && ( '' === $prefix || 0 === strpos( $child, $prefix ) ) ) {
						$files[] = array(
							'name'     => $child,
							'size'     => (int) ( $attributes['size'] ?? 0 ),
							'modified' => (int) ( $attributes['mtime'] ?? 0 ),
						);
					}
				}
			}
			$sftp->disconnect();

			return $files;
		} catch ( \Throwable $e ) {
			return self::wp_error( $this->connect_message( $e, $config ), 'list' );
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
			$sftp = $this->connect( $config );
			$path = $this->path( $config, $remote_name );
			if ( ! $sftp->delete( $path, false ) && false !== $sftp->stat( $path ) ) {
				/* translators: %s: error from the server */
				return self::wp_error( sprintf( __( 'Deleting the backup file failed: %s', 'symelo-backups-and-migration' ), $sftp->getLastSFTPError() ), 'delete' );
			}
			$sftp->disconnect();
			return true;
		} catch ( \Throwable $e ) {
			return self::wp_error( $this->connect_message( $e, $config ), 'delete' );
		}
	}

	/**
	 * SHA-256 fingerprint of a host key ("type base64" as phpseclib returns it),
	 * in OpenSSH's format: "SHA256:" + unpadded base64.
	 *
	 * @param string $host_key Host key.
	 */
	public static function fingerprint( string $host_key ): string {
		$parts = explode( ' ', trim( $host_key ) );
		$blob  = base64_decode( (string) end( $parts ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- SSH public keys are base64.
		if ( false === $blob || '' === $blob ) {
			return '';
		}
		return 'SHA256:' . rtrim( base64_encode( hash( 'sha256', $blob, true ) ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- OpenSSH fingerprint format.
	}

	/**
	 * A fingerprint as entered ("SHA256:abc…", "abc…", with or without "=")
	 * in the canonical form, or '' when it isn't a SHA-256 fingerprint.
	 *
	 * @param string $value Entered value.
	 */
	public static function normalize_fingerprint( string $value ): string {
		$value = (string) preg_replace( '/\s+/', '', $value );
		$value = (string) preg_replace( '/^SHA256:/i', '', $value );
		$value = rtrim( $value, '=' );
		return preg_match( '#^[A-Za-z0-9+/]{43}$#', $value ) ? 'SHA256:' . $value : '';
	}

	/**
	 * A client for the configured server (not connected yet).
	 *
	 * @param DestinationConfig $config Config.
	 */
	private function open( DestinationConfig $config ): SftpClient {
		$host = trim( (string) $config->get( 'host' ) );
		$port = (int) $config->get( 'port', 22 );

		/**
		 * Seconds to wait for the SFTP server (connecting and each reply).
		 *
		 * @param int $timeout Seconds.
		 */
		$timeout = max( 5, (int) apply_filters( 'symelo_backups_sftp_timeout', 30 ) );

		$sftp = new SftpClient( $host, $port > 0 && $port < 65536 ? $port : 22, $timeout );
		$sftp->setTimeout( $timeout );

		// Not these ciphers: with them, phpseclib reconnects by itself after a
		// garbled reply during login and sends the credentials again without
		// checking the new connection's host key (it validates a host key
		// signature only once per object, so a later check can't catch it).
		// aes128-ctr first (every server offers it) and GCM last: with a cipher
		// list set, phpseclib no longer leaves GCM out for TurboFTP servers,
		// whose GCM is broken.
		$crypt = array_diff( SftpClient::getSupportedEncryptionAlgorithms(), array( 'arcfour256', 'aes192-ctr', 'aes256-ctr' ) );
		$first = array_intersect( $crypt, array( 'aes128-ctr', 'chacha20-poly1305@openssh.com' ) );
		$last  = array_intersect( $crypt, array( 'aes128-gcm@openssh.com', 'aes256-gcm@openssh.com' ) );
		$crypt = array_values( array_merge( $first, array_diff( $crypt, $first, $last ), $last ) );
		$sftp->setPreferredAlgorithms(
			array(
				'client_to_server' => array( 'crypt' => $crypt ),
				'server_to_client' => array( 'crypt' => $crypt ),
			)
		);
		return $sftp;
	}

	/**
	 * Connect, verify the pinned host key, then log in.
	 *
	 * @param DestinationConfig $config Config.
	 * @throws \RuntimeException When the server can't be trusted or reached, or login fails.
	 */
	private function connect( DestinationConfig $config ): SftpClient {
		$errors = $this->check( $config );
		if ( $errors ) {
			throw new \RuntimeException( esc_html( implode( ' ', $errors ) ) );
		}

		$pinned = self::normalize_fingerprint( (string) $config->get( 'fingerprint' ) );
		if ( '' === $pinned ) {
			throw new \RuntimeException( esc_html__( 'The server\'s host key fingerprint isn\'t saved yet. Open the destination, click Test, check the fingerprint and save it.', 'symelo-backups-and-migration' ) );
		}

		try {
			$sftp     = $this->open( $config );
			$host_key = $sftp->getServerPublicHostKey();
		} catch ( \Throwable $e ) {
			throw new TransientException( esc_html( $this->connect_message( $e, $config ) ) );
		}

		$actual = is_string( $host_key ) ? self::fingerprint( $host_key ) : '';
		if ( '' === $actual || ! hash_equals( $pinned, $actual ) ) {
			throw new \RuntimeException(
				esc_html(
					sprintf(
						/* translators: 1: saved fingerprint, 2: fingerprint the server presented */
						__( 'The server\'s host key doesn\'t match the saved fingerprint (saved: %1$s, server: %2$s), so the plugin didn\'t log in. If the server was reinstalled or moved, check the new fingerprint with your host and save it. Otherwise someone may be intercepting the connection.', 'symelo-backups-and-migration' ),
						$pinned,
						'' !== $actual ? $actual : __( 'invalid signature', 'symelo-backups-and-migration' )
					)
				)
			);
		}

		$username = trim( (string) $config->get( 'username' ) );
		try {
			if ( 'key' === $config->get( 'auth', 'password' ) ) {
				$passphrase = (string) $config->get( 'passphrase' );
				Redactor::remember( $passphrase );
				$credential = PublicKeyLoader::load( (string) $config->get( 'private_key' ), '' !== $passphrase ? $passphrase : false );
			} else {
				$credential = (string) $config->get( 'password' );
				Redactor::remember( $credential );
			}
			$logged_in = $sftp->login( $username, $credential );
		} catch ( NoKeyLoadedException $e ) {
			throw new \RuntimeException( esc_html__( 'The private key couldn\'t be read. Check that you pasted the whole key and, if it has one, the right passphrase.', 'symelo-backups-and-migration' ) );
		} catch ( \Throwable $e ) {
			throw new TransientException( esc_html( $this->connect_message( $e, $config ) ) );
		}

		if ( ! $logged_in ) {
			throw new \RuntimeException(
				esc_html(
					'key' === $config->get( 'auth', 'password' )
					? __( 'The server didn\'t accept the private key. Check the username and that the public key is in ~/.ssh/authorized_keys on the server.', 'symelo-backups-and-migration' )
					: __( 'The server didn\'t accept the username and password.', 'symelo-backups-and-migration' )
				)
			);
		}

		return $sftp;
	}

	/**
	 * Folder that holds the site folders: relative to the login folder, or
	 * absolute when the setting starts with "/".
	 *
	 * @param DestinationConfig $config Config.
	 * @throws \RuntimeException When the folder setting is invalid.
	 */
	private function base( DestinationConfig $config ): string {
		$raw = trim( (string) $config->get( 'folder', 'SymeloBackups' ) );
		try {
			$folder = self::clean_name( $config->folder() );
		} catch ( \InvalidArgumentException $e ) {
			throw new \RuntimeException( esc_html( Message::of( $e ) ) );
		}
		return ( '/' === substr( $raw, 0, 1 ) ? '/' : '' ) . $folder;
	}

	/**
	 * Remote path of a relative name.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative name.
	 * @throws \RuntimeException When the name is invalid.
	 */
	private function path( DestinationConfig $config, string $remote_name ): string {
		try {
			return $this->base( $config ) . '/' . self::clean_name( $remote_name );
		} catch ( \InvalidArgumentException $e ) {
			throw new \RuntimeException( esc_html( Message::of( $e ) ) );
		}
	}

	/**
	 * Create a folder and its parents.
	 *
	 * @param SftpClient $sftp Client.
	 * @param string     $dir  Folder.
	 * @throws \RuntimeException When it can't be created.
	 */
	private function make_dirs( SftpClient $sftp, string $dir ): void {
		if ( $sftp->is_dir( $dir ) ) {
			return;
		}
		if ( ! $sftp->mkdir( $dir, -1, true ) && ! $sftp->is_dir( $dir ) ) {
			/* translators: 1: folder, 2: error from the server */
			throw new \RuntimeException( esc_html( sprintf( __( 'The folder %1$s couldn\'t be created on the server: %2$s Check the folder setting and the account\'s permissions.', 'symelo-backups-and-migration' ), $dir, $sftp->getLastSFTPError() ) ) );
		}
	}

	/**
	 * Throw for the last SFTP error: permanent for permission and path
	 * problems, transient for everything else (dropped connections).
	 *
	 * @param SftpClient $sftp Client.
	 * @param string     $what What failed.
	 * @throws \RuntimeException|TransientException Always.
	 */
	private function fail_sftp( SftpClient $sftp, string $what ): void {
		$error   = (string) $sftp->getLastSFTPError();
		$message = Redactor::clean( trim( $what . ' ' . $error ) );
		foreach ( self::PERMANENT_ERRORS as $code ) {
			if ( false !== strpos( $error, $code ) ) {
				throw new \RuntimeException( esc_html( $message ) );
			}
		}
		throw new TransientException( esc_html( $message ) );
	}

	/**
	 * Plain message for connection problems.
	 *
	 * @param \Throwable        $error  Error.
	 * @param DestinationConfig $config Config.
	 */
	private function connect_message( \Throwable $error, DestinationConfig $config ): string {
		$text = Redactor::clean( Message::of( $error ) );
		if ( preg_match( '/Cannot connect|Connection refused|timed out|getaddrinfo|Name or service not known|No route/i', $text ) ) {
			return sprintf(
				/* translators: 1: host, 2: port, 3: error */
				__( 'Couldn\'t connect to %1$s on port %2$d. Check the server name and port, and that the server allows connections from this site\'s IP address. (%3$s)', 'symelo-backups-and-migration' ),
				(string) $config->get( 'host' ),
				(int) $config->get( 'port', 22 ),
				$text
			);
		}
		return $text;
	}
}
