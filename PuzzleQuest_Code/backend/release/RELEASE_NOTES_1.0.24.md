# PuzzleQuest Dashboard v1.0.24 ? Unified AdMob and API Compatibility

**Update:** installed Dashboard **1.0.23** to **1.0.24**, PHP 8.3+, cpanel_fixed_subdomain_v1.

## Delivered changes
- Merge Android Banner legacy schema_version/enabled/reason/android_unit/ios_unit fields with banner_enabled/interstitial_enabled/rewarded_enabled/production_live/units on one public GET /api/v1/ads/config. No credentials or secrets are returned.
- Preserve real Google publisher ID pub-3218037275900725 and independent ad-unit identifiers. iOS IDs are optional for Android.
- Owner-only, reauthenticated Banner policy editor, audience/child-directed controls and emergency stop.
- Independent owner-only paid go-live/stop with privacy and verified SSV acceptance. Paid serving stays OFF until manual approval.
- Preserve Google SSV server-authoritative reward grants and server-authorized interstitials with frequency limits.
- A separate Flutter update 1.2.4 (10) is needed for the Android Banner fix and newly integrated features. Dashboard ZIP alone does not update Play Store apps.

## Update safety
- Exact upgrade 1.0.23 -> 1.0.24 with eight source/config/view/route files. No DB migrations or Composer dependency changes.
- Preserve .env, APP_KEY, MySQL/MariaDB, user progress, passwords, uploads, storage, settings, private credentials and the previously published puzzle revision inventory.
- Verify a trusted Ed25519 signature, SHA-256 for every payload file, backup and update locks, then apply only via Admin ? System Updates. Never extract directly over cPanel files.
- Validate backup and recovery and exercise installation on staging before touching production.
- Post-upgrade verify /health version 1.0.24, /app-ads.txt plain text, live API schema, banner and SSV device behavior, and relevant child/privacy policies.

## Evidence boundary
CI and signed ZIP success are not production upgrade certification, AdMob account approval or verified ad revenue. A new signed 1.2.4 (10) AAB must separately be uploaded through the publisher account.
