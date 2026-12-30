# Deliverable 11 — Role-Specific Dashboards

## Backend endpoint

`GET /api/enterprise/dashboard` in `api/routes/enterprise_admin.php` requires authentication and builds dashboard payloads exclusively from live database queries scoped to the authenticated user’s tenant/branch. No demo or hardcoded KPI values are returned.

`generatedAt` timestamp and scope metadata are returned alongside metrics; branch scope SQL uses `getScopedBranchIds`/role-aware limits.

## Role-specific payloads

| Role | Dashboard content |
|---|---|
| Administrator | Organisation overview (members, active staff, branches), active/inactive breakdowns, admissions/enquiries/revenue snapshots, CRM/PT/payroll/invoice indicators, audit/security summaries and quick links within authorised modules |
| Global Manager | Tenant-wide operational overview: members, staff, attendance/revenue, CRM pipeline/handover/follow-up metrics, PT sessions/pending confirmations/finance summary, payroll/invoice totals, audit visibility (view/export) |
| Branch Manager | Branch-scoped member/staff/admissions/enquiries/CRM follow-ups/handovers, branch invoices/outstanding, branch PT sessions/confirmations, branch payslip counts; branch-restricted records only |
| Staff | Operational task dashboard: assigned members/sessions/attendance/BMI/forms work queues relevant to staff permissions |
| Front Desk | Reception/admission/enquiry/CRM lead follow-up queue, today’s schedules, quick-create actions within reception permissions |
| Member | Self-service portal dashboard: own sessions (PT confirmation/status), invoices/payments/outstanding, attendance, plans/membership, notifications |
| Custom role | Base-role-compatible dashboard filtered by the custom role’s configured module permissions (`customPermissions` returned and module blocks gated) |

## Frontend

`assets/enterprise.js` renders the role dashboard in the Enterprise Workspace (`Role Dashboard — <role label>`) using shared card/stat components, loading/empty/error/permission-denied states, refresh action and left-aligned titles. Enterprise navigation shows only sections permitted for the role.

## Verification

- Automated suites exercise dashboard data/authorisation indirectly through scoped queries/services and VAPT role boundary assertions.
- Headless Chrome smoke test (isolated SQLite, Administrator account):
  - Logged in, opened Enterprise Workspace via `#nav-enterprise-link`.
  - `/api/enterprise/dashboard` returned `200`.
  - Dashboard heading “Role Dashboard — Administrator”, live organisation overview values and generated timestamp rendered; 23 authorised section buttons shown; **0 console/runtime errors**.
- `tests/test_enterprise_vapt.php` verifies cross-tenant CRM reports contain no other-tenant leads and role permission boundaries that gate dashboard modules.

## Notes

- Dashboard metric availability depends on module configuration/business category and role permissions; hidden modules are not queried/rendered.
- In production, dashboard queries should be monitored on large tenants; indexes added by the enterprise migration cover key ownership/follow-up/invoice/PT/payroll lookups.
