# Deployment Guide

## 1. Preconditions

- Verified pre-deployment backup of database, protected config/secrets and `uploads/` (see `docs/BACKUP_AND_ROLLBACK.md`). Do not proceed if verification fails.
- Staging rehearsal completed against a sanitized copy of production data, especially for MySQL/MariaDB upgrades.
- Runtime secrets/config are installed on the target and never taken from source control or ZIP archives: `config/database.php`, `config/app_key.php`, `config/installed.lock`, bootstrap credentials/local dev password, deployment lock and runtime database files.
- Target host configured with PHP 8.0+ (PHP 8.1+ recommended), PDO SQLite or MySQL/MariaDB, required PHP extensions, and HTTPS for geolocation/browser APIs.
- No mandatory Docker, Redis or continuous Node process is required.

## 2. Release artifacts

From the workspace:

```bash
./scripts/package-release.sh
```

This creates version-aligned project archives in the workspace:
- `oxyfit-core-2.1.0.zip` — Core SaaS application
- `oxyfit-public-2.1.0.zip` — public website
- `oxyfit-docs-2.1.0.zip` — documentation portal
- `oxyfit-legal-2.1.0.zip` — legal policy site

Ecosystem release metadata: `2026.12.27`. Combined workspace archive for internal transfer: `/Users/sumit.kumawat/Downloads/Oxyfit_SaaS.zip`, rebuilt excluding `.git`, `.agents`, `node_modules`, `.DS_Store`, runtime secrets/databases, deployment state, uploads content/backups and nested ZIPs.

## 3. Deployment steps

1. Place application code in the target release path without overwriting existing runtime config/secrets, `uploads/` content or backups.
2. Confirm no active/stale `config/deployment.lock` remains; release lock only after verifying deployment status. While locked, auto-migrations are suppressed.
3. Run migrations through normal application bootstrap (`getDB()`/`runDatabaseMigrations()`/safe deployment engine) or first request. Enterprise migrations are additive/idempotent and create missing tables/columns/indexes and seed absent permission modules without overwriting configuration.
4. Ensure writable storage for database (SQLite), logs, uploads and deployment state as appropriate; deny public access to `audit/`, `docs/`, `config/`, `uploads/` PHP execution and backup/runtime directories.
5. Smoke checks:
   - `GET /` returns 200 and assets load.
   - `GET /api/public/system-info` returns 200 with authoritative UTC timestamp/version.
   - Unauthenticated protected endpoints return 401.
   - Administrator and non-admin login work; existing accounts/passwords/sessions/data remain intact.
   - Enterprise Workspace opens and role-specific dashboard loads with live DB values.
   - Create/read test operations on staging or a non-production tenant; verify audit rows.
   - Customer invoice/payslip/PT PDF generation returns valid PDFs.
   - Downloads/exports restricted by role; Member/Staff/unknown-tenant isolation works.
6. Configure host scheduler/cron for operational processing (hosting-compatible, no long-running Node required):
   - PT confirmation deadlines/reminders/escalation (`POST /api/enterprise/pt/workflow/process-deadlines` via authenticated/system call or existing cron integration pattern in `api/cron.php`).
   - CRM due auto-return processing (`POST /api/enterprise/crm/returns/process`).
   - Audit retention pruning only if explicitly configured by root/Administrator with `immutable=0`; default policy is immutable/retained.
7. Configure SMTP, payment gateway, WhatsApp bridge, push/SMS and OIDC only with approved credentials/configuration. Without SMTP, invoice/payslip email routes return a clear configuration error; without WhatsApp integration, CRM WhatsApp activity is rejected.

## 4. Hosting/domain compatibility

- Public website (`www.oxyfit.org`), docs (`docs.oxyfit.org`), legal (`legal.oxyfit.org`) and Core SaaS/tenant hosts (`oxyfit.app`/`*.oxyfit.app`) are separated by central host policy/config.
- Unknown/malformed hosts are rejected; tenant selection is never trusted from request parameters.
- Ensure production hostnames and TLS certificates are configured in the host policy before exposing the app. Existing hosting/deployment documentation: `DEPLOYMENT.md`, `INSTALL.md`, `HOSTING.md`.

## 5. Post-deploy verification

- Run PHP syntax checks on deployed files if shell access is available.
- Run non-destructive health/auth smoke checks; do not run test suites against production DB.
- Verify cron execution logs, audit log visibility/restriction, backup schedule and lock state.
- Review geolocation consent notice and legal pages with qualified legal counsel before claiming compliance.

## 6. Rollback

See `docs/BACKUP_AND_ROLLBACK.md`. Code-only rollback to the previous verified release is preferred because schema additions are backward-compatible; do not drop new tables/columns during normal rollback. Database restore requires explicit authorization, verified backup and deployment-engine protected restore flow.

## 7. Repository release hygiene

- Never push to legacy `sumit-kumawat/oxyfit`; exact OxyFit mirrors only: Core, WWW, Docs, Legal, Branding.
- Keep Brand Kit source assets intact (19 files, five backgrounds).
- Keep version `2.1.0`/metadata `2026.12.27` unless a deliberate release version bump is authorized.
- Never commit runtime secrets or databases; `.gitignore` protects them.
