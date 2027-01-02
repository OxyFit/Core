# Installation and Authentication Report

**Date:** 2027-01-02
**Release:** Core 2.4.0
**Scope:** the setup wizard, built-in account provisioning, password policy, and the sign-in and user lifecycle.
**Environment:** local development only. Sign-in checks ran against a copy of the workspace database (`/tmp/oxy_live/run.sqlite`) on a local PHP server.

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## Summary

| ID | Issue | Status |
|---|---|---|
| AUTH-01 | Setup wizard asked for a platform ROOT password and refused development values | FIXED AND VERIFIED |
| AUTH-02 | Installer stored the database administrator account | FIXED AND VERIFIED (new MySQL/MariaDB installs) |
| AUTH-03 | Clean reset accepted weak supplied passwords | FIXED AND VERIFIED |
| AUTH-04 | Early sign-in submission reported "Your session expired" | FIXED AND VERIFIED |
| AUTH-05 | Parallel sign-ins failed with "database is locked" (SQLite) | FIXED AND VERIFIED |
| AUTH-06 | Sign-in and user lifecycle on the existing database | FIXED AND VERIFIED (existing controls confirmed) |
| AUTH-07 | Setup repair paths save the typed database credentials | IDENTIFIED — NOT FIXED |

## AUTH-01 — The setup wizard asked for a platform ROOT password
- **Status:** FIXED AND VERIFIED
- **Problem:**
  - The Administrator step asked the person installing a tenant to create the platform ROOT password.
  - If a known development password was entered, setup stopped with "development password cannot be used".
  - Either way, a tenant installer should never choose, or learn, the platform owner's credential.
- **Root cause:** the wizard collected `root_password` and checked it against the development-password list. Provisioning ROOT and installing a tenant were one step.
- **Affected files:** `setup.php`, `tests/test_setup_wizard_e2e.php`, `tests/setup_wizard_browser.mjs`, `tests/run_tests.php`
- **Fix:**
  - The ROOT password fields, their validation and the related JavaScript were removed.
  - ROOT is provisioned from the protected `OXYFIT_ROOT_PASSWORD` environment value when that value is set and is not a known development value. Otherwise a random one-time password is generated (`oxyfitGenerateInitialPassword()`).
  - In both cases ROOT must change its password at first sign-in (`requireRootChange`).
  - A generated password is delivered only through the one-time, session-backed credentials download and is masked on the completion page.
  - The wizard now collects only the tenant administrator (`admin`). The installer either sets that password, validated against the full policy (length, character classes, not a known or development password), or chooses a generated one-time password.
  - A `root_password` field posted by an old form is ignored.
  - Password validation was not weakened, and no universal password was introduced.
  - Recovery: `php scripts/provision_accounts.php --force` with `OXYFIT_ROOT_PASSWORD` set.
- **DB impact:** none on existing databases. On new installations the `root` row is created with `mustChangePassword = 1`.
- **Test:**
  - `tests/test_setup_wizard_e2e.php`: 33/0. It checks that:
    - the wizard has no `root_password` field and explains how ROOT is provisioned;
    - rejected submissions create no database, config or lock file;
    - installation no longer fails on a ROOT development password;
    - passwords are never echoed back into the page;
    - the success page and backup download do not reveal the installer-chosen administrator password;
    - ROOT receives a generated one-time password, delivered only in the one-time download;
    - a wrong password is refused at sign-in;
    - a repeated install submission changes nothing.
  - `tests/setup_wizard_browser.mjs`: 23/0 in Chromium. It checks that no ROOT field is shown and runs the full wizard to sign-in.
  - Release pins in `tests/run_tests.php`.
- **Actual result:** all passed.
- **Remaining limitation:** when the environment value is not set, the operator must keep the credentials download safe until ROOT signs in.

## AUTH-02 — The installer stored the database administrator account
- **Status:** FIXED AND VERIFIED for new MySQL/MariaDB installations.
- **Problem:** everyday requests ran with the database administrator's privileges.
- **Root cause:** `setup.php` wrote the typed account to `config/database.php` unchanged.
- **Affected files:** `setup.php`, new `includes/db_accounts.php`
- **Fix:**
  - When the typed account can create users, the installer creates a dedicated `oxyfit_app_…` account with privileges on the OxyFit database only, verifies it, and stores it instead of the administrator login.
  - Otherwise, for example a cPanel user that is already restricted, the typed account is kept.
  - Full details are in `docs/DATABASE_PRESERVATION_REPORT.md`, DBP-04.
- **DB impact:** one new database account on new installations.
- **Test:**
  - `tests/test_db_accounts.php`: MySQL 8 11/11, MariaDB 10.6 11/11.
  - `tests/test_setup_mysql_account.php`: MySQL 8 9/9, MariaDB 10.6 9/9.
  - On SQLite, `test_db_accounts.php` reports one check and skips the server checks.
- **Actual result:** all passed.
- **Remaining limitation:** existing installations must switch accounts manually (see the 2.4.0 upgrade notes).

