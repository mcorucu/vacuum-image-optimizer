<?php
/**
 * VIO-123-S01 focused backup privacy regression suite.
 *
 * Run from the isolated QA WordPress PHP runtime. Set VIO_WP_LOAD to wp-load.php
 * when it is not at /var/www/html/wp-load.php.
 */

if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}

$document_root = getenv( 'VIO_S01_DOCUMENT_ROOT' );
$_SERVER['DOCUMENT_ROOT'] = false !== $document_root && '' !== $document_root ? $document_root : '/var/www/html';
$load_file = getenv( 'VIO_WP_LOAD' );
require_once false !== $load_file && '' !== $load_file ? $load_file : '/var/www/html/wp-load.php';

use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupMigrator;
use VacuumImageOptimizer\Backup\BackupPathHelper;
use VacuumImageOptimizer\Engine\WebPGenerator;
use VacuumImageOptimizer\Engine\RestoreEngine;

$upload_override = getenv( 'VIO_S01_UPLOAD_ROOT' );
if ( false !== $upload_override && '' !== $upload_override ) {
	add_filter(
		'upload_dir',
		static function ( array $uploads ) use ( $upload_override ): array {
			$root = untrailingslashit( wp_normalize_path( $upload_override ) );
			$web  = str_replace( untrailingslashit( wp_normalize_path( ABSPATH ) ), '', $root );
			$base = untrailingslashit( (string) get_option( 'siteurl' ) );
			$uploads['path']    = $root;
			$uploads['url']     = $base . $web;
			$uploads['subdir']  = '';
			$uploads['basedir'] = $root;
			$uploads['baseurl'] = $base . $web;
			return $uploads;
		}
	);
}

function vio_s01_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function vio_s01_fixture_bytes( int $seed, bool $with_exif ): string {
	if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagejpeg' ) ) {
		throw new RuntimeException( 'The deterministic fixture requires GD JPEG support.' );
	}

	$image = imagecreatetruecolor( 96, 64 );
	if ( false === $image ) {
		throw new RuntimeException( 'Could not allocate synthetic image.' );
	}
	for ( $y = 0; $y < 64; $y++ ) {
		for ( $x = 0; $x < 96; $x++ ) {
			$value = ( $x * 31 + $y * 17 + $seed * 13 ) % 256;
			$color = imagecolorallocate( $image, $value, ( $value + $x ) % 256, ( $value + $y ) % 256 );
			imagesetpixel( $image, $x, $y, $color );
		}
	}
	ob_start();
	imagejpeg( $image, null, 88 );
	$jpeg = (string) ob_get_clean();
	imagedestroy( $image );

	if ( $with_exif ) {
		$description = "S01-test\0";
		$tiff        = "II*\0" . pack( 'V', 8 );
		$tiff       .= pack( 'v', 1 );
		$tiff       .= pack( 'v', 0x010e ) . pack( 'v', 2 ) . pack( 'V', strlen( $description ) ) . pack( 'V', 26 );
		$tiff       .= pack( 'V', 0 ) . $description;
		$payload     = "Exif\0\0" . $tiff;
		$segment     = "\xff\xe1" . pack( 'n', strlen( $payload ) + 2 ) . $payload;
		if ( "\xff\xd8" !== substr( $jpeg, 0, 2 ) ) {
			throw new RuntimeException( 'The generated fixture is not a JPEG.' );
		}
		$jpeg = substr( $jpeg, 0, 2 ) . $segment . substr( $jpeg, 2 );
	}

	return $jpeg;
}

function vio_s01_create_attachment( string $base_name, int $seed, bool $with_exif = true ): array {
	$upload = wp_upload_bits( $base_name, null, vio_s01_fixture_bytes( $seed, $with_exif ) );
	if ( ! empty( $upload['error'] ) ) {
		throw new RuntimeException( 'Synthetic upload failed: ' . $upload['error'] );
	}

	$attachment_id = wp_insert_attachment(
		[
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'VIO S01 synthetic ' . $base_name,
			'post_status'    => 'inherit',
		],
		$upload['file']
	);
	if ( is_wp_error( $attachment_id ) || 0 === absint( $attachment_id ) ) {
		throw new RuntimeException( 'Could not register synthetic attachment.' );
	}

	require_once ABSPATH . 'wp-admin/includes/image.php';
	$metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
	if ( is_array( $metadata ) ) {
		wp_update_attachment_metadata( $attachment_id, $metadata );
	}

	return [
		'id'   => absint( $attachment_id ),
		'path' => wp_normalize_path( $upload['file'] ),
		'url'  => (string) $upload['url'],
		'hash' => hash_file( 'sha256', $upload['file'] ),
	];
}

