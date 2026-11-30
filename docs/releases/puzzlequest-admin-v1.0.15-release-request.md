# PuzzleQuest Backend / Dashboard 1.0.15 — Owner-requested trusted release

Purpose: process existing-world ZIPs such as `desert_ruins` with differing world position, without changing server world ordering or player progress. Original outer ZIP stays unchanged; stage display_code and nested level.json are reconciled in isolated staging, then rigorously validated before content import. Owner-approved ZIP update may replace an unpublished art draft while preserving all live history.

**Exact accepted source SHA:** `3e2c45f7350386ddd82800804fc8c7d3b3767bc6`; exact-head Laravel tests including ZIP position mismatch and draft→publish passed in [GitHub Actions run #46305547987](https://github.com/50sols/puzzlequest/actions/runs/46305547987). Security/ZIP checks passed, no migrations or Composer change.

Produce a **one-time trusted Ed25519-signed** `PuzzleQuest-Update-v1.0.15.zip` for **1.0.14 → 1.0.15 only** on `cpanel_fixed_subdomain_v1`, PHP 8.3+. Do not deploy to production or import world data automatically. Require backup, staging upgrade, signature verification, and real-device QA. Keep Draft PR #1 and Issue #3 open until separate acceptance.
