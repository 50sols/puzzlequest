# Meta App Events — PuzzleQuest Android

The official Meta Android App Events SDK `com.facebook.android:facebook-core:19.0.1` is now compiled into the Android game.

**App install** and **app launch** are auto-reported by the Meta SDK only if this exact app's Meta App ID and Meta Client Token are configured in the build. A custom `pq_level_completed` event is reported only after an online puzzle attempt is confirmed by the server. Its parameters are `world_id`, `level_code`, `stars`; no user/account/wallet identifiers are sent.

## Publisher configuration
1. In Meta Developers register the PuzzleQuest Android app with package `com.puzzlequest50sols.com`, link its Play Store listing and the advertising account.
2. Get its **Meta App ID** and separate **Client Token** (NOT the App Secret or system user access token).
3. Add two GitHub Actions secrets under **Environment: play-production** with exact names `META_APP_ID` and `META_CLIENT_TOKEN`.
4. Build via the checked `puzzlequest-play-aab.yml` workflow. Both valid values are required for SDK auto-initialization. If neither exists, the SDK is bundled but all Meta collection remains **off**. One missing/invalid input fails the build.
5. Verify first app launch/install and `pq_level_completed` in Meta Events Manager **Test Events** using a real device. Play attribution also requires app/account pairing and can be delayed. A successful Android build **does not** prove Meta attribution.
6. Review privacy disclosures, consent and Play Data safety. `AdvertiserIDCollectionEnabled` is disabled by default and can only be enabled after a separate legal/policy review.

This SDK integration is **not Meta Audience Network mediation**. Existing AdMob reward SSV is unchanged and is the only authority for rewards.
