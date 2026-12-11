<?php
/**
 * WP-CLI commands for backups, restores and diagnostics.
 *
 * Usage:
 *
 *   wp backup-manager backup   [--scope=...] [--method=zip|zstd|xz] [--label=...] [--exclude=...] [--yes]
 *   wp backup-manager list     [--format=table|json|csv]
 *   wp backup-manager restore  <id|file> [--scope=...] [--yes]
 *   wp backup-manager verify   <id|file>
 *   wp backup-manager delete   <id> [--yes]
 *   wp backup-manager schedule [<id>] [--run]
 *   wp backup-manager info
 *
 * The same resumable job classes the admin UI drives are stepped here in a loop,
 * so a CLI run and an admin run are the same code path with a different driver.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `wp backup-manager` command when WP-CLI is present.
 */
class WBM_CLI {

	/**
	 * Run a backup and wait for it to finish.
	 *
	 * ## OPTIONS
	 *
	 * [--scope=<list>]
	 * : Comma-separated components: database, uploads, themes, plugins, mu-plugins, wp-config.
	 *
	 * [--method=<method>]
	 * : zip, zstd or xz.
	 * ---
	 * default: zip
	 * ---
	 *
	 * [--label=<label>]
	 * : Human readable label for the backup.
	 *
	 * [--exclude=<list>]
	 * : Comma-separated extra exclude patterns.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp backup-manager backup --scope=database --method=zip
	 *     wp backup-manager backup --scope=database,uploads --method=xz --label="Nightly"
	 *
	 * @param array<int,string>    $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function backup( $args, $assoc_args ): void {
		$method = (string) ( $assoc_args['method'] ?? 'zip' );
		$method = in_array( $method, array( 'zip', 'zstd', 'xz' ), true ) ? $method : 'zip';
		$scope  = isset( $assoc_args['scope'] )
			? array_map( 'trim', explode( ',', (string) $assoc_args['scope'] ) )
			: (array) WBM_Settings_Repository::get( 'general', 'scope', array( 'database', 'uploads', 'themes', 'plugins' ) );
		$scope  = array_values( array_intersect( array_map( 'sanitize_key', $scope ), array_keys( WBM_Data::scopes() ) ) );

		\WP_CLI::confirm( sprintf( 'Create a %s backup of: %s?', strtoupper( $method ), implode( ', ', $scope ) ), $assoc_args );

		$job          = new WBM_Backup_Job();
		$args_for_job = array(
			'method' => $method,
			'scope'  => $scope,
			'type'   => 'manual',
			'label'  => (string) ( $assoc_args['label'] ?? '' ),
		);

		if ( ! empty( $assoc_args['exclude'] ) ) {
			$args_for_job['exclude'] = array_merge(
				WBM_Data::default_exclusions(),
				array_map( 'trim', explode( ',', (string) $assoc_args['exclude'] ) )
			);
		}

		try {
			$state = $job->start( $args_for_job );
		} catch ( Throwable $error ) {
			\WP_CLI::error( $error->getMessage() );
			return;
		}

		foreach ( (array) ( $state['notices'] ?? array() ) as $notice ) {
			\WP_CLI::warning( (string) $notice );
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Backing up', 100 );
		$last     = 0;

		while ( true ) {
			$state = $job->step();

			if ( ! empty( $state['done'] ) ) {
				$progress->finish();
				break;
			}

			$percent = max( 0, min( 100, (int) ( $state['progress'] ?? 0 ) ) );
			$progress->tick( max( 0, $percent - $last ) );
			$last = $percent;
		}

		\WP_CLI::success(
			sprintf(
				'Backup %s written: %s (%s, %d files, %d rows, %ds).',
				(string) $state['backup_id'],
				(string) $state['archive'],
				size_format( (int) $state['size'], 2 ),
				(int) ( $state['files'] ?? 0 ),
				(int) ( $state['rows'] ?? 0 ),
				(int) ( $state['elapsed'] ?? 0 )
			)
		);
	}

	/**
	 * List stored backups.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array<int,string>    $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function list( $args, $assoc_args ): void {
		WBM_Backups_Repository::sync_from_disk();

		$rows = array();

		foreach ( (array) WBM_Backups_Repository::all() as $backup ) {
			$rows[] = array(
				'id'       => $backup['id'],
				'created'  => gmdate( 'Y-m-d H:i:s', (int) $backup['created'] ),
				'size'     => size_format( (int) $backup['size'], 2 ),
				'method'   => strtoupper( (string) $backup['compression'] ),
				'type'     => (string) $backup['type'],
				'status'   => (string) $backup['status'],
				'files'    => (int) $backup['files'],
				'filename' => (string) $backup['filename'],
			);
		}

		if ( ! $rows ) {
			\WP_CLI::warning( 'No backups yet. Run: wp backup-manager backup' );
			return;
		}

		\WP_CLI\Utils\format_items(
			(string) ( $assoc_args['format'] ?? 'table' ),
			$rows,
			array( 'id', 'created', 'size', 'method', 'type', 'status', 'files', 'filename' )
		);
	}

	/**
	 * Restore a backup from the registry or an archive path.
	 *
	 * ## OPTIONS
	 *
	 * <id|file>
	 * : Backup ID (bkp-...) or a path to a .zip / .tar.zst archive.
	 *
	 * [--scope=<list>]
	 * : Components to restore. Defaults to everything in the archive.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * @param array<int,string>    $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function restore( $args, $assoc_args ): void {
		$target = (string) ( $args[0] ?? '' );
		$path   = $this->resolve_archive( $target );

		if ( '' === $path ) {
			\WP_CLI::error( 'Could not find that backup: ' . $target );
			return;
		}

		\WP_CLI::confirm(
			sprintf( 'Restore %s over this site? A safety snapshot of the current database is written first.', basename( $path ) ),
			$assoc_args
		);

		$scope = isset( $assoc_args['scope'] )
			? array_map( 'trim', explode( ',', (string) $assoc_args['scope'] ) )
			: array_keys( WBM_Data::scopes() );

		$job = new WBM_Restore_Job();

		try {
			$state = $job->start( $path, $scope, '' );
		} catch ( Throwable $error ) {
			\WP_CLI::error( $error->getMessage() );
			return;
		}

		$progress = \WP_CLI\Utils\make_progress_bar( 'Restoring', 100 );
		$last     = 0;

		while ( true ) {
			$state = $job->step();

			if ( ! empty( $state['done'] ) ) {
				$progress->finish();
				break;
			}

			$percent = max( 0, min( 100, (int) ( $state['progress'] ?? 0 ) ) );
			$progress->tick( max( 0, $percent - $last ) );
			$last = $percent;
		}

		\WP_CLI::success(
			sprintf( 'Restore finished: %d files, %d rows.', (int) ( $state['applied'] ?? 0 ), (int) ( $state['rows'] ?? 0 ) )
		);
	}

	/**
	 * Verify every checksum in an archive.
	 *
	 * @param array<int,string> $args Positional arguments.
	 */
	public function verify( $args ): void {
		$path = $this->resolve_archive( (string) ( $args[0] ?? '' ) );

		if ( '' === $path ) {
			\WP_CLI::error( 'Could not find that backup.' );
			return;
		}

		try {
			$manifest = WBM_Archive::verify( $path );
		} catch ( Throwable $error ) {
			\WP_CLI::error( 'Verification failed: ' . $error->getMessage() );
			return;
		}

		\WP_CLI::success(
			sprintf( '%d entries verified, manifest format v%s, site %s.', count( (array) $manifest['files'] ), (string) ( $manifest['format_version'] ?? '?' ), (string) ( $manifest['site_url'] ?? '-' ) )
		);
	}

