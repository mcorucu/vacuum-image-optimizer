<?php
/**
 * Regression for duplicate dashboard savings aggregation.
 *
 * Run with: wp eval-file tests/s05/dashboard-stats-query.php
 *
 * @package VacuumImageOptimizer\Tests
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'This check must run inside WP-CLI against an isolated QA site.' );
}

if ( ! class_exists( \VacuumImageOptimizer\Admin\Views\Dashboard::class ) ) {
	throw new RuntimeException( 'The Vacuum Image Optimizer dashboard class is unavailable.' );
}

wp_set_current_user( 1 );

$savings_queries = 0;
add_filter(
	'query',
	static function ( string $query ) use ( &$savings_queries ): string {
		if ( false !== strpos( $query, 'savings.meta_key' ) && false !== strpos( $query, '_vacimg_savings_bytes' ) ) {
			++$savings_queries;
		}
		return $query;
	}
);

ob_start();
( new \VacuumImageOptimizer\Admin\Views\Dashboard() )->render();
$markup = (string) ob_get_clean();

if ( 1 !== $savings_queries ) {
	throw new RuntimeException( 'Dashboard must reuse the saved-space total and execute one savings aggregate query.' );
}

if ( false === strpos( $markup, 'Total Saved Space' ) || false === strpos( $markup, 'vacimg-stat-number' ) ) {
	throw new RuntimeException( 'Dashboard saved-space content did not render.' );
}

WP_CLI::success( esc_html( 'Dashboard renders saved-space summaries with one savings aggregate query.' ) );
