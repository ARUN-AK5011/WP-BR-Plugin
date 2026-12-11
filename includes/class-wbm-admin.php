<?php
/**
 * Admin shell: menu registration, asset loading and shared layout helpers.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the admin menu and the shared chrome used by every screen.
 */
class WBM_Admin {

	/**
	 * Capability required by every screen.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Register the top-level menu and its six submenus.
	 */
	public function register_menu(): void {
		add_menu_page(
			__( 'WP Backup Manager', 'wp-backup-manager' ),
			__( 'WP Backup Manager', 'wp-backup-manager' ),
			self::CAPABILITY,
			WBM_SLUG_DASHBOARD,
			array( 'WBM_Dashboard', 'render' ),
			'dashicons-backup',
			58
		);

		$screens = array(
			array( WBM_SLUG_DASHBOARD, __( 'Dashboard', 'wp-backup-manager' ), array( 'WBM_Dashboard', 'render' ) ),
			array( WBM_SLUG_CREATE, __( 'Create Backup', 'wp-backup-manager' ), array( 'WBM_Backup', 'render' ) ),
			array( WBM_SLUG_RESTORE, __( 'Restore', 'wp-backup-manager' ), array( 'WBM_Restore', 'render' ) ),
			array( WBM_SLUG_SCHEDULES, __( 'Scheduled Backups', 'wp-backup-manager' ), array( 'WBM_Schedules', 'render' ) ),
			array( WBM_SLUG_HISTORY, __( 'Backup History', 'wp-backup-manager' ), array( 'WBM_History', 'render' ) ),
			array( WBM_SLUG_SETTINGS, __( 'Settings', 'wp-backup-manager' ), array( 'WBM_Settings', 'render' ) ),
		);

		foreach ( $screens as $screen ) {
			add_submenu_page(
				WBM_SLUG_DASHBOARD,
				$screen[1],
				$screen[1],
				self::CAPABILITY,
				$screen[0],
				$screen[2]
			);
		}
	}

