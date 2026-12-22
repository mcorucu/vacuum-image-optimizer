<?php
/**
 * Verifies graceful behavior when WordPress has no GD or Imagick image editor.
 * Run with: wp eval-file tests/no-encoder.php
 */

use VacuumImageOptimizer\Engine\AVIFGenerator;
use VacuumImageOptimizer\Engine\WebPGenerator;
use VacuumImageOptimizer\Frontend\ResponsiveDerivativeGenerator;
use VacuumImageOptimizer\Settings\CompressionSettings;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'This suite must run through WP-CLI.' );
}

function vio_noenc_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function vio_noenc_test( string $name, callable $test ): void {
	global $vio_noenc_pass, $vio_noenc_fail;
	try {
		$test();
		++$vio_noenc_pass;
		echo "PASS: {$name}\n";
	} catch ( Throwable $throwable ) {
		++$vio_noenc_fail;
		echo "FAIL: {$name} — {$throwable->getMessage()}\n";
	}
}

$GLOBALS['vio_noenc_pass'] = 0;
$GLOBALS['vio_noenc_fail'] = 0;
$attachment_id = 0;
$old_settings = get_option( CompressionSettings::OPTION_NAME, null );
$settings_existed = false !== $old_settings;
$source_path = '';
$source_hash = '';

