# OxyFit Final Delivery Report

**Date:** 2026-12-31 (UTC) · **Core version:** 2.1.0 (ecosystem release 2026.12.27) · **Scope:** Master Prompt chunks 1–6

This report closes the six-chunk programme. It states what was built, what was tested and how, and what is still outstanding. Every "Completed and tested" entry has an automated test that ran and passed on 2026-12-31; nothing is marked tested on the basis of appearance alone. Detailed evidence lives in the documents linked from each section.

**Bottom line.** The application code is complete for everything that does not depend on an outside party. The automated suites pass (section 24), and backup and recovery were verified on this installation (section 27). It is **not yet production-ready**: no payment gateway, SMTP, WhatsApp or OIDC credentials were supplied, so no real transaction or message was sent. MySQL/MariaDB execution, physical-device UAT and a staging upgrade rehearsal on a copy of production data are also still outstanding (sections 29 and 30).

## Commit references

| Chunk | Local commit | Contents |
|---|---|---|
| Earlier passes | `64f45dd` … `6392d89`, `6be2001`, `4687fcd`, `3925bdb`, `5c2cfbc`, `b923b3f` | Enterprise modules, setup/recovery, analytics, CRM board, refunds, GST, global sidebar, UI audit |
| 2 | `aa0c76c` | Secure provisioning, CRM conversions, commission, teams, triggers, reports, form builder rebuild |
| 3 | `c22b8aa`, `9ecc97c` | PT workflow, financial documents, memberships and check-in, gateway adapters, branch GST entities |
| 4 | `d9ccbec` | Coupons at checkout, messaging consent, role dashboards, inventory, export centre, logs, demo data |
| 5 | `6bf0ddb` (mirrored to Core `1ff7ae4`, Docs `40a94e1`, WWW `8db301c`) | Security policies, scoped Danger Zone, ROOT upgrades with maintenance mode, geo sign-in exceptions |
| 6 | The commit containing this report (see `git log`) | Job role templates, role scoping fixes, role matrix suite, backup drill, response-time probe, state tests, this report |

## Feature classification

