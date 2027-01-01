# Changelog

All four OxyFit projects are versioned independently and grouped by a shared ecosystem release identifier.
Compatibility details are published at https://docs.oxyfit.org/release-compatibility.

## [Unreleased] — Production ZIP Deployment, Upgrade & Recovery Engine

### Centralized SMTP, alerting, incident monitoring and cross-product notifications
- **ROOT screen:** new **System Operations → Notifications & Alerts** with nine tabs (overview, incidents, SMTP, recipients, products, delivery queue, templates, preferences, audit). Administrators and other roles cannot see it, and the API refuses them.
- **SMTP without blocking installation:** defaults are seeded (`mail.oxyfit.org:465` SSL/TLS, username `enquiry@oxyfit.org`, From "OxyFit Alerts" `<noreply@oxyfit.org>`) in the `pending_configuration` state. The password is encrypted at rest, never returned or logged, and changing it needs ROOT password confirmation. Test connection, sender validation and test email classify failures (connection, DNS, TLS, timeout, authentication, sender rejected, recipient rejected, configuration). The sender is never rewritten.
- **Recipients:** editable TO, CC and BCC lists, defaulting to `sumit.kumawat@oxyfit.org` (TO) and `kumawatsumit45@gmail.com` (CC), scoped by product, environment, category and minimum severity.
- **Incident engine:** fingerprint deduplication, severity routing, escalation, recovery notices, quiet hours, maintenance windows, acknowledge, assign, resolve and reopen, with an audited timeline. Health cards are never healthy by default.
- **Reliable queue:** priorities, exponential backoff with jitter, permanent failures that are not retried, expiry, recovery of interrupted sends, a worker lock, and a batch stop on connection failures. SMTP failures raise their own incident without looping through email.
- **Detection:** fatal errors, uncaught exceptions, 5xx responses, database outages (via a spool file), failed sign-in bursts, webhook signature failures, job and cron failures, missed heartbeats, storage, queue delay and TLS expiry.
- **Cross-product ingestion:** `POST /api/alerts/ingest` accepts HMAC-SHA256-signed events and heartbeats from WWW, Docs and Legal, with timestamp, nonce-replay and rate checks and a secret per product and environment. A reporter and heartbeat script ship in each product, inactive until configured.
- **Form response emails:** dynamic, HTML-escaped field tables with page headings, signed expiring attachment links, a View Submission link, per-form recipients and an on/off switch, tenant-isolated.
- **Templates:** 28 branded templates (27 required plus the SMTP test), editable with a sandboxed preview that is required before saving; credential variables are refused.
- **Cron:** `api/cron.php` runs the lock-protected alert scheduler, including in maintenance mode. Schedule it every minute.
- **Tests:** `tests/test_alerting.php` (93 assertions) against a local loopback SMTP sandbox (`tests/lib/smtp_sandbox.php`), plus `tests/alerts_browser_smoke.mjs` (12 headless-Chrome checks).
- **Fixes found during testing:** MySQL and MariaDB silently skipped the extra alerting columns and indexes, because `SHOW … LIKE ?` cannot be prepared natively. The form response builder dropped the first field on each new page. A failed sender validation left SMTP marked failing after recovery. The WWW, Docs and Legal reporter printed a PHP 8.5 `curl_close` deprecation warning.
- **Not verified:** no email was sent through the real mail server, and nobody checked a real inbox. The SMTP password shared during development must be rotated before production (Known Limitations 73 to 78).