function vio_s01_legacy_backup( int $attachment_id, string $source_path, string $source_hash, string $label ): string {
	$manager = new BackupManager();
	$uploads = wp_get_upload_dir();
	$base    = trailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) );
	$parts   = array_filter( array_map( 'sanitize_file_name', explode( '/', substr( wp_normalize_path( $source_path ), strlen( $base ) ) ) ) );
	$legacy  = trailingslashit( $manager->get_legacy_backup_directory() ) . implode( '/', $parts );
	if ( ! wp_mkdir_p( dirname( $legacy ) ) || ! copy( $source_path, $legacy ) ) {
		throw new RuntimeException( 'Could not create synthetic legacy backup.' );
	}
	update_post_meta( $attachment_id, '_vacimg_backup_path', wp_normalize_path( $legacy ) );
	update_post_meta( $attachment_id, '_vacimg_backup_source_hash', $source_hash );
	update_post_meta( $attachment_id, '_vio_s01_label', $label );
	return wp_normalize_path( $legacy );
}

function vio_s01_restore_flow( int $attachment_id, string $mode ): array {
	$source_path = get_attached_file( $attachment_id );
	if ( ! is_string( $source_path ) || ! is_file( $source_path ) ) {
		throw new RuntimeException( 'Restore fixture source is missing.' );
	}

	if ( 'prepare-restore' === $mode ) {
		$expected = (string) get_post_meta( $attachment_id, '_vio_s01_expected_hash', true );
		if ( '' === $expected ) {
			$expected = hash_file( 'sha256', $source_path );
			update_post_meta( $attachment_id, '_vio_s01_expected_hash', $expected );
		}
		$replacement = vio_s01_fixture_bytes( 999, false );
		if ( ! file_put_contents( $source_path, $replacement ) ) {
			throw new RuntimeException( 'Could not create temporary replacement source.' );
		}
		return [
			'attachment_id' => $attachment_id,
			'expected_hash' => $expected,
			'replaced_hash' => hash_file( 'sha256', $source_path ),
		];
	}

	$expected = (string) get_post_meta( $attachment_id, '_vio_s01_expected_hash', true );
	if ( '' === $expected || ! hash_equals( $expected, (string) hash_file( 'sha256', $source_path ) ) ) {
		throw new RuntimeException( 'Authorized restore did not restore the verified original bytes.' );
	}
	return [
		'attachment_id' => $attachment_id,
		'restored_hash' => hash_file( 'sha256', $source_path ),
		'backup_exists' => is_file( (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ) ),
		'backup_valid'  => ( new BackupManager() )->is_valid_backup_path( (string) get_post_meta( $attachment_id, '_vacimg_backup_path', true ) ),
	];
}

$args = array_slice( $argv, 1 );
$mode = isset( $args[0] ) ? (string) $args[0] : 'setup';
if ( in_array( $mode, [ 'prepare-restore', 'verify-restore' ], true ) ) {
	$id = isset( $args[1] ) ? absint( $args[1] ) : 0;
	if ( 0 === $id ) {
		throw new InvalidArgumentException( 'Pass a synthetic attachment ID.' );
	}
	$result = vio_s01_restore_flow( $id, 'prepare-restore' === $mode ? 'prepare-restore' : 'verify-restore' );
	echo wp_json_encode( $result, JSON_PRETTY_PRINT ) . PHP_EOL;
	exit;
}

$old_settings = get_option( 'vacimg_settings', false );
register_shutdown_function(
	static function () use ( $old_settings ): void {
		if ( false === $old_settings ) {
			delete_option( 'vacimg_settings' );
		} else {
			update_option( 'vacimg_settings', $old_settings );
		}
		wp_cache_delete( 'vacimg_settings', 'options' );
	}
);
$settings     = (array) get_option( 'vacimg_settings', [] );
$settings['enable_backups'] = true;
$settings['safe_mode']      = true;
update_option( 'vacimg_settings', $settings );
wp_cache_delete( 'vacimg_settings', 'options' );

$manager = new BackupManager();
vio_s01_assert( $manager->is_backup_directory_writable(), 'Private backup storage did not become writable.' );
$private_root = $manager->get_backup_directory();
vio_s01_assert( '' !== $private_root, 'Private storage path is unavailable.' );
vio_s01_assert( ( new BackupPathHelper() )->is_path_outside_document_root( $private_root, (string) realpath( $_SERVER['DOCUMENT_ROOT'] ) ), 'Private storage resolved inside the document root.' );

