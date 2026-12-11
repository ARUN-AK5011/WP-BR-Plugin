<?php
/**
 * Serialization-safe URL and path rewriting.
 *
 * A naive `str_replace()` over a database dump breaks serialized values: PHP
 * stores string lengths in the payload (`s:24:"http://old.test/path"`), so
 * changing the URL text without recomputing the length leaves a value that
 * unserialize() rejects. Every value therefore goes through unserialize() →
 * replace → serialize(), which rebuilds the lengths correctly.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rewrite URLs and paths inside plain and serialized values.
 */
final class WBM_Url_Rewrite {

	/**
	 * Rewrite one database value.
	 *
	 * @param mixed                $value Raw column value.
	 * @param array<string,string> $map   Search => replace pairs.
	 * @return mixed The rewritten value, unchanged in type.
	 */
	public static function rewrite( $value, array $map ) {
		if ( ! is_string( $value ) || '' === $value || ! $map ) {
			return $value;
		}

		$trimmed = trim( $value );

		if ( '' !== $trimmed && is_serialized( $trimmed ) ) {
			$data = @unserialize( $trimmed, array( 'allowed_classes' => true ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

			// A serialized boolean false ("b:0;") is valid input, not a failure.
			if ( false !== $data || 'b:0;' === $trimmed ) {
				return serialize( self::walk( $data, $map ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
		}

		return self::replace( $value, $map );
	}

	/**
	 * Replace every needle in a plain string.
	 *
	 * @param string               $value Raw value.
	 * @param array<string,string> $map   Search => replace pairs.
	 * @return string
	 */
	public static function replace( string $value, array $map ): string {
		// Longest needle first: a site URL is usually a prefix of the uploads URL.
		uksort(
			$map,
			static fn( $a, $b ): int => strlen( (string) $b ) <=> strlen( (string) $a )
		);

		foreach ( $map as $search => $replace ) {
			$search = (string) $search;

			if ( '' !== $search && $search !== $replace ) {
				$value = str_replace( $search, (string) $replace, $value );
			}
		}

		return $value;
	}

	/**
	 * Walk a decoded structure, rewriting strings in place.
	 *
	 * @param mixed                $data Decoded value.
	 * @param array<string,string> $map  Search => replace pairs.
	 * @return mixed
	 */
	private static function walk( $data, array $map ) {
		if ( is_string( $data ) ) {
			// Values can be serialized inside serialized data, so re-enter once.
			$inner = trim( $data );

			if ( '' !== $inner && is_serialized( $inner ) ) {
				$decoded = @unserialize( $inner, array( 'allowed_classes' => true ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

				if ( false !== $decoded || 'b:0;' === $inner ) {
					return serialize( self::walk( $decoded, $map ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				}
			}

			return self::replace( $data, $map );
		}

		if ( is_array( $data ) ) {
			foreach ( $data as $key => $item ) {
				if ( is_string( $key ) && '' !== $key ) {
					$new_key = self::replace( $key, $map );

					if ( $new_key !== $key ) {
						unset( $data[ $key ] );
						$data[ $new_key ] = self::walk( $item, $map );
						continue;
					}
				}

				$data[ $key ] = self::walk( $item, $map );
			}

			return $data;
		}

		if ( is_object( $data ) ) {
			foreach ( get_object_vars( $data ) as $key => $item ) {
				$data->{$key} = self::walk( $item, $map );
			}
		}

		return $data;
	}
}
