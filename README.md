# OxyFit

Multi-branch management for gyms, fitness studios and sports or martial-arts academies. OxyFit covers members, admissions, attendance, fees and payment verification, CRM, belt exams, staff, ID cards, helpdesk tickets, dynamic forms, Personal Training, monthly BMI analytics, member and staff portals, public website pages and a documentation portal — with multi-tenant branding and safe module controls. It is plain PHP with SQLite or MySQL/MariaDB.

## Try it on your computer

Requires PHP 8.0 or newer (PHP 8.1+ recommended).

```bash
./start.sh          # macOS / Linux  (Windows: double-click start.bat)
```

Open the address it prints (normally `http://127.0.0.1:8000`). The application opens on first access and is ready for platform configuration. The public website is at `/public/` (canonical production host `https://www.oxyfit.org/`), the documentation preview is at `/docs` (canonical `https://docs.oxyfit.org/`) and the legal policy preview is at `/legal` (canonical `https://legal.oxyfit.org/`).

## What's new in OxyFit 2.1

- **Professional finance documents** — automatic customer invoices and payment receipts with optional tax breakdown, plus professional staff payslips with admin/root payroll access.
- **Referral & salesperson tracking** — referral codes, referrer details and bonus configuration with payout lifecycle, plus recording the salesperson who onboarded each customer.
- **Demo Data Management** — a platform-administrator-only **System → Demo Data Management** page to import, restore, delete and enable/disable hourly restoration of a clearly marked demo dataset (five records per applicable category with valid relationships). Every demo row carries an explicit demo marker and batch ID; transactional, dependency-safe cleanup never touches genuine records, configuration or production data.
- **Central OxyFit branding** — default product branding across login, dashboard, sidebar/header/footer, page titles, metadata, favicon, logo, public website, docs, emails, notifications, documents, messages and error screens. Tenant custom branding overrides only when configured and valid; missing assets fall back to the central defaults, and white-label overrides remain supported.
- **Strict public / docs / legal / SaaS domain separation** — `www.oxyfit.org` is the public website (Product/Services mega navigation, product overview, features, services, pricing, about, FAQ, contact, demo booking and public Bug Tracker), `docs.oxyfit.org` is documentation only, `legal.oxyfit.org` is the standalone legal policy site, and `oxyfit.app` with tenant subdomains such as `demo.oxyfit.app` and `cust1.oxyfit.app` is the dashboard/API/mobile platform. Legacy `www.oxyfit.app` and `docs.oxyfit.app` hosts redirect to their canonical domains, unknown/malformed hosts are rejected, tenant sessions are bound to their organisation, and request parameters are never trusted for tenant selection. All domains come from the single-source central configuration in `public/_domains.php`.
- **Public website & dynamic pricing** — authentic fitness-tech website with product overview, features, services, FAQ, about, contact, demo booking, pricing and public Bug Tracker, alongside Product/Services mega menus and a Company dropdown (About, FAQ, Contact, Bug Tracker) with Contact Us header CTA. Public subscription pricing is controlled centrally by the platform owner (one branch included, additional branches as mandatory paid add-ons, server-side quotes, checkout disabled until configured) and subscription enquiries flow into CRM. Legal policies live on the standalone Legal site.
- **Helpdesk & support tickets** — all roles can raise tickets; managers and global managers manage within tenant/branch scope with categories, priority, status, assignment, escalation, comments, secure attachments, notifications, closure tracking and history. Automation can create deduplicated tickets.
- **Dynamic form builder** — multi-page conditional forms with all required field components, drag-and-drop ordering, preview, versioned publishing, unique public links, server-side validation, invisible form-token protection/CSRF, upload protections, submissions, CSV export and strict tenant/branch/role isolation.
- **Personal Training** — member-to-trainer assignments (individual/group), availability/workload views, trainer workspace (member profiles, goals, assessments, workout and diet plans, sessions, attendance, feedback), member workspace, assignment history and full audit log.
- **Monthly BMI analytics** — server-calculated BMI history with BMI and weight-trend charts, tables, date filters, current-vs-previous comparisons, metric/imperial conversion, preferences, authorised CSV export, screening-not-diagnosis caveat, age-specific handling for children/adolescents and own-data privacy.
- **Module access gating** — New Admissions and Exam Forms are gated through central module configuration across sidebar, dashboard, buttons, shortcuts, direct URLs and backend APIs. Module availability and user permission are checked separately; disabling a module preserves existing data and re-enabling restores access.
- **Shared layout, cards and Save actions** — global responsive card/layout stabilisation for every role, module, hidden/dynamic card, content length and viewport; standardised multi-section spacing/headings and a shared Save/Update/Submit/Apply action component with validation, duplicate-submit prevention, loading/success/error states, input preservation and permission checks.
- **Accurate logout messages** — a normal sign-out no longer shows "Your session expired due to inactivity"; user logout, inactivity expiry, invalid sessions, authentication failure and forced sign-out are distinguished end-to-end while genuine expiry messages remain.
- **Documentation portal** — documentation sections grouped into categories with search, navigation, breadcrumbs, previous/next links, table of contents, callouts, responsive layout and clean URLs. Canonical documentation lives at `https://docs.oxyfit.org/`; local development previews it at `/docs`.
- **Standalone legal policy site** — dedicated OxyFit policies for privacy, terms, cookies, data processing, subscription and billing, refunds and cancellation, acceptable use, security and responsible disclosure, and legal contact. The standalone project lives at `https://github.com/OxyFit/Legal` and deploys to `https://legal.oxyfit.org/`; local development previews it at `/legal`. Policy drafts are marked for legal review before publication.

