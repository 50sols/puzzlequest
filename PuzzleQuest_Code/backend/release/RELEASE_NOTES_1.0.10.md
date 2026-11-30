# PuzzleQuest Dashboard v1.0.10 — World Bulk Import Retry Handling

**Supported upgrade:** v1.0.9 → v1.0.10 only, `cpanel_fixed_subdomain_v1`, PHP 8.3+.
**Scope:** small Laravel rate limiter configuration and browser JS update; no migrations, Composer, credentials, stored content or live game changes.

## إصلاح رفع عالم الحيوانات من صفحة Bulk Import

- Resolve `429 Too Many Attempts` caused by a shared six-requests-per-minute/IP limiter.
- `Verify & Preview` gets up to 12 attempts/minute per signed-in administrator.
- `Import All as Drafts` gets a separate and stricter maximum of 3 attempts/minute per administrator, plus existing CSRF, role permissions, 512MB limit, ZIP validation, checksum confirmation and world-specific lock.
- If an upload is throttled, dashboard displays a clear Arabic retry interval obtained from the server's `Retry-After` response, temporarily disables the action, and never retries/uploads in the background.
- Existing draft/live state, player progress, worlds, media and puzzle revisions remain unchanged. A 429 does **not** indicate ZIP corruption, nor does it prove the package passed validation.

**Release:** Must be built and Ed25519-signed by the trusted GitHub release environment from the same CI-tested SHA. CI-only ephemeral signed ZIP is not deployable. Before production, validate upgrade from installed v1.0.9 on cPanel staging, back up, verify manifest and trusted signature, then perform health and bulk upload smoke tests.

**Outstanding gates:** exact-head required CI, cPanel staging, security and owner device QA. PR #1 remains Draft / Issue #3 remains open.
