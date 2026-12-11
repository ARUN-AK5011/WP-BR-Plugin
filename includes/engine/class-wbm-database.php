<?php
/**
 * Incremental SQL export helpers.
 *
 * The dump is written in resumable batches: one statement pair per table
 * (DROP + CREATE) followed by batched INSERTs, so a slow or huge table never
 * has to fit into a single request. Output is MySQL-flavoured, which is also
 * what Studio's SQLite layer accepts and translates.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Exception messages are operator diagnostics rendered as text by the admin and WP-CLI; nothing in this class echoes markup.

/**
 * Table discovery and batched SQL export.
 */
final class WBM_Database {

	/**
	 * List exportable tables.
	 *
	 * @return array<int,string>
	 */
	public static function tables(): array {
		global $wpdb;

		$tables = $wpdb->get_col( 'SHOW TABLES' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $wpdb->last_error || ! is_array( $tables ) || ! $tables ) {
			// SQLite-backed installations that do not translate SHOW TABLES.
			$wpdb->last_error = '';
			$tables           = $wpdb->get_col( 'SELECT name FROM sqlite_master WHERE type = "table"' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		$tables = array_values(
			array_filter(
				(array) $tables,
				static function ( $table ): bool {
					return is_string( $table )
						&& preg_match( '/\A[a-zA-Z0-9_]+\z/', $table )
						&& ! str_starts_with( $table, 'sqlite_' );
				}
			)
		);

		$prefix = $wpdb->prefix;

		usort(
			$tables,
			static function ( string $a, string $b ) use ( $prefix ): int {
				// WordPress core tables first so a fresh restore has its base schema.
				$a_core = str_starts_with( $a, $prefix ) && ! str_starts_with( $a, $prefix . 'wbm_' );
				$b_core = str_starts_with( $b, $prefix ) && ! str_starts_with( $b, $prefix . 'wbm_' );

				if ( $a_core !== $b_core ) {
					return $a_core ? -1 : 1;
				}

				return strcmp( $a, $b );
			}
		);

		return $tables;
	}

	/**
	 * Append one batch of rows for a table to the dump file.
	 *
	 * @param string $file   Dump file path.
	 * @param string $table  Table name.
	 * @param int    $offset Row offset.
	 * @param int    $limit  Rows per batch.
	 * @return array{count:int,done:bool}
	 */
	public static function write_batch( string $file, string $table, int $offset, int $limit = 250 ): array {
		global $wpdb;

		if ( 0 === $offset ) {
			$statement = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( ! is_array( $statement ) || empty( $statement[1] ) ) {
				throw new RuntimeException( 'Could not read the schema for table ' . sanitize_text_field( $table ) . '.' );
			}

			$header = "\n--\n-- Table structure for `{$table}`\n--\n"
				. "DROP TABLE IF EXISTS `{$table}`;\n"
				. $statement[1] . ";\n"
				. "\n--\n-- Rows for `{$table}`\n--\n";

			file_put_contents( $file, $header, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Could not export rows from ' . sanitize_text_field( $table ) . ': ' . sanitize_text_field( $wpdb->last_error ) );
		}

		$rows = is_array( $rows ) ? $rows : array();

		if ( $rows ) {
			$columns = array_map(
				static fn( $column ): string => '`' . str_replace( '`', '``', (string) $column ) . '`',
				array_keys( $rows[0] )
			);

			$lines = '';

			foreach ( $rows as $row ) {
				$values = array();

				foreach ( $row as $value ) {
					$values[] = null === $value ? 'NULL' : "'" . self::escape( (string) $value ) . "'";
				}

				$lines .= 'INSERT INTO `' . $table . '` (' . implode( ',', $columns ) . ') VALUES (' . implode( ',', $values ) . ");\n";
			}

			file_put_contents( $file, $lines, FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return array(
			'count' => count( $rows ),
			'done'  => count( $rows ) < $limit,
		);
	}

	/**
	 * Total row count across tables, for the manifest and the UI summary.
	 *
	 * @param array<int,string> $tables Tables to count.
	 */
	public static function count_rows( array $tables ): int {
		global $wpdb;

		$total = 0;

		foreach ( $tables as $table ) {
			$count  = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$total += (int) $count;
		}

		return $total;
	}

	/**
	 * Escape a value for a SQL string literal.
	 *
	 * @param string $value Raw value.
	 */
	private static function escape( string $value ): string {
		global $wpdb;

		if ( method_exists( $wpdb, '_real_escape' ) ) {
			return $wpdb->_real_escape( $value );
		}

		return str_replace( array( '\\', "'", "\n", "\r", "\x1a" ), array( '\\\\', "\\'", '\\n', '\\r', '\\Z' ), $value );
	}
}
