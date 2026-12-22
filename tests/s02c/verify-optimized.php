<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$original = (string) getenv( 'S02C_ORIGINAL_HASH' );
$backup = (string) getenv( 'S02C_BACKUP_PATH' );
$webp = (string) get_post_meta( $id, '_vacimg_webp_path', true );
$source = (string) get_attached_file( $id );
$backup_hash = is_file( $backup ) ? hash_file( 'sha256', $backup ) : false;
$source_hash = is_file( $source ) ? hash_file( 'sha256', $source ) : false;
$ok = is_file( $webp ) && 'image/webp' === wp_get_image_mime( $webp ) && is_string( $backup_hash ) && hash_equals( $original, $backup_hash ) && is_string( $source_hash ) && hash_equals( $original, $source_hash ) && 'optimized' === (string) get_post_meta( $id, '_vacimg_status', true );
echo 'S02C_OPTIMIZE_VERIFY ' . wp_json_encode( [ 'ok' => $ok, 'webp_mime' => wp_get_image_mime( $webp ), 'source_sha256' => $source_hash, 'backup_sha256' => $backup_hash, 'status' => get_post_meta( $id, '_vacimg_status', true ) ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
