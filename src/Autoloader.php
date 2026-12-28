<?php
/**
 * PSR-4 autoloader for the Symelo\Backups namespace.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Maps Symelo\Backups\Foo\Bar to src/Foo/Bar.php, and the prefixed bundled
 * libraries (Symelo\Backups\Vendor\...) to vendor/.
 */
final class Autoloader {

	const PREFIX        = 'Symelo\\Backups\\';
	const VENDOR_PREFIX = 'Symelo\\Backups\\Vendor\\';

	/**
	 * The restorer's classes (restorer/classes), which also go into the recovery file.
	 */
	const RESTORER_PREFIX = 'Symelo\\Backups\\Restorer\\';

	/**
	 * Register the autoloader.
	 */
	public static function register(): void {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Load a class file.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public static function load( string $class_name ): void {
		if ( 0 === strpos( $class_name, self::VENDOR_PREFIX ) ) {
			$relative = substr( $class_name, strlen( self::VENDOR_PREFIX ) );
			$file     = dirname( __DIR__ ) . '/vendor/' . str_replace( '\\', '/', $relative ) . '.php';
		} elseif ( 0 === strpos( $class_name, self::RESTORER_PREFIX ) ) {
			$relative = substr( $class_name, strlen( self::RESTORER_PREFIX ) );
			$file     = dirname( __DIR__ ) . '/restorer/classes/' . str_replace( '\\', '/', $relative ) . '.php';
		} elseif ( 0 === strpos( $class_name, self::PREFIX ) ) {
			$relative = substr( $class_name, strlen( self::PREFIX ) );
			$file     = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
		} else {
			return;
		}

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
