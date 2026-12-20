<?php
add_action(
	'vacimg_cleanup_backups',
	static function (): void {
		$count = (int) file_get_contents( '/tmp/vio124-s02c-cron-count' );
		file_put_contents( '/tmp/vio124-s02c-cron-count', (string) ( $count + 1 ), LOCK_EX );
		file_put_contents( '/tmp/vio124-s02c-cron-started', 'started', LOCK_EX );
		$deadline = microtime( true ) + 30;
		while ( ! file_exists( '/tmp/vio124-s02c-cron-release' ) && microtime( true ) < $deadline ) {
			usleep( 10000 );
		}
	},
	1
);
