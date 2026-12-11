<?php
/**
 * Plugin Name:       WP Backup Manager
 * Plugin URI:        https://example.com/wp-backup-manager
 * Description:       Create, verify, restore, schedule and monitor WordPress backups from one admin screen. Real ZIP archives with per-file SHA-256 manifests, chunked restores and WP-Cron schedules.
 * Version:           0.4.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Backup Platform Team
 * Author URI:        https://example.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-backup-manager
 * Domain Path:       /languages
 * Network:           false
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Core plugin constants.
 */
define( 'WBM_VERSION', '0.4.1' );
define( 'WBM_FILE', __FILE__ );
define( 'WBM_DIR', plugin_dir_path( __FILE__ ) );
define( 'WBM_URL', plugin_dir_url( __FILE__ ) );
define( 'WBM_BASENAME', plugin_basename( __FILE__ ) );
define( 'WBM_SCHEMA_VERSION', '1' );

/**
 * Option keys. Every persisted value goes through these names.
 */
define( 'WBM_OPTION_SETTINGS', 'wbm_settings' );
define( 'WBM_OPTION_SCHEDULES', 'wbm_schedules' );
define( 'WBM_OPTION_SCHEMA', 'wbm_schema_version' );

/**
 * Menu slugs.
 */
define( 'WBM_SLUG_DASHBOARD', 'wbm-dashboard' );
define( 'WBM_SLUG_CREATE', 'wbm-create-backup' );
define( 'WBM_SLUG_RESTORE', 'wbm-restore' );
define( 'WBM_SLUG_SCHEDULES', 'wbm-schedules' );
define( 'WBM_SLUG_HISTORY', 'wbm-history' );
define( 'WBM_SLUG_SETTINGS', 'wbm-settings' );

/**
 * Presentation helpers.
 */
require_once WBM_DIR . 'includes/class-wbm-data.php';
require_once WBM_DIR . 'includes/class-wbm-settings-repository.php';
require_once WBM_DIR . 'includes/class-wbm-notices.php';
require_once WBM_DIR . 'includes/class-wbm-backups-repository.php';

/**
 * Backup engine.
 */
require_once WBM_DIR . 'includes/engine/class-wbm-storage.php';
require_once WBM_DIR . 'includes/engine/class-wbm-inventory.php';
require_once WBM_DIR . 'includes/engine/class-wbm-database.php';
require_once WBM_DIR . 'includes/engine/class-wbm-archive.php';
require_once WBM_DIR . 'includes/engine/class-wbm-sql-import.php';
require_once WBM_DIR . 'includes/engine/class-wbm-url-rewrite.php';
require_once WBM_DIR . 'includes/engine/class-wbm-s3.php';
require_once WBM_DIR . 'includes/engine/class-wbm-restore-database.php';
require_once WBM_DIR . 'includes/engine/class-wbm-backup-job.php';
require_once WBM_DIR . 'includes/engine/class-wbm-restore-job.php';

/**
 * Admin screens and handlers.
 */
require_once WBM_DIR . 'includes/class-wbm-admin.php';
require_once WBM_DIR . 'includes/class-wbm-ajax.php';
require_once WBM_DIR . 'includes/class-wbm-archive-actions.php';
require_once WBM_DIR . 'includes/class-wbm-cron.php';
require_once WBM_DIR . 'includes/class-wbm-cli.php';
require_once WBM_DIR . 'includes/class-wbm-dashboard.php';
require_once WBM_DIR . 'includes/class-wbm-backup.php';
require_once WBM_DIR . 'includes/class-wbm-restore.php';
require_once WBM_DIR . 'includes/class-wbm-schedules.php';
require_once WBM_DIR . 'includes/class-wbm-history.php';
require_once WBM_DIR . 'includes/class-wbm-settings.php';

/**
 * Main plugin controller. Keeps bootstrap thin: it wires hooks and delegates
 * each screen to its own class.
 */
