<?php
/**
 * Backup progress panel.
 *
 * Markup only: admin.js polls the job endpoints and paints this panel from the
 * server's own progress figures.
 *
 * @package WP_Backup_Manager
 *
 * @var array<int,string> $stages Processing stage labels.
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wbm-card wbm-progress" id="wbm-progress" aria-labelledby="wbm-progress-title">
	<header class="wbm-card__header">
		<div>
			<h2 class="wbm-card__title" id="wbm-progress-title">
				<?php esc_html_e( 'Backup progress', 'wp-backup-manager' ); ?>
			</h2>
			<p class="wbm-card__subtitle" data-progress-subtitle><?php esc_html_e( 'Waiting for the job to start…', 'wp-backup-manager' ); ?></p>
		</div>
		<div class="wbm-progress__head-actions">
			<span class="wbm-badge wbm-badge--info"><span class="wbm-badge__dot" aria-hidden="true"></span><span data-progress-state><?php esc_html_e( 'Running', 'wp-backup-manager' ); ?></span></span>
			<button type="button" class="wbm-btn wbm-btn--ghost wbm-btn--sm" data-progress-hide><?php esc_html_e( 'Hide panel', 'wp-backup-manager' ); ?></button>
		</div>
	</header>

	<div class="wbm-card__body">
		<div class="wbm-progress__top">
			<div class="wbm-progress__percent">
				<span data-progress-percent>0</span><span class="wbm-progress__unit">%</span>
			</div>
			<div class="wbm-progress__meta">
				<strong data-progress-stage-label><?php echo esc_html( $stages[0] ?? '' ); ?></strong>
				<span data-progress-hint class="wbm-cell__meta"><?php esc_html_e( 'Stage 1 of 7', 'wp-backup-manager' ); ?></span>
			</div>
		</div>

		<div
			class="wbm-progress__bar"
			role="progressbar"
			aria-valuemin="0"
			aria-valuemax="100"
			aria-valuenow="0"
			aria-label="<?php esc_attr_e( 'Backup progress', 'wp-backup-manager' ); ?>"
			data-progress-track
		>
			<span class="wbm-progress__fill" data-progress-bar style="width:0%"></span>
		</div>

		<div class="wbm-progress__metrics">
			<div class="wbm-metric">
				<span class="wbm-metric__label"><?php esc_html_e( 'Files processed', 'wp-backup-manager' ); ?></span>
				<strong class="wbm-metric__value" data-metric="files">0 / 0</strong>
			</div>
			<div class="wbm-metric">
				<span class="wbm-metric__label"><?php esc_html_e( 'Data processed', 'wp-backup-manager' ); ?></span>
				<strong class="wbm-metric__value" data-metric="data">0 MB</strong>
			</div>
			<div class="wbm-metric">
				<span class="wbm-metric__label"><?php esc_html_e( 'Elapsed time', 'wp-backup-manager' ); ?></span>
				<strong class="wbm-metric__value" data-metric="elapsed">00:00</strong>
			</div>
			<div class="wbm-metric">
				<span class="wbm-metric__label"><?php esc_html_e( 'Compression', 'wp-backup-manager' ); ?></span>
				<strong class="wbm-metric__value" data-metric="method">—</strong>
			</div>
		</div>

		<ol class="wbm-steps" data-progress-steps>
			<?php foreach ( $stages as $index => $stage ) : ?>
				<li class="wbm-step" data-step="<?php echo esc_attr( (string) $index ); ?>">
					<span class="wbm-step__marker" aria-hidden="true"><?php echo esc_html( (string) ( $index + 1 ) ); ?></span>
					<span class="wbm-step__label"><?php echo esc_html( $stage ); ?></span>
					<span class="wbm-step__state" data-step-state><?php esc_html_e( 'Pending', 'wp-backup-manager' ); ?></span>
				</li>
			<?php endforeach; ?>
		</ol>

		<div class="wbm-console" aria-live="polite">
			<div class="wbm-console__head">
				<span class="dashicons dashicons-editor-code" aria-hidden="true"></span>
				<?php esc_html_e( 'Run log', 'wp-backup-manager' ); ?>
			</div>
			<ol class="wbm-console__log" data-progress-log></ol>
		</div>

		<div class="wbm-callout wbm-callout--success" data-progress-result="success" hidden>
			<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
			<div>
				<strong><?php esc_html_e( 'Backup completed', 'wp-backup-manager' ); ?></strong>
				<p><?php esc_html_e( 'All seven stages finished. The archive, its manifest and its checksums are stored on disk and listed in the backup history.', 'wp-backup-manager' ); ?></p>
			</div>
		</div>

		<div class="wbm-callout wbm-callout--danger" data-progress-result="failed" hidden>
			<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
			<div>
				<strong><?php esc_html_e( 'Backup failed', 'wp-backup-manager' ); ?></strong>
				<p><?php esc_html_e( 'The run stopped at the failing stage. Partial files were removed; the reason is written to the history entry.', 'wp-backup-manager' ); ?></p>
			</div>
		</div>

		<div class="wbm-progress__footer">
			<button type="button" class="wbm-btn wbm-btn--secondary" data-progress-hide><?php esc_html_e( 'Back to configuration', 'wp-backup-manager' ); ?></button>
			<button type="button" class="wbm-btn wbm-btn--ghost" data-progress-fail><?php esc_html_e( 'Cancel run', 'wp-backup-manager' ); ?></button>
			<a class="wbm-btn wbm-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_HISTORY ) ); ?>"><?php esc_html_e( 'Open backup history', 'wp-backup-manager' ); ?></a>
		</div>
	</div>
</section>
