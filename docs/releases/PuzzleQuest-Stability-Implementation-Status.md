# Stability V1 implementation checkpoint

Source SHA: `92d39fb9f2f02613ca0f3a314d4f0103837b9337` before this documentation commit. Branch: `release/stability-performance-v1`. PR #43 stays draft.

Owner direction: complete source implementation first, then run final acceptance and packaging. Ordinary PR CI can run automatically on commits; no final validation/build was manually dispatched by this checkpoint. Do not represent earlier green runs as verification of these newer changes.

This is a **source review**, not a completion certificate. SOURCE means a concrete implementation exists but acceptance remains open; PARTIAL means code was improved but known work remains; DEVICE/INFRA/QA/RELEASE are not completed. All 62 original acceptance checkboxes remain open until evidence supports closure. The operator will validate actual cPanel and Play/device behavior; staged package verification is still required.

Counts: DEVICE 6; SOURCE 27; PARTIAL 18; INFRA 1; QA 6; RELEASE 4.

| Task | Source/acceptance status | Evidence or remaining action |
|---|---|---|
| A01 | DEVICE | Two-phone asymmetric-start reproduction; operator device trace required. |
| A02 | SOURCE | Explicit snapshot phase and existing state transitions; integrated validation pending. |
| A03 | SOURCE | 60s deadline from invitation, client timer, expiry checks and neutral terminal reason. |
| A04 | SOURCE | Pinned revision, verified PNG/SVG contours and predecoded textures before ready. |
| A05 | PARTIAL | Shared epoch and both ACKs; countdown confirmation refreshed; remaining late-response/lease edge cases need verification. |
| A06 | PARTIAL | Late/stale confirmation prevents client board release; distributed partition fairness and neutral prestart abort need further work. |
| A07 | PARTIAL | Pair locks, idempotent accept, transactional expiry; concurrent event/finish ordering still requires review. |
| A08 | PARTIAL | Countdown background handling and active disconnect grace; full resume/kill/token lifecycle matrix pending. |
| A09 | SOURCE | Heartbeat carries compact challenge snapshot; terminal navigation and server-owned results. |
| A10 | PARTIAL | Deadline indexes and bounded live/general reconciliation plus terminal signal removal; complete attempt cleanup audit pending. |
| A11 | SOURCE | Global dialog deadline, account-bound dedup and terminal feed filtering. |
| A12 | SOURCE | Friend-specific world then stage picker and confirmation. |
| A13 | SOURCE | General mode without stage, 48h best verified normal score per stage, persisted totals and no extra economy rewards. |
| B01 | DEVICE | Reproduce audio failures on actual Wi-Fi/mobile/NAT combinations. |
| B02 | INFRA | Actual TURN provisioning and relay validation depend on configured service; no credentials invented. |
| B03 | SOURCE | Generation restart, duplicate signal checks, buffered outgoing ICE and bounded retries. |
| B04 | PARTIAL | Speaker routing and permission consent; Bluetooth/headset route/audio focus validation pending. |
| B05 | SOURCE | Scoped sound suppression and restoration without changing settings. |
| B06 | PARTIAL | Mute state and bounded reconnect; detailed permission/relay error classification still incomplete. |
| B07 | DEVICE | Two-direction voice, mute, interruption, network changes and microphone release. |
| C01 | SOURCE | Server-selected immutable content revision used before manifest/piece loading. |
| C02 | SOURCE | Same revision and mandatory actual SVG cut outlines in live matches. |
| C03 | SOURCE | Bounded parallel content reads, digest cache, decode preparation and abandonment guards. |
| C04 | PARTIAL | One active drag, stable tray and existing canonical snap math; aspect/gesture edge cases need device QA. |
| C05 | SOURCE | Pinned board, isolated timer updates, stable piece keys and explicit texture disposal. |
| C06 | SOURCE | Live tools/navigation/banner suppression and existing compact HUD. |
| C07 | SOURCE | Branded progress, lobby countdown and bounded loading deadline. |
| C08 | SOURCE | Durable serialized journal and independent submission queue with immutable ACK snapshots. |
| C09 | SOURCE | Clock-only notifier, tray snapshot, rank map and prepared textures. |
| C10 | PARTIAL | Drag ownership, same geometry and haptics; smooth invalid-drop animation and fine device precision not yet fully verified. |
| C11 | PARTIAL | Redacted Dart timeline markers for drag, durable journal, snap and ACK; real measurements and complete stress matrix pending. |
| D01 | PARTIAL | Authenticated read single-flight, visible-route refresh guards; all timers not yet fully consolidated. |
| D02 | PARTIAL | Heartbeat snapshot, catalog comparison and throttled artwork warming; no complete conditional metadata protocol yet. |
| D03 | SOURCE | Whole-response timeout, 429 Retry-After, outage confirmation and auth distinction. |
| D04 | SOURCE | Last verified data, account-change guards, cache clearing and stale handling. |
| D05 | DEVICE | Measure request counts and PHP worker occupancy on representative hosting; rate limits preserved. |
| D06 | PARTIAL | Existing FCM and stale invitation handling; actual provider/device acceptance not verified. |
| D07 | SOURCE | Bulk catalog/progress/revision reads, indexes and bounded reconciliation; production EXPLAIN/load measurements pending. |
| D08 | SOURCE | Server-wide recent public activity, nonblank ticker and bounded stale display. |
| D09 | SOURCE | Unknown update policy allows local play, known mandatory gate retained, downloaded pack records and cache-only assets. |
| D10 | PARTIAL | Digest-addressed puzzle blobs, legacy preservation, shared artwork and verified category assets; complete asset inventory and all-path network trace remain. |
| D11 | SOURCE | Canonical world/level counts and recovery of unchanged catalog after offline projection. |
| E01 | QA | All-screen AR/EN route and modal acceptance not run. |
| E02 | PARTIAL | Stable tray and silent refresh; full route scroll/focus/selection audit remains. |
| E03 | PARTIAL | Board texture disposal, timers and voice cleanup; full memory/battery profiling remains. |
| E04 | PARTIAL | Mounted/owner checks and durable attempt journals; process-restart matrix pending. |
| E05 | SOURCE | Account-isolated cache, revocation handling and compatibility guards. |
| E06 | QA | Existing server-authoritative economy/SSV retained; full ads/reward regression not run. |
| E07 | PARTIAL | Read-only report filtering/pagination and optimized catalog; remaining existing admin screen performance audit. |
| E08 | SOURCE | Redacted slow API timing and request correlation; touch timeline events. |
| E09 | SOURCE | Removed stage challenge controls; original-logo action loader and real measurable progress where available. |
| E10 | SOURCE | Protected catalog comparison, stable digest, category/status/player filters and on-demand integrity verification. |
| F01 | DEVICE | Before/after benchmark samples on actual devices. |
| F02 | QA | Backend regression acceptance after source freeze, including MySQL concurrency. |
| F03 | QA | Flutter regression acceptance after source freeze. |
| F04 | DEVICE | Two-device cross-network live/audio matrix by operator. |
| F05 | QA | Full existing-screen regression and AR/EN acceptance. |
| F06 | QA | Final exact-head CI, security/native compatibility and release checks. |
| F07 | RELEASE | 13-file exact signed update manifest plus Setup packaging workflow; actual artifacts not built in this checkpoint. |
| F08 | RELEASE | Actual final ZIP clean install/upgrade/recovery with MySQL/cPanel; not yet executed. |
| F09 | RELEASE | Single draft PR; merge and build only after required gates. |
| F10 | RELEASE | Attach final CI, measured QA, signed artifacts and checksums when available. |

