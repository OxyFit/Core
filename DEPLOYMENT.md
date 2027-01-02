# OxyFit — Production Deployment & Operations Guide

## 1. System Requirements
- **PHP**: 8.1+ (tested on PHP 8.6.0)
- **Required PHP Extensions**: `pdo`, `pdo_mysql` (for MySQL/MariaDB) and/or `pdo_sqlite`, `curl`, `mbstring`, `openssl`, `gd`, `json`
- **Database**: MySQL 8.0+ / MariaDB 10.6+ (recommended for production) or SQLite 3 (local/single-node deployments)
- **Web Server**: Apache 2.4+ (`mod_rewrite` enabled for `.htaccess`) or Nginx

## 2. Database Configuration & Migrations
Database connection settings are managed in `config/database.php` and support environment variable overrides:

| Variable | Default | Description |
| :--- | :--- | :--- |
| `DB_DRIVER` | `auto` | `mysql` (strict MySQL), `sqlite` (SQLite file), or `auto` (tries MySQL, falls back to SQLite) |
| `DB_HOST` | `127.0.0.1` | MySQL hostname |
| `DB_PORT` | `3306` | MySQL port |
| `DB_NAME` | `oxyfit_manager` | MySQL database name |
| `DB_USER` | `root` | MySQL username |
| `DB_PASS` | *(empty)* | MySQL password |
| `SQLITE_FILE` | `<root>/oxyfit_manager.sqlite` | SQLite database file path when `DB_DRIVER` is `sqlite` or falls back in `auto` mode |

Additional optional environment variables are documented in `.env.example` (`OXYFIT_ENV`,
`OXYFIT_DEBUG`, `OXYFIT_APP_KEY`, `OXYFIT_CRON_SECRET`, `OXYFIT_SITE_URL`, `APP_URL`,
`OXYFIT_ALLOWED_HOSTS`, `OXYFIT_ALLOWED_ORIGINS`, `OXYFIT_TRUSTED_PROXIES`,
`OXYFIT_PRODUCT_SITE_ORIGINS`, `OXYFIT_PUBLIC_SITE_URL`, `OXYFIT_DOCS_URL`, `OXYFIT_LEGAL_URL`,
`OXYFIT_SAAS_URL`, `OXYFIT_LOGIN_URL`, `OXYFIT_API_URL`, `OXYFIT_DEMO_URL`,
`OXYFIT_MOBILE_CONFIG_URL`, `OXYFIT_APEX_REDIRECT_TO_PUBLIC`, `OXYFIT_PUBLIC_EMAIL`,
`OXYFIT_PUBLIC_PHONE`, `OXYFIT_DOCS_BASE_PATH`, `OXYFIT_DOCS_CANONICAL_BASE`,
`OXYFIT_LEGAL_BASE_PATH`, `OXYFIT_ROOT_PASSWORD`, `OXYFIT_ADMIN_PASSWORD`,
`OXYFIT_DEMO_LOGIN_HINT`, `OXYFIT_DEMO_ADMIN_PASSWORD`, `OXYFIT_DEMO_MANAGER_PASSWORD`,
`OXYFIT_DEMO_BRANCH_MANAGER_PASSWORD`, `OXYFIT_DEMO_TRAINER_PASSWORD`,
`OXYFIT_DEMO_FRONTDESK_PASSWORD`, `OXYFIT_DEMO_MEMBER_PASSWORD`, `OXYFIT_ANDROID_APP_URL`,
`OXYFIT_IOS_APP_URL`, `WA_BRIDGE_URL`, `WA_BRIDGE_TOKEN`). All canonical defaults are
single-sourced in `public/_domains.php` (public `https://www.oxyfit.org`, docs
`https://docs.oxyfit.org`, legal `https://legal.oxyfit.org`, SaaS `https://oxyfit.app`,
tenant pattern `https://{tenant}.oxyfit.app`, demo `https://demo.oxyfit.app`, API
`https://oxyfit.app/api`).

### Initial Setup & Schema Migration
1. For MySQL production environments, set `DB_DRIVER=mysql` and credentials in your environment or `config/database.php`.
2. Run `/setup` (`/setup.php`) in the browser (or allow `includes/migrations.php` to execute automatically on first bootstrap).
3. Migrations are **non-destructive**:
   - Tables and indexes from `schema.sql` / `includes/migrations.php` are created idempotently (`CREATE TABLE IF NOT EXISTS` and safe column checks).
   - This release adds nullable OIDC account-binding columns to `users` (`oauthIssuer`, `oauthSubject`), the private `public_bug_reports` table, platform module tables for dynamic forms, helpdesk comments/attachments, Personal Training and monthly BMI analytics, the `email_identities` table, support ticket assignment/closure/SLA columns, and new `forms`/`pt`/`bmi` permissions. Existing rows remain valid and are not rewritten or dropped. Platform pricing is stored in the existing `config` table under `platformPricingConfig`; tenant subscription, billing and payment tables are untouched.
   - If `db.json` exists and the database has not been seeded yet, legacy records are imported into SQL without deleting `db.json`.
   - Default `email_templates`, `application_forms`, `institutions`, and `branches` are created only if missing.
   - Nested write transactions use savepoints so partial failures roll back cleanly without breaking the outer transaction.

