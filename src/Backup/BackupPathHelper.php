<?php
/**
 * Backup path helper utilities.
 *
 * @package VacuumImageOptimizer\Backup
 */

namespace VacuumImageOptimizer\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves site-isolated backup storage outside the WordPress document root.
 */
class BackupPathHelper {

	/**
	 * Default sibling storage directory name.
	 *
	 * @var string
	 */
	private const BACKUP_DIR_NAME = '.vacuum-image-optimizer-backups';

	/**
	 * Context option used by CLI and cron requests without DOCUMENT_ROOT.
	 *
	 * @var string
	 */
	private const CONTEXT_OPTION = 'vacimg_backup_storage_context';

	/**
	 * Optional test or host configuration override.
	 *
	 * @var string|null
	 */
	private ?string $configured_directory;

	/**
	 * Optional document-root override for tests.
	 *
	 * @var string|null
	 */
	private ?string $document_root_override;

	/**
	 * Constructor.
	 *
	 * @param string|null $configured_directory Optional configured storage base.
	 * @param string|null $document_root Optional document-root override.
	 */
	public function __construct( ?string $configured_directory = null, ?string $document_root = null ) {
		$this->configured_directory   = $configured_directory;
		$this->document_root_override = $document_root;
	}

	/**
	 * Get the uploads base directory used only to recognize legacy backups.
	 *
	 * @return string
	 */
	public function get_uploads_base_directory(): string {
		$uploads = wp_upload_dir();
		$base    = isset( $uploads['basedir'] ) ? (string) $uploads['basedir'] : '';

		return '' === $base ? '' : untrailingslashit( wp_normalize_path( $base ) );
	}

	/**
	 * Get the old uploads backup directory for safe migration only.
	 *
	 * @return string
	 */
	public function get_legacy_backup_directory(): string {
		$base = $this->get_uploads_base_directory();

		return '' === $base ? '' : trailingslashit( $base ) . 'vacimg-backups';
	}

	/**
	 * Get this site's private backup directory.
	 *
	 * VACIMG_BACKUP_DIR, when defined, is a base directory outside the document
	 * root. Otherwise the default is a hidden sibling of the document root.
	 * Each site receives a distinct namespace, including sites in a multisite
	 * network. An unknown document root fails closed.
	 *
	 * @return string
	 */
	public function get_backup_directory(): string {
		$document_root = $this->get_document_root();
		if ( '' === $document_root ) {
			return '';
		}

		$configured = null !== $this->configured_directory
			? $this->configured_directory
			: ( defined( 'VACIMG_BACKUP_DIR' ) ? (string) VACIMG_BACKUP_DIR : '' );
		$base       = '' !== trim( $configured )
			? wp_normalize_path( trim( $configured ) )
			: trailingslashit( dirname( $document_root ) ) . self::BACKUP_DIR_NAME;

		if ( ! $this->is_absolute_path( $base ) || $this->contains_parent_segment( $base ) ) {
			return '';
		}

		$site_identity = function_exists( 'get_site_url' ) ? (string) get_site_url() : wp_normalize_path( ABSPATH );
		$blog_id       = function_exists( 'get_current_blog_id' ) ? absint( get_current_blog_id() ) : 1;
		$site_token    = substr( hash( 'sha256', $site_identity . '|' . $blog_id ), 0, 32 );
		$directory     = trailingslashit( untrailingslashit( $base ) ) . $site_token;

		if ( ! $this->is_path_outside_document_root( $directory, $document_root ) ) {
			return '';
		}

		return wp_normalize_path( $directory );
	}

	/**
	 * Build an attachment-specific backup directory path.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public function get_attachment_backup_directory( int $attachment_id ): string {
		$backup_directory = $this->get_backup_directory();
		$attachment_id    = absint( $attachment_id );

		return '' === $backup_directory || 0 === $attachment_id
			? ''
			: trailingslashit( $backup_directory ) . $attachment_id;
	}

	/**
	 * Build an attachment backup file path.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $source_file Absolute source file path.
	 * @return string
	 */
	public function get_attachment_backup_file_path( int $attachment_id, string $source_file ): string {
		$directory = $this->get_attachment_backup_directory( $attachment_id );
		$file_name = sanitize_file_name( wp_basename( $source_file ) );

		return '' === $directory || '' === $file_name ? '' : trailingslashit( $directory ) . $file_name;
	}

	/**
	 * Resolve the canonical document root from the web request or saved admin context.
	 *
	 * CLI requests without a previously verified web context fail closed rather
	 * than guessing whether a parent directory is publicly served.
	 *
	 * @return string
	 */
	public function get_document_root(): string {
		$document_root = $this->document_root_override;
		if ( null === $document_root ) {
			$server_root   = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ? wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) : '';
			$document_root = sanitize_text_field( $server_root );
			if ( $server_root !== $document_root ) {
				return '';
			}
		}

