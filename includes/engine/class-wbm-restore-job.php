<?php
/**
 * Resumable restore worker.
 *
 * A restore never writes straight from the archive into the live site. It first
 * verifies every checksum, then stages the payload into a private workspace,
 * then copies the staged files into place, and only then imports the database —
 * so a corrupted archive or a scope mistake fails before anything is replaced.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Exception messages are operator diagnostics rendered as text by the admin and WP-CLI; nothing in this class echoes markup.

/**
 * Restore job.
 */
final class WBM_Restore_Job {

	use WBM_Restore_Database;

	/**
	 * Option holding the restore state.
	 */
	const STATE_OPTION = 'wbm_active_restore';

	/**
	 * Option used as a worker lock.
	 */
	const LOCK_OPTION = 'wbm_restore_lock';

	/**
	 * Active restore state, if any.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function active(): ?array {
		$state = get_option( self::STATE_OPTION );

		if ( ! is_array( $state ) ) {
			return null;
		}

		if ( time() - (int) ( $state['heartbeat'] ?? $state['started'] ?? 0 ) > 1800 ) {
			delete_option( self::STATE_OPTION );

			return null;
		}

		return $state;
	}

	/**
	 * Start a restore.
	 *
	 * @param string            $archive   Absolute archive path.
	 * @param array<int,string> $scope     Scope slugs to apply.
	 * @param string            $backup_id Registry ID the restore came from.
	 * @return array<string,mixed> Public state.
	 */
	public function start( string $archive, array $scope, string $backup_id = '' ): array {
		if ( null !== self::active() || WBM_Backup_Job::is_running() ) {
			throw new RuntimeException( 'Another backup or restore is already running.' );
		}

		if ( ! is_file( $archive ) || ! preg_match( '/\.(?:zip|tar\.zst|tar\.xz)$/', $archive ) ) {
			throw new RuntimeException( 'The restore archive is missing or has an unsupported format.' );
		}

		$storage = WBM_Storage::instance();

		if ( ! $storage->initialize() ) {
			throw new RuntimeException( 'The restore workspace directory is not writable.' );
		}

		$id       = gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false, false ) );
		$stage    = $storage->workspace( $id, 'restore' );
		$tar_path = null;

		if ( ! wp_mkdir_p( $stage ) ) {
			throw new RuntimeException( 'Could not create the restore staging directory.' );
		}

		try {
			$tar_path = WBM_Archive::maybe_prepare_tar( $archive );
			$manifest = WBM_Archive::read_manifest( $archive, $tar_path );

			$scope   = array_values( array_intersect( array_map( 'sanitize_key', $scope ), array_keys( WBM_Data::scopes() ) ) );
			$entries = array();

			foreach ( array_keys( (array) $manifest['files'] ) as $entry ) {
				if ( self::entry_in_scope( (string) $entry, $scope ) ) {
					$entries[] = (string) $entry;
				}
			}

			if ( ! $entries ) {
				throw new RuntimeException( 'None of the selected components exist in this archive.' );
			}

			$state = array(
				'id'         => $id,
				'backup_id'  => sanitize_text_field( $backup_id ),
				'archive'    => $archive,
				'tar_path'   => $tar_path,
				'stage'      => $stage,
				'manifest'   => $manifest,
				'scope'      => $scope,
				'entries'    => $entries,
				'index'      => 0,
				'phase'      => 'verify',
				'sql_offset' => 0,
				'status'     => 'running',
				'started'    => time(),
				'heartbeat'  => time(),
				'new_url'    => home_url( '/' ),
			);

			update_option( self::STATE_OPTION, $state, false );

			return $this->public_state( $state );
		} catch ( Throwable $error ) {
			if ( $tar_path ) {
				@unlink( $tar_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}

			$storage->remove_tree( $stage );

			throw $error;
		}
	}

	/**
	 * Whether an archive entry belongs to one of the selected scopes.
	 *
	 * @param string            $entry Archive entry.
	 * @param array<int,string> $scope Scope slugs.
	 */
	public static function entry_in_scope( string $entry, array $scope ): bool {
		if ( 'database.sql' === $entry ) {
			return in_array( 'database', $scope, true );
		}

		if ( 'wp-config.php' === $entry ) {
			return in_array( 'wp-config', $scope, true );
		}

		foreach ( array( 'uploads', 'themes', 'plugins', 'mu-plugins' ) as $component ) {
			if ( in_array( $component, $scope, true ) && str_starts_with( $entry, 'wp-content/' . $component . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Stop a restore and drop its workspace.
	 */
	public function cancel(): void {
		$state = self::active();

		if ( is_array( $state ) ) {
			$this->cleanup( $state );
			delete_option( self::STATE_OPTION );
		}

		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Advance the restore by one bounded slice.
	 *
	 * @return array<string,mixed> Public state.
	 */
	public function step(): array {
		$state = self::active();

		if ( ! is_array( $state ) ) {
			throw new RuntimeException( 'No restore is in progress.' );
		}

		// One worker at a time: the lock expires if a request dies mid-step.
		$lock = get_option( self::LOCK_OPTION );

		if ( is_array( $lock ) && time() - (int) ( $lock['started'] ?? 0 ) > 180 ) {
			delete_option( self::LOCK_OPTION );
			$lock = false;
		}

		$token = wp_generate_password( 20, false, false );

		if ( ! add_option(
			self::LOCK_OPTION,
			array(
				'token'   => $token,
				'started' => time(),
			),
			'',
			'no'
		) ) {
			return array(
				'done'     => false,
				'busy'     => true,
				'progress' => (int) ( $state['progress'] ?? 0 ),
				'phase'    => (string) $state['phase'],
			);
		}

		try {
			$state = $this->run_phase( $state );

			if ( 'complete' === $state['phase'] ) {
				$archive = basename( (string) $state['archive'] );

				$state['status'] = 'complete';
				$this->cleanup( $state );
				delete_option( self::STATE_OPTION );

				return array(
					'done'     => true,
					'status'   => 'complete',
					'progress' => 100,
					'percent'  => 100,
					'phase'    => 'complete',
					'message'  => __( 'Restore finished. The site now holds the archive content.', 'wp-backup-manager' ),
					'archive'  => $archive,
					'applied'  => (int) ( $state['applied'] ?? 0 ),
					'rows'     => (int) ( $state['rows_imported'] ?? 0 ),
					'scope'    => (array) $state['scope'],
				);
			}

			$state['heartbeat'] = time();
			update_option( self::STATE_OPTION, $state, false );

			return $this->public_state( $state );
		} catch ( Throwable $error ) {
			$state['status'] = 'failed';
			$state['error']  = sanitize_text_field( $error->getMessage() );
			update_option( self::STATE_OPTION, $state, false );

			throw $error;
		} finally {
			$current = get_option( self::LOCK_OPTION );

			if ( is_array( $current ) && hash_equals( $token, (string) ( $current['token'] ?? '' ) ) ) {
				delete_option( self::LOCK_OPTION );
			}
		}
	}

	/**
	 * Run the handler for the current phase.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function run_phase( array $state ): array {
		switch ( $state['phase'] ) {
			case 'verify':
				return $this->phase_verify( $state );

			case 'stage':
				return $this->phase_stage( $state );

			case 'apply':
				return $this->phase_apply( $state );

			case 'database':
				return $this->phase_database( $state );

			case 'migrate':
				return $this->phase_migrate( $state );

			default:
				throw new RuntimeException( 'The restore job reached an invalid phase.' );
		}
	}

	/**
	 * Verify checksums for the next batch of entries.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_verify( array $state ): array {
		$entries = (array) $state['entries'];

		if ( (int) $state['index'] >= count( $entries ) ) {
			$state['phase'] = 'stage';
			$state['index'] = 0;

			return $state;
		}

		$state['index'] = WBM_Archive::verify_batch(
			(string) $state['archive'],
			$entries,
			(array) $state['manifest']['files'],
			(int) $state['index'],
			2.5,
			$state['tar_path'] ?? null
		);

		return $state;
	}

	/**
	 * Stage verified entries into the private workspace.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_stage( array $state ): array {
		$entries = (array) $state['entries'];
		$started = microtime( true );

		while ( microtime( true ) - $started < 2.5 ) {
			if ( (int) $state['index'] >= count( $entries ) ) {
				$state['phase'] = 'apply';
				$state['index'] = 0;

				return $state;
			}

			$entry  = (string) $entries[ (int) $state['index'] ];
			$target = trailingslashit( (string) $state['stage'] ) . $entry;

			WBM_Archive::extract_entry( (string) $state['archive'], $entry, $target, $state['tar_path'] );
			++$state['index'];
		}

		return $state;
	}

	/**
	 * Copy staged files over the live site.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_apply( array $state ): array {
		$entries = (array) $state['entries'];
		$started = microtime( true );

		while ( microtime( true ) - $started < 2.5 ) {
			if ( (int) $state['index'] >= count( $entries ) ) {
				$state['phase'] = in_array( 'database', (array) $state['scope'], true ) ? 'database' : 'complete';
				$state['index'] = 0;

				return $state;
			}

			$entry = (string) $entries[ (int) $state['index'] ];
			++$state['index'];

			// The database is imported after files so the site code is already in place.
			if ( 'database.sql' === $entry ) {
				continue;
			}

			$source = trailingslashit( (string) $state['stage'] ) . $entry;
			$target = ABSPATH . $entry;

			if ( ! is_file( $source ) ) {
				throw new RuntimeException( 'A staged restore file is missing: ' . sanitize_text_field( $entry ) );
			}

			if ( 'wp-config.php' === $entry ) {
				// Never overwrite the live configuration: it holds this install's credentials.
				continue;
			}

			if ( ! wp_mkdir_p( dirname( $target ) ) || ! copy( $source, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				throw new RuntimeException( 'Could not restore the file: ' . sanitize_text_field( $entry ) );
			}

			$state['applied'] = (int) ( $state['applied'] ?? 0 ) + 1;
		}

		return $state;
	}

	/**
	 * Detect a statement terminator outside strings and identifiers.
	 *
	 * @param string $sql Buffered statement text.
	 */
	private function sql_complete( string $sql ): bool {
		$quote  = '';
		$length = strlen( $sql );

		for ( $index = 0; $index < $length; $index++ ) {
			$char = $sql[ $index ];

			if ( '' !== $quote ) {
				if ( '\\' === $char && '`' !== $quote ) {
					++$index;
					continue;
				}

				if ( $char === $quote ) {
					if ( ( $sql[ $index + 1 ] ?? '' ) === $quote ) {
						++$index;
						continue;
					}

					$quote = '';
				}

				continue;
			}

			if ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote = $char;
			} elseif ( ';' === $char ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Pin the site URL after an import, then decide whether a migration is needed.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function after_database( array $state ): array {
		global $wpdb;

		$prefix = preg_replace( '/[^a-zA-Z0-9_]/', '', $wpdb->prefix );
		$url    = (string) $state['new_url'];

		$wpdb->query( $wpdb->prepare( "UPDATE `{$prefix}options` SET option_value = %s WHERE option_name IN ('home','siteurl')", $url ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'home', 'options' );
		wp_cache_delete( 'siteurl', 'options' );

		$old_url  = (string) ( $state['manifest']['site_url'] ?? '' );
		$old_path = (string) ( $state['manifest']['site_path'] ?? '' );
		$new_path = wp_normalize_path( ABSPATH );

		$needs_migration = ( '' !== $old_url && untrailingslashit( $old_url ) !== untrailingslashit( $url ) )
			|| ( '' !== $old_path && untrailingslashit( wp_normalize_path( $old_path ) ) !== untrailingslashit( $new_path ) );

		if ( $needs_migration ) {
			$state['migration'] = array(
				'old_url'  => untrailingslashit( $old_url ),
				'new_url'  => untrailingslashit( $url ),
				'old_path' => untrailingslashit( wp_normalize_path( $old_path ) ),
				'new_path' => untrailingslashit( $new_path ),
				'table'    => 0,
				'last_id'  => 0,
				'tables'   => array_values( array_filter( WBM_Database::tables(), static fn( string $t ): bool => str_starts_with( $t, $prefix ) ) ),
			);
			$state['phase']     = 'migrate';

			return $state;
		}

		$state['phase'] = 'complete';

		return $state;
	}

	/**
	 * Rewrite the site URL and absolute path left over from the source install.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed> Job state.
	 */
	private function phase_migrate( array $state ): array {
		global $wpdb;

		$migration = (array) $state['migration'];
		$tables    = (array) $migration['tables'];
		$started   = microtime( true );
		$text      = array( 'option_value', 'post_content', 'post_excerpt', 'guid', 'meta_value', 'comment_content' );
		$old_url   = (string) $migration['old_url'];
		$new_url   = (string) $migration['new_url'];
		$old_path  = (string) $migration['old_path'];
		$new_path  = (string) $migration['new_path'];
		$map       = array();

		if ( '' !== $old_url && $old_url !== $new_url ) {
			$map[ $old_url ] = $new_url;
		}

		if ( '' !== $old_path && $old_path !== $new_path ) {
			$map[ $old_path ] = $new_path;
		}

		while ( microtime( true ) - $started < 2.5 ) {
			if ( (int) $migration['table'] >= count( $tables ) ) {
				$state['phase'] = 'complete';

				return $state;
			}

			$table = (string) $tables[ (int) $migration['table'] ];

			// Discover the primary column once per table and page through it.
			if ( empty( $migration['pk'] ) || $migration['pk_table'] !== $table ) {
				$columns = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$first   = is_array( $columns ) && isset( $columns[0]['Field'] ) ? (string) $columns[0]['Field'] : '';

				if ( '' === $first ) {
					++$migration['table'];
					$migration['pk']   = '';
					$migration['last'] = 0;
					continue;
				}

				$migration['pk']       = $first;
				$migration['pk_table'] = $table;
				$migration['last']     = 0;
			}

			$pk   = (string) $migration['pk'];
			$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->prepare( "SELECT * FROM `{$table}` WHERE `{$pk}` > %d ORDER BY `{$pk}` ASC LIMIT 200", (int) $migration['last'] ),
				ARRAY_A
			);
			$rows = is_array( $rows ) ? $rows : array();

			foreach ( $rows as $row ) {
				$changes = array();

				foreach ( $row as $column => $value ) {
					if ( ! in_array( $column, $text, true ) || ! is_string( $value ) || '' === $value ) {
						continue;
					}

					$updated = WBM_Url_Rewrite::rewrite( $value, $map );

					if ( $updated !== $value ) {
						$changes[ $column ] = $updated;
					}
				}

				if ( $changes ) {
					$wpdb->update( $table, $changes, array( $pk => $row[ $pk ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				}

				$migration['last'] = (int) $row[ $pk ];
			}

			if ( count( $rows ) < 200 ) {
				++$migration['table'];
				$migration['pk']   = '';
				$migration['last'] = 0;
			}

			$state['migration'] = $migration;
		}

		return $state;
	}

	/**
	 * Remove the staging workspace and any decompressed tar.
	 *
	 * @param array<string,mixed> $state Job state.
	 */
	private function cleanup( array $state ): void {
		$storage = WBM_Storage::instance();

		if ( ! empty( $state['stage'] ) ) {
			$storage->remove_tree( (string) $state['stage'] );
		}

		if ( ! empty( $state['tar_path'] ) && is_file( (string) $state['tar_path'] ) ) {
			@unlink( (string) $state['tar_path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		// A completed restore makes its own safety snapshot redundant. A failed or
		// cancelled one keeps it, because that file is the way back.
		if ( 'complete' === ( $state['status'] ?? '' ) && ! empty( $state['safety'] ) && is_file( (string) $state['safety'] ) ) {
			@unlink( (string) $state['safety'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Shape the state into the payload the restore UI polls.
	 *
	 * @param array<string,mixed> $state Job state.
	 * @return array<string,mixed>
	 */
	private function public_state( array $state ): array {
		$entries = max( 1, count( (array) $state['entries'] ) );
		$index   = (int) ( $state['index'] ?? 0 );
		$bands   = array(
			'verify'   => array( 0, 40 ),
			'stage'    => array( 40, 70 ),
			'apply'    => array( 70, 90 ),
			'database' => array( 90, 98 ),
			'migrate'  => array( 98, 99 ),
		);
		$band    = $bands[ $state['phase'] ] ?? array( 0, 100 );
		$within  = 0.0;

		if ( 'database' === $state['phase'] ) {
			$dump = trailingslashit( (string) $state['stage'] ) . 'database.sql';
			$size = is_file( $dump ) ? (int) filesize( $dump ) : 0;

			$within = $size > 0 ? min( 1, (int) ( $state['sql_offset'] ?? 0 ) / $size ) : 0.0;
		} else {
			$within = min( 1, $index / $entries );
		}

		$progress = (int) min( 99, $band[0] + ( ( $band[1] - $band[0] ) * $within ) );
		$messages = array(
			'verify'   => __( 'Checking every file against the archive checksums…', 'wp-backup-manager' ),
			'stage'    => __( 'Staging files from the archive…', 'wp-backup-manager' ),
			'apply'    => __( 'Copying files into place…', 'wp-backup-manager' ),
			'database' => __( 'Importing the database…', 'wp-backup-manager' ),
			'migrate'  => __( 'Updating site URLs…', 'wp-backup-manager' ),
		);

		return array(
			'done'      => false,
			'status'    => (string) ( $state['status'] ?? 'running' ),
			'progress'  => $progress,
			'percent'   => $progress,
			'phase'     => (string) $state['phase'],
			'message'   => $messages[ $state['phase'] ] ?? __( 'Restoring…', 'wp-backup-manager' ),
			'index'     => $index,
			'total'     => $entries,
			'applied'   => (int) ( $state['applied'] ?? 0 ),
			'rows'      => (int) ( $state['rows_imported'] ?? 0 ),
			'backup_id' => (string) ( $state['backup_id'] ?? '' ),
			'scope'     => (array) $state['scope'],
			'safety'    => (string) ( $state['safety'] ?? '' ),
		);
	}
}
