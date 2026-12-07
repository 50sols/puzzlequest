# PuzzleQuest Dashboard v1.0.13 — Admin Push Test, Releases and One-Click World Publishing

**Upgrade contract:** 1.0.12 → 1.0.13 only, cpanel_fixed_subdomain_v1, PHP 8.3+.

- **Targeted Push Test:** owner-only; search/select one registered user with a permitted active device, enter message title and body, confirm, then submit a single-device FCM test message. Requires user opt-in and recent owner reauthentication, with rate limits of 1/minute and 5/day. No token exposed; provider acceptance is not proof of device delivery. One matching inbox entry created for the tested user.
- **Update history:** Module 11 system releases rendered in an HTML details accordion, initially closed. Update/backup forms remain visible.
- **Bulk Import:** retain safe draft-only option. Owner-only second button imports entire new ZIP, validates metadata, SHA256, actual piece geometry and masks, then publishes world art, level thumbnails, exactly one active approved puzzle revision per stage, and the world in a single database transaction after explicit owner/device QA attestations and fresh reauthentication. Alternate puzzle variants remain QA-ready drafts because current runtime supports one active revision per stage. Any failure rolls back transactional visibility and cleans allocated assets.
- No migrations, Composer dependency changes, updates to existing worlds, old uploads, player records or wallet.
- **Deployment gates:** trusted Ed25519 signature, verified backup, staging upgrade, owner and real-device QA. New code is not proof of production delivery.
