<?php
/**
 * Verify that a site created after network activation receives isolated plugin state.
 * Run with WP-CLI against an isolated synthetic multisite network.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'A WP-CLI multisite runtime is required.' );
}

$network = get_network();
if ( ! $network instanceof WP_Network ) {
	throw new RuntimeException( 'The current network could not be resolved.' );
}

$slug        = 'vio-s03-' . strtolower( wp_generate_password( 10, false, false ) );
$site_domain = (string) $network->domain;
$site_path   = trailingslashit( (string) $network->path ) . $slug . '/';
if ( is_subdomain_install() ) {
	$site_domain = $slug . '.' . $site_domain;
	$site_path   = '/';
}

$site_id = 0;
try {
	$site_id = wpmu_create_blog( $site_domain, $site_path, 'VIO S03 synthetic site', 1, array(), (int) $network->id );
	if ( is_wp_error( $site_id ) || 0 === (int) $site_id ) {
		throw new RuntimeException( 'WordPress did not create the synthetic site.' );
	}

	$site = get_site( (int) $site_id );
	if ( ! $site instanceof WP_Site ) {
		throw new RuntimeException( 'The created site was not available.' );
	}

	switch_to_blog( (int) $site_id );
	try {
		global $wpdb;
		$tables = array();
		foreach ( array( 'queue', 'stats', 'backups' ) as $suffix ) {
			$table = $wpdb->prefix . 'vacimg_' . $suffix;
			$tables[ $suffix ] = 1 === (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
					$table
				)
			);
		}

		$result = array(
			'site_id'           => get_current_blog_id(),
			'prefix'            => $wpdb->prefix,
			'tables'            => $tables,
			'db_version'        => (string) get_option( 'vacimg_db_version', '' ),
			'queue_ready'       => (bool) get_option( 'vacimg_queue_table_ready', false ),
			'cleanup_scheduled' => (bool) wp_next_scheduled( 'vacimg_cleanup_backups' ),
		);
	} finally {
		restore_current_blog();
	}

	if ( in_array( false, $result['tables'], true ) || '1.2.4' !== $result['db_version'] || ! $result['queue_ready'] || ! $result['cleanup_scheduled'] ) {
		throw new RuntimeException( 'The new site did not receive complete, scheduled plugin state.' );
	}

	echo wp_json_encode( array( 'status' => 'PASS', 'initialized_site' => $result ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
} finally {
	if ( $site_id && ! is_wp_error( $site_id ) && get_site( (int) $site_id ) instanceof WP_Site ) {
		wpmu_delete_blog( (int) $site_id, true );
	}
}
