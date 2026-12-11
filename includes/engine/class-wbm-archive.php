<?php
/**
 * Archive writing, inspection and extraction.
 *
 * ZIP is the primary format (ZipArchive, with a Phar fallback). tar.zst is used
 * only when the zstd binary and Phar are both present. Every archive carries a
 * `wbm-manifest.json` with a per-entry SHA-256 checksum, which is what makes an
 * integrity check meaningful before a restore overwrites anything.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- Exception messages are operator diagnostics: they reach WP_Error, admin notices and WP-CLI output as plain text and are escaped at every point where HTML is rendered. Nothing in this class echoes markup.

/**
 * Archive engine.
 */
final class WBM_Archive {

	/**
	 * Manifest filename inside the archive.
	 */
	const MANIFEST = 'wbm-manifest.json';

	/**
	 * Manifest format version.
	 */
	const FORMAT_VERSION = 1;

	/**
	 * Runtime capabilities, probed once per request.
	 *
	 * @return array<string,mixed>
	 */
	public static function capabilities(): array {
		static $cache = null;

		if ( is_array( $cache ) ) {
			return $cache;
		}

		$proc = function_exists( 'proc_open' );
		$phar = class_exists( 'PharData' );
		$zstd = self::binary( 'zstd' );
		$xz   = self::binary( 'xz' );
		$high = '';

		if ( $proc && $phar ) {
			if ( $zstd ) {
				$high = 'zstd';
			} elseif ( $xz ) {
				$high = 'xz';
			}
		}

		$cache = array(
			'zip'       => class_exists( 'ZipArchive' ) || $phar,
			'zip_ext'   => class_exists( 'ZipArchive' ),
			'phar'      => $phar,
			'proc_open' => $proc,
			'zstd'      => $proc && $phar && (bool) $zstd,
			'xz'        => $proc && $phar && (bool) $xz,
			'zstd_bin'  => $zstd,
			'xz_bin'    => $xz,
			'high'      => $high,
			'free'      => WBM_Storage::instance()->free_space(),
		);

		return $cache;
	}

	/**
	 * Locate a compression binary.
	 *
	 * @param string $name Binary name.
	 */
	/**
	 * Locate a compression binary on this host.
	 *
	 * Checks the usual Unix locations and every directory on PATH, with and
	 * without a .exe suffix, so Windows hosts are covered too.
	 *
	 * @param string $name Binary name.
	 */
	private static function binary( string $name ): ?string {
		static $cache = array();

		if ( array_key_exists( $name, $cache ) ) {
			return $cache[ $name ];
		}

		/**
		 * Filter a compression binary path.
		 *
		 * Hosts that keep binaries outside PATH can point the plugin at one.
		 *
		 * @param string|null $path Detected path, if any.
		 * @param string      $name Binary name, zstd or xz.
		 */
		$filtered = apply_filters( 'wbm_compression_binary', null, $name );

		if ( is_string( $filtered ) && '' !== $filtered && is_file( $filtered ) && is_executable( $filtered ) ) {
			$cache[ $name ] = $filtered;

			return $filtered;
		}

		$dirs = array( '/usr/bin', '/usr/local/bin', '/opt/homebrew/bin', '/bin', '/usr/local/sbin' );
		$path = (string) getenv( 'PATH' );

		if ( '' !== $path ) {
			foreach ( explode( PATH_SEPARATOR, $path ) as $dir ) {
				$dir = trim( $dir );

				if ( '' !== $dir ) {
					$dirs[] = rtrim( $dir, '/\\' );
				}
			}
		}

		foreach ( array_unique( $dirs ) as $dir ) {
			foreach ( array( $name, $name . '.exe' ) as $file ) {
				$candidate = $dir . DIRECTORY_SEPARATOR . $file;

				if ( is_file( $candidate ) && is_executable( $candidate ) ) {
					$cache[ $name ] = $candidate;

					return $candidate;
				}
			}
		}

		$cache[ $name ] = null;

		return null;
	}

	/**
	 * File extension for a method.
	 *
	 * @param string $method Compression method key.
	 */
	public static function extension( string $method ): string {
		if ( 'zstd' === $method ) {
			return '.tar.zst';
		}

		if ( 'xz' === $method ) {
			return '.tar.xz';
		}

		return '.zip';
	}

