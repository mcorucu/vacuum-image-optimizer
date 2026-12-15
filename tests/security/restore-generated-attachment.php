<?php
/**
 * Regression for deleting generated attachments and restoring WebP sources.
 * Run with WP-CLI on an isolated WordPress QA installation with GD WebP/AVIF.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use VacuumImageOptimizer\Engine\AVIFGenerator;
use VacuumImageOptimizer\Engine\RestoreEngine;
use VacuumImageOptimizer\Engine\WebPGenerator;
use VacuumImageOptimizer\Settings\CompressionSettings;

$previous = get_option( CompressionSettings::OPTION_NAME );
$settings = CompressionSettings::get();
$settings['enable_backups'] = true;
$settings['enable_webp'] = true;
$settings['enable_avif'] = true;
$settings['auto_optimize_uploads'] = false;
update_option( CompressionSettings::OPTION_NAME, $settings );

try {
	$image = imagecreatetruecolor( 320, 240 );
	for ( $y = 0; $y < 240; ++$y ) {
		for ( $x = 0; $x < 320; ++$x ) {
			$color = imagecolorallocate( $image, ( $x * 3 + $y ) % 255, ( $x + $y * 5 ) % 255, ( $x * 7 + $y ) % 255 );
			imagesetpixel( $image, $x, $y, $color );
		}
	}
	ob_start();
	imagewebp( $image, null, 95 );
	$bytes = (string) ob_get_clean();
	imagedestroy( $image );
	$upload = wp_upload_bits( 'vio-restore-regression.webp', null, $bytes );
	if ( ! empty( $upload['error'] ) ) {
		throw new RuntimeException( 'Synthetic upload failed.' );
	}
	$id = wp_insert_attachment(
		[ 'post_mime_type' => 'image/webp', 'post_title' => 'VIO restore regression synthetic', 'post_status' => 'inherit' ],
		$upload['file'],
		0,
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'Synthetic attachment failed.' );
	}
	$id = (int) $id;
	$metadata = wp_generate_attachment_metadata( $id, $upload['file'] );
	wp_update_attachment_metadata( $id, $metadata );
	$original = hash_file( 'sha256', $upload['file'] );
	$webp = ( new WebPGenerator() )->generate( $id );
	$avif = new AVIFGenerator();
	$generated = $avif->generate( $id );
	$derivative = (int) get_post_meta( $id, '_vacimg_avif_attachment_id', true );
	if ( empty( $webp['success'] ) || empty( $generated['success'] ) || ! $derivative || $derivative === $id ) {
		throw new RuntimeException( 'Synthetic derivatives were not created.' );
	}
	$before_delete = hash_file( 'sha256', $upload['file'] );
	wp_delete_attachment( $derivative, true );
	$checks = [
		'derivative_deleted' => ! get_post( $derivative ),
		'source_preserved_on_derivative_delete' => is_file( $upload['file'] ) && hash_file( 'sha256', $upload['file'] ) === $before_delete,
	];
	$generated = $avif->generate( $id );
	$restore = ( new RestoreEngine() )->restore( $id );
	$checks['restore_success'] = ! empty( $generated['success'] ) && ! empty( $restore['success'] );
	$checks['source_restored_from_backup'] = is_file( $upload['file'] ) && hash_file( 'sha256', $upload['file'] ) === $original;
	echo wp_json_encode( [ 'checks' => $checks, 'passed' => ! in_array( false, $checks, true ) ], JSON_PRETTY_PRINT ) . "\n";
	if ( in_array( false, $checks, true ) ) {
		throw new RuntimeException( 'Restore regression failed.' );
	}
} finally {
	update_option( CompressionSettings::OPTION_NAME, $previous );
}