Release manifest reconciliation: 13 changed deployable backend files, 13 allowlisted, no omitted or unrelated payload entries, one forward-only migration. This is a source diff check, not ZIP generation/signature or installed-upgrade evidence.

No production deployment, merge, signed 1.0.37 Update/Setup ZIP or new AAB delivered in this checkpoint. Do not force an app update, change production data or close any acceptance item merely because a source change exists.

## Adaptive performance source batch — 2026-12-15

Parent `948ac057c9888f0900ca12e2c024385beaecf51d`. AP01/AP02/AP03/AP04/AP11 and D01/D02/D03/D10 source progress: visible screen background refresh 6s→60s; activity transport capped to one successful fetch per 60s per session independently of 6s animation; periodic player/catalog 60s/10min; status 12s→60s and presence 15s→30s with in-flight guard; selected visible unfinished world status only, no startup fan-out. Transport rejects responses from obsolete account generations, coalesces reads, backs off optional temporary failures and 429 without retrying writes. Added focused transport regression tests. No final acceptance or device/load evidence; 62 statuses unchanged; AP checklist remains open. Integer Retry-After supported; HTTP-date and complete centralized scheduling remain open. No backend payload change in this batch.

## Backend read-hotspot source batch

AP01/AP06/AP08 and D07: mission progress now uses aggregate SQL rather than loading historical attempts, with one scoped claim lookup for both cycles; authoritative claims still recompute from live DB state. Public marquee uses a 30-second shared candidate-ID cache, lock against concurrent refresh, current user privacy/name/status revalidation on every response, and direct-query fallback if the cache is unavailable. Existing API response fields preserved. Added backend contract tests and updated signed update allowlist to 14 deployable files; no migration added. Prior 13/13 figure is historical. No PHP tests, load benchmark, CI acceptance, ZIP build or deployment claimed at this checkpoint.