## 3. Web Server & Security Checklist
- Ensure `config/`, `schema.sql`, `seed.php`, `db.json`, and any `.sqlite` files are blocked from direct HTTP access (Apache `.htaccess` already includes deny rules for `config/`, `schema.sql`, and `seed.php`; for Nginx, add explicit `deny all;` location blocks for `/config`, `/tests`, `/includes`, `/scripts`, and `*.sql|*.sqlite|*.json`).
- Serve the application over **HTTPS** in production so session cookies and Bearer auth tokens are encrypted in transit.
- Set strong file permissions (`0750` directories, `0640` files, writable only by the PHP process where SQLite or uploads are stored).
- Set `DB_DRIVER=mysql` explicitly in production so transient database outages fail closed via the built-in error handler rather than silently falling back to a local SQLite file.

## 4. Background Queue & Cron Setup
Asynchronous email retries, WhatsApp dispatches, and scheduled housekeeping are handled by `api/cron.php`.

Two supported ways to run the worker (the application configuration shows both commands ready to copy):

**Option A — PHP CLI (cPanel "Add Cron Job", Plesk, system crontab).** Put the schedule in the schedule
fields and the command in the Command field — never paste the `*/5 * * * *` prefix into the command box:
- Schedule: `*/5 * * * *`
- Command: `/usr/bin/php /home/USER/public_html/api/cron.php` (use the PHP path your host provides, e.g.
  `php`, `/usr/local/bin/php`, or `/opt/cpanel/ea-php82/root/usr/bin/php`; the application configuration writes the path
  from the PHP binary that ran the setup).

**Option B — URL cron (shared hosting without CLI).** Point the cron job at:
`https://yourdomain.com/api/cron.php?secret=<cron_secret>` (the application configuration generates and shows this URL), or
send the header `X-Cron-Secret: <cron_secret>` to `https://yourdomain.com/api/cron.php`. The secret is stored
in the `config` table (`cron_secret`) and can be overridden with the `OXYFIT_CRON_SECRET` environment variable.

Manual verification via CLI:
```bash
php api/cron.php
```

## 5. Communications Configuration
### SMTP Profiles
- Configure one or more SMTP profiles under **System & Admin → Settings → SMTP Profiles** (supports SSL, STARTTLS, plain SMTP, and AUTH LOGIN).
- Use the **Test SMTP Connection** action before enabling notifications in production.

### Platform alert email (Notifications & Alerts)
Platform incidents, SMTP and queue failures, product heartbeats and form response emails use a separate ROOT-only configuration under **System Operations → Notifications & Alerts**. Full guide: `docs/ALERTING_AND_NOTIFICATIONS.md`.

- Installation never asks for SMTP. Defaults are seeded (`mail.oxyfit.org:465` SSL/TLS, username `enquiry@oxyfit.org`, From "OxyFit Alerts" `<noreply@oxyfit.org>`) in the `pending_configuration` state without a password. Incidents are recorded and notifications queue (and expire) until SMTP is ready.
- After installation: enter the password in the SMTP tab (stored encrypted with `OXYFIT_APP_KEY`; a ROOT password confirmation is required), then run **Test connection**, **Validate sender** and **Send test email**. If the server refuses `noreply@oxyfit.org`, authorise that alias for `enquiry@oxyfit.org` on the mail server or change the From address; OxyFit never rewrites the sender.
- **Rotate the SMTP password before production.** The password for `enquiry@oxyfit.org` was shared in a chat conversation during development; change it on the mail server first and enter only the new one.
- Set `OXYFIT_APP_KEY` (base64 of 32 random bytes) and keep it with your secrets backup; without it the stored SMTP password and product signing secrets cannot be decrypted.
- Set `OXYFIT_ALERT_ENVIRONMENT` (`production`, `staging`, `qa`, `demo` or `development`; falls back to `OXYFIT_ENV`). Only production sends email by default.
- Schedule `api/cron.php` **every minute** for the alert scheduler (the Section 4 five-minute schedule still works but delays detection and retries):
  `* * * * * php /path/to/oxyfit/api/cron.php >> /var/log/oxyfit-cron.log 2>&1`
- WWW, Docs and Legal: issue a signing secret per product and environment in the Products tab, set `OXYFIT_ALERT_ENDPOINT`, `OXYFIT_ALERT_PRODUCT`, `OXYFIT_ALERT_ENVIRONMENT` and `OXYFIT_ALERT_SECRET` on that host (or an untracked `alert_config.php`, which is gitignored), and schedule the heartbeat:
  `*/5 * * * * php /path/to/site/heartbeat.php www >> /var/log/oxyfit-heartbeat.log 2>&1`

### WhatsApp Integration
Only two integration options are supported:
- Configure under **Admin → Settings → WhatsApp**:
  - **Official Meta WhatsApp Cloud API (`meta_cloud_api`)** — recommended for production. Set Phone Number ID, Business Account ID, permanent/system user Bearer Token, and verify connection status.
  - **Direct WhatsApp Web QR Connection (`whatsapp_web_qr`)** — authorised Admin/Manager scans a QR code to link their WhatsApp account. Optional on shared hosting; the bundled Node bridge in `whatsapp-bridge/` is only needed for this option:
    - Same server: `cd whatsapp-bridge && npm install && npm start` (listens on `http://127.0.0.1:3001`; auto-detected).
    - Remote: set `WA_BRIDGE_URL` / save the HTTPS bridge URL and token in Admin Settings.
    - Subject to WhatsApp terms and linked-device limits. Prefer Meta Cloud API for commercial volume.
