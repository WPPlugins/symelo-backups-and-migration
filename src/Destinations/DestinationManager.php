<?php
/**
 * Configured destinations: storage, validation and tests.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Destinations\Support\Redactor;
use Symelo\Backups\Plugin;
use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Message;
use Symelo\Backups\Support\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Destinations are stored in the option symelo_backups_destinations
 * (autoload off) as id => DestinationConfig::to_storage(). The built-in
 * "local" destination (this server) is synthetic and always first.
 *
 * Saving validates every value against the type's fields(): required
 * fields (when their show_if condition applies), select values within the
 * options, numbers within min/max, text sanitised and checked by its
 * 'format'. Secrets are encrypted with Support\Crypto; a blank secret keeps
 * the stored value, so saved secrets never have to go back to the browser.
 */
final class DestinationManager {

	const OPTION = 'symelo_backups_destinations';

	/**
	 * Most destinations a site can have.
	 */
	const MAX_DESTINATIONS = 50;

	/**
	 * Longest secret accepted (private keys included), in bytes.
	 */
	const MAX_SECRET_BYTES = 32768;

	/**
	 * Settings (besides secrets) that say how to reach or store files, not
	 * where they are. Changing any other setting means another place. Another
	 * app or tenant only counts once somebody signs in with it
	 * (OAuthManager::handle_callback()).
	 */
	const NOT_THE_PLACE = array( 'access_key', 'key_id', 'auth', 'path_style', 'storage_class', 'access_tier', 'sse', 'encryption', 'fingerprint', 'passive', 'max_size', 'client_id', 'tenant' );

	private Plugin $plugin;

	/**
	 * Cached option value for this request.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $stored = null;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hooks (none needed).
	 */
	public function register(): void {
	}

	/**
	 * All destinations, "local" first.
	 *
	 * @return array<string, DestinationConfig>
	 */
	public function all(): array {
		$all = array( Local::ID => Local::config() );
		foreach ( $this->stored() as $id => $stored ) {
			$id = (string) $id;
			if ( Local::ID !== $id && self::is_id( $id ) && is_array( $stored ) ) {
				$all[ $id ] = DestinationConfig::from_storage( $id, $stored );
			}
		}
		return $all;
	}

	/**
	 * One destination.
	 *
	 * @param string $id Destination ID.
	 */
	public function get( string $id ): ?DestinationConfig {
		return $this->all()[ $id ] ?? null;
	}

	/**
	 * The type handler of a destination (null when the type isn't available,
	 * e.g. an add-on was removed).
	 *
	 * @param DestinationConfig $config Config.
	 */
	public function type_of( DestinationConfig $config ): ?DestinationInterface {
		return $this->plugin->registry()->get( $config->type() );
	}