## Voice lifecycle source batch

B06/A08 partial progress: guard microphone and signaling work by join epoch, foreground and original account; compensate a join request that completes after app exit/background; release local audio on lost server consent, closed room or invalid account; distinguish permission, microphone, closed-room and signaling failures without exposing raw errors. Hidden/paused/detached states release audio. Actual permission/route/TURN/relay and two-device lifecycle tests remain open; B04/B06/A08 statuses unchanged. No native signing, platform audio settings or provider changes. No final test dispatch.

## Shared-hosting hot-path batch

AP08/AP12/AP13 source: batch startup settings in one DB read (no persistent secret caching); preserve token revocation and user eligibility checks; coalesce only optional read last-activity/ad-session bookkeeping to 15s, mutations retain original locked path. Add 1:10 sampled, nonblocking, 60-minute private file telemetry with route-template-only buckets, no raw URL/identity, bounded per-minute cardinality. Dashboard wiring follows; estimates are not CPU or exact request counts. Ad-session inactivity edge tolerance and DB concurrency require acceptance. No manual acceptance/build.

## Performance control source batch

AP05/AP09/AP13/AP14: owner-only Performance Center under System Settings; sampled route latency/estimated RPM/error/429, queue backlog and web-runtime OPcache check; no fabricated CPU/SQL/cache statistics. Audited fresh-password-gated normal/high/critical manual policy plus observe(default)/opt-in/all rollout; per-authenticated-player read-only limits after live auth, writes and match endpoints excluded. Status API advertises bounded cadence, Flutter applies it; transport supports HTTP-date Retry-After. Automatic hysteresis, public activity rate budget, full telemetry, load/device evidence and legacy compatibility acceptance remain open. No manual acceptance/build.

## Automatic CI regression corrections

Run 49488449538 reported 148 Flutter tests passed / 9 failed; Laravel failed its hard-coded 13-file manifest gate after expanding the payload. Source corrections: transport outage backoff only for background callers (429 and server Retry-After retained); await independent connectivity probe before reporting stale data; authenticated success restores online state; dispose/account guards. Updated two obsolete expectations to assert cross-stage digest reuse (2 identical assets, not 4 transfers) and branded linear progress indicator, preserving the actual input-blocking assertion. Updated CI independent exact allowlist to current payload, retains signature and every payload hash check, additional PHP lint. No test suppression or manual final dispatch. Latest head must be rechecked.

