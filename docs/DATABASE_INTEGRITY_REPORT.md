# Database Integrity Report

**Date:** 2027-01-02
**Scope:** the existing OxyFit schema (SQLite, MySQL 8, MariaDB 10.6): entity map, relationships, orphans, duplicates, index coverage, type consistency, unused tables, and the migration added in this pass.
**Environment:** local development only. The workspace database was never written: every check ran on a read-only copy (`sqlite3 "file:oxyfit_manager.sqlite?mode=ro" ".backup"`) or on disposable MySQL/MariaDB test databases with synthetic data. No production system was touched. No table was dropped, truncated, reset or recreated, and no row was deleted.

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## 1. Baseline (database copy)

| Measure | Value |
|---|---|
| Tables | 176 (35 non-empty) |
| Indexes | 359 |
| Rows | 10,231 (largest: `audit_logs` 8,413, `activity_logs` 1,645, `config` 33) |
| `PRAGMA integrity_check` | ok |
| Declared foreign keys | 0 (all parent links are implicit; see section 2) |
| Tables without a primary key | none |

The local database is a development database with few business rows (for example `students` 0, `financials` 0, `enquiries` 5). An empty table is therefore **not** treated as evidence that a table is unused; usage was established from code (section 6).

## 2. Entity map (summary)

Every business table carries `institutionId` (tenant) and almost all carry `branchId`. The schema declares **no FOREIGN KEY constraints** on any engine; relationships are enforced by application code. Parents are matched by either key the application stores:

| Parent | Matched by | Main children |
|---|---|---|
| `institutions` | `id` | every table (`institutionId`) |
| `branches` | `id` or `code` | `students`, `users`, `user_branches`, finance, PT, CRM, attendance |
| `students` (members) | `id` or `studentId` | `financials`, `attendance`, `membership_events`, `batch_members`, `payment_orders`, `pt_assignments`, `enquiries.convertedStudentId` |
| `users` | `id` | `user_branches`, `pt_assignments.trainerId`, `crm_*` owners, `audit_logs.actorUserId` |
| `enquiries` | `id` or `enquiryId` | `enquiry_activities`, `crm_followups`, `crm_conversions` |
| `pt_assignments` / `pt_client_invoices` | `id` | `pt_sessions`, `pt_invoice_items`, `pt_payments` |
| `customer_invoices` | `id` | items, payments, adjustments |
| `payment_orders` | `id` | `payment_refunds` |

There is no `memberships` table: membership state lives on `students` plus `membership_events`.

### DB-01 — No declared foreign keys
- **Status:** IDENTIFIED — NOT FIXED
- **Evidence:** `PRAGMA foreign_key_list` is empty for all 176 tables; `INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS` is empty on MySQL/MariaDB.
- **Why not fixed:** the application matches parents by two alternative keys (for example `students.id` **or** `students.studentId`), which a single FOREIGN KEY cannot express. Adding constraints would require normalising stored keys first, and existing orphan rows (DB-02) would make `ALTER TABLE … ADD FOREIGN KEY` fail on MySQL. That is a data-changing migration and needs owner approval and a backup-first maintenance window.
- **Mitigation shipped:** the read-only integrity report (section 5) checks 27 relationships with the application's own matching rules and can run on any copy.

## 3. Orphans and duplicates (database copy)

### DB-02 — Orphan rows
- **Status:** IDENTIFIED — NOT FIXED (reported, not deleted)
- **Evidence** (`php tools/db/integrity_report.php --sqlite=<copy>`):
  - `batch_members.studentId`: 5 rows (`demo_9582d4d9_bm_1` … `_5`). The demo members were removed and their batch rows were left behind.
  - `payment_orders.studentId`: 1 row (`ord_25a05e15f80405a9`, status `failed`, `studentId = 'sumit'`).
  - The other 25 relationships are clean.
- **Why not fixed:** deleting rows is destructive and was not authorised. The failed payment order is a payment record and should be kept for audit. Recommended owner action: remove the 5 demo `batch_members` rows through the Demo Data tool's cleanup, or in a backed-up maintenance run.

### DB-03 — Duplicate natural keys
- **Status:** NOT APPLICABLE (none found)
- **Evidence:** 0 duplicate groups for student phone or `studentId` per tenant, enquiry phone per tenant, username, receipt number per tenant, customer invoice number per tenant, payment `transactionRef` per tenant and branch code per tenant.

## 4. Index coverage

