# PuzzleQuest Backend v1.0.10 — Owner-requested signed release

Owner explicitly authorized issuance of the one-time signed Dashboard/Backend update artifact in ChatGPT on 2026-11-29.

- Source branch: `fix/level-content-download-cpanel-20261126`; use only this commit's exact HEAD after this release request is committed.
- Expected artifact: `PuzzleQuest-Update-v1.0.10.zip`, signed with trusted `release-signing` Ed25519 key; `SHA256SUMS.txt`, release notes and build information.
- Supported upgrade: **v1.0.9 → v1.0.10** on `cpanel_fixed_subdomain_v1` with PHP 8.3+.
- Targeted fix: separate administrator Bulk Import preview and import throttling; surface 429 Retry-After without unsafe retries.
- Do **not** auto-install on production, overwrite .env/uploads/live content, mark production rollout verified, merge Draft PR #1, or close Issue #3.
- Required acceptance: GitHub Actions must pass validation and publish at exact release SHA; verify the signed package contents. A cPanel staging upgrade, backup/recovery, smoke test and owner/device acceptance remain distinct deployment gates.