## Race/compatibility source batch

A06/A07/A10/D01/E05/AP03/AP14: serialize live heartbeat/terminal transitions, lock challenge before processing its attempt events, recheck friendship/open challenge limit inside serialized creation and enforce neutral prestart expiry even if an inconsistent legacy run exists. Explicit connectivity retry bypasses only local transport cooldown, not server Retry-After; screen clears query/offline task snapshots on account switch. Release workflow verifies expanded manifest exact equality rather than obsolete count. Actual MySQL contention/terminal snapshot and old-client compatibility still require acceptance.

## Optional-read scope regression coverage

Explicit foreground reads and /me recovery are excluded from the staged optional limiter for coordinated clients. Only tagged background GETs count; legacy enforcement remains owner opt-in (all). Added two-account/legacy/foreground/rate-limit/default-policy and explicit-reconnect tests. No final acceptance run dispatched. The existing global API limits still apply.

## Central foreground scheduler source batch

D01/AP04/AP10/AP11/AP12: single session scheduler for status, reconnect, presence, visible screen reads, marquee reads, active world tasks, invitation feed, update policy and pending reward reconciliation. Stops its clock in background; no replay of missed intervals; independent in-flight guards, dynamic intervals, remove owners on dispose/session switch. Cosmetic animation, match/voice/OTP deadline clocks remain separate. Idle offline-world server status no longer repeats after entry, swipe or reward action; global invite polling 3s→5s, push remains immediate, policy outage retries bounded 15–240s; known mandatory update still blocks. Added scheduler regressions. Exact-head previous CI 49491582975 green; new acceptance remains open.

## Optional transport and reward reconciliation source batch

AP02/AP03/AP04/AP12: cap optional in-flight reads at four, defer overflow (no queue burst), reject background reads while paused and obsolete responses on dispose/account generation. Foreground requests and mutations bypass optional concurrency budget. Extend backoff to optional invitation, reward-status and world-status routes; background profile refresh tagged. Pending SSV reconciliation stops re-reading already confirmed request IDs during the current account session, preserves persisted proof for explicit consumption, bounds memory and checks account/foreground before applying results. Added concurrency and pause regression. Active native transport cancellation and full provider/device acceptance remain open.

## Adaptive policy source batch

AP09/AP13: owner opt-in Auto mode evaluated by existing minute scheduler, independent of enforcement switch. Requires sustained sampled optional-route request rate AND latency for escalation, slower five-minute recovery, no escalation from low-confidence samples, stale observation fallback to Normal; manual override always wins. Presence intervals bounded to 30–60s to preserve existing 90s online threshold. Explicitly sample-based, not host CPU measurement. Added deterministic hysteresis/manual override regression; actual hosting calibration and scheduler/provider acceptance remain open. No new payload path.

## Ad policy and notification registration source batch

AP12/D06/E05: coalesce ad configuration reads and discard stale-account policy responses; retain immediate fail-closed behavior rather than lengthen monetization kill-switch staleness. Single-flight consent sync and push configuration per bearer; deduplicate same confirmed registration for 15 minutes, invalidate on consent disable/account or token change; guard delayed native callbacks and disposal. Added ad-policy account isolation test. Actual FCM/APNs/consent and SSV device acceptance remain open.

## Conditional catalog transport source batch

D02/AP07: opt-in stable player-bound catalog revision excludes volatile generated_at and includes signing configuration; unchanged response skips full envelope serialization/signing and client projection/disk/artwork work. Legacy clients still receive full original envelope. Publication, progress-dependent unlocks and signing changes invalidate the revision. Conditional comparison still builds authoritative catalog on server; not a row-level delta or DB-query elimination. In-memory validators reset on offline projection/account change; fresh process requests full catalog. Added cross-account, unchanged and publication regression. No new deployable path.

## Offline pack restore integrity source batch

