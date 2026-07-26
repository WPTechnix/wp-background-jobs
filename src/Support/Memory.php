<?php
/**
 * Memory limit helper for converting PHP shorthand values to bytes.
 *
 * @package WPTechnix\WP_Background_Jobs\Support
 */

declare(strict_types=1);

namespace WPTechnix\WP_Background_Jobs\Support;

/**
 * Class Memory.
 *
 * Provides a safe way to resolve the PHP memory limit as a byte count,
 * handling the various formats that `ini_get('memory_limit')` can return.
 */
final class Memory {

	/**
	 * Returns the PHP memory limit in bytes, treating "unlimited" as 1 GB.
	 *
	 * @return int The memory limit in bytes.
	 */
	public static function get_limit(): int {
		$limit = ini_get( 'memory_limit' );

		if ( false === $limit || '' === $limit || '-1' === $limit || '0' === $limit ) {
			return 1_024 * 1_024 * 1_024;
		}

		return self::parse_bytes( $limit );
	}

	/**
	 * Converts a PHP shorthand byte value (for example `256M`) to bytes.
	 *
	 * @param string $value The shorthand value.
	 *
	 * @return int The number of bytes.
	 */
	public static function parse_bytes( string $value ): int {
		$value = trim( $value );
		if ( '' === $value ) {
			return 0;
		}

		$unit        = strtolower( $value[ strlen( $value ) - 1 ] );
		$bytes       = (int) $value;
		$multipliers = [
			'g' => 1_024 ** 3,
			'm' => 1_024 ** 2,
			'k' => 1_024,
		];

		if ( isset( $multipliers[ $unit ] ) ) {
			return $bytes * $multipliers[ $unit ];
		}

		return $bytes;
	}
}
