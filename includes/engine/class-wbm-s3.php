<?php
/**
 * AWS S3 client (SigV4, no SDK).
 *
 * Everything goes through wp_remote_request(), so the plugin keeps WordPress'
 * HTTP stack (proxies, timeouts, filters) and needs no Composer dependency.
 * Only the calls a backup needs are implemented: upload (single or multipart),
 * download, delete, list.
 *
 * Credentials resolve in this order: WP constants, then storage settings. The
 * stored secret is sealed with AES-256-GCM under a key derived from wp-config
 * salts, so a database-only leak does not expose it.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Minimal S3-compatible object client.
 */
final class WBM_S3 {

	/**
	 * Part size for multipart uploads. S3 requires at least 5 MB.
	 */
	const PART_SIZE = 8388608;

	/** @var string */
	private $region;

	/** @var string */
	private $bucket;

	/** @var string */
	private $endpoint;

	/** @var string */
	private $key;

	/** @var string */
	private $secret;

	/** @var string */
	private $prefix;

	/** @var bool */
	private $path_style;

	/** @var string */
	private $host;

	/** @var string */
	private $scheme;

	/** @var int */
	private $port;

	/**
	 * Construct a client.
	 *
	 * @param array<string,mixed> $config Target and credentials.
	 */
	public function __construct( array $config ) {
		$this->region     = (string) ( $config['region'] ?? 'us-east-1' );
		$this->bucket     = (string) ( $config['bucket'] ?? '' );
		$this->key        = (string) ( $config['key'] ?? '' );
		$this->secret     = (string) ( $config['secret'] ?? '' );
		$this->prefix     = ltrim( (string) ( $config['prefix'] ?? '' ), '/' );
		$this->path_style = ! empty( $config['path_style'] );
		$this->endpoint   = untrailingslashit( (string) ( $config['endpoint'] ?? 'https://s3.' . $this->region . '.amazonaws.com' ) );

		$scheme       = (string) wp_parse_url( $this->endpoint, PHP_URL_SCHEME );
		$base_host    = (string) wp_parse_url( $this->endpoint, PHP_URL_HOST );
		$this->scheme = '' !== $scheme ? $scheme : 'https';
		$this->port   = (int) wp_parse_url( $this->endpoint, PHP_URL_PORT );
		$base_host    = '' !== $base_host ? $base_host : $this->endpoint;
		$this->host   = $this->path_style ? $base_host : $this->bucket . '.' . $base_host;
	}

	/**
	 * Build a client from WP constants or storage settings.
	 */
	public static function from_configuration(): ?self {
		$config = self::credentials();

		if ( '' === $config['bucket'] || '' === $config['key'] || '' === $config['secret'] ) {
			return null;
		}

		return new self( $config );
	}

	/**
	 * Resolve credentials: constants first, then settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function credentials(): array {
		$all    = WBM_Settings_Repository::all();
		$stored = isset( $all['storage'] ) && is_array( $all['storage'] ) ? $all['storage'] : array();
		$flat   = static function ( string $key, string $fallback = '' ) use ( $stored ): string {
			if ( isset( $stored[ 's3_' . $key ] ) && '' !== (string) $stored[ 's3_' . $key ] ) {
				return (string) $stored[ 's3_' . $key ];
			}

			return isset( $stored['s3'][ $key ] ) ? (string) $stored['s3'][ $key ] : $fallback;
		};

		$config = array(
			'region'     => defined( 'WBM_S3_REGION' ) ? (string) WBM_S3_REGION : $flat( 'region', 'us-east-1' ),
			'bucket'     => defined( 'WBM_S3_BUCKET' ) ? (string) WBM_S3_BUCKET : $flat( 'bucket' ),
			'endpoint'   => defined( 'WBM_S3_ENDPOINT' ) ? (string) WBM_S3_ENDPOINT : $flat( 'endpoint' ),
			'key'        => defined( 'WBM_S3_KEY' ) ? (string) WBM_S3_KEY : $flat( 'key' ),
			'secret'     => defined( 'WBM_S3_SECRET' ) ? (string) WBM_S3_SECRET : self::unseal( $flat( 'secret' ) ),
			'prefix'     => defined( 'WBM_S3_PREFIX' ) ? (string) WBM_S3_PREFIX : $flat( 'prefix', 'backups/' ),
			'path_style' => ! empty( $stored['s3_path_style'] ),
		);

		if ( '' === $config['endpoint'] ) {
			$config['endpoint'] = 'https://s3.' . $config['region'] . '.amazonaws.com';
		}

		return $config;
	}

	/**
	 * Seal a secret for storage.
	 *
	 * @param string $secret Plain secret.
	 */
	public static function seal( string $secret ): string {
		if ( '' === $secret || ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}

		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $secret, 'aes-256-gcm', self::seal_key(), OPENSSL_RAW_DATA, $iv, $tag );

