<?php
/**
 * WP-CLI document-root setup for a QA bind mount shared with private storage.
 */
$document_root = getenv( 'VIO_S03_DOCUMENT_ROOT' );
if ( is_string( $document_root ) && '' !== $document_root ) {
	$_SERVER['DOCUMENT_ROOT'] = $document_root;
}
