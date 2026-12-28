<?php
/**
 * Cleanup when the plugin is deleted.
 *
 * Always: scheduled events, lock files, the recovery file's settings (its
 * option; copies the admin downloaded are theirs to delete), a prepared or
 * unfinished restore (its folder in the storage folder, staged tables and
 * option), and what versions 1.0.13 and earlier kept in wp-content (the
 * recovery link's folder symelo-recovery and restore folders
 * symelo-restore-*).
 *
 * When the admin ticked "Also delete its data" (Settings → Advanced, the
 * delete_on_uninstall setting): settings, schedules, destinations (with
 * their OAuth tokens), the cached list of remote backups, and the storage
 * folder's jobs/, logs/ and tmp/ contents.
 *
 * Backups are NEVER deleted automatically, not even then: the files in the
 * storage folder's backups/ and import/ stay (they may be the only copy of
 * a site), and nothing is removed from destinations. Delete them yourself
 * when you no longer need them.
 *
 * @package Symelo\Backups
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete a folder's contents (and the folder unless $keep_root), only
 * inside $base and without following links.
 *
 * @param string $dir       Folder.
 * @param string $base      Folder it must be inside.
 * @param bool   $keep_root Keep the folder itself.
 */
function symelo_backups_uninstall_delete_tree( $dir, $base, $keep_root = false ) {
	$dir  = untrailingslashit( wp_normalize_path( $dir ) );
	$base = untrailingslashit( wp_normalize_path( $base ) );
	if ( '' === $base || $dir === $base || 0 !== strpos( $dir . '/', $base . '/' ) || ! is_dir( $dir ) || is_link( $dir ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $items as $item ) {
		if ( $item->isDir() && ! $item->isLink() ) {
			@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Our own folder; best effort.
		} else {
			wp_delete_file( $item->getPathname() );
		}
	}
	if ( ! $keep_root ) {
		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Our own folder; best effort.
	}
}

/**
 * The storage folder of the current site, or '': outside the web root
 * (symelo-backups-{tag}-{random}, see Support\PrivateFolder) or
 * uploads/symelo-backups-{random}.
 */
function symelo_backups_uninstall_storage() {
	require_once __DIR__ . '/src/Support/PrivateFolder.php';
	$private = \Symelo\Backups\Support\PrivateFolder::find(
		\Symelo\Backups\Support\PrivateFolder::parents( 'SYMELO_BACKUPS_STORAGE_DIR' ),
		'symelo-backups-' . \Symelo\Backups\Support\PrivateFolder::tag() . '-'
	);
	if ( null !== $private ) {
		return $private;
	}

	$uploads = wp_get_upload_dir();
	$base    = untrailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
	$found   = glob( $base . '/symelo-backups-*', GLOB_ONLYDIR );
	if ( ! $found ) {
		return '';
	}
	sort( $found );
	return wp_normalize_path( $found[0] );
}

/**
 * Whether the current site's admin asked to delete the plugin's data.
 */
function symelo_backups_uninstall_wanted() {
	$settings = get_option( 'symelo_backups_settings' );
	return is_array( $settings ) && ! empty( $settings['delete_on_uninstall'] );
}

/**
 * Clean up the current site.
 */
function symelo_backups_uninstall_site() {
	global $wpdb;

	foreach ( array( 'symelo_backups_daily', 'symelo_backups_schedules', 'symelo_backups_runner', 'symelo_backups_runner_next', 'symelo_backups_storage_check' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	// The recovery file's key goes in any case; a later reinstall starts without one.
	delete_option( 'symelo_backups_recovery' );

	if ( ! symelo_backups_uninstall_wanted() ) {
		return;
	}

	$options = array(
		'symelo_backups_settings',
		'symelo_backups_schedules',
		'symelo_backups_destinations',
		'symelo_backups_remote_index',
		'symelo_backups_runner_token',
		'symelo_backups_version',
		'symelo_backups_pre_update_last',
		'symelo_backups_migration',
		'symelo_backups_imports_cleaned',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	delete_metadata( 'user', 0, 'symelo_backups_migration_hidden', '', true );
	delete_metadata( 'user', 0, 'symelo_backups_dismissed_failure', '', true );

	// OAuth tokens, and transients (OAuth state, notices, cached checks).
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'symelo_backups_oauth_' ) . '%',
			$wpdb->esc_like( '_transient_symelo_backups_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_symelo_backups_' ) . '%'
		)
	);
}

/**
 * Network-wide transients (multisite).
 */
function symelo_backups_uninstall_network() {
	global $wpdb;

	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
			$wpdb->esc_like( '_site_transient_symelo_backups_' ) . '%',
			$wpdb->esc_like( '_site_transient_timeout_symelo_backups_' ) . '%'
		)
	);
}

