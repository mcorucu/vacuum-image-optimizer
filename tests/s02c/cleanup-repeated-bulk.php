<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND (post_title LIKE %s OR post_title = %s)", 'attachment', 'VIO S02C repeated bulk %', 'VIO S02C HTTP enqueue fixture' ) );
foreach ( $ids as $id ) { wp_delete_attachment( (int) $id, true ); }
echo 'S02C_TEST_CLEANUP ' . wp_json_encode( [ 'synthetic_attachments_removed' => count( $ids ) ] ) . PHP_EOL;
