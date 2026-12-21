<?php
/**
 * Delete one disposable multisite site with media, queue, and private-backup sentinels.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) { throw new RuntimeException( 'A WP-CLI multisite runtime is required.' ); }
$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupPathHelper;
$make_jpeg = static function ( int $seed ): string {
	$image = imagecreatetruecolor( 48, 32 );
	if ( false === $image ) { throw new RuntimeException( 'GD fixture allocation failed.' ); }
	imagefill( $image, 0, 0, imagecolorallocate( $image, 40 + ( $seed % 150 ), 80, 190 ) );
	ob_start(); imagejpeg( $image, null, 88 ); $bytes = (string) ob_get_clean(); imagedestroy( $image ); return $bytes;
};
$network = get_network();
if ( ! $network ) { throw new RuntimeException( 'Network context is missing.' ); }
$slug = 'vio-s03-delete-' . strtolower( wp_generate_password( 8, false, false ) );
$domain = SUBDOMAIN_INSTALL ? $slug . '.' . $network->domain : $network->domain;
$path = SUBDOMAIN_INSTALL ? $network->path : trailingslashit( $network->path ) . $slug . '/';
$target_id = wp_insert_site( [ 'domain' => $domain, 'path' => $path, 'network_id' => (int) $network->id, 'title' => 'VIO S03 Delete Sentinel', 'user_id' => get_current_user_id() ] );
if ( is_wp_error( $target_id ) ) { throw new RuntimeException( $target_id->get_error_message() ); }
$target_id = (int) $target_id;
$main_id = (int) get_main_site_id( (int) $network->id );
switch_to_blog( $main_id );
$main_upload = wp_upload_bits( 'vio-s03-survivor-' . $target_id . '.jpg', null, $make_jpeg( $target_id ) );
if ( ! empty( $main_upload['error'] ) ) { throw new RuntimeException( 'Survivor image fixture creation failed.' ); }
$main_attachment = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S03 survivor sentinel', 'post_status' => 'inherit' ], $main_upload['file'] );
$survivor_hash = hash_file( 'sha256', $main_upload['file'] );
global $wpdb;
$main_table = $wpdb->prefix . 'vacimg_queue';
$main_queue_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$main_table}" );
$main_settings_before = get_option( 'vacimg_settings', [] );
$main_cron_before = wp_next_scheduled( 'vacimg_cleanup_backups' );
restore_current_blog();
switch_to_blog( $target_id );
$target_upload = wp_upload_bits( 'vio-s03-deleted-site-' . $target_id . '.jpg', null, $make_jpeg( $target_id + 1 ) );
if ( ! empty( $target_upload['error'] ) ) { throw new RuntimeException( 'Deleted-site image fixture creation failed.' ); }
$attachment = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S03 deleted-site sentinel', 'post_status' => 'inherit' ], $target_upload['file'] );
if ( is_wp_error( $attachment ) ) { throw new RuntimeException( 'Deleted-site attachment registration failed.' ); }
$attachment = (int) $attachment;
$backup_manager = new BackupManager( new BackupPathHelper( '/vio-private', ABSPATH ) );
$backup_path = $backup_manager->create_backup_path( $attachment, $target_upload['file'] );
if ( '' === $backup_path || ! copy( $target_upload['file'], $backup_path ) ) { throw new RuntimeException( 'Deleted-site private backup fixture creation failed.' ); }
$backup_hash = hash_file( 'sha256', $backup_path );
update_post_meta( $attachment, '_vacimg_backup_path', $backup_path );
if ( ! ( new \VacuumImageOptimizer\Queue\QueueManager() )->add_attachment( $attachment ) ) { throw new RuntimeException( 'Deleted-site queue sentinel insert failed.' ); }
update_post_meta( $attachment, '_vacimg_status', 'optimized' );
$stats_table = $wpdb->prefix . 'vacimg_stats';
if ( false === $wpdb->insert( $stats_table, [ 'attachment_id' => $attachment, 'size_name' => 'full', 'original_size' => filesize( $target_upload['file'] ), 'optimized_size' => filesize( $target_upload['file'] ), 'profile' => 'balanced', 'engine' => 'gd' ] ) ) { throw new RuntimeException( 'Deleted-site stats sentinel insert failed.' ); }
$target_table_prefix = $wpdb->get_blog_prefix( $target_id );
$target_file = $target_upload['file'];
restore_current_blog();
require_once ABSPATH . 'wp-admin/includes/ms.php';
$delete_result = wpmu_delete_blog( $target_id, true );
if ( is_wp_error( $delete_result ) ) { throw new RuntimeException( 'Synthetic site deletion failed: ' . $delete_result->get_error_message() ); }
switch_to_blog( $main_id );
$main_queue_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$main_table}" );
$main_survivor = is_file( $main_upload['file'] ) ? hash_file( 'sha256', $main_upload['file'] ) : '';
$main_table_exists = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $main_table ) ) === 1;
$main_settings_after = get_option( 'vacimg_settings', [] );
$main_cron_after = wp_next_scheduled( 'vacimg_cleanup_backups' );
$restore_main = $main_table_exists && $main_queue_before === $main_queue_after && hash_equals( $survivor_hash, $main_survivor ) && $main_settings_before === $main_settings_after && $main_cron_before === $main_cron_after;
restore_current_blog();
$site_record = get_site( $target_id );
$target_tables_gone = true;
foreach ( [ 'vacimg_queue', 'vacimg_stats', 'vacimg_backups' ] as $suffix ) {
	$target_tables_gone = $target_tables_gone && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $target_table_prefix . $suffix ) );
}
$private_backup_retained = is_file( $backup_path ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup_path ) );
$target_upload_removed = ! is_file( $target_file );
$checks = [ 'network_site_removed' => null === $site_record || ( is_object( $site_record ) && 1 === (int) $site_record->deleted ), 'deleted_site_plugin_tables_removed' => $target_tables_gone, 'deleted_site_upload_removed_by_wordpress' => $target_upload_removed, 'deleted_site_private_backup_retained' => $private_backup_retained, 'survivor_site_state_and_media_unchanged' => $restore_main ];
$failed = array_keys( array_filter( $checks, static function ( $pass ) { return ! $pass; } ) );
if ( ! empty( $failed ) ) { throw new RuntimeException( 'Site deletion checks failed: ' . implode( ', ', $failed ) ); }
echo wp_json_encode( [ 'status' => 'PASS', 'wordpress' => $GLOBALS['wp_version'], 'site_id' => $target_id, 'attachment_id' => $attachment, 'backup_sha256' => $backup_hash, 'survivor_attachment_id' => (int) $main_attachment, 'checks' => $checks ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
