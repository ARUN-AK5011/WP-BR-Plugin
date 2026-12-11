<?php
/**
 * Resumable backup orchestration.
 *
 * A run is a state machine persisted in one option: each call to step() does a
 * bounded slice of work (inventory the tree, dump the database, checksum files,
 * compress a batch, verify the archive) and returns the progress the UI renders.
 * Because every slice is bounded, the same engine drives the AJAX progress bar,
 * WP-Cron scheduled runs and WP-CLI.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Exception messages are operator diagnostics rendered as text by the admin and WP-CLI; nothing in this class echoes markup.

/**
 * Backup job.
 */
final class WBM_Backup_Job {

	/**
	 * Option holding the in-flight job state.
	 */
	const STATE_OPTION = 'wbm_active_job';

	/**
	 * Seconds of work per step call.
	 */
	const TIME_BUDGET = 4.0;

	/**
	 * Raw state of the running job, if any.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function active(): ?array {
		$state = get_option( self::STATE_OPTION );

		if ( ! is_array( $state ) ) {
			return null;
		}

		// A job that stopped stepping for five minutes is dead, not slow: the
		// browser drives a step every few hundred milliseconds.
		if ( time() - (int) ( $state['heartbeat'] ?? $state['created'] ?? 0 ) > 300 ) {
			delete_option( self::STATE_OPTION );

			if ( ! empty( $state['job_id'] ) ) {
				WBM_Backups_Repository::update_by_job(
					(string) $state['job_id'],
					array(
						'status' => 'failed',
						'error'  => __( 'The backup run stopped responding and was marked as interrupted.', 'wp-backup-manager' ),
					)
				);
			}

			return null;
		}

		return $state;
	}

	/**
	 * Whether a run is in flight.
	 */
	public static function is_running(): bool {
		return null !== self::active();
	}

