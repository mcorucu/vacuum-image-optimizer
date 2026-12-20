<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) { require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php'; }
global $wpdb;
\VacuumImageOptimizer\Plugin::instance();
$q = new \VacuumImageOptimizer\Queue\QueueManager();
$q->start_queue();
$uploads = wp_upload_dir();
$dir = trailingslashit( $uploads['basedir'] ) . 'vio-s02c-repeated-bulk';
wp_mkdir_p( $dir );
$fixtures = [];
for ( $i = 1; $i <= 3; $i++ ) {
	$path = trailingslashit( $dir ) . 'bulk-' . $i . '-' . wp_generate_password( 10, false, false ) . '.jpg';
	$image = imagecreatetruecolor( 1280, 720 );
	imagefill( $image, 0, 0, imagecolorallocate( $image, 40 * $i, 90, 160 ) );
	for ( $x = 0; $x < 1280; $x += 8 ) {
		imageline( $image, $x, 0, 1279 - $x, 719, imagecolorallocate( $image, $x % 255, ( $x * 3 ) % 255, ( $x * 5 ) % 255 ) );
	}
	if ( ! imagejpeg( $image, $path, 90 ) ) { imagedestroy( $image ); throw new RuntimeException( 'Repeated bulk source could not be written.' ); }
	imagedestroy( $image );
	$relative = ltrim( substr( wp_normalize_path( $path ), strlen( trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) ) ), '/' );
	$id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S02C repeated bulk ' . $i, 'post_status' => 'inherit' ], $path, 0, true, false );
	if ( is_wp_error( $id ) || ! $q->add_attachment( (int) $id, true ) ) { throw new RuntimeException( 'Repeated bulk fixture enqueue failed.' ); }
	update_attached_file( (int) $id, $path );
	wp_update_attachment_metadata( (int) $id, [ 'width' => 1280, 'height' => 720, 'file' => $relative, 'sizes' => [] ] );
	$fixtures[] = [ 'id' => (int) $id, 'source_sha256' => hash_file( 'sha256', $path ) ];
}
echo 'S02C_REPEATED_BULK_SETUP ' . wp_json_encode( [ 'fixtures' => $fixtures, 'state' => $q->get_queue_state() ] ) . PHP_EOL;