### SaaS transformation, Phase 1: category and feature engine
- **Canonical categories:** the eight business categories now use the specification IDs (`gym_fitness`, `yoga_meditation`, `zumba_dance`, `martial_arts`, `cricket_sports`, `football_basketball`, `personal_training`, `swimming`). Stored `cricket_academy`, `sports_academy` and `swimming_training` values are renamed by an idempotent migration that records each rename in the new `tenant_category_history` table; the old IDs remain accepted as aliases. Unknown categories are now rejected with 422 instead of silently becoming martial arts.
- **Feature registry and resolution:** `includes/services/feature_registry.php` registers 42 live features with their categories, plan, permission, dependencies, status, routes, tables and tests. Availability is resolved on the server through seven layers (platform, category, subscription, tenant, branch, dependency, role); ROOT bypasses only the role layer.
- **Server enforcement:** a new route gate (`api/routes/platform_features.php`) refuses direct API calls to unavailable features with `403 feature_unavailable`, before the existing handlers run.
- **Plans:** Starter, Pro and Enterprise entitlements are enforced, with a per-category override so a category's core workflow can sit on a lower plan (PT sessions and packages are Starter for personal training studios). The branch limit is enforced (`403 plan_limit_reached`). Unknown plans are rejected. Tenants on the default Enterprise plan are unaffected; tenants explicitly set to Starter or Pro lose features above their plan.
- **Category switching:** a preview lists features gained and lost and records that will be hidden; switches that lose features need confirmation (409 otherwise); every switch is recorded in history and the audit log; no data is deleted.
- **Feature switches:** ROOT can switch features off platform-wide, and organisations can switch them off for the organisation or a single branch. All switches are audited.
- **Browser:** the start-up payload includes organisation-level feature availability; sidebar tabs and enterprise sections follow it, and the category settings page shows the switch preview in a confirmation dialog.
- **Category catalogue:** `includes/services/category_catalogue.php` lists 50 to 53 features per category with honest status; only registry features can carry a live status. `php scripts/generate_category_catalogue.php` generates `docs/CATEGORY_FEATURE_CATALOGUE.md` and `docs/CATEGORY_FEATURE_IMPLEMENTATION_MATRIX.md`, and a test fails if they are stale.
- **Fixes:** "This year" analytics grouped by day on 1 January; the newest demo member could join in the previous month; `test_fitness_platform` used SQLite-only SQL and crashed on MySQL and MariaDB.
- **Documentation:** Phase 0 audit set (`OXYFIT_REPOSITORY_AUDIT`, `OXYFIT_ARCHITECTURE_BASELINE`, `OXYFIT_EXISTING_FEATURE_MATRIX`, `OXYFIT_KNOWN_DEFECTS`, `OXYFIT_IMPLEMENTATION_ROADMAP`) and Phase 1 set (`DYNAMIC_BEHAVIOUR_ENGINE`, `SAAS_SUBSCRIPTION_AND_ENTITLEMENTS`, `SAAS_IMPLEMENTATION_PROGRESS`, category catalogue and implementation matrix).

### Business category exclusivity
- Belt examinations, belt selection and admission intake are now limited to the Karate / Martial Arts Academy (`martial_arts`) category. Every other category (gym & fitness, yoga & meditation, Zumba & dance, cricket, sports, personal training, swimming) hides and disables the admissions and exam/belt modules, public admission/exam portals, custom admission/exam form links, belt/kyu/dan level options, related exports, notification/template/workflow options, dashboard cards and setup/reset module checkboxes.
- Server-side gates enforce the restriction on configuration, module gates, finance fee types (`admission`, `exam`), CRM enquiry → admission conversion, dynamic form purposes/targets, communication audiences, custom application link types, public form config/submission endpoints and legacy JSON member imports. Gate reasons and error messages are category-neutral so unsupported feature names are not leaked.
- Custom (non-admission/exam) application links remain available to every category: legacy `/admission?slug=` pages render category-neutral wording, public submission stores them as custom applications, and `/admission` without a slug returns 404 for non-martial tenants; `/belt-exam` returns 404 for non-martial tenants.
- An additive migration normalises existing non-martial tenants by stripping `admissions`/`exams` from enabled modules, forcing `beltExamEnabled=0` and category level terminology, mirroring config flags off for `inst_default`, and writing an audit row when changed — no rows are deleted.
- Demo data hides `belt_exams` and `pending_admissions` for non-martial tenants, and setup/reset flows derive module choices from the selected category. Public marketing copy uses category-neutral application/enrolment wording.

### Sidebar navigation polish
- Redesigned the sidebar for expanded and collapsed states: gradient surface, icon tiles with hover/active treatment, gradient active pill with glow, collapsible section headers with chevrons, gradient dividers in the collapsed rail, and a persisted collapse toggle across tablet and desktop (≥768px) with tooltips and ARIA labels. Fixed collapsed group members not actually hiding (`.sidebar-group-hidden`) and kept all rail icons visible while collapsed. Mobile bottom navigation and the More sheet are unchanged.

