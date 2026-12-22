<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$started = (string) getenv( 'S02C_RESTORE_STARTED' );
$result_path = (string) getenv( 'S02C_RESTORE_RESULT' );
$attempt_marker = (string) getenv( 'S02C_RESTORE_ATTEMPT_MARKER' );
add_filter(
    'query',
    static function ( string $sql ) use ( $attempt_marker ): string {
        if ( false !== stripos( $sql, 'GET_LOCK(' ) ) {
            file_put_contents( $attempt_marker, 'restore reached database lock acquisition' );
        }
        return $sql;
    },
    10,
    1
);
file_put_contents( $started, 'started ' . getmypid() );
$result = ( new \VacuumImageOptimizer\Engine\RestoreEngine() )->restore( $id );
file_put_contents( $result_path, wp_json_encode( $result ) );
echo 'S02C_RESTORE ' . wp_json_encode( $result ) . PHP_EOL;
if ( empty( $result['success'] ) ) { WP_CLI::halt( 1 ); }