| Feature | Status | Evidence |
|---|---|---|
| Left-aligned titles, consistent headers and actions, no overlaps, responsive layout | Completed and tested | UI audit: 12 roles × 3 viewports, 0 issues (section 25) |
| Global sidebar with icons, titles and collapsible groups | Completed and tested | Browser smoke, UI audit |
| ROOT shown as ROOT, hidden from tenants | Completed and tested | Role matrix suite (staff list, user directory), VAPT suite |
| Backend RBAC for the 7 built-in roles | Completed and tested | Role matrix: 19 endpoints × 13 identities |
| Custom roles, clamped to base-role ceiling | Completed and tested | Role matrix, enterprise and VAPT suites |
| Job role templates (Sales Manager, Sales Executive, Trainer, Fitness Coach, Accounts & Finance) | Completed and tested | Role matrix (seeded per organisation, permissions, scoping), UI audit |
| Tenant and branch isolation | Completed and tested | Role matrix, VAPT, core suites |
| CRM Kanban board | Completed and tested | Browser smoke (stage move persists) |
| Lead transfers preserving original-owner attribution | Completed and tested | Enterprise and VAPT suites (section 9) |
| Multiple sales teams | Completed and tested | Enterprise suite |
| Dynamic form builder with server-side validation | Completed and tested | `run_tests.php`, core suite |
| Background sync without page reloads | Partially implemented | No full-page reloads; about 49 actions still refetch the dataset (Known Limitations 49) |
| PT management, confirmation and substitution | Completed and tested | Enterprise suite |
| Separate PT invoices and trainer settlement statements | Completed and tested | Enterprise suite |
| Brand Kit Excel templates preserved | Completed and tested | SHA-256 identical across 4 copies and the Branding repository (section 13) |
| PDF invoices, receipts, credit notes and payslips | Completed and tested | Enterprise and GST suites |
| Stripe, Razorpay, Cashfree, BillDesk and Paytm adapters | Implemented but awaiting credentials | Refund suite against stubbed provider HTTP; no sandbox or live transaction |
| Refunds and reconciliation | Implemented but awaiting credentials | Manual payout path tested end to end in the browser; gateway refund APIs stubbed |
| Net banking only through a configured gateway | Completed and tested | Core suite |
| Manual bank transfer with UTR and proof, staff-verified | Completed and tested | Hardening and HTTP suites |
| GST per branch (GSTIN, CGST/SGST/IGST) | Completed and tested | GST suite, browser smoke |
| E-invoicing (IRN), GSTR filing | Not implemented | Known Limitations 23 |
| Coupons (bulk, expiry, limits) and referrals | Completed and tested | Core suite, browser smoke |
| Support tickets and Bug Tracker | Completed and tested | Core and HTTP suites |
| Data Export Centre respecting permissions | Completed and tested | Operations suite, role matrix |
| Audit logs with UTC timestamps and before/after values | Completed and tested | Core, operations and VAPT suites |
| Demo data showing real records, isolated from customers | Completed and tested | Core and operations suites |
| Security policy preservation on update | Completed and tested | Security policy suite |
| Danger Zone (scoped, verified backup first, ROOT-only) | Completed and tested | Core suite (isolated databases), role matrix |
| ROOT-only upgrades with maintenance mode and rollback | Completed and tested | Deployment engine and API suites (fixtures; no production upgrade) |
| UTC login clock | Completed and tested | Browser smoke |
| Sales sign-in within 2 km with manager exception | Completed and tested (code); not field-tested | Enterprise and VAPT suites; physical devices not used |
| Messaging consent, opt-out and automations | Implemented but awaiting credentials | Operations suite; no real WhatsApp or email sent |
| Meta WhatsApp Cloud API | Implemented but awaiting external provider approval | Requires a Meta app, a verified business and approved templates |
| SMTP email delivery | Implemented but awaiting credentials | Clear error when unconfigured |
| OIDC / Google sign-in | Implemented but awaiting credentials | Hardening suite (stubbed) |
| Backup, integrity verification and restore | Completed and tested | Deployment engine suite and the drill on this installation (section 27) |
| Inventory, POS and equipment | Completed and tested | Operations suite |
| Membership renewal, freeze and check-in rules | Completed and tested | Memberships suite |
| RFID or biometric device drivers | Not implemented | Method labels only (Known Limitations 34) |
| Native iOS, Android, Windows or macOS apps | Not implemented | `/api/v1` is ready for future clients |
| Commission payout workflow | Not implemented | Commission is calculated and attributed only |
| MySQL/MariaDB runtime verification | Blocked | No MySQL server in this environment; staging rehearsal required |
| Per-tenant payment gateway credentials | Not implemented | Gateways are platform-wide (Known Limitations 25) |

## 1. Full audit

The initial audit inventoried every module, route and screen, then fixed defects as each chunk was implemented. Method, inventory and residual risks are in `docs/AUDIT_REPORT.md`. Defects found during verification, including several visible only in a browser, are listed in `docs/CORE_PLATFORM_REPORT.md` ("Defects found and fixed during verification") and in section 4 below.

## 2. Architecture

A PHP 8 (minimum 8.0) monolith serving a single-page interface (`index.php`, `app.js`, `assets/enterprise*.js`), backed by SQLite or MySQL. `api/router.php` applies, in order: CSRF, authentication, maintenance mode, forced password change, then 21 route files (about 420 route matchers). Business logic sits in `includes/services/`. No Docker, Redis or long-running Node process is required; scheduled work runs from `api/cron.php`. The optional WhatsApp bridge is a separate Node service. Details are in `docs/EXISTING_ARCHITECTURE.md`.

## 3. Database

150 tables on the current schema. All enterprise changes are additive (`includes/enterprise_schema.php`): new tables, columns, indexes and seed rows only, applied idempotently at bootstrap. Job role templates are seeded per organisation and only when missing, so tenant edits are never overwritten. There are no destructive migrations and financial and audit history is never rewritten. Assessment: `docs/DATABASE_ASSESSMENT.md`.

## 4. Bugs

Chunk 6 found and fixed these real defects, each now covered by a test that fails without the fix:

- **Custom roles based on Staff saw branch-wide data.** A Trainer or Fitness Coach custom role was treated as a manager-level role in PT, finance and CRM scope checks, so it saw every PT session, payslip list and follow-up in the branch instead of its own. A new `oxyfitScopeRoleKey()` in `includes/auth.php` resolves custom roles based on Staff, Front Desk or Member to their base role for record scoping (36 call sites). Custom roles based on management roles keep their own key so they do not inherit hard-coded management grants.
- **Custom trainers missing from the trainer picker.** The PT trainer list only included built-in Staff and Branch Manager accounts.
- **CRM hidden for Sales custom roles in the interface.** The front end hard-coded the CRM role list, so Sales Manager and Sales Executive had no CRM menu although the API allowed it. The session now carries a server-computed `crmAccess` flag.

