<?php
/**
 * Read-only inventory of Vacuum Image Optimizer state on all network sites.
 * Run with WP-CLI eval-file against an isolated synthetic multisite fixture.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'A WP-CLI multisite runtime is required.' );
}

$results = array();
$site_ids = get_sites(
	array(
		'network_id' => get_current_network_id(),
		'fields'     => 'ids',
		'number'     => 0,
		'deleted'    => 0,
	)
);
foreach ( $site_ids as $site_id ) {
	switch_to_blog( (int) $site_id );
	global $wpdb;
	$tables = array();
	foreach ( array( 'queue', 'stats', 'backups' ) as $suffix ) {
		$table = $wpdb->prefix . 'vacimg_' . $suffix;
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
				$table
			)
		);
		$tables[ $suffix ] = 1 === $count;
	}
	$results[] = array(
		'blog_id'           => (int) get_current_blog_id(),
		'domain'            => (string) get_site_url(),
		'prefix'            => (string) $wpdb->prefix,
		'tables'            => $tables,
		'db_version'        => (string) get_option( 'vacimg_db_version', '' ),
		'queue_ready'       => (bool) get_option( 'vacimg_queue_table_ready', false ),
		'cleanup_scheduled' => (bool) wp_next_scheduled( 'vacimg_cleanup_backups' ),
	);
	restore_current_blog();
}
echo wp_json_encode( $results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
