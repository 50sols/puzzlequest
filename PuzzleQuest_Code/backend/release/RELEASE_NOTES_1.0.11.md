# PuzzleQuest Backend v1.0.11 — Safe Visual Studio Publishing

**Supported upgrade:** v1.0.10 → v1.0.11 only, `cpanel_fixed_subdomain_v1`, PHP 8.3+.

## إصلاح نشر المراحل ومعاينة الصور
- The quick publish forms in Visual Studio's "المعاينة والنشر" panel now submit `expected_level_id` and the canonical `expected_piece_count` from the immutable revision payload as required by `content_publish`.
- Failed browser publishing requests return to the correct Visual Studio editor tab with a visible error, rather than potentially returning to an image preview URL through the browser's `Referer`.
- Direct top-level navigation to a protected bundled-image preview sends the administrator back to the editor with a clear informational error. Normal embedded thumbnail/image requests still work without interference.
- Existing publishing requirements remain mandatory: saved draft, explicit QA, fresh administrator password confirmation, server-side revision/level/count match, asset checksums and immutable content.
- No migrations, Composer changes, user/account changes, existing puzzle replacements or automatic publication.

**Deployment:** Use Admin → System Updates with trusted Ed25519 signature, verified backup and staging upgrade. This release is not production-approved until installation and browser/device tests pass on the target environment.
