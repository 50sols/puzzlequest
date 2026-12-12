# PuzzleQuest — Friends Beta Testing (ad-free QA study)

## Policy / scope
A small opt-in group of registered, non-guest players may test real puzzle
gameplay in exchange for an external, discretionary thank-you for genuine
usability testing and feedback. **Never condition compensation on watching,
clicking, opening, or counting AdMob ads.** Do not add an "1,000 ad views"
milestone to this QA program, even if the terms are exchanged privately.

Google policy references:
- https://support.google.com/admob/answer/2753860
- https://support.google.com/admob/answer/7313578
- https://support.google.com/admob/answer/3342054

This program tracks neither AdMob views nor payout balances. No cryptocurrency,
gift cards, or cash can be redeemed from the Tester Chest or wallet.

## Owner enrollment
1. Deploy the Laravel migration **before** shipping the matching Flutter client.
2. Open `/admin/testers` as Owner; reauthenticate in the admin dashboard.
3. Add a registered player by email **after they consent to QA tracking**.
4. The player restarts their app. The server blocks all paid ad requests and
   interstitial authorization for testers; `/api/v1/ads/config` returns all ad
   formats disabled for their bearer token. Updated Flutter also blocks banners,
   test units and rewarded inventory while in tester mode.
5. Verify on the actual device that no ad loads before starting the study.
   If a legacy client does not respect server ad config, use an updated QA
   build with advertising disabled. Do not use these testers to drive AdMob
   revenue or traffic.
6. Owners may disable participants from the same admin page. Re-enrollment
   does not reset their existing calendar window.

## Mechanics
- Start date is UTC on owner enrollment, for **4 consecutive 7-day weeks**.
- Each day requires 900 seconds of online, unpaused, active gameplay.
- Flutter sends a heartbeat every 20 seconds **only** on the gameplay screen,
  foreground, for an authenticated enrolled tester.
- The server only counts the elapsed time **between** heartbeats, capped
  at 30 seconds; the first heartbeat and gaps greater than 45 seconds count 0.
  An in-progress online attempt must not be timed out. Time is server-clocked
  and capped at 900 seconds per UTC day.
- At the end of a complete week (7 days), the tester must submit 20–2000
  characters of genuine issue/suggestion feedback, then may open **one**
  Tester Chest per week. Chest codes are random, unique and idempotent.
- Chest code and UI are verifiable in the Owner panel. A screenshot is a
  convenience only; verify its code and account server-side before sending
  any independent thank-you.
- The separate private QA agreement may set a $1 weekly / $4 monthly maximum
  for honest participation and useful feedback **only**. Payment is never
  calculated from ad views, clicks, banners, impressions or ad interactions.

## API
- `GET /api/v1/testing/status` (private player, no-store)
- `POST /api/v1/testing/heartbeat` (private player, rate limited, NOT an economic mutation)
- `POST /api/v1/testing/feedback` (player + Idempotency-Key)
- `POST /api/v1/testing/chest/claim` (player + Idempotency-Key)
- `GET /admin/testers` (Owner only)
- `POST /admin/testers/enroll` / `stop` (Owner, recent reauth, CSRF)

## Release gates
- Run `php artisan test --filter=TesterProgramTest`, whole Laravel suite,
  Flutter analyze/tests, and real-device ad suppression checks.
- Test sessions lasting 15 minutes and crossing UTC midnight. Verify the
  one-code-per-week invariant, account isolation, suspended account rules and
  no paid ads served after enrollment.
- This is source-only until CI, signed update packaging, migration delivery,
  staging/device QA, and production deployment are independently confirmed.
