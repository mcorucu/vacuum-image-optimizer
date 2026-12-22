<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$ids = array_map( 'absint', explode( ',', (string) getenv( 'S02C_ATTACHMENT_IDS' ) ) );
$hashes = explode( ',', (string) getenv( 'S02C_SOURCE_HASHES' ) );
$checks = [];
foreach ( $ids as $index => $id ) {
    $source = get_attached_file( $id );
    $backup = (string) get_post_meta( $id, '_vacimg_backup_path', true );
    $webp = (string) get_post_meta( $id, '_vacimg_webp_path', true );
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $wpdb->prefix . 'vacimg_queue WHERE attachment_id = %d ORDER BY id DESC LIMIT 1', $id ) );
    $ok = is_string( $source ) && is_file( $source ) && hash_equals( $hashes[ $index ], hash_file( 'sha256', $source ) ) && is_file( $backup ) && hash_equals( $hashes[ $index ], hash_file( 'sha256', $backup ) ) && is_file( $webp ) && 'image/webp' === wp_get_image_mime( $webp ) && 'completed' === (string) $row->status && 0 === (int) $row->attempts;
    $checks[] = [ 'id' => $id, 'queue' => $row, 'source_and_backup_preserved' => is_file( $source ) && is_file( $backup ) && hash_equals( $hashes[ $index ], hash_file( 'sha256', $source ) ) && hash_equals( $hashes[ $index ], hash_file( 'sha256', $backup ) ), 'webp_mime' => is_file( $webp ) ? wp_get_image_mime( $webp ) : false, 'ok' => $ok ];
}
$ok = 2 === count( $checks ) && empty( array_filter( $checks, static fn( $c ) => ! $c['ok'] ) );
echo 'S02C_BULK_VERIFY ' . wp_json_encode( [ 'checks' => $checks, 'ok' => $ok ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