$unsafe_helper = new BackupPathHelper( trailingslashit( ABSPATH ) . 'wp-content/uploads/vio-s01-unsafe', ABSPATH );
vio_s01_assert( '' === $unsafe_helper->get_backup_directory(), 'Storage inside the document root was accepted.' );
$traversal_helper = new BackupPathHelper( '/tmp/../var/www/html/wp-content/uploads/vio-s01', ABSPATH );
vio_s01_assert( '' === $traversal_helper->get_backup_directory(), 'A traversal storage path was accepted.' );
$unsafe_manager = new BackupManager( $unsafe_helper );
vio_s01_assert( ! $unsafe_manager->ensure_backup_directory(), 'Unsafe in-web-root storage was created.' );

$main = vio_s01_create_attachment( 'vio123-s01-exif-migration.jpg', 17, true );
vio_s01_assert( false !== strpos( file_get_contents( $main['path'] ), "Exif\0\0" ), 'The fixture does not contain synthetic EXIF bytes.' );
$exif = exif_read_data( $main['path'], 'IFD0', true, false );
vio_s01_assert( is_array( $exif ) && isset( $exif['IFD0']['ImageDescription'] ), 'The EXIF fixture did not parse as ImageDescription metadata.' );
$legacy_main = vio_s01_legacy_backup( $main['id'], $main['path'], $main['hash'], 'primary' );
$migrator = new BackupMigrator( $manager );
$migration = $migrator->migrate_attachment( $main['id'] );
vio_s01_assert( ! empty( $migration['ok'] ) && 'migrated' === $migration['status'], 'Legacy backup did not migrate: ' . (string) ( $migration['status'] ?? 'unknown' ) );
$private_main = (string) get_post_meta( $main['id'], '_vacimg_backup_path', true );
vio_s01_assert( $manager->is_valid_backup_path( $private_main ), 'Migrated backup is outside the private site directory.' );
vio_s01_assert( hash_equals( $main['hash'], (string) hash_file( 'sha256', $private_main ) ), 'Migrated backup checksum differs from source.' );
vio_s01_assert( ! file_exists( $legacy_main ), 'Legacy copy was not removed after the verified metadata switch.' );
vio_s01_assert( hash_equals( $main['hash'], (string) hash_file( 'sha256', $main['path'] ) ), 'Migration altered the original image.' );
$migration_again = $migrator->migrate_attachment( $main['id'] );
vio_s01_assert( ! empty( $migration_again['ok'] ) && 'private' === $migration_again['status'], 'Repeated migration was not idempotent.' );
$private_exif = exif_read_data( $private_main, 'IFD0', true, false );
vio_s01_assert( is_array( $private_exif ) && isset( $private_exif['IFD0']['ImageDescription'] ), 'Migration lost synthetic EXIF metadata.' );

$interrupted = vio_s01_create_attachment( 'vio123-s01-interrupted.jpg', 29, true );
$legacy_interrupted = vio_s01_legacy_backup( $interrupted['id'], $interrupted['path'], $interrupted['hash'], 'interrupted' );
$precreated_path = $manager->create_backup_path( $interrupted['id'], $legacy_interrupted );
vio_s01_assert( '' !== $precreated_path && copy( $legacy_interrupted, $precreated_path ), 'Could not prepare interrupted-migration state.' );
$interrupted_result = $migrator->migrate_attachment( $interrupted['id'] );
vio_s01_assert( ! empty( $interrupted_result['ok'] ) && hash_equals( $interrupted['hash'], (string) hash_file( 'sha256', (string) get_post_meta( $interrupted['id'], '_vacimg_backup_path', true ) ) ), 'Migration did not resume from an already-copied destination.' );
vio_s01_assert( ! file_exists( $legacy_interrupted ), 'Resumed migration did not remove the old copy after verification.' );

