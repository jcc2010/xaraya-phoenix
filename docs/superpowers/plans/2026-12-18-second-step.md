# A second step at sign-in: plan

Spec: `docs/superpowers/specs/2026-12-18-second-step-design.md` (approved). Issue #2. Builds on `origin/next`.
Everything is test-first; each task's tests are seen failing before its code is written.

## Decisions the spec left to the plan

- **Pending sign-in.** After a right password for an account with the step on, the session is regenerated and keeps
  `_second_step = {user, mark, at, next}`; `Session::userId()` stays null, so nothing treats it as signed in. `mark`
  is the sha256 of the current password hash: a password change in those 5 minutes ends the pending sign-in.
- **Guess limits.** `Throttle::hit()` first, then compare, as the login does. Two counters per account, 900 s / 5 and
  86400 s / 20. While the short one is locked, the long one is not counted (no code was checked). A right code takes
  its own hit back (`Throttle::undo()`, new) and does not clear the counters, so a good sign-in by the owner does not
  hand an attacker fresh guesses. The mail goes out on the wrong code that reaches a limit, so once per window.
- **Replay.** `UPDATE second_steps SET last_step = ? WHERE ... AND last_step < ?` must change one row. A recovery code
  is spent the same way (`used_at IS NULL`). The code that turns the step on counts as used.
- **Recovery codes.** 12 characters of Crockford base32 (60 bits), shown as `xxxx-xxxx-xxxx`. Case, spaces and dashes
  are ignored, and o/i/l read as 0/1/1. Stored as sha256: the codes are random, so a slow hash adds nothing.
- **Setup secret** waits in the session (15 minutes) until a code proves the app has it.
- **Administrators** (`AUTH_SECOND_STEP=admins`): anyone whose roles include Administrators, directly or through a
  parent role. Without the step they get a pending session marked `setup` and the setup page, never a signed-in
  session. `Authenticate` signs out a session of such a user that predates the setting. Turning the step off is
  refused for them. Any other value than `admins`, `optional` or empty is an error, not "optional".
- **Before `migrate` has run** (or after a rollback) the tables are missing: the step counts as off for everyone, the
  setting is ignored and the account page answers 404, so deploying the code first never breaks sign-in.

## Task 1: storage and rules

- Create `src/Kernel/migrations/2026_12_18_000001_create_second_steps.php`: `second_steps` (`user_id` ulid, `kind`
  string 16, `secret` string 64, `last_step` int default 0, `created_at`, primary `user_id, kind`, foreign key to
  users) and `recovery_codes` (`user_id`, `code_hash` string 64, `used_at` nullable, primary `user_id, code_hash`,
  foreign key to users). `down()` drops both.
- Create `src/Kernel/Auth/SecondStep/QrSvg.php` (the library's `IQRCodeProvider`, drawn by chillerlan as SVG),
  `src/Kernel/Auth/SecondStep/CodeCheck.php` (enum `Right`, `Wrong`, `Locked`) and
  `src/Kernel/Auth/SecondStep/SecondStep.php`: `ready()`, `isOn(User)`, `mustSetUp(User)`, `isRequired(User)`,
  `newSecret()`, `qr(User, secret)`, `turnOn(User, secret, code, now): ?list<string>`, `check(User, code, now):
  CodeCheck`, `retryAfter(User, now)`, `newRecoveryCodes(User)`, `codesLeft(User)`, `turnOff(User)`.
- Modify `src/Kernel/Auth/Throttle.php` (`undo()`), `src/Kernel/Auth/Grants.php` (`inherits(roles, ancestor)`),
  `src/Kernel/Auth/UserRepository.php` (`passwordMark(User)`), `src/Kernel/App.php` (register `SecondStep`),
  `config/app.php` and `.env.example` (`auth.second_step`), `composer.json`, `composer.lock`.
- Tests: create `tests/Kernel/Auth/SecondStepTest.php`; modify `tests/Kernel/Auth/ThrottleTest.php`,
  `tests/Kernel/Auth/GrantsTest.php`. RFC 6238 vector; ±30 s and not ±60 s; each code once; recovery codes once, only
  hashes stored; both limits, shared between kinds, and that a right code while locked is refused; one mail per limit.

## Task 2: signing in

- Modify `src/Kernel/Auth/Http/LoginController.php`: after the password, step on → pending + 303 `/login/code`;
  must set up → pending `setup` + 303 `/account/security/setup`; else as today. `recordLogin` only when signed in.
- Create `src/Kernel/Auth/SecondStep/PendingLogin.php` (reads and writes the session entry) and
  `src/Kernel/Auth/Http/SecondStepController.php` (GET/POST `/login/code`).
- Modify `src/Kernel/Auth/Http/AuthRoutes.php`, `src/Kernel/Http/Middleware/Authenticate.php`.
- Create `themes/phoenix/templates/auth/code.{php,twig}`.
- Tests: create `tests/Kernel/Auth/SecondStepLoginTest.php`: not signed in between the steps; wrong, replayed and
  expired; password change in between; `next` kept and safe; a bare visit goes to `/login`; new session id.

## Task 3: the account page

- Create `src/Kernel/Auth/Http/AccountSecurityController.php`, routes: GET `/account/security`; POST
  `/account/security/begin` (password) → GET/POST `/account/security/setup` (QR, key, code) → the recovery codes,
  shown in that response only; POST `/account/security/off` and `/account/security/codes` (password and a code).
  Password checks are limited to 5 wrong in 15 minutes per account. Setup and code pages are `no-store`.
- Create `themes/phoenix/templates/auth/{security,security-setup,security-codes}.{php,twig}`; modify
  `themes/phoenix/assets/phoenix.css`, `src/Kernel/Blocks/LoginBlock.php` (a link to the page).
- Tests: create `tests/Kernel/Auth/AccountSecurityTest.php`, including PHP/Twig parity, other sessions ended, forced
  setup for administrators and for a role below Administrators; modify `tests/Kernel/Auth/BlocksAndHelpersTest.php`.

## Task 4: the way back in

- Create `src/Kernel/Cli/Commands/UserSecondStepCommand.php`: `user:second-step <handle> [--off]`; `--off` removes the
  step and its codes, clears the limits and ends the sessions, in one transaction. Modify `src/Kernel/Cli/Application.php`.
- Tests: modify `tests/Kernel/Auth/UserCommandsTest.php`.

## Task 5: docs

- Modify `README.md` (Users, roles and sign-in), `docs/install.md`, `docs/upgrade.md`, `CHANGELOG.md` (Unreleased).

## Checks

`composer test && composer stan && composer cs`; code review (high), security review; a browser check at desktop and
phone widths with made-up accounts in a scratch database, PHP and Twig.

## Impact and rollback

Nobody's sign-in changes until they turn the step on or the setting is made. `bin/xar migrate` adds two empty tables.
`bin/xar migrate:rollback` drops them, and every account signs in with its password only.
