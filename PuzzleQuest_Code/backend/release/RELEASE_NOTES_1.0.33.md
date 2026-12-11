# PuzzleQuest Dashboard 1.0.33 — Friends Arena

From: **1.0.32** · To: **1.0.33**

## Highlights

- Player-to-player invitations using permanent, random 10-digit Friend IDs and shareable links.
- Mutual-consent friend requests, friendship removal, blocking, and privacy-respecting Online/Offline presence.
- 1v1 **Live Race** (accepted challenge, 10-minute window) and **Async Race** (48-hour window).
- Server-pinned published puzzle revision, one authorized attempt per player, score/time settlement.
- No competitive rewarded ads, bonus coins, stage unlocks, ranking inflation, or assisted puzzle progress.
- New **Admin → Friends Arena** metrics, feature stop control, and moderation cancellation.
- Public `/f/{friend_id}` invitation landing page and protected social API routes.
- Existing users, wallets, `.env`, uploads and settings remain unchanged.

## Deployment

Use only **PuzzleQuest-Update-v1.0.33.zip**, digitally signed by the established publisher key, inside **Admin → System Updates** on an installed Dashboard version **1.0.32**. Backup first. The single additive migration `2026_12_11_000001_create_friends_arena.php` is **forward-only**; never attempt an automatic database rollback. On a failed installation, stop and use the verified backup and the recorded recovery process.

The Setup ZIP is for **fresh installations only**; do not apply it to an existing installation.

## Dependencies

Production Composer dependencies unchanged. No terminal commands are required from the production administrator; vendor is already included in Setup ZIP, and Update ZIP changes no vendor packages.

## Compatibility note

Android 1.2.18+26 must be distributed with the backend 1.0.33 release. Friends Arena requires verified accounts and a reachable backend; invitation requests are accepted only after the invitee approves them. The shared landing page has a custom Android deep link and a web/Play fallback. Universal App Links and production FCM delivery require platform-specific domain entitlement and device validation; do not claim those are production-verified solely from CI.

## Verification

GitHub Actions must pass: Laravel tests, Flutter analysis/tests, signed ZIP validation and Setup extraction, signed AAB creation and signature verification. CI success alone is not a real hosting upgrade, so verify a staging upgrade and two-device Live/Async race before declaring production deploy complete.
