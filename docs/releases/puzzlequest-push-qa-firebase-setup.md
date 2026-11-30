# PuzzleQuest — Push-enabled Android QA release (FCM, opt-in)

## Why the November 30 QA APK shows "no Push device registered"

Existing `PuzzleQuest-QA-APK` had `PUSH_CONFIGURED=false` and an intentionally fake
`puzzlequest-qa-offline` `google-services.json`. Its login and permission prompts
are functional, but cannot generate an FCM registration token. Backend device rows
require a real, opted-in FCM token sent through authenticated `POST /api/v1/push/devices`.
**Do not manufacture tokens or mark users ready just because they have logged in.**

## What was already provided

The original PuzzleQuest handoff documented Android `google-services.json`
and iOS `GoogleService-Info.plist` under mobile configuration references.
The public GitHub uploader initially excluded both filenames. The owner
subsequently supplied both original client files, now restored as tracked
Android and iOS production configs on `fix/level-content-download-cpanel-20261126`.
Their Git blob hashes were verified against the uploaded originals. The QA
workflow's placeholder JSON is **not** one of the original Firebase client
files. Do not replace original mobile credentials with placeholder values,
and do not ask for a new Firebase project.

The server's **Service Account JSON** is entered from
**Dashboard → System Settings → Firebase Android / Firebase iOS**.
The backend encrypts it and uses it for Firebase HTTP v1 OAuth.
This is enough for server authentication, but it cannot replace the
mobile client configuration bundled into each Android/iOS application.

## One-time publisher configuration

1. Use the original Android `google-services.json` and iOS
   `GoogleService-Info.plist` from the project's mobile sources; do not
   recreate them. The former belongs in the Android application build
   workspace, the latter in the iOS Runner build configuration.
   For **QA** only, Android's installable package is
   `com.puzzlequest50sols.com.qa`; it needs an existing matching Android
   Firebase client in the same `puzzlequest50sols` project. If the
   original JSON contains only `com.puzzlequest50sols.com`, it belongs
   to the production package and does not configure `.qa`.
2. On an authorized build workspace with the original matching client file,
   the workflow uses `Game/android/app/google-services.json`, or the handoff's
   `03_HANDOFF/MOBILE_CONFIG_REFERENCES/google-services.json`.
   The checked-in Android file is present now, but it is the **production**
   client, not a match for the `.qa` application. The workflow skips a
   nonmatching production client when looking for QA configuration.
   Alternatively, a matching QA client JSON from the same Firebase project
   can be placed in a GitHub Actions secret named
   `PUZZLEQUEST_FIREBASE_ANDROID_QA_JSON` (one-time provisioning),
   because the uploader intentionally excluded this client file.
   Never place a Firebase service-account private key inside a mobile APK.
   The dashboard Service Account remains server-side only.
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
