# PuzzleQuest ? 7 December 2026 convergence

## Scope
- Preserve all newer PuzzleQuest stage/world/village gameplay, content editor, cPanel layout and protected published revisions.
- Merge publisher signing/UMP/privacy policy, Android banner retry/fail-closed controls, server-authorized interstitials, verified rewarded SSV and app-ads.txt.
- The live Play version is 1.2.3 (9); new source uses 1.2.4+10. Source merge does not automatically update Google Play.
- Live backend is 1.0.23; signed v1.0.24 ZIP must upgrade only 1.0.23, preserving DB, settings, storage, secrets and installed app.
- Unified ads/config serves old banner fields and modern production_live/units; no paid ads before owner confirmation, legal policy, real units, UMP and SSV checks.
- The new PR CI verifies source/ephemeral ZIP signatures. Trusted Setup/Update ZIPs and a Play-signed AAB require the final Git SHA, signing secrets and acceptance tests. Do not confuse CI success with production deployment.
- Before branch deletion, verify main contains every branch tip or equivalent later work. Never delete main, unmerged work, release artifacts or production data.
