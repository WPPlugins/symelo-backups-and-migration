<?php
/**
 * Backups sent as email attachments.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\TransientException;

defined( 'ABSPATH' ) || exit;

/**
 * Sends each backup file in its own email through wp_mail(), so it works
 * with whatever sends this site's email (for example Symelo SMTP). Files
 * over the size limit are refused with a clear message. Emails can't be
 * listed, downloaded or deleted by the plugin.
 *
 * Attachments grow by about a third when encoded, and mail servers limit
 * the total size (Gmail and Outlook.com: 20–25 MB), hence the default limit
 * of 20 MB per file.
 *
 * @link https://developer.wordpress.org/reference/functions/wp_mail/
 */
final class Email extends AbstractDestination {

	const DEFAULT_MAX_MB = 20;

	public function type(): string {
		return 'email';
	}

	public function label(): string {
		return __( 'Email', 'symelo-backups-and-migration' );
	}

	public function description(): string {
		return __( 'Emails each backup file as an attachment. Only for small sites: mail servers limit the size of attachments.', 'symelo-backups-and-migration' );
	}

	/**
	 * Email can only send.
	 *
	 * @return array{list: bool, download: bool, delete: bool}
	 */
	public function capabilities(): array {
		return array(
			'list'     => false,
			'download' => false,
			'delete'   => false,
		);
	}

