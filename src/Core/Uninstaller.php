<?php
/**
 * Plugin deactivation handler.
 *
 * @package VacuumImageOptimizer\Core
 */

namespace VacuumImageOptimizer\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin deactivation.
 */
class Uninstaller {

	/**
	 * Deactivate the plugin.
	 *
	 * @param bool $network_wide Whether the plugin is deactivated network-wide.
	 * @return void
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			self::clear_cron();
			return;
		}

		$site_ids = get_sites(
			array(
				'network_id' => get_current_network_id(),
				'fields'     => 'ids',
				'number'     => 0,
				'deleted'    => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			$blog_id = absint( $site_id );
			if ( 0 === $blog_id ) {
				continue;
			}

			$switched = get_current_blog_id() !== $blog_id;
			if ( $switched ) {
				switch_to_blog( $blog_id );
			}

			try {
				self::clear_cron();
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * Remove this plugin's site-specific database tables when WordPress deletes a site.
	 *
	 * WordPress drops core blog tables during site uninitialization, but custom plugin
	 * tables are not included in that list. Private backup files are intentionally kept.
	 *
	 * @param \WP_Site $site Site being removed from the network.
	 * @return void
	 */
	public static function uninitialize_site( \WP_Site $site ): void {
		if ( ! is_multisite() || empty( $site->blog_id ) ) {
			return;
		}

		global $wpdb;
		$prefix = $wpdb->get_blog_prefix( absint( $site->blog_id ) );
		$tables = array(
			$prefix . 'vacimg_queue',
			$prefix . 'vacimg_stats',
			$prefix . 'vacimg_backups',
			$prefix . 'vio_queue',
			$prefix . 'vio_stats',
			$prefix . 'vio_backups',
		);

		// This DDL uses the current site's prefix and fixed plugin-owned table suffixes.
		// Caching does not apply to a table drop.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( $tables as $table ) {
			$table = esc_sql( $table );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Clear scheduled cron events.
	 *
	 * @return void
	 */
	private static function clear_cron(): void {
		$timestamp = wp_next_scheduled( 'vacimg_cleanup_backups' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'vacimg_cleanup_backups' );
		}
	}
}
