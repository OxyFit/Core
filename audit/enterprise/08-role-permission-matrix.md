# Deliverable 8 — Complete Role & Permission Matrix

## Canonical roles

OxyFit preserves the six canonical roles plus an internal platform identity:

| Role key | Display | Scope |
|---|---|---|
| `admin` | Administrator | Own tenant/organisation; configurable modules, branches, staff, finance, RBAC, audit |
| `global_manager` | Global Manager | Tenant-wide operational management, finance operations/approvals, audit view/export; no platform-level controls |
| `branch_manager` | Branch Manager | Assigned branch(es) scope for members, CRM, branch billing view/create, payslips view; no payroll processing or PT finance by default |
| `staff` | Staff | Operational member/attendance/PT/BMI/forms; no CRM, finance, payroll management or audit |
| `front_desk` | Front Desk | Reception/admissions/enquiries/CRM leads (no handover approval, no finance/payroll) |
| `member` | Member | Self-service portal only; hard-denied from CRM, finance, payroll, audit, staff management |
| `root` (internal) | ROOT / Platform Operator | Platform-level only; display name `ROOT`; non-assignable tenant role; excluded from customer documents/public pages |

Roles are normalised by `normalizeRoleKey`; legacy aliases are migrated safely (`tests/test_migration_rbac.php`). Permissions are stored per tenant in `rbac_policies.permissionsJson` as `module => [actions]` and enforced server-side by `hasPermission`, route guards, service guards and scoped SQL.

## Granular action vocabulary

`view`, `create`, `edit`, `delete`, `approve`, `reject`, `assign`, `reassign`, `transfer`, `export`, `import`, `download`, `print`, `configure`, `manage`, `view_financial`, `verify`, `override`, `refund`, `reconcile`.

## Enterprise module grants (default seeded matrix)

| Module | Administrator | Global Manager | Branch Manager | Front Desk | Staff | Member |
|---|---|---|---|---|---|---|
| `crm_teams` | view/create/edit/delete/manage | view/create/edit/manage | view/manage | — | — | — |
| `crm_handover` | view/create/approve/manage | view/create/approve/manage | view/create/approve | — | — | — |
| `crm_automation` | view/create/edit/delete/manage | view/create/edit/delete/manage | — | — | — | — |
| `crm_reports` | view/export | view/export | view/export | — | — | — |
| `enquiries` (CRM capability) | full | full | view/create/edit/approve/reject/export | view/create/edit | hard-denied | hard-denied |
| `geolocation` | view/create/edit/delete/manage/approve/override | view/create/edit/manage/override | view/create/edit/override | — | — | — |
| `payroll` | view/view_financial/create/edit/approve/reject/export/print/manage | view/view_financial/create/edit/approve/reject/export/print | — | — | — | hard-denied |
| `payslips` | view/view_financial/create/download/print/export/manage | view/view_financial/download/print/export | view/view_financial/download/print | — | self only via payroll/me | hard-denied |
| `pt_finance` | view/view_financial/create/edit/approve/reject/export/print/manage | view/view_financial/create/edit/approve/reject/export/print | — | — | — | — |
| `pt_settlements` | view/view_financial/create/edit/approve/reject/export/print/manage | view/view_financial/create/edit/approve/reject/export/print | — | — | — | — |
| `customer_invoices` | view/view_financial/create/edit/approve/reject/export/print/download/manage | view/view_financial/create/edit/approve/reject/export/print/download | view/view_financial/create/export/print/download | — | — | — |
| `custom_roles` | view/create/edit/delete/assign/manage | view | — | — | — | — |
| `enterprise_audit` | view/export/configure | view/export | — (view subject to separate grant) | — | — | — |
| `pt` | full | full | view/create/edit/assign | — | view/create/edit | self view |
| `financials` | full including refund/reconcile/print | full | view/view_income/create/edit/export/verify | view/create | — | — |
| `audit_logs` | view/export | view | — | — | — | — |

Role policy values are additive over time; tenant configuration may further restrict grants. Custom roles may only hold permissions allowed by their base role ceiling.

## Enforcement points

- **Routes**: `requireAuth()` + permission checks in `api/routes/enterprise_*.php`, `comms_admin.php`, `core.php`, `platform_modules.php`.
- **Services**: `oxyfitInvoiceCan`, `oxyfitPtFinCan`, `oxyfitPayrollCanManage`, `oxyfitCustomRoleCanManage`, `oxyfitCanUseCrmRole`, plus service-level mutation guards.
- **Queries**: tenant (`institutionId`) and branch (`getScopedBranchIds`, `getBranchAccessError`) filters on lists, reports, dashboards, exports and lookups; cross-tenant IDs resolve not found.
- **Frontend**: `hasModulePerm`/`entCan` and `applyRolePermissions` hide unauthorised navigation/actions, while server checks remain authoritative.
- **Audit**: permission denials, finance/payroll/RBAC changes and overrides logged with actor/role/tenant/branch.

## Hard-denial invariants (tested)

- Member hard-separated from payroll, customer invoices and enterprise audit even if forged permissions are supplied.
- Staff cannot access CRM or customer invoices/payroll management.
- Front Desk cannot create/approve customer invoices or approve handovers.
- Branch Manager cannot approve PT settlements or create custom roles by default.
- Global Manager cannot configure audit retention, create roles beyond view, or override approved trainer settlement rates.
- Only Administrator/root can configure audit retention and reopen approved/rejected PT settlements.

## Verification

`tests/test_enterprise_vapt.php` asserts the boundaries above and custom-role ceiling/tenant/self-change/ROOT protections. `tests/test_migration_rbac.php` verifies legacy role migration and default policy preservation. `tests/run_tests.php` and `tests/test_security_policy.php` continue to pass existing RBAC/security invariants.
