<?php
/**
 * Dashboard view.
 *
 * @package WP_Backup_Manager
 *
 * @var array<string,mixed>            $stats     Dashboard statistics.
 * @var array<int,array<string,mixed>> $recent    Recent backup records.
 * @var array<int,array<string,mixed>> $schedules Schedule records.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap wbm-wrap">
	<?php
	WBM_Admin::page_header(
		array(
			'title'       => __( 'Backup dashboard', 'wp-backup-manager' ),
			'description' => __( 'A single view of every archive, its storage footprint and the next scheduled run.', 'wp-backup-manager' ),
			'actions'     => array(
				array(
					'label'   => __( 'Create New Backup', 'wp-backup-manager' ),
					'url'     => admin_url( 'admin.php?page=' . WBM_SLUG_CREATE ),
					'variant' => 'primary',
					'icon'    => 'dashicons-database-add',
				),
				array(
					'label'   => __( 'Restore Backup', 'wp-backup-manager' ),
					'url'     => admin_url( 'admin.php?page=' . WBM_SLUG_RESTORE ),
					'variant' => 'secondary',
					'icon'    => 'dashicons-update',
				),
			),
		)
	);

	WBM_Notices::render();
	?>

	<div class="wbm-stats">
		<div class="wbm-stat">
			<div class="wbm-stat__head">
				<span class="wbm-stat__label"><?php esc_html_e( 'Total Backups', 'wp-backup-manager' ); ?></span>
				<span class="wbm-stat__icon dashicons dashicons-backup" aria-hidden="true"></span>
			</div>
			<div class="wbm-stat__value"><?php echo esc_html( number_format_i18n( (int) $stats['total'] ) ); ?></div>
			<div class="wbm-stat__meta">
				<span class="wbm-stat__hint"><?php /* translators: %s: number of stored archives. */ printf( esc_html__( '%s archives stored', 'wp-backup-manager' ), esc_html( number_format_i18n( (int) $stats['archives'] ) ) ); ?></span>
			</div>
		</div>

		<div class="wbm-stat">
			<div class="wbm-stat__head">
				<span class="wbm-stat__label"><?php esc_html_e( 'Total Storage Used', 'wp-backup-manager' ); ?></span>
				<span class="wbm-stat__icon dashicons dashicons-database" aria-hidden="true"></span>
			</div>
			<div class="wbm-stat__value"><?php echo esc_html( WBM_Data::format_bytes( (int) $stats['used'] ) ); ?></div>
			<div class="wbm-stat__meta">
				<span class="wbm-stat__hint"><?php /* translators: %s: percentage of the demo storage quota in use. */ printf( esc_html__( '%s%% of the demo quota', 'wp-backup-manager' ), esc_html( (string) $stats['percent'] ) ); ?></span>
			</div>
		</div>

		<div class="wbm-stat">
			<div class="wbm-stat__head">
				<span class="wbm-stat__label"><?php esc_html_e( 'Last Backup Date', 'wp-backup-manager' ); ?></span>
				<span class="wbm-stat__icon dashicons dashicons-clock" aria-hidden="true"></span>
			</div>
			<div class="wbm-stat__value wbm-stat__value--sm"><?php echo esc_html( WBM_Data::time_ago( (int) $stats['last'] ) ); ?></div>
			<div class="wbm-stat__meta">
				<span class="wbm-stat__hint"><?php echo esc_html( WBM_Data::format_date( (int) $stats['last'] ) ); ?></span>
			</div>
		</div>

		<div class="wbm-stat">
			<div class="wbm-stat__head">
				<span class="wbm-stat__label"><?php esc_html_e( 'Scheduled Backups', 'wp-backup-manager' ); ?></span>
				<span class="wbm-stat__icon dashicons dashicons-calendar-alt" aria-hidden="true"></span>
			</div>
			<div class="wbm-stat__value"><?php echo esc_html( number_format_i18n( (int) $stats['scheduled'] ) ); ?></div>
			<div class="wbm-stat__meta">
				<?php
				$active = 0;
				foreach ( $schedules as $schedule ) {
					if ( ! empty( $schedule['enabled'] ) ) {
						++$active;
					}
				}
				?>
				<span class="wbm-stat__hint"><?php /* translators: %s: number of schedules that are switched on. */ printf( esc_html__( '%s active schedules', 'wp-backup-manager' ), esc_html( number_format_i18n( $active ) ) ); ?></span>
			</div>
		</div>
	</div>

	<div class="wbm-quick-actions">
		<span class="wbm-quick-actions__label"><?php esc_html_e( 'Quick actions', 'wp-backup-manager' ); ?></span>
		<a class="wbm-btn wbm-btn--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_CREATE ) ); ?>">
			<span class="dashicons dashicons-database-add" aria-hidden="true"></span>
			<?php esc_html_e( 'Create New Backup', 'wp-backup-manager' ); ?>
		</a>
		<a class="wbm-btn wbm-btn--secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_RESTORE ) ); ?>">
			<span class="dashicons dashicons-update" aria-hidden="true"></span>
			<?php esc_html_e( 'Restore Backup', 'wp-backup-manager' ); ?>
		</a>
		<a class="wbm-btn wbm-btn--secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_SCHEDULES ) ); ?>">
			<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
			<?php esc_html_e( 'Configure Schedule', 'wp-backup-manager' ); ?>
		</a>
	</div>

	<div class="wbm-grid wbm-grid--sidebar">
		<section class="wbm-card" aria-labelledby="wbm-recent-title">
			<header class="wbm-card__header">
				<div>
					<h2 class="wbm-card__title" id="wbm-recent-title"><?php esc_html_e( 'Recent backup activity', 'wp-backup-manager' ); ?></h2>
					<p class="wbm-card__subtitle"><?php esc_html_e( 'Latest archives across manual, scheduled and pre-update runs.', 'wp-backup-manager' ); ?></p>
				</div>
				<a class="wbm-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_HISTORY ) ); ?>"><?php esc_html_e( 'View all', 'wp-backup-manager' ); ?></a>
			</header>

			<div class="wbm-table-wrap">
				<table class="wbm-table" id="wbm-recent-table" data-per-page="4">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Backup Name', 'wp-backup-manager' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Date', 'wp-backup-manager' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Size', 'wp-backup-manager' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Compression', 'wp-backup-manager' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'wp-backup-manager' ); ?></th>
							<th scope="col" class="wbm-table__actions"><?php esc_html_e( 'Actions', 'wp-backup-manager' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $recent as $backup ) : ?>
						<tr data-page-item>
							<td>
								<span class="wbm-file">
									<span class="dashicons <?php echo esc_attr( 'zip' === $backup['compression'] ? 'dashicons-media-default' : 'dashicons-media-archive' ); ?>" aria-hidden="true"></span>
									<span>
										<strong><?php echo esc_html( $backup['filename'] ); ?></strong>
										<span class="wbm-file__meta"><?php echo esc_html( $backup['id'] . ' · ' . $backup['type'] ); ?></span>
									</span>
								</span>
							</td>
							<td>
								<span class="wbm-nowrap"><?php echo esc_html( WBM_Data::format_date( (int) $backup['created'] ) ); ?></span>
								<span class="wbm-cell__meta"><?php echo esc_html( WBM_Data::time_ago( (int) $backup['created'] ) ); ?></span>
							</td>
							<td class="wbm-nowrap"><?php echo esc_html( 'failed' === $backup['status'] ? '—' : WBM_Data::format_bytes( (int) $backup['size'] ) ); ?></td>
							<td><span class="wbm-chip wbm-chip--mono"><?php echo esc_html( WBM_Data::compression_label( (string) $backup['compression'] ) ); ?></span></td>
							<td><?php echo wp_kses_post( WBM_Data::status_badge( (string) $backup['status'] ) ); ?></td>
							<td class="wbm-table__actions">
								<?php if ( 'failed' === $backup['status'] ) : ?>
									<button type="button" class="wbm-btn wbm-btn--ghost wbm-btn--sm" data-wbm-detail="<?php echo esc_attr( $backup['id'] ); ?>" data-wbm-filename="<?php echo esc_attr( $backup['filename'] ); ?>" data-wbm-date="<?php echo esc_attr( WBM_Data::format_date( (int) $backup['created'] ) ); ?>" data-wbm-error="<?php echo esc_attr( $backup['error'] ); ?>"><?php esc_html_e( 'View Error', 'wp-backup-manager' ); ?></button>
								<?php else : ?>
									<a class="wbm-btn wbm-btn--ghost wbm-btn--sm" href="
									<?php
									echo esc_url(
										wp_nonce_url(
											add_query_arg(
												array(
													'action' => 'wbm_download_backup',
													'backup' => rawurlencode( (string) $backup['id'] ),
												),
												admin_url( 'admin-post.php' )
											),
											'wbm_download_backup'
										)
									);
									?>
																						"><?php esc_html_e( 'Download', 'wp-backup-manager' ); ?></a>
									<a class="wbm-btn wbm-btn--ghost wbm-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_RESTORE . '&backup=' . rawurlencode( (string) $backup['id'] ) ) ); ?>"><?php esc_html_e( 'Restore', 'wp-backup-manager' ); ?></a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<footer class="wbm-table-footer" data-pager-for="wbm-recent-table">
				<span class="wbm-table-footer__info" data-pager-info></span>
				<span class="wbm-pager" data-pager-buttons></span>
			</footer>
		</section>

		<aside class="wbm-stack">
			<section class="wbm-card" aria-labelledby="wbm-storage-title">
				<header class="wbm-card__header">
					<h2 class="wbm-card__title" id="wbm-storage-title"><?php esc_html_e( 'Storage overview', 'wp-backup-manager' ); ?></h2>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-meter" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: percentage. */ __( 'Storage usage: %s percent', 'wp-backup-manager' ), (string) $stats['percent'] ) ); ?>">
						<span class="wbm-meter__fill" style="width:<?php echo esc_attr( (string) $stats['percent'] ); ?>%"></span>
					</div>
					<ul class="wbm-kv">
						<li><span><?php esc_html_e( 'Used', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( WBM_Data::format_bytes( (int) $stats['used'] ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Available', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( WBM_Data::format_bytes( (int) $stats['available'] ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Quota', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( WBM_Data::format_bytes( (int) $stats['quota'] ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Stored archives', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( number_format_i18n( (int) $stats['archives'] ) ); ?></strong></li>
					</ul>
					<p class="wbm-note"><?php esc_html_e( 'The quota is set on the Settings screen; the figure below it is the free space the server reports for the backup directory.', 'wp-backup-manager' ); ?></p>
				</div>
			</section>

			<section class="wbm-card" aria-labelledby="wbm-next-title">
				<header class="wbm-card__header">
					<h2 class="wbm-card__title" id="wbm-next-title"><?php esc_html_e( 'Next scheduled runs', 'wp-backup-manager' ); ?></h2>
				</header>
				<div class="wbm-card__body">
					<ul class="wbm-timeline">
						<?php foreach ( $schedules as $schedule ) : ?>
							<li class="wbm-timeline__item">
								<span class="wbm-timeline__dot <?php echo esc_attr( ! empty( $schedule['enabled'] ) ? 'is-active' : 'is-paused' ); ?>" aria-hidden="true"></span>
								<div>
									<strong><?php echo esc_html( $schedule['label'] ); ?></strong>
									<span class="wbm-cell__meta">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: frequency, 2: scheduled time. */
												__( '%1$s at %2$s', 'wp-backup-manager' ),
												ucfirst( (string) $schedule['frequency'] ),
												(string) $schedule['time']
											)
										);
										?>
										· <?php echo esc_html( ! empty( $schedule['enabled'] ) ? WBM_Data::time_ago( (int) $schedule['next_run'] ) : __( 'paused', 'wp-backup-manager' ) ); ?>
									</span>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
					<a class="wbm-btn wbm-btn--secondary wbm-btn--block" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_SCHEDULES ) ); ?>"><?php esc_html_e( 'Manage schedules', 'wp-backup-manager' ); ?></a>
				</div>
			</section>
		</aside>
	</div>

	<?php
	WBM_Admin::phase_banner(
		__( 'Every figure on this screen is read from the backup registry and the archives on disk. Start a backup to populate it.', 'wp-backup-manager' )
	);
	?>
</div>

<?php
require WBM_DIR . 'admin/views/partials/error-modal.php';