	/**
	 * Compression level for a method, clamped to what the format accepts.
	 *
	 * @param string $method Compression method key.
	 */
	public static function level( string $method ): int {
		$level = (int) WBM_Settings_Repository::get( 'general', 'compression_level', 6 );

		if ( 'zstd' === $method ) {
			return max( 1, min( 19, $level ) );
		}

		if ( 'xz' === $method ) {
			// XZ presets run 0-9; preset 0 means "fast", not "store".
			return max( 0, min( 9, $level ) );
		}

		return max( 1, min( 9, $level ) );
	}

	/**
	 * Append up to a fixed number of files to an archive, keeping the request bounded.
	 *
	 * The archive is opened, extended and closed on every call, so a large tree is
	 * compressed across several engine steps instead of one long request.
	 *
	 * @param string               $path    Archive path.
	 * @param array<string,string> $files   Archive entry => source path.
	 * @param bool                 $create  Whether this is the first batch.
	 * @return int Number of files added.
	 */
	public static function add_batch( string $path, array $files, bool $create ): int {
		if ( ! $files ) {
			return 0;
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			if ( $create ) {
				self::create_zip_with_phar( $path, $files, array() );
			} else {
				$zip = new PharData( $path, FilesystemIterator::SKIP_DOTS, null, Phar::ZIP );

				foreach ( $files as $entry => $source ) {
					if ( is_file( $source ) ) {
						$zip->addFile( $source, $entry );
					}
				}

				unset( $zip );
			}

			return count( $files );
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $path, $create ? ( ZipArchive::CREATE | ZipArchive::OVERWRITE ) : ZipArchive::CREATE ) ) {
			throw new RuntimeException( 'Could not open the archive for writing.' );
		}

		$level  = self::level( 'zip' );
		$stored = '/\.(?:jpe?g|png|gif|webp|avif|mp4|mov|webm|mp3|zip|gz|zst|xz|bz2|br|pdf)$/i';
		$added  = 0;

		foreach ( $files as $entry => $source ) {
			if ( ! is_file( $source ) ) {
				continue;
			}

			if ( ! $zip->addFile( $source, $entry ) ) {
				$zip->close();
				throw new RuntimeException( 'Could not add ' . sanitize_text_field( (string) $entry ) . ' to the archive.' );
			}

			$zip->setCompressionName( $entry, preg_match( $stored, (string) $entry ) ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE, $level );
			++$added;
		}

		if ( ! $zip->close() ) {
			throw new RuntimeException( 'Could not write the archive batch to disk.' );
		}

