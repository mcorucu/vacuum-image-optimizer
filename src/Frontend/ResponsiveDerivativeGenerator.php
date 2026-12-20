<?php
/**
 * Generates derivatives for registered WordPress image sizes.
 *
 * @package VacuumImageOptimizer\Frontend
 */

namespace VacuumImageOptimizer\Frontend;

use VacuumImageOptimizer\Settings\CompressionSettings;
use VacuumImageOptimizer\Utils\AttachmentOperationLock;
use VacuumImageOptimizer\Utils\ImageFormat;
use VacuumImageOptimizer\Utils\UploadQuota;

defined( 'ABSPATH' ) || exit;

/**
 * Creates only missing, smaller-than-source modern derivatives.
 */
class ResponsiveDerivativeGenerator {

	/**
	 * Generate derivatives for the full source and registered sizes.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param array<string,mixed> $metadata Attachment metadata.
	 * @return array<string,int>
	 */
	public function generate( int $attachment_id, array $metadata = [] ): array {
		$attachment_id = absint( $attachment_id );
		if ( 0 === $attachment_id ) {
			return $this->generate_locked( $attachment_id, $metadata );
		}

		if ( ! AttachmentOperationLock::acquire( $attachment_id ) ) {
			return array( 'webp' => 0, 'avif' => 0, 'skipped' => 0, 'failed' => 1, 'quota' => 0 );
		}

		try {
			return $this->generate_locked( $attachment_id, $metadata );
		} finally {
			AttachmentOperationLock::release( $attachment_id );
		}
	}

	/**
	 * Generate responsive files while holding the attachment operation lock.
	 *
	 * @param int                 $attachment_id Attachment ID.
	 * @param array<string,mixed> $metadata Attachment metadata.
	 * @return array<string,int>
	 */
	private function generate_locked( int $attachment_id, array $metadata = [] ): array {
		if ( ! CompressionSettings::should_generate_registered_derivatives() ) {
			return array(
				'webp'    => 0,
				'avif'    => 0,
				'skipped' => 1,
				'failed'  => 0,
				'quota'   => 0,
			);
		}
		$source_path = get_attached_file( $attachment_id );
		if ( ! is_string( $source_path ) || ! is_readable( $source_path ) ) {
			return array(
				'webp'    => 0,
				'avif'    => 0,
				'skipped' => 1,
				'failed'  => 0,
				'quota'   => 0,
			);
		}

		$source_mime = ImageFormat::get_attachment_mime_type( $attachment_id );
		if ( 'image/gif' === $source_mime || ( 'image/webp' === $source_mime && 'static' !== ImageFormat::get_webp_safety( $source_path ) ) ) {
			// Never derive from a source whose animation the current engine cannot preserve.
			return array(
				'webp'    => 0,
				'avif'    => 0,
				'skipped' => 1,
				'failed'  => 0,
				'quota'   => 0,
			);
		}

		$metadata = ! empty( $metadata ) ? $metadata : (array) wp_get_attachment_metadata( $attachment_id );
		$sources  = [];
		$this->add_source( $sources, wp_normalize_path( $source_path ), $metadata['width'] ?? 0, $metadata['height'] ?? 0 );
		$base_dir = wp_normalize_path( dirname( $source_path ) );
		foreach ( (array) ( $metadata['sizes'] ?? [] ) as $size ) {
			$file = is_array( $size ) ? sanitize_file_name( (string) ( $size['file'] ?? '' ) ) : '';
			if ( '' !== $file ) {
				$this->add_source( $sources, trailingslashit( $base_dir ) . $file, $size['width'] ?? 0, $size['height'] ?? 0 );
			}
		}

		$counts = array(
			'webp'    => 0,
			'avif'    => 0,
			'skipped' => 0,
			'failed'  => 0,
			'quota'   => 0,
		);
		foreach ( $sources as $source ) {
			$path = (string) $source['path'];
			if ( ! $this->is_owned_physical_source( $path, $source['width'], $source['height'] ) ) {
				++$counts['skipped'];
				continue;
			}
			foreach ( [ 'webp', 'avif' ] as $format ) {
				if ( ( 'webp' === $format && ! CompressionSettings::is_webp_enabled() ) || ( 'avif' === $format && ! CompressionSettings::is_avif_enabled() ) ) {
					continue;
				}
				$result = $this->generate_one( $path, $format, $attachment_id );
				if ( 'generated' === $result ) {
					++$counts[ $format ];
				} elseif ( 'skipped' === $result ) {
					++$counts['skipped'];
				} elseif ( 'quota' === $result ) {
					++$counts['quota'];
				} else {
					++$counts['failed'];
				}
			}
		}

		$delivery_state = ( $counts['failed'] > 0 || $counts['quota'] > 0 ) ? 'partial' : 'ready';
		$previous_state  = sanitize_key( (string) get_post_meta( $attachment_id, '_vacimg_delivery_state', true ) );
		update_post_meta( $attachment_id, '_vacimg_delivery_state', $delivery_state );
		if ( $counts['webp'] > 0 || $counts['avif'] > 0 || $previous_state !== $delivery_state ) {
			update_post_meta( $attachment_id, '_vacimg_delivery_generated_at', current_time( 'mysql' ) );
		}
		do_action( 'vacimg_derivatives_updated', $attachment_id, $counts );
		return $counts;
	}

