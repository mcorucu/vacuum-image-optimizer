<?php
/**
 * Real WordPress integration regressions for Vacuum Image Optimizer.
 * Run with: wp eval-file tests/integration.php
 */

use VacuumImageOptimizer\Admin\ReportExporter;
use VacuumImageOptimizer\Admin\Views\BackupRestore;
use VacuumImageOptimizer\Admin\Views\BulkOptimize;
use VacuumImageOptimizer\Admin\Views\Exclusions;
use VacuumImageOptimizer\Admin\Views\LazyLoad;
use VacuumImageOptimizer\Admin\Views\Reports;
use VacuumImageOptimizer\Admin\Views\SystemStatus;
use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Engine\AVIFGenerator;
use VacuumImageOptimizer\Engine\RestoreEngine;
use VacuumImageOptimizer\Engine\WebPGenerator;
use VacuumImageOptimizer\Frontend\DeliveryEngine;
use VacuumImageOptimizer\Frontend\ModernFormatMigration;
use VacuumImageOptimizer\Frontend\DerivativeResolver;
use VacuumImageOptimizer\Frontend\ResponsiveDerivativeGenerator;
use VacuumImageOptimizer\Media\AttachmentActions;
use VacuumImageOptimizer\Media\LibraryIntegration;
use VacuumImageOptimizer\Queue\QueueManager;
use VacuumImageOptimizer\Queue\QueueProcessor;
use VacuumImageOptimizer\Settings\CompressionSettings;
use VacuumImageOptimizer\Utils\AttachmentOperationLock;
use VacuumImageOptimizer\Utils\ImageFormat;
use VacuumImageOptimizer\Upload\UploadAutomation;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'This suite must run inside WP-CLI against a real QA WordPress installation.' );
}

$GLOBALS['vio_pass'] = 0;
$GLOBALS['vio_fail'] = 0;
$vio_admin_id = (int) get_option( 'default_role' );
$vio_admin_id = 1;
wp_set_current_user( $vio_admin_id );

function vio_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function vio_test( string $name, callable $test ): void {
	global $vio_pass, $vio_fail;
	try {
		$test();
		++$vio_pass;
		echo "PASS: {$name}\n";
	} catch ( Throwable $throwable ) {
		++$vio_fail;
		echo "FAIL: {$name} — {$throwable->getMessage()}\n";
	}
}

function vio_fixture_path( string $extension ): string {
	$uploads = wp_upload_dir();
	$dir = trailingslashit( $uploads['basedir'] ) . 'vio-qa-fixtures';
	wp_mkdir_p( $dir );
	return trailingslashit( $dir ) . 'vio-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 8, false, false ) . '.' . $extension;
}

function vio_color( $image, int $red, int $green, int $blue ): int {
	return imagecolorallocate( $image, ( ( $red % 255 ) + 255 ) % 255, ( ( $green % 255 ) + 255 ) % 255, ( ( $blue % 255 ) + 255 ) % 255 );
}

function vio_make_image( string $format = 'jpg', int $variant = 0, int $quality = 94 ): string {
	$width = 1400;
	$height = 900;
	$image = imagecreatetruecolor( $width, $height );
	if ( false === $image ) {
		throw new RuntimeException( 'GD could not allocate a synthetic fixture.' );
	}
	$background = vio_color( $image, 28 + 37 * $variant, 92 + 53 * $variant, 155 + 29 * $variant );
	imagefill( $image, 0, 0, $background );
	for ( $x = 0; $x < $width; $x += 13 ) {
		$color = vio_color( $image, $x + 41 * $variant, 255 - $x + 17 * $variant, 70 + 3 * $x + 19 * $variant );
		imageline( $image, $x, 0, $width - $x - 1, $height - 1, $color );
	}
	for ( $y = 0; $y < $height; $y += 17 ) {
		$color = vio_color( $image, 17 * $variant + $y, 100 + 2 * $y, 220 - $y + 11 * $variant );
		imageline( $image, 0, $y, $width - 1, $y, $color );
	}
	$path = vio_fixture_path( $format );
	if ( 'webp' === $format ) {
		$saved = imagewebp( $image, $path, $quality );
	} elseif ( 'png' === $format ) {
		$saved = imagepng( $image, $path, 6 );
	} else {
		$saved = imagejpeg( $image, $path, $quality );
	}
	unset( $image );
	if ( ! $saved || ! is_file( $path ) ) {
		throw new RuntimeException( 'Could not write synthetic ' . $format . ' fixture.' );
	}
	return $path;
}

function vio_upload_image( string $format = 'jpg', int $variant = 0, int $quality = 94 ): int {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$path = vio_make_image( $format, $variant, $quality );
	$mime = 'webp' === $format ? 'image/webp' : ( 'png' === $format ? 'image/png' : 'image/jpeg' );
	$id = media_handle_sideload(
		[
			'name'     => basename( $path ),
			'tmp_name' => $path,
			'type'     => $mime,
			'error'    => 0,
			'size'     => filesize( $path ),
		],
		0,
		'Vacuum QA synthetic image'
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'WordPress sideload failed: ' . $id->get_error_message() );
	}
	update_post_meta( (int) $id, '_vio_qa_fixture', '1.2.2' );
	return (int) $id;
}

function vio_upload_fixture( string $filename, bool $skip_core_metadata = false ): int {
	$filename = basename( $filename );
	$source   = __DIR__ . '/fixtures/' . $filename;
	$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	$mime_types = [ 'gif' => 'image/gif', 'webp' => 'image/webp', 'png' => 'image/png', 'avif' => 'image/avif' ];
	if ( ! is_file( $source ) || ! isset( $mime_types[ $extension ] ) ) {
		throw new RuntimeException( 'The requested synthetic image fixture is missing or unsupported.' );
	}

	$path = vio_fixture_path( $extension );
	if ( ! copy( $source, $path ) ) {
		throw new RuntimeException( 'Could not copy the synthetic image fixture into uploads.' );
	}

	if ( $skip_core_metadata ) {
		// Keep animated WebP fixtures out of Core's GD decoder so this assertion targets the plugin's animation safety gate.
		$id = wp_insert_attachment(
			[
				'post_mime_type' => $mime_types[ $extension ],
				'post_title'     => 'Vacuum QA fixture ' . $filename,
				'post_status'    => 'inherit',
			],
			$path,
			0,
			true,
			false
		);
	} else {
		$id = media_handle_sideload(
			[
				'name'     => $filename,
				'tmp_name' => $path,
				'type'     => $mime_types[ $extension ],
				'error'    => 0,
				'size'     => filesize( $path ),
			],
			0,
			'Vacuum QA fixture ' . $filename
		);
	}
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'WordPress could not import the synthetic fixture: ' . $id->get_error_message() );
	}

	update_post_meta( (int) $id, '_vio_qa_fixture', '1.2.3' );
	return (int) $id;
}

function vio_derivative_paths( int $attachment_id ): array {
	$paths = [];
	$registry = get_post_meta( $attachment_id, '_vacimg_derivatives', true );
	if ( is_array( $registry ) ) {
		foreach ( $registry as $formats ) {
			if ( ! is_array( $formats ) ) {
				continue;
			}
			foreach ( $formats as $entry ) {
				if ( is_array( $entry ) && ! empty( $entry['path'] ) ) {
					$paths[] = wp_normalize_path( (string) $entry['path'] );
				}
			}
		}
	}
	foreach ( [ '_vacimg_webp_path', '_vacimg_avif_path' ] as $key ) {
		$path = get_post_meta( $attachment_id, $key, true );
		if ( is_string( $path ) && '' !== $path ) {
			$paths[] = wp_normalize_path( $path );
		}
	}
	$source = get_attached_file( $attachment_id );
	$paths = array_filter( array_unique( $paths ), static function ( $path ) use ( $source ) {
		return $path !== wp_normalize_path( (string) $source );
	} );
	return array_values( $paths );
}

function vio_derivative_attachment_ids( int $source_id ): array {
	return array_map(
		'absint',
		get_posts(
			[
				'post_type'      => 'attachment',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => [
					[ 'key' => '_vacimg_source_attachment_id', 'value' => $source_id ],
				],
			]
		)
	);
}

