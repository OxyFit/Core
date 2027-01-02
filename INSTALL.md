# OxyFit — First-Time Deployment Notes

Works on **cPanel**, **Hostinger**, **Apache**, **LiteSpeed / OpenLiteSpeed**, and conventional **PHP + MySQL/MariaDB** hosting.

## Requirements
- PHP **8.0+** (PHP **8.1+** recommended)
- Extensions: `pdo`, `pdo_mysql` and/or `pdo_sqlite`, `json`, `mbstring`, `openssl`, `curl` (GD recommended for images)
- MySQL 5.7+ / MariaDB 10.2+ (production) **or** SQLite (small / single-site)
- `mod_rewrite` (Apache) or equivalent rewrite support (LiteSpeed)
- DNS/TLS for `oxyfit.org`, `www.oxyfit.org`, `docs.oxyfit.org`, `legal.oxyfit.org`, `oxyfit.app` and tenant subdomains (`*.oxyfit.app`); the core app resolves tenants strictly from validated hostnames. See `HOSTING.md` for the DNS/SSL/cPanel/LiteSpeed checklist.

No Docker, Redis, Node.js, or Supervisor is required for core operation.  
(Optional Node bridge is only for WhatsApp Web QR — Meta Cloud API needs none.)

## Install steps

1. **Upload** the deployment packages: `oxyfit-core-<version>.zip` to the SaaS host (`oxyfit.app` and tenant subdomains), `oxyfit-public-<version>.zip` to the public website host (`www.oxyfit.org`), `oxyfit-docs-<version>.zip` to the documentation host (`docs.oxyfit.org`), and `oxyfit-legal-<version>.zip` to the legal policy host (`legal.oxyfit.org`). Do not upload the public website into the core SaaS document root in production.
2. Ensure these directories are writable by PHP: `config/`, `uploads/`, `backups/`.
3. Create a MySQL database and user in cPanel (recommended for production).
4. Open `https://your-domain.com/setup` (or `/setup.php`).
5. Complete the single-page first-run configuration and click **Install & Finish**:
   - Environment check (PHP/extensions, writable directories) with the permission fixer
   - Database connection test (MySQL or SQLite) — first-time installation is allowed only against an empty database
   - **Application Configuration** — title/subtitle, timezone, **Application Base URL** (auto-detected from the current domain and prefilled; a production FQDN or a concrete public tenant subdomain `https://<subdomain>.oxyfit.app` with HTTPS only is required — if the detected/entered host is not valid, tick **Is this a demo?** to install only at exactly `https://demo.oxyfit.app`) and optional branding (logo / icon / login background)
   - Optional demo data import
   - Review summary and **Install & Finish**

Organisation / Tenant Setup and Module Selection are not part of setup. Fresh installs start with the standard OxyFit default organisation and category-default modules, which can be adjusted after sign-in from Administration settings.
6. No account-setup step is required: the two built-in accounts are auto-created with permanent identities (`root` / full name `ROOT`, and `admin` / full name `Administrator`) and one-time temporary passwords (random unless supplied via `OXYFIT_ROOT_PASSWORD`/`OXYFIT_ADMIN_PASSWORD`), verified before the final screen and required to be changed at first sign-in. Save the one-time credentials backup and database credentials from the final screen, then open the portal and sign in. Usernames are case-insensitive, so `ROOT`/`ADMIN` work as aliases.

On every request after install, schema migrations run **incrementally and non-destructively** (`CREATE TABLE IF NOT EXISTS` + safe column adds). Existing customer data is preserved.

### Existing database detected (safe repair, never overwrite)

If the database already contains OxyFit tables or customer data, fresh installation is blocked. The setup page offers two verified, non-destructive options that work while the installation is not yet linked and never overwrite protected configuration or uploads:

- **Safe Repair existing database** (`setup?action=repair_existing`) — for existing databases that are missing tables or columns. It requires an existing ROOT or administrator username/password (verified against the database), an explicit authorisation checkbox and the exact phrase `REPAIR DATABASE` over POST + CSRF with rate limiting (5 attempts / 10 minutes). It creates and independently verifies a protected `pre_repair` backup, applies only additive schema migrations (adds missing tables/columns and indexes), asserts no existing table was removed and the schema now matches the codebase, writes missing `config/database.php`/`config/installed.lock` only when absent, re-verifies the administrator credentials and records an `installation_repaired` audit entry. Existing organisations, users, customer records, settings, secrets and uploads are preserved.
- **Recover & Link existing installation** (`setup?action=recover_existing`) — when the database schema is already complete and only protected config/lock files are missing. It verifies an existing ROOT or administrator account, writes only the missing config/lock files and records an audit entry; it never creates, drops or modifies tables or records.

After linking, privileged maintenance remains available only through the authenticated ecosystem console at `/setup?force=1` (see below).

## Installed maintenance (ecosystem console)

For an existing installation, sign in to the portal as a platform administrator and open `/setup?force=1`. Anonymous visitors and tenant administrators are denied. Every action requires the setup-session CSRF token, rate limiting and (for sensitive actions) recent step-up re-authentication with audit logging.