## Host it

See [INSTALL.md](INSTALL.md) and [HOSTING.md](HOSTING.md) for cPanel, Hostinger, Apache, LiteSpeed and Nginx requirements, release archives, domains/TLS, cron and troubleshooting.

## User guides

The self-contained documentation portal lives in [public/docs/](public/docs/index.php) and has the single canonical domain `https://docs.oxyfit.org/` (previewed at `/docs` locally; legacy docs hosts and `/docs` links on other hosts redirect there). It covers getting started, deployment/tenancy, roles and permissions, pricing, helpdesk, dynamic forms, Personal Training, BMI analytics, payments, reports and troubleshooting.

The standalone legal policy project lives in [legal/](legal/index.php), is maintained at `https://github.com/OxyFit/Legal`, and deploys to `https://legal.oxyfit.org/` (previewed at `/legal` locally).

## Tests

```bash
php tests/test_enterprise.php && php tests/test_enterprise_vapt.php && php tests/run_tests.php && php tests/test_fitness_platform.php && php tests/test_security_policy.php && php tests/test_hardening_regressions.php && php tests/test_migration_rbac.php && php tests/test_deployment_engine.php && php tests/test_deployment_api.php
```

Release archives for the core app, public website, docs and legal site are built with `./scripts/package-release.sh` (`oxyfit-core`, `oxyfit-public`, `oxyfit-docs`, `oxyfit-legal`).

## Project repositories

- **Core (SaaS application):** `https://github.com/OxyFit/Core`
- **Public website:** `https://github.com/OxyFit/WWW`
- **Documentation:** `https://github.com/OxyFit/Docs`
- **Legal:** `https://github.com/OxyFit/Legal`
- **Branding assets:** `https://github.com/OxyFit/Branding`

Each project is deployed independently: `www.oxyfit.org` (public), `docs.oxyfit.org` (docs), `legal.oxyfit.org` (legal) and `oxyfit.app` / `*.oxyfit.app` (Core SaaS and tenants, including `demo.oxyfit.app`).

## Contact

Purpose email identities: `notify@oxyfit.org` (automated notifications), `enquiry@oxyfit.org` (public enquiries, demos and subscriptions), `support@oxyfit.org` (technical support/helpdesk) and `noreply@oxyfit.org` (outbound transactional do-not-reply). Phone: `+91 80070 60308`. Each identity can be overridden with `OXYFIT_NOTIFY_EMAIL`, `OXYFIT_ENQUIRY_EMAIL`, `OXYFIT_SUPPORT_EMAIL`, `OXYFIT_NOREPLY_EMAIL`; general public contact uses `OXYFIT_PUBLIC_EMAIL` and phone uses `OXYFIT_PUBLIC_PHONE`.
