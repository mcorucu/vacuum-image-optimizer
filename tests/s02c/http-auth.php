<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'WP-CLI required.' );
}
$user = get_user_by( 'id', 1 );
if ( ! $user instanceof WP_User || ! user_can( $user, 'manage_options' ) ) {
	throw new RuntimeException( 'Synthetic QA administrator unavailable.' );
}
$expiration = time() + 600;
$token = WP_Session_Tokens::get_instance( (int) $user->ID )->create( $expiration );
$cookie = wp_generate_auth_cookie( (int) $user->ID, $expiration, 'logged_in', $token );
$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
wp_set_current_user( (int) $user->ID );
$nonce = wp_create_nonce( 'vacimg_queue_ajax' );
if ( ! wp_verify_nonce( $nonce, 'vacimg_queue_ajax' ) || ! current_user_can( 'manage_options' ) ) {
	throw new RuntimeException( 'Synthetic QA nonce/capability check failed.' );
}
if ( false === file_put_contents( '/tmp/vio124-s02c-cookie', LOGGED_IN_COOKIE . '=' . $cookie . "\n", LOCK_EX )
	|| false === file_put_contents( '/tmp/vio124-s02c-nonce', $nonce . "\n", LOCK_EX ) ) {
	throw new RuntimeException( 'Temporary synthetic HTTP authentication handoff failed.' );
}
chmod( '/tmp/vio124-s02c-cookie', 0600 );
chmod( '/tmp/vio124-s02c-nonce', 0600 );
echo "S02C_HTTP_AUTH_READY\n";
