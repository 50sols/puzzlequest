# PuzzleQuest Backend Dashboard v1.0.17 — trusted signed update request

**Owner request (2026-11-30):** configure nonintrusive Google AdMob test ads in QA and safely manage separately typed production Banner, Interstitial and Rewarded unit IDs through the dashboard. Android publisher-owned AdMob App ID is `ca-app-pub-3218037275900725~5247785686` (an App ID, not an ad unit).

**Exact verified source before marker:** `2ece4d569796f9eca8b56eb85d1e8474b32f7655`. Laravel tests, Composer audit, PHP lint, JS contract and temporary-key Ed25519 ZIP validation: [Actions 46354636287](https://github.com/50sols/puzzlequest/actions/runs/46354636287) **SUCCESS**. Flutter analyze/tests, test-signed QA APK build, signature, `.qa` identity and official Google sample Android App ID: [Actions 46354636285](https://github.com/50sols/puzzlequest/actions/runs/46354636285) **SUCCESS**. QA APK artifact exists and is not store-signed.

**Upgrade path:** 1.0.16 → 1.0.17 only, PHP 8.3+, `cpanel_fixed_subdomain_v1`. Sign this marker commit with the persistent trusted Ed25519 key after exact-HEAD validation and publish the resulting Dashboard ZIP artifact for **staging / owner acceptance**. No production deployment or automatic live activation.

**Ad policy:** first interstitial after 3 completed levels and 8 minutes, minimum 3 further completions and 8-minute cooldown, max 3 per rolling 30 minutes, 3/session and 6/day; banner only on browsing screens below footer; rewarded opt-in for hint, full-image preview and verified first-completion coins. Google official demo ad units exclusively in QA. Rewards use signed SSV and idempotent ledger; test ads grant no real benefits. Production units are kept inactive until separate publisher/privacy/SSV approval.

**Mandatory unverified gates:** staging upgrade from a real installed v1.0.16 with backup/recovery, on-device sample ad fill, physical UX/gesture/flow verification, signed production APK with real AdMob unit IDs and legal/age audience approval. Keep existing Draft PR open and do not merge by build success alone.