Earlier chunks' defects are listed in `docs/CORE_PLATFORM_REPORT.md` and `CHANGELOG.md`.

## 5. UI repair

Shared page headers, left-aligned titles, bounded modals, a single scroll container, responsive tables and a bottom bar that never covers content. The UI audit opens every sidebar destination of every role at desktop (1440×900), tablet (834×1112) and phone (390×844) sizes. It checks for horizontal overflow, whole-page scroll, missing or misaligned headers, off-screen or overlapping buttons and JavaScript errors. Result: section 25.

## 6. Sidebar

One global sidebar with icons, titles and collapsible groups that remember their state; workspace modules appear as sidebar groups with no nested in-page navigation. Menu visibility comes from server-checked permissions, but the server enforces access regardless of the menu. Evidence: browser smoke ("Sidebar groups expand and collapse", "only highlighted item", "stays collapsed after reload").

## 7. RBAC

Roles: ROOT (internal), Administrator, Global Manager, Branch Manager, Staff, Front Desk, Member, plus organisation-defined custom roles. Five job role templates are now seeded into every organisation as editable custom roles:

| Template | Base role | Data visibility | Main permissions |
|---|---|---|---|
| Sales Manager | Branch Manager | Team | Enquiries (approve/export), sales teams, handover approval, CRM reports, coupons view, geo override |
| Sales Executive | Front Desk | Assigned | Enquiries create/edit, members create, communications |
| Trainer | Staff | Assigned | Members view, attendance, schedules, PT create/edit, BMI |
| Fitness Coach | Staff | Assigned | Members view, BMI create/edit, PT view, schedules |
| Accounts & Finance | Global Manager | Branch | Payments, expenses, ledger, payroll, payslips, PT finance and settlements, customer invoices, reports |

`tests/test_role_matrix.php` signs in one real account per role (13 identities including ROOT and an organisation-defined custom role). It checks 19 endpoints for each against an expected allow/deny table, then verifies escalation refusal, branch and organisation isolation, ROOT invisibility, PT session scoping, self-only payslips, export permissions, ROOT-only Danger Zone and deployment, and the `crmAccess` flag. Result: 48 passed, 0 failed. Full matrix: `docs/RBAC_PERMISSION_MATRIX.md`.

## 8. CRM

Leads with codes, stages, scoring, sources and campaigns, a Kanban pipeline board, multiple teams, follow-ups and calendar, automations, conversions with commission, and reports. Workflow: `docs/CRM_WORKFLOW.md`.

## 9. Lead transfer test results

Executed in `tests/test_enterprise.php` and `tests/test_enterprise_vapt.php` (all passing):

- Temporary handover moves the current owner and preserves the original owner; due handovers auto-return to the original owner, with history kept.
- Auto-return is blocked when the original owner is unavailable and is flagged for manager review.
- A transfer by a non-manager needs approval, and ownership does not move until it is approved.
- A lead won under temporary cover is not returned after closing; the closer is recorded and the original owner attribution is never overwritten.
- Conversion records the covering closer and keeps the original owner.
- A rejected handover keeps the current owner; Front Desk cannot approve handovers; cross-tenant handovers are refused.

## 10. Form builder

One engine for every form purpose: field types, page breaks, conditional sections, field mapping, and routing to CRM enquiries, pending membership applications, PT profiles or staff onboarding. Every submission is validated and stored on the server. Evidence: `run_tests.php` and the core suite ("Membership registration form creates a pending application", "Enquiry links back to the form response").

## 11. PT

Scheduling, member confirmation, disputes, start and outcome, completion confirmation, and a trainer availability gate. Deadlines escalate a non-responsive member to management review so the trainer is never blocked indefinitely, and trainer leave and substitution require the member to re-confirm. Custom Trainer and Fitness Coach roles now see only their own sessions. Workflow: `docs/PT_WORKFLOW.md`; evidence: the enterprise suite and the role matrix.

## 12. PT billing

PT client invoices, packages, trainer rates and trainer settlement statements, which are explicitly not tax invoices. Partial payments, refunds and adjustments; immutable lines once issued; settlement approval and payment references. Evidence: enterprise and VAPT suites. Details: `docs/FINANCE_AND_PAYROLL.md`.

