# Operations Runbook: Monitoring, Disaster Recovery and Incident Response

**Applies to:** OxyFit Core 2.1.0 and later. **Written:** 2026-12-31.

This runbook defines what the operator must monitor, the backup and recovery policy, and what to do when something fails. Sections marked *Policy* are requirements for the hosting operator; they are not things this release does by itself. Sections marked *Verified* state what was actually exercised, with the test that did it.

## 1. Monitoring endpoints (Verified: `tests/test_monitoring.php`, 20/20 on SQLite, MySQL 8.0.46, MariaDB 10.6.28)

| Endpoint | Access | Use |
|---|---|---|
| `GET /api/public/health` | Public | Uptime monitor / load balancer. `200 {"status":"ok"}` or `503 {"status":"down"}`; reports only `database` and `disk` as `ok`/`fail`. No version, driver, path or error text. Available during maintenance mode. |
| `GET /api/admin/operations-health` | ROOT session, or header `X-Monitor-Token: <OXYFIT_MONITOR_TOKEN>` | Detailed checks for alerting. Set `OXYFIT_MONITOR_TOKEN` to a random value of at least 24 characters in the server environment; a wrong or short token is refused. Tenant administrators are refused. |

`operations-health` returns `status` (worst of all checks) and twelve checks, each with `status` (`ok`/`warn`/`fail`), the measured `value` and its `rule`. Values are platform-wide counts and timestamps only: no personal data, message content, error text or credentials.

| Check | Warn | Fail | Data source |
|---|---|---|---|
| `database` | latency > 500 ms | query fails | `SELECT 1` |
| `schema` | migrations for this build not completed | n/a | `schema_migration_state` |
| `disk` | < 2 GB or < 10% free | < 500 MB or < 2% free | application volume |
| `php_errors` | any fatal error or unhandled exception in the last 256 KB of `error_log`, or no readable `error_log` | n/a | PHP `error_log` |
| `cron` | last run > 15 min ago | > 60 min ago or never | heartbeat written by `api/cron.php` |
| `jobs` | failed job in 24 h, or pending job overdue by 30 min | n/a | `job_queue` |
| `payments` | ≥ 10 failed orders in 24 h | webhook recording error in 24 h, or webhook stuck `processing` > 15 min | `payment_orders`, `payment_webhook_events` |
| `email` | any failed email in 24 h | n/a | `email_logs` |
| `whatsapp` | any failed message in 24 h | n/a | `whatsapp_logs` |
| `auth` | ≥ 20 failed sign-ins in 1 h | ≥ 100 in 1 h | `audit_logs` (`login_failed`) |
| `backups` | newest verified backup > 26 h old | > 72 h old or none | deployment-engine backup manifests |
| `tls` | certificate expires within 21 days, or `OXYFIT_HEALTH_TLS_HOST` not set | within 7 days or unreadable | live TLS handshake to `OXYFIT_HEALTH_TLS_HOST` |

### 1.1 Required set-up (*Policy*)

1. **Uptime monitor:** poll `https://<host>/api/public/health` every minute from outside the hosting network; alert after 2 consecutive failures.
2. **Operations monitor:** poll `operations-health` with `X-Monitor-Token` every 5 minutes. Page on `fail`; open a ticket on `warn` that persists for 30 minutes.
3. **Cron:** `* * * * * php /path/to/oxyfit/api/cron.php >> /path/to/logs/cron.log 2>&1` (CLI). Over HTTP, send the `X-Cron-Secret` header (never a query string).
4. **PHP error log:** set `error_log` to a file outside the web root, readable by PHP, rotated daily and kept 30 days. Keep `display_errors=Off` in production.
5. **TLS:** set `OXYFIT_HEALTH_TLS_HOST=<production hostname>`. Keep certificate auto-renewal (for example ACME) and an independent expiry alert.
6. **Logs must not contain secrets.** The application never logs passwords, tokens or gateway secrets. Do not enable web-server logging of request bodies or `Authorization` headers.

## 2. Backup and disaster-recovery policy (*Policy*)

