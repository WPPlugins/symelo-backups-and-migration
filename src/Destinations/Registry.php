<?php
/**
 * The list of destination types.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

defined( 'ABSPATH' ) || exit;

/**
 * Built-in destination types plus any registered by add-ons.
 */
final class Registry {

	/**
	 * Built-in types, in display order.
	 */
	const BUILT_IN = array(
		Local::class,
		GoogleDrive::class,
		Dropbox::class,
		OneDrive::class,
		S3::class,
		CloudflareR2::class,
		BackblazeB2::class,
		Azure::class,
		Sftp::class,
		Ftp::class,
		Email::class,
	);

	/**
	 * Types by ID.
	 *
	 * @var array<string, DestinationInterface>|null
	 */
	private ?array $types = null;

	/**
	 * A type by ID.
	 *
	 * @param string $type Type ID.
	 */
	public function get( string $type ): ?DestinationInterface {
		return $this->all()[ $type ] ?? null;
	}

	/**
	 * All types.
	 *
	 * @return array<string, DestinationInterface>
	 */
	public function all(): array {
		if ( null === $this->types ) {
			$this->types = array();
			foreach ( self::BUILT_IN as $class ) {
				if ( class_exists( $class ) ) {
					$this->add( new $class() );
				}
			}

			/**
			 * Register additional destination types.
			 *
			 * @param Registry $registry Call $registry->add( new My_Destination() ).
			 */
			do_action( 'symelo_backups_register_destinations', $this );
		}
		return $this->types;
	}

	/**
	 * Add or replace a type.
	 *
	 * @param DestinationInterface $type Type.
	 */
	public function add( DestinationInterface $type ): void {
		$this->types[ $type->type() ] = $type;
	}
}
