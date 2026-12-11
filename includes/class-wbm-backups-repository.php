<?php
/**
 * Backup registry — the persistent index behind every screen.
 *
 * Archives live on disk, but the admin UI needs fast filtering, paging and
 * statistics, so each run writes a row here: first as `running` with live
 * progress, then as `completed` or `failed`. Rows are keyed by a public
 * `backup_id` and by the internal `job_id` used by the worker.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * CRUD and queries for the backup registry table.
 */
class WBM_Backups_Repository {

	/**
	 * Table name without the prefix.
	 */
	const TABLE = 'wbm_backups';

	/**
	 * Fully qualified table name.
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create or upgrade the registry table.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			backup_id varchar(48) NOT NULL,
			job_id varchar(64) NOT NULL DEFAULT '',
			filename varchar(191) NOT NULL DEFAULT '',
			created bigint(20) NOT NULL DEFAULT 0,
			updated bigint(20) NOT NULL DEFAULT 0,
			size bigint(20) NOT NULL DEFAULT 0,
			compression varchar(10) NOT NULL DEFAULT 'zip',
			pack_type varchar(20) NOT NULL DEFAULT 'manual',
			status varchar(20) NOT NULL DEFAULT 'running',
			integrity varchar(20) NOT NULL DEFAULT 'unverified',
			files_count int(11) NOT NULL DEFAULT 0,
			rows_count int(11) NOT NULL DEFAULT 0,
			duration int(11) NOT NULL DEFAULT 0,
			progress tinyint(4) NOT NULL DEFAULT 0,
			stage varchar(48) NOT NULL DEFAULT '',
			user_id bigint(20) NOT NULL DEFAULT 0,
			author varchar(120) NOT NULL DEFAULT '',
			storage varchar(160) NOT NULL DEFAULT 'local',
			scope text NULL,
			manifest longtext NULL,
			notices text NULL,
			error text NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY backup_id (backup_id),
			KEY status (status),
			KEY created (created),
			KEY job_id (job_id)
		) {$collate};";

		dbDelta( $sql );

		// Rows left mid-flight by a crashed request would block new jobs forever.
		self::reap_stale();
	}

	/**
	 * Mark jobs that stopped updating as failed.
	 *
	 * @param int $age Seconds without an update before a job counts as stale.
	 */
	public static function reap_stale( int $age = 1800 ): void {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET status = 'failed', error = %s, progress = 100 WHERE status = 'running' AND updated < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				__( 'The backup run stopped responding and was marked as interrupted. No archive was written.', 'wp-backup-manager' ),
				time() - $age
			)
		);
	}

	/**
	 * Insert a registry row for a job that just started.
	 *
	 * @param array<string,mixed> $data Row values.
	 * @return int Insert ID, or 0 on failure.
	 */
	public static function insert( array $data ): int {
		global $wpdb;

		$now = time();
		$row = wp_parse_args(
			$data,
			array(
				'backup_id'   => 'bkp-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false ),
				'job_id'      => '',
				'filename'    => '',
				'created'     => $now,
				'updated'     => $now,
				'size'        => 0,
				'compression' => 'zip',
				'pack_type'   => 'manual',
				'status'      => 'running',
				'integrity'   => 'unverified',
				'files_count' => 0,
				'rows_count'  => 0,
				'duration'    => 0,
				'progress'    => 0,
				'stage'       => '',
				'user_id'     => get_current_user_id(),
				'author'      => wp_get_current_user()->user_login,
				'storage'     => 'local',
				'scope'       => (string) wp_json_encode( array() ),
				'manifest'    => '',
				'notices'     => '',
				'error'       => '',
			)
		);

		$row['updated'] = $now;

		if ( ! is_string( $row['scope'] ) ) {
			$row['scope'] = (string) wp_json_encode( (array) $row['scope'] );
		}

		$inserted = $wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		return false === $inserted ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Update the run row owned by a job.
	 *
	 * @param string              $job_id Job identifier.
	 * @param array<string,mixed> $data   Column values.
	 */
	public static function update_by_job( string $job_id, array $data ): void {
		global $wpdb;

		if ( '' === $job_id ) {
			return;
		}

		$data['updated'] = time();

		if ( isset( $data['scope'] ) && ! is_string( $data['scope'] ) ) {
			$data['scope'] = (string) wp_json_encode( (array) $data['scope'] );
		}

		$wpdb->update( self::table(), $data, array( 'job_id' => $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Find one row by public backup ID.
	 *
	 * @param string $backup_id Public backup ID.
	 * @return array<string,mixed>|null Formatted record.
	 */
	public static function find( string $backup_id ): ?array {
		global $wpdb;

		$backup_id = sanitize_text_field( $backup_id );

		if ( '' === $backup_id ) {
			return null;
		}

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE backup_id = %s LIMIT 1', $backup_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return is_array( $row ) ? self::format( $row ) : null;
	}

	/**
	 * Row currently marked as running, if any.
	 *
	 * @return array<string,mixed>|null Formatted record.
	 */
	public static function running(): ?array {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT * FROM ' . self::table() . " WHERE status = 'running' ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return is_array( $row ) ? self::format( $row ) : null;
	}

	/**
	 * All records, newest first.
	 *
	 * @param int $limit Maximum rows, 0 for no limit.
	 * @return array<int,array<string,mixed>>
	 */
	public static function all( int $limit = 0 ): array {
		global $wpdb;

		$sql = 'SELECT * FROM ' . self::table() . ' ORDER BY created DESC, id DESC'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $limit > 0 ) {
			$sql = $wpdb->prepare( $sql . ' LIMIT %d', $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( __CLASS__, 'format' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Filtered, paged query used by the history table.
	 *
	 * @param array<string,mixed> $args Query arguments.
	 * @return array{items:array<int,array<string,mixed>>,total:int,pages:int,page:int}
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;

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

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== (string) $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(backup_id LIKE %s OR filename LIKE %s OR pack_type LIKE %s)'; // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		foreach ( array(
			'status'      => 'status',
			'compression' => 'compression',
			'type'        => 'pack_type',
		) as $arg => $column ) {
			if ( '' === (string) $args[ $arg ] ) {
				continue;
			}

			$where[]  = $column . ' = %s';
			$params[] = (string) $args[ $arg ];
		}

		if ( '' !== (string) $args['date_from'] ) {
			$where[]  = 'created >= %d';
			$params[] = (int) strtotime( (string) $args['date_from'] . ' 00:00:00' );
		}

		if ( '' !== (string) $args['date_to'] ) {
			$where[]  = 'created <= %d';
			$params[] = (int) strtotime( (string) $args['date_to'] . ' 23:59:59' );
		}

		$clause    = implode( ' AND ', $where );
		$per_page  = max( 1, (int) $args['per_page'] );
		$count_sql = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $clause; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$pages = max( 1, (int) ceil( $total / $per_page ) );
		$page  = min( max( 1, (int) $args['page'] ), $pages );

		$list_sql = 'SELECT * FROM ' . self::table() . ' WHERE ' . $clause . ' ORDER BY created DESC, id DESC LIMIT %d OFFSET %d'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$list_p   = array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) );
		$rows     = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_p ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items' => array_map( array( __CLASS__, 'format' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
			'pages' => $pages,
			'page'  => $page,
		);
	}

	/**
	 * Dashboard statistics computed from the registry and the disk.
	 *
	 * @return array<string,mixed>
	 */
	public static function stats(): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT status, size, created FROM ' . self::table(), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		$used     = 0;
		$archives = 0;
		$failed   = 0;
		$last     = 0;

		foreach ( (array) $rows as $row ) {
			if ( 'failed' === $row['status'] ) {
				++$failed;
				continue;
			}

			$used     += (int) $row['size'];
			$archives += 'completed' === $row['status'] ? 1 : 0;
			$last      = max( $last, (int) $row['created'] );
		}

		$free  = WBM_Storage::instance()->free_space();
		$quota = max( $used + $free, 1 );

		return array(
			'total'     => is_array( $rows ) ? count( $rows ) : 0,
			'used'      => $used,
			'last'      => $last,
			'scheduled' => count( WBM_Data::schedules() ),
			'archives'  => $archives,
			'quota'     => $quota,
			'available' => $free,
			'percent'   => round( min( 100, ( $used / $quota ) * 100 ), 1 ),
			'failed'    => $failed,
		);
	}

	/**
	 * Delete a registry row.
	 *
	 * @param string $backup_id Public backup ID.
	 * @return bool
	 */
	public static function delete( string $backup_id ): bool {
		global $wpdb;

		$deleted = $wpdb->delete( self::table(), array( 'backup_id' => sanitize_text_field( $backup_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return false !== $deleted && $deleted > 0;
	}

	/**
	 * Record the integrity verdict for a backup.
	 *
	 * @param string $backup_id Backup ID.
	 * @param string $integrity verified|failed|unverified.
	 */
	public static function update_integrity( string $backup_id, string $integrity ): void {
		global $wpdb;

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::table(),
			array(
				'integrity' => sanitize_key( $integrity ),
				'updated'   => time(),
			),
			array( 'backup_id' => sanitize_text_field( $backup_id ) )
		);
	}

	/**
	 * Shape a database row into the record the views consume.
	 *
	 * @param array<string,mixed> $row Raw row.
	 * @return array<string,mixed> Record.
	 */
	public static function format( array $row ): array {
		$pack_type = (string) ( $row['pack_type'] ?? 'manual' );
		$storage   = (string) ( $row['storage'] ?? 'local' );
		$manifest  = json_decode( (string) ( $row['manifest'] ?? '' ), true );
		$scope     = json_decode( (string) ( $row['scope'] ?? '' ), true );

		return array(
			'db_id'         => (int) ( $row['id'] ?? 0 ),
			'id'            => (string) ( $row['backup_id'] ?? '' ),
			'job_id'        => (string) ( $row['job_id'] ?? '' ),
			'filename'      => (string) ( $row['filename'] ?? '' ),
			'created'       => (int) ( $row['created'] ?? 0 ),
			'size'          => (int) ( $row['size'] ?? 0 ),
			'compression'   => (string) ( $row['compression'] ?? 'zip' ),
			'type'          => self::type_label( $pack_type ),
			'type_key'      => $pack_type,
			'type_label'    => self::type_label( $pack_type ),
			'status'        => (string) ( $row['status'] ?? 'running' ),
			'integrity'     => (string) ( $row['integrity'] ?? 'unverified' ),
			'files'         => (int) ( $row['files_count'] ?? 0 ),
			'rows'          => (int) ( $row['rows_count'] ?? 0 ),
			'duration'      => (int) ( $row['duration'] ?? 0 ),
			'progress'      => (int) ( $row['progress'] ?? 0 ),
			'stage'         => (string) ( $row['stage'] ?? '' ),
			'author'        => (string) ( $row['author'] ?? '' ),
			'error'         => (string) ( $row['error'] ?? '' ),
			'notices'       => (string) ( $row['notices'] ?? '' ),
			'storage'       => 'local' === strtolower( $storage ) ? 'Local' : $storage,
			'storage_label' => 0 === strpos( $storage, 's3://' ) ? $storage : __( 'Local storage', 'wp-backup-manager' ),
			'scope'         => is_array( $scope ) ? $scope : array(),
			'manifest'      => is_array( $manifest ) ? $manifest : array(),
		);
	}

	/**
	 * Human label for a backup type slug.
	 *
	 * @param string $type Type slug.
	 */
	public static function type_label( string $type ): string {
		$map = array(
			'manual'     => __( 'Manual', 'wp-backup-manager' ),
			'scheduled'  => __( 'Scheduled', 'wp-backup-manager' ),
			'pre-update' => __( 'Pre-update', 'wp-backup-manager' ),
		);

		return $map[ $type ] ?? ucfirst( $type );
	}

	/**
	 * Import archives found on disk that have no registry row yet.
	 *
	 * Runs when the storage directory is first seen, after a manual upload, or
	 * when the registry was cleared — never on every request.
	 *
	 * @return int Number of rows created.
	 */
	public static function sync_from_disk(): int {
		global $wpdb;

		$storage  = WBM_Storage::instance();
		$known    = self::filenames();
		$imported = 0;

		foreach ( $storage->list_archives() as $archive ) {
			if ( in_array( $archive['name'], $known, true ) ) {
				// A row can be left unfinished by a request that died after the archive
				// was written: a readable archive means the run did produce a backup.
				self::reconcile( $archive['name'], $archive['size'] );

				continue;
			}

			$manifest  = array();
			$integrity = 'unverified';

			try {
				$manifest  = WBM_Archive::read_manifest( $archive['path'] );
				$integrity = 'verified';
			} catch ( Throwable $error ) {
				$manifest = array();
			}

			self::insert(
				array(
					'backup_id'   => self::id_from_filename( $archive['name'] ),
					'filename'    => $archive['name'],
					'created'     => $archive['modified'],
					'updated'     => $archive['modified'],
					'size'        => $archive['size'],
					'compression' => WBM_Archive::method_from_filename( $archive['name'] ),
					'pack_type'   => (string) ( $manifest['type'] ?? 'manual' ),
					'status'      => 'completed',
					'integrity'   => $integrity,
					'files_count' => isset( $manifest['files'] ) ? count( (array) $manifest['files'] ) : 0,
					'rows_count'  => (int) ( $manifest['database_rows'] ?? 0 ),
					'duration'    => (int) ( $manifest['duration'] ?? 0 ),
					'progress'    => 100,
					'author'      => (string) ( $manifest['author'] ?? 'system' ),
					'scope'       => (array) ( $manifest['scope'] ?? array() ),
					'manifest'    => (string) wp_json_encode( $manifest ),
				)
			);

			++$imported;
		}

		return $imported;
	}

	/**
	 * Align a registry row with the archive that is actually on disk.
	 *
	 * A run can write its archive and die before recording the outcome. When the
	 * file exists and its manifest reads, the row is repaired instead of being
	 * left as a failed backup with a zero size.
	 *
	 * @param string $filename Archive file name.
	 * @param int    $size     Size on disk in bytes.
	 */
	private static function reconcile( string $filename, int $size ): void {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE filename = %s', $filename ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		if ( ! is_array( $row ) || 'completed' === (string) $row['status'] ) {
			return;
		}

		$path = WBM_Storage::instance()->archive_path( $filename );

		if ( '' === $path || ! is_file( $path ) ) {
			return;
		}

		try {
			$manifest = WBM_Archive::read_manifest( $path );
		} catch ( Throwable $error ) {
			return;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::table(),
			array(
				'status'      => 'completed',
				'error'       => '',
				'progress'    => 100,
				'size'        => $size,
				'integrity'   => 'verified',
				'files_count' => count( (array) ( $manifest['files'] ?? array() ) ),
				'rows_count'  => (int) ( $manifest['database_rows'] ?? 0 ),
				'manifest'    => (string) wp_json_encode( $manifest ),
				'updated'     => time(),
			),
			array( 'id' => (int) $row['id'] )
		);
	}

	/**
	 * Filenames already indexed.
	 *
	 * @return array<int,string>
	 */
	public static function filenames(): array {
		global $wpdb;

		$names = $wpdb->get_col( 'SELECT filename FROM ' . self::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'strval', (array) $names );
	}

	/**
	 * Derive a stable public ID from an archive filename.
	 *
	 * @param string $filename Archive filename.
	 */
	private static function id_from_filename( string $filename ): string {
		$base = (string) preg_replace( '/\.(?:zip|tar\.zst)$/', '', $filename );
		$base = (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $base );

		return 'bkp-' . trim( $base, '-' );
	}
}