	/**
	 * Start a run.
	 *
	 * @param array<string,mixed> $args method, scope, exclude, type, label.
	 * @return array<string,mixed> Public job state.
	 */
	public function start( array $args = array() ): array {
		if ( null !== self::active() ) {
			throw new RuntimeException( 'A backup is already running. Wait for it to finish before starting another.' );
		}

		$args = wp_parse_args(
			$args,
			array(
				'method'    => 'zip',
				'scope'     => (array) WBM_Settings_Repository::get( 'general', 'scope', array( 'database', 'uploads', 'themes', 'plugins' ) ),
				'exclude'   => WBM_Data::default_exclusions(),
				'type'      => 'manual',
				'label'     => '',
				'retention' => 0,
				'storage'   => 'local',
			)
		);

		$capabilities = WBM_Archive::capabilities();
		$method       = in_array( $args['method'], array( 'zip', 'zstd', 'xz' ), true ) ? (string) $args['method'] : 'zip';
		$notices      = array();

		if ( 'zip' !== $method && empty( $capabilities[ $method ] ) ) {
			$notices[] = 'zstd' === $method
				? __( 'Zstandard is not available on this server, so this run uses ZIP instead.', 'wp-backup-manager' )
				: __( 'XZ is not available on this server, so this run uses ZIP instead.', 'wp-backup-manager' );
			$method    = 'zip';
		}

		if ( ! $capabilities['zip'] ) {
			throw new RuntimeException( 'Neither the ZipArchive nor the Phar extension is available, so no archive can be written.' );
		}

		// A cloud copy is always a second copy: the archive is written locally and
		// verified before anything is uploaded, so a failed upload never costs the run.
		$destination = 'remote' === sanitize_key( (string) $args['storage'] ) ? 'remote' : 'local';

		if ( 'remote' === $destination && null === WBM_S3::from_configuration() ) {
			$notices[]   = __( 'Remote storage is not configured, so this backup was written locally only.', 'wp-backup-manager' );
			$destination = 'local';
		}

		$storage = WBM_Storage::instance();

		if ( ! $storage->initialize() ) {
			throw new RuntimeException( 'The backup directory is not writable: ' . $storage->directory() );
		}

		$scope   = array_values( array_intersect( array_map( 'sanitize_key', (array) $args['scope'] ), array_keys( WBM_Data::scopes() ) ) );
		$scope   = $scope ? $scope : array( 'database' );
		$exclude = array_values( array_filter( array_map( 'trim', (array) $args['exclude'] ) ) );
		$roots   = $this->roots( $scope );
		$job_id  = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false, false ) );
		$work    = $storage->workspace( $job_id );
		$archive = 'backup-' . $job_id . WBM_Archive::extension( $method );
		$created = time();

		$state = array_merge(
			WBM_Inventory::initialize( $work, $roots, $exclude ),
			array(
				'job_id'          => $job_id,
				'backup_id'       => 'bkp-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 4, false, false ) ),
				'work'            => $work,
				'method'          => $method,
				'archive'         => $archive,
				'archive_size'    => 0,
				'scope'           => $scope,
				'type'            => sanitize_key( (string) $args['type'] ),
				'label'           => sanitize_text_field( (string) $args['label'] ),
				'retention'       => max( 0, (int) $args['retention'] ),
				'destination'     => $destination,
				'remote_done'     => false,
				'exclude'         => $exclude,
				'phase'           => 'inventory',
				'stage'           => 0,
				'progress'        => 0,
				'file_index'      => 0,
				'current_hash'    => null,
				'tables'          => in_array( 'database', $scope, true ) ? WBM_Database::tables() : array(),
				'table_index'     => 0,
				'row_offset'      => 0,
				'rows_exported'   => 0,
				'bytes_processed' => 0,
				'archive_batches' => 0,
				'verify_index'    => 0,
				'manifest'        => array(),
				'notices'         => $notices,
				'created'         => $created,
				'heartbeat'       => $created,
				'started_at'      => microtime( true ),
			)
		);

		update_option( self::STATE_OPTION, $state, false );

		$author = (string) wp_get_current_user()->user_login;

		WBM_Backups_Repository::insert(
			array(
				'backup_id'   => $state['backup_id'],
				'job_id'      => $job_id,
				'filename'    => $archive,
				'created'     => $created,
				'compression' => $method,
				'pack_type'   => $state['type'],
				'status'      => 'running',
				'progress'    => 0,
				'stage'       => 'inventory',
				'scope'       => $scope,
				'author'      => '' !== $author ? $author : 'system',
				'notices'     => implode( "\n", $notices ),
			)
		);

		return $this->public_state( $state );
	}

	/**
	 * Map the selected scopes to archive entry roots.
	 *
	 * @param array<int,string> $scope Selected scope slugs.
	 * @return array<string,string>
	 */
	private function roots( array $scope ): array {
		$roots = array();

		foreach ( array( 'uploads', 'themes', 'plugins', 'mu-plugins' ) as $directory ) {
			if ( in_array( $directory, $scope, true ) && is_dir( WP_CONTENT_DIR . '/' . $directory ) ) {
				$roots[ 'wp-content/' . $directory ] = WP_CONTENT_DIR . '/' . $directory;
			}
		}

		if ( in_array( 'wp-config', $scope, true ) ) {
			$config = file_exists( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( untrailingslashit( ABSPATH ) ) . '/wp-config.php';

			if ( is_file( $config ) ) {
				$roots['wp-config.php'] = $config;
			}
		}

		return $roots;
	}

	/**
	 * Advance the run by one bounded slice of work.
	 *
	 * @return array<string,mixed> Public state for the UI.
	 */
	public function step(): array {
		$state = self::active();

		if ( ! is_array( $state ) ) {
			throw new RuntimeException( 'No backup is in progress.' );
		}

		$deadline = microtime( true ) + self::TIME_BUDGET;

		try {
			while ( microtime( true ) < $deadline ) {
				switch ( $state['phase'] ) {
					case 'inventory':
						$state = $this->phase_inventory( $state );
						break;

					case 'database':
						$state = $this->phase_database( $state );
						break;

					case 'hash':
						$state = $this->phase_hash( $state );
						break;

					case 'compress':
						$state = $this->phase_compress( $state );
						break;

					case 'verify':
						$state = $this->phase_verify( $state );
						break;

					case 'remote':
						$state = $this->phase_remote( $state );
						break;

					case 'finalize':
						return $this->phase_finalize( $state );

					default:
						throw new RuntimeException( 'The backup job reached an invalid phase.' );
				}

				$state = $this->sync( $state );
			}

			$state['heartbeat'] = time();
			update_option( self::STATE_OPTION, $state, false );

			return $this->public_state( $state );
		} catch ( Throwable $error ) {
			$this->fail( $state, $error );

			throw $error;
		}
	}

	/**
	 * Persist progress of the current phase into the registry row.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function sync( array $state ): array {
		list( $stage, $percent ) = $this->progress_for( $state );

		$state['stage']       = $stage;
		$state['progress']    = $percent;
		$state['heartbeat']   = time();
		$state['updated']     = time();
		$state['files_total'] = (int) ( $state['file_count'] ?? 0 );
		$state['files_done']  = (int) ( $state['file_index'] ?? 0 );

		WBM_Backups_Repository::update_by_job(
			(string) $state['job_id'],
			array(
				'progress'    => $percent,
				'stage'       => (string) $state['phase'],
				'files_count' => (int) ( $state['files_total'] ?? 0 ),
				'rows_count'  => (int) ( $state['rows_exported'] ?? 0 ),
			)
		);

		update_option( self::STATE_OPTION, $state, false );

		return $state;
	}

	/**
	 * Map phase and counters to the seven-stage progress UI.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array{0:int,1:int} Stage index and percent.
	 */
	private function progress_for( array $state ): array {
		$files = max( 1, (int) ( $state['file_count'] ?? 0 ) );

		switch ( $state['phase'] ) {
			case 'inventory':
				return array( 0, 2 );

			case 'database':
				$tables = max( 1, count( (array) ( $state['tables'] ?? array() ) ) );
				$done   = (int) ( $state['table_index'] ?? 0 );

				return array( 1, (int) min( 16, 6 + ( 10 * $done / $tables ) ) );

			case 'hash':
				return array( 2, (int) min( 58, 16 + ( 42 * (int) ( $state['file_index'] ?? 0 ) / $files ) ) );

			case 'compress':
				return array( 3, (int) min( 88, 58 + ( 30 * (int) ( $state['compress_added'] ?? 0 ) / $files ) ) );

			case 'verify':
				$entries = max( 1, count( (array) ( $state['manifest']['files'] ?? array() ) ) );

				return array( 5, (int) min( 96, 88 + ( 8 * (int) ( $state['verify_index'] ?? 0 ) / $entries ) ) );

			case 'finalize':
				return array( 6, 98 );
		}

		return array( 0, 0 );
	}

	/**
	 * Walk the file system into the disk-backed inventory.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_inventory( array $state ): array {
		if ( ! empty( $state['inventory_done'] ) ) {
			$state['phase']       = empty( $state['tables'] ) ? 'hash' : 'database';
			$state['table_index'] = 0;
			$state['row_offset']  = 0;

			return $state;
		}

		if ( WBM_Inventory::scan_batch( $state, 400 ) ) {
			$state['phase'] = empty( $state['tables'] ) ? 'hash' : 'database';
		}

		return $state;
	}

	/**
	 * Export the database in row batches.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_database( array $state ): array {
		$sql     = trailingslashit( (string) $state['work'] ) . 'database.sql';
		$batch   = max( 50, min( 2000, (int) WBM_Settings_Repository::get( 'performance', 'db_batch', 400 ) ) );
		$tables  = (array) $state['tables'];
		$started = microtime( true );

		while ( microtime( true ) - $started < 2.5 ) {
			if ( (int) $state['table_index'] >= count( $tables ) ) {
				$state['phase'] = 'hash';

				return $state;
			}

			$table  = (string) $tables[ (int) $state['table_index'] ];
			$result = WBM_Database::write_batch( $sql, $table, (int) $state['row_offset'], $batch );

			$state['row_offset']    += (int) $result['count'];
			$state['rows_exported'] += (int) $result['count'];

			if ( $result['done'] ) {
				++$state['table_index'];
				$state['row_offset'] = 0;
			}
		}

		return $state;
	}

	/**
	 * Checksum every file in bounded 8 MiB chunks.
	 *
	 * Chunked hashing keeps memory flat for large media files and gives the UI a
	 * comparable "files done" counter for the progress bar.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_hash( array $state ): array {
		$sql     = trailingslashit( (string) $state['work'] ) . 'database.sql';
		$started = microtime( true );
		$has_sql = ! empty( $state['tables'] ) && is_file( $sql );

		while ( microtime( true ) - $started < 2.5 ) {
			if ( (int) $state['file_index'] >= (int) $state['file_count'] ) {
				if ( $has_sql && empty( $state['database_hashed'] ) ) {
					if ( empty( $state['current_hash'] ) ) {
						$size = filesize( $sql );

						if ( false === $size ) {
							throw new RuntimeException( 'The SQL dump disappeared before it could be checksummed.' );
						}

						$state['current_hash'] = array(
							'entry'  => 'database.sql',
							'source' => $sql,
							'offset' => 0,
							'size'   => $size,
							'chunks' => array(),
						);
					}

					if ( $this->hash_chunk( $state ) ) {
						$state['database_hashed'] = true;
					}

					continue;
				}

				// Replay the inventory from the top: hashing consumed the queue.
				$state['file_offset'] = 0;
				$state['phase']       = 'compress';

				return $state;
			}

			if ( empty( $state['current_hash'] ) ) {
				$item = WBM_Inventory::next_file( $state );

				if ( ! $item ) {
					$state['file_count'] = (int) $state['file_index'];
					continue;
				}

				$size = @filesize( $item['source'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

				if ( false === $size ) {
					// Vanished between inventory and read: skip it rather than fail the run.
					++$state['file_index'];
					continue;
				}

				$state['current_hash'] = array(
					'entry'  => $item['entry'],
					'source' => $item['source'],
					'offset' => 0,
					'size'   => (int) $size,
					'chunks' => array(),
				);
			}

			if ( $this->hash_chunk( $state ) ) {
				++$state['file_index'];
			}
		}

		return $state;
	}

	/**
	 * Hash the next chunk of the current file.
	 *
	 * @param array<string,mixed> $state Job state, updated in place.
	 * @return bool True when the file is fully hashed.
	 */
	private function hash_chunk( array &$state ): bool {
		$chunk_size = 8388608;
		$current    = &$state['current_hash'];

		if ( 0 === (int) $current['size'] ) {
			WBM_Inventory::append_checksum( (string) $state['checksum_queue'], (string) $current['entry'], (string) hash( 'sha256', '' ) );
			unset( $state['current_hash'] );

			return true;
		}

		$handle = fopen( $current['source'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $handle || 0 !== fseek( $handle, (int) $current['offset'] ) ) {
			if ( $handle ) {
				fclose( $handle );
			}

			throw new RuntimeException( 'Could not read ' . sanitize_text_field( (string) $current['entry'] ) . ' while checksumming.' );
		}

		$remaining = min( $chunk_size, max( 0, (int) $current['size'] - (int) $current['offset'] ) );
		$data      = '';
		$have      = 0;

		while ( $have < $remaining && ! feof( $handle ) ) {
			$part = fread( $handle, min( 1048576, $remaining - $have ) );

			if ( false === $part || '' === $part ) {
				break;
			}

			$data .= $part;
			$have += strlen( $part );
		}

		fclose( $handle );

		if ( $have !== $remaining ) {
			throw new RuntimeException( 'The file changed while it was being checksummed: ' . sanitize_text_field( (string) $current['entry'] ) );
		}

		$current['chunks'][]      = hash( 'sha256', $data );
		$current['offset']       += $have;
		$state['bytes_processed'] = (int) ( $state['bytes_processed'] ?? 0 ) + $have;

		if ( (int) $current['offset'] < (int) $current['size'] ) {
			return false;
		}

		$record = array(
			'algorithm'  => 'sha256-chunked-v1',
			'size'       => (int) $current['size'],
			'chunk_size' => $chunk_size,
			'chunks'     => $current['chunks'],
		);

		WBM_Inventory::append_checksum( (string) $state['checksum_queue'], (string) $current['entry'], $record );
		unset( $state['current_hash'] );

		return true;
	}

	/**
	 * Compress the inventory into the archive, a batch at a time.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_compress( array $state ): array {
		$storage                 = WBM_Storage::instance();
		$path                    = $storage->archive_path( (string) $state['archive'] );
		$sql                     = trailingslashit( (string) $state['work'] ) . 'database.sql';
		$batch                   = max( 20, min( 500, (int) WBM_Settings_Repository::get( 'performance', 'file_batch', 200 ) ) );
		$started                 = microtime( true );
		$state['compress_added'] = (int) ( $state['compress_added'] ?? 0 );

		// High-compression formats: the tar is grown in bounded batches, then
		// piped through the compressor once it is complete.
		if ( 'zip' !== $state['method'] ) {
			$tar_path = trailingslashit( (string) $state['work'] ) . 'archive.tar';

			if ( empty( $state['tar_sealed'] ) ) {
				while ( microtime( true ) - $started < 2.5 ) {
					$files = array();

					for ( $index = 0; $index < $batch; $index++ ) {
						$item = WBM_Inventory::next_file( $state );

						if ( ! $item ) {
							break;
						}

						$files[ $item['entry'] ] = $item['source'];
					}

					if ( $files ) {
						$state['compress_added']  += WBM_Archive::append_tar( $tar_path, $files, empty( $state['compress_started'] ) );
						$state['compress_started'] = true;

						continue;
					}

					if ( is_file( $sql ) && empty( $state['database_added'] ) ) {
						WBM_Archive::append_tar( $tar_path, array( 'database.sql' => $sql ), empty( $state['compress_started'] ) );
						$state['database_added']   = true;
						$state['compress_started'] = true;

						continue;
					}

					$state['manifest'] = $this->build_manifest( $state );
					WBM_Archive::append_tar_manifest( $tar_path, $state['manifest'] );
					$state['tar_sealed'] = true;

					return $state;
				}

				return $state;
			}

			if ( empty( $state['compress_finished'] ) ) {
				// Compressing is CPU-bound in the external process; PHP only waits.
				if ( function_exists( 'set_time_limit' ) ) {
					@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}

				WBM_Archive::compress_tar( (string) $state['method'], $tar_path, $path );
				@unlink( $tar_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

				$state['compress_finished'] = true;
				$state['phase']             = 'verify';
				$state['verify_index']      = 0;
			}

			return $state;
		}

		if ( 'zip' === $state['method'] ) {
			while ( microtime( true ) - $started < 2.5 ) {
				$files = array();

				for ( $index = 0; $index < $batch; $index++ ) {
					$item = WBM_Inventory::next_file( $state );

					if ( ! $item ) {
						break;
					}

					$files[ $item['entry'] ] = $item['source'];
				}

				if ( $files ) {
					$state['compress_added']  += WBM_Archive::add_batch( $path, $files, empty( $state['compress_started'] ) );
					$state['compress_started'] = true;

					continue;
				}

				// File queue exhausted: append the SQL dump and the manifest.
				if ( is_file( $sql ) && empty( $state['database_added'] ) ) {
					WBM_Archive::add_batch( $path, array( 'database.sql' => $sql ), empty( $state['compress_started'] ) );
					$state['database_added']   = true;
					$state['compress_started'] = true;

					continue;
				}

				$state['manifest'] = $this->build_manifest( $state );
				WBM_Archive::add_manifest( $path, $state['manifest'] );
				$state['phase']        = 'verify';
				$state['verify_index'] = 0;

				return $state;
			}
		}

		return $state;
	}

	/**
	 * Stream the inventory for one-pass writers.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return Generator<string,string>
	 */
	private function archive_sources( array $state ): Generator {
		yield from WBM_Inventory::entries( (string) $state['file_queue'] );

		$sql = trailingslashit( (string) $state['work'] ) . 'database.sql';

		if ( is_file( $sql ) ) {
			yield 'database.sql' => $sql;
		}
	}

	/**
	 * Build the manifest payload for the archive.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed>
	 */
	private function build_manifest( array $state ): array {
		$author = (string) wp_get_current_user()->user_login;

		return array(
			'format_version'    => WBM_Archive::FORMAT_VERSION,
			'wordpress_version' => get_bloginfo( 'version' ),
			'plugin_version'    => WBM_VERSION,
			'site_url'          => home_url( '/' ),
			'site_path'         => wp_normalize_path( ABSPATH ),
			'created_utc'       => gmdate( 'c' ),
			'method'            => (string) $state['method'],
			'type'              => (string) $state['type'],
			'author'            => '' !== $author ? $author : 'system',
			'scope'             => (array) $state['scope'],
			'database_rows'     => (int) $state['rows_exported'],
			'duration'          => (int) round( microtime( true ) - (float) $state['started_at'] ),
			'files'             => WBM_Inventory::checksums( (string) $state['checksum_queue'] ),
		);
	}

	/**
	 * Verify the written archive entry by entry.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_verify( array $state ): array {
		$path    = WBM_Storage::instance()->archive_path( (string) $state['archive'] );
		$entries = array_keys( (array) ( $state['manifest']['files'] ?? array() ) );
		$started = microtime( true );

		// A compressed tar cannot be read entry by entry, so it is expanded once
		// inside the workspace and every check reads the plain tar.
		if ( 'zip' !== $state['method'] && empty( $state['tar_path'] ) ) {
			$tar_path          = trailingslashit( (string) $state['work'] ) . 'archive.tar';
			$state['tar_path'] = $tar_path;

			if ( ! is_file( $tar_path ) ) {
				WBM_Archive::prepare_tar( $path, $tar_path );
			}
		}

		$tar_path = isset( $state['tar_path'] ) ? (string) $state['tar_path'] : null;

		while ( microtime( true ) - $started < 2.5 ) {
			if ( (int) $state['verify_index'] >= count( $entries ) ) {
				$state['integrity'] = 'verified';
				$state['phase']     = ( 'remote' === ( $state['destination'] ?? 'local' ) && empty( $state['remote_done'] ) ) ? 'remote' : 'finalize';

				return $state;
			}

			$state['verify_index'] = WBM_Archive::verify_batch(
				$path,
				$entries,
				(array) $state['manifest']['files'],
				(int) $state['verify_index'],
				2.5,
				$tar_path
			);
		}

		return $state;
	}

	/**
	 * Copy the verified archive to the configured S3-compatible bucket.
	 *
	 * The run is already complete on disk when this phase starts, so every
	 * failure here degrades to a local-only backup with a visible notice
	 * rather than losing the archive.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_remote( array $state ): array {
		$state['remote_done'] = true;
		$client               = WBM_S3::from_configuration();
		$path                 = WBM_Storage::instance()->archive_path( (string) $state['archive'] );

		if ( null === $client ) {
			$state['destination'] = 'local';
			$state['notices'][]   = __( 'The cloud upload was skipped because the destination is not configured any more.', 'wp-backup-manager' );
			$state['phase']       = 'finalize';

			return $state;
		}

		if ( ! is_file( $path ) ) {
			$state['destination'] = 'local';
			$state['notices'][]   = __( 'The cloud upload was skipped because the local archive is missing.', 'wp-backup-manager' );
			$state['phase']       = 'finalize';

			return $state;
		}

		// The transfer is one blocking call, like the external compressor: give it
		// room, and keep the local archive so a retry is always possible.
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$started = microtime( true );
		$key     = $client->object_key( (string) $state['archive'] );
		$result  = $client->upload_file( $path, $key );
		$took    = round( microtime( true ) - $started, 1 );
		$info    = $client->describe();

		if ( empty( $result['ok'] ) ) {
			$state['destination']  = 'local';
			$state['remote_error'] = (string) ( $result['message'] ?? '' );
			$state['notices'][]    = sprintf(
				/* translators: 1: bucket name, 2: error message. */
				__( 'The backup was kept locally, but the upload to %1$s failed: %2$s', 'wp-backup-manager' ),
				(string) $info['bucket'],
				(string) ( $result['message'] ?? __( 'unknown error', 'wp-backup-manager' ) )
			);
		} else {
			$state['remote_key']  = $key;
			$state['remote_took'] = $took;
			$state['remote_size'] = (int) ( $result['bytes'] ?? 0 );
		}

		$state['phase'] = 'finalize';

		return $state;
	}

	/**
	 * Record the finished run, apply retention and clean up.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Final public state.
	 */
	private function phase_finalize( array $state ): array {
		$storage = WBM_Storage::instance();
		$path    = $storage->archive_path( (string) $state['archive'] );
		$size    = is_file( $path ) ? (int) filesize( $path ) : 0;
		$elapsed = (int) round( microtime( true ) - (float) $state['started_at'] );
		$files   = count( (array) ( $state['manifest']['files'] ?? array() ) );

		$state['manifest']['duration'] = $elapsed;

		$client  = 'remote' === ( $state['destination'] ?? 'local' ) ? WBM_S3::from_configuration() : null;
		$info    = null !== $client ? $client->describe() : array();
		$label   = null !== $client ? 'Local + cloud: ' . (string) $info['bucket'] : 'Local';
		$notices = array_values( array_filter( (array) ( $state['notices'] ?? array() ) ) );

		WBM_Backups_Repository::update_by_job(
			(string) $state['job_id'],
			array(
				'status'      => 'completed',
				'progress'    => 100,
				'stage'       => 'complete',
				'size'        => $size,
				'integrity'   => (string) ( $state['integrity'] ?? 'verified' ),
				'files_count' => $files,
				'rows_count'  => (int) $state['rows_exported'],
				'duration'    => $elapsed,
				'storage'     => $label,
				'manifest'    => (string) wp_json_encode( $state['manifest'] ),
				'notices'     => implode( "\n", $notices ),
			)
		);

		$this->retain( $state );

		$storage->remove_tree( (string) $state['work'] );
		delete_option( self::STATE_OPTION );

		return array(
			'done'        => true,
			'status'      => 'completed',
			'message'     => __( 'Backup completed: the archive and its manifest were written and verified.', 'wp-backup-manager' ),
			'progress'    => 100,
			'stage'       => 6,
			'phase'       => 'complete',
			'archive'     => (string) $state['archive'],
			'backup_id'   => (string) $state['backup_id'],
			'size'        => $size,
			'files'       => $files,
			'rows'        => (int) $state['rows_exported'],
			'elapsed'     => $elapsed,
			'destination' => (string) ( $state['destination'] ?? 'local' ),
			'remote_key'  => (string) ( $state['remote_key'] ?? '' ),
			'notices'     => $notices,
		);
	}

	/**
	 * Delete archives beyond the retention limit.
	 */
	private function retain( array $state = array() ): void {
		if ( ! (bool) WBM_Settings_Repository::get( 'retention', 'auto_cleanup', true ) ) {
			return;
		}

		// A schedule may keep fewer runs than the global setting.
		$keep = max( 1, (int) WBM_Settings_Repository::get( 'retention', 'max_backups', 10 ) );
		$own  = (int) ( $state['retention'] ?? 0 );

		if ( $own > 0 ) {
			$keep = min( $keep, $own );
		}
		$storage = WBM_Storage::instance();
		$client  = ! empty( WBM_Settings_Repository::get( 'storage', 'remote_enabled', false ) ) ? WBM_S3::from_configuration() : null;
		$records = array_values(
			array_filter(
				WBM_Backups_Repository::all(),
				static fn( array $row ): bool => 'completed' === $row['status']
			)
		);

		foreach ( array_slice( $records, $keep ) as $row ) {
			$path = $storage->safe_archive_path( (string) $row['filename'] );

			if ( $path ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			// Retention covers both copies: a pruned backup must not survive in the bucket.
			if ( null !== $client ) {
				$client->delete_file( $client->object_key( (string) $row['filename'] ) );
			}

			WBM_Backups_Repository::delete( (string) $row['id'] );
		}
	}

	/**
	 * Mark the run as failed and release the job slot.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @param Throwable           $error Failure.
	 */
	private function fail( array $state, Throwable $error ): void {
		$storage = WBM_Storage::instance();
		$path    = $storage->archive_path( (string) ( $state['archive'] ?? '' ) );

		if ( '' !== (string) ( $state['archive'] ?? '' ) && is_file( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( ! empty( $state['work'] ) ) {
			$storage->remove_tree( (string) $state['work'] );
		}

		WBM_Backups_Repository::update_by_job(
			(string) ( $state['job_id'] ?? '' ),
			array(
				'status'   => 'failed',
				'progress' => 100,
				'stage'    => 'failed',
				'size'     => 0,
				'error'    => sanitize_text_field( $error->getMessage() ),
			)
		);

		delete_option( self::STATE_OPTION );
	}

	/**
	 * Stop the run and release its workspace.
	 */
	public function cancel(): void {
		$state = self::active();

		if ( ! is_array( $state ) ) {
			return;
		}

		$storage = WBM_Storage::instance();
		$path    = $storage->archive_path( (string) ( $state['archive'] ?? '' ) );

		if ( is_file( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( ! empty( $state['work'] ) ) {
			$storage->remove_tree( (string) $state['work'] );
		}

		WBM_Backups_Repository::update_by_job(
			(string) ( $state['job_id'] ?? '' ),
			array(
				'status'   => 'failed',
				'progress' => 100,
				'stage'    => 'cancelled',
				'error'    => __( 'Cancelled by the operator before the archive was finalized.', 'wp-backup-manager' ),
			)
		);

		delete_option( self::STATE_OPTION );
	}

	/**
	 * Shape the internal state into the payload the admin UI consumes.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed>
	 */
	private function public_state( array $state ): array {
		list( $stage, $percent ) = $this->progress_for( $state );

		return array(
			'done'        => false,
			'progress'    => $percent,
			'stage'       => $stage,
			'phase'       => (string) $state['phase'],
			'backup_id'   => (string) $state['backup_id'],
			'archive'     => (string) $state['archive'],
			'method'      => (string) $state['method'],
			'files'       => (int) ( $state['file_index'] ?? 0 ),
			'files_total' => (int) ( $state['file_count'] ?? 0 ),
			'rows'        => (int) ( $state['rows_exported'] ?? 0 ),
			'bytes'       => (int) ( $state['bytes_processed'] ?? 0 ),
			'bytes_total' => (int) ( $state['bytes_total'] ?? 0 ),
			'elapsed'     => (int) round( microtime( true ) - (float) ( $state['started_at'] ?? microtime( true ) ) ),
			'notices'     => (array) ( $state['notices'] ?? array() ),
		);
	}
}
