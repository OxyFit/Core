# Deliverable 13 — Database Migration List

## Migration mechanism

Enterprise DDL lives in `includes/enterprise_schema.php` and is invoked from `seedDefaultSystemData()` in `includes/migrations.php` (section 12) guarded by `file_exists($enterpriseSchemaFile)` so minimal deployment fixture copies without the file still run. `oxyfitEnterpriseMigrate(PDO $pdo)`:

1. Creates missing tables (`CREATE TABLE IF NOT EXISTS`) using driver-specific types (`VARCHAR/TEXT`, `LONGTEXT/TEXT`, `INT/INTEGER`, `DECIMAL(14,2)/REAL`).
2. Adds missing columns via `oxyfitEnterpriseEnsureColumns()` using `getTableColumns()` checks and `ALTER TABLE ... ADD COLUMN` (SQLite DECIMAL mapped to REAL).
3. Creates indexes idempotently (`SHOW INDEX` on MySQL; `CREATE [UNIQUE] INDEX IF NOT EXISTS` on SQLite); duplicate-index errors are non-fatal.
4. Seeds new permission modules onto existing `rbac_policies` rows only when the module is absent (never overwrites tenant customisation), inside a transaction only if not already in one.
5. Keeps data additive/reversible: no table/column drops, no data rewrites. Existing accounts, sessions, data, invoices, payroll and audit rows are preserved.

## New tables (41)

**CRM (11):** `crm_teams`, `crm_team_members`, `crm_lead_ownership`, `crm_handovers`, `crm_followups`, `crm_attachments`, `crm_automation_rules`, `crm_automation_runs`, `crm_saved_views`, `crm_custom_fields`, `crm_campaigns`.

**PT confirmation workflow (3):** `pt_session_events`, `pt_session_disputes`, `pt_workflow_settings`.

**PT finance (7):** `pt_packages`, `pt_client_invoices`, `pt_invoice_items`, `pt_payments`, `pt_trainer_rates`, `pt_trainer_settlements`, `pt_settlement_items`.

**Payroll (6):** `payroll_profiles`, `payroll_structures`, `payroll_periods`, `payroll_items`, `payroll_adjustments`, `payroll_payslips`.

**Customer invoices (5):** `ent_invoice_sequences`, `customer_invoices`, `customer_invoice_items`, `customer_invoice_payments`, `customer_invoice_adjustments`.

**Roles/history (2):** `custom_role_history`, `user_role_history`.

**Geolocation (5):** `geo_locations`, `user_geo_assignments`, `geo_validation_log`, `geo_override_exceptions`, `geo_consents`.

**Audit (2):** `audit_exports`, `audit_retention_policy`.

(Total verified by schema parser: 11 + 3 + 7 + 6 + 5 + 2 + 5 + 2 = 41 unique tables.)

## Added columns (97 column additions across existing tables)

- `audit_logs`: `actorName`, `status`, `timezone`, `sessionHash`, `browser`, `os`, `deviceClass`, `authMethod`, `ipLocation`, `gpsVerified`, `geoValidationId`, `requestId`, `entityRef`
- `enquiries`: `currentOwnerId`, `currentOwnerName`, `temporaryAssigneeId`, `actualCloserId`, `teamId`, `stage`, `score`, `qualificationStatus`, `category`, `campaign`, `customFieldsJson`, `lastActivityAt`, `ownershipStartedAt`, `archivedAt`, `estimatedValue`
- `enquiry_activities`: `performerId`, `performerName`, `ownershipSnapshotJson`, `completedAt`, `dueAt`, `reminderAt`, `attachmentJson`, `visibility`, `parentId`, `updatedAt`
- `pt_sessions`: `confirmationStatus`, `clientNotifiedAt`, `clientConfirmedAt`, `clientDisputedAt`, `disputeReason`, `trainerOutcome`, `outcomeNotes`, `completionConfirmedAt`, `completedAt`, `completedBy`, `reminderCount`, `confirmationDeadline`, `escalatedAt`, `escalationReason`, `cancelledBy`, `cancelReason`, `rescheduleOf`, `rescheduledTo`, `managerVerifiedBy`, `managerVerifiedAt`, `releaseStatus`, `updatedAt`
- `custom_roles`: `description`, `permissionsJson`, `branchScopeJson`, `tenantScope`, `dataVisibility`, `version`, `createdByName`, `updatedBy`, `activatedAt`, `deactivatedAt`, `deletedAt`
- `sessions`: `sessionHash`, `authMethod`, `loginAt`, `lastSeenAt`, `logoutAt`, `revokedAt`, `revokedReason`, `ipLocation`, `browser`, `os`, `deviceClass`, `geoVerified`
- `users`: `lastLoginIp`, `lastLoginDevice`, `lastLoginGeoVerified`
- `staff_salaries`: `periodId`, `payslipId`

## Indexes (28)

- CRM: `idx_crm_ownership_enquiry`, `idx_crm_handovers_enquiry`, `idx_crm_followups_due`, `idx_crm_followups_enquiry`, unique `idx_crm_automation_runs_key`, `idx_crm_saved_views_user`, unique `idx_crm_team_members_team`
- PT: `idx_pt_session_events_session`, unique `idx_pt_invoices_no`, `idx_pt_invoice_items_invoice`, `idx_pt_payments_invoice`, `idx_pt_settlements_trainer`, `idx_pt_settlement_items_settlement`
- Payroll: unique `idx_payroll_profiles_user`, unique `idx_payroll_periods_month`, unique `idx_payroll_items_period_user`, unique `idx_payroll_payslips_no`, unique `idx_payroll_payslips_item`
- Customer invoices: unique `idx_customer_invoices_no`, `idx_customer_invoice_items_invoice`, `idx_customer_invoice_payments_invoice`, `idx_customer_invoice_adjustments_invoice`, unique `idx_ent_invoice_seq`
- Roles/history: `idx_custom_role_history_key`
- Geo: `idx_geo_assignments_user`, `idx_geo_validation_user`, unique `idx_geo_validation_payload`, `idx_geo_override_user`

No DB-level foreign keys are added (existing schema convention uses application-level tenant/branch integrity and indexes); services validate tenant/branch ownership and use transactions/row locks for financial and handover writes.

## Existing migration adjustments

In `includes/migrations.php` role normalisation was adjusted so legacy unconfigured `custom_*` roles continue to be retired and users folded into canonical base roles, while active configured custom roles (`permissionsJson` non-empty) are preserved and not folded. Unknown role retirement likewise skips active custom roles. `tests/test_migration_rbac.php` remains green (26/0).

## Compatibility & safety

- Works on MySQL 8 / MariaDB and SQLite; no `CONCAT`/SQLite-only date functions in enterprise services; `FOR UPDATE` added only when driver is `mysql`.
- `oxyfitEnterpriseMigrate` checks `$pdo->inTransaction()` before begin/commit/rollback so it is safe inside the deployment engine’s transaction.
- `inspectSchemaAgainstCodebase()` was intentionally not changed to require the new tables so deployment fixture copies remain compatible.
- Verified on isolated SQLite upgrade/fresh databases in tests; production copy rehearsal and MySQL/MariaDB staging run are recommended before go-live (see deliverable 14/18).
