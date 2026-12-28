<?php
/**
 * Plugin settings, stored in a single option.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Settings;

use Symelo\Backups\Support\Crypto;
use Symelo\Backups\Support\Pace;

defined( 'ABSPATH' ) || exit;

/**
 * General settings. Destinations and schedules have their own options
 * (see Destinations\DestinationManager and Schedules\ScheduleManager).
 *
 * Secrets (the encryption password, the signing key) are stored encrypted
 * with Support\Crypto and never returned by get().
 */
final class Settings {

	const OPTION = 'symelo_backups_settings';

	/**
	 * What a backup can contain. "database" is the database; the others are
	 * folders (see Files\Scanner for the exact paths).
	 */
	const COMPONENTS = array( 'database', 'plugins', 'themes', 'uploads', 'others', 'core' );

	const ENCRYPTION = array( 'off', 'database', 'all' );
	const TABLES     = array( 'prefix', 'all', 'custom' );

	/**
	 * Minimum length of the encryption password (characters).
	 */
	const MIN_PASSWORD = 8;

	/**
	 * Settings that can be locked with a constant: key => constant.
	 */
	const CONSTANTS = array(
		'speed' => 'SYMELO_BACKUPS_SPEED',
	);

	/**
	 * Which keys each settings form saves.
	 */
	const SECTIONS = array(
		'content'       => array( 'components', 'exclude_paths', 'exclude_extensions', 'exclude_larger_than', 'tables', 'custom_tables' ),
		'security'      => array( 'encryption' ),
		'retention'     => array( 'keep_local', 'keep_local_days' ),
		'notifications' => array( 'notify_failure', 'notify_success', 'notify_email' ),
		'updates'       => array( 'pre_update', 'pre_update_keep' ),
		'advanced'      => array( 'speed', 'split_size', 'compression', 'delete_on_uninstall' ),
	);

	/**
	 * Folders other backup tools, caches and WordPress updates use. Prefilled
	 * in the exclusions (the admin can remove them).
	 */
	const DEFAULT_EXCLUDES = array(
		'wp-content/cache',
		'wp-content/upgrade',
		'wp-content/upgrade-temp-backup',
		'wp-content/updraft',
		'wp-content/ai1wm-backups',
		'wp-content/backups-dup-lite',
		'wp-content/backups-dup-pro',
		'wp-content/wpvividbackups',
		'wp-content/uploads/backwpup-*',
		'*/node_modules',
		'*/.git',
	);

