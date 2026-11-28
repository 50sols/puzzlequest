# PuzzleQuest v1.0.1 — Public puzzle content delivery hotfix

Supported upgrade: **v1.0.0 → v1.0.1**, fixed cPanel subdomain layout only.

- Published revision assets are served through a checksum-pinned HTTPS Laravel API.
- Email registration with a valid guest session upgrades the same account, preserving wallet and progress while invalidating old guest tokens.
- Fixes the public registration endpoint to resolve and validate optional guest bearer credentials explicitly.
- Adds **Admin → Visual Content Studio** to manage AR/EN world and level names, master-image previews, image gallery and custom AR/EN asset labels without editing JSON.
- Adds multiple named village scenes per world, visual building placement (touch/mouse), layering, stage and scale, and a side-by-side Draft versus Published preview using immutable StudioDocuments snapshots.
- Includes new UI files in the signed Admin ZIP (HTML Blade + JavaScript + CSS). No new schema migration.
- Does not yet change the game's existing server-authoritative two-building upgrade economy; new village scenes are visual content delivered via published Studio API/catalog snapshots.

- Protects immutable content: only files in the published revision's SHA-256 allowlist can be downloaded.
- Keeps all existing puzzle revisions, player progress, wallets, content uploads, and private .env unchanged.
- No schema migrations or Composer dependency updates; the Admin frontend JS/CSS is updated.
- Registers **all 349 original Flutter image paths** in the browser Studio catalog and embeds their real Git LFS image bytes in both Setup and Update ZIP packages; hashes and image file signatures are checked during CI packaging. Bundled images are managed as stable `bundled/...` asset references without duplicating binary files in Git.
- Serves original art through checksum-verified and admin-authenticated previews, and includes only published scene references + trusted SHA-256/HTTPS asset URLs in the player's game catalog.
- The updated Flutter client uses those published village scenes and background/building coordinates, offers a village selector, caches remote images by SHA-256, falls back to bundled images offline, and leaves the existing building wallet/upgrade endpoints unchanged.
- Old clients remain compatible with their existing cottage/windmill village until the new QA APK is installed; publishing a scene does not update previously installed client binaries.


## Install via Admin → Settings → System Updates
Upload the signed `PuzzleQuest-Update-v1.0.1.zip`; Verify → Backup → Install → Health check.
The trusted Ed25519 **public** key configured in Admin must match the CI release signing key.
Never extract the update ZIP in cPanel, never run Setup ZIP over the live site.

## Acceptance before production
Run PHP / Flutter tests, verify the v1.0.0 fresh-install and v1.0.1 upgrade on staging,
confirm real published 1-1 `master.png`, `manifest.json` and 16 piece PNG URLs return 200
and their checksums match; launch puzzle 1-1 on a device. Packaging alone does not certify production.

## Release candidate packaging boundary
This release candidate includes the original bundled Flutter artwork inventory and the visual multi-village catalog extension. The separately built QA APK is test-signed, with an isolated `.qa` package identity; it is **not** a Google Play upload. The Admin update ZIP requires an Ed25519 signature from the established, trusted release-signing environment and must be verified by the Admin updater before installation. A passing CI build is not evidence of a successful staging upgrade or production deployment.

- The signed update also includes `resources/product/bundled_art_index.json` required by the Admin asset library to enumerate all original Flutter images after upgrading an existing v1.0.0 site.
