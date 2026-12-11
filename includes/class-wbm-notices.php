<?php
/**
 * Flash notices for admin-post redirects.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores one-shot admin notices per user and renders them on the next page.
 */
class WBM_Notices {

	/**
	 * Option prefix for the per-user flash.
	 */
	const PREFIX = 'wbm_flash_';

	/**
	 * Queue a notice.
	 *
	 * @param string $type    One of success, error, warning, info.
	 * @param string $message Plain text message.
	 * @param bool   $detailed Unused; kept so existing callers stay valid.
	 */
	public static function add( string $type, string $message, bool $detailed = false ): void {
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return;
		}

		$notices   = get_transient( self::PREFIX . $user_id );
		$notices   = is_array( $notices ) ? $notices : array();
		$notices[] = array(
			'type'     => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info',
			'message'  => $message,
			'detailed' => $detailed,
		);

		set_transient( self::PREFIX . $user_id, $notices, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Fetch and clear queued notices.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function take(): array {
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return array();
		}

		$notices = get_transient( self::PREFIX . $user_id );

		if ( ! is_array( $notices ) || empty( $notices ) ) {
			return array();
		}

		delete_transient( self::PREFIX . $user_id );

		return $notices;
	}

	/**
	 * Print queued notices as WordPress admin notices.
	 */
	public static function render(): void {
		foreach ( self::take() as $notice ) {
			$type = (string) $notice['type'];
			$tag  = in_array( $type, array( 'success', 'error', 'warning' ), true ) ? 'notice-' . $type : 'notice-info';

			printf(
				'<div class="notice %1$s wbm-notice is-dismissible"><p>%2$s</p></div>',
				esc_attr( $tag ),
				esc_html( (string) $notice['message'] )
			);
		}
	}
}
