<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$limit = (int) getenv( 'S02C_FILESIZE_LIMIT' );
$worker_marker = (string) getenv( 'S02C_RESTORE_WORKER_MARKER' );
if ( '' !== $worker_marker ) { file_put_contents( $worker_marker, (string) getmypid() ); }
if ( $limit > 0 ) {
    if ( ! function_exists( 'posix_setrlimit' ) || ! defined( 'POSIX_RLIMIT_FSIZE' ) || ! posix_setrlimit( POSIX_RLIMIT_FSIZE, $limit, $limit ) ) {
        throw new RuntimeException( 'Could not apply bounded per-process file-size limit.' );
    }
    echo 'S02C_RLIMIT_SET bytes=' . $limit . PHP_EOL;
}
$result = ( new \VacuumImageOptimizer\Engine\RestoreEngine() )->restore( $id );
echo 'S02C_LIMIT_RESTORE ' . wp_json_encode( $result ) . PHP_EOL;
if ( empty( $result['success'] ) ) { WP_CLI::halt( 1 ); }
