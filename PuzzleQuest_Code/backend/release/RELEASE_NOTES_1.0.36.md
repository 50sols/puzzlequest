# PuzzleQuest Dashboard v1.0.36

Upgrade only from v1.0.35. For installations still on v1.0.34, install the signed v1.0.35 update first. Back up and verify recovery before installing. Do not overwrite .env or player storage.

- Two-party ready barrier and shared server-authoritative start time for live matches.
- Targeted opt-in Firebase challenge invitations and acceptance notifications; requires working Firebase server credentials and permitted devices.
- Private participant-only WebRTC audio signaling, opt-in microphone, mute state, and optional encrypted TURN configuration under World Categories. A working TURN relay is required for reliable connections on restrictive networks. No audio recordings are stored by this server.
- Existing accepted live challenges without the new synchronization protocol are cancelled without a winner on migration. Completed matches, wallets and existing player data are preserved.
- New mobile clients require this backend for live matches. Deploy the backend before publishing the updated mobile build.

Migration is forward-only. Use a verified backup for recovery; do not assume a database down migration is safe. CI and package verification are not substitutes for a cPanel staging upgrade or physical-device FCM/audio tests.
