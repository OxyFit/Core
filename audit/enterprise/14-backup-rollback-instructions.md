# Deliverable 14 — Backup & Rollback Instructions

## Safety rules

- Never delete/recreate a production database for upgrades.
- All enterprise changes are additive (new tables/columns/indexes/rows only); no existing accounts, passwords, sessions, data, invoices, payroll or audit rows are dropped or rewritten.
- Never overwrite brand assets (`assets/brandkit`, source-only Brandkit preserved).
- Never commit runtime secrets/database files (`config/database.php`, `config/app_key.php`, `config/installed.lock`, `config/.bootstrap_credentials.json`, `config/local_dev_password.txt`, `config/deployment.lock`, `*.sqlite`, `.bootstrap_credentials.json`, `.oxyfit-deployment/`).
- Test upgrades on an isolated copy of the database/files before production.
- Do not push to the legacy `sumit-kumawat/oxyfit` remote; push only exact OxyFit mirrors (`Core`, `WWW`, `Docs`, `Legal`, `Branding`).

## Step 1 — Verified pre-deployment backup

1. Schedule a maintenance window or ensure writes are understood; for MySQL/MariaDB use a consistent dump:
   ```bash
   mysqldump --single-transaction --routines --triggers --events \
     -h "$DB_HOST" -u "$DB_USER" -p "$DB_NAME" > "backup_oxyfit_$(date +%Y%m%d_%H%M%S).sql"
   ```
2. For SQLite, create a consistent copy while writes are paused or use SQLite backup:
   ```bash
   sqlite3 /path/to/oxyfit_manager.sqlite ".backup '/secure/backups/oxyfit_$(date +%Y%m%d_%H%M%S).sqlite'"
   ```
3. Copy protected config/secrets and `uploads/` to an off-webroot backup location (restrict permissions; do not place under webroot).
4. Generate SHA-256 checksums and record file sizes; verify the dump/SQLite integrity (e.g. `gzip -t`, `sqlite3 file "PRAGMA integrity_check;"`) and restore-test into a temporary database on a staging host.
5. Do not continue if backup verification fails. The built-in deployment engine performs its own verified pre-deployment backup and refuses to proceed if verification fails.

## Step 2 — Deploy code and additive migration

1. Deploy the updated application code (Core release ZIP or Git deploy) without overwriting runtime `config/` secrets or `uploads/`.
2. Release/clear any `config/deployment.lock` only after confirming status; auto-migrations are suppressed while that lock exists.
3. Run migrations via the normal application bootstrap (`getDB()` / `runDatabaseMigrations()` / safe deployment engine), or let the first request run them. The enterprise migration is idempotent and only adds tables/columns/indexes/policy module keys.
4. Post-deploy smoke checks:
   - `/` returns 200 and assets load.
   - `/api/public/system-info` returns 200 with UTC timestamp.
   - Login works for Administrator and a non-admin role; existing sessions/accounts preserved.
   - Enterprise workspace opens, CRM/PT/payroll/invoice/audit routes respond with expected permissions.
   - Create a test record in a non-production tenant or use staging to verify writes; check audit log rows.

## Step 3 — Rollback

### Code-only rollback (preferred; keeps database)

Because the migration is additive and old code ignores new tables/columns, roll back application files/release to the previous verified release while leaving the database intact. The deployment engine supports restoring the previous release snapshot (code only, never the database) and health-checks it; if unhealthy it reverts automatically. For manual rollback:

1. Stop or drain writes if needed.
2. Restore the previous release code snapshot (do not delete existing `uploads/`, config secrets, or database).
3. Clear caches/OPcache; release deployment lock after confirming health.
4. Verify login, dashboards, existing data and invoices. New tables/columns can remain harmlessly in place; dropping them is unnecessary and risky.

### Database restore (only if data corruption occurred and explicitly authorised)

Prefer the deployment engine’s protected restore flow: platform administrator step-up authentication + exact confirmation phrase `RESTORE VERIFIED BACKUP`; it verifies the backup, creates/verifies a `pre_restore` safety backup, restores the database, re-verifies integrity/row counts and audit logs the action. Never restore automatically during deployment rollback because newer customer transactions may exist — review with an authorised decision first.

Manual emergency restore on a staging-verified backup (last resort, after quarantining a safety copy of current data):
```bash
# Example MySQL/MariaDB (ensure app writes stopped)
mysql -h "$DB_HOST" -u "$DB_USER" -p "$DB_NAME" < backup_oxyfit_YYYYMMDD_HHMMSS.sql
```
Or for SQLite, stop writes and replace the live file with the verified backup copy after saving the current file to quarantine.

After restore: verify integrity, accounts/passwords/sessions, invoices/payroll/audit, then resume operations; record the incident and recovery actions.

## Step 4 — Packaging & release hygiene

- Rebuild the combined workspace archive `/Users/sumit.kumawat/Downloads/Oxyfit_SaaS.zip` excluding `node_modules`, `.git`, `.agents`, `.DS_Store`, runtime secrets/database artifacts/uploads content/backups and `*.zip` (plus the four project archives via `scripts/package-release.sh`).
- Verify archive contents do not include `config/database.php`, `config/app_key.php`, installed locks, credentials, `.sqlite`, `.env`, or runtime `.oxyfit-deployment`.
- Verify `git status` has no unintended secrets/runtime artifacts and push only to exact OxyFit mirrors.

## Existing deployment references

- `DEPLOYMENT.md` — deployment engine, locks, backup verification, restore/rollback and failure recovery.
- `audit/delivery-2.1.0.md` — previous release verification and rollback notes.
- `config/deployment.lock` / `.oxyfit-deployment/` — runtime deployment state (never committed).
