# PuzzleQuest — Push-enabled Android QA release (FCM, opt-in)

## Why the November 30 QA APK shows "no Push device registered"

Existing `PuzzleQuest-QA-APK` had `PUSH_CONFIGURED=false` and an intentionally fake
`puzzlequest-qa-offline` `google-services.json`. Its login and permission prompts
are functional, but cannot generate an FCM registration token. Backend device rows
require a real, opted-in FCM token sent through authenticated `POST /api/v1/push/devices`.
**Do not manufacture tokens or mark users ready just because they have logged in.**

## One-time publisher configuration

1. In [Firebase Console](https://console.firebase.google.com/), open project
   `puzzlequest50sols`. Register a second **Android app** with exactly this
   package/application ID: `com.puzzlequest50sols.com.qa`. This is separate from the
   production Google Play package `com.puzzlequest50sols.com`. If this QA Android
   app is already registered, use its existing configuration.
2. Download **google-services.json for the .qa Android app** (not the production
   client's JSON). In GitHub repository settings, go to **Secrets and variables →
   Actions → New repository secret**, name it
   `PUZZLEQUEST_FIREBASE_ANDROID_QA_JSON` and paste the complete JSON content.
   Do not commit this file or provide server service-account private keys inside
   the mobile APK. The Actions secret never appears in the APK artifact.
3. In the web dashboard, the owner must separately configure the **Firebase HTTP v1
   service-account JSON**, encrypted server-side in the existing Firebase settings
   form. Its `project_id` must match `puzzlequest50sols`. Enable the project's
   Firebase Cloud Messaging API where necessary. Server credentials never belong
   in `google-services.json` or public Git.
4. On GitHub Actions select **PuzzleQuest | QA APK → Run workflow**, select branch
   `fix/level-content-download-cpanel-20261126`, and set
   `enable_firebase_push=true`. The pipeline validates exact project and `.qa`
   package ID; missing or placeholder client configuration fails before APK
   compilation. Push-enabled artifact is **PuzzleQuest-QA-Push-APK**.
5. Install the QA APK alongside the Play Store version (it uses a different
   `.qa` package and test signing). Launch it, choose **Allow notifications**,
   accept the Android 13+ OS permission prompt, and sign in to a real account or
   create a guest. Check **Privacy Consent → Push device registration status**.
   It must say **registered** only after the API confirms token storage.
6. From **Dashboard → Notifications & Scheduling → Test Push**, search the
   actual player ID and send an owner-confirmed test notification. Inspect FCM
   provider response and verify physical receipt on the device; provider
   acceptance alone does not prove the notification was delivered.

## Fail-safe controls

- Normal branch push and normal manual QA workflows still use official Google
  AdMob demo units and `PUSH_CONFIGURED=false`, producing
  **PuzzleQuest-QA-APK-NoPush**, not an ambiguous Push-capable APK. The user may
  test in-app Inbox, account consent and ads without Firebase credentials.
- `enable_firebase_push=true` is accepted **only via an explicit manual dispatch**
  with the publisher's Firebase QA client stored as an Actions secret.
- QA builds never carry production AdMob ad-unit IDs, and QA rewarded tests grant
  no coins/hints. Mobile client configuration is not an FCM **server** key.
- The original notification preference persists across an app update. On sign-in
  or app restore the client attempts to register the token again only when both
  the user choice and current OS permission allow it.
- For iOS: register a separate Firebase iOS application, configure APNs
  entitlement/certificate, supply `GoogleService-Info.plist`, build and test
  separately. Android configuration cannot unlock iOS push.
- This procedure does **not** deploy the backend, change Play Store production,
  or verify a real device without owner-provisioned Firebase configuration.