## 13. PDF

Invoices, PT invoices, receipts, credit notes, refund vouchers, trainer statements and payslips are produced by a pure-PHP PDF generator. Payslips (employee) and invoices (customer or vendor) are separate document types. The branded Excel templates `oxyfit-invoice.xlsx` (SHA-256 `e98bef54…`) and `oxyfit-payslip.xlsx` (`dbec26ca…`) are identical across Core, Public, Docs, Legal and the Branding repository, and have not been modified since `46c96ad`.

## 14. Payment gateways

Adapters for Stripe, Razorpay, Cashfree, BillDesk and Paytm with credential validation before activation, signed webhooks, and server-side amount confirmation. A membership is never activated from a browser redirect. Tested only against stubbed provider responses written from the providers' published documentation. **No sandbox or live transaction was made**, so every gateway is "Implemented but awaiting credentials".

## 15. Refunds and reconciliation

Maker-checker refund requests, gateway refund APIs, status polling, refund webhooks, failure and retry, manual payouts with a reference, one ledger debit per completed refund, and scheduled reconciliation of stale pending orders. The original payment record is preserved. Payment states covered by tests: success, failure, pending, authorized-not-captured treated as pending, stale pending resolved by the provider (timeout handling), and refund. Evidence: refund suite (99) and browser smoke (refund request, approval, payout, reconciliation run).

## 16. GST

Each branch can carry its own GSTIN (checksum-validated) and state. Invoices snapshot the supplier identity and split tax into CGST/SGST or IGST by place of supply, and historical invoices keep their original tax lines after configuration changes. Evidence: GST suite (38) and browser smoke (IGST invoice). Filing integrations are not implemented.

## 17. Coupons and referrals

Single and bulk coupon generation (collision-safe, capped per batch), expiry and start dates, usage and per-customer limits, branch scope, idempotent redemption, reversal, and referral coupons that the referrer cannot redeem themselves. Chunk 6 added explicit tests that an expired coupon and a not-yet-started coupon are refused at checkout and redemption. Evidence: core suite (142).

## 18. Export Centre

Twenty datasets as CSV, XLSX, PDF or JSON; field, branch, status and date filters; background jobs above 5,000 rows; requester-only download with SHA-256 check; files deleted after 7 days. Exports never include passwords, tokens or secrets. Members get no datasets. Evidence: operations suite and role matrix.

## 19. Audit and logs

UTC-stamped audit rows with actor, organisation, branch, request reference and before/after values. Audit, system, delivery and job logs share one Logs & Activity page. The audit trail cannot be purged while the retention policy is immutable. Evidence: core, operations and VAPT suites.

## 20. Demo

Twenty categories of demo data, marker-scoped to the demo organisation and removable without touching real records. Dashboards show non-zero figures from real demo rows. `scripts/setup_demo_tenant.php` now also provisions accounts for the five job role templates (passwords from environment variables only). Evidence: core and operations suites; the UI audit runs against this tenant.

## 21. Upgrade and migration

ROOT-only package upload, validation, verified pre-deployment backup, maintenance mode, additive migrations, cache reset, per-organisation migration status, health checks and automatic rollback of the code snapshot on failure. Evidence: deployment engine (243) and deployment API (37) suites on fixture installations. No production upgrade was run. Rollback procedure: `docs/BACKUP_AND_ROLLBACK.md`.

## 22. Dependency audit

- PHP: no Composer dependencies.
- Front-end libraries are vendored with recorded versions and SRI hashes, and no CDN scripts are loaded. Tailwind is compiled from `tools/frontend`.
- `npm audit` on 2026-12-31 found 0 vulnerabilities in `tools/frontend` and 0 in `whatsapp-bridge`.
- The WhatsApp bridge uses Baileys, an unofficial library (Known Limitations 41).

## 23. Security/VAPT

- Server-side authorisation on every route; ROOT protections; custom-role ceilings.
- CSRF; rate-limited sign-in; forced password change; no fixed default passwords in source.
- Signed webhooks; sanitised error messages; whitelisted dynamic sorting.
- CSV formula neutralisation; deny rules for uploads, backups and tooling.
- Retired bulk sync endpoint.
- Server-side geolocation validation with no IP-only decisions.

