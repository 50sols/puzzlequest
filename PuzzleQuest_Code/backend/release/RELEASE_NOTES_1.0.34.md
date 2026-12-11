# PuzzleQuest Dashboard 1.0.34 — Numeric-only passwords

Upgrade **1.0.33 → 1.0.34**. Use the trusted signed ZIP via Admin → System Updates; do not use Setup ZIP to upgrade an existing site.

## Changes
- New and password-reset credentials accept **digits only**, with **six to sixty-four characters**, without mandatory uppercase/lowercase letters or symbols.
- Preserve a short local denylist of extremely common PINs like `123456`, `111111`, `000000`, `12345678`; these are still not accepted.
- Numeric-only credentials no longer depend on the external Pwned Passwords service; other passwords retain the breach check.
- Laravel hashes credentials; existing user passwords, verified mail OTP, current tokens, and login rate limiting remain intact.
- No database migration, Composer upgrade, frontend asset update, or reinstallation required. Android **1.2.18+26 remains compatible**; no new AAB is required for this backend-only change.

## Security and operations
Numerical-only passwords provide fewer possible combinations than comparably long mixed-character passwords. Encourage longer unique values, verify email ownership, and keep existing rate limits enabled. Backup files and database before any update. Never put a password or secrets in this release ZIP.

## Verification requirements
Production key-signed Update/Setup ZIP from the same SHA; Laravel suite including numeric-only registration/login; signed manifest SHA-256 verification; correct source-version guard. No claim of live cPanel deployment without testing the domain after upgrade.
