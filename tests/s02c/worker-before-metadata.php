<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) { require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php'; }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$qid = (int) getenv( 'S02C_QUEUE_ID' );
$marker = (string) getenv( 'S02C_MARKER' );
$manager = new \VacuumImageOptimizer\Queue\QueueManager();
if ( ! \VacuumImageOptimizer\Utils\AttachmentOperationLock::acquire( $id, 0 ) || ! $manager->claim_job( $qid ) ) { throw new RuntimeException( 'Could not acquire and claim pre-metadata fixture.' ); }
add_filter( 'update_post_metadata', static function ( $check, int $object_id, string $meta_key ) use ( $id, $marker ): mixed {
    if ( $id === $object_id && '_vacimg_webp_path' === $meta_key ) {
        file_put_contents( $marker . '.before-metadata', (string) getmypid() );
        $deadline = microtime( true ) + 60;
        while ( ! file_exists( $marker . '.release' ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
    }
    return $check;
}, 10, 5 );
$result = ( new \VacuumImageOptimizer\Engine\WebPGenerator() )->generate( $id );
file_put_contents( $marker . '.result', wp_json_encode( $result ) );
if ( ! empty( $result['success'] ) ) { $manager->mark_completed( $qid ); }
\VacuumImageOptimizer\Utils\AttachmentOperationLock::release( $id );