	/**
	 * Create or update a destination.
	 *
	 * $raw holds the submitted values by field key (unslashed). Extra keys:
	 * 'enabled' (bool-ish; missing keeps the current state) and
	 * 'clear_secrets' (list of secret keys to empty, since a blank secret
	 * otherwise keeps the stored value). A missing checkbox or select keeps
	 * the stored value (or the default for new destinations); forms should
	 * send "0" for unchecked boxes.
	 *
	 * @param string|null          $id    Existing ID, or null for a new destination.
	 * @param string               $type  Type ID.
	 * @param string               $label Name the admin gave it.
	 * @param array<string, mixed> $raw   Submitted values.
	 * @return string|\WP_Error The ID, or the problems found (data: status 400, errors: string[]).
	 */
	public function save( ?string $id, string $type, string $label, array $raw ) {
		$type    = sanitize_key( $type );
		$handler = $this->plugin->registry()->get( $type );
		if ( ! $handler || Local::ID === $type ) {
			return self::invalid( array( __( 'Unknown destination type.', 'symelo-backups-and-migration' ) ) );
		}

		$existing = null;
		if ( null !== $id && '' !== $id ) {
			if ( Local::ID === $id ) {
				return self::invalid( array( __( 'The built-in destination "This server" can\'t be changed.', 'symelo-backups-and-migration' ) ) );
			}
			$existing = $this->get( $id );
			if ( ! $existing ) {
				return self::invalid( array( __( 'That destination doesn\'t exist (any more).', 'symelo-backups-and-migration' ) ), 404 );
			}
			if ( $existing->type() !== $type ) {
				return self::invalid( array( __( 'The type of a destination can\'t be changed. Add a new destination instead.', 'symelo-backups-and-migration' ) ) );
			}
		} elseif ( count( $this->stored() ) >= self::MAX_DESTINATIONS ) {
			return self::invalid( array( __( 'You have reached the maximum number of destinations. Delete one you no longer use first.', 'symelo-backups-and-migration' ) ) );
		}

		$fields = $handler->fields();
		$result = $this->sanitize_values( $fields, $raw, $existing );
		$plain  = $result['plain'];
		$errors = array();

		// Only fields that apply (show_if) can make the form invalid.
		foreach ( $fields as $field ) {
			$key = (string) $field['key'];
			if ( ! AbstractDestination::field_applies_to( $field, $plain ) ) {
				continue;
			}
			$errors = array_merge( $errors, $result['errors'][ $key ] ?? array() );
			if ( ! empty( $field['required'] ) && '' === trim( (string) ( $plain[ $key ] ?? '' ) ) ) {
				/* translators: %s: field label */
				$errors[] = sprintf( __( '%s is required.', 'symelo-backups-and-migration' ), (string) $field['label'] );
			}
		}

		if ( ! $errors && $handler instanceof AbstractDestination ) {
			$errors = $handler->validate( $plain );
		}
		if ( $errors ) {
			return self::invalid( array_values( array_unique( array_filter( $errors ) ) ) );
		}

		$label = trim( sanitize_text_field( $label ) );
		$label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 100 ) : substr( $label, 0, 100 );
		if ( '' === $label ) {
			$label = $handler->label();
		}

		if ( array_key_exists( 'enabled', $raw ) ) {
			$enabled = self::truthy( $raw['enabled'] );
		} else {
			$enabled = $existing ? $existing->enabled() : true;
		}

		$new_id = $existing ? $existing->id() : $this->new_id( $type );
		$config = new DestinationConfig( $new_id, $type, $label, $result['values'], $enabled );

		$stored            = $this->stored();
		$stored[ $new_id ] = $config->to_storage();
		$this->write( $stored );

		if ( $existing && self::is_other_place( $fields, $existing, $config ) ) {
			$this->plugin->backups()->destination_moved( $new_id );
		}

		/**
		 * Fires after a destination was created or updated.
		 *
		 * @param string $id   Destination ID.
		 * @param string $type Type ID.
		 * @param bool   $new  Whether it was created.
		 */
		do_action( 'symelo_backups_destination_saved', $new_id, $type, null === $existing );

