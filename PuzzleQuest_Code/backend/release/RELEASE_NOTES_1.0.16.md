# PuzzleQuest Backend/Dashboard v1.0.16 — Reliable cPanel Bulk Import

**Install:** Supported upgrade from **1.0.15 to 1.0.16 only**, cpanel_fixed_subdomain_v1, PHP 8.3+.

- Corrects owner-reported **Failed to fetch** during a 10-level Desert Ruins import. The earlier synchronous code uploaded the full 80MB ZIP twice and validated all puzzle pixel geometry and image processing inside one HTTP request, vulnerable to proxy/PHP timeouts on shared hosting.
- A single preview upload now safely extracts the full ZIP once into **private local storage**, validates identity and SHA, pins the exact admin account and returns a short-lived job ID. Preview data is never made public.
- Owner-approved Import or Import+Publish starts a single-server-world lease. Each bounded, CSRF-protected HTTP request imports the world image or exactly one stage, persisting step/percent and revision identifiers. The same ZIP is **not uploaded again** during stage import. The server allows resuming interrupted requests from the last saved step without a user terminal.
- Stage work remains draft-only; the **final database transaction** publishes all selected stage puzzle revisions, stage images, world cover/background and world visibility together after QA and recent owner reauthentication.
- Updates to existing world ID with different ZIP position continue to respect server order, immutable revisions and previous player attempts.
- HTTP stage rate limiting, job ownership checks, per-world mutex, private storage, upload SHA-256, ZIP Slip protections and file cleanup on failures remain in place.
- Admin UI displays progress/resume button and actionable network errors.
- No data-destructive migrations, Composer updates or overwrite of published player data.

**Required acceptance:** Laravel feature tests for resumable stage execution and preserving existing worlds; JS syntax; verified release signature and SHA-256; cPanel staging upgrade with backup and real-device gameplay check. A green CI build alone does not establish production readiness.
