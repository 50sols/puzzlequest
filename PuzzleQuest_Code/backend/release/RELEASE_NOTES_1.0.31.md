# PuzzleQuest v1.0.31 — Verified Gameplay Rewards & Secure Composer Upgrade

**Signed cPanel Admin Update ZIP: v1.0.30 → v1.0.31.** Includes patched production Composer libraries and the code changes, with no SSH, npm, or Composer commands required on live hosting.

## Changes
- SSV-signed +30-second clock extension and stage skipping (16 / 30 / 50 confirmed ad views).
- Distinct signed reward-request ID for each deliberate extra-time or skip ad to prevent reusing an unearned pending request.
- Permanent crown achievement after ten legitimately earned coins, preserved after spending.
- Patch twelve Laravel advisories by upgrading `laravel/framework` **13.44.1 → 13.46.0**. Patch two public Guzzle advisories by upgrading production `guzzlehttp/guzzle` 8.6.0 → **8.6.5** and `guzzlehttp/psr7` 3.6.0 → **3.6.1**.
- Package the full **affected** Laravel + Guzzle + PSR-7 production package trees, generated Composer autoload metadata, and `composer.lock` with the signed update (no runtime dependency downloads). Unchanged vendor libraries remain in place.
- No schema migrations; preserves live .env, database, uploads and storage.

## Installation and verification
1. Use **Super Admin → Settings → System → System Updates** and create/verify a complete backup.
2. Confirm currently installed version is **1.0.30**. Upload **PuzzleQuest-Update-v1.0.31.zip** and verify the trusted Ed25519 signature and SHA-256 manifest.
3. Install the update and verify `/api/v1/status` reports **1.0.31** and Admin health checks pass.
4. Use a production-signed Android build to test a real AdMob rewarded ad for +30 seconds and an independently signed stage-skip impression. Verify balances and stages **only** after Google SSV callback.
5. If installation fails, leave maintenance enabled and use the verified pre-update recovery backup. Never assume database migrations are reversible.

The Setup ZIP is for fresh sites, not an installed live site. GitHub CI validates ZIP integrity but **does not prove** a real production deployment or device ad verification.

## Two upstream advisory range false positives
Composer's live security feed currently advertises `PKSA-4hy6-m98j-dz9f` and `PKSA-8qx3-n5y5-vvnd` using a malformed `|` OR range which mistakenly flags Laravel 13.46.0. The authoritative vendor notices say these are patched in Laravel >=13.27.0 and Laravel >=12.1.1 respectively (the latter does not affect Laravel 13). The exact two IDs are documented in `composer.json` as scoped exceptions. All other advisories remain blocking, and CI enforces the pinned Laravel >=13.46.0 version. Vendor advisories:
- https://github.com/laravel/framework/security/advisories/GHSA-5wcm-3v2w-8362
- https://github.com/laravel/framework/security/advisories/GHSA-78fx-h6xr-vch4
