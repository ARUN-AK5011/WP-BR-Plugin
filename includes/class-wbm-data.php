<?php
/**
 * Data layer for the admin UI.
 *
 * Phase 1 serves deterministic dummy records so every screen can be designed,
 * reviewed and tested without a backup engine. The public method signatures
 * mirror what phase 2 will query from the backup registry table, so the views
 * do not change when real data replaces backups().
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only data provider and presentation helpers.
 */
class WBM_Data {

	/**
	 * Seconds a disk scan result stays cached.
	 */
	const SYNC_TTL = 60;

	/**
	 * Cached record set for the current request.
	 *
	 * @var array<int,array<string,mixed>>|null
	 */
	private static ?array $cache = null;

	/**
	 * Backup records, newest first, from the registry table.
	 *
	 * Archives found on disk without a registry row (a restored database, a
	 * manual copy) are imported on first read so the screens never lie about
	 * what is available.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function backups(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		if ( ! get_transient( 'wbm_disk_synced' ) ) {
			set_transient( 'wbm_disk_synced', 1, self::SYNC_TTL );
			WBM_Backups_Repository::sync_from_disk();
		}

		self::$cache = WBM_Backups_Repository::all();

		return self::$cache;
	}

	/**
	 * Drop the per-request cache, for handlers that change records.
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * Find one record by its ID.
	 *
	 * @param string $id Backup ID.
	 * @return array<string,mixed>|null
	 */
	public static function find( string $id ): ?array {
		return WBM_Backups_Repository::find( $id );
	}

	/**
	 * Manifest data for the backup details view.
	 *
	 * @param array<string,mixed> $backup Backup record.
	 * @return array<string,string>
	 */
	public static function manifest( array $backup ): array {
		$stored = (array) ( $backup['manifest'] ?? array() );

		if ( $stored ) {
			$rows = array(
				__( 'Manifest version', 'wp-backup-manager' ) => (string) ( $stored['format_version'] ?? '—' ),
				__( 'Created (UTC)', 'wp-backup-manager' ) => (string) ( $stored['created_utc'] ?? '—' ),
				__( 'WordPress version', 'wp-backup-manager' ) => (string) ( $stored['wordpress_version'] ?? '—' ),
				__( 'Plugin version', 'wp-backup-manager' ) => (string) ( $stored['plugin_version'] ?? '—' ),
				__( 'Site URL', 'wp-backup-manager' )      => (string) ( $stored['site_url'] ?? '—' ),
				__( 'Source path', 'wp-backup-manager' )   => (string) ( $stored['site_path'] ?? '—' ),
				__( 'Compression method', 'wp-backup-manager' ) => self::compression_label( (string) $backup['compression'] ),
				__( 'Components', 'wp-backup-manager' )    => implode( ', ', (array) ( $stored['scope'] ?? array() ) ),
				__( 'File count', 'wp-backup-manager' )    => number_format_i18n( (int) ( $stored['files'] ? count( (array) $stored['files'] ) : (int) $backup['files'] ) ),
				__( 'Database rows', 'wp-backup-manager' ) => number_format_i18n( (int) ( $stored['database_rows'] ?? $backup['rows'] ?? 0 ) ),
				__( 'Archive size', 'wp-backup-manager' )  => self::format_bytes( (int) $backup['size'] ),
			);

			return $rows;
		}

		return array(
			__( 'Manifest', 'wp-backup-manager' )     => __( 'Not available — this archive was recorded before its manifest was indexed.', 'wp-backup-manager' ),
			__( 'Compression method', 'wp-backup-manager' ) => self::compression_label( (string) $backup['compression'] ),
			__( 'File count', 'wp-backup-manager' )   => number_format_i18n( (int) $backup['files'] ),
			__( 'Archive size', 'wp-backup-manager' ) => self::format_bytes( (int) $backup['size'] ),
		);
	}

