# OxyFit Enterprise Enhancement — Deliverables Index

**Date:** 2026-12-30  
**Application:** OxyFit Core `2.1.0` (native PHP + PDO; MySQL/MariaDB/SQLite)  
**Release metadata:** `2026.12.27`  
**Status:** Implemented, automated-tested and HTTP/browser smoke-tested on an isolated SQLite instance. Production deployment and external-provider verification remain operational steps (see `18-remaining-limitations-dependencies.md`).

This directory is internal and blocked from HTTP by `audit/.htaccess`. It contains the eighteen requested deliverables:

| # | Deliverable | File |
|---|---|---|
| 1 | UI audit & repair report | `01-ui-audit-repair.md` |
| 2 | CRM implementation & workflow report | `02-crm-implementation-workflow.md` |
| 3 | Lead handover / ownership model | `03-lead-handover-ownership-model.md` |
| 4 | PT session confirmation workflow | `04-pt-confirmation-workflow.md` |
| 5 | PT financial module | `05-pt-financial-module.md` |
| 6 | Payroll & payslip PDF | `06-payroll-payslip-pdf.md` |
| 7 | Customer invoice PDF | `07-customer-invoice-pdf.md` |
| 8 | Complete role & permission matrix | `08-role-permission-matrix.md` |
| 9 | Custom-role management system | `09-custom-role-management.md` |
| 10 | Geographic restriction | `10-geographic-restriction.md` |
| 11 | Dashboards for all roles | `11-role-dashboards.md` |
| 12 | Audit & security report | `12-audit-security-report.md` |
| 13 | Database migration list | `13-database-migration-list.md` |
| 14 | Backup & rollback instructions | `14-backup-rollback-instructions.md` |
| 15 | Automated test results | `15-automated-test-results.md` |
| 16 | Manual testing results | `16-manual-testing-results.md` |
| 17 | VAPT findings & remediation | `17-vapt-findings-remediation.md` |
| 18 | Remaining limitations & dependencies | `18-remaining-limitations-dependencies.md` |

## Key implementation files

- Schema/migration: `includes/enterprise_schema.php`, `includes/migrations.php`
- Services: `includes/services/custom_roles.php`, `geo.php`, `crm_enterprise.php`, `pt_finance.php`, `payroll.php`, `invoices.php`, `pdf.php`
- Routes: `api/routes/enterprise.php` (+ `enterprise_common.php`, `enterprise_admin.php`, `enterprise_crm.php`, `enterprise_finance.php`, `enterprise_pt.php`), `api/routes/comms_admin.php`, `api/routes/public.php`, `api/routes/core.php`
- Frontend: `assets/enterprise.js`, `assets/enterprise.css`, `app.js`, `index.php`
- Tests: `tests/test_enterprise.php`, `tests/test_enterprise_vapt.php` plus all existing regression suites.

## Ownership / brand

OxyFit is a product of **CONZEX GLOBAL PRIVATE LIMITED**, CIN `U62090PN2024PTC233073`. Brand tokens retained: primary `#DA092D`, ink `#0F172B`, Plus Jakarta Sans, Material Symbols, maximum 10px control/card radius. `ROOT` remains an internal platform identity and is not shown in customer-facing documents or public pages.
