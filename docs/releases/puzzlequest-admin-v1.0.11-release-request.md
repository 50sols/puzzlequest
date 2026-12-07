# PuzzleQuest Backend 1.0.11 — trusted release request

Owner-reported problem: Visual Studio publish sometimes navigates to `bundled/design/art/buildings/stages/windmill_stage_1.png` instead of showing publication results.

Verified source acceptance on exact commit `c7502d07ededaf04a69e1db8fd0f8b2f9a51fa17`: GitHub Actions run 46299007472 succeeded, including Laravel tests and an ephemeral signature/manifest ZIP contract test. Fixes: correct quick-publish form fields, safe validation-error redirect to editor, and top-level bundled image navigation safety.

Request a one-time trusted Ed25519-signed v1.0.11 artifact from this marker commit. Target **v1.0.10 → v1.0.11** on `cpanel_fixed_subdomain_v1`, PHP 8.3+. Keep current production data, uploads, .env and DB immutable. Do not auto-install on production or close PR #1 / Issue #3. Require trusted signature, backup, staging upgrade, browser publish QA and owner approval before live rollout.