$vio_settings_before = get_option( CompressionSettings::OPTION_NAME, [] );
$vio_settings = is_array( $vio_settings_before ) ? $vio_settings_before : [];
$vio_settings = array_merge(
	$vio_settings,
	[
		'enable_webp'                    => true,
		'enable_avif'                    => true,
		'enable_backups'                 => true,
		'enable_frontend_delivery'       => true,
		'preferred_format'               => 'auto',
		'generate_registered_derivatives' => true,
		'auto_optimize_uploads'           => false,
		'safe_mode'                      => true,
		'quality'                         => 82,
		'avif_quality'                    => 60,
	]
);
update_option( CompressionSettings::OPTION_NAME, $vio_settings );

$vio_main_id = vio_upload_image( 'jpg', 1, 94 );
$vio_main_path = wp_normalize_path( (string) get_attached_file( $vio_main_id ) );
$vio_original_hash = hash_file( 'sha256', $vio_main_path );
$vio_webp_result = ( new WebPGenerator() )->generate( $vio_main_id );
$vio_webp_path = wp_normalize_path( (string) get_post_meta( $vio_main_id, '_vacimg_webp_path', true ) );
$vio_avif_result = ( new AVIFGenerator() )->generate( $vio_main_id );
$vio_responsive = new ResponsiveDerivativeGenerator();
$vio_responsive->generate( $vio_main_id, (array) wp_get_attachment_metadata( $vio_main_id ) );

vio_test( 'WebP generation succeeds and preserves the JPEG source checksum', static function () use ( $vio_main_id, $vio_main_path, $vio_original_hash, $vio_webp_result ) {
	vio_assert( ! empty( $vio_webp_result['success'] ), 'WebP generator reported failure.' );
	vio_assert( hash_file( 'sha256', $vio_main_path ) === $vio_original_hash, 'The JPEG source changed during derivative generation.' );
	vio_assert( is_file( (string) get_post_meta( $vio_main_id, '_vacimg_webp_path', true ) ), 'The WebP derivative is missing.' );
} );

vio_test( 'AVIF generation uses an available encoder or preserves the source when none exists', static function () use ( $vio_avif_result, $vio_main_id, $vio_main_path, $vio_original_hash ) {
	if ( ! empty( $vio_avif_result['success'] ) ) {
		$path = (string) get_post_meta( $vio_main_id, '_vacimg_avif_path', true );
		vio_assert( is_file( $path ), 'The AVIF derivative is missing.' );
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		vio_assert( is_array( $info ) && 'image/avif' === wp_get_image_mime( $path ), 'The generated AVIF file failed physical MIME validation.' );
		vio_assert( hash_file( 'sha256', $vio_main_path ) === $vio_original_hash, 'AVIF generation changed the original source.' );
		return;
	}

	$message = (string) ( $vio_avif_result['message'] ?? '' );
	vio_assert( false !== strpos( $message, 'not available' ), 'AVIF generation failed for a reason other than an unavailable encoder: ' . $message );
	vio_assert( hash_file( 'sha256', $vio_main_path ) === $vio_original_hash, 'The unavailable AVIF path changed the original source.' );
	vio_assert( '' === (string) get_post_meta( $vio_main_id, '_vacimg_avif_path', true ), 'The unavailable AVIF path registered an output.' );
	vio_assert( ! is_file( (string) ( $vio_avif_result['avif_path'] ?? '' ) ), 'An invalid AVIF output remained on disk after the encoder failed.' );
} );

vio_test( 'PNG upload receives valid server-side metadata and responsive modern derivatives', static function () {
	$id = vio_upload_image( 'png', 2, 94 );
	$metadata = wp_get_attachment_metadata( $id );
	vio_assert( is_array( $metadata ) && ! empty( $metadata['width'] ) && ! empty( $metadata['height'] ), 'WordPress did not create dimensions for a PNG upload.' );
	$counts = ( new ResponsiveDerivativeGenerator() )->generate( $id, $metadata );
	vio_assert( 0 === $counts['failed'] && ( $counts['webp'] + $counts['avif'] ) >= 1, 'The server-side PNG path did not generate modern derivatives: ' . wp_json_encode( $counts ) );
	$source = (string) get_attached_file( $id );
	vio_assert( 'image/png' === wp_get_image_mime( $source ), 'PNG source MIME changed during derivative generation.' );
} );

vio_test( 'backup is created before image optimization and can be restored', static function () use ( $vio_main_id, $vio_original_hash ) {
	$backup = (string) get_post_meta( $vio_main_id, '_vacimg_backup_path', true );
	vio_assert( '' !== $backup && is_file( $backup ), 'The original backup file is missing.' );
	vio_assert( hash_file( 'sha256', $backup ) === $vio_original_hash, 'The backup checksum differs from the pre-optimization original.' );
} );

vio_test( 'frontend negotiates WebP and falls back after a derivative is truncated', static function () use ( $vio_main_id, $vio_main_path, $vio_webp_path ) {
	vio_assert( is_file( $vio_webp_path ), 'WebP output is unavailable for negotiation.' );
	$_SERVER['HTTP_ACCEPT'] = 'image/webp';
	$original_url = (string) wp_get_attachment_url( $vio_main_id );
	$engine = new DeliveryEngine();
	$before = $engine->diagnostic_candidate( $vio_main_id, $vio_main_path, $original_url );
	vio_assert( $before !== $original_url, 'A valid WebP was not selected.' );
	$bytes = file_get_contents( $vio_webp_path );
	vio_assert( is_string( $bytes ) && strlen( $bytes ) > 1024, 'The WebP fixture is too small to corrupt safely.' );
	file_put_contents( $vio_webp_path, substr( $bytes, 0, -1 ) );
	$after = ( new DeliveryEngine() )->diagnostic_candidate( $vio_main_id, $vio_main_path, $original_url );
	vio_assert( $after === $original_url, 'Frontend selected a derivative whose byte length no longer matches its recorded file.' );
	$vio_responsive = new ResponsiveDerivativeGenerator();
	$vio_responsive->generate( $vio_main_id, (array) wp_get_attachment_metadata( $vio_main_id ) );
	vio_assert( hash_file( 'sha256', $vio_webp_path ) !== hash( 'sha256', substr( $bytes, 0, -1 ) ), 'A corrupt tracked derivative was not regenerated.' );
} );

vio_test( 'derivative generation is idempotent for a ready source', static function () use ( $vio_main_id, $vio_responsive ) {
	$before = get_post_meta( $vio_main_id, '_vacimg_derivatives', true );
	$counts = $vio_responsive->generate( $vio_main_id, (array) wp_get_attachment_metadata( $vio_main_id ) );
	vio_assert( 0 === $counts['webp'] && 0 === $counts['avif'] && 0 === $counts['failed'], 'A second pass regenerated or failed a ready derivative: ' . wp_json_encode( $counts ) );
	vio_assert( $before === get_post_meta( $vio_main_id, '_vacimg_derivatives', true ), 'An idempotent pass changed the derivative registry.' );
} );

vio_test( 'Accept negotiation honors MIME tokens and q-values', static function () use ( $vio_main_id, $vio_main_path, $vio_avif_result ) {
	$original_url = (string) wp_get_attachment_url( $vio_main_id );
	$_SERVER['HTTP_ACCEPT'] = 'image/avif;q=0, IMAGE/WEBP;Q=0.5';
	$webp = ( new DeliveryEngine() )->diagnostic_candidate( $vio_main_id, $vio_main_path, $original_url );
	vio_assert( false !== strpos( $webp, '.webp' ), 'The client accepting WebP but refusing AVIF did not receive WebP.' );
	$_SERVER['HTTP_ACCEPT'] = 'image/avif;q=1.0, image/webp;q=0.2';
	$avif = ( new DeliveryEngine() )->diagnostic_candidate( $vio_main_id, $vio_main_path, $original_url );
	if ( ! empty( $vio_avif_result['success'] ) ) {
		vio_assert( false !== strpos( $avif, '.avif' ), 'The higher-quality AVIF preference was ignored.' );
	} else {
		vio_assert( false !== strpos( $avif, '.webp' ), 'WebP fallback was not selected when this runtime cannot generate AVIF.' );
	}
	$_SERVER['HTTP_ACCEPT'] = 'image/avif;q=0, image/webp;q=0';
	$none = ( new DeliveryEngine() )->diagnostic_candidate( $vio_main_id, $vio_main_path, $original_url );
	vio_assert( $none === $original_url, 'The server selected a format the client explicitly rejected.' );
} );

