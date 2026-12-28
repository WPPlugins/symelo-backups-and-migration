<?php
/**
 * What WordPress provides to a restore that runs inside it.
 *
 * @package Symelo\Backups
 */

namespace Symelo\Backups\Restorer;

use Symelo\Backups\Format\Db;

/**
 * Restores started from the dashboard run inside WordPress, from the
 * plugin's own folder (Restore\Gateway answers the restorer's requests while
 * WordPress loads the plugin, before other plugins and the theme). The
 * plugin implements this interface (Restore\WpHost); the standalone modes
 * (the recovery file) has no host and restores files only.
 *
 * With a host the steps:
 *
 * - use WordPress's database connection,
 * - keep visitors out with the host's maintenance mode instead of
 *   .maintenance (which would also stop the restorer's own requests),
 * - extract code that WordPress loads on every request (core files,
 *   must-use plugins, drop-ins) into a staging folder and import the
 *   database into staged tables, and move both into place in the last step.
 */
interface Host {

	/**
	 * WordPress's database connection.
	 */
	public function db(): Db;

	/**
	 * Keep visitors out while the restore runs (called again by every step,
	 * so the maintenance mode lasts while the restore is active).
	 */
	public function maintenance(): void;

	/**
	 * End the maintenance mode.
	 *
	 * @param bool $database_replaced Whether the database was replaced (its options are then the backup's).
	 */
	public function release( bool $database_replaced ): void;

	/**
	 * After the database was replaced: empty WordPress's caches.
	 */
	public function flush(): void;

	/**
	 * Add paths the restore must never write or delete (the plugin's own folder).
	 *
	 * @param Paths $paths Paths.
	 */
	public function protect( Paths $paths ): void;

	/**
	 * Delete the restore's working folder and forget the restore.
	 *
	 * @return bool Whether the folder is gone.
	 */
	public function remove(): bool;
}
