<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'WP-CLI required.' );
}
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) {
	require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php';
}
global $wpdb;
$id = absint( getenv( 'S02C_ATTACHMENT_ID' ) );
$qid = absint( getenv( 'S02C_QUEUE_ID' ) );
$marker = (string) getenv( 'S02C_MARKER' );
$release = (string) getenv( 'S02C_RELEASE' );
$queue = new \VacuumImageOptimizer\Queue\QueueManager();
$table = $queue->get_table_name();
$stale = gmdate( 'Y-m-d H:i:s', time() - 3600 );
if ( 1 !== $wpdb->update( $table, [ 'status' => 'processing', 'started_at' => $stale ], [ 'id' => $qid ], [ '%s', '%s' ], [ '%d' ] ) ) {
	throw new RuntimeException( 'Could not prepare synthetic stale processing row.' );
}
add_filter(
	'query',
	static function ( string $sql ) use ( $qid, $marker, $release ): string {
		if ( false !== strpos( $sql, "SET status = 'pending'" ) && false !== strpos( $sql, 'WHERE id = ' . $qid ) ) {
			file_put_contents( $marker, 'recovery-held-lock ' . getmypid() );
			$deadline = microtime( true ) + 30;
			while ( ! file_exists( $release ) && microtime( true ) < $deadline ) {
				usleep( 10000 );
			}
			if ( ! file_exists( $release ) ) {
				throw new RuntimeException( 'Stale recovery barrier timed out.' );
			}
		}
		return $sql;
	},
	999
);
$recovered = $queue->recover_stale_jobs( 60, 100 );
echo 'S02C_STALE_RECOVERY ' . wp_json_encode( [ 'attachment_id' => $id, 'queue_id' => $qid, 'recovered' => $recovered, 'ok' => 1 === $recovered ] ) . PHP_EOL;
if ( 1 !== $recovered ) {
	WP_CLI::halt( 1 );
}
