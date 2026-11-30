# PuzzleQuest Dashboard v1.0.21 — Safe world-order allocation during Bulk Import

**Upgrade:** signed Update ZIP from installed Dashboard `1.0.20` to `1.0.21`. Compatible with `cpanel_fixed_subdomain_v1` and PHP 8.3+. Existing `.env`, uploads, player accounts, progress and published puzzle revisions remain out of the payload.

## Fixed
- **New world, occupied position:** a bulk ZIP for a new World ID no longer fails merely because another world already uses its requested `world.position`. The first available position at or above the requested one is assigned automatically, within positions 1–10000.
- The preview displays both **requested** and **effective** position, and explicit notice when a new world is renumbered.
- Nested staging `level.json` and its transient ZIP copy are normalized to the effective `display_code`; the original uploaded archive and other worlds are unchanged.
- Existing World IDs still retain their database position, stable IDs and published revisions. Cross-world level ID/code conflicts are still rejected.
- Conflicting concurrent allocations are serialized for direct imports and the initial step of resumable imports, with conflict rechecks before world creation.

## Payload
- `app/Services/WorldBulkImport.php`
- `config/puzzlequest.php`
- `public/world-bulk.js`
- `resources/views/admin/world-bulk.blade.php`
- `resources/product/world-bulk-chatgpt-prompt.md`
- The existing release builder also includes the approved immutable Flutter bundled-art snapshot and manifest from the same commit.

## Tests and operational limits
- The Laravel regression suite now checks occupied-order preview, direct import, resumable import and non-mutation of the original world.
- No migration or Composer dependency changes. No seed reset.
- Build and archive verification alone are **not** proof of a successful staged Upgrade, Fresh Install or production deployment. Before applying, confirm the installed version is exactly 1.0.20, verify Ed25519 signature and checksums with the trusted public key, make a validated backup and rehearse on staging.
- Apply ONLY through **Admin → Settings → System → System Updates**. Do not unzip directly over an installed cPanel site.

## Build provenance
- Trusted Setup and Update artifacts must come from the same exact tested commit and matching SHA-256 manifest; production installation remains a separately gated action.
