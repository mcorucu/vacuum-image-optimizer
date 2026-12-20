<?php
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { throw new RuntimeException( 'WP-CLI required.' ); }
$id = (int) getenv( 'S02C_ATTACHMENT_ID' );
$source = (string) getenv( 'S02C_SOURCE' );
$source_hash = (string) getenv( 'S02C_SOURCE_HASH' );
$backup = (string) getenv( 'S02C_BACKUP' );
$backup_hash = (string) getenv( 'S02C_BACKUP_HASH' );
$source_ok = is_file( $source ) && hash_equals( $source_hash, hash_file( 'sha256', $source ) );
$backup_ok = is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) );
$stages = glob( dirname( $backup ) . '/.restore-*.tmp' ) ?: [];
echo 'S02C_LIMIT_VERIFY ' . wp_json_encode( [ 'id' => $id, 'source_preserved' => $source_ok, 'backup_preserved' => $backup_ok, 'stage_files' => array_map( static fn( $path ) => [ 'path' => $path, 'size' => filesize( $path ) ], $stages ), 'ok' => $source_ok && $backup_ok ] ) . PHP_EOL;
if ( ! $source_ok || ! $backup_ok ) { WP_CLI::halt( 1 ); }