- **Overwrite Repair & Update** (non-destructive): creates and verifies a `pre_repair` backup, locks deployment, snapshots the current release, re-applies code/schema/table/database changes and optionally applies a staged release package while preserving protected files, `config/` secrets, uploads and customer data. Requires explicit authorisation and the exact phrase `REPAIR AND UPDATE`. Blocked for active locks, incomplete/ambiguous states or recovery-required installations.
- **Clean Reset** (destructive, never silent): validates the Application Base URL before any drop, creates and verifies a `pre_reset` backup, locks deployment, drops and recreates all tables, re-provisions the built-in platform administrator and administrator accounts with their permanent identities (`root`/`ROOT`, `admin`/`Administrator`) using supplied passwords or randomly generated temporary passwords that must be changed at first sign-in, reapplies organisation/module/settings, and preserves protected config/secrets and uploads. Requires step-up, warning acknowledgement, explicit authorisation and the exact phrase `CLEAN RESET ALL DATA`; it is rate-limited and audit logged.
- **Release package deployment, backups, restore, runs and logs**: upload a validated Core release ZIP, preview compatibility/migrations/blocking checks, deploy with automatic code-only rollback on health failure, create/verify backups, restore a verified backup only with separate explicit authorisation, restore a previous release, and inspect sanitized run/log history. See `DEPLOYMENT.md` §6.

## Configuration templates
- `config/database.php.example` → copy to `config/database.php`
- `.env.example` → optional environment overrides (`DB_*`, `OXYFIT_ENV`, `OXYFIT_APP_KEY`, `OXYFIT_CRON_SECRET`, `OXYFIT_SITE_URL`, `OXYFIT_ALLOWED_HOSTS`, `OXYFIT_ALLOWED_ORIGINS`, `OXYFIT_TRUSTED_PROXIES`, public-site URLs, purpose email identities, mobile app URLs)

Never commit real `config/database.php`, `config/app_key.php`, `config/.bootstrap_credentials.json`, or `config/installed.lock`. Domain separation defaults are centralised in `public/_domains.php` (packaged as `_domains.php` with the public/docs/legal archives and `config/_domains.php` with the core archive). Branding assets come exclusively from the 19 source files in the official OxyFit Brandkit (including the five official backgrounds), bundled under `assets/brandkit/` in each project.

## Security notes
- Set `OXYFIT_ENV=production` on live hosts and serve over HTTPS.
- Privileged maintenance actions require an authenticated platform administrator session; the installed setup console (`/setup?force=1`) additionally requires setup-session CSRF, step-up authentication and exact confirmation phrases for repair/clean reset, with tenant administrators denied.
- Migrations are additive/non-destructive. This release adds nullable `users.oauthIssuer` and `users.oauthSubject` columns for OIDC account binding, `public_bug_reports`, platform modules (dynamic forms, helpdesk comments/attachments, Personal Training, monthly BMI analytics), `email_identities`, new support ticket tracking columns and new RBAC permissions; existing member, staff, payment, CRM, admission, attendance, exam, audit, tenant, branch and historical data is untouched. Take a database backup before upgrading; rollback and recovery instructions are in `DEPLOYMENT.md` §6 and §10.
- First boot after upgrade applies migrations automatically; keep `config/`, `uploads/`, and `backups/` writable by PHP, and block direct web access to `config/`, `includes/`, `tests/`, and database files (root `.htaccess` does this for Apache/LiteSpeed).

## Verify the installation
Run the isolated test suites (temporary SQLite DB, no workspace data touched):
```bash
php tests/run_tests.php
php tests/test_fitness_platform.php
php tests/test_security_policy.php
php tests/test_hardening_regressions.php
php tests/test_deployment_engine.php
php tests/test_deployment_api.php
```

## Cron (recommended)
Every 5 minutes, run either:
- CLI: `php /path/to/api/cron.php`
- Or URL cron with the cron secret from the application configuration

## Upgrade
**Preferred (built-in engine):** sign in as a platform administrator and use **System & Admin → Deployment** or `/setup?force=1` → Release Package Deployment. Upload the new Core release ZIP, review preview/compatibility/migration warnings, then deploy. A verified pre-deployment backup and release snapshot are created first; health-check failures restore previous code automatically. For a non-destructive in-place repair/update preserving data, use **Overwrite Repair & Update** (`REPAIR AND UPDATE`, verified `pre_repair` backup). Use **Clean Reset** only when a full destructive rebuild is explicitly intended (`CLEAN RESET ALL DATA`, verified `pre_reset` backup, protected uploads/secrets preserved). See `DEPLOYMENT.md` §6.

**Manual fallback:**
1. Take a backup (Admin → Database Health, or `mysqldump` / copy the SQLite file).
2. Upload the new files **over** the existing install (do not delete `config/`, `uploads/`, or the database).
3. Reload the site — migrations apply automatically.
4. Sign in and verify dashboards, payments, and branding.

## Troubleshooting
| Symptom | Fix |
| :--- | :--- |
| Redirect loop to HTTPS on localhost | Local hosts are excluded in `.htaccess`; clear browser HSTS if needed |
| Blank page after upload | Check PHP version and `error_log`; ensure `display_errors` stays Off in production |
| Setup says not writable | `chmod 755` on `config`, `uploads`, `backups` (or ownership to the web user) |
| Existing database blocks fresh install | If the installation is not linked yet, use **Safe Repair** on `/setup` (verified existing admin credentials, additive repair only, verified backup) or **Recover & Link** when only config/lock files are missing. If already installed, sign in as platform administrator and use `/setup?force=1` for Overwrite Repair & Update, Clean Reset or package deployment; never drop production tables manually without a verified backup |
| 403 on `/api/...` | Confirm `mod_rewrite` / LiteSpeed rewrite is enabled |
| WhatsApp QR unavailable | Use Meta Cloud API, or install the optional `whatsapp-bridge` |

See also: `DEPLOYMENT.md`, `HOSTING.md`.