vio_test( 'static WordPress content negotiates modern responsive srcset and preserves image attributes', static function () use ( $vio_main_id ) {
	$markup = wp_get_attachment_image(
		$vio_main_id,
		'large',
		false,
		[
			'alt'           => 'Responsive delivery regression fixture',
			'class'         => 'wp-image-' . $vio_main_id,
			'loading'       => 'lazy',
			'decoding'      => 'async',
			'fetchpriority' => 'high',
		]
	);
	$input = new \WP_HTML_Tag_Processor( $markup );
	vio_assert( $input->next_tag( 'IMG' ), 'WordPress did not produce an image tag for the regression fixture.' );
	$expected_attributes = [];
	foreach ( [ 'alt', 'width', 'height', 'class', 'sizes', 'loading', 'decoding', 'fetchpriority' ] as $attribute ) {
		$expected_attributes[ $attribute ] = $input->get_attribute( $attribute );
	}
	$input_markup = $input->get_updated_html();
	$previous_accept = $_SERVER['HTTP_ACCEPT'] ?? null;
	$render_with_accept = static function ( string $accept ) use ( $input_markup, $vio_main_id ) {
		$_SERVER['HTTP_ACCEPT'] = $accept;
		$engine = new DeliveryEngine();
		$filter = [ $engine, 'filter_image_srcset' ];
		add_filter( 'wp_calculate_image_srcset', $filter, 20, 5 );
		try {
			return $engine->filter_content_img_tag( $input_markup, 'the_content', $vio_main_id );
		} finally {
			remove_filter( 'wp_calculate_image_srcset', $filter, 20 );
		}
	};
	try {
		$modern_markup = $render_with_accept( 'image/webp' );
		$modern = new \WP_HTML_Tag_Processor( $modern_markup );
		vio_assert( $modern->next_tag( 'IMG' ), 'The modern-delivery markup lost its image tag.' );
		vio_assert( false !== strpos( (string) $modern->get_attribute( 'src' ), '.webp' ), 'The image src did not select WebP for a WebP-capable client.' );
		$modern_srcset = (string) $modern->get_attribute( 'srcset' );
		$modern_candidates = array_filter( array_map( 'trim', explode( ',', $modern_srcset ) ) );
		vio_assert( ! empty( $modern_candidates ), 'The modern-delivery image lost its responsive srcset.' );
		foreach ( $modern_candidates as $candidate ) {
			$url = (string) strtok( $candidate, ' ' );
			vio_assert( false !== strpos( $url, '.webp' ), 'A modern responsive srcset candidate did not select WebP: ' . $candidate );
		}

		$fallback_markup = $render_with_accept( 'image/jpeg,image/png' );
		$fallback = new \WP_HTML_Tag_Processor( $fallback_markup );
		vio_assert( $fallback->next_tag( 'IMG' ), 'The fallback markup lost its image tag.' );
		vio_assert( false !== strpos( (string) $fallback->get_attribute( 'src' ), '.jpg' ), 'A JPEG-only client did not retain the JPEG src.' );
		$fallback_srcset = (string) $fallback->get_attribute( 'srcset' );
		$fallback_candidates = array_filter( array_map( 'trim', explode( ',', $fallback_srcset ) ) );
		vio_assert( ! empty( $fallback_candidates ), 'The fallback image lost its responsive srcset.' );
		foreach ( $fallback_candidates as $candidate ) {
			$url = (string) strtok( $candidate, ' ' );
			vio_assert( false !== strpos( $url, '.jpg' ), 'A JPEG-only responsive srcset candidate selected a modern format: ' . $candidate );
		}

		foreach ( $expected_attributes as $attribute => $value ) {
			vio_assert( $value === $modern->get_attribute( $attribute ), 'Modern delivery changed the ' . $attribute . ' attribute.' );
			vio_assert( $value === $fallback->get_attribute( $attribute ), 'Fallback delivery changed the ' . $attribute . ' attribute.' );
		}
	} finally {
		if ( null === $previous_accept ) {
			unset( $_SERVER['HTTP_ACCEPT'] );
		} else {
			$_SERVER['HTTP_ACCEPT'] = $previous_accept;
		}
	}
} );

vio_test( 'replacing an image regenerates its tracked derivative instead of re-registering stale pixels', static function () use ( $vio_main_id, $vio_main_path, $vio_webp_path, $vio_responsive ) {
	$old_derivative_hash = hash_file( 'sha256', $vio_webp_path );
	$replacement = vio_make_image( 'jpg', 4, 96 );
	vio_assert( copy( $replacement, $vio_main_path ), 'Could not replace the QA source image.' );
	$vio_responsive->generate( $vio_main_id, (array) wp_get_attachment_metadata( $vio_main_id ) );
	$new_derivative_hash = hash_file( 'sha256', $vio_webp_path );
	vio_assert( $new_derivative_hash !== $old_derivative_hash, 'A stale derivative was re-registered for the replacement source.' );
} );

vio_test( 'source replacement gets its own backup without deleting the previous backup', static function () use ( $vio_main_id, $vio_main_path ) {
	$new_source_hash = hash_file( 'sha256', $vio_main_path );
	$old_backup = (string) get_post_meta( $vio_main_id, '_vacimg_backup_path', true );
	$old_backup_hash = is_file( $old_backup ) ? hash_file( 'sha256', $old_backup ) : '';
	$result = ( new WebPGenerator() )->generate( $vio_main_id );
	vio_assert( ! empty( $result['success'] ), 'WebP metadata refresh failed after source replacement.' );
	$new_backup = (string) get_post_meta( $vio_main_id, '_vacimg_backup_path', true );
	vio_assert( is_file( $new_backup ) && hash_file( 'sha256', $new_backup ) === $new_source_hash, 'The replacement source was not backed up before processing.' );
	vio_assert( $new_backup !== $old_backup && '' !== $old_backup_hash && hash_file( 'sha256', $old_backup ) === $old_backup_hash, 'The previous backup was overwritten or removed.' );
} );

vio_test( 'restore removes every registered derivative while preserving its backup', static function () use ( $vio_main_id, $vio_main_path ) {
	$expected_source_hash = hash_file( 'sha256', $vio_main_path );
	$paths = vio_derivative_paths( $vio_main_id );
	$backup = (string) get_post_meta( $vio_main_id, '_vacimg_backup_path', true );
	vio_assert( count( $paths ) >= 2, 'The attachment has no responsive derivatives to verify.' );
	$result = ( new RestoreEngine() )->restore( $vio_main_id );
	vio_assert( ! empty( $result['success'] ), 'Restore failed: ' . (string) ( $result['message'] ?? '' ) );
	vio_assert( hash_file( 'sha256', $vio_main_path ) === $expected_source_hash, 'Restore did not return the latest saved original.' );
	foreach ( $paths as $path ) {
		vio_assert( ! file_exists( $path ), 'Restore left a registered derivative on disk: ' . basename( $path ) );
	}
	vio_assert( is_file( $backup ), 'Restore removed the source backup.' );
	vio_assert( empty( get_post_meta( $vio_main_id, '_vacimg_derivatives', true ) ), 'Restore left derivative registry metadata.' );
} );

