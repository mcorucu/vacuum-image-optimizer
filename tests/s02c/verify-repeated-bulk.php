<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$ids = array_map( 'absint', array_filter( explode( ',', (string) getenv( 'S02C_HTTP_ATTACHMENT_IDS' ) ) ) );
$hashes = explode( ',', (string) getenv( 'S02C_HTTP_SOURCE_HASHES' ) );
if ( count( $ids ) !== count( $hashes ) || 3 !== count( $ids ) ) { throw new RuntimeException( 'Repeated bulk fixture inputs are invalid.' ); }
$table = $wpdb->prefix . 'vacimg_queue';
$rows = [];
$ok = true;
foreach ( $ids as $index => $id ) {
	$matches = $wpdb->get_results( $wpdb->prepare( "SELECT status FROM {$table} WHERE attachment_id = %d", $id ), ARRAY_A );
	$source = get_attached_file( $id );
	$webp = is_string( $source ) ? preg_replace( '/\\.jpg$/i', '.webp', $source ) : '';
	$valid = 1 === count( $matches ) && 'completed' === (string) ( $matches[0]['status'] ?? '' )
		&& is_string( $source ) && hash_file( 'sha256', $source ) === $hashes[ $index ]
		&& is_string( $webp ) && is_file( $webp ) && 'image/webp' === wp_get_image_mime( $webp );
	$rows[ $id ] = [ 'queue_rows' => count( $matches ), 'status' => $matches[0]['status'] ?? null, 'source_preserved' => is_string( $source ) && hash_file( 'sha256', $source ) === $hashes[ $index ], 'webp_valid' => is_string( $webp ) && is_file( $webp ) && 'image/webp' === wp_get_image_mime( $webp ), 'ok' => $valid ];
	$ok = $ok && $valid;
}
$duplicates = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT attachment_id FROM {$table} GROUP BY attachment_id HAVING COUNT(*) > 1) d" );
$stats = ( new \VacuumImageOptimizer\Queue\QueueManager() )->get_statistics();
$ok = $ok && 0 === $duplicates && 3 === (int) $stats['completed'] && 0 === (int) $stats['pending'] && 0 === (int) $stats['processing'] && 0 === (int) $stats['failed'];
echo 'S02C_REPEATED_BULK_VERIFY ' . wp_json_encode( [ 'rows' => $rows, 'duplicate_attachment_groups' => $duplicates, 'stats' => $stats, 'ok' => $ok ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
