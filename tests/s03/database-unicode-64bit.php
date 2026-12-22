<?php
/**
 * Strict-mode, utf8mb4 and 64-bit database round-trip regression.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	throw new RuntimeException( 'A WP-CLI multisite runtime is required.' );
}
global $wpdb;
$attachment_id = (int) ( getenv( 'VIO_S03_DB_ATTACHMENT_ID' ) ?: 2147483650 );
$unicode = 's03-' . substr( hash( 'sha256', microtime( true ) . wp_generate_password( 12, false, false ) ), 0, 10 ) . '-café-東京-🚀';
$table = $wpdb->prefix . 'vacimg_stats';
$inserted = $wpdb->insert(
	$table,
	[
		'attachment_id' => $attachment_id,
		'size_name' => $unicode,
		'original_size' => 4294967296,
		'optimized_size' => 4294967295,
		'webp_size' => 4294967294,
		'avif_size' => null,
		'compression_ratio' => 0.01,
		'profile' => 'balanced',
		'engine' => 'gd',
	],
	[ '%d', '%s', '%d', '%d', '%d', '%d', '%.2f', '%s', '%s' ]
);
if ( 1 !== $inserted ) {
	throw new RuntimeException( 'Unicode and 64-bit stats row insert failed: ' . (string) $wpdb->last_error );
}
$row = $wpdb->get_row(
	$wpdb->prepare( "SELECT attachment_id, size_name, original_size, optimized_size, webp_size FROM {$table} WHERE attachment_id = %d AND size_name = %s", $attachment_id, $unicode ),
	ARRAY_A
);
if ( ! is_array( $row )
	|| (string) $row['attachment_id'] !== (string) $attachment_id
	|| $row['size_name'] !== $unicode
	|| (string) $row['original_size'] !== '4294967296'
	|| (string) $row['optimized_size'] !== '4294967295'
	|| (string) $row['webp_size'] !== '4294967294'
) {
	throw new RuntimeException( 'Unicode or 64-bit values failed exact database round-trip.' );
}
echo wp_json_encode(
	[
		'status' => 'PASS',
		'wordpress' => $GLOBALS['wp_version'],
		'table_prefix' => $wpdb->prefix,
		'attachment_id' => $attachment_id,
		'unicode_round_trip' => true,
		'utf8mb4_four_byte_character' => true,
		'64_bit_unsigned_values_round_trip' => true,
		'inserted_row_id' => (int) $wpdb->insert_id,
	],
	JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
) . PHP_EOL;
