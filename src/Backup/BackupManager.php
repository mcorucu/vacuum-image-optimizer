<?php
/**
 * Backup path and directory infrastructure.
 *
 * @package VacuumImageOptimizer\Backup
 */

namespace VacuumImageOptimizer\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Manages private, site-isolated backup paths and validates containment.
 */
class BackupManager {

	/**
	 * Backup path helper.
	 *
	 * @var BackupPathHelper
	 */
	private BackupPathHelper $path_helper;

	/**
	 * Constructor.
	 *
	 * @param BackupPathHelper|null $path_helper Optional path helper.
	 */
	public function __construct( ?BackupPathHelper $path_helper = null ) {
		$this->path_helper = $path_helper ?? new BackupPathHelper();
	}

	/**
	 * Get this site's private backup directory.
	 *
	 * @return string Empty when a safe location cannot be established.
	 */
	public function get_backup_directory(): string {
		return $this->path_helper->get_backup_directory();
	}

	/**
	 * Get the legacy public uploads directory, for migration only.
	 *
	 * @return string
	 */
	public function get_legacy_backup_directory(): string {
		return $this->path_helper->get_legacy_backup_directory();
	}

	/**
	 * Explain how an administrator can resolve unavailable private storage.
	 *
	 * @return string
	 */
	public function get_storage_diagnostic(): string {
		return __(
			'Private backup storage is unavailable. Visit the plugin Backup & Restore tab once so WordPress can detect the web root, make the directory outside the web root writable by PHP, or define VACIMG_BACKUP_DIR as an absolute writable directory outside every web root. The original image was left unchanged.',
			'vacuum-image-optimizer'
		);
	}

