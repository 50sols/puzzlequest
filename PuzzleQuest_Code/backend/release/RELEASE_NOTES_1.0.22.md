# PuzzleQuest Dashboard v1.0.22 — Bulk World Import and Published World Drag Ordering

**Single Update ZIP:** Dashboard 1.0.20 → 1.0.22 for the `cpanel_fixed_subdomain_v1` deployment, PHP 8.3+. Includes BOTH the v1.0.21 occupied-position import correction and the new drag-and-drop published-world order. No need to first install v1.0.21 if the server is still on 1.0.20. For an already-installed 1.0.21, use the separately signed `PuzzleQuest-Update-v1.0.22-from-v1.0.21.zip` package in the same release artifact; do not use the 1.0.20-specific ZIP.

## Bulk import — safe occupied position reconciliation
- New World ID with an occupied `world.position` is automatically allocated the first free position at/after the requested number.
- Preview shows the original and actual position; nested staged puzzle ZIPs and `display_code` are normalized in temporary space only.
- Existing worlds, their positions, stage codes, published revisions and progress are never overwritten.

## Published Worlds — Drag & Drop
- Admin → Visual Studio → Worlds → Published World Order: drag the cards or use the up/down arrows, then **Save order** or **Cancel**.
- Owner-only with recent password reauthentication, CSRF, atomic settings write, optimistic revision check and audit history. Stale tabs, duplicates, missing IDs and unpublished worlds are rejected.
- Ordering is stored as `published_world_order_v1` in the existing Settings table, not `worlds.position`. This avoids renumbering immutable puzzle stage codes. The catalog returns display-rank `position` plus optional `canonical_position` after saving a custom order so existing Flutter app versions follow the new world order without updating the APK.
- The default order remains unchanged until the owner saves a new one. New published worlds not yet in the saved order are appended; closed worlds remain outside the drag list.

## Compatibility, security and release gates
- No SQL schema migration, Composer dependency changes, reseeding, live file replacement or Android/iOS client update.
- Release payload includes the exact changed backend service, browser JS/CSS, Admin Blade, catalog API and documented bulk template. Production Setup ZIP for NEW sites is generated from the same commit with vendor and browser installer.
- Confirm installed Dashboard **1.0.20**, verify trusted Ed25519 signature and SHA-256, take and verify backup, rehearse upgrade/recovery on staging, then install through **Settings → System → System Updates**. Never extract an update ZIP over cPanel files manually.
- Laravel regression suite covers new-world occupied order and owner reorder, catalog ordering, unchanged canonical IDs/codes, permission, expired reauth and stale state. Build/CI success alone does not certify production upgrade, recovery or real-device testing.

## Release provenance
- Signed Setup ZIP and Update ZIP must be built from the exact SHA passing validation. Staging upgrade/restore and live deployment remain independent acceptance gates.
