<?php
/**
 * Disk-backed, resumable file inventory.
 *
 * A full site scan does not fit in one PHP request, so the walk is queued on
 * disk: directories are appended to a queue file, files to a second one, and
 * each engine step consumes a bounded batch and remembers its offsets. The same
 * queue file is later replayed to feed the archive writer, so the worker never
 * holds a file list in memory.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resumable inventory of the files a backup will contain.
 */
final class WBM_Inventory {

	/**
	 * Patterns that are always skipped, whatever the UI sends.
	 *
	 * @return array<int,string>
	 */
	public static function built_in_exclusions(): array {
		$patterns = array(
			'.git/',
			'node_modules/',
			'wp-content/cache/',
			'wp-content/upgrade/',
			'wp-content/ai1wm-backups/',
			'*.log',
			'*.tmp',
			'*.part',
			'.DS_Store',
			'Thumbs.db',
		);

		$storage = WBM_Storage::instance();
		$root    = trailingslashit( wp_normalize_path( ABSPATH ) );
		$dir     = trailingslashit( wp_normalize_path( $storage->directory() ) );

		if ( 0 === strpos( $dir, $root ) ) {
			$patterns[] = trim( substr( $dir, strlen( $root ) ), '/' ) . '/';
		}

		return $patterns;
	}

