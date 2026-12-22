<?php
/**
 * Deterministic queue insert failure regression.
 * Run only against disposable S03 multisite databases.
 */
use VacuumImageOptimizer\Queue\QueueManager;
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'A WP-CLI multisite runtime is required.' );
}
$image = imagecreatetruecolor( 40, 30 );
if ( false === $image ) {
	throw new RuntimeException( 'GD could not allocate a synthetic fixture.' );
}
imagefill( $image, 0, 0, imagecolorallocate( $image, 12, 120, 210 ) );
ob_start();
imagejpeg( $image, null, 90 );
$bytes = (string) ob_get_clean();
imagedestroy( $image );
$upload = wp_upload_bits( 'vio-s03-db-failure-' . wp_generate_password( 8, false, false ) . '.jpg', null, $bytes );
if ( ! empty( $upload['error'] ) ) {
	throw new RuntimeException( 'Synthetic upload failed.' );
}
$attachment_id = wp_insert_attachment(
	[
		'post_mime_type' => 'image/jpeg',
		'post_title'     => 'VIO S03 deterministic queue failure fixture',
		'post_status'    => 'inherit',
	],
	$upload['file'],
	0,
	true
);
if ( is_wp_error( $attachment_id ) || 0 === absint( $attachment_id ) ) {
	throw new RuntimeException( 'Synthetic attachment registration failed.' );
}
$attachment_id = absint( $attachment_id );
$before_hash = hash_file( 'sha256', $upload['file'] );
global $wpdb;
$table = $wpdb->prefix . 'vacimg_queue';
$injected = false;
$failure_filter = static function ( string $query ) use ( &$injected, $table ): string {
	if ( 1 === preg_match( '/^\s*INSERT\s+INTO\s+/i', $query ) && false !== stripos( $query, $table ) ) {
		$injected = true;
		return 'INSERT INTO vio_s03_intentional_missing_table (attachment_id) VALUES (1)';
	}
	return $query;
};
add_filter( 'query', $failure_filter, PHP_INT_MAX );
$result = ( new QueueManager() )->add_attachment( $attachment_id );
remove_filter( 'query', $failure_filter, PHP_INT_MAX );
$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d", $attachment_id ) );
$after_hash = hash_file( 'sha256', $upload['file'] );
if ( ! $injected || $result || 0 !== $count || $before_hash !== $after_hash ) {
	throw new RuntimeException( 'Injected queue failure was not handled without false state or source mutation.' );
}
if ( '' !== (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ) ) {
	throw new RuntimeException( 'A queue insertion failure unexpectedly changed backup metadata.' );
}
echo wp_json_encode(
	[
		'status' => 'PASS',
		'wordpress' => $GLOBALS['wp_version'],
		'site_id' => get_current_blog_id(),
		'attachment_id' => $attachment_id,
		'database_error_injected' => $injected,
		'queue_result' => false,
		'queue_rows_after_failure' => $count,
		'source_sha256_unchanged' => true,
		'backup_metadata_unchanged' => true,
	],
	JSON_PRETTY_PRINT
) . PHP_EOL;