### DB-04 — Busy tenant/date queries had no supporting index
- **Status:** FIXED AND VERIFIED
- **Problem:** the busiest list and history queries filter by `institutionId` and sort by date. The affected tables include `audit_logs` (8,413 rows on the copy), `activity_logs`, `notifications`, `expenses`, `staff_salaries`, `financial_ledger`, `payment_orders`, `support_tickets`, `pending_admissions`, `training_schedules`, `job_queue`, `email_logs`, `whatsapp_logs` and `belt_exams`. None had a secondary index on those columns, so every such query scanned the whole table.
- **Implementation:** 31 additive indexes, declared once in `oxyfitTenantHotPathIndexes()` (`includes/migrations.php`). They are applied as the last step of the existing idempotent schema sync, `runDatabaseMigrations()`, after the enterprise tables exist. That sync runs in two places:
  1. on the first request after any code change, through the existing migration fingerprint in `includes/db.php`;
  2. in the deployment engine, through the existing catalog entry `2026_12_29_0002_baseline_schema_sync`.

  A separate catalog entry was tried and then removed. The deployment engine treats any pending non-bootstrap entry as "upgrade available", so a complete existing installation would have been misreported (`test_deployment_engine.php` caught it with 5 failures). The baseline sync already delivers the indexes, so the catalog is unchanged.
- **Shared helpers:** `oxyfitEnsureIndexes()` is the existing idempotent routine, extracted so both paths use it:
  - SQLite: `CREATE INDEX IF NOT EXISTS`;
  - MySQL/MariaDB: `SHOW INDEX` and then `ALTER TABLE … ADD INDEX`.

  It now skips tables or columns an installation does not have. `oxyfitMissingIndexes()` verifies the result.
- **Index list** (table: columns):

| Table | Index | Columns |
|---|---|---|
| `audit_logs` | `idx_audit_logs_inst_created` | institutionId, createdAt |
| `audit_logs` | `idx_audit_logs_inst_module` | institutionId, module, createdAt |
| `activity_logs` | `idx_activity_logs_inst` | institutionId, branchId |
| `notifications` | `idx_notifications_inst_created` | institutionId, createdAt |
| `expenses` | `idx_expenses_scope_date` | institutionId, branchId, date |
| `staff_salaries` | `idx_staff_salaries_scope_created` | institutionId, branchId, createdAt |
| `staff_salaries` | `idx_staff_salaries_invoice` | institutionId, invoiceId |
| `financial_ledger` | `idx_financial_ledger_scope_date` | institutionId, branchId, txnDate |
| `financials` | `idx_financials_student` | institutionId, studentId, createdAt |
| `payment_orders` | `idx_payment_orders_student` | institutionId, studentId, createdAt |
| `payment_orders` | `idx_payment_orders_txnref` | institutionId, transactionRef |
| `payment_orders` | `idx_payment_orders_status` | institutionId, status, createdAt |
| `pending_admissions` | `idx_pending_admissions_scope` | institutionId, branchId, createdAt |
| `pending_admissions` | `idx_pending_admissions_status` | institutionId, status |
| `support_tickets` | `idx_support_tickets_inst_created` | institutionId, createdAt |
| `support_tickets` | `idx_support_tickets_user` | institutionId, userId, createdAt |
| `support_tickets` | `idx_support_tickets_student` | institutionId, studentId |
| `training_schedules` | `idx_training_schedules_scope` | institutionId, branchId |
| `pt_sessions` | `idx_pt_sessions_assignment` | institutionId, assignmentId |
| `pt_sessions` | `idx_pt_sessions_branch_date` | institutionId, branchId, sessionDate |
| `batch_members` | `idx_batch_members_student` | institutionId, studentId |
| `belt_exams` | `idx_belt_exams_student` | institutionId, studentId, createdAt |
| `belt_exams` | `idx_belt_exams_status` | institutionId, status, createdAt |
| `customer_invoices` | `idx_customer_invoices_scope` | institutionId, branchId, createdAt |
| `customer_invoices` | `idx_customer_invoices_customer` | institutionId, customerId |
| `job_queue` | `idx_job_queue_inst_status` | institutionId, status, createdAt |
| `email_logs` | `idx_email_logs_inst_time` | institutionId, timestamp |
| `whatsapp_logs` | `idx_whatsapp_logs_inst_created` | institutionId, createdAt |
| `users` | `idx_users_staff` | institutionId, staffId |
| `sessions` | `idx_sessions_expires` | expiresAt |
| `enquiry_activities` | `idx_enquiry_activities_inst_created` | institutionId, createdAt |

- **MySQL key length:** every indexed column is a short `VARCHAR` (at most 200 characters), so each composite index stays under InnoDB's 3,072-byte limit with `utf8mb4`. No `TEXT` column is indexed.
- **Tests:** `tests/test_db_integrity.php` (section 7).
- **Result:** every index is created on SQLite, MySQL 8.0.46 and MariaDB 10.6.28. The query planner uses `idx_audit_logs_inst_*` for the tenant audit list, `idx_payment_orders_txnref` for payment reference lookups and `idx_financials_student` for member receipt history on all three engines.

### Rollback and recovery for DB-04
Indexes change no data, so no row recovery is needed. Automatic deployment never drops an index: `oxyfitDeploymentDestructiveSqlReason()` refuses `DROP`. If an index has to be removed, an administrator can do it in an authorised maintenance run after taking a backup:
- SQLite: `DROP INDEX IF EXISTS <name>;`
- MySQL/MariaDB: `ALTER TABLE <table> DROP INDEX <name>;`