		return $added;
	}

	/**
	 * Write the manifest into an existing archive.
	 *
	 * @param string              $path     Archive path.
	 * @param array<string,mixed> $manifest Manifest payload.
	 */
	public static function add_manifest( string $path, array $manifest ): void {
		$payload = (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();

			if ( true !== $zip->open( $path, ZipArchive::CREATE ) ) {
				throw new RuntimeException( 'Could not reopen the archive to write its manifest.' );
			}

			$zip->addFromString( self::MANIFEST, $payload );
			$zip->close();

			return;
		}

		$zip = new PharData( $path, FilesystemIterator::SKIP_DOTS, null, Phar::ZIP );
		$zip->addFromString( self::MANIFEST, $payload );
		unset( $zip );
	}

	/**
	 * Human label for an archive filename.
	 *
	 * @param string $filename Archive filename.
	 */
	public static function method_from_filename( string $filename ): string {
		if ( str_ends_with( $filename, '.tar.zst' ) ) {
			return 'zstd';
		}

		if ( str_ends_with( $filename, '.tar.xz' ) ) {
			return 'xz';
		}

		return 'zip';
	}

	/**
	 * Create an archive from a list of files plus the manifest.
	 *
	 * @param string              $method   Compression method key.
	 * @param string              $path     Destination archive path.
	 * @param iterable            $files    Archive entry => source path.
	 * @param array<string,mixed> $manifest Manifest payload.
	 * @param callable|null       $progress Optional callback receiving the entry count.
	 */
	public static function create( string $method, string $path, iterable $files, array $manifest, ?callable $progress = null ): void {
		if ( 'zip' !== $method ) {
			self::create_tar( $method, $path, $files, $manifest, $progress );

			return;
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			self::create_zip_with_phar( $path, $files, $manifest, $progress );

			return;
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Could not create the ZIP archive in the backup directory.' );
		}

		$level  = self::level( 'zip' );
		$count  = 0;
		$stored = '/\.(?:jpe?g|png|gif|webp|avif|mp4|mov|webm|mp3|zip|gz|zst|xz|bz2|br|pdf)$/i';

		foreach ( $files as $entry => $source ) {
			if ( ! is_file( $source ) ) {
				continue;
			}

			if ( ! $zip->addFile( $source, $entry ) ) {
				$zip->close();
				throw new RuntimeException( 'Could not add ' . sanitize_text_field( (string) $entry ) . ' to the archive.' );
			}

			// Already-compressed payloads are stored rather than deflated again.
			$zip->setCompressionName( $entry, preg_match( $stored, (string) $entry ) ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE, $level );

			++$count;

			if ( null !== $progress && 0 === $count % 500 ) {
				$progress( $count );
			}
		}

		$zip->addFromString( self::MANIFEST, (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

		if ( ! $zip->close() ) {
			throw new RuntimeException( 'Could not finalize the ZIP archive.' );
		}

		if ( null !== $progress ) {
			$progress( $count );
		}
	}

	/**
	 * Append a batch of files to a tar that is being built across requests.
	 *
	 * The tar is written by hand rather than through PharData. Phar rewrites the
	 * whole archive on every add, which turns a batched build into quadratic work
	 * (measured: 37-93 s per batch on this site); appending 512-byte headers with
	 * fwrite costs only the size of the batch.
	 *
	 * @param string               $tar_path Tar path, created when missing.
	 * @param array<string,string> $files    Archive entry => source path.
	 * @return int Number of entries added.
	 */
	public static function append_tar( string $tar_path, array $files, bool $create = false ): int {
		if ( $create ) {
			@unlink( $tar_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$handle = fopen( $tar_path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $handle ) {
			throw new RuntimeException( 'Could not open the tar archive for writing.' );
		}

		$count = 0;

		try {
			foreach ( $files as $entry => $source ) {
				if ( ! is_file( $source ) ) {
					continue;
				}

				self::tar_write_file( $handle, (string) $entry, (string) $source );
				++$count;
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $count;
	}

	/**
	 * Write one file entry into an open tar stream.
	 *
	 * @param resource $handle Open tar file handle.
	 * @param string   $entry  Archive path.
	 * @param string   $source Absolute source path.
	 */
	private static function tar_write_file( $handle, string $entry, string $source ): void {
		$size = (int) filesize( $source );
		$time = (int) filemtime( $source );

		if ( false === fwrite( $handle, self::tar_header( $entry, $size, $time ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			throw new RuntimeException( 'Could not write the tar header for ' . esc_html( $entry ) . '.' );
		}

		$input = fopen( $source, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $input ) {
			throw new RuntimeException( 'Could not read ' . esc_html( $source ) . ' for the tar archive.' );
		}

		$written = 0;

		try {
			while ( ! feof( $input ) ) {
				$chunk = fread( $input, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

				if ( false === $chunk || '' === $chunk ) {
					break;
				}

				if ( false === fwrite( $handle, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					throw new RuntimeException( 'Could not write ' . esc_html( $entry ) . ' into the tar archive.' );
				}

				$written += strlen( $chunk );
			}
		} finally {
			fclose( $input ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		if ( $written !== $size ) {
			throw new RuntimeException( 'The file changed while it was being archived: ' . esc_html( $entry ) . '.' );
		}

		$pad = ( 512 - ( $size % 512 ) ) % 512;

		if ( $pad > 0 ) {
			fwrite( $handle, str_repeat( "\0", $pad ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
	}

	/**
	 * Build a 512-byte ustar header.
	 *
	 * @param string $entry Archive path.
	 * @param int    $size  Content length in bytes.
	 * @param int    $time  Modification time.
	 * @return string Header block.
	 */
	private static function tar_header( string $entry, int $size, int $time ): string {
		$name   = str_replace( array( '\\', "\0" ), array( '/', '' ), $entry );
		$prefix = '';

		if ( strlen( $name ) > 100 ) {
			$split = strrpos( substr( $name, 0, 155 ), '/' );

			if ( false === $split ) {
				throw new RuntimeException( 'The path is too long for the tar format: ' . esc_html( $entry ) . '.' );
			}

			$prefix = substr( $name, 0, $split );
			$name   = substr( $name, $split + 1 );

			if ( strlen( $name ) > 100 || strlen( $prefix ) > 155 ) {
				throw new RuntimeException( 'The path is too long for the tar format: ' . esc_html( $entry ) . '.' );
			}
		}

		$header  = str_pad( $name, 100, "\0" );
		$header .= '0000644' . "\0";                       // Mode.
		$header .= '0000000' . "\0";                       // Owner id.
		$header .= '0000000' . "\0";                       // Group id.
		$header .= str_pad( decoct( $size ), 11, '0', STR_PAD_LEFT ) . "\0";
		$header .= str_pad( decoct( $time ), 11, '0', STR_PAD_LEFT ) . "\0";
		$header .= str_repeat( ' ', 8 );                   // Checksum placeholder.
		$header .= '0';                                    // Regular file.
		$header .= str_pad( '', 100, "\0" );               // Link name.
		$header .= "ustar\0" . '00';                       // Magic and version.
		$header .= str_pad( 'www-data', 32, "\0" );        // Owner name.
		$header .= str_pad( 'www-data', 32, "\0" );        // Group name.
		$header .= '0000000' . "\0";                       // Device major.
		$header .= '0000000' . "\0";                       // Device minor.
		$header .= str_pad( $prefix, 155, "\0" );
		$header .= str_repeat( "\0", 12 );                  // Trailing padding.

		$sum = 0;
		$len = strlen( $header );

		for ( $i = 0; $i < $len; $i++ ) {
			$sum += ord( $header[ $i ] );
		}

		return substr_replace( $header, str_pad( decoct( $sum ), 6, '0', STR_PAD_LEFT ) . "\0 ", 148, 8 );
	}

	/**
	 * Write the manifest into the tar that is being built.
	 *
	 * @param string              $tar_path Tar path.
	 * @param array<string,mixed> $manifest Manifest payload.
	 */
	public static function append_tar_manifest( string $tar_path, array $manifest ): void {
		$json   = (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		$handle = fopen( $tar_path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( ! $handle ) {
			throw new RuntimeException( 'Could not open the tar archive to write the manifest.' );
		}

		try {
			fwrite( $handle, self::tar_header( self::MANIFEST, strlen( $json ), time() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			fwrite( $handle, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

			$pad = ( 512 - ( strlen( $json ) % 512 ) ) % 512;

			if ( $pad > 0 ) {
				fwrite( $handle, str_repeat( "\0", $pad ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			}

			// Two empty blocks terminate a tar stream.
			fwrite( $handle, str_repeat( "\0", 1024 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * Compress a finished tar into the final archive.
	 *
	 * The compressor runs as an external process that writes straight to the
	 * archive file, so neither the tar nor the output is buffered in PHP memory.
	 *
	 * @param string $codec    zstd or xz.
	 * @param string $tar_path Source tar.
	 * @param string $path     Destination archive.
	 */
	public static function compress_tar( string $codec, string $tar_path, string $path ): void {
		$capabilities = self::capabilities();

		if ( empty( $capabilities[ $codec ] ) ) {
			throw new RuntimeException( 'The ' . sanitize_text_field( $codec ) . ' compressor is not available on this server.' );
		}

		if ( ! is_file( $tar_path ) ) {
			throw new RuntimeException( 'The tar archive to compress is missing.' );
		}

		$binary = 'zstd' === $codec ? (string) $capabilities['zstd_bin'] : (string) $capabilities['xz_bin'];
		$level  = self::level( $codec );

		if ( 'zstd' === $codec ) {
			$command = array( $binary, '-q', '-' . $level, '-f', $tar_path, '-o', $path );
			$stdio   = array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			);
		} else {
			$command = array( $binary, '-q', '-' . $level, '-c', $tar_path );
			$stdio   = array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'file', $path, 'w' ),
				2 => array( 'pipe', 'w' ),
			);
		}

		$process = proc_open( $command, $stdio, $pipes );

		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Could not start the ' . sanitize_text_field( $codec ) . ' compressor.' );
		}

		fclose( $pipes[0] );

		if ( isset( $pipes[1] ) && is_resource( $pipes[1] ) ) {
			fclose( $pipes[1] );
		}

		$error = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[2] );

		if ( 0 !== proc_close( $process ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			throw new RuntimeException( 'The ' . sanitize_text_field( $codec ) . ' compressor failed: ' . sanitize_text_field( $error ) );
		}
	}

	/**
	 * Create a tar.zst or tar.xz archive in one call.
	 *
	 * The tar is assembled on disk and piped through the compressor, so the
	 * archive is never held in memory and the site tree is only read once.
	 *
	 * @param string              $codec    zstd or xz.
	 * @param string              $path     Destination archive path.
	 * @param iterable            $files    Archive entry => source path.
	 * @param array<string,mixed> $manifest Manifest payload.
	 * @param callable|null       $progress Optional progress callback.
	 */
	private static function create_tar( string $codec, string $path, iterable $files, array $manifest, ?callable $progress = null ): void {
		$capabilities = self::capabilities();

		if ( empty( $capabilities[ $codec ] ) || ! $capabilities['phar'] ) {
			throw new RuntimeException( 'The ' . sanitize_text_field( $codec ) . ' compressor is not available on this server.' );
		}

		$binary   = 'zstd' === $codec ? (string) $capabilities['zstd_bin'] : (string) $capabilities['xz_bin'];
		$level    = self::level( $codec );
		$tar_path = $path . '.tmp.tar';
		@unlink( $tar_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		try {
			$tar   = new PharData( $tar_path );
			$count = 0;

			foreach ( $files as $entry => $source ) {
				if ( ! is_file( $source ) ) {
					continue;
				}

				// PharData::addFile() returns void in PHP 8, so success is proven by
				// the entry existing in the archive rather than by a return value.
				try {
					$tar->addFile( $source, $entry );
				} catch ( Throwable $error ) {
					throw new RuntimeException( 'Could not add ' . sanitize_text_field( (string) $entry ) . ' to the tar archive: ' . $error->getMessage() );
				}

				if ( ! $tar->offsetExists( $entry ) ) {
					throw new RuntimeException( 'Could not add ' . sanitize_text_field( (string) $entry ) . ' to the tar archive.' );
				}

				++$count;

				if ( null !== $progress && 0 === $count % 500 ) {
					$progress( $count );
				}
			}

			$tar->addFromString( self::MANIFEST, (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			unset( $tar );

			if ( 'zstd' === $codec ) {
				// zstd takes a named output file.
				$command = array( $binary, '-q', '-' . $level, '-f', $tar_path, '-o', $path );
				$stdio   = array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				);
			} else {
				// xz streams to stdout, redirected straight into the archive file.
				$command = array( $binary, '-q', '-' . $level, '-c', $tar_path );
				$stdio   = array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'file', $path, 'w' ),
					2 => array( 'pipe', 'w' ),
				);
			}

			$process = proc_open( $command, $stdio, $pipes );

			if ( ! is_resource( $process ) ) {
				throw new RuntimeException( 'Could not start the ' . sanitize_text_field( $codec ) . ' compressor.' );
			}

			fclose( $pipes[0] );

			if ( isset( $pipes[1] ) && is_resource( $pipes[1] ) ) {
				fclose( $pipes[1] );
			}

			$error = (string) stream_get_contents( $pipes[2] );
			fclose( $pipes[2] );

			if ( 0 !== proc_close( $process ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				throw new RuntimeException( 'The ' . sanitize_text_field( $codec ) . ' compressor failed: ' . sanitize_text_field( $error ) );
			}

			if ( null !== $progress ) {
				$progress( $count );
			}
		} finally {
			unset( $tar );
			@unlink( $tar_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	/**
	 * Phar-based ZIP writer used when ext-zip is missing.
	 *
	 * @param string              $path     Destination archive path.
	 * @param iterable            $files    Archive entry => source path.
	 * @param array<string,mixed> $manifest Manifest payload.
	 * @param callable|null       $progress Optional progress callback.
	 */
	private static function create_zip_with_phar( string $path, iterable $files, array $manifest, ?callable $progress = null ): void {
		if ( ! class_exists( 'PharData' ) ) {
			throw new RuntimeException( 'Archiving requires the ZipArchive or Phar extension.' );
		}

		try {
			$zip   = new PharData( $path, FilesystemIterator::SKIP_DOTS, null, Phar::ZIP );
			$count = 0;

			foreach ( $files as $entry => $source ) {
				if ( ! is_file( $source ) ) {
					continue;
				}

				if ( ! $zip->addFile( $source, $entry ) ) {
					throw new RuntimeException( 'Could not add ' . sanitize_text_field( (string) $entry ) . ' to the archive.' );
				}

				++$count;

				if ( null !== $progress && 0 === $count % 500 ) {
					$progress( $count );
				}
			}

			$zip->addFromString( self::MANIFEST, (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			unset( $zip );

			if ( null !== $progress ) {
				$progress( $count );
			}
		} catch ( Throwable $error ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			throw new RuntimeException( 'Could not create the archive: ' . $error->getMessage(), 0, $error );
		}
	}

	/**
	 * Read and validate the manifest without hashing payloads.
	 *
	 * @param string      $path     Archive path.
	 * @param string|null $tar_path Prepared tar path for tar.zst archives.
	 * @return array<string,mixed> Manifest.
	 */
	public static function read_manifest( string $path, ?string $tar_path = null ): array {
		$raw = null;

		if ( str_ends_with( $path, '.zip' ) ) {
			if ( class_exists( 'ZipArchive' ) ) {
				$zip = new ZipArchive();

				if ( true !== $zip->open( $path ) ) {
					throw new RuntimeException( 'The ZIP archive could not be opened.' );
				}

				try {
					$raw = $zip->getFromName( self::MANIFEST );
				} finally {
					$zip->close();
				}
			} else {
				$zip = new PharData( $path, FilesystemIterator::SKIP_DOTS, null, Phar::ZIP );
				$raw = isset( $zip[ self::MANIFEST ] ) ? $zip[ self::MANIFEST ]->getContent() : false;
			}
		} else {
			$temporary = null;

			if ( ! $tar_path ) {
				$temporary = $path . '.manifest.tmp.tar';
				$tar_path  = $temporary;
				self::prepare_tar( $path, $tar_path );
			}

			try {
				$tar = new PharData( $tar_path );
				$raw = isset( $tar[ self::MANIFEST ] ) ? $tar[ self::MANIFEST ]->getContent() : false;
			} finally {
				unset( $tar );

				if ( $temporary ) {
					@unlink( $temporary ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		}

		$manifest = is_string( $raw ) ? json_decode( $raw, true ) : null;

		if ( ! is_array( $manifest ) ) {
			throw new RuntimeException( 'This archive has no WP Backup Manager manifest, so it cannot be verified.' );
		}

		self::validate_manifest( $manifest );

		return $manifest;
	}

	/**
	 * Full verification: manifest plus every payload checksum.
	 *
	 * @param string      $path     Archive path.
	 * @param string|null $tar_path Prepared tar path for tar.zst archives.
	 * @return array<string,mixed> Manifest.
	 */
	public static function verify( string $path, ?string $tar_path = null ): array {
		$manifest = self::read_manifest( $path, $tar_path );
		$files    = (array) ( $manifest['files'] ?? array() );
		$names    = array_map( 'strval', array_keys( $files ) );
		$total    = count( $names );
		$index    = 0;

		while ( $index < $total ) {
			$next = self::verify_batch( $path, $names, $files, $index, 5.0, $tar_path );

			if ( $next <= $index ) {
				throw new RuntimeException( 'Verification stalled at ' . sanitize_text_field( (string) ( $names[ $index ] ?? '' ) ) . '.' );
			}

			$index = $next;
		}

		return $manifest;
	}

	/**
	 * Verify one archive entry.
	 *
	 * @param string              $path     Archive path.
	 * @param string              $entry    Archive entry.
	 * @param string|array<mixed> $expected Stored checksum.
	 * @param string|null         $tar_path Prepared tar path for tar.zst archives.
	 */
	public static function verify_entry( string $path, string $entry, $expected, ?string $tar_path = null ): void {
		self::with_entry_stream(
			$path,
			$entry,
			$tar_path,
			static function ( $stream ) use ( $expected, $entry ): void {
				self::verify_stream( $stream, $expected, $entry );
			}
		);
	}

	/**
	 * Verify a run of entries, opening the archive once for the whole run.
	 *
	 * Opening a ZIP per entry dominates the cost of a large restore, so the
	 * archive is opened once and entries are verified until the time budget runs
	 * out. Returns the index to continue from on the next call.
	 *
	 * @param string              $path     Archive path.
	 * @param array<int,string>   $names    Entry names in archive order.
	 * @param array<string,mixed> $expected Manifest checksums keyed by entry.
	 * @param int                 $offset   Entry index to start from.
	 * @param float               $budget   Seconds to spend before returning.
	 * @param string|null         $tar_path Prepared tar for a .tar.zst archive.
	 * @return int Index of the next entry to verify.
	 */
	public static function verify_batch( string $path, array $names, array $expected, int $offset, float $budget, ?string $tar_path = null ): int {
		$deadline = microtime( true ) + $budget;
		$index    = max( 0, $offset );
		$total    = count( $names );

		if ( str_ends_with( $path, '.zip' ) && class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();

			if ( true !== $zip->open( $path ) ) {
				throw new RuntimeException( 'Could not open the ZIP archive.' );
			}

			try {
				while ( $index < $total && microtime( true ) < $deadline ) {
					$entry  = (string) $names[ $index ];
					$stream = $zip->getStream( $entry );

					if ( ! is_resource( $stream ) ) {
						throw new RuntimeException( 'The archive is missing ' . sanitize_text_field( $entry ) . '.' );
					}

					try {
						self::verify_stream( $stream, $expected[ $entry ] ?? null, $entry );
					} finally {
						fclose( $stream );
					}

					++$index;
				}
			} finally {
				$zip->close();
			}

			return $index;
		}

		while ( $index < $total && microtime( true ) < $deadline ) {
			$entry = (string) $names[ $index ];
			self::verify_entry( $path, $entry, $expected[ $entry ] ?? null, $tar_path );
			++$index;
		}

		return $index;
	}

	/**
	 * Extract one entry to a destination file.
	 *
	 * @param string      $path        Archive path.
	 * @param string      $entry       Archive entry.
	 * @param string      $destination Destination file.
	 * @param string|null $tar_path    Prepared tar path for tar.zst archives.
	 */
	public static function extract_entry( string $path, string $entry, string $destination, ?string $tar_path = null ): void {
		wp_mkdir_p( dirname( $destination ) );

		$output = fopen( $destination, 'wb' );

		if ( ! is_resource( $output ) ) {
			throw new RuntimeException( 'Could not stage the restore file: ' . sanitize_text_field( $entry ) );
		}

		try {
			self::with_entry_stream(
				$path,
				$entry,
				$tar_path,
				static function ( $stream ) use ( $output, $entry ): void {
					if ( false === stream_copy_to_stream( $stream, $output ) ) {
						throw new RuntimeException( 'Could not stage the restore file: ' . sanitize_text_field( $entry ) );
					}
				}
			);
		} finally {
			fclose( $output );
		}
	}

	/**
	 * Decompress a tar.zst archive to a temporary tar.
	 *
	 * @param string $path     Archive path.
	 * @param string $tar_path Destination tar path.
	 */
	public static function prepare_tar( string $path, string $tar_path ): void {
		$capabilities = self::capabilities();

		$codec = str_ends_with( $path, '.tar.xz' ) ? 'xz' : 'zstd';

		if ( empty( $capabilities[ $codec ] ) || ! $capabilities['phar'] ) {
			throw new RuntimeException( 'Restoring this archive needs the ' . sanitize_text_field( $codec ) . ' binary and the PHP Phar extension.' );
		}

		if ( 'xz' === $codec ) {
			$process = proc_open(
				array( (string) $capabilities['xz_bin'], '-q', '-d', '-c', $path ),
				array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'file', $tar_path, 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
		} else {
			$process = proc_open(
				array( (string) $capabilities['zstd_bin'], '-q', '-d', '-f', $path, '-o', $tar_path ),
				array(
					0 => array( 'pipe', 'r' ),
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
		}

		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Could not start archive decompression.' );
		}

		fclose( $pipes[0] );

		if ( isset( $pipes[1] ) && is_resource( $pipes[1] ) ) {
			fclose( $pipes[1] );
		}

		$error = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[2] );

		if ( 0 !== proc_close( $process ) ) {
			@unlink( $tar_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			throw new RuntimeException( 'Could not decompress the archive: ' . sanitize_text_field( $error ) );
		}
	}

	/**
	 * Decompress a tar.zst archive once so entries can be read repeatedly.
	 *
	 * @param string $archive Archive path.
	 * @return string|null Prepared tar path, or null for ZIP archives.
	 */
	public static function maybe_prepare_tar( string $archive ): ?string {
		if ( ! str_ends_with( $archive, '.tar.zst' ) && ! str_ends_with( $archive, '.tar.xz' ) ) {
			return null;
		}

		$tar_path = $archive . '.source.tar';
		self::prepare_tar( $archive, $tar_path );

		return $tar_path;
	}

	/**
	 * Stream one archive entry into a callback.
	 *
	 * @param string      $path     Archive path.
	 * @param string      $entry    Archive entry.
	 * @param string|null $tar_path Prepared tar path for tar.zst archives.
	 * @param callable    $callback Receives an open stream.
	 */
	private static function with_entry_stream( string $path, string $entry, ?string $tar_path, callable $callback ): void {
		if ( str_ends_with( $path, '.zip' ) && class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();

			if ( true !== $zip->open( $path ) ) {
				throw new RuntimeException( 'Could not open the ZIP archive.' );
			}

			$stream = $zip->getStream( $entry );

			if ( ! is_resource( $stream ) ) {
				$zip->close();
				throw new RuntimeException( 'The archive is missing ' . sanitize_text_field( $entry ) . '.' );
			}

			try {
				$callback( $stream );
			} finally {
				fclose( $stream );
				$zip->close();
			}

			return;
		}

		$source = str_ends_with( $path, '.zip' ) ? $path : (string) $tar_path;
		$stream = '' === $source ? false : @fopen( 'phar://' . $source . '/' . $entry, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! is_resource( $stream ) ) {
			throw new RuntimeException( 'The archive is missing ' . sanitize_text_field( $entry ) . '.' );
		}

		try {
			$callback( $stream );
		} finally {
			fclose( $stream );
		}
	}

	/**
	 * Reject manifests with traversal paths or unusable checksums.
	 *
	 * @param array<string,mixed> $manifest Decoded manifest.
	 */
	public static function validate_manifest( array $manifest ): void {
		if ( self::FORMAT_VERSION !== ( $manifest['format_version'] ?? null ) || ! isset( $manifest['files'] ) || ! is_array( $manifest['files'] ) ) {
			throw new RuntimeException( 'Unsupported or malformed archive manifest.' );
		}

		foreach ( $manifest['files'] as $entry => $hash ) {
			$valid = is_string( $hash ) && preg_match( '/\A[a-f0-9]{64}\z/i', $hash );

			if ( is_array( $hash ) && 'sha256-chunked-v1' === ( $hash['algorithm'] ?? '' ) && isset( $hash['size'], $hash['chunk_size'], $hash['chunks'] ) ) {
				$valid = is_int( $hash['size'] ) && $hash['size'] >= 0
					&& (int) $hash['chunk_size'] >= 1048576 && (int) $hash['chunk_size'] <= 33554432
					&& is_array( $hash['chunks'] )
					&& count( $hash['chunks'] ) === (int) ceil( $hash['size'] / max( 1, (int) $hash['chunk_size'] ) );

				foreach ( (array) $hash['chunks'] as $chunk ) {
					if ( ! is_string( $chunk ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $chunk ) ) {
						$valid = false;
						break;
					}
				}
			}

			$unsafe = ! is_string( $entry ) || '' === $entry
				|| str_starts_with( $entry, '/' )
				|| (bool) preg_match( '/\A[A-Za-z]:/', $entry )
				|| str_contains( $entry, "\0" )
				|| str_contains( $entry, '\\' )
				|| (bool) preg_match( '#(^|/)\.\.(/|$)#', $entry );

			if ( $unsafe || ! $valid ) {
				throw new RuntimeException( 'The archive manifest contains an unsafe path or an invalid checksum.' );
			}
		}
	}

	/**
	 * Hash a stream and compare it with a stored checksum record.
	 *
	 * @param resource            $stream   Open stream.
	 * @param string|array<mixed> $expected Stored checksum.
	 * @param string              $entry    Archive entry, for messages.
	 */
	private static function verify_stream( $stream, $expected, string $entry ): void {
		if ( is_string( $expected ) ) {
			$hash = hash_init( 'sha256' );

			while ( ! feof( $stream ) ) {
				$part = fread( $stream, 1048576 );

				if ( false === $part ) {
					throw new RuntimeException( 'Could not read the archive payload.' );
				}

				hash_update( $hash, $part );
			}

			if ( ! hash_equals( $expected, hash_final( $hash ) ) ) {
				throw new RuntimeException( 'Checksum mismatch for ' . sanitize_text_field( $entry ) . '.' );
			}

			return;
		}

		$total = 0;

		foreach ( (array) $expected['chunks'] as $chunk_hash ) {
			$remaining = min( (int) $expected['chunk_size'], (int) $expected['size'] - $total );
			$chunk     = '';
			$have      = 0;

			while ( $have < $remaining && ! feof( $stream ) ) {
				$part = fread( $stream, min( 1048576, $remaining - $have ) );

				if ( false === $part || '' === $part ) {
					break;
				}

				$chunk .= $part;
				$have  += strlen( $part );
			}

			if ( $have !== $remaining || ! hash_equals( (string) $chunk_hash, hash( 'sha256', $chunk ) ) ) {
				throw new RuntimeException( 'Checksum mismatch for ' . sanitize_text_field( $entry ) . '.' );
			}

			$total += $have;
		}

		if ( $total !== (int) $expected['size'] || '' !== (string) fread( $stream, 1 ) ) {
			throw new RuntimeException( 'Payload size mismatch for ' . sanitize_text_field( $entry ) . '.' );
		}
	}
}
