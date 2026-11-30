# PuzzleQuest 1.0.20 — Gameplay clarity, stage artwork, all-image prefetch and persistent rewards

**Safe update**: Dashboard 1.0.19 → 1.0.20, cPanel fixed subdomain. Full clean-setup ZIP is for NEW installations only, never overwrite a live installed site. PHP 8.3+, production Composer dependencies and Web Installer included in Setup ZIP.

### Backend data and API
- Hint assistance now REQUIRES an explicitly selected unplaced `piece_id`, validates it against the pinned attempt's published puzzle snapshot *before* debiting the server-authoritative hint wallet, and reveals only that selected piece's actual anchor. Wrong/omitted/already placed pieces get HTTP 422 and **no deduction**.
- Daily rewards are locked by player ID and persisted with one unique `claims(user_id,type=daily,reference=UTC-day)` row per day. Returns `next_day`, `claimed_day`, `completed_days_in_cycle`, `total_claims`, `claimed_today`, `last_claimed_date` and next UTC reset. Claimed rewards remain in the wallet ledger. Historical claims are not deleted or reset. Standard seven-day cycle rotates after day 7.
- No schema migrations, reseeding, secret modifications or Composer dependency changes.

### Flutter Android / iOS companion
- Clearly visible high contrast grid over the intentionally dimmed puzzle image, maintaining canonical snap anchor positions; wrong placement briefly tints the entire board red and locally correct placement green.
- Hint action requires tapping a specific piece in the two-row tray first; selected piece is highlighted on the board after server confirmation.
- Compact stage tiles use the published stage image full bleed; if unavailable, a SHA-pinned master puzzle image (bundled or previously downloaded), keeping locked tiles visually subdued.
- Missions shown vertically in a **single scroll list**, compact green reward claim beside the coin icon and amount; the completed claim action is disabled.
- Daily reward calendar shows the actual server-confirmed day and accumulated per-account claim history, not an invented local counter.
- After an authenticated successful backend catalog load, quietly and sequentially prefetches all currently published studio images and all published downloadable stage masters/pieces; shop artwork is prewarmed too. Unchanged SHA-256 digest uses verified on-device files with no repeat GET, while changed revisions re-fetch. Download work runs only while the app remains open; partial verified cache survives future launches. No detached phone background service or forced mobile data exemption.
- All previously added original-Firebase Push diagnostic controls, branding, opt-in promotions, custom chime and rich world images remain preserved.

### Release/acceptance gates
- Laravel feature tests cover no-charge invalid hints, specifically chosen valid hints, 8 consecutive daily claims including day-7 rollover and repeat claim rejection.
- Flutter tests cover the 16/36/64/100 tile guide geometry and all-world prefetch integrity/cache reuse, plus existing navigation and mission regression suite.
- Release CI signs Update ZIP with persistent trusted Ed25519 signing keys, verifies SHA-256 and manifest Git SHA, builds full Setup ZIP including production vendor and Web Installer from same commit. Test APKs use temporary development signing and do not replace Play Store packages.

**Not certified by GitHub CI alone**: live device snap feedback QA, real-device offline/cache performance on slow network, clean cPanel/MySQL Setup install, Backup/Recovery and staged Upgrade rehearsal, production FCM delivery, App Store signed release. Do not auto-deploy or merge Draft PR without these acceptance gates.
