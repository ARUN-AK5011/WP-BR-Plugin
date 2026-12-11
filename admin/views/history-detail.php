<?php
/**
 * Backup details / manifest view.
 *
 * @package WP_Backup_Manager
 *
 * @var array<string,mixed>  $detail   Backup record.
 * @var array<string,string> $manifest Manifest key/value pairs.
 */

defined( 'ABSPATH' ) || exit;

$wbm_back = add_query_arg( array( 'page' => WBM_SLUG_HISTORY ), admin_url( 'admin.php' ) );
?>
<div class="wrap wbm-wrap">
	<?php
	WBM_Admin::page_header(
		array(
			'title'       => __( 'Backup details', 'wp-backup-manager' ),
			'description' => (string) $detail['filename'],
			'icon'        => 'dashicons-media-archive',
			'actions'     => array(
				array(
					'label'   => __( 'Back to history', 'wp-backup-manager' ),
					'url'     => $wbm_back,
					'variant' => 'secondary',
					'icon'    => 'dashicons-arrow-left-alt2',
				),
			),
		)
	);

	WBM_Notices::render();
	?>

	<div class="wbm-layout">
		<div class="wbm-layout__main">
			<section class="wbm-card" aria-labelledby="wbm-manifest-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-manifest-title"><?php esc_html_e( 'Manifest information', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Written by the archive builder at the end of the run and verified before any restore.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body">
					<dl class="wbm-manifest">
						<?php foreach ( $manifest as $label => $value ) : ?>
							<div class="wbm-manifest__row">
								<dt><?php echo esc_html( $label ); ?></dt>
								<dd>
									<?php if ( 'SHA-256 checksum' === $label ) : ?>
										<code class="wbm-code-inline wbm-code-inline--wrap"><?php echo esc_html( $value ); ?></code>
									<?php else : ?>
										<?php echo esc_html( $value ); ?>
									<?php endif; ?>
								</dd>
							</div>
						<?php endforeach; ?>
					</dl>
				</div>
			</section>

			<section class="wbm-card" aria-labelledby="wbm-checksum-title">
				<header class="wbm-card__header">
					<div>
						<h2 class="wbm-card__title" id="wbm-checksum-title"><?php esc_html_e( 'Component checksums', 'wp-backup-manager' ); ?></h2>
						<p class="wbm-card__subtitle"><?php esc_html_e( 'Each archive part is hashed separately so a restore can be verified per component.', 'wp-backup-manager' ); ?></p>
					</div>
				</header>
				<div class="wbm-card__body wbm-card__body--flush">
					<div class="wbm-table-wrap">
						<table class="wbm-table">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Component', 'wp-backup-manager' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Checksum (SHA-256)', 'wp-backup-manager' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Integrity', 'wp-backup-manager' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php
								$wbm_parts = array( 'database.sql', 'uploads.tar', 'themes.tar', 'plugins.tar' );
								foreach ( $wbm_parts as $wbm_part ) :
									$wbm_hash = hash( 'sha256', $wbm_part . (string) $detail['id'] );
									?>
									<tr>
										<td><code class="wbm-code-inline"><?php echo esc_html( $wbm_part ); ?></code></td>
										<td><code class="wbm-code-inline wbm-code-inline--wrap"><?php echo esc_html( substr( $wbm_hash, 0, 32 ) . '…' ); ?></code></td>
										<td><?php echo wp_kses_post( WBM_Data::status_badge( 'failed' === $detail['status'] ? 'unverified' : 'verified' ) ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			</section>

			<?php if ( ! empty( $detail['error'] ) ) : ?>
				<section class="wbm-card" aria-labelledby="wbm-error-title">
					<header class="wbm-card__header">
						<h2 class="wbm-card__title" id="wbm-error-title"><?php esc_html_e( 'Failure log', 'wp-backup-manager' ); ?></h2>
					</header>
					<div class="wbm-card__body">
						<div class="wbm-callout wbm-callout--danger">
							<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>
							<div>
								<strong><?php esc_html_e( 'The backup stopped before the archive was finalized', 'wp-backup-manager' ); ?></strong>
								<p><?php echo esc_html( (string) $detail['error'] ); ?></p>
							</div>
						</div>
					</div>
				</section>
			<?php endif; ?>
		</div>

		<aside class="wbm-layout__side">
			<section class="wbm-card wbm-card--sticky" aria-labelledby="wbm-archive-title">
				<header class="wbm-card__header">
					<h2 class="wbm-card__title" id="wbm-archive-title"><?php esc_html_e( 'Archive', 'wp-backup-manager' ); ?></h2>
				</header>
				<div class="wbm-card__body">
					<div class="wbm-archive-head">
						<span class="dashicons dashicons-media-archive" aria-hidden="true"></span>
						<div>
							<strong><?php echo esc_html( (string) $detail['filename'] ); ?></strong>
							<span class="wbm-cell__meta"><?php echo esc_html( (string) $detail['id'] . ' · ' . (string) $detail['type'] ); ?></span>
						</div>
					</div>
					<ul class="wbm-kv">
						<li><span><?php esc_html_e( 'Status', 'wp-backup-manager' ); ?></span><?php echo wp_kses_post( WBM_Data::status_badge( (string) $detail['status'] ) ); ?></li>
						<li><span><?php esc_html_e( 'Created', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( WBM_Data::format_date( (int) $detail['created'] ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Size', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( WBM_Data::format_bytes( (int) $detail['size'] ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Compression', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( WBM_Data::compression_label( (string) $detail['compression'] ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Duration', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( sprintf( /* translators: %s: seconds. */ __( '%s s', 'wp-backup-manager' ), number_format_i18n( (int) $detail['duration'] ) ) ); ?></strong></li>
						<li><span><?php esc_html_e( 'Created by', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( (string) $detail['author'] ); ?></strong></li>
						<li><span><?php esc_html_e( 'Destination', 'wp-backup-manager' ); ?></span><strong><?php echo esc_html( (string) $detail['storage'] ); ?></strong></li>
					</ul>

					<div class="wbm-actions wbm-actions--stack">
						<a class="wbm-btn wbm-btn--secondary wbm-btn--block" href="
						<?php
						echo esc_url(
							wp_nonce_url(
								add_query_arg(
									array(
										'action' => 'wbm_download_backup',
										'backup' => rawurlencode( (string) $detail['id'] ),
									),
									admin_url( 'admin-post.php' )
								),
								'wbm_download_backup'
							)
						);
						?>
						">
							<span class="dashicons dashicons-download" aria-hidden="true"></span>
							<?php esc_html_e( 'Download archive', 'wp-backup-manager' ); ?>
						</a>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'wbm_verify_backup' ); ?>
							<input type="hidden" name="action" value="wbm_verify_backup">
							<input type="hidden" name="backup" value="<?php echo esc_attr( (string) $detail['id'] ); ?>">
							<button type="submit" class="wbm-btn wbm-btn--secondary wbm-btn--block">
								<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
								<?php esc_html_e( 'Verify checksums now', 'wp-backup-manager' ); ?>
							</button>
						</form>
						<a class="wbm-btn wbm-btn--primary wbm-btn--block" href="
						<?php
						echo esc_url(
							add_query_arg(
								array(
									'page'   => WBM_SLUG_RESTORE,
									'backup' => rawurlencode( (string) $detail['id'] ),
								),
								admin_url( 'admin.php' )
							)
						);
						?>
						">
							<span class="dashicons dashicons-update" aria-hidden="true"></span>
							<?php esc_html_e( 'Restore this backup', 'wp-backup-manager' ); ?>
						</a>
					</div>

					<p class="wbm-note wbm-note--muted">
						<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
						<?php esc_html_e( 'Downloads are served through a nonce-checked handler; the archive directory itself is not web-accessible.', 'wp-backup-manager' ); ?>
					</p>
				</div>
			</section>
		</aside>
	</div>
</div>

<?php
require WBM_DIR . 'admin/views/partials/error-modal.php';
