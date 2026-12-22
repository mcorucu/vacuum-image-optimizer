<?php
use VacuumImageOptimizer\Utils\AttachmentOperationLock;
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI is required.' ); }
$id = 2147483650;
if ( ! AttachmentOperationLock::acquire( $id, 0 ) ) { throw new RuntimeException( 'Site B was blocked by Site A lock for same numeric attachment ID.' ); }
echo 'SITE_B_LOCK_ACQUIRED:' . get_current_blog_id() . PHP_EOL;
if ( ! AttachmentOperationLock::release( $id ) ) { throw new RuntimeException( 'Site B could not release its attachment lock.' ); }
