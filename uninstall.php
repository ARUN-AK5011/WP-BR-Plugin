<?php
/**
 * Uninstall routine.
 *
 * Removes the plugin's own tables, options, cron events, flash notices and
 * temporary workspaces. Stored backup archives are deliberately left in
 * wp-content/uploads/backups so uninstalling the UI never destroys the backups
 * themselves.
 *
 * @package WP_Backup_Manager
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Cron events first: a pending event would otherwise fire against a missing plugin.
foreach ( array( 'wbm_run_schedule', 'wbm_job_tick', 'wbm_restore_tick' ) as $hook ) {
	wp_clear_scheduled_hook( $hook );
}

$options = array(
	'wbm_settings',
	'wbm_schedules',
	'wbm_schema_version',
	'wbm_active_job',
	'wbm_active_restore',
	'wbm_restore_lock',
	'wbm_last_cron_error',
	'wbm_disk_synced',
	'wbm_workspace_pruned',
);

foreach ( $options as $option ) {
	delete_option( $option );
}

// Registry table: the rows describe archives this plugin no longer manages.
$wpdb->query( "DROP TABLE IF EXISTS `{$wpdb->prefix}wbm_backups`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// Per-user flash notices left behind by interrupted redirects.
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_wbm_flash_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_wbm_flash_' ) . '%'
	)
);

// Temporary working directories: partially built archives, staged restores,
// queue files and safety snapshots. Archives themselves are never touched.
$wbm_uploads = wp_upload_dir();
$wbm_dir     = trailingslashit( (string) $wbm_uploads['basedir'] ) . 'backups';
$wbm_work    = glob( $wbm_dir . '/.work-*', GLOB_ONLYDIR );
$wbm_restore = glob( $wbm_dir . '/.restore-*', GLOB_ONLYDIR );
$wbm_snaps   = glob( $wbm_dir . '/pre-restore-*.sql' );

foreach ( array_merge( (array) $wbm_work, (array) $wbm_restore ) as $wbm_tree ) {
	$wbm_files = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $wbm_tree, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $wbm_files as $wbm_item ) {
		$wbm_item->isDir() ? @rmdir( $wbm_item->getPathname() ) : @unlink( $wbm_item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	@rmdir( $wbm_tree ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}

foreach ( (array) $wbm_snaps as $wbm_snapshot ) {
	@unlink( $wbm_snapshot ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}
