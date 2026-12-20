<?php
/**
 * Bulk optimization queue manager.
 *
 * @package VacuumImageOptimizer\Queue
 */

namespace VacuumImageOptimizer\Queue;

use VacuumImageOptimizer\Utils\AttachmentOperationLock;
use VacuumImageOptimizer\Utils\ImageFormat;

defined( 'ABSPATH' ) || exit;

/**
 * Manages queue records, queue state, scans, and statistics.
 */
class QueueManager {

	/**
	 * Valid queue statuses.
	 *
	 * @var array<int, string>
	 */
	private const STATUSES = [ 'pending', 'processing', 'completed', 'failed' ];

	/**
	 * Valid queue states.
	 *
	 * @var array<int, string>
	 */
	private const STATES = [ 'idle', 'running', 'paused' ];

	/**
	 * Queue state option key.
	 *
	 * @var string
	 */
	private const OPTION_QUEUE_STATE = 'vacimg_queue_state';

	/** Last attachment safely completed or failed in a batch. */
	private const OPTION_LAST_PROCESSED_ID = 'vacimg_queue_last_processed_id';

	/** Timestamp for the current or most recent queue run. */
	private const OPTION_STARTED_AT = 'vacimg_queue_started_at';

	/** Count from the latest library scan for clear bulk progress feedback. */
	private const OPTION_LAST_SCAN_COUNT = 'vacimg_queue_last_scan_count';

	/**
	 * Fallback maximum retry attempts when no constant is defined.
	 *
	 * @var int
	 */
	private const DEFAULT_MAX_ATTEMPTS = 3;

	/**
	 * Get the maximum number of attempts a job may accumulate.
	 *
	 * @return int
	 */
	public function get_max_attempts(): int {
		$max = defined( 'VACIMG_MAX_RETRIES' ) ? (int) VACIMG_MAX_RETRIES : self::DEFAULT_MAX_ATTEMPTS;

		return max( 1, $max );
	}

