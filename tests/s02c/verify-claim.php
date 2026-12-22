<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
global $wpdb;
$qid = (int) getenv( 'S02C_QUEUE_ID' );
$table = $wpdb->prefix . 'vacimg_queue';
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, started_at FROM ' . $table . ' WHERE id = %d', $qid ) );
$ok = $row && 'processing' === (string) $row->status && null !== $row->started_at;
echo 'S02C_CLAIM_VERIFY ' . wp_json_encode( [ 'queue_id' => $qid, 'row' => $row, 'ok' => $ok ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
