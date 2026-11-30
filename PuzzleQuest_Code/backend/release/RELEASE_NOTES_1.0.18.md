# PuzzleQuest v1.0.18 — Firebase Test Push Reliability

**Signed Dashboard ZIP compatibility:** only installed v1.0.17 → v1.0.18, PHP 8.3+, `cpanel_fixed_subdomain_v1`.

## Fix
- Firebase HTTP v1 test notification sends now request HIGH Android priority and `puzzlequest_push` channel with a short time-to-live, plus APNs alert priority 10. Normal campaign throttling and opt-in rules remain unchanged.
- Owner-only **Notifications → Test Push** now shows the most recent eight test sends, including safe provider HTTP status, message reference, Android/iOS device platform and a clear distinction between **Firebase accepted** and **device receipt unverified**.
- In-app Inbox remains independently available. The user must consent to notification permission, have an active registered FCM device and pass protected owner reauthorization for a single-recipient send. No token, private service-account key, email secret or Firebase OAuth credential is written into the audit.
- Invalid/expired FCM tokens are deactivated when provider reports UNREGISTERED/INVALID_ARGUMENT.
- Native app follow-up requires a **new publisher-signed Android/iOS build** with foreground FCM listeners and platform-native notification presentation; this backend ZIP alone does not update the already installed mobile app.

## Safety and acceptance
- Config `.env`, live user data, uploaded files and saved server-side Service Account remain intact.
- No schema changes, no Composer dependency changes, and no reversible database migration is assumed.
- QA uses Google AdMob test IDs and no Push; original production app uses the uploaded real Firebase mobile client files.
- CI must confirm the exact final SHA, Laravel tests, authenticated signed ZIP, checksums and payload allowlist.
- **Not accepted for production until** staging upgrade from v1.0.17 with backup/recovery, actual original-app APK installation/signing, foreground/background delivery check on a physical device, and external confirmation of FCM receipt. Provider acceptance alone is not end-to-end verification.
