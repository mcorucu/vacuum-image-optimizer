<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) { require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php'; }
use VacuumImageOptimizer\Queue\QueueManager;
use VacuumImageOptimizer\Queue\QueueProcessor;
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$qid = (int) getenv( 'S02C_QUEUE_ID' );
$source = (string) getenv( 'S02C_SOURCE' );
$original_hash = (string) getenv( 'S02C_ORIGINAL_HASH' );
$q = new QueueManager();
$table = $q->get_table_name();
$wpdb->query( $wpdb->prepare( 'UPDATE ' . $table . ' SET started_at = DATE_SUB( %s, INTERVAL 3600 SECOND ) WHERE id = %d AND status = %s', current_time( 'mysql' ), $qid, 'processing' ) );
$recovered = $q->recover_stale_jobs( 900, 100 );
$q->start_queue();
$old_settings = get_option( 'vacimg_settings', false );
if ( '1' === getenv( 'S02C_DISABLE_RESPONSIVE' ) ) {
    $test_settings = is_array( $old_settings ) ? $old_settings : \VacuumImageOptimizer\Settings\CompressionSettings::get_defaults();
    $test_settings['generate_registered_derivatives'] = false;
    update_option( 'vacimg_settings', $test_settings, false );
}
$batch = ( new QueueProcessor( $q ) )->process_batch( 1 );
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $table . ' WHERE id = %d', $qid ) );
$webp = (string) get_post_meta( $id, '_vacimg_webp_path', true );
$backup = (string) get_post_meta( $id, '_vacimg_backup_path', true );
$backup_hash = (string) getenv( 'S02C_EXPECTED_BACKUP_HASH' );
$ok = 1 === $recovered && 'completed' === (string) $row->status && is_file( $source ) && hash_equals( $original_hash, hash_file( 'sha256', $source ) ) && is_file( $webp ) && 'image/webp' === wp_get_image_mime( $webp ) && is_file( $backup ) && ( '' === $backup_hash || hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ) );
if ( false === $old_settings ) { delete_option( 'vacimg_settings' ); } else { update_option( 'vacimg_settings', $old_settings, false ); }
echo 'S02C_RECOVERY ' . wp_json_encode( [ 'ok' => $ok, 'recovered' => $recovered, 'batch' => $batch, 'row' => $row, 'source_sha256' => hash_file( 'sha256', $source ), 'webp_mime' => wp_get_image_mime( $webp ), 'backup_exists' => is_file( $backup ), 'backup_sha256' => is_file( $backup ) ? hash_file( 'sha256', $backup ) : false ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
