<?php
$target = (string) getenv( 'S02C_WATCH_TARGET' );
$worker_pid = (int) getenv( 'S02C_WORKER_PID' );
$marker = (string) getenv( 'S02C_WATCH_MARKER' );
file_put_contents( $marker . '.ready', 'watcher-ready' );
$deadline = microtime( true ) + 30;
while ( ! file_exists( $target ) && microtime( true ) < $deadline ) { usleep( 100 ); }
if ( ! file_exists( $target ) ) { file_put_contents( $marker, 'timeout' ); exit( 2 ); }
$size = filesize( $target );
file_put_contents( $marker, json_encode( [ 'observed_size' => $size, 'worker_pid' => $worker_pid ] ) );
$sent = function_exists( 'posix_kill' ) && posix_kill( $worker_pid, 9 );
file_put_contents( $marker . '.killed', $sent ? 'SIGKILL sent' : 'SIGKILL failed' );
exit( $sent ? 0 : 3 );
