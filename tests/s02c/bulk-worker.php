<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) { require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php'; }
$marker = (string) getenv( 'S02C_MARKER' );
$release = (string) getenv( 'S02C_RELEASE' );
file_put_contents( $marker . '.ready', (string) getmypid() );
$deadline = microtime( true ) + 60;
while ( ! file_exists( $release ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
if ( ! file_exists( $release ) ) { throw new RuntimeException( 'Bulk worker barrier timed out.' ); }
$result = ( new \VacuumImageOptimizer\Queue\QueueProcessor( new \VacuumImageOptimizer\Queue\QueueManager() ) )->process_batch( 2 );
file_put_contents( $marker . '.result', wp_json_encode( $result ) );
echo 'S02C_BULK_WORKER ' . wp_json_encode( $result ) . PHP_EOL;
