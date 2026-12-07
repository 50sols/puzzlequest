# PuzzleQuest — Production ads go-live (1.2.2+8)

Android publisher App ID: `ca-app-pub-3218037275900725~5247785686`.
Ad Unit IDs are separate private-to-operator values (`ca-app-pub-.../...`), not the App ID.
The signed Play build uses `ADS_TEST_MODE=false`, `ADMOB_CONFIGURED=true`, targetSdk 36, original package and publisher upload key.

## Activation is a separate, owner-controlled server operation
1. Update Laravel from the same reviewed change through the supported signed ZIP pipeline. Do not copy individual PHP files into production manually.
2. Dashboard → Module 9 (AdMob). Save actual Android banner/interstitial/rewarded unit IDs from the same publisher account. Any save deliberately disables paid serving until reapproved.
3. Configure AdMob Privacy & messaging UMP for relevant regions, app privacy policies, age 13+ audience and Google Play Data Safety disclosures. The client checks UMP before it can load any paid ad and fails closed if consent is unavailable. The Privacy & Security screen offers the privacy-options form when UMP requires it.
4. Set the Rewarded unit reward item to `puzzle_reward`, amount `1`, and configure its AdMob server-side verification callback `https://puzzlequest.50sols.com/api/v1/ads/ssv`. Verify a signed SSV callback, receipt, replay rejection and wallet idempotency on staging before activating.
5. Reauthenticate as Owner in Dashboard → Module 9; choose Enable, confirm tested SSV and reviewed privacy requirements. The server validates each enabled Android format has a non-demo Ad Unit ID under publisher 3218037275900725.
6. Test a real device through Play Internal Testing: UMP first-run consent, authenticated guest, banner on supported pages only, interstitial between eligible finished levels with frequency caps, voluntary rewarded ad and server-side wallet grant; also test decline/no-connection/error paths.
7. If verification fails, select Disable at any time. It does not require a client update.
   
## Evidence limits
GitHub CI can prove source analysis, tests, compile flags, upload-key signature and artifact hashes. It cannot prove an external AdMob account has served a live paid impression or that a remote cPanel deployment includes the new backend version. Treat monetization as NOT VERIFIED until tests above are recorded. Never click live production ads for QA; use AdMob test devices/internal testing.

## Build provenance
One-off explicit owner's push gate builds version 1.2.2 / code 8 from a commit with subject prefix `ci(play): owner-authorized live AAB`. After its acceptance, revert the temporary push trigger and return to manual dispatch only.