D09/D10/E04: cold restore validates saved pack against actual cache-only master, manifest, pieces and masks, including SHA-256; corrupted/missing data cannot show a verified complete pack. In-memory validated revision stamp avoids repeatedly hashing whole packs during unchanged refreshes. Owner/restore epoch guards, unpublished world state cleanup and persisted entitlement marker preservation; no automatic redownload or new grant. Gameplay independently checks all asset digests as before. Added cold-restart/corruption/no-network/account isolation test. Full physical-device filesystem/performance and repair UX acceptance remain open.

## Catalog client verification and artwork query batch

Corrected intermediate source assembly for the catalog validator (literal regex and duplicate tail), checked unique class methods, added Flutter conditional/full/account-switch persistence regression. Shop artwork rows now fetched in one scoped batch, artwork prefetch checks original bearer/foreground and defers optional work. No new payload files. Latest exact-head CI still required.

## Terminal challenge integrity batch

A07/A10/B06: close unfinished linked attempts and runs under the challenge lock on terminal transitions, preserve completed results, freeze clocks, revoke voice consent and remove obsolete signals. Bounded scheduler repairs historical terminal rows; no wallet or journal deletion. Skip-ad completion explicitly refuses challenge attempts. Local voice failure releases microphone before compensating network leave; stale mute failures cannot affect newer tracks. Added assertions for expiry/forfeit cleanup. MySQL concurrency and device audio acceptance still pending; no new payload path.

## Hot-path projections and tray stability

AP08/C04/C10/D10/E02: weekly ranking selects only public identity/ranking columns, no attempt snapshots or private user fields; attempt view batches granted reward counts into one SQL group query, preserving time/bonus rules; challenge detail batches participant placed-state lookup. Stable GridView child-index mapping after piece removal and defensive render/size checks for drag anchors. Incomplete pack shows bilingual repair label and explains existing server permit requirements; no local entitlement bypass. Physical drag precision, memory profiling and repair acceptance remain open. No new deployable path.

## Versioned catalog delta source batch

AP07/D02: opt-in sync=2 uses a fixed 256-slot, 45-minute local file-cache inventory of level and section digests (max 512 levels), not full private data. Exact base revision and signer required; level upserts, tombstones and order plus changed metadata sections, signed canonical delta where configured. Full response on collision, expiry, larger delta or legacy request. Client verifies canonical SHA-256, validates base/order/sections and retries full on corrupt delta, persists reconstructed projection without claiming a full signature. Server still builds authoritative catalog each request; production bandwidth, cache behavior and device acceptance pending. Added backend and client regressions. No new payload path.

## Sampled SQL metrics and cache-owner hardening

AP08/AP13: sample before middleware execution, accumulate query count/time and >=100ms query count through one boot listener; no SQL strings, bindings, or user identifiers captured; old sample rows report unknown SQL values, excludes boot phase. Dashboard displays average count/time and slow query samples; CPU/cache-hit measurements still explicitly unavailable. Explicit owner equality added to delta cache base validation, beyond player-bound revision. Added aggregation regression. Previous exact head cc1210a passed both Laravel and Flutter; new exact-head CI pending.

## Hosting capacity planning (owner request)

Dedicated owner-only /admin/performance-center/capacity, recent distinct active authenticated players (5 min, not instantaneous), sampled RPM/errors/route p95, audited owner-reported real load baseline with CPU/RAM/EP account peak percentages, faults, duration and workload. Conservative 75% planning budgets only for passing >=15-minute baseline matching version and policy, seven-day validity. No automatic load generation, no extrapolated untested user count. Existing 23-path payload unchanged. Previous exact-head 4ad25c0 CI passed. Actual representative cPanel measurements remain operator-dependent; no production capacity certification.

## Actual ZIP MariaDB acceptance gate

