# PuzzleQuest v1.0.29 — Offline World Downloads and Rewarded Hints

**Signed ZIP update from v1.0.28 to v1.0.29.** PHP 8.3+, cPanel fixed subdomain layout.

- Add an additive `offline_download_challenges` table. Existing player accounts, wallets, stages and uploads remain intact.
- Per-world one-time offline prefetch unlock requires exactly **35 distinct, server-verified AdMob rewarded views**. Each must be explicitly opted into and signed using Google SSV. A download attempt consumes the permit immediately; failed or interrupted attempts must collect 35 new verified views. Previous-generation late callbacks are never reused.
- Permit status and redemption are authenticated APIs. Offline content is verified with existing published SHA-256 asset hashes.
- Each separate signed hint ad credits exactly one hint to the player's wallet ledger; consuming a hint is a separate player choice. No client-side fabricated currency.
- No composer dependencies changed and no private server files included.

**Deployment order:** Verify live database/files backup, then install this signed update through Super Admin, run the additive migration and verify endpoints. Only then distribute PuzzleQuest Android v1.2.10+16. Check AdMob SSV configuration at `https://puzzlequest.50sols.com/api/v1/ads/ssv`.

**Recovery:** If migration or update fails, retain maintenance mode and use the verified backup/recovery process; do not assume database migrations can be reversed. Staging upgrade and actual Google SSV device acceptance are separate gates.
