# Existing Architecture Assessment

## 1. Stack and entry points

OxyFit Core is a multi-tenant fitness/business management SaaS implemented as:

- **Backend:** native PHP (8.0+, PHP 8.1+ recommended) with PDO for SQLite and MySQL/MariaDB.
- **Routing:** `api/router.php` dispatches JSON endpoints from `api/routes/*.php`.
- **Frontend:** `index.php` serves the SPA shell; `app.js` contains routing/views; `styles.css` holds core styles.
- **Enterprise frontend layer:** classic script `assets/enterprise.js` and stylesheet `assets/enterprise.css`, loaded by `index.php`, adding the Enterprise Workspace, role dashboards, custom-role UI, financial/CRM/PT/payroll screens and login enhancements.
- **Persistence:** `includes/db.php` creates PDO connections, nested transaction support and bootstrap migration invocation.
- **Auth/security:** `includes/auth.php`, `includes/functions.php`, `includes/security_policy.php`, CSRF/origin/session/MFA/OIDC services.
- **Services:** `includes/services/*.php` contain domain logic (PDF, payments, ledger, notifications, OIDC, SMTP, WhatsApp, and the new enterprise services).
- **Public projects:** `public/` (website), `public/docs/` (documentation portal), `legal/` (legal site), with shared source-only Brand Kit assets in `assets/brandkit/`.

The repository is **not Laravel**, does not use Blade/Eloquent/Composer, and must not be rewritten to Laravel. Existing approved architecture was preserved.

## 2. Enterprise implementation layout

### Services (`includes/services/`)
- `custom_roles.php` — custom role validation/save/status/assignment/history/ceiling clamping.
- `geo.php` — haversine distance, 2 km cap, consent, anti-replay/staleness/accuracy validation, overrides, logging, login/sales guards.
- `crm_enterprise.php` — lead ownership, handover/approval/auto-return, follow-up realignment, activities/attachments, automation, lead patch/score, reports, follow-up lists.
- `pt_finance.php` — PT confirmation state machine, reminders/escalation, trainer gate, packages, client PT invoices/payments/refunds/adjustments, trainer rates/settlements, PDFs, finance summary.
- `payroll.php` — payroll profiles/structures, periods, adjustments, attendance-linked calculation, approvals/locks, payslip numbering/generation/PDF/listing.
- `invoices.php` — customer invoice numbering/creation, payments/voids, credit notes/adjustments, cancellation, PDF/email, list/scope.
- `pdf.php` — existing PDF generator extended with `oxyfitGenerateBrandedDocumentPdf` for branded business documents.

### Routes (`api/routes/`)
- `enterprise.php` — dispatcher and exception mapping.
- `enterprise_common.php` — shared auth/permission/scope/CSV-safe helpers.
- `enterprise_crm.php` — CRM teams/leads/handover/follow-ups/calendar/activities/attachments/custom fields/campaigns/saved views/automation/reports/bulk/import.
- `enterprise_pt.php` — PT workflow settings/sessions/actions/disputes/deadlines/trainer gate/packages/invoices/payments/refunds/rates/settlements/summary.
- `enterprise_finance.php` — payroll and customer invoice routes.
- `enterprise_admin.php` — geolocation administration, dashboards.
- `public.php` — `/api/public/system-info`.
- `comms_admin.php` — audit explorer/export/retention and related logging routes.
- `core.php` — custom-role CRUD/history/assignment routes plus existing core API.
- `platform_modules.php` — module/permission integration.

### Schema/migrations
- `includes/enterprise_schema.php` — 41 additive tables, 97 added columns, 28 indexes, permission module seeding.
- `includes/migrations.php` — invokes `oxyfitEnterpriseMigrate()` in section 12 when the schema file exists; updates legacy role normalization to preserve configured custom roles while retiring unconfigured legacy ones.

## 3. Data model overview

Core existing tables include `institutions`, `branches`, `users`, `students`, `attendance`, `financials`, `payment_orders`, `partial_payment_requests`, `expenses`, `staff_salaries`, `pending_admissions`, `belt_exams`, `enquiries`, `enquiry_activities`, `sessions`, `rbac_policies`, `custom_roles`, `email_logs`, `notifications`, `config`, `audit_logs` and related operational tables. Enterprise additions extend these rather than duplicating working modules.

New enterprise domains:
- CRM: teams/members, lead ownership, handovers, follow-ups, attachments, automation rules/runs, saved views, custom fields, campaigns.
- PT: session events/disputes/workflow settings; packages, client invoices/items/payments, trainer rates/settlements/items.
- Payroll: profiles, structures, periods, items, adjustments, payslips.
- Customer invoices: sequences, invoices/items/payments/adjustments.
- Roles: custom-role history, user-role history.
- Geo: locations, assignments, validation log, override exceptions, consents.
- Audit: export ledger and retention policy.

## 4. Authentication, authorization and multi-tenancy

- Six canonical assignable roles: `admin`, `global_manager`, `branch_manager`, `staff`, `front_desk`, `member`.
- Internal platform identity: `root`, displayed as `ROOT`, non-assignable and not shown in customer-facing surfaces.
- Custom roles use `custom_*` keys, declare a canonical base role, and are clamped to that base role’s ceiling.
- `hasPermission()`/RBAC matrix drives route, service and query scope checks; `getScopedBranchIds()` and `institutionId` predicates enforce branch/tenant isolation.
- Sensitive actions require CSRF/session checks and are audit-logged. Frontend hiding is presentation only; server-side guards are authoritative.

## 5. Integrations and operational architecture

- Storage: local filesystem/PDO database; uploads/backups protected by `.htaccess` placeholders and validation.
- PDF: pure-PHP renderer in `includes/services/pdf.php` (Helvetica/WinAnsi built-in fonts), no external PDF service or Node runtime required.
- Email: existing SMTP service; invoice/payslip email routes fail clearly when SMTP is unconfigured.
- WhatsApp/payments/OIDC: existing optional services preserved; new CRM WhatsApp activity requires configured integration.
- Scheduled work: hosting-compatible cron endpoint/CLI patterns; no mandatory Docker/Redis/continuous Node server. Deadline processing/auto-returns/retention can be invoked by host scheduler or authorised users.
- Deployment: PHP deployment engine/scripts and `scripts/package-release.sh` build release archives; `DEPLOYMENT.md` documents lock/backup/recovery behavior.

## 6. Branding and UI system

- Brand tokens: primary `#DA092D`, ink `#0F172B`, Plus Jakarta Sans, Material Symbols, max 10px control/card radius.
- Brand Kit is source-only under `assets/brandkit/` (19 files, five official backgrounds), including `finance/oxyfit-invoice.xlsx` and `finance/oxyfit-payslip.xlsx`.
- Enterprise CSS uses reusable tokens/classes rather than one-off overrides and preserves existing brand identity.

## 7. Architectural decisions

1. Extend native PHP/PDO/SPA stack; no framework rewrite.
2. Additive idempotent schema migration compatible with SQLite and MySQL/MariaDB.
3. Keep application-level tenant/branch integrity with indexes and transactions rather than retrofitting risky DB-level FK constraints onto legacy tables; see `docs/DATABASE_ASSESSMENT.md`.
4. Separate PT finance and trainer settlement statements from membership/customer invoices.
5. Make geolocation opt-in per designated sales user with server-authoritative validation.
6. Keep audit timestamps server/UTC authoritative and redact secrets.
