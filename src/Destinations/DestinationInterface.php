<?php
/**
 * Contract for backup destinations.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Destinations;

defined( 'ABSPATH' ) || exit;

/**
 * A place backups are copied to. Transfers are resumable: upload() and
 * download() do as much as they can before $deadline (a microtime(true)
 * value), then return their state; the job runner saves the state and calls
 * again in the next slice until 'done' is true.
 *
 * Remote names are relative paths like "wp-dev.symelo.com/20261012-191500-full-a1b2c3/manifest.json";
 * destinations put them under their configured folder/prefix.
 */
interface DestinationInterface {

	/**
	 * Type ID, e.g. "s3", "gdrive" (lowercase letters, digits, dashes).
	 */
	public function type(): string;

	/**
	 * Name shown to admins, e.g. "Amazon S3 and S3-compatible".
	 */
	public function label(): string;

	/**
	 * One sentence for the destination picker.
	 */
	public function description(): string;

	/**
	 * Settings fields. Each: key, label, type (text|secret|select|checkbox|number|textarea),
	 * required (bool), default, options (select), help, placeholder, show_if (array key => value).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function fields(): array;

	/**
	 * What the destination can do: list, download, delete (bool each).
	 *
	 * @return array{list: bool, download: bool, delete: bool}
	 */
	public function capabilities(): array;

	/**
	 * Whether this server has what the destination needs (PHP extensions).
	 */
	public function is_available(): bool;

	/**
	 * Why it isn't available, or ''.
	 */
	public function unavailable_reason(): string;

	/**
	 * Check the connection and permissions (writes and deletes a small file).
	 *
	 * @param DestinationConfig $config Config.
	 * @return true|\WP_Error
	 */
	public function test( DestinationConfig $config );

	/**
	 * Upload (part of) a local file.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $local_file  Absolute path.
	 * @param string               $remote_name Relative remote name.
	 * @param array<string, mixed> $state       State from the previous call ([] at first).
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed> State; 'done' => true when finished, 'bytes' => bytes sent so far.
	 * @throws \RuntimeException On a failure that retrying won't fix.
	 */
	public function upload( DestinationConfig $config, string $local_file, string $remote_name, array $state, float $deadline ): array;

	/**
	 * Download (part of) a remote file.
	 *
	 * @param DestinationConfig    $config      Config.
	 * @param string               $remote_name Relative remote name.
	 * @param string               $local_file  Absolute path.
	 * @param array<string, mixed> $state       State from the previous call ([] at first).
	 * @param float                $deadline    microtime(true) to stop by.
	 * @return array<string, mixed> State; 'done' => true when finished, 'bytes' => bytes received so far.
	 * @throws \RuntimeException On a failure that retrying won't fix.
	 */
	public function download( DestinationConfig $config, string $remote_name, string $local_file, array $state, float $deadline ): array;

	/**
	 * Files under a relative prefix (recursively).
	 *
	 * @param DestinationConfig $config Config.
	 * @param string            $prefix Relative prefix, e.g. "wp-dev.symelo.com/".
	 * @return array<int, array{name: string, size: int, modified: int}>|\WP_Error
	 */
	public function list_files( DestinationConfig $config, string $prefix );

	/**
	 * Delete a remote file.
	 *
	 * @param DestinationConfig $config      Config.
	 * @param string            $remote_name Relative remote name.
	 * @return true|\WP_Error
	 */
	public function delete( DestinationConfig $config, string $remote_name );
}
