# OxyFit Final Delivery Report

**Date:** 2026-12-31 (UTC) · **Core version:** 2.1.0 (ecosystem release 2026.12.27) · **Scope:** Master Prompt chunks 1–6

This report closes the six-chunk programme. It states what was built, what was tested and how, and what is still outstanding. Every "Completed and tested" entry has an automated test that ran and passed on 2026-12-31; nothing is marked tested on the basis of appearance alone. Detailed evidence lives in the documents linked from each section.

**Bottom line.** See section G: **RELEASE CANDIDATE — EXTERNAL VERIFICATION PENDING**. Sections A–G record the production readiness verification of 2026-12-31. Sections 1–30 below are the Chunk 1–6 delivery record; where a figure there was superseded by this pass, the section says so.

---

## Ecosystem UI/UX rebuild — shell, branch context, setup and GTM (2027-01-01)

Guide: `docs/NAVIGATION_SEARCH_AND_DASHBOARDS.md`. Evidence: `docs/TEST_RESULTS.md` section 0-eco.

| Requirement area | Status | Evidence |
|---|---|---|
| A. Expanded permanent desktop/tablet sidebar, no rail/flyout/collapse, all authorised items visible, independent scrolling; mobile bottom nav + grouped More sheet | Completed and tested | `test_navigation_ui.mjs` (407), `ecosystem_visual_qa.mjs` (36) |
| B. No page/dashboard title or breadcrumbs in header; search left, branch selector/notifications/help/profile right; fixed-size non-clipping controls | Completed and tested | `test_navigation_ui.mjs`, `ecosystem_visual_qa.mjs` header clipping/width checks |
| C. Full-height fixed shell, flexible main, independent scrolling, no body scroll/double scrollbars/horizontal overflow; popovers not clipped | Completed and tested at all 8 target viewports | `ecosystem_visual_qa.mjs` |
| D. Branch selector: All Branches within scope, individual branches, persistence across refresh/sign-in, clear indicator/reset, server-side per-request branch enforcement, scoped reload of dashboards/search/reports, safe permission-loss reset, hidden for ROOT/member | Completed and tested | `test_branch_scope.php` (36), `test_branch_ui.mjs` (27) |
| E. Role-aware dashboards for all tenant roles/custom roles with real scoped data; ROOT keeps platform dashboard | Completed (existing role home) and re-verified under branch context | `test_global_search.php` (85), `test_branch_scope.php`, `test_navigation_ui.mjs` |
| F. Setup wizard repair/simplification (single-page sections, SMTP not blocking, data preserved, non-destructive, CSRF/session, completion lock, no HTML credentials, one-time session download, ROOT/admin separation) | Completed and tested | `test_setup_install.php` (58), `test_setup_recovery.php` (59) |
| G. GTM isolation (exact-host containers, single load, noscript after `<body>`, consent defaults/update, no PII/tokens/query strings, controlled events, SPA dedupe, no GTM on Docs/Legal/localhost) | Completed and tested in helpers, browser localhost and Node VM; live Tag Manager workspace not verified | `test_gtm.php` (121), `test_gtm_client.mjs` (62) |
| H. Official branding and visual consistency across Core/WWW/Docs/Legal without merging products or removing existing features | Completed and tested for layout/flow/print/mobile nav | `ecosystem_visual_qa.mjs`, `ecosystem_ui_flow.mjs` (21) |
| I. Regression (PHP SQLite 27 suites, 2,508 assertions; 7 browser/client suites, 609 checks) | Completed locally; MySQL/MariaDB not rerun in this pass | `docs/TEST_RESULTS.md` section 0-eco |
| J. Documentation and changelog | Completed | this section, navigation guide, test results, known limitations 84–86, changelog |
| Live GTM containers, production hostnames, Safari, physical devices, live SMTP/payment/OIDC | **Not verified** | Known Limitations 84–86 |

---

## SaaS transformation status (updated 2027-01-01)