- Third-party BSP providers are **not** supported. Legacy `approved_bsp` configs are remapped to Meta Cloud API.
- All dispatches and failures are logged in `whatsapp_logs`.
- Cron (`api/cron.php`) handles outbound queues without requiring Redis, Supervisor, or Docker.

## 6. ZIP Deployment, Upgrade, Backup & Recovery Engine

OxyFit ships a built-in, production-safe deployment flow for existing customer installations. It is designed for shared hosting (cPanel/WHM, Apache, LiteSpeed, PHP-FPM, MySQL/MariaDB or SQLite) and does not require Docker, Redis, Node.js, Supervisor or background daemons.

### 6.1 Building a release ZIP
Run `./scripts/package-release.sh` from the project root. It uses the version in `version.txt` and writes deterministic archives under `release/` (Core, Public, Docs, Legal).

The Core ZIP is accepted only when it:
- Is a real ZIP archive within the configured upload size/entry-count/expanded-size limits (`OXYFIT_DEPLOYMENT_MAX_UPLOAD_MB`, `OXYFIT_DEPLOYMENT_MAX_FILES`, `OXYFIT_DEPLOYMENT_MAX_UNCOMPRESSED_MB`).
- Contains no path traversal (`../`), absolute paths, duplicate entries, symlinks, hidden/internal files (other than `.htaccess`, `.gitkeep` and `.well-known`), executable/script files, archive/database/secret files, or protected customer paths.
- Contains all required application files (`index.php`, `version.txt`, `config/release_metadata.json`, `config/app.php`, `includes/*`, `api/router.php`, `setup.php`, `schema.sql`, `includes/deployment.php`, `includes/deployment_migrations.php`, etc.).
- Has matching `version.txt` and `config/release_metadata.json` versions and does not downgrade the installed version unless explicitly allowed.
- Passes PHP syntax validation for critical files in an isolated staging directory.

Never include `config/database.php`, `config/app_key.php`, `config/installed.lock`, `.env`, runtime `*.sqlite*` databases, customer `uploads/` content, backups, credentials, `.cpanel.yml` or test/temp files in a release ZIP. Release-placeholder files (`uploads/.htaccess`, `uploads/.gitkeep`, `backups/.htaccess`, `backups/.gitkeep`) are allowed and never overwrite existing customer files.

### 6.2 Access, storage and locking
- The Deployment panel and the installed setup ecosystem console (`/setup?force=1`) are shown only to platform administrator sessions. All `/api/deployment/*` routes are server-side restricted to that role, CSRF-protected, rate-limited and require recent step-up re-authentication for mutating actions. Setup console actions additionally require the setup-session CSRF token, recent step-up authentication and an exact typed confirmation phrase where applicable. Tenant administrators and customers are denied with `403`.
- Installed `/setup` still redirects to the portal; `/setup?force=1` requires an active platform administrator session and returns an administrator-access page (not raw setup controls) to anonymous or non-platform callers.
- Responses and logs are sanitized: server paths, database credentials, secrets and customer data are never returned to the browser or written to deployment logs.
- Deployment storage defaults to a sibling `.oxyfit-deployment/` directory outside the application webroot when the parent directory is writable; otherwise it falls back to `backups/deployment/`. It contains `uploads/`, `staging/`, `releases/`, `backups/`, `runs/` and `logs/` with deny rules for web servers.
- A single deployment lock (`config/deployment.lock`) prevents concurrent runs across deployment, overwrite repair and clean reset. While the lock exists (active or stale), automatic migrations in `getDB()` are suppressed so a half-deployed state cannot drift. Stale locks are never silently cleared; they surface as recovery required for administrator review. Releasing the lock restores normal bootstrap behaviour.

### 6.3 Installation states
The setup page and Deployment panel detect state from multiple independent signals (configuration file, install lock, live database schema, migration registry, release metadata, tenants/admin records):
- `not_installed` — safe for first-time installation or fresh package deployment.
- `installation_incomplete` — partial setup artefacts; stops for administrator review.
- `existing_installation` — healthy pre-existing production install, no pending migrations.
- `upgrade_available` — existing install with pending catalog migrations or newer release metadata.
- `upgrade_in_progress` — active deployment lock.
- `upgrade_completed` — latest deployment completed and verified.
- `upgrade_failed` — latest deployment failed/rolled back; review history.
- `recovery_required` — stale lock, partial/interrupted migration, checksum mismatch or failed rollback; manual review required.
- `ambiguous` — conflicting signals (for example database records without installation files); deployment and setup stop for administrator review.

