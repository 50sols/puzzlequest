# PuzzleQuest Backend v1.0.12 — Free Choice of Published Worlds

**Supported upgrade:** v1.0.11 → v1.0.12 only (cPanel fixed subdomain; PHP 8.3+).

## قرار المالك — كل عالم مستقل

- Players may **select and start any world** as soon as that world is published and contains a published, validated, active puzzle revision. No world's unlock depends on completion of an earlier world, regardless of its display order.
- Previous-world checks are removed from Laravel `Game::unlocked`; server API catalogue and attempt creation use the same world-independent access rule.
- Levels within one world can still unlock sequentially by **one confirmed star** on their preceding level in that **same world**. A stale cross-world pointer on a world-first level does not block access; broken/missing prerequisites and cross-world pointers on later stages fail closed.
- A published metadata-only world can be opened for preview, but no puzzle starts until the level has an immutable published revision.
- Flutter world cards no longer mention “Complete all levels in the previous world” or show a lock on independently published worlds; a non-published world remains locked.
- Fresh Setup ZIP seeding resets `previous_level_id` at every world boundary; the Admin Update ZIP never ships seeders or edits existing stage/player rows. Product rules document the owner override.

## Compatibility and delivery

No database migrations or Composer/asset format change. No player progress, wallet, rewards, uploads or existing signed revisions are reset. The updater preserves `.env`, storage and uploads. All changes must be delivered by the trusted Ed25519-signed Admin ZIP generated from the CI-tested commit; ephemeral CI key is not deployable.

Verify on cPanel **staging**, including a new user with zero completions starting World 2 and World 3 immediately, while same-world Stage 2 remains locked until Stage 1 is completed. Keep Draft PR #1 and Issue #3 open until exact-head CI, security, device owner QA and staged upgrade are verified.