This section supersedes the earlier readiness figures for the SaaS roadmap only; the Chunk 1–6 delivery record below is unchanged.

- **Phase 0 — Discovery and baseline:** done; audit and baseline documents written.
- **Phase 1 — Category and feature engine:** done; 8 canonical categories, registry-driven route gating, plan entitlements, branch limit, controlled category switching and feature switches. Verified in `tests/test_category_engine.php` (58 assertions).
- **Phase 2 — Shared booking foundation:** done; additive booking schema, sessions with transactional capacity, ordered waitlist and promotion notification, class packs with credit ledger and refunds, bookable resources with overlap refusal, and category-restricted coaching batches over `training_batches` / `batch_members`. API-only; no booking screen was added in this phase. Verified by `tests/test_booking.php` (53 assertions) and six new parallel scenarios in `tests/test_concurrency.php` (14 assertions total).
- **Full regression after Phase 2:** SQLite 2,115 passed, 0 failed; MySQL 8.0.46 1,785 passed, 0 failed; MariaDB 10.6.28 1,785 passed, 0 failed. Three MySQL/MariaDB snapshot races found during this work (D9–D11 in `OXYFIT_KNOWN_DEFECTS.md`) were fixed before the final runs.
- **Not production-ready yet:** Phases 3–9 of `OXYFIT_IMPLEMENTATION_ROADMAP.md` remain planned/not started (subscriptions, category depth, guardian portal, reporting, security/performance review, release readiness). No production-readiness claim is made for the SaaS transformation.
- **Official repositories:** the official repository targets were supplied on 2027-01-01. This Phase 2 state was pushed to `main` on `https://github.com/OxyFit/Core`; `OxyFit/WWW`, `OxyFit/Docs`, `OxyFit/Legal` and `OxyFit/Branding` were verified as already synchronized with this workspace (`public/`, `public/docs/` plus `_domains.php`, `legal/`, and `assets/brandkit/` plus the Branding README/.gitignore respectively). Nothing was pushed to the legacy `sumit-kumawat/oxyfit` origin. Remaining blockers: no production database copy or live payment/SMTP/WhatsApp/OIDC credentials were supplied; legal policies remain drafts pending qualified legal review; physical-device/Safari UAT was not possible here. The four project release archives and `Oxyfit_SaaS.zip` were rebuilt from this state; status details are in `SAAS_IMPLEMENTATION_PROGRESS.md` and `TEST_RESULTS.md`.

---

## Navigation, global search and role dashboards (2027-01-01)

Guide: `docs/NAVIGATION_SEARCH_AND_DASHBOARDS.md`. Evidence: `docs/TEST_RESULTS.md` section 0-nav. Residuals: Known Limitations 79–83.

| Requirement area | Status | Evidence |
|---|---|---|
| A. Global record search over authorised business records, grouped, with icon, identifier, branch, detail, status and link | Completed and tested | `test_global_search.php`, `test_navigation_ui.mjs` |
| A. Server-side RBAC, tenant, branch, ownership and module checks; crafted IDs, branches and types cannot widen results | Completed and tested on SQLite, MySQL and MariaDB | `test_global_search.php` (85/85 per engine) |
| A. Highlighting, empty state, keyboard navigation, Features & Navigation, recents, quick links | Completed and tested (interface) | `test_navigation_ui.mjs` |
| A. Performance: server-side, indexed, limits and paging, debounce, exact-ID and phone matching, loading/error states, stale-response protection | Completed and tested; indexes verified on each engine | `test_global_search.php`; browser check that only the latest query is highlighted |
| B. Sidebar: no collapsible groups, all authorised items visible, logical groups, icons, active highlight, tooltips, no empty groups or dead links, responsive | Completed and tested for all 12 demo roles | `test_navigation_ui.mjs` (every item clicked for six roles), `ui_audit.mjs` |
| C. Category terminology in groups, search labels and dashboards | Completed (uses the existing terminology engine) | member term in group label, search group label and KPI text |
| D. Role dashboards for every non-ROOT role, custom-role fallback, real KPIs with explanation and link, server-aggregate trend, working quick actions, no fabricated values | Completed and tested | `test_global_search.php` home checks, `test_navigation_ui.mjs` KPI click-through |
| E. Fixed full-height shell, independent scrolling, no document scroll, tablet and phone layouts | Completed and tested at 1440, 834 and 390 px | `test_navigation_ui.mjs` |
| F. Consistent, accessible icons | Completed and tested (icon and accessible label on every item) | `test_navigation_ui.mjs` |
| G. Header: page context, data search, notification centre, help, profile menu with preferences and logout, branch context | Completed and tested; notification centre is figure-based (no per-user inbox, limitation 79) | `test_navigation_ui.mjs` |
| H. Reusable components, accessibility | Completed (`assets/app-shell.js` / `.css`, ARIA combobox and listbox, screen-reader trend table) | code review, browser checks |
| I. Role-by-role regression and security testing, ROOT tested separately; UI tests not used as security proof | Completed | three-engine regression: SQLite 2,293, MySQL 1,963, MariaDB 1,963 passed, 0 failed |
| J. Documentation and report | Completed | this section, guide, changelog, test results, known limitations |
| Safari, Firefox and physical devices | **Not verified** | limitation 83 |
| Production deployment | **Not verified** | — |