Previous exact head 2709fd1 passed Laravel and Flutter run 49496607387. Added CI-only disposable MariaDB package acceptance job: hydrate exact base 1.0.36 and target source, use production vendor, build ephemeral signed update and complete setup, run HTTP browser installer probe/install/lock on separate databases, exercise existing installed updater on real ZIP, reject tampered payload, verify preserved environment/player/wallet/progress/encrypted settings/private upload and authenticated backup readability, verify post-upgrade API/admin. Trusted signing workflow now runs same test against the real signed deliverables before upload. No actual CI result claimed for this new gate yet. Full restoration, cPanel capacity, provider/device acceptance still separate. No backend payload change.

## Pending-reward, push and setup-abort source closure

AP12/D06/A06/A11: filter verified reward IDs before the 12-item rotating pending batch, keep failed balance refresh pending. Gate push callbacks by current consented bearer, dedupe message IDs, serialize disable/reconfigure; arena push uses priority read, stale-account dialog/navigation guards. Explicit setup_abort neutral within 5s of shared epoch only before caller places pieces and before either result, otherwise reject rather than convert into a win. Legacy forfeit remains unchanged. This improves bounded abort but cannot prove perfectly simultaneous devices or partition safety. Added neutral-abort regression; latest CI required. No new deployable paths.

## Isolated failure and recovery rehearsal

F08/AP16: extend package acceptance with a disposable 1.0.36 instance, block a file replacement after maintenance/backup, require recovery_required and maintenance with unchanged VERSION/.env. Decrypt authenticated backup, restore code/public files and database schema/data into a separate empty MariaDB and cPanel-layout tree, retain original APP_KEY and private upload, verify old version/player/wallet/progress/encrypted setting. CI-only script and credentials are test-only; no production recovery hook or payload path. Previous real ZIP acceptance job 152378366339 passed; new recovery gate needs exact-head verification.

## Protected signed operator candidate path

Owner requests a Dashboard update for real cPanel verification. Existing v1.0.37 workflow is not registered on default main yet; the remote GH CLI confirmed this. Explicit release-branch candidate commit starts the existing release workflow, with new exact-SHA convergence gate requiring Laravel, Flutter and real MariaDB package acceptance jobs all successful before protected release-signing environment. No change to environment restrictions, signing key, main-only final release semantics or production deployment. The signed candidate, if allowed and successful, is for operator testing; final production certification and merge remain subject to physical-device/hosting gates. No artifact claimed until actual upload succeeds.

## Production 1.0.38 follow-up

Production 1.0.37 installed successfully despite browser timeout; backup 750 MB, 15 GB history. 5 recently active players, sampled 312 RPM, missions/activity 198 RPM in 5-minute screenshot, p95 bucket 2500ms. Read-only sharded mission cache with claim path live and after-commit invalidation, longer public candidate TTL with privacy recheck, coalesced optional ad-session activity, sampled slow logging, app version and cache telemetry. Stream DB dumps, store already-compressed media, atomic encrypted backup publication, earlier backing_up state and bounded latest backup view. Existing 1.0.37 updater still synchronous for this upgrade; full resumable operation, consistent live snapshots/retention/incremental backup, cPanel account telemetry, device/host acceptance remain open. New 1.0.38 exact 1.0.37 base package gate and branch candidate Play AAB gating on exact CI; no production deployment or Play upload.

## 1.0.38 scheduler and download hot path

Existing download-status rows now read without player row lock; initial creation and consume remain serialized. Owner-authenticated queue requires confirmed fresh scheduler heartbeat; existing pq:tick runs a single verified update under flock, returns browser to read-only maintenance-safe status view, no automatic retry of interrupted apply; explicit browser fallback when cron unavailable. Reverify staged signature on apply, atomic encrypted backups, backup lock and durable private support attachments. CI adds isolated ephemeral-key queued successor rehearsal from fresh 1.0.38 (never published), covering new backup code. No production cron verification, incremental backups or phase-level crash resume claimed.

## Owner source-only hold and protected backup retention

