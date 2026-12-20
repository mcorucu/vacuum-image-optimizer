<?php
/**
 * Single-image original restore engine.
 *
 * @package VacuumImageOptimizer\Engine
 */

namespace VacuumImageOptimizer\Engine;

use VacuumImageOptimizer\Utils\AttachmentOperationLock;
use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupMigrator;

defined( 'ABSPATH' ) || exit;

/**
 * Restores an attachment original from its stored Vacuum backup.
 */
class RestoreEngine {

	/**
	 * Restore an attachment original from backup.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, bool|int|string>
	 */
	public function restore( int $attachment_id ): array {
		$attachment_id = absint( $attachment_id );
		if ( 0 === $attachment_id ) {
			return $this->result( false, __( 'Invalid attachment ID.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		if ( ! AttachmentOperationLock::acquire( $attachment_id ) ) {
			return $this->result( false, __( 'The original image could not be restored safely from backup.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		try {
			return $this->restore_locked( $attachment_id );
		} finally {
			AttachmentOperationLock::release( $attachment_id );
		}
	}

	/**
	 * Restore the original while holding the attachment operation lock.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, bool|int|string>
	 */
	private function restore_locked( int $attachment_id ): array {
		$attachment_id = absint( $attachment_id );

		if ( 0 === $attachment_id ) {
			return $this->result( false, __( 'Invalid attachment ID.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		$post = get_post( $attachment_id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type ) {
			return $this->result( false, __( 'Attachment could not be found.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		$backup_manager = new BackupManager();
		$migration      = ( new BackupMigrator( $backup_manager ) )->migrate_attachment( $attachment_id );
		if ( empty( $migration['ok'] ) ) {
			return $this->result( false, (string) $migration['message'], $attachment_id );
		}

		$backup_path = get_post_meta( $attachment_id, '_vacimg_backup_path', true );
		$backup_path = is_string( $backup_path ) ? wp_normalize_path( $backup_path ) : '';

		if ( '' === $backup_path || ! $backup_manager->is_attachment_backup_path( $backup_path, $attachment_id ) || ! file_exists( $backup_path ) || ! is_file( $backup_path ) || ! is_readable( $backup_path ) ) {
			return $this->result( false, __( 'The original backup file is missing, unreadable, or outside the backup directory.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		$original_path = get_attached_file( $attachment_id );
		$original_path = is_string( $original_path ) ? wp_normalize_path( $original_path ) : '';

		if ( '' === $original_path ) {
			return $this->result( false, __( 'The attachment original path could not be resolved.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		$uploads       = wp_get_upload_dir();
		$uploads_root  = isset( $uploads['basedir'] ) ? realpath( (string) $uploads['basedir'] ) : false;
		$source_parent = realpath( dirname( $original_path ) );
		$backup_mime   = wp_get_image_mime( $backup_path );
		$expected_mime = sanitize_mime_type( (string) get_post_mime_type( $attachment_id ) );
		if ( ! is_string( $uploads_root ) || ! is_string( $source_parent ) || 0 !== strpos( trailingslashit( wp_normalize_path( $source_parent ) ), trailingslashit( wp_normalize_path( $uploads_root ) ) ) || ! is_string( $backup_mime ) || $backup_mime !== $expected_mime ) {
			return $this->result( false, __( 'The backup or attachment path failed image and uploads-directory validation.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		$original_directory = dirname( $original_path );
		if ( ! is_dir( $original_directory ) && ! wp_mkdir_p( $original_directory ) ) {
			return $this->result( false, __( 'The original image directory could not be created.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		$backup_hash   = hash_file( 'sha256', $backup_path );
		$recorded_hash = (string) get_post_meta( $attachment_id, '_vacimg_backup_source_hash', true );
		if ( ! is_string( $backup_hash ) || ( '' !== $recorded_hash && ! hash_equals( $recorded_hash, $backup_hash ) ) ) {
			return $this->result( false, __( 'The backup checksum does not match its record. The original image was left unchanged.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		// Stage in private storage: a temporary copy in uploads would itself be public.
		$private_stat = stat( dirname( $backup_path ) );
		$source_stat  = stat( $original_directory );
		if ( ! is_array( $private_stat ) || ! is_array( $source_stat ) || ! isset( $private_stat['dev'], $source_stat['dev'] ) || $private_stat['dev'] !== $source_stat['dev'] ) {
			return $this->result( false, __( 'Private backup storage and the original must be on the same filesystem mount for a safe restore. Ask your host to configure private storage on that mount.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		// A bind mount can have the same device number while still rejecting
		// atomic rename. PHP may then copy over a symlink target, so compare the
		// mount IDs before allowing the staged restore to publish.
		if ( 'Linux' === PHP_OS_FAMILY ) {
			$private_mount_id = $this->get_mount_id_for_path( dirname( $backup_path ) );
			$source_mount_id  = $this->get_mount_id_for_path( $original_directory );
			if ( null === $private_mount_id || null === $source_mount_id || $private_mount_id !== $source_mount_id ) {
				return $this->result( false, __( 'Private backup storage and the original must share a filesystem mount for a safe restore. Ask your host to configure private storage on the same mount.', 'vacuum-image-optimizer' ), $attachment_id );
			}
		}

		$restore_temp = trailingslashit( dirname( $backup_path ) ) . '.restore-' . wp_generate_password( 32, false, false ) . '.tmp';
		$filesystem   = $backup_manager->get_filesystem();
		if ( ! $backup_manager->is_attachment_backup_path( $restore_temp, $attachment_id ) || ! $filesystem->copy( $backup_path, $restore_temp, false, 0600 ) ) {
			return $this->result( false, __( 'The original image could not be staged from backup.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		$staged_hash = hash_file( 'sha256', $restore_temp );
		$source_mode = is_file( $original_path ) ? fileperms( $original_path ) : false;
		$source_mode = false === $source_mode ? ( defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ) : ( $source_mode & 0777 );
		if ( ! is_string( $staged_hash ) || ! hash_equals( $backup_hash, $staged_hash ) || ! $filesystem->chmod( $restore_temp, $source_mode ) ) {
			wp_delete_file( $restore_temp );
			return $this->result( false, __( 'The staged backup failed verification. The original image was left unchanged.', 'vacuum-image-optimizer' ), $attachment_id );
		}
		clearstatcache( true, $original_directory );
		$current_source_parent = realpath( $original_directory );
		if ( ! is_string( $current_source_parent ) || wp_normalize_path( $current_source_parent ) !== wp_normalize_path( $source_parent ) || 0 !== strpos( trailingslashit( wp_normalize_path( $current_source_parent ) ), trailingslashit( wp_normalize_path( $uploads_root ) ) ) ) {
			wp_delete_file( $restore_temp );
			return $this->result( false, __( 'The original image directory changed during restore. The original image was left unchanged.', 'vacuum-image-optimizer' ), $attachment_id );
		}
		if ( 'Linux' === PHP_OS_FAMILY ) {
			$current_private_mount_id = $this->get_mount_id_for_path( dirname( $backup_path ) );
			$current_source_mount_id  = $this->get_mount_id_for_path( $original_directory );
			if ( null === $current_private_mount_id || null === $current_source_mount_id || $current_private_mount_id !== $private_mount_id || $current_source_mount_id !== $source_mount_id || $current_private_mount_id !== $current_source_mount_id ) {
				wp_delete_file( $restore_temp );
				return $this->result( false, __( 'The filesystem mount changed during restore. The original image was left unchanged.', 'vacuum-image-optimizer' ), $attachment_id );
			}
		}

		// The device check above ensures the native rename is atomic.
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem::move with overwrite deletes the destination before moving.
		if ( ! @rename( $restore_temp, $original_path ) ) {
			wp_delete_file( $restore_temp );
			return $this->result( false, __( 'The original image could not be restored safely from backup.', 'vacuum-image-optimizer' ), $attachment_id );
		}
		clearstatcache( true, $original_path );

		// A pending job must not re-optimize the image after this restore completes.
		$queue_manager = new \VacuumImageOptimizer\Queue\QueueManager();
		if ( ! $queue_manager->remove_pending_attachment( $attachment_id ) ) {
			return $this->result( false, __( 'The original image was restored, but pending optimization could not be cancelled. Keep the backup and retry after database access is restored.', 'vacuum-image-optimizer' ), $attachment_id );
		}
		$queue_stats = $queue_manager->get_statistics();
		if ( 0 === absint( $queue_stats['pending'] ) && 0 === absint( $queue_stats['processing'] ) ) {
			$queue_manager->set_queue_state( 'idle' );
		}

		// Remove generated derivatives so the restored image behaves like a fresh upload.
		if ( ! $this->remove_derivatives( $attachment_id, $original_path ) ) {
			return $this->result( false, __( 'The original image was restored, but generated derivatives could not be removed safely. Keep the backup and retry after resolving the derivative file obstruction.', 'vacuum-image-optimizer' ), $attachment_id );
		}
		if ( ! $this->reset_optimization_metadata( $attachment_id ) ) {
			return $this->result( false, __( 'The original image was restored, but optimization metadata could not be reset safely. Keep the backup and retry the restore after database access is restored.', 'vacuum-image-optimizer' ), $attachment_id );
		}

		return $this->result( true, __( 'Original image restored successfully.', 'vacuum-image-optimizer' ), $attachment_id );
	}

	/**
	 * Remove owned derivatives before WordPress deletes a source attachment.
	 * Backups are intentionally preserved.
	 *
	 * @param int $attachment_id Source attachment ID.
	 * @return void
	 */
	public function cleanup_deleted_attachment( int $attachment_id ): void {
		$attachment_id = absint( $attachment_id );
		// Deleting a linked derivative must never clean up its source image.
		if ( in_array( (string) get_post_meta( $attachment_id, '_vacimg_generated_by', true ), [ 'webp', 'avif' ], true ) ) {
			return;
		}
		if ( 0 === $attachment_id || ! AttachmentOperationLock::acquire( $attachment_id ) ) {
			return;
		}

		try {
			// A deletion hook must wait for an active optimizer or restore before removing its queue row.
			( new \VacuumImageOptimizer\Queue\QueueManager() )->remove_attachment( $attachment_id );

			$path = get_attached_file( $attachment_id );
			if ( is_string( $path ) && '' !== $path ) {
				$this->remove_derivatives( $attachment_id, $path );
			}

			$backup_manager = new BackupManager();
			$backup_path    = get_post_meta( $attachment_id, '_vacimg_backup_path', true );
			$backup_path    = is_string( $backup_path ) ? wp_normalize_path( $backup_path ) : '';
			if ( '' !== $backup_path && ( $backup_manager->is_attachment_backup_path( $backup_path, $attachment_id ) || $backup_manager->is_legacy_backup_path( $backup_path ) ) ) {
				wp_delete_file( $backup_path );
			}
			$legacy_path = get_post_meta( $attachment_id, '_vacimg_backup_legacy_path', true );
			$legacy_path = is_string( $legacy_path ) ? wp_normalize_path( $legacy_path ) : '';
			if ( '' !== $legacy_path && $backup_manager->is_legacy_backup_path( $legacy_path ) ) {
				wp_delete_file( $legacy_path );
			}
		} finally {
			AttachmentOperationLock::release( $attachment_id );
		}
	}

	/**
	 * Delete generated WebP/AVIF derivative files and their Media Library records.
	 *
	 * Only the plugin's own derivatives are removed — the restored original is
	 * never touched. After this runs the frontend delivery engine has nothing
	 * left to serve, so the restored image falls back to its original format.
	 *
	 * @param int    $attachment_id Source attachment ID.
	 * @param string $original_path Absolute path to the restored original.
	 * @return bool Whether all owned derivative files and records were removed.
	 */
	private function remove_derivatives( int $attachment_id, string $original_path ): bool {
		$original_path = wp_normalize_path( $original_path );
		$cleanup_succeeded = true;

		$metadata     = (array) wp_get_attachment_metadata( $attachment_id );
		$owned_paths  = [ $this->sibling_derivative_path( $original_path, 'webp' ), $this->sibling_derivative_path( $original_path, 'avif' ) ];
		$source_dir   = dirname( $original_path );
		foreach ( (array) ( $metadata['sizes'] ?? [] ) as $size ) {
			$file = is_array( $size ) ? sanitize_file_name( (string) ( $size['file'] ?? '' ) ) : '';
			if ( '' === $file ) {
				continue;
			}
			$size_path = trailingslashit( $source_dir ) . pathinfo( $file, PATHINFO_FILENAME );
			$owned_paths[] = $size_path . '.webp';
			$owned_paths[] = $size_path . '.avif';
		}
		$owned_paths = array_fill_keys( array_map( 'wp_normalize_path', $owned_paths ), true );
		// A WebP source may share its path with the nominal WebP sibling.
		unset( $owned_paths[ $original_path ] );
		$registry     = get_post_meta( $attachment_id, '_vacimg_derivatives', true );
		if ( is_array( $registry ) ) {
			foreach ( $registry as $formats ) {
				if ( ! is_array( $formats ) ) {
					continue;
				}
				foreach ( $formats as $format => $entry ) {
					$path = is_array( $entry ) ? wp_normalize_path( (string) ( $entry['path'] ?? '' ) ) : '';
					if ( isset( $owned_paths[ $path ] ) && $path !== $original_path && ! $this->delete_derivative_file( $path, sanitize_key( (string) $format ) ) ) {
						$cleanup_succeeded = false;
					}
				}
			}
		}

		foreach ( [ 'webp', 'avif' ] as $format ) {
			// Remove the linked derivative Media Library attachment (and its file).
			$derivative_id = absint( get_post_meta( $attachment_id, '_vacimg_' . $format . '_attachment_id', true ) );
			if ( $derivative_id > 0 && $this->is_owned_derivative( $derivative_id, $format, $owned_paths ) ) {
				wp_delete_attachment( $derivative_id, true );
				if ( get_post( $derivative_id ) ) {
					$cleanup_succeeded = false;
				}
			}

			// Delete the derivative file recorded in meta, if it is still present.
			$meta_path = get_post_meta( $attachment_id, '_vacimg_' . $format . '_path', true );
			$meta_path = is_string( $meta_path ) ? wp_normalize_path( $meta_path ) : '';
			if ( isset( $owned_paths[ $meta_path ] ) && $meta_path !== $original_path && ! $this->delete_derivative_file( $meta_path, $format ) ) {
				$cleanup_succeeded = false;
			}

			// Also delete the sibling derivative next to the original (covers untracked files).
			$sibling_path = $this->sibling_derivative_path( $original_path, $format );
			if ( isset( $owned_paths[ $sibling_path ] ) && $sibling_path !== $original_path && ! $this->delete_derivative_file( $sibling_path, $format ) ) {
				$cleanup_succeeded = false;
			}

			delete_post_meta( $attachment_id, '_vacimg_' . $format . '_attachment_id' );
		}

		return $cleanup_succeeded;
	}

	/**
	 * Whether an attachment is a plugin-generated derivative of the expected format.
	 *
	 * @param int    $derivative_id Derivative attachment ID.
	 * @param string $format Expected derivative format.
	 * @return bool
	 */
	private function is_owned_derivative( int $derivative_id, string $format, array $owned_paths ): bool {
		$post = get_post( $derivative_id );
		if ( ! $post instanceof \WP_Post || 'attachment' !== $post->post_type || sanitize_key( (string) get_post_meta( $derivative_id, '_vacimg_generated_by', true ) ) !== $format ) {
			return false;
		}

		$path = get_attached_file( $derivative_id );
		$path = is_string( $path ) ? wp_normalize_path( $path ) : '';
		return '' !== $path && isset( $owned_paths[ $path ] ) && $this->is_safe_upload_path( $path );
	}

	/**
	 * Find the most specific Linux mount ID containing a directory path.
	 *
	 * @param string $path Absolute directory path.
	 * @return int|null Mount ID, or null when mount information is unavailable.
	 */
	private function get_mount_id_for_path( string $path ): ?int {
		$real_path = realpath( $path );
		if ( ! is_string( $real_path ) || ! is_readable( '/proc/self/mountinfo' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local kernel mount metadata; this is not a remote URL.
		$mount_info = file_get_contents( '/proc/self/mountinfo' );
		if ( ! is_string( $mount_info ) ) {
			return null;
		}

		$best_mount_id = null;
		$best_length   = -1;
		foreach ( explode( "\n", $mount_info ) as $line ) {
			$separator = strpos( $line, ' - ' );
			if ( false === $separator ) {
				continue;
			}

			$fields = preg_split( '/\s+/', substr( $line, 0, $separator ) );
			if ( ! is_array( $fields ) || ! isset( $fields[0], $fields[4] ) ) {
				continue;
			}

			$mount_point = strtr(
				$fields[4],
				array(
					'\\040' => ' ',
					'\\011' => "\t",
					'\\012' => "\n",
					'\\134' => '\\',
				)
			);
			$mount_point = wp_normalize_path( $mount_point );
			$matches     = '/' === $mount_point || $real_path === $mount_point || 0 === strpos( $real_path, trailingslashit( $mount_point ) );
			if ( ! $matches ) {
				continue;
			}

			$mount_length = strlen( $mount_point );
			if ( $mount_length > $best_length ) {
				$best_mount_id = absint( $fields[0] );
				$best_length   = $mount_length;
			}
		}
		return null !== $best_mount_id && $best_mount_id > 0 ? $best_mount_id : null;
	}

	/**
	 * Build the sibling derivative path for an original (same name, derivative extension).
	 *
	 * @param string $original_path Absolute original path.
	 * @param string $format Derivative format (webp/avif).
	 * @return string
	 */
	private function sibling_derivative_path( string $original_path, string $format ): string {
		$directory = wp_normalize_path( dirname( $original_path ) );
		$filename  = pathinfo( $original_path, PATHINFO_FILENAME );

		if ( '' === $directory || '' === $filename ) {
			return '';
		}

		return trailingslashit( $directory ) . $filename . '.' . $format;
	}

	/**
	 * Safely delete a derivative file, guarding against deleting non-derivatives.
	 *
	 * @param string $path Absolute file path.
	 * @param string $format Expected derivative extension.
	 * @return bool Whether the path is absent or was safely removed.
	 */
	private function delete_derivative_file( string $path, string $format ): bool {
		if ( '' === $path ) {
			return true;
		}

		// Never delete anything that is not the expected derivative extension.
		if ( strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ) !== $format ) {
			return true;
		}

		$path = wp_normalize_path( $path );
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true;
		}
		if ( ! $this->is_safe_upload_path( $path ) || ( ! is_file( $path ) && ! is_link( $path ) ) ) {
			return false;
		}

		wp_delete_file( $path );
		clearstatcache( true, $path );
		return ! file_exists( $path ) && ! is_link( $path );
	}

	/** Verify a path's real parent is inside the uploads tree before file deletion. */
	private function is_safe_upload_file( string $path ): bool {
		return $this->is_safe_upload_path( $path ) && file_exists( $path ) && is_file( $path );
	}

	/** Verify a path's real parent is inside the uploads tree, even when its file is already missing. */
	private function is_safe_upload_path( string $path ): bool {
		$uploads = wp_get_upload_dir();
		$base    = isset( $uploads['basedir'] ) ? realpath( (string) $uploads['basedir'] ) : false;
		$parent  = realpath( dirname( $path ) );
		if ( ! is_string( $base ) || ! is_string( $parent ) ) {
			return false;
		}

		$base   = trailingslashit( wp_normalize_path( $base ) );
		$parent = trailingslashit( wp_normalize_path( $parent ) );
		return 0 === strpos( $parent, $base );
	}

	/**
	 * Reset optimization metadata after restore while keeping backup metadata intact.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return bool Whether the critical restore metadata was reset.
	 */
	private function reset_optimization_metadata( int $attachment_id ): bool {
		update_post_meta( $attachment_id, '_vacimg_status', 'pending' );

		// Clear WebP + optimization tracking so the image looks freshly uploaded.
		delete_post_meta( $attachment_id, '_vacimg_webp_path' );
		delete_post_meta( $attachment_id, '_vacimg_webp_url' );
		delete_post_meta( $attachment_id, '_vacimg_webp_size' );
		delete_post_meta( $attachment_id, '_vacimg_savings_bytes' );
		delete_post_meta( $attachment_id, '_vacimg_savings_percent' );
		delete_post_meta( $attachment_id, '_vacimg_engine_used' );
		delete_post_meta( $attachment_id, '_vacimg_source_size' );
		delete_post_meta( $attachment_id, '_vacimg_optimized_at' );
		delete_post_meta( $attachment_id, '_vacimg_error_message' );

		// Clear AVIF metadata so derivative state stays consistent after a restore.
		delete_post_meta( $attachment_id, '_vacimg_avif_path' );
		delete_post_meta( $attachment_id, '_vacimg_avif_url' );
		delete_post_meta( $attachment_id, '_vacimg_avif_size' );
		delete_post_meta( $attachment_id, '_vacimg_avif_savings_bytes' );
		delete_post_meta( $attachment_id, '_vacimg_avif_savings_percent' );
		delete_post_meta( $attachment_id, '_vacimg_avif_engine_used' );
		delete_post_meta( $attachment_id, '_vacimg_avif_generated_at' );
		delete_post_meta( $attachment_id, '_vacimg_avif_error_message' );
		delete_post_meta( $attachment_id, '_vacimg_derivatives' );
		delete_post_meta( $attachment_id, '_vacimg_delivery_state' );
		delete_post_meta( $attachment_id, '_vacimg_delivery_generated_at' );

		return 'pending' === (string) get_post_meta( $attachment_id, '_vacimg_status', true )
			&& empty( get_post_meta( $attachment_id, '_vacimg_derivatives', true ) )
			&& '' === (string) get_post_meta( $attachment_id, '_vacimg_webp_path', true )
			&& '' === (string) get_post_meta( $attachment_id, '_vacimg_avif_path', true );
	}

	/**
	 * Build a standard result.
	 *
	 * @param bool   $success Whether restore succeeded.
	 * @param string $message Result message.
	 * @param int    $attachment_id Attachment ID.
	 * @return array<string, bool|int|string>
	 */
	private function result( bool $success, string $message, int $attachment_id ): array {
		return [
			'success'       => $success,
			'attachment_id' => $attachment_id,
			'message'       => $message,
		];
	}
}
