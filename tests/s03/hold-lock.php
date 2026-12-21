<?php
use VacuumImageOptimizer\Utils\AttachmentOperationLock;
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI is required.' ); }
$id = 2147483650;
if ( ! AttachmentOperationLock::acquire( $id, 0 ) ) { throw new RuntimeException( 'Site A could not acquire its attachment lock.' ); }
echo 'LOCK_HELD:' . get_current_blog_id() . PHP_EOL;
sleep( 8 );
if ( ! AttachmentOperationLock::release( $id ) ) { throw new RuntimeException( 'Site A could not release its attachment lock.' ); }
echo 'LOCK_RELEASED:' . get_current_blog_id() . PHP_EOL;
