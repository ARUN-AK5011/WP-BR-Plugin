<?php
/**
 * Create Backup view.
 *
 * @package WP_Backup_Manager
 *
 * @var array<string,array<string,string>> $scopes     Available backup components.
 * @var array<string,array<string,mixed>>  $methods    Compression methods with runtime availability.
 * @var array<int,string>                  $exclusions Default exclusion patterns.
 * @var array<int,string>                  $stages     Processing stage labels.
 * @var array<string,mixed>                $settings   Stored settings.
 * @var array<int,string>                  $selected   Default scope from settings.
 * @var string                             $default_m  Default compression method.
 */

defined( 'ABSPATH' ) || exit;

$wbm_zip_ok  = ! empty( $methods['zip']['available'] );
$wbm_high    = WBM_Archive::capabilities()['high'];
$wbm_high_ok = '' !== $wbm_high;

// The cloud choice is only offered when a destination is fully configured.
$wbm_client       = ! empty( $settings['storage']['remote_enabled'] ) ? WBM_S3::from_configuration() : null;
$wbm_remote       = null !== $wbm_client ? $wbm_client->describe() : null;
$wbm_remote_label = null !== $wbm_remote
	? sprintf( /* translators: %s: bucket name. */ __( 'Connected: %s', 'wp-backup-manager' ), (string) $wbm_remote['bucket'] )
	: '';

