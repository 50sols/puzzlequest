# PuzzleQuest Dashboard v1.0.9 — signed update release request

This record requests the one-time trusted Ed25519 update artifact from the existing approved GitHub Actions release workflow on the `fix/level-content-download-cpanel-20261126` branch.

- Upgrade contract: **Dashboard 1.0.8 → 1.0.9** only (cPanel fixed subdomain layout).
- Build source: the final HEAD of this release-marker commit; GitHub Actions validates the exact SHA before signing.
- Required release bundle: `PuzzleQuest-Update-v1.0.9.zip`, release notes, build info, and SHA256SUMS.
- Production application is **not** authorized by this marker. Stage and verify upgrade, database/asset preservation, and health checks through Admin → System Updates before live rollout.
- PR #1 stays Draft; Issue #3 stays open pending full UI/browser/device QA and cross-component acceptance.
- Do not use Setup ZIP on an installed dashboard or manually extract the Update ZIP onto production.