### Production readiness verification
- **MySQL and MariaDB:** every suite now runs on SQLite, MySQL 8.0.46 and MariaDB 10.6.28 through `tests/lib/db_target.php` and `tests/run_all.sh`. Fixed along the way:
  - MySQL backups and restores (JSON encoding, transactional restore);
  - geo coordinate column widths;
  - a demo-data schema check.
- **Concurrency:** new `tests/test_concurrency.php` fires truly parallel requests at an 8-worker server. Fixes:
  - Ten simultaneous redemptions of one coupon for one invoice stored nine redemptions on MySQL/MariaDB. The coupon row is now locked and the duplicate check reads the latest committed data.
  - Invoices issued at the same moment failed with "sequence contention". The invoice transaction now retries on deadlock or contention, and a deadlock is no longer swallowed while creating a new number series.
  - SQLite write transactions start as `IMMEDIATE` (PHP 8.4+), and two open cursors that blocked writers were closed, so parallel writers queue instead of failing with "database is locked".
- **PT sessions:** when two PT invoices for one member were created in the same second, a new session could draw from either (observed on MariaDB). The invoice number is now the final tie-breaker, so sessions always draw from the oldest invoice first.
- **Migrations:** the full migration chain ran on every API request, about 300 ms per request on MySQL and a source of write-lock contention. It now runs only when the build fingerprint changes, re-validates hourly, and can be forced with `OXYFIT_FORCE_MIGRATIONS=1`.
- **Pagination (Known Limitations 58):**
  - Payments, attendance, staff, PT sessions, invoices and inventory are paginated on the server, with capped page sizes, validated sorting, persistent filters, totals and per-page authorisation.
  - `/api/db` no longer carries every receipt or full member profiles, and responses are gzip-compressed.
  - Measured with 5,000 members and 20,000 payments: payments went from 12.8 MB to 32 KB per page, and the startup load from 8.65 MB to 128 KB on the wire.
- **Security fixes:**
  - Deactivating a custom role no longer turns its holders into full base-role users at the next start-up.
  - Members can list only their own attendance.
  - Invalid calendar dates in list filters are rejected.
- **Payments:** Cashfree webhooks were always rejected because the millisecond timestamp was read as seconds. Fixed, with signature regression tests for Cashfree, Stripe and Razorpay.
- **Demo data:** demo rows are excluded from the GST report and Export Centre datasets.
- **Monitoring:**
  - New public `GET /api/public/health` (200/503, pass/fail only).
  - New `GET /api/admin/operations-health` (ROOT or `X-Monitor-Token`) with twelve thresholded checks: database, schema, disk, PHP errors, cron heartbeat, jobs, payments and webhooks, email, WhatsApp, sign-in anomalies, backups, TLS.
  - Cron records a heartbeat.
- **New tests and tools:**
  - `tests/test_release_gates.php`: pagination plus the 12 mandatory negative security tests.
  - `tests/test_monitoring.php`.
  - `tests/upgrade_rehearsal.php`: v2.1.0 to candidate with backup, restore, upgrade, code-only rollback and full restore on MySQL/MariaDB.
  - `tests/cross_browser_smoke.mjs`: Firefox; Safari when remote automation is enabled.
  - A pagination section in the browser smoke test.
- **New documentation:** `docs/INTEGRATION_STATUS.md` (gateway matrix and configuration) and `docs/OPERATIONS_RUNBOOK.md` (monitoring, DR policy, incident response).

### Roles and testing
- Five job role templates are seeded into every organisation as editable custom roles: Sales Manager, Sales Executive, Trainer, Fitness Coach and Accounts & Finance. Each is clamped to its base role, seeded only when missing, and left alone once an organisation edits or deactivates it.
- Fixed: custom roles based on Staff (for example a Trainer) saw every PT session, payslip list and CRM follow-up in their branch instead of only their own. They are now scoped like their base role.
- Fixed: custom trainer roles were missing from the PT trainer picker, and Sales custom roles had no CRM menu although the server allowed CRM. The session now reports CRM access, computed on the server.
- New `tests/test_role_matrix.php` signs in one real account per role and checks 19 endpoints for each, plus isolation, escalation and scoping. The browser smoke test now covers loading, error and empty states. `tests/perf_probe.php` measures response times with 5,000 members.
- New `scripts/verify_backup_restore.php` recovery drill: backs up the database, configuration and uploads, verifies integrity, proves tampered or unauthorised restores are refused, restores into an isolated directory and compares every table and file with the source, without writing to the live installation.

