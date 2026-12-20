<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$expected = (string) getenv( 'S02C_ORIGINAL_HASH' );
$backup = (string) getenv( 'S02C_BACKUP_PATH' );
$source = (string) get_attached_file( $id );
$table = $wpdb->prefix . 'vacimg_queue';
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM ' . $table . ' WHERE attachment_id = %d ORDER BY id DESC LIMIT 1', $id ) );
$actual = is_file( $source ) ? hash_file( 'sha256', $source ) : false;
$backup_hash = is_file( $backup ) ? hash_file( 'sha256', $backup ) : false;
$webp = (string) get_post_meta( $id, '_vacimg_webp_path', true );
$ok = is_string( $actual ) && hash_equals( $expected, $actual ) && is_string( $backup_hash ) && hash_equals( $expected, $backup_hash ) && ( '' === $webp || ! file_exists( $webp ) ) && 'pending' === (string) get_post_meta( $id, '_vacimg_status', true ) && $row && 'completed' === (string) $row->status;
echo 'S02C_RESTORE_VERIFY ' . wp_json_encode( [ 'ok' => $ok, 'source_sha256' => $actual, 'backup_sha256' => $backup_hash, 'webp_exists' => '' !== $webp && file_exists( $webp ), 'status' => get_post_meta( $id, '_vacimg_status', true ), 'queue_status' => $row->status ?? null ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
