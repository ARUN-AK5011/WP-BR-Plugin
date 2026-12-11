<?php
/**
 * Shared modal shell used for confirmations, confirmations of destructive
 * actions and read-only detail views. Content is injected by admin.js.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wbm-modal" id="wbm-modal" role="dialog" aria-modal="true" aria-labelledby="wbm-modal-title" hidden>
	<div class="wbm-modal__backdrop" data-wbm-close></div>
	<div class="wbm-modal__panel" role="document">
		<header class="wbm-modal__header">
			<div class="wbm-modal__heading">
				<span class="wbm-modal__icon dashicons dashicons-warning" data-modal-icon aria-hidden="true"></span>
				<h2 class="wbm-modal__title" id="wbm-modal-title" data-modal-title></h2>
			</div>
			<button type="button" class="wbm-modal__close" data-wbm-close aria-label="<?php esc_attr_e( 'Close dialog', 'wp-backup-manager' ); ?>">
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
			</button>
		</header>
		<div class="wbm-modal__body" data-modal-body></div>
		<footer class="wbm-modal__footer" data-modal-footer></footer>
	</div>
</div>