vio_test( 'a WebP source can be recompressed backup-first and restored byte-for-byte', static function () {
	$id = vio_upload_image( 'webp', 3, 100 );
	$source = wp_normalize_path( (string) get_attached_file( $id ) );
	$before = hash_file( 'sha256', $source );
	$result = ( new WebPGenerator() )->generate( $id );
	vio_assert( ! empty( $result['success'] ), 'WebP source optimization failed: ' . (string) ( $result['message'] ?? '' ) );
	$backup = (string) get_post_meta( $id, '_vacimg_backup_path', true );
	vio_assert( is_file( $backup ) && hash_file( 'sha256', $backup ) === $before, 'The WebP source backup is not the byte-for-byte pre-optimization image.' );
	$restore = ( new RestoreEngine() )->restore( $id );
	vio_assert( ! empty( $restore['success'] ), 'WebP source restore failed.' );
	vio_assert( hash_file( 'sha256', $source ) === $before, 'WebP source was not restored byte-for-byte.' );
	vio_assert( is_file( $backup ), 'The WebP source backup was removed after restore.' );
} );

vio_test( 'restore rejects a backup path outside the plugin backup directory', static function () {
	$id = vio_upload_image( 'jpg', 5, 94 );
	$source = wp_normalize_path( (string) get_attached_file( $id ) );
	$before = file_get_contents( $source );
	$existing_backup = get_post_meta( $id, '_vacimg_backup_path', true );
	update_post_meta( $id, '_vacimg_backup_path', '/etc/hostname' );
	$result = ( new RestoreEngine() )->restore( $id );
	$traversal = trailingslashit( wp_upload_dir()['basedir'] ) . 'vacimg-backups/../invalid.jpg';
	update_post_meta( $id, '_vacimg_backup_path', $traversal );
	$traversal_result = ( new RestoreEngine() )->restore( $id );
	$unchanged = hash_equals( hash( 'sha256', (string) $before ), hash_file( 'sha256', $source ) );
	if ( ! $unchanged ) {
		file_put_contents( $source, (string) $before );
	}
	if ( is_string( $existing_backup ) && '' !== $existing_backup ) {
		update_post_meta( $id, '_vacimg_backup_path', $existing_backup );
	} else {
		delete_post_meta( $id, '_vacimg_backup_path' );
	}
	vio_assert( empty( $result['success'] ), 'Restore accepted a system path as an original backup.' );
	vio_assert( empty( $traversal_result['success'] ), 'Restore accepted a traversal path under the backup prefix.' );
	vio_assert( $unchanged, 'Rejected restore changed the QA source image.' );
} );

vio_test( 'CSV output neutralizes spreadsheet formulas in string cells', static function () {
	vio_assert( method_exists( ReportExporter::class, 'escape_csv_cell' ), 'CSV formula neutralization helper is missing.' );
	vio_assert( "'=SUM(1,1)" === ReportExporter::escape_csv_cell( '=SUM(1,1)' ), 'An equals formula was not neutralized.' );
	vio_assert( "'  @SUM(1,1)" === ReportExporter::escape_csv_cell( '  @SUM(1,1)' ), 'A whitespace-prefixed formula was not neutralized.' );
	vio_assert( 'normal.jpg' === ReportExporter::escape_csv_cell( 'normal.jpg' ), 'A normal filename was changed.' );
} );

vio_test( 'invalid image bytes are rejected even when the attachment says image/jpeg', static function () {
	$uploads = wp_upload_dir();
	$path = trailingslashit( $uploads['basedir'] ) . 'vio-qa-fixtures/invalid-' . wp_generate_password( 10, false, false ) . '.jpg';
	file_put_contents( $path, 'not an image' );
	$id = wp_insert_attachment(
		[
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'VIO QA Invalid MIME',
			'post_status'    => 'inherit',
		],
		$path,
		0,
		true
	);
	vio_assert( ! is_wp_error( $id ), 'Could not create the invalid MIME test attachment.' );
	update_post_meta( (int) $id, '_vio_qa_fixture', '1.2.2' );
	vio_assert( ! ImageFormat::is_supported_source_attachment( (int) $id ), 'Non-image bytes were accepted based only on the .jpg extension and attachment MIME.' );
} );

vio_test( 'animation inspection distinguishes GIF and WebP frames and rejects malformed containers', static function () {
	$fixtures = __DIR__ . '/fixtures/';
	vio_assert( 'animated' === ImageFormat::get_gif_safety( $fixtures . 'animated-source.gif' ), 'Animated GIF frame blocks were not detected.' );
	vio_assert( 'static' === ImageFormat::get_gif_safety( $fixtures . 'static-source.gif' ), 'A static GIF was misclassified.' );
	vio_assert( 'animated' === ImageFormat::get_webp_safety( $fixtures . 'animated-source.webp' ), 'Animated WebP chunks were not detected.' );
	vio_assert( 'static' === ImageFormat::get_webp_safety( $fixtures . 'static-source.webp' ), 'A static WebP was misclassified.' );
	vio_assert( 'invalid' === ImageFormat::get_webp_safety( $fixtures . 'malformed.webp' ), 'A malformed WebP container was accepted.' );
	vio_assert( 'invalid' === ImageFormat::get_webp_safety( $fixtures . 'zero-byte.webp' ), 'A zero-byte WebP was accepted.' );
} );

vio_test( 'animated WebP sources are preserved and flattened AVIF derivatives are never delivered', static function () {
	$id = vio_upload_fixture( 'animated-source.webp', true );
	$source_path = (string) get_attached_file( $id );
	$source_hash = hash_file( 'sha256', $source_path );
	vio_assert( 'animated' === ImageFormat::get_webp_safety( $source_path ), 'The uploaded WebP fixture lost its animation marker.' );

	$webp = ( new WebPGenerator() )->generate( $id );
	$avif = ( new AVIFGenerator() )->generate( $id );
	$counts = ( new ResponsiveDerivativeGenerator() )->generate( $id, (array) wp_get_attachment_metadata( $id ) );
	vio_assert( empty( $webp['success'] ) && false !== strpos( (string) $webp['message'], 'Animated WebP' ), 'The WebP engine did not report a clear animation skip.' );
	vio_assert( empty( $avif['success'] ) && false !== strpos( (string) $avif['message'], 'Animated WebP' ), 'The AVIF engine did not report a clear animation skip.' );
	vio_assert( 1 === (int) $counts['skipped'] && 0 === (int) $counts['webp'] && 0 === (int) $counts['avif'], 'Responsive processing derived from an animated source.' );
	vio_assert( hash_file( 'sha256', $source_path ) === $source_hash, 'An animated WebP source changed during processing.' );
	vio_assert( '' === (string) get_post_meta( $id, '_vacimg_backup_path', true ), 'A backup was created for an unsupported animated source.' );
	vio_assert( empty( get_post_meta( $id, '_vacimg_derivatives', true ) ), 'The animated source received a plugin derivative registry.' );

	$static_id = vio_upload_image( 'jpg', 11, 94 );
	$static_avif = ( new AVIFGenerator() )->generate( $static_id );
	$static_avif_path = (string) ( $static_avif['avif_path'] ?? '' );
	if ( empty( $static_avif['success'] ) ) {
		vio_assert( false !== strpos( (string) ( $static_avif['message'] ?? '' ), 'not available' ), 'The runtime failed AVIF generation for an unexpected reason.' );
		vio_assert( ! is_file( $static_avif_path ), 'The unavailable AVIF encoder left an invalid output file.' );
		return;
	}
	vio_assert( is_file( $static_avif_path ), 'The runtime reported AVIF success without creating a fixture.' );
	$flattened_path = $source_path . '.legacy-flat.avif';
	vio_assert( copy( $static_avif_path, $flattened_path ), 'Could not create the legacy flattened-derivative fixture.' );
	$source_relative = DerivativeResolver::relative_path( $source_path );
	$derivative_relative = DerivativeResolver::relative_path( $flattened_path );
	$registry = [
		$source_relative => [
			'avif' => [
				'path'        => wp_normalize_path( $flattened_path ),
				'relative'    => $derivative_relative,
				'source_hash' => md5_file( $source_path ),
				'bytes'       => filesize( $flattened_path ),
				'updated_at'  => time(),
			],
		],
	];
	update_post_meta( $id, '_vacimg_derivatives', $registry );
	$_SERVER['HTTP_ACCEPT'] = 'image/avif';
	$url = (string) wp_get_attachment_url( $id );
	$candidate = ( new DeliveryEngine() )->diagnostic_candidate( $id, $source_path, $url );
	wp_delete_file( $flattened_path );
	delete_post_meta( $id, '_vacimg_derivatives' );
	vio_assert( $candidate === $url, 'Frontend delivery selected a flattened derivative for an animated source.' );
} );