	/**
	 * Load CSS and JS on this plugin's screens only.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( ! self::is_plugin_screen( $hook ) ) {
			return;
		}

		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style(
			'wbm-admin',
			WBM_URL . 'admin/css/admin.css',
			array( 'dashicons' ),
			WBM_VERSION
		);

		wp_enqueue_script(
			'wbm-admin',
			WBM_URL . 'admin/js/admin.js',
			array(),
			WBM_VERSION,
			true
		);

		wp_localize_script(
			'wbm-admin',
			'WBM_ADMIN',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( WBM_Ajax::NONCE ),
				'homeUrl'   => home_url( '/' ),
				'stages'    => WBM_Data::stages(),
				'maxUpload' => wp_max_upload_size(),
				'methods'   => array(
					'zip'  => WBM_Data::compression_methods()['zip']['available'],
					'zstd' => WBM_Data::compression_methods()['zstd']['available'],
					'xz'   => WBM_Data::compression_methods()['xz']['available'],
					'high' => WBM_Archive::capabilities()['high'],
				),
				'i18n'      => array(
					'confirmTitle'   => __( 'Confirm backup', 'wp-backup-manager' ),
					'restoreTitle'   => __( 'Confirm restore', 'wp-backup-manager' ),
					'cancel'         => __( 'Cancel', 'wp-backup-manager' ),
					'elapsed'        => __( 'Elapsed', 'wp-backup-manager' ),
					'files'          => __( 'Files processed', 'wp-backup-manager' ),
					'data'           => __( 'Data processed', 'wp-backup-manager' ),
					'stage'          => __( 'Current stage', 'wp-backup-manager' ),
					'method'         => __( 'Compression', 'wp-backup-manager' ),
					'speed'          => __( 'Throughput', 'wp-backup-manager' ),
					'noScope'        => __( 'Select at least one backup component to continue.', 'wp-backup-manager' ),
					'added'          => __( 'Exclusion pattern added.', 'wp-backup-manager' ),
					'removed'        => __( 'Exclusion pattern removed.', 'wp-backup-manager' ),
					'duplicate'      => __( 'That pattern is already in the list.', 'wp-backup-manager' ),
					'invalidPattern' => __( 'Use a relative path or pattern, without spaces or protocol.', 'wp-backup-manager' ),
					'complete'       => __( 'Backup finished. The archive and its manifest are stored on disk.', 'wp-backup-manager' ),
					'failed'         => __( 'The backup stopped before it finished. See the activity log for the failing stage.', 'wp-backup-manager' ),
					'network'        => __( 'The request failed. Check the browser console and try again.', 'wp-backup-manager' ),
					'cancelled'      => __( 'Run cancelled. Partial files were removed.', 'wp-backup-manager' ),
					'uploading'      => __( 'Uploading archive…', 'wp-backup-manager' ),
					'uploaded'       => __( 'Archive uploaded. Manifest read successfully.', 'wp-backup-manager' ),
					'uploadFailed'   => __( 'The archive could not be uploaded.', 'wp-backup-manager' ),
					'tooLarge'       => sprintf(
						/* translators: %s: maximum upload size. */
						__( 'That archive is larger than this server accepts (%s). Raise upload_max_filesize or upload it through FTP and rescan.', 'wp-backup-manager' ),
						size_format( wp_max_upload_size() )
					),
					'confirmRestore' => __( 'Restore this archive now? Files are overwritten and the database is replaced.', 'wp-backup-manager' ),
					'restored'       => __( 'Restore finished. Reload the admin to see the restored content.', 'wp-backup-manager' ),
					'restoreFailed'  => __( 'The restore stopped before it finished.', 'wp-backup-manager' ),
				),
			)
		);
	}

	/**
	 * Whether the current admin request belongs to this plugin.
	 *
	 * @param string $hook Admin page hook suffix.
	 * @return bool
	 */
	public static function is_plugin_screen( string $hook ): bool {
		if ( false !== strpos( $hook, 'wbm-' ) ) {
			return true;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return 0 === strpos( $page, 'wbm-' );
	}

	/**
	 * Current screen slug, falling back to the dashboard.
	 *
	 * @return string
	 */
	public static function current_page(): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return '' !== $page ? $page : WBM_SLUG_DASHBOARD;
	}

	/**
	 * Shared page header with title, optional description and actions.
	 *
	 * @param array<string,mixed> $args Header arguments.
	 */
	public static function page_header( array $args ): void {
		$title       = (string) ( $args['title'] ?? '' );
		$description = (string) ( $args['description'] ?? '' );
		$actions     = is_array( $args['actions'] ?? null ) ? $args['actions'] : array();
		$icon        = (string) ( $args['icon'] ?? 'dashicons-backup' );
		?>
		<div class="wbm-page-header">
			<div class="wbm-page-header__main">
				<span class="wbm-page-header__icon dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<div>
					<h1 class="wbm-page-header__title"><?php echo esc_html( $title ); ?></h1>
					<?php if ( '' !== $description ) : ?>
						<p class="wbm-page-header__desc"><?php echo esc_html( $description ); ?></p>
					<?php endif; ?>
				</div>
			</div>
			<?php if ( $actions ) : ?>
				<div class="wbm-page-header__actions">
					<?php foreach ( $actions as $action ) : ?>
						<a class="wbm-btn wbm-btn--<?php echo esc_attr( $action['variant'] ?? 'secondary' ); ?>" href="<?php echo esc_url( $action['url'] ?? '#' ); ?>">
							<?php if ( ! empty( $action['icon'] ) ) : ?>
								<span class="dashicons <?php echo esc_attr( $action['icon'] ); ?>" aria-hidden="true"></span>
							<?php endif; ?>
							<?php echo esc_html( $action['label'] ?? '' ); ?>
						</a>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
		self::storage_banner();
	}

	/**
	 * Warn on every plugin screen when the server ignores the storage guards.
	 */
	public static function storage_banner(): void {
		$exposure = WBM_Storage::instance()->exposure();

		if ( empty( $exposure['exposed'] ) ) {
			return;
		}
		?>
		<div class="wbm-callout wbm-callout--danger" role="alert">
			<span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
			<div>
				<strong><?php esc_html_e( 'Backup archives are downloadable by URL on this server.', 'wp-backup-manager' ); ?></strong>
				<p>
					<?php esc_html_e( 'The storage directory contains a deny rule, but this web server ignores it (nginx and PHP\'s built-in server do). Anyone who knows or guesses the file name can fetch your archive, which contains the database and wp-config.php.', 'wp-backup-manager' ); ?>
				</p>
				<p class="wbm-alert__code"><code>location ~* /wp-content/uploads/backups/ { deny all; }</code></p>
				<p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_SETTINGS . '#wbm-settings-security' ) ); ?>">
						<?php esc_html_e( 'Storage and security settings', 'wp-backup-manager' ); ?>
					</a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Phase banner: states plainly which behaviour is simulated.
	 *
	 * @param string $text Banner copy.
	 */
	/**
	 * Notice strip: explains an operational constraint the screen depends on.
	 *
	 * @param string $text Notice body.
	 */
	public static function phase_banner( string $text ): void {
		?>
		<div class="wbm-callout wbm-callout--phase">
			<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
			<div>
				<strong><?php esc_html_e( 'How this screen works', 'wp-backup-manager' ); ?></strong>
				<p><?php echo esc_html( $text ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Plugin row links on the Plugins screen.
	 *
	 * @param array<int,string> $links Existing links.
	 * @return array<int,string>
	 */
	public function action_links( array $links ): array {
		$links[] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_DASHBOARD ) ),
			esc_html__( 'Dashboard', 'wp-backup-manager' )
		);
		$links[] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=' . WBM_SLUG_SETTINGS ) ),
			esc_html__( 'Settings', 'wp-backup-manager' )
		);

		return $links;
	}
}