	/**
	 * Create the queue files for a job.
	 *
	 * @param string               $work     Workspace directory.
	 * @param array<string,string> $roots    Map of archive entry prefix => source path.
	 * @param array<int,string>    $patterns Exclude patterns.
	 * @return array<string,mixed> Inventory state.
	 */
	public static function initialize( string $work, array $roots, array $patterns = array() ): array {
		$directories = trailingslashit( $work ) . 'directories.queue';
		$files       = trailingslashit( $work ) . 'files.queue';
		$checksums   = trailingslashit( $work ) . 'checksums.queue';

		if ( ! wp_mkdir_p( $work ) ) {
			throw new RuntimeException( 'Could not create the temporary backup workspace.' );
		}

		foreach ( array( $directories, $files, $checksums ) as $queue ) {
			if ( false === file_put_contents( $queue, '' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				throw new RuntimeException( 'Could not create the disk-backed backup inventory.' );
			}
		}

		$file_lines = 0;

		foreach ( $roots as $entry => $source ) {
			if ( is_dir( $source ) ) {
				self::append(
					$directories,
					array(
						'source' => $source,
						'entry'  => $entry,
					)
				);
			} elseif ( is_file( $source ) ) {
				if ( ! self::excluded( $entry, $patterns ) ) {
					self::append(
						$files,
						array(
							'source' => $source,
							'entry'  => $entry,
						)
					);
					++$file_lines;
				}
			}
		}

		return array(
			'directory_queue'   => $directories,
			'file_queue'        => $files,
			'checksum_queue'    => $checksums,
			'directory_offset'  => 0,
			'current_directory' => null,
			'entry_offset'      => 0,
			'file_offset'       => 0,
			'file_lines'        => $file_lines,
			'file_count'        => $file_lines,
			'excluded_count'    => 0,
			'inventory_done'    => false,
			'exclude_patterns'  => array_values( $patterns ),
		);
	}

	/**
	 * Walk a bounded batch of directory entries.
	 *
	 * @param array<string,mixed> $state    Job state, updated in place.
	 * @param int                 $limit    Maximum entries to inspect.
	 * @return bool True once the directory queue is exhausted.
	 */
	public static function scan_batch( array &$state, int $limit = 250 ): bool {
		$processed = 0;

		while ( $processed < $limit ) {
			if ( null === $state['current_directory'] ) {
				$next = self::read_line( (string) $state['directory_queue'], (int) $state['directory_offset'] );

				if ( null === $next ) {
					$state['inventory_done'] = true;

					return true;
				}

				$state['current_directory'] = $next['item'];
				$state['directory_offset']  = $next['next'];
				$state['entry_offset']      = 0;
			}

			$current = $state['current_directory'];
			$handle  = @opendir( $current['source'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( ! $handle ) {
				// A directory the web user cannot read is recorded and skipped.
				$state['current_directory'] = null;
				$state['entry_offset']      = 0;
				continue;
			}

			$seen = 0;

			while ( $seen < (int) $state['entry_offset'] ) {
				$name = readdir( $handle );

				if ( false === $name ) {
					break;
				}

				if ( '.' !== $name && '..' !== $name ) {
					++$seen;
				}
			}

			$exhausted = false;

			while ( $processed < $limit ) {
				$name = readdir( $handle );

				if ( false === $name ) {
					$exhausted = true;
					break;
				}

				if ( '.' === $name || '..' === $name ) {
					continue;
				}

				++$seen;
				++$processed;

				$source = trailingslashit( $current['source'] ) . $name;
				$entry  = trailingslashit( $current['entry'] ) . $name;

				if ( is_link( $source ) ) {
					continue;
				}

				if ( self::excluded( $entry, (array) ( $state['exclude_patterns'] ?? array() ) ) ) {
					++$state['excluded_count'];
					continue;
				}

				if ( is_dir( $source ) ) {
					self::append(
						(string) $state['directory_queue'],
						array(
							'source' => $source,
							'entry'  => $entry,
						)
					);
				} elseif ( is_file( $source ) ) {
					self::append(
						(string) $state['file_queue'],
						array(
							'source' => $source,
							'entry'  => $entry,
						)
					);
					++$state['file_lines'];
					$state['file_count'] = $state['file_lines'];
				}
			}

			closedir( $handle );

			if ( $exhausted ) {
				$state['current_directory'] = null;
				$state['entry_offset']      = 0;
			} else {
				$state['entry_offset'] = $seen;
			}
		}

		return false;
	}

	/**
	 * Next file queued for checksumming and archiving.
	 *
	 * @param array<string,mixed> $state Job state, updated in place.
	 * @return array<string,string>|null Item with entry and source keys.
	 */
	public static function next_file( array &$state ): ?array {
		$next = self::read_line( (string) $state['file_queue'], (int) $state['file_offset'] );

		if ( null === $next ) {
			return null;
		}

		$state['file_offset'] = $next['next'];

		return $next['item'];
	}

	/**
	 * Replay the file queue for the archive writer.
	 *
	 * @param string $queue Queue file path.
	 * @return Generator<string,string> Archive entry => absolute source path.
	 */
	public static function entries( string $queue ): Generator {
		$handle = fopen( $queue, 'rb' );

		if ( ! $handle ) {
			throw new RuntimeException( 'Could not read the file inventory.' );
		}

		try {
			while ( true ) {
				$line = fgets( $handle );

				if ( false === $line ) {
					break;
				}

				$item = json_decode( $line, true );

				if ( is_array( $item ) && isset( $item['entry'], $item['source'] ) ) {
					yield $item['entry'] => $item['source'];
				}
			}
		} finally {
			fclose( $handle );
		}
	}

	/**
	 * Record a checksum for one archive entry.
	 *
	 * @param string              $queue    Checksum queue path.
	 * @param string              $entry    Archive entry.
	 * @param string|array<mixed> $checksum Hash or chunked hash record.
	 */
	public static function append_checksum( string $queue, string $entry, $checksum ): void {
		self::append(
			$queue,
			array(
				'entry'    => $entry,
				'checksum' => $checksum,
			)
		);
	}

	/**
	 * Read the recorded checksums keyed by archive entry.
	 *
	 * @param string $queue Checksum queue path.
	 * @return array<string,string|array<mixed>>
	 */
	public static function checksums( string $queue ): array {
		$result = array();
		$handle = fopen( $queue, 'rb' );

		if ( ! $handle ) {
			throw new RuntimeException( 'Could not read the checksum inventory.' );
		}

		try {
			while ( true ) {
				$line = fgets( $handle );

				if ( false === $line ) {
					break;
				}

				$item = json_decode( $line, true );

				if ( is_array( $item ) && isset( $item['entry'], $item['checksum'] ) ) {
					$result[ $item['entry'] ] = $item['checksum'];
				}
			}
		} finally {
			fclose( $handle );
		}

		return $result;
	}

	/**
	 * Whether an archive entry matches any exclusion pattern.
	 *
	 * Patterns are forgiving: `wp-content/cache/` excludes that directory at any
	 * depth, `*.log` excludes the extension anywhere, and a pattern containing a
	 * slash is matched against the full entry path.
	 *
	 * @param string            $entry    Archive entry path.
	 * @param array<int,string> $patterns User patterns.
	 */
	public static function excluded( string $entry, array $patterns ): bool {
		foreach ( array_merge( self::built_in_exclusions(), $patterns ) as $pattern ) {
			if ( self::matches( $entry, (string) $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Match one entry against one pattern.
	 *
	 * @param string $entry   Archive entry path.
	 * @param string $pattern Raw pattern.
	 */
	private static function matches( string $entry, string $pattern ): bool {
		$pattern = trim( str_replace( '\\', '/', $pattern ) );

		if ( '' === $pattern ) {
			return false;
		}

		$pattern = ltrim( $pattern, '/' );
		$entry   = ltrim( $entry, '/' );

		// Directory form: "wp-content/cache/" excludes everything beneath it,
		// and a bare "cache/" also excludes that directory at any depth.
		if ( str_ends_with( $pattern, '/' ) ) {
			$directory = rtrim( $pattern, '/' );

			if ( 0 === strpos( $entry, $directory . '/' ) ) {
				return true;
			}

			// A relative directory pattern such as "vendor/" or "akismet/vendor/"
			// applies at any depth in the tree.
			return false !== strpos( $entry, '/' . $directory . '/' );
		}

		if ( strpbrk( $pattern, '*?[' ) !== false ) {
			// Glob without FNM_PATHNAME so "*" also crosses directory separators.
			if ( fnmatch( $pattern, $entry ) ) {
				return true;
			}

			// A bare glob such as "*.log" also applies to any nested filename.
			return false === strpos( $pattern, '/' ) && fnmatch( $pattern, basename( $entry ) );
		}

		if ( $entry === $pattern ) {
			return true;
		}

		if ( 0 === strpos( $entry, $pattern . '/' ) ) {
			return true;
		}

		return false !== strpos( $entry, '/' . $pattern . '/' );
	}

	/**
	 * Append one JSON line to a queue file.
	 *
	 * @param string              $queue Queue path.
	 * @param array<string,mixed> $item  Record.
	 */
	private static function append( string $queue, array $item ): void {
		file_put_contents( $queue, wp_json_encode( $item, JSON_UNESCAPED_SLASHES ) . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Read the line at a byte offset.
	 *
	 * @param string $queue  Queue path.
	 * @param int    $offset Byte offset.
	 * @return array{item:array<string,string>,next:int}|null
	 */
	private static function read_line( string $queue, int $offset ): ?array {
		$handle = fopen( $queue, 'rb' );

		if ( ! $handle ) {
			return null;
		}

		try {
			if ( 0 !== fseek( $handle, $offset ) ) {
				return null;
			}

			$line = fgets( $handle );

			if ( false === $line ) {
				return null;
			}

			$item = json_decode( $line, true );

			if ( ! is_array( $item ) || ! isset( $item['source'], $item['entry'] ) ) {
				throw new RuntimeException( 'The backup inventory queue is corrupt.' );
			}

			return array(
				'item' => $item,
				'next' => $offset + strlen( $line ),
			);
		} finally {
			fclose( $handle );
		}
	}
}
