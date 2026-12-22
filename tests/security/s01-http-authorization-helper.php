<?php
/**
 * Isolated QA helper for the S01 HTTP authorization runner.
 * Never print generated session cookies or nonces into evidence.
 */
$docroot = getenv('VIO_S01_DOCUMENT_ROOT') ?: '/var/www/html';
$_SERVER['DOCUMENT_ROOT'] = $docroot;
require $docroot . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$request = json_decode((string) file_get_contents('php://stdin'), true);
if (!is_array($request) || empty($request['op'])) {
    fwrite(STDERR, "invalid request");
    exit(2);
}
$emit = static function ($value): void { echo wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); };
$hash_file = static function ($path): ?string { return is_string($path) && is_file($path) ? hash_file('sha256', $path) : null; };
$attachment_state = static function (int $id) use ($hash_file): array {
    $source = get_attached_file($id);
    $keys = ['_vacimg_backup_path', '_vacimg_backup_legacy_path', '_vacimg_backup_source_hash', '_vacimg_webp_path', '_vacimg_avif_path', '_vacimg_webp_url', '_vacimg_avif_url', '_vacimg_webp_size', '_vacimg_avif_size', '_vacimg_status', '_vacimg_error_message', '_vacimg_derivatives', '_wp_attachment_metadata', '_wp_attached_file'];
    $meta = [];
    foreach ($keys as $key) { $meta[$key] = get_post_meta($id, $key, true); }
    $files = [];
    foreach (['_vacimg_backup_path', '_vacimg_backup_legacy_path', '_vacimg_webp_path', '_vacimg_avif_path'] as $key) {
        $path = $meta[$key] ?? '';
        if (is_string($path) && '' !== $path) { $files[$key] = $hash_file($path); }
    }
    return ['id' => $id, 'owner' => absint(get_post_field('post_author', $id)), 'source_sha256' => $hash_file($source), 'files' => $files, 'meta_sha256' => hash('sha256', serialize($meta))];
};
$option_keys = ['vacimg_settings', 'vacimg_setup_wizard_status', 'vacimg_delivery_migration_state', 'vacimg_queue_state', 'vacimg_queue_last_scan_count', 'vacimg_backup_migration_cursor', 'vacimg_backup_migration_last_run', 'vacimg_backup_storage_context'];
$option_snapshot = static function () use ($option_keys, $wpdb): array {
    $out = [];
    foreach ($option_keys as $key) { $exists = $wpdb->get_var($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", $key)) === $key;
        $out[$key] = ['exists' => $exists, 'value' => get_option($key)]; }
    return $out;
};
$restore_options = static function (array $snapshot) use ($option_keys): void {
    foreach ($option_keys as $key) {
        if (!isset($snapshot[$key])) { continue; }
        if (!empty($snapshot[$key]['exists'])) { update_option($key, $snapshot[$key]['value'], false); } else { delete_option($key); }
        wp_cache_delete($key, 'options');
    }
};
switch ($request['op']) {
    case 'http':
        $method = strtoupper((string) ($request['method'] ?? 'GET'));
        $path = (string) ($request['path'] ?? '/');
        if ('' === $path || '/' !== $path[0] || false !== strpos($path, "\r") || false !== strpos($path, "\n")) { fwrite(STDERR, 'invalid HTTP path'); exit(12); }
        $request_host = (string) ( $request['host'] ?? wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ?? 'localhost' );
        $request_host = preg_replace( '/[^a-z0-9.\-:]/i', '', $request_host );
        $headers = ['Host: ' . ( '' !== $request_host ? $request_host : 'localhost' ), 'Connection: close'];
        $cookie_parts = [];
        foreach ((array) ($request['cookies'] ?? []) as $cookie_pair) {
            if (is_array($cookie_pair) && 2 === count($cookie_pair)) {
                $cookie_parts[] = (string) $cookie_pair[0] . '=' . rawurlencode((string) $cookie_pair[1]);
            }
        }
        if (!empty($cookie_parts)) { $headers[] = 'Cookie: ' . implode('; ', $cookie_parts); }
        if (!empty($request['referer'])) { $headers[] = 'Referer: ' . (string) $request['referer']; }
        $form = '';
        if (is_array($request['fields'] ?? null)) {
            $encoded = [];
            foreach ($request['fields'] as $field) {
                if (is_array($field) && 2 === count($field)) {
                    $encoded[] = urlencode((string) $field[0]) . '=' . urlencode((string) $field[1]);
                }
            }
            $form = implode('&', $encoded);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $form, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 190]]);
        $body = @file_get_contents('http://127.0.0.1' . $path, false, $context);
        $body = is_string($body) ? $body : '';
        $response_headers = isset($http_response_header) && is_array($http_response_header) ? $http_response_header : [];
        $response = ['status' => 0, 'content_type' => '', 'content_length' => '', 'cache_control' => '', 'pragma' => '', 'location' => ''];
        foreach ($response_headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $match)) { $response['status'] = (int) $match[1]; continue; }
            $parts = explode(':', $line, 2);
            if (2 !== count($parts)) { continue; }
            $key = strtolower(trim($parts[0]));
            $value = trim($parts[1]);
            if (in_array($key, ['content-type', 'content-length', 'cache-control', 'pragma', 'location'], true)) { $response[str_replace('-', '_', $key)] = $value; }
        }
        $location_query = [];
        $location_parts = wp_parse_url($response['location']);
        if (is_array($location_parts) && isset($location_parts['query'])) { parse_str($location_parts['query'], $location_query); }
        $decoded_body = json_decode($body, true);
        $emit([
            'json_success' => is_array($decoded_body) ? ($decoded_body['success'] ?? null) : null,
            'body_has_xss_marker' => false !== strpos($body, 'vio_s01_xss'),
            'body_has_xss_payload' => false !== strpos($body, '<script>vio_s01_xss</script>'),
            'body_has_csv_neutralized' => false !== strpos($body, "'=VIO_S01_CSV"),
            'status' => $response['status'],
            'body_bytes' => strlen($body),
            'body_sha256' => hash('sha256', $body),
            'content_type' => $response['content_type'],
            'content_length' => $response['content_length'],
            'cache_control' => $response['cache_control'],
            'pragma' => $response['pragma'],
            'notice' => sanitize_key((string) ($location_query['vacimg_notice'] ?? '')),
            'notice_message' => sanitize_text_field((string) ($location_query['vacimg_message'] ?? '')),
            'body_has_denial' => false !== stripos($body, 'not allowed') || '-1' === trim($body),
            'body_has_private_path' => false !== strpos($body, '/var/www/') || false !== strpos($body, '.vacuum-image-optimizer-backups'),
            'error_text' => $response['status'] >= 400 ? substr(sanitize_textarea_field(wp_strip_all_tags($body)), 0, 240) : '',
        ]);
        break;

    case 'bootstrap':
        $roles = ['administrator', 'editor', 'author', 'contributor', 'subscriber'];
        $suffix = preg_replace('/[^a-z0-9]/', '', (string) ($request['suffix'] ?? 's01'));
        $fixture_id = absint($request['fixture_id'] ?? 0);
        $fixture = get_post($fixture_id);
        if (!$fixture || 'attachment' !== $fixture->post_type || !wp_attachment_is_image($fixture_id)) { fwrite(STDERR, "invalid synthetic fixture"); exit(3); }
        $original_owner = absint($fixture->post_author);
        $current_source = get_attached_file($fixture_id);
        if (is_string($current_source) && is_file($current_source)) {
            update_post_meta($fixture_id, '_vio_s01_expected_hash', hash_file('sha256', $current_source));
        }
        $created = [];
        $sessions = [];
        foreach ($roles as $role) {
            $username = 'vio_s01_' . str_replace('_', '', $role) . '_' . $suffix;
            $existing = get_user_by('login', $username);
            if ($existing) { $uid = absint($existing->ID); wp_update_user(['ID' => $uid, 'role' => $role]); }
            else { $uid = wp_insert_user(['user_login' => $username, 'user_pass' => wp_generate_password(48, true, true), 'user_email' => $username . '@example.invalid', 'role' => $role]); }
            if (is_wp_error($uid) || 0 === absint($uid)) { foreach ($created as $created_id) { wp_delete_user($created_id, 1); } fwrite(STDERR, "could not create synthetic QA role user"); exit(4); }
            $uid = absint($uid);
            $created[] = $uid;
            $expiration = time() + HOUR_IN_SECONDS;
            $token = WP_Session_Tokens::get_instance($uid)->create($expiration);
            $cookie = wp_generate_auth_cookie($uid, $expiration, 'logged_in', $token);
            $auth_cookie = wp_generate_auth_cookie($uid, $expiration, 'auth', $token);
            $_COOKIE[LOGGED_IN_COOKIE] = $cookie;
            $_COOKIE[AUTH_COOKIE] = $auth_cookie;
            wp_set_current_user($uid);
            $nonces = ['queue' => wp_create_nonce('vacimg_queue_ajax'), 'wizard_save' => wp_create_nonce('vacimg_save_wizard'), 'wizard_skip' => wp_create_nonce('vacimg_skip_wizard'), 'export' => wp_create_nonce('vacimg_export_report'), 'settings' => wp_create_nonce('vacimg_compression_settings-options'), 'legacy_migrate' => wp_create_nonce('vacimg_migrate_backups')];
            foreach (['vacimg_optimize_image', 'vacimg_generate_webp', 'vacimg_generate_avif', 'vacimg_regenerate_webp', 'vacimg_restore_original'] as $action) { $nonces[$action] = wp_create_nonce($action . '_' . $fixture_id); }
            $sessions[$role] = ['user_id' => $uid, 'cookies' => [[LOGGED_IN_COOKIE, $cookie], [AUTH_COOKIE, $auth_cookie]], 'nonces' => $nonces];
        }
        wp_set_current_user(0);
        $emit(['users' => $sessions, 'user_ids' => $created, 'fixture_id' => $fixture_id, 'original_owner' => $original_owner, 'network_admins' => is_multisite() ? get_site_option('site_admins', []) : [], 'options' => $option_snapshot()]);
        break;
    case 'seed_csv':
        $id = absint($request['fixture_id'] ?? 0);
        if ('attachment' !== get_post_type($id) || 0 !== strpos((string) get_the_title($id), 'VIO S01 synthetic')) { fwrite(STDERR, 'synthetic attachment required'); exit(27); }
        $old = ['exists' => metadata_exists('post', $id, '_vacimg_error_message'), 'value' => get_post_meta($id, '_vacimg_error_message', true)];
        update_post_meta($id, '_vacimg_error_message', '=VIO_S01_CSV');
        $emit($old);
        break;
    case 'restore_csv':
        $id = absint($request['fixture_id'] ?? 0);
        if ('attachment' !== get_post_type($id) || 0 !== strpos((string) get_the_title($id), 'VIO S01 synthetic')) { fwrite(STDERR, 'synthetic attachment required'); exit(28); }
        $old = (array) ($request['old'] ?? []);
        if (!empty($old['exists'])) { update_post_meta($id, '_vacimg_error_message', $old['value']); }
        else { delete_post_meta($id, '_vacimg_error_message'); }
        $emit(['restored' => true]);
        break;
    case 'multisite_prepare':
        if (!is_multisite()) { fwrite(STDERR, 'multisite required'); exit(20); }
        $ids = array_map('absint', (array) ($request['user_ids'] ?? []));
        foreach ($ids as $uid) {
            $user = get_user_by('id', $uid);
            if (!$user || 0 !== strpos($user->user_login, 'vio_s01_')) { fwrite(STDERR, 'invalid synthetic user'); exit(21); }
        }
        $super = absint($request['super_id'] ?? 0);
        $other = absint($request['other_id'] ?? 0);
        if (!in_array($super, $ids, true) || !in_array($other, $ids, true)) { fwrite(STDERR, 'invalid synthetic role'); exit(22); }
        $site = get_current_blog_id();
        $other_site = 0;
        foreach (get_sites(['fields' => 'ids', 'number' => 100]) as $site_id) {
            if (absint($site_id) !== $site) { $other_site = absint($site_id); break; }
        }
        if (!$other_site) { fwrite(STDERR, 'second site required'); exit(23); }
        $admin_list = get_site_option('site_admins', []);
        if (!grant_super_admin($super) || is_wp_error(add_user_to_blog($other_site, $other, 'administrator'))) { fwrite(STDERR, 'role setup failed'); exit(24); }
        remove_user_from_blog($other, $site);
        switch_to_blog($other_site);
        try { $other_admin = user_can($other, 'manage_options'); } finally { restore_current_blog(); }
        $other_denied_here = !user_can($other, 'manage_options');
        $emit(['site_id' => $site, 'other_site_id' => $other_site, 'other_path' => wp_parse_url(get_home_url($other_site, '/'), PHP_URL_PATH), 'other_host' => wp_parse_url(get_home_url($other_site, '/'), PHP_URL_HOST),
            'super' => is_super_admin($super), 'other_admin' => $other_admin,
            'other_denied_here' => $other_denied_here, 'original_admins' => $admin_list]);
        break;
    case 'multisite_cleanup':
        if (!is_multisite()) { fwrite(STDERR, 'multisite required'); exit(25); }
        $ids = array_map('absint', (array) ($request['user_ids'] ?? []));
        foreach ($ids as $uid) {
            $user = get_user_by('id', $uid);
            if (!$user || 0 !== strpos($user->user_login, 'vio_s01_')) { fwrite(STDERR, 'invalid synthetic user'); exit(26); }
        }
        $fixture_id = absint($request['fixture_id'] ?? 0);
        $owner = absint($request['original_owner'] ?? 1);
        if ($fixture_id) { wp_update_post(['ID' => $fixture_id, 'post_author' => $owner]); }
        require_once ABSPATH . 'wp-admin/includes/ms.php';
        foreach ($ids as $uid) {
            WP_Session_Tokens::get_instance($uid)->destroy_all();
            wpmu_delete_user($uid);
        }
        if (isset($request['original_admins']) && is_array($request['original_admins'])) { update_site_option('site_admins', $request['original_admins']); }
        $restore_options((array) ($request['options'] ?? []));
        $emit(['cleaned' => count($ids)]);
        break;
    case 'snapshot':
        $fixture_id = absint($request['fixture_id'] ?? 0);
        ( new \VacuumImageOptimizer\Backup\BackupManager() )->get_backup_directory();
        $queue_table = $wpdb->prefix . 'vacimg_queue';
        $queue_rows = $wpdb->get_results("SELECT * FROM {$queue_table} ORDER BY id ASC", ARRAY_A);
        $meta_rows = $wpdb->get_results($wpdb->prepare("SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) ORDER BY meta_id ASC", '_vacimg_status', '_vacimg_error_message'), ARRAY_A);
        $emit(['fixture' => $attachment_state($fixture_id), 'options' => $option_snapshot(), 'queue_rows' => is_array($queue_rows) ? $queue_rows : [], 'queue_meta_rows' => is_array($meta_rows) ? $meta_rows : []]);
        break;
    case 'create_legacy_probe':
        $owner = absint($request['owner'] ?? 1);
        $tag = sanitize_file_name((string) ($request['tag'] ?? 's01-probe'));
        $name = 'vio-s01-legacy-' . $tag . '.jpg';
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) { fwrite(STDERR, 'GD JPEG unavailable'); exit(8); }
        $image = imagecreatetruecolor(96, 64);
        $color = imagecolorallocate($image, 29, 113, 227);
        imagefill($image, 0, 0, $color);
        ob_start(); imagejpeg($image, null, 88); $bytes = (string) ob_get_clean(); imagedestroy($image);
        $upload = wp_upload_bits($name, null, $bytes);
        if (!empty($upload['error'])) { fwrite(STDERR, 'synthetic upload failed'); exit(9); }
        $id = wp_insert_attachment(['post_mime_type' => 'image/jpeg', 'post_title' => 'VIO S01 legacy privacy fixture', 'post_status' => 'inherit', 'post_author' => $owner], $upload['file']);
        if (is_wp_error($id) || 0 === absint($id)) { fwrite(STDERR, 'synthetic attachment failed'); exit(10); }
        $manager = new \VacuumImageOptimizer\Backup\BackupManager();
        $uploads = wp_get_upload_dir();
        $relative_dir = trim((string) ($uploads['subdir'] ?? ''), '/');
        $legacy = trailingslashit($manager->get_legacy_backup_directory()) . ($relative_dir ? $relative_dir . '/' : '') . wp_basename($upload['file']);
        $legacy_bytes = $bytes;
        if (!empty($request['synthetic_exif'])) {
            $description = "S01-test\0";
            $tiff = "II*\0" . pack('V', 8) . pack('v', 1);
            $tiff .= pack('v', 0x010e) . pack('v', 2) . pack('V', strlen($description)) . pack('V', 26);
            $tiff .= pack('V', 0) . $description;
            $exif = "Exif\0\0" . $tiff;
            $legacy_bytes = substr($bytes, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($bytes, 2);
        }
        if (!wp_mkdir_p(dirname($legacy)) || false === file_put_contents($legacy, $legacy_bytes)) { fwrite(STDERR, 'legacy fixture failed'); exit(11); }
        if (function_exists('posix_getpwnam')) {
            $www = posix_getpwnam('www-data');
            if (is_array($www) && isset($www['uid'], $www['gid'])) {
                @chown(dirname($legacy), (int) $www['uid']); @chgrp(dirname($legacy), (int) $www['gid']); @chmod(dirname($legacy), 0700);
                @chown($legacy, (int) $www['uid']); @chgrp($legacy, (int) $www['gid']); @chmod($legacy, 0600);
            }
        }
        $hash = hash_file('sha256', $upload['file']);
        update_post_meta($id, '_vacimg_backup_path', wp_normalize_path($legacy));
        update_post_meta($id, '_vacimg_backup_source_hash', hash_file('sha256', $legacy));
        update_post_meta($id, '_vio_s01_legacy_probe_path', wp_normalize_path($legacy));
        $uploads = wp_get_upload_dir();
        $legacy_url = trailingslashit($uploads['baseurl']) . 'vacimg-backups/' . ($relative_dir ? $relative_dir . '/' : '') . rawurlencode(wp_basename($upload['file']));
        $emit(['attachment_id' => absint($id), 'legacy_url_path' => wp_make_link_relative($legacy_url), 'source_sha256' => $hash, 'legacy_sha256' => hash_file('sha256', $legacy), 'legacy_has_exif' => false !== strpos($legacy_bytes, "Exif\0\0"), 'source_has_exif' => false !== strpos($bytes, "Exif\0\0"), 'owner' => $owner]);
        break;
    case 'migrate_probe':
        $id = absint($request['fixture_id'] ?? 0);
        $result = ( new \VacuumImageOptimizer\Backup\BackupMigrator() )->migrate_attachment($id);
        $emit(['ok' => !empty($result['ok']), 'status' => (string) ($result['status'] ?? '')]);
        break;
    case 'legacy_probe_state':
        $id = absint($request['fixture_id'] ?? 0);
        $path = get_post_meta($id, '_vacimg_backup_path', true);
        $manager = new \VacuumImageOptimizer\Backup\BackupManager();
        $legacy_marker = get_post_meta($id, '_vacimg_backup_legacy_path', true);
        $legacy_path = get_post_meta($id, '_vio_s01_legacy_probe_path', true);
        $emit(['fixture' => $attachment_state($id), 'backup_path_legacy' => is_string($path) && $manager->is_legacy_backup_path($path), 'backup_path_private' => is_string($path) && $manager->is_valid_backup_path($path), 'legacy_file_exists' => is_string($legacy_path) && is_file($legacy_path), 'legacy_marker' => is_string($legacy_marker) && '' !== $legacy_marker]);
        break;
    case 'attachment_nonce':
        $uid = absint($request['user_id'] ?? 0);
        $id = absint($request['attachment_id'] ?? 0);
        $action = sanitize_key((string) ($request['action'] ?? ''));
        foreach ((array) ($request['cookies'] ?? []) as $cookie_pair) {
            if (is_array($cookie_pair) && 2 === count($cookie_pair)) { $_COOKIE[(string) $cookie_pair[0]] = (string) $cookie_pair[1]; }
        }
        wp_set_current_user($uid);
        $emit(['nonce' => wp_create_nonce($action . '_' . $id)]);
        break;
    case 'fix_fixture_permissions':
        $id = absint($request['fixture_id'] ?? 0);
        $manager = new \VacuumImageOptimizer\Backup\BackupManager();
        $path = get_post_meta($id, '_vacimg_backup_path', true);
        $uid = function_exists('posix_getpwnam') ? posix_getpwnam('www-data') : false;
        if (!is_array($uid) || !is_string($path) || !$manager->is_valid_backup_path($path)) { fwrite(STDERR, 'invalid QA fixture private path'); exit(13); }
        $root = $manager->get_backup_directory();
        $directory = dirname($path);
        while ($directory !== dirname($root) && $manager->is_valid_backup_path(trailingslashit($directory) . 'probe')) {
            @chown($directory, (int) $uid['uid']); @chgrp($directory, (int) $uid['gid']); @chmod($directory, 0700);
            if ($directory === $root) { break; }
            $directory = dirname($directory);
        }
        @chown($path, (int) $uid['uid']); @chgrp($path, (int) $uid['gid']); @chmod($path, 0600);
        $uploads = wp_get_upload_dir();
        $upload_root = realpath((string) ($uploads['basedir'] ?? ''));
        $make_web_owned = static function ($file) use ($upload_root, $uid): void {
            if (!is_string($file) || '' === $file || !is_file($file) || !is_string($upload_root)) { return; }
            $real_file = realpath($file);
            $real_parent = realpath(dirname($file));
            if (!is_string($real_file) || !is_string($real_parent) || 0 !== strpos(wp_normalize_path($real_file), trailingslashit(wp_normalize_path($upload_root)))) { return; }
            @chown($real_parent, (int) $uid['uid']); @chgrp($real_parent, (int) $uid['gid']); @chmod($real_parent, 0755);
            @chown($real_file, (int) $uid['uid']); @chgrp($real_file, (int) $uid['gid']); @chmod($real_file, 0644);
        };
        $make_web_owned(get_attached_file($id));
        foreach (['_vacimg_webp_path', '_vacimg_avif_path'] as $meta_key) { $make_web_owned(get_post_meta($id, $meta_key, true)); }
        $derivatives = get_post_meta($id, '_vacimg_derivatives', true);
        if (is_array($derivatives)) {
            foreach ($derivatives as $formats) {
                if (!is_array($formats)) { continue; }
                foreach ($formats as $entry) {
                    if (is_array($entry)) { $make_web_owned($entry['path'] ?? ''); }
                }
            }
        }
        foreach (['webp', 'avif'] as $format) {
            $derivative_id = absint(get_post_meta($id, '_vacimg_' . $format . '_attachment_id', true));
            if ($derivative_id > 0) { $make_web_owned(get_attached_file($derivative_id)); }
        }
        $emit(['fixture_ready' => is_readable($path), 'source_ready' => is_writable(dirname((string) get_attached_file($id))), 'hash' => hash_file('sha256', $path)]);
        break;
    case 'set_owner':
        $id = absint($request['fixture_id'] ?? 0); $owner = absint($request['owner'] ?? 0);
        $emit(['ok' => (bool) wp_update_post(['ID' => $id, 'post_author' => $owner]), 'state' => $attachment_state($id)]);
        break;
    case 'prepare_restore':
        $id = absint($request['fixture_id'] ?? 0); $source = get_attached_file($id);
        if (!is_string($source) || !is_file($source) || !function_exists('imagecreatetruecolor')) { fwrite(STDERR, "missing synthetic image or GD"); exit(5); }
        $expected = (string) get_post_meta($id, '_vio_s01_expected_hash', true);
        if ('' === $expected) { $expected = hash_file('sha256', $source); update_post_meta($id, '_vio_s01_expected_hash', $expected); }
        $image = imagecreatetruecolor(96, 64); $color = imagecolorallocate($image, 241, 13, 167); imagefill($image, 0, 0, $color);
        ob_start(); imagejpeg($image, null, 86); $bytes = (string) ob_get_clean(); imagedestroy($image);
        if (false === file_put_contents($source, $bytes)) { fwrite(STDERR, "could not alter synthetic QA source"); exit(6); }
        $emit(['expected_sha256' => $expected, 'replacement_sha256' => hash_file('sha256', $source)]);
        break;
    case 'verify_restored':
        $id = absint($request['fixture_id'] ?? 0); $source = get_attached_file($id); $expected = (string) get_post_meta($id, '_vio_s01_expected_hash', true); $actual = is_string($source) && is_file($source) ? hash_file('sha256', $source) : '';
        $emit(['restored' => '' !== $expected && hash_equals($expected, (string) $actual), 'source_sha256' => $actual, 'backup_exists' => is_file((string) get_post_meta($id, '_vacimg_backup_path', true))]);
        break;
    case 'recover_fixture':
        $id = absint($request['fixture_id'] ?? 0);
        $expected = (string) ($request['expected_sha256'] ?? '');
        $source = get_attached_file($id);
        $actual = is_string($source) && is_file($source) ? hash_file('sha256', $source) : '';
        $result = ['success' => true, 'restored' => hash_equals($expected, (string) $actual), 'source_sha256' => $actual];
        if ('' !== $expected && !hash_equals($expected, (string) $actual)) {
            $result = (new \VacuumImageOptimizer\Engine\RestoreEngine())->restore($id);
            $source = get_attached_file($id);
            $actual = is_string($source) && is_file($source) ? hash_file('sha256', $source) : '';
            $result['restored'] = hash_equals($expected, (string) $actual);
            $result['source_sha256'] = $actual;
        }
        $emit($result);
        break;
    case 'restore_snapshot':
        $snapshot = is_array($request['snapshot'] ?? null) ? $request['snapshot'] : [];
        $table = $wpdb->prefix . 'vacimg_queue';
        $wpdb->query("DELETE FROM {$table}");
        foreach ((array) ($snapshot['queue_rows'] ?? []) as $row) { $wpdb->insert($table, $row); }
        foreach (['_vacimg_status', '_vacimg_error_message'] as $key) { $wpdb->delete($wpdb->postmeta, ['meta_key' => $key], ['%s']); }
        foreach ((array) ($snapshot['queue_meta_rows'] ?? []) as $row) { $wpdb->insert($wpdb->postmeta, $row, ['%d', '%d', '%s', '%s']); }
        $restore_options((array) ($snapshot['options'] ?? []));
        $emit(['restored' => true, 'fixture' => $attachment_state(absint($request['fixture_id'] ?? 0))]);
        break;
    case 'restore_options':
        $restore_options((array) ($request['options'] ?? [])); $emit(['restored' => true]); break;
    case 'cleanup':
        $ids = array_map('absint', (array) ($request['user_ids'] ?? [])); $fixture_id = absint($request['fixture_id'] ?? 0); $owner = absint($request['original_owner'] ?? 1);
        if ($fixture_id > 0) { wp_update_post(['ID' => $fixture_id, 'post_author' => $owner]); }
        foreach ($ids as $uid) { if ($uid > 0 && get_user_by('id', $uid)) { WP_Session_Tokens::get_instance($uid)->destroy_all(); wp_delete_user($uid, $owner > 0 ? $owner : 1); } }
        wp_set_current_user(0); $restore_options((array) ($request['options'] ?? []));
        $emit(['cleaned' => count($ids), 'fixture_owner_restored' => true, 'options_restored' => true]); break;
    default:
        fwrite(STDERR, "unsupported operation"); exit(7);
}