| Item | Requirement |
|---|---|
| **RPO** (maximum data loss) | **24 hours** with daily full backups (minimum). **15 minutes** recommended for production on MySQL/MariaDB: enable binary logging (`log_bin`, `binlog_format=ROW`, `binlog_expire_logs_seconds` ≥ 7 days) and ship binlogs off-site every 15 minutes for point-in-time recovery. |
| **RTO** (maximum time to restore service) | **4 hours** for full restore onto standby infrastructure; **30 minutes** for code-only rollback. |
| Daily full backup | `mysqldump --single-transaction --routines --triggers --events` (MySQL/MariaDB) or `sqlite3 … ".backup …"` (SQLite), plus `uploads/` and protected `config/` (`database.php`, `app_key.php`, `installed.lock`). Taken off-peak. |
| Pre-change backup | Before every upgrade, restore and Danger Zone action. The deployment engine creates and verifies one automatically and refuses to proceed if verification fails. |
| Verification | SHA-256 manifest for every file. `gzip -t` on archives. Weekly automated restore into a scratch database with table row-count comparison. |
| Retention | Daily for 14 days, weekly for 8 weeks, monthly for 12 months. Keep financial and audit history for as long as Indian accounting and tax law requires (commonly 8 years for books of account; confirm with the company's accountant). Never prune backups as part of an application wipe. |
| Off-site copy | Within 24 hours, an encrypted copy (AES-256, key held outside the hosting account) goes to a different provider or region with object lock / immutability enabled. At least one copy must be unreachable with the web server's credentials. |
| Access | Backups contain personal and financial data. Restrict them to the operator role; log access. `app_key.php` must be backed up separately from the database dump, because it decrypts stored gateway and SMTP credentials. |
| Drills | Monthly restore drill on staging (procedure 4.2). Quarterly full DR exercise measured against RTO and RPO. Record the results. |

### 2.1 What was verified on 2026-12-31

| Drill | Engine | Result |
|---|---|---|
| `php scripts/verify_backup_restore.php` on this installation (backup, independent verification, tamper refusal, unauthorised-restore refusal, isolated restore, per-table and row-by-row comparison, upload and config hashes, live database untouched) | SQLite | 15/15 passed; live database SHA-256 unchanged before and after |
| `tests/test_backup_restore_db.php` (deployment-engine backup and protected restore) | SQLite, MySQL 8.0.46, MariaDB 10.6.28 | 16/16 on each |
| `tests/upgrade_rehearsal.php` (v2.1.0 → candidate): `mysqldump` backup with SHA-256 manifest, restore to a separate database, upgrade, code-only rollback, full restore and old release serving restored data | MySQL 8.0.46, MariaDB 10.6.28 | 43/43 on each; dump 0.2 s and restore 0.3–0.6 s for the rehearsal dataset (81 tables) |

The rehearsal dataset is small, so these timings do not predict restore time for a large production database. Measure the time of the first staging restore of production-sized data and confirm it fits the RTO.

## 3. Incident response

### 3.1 Severity

| Severity | Examples | Response |
|---|---|---|
| SEV-1 | Service down; data loss or corruption; suspected cross-tenant data exposure; payments recorded incorrectly; credential leak | Immediate; all hands; status page within 30 min |
| SEV-2 | Payments failing for one gateway; cron stopped; backups failing; sustained sign-in attack | Within 1 hour |
| SEV-3 | Email/WhatsApp failures; single-user issues; `warn` checks | Next business day |

### 3.2 First steps (every incident)

1. Open an incident record: time (UTC), reporter, symptom, severity, incident lead.
2. Capture `GET /api/admin/operations-health` output and the relevant `error_log` excerpt. Remove personal data and tokens before sharing.
3. **Do not** delete or edit audit logs, payment records, invoices or uploaded files to "clean up". Preserve evidence.
4. **Do not** run test suites, wipes or restores against production. Restores require explicit authorisation (procedure 4.3).

### 3.3 Playbooks by check

| Signal | Likely cause | Action |
|---|---|---|
| `health` 503 / `database: fail` | DB server down, credentials changed, connection limit | Check the DB service, `config/database.php` or environment, `max_connections`. Restart PHP-FPM after fixing. If data files are damaged, go to procedure 4.3. |
| `disk: warn/fail` | Logs, backups or uploads filling the volume | Rotate or compress logs; move old backups off-site (do not delete the only copy); grow the volume. A database cannot write on a full disk. |
| `schema: warn` after deploy | Migrations interrupted or deployment lock present | Check `config/deployment.lock` in the deployment console; never delete it blindly. Re-run migrations with `OXYFIT_FORCE_MIGRATIONS=1` for one request, or let the hourly re-validation run. Check `[DB Migration Error]` lines in the log. |
| `cron: fail` | Scheduler stopped, PHP CLI path changed | Run `php api/cron.php` manually and read its output; fix the crontab. Payment reconciliation, PT deadlines and message queues stop without cron. |
| `jobs: warn` | Failed email/automation jobs | Read `job_queue.lastError` as ROOT; fix the provider configuration; failed jobs are not retried automatically after `maxAttempts`. |
| `payments: fail` (webhook errors) | Recording failed after a verified webhook | The provider will retry. Check the error log `[PaymentWebhook]` line, fix the cause, then use reconciliation (or the provider dashboard's resend) so the payment is recorded once. Never mark payments paid by editing the database. |
| `payments: fail` (stuck `processing`) | Request died mid-processing | Check the PHP error log at that time. The next provider retry re-processes it; duplicate deliveries are recorded once. |
| `payments: warn` (failed orders) | Customer-side failures, gateway outage, wrong keys | Check the gateway status page and credential validation; disable the gateway if validation fails. |
| `email/whatsapp: warn` | SMTP auth failure, provider outage, template rejected | Test from the configuration screen; check SPF/DKIM; check Meta template status. |
| `auth: warn/fail` | Credential stuffing or brute force | Account lockout and geo policy apply automatically. Review `login_failed` audit rows for source IPs; block at the firewall or WAF; force password reset for targeted accounts; confirm no successful sign-ins from the same sources. |
| `backups: fail` | Backup job failing or storage full | Run a manual verified backup from the deployment console; fix storage; do not deploy until a verified backup exists. |
| `tls: warn/fail` | Renewal failing | Renew now; browser geolocation and secure cookies stop working on an expired certificate. |
| Suspected cross-tenant exposure | Authorisation defect | SEV-1. Preserve logs; identify affected tenants from audit rows; disable the affected endpoint or module; notify the affected customers and meet the legal notification duties (see the privacy policy and the Digital Personal Data Protection Act 2023, with legal counsel). |

## 4. Procedures

### 4.1 Code-only rollback (preferred). Verified by the upgrade rehearsal.

1. Put the platform in maintenance mode, or drain writes.
2. Switch to the previous verified release code. Keep the database, `uploads/` and `config/`.
3. Clear OPcache (restart PHP-FPM).
4. Smoke check: `/api/public/health`, administrator and non-admin sign-in, member list, record one payment on a staging tenant.
5. Leave new tables and columns in place. The previous release ignores them (`v2.1.0` was verified signing in, reading members and recording a payment on the upgraded schema).

### 4.2 Restore drill (monthly, staging only)

1. Copy the latest backup and its manifest to staging; verify the SHA-256 checksums.
2. Restore into an empty staging database (`mysql staging_db < dump.sql`, or copy the SQLite file).
3. Compare table row counts with the manifest; sign in; open members, payments and invoices; generate one PDF.
4. Record the duration and the result. For SQLite, `php scripts/verify_backup_restore.php` automates steps 1–3.

### 4.3 Full database restore (production, authorised only)

1. A named authoriser approves in writing; record which backup and why. Transactions after the backup time will be lost unless binlogs are replayed.
2. Maintenance mode on; stop cron.
3. Take a fresh backup of the current (damaged) database and quarantine it. Never overwrite the only copy.
4. Prefer the deployment engine's protected restore: ROOT step-up authentication and the phrase `RESTORE VERIFIED BACKUP`. It verifies the backup, takes a pre-restore safety backup, restores, and re-verifies row counts.
5. Manual alternative: restore the dump into a **new** database, verify it, then point `config/database.php` at it.
6. Replay binlogs up to the incident time, if point-in-time recovery is configured.
7. Smoke checks (procedure 4.1, step 4). Reconcile payments with each gateway dashboard for the gap period. Maintenance mode off; cron on.
8. Write the post-incident review: timeline, root cause, data impact, corrective actions.

### 4.4 Post-incident review

Within 5 business days of any SEV-1 or SEV-2: timeline, detection gap, root cause, customer impact, and actions with owners and dates. Add a regression test where the cause was a code defect.
