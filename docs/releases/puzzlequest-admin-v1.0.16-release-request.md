# PuzzleQuest Backend v1.0.16 — signed update release request

**Owner-reported issue:** cPanel Bulk Import preview succeeded for `desert_ruins` 10-level ZIP but a whole-world POST returned `Failed to fetch` before confirmation. Cause not confirmed without production webserver logs; synchronous repeated ZIP uploads and single-request pixel validation were identified as avoidable timeout risks.

**Implemented:** authenticated single-upload private ZIP staging, per-world lease, one-level-per-request cooperative importer, server checkpoint progress, session resume without re-upload after disconnect, SHA-256 and identity pinning, owner QA approval and fresh admin reauth, atomic final public activation, immutable old revisions, and stage-by-stage retry-safety. Existing world position reconciliation remains intact. No Composer or schema changes, no production secrets in package.

**Accepted exact source:** `5a328a005933b9a56052e98737b7ddeec65111fd`, signed admin validation [GitHub Actions run 46351147726](https://github.com/50sols/puzzlequest/actions/runs/46351147726) **SUCCESS** (Laravel tests, JavaScript syntax and ZIP contract). Signed build and verify on this release-marker commit.

**Upgrade contract:** `1.0.15 → 1.0.16` only, cpanel_fixed_subdomain_v1, PHP 8.3+. Do not auto-deploy to production or assert cPanel live QA; require trusted Ed25519 signature, verified backup, staging upgrade, and 10-stage Desert Ruins import test before production approval. PR #1 and Issue #3 remain open pending acceptance.
