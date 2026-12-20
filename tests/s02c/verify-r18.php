<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$backup = (string) getenv( 'S02C_BACKUP' );
$backup_hash = (string) getenv( 'S02C_BACKUP_HASH' );
$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'vacimg_queue WHERE attachment_id = %d', $id ) );
$backup_removed = ! file_exists( $backup ) && ! is_link( $backup );
$ok = ! get_post( $id ) && 0 === $rows && $backup_removed;
echo 'S02C_R18_VERIFY ' . wp_json_encode( [ 'attachment_absent' => ! get_post( $id ), 'queue_rows' => $rows, 'private_backup_removed' => $backup_removed, 'ok' => $ok ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
