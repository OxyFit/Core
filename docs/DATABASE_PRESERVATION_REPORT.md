# Database Preservation Report

**Date:** 2027-01-02
**Release:** Core 2.4.0
**Scope:** how the existing OxyFit database was inspected, protected and tested during the 2.4.0 work, and which database accounts the application uses.
**Environment:** local development only. Nothing was deployed, and no production database was contacted.

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## 1. Which database is live

`config/database.php` is local and git-ignored. It uses `DB_DRIVER=auto`: MySQL at `127.0.0.1:3306` first, then SQLite. Port 3306 is closed on this machine, so the running application uses the SQLite file `oxyfit_manager.sqlite` in the workspace. That file is the "existing database" for this report.

## 2. Inventory (read from a copy)

A copy was taken with `sqlite3 -readonly oxyfit_manager.sqlite ".backup …"`. All queries below ran against the copy.

| Item | Value |
|---|---|
| Integrity check | `ok` |
| Tables | 176 |
| Indexes | 164 (195 after the 2.3.0 schema sync, applied on a copy) |
| Institutions | 1 (`inst_default`, "OxyFit") |
| Branches | 1 |
| Users | 2: the reserved `root` and `admin` accounts, both active, with Argon2id hashes and no pending forced change |
| Members (students) | 0 |
| Enquiries | 5 |
| Financial records | 0 |
| Payment orders | 1 |
| Audit log rows | 8,413 |
| Activity log rows | 1,645 |
| Version history rows | 15 |
| Custom roles / RBAC policies | 5 / 6 |
| Sessions | 4 |
| Installed application version | 2.2.0 (`app_version_installed`) |
| Migration bookkeeping | no `schema_migrations` table; migrations are idempotent and fingerprint-gated (`schema_migration_state` in `config`) |

## 3. Protection measures

### DBP-01 — The live database was never opened for writing
- **Status:** FIXED AND VERIFIED
- **Problem:** testing migrations, sign-in and performance could have changed the customer data in the workspace database.
- **Root cause:** the application, tests and scripts all default to the workspace file, unless they are pointed elsewhere.
- **Affected files:** none (this is a process control).
- **Fix:**
  - Every test suite starts with `tests/lib/isolate.php`, which points the process at a throwaway database.
  - Manual checks used copies under `/tmp/oxy_live/`:
    - `live.sqlite` is an untouched copy.
    - `run.sqlite` has test passwords set through `scripts/provision_accounts.php --force`, for sign-in probes and benchmarks.
    - `mig.sqlite` was used for timing migrations.
    - `probe.sqlite` was used for the concurrency probe.
  - The benchmark servers used `SQLITE_FILE=/tmp/oxy_live/run.sqlite`.
- **DB impact:** none on the live file.
- **Test:** SHA-256 of `oxyfit_manager.sqlite` before the work and again at the end of the work.
- **Actual result:** both hashes start with `3a20fe4ce7974e63`. The file is unchanged, and the write-ahead log is empty (0 bytes).
- **Remaining limitation:** the live file is still at schema 2.2.0. It upgrades on its next real request, and that upgrade was tested on a copy (DBP-02).

### DBP-02 — Upgrade path tested on a copy
- **Status:** FIXED AND VERIFIED
- **Problem:** the live database must upgrade from 2.2.0 without losing rows.
- **Root cause:** not a defect; this verifies the upgrade path before it runs on real data.
- **Affected files:** `includes/migrations.php`, `includes/enterprise_schema.php`, `includes/db.php`
- **Fix:** none needed. The migration is additive: tables and columns are created only when missing, indexes use `IF NOT EXISTS`, and seeds are insert-if-absent.
- **DB impact:** on the copy, indexes went from 164 to 195, and no table, column or row was removed.
- **Test:** ran `runDatabaseMigrations()` on `mig.sqlite`. The 2.4.0 migration path also ran on `probe.sqlite` with a second connection committing throughout, which `tests/test_sqlite_concurrency.php` automates.
- **Actual result:**
  - The first upgrade took 19 ms, and later up-to-date runs took 5–8 ms.
  - Row counts in the inventory tables were unchanged.
  - With the 2.4.0 fixes, a full migration under a constantly committing second connection made 0 writes on a stale snapshot. Before the fixes, 24 writes failed and the run aborted.