ROOT keeps its platform dashboard and navigation. Tenant dashboards, search and navigation expose no ROOT-only data; this is covered by the server-side suite, not by the browser test.

---

## Centralized alerting and notifications (2027-01-01)

Guide: `docs/ALERTING_AND_NOTIFICATIONS.md`. Evidence: `docs/TEST_RESULTS.md` section 0.

| Area | Status |
|---|---|
| ROOT Notifications & Alerts screen (9 tabs, ROOT only) | Completed and tested (API tests and headless-Chrome smoke test) |
| SMTP configuration, encrypted password, test connection, sender validation, test email | Completed and tested against the local SMTP sandbox |
| Recipients (TO, CC, BCC, scopes) and defaults | Completed and tested |
| Incident engine: deduplication, severity routing, escalation, recovery, quiet hours, maintenance windows | Completed and tested |
| Queue: retries, backoff, permanent failures, expiry, interrupted-send recovery, locking, SMTP self-monitoring | Completed and tested against the local SMTP sandbox |
| Signed cross-product ingestion and heartbeats | Completed and tested; reporters in WWW, Docs and Legal are inactive until a secret is issued and configured on each host |
| Form response emails | Completed and tested against the local SMTP sandbox |
| 28 branded templates with sandboxed preview | Completed and tested |
| Real delivery through `mail.oxyfit.org` to real inboxes | **Not verified** (no send was made to the real server) |
| Sender authorisation of `noreply@oxyfit.org` for `enquiry@oxyfit.org` | **Not verified** (needs the real server) |
| Production deployment | **Not verified** |

No simulated message is reported as delivered anywhere: the system records "accepted by SMTP", and the tests only ever reached the sandbox. **The SMTP password shared during development must be rotated before production** (Known Limitations 73).

---

## A. Executive summary

The production readiness pass re-verified the Chunk 6 baseline independently, ran everything on three database engines, rehearsed an upgrade, measured the pagination work, and added monitoring. It found and fixed six real defects:

- **Request-time migrations ran on every request.** That cost about 300 ms per request on MySQL and caused "database is locked" under parallel workers. Migrations now run when a build fingerprint changes (Known Limitations 65).
- **Parallel SQLite writers failed instantly.** They now queue: transactions start as `IMMEDIATE` on PHP 8.4+, and two read cursors that held stale snapshots are closed.
- **MySQL/MariaDB coupon over-redemption.** Ten simultaneous redemptions of one coupon for one invoice stored nine redemptions. Redemption now locks the coupon row and reads the latest committed redemptions, so exactly one is stored.
- **Invoice-number contention.** Simultaneous invoices returned errors because a failed sequence insert was silently swallowed. Contention now retries and genuine errors propagate.
- **Non-deterministic "oldest PT invoice".** Two invoices created in the same second could be consumed in either order. The invoice number is now the final tie-breaker.
- **Cashfree timestamps.** The millisecond webhook timestamp check was fixed (carried over from the previous session; `test_refunds.php`).