final class WBM_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var WBM_Plugin|null
	 */
	private static ?WBM_Plugin $instance = null;

	/**
	 * Admin controller.
	 *
	 * @var WBM_Admin|null
	 */
	public ?WBM_Admin $admin = null;

	/**
	 * Retrieve (and boot on first call) the plugin instance.
	 */
	public static function instance(): WBM_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}

		return self::$instance;
	}

	/**
	 * Register the WP-CLI commands when running under WP-CLI.
	 */
	public function register_cli(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'backup-manager', 'WBM_CLI' );
		}
	}

	/**
	 * Register hooks. Admin-only by design: this plugin has no public surface.
	 */
	private function boot(): void {
		$this->admin = new WBM_Admin();

		add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
		add_action( 'plugins_loaded', array( 'WBM_Cron', 'register' ) );
		add_action( 'plugins_loaded', array( $this, 'register_cli' ) );
		add_action( 'admin_init', array( $this, 'maybe_upgrade' ) );
		add_action( 'admin_menu', array( $this->admin, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this->admin, 'enqueue_assets' ) );

		// Form posts.
		add_action( 'admin_post_wbm_save_schedule', array( 'WBM_Schedules', 'handle_save' ) );
		add_action( 'admin_post_wbm_delete_schedule', array( 'WBM_Schedules', 'handle_delete' ) );
		add_action( 'admin_post_wbm_save_settings', array( 'WBM_Settings', 'handle_save' ) );
		add_action( 'admin_post_wbm_upload_archive', array( 'WBM_Restore', 'handle_upload' ) );
		add_action( 'admin_post_wbm_download_backup', array( 'WBM_Archive_Actions', 'download' ) );
		add_action( 'admin_post_wbm_delete_backup', array( 'WBM_Archive_Actions', 'handle_delete' ) );
		add_action( 'admin_post_wbm_verify_backup', array( 'WBM_Archive_Actions', 'handle_verify' ) );

		// AJAX: backup and restore workers.
		add_action( 'wp_ajax_wbm_backup_start', array( 'WBM_Ajax', 'backup_start' ) );
		add_action( 'wp_ajax_wbm_test_remote', array( 'WBM_Ajax', 'test_remote' ) );
		add_action( 'wp_ajax_wbm_backup_step', array( 'WBM_Ajax', 'backup_step' ) );
		add_action( 'wp_ajax_wbm_backup_cancel', array( 'WBM_Ajax', 'backup_cancel' ) );
		add_action( 'wp_ajax_wbm_backup_status', array( 'WBM_Ajax', 'backup_status' ) );
		add_action( 'wp_ajax_wbm_delete_backup', array( 'WBM_Ajax', 'delete_backup' ) );
		add_action( 'wp_ajax_wbm_restore_upload', array( 'WBM_Ajax', 'restore_upload' ) );
		add_action( 'wp_ajax_wbm_restore_validate', array( 'WBM_Ajax', 'restore_validate' ) );
		add_action( 'wp_ajax_wbm_restore_start', array( 'WBM_Ajax', 'restore_start' ) );
		add_action( 'wp_ajax_wbm_restore_step', array( 'WBM_Ajax', 'restore_step' ) );
		add_action( 'wp_ajax_wbm_restore_cancel', array( 'WBM_Ajax', 'restore_cancel' ) );

		add_filter( 'plugin_action_links_' . WBM_BASENAME, array( $this->admin, 'action_links' ) );
	}

	/**
	 * Install the schema and the storage directory on activation.
	 */
	public static function activate(): void {
		WBM_Settings_Repository::install_defaults();
		WBM_Backups_Repository::install();
		WBM_Backups_Repository::sync_from_disk();
		WBM_Storage::instance()->initialize();

		update_option( WBM_OPTION_SCHEMA, WBM_SCHEMA_VERSION );
		WBM_Cron::sync();
	}

	/**
	 * Release timers on deactivation. Archives and settings are kept.
	 */
	public static function deactivate(): void {
		WBM_Cron::unschedule_all();
	}

	/**
	 * Apply schema changes after an update.
	 */
	public function maybe_upgrade(): void {
		if ( WBM_SCHEMA_VERSION === (string) get_option( WBM_OPTION_SCHEMA, '' ) ) {
			return;
		}

		WBM_Backups_Repository::install();
		WBM_Storage::instance()->initialize();

		update_option( WBM_OPTION_SCHEMA, WBM_SCHEMA_VERSION );
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'wp-backup-manager', false, dirname( WBM_BASENAME ) . '/languages' );
	}
}

register_activation_hook( __FILE__, array( 'WBM_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WBM_Plugin', 'deactivate' ) );

WBM_Plugin::instance();
