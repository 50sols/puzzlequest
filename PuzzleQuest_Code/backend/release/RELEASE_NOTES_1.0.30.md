# PuzzleQuest v1.0.30 — AdMob SSV Callback URL Verification

**Signed in-place ZIP update from v1.0.29 to v1.0.30** for PHP 8.3+ and the existing fixed-subdomain cPanel deployment.

## Fix
- A bare HTTPS GET from AdMob console **Verify URL** now returns HTTP 200 with `verification_only=true` and `accepted=false`, without awarding anything.
- A legitimately **ECDSA-signed** Google AdMob verification callback that contains normal signed ad metadata but **no `user_id` or `custom_data`** also returns HTTP 200 with `reward_granted=false`. AdMob's console test permits both optional user fields to be blank.
- Live rewarded hints, coins, preview and 35-view offline challenges continue to require the Google signature, an existing request, a valid user binding, correct ad unit, timing and idempotent transaction. Unauthenticated synthetic callbacks with parameters still return 400; partial binding, forged signatures and unknown reward IDs are rejected.
- No new Composer dependencies, no schema migrations, no .env changes and no mobile AAB change.

## Deployment
1. Back up files and database using Super Admin → Settings → System → System Updates.
2. Verify the installed server version is exactly `1.0.29`, then upload `PuzzleQuest-Update-v1.0.30.zip` through the signed System Updates wizard. Do not extract the ZIP over the site or use the Setup ZIP on an installed server.
3. Confirm `GET https://puzzlequest.50sols.com/api/v1/status` reports `1.0.30`. Verify that the exact empty-query callback URL returns HTTP 200 and `verification_only=true`.
4. Return to AdMob's rewarded unit `ca-app-pub-3218037275900725/2722383051`: paste `https://puzzlequest.50sols.com/api/v1/ads/ssv` with both test fields blank, click **Verify URL**, **Use verified URL**, and **Save**. An HTTP 200 from a manual empty GET is **not** proof that the Google-signed console probe worked.
5. Test one genuine rewarded view on an authorized Android device. Confirm server-authoritative SSV grants and badge/coins/offline progress. Validate no duplicate grants and no unsigned credits.

## Recovery
No database migration is involved. Retain the verified pre-update backup and use the admin recovery controls if the new payload cannot be safely applied. Do not assume the production upgrade or AdMob console verification succeeded merely because CI was green.
