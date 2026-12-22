<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$qid = (int) getenv( 'S02C_QUEUE_ID' );
$case = (string) getenv( 'S02C_CASE' );
$expected_hash = (string) getenv( 'S02C_EXPECTED_HASH' );
$source = (string) getenv( 'S02C_SOURCE' );
$webp_path = pathinfo( $source, PATHINFO_DIRNAME ) . '/' . pathinfo( $source, PATHINFO_FILENAME ) . '.webp';
$backup = (string) get_post_meta( $id, '_vacimg_backup_path', true );
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $wpdb->prefix . 'vacimg_queue WHERE id = %d', $qid ) );
$source_ok = is_file( $source ) && hash_equals( $expected_hash, hash_file( 'sha256', $source ) );
$backup_ok = is_file( $backup ) && hash_equals( $expected_hash, hash_file( 'sha256', $backup ) );
$mime = is_file( $webp_path ) ? wp_get_image_mime( $webp_path ) : false;
$meta = (string) get_post_meta( $id, '_vacimg_webp_path', true );
$ok = $source_ok && $backup_ok && 'processing' === (string) $row->status;
if ( 'Q04' === $case ) { $ok = $ok && is_file( $webp_path ) && false === $mime; }
if ( 'Q05' === $case ) { $ok = $ok && is_file( $webp_path ) && 'image/webp' === $mime && '' === $meta; }
echo 'S02C_INTERRUPT_BOUNDARY ' . wp_json_encode( [ 'case' => $case, 'queue' => $row, 'source_preserved' => $source_ok, 'backup_preserved' => $backup_ok, 'webp_size' => is_file( $webp_path ) ? filesize( $webp_path ) : false, 'webp_mime' => $mime, 'webp_meta' => $meta, 'ok' => $ok ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
