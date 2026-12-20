<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
wp_clear_scheduled_hook( 'vacimg_cleanup_backups' );
if ( false === wp_schedule_single_event( time() - 1, 'vacimg_cleanup_backups' ) ) { throw new RuntimeException( 'Could not schedule due cleanup event.' ); }
$token = sprintf( '%.22F', microtime( true ) );
set_transient( 'doing_cron', $token, WP_CRON_LOCK_TIMEOUT );
if ( false === file_put_contents( '/tmp/vio124-s02c-cron-token', $token, LOCK_EX ) ) { throw new RuntimeException( 'Could not stage synthetic cron ownership token.' ); }
chmod( '/tmp/vio124-s02c-cron-token', 0600 );
echo 'S02C_CRON_PREPARED ' . wp_json_encode( [ 'due_event' => true, 'owner_token_staged' => true ] ) . PHP_EOL;