A scan of the web-reachable PHP for `eval`, `unserialize`, `system`, `passthru`, `proc_open` and shell execution found only fixed, escaped commands behind ROOT or cron-secret authorisation. VAPT suite: 107 passed. Report: `docs/SECURITY_VAPT_REPORT.md`. No external penetration test has been performed.

## 24. Automated test results

Executed on 2026-12-31, each suite on its own throwaway database:

| Suite | Result |
|---|---|
| `tests/run_tests.php` | 374 passed, 0 failed |
| `tests/test_core_platform.php` | 142 passed, 0 failed |
| `tests/test_deployment_api.php` | 37 passed, 0 failed |
| `tests/test_deployment_engine.php` | 243 passed, 0 failed |
| `tests/test_enterprise.php` | 369 passed, 0 failed |
| `tests/test_enterprise_vapt.php` | 107 passed, 0 failed |
| `tests/test_fitness_platform.php` | 29 passed, 0 failed |
| `tests/test_gst.php` | 38 passed, 0 failed |
| `tests/test_hardening_regressions.php` | 129 passed, 0 failed |
| `tests/test_memberships.php` | 32 passed, 0 failed |
| `tests/test_migration_rbac.php` | 26 passed, 0 failed |
| `tests/test_operations.php` | 110 passed, 0 failed |
| `tests/test_refunds.php` | 99 passed, 0 failed |
| `tests/test_role_matrix.php` (new) | 48 passed, 0 failed |
| `tests/test_security_policy.php` | 28 passed, 0 failed |
| `tests/test_setup_recovery.php` | 59 passed, 0 failed |
| `tests/browser_smoke.mjs` | 38 passed, 0 failed |
| `tests/ui_audit.mjs` | 1,134 page views, 0 issues |
| `scripts/verify_backup_restore.php` | 15 passed, 0 failed |
| `tests/perf_probe.php` | 13 endpoints, all 200 within budget |

Total: 1,870 PHP assertions and 38 browser checks, all passed. The §36 functional areas map to these tests as follows:

| Area | Where it is tested |
|---|---|
| CRM ownership transfers and attribution | Enterprise and VAPT suites |
| Form builder | `run_tests.php` and core suite |
| PT confirmation and substitution | Enterprise suite |
| Payments: success, failure, pending and timeout | Refund suite |
| Refunds | Refund suite and browser smoke |
| Manual bank verification | Hardening suite and `run_tests.php` |
| Coupon generation and expiry | Core suite |
| Branch tax | GST suite |
| Exports | Operations suite and role matrix |
| Demo imports | Core and operations suites |
| Upgrade and rollback | Deployment engine suite |
| Danger Zone | Core suite (isolated databases) |
| Roles and permissions | Role matrix |
| Empty, error and loading states | Browser smoke |

## 25. Manual test results

These were run by driving a real headless Chrome session through the real login form and then inspecting the screenshots; they are not unit tests:

- Administrator sign-in, dashboard analytics, pipeline board stage move, coupon batch, refund request through payout, reconciliation run, GST invoice issue and sidebar navigation (browser smoke screenshots).
- **Loading, error and empty states:** the PT Packages request was held to confirm the loading indicator, failed with a simulated 500 to confirm a readable error with a Retry button and no stack trace, then retried to confirm the empty-state message.
- **CRM visibility for the job role templates:** after the fix, Sales Manager and Sales Executive have the full CRM menu (pipeline board, leads, handovers, follow-ups, teams, reports), while Accounts & Finance has the finance set and no CRM.
- **UI audit:** every role signed in through the real login form and every sidebar destination was opened at desktop, tablet and phone sizes. That is 1,134 page views (ROOT 70, Administrator 62, Global Manager 48, Branch Manager 39, Front Desk 34, Accounts & Finance 23, Sales Manager 22, Sales Executive 22, Staff 17, Trainer 17, Fitness Coach 13, Member 11 per viewport), with 0 layout issues and 0 JavaScript errors.

Not performed: physical iOS or Android devices, Safari and Firefox, and real geolocation permission prompts.

## 26. Performance

`tests/perf_probe.php` loads the demo organisation plus 5,000 members, 20,000 payments, 2,500 enquiries and 50,000 audit rows, signs in, and times 13 endpoints seven times each on PHP's single-process development server:

