# Changelog

## 1.2.4

- Hardens animated GIF and WebP handling so unsafe sources keep their original fallback.
- Aligns responsive derivatives with editor MIME support and removes only safe, same-directory temporary fallbacks.
- Makes REST upload metadata processing idempotent and waits for persisted metadata before optimization.
- Handles multisite upload quotas and unavailable image editors without unsafe writes or false failures.
- Removes deprecated image-resource cleanup calls for current PHP runtimes.
- Recovers abandoned queue jobs after a stale timeout while respecting active attachment locks.
- Rejects restore publication across distinct Linux mount points to avoid non-atomic rename fallback through source symlinks.
- Avoids creating a backup when WebP recompression cannot run because no encoder is available.

## 1.2.3

- Protect new original-image backups with private storage.
- Verify and preserve legacy backups during migration and restoration.
- Strengthen backup authorization and document hosting cache remediation.

## 1.2.2

- Revalidates derivative byte sizes and atomically regenerates stale responsive derivatives after source changes.
- Parses Accept format tokens and q-values and preserves source fallback for unsupported or invalid candidates.
- Verifies backup content, preserves old backups when a source changes, and constrains restore paths to the owned backup directory.
- Cleans registered responsive derivatives on restore and source attachment deletion without deleting backups.
- Requires per-attachment edit permission, neutralizes formula-leading CSV text, validates physical image MIME, and serializes duplicate queue insertion.

## 1.2.1

- Added compatibility with WordPress 7.1 client-side media processing.
- Hardened automatic upload processing for create/update attachment metadata passes.
- Reconciled client-generated registered sizes without duplicate optimization, backups, queue jobs, or modern derivatives.
- Added physical-file ownership, MIME, dimension, and concurrency checks for responsive derivatives.

## 1.2.0

- Added automatic frontend delivery with AVIF -> WebP -> original fallback.
- Added source-aware derivative registry and responsive registered-size generation.
- Added cache-aware `Accept` negotiation, fallback diagnostics, and reversible delivery settings.

## 1.1.0

- Added WordPress 7.0 compatibility metadata and PHP 8.3 readiness hardening.
- Expanded System Status diagnostics and added a path-safe Copy Diagnostics report.
- Moved automatic upload optimization to the attachment-metadata stage; Safe Mode queues work conservatively.
- Added bulk scan-all, safe cancel-pending, retry-failed, clear-failed, resume state, remaining, batch-size, and elapsed-time controls.
- Expanded the CSV report with source status, generated-format filenames and states, and safe error/skipped reasons.
- Improved automatic optimization states in the Media Library.
- Documented local-only image processing and data handling.

## 1.0.1

- Added setup, expanded format support, safer defaults, and improved status feedback.

## 0.9.0

- Initial public release.