	/**
	 * Create and verify the private backup directory.
	 *
	 * @return bool
	 */
	public function ensure_backup_directory(): bool {
		$directory     = $this->get_backup_directory();
		$document_root = $this->path_helper->get_document_root();
		if ( '' === $directory || '' === $document_root || is_link( $directory ) || ! $this->path_helper->is_path_outside_document_root( $directory, $document_root ) ) {
			return false;
		}

		$previous_umask = umask( 0077 );
		$created        = is_dir( $directory ) || wp_mkdir_p( $directory );
		umask( $previous_umask );

		if ( ! $created || ! is_dir( $directory ) || is_link( $directory ) ) {
			return false;
		}

		$real_directory = realpath( $directory );
		if ( ! is_string( $real_directory ) || ! $this->path_helper->is_path_outside_document_root( $real_directory, $document_root ) ) {
			return false;
		}

		// Restrict local filesystem access when the host honors POSIX permissions.
		if ( DIRECTORY_SEPARATOR !== '\\' && ! $this->get_filesystem()->chmod( $directory, 0700 ) ) {
			return false;
		}

		if ( ! wp_is_writable( $directory ) ) {
			return false;
		}

		$filesystem = $this->get_filesystem();
		$probe      = trailingslashit( $directory ) . '.vio-write-test-' . wp_generate_password( 20, false, false );
		if ( $filesystem->exists( $probe ) || ! $filesystem->put_contents( $probe, '', 0600 ) ) {
			return false;
		}

		if ( ! $filesystem->delete( $probe ) && $filesystem->exists( $probe ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Check whether private backup storage can accept a new file.
	 *
	 * @return bool
	 */
	public function is_backup_directory_writable(): bool {
		return $this->ensure_backup_directory();
	}

	/**
	 * Create an absolute path and private attachment directory.
	 *
	 * This creates directories only; it does not copy files.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $source_file Absolute source file path.
	 * @return string
	 */
	public function create_backup_path( int $attachment_id, string $source_file ): string {
		if ( ! $this->ensure_backup_directory() ) {
			return '';
		}

		$folder = $this->path_helper->get_attachment_backup_directory( $attachment_id );
		$path   = $this->path_helper->get_attachment_backup_file_path( $attachment_id, $source_file );
		if ( '' === $folder || '' === $path || is_link( $folder ) ) {
			return '';
		}

		$previous_umask = umask( 0077 );
		$created        = is_dir( $folder ) || wp_mkdir_p( $folder );
		umask( $previous_umask );
		if ( ! $created || ! is_dir( $folder ) || is_link( $folder ) ) {
			return '';
		}

		if ( DIRECTORY_SEPARATOR !== '\\' && ! $this->get_filesystem()->chmod( $folder, 0700 ) ) {
			return '';
		}

		return $this->is_valid_backup_path( $path ) ? wp_normalize_path( $path ) : '';
	}

	/**
	 * Get the direct filesystem adapter for paths owned by this WordPress site.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	public function get_filesystem(): \WP_Filesystem_Direct {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		return new \WP_Filesystem_Direct( false );
	}

	/**
	 * Validate that a path is inside this site's private backup directory.
	 *
	 * @param string $path Absolute path to validate.
	 * @return bool
	 */
	public function is_valid_backup_path( string $path ): bool {
		$backup_directory = $this->get_backup_directory();
		$document_root    = $this->path_helper->get_document_root();
		$path             = wp_normalize_path( $path );
		if ( '' === $backup_directory || '' === $document_root || '' === $path || is_link( $backup_directory ) || is_link( $path ) || ! $this->path_helper->is_path_outside_document_root( $backup_directory, $document_root ) ) {
			return false;
		}

		if ( preg_match( '#(?:^|/)\\.{1,2}(?:/|$)#', $path ) || 0 !== strpos( $path, trailingslashit( wp_normalize_path( untrailingslashit( $backup_directory ) ) ) ) ) {
			return false;
		}

		$real_root = realpath( $backup_directory );
		if ( ! is_string( $real_root ) ) {
			return false;
		}
		$real_root = wp_normalize_path( untrailingslashit( $real_root ) );

		$relative = substr( $path, strlen( trailingslashit( wp_normalize_path( untrailingslashit( $backup_directory ) ) ) ) );
		$parts    = explode( '/', $relative );
		if ( 0 === count( $parts ) || in_array( '', $parts, true ) ) {
			return false;
		}

		$cursor = $backup_directory;
		foreach ( $parts as $index => $part ) {
			if ( '.' === $part || '..' === $part || '' === $part ) {
				return false;
			}
			$cursor = trailingslashit( $cursor ) . $part;
			if ( is_link( $cursor ) ) {
				return false;
			}
			if ( $index < count( $parts ) - 1 && ! is_dir( $cursor ) ) {
				return false;
			}
		}

		$real_parent = realpath( dirname( $path ) );
		if ( ! is_string( $real_parent ) || ! $this->path_helper->is_path_within( $real_parent, $real_root ) ) {
			return false;
		}

		if ( file_exists( $path ) ) {
			$real_file = realpath( $path );
			if ( ! is_string( $real_file ) || ! $this->path_helper->is_path_within( $real_file, $real_root ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Validate that a private backup belongs to this attachment.
	 *
	 * @param string $path Absolute backup path.
	 * @param int    $attachment_id Attachment ID.
	 * @return bool
	 */
	public function is_attachment_backup_path( string $path, int $attachment_id ): bool {
		$directory = $this->path_helper->get_attachment_backup_directory( $attachment_id );

		return '' !== $directory
			&& wp_normalize_path( dirname( $path ) ) === wp_normalize_path( $directory )
			&& $this->is_valid_backup_path( $path );
	}

	/**
	 * Validate a file recorded by the previous uploads-based backup layout.
	 *
	 * @param string $path Absolute legacy path.
	 * @return bool
	 */
	public function is_legacy_backup_path( string $path ): bool {
		$legacy_directory = $this->get_legacy_backup_directory();
		$path             = wp_normalize_path( $path );
		if ( '' === $legacy_directory || '' === $path || is_link( $path ) || preg_match( '#(?:^|/)\\.{1,2}(?:/|$)#', $path ) ) {
			return false;
		}

		$real_root   = realpath( $legacy_directory );
		$real_parent = realpath( dirname( $path ) );
		if ( ! is_string( $real_root ) || ! is_string( $real_parent ) || ! $this->path_helper->is_path_within( $real_parent, $real_root ) ) {
			return false;
		}

		$cursor = dirname( $path );
		while ( $cursor !== $legacy_directory && dirname( $cursor ) !== $cursor ) {
			if ( is_link( $cursor ) ) {
				return false;
			}
			$cursor = dirname( $cursor );
		}

		return $cursor === $legacy_directory && is_file( $path ) && is_readable( $path );
	}

}
