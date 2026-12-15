# PuzzleQuest Dashboard 1.0.37 — Stability and Performance V1

Supported installed version: **1.0.36 only**. The existing admin ZIP updater verifies the original trusted Ed25519 signature, file hashes, version and PHP >= 8.3. Never extract a Setup ZIP over an installed application. Earlier installations must follow the supported signed chain (1.0.34 -> 1.0.35 -> 1.0.36 -> 1.0.37).

- Live invitations have a single 60-second setup deadline; existing unstarted live lobbies are neutrally cancelled during upgrade.
- General challenges use a 48-hour accepted window and the existing leaderboard best verified normal-game score per stage; no additional wallet reward. Legacy stage-specific asynchronous matches retain their history.
- Server-pinned revision metadata for challenge attempts, deterministic tray seed, verified content loading and texture preparation.
- Read-only catalog visibility report for owner/content roles, optional owner player context and bounded revision checksum check.
- Client fixes to caching, placement queue, audio routing, activity ticker and offline recovery.
- Reduce existing-client mission query overhead with aggregate progress and batched claim lookup; short shared candidate cache for public activity with live privacy checks and no cached personal response.

- System Settings → Performance Center: sampled route timings, estimated traffic, queue backlog, runtime OPcache, manual Normal/High/Critical or opt-in Auto with sampled-load hysteresis and staged optional-read limits (observe by default). Sampled SQL count/time and slow-query counts, plus a dedicated Hosting Capacity page with recent active-player count, estimated RPM and operator-reported load-test baseline. Planning envelope uses 25% reserve, rejects failed/stale baselines and never invents untested capacity. Actual account CPU/RAM/EP limits must be measured through cPanel; no automatic load test is run.
- Reduce per-request settings reads and optional activity writes; do not change live match heartbeat or economic write budgets.

The migration is forward-only and changes challenge level/revision columns to nullable for general challenges. Back up the database and files before installing, retain APP_KEY and original trusted release key. Do not attempt automatic down migration. If the updater reports recovery_required, keep maintenance active and restore from a verified backup using the documented recovery procedure.

Production provider tests: Firebase opt-in delivery, TURN relay and actual Android audio/synchronization across two devices must be verified by the operator. No measured frame rate or network improvement is claimed without device evidence. Do not enable forced mobile update until the new build is actually available to users in Google Play and the dashboard is verified.

This package is a signed release candidate for operator validation, not a claim of live hosting/store certification.
