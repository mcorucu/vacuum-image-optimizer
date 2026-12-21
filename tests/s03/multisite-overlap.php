<?php
/**
 * Site isolation regression for overlapping 64-bit attachment identifiers.
 * Run only against disposable S03 multisite databases.
 */
use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupPathHelper;
use VacuumImageOptimizer\Queue\QueueManager;
use VacuumImageOptimizer\Utils\AttachmentOperationLock;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'A WP-CLI multisite runtime is required.' );
}
if ( empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
	$_SERVER['DOCUMENT_ROOT'] = ABSPATH;
}
function vio_s03_overlap_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
$sites = get_sites( [ 'fields' => 'ids', 'number' => 0, 'deleted' => 0 ] );
$site_one = get_current_blog_id();
$site_two = 0;
foreach ( $sites as $site_id ) {
	if ( absint( $site_id ) !== $site_one ) {
		$site_two = absint( $site_id );
		break;
	}
}
vio_s03_overlap_assert( $site_two > 0, 'Two live sites are required.' );
$shared_id = (int) ( getenv( 'VIO_S03_OVERLAP_ID' ) ?: 2147483650 );
$records = [];
$lock_names = [];
$backup_managers = [];
foreach ( [ $site_one, $site_two ] as $site_id ) {
	switch_to_blog( $site_id );
	global $wpdb;
	vio_s03_overlap_assert( ! get_post( $shared_id ), 'The deterministic high attachment ID is already occupied in this disposable site.' );
	$image = imagecreatetruecolor( 24, 16 );
	vio_s03_overlap_assert( false !== $image, 'GD could not create the synthetic image.' );
	$color = imagecolorallocate( $image, 40 + ( 20 * $site_id ), 90, 160 );
	imagefill( $image, 0, 0, $color );
	ob_start();
	imagejpeg( $image, null, 90 );
	$bytes = (string) ob_get_clean();
	imagedestroy( $image );
	$upload = wp_upload_bits( 'vio-s03-overlap-site-' . $site_id . '.jpg', null, $bytes );
	vio_s03_overlap_assert( empty( $upload['error'] ), 'Synthetic site upload failed.' );
	$temporary_id = wp_insert_attachment(
		[
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'VIO S03 overlapping ID site ' . $site_id,
			'post_status'    => 'inherit',
		],
		$upload['file'],
		0,
		true
	);
	vio_s03_overlap_assert( ! is_wp_error( $temporary_id ) && absint( $temporary_id ) > 0, 'WordPress could not register the synthetic attachment.' );
	$temporary_id = absint( $temporary_id );
	$updated = $wpdb->update( $wpdb->posts, [ 'ID' => $shared_id ], [ 'ID' => $temporary_id ], [ '%d' ], [ '%d' ] );
	vio_s03_overlap_assert( 1 === $updated, 'The synthetic post row could not be moved to the deterministic 64-bit ID.' );
	$wpdb->update( $wpdb->postmeta, [ 'post_id' => $shared_id ], [ 'post_id' => $temporary_id ], [ '%d' ], [ '%d' ] );
	clean_post_cache( $temporary_id );
	clean_post_cache( $shared_id );
	update_post_meta( $shared_id, '_vio_s03_site_marker', 'site-' . $site_id );
	$settings = get_option( 'vacimg_settings', [] );
	$settings['vio_s03_site_marker'] = 'site-' . $site_id;
	update_option( 'vacimg_settings', $settings );
	vio_s03_overlap_assert( ( new QueueManager() )->add_attachment( $shared_id ), 'Site-specific high-ID queue insertion failed.' );
	$queue_table = $wpdb->prefix . 'vacimg_queue';
	$queue_row = $wpdb->get_row( $wpdb->prepare( "SELECT attachment_id, status FROM {$queue_table} WHERE attachment_id = %d", $shared_id ) );
	vio_s03_overlap_assert( is_object( $queue_row ) && (string) $queue_row->attachment_id === (string) $shared_id && 'pending' === $queue_row->status, 'The queue did not preserve the 64-bit attachment ID.' );
	$manager = new BackupManager( new BackupPathHelper( "/tmp/vio-s03-private-backups", ABSPATH ) );
	$backup_path = $manager->create_backup_path( $shared_id, $upload['file'] );
	vio_s03_overlap_assert( '' !== $backup_path, 'The site-specific private backup path could not be created.' );
	vio_s03_overlap_assert( copy( $upload['file'], $backup_path ), 'Could not create the synthetic private backup sentinel.' );
	update_post_meta( $shared_id, '_vacimg_backup_path', $backup_path );
	$lock_names[ $site_id ] = AttachmentOperationLock::get_lock_name( $shared_id );
	$backup_managers[ $site_id ] = [ 'path' => $backup_path, 'root' => $manager->get_backup_directory() ];
	$records[ $site_id ] = [
		'prefix' => $wpdb->prefix,
		'file_hash' => hash_file( 'sha256', $upload['file'] ),
		'backup_hash' => hash_file( 'sha256', $backup_path ),
	];
	restore_current_blog();
}
vio_s03_overlap_assert( $lock_names[ $site_one ] !== $lock_names[ $site_two ], 'Overlapping attachment IDs resolved to one database advisory lock.' );
vio_s03_overlap_assert( $backup_managers[ $site_one ]['root'] !== $backup_managers[ $site_two ]['root'], 'Sites resolved to a shared private backup root.' );
switch_to_blog( $site_two );
$manager_two = new BackupManager( new BackupPathHelper( "/tmp/vio-s03-private-backups", ABSPATH ) );
vio_s03_overlap_assert( ! $manager_two->is_valid_backup_path( $backup_managers[ $site_one ]['path'] ), 'Site two accepted site one backup path.' );
vio_s03_overlap_assert( $manager_two->is_attachment_backup_path( $backup_managers[ $site_two ]['path'], $shared_id ), 'Site two rejected its own backup path.' );
restore_current_blog();
foreach ( [ $site_one, $site_two ] as $site_id ) {
	switch_to_blog( $site_id );
	global $wpdb;
	$table = $wpdb->prefix . 'vacimg_queue';
	$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d AND status = %s", $shared_id, 'pending' ) );
	vio_s03_overlap_assert( 1 === $rows, 'An overlapping attachment queue row leaked across sites.' );
	vio_s03_overlap_assert( 'site-' . $site_id === get_post_meta( $shared_id, '_vio_s03_site_marker', true ), 'Attachment metadata leaked across sites.' );
	$settings = get_option( 'vacimg_settings', [] );
	vio_s03_overlap_assert( 'site-' . $site_id === ( $settings['vio_s03_site_marker'] ?? '' ), 'Site settings leaked across sites.' );
	vio_s03_overlap_assert( $records[ $site_id ]['file_hash'] !== '' && $records[ $site_id ]['backup_hash'] !== '', 'Synthetic source or private backup sentinel is missing.' );
	restore_current_blog();
}
echo wp_json_encode(
	[
		'status' => 'PASS',
		'wordpress' => $GLOBALS['wp_version'],
		'sites' => [ $site_one, $site_two ],
		'overlapping_attachment_id' => $shared_id,
		'queue_prefixes_distinct' => $records[ $site_one ]['prefix'] !== $records[ $site_two ]['prefix'],
		'site_settings_and_metadata_isolated' => true,
		'lock_names_distinct' => true,
		'private_backup_roots_distinct' => true,
		'cross_site_backup_validation_denied' => true,
		'synthetic_source_and_backup_sha256_recorded' => true,
	],
	JSON_PRETTY_PRINT
) . PHP_EOL;
