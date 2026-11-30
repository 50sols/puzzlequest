# PuzzleQuest v1.0.19 — Branded Push, World Images, Consent and Phone Cache

**Update:** v1.0.18 → v1.0.19 only, cPanel fixed subdomain, PHP 8.3+. Preserve all player data, uploads and existing Firebase service account credentials.

**Dashboard:** Owner can select a published world cover for a one-player Test Push; schedule a promotional world notification using the selected published world, bilingual content, local wall-clock scheduling, optional recipients, expiry, and explicit approval. World images are server-resolved, first-party, published and HTTPS only, not user-supplied URLs. Separate promotional consent is required in addition to ordinary Push consent; existing quiet hours 22:00–08:00 and rolling 2/day cap apply. Provider acceptance is not proof of device delivery.

**Android app:** Custom white PuzzleQuest puzzle silhouette for status bar; official launcher logo as large icon; unique original four-note chime on a new Android notification channel; optional world photo as rich BigPicture. Foreground notification images are validated by host/size and stored in a 24MB private cache. World and shop artwork remains pinned by SHA-256 on disk with up to 220MB and prefetches published covers; new digest triggers a new file, unchanged digest never causes repeat image fetch. Puzzle pieces already use immutable revision SHA caching.

**iOS:** Includes the custom sound as a Flutter asset and copies it into Library/Sounds at app startup, subject to Xcode/APNs real-device verification. Rich image display on iOS may require a Notification Service Extension and is not verified by Android CI.

**Release artifacts:** `PuzzleQuest-Setup-v1.0.19.zip` one-ZIP clean install with composer production vendor and web installer; `PuzzleQuest-Update-v1.0.19.zip` trusted Ed25519 ZIP. Both produced by the same exact commit and accompanied by manifest, hashes, build info, and tests.

**Acceptance boundary:** GitHub code and APK validation does not certify a clean cPanel/MySQL install, staging upgrade, backup/restore, push device receipt, APNs image delivery or user acceptance. Do not merge/release to production until these gates pass.
