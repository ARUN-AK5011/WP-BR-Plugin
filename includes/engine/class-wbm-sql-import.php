<?php
/**
 * SQL dump parser used by the restore engine.
 *
 * The backup writer emits a portable, MySQL-flavoured dump: structure
 * statements per table (`DROP TABLE`, `CREATE TABLE`) followed by row-level
 * `INSERT` statements. This parser classifies those statements and turns
 * inserts into column/value pairs so rows can be restored one at a time.
 *
 * Row-by-row import matters: it works on MySQL, MariaDB and on SQLite-backed
 * local sites where a raw `CREATE TABLE ... ENGINE=InnoDB` cannot be replayed.
 * Structure is never taken from the dump — only data is — so a restore cannot
 * drop a table it does not understand.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Statement classification and INSERT parsing.
 */
final class WBM_Sql_Import {

	/**
	 * MySQL escape sequences mapped to their byte.
	 *
	 * @var array<string,string>
	 */
	const ESCAPES = array(
		'0'  => "\0",
		'b'  => "\x08",
		'n'  => "\n",
		'r'  => "\r",
		't'  => "\t",
		'Z'  => "\x1a",
		'\\' => '\\',
		'%'  => '%',
		'_'  => '_',
	);

	/**
	 * Whether a statement is structural and must be skipped on restore.
	 *
	 * @param string $sql Statement.
	 * @return bool
	 */
	public static function is_structural( string $sql ): bool {
		$head = strtoupper( ltrim( $sql ) );

		foreach ( array( 'DROP ', 'CREATE ', 'ALTER ', 'SET ', 'LOCK ', 'UNLOCK ', 'TRUNCATE ', 'START ', 'COMMIT', 'DELIMITER', '/*!' ) as $prefix ) {
			if ( str_starts_with( $head, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a statement adds rows.
	 *
	 * @param string $sql Statement.
	 * @return bool
	 */
	public static function is_insert( string $sql ): bool {
		return 0 === stripos( ltrim( $sql ), 'INSERT INTO' );
	}

	/**
	 * Extract table, columns and rows from an INSERT statement.
	 *
	 * @param string $sql Statement.
	 * @return array{table:string,columns:array<int,string>,rows:array<int,array<int,string|null>>}|null
	 */
	public static function parse_insert( string $sql ): ?array {
		if ( ! preg_match( '/^\s*INSERT\s+INTO\s+`?([A-Za-z0-9_]+)`?\s*\(([^)]*)\)\s*VALUES\s*/i', $sql, $match ) ) {
			return null;
		}

		$columns = array();

		foreach ( explode( ',', $match[2] ) as $column ) {
			$columns[] = trim( trim( $column ), '`' );
		}

		$rows = self::parse_tuples( $sql, strlen( $match[0] ) );

		if ( ! $rows ) {
			return null;
		}

		return array(
			'table'   => $match[1],
			'columns' => $columns,
			'rows'    => $rows,
		);
	}

	/**
	 * Parse a list of `( value, ... )` tuples starting at an offset.
	 *
	 * @param string $sql    Statement.
	 * @param int    $offset Start offset, just after VALUES.
	 * @return array<int,array<int,string|null>>
	 */
	private static function parse_tuples( string $sql, int $offset ): array {
		$rows   = array();
		$length = strlen( $sql );

		while ( $offset < $length ) {
			$char = $sql[ $offset ];

			if ( ';' === $char ) {
				break;
			}

			if ( '(' !== $char ) {
				++$offset;
				continue;
			}

			++$offset;
			$row = array();

			while ( $offset < $length ) {
				$offset += strspn( $sql, " \t\n\r", $offset );

				if ( $offset >= $length ) {
					break;
				}

				$char = $sql[ $offset ];

				if ( ')' === $char ) {
					++$offset;
					break;
				}

				if ( ',' === $char ) {
					++$offset;
					continue;
				}

				if ( "'" === $char ) {
					list( $value, $offset ) = self::read_string( $sql, $offset );
					$row[]                  = $value;
					continue;
				}

				$token_length = strcspn( $sql, ',)', $offset );
				$literal      = trim( substr( $sql, $offset, $token_length ) );

				$row[]   = ( 'NULL' === strtoupper( $literal ) ) ? null : $literal;
				$offset += $token_length;
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Read a quoted string, resolving MySQL escapes.
	 *
	 * @param string $sql    Statement.
	 * @param int    $offset Offset of the opening quote.
	 * @return array{0:string,1:int} Value and the offset just past the closing quote.
	 */
	private static function read_string( string $sql, int $offset ): array {
		$length = strlen( $sql );
		$value  = '';
		++$offset;

		while ( $offset < $length ) {
			$char = $sql[ $offset ];

			if ( '\\' === $char && $offset + 1 < $length ) {
				$next    = $sql[ $offset + 1 ];
				$value  .= ( "'" === $next || '"' === $next ) ? $next : ( self::ESCAPES[ $next ] ?? $next );
				$offset += 2;
				continue;
			}

			if ( "'" === $char ) {
				if ( $offset + 1 < $length && "'" === $sql[ $offset + 1 ] ) {
					$value  .= "'";
					$offset += 2;
					continue;
				}

				++$offset;
				break;
			}

			$value .= $char;
			++$offset;
		}

		return array( $value, $offset );
	}
}
