# Changelog

All four OxyFit projects are versioned independently and grouped by a shared ecosystem release identifier.
Compatibility details are published at https://docs.oxyfit.org/release-compatibility.

## [Unreleased] — Production ZIP Deployment, Upgrade & Recovery Engine

### Security
- BillDesk payments are no longer marked paid when the confirmation lacks an amount; like every other gateway, the confirmed amount must match the order, otherwise the order stays pending until the status check confirms it.
- Removed the fixed built-in account passwords from source. Setup and Clean Reset now use operator-supplied passwords (`OXYFIT_ROOT_PASSWORD` / `OXYFIT_ADMIN_PASSWORD` or reset input) or generate random temporary passwords, deliver them only through the one-time credentials download or reset response, and require a change at first sign-in. The previous fixed passwords remain in Git history: rotate the `root` and `admin` passwords on every installation provisioned before this change.

### Features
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
