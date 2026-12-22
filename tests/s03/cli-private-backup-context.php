<?php
/**
 * Isolated WP-CLI pre-bootstrap for tests requiring private backup storage.
 */
$document_root = getenv( 'VIO_S03_DOCUMENT_ROOT' );
if ( is_string( $document_root ) && '' !== $document_root ) {
	$_SERVER['DOCUMENT_ROOT'] = $document_root;
}
if ( ! defined( 'VACIMG_BACKUP_DIR' ) ) {
	define( 'VACIMG_BACKUP_DIR', '/vio-private' );
}
