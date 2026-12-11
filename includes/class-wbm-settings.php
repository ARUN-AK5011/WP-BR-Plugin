<?php
/**
 * Settings screen controller.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Grouped settings: general, storage, retention, performance, security.
 */
class WBM_Settings {

	/**
	 * Render the settings screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-backup-manager' ) );
		}

		$settings = WBM_Settings_Repository::all();
		$scopes   = WBM_Data::scopes();
		$methods  = WBM_Data::compression_methods();

		require WBM_DIR . 'admin/views/settings.php';
	}

	/**
	 * Persist submitted settings.
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'wp-backup-manager' ) );
		}

		check_admin_referer( 'wbm_save_settings', 'wbm_settings_nonce' );

		$input = isset( $_POST['wbm'] ) && is_array( $_POST['wbm'] ) ? wp_unslash( $_POST['wbm'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		WBM_Settings_Repository::update( is_array( $input ) ? $input : array() );

		// The directory or its guards may have changed: re-probe on the next screen load.
		delete_transient( WBM_Storage::EXPOSURE_TRANSIENT );

		WBM_Notices::add(
			'success',
			__( 'Settings saved. Storage, exclusion and retention values are read by the next backup run.', 'wp-backup-manager' )
		);

		$tab = isset( $_POST['wbm_tab'] ) ? sanitize_key( wp_unslash( $_POST['wbm_tab'] ) ) : 'general';

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => WBM_SLUG_SETTINGS,
					'tab'  => $tab,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
