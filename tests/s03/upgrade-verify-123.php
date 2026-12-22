<?php
/**
 * Verify 1.2.3 state after activating the S03 candidate.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'A WP-CLI multisite runtime is required.' );
}
$state = get_option( 'vio_s03_upgrade_state', [] );
if ( ! is_array( $state ) || empty( $state['token'] ) ) {
	throw new RuntimeException( 'The synthetic 1.2.3 state record is missing.' );
}
global $wpdb;
$attachment_id = absint( $state['attachment_id'] );
$queue_table = $wpdb->prefix . 'vacimg_queue';
$stats_table = $wpdb->prefix . 'vacimg_stats';
$backups_table = $wpdb->prefix . 'vacimg_backups';
$settings = get_option( 'vacimg_settings', [] );
$queue = $wpdb->get_row( $wpdb->prepare( "SELECT status, attempts FROM {$queue_table} WHERE attachment_id = %d", $attachment_id ) );
$stats_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$stats_table} WHERE attachment_id = %d AND size_name = %s", $attachment_id, 'full' ) );
$backup = $wpdb->get_row( $wpdb->prepare( "SELECT backup_path, original_path, file_hash FROM {$backups_table} WHERE attachment_id = %d AND size_name = %s", $attachment_id, 'full' ) );
$metadata = wp_get_attachment_metadata( $attachment_id );
$checks = [
	'candidate_version' => defined( 'VACIMG_VERSION' ) && '1.2.4' === VACIMG_VERSION,
	'db_version_upgraded' => '1.2.4' === (string) get_option( 'vacimg_db_version', '' ),
	'settings_preserved' => is_array( $settings ) && 67 === (int) ( $settings['quality'] ?? 0 ) && false === (bool) ( $settings['enable_webp'] ?? true ) && $state['token'] === (string) ( $settings['vio_s03_upgrade_marker'] ?? '' ),
	'attachment_metadata_preserved' => 'optimized' === get_post_meta( $attachment_id, '_vacimg_status', true ) && $state['token'] !== '',
	'original_hash_preserved' => is_file( $state['original_path'] ) && hash_file( 'sha256', $state['original_path'] ) === $state['original_hash'],
	'attachment_metadata_file_preserved' => is_array( $metadata ) && (string) ( $metadata['file'] ?? '' ) === (string) $state['metadata_file'],
	'backup_meta_reference_preserved' => (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ) === (string) $state['backup_path'],
	'backup_file_hash_preserved' => is_file( $state['backup_path'] ) && hash_file( 'sha256', $state['backup_path'] ) === $state['backup_hash'],
	'queue_preserved' => is_object( $queue ) && 'pending' === $queue->status && 1 === (int) $queue->attempts,
	'stats_preserved' => 1 === $stats_count,
	'backup_table_reference_preserved' => is_object( $backup ) && (string) $backup->backup_path === (string) $state['backup_path'] && (string) $backup->file_hash === (string) $state['backup_hash'],
	'cleanup_cron_scheduled' => (bool) wp_next_scheduled( 'vacimg_cleanup_backups' ),
];
$failed = array_keys( array_filter( $checks, static function ( $passed ) { return ! $passed; } ) );
if ( ! empty( $failed ) ) {
	throw new RuntimeException( 'Upgrade preservation checks failed: ' . implode( ', ', $failed ) );
}
echo wp_json_encode( [ 'status' => 'PASS', 'wordpress' => $GLOBALS['wp_version'], 'site_id' => get_current_blog_id(), 'old_release_version' => $state['old_version'], 'candidate_version' => VACIMG_VERSION, 'attachment_id' => $attachment_id, 'checks' => $checks ], JSON_PRETTY_PRINT ) . PHP_EOL;
