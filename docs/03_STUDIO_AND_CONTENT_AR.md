# 03 — Python Studio + level ZIP + direct server management

## Windows Studio
Path: \`PuzzleQuest_Code/PuzzleQuest_Studio/\`. Run on developer machine with \`launch_windows.bat\` (after Python+venv dependencies). GUI combines local puzzle builder, Quality Gate and Remote Online Manager. Python only sends HTTPS requests; **Laravel selects storage locations**.

## Make a new level
1. Choose approved artwork (PNG/JPG/WebP), validate license/ownership and crop to square.
2. Choose \`world_id\` from server (for Green Valley **\`green_valley\`**), \`level_id\` unique lowercase/underscore (e.g. \`level_006_green_valley\`), \`display_code\` (e.g. \`1-6\`), integer \`position\` and AR/EN title.
3. Choose 16,36,64,100 pieces, time and two star thresholds; new UUID for every content revision.
4. Generate 960×960 master PNG, interlocking PNG pieces, safe SVG masks, exact grid anchors and reciprocal edges.
5. Run **local Quality Gate** for missing pieces, masks, duplicate textures, core coverage, geometry, identifiers, SHA-256 and safe ZIP paths. Fail closed.
6. Import package to server; Laravel runs **its own** authoritative \`Content::validate\` (not just client QA); store Revision \`ready\`.
7. Preview on actual Flutter devices (16/36/64/100, RTL and scaling), explicit Device QA, then Publish immutable revision. Never overwrite already published assets.

### ZIP structure (canonical)
\`\`\`text
PuzzleQuest-Level.zip
  level.json            # required server metadata
  manifest.json         # schema_version 1.0.0
  master.png            # PNG 960x960
  36_pieces/piece_000.png ... piece_035.png
  36_masks_svg/piece_000.svg ... piece_035.svg
\`\`\`
Folder prefix is \`16_\`, \`36_\`, \`64_\`, or \`100_\` based on \`piece_count\`, not a hardcoded \`36_\`.

### Minimum level.json (server expects nine required fields)
\`\`\`json
{
  "level_id":"level_006_green_valley",
  "world_id":"green_valley",
  "display_code":"1-6",
  "position":6,
  "title":{"ar":"الوادي الأخضر — المستوى السادس","en":"Green Valley — Level Six"},
  "piece_count":100,
  "level_time_limit_seconds":1800,
  "three_star_seconds":900,
  "two_star_seconds":1440,
  "previous_level_id":"level_005_autumn_tree"
}
\`\`\`
No assumption that example values are correct for an arbitrary new level. World must exist in DB.

### Manifest invariants
\`schema_version:"1.0.0"\`, \`level_id\` equals metadata, \`difficulty_piece_count\` equals metadata/count pieces, \`grid.rows\` and \`grid.columns\` square root of count, \`board_size_px:[960,960]\`, \`master_image_path:"master.png"\`, \`snap_threshold_board_px>0\` and <= half cell, \`padding_px\` integer, \`cell_size_px\` (960/grid), \`piece_ordering:"row_major"\`. Each piece has \`id:piece_000\`, \`index\`, \`row\`, \`column\`, PNG \`image_path\`, SVG \`mask_path\`, \`target_rect_px:[col*cell-padding,row*cell-padding,cell+2*padding,cell+2*padding]\`, \`snap_anchor_px:[col*cell,row*cell]\` and \`edges:{top,right,bottom,left}\` with 0 outer edges, reciprocal ±1 internal edges. Backend validator is source-of-truth.

## Online Manager
- One-time pairing via Laravel owner page \`/admin/studio\`; Studio token has 7-day lifetime, revocable, **never** saved with project settings.
- API \`/api/studio/v1\`, requests with \`Authorization: Bearer <token>\`; endpoints and permissions: \`PuzzleQuest_Code/docs/REMOTE_API_CONTRACT.md\`.
- CRUD: \`worlds\`, \`levels\`, \`revisions\`; Draft documents \`collection\`, \`level_group\`, \`world_art\`, \`village_scene\`, \`village_item\`, \`event\`, \`mission\`, \`achievement\`, \`banner\`, \`story\`; Upload image media; publish/retire/history/restore to draft.
- Village editor: background image UUID, objects with x/y 0..1, scale 0.1..4, z -100..100, building_id and stage 0..4; **publishing art is not upgrading player's building**.
- Events and missions as CMS **definitions** do not automatically activate economic rewards or gameplay logic.


## Dashboard: upload/publish a specific level revision

The browser editor at `/admin/visual-studio#levels` uses the world dropdown populated from worlds **with levels**, then the selected level and its immutable revisions. A separate count filter shows 16/36/64/100-piece revisions. Importing a ZIP **does not publish automatically**.

