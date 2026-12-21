<?php
/**
 * Verify per-site uninstall data cleanup and preservation of files/other sites.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) { throw new RuntimeException( 'A WP-CLI multisite runtime is required.' ); }
$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupPathHelper;
use VacuumImageOptimizer\Core\Installer;
use VacuumImageOptimizer\Core\Uninstaller;
$network = get_network();
$slug = 'vio-s03-uninstall-' . strtolower( wp_generate_password( 8, false, false ) );
$domain = SUBDOMAIN_INSTALL ? $slug . '.' . $network->domain : $network->domain;
$path = SUBDOMAIN_INSTALL ? $network->path : trailingslashit( $network->path ) . $slug . '/';
$site_id = wp_insert_site( [ 'domain' => $domain, 'path' => $path, 'network_id' => (int) $network->id, 'title' => 'VIO S03 Uninstall Sentinel', 'user_id' => get_current_user_id() ] );
if ( is_wp_error( $site_id ) ) { throw new RuntimeException( $site_id->get_error_message() ); }
$site_id = (int) $site_id; $main_id = (int) get_main_site_id( (int) $network->id );
switch_to_blog( $main_id );
global $wpdb;
$main_table = $wpdb->prefix . 'vacimg_queue';
$main_queue_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$main_table}" );
$main_settings_before = get_option( 'vacimg_settings', [] );
$main_cron_before = wp_next_scheduled( 'vacimg_cleanup_backups' );
restore_current_blog();
switch_to_blog( $site_id );
$image = imagecreatetruecolor( 48, 32 );
if ( false === $image ) { throw new RuntimeException( 'GD fixture allocation failed.' ); }
imagefill( $image, 0, 0, imagecolorallocate( $image, 90, 120, 170 ) );
ob_start(); imagejpeg( $image, null, 90 ); $bytes = (string) ob_get_clean(); imagedestroy( $image );
$upload = wp_upload_bits( 'vio-s03-uninstall-' . $site_id . '.jpg', null, $bytes );
if ( ! empty( $upload['error'] ) ) { throw new RuntimeException( 'Uninstall upload fixture creation failed.' ); }
$attachment = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S03 uninstall sentinel', 'post_status' => 'inherit' ], $upload['file'] );
if ( is_wp_error( $attachment ) ) { throw new RuntimeException( 'Uninstall attachment registration failed.' ); }
$attachment = (int) $attachment;
$manager = new BackupManager( new BackupPathHelper( '/vio-private', ABSPATH ) );
$backup_path = $manager->create_backup_path( $attachment, $upload['file'] );
if ( '' === $backup_path || ! copy( $upload['file'], $backup_path ) ) { throw new RuntimeException( 'Uninstall backup sentinel creation failed.' ); }
$source_hash = hash_file( 'sha256', $upload['file'] ); $backup_hash = hash_file( 'sha256', $backup_path );
update_option( 'vacimg_settings', [ 'vio_s03_uninstall_marker' => 'synthetic-site-' . $site_id ] );
update_post_meta( $attachment, '_vacimg_status', 'optimized' );
update_post_meta( $attachment, '_vacimg_backup_path', $backup_path );
update_post_meta( $attachment, '_vacimg_backup_source_hash', $source_hash );
$queue_table = $wpdb->prefix . 'vacimg_queue'; $stats_table = $wpdb->prefix . 'vacimg_stats'; $backups_table = $wpdb->prefix . 'vacimg_backups';
$wpdb->insert( $queue_table, [ 'attachment_id' => $attachment, 'status' => 'pending', 'attempts' => 1 ] );
$wpdb->insert( $stats_table, [ 'attachment_id' => $attachment, 'size_name' => 'full', 'original_size' => filesize( $upload['file'] ), 'optimized_size' => filesize( $upload['file'] ) - 1 ] );
$wpdb->insert( $backups_table, [ 'attachment_id' => $attachment, 'size_name' => 'full', 'backup_path' => $backup_path, 'original_path' => $upload['file'], 'file_hash' => $backup_hash ] );
if ( ! wp_next_scheduled( 'vacimg_cleanup_backups' ) ) { wp_schedule_event( time() + 3600, 'daily', 'vacimg_cleanup_backups' ); }
Uninstaller::deactivate( false );
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { define( 'WP_UNINSTALL_PLUGIN', true ); }
require dirname( VACIMG_PLUGIN_FILE ) . '/uninstall.php';
$tables_gone = true;
foreach ( [ $queue_table, $stats_table, $backups_table ] as $table ) { $tables_gone = $tables_gone && 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $table ) ); }
$own_option_removed = false === get_option( 'vacimg_settings', false );
$own_meta_removed = ! metadata_exists( 'post', $attachment, '_vacimg_status' ) && ! metadata_exists( 'post', $attachment, '_vacimg_backup_path' );
$files_preserved = is_file( $upload['file'] ) && hash_equals( $source_hash, hash_file( 'sha256', $upload['file'] ) ) && is_file( $backup_path ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup_path ) );
$cron_removed = ! wp_next_scheduled( 'vacimg_cleanup_backups' );
restore_current_blog();
switch_to_blog( $main_id );
$main_queue_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$main_table}" );
$main_unchanged = $main_queue_before === $main_queue_after && $main_settings_before === get_option( 'vacimg_settings', [] ) && $main_cron_before === wp_next_scheduled( 'vacimg_cleanup_backups' );
restore_current_blog();
switch_to_blog( $site_id );
Installer::maybe_upgrade();
$reinitialized = (bool) get_option( 'vacimg_queue_table_ready', false ) && (bool) wp_next_scheduled( 'vacimg_cleanup_backups' );
restore_current_blog();
require_once ABSPATH . 'wp-admin/includes/ms.php';
wpmu_delete_blog( $site_id, true );
$checks = [ 'target_plugin_tables_removed_by_uninstall' => $tables_gone, 'target_settings_and_meta_removed' => $own_option_removed && $own_meta_removed, 'target_original_and_private_backup_preserved' => $files_preserved, 'target_cleanup_cron_cleared' => $cron_removed, 'other_site_state_unchanged' => $main_unchanged, 'network_activation_can_reinitialize_site' => $reinitialized, 'disposable_site_removed_after_test' => null === get_site( $site_id ) ];
$failed = array_keys( array_filter( $checks, static function ( $pass ) { return ! $pass; } ) );
if ( ! empty( $failed ) ) { throw new RuntimeException( 'Uninstall checks failed: ' . implode( ', ', $failed ) ); }
echo wp_json_encode( [ 'status' => 'PASS', 'wordpress' => $GLOBALS['wp_version'], 'site_id' => $site_id, 'attachment_id' => $attachment, 'source_sha256' => $source_hash, 'backup_sha256' => $backup_hash, 'checks' => $checks ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
