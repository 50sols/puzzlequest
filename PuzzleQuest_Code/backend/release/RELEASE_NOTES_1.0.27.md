# PuzzleQuest Backend 1.0.27 — Rewarded Ad Pending Request Isolation

**Supported signed dashboard update:** 1.0.26 → 1.0.27, PHP 8.3+, cPanel fixed-subdomain deployment.

- Fix the misleading “Another reward request is pending” error after moving between levels.
- A pending AdMob request from a previous stage or different reward type can no longer block a new legitimate request. Pending requests for the **same stage and same reward type** still reuse the identical SSV-bound request ID on an explicit retry.
- Preserve the original 24-hour Google SSV verification window for each request. Both old and new callbacks may be processed, but credit is only granted by a valid signature and verified transaction, with duplicate-callback and per-attempt limits.
- No client/APK/AAB rebuild required; the production Flutter client remains 1.2.5+11.
- No database migrations, automatic reward credits, users, wallets, secrets, uploads or Composer dependencies are changed.
- Apply in Admin → System Updates after confirming the production backend reports 1.0.26. Verify Ed25519, back up files and database, apply and check /api/v1/status reports 1.0.27.
- Automated tests verify two outstanding requests across attempts with exact same-request retries and valid out-of-order SSV callbacks, plus no double wallet grants.
- CI does **not** certify deployment on cPanel or live paid ad fill. Test an actual device after deployment.
