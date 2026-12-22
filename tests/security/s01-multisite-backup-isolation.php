<?php
/**
 * VIO-123-S01 multisite backup isolation regression.
 */

$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
require_once '/var/www/html/wp-load.php';

use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupMigrator;

function vio_s01_ms_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

vio_s01_ms_assert( is_multisite(), 'The selected runtime is not WordPress multisite.' );
$site_one = get_current_blog_id();
$sites    = get_sites( [ 'fields' => 'ids', 'number' => 10 ] );
$site_two = 0;
foreach ( $sites as $site_id ) {
	if ( absint( $site_id ) !== $site_one ) {
		$site_two = absint( $site_id );
		break;
	}
}
vio_s01_ms_assert( 0 !== $site_two, 'A second test site is not available.' );

$manager_one = new BackupManager();
vio_s01_ms_assert( $manager_one->is_backup_directory_writable(), 'Site one private storage is unavailable.' );
$root_one = $manager_one->get_backup_directory();

$image = imagecreatetruecolor( 16, 12 );
imagefill( $image, 0, 0, imagecolorallocate( $image, 31, 107, 211 ) );
ob_start();
imagejpeg( $image, null, 86 );
$bytes = (string) ob_get_clean();
imagedestroy( $image );
$upload = wp_upload_bits( 'vio123-s01-ms-site-one.jpg', null, $bytes );
if ( ! empty( $upload['error'] ) ) {
	throw new RuntimeException( 'Could not create multisite synthetic image.' );
}
$attachment_id = wp_insert_attachment(
	[
		'post_mime_type' => 'image/jpeg',
		'post_title'     => 'VIO S01 multisite synthetic',
		'post_status'    => 'inherit',
	],
	$upload['file']
);
if ( is_wp_error( $attachment_id ) || 0 === absint( $attachment_id ) ) {
	throw new RuntimeException( 'Could not register multisite synthetic image.' );
}

$uploads = wp_get_upload_dir();
$relative = substr( wp_normalize_path( $upload['file'] ), strlen( trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) ) );
$legacy_path = trailingslashit( $manager_one->get_legacy_backup_directory() ) . implode( '/', array_map( 'sanitize_file_name', explode( '/', $relative ) ) );
wp_mkdir_p( dirname( $legacy_path ) );
copy( $upload['file'], $legacy_path );
$original_hash = hash_file( 'sha256', $upload['file'] );
update_post_meta( $attachment_id, '_vacimg_backup_path', $legacy_path );
update_post_meta( $attachment_id, '_vacimg_backup_source_hash', $original_hash );
$migration = ( new BackupMigrator( $manager_one ) )->migrate_attachment( absint( $attachment_id ) );
vio_s01_ms_assert( ! empty( $migration['ok'] ) && ! file_exists( $legacy_path ), 'Site one legacy backup did not migrate privately.' );
$private_path = (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true );
vio_s01_ms_assert( $manager_one->is_valid_backup_path( $private_path ), 'Site one backup failed its own site-context validation.' );

switch_to_blog( $site_two );
$manager_two = new BackupManager();
vio_s01_ms_assert( $manager_two->is_backup_directory_writable(), 'Site two private storage is unavailable.' );
$root_two = $manager_two->get_backup_directory();
vio_s01_ms_assert( $root_one !== $root_two, 'Two sites resolved to the same private backup directory.' );
vio_s01_ms_assert( ! $manager_two->is_valid_backup_path( $private_path ), 'Site two accepted site one backup path.' );
vio_s01_ms_assert( ! get_post( absint( $attachment_id ) ), 'Site two resolved an attachment belonging only to site one.' );
restore_current_blog();

echo wp_json_encode(
	[
		'status'               => 'PASS',
		'wordpress'            => $GLOBALS['wp_version'],
		'site_one'             => $site_one,
		'site_two'             => $site_two,
		'attachment_id_site_1' => absint( $attachment_id ),
		'private_roots_differ' => true,
		'cross_site_path_denied' => true,
		'cross_site_attachment_denied' => true,
		'legacy_migration'     => $migration['status'],
		'private_backup_hash'  => hash_file( 'sha256', $private_path ),
	],
	JSON_PRETTY_PRINT
) . PHP_EOL;