	/**
	 * Get the queue table name.
	 *
	 * @return string
	 */
	public function get_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'vacimg_queue';
	}

	/**
	 * Get the queue table name escaped for direct SQL interpolation.
	 *
	 * @return string
	 */
	private function get_escaped_table_name(): string {
		return esc_sql( $this->get_table_name() );
	}

	/**
	 * Add an attachment to the queue.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function add_attachment( int $attachment_id, bool $allow_optimized = false ): bool {
		global $wpdb;

		$attachment_id = absint( $attachment_id );
		if ( ! $this->is_valid_attachment( $attachment_id, $allow_optimized ) ) {
			return false;
		}

		$lock_name = 'vacimg_queue_' . md5( $wpdb->prefix . ':' . $attachment_id );
		$locked    = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock_name, 5 ) );
		if ( '1' !== (string) $locked ) {
			return false;
		}

		try {
			if ( $this->has_queue_entry( $attachment_id ) ) {
				return false;
			}

			$inserted = $wpdb->insert(
				$this->get_escaped_table_name(),
				[
					'attachment_id' => $attachment_id,
					'status'        => 'pending',
					'created_at'    => current_time( 'mysql' ),
					'started_at'    => null,
					'completed_at'  => null,
					'attempts'      => 0,
					'error_message' => null,
				],
				[ '%d', '%s', '%s', '%s', '%s', '%d', '%s' ]
			);

			return false !== $inserted;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) );
		}
	}

	/**
	 * Remove an attachment from the queue.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function remove_attachment( int $attachment_id ): bool {
		global $wpdb;

		$deleted = $wpdb->delete(
			$this->get_escaped_table_name(),
			[ 'attachment_id' => absint( $attachment_id ) ],
			[ '%d' ]
		);

		return false !== $deleted;
	}

	/**
	 * Remove a queued attachment only when it has not started processing.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function remove_pending_attachment( int $attachment_id ): bool {
		global $wpdb;

		$deleted = $wpdb->delete(
			$this->get_escaped_table_name(),
			[
				'attachment_id' => absint( $attachment_id ),
				'status'        => 'pending',
			],
			[ '%d', '%s' ]
		);

		return false !== $deleted;
	}

	/**
	 * Get pending queue jobs.
	 *
	 * @param int $limit Maximum jobs to fetch.
	 * @return array<int, object>
	 */
	public function get_pending_jobs( int $limit = 10 ): array {
		return $this->get_jobs_by_status( 'pending', $limit );
	}

	/**
	 * Get failed queue jobs.
	 *
	 * @param int $limit Maximum jobs to fetch.
	 * @return array<int, object>
	 */
	public function get_failed_jobs( int $limit = 20 ): array {
		return $this->get_jobs_by_status( 'failed', $limit );
	}

	/**
	 * Get completed queue jobs.
	 *
	 * @param int $limit Maximum jobs to fetch.
	 * @return array<int, object>
	 */
	public function get_completed_jobs( int $limit = 20 ): array {
		return $this->get_jobs_by_status( 'completed', $limit );
	}

	/**
	 * Get recent queue jobs across all statuses.
	 *
	 * @param int $limit Maximum jobs to fetch.
	 * @return array<int, object>
	 */
	public function get_recent_jobs( int $limit = 5 ): array {
		global $wpdb;

		$limit = max( 1, min( 20, absint( $limit ) ) );
		$table = $this->get_escaped_table_name();
		$jobs  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY COALESCE(completed_at, started_at, created_at) DESC, id DESC LIMIT %d",
				$limit
			)
		);

		return is_array( $jobs ) ? $jobs : [];
	}

	/**
	 * Get queue statistics.
	 *
	 * @return array<string, int|string>
	 */
	public function get_statistics(): array {
		global $wpdb;

		$stats = [
			'total'      => 0,
			'pending'    => 0,
			'processing' => 0,
			'completed'  => 0,
			'failed'     => 0,
			'state'      => $this->get_queue_state(),
			'last_processed_id' => absint( get_option( self::OPTION_LAST_PROCESSED_ID, 0 ) ),
			'batch_size' => defined( 'VACIMG_QUEUE_BATCH_SIZE' ) ? absint( VACIMG_QUEUE_BATCH_SIZE ) : 10,
			'elapsed'    => $this->get_elapsed_seconds(),
			'scanned'    => absint( get_option( self::OPTION_LAST_SCAN_COUNT, 0 ) ),
		];

		$table = $this->get_escaped_table_name();
		$rows  = $wpdb->get_results(
			"SELECT status, COUNT(*) AS count FROM {$table} GROUP BY status",
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$status = isset( $row['status'] ) ? sanitize_key( (string) $row['status'] ) : '';
			if ( in_array( $status, self::STATUSES, true ) ) {
				$stats[ $status ] = absint( $row['count'] ?? 0 );
			}
		}

		$stats['total'] = absint( $stats['pending'] ) + absint( $stats['processing'] ) + absint( $stats['completed'] ) + absint( $stats['failed'] );
		$stats['remaining'] = absint( $stats['pending'] ) + absint( $stats['processing'] );

		return $stats;
	}

	/**
	 * Scan the Media Library and queue eligible attachments.
	 *
	 * @return array<string, int>
	 */
	public function scan_library( bool $include_optimized = false ): array {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_type = %s AND post_status != %s
				AND post_mime_type IN ( 'image/jpeg', 'image/png', 'image/webp' )",
				'attachment',
				'trash'
			)
		);

		$added   = 0;
		$skipped = 0;

		foreach ( (array) $ids as $id ) {
			$attachment_id = absint( $id );
			$is_optimized  = 'optimized' === (string) get_post_meta( $attachment_id, '_vacimg_status', true );

			if ( ! $include_optimized && $is_optimized ) {
				continue;
			}
			if ( ! ImageFormat::is_supported_source_attachment( $attachment_id ) ) {
				update_post_meta( $attachment_id, '_vacimg_status', 'skipped' );
				update_post_meta( $attachment_id, '_vacimg_error_message', ImageFormat::get_skip_reason( $attachment_id ) );
				$skipped++;
				continue;
			}

			if ( $include_optimized ) {
				$this->remove_terminal_entry( $attachment_id );
			}

			if ( $this->add_attachment( $attachment_id, $include_optimized ) ) {
				$added++;
			} else {
				$skipped++;
			}
		}

		$scanned = count( (array) $ids );
		update_option( self::OPTION_LAST_SCAN_COUNT, $scanned );

		return [
			'added'   => $added,
			'skipped' => $skipped,
			'scanned' => $scanned,
		];
	}

	/** Remove only terminal queue records before a deliberate all-images rescan. */
	private function remove_terminal_entry( int $attachment_id ): void {
		global $wpdb;

		$table = $this->get_escaped_table_name();
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE attachment_id = %d AND status IN ( 'completed', 'failed' )",
				absint( $attachment_id )
			)
		);
	}

	/** Requeue failed jobs that still have attempts remaining. */
	public function retry_failed_jobs(): int {
		global $wpdb;

		$table = $this->get_escaped_table_name();
		$max_attempts = $this->get_max_attempts();
		// This custom queue table has no WordPress object-cache layer; its table name is escaped and values are bound.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$attachment_ids = $wpdb->get_col(
			$wpdb->prepare(
				// The table name comes from get_escaped_table_name(); data values use placeholders.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT attachment_id FROM {$table} WHERE status = %s AND attempts < %d",
				'failed',
				$max_attempts
			)
		);
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, started_at = NULL, completed_at = NULL, error_message = NULL
				WHERE status = %s AND attempts < %d",
				'pending',
				'failed',
				$max_attempts
			)
		);

		if ( is_int( $updated ) && $updated > 0 ) {
			$this->reset_auto_status_for_retry( is_array( $attachment_ids ) ? $attachment_ids : [] );
		}

		return is_int( $updated ) ? max( 0, $updated ) : 0;
	}

	/** Clear terminal failure records without changing attachment metadata or files. */
	public function clear_failed_jobs(): int {
		global $wpdb;

		$table = $this->get_escaped_table_name();
		$deleted = $wpdb->query( "DELETE FROM {$table} WHERE status = 'failed'" );

		return is_int( $deleted ) ? max( 0, $deleted ) : 0;
	}

	/** Stop the run and remove only work that has not started yet. */
	public function cancel_queue(): int {
		global $wpdb;

		$this->reset_processing_jobs();
		$table = $this->get_escaped_table_name();
		$deleted = $wpdb->query( "DELETE FROM {$table} WHERE status = 'pending'" );
		$this->set_queue_state( 'idle' );

		return is_int( $deleted ) ? max( 0, $deleted ) : 0;
	}

	/**
	 * Retry a failed queue job.
	 *
	 * @param int $queue_id Queue row ID.
	 * @return bool
	 */
	public function retry_job( int $queue_id ): bool {
		global $wpdb;

		// Conditional reset: only failed jobs that have not exhausted their retry
		// budget become pending again. Jobs at the limit stay failed.
		$table = $this->get_escaped_table_name();
		$max_attempts = $this->get_max_attempts();
		$attachment_id = absint(
			// The custom queue table is uncached; the table name is escaped and data values are bound.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->get_var(
				$wpdb->prepare(
					// The table name comes from get_escaped_table_name(); data values use placeholders.
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT attachment_id FROM {$table} WHERE id = %d AND status = %s AND attempts < %d",
					absint( $queue_id ),
					'failed',
					$max_attempts
				)
			)
		);
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				SET status = %s, started_at = NULL, completed_at = NULL, error_message = NULL
				WHERE id = %d AND status = %s AND attempts < %d",
				'pending',
				absint( $queue_id ),
				'failed',
				$max_attempts
			)
		);

		if ( is_int( $affected ) && $affected > 0 ) {
			$this->reset_auto_status_for_retry( [ $attachment_id ] );
			return true;
		}

		return false;
	}

	/** Reset failed automatic-upload state when a retry is accepted. */
	private function reset_auto_status_for_retry( array $attachment_ids ): void {
		foreach ( array_unique( array_map( 'absint', $attachment_ids ) ) as $attachment_id ) {
			if ( $attachment_id > 0 && 'failed' === (string) get_post_meta( $attachment_id, '_vacimg_auto_status', true ) ) {
				update_post_meta( $attachment_id, '_vacimg_auto_status', 'pending' );
			}
		}
	}

	/**
	 * Whether a failed job has exhausted its retry budget.
	 *
	 * @param int $queue_id Queue row ID.
	 * @return bool
	 */
	public function is_retry_exhausted( int $queue_id ): bool {
		global $wpdb;

		$table    = $this->get_escaped_table_name();
		$attempts = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT attempts FROM {$table} WHERE id = %d",
				absint( $queue_id )
			)
		);

		if ( null === $attempts ) {
			return false;
		}

		return absint( $attempts ) >= $this->get_max_attempts();
	}

	/**
	 * Atomically claim a pending job for processing.
	 *
	 * The status transition is conditional on the row still being "pending", so
	 * two concurrent batch requests can never both claim the same job — only the
	 * first UPDATE matches a pending row and the loser is skipped. This is the
	 * race-safe replacement for mark_processing() in the batch processor.
	 *
	 * @param int $queue_id Queue row ID.
	 * @return bool True when this caller won the claim.
	 */
	public function claim_job( int $queue_id ): bool {
		global $wpdb;

		$table    = $this->get_escaped_table_name();
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				SET status = %s, started_at = %s, completed_at = NULL
				WHERE id = %d AND status = %s",
				'processing',
				current_time( 'mysql' ),
				absint( $queue_id ),
				'pending'
			)
		);

		return is_int( $affected ) && $affected > 0;
	}

	/**
	 * Mark a queue job as processing.
	 *
	 * @param int $queue_id Queue row ID.
	 * @return bool
	 */
	public function mark_processing( int $queue_id ): bool {
		global $wpdb;

		$updated = $wpdb->update(
			$this->get_escaped_table_name(),
			[
				'status'       => 'processing',
				'started_at'   => current_time( 'mysql' ),
				'completed_at' => null,
			],
			[ 'id' => absint( $queue_id ) ],
			[ '%s', '%s', '%s' ],
			[ '%d' ]
		);

		return false !== $updated;
	}

	/**
	 * Mark a queue job as completed.
	 *
	 * @param int $queue_id Queue row ID.
	 * @return bool
	 */
	public function mark_completed( int $queue_id ): bool {
		global $wpdb;

		$updated = $wpdb->update(
			$this->get_escaped_table_name(),
			[
				'status'        => 'completed',
				'completed_at'  => current_time( 'mysql' ),
				'error_message' => null,
			],
			[ 'id' => absint( $queue_id ) ],
			[ '%s', '%s', '%s' ],
			[ '%d' ]
		);

		if ( false !== $updated ) {
			$this->store_last_processed_id( $queue_id );
		}

		return false !== $updated;
	}

	/**
	 * Mark a queue job as failed and increment attempts.
	 *
	 * @param int    $queue_id Queue row ID.
	 * @param string $message Error message.
	 * @return bool
	 */
	public function mark_failed( int $queue_id, string $message ): bool {
		global $wpdb;

		$table   = $this->get_escaped_table_name();
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				SET status = %s, completed_at = %s, attempts = attempts + 1, error_message = %s
				WHERE id = %d",
				'failed',
				current_time( 'mysql' ),
				sanitize_text_field( $message ),
				absint( $queue_id )
			)
		);

		if ( false !== $updated ) {
			$this->store_last_processed_id( $queue_id );
		}

		return false !== $updated;
	}

	/**
	 * Requeue processing jobs abandoned beyond the stale-worker safety window.
	 *
	 * The per-attachment database lock protects a worker that is still active.
	 * The conditional update also checks the original start time so a row that
	 * changed after selection cannot be reset by this recovery pass.
	 *
	 * @param int $stale_after_seconds Minimum age before a processing row is examined.
	 * @param int $limit               Maximum rows to examine in one pass.
	 * @return int Number of jobs returned to pending.
	 */
	public function recover_stale_jobs( int $stale_after_seconds = 900, int $limit = 50 ): int {
		global $wpdb;

		$stale_after_seconds = max( 60, min( 86400, absint( $stale_after_seconds ) ) );
		$limit               = max( 1, min( 100, absint( $limit ) ) );
		$table               = $this->get_escaped_table_name();
		$jobs                = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, attachment_id, started_at
				FROM %i
				WHERE status = %s
					AND started_at IS NOT NULL
					AND started_at < DATE_SUB( %s, INTERVAL %d SECOND )
				ORDER BY started_at ASC, id ASC
				LIMIT %d',
				$table,
				'processing',
				current_time( 'mysql' ),
				$stale_after_seconds,
				$limit
			)
		);

		if ( ! is_array( $jobs ) ) {
			return 0;
		}

		$recovered = 0;
		foreach ( $jobs as $job ) {
			$queue_id      = absint( $job->id ?? 0 );
			$attachment_id = absint( $job->attachment_id ?? 0 );
			$started_at    = isset( $job->started_at ) ? (string) $job->started_at : '';

			if ( 0 === $queue_id || 0 === $attachment_id || '' === $started_at ) {
				continue;
			}

			if ( ! AttachmentOperationLock::acquire( $attachment_id, 0 ) ) {
				continue;
			}

			try {
				$updated = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i
						SET status = %s, started_at = NULL
						WHERE id = %d
							AND attachment_id = %d
							AND status = %s
							AND started_at = %s',
						$table,
						'pending',
						$queue_id,
						$attachment_id,
						'processing',
						$started_at
					)
				);
			} finally {
				AttachmentOperationLock::release( $attachment_id );
			}

			if ( 1 === $updated ) {
				++$recovered;
			}
		}

		return $recovered;
	}

	/**
	 * Reset stale processing rows to pending.
	 *
	 * @return void
	 */
	public function reset_processing_jobs(): void {
		global $wpdb;

		$wpdb->update(
			$this->get_escaped_table_name(),
			[
				'status'     => 'pending',
				'started_at' => null,
			],
			[ 'status' => 'processing' ],
			[ '%s', '%s' ],
			[ '%s' ]
		);
	}

	/**
	 * Get the queue state.
	 *
	 * @return string
	 */
	public function get_queue_state(): string {
		$state = sanitize_key( (string) get_option( self::OPTION_QUEUE_STATE, 'idle' ) );

		return in_array( $state, self::STATES, true ) ? $state : 'idle';
	}

	/**
	 * Set the queue state.
	 *
	 * @param string $state Queue state.
	 * @return bool
	 */
	public function set_queue_state( string $state ): bool {
		$state = sanitize_key( $state );
		if ( ! in_array( $state, self::STATES, true ) ) {
			return false;
		}

		return update_option( self::OPTION_QUEUE_STATE, $state );
	}

	/** Start or resume the queue while keeping an elapsed-time reference. */
	public function start_queue(): void {
		if ( 0 === absint( get_option( self::OPTION_STARTED_AT, 0 ) ) || 'idle' === $this->get_queue_state() ) {
			update_option( self::OPTION_STARTED_AT, time() );
		}

		$this->set_queue_state( 'running' );
	}

	/**
	 * Check whether an attachment is valid and queue-eligible.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_valid_attachment( int $attachment_id, bool $allow_optimized = false ): bool {
		$attachment_id = absint( $attachment_id );
		if ( 0 === $attachment_id ) {
			return false;
		}

		$post = get_post( $attachment_id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || 'trash' === $post->post_status ) {
			return false;
		}

		if ( ! ImageFormat::is_supported_source_attachment( $attachment_id ) ) {
			return false;
		}

		return $allow_optimized || 'optimized' !== (string) get_post_meta( $attachment_id, '_vacimg_status', true );
	}

	/**
	 * Check whether an attachment is already in the queue.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool
	 */
	private function has_queue_entry( int $attachment_id ): bool {
		global $wpdb;

		$table = $this->get_escaped_table_name();
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d AND status IN ( 'pending', 'processing', 'completed', 'failed' )",
				absint( $attachment_id )
			)
		);

		return absint( $count ) > 0;
	}

	/**
	 * Get queue jobs by status.
	 *
	 * @param string $status Queue status.
	 * @param int    $limit Maximum jobs to fetch.
	 * @return array<int, object>
	 */
	private function get_jobs_by_status( string $status, int $limit ): array {
		global $wpdb;

		$status = sanitize_key( $status );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return [];
		}

		$limit = max( 1, min( 100, absint( $limit ) ) );

		$table = $this->get_escaped_table_name();
		$jobs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = %s ORDER BY created_at ASC, id ASC LIMIT %d",
				$status,
				$limit
			)
		);

		return is_array( $jobs ) ? $jobs : [];
	}

	/** Store the attachment ID associated with a completed terminal job. */
	private function store_last_processed_id( int $queue_id ): void {
		global $wpdb;

		$table = $this->get_escaped_table_name();
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT attachment_id FROM {$table} WHERE id = %d", absint( $queue_id ) ) );
		if ( is_numeric( $id ) ) {
			update_option( self::OPTION_LAST_PROCESSED_ID, absint( $id ) );
		}
	}

	/** Get elapsed queue run time without exposing server timestamps. */
	private function get_elapsed_seconds(): int {
		$started_at = absint( get_option( self::OPTION_STARTED_AT, 0 ) );
		return $started_at > 0 ? max( 0, time() - $started_at ) : 0;
	}
}
