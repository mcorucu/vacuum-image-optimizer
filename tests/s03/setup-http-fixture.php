<?php
if ( ! defined( 'ABSPATH' ) ) {
    $_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
    $_SERVER['HTTP_HOST'] = getenv( 'VIO_S03_HTTP_HOST' ) ?: 'vio-s03-wp72-mdb.test';
    require_once '/var/www/html/wp-load.php';
}
if ( ! is_multisite() ) { throw new RuntimeException( 'A WordPress multisite runtime is required.' ); }
use VacuumImageOptimizer\Backup\BackupManager;
$image = imagecreatetruecolor( 48, 32 );
if ( false === $image ) { throw new RuntimeException( 'GD fixture allocation failed.' ); }
imagefill( $image, 0, 0, imagecolorallocate( $image, 47, 131, 201 ) );
ob_start(); imagejpeg( $image, null, 90 ); $bytes = (string) ob_get_clean(); imagedestroy( $image );
$upload = wp_upload_bits( 'vio-s03-http-auth-' . wp_generate_password( 8, false, false ) . '.jpg', null, $bytes );
if ( ! empty( $upload['error'] ) ) { throw new RuntimeException( 'Synthetic upload failed.' ); }
$id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S01 synthetic S03 HTTP authorization', 'post_status' => 'inherit' ], $upload['file'], 0, true );
if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
$id = absint( $id );
if ( empty( $_SERVER['DOCUMENT_ROOT'] ) ) { $_SERVER['DOCUMENT_ROOT'] = ABSPATH; }
$manager = new BackupManager(); $backup = $manager->create_backup_path( $id, $upload['file'] );
if ( '' === $backup || ! copy( $upload['file'], $backup ) ) { throw new RuntimeException( 'Private backup fixture creation failed.' ); }
update_post_meta( $id, '_vacimg_backup_path', $backup ); update_post_meta( $id, '_vacimg_backup_source_hash', hash_file( 'sha256', $upload['file'] ) );
echo wp_json_encode( [ 'status' => 'PASS', 'attachment_id' => $id, 'source_sha256' => hash_file( 'sha256', $upload['file'] ), 'private_backup_sha256' => hash_file( 'sha256', $backup ) ], JSON_PRETTY_PRINT ) . PHP_EOL;