An existing production database/installation is never treated as a fresh install. Fresh installation is refused after any installation signal exists. For an unlinked database that already contains OxyFit data, `/setup` offers verified **Safe Repair existing database** (adds only missing schema objects with a verified `pre_repair` backup and preserves all data) and **Recover & Link** (writes missing config/lock only when the schema is complete); both require existing administrator credentials and reject an already-linked installation with `409`. Installed systems instead expose the authenticated ecosystem console at `/setup?force=1` for non-destructive overwrite repair/update, explicit destructive clean reset and verified package deployment; unauthenticated visitors receive an administrator-access page and tenant administrators are denied.

### 6.4 First-time installation
1. Upload/extract the Core release package to the target document root (or use the Deployment panel on a clean target directory).
2. Open `/setup`. The single-page setup checks environment requirements, lets you test the database connection (empty database only for first-time installation), and presents the application/configuration, optional demo-data and review sections on one page. Organisation / Tenant Setup and Module Selection are intentionally not part of setup; fresh installs use the standard OxyFit default organisation and category-default modules adjustable later in Administration settings. The Application Base URL is auto-detected from the current domain and prefilled. A production FQDN or concrete public tenant subdomain `https://<subdomain>.oxyfit.app` (single label, HTTPS only; apex, nested and reserved labels rejected) is required; when the detected or entered address is not valid, tick the explicit **Is this a demo?** checkbox, which accepts only exactly `https://demo.oxyfit.app`. The built-in platform administrator and administrator accounts are auto-provisioned with permanent identities and one-time temporary passwords (random unless supplied via `OXYFIT_ROOT_PASSWORD`/`OXYFIT_ADMIN_PASSWORD`) that must be changed at first sign-in.
3. **Install & Finish** creates the database schema, records baseline deployment migrations and writes `config/database.php`, `config/app_key.php` and `config/installed.lock`, and persists the validated `appBaseUrl` binding the default organisation (for a confirmed demo setup, only the exact demo origin is bound).
4. If the database already exists with OxyFit tables, fresh installation is blocked instead of overwriting data. Verify an existing ROOT/administrator account to run **Safe Repair existing database** (`setup?action=repair_existing`): creates/verifies a `pre_repair` backup, applies only additive migrations (missing tables/columns/indexes), verifies no table was removed and the schema matches the codebase, writes missing config/lock only when absent and audit logs `installation_repaired`. When the schema is already complete, **Recover & Link** (`setup?action=recover_existing`) writes only missing config/lock files.
5. For the isolated sample-data demo workspace at `demo.oxyfit.app`, provision the `demo` organisation with `php scripts/setup_demo_tenant.php` as documented in `HOSTING.md` (it releases any default-tenant demo-host claim).

A fresh package deployment through the Deployment panel installs validated release files only; it never creates a database, fake credentials or an install lock.

### 6.5 Upgrading an existing installation
Use **System & Admin → Deployment** or the installed setup ecosystem console (`/setup?force=1` → Release Package Deployment):
1. **Upload release ZIP** — the archive is validated and stored under protected deployment storage; uploaded version, file count and checksum are shown.
2. **Preview** — shows current vs uploaded version, detected installation state, compatibility checks (PHP/extensions, writable directories, disk space, database connectivity/schema), migration preview (IDs, transactionality, MySQL implicit-commit flags, destructive screening, conflicts/checksums) and blocking issues.
3. **Start deployment** — the engine runs in order:
   - Acquire deployment lock and validate package/extraction/staging.
   - Create and independently verify a pre-deployment backup (database, config/secrets, uploads, release metadata). Abort if backup verification fails.
   - Snapshot the current release code outside the webroot.
   - Run pending versioned migrations (dependency/conflict/checksum checked, status recorded, MySQL DDL implicit commit tracked, partial failures halted).
   - Apply validated staged files while preserving protected files and removing obsolete previous-release code.
   - Run post-deployment health checks (release metadata, critical files, PHP syntax, DB/schema/tenant/migration state, protected config hashes, uploads/storage, configured URL).
   - Release lock, record audit history/release row and report success.
4. **Failure handling** — any critical failure stops the run. The previous release code is restored from the verified snapshot and health-checked. The database backup is never restored automatically because newer customer transactions may exist. The failure, rollback result and recommended recovery are recorded and shown to the administrator.
5. **Overwrite repair & update** — if the installed files/schema drifted or need a non-destructive repair/update without a full package replacement, use the ecosystem console action in §6.11. For a full release package with migrations, the workflow above remains the primary upgrade path.

### 6.6 Backup and verification
Pre-deployment backups contain:
- **MySQL/MariaDB**: streamed JSON dump (`oxyfit-db-json-v1`) with `SHOW CREATE TABLE` definitions and all row data base64-encoded.
- **SQLite**: consistent copy created with `VACUUM INTO`/file copy, verified with `PRAGMA integrity_check` and row counts compared with the live database.
- **Files**: `config/database.php`, `config/app_key.php`, `.env` and protected configuration/secrets metadata, customer uploads, and current release metadata.
- **Manifest**: backup ID, type, timestamps, run/release linkage, file checksums, database checksum and verification status. Secret values are never written into manifests or logs.

Every backup is verified independently after creation (manifest/checksum, file hashes, database integrity, row counts). Backup creation fails cleanly without leaving a partial backup directory.

