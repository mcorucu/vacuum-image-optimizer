<?php
/**
 * Multisite isolation and storage-quota regressions.
 * Run with: wp --url=<site> eval-file tests/multisite.php
 */

use VacuumImageOptimizer\Core\Installer;
use VacuumImageOptimizer\Engine\AVIFGenerator;
use VacuumImageOptimizer\Engine\WebPGenerator;
use VacuumImageOptimizer\Frontend\ResponsiveDerivativeGenerator;
use VacuumImageOptimizer\Queue\QueueManager;
use VacuumImageOptimizer\Settings\CompressionSettings;
use VacuumImageOptimizer\Utils\UploadQuota;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'This suite must run through WP-CLI on a multisite WordPress installation.' );
}

$GLOBALS['vio_ms_pass'] = 0;
$GLOBALS['vio_ms_fail'] = 0;

function vio_ms_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function vio_ms_test( string $name, callable $test ): void {
	global $vio_ms_pass, $vio_ms_fail;
	try {
		$test();
		++$vio_ms_pass;
		echo "PASS: {$name}\n";
	} catch ( Throwable $throwable ) {
		++$vio_ms_fail;
		echo "FAIL: {$name} — {$throwable->getMessage()}\n";
	}
}

function vio_ms_make_attachment( string $label ): int {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) ) {
		throw new RuntimeException( 'WordPress uploads directory is unavailable: ' . $uploads['error'] );
	}
	wp_mkdir_p( $uploads['path'] );
	$path = trailingslashit( $uploads['path'] ) . 'vio-ms-' . sanitize_file_name( $label ) . '-' . wp_generate_password( 8, false, false ) . '.jpg';
	$image = imagecreatetruecolor( 320, 240 );
	if ( false === $image ) {
		throw new RuntimeException( 'GD could not allocate the multisite fixture.' );
	}
	$background = imagecolorallocate( $image, 34, 108, 174 );
	imagefill( $image, 0, 0, $background );
	for ( $x = 0; $x < 320; $x += 8 ) {
		$color = imagecolorallocate( $image, $x % 255, ( $x * 3 ) % 255, ( $x * 7 ) % 255 );
		imageline( $image, $x, 0, 319 - $x, 239, $color );
	}
	$saved = imagejpeg( $image, $path, 95 );
	unset( $image );
	if ( ! $saved || ! is_file( $path ) ) {
		throw new RuntimeException( 'Could not write the multisite JPEG fixture.' );
	}
	$id = wp_insert_attachment(
		[
			'post_mime_type' => 'image/jpeg',
			'post_title'     => 'VIO multisite QA ' . $label,
			'post_status'    => 'inherit',
		],
		$path,
		0,
		true
	);
	if ( is_wp_error( $id ) ) {
		wp_delete_file( $path );
		throw new RuntimeException( 'Could not insert the multisite fixture attachment: ' . $id->get_error_message() );
	}
	update_post_meta( (int) $id, '_vio_ms_fixture', $label );
	$metadata = wp_generate_attachment_metadata( (int) $id, $path );
	if ( ! is_array( $metadata ) ) {
		wp_delete_attachment( (int) $id, true );
		throw new RuntimeException( 'Core could not generate multisite image metadata.' );
	}
	wp_update_attachment_metadata( (int) $id, $metadata );
	$persisted = (array) wp_get_attachment_metadata( (int) $id );
	if ( empty( $persisted['file'] ) || empty( $persisted['width'] ) || empty( $persisted['height'] ) ) {
		wp_delete_attachment( (int) $id, true );
		throw new RuntimeException( 'Core did not persist finalized multisite image metadata.' );
	}
	return (int) $id;
}

function vio_ms_clean_attachment( int $id ): void {
	if ( $id > 0 ) {
		wp_delete_attachment( $id, true );
	}
}

