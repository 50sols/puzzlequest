# Banner reliability and release handoff — 2026-12-02

## Scope
- The Flutter footer reads live backend config at GET /api/v1/ads/config.
- Explicit disable / emergency stop / child-policy block are different from a failed request.
- Server errors, malformed payloads, or missing sign-off use unavailable (fail-closed); retry delay: 15 → 30 → 60 → 120 → 300 seconds.
- Banner failures are logged with UTC timestamp, attempt count, AdMob error code and domain, without tokens/PII. Rotation after nine minutes retains the previous ad until the replacement loads. Stale callbacks are invalidated on resize, disable or dispose.
- Only authenticated mobile sessions can show banners; this is not proof of an adult audience.

## Activation gates
- Default is DISABLED. Backend requires legal_approved, owner-only policy_approved, no child_directed flag, no emergency_stop, and two real banner unit IDs.
- No automatic enabling of paid inventory or weakening of 13+ acknowledgement.
- Owner must approve audience, consent and AdMob policies before enabling. child_directed suppresses banners rather than assuming age-safe targeting.
- Deploy a signed, backed-up backend Update ZIP before the new app. A legacy server returns 404, which suppresses banner loading and retries safely.
- On-device QA: 20+ minutes on a static screen; network disconnected/reconnected; AdMob no-fill; emergency disable; verify replacement and disposal.
- AdMob fill is never guaranteed by code review or a successful build.

## Tests and release
- Flutter test/banner_config_test.dart mocks server failure, explicit stops, retry backoff and stale callbacks. Native SDK QA remains pending.
- PHP tests/Feature/BannerConfigTest.php tests public config, no-cache, legal gates and owner RBAC.
- Existing .github/workflows/puzzlequest-play-aab.yml builds a signed AAB from exact SHA using publisher-managed secrets. Keep secrets out of Git.
- VersionCode must be unused in Play Console; don't mark ready until exact-head tests, signed artifact, mobile QA and backend rollout.
- No migrations; settings.banner_ads is backward compatible JSON. Roll back with emergency_stop=1 or enabled=0 and retain previous signed build and backup.
