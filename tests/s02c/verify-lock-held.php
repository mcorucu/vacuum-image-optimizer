<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$name = \VacuumImageOptimizer\Utils\AttachmentOperationLock::get_lock_name( $id );
$free = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', $name ) );
$ok = '0' === (string) $free;
echo 'S02C_LOCK_VERIFY ' . wp_json_encode( [ 'free' => $free, 'expected_held' => $ok ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
