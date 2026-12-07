# PuzzleQuest Dashboard v1.0.23 — cPanel Styling and app-ads.txt

**Update path:** installed **v1.0.22** → **v1.0.23** only. Layout: `cpanel_fixed_subdomain_v1`, PHP 8.3 or newer.

## What's changed
- Restores the admin dashboard styling on LiteSpeed/cPanel without depending on the blocked `/admin.css` static response (observed HTTP 403 on the live domain).
- Embeds the existing canonical dark-theme CSS from a private Laravel resource into the Dashboard, Login, Studio Pairing, Visual Studio and Bulk Import pages. Does not replace the branding or rearrange dashboard elements.
- Adds public `GET /app-ads.txt` (plain-text response) with the real Google seller declaration derived from the production app's configured AdMob publisher ID.
- Owner can maintain additional provider-approved seller declarations from **Admin → Advertising and Verification (Module 9)**; CSRF, owner authorization, fresh password reauthentication, server-side validation and audit logging apply.
- Adds automated tests for the new route, roles, publisher metadata and styling regression.

## Safe upgrade
- **No database migrations, schema changes, Composer dependency changes, data reseeding or Flutter APK changes.** Payload is limited to 10 Laravel source files.
- Installed `.env`, `APP_KEY`, passwords, uploads, public content files, user database and live settings are not included in the ZIP and must remain unchanged.
- Before applying: verify SHA-256 and trusted Ed25519 signature, take a verifiable encrypted backup and confirm recovery instructions. The update must run through **Admin → System Updates → Upload ZIP → Verify → Backup → Install**, not manually extracted over cPanel.
- The ZIP is explicitly locked to `from_version=1.0.22` and contains the exact release Git SHA and hashes for each file.
- After installation, verify Dashboard routes, `/health`, and `https://puzzlequest.50sols.com/app-ads.txt` returns HTTP 200 with Content-Type `text/plain`. Check Google Play Developer website domain aligns with where AdMob crawls app-ads.txt.

## Verification boundary
Code/ZIP test or CI success does not establish success on the live cPanel site. A staging upgrade/recovery rehearsal and production smoke tests remain separate acceptance requirements.
