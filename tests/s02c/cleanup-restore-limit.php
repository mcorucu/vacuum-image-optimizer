<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$backup = (string) getenv( 'S02C_BACKUP' );
$dir = dirname( $backup );
foreach ( glob( $dir . '/.restore-*.tmp' ) ?: [] as $stage ) { wp_delete_file( $stage ); }
wp_delete_attachment( $id, true );
if ( is_file( $backup ) ) { wp_delete_file( $backup ); }
if ( is_dir( $dir ) ) { @rmdir( $dir ); }
echo 'S02C_LIMIT_CLEANUP ' . wp_json_encode( [ 'attachment_absent' => ! get_post( $id ), 'backup_absent' => ! file_exists( $backup ), 'stage_absent' => empty( glob( $dir . '/.restore-*.tmp' ) ) ] ) . PHP_EOL;
