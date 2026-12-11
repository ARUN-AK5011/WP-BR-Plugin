<?php
/**
 * Restore screen controller.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Restore management: existing archives, uploads, scope and safety checks.
 */
class WBM_Restore {

	/**
	 * Archives accepted by the uploader.
	 *
	 * @return array<int,string>
	 */
	public static function allowed_extensions(): array {
		return array( 'zip', 'tar.zst', 'zst', 'tar.xz', 'xz', 'tar.gz', 'tgz' );
	}

	/**
	 * Render the restore screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-backup-manager' ) );
		}

		$backups = WBM_Data::backups();
		$scopes  = WBM_Data::scopes();
		$methods = WBM_Data::compression_methods();

		require WBM_DIR . 'admin/views/restore.php';
	}

	/**
	 * Handle the archive upload form.
	 *
	 * Phase 1 validates the request and the file type, then redirects with an
	 * honest notice. No archive is stored and no restore is executed.
	 */
	public static function handle_upload(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to upload backup archives.', 'wp-backup-manager' ) );
		}

		check_admin_referer( 'wbm_upload_archive', 'wbm_upload_nonce' );

		$redirect = add_query_arg( 'page', WBM_SLUG_RESTORE, admin_url( 'admin.php' ) );

		if ( empty( $_FILES['wbm_archive'] ) || ! isset( $_FILES['wbm_archive']['tmp_name'] ) ) {
			WBM_Notices::add( 'error', __( 'No archive was received. Choose a ZIP or ZSTD archive and try again.', 'wp-backup-manager' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$file = $_FILES['wbm_archive']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! empty( $file['error'] ) ) {
			WBM_Notices::add( 'error', __( 'The upload failed before it reached WordPress. Check the file size against your upload limit.', 'wp-backup-manager' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
			WBM_Notices::add( 'error', __( 'The uploaded file could not be verified as an HTTP upload.', 'wp-backup-manager' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$filename = sanitize_file_name( (string) $file['name'] );
		$lower    = strtolower( $filename );
		$accepted = false;

		foreach ( self::allowed_extensions() as $extension ) {
			if ( str_ends_with( $lower, '.' . $extension ) ) {
				$accepted = true;
				break;
			}
		}

		if ( ! $accepted ) {
			WBM_Notices::add( 'error', __( 'Unsupported archive type. Upload a .zip, .tar.zst or .tar.xz archive produced by WP Backup Manager.', 'wp-backup-manager' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$storage = WBM_Storage::instance();

		if ( ! $storage->initialize() ) {
			WBM_Notices::add( 'error', __( 'The backup directory is not writable, so the archive could not be stored.', 'wp-backup-manager' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		$method = WBM_Archive::method_from_filename( $lower );
		$stored = 'backup-upload-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false, false ) ) . WBM_Archive::extension( $method );
		$target = $storage->archive_path( $stored );

		if ( ! move_uploaded_file( $file['tmp_name'], $target ) ) {
			WBM_Notices::add( 'error', __( 'The upload could not be moved into the protected backup directory.', 'wp-backup-manager' ) );
			wp_safe_redirect( $redirect );
			exit;
		}

		@chmod( $target, 0640 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		try {
			$manifest = WBM_Archive::read_manifest( $target );
		} catch ( Throwable $error ) {
			@unlink( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			WBM_Notices::add( 'error', $error->getMessage() );
			wp_safe_redirect( $redirect );
			exit;
		}

		WBM_Backups_Repository::sync_from_disk();
		WBM_Data::flush();

		WBM_Notices::add(
			'success',
			sprintf(
				/* translators: 1: original file name, 2: human readable size, 3: entry count. */
				__( '%1$s (%2$s) was uploaded and its manifest read: %3$s entries. Select it from the list to restore.', 'wp-backup-manager' ),
				$filename,
				WBM_Data::format_bytes( (int) $file['size'] ),
				number_format_i18n( count( (array) ( $manifest['files'] ?? array() ) ) )
			)
		);

		wp_safe_redirect( add_query_arg( 'uploaded', rawurlencode( $stored ), $redirect ) );
		exit;
	}
}
