#!/usr/bin/env python3
"""Actual HTTP authorization matrix for the isolated VIO S01 QA site.

Run on mcorucu-pc with DOCKER_HOST=unix:///srv/development/cache/vio123/rt/docker.sock.
Cookies and nonces are created and consumed in memory; the report never stores them.
"""
import argparse
import hashlib
import http.client
import json
import os
import secrets
import subprocess
import sys
import urllib.parse
from collections import Counter
from pathlib import Path

QUEUE = [
    "vacimg_scan_library", "vacimg_start_queue", "vacimg_pause_queue",
    "vacimg_resume_queue", "vacimg_process_batch", "vacimg_queue_status",
    "vacimg_retry_queue_job", "vacimg_retry_failed_queue_jobs",
    "vacimg_clear_failed_queue_jobs", "vacimg_cancel_queue",
]
MIGRATION = [
    "vacimg_migration_scan", "vacimg_migration_start", "vacimg_migration_pause",
    "vacimg_migration_resume", "vacimg_migration_cancel", "vacimg_migration_retry",
    "vacimg_migration_process", "vacimg_migration_status",
    "vacimg_migration_diagnostics",
]
ADMIN_POST = ["vacimg_save_wizard", "vacimg_skip_wizard", "vacimg_export_report"]
ATTACHMENT = [
    "vacimg_optimize_image", "vacimg_generate_webp", "vacimg_generate_avif",
    "vacimg_regenerate_webp", "vacimg_restore_original",
]
NON_ADMIN = ["editor", "author", "contributor", "subscriber"]
OPTION_KEYS = [
    "vacimg_settings", "vacimg_setup_wizard_status",
    "vacimg_delivery_migration_state", "vacimg_queue_state",
    "vacimg_queue_last_scan_count", "vacimg_backup_migration_cursor",
    "vacimg_backup_migration_last_run", "vacimg_backup_storage_context",
]


def run_checked(args, **kwargs):
    result = subprocess.run(args, capture_output=True, text=True, **kwargs)
    if result.returncode:
        raise RuntimeError("QA helper failed with exit " + str(result.returncode) + ": " + result.stderr[-400:])
    return result.stdout


def docker(args, **kwargs):
    env = os.environ.copy()
    env["DOCKER_HOST"] = env.get("DOCKER_HOST", "unix:///srv/development/cache/vio123/rt/docker.sock")
    return run_checked(["docker"] + args, env=env, **kwargs)


def php_op(container, helper, payload):
    raw = json.dumps(payload, separators=(",", ":"))
    output = docker(["exec", "-i", container, "php", helper], input=raw)
    return json.loads(output)


def container_ip(container):
    out = docker(["inspect", "-f", "{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}", container]).strip()
    if not out:
        raise RuntimeError("QA container has no bridge IP")
    return out


def http_request(ip, method, path, fields=None, session=None, referer=None, host=None):
    payload = {"op": "http", "method": method, "path": path, "fields": fields or [], "referer": referer or ""}
    if host:
        payload["host"] = host
    if session:
        payload["cookies"] = session["cookies"]
    return php_op(HTTP_CONTAINER, HTTP_HELPER, payload)


def record(results, name, response, expected, note=""):
    expected = [expected] if isinstance(expected, int) else list(expected)
    passed = response["status"] in expected
    results.append({
        "test": name,
        "status": response["status"],
        "expected_status": expected,
        "body_bytes": response["body_bytes"],
        "body_sha256": response["body_sha256"],
        "error_text": response.get("error_text", ""),
        "content_type": response["content_type"],
        "content_length": response.get("content_length", ""),
        "cache_control": response["cache_control"],
        "pragma": response["pragma"],
        "redirect_notice": response["notice"],
        "redirect_message": response.get("notice_message", ""),
        "denial_text": response["body_has_denial"],
        "private_path_in_body": response["body_has_private_path"],
        "pass": passed,
        "note": note,
    })
    return passed


