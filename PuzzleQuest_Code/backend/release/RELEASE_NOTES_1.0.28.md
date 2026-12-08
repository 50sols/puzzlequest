# PuzzleQuest 1.0.28 — AdMob SSV Validation and Reward UX

**Signed admin upgrade:** 1.0.27 → 1.0.28, PHP 8.3+, fixed cPanel layout.

- Accept valid Google-signed AdMob rewards with the positive reward_amount and nonempty reward_item configured in the publisher's AdMob ad unit, rather than requiring internal game labels. Values are metadata; the game's award amount is fixed by trusted server rules.
- Preserve verification of Google's ECDSA signature, bound user ID, rewarded ad unit, server-issued reward_request_id, request expiration, transaction deduplication and single-credit wallet ledger.
- Reject zero, negative and invalid reward metadata; keep old and new pending confirmations independently verifiable.
- Flutter 1.2.6+12 bounds confirmation polling, shows a short nonblocking pending state, exposes a "Check reward" retry without replaying the ad, and avoids long spinner when callbacks are delayed.
- Requires publisher to ensure rewarded AdMob unit has server-side verification enabled and callback URL exactly https://puzzlequest.50sols.com/api/v1/ads/ssv ; app code cannot configure AdMob account settings.
- No schema migrations, dependency updates, DB rollback assumptions, upload changes or secrets.
- Server update and signed Play AAB are separate deliverables; do not certify a live Google reward until device and server SSV logs confirm it.
