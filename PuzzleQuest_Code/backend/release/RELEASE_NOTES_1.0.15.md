# PuzzleQuest v1.0.15 — Existing-World ZIP Reconciliation

**Upgrade:** 1.0.14 → 1.0.15 only on `cpanel_fixed_subdomain_v1`, PHP 8.3+.

## Change
- Admin → Notifications → Test Push player search now lists active users including guests, shows their consent/device readiness, supports name/email/player-ID search and allows one-device tests only for eligible players. The dashboard never exposes FCM tokens. Receiving Push still requires a compatible Firebase-configured APK and device permission.
- ZIP import recognizes existing world by stable `world.id` even when ZIP world position differs from the position already assigned in production. The server's existing position is preserved; no other world gets reordered or overwritten.
- The entire uploaded bundle is first validated against its ORIGINAL signed metadata identities and hashes; any necessary `display_code` normalization is done only on securely extracted temporary copies of `level.json` and nested puzzle ZIP files, after validating the uploaded ZIP's SHA-256. The user does not need to edit/rebuild the bundle.
- World cover, background, stage thumbnail art, localized names and immutable puzzle revisions are imported. Missing levels are added, matching stages updated by stable ID, unrelated levels and previous published content remain unchanged.
- Exact active gameplay versions, scores, stars, players, wallets and attempts are preserved; new revisions only activate after owner-approved QA + publication.
- If an existing world has pending unpublished artwork drafts, an owner who explicitly authorizes a ZIP update may replace these *drafts*; published snapshots remain immutable. Explicit consent and fresh reauthentication still apply.
- A ZIP with a different world ID colliding with another world position is refused. We never merge unrelated worlds by title or position.

**Checks:** Laravel feature integration covers existing-world reorder discrepancy, draft→publish, old revision retention and no duplicate world. Signed ZIP signature/hash check, backup and cPanel staging upgrade are mandatory. Production installation and a real-device content test are not implied by CI green.