$retry = vio_s01_create_attachment( 'vio123-s01-delete-retry.jpg', 37, true );
$legacy_retry = vio_s01_legacy_backup( $retry['id'], $retry['path'], $retry['hash'], 'delete-retry' );
$deny_legacy_delete = static function ( $delete_path ) use ( $legacy_retry ) {
	return $legacy_retry === $delete_path ? '' : $delete_path;
};
add_filter( 'wp_delete_file', $deny_legacy_delete, 10, 1 );
$preserved_retry = $migrator->migrate_attachment( $retry['id'] );
remove_filter( 'wp_delete_file', $deny_legacy_delete, 10 );
vio_s01_assert( ! empty( $preserved_retry['ok'] ) && 'private-with-legacy-copy' === $preserved_retry['status'], 'A verified copy with a temporarily undeletable legacy file was not preserved.' );
vio_s01_assert( is_file( $legacy_retry ) && $manager->is_valid_backup_path( (string) get_post_meta( $retry['id'], '_vacimg_backup_path', true ) ), 'Both recoverable copies were not retained after simulated delete failure.' );
vio_s01_assert( $migrator->count_legacy_backups() > 0, 'The remaining legacy retry marker was not reported.' );
$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
$admin_id = absint( $admins[0] ?? 0 );
vio_s01_assert( $admin_id > 0, 'The batch retry test needs an administrator in the isolated QA site.' );
wp_set_current_user( $admin_id );
update_option( 'vacimg_backup_migration_cursor', $retry['id'] - 1, false );
$migration_retry_batch = $migrator->run_batch();
vio_s01_assert( $migration_retry_batch['processed'] > 0 && ! file_exists( $legacy_retry ) && '' === (string) get_post_meta( $retry['id'], '_vacimg_backup_legacy_path', true ), 'The admin batch did not retry removal of a preserved legacy copy.' );

$cross = vio_s01_create_attachment( 'vio123-s01-cross-owner.jpg', 43, true );
update_post_meta( $cross['id'], '_vacimg_backup_path', $private_main );
update_post_meta( $cross['id'], '_vacimg_backup_source_hash', $main['hash'] );
$cross_private = $migrator->migrate_attachment( $cross['id'] );
$cross_restore = ( new RestoreEngine() )->restore( $cross['id'] );
vio_s01_assert( empty( $cross_private['ok'] ) && empty( $cross_restore['success'] ) && hash_equals( $cross['hash'], (string) hash_file( 'sha256', $cross['path'] ) ), 'A different attachment private backup was accepted.' );
$wrong_legacy = trailingslashit( $manager->get_legacy_backup_directory() ) . 'vio-s01-wrong-directory/' . wp_basename( $cross['path'] );
wp_mkdir_p( dirname( $wrong_legacy ) );
copy( $cross['path'], $wrong_legacy );
update_post_meta( $cross['id'], '_vacimg_backup_path', $wrong_legacy );
update_post_meta( $cross['id'], '_vacimg_backup_source_hash', $cross['hash'] );
$wrong_result = $migrator->migrate_attachment( $cross['id'] );
vio_s01_assert( empty( $wrong_result['ok'] ) && is_file( $wrong_legacy ), 'A same-name backup from another directory was accepted.' );
wp_delete_file( $wrong_legacy );
$cross_legacy = $legacy_main;
vio_s01_assert( wp_mkdir_p( dirname( $cross_legacy ) ), 'Could not prepare cross-attachment fixture directory.' );
vio_s01_assert( copy( $main['path'], $cross_legacy ), 'Could not prepare cross-attachment fixture.' );
update_post_meta( $cross['id'], '_vacimg_backup_path', $cross_legacy );
update_post_meta( $cross['id'], '_vacimg_backup_source_hash', hash_file( 'sha256', $cross_legacy ) );
$cross_result = $migrator->migrate_attachment( $cross['id'] );
vio_s01_assert( empty( $cross_result['ok'] ) && 'attachment-mismatch' === $cross_result['status'] && is_file( $cross_legacy ), 'Cross-attachment backup migration was not refused safely.' );
update_post_meta( $main['id'], '_vacimg_backup_legacy_path', $cross_legacy );
vio_s01_assert( ! empty( $migrator->migrate_attachment( $main['id'] )['ok'] ) && ! file_exists( $cross_legacy ), 'The verified owner copy did not safely clear the cross-attachment test file.' );
delete_post_meta( $cross['id'], '_vacimg_backup_path' );
delete_post_meta( $cross['id'], '_vacimg_backup_source_hash' );

$unsafe = vio_s01_create_attachment( 'vio123-s01-unsafe-storage.jpg', 61, true );
$unsafe_legacy = vio_s01_legacy_backup( $unsafe['id'], $unsafe['path'], $unsafe['hash'], 'unsafe' );
$unsafe_result = ( new BackupMigrator( $unsafe_manager ) )->migrate_attachment( $unsafe['id'] );
vio_s01_assert( empty( $unsafe_result['ok'] ) && 'storage-unavailable' === $unsafe_result['status'] && is_file( $unsafe_legacy ), 'Unsafe storage did not fail closed with legacy data preserved.' );
$unsafe_source_hash = hash_file( 'sha256', $unsafe['path'] );
$unsafe_generation  = ( new WebPGenerator( $unsafe_manager ) )->generate( $unsafe['id'] );
vio_s01_assert( empty( $unsafe_generation['success'] ), 'Image generation proceeded with an unsafe backup destination.' );
vio_s01_assert( hash_equals( $unsafe_source_hash, (string) hash_file( 'sha256', $unsafe['path'] ) ), 'Unsafe storage failure altered the original image.' );
vio_s01_assert( ! file_exists( preg_replace( '/\\.jpe?g$/i', '.webp', $unsafe['path'] ) ), 'Unsafe storage failure left an optimized derivative.' );
$unsafe_recovered = $migrator->migrate_attachment( $unsafe['id'] );
vio_s01_assert( ! empty( $unsafe_recovered['ok'] ) && ! file_exists( $unsafe_legacy ), 'The unsafe-storage fixture did not recover into safe storage afterward.' );