### Security
- Sales sign-in can be limited to 2 km from the assigned work location, checked on the server from a fresh browser reading (accuracy, freshness and replay checks; IP address alone is never used). A salesperson who is refused can request an exception from the sign-in page; a manager from the same branch approves it for 1 to 72 hours or rejects it, cannot decide their own request, and every step is audited. Stored coordinates are rounded to about 100 m and cleared after 90 days.
- Danger Zone resets keep legally required records: paid, partly paid and refunded financial rows, the ledger, expenses, salaries, coupon redemptions, invoiced PT sessions and the audit trail are never deleted. A separate demo reset removes only demo-flagged rows for one organisation.
- Security policy defaults are stored once at installation; ordinary updates never reset a customised policy, and any deliberate change runs as a recorded one-time migration.
- The unused bulk `POST /api/db` sync was retired (410): it let a user with create permission overwrite existing members without an edit check, validation or audit entry.
- The `X-Powered-By` header is removed, and `Permissions-Policy` now allows geolocation for this site only (it had blocked the sales location check).
- Payment, invoice, ledger, payroll and inventory timestamps are written in UTC.

### Upgrades
- Upgrades are ROOT-only and run with maintenance mode: other users receive a 503 "upgrade in progress" notice while migrations run, and maintenance ends automatically if the upgrade process dies. Each run now resets PHP caches and reports per-organisation migration status.
- The customer-facing version bump is retired (410); versions come only from the installed release. `/cron/update` no longer pulls code; it only reports whether an update is available.
- Minimum PHP version corrected to 8.0.

### Performance
- Overlapping background data refreshes are merged into one request, the version check pauses while the tab is hidden, and the compiled Tailwind manifest hash was corrected.

- Messages now respect recipient consent. WhatsApp service messages need a recorded opt-in when the organisation requires it (the default); promotions on any channel need a marketing opt-in; anyone who replies STOP, unsubscribes or opts out in the member portal is excluded. Blocked sends are logged as `blocked` and never retried. Password resets and sign-in codes are always delivered.
- Outbound WhatsApp and email are rate-limited per organisation (configurable); messages over the limit wait in the queue instead of failing.
- The audit trail can no longer be purged while its retention policy is immutable (the default), even by ROOT. The "Clear Activity" confirmation no longer claims to delete the audit trail; it never did.
- Export files never contain passwords, tokens, secrets or government ID numbers, are stored in the access-denied `backups/` directory (Apache deny rule; Nginx needs an equivalent rule), can be downloaded only by the person who requested them, are checked against a SHA-256 hash before download and are deleted after 7 days.
- BillDesk payments are no longer marked paid when the confirmation lacks an amount; like every other gateway, the confirmed amount must match the order, otherwise the order stays pending until the status check confirms it.
- Removed the fixed built-in account passwords from source. Setup and Clean Reset now use operator-supplied passwords (`OXYFIT_ROOT_PASSWORD` / `OXYFIT_ADMIN_PASSWORD` or reset input) or generate random temporary passwords, deliver them only through the one-time credentials download or reset response, and require a change at first sign-in. The previous fixed passwords remain in Git history: rotate the `root` and `admin` passwords on every installation provisioned before this change.

