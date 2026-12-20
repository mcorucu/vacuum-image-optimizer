<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$marker = (string) getenv( 'S02C_MARKER' );
add_filter( 'get_post_metadata', static function ( $value, int $object_id, string $meta_key ) use ( $id, $marker ): mixed {
    if ( $id === $object_id && '_vacimg_backup_path' === $meta_key && ! file_exists( $marker . '.locked' ) ) {
        file_put_contents( $marker . '.locked', (string) getmypid() );
        $deadline = microtime( true ) + 60;
        while ( ! file_exists( $marker . '.release' ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
    }
    return $value;
}, 10, 5 );
$result = ( new \VacuumImageOptimizer\Engine\RestoreEngine() )->restore( $id );
file_put_contents( $marker . '.result', wp_json_encode( $result ) );
echo 'S02C_RESTORE_BARRIER ' . wp_json_encode( $result ) . PHP_EOL;
if ( empty( $result['success'] ) ) { WP_CLI::halt( 1 ); }
