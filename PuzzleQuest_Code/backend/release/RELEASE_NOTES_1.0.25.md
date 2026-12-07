# PuzzleQuest Dashboard v1.0.25 — Arabic Banner Policy Repair

**Only supported update:** v1.0.24 to v1.0.25, cPanel fixed-subdomain layout, PHP 8.3+.

- Fix literal `????` UI text in Admin → Advertising & Verification → Banner Policy with readable Arabic labels, choices, and operating instructions.
- Populate safe first-use dropdown defaults and display persisted Enabled, Emergency Stop, Policy Approved, and Child Directed values after saves/reloads.
- Remove misleading duplicate Banner Unit ID inputs from secondary policy form. The upper AdMob form is canonical for Android/iOS units.
- Preserve legacy settings metadata when the policy is saved. Any edit resets `production_live=false` pending renewed owner approval.
- Maintain owner-only role, reauthentication, audit, child-directed protections, UMP/privacy review and real AdMob SSV gates.
- Four-file signed source payload, no DB migrations, Composer/Flutter changes, re-seeding or user data deletion.
- Apply via Admin → System Updates: Verify trusted Ed25519, check SHA-256, take verified backup, Install, then check `/health` returns 1.0.25 and Arabic UI is readable.
- Paid ads require explicit manual Production go-live after all policy, privacy and AdMob checks. No claim of live cPanel acceptance or AdMob ad serving from CI alone.