### Features
- Coupons now apply at checkout: membership and fee payments, PT invoices, customer invoices and retail sales accept a coupon code. The discount, minimum purchase, maximum discount, scope, branch, usage and per-customer limits are checked on the server, the redemption is linked to the document, and a failed checkout releases the coupon.
- Messaging consent register (WhatsApp, email, SMS; service updates and promotions) with evidence, bulk recording from paper forms, consent checkboxes on the add-member form, a **Message Preferences** page for members, signed unsubscribe links in promotional email, STOP handling from the Meta webhook (signature-verified) and from the WhatsApp bridge, and a message-type choice on bulk sends.
- Lifecycle message automations seeded for every organisation as inactive workflows with editable templates: membership expiring in 7 days, membership renewed, birthday, PT session and workout reminders, feedback request, satisfaction survey, enquiry received and fee due. When an expiry reminder runs, a high-priority renewal lead and follow-up are created for the member's original salesperson (or the branch manager); renewing the membership converts that lead, closes the follow-ups and sends the renewal confirmation.
- Role dashboards: ROOT sees platform health (organisations, usage, running version, background jobs, delivery and workflow failures, failed sign-ins, last backup, demo data, configured integrations); administrators and managers see memberships (active, expiring, expired), fee, retail and ledger income, expenses, outstanding dues, branch performance, recent leads and recent activity; salespeople see their own leads, conversion rate, pipeline by stage, follow-ups, commission and team target; trainers see workout plans, members without a plan, progress records and session completion; members see their membership expiry, dues, visits, payments, workout plan and progress change.
- Inventory & Retail: products, supplements, merchandise and accessories with per-branch stock, purchases from suppliers (recorded as expenses), branch transfers, stock counts and adjustments with reasons, low-stock alerts, point-of-sale sales with server-side prices, GST and coupons (posted to the ledger), and voids that restock and reverse revenue. Every quantity change is a stock movement; nothing is deleted.
- Equipment & Maintenance: equipment register with serial number, location, purchase and warranty details, maintenance schedules, service history (cost optionally recorded as an expense), moves between branches and retirement.
- Data Export Centre: members, leads, follow-ups, sales conversions, commissions, memberships, attendance, trainers, PT sessions, invoices, PT invoices, payments, refunds, expenses, payroll, inventory, stock movements, support tickets and audit logs, as CSV, Excel (XLSX), PDF or JSON (JSON for administrators). Choose fields, branch, status and date range; exports over 5,000 rows run in the background; export history with secure download. Access follows each dataset's permission and the user's branch scope.
- Logs & Activity: the audit explorer and the separate system, delivery and job logs are now one page with a view switcher; the "System & Audit Logs" menu item opens it. Each audit entry has a details view with actor, result, organisation, branch, target, request reference and the before and after values. Timestamps are shown in UTC.
- Demo data now covers 20 categories (100 records): members with membership start and expiry dates (one expiring this week, one expired), leads with values, follow-ups, membership events, customer invoices, PT assignments and sessions, inventory products and stock, and equipment. Demo ledger entries were stored with an entry type the reports ignore, which kept income at zero; they are now credits. Demo members are excluded from message automations, and demo PT uses a placeholder trainer so no real staff account is touched.
- Payment gateways: Stripe, Razorpay, Cashfree, BillDesk and Paytm now run through one adapter interface. Sandbox and live credentials are stored separately (encrypted), secrets are masked in every response, and a gateway can only be switched on after its credentials pass a validation call to the provider. Paytm was added (checksum-signed checkout, webhook, status check and refunds). Memberships are still activated only from a verified webhook or server-side status check, never from a browser redirect.
- Manual bank transfers now require the transfer date (not in the future, within the last year) alongside the UTR; the date is shown in the payment verification queue. Uploaded proof still never marks a payment as paid.
- Personal training: sessions show the standard statuses (scheduled, trainer arrived, member confirmed, in progress, completed, cancelled, missed, disputed, pending confirmation). Trainers record arrival; managers can substitute a trainer with a reason; an escalated session no longer blocks the trainer from other sessions while it waits for review. Trainer leave can be requested, approved, rejected or cancelled, and sessions cannot be booked on approved leave. Assignment overrides need a written reason and are audited.
- PT client invoices show sessions purchased, used, booked and remaining; sessions link to the invoice they consume. An unpaid invoice with no used sessions can be cancelled with a reason; its totals are kept.
- Memberships: renew, change plan, freeze, unfreeze, cancel, reactivate and multi-branch access, with a full history. A fee recorded as **Membership Renewal** extends the expiry once per receipt.
- Check-in: QR, barcode, card, RFID, biometric, kiosk and manual methods are recorded with check-out times. Expired, frozen, cancelled or inactive members and members outside their allowed branches are refused according to a tenant policy; staff with permission can let them in with a written reason, and every refusal and override is logged. New attendance report with daily, weekly and monthly totals, busiest hours, weekdays and methods.
- Documents: branded PDF payment receipts, credit notes (approved credit notes only) and refund vouchers (completed refunds only) on the official invoice layout, with download, preview and email. Payslips and trainer settlement statements can be emailed to the employee or trainer.
- GST: a branch can be run by a separate legal entity with its own GSTIN, registered office and invoice address. Invoices can be priced inclusive of tax (tax is backed out of the price). Issued invoices keep the supplier address that applied when they were issued. New GST report per branch registration with taxable value, CGST, SGST, IGST, credit-note tax and fee-receipt tax, with CSV export.
- CRM conversions: winning a lead (pipeline board, lead status or conversion to admission) now records a conversion with the closing salesperson, the untouched original owner, every contributor (owners, covering salespeople, people who logged calls, meetings or follow-ups), the lead value, and a commission split under a tenant or team commission policy (closing salesperson, original owner, or a percentage split). Reopening a won lead reverses the conversion record rather than deleting it. Managers can credit an explicit closer; ROOT and members can never be credited.
- Won leads are no longer reassigned by automation, and only managers can hand them over manually.
- CRM automation triggers added: stage changed, lead won, lead lost, first response, no contact, overdue follow-up, inactive lead, owner on leave, membership purchased and membership renewed. Time-based and membership triggers run from the cron job (bounded per run, once per event) or from a manual scan.
- Sales teams gained lead distribution rules (manual, round robin, least loaded), lead, won and revenue targets per month, quarter or year, and target progress in CRM reports.
- CRM reports added branch breakdown, lost reasons, a forecast weighted by stage probability, commission per salesperson and team targets. Pipeline cards now show the branch and last activity.
- Form builder: new date & time, linear scale, heading and page break fields; page breaks now split forms into pages by position; sections and pages can be shown conditionally; consent text is displayed; respondents can draw or type signatures; fields can be mapped to name, email, phone and other keys; each form has a purpose (enquiry, membership registration, feedback, PT assessment, staff onboarding, custom workflow) that routes responses. Membership registration creates a pending application for staff approval, never an active membership. A new **My Forms** page lists forms open to the signed-in member or staff user.
- Fixed form builder issues: forms saved as a bare field list lost their fields, users with only create permission could not see Save, and the Add Page button did not move later fields to the new page.
- Added a production-safe ZIP deployment engine for existing installations with multi-signal installation-state detection (`not_installed`, `installation_incomplete`, `existing_installation`, `upgrade_available`, `upgrade_in_progress`, `upgrade_completed`, `upgrade_failed`, `recovery_required`, `ambiguous`).
- Added platform-administrator-only Deployment panel and `/api/deployment/*` routes with CSRF, step-up re-authentication, rate limiting, sanitized responses/logs and single-run deployment locking.
- Added strict ZIP validation (traversal/absolute/symlink/hidden/executable/protected-path/required-file/metadata/version/size checks), isolated staging extraction, PHP syntax and runtime compatibility checks.
- Added versioned `includes/deployment_migrations.php` catalog with dependency/conflict/checksum validation, destructive-operation rejection, transactional execution tracking, MySQL implicit-commit awareness and partial-failure recovery state.
- Added verified pre-deployment backups (MySQL streamed JSON, SQLite `VACUUM INTO` + integrity/row-count checks, config/secrets, uploads, release metadata), tamper detection, explicit authorisation-gated restore with pre-restore safety backup, previous-release code restore and automatic code-only rollback.
- Replaced the multi-step installation wizard with a single-page first-run setup for empty databases (Environment Check, Database Configuration, Application Configuration, optional Demo Data, Review & Install, Installation Complete). Organisation / Tenant Setup and Module Selection were removed from setup; fresh installs use the standard OxyFit default organisation and category-default modules, adjustable later in Administration settings. The account-setup step was removed and all sections submit together via **Install & Finish** with duplicate-submit protection; the former timeline, step gating, progress bar and browser draft state were removed.
- Added the installed ecosystem console at `/setup?force=1` for authenticated platform administrators (tenant administrators and anonymous callers denied): sanitized status, health checks, migration preview, backups, releases/uploads, runs/logs and controls for package deployment, verified restore, previous-release restore, overwrite repair and clean reset.
- Added non-destructive **Overwrite Repair & Update**: requires administrator session, setup CSRF, step-up, explicit authorisation and exact phrase `REPAIR AND UPDATE`; blocks unsafe states, acquires the repair lock, creates/verifies a `pre_repair` backup, snapshots the release, re-applies code/schema/table/database migrations, optionally stages/applies an uploaded release while preserving protected files/data/secrets/uploads, health-checks and reports schema/file changes.
- Added explicit destructive **Clean Reset**: requires administrator session, setup CSRF, step-up, warning acknowledgement, explicit authorisation and exact phrase `CLEAN RESET ALL DATA`; validates the Application Base URL before any drop, acquires the reset lock, creates/verifies a `pre_reset` backup, drops/recreates tables, re-runs migrations, provisions the built-in accounts with permanent identities and supplied passwords or randomly generated temporary passwords (which must be changed at first sign-in), reapplies organisation/module/settings/host binding, verifies protected config hashes and uploads, audit logs and returns credentials only when explicitly requested.
- Added setup install-state gating that never treats an existing production database as a fresh install. For an unlinked existing database, setup now offers verified **Safe Repair existing database** (`setup?action=repair_existing`) — requires existing ROOT/administrator credentials, POST+CSRF, rate limiting (5/10 min), acknowledgement checkbox and exact phrase `REPAIR DATABASE`; creates/verifies a protected `pre_repair` backup, applies additive migrations only (missing tables/columns/indexes), verifies no table was removed and the schema matches the codebase, writes missing config/lock only when absent, re-verifies credentials, records `installation_repaired` audit history and redirects to the portal while preserving all customer data, settings, secrets and uploads. Verified **Recover & Link** remains for complete schemas missing only config/lock. Installed systems expose only the authenticated ecosystem console for repair, clean reset and package deployment.
- The two built-in accounts are auto-provisioned during setup with permanent identities and operator-supplied or randomly generated one-time passwords: platform administrator username `root`, full name `ROOT`; administrator username `admin`, full name `Administrator`. Full names/usernames cannot be renamed through the profile or staff APIs, and sign-in accepts uppercase `ROOT`/`ADMIN` aliases.
- Setup now auto-detects the current request origin into Application Base URL; when the detected or entered address is not a valid production FQDN, the wizard shows an explicit **Is this a demo?** checkbox. Confirming accepts and binds only exactly `https://demo.oxyfit.app`, while non-demo installs still require a production FQDN.
- Branding now uses only the 19 source files from the official OxyFit Brandkit across Core, Public, Docs and Legal; non-source background/social artwork was removed and legacy icon paths were replaced with byte-identical source assets. The five official backgrounds (Ground, Strength Story, Strength, Studio, Yoga) are bundled with their exact source filenames.

