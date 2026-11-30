# PuzzleQuest Dashboard 1.0.21 — Production AdMob launch controls

**Upgrade:** only Dashboard `1.0.20 → 1.0.21`, cPanel fixed-subdomain, PHP 8.3+. Production 1.0.21 is required before enabling paid AdMob from Android Play AAB 1.2.2 (8). Prior installed versions need their supported sequential updates.

## Security and delivery
- Adds owner-only, recently reauthenticated AdMob Production On/Off control to Dashboard module 9. All enabled Android units must be genuine (`ca-app-pub-3218037275900725/NNNNNNNNNN`). Fresh policy save stops serving and requires explicit renewed publisher approval.
- Require publisher confirmation of regional consent, 13+ audience, configured rewarded item (`puzzle_reward`, amount `1`) and genuine Google SSV route `/api/v1/ads/ssv`. This is **a publisher attestation, not a replacement for a real device/SSV integration test**.
- Backend rewarded request rejects unapproved or unconfigured units and does not fall back to env or demo ad units. Interstitial authorization fails closed until go-live.
- Flutter release initializes Google UMP consent after account/guest authorization and never requests paid ads before `canRequestAds` allows it. Privacy options available from Privacy & Security when required. Play build uses publisher Android App ID and `ADS_TEST_MODE=false`, `ADMOB_CONFIGURED=true`.
- No database migrations or Composer dependency changes. The ZIP excludes `.env`, user uploads, storage, database and private keys; the updater performs signature/checksum/version validation and backup before applying.
- Change set: `AdminController.php`, `AdConfiguration.php`, `Ads.php`, `config/puzzlequest.php`, `resources/views/admin/module.blade.php`.

## Acceptance gates
- Run Laravel tests including owner authorization, disabled reward request and interstitial test; exact-head mobile analysis/tests; verify Ed25519 signed ZIP, SHA-256, version bounds and no protected files.
- Rehearse Update ZIP on staging from installed 1.0.20, verify signed key and rollback backup before any live deployment. Live cPanel version is not inferred from repository.
- In AdMob, create actual Android banner/interstitial/rewarded unit IDs, set up region-based UMP privacy message and SSV callback, then test a genuine ad on an authorized test device using test-device configuration. Don't click your own live ads.
- If external AdMob delivery, consent, SSV or cPanel staging is unverified, do not claim advertising revenue is live.