	/**
	 * Add a source only when it resolves inside this site's uploads directory.
	 *
	 * @param array<string, array{path:string,width:int,height:int}> $sources Sources by path.
	 * @param string                                                     $path Physical file path.
	 * @param mixed                                                      $width Expected width.
	 * @param mixed                                                      $height Expected height.
	 * @return void
	 */
	private function add_source( array &$sources, string $path, $width, $height ): void {
		$path = wp_normalize_path( $path );
		if ( '' === DerivativeResolver::relative_path( $path ) ) {
			return;
		}

		$sources[ $path ] = [
			'path'   => $path,
			'width'  => absint( $width ),
			'height' => absint( $height ),
		];
	}

	/**
	 * Validate that a metadata-listed file belongs to this attachment's upload area.
	 *
	 * @param string $path Expected physical file path.
	 * @param int    $width Expected width, when supplied.
	 * @param int    $height Expected height, when supplied.
	 * @return bool
	 */
	private function is_owned_physical_source( string $path, int $width, int $height ): bool {
		if ( ! is_file( $path ) || ! is_readable( $path ) || '' === DerivativeResolver::relative_path( $path ) ) {
			return false;
		}

		$mime = wp_get_image_mime( $path );
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			return false;
		}

		$dimensions = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( 'image/webp' === $mime && 'static' !== ImageFormat::get_webp_safety( $path ) ) {
			return false;
		}

		if ( ! is_array( $dimensions ) ) {
			return false;
		}