### 6.7 Explicit database restore
Database restore is intentionally separate from deployment rollback and requires an explicit, separately authorised maintenance operation:
- A valid platform administrator must provide recent step-up authentication and the exact confirmation phrase `RESTORE VERIFIED BACKUP` through the protected restore action.
- The backup must pass verification; tampered or incomplete backups are refused.
- Before replacing live data, the engine creates and verifies a `pre_restore` safety backup of the current database, configuration/secrets and uploads.
- After restore, database integrity and row counts are re-verified and the restore is audit logged. Review the safety backup and newer transactions before resuming normal business operations.

### 6.8 Previous-release code restore and rollback
- Successful deployments retain the previous release snapshot and verified backup for explicit recovery.
- **Restore previous release** restores application code only (never the database), snapshots the currently active release first, runs health checks and automatically reverts to the current release if the restored release is unhealthy.
- Automatic rollback during a failed upgrade is code-only and always preserves protected files, uploads, secrets and the database. Irreversible migration/data-loss risks are never applied automatically; stop and obtain an authorised decision with a verified backup and recovery plan.

### 6.9 Authoring migrations
Deployment migrations live in `includes/deployment_migrations.php` and are validated before execution:
- Each migration has a unique ID (for example `2026_12_29_0001_name`), description, schema/app version metadata, dependencies, optional conflicts, transactionality and either declarative additive SQL operations or a callable.
- Destructive SQL/operations (`DROP`, `TRUNCATE`, `DELETE` without safe scope, `REPLACE`, unbounded `UPDATE`, destructive `ALTER`, reseed/reset) and destructive callable source are rejected automatically. Use expand-and-contract: add nullable/new structures first, backfill safely, and contract only in a separately authorised future maintenance operation.
- Migrations check existence before creating structures, record status/timestamps/partial state in `schema_migrations`, avoid duplicate rows, and halt on partial non-transactional failures.
- MySQL DDL implicit commits are marked `mysqlImplicitCommit` and non-transactional; failures are reported as partial/recovery required instead of being blindly retried.

### 6.10 First-run setup form, safe repair & installed ecosystem console
- `/setup` is a single-page first-run form (no multi-step wizard timeline, step gating or browser draft storage): environment checks with permission fixer, database connection test, application/branding configuration, organisation/category, optional modules, optional demo data and review summary are all visible on one page and submitted with **Install & Finish**. The account-setup step remains removed: the two built-in accounts (`root` / full name `ROOT` and `admin` / full name `Administrator`) are auto-provisioned with permanent identities and one-time temporary passwords (random unless supplied via `OXYFIT_ROOT_PASSWORD`/`OXYFIT_ADMIN_PASSWORD`) that must be changed at first sign-in, with case-insensitive sign-in aliases.
- First-time installation is allowed only on an empty database. When existing tables/data are detected, the page and database-test conflict panel offer **Safe Repair existing database** and **Recover & Link**, both requiring existing ROOT/administrator credentials. Safe Repair accepts `POST setup?action=repair_existing` only with CSRF, session+DB rate limiting (5 / 10 minutes), `repair_ack`/`explicit_authorised`, exact phrase `REPAIR DATABASE`, verified existing admin credentials and no existing installation lock (`409` when already installed); it creates/verifies a `pre_repair` backup, runs additive migrations, verifies schema completeness without dropping tables, writes missing protected config/lock only when absent, re-verifies credentials, writes an `installation_repaired` audit record and redirects to the portal. Recover & Link remains for complete schemas with missing config/lock only. Styling follows the OxyFit responsive design system (Plus Jakarta Sans, Material Symbols, `#DA092D`, ink `#0F172B`, max 10px radius).
- The Application Base URL auto-detection and **Is this a demo?** behaviour: a normal fresh install requires a production FQDN or concrete public tenant subdomain `https://<subdomain>.oxyfit.app` (HTTPS only, single label, reserved labels excluded; literal `*` is not accepted), while a confirmed demo accepts only exactly `https://demo.oxyfit.app`.
- After installation, open `/setup?force=1` as a platform administrator to use the ecosystem console. It provides sanitized views of installation status, health checks, pending migrations, backups, releases/uploads, runs and logs, plus controls for backup creation, verified database restore, previous-release restore, overwrite repair/update, clean reset and release package upload/preview/deployment. Tenant administrators and anonymous callers are denied.

### 6.11 Overwrite repair & update (non-destructive)
The **Overwrite Repair & Update** action is for an installed system that needs code/schema/table/database changes re-applied without deleting customer data.
- **Authorisation gate**: requires an installed system, an active platform administrator portal session, the setup-session CSRF token, recent step-up authentication, explicit authorisation checkbox, the exact confirmation phrase `REPAIR AND UPDATE`, rate limiting (5 requests / 10 minutes) and audit logging.
- **State gate**: blocks if a deployment lock is active or the installation state is `upgrade_in_progress`, `not_installed`, `ambiguous`, `installation_incomplete` or `recovery_required`. Resolve the reported state first instead of forcing a repair.
- **Execution order**:
  1. Acquire the deployment lock in `repair` mode.
  2. Create and independently verify a `pre_repair` backup of the database, config/secrets, uploads and release metadata; abort before changing code if verification fails.
  3. Snapshot the previous release code for rollback/health comparison.
  4. Run the append-only deployment migration catalog and `runDatabaseMigrations()` gap sync so new tables/columns/indexes and database changes are applied idempotently.
  5. Optionally stage an uploaded release package (`repair_upload_id`) and apply its validated files while preserving protected files, `config/` secrets, `uploads/` and customer data.
  6. Update release/config metadata and run post-repair health checks including protected config hashes.
  7. Release the lock, record release/run/audit entries and return a change report (added/removed tables and columns, files written, preserved paths, migrations, health status).