- **Remaining limitation:** MySQL/MariaDB upgrades are covered by the engine suites on disposable containers, not by a copy of a production MySQL database (none exists locally).

### DBP-03 — No destructive operations
- **Status:** FIXED AND VERIFIED
- **Problem:** the 2.4.0 work must not drop, truncate, recreate or overwrite existing data.
- **Root cause:** not a defect; this is a review of the changes.
- **Affected files:** all changed PHP files (reviewed).
- **Fix:** the 2.4.0 changes add no `DROP`, `TRUNCATE` or `DELETE` statements on business tables.
  - The only `DROP` added is `DROP USER` in `includes/db_accounts.php`. It removes a database account that the installer itself just created, and only when that account's verification failed.
  - The `LIMIT 1` additions in `includes/migrations.php` are on lookups by unique key, so results are unchanged.
- **DB impact:** none.
- **Test:** code review, plus `git diff` searched for `DROP|TRUNCATE|DELETE FROM`.
- **Actual result:** no destructive statement on existing data.
- **Remaining limitation:** none.

## 4. Database accounts

Three different "root" identities are involved. They must not be confused:

| Identity | What it is | Where it lives |
|---|---|---|
| Database server root | the MySQL/MariaDB administrator | the hosting control panel; never stored by OxyFit after 2.4.0 installs |
| Platform ROOT (`root`) | OxyFit's reserved platform owner account | the `users` table; password from `OXYFIT_ROOT_PASSWORD` or generated one-time, change forced at first sign-in |
| Tenant administrator (`admin`) | the first organisation administrator | the `users` table; password set in the setup wizard or generated |

### DBP-04 — The application stored the database administrator account
- **Status:** FIXED AND VERIFIED for new MySQL/MariaDB installations. IDENTIFIED — NOT FIXED for existing installations.
- **Problem:** the installer wrote whatever account was typed in `config/database.php`. On shared hosting that is often the database administrator, or `root` on local MySQL. Every request then ran with server-wide privileges.
- **Root cause:** there was no step to create a restricted application account.
- **Affected files:** `setup.php`, new `includes/db_accounts.php`
- **Fix:**
  - When the installer's account can create users (`ALL PRIVILEGES` or `CREATE USER`), `oxyfitProvisionAppDbUser()` creates `oxyfit_app_<random>` with a generated 33-character password.
  - It grants `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, CREATE TEMPORARY TABLES, LOCK TABLES` on the OxyFit database only.
  - It verifies the account with a fresh connection, then writes it to `config/database.php` instead of the administrator login.
  - If verification fails, the account is dropped.
  - If the installer's account cannot create users, as with a typical cPanel user that is already restricted, that account is kept and nothing is created.
  - The completion page reports which account is in use.
- **DB impact:** one new database account on new installations. No data changes.
- **Test:**
  - `tests/test_db_accounts.php` (MySQL 8: 11/11, MariaDB 10.6: 11/11). It checks that the account can read, write and run additive migrations; that it cannot read `mysql.user`, create databases or create users; that an account which cannot create users is kept; that an unsafe database name is refused; and that a failed verification leaves no account behind.
  - `tests/test_setup_mysql_account.php` (MySQL 8: 9/9, MariaDB 10.6: 9/9). It runs a real wizard installation and checks that `config/database.php` holds `oxyfit_app_…`, that the administrator password appears nowhere in the config, the page or the download, that grants are limited to the OxyFit database, and that sign-in and `/api/db` work.
- **Actual result:** all checks passed on both engines.
- **Remaining limitation:**
  - The setup repair paths still save the credentials that are typed in.
  - Existing installations keep their current account. Moving one to a dedicated account is a manual, documented step (`public/docs/content/release-compatibility.md`, 2.4.0 upgrade notes).
  - `DROP` is granted because the idempotent migrations drop and recreate a few indexes.
  - The workspace's local `config/database.php` still defaults to MySQL `root` (it is git-ignored and falls back to SQLite on this machine).