$main_id = 0;
$second_id = 0;
$main_settings = get_option( CompressionSettings::OPTION_NAME, null );
$main_settings_exists = false !== $main_settings;
$previous_quota_setting = get_site_option( 'upload_space_check_disabled', null );
$quota_setting_existed = null !== $previous_quota_setting;
$GLOBALS['vio_ms_quota_setting_existed'] = $quota_setting_existed;
$GLOBALS['vio_ms_previous_quota_setting'] = $previous_quota_setting;

try {
	Installer::maybe_upgrade();
	vio_ms_test( 'network activation creates a queue table for each site with isolated prefixes', static function () use ( &$main_id, &$second_id ) {
		global $wpdb;
		$main_prefix = $wpdb->prefix;
		$main_id = vio_ms_make_attachment( 'main' );
		$main_settings = CompressionSettings::get();
		$main_settings['enable_avif'] = false;
		update_option( CompressionSettings::OPTION_NAME, $main_settings );
		vio_ms_assert( ( new QueueManager() )->add_attachment( $main_id ), 'The primary-site queue rejected its own attachment.' );
		$main_table = $wpdb->prefix . 'vacimg_queue';
		vio_ms_assert( false !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $main_table ) ), 'The primary-site queue table is missing.' );
		$main_queue_rows_before_second_site = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$main_table}" );

		switch_to_blog( 2 );
		Installer::maybe_upgrade();
		$second_id = vio_ms_make_attachment( 'second' );
		$second_settings = CompressionSettings::get();
		$second_settings['enable_avif'] = true;
		update_option( CompressionSettings::OPTION_NAME, $second_settings );
		vio_ms_assert( CompressionSettings::is_avif_enabled(), 'The second site did not read its own AVIF setting.' );
		vio_ms_assert( ( new QueueManager() )->add_attachment( $second_id ), 'The second-site queue rejected its own attachment.' );
		$second_table = $wpdb->prefix . 'vacimg_queue';
		vio_ms_assert( $second_table !== $main_table, 'Both sites resolved to the same queue table prefix.' );
		vio_ms_assert( false !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $second_table ) ), 'The second-site queue table is missing.' );
		vio_ms_assert( 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$second_table} WHERE attachment_id = " . absint( $second_id ) ), 'The second-site queue did not retain its own attachment job.' );
		$second_uploads = wp_upload_dir();
		vio_ms_assert( false !== strpos( wp_normalize_path( (string) get_attached_file( $second_id ) ), '/sites/2/' ), 'The second-site attachment was written outside its site upload directory.' );
		restore_current_blog();

		$main_uploads = wp_upload_dir();
		vio_ms_assert( false === strpos( wp_normalize_path( (string) get_attached_file( $main_id ) ), '/sites/2/' ), 'The primary attachment points into the second site upload directory.' );
		vio_ms_assert( $main_uploads['basedir'] !== $second_uploads['basedir'], 'Two sites share the same upload directory.' );
		vio_ms_assert( ! CompressionSettings::is_avif_enabled(), 'A second-site setting leaked into the primary site.' );
		vio_ms_assert( $main_queue_rows_before_second_site === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$main_table}" ), 'Adding the second-site job changed the primary-site queue.' );
	} );

	vio_ms_test( 'network upload quota refusal preserves originals and reports derivative skips', static function () use ( &$second_id ) {
		global $wpdb;
		switch_to_blog( 2 );
		$settings = CompressionSettings::get();
		$settings['enable_webp'] = true;
		$settings['enable_avif'] = true;
		$settings['enable_backups'] = true;
		$settings['generate_registered_derivatives'] = true;
		update_option( CompressionSettings::OPTION_NAME, $settings );
		update_site_option( 'upload_space_check_disabled', 0 );
		$path = wp_normalize_path( (string) get_attached_file( $second_id ) );
		$before = hash_file( 'sha256', $path );
		$allowed_filter = static function () { return 4; };
		$used_filter = static function () { return 4 - ( 64 / MB_IN_BYTES ); };
		add_filter( 'get_space_allowed', $allowed_filter, 99 );
		add_filter( 'pre_get_space_used', $used_filter, 99 );
		$available = (int) get_upload_space_available();
		vio_ms_assert( $available > 0 && $available <= MB_IN_BYTES, 'The multisite quota fixture did not create near-quota headroom.' );
		vio_ms_assert( UploadQuota::can_write( $available ), 'The quota helper rejected a write that exactly fits the current headroom.' );
		vio_ms_assert( ! UploadQuota::can_write( $available + 1 ), 'The quota helper allowed a write beyond current headroom.' );
		vio_ms_assert( PHP_INT_MAX === UploadQuota::sum_bytes( PHP_INT_MAX, 1 ), 'Quota byte reservations overflowed the integer range.' );

		$webp = ( new WebPGenerator() )->generate( $second_id );
		$avif = ( new AVIFGenerator() )->generate( $second_id );
		$counts = ( new ResponsiveDerivativeGenerator() )->generate( $second_id, (array) wp_get_attachment_metadata( $second_id ) );
		remove_filter( 'get_space_allowed', $allowed_filter, 99 );
		remove_filter( 'pre_get_space_used', $used_filter, 99 );

		vio_ms_assert( false !== strpos( (string) ( $webp['message'] ?? '' ), 'WordPress network upload quota' ), 'WebP did not report its quota refusal clearly.' );
		vio_ms_assert( false !== strpos( (string) ( $avif['message'] ?? '' ), 'WordPress network upload quota' ), 'AVIF did not report its quota refusal clearly.' );
		vio_ms_assert( (int) ( $counts['quota'] ?? 0 ) > 0, 'Responsive derivatives did not record quota-limited outputs.' );
		vio_ms_assert( hash_file( 'sha256', $path ) === $before, 'A quota-limited optimization modified the original.' );
		vio_ms_assert( '' === (string) get_post_meta( $second_id, '_vacimg_backup_path', true ), 'The quota refusal created a backup despite insufficient headroom.' );
		vio_ms_assert( ! file_exists( preg_replace( '/\.jpg$/', '.webp', $path ) ), 'A quota-limited run left a WebP sidecar.' );
		vio_ms_assert( ! file_exists( preg_replace( '/\.jpg$/', '.avif', $path ) ), 'A quota-limited run left an AVIF sidecar.' );
		vio_ms_assert( 'partial' === get_post_meta( $second_id, '_vacimg_delivery_state', true ), 'The attachment did not record partial derivative readiness.' );

		update_site_option( 'upload_space_check_disabled', 1 );
		vio_ms_assert( UploadQuota::can_write( PHP_INT_MAX ), 'The plugin ignored the network quota-disabled setting.' );
		if ( $GLOBALS['vio_ms_quota_setting_existed'] ) {
			update_site_option( 'upload_space_check_disabled', $GLOBALS['vio_ms_previous_quota_setting'] );
		} else {
			delete_site_option( 'upload_space_check_disabled' );
		}
		restore_current_blog();
	} );
} finally {
	if ( is_multisite() && get_current_blog_id() !== 1 ) {
		restore_current_blog();
	}
	if ( $main_id > 0 ) {
		wp_delete_attachment( $main_id, true );
	}
	if ( $second_id > 0 ) {
		switch_to_blog( 2 );
		wp_delete_attachment( $second_id, true );
		restore_current_blog();
	}
	if ( $main_settings_exists ) {
		update_option( CompressionSettings::OPTION_NAME, $main_settings );
	} else {
		delete_option( CompressionSettings::OPTION_NAME );
	}
	if ( $quota_setting_existed ) {
		update_site_option( 'upload_space_check_disabled', $previous_quota_setting );
	} else {
		delete_site_option( 'upload_space_check_disabled' );
	}
}

echo "SUMMARY: {$GLOBALS['vio_ms_pass']} passed, {$GLOBALS['vio_ms_fail']} failed\n";
if ( 0 < $GLOBALS['vio_ms_fail'] ) {
	throw new RuntimeException( 'Multisite QA regressions failed.' );
}
