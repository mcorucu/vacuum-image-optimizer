<?php
/**
 * S02C execution-driven reliability tests. QA-only; never included in release packages.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    throw new RuntimeException( 'S02C suite requires WP-CLI.' );
}
if ( ! class_exists( \VacuumImageOptimizer\Queue\QueueManager::class ) ) {
    require_once '/tmp/s02c-plugin/vacuum-image-optimizer.php';
}
\VacuumImageOptimizer\Plugin::instance();
use VacuumImageOptimizer\Backup\BackupManager;
use VacuumImageOptimizer\Backup\BackupMigrator;
use VacuumImageOptimizer\Engine\RestoreEngine;
use VacuumImageOptimizer\Queue\QueueManager;
use VacuumImageOptimizer\Queue\QueueProcessor;

$GLOBALS['s02c_ids'] = [];
$GLOBALS['s02c_backups'] = [];
$GLOBALS['s02c_results'] = [];

function s02c_emit( string $id, string $status, string $detail ): void {
    $row = [ 'id' => $id, 'status' => $status, 'detail' => $detail ];
    $GLOBALS['s02c_results'][] = $row;
    echo 'S02C_RESULT ' . wp_json_encode( $row ) . PHP_EOL;
}
function s02c_case( string $id, callable $fn ): void {
    $only = getenv( 'S02C_ONLY' );
    if ( false !== $only && '' !== $only && ! in_array( $id, array_map( 'trim', explode( ',', $only ) ), true ) ) {
        return;
    }
    try {
        $detail = $fn();
        s02c_emit( $id, 'PASS', (string) $detail );
    } catch ( Throwable $e ) {
        s02c_emit( $id, 'FAIL', get_class( $e ) . ': ' . $e->getMessage() );
    }
}
function s02c_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}
function s02c_attachment( bool $valid = true ): array {
    $uploads = wp_upload_dir();
    $dir = trailingslashit( $uploads['basedir'] ) . 'vio-s02c';
    wp_mkdir_p( $dir );
    $path = trailingslashit( $dir ) . 'qa-' . wp_generate_password( 16, false, false ) . '.jpg';
    if ( $valid ) {
        $image = imagecreatetruecolor( 900, 640 );
        imagefill( $image, 0, 0, imagecolorallocate( $image, 40, 100, 170 ) );
        for ( $x = 0; $x < 900; $x += 9 ) {
            imageline( $image, $x, 0, 899 - $x, 639, imagecolorallocate( $image, $x % 255, ($x * 3) % 255, ($x * 7) % 255 ) );
        }
        if ( ! imagejpeg( $image, $path, 92 ) ) {
            throw new RuntimeException( 'Could not create synthetic JPEG.' );
        }
        imagedestroy( $image );
    } else {
        file_put_contents( $path, 'not-image-bytes' );
    }
    $id = wp_insert_attachment(
        [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S02C synthetic', 'post_status' => 'inherit' ],
        $path,
        0,
        true,
        false
    );
    if ( is_wp_error( $id ) ) {
        throw new RuntimeException( 'Could not insert synthetic attachment: ' . $id->get_error_message() );
    }
    update_attached_file( (int) $id, $path );
    update_post_meta( (int) $id, '_wp_attachment_metadata', [ 'width' => 900, 'height' => 640, 'file' => 'vio-s02c/' . basename( $path ), 'sizes' => [] ] );
    $GLOBALS['s02c_ids'][] = (int) $id;
    return [ (int) $id, $path ];
}
function s02c_race_attachment(): array {
    $uploads = wp_upload_dir();
    $directory_name = 'vio-s02c-race-' . wp_generate_password( 10, false, false );
    $directory = trailingslashit( $uploads['basedir'] ) . $directory_name;
    wp_mkdir_p( $directory );
    $source = trailingslashit( $directory ) . 'race-' . wp_generate_password( 10, false, false ) . '.jpg';
    $image = imagecreatetruecolor( 800, 500 );
    imagefill( $image, 0, 0, imagecolorallocate( $image, 60, 100, 160 ) );
    if ( ! imagejpeg( $image, $source, 90 ) ) {
        imagedestroy( $image );
        throw new RuntimeException( 'Race source fixture could not be written.' );
    }
    imagedestroy( $image );
    $id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S02C path-race fixture', 'post_status' => 'inherit' ], $source, 0, true, false );
    if ( is_wp_error( $id ) ) {
        throw new RuntimeException( $id->get_error_message() );
    }
    update_attached_file( (int) $id, $source );
    update_post_meta( (int) $id, '_wp_attachment_metadata', [ 'width' => 800, 'height' => 500, 'file' => $directory_name . '/' . basename( $source ), 'sizes' => [] ] );
    $GLOBALS['s02c_ids'][] = (int) $id;
    return [ (int) $id, $source, $directory ];
}

function s02c_backup( int $id, string $source ): array {
    $manager = new BackupManager();
    $path = $manager->create_backup_path( $id, $source );
    if ( '' === $path || ! copy( $source, $path ) ) {
        throw new RuntimeException( 'Could not create private synthetic backup.' );
    }
    $hash = hash_file( 'sha256', $path );
    update_post_meta( $id, '_vacimg_backup_path', $path );
    update_post_meta( $id, '_vacimg_backup_source_hash', $hash );
    $GLOBALS['s02c_backups'][] = $path;
    return [ $path, $hash ];
}
function s02c_queue_row( int $id ): int {
    global $wpdb;
    $table = $wpdb->prefix . 'vacimg_queue';
    return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE attachment_id = %d ORDER BY id DESC LIMIT 1", $id ) );
}
function s02c_trigger_name( string $suffix ): string {
    return 'vio_s02c_' . preg_replace( '/[^a-z0-9_]/i', '', $suffix ) . '_' . substr( md5( wp_generate_password( 20, false, false ) ), 0, 8 );
}
function s02c_drop_trigger( string $name ): void {
    global $wpdb;
    $wpdb->query( 'DROP TRIGGER IF EXISTS ' . sanitize_key( $name ) );
}

s02c_case( 'R03', static function () {
    [ $id, $source ] = s02c_attachment();
    [ $backup, $good_hash ] = s02c_backup( $id, $source );
    $before = hash_file( 'sha256', $source );
    update_post_meta( $id, '_vacimg_backup_source_hash', str_repeat( 'a', 64 ) );
    $result = ( new RestoreEngine() )->restore( $id );
    s02c_assert( empty( $result['success'] ), 'Checksum mismatch was reported as success.' );
    s02c_assert( hash_equals( $before, hash_file( 'sha256', $source ) ), 'Checksum rejection changed source bytes.' );
    s02c_assert( is_file( $backup ) && hash_equals( $good_hash, hash_file( 'sha256', $backup ) ), 'Checksum rejection damaged the backup.' );
    return 'mismatched recorded SHA-256 rejected; source and backup preserved';
} );

s02c_case( 'R04', static function () {
    [ $id, $source ] = s02c_attachment();
    [ $backup, $hash ] = s02c_backup( $id, $source );
    unlink( $source );
    $result = ( new RestoreEngine() )->restore( $id );
    s02c_assert( ! empty( $result['success'] ), 'Missing source could not be restored: ' . (string) ( $result['message'] ?? '' ) );
    s02c_assert( is_file( $source ) && hash_equals( $hash, hash_file( 'sha256', $source ) ), 'Restore from missing source did not reproduce backup bytes.' );
    s02c_assert( is_file( $backup ), 'Restore removed the only retained backup.' );
    return 'missing source recreated byte-for-byte from verified private backup';
} );

s02c_case( 'R06', static function () {
    [ $id, $source ] = s02c_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $before = hash_file( 'sha256', $source );
    $dir = dirname( $backup );
    chmod( $dir, 0500 );
    try {
        $result = ( new RestoreEngine() )->restore( $id );
    } finally {
        chmod( $dir, 0700 );
    }
    s02c_assert( empty( $result['success'] ), 'Restore succeeded with a non-writable private staging directory.' );
    s02c_assert( hash_equals( $before, hash_file( 'sha256', $source ) ), 'Staging-directory failure changed source bytes.' );
    s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Staging-directory failure damaged backup.' );
    return 'private stage directory denial failed safely; source and backup checksums preserved';
} );

s02c_case( 'R08', static function () {
    [ $id, $source ] = s02c_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $source_hash = hash_file( 'sha256', $source );
    $token      = str_repeat( 'C', 32 );
    $stage_path = dirname( $backup ) . '/.restore-' . $token . '.tmp';
    s02c_assert( mkdir( $stage_path, 0700 ), 'Could not create deterministic staging-path collision.' );
    $password_filter = static function ( string $password, int $length ) use ( $token ): string {
        return 32 === $length ? $token : $password;
    };
    add_filter( 'random_password', $password_filter, PHP_INT_MAX, 2 );
    try {
        $result = ( new RestoreEngine() )->restore( $id );
    } finally {
        remove_filter( 'random_password', $password_filter, PHP_INT_MAX );
        rmdir( $stage_path );
    }
    s02c_assert( empty( $result['success'] ), 'Restore succeeded when its temporary stage path was occupied by a directory.' );
    s02c_assert( hash_equals( $source_hash, hash_file( 'sha256', $source ) ), 'Temporary stage creation failure changed source bytes.' );
    s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Temporary stage creation failure damaged the backup.' );
    return 'deterministic temporary stage path collision failed safely; source and backup preserved';
} );

s02c_case( 'R05', static function () {
    [ $id, $source ] = s02c_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $before = hash_file( 'sha256', $source );
    $directory = dirname( $source );
    chmod( $directory, 0500 );
    try {
        $result = ( new RestoreEngine() )->restore( $id );
    } finally {
        chmod( $directory, 0700 );
    }
    s02c_assert( empty( $result['success'] ), 'Restore succeeded when the destination directory could not publish the replacement.' );
    s02c_assert( is_file( $source ) && hash_equals( $before, hash_file( 'sha256', $source ) ), 'Unwritable destination changed source bytes.' );
    s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Unwritable destination damaged backup.' );
    return 'rename/publication permission failure left source and backup intact';
} );

s02c_case( 'P01', static function () {
    [ $id, $source ] = s02c_attachment();
    [ $backup, $hash ] = s02c_backup( $id, $source );
    unlink( $source );
    $missing = $source . '.missing-target';
    symlink( $missing, $source );
    $result = ( new RestoreEngine() )->restore( $id );
    s02c_assert( ! empty( $result['success'] ), 'Restore failed to replace a broken source symlink with verified bytes.' );
    s02c_assert( is_file( $source ) && ! is_link( $source ) && hash_equals( $hash, hash_file( 'sha256', $source ) ), 'Broken symlink was not replaced byte-for-byte.' );
    s02c_assert( ! file_exists( $missing ) && is_file( $backup ), 'Restore wrote through the broken symlink or damaged the backup.' );
    return 'broken source symlink replaced atomically; target and backup preserved';
} );

s02c_case( 'P02', static function () {
    [ $id, $source ] = s02c_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $source_hash = hash_file( 'sha256', $source );
    $uploads = wp_upload_dir();
    $outside_dir = sys_get_temp_dir() . '/vio-s02c-parent-' . wp_generate_password( 10, false, false );
    mkdir( $outside_dir, 0700, true );
    $target = trailingslashit( $outside_dir ) . basename( $source );
    copy( $source, $target );
    $link_dir = trailingslashit( $uploads['basedir'] ) . 'vio-s02c-parentlink-' . wp_generate_password( 10, false, false );
    if ( ! symlink( $outside_dir, $link_dir ) ) {
        rmdir( $outside_dir );
        throw new RuntimeException( 'Could not create synthetic uploads parent symlink.' );
    }
    $redirected = trailingslashit( $link_dir ) . basename( $source );
    update_post_meta( $id, '_wp_attached_file', $redirected );
    try {
        $result = ( new RestoreEngine() )->restore( $id );
        s02c_assert( empty( $result['success'] ), 'Restore accepted a source parent resolving outside uploads.' );
        s02c_assert( is_file( $target ) && hash_equals( $source_hash, hash_file( 'sha256', $target ) ), 'Restore changed the outside sentinel through a symlinked parent.' );
        s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Symlink-parent rejection damaged the backup.' );
    } finally {
        update_attached_file( $id, $source );
        unlink( $link_dir );
        if ( is_file( $target ) ) {
            unlink( $target );
        }
        rmdir( $outside_dir );
    }
    return 'symlinked source parent outside uploads rejected before write; sentinel and backup preserved';
} );

s02c_case( 'P03', static function () {
    $default = wp_upload_dir();
    $custom = trailingslashit( $default['basedir'] ) . 'vio-s02c-custom-' . wp_generate_password( 10, false, false );
    $filter = static function ( array $uploads ) use ( $custom ): array {
        $uploads['basedir'] = $custom;
        $uploads['path'] = $custom;
        $uploads['baseurl'] = trailingslashit( $uploads['baseurl'] ) . basename( $custom );
        $uploads['url'] = $uploads['baseurl'];
        return $uploads;
    };
    add_filter( 'upload_dir', $filter, 999 );
    wp_upload_dir( null, true );
    try {
        [ $id, $source ] = s02c_attachment();
        [ $backup, $backup_hash ] = s02c_backup( $id, $source );
        $original_hash = hash_file( 'sha256', $source );
        $replacement = $source . '.replacement';
        $image = imagecreatetruecolor( 800, 500 );
        imagefill( $image, 0, 0, imagecolorallocate( $image, 170, 50, 90 ) );
        imagejpeg( $image, $replacement, 80 );
        imagedestroy( $image );
        copy( $replacement, $source );
        unlink( $replacement );
        $result = ( new RestoreEngine() )->restore( $id );
        s02c_assert( ! empty( $result['success'] ), 'Restore failed for a supported custom uploads path: ' . (string) ( $result['message'] ?? '' ) );
        s02c_assert( hash_equals( $original_hash, hash_file( 'sha256', $source ) ), 'Custom uploads restore did not preserve verified bytes.' );
        s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Custom uploads restore damaged backup.' );
        return 'supported custom uploads root restored verified bytes and retained backup';
    } finally {
        remove_filter( 'upload_dir', $filter, 999 );
        wp_upload_dir( null, true );
    }
} );

s02c_case( 'Q09', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue fixture.' );
    $queue_id = s02c_queue_row( $id );
    unlink( $source );
    $manager->start_queue();
    $result = ( new QueueProcessor( $manager ) )->process_batch( 1 );
    $table = $wpdb->prefix . 'vacimg_queue';
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT status, attempts, error_message FROM {$table} WHERE id = %d", $queue_id ) );
    s02c_assert( 'failed' === (string) $row->status && 1 === (int) $row->attempts, 'Missing-source job did not persist a failed state. row=' . wp_json_encode( $row ) . ' batch=' . wp_json_encode( $result ) . ' queue=' . $manager->get_queue_state() );
    s02c_assert( 1 === (int) $result['failed'] && 0 === (int) $result['completed'], 'Missing-source batch summary was inaccurate.' );
    return 'missing source persisted failed state and one attempt; no false completion';
} );

s02c_case( 'Q10', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment( false );
    $manager = new QueueManager();
    $hash = hash_file( 'sha256', $source );
    $accepted = $manager->add_attachment( $id );
    $table = $wpdb->prefix . 'vacimg_queue';
    $rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d", $id ) );
    s02c_assert( ! $accepted && 0 === $rows, 'Unsupported image bytes entered the queue.' );
    s02c_assert( hash_equals( $hash, hash_file( 'sha256', $source ) ), 'Unsupported source bytes changed.' );
    return 'unsupported/corrupt JPEG bytes rejected before queue insertion';
} );

s02c_case( 'Q12', static function () {
    global $wpdb;
    [ $id ] = s02c_attachment();
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue retry-boundary fixture.' );
    $queue_id = s02c_queue_row( $id );
    for ( $i = 0; $i < $manager->get_max_attempts(); ++$i ) {
        s02c_assert( $manager->mark_failed( $queue_id, 'S02C deterministic retry failure ' . $i ), 'Could not record retry attempt.' );
    }
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $manager->get_table_name() . ' WHERE id = %d', $queue_id ) );
    s02c_assert( 'failed' === (string) $row->status && $manager->get_max_attempts() === (int) $row->attempts, 'Attempt boundary did not persist.' );
    s02c_assert( $manager->is_retry_exhausted( $queue_id ) && ! $manager->retry_job( $queue_id ), 'Retry was allowed at/after the configured limit.' );
    return 'configured maximum=' . $manager->get_max_attempts() . '; exhausted retry remains failed';
} );

s02c_case( 'Q13', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue retry-accounting fixture.' );
    $queue_id = s02c_queue_row( $id );
    unlink( $source );
    $manager->start_queue();
    $first = ( new QueueProcessor( $manager ) )->process_batch( 1 );
    $table = $wpdb->prefix . 'vacimg_queue';
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $table . ' WHERE id = %d', $queue_id ) );
    s02c_assert( 1 === (int) $first['failed'] && 'failed' === (string) $row->status && 1 === (int) $row->attempts, 'First recoverable failure did not record one attempt.' );
    s02c_assert( $manager->retry_job( $queue_id ), 'First retry was rejected below the configured limit.' );
    $manager->start_queue();
    $second = ( new QueueProcessor( $manager ) )->process_batch( 1 );
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $table . ' WHERE id = %d', $queue_id ) );
    s02c_assert( 1 === (int) $second['failed'] && 'failed' === (string) $row->status && 2 === (int) $row->attempts, 'Second recoverable failure did not increment attempts exactly once.' );
    s02c_assert( copy( $backup, $source ) && hash_equals( $backup_hash, hash_file( 'sha256', $source ) ), 'Could not restore source bytes for successful retry.' );
    s02c_assert( $manager->retry_job( $queue_id ), 'Successful retry was rejected below the configured limit.' );
    $manager->start_queue();
    $third = ( new QueueProcessor( $manager ) )->process_batch( 1 );
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $table . ' WHERE id = %d', $queue_id ) );
    s02c_assert( 1 === (int) $third['completed'] && 'completed' === (string) $row->status && 2 === (int) $row->attempts, 'Successful retry changed the durable attempt count or failed to complete.' );
    s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Repeated retry damaged the private backup.' );
    return 'two recoverable failures incremented attempts once each; successful third run completed without another failure increment';
} );

s02c_case( 'Q14', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue pause/resume fixture.' );
    $queue_id = s02c_queue_row( $id );
    $manager->set_queue_state( 'paused' );
    $paused = ( new QueueProcessor( $manager ) )->process_batch( 1 );
    $table = $wpdb->prefix . 'vacimg_queue';
    $status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $queue_id ) );
    s02c_assert( 0 === (int) $paused['processed'] && 'pending' === $status, 'Paused queue processed pending work.' );
    $manager->start_queue();
    $resumed = ( new QueueProcessor( $manager ) )->process_batch( 1 );
    $status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $queue_id ) );
    s02c_assert( 'completed' === $status && 1 === (int) $resumed['completed'], 'Resumed queue did not process exactly one job.' );
    s02c_assert( is_file( $source ), 'Queue processing removed the source.' );
    return 'paused processing was gated; resumed processing completed exactly once';
} );

s02c_case( 'Q15', static function () {
    global $wpdb;
    [ $id ] = s02c_attachment();
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue cancellation fixture.' );
    $queue_id = s02c_queue_row( $id );
    s02c_assert( $manager->claim_job( $queue_id ), 'Could not set processing fixture.' );
    $deleted = $manager->cancel_queue();
    $table = $wpdb->prefix . 'vacimg_queue';
    $rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d", $id ) );
    s02c_assert( 1 === $deleted && 0 === $rows && 'idle' === $manager->get_queue_state(), 'Cancellation did not clear the claimed/pending synthetic row and set idle.' );
    return 'claimed job reset to pending then cancelled; queue idle';
} );

s02c_case( 'Q16', static function () {
    global $wpdb;
    [ $id ] = s02c_attachment();
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue attachment-deletion fixture.' );
    $table = $wpdb->prefix . 'vacimg_queue';
    $before = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d", $id ) );
    s02c_assert( 1 === $before, 'Expected exactly one pending queue row before deletion.' );
    wp_delete_attachment( $id, true );
    $after = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE attachment_id = %d", $id ) );
    s02c_assert( 0 === $after, 'Deleting a queued attachment left an orphaned queue row.' );
    return 'deleting an attachment removed its pending queue row';
} );

s02c_case( 'Q08', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    $source_hash = hash_file( 'sha256', $source );
    $webp_path = trailingslashit( dirname( $source ) ) . pathinfo( $source, PATHINFO_FILENAME ) . '.webp';
    file_put_contents( $webp_path, 'synthetic interrupted WebP output prefix' );
    $partial_hash = hash_file( 'sha256', $webp_path );
    s02c_assert( is_file( $webp_path ) && false === wp_get_image_mime( $webp_path ) && is_string( $partial_hash ), 'Could not establish a corrupt partial WebP fixture.' );
    echo 'Q08_PRE ' . wp_json_encode( [ 'path' => $webp_path, 'hash' => hash_file( 'sha256', $webp_path ), 'mime' => wp_get_image_mime( $webp_path ) ] ) . PHP_EOL;
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue partial-output fixture.' );
    $queue_id = s02c_queue_row( $id );
    echo 'Q08_ENQUEUED ' . wp_json_encode( [ 'path' => $webp_path, 'hash' => hash_file( 'sha256', $webp_path ), 'mime' => wp_get_image_mime( $webp_path ) ] ) . PHP_EOL;
    $manager->start_queue();
    $old_settings = get_option( 'vacimg_settings', false );
    $test_settings = is_array( $old_settings ) ? $old_settings : \VacuumImageOptimizer\Settings\CompressionSettings::get_defaults();
    $test_settings['generate_registered_derivatives'] = false;
    update_option( 'vacimg_settings', $test_settings, false );
    try {
        $result = ( new QueueProcessor( $manager ) )->process_batch( 1 );
        $table = $wpdb->prefix . 'vacimg_queue';
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $table . ' WHERE id = %d', $queue_id ) );
        $webp = (string) get_post_meta( $id, '_vacimg_webp_path', true );
        $backup = (string) get_post_meta( $id, '_vacimg_backup_path', true );
        if ( is_file( $backup ) ) {
            $GLOBALS['s02c_backups'][] = $backup;
        }
        $engine = (string) get_post_meta( $id, '_vacimg_engine_used', true );
        $final_hash = is_file( $webp ) ? hash_file( 'sha256', $webp ) : false;
        s02c_assert( 1 === (int) $result['completed'] && 0 === (int) $result['failed'] && 'completed' === (string) $row->status, 'Recovery of partial WebP output did not complete accurately.' );
        s02c_assert( is_file( $webp ) && 'image/webp' === wp_get_image_mime( $webp ), 'A partial WebP artifact was marked successful instead of being regenerated.' );
        s02c_assert( 'existing' !== $engine && is_string( $final_hash ) && ! hash_equals( $partial_hash, $final_hash ), 'The incomplete artifact was accepted as an existing output instead of regenerated.' );
        s02c_assert( hash_equals( $source_hash, hash_file( 'sha256', $source ) ), 'Partial WebP recovery changed original source bytes.' );
        s02c_assert( is_file( $backup ) && hash_equals( $source_hash, hash_file( 'sha256', $backup ) ), 'Partial WebP recovery did not preserve a byte-identical private backup.' );
        return 'responsive derivative generation disabled; invalid partial output was regenerated and source/backup hashes were preserved';
    } finally {
        if ( false === $old_settings ) {
            delete_option( 'vacimg_settings' );
        } else {
            update_option( 'vacimg_settings', $old_settings, false );
        }
    }
} );

s02c_case( 'Q07', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    $before = hash_file( 'sha256', $source );
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue completion-failure fixture.' );
    $queue_id = s02c_queue_row( $id );
    $table = $wpdb->prefix . 'vacimg_queue';
    $trigger = s02c_trigger_name( 'complete' );
    $sql = "CREATE TRIGGER {$trigger} BEFORE UPDATE ON {$table} FOR EACH ROW BEGIN IF NEW.id = {$queue_id} AND NEW.status = 'completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vio-s02c-completion-fault'; END IF; END";
    s02c_assert( false !== $wpdb->query( $sql ), 'Could not install deterministic completion-update fault: ' . $wpdb->last_error );
    try {
        $wpdb->save_queries = true;
        $wpdb->queries = [];
        $manager->start_queue();
        $result = ( new QueueProcessor( $manager ) )->process_batch( 1 );
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT status, attempts FROM {$table} WHERE id = %d", $queue_id ) );
        s02c_assert( 0 === (int) $result['completed'] && 1 === (int) $result['failed'] && in_array( (string) $row->status, [ 'failed', 'processing' ], true ), 'QueueProcessor reported completion or lost the recoverable job state when completion persistence failed. Summary=' . wp_json_encode( $result ) . ' row=' . wp_json_encode( $row ) . ' DB=' . $wpdb->last_error );
        $webp = (string) get_post_meta( $id, '_vacimg_webp_path', true );
        s02c_assert( is_file( $source ) && hash_equals( $before, hash_file( 'sha256', $source ) ), 'Successful optimization changed the protected original source.' );
        s02c_assert( is_file( $webp ) && 'image/webp' === wp_get_image_mime( $webp ), 'Successful optimization did not produce a valid WebP derivative before the queue-state fault.' );
        $query_tail = array_map( static fn( $q ) => $q[0], array_slice( $wpdb->queries, -12 ) );
        return 'completion persistence failure returned summary=' . wp_json_encode( $result ) . '; row=' . wp_json_encode( $row ) . '; recent queries=' . wp_json_encode( $query_tail );
    } finally {
        s02c_drop_trigger( $trigger );
    }
} );

s02c_case( 'R11', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $original_hash = hash_file( 'sha256', $source );
    $replacement = $source . '.replacement';
    $image = imagecreatetruecolor( 900, 640 );
    imagefill( $image, 0, 0, imagecolorallocate( $image, 150, 30, 70 ) );
    imagejpeg( $image, $replacement, 78 );
    imagedestroy( $image );
    copy( $replacement, $source );
    unlink( $replacement );
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id, true ), 'Could not enqueue restore database-failure fixture.' );
    $queue_id = s02c_queue_row( $id );
    $table = $wpdb->prefix . 'vacimg_queue';
    $trigger = s02c_trigger_name( 'deletepending' );
    $sql = "CREATE TRIGGER {$trigger} BEFORE DELETE ON {$table} FOR EACH ROW BEGIN IF OLD.id = {$queue_id} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vio-s02c-queue-delete-fault'; END IF; END";
    s02c_assert( false !== $wpdb->query( $sql ), 'Could not install deterministic queue-delete fault: ' . $wpdb->last_error );
    try {
        $result = ( new RestoreEngine() )->restore( $id );
        $pending = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d AND status = 'pending'", $queue_id ) );
        s02c_assert( empty( $result['success'] ), 'Restore returned success although pending queue cancellation failed.' );
        s02c_assert( is_file( $source ) && hash_equals( $original_hash, hash_file( 'sha256', $source ) ), 'Restore did not leave source at the verified original checksum.' );
        s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Queue cancellation DB failure damaged the backup.' );
        s02c_assert( 1 === $pending, 'Expected recoverable pending queue row after the injected delete failure.' );
    } finally {
        s02c_drop_trigger( $trigger );
    }
    $retry = ( new RestoreEngine() )->restore( $id );
    $pending_after_retry = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d AND status = 'pending'", $queue_id ) );
    s02c_assert( ! empty( $retry['success'] ) && 0 === $pending_after_retry, 'Restore retry did not cancel the recovered pending row.' );
    s02c_assert( hash_equals( $original_hash, hash_file( 'sha256', $source ) ) && is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Successful retry changed the restored original or backup.' );
    return 'first restore reported the DB failure with source/backup preserved; retry succeeded after DB recovery';
} );

s02c_case( 'R12', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $original_hash = hash_file( 'sha256', $source );
    $replacement = $source . '.replacement';
    $image = imagecreatetruecolor( 900, 640 );
    imagefill( $image, 0, 0, imagecolorallocate( $image, 180, 80, 20 ) );
    imagejpeg( $image, $replacement, 75 );
    imagedestroy( $image );
    copy( $replacement, $source );
    unlink( $replacement );
    update_post_meta( $id, '_vacimg_status', 'optimized' );
    $table = $wpdb->postmeta;
    $trigger = s02c_trigger_name( 'metaupdate' );
    $sql = "CREATE TRIGGER {$trigger} BEFORE UPDATE ON {$table} FOR EACH ROW BEGIN IF OLD.post_id = {$id} AND OLD.meta_key = '_vacimg_status' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'vio-s02c-meta-update-fault'; END IF; END";
    s02c_assert( false !== $wpdb->query( $sql ), 'Could not install deterministic metadata-update fault: ' . $wpdb->last_error );
    try {
        $result = ( new RestoreEngine() )->restore( $id );
        $status = (string) get_post_meta( $id, '_vacimg_status', true );
        s02c_assert( empty( $result['success'] ), 'Restore reported success despite failing to reset optimization metadata.' );
        s02c_assert( is_file( $source ) && hash_equals( $original_hash, hash_file( 'sha256', $source ) ), 'Metadata failure changed restored source bytes.' );
        s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Metadata failure damaged backup.' );
        s02c_assert( 'optimized' === $status, 'Fault injection did not retain the preexisting metadata value.' );
    } finally {
        s02c_drop_trigger( $trigger );
    }
    $retry = ( new RestoreEngine() )->restore( $id );
    s02c_assert( ! empty( $retry['success'] ) && 'pending' === (string) get_post_meta( $id, '_vacimg_status', true ), 'Restore retry did not reset the metadata after DB recovery.' );
    s02c_assert( hash_equals( $original_hash, hash_file( 'sha256', $source ) ) && is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Successful metadata retry changed source or backup.' );
    return 'first restore reported metadata DB failure; retry reset status and retained source/backup';
} );

s02c_case( 'Q20', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue upgrade-persistence fixture.' );
    $queue_id = s02c_queue_row( $id );
    $table = $wpdb->prefix . 'vacimg_queue';
    $version_option = 'vacimg_db_version';
    $old_version = get_option( $version_option, false );
    update_option( $version_option, '1.2.3', false );
    try {
        \VacuumImageOptimizer\Core\Installer::maybe_upgrade();
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts FROM ' . $table . ' WHERE id = %d', $queue_id ) );
        $count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $table . ' WHERE attachment_id = %d', $id ) );
        s02c_assert( 'pending' === (string) $row->status && 1 === $count, 'Upgrade changed or duplicated a pending job.' );
    } finally {
        if ( false === $old_version ) {
            delete_option( $version_option );
        } else {
            update_option( $version_option, $old_version, false );
        }
    }
    return 'database upgrade retained one pending queue row and ownership';
} );

s02c_case( 'Q21', static function () {
    global $wpdb;
    [ $id, $source ] = s02c_attachment();
    $manager = new QueueManager();
    s02c_assert( $manager->add_attachment( $id ), 'Could not enqueue deactivation fixture.' );
    $queue_id = s02c_queue_row( $id );
    \VacuumImageOptimizer\Core\Uninstaller::deactivate();
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT status FROM ' . $wpdb->prefix . 'vacimg_queue WHERE id = %d', $queue_id ) );
    s02c_assert( 'pending' === (string) $row->status, 'Deactivation deleted or altered a pending queue row.' );
    s02c_assert( false === wp_next_scheduled( 'vacimg_cleanup_backups' ), 'Deactivation left the cleanup Cron event scheduled.' );
    return 'deactivation removed cleanup Cron event while preserving pending queue work';
} );

s02c_case( 'Q22', static function () {
    \VacuumImageOptimizer\Core\Installer::activate();
    \VacuumImageOptimizer\Core\Installer::activate();
    $cron = _get_cron_array();
    $events = [];
    foreach ( (array) $cron as $timestamp => $hooks ) {
        if ( isset( $hooks['vacimg_cleanup_backups'] ) ) {
            foreach ( $hooks['vacimg_cleanup_backups'] as $event ) {
                $events[] = (int) $timestamp;
            }
        }
    }
    s02c_assert( 1 === count( $events ), 'Repeated activation did not retain exactly one cleanup Cron event.' );
    return 'two activation calls persisted exactly one cleanup Cron event';
} );

s02c_case( 'Q23', static function () {
    $timestamp = wp_next_scheduled( 'vacimg_cleanup_backups' );
    $cron = _get_cron_array();
    $persisted = false;
    if ( false !== $timestamp && isset( $cron[ $timestamp ]['vacimg_cleanup_backups'] ) ) {
        $persisted = true;
    }
    s02c_assert( $persisted, 'WordPress Cron did not persist the plugin cleanup event in the cron option.' );
    return 'actual WordPress Cron event and timestamp were present in persisted cron storage';
} );

s02c_case( 'R20', static function () {
    [ $id, $source, $source_directory ] = s02c_race_attachment();
    $manager = new BackupManager();
    $uploads = wp_upload_dir();
    $legacy_directory = trailingslashit( $manager->get_legacy_backup_directory() ) . basename( $source_directory );
    wp_mkdir_p( $legacy_directory );
    $legacy_path = trailingslashit( $legacy_directory ) . basename( $source );
    s02c_assert( copy( $source, $legacy_path ), 'Could not create synthetic legacy backup.' );
    $source_hash = hash_file( 'sha256', $source );
    $legacy_hash = hash_file( 'sha256', $legacy_path );
    update_post_meta( $id, '_vacimg_backup_path', $legacy_path );
    update_post_meta( $id, '_vacimg_backup_source_hash', $legacy_hash );
    $destination = $manager->create_backup_path( $id, $source );
    s02c_assert( '' !== $destination, 'Could not resolve the private migration destination.' );
    $token = str_repeat( 'M', 20 );
    $stage_collision = $destination . '.migrating-' . $token . '.tmp';
    s02c_assert( mkdir( $stage_collision, 0700 ), 'Could not create deterministic legacy migration staging collision.' );
    $counter = 0;
    $password_filter = static function ( string $password, int $length ) use ( &$counter, $token ): string {
        if ( 20 !== $length ) {
            return $password;
        }
        ++$counter;
        return 3 === $counter ? $token : str_repeat( chr( 64 + $counter ), 20 );
    };
    add_filter( 'random_password', $password_filter, PHP_INT_MAX, 2 );
    try {
        $failed = ( new BackupMigrator( $manager ) )->migrate_attachment( $id );
    } finally {
        remove_filter( 'random_password', $password_filter, PHP_INT_MAX );
        rmdir( $stage_collision );
    }
    s02c_assert( empty( $failed['ok'] ) && 'copy-failed' === (string) $failed['status'], 'Legacy migration did not report the temporary staging failure.' );
    s02c_assert( $legacy_path === (string) get_post_meta( $id, '_vacimg_backup_path', true ) && is_file( $legacy_path ) && hash_equals( $legacy_hash, hash_file( 'sha256', $legacy_path ) ), 'Failed migration did not preserve the legacy backup and its metadata.' );
    s02c_assert( hash_equals( $source_hash, hash_file( 'sha256', $source ) ) && ! file_exists( $destination ), 'Failed migration changed the source or created an unverified destination.' );
    $retried = ( new BackupMigrator( $manager ) )->migrate_attachment( $id );
    $private_path = (string) get_post_meta( $id, '_vacimg_backup_path', true );
    s02c_assert( ! empty( $retried['ok'] ) && $manager->is_attachment_backup_path( $private_path, $id ) && is_file( $private_path ) && hash_equals( $legacy_hash, hash_file( 'sha256', $private_path ) ), 'Legacy migration retry did not establish a verified private copy.' );
    s02c_assert( ! file_exists( $legacy_path ) && '' === (string) get_post_meta( $id, '_vacimg_backup_legacy_path', true ), 'Successful migration did not safely retire the verified legacy copy.' );
    $GLOBALS['s02c_backups'][] = $private_path;
    return 'legacy staging collision failed without changing source or legacy metadata; retry established a verified private backup';
} );

s02c_case( 'R13', static function () {
    [ $id, $source ] = s02c_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $derivative = dirname( $source ) . '/' . pathinfo( $source, PATHINFO_FILENAME ) . '.webp';
    s02c_assert( mkdir( $derivative, 0700 ), 'Could not create synthetic derivative-path collision.' );
    update_post_meta( $id, '_vacimg_webp_path', $derivative );
    update_post_meta( $id, '_vacimg_status', 'optimized' );
    $result = ( new RestoreEngine() )->restore( $id );
    $derivative_preserved = is_dir( $derivative );
    rmdir( $derivative );
    s02c_assert( empty( $result['success'] ), 'Restore reported success although a derivative path could not be removed.' );
    s02c_assert( is_file( $source ) && hash_equals( $backup_hash, hash_file( 'sha256', $source ) ), 'Derivative cleanup failure did not preserve restored original bytes.' );
    s02c_assert( $derivative_preserved && is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Derivative cleanup failure lost the collision evidence or private backup.' );
    $retry = ( new RestoreEngine() )->restore( $id );
    s02c_assert( ! empty( $retry['success'] ) && 'pending' === (string) get_post_meta( $id, '_vacimg_status', true ), 'Restore retry did not clear metadata after the derivative obstruction was removed.' );
    return 'derivative cleanup obstruction was reported; removing the obstruction allowed a safe restore retry';
} );

s02c_case( 'P04', static function () {
    [ $id, $source, $source_directory ] = s02c_race_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $replacement = $source . '.replacement';
    $image = imagecreatetruecolor( 800, 500 );
    imagefill( $image, 0, 0, imagecolorallocate( $image, 190, 50, 20 ) );
    imagejpeg( $image, $replacement, 72 );
    imagedestroy( $image );
    copy( $replacement, $source );
    wp_delete_file( $replacement );
    $source_hash = hash_file( 'sha256', $source );
    $outside = sys_get_temp_dir() . '/vio-s02c-race-outside-' . wp_generate_password( 10, false, false );
    mkdir( $outside, 0700, true );
    $sentinel = trailingslashit( $outside ) . basename( $source );
    file_put_contents( $sentinel, 'synthetic path-race sentinel' );
    $sentinel_hash = hash_file( 'sha256', $sentinel );
    $held_directory = $source_directory . '-held';
    $token = str_repeat( 'P', 32 );
    $swap_filter = static function ( string $password, int $length ) use ( $source_directory, $held_directory, $outside, $token ): string {
        if ( 32 === $length && ! is_link( $source_directory ) ) {
            if ( ! rename( $source_directory, $held_directory ) || ! symlink( $outside, $source_directory ) ) {
                throw new RuntimeException( 'Could not inject synthetic parent-path mutation.' );
            }
        }
        return 32 === $length ? $token : $password;
    };
    add_filter( 'random_password', $swap_filter, PHP_INT_MAX, 2 );
    $sentinel_unchanged = false;
    try {
        $result = ( new RestoreEngine() )->restore( $id );
        $sentinel_unchanged = is_file( $sentinel ) && hash_equals( $sentinel_hash, hash_file( 'sha256', $sentinel ) );
    } finally {
        remove_filter( 'random_password', $swap_filter, PHP_INT_MAX );
        if ( is_link( $source_directory ) ) {
            unlink( $source_directory );
        }
        if ( is_dir( $held_directory ) ) {
            rename( $held_directory, $source_directory );
        }
        if ( is_file( $sentinel ) ) {
            wp_delete_file( $sentinel );
        }
        if ( is_dir( $outside ) ) {
            rmdir( $outside );
        }
    }
    s02c_assert( empty( $result['success'] ), 'Restore accepted a parent-directory replacement between validation and publication.' );
    s02c_assert( is_file( $source ) && hash_equals( $source_hash, hash_file( 'sha256', $source ) ), 'Parent-path mutation changed the original source.' );
    s02c_assert( is_file( $backup ) && hash_equals( $backup_hash, hash_file( 'sha256', $backup ) ), 'Parent-path mutation damaged the private backup.' );
    s02c_assert( $sentinel_unchanged, 'Parent-path mutation changed the outside sentinel.' );
    return 'parent symlink was replaced after path validation; publication rejected the changed path and preserved source, backup, and sentinel';
} );

s02c_case( 'P05', static function () {
    [ $id, $source, $source_directory ] = s02c_race_attachment();
    [ $backup, $backup_hash ] = s02c_backup( $id, $source );
    $replacement = $source . '.replacement';
    $image = imagecreatetruecolor( 800, 500 );
    imagefill( $image, 0, 0, imagecolorallocate( $image, 190, 50, 20 ) );
    imagejpeg( $image, $replacement, 72 );
    imagedestroy( $image );
    copy( $replacement, $source );
    wp_delete_file( $replacement );
    $outside = sys_get_temp_dir() . '/vio-s02c-file-race-' . wp_generate_password( 10, false, false );
    mkdir( $outside, 0700, true );
    $sentinel = trailingslashit( $outside ) . 'target.jpg';
    file_put_contents( $sentinel, 'synthetic file-link sentinel' );
    $sentinel_hash = hash_file( 'sha256', $sentinel );
    $held_source = $source . '.held';
    $token = str_repeat( 'F', 32 );
    $swap_filter = static function ( string $password, int $length ) use ( $source, $held_source, $sentinel, $token ): string {
        if ( 32 === $length && ! is_link( $source ) ) {
            if ( ! rename( $source, $held_source ) || ! symlink( $sentinel, $source ) ) {
                throw new RuntimeException( 'Could not inject synthetic source-file symlink mutation.' );
            }
        }
        return 32 === $length ? $token : $password;
    };
    add_filter( 'random_password', $swap_filter, PHP_INT_MAX, 2 );
    try {
        $result = ( new RestoreEngine() )->restore( $id );
    } finally {
        remove_filter( 'random_password', $swap_filter, PHP_INT_MAX );
    }
    s02c_assert( ! empty( $result['success'] ), 'Atomic restore did not replace a mutated source-file symlink safely.' );
    s02c_assert( is_file( $source ) && ! is_link( $source ) && hash_equals( $backup_hash, hash_file( 'sha256', $source ) ), 'Source-file symlink mutation did not restore the verified backup bytes.' );
    s02c_assert( is_file( $sentinel ) && hash_equals( $sentinel_hash, hash_file( 'sha256', $sentinel ) ), 'Atomic replacement wrote through the source-file symlink.' );
    if ( is_file( $held_source ) ) {
        wp_delete_file( $held_source );
    }
    if ( is_dir( $outside ) ) {
        wp_delete_file( $sentinel );
        rmdir( $outside );
    }
    return 'source-file symlink replacement was atomically overwritten without changing the outside sentinel; backup preserved';
} );

// Remove only synthetic attachments/files created by this invocation.
global $wpdb;
$table = $wpdb->prefix . 'vacimg_queue';
foreach ( array_unique( $GLOBALS['s02c_ids'] ) as $id ) {
    $wpdb->delete( $table, [ 'attachment_id' => (int) $id ], [ '%d' ] );
    wp_delete_attachment( (int) $id, true );
}
foreach ( array_unique( $GLOBALS['s02c_backups'] ) as $path ) {
    if ( is_file( $path ) ) {
        wp_delete_file( $path );
    }
}
$summary = [
    'pass' => count( array_filter( $GLOBALS['s02c_results'], static fn( $r ) => 'PASS' === $r['status'] ) ),
    'fail' => count( array_filter( $GLOBALS['s02c_results'], static fn( $r ) => 'FAIL' === $r['status'] ) ),
    'results' => $GLOBALS['s02c_results'],
];
echo 'S02C_SUMMARY ' . wp_json_encode( $summary ) . PHP_EOL;
if ( $summary['fail'] > 0 ) {
    WP_CLI::halt( 1 );
}

