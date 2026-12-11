<?php
/**
 * Create Backup screen controller.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Backup configuration and progress screen.
 *
 * The confirm/start actions are handled in JavaScript only: `start_backup()`
 * is the single seam where the phase 2 REST endpoint will be called.
 */
class WBM_Backup {

	/**
	 * Render the create-backup screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-backup-manager' ) );
		}

		$scopes     = WBM_Data::scopes();
		$methods    = WBM_Data::compression_methods();
		$exclusions = WBM_Data::default_exclusions();
		$stages     = WBM_Data::stages();
		$settings   = WBM_Settings_Repository::all();
		$selected   = (array) $settings['general']['scope'];
		$default_m  = (string) $settings['general']['format'];

		require WBM_DIR . 'admin/views/create-backup.php';
	}
}