		return ( 0 === $width || absint( $dimensions[0] ?? 0 ) === $width )
			&& ( 0 === $height || absint( $dimensions[1] ?? 0 ) === $height );
	}

	private function generate_one( string $source_path, string $format, int $attachment_id ): string {
		$source_mime = wp_get_image_mime( $source_path );
		if ( ! in_array( $source_mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			return 'skipped';
		}
		if ( 'image/webp' === $source_mime && 'webp' === $format ) {
			// A WebP source already is the preferred WebP delivery candidate.
			DerivativeResolver::record( $attachment_id, $source_path, $format, $source_path );
			return 'skipped';
		}

		$output    = trailingslashit( dirname( $source_path ) ) . pathinfo( $source_path, PATHINFO_FILENAME ) . '.' . $format;
		$lock_path = $output . '.vacimg-lock';
		// Keep the lock inode in place. Unlinking it after flock() can let another process lock a new inode concurrently.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- flock() requires a native file handle for an atomic lock.
		$lock = @fopen( $lock_path, 'c' );
		if ( false === $lock ) {
			return 'failed';
		}

		$temp_path = '';
		try {
			if ( ! flock( $lock, LOCK_EX ) ) {
				return 'failed';
			}

			$inspection  = DerivativeResolver::inspect( $attachment_id, $source_path, $format );
			$tracked_path = wp_normalize_path( (string) ( $inspection['entry']['path'] ?? '' ) );
			if ( 'ready' === $inspection['status'] && wp_normalize_path( $output ) === $tracked_path ) {
				return 'skipped';
			}

			if ( is_file( $output ) ) {
				// Do not claim or replace an unrelated pre-existing file. Only regenerate a file the registry
				// already identifies as this attachment's stale derivative.
				if ( 'stale' !== $inspection['status'] || wp_normalize_path( $output ) !== $tracked_path ) {
					return 'skipped';
				}
			}

			$source_size = filesize( $source_path );
			if ( false === $source_size || ! UploadQuota::can_write( UploadQuota::estimate_image_write_bytes( $source_path, (int) $source_size ) ) ) {
				return 'quota';
			}

			$temp_path = trailingslashit( dirname( $output ) ) . '.vacimg-' . wp_generate_password( 20, false, false ) . '.' . $format;
			if ( file_exists( $temp_path ) ) {
				return 'failed';
			}

			$editor = wp_get_image_editor( $source_path );
			if ( is_wp_error( $editor ) ) {
				return 'image_no_editor' === $editor->get_error_code() ? 'skipped' : 'failed';
			}
			if ( method_exists( $editor, 'supports_mime_type' ) && ! $editor->supports_mime_type( 'image/' . $format ) ) {
				return 'skipped';
			}
			$editor->set_quality( 'webp' === $format ? CompressionSettings::get_quality() : CompressionSettings::get_avif_quality() );
			$saved = $editor->save( $temp_path, 'image/' . $format );
			if ( is_wp_error( $saved ) || ! is_array( $saved ) ) {
				return 'failed';
			}
			$saved_path = wp_normalize_path( (string) ( $saved['path'] ?? '' ) );
			$saved_mime = sanitize_mime_type( (string) ( $saved['mime-type'] ?? '' ) );
			if ( wp_normalize_path( $temp_path ) !== $saved_path || $saved_mime !== 'image/' . $format ) {
				$temp_stem  = pathinfo( $temp_path, PATHINFO_FILENAME );
				$saved_stem = pathinfo( $saved_path, PATHINFO_FILENAME );
				if ( '' !== $saved_path
					&& dirname( $saved_path ) === dirname( $temp_path )
					&& $saved_stem === $temp_stem
					&& $saved_path !== wp_normalize_path( $source_path )
					&& $saved_path !== wp_normalize_path( $output )
					&& is_file( $saved_path )
				) {
					wp_delete_file( $saved_path );
				}
				return 'skipped';
			}
			if ( ! is_readable( $temp_path ) ) {
				return 'failed';
			}

			$source_size = filesize( $source_path );
			$output_size = filesize( $temp_path );
			$output_info = @getimagesize( $temp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$output_mime = wp_get_image_mime( $temp_path );
			if ( false === $source_size || false === $output_size || $output_size > $source_size || ! is_array( $output_info ) || $output_mime !== 'image/' . $format ) {
				return 'skipped';
			}

			// WP_Filesystem::move(..., true) deletes an existing destination first; native same-directory rename atomically replaces this tracked derivative.
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Keep the previous complete derivative until the replacement is ready.
			if ( ! @rename( $temp_path, $output ) ) {
				return 'failed';
			}
			$temp_path = '';
			clearstatcache( true, $output );
			DerivativeResolver::record( $attachment_id, $source_path, $format, $output );
			return 'generated';
		} finally {
			if ( '' !== $temp_path && is_file( $temp_path ) ) {
				wp_delete_file( $temp_path );
			}
			if ( is_resource( $lock ) ) {
				flock( $lock, LOCK_UN );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the native handle used by flock().
				fclose( $lock );
			}
		}
	}
}
