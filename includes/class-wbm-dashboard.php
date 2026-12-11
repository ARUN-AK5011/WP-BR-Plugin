<?php
/**
 * Dashboard screen controller.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Overview screen: statistics, quick actions, recent activity, storage.
 */
class WBM_Dashboard {

	/**
	 * Render the dashboard.
	 */
	public static function render(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-backup-manager' ) );
		}

		$stats     = WBM_Data::stats();
		$recent    = array_slice( WBM_Data::backups(), 0, 5 );
		$schedules = WBM_Data::schedules();

		require WBM_DIR . 'admin/views/dashboard.php';
	}
}