A code-only rollback to 2.2.0 should keep working on the upgraded schema, because no table or column changed; only indexes were added. This was not exercised in this pass.

## 5. Read-only integrity report (new)

### DB-05 — No repeatable way to check relationships and duplicates
- **Status:** FIXED AND VERIFIED
- **Implementation:**
  - `includes/services/db_integrity.php` provides `oxyfitIntegrityReport(PDO)`, which reports:
    - row counts;
    - the declared foreign-key count;
    - tables without a primary key;
    - 27 implicit relationships, checked with the application's dual-key matching and the same-tenant rule;
    - 8 per-tenant natural keys checked for duplicates;
    - hot-path indexes that are missing.
  - It issues `SELECT`, `PRAGMA` and `INFORMATION_SCHEMA` queries only.
  - CLI: `php tools/db/integrity_report.php --sqlite=<file> [--json]`, or `--mysql` with the `DB_*` environment variables.
  - The CLI refuses to run over HTTP, and `tools/` is also denied by `.htaccess`. SQLite files open with the read-only flag plus `PRAGMA query_only`; MySQL/MariaDB runs inside a `READ ONLY` transaction that is rolled back.
  - Exit code is 0 when clean, 1 when problems are found and 2 on error.
- **Verification:**
  - The copy's SHA-256 was identical before and after the report.
  - The test suite also checks that the report changes no table and that the CLI leaves the file byte-identical.

## 6. Unused and write-only tables

### DB-06 — Tables with no application reads
- **Status:** IDENTIFIED — NOT FIXED (kept)
- **Evidence** (all `.php` outside schema definitions and tests):

| Table | Finding |
|---|---|
| `rbac_policy_history` | created, never read or written |
| `facilities` | created; only named in the Danger Zone wipe list |
| `email_identities` | created and seeded; not read by any route |
| `audit_exports`, `user_role_history`, `class_pack_ledger`, `coupon_batches`, `dynamic_form_submission_events` | written, never listed (audit or ledger sinks) |

- **Why kept:** removing a table is destructive. The write-only tables are audit trails that an export or support request may need. Dropping the three unused tables requires owner approval and a backup.

## 7. Type consistency

### DB-07 — Money stored as floating point on SQLite, mixed precision on MySQL
- **Status:** IDENTIFIED — NOT FIXED
- **Evidence:**
  - SQLite money columns are `REAL`.
  - In `schema.sql`, `financials.amount` is `DECIMAL(10,2)` and `financial_ledger.amount` is `DECIMAL(12,2)`; enterprise tables use `DECIMAL(14,2)`.
  - Timestamps are `TEXT`/`VARCHAR` (ISO-8601 strings) everywhere.
- **Why not fixed:** changing column types rewrites every row and can round stored values. It needs a reviewed, backed-up migration with value-by-value verification and owner approval.

## 8. Migration safety: records preserved

`tests/test_db_integrity.php` runs on each engine:
1. **Fresh schema:** a fresh schema with representative rows in two tenants, plus one planted orphan and one planted duplicate. The new indexes are removed first to simulate an installation that predates them.
2. **Deployment baseline sync:** the deployment engine's baseline sync entry runs twice. Every index exists, and every row in every table is byte-identical, measured as a per-table row count plus a SHA-256 over all rows.
3. **Request-time re-sync:** running the request-time sync again changes no row and keeps the indexes.
4. **Integrity report:** the report finds exactly the planted problems, does not flag the other tenant's identical phone, and writes nothing.
5. **Real database copy (SQLite):**
   - the full upgrade (`runDatabaseMigrations`, then the deployment baseline sync twice) runs on a scratch copy of the copy;
   - all 10,231 original rows in all 176 original tables are unchanged in their original columns;
   - all 31 indexes exist and `integrity_check` is ok;
   - the source copy stays byte-identical.

### DB-08 — Upgrade re-stamped `updatedAt` on unchanged rows
- **Status:** FIXED AND VERIFIED
- **Problem:** each request-time sync rewrote `updatedAt` on the built-in ROOT and ADMIN accounts and on every `email_identities` row, even when nothing had changed. Step 5 caught it on the database copy, where `users` and `email_identities` were the only tables that differed. "Last modified" history was therefore wrong after every deploy.
- **Root cause:** the normalisation `UPDATE`s in `includes/provisioning.php` and `seedDefaultSystemData()` in `includes/migrations.php` had no "only if different" condition.
- **Implementation:** each `UPDATE` now runs only when a normalised value actually differs (`COALESCE(col, '') <> ?` guards), so the security normalisation still applies whenever it is needed.
- **Result:** the database copy is byte-identical in its original columns after the full upgrade.

| Engine | Result |
|---|---|
| SQLite 3.55 | 26 passed, 0 failed (includes the database-copy upgrade) |
| MySQL 8.0.46 | 19 passed, 0 failed |
| MariaDB 10.6.28 | 19 passed, 0 failed |
