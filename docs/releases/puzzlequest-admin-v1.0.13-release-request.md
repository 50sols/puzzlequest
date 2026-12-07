# PuzzleQuest Dashboard v1.0.13 — Owner requested release

Source branch: `fix/level-content-download-cpanel-20261126`.

Accepted source SHA: `e02ca7b147af5de2c7d0a756d858962e63d28519` with exact-head [GitHub Actions #46300601585](https://github.com/50sols/puzzlequest/actions/runs/46300601585) **SUCCESS** including Laravel suite, push test, real puzzle bulk-import publish feature test, and signed ZIP format validation.

Produce once with trusted Ed25519 key from the release-signing environment. Upgrade contract: **1.0.12 → 1.0.13** on `cpanel_fixed_subdomain_v1`; do not install directly on 1.0.11 or earlier. Includes owner-only single-user FCM test, expandable releases, and QA-attested atomic bulk-import publication.

Do not automatically install on production, publish untested game content, merge Draft PR #1, or close Issue #3. Still require trusted manifest/signature verification, backup, cPanel staging upgrade, live Push device test and owner visual QA before production certification.
