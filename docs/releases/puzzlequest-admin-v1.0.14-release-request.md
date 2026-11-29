# PuzzleQuest Backend v1.0.14 — owner-authorized release request

Feature: existing world ZIP bulk import/update and owner QA-attested atomic publication, without overwriting previously published content or player progress.

Exact accepted source SHA: `df0892dc5ccddc48d5e38e70f8de81fe856f4e66`; full Laravel tests, safe importer integration test (existing world draft→publish, old revision retained) and unsigned ZIP contract test **SUCCESS** on [GitHub Actions #46304024681](https://github.com/50sols/puzzlequest/actions/runs/46304024681).

Request **one-time trusted Ed25519 signed** `PuzzleQuest-Update-v1.0.14.zip`, upgrade contract **1.0.13 → 1.0.14** on `cpanel_fixed_subdomain_v1`. Preserve server .env, user uploads, database, old world art and active player attempts. Do not deploy automatically, publish world data on production, merge Draft PR #1 or close Issue #3. Staging upgrade, backup/recovery and real-device QA are separate gates.