vio_test( 'client-side media processing defers work until saved final metadata and reconciles retries idempotently', static function () {
	global $wpdb;
	$attachment_id = 0;
	$previous_settings = get_option( CompressionSettings::OPTION_NAME, null );
	$had_settings = false !== $previous_settings;
	$automation = new UploadAutomation();

	try {
		$settings = CompressionSettings::get();
		$settings['auto_optimize_uploads'] = false;
		update_option( CompressionSettings::OPTION_NAME, $settings );
		$attachment_id = vio_upload_image( 'jpg', 29, 93 );

		$settings['auto_optimize_uploads'] = true;
		$settings['auto_optimize_mode'] = 'immediate';
		$settings['safe_mode'] = false;
		$settings['enable_webp'] = true;
		$settings['enable_avif'] = true;
		$settings['enable_backups'] = true;
		update_option( CompressionSettings::OPTION_NAME, $settings );

		$request = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$request->set_param( 'generate_sub_sizes', false );
		$automation->track_client_side_media_create( null, null, $request );
		$full_metadata = (array) wp_get_attachment_metadata( $attachment_id );
		$incomplete_metadata = [
			'file'   => $full_metadata['file'],
			'width'  => $full_metadata['width'],
			'height' => $full_metadata['height'],
			'sizes'  => [],
		];
		$created_metadata = $automation->handle_attachment_metadata( $incomplete_metadata, $attachment_id, 'create' );
		wp_update_attachment_metadata( $attachment_id, $created_metadata );

		$queue_table = new QueueManager();
		$queue_table_name = $queue_table->get_table_name();
		$jobs_before_finalize = absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$queue_table_name} WHERE attachment_id = %d", $attachment_id ) ) );
		vio_assert( 'awaiting_metadata' === get_post_meta( $attachment_id, '_vacimg_auto_status', true ), 'The client-side create request did not leave the attachment waiting for final metadata.' );
		vio_assert( '' === (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ), 'The create request made a backup before Core finalized the attachment.' );
		vio_assert( 0 === $jobs_before_finalize, 'The create request queued an incomplete attachment.' );

		$final_metadata = $automation->handle_attachment_metadata( $full_metadata, $attachment_id, 'update' );
		wp_update_attachment_metadata( $attachment_id, $final_metadata );
		$automation->process_after_attachment_metadata_saved( 0, $attachment_id, '_wp_attachment_metadata', $final_metadata );
		$backup_path = (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true );
		$backup_hash = is_file( $backup_path ) ? hash_file( 'sha256', $backup_path ) : '';
		$registry_before_retry = (array) get_post_meta( $attachment_id, '_vacimg_derivatives', true );
		vio_assert( 'optimized' === get_post_meta( $attachment_id, '_vacimg_auto_status', true ), 'Finalized metadata did not start immediate optimization.' );
		vio_assert( is_file( $backup_path ) && '' !== $backup_hash, 'Finalized processing did not create a verifiable original backup.' );
		vio_assert( ! empty( $registry_before_retry ), 'Finalized processing did not register modern derivatives.' );

		$retry_metadata = $automation->handle_attachment_metadata( $full_metadata, $attachment_id, 'update' );
		wp_update_attachment_metadata( $attachment_id, $retry_metadata );
		$automation->process_after_attachment_metadata_saved( 0, $attachment_id, '_wp_attachment_metadata', $retry_metadata );
		$jobs_after_retry = absint( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$queue_table_name} WHERE attachment_id = %d", $attachment_id ) ) );
		vio_assert( (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ) === $backup_path, 'A repeated finalize pass created a duplicate backup.' );
		vio_assert( is_file( $backup_path ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup_path ) ), 'A repeated finalize pass changed the original backup.' );
		vio_assert( $registry_before_retry === (array) get_post_meta( $attachment_id, '_vacimg_derivatives', true ), 'A repeated finalize pass duplicated derivative registry entries.' );
		vio_assert( $jobs_before_finalize === $jobs_after_retry, 'A repeated finalize pass created a duplicate queue job.' );

		$reset_request = new WP_REST_Request( 'POST', '/wp/v2/media' );
		$reset_request->set_param( 'generate_sub_sizes', true );
		$automation->track_client_side_media_create( null, null, $reset_request );
	} finally {
		if ( $had_settings ) {
			update_option( CompressionSettings::OPTION_NAME, $previous_settings );
		} else {
			delete_option( CompressionSettings::OPTION_NAME );
		}
		if ( $attachment_id > 0 ) {
			wp_delete_attachment( $attachment_id, true );
		}
	}
} );

vio_test( 'server-side upload metadata is reconciled at shutdown after Core persists final sub-sizes', static function () {
	$previous_settings = get_option( CompressionSettings::OPTION_NAME, null );
	$had_settings      = false !== $previous_settings;
	$attachment_id     = 0;

	try {
		$settings = CompressionSettings::get();
		$settings['auto_optimize_uploads'] = false;
		update_option( CompressionSettings::OPTION_NAME, $settings );
		$attachment_id = vio_upload_image( 'jpg', 31, 92 );
		$source_path   = (string) get_attached_file( $attachment_id );
		$source_hash   = hash_file( 'sha256', $source_path );

		$settings['auto_optimize_uploads'] = true;
		$settings['auto_optimize_mode']    = 'immediate';
		$settings['safe_mode']             = false;
		$settings['enable_webp']           = true;
		$settings['enable_avif']           = true;
		$settings['enable_backups']        = true;
		update_option( CompressionSettings::OPTION_NAME, $settings );

		$metadata   = (array) wp_get_attachment_metadata( $attachment_id );
		$automation = new UploadAutomation();
		$automation->handle_attachment_metadata( $metadata, $attachment_id, 'create' );
		vio_assert( '' === (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ), 'Processing started before the request-end reconciliation.' );

		$automation->process_pending_metadata_on_shutdown();
		$backup_path = (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true );
		vio_assert( 'optimized' === get_post_meta( $attachment_id, '_vacimg_auto_status', true ), 'The server-side upload was not processed after Core finalized its metadata.' );
		vio_assert( is_file( $backup_path ) && hash_equals( $source_hash, hash_file( 'sha256', $backup_path ) ), 'Shutdown reconciliation did not preserve the uploaded source checksum.' );
		vio_assert( ! empty( get_post_meta( $attachment_id, '_vacimg_derivatives', true ) ), 'Shutdown reconciliation did not register modern derivatives.' );
	} finally {
		if ( $had_settings ) {
			update_option( CompressionSettings::OPTION_NAME, $previous_settings );
		} else {
			delete_option( CompressionSettings::OPTION_NAME );
		}
		if ( $attachment_id > 0 ) {
			wp_delete_attachment( $attachment_id, true );
		}
	}
} );

vio_test( 'restore never writes through a source symlink outside uploads', static function () {
	$id       = vio_upload_image( 'jpg', 17, 94 );
	$source   = wp_normalize_path( (string) get_attached_file( $id ) );
	$original = hash_file( 'sha256', $source );
	$backup   = ( new BackupManager() )->create_backup_path( $id, $source );
	vio_assert( '' !== $backup && copy( $source, $backup ), 'Could not create the symlink restore backup.' );
	update_post_meta( $id, '_vacimg_backup_path', $backup );

	$outside = sys_get_temp_dir() . '/vio-restore-outside-' . wp_generate_password( 12, false, false ) . '.txt';
	$sentinel = 'synthetic outside target must remain untouched';
	vio_assert( false !== file_put_contents( $outside, $sentinel ), 'Could not create the outside target sentinel.' );
	vio_assert( unlink( $source ) && symlink( $outside, $source ), 'Could not stage the source symlink fixture.' );

	try {
		$result = ( new RestoreEngine() )->restore( $id );
		clearstatcache( true, $source );
		vio_assert( $sentinel === file_get_contents( $outside ), 'Restore wrote backup bytes through a source symlink into an outside target.' );

		if ( ! empty( $result['success'] ) ) {
			vio_assert( ! is_link( $source ) && hash_equals( $original, hash_file( 'sha256', $source ) ), 'A successful restore did not replace the source symlink with original bytes.' );
		} else {
			vio_assert( is_link( $source ) && false !== strpos( (string) ( $result['message'] ?? '' ), 'mount' ), 'Restore failed without preserving the source link or reporting a mount safety condition.' );
		}
	} finally {
		if ( is_link( $source ) ) {
			unlink( $source );
		}
		if ( file_exists( $source ) ) {
			wp_delete_file( $source );
		}
		wp_delete_attachment( $id, true );
		if ( file_exists( $outside ) ) {
			unlink( $outside );
		}
	}
} );