	/**
	 * Cached option value.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $data = null;

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			// What to back up (defaults for manual backups and new schedules).
			'components'          => array( 'database', 'plugins', 'themes', 'uploads', 'others' ),
			'exclude_paths'       => self::DEFAULT_EXCLUDES,
			'exclude_extensions'  => array( 'log', 'tmp' ),
			'exclude_larger_than' => 0,
			'tables'              => 'prefix',
			'custom_tables'       => array(),
			// Security.
			'encryption'          => 'off',
			// Local copies.
			'keep_local'          => 5,
			'keep_local_days'     => 0,
			// Notifications.
			'notify_failure'      => true,
			'notify_success'      => false,
			'notify_email'        => '',
			// Before updates.
			'pre_update'          => true,
			'pre_update_keep'     => 3,
			// Advanced.
			'speed'               => 'normal',
			'split_size'          => 500,
			'compression'         => 6,
			'delete_on_uninstall' => false,
		);
	}

	/**
	 * A setting value, with constants taking precedence.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( string $key ) {
		$defaults = self::defaults();

		if ( isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] ) ) {
			$value = (string) constant( self::CONSTANTS[ $key ] );
			return 'speed' === $key && ! in_array( $value, Pace::SPEEDS, true ) ? $defaults[ $key ] : $value;
		}

		$data = $this->load();
		if ( 'notify_email' === $key && '' === (string) ( $data[ $key ] ?? '' ) ) {
			return (string) get_option( 'admin_email' );
		}
		return array_key_exists( $key, $data ) ? $data[ $key ] : ( $defaults[ $key ] ?? null );
	}

	/**
	 * All settings (without secrets).
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$all = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			$all[ $key ] = $this->get( $key );
		}
		$all['has_encryption_password'] = '' !== $this->encryption_password();
		return $all;
	}

	/**
	 * Whether a setting is locked by a constant.
	 *
	 * @param string $key Setting key.
	 */
	public function is_locked( string $key ): bool {
		return isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] );
	}

	/**
	 * Save already sanitized values. Unknown keys are ignored.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	public function update( array $values ): void {
		$data = $this->load();
		foreach ( $values as $key => $value ) {
			if ( array_key_exists( $key, self::defaults() ) && ! $this->is_locked( $key ) ) {
				$data[ $key ] = $value;
			}
		}
		$this->save( $data );
	}

	/**
	 * The backup encryption password ('' when none is set).
	 */
	public function encryption_password(): string {
		$stored = (string) ( $this->load()['encryption_password'] ?? '' );
		if ( '' === $stored ) {
			return '';
		}
		$plain = Crypto::decrypt( $stored );
		return null === $plain ? '' : $plain;
	}

	/**
	 * Set (or clear, with '') the backup encryption password.
	 *
	 * @param string $password Password.
	 */
	public function set_encryption_password( string $password ): void {
		$data                        = $this->load();
		$data['encryption_password'] = '' === $password ? '' : Crypto::encrypt( $password );
		$this->save( $data );
	}

	/**
	 * Secret key that signs backup manifests made by this site (created on
	 * first use), so restores can detect backups that were tampered with.
	 *
	 * When a stored key can't be decrypted anymore (the security keys in
	 * wp-config.php changed, SYMELO_BACKUPS_KEY was added or changed, or the
	 * database came from another site), a new key replaces it, so backups
	 * keep working. Backups signed with the old key then look like they came
	 * from another site; signing_key_reset() tells the admin screens and Site
	 * Health when that happened.
	 */
	public function signing_key(): string {
		$data   = $this->load();
		$stored = (string) ( $data['signing_key'] ?? '' );
		$key    = '' !== $stored ? Crypto::decrypt( $stored ) : null;

		if ( null === $key || 64 !== strlen( $key ) ) {
			$key                 = bin2hex( random_bytes( 32 ) );
			$data['signing_key'] = Crypto::encrypt( $key );
			if ( '' !== $stored ) {
				$data['signing_key_reset'] = time();
			}
			$this->save( $data );
		}
		return $key;
	}

	/**
	 * When the signing key was last replaced because the stored one couldn't
	 * be read (a timestamp), or 0. Backups made before then show as made by
	 * another site.
	 */
	public function signing_key_reset(): int {
		return (int) ( $this->load()['signing_key_reset'] ?? 0 );
	}

	/**
	 * Forget the signing key reset (the admin has seen the notice).
	 */
	public function clear_signing_key_reset(): void {
		$data = $this->load();
		if ( isset( $data['signing_key_reset'] ) ) {
			unset( $data['signing_key_reset'] );
			$this->save( $data );
		}
	}

	/**
	 * Validate the posted values of one settings form.
	 *
	 * @param string               $section Section from self::SECTIONS.
	 * @param array<string, mixed> $input   Raw (unslashed) input.
	 * @return array{values: array<string, mixed>, errors: string[]}
	 */
	public static function sanitize_section( string $section, array $input ): array {
		$values = array();
		$errors = array();

		foreach ( self::SECTIONS[ $section ] ?? array() as $key ) {
			$raw = $input[ $key ] ?? null;

			switch ( $key ) {
				case 'components':
					$values[ $key ] = array_values( array_intersect( self::COMPONENTS, array_map( 'sanitize_key', (array) $raw ) ) );
					if ( ! $values[ $key ] ) {
						$errors[]       = __( 'Choose at least one thing to back up. The database is selected again.', 'symelo-backups-and-migration' );
						$values[ $key ] = array( 'database' );
					}
					break;

				case 'exclude_paths':
					/* translators: %s: path entered by the admin */
					$values[ $key ] = self::sanitize_lines( $raw, 200, '#^[A-Za-z0-9 ._*/@+-]+$#', $errors, __( '"%s" isn\'t a valid path to exclude and was left out.', 'symelo-backups-and-migration' ) );
					break;

				case 'exclude_extensions':
					$extensions = array();
					foreach ( preg_split( '/[\s,;]+/', is_array( $raw ) ? implode( ',', $raw ) : (string) $raw, -1, PREG_SPLIT_NO_EMPTY ) as $extension ) {
						$extension = strtolower( ltrim( trim( $extension ), '.' ) );
						if ( preg_match( '/^[a-z0-9]{1,16}$/', $extension ) ) {
							$extensions[ $extension ] = $extension;
						}
					}
					$values[ $key ] = array_values( $extensions );
					break;

				case 'custom_tables':
					/* translators: %s: table name entered by the admin */
					$values[ $key ] = self::sanitize_lines( $raw, 1000, '/^[A-Za-z0-9_$]{1,64}$/', $errors, __( '"%s" isn\'t a valid table name and was left out.', 'symelo-backups-and-migration' ) );
					break;

				case 'tables':
					$values[ $key ] = in_array( $raw, self::TABLES, true ) ? $raw : 'prefix';
					break;

				case 'encryption':
					$values[ $key ] = in_array( $raw, self::ENCRYPTION, true ) ? $raw : 'off';
					break;

				case 'speed':
					$values[ $key ] = in_array( $raw, Pace::SPEEDS, true ) ? $raw : 'normal';
					break;

				case 'notify_email':
					$emails = array();
					foreach ( preg_split( '/[\s,;]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY ) as $email ) {
						$email = sanitize_email( $email );
						if ( is_email( $email ) ) {
							$emails[] = $email;
						} else {
							/* translators: %s: text entered as email address */
							$errors[] = sprintf( __( '"%s" isn\'t a valid email address and was left out.', 'symelo-backups-and-migration' ), $email );
						}
					}
					$values[ $key ] = implode( ', ', array_slice( array_unique( $emails ), 0, 10 ) );
					break;

				case 'exclude_larger_than':
					$values[ $key ] = self::int_between( $raw, 0, 1048576, 0 );
					break;

				case 'keep_local':
					$values[ $key ] = self::int_between( $raw, 0, 1000, 5 );
					break;

				case 'keep_local_days':
					$values[ $key ] = self::int_between( $raw, 0, 3650, 0 );
					break;

				case 'pre_update_keep':
					$values[ $key ] = self::int_between( $raw, 1, 50, 3 );
					break;

				case 'split_size':
					$values[ $key ] = self::int_between( $raw, 10, 4096, 500 );
					break;

				case 'compression':
					$values[ $key ] = self::int_between( $raw, 1, 9, 6 );
					break;

				default:
					// Checkboxes.
					$values[ $key ] = ! empty( $raw );
			}
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * One value per line, each matching a pattern.
	 *
	 * @param mixed    $raw     Raw input (string or array).
	 * @param int      $max     Maximum number of values.
	 * @param string   $pattern Allowed format.
	 * @param string[] $errors  Errors (appended to).
	 * @param string   $message Error message with %s.
	 * @return string[]
	 */
	private static function sanitize_lines( $raw, int $max, string $pattern, array &$errors, string $message ): array {
		$lines  = is_array( $raw ) ? $raw : preg_split( '/[\r\n]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );
		$values = array();
		foreach ( (array) $lines as $line ) {
			$line = trim( wp_normalize_path( trim( (string) $line ) ), '/' );
			if ( '' === $line ) {
				continue;
			}
			if ( ! preg_match( $pattern, $line ) || false !== strpos( $line, '..' ) ) {
				$errors[] = sprintf( $message, $line );
				continue;
			}
			$values[ $line ] = $line;
		}
		return array_slice( array_values( $values ), 0, $max );
	}

	/**
	 * Integer within bounds, or a fallback when not numeric.
	 *
	 * @param mixed $value    Raw value.
	 * @param int   $min      Minimum.
	 * @param int   $max      Maximum.
	 * @param int   $fallback Value when not numeric.
	 */
	private static function int_between( $value, int $min, int $max, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (int) $value ) );
	}

	/**
	 * The stored option merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	private function load(): array {
		if ( null === $this->data ) {
			$stored     = get_option( self::OPTION, array() );
			$this->data = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return $this->data;
	}

	/**
	 * Store the option.
	 *
	 * @param array<string, mixed> $data Data.
	 */
	private function save( array $data ): void {
		$this->data = $data;
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Forget the cached value.
	 */
	public function refresh(): void {
		$this->data = null;
	}
}
