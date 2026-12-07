# PuzzleQuest Backend/Dashboard v1.0.14 — Existing World Bulk ZIP Updates

**Required installed version:** 1.0.13 (exact upgrade: 1.0.13 → 1.0.14). cPanel fixed-subdomain deployment, PHP 8.3+.

## Changes
- Bulk Import now recognizes an existing world by the immutable `world.id` **and** matching position. Rejects any position collision with another world, and rejects mismatched level IDs, display codes, positions, ownership or previous-level chains.
- Preview tells the administrator whether this is a new world or an update, and counts matched and new stages. Existing-world updates require owner role, fresh password reauthentication, exact checksum, and a separate explicit consent checkbox.
- Existing stages get new, immutable puzzle content revisions. Missing stages are added; stages absent from ZIP remain unchanged. Exact duplicates are reused only after validating their hashes. Published revisions and play attempts are never overwritten.
- World cover/background and level thumbnails are updated using Studio's draft/publish revision history. Conflicting pending artwork edits block instead of being silently overwritten.
- Draft-only import does not switch the live revision; owner QA-attested one-click import+publish activates new stage revisions after checksum and pixel/geometry validation, preserving all previous revisions.
- No database migrations, Composer dependency changes, account, coin or player-progress mutation. Application-level DB transaction and cleanup of files allocated to failed requests.

**Verification:** CI runs Laravel tests, including existing-world draft→publish, immutable revision retention and duplicate import; ZIP contract, SHA256 and Ed25519 signature. Staging upgrade, real-device gameplay/Push and owner acceptance remain mandatory for production rollout. Do not install directly over anything earlier than 1.0.13.