	/**
	 * Filtered, paginated record set for the history screen.
	 *
	 * @param array<string,mixed> $args Search, filter and paging arguments.
	 * @return array{items: array<int,array<string,mixed>>, total: int, pages: int, page: int}
	 */
	public static function query( array $args = array() ): array {
		$args = wp_parse_args(
			$args,
			array(
				'search'      => '',
				'status'      => '',
				'compression' => '',
				'type'        => '',
				'date_from'   => '',
				'date_to'     => '',
				'page'        => 1,
				'per_page'    => 10,
			)
		);

		$items = self::backups();

		if ( '' !== (string) $args['search'] ) {
			$needle = strtolower( (string) $args['search'] );
			$items  = array_filter(
				$items,
				static function ( array $backup ) use ( $needle ): bool {
					$haystack = strtolower( $backup['id'] . ' ' . $backup['filename'] . ' ' . $backup['type'] );

					return false !== strpos( $haystack, $needle );
				}
			);
		}

		foreach ( array( 'status', 'compression', 'type' ) as $key ) {
			if ( '' !== (string) $args[ $key ] ) {
				$value = (string) $args[ $key ];
				$items = array_filter(
					$items,
					static function ( array $backup ) use ( $key, $value ): bool {
						return $backup[ $key ] === $value;
					}
				);
			}
		}

		if ( '' !== (string) $args['date_from'] ) {
			$from  = (int) strtotime( (string) $args['date_from'] . ' 00:00:00' );
			$items = array_filter(
				$items,
				static function ( array $backup ) use ( $from ): bool {
					return (int) $backup['created'] >= $from;
				}
			);
		}

		if ( '' !== (string) $args['date_to'] ) {
			$to    = (int) strtotime( (string) $args['date_to'] . ' 23:59:59' );
			$items = array_filter(
				$items,
				static function ( array $backup ) use ( $to ): bool {
					return (int) $backup['created'] <= $to;
				}
			);
		}

		$items    = array_values( $items );
		$total    = count( $items );
		$per_page = max( 1, (int) $args['per_page'] );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( max( 1, (int) $args['page'] ), $pages );

		return array(
			'items' => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ),
			'total' => $total,
			'pages' => $pages,
			'page'  => $page,
		);
	}

	// QUERY_MARKER.

	// STATS_MARKER.

	/**
	 * Dashboard statistics.
	 *
	 * @return array<string,mixed>
	 */
	public static function stats(): array {
		$stats              = WBM_Backups_Repository::stats();
		$stats['scheduled'] = count( self::schedules() );

		return $stats;
	}

	/**
	 * Schedule records: stored values, seeded from the demo set on first run.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function schedules(): array {
		$stored = get_option( WBM_OPTION_SCHEDULES, null );

		return is_array( $stored ) ? array_values( $stored ) : self::seed_schedules();
	}

	/**
	 * Default schedules created on activation.
	 *
	 * None: schedules are opt-in, so a fresh install never runs unattended work
	 * the site owner did not configure.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function seed_schedules(): array {
		return array();
	}

	// SCHEDULES_MARKER.

	/**
	 * Backup scopes offered across the create, restore and schedule screens.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function scopes(): array {
		return array(
			'database'   => array(
				'label' => __( 'Database', 'wp-backup-manager' ),
				'path'  => __( 'MySQL dump', 'wp-backup-manager' ),
				'note'  => __( 'Posts, options, users, metadata and plugin tables.', 'wp-backup-manager' ),
			),
			'uploads'    => array(
				'label' => __( 'wp-content/uploads', 'wp-backup-manager' ),
				'path'  => 'wp-content/uploads/',
				'note'  => __( 'Media library files and generated image sizes.', 'wp-backup-manager' ),
			),
			'themes'     => array(
				'label' => __( 'wp-content/themes', 'wp-backup-manager' ),
				'path'  => 'wp-content/themes/',
				'note'  => __( 'All installed themes, including the active theme.', 'wp-backup-manager' ),
			),
			'plugins'    => array(
				'label' => __( 'wp-content/plugins', 'wp-backup-manager' ),
				'path'  => 'wp-content/plugins/',
				'note'  => __( 'All installed plugin directories and their files.', 'wp-backup-manager' ),
			),
			'mu-plugins' => array(
				'label' => __( 'wp-content/mu-plugins', 'wp-backup-manager' ),
				'path'  => 'wp-content/mu-plugins/',
				'note'  => __( 'Must-use plugins, which load automatically.', 'wp-backup-manager' ),
			),
			'wp-config'  => array(
				'label' => __( 'wp-config.php', 'wp-backup-manager' ),
				'path'  => 'wp-config.php',
				'note'  => __( 'Holds database credentials. Excluded from downloads by default.', 'wp-backup-manager' ),
			),
		);
	}

	/**
	 * Default exclusion patterns.
	 *
	 * @return array<int,string>
	 */
	public static function default_exclusions(): array {
		return array(
			'wp-content/cache/',
			'wp-content/upgrade/',
			'wp-content/uploads/backups/',
			'*.log',
			'*.tmp',
			'node_modules/',
		);
	}

	/**
	 * Compression methods with runtime capability information.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function compression_methods(): array {
		$capabilities = WBM_Archive::capabilities();

		return array(
			'zip'  => array(
				'label'       => __( 'ZIP (Deflate)', 'wp-backup-manager' ),
				'extension'   => $capabilities['zip_ext'] ? 'ZipArchive' : 'PharData',
				'available'   => (bool) $capabilities['zip'],
				'ratio'       => __( 'Good compression', 'wp-backup-manager' ),
				'description' => __( 'Standard archive format with broad compatibility. Any operating system or host can open the archive without extra tooling.', 'wp-backup-manager' ),
			),
			'zstd' => array(
				'label'       => __( 'Zstandard (ZSTD)', 'wp-backup-manager' ),
				'extension'   => 'zstd',
				'available'   => (bool) $capabilities['zstd'],
				'ratio'       => __( 'Best compression', 'wp-backup-manager' ),
				'description' => __( 'High-compression alternative designed to reduce backup storage requirements. Produces .tar.zst archives that need a ZSTD-capable tool to restore.', 'wp-backup-manager' ),
			),
			'xz'   => array(
				'label'       => __( 'XZ (LZMA2)', 'wp-backup-manager' ),
				'extension'   => 'xz',
				'available'   => (bool) $capabilities['xz'],
				'ratio'       => __( 'Smallest archive', 'wp-backup-manager' ),
				'description' => __( 'Slower but compresses further than ZSTD. Produces .tar.xz archives, which need an XZ-capable tool to restore.', 'wp-backup-manager' ),
			),
		);
	}

	/**
	 * Processing stages for the simulated progress interface.
	 *
	 * @return array<int,string>
	 */
	public static function stages(): array {
		return array(
			__( 'Initializing backup', 'wp-backup-manager' ),
			__( 'Exporting database', 'wp-backup-manager' ),
			__( 'Collecting WordPress files', 'wp-backup-manager' ),
			__( 'Compressing archive', 'wp-backup-manager' ),
			__( 'Generating manifest', 'wp-backup-manager' ),
			__( 'Verifying archive integrity', 'wp-backup-manager' ),
			__( 'Completing backup', 'wp-backup-manager' ),
		);
	}

	// META_MARKER.

	/**
	 * Format a byte count for display.
	 *
	 * @param int|float $bytes    Byte count.
	 * @param int       $decimals Decimal places.
	 * @return string
	 */
	public static function format_bytes( $bytes, int $decimals = 1 ): string {
		$bytes = (float) $bytes;

		if ( $bytes <= 0 ) {
			return '0 B';
		}

		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$power = min( (int) floor( log( $bytes, 1024 ) ), count( $units ) - 1 );

		return sprintf( '%.' . $decimals . 'f %s', $bytes / ( 1024 ** $power ), $units[ $power ] );
	}

	/**
	 * Human readable date in the site timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function format_date( int $timestamp ): string {
		$formatted = wp_date( 'M j, Y \a\t g:i a', $timestamp );

		return $formatted ? $formatted : '&mdash;';
	}

	/**
	 * Relative time such as "38 minutes ago".
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function time_ago( int $timestamp ): string {
		if ( $timestamp <= 0 ) {
			return __( 'Never', 'wp-backup-manager' );
		}

		return sprintf(
			/* translators: %s: human readable time difference. */
			__( '%s ago', 'wp-backup-manager' ),
			human_time_diff( $timestamp, (int) current_time( 'timestamp' ) ) // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		);
	}

	/**
	 * Status pill markup.
	 *
	 * @param string $status Status key.
	 * @return string Escaped HTML.
	 */
	public static function status_badge( string $status ): string {
		$map = array(
			'completed'  => array( __( 'Completed', 'wp-backup-manager' ), 'success' ),
			'failed'     => array( __( 'Failed', 'wp-backup-manager' ), 'danger' ),
			'running'    => array( __( 'In progress', 'wp-backup-manager' ), 'info' ),
			'verified'   => array( __( 'Verified', 'wp-backup-manager' ), 'success' ),
			'unverified' => array( __( 'Not verified', 'wp-backup-manager' ), 'warning' ),
			'enabled'    => array( __( 'Active', 'wp-backup-manager' ), 'success' ),
			'disabled'   => array( __( 'Paused', 'wp-backup-manager' ), 'neutral' ),
			'pending'    => array( __( 'Pending', 'wp-backup-manager' ), 'warning' ),
		);

		list( $label, $tone ) = $map[ $status ] ?? array( ucfirst( $status ), 'neutral' );

		return sprintf(
			'<span class="wbm-badge wbm-badge--%1$s"><span class="wbm-badge__dot" aria-hidden="true"></span>%2$s</span>',
			esc_attr( $tone ),
			esc_html( $label )
		);
	}

	/**
	 * Display label for a compression key.
	 *
	 * @param string $key Compression key.
	 * @return string
	 */
	public static function compression_label( string $key ): string {
		if ( 'zstd' === $key ) {
			return __( 'ZSTD', 'wp-backup-manager' );
		}

		if ( 'xz' === $key ) {
			return __( 'XZ', 'wp-backup-manager' );
		}

		return __( 'ZIP', 'wp-backup-manager' );
	}

	/**
	 * Whether a backup is in a state that permits restore.
	 *
	 * @param array<string,mixed> $backup Backup record.
	 * @return bool
	 */
	public static function is_restorable( array $backup ): bool {
		return 'completed' === $backup['status'];
	}
}
