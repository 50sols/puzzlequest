# PuzzleQuest v1.0.2 — cPanel visual studio compatibility update

**Supported in-place upgrade:** **1.0.1 → 1.0.2**, only for the existing `cpanel_fixed_subdomain_v1` hosting layout. PHP **8.3.0 or newer** required.

## Why 1.0.2 exists
The earlier signed package `PuzzleQuest-Update-v1.0.1.zip` correctly requires a **1.0.0** installation and is rejected if the currently installed version is already **1.0.1**. The Admin shows `Release version or PHP compatibility mismatch` in that case. Do not downgrade `VERSION`, overwrite files manually, run the Setup ZIP, or bypass signature/version verification. Use this version-specific, signed **1.0.1 → 1.0.2** package instead.

## Changes in this update
- Full Arabic-first visual game content studio (worlds, levels, titles, artwork thumbnails, puzzle master and piece previews, image upload/labels, multiple village scenes and drag/drop building layouts).
- All **349** original Flutter PNG/JPEG/WebP files included as immutable, SHA-256-pinned assets with searchable dashboard inventory; images come from the same checked-out Git commit.
- Published village scenes/backgrounds/building locations included in the game catalog; updated QA Flutter builds render multiple villages with offline cached images.
- Secure published level image gateway and email/guest account fixes from the same branch.
- Explicit, actionable update mismatch errors for future packages: wrong installed/required version, target not newer, or unsupported PHP.
- No database migrations or Composer dependency changes. Existing `.env`, user accounts, wallets, progress, uploads and published snapshots remain outside the release payload.

## Admin installation
**Dashboard → تحديثات النظام والنسخ → التحقق من تحديث**, upload **`PuzzleQuest-Update-v1.0.2.zip` itself** (not the outer GitHub artifact ZIP). Verify trusted Ed25519 signature, matching currently installed version 1.0.1 and PHP>=8.3. The Admin updater takes a verifiable backup before writing and maintains recovery state on failure. Never extract over the deployed site or reuse Setup ZIP for an update.

## Acceptance status
GitHub Actions signing, integrity and automated tests are build gates, **not** evidence of production installation. Test the full in-place 1.0.1→1.0.2 upgrade on staging, confirm live URLs for the published art, and test the Android QA app offline/reconnect and multi-village rendering. Do not merge PR #1 or close Issue #3 without completing these gates.

## Release-candidate sign-off
Automated PHP/Laravel tests, ZIP compatibility checks, and distinct version-error regression tests passed on the preceding commit. Generate a trusted, Ed25519-signed in-place update from the exact final commit. Real cPanel runtime validation remains required before claiming deployment.
