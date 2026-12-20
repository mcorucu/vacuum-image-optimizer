<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_title LIKE %s", 'attachment', 'VIO S02C supplemental %' ) );
foreach ( $ids as $id ) { wp_delete_attachment( (int) $id, true ); }
echo 'removed_test_attachments=' . count( $ids ) . PHP_EOL;
