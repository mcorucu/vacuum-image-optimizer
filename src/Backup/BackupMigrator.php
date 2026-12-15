<?php
/**
 * Migrates legacy uploads-based backups into private storage.
 *
 * @package VacuumImageOptimizer\Backup
 */

namespace VacuumImageOptimizer\Backup;

use VacuumImageOptimizer\Utils\AttachmentOperationLock;

defined( 'ABSPATH' ) || exit;

/**
 * Copies legacy backups, verifies them, updates metadata, then removes old copies.
 */
class BackupMigrator {

	/**
	 * Per-site cursor used for bounded admin migration batches.
	 *
	 * @var string
	 */
	private const CURSOR_OPTION = 'vacimg_backup_migration_cursor';

	/**
	 * Result summary option.
	 *
	 * @var string
	 */
	private const LAST_RUN_OPTION = 'vacimg_backup_migration_last_run';

	/**
	 * Backup manager.
	 *
	 * @var BackupManager
	 */
	private BackupManager $backup_manager;

	/**
	 * Constructor.
	 *
	 * @param BackupManager|null $backup_manager Optional manager.
	 */
	public function __construct( ?BackupManager $backup_manager = null ) {
		$this->backup_manager = $backup_manager ?? new BackupManager();
	}

	/**
	 * Migrate one attachment's recorded legacy backup, if present.
	 *
	 * Callers performing an attachment operation already hold its operation
	 * lock. The admin batch runner acquires the same lock before calling here.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, bool|string>
	 */
	public function migrate_attachment( int $attachment_id ): array {
		$attachment_id = absint( $attachment_id );
		$legacy_path   = get_post_meta( $attachment_id, '_vacimg_backup_path', true );
		$legacy_path   = is_string( $legacy_path ) ? wp_normalize_path( $legacy_path ) : '';

		if ( 0 === $attachment_id || '' === $legacy_path ) {
			return array(
				'ok'      => true,
				'status'  => 'none',
				'message' => '',
			);
		}

		if ( $this->backup_manager->is_valid_backup_path( $legacy_path ) ) {
			if ( ! $this->backup_manager->is_attachment_backup_path( $legacy_path, $attachment_id ) ) {
				return array(
					'ok'      => false,
					'status'  => 'attachment-mismatch',
					'message' => __( 'The private backup belongs to a different attachment. The original image was not changed.', 'vacuum-image-optimizer' ),
				);
			}
			$this->finish_preserved_legacy_copy( $attachment_id, $legacy_path );
			return array(
				'ok'      => true,
				'status'  => 'private',
				'message' => '',
			);
		}

		if ( ! $this->backup_manager->is_legacy_backup_path( $legacy_path ) ) {
			return array(
				'ok'      => false,
				'status'  => 'unsafe',
				'message' => __( 'The recorded backup path is unsafe. The original image was not changed.', 'vacuum-image-optimizer' ),
			);
		}

		if ( ! $this->backup_manager->is_backup_directory_writable() ) {
			return array(
				'ok'      => false,
				'status'  => 'storage-unavailable',
				'message' => $this->backup_manager->get_storage_diagnostic(),
			);
		}

		$post = get_post( $attachment_id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return array(
				'ok'      => false,
				'status'  => 'attachment-missing',
				'message' => __( 'The backup is not attached to a valid media item. The original image was not changed.', 'vacuum-image-optimizer' ),
			);
		}

		$source_file    = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$source_name    = sanitize_file_name( wp_basename( $source_file ) );
		$backup_name    = sanitize_file_name( wp_basename( $legacy_path ) );
		$source_stem    = pathinfo( $source_name, PATHINFO_FILENAME );
		$source_ext     = pathinfo( $source_name, PATHINFO_EXTENSION );
		$backup_pattern = '#^' . preg_quote( $source_stem, '#' ) . '(?:-[1-9][0-9]*)?\\.' . preg_quote( $source_ext, '#' ) . '$#i';
		if ( '' === $source_stem || '' === $source_ext || ! preg_match( $backup_pattern, $backup_name ) ) {
			return array(
				'ok'      => false,
				'status'  => 'attachment-mismatch',
				'message' => __( 'The legacy backup filename does not match this attachment. The backup was preserved.', 'vacuum-image-optimizer' ),
			);
		}

		// The old layout mirrored the upload's relative directory, or used the
		// attachment ID when the source was outside the uploads base.
		$uploads       = wp_get_upload_dir();
		$uploads_base  = isset( $uploads['basedir'] ) ? trailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) ) : '';
		$attached_path = get_attached_file( $attachment_id );
		$attached_path = is_string( $attached_path ) ? wp_normalize_path( $attached_path ) : '';
		$legacy_root   = trailingslashit( $this->backup_manager->get_legacy_backup_directory() );
		$legacy_dir    = wp_normalize_path( dirname( $legacy_path ) );
		$expected_dir  = $legacy_root . $attachment_id;
		if ( '' !== $uploads_base && 0 === strpos( $attached_path, $uploads_base ) ) {
			$relative = substr( $attached_path, strlen( $uploads_base ) );
			$parts    = array_filter( array_map( 'sanitize_file_name', explode( '/', $relative ) ) );
			if ( ! empty( $parts ) ) {
				$expected_dir = wp_normalize_path( dirname( $legacy_root . implode( '/', $parts ) ) );
			}
		}
		if ( $legacy_dir !== $expected_dir && $legacy_dir !== wp_normalize_path( $legacy_root . $attachment_id ) ) {
			return array(
				'ok'      => false,
				'status'  => 'attachment-mismatch',
				'message' => __( 'The legacy backup directory does not match this attachment. The backup was preserved.', 'vacuum-image-optimizer' ),
			);
		}

		$legacy_hash = hash_file( 'sha256', $legacy_path );
		if ( ! is_string( $legacy_hash ) || '' === $legacy_hash ) {
			return array(
				'ok'      => false,
				'status'  => 'unreadable',
				'message' => __( 'The legacy backup could not be verified and was preserved. The original image was not changed.', 'vacuum-image-optimizer' ),
			);
		}

		$recorded_hash = (string) get_post_meta( $attachment_id, '_vacimg_backup_source_hash', true );
		if ( '' !== $recorded_hash && ! hash_equals( $recorded_hash, $legacy_hash ) ) {
			return array(
				'ok'      => false,
				'status'  => 'checksum-mismatch',
				'message' => __( 'The legacy backup checksum does not match its record. The backup was preserved and the original image was not changed.', 'vacuum-image-optimizer' ),
			);
		}

		$backup_mime = wp_get_image_mime( $legacy_path );
		$post_mime   = sanitize_mime_type( (string) get_post_mime_type( $attachment_id ) );
		if ( ! is_string( $backup_mime ) || '' === $backup_mime || $backup_mime !== $post_mime ) {
			return array(
				'ok'      => false,
				'status'  => 'mime-mismatch',
				'message' => __( 'The legacy backup does not match the attachment image type. It was preserved and the original image was not changed.', 'vacuum-image-optimizer' ),
			);
		}

		$destination = $this->backup_manager->create_backup_path( $attachment_id, $legacy_path );
		if ( '' === $destination ) {
			return array(
				'ok'      => false,
				'status'  => 'storage-unavailable',
				'message' => $this->backup_manager->get_storage_diagnostic(),
			);
		}

		$destination = $this->resolve_destination_collision( $destination, $legacy_hash );
		if ( '' === $destination || ! $this->backup_manager->is_valid_backup_path( $destination ) ) {
			return array(
				'ok'      => false,
				'status'  => 'destination-unsafe',
				'message' => __( 'A safe private backup destination could not be established. The legacy backup was preserved.', 'vacuum-image-optimizer' ),
			);
		}

		if ( ! is_file( $destination ) ) {
			$temp_path  = $destination . '.migrating-' . wp_generate_password( 20, false, false ) . '.tmp';
			$filesystem = $this->backup_manager->get_filesystem();
			if ( $filesystem->exists( $temp_path ) || ! $filesystem->copy( $legacy_path, $temp_path, false, 0600 ) ) {
				return array(
					'ok'      => false,
					'status'  => 'copy-failed',
					'message' => __( 'The legacy backup could not be copied safely and was preserved.', 'vacuum-image-optimizer' ),
				);
			}

			if ( ( DIRECTORY_SEPARATOR !== '\\' && ! $filesystem->chmod( $temp_path, 0600 ) ) || ! $this->backup_manager->is_valid_backup_path( $temp_path ) ) {
				$filesystem->delete( $temp_path );
				return array(
					'ok'      => false,
					'status'  => 'copy-failed',
					'message' => __( 'The legacy backup could not be copied safely and was preserved.', 'vacuum-image-optimizer' ),
				);
			}
			$temp_hash = hash_file( 'sha256', $temp_path );
			$temp_mime = wp_get_image_mime( $temp_path );
			if ( ! is_string( $temp_hash ) || ! hash_equals( $legacy_hash, $temp_hash ) || $temp_mime !== $backup_mime ) {
				$filesystem->delete( $temp_path );
				return array(
					'ok'      => false,
					'status'  => 'copy-verification-failed',
					'message' => __( 'The private backup copy failed verification. The legacy backup was preserved.', 'vacuum-image-optimizer' ),
				);
			}

			if ( $filesystem->exists( $destination ) || ! $filesystem->move( $temp_path, $destination, false ) ) {
				$filesystem->delete( $temp_path );
				return array(
					'ok'      => false,
					'status'  => 'destination-race',
					'message' => __( 'The private backup destination changed during migration. The legacy backup was preserved.', 'vacuum-image-optimizer' ),
				);
			}
			clearstatcache( true, $destination );
		}

		$destination_hash = hash_file( 'sha256', $destination );
		if ( ! is_string( $destination_hash ) || ! hash_equals( $legacy_hash, $destination_hash ) || wp_get_image_mime( $destination ) !== $backup_mime ) {
			return array(
				'ok'      => false,
				'status'  => 'destination-verification-failed',
				'message' => __( 'The private backup destination failed verification. The legacy backup was preserved.', 'vacuum-image-optimizer' ),
			);
		}

		// Record the old location first so an interrupted update can be resumed.
		update_post_meta( $attachment_id, '_vacimg_backup_legacy_path', $legacy_path );
		update_post_meta( $attachment_id, '_vacimg_backup_path', wp_normalize_path( $destination ) );
		update_post_meta( $attachment_id, '_vacimg_backup_source_hash', $legacy_hash );

		$stored_path = get_post_meta( $attachment_id, '_vacimg_backup_path', true );
		if ( ! is_string( $stored_path ) || wp_normalize_path( $stored_path ) !== wp_normalize_path( $destination ) || ! $this->backup_manager->is_valid_backup_path( $stored_path ) ) {
			return array(
				'ok'      => false,
				'status'  => 'metadata-update-failed',
				'message' => __( 'The private backup was verified but its registry update did not complete. Both copies were preserved for recovery.', 'vacuum-image-optimizer' ),
			);
		}

		$this->finish_preserved_legacy_copy( $attachment_id, $destination );
		$remaining_legacy = get_post_meta( $attachment_id, '_vacimg_backup_legacy_path', true );
		return array(
			'ok'      => true,
			'status'  => is_string( $remaining_legacy ) && '' !== $remaining_legacy ? 'private-with-legacy-copy' : 'migrated',
			'message' => '',
		);
	}

	/**
	 * Migrate a bounded batch during administrator requests.
	 *
	 * @return array<string, int|bool>
	 */
	public function run_batch(): array {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return array(
				'processed'   => 0,
				'migrated'    => 0,
				'failed'      => 0,
				'unavailable' => false,
			);
		}

		if ( ! $this->backup_manager->is_backup_directory_writable() ) {
			return array(
				'processed'   => 0,
				'migrated'    => 0,
				'failed'      => 0,
				'unavailable' => true,
			);
		}

		$limit  = defined( 'VACIMG_BACKUP_MIGRATION_BATCH' ) ? max( 1, min( 25, (int) VACIMG_BACKUP_MIGRATION_BATCH ) ) : 5;
		$cursor = absint( get_option( self::CURSOR_OPTION, 0 ) );
		$rows   = $this->get_legacy_candidates( $limit, $cursor );
		if ( empty( $rows ) && $cursor > 0 ) {
			$cursor = 0;
			$rows   = $this->get_legacy_candidates( $limit, 0 );
		}

		$processed = 0;
		$migrated  = 0;
		$failed    = 0;
		$last_id   = $cursor;

		foreach ( $rows as $row ) {
			$attachment_id = absint( $row->post_id ?? 0 );
			$last_id       = max( $last_id, $attachment_id );
			if ( 0 === $attachment_id || ! AttachmentOperationLock::acquire( $attachment_id ) ) {
				++$failed;
				continue;
			}

			try {
				$result = $this->migrate_attachment( $attachment_id );
			} finally {
				AttachmentOperationLock::release( $attachment_id );
			}

			++$processed;
			if ( ! empty( $result['ok'] ) ) {
				++$migrated;
			} else {
				++$failed;
			}
		}

		update_option( self::CURSOR_OPTION, count( $rows ) < $limit ? 0 : $last_id, false );
		$result = array(
			'time'      => current_time( 'mysql' ),
			'processed' => $processed,
			'migrated'  => $migrated,
			'failed'    => $failed,
		);
		update_option( self::LAST_RUN_OPTION, $result, false );

		return array(
			'processed'   => $processed,
			'migrated'    => $migrated,
			'failed'      => $failed,
			'unavailable' => false,
		);
	}

	/**
	 * Count recorded legacy backups for the current site.
	 *
	 * @return int
	 */
	public function count_legacy_backups(): int {
		global $wpdb;

		$legacy_directory = $this->backup_manager->get_legacy_backup_directory();
		if ( '' === $legacy_directory ) {
			return 0;
		}

		$like  = $wpdb->esc_like( wp_normalize_path( trailingslashit( $legacy_directory ) ) ) . '%';
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT pm.post_id)
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE (
					( pm.meta_key = %s AND pm.meta_value LIKE %s )
					OR ( pm.meta_key = %s AND pm.meta_value LIKE %s )
				)
				AND p.post_type = %s",
				'_vacimg_backup_path',
				$like,
				'_vacimg_backup_legacy_path',
				$like,
				'attachment'
			)
		);

		return absint( $count );
	}

	/**
	 * Query legacy paths after a cursor so failures do not block later records.
	 *
	 * @param int $limit Maximum records.
	 * @param int $after_id Last inspected attachment ID.
	 * @return array<int, object>
	 */
	private function get_legacy_candidates( int $limit, int $after_id ): array {
		global $wpdb;

		$legacy_directory = $this->backup_manager->get_legacy_backup_directory();
		if ( '' === $legacy_directory ) {
			return array();
		}

		$like = $wpdb->esc_like( wp_normalize_path( trailingslashit( $legacy_directory ) ) ) . '%';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT pm.post_id
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE (
					( pm.meta_key = %s AND pm.meta_value LIKE %s )
					OR ( pm.meta_key = %s AND pm.meta_value LIKE %s )
				)
				AND pm.post_id > %d
				AND p.post_type = %s
				ORDER BY pm.post_id ASC
				LIMIT %d",
				'_vacimg_backup_path',
				$like,
				'_vacimg_backup_legacy_path',
				$like,
				$after_id,
				'attachment',
				$limit
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Delete a duplicate old copy only after its private replacement is verified.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $private_path Verified private path.
	 * @return void
	 */
	private function finish_preserved_legacy_copy( int $attachment_id, string $private_path ): void {
		$legacy_path = get_post_meta( $attachment_id, '_vacimg_backup_legacy_path', true );
		$legacy_path = is_string( $legacy_path ) ? wp_normalize_path( $legacy_path ) : '';
		if ( '' === $legacy_path || ! $this->backup_manager->is_legacy_backup_path( $legacy_path ) || ! $this->backup_manager->is_valid_backup_path( $private_path ) ) {
			return;
		}

		$private_hash = hash_file( 'sha256', $private_path );
		$legacy_hash  = hash_file( 'sha256', $legacy_path );
		if ( ! is_string( $private_hash ) || ! is_string( $legacy_hash ) || ! hash_equals( $private_hash, $legacy_hash ) ) {
			return;
		}

		wp_delete_file( $legacy_path );
		if ( ! file_exists( $legacy_path ) ) {
			delete_post_meta( $attachment_id, '_vacimg_backup_legacy_path' );
		}
	}

	/**
	 * Resolve an existing collision without overwriting unrelated backup data.
	 *
	 * @param string $path Proposed path.
	 * @param string $expected_hash Expected content hash.
	 * @return string
	 */
	private function resolve_destination_collision( string $path, string $expected_hash ): string {
		if ( ! file_exists( $path ) ) {
			return $path;
		}

		if ( is_link( $path ) || ! is_file( $path ) ) {
			return '';
		}
		$existing_hash = hash_file( 'sha256', $path );
		if ( is_string( $existing_hash ) && hash_equals( $expected_hash, $existing_hash ) ) {
			return $path;
		}

		$directory = dirname( $path );
		$filename  = pathinfo( $path, PATHINFO_FILENAME );
		$extension = pathinfo( $path, PATHINFO_EXTENSION );
		for ( $index = 1; $index <= 999; $index++ ) {
			$candidate = trailingslashit( $directory ) . $filename . '-migrated-' . $index . ( '' === $extension ? '' : '.' . $extension );
			if ( ! file_exists( $candidate ) ) {
				return $candidate;
			}
			if ( ! is_link( $candidate ) && is_file( $candidate ) ) {
				$existing_hash = hash_file( 'sha256', $candidate );
				if ( is_string( $existing_hash ) && hash_equals( $expected_hash, $existing_hash ) ) {
					return $candidate;
				}
			}
		}

		return '';
	}
}
