# PuzzleQuest — Production-only Firebase Push (owner decision)

**Owner-locked policy:** Push notifications belong **only to the original
Android and iOS application**. Separate QA APKs are for gameplay and Google's
sample AdMob ads only and must never register FCM, request native notification
permission, expose a misleading Push readiness control, or alter notification
consent belonging to the user's production account.

## Original mobile configuration

- Android: `PuzzleQuest_Code/Game/android/app/google-services.json`
- iOS: `PuzzleQuest_Code/Game/ios/Runner/GoogleService-Info.plist`
- Firebase project: `puzzlequest50sols`
- Original Android application ID and iOS bundle ID: `com.puzzlequest50sols.com`

Both original publisher-provided client files are tracked on the working branch.
They are used only by platform builds matching the original app identity.
Android production builds require `--dart-define=PUSH_CONFIGURED=true`
and production (not `localTestRelease`) application ID. Never confuse a
test-signed `.qa` APK with an update to the original Play Store app.
The original Store app requires the publisher's approved signing keys.

## Laravel server credentials

Dashboard → System Settings → Firebase Android / Firebase iOS accepts the
publisher's **Firebase HTTP v1 Service Account JSON** and stores it encrypted.
This credential authorizes outgoing sends by Laravel; it is **not** one of the
mobile client files, and must never be added to public Git or an APK.

On the original application, after a player explicitly allows notifications,
Firebase Messaging obtains the platform-specific token and the client submits
it over authenticated `POST /api/v1/push/devices`. The dashboard can send a
test Push only to users with explicit consent and an active registered token.
No registration or delivery can be inferred merely from login. iOS also
requires tested APNs authorization/entitlements and valid signing.

## QA invariants

- `.github/workflows/puzzlequest-qa-apk.yml` has **no** Push enable switch,
  no Firebase QA client secret, and always compiles
  `--dart-define=PUSH_CONFIGURED=false`.
- The default QA APK remains `com.puzzlequest50sols.com.qa`, signed for
  device testing only; Firebase's temporary build-only dummy client satisfies
  the Google Services Gradle plugin, but Push is disabled and no FCM token
  is requested. It is never committed over the original production JSON.
- No first-launch permission request, in-app notifications consent controls,
  FCM registration attempt, or server-side notification opt-in changes in QA.
  Existing inbox/server notifications remain available independently.
- CI must verify QA no-Push behavior and the original application's opt-in
  widget behavior separately, with mock OS channels.
- The real production release/physical-device verification is an independent
  approval path; a successful test-signed QA APK is not evidence of production
  registration, FCM delivery or App Store signing.

This document supersedes the older QA-Push provisioning instructions that
previously occupied this path.