		if ( '' !== trim( $document_root ) ) {
			$real_root = realpath( $document_root );
			if ( ! is_string( $real_root ) || ! is_dir( $real_root ) ) {
				return '';
			}

			$real_root = wp_normalize_path( untrailingslashit( $real_root ) );
			return $real_root;
		}

		if ( null !== $this->document_root_override || ! function_exists( 'get_option' ) ) {
			return '';
		}

		$context = get_option( self::CONTEXT_OPTION, array() );
		if ( ! is_array( $context ) || empty( $context['document_root'] ) ) {
			return '';
		}

		$context_site = isset( $context['site_identity'] ) ? (string) $context['site_identity'] : '';
		$context_blog = isset( $context['blog_id'] ) ? absint( $context['blog_id'] ) : 0;
		$current_site = function_exists( 'get_site_url' ) ? (string) get_site_url() : '';
		$current_blog = function_exists( 'get_current_blog_id' ) ? absint( get_current_blog_id() ) : 1;
		if ( $context_site !== $current_site || $context_blog !== $current_blog ) {
			return '';
		}

		$real_root = realpath( (string) $context['document_root'] );
		$real_wp   = realpath( ABSPATH );
		if ( ! is_string( $real_root ) || ! is_string( $real_wp ) || ! $this->is_path_within( $real_wp, $real_root ) ) {
			return '';
		}

		return wp_normalize_path( untrailingslashit( $real_root ) );
	}

	/**
	 * Save the verified web root for later CLI and cron requests.
	 *
	 * The administration view calls this after checking its capability.
	 *
	 * @return void
	 */
	public function remember_document_root_context(): void {
		if ( null !== $this->document_root_override || ! is_admin() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$root = $this->get_document_root();
		if ( '' === $root ) {
			return;
		}

		update_option(
			self::CONTEXT_OPTION,
			array(
				'document_root' => $root,
				'site_identity' => (string) get_site_url(),
				'blog_id'       => absint( get_current_blog_id() ),
			),
			false
		);
	}

	/**
	 * Check whether an absolute path resolves outside the web document root.
	 *
	 * @param string $path Candidate path.
	 * @param string $document_root Canonical document root.
	 * @return bool
	 */
	public function is_path_outside_document_root( string $path, string $document_root ): bool {
		if ( ! $this->is_absolute_path( $path ) || $this->contains_parent_segment( $path ) ) {
			return false;
		}

		$resolved_path = $this->resolve_with_existing_parent( $path );
		$real_root     = realpath( $document_root );
		if ( ! is_string( $resolved_path ) || ! is_string( $real_root ) ) {
			return false;
		}

		return ! $this->is_path_within( $resolved_path, wp_normalize_path( untrailingslashit( $real_root ) ) );
	}

	/**
	 * Whether one canonical path is equal to or nested within a directory.
	 *
	 * @param string $path Candidate path.
	 * @param string $directory Directory path.
	 * @return bool
	 */
	public function is_path_within( string $path, string $directory ): bool {
		$path      = wp_normalize_path( untrailingslashit( $path ) );
		$directory = wp_normalize_path( untrailingslashit( $directory ) );

		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$path      = strtolower( $path );
			$directory = strtolower( $directory );
		}

		return $path === $directory || 0 === strpos( $path, trailingslashit( $directory ) );
	}

	/**
	 * Whether a path is absolute on Unix or Windows.
	 *
	 * @param string $path Candidate path.
	 * @return bool
	 */
	private function is_absolute_path( string $path ): bool {
		$path = wp_normalize_path( $path );

		return 1 === preg_match( '#^(?:/|[A-Za-z]:/)#', $path );
	}

	/**
	 * Reject dot and parent components in configured or stored paths.
	 *
	 * @param string $path Candidate path.
	 * @return bool
	 */
	private function contains_parent_segment( string $path ): bool {
		$path = wp_normalize_path( $path );

		return (bool) preg_match( '#(?:^|/)\\.{1,2}(?:/|$)#', $path );
	}

	/**
	 * Resolve a not-yet-created path using its nearest existing ancestor.
	 *
	 * @param string $path Candidate path.
	 * @return string|false
	 */
	private function resolve_with_existing_parent( string $path ) {
		$path  = wp_normalize_path( untrailingslashit( $path ) );
		$tail  = array();
		$probe = $path;

		while ( ! file_exists( $probe ) ) {
			$parent = dirname( $probe );
			if ( $parent === $probe ) {
				return false;
			}
			array_unshift( $tail, basename( $probe ) );
			$probe = $parent;
		}

		$real = realpath( $probe );
		if ( ! is_string( $real ) ) {
			return false;
		}

		$resolved = wp_normalize_path( untrailingslashit( $real ) );
		if ( ! empty( $tail ) ) {
			$resolved = trailingslashit( $resolved ) . implode( '/', $tail );
		}

		return wp_normalize_path( $resolved );
	}
}