		return $new_id;
	}

	/**
	 * Whether changed settings lead to another place (server, bucket,
	 * folder, …), where the backups listed so far aren't.
	 *
	 * @param array<int, array<string, mixed>> $fields Field definitions.
	 * @param DestinationConfig                $before Before.
	 * @param DestinationConfig                $after  After.
	 */
	public static function is_other_place( array $fields, DestinationConfig $before, DestinationConfig $after ): bool {
		foreach ( $fields as $field ) {
			$key = (string) $field['key'];
			if ( 'secret' === $field['type'] || in_array( $key, self::NOT_THE_PLACE, true ) ) {
				continue;
			}
			$default = $field['default'] ?? '';
			if ( (string) $before->get( $key, $default ) !== (string) $after->get( $key, $default ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Delete a destination and its OAuth tokens (revoking access at the
	 * provider when the type supports it). The files on the destination stay.
	 *
	 * @param string $id Destination ID.
	 */
	public function delete( string $id ): void {
		if ( Local::ID === $id ) {
			return;
		}

		$config = $this->get( $id );
		$oauth  = $this->plugin->oauth();
		if ( $config && method_exists( $oauth, 'supports' ) && method_exists( $oauth, 'disconnect' ) && $oauth->supports( $config->type() ) ) {
			try {
				$oauth->disconnect( $config );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Revoking is best effort; the tokens are forgotten below.
			}
		}
		$oauth->forget( $id );

		$stored = $this->stored();
		if ( isset( $stored[ $id ] ) ) {
			unset( $stored[ $id ] );
			$this->write( $stored );
		}

		/**
		 * Fires after a destination was deleted.
		 *
		 * @param string $id Destination ID.
		 */
		do_action( 'symelo_backups_destination_deleted', $id );
	}

	/**
	 * Turn a destination on or off (off: schedules skip it).
	 *
	 * @param string $id      Destination ID.
	 * @param bool   $enabled Enabled.
	 */
	public function set_enabled( string $id, bool $enabled ): bool {
		$stored = $this->stored();
		if ( Local::ID === $id || ! isset( $stored[ $id ] ) ) {
			return false;
		}
		$stored[ $id ]['enabled'] = $enabled;
		$this->write( $stored );
		return true;
	}

	/**
	 * Save the SFTP host key fingerprint the admin confirmed after test()
	 * reported it (error code symelo_backups_sftp_fingerprint).
	 *
	 * @param string $id          Destination ID.
	 * @param string $fingerprint Fingerprint ("SHA256:…").
	 * @return true|\WP_Error
	 */
	public function pin_host_key( string $id, string $fingerprint ) {
		$stored      = $this->stored();
		$fingerprint = Sftp::normalize_fingerprint( $fingerprint );
		if ( ! isset( $stored[ $id ] ) || 'sftp' !== ( $stored[ $id ]['type'] ?? '' ) ) {
			return self::invalid( array( __( 'That SFTP destination doesn\'t exist (any more).', 'symelo-backups-and-migration' ) ), 404 );
		}
		if ( '' === $fingerprint ) {
			return self::invalid( array( __( 'That isn\'t a SHA-256 fingerprint.', 'symelo-backups-and-migration' ) ) );
		}
		$stored[ $id ]['values']['fingerprint'] = $fingerprint;
		$this->write( $stored );
		return true;
	}

	/**
	 * Test a destination's connection and permissions.
	 *
	 * @param string $id Destination ID.
	 * @return true|\WP_Error
	 */
	public function test( string $id ) {
		$config = $this->get( $id );
		if ( ! $config ) {
			return new \WP_Error( 'symelo_backups_not_found', __( 'That destination doesn\'t exist (any more).', 'symelo-backups-and-migration' ), array( 'status' => 404 ) );
		}
		$type = $this->type_of( $config );
		if ( ! $type ) {
			return new \WP_Error( 'symelo_backups_unknown_type', __( 'This destination\'s type isn\'t available. Was an add-on removed?', 'symelo-backups-and-migration' ) );
		}
		if ( ! $type->is_available() ) {
			return new \WP_Error( 'symelo_backups_unavailable', $type->unavailable_reason() );
		}

		try {
			$result = $type->test( $config );
		} catch ( \Throwable $e ) {
			$result = new \WP_Error( 'symelo_backups_test', Redactor::clean( Message::of( $e ) ) );
		}

		/**
		 * Fires after a destination was tested.
		 *
		 * @param string         $id     Destination ID.
		 * @param true|\WP_Error $result Result.
		 */
		do_action( 'symelo_backups_destination_tested', $id, $result );

		return $result;
	}

	/**
	 * Data for the admin screen and the REST API, without secrets: for each
	 * secret only whether it is set and whether it can still be decrypted.
	 *
	 * @param DestinationConfig $config Config.
	 * @return array<string, mixed>
	 */
	public function describe( DestinationConfig $config ): array {
		$type    = $this->type_of( $config );
		$values  = array();
		$secrets = array();

		foreach ( $type ? $type->fields() : array() as $field ) {
			$key = (string) $field['key'];
			if ( 'secret' === $field['type'] ) {
				$secrets[ $key ] = array(
					'set'        => $config->has( $key ),
					'unreadable' => $config->is_unreadable( $key ),
				);
			} else {
				$values[ $key ] = $config->get( $key, $field['default'] ?? '' );
			}
		}

		return array(
			'id'           => $config->id(),
			'type'         => $config->type(),
			'type_label'   => $type ? $type->label() : $config->type(),
			'label'        => $config->label(),
			'enabled'      => $config->enabled(),
			'values'       => $values,
			'secrets'      => $secrets,
			'capabilities' => $type ? $type->capabilities() : array(),
			'available'    => $type ? $type->is_available() : false,
			'problems'     => $type instanceof AbstractDestination ? $type->check( $config ) : array(),
		);
	}

	/**
	 * This site's folder name on destinations: host and path of the home URL,
	 * lowercase, "-" for anything else (also for ":" before a port), e.g.
	 * "wp-dev.symelo.com" or "example.com-blog".
	 */
	public function site_key(): string {
		return self::site_key_for( self::home() );
	}

	/**
	 * Site key for a URL (see site_key()).
	 *
	 * @param string $url Home URL.
	 */
	public static function site_key_for( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( is_array( $parts ) ? ( $parts['host'] ?? '' ) : '' ) );
		if ( '' !== $host && preg_match( '/[^\x20-\x7e]/', $host ) && function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			$host  = is_string( $ascii ) ? $ascii : $host;
		}

		$key = $host;
		if ( is_array( $parts ) && ! empty( $parts['port'] ) ) {
			$key .= '-' . (int) $parts['port'];
		}
		$path = trim( (string) ( is_array( $parts ) ? ( $parts['path'] ?? '' ) : '' ), '/' );
		if ( '' !== $path ) {
			$key .= '-' . $path;
		}

		$key = (string) preg_replace( '/[^a-z0-9._-]+/', '-', strtolower( $key ) );
		$key = (string) preg_replace( '/\.{2,}/', '.', $key );
		$key = trim( (string) preg_replace( '/-{2,}/', '-', $key ), '-.' );
		$key = substr( $key, 0, 100 );

		return '' !== $key ? $key : 'site';
	}

	/**
	 * The site's home URL (the network's main site on multisite: backups are network-wide).
	 */
	public static function home(): string {
		return is_multisite() ? network_home_url() : home_url();
	}

	/**
	 * Relative remote name of a backup file: "{site_key}/{backup_id}/{file}".
	 *
	 * @param string $backup_id Backup ID.
	 * @param string $file      File name (no folders).
	 * @param string $site_key  Site folder ('' = this site's, see site_key()); another one for
	 *                          backups found under an older address (Catalog::site_key_of()).
	 * @throws \InvalidArgumentException When the ID, file name or site folder isn't valid.
	 */
	public function remote_name( string $backup_id, string $file, string $site_key = '' ): string {
		if ( ! Storage::is_backup_id( $backup_id ) ) {
			throw new \InvalidArgumentException( 'Invalid backup ID.' );
		}
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}$/', $file ) ) {
			throw new \InvalidArgumentException( 'Invalid backup file name.' );
		}
		if ( '' !== $site_key && ! self::is_site_key( $site_key ) ) {
			throw new \InvalidArgumentException( 'Invalid site folder.' );
		}
		return ( '' !== $site_key ? $site_key : $this->site_key() ) . '/' . $backup_id . '/' . $file;
	}

	/**
	 * Whether a string can be a site folder on destinations: what
	 * site_key_for() produces (lowercase letters, digits, dots, dashes and
	 * underscores, at most 100 characters, no "..").
	 *
	 * @param string $key Candidate.
	 */
	public static function is_site_key( string $key ): bool {
		return (bool) preg_match( '/^[a-z0-9_][a-z0-9._-]{0,99}$/', $key ) && false === strpos( $key, '..' );
	}

	/**
	 * Whether a string is a destination ID ("local" or "{type}-{random6}").
	 *
	 * @param string $id Candidate.
	 */
	public static function is_id( string $id ): bool {
		return Local::ID === $id || (bool) preg_match( '/^[a-z0-9][a-z0-9_-]{0,40}-[a-z0-9]{6}$/', $id );
	}

	/**
	 * Sanitize submitted values field by field.
	 *
	 * @param array<int, array<string, mixed>> $fields   Field definitions.
	 * @param array<string, mixed>             $raw      Submitted values.
	 * @param DestinationConfig|null           $existing Saved destination.
	 * @return array{values: array<string, mixed>, plain: array<string, mixed>, errors: array<string, string[]>}
	 */
	private function sanitize_values( array $fields, array $raw, ?DestinationConfig $existing ): array {
		$values = array();
		$plain  = array();
		$errors = array();
		$stored = $existing ? (array) ( $existing->to_storage()['values'] ?? array() ) : array();
		$clear  = array_map( 'strval', (array) ( $raw['clear_secrets'] ?? array() ) );

		foreach ( $fields as $field ) {
			$key     = (string) $field['key'];
			$label   = (string) $field['label'];
			$value   = $raw[ $key ] ?? null;
			$default = $field['default'] ?? '';

			switch ( $field['type'] ) {
				case 'secret':
					$text = is_scalar( $value ) ? (string) $value : '';
					if ( ! empty( $field['multiline'] ) ) {
						$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
						$text = trim( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '', $text ) );
					} else {
						$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $text ) );
					}

					if ( '' === $text ) {
						if ( in_array( $key, $clear, true ) ) {
							$values[ $key ] = '';
							$plain[ $key ]  = '';
						} else {
							$values[ $key ] = (string) ( $stored[ $key ] ?? '' );
							$plain[ $key ]  = $existing ? (string) $existing->get( $key, '' ) : '';
						}
					} elseif ( strlen( $text ) > self::MAX_SECRET_BYTES ) {
						/* translators: %s: field label */
						$errors[ $key ][] = sprintf( __( '%s is too long.', 'symelo-backups-and-migration' ), $label );
						$values[ $key ]   = '';
						$plain[ $key ]    = '';
					} else {
						$values[ $key ] = Crypto::encrypt( $text );
						$plain[ $key ]  = $text;
					}
					break;

				case 'checkbox':
					if ( null === $value ) {
						$bool = $existing ? (bool) $existing->get( $key, (bool) $default ) : (bool) $default;
					} else {
						$bool = self::truthy( $value );
					}
					$values[ $key ] = $bool;
					$plain[ $key ]  = $bool;
					break;

				case 'number':
					if ( null === $value || '' === $value ) {
						$number = $existing ? (int) $existing->get( $key, (int) $default ) : (int) $default;
					} elseif ( ! is_scalar( $value ) || ! preg_match( '/^-?\d+$/', trim( (string) $value ) ) ) {
						/* translators: %s: field label */
						$errors[ $key ][] = sprintf( __( '%s must be a whole number.', 'symelo-backups-and-migration' ), $label );
						$number           = (int) $default;
					} else {
						$number = (int) $value;
						if ( ( isset( $field['min'] ) && $number < (int) $field['min'] ) || ( isset( $field['max'] ) && $number > (int) $field['max'] ) ) {
							/* translators: 1: field label, 2: minimum, 3: maximum */
							$errors[ $key ][] = sprintf( __( '%1$s must be between %2$d and %3$d.', 'symelo-backups-and-migration' ), $label, (int) ( $field['min'] ?? PHP_INT_MIN ), (int) ( $field['max'] ?? PHP_INT_MAX ) );
							$number           = (int) $default;
						}
					}
					$values[ $key ] = $number;
					$plain[ $key ]  = $number;
					break;

				case 'select':
					$options = array_map( 'strval', array_keys( (array) ( $field['options'] ?? array() ) ) );
					if ( null === $value ) {
						$choice = $existing ? (string) $existing->get( $key, (string) $default ) : (string) $default;
					} else {
						$choice = is_scalar( $value ) ? (string) $value : '';
					}
					if ( ! in_array( $choice, $options, true ) ) {
						/* translators: %s: field label */
						$errors[ $key ][] = sprintf( __( '%s: choose one of the options.', 'symelo-backups-and-migration' ), $label );
						$choice           = in_array( (string) $default, $options, true ) ? (string) $default : (string) reset( $options );
					}
					$values[ $key ] = $choice;
					$plain[ $key ]  = $choice;
					break;

				case 'textarea':
					$text           = is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
					$text           = substr( $text, 0, 10000 );
					$values[ $key ] = $text;
					$plain[ $key ]  = $text;
					break;

				default:
					$text = is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
					if ( '' === $text && '' !== (string) $default && 'folder' === ( $field['format'] ?? '' ) ) {
						$text = (string) $default;
					}
					if ( '' !== $text ) {
						$checked = self::check_format( (string) ( $field['format'] ?? '' ), $text, $label );
						$text    = $checked[0];
						if ( '' !== $checked[1] ) {
							$errors[ $key ][] = $checked[1];
						}
					}
					$text           = substr( $text, 0, 1000 );
					$values[ $key ] = $text;
					$plain[ $key ]  = $text;
			}
		}

		return array(
			'values' => $values,
			'plain'  => $plain,
			'errors' => $errors,
		);
	}

	/**
	 * Normalise and check a text value by its field format.
	 *
	 * @param string $format Format (folder, host, url, emails, region, bucket, fingerprint, slug, tenant, or '').
	 * @param string $text   Sanitized text (not empty).
	 * @param string $label  Field label for messages.
	 * @return array{0: string, 1: string} Value and error ('' when fine).
	 */
	private static function check_format( string $format, string $text, string $label ): array {
		switch ( $format ) {
			case 'folder':
				$absolute = '/' === substr( $text, 0, 1 );
				$folder   = trim( str_replace( '\\', '/', $text ), '/' );
				try {
					$folder = AbstractDestination::clean_name( $folder );
				} catch ( \InvalidArgumentException $e ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: use letters, digits, spaces, dots, dashes and slashes between folder names (no "..").', 'symelo-backups-and-migration' ), $label ) );
				}
				if ( strlen( $folder ) > 200 ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s is too long.', 'symelo-backups-and-migration' ), $label ) );
				}
				return array( ( $absolute ? '/' : '' ) . $folder, '' );

			case 'host':
				$host = strtolower( (string) preg_replace( '#^[a-z]+://#i', '', $text ) );
				$host = rtrim( $host, '/' );
				$ip   = trim( $host, '[]' );
				if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					return array( $ip, '' );
				}
				if ( ! preg_match( '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host ) ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: enter a server name like backup.example.com or an IP address, without ftp:// or a folder.', 'symelo-backups-and-migration' ), $label ) );
				}
				return array( $host, '' );

			case 'url':
				$parts = wp_parse_url( $text );
				if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: enter an address like https://s3.example.com (starting with https://, without user name or query).', 'symelo-backups-and-migration' ), $label ) );
				}
				$scheme = strtolower( (string) $parts['scheme'] );
				$host   = strtolower( (string) $parts['host'] );
				if ( 'http' === $scheme && ! self::is_local_host( $host ) ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: use https://. Plain http:// is only accepted for a server in your own network (localhost, a private IP address or a name without dots), because backups and access keys would travel unencrypted.', 'symelo-backups-and-migration' ), $label ) );
				}
				$url = $scheme . '://' . $host . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
				return array( $url, '' );

			case 'tenant':
				$tenant = strtolower( $text );
				if ( ! preg_match( '/^(?:common|organizations|consumers|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+)$/', $tenant ) ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: enter the Directory (tenant) ID from the app\'s Overview page (like 00000000-0000-0000-0000-000000000000), or organizations, common or consumers.', 'symelo-backups-and-migration' ), $label ) );
				}
				return array( $tenant, '' );

			case 'emails':
				$emails  = array();
				$invalid = array();
				foreach ( preg_split( '/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY ) as $email ) {
					$clean = sanitize_email( $email );
					if ( is_email( $clean ) ) {
						$emails[ strtolower( $clean ) ] = $clean;
					} else {
						$invalid[] = $email;
					}
				}
				if ( $invalid ) {
					/* translators: 1: field label, 2: invalid addresses */
					return array( implode( ', ', $emails ), sprintf( __( '%1$s: these aren\'t valid email addresses: %2$s', 'symelo-backups-and-migration' ), $label, implode( ', ', $invalid ) ) );
				}
				if ( count( $emails ) > 10 ) {
					/* translators: %s: field label */
					return array( implode( ', ', array_slice( $emails, 0, 10 ) ), sprintf( __( '%s: enter at most 10 addresses.', 'symelo-backups-and-migration' ), $label ) );
				}
				return array( implode( ', ', $emails ), '' );

			case 'region':
				$region = strtolower( $text );
				if ( ! preg_match( '/^[a-z0-9-]{2,40}$/', $region ) ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: use the region code, for example us-east-1.', 'symelo-backups-and-migration' ), $label ) );
				}
				return array( $region, '' );

			case 'bucket':
				if ( ! preg_match( '/^[A-Za-z0-9$][A-Za-z0-9._-]{1,254}$/', $text ) ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: use the exact name, with letters, digits, dots and dashes only.', 'symelo-backups-and-migration' ), $label ) );
				}
				return array( $text, '' );

			case 'fingerprint':
				$fingerprint = Sftp::normalize_fingerprint( $text );
				if ( '' === $fingerprint ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: paste the SHA-256 fingerprint, like SHA256:abc… (43 characters after the colon).', 'symelo-backups-and-migration' ), $label ) );
				}
				return array( $fingerprint, '' );

			case 'slug':
				$slug = strtolower( $text );
				if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', $slug ) ) {
					/* translators: %s: field label */
					return array( $text, sprintf( __( '%s: use lowercase letters and digits only.', 'symelo-backups-and-migration' ), $label ) );
				}
				return array( $slug, '' );
		}

		return array( $text, '' );
	}

	/**
	 * Whether a host is in the server's own network, where plain http:// is
	 * acceptable: localhost, loopback, private and link-local addresses, and
	 * names without dots (like a Docker service name).
	 *
	 * @param string $host Lowercase host name or IP address (IPv6 may be in brackets).
	 */
	private static function is_local_host( string $host ): bool {
		$ip = trim( $host, '[]' );
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			// Public addresses pass both filters; private, loopback and reserved ones don't.
			return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		return 'localhost' === $host || '.localhost' === substr( $host, -10 ) || false === strpos( $host, '.' );
	}

	/**
	 * A new unique ID: "{type}-{random6}".
	 *
	 * @param string $type Type ID.
	 */
	private function new_id( string $type ): string {
		$prefix = substr( (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $type ) ), 0, 40 );
		$prefix = '' !== $prefix ? $prefix : 'destination';
		$stored = $this->stored();
		do {
			$id = $prefix . '-' . strtolower( wp_generate_password( 6, false ) );
		} while ( isset( $stored[ $id ] ) || Local::ID === $id );
		return $id;
	}

	/**
	 * Whether a submitted value means "on".
	 *
	 * @param mixed $value Value.
	 */
	private static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) ( is_scalar( $value ) ? $value : '' ) ) ), array( '1', 'true', 'on', 'yes' ), true );
	}

	/**
	 * Validation error.
	 *
	 * @param string[] $errors Messages.
	 * @param int      $status HTTP status for REST.
	 */
	private static function invalid( array $errors, int $status = 400 ): \WP_Error {
		return new \WP_Error(
			'symelo_backups_invalid_destination',
			implode( ' ', $errors ),
			array(
				'status' => $status,
				'errors' => $errors,
			)
		);
	}

	/**
	 * The stored option.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function stored(): array {
		if ( null === $this->stored ) {
			$value        = get_option( self::OPTION, array() );
			$this->stored = is_array( $value ) ? $value : array();
		}
		return $this->stored;
	}

	/**
	 * Save the option (never autoloaded: it holds encrypted credentials).
	 *
	 * @param array<string, array<string, mixed>> $stored Destinations.
	 */
	private function write( array $stored ): void {
		$this->stored = $stored;
		update_option( self::OPTION, $stored, false );
	}
}
