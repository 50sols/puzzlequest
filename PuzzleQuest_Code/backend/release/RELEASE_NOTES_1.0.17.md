# PuzzleQuest v1.0.17 — AdMob QA & Monetization Controls

**Supported signed update:** from installed v1.0.16 to v1.0.17 only; PHP >=8.3 and cpanel_fixed_subdomain_v1.

- Owner-only Dashboard → Ads & Monetization adds independently editable Android/iOS Banner, Interstitial and Rewarded production ad-unit fields. Android publisher App ID is `ca-app-pub-3218037275900725~5247785686`; App ID with `~` is compiled into the Android native APK, not saved as an ad unit with `/`.
- Runtime banner/rewarded/interstitial toggles, configurable minimum completed stages (3), interstitial cooldown (8 minutes), rolling 30-minute cap (3), per-session cap (3), UTC daily cap (6). Ads are not shown during active puzzle play, on app startup/exit, or while rewards are being confirmed.
- First-completion coin multiplier: a player may opt in to one Rewarded ad to earn +500 once for the original first completed attempt only; no coins are credited in test mode. Verified Google SSV authenticates the exact ad request, player, completed attempt, amount and unit, with idempotent wallet ledger grants. No impact on stars or progression.
- Backward compatible authenticated API GET `/api/v1/ads/config`. Legacy SSV remains authoritative: QA rewarded test ads never create currency or preview entitlements.
- Google official demo AdMob IDs only in QA APK, including release-mode QA. QA Android has Google's sample App ID, whereas publisher Android builds have the owner-supplied App ID. iOS uses Google's official sample App ID until the separate publisher iOS App ID is supplied.
- Production paid requests remain OFF. Saving IDs does not bypass legal/privacy, applicable minors policy, or verified SSV go-live gates.
- No schema/data migrations or Composer changes; keep active player progress, uploads, credentials and live .env unchanged.

**Release acceptance:** exact-head Laravel + Flutter tests, signed ZIP hash verification, staging upgrade from v1.0.16, real Android QA ad visibility and transition behavior, absence of paid requests, and independent production approval. Build/CI pass alone does not verify real AdMob fill or paid delivery.
