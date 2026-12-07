# PuzzleQuest v1.0.3 — release evidence checklist

**Scope:** existing branch `fix/level-content-download-cpanel-20261126`, Draft PR #1, Issue #3. No production deployment or merge from a build alone.

## Build inputs and artifacts
- QA APK workflow: `.github/workflows/puzzlequest-qa-apk.yml`. Flutter 3.47.6, exact commit checkout, LFS artwork validation, `flutter pub get`, recorded resolved `pubspec.lock` and dependency graph, `flutter analyze`, `flutter test`, signed QA package `com.puzzlequest50sols.com.qa`, `SHA256SUMS.txt`, `BUILD_INFO.json`.
- Flutter dependency blocker: `flutter_svg` was added to `pubspec.yaml` but the committed `pubspec.lock` has not yet been regenerated. The QA workflow uploads `PuzzleQuest-Flutter-Resolved-Lockfile` containing the resolved lockfile, dependency graph and checksum, warns when the committed lock differs, and continues to compile. Commit the generated lockfile to this **same branch** before considering a reproducible production release.
- Admin update workflow: `.github/workflows/puzzlequest-admin-update.yml`. PHP 8.3, Composer install/audit, PHP and JS lint, Laravel tests, ephemeral-key ZIP format test. Trusted artifact requires release-signing environment and persistent Ed25519 secrets, manifest SHA/version checks, and SHA256SUMS.
- Expected ZIP: `PuzzleQuest-Update-v1.0.3.zip` (upgrade only from v1.0.2). Never use Setup ZIP as an update.
- Do not include private keys, .env, DB backups or player uploads in artifacts.

## Owner / authorized QA (must record actual evidence)
- [ ] QA APK downloaded from a successful **final SHA** run, signature verified, installed on physical Android device.
- [ ] Cold start in airplane mode; previously downloaded puzzle pieces and journal replay offline; reconnect; no guest-account/progress loss; no offline coins, stars, unlocks or wallet credit minted.
- [ ] Email signup/OTP and illustrated avatars, avatar connectivity ring, shop illustrations, and Android wallpaper home/lock/both tested on device.
- [ ] Published restoration-map scenes, polygon masks, world/village isolation and server-confirmed completed-level lighting checked on real game and dashboard, not just code review.
- [ ] Signed Admin ZIP produced from same SHA; staged on cPanel with backup and recovery evidence, verified content gateway/master/all puzzle pieces, public/admin pages and rollback plan.
- [ ] Exact-head Flutter, Laravel, JS, dependency/security checks green; required repository reviews and protections satisfied.

**Stop rule:** Until all boxes have independently verifiable evidence, keep PR #1 Draft and Issue #3 open; no merge, branch deletion, or production deployment.

## Authorized CI trigger — 2026-11-29
Owner explicitly requested running the two existing branch-push workflows: QA APK and signed-admin-update validation. This documentation commit intentionally triggers their `push` events. The admin publish job is deliberately not activated without trusted release-signing configuration and acceptance; no production deployment is authorized.

## v1.0.4 owner-authorized signed release attempt
The owner explicitly requested running Actions and producing the v1.0.4 dashboard update and QA APK. This release-marker push triggers both branch-push workflows and enables the signed-update publish job only after Laravel validation succeeds, using the trusted `release-signing` environment. The package must not be represented as installable if signing secrets or validation fail.
