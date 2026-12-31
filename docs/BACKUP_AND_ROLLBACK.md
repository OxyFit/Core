# Backup and Rollback Instructions

## 1. Safety rules

- Never delete or recreate a production database for upgrades.
- Enterprise schema changes are additive only (new tables/columns/indexes/rows); no existing accounts, passwords, sessions, invoices, payroll or audit rows are dropped or rewritten.
- Never overwrite official Brand Kit assets.
- Never commit or package runtime secrets/database files/backups/uploads content.
- Test migrations on a copy before production.
- Only push to exact OxyFit mirrors; never push to the legacy `sumit-kumawat/oxyfit` remote.
- Any destructive/restore action requires explicit authorization.

## 2. Verified pre-deployment backup

1. Choose a safe maintenance/understood-write window.
2. **MySQL/MariaDB** consistent dump:
   ```bash
   mysqldump --single-transaction --routines --triggers --events \
     -h "$DB_HOST" -u "$DB_USER" -p "$DB_NAME" \
     > "backup_oxyfit_$(date +%Y%m%d_%H%M%S).sql"
   ```
3. **SQLite** consistent backup (writes paused or SQLite backup API):
   ```bash
   sqlite3 /path/to/oxyfit_manager.sqlite \
     ".backup '/secure/backups/oxyfit_$(date +%Y%m%d_%H%M%S).sqlite'"
   ```
4. Copy protected config/secrets (`config/database.php`, `config/app_key.php`, `config/installed.lock`, bootstrap credentials as applicable) and `uploads/` to an off-webroot restricted location.
5. Generate SHA-256 checksums and file-size manifest. Verify:
   - dump/archive integrity (`gzip -t` if compressed);
   - SQLite `PRAGMA integrity_check;` / expected table/row counts;
   - restore into a temporary/staging database and smoke-query key tables (users, students, invoices, payroll, audit logs).
6. Do not deploy if backup verification fails. The built-in deployment engine also creates/verifies a pre-deployment backup and refuses to proceed on failure.

### Recovery drill (SQLite)

`php scripts/verify_backup_restore.php [--keep] [--json=report.json]` backs up the installation's database, configuration and uploads with the deployment engine into a temporary directory. It verifies the backup independently, checks that a tampered copy and an unauthorised restore are refused, then restores into an isolated directory. Every table's row count, the critical tables row by row, and every upload and configuration file hash are compared with the source. The source database is opened query-only and the drill's own audit writes go to a scratch file, so the live installation is not modified. It exits non-zero if any check fails. Result on 2026-12-31: 15 passed, 0 failed (`docs/FINAL_DELIVERY_REPORT.md` section 27). For MySQL/MariaDB, rehearse the ROOT backup and restore on a separate staging database.

## 3. Deploy and migrate

1. Deploy updated code without overwriting runtime config/secrets or `uploads/`.
2. Release any active deployment lock only after status verification; auto-migrations are suppressed while `config/deployment.lock` exists.
3. Run application bootstrap migration or safe deployment engine. `oxyfitEnterpriseMigrate()` adds missing enterprise tables/columns/indexes and seeds absent permission modules idempotently; preserves existing custom policies.
4. Verify health, login, existing data, dashboard/enterprise workspace, PDFs, permissions and audit logging (see `docs/DEPLOYMENT_GUIDE.md`).

## 4. Code-only rollback (preferred)

Because enterprise schema additions are additive and older code ignores new tables/columns:

1. Stop/drain writes if necessary.
2. Restore the previous verified release code snapshot. Do not delete `uploads/`, protected config/secrets, or the database.
3. Clear OPcache/application caches; preserve or release deployment lock per verified procedure.
4. Smoke-test login, data, existing invoices/payroll/audit and dashboards.
5. Leave new enterprise tables/columns/indexes in place; dropping them is unnecessary and risky. The deployment engine can restore the previous release snapshot (code only, not database) and health-check it, reverting automatically if unhealthy.

## 5. Database restore (only if corruption/loss and explicitly authorized)

Prefer the deployment engine's protected restore flow:
- requires platform administrator step-up authentication;
- requires exact confirmation phrase `RESTORE VERIFIED BACKUP`;
- verifies backup integrity, creates/verifies a `pre_restore` safety backup;
- restores database, re-verifies integrity/row counts and audit-logs the action.

Never restore automatically during normal deployment rollback because newer customer transactions may exist. Review with an authorized decision first.

Manual emergency restore (last resort, writes stopped, current data quarantined, staging-verified backup):

```bash
# MySQL/MariaDB example
mysql -h "$DB_HOST" -u "$DB_USER" -p "$DB_NAME" < backup_oxyfit_YYYYMMDD_HHMMSS.sql
```

For SQLite: stop writes, copy current live database to quarantine, restore verified backup file, verify permissions/integrity.

After restore: verify schema/integrity, accounts/passwords/sessions, invoices/payroll/finance/audit history, run smoke checks, resume operations and record incident/recovery actions.

## 6. Deployment lock and recovery

- `config/deployment.lock` prevents concurrent deployment/repair/reset runs and suppresses automatic migrations while present.
- Stale locks are never silently cleared; they surface as `recovery_required` for administrator review.
- Lock states/recovery handling are documented in `DEPLOYMENT.md`. Do not bypass the lock or drop data to clear a failed deployment.

### Maintenance mode during an upgrade

- Acquiring the deployment lock writes `config/maintenance.json`. While both files carry the same run id and the lock lease is unexpired, every non-ROOT API request receives `503` with `code: maintenance` and `Retry-After: 120`. Sign-in, sign-out, version/status endpoints and the deployment console stay available, and the cron job skips background work.
- Maintenance ends when the run releases the lock (success or failure). If the upgrade process dies, maintenance stops being honoured once the lock lease expires (30 minutes) or the file is older than 2 hours, so customers are not locked out indefinitely; the stale lock still surfaces as `recovery_required`.
- A finished run records the `cache` step (OPcache reset) and the `tenants` step (per-organisation branches, active administrators and message templates, with any issues listed).

### If an upgrade fails

1. Read the run's failure report in the deployment console (failed step, message, health results).
2. If the engine rolled back automatically, confirm the previous version is reported and run the smoke checks in section 4.
3. If it did not, restore the previous release snapshot from the console (code only). Restore the database only under section 5, from the run's verified `pre_deploy` backup, and only if the migration damaged data.
4. Do not delete `config/deployment.lock` by hand until the state above is confirmed; record the incident and recovery steps.

## 7. Packaging and release hygiene

- Rebuild combined archive `/Users/sumit.kumawat/Downloads/Oxyfit_SaaS.zip` excluding `node_modules`, `.git`, `.agents`, `.DS_Store`, runtime secrets/databases/deployment state, uploads content/backups, nested ZIPs.
- Run `./scripts/package-release.sh` for Core/Public/Docs/Legal archives.
- Verify archive contents contain no `config/database.php`, `config/app_key.php`, `config/installed.lock`, credentials, `.env`, `.sqlite`, deployment state or runtime uploads.
- Verify `git status` has no unintended secrets/artifacts and push only to exact OxyFit mirrors.
