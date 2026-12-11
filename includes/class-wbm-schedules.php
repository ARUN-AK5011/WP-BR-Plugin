<?php
/**
 * Scheduled Backups screen controller.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schedule configuration. Records persist in the `wbm_schedules` option so the
 * form is fully interactive; the WP-Cron events themselves arrive in phase 2.
 */
class WBM_Schedules {

	/**
	 * Render the schedules screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-backup-manager' ) );
		}

		$schedules = WBM_Data::schedules();
		$scopes    = WBM_Data::scopes();
		$methods   = WBM_Data::compression_methods();

		// Optional edit target.
		$edit_id = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$editing = null;

		foreach ( $schedules as $schedule ) {
			if ( '' !== $edit_id && $schedule['id'] === $edit_id ) {
				$editing = $schedule;
			}
		}

		require WBM_DIR . 'admin/views/schedules.php';
	}

	/**
	 * Save (create or update) a schedule.
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage schedules.', 'wp-backup-manager' ) );
		}

		check_admin_referer( 'wbm_save_schedule', 'wbm_schedule_nonce' );

		$input = isset( $_POST['schedule'] ) && is_array( $_POST['schedule'] ) ? wp_unslash( $_POST['schedule'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$input = is_array( $input ) ? $input : array();

		$frequency = isset( $input['frequency'] ) ? sanitize_key( (string) $input['frequency'] ) : 'daily';
		$frequency = in_array( $frequency, array( 'daily', 'weekly', 'monthly' ), true ) ? $frequency : 'daily';

		$time = isset( $input['time'] ) ? (string) $input['time'] : '02:00';
		if ( ! preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time ) ) {
			$time = '02:00';
		}

		$scope = isset( $input['scope'] ) && is_array( $input['scope'] ) ? array_map( 'sanitize_key', $input['scope'] ) : array();
		$scope = array_values( array_intersect( $scope, array_keys( WBM_Data::scopes() ) ) );

		if ( empty( $scope ) ) {
			WBM_Notices::add( 'error', __( 'A schedule needs at least one backup component.', 'wp-backup-manager' ) );
			wp_safe_redirect( add_query_arg( 'page', WBM_SLUG_SCHEDULES, admin_url( 'admin.php' ) ) );
			exit;
		}

		$compression = isset( $input['compression'] ) ? sanitize_key( (string) $input['compression'] ) : 'zip';
		$compression = in_array( $compression, array( 'zip', 'zstd', 'xz' ), true ) ? $compression : 'zip';

		$label = isset( $input['label'] ) ? sanitize_text_field( (string) $input['label'] ) : '';
		$label = '' !== $label ? $label : __( 'Untitled schedule', 'wp-backup-manager' );

		$record = array(
			'id'          => isset( $input['id'] ) && '' !== $input['id'] ? sanitize_key( (string) $input['id'] ) : 'sch-' . substr( md5( (string) wp_rand() ), 0, 8 ),
			'label'       => $label,
			'frequency'   => $frequency,
			'time'        => $time,
			'scope'       => $scope,
			'compression' => $compression,
			'retention'   => max( 1, min( 100, absint( $input['retention'] ?? 10 ) ) ),
			'destination' => 'remote' === sanitize_key( (string) ( $input['destination'] ?? 'local' ) ) ? 'remote' : 'local',
			'enabled'     => ! empty( $input['enabled'] ),
			'next_run'    => self::next_run_for( $frequency, $time ),
			'last_run'    => isset( $input['last_run'] ) ? absint( $input['last_run'] ) : 0,
		);

		$schedules = WBM_Data::schedules();
		$updated   = false;

		foreach ( $schedules as $index => $schedule ) {
			if ( $schedule['id'] === $record['id'] ) {
				$record['last_run']  = (int) $schedule['last_run'];
				$schedules[ $index ] = $record;
				$updated             = true;
				break;
			}
		}

		if ( ! $updated ) {
			$schedules[] = $record;
		}

		update_option( WBM_OPTION_SCHEDULES, array_values( $schedules ) );

		WBM_Cron::sync();

		WBM_Notices::add(
			'success',
			sprintf(
				/* translators: %s: schedule label. */
				__( 'Schedule "%s" saved and its WP-Cron event registered.', 'wp-backup-manager' ),
				$label
			),
			true
		);

		wp_safe_redirect( add_query_arg( 'page', WBM_SLUG_SCHEDULES, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Delete a schedule.
	 */
	public static function handle_delete(): void {
		if ( ! current_user_can( WBM_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage schedules.', 'wp-backup-manager' ) );
		}

		$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : '';

		check_admin_referer( 'wbm_delete_schedule_' . $id );

		$schedules = array_filter(
			WBM_Data::schedules(),
			static function ( array $schedule ) use ( $id ): bool {
				return $schedule['id'] !== $id;
			}
		);

		update_option( WBM_OPTION_SCHEDULES, array_values( $schedules ) );

		WBM_Cron::unschedule( $id );
		WBM_Cron::sync();

		WBM_Notices::add( 'success', __( 'Schedule deleted and its WP-Cron event removed.', 'wp-backup-manager' ), true );

		wp_safe_redirect( add_query_arg( 'page', WBM_SLUG_SCHEDULES, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Compute the next run timestamp for a frequency and time of day.
	 *
	 * @param string $frequency daily|weekly|monthly.
	 * @param string $time      HH:MM.
	 * @return int
	 */
	public static function next_run_for( string $frequency, string $time ): int {
		$map = array(
			'daily'   => 'tomorrow ' . $time,
			'weekly'  => 'next monday ' . $time,
			'monthly' => 'first day of next month ' . $time,
		);

		$expression = $map[ $frequency ] ?? $map['daily'];

		return (int) strtotime( $expression, (int) current_time( 'timestamp' ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
	}
}
