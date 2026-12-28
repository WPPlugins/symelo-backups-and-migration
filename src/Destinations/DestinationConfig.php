<?php
/**
 * One configured destination.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

use Symelo\Backups\Support\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value object. Secret values are stored encrypted (Crypto) and
 * decrypted on get().
 */
final class DestinationConfig {

	private string $id;
	private string $type;
	private string $label;
	private bool $enabled;

	/**
	 * Stored values (secrets encrypted).
	 *
	 * @var array<string, mixed>
	 */
	private array $values;

	/**
	 * Constructor.
	 *
	 * @param string               $id      Destination ID ("local" for the built-in local storage).
	 * @param string               $type    Type ID.
	 * @param string               $label   Name the admin gave it.
	 * @param array<string, mixed> $values  Stored values.
	 * @param bool                 $enabled Enabled.
	 */
	public function __construct( string $id, string $type, string $label, array $values, bool $enabled = true ) {
		$this->id      = $id;
		$this->type    = $type;
		$this->label   = $label;
		$this->values  = $values;
		$this->enabled = $enabled;
	}

	public function id(): string {
		return $this->id;
	}

	public function type(): string {
		return $this->type;
	}

	public function label(): string {
		return $this->label;
	}

	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * A value (secrets decrypted). Unreadable secrets return $fallback.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Value when missing.
	 * @return mixed
	 */
	public function get( string $key, $fallback = '' ) {
		if ( ! array_key_exists( $key, $this->values ) ) {
			return $fallback;
		}
		$value = $this->values[ $key ];
		if ( is_string( $value ) && Crypto::is_encrypted( $value ) ) {
			$plain = Crypto::decrypt( $value );
			return null === $plain ? $fallback : $plain;
		}
		return $value;
	}

	/**
	 * Whether a value is set (and not empty).
	 *
	 * @param string $key Key.
	 */
	public function has( string $key ): bool {
		return isset( $this->values[ $key ] ) && '' !== $this->values[ $key ];
	}

	/**
	 * Whether a stored secret can no longer be decrypted (site keys changed).
	 *
	 * @param string $key Key.
	 */
	public function is_unreadable( string $key ): bool {
		$value = $this->values[ $key ] ?? '';
		return is_string( $value ) && Crypto::is_encrypted( $value ) && null === Crypto::decrypt( $value );
	}

	/**
	 * Folder/prefix on the destination under which this site's backups live,
	 * without leading or trailing slashes (default "SymeloBackups").
	 */
	public function folder(): string {
		$folder = trim( str_replace( '\\', '/', (string) $this->get( 'folder', 'SymeloBackups' ) ), '/' );
		return '' === $folder ? 'SymeloBackups' : $folder;
	}

	/**
	 * Stored representation.
	 *
	 * @return array<string, mixed>
	 */
	public function to_storage(): array {
		return array(
			'type'    => $this->type,
			'label'   => $this->label,
			'enabled' => $this->enabled,
			'values'  => $this->values,
		);
	}

	/**
	 * Build from the stored representation.
	 *
	 * @param string               $id     ID.
	 * @param array<string, mixed> $stored Stored data.
	 */
	public static function from_storage( string $id, array $stored ): self {
		return new self( $id, (string) ( $stored['type'] ?? '' ), (string) ( $stored['label'] ?? '' ), (array) ( $stored['values'] ?? array() ), ! empty( $stored['enabled'] ) || ! isset( $stored['enabled'] ) );
	}
}