vio_test( 'queue rejects duplicate attachment jobs and atomically claims a pending job once', static function () {
	global $wpdb;
	$id = vio_upload_image( 'jpg', 6, 94 );
	$manager = new QueueManager();
	vio_assert( $manager->add_attachment( $id ), 'The first queue insertion failed.' );
	vio_assert( ! $manager->add_attachment( $id ), 'A duplicate queue insertion was accepted.' );
	$table = $wpdb->prefix . 'vacimg_queue';
	$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d", $id ) );
	vio_assert( 1 === $count, 'The attachment has more than one queue row.' );
	$queue_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE attachment_id = %d", $id ) );
	vio_assert( $manager->claim_job( $queue_id ), 'The first atomic queue claim failed.' );
	vio_assert( ! $manager->claim_job( $queue_id ), 'The same pending queue row was claimed twice.' );
	vio_assert( $manager->mark_completed( $queue_id ), 'Could not finalize the atomic claim fixture.' );
} );

vio_test( 'attachment operation lock serializes independent workers and supports nested generators', static function () {
	$id = vio_upload_image( 'jpg', 12, 94 );
	global $wpdb;
	$host   = (string) $wpdb->dbhost;
	$port   = (int) ini_get( 'mysqli.default_port' );
	$socket = null;
	if ( preg_match( '/^(.+):([0-9]+)$/', $host, $matches ) ) {
		$host = $matches[1];
		$port = absint( $matches[2] );
	} elseif ( preg_match( '/^([^:]+):(.+)$/', $host, $matches ) ) {
		$host   = $matches[1];
		$socket = $matches[2];
	}
	$connection = mysqli_init();
	vio_assert( $connection instanceof mysqli && $connection->real_connect( $host, $wpdb->dbuser, $wpdb->dbpassword, $wpdb->dbname, $port, $socket ), 'Could not open the second QA database connection.' );
	$name = AttachmentOperationLock::get_lock_name( $id );
	$lock = $connection->prepare( 'SELECT GET_LOCK( ?, 0 )' );
	$lock->bind_param( 's', $name );
	$lock->execute();
	$lock->bind_result( $acquired );
	$lock->fetch();
	$lock->close();
	vio_assert( '1' === (string) $acquired, 'Second connection could not acquire the fixture lock.' );
	vio_assert( ! AttachmentOperationLock::acquire( $id, 0 ), 'A second worker acquired a held attachment lock.' );
	$release = $connection->prepare( 'SELECT RELEASE_LOCK( ? )' );
	$release->bind_param( 's', $name );
	$release->execute();
	$release->close();
	$connection->close();
	vio_assert( AttachmentOperationLock::acquire( $id, 0 ), 'Attachment lock could not be acquired after release.' );
	vio_assert( AttachmentOperationLock::acquire( $id, 0 ), 'Nested generator lock acquisition was not re-entrant.' );
	vio_assert( AttachmentOperationLock::release( $id ), 'Nested lock depth did not release cleanly.' );
	vio_assert( AttachmentOperationLock::release( $id ), 'Outer attachment lock did not release cleanly.' );
} );

vio_test( 'abandoned stale queue jobs are recovered and completed on the next batch', static function () {
	global $wpdb;
	$id      = vio_upload_image( 'jpg', 15, 94 );
	$manager = new QueueManager();
	$table   = $wpdb->prefix . 'vacimg_queue';

	vio_assert( $manager->add_attachment( $id ), 'Could not add the stale queue fixture.' );
	$queue_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE attachment_id = %d", $id ) );
	vio_assert( $queue_id > 0 && $manager->claim_job( $queue_id ), 'Could not claim the stale queue fixture.' );
	$wpdb->query(
		$wpdb->prepare(
			"UPDATE {$table} SET started_at = DATE_SUB( %s, INTERVAL %d SECOND ) WHERE id = %d AND status = %s",
			current_time( 'mysql' ),
			3600,
			$queue_id,
			'processing'
		)
	);

	vio_assert( 1 === $manager->recover_stale_jobs(), 'An abandoned processing job was not requeued.' );
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, started_at FROM {$table} WHERE id = %d", $queue_id ) );
	vio_assert( 'pending' === (string) $row->status && null === $row->started_at, 'Recovery did not clear the abandoned processing state.' );

	$manager->start_queue();
	$result = ( new QueueProcessor( $manager ) )->process_batch( 1 );
	$status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $queue_id ) );
	vio_assert( 1 === absint( $result['completed'] ) && 'completed' === $status, 'The recovered job did not complete on retry.' );
	wp_delete_attachment( $id, true );
} );

vio_test( 'stale queue recovery leaves a job processing while its attachment lock is held', static function () {
	global $wpdb;
	$id      = vio_upload_image( 'jpg', 16, 94 );
	$manager = new QueueManager();
	$table   = $wpdb->prefix . 'vacimg_queue';

	vio_assert( $manager->add_attachment( $id ), 'Could not add the locked stale queue fixture.' );
	$queue_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE attachment_id = %d", $id ) );
	vio_assert( $queue_id > 0 && $manager->claim_job( $queue_id ), 'Could not claim the locked stale queue fixture.' );
	$wpdb->query(
		$wpdb->prepare(
			"UPDATE {$table} SET started_at = DATE_SUB( %s, INTERVAL %d SECOND ) WHERE id = %d AND status = %s",
			current_time( 'mysql' ),
			3600,
			$queue_id,
			'processing'
		)
	);

	$host   = (string) $wpdb->dbhost;
	$port   = (int) ini_get( 'mysqli.default_port' );
	$socket = null;
	if ( preg_match( '/^(.+):([0-9]+)$/', $host, $matches ) ) {
		$host = $matches[1];
		$port = absint( $matches[2] );
	} elseif ( preg_match( '/^([^:]+):(.+)$/', $host, $matches ) ) {
		$host   = $matches[1];
		$socket = $matches[2];
	}
	$connection = mysqli_init();
	vio_assert( $connection instanceof mysqli && $connection->real_connect( $host, $wpdb->dbuser, $wpdb->dbpassword, $wpdb->dbname, $port, $socket ), 'Could not open the active-worker QA database connection.' );

	$name = AttachmentOperationLock::get_lock_name( $id );
	$lock = $connection->prepare( 'SELECT GET_LOCK( ?, 0 )' );
	$lock->bind_param( 's', $name );
	$lock->execute();
	$lock->bind_result( $acquired );
	$lock->fetch();
	$lock->close();
	vio_assert( '1' === (string) $acquired, 'Could not acquire the active-worker fixture lock.' );

	try {
		vio_assert( 0 === $manager->recover_stale_jobs(), 'A live worker job was requeued while its attachment lock was held.' );
		$status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $queue_id ) );
		vio_assert( 'processing' === $status, 'The locked job did not remain processing.' );
	} finally {
		$release = $connection->prepare( 'SELECT RELEASE_LOCK( ? )' );
		$release->bind_param( 's', $name );
		$release->execute();
		$release->close();
		$connection->close();
	}

	vio_assert( 1 === $manager->recover_stale_jobs(), 'A stale job was not requeued after its active lock was released.' );
	$status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $queue_id ) );
	vio_assert( 'pending' === $status, 'The unlocked stale job did not return to pending.' );
	$manager->remove_attachment( $id );
	wp_delete_attachment( $id, true );
} );

