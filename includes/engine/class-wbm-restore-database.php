<?php
/**
 * Restore engine: database import phase.
 *
 * Rows are imported one statement at a time through WBM_Sql_Import, never as
 * raw MySQL DDL. Each table is cleared once, then filled from the dump, so a
 * failure leaves a clear, resumable position instead of a half-dropped schema.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Trait mixed into WBM_Restore_Job.
 */
trait WBM_Restore_Database {

	/**
	 * Import the database dump in bounded steps.
	 *
	 * @param array<string,mixed> $state Restore state.
	 * @return array<string,mixed>
	 */
	private function phase_database( array $state ): array {
		$sql = trailingslashit( (string) $state['stage'] ) . 'database.sql';

		if ( ! is_file( $sql ) ) {
			return $this->after_database( $state );
		}

		// Nothing has been replaced yet: keep a way back from this point on.
		if ( empty( $state['safety'] ) ) {
			$state['safety'] = $this->snapshot_database( (string) $state['id'] );
		}

		global $wpdb;

		$handle = fopen( $sql, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $handle || 0 !== fseek( $handle, (int) $state['sql_offset'] ) ) {
			if ( $handle ) {
				fclose( $handle );
			}

			throw new RuntimeException( 'Could not resume reading the SQL dump.' );
		}

		$prefix  = (string) $wpdb->prefix;
		$cleared = (array) ( $state['cleared'] ?? array() );
		$started = microtime( true );
		$written = 0;
		$skipped = 0;
		$buffer  = (string) ( $state['sql_buffer'] ?? '' );

		try {
			while ( microtime( true ) - $started < 2.5 && $written < 500 ) {
				$line = fgets( $handle );

				if ( false === $line ) {
					break;
				}

				$trimmed = trim( $line );

				if ( '' === $trimmed || str_starts_with( $trimmed, '--' ) ) {
					$state['sql_offset'] = ftell( $handle );
					continue;
				}

				$buffer .= $trimmed . "\n";

				if ( ! $this->sql_complete( $buffer ) ) {
					continue;
				}

				$statement = trim( $buffer );
				$buffer    = '';

				// Position is advanced before the work so a crash cannot replay a statement.
				$state['sql_offset'] = ftell( $handle );

				if ( WBM_Sql_Import::is_structural( $statement ) ) {
					continue;
				}

				if ( ! WBM_Sql_Import::is_insert( $statement ) ) {
					++$skipped;
					continue;
				}

				$parsed = WBM_Sql_Import::parse_insert( $statement );

				if ( ! $parsed ) {
					++$skipped;
					continue;
				}

				$table = $this->map_table( $parsed['table'], $prefix );

				// The registry describes archives, not site content: leave it alone.
				if ( str_ends_with( $table, 'wbm_backups' ) ) {
					continue;
				}

				if ( ! in_array( $table, $cleared, true ) ) {
					$this->clear_table( $table, $prefix );
					$cleared[] = $table;
				}

				foreach ( $parsed['rows'] as $row ) {
					if ( count( $row ) !== count( $parsed['columns'] ) ) {
						++$skipped;
						continue;
					}

					if ( $this->is_own_option( $table, $parsed['columns'], $row ) ) {
						++$skipped;
						continue;
					}

					$this->import_row( $table, $parsed['columns'], $row );
					++$written;
					++$state['rows_imported'];
				}
			}

			$at_end = feof( $handle ) && '' === trim( $buffer );
		} finally {
			fclose( $handle );
		}

		$state['cleared']        = $cleared;
		$state['sql_buffer']     = $buffer;
		$state['rows_skipped']   = (int) ( $state['rows_skipped'] ?? 0 ) + $skipped;
		$state['tables_cleared'] = count( $cleared );

		if ( ! $at_end ) {
			return $state;
		}

		wp_cache_flush();

		$this->restore_environment();

		return $this->after_database( $state );
	}

	/**
	 * Whether a row belongs to this plugin rather than to the site.
	 *
	 * Restoring an archive must not delete the record of the restore in progress,
	 * nor the plugin's own configuration, so its options are left untouched.
	 *
	 * @param string                 $table   Table name.
	 * @param array<int,string>      $columns Column names.
	 * @param array<int,string|null> $row    Values in column order.
	 * @return bool
	 */
	private function is_own_option( string $table, array $columns, array $row ): bool {
		if ( ! str_ends_with( $table, 'options' ) ) {
			return false;
		}

		$index = array_search( 'option_name', $columns, true );

		if ( false === $index ) {
			return false;
		}

		$name = (string) ( $row[ $index ] ?? '' );

		return str_starts_with( $name, 'wbm_' ) || str_starts_with( $name, '_transient_wbm' ) || str_starts_with( $name, '_transient_timeout_wbm' );
	}

