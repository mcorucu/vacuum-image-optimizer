<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) { require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php'; }
\VacuumImageOptimizer\Plugin::instance();
use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Queue\QueueManager;
$uploads = wp_upload_dir();
$dir = trailingslashit( $uploads['basedir'] ) . 'vio-s02c-workers';
wp_mkdir_p( $dir );
$source = trailingslashit( $dir ) . 'worker-' . wp_generate_password( 14, false, false ) . '.jpg';
$width = max( 1800, (int) ( getenv( 'S02C_FIXTURE_WIDTH' ) ?: 1800 ) );
$height = max( 1200, (int) ( getenv( 'S02C_FIXTURE_HEIGHT' ) ?: 1200 ) );
$image = imagecreatetruecolor( $width, $height );
imagefill( $image, 0, 0, imagecolorallocate( $image, 45, 110, 180 ) );
for ( $x = 0; $x < $width; $x += 11 ) { imageline( $image, $x, 0, $width - 1 - $x, $height - 1, imagecolorallocate( $image, $x % 255, ( $x * 3 ) % 255, ( $x * 7 ) % 255 ) ); }
if ( ! imagejpeg( $image, $source, 91 ) ) { throw new RuntimeException( 'JPEG fixture write failed.' ); }
imagedestroy( $image );
$id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S02C worker fixture', 'post_status' => 'inherit' ], $source, 0, true, false );
if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
update_attached_file( (int) $id, $source );
update_post_meta( (int) $id, '_wp_attachment_metadata', [ 'width' => $width, 'height' => $height, 'file' => 'vio-s02c-workers/' . basename( $source ), 'sizes' => [] ] );
$original_hash = hash_file( 'sha256', $source );
$backup = '';
$backup_hash = '';
if ( in_array( getenv( 'S02C_SETUP_MODE' ), [ 'restore', 'restore-unchanged' ], true ) ) {
    $manager = new BackupManager();
    $backup = $manager->create_backup_path( (int) $id, $source );
    if ( '' === $backup || ! copy( $source, $backup ) ) { throw new RuntimeException( 'Worker backup fixture failed.' ); }
    $backup_hash = hash_file( 'sha256', $backup );
    update_post_meta( (int) $id, '_vacimg_backup_path', $backup );
    update_post_meta( (int) $id, '_vacimg_backup_source_hash', $backup_hash );
    if ( 'restore' === getenv( 'S02C_SETUP_MODE' ) ) {
        $replacement = $source . '.replacement';
        $other = imagecreatetruecolor( $width, $height );
        imagefill( $other, 0, 0, imagecolorallocate( $other, 190, 30, 80 ) );
        imagejpeg( $other, $replacement, 78 );
        imagedestroy( $other );
        copy( $replacement, $source );
        unlink( $replacement );
    }
}
$q = new QueueManager();
if ( ! $q->add_attachment( (int) $id, true ) ) { throw new RuntimeException( 'Worker fixture enqueue failed.' ); }
$queue_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . $q->get_table_name() . ' WHERE attachment_id = %d ORDER BY id DESC LIMIT 1', (int) $id ) );
echo 'S02C_FIXTURE ' . wp_json_encode( [ 'attachment_id' => (int) $id, 'queue_id' => $queue_id, 'source' => $source, 'original_hash' => $original_hash, 'backup' => $backup, 'backup_hash' => $backup_hash ] ) . PHP_EOL;