try {
	vio_noenc_test( 'runtime has no GD or Imagick encoders', static function () {
		vio_noenc_assert( ! extension_loaded( 'gd' ), 'GD is loaded.' );
		vio_noenc_assert( ! function_exists( 'imagewebp' ), 'GD WebP encoder is loaded.' );
		vio_noenc_assert( ! function_exists( 'imageavif' ), 'GD AVIF encoder is loaded.' );
		vio_noenc_assert( ! extension_loaded( 'imagick' ), 'Imagick is loaded.' );
	} );

	$uploads = wp_upload_dir();
	vio_noenc_assert( empty( $uploads['error'] ), 'WordPress uploads directory unavailable: ' . (string) ( $uploads['error'] ?? '' ) );
	wp_mkdir_p( $uploads['path'] );
	$source_path = trailingslashit( $uploads['path'] ) . 'vio-no-encoder-' . wp_generate_password( 12, false, false ) . '.jpg';
	$fixture = __DIR__ . '/fixtures/no-encoder.jpg';
	vio_noenc_assert( is_readable( $fixture ) && copy( $fixture, $source_path ), 'Could not stage the no-encoder JPEG fixture.' );
	$source_hash = hash_file( 'sha256', $source_path );
	$relative_file = ltrim( substr( wp_normalize_path( $source_path ), strlen( trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) ) ), '/' );
	$attachment_id = wp_insert_attachment(
		[
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'VIO no-encoder QA fixture',
			'post_status'    => 'inherit',
		],
		$source_path,
		0,
		true
	);
	vio_noenc_assert( ! is_wp_error( $attachment_id ), 'Could not insert fixture attachment: ' . ( is_wp_error( $attachment_id ) ? $attachment_id->get_error_message() : '' ) );
	$attachment_id = (int) $attachment_id;
	$dimensions = getimagesize( $source_path );
	vio_noenc_assert( is_array( $dimensions ), 'Fixture JPEG could not be inspected.' );
	wp_update_attachment_metadata(
		$attachment_id,
		[
			'width'      => (int) $dimensions[0],
			'height'     => (int) $dimensions[1],
			'file'       => $relative_file,
			'filesize'   => filesize( $source_path ),
			'sizes'      => [],
			'image_meta' => [],
		]
	);

	$settings = CompressionSettings::get();
	$settings['enable_webp'] = true;
	$settings['enable_avif'] = true;
	$settings['enable_backups'] = true;
	update_option( CompressionSettings::OPTION_NAME, $settings );

	vio_noenc_test( 'WordPress editor reports image_no_editor', static function () use ( $source_path ) {
		$editor = wp_get_image_editor( $source_path );
		vio_noenc_assert( is_wp_error( $editor ), 'WordPress unexpectedly selected an image editor.' );
		vio_noenc_assert( 'image_no_editor' === $editor->get_error_code(), 'Unexpected editor error: ' . $editor->get_error_code() );
	} );

	vio_noenc_test( 'single-image generators preserve the original and create no output or backup', static function () use ( $attachment_id, $source_path, $source_hash ) {
		$webp = ( new WebPGenerator() )->generate( $attachment_id );
		$avif = ( new AVIFGenerator() )->generate( $attachment_id );
		vio_noenc_assert( empty( $webp['success'] ), 'WebP generator reported success without an encoder.' );
		vio_noenc_assert( empty( $avif['success'] ), 'AVIF generator reported success without an encoder.' );
		vio_noenc_assert( ! is_file( preg_replace( '/\.jpg$/i', '.webp', $source_path ) ), 'WebP output was created.' );
		vio_noenc_assert( ! is_file( preg_replace( '/\.jpg$/i', '.avif', $source_path ) ), 'AVIF output was created.' );
		vio_noenc_assert( '' === (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ), 'A backup was recorded without an available encoder.' );
		vio_noenc_assert( hash_file( 'sha256', $source_path ) === $source_hash, 'Original JPEG bytes changed.' );
	} );

	vio_noenc_test(
		'WebP source remains unchanged without encoders and receives no backup',
		static function () {
			$uploads     = wp_upload_dir();
			$source_path = trailingslashit( $uploads['path'] ) . 'vio-no-encoder-source-' . wp_generate_password( 8, false, false ) . '.webp';
			$fixture     = __DIR__ . '/fixtures/static-source.webp';
			vio_noenc_assert( is_readable( $fixture ) && copy( $fixture, $source_path ), 'Could not stage the no-encoder WebP fixture.' );

			$attachment    = array(
				'post_mime_type' => 'image/webp',
				'post_title'     => 'VIO no-encoder WebP QA fixture',
				'post_status'    => 'inherit',
			);
			$attachment_id = wp_insert_attachment( $attachment, $source_path, 0, true );
			vio_noenc_assert( ! is_wp_error( $attachment_id ), 'Could not insert the no-encoder WebP fixture.' );
			$attachment_id = (int) $attachment_id;
			$source_hash   = hash_file( 'sha256', $source_path );

			try {
				$result = ( new WebPGenerator() )->generate( $attachment_id );
				vio_noenc_assert( empty( $result['success'] ), 'WebP source optimization reported success without an encoder.' );
				vio_noenc_assert( '' === (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ), 'A WebP source backup was recorded without an available encoder.' );
				vio_noenc_assert( hash_equals( $source_hash, hash_file( 'sha256', $source_path ) ), 'WebP source bytes changed without an encoder.' );
				vio_noenc_assert( ! file_exists( $source_path . '.vacimg-tmp.webp' ), 'A WebP temporary output remained without an encoder.' );
			} finally {
				wp_delete_attachment( $attachment_id, true );
			}
		}
	);
	vio_noenc_test( 'responsive generation skips unavailable editors without marking failures', static function () use ( $attachment_id, $source_path ) {
		$counts = ( new ResponsiveDerivativeGenerator() )->generate( $attachment_id, (array) wp_get_attachment_metadata( $attachment_id ) );
		vio_noenc_assert( 0 === $counts['webp'] && 0 === $counts['avif'], 'A responsive derivative was counted as generated.' );
		vio_noenc_assert( 0 === $counts['failed'] && $counts['skipped'] >= 2, 'No-editor results were not classified as skipped: ' . wp_json_encode( $counts ) );
		vio_noenc_assert( ! is_file( preg_replace( '/\.jpg$/i', '.webp', $source_path ) ), 'Responsive WebP output was created.' );
		vio_noenc_assert( ! is_file( preg_replace( '/\.jpg$/i', '.avif', $source_path ) ), 'Responsive AVIF output was created.' );
	} );
} finally {
	if ( $attachment_id > 0 ) {
		wp_delete_attachment( $attachment_id, true );
	} elseif ( '' !== $source_path && is_file( $source_path ) ) {
		wp_delete_file( $source_path );
	}
	if ( $settings_existed ) {
		update_option( CompressionSettings::OPTION_NAME, $old_settings );
	} else {
		delete_option( CompressionSettings::OPTION_NAME );
	}
}

printf( "SUMMARY: %d passed, %d failed\n", $GLOBALS['vio_noenc_pass'], $GLOBALS['vio_noenc_fail'] );
if ( $GLOBALS['vio_noenc_fail'] > 0 ) {
	throw new RuntimeException( 'No-encoder regression suite failed.' );
}