vio_test( 'restore cancels a pending optimization job and keeps the original bytes', static function () {
	global $wpdb;
	$id = vio_upload_image( 'jpg', 13, 94 );
	$source = wp_normalize_path( (string) get_attached_file( $id ) );
	$original_hash = hash_file( 'sha256', $source );
	$backup_manager = new BackupManager();
	$backup = $backup_manager->create_backup_path( $id, $source );
	vio_assert( '' !== $backup && copy( $source, $backup ), 'Could not create the original backup fixture.' );
	update_post_meta( $id, '_vacimg_backup_path', $backup );
	$replacement = vio_make_image( 'jpg', 14, 78 );
	vio_assert( copy( $replacement, $source ), 'Could not stage the optimized-source fixture.' );
	wp_delete_file( $replacement );
	$manager = new QueueManager();
	vio_assert( $manager->add_attachment( $id, true ), 'Could not create the pending queue row.' );
	$manager->start_queue();
	$result = ( new RestoreEngine() )->restore( $id );
	$table = $wpdb->prefix . 'vacimg_queue';
	$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d AND status = %s", $id, 'pending' ) );
	$stats = $manager->get_statistics();
	vio_assert( ! empty( $result['success'] ), 'Restore failed while a pending job existed.' );
	vio_assert( hash_equals( $original_hash, hash_file( 'sha256', $source ) ), 'Restore did not return the original checksum.' );
	vio_assert( 0 === $rows, 'Restore left a pending optimization job that could overwrite the restored image later.' );
	vio_assert( 'idle' === $stats['state'], 'Queue did not return to idle after its only pending job was cancelled.' );
} );

vio_test( 'retrying failed automatic uploads resets their status and completes successfully', static function () {
	global $wpdb;
	$ids = [ vio_upload_image( 'webp', 9, 82 ), vio_upload_image( 'webp', 10, 82 ) ];
	$manager = new QueueManager();
	$table = $wpdb->prefix . 'vacimg_queue';
	$queue_ids = [];

	foreach ( $ids as $id ) {
		update_post_meta( $id, '_vacimg_auto_status', 'failed' );
		vio_assert( $manager->add_attachment( $id ), 'Could not add the retry fixture to the queue.' );
		$queue_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE attachment_id = %d", $id ) );
		vio_assert( $queue_id > 0 && $manager->mark_failed( $queue_id, 'Synthetic first-attempt failure.' ), 'Could not mark the retry fixture failed.' );
		$queue_ids[] = $queue_id;
	}

	vio_assert( $manager->retry_job( $queue_ids[0] ), 'The per-job retry was rejected.' );
	vio_assert( 'pending' === get_post_meta( $ids[0], '_vacimg_auto_status', true ), 'The per-job retry left automatic-upload status failed.' );
	vio_assert( 1 === $manager->retry_failed_jobs(), 'The bulk retry did not requeue exactly one remaining failed job.' );
	vio_assert( 'pending' === get_post_meta( $ids[1], '_vacimg_auto_status', true ), 'The bulk retry left automatic-upload status failed.' );

	$manager->start_queue();
	$result = ( new QueueProcessor( $manager ) )->process_batch( 2 );
	vio_assert( 2 === absint( $result['completed'] ) && 0 === absint( $result['failed'] ), 'Retried WebP uploads did not complete.' );
	foreach ( $ids as $id ) {
		$state = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE attachment_id = %d", $id ) );
		vio_assert( 'completed' === $state, 'A retried queue row did not reach completed state.' );
		vio_assert( 'optimized' === get_post_meta( $id, '_vacimg_auto_status', true ), 'Successful retry did not clear the automatic-upload failure state.' );
	}
} );

vio_test( 'authors cannot see or invoke image actions for another user\'s attachment', static function () {
	global $vio_admin_id;
	$id = vio_upload_image( 'jpg', 7, 94 );
	$author_id = username_exists( 'vio_qa_author' );
	if ( ! $author_id ) {
		$author_id = wp_insert_user(
			[
				'user_login' => 'vio_qa_author',
				'user_pass'  => wp_generate_password( 32, true, true ),
				'user_email' => 'vio-qa-author@example.invalid',
				'role'       => 'author',
			]
		);
	}
	vio_assert( ! is_wp_error( $author_id ), 'Could not create the restricted author role.' );
	wp_set_current_user( (int) $author_id );
	vio_assert( current_user_can( 'upload_files' ) && ! current_user_can( 'edit_post', $id ), 'The test user does not have the expected restricted capabilities.' );
	$post = get_post( $id );
	$actions = ( new AttachmentActions() )->add_row_actions( [], $post );
	vio_assert( ! isset( $actions['vacimg_generate_webp'] ), 'A non-owner sees a row action for another user\'s media.' );
	ob_start();
	( new LibraryIntegration() )->render_column( 'vacimg_image_optimizer', $id );
	$inline = (string) ob_get_clean();
	vio_assert( false === strpos( $inline, 'vacimg-media-action' ), 'A non-owner sees inline actions for another user\'s media.' );
	$before = get_post_meta( $id, '_vacimg_webp_path', true );
	$action = 'vacimg_generate_webp';
	$_GET = [ 'action' => $action, 'attachment_id' => $id, '_wpnonce' => wp_create_nonce( $action . '_' . $id ) ];
	$_REQUEST = $_GET;
	$die_filter = static function () {
		return static function () {
			throw new RuntimeException( 'blocked' );
		};
	};
	$redirect_filter = static function () {
		throw new RuntimeException( 'redirected' );
	};
	add_filter( 'wp_die_handler', $die_filter );
	add_filter( 'wp_redirect', $redirect_filter );
	$caught = '';
	try {
		( new AttachmentActions() )->handle_action();
	} catch ( Throwable $throwable ) {
		$caught = $throwable->getMessage();
	} finally {
		remove_filter( 'wp_die_handler', $die_filter );
		remove_filter( 'wp_redirect', $redirect_filter );
		wp_set_current_user( $vio_admin_id );
	}
	vio_assert( 'blocked' === $caught, 'An author with upload_files invoked an action on another user\'s attachment.' );
	vio_assert( $before === get_post_meta( $id, '_vacimg_webp_path', true ), 'The restricted action changed image metadata.' );
} );

vio_test( 'modern-format migration is idempotent across completed reruns', static function () {
	$settings = CompressionSettings::get();
	$without_delivery = $settings;
	$without_delivery['enable_frontend_delivery'] = false;
	update_option( CompressionSettings::OPTION_NAME, $without_delivery );
	$id = vio_upload_image( 'jpg', 8, 94 );
	$with_delivery = $without_delivery;
	$with_delivery['enable_frontend_delivery'] = true;
	update_option( CompressionSettings::OPTION_NAME, $with_delivery );
	$migration = new ModernFormatMigration();
	$only_fixture = static function ( $query ) use ( $id ) {
		if ( $query instanceof WP_Query && 'attachment' === $query->get( 'post_type' ) && 'image' === $query->get( 'post_mime_type' ) ) {
			$query->set( 'post__in', [ $id ] );
		}
	};
	add_action( 'pre_get_posts', $only_fixture );
	try {
		$scan = $migration->scan();
		vio_assert( 1 === (int) $scan['summary']['scanned'], 'The migration fixture query did not isolate one synthetic attachment.' );
		vio_assert( (int) $scan['summary']['missing'] > 0, 'The migration fixture unexpectedly began delivery-ready.' );
		$migration->start();
		$first = $migration->process_batch( 10 );
		vio_assert( 'completed' === $first['state'], 'The initial migration pass did not complete.' );
		vio_assert( (int) $first['results']['generated'] > 0, 'The initial migration did not generate missing derivatives.' );
		$registry = get_post_meta( $id, '_vacimg_derivatives', true );
		$ready = $migration->scan();
		vio_assert( 1 === (int) $ready['summary']['scanned'] && 0 === (int) $ready['summary']['missing'] && 0 === (int) $ready['summary']['stale'], 'The completed migration did not report the attachment ready on its next scan.' );
		$migration->start();
		$second = $migration->process_batch( 10 );
		vio_assert( 'completed' === $second['state'], 'The repeated migration pass did not complete.' );
		vio_assert( 0 === (int) $second['results']['generated'], 'A completed migration rerun generated duplicate derivatives.' );
		vio_assert( $registry === get_post_meta( $id, '_vacimg_derivatives', true ), 'A completed migration rerun changed the derivative registry.' );
	} finally {
		remove_action( 'pre_get_posts', $only_fixture );
		update_option( CompressionSettings::OPTION_NAME, $settings );
	}
} );