1. Pick a ZIP. `content_probe` reads only canonical `level.json`/`manifest.json` ZIP metadata with a bounded payload and returns the authoritative existing world/level ID and `piece_count` (16/36/64/100); the client selects that world and level, and fills the count dropdown. This probe never creates a revision.
2. `content_upload` requires the displayed world/level and selected count to match the ZIP metadata, then calls the existing `Content::import` + full `Content::validate` geometry/asset/SafeZip security gates. Conflicts are **rejected**, not silently associated with whichever stage was open.
3. A successful upload redirects to `?tab=levels&world=...&level=...&revision=...#levels`, with the exact **new ready revision** selected and the master/pieces preview visible. Existing published content is not changed.
4. Select the ready revision and use **اعتماد ونشر الإصدار المحدد** on the same panel. This requires explicit real-device QA confirmation, an authenticated owner/content session and a fresh admin password confirmation (under ten minutes). Backend checks the requested revision belongs to that level and the selected piece count matches stored metadata, then invokes immutable `Content::publish`. The state/active revision update is transaction-wrapped.
5. This flow uses existing database tables, HTTP routes, and existing browser asset paths. No migration. Deployment must include matching controller, Blade view, CSS, JS, and an authorized signed update ZIP for the *actual installed version*; a code commit by itself is **not** an installed cPanel update.

### Safety/QA regression coverage

Laravel `VisualStudioTest` covers 16/36/64/100 ZIP metadata detection, reject wrong level and count without import, reject malformed ZIP, publish QA+reauth gating and redirect back to the exact revision. Browser JS syntax and real upload/preview/publish on cPanel staging must also be checked before calling the feature production-verified.

