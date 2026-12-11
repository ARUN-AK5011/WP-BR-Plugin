<?php
/**
 * Protected local archive storage.
 *
 * Resolves the destination directory from the plugin settings (Storage →
 * Destination directory), creates it with denial guards, and exposes the only
 * three operations the rest of the engine needs: list, resolve a safe path, and
 * remove a tree. Archives are never linked publicly: downloads always pass
 * through an authenticated admin-post handler.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Local archive storage.
 */
final class WBM_Storage {

	/**
	 * Default storage directory, relative to ABSPATH.
	 */
	const DEFAULT_DIR = 'wp-content/uploads/backups';

	/**
	 * Cached result of the reachability probe.
	 */
	const EXPOSURE_TRANSIENT = 'wbm_storage_exposure';

	/**
	 * Singleton instance.
	 *
	 * @var WBM_Storage|null
	 */
	private static ?WBM_Storage $instance = null;

	/**
	 * Absolute, normalised storage directory.
	 *
	 * @var string
	 */
	private string $directory;

	/**
	 * Resolve the storage directory from settings.
	 */
	public function __construct() {
		$this->directory = self::resolve_directory( (string) WBM_Settings_Repository::get( 'storage', 'local_dir', self::DEFAULT_DIR ) );
	}

	/**
	 * Shared instance.
	 */
	public static function instance(): WBM_Storage {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Turn a configured relative directory into a safe absolute path.
	 *
	 * The value is treated as relative to ABSPATH. Traversal segments, scheme
	 * prefixes and stream wrappers are stripped so a tampered option can never
	 * point the engine outside the installation.
	 *
	 * @param string $configured Raw configured directory.
	 * @return string Absolute directory without a trailing slash.
	 */
	public static function resolve_directory( string $configured ): string {
		$relative = str_replace( '\\', '/', trim( $configured ) );
		$relative = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $relative );
		$relative = ltrim( $relative, '/' );

		$segments = array();
		foreach ( explode( '/', $relative ) as $segment ) {
			$segment = trim( $segment );
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				continue;
			}
			$segments[] = $segment;
		}

		if ( ! $segments ) {
			$segments = explode( '/', self::DEFAULT_DIR );
		}

