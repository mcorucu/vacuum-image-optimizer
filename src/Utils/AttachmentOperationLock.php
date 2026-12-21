<?php
/**
 * Serializes operations that can replace or create files for one attachment.
 *
 * @package VacuumImageOptimizer\Utils
 */

namespace VacuumImageOptimizer\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Uses a connection-scoped database advisory lock so operations coordinate
 * across PHP workers and application hosts that share the WordPress database.
 */
final class AttachmentOperationLock {

	/**
	 * Locks already acquired by this request, including re-entrant depth.
	 *
	 * @var array<string,int>
	 */
	private static array $held_locks = [];

	/**
	 * Get the stable database lock name for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public static function get_lock_name( int $attachment_id ): string {
		global $wpdb;

		$prefix  = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : (string) $wpdb->base_prefix;
		$blog_id = function_exists( 'get_current_blog_id' ) ? absint( get_current_blog_id() ) : 1;
		return 'vacimg_image_' . md5( $prefix . ':' . $blog_id . ':' . absint( $attachment_id ) );
	}

	/**
	 * Acquire an attachment operation lock.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $timeout_seconds Maximum wait in seconds.
	 * @return bool
	 */
	public static function acquire( int $attachment_id, int $timeout_seconds = 30 ): bool {
		global $wpdb;

		$attachment_id = absint( $attachment_id );
		if ( 0 === $attachment_id ) {
			return false;
		}

		$name = self::get_lock_name( $attachment_id );
		if ( isset( self::$held_locks[ $name ] ) ) {
			++self::$held_locks[ $name ];
			return true;
		}

		// MySQL advisory locks serialize file mutation across independent PHP workers.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A database advisory lock is required for cross-worker serialization.
		$acquired = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, max( 0, $timeout_seconds ) )
		);
		if ( '1' !== (string) $acquired ) {
			return false;
		}

		self::$held_locks[ $name ] = 1;
		return true;
	}

	/**
	 * Release an attachment operation lock acquired by this request.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public static function release( int $attachment_id ): bool {
		global $wpdb;

		$attachment_id = absint( $attachment_id );
		if ( 0 === $attachment_id ) {
			return false;
		}

		$name = self::get_lock_name( $attachment_id );
		if ( ! isset( self::$held_locks[ $name ] ) ) {
			return false;
		}

		--self::$held_locks[ $name ];
		if ( self::$held_locks[ $name ] > 0 ) {
			return true;
		}
		unset( self::$held_locks[ $name ] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the connection-scoped advisory lock acquired above.
		$released = $wpdb->get_var(
			$wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name )
		);

		return '1' === (string) $released;
	}
}
