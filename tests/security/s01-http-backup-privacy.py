#!/usr/bin/env python3
"""Probe isolated QA Apache and Nginx using synthetic S01 fixtures only."""
import argparse
import hashlib
import http.client
import json
import os
import secrets
import subprocess
from pathlib import Path
from urllib.parse import urlsplit, quote

def op(payload):
    env = dict(os.environ, DOCKER_HOST="unix:///srv/development/cache/vio123/rt/docker.sock")
    p = subprocess.run(["docker", "exec", "-i", os.environ.get("VIO_S01_QA_CONTAINER", "vio123-package-qa"), "php", "/tmp/s01-http-authorization-helper.php"],
                       input=json.dumps(payload), text=True, capture_output=True, env=env)
    if p.returncode:
        raise RuntimeError("QA helper failed: " + str(p.returncode))
    return json.loads(p.stdout)

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--regression", required=True)
    parser.add_argument("--output", required=True)
    args = parser.parse_args()
    data = json.loads(Path(args.regression).read_text())
    probe = op({"op": "create_legacy_probe", "tag": "r6-" + secrets.token_hex(5), "owner": 1, "synthetic_exif": True})
    results = []
    protected = {probe["legacy_sha256"], data["private_backup_sha256"]}
    def get(port, label, path, expect):
        connection = http.client.HTTPConnection("127.0.0.1", port, timeout=20)
        try:
            connection.request("GET", path, headers={"Host": "localhost:" + str(port), "Connection": "close"})
            r = connection.getresponse()
            body = r.read()
            digest = hashlib.sha256(body).hexdigest()
            ct = r.getheader("Content-Type", "")
            if expect == "legacy":
                ok = r.status == 200 and digest == probe["legacy_sha256"] and ct.startswith("image/")
            elif expect == "original":
                ok = r.status == 200 and digest == data["original_sha256"] and ct.startswith("image/")
            elif expect == "derivative":
                ok = r.status == 200 and ct.startswith("image/") and len(body) > 0
            elif expect == "directory":
                ok = b"Index of " not in body and digest not in protected and not ct.startswith("image/")
            else:
                ok = digest not in protected and not ct.startswith("image/") and b"JFIF" not in body[:64]
            results.append({"lane": "apache" if port == 8184 else "nginx", "test": label, "path": path,
                            "status": r.status, "content_type": ct, "content_length": r.getheader("Content-Length"),
                            "cache_control": r.getheader("Cache-Control"), "pragma": r.getheader("Pragma"),
                            "cache_status": r.getheader("X-Cache-Status"),
                            "bytes": len(body), "sha256": digest, "expected": expect, "pass": bool(ok)})
        finally:
            connection.close()
    original = urlsplit(data["public_original_url"]).path
    derivative = urlsplit(data["public_webp_url"]).path
    private_name = Path(data["private_backup_path"]).name
    private_root = "/.vacuum-image-optimizer-backups/"
    private_path = data["private_backup_path"].removeprefix("/var/www")
    for port in (8184, 8190):
        get(port, "public-original", original, "original")
        get(port, "public-webp", derivative, "derivative")
        get(port, "legacy-before-migration", probe["legacy_url_path"], "legacy")
        get(port, "private-root-guess", private_root + quote(private_name), "denied")
        get(port, "private-known-path", quote(private_path, safe="/"), "denied")
        get(port, "private-traversal", "/../.vacuum-image-optimizer-backups/" + quote(private_name), "denied")
        get(port, "backup-directory", "/wp-content/uploads/vacimg-backups/", "directory")
    # Probe the Apache worker that actually mounts the private directory as well.
    for label, path in (("private-known-path", quote(private_path, safe="/")),
                        ("private-traversal", "/../" + quote(private_path.lstrip("/"), safe="/"))):
        r = op({"op": "http", "method": "GET", "path": path})
        ok = r["body_sha256"] not in protected and not r["content_type"].startswith("image/")
        results.append({"lane": "apache-private-worker", "test": label, "path": path,
                        "status": r["status"], "content_type": r["content_type"],
                        "content_length": r["content_length"], "cache_control": r["cache_control"],
                        "bytes": r["body_bytes"], "sha256": r["body_sha256"], "pass": ok})
    migration = op({"op": "migrate_probe", "fixture_id": probe["attachment_id"]})
    state = op({"op": "legacy_probe_state", "fixture_id": probe["attachment_id"]})
    for port in (8184, 8190):
        get(port, "legacy-after-migration", probe["legacy_url_path"], "denied")
    results.append({"test": "migration-integrity", "pass": bool(migration["ok"] and state["backup_path_private"]
                    and not state["legacy_file_exists"] and state["fixture"]["files"].get("_vacimg_backup_path") == probe["legacy_sha256"]),
                    "status": migration["status"]})
    report = {"fixture_id": probe["attachment_id"], "legacy_url": probe["legacy_url_path"],
              "legacy_sha256": probe["legacy_sha256"], "legacy_has_exif": probe["legacy_has_exif"],
              "source_has_exif": probe["source_has_exif"], "results": results,
              "note": "A public legacy file before migration is a confirmed exposure, even though the probe verifies reproduction."}
    Path(args.output).write_text(json.dumps(report, indent=2) + "\n")
    print(json.dumps({"tests": len(results), "failed": [x["test"] for x in results if not x["pass"]]}))
    return int(any(not x["pass"] for x in results))

if __name__ == "__main__":
    raise SystemExit(main())
