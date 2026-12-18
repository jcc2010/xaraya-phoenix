# A second step at sign-in: design

**Issue:** #2. **Status:** approved by the owner, 18 Dec 2026 ("Yes, build that"): one-time codes first, both
packages, required only by a setting.

## Recommendation

Build the **one-time code** (an authenticator app) with **recovery codes** now. Leave passkeys for later.

| | One-time code | Passkey |
|---|---|---|
| Stops a leaked password | Yes | Yes |
| Stops a fake sign-in page | No | Yes |
| New packages | 2 small ones, plus one they need | `web-auth/webauthn-lib` and its 14 or so direct dependencies |
| JavaScript | None | Required; the sign-in pages have none today |
| Works on every device | Yes | Needs HTTPS and a fixed domain |

The tables and pages below leave room for a passkey as a second kind of step.

## Packages (approved)

- `robthree/twofactorauth` 3.0: makes and checks the codes. MIT, no dependencies, released January 2026. It reports
  which 30-second step matched, which is needed to refuse a code used twice.
- `chillerlan/php-qrcode` 6.0: draws the QR code on our server, so the secret goes to nobody else. MIT or Apache,
  released March 2026; brings `chillerlan/php-settings-container`. Without it, people type a 32-letter key.

## How it works

1. **Turn on:** a new page, `/account/security`, asks for the password again, shows the QR code and key, and turns
   the step on only after a correct code. It then shows 10 recovery codes once and ends the account's other sessions.
2. **Sign in:** after a correct password, an account with the step on goes to `/login/code`. It is not signed in yet:
   the session only remembers who passed the password step, for 5 minutes. An account without it signs in as today.
3. **Turn off, or make new recovery codes:** needs the password and a current code or recovery code.

Bearer tokens (API, Micropub) are unchanged. A password reset by email does not turn the step off.

## Recovery

- **Lost device:** type a recovery code in place of the app's code. Each works once; only its hash is stored. The
  account page says how many are left.
- **Lost device and codes, administrators included:** `bin/xar user:second-step <handle> --off` on the server. It
  also ends the account's sessions. Whoever can run it can already change passwords, so it opens no new way in.
- No "email me a code" way round: it would make the mailbox a single point of failure again.

## Limits on guesses

Counted per account, whatever the address, and shared by app codes and recovery codes: 5 wrong in 15 minutes, and 20
wrong in 24 hours. Only someone with the right password can reach this page, so a stranger can't lock an account.
Reaching a limit emails the account's owner, because it means someone else may know the password. A code is accepted
for 30 seconds either side of now, and only once.

At 20 guesses a day, the chance of hitting a code is about 1 in 17,000 per day.

## Required or optional

Optional by default. `AUTH_SECOND_STEP=admins` requires it for Administrators: one without it is sent to set it up
straight after the password and can do nothing else first. Turn it on after setting up your own, so an upgrade never
locks anyone out.

## Data and rollback

Two new tables, `second_steps` (user, kind, secret, last step used, dates) and `recovery_codes` (user, hash, used
date). Existing tables do not change, so `migrate:rollback` removes the feature and sign-in returns to password only.

The app secret is stored unencrypted: the server must read it and Phoenix has no encryption key. A key file would sit
beside the SQLite database, so it would protect little. A stolen database therefore exposes these secrets.
