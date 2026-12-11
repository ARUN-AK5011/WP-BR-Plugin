<?php
/**
 * Backup History action handlers: download, delete, verify.
 *
 * These are admin-post handlers rather than REST routes so every action carries
 * a nonce and the capability check runs before anything touches the filesystem.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shared archive actions used by the history screens.
 */
class WBM_Archive_Actions {

	/**
	 * Stream an archive to the current user.
	 *
	 * The archive never gets a public URL: it sits behind .htaccess/web.config
	 * guards and is only readable through this nonce-checked handler.
	 */
	public static function download(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to download backups.', 'wp-backup-manager' ) );
		}

		check_admin_referer( 'wbm_download_backup' );

		$id     = isset( $_GET['backup'] ) ? sanitize_text_field( wp_unslash( $_GET['backup'] ) ) : '';
		$record = WBM_Backups_Repository::find( $id );
		$path   = $record ? WBM_Storage::instance()->safe_archive_path( (string) $record['filename'] ) : null;

		if ( ! $path ) {
			wp_die( esc_html__( 'That archive is not available on disk.', 'wp-backup-manager' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( (string) $record['filename'] ) . '"' );
		header( 'Content-Length: ' . (int) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( $handle ) {
			while ( ! feof( $handle ) ) {
				echo fread( $handle, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread
				flush();
			}

			fclose( $handle );
		}

		exit;
	}

	/**
	 * Delete an archive and its registry row.
	 *
	 * @param string $id Backup ID.
	 * @return bool True when a record was removed.
	 */
	public static function delete( string $id ): bool {
		$record = WBM_Backups_Repository::find( $id );

		if ( ! $record ) {
			return false;
		}

		$path = WBM_Storage::instance()->safe_archive_path( (string) $record['filename'] );

		if ( $path && is_file( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		WBM_Backups_Repository::delete( $id );
		WBM_Data::flush();

		return true;
	}

	/**
	 * Delete handler for the history row action.
	 */
	public static function handle_delete(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to delete backups.', 'wp-backup-manager' ) );
		}

		check_admin_referer( 'wbm_delete_backup' );

		$id = isset( $_POST['backup'] ) ? sanitize_text_field( wp_unslash( $_POST['backup'] ) ) : '';

		if ( '' === $id || ! self::delete( $id ) ) {
			WBM_Notices::add( 'error', __( 'That backup could not be deleted.', 'wp-backup-manager' ) );
		} else {
			WBM_Notices::add( 'success', __( 'Backup and archive deleted.', 'wp-backup-manager' ), true );
		}

		wp_safe_redirect( add_query_arg( 'page', WBM_SLUG_HISTORY, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Re-verify an archive against its manifest and update the badge.
	 */
	public static function handle_verify(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to verify backups.', 'wp-backup-manager' ) );
		}

		check_admin_referer( 'wbm_verify_backup' );

		$id     = isset( $_POST['backup'] ) ? sanitize_text_field( wp_unslash( $_POST['backup'] ) ) : '';
		$record = WBM_Backups_Repository::find( $id );
		$path   = $record ? WBM_Storage::instance()->safe_archive_path( (string) $record['filename'] ) : null;

		if ( ! $path ) {
			WBM_Notices::add( 'error', __( 'That archive is not available on disk.', 'wp-backup-manager' ) );
		} else {
			$manifest = array();

			try {
				$manifest = WBM_Archive::verify( $path );
				$checked  = count( (array) ( $manifest['files'] ?? array() ) );

				WBM_Backups_Repository::update_integrity( (string) $record['id'], 'verified' );
				WBM_Data::flush();

				WBM_Notices::add(
					'success',
					sprintf(
						/* translators: %d: number of verified entries. */
						__( 'Archive verified: %d entries match their checksums.', 'wp-backup-manager' ),
						$checked
					),
					true
				);
			} catch ( Throwable $error ) {
				WBM_Backups_Repository::update_integrity( (string) $record['id'], 'failed' );
				WBM_Data::flush();
				WBM_Notices::add( 'error', $error->getMessage(), true );
			}
		}

		$redirect = add_query_arg( 'page', WBM_SLUG_HISTORY, admin_url( 'admin.php' ) );

		if ( $record ) {
			$redirect = add_query_arg(
				array(
					'page'   => WBM_SLUG_HISTORY,
					'view'   => 'detail',
					'backup' => rawurlencode( (string) $record['id'] ),
				),
				admin_url( 'admin.php' )
			);
		}

		wp_safe_redirect( $redirect );
		exit;
	}
}
