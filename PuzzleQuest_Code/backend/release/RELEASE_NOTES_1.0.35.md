# PuzzleQuest Dashboard v1.0.35 — Signed Update from v1.0.34

**Target:** Laravel Dashboard 1.0.35 on `cpanel_fixed_subdomain_v1`. **Supported installed version:** 1.0.34 only. This is **not** a clean-install ZIP. Do not extract it manually or run it against an older Dashboard.

## Changes

- New **World Categories** admin page: six default categories, editable Arabic/English names, display order, image upload, visibility, and assigning worlds to categories. Existing worlds are mapped automatically on upgrade.
- Owner-only **Android force-update policy**: minimum versionCode and HTTPS Google Play URL. Default remains non-blocking; only raise minimum after the intended version is live on Google Play.
- Friends Arena: live match heartbeat and forfeit on explicit exit/disconnect, completed/declined challenge protections, placed-piece visibility, and readable world/level metadata.
- Wallet and leaderboard: verified lifetime earned coins, top rankings across all players/friends/country, crown milestone at 10,000 lifetime earned coins, verified rewarded-ad counts, and recent public player activity.
- Backward-compatible API routes for the new Flutter experiences and existing admin menu.

## Database migration and data preservation

- Applies `2026_12_14_000001_live_challenge_forfeits` and `2026_12_14_000002_coin_rankings_and_world_categories`.
- Adds challenge presence/audit fields, world category relationships, optional user country, and lifetime earned coins. Backfills eligible historical positive coin ledger entries; removes obsolete low-threshold crown claims.
- **Forward-only migrations**. Existing users, wallets, gameplay, .env, private storage, uploaded assets, and production settings must be backed up and preserved. Never assume a SQL down-migration can restore historical values.
- No new Composer production packages or compiled frontend bundle changes. Do not run Composer or Artisan on the production host manually.

## Installation (existing site only)

1. Confirm Dashboard version **1.0.34** and a working full database/files recovery backup.
2. Open **Settings → System → System Updates** as an authorized Super Admin.
3. Upload `PuzzleQuest-Update-v1.0.35.zip`, **Verify Package** (trusted Ed25519 signature + SHA-256), then **Backup Now** / **Install Update**.
4. Review update history; verify dashboard, API, migration records, category management, existing player data and mobile compatibility.
5. If upgrade fails, follow the authenticated recovery plan using the recorded backup; do not attempt manual rollback of migrations.

## Release acceptance

The ZIP must come from the identical tested Git commit as the Setup ZIP. GitHub CI and archive verification are distinct from a staged upgrade and production deployment. This release is **not claimed to be installed or device-verified** until that independent evidence exists.
