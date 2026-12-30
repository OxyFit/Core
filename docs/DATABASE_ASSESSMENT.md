# Database Assessment

## 1. Engine and convention

- PDO supports **SQLite**, **MySQL 8** and **MariaDB**.
- Existing schema (`schema.sql` and migration/bootstrap layer) uses VARCHAR/TEXT IDs, JSON-in-TEXT for flexible metadata, timestamps stored as ISO-8601 strings, and application-enforced multi-tenant relationships (`institutionId`, `branchId`, user IDs).
- Existing schema has **77 base tables** and no DB-level `FOREIGN KEY` declarations; integrity is enforced in services/queries with tenant/branch predicates and transactions.
- Enterprise migration adds **41 tables**, **97 columns** across existing tables and **28 indexes** (including unique indexes) in `includes/enterprise_schema.php`.

## 2. Enterprise schema additions

### CRM (11 tables)
`crm_teams`, `crm_team_members`, `crm_lead_ownership`, `crm_handovers`, `crm_followups`, `crm_attachments`, `crm_automation_rules`, `crm_automation_runs`, `crm_saved_views`, `crm_custom_fields`, `crm_campaigns`.

Key extensions on existing lead tables:
- `enquiries`: owner/temporary assignee/actual closer/team, stage, score, qualification status, category, campaign, custom fields, last activity, ownership start, archive timestamp, estimated value.
- `enquiry_activities`: performer identity, ownership snapshot JSON, due/completed/reminder timestamps, attachment JSON, visibility, parent/update timestamps.

### PT workflow and finance (10 tables)
Workflow: `pt_session_events`, `pt_session_disputes`, `pt_workflow_settings`.
Finance: `pt_packages`, `pt_client_invoices`, `pt_invoice_items`, `pt_payments`, `pt_trainer_rates`, `pt_trainer_settlements`, `pt_settlement_items`.

`pt_sessions` extended with confirmation status and timestamps, disputes/outcome/escalation/cancellation/reschedule fields, manager verification and release status. `releaseStatus` supports trainer availability holding/release policy.

### Payroll (6 tables)
`payroll_profiles`, `payroll_structures`, `payroll_periods`, `payroll_items`, `payroll_adjustments`, `payroll_payslips`.
`staff_salaries` extended with optional `periodId`/`payslipId` linkage.

### Customer invoices (5 tables)
`ent_invoice_sequences`, `customer_invoices`, `customer_invoice_items`, `customer_invoice_payments`, `customer_invoice_adjustments`.

### Roles/history (2 tables)
`custom_role_history`, `user_role_history`.
`custom_roles` extended with description, permissions JSON, branch scope JSON, tenant scope, data visibility, version, actor/timestamps and soft lifecycle timestamps.

### Geo (5 tables)
`geo_locations`, `user_geo_assignments`, `geo_validation_log`, `geo_override_exceptions`, `geo_consents`.

### Audit/session metadata (2 tables + columns)
`audit_exports`, `audit_retention_policy`.
Columns added to `audit_logs`, `sessions`, and `users` for actor identity, status, timezone, session hash, browser/OS/device, auth method, IP location, GPS/geo validation ID, request ID, entity reference, login/logout/revocation metadata and last-login metadata.

## 3. Indexes and uniqueness

28 indexes include critical uniqueness/concurrency guards:
- CRM: ownership/enquiry, handovers/enquiry, follow-ups due/enquiry, unique automation action key, saved views user, unique team member.
- PT: session events, unique tenant invoice number, invoice items/payments, settlements by trainer, settlement items.
- Payroll: unique profile user, unique period/month/branch, unique period/user item, unique payslip number, unique payslip item.
- Customer invoices: unique tenant invoice number, item/payment/adjustment lookups, unique sequence key (tenant/legal entity/series).
- Roles: custom role history lookup.
- Geo: user assignments, validation log, unique payload hash (replay prevention), override lookup.

## 4. Migration process and safety

`oxyfitEnterpriseMigrate(PDO $pdo)`:
1. Creates missing tables with `CREATE TABLE IF NOT EXISTS` using driver-specific types.
2. Adds missing columns only after checking existing columns (`getTableColumns`).
3. Creates missing indexes idempotently (MySQL `SHOW INDEX` / SQLite `CREATE INDEX IF NOT EXISTS`); duplicate/conflicting index errors are logged non-fatally.
4. Seeds new permission module keys onto existing `rbac_policies` and fallback config matrix only when the module key is absent; never overwrites tenant customisation.
5. Uses a transaction if not already inside one; safe when called from deployment engine.
6. Performs no destructive drops or data rewrites. Existing accounts, passwords, sessions, invoices, payroll and audit rows are preserved.

The migration is wired through `includes/migrations.php` behind `file_exists` for `includes/enterprise_schema.php`. `inspectSchemaAgainstCodebase()` was not expanded to require the new tables, preserving compatibility with minimal deployment fixture copies and staged upgrades.

## 5. Integrity, concurrency and constraints

- Multi-tenant queries always constrain `institutionId`; branch-restricted roles additionally constrain `branchId`/scoped branch IDs. Cross-tenant IDs resolve as not found.
- Financial writes (invoice numbering/payments/refunds/adjustments/cancellations, PT invoice numbering/refunds, settlements, payroll calculation/payslip generation) use transactions and MySQL `FOR UPDATE` row locks where applicable; SQLite uses serialized transactions.
- Unique indexes prevent duplicate invoice/payslip numbers, duplicate payroll items/profiles, duplicate automation actions and replayed geo payloads.
- Application-level validation enforces valid customer/owner/trainer rates, non-negative finite amounts, bounds against overpayment/over-refund/over-adjustment, and allowed state transitions.
- Why no DB-level FKs were retrofitted: legacy schema has no FK convention and existing tenant/branch data may include legacy/orphan references; altering large legacy tables to add constraints is not additive on SQLite and could fail upgrades on MySQL. Application-level ownership checks plus indexes/unique keys are used; any future FK project should be staged with orphan cleanup and tested on a production copy.

## 6. Rollback characteristics

New tables/columns/indexes can remain harmlessly if rolling back to previous application code, because old code ignores them. Do not drop enterprise tables/columns during normal rollback. Database restore is only for corruption/authorised recovery and must follow `docs/BACKUP_AND_ROLLBACK.md`.
