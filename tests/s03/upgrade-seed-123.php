<?php
/**
 * Seed synthetic 1.2.3 state before candidate activation.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'A WP-CLI multisite runtime is required.' );
}
$image = imagecreatetruecolor( 100, 80 );
if ( false === $image ) {
	throw new RuntimeException( 'GD could not allocate the upgrade fixture.' );
}
imagefill( $image, 0, 0, imagecolorallocate( $image, 55, 120, 185 ) );
ob_start();
imagejpeg( $image, null, 92 );
$bytes = (string) ob_get_clean();
imagedestroy( $image );
$upload = wp_upload_bits( 'vio-s03-upgrade-' . wp_generate_password( 8, false, false ) . '.jpg', null, $bytes );
if ( ! empty( $upload['error'] ) ) {
	throw new RuntimeException( 'Synthetic upgrade media upload failed.' );
}
$attachment_id = wp_insert_attachment(
	[
		'post_mime_type' => 'image/jpeg',
		'post_title' => 'VIO S03 1.2.3 upgrade fixture',
		'post_status' => 'inherit',
	],
	$upload['file'],
	0,
	true
);
if ( is_wp_error( $attachment_id ) ) {
	throw new RuntimeException( 'Synthetic attachment registration failed: ' . $attachment_id->get_error_message() );
}
$attachment_id = absint( $attachment_id );
require_once ABSPATH . 'wp-admin/includes/image.php';
$metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
if ( ! is_array( $metadata ) || empty( $metadata['file'] ) ) {
	throw new RuntimeException( 'WordPress image metadata generation failed.' );
}
wp_update_attachment_metadata( $attachment_id, $metadata );
$original_hash = hash_file( 'sha256', $upload['file'] );
$backup_path = '/vio-private/vio-s03-upgrade-' . get_current_blog_id() . '-' . $attachment_id . '.jpg';
if ( ! copy( $upload['file'], $backup_path ) ) {
	throw new RuntimeException( 'Synthetic private backup file could not be created.' );
}
$backup_hash = hash_file( 'sha256', $backup_path );
$token = wp_generate_password( 20, false, false );
$settings = get_option( 'vacimg_settings', [] );
$settings['quality'] = 67;
$settings['enable_webp'] = false;
$settings['vio_s03_upgrade_marker'] = $token;
update_option( 'vacimg_settings', $settings );
update_post_meta( $attachment_id, '_vacimg_status', 'optimized' );
update_post_meta( $attachment_id, '_vacimg_backup_path', $backup_path );
update_post_meta( $attachment_id, '_vacimg_backup_source_hash', $original_hash );
update_post_meta( $attachment_id, '_vacimg_delivery_state', 'ready' );
update_post_meta( $attachment_id, '_vacimg_webp_path', trailingslashit( dirname( $upload['file'] ) ) . pathinfo( $upload['file'], PATHINFO_FILENAME ) . '.webp' );
global $wpdb;
$queue_table = $wpdb->prefix . 'vacimg_queue';
$stats_table = $wpdb->prefix . 'vacimg_stats';
$backups_table = $wpdb->prefix . 'vacimg_backups';
$wpdb->insert(
	$queue_table,
	[
		'attachment_id' => $attachment_id,
		'status' => 'pending',
		'created_at' => current_time( 'mysql' ),
		'started_at' => null,
		'completed_at' => null,
		'attempts' => 1,
		'error_message' => null,
	],
	[ '%d', '%s', '%s', '%s', '%s', '%d', '%s' ]
);
if ( false === $wpdb->insert_id ) {
	throw new RuntimeException( 'Synthetic pending queue row insert failed.' );
}
$wpdb->insert(
	$stats_table,
	[
		'attachment_id' => $attachment_id,
		'size_name' => 'full',
		'original_size' => filesize( $upload['file'] ),
		'optimized_size' => max( 1, filesize( $upload['file'] ) - 1 ),
		'webp_size' => null,
		'avif_size' => null,
		'compression_ratio' => 0.01,
		'profile' => 'balanced',
		'engine' => 'gd',
	],
	[ '%d', '%s', '%d', '%d', '%d', '%d', '%.2f', '%s', '%s' ]
);
if ( false === $wpdb->insert_id ) {
	throw new RuntimeException( 'Synthetic stats row insert failed.' );
}
$wpdb->insert(
	$backups_table,
	[
		'attachment_id' => $attachment_id,
		'size_name' => 'full',
		'backup_path' => $backup_path,
		'original_path' => $upload['file'],
		'file_hash' => $backup_hash,
		'created_at' => current_time( 'mysql' ),
		'expires_at' => null,
	],
	[ '%d', '%s', '%s', '%s', '%s', '%s', '%s' ]
);
if ( false === $wpdb->insert_id ) {
	throw new RuntimeException( 'Synthetic backup reference insert failed.' );
}
$state = [
	'token' => $token,
	'attachment_id' => $attachment_id,
	'original_path' => $upload['file'],
	'original_hash' => $original_hash,
	'backup_path' => $backup_path,
	'backup_hash' => $backup_hash,
	'metadata_file' => $metadata['file'],
	'old_version' => defined( 'VACIMG_VERSION' ) ? VACIMG_VERSION : '',
];
update_option( 'vio_s03_upgrade_state', $state, false );
echo wp_json_encode( [ 'status' => 'SEEDED', 'wordpress' => $GLOBALS['wp_version'], 'site_id' => get_current_blog_id(), 'plugin_version' => $state['old_version'], 'attachment_id' => $attachment_id, 'original_sha256' => $original_hash, 'private_backup_sha256' => $backup_hash, 'pending_queue' => true, 'stats_row' => true, 'backup_reference' => true ], JSON_PRETTY_PRINT ) . PHP_EOL;
