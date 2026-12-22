<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S02C restore limit fixture', 'post_status' => 'inherit' ], false, 0, true, false );
if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
$uploads = wp_upload_dir();
$dir = trailingslashit( $uploads['basedir'] ) . 'vio-s02c-limit';
wp_mkdir_p( $dir );
$source = trailingslashit( $dir ) . 'limit-' . wp_generate_password( 12, false, false ) . '.jpg';
$image = imagecreatetruecolor( 1800, 1200 );
imagefill( $image, 0, 0, imagecolorallocate( $image, 40, 80, 140 ) );
for ( $x = 0; $x < 1800; $x += 5 ) { imageline( $image, $x, 0, 1799 - $x, 1199, imagecolorallocate( $image, $x % 255, ( $x * 3 ) % 255, ( $x * 7 ) % 255 ) ); }
if ( ! imagejpeg( $image, $source, 94 ) ) { throw new RuntimeException( 'Source fixture write failed.' ); }
imagedestroy( $image );
wp_update_attachment_metadata( (int) $id, [ 'width' => 1800, 'height' => 1200, 'file' => 'vio-s02c-limit/' . basename( $source ), 'sizes' => [] ] );
update_attached_file( (int) $id, $source );
$manager = new \VacuumImageOptimizer\Backup\BackupManager();
$backup = $manager->create_backup_path( (int) $id, $source );
if ( '' === $backup || ! copy( $source, $backup ) ) { throw new RuntimeException( 'Backup fixture creation failed.' ); }
$pad_bytes = (int) getenv( 'S02C_PAD_BACKUP_BYTES' );
if ( $pad_bytes > 0 ) { $backup_handle = fopen( $backup, 'c' ); if ( false === $backup_handle || ! ftruncate( $backup_handle, $pad_bytes ) ) { throw new RuntimeException( 'Could not enlarge synthetic backup for the interruption test.' ); } fclose( $backup_handle ); }
$backup_hash = hash_file( 'sha256', $backup );
update_post_meta( (int) $id, '_vacimg_backup_path', $backup );
update_post_meta( (int) $id, '_vacimg_backup_source_hash', $backup_hash );
$replacement = $source . '.replacement';
$other = imagecreatetruecolor( 900, 640 );
imagefill( $other, 0, 0, imagecolorallocate( $other, 180, 40, 90 ) );
imagejpeg( $other, $replacement, 72 );
imagedestroy( $other );
if ( ! copy( $replacement, $source ) ) { throw new RuntimeException( 'Changed source fixture write failed.' ); }
wp_delete_file( $replacement );
echo 'S02C_LIMIT_FIXTURE ' . wp_json_encode( [ 'id' => (int) $id, 'source' => $source, 'source_hash' => hash_file( 'sha256', $source ), 'source_size' => filesize( $source ), 'backup' => $backup, 'backup_hash' => $backup_hash, 'backup_size' => filesize( $backup ) ] ) . PHP_EOL;
