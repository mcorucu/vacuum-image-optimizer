<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) { throw new RuntimeException( 'A WP-CLI multisite runtime is required.' ); }
require_once ABSPATH . 'wp-admin/includes/plugin.php';
global $wpdb;
$cron = (array) get_option( 'cron', [] ); $event_count = 0;
foreach ( $cron as $hooks ) { if ( is_array( $hooks ) && isset( $hooks['vacimg_cleanup_backups'] ) ) { $event_count += count( (array) $hooks['vacimg_cleanup_backups'] ); } }
$tables = [];
foreach ( [ 'queue', 'stats', 'backups' ] as $suffix ) { $table = $wpdb->prefix . 'vacimg_' . $suffix; $tables[$suffix] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', $table ) ) === 1; }
echo wp_json_encode( [ 'site_id' => get_current_blog_id(), 'prefix' => $wpdb->prefix, 'plugin_active_here' => is_plugin_active( 'vacuum-image-optimizer/vacuum-image-optimizer.php' ), 'cleanup_event_count' => $event_count, 'tables' => $tables, 'db_version' => get_option( 'vacimg_db_version' ), 'settings_exists' => false !== get_option( 'vacimg_settings', false ) ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
