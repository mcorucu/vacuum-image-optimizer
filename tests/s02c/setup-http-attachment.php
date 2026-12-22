<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'WP-CLI required.' );
}
$uploads = wp_upload_dir();
$dir = trailingslashit( $uploads['basedir'] ) . 'vio-s02c-http';
wp_mkdir_p( $dir );
$path = trailingslashit( $dir ) . 'http-' . wp_generate_password( 12, false, false ) . '.jpg';
$image = imagecreatetruecolor( 640, 420 );
imagefill( $image, 0, 0, imagecolorallocate( $image, 90, 135, 200 ) );
if ( ! imagejpeg( $image, $path, 90 ) ) {
	imagedestroy( $image );
	throw new RuntimeException( 'HTTP enqueue fixture could not be written.' );
}
imagedestroy( $image );
$relative = ltrim( substr( wp_normalize_path( $path ), strlen( trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) ) ), '/' );
$id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S02C HTTP enqueue fixture', 'post_status' => 'inherit' ], $path, 0, true, false );
if ( is_wp_error( $id ) ) {
	throw new RuntimeException( $id->get_error_message() );
}
update_attached_file( (int) $id, $path );
wp_update_attachment_metadata( (int) $id, [ 'width' => 640, 'height' => 420, 'file' => $relative, 'sizes' => [] ] );
echo 'S02C_HTTP_FIXTURE ' . wp_json_encode( [ 'attachment_id' => (int) $id, 'source' => $path, 'sha256' => hash_file( 'sha256', $path ) ] ) . PHP_EOL;
