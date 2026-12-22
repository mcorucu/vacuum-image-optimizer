<?php
/**
 * Per-site multisite locale bootstrap check for Vacuum Image Optimizer.
 *
 * Set VIO_EXPECT_BLOG, VIO_EXPECT_CORE_LOCALE and VIO_EXPECT_PLUGIN_LANGUAGE,
 * set HTTP_HOST and REQUEST_URI to the target site, then include after wp-load.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'Run this check in a bootstrapped WP-CLI multisite request.' );
}
$expected_blog = (int) getenv( 'VIO_EXPECT_BLOG' );
$expected_core_locale = (string) getenv( 'VIO_EXPECT_CORE_LOCALE' );
$expected_plugin_language = (string) getenv( 'VIO_EXPECT_PLUGIN_LANGUAGE' );
if ( get_current_blog_id() !== $expected_blog ) {
	throw new RuntimeException( 'WordPress bootstrapped the wrong multisite blog.' );
}
if ( determine_locale() !== $expected_core_locale ) {
	throw new RuntimeException( 'The site-specific WordPress locale did not load for this multisite request.' );
}
if ( \VacuumImageOptimizer\Settings\CompressionSettings::get_interface_language() !== $expected_plugin_language ) {
	throw new RuntimeException( 'The plugin interface language did not remain site-specific: expected ' . $expected_plugin_language . ', got ' . \VacuumImageOptimizer\Settings\CompressionSettings::get_interface_language() . ' on blog ' . get_current_blog_id() . '.' );
}
$expected_scan = [
	'en_US' => hex2bin( '5363616e6e696e67206c696272617279e280a6' ),
	'de_DE' => hex2bin( '4d656469617468656b20776972642064757263687375636874e280a6' ),
	'tr_TR' => hex2bin( '4bc3bc74c3bc7068616e6520746172616ec4b1796f72e280a6' ),
];
$catalog_locale = 'wordpress' === $expected_plugin_language ? $expected_core_locale : $expected_plugin_language;
if ( ! isset( $expected_scan[ $catalog_locale ] ) || $expected_scan[ $catalog_locale ] !== __( hex2bin( '5363616e6e696e67206c696272617279e280a6' ), 'vacuum-image-optimizer' ) ) {
	throw new RuntimeException( 'The expected multisite catalog did not load during site bootstrap.' );
}
echo 'PASS: multisite blog ' . $expected_blog . ' bootstrapped ' . $expected_core_locale . ' with plugin language ' . $expected_plugin_language . '.' . PHP_EOL;
