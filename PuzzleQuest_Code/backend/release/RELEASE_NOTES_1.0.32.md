# PuzzleQuest v1.0.32 — Free First Shuffle & Verified Rewarded Shuffles

**Signed Admin ZIP from v1.0.31 to v1.0.32**. No production CLI or SSH needed; no schema changes or Composer dependency changes.

## Changes
- First requested shuffle is free on each online puzzle attempt.
- Every later shuffle requires one distinct Google AdMob server-side verified rewarded impression. Only signed SSV callbacks grant credits.
- A verified but unused shuffle is reusable on the same attempt without watching a second ad; one grant can never pay for two shuffles.
- Never deduct coins or legacy wallet shuffle inventory for these online assistance uses.
- Reward request validation supports the `shuffle` type and rejects ads before the free shuffle is consumed.
- Mobile 1.2.15 (code 23) displays FREE / AD affordance with no large extra action row. Clearer API 422 diagnostics distinguish a server not yet updated from an unavailable ad.
- Preserve .env, storage, uploads, users and existing progress; signed update enforces installed version 1.0.31.

## Production installation
1. From Super Admin → Settings → System → System Updates, check **Current Version**.
2. If the server is still **1.0.30**, first apply the already-signed **1.0.31** package with its own backup and health check. The older server returns **422** for newer reward types not in its validation allowlist.
3. Make a fresh verified backup, then upload the trusted signed **PuzzleQuest-Update-v1.0.32.zip**, verify Ed25519 and SHA-256, and install from the dashboard.
4. Confirm status version **1.0.32**, test live Google SSV for +30 seconds, skip and shuffle (first free, second and third each require a separate real signed view).
5. Upload the signed **PuzzleQuest-Play-v1.2.15-code23** AAB when verified. The app ZIP/Android AAB does not install the backend update automatically.
6. If a health check fails, follow the recorded backup/recovery process; do not assume that an arbitrary DB migration is reversible.

## Verification
GitHub CI validates source and the ZIP before release. A green build alone does not verify the live server or real Google callbacks.