		return untrailingslashit( wp_normalize_path( ABSPATH ) ) . '/' . implode( '/', $segments );
	}

	/**
	 * Absolute storage directory.
	 */
	public function directory(): string {
		return $this->directory;
	}

	/**
	 * Whether the directory sits inside ABSPATH and could be reached over HTTP.
	 */
	public function is_web_accessible(): bool {
		$root = trailingslashit( wp_normalize_path( ABSPATH ) );

		return 0 === strpos( trailingslashit( $this->directory ), $root );
	}

	/**
	 * Public URL a file in the storage directory would answer on, if any.
	 *
	 * @param string $name File name inside the storage directory.
	 * @return string URL, or an empty string when the directory is outside ABSPATH.
	 */
	public function public_url( string $name ): string {
		if ( ! $this->is_web_accessible() ) {
			return '';
		}

		$root     = trailingslashit( wp_normalize_path( ABSPATH ) );
		$safe     = str_replace( array( '/', '\\', '../' ), '', $name );
		$file     = wp_normalize_path( $this->directory . '/' . $safe );
		$relative = ltrim( substr( $file, strlen( $root ) ), '/' );

		return home_url( '/' . $relative );
	}

	/**
	 * Probe whether the storage directory is reachable over HTTP.
	 *
	 * Writes a throwaway file, requests its public URL and removes it again, so
	 * the answer reflects this server's real configuration: .htaccess is honoured
	 * by Apache and IIS, ignored by nginx and by PHP's built-in server.
	 *
	 * @param bool $force Ignore the cached result.
	 * @return array{exposed:bool,url:string,checked:int,code:int}
	 */
	public function exposure( bool $force = false ): array {
		$cached = get_transient( self::EXPOSURE_TRANSIENT );

		if ( ! $force && is_array( $cached ) && isset( $cached['checked'] ) ) {
			return $cached;
		}

		// Outside the docroot the question does not arise.
		if ( ! $this->is_web_accessible() ) {
			$result = array(
				'exposed' => false,
				'url'     => '',
				'checked' => time(),
				'code'    => 0,
			);

			set_transient( self::EXPOSURE_TRANSIENT, $result, 12 * HOUR_IN_SECONDS );

			return $result;
		}

		$name = 'wbm-probe-' . strtolower( wp_generate_password( 8, false, false ) ) . '.txt';
		$file = $this->directory . '/' . $name;
		$url  = $this->public_url( $name );

		if ( false === @file_put_contents( $file, 'wbm-probe' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return array(
				'exposed' => false,
				'url'     => $url,
				'checked' => 0,
				'code'    => 0,
			);
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'sslverify'   => false,
			)
		);

		$code    = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$body    = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
		$exposed = 200 === $code && false !== strpos( $body, 'wbm-probe' );

		@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$result = array(
			'exposed' => $exposed,
			'url'     => $url,
			'checked' => time(),
			'code'    => $code,
		);

		set_transient( self::EXPOSURE_TRANSIENT, $result, 12 * HOUR_IN_SECONDS );

		return $result;
	}

	/**
	 * Create the directory with an .htaccess and index.php guard.
	 *
	 * @return bool True when the directory exists and is writable.
	 */
	public function initialize(): bool {
		if ( ! wp_mkdir_p( $this->directory ) ) {
			return false;
		}

		$guards = array();

		if ( (bool) WBM_Settings_Repository::get( 'security', 'protect_dir', true ) ) {
			$guards['.htaccess'] = "Options -Indexes\n"
				. "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";

			$guards['web.config'] = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n";
		}

		$guards['index.php'] = "<?php\n// Silence is golden.\n";

		foreach ( $guards as $name => $contents ) {
			$file = $this->directory . '/' . $name;
			if ( ! file_exists( $file ) ) {
				file_put_contents( $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}

		// Workspaces left behind by an interrupted run are reaped hourly.
		if ( false === get_transient( 'wbm_workspace_pruned' ) ) {
			set_transient( 'wbm_workspace_pruned', 1, HOUR_IN_SECONDS );
			$this->prune_workspaces();
		}

		// Ask the server, once per 12 hours, whether it ignores the guards above.
		$this->exposure();

		return is_writable( $this->directory );
	}

	/**
	 * Free disk space in bytes, or 0 when the host does not report it.
	 */
	public function free_space(): int {
		$free = @disk_free_space( is_dir( $this->directory ) ? $this->directory : ABSPATH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return false === $free ? 0 : (int) $free;
	}

	/**
	 * Archives present on disk, newest first.
	 *
	 * @return array<int,array<string,mixed>> Each: path, name, size, modified.
	 */
	public function list_archives(): array {
		$items = array();

		foreach ( (array) glob( $this->directory . '/backup-*' ) as $path ) {
			if ( ! is_file( $path ) || ! preg_match( '/\.(?:zip|tar\.(?:zst|xz))$/', $path ) ) {
				continue;
			}

			$items[] = array(
				'path'     => $path,
				'name'     => basename( $path ),
				'size'     => (int) filesize( $path ),
				'modified' => (int) filemtime( $path ),
			);
		}

		usort( $items, static fn( array $a, array $b ): int => $b['modified'] <=> $a['modified'] );

		return $items;
	}

	/**
	 * Resolve a stored filename to an absolute path inside the storage directory.
	 *
	 * @param string $name Archive filename.
	 * @return string|null Absolute path, or null when the name is unsafe or missing.
	 */
	public function safe_archive_path( string $name ): ?string {
		$name = sanitize_file_name( $name );

		if ( ! preg_match( '/\Abackup-[a-zA-Z0-9._-]+\.(?:zip|tar\.zst|tar\.xz)\z/', $name ) ) {
			return null;
		}

		$path = $this->directory . '/' . $name;

		if ( ! is_file( $path ) ) {
			return null;
		}

		$real_dir = realpath( $this->directory );

		return false !== $real_dir && realpath( dirname( $path ) ) === $real_dir ? $path : null;
	}

	/**
	 * Absolute path for an archive that does not exist yet.
	 *
	 * @param string $name Archive filename.
	 */
	public function archive_path( string $name ): string {
		return $this->directory . '/' . sanitize_file_name( $name );
	}

	/**
	 * Workspace directory for an in-progress job.
	 *
	 * @param string $id Job identifier.
	 * @param string $kind Job kind: work or restore.
	 */
	public function workspace( string $id, string $kind = 'work' ): string {
		$prefix = 'restore' === $kind ? '.restore-' : '.work-';

		return $this->directory . '/' . $prefix . preg_replace( '/[^a-zA-Z0-9_-]/', '', $id );
	}

	/**
	 * Recursively delete a directory.
	 *
	 * @param string $directory Absolute directory.
	 */
	public function remove_tree( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			} else {
				@unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}

		@rmdir( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Remove stale job workspaces left behind by a crashed request.
	 *
	 * @param int $age Minimum age in seconds.
	 */
	public function prune_workspaces( int $age = 7200 ): void {
		$patterns = array( $this->directory . '/.work-*', $this->directory . '/.restore-*' );

		foreach ( $patterns as $pattern ) {
			foreach ( (array) glob( $pattern ) as $path ) {
				if ( is_dir( $path ) && ( time() - (int) filemtime( $path ) ) > $age ) {
					$this->remove_tree( $path );
				}
			}
		}

		// Safety snapshots outlive the restore that made them for a day, then go.
		foreach ( (array) glob( $this->directory . '/pre-restore-*.sql' ) as $path ) {
			if ( is_file( $path ) && ( time() - (int) filemtime( $path ) ) > DAY_IN_SECONDS ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}

		// A restore expands a compressed tar next to its archive; a crashed run can
		// leave that expansion (hundreds of MB) behind.
		foreach ( (array) glob( $this->directory . '/*.source.tar' ) as $path ) {
			if ( is_file( $path ) && ( time() - (int) filemtime( $path ) ) > $age ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}
}
