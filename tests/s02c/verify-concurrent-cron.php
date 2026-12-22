<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$count = (int) file_get_contents( '/tmp/vio124-s02c-cron-count' );
$remaining = wp_next_scheduled( 'vacimg_cleanup_backups' );
$ok = 1 === $count && false === $remaining;
echo 'S02C_CRON_VERIFY ' . wp_json_encode( [ 'callback_count' => $count, 'event_remaining' => false !== $remaining, 'ok' => $ok ] ) . PHP_EOL;
if ( ! $ok ) { WP_CLI::halt( 1 ); }