	/**
	 * Re-establish what the restored options table may have dropped.
	 *
	 * The dump carries the source site's cron entries and table list, so the
	 * plugin re-registers its schema, its storage guards and its own cron events
	 * before the site is handed back.
	 */
	private function restore_environment(): void {
		WBM_Backups_Repository::install();
		WBM_Storage::instance()->initialize();
		WBM_Cron::sync();
		WBM_Data::flush();
	}

	/**
	 * Map a table name from the dump onto the current prefix.
	 *
	 * @param string $table  Table name from the dump.
	 * @param string $prefix Current table prefix.
	 * @return string
	 */
	private function map_table( string $table, string $prefix ): string {
		$table = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $table );

		if ( str_starts_with( $table, $prefix ) ) {
			return $table;
		}

		// Dump made on a site with a different prefix: keep the known suffix.
		$suffixes = array( 'term_relationships', 'term_taxonomy', 'commentmeta', 'wbm_backups', 'postmeta', 'usermeta', 'termmeta', 'options', 'comments', 'posts', 'users', 'links', 'terms' );

		foreach ( $suffixes as $suffix ) {
			if ( str_ends_with( $table, $suffix ) ) {
				return $prefix . $suffix;
			}
		}

		return $table;
	}

	/**
	 * Remove the current rows of a table before it is restored.
	 *
	 * @param string $table  Table name.
	 * @param string $prefix Table prefix.
	 */
	private function clear_table( string $table, string $prefix ): void {
		global $wpdb;

		if ( ! str_starts_with( $table, $prefix ) || ! in_array( $table, WBM_Database::tables(), true ) ) {
			return;
		}

		// Options owned by this plugin survive: the restore run itself is recorded in
		// one of them, and its settings are never taken from an archive.
		if ( str_ends_with( $table, 'options' ) ) {
			$names = (array) $wpdb->get_col( "SELECT option_name FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$keep  = array();

			foreach ( $names as $name ) {
				$name = (string) $name;

				if ( str_starts_with( $name, 'wbm_' ) || str_contains( $name, '_wbm_' ) ) {
					$keep[] = $name;
				}
			}

			if ( ! $keep ) {
				$wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

				return;
			}

			$placeholders = implode( ',', array_fill( 0, count( $keep ), '%s' ) );

			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$wpdb->prepare( "DELETE FROM `{$table}` WHERE option_name NOT IN ({$placeholders})", $keep )
			);

			return;
		}

		$wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Write a safety snapshot of the current database before it is replaced.
	 *
	 * A restore that fails halfway must never leave the site without a way back,
	 * so the live tables are dumped into the backup directory first. The file is
	 * removed after a successful restore and kept when the restore fails.
	 *
	 * @param string $id Restore ID.
	 * @return string Path of the snapshot file, or an empty string.
	 */
	protected function snapshot_database( string $id ): string {
		$storage = WBM_Storage::instance();
		$file    = trailingslashit( $storage->directory() ) . 'pre-restore-' . sanitize_file_name( $id ) . '.sql';
		$header  = "-- WP Backup Manager pre-restore snapshot\n-- Created: " . gmdate( 'c' ) . "\n";

		if ( false === file_put_contents( $file, $header ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return '';
		}

		foreach ( WBM_Database::tables() as $table ) {
			$offset = 0;

			do {
				$result  = WBM_Database::write_batch( $file, $table, $offset, 500 );
				$offset += (int) $result['count'];
			} while ( ! $result['done'] );
		}

		@chmod( $file, 0640 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return $file;
	}

	/**
	 * Insert a single row, preferring REPLACE so duplicate keys do not abort a run.
	 *
	 * @param string                 $table   Table name.
	 * @param array<int,string>      $columns Column names.
	 * @param array<int,string|null> $row   Values in column order.
	 */
	private function import_row( string $table, array $columns, array $row ): void {
		global $wpdb;

		$data = array();

		foreach ( $columns as $index => $column ) {
			$data[ $column ] = $row[ $index ] ?? null;
		}

		$suppress = $wpdb->suppress_errors( true );
		$result   = $wpdb->insert( $table, $data );

		if ( false === $result ) {
			$wpdb->replace( $table, $data );
		}

		$wpdb->suppress_errors( $suppress );
	}
}