$symlink_rejected = false;
if ( function_exists( 'symlink' ) ) {
	$private_attachment_dir = dirname( $private_main );
	$symlink_path = trailingslashit( $private_attachment_dir ) . 's01-symlink-escape.jpg';
	if ( symlink( '/etc/hosts', $symlink_path ) ) {
		$symlink_rejected = ! $manager->is_valid_backup_path( $symlink_path );
	}
}
vio_s01_assert( $symlink_rejected, 'Symlink-based backup path was not rejected.' );

$tampered = vio_s01_create_attachment( 'vio123-s01-tampered.jpg', 73, true );
$legacy_tampered = vio_s01_legacy_backup( $tampered['id'], $tampered['path'], $tampered['hash'], 'tampered' );
vio_s01_assert( ! empty( $migrator->migrate_attachment( $tampered['id'] )['ok'] ), 'Could not prepare the checksum fixture.' );
$tampered_path = (string) get_post_meta( $tampered['id'], '_vacimg_backup_path', true );
vio_s01_assert( false !== file_put_contents( $tampered_path, 'synthetic corruption', FILE_APPEND ), 'Could not corrupt the synthetic backup.' );
$rejected_restore = ( new RestoreEngine() )->restore( $tampered['id'] );
vio_s01_assert( empty( $rejected_restore['success'] ) && hash_equals( $tampered['hash'], (string) hash_file( 'sha256', $tampered['path'] ) ), 'A corrupt backup replaced the original.' );
vio_s01_assert( copy( $tampered['path'], $tampered_path ), 'Could not repair the synthetic backup.' );
vio_s01_assert( ! empty( ( new RestoreEngine() )->restore( $tampered['id'] )['success'] ), 'The repaired backup could not be restored.' );

$generator = new WebPGenerator( $manager );
$webp_result = $generator->generate( $main['id'] );
vio_s01_assert( ! empty( $webp_result['success'] ), 'Safe WebP generation failed: ' . (string) ( $webp_result['message'] ?? '' ) );
vio_s01_assert( hash_equals( $main['hash'], (string) hash_file( 'sha256', $main['path'] ) ), 'Derivative generation modified the JPEG original.' );
$webp_path = (string) get_post_meta( $main['id'], '_vacimg_webp_path', true );
$webp_url  = (string) get_post_meta( $main['id'], '_vacimg_webp_url', true );
vio_s01_assert( is_file( $webp_path ) && '' !== $webp_url, 'Safe WebP generation did not register its public derivative.' );

update_post_meta( $main['id'], '_vio_s01_expected_hash', $main['hash'] );

echo wp_json_encode(
	[
		'status' => 'PASS',
		'checks' => [
			'private_storage_outside_document_root' => true,
			'unsafe_and_traversal_config_rejected'  => true,
			'exif_backup_integrity'                 => true,
			'corrupt_backup_restore_refused'        => true,
			'legacy_migration_and_idempotence'      => true,
			'interrupted_migration_recovery'        => true,
			'failed_legacy_unlink_retried_by_batch' => true,
			'cross_attachment_migration_refused'    => true,
			'unsafe_storage_failure_preserves_source' => true,
			'symlink_escape_rejected'               => true,
			'public_derivative_created_source_unchanged' => true,
		],
		'primary_attachment_id' => $main['id'],
		'public_original_url'   => $main['url'],
		'public_webp_url'       => $webp_url,
		'public_webp_path'      => $webp_path,
		'private_backup_path'   => $private_main,
		'private_backup_sha256' => hash_file( 'sha256', $private_main ),
		'original_sha256'       => hash_file( 'sha256', $main['path'] ),
		'synthetic_exif'        => $exif['IFD0']['ImageDescription'],
		'attachments'           => [ $main['id'], $interrupted['id'], $retry['id'], $cross['id'], $unsafe['id'] ],
	],
	JSON_PRETTY_PRINT
) . PHP_EOL;