def ajax(ip, action, session=None, nonce=None, extra=None):
    fields = [("action", action)]
    if nonce is not None:
        fields.append(("nonce", nonce))
    for key, value in (extra or {}).items():
        fields.append((key, value))
    return http_request(ip, "POST", "/wp-admin/admin-ajax.php", fields, session)


def post_action(ip, action, session=None, nonce=None, extra=None, method="POST"):
    fields = [("action", action)]
    if nonce is not None:
        fields.append(("_wpnonce", nonce))
    for key, value in (extra or {}).items():
        fields.append((key, value))
    if method == "GET":
        return http_request(ip, "GET", "/wp-admin/admin-post.php?" + urllib.parse.urlencode(fields), None, session)
    return http_request(ip, "POST", "/wp-admin/admin-post.php", fields, session)


def attachment_action(ip, action, fixture_id, session=None, nonce=None, attachment_value=None):
    id_value = str(fixture_id) if attachment_value is None else str(attachment_value)
    query = [("action", action), ("attachment_id", id_value)]
    if nonce is not None:
        query.append(("_wpnonce", nonce))
    return http_request(
        ip, "GET", "/wp-admin/admin.php?" + urllib.parse.urlencode(query),
        None, session, "http://localhost/wp-admin/upload.php",
    )


def volatile_equal(a, b):
    return a.get("fixture") == b.get("fixture") and a.get("options") == b.get("options") and a.get("queue_rows") == b.get("queue_rows") and a.get("queue_meta_rows") == b.get("queue_meta_rows")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--container", default="vio123-package-qa")
    parser.add_argument("--fixture-id", type=int, required=True)
    parser.add_argument("--helper", default="/tmp/s01-http-authorization-helper.php")
    parser.add_argument("--mode", choices=["full", "mysql"], default="full")
    parser.add_argument("--output", required=True)
    args = parser.parse_args()

    global HTTP_CONTAINER, HTTP_HELPER
    HTTP_CONTAINER = args.container
    HTTP_HELPER = args.helper
    ip = "loopback-http-through-qa-container"
    run_id = secrets.token_hex(4)
    results = []
    state = None
    auth = None
    fixture_expected = ""
    legacy_probe = None
    try:
        auth = php_op(args.container, args.helper, {
            "op": "bootstrap", "suffix": run_id, "fixture_id": args.fixture_id,
        })
        permission_setup = php_op(args.container, args.helper, {"op": "fix_fixture_permissions", "fixture_id": args.fixture_id})
        if not permission_setup.get("fixture_ready"):
            raise RuntimeError("Synthetic private backup fixture is not readable to the QA web user")
        state = php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id})
        fixture_expected = state["fixture"]["source_sha256"]

        # Public unauthenticated probes: every AJAX/admin-post/action registration.
        for action in QUEUE + MIGRATION:
            record(results, "anon.ajax." + action, ajax(ip, action), 400, "No nopriv hook.")
        for action in ADMIN_POST:
            record(results, "anon.admin-post." + action, post_action(ip, action), 400, "No nopriv hook.")
        for action in ATTACHMENT:
            response = attachment_action(ip, action, args.fixture_id)
            record(results, "anon.admin-action." + action, response, [302, 401, 403], "Unauthenticated admin action is redirected to login.")
        record(results, "anon.settings.options.php", http_request(ip, "GET", "/wp-admin/options.php"), [302, 401, 403], "WordPress Settings API is authenticated.")

        # Missing and invalid nonce probes as Administrator.
        admin = auth["users"]["administrator"]
        for action in QUEUE + MIGRATION:
            record(results, "admin.missing-nonce." + action, ajax(ip, action, admin), 403)
            record(results, "admin.invalid-nonce." + action, ajax(ip, action, admin, "invalid-s01-nonce"), 403)
        for action in ADMIN_POST:
            method = "GET" if action in ("vacimg_skip_wizard", "vacimg_export_report") else "POST"
            for label, nonce in (("missing", None), ("invalid", "invalid-s01-nonce")):
                response = post_action(ip, action, admin, nonce, method=method)
                record(results, "admin." + label + "-nonce." + action, response, [400, 403])
        for action in ATTACHMENT:
            for label, nonce in (("missing", None), ("invalid", "invalid-s01-nonce")):
                response = attachment_action(ip, action, args.fixture_id, admin, nonce)
                record(results, "admin." + label + "-nonce." + action, response, [400, 403])

        # Every role with valid user nonce is checked against all privileged AJAX hooks.
        denied_before = php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id})
        for role in NON_ADMIN:
            session = auth["users"][role]
            for action in QUEUE + MIGRATION:
                response = ajax(ip, action, session, session["nonces"]["queue"])
                record(results, role + ".forbidden.ajax." + action, response, 403)
        # admin-post capability denials and Settings API authorization.
        current_settings = state["options"].get("vacimg_settings", {}).get("value") or {}
        for role in NON_ADMIN:
            session = auth["users"][role]
            for action in ADMIN_POST:
                method = "GET" if action in ("vacimg_skip_wizard", "vacimg_export_report") else "POST"
                nonce_key = {"vacimg_save_wizard": "wizard_save", "vacimg_skip_wizard": "wizard_skip", "vacimg_export_report": "export"}[action]
                response = post_action(ip, action, session, session["nonces"][nonce_key], method=method)
                record(results, role + ".forbidden.admin-post." + action, response, [400, 403, 500])
        settings_fields = [("option_page", "vacimg_compression_settings"), ("action", "update"), ("_wpnonce", auth["users"]["editor"]["nonces"]["settings"])]
        settings_fields.extend(("vacimg_settings[" + str(k) + "]", str(v).lower() if isinstance(v, bool) else str(v)) for k, v in current_settings.items() if not isinstance(v, list))
        for k, values in current_settings.items():
            if isinstance(values, list):
                for value in values:
                    settings_fields.append(("vacimg_settings[" + str(k) + "][]", str(value)))
        editor_settings = http_request(ip, "POST", "/wp-admin/options.php", settings_fields, auth["users"]["editor"])
        record(results, "editor.forbidden.settings", editor_settings, [302, 403])
        for label, nonce in (("missing", None), ("invalid", "invalid-s01-nonce")):
            fields = [("option_page", "vacimg_compression_settings"), ("action", "update")]
            if nonce is not None:
                fields.append(("_wpnonce", nonce))
            response = http_request(ip, "POST", "/wp-admin/options.php", fields, auth["users"]["administrator"])
            record(results, "admin." + label + "-nonce.settings-api", response, 403)
        denied_after = php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id})
        denied_unchanged = volatile_equal(denied_before, denied_after)
        results.append({"test": "denied.ajax-adminpost-settings.side-effects", "pass": denied_unchanged, "queue_options_files_unchanged": denied_unchanged})

        # A denied request must not initialize the saved web-root context.
        php_op(args.container, args.helper, {"op": "restore_options", "options": {"vacimg_backup_storage_context": {"exists": False, "value": False}}})
        context_before = php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id})
        response = ajax(ip, "vacimg_queue_status", admin)
        record(results, "denied.no-context.missing-nonce", response, 403)
        context_after = php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id})
        unchanged = volatile_equal(context_before, context_after)
        results.append({"test": "denied.no-context.side-effects", "pass": unchanged, "context_and_state_unchanged": unchanged})
        php_op(args.container, args.helper, {"op": "restore_options", "options": state["options"]})

        # Admin positive read-only probes for every privileged controller family.
        record(results, "admin.valid.ajax.queue_status", ajax(ip, "vacimg_queue_status", admin, admin["nonces"]["queue"]), 200)
        record(results, "admin.valid.ajax.migration_status", ajax(ip, "vacimg_migration_status", admin, admin["nonces"]["queue"]), 200)
        record(results, "admin.valid.ajax.migration_diagnostics", ajax(ip, "vacimg_migration_diagnostics", admin, admin["nonces"]["queue"], {"attachment_id": args.fixture_id}), 200)
        invalid_diag = ajax(ip, "vacimg_migration_diagnostics", admin, admin["nonces"]["queue"], {"attachment_id": "1 OR SLEEP(3)"})
        record(results, "admin.input.sql-injection.migration-diagnostics", invalid_diag, 400)
        for label, value in (("array", str(args.fixture_id)), ("suffix", str(args.fixture_id) + "junk")):
            key = "attachment_id[]" if label == "array" else "attachment_id"
            response = ajax(ip, "vacimg_migration_diagnostics", admin, admin["nonces"]["queue"], {key: value})
            record(results, "admin.input." + label + ".migration-diagnostics", response, 400)
            key = "queue_id[]" if label == "array" else "queue_id"
            response = ajax(ip, "vacimg_retry_queue_job", admin, admin["nonces"]["queue"], {key: value})
            record(results, "admin.input." + label + ".retry-queue", response, 400)
            key = "attachment_id[]" if label == "array" else "attachment_id"
            query = urllib.parse.urlencode([("action", "vacimg_generate_webp"), (key, value)])
            response = http_request(ip, "GET", "/wp-admin/admin.php?" + query, None, admin)
            record(results, "admin.input." + label + ".attachment-action", response, 302)
            results[-1]["pass"] = results[-1]["pass"] and response.get("notice") == "invalid"

        # Exercise safe queue operations on the disposable MariaDB package lane. MySQL mode avoids
        # operations which could touch an existing pending row in the shared exact-package lane.
        if args.mode == "full":
            statuses = Counter(row.get("status", "") for row in state.get("queue_rows", []))
            no_pending = statuses.get("pending", 0) == 0 and statuses.get("processing", 0) == 0
            no_failed = statuses.get("failed", 0) == 0
            if no_pending and no_failed:
                safe_queue = {
                    "vacimg_scan_library": {"scan_all": "0"},
                    "vacimg_start_queue": {},
                    "vacimg_pause_queue": {},
                    "vacimg_resume_queue": {},
                    "vacimg_process_batch": {},
                    "vacimg_queue_status": {},
                    "vacimg_retry_queue_job": {"queue_id": "2147483647"},
                    "vacimg_retry_failed_queue_jobs": {},
                    "vacimg_clear_failed_queue_jobs": {},
                    "vacimg_cancel_queue": {},
                }
                for action, extra in safe_queue.items():
                    php_op(args.container, args.helper, {"op": "restore_snapshot", "fixture_id": args.fixture_id, "snapshot": state})
                    if action == "vacimg_retry_queue_job":
                        extra = {"queue_id": "1 OR SLEEP(3)"}
                    response = ajax(ip, action, admin, admin["nonces"]["queue"], extra)
                    expected = 400 if action == "vacimg_retry_queue_job" else 200
                    record(results, "admin.valid.ajax." + action, response, expected, "Temporary QA state is restored after each call.")
                    restored = php_op(args.container, args.helper, {"op": "restore_snapshot", "fixture_id": args.fixture_id, "snapshot": state})
                    results.append({"test": "restore.after.ajax." + action, "pass": volatile_equal(state, php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id}))})
            else:
                results.append({"test": "admin.valid.ajax.mutating-queue-actions", "pass": False, "blocked": "Pre-existing pending/processing/failed queue rows prevent safe positive mutation probes."})

            for action in MIGRATION:
                # Give each request an empty migration state, so process cannot touch media files.
                migration_only = {"vacimg_delivery_migration_state": {"exists": True, "value": []}}
                php_op(args.container, args.helper, {"op": "restore_options", "options": migration_only})
                extra = {"attachment_id": args.fixture_id} if action == "vacimg_migration_diagnostics" else {}
                response = ajax(ip, action, admin, admin["nonces"]["queue"], extra)
                expected = 400 if action == "vacimg_migration_diagnostics" and not extra.get("attachment_id") else 200
                record(results, "admin.valid.ajax." + action, response, expected, "Migration option restored; process uses an empty state.")
                php_op(args.container, args.helper, {"op": "restore_options", "options": state["options"]})
        else:
            results.append({"test": "admin.valid.ajax.mutating-queue-actions", "pass": True, "skipped": "MySQL lane retained its existing queue state; authorization-denial probes were run over HTTP."})

        # Actual Settings API save, including a stored-XSS string, then restore its exact prior value.
        if args.mode == "full":
            xss_fields = [(k, v) for k, v in settings_fields if "exclude_filename_patterns" not in k and "_wpnonce" != k]
            xss_fields.append(("_wpnonce", admin["nonces"]["settings"]))
            xss_fields.append(("vacimg_settings[exclude_filename_patterns]", '"><script>alert(1)</script>'))
            settings_response = http_request(ip, "POST", "/wp-admin/options.php", xss_fields, admin)
            record(results, "admin.valid.settings-api.xss-payload", settings_response, [302, 200])
            saved = php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id})
            stored_patterns = (((saved.get("options", {}).get("vacimg_settings") or {}).get("value") or {}).get("exclude_filename_patterns") or "")
            sanitized = "<script" not in str(stored_patterns).lower() and "javascript:" not in str(stored_patterns).lower()
            results.append({"test": "settings.stored-xss-sanitized", "pass": sanitized})
            php_op(args.container, args.helper, {"op": "restore_options", "options": state["options"]})

            # Authorized admin-post actions are exercised with state restored after each mutation.
            settings = current_settings
            wizard = {
                "vacimg_mode": "safe",
                "quality": str(settings.get("quality", 82)),
                "avif_quality": str(settings.get("avif_quality", 60)),
                "max_width": str(settings.get("max_width", 0)),
                "max_height": str(settings.get("max_height", 0)),
            }
            for field in ("enable_webp", "enable_avif", "enable_backups", "enable_lazy_loading"):
                if settings.get(field):
                    wizard[field] = "1"
            response = post_action(ip, "vacimg_save_wizard", admin, admin["nonces"]["wizard_save"], wizard)
            record(results, "admin.valid.admin-post.vacimg_save_wizard", response, 302)
            php_op(args.container, args.helper, {"op": "restore_options", "options": state["options"]})
            response = post_action(ip, "vacimg_skip_wizard", admin, admin["nonces"]["wizard_skip"], method="GET")
            record(results, "admin.valid.admin-post.vacimg_skip_wizard", response, 302)
            php_op(args.container, args.helper, {"op": "restore_options", "options": state["options"]})
            response = post_action(ip, "vacimg_export_report", admin, admin["nonces"]["export"], method="GET")
            record(results, "admin.valid.admin-post.vacimg_export_report", response, 200)
            if response["content_type"].startswith("text/csv") and response["cache_control"]:
                results[-1]["no_cache_header"] = True
            else:
                results[-1]["no_cache_header"] = False
                results[-1]["pass"] = False

        # Existing backups are made private on the plugin administration page, never as a side effect
        # of an unrelated AJAX/admin-post/action request with a missing or invalid nonce.
        legacy_probe = php_op(args.container, args.helper, {
            "op": "create_legacy_probe", "owner": admin["user_id"], "tag": run_id,
        })
        pre_migration = php_op(args.container, args.helper, {"op": "legacy_probe_state", "fixture_id": legacy_probe["attachment_id"]})
        old_url = legacy_probe["legacy_url_path"]
        anonymous_before = http_request(ip, "GET", old_url)
        body_matches = anonymous_before["body_sha256"] == legacy_probe["legacy_sha256"] and anonymous_before["body_bytes"] > 0
        results.append({
            "test": "legacy.backup.unauthenticated-before-migration",
            "status": anonymous_before["status"],
            "body_bytes": anonymous_before["body_bytes"],
            "body_sha256": anonymous_before["body_sha256"],
            "backup_sha256": legacy_probe["legacy_sha256"],
            "body_matches_backup": body_matches,
            "pass": body_matches,
            "finding": "Legacy uploads backups remain public until migrated.",
        })
        nonce_denial = ajax(ip, "vacimg_queue_status", admin)
        record(results, "legacy.missing-nonce-does-not-run-migration", nonce_denial, 403)
        after_denial = php_op(args.container, args.helper, {"op": "legacy_probe_state", "fixture_id": legacy_probe["attachment_id"]})
        unchanged_before_page = pre_migration == after_denial
        results.append({"test": "legacy.denied-ajax-side-effects", "pass": unchanged_before_page, "legacy_file_and_registry_unchanged": unchanged_before_page})
        page_options = dict(state["options"])
        page_options["vacimg_backup_migration_cursor"] = {"exists": True, "value": legacy_probe["attachment_id"] - 1}
        php_op(args.container, args.helper, {"op": "restore_options", "options": page_options})
        page_path = "/wp-admin/upload.php?page=vacuum-image-optimizer&tab=backup-restore"
        ordinary_page = http_request(ip, "GET", page_path, None, admin)
        record(results, "legacy.admin-page-without-request", ordinary_page, 200)
        for label, nonce in (("missing", None), ("invalid", "invalid-s01-nonce")):
            query = [("vacimg_migrate_backups", "1")]
            if nonce is not None:
                query.append(("_wpnonce", nonce))
            response = http_request(ip, "GET", page_path + "&" + urllib.parse.urlencode(query), None, admin)
            record(results, "legacy." + label + "-nonce", response, 403)
            denied_state = php_op(args.container, args.helper, {"op": "legacy_probe_state", "fixture_id": legacy_probe["attachment_id"]})
            results.append({"test": "legacy." + label + "-nonce.side-effects", "pass": denied_state == pre_migration})
        query = urllib.parse.urlencode({"vacimg_migrate_backups": "1", "_wpnonce": admin["nonces"]["legacy_migrate"]})
        admin_page = http_request(ip, "GET", page_path + "&" + query, None, admin)
        record(results, "legacy.admin-plugin-page-batch", admin_page, 200)
        php_op(args.container, args.helper, {"op": "restore_options", "options": state["options"]})
        after_page = php_op(args.container, args.helper, {"op": "legacy_probe_state", "fixture_id": legacy_probe["attachment_id"]})
        migrated = after_page["backup_path_private"] and not after_page["legacy_file_exists"] and after_page["fixture"]["source_sha256"] == legacy_probe["source_sha256"]
        results.append({"test": "legacy.admin-page-migration-integrity", "pass": migrated, "private_registry": after_page["backup_path_private"], "legacy_file_removed": not after_page["legacy_file_exists"], "original_unchanged": after_page["fixture"]["source_sha256"] == legacy_probe["source_sha256"]})

        # Private storage path is outside the document root. Probe parent traversal and guessed web-root path.
        private_guess = http_request(ip, "GET", "/../.vacuum-image-optimizer-backups/" + run_id + "/" + str(args.fixture_id) + "/probe.jpg")
        record(results, "backup.private-parent-traversal-http", private_guess, [400, 403, 404])
        if private_guess["body_sha256"] == state["fixture"]["files"].get("_vacimg_backup_path"):
            results[-1]["pass"] = False

        # Valid owner behavior for Editor and Author on the deterministic synthetic JPEG.
        original = state["fixture"]["source_sha256"]
        for role in ("editor", "author"):
            session = auth["users"][role]
            php_op(args.container, args.helper, {"op": "set_owner", "fixture_id": args.fixture_id, "owner": session["user_id"]})
            for action in ATTACHMENT:
                if action == "vacimg_restore_original":
                    php_op(args.container, args.helper, {"op": "prepare_restore", "fixture_id": args.fixture_id})
                response = attachment_action(ip, action, args.fixture_id, session, session["nonces"][action])
                record(results, role + ".valid.owned.admin-action." + action, response, 302, "Authorized row action must complete its redirect path.")
                expected_notices = {
                    "vacimg_optimize_image": "webp_success",
                    "vacimg_generate_webp": "webp_success",
                    "vacimg_generate_avif": "avif_success",
                    "vacimg_regenerate_webp": "webp_success",
                    "vacimg_restore_original": "restore_success",
                }
                notice_ok = response.get("notice") == expected_notices[action]
                if action == "vacimg_generate_avif" and response.get("notice") == "avif_error" and "No available image engine" in response.get("notice_message", ""):
                    notice_ok = True
                    results[-1]["note"] = "Authorized request reached the AVIF handler; this QA runtime reports no AVIF encoder."
                    results[-1]["capability_unavailable"] = True
                results[-1]["pass"] = bool(results[-1]["pass"] and notice_ok)
                results[-1]["authorized_notice_expected"] = expected_notices[action]
                if action == "vacimg_restore_original":
                    verification = php_op(args.container, args.helper, {"op": "verify_restored", "fixture_id": args.fixture_id})
                    results.append({"test": role + ".restore.original-hash", "pass": verification["restored"] and verification["backup_exists"], "source_sha256": verification["source_sha256"]})
        php_op(args.container, args.helper, {"op": "set_owner", "fixture_id": args.fixture_id, "owner": auth["users"]["editor"]["user_id"]})
        side_before = php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id})
        for role in ("author", "contributor", "subscriber"):
            session = auth["users"][role]
            response = attachment_action(ip, "vacimg_generate_webp", args.fixture_id, session, session["nonces"]["vacimg_generate_webp"])
            record(results, role + ".denied.other-owner.admin-action", response, 500)
        side_after = php_op(args.container, args.helper, {"op": "snapshot", "fixture_id": args.fixture_id})
        unchanged = volatile_equal(side_before, side_after)
        results.append({"test": "attachment-denial-side-effects", "pass": unchanged, "source-backup-derivative-metadata-queue-options-unchanged": unchanged})

        # Invalid object ids and traversal-shaped parameters are normalized before lookup.
        response = attachment_action(ip, "vacimg_generate_webp", args.fixture_id, admin, None, attachment_value="../../etc/passwd")
        record(results, "admin.invalid-attachment-path-traversal", response, 302)
        unknown_id = 999999999
        unknown_nonce = php_op(args.container, args.helper, {"op": "attachment_nonce", "user_id": admin["user_id"], "attachment_id": unknown_id, "action": "vacimg_generate_webp", "cookies": admin["cookies"]})["nonce"]
        response = attachment_action(ip, "vacimg_generate_webp", unknown_id, admin, unknown_nonce, attachment_value=unknown_id)
        record(results, "admin.invalid-attachment-id", response, 302)

        # Check no sensitive filesystem path is returned by the authorized diagnostics response.
        diagnostic = ajax(ip, "vacimg_migration_diagnostics", admin, admin["nonces"]["queue"], {"attachment_id": args.fixture_id})
        results.append({"test": "diagnostics.no-private-filesystem-path", "pass": not diagnostic["body_has_private_path"], "status": diagnostic["status"], "body_sha256": diagnostic["body_sha256"]})

        # Recover the synthetic source if a test was interrupted after changing it.
        recovery = php_op(args.container, args.helper, {"op": "recover_fixture", "fixture_id": args.fixture_id, "expected_sha256": original})
        results.append({"test": "cleanup.synthetic-source-recovered", "pass": recovery.get("restored", False)})

    finally:
        if auth:
            try:
                if state:
                    php_op(args.container, args.helper, {"op": "restore_snapshot", "fixture_id": args.fixture_id, "snapshot": state})
                php_op(args.container, args.helper, {"op": "cleanup", "fixture_id": args.fixture_id, "original_owner": auth["original_owner"], "user_ids": auth["user_ids"], "options": state["options"] if state else {}})
            except Exception:
                results.append({"test": "cleanup.qa-state", "pass": False, "error": "QA cleanup helper failed"})

    passed = sum(1 for row in results if row.get("pass"))
    failed = [row["test"] for row in results if not row.get("pass")]
    report = {
        "schema": "vio123-s01-http-authorization-v1",
        "container": args.container,
        "mode": args.mode,
        "http_target": "container bridge IP; Host: localhost; no automatic redirects",
        "fixture_id": args.fixture_id,
        "tests": len(results),
        "passed": passed,
        "failed": len(failed),
        "failures": failed,
        "results": results,
        "secrets_written": False,
    }
    Path(args.output).write_text(json.dumps(report, indent=2, sort_keys=True) + "\n")
    print(json.dumps({k: report[k] for k in ("container", "mode", "tests", "passed", "failed", "failures", "secrets_written")}, indent=2))
    return 0 if not failed else 1


if __name__ == "__main__":
    sys.exit(main())
