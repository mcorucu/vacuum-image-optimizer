<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) { require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php'; }
use VacuumImageOptimizer\Engine\WebPGenerator;
use VacuumImageOptimizer\Queue\QueueManager;
use VacuumImageOptimizer\Utils\AttachmentOperationLock;
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$qid = (int) getenv( 'S02C_QUEUE_ID' );
$mode = (string) getenv( 'S02C_WORKER_MODE' );
$marker = (string) getenv( 'S02C_MARKER' );
$release = (string) getenv( 'S02C_RELEASE' );
$q = new QueueManager();
if ( 'race' === $mode ) {
    file_put_contents( $marker, 'ready ' . getmypid() );
    $deadline = microtime( true ) + 30;
    while ( ! file_exists( $release ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
    $won = $q->claim_job( $qid );
    file_put_contents( $marker . '.result', $won ? 'won' : 'lost' );
    exit( $won ? 0 : 2 );
}
if ( ! AttachmentOperationLock::acquire( $id, 0 ) ) { file_put_contents( $marker, 'lock-failed ' . getmypid() ); exit( 3 ); }
if ( ! $q->claim_job( $qid ) ) { AttachmentOperationLock::release( $id ); file_put_contents( $marker, 'claim-failed ' . getmypid() ); exit( 4 ); }
file_put_contents( $marker, 'claimed ' . getmypid() );
if ( 'encode' === $mode ) {
    $encode_start = (string) getenv( 'S02C_ENCODE_START' );
    file_put_contents( $marker . '.encode-ready', 'ready' );
    $deadline = microtime( true ) + 30;
    while ( ! file_exists( $encode_start ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
    if ( ! file_exists( $encode_start ) ) { throw new RuntimeException( 'Encoder start barrier timed out.' ); }
}
if ( in_array( $mode, [ 'optimize', 'encode' ], true ) ) {
    $result = ( new WebPGenerator() )->generate( $id );
    file_put_contents( $marker . '.optimized', wp_json_encode( $result ) );
}
$deadline = microtime( true ) + 60;
while ( ! file_exists( $release ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
if ( in_array( $mode, [ 'optimize', 'encode' ], true ) && ! empty( $result['success'] ) ) { $q->mark_completed( $qid ); }
AttachmentOperationLock::release( $id );
file_put_contents( $marker . '.done', 'released' );
