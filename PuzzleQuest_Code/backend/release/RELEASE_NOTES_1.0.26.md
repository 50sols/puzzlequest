# PuzzleQuest Backend v1.0.26 — Safe Rewarded Ad Retry

**Supported update:** Dashboard/Backend 1.0.25 → 1.0.26, cPanel fixed-subdomain layout, PHP 8.3+.

- Recover from Rewarded AdMob no-fill, closing the ad or transient network failure by reusing the existing pending reward request on an explicit next tap.
- Keep one identical reward_request_id, ad unit, and signed server-side verification (SSV) binding for the same player, attempt and bonus type.
- Reject unrelated pending requests and ad-unit changes; never mint coins on the device or before Google SSV verification.
- Preserve all wallets, ledger balances, original uploads, accounts, database records, privacy and advertising settings.
- Ship only `app/Services/Ads.php` and `config/puzzlequest.php`; no migrations, Composer changes, or frontend changes.
- Install from **Admin → Settings → System → System Updates**, using trusted Ed25519 signature validation, verified pre-update backup, SHA-256 verification and post-update health check.
- Fresh Setup ZIP must also be built from the same exact commit. Verify live backend `/api/v1/status` shows version 1.0.25 before uploading this Update ZIP.
- Server code and tests do not prove live AdMob impressions or Google SSV delivery. Verify successful real-device SSV and wallet idempotency before certifying.