### Security
- Repair and clean reset are protected by authenticated platform administrator sessions, setup CSRF, step-up re-authentication, exact typed confirmation phrases, rate limiting, verified pre-operation backups, deployment locking, protected config hash checks, tenant denial and audit logging; no destructive reset can run silently.

### Documentation
- Documented ZIP creation, deployment workflow, single-page first-time installation, safe existing-database repair, verified recovery, existing upgrades, overwrite repair/update, clean reset safeguards, ecosystem console, backup verification, explicit restore, previous-release recovery, rollback, migration authoring and troubleshooting in `DEPLOYMENT.md`, `INSTALL.md` and `HOSTING.md`.

## [2.1.0] — 2026-12-27 — Ecosystem release 2026.12.27

### Features
- Restored the verified historical public pricing presentation (Monthly ₹1,799, 3 months ₹5,099, 6 months ₹9,699, Yearly ₹17,990) with every product feature included in every billing cycle.
- Added a server-validated branch pricing calculator with included branch, additional branch charges, configurable branch packages (3-branch 10% discount tier), tax breakdown and Enterprise enquiry handling.
- Added authorised platform pricing management for root, tenant administrators and configured pricing managers, including pricing version history and audit logging.
- Added immutable subscription pricing snapshots; issued subscriptions and invoices are not silently changed by later pricing configuration updates.
- Added shared ecosystem release metadata, compatibility matrix and per-project version/changelog files, with Core, Public, Docs and Legal site software versions aligned at `2.1.0` (legal policy set aligned at `2.1.0`, still a draft pending legal review).
- Restored the Public header navigation with Product and Services mega menus, Pricing, a Company dropdown listing About, FAQ, Contact and Bug Tracker in that order, and a Contact Us header button linking to https://www.oxyfit.org/contact, plus the Product, Features, Services, Demo and FAQ pages.

