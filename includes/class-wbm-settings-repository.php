<?php
/**
 * Settings persistence.
 *
 * The UI writes every value through this repository so phase 2 engines can
 * read a single, validated source of truth (option `wbm_settings`).
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Repository for plugin settings.
 */
class WBM_Settings_Repository {

	/**
	 * Grouped default settings.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function defaults(): array {
		return array(
			'general'     => array(
				'format'            => 'zip',
				'scope'             => array( 'database', 'uploads', 'themes', 'plugins' ),
				'compression_level' => 6,
				'naming'            => 'wbm-{site}-{date}-{time}',
			),
			'storage'     => array(
				'local_dir'       => 'wp-content/uploads/backups',
				'remote_enabled'  => false,
				'remote_provider' => 's3',
				's3_bucket'       => '',
				's3_region'       => 'auto',
				's3_endpoint'     => '',
				's3_prefix'       => 'backups/',
				's3_key'          => '',
				's3_secret'       => '',
			),
			'retention'   => array(
				'auto_cleanup' => true,
				'max_backups'  => 10,
			),
			'performance' => array(
				'file_batch' => 500,
				'db_batch'   => 1000,
				'timeout'    => 300,
				'chunked'    => true,
				'resume'     => true,
			),
			'security'    => array(
				'protect_dir' => true,
				'encrypt'     => false,
			),
		);
	}

	/**
	 * All stored settings, merged over the defaults.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function all(): array {
		$stored = get_option( WBM_OPTION_SETTINGS, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$merged = self::defaults();

		foreach ( $merged as $group => $values ) {
			if ( isset( $stored[ $group ] ) && is_array( $stored[ $group ] ) ) {
				$merged[ $group ] = array_merge( $values, $stored[ $group ] );
			}
		}

		return $merged;
	}

	/**
	 * Read one value.
	 *
	 * @param string $group   Settings group.
	 * @param string $key      Field key.
	 * @param mixed  $fallback Value returned when the field is unset.
	 * @return mixed
	 */
	public static function get( string $group, string $key, $fallback = null ) {
		$all = self::all();

		return $all[ $group ][ $key ] ?? $fallback;
	}

	/**
	 * Persist a full settings array after sanitisation.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,array<string,mixed>> Saved settings.
	 */
	public static function update( array $input ): array {
		$clean = self::sanitize( $input );

		update_option( WBM_OPTION_SETTINGS, $clean );

		return $clean;
	}

	/**
	 * Sanitise every known field, keeping unknown keys out of the option.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize( array $input ): array {
		$current = self::all();
		$clean   = $current;
		$scopes  = array_keys( WBM_Data::scopes() );

		if ( isset( $input['general'] ) && is_array( $input['general'] ) ) {
			$general = $input['general'];

			$format                     = isset( $general['format'] ) ? sanitize_key( $general['format'] ) : 'zip';
			$clean['general']['format'] = in_array( $format, array( 'zip', 'zstd', 'xz' ), true ) ? $format : 'zip';

			$scope                     = isset( $general['scope'] ) && is_array( $general['scope'] ) ? array_map( 'sanitize_key', $general['scope'] ) : array();
			$clean['general']['scope'] = array_values( array_intersect( $scope, $scopes ) );

			$level                                 = isset( $general['compression_level'] ) ? absint( $general['compression_level'] ) : 6;
			$clean['general']['compression_level'] = max( 1, min( 9, $level ) );

			$clean['general']['naming'] = sanitize_text_field( (string) ( $general['naming'] ?? '' ) );
		}

		if ( isset( $input['storage'] ) && is_array( $input['storage'] ) ) {
			$storage = $input['storage'];

			$dir                           = sanitize_text_field( (string) ( $storage['local_dir'] ?? '' ) );
			$dir                           = trim( str_replace( array( '..', '\\' ), '', $dir ), '/' );
			$clean['storage']['local_dir'] = '' !== $dir ? $dir : $current['storage']['local_dir'];

			$clean['storage']['remote_enabled']  = ! empty( $storage['remote_enabled'] );
			$provider                            = sanitize_key( (string) ( $storage['remote_provider'] ?? 's3' ) );
			$clean['storage']['remote_provider'] = in_array( $provider, array( 's3' ), true ) ? $provider : 's3';
			$clean['storage']['s3_bucket']       = sanitize_text_field( (string) ( $storage['s3_bucket'] ?? '' ) );
			$clean['storage']['s3_region']       = sanitize_text_field( (string) ( $storage['s3_region'] ?? '' ) );
			$clean['storage']['s3_endpoint']     = esc_url_raw( (string) ( $storage['s3_endpoint'] ?? '' ) );
			$clean['storage']['s3_prefix']       = sanitize_text_field( (string) ( $storage['s3_prefix'] ?? '' ) );
			$clean['storage']['s3_key']          = sanitize_text_field( (string) ( $storage['s3_key'] ?? '' ) );

			// Secrets are write-only: an empty field keeps the stored value.
			$secret = isset( $storage['s3_secret'] ) ? trim( (string) $storage['s3_secret'] ) : '';
			if ( '' !== $secret ) {
				$clean['storage']['s3_secret'] = sanitize_text_field( $secret );
			}
		}

		if ( isset( $input['retention'] ) && is_array( $input['retention'] ) ) {
			$retention = $input['retention'];

			$clean['retention']['auto_cleanup'] = ! empty( $retention['auto_cleanup'] );

			$max                               = absint( $retention['max_backups'] ?? 10 );
			$clean['retention']['max_backups'] = max( 1, min( 100, $max ) );
		}

		if ( isset( $input['performance'] ) && is_array( $input['performance'] ) ) {
			$performance = $input['performance'];

			$clean['performance']['file_batch'] = max( 50, min( 5000, absint( $performance['file_batch'] ?? 500 ) ) );
			$clean['performance']['db_batch']   = max( 100, min( 10000, absint( $performance['db_batch'] ?? 1000 ) ) );
			$clean['performance']['timeout']    = max( 30, min( 3600, absint( $performance['timeout'] ?? 300 ) ) );
			$clean['performance']['chunked']    = ! empty( $performance['chunked'] );
			$clean['performance']['resume']     = ! empty( $performance['resume'] );
		}

		if ( isset( $input['security'] ) && is_array( $input['security'] ) ) {
			$clean['security']['protect_dir'] = ! empty( $input['security']['protect_dir'] );
			$clean['security']['encrypt']     = ! empty( $input['security']['encrypt'] );
		}

		return $clean;
	}

	/**
	 * Activation defaults. Safe to call repeatedly.
	 */
	public static function install_defaults(): void {
		if ( false === get_option( WBM_OPTION_SETTINGS, false ) ) {
			add_option( WBM_OPTION_SETTINGS, self::defaults() );
		}

		if ( false === get_option( WBM_OPTION_SCHEDULES, false ) ) {
			add_option( WBM_OPTION_SCHEDULES, WBM_Data::seed_schedules() );
		}
	}
}
