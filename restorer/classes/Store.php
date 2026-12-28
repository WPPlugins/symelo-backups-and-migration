<?php
/**
 * The restorer's working folder.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Shared with the recovery file, which runs without WordPress, so WP_Filesystem isn't available; state files need flock().

/**
 * Files in the data folder:
 *
 * - plan.json      Envelope written by Restore\Handoff: mode, created, expires,
 *                  salt, verifier and the encrypted plan (restore, recovery).
 * - state.json     The restorer's progress, encrypted (Vault).
 * - {name}.json    Other encrypted working data (e.g. the delete-extra list).
 * - attempts.json  Wrong key counter (Gate), hashed client addresses only.
 * - run.lock       flock() so only one slice runs at a time.
 * - finished       Marker: the recovery file has finished and refuses to run again.
 * - parts/         Private temporary files under random 128-bit names: files
 *                  being restored ({32 hex}.part, TarReader), until they are
 *                  moved into place.
 */
final class Store {

	const PLAN     = 'plan.json';
	const STATE    = 'state.json';
	const ATTEMPTS = 'attempts.json';
	const LOCK     = 'run.lock';
	const FINISHED = 'finished';

	/**
	 * Largest plan or state file read.
	 */
	const MAX_FILE = 67108864;

	private string $dir;

	/**
	 * Open lock handle.
	 *
	 * @var resource|null
	 */
	private $lock = null;

	/**
	 * Constructor.
	 *
	 * @param string $dir Data folder.
	 */
	public function __construct( string $dir ) {
		$this->dir = Fs::untrail( Fs::normalize( $dir ) );
	}

	/**
	 * The data folder.
	 */
	public function dir(): string {
		return $this->dir;
	}

	/**
	 * The folder for files being restored (created, with its own web server
	 * protection, when needed). It is inside the data folder, so it is
	 * removed with it.
	 *
	 * @param bool $fresh Delete what an earlier attempt left there first.
	 * @throws RestorerException When the folder can't be created.
	 */
	public function parts( bool $fresh = false ): string {
		$dir = $this->dir . '/parts';
		if ( $fresh && is_dir( $dir ) ) {
			Fs::delete_tree( $dir );
		}
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			throw new RestorerException(
				'The restorer couldn\'t create its folder for temporary files.',
				'Check that the web server can write to the folder and that the disk isn\'t full.'
			);
		}
		self::protect( $dir );
		return $dir;
	}

	/**
	 * Create the folder (and its web server protection) when needed.
	 */
	public function ensure(): bool {
		if ( ! is_dir( $this->dir ) && ! @mkdir( $this->dir, 0755, true ) && ! is_dir( $this->dir ) ) {
			return false;
		}
		self::protect( $this->dir );
		return is_writable( $this->dir );
	}

	/**
	 * The plan envelope (not decrypted), or null when there is none.
	 *
	 * @return array<string, mixed>|null
	 */
	public function envelope(): ?array {
		$raw = Fs::read( $this->dir . '/' . self::PLAN, self::MAX_FILE );
		if ( null === $raw ) {
			return null;
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || 'symelo-restorer-plan' !== ( $data['format'] ?? '' ) || 1 !== (int) ( $data['version'] ?? 0 ) ) {
			return null;
		}
		return $data;
	}

	/**
	 * Read an encrypted JSON file.
	 *
	 * @param string $name File name without .json (state, keep, …).
	 * @param string $key  Key.
	 * @return array<string, mixed>|null Null when missing or unreadable with this key.
	 */
	public function read( string $name, string $key ): ?array {
		$raw = Fs::read( $this->file( $name ), self::MAX_FILE );
		if ( null === $raw ) {
			return null;
		}
		$plain = Vault::open( json_decode( $raw, true ), $key );
		if ( null === $plain ) {
			return null;
		}
		$data = json_decode( $plain, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Write an encrypted JSON file.
	 *
	 * @param string               $name File name without .json.
	 * @param array<string, mixed> $data Data.
	 * @param string               $key  Key.
	 */
	public function write( string $name, array $data, string $key ): void {
		Fs::write_atomic( $this->file( $name ), Http::encode( Vault::seal( Http::encode( $data ), $key ) ) );
	}

	/**
	 * When a working file was last written (0 when it doesn't exist).
	 *
	 * @param string $name File name without .json.
	 */
	public function modified( string $name ): int {
		$file = $this->file( $name );
		clearstatcache( true, $file );
		$time = is_file( $file ) ? filemtime( $file ) : false;
		return false === $time ? 0 : (int) $time;
	}

	/**
	 * Delete a working file.
	 *
	 * @param string $name File name without .json.
	 */
	public function delete( string $name ): void {
		$file = $this->file( $name );
		if ( is_file( $file ) ) {
			@unlink( $file );
		}
	}

	/**
	 * The wrong key counter.
	 */
	public function gate(): Gate {
		return new Gate( $this->dir . '/' . self::ATTEMPTS );
	}

	/**
	 * Take the run lock without waiting.
	 */
	public function lock(): bool {
		if ( null !== $this->lock ) {
			return true;
		}
		$handle = @fopen( $this->dir . '/' . self::LOCK, 'c' );
		if ( ! $handle ) {
			return false;
		}
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle );
			return false;
		}
		$this->lock = $handle;
		return true;
	}

	/**
	 * Release the run lock.
	 */
	public function unlock(): void {
		if ( null === $this->lock ) {
			return;
		}
		flock( $this->lock, LOCK_UN );
		fclose( $this->lock );
		$this->lock = null;
	}

	/**
	 * Whether the recovery file has finished here.
	 */
	public function finished(): bool {
		return is_file( $this->dir . '/' . self::FINISHED );
	}

	/**
	 * Remember that the recovery file has finished.
	 */
	public function mark_finished(): void {
		@file_put_contents( $this->dir . '/' . self::FINISHED, (string) time() );
	}

	/**
	 * Deny web access to a folder: Apache/LiteSpeed (.htaccess), IIS
	 * (web.config) and an empty index.html against listings. Rules that a
	 * server doesn't support are ignored: the plan and state files are
	 * encrypted, and temporary files have random 128-bit names.
	 *
	 * @param string $dir Folder.
	 */
	public static function protect( string $dir ): void {
		$files = array(
			'.htaccess'  => "# Symelo Backups: private restorer files.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
			'index.html' => '',
		);
		foreach ( $files as $name => $contents ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				@file_put_contents( $dir . '/' . $name, $contents );
			}
		}
	}

	/**
	 * Path of a working file.
	 *
	 * @param string $name File name without .json.
	 * @throws RestorerException For names other than lowercase letters and dashes.
	 */
	private function file( string $name ): string {
		if ( ! preg_match( '/^[a-z-]{1,40}$/', $name ) ) {
			throw new RestorerException( 'Invalid working file name.' );
		}
		return $this->dir . '/' . $name . '.json';
	}
}
