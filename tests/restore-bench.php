<?php
/**
 * Benchmark harness: time a restore from an existing archive.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/wp-backup-manager/tests/restore-bench.php <id|filename> [scope]
 *
 * Arguments:
 *   1. Backup ID (`bkp-…`) or archive file name (default: the newest completed backup).
 *   2. Scope, comma-separated (default: database).
 *
 * Restoring the database replaces content with the copy inside the archive, so
 * run it against a backup you are happy to restore. Files are only replaced when
 * the file scope is requested.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

$target = isset( $args[0] ) ? (string) $args[0] : '';
$scope  = isset( $args[1] ) ? array_map( 'sanitize_key', explode( ',', (string) $args[1] ) ) : array( 'database' );

if ( '' === $target ) {
	$rows   = array_values( array_filter( WBM_Backups_Repository::all(), static fn( array $row ): bool => 'completed' === $row['status'] ) );
	$target = (string) ( $rows[0]['id'] ?? '' );
}

$record  = WBM_Backups_Repository::find( $target );
$storage = WBM_Storage::instance();
$archive = null !== $record ? $storage->safe_archive_path( (string) $record['filename'] ) : null;

if ( null === $archive ) {
	$archive = $storage->safe_archive_path( $target );
}

if ( null === $archive ) {
	echo wp_json_encode( array( 'error' => 'No archive found for ' . $target ) ) . "\n";
	return;
}

$started     = microtime( true );
$max_step    = 0.0;
$steps       = 0;
$memory_base = memory_get_usage( true );

$job = new WBM_Restore_Job();

try {
	$job->start( $archive, $scope, (string) ( $record['id'] ?? '' ) );
} catch ( Throwable $error ) {
	echo wp_json_encode( array( 'error' => $error->getMessage() ) ) . "\n";
	return;
}

$final = array();
$guard = 0;

while ( null !== WBM_Restore_Job::active() && $guard++ < 5000 ) {
	$tick    = microtime( true );
	$state   = $job->step();
	$elapsed = microtime( true ) - $tick;

	++$steps;
	$max_step = max( $max_step, $elapsed );

	if ( ! empty( $state['done'] ) ) {
		$final = $state;
		break;
	}
}

echo wp_json_encode(
	array(
		'archive'        => basename( $archive ),
		'size_bytes'     => (int) filesize( $archive ),
		'scope'          => implode( ',', $scope ),
		'status'         => (string) ( $final['status'] ?? 'unknown' ),
		'total_seconds'  => round( microtime( true ) - $started, 2 ),
		'steps'          => $steps,
		'max_step_secs'  => round( $max_step, 2 ),
		'peak_memory_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
		'base_memory_mb' => round( $memory_base / 1048576, 1 ),
		'php'            => PHP_VERSION,
		'plugin'         => WBM_VERSION,
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
) . "\n";