Everything that can be verified without an outside party has now been verified. Nothing has been verified against a real payment gateway, mail server, WhatsApp account or identity provider, because no credentials exist. No physical device or Safari test was possible here. A production-data upgrade rehearsal needs a sanitised copy of production.

## B. Repository status

| Repository | Branch | Commit before this pass | This pass |
|---|---|---|---|
| Local source (`Oxyfit_SaaS`) | `main` | `fdaaaf9` | The commit containing this report (see `git log`) |
| [OxyFit/Core](https://github.com/OxyFit/Core) | `main` (only branch) | `314bc0c` | Mirrored from the local commit; tests, `public/`, `legal/` and `.agents/` are excluded as before |
| [OxyFit/WWW](https://github.com/OxyFit/WWW) | `main` (only branch) | `8db301c` | No website changes in this pass |
| [OxyFit/Docs](https://github.com/OxyFit/Docs) | `main` (only branch) | `40a94e1` | No public documentation changes in this pass |
| [OxyFit/Legal](https://github.com/OxyFit/Legal) | `main` (only branch) | `48d3bbb` | Unchanged |
| [OxyFit/Branding](https://github.com/OxyFit/Branding) | `main` (only branch) | `65b9096` | Unchanged; Excel templates byte-identical to all 8 copies in Core (invoice `e98bef54…`, payslip `dbec26ca…`) |

No history was rewritten and nothing was force-pushed. The personal `origin` remote is not part of the delivery and was not pushed. The release zip excludes `config/app_key.php`, `config/local_dev_password.txt`, `config/database.php`, `config/installed.lock`, all `.sqlite` files, `.env` files, logs, WhatsApp sessions, uploaded files and backup contents. It keeps `config/database.php.example`, `config/app.php`, the `.htaccess` deny rules and the Brand Kit templates.

## C. Test results

Full tables are in `docs/TEST_RESULTS.md` section 0.

| Area | Result |
|---|---|
| PHP suites, SQLite (20 suites) | 1,970 passed, 0 failed |
| PHP suites, MySQL 8.0.46 (17 suites) | 1,640 passed, 0 failed |
| PHP suites, MariaDB 10.6.28 (17 suites) | 1,640 passed, 0 failed |
| Concurrency (simultaneous duplicate webhooks, coupon redemptions, invoice numbering and check-ins; 8-worker server) | 8/8 on each engine |
| Upgrade rehearsal v2.1.0 → candidate (isolated containers) | 43/43 on MySQL 8.0.46 and on MariaDB 10.6.28 |
| Negative security tests NEG-1 to NEG-12 | All pass on all three engines (`test_release_gates.php`) |
| Role matrix, 12 roles | 48/48 on all three engines |
| Backup and DR drill on this installation | 15/15; live database unchanged (SHA-256 before = after) |
| Browser smoke, Chrome 159 / Edge 159 | 44/44 each |
| Cross-browser flow, Firefox 162 (desktop plus phone and tablet emulation) | 13/13 |
| UI audit, 12 roles × desktop, tablet, phone (Chrome) | 1,134 page views, 0 layout issues, 0 JavaScript errors |
| Safari, physical phones and tablets | Not tested |
| `npm audit` | 0 vulnerabilities |

**Negative security tests (all automated):** NEG-1 cross-tenant access; NEG-2 cross-branch access; NEG-3 another trainer's PT session; NEG-4 another trainer's payslip (list, view, download, email, export); NEG-5 CRM access by trainer, member and staff; NEG-6 ID substitution in URLs and parameters; NEG-7 role deactivation and account disabling revoke live sessions; NEG-8 custom role cannot widen itself; NEG-9 exports without permission or across organisations; NEG-10 ROOT hidden and not reassignable by a tenant; NEG-11 Danger Zone limited to ROOT; NEG-12 GST report and exports unchanged by demo data.

**Pagination (Known Limitations 58)**, measured with 5,000 members, 20,000 payments and 50,000 audit rows, before (`fdaaaf9`) and after:

| Endpoint | Before | After |
|---|---|---|
| Payments list (`/api/financials`) | 12.8 MB, 64 ms | 32 KB per page (1.2 KB compressed), 9 ms |
| Payments deep page | Not paginated (12.8 MB) | 32 KB, 34 ms |
| Payments summary | Did not exist (404) | 20 ms |
| Start-up data (`/api/db`) | 8.65 MB, 95 ms | 5.2 MB decoded, 128 KB compressed, 97 ms |

The remaining 5.2 MB is the slim member directory, still loaded at start-up (partially resolved).

## D. Integration status

Full matrix, provider documentation review, blockers and step-by-step configuration: `docs/INTEGRATION_STATUS.md`.

| Integration | Code implemented | Simulated tests | Sandbox credentials | Sandbox transaction | Webhook | Refund | Reconciliation | Production credentials | Production transaction |
|---|---|---|---|---|---|---|---|---|---|
| Stripe | Yes | Pass | No | No | No | No | No | No | No |
| Razorpay | Yes | Pass | No | No | No | No | No | No | No |
| Cashfree | Yes | Pass | No | No | No | No | No | No | No |
| Paytm | Yes | Pass | No | No | No | No | No | No | No |
| BillDesk | Yes (signing only; JWE encryption not implemented, blocker B3) | Pass | No | No | No | No | No | No | No |

| Integration | Status |
|---|---|
| SMTP email | Implemented (profiles, test send, queue with retry, failure logging). No SMTP profile exists, so no email was sent. External blocker. |
| WhatsApp (Meta Cloud API / bridge) | Implemented, consent-gated; no credentials. External blocker. |
| OIDC / Google sign-in | Implemented; no identity provider configured. Not verified. |

"Simulated tests" means stubbed provider HTTP written from the providers' published documentation. No real payment, refund, webhook, email, WhatsApp message or OIDC sign-in took place.

## E. Limitations

The complete register is `docs/KNOWN_LIMITATIONS.md` (items 1–67). These are the items that affect release:

| ID | Description | Severity | Impact | Resolution | Status |
|---|---|---|---|---|---|
| 67 / 33 / 40 | No gateway, SMTP, WhatsApp or OIDC credentials; nothing verified externally | High (release gate) | Online payments, email and WhatsApp cannot be offered until verified | Configure sandbox credentials and run the sign-off in `INTEGRATION_STATUS.md` | Open (external) |
| 63 | BillDesk requests signed but not JWE-encrypted | High for BillDesk only | BillDesk may reject requests | Confirm the merchant profile with BillDesk; add JWE if required. Keep BillDesk disabled until then | Open |
| 1 | Upgrade not rehearsed on a copy of production data | High (release gate) | Unknown data-specific migration issues | Rehearse on a sanitised production copy with `tests/upgrade_rehearsal.php` procedure | Open (needs data) |
| 64 / 60 / 5 | Safari and physical devices not tested; geolocation prompts not tested | Medium | Device-specific defects possible | Enable Safari remote automation; human UAT on iPhone, iPad and Android | Open |
| 66 | Monitoring endpoints exist but are not wired to an alerting service | Medium | Failures go unnoticed | Configure per `OPERATIONS_RUNBOOK.md` | Open (operator) |
| 3 / 13 | Production hostnames, TLS and cron not configured | High (deployment) | Geolocation, scheduled work and secure cookies need them | Host configuration | Open (operator) |
| 58 | Member directory still loads at start-up | Medium | About 5 MB decoded (128 KB compressed) at 5,000 members | Front-end refactor of member pickers | Partially resolved |
| 61 | SQLite concurrent writes need PHP 8.4+ | Medium | Lock errors on PHP 8.0–8.3 with SQLite | Use MySQL/MariaDB for multi-user production | Documented |
| 62 | Dashboards count demo records; reports and exports exclude them | Low | Mixed demo and real figures on dashboards | Product owner decision | Decision needed |
| 26 | Old fixed passwords in public Git history | High for old installs | Pre-change installations exposed until rotated | Rotate `root` and `admin` passwords | Documented |
| 25 | Gateway credentials are platform-wide | Low | All tenants share one gateway account | Per-tenant configuration (future) | Open |
| 52 | CSP allows inline scripts | Medium | Weaker XSS defence in depth | Remove inline handlers (future) | Open |
| 10 | Legal and privacy review | High (compliance) | Compliance claims cannot be made | Qualified review | Open (external) |
| 2 | MySQL/MariaDB runtime | — | — | All suites pass on MySQL 8.0.46 and MariaDB 10.6.28 | Resolved |
| 65 | Migrations on every request | — | — | Fingerprint-gated migrations | Resolved |

## F. Deployment readiness

| Gate | Status |
|---|---|
| Automated suites on SQLite, MySQL 8.0.46, MariaDB 10.6.28 | Passed |
| Concurrency and duplicate-write safety | Passed |
| Upgrade, rollback and restore rehearsal (synthetic v2.1.0 data) | Passed |
| Upgrade rehearsal on production data | Pending (needs a sanitised copy) |
| Security regression (12 roles, NEG-1 to NEG-12) | Passed |
| Backup and DR drill | Passed; RPO, RTO, retention and off-site policy in `OPERATIONS_RUNBOOK.md` section 3 |
| Monitoring endpoints and incident runbook | Implemented and tested; external alerting not wired |
| Payment gateways sandbox and production | Pending (no credentials) |
| SMTP, WhatsApp, OIDC | Pending (no credentials) |
| Safari and physical devices | Pending |
| Production hosting, TLS, DNS, cron | Pending (operator) |
| Legal review | Pending |
| Production deployment | Not performed (no authorisation requested or given) |

## G. Verdict

**RELEASE CANDIDATE — EXTERNAL VERIFICATION PENDING**

The code, tests, database compatibility, upgrade path, security regression, recovery drill and monitoring meet the release bar on what can be verified internally. It is not "production ready" because the gates in section F that depend on outside parties are open: no real payment, email, WhatsApp or sign-in provider has been exercised, no production-data rehearsal was possible, and Safari and physical devices are untested.

---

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

*Updated 2026-12-31 (production readiness pass):* Firefox 162 was added (13-step flow including phone and tablet emulation), and all browser runs were repeated on the final code; see section C. Safari and physical devices remain untested.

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

*Superseded 2026-12-31:* the payments list is now paginated on the server and the start-up load is slimmed and compressed. Before and after figures are in section C.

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
| MySQL/MariaDB server | Runtime verification | Verified locally on MySQL 8.0.46 and MariaDB 10.6.28 (disposable containers); the production server version must be confirmed |
| HTTPS hostnames and DNS | Production, browser geolocation | Not configured by this work |
| Host cron | Reminders, reconciliation, background exports | Must be configured on the host |
| Legal and accounting review | Policies, consent wording, invoice compliance | Pending |

## 30. Known limitations

The complete list is in `docs/KNOWN_LIMITATIONS.md` (items 1–67); the release-relevant items are tabulated in section E. The most important are:

- No real payment, refund or message was sent (no credentials).
- A production-copy upgrade rehearsal is outstanding (MySQL/MariaDB runtime is now verified).
- No physical-device or Safari testing (Firefox is now covered).
- The member directory still loads at start-up (the payments list is now paginated).
- About 49 actions refetch the whole dataset after saving.
- The CSP allows inline scripts.
- Gateway credentials are platform-wide.
- No native apps, RFID or biometric drivers, commission payout, or GST filing integration.
- Old fixed passwords remain in public Git history and must be rotated.
