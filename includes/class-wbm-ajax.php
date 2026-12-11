<?php
/**
 * AJAX endpoints for the backup and restore workers.
 *
 * Every endpoint checks the capability and a shared nonce, then delegates to the
 * engine and returns the progress payload the admin JavaScript renders. Nothing
 * here writes to the database outside the engine, and no endpoint exposes an
 * archive path or credential.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * AJAX controller.
 */
class WBM_Ajax {

	/**
	 * Nonce action shared by the job endpoints.
	 */
	const NONCE = 'wbm_job';

	/**
	 * Verify capability and nonce, or send a JSON error.
	 */
	private static function authorize(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to run backups.', 'wp-backup-manager' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );
	}

	/**
	 * Read a list value from the request.
	 *
	 * @param string $key Request key.
	 * @return array<int,string>
	 */
	private static function list_param( string $key ): array {
		$value = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		return array_values( array_filter( array_map( 'sanitize_text_field', (array) $value ) ) );
	}

	/**
	 * Start a backup run.
	 */
	/**
	 * Check that the saved S3-compatible destination answers a signed request.
	 */
	public static function test_remote(): void {
		self::authorize();

		$client = WBM_S3::from_configuration();

		if ( null === $client ) {
			wp_send_json_error(
				array( 'message' => __( 'Save a bucket, region, access key and secret first, then test the connection.', 'wp-backup-manager' ) ),
				400
			);
		}

		$result = $client->test_connection();
		$info   = $client->describe();

		if ( empty( $result['ok'] ) ) {
			wp_send_json_error(
				array(
					'message' => (string) ( $result['message'] ?? __( 'The bucket refused the request.', 'wp-backup-manager' ) ),
					'bucket'  => (string) $info['bucket'],
				),
				400
			);
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: 1: bucket name, 2: region. */
					__( 'Connected to %1$s in %2$s. Archives will be written under %3$s.', 'wp-backup-manager' ),
					(string) $info['bucket'],
					(string) $info['region'],
					(string) $info['prefix']
				),
				'bucket'  => (string) $info['bucket'],
				'region'  => (string) $info['region'],
				'prefix'  => (string) $info['prefix'],
			)
		);
	}

	/**
	 * Start a backup job from the Create Backup screen.
	 *
	 * The job runs as a resumable state machine; this handler only validates the
	 * request, seeds the job state and returns the job id the browser will step.
	 */
	public static function backup_start(): void {
		self::authorize();

		$method  = isset( $_POST['method'] ) ? sanitize_key( (string) wp_unslash( $_POST['method'] ) ) : 'zip';
		$scope   = array_map( 'sanitize_key', self::list_param( 'scope' ) );
		$storage = isset( $_POST['storage'] ) ? sanitize_key( (string) wp_unslash( $_POST['storage'] ) ) : 'local';

		try {
			$job   = new WBM_Backup_Job();
			$state = $job->start(
				array(
					'method'  => $method,
					'scope'   => $scope,
					'exclude' => self::list_param( 'exclude' ),
					'type'    => 'manual',
					'storage' => 'remote' === $storage ? 'remote' : 'local',
				)
			);

			wp_send_json_success( $state );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 400 );
		}
	}

	/**
	 * Advance a backup run.
	 */
	public static function backup_step(): void {
		self::authorize();

		try {
			$job = new WBM_Backup_Job();

			wp_send_json_success( $job->step() );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 500 );
		}
	}

	/**
	 * Cancel a backup run.
	 */
	public static function backup_cancel(): void {
		self::authorize();

		$job = new WBM_Backup_Job();
		$job->cancel();

		wp_send_json_success( array( 'cancelled' => true ) );
	}

	/**
	 * Report whether a run is in flight (used when the page reloads mid-run).
	 */
	public static function backup_status(): void {
		self::authorize();

		$state = WBM_Backup_Job::active();

		if ( null === $state ) {
			wp_send_json_success( array( 'running' => false ) );
		}

		wp_send_json_success(
			array(
				'running'   => true,
				'progress'  => (int) ( $state['progress'] ?? 0 ),
				'phase'     => (string) ( $state['phase'] ?? '' ),
				'backup_id' => (string) ( $state['backup_id'] ?? '' ),
			)
		);
	}

	/**
	 * Read an archive manifest and verify its checksums.
	 */
	public static function restore_validate(): void {
		self::authorize();

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['backup_id'] ) ) : '';
		$record    = WBM_Backups_Repository::find( $backup_id );
		$path      = $record ? WBM_Storage::instance()->safe_archive_path( (string) $record['filename'] ) : null;

		if ( ! $path ) {
			wp_send_json_error( array( 'message' => __( 'That archive could not be found in the backup directory.', 'wp-backup-manager' ) ), 404 );
		}

		try {
			$started  = microtime( true );
			$tar_path = WBM_Archive::maybe_prepare_tar( $path );
			$manifest = WBM_Archive::read_manifest( $path, $tar_path );
			$names    = array_map( 'strval', array_keys( (array) $manifest['files'] ) );
			$total    = count( $names );
			$checked  = 0;
			$failed   = '';

			while ( $checked < $total && microtime( true ) - $started < 6 ) {
				try {
					$next = WBM_Archive::verify_batch( $path, $names, (array) $manifest['files'], $checked, 6 - ( microtime( true ) - $started ), $tar_path );
				} catch ( Throwable $error ) {
					$failed = $error->getMessage();
					break;
				}

				if ( $next <= $checked ) {
					break;
				}

				$checked = $next;
			}

			if ( $tar_path && is_file( $tar_path ) ) {
				@unlink( $tar_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			$complete = $checked >= $total;

			WBM_Backups_Repository::update_integrity( (string) $record['id'], $failed ? 'failed' : ( $complete ? 'verified' : 'unverified' ) );
			WBM_Data::flush();

			wp_send_json_success(
				array(
					'verified' => '' === $failed,
					'complete' => $complete,
					'checked'  => $checked,
					'entries'  => $total,
					'files'    => (int) ( $manifest['files'] ? count( (array) $manifest['files'] ) : 0 ),
					'database' => in_array( 'database.sql', $names, true ),
					'created'  => (string) ( $manifest['created_utc'] ?? '' ),
					'site_url' => (string) ( $manifest['site_url'] ?? '' ),
					'method'   => (string) ( $manifest['method'] ?? '' ),
					'message'  => $failed ? $failed : __( 'Manifest and checksums verified.', 'wp-backup-manager' ),
				)
			);
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 422 );
		}
	}

	/**
	 * Accept an uploaded archive and register it.
	 *
	 * The file never keeps its client name: it is stored under a generated backup
	 * name inside the protected directory, so nothing can traverse out of it.
	 */
	public static function restore_upload(): void {
		self::authorize();

		$error_code = isset( $_FILES['archive']['error'] ) ? absint( wp_unslash( $_FILES['archive']['error'] ) ) : UPLOAD_ERR_NO_FILE;

		if ( empty( $_FILES['archive']['tmp_name'] ) || UPLOAD_ERR_OK !== $error_code ) {
			wp_send_json_error( array( 'message' => __( 'No archive was uploaded.', 'wp-backup-manager' ) ), 400 );
		}

		$name = sanitize_file_name( (string) wp_unslash( $_FILES['archive']['name'] ?? '' ) );

		if ( ! preg_match( '/\.(?:zip|tar\.zst|tar\.xz)$/i', $name ) ) {
			wp_send_json_error( array( 'message' => __( 'Only .zip, .tar.zst and .tar.xz archives can be restored.', 'wp-backup-manager' ) ), 400 );
		}

		$storage = WBM_Storage::instance();

		if ( ! $storage->initialize() ) {
			wp_send_json_error( array( 'message' => __( 'The backup directory is not writable.', 'wp-backup-manager' ) ), 500 );
		}

		$method   = WBM_Archive::method_from_filename( strtolower( $name ) );
		$filename = 'backup-upload-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false, false ) ) . WBM_Archive::extension( $method );
		$target   = $storage->archive_path( $filename );

		if ( ! move_uploaded_file( (string) $_FILES['archive']['tmp_name'], $target ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- is_uploaded_file()/move_uploaded_file() require the raw temporary path PHP created.
			wp_send_json_error( array( 'message' => __( 'Could not move the upload into the protected backup directory.', 'wp-backup-manager' ) ), 500 );
		}

		@chmod( $target, 0640 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		try {
			$manifest = WBM_Archive::read_manifest( $target );
		} catch ( Throwable $error ) {
			@unlink( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			wp_send_json_error( array( 'message' => $error->getMessage() ), 422 );
		}

		WBM_Backups_Repository::sync_from_disk();
		WBM_Data::flush();

		$record = null;

		foreach ( WBM_Backups_Repository::all() as $row ) {
			if ( $row['filename'] === $filename ) {
				$record = $row;
				break;
			}
		}

		wp_send_json_success(
			array(
				'backup_id' => $record ? (string) $record['id'] : '',
				'filename'  => $filename,
				'size'      => (int) ( $record['size'] ?? 0 ),
				'files'     => isset( $manifest['files'] ) ? count( (array) $manifest['files'] ) : 0,
				'message'   => __( 'Archive uploaded and its manifest read successfully.', 'wp-backup-manager' ),
			)
		);
	}

	/**
	 * Delete an archive from the history table.
	 */
	public static function delete_backup(): void {
		self::authorize();

		$id = isset( $_POST['backup_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['backup_id'] ) ) : '';

		if ( '' === $id || ! WBM_Archive_Actions::delete( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'That backup could not be deleted.', 'wp-backup-manager' ) ), 404 );
		}

		wp_send_json_success( array( 'deleted' => $id ) );
	}

	/**
	 * Start a restore.
	 */
	public static function restore_start(): void {
		self::authorize();

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['backup_id'] ) ) : '';
		$scope     = array_map( 'sanitize_key', self::list_param( 'scope' ) );
		$record    = WBM_Backups_Repository::find( $backup_id );
		$path      = $record ? WBM_Storage::instance()->safe_archive_path( (string) $record['filename'] ) : null;

		if ( ! $path ) {
			wp_send_json_error( array( 'message' => __( 'That archive is no longer available on disk.', 'wp-backup-manager' ) ), 404 );
		}

		try {
			$job   = new WBM_Restore_Job();
			$state = $job->start( $path, $scope, $backup_id );

			// Keep the restore moving even if the browser tab closes.
			wp_schedule_single_event( time() + 30, WBM_Cron::HOOK_RESTORE );

			wp_send_json_success( $state );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 400 );
		}
	}

	/**
	 * Advance a restore.
	 */
	public static function restore_step(): void {
		self::authorize();

		try {
			$job   = new WBM_Restore_Job();
			$state = $job->step();

			if ( empty( $state['done'] ) ) {
				wp_schedule_single_event( time() + 30, WBM_Cron::HOOK_RESTORE );
			}

			wp_send_json_success( $state );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 500 );
		}
	}

	/**
	 * Cancel a restore.
	 */
	public static function restore_cancel(): void {
		self::authorize();

		$job = new WBM_Restore_Job();
		$job->cancel();

		wp_clear_scheduled_hook( WBM_Cron::HOOK_RESTORE );

		wp_send_json_success( array( 'cancelled' => true ) );
	}
}
