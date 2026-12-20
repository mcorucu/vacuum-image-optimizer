<?php
/**
 * Image format and eligibility helpers.
 *
 * @package VacuumImageOptimizer\Utils
 */

namespace VacuumImageOptimizer\Utils;

use VacuumImageOptimizer\Settings\CompressionSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Centralizes source-image detection so queue, upload, and manual actions agree.
 */
class ImageFormat {

	/**
	 * Source formats that Vacuum can safely process in 1.1.0.
	 *
	 * @var array<int, string>
	 */
	private const SUPPORTED_SOURCE_MIMES = [
		'image/jpeg',
		'image/png',
		'image/webp',
	];

	/**
	 * Resolve an attachment's real MIME type using WordPress and file inspection.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public static function get_attachment_mime_type( int $attachment_id ): string {
		$file_path = get_attached_file( $attachment_id );
		$file_path = is_string( $file_path ) ? wp_normalize_path( $file_path ) : '';
		if ( '' !== $file_path && is_file( $file_path ) && is_readable( $file_path ) ) {
			$physical_mime = wp_get_image_mime( $file_path );
			return sanitize_mime_type( is_string( $physical_mime ) ? $physical_mime : '' );
		}

		return sanitize_mime_type( (string) get_post_mime_type( $attachment_id ) );
	}

	/**
	 * Get supported source MIME types.
	 *
	 * @return array<int, string>
	 */
	public static function get_supported_source_mime_types(): array {
		return self::SUPPORTED_SOURCE_MIMES;
	}

	/**
	 * Check whether an attachment is an eligible source image.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function is_supported_source_attachment( int $attachment_id ): bool {
		if ( 0 === absint( $attachment_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return false;
		}

		$file_path = get_attached_file( $attachment_id );
		$file_path = is_string( $file_path ) ? wp_normalize_path( $file_path ) : '';
		$mime_type = self::get_attachment_mime_type( $attachment_id );

		if ( CompressionSettings::is_mime_excluded( $mime_type ) || ! in_array( $mime_type, self::SUPPORTED_SOURCE_MIMES, true ) ) {
			return false;
		}

		if ( '' === $file_path || ! is_file( $file_path ) || ! is_readable( $file_path ) || ! self::is_inside_uploads( $file_path ) ) {
			return false;
		}

		if ( 'image/webp' === $mime_type && 'static' !== self::get_webp_safety( $file_path ) ) {
			return false;
		}

		if ( self::is_excluded_by_size( $file_path ) || self::is_excluded_by_pattern( $file_path ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Check that a physical source resolves beneath this site's uploads directory.
	 *
	 * @param string $path Source file path.
	 * @return bool
	 */
	private static function is_inside_uploads( string $path ): bool {
		$uploads = wp_get_upload_dir();
		$base    = isset( $uploads['basedir'] ) ? realpath( (string) $uploads['basedir'] ) : false;
		$real    = realpath( $path );
		if ( ! is_string( $base ) || ! is_string( $real ) ) {
			return false;
		}

		$base = trailingslashit( wp_normalize_path( $base ) );
		$real = wp_normalize_path( $real );
		return 0 === strpos( $real, $base );
	}

	/**
	 * Check whether a MIME type represents a WebP source.
	 *
	 * @param string $mime_type MIME type.
	 * @return bool
	 */
	public static function is_webp_mime( string $mime_type ): bool {
		return 'image/webp' === sanitize_mime_type( $mime_type );
	}

	/**
	 * Check whether a GIF is animated.
	 *
	 * @param string $file_path Absolute path.
	 * @return bool
	 */
	public static function is_animated_gif( string $file_path ): bool {
		return 'animated' === self::get_gif_safety( $file_path );
	}

