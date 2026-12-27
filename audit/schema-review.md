# OxyFit Database & Schema Review — v2.0.0

**Date:** 2026-12-27  
**Scope:** `schema.sql`, `includes/migrations.php`, SQLite audit copy `/tmp/oxyfit_schema_review.sqlite` migrated from a copy of the local database, plus schema/code consistency inspection.

## Schema/migration state
- MySQL schema defines the core platform tables in `schema.sql`; callable/idempotent migrations in `includes/migrations.php` add missing tables, columns, indexes and role/CRM migrations for both SQLite and MySQL drivers.
- New module tables added: `tenant_subscriptions`, `tenant_subscription_history`, `api_refresh_tokens`, `api_devices`, `pt_trainer_profiles`, `member_bmi_record_audit`, `member_bmi_goals`, plus supporting PT/dynamic-forms/support-attachment tables/indexes already represented in `schema.sql`/migrations.
- Tenant branding overrides stored in additive `institutions.brandingConfigJson` column (whitelisted keys only; legacy institution columns synchronised for `inst_default`). RBAC migration maps canonical roles/aliases, retires custom roles safely and prunes obsolete `captcha_*` config rows without touching customer records.
- New helper `oxyfitMigrateAddPerformanceIndexes($pdo, $driver)` adds missing indexes idempotently:
  - SQLite: `CREATE [UNIQUE] INDEX IF NOT EXISTS ...`
  - MySQL: checks `SHOW INDEX` then `ALTER TABLE ... ADD [UNIQUE] INDEX ...`
  - Per-table errors are logged and do not abort unrelated migrations.
- Destructive schema operations were avoided; no customer tables/columns were dropped. Existing data on the audit copy was preserved; obsolete `captcha_*` config rows are intentionally pruned. Permanent migration test `tests/test_migration_rbac.php` passes 26/0.

## Schema inspection on migrated copy
- Database: `/tmp/oxyfit_schema_review.sqlite` (copy of local DB, migrated by current code).
- `PRAGMA integrity_check`: **ok**.
- Tables present: **79** (includes runtime/support/API/forms/PT/BMI/subscription tables).
- Code-to-schema consistency check (`inspectSchemaAgainstCodebase()`): `missingTables=[]`, `missingColumns=[]`, `needsMigration=false`.
- Final isolated demo DB (`demo.sqlite`) check: 79 tables, no missing schema objects, zero orphan/duplicate records; six role accounts and relationally consistent demo records (60 records/12 categories).
- Orphan/integrity checks: 0 orphans for tenant/branch/user/form/subscription/API/support relationships; duplicate checks: 0.
- Note: no DB-level foreign key constraints are declared; integrity is enforced by application services and migration/audit checks.

## Index review
- Added/missing indexes for high-traffic lookups:
  - `api_refresh_tokens(userId, expiresAt)`, `api_refresh_tokens(tokenHash)` (+ unique token hash)
  - `api_devices(userId, deviceId)` unique
  - `tenant_subscriptions(institutionId, status)`, `tenant_subscription_history(subscriptionId, createdAt)`
  - `pt_trainer_profiles(institutionId, trainerId)` unique
  - `member_bmi_record_audit(institutionId, recordId, createdAt)`, `member_bmi_goals(institutionId, studentId, status)`
  - dynamic forms versions/submissions/events, PT availability/history/plans/sessions/audit, support ticket attachments.
- Migrations remain additive and reversible at application level (restore backup or rollback code; no destructive SQL required for this release).

## Backup/rollback evidence
- Pre-change project backup retained outside webroot:
  - `/private/var/folders/1c/kn3qmd4j1x7cx8_s2z7wcd580000gn/T/opencode/oxyfit_pre_platform_20261226_220934/`
    - `oxyfit_project.tar.gz` (project snapshot)
    - `oxyfit_manager.sqlite` (DB copy)
    - `oxyfit_git_20261226_220934.bundle` (git history bundle)
- Release archives built with `scripts/package-release.sh` (`oxyfit-core`, `oxyfit-public`, `oxyfit-docs`, `oxyfit-legal` zips) are excluded from git and not web-served.
- Recommended production backup before deploy: provider snapshot + verified restore test + file backup of `config/`/`uploads/`/`backups/`.

## Residual recommendations
- Schedule regular DB backups and integrity checks; keep DB user least-privileged.
- If strict referential integrity is desired, add FKs in a future planned migration after cleaning any legacy rows (requires careful MySQL/SQLite compatibility testing).
- Monitor slow queries after large tenant growth; current indexes target tenant/branch/member/date and token lookups.
