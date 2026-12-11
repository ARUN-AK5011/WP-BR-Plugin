<?php
/**
 * Scheduled Backups view.
 *
 * @package WP_Backup_Manager
 *
 * @var array<int,array<string,mixed>>     $schedules Schedule records.
 * @var array<string,array<string,string>> $scopes    Backup components.
 * @var array<string,array<string,mixed>>  $methods   Compression methods.
 * @var array<string,mixed>|null           $editing   Schedule being edited, if any.
 */

defined( 'ABSPATH' ) || exit;

$wbm_is_edit = null !== $editing;
$wbm_form    = $wbm_is_edit ? $editing : array(
	'id'          => '',
	'label'       => '',
	'frequency'   => 'daily',
	'time'        => '02:00',
	'scope'       => array( 'database', 'uploads', 'themes', 'plugins' ),
	'compression' => 'zip',
	'retention'   => 10,
	'destination' => 'local',
	'enabled'     => true,
	'next_run'    => 0,
);

// Cloud copies are only offered when a bucket is configured.
$wbm_cloud = ! empty( WBM_Settings_Repository::get( 'storage', 'remote_enabled', false ) ) ? WBM_S3::from_configuration() : null;
?>
<div class="wrap wbm-wrap">
	<?php
	WBM_Admin::page_header(
		array(
			'title'       => __( 'Scheduled backups', 'wp-backup-manager' ),
			'description' => __( 'Automate archives with WP-Cron, choose a retention window and review every schedule.', 'wp-backup-manager' ),
			'actions'     => array(
				array(
					'label'   => __( 'Create Backup Now', 'wp-backup-manager' ),
					'url'     => admin_url( 'admin.php?page=' . WBM_SLUG_CREATE ),
					'variant' => 'primary',
					'icon'    => 'dashicons-database-add',
				),
			),
		)
	);

	WBM_Notices::render();

	WBM_Admin::phase_banner(
		__( 'Saving a schedule registers a WP-Cron event at the time you choose. WP-Cron runs on page loads, so low-traffic sites should also point a real cron job at wp-cron.php.', 'wp-backup-manager' )
	);
	?>

	<div class="wbm-layout">
		<div class="wbm-layout__main">
			<section class="wbm-card" aria-labelledby="wbm-schedule-form-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-schedule-form-title">
							<?php echo esc_html( $wbm_is_edit ? __( 'Edit schedule', 'wp-backup-manager' ) : __( 'New schedule', 'wp-backup-manager' ) ); ?>
						</h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Frequency, time, scope and retention are stored per schedule.', 'wp-backup-manager' ); ?></p>
					</div>
					<?php if ( $wbm_is_edit ) : ?>
						<a class="wbm-btn wbm-btn--ghost wbm-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_SCHEDULES ) ); ?>"><?php esc_html_e( 'Cancel edit', 'wp-backup-manager' ); ?></a>
					<?php endif; ?>
				</header>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wbm-card__body">
					<input type="hidden" name="action" value="wbm_save_schedule">
					<input type="hidden" name="schedule[id]" value="<?php echo esc_attr( (string) $wbm_form['id'] ); ?>">
					<?php wp_nonce_field( 'wbm_save_schedule', 'wbm_schedule_nonce' ); ?>

					<div class="wbm-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Enable scheduled backups', 'wp-backup-manager' ); ?></strong>
							<p class="wbm-help"><?php esc_html_e( 'When disabled the schedule is kept but no run is triggered.', 'wp-backup-manager' ); ?></p>
						</div>
						<label class="wbm-switch" for="wbm-schedule-enabled">
							<input type="checkbox" id="wbm-schedule-enabled" name="schedule[enabled]" value="1" <?php checked( ! empty( $wbm_form['enabled'] ) ); ?>>
							<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
							<span class="wbm-u-sr-only"><?php esc_html_e( 'Enable scheduled backups', 'wp-backup-manager' ); ?></span>
						</label>
					</div>

					<div class="wbm-field">
						<label class="wbm-label" for="wbm-schedule-label"><?php esc_html_e( 'Schedule name', 'wp-backup-manager' ); ?></label>
						<input type="text" class="wbm-input" id="wbm-schedule-label" name="schedule[label]" value="<?php echo esc_attr( (string) $wbm_form['label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Nightly full backup', 'wp-backup-manager' ); ?>">
					</div>

					<fieldset class="wbm-field">
						<legend class="wbm-label"><?php esc_html_e( 'Backup frequency', 'wp-backup-manager' ); ?></legend>
						<div class="wbm-segmented" role="radiogroup" aria-label="<?php esc_attr_e( 'Backup frequency', 'wp-backup-manager' ); ?>">
							<?php
							foreach ( array(
								'daily'   => __( 'Daily', 'wp-backup-manager' ),
								'weekly'  => __( 'Weekly', 'wp-backup-manager' ),
								'monthly' => __( 'Monthly', 'wp-backup-manager' ),
							) as $value => $label ) :
								?>
								<label class="wbm-segmented__item">
									<input type="radio" name="schedule[frequency]" value="<?php echo esc_attr( $value ); ?>" <?php checked( (string) $wbm_form['frequency'], $value ); ?>>
									<span><?php echo esc_html( $label ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>

					<div class="wbm-field-grid">
						<div class="wbm-field">
							<label class="wbm-label" for="wbm-schedule-time"><?php esc_html_e( 'Backup time', 'wp-backup-manager' ); ?></label>
							<input type="time" class="wbm-input" id="wbm-schedule-time" name="schedule[time]" value="<?php echo esc_attr( (string) $wbm_form['time'] ); ?>" required>
							<p class="wbm-help"><?php echo esc_html( sprintf( /* translators: %s: timezone string. */ __( 'Site timezone: %s', 'wp-backup-manager' ), wp_timezone_string() ) ); ?></p>
						</div>
						<div class="wbm-field">
							<label class="wbm-label" for="wbm-schedule-compression"><?php esc_html_e( 'Compression method', 'wp-backup-manager' ); ?></label>
							<select class="wbm-select" id="wbm-schedule-compression" name="schedule[compression]">
								<?php foreach ( $methods as $key => $method ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( (string) $wbm_form['compression'], $key ); ?>>
										<?php echo esc_html( $method['label'] . ( $method['available'] ? '' : ' — ' . __( 'unavailable', 'wp-backup-manager' ) ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="wbm-field">
							<label class="wbm-label" for="wbm-schedule-destination"><?php esc_html_e( 'Destination', 'wp-backup-manager' ); ?></label>
							<select class="wbm-select" id="wbm-schedule-destination" name="schedule[destination]" <?php disabled( null === $wbm_cloud ); ?>>
								<option value="local" <?php selected( 'local', (string) ( $wbm_form['destination'] ?? 'local' ) ); ?>><?php esc_html_e( 'Local only', 'wp-backup-manager' ); ?></option>
								<option value="remote" <?php selected( 'remote', (string) ( $wbm_form['destination'] ?? 'local' ) ); ?>><?php esc_html_e( 'Local + cloud copy', 'wp-backup-manager' ); ?></option>
							</select>
							<p class="wbm-help">
								<?php
								echo null !== $wbm_cloud
									? esc_html( sprintf( /* translators: %s: bucket name. */ __( 'Bucket: %s', 'wp-backup-manager' ), (string) $wbm_cloud->describe()['bucket'] ) )
									: esc_html__( 'Configure a bucket under Settings → Storage to enable cloud copies.', 'wp-backup-manager' );
								?>
							</p>
						</div>
					</div>

					<fieldset class="wbm-field">
						<legend class="wbm-label"><?php esc_html_e( 'Backup scope', 'wp-backup-manager' ); ?></legend>
						<div class="wbm-check-grid">
							<?php foreach ( $scopes as $key => $scope ) : ?>
								<label class="wbm-check-row wbm-check-row--compact" for="wbm-sched-scope-<?php echo esc_attr( $key ); ?>">
									<input type="checkbox" id="wbm-sched-scope-<?php echo esc_attr( $key ); ?>" name="schedule[scope][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $wbm_form['scope'], true ) ); ?>>
									<span class="wbm-check-row__text"><strong><?php echo esc_html( $scope['label'] ); ?></strong></span>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>

					<div class="wbm-field wbm-field--retention">
						<label class="wbm-label" for="wbm-schedule-retention"><?php esc_html_e( 'Retention policy', 'wp-backup-manager' ); ?></label>
						<div class="wbm-input-group">
							<span class="wbm-input-group__prefix"><?php esc_html_e( 'Keep the last', 'wp-backup-manager' ); ?></span>
							<input type="number" class="wbm-input wbm-input--num" id="wbm-schedule-retention" name="schedule[retention]" min="1" max="100" step="1" value="<?php echo esc_attr( (string) (int) $wbm_form['retention'] ); ?>">
							<span class="wbm-input-group__suffix"><?php esc_html_e( 'backups', 'wp-backup-manager' ); ?></span>
						</div>
						<p class="wbm-help"><?php esc_html_e( 'Archives beyond this count are deleted after a successful run.', 'wp-backup-manager' ); ?></p>
					</div>

					<div class="wbm-next-run">
						<span class="dashicons dashicons-clock" aria-hidden="true"></span>
						<div>
							<strong><?php esc_html_e( 'Next scheduled backup', 'wp-backup-manager' ); ?></strong>
							<span data-next-run>
								<?php
								echo esc_html(
									! empty( $wbm_form['next_run'] )
										? WBM_Data::format_date( (int) $wbm_form['next_run'] )
										: __( 'Calculated when the schedule is saved', 'wp-backup-manager' )
								);
								?>
							</span>
						</div>
					</div>

					<div class="wbm-actions">
						<button type="submit" class="wbm-btn wbm-btn--primary">
							<span class="dashicons dashicons-saved" aria-hidden="true"></span>
							<?php esc_html_e( 'Save Schedule', 'wp-backup-manager' ); ?>
						</button>
						<a class="wbm-btn wbm-btn--secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_SCHEDULES ) ); ?>"><?php esc_html_e( 'Discard', 'wp-backup-manager' ); ?></a>
					</div>
				</form>
			</section>
			<section class="wbm-card" aria-labelledby="wbm-schedule-list-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-schedule-list-title"><?php esc_html_e( 'Existing schedules', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php echo esc_html( sprintf( /* translators: %s: number of schedules. */ _n( '%s schedule configured', '%s schedules configured', count( $schedules ), 'wp-backup-manager' ), number_format_i18n( count( $schedules ) ) ) ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body wbm-card__body--flush">
					<?php if ( empty( $schedules ) ) : ?>
						<div class="wbm-empty">
							<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
							<p><strong><?php esc_html_e( 'No schedules yet', 'wp-backup-manager' ); ?></strong></p>
							<p class="wbm-cell__meta"><?php esc_html_e( 'Create your first schedule with the form on this page. Until then all backups stay manual.', 'wp-backup-manager' ); ?></p>
						</div>
					<?php else : ?>
						<div class="wbm-table-wrap">
							<table class="wbm-table">
								<thead>
									<tr>
										<th scope="col"><?php esc_html_e( 'Schedule', 'wp-backup-manager' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Frequency', 'wp-backup-manager' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Scope', 'wp-backup-manager' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Compression', 'wp-backup-manager' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Retention', 'wp-backup-manager' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Next run', 'wp-backup-manager' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Status', 'wp-backup-manager' ); ?></th>
										<th scope="col" class="wbm-table__actions"><?php esc_html_e( 'Actions', 'wp-backup-manager' ); ?></th>
									</tr>
								</thead>
								<tbody>
								<?php foreach ( $schedules as $schedule ) : ?>
									<?php
									$labels   = array_map(
										static fn( $key ) => $scopes[ $key ]['label'] ?? $key,
										array_filter( (array) $schedule['scope'], static fn( $key ) => isset( $scopes[ $key ] ) )
									);
									$edit_url = add_query_arg(
										array(
											'page' => WBM_SLUG_SCHEDULES,
											'edit' => rawurlencode( (string) $schedule['id'] ),
										),
										admin_url( 'admin.php' )
									);
									$del_url  = wp_nonce_url(
										add_query_arg(
											array(
												'action' => 'wbm_delete_schedule',
												'id'     => rawurlencode( (string) $schedule['id'] ),
											),
											admin_url( 'admin-post.php' )
										),
										'wbm_delete_schedule_' . $schedule['id']
									);
									?>
									<tr>
										<td>
											<strong><?php echo esc_html( (string) $schedule['label'] ); ?></strong>
											<span class="wbm-cell__meta"><?php echo esc_html( 'sch-' === substr( (string) $schedule['id'], 0, 4 ) ? (string) $schedule['id'] : '' ); ?></span>
										</td>
										<td><span class="wbm-nowrap"><?php echo esc_html( ucfirst( (string) $schedule['frequency'] ) . ' · ' . (string) $schedule['time'] ); ?></span></td>
										<td><span class="wbm-clamp" title="<?php echo esc_attr( implode( ', ', $labels ) ); ?>"><?php echo esc_html( sprintf( /* translators: %s: number of components. */ _n( '%s component', '%s components', count( $labels ), 'wp-backup-manager' ), number_format_i18n( count( $labels ) ) ) ); ?></span></td>
										<td><span class="wbm-chip wbm-chip--mono"><?php echo esc_html( WBM_Data::compression_label( (string) $schedule['compression'] ) ); ?></span></td>
										<td class="wbm-nowrap"><?php echo esc_html( sprintf( /* translators: %s: number of archives. */ _n( '%s backup', '%s backups', (int) $schedule['retention'], 'wp-backup-manager' ), number_format_i18n( (int) $schedule['retention'] ) ) ); ?></td>
										<td>
											<span class="wbm-nowrap"><?php echo esc_html( WBM_Data::format_date( (int) $schedule['next_run'] ) ); ?></span>
											<span class="wbm-cell__meta"><?php echo esc_html( WBM_Data::time_ago( (int) $schedule['next_run'] ) ); ?></span>
										</td>
										<td><?php echo wp_kses_post( WBM_Data::status_badge( ! empty( $schedule['enabled'] ) ? 'enabled' : 'disabled' ) ); ?></td>
										<td class="wbm-table__actions">
											<a class="wbm-btn wbm-btn--ghost wbm-btn--sm" href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'wp-backup-manager' ); ?></a>
											<a
												class="wbm-btn wbm-btn--ghost wbm-btn--sm wbm-btn--danger-text"
												href="<?php echo esc_url( $del_url ); ?>"
												data-wbm-confirm-link
												data-confirm-title="<?php esc_attr_e( 'Delete schedule', 'wp-backup-manager' ); ?>"
												data-confirm-text="<?php echo esc_attr( sprintf( /* translators: %s: schedule label. */ __( 'Delete “%s”? No further backups will run from this schedule.', 'wp-backup-manager' ), (string) $schedule['label'] ) ); ?>"
												data-confirm-cta="<?php esc_attr_e( 'Delete schedule', 'wp-backup-manager' ); ?>"
											>
												<?php esc_html_e( 'Delete', 'wp-backup-manager' ); ?>
											</a>
										</td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					<?php endif; ?>
				</div>
			</section>
		</div>

		<aside class="wbm-layout__side">
			<section class="wbm-card" aria-labelledby="wbm-cron-title">
				<header class="wbm-card__header">
					<h2 class="wbm-card__title" id="wbm-cron-title"><?php esc_html_e( 'How scheduling runs', 'wp-backup-manager' ); ?></h2>
				</header>
				<div class="wbm-card__body">
					<ol class="wbm-steps-list">
						<li><?php esc_html_e( 'Schedules are stored per site with their own frequency, scope and retention window.', 'wp-backup-manager' ); ?></li>
						<li><?php esc_html_e( 'A single WP-Cron event (wbm_run_scheduled_backup) picks up every due schedule when the site receives traffic.', 'wp-backup-manager' ); ?></li>
						<li><?php esc_html_e( 'After a successful run the retention rule removes archives beyond the configured count.', 'wp-backup-manager' ); ?></li>
					</ol>

					<h3 class="wbm-subtitle"><?php esc_html_e( 'Replace WP-Cron with a real cron job', 'wp-backup-manager' ); ?></h3>
					<p class="wbm-help">
						<?php esc_html_e( 'WP-Cron only fires on page loads. On low-traffic sites add a system cron entry every five minutes and disable the built-in trigger with the WP_DISABLE_CRON constant.', 'wp-backup-manager' ); ?>
					</p>
					<pre class="wbm-code" tabindex="0"><code><?php echo esc_html( '*/5 * * * * wget -q -O - ' . site_url( 'wp-cron.php?doing_wp_cron' ) . ' >/dev/null 2>&1' ); ?></code></pre>
					<pre class="wbm-code" tabindex="0"><code><?php echo esc_html( "define( 'DISABLE_WP_CRON', true );" ); ?></code></pre>

					<div class="wbm-callout wbm-callout--info">
						<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
						<div>
							<strong><?php esc_html_e( 'Security note', 'wp-backup-manager' ); ?></strong>
							<p><?php esc_html_e( 'Backup directories must never be reachable over HTTP. Phase 2 writes .htaccess and index.php guards into the archive directory.', 'wp-backup-manager' ); ?></p>
						</div>
					</div>
				</div>
			</section>
		</aside>
	</div>
</div>

<?php
require WBM_DIR . 'admin/views/partials/error-modal.php';
