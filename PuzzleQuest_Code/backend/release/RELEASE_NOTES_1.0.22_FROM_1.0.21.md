# PuzzleQuest Dashboard 1.0.21 → 1.0.22 — Published World Drag-and-Drop

This is the **trusted signed incremental upgrade for an installed 1.0.21 system** (not a clean-install archive). The prior 1.0.20 → 1.0.22 package must NOT be used on 1.0.21, and bypassing its version guard is unsafe.

## Changes
- Admin → Visual Studio → Worlds: reorder published worlds by drag and drop, with keyboard/touch-friendly ↑/↓ controls, Save and Cancel.
- Owner-only permission, fresh password confirmation, CSRF, optimistic revision conflict check, durable Settings storage and audit trail.
- Updated published game catalog exposes a display-only order for existing Flutter APK versions. Canonical world positions, stage codes, puzzle ZIPs, immutable published revisions and player progress remain unchanged.
- Includes the existing safe bulk-world occupied-position normalization for consistent source compatibility. No database migration, reseeding or Composer dependency changes.

## Security and compatibility
- Supported installed version: exactly **1.0.21**, target **1.0.22**, deployment layout `cpanel_fixed_subdomain_v1`, PHP 8.3+.
- Signed Ed25519 manifest binds full Git SHA and SHA-256 of every payload file, and preserves `.env`, user uploads, settings and databases.
- Use Dashboard → System Updates → Upload ZIP → Verify → Backup → Install only after backup verification and staging upgrade/recovery rehearsal.
- This ZIP does not install automatically and is not evidence of a production upgrade or a real-device test.

## Verified delivery boundary
The matching signed ZIP is published as an Action artifact only after Laravel tests and both upgrade-manifest validation checks succeed on the same commit. Staging and live installation remain separate gates.