- Repair never drops tables and never overwrites protected files. If a critical step fails, the previous release snapshot is restored where applicable, the failure and recommended recovery are reported, and no automatic database restore is attempted.

### 6.12 Clean reset (destructive)
A clean reset drops all application tables and rebuilds the database from the current code while preserving secrets and uploads. It is never silent and must only be run after reviewing warnings and taking/verifying the automatic pre-reset backup.
- **Authorisation gate**: requires an installed system, an active platform administrator portal session, setup-session CSRF token, recent step-up authentication, acknowledgement of the destructive warning, explicit authorisation checkbox, the exact confirmation phrase `CLEAN RESET ALL DATA`, rate limiting (2 requests / 15 minutes) and audit logging.
- **State gate**: blocks for active/in-progress locks, `not_installed`, `ambiguous` and `installation_incomplete`; a `recovery_required` installation may be reset only through this explicit authorised path.
- **Pre-flight**: the Application Base URL is validated before any data is dropped (using the supplied URL or the stored `appBaseUrl` fallback) with the same production FQDN / `https://<subdomain>.oxyfit.app` and confirmable-demo (`https://demo.oxyfit.app`) rules as setup. Invalid URLs return a validation error with no data loss.
- **Execution order**:
  1. Acquire the deployment lock in `reset` mode.
  2. Create and independently verify a `pre_reset` backup of the database, config/secrets, uploads and release metadata; abort on verification failure.
  3. Drop all application tables with foreign-key checks safely disabled for the operation (SQLite `PRAGMA foreign_keys = OFF`, MySQL/MariaDB `SET FOREIGN_KEY_CHECKS = 0`).
  4. Recreate the schema via `runDatabaseMigrations()` and the deployment migration catalog with the bootstrap registry, then provision the built-in platform administrator and administrator accounts with their permanent identities (`root`/`ROOT`, `admin`/`Administrator`) using supplied passwords or randomly generated temporary passwords that must be changed at first sign-in. Passwords are passed only through temporary environment variables restored in `finally`; credentials are returned only when explicitly requested and are never written to a discovered file.
  5. Apply organisation identity, code, title, business category, enabled modules, validated `appBaseUrl` and default-tenant host binding.
  6. Re-run health checks, verify protected config hashes and uploads are unchanged, record backup/release/run/audit entries, clear the setup step-up/backup session state and return the result with credentials only when requested.
- Dropping the `sessions` table invalidates existing portal sessions, so administrators must sign in again with the reset credentials. Protected files (`config/`, secrets), customer uploads and release metadata storage remain intact outside the database drop; keep independent off-server backups for disaster recovery.

### 6.13 Recommended maintenance workflow
1. **Fresh host**: upload/extract the Core release, complete the single-page first-run setup at `/setup` (database/application/demo sections) and save the one-time credentials backup shown on the completion screen.
2. **Existing install with new code/database/table changes**: usually upload the release package in the Deployment panel/ecosystem console, review preview and migration warnings, and deploy (§6.5). Use **Overwrite Repair & Update** (§6.11) when you need to re-apply code/schema changes in place while preserving data, optionally applying a staged release; verify the change report and health status afterwards.
3. **Damaged or drifted schema where additive repair is insufficient**: review the clean-reset warnings and backup verification, then use **Clean Reset** (§6.12) with the exact phrase and re-provision accounts/configuration. Uploads and protected config/secrets are preserved; the pre-reset backup remains available for separately authorised restore (§6.7).
4. **Release package deployment to a clean target**: use the Deployment panel/ecosystem console; a package deployment installs validated release files only and never creates a database, fake credentials or an install lock.
5. **Rehearse destructive or upgrade steps** on an isolated sanitized copy of the production database/files whenever possible, keep independent off-server backups, and verify login, dashboards, uploads, payments and a test backup after maintenance.

### 6.14 Troubleshooting
| Symptom | Meaning | Recommended action |
|---|---|---|
| `ambiguous` / `installation_incomplete` | Conflicting install signals | Compare `config/`, install lock and database contents; restore the correct configuration or resolve with an authorised maintenance step. Do not run a fresh install. |
| `recovery_required` with stale lock | A deployment was interrupted | Confirm no deployment is running, inspect `runs/` and `logs/deployment.log`, then clear the lock through administrator review/recovery. |
| `upgrade_failed` | Latest run failed or rolled back | Review the run steps and verified backup; resolve the reported issue and retry. Do not restore the database unless a separately authorised restore is required. |
| Blocking migration preview | Conflict, checksum mismatch or partial migration | Do not edit shipped migration definitions; create a new additive migration ID instead. Review partial changes with the verified backup. |
| ZIP rejected | Path/security/packaging/version/size rule | Rebuild with `scripts/package-release.sh` and check the reported reasons (required files, metadata, forbidden/protected paths, downgrade). |
| Health check failed | Post-switch verification failed | Engine restores previous code automatically. Inspect the health check error, fix the release package and retry; verify protected files and database remain intact. |
| Restore refused | Missing step-up/confirmation or backup verification failed | Re-authenticate, verify the backup, use the exact confirmation phrase and ensure no deployment lock is active. |
| Repair blocked | Active lock, recovery required, incomplete or ambiguous state | Resolve the installation state and stale lock first; repair never forces over an unsafe state. |
| Clean reset refused | Invalid URL, password rule, phrase/acknowledgement or rate limit | Fix the reported validation error before any drop; re-authenticate step-up, type `CLEAN RESET ALL DATA` exactly and wait for the rate-limit window if throttled. |

