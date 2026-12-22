<?php
/**
 * Check safe restore failure when an isolated QA source and backup use different devices.
 * Set VIO_S01_FIXTURE_ID to a synthetic attachment with a private backup.
 */
$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
require '/var/www/html/wp-load.php';
$id = absint( getenv( 'VIO_S01_FIXTURE_ID' ) );
if ( ! $id || 0 !== strpos( (string) get_the_title( $id ), 'VIO S01 synthetic' ) ) {
	fwrite( STDERR, "Synthetic fixture required.\n" );
	exit( 2 );
}
$source = get_attached_file( $id );
$backup = get_post_meta( $id, '_vacimg_backup_path', true );
$manager = new VacuumImageOptimizer\Backup\BackupManager();
if ( ! is_string( $source ) || ! is_string( $backup ) || ! $manager->is_attachment_backup_path( $backup, $id ) ) {
	fwrite( STDERR, "Private fixture backup required.\n" );
	exit( 2 );
}
$source_stat = stat( dirname( $source ) );
$backup_stat = stat( dirname( $backup ) );
if ( ! is_array( $source_stat ) || ! is_array( $backup_stat ) || $source_stat['dev'] === $backup_stat['dev'] ) {
	fwrite( STDERR, "Different filesystems required.\n" );
	exit( 2 );
}
$before = hash_file( 'sha256', $source );
$result = ( new VacuumImageOptimizer\Engine\RestoreEngine() )->restore( $id );
$after = hash_file( 'sha256', $source );
$pass = empty( $result['success'] ) && is_string( $before ) && hash_equals( $before, (string) $after );
echo wp_json_encode( array( 'status' => $pass ? 'PASS' : 'FAIL', 'different_devices' => true,
	'restore_refused' => empty( $result['success'] ), 'source_unchanged' => $before === $after ) ) . "\n";
exit( $pass ? 0 : 1 );
