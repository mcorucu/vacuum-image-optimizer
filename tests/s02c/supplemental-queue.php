<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'WP-CLI required.' );
}
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) {
	require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php';
}
use VacuumImageOptimizer\Queue\QueueManager;
use VacuumImageOptimizer\Queue\QueueProcessor;

class VIO_S02C_No_Image_Editor { public static function test(): bool { return false; } }

function vio_s02c_supp_attachment( string $label, bool $queued = false ): array {
	$uploads = wp_upload_dir();
	$dir = trailingslashit( $uploads['basedir'] ) . 'vio-s02c-supplemental';
	wp_mkdir_p( $dir );
	$path = trailingslashit( $dir ) . sanitize_file_name( $label . '-' . wp_generate_password( 12, false, false ) . '.jpg' );
	$image = imagecreatetruecolor( 480, 320 );
	imagefill( $image, 0, 0, imagecolorallocate( $image, 50, 120, 180 ) );
	for ( $x = 0; $x < 480; $x += 12 ) {
		imageline( $image, $x, 0, 479 - $x, 319, imagecolorallocate( $image, $x % 255, ($x * 3) % 255, ($x * 7) % 255 ) );
	}
	if ( ! imagejpeg( $image, $path, 88 ) ) {
		imagedestroy( $image );
		throw new RuntimeException( 'Synthetic JPEG could not be written.' );
	}
	imagedestroy( $image );
	$relative = ltrim( substr( wp_normalize_path( $path ), strlen( trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) ) ), '/' );
	$id = wp_insert_attachment(
		[ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S02C supplemental ' . $label, 'post_status' => 'inherit' ],
		$path,
		0,
		true,
		false
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	update_attached_file( (int) $id, $path );
	wp_update_attachment_metadata( (int) $id, [ 'width' => 480, 'height' => 320, 'file' => $relative, 'sizes' => [] ] );
	if ( $queued && ! ( new QueueManager() )->add_attachment( (int) $id, true ) ) {
		throw new RuntimeException( 'Synthetic attachment did not enter the queue.' );
	}
	return [ (int) $id, $path ];
}

$case = (string) getenv( 'S02C_SUPPLEMENTAL_CASE' );
$queue = new QueueManager();
$queue->start_queue();
if ( 'Q11' === $case ) {
	[ $id, $path ] = vio_s02c_supp_attachment( 'no-editor', true );
	$source_hash = hash_file( 'sha256', $path );
	$editors = static function () {
		return [ 'VIO_S02C_No_Image_Editor' ];
	};
	add_filter( 'wp_image_editors', $editors, 999 );
	$editor = wp_get_image_editor( $path );
	if ( ! is_wp_error( $editor ) || 'image_no_editor' !== $editor->get_error_code() ) {
		throw new RuntimeException( 'Deterministic no-editor filter did not return image_no_editor.' );
	}
	$result = ( new QueueProcessor( $queue ) )->process_batch( 1 );
	remove_filter( 'wp_image_editors', $editors, 999 );
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $queue->get_table_name() . ' WHERE attachment_id = %d', $id ), ARRAY_A );
	$webp = preg_replace( '/\\.jpg$/i', '.webp', $path );
	$ok = 1 === (int) $result['processed'] && 0 === (int) $result['completed'] && 1 === (int) $result['failed']
		&& is_array( $row ) && 'failed' === $row['status'] && 1 === (int) $row['attempts']
		&& hash_file( 'sha256', $path ) === $source_hash && ! is_file( $webp );
	wp_delete_attachment( $id, true );
	echo 'S02C_SUPPLEMENTAL ' . wp_json_encode( [ 'id' => 'Q11', 'result' => $result, 'row' => $row, 'source_preserved' => true, 'webp_absent' => ! is_file( $webp ), 'ok' => $ok ] ) . PHP_EOL;
	if ( ! $ok ) {
		WP_CLI::halt( 1 );
	}
	exit;
}
if ( 'Q24_PARTIAL' === $case ) {
	[ $good_id, $good_path ] = vio_s02c_supp_attachment( 'bulk-good', true );
	[ $bad_id, $bad_path ] = vio_s02c_supp_attachment( 'bulk-blocked', true );
	$good_hash = hash_file( 'sha256', $good_path );
	$bad_hash = hash_file( 'sha256', $bad_path );
	$bad_webp = preg_replace( '/\\.jpg$/i', '.webp', $bad_path );
	if ( ! mkdir( $bad_webp ) ) {
		throw new RuntimeException( 'Could not create deterministic WebP path obstruction.' );
	}
	$result = ( new QueueProcessor( $queue ) )->process_batch( 2 );
	global $wpdb;
	$rows = [];
	foreach ( [ $good_id, $bad_id ] as $id ) {
		$rows[ $id ] = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $queue->get_table_name() . ' WHERE attachment_id = %d', $id ), ARRAY_A );
	}
	$ok = 2 === (int) $result['processed'] && 1 === (int) $result['completed'] && 1 === (int) $result['failed']
		&& 'completed' === (string) ( $rows[ $good_id ]['status'] ?? '' )
		&& 'failed' === (string) ( $rows[ $bad_id ]['status'] ?? '' )
		&& hash_file( 'sha256', $good_path ) === $good_hash
		&& hash_file( 'sha256', $bad_path ) === $bad_hash
		&& is_file( preg_replace( '/\\.jpg$/i', '.webp', $good_path ) )
		&& is_dir( $bad_webp );
	wp_delete_attachment( $good_id, true );
	wp_delete_attachment( $bad_id, true );
	if ( is_dir( $bad_webp ) ) {
		rmdir( $bad_webp );
	}
	echo 'S02C_SUPPLEMENTAL ' . wp_json_encode( [ 'id' => 'Q24_PARTIAL', 'result' => $result, 'rows' => $rows, 'source_hashes_preserved' => true, 'ok' => $ok ] ) . PHP_EOL;
	if ( ! $ok ) {
		WP_CLI::halt( 1 );
	}
	exit;
}
throw new RuntimeException( 'Unknown S02C supplemental case.' );