Run the isolated deployment engine test suite (never touches workspace runtime data):
```bash
php tests/test_deployment_engine.php
```

## 7. Backups & Verification
- **Database Backups**: Authorised platform or organisation administrators can export database backups from **System & Admin → Settings / Database Health** (platform operator or `audit_logs:manage`; secret/password/token columns and secret `config` keys are redacted as `[REDACTED]`).
- **Full DR snapshot**: For complete disaster recovery use `mysqldump --single-transaction` (MySQL/MariaDB) or a consistent copy of the SQLite file (stop writes or use `.backup`). The built-in export covers core operational tables and intentionally omits some newer tables (`custom_roles`, `payment_orders`, `partial_payment_requests`, enquiry/CRM and queue/rate-limit tables).
- **Automated Test Suites**: Run the HTTP integration and regression suites (each uses an isolated temporary SQLite database and leaves workspace data untouched):
```bash
php tests/run_tests.php
php tests/test_fitness_platform.php
php tests/test_security_policy.php
php tests/test_hardening_regressions.php
php tests/test_migration_rbac.php
php tests/test_deployment_engine.php
php tests/test_deployment_api.php
```
Static checks used during release verification:
```bash
find . -name '*.php' -not -path './.git/*' -print0 | xargs -0 -n1 php -l
node --check app.js && node --check public/assets/site.js
```

## 8. Security Hardening Summary (this release)
- **RBAC ceiling**: non-platform callers cannot edit their own permissions, cannot modify `admin`/`global_manager` targets, and cannot grant permissions they do not themselves hold. Role matrix saves are clamped; only platform operator/Administrator manages global managers, only management creates branch managers, and the `admin` role is reserved. The six canonical roles are Administrator, Global Manager, Branch Manager, Staff, Front Desk and Member; custom roles are retired and legacy aliases normalise to canonical roles.
- **Tenant & branch isolation**: API routes enforce institution/branch ownership; `/api/db` returns redacted/role-projected payloads (no staff email/phone/salary/permissions without `users:view`, no bank/UPI/tax/payment secrets or hidden branches for unprivileged roles, masked secrets, stripped `local_dev_*` keys).
- **Installer & ecosystem console**: `/setup` privileged actions require an installed platform administrator session; `/setup?force=1` denies anonymous/tenant access, and repair/clean-reset actions require setup-session CSRF, recent step-up authentication, explicit authorisation, exact typed confirmation phrases (`REPAIR AND UPDATE` / `CLEAN RESET ALL DATA`), rate limiting, verified pre-operation backups, deployment locking and audit logging. Repair preserves protected files/data/secrets/uploads and never drops tables; clean reset validates the base URL before any drop and preserves protected secrets/uploads. Before an installation is linked, `recover_existing` and `repair_existing` are POST-only with setup CSRF, rate limiting and verified existing ROOT/administrator credentials; `repair_existing` additionally requires explicit acknowledgement and the exact phrase `REPAIR DATABASE`, creates/verifies a `pre_repair` backup, applies only additive migrations and refuses already-linked installations (`409`). `fix_perms` is POST-only with setup-session CSRF; DB password whitespace is preserved; bootstrap credential write failures fail loudly; dynamic installer output is escaped.
- **OIDC / Google sign-in**: fail-closed ID token validation (RS256 only, HTTPS JWKS only, issuer/audience/expiry/nonce/`email_verified` required). Accounts bind by `(oauthIssuer, oauthSubject)`; verified-email linking applies only to non-platform-operator accounts; the platform operator account can never be linked or signed in via OIDC; new OIDC users are provisioned as pending members.
- **Member & payments**: member routes are member-role only; payer identity comes solely from explicit `users.linkedStudentId` within the same institution (unlinked accounts get 403 on payment initiation). Gateway completion verifies provider order ID, authoritative amount/currency and idempotency; redirect signatures or API failures never mark an order paid. Partial-payment approvals expire.
- **Communications & uploads**: HTML email bodies are sanitized and previewed in a sandboxed iframe; WhatsApp secrets are masked; uploaded documents are normalized/validated (extension/MIME/size) with safe client-side previews.
- **Request security**: CSRF double-submit cookie + header requires exact scheme/host/effective-port origin matching; CORS allowlist honors `OXYFIT_ALLOWED_ORIGINS`; invisible form tokens are signed, expiring and rate-limited; login/password-reset ambiguities return generic responses; CSP and security headers are set on app and public site.
- **Transactional & privacy guards**: attendance/notification/ID-card endpoints restrict recipients by tenant/role; admission and belt-exam approvals validate institution levels/ranks; workflow updates preserve tenant ownership; backup exports redact secrets.
- **Frontend UX/accessibility**: shared modal/lightbox stack (focus trap, focus restore, Escape/backdrop close, topmost-only), standard row action menus, permission/module-based visibility, safe HTML/JS escaping, responsive mobile navigation using the same `admin-profile-dropdown`/modal components.