- Added professional customer invoice and payment receipt generation, with optional tax settings that render a GST-inclusive tax breakdown, GSTIN, payment details and amount in words when enabled.
- Added professional staff payslips with admin/root payroll access, salary transaction records, duplicate/invalid guards and branded payslip email layout.
- Added referral tracking with referral codes, referrer details, configurable bonus settings (percentage or fixed, tenant-scoped) and qualifying/payout lifecycle, plus salesperson attribution on students, admissions and enquiries.
- Replaced all OxyFit brand assets across Core, Public, Docs and Legal with the official OxyFit Brandkit and bundled only its source assets: light/dark logo marks (SVG and PNG), transparent icon SVG, app icon PNG, favicon ICO, five official backgrounds (Ground, Strength Story, Strength, Studio, Yoga), default member avatar (`user.jpg`), reference logo preview, Excel invoice/payslip templates, PowerPoint presentation template and Word proposal/letterhead templates.
- Added a downloadable **Brand kit** page at `/branding` on the Public website and linked it from the footer Resources column and Docs branding guide; Core login defaults to the official OxyFit Studio background and brand ink `#0F172B` is aligned across Core, Public, Docs and Legal.

### Improvements
- Rebuilt the Public website header, footer and design tokens; footer logos enlarged approximately 40% with Documentation link, CONZEX copyright wording and CIN.
- Unified Docs and Legal headers, footers, typography and components with the Public design language; Docs and Legal header CTA renamed to Contact Us and all Contact links made absolute.
- Removed installation wizard and backend setup-guide references from documentation and public pages.
- Aligned the displayed Legal site/policy version with Core, Public and Docs at `2.1.0` while preserving draft legal-review notices.
- Updated restored Public marketing pages to the shared design, central contact details and current legal URLs; duplicate Public legal pages remain on legal.oxyfit.org.
- Removed mobile-app promotional store badges from the Public footer while keeping Core mobile infrastructure intact.