vio_test( 'attachment deletion removes plugin derivatives and its owned backup', static function () {
	$id = vio_upload_image( 'jpg', 8, 94 );
	$path = (string) get_attached_file( $id );
	$generated = ( new WebPGenerator() )->generate( $id );
	vio_assert( ! empty( $generated['success'] ), 'Could not create deletion cleanup derivatives.' );
	$generator = new ResponsiveDerivativeGenerator();
	$generator->generate( $id, (array) wp_get_attachment_metadata( $id ) );
	$paths = vio_derivative_paths( $id );
	$backup = (string) get_post_meta( $id, '_vacimg_backup_path', true );
	$linked_ids = vio_derivative_attachment_ids( $id );
	vio_assert( count( $paths ) >= 1 && is_file( $backup ), 'The cleanup fixture did not create derivatives and backup.' );
	wp_delete_attachment( $id, true );
	foreach ( $paths as $derivative ) {
		vio_assert( ! file_exists( $derivative ), 'Deleting the source left a plugin derivative on disk: ' . basename( $derivative ) );
	}
	foreach ( $linked_ids as $derivative_id ) {
		vio_assert( ! get_post( $derivative_id ), 'Deleting the source left its derivative attachment in the Media Library.' );
	}
	vio_assert( ! file_exists( $path ), 'WordPress did not delete the source file.' );
	vio_assert( ! file_exists( $backup ), 'Deleting the source left its attachment-owned private backup orphaned.' );
} );


vio_test( 'admin views expose accessible control names', static function () {
	wp_set_current_user( 1 );
	$views = [
		[ new LazyLoad(), [ 'aria-label="Enable Lazy Loading"' ] ],
		[ new BackupRestore(), [ 'aria-label="Enable Backups"', 'for="vacimg-backup-retention-days"' ] ],
		[ new Exclusions(), [ 'aria-label="Exclude GIF Animations"', 'aria-label="Exclude SVG Files"' ] ],
		[ new BulkOptimize(), [ 'role="progressbar"', 'aria-label="Queue Progress"' ] ],
		[ new SystemStatus(), [ 'aria-labelledby="vacimg-debug-info-heading"' ] ],
	];

	foreach ( $views as [ $view, $needles ] ) {
		ob_start();
		try {
			$view->render();
			$markup = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}

		foreach ( $needles as $needle ) {
			vio_assert( false !== strpos( $markup, $needle ), 'An admin view is missing its accessible name markup: ' . $needle );
		}
	}
} );
vio_test( 'scrollable admin tables are named keyboard-accessible regions', static function () {
	wp_set_current_user( 1 );
	ob_start();
	( new BulkOptimize() )->render();
	$bulk_markup = (string) ob_get_clean();
	vio_assert( false !== strpos( $bulk_markup, '<h2 id="vacimg-failed-jobs-heading">' ), 'The failed-jobs table heading does not expose its label ID.' );
	vio_assert( false !== strpos( $bulk_markup, 'role="region" tabindex="0" aria-labelledby="vacimg-failed-jobs-heading"' ), 'The failed-jobs table region is not named and keyboard-accessible.' );

	$reports = new Reports();
	$render_table = new \ReflectionMethod( Reports::class, 'render_report_table' );
	$render_table->setAccessible( true );
	$row = (object) [
		'ID'              => 1,
		'post_title'      => 'Accessible QA image',
		'source_size'     => 100,
		'webp_size'       => 80,
		'avif_size'       => 0,
		'savings_bytes'   => 20,
		'savings_percent' => 20.0,
		'optimized_at'    => current_time( 'mysql' ),
	];
	ob_start();
	$render_table->invoke( $reports, [ $row ], [], 'recent' );
	$render_table->invoke( $reports, [ $row ], [], 'savings' );
	$report_tables = (string) ob_get_clean();
	vio_assert( 2 === substr_count( $report_tables, 'role="region" tabindex="0" aria-labelledby="' ), 'Both report table regions must be keyboard-accessible and named.' );
	vio_assert( false !== strpos( $report_tables, 'aria-labelledby="vacimg-recent-activity-heading"' ), 'The recent-activity table is not labelled by its heading.' );
	vio_assert( false !== strpos( $report_tables, 'aria-labelledby="vacimg-top-savings-heading"' ), 'The top-savings table is not labelled by its heading.' );
	$css = file_get_contents( VACIMG_PLUGIN_DIR . 'assets/admin/css/admin.css' );
	vio_assert( is_string( $css ) && 1 === preg_match( '/\\.vacimg-table-wrap:focus-visible\\s*\\{[^}]*outline:\\s*2px solid var\\(--vacimg-primary\\);/s', $css ), 'The scrollable table region has no visible keyboard focus indicator.' );
} );

vio_test( 'admin semantic color tokens meet WCAG AA contrast', static function () {
	$css = file_get_contents( VACIMG_PLUGIN_DIR . 'assets/admin/css/admin.css' );
	vio_assert( is_string( $css ), 'Could not read the admin color tokens.' );
	$tokens = [
		[ 'primary', '#FFFFFF' ],
		[ 'primary-dark', '#FFFFFF' ],
		[ 'secondary', '#FFFFFF' ],
		[ 'tertiary', '#FFFFFF' ],
		[ 'success', '#E4F8EC' ],
		[ 'error', '#FDE9E9' ],
		[ 'info', '#E4EFFE' ],
		[ 'muted', '#F3F4F6' ],
	];
	$relative_luminance = static function ( string $hex ): float {
		$channels = [ hexdec( substr( $hex, 1, 2 ) ) / 255, hexdec( substr( $hex, 3, 2 ) ) / 255, hexdec( substr( $hex, 5, 2 ) ) / 255 ];
		foreach ( $channels as &$channel ) {
			$channel = $channel <= 0.04045 ? $channel / 12.92 : pow( ( $channel + 0.055 ) / 1.055, 2.4 );
		}
		unset( $channel );
		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	};
	$contrast_ratio = static function ( string $first, string $second ) use ( $relative_luminance ): float {
		$luminances = [ $relative_luminance( $first ), $relative_luminance( $second ) ];
		rsort( $luminances, SORT_NUMERIC );
		return ( $luminances[0] + 0.05 ) / ( $luminances[1] + 0.05 );
	};
	foreach ( $tokens as [ $token, $background ] ) {
		$found = preg_match( '/--vacimg-' . preg_quote( $token, '/' ) . ':\s*(#[0-9a-f]{6})/i', $css, $matches );
		vio_assert( 1 === $found, 'Missing admin semantic color token: ' . $token );
		$ratio = $contrast_ratio( $matches[1], $background );
		vio_assert( $ratio >= 4.5, sprintf( 'Admin token %s has insufficient contrast: %.2f:1', $token, $ratio ) );
	}
} );

vio_test( 'quick action buttons use border-box sizing in narrow dashboard grids', static function () {
	$css = file_get_contents( VACIMG_PLUGIN_DIR . 'assets/admin/css/admin.css' );
	vio_assert( is_string( $css ), 'Could not read the admin stylesheet for the responsive quick-action regression.' );
	$found = preg_match( '/\.vacimg-quick-actions\s+\.vacimg-button\s*\{[^}]*box-sizing\s*:\s*border-box\s*;/s', $css );
	vio_assert( 1 === $found, 'Quick-action buttons do not constrain their padding inside the grid track.' );
} );

fwrite( STDOUT, "SUMMARY: {$GLOBALS['vio_pass']} passed, {$GLOBALS['vio_fail']} failed\n" );
if ( $GLOBALS['vio_fail'] > 0 ) {
	WP_CLI::error( 'One or more Vacuum Image Optimizer integration regressions failed.' );
}
WP_CLI::success( 'All Vacuum Image Optimizer integration regressions passed.' );