	/**
	 * Settings fields (no folder: emails have none).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array {
		return array(
			self::field(
				'recipients',
				__( 'Send to', 'symelo-backups-and-migration' ),
				'text',
				array(
					'required'    => true,
					'format'      => 'emails',
					'placeholder' => 'you@example.com',
					'help'        => __( 'One or more addresses, separated by commas. Backups contain your whole site, including user data: send them only to mailboxes you trust.', 'symelo-backups-and-migration' ),
				)
			),
			self::field(
				'max_size',
				__( 'Largest file (MB)', 'symelo-backups-and-migration' ),
				'number',
				array(
					'default' => self::DEFAULT_MAX_MB,
					'min'     => 1,
					'max'     => 100,
					'help'    => __( 'Files above this size aren\'t emailed. Attachments grow by about a third when sent, and most mail services accept 20 to 25 MB per email in total. Lower the archive split size in the plugin settings so that the parts fit.', 'symelo-backups-and-migration' ),
				)
			),
		);
	}

	/**
	 * Send a small test email with an attachment.
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	public function test( DestinationConfig $config ) {
		$errors = $this->check( $config );
		if ( $errors ) {
			return self::wp_error( implode( ' ', $errors ), 'incomplete' );
		}

		$file = self::temp_file( '.txt' );
		if ( false === file_put_contents( $file, "Symelo Backups test attachment.\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small temporary file in our own folder.
			return self::wp_error( __( 'The test attachment couldn\'t be created in the plugin\'s temporary folder.', 'symelo-backups-and-migration' ), 'test' );
		}

		$site  = self::site_name();
		$error = $this->send(
			$this->recipients( $config ),
			/* translators: %s: site name */
			sprintf( __( 'Test email from Symelo Backups on %s', 'symelo-backups-and-migration' ), $site ),
			sprintf(
				/* translators: %s: site name */
				__( "This is a test from the backup plugin on %s.\n\nIf you can read this and see the attachment symelo-test.txt, backups sent by email will arrive here too.", 'symelo-backups-and-migration' ),
				$site
			),
			array( 'symelo-test.txt' => $file )
		);
		wp_delete_file( $file );

		return '' === $error ? true : self::wp_error( $error, 'test' );
	}

	/**
	 * Email one backup file.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $local_file  Absolute path.
	 * @param string               $remote_name "{site_key}/{id}/{file}".
	 * @param array<string, mixed> $state       State.
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed>
	 * @throws \RuntimeException When the file is too large or sending keeps failing.
	 */
	public function upload( DestinationConfig $config, string $local_file, string $remote_name, array $state, float $deadline ): array {
		return $this->guarded(
			$state,
			$deadline,
			function ( array $state ) use ( $config, $local_file, $remote_name ) {
				$errors = $this->check( $config );
				if ( $errors ) {
					throw new \RuntimeException( esc_html( implode( ' ', $errors ) ) );
				}

				$size  = self::local_size( $local_file );
				$limit = max( 1, (int) $config->get( 'max_size', self::DEFAULT_MAX_MB ) ) * MB_IN_BYTES;
				$parts = explode( '/', trim( $remote_name, '/' ) );
				$file  = (string) end( $parts );
				$id    = count( $parts ) >= 2 ? $parts[ count( $parts ) - 2 ] : '';

				if ( $size > $limit ) {
					throw new \RuntimeException(
						esc_html(
							sprintf(
								/* translators: 1: file name, 2: file size, 3: size limit */
								__( '%1$s is %2$s, more than the email limit of %3$s, so it wasn\'t emailed. Send this site\'s backups to cloud storage or SFTP instead, or lower the archive split size in the plugin settings.', 'symelo-backups-and-migration' ),
								$file,
								size_format( $size, 1 ),
								size_format( $limit )
							)
						)
					);
				}

				$site    = self::site_name();
				$subject = sprintf(
					/* translators: 1: site name, 2: backup ID, 3: which file, e.g. "part 2" */
					__( 'Backup of %1$s: %2$s (%3$s)', 'symelo-backups-and-migration' ),
					$site,
					$id,
					self::describe_file( $file )
				);
				$body = sprintf(
					/* translators: 1: site name, 2: site address, 3: backup ID, 4: file name, 5: file size */
					__( "This email contains one file of a backup of %1\$s (%2\$s).\n\nBackup: %3\$s\nFile: %4\$s (%5\$s)\n\nA backup is made of several files, each sent in its own email: the database, the file archive parts and manifest.json (sent last). Keep all emails of a backup together. To restore, save the attachments in one folder, upload them in Backups → Migration → \"Upload from your computer\", then click Import.\n\nThe backup contains your whole site, including user data and settings. Keep it private, and turn on backup encryption in the plugin settings if it isn't on yet.", 'symelo-backups-and-migration' ),
					$site,
					DestinationManager::home(),
					$id,
					$file,
					size_format( $size, 1 )
				);

				$error = $this->send( $this->recipients( $config ), $subject, $body, array( $file => $local_file ) );
				if ( '' !== $error ) {
					throw new TransientException( esc_html( $error ) );
				}

				return self::progress( $state, $size, $size, true );
			}
		);
	}

	/**
	 * Emails can't be downloaded.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $remote_name Relative name.
	 * @param string               $local_file  Absolute path.
	 * @param array<string, mixed> $state       State.
	 * @param float                $deadline    Deadline.
	 * @return array<string, mixed>
	 * @throws \RuntimeException Always.
	 */
	public function download( DestinationConfig $config, string $remote_name, string $local_file, array $state, float $deadline ): array {
		throw new \RuntimeException( esc_html( $this->unsupported()->get_error_message() ) );
	}

	/**
	 * Emails can't be listed.
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Prefix.
	 * @return \WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix ) {
		return $this->unsupported();
	}

	/**
	 * Emails can't be deleted.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative name.
	 * @return \WP_Error
	 */
	public function delete( DestinationConfig $config, string $remote_name ) {
		return $this->unsupported();
	}

	/**
	 * Valid recipient addresses.
	 *
	 * @param DestinationConfig $config Config.
	 * @return string[]
	 */
	private function recipients( DestinationConfig $config ): array {
		$emails = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $config->get( 'recipients' ), -1, PREG_SPLIT_NO_EMPTY ) as $email ) {
			if ( is_email( $email ) ) {
				$emails[] = $email;
			}
		}
		return array_slice( array_unique( $emails ), 0, 10 );
	}

	/**
	 * Send through wp_mail(); returns '' on success or the error message.
	 *
	 * @param string[]              $to          Recipients.
	 * @param string                $subject     Subject.
	 * @param string                $body        Plain-text body.
	 * @param array<string, string> $attachments File name => absolute path.
	 */
	private function send( array $to, string $subject, string $body, array $attachments ): string {
		if ( ! $to ) {
			return __( 'Enter at least one valid email address to send backups to.', 'symelo-backups-and-migration' );
		}

		$failure = '';
		$catch   = static function ( $error ) use ( &$failure ) {
			if ( is_wp_error( $error ) ) {
				$failure = $error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $catch );
		$sent = wp_mail( $to, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ), $attachments );
		remove_action( 'wp_mail_failed', $catch );

		if ( $sent ) {
			return '';
		}
		return sprintf(
			/* translators: %s: error from the mailer */
			__( 'The email couldn\'t be sent: %s Check this site\'s email setup (for example with Symelo SMTP), and that the mail server accepts attachments of this size.', 'symelo-backups-and-migration' ),
			'' !== $failure ? rtrim( $failure, '.' ) . '.' : __( 'no reason given.', 'symelo-backups-and-migration' )
		);
	}

	/**
	 * Which part of a backup a file is, in words.
	 *
	 * @param string $file File name.
	 */
	private static function describe_file( string $file ): string {
		if ( 'manifest.json' === $file ) {
			return __( 'manifest, sent last', 'symelo-backups-and-migration' );
		}
		if ( false !== strpos( $file, '.database.' ) ) {
			return __( 'database', 'symelo-backups-and-migration' );
		}
		if ( preg_match( '/\.files\.(\d+)\./', $file, $match ) ) {
			/* translators: %d: part number */
			return sprintf( __( 'files, part %d', 'symelo-backups-and-migration' ), (int) $match[1] );
		}
		if ( false !== strpos( $file, '.index.' ) ) {
			return __( 'file index', 'symelo-backups-and-migration' );
		}
		return $file;
	}

	/**
	 * Site name for subjects (decoded, single line).
	 */
	private static function site_name(): string {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		return '' !== $name ? $name : (string) wp_parse_url( DestinationManager::home(), PHP_URL_HOST );
	}
}
