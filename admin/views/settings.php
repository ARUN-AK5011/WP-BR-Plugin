<?php
/**
 * Settings view.
 *
 * @package WP_Backup_Manager
 *
 * @var array<string,array<string,mixed>>  $settings Grouped settings.
 * @var array<string,array<string,string>> $scopes   Backup components.
 * @var array<string,array<string,mixed>>  $methods  Compression methods.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap wbm-wrap">
	<?php
	WBM_Admin::page_header(
		array(
			'title'       => __( 'Settings', 'wp-backup-manager' ),
			'description' => __( 'Defaults for every new backup, plus storage, retention, performance and security policy.', 'wp-backup-manager' ),
		)
	);

	WBM_Notices::render();

	WBM_Admin::phase_banner(
		__( 'Settings are saved to the wbm_settings option with a full sanitisation pass. Remote destinations are still stored only; every run is written to the local backup directory.', 'wp-backup-manager' )
	);
	?>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wbm-layout">
		<input type="hidden" name="action" value="wbm_save_settings">
		<?php wp_nonce_field( 'wbm_save_settings', 'wbm_settings_nonce' ); ?>

		<div class="wbm-layout__main">
			<section class="wbm-card" id="wbm-settings-general" aria-labelledby="wbm-general-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-general-title"><?php esc_html_e( 'General settings', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Applied to every manual backup unless overridden on the Create Backup screen.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-field-grid">
						<div class="wbm-field">
							<label class="wbm-label" for="wbm-set-format"><?php esc_html_e( 'Default backup format', 'wp-backup-manager' ); ?></label>
							<select class="wbm-select" id="wbm-set-format" name="wbm[general][format]">
								<?php foreach ( $methods as $key => $method ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( (string) $settings['general']['format'], $key ); ?>><?php echo esc_html( $method['label'] ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="wbm-field">
							<label class="wbm-label" for="wbm-set-level"><?php esc_html_e( 'Default compression level', 'wp-backup-manager' ); ?></label>
							<input type="number" class="wbm-input wbm-input--num" id="wbm-set-level" name="wbm[general][compression_level]" min="1" max="9" value="<?php echo esc_attr( (string) (int) $settings['general']['compression_level'] ); ?>">
							<p class="wbm-help"><?php esc_html_e( '1 = fastest, 9 = smallest archive.', 'wp-backup-manager' ); ?></p>
						</div>
					</div>

					<fieldset class="wbm-field">
						<legend class="wbm-label"><?php esc_html_e( 'Default backup scope', 'wp-backup-manager' ); ?></legend>
						<div class="wbm-check-grid">
							<?php foreach ( $scopes as $key => $scope ) : ?>
								<label class="wbm-check-row wbm-check-row--compact" for="wbm-set-scope-<?php echo esc_attr( $key ); ?>">
									<input type="checkbox" id="wbm-set-scope-<?php echo esc_attr( $key ); ?>" name="wbm[general][scope][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $settings['general']['scope'], true ) ); ?>>
									<span class="wbm-check-row__text"><strong><?php echo esc_html( $scope['label'] ); ?></strong></span>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset>

					<div class="wbm-field">
						<label class="wbm-label" for="wbm-set-naming"><?php esc_html_e( 'Backup naming convention', 'wp-backup-manager' ); ?></label>
						<input type="text" class="wbm-input wbm-input--mono" id="wbm-set-naming" name="wbm[general][naming]" value="<?php echo esc_attr( (string) $settings['general']['naming'] ); ?>">
						<p class="wbm-help"><?php esc_html_e( 'Tokens: {site}, {date}, {time}, {type}, {id}. Extensions are added automatically.', 'wp-backup-manager' ); ?></p>
					</div>
				</div>
			</section>
			<section class="wbm-card" id="wbm-settings-storage" aria-labelledby="wbm-storage-settings-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-storage-settings-title"><?php esc_html_e( 'Storage settings', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Local destination, plus an optional S3-compatible bucket for a second copy of every archive.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-field">
						<label class="wbm-label" for="wbm-set-dir"><?php esc_html_e( 'Local backup directory', 'wp-backup-manager' ); ?></label>
						<input type="text" class="wbm-input wbm-input--mono" id="wbm-set-dir" name="wbm[storage][local_dir]" value="<?php echo esc_attr( (string) $settings['storage']['local_dir'] ); ?>">
						<p class="wbm-help"><?php esc_html_e( 'Relative to the WordPress root. Parent traversal is stripped on save.', 'wp-backup-manager' ); ?></p>
					</div>

					<div class="wbm-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Cloud copy', 'wp-backup-manager' ); ?> <span class="wbm-chip"><?php echo ! empty( $settings['storage']['remote_enabled'] ) ? esc_html__( 'Enabled', 'wp-backup-manager' ) : esc_html__( 'Optional', 'wp-backup-manager' ); ?></span></strong>
							<p class="wbm-help"><?php esc_html_e( 'Upload a verified copy of each archive to a bucket. The local copy is always kept, so a failed upload never costs you a backup.', 'wp-backup-manager' ); ?></p>
						</div>
						<label class="wbm-switch" for="wbm-set-remote">
							<input type="checkbox" id="wbm-set-remote" name="wbm[storage][remote_enabled]" value="1" <?php checked( ! empty( $settings['storage']['remote_enabled'] ) ); ?> data-toggle-target="wbm-s3-fields">
							<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
							<span class="wbm-u-sr-only"><?php esc_html_e( 'Enable remote storage', 'wp-backup-manager' ); ?></span>
						</label>
					</div>

					<div class="wbm-subpanel" id="wbm-s3-fields" <?php echo empty( $settings['storage']['remote_enabled'] ) ? 'hidden' : ''; ?>>
						<h3 class="wbm-subtitle"><?php esc_html_e( 'S3-compatible storage', 'wp-backup-manager' ); ?></h3>
						<p class="wbm-help"><?php esc_html_e( 'Works with Cloudflare R2 (recommended), AWS S3, Backblaze B2, DigitalOcean Spaces, Wasabi and MinIO. Use a bucket-scoped token with put, get, delete and list permissions.', 'wp-backup-manager' ); ?></p>
						<div class="wbm-field-grid">
							<div class="wbm-field">
								<label class="wbm-label" for="wbm-set-bucket"><?php esc_html_e( 'Bucket', 'wp-backup-manager' ); ?></label>
								<input type="text" class="wbm-input" id="wbm-set-bucket" name="wbm[storage][s3_bucket]" value="<?php echo esc_attr( (string) $settings['storage']['s3_bucket'] ); ?>" placeholder="my-site-backups">
							</div>
							<div class="wbm-field">
								<label class="wbm-label" for="wbm-set-region"><?php esc_html_e( 'Region', 'wp-backup-manager' ); ?></label>
								<input type="text" class="wbm-input" id="wbm-set-region" name="wbm[storage][s3_region]" value="<?php echo esc_attr( (string) $settings['storage']['s3_region'] ); ?>" placeholder="auto">
								<p class="wbm-help"><?php esc_html_e( 'Cloudflare R2 uses auto.', 'wp-backup-manager' ); ?></p>
							</div>
							<div class="wbm-field">
								<label class="wbm-label" for="wbm-set-endpoint"><?php esc_html_e( 'Endpoint', 'wp-backup-manager' ); ?></label>
								<input type="url" class="wbm-input" id="wbm-set-endpoint" name="wbm[storage][s3_endpoint]" value="<?php echo esc_attr( (string) $settings['storage']['s3_endpoint'] ); ?>" placeholder="https://<account-id>.r2.cloudflarestorage.com">
								<p class="wbm-help"><?php esc_html_e( 'Leave blank for AWS S3. R2 and other providers need their own endpoint.', 'wp-backup-manager' ); ?></p>
							</div>
							<div class="wbm-field">
								<label class="wbm-label" for="wbm-set-prefix"><?php esc_html_e( 'Object prefix', 'wp-backup-manager' ); ?></label>
								<input type="text" class="wbm-input wbm-input--mono" id="wbm-set-prefix" name="wbm[storage][s3_prefix]" value="<?php echo esc_attr( (string) $settings['storage']['s3_prefix'] ); ?>" placeholder="backups/">
							</div>
							<div class="wbm-field">
								<label class="wbm-label" for="wbm-set-key"><?php esc_html_e( 'Access key ID', 'wp-backup-manager' ); ?></label>
								<input type="text" class="wbm-input wbm-input--mono" id="wbm-set-key" name="wbm[storage][s3_key]" value="<?php echo esc_attr( (string) $settings['storage']['s3_key'] ); ?>" autocomplete="off">
							</div>
							<div class="wbm-field">
								<label class="wbm-label" for="wbm-set-secret"><?php esc_html_e( 'Secret access key', 'wp-backup-manager' ); ?></label>
								<input type="password" class="wbm-input wbm-input--mono" id="wbm-set-secret" name="wbm[storage][s3_secret]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== (string) $settings['storage']['s3_secret'] ? __( '•••••••• saved — leave blank to keep', 'wp-backup-manager' ) : __( 'Paste the secret key', 'wp-backup-manager' ) ); ?>">
							</div>
						</div>
						<p class="wbm-note wbm-note--muted">
							<span class="dashicons dashicons-lock" aria-hidden="true"></span>
							<?php esc_html_e( 'The secret is write-only: it is never printed back into this form, and it is stored sealed with the site salts. In production it belongs in wp-config.php constants or a secrets manager.', 'wp-backup-manager' ); ?>
						</p>
						<div class="wbm-remote-test">
							<button type="button" class="button" id="wbm-test-remote" data-nonce="<?php echo esc_attr( wp_create_nonce( WBM_Ajax::NONCE ) ); ?>">
								<span class="dashicons dashicons-cloud" aria-hidden="true"></span>
								<?php esc_html_e( 'Test connection', 'wp-backup-manager' ); ?>
							</button>
							<span class="wbm-remote-test__status" id="wbm-test-remote-status" role="status" aria-live="polite"></span>
						</div>
						<p class="wbm-help"><?php esc_html_e( 'Save first, then test: the check uses the stored credentials.', 'wp-backup-manager' ); ?></p>
					</div>
				</div>
			</section>

			<section class="wbm-card" id="wbm-settings-retention" aria-labelledby="wbm-retention-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-retention-title"><?php esc_html_e( 'Retention settings', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Automatic cleanup keeps storage cost predictable.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Enable automatic cleanup', 'wp-backup-manager' ); ?></strong>
							<p class="wbm-help"><?php esc_html_e( 'Delete older backups after each successful run.', 'wp-backup-manager' ); ?></p>
						</div>
						<label class="wbm-switch" for="wbm-set-cleanup">
							<input type="checkbox" id="wbm-set-cleanup" name="wbm[retention][auto_cleanup]" value="1" <?php checked( ! empty( $settings['retention']['auto_cleanup'] ) ); ?>>
							<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
							<span class="wbm-u-sr-only"><?php esc_html_e( 'Enable automatic cleanup', 'wp-backup-manager' ); ?></span>
						</label>
					</div>
					<div class="wbm-field wbm-field--retention">
						<label class="wbm-label" for="wbm-set-max"><?php esc_html_e( 'Maximum number of backups', 'wp-backup-manager' ); ?></label>
						<div class="wbm-input-group">
							<span class="wbm-input-group__prefix"><?php esc_html_e( 'Keep the last', 'wp-backup-manager' ); ?></span>
							<input type="number" class="wbm-input wbm-input--num" id="wbm-set-max" name="wbm[retention][max_backups]" min="1" max="100" value="<?php echo esc_attr( (string) (int) $settings['retention']['max_backups'] ); ?>">
							<span class="wbm-input-group__suffix"><?php esc_html_e( 'backups', 'wp-backup-manager' ); ?></span>
						</div>
						<p class="wbm-help"><?php esc_html_e( 'Older archives are deleted automatically once the limit is exceeded. Runs marked “pre-update” are always kept.', 'wp-backup-manager' ); ?></p>
					</div>
				</div>
			</section>
			<section class="wbm-card" id="wbm-settings-performance" aria-labelledby="wbm-performance-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-performance-title"><?php esc_html_e( 'Performance settings', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Batch sizes and timeouts that keep large archives inside PHP limits.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-field-grid wbm-field-grid--3">
						<div class="wbm-field">
							<label class="wbm-label" for="wbm-set-file-batch"><?php esc_html_e( 'File batch size', 'wp-backup-manager' ); ?></label>
							<input type="number" class="wbm-input" id="wbm-set-file-batch" name="wbm[performance][file_batch]" min="50" max="5000" step="50" value="<?php echo esc_attr( (string) (int) $settings['performance']['file_batch'] ); ?>">
							<p class="wbm-help"><?php esc_html_e( 'Files per processing tick.', 'wp-backup-manager' ); ?></p>
						</div>
						<div class="wbm-field">
							<label class="wbm-label" for="wbm-set-db-batch"><?php esc_html_e( 'Database batch size', 'wp-backup-manager' ); ?></label>
							<input type="number" class="wbm-input" id="wbm-set-db-batch" name="wbm[performance][db_batch]" min="100" max="10000" step="100" value="<?php echo esc_attr( (string) (int) $settings['performance']['db_batch'] ); ?>">
							<p class="wbm-help"><?php esc_html_e( 'Rows written per statement.', 'wp-backup-manager' ); ?></p>
						</div>
						<div class="wbm-field">
							<label class="wbm-label" for="wbm-set-timeout"><?php esc_html_e( 'Processing timeout (s)', 'wp-backup-manager' ); ?></label>
							<input type="number" class="wbm-input" id="wbm-set-timeout" name="wbm[performance][timeout]" min="30" max="3600" step="30" value="<?php echo esc_attr( (string) (int) $settings['performance']['timeout'] ); ?>">
							<p class="wbm-help"><?php esc_html_e( 'A stage beyond this limit is aborted and logged.', 'wp-backup-manager' ); ?></p>
						</div>
					</div>

					<div class="wbm-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Chunked processing', 'wp-backup-manager' ); ?></strong>
							<p class="wbm-help"><?php esc_html_e( 'Split the run into resumable ticks instead of one long request.', 'wp-backup-manager' ); ?></p>
						</div>
						<label class="wbm-switch" for="wbm-set-chunked">
							<input type="checkbox" id="wbm-set-chunked" name="wbm[performance][chunked]" value="1" <?php checked( ! empty( $settings['performance']['chunked'] ) ); ?>>
							<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
							<span class="wbm-u-sr-only"><?php esc_html_e( 'Enable chunked processing', 'wp-backup-manager' ); ?></span>
						</label>
					</div>

					<div class="wbm-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Resume interrupted backups', 'wp-backup-manager' ); ?></strong>
							<p class="wbm-help"><?php esc_html_e( 'Continue from the last completed batch after a timeout or fatal error.', 'wp-backup-manager' ); ?></p>
						</div>
						<label class="wbm-switch" for="wbm-set-resume">
							<input type="checkbox" id="wbm-set-resume" name="wbm[performance][resume]" value="1" <?php checked( ! empty( $settings['performance']['resume'] ) ); ?>>
							<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
							<span class="wbm-u-sr-only"><?php esc_html_e( 'Resume interrupted backups', 'wp-backup-manager' ); ?></span>
						</label>
					</div>
				</div>
			</section>

			<section class="wbm-card" id="wbm-settings-security" aria-labelledby="wbm-security-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-security-title"><?php esc_html_e( 'Security settings', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Archive protection, encryption and the access model enforced by every screen.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-toggle-row">
						<div>
							<strong><?php esc_html_e( 'Protected backup directory', 'wp-backup-manager' ); ?></strong>
							<p class="wbm-help"><?php esc_html_e( 'Write .htaccess and index.php guards so archives cannot be fetched over HTTP.', 'wp-backup-manager' ); ?></p>
						</div>
						<label class="wbm-switch" for="wbm-set-protect">
							<input type="checkbox" id="wbm-set-protect" name="wbm[security][protect_dir]" value="1" <?php checked( ! empty( $settings['security']['protect_dir'] ) ); ?>>
							<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
							<span class="wbm-u-sr-only"><?php esc_html_e( 'Protect the backup directory', 'wp-backup-manager' ); ?></span>
						</label>
					</div>

					<div class="wbm-toggle-row is-disabled">
						<div>
							<strong><?php esc_html_e( 'Archive encryption', 'wp-backup-manager' ); ?> <span class="wbm-chip"><?php esc_html_e( 'Not implemented', 'wp-backup-manager' ); ?></span></strong>
							<p class="wbm-help"><?php esc_html_e( 'Encrypt archives with a passphrase (libsodium or OpenSSL). The preference is stored now and honoured once the archive writer supports it.', 'wp-backup-manager' ); ?></p>
						</div>
						<label class="wbm-switch" for="wbm-set-encrypt">
							<input type="checkbox" id="wbm-set-encrypt" name="wbm[security][encrypt]" value="1" <?php checked( ! empty( $settings['security']['encrypt'] ) ); ?> disabled>
							<span class="wbm-switch__track" aria-hidden="true"><span class="wbm-switch__thumb"></span></span>
							<span class="wbm-u-sr-only"><?php esc_html_e( 'Encrypt archives', 'wp-backup-manager' ); ?></span>
						</label>
					</div>

					<h3 class="wbm-subtitle"><?php esc_html_e( 'Reachability check', 'wp-backup-manager' ); ?></h3>
					<?php $wbm_exposure = WBM_Storage::instance()->exposure(); ?>
					<?php if ( ! empty( $wbm_exposure['exposed'] ) ) : ?>
						<div class="wbm-callout wbm-callout--danger">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<div>
								<strong><?php esc_html_e( 'This server ignores the deny rules.', 'wp-backup-manager' ); ?></strong>
								<p>
									<?php
									printf(
										/* translators: %s: HTTP status code. */
										esc_html__( 'A probe file in the storage directory answered %s. Add a server rule, or move the directory outside the web root.', 'wp-backup-manager' ),
										'<code>' . esc_html( (string) $wbm_exposure['code'] ) . '</code>'
									);
									?>
								</p>
								<p class="wbm-alert__code"><?php esc_html_e( 'nginx (server block):', 'wp-backup-manager' ); ?><br><code>location ~* /wp-content/uploads/backups/ { deny all; }</code></p>
								<p class="wbm-alert__code"><?php esc_html_e( 'Apache: .htaccess is already written and honoured.', 'wp-backup-manager' ); ?></p>
							</div>
						</div>
					<?php else : ?>
						<div class="wbm-callout wbm-callout--info">
							<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
							<div>
								<strong><?php esc_html_e( 'Storage guards are in force.', 'wp-backup-manager' ); ?></strong>
								<p><?php esc_html_e( 'A probe file written into the storage directory could not be fetched over HTTP, so archives are not reachable by URL on this server.', 'wp-backup-manager' ); ?></p>
							</div>
						</div>
					<?php endif; ?>

					<h3 class="wbm-subtitle"><?php esc_html_e( 'Access control', 'wp-backup-manager' ); ?></h3>
					<ul class="wbm-checks wbm-checks--static">
						<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Every screen and action requires the manage_options capability.', 'wp-backup-manager' ); ?></li>
						<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Forms are protected with nonces; admin-post handlers verify them before touching data.', 'wp-backup-manager' ); ?></li>
						<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'All input is sanitised and all output escaped with WordPress APIs.', 'wp-backup-manager' ); ?></li>
						<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Plugin files exit immediately when ABSPATH is not defined.', 'wp-backup-manager' ); ?></li>
						<li><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Database credentials are never rendered; secrets are write-only in this UI.', 'wp-backup-manager' ); ?></li>
					</ul>
				</div>
			</section>
		</div>

		<aside class="wbm-layout__side">
			<section class="wbm-card wbm-card--sticky" aria-labelledby="wbm-save-title">
				<header class="wbm-card__header">
					<h2 class="wbm-card__title" id="wbm-save-title"><?php esc_html_e( 'Save changes', 'wp-backup-manager' ); ?></h2>
				</header>
				<div class="wbm-card__body">
					<p class="wbm-help"><?php esc_html_e( 'Values are validated on the server: unknown keys are dropped and numeric ranges are clamped.', 'wp-backup-manager' ); ?></p>
					<button type="submit" class="wbm-btn wbm-btn--primary wbm-btn--block wbm-btn--lg">
						<span class="dashicons dashicons-saved" aria-hidden="true"></span>
						<?php esc_html_e( 'Save Settings', 'wp-backup-manager' ); ?>
					</button>
					<nav class="wbm-anchors" aria-label="<?php esc_attr_e( 'Settings sections', 'wp-backup-manager' ); ?>">
						<a href="#wbm-settings-general"><?php esc_html_e( 'General', 'wp-backup-manager' ); ?></a>
						<a href="#wbm-settings-storage"><?php esc_html_e( 'Storage', 'wp-backup-manager' ); ?></a>
						<a href="#wbm-settings-retention"><?php esc_html_e( 'Retention', 'wp-backup-manager' ); ?></a>
						<a href="#wbm-settings-performance"><?php esc_html_e( 'Performance', 'wp-backup-manager' ); ?></a>
						<a href="#wbm-settings-security"><?php esc_html_e( 'Security', 'wp-backup-manager' ); ?></a>
					</nav>
					<ul class="wbm-kv wbm-kv--compact">
						<li><span><?php esc_html_e( 'WordPress', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( get_bloginfo( 'version' ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'PHP', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( PHP_VERSION ); ?></strong></li>
						<li><span><?php esc_html_e( 'ZipArchive', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( class_exists( 'ZipArchive' ) ? __( 'Available', 'wp-backup-manager' ) : __( 'Missing', 'wp-backup-manager' ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Zstandard', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( WBM_Data::compression_methods()['zstd']['available'] ? __( 'Available', 'wp-backup-manager' ) : __( 'Missing', 'wp-backup-manager' ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'XZ', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( WBM_Data::compression_methods()['xz']['available'] ? __( 'Available', 'wp-backup-manager' ) : __( 'Missing', 'wp-backup-manager' ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Upload limit', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( size_format( wp_max_upload_size() ) ); ?></strong></li>
					</ul>
				</div>
			</section>
		</aside>
	</form>
</div>

<?php
require WBM_DIR . 'admin/views/partials/error-modal.php';
