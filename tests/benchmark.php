<?php
/**
 * Benchmark harness: time a full backup of this site.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/wp-backup-manager/tests/benchmark.php zip
 *   wp eval-file wp-content/plugins/wp-backup-manager/tests/benchmark.php xz
 *   wp eval-file wp-content/plugins/wp-backup-manager/tests/benchmark.php xz database
 *
 * Arguments:
 *   1. method  zip | zstd | xz   (default zip)
 *   2. scope   comma-separated   (default database,uploads,themes,plugins)
 *
 * Optional: set WBM_XZ_BIN / WBM_ZSTD_BIN in the environment to bind an
 * external compressor that is not on PHP's PATH.
 *
 * Prints one JSON object so the numbers can be pasted straight into
 * docs/BENCHMARKS.md without transcription errors.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

$method = isset( $args[0] ) ? sanitize_key( (string) $args[0] ) : 'zip';
$scope  = isset( $args[1] ) ? array_map( 'sanitize_key', explode( ',', (string) $args[1] ) ) : array( 'database', 'uploads', 'themes', 'plugins' );

$xz   = (string) getenv( 'WBM_XZ_BIN' );
$zstd = (string) getenv( 'WBM_ZSTD_BIN' );

if ( '' !== $xz || '' !== $zstd ) {
	add_filter(
		'wbm_compression_binary',
		static function ( $path, $name ) use ( $xz, $zstd ) {
			if ( 'xz' === $name && '' !== $xz ) {
				return $xz;
			}

			if ( 'zstd' === $name && '' !== $zstd ) {
				return $zstd;
			}

			return $path;
		},
		10,
		2
	);
}

// Third argument: absolute path of the compressor binary matching the requested
// method (handy when it is installed outside PHP's PATH, e.g. Git for Windows'
// xz.exe). Only that codec is bound, so the reported capabilities stay honest.
if ( isset( $args[2] ) && '' !== (string) $args[2] ) {
	$bound = (string) $args[2];

	add_filter(
		'wbm_compression_binary',
		static function ( $path, $name ) use ( $bound, $method ) {
			return $name === $method ? $bound : $path;
		},
		20,
		2
	);
}

$memory_base = memory_get_usage( true );
$started     = microtime( true );
$max_step    = 0.0;
$steps       = 0;
$step_total  = 0.0;

$job = new WBM_Backup_Job();

try {
	$job->start(
		array(
			'method'  => $method,
			'scope'   => $scope,
			'type'    => 'manual',
			'label'   => 'Benchmark ' . $method,
			'storage' => 'local',
		)
	);
} catch ( Throwable $error ) {
	echo wp_json_encode( array( 'error' => $error->getMessage() ) ) . "\n";
	return;
}

$final = array();
$guard = 0;

while ( null !== WBM_Backup_Job::active() && $guard++ < 5000 ) {
	$tick    = microtime( true );
	$state   = $job->step();
	$elapsed = microtime( true ) - $tick;

	++$steps;
	$step_total += $elapsed;
	$max_step    = max( $max_step, $elapsed );

	if ( ! empty( $state['done'] ) ) {
		$final = $state;
		break;
	}
}

$total   = microtime( true ) - $started;
$record  = ! empty( $final['backup_id'] ) ? WBM_Backups_Repository::find( (string) $final['backup_id'] ) : null;
$archive = WBM_Storage::instance()->archive_path( (string) ( $record['filename'] ?? '' ) );
$size    = is_file( $archive ) ? (int) filesize( $archive ) : 0;

echo wp_json_encode(
	array(
		'method'         => $method,
		'scope'          => implode( ',', $scope ),
		'backup_id'      => (string) ( $record['id'] ?? '' ),
		'archive'        => (string) ( $record['filename'] ?? '' ),
		'status'         => (string) ( $record['status'] ?? 'failed' ),
		'size_bytes'     => $size,
		'size_human'     => size_format( $size, 2 ),
		'files'          => (int) ( $record['files'] ?? 0 ),
		'rows'           => (int) ( $record['rows'] ?? 0 ),
		'total_seconds'  => round( $total, 2 ),
		'steps'          => $steps,
		'step_total'     => round( $step_total, 2 ),
		'max_step_secs'  => round( $max_step, 2 ),
		'peak_memory_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
		'base_memory_mb' => round( $memory_base / 1048576, 1 ),
		'php'            => PHP_VERSION,
		'wp'             => get_bloginfo( 'version' ),
		'plugin'         => WBM_VERSION,
		'compression'    => WBM_Archive::capabilities()['high'],
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
) . "\n";
