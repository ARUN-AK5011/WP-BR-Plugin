<?php
/**
 * Restore view.
 *
 * @package WP_Backup_Manager
 *
 * @var array<int,array<string,mixed>>     $backups Backup records.
 * @var array<string,array<string,string>> $scopes  Restorable components.
 * @var array<string,array<string,mixed>>  $methods Compression methods.
 */

defined( 'ABSPATH' ) || exit;

$wbm_uploaded  = isset( $_GET['uploaded'] ) ? sanitize_file_name( wp_unslash( $_GET['uploaded'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$wbm_preselect = isset( $_GET['backup'] ) ? sanitize_text_field( wp_unslash( $_GET['backup'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
?>
<div class="wrap wbm-wrap">
	<?php
	WBM_Admin::page_header(
		array(
			'title'       => __( 'Restore', 'wp-backup-manager' ),
			'description' => __( 'Validate an archive, choose which components to put back, then confirm the restore.', 'wp-backup-manager' ),
			'actions'     => array(
				array(
					'label'   => __( 'Backup History', 'wp-backup-manager' ),
					'url'     => admin_url( 'admin.php?page=' . WBM_SLUG_HISTORY ),
					'variant' => 'secondary',
					'icon'    => 'dashicons-list-view',
				),
			),
		)
	);

	WBM_Notices::render();

	WBM_Admin::phase_banner(
		__( 'A restore overwrites files and database tables with the archive contents. Validate the archive first: the manifest is read and every entry is checked against its SHA-256 record before anything is written.', 'wp-backup-manager' )
	);
	?>

	<div class="wbm-layout">
		<div class="wbm-layout__main">
			<section class="wbm-card" aria-labelledby="wbm-existing-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-existing-title"><?php esc_html_e( 'A. Restore existing backup', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Select one archive. Only completed and verified archives can be restored.', 'wp-backup-manager' ); ?></p>
					</div>
					<div class="wbm-search wbm-search--sm">
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<label class="wbm-u-sr-only" for="wbm-restore-search"><?php esc_html_e( 'Filter archives', 'wp-backup-manager' ); ?></label>
						<input type="search" id="wbm-restore-search" class="wbm-input" placeholder="<?php esc_attr_e( 'Filter archives…', 'wp-backup-manager' ); ?>" data-filter-target="wbm-restore-list">
					</div>
				</header>
				<div class="wbm-card__body wbm-card__body--flush">
					<div class="wbm-table-wrap">
						<table class="wbm-table" id="wbm-restore-list">
							<thead>
								<tr>
									<th scope="col" class="wbm-table__select"><span class="wbm-u-sr-only"><?php esc_html_e( 'Select', 'wp-backup-manager' ); ?></span></th>
									<th scope="col"><?php esc_html_e( 'Backup filename', 'wp-backup-manager' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Created', 'wp-backup-manager' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Size', 'wp-backup-manager' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Format', 'wp-backup-manager' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Integrity', 'wp-backup-manager' ); ?></th>
									<th scope="col" class="wbm-table__actions"><?php esc_html_e( 'Action', 'wp-backup-manager' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( array_slice( $backups, 0, 8 ) as $backup ) : ?>
								<?php $restorable = WBM_Data::is_restorable( $backup ); ?>
								<tr data-filter-row<?php echo $backup['id'] === $wbm_preselect ? ' class="is-selected"' : ''; ?>>
									<td class="wbm-table__select">
										<label class="wbm-radio-solo">
											<input
												type="radio"
												name="wbm_selected_archive"
												value="<?php echo esc_attr( $backup['id'] ); ?>"
												data-archive-select
												data-archive-name="<?php echo esc_attr( $backup['filename'] ); ?>"
												data-archive-size="<?php echo esc_attr( WBM_Data::format_bytes( (int) $backup['size'] ) ); ?>"
												data-archive-format="<?php echo esc_attr( WBM_Data::compression_label( (string) $backup['compression'] ) ); ?>"
												<?php checked( $backup['id'], $wbm_preselect ); ?>
												<?php disabled( ! $restorable ); ?>
												aria-label="<?php echo esc_attr( sprintf( /* translators: %s: backup filename. */ __( 'Select %s', 'wp-backup-manager' ), $backup['filename'] ) ); ?>"
											>
											<span class="wbm-u-sr-only"><?php echo esc_html( $backup['filename'] ); ?></span>
										</label>
									</td>
									<td>
										<span class="wbm-file">
											<span class="dashicons dashicons-media-archive" aria-hidden="true"></span>
											<span>
												<strong><?php echo esc_html( $backup['filename'] ); ?></strong>
												<span class="wbm-file__meta"><?php echo esc_html( $backup['id'] . ' · ' . $backup['type'] ); ?></span>
											</span>
										</span>
									</td>
									<td class="wbm-nowrap"><?php echo esc_html( WBM_Data::format_date( (int) $backup['created'] ) ); ?></td>
									<td class="wbm-nowrap"><?php echo esc_html( WBM_Data::format_bytes( (int) $backup['size'] ) ); ?></td>
									<td><span class="wbm-chip wbm-chip--mono"><?php echo esc_html( WBM_Data::compression_label( (string) $backup['compression'] ) ); ?></span></td>
									<td><?php echo wp_kses_post( WBM_Data::status_badge( (string) $backup['integrity'] ) ); ?></td>
									<td class="wbm-table__actions">
										<button
											type="button"
											class="wbm-btn wbm-btn--ghost wbm-btn--sm"
											data-wbm-restore="<?php echo esc_attr( $backup['id'] ); ?>"
											data-restore-name="<?php echo esc_attr( $backup['filename'] ); ?>"
											data-restore-date="<?php echo esc_attr( WBM_Data::format_date( (int) $backup['created'] ) ); ?>"
											data-restore-size="<?php echo esc_attr( WBM_Data::format_bytes( (int) $backup['size'] ) ); ?>"
											data-restore-format="<?php echo esc_attr( WBM_Data::compression_label( (string) $backup['compression'] ) ); ?>"
											<?php disabled( ! $restorable ); ?>
										>
											<?php echo esc_html( $restorable ? __( 'Restore', 'wp-backup-manager' ) : __( 'Unavailable', 'wp-backup-manager' ) ); ?>
										</button>
									</td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<div class="wbm-empty" data-filter-empty hidden>
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<p><?php esc_html_e( 'No archive matches that filter.', 'wp-backup-manager' ); ?></p>
					</div>
				</div>
				<footer class="wbm-card__footer">
					<span class="wbm-cell__meta"><?php esc_html_e( 'Showing the 8 most recent archives.', 'wp-backup-manager' ); ?></span>
					<a class="wbm-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_HISTORY ) ); ?>"><?php esc_html_e( 'Browse full history', 'wp-backup-manager' ); ?></a>
				</footer>
			</section>
			<section class="wbm-card" aria-labelledby="wbm-upload-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-upload-title"><?php esc_html_e( 'B. Upload backup archive', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Use an archive created by WP Backup Manager. Uploaded files are validated before anything is restored.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<form id="wbm-upload-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" data-upload-form>
						<input type="hidden" name="action" value="wbm_upload_archive">
						<?php wp_nonce_field( 'wbm_upload_archive', 'wbm_upload_nonce' ); ?>

						<div class="wbm-dropzone" data-dropzone tabindex="0" role="button" aria-describedby="wbm-dropzone-help">
							<span class="wbm-dropzone__icon dashicons dashicons-cloud-upload" aria-hidden="true"></span>
							<p class="wbm-dropzone__title"><?php esc_html_e( 'Drag and drop your archive here', 'wp-backup-manager' ); ?></p>
							<p class="wbm-dropzone__hint" id="wbm-dropzone-help">
								<?php esc_html_e( 'or', 'wp-backup-manager' ); ?>
								<label class="wbm-link" for="wbm-archive"><?php esc_html_e( 'choose a file from your computer', 'wp-backup-manager' ); ?></label>
							</p>
							<input type="file" id="wbm-archive" name="wbm_archive" class="wbm-u-sr-only" accept=".zip,.zst,.tar.zst,.tar.xz,application/zip" data-upload-input>
							<p class="wbm-dropzone__meta">
								<span class="wbm-chip wbm-chip--mono">.zip</span>
								<span class="wbm-chip wbm-chip--mono">.tar.zst</span>
								<span class="wbm-chip wbm-chip--mono">.tar.xz</span>
								<span><?php /* translators: %s: maximum upload size in a human readable unit. */ printf( esc_html__( 'Maximum upload size: %s', 'wp-backup-manager' ), esc_html( size_format( wp_max_upload_size() ) ) ); ?></span>
							</p>
						</div>

						<div class="wbm-upload" data-upload-panel <?php echo '' === $wbm_uploaded ? 'hidden' : ''; ?>>
							<div class="wbm-upload__head">
								<span class="dashicons dashicons-media-archive" aria-hidden="true"></span>
								<strong data-upload-name><?php echo esc_html( '' !== $wbm_uploaded ? $wbm_uploaded : __( 'No file selected', 'wp-backup-manager' ) ); ?></strong>
								<span class="wbm-cell__meta" data-upload-size></span>
							</div>
							<div class="wbm-progress__bar wbm-progress__bar--sm">
								<span class="wbm-progress__fill" data-upload-bar style="width:0%"></span>
							</div>
							<p class="wbm-help" data-upload-status><?php esc_html_e( 'Waiting for the upload to start.', 'wp-backup-manager' ); ?></p>
							<ol class="wbm-checks" data-upload-checks>
								<li data-check="format"><span class="dashicons dashicons-marker" aria-hidden="true"></span><?php esc_html_e( 'Archive format supported', 'wp-backup-manager' ); ?></li>
								<li data-check="size"><span class="dashicons dashicons-marker" aria-hidden="true"></span><?php esc_html_e( 'Archive size within server limits', 'wp-backup-manager' ); ?></li>
								<li data-check="manifest"><span class="dashicons dashicons-marker" aria-hidden="true"></span><?php esc_html_e( 'Manifest present and readable', 'wp-backup-manager' ); ?></li>
								<li data-check="checksum"><span class="dashicons dashicons-marker" aria-hidden="true"></span><?php esc_html_e( 'SHA-256 checksum matches the manifest', 'wp-backup-manager' ); ?></li>
							</ol>
						</div>

						<div class="wbm-actions wbm-actions--between">
							<p class="wbm-note wbm-note--muted">
								<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
								<?php esc_html_e( 'The upload is stored inside the protected backup directory under a generated name, then its manifest is read so you can restore it from the list on the left.', 'wp-backup-manager' ); ?>
							</p>
							<button type="submit" class="wbm-btn wbm-btn--secondary" data-upload-validate>
								<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
								<?php esc_html_e( 'Upload and validate', 'wp-backup-manager' ); ?>
							</button>
						</div>
					</form>
				</div>
			</section>
		</div>

		<aside class="wbm-layout__side">
			<section class="wbm-card" aria-labelledby="wbm-config-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-config-title"><?php esc_html_e( 'C. Restore configuration', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Pick the components to put back. Anything left unchecked stays untouched.', 'wp-backup-manager' ); ?></p>
					</div>
					<label class="wbm-switch wbm-switch--inline" for="wbm-restore-all">
						<input type="checkbox" id="wbm-restore-all" data-select-all="wbm-restore-scope" checked>
						<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
						<span class="wbm-switch__label"><?php esc_html_e( 'All', 'wp-backup-manager' ); ?></span>
					</label>
				</header>
				<div class="wbm-card__body">
					<div id="wbm-restore-scope" class="wbm-check-list">
						<?php foreach ( $scopes as $key => $scope ) : ?>
							<label class="wbm-check-row" for="wbm-restore-<?php echo esc_attr( $key ); ?>">
								<input type="checkbox" id="wbm-restore-<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $key ); ?>" <?php checked( 'wp-config' !== $key ); ?>>
								<span class="wbm-check-row__text">
									<strong><?php echo esc_html( $scope['label'] ); ?></strong>
									<code class="wbm-choice__path"><?php echo esc_html( $scope['path'] ); ?></code>
								</span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="wbm-note wbm-note--muted"><?php esc_html_e( 'Restoring wp-config.php replaces database credentials. Enable it only when moving the site to a new database.', 'wp-backup-manager' ); ?></p>
				</div>
			</section>
			<section class="wbm-card wbm-card--sticky" aria-labelledby="wbm-safety-title">
				<header class="wbm-card__header">
					<h2 class="wbm-card__title" id="wbm-safety-title"><?php esc_html_e( 'D. Restore safety', 'wp-backup-manager' ); ?></h2>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-callout wbm-callout--danger">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<div>
							<strong><?php esc_html_e( 'Restoring overwrites live data', 'wp-backup-manager' ); ?></strong>
							<p><?php esc_html_e( 'Files and database tables included in the archive are replaced. Content created after the backup date will be lost. Create a fresh backup before every restore.', 'wp-backup-manager' ); ?></p>
						</div>
					</div>

					<div class="wbm-selected" data-restore-selected>
						<span class="wbm-selected__label"><?php esc_html_e( 'Selected archive', 'wp-backup-manager' ); ?></span>
						<strong data-restore-selected-name><?php esc_html_e( 'None selected', 'wp-backup-manager' ); ?></strong>
						<span class="wbm-cell__meta" data-restore-selected-meta><?php esc_html_e( 'Choose an archive from the list on the left.', 'wp-backup-manager' ); ?></span>
					</div>

					<ol class="wbm-checks wbm-checks--safety" data-safety-checks>
						<li data-safety-step="archive"><span class="dashicons dashicons-marker" aria-hidden="true"></span><?php esc_html_e( 'Archive validation', 'wp-backup-manager' ); ?></li>
						<li data-safety-step="manifest"><span class="dashicons dashicons-marker" aria-hidden="true"></span><?php esc_html_e( 'Manifest verification', 'wp-backup-manager' ); ?></li>
						<li data-safety-step="checksum"><span class="dashicons dashicons-marker" aria-hidden="true"></span><?php esc_html_e( 'Checksum verification', 'wp-backup-manager' ); ?></li>
						<li data-safety-step="confirm"><span class="dashicons dashicons-marker" aria-hidden="true"></span><?php esc_html_e( 'Restore confirmation', 'wp-backup-manager' ); ?></li>
					</ol>

					<p class="wbm-note wbm-note--muted">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<?php esc_html_e( 'The archive must be validated before the site is modified. The restore then runs in the background, so closing the tab does not interrupt it.', 'wp-backup-manager' ); ?>
					</p>

					<div class="wbm-actions wbm-actions--stack">
						<button type="button" class="wbm-btn wbm-btn--secondary wbm-btn--block" data-restore-validate disabled>
							<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
							<?php esc_html_e( 'Validate selected archive', 'wp-backup-manager' ); ?>
						</button>
						<button type="button" class="wbm-btn wbm-btn--primary wbm-btn--block" data-restore-start disabled>
							<span class="dashicons dashicons-update" aria-hidden="true"></span>
							<?php esc_html_e( 'Restore selected archive', 'wp-backup-manager' ); ?>
						</button>
					</div>
				</div>
			</section>
		</aside>
	</div>
</div>

<?php
require WBM_DIR . 'admin/views/partials/error-modal.php';
