<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$source = (string) get_attached_file( $id );
$backup = (string) get_post_meta( $id, '_vacimg_backup_path', true );
$before = is_file( $source ) ? hash_file( 'sha256', $source ) : false;
$backup_hash = is_file( $backup ) ? hash_file( 'sha256', $backup ) : false;
$result = ( new \VacuumImageOptimizer\Engine\RestoreEngine() )->restore( $id );
$after = is_file( $source ) ? hash_file( 'sha256', $source ) : false;
echo 'S02C_DIAGNOSE_RESTORE ' . wp_json_encode( [ 'before' => $before, 'after' => $after, 'backup' => $backup_hash, 'result' => $result, 'same_inode' => is_file( $source ) && is_file( $backup ) ? ( fileinode( $source ) === fileinode( $backup ) ) : false ] ) . PHP_EOL;
