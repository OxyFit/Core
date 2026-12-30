# RBAC Permission Matrix

## 1. Roles

| Key | Display | Default scope |
|---|---|---|
| `admin` | Administrator | Own tenant/organisation; branches, staff, finance, RBAC, audit |
| `global_manager` | Global Manager | Tenant-wide operational management/finance operations/approvals/audit view/export; no platform controls |
| `branch_manager` | Branch Manager | Assigned branch(es) only; operations, CRM, branch billing view/create, payslip view/download |
| `staff` | Staff | Operational member/attendance/PT/BMI/forms; no CRM, finance/payroll management or audit |
| `front_desk` | Front Desk | Reception/admissions/enquiries/CRM lead handling; no finance/payroll/handover approval |
| `member` | Member | Self-service only; hard-denied CRM, finance, payroll, audit, staff management |
| `root` (internal) | ROOT | Platform-level identity; display `ROOT`, non-assignable tenant role, hidden from customer-facing surfaces/public docs |

Role normalization and guards live in `includes/auth.php`; legacy aliases map safely; configured active custom roles (`custom_*`) resolve via their stored permissions.

## 2. Granular actions

`view`, `create`, `edit`, `delete`, `approve`, `reject`, `assign`, `reassign`, `transfer`, `export`, `import`, `download`, `print`, `configure`, `manage`, `view_financial`, plus existing specialist actions such as `verify`, `refund`, `reconcile`, `override`.

## 3. Enterprise module grants seeded by migration

| Module | Administrator | Global Manager | Branch Manager | Front Desk | Staff | Member |
|---|---|---|---|---|---|---|
| `crm_teams` | view/create/edit/delete/manage | view/create/edit/manage | view/manage | — | — | — |
| `crm_handover` | view/create/approve/manage | view/create/approve/manage | view/create/approve | — | — | — |
| `crm_automation` | view/create/edit/delete/manage | view/create/edit/delete/manage | — | — | — | — |
| `crm_reports` | view/export | view/export | view/export | — | — | — |
| `geolocation` | view/create/edit/delete/manage/approve/override | view/create/edit/manage/override | view/create/edit/override | — | — | — |
| `payroll` | view/view_financial/create/edit/approve/reject/export/print/manage | view/view_financial/create/edit/approve/reject/export/print | — | — | — | hard-denied |
| `payslips` | view/view_financial/create/download/print/export/manage | view/view_financial/download/print/export | view/view_financial/download/print | — | own via `/payroll/me` | hard-denied |
| `pt_finance` | view/view_financial/create/edit/approve/reject/export/print/manage | view/view_financial/create/edit/approve/reject/export/print | — | — | — | — |
| `pt_settlements` | view/view_financial/create/edit/approve/reject/export/print/manage | view/view_financial/create/edit/approve/reject/export/print | — | — | — | — |
| `customer_invoices` | view/view_financial/create/edit/approve/reject/export/print/download/manage | view/view_financial/create/edit/approve/reject/export/print/download | view/view_financial/create/export/print/download | — | — | — |
| `custom_roles` | view/create/edit/delete/assign/manage | view | — | — | — | — |
| `enterprise_audit` | view/export/configure | view/export | — | — | — | — |

Existing modules (`students`/`members`, `attendance`, `enquiries`, `financials`, `expenses`, `pt`, `audit_logs`, etc.) retain their existing policy maps. Seeding only adds a module when it is absent, preserving tenant customisation.

## 4. Custom role rules

- Canonical base role required; custom roles inherit a ceiling no broader than that base role.
- Permissions are sanitized and clamped to base-role ceiling; attempts to exceed are removed/clamped.
- Non-tenant-admin callers cannot create roles based on `admin`/`global_manager`, cannot grant all-branch scope or all-tenant visibility beyond authority.
- Branch scope IDs must exist within the tenant and be within the actor’s branch authority.
- Only active configured custom roles can be assigned; ROOT cannot be modified; users cannot change their own role; cross-tenant assignment denied.
- Deactivation/removal never deletes users; history is written to `custom_role_history`/`user_role_history` and audit logs.

## 5. Server-side enforcement points

- **Route file guards:** `requireAuth()` + permission checks in `api/routes/enterprise_*.php`, `core.php`, `comms_admin.php`, `public.php`, `platform_modules.php`.
- **Service guards:** `oxyfitInvoiceCan()` (`customer_invoices` only), `oxyfitPtFinCan()`, `oxyfitPayrollCanManage()`, `oxyfitCustomRoleCanManage()`, CRM role checks and manager/branch approval checks.
- **Query scope:** `institutionId` predicate on every query; branch scope via `getScopedBranchIds()`/`getBranchAccessError()`; cross-tenant IDs resolve not found.
- **Hard-denial invariants:** Member denied payroll/customer invoices/enterprise audit even with forged permissions; Staff denied CRM/invoice/payroll management; Front Desk cannot create/approve customer invoices or approve handovers; Branch Manager cannot approve PT settlements/create roles by default; Global Manager cannot configure retention/create roles or override approved trainer rates.
- **Exports/downloads/reports/dashboards:** use same permissions/scope and CSV formula-injection neutralisation where applicable.
- **Audit:** permission changes, role changes, overrides, approvals and denials are logged.

## 6. Frontend visibility

`hasModulePerm`/`entCan` and `applyRolePermissions` hide unauthorized navigation/actions in the SPA/Enterprise Workspace, but frontend hiding is not treated as authorization; backend checks remain authoritative.

## 7. Verification

`tests/test_enterprise.php` covers role/custom-role behavior; `tests/test_enterprise_vapt.php` asserts boundaries, ceiling, deactivation, self-change, cross-tenant and ROOT protections; `tests/test_migration_rbac.php` verifies legacy migration compatibility; existing `run_tests.php` and `test_security_policy.php` remain green.