| Endpoint | Median | Response size |
|---|---|---|
| Session check | 6 ms | 3.5 KB |
| Members | 7 ms | 117 KB (paginated) |
| Enquiries | 7 ms | 224 KB |
| CRM pipeline board | 10 ms | 55 KB |
| Business analytics | 36 ms | 4 KB |
| Audit log | 38 ms | 185 KB (paginated) |
| Payments (`/api/financials`) | 65 ms | **12.8 MB** |
| Full data load (`/api/db`) | 89 ms | **8.7 MB** |

Sign-in took 180 ms, including bcrypt. Response times are well within budget, but the payments list and the full data load return every row with no pagination. At this volume that means megabytes per load, which will be slow on mobile networks (Known Limitations 58). This is a development-server baseline, not a production load test.

## 27. Backup and recovery verification

`scripts/verify_backup_restore.php` was run against this installation's real database (`oxyfit_manager.sqlite`, 150 tables, 6,582 rows) using the same engine ROOT uses:

- The backup of the database, configuration and uploads was created and self-verified: 17 files, row counts matching the live database.
- Independent verification passed: manifest checksum, per-file SHA-256, SQLite `integrity_check` and row counts. The manifest contains no secret values.
- A tampered copy failed verification and was refused for restore; a restore without explicit authorisation was refused.
- An authorised restore into an isolated directory succeeded and created a pre-restore safety backup first.
- After restore, every table had the same row count; members, payments, invoices, enquiries, audit logs, users, payslips and refunds were identical row by row. All uploads and all 5 configuration and secret files had matching SHA-256 hashes.
- The live database was not modified: the drill opens it query-only and redirects its own audit writes to a scratch file, and the file hash, every row count and the critical row sets were unchanged afterwards.

Result: 15 passed, 0 failed. Two `backup_restored` audit rows written by early runs of the drill, before it redirected its audit writes, remain in the local development database; they are accurate records and were not deleted. For MySQL the drill exits with instructions; MySQL restore must be rehearsed on staging.

## 28. Deployment instructions

1. Take and verify a backup (database, `config/`, `uploads/`) with the deployment console, or follow `docs/BACKUP_AND_ROLLBACK.md` section 2. Run `php scripts/verify_backup_restore.php` on a staging copy.
2. Rehearse the upgrade on staging with a sanitised copy of production on the target MySQL/MariaDB version.
3. As ROOT, upload the release package in the deployment console. The engine validates it, backs up, enables maintenance mode, migrates, health-checks and rolls back the code on failure.
4. Configure cron for `api/cron.php`, HTTPS, and host deny rules for `uploads/` and `backups/` (Nginx needs equivalents of the `.htaccess` rules).
5. Rotate the `root` and `admin` passwords on any installation provisioned before fixed passwords were removed.
6. Post-deploy: run the checks in `docs/DEPLOYMENT_GUIDE.md` section 5.

Rollback: `docs/BACKUP_AND_ROLLBACK.md` sections 4 and 5. Code rollback is preferred; a database restore needs explicit authorisation and the `RESTORE VERIFIED BACKUP` phrase.

## 29. External dependencies

| Dependency | Needed for | Status |
|---|---|---|
| Payment gateway accounts (Stripe, Razorpay, Cashfree, BillDesk, Paytm) | Online payments, refunds | Credentials not supplied |
| SMTP provider with SPF and DKIM | Email invoices, notifications | Not supplied |
| Meta WhatsApp Cloud API (business verification, templates) | WhatsApp messages | Awaiting provider approval and credentials |
| OIDC or Google client | Single sign-on | Not supplied |
| MySQL/MariaDB staging server | Runtime verification | Not available |
| HTTPS hostnames and DNS | Production, browser geolocation | Not configured by this work |
| Host cron | Reminders, reconciliation, background exports | Must be configured on the host |
| Legal and accounting review | Policies, consent wording, invoice compliance | Pending |

## 30. Known limitations

The complete list is in `docs/KNOWN_LIMITATIONS.md` (items 1–60). The most important are:

- No real payment, refund or message was sent (no credentials).
- MySQL/MariaDB runtime and a production-copy upgrade rehearsal are outstanding.
- No physical-device, Safari or Firefox testing.
- Unpaginated payments list and full data load (8–13 MB at 5,000 members).
- About 49 actions refetch the whole dataset after saving.
- The CSP allows inline scripts.
- Gateway credentials are platform-wide.
- No native apps, RFID or biometric drivers, commission payout, or GST filing integration.
- Old fixed passwords remain in public Git history and must be rotated.