$symelo_backups_delete_files = false;
$symelo_backups_storage      = '';

if ( is_multisite() ) {
	switch_to_blog( get_main_site_id() );
	$symelo_backups_delete_files = symelo_backups_uninstall_wanted();
	$symelo_backups_storage      = symelo_backups_uninstall_storage();
	restore_current_blog();

	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $symelo_backups_site_id ) {
		switch_to_blog( (int) $symelo_backups_site_id );
		symelo_backups_uninstall_site();
		restore_current_blog();
	}
	if ( $symelo_backups_delete_files ) {
		symelo_backups_uninstall_network();
	}
} else {
	$symelo_backups_delete_files = symelo_backups_uninstall_wanted();
	$symelo_backups_storage      = symelo_backups_uninstall_storage();
	symelo_backups_uninstall_site();
}

// Lock files and the recovery configuration go in any case.
if ( '' !== $symelo_backups_storage ) {
	foreach ( (array) glob( $symelo_backups_storage . '/jobs/*.lock' ) as $symelo_backups_lock ) {
		wp_delete_file( (string) $symelo_backups_lock );
	}
	foreach ( (array) glob( $symelo_backups_storage . '/recovery/*' ) as $symelo_backups_file ) {
		if ( is_file( (string) $symelo_backups_file ) && ! in_array( basename( (string) $symelo_backups_file ), array( 'index.php', '.htaccess', 'web.config' ), true ) ) {
			wp_delete_file( (string) $symelo_backups_file );
		}
	}
}

// A prepared or unfinished restore goes in any case: its plan, staged files
// and staged tables, and its option (which puts back the network's active
// plugins if a restore set them aside). So do the restore tools and the
// recovery link that versions 1.0.13 and earlier kept in wp-content.
require_once __DIR__ . '/src/Autoloader.php';
\Symelo\Backups\Autoloader::register();
\Symelo\Backups\Restore\Gateway::forget();
\Symelo\Backups\Restore\Handoff::cleanup_legacy();
if ( '' !== $symelo_backups_storage ) {
	symelo_backups_uninstall_delete_tree( $symelo_backups_storage . '/restore', $symelo_backups_storage, true );
}
try {
	$symelo_backups_db = new \Symelo\Backups\Database\WpDb();
	\Symelo\Backups\Format\SqlImporter::drop_staged( $symelo_backups_db, \Symelo\Backups\Restorer\Steps::stage_prefix( (string) $GLOBALS['wpdb']->base_prefix ) );
	\Symelo\Backups\Format\SqlImporter::drop_staged( $symelo_backups_db, \Symelo\Backups\Restorer\Steps::old_prefix( (string) $GLOBALS['wpdb']->base_prefix ) );
} catch ( \Throwable $symelo_backups_error ) {
	unset( $symelo_backups_error ); // Nothing more to do; the tables are named sbt{hash}_* and sbo{hash}_*.
}

if ( $symelo_backups_delete_files ) {
	delete_site_option( 'symelo_backups_storage_check' );
}

if ( $symelo_backups_delete_files && '' !== $symelo_backups_storage ) {
	// Job state, logs and scratch files (backups/ and import/ stay).
	foreach ( array( 'jobs', 'logs', 'tmp' ) as $symelo_backups_sub ) {
		symelo_backups_uninstall_delete_tree( $symelo_backups_storage . '/' . $symelo_backups_sub, $symelo_backups_storage, true );
	}
}