	/**
	 * Classify a GIF by parsing its image-frame blocks rather than matching bytes.
	 *
	 * @param string $file_path Absolute path.
	 * @return string static, animated, or invalid.
	 */
	public static function get_gif_safety( string $file_path ): string {
		if ( '' === $file_path || ! is_readable( $file_path ) ) {
			return 'invalid';
		}

		$file_size = filesize( $file_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- GIF safety inspection requires bounded binary reads.
		$handle = fopen( $file_path, 'rb' );
		if ( false === $file_size || $file_size < 13 || false === $handle ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			return 'invalid';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads the GIF signature and logical screen descriptor.
		$header = fread( $handle, 13 );
		if ( ! is_string( $header ) || 13 !== strlen( $header ) || ! in_array( substr( $header, 0, 6 ), array( 'GIF87a', 'GIF89a' ), true ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return 'invalid';
		}

		$offset = 13;
		$packed = ord( $header[10] );
		if ( 0 !== ( $packed & 0x80 ) ) {
			$color_table_size = 3 * ( 1 << ( ( $packed & 0x07 ) + 1 ) );
			if ( $color_table_size > $file_size - $offset ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return 'invalid';
			}
			$offset += $color_table_size;
		}

		$frame_count = 0;
		$has_trailer = false;
		while ( $offset < $file_size ) {
			if ( 0 !== fseek( $handle, $offset ) ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads one GIF block marker.
			$marker_data = fread( $handle, 1 );
			if ( ! is_string( $marker_data ) || 1 !== strlen( $marker_data ) ) {
				break;
			}
			++$offset;
			$marker = ord( $marker_data );

			if ( 0x3b === $marker ) {
				$has_trailer = true;
				break;
			}

			if ( 0x21 === $marker ) {
				if ( $offset >= $file_size ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads the GIF extension label.
				$label = fread( $handle, 1 );
				if ( ! is_string( $label ) || 1 !== strlen( $label ) ) {
					break;
				}
				++$offset;
				if ( ! self::skip_gif_sub_blocks( $handle, $file_size, $offset ) ) {
					break;
				}
				continue;
			}

			if ( 0x2c !== $marker || 9 > $file_size - $offset ) {
				break;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads the image descriptor.
			$descriptor = fread( $handle, 9 );
			if ( ! is_string( $descriptor ) || 9 !== strlen( $descriptor ) ) {
				break;
			}
			$offset      += 9;
			$image_packed = ord( $descriptor[8] );

			if ( 0 !== ( $image_packed & 0x80 ) ) {
				$color_table_size = 3 * ( 1 << ( ( $image_packed & 0x07 ) + 1 ) );
				if ( $color_table_size > $file_size - $offset ) {
					break;
				}
				$offset += $color_table_size;
			}

			if ( $offset >= $file_size ) {
				break;
			}
			++$offset; // LZW minimum code size.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- advances to image-data sub-blocks.
			$minimum_code_size = fread( $handle, 1 );
			if ( ! is_string( $minimum_code_size ) || 1 !== strlen( $minimum_code_size ) || ! self::skip_gif_sub_blocks( $handle, $file_size, $offset ) ) {
				break;
			}
			++$frame_count;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! $has_trailer || 0 === $frame_count ) {
			return 'invalid';
		}

		return $frame_count > 1 ? 'animated' : 'static';
	}

	/**
	 * Inspect a WebP RIFF container and reject animation or malformed chunks.
	 *
	 * @param string $file_path Absolute path.
	 * @return string static, animated, or invalid.
	 */
	public static function get_webp_safety( string $file_path ): string {
		if ( '' === $file_path || ! is_readable( $file_path ) ) {
			return 'invalid';
		}

		$file_size = filesize( $file_path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- WebP safety inspection requires bounded binary reads.
		$handle = fopen( $file_path, 'rb' );
		if ( false === $file_size || $file_size < 20 || false === $handle ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
			return 'invalid';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads the WebP RIFF header.
		$header = fread( $handle, 12 );
		$riff   = is_string( $header ) && 12 === strlen( $header ) ? unpack( 'Vsize', substr( $header, 4, 4 ) ) : false;
		if ( ! is_string( $header ) || 12 !== strlen( $header ) || 'RIFF' !== substr( $header, 0, 4 ) || 'WEBP' !== substr( $header, 8, 4 ) || ! is_array( $riff ) || (int) $riff['size'] + 8 !== $file_size ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return 'invalid';
		}

		$offset      = 12;
		$has_image   = false;
		$is_animated = false;
		while ( $offset < $file_size ) {
			if ( 8 > $file_size - $offset || 0 !== fseek( $handle, $offset ) ) {
				break;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads a WebP chunk header.
			$chunk_header = fread( $handle, 8 );
			if ( ! is_string( $chunk_header ) || 8 !== strlen( $chunk_header ) ) {
				break;
			}

			$chunk_id    = substr( $chunk_header, 0, 4 );
			$chunk_info  = unpack( 'Vsize', substr( $chunk_header, 4, 4 ) );
			$chunk_size  = is_array( $chunk_info ) ? (int) $chunk_info['size'] : -1;
			$data_offset = $offset + 8;
			$padded_size = $chunk_size + ( $chunk_size % 2 );
			if ( $chunk_size < 0 || $padded_size > $file_size - $data_offset ) {
				break;
			}

			if ( in_array( $chunk_id, array( 'ANIM', 'ANMF' ), true ) ) {
				$is_animated = true;
			} elseif ( 'VP8X' === $chunk_id ) {
				if ( $chunk_size < 10 || 0 !== fseek( $handle, $data_offset ) ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads VP8X feature flags.
				$flags = fread( $handle, 1 );
				if ( ! is_string( $flags ) || 1 !== strlen( $flags ) ) {
					break;
				}
				$is_animated = $is_animated || 0 !== ( ord( $flags ) & 0x02 );
			} elseif ( 'VP8 ' === $chunk_id || 'VP8L' === $chunk_id ) {
				$has_image = true;
				if ( ( 'VP8 ' === $chunk_id && $chunk_size < 10 ) || ( 'VP8L' === $chunk_id && $chunk_size < 5 ) ) {
					break;
				}
			}

			$offset = $data_offset + $padded_size;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( $is_animated ) {
			return 'animated';
		}
		if ( $offset !== $file_size || ! $has_image ) {
			return 'invalid';
		}

		return 'static';
	}

	/**
	 * Advance over GIF data sub-blocks with bounds checks.
	 *
	 * @param resource $handle Open GIF file.
	 * @param int      $file_size File size in bytes.
	 * @param int      $offset Current byte offset, updated on success.
	 * @return bool
	 */
	private static function skip_gif_sub_blocks( $handle, int $file_size, int &$offset ): bool {
		while ( $offset < $file_size ) {
			if ( 0 !== fseek( $handle, $offset ) ) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- reads GIF sub-block lengths.
			$length_data = fread( $handle, 1 );
			if ( ! is_string( $length_data ) || 1 !== strlen( $length_data ) ) {
				return false;
			}
			++$offset;
			$length = ord( $length_data );
			if ( 0 === $length ) {
				return true;
			}
			if ( $length > $file_size - $offset ) {
				return false;
			}
			$offset += $length;
		}

		return false;
	}

	/**
	 * Determine a clear unsupported/skipped reason for UI display.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public static function get_skip_reason( int $attachment_id ): string {
		$file_path = get_attached_file( $attachment_id );
		$file_path = is_string( $file_path ) ? wp_normalize_path( $file_path ) : '';
		$mime_type = self::get_attachment_mime_type( $attachment_id );

		if ( 'image/svg+xml' === $mime_type ) {
			return __( 'SVG files are skipped for safety.', 'vacuum-image-optimizer' );
		}

		if ( 'image/gif' === $mime_type ) {
			$gif_safety = self::get_gif_safety( $file_path );
			if ( 'animated' === $gif_safety ) {
				return __( 'Animated GIF files are skipped.', 'vacuum-image-optimizer' );
			}
			return 'invalid' === $gif_safety
				? __( 'Malformed or truncated GIF files are skipped for safety.', 'vacuum-image-optimizer' )
				: __( 'GIF files are skipped unless safe support is available.', 'vacuum-image-optimizer' );
		}

		if ( CompressionSettings::is_mime_excluded( $mime_type ) ) {
			return __( 'This MIME type is excluded by settings.', 'vacuum-image-optimizer' );
		}

		if ( ! in_array( $mime_type, self::SUPPORTED_SOURCE_MIMES, true ) ) {
			return __( 'This image format is not supported.', 'vacuum-image-optimizer' );
		}

		if ( '' === $file_path || ! file_exists( $file_path ) || ! is_readable( $file_path ) ) {
			return __( 'The source file is missing or unreadable.', 'vacuum-image-optimizer' );
		}

		if ( 'image/webp' === $mime_type ) {
			$webp_safety = self::get_webp_safety( $file_path );
			if ( 'animated' === $webp_safety ) {
				return __( 'Animated WebP files are skipped.', 'vacuum-image-optimizer' );
			}
			if ( 'invalid' === $webp_safety ) {
				return __( 'Malformed or truncated WebP files are skipped for safety.', 'vacuum-image-optimizer' );
			}
		}

		if ( self::is_excluded_by_size( $file_path ) ) {
			return __( 'This file is outside the configured size limits.', 'vacuum-image-optimizer' );
		}

		if ( self::is_excluded_by_pattern( $file_path ) ) {
			return __( 'This file matches an exclusion pattern.', 'vacuum-image-optimizer' );
		}

		return __( 'This image is pending optimization.', 'vacuum-image-optimizer' );
	}

	/**
	 * Check file-size exclusion settings.
	 *
	 * @param string $file_path Absolute path.
	 * @return bool
	 */
	private static function is_excluded_by_size( string $file_path ): bool {
		$file_size = is_readable( $file_path ) ? filesize( $file_path ) : false;
		if ( false === $file_size ) {
			return true;
		}

		$min = CompressionSettings::get_min_file_size();
		$max = CompressionSettings::get_max_file_size();

		return ( $min > 0 && $file_size < $min ) || ( $max > 0 && $file_size > $max );
	}

	/**
	 * Check filename/path pattern exclusions.
	 *
	 * @param string $file_path Absolute path.
	 * @return bool
	 */
	private static function is_excluded_by_pattern( string $file_path ): bool {
		$filename = basename( $file_path );

		foreach ( CompressionSettings::get_filename_patterns() as $pattern ) {
			if ( '' !== $pattern && false !== stripos( $filename, $pattern ) ) {
				return true;
			}
		}

		foreach ( CompressionSettings::get_path_patterns() as $pattern ) {
			if ( '' !== $pattern && false !== stripos( $file_path, $pattern ) ) {
				return true;
			}
		}

		return false;
	}
}