		if ( false === $cipher ) {
			return '';
		}

		return base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Open a sealed secret.
	 *
	 * @param string $sealed Stored value.
	 */
	public static function unseal( string $sealed ): string {
		$raw = base64_decode( $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $raw || strlen( $raw ) < 29 || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}

		$iv    = substr( $raw, 0, 12 );
		$tag   = substr( $raw, 12, 16 );
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::seal_key(), OPENSSL_RAW_DATA, $iv, $tag );

		return false === $plain ? '' : $plain;
	}

	/**
	 * Key material for sealing, derived from wp-config salts.
	 */
	private static function seal_key(): string {
		$salt = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : 'wbm-fallback-salt';
		$pep  = defined( 'SECURE_AUTH_SALT' ) ? (string) SECURE_AUTH_SALT : 'wbm-fallback-pepper';

		return hash_hmac( 'sha256', 'wbm-s3-secret', $salt . $pep, true );
	}

	/**
	 * Full remote key for an archive filename.
	 *
	 * @param string $filename Archive filename.
	 */
	public function object_key( string $filename ): string {
		return $this->prefix . sanitize_file_name( $filename );
	}

	/**
	 * Upload a file, using multipart when it exceeds one part.
	 *
	 * @param string $local_path   Local file.
	 * @param string $remote_key   Destination key.
	 * @param string $content_type MIME type.
	 * @return array{ok:bool,message:string,bytes:int}
	 */
	public function upload_file( string $local_path, string $remote_key, string $content_type = 'application/octet-stream' ): array {
		if ( ! is_file( $local_path ) ) {
			return array(
				'ok'      => false,
				'message' => 'The local archive is missing.',
				'bytes'   => 0,
			);
		}

		$size = (int) filesize( $local_path );

		if ( $size <= self::PART_SIZE ) {
			$body     = (string) file_get_contents( $local_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$response = $this->request( 'PUT', $remote_key, array(), $body, array( 'content-type' => $content_type ) );

			return array(
				'ok'      => (bool) $response['ok'],
				'message' => $response['message'],
				'bytes'   => $response['ok'] ? $size : 0,
			);
		}

		return $this->multipart_upload( $local_path, $remote_key, $content_type, $size );
	}

	/**
	 * Multipart upload in PART_SIZE chunks.
	 *
	 * @param string $local_path   Local file.
	 * @param string $remote_key   Destination key.
	 * @param string $content_type MIME type.
	 * @param int    $size         File size.
	 * @return array{ok:bool,message:string,bytes:int}
	 */
	private function multipart_upload( string $local_path, string $remote_key, string $content_type, int $size ): array {
		$init = $this->request( 'POST', $remote_key, array( 'uploads' => '' ), '', array( 'content-type' => $content_type ) );

		if ( ! $init['ok'] ) {
			return array(
				'ok'      => false,
				'message' => 'Could not start a multipart upload: ' . $init['message'],
				'bytes'   => 0,
			);
		}

		if ( ! preg_match( '#<UploadId>([^<]+)</UploadId>#', (string) $init['body'], $match ) ) {
			return array(
				'ok'      => false,
				'message' => 'S3 did not return an upload ID.',
				'bytes'   => 0,
			);
		}

		$upload_id = html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' );
		$handle    = fopen( $local_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$parts     = array();
		$number    = 1;
		$sent      = 0;

		if ( ! is_resource( $handle ) ) {
			return array(
				'ok'      => false,
				'message' => 'Could not read the archive for upload.',
				'bytes'   => 0,
			);
		}

		try {
			while ( ! feof( $handle ) ) {
				$chunk = (string) fread( $handle, self::PART_SIZE );

				if ( '' === $chunk ) {
					break;
				}

				$part = $this->request(
					'PUT',
					$remote_key,
					array(
						'partNumber' => (string) $number,
						'uploadId'   => $upload_id,
					),
					$chunk
				);

				if ( ! $part['ok'] ) {
					$this->request( 'DELETE', $remote_key, array( 'uploadId' => $upload_id ), '' );

					return array(
						'ok'      => false,
						'message' => 'Part ' . $number . ' failed: ' . $part['message'],
						'bytes'   => $sent,
					);
				}

				$etag    = trim( (string) ( $part['headers']['etag'] ?? '' ), '"' );
				$parts[] = '<Part><PartNumber>' . $number . '</PartNumber><ETag>' . $etag . '</ETag></Part>';
				$sent   += strlen( $chunk );

				++$number;
			}
		} finally {
			fclose( $handle );
		}

		$xml  = '<CompleteMultipartUpload>' . implode( '', $parts ) . '</CompleteMultipartUpload>';
		$done = $this->request( 'POST', $remote_key, array( 'uploadId' => $upload_id ), $xml );

		if ( ! $done['ok'] ) {
			return array(
				'ok'      => false,
				'message' => 'Could not complete the upload: ' . $done['message'],
				'bytes'   => $sent,
			);
		}

		return array(
			'ok'      => true,
			'message' => 'Uploaded ' . count( $parts ) . ' part(s), ' . size_format( $size, 2 ) . '.',
			'bytes'   => $size,
		);
	}

	/**
	 * Download an object to a local path.
	 *
	 * @param string $remote_key Destination key.
	 * @param string $local_path Local target.
	 * @return array{ok:bool,message:string}
	 */
	public function download_file( string $remote_key, string $local_path ): array {
		$response = $this->request( 'GET', $remote_key, array(), '' );

		if ( ! $response['ok'] ) {
			return array(
				'ok'      => false,
				'message' => $response['message'],
			);
		}

		$written = file_put_contents( $local_path, (string) $response['body'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		if ( false === $written ) {
			return array(
				'ok'      => false,
				'message' => 'Could not write the downloaded archive.',
			);
		}

		return array(
			'ok'      => true,
			'message' => 'Downloaded ' . size_format( (int) $written, 2 ) . '.',
		);
	}

	/**
	 * Delete an object.
	 *
	 * @param string $remote_key Object key.
	 * @return array{ok:bool,message:string}
	 */
	public function delete_file( string $remote_key ): array {
		$response = $this->request( 'DELETE', $remote_key, array(), '' );

		return array(
			'ok'      => (bool) $response['ok'],
			'message' => $response['message'],
		);
	}

	/**
	 * List objects under the plugin prefix.
	 *
	 * @return array<int,array{key:string,size:int,modified:string}>
	 */
	public function list_objects(): array {
		$response = $this->request(
			'GET',
			'',
			array(
				'list-type' => '2',
				'prefix'    => $this->prefix,
			),
			''
		);

		if ( ! $response['ok'] ) {
			return array();
		}

		$objects = array();

		if ( preg_match_all( '#<Contents>(.*?)</Contents>#s', (string) $response['body'], $matches ) ) {
			foreach ( $matches[1] as $block ) {
				preg_match( '#<Key>([^<]+)</Key>#', $block, $key );
				preg_match( '#<Size>(\d+)</Size>#', $block, $size );
				preg_match( '#<LastModified>([^<]+)</LastModified>#', $block, $modified );

				if ( ! empty( $key[1] ) ) {
					$objects[] = array(
						'key'      => html_entity_decode( $key[1], ENT_QUOTES, 'UTF-8' ),
						'size'     => (int) ( $size[1] ?? 0 ),
						'modified' => (string) ( $modified[1] ?? '' ),
					);
				}
			}
		}

		return $objects;
	}

	/**
	 * Cheap reachability check.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function test_connection(): array {
		$response = $this->request(
			'GET',
			'',
			array(
				'list-type' => '2',
				'max-keys'  => '1',
				'prefix'    => $this->prefix,
			),
			''
		);

		if ( ! $response['ok'] ) {
			return array(
				'ok'      => false,
				'message' => $response['message'],
			);
		}

		return array(
			'ok'      => true,
			'message' => 'Connected to ' . $this->bucket . ' in ' . $this->region . '.',
		);
	}

	/**
	 * Sign and send one request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $key    Object key, or '' for the bucket.
	 * @param array<string,string> $query  Query parameters.
	 * @param string               $body   Request body.
	 * @param array<string,string> $extra  Extra headers.
	 * @return array{ok:bool,message:string,body:string,headers:array<string,string>,code:int}
	 */
	private function request( string $method, string $key, array $query, string $body, array $extra = array() ): array {
		$path = $this->path_style ? '/' . $this->bucket . '/' . $key : '/' . $key;
		$path = (string) preg_replace( '#/+#', '/', $path );
		$uri  = '' === $key && ! $this->path_style ? '/' : implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		$hash = hash( 'sha256', $body );

		$headers                         = $extra;
		$headers['x-amz-content-sha256'] = $hash;
		$signed                          = $this->sign( $method, $uri, $query, $hash, $headers );

		$url = $this->scheme . '://' . $this->host . ( $this->port ? ':' . $this->port : '' ) . $uri;

		if ( $query ) {
			$pairs = array();

			foreach ( $query as $name => $value ) {
				$pairs[ rawurlencode( (string) $name ) ] = rawurlencode( (string) $value );
			}

			ksort( $pairs );
			$url .= '?' . http_build_query( $pairs, '', '&', PHP_QUERY_RFC3986 );
		}

		$response = wp_remote_request(
			$url,
			array(
				'method'  => $method,
				'headers' => $signed,
				'body'    => '' === $body ? null : $body,
				'timeout' => 300,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				'message' => $response->get_error_message(),
				'body'    => '',
				'headers' => array(),
				'code'    => 0,
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$text = (string) wp_remote_retrieve_body( $response );
		$hdrs = array();

		foreach ( (array) wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$hdrs[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}

		if ( $code >= 200 && $code < 300 ) {
			return array(
				'ok'      => true,
				'message' => 'HTTP ' . $code,
				'body'    => $text,
				'headers' => $hdrs,
				'code'    => $code,
			);
		}

		$reason = '';

		if ( preg_match( '#<Message>([^<]*)</Message>#', $text, $match ) ) {
			$reason = html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' );
		}

		return array(
			'ok'      => false,
			'message' => 'HTTP ' . $code . ( '' !== $reason ? ': ' . $reason : '' ),
			'body'    => $text,
			'headers' => $hdrs,
			'code'    => $code,
		);
	}

	/**
	 * Build the SigV4 Authorization header.
	 *
	 * @param string               $method  HTTP method.
	 * @param string               $uri     Canonical URI.
	 * @param array<string,string> $query   Query parameters.
	 * @param string               $hash    Payload hash.
	 * @param array<string,string> $headers Headers, extended with Authorization.
	 * @return array<string,string>
	 */
	public function sign( string $method, string $uri, array $query, string $hash, array $headers ): array {
		$now                             = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$amz_date                        = $now->format( 'Ymd\THis\Z' );
		$scope                           = $now->format( 'Ymd' ) . '/' . $this->region . '/s3/aws4_request';
		$headers['host']                 = $this->host . ( $this->port ? ':' . $this->port : '' );
		$headers['x-amz-date']           = $amz_date;
		$headers['x-amz-content-sha256'] = $hash;

		ksort( $headers );

		$canonical_headers = '';
		$names             = array();

		foreach ( $headers as $name => $value ) {
			if ( 'authorization' === strtolower( (string) $name ) ) {
				continue;
			}

			$lower              = strtolower( (string) $name );
			$canonical_headers .= $lower . ':' . trim( (string) preg_replace( '/\s+/', ' ', (string) $value ) ) . "\n";
			$names[]            = $lower;
		}

		$signed_names = implode( ';', $names );
		$pairs        = array();

		foreach ( $query as $name => $value ) {
			$pairs[ rawurlencode( (string) $name ) ] = rawurlencode( (string) $value );
		}

		ksort( $pairs );
		$flat = array();

		foreach ( $pairs as $name => $value ) {
			$flat[] = $name . '=' . $value;
		}

		$canonical_request = implode(
			"\n",
			array( $method, $uri, implode( '&', $flat ), $canonical_headers, $signed_names, $hash )
		);

		$string_to_sign = "AWS4-HMAC-SHA256\n" . $amz_date . "\n" . $scope . "\n" . hash( 'sha256', $canonical_request );

		$signing_key = hash_hmac( 'sha256', $now->format( 'Ymd' ), 'AWS4' . $this->secret, true );
		$signing_key = hash_hmac( 'sha256', $this->region, $signing_key, true );
		$signing_key = hash_hmac( 'sha256', 's3', $signing_key, true );
		$signing_key = hash_hmac( 'sha256', 'aws4_request', $signing_key, true );
		$signature   = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		$headers['Authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->key . '/' . $scope
			. ', SignedHeaders=' . $signed_names . ', Signature=' . $signature;

		return $headers;
	}

	/**
	 * Describe the configured target without secrets.
	 *
	 * @return array<string,string>
	 */
	public function describe(): array {
		return array(
			'bucket'   => $this->bucket,
			'region'   => $this->region,
			'endpoint' => $this->endpoint,
			'prefix'   => $this->prefix,
			'style'    => $this->path_style ? 'path' : 'virtual-hosted',
		);
	}
}