## AUTH-03 — Clean reset accepted weak supplied passwords
- **Status:** FIXED AND VERIFIED
- **Problem:** the deployment clean-reset action accepted any supplied ROOT or administrator password of 8 or more characters.
- **Root cause:** `includes/deployment.php` checked only the length and never called the password policy.
- **Affected files:** `includes/deployment.php`, `setup.php`, `tests/test_deployment_engine.php`
- **Fix:** supplied passwords go through `validatePasswordPolicy()`. A blank password still means "generate a one-time password".
- **DB impact:** none.
- **Test:** `tests/test_deployment_engine.php` refuses a weak reset password. The suite's own reset passwords were changed to meet the policy.
- **Actual result:** 249/0.
- **Remaining limitation:** none.

## AUTH-04 — Early sign-in submission reported "Your session expired"
- **Status:** FIXED AND VERIFIED
- **Problem:** pressing Enter straight after the browser autofilled the login form showed "Your session expired. Please sign in again."
- **Root cause:** the login form token is fetched asynchronously. `performLogin()` submitted an empty token, the server correctly refused it, and the client mapped the refusal to the session-expired message.
- **Affected files:** `app.js`, `tests/browser_smoke.mjs`
- **Fix:**
  - When the token is still empty, `performLogin()` waits for `refreshLoginFormToken()` and then submits.
  - If no token can be obtained, it shows "Sign-in could not be prepared. Check your connection and try again."
  - The server-side token check is unchanged.
- **DB impact:** none.
- **Test:** `tests/browser_smoke.mjs` clears the token field before submitting and expects the home page.
- **Actual result:** passed (browser smoke 49/0).
- **Remaining limitation:** none.

## AUTH-05 — Parallel sign-ins failed with "database is locked"
- **Status:** FIXED AND VERIFIED
- **Problem:** on SQLite, sign-ins returned HTTP 500 when several happened at once (80 of 80 in a stress run).
- **Root cause:** an unfinished single-row `SELECT` kept the connection's snapshot of the write-ahead log open. The next write then failed at once, because SQLite does not wait on a stale snapshot.
- **Affected files:** `includes/db.php`, `includes/migrations.php`
- **Fix:** single-row statements release their cursor after the row is read, and request-time migrations run in only one worker. Details are in `docs/PERFORMANCE_REPORT.md`, PERF-03 and PERF-04.
- **DB impact:** none.
- **Test:** `tests/test_sqlite_concurrency.php`: 11/0. A stress run of parallel sign-ins against a copy of the live database.
- **Actual result:** 200 of 200 parallel sign-ins succeeded.
- **Remaining limitation:** see PERF-03.

## AUTH-06 — Sign-in and user lifecycle on the existing database
- **Status:** FIXED AND VERIFIED (existing controls, confirmed on the real data)
- **Problem:** confirm that the existing `root` and `admin` accounts and the full user lifecycle work on the preserved database.
- **Root cause:** not a defect; this is verification.
- **Affected files:** none
- **Fix:** none needed. Passwords were set on a copy with `scripts/provision_accounts.php --force`. The live file was not touched.
- **DB impact:** none on the live database.
- **Test:** a probe script against a local server on the copy. It makes 24 checks and prints status codes only, never passwords or tokens.
- **Actual result:** 24/24 passed:
  - A wrong password is refused with 401.
  - `admin` and `root` sign in.
  - A weak password is refused when creating a user.
  - The administrator creates a front-desk user, who is listed and can sign in.
  - The front-desk user gets a server-side 403 when creating users.
  - The tenant administrator gets a 403 on the ROOT-only delete.
  - A role change, a password reset and disabling each sign the user out.
  - After a reset, the old password fails, and the new one works but forces a change.
  - A user's own password change works.
  - A disabled user cannot sign in; after reactivation they can.
  - The password-reset request gives the same answer for known and unknown accounts.
  - ROOT permanently deletes the user.
  - Logout invalidates the token.
  - Password hashes are Argon2id, and sign-in takes about 130 ms.
- **Remaining limitation:**
  - MFA enrolment and the email reset link were not exercised end to end here, because no SMTP credentials are configured. Both are covered by `tests/test_mfa_enforcement.php`, `tests/test_hardening_regressions.php` and `tests/test_security_audit.php`.
  - The probe script is not in the repository.

## AUTH-07 — Setup repair paths save the typed database credentials
- **Status:** IDENTIFIED — NOT FIXED
- **Problem:** the "repair database connection" paths in `setup.php` write whatever account is typed, which may be the database administrator.
- **Root cause:** least-privilege provisioning was added to the installation path only.
- **Affected files:** `setup.php`
- **Fix:** none yet. Repair is an operator action on an existing installation, and creating accounts there needs an owner decision.
- **DB impact:** none.
- **Test:** none.
- **Actual result:** not applicable.
- **Remaining limitation:** operators should type the restricted application account when repairing.
