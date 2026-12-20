<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'WP-CLI required.' );
}
global $wpdb;
$id = absint( getenv( 'S02C_HTTP_ATTACHMENT_ID' ) );
$table = $wpdb->prefix . 'vacimg_queue';
$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, status FROM {$table} WHERE attachment_id = %d", $id ), ARRAY_A );
$duplicates = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT attachment_id FROM {$table} GROUP BY attachment_id HAVING COUNT(*) > 1) d" );
$ok = 1 === count( $rows ) && 0 === $duplicates;
echo 'S02C_HTTP_VERIFY ' . wp_json_encode( [ 'attachment_id' => $id, 'rows' => $rows, 'duplicate_attachments' => $duplicates, 'ok' => $ok ] ) . PHP_EOL;
if ( ! $ok ) {
	WP_CLI::halt( 1 );
}
