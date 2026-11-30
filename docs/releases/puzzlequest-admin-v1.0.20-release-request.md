# PuzzleQuest 1.0.20 — exact-head signed release request

Source branch: `fix/level-content-download-cpanel-20261126`; baseline tested head `a97a4a6123589301182b7810ccc1f3c625984b04`.

Release only from THIS release-marker commit after exact-head Laravel package verification. Outputs:
- `PuzzleQuest-Update-v1.0.20.zip`: 1.0.19 → 1.0.20 only, trusted Ed25519 signature, verified SHA-256 / manifest.
- `PuzzleQuest-Setup-v1.0.20.zip`: full production vendor, bundled art and /install wizard for new cPanel installation only.
- Matching Flutter QA and original Firebase diagnostic APKs from same commit after Flutter analysis/tests and Android builds pass.

No production deployment, DB reset, merge or issue closure allowed without staging and real-device acceptance. Previous v1.0.19 release remains immutable.