Owner confirms Dashboard 1.0.38 deployed and explicitly forbids new AAB/Update delivery before all source work closes. Disable branch-triggered and branch manual signing jobs for both historical dashboard workflows and Play workflow; main conditions preserved, no version bump. Prior in-flight AAB cancellation requested and confirmed (49505596173, no artifacts). Added non-destructive backup inventory with total bytes/eligible counts; retain last seven and every release reference, 90-day minimum; no automatic minute-job deletion. Owner-only fresh-reauth explicit single-file pruning rechecks both operation locks, pending update/recovery, reference status and file metadata; partial files untouched. Regression covers retention plan. Incremental backup, resumable phases and remaining source gaps are still open; no production change or new artifact.

## Worker 2 — mobile source continuation (2026-12-15)

Source-only, single existing branch/PR #43. Starting checkpoint `f7f1e7328512504ed553a7c4cc874b5fbd2e2bdc`; concurrent worker changes preserved by fresh HEAD reads and non-forced expected-head ref updates. The owner now states installed Dashboard 1.0.37 and attempted 1.0.38 incomplete; prior checkpoint says 1.0.38 deployed. Do not infer or change production version; release remains frozen.

| IDs | Source changes | Commit |
|---|---|---|
| D09/E04/E05 | Account-scoped attempt pointers and operation keys; legacy online ownership check before adoption, offline restoration only for previously scoped ticket on transport outage; practice namespace, stale screen/account guards, rollback failed local journal reservation. Legacy unverified offline journals remain intact, require online verification; no local reward authority. | `43bdcae` |
| A05/A08/AP04/AP10 | Re-enter active server-confirmed epoch only with previously entered epoch or server placement and fresh playing attempt clock; bounded reload separate from original deadline; Friends Arena moved to session scheduler with optional reads. | `aae86f0` |
| C04/C10/E02 | Invalid-drop return animation, 190ms approved duration, reduced-motion bypass, drag ownership and overlay cleanup; original geometry unchanged. | `607652b` |
| AP02/AP03/AP04 | Native abortable GETs cancel optional-only work on suspend, all stale reads on account switch/dispose; foreground waiter promotes shared flight, no mutation cancellation/retry. | `e0d1cf4` |
| B04/B06 | Existing flutter_webrtc 1.7.0 communication audio configuration, Bluetooth-preferred routing, clear Android communication device, stop/release tracks on stale permission result, bounded failed-reconnect exit. No TURN provisioning or device claim. | `6cb9b94` |
| C11/E03/E08/AP15 | Local redacted frame/request counts, timings, bytes and process RSS when available, emitted every foreground minute via existing scheduler. No actual battery/CPU measurement or measured improvement asserted. | `9050666` |
| E01/E03/AP04/AP12 | Remaining identified untranslated account/support/privacy controls and OTP text; move cosmetic and OTP UI ticks to foreground scheduler; visible/account guards for pending bonus reconciliation. | `44c759a` |
| D09/D10/AP11 | Bounded streamed asset transfer, no redirects, SHA-256 unchanged, partial-file cleanup, stop long Retry-After retries, owner-generation checks after each awaited download, no false 100% before inventory commit. | `b81bf8f` |

Seven focused regression tests added across these commits (attempt isolation, reconnect isolation, epoch resume policy, optional cancellation, local diagnostics, Retry-After, transfer account switch). They are not reported passed. Earlier exact-head automatic CI runs were superseded/cancelled during concurrent integration, including 49514484992 (Laravel succeeded, Flutter and MariaDB jobs cancelled). Final exact-head CI, actual two-device fairness and clock skew, permission/Bluetooth/headset/focus/relay, restart/partition matrix, invalid-drop touch/geometry at 16/36/64/100, all-screen AR/EN visual acceptance, offline legacy ownership migration/repair and process-kill matrix, low-end device frame/memory/battery and representative network/host workload evidence remain open. Active re-entry still requires published revision availability from existing backend contract; marker write interruption can fail closed. No production release artifact, version increment, manual workflow dispatch, merge or deployment. All acceptance checkboxes remain open; partial source checkpoint, not full programming/acceptance certificate.