## Failure handling
- A Python upload timeout does NOT establish that server import failed; query Revisions first before retrying (immutable content might exist).
- Generic 'Invalid level identity' check: existing \`world_id\` and AR/EN title, uniqueness, correct display code and level ID.
- Wrong public path fixed in Laravel via \`bootstrap/app.php\` binding, not by changing Python output path.
- If the player can see completion but cannot replay, compare authenticated \`/catalog\` + \`/attempts\` and Flutter tap conditions; never wipe progress to mask a UI bug.

## Testing contract
Python generation tests, Laravel real \`Content::validate\` with GD, ZIP slip/bomb/symlink rejection, upload API auth/rate limit, publish QA flag, client content SHA, 960×960 full piece placement, device replay. Incomplete integration must be reported as such.


## Dynamic mobile worlds and restoration scenes — dashboard-owned publication

**Owner rule (2026-11-29):** A published new world must not require rebuilding or resubmitting an APK merely to change its background, village image or restoration landmarks. The world identifier, presentation assets and restoration zones are published data in the Laravel catalog; the client code must be generic.

Dashboard workflow for every new world:

1. **العوالم:** create an immutable `world_id` (e.g. `aurora_realm`), localized AR/EN names, position and the first stage metadata. Upload **world cover** and **world background** to the managed media library, save draft, QA approve and launch the world. This publishes a `world_art` snapshot with `world_id`, `cover_asset_id` and `background_asset_id`.
2. **القرى والمباني / المعاينة والنشر:** create a `village_scene` for **that same `world_id`**. The recommended main scene uses `mode: restoration_map`, `locked_asset_id`, `restored_asset_id` (same natural size), and each zone's `id`, `level_id`, `polygon`. Save draft, validate and separately publish after QA. An additional generic village scene can have `background_asset_id` and positioned `objects`; multiple scenes per world are supported.
3. **المراحل:** import and approve puzzle ZIP revisions for the world, using exact `world_id` and real level IDs. Zone `level_id` must belong to the same world. Completing a puzzle does not by itself restore a landmark: `ready` becomes `restored` only through the protected restoration action.

**Mobile contract (already supported by the server catalog):**

- `GET /api/v1/catalog` includes worlds, published stages, `studio_content` published documents and `studio_assets` with SHA-256 pinned same-origin URLs. Draft media and unpublished world scenes never appear in the public catalog.
- Opening **العوالم** and returning to **قريتي** refreshes the catalog online. Newly published worlds appear in the existing app; selecting a world persists `selected_world` locally.
- **قريتي** renders only `village_scene.world_id == selected_world`; for several scenes, the published `restoration_map` is the default unless the player selected another scene. Progress and restored zone IDs are scoped to the selected world/scene, not global.
- If no scene has been published for that world, show that world's published `world_art.background_asset_id` or `cover_asset_id` with a clear **map not yet published** notice. Never substitute Green Valley's scene, its restoration regions or a different world's artwork.
- All published image updates use their own `sha256` cache keys and HTTPS URLs. Cached art is a display-only offline fallback; no local unlock, coins, stars or restoration can be authorized by the cache.
- Unknown future `world_id` values have a neutral local placeholder only if remote imagery is unavailable. Never require a hard-coded bundled world image or new Flutter switch case for each future world.

**Release distinction:** An already-installed legacy APK that lacks this generic world-aware client needs **one tested APK update** to adopt the dynamic contract. **After that**, adding or updating approved world artwork and restoration scenes is a dashboard/backend content operation and does **not** need another APK, provided there are no new native features, schemas or incompatible API changes. A Laravel admin deployment is required only when its own software changes, not when an operator publishes valid art.

**Validation required before production acceptance:** Flutter analyzer/tests + device check for world switching, fresh catalog updates, no cross-world restoration, offline cached-art behavior, AR/EN, real stage→ready→restored flow, world with no published scene, multiple villages, and an entirely **new** world uploaded and published from the browser without building a second APK. Respect PR #1 / Issue #3 Draft gates.


## ChatGPT-guided bulk import — world and all levels
The protected dashboard route /admin/visual-studio/bulk provides a downloadable ChatGPT question prompt and schema-versioned JSON template. Package a single ZIP with world.json, images/ (world cover/background and one image per level), and puzzles/ (already generated canonical PuzzleQuest Studio ZIP(s) for each 16/36/64/100-piece difficulty). All stage IDs/codes/localized titles and previous_level_id must match each nested level.json.

Verify & Preview never changes DB or public assets: SafeZip checks traversal, duplicate names, decompression limits and symlinks; verifies image decoding, SHA-256 if pinned, nested ZIP identity and image/file inventory. Import requires exactly the previewed SHA-256, matching world ID and draft-only acknowledgement; only a new world and its consecutive 1–40 levels are accepted. Import validates every nested package via Content::validate before saving the artwork (canonical PNG) and ready immutable content revisions; DB changes and tracked new files are cleaned up on error. World/levels/studio documents remain drafts and ready revisions never become playable by importing. Use existing manual QA/reauth/publish gates per stage and world after visual verification.

This requires no database schema changes or production terminal commands. A large single ZIP may require cPanel PHP upload_max_filesize/post_max_size configuration. Do not claim staging upgrade, on-device QA or trusted release without evidence.


## World access owner override — 2026-11-29
Published worlds are **independent** in Flutter and Laravel. A player can browse any published world and start its first ready/published stage without completing any previous world; sorting (`worlds.position`) is visual only. Within a world, later stages retain their existing one-star predecessor requirement. Unpublished worlds and stages without an active published revision remain unplayable. Old cross-world stage pointers on position-1 levels cannot become an unlock gate. No automatic publishing or data reset; test both `/api/v1/catalog` and `/api/v1/attempts` and device-level stage navigation on a new account.