	/**
	 * Delete a backup row and its archive.
	 *
	 * @param array<int,string>    $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function delete( $args, $assoc_args ): void {
		$id     = (string) ( $args[0] ?? '' );
		$record = WBM_Backups_Repository::find( $id );

		if ( ! $record ) {
			\WP_CLI::error( 'No backup with that ID.' );
			return;
		}

		\WP_CLI::confirm( 'Delete ' . $record['filename'] . ' and its registry row?', $assoc_args );

		$path = WBM_Storage::instance()->safe_archive_path( (string) $record['filename'] );

		if ( $path && is_file( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		WBM_Backups_Repository::delete( (int) $record['id'] );
		WBM_Data::flush();

		\WP_CLI::success( 'Deleted ' . $id . '.' );
	}

	/**
	 * Show schedules, or run one now.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : Schedule ID.
	 *
	 * [--run]
	 * : Run the schedule immediately through the cron handler.
	 *
	 * @param array<int,string>    $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function schedule( $args, $assoc_args ): void {
		$id = (string) ( $args[0] ?? '' );

		if ( '' !== $id && isset( $assoc_args['run'] ) ) {
			WBM_Cron::run_schedule( $id );
			\WP_CLI::success( 'Schedule ' . $id . ' triggered.' );

			return;
		}

		$rows = array();

		foreach ( (array) WBM_Data::schedules() as $schedule ) {
			$rows[] = array(
				'id'        => (string) ( $schedule['id'] ?? '' ),
				'label'     => (string) ( $schedule['label'] ?? '' ),
				'frequency' => (string) ( $schedule['frequency'] ?? '' ),
				'time'      => (string) ( $schedule['time'] ?? '' ),
				'enabled'   => ! empty( $schedule['enabled'] ) ? 'yes' : 'no',
				'next_run'  => ! empty( $schedule['next_run'] ) ? gmdate( 'Y-m-d H:i', (int) $schedule['next_run'] ) : '-',
			);
		}

		if ( ! $rows ) {
			\WP_CLI::warning( 'No schedules defined. Add one in Settings → Scheduled Backups.' );

			return;
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'label', 'frequency', 'time', 'enabled', 'next_run' ) );
	}

	/**
	 * Show detected compression support, storage and cron state.
	 */
	public function info(): void {
		$capabilities = WBM_Archive::capabilities();
		$storage      = WBM_Storage::instance();

		$rows = array(
			array(
				'key'   => 'PHP',
				'value' => PHP_VERSION,
			),
			array(
				'key'   => 'WordPress',
				'value' => get_bloginfo( 'version' ),
			),
			array(
				'key'   => 'Plugin',
				'value' => WBM_VERSION,
			),
			array(
				'key'   => 'ZipArchive',
				'value' => $capabilities['zip_ext'] ? 'yes' : 'no',
			),
			array(
				'key'   => 'Phar',
				'value' => $capabilities['phar'] ? 'yes' : 'no',
			),
			array(
				'key'   => 'proc_open',
				'value' => $capabilities['proc_open'] ? 'yes' : 'no',
			),
			array(
				'key'   => 'zstd binary',
				'value' => $capabilities['zstd_bin'] ? $capabilities['zstd_bin'] : 'not found',
			),
			array(
				'key'   => 'xz binary',
				'value' => ! empty( $capabilities['xz_bin'] ) ? $capabilities['xz_bin'] : 'not found',
			),
			array(
				'key'   => 'backup dir',
				'value' => $storage->directory(),
			),
			array(
				'key'   => 'free space',
				'value' => size_format( (int) $capabilities['free'], 2 ),
			),
			array(
				'key'   => 'WP-Cron',
				'value' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled by constant' : 'enabled',
			),
		);

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Turn an ID or a path into an archive path on disk.
	 *
	 * @param string $target Backup ID or file path.
	 * @return string Absolute path, or an empty string.
	 */
	private function resolve_archive( string $target ): string {
		if ( '' === $target ) {
			return '';
		}

		if ( is_file( $target ) ) {
			return $target;
		}

		$record = WBM_Backups_Repository::find( $target );

		if ( $record ) {
			$path = WBM_Storage::instance()->safe_archive_path( (string) $record['filename'] );

			return $path && is_file( $path ) ? $path : '';
		}

		$by_name = WBM_Storage::instance()->safe_archive_path( $target );

		return $by_name && is_file( $by_name ) ? $by_name : '';
	}
}
