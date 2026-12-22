<?php
/**
 * WordPress multisite upload-quota helpers.
 *
 * @package VacuumImageOptimizer\Utils
 */

namespace VacuumImageOptimizer\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps plugin-created upload files within the current site's network quota.
 */
final class UploadQuota {

	/**
	 * Whether the current multisite network enforces upload-space checks.
	 *
	 * @return bool
	 */
	private static function is_enforced(): bool {
		return is_multisite()
			&& ! get_site_option( 'upload_space_check_disabled' )
			&& function_exists( 'get_upload_space_available' );
	}

	/**
	 * Check whether the requested number of bytes fits under the current site quota.
	 *
	 * Single-site installs and networks with quota checks disabled are unrestricted
	 * here, leaving WordPress's own upload and MIME checks unchanged.
	 *
	 * @param int $bytes Estimated bytes that the plugin is about to add to uploads.
	 * @return bool
	 */
	public static function can_write( int $bytes ): bool {
		if ( ! self::is_enforced() || $bytes <= 0 ) {
			return true;
		}

		return max( 0, (int) get_upload_space_available() ) >= $bytes;
	}

	/**
	 * Estimate a conservative bound for one image conversion output.
	 *
	 * The bound covers a 32-bit pixel buffer, the original file's metadata payload,
	 * and format/container overhead. It favors leaving the original untouched over
	 * starting a conversion that could exceed the remaining site quota.
	 *
	 * @param string $path Image path.
	 * @param int    $source_size Source file size in bytes.
	 * @return int
	 */
	public static function estimate_image_write_bytes( string $path, int $source_size ): int {
		$dimensions = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The caller treats an unreadable or malformed image as an unprocessable input.
		if ( ! is_array( $dimensions ) ) {
			return max( 0, $source_size );
		}

		$width       = absint( $dimensions[0] ?? 0 );
		$height      = absint( $dimensions[1] ?? 0 );
		$source_size = max( 0, $source_size );
		if ( 0 === $width || 0 === $height || $height > intdiv( PHP_INT_MAX, 4 ) || $source_size > PHP_INT_MAX - MB_IN_BYTES ) {
			return PHP_INT_MAX;
		}

		$bytes_per_row = 4 * $height;
		if ( $width > intdiv( PHP_INT_MAX - $source_size - MB_IN_BYTES, $bytes_per_row ) ) {
			return PHP_INT_MAX;
		}

		$pixel_bound = $width * $bytes_per_row;
		return max( $source_size, $pixel_bound + $source_size + MB_IN_BYTES );
	}

	/**
	 * Add byte reservations without allowing integer overflow.
	 *
	 * @param int ...$values Byte counts.
	 * @return int
	 */
	public static function sum_bytes( int ...$values ): int {
		$total = 0;
		foreach ( $values as $value ) {
			$value = max( 0, $value );
			if ( $value > PHP_INT_MAX - $total ) {
				return PHP_INT_MAX;
			}
			$total += $value;
		}

		return $total;
	}

	/**
	 * Describe a quota refusal for attachment diagnostics.
	 *
	 * @return string
	 */
	public static function get_blocked_message(): string {
		return __( 'The current site does not have enough WordPress network upload quota for this image file. The original was preserved.', 'vacuum-image-optimizer' );
	}
}
