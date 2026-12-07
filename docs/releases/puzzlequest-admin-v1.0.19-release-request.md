# PuzzleQuest 1.0.19 — Owner-requested signed release marker

**Branch:** `fix/level-content-download-cpanel-20261126`. **Validated exact source SHA:** `543e3a2c4441ff9fe261335dd45a23bddb669eb4`.
**Laravel CI:** [GitHub Actions 46373510997](https://github.com/50sols/puzzlequest/actions/runs/46373510997), SUCCESS on the same source SHA.

Owner confirmed Push works in Firebase diagnostic build, requests official game-branded icon, custom sound, world image attachment, owner-scheduled promotional world campaigns with opt-in, and faster device-side cache. All implemented on the same working branch.

**Signed outputs from this release-marker commit:**
- `PuzzleQuest-Update-v1.0.19.zip`, trusted Ed25519 signature, supported **1.0.18 → 1.0.19 only**.
- `PuzzleQuest-Setup-v1.0.19.zip`, full clean install including production Composer dependencies, original LFS artwork, and web installer. **Never extract the Setup ZIP over the production installed site.**
- Manifest, release notes, build data and SHA-256 for both.
- Companion Android Firebase diagnostic build for test device only, with non-store signature and sample AdMob.

**Important:** Do not remotely deploy, reset/reseed, alter server secrets, merge draft PR #1 or close Issue #3. Required cPanel/MySQL fresh install, upgrade rehearsal, backup verification, Android device delivery and iOS APNs rich media testing remain separate acceptance gates. CI artifact availability alone does not establish successful production installation.
