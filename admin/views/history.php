<?php
/**
 * Backup History view.
 *
 * @package WP_Backup_Manager
 *
 * @var array{items: array<int,array<string,mixed>>, total: int, pages: int, page: int} $result Paged query result.
 * @var array<string,mixed>                                                           $args   Active filter arguments.
 */

defined( 'ABSPATH' ) || exit;

$wbm_query = array(
	'page'        => WBM_SLUG_HISTORY,
	's'           => (string) $args['search'],
	'status'      => (string) $args['status'],
	'compression' => (string) $args['compression'],
	'type'        => (string) $args['type'],
	'from'        => (string) $args['date_from'],
	'to'          => (string) $args['date_to'],
	'per_page'    => (string) $args['per_page'],
);

$wbm_link = static function ( array $overrides ) use ( $wbm_query ): string {
	$query = array_filter(
		array_merge( $wbm_query, $overrides ),
		static fn( $value ) => '' !== $value && null !== $value
	);

	return add_query_arg( $query, admin_url( 'admin.php' ) );
};

$wbm_first = 0 === $result['total'] ? 0 : ( ( $result['page'] - 1 ) * (int) $args['per_page'] ) + 1;
$wbm_last  = min( $result['total'], $result['page'] * (int) $args['per_page'] );
?>
<div class="wrap wbm-wrap">
	<?php
	WBM_Admin::page_header(
		array(
			'title'       => __( 'Backup history', 'wp-backup-manager' ),
			'description' => __( 'Every archive ever produced, with its manifest, integrity status and available actions.', 'wp-backup-manager' ),
			'actions'     => array(
				array(
					'label'   => __( 'Create New Backup', 'wp-backup-manager' ),
					'url'     => admin_url( 'admin.php?page=' . WBM_SLUG_CREATE ),
					'variant' => 'primary',
					'icon'    => 'dashicons-database-add',
				),
			),
		)
	);

	WBM_Notices::render();
	?>

	<section class="wbm-card" aria-labelledby="wbm-history-title">
		<header class="wbm-card__header">
			<div>
				<h2 class="wbm-card__title" id="wbm-history-title"><?php esc_html_e( 'Archives', 'wp-backup-manager' ); ?></h2>
				<p class="wbm-card__subtitle">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: first row, 2: last row, 3: total rows. */
							__( 'Showing %1$s–%2$s of %3$s backups', 'wp-backup-manager' ),
							number_format_i18n( $wbm_first ),
							number_format_i18n( $wbm_last ),
							number_format_i18n( (int) $result['total'] )
						)
					);
					?>
				</p>
			</div>
		</header>

		<form class="wbm-filters" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" data-autosubmit>
			<input type="hidden" name="page" value="<?php echo esc_attr( WBM_SLUG_HISTORY ); ?>">

			<div class="wbm-filters__row">
				<div class="wbm-search">
					<span class="dashicons dashicons-search" aria-hidden="true"></span>
					<label class="wbm-u-sr-only" for="wbm-history-search"><?php esc_html_e( 'Search backups', 'wp-backup-manager' ); ?></label>
					<input type="search" class="wbm-input" id="wbm-history-search" name="s" value="<?php echo esc_attr( (string) $args['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search by ID, filename or type…', 'wp-backup-manager' ); ?>">
				</div>

				<div class="wbm-filters__group">
					<label class="wbm-u-sr-only" for="wbm-filter-status"><?php esc_html_e( 'Status', 'wp-backup-manager' ); ?></label>
					<select class="wbm-select" id="wbm-filter-status" name="status">
						<option value=""><?php esc_html_e( 'All statuses', 'wp-backup-manager' ); ?></option>
						<option value="completed" <?php selected( (string) $args['status'], 'completed' ); ?>><?php esc_html_e( 'Completed', 'wp-backup-manager' ); ?></option>
						<option value="failed" <?php selected( (string) $args['status'], 'failed' ); ?>><?php esc_html_e( 'Failed', 'wp-backup-manager' ); ?></option>
						<option value="running" <?php selected( (string) $args['status'], 'running' ); ?>><?php esc_html_e( 'In progress', 'wp-backup-manager' ); ?></option>
					</select>

					<label class="wbm-u-sr-only" for="wbm-filter-compression"><?php esc_html_e( 'Compression', 'wp-backup-manager' ); ?></label>
					<select class="wbm-select" id="wbm-filter-compression" name="compression">
						<option value=""><?php esc_html_e( 'All formats', 'wp-backup-manager' ); ?></option>
						<option value="zip" <?php selected( (string) $args['compression'], 'zip' ); ?>><?php esc_html_e( 'ZIP', 'wp-backup-manager' ); ?></option>
						<option value="zstd" <?php selected( (string) $args['compression'], 'zstd' ); ?>><?php esc_html_e( 'ZSTD', 'wp-backup-manager' ); ?></option>
						<option value="xz" <?php selected( (string) $args['compression'], 'xz' ); ?>><?php esc_html_e( 'XZ', 'wp-backup-manager' ); ?></option>
					</select>

					<label class="wbm-u-sr-only" for="wbm-filter-type"><?php esc_html_e( 'Backup type', 'wp-backup-manager' ); ?></label>
					<select class="wbm-select" id="wbm-filter-type" name="type">
						<option value=""><?php esc_html_e( 'All types', 'wp-backup-manager' ); ?></option>
						<option value="manual" <?php selected( (string) $args['type'], 'manual' ); ?>><?php esc_html_e( 'Manual', 'wp-backup-manager' ); ?></option>
						<option value="scheduled" <?php selected( (string) $args['type'], 'scheduled' ); ?>><?php esc_html_e( 'Scheduled', 'wp-backup-manager' ); ?></option>
						<option value="pre-update" <?php selected( (string) $args['type'], 'pre-update' ); ?>><?php esc_html_e( 'Pre-update', 'wp-backup-manager' ); ?></option>
					</select>
				</div>
			</div>

			<div class="wbm-filters__row wbm-filters__row--dates">
				<div class="wbm-filters__group">
					<label class="wbm-label wbm-label--inline" for="wbm-filter-from"><?php esc_html_e( 'From', 'wp-backup-manager' ); ?></label>
					<input type="date" class="wbm-input wbm-input--date" id="wbm-filter-from" name="from" value="<?php echo esc_attr( (string) $args['date_from'] ); ?>">
					<label class="wbm-label wbm-label--inline" for="wbm-filter-to"><?php esc_html_e( 'To', 'wp-backup-manager' ); ?></label>
					<input type="date" class="wbm-input wbm-input--date" id="wbm-filter-to" name="to" value="<?php echo esc_attr( (string) $args['date_to'] ); ?>">
				</div>
				<div class="wbm-filters__group wbm-filters__group--end">
					<label class="wbm-u-sr-only" for="wbm-filter-per-page"><?php esc_html_e( 'Rows per page', 'wp-backup-manager' ); ?></label>
					<select class="wbm-select wbm-select--sm" id="wbm-filter-per-page" name="per_page">
						<?php foreach ( array( 10, 20, 50 ) as $size ) : ?>
							<option value="<?php echo esc_attr( (string) $size ); ?>" <?php selected( (int) $args['per_page'], $size ); ?>><?php echo esc_html( sprintf( /* translators: %s: row count. */ __( '%s per page', 'wp-backup-manager' ), number_format_i18n( $size ) ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="wbm-btn wbm-btn--secondary">
						<span class="dashicons dashicons-filter" aria-hidden="true"></span>
						<?php esc_html_e( 'Apply filters', 'wp-backup-manager' ); ?>
					</button>
					<a class="wbm-btn wbm-btn--ghost" href="
					<?php
					echo esc_url(
						$wbm_link(
							array(
								's'           => '',
								'status'      => '',
								'compression' => '',
								'type'        => '',
								'from'        => '',
								'to'          => '',
								'paged'       => 1,
								'per_page'    => 10,
							)
						)
					);
					?>
					"><?php esc_html_e( 'Reset', 'wp-backup-manager' ); ?></a>
				</div>
			</div>
		</form>

		<div class="wbm-table-wrap">
			<table class="wbm-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Backup ID', 'wp-backup-manager' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Backup Filename', 'wp-backup-manager' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Created', 'wp-backup-manager' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Archive Size', 'wp-backup-manager' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Compression', 'wp-backup-manager' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Type', 'wp-backup-manager' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'wp-backup-manager' ); ?></th>
						<th scope="col" class="wbm-table__actions"><?php esc_html_e( 'Actions', 'wp-backup-manager' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $result['items'] ) ) : ?>
					<tr>
						<td colspan="8">
							<div class="wbm-empty">
								<span class="dashicons dashicons-search" aria-hidden="true"></span>
								<p><strong><?php esc_html_e( 'No backups match these filters', 'wp-backup-manager' ); ?></strong></p>
								<p class="wbm-cell__meta"><?php esc_html_e( 'Clear the search and filters, or create a new backup to populate the history.', 'wp-backup-manager' ); ?></p>
								<a class="wbm-btn wbm-btn--secondary wbm-btn--sm" href="
								<?php
								echo esc_url(
									$wbm_link(
										array(
											's'           => '',
											'status'      => '',
											'compression' => '',
											'type'        => '',
											'from'        => '',
											'to'          => '',
											'paged'       => 1,
										)
									)
								);
								?>
																						"><?php esc_html_e( 'Reset filters', 'wp-backup-manager' ); ?></a>
							</div>
						</td>
					</tr>
				<?php endif; ?>
				<?php foreach ( $result['items'] as $backup ) : ?>
					<?php
					$detail_url = add_query_arg(
						array(
							'page'   => WBM_SLUG_HISTORY,
							'view'   => 'detail',
							'backup' => rawurlencode( (string) $backup['id'] ),
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr<?php echo 'failed' === $backup['status'] ? ' class="is-failed"' : ''; ?>>
						<td><code class="wbm-code-inline"><?php echo esc_html( (string) $backup['id'] ); ?></code></td>
						<td>
							<span class="wbm-file">
								<span class="dashicons dashicons-media-archive" aria-hidden="true"></span>
								<span>
									<strong><?php echo esc_html( (string) $backup['filename'] ); ?></strong>
									<span class="wbm-file__meta">
									<?php
										printf(
											/* translators: %s: number of files in the archive. */
											esc_html( _n( '%s file', '%s files', (int) $backup['files'], 'wp-backup-manager' ) ),
											esc_html( number_format_i18n( (int) $backup['files'] ) )
										);
									?>
									</span>
								</span>
							</span>
						</td>
						<td>
							<span class="wbm-nowrap"><?php echo esc_html( WBM_Data::format_date( (int) $backup['created'] ) ); ?></span>
							<span class="wbm-cell__meta"><?php echo esc_html( WBM_Data::time_ago( (int) $backup['created'] ) ); ?></span>
						</td>
						<td class="wbm-nowrap"><?php echo esc_html( 'failed' === $backup['status'] ? '—' : WBM_Data::format_bytes( (int) $backup['size'] ) ); ?></td>
						<td><span class="wbm-chip wbm-chip--mono"><?php echo esc_html( WBM_Data::compression_label( (string) $backup['compression'] ) ); ?></span></td>
						<td><?php echo esc_html( (string) $backup['type'] ); ?></td>
						<td><?php echo wp_kses_post( WBM_Data::status_badge( (string) $backup['status'] ) ); ?></td>
						<td class="wbm-table__actions">
							<div class="wbm-row-actions">
								<?php if ( 'completed' === $backup['status'] ) : ?>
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
									<a class="wbm-btn wbm-btn--ghost wbm-btn--sm" href="
									<?php
									echo esc_url(
										add_query_arg(
											array(
												'page'   => WBM_SLUG_RESTORE,
												'backup' => rawurlencode( (string) $backup['id'] ),
											),
											admin_url( 'admin.php' )
										)
									);
									?>
									"><?php esc_html_e( 'Restore', 'wp-backup-manager' ); ?></a>
								<?php endif; ?>
								<button
									type="button"
									class="wbm-btn wbm-btn--ghost wbm-btn--sm wbm-btn--danger-text"
									data-wbm-delete
									data-delete-id="<?php echo esc_attr( (string) $backup['id'] ); ?>"
									data-delete-name="<?php echo esc_attr( (string) $backup['filename'] ); ?>"
								>
									<?php esc_html_e( 'Delete', 'wp-backup-manager' ); ?>
								</button>
								<a class="wbm-btn wbm-btn--ghost wbm-btn--sm" href="<?php echo esc_url( $detail_url ); ?>"><?php esc_html_e( 'View Details', 'wp-backup-manager' ); ?></a>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<footer class="wbm-table-footer">
			<span class="wbm-table-footer__info">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: first row, 2: last row, 3: total rows. */
						__( '%1$s–%2$s of %3$s', 'wp-backup-manager' ),
						number_format_i18n( $wbm_first ),
						number_format_i18n( $wbm_last ),
						number_format_i18n( (int) $result['total'] )
					)
				);
				?>
			</span>
			<nav class="wbm-pager" aria-label="<?php esc_attr_e( 'Backup history pagination', 'wp-backup-manager' ); ?>">
				<?php if ( $result['page'] > 1 ) : ?>
					<a class="wbm-pager__btn" href="<?php echo esc_url( $wbm_link( array( 'paged' => $result['page'] - 1 ) ) ); ?>" rel="prev"><?php esc_html_e( 'Previous', 'wp-backup-manager' ); ?></a>
				<?php else : ?>
					<span class="wbm-pager__btn is-disabled" aria-disabled="true"><?php esc_html_e( 'Previous', 'wp-backup-manager' ); ?></span>
				<?php endif; ?>

				<?php for ( $wbm_page = 1; $wbm_page <= $result['pages']; $wbm_page++ ) : ?>
					<?php if ( $wbm_page === $result['page'] ) : ?>
						<span class="wbm-pager__btn is-current" aria-current="page"><?php echo esc_html( number_format_i18n( $wbm_page ) ); ?></span>
					<?php else : ?>
						<a class="wbm-pager__btn" href="<?php echo esc_url( $wbm_link( array( 'paged' => $wbm_page ) ) ); ?>"><?php echo esc_html( number_format_i18n( $wbm_page ) ); ?></a>
					<?php endif; ?>
				<?php endfor; ?>

				<?php if ( $result['page'] < $result['pages'] ) : ?>
					<a class="wbm-pager__btn" href="<?php echo esc_url( $wbm_link( array( 'paged' => $result['page'] + 1 ) ) ); ?>" rel="next"><?php esc_html_e( 'Next', 'wp-backup-manager' ); ?></a>
				<?php else : ?>
					<span class="wbm-pager__btn is-disabled" aria-disabled="true"><?php esc_html_e( 'Next', 'wp-backup-manager' ); ?></span>
				<?php endif; ?>
			</nav>
		</footer>
	</section>
</div>

<?php
require WBM_DIR . 'admin/views/partials/error-modal.php';
