<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) { throw new RuntimeException( 'A WP-CLI multisite runtime is required.' ); }
use VacuumImageOptimizer\Core\Installer;
$original_blog = get_current_blog_id(); Installer::activate( true ); Installer::activate( true ); $results = [];
$site_ids = get_sites( [ 'network_id' => get_current_network_id(), 'fields' => 'ids', 'number' => 0, 'deleted' => 0 ] );
foreach ( $site_ids as $site_id ) { switch_to_blog( (int) $site_id ); try {
Installer::maybe_upgrade(); Installer::maybe_upgrade(); $cron = (array) get_option( 'cron', [] ); $count = 0;
foreach ( $cron as $hooks ) { if ( is_array( $hooks ) && isset( $hooks['vacimg_cleanup_backups'] ) ) { $count += count( (array) $hooks['vacimg_cleanup_backups'] ); } }
global $wpdb; $tables = [];
foreach ( [ 'queue', 'stats', 'backups' ] as $suffix ) { $table = $wpdb->prefix . 'vacimg_' . $suffix; $tables[$suffix] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $table ) ) === 1; }
$results[] = [ 'site_id' => get_current_blog_id(), 'prefix' => $wpdb->prefix, 'cleanup_event_count' => $count, 'tables' => $tables, 'db_version' => get_option( 'vacimg_db_version' ) ];
} finally { restore_current_blog(); } }
if ( get_current_blog_id() !== $original_blog ) { throw new RuntimeException( 'WordPress blog context was not restored.' ); }
$failed = array_filter( $results, static function ( $row ) { return 1 !== $row['cleanup_event_count'] || in_array( false, $row['tables'], true ) || '1.2.4' !== (string) $row['db_version']; } );
if ( ! empty( $failed ) ) { throw new RuntimeException( 'Repeated initialization was not idempotent.' ); }
echo wp_json_encode( [ 'status' => 'PASS', 'site_count' => count( $results ), 'current_blog_restored' => true, 'results' => $results ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