## 9. Known Limitations
- The built-in platform-operator database export does not include every newer table (see §6); schedule full `mysqldump`/SQLite snapshots for DR.
- Legacy custom roles are retired by migration and fold into the closest canonical role; review any migrated assignments before go-live. Role changes take effect on the next session refresh/bootstrap.
- OIDC requires an HTTPS callback URL reachable by the browser and provider; local HTTP testing must use a provider configured for localhost.
- SQLite is suitable for single-node/small deployments; use MySQL/MariaDB for concurrent multi-branch production traffic.
- Product website (`/public`), documentation (`public/docs`), legal policies (`legal/`) and SaaS redirects/emails use the central configuration in `public/_domains.php`. Deploy `oxyfit-public-<version>.zip` to `www.oxyfit.org`, `oxyfit-docs-<version>.zip` to `docs.oxyfit.org`, `oxyfit-legal-<version>.zip` to `legal.oxyfit.org`, and `oxyfit-core-<version>.zip` to `oxyfit.app`/tenant hosts. Legacy `www.oxyfit.app`/`docs.oxyfit.app`/HTTP/apex redirects are enforced by the bundled `.htaccess` and host policy; if you override domains through `OXYFIT_PUBLIC_SITE_URL`, `OXYFIT_DOCS_URL`, `OXYFIT_LEGAL_URL`, `OXYFIT_SAAS_URL`, `OXYFIT_LOGIN_URL`, `OXYFIT_API_URL`, `OXYFIT_DEMO_URL`, `OXYFIT_MOBILE_CONFIG_URL`, `OXYFIT_NOTIFY_EMAIL`, `OXYFIT_ENQUIRY_EMAIL`, `OXYFIT_SUPPORT_EMAIL`, `OXYFIT_NOREPLY_EMAIL`, `OXYFIT_PUBLIC_EMAIL`, `OXYFIT_PUBLIC_PHONE`, `OXYFIT_ANDROID_APP_URL` or `OXYFIT_IOS_APP_URL`, update DNS/TLS and server redirects to match. App store URLs remain blank until the official Google Play and Apple App Store listings are verified; when blank, the public site renders the supplied badge artwork as unlinked status artwork. Mobile apps must use the central API/mobile-config URL and resolve tenants by host, never a hardcoded tenant or the public website.
- Legal policy pages in `legal/` are OxyFit-specific drafts that require qualified legal review before final publication. The review banner and draft status are intentional and must stay until approval; update `legal/manifest.php` version/effective dates and revision history when approved.
- Public `.htaccess` rewrite rules are validated against the local PHP router and reviewed for Apache/LiteSpeed; live production rewrite behavior should be confirmed on the target host after upload (hidden `.htaccess` files must be included).

## 10. Legacy Manual Upgrade, Rollback & Recovery

Prefer the built-in deployment engine (§6) for production upgrades. The manual procedure below remains for hosts that cannot run the deployment panel and for disaster recovery.

### Manual Upgrade
1. Take a full database backup (`mysqldump` / SQLite snapshot) and archive the current application files.
2. Deploy the new files over the existing install without deleting `config/`, `uploads/`, `backups/`, or the database.
3. Load the app once so additive migrations run, then verify login, dashboards, payments and a test backup export.
4. Ensure `OXYFIT_ENV=production` and HTTPS are active; keep `config/`, `uploads/`, `backups/` writable only as needed.

### Rollback
1. Put the site in maintenance mode or stop cron workers.
2. Restore the previous application release files (keep the current `config/` and `uploads/` unless restoring a full snapshot). Keep the pre-domain-migration backup archive/database snapshot and public/docs release archives available.
3. The schema changes in this release are additive (nullable OIDC columns, `public_bug_reports`, platform module tables/columns, email identities and config-only pricing), with no destructive rewrite of member, staff, payment, CRM, admission, attendance, exam, audit, tenant, branch or historical data. The previous release can read the same database; if a full snapshot is preferred, restore the pre-upgrade database dump/SQLite copy. Platform-operator-managed legacy branding defaults are normalised at render time and do not require changing stored tenant values, so rollback is safe without a data migration reversal.
4. Clear any PHP OPcache/session cache on the host, reload the app, and re-run the test suites against a temporary database to confirm integrity.

### Data recovery
- MySQL/MariaDB: restore with `mysql -u USER -p DB_NAME < backup.sql`.
- SQLite: stop writes, replace the database file with the snapshot, remove stale `-wal`/`-shm` files, and verify `PRAGMA integrity_check;`.
- After restoring, confirm `config/installed.lock` and `config/database.php` point at the restored database and remove any temporary credentials file (`config/.bootstrap_credentials.json`) once strong passwords are set.