if ( $wbm_high_ok && isset( $methods[ $wbm_high ] ) && $methods[ $wbm_high ]['available'] ) {
	$default_m = $wbm_high;
} elseif ( ! $wbm_zip_ok && $wbm_high_ok ) {
	$default_m = $wbm_high;
}
?>
<div class="wrap wbm-wrap">
	<?php
	WBM_Admin::page_header(
		array(
			'title'       => __( 'Create backup', 'wp-backup-manager' ),
			'description' => __( 'Choose what to archive, what to skip and how the archive is compressed.', 'wp-backup-manager' ),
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
		__( 'Starting a backup writes a real archive into wp-content/uploads/backups. Keep the tab open while the run advances; the worker also continues through WP-Cron if you navigate away.', 'wp-backup-manager' )
	);
	?>

	<form id="wbm-backup-form" class="wbm-layout" novalidate>
		<?php wp_nonce_field( 'wbm_start_backup', 'wbm_backup_nonce' ); ?>

		<div class="wbm-layout__main">
			<section class="wbm-card" aria-labelledby="wbm-scope-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-scope-title"><?php esc_html_e( 'A. Backup scope', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Select the components to include. Each component is archived independently so restores stay granular.', 'wp-backup-manager' ); ?></p>
					</div>
					<label class="wbm-switch wbm-switch--inline" for="wbm-scope-all">
						<input type="checkbox" id="wbm-scope-all" data-select-all="wbm-scope" <?php checked( count( $selected ) === count( $scopes ) ); ?>>
						<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
						<span class="wbm-switch__label"><?php esc_html_e( 'Select all', 'wp-backup-manager' ); ?></span>
					</label>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-choice-grid" id="wbm-scope">
						<?php foreach ( $scopes as $key => $scope ) : ?>
							<?php $is_checked = in_array( $key, $selected, true ); ?>
							<label class="wbm-choice" for="wbm-scope-<?php echo esc_attr( $key ); ?>">
								<input
									type="checkbox"
									class="wbm-scope-input"
									id="wbm-scope-<?php echo esc_attr( $key ); ?>"
									name="scope[]"
									value="<?php echo esc_attr( $key ); ?>"
									data-label="<?php echo esc_attr( $scope['label'] ); ?>"
									<?php checked( $is_checked ); ?>
								>
								<span class="wbm-choice__box" aria-hidden="true"><span class="dashicons dashicons-yes"></span></span>
								<span class="wbm-choice__text">
									<span class="wbm-choice__title"><?php echo esc_html( $scope['label'] ); ?></span>
									<code class="wbm-choice__path"><?php echo esc_html( $scope['path'] ); ?></code>
									<span class="wbm-choice__note"><?php echo esc_html( $scope['note'] ); ?></span>
								</span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="wbm-note">
						<span class="dashicons dashicons-shield" aria-hidden="true"></span>
						<?php esc_html_e( 'wp-config.php contains database credentials. Leave it out unless you need a fully portable copy of the installation.', 'wp-backup-manager' ); ?>
					</p>
				</div>
			</section>
			<!-- SCOPE_SECTION -->
			<section class="wbm-card" aria-labelledby="wbm-exclusion-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-exclusion-title"><?php esc_html_e( 'B. Exclusion rules', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Paths and glob patterns skipped by the file collector. Relative to the WordPress root.', 'wp-backup-manager' ); ?></p>
					</div>
					<button type="button" class="wbm-btn wbm-btn--ghost wbm-btn--sm" data-exclusions-reset>
						<span class="dashicons dashicons-undo" aria-hidden="true"></span>
						<?php esc_html_e( 'Restore defaults', 'wp-backup-manager' ); ?>
					</button>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-field-row">
						<label class="wbm-label wbm-u-sr-only" for="wbm-exclusion-input"><?php esc_html_e( 'Exclusion pattern', 'wp-backup-manager' ); ?></label>
						<input
							type="text"
							id="wbm-exclusion-input"
							class="wbm-input"
							placeholder="wp-content/cache/"
							autocomplete="off"
							aria-describedby="wbm-exclusion-help"
						>
						<button type="button" class="wbm-btn wbm-btn--secondary" data-exclusion-add>
							<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
							<?php esc_html_e( 'Add pattern', 'wp-backup-manager' ); ?>
						</button>
					</div>
					<p class="wbm-help" id="wbm-exclusion-help">
						<?php esc_html_e( 'Trailing slash excludes a directory. Wildcards such as *.log match by pattern. Press Enter to add.', 'wp-backup-manager' ); ?>
					</p>
					<ul class="wbm-chips" id="wbm-exclusion-list" aria-live="polite">
						<?php foreach ( $exclusions as $pattern ) : ?>
							<li class="wbm-chip wbm-chip--removable" data-pattern="<?php echo esc_attr( $pattern ); ?>">
								<code><?php echo esc_html( $pattern ); ?></code>
								<button type="button" class="wbm-chip__remove" data-exclusion-remove aria-label="<?php echo esc_attr( sprintf( /* translators: %s: pattern. */ __( 'Remove %s', 'wp-backup-manager' ), $pattern ) ); ?>">
									<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
								</button>
							</li>
						<?php endforeach; ?>
					</ul>
					<p class="wbm-empty wbm-empty--inline" data-exclusion-empty hidden><?php esc_html_e( 'No exclusions. The archive will include every file in the selected components.', 'wp-backup-manager' ); ?></p>
				</div>
			</section>
			<!-- EXCLUSION_SECTION -->
			<section class="wbm-card" aria-labelledby="wbm-compression-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-compression-title"><?php esc_html_e( 'C. Compression configuration', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Compression runs after the files are collected and directly determines archive size and restore time.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-choice-grid wbm-choice-grid--3">
						<?php foreach ( $methods as $key => $method ) : ?>
							<?php $checked = ( $default_m === $key ) ? 'checked' : ''; ?>
							<label class="wbm-choice wbm-choice--radio <?php echo esc_attr( $method['available'] ? '' : 'is-unavailable' ); ?>" for="wbm-method-<?php echo esc_attr( $key ); ?>">
								<input
									type="radio"
									class="wbm-method-input"
									id="wbm-method-<?php echo esc_attr( $key ); ?>"
									name="compression"
									value="<?php echo esc_attr( $key ); ?>"
									data-label="<?php echo esc_attr( $method['label'] ); ?>"
									data-available="<?php echo esc_attr( $method['available'] ? '1' : '0' ); ?>"
									<?php echo $checked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								>
								<span class="wbm-choice__radio" aria-hidden="true"></span>
								<span class="wbm-choice__text">
									<span class="wbm-choice__title">
										<?php echo esc_html( $method['label'] ); ?>
										<span class="wbm-chip wbm-chip--mono"><?php echo esc_html( $method['ratio'] ); ?></span>
									</span>
									<span class="wbm-choice__note"><?php echo esc_html( $method['description'] ); ?></span>
								</span>
							</label>
						<?php endforeach; ?>
					</div>

					<div class="wbm-slider-row">
						<div class="wbm-slider-row__head">
							<label class="wbm-label" for="wbm-compression-level"><?php esc_html_e( 'Compression level', 'wp-backup-manager' ); ?></label>
							<output class="wbm-slider-row__value" id="wbm-compression-level-value"><?php echo esc_html( (string) (int) $settings['general']['compression_level'] ); ?></output>
						</div>
						<input
							type="range"
							class="wbm-range"
							id="wbm-compression-level"
							name="compression_level"
							min="1"
							max="9"
							step="1"
							value="<?php echo esc_attr( (string) (int) $settings['general']['compression_level'] ); ?>"
							aria-describedby="wbm-compression-level-help"
						>
						<div class="wbm-slider-row__scale">
							<span><?php esc_html_e( '1 — Faster, larger archive', 'wp-backup-manager' ); ?></span>
							<span><?php esc_html_e( '9 — Slower, smaller archive', 'wp-backup-manager' ); ?></span>
						</div>
						<p class="wbm-help" id="wbm-compression-level-help"><?php esc_html_e( 'Higher levels reduce storage cost but increase CPU time. Level 6 is a balanced default for shared hosting.', 'wp-backup-manager' ); ?></p>
					</div>

					<div class="wbm-runtime" aria-labelledby="wbm-runtime-title">
						<h3 class="wbm-runtime__title" id="wbm-runtime-title"><?php esc_html_e( 'Runtime availability', 'wp-backup-manager' ); ?></h3>
						<ul class="wbm-runtime__list">
							<li>
								<span><?php esc_html_e( 'ZipArchive extension', 'wp-backup-manager' ); ?></span>
								<?php echo wp_kses_post( WBM_Data::status_badge( $wbm_zip_ok ? 'verified' : 'failed' ) ); ?>
							</li>
							<li>
								<span><?php esc_html_e( 'Zstandard extension', 'wp-backup-manager' ); ?></span>
								<?php echo wp_kses_post( WBM_Data::status_badge( $wbm_high_ok ? 'verified' : 'unverified' ) ); ?>
							</li>
							<li>
								<span><?php esc_html_e( 'Selected compression method', 'wp-backup-manager' ); ?></span>
								<strong data-selected-method><?php echo esc_html( $methods[ $default_m ]['label'] ); ?></strong>
							</li>
							<li>
								<span><?php esc_html_e( 'Fallback status', 'wp-backup-manager' ); ?></span>
								<strong data-fallback-status><?php echo esc_html( $wbm_high_ok ? __( 'No fallback required', 'wp-backup-manager' ) : __( 'ZIP fallback available', 'wp-backup-manager' ) ); ?></strong>
							</li>
						</ul>
						<div class="wbm-callout wbm-callout--warning" data-zstd-warning <?php echo $wbm_high_ok ? 'hidden' : ''; ?>>
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<div>
								<strong><?php esc_html_e( 'No high-compression tool detected', 'wp-backup-manager' ); ?></strong>
								<p><?php esc_html_e( 'Neither the zstd nor the xz binary was found on this server, and the PHP zstd extension is not loaded. If ZSTD or XZ is selected, the backup is written as a ZIP (Deflate) archive instead.', 'wp-backup-manager' ); ?></p>
							</div>
						</div>
					</div>
				</div>
			</section>
			<!-- COMPRESSION_SECTION -->
			<section class="wbm-card" aria-labelledby="wbm-storage-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-storage-title"><?php esc_html_e( 'D. Backup storage', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Where the finished archive is written. Destination paths are never exposed as public URLs.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-choice-grid wbm-choice-grid--2">
						<label class="wbm-choice wbm-choice--radio" for="wbm-storage-local">
							<input type="radio" name="storage" value="local" id="wbm-storage-local" class="wbm-storage-input" data-label="Local storage" checked>
							<span class="wbm-choice__radio" aria-hidden="true"></span>
							<span class="wbm-choice__text">
								<span class="wbm-choice__title"><?php esc_html_e( 'Local storage', 'wp-backup-manager' ); ?></span>
								<span class="wbm-choice__note"><?php echo esc_html( (string) $settings['storage']['local_dir'] ); ?></span>
							</span>
						</label>
						<label class="wbm-choice wbm-choice--radio<?php echo $wbm_remote ? '' : ' is-unavailable'; ?>" for="wbm-storage-remote">
							<input type="radio" name="storage" value="remote" id="wbm-storage-remote" class="wbm-storage-input" data-label="Local + cloud" <?php disabled( ! $wbm_remote ); ?>>
							<span class="wbm-choice__radio" aria-hidden="true"></span>
							<span class="wbm-choice__text">
								<span class="wbm-choice__title">
									<?php esc_html_e( 'Local + cloud copy', 'wp-backup-manager' ); ?>
									<span class="wbm-chip"><?php echo $wbm_remote ? esc_html( (string) $wbm_remote_label ) : esc_html__( 'Not connected', 'wp-backup-manager' ); ?></span>
								</span>
								<span class="wbm-choice__note">
									<?php
									$wbm_remote
										? printf(
											/* translators: 1: bucket name, 2: remote path prefix. */
											esc_html__( 'The archive is written locally and verified, then copied to %1$s under %2$s.', 'wp-backup-manager' ),
											'<code>' . esc_html( (string) $wbm_remote['bucket'] ) . '</code>',
											'<code>' . esc_html( (string) $wbm_remote['prefix'] ) . '</code>'
										)
										: esc_html__( 'Add a bucket and credentials under Settings → Storage to enable a cloud copy.', 'wp-backup-manager' );
									?>
								</span>
							</span>
						</label>
					</div>
					<p class="wbm-destination">
						<span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
						<?php esc_html_e( 'Selected destination:', 'wp-backup-manager' ); ?>
						<strong data-destination data-default="<?php echo esc_attr( (string) $settings['storage']['local_dir'] ); ?>"><?php echo esc_html( (string) $settings['storage']['local_dir'] ); ?></strong>
					</p>
				</div>
			</section>

			<section class="wbm-card" aria-labelledby="wbm-actions-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-actions-title"><?php esc_html_e( 'E. Backup actions', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Review the confirmation summary, then start the run.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-actions">
						<button type="submit" class="wbm-btn wbm-btn--primary wbm-btn--lg" data-wbm-start>
							<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
							<?php esc_html_e( 'Start Backup', 'wp-backup-manager' ); ?>
						</button>
						<button type="reset" class="wbm-btn wbm-btn--secondary wbm-btn--lg" data-wbm-reset>
							<span class="dashicons dashicons-undo" aria-hidden="true"></span>
							<?php esc_html_e( 'Reset Configuration', 'wp-backup-manager' ); ?>
						</button>
					</div>
					<p class="wbm-note wbm-note--muted">
						<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
						<?php esc_html_e( 'Starting a backup opens a confirmation summary, then streams live progress from the job runner. The archive is verified before the run is recorded.', 'wp-backup-manager' ); ?>
					</p>
				</div>
			</section>
		</div>

		<aside class="wbm-layout__side">
			<section class="wbm-card wbm-card--sticky" aria-labelledby="wbm-summary-title">
				<header class="wbm-card__header">
					<h2 class="wbm-card__title" id="wbm-summary-title"><?php esc_html_e( 'Configuration summary', 'wp-backup-manager' ); ?></h2>
				</header>
				<div class="wbm-card__body">
					<dl class="wbm-summary">
						<div>
							<dt><?php esc_html_e( 'Components', 'wp-backup-manager' ); ?></dt>
							<dd data-summary-scope-count><?php echo esc_html( (string) count( $selected ) ); ?> <?php esc_html_e( 'selected', 'wp-backup-manager' ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Included paths', 'wp-backup-manager' ); ?></dt>
							<dd data-summary-scope-list><?php echo esc_html( implode( ', ', array_map( static fn( $key ) => $scopes[ $key ]['label'] ?? $key, $selected ) ) ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Exclusions', 'wp-backup-manager' ); ?></dt>
							<dd data-summary-exclusions><?php echo esc_html( sprintf( /* translators: %s: number of patterns. */ _n( '%s pattern', '%s patterns', count( $exclusions ), 'wp-backup-manager' ), number_format_i18n( count( $exclusions ) ) ) ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Compression', 'wp-backup-manager' ); ?></dt>
							<dd data-summary-compression><?php echo esc_html( $methods[ $default_m ]['label'] ); ?> · <?php esc_html_e( 'level', 'wp-backup-manager' ); ?> <?php echo esc_html( (string) (int) $settings['general']['compression_level'] ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Storage', 'wp-backup-manager' ); ?></dt>
							<dd data-summary-storage><?php esc_html_e( 'Local', 'wp-backup-manager' ); ?></dd>
						</div>
						<div>
							<dt><?php esc_html_e( 'Estimated size', 'wp-backup-manager' ); ?></dt>
							<dd data-summary-size><?php esc_html_e( '~ 420 MB', 'wp-backup-manager' ); ?></dd>
						</div>
					</dl>
					<p class="wbm-note wbm-note--muted"><?php esc_html_e( 'Size estimates come from the last completed archive and the selected compression method. They are indicative only.', 'wp-backup-manager' ); ?></p>
					<button type="submit" class="wbm-btn wbm-btn--primary wbm-btn--block" data-wbm-start><?php esc_html_e( 'Review and start', 'wp-backup-manager' ); ?></button>
				</div>
			</section>
		</aside>
	</form>

	<div id="wbm-progress-mount" hidden>
		<?php require WBM_DIR . 'admin/views/partials/backup-progress.php'; ?>
	</div>
</div>

<?php
require WBM_DIR . 'admin/views/partials/error-modal.php';
