# PuzzleQuest Dashboard 1.0.18 — trusted signed admin update request

**Owner requested latest APK and Dashboard** on 2026-11-30. Source HEAD before signing marker: `3942cb12de5a8f7d54c218eafe40568d2c3305ba`.

**Evidence:** [Backend/Laravel CI run 46365394075](https://github.com/50sols/puzzlequest/actions/runs/46365394075) SUCCESS, [Flutter QA + Original Firebase diagnostic APK run 46365394077](https://github.com/50sols/puzzlequest/actions/runs/46365394077) SUCCESS on exactly the same source SHA. Branch: `fix/level-content-download-cpanel-20261126`. Sign the marker commit with the persistent trusted Ed25519 key; the workflow must revalidate exact marker HEAD before creating a deployable ZIP.

**Strict upgrade contract:** 1.0.17 → 1.0.18 only; deployment `cpanel_fixed_subdomain_v1`, PHP 8.3+. Includes Push test diagnostic receipts and Android high-priority channel changes already present in tested code; no migrations or Composer changes. Do not include server secrets or modify live data.

**Owner acceptance remains open:** real cPanel staging ZIP upgrade with verified backup/recovery, test push on original publisher-signed app/device, player content and wallet preservation, and release QA. Neither successful GitHub build nor one-time signed artifact proves production deployment. Do not auto-deploy or close pending Draft PR/Issue.
