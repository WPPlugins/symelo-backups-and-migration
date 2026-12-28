<?php
/**
 * File lock so only one job slice runs at a time.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Exclusive, non-blocking flock() on a file in the jobs folder. The
 * operating system releases it if PHP dies, so a crash can't leave the
 * site locked.
 */
final class Lock {

	private string $file;

	/**
	 * Open handle while the lock is held.
	 *
	 * @var resource|null
	 */
	private $handle = null;

	/**
	 * Constructor.
	 *
	 * @param string $name Lock name (letters, digits, dashes).
	 */
	public function __construct( string $name ) {
		$this->file = Storage::path( 'jobs' ) . '/' . preg_replace( '/[^a-z0-9-]/', '', strtolower( $name ) ) . '.lock';
	}

	/**
	 * Try to take the lock.
	 */
	public function acquire(): bool {
		if ( null !== $this->handle ) {
			return true;
		}
		$handle = @fopen( $this->file, 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Lock file in our own folder.
		if ( ! $handle ) {
			return false;
		}
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}
		$this->handle = $handle;
		return true;
	}

	/**
	 * Release the lock.
	 */
	public function release(): void {
		if ( null === $this->handle ) {
			return;
		}
		flock( $this->handle, LOCK_UN );
		fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$this->handle = null;
	}

	/**
	 * Whether another process holds the lock right now.
	 */
	public function is_locked(): bool {
		if ( null !== $this->handle ) {
			return true;
		}
		if ( ! $this->acquire() ) {
			return true;
		}
		$this->release();
		return false;
	}
}
