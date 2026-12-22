<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$paths = [
    (string) get_post_meta( $id, '_vacimg_backup_path', true ),
    (string) getenv( 'S02C_BACKUP_PATH' ),
];
$base = rtrim( wp_normalize_path( '/var/www/html/.vio-private' ), '/' ) . '/';
$owned = array_values( array_unique( array_filter( $paths, static fn( $path ) => '' !== $path && 0 === strpos( wp_normalize_path( $path ), $base ) ) ) );
wp_delete_attachment( $id, true );
$removed = [];
foreach ( $owned as $path ) {
    $removed[] = ! is_file( $path ) || wp_delete_file( $path );
}
global $wpdb;
$table = $wpdb->prefix . 'vacimg_queue';
$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $table . ' WHERE attachment_id = %d', $id ) );
$all_absent = true;
foreach ( $owned as $path ) { if ( is_file( $path ) ) { $all_absent = false; } }
$ok = ! get_post( $id ) && 0 === $rows && $all_absent;
echo 'S02C_CLEANUP ' . wp_json_encode( [ 'attachment_id' => $id, 'attachment_absent' => ! (bool) get_post( $id ), 'queue_rows' => $rows, 'private_backup_count' => count( $owned ), 'private_backups_absent' => $all_absent, 'ok' => $ok ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