### Fixes
- Fixed `400 — Unrecognized host` on freshly installed deployments: setup auto-detects the current request origin into Application Base URL and requires an explicit production FQDN validated server-side by `oxyfitValidateSetupHost()` (rejecting reserved public/docs/legal/app hosts, localhost/IPs and non-production suffixes). When the detected or entered address is not a valid production FQDN, an explicit **Is this a demo?** checkbox is offered; confirming accepts only exactly `https://demo.oxyfit.app`. The validated URL is persisted as `appBaseUrl`, used dynamically for site/cron links, and binds the default organisation only to that host — never to `HTTP_HOST`.
- Removed the obsolete unconditional `demo.oxyfit.app` default-tenant fallback: `demo.oxyfit.app` resolves to the provisioned `demo` organisation managed by `scripts/setup_demo_tenant.php` (which releases any default-tenant claim), or to the default organisation only for an explicitly confirmed demo setup; it returns `400` otherwise, never serves the public website and displays the exact demo sign-in note.
- Fixed stale Public clean-URL tests, obsolete links and pricing FAQ references.
- Fixed stale Docs call-to-action styles and links.
- Removed duplicate ownership/CIN blocks outside the footer copyright section.

### Security
- Public pricing quotes are recalculated server-side; client totals are ignored.
- Platform pricing management is restricted server-side; partial configuration updates preserve omitted keys.
- Pricing config changes are audit logged and pricing snapshots preserve issued amounts.

### Breaking changes
- Legacy Public `/solutions` URL now 301 redirects to canonical `/services`; duplicate Public legal pages (`/privacy`, `/terms`, `/cookie`) and unused `/company` and `/support` routes remain removed.
- Legal header no longer contains policy links; policy navigation remains in the Legal sidebar and Terms/Privacy/Cookies remain in the footer legal section.
- Additional-branch quotes require an authorised pricing manager to configure the per-branch rate first.

### Migration
- Additive database schema migration only: tax settings and tax-inclusive fee breakdown snapshots, referral tables/settings and salesperson attribution fields on students, pending admissions and enquiries.
- Existing schema, subscriptions, invoices, payments, students and staff records remain compatible.
- Platform pricing configuration is normalised with branchPackages, pricingManagers, fixed cycle prices and version history defaults.

## [2.0.0] — 2026-12-25 — Ecosystem release 2026.12.25
- Guided setup, strict domain separation, public website rebuild, docs portal, Central branding, module gating and earlier platform hardening. See `config/release_notes.json` history and Docs version history for the full 2.0.0 record.
