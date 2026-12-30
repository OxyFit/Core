# Implementation Roadmap and Status

Statuses: **Verified** (implemented and tested), **Implemented** (code complete; operational UAT pending), **Blocked** (external dependency).

| Phase | Scope | Status | Evidence |
|---|---|---|---|
| 1 | Discovery: architecture, database, Brand Kit, UI/security audit, dependency mapping | **Verified** | `docs/AUDIT_REPORT.md`, `docs/EXISTING_ARCHITECTURE.md`, `docs/DATABASE_ASSESSMENT.md`, `docs/FEATURE_TRACEABILITY.md` |
| 2 | Global UI repair: titles, modals, navigation, responsive/mobile, ROOT identity | **Verified** | `assets/enterprise.css`, `assets/enterprise.js`, `app.js`, `index.php`; headless smoke and static checks |
| 3 | RBAC and access control: preserve six roles, custom roles, granular permissions, tenant/branch scope, migration compatibility | **Verified** | `includes/services/custom_roles.php`, RBAC migration changes, `tests/test_enterprise.php`, `tests/test_enterprise_vapt.php`, `tests/test_migration_rbac.php` |
| 4 | CRM and sales: leads, teams, ownership, handovers, follow-ups, activities, automation, reporting, bulk/import/export | **Verified** | `includes/services/crm_enterprise.php`, `api/routes/enterprise_crm.php`, CRM tests |
| 5 | Customer invoices and payroll: numbering, payments/credit notes/cancel, payroll lifecycle, branded PDFs, permissions | **Verified** | `includes/services/invoices.php`, `payroll.php`, `pdf.php`, `api/routes/enterprise_finance.php`, tests |
| 6 | Personal Training: confirmation state machine, trainer gate, disputes/manager verification, PT invoices, trainer settlements, reports | **Verified** | `includes/services/pt_finance.php`, `api/routes/enterprise_pt.php`, tests |
| 7 | Dashboards and automation: live DB-backed role dashboards, CRM automation, deadline processing, notifications | **Implemented / Verified core** | `api/routes/enterprise_admin.php`, `assets/enterprise.js`, `crm_enterprise.php`, `pt_finance.php`; host cron configuration remains operational |
| 8 | Geographic restriction and audit: 2 km sales geofence, consent, anti-replay, overrides, login/access/application audit, explorer/export/retention | **Verified** | `includes/services/geo.php`, audit enrichment in `functions.php`/`comms_admin.php`, VAPT tests |
| 9 | Full QA and release: automated tests, regression, HTTP/Chrome smoke, VAPT, release packaging, deployment/rollback docs | **Verified on isolated SQLite; production rehearsal pending** | `docs/TEST_RESULTS.md`, `audit/enterprise/15-*` to `18-*`, all 9 suites green, ZIP rebuilt |

## Phase 3 implementation notes

- Legacy unconfigured `custom_*` roles continue to be retired/folded for backward compatibility.
- Configured active custom roles (`permissionsJson` non-empty) are preserved and usable; assignment/history/ceiling checks are audited.
- Permission modules added: `crm_teams`, `crm_handover`, `crm_automation`, `crm_reports`, `geolocation`, `payroll`, `payslips`, `pt_finance`, `pt_settlements`, `customer_invoices`, `custom_roles`, `enterprise_audit`.

## Phase 9 release steps completed

- Rebuilt combined workspace archive `/Users/sumit.kumawat/Downloads/Oxyfit_SaaS.zip` excluding `node_modules`, `.git`, `.agents`, `.DS_Store`, runtime secrets/database artifacts, backups/uploads content and nested ZIPs.
- Rebuilt the four project archives with `scripts/package-release.sh` (Core/Public/Docs/Legal `2.1.0`, ecosystem `2026.12.27`).
- Pushed only to the exact OxyFit Core mirror; legacy remote untouched.

## Outstanding operational steps (not code blockers)

1. Stage upgrade rehearsal against a sanitized production database copy on MySQL/MariaDB.
2. Configure production HTTPS, hostnames/DNS/TLS, cron/scheduler, SMTP, WhatsApp/payment providers as required.
3. Complete physical-device UAT for responsive UI and browser geolocation permissions.
4. Obtain qualified Indian legal/accounting review for privacy/geolocation consent and settlement statement wording.

## Change control

Every significant module change is documented in `audit/enterprise/` and verified by the corresponding test suite. Database changes must be additive/idempotent and must not delete/recreate production data.
