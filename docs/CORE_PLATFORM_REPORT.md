# OxyFit Core Platform Pass — Implementation Report

**Date:** 2026-12-31 · **Branch:** `main` (local commits, not pushed) · **Environment:** macOS, PHP CLI and built-in server, headless Chrome; every test used a throwaway SQLite database. No production system or production data was touched.

**Status key:** **Done** = completed and tested · **Credentials** = awaiting external credentials · **Partial** = partially implemented · **Not done** = not implemented · **Blocked** = blocked

**Overall verdict:** not production-ready yet. The automated evidence is strong (final run: see `docs/TEST_RESULTS.md` and `docs/FINAL_DELIVERY_REPORT.md`), but live payment gateways (no live or sandbox transaction has been made; all gateway tests use stubbed provider responses), MySQL staging rehearsal, physical-device UAT and several items below remain open.

---

## 1. Test evidence (core platform pass)

These are the results when the core platform pass closed. The current totals for all suites are in `docs/TEST_RESULTS.md`.

| Suite | Result |
|---|---|
| `tests/run_tests.php` (HTTP integration) | 346 passed, 0 failed |
| `tests/test_core_platform.php` (this pass) | 134 passed, 0 failed |
| `tests/test_refunds.php` | 99 passed, 0 failed |
| `tests/test_memberships.php` | 32 passed, 0 failed |
| `tests/test_gst.php` | 38 passed, 0 failed |
| `tests/test_enterprise.php` | 327 passed, 0 failed |
| `tests/test_enterprise_vapt.php` | 107 passed, 0 failed |
| `tests/test_deployment_engine.php` | 232 passed, 0 failed |
| `tests/test_hardening_regressions.php` | 129 passed, 0 failed |
| `tests/test_setup_recovery.php` | 59 passed, 0 failed |
| `tests/test_deployment_api.php` | 37 passed, 0 failed |
| `tests/test_fitness_platform.php` | 29 passed, 0 failed |
| `tests/test_migration_rbac.php` | 26 passed, 0 failed |
| `tests/test_security_policy.php` | 16 passed, 0 failed |
| `tests/browser_smoke.mjs` (headless Chrome) | 35 passed, 0 failed |
| `tests/ui_audit.mjs` (headless Chrome, 7 roles × desktop/tablet/phone) | 783 page views, 0 issues |

`php -l` passed on every tracked and new PHP file; `node --check` passed on `app.js`, `assets/enterprise.js`, `assets/enterprise-modules.js` and `tests/browser_smoke.mjs`.

## 2. Dependency audit — Done

- PHP has no Composer dependencies; it uses only built-in extensions (PDO, OpenSSL, cURL, fileinfo, mbstring).
- The Tailwind Play CDN was replaced by compiled stylesheets (`assets/vendor/tailwind-app.css`, `assets/vendor/tailwind-public.css`) built from pinned versions in `tools/frontend/` (`npm run build`). jsQR, html2canvas and html2pdf.js (upgraded 0.10.1 → 0.14.0 to clear jsPDF/DOMPurify advisories) are self-hosted with sha384 SRI hashes recorded in `assets/vendor/manifest.json`. Computed-style parity with the CDN build was checked across 95 views (`tests/css_parity.mjs`).
- The Content-Security-Policy no longer allows CDN script hosts or `unsafe-eval`, and the Apache (`.htaccess`) and PHP headers are identical (asserted by the core suite).
- `whatsapp-bridge` already has a committed `package-lock.json`; `npm ci` is reproducible and `npm audit` reports 0 vulnerabilities. `npm audit` in `tools/frontend` reports 0 vulnerabilities.

## 3. ROOT confidentiality — Done

ROOT is excluded from CRM owner, assignee, handover and salesperson lists on the server (`oxyfitIsCrmAssignableUser`) and in the classic UI (`isCrmAssignableUserJs`). Handover to ROOT is rejected with "not authorised". No credentials are exposed and no bypass was added. Evidence: VAPT suite 103/103, core suite.

## 4. Tenant roles enforced on the backend — Done

New routes (analytics, board, stages, lead-code format, coupons, Danger Zone, payment proofs) all check permissions server-side. Analytics nulls finance and CRM figures the caller lacks permission for. Evidence: core and VAPT suites.

## 5. Single global sidebar, settings page pattern, app shell scrolling, responsiveness — Done (automated); physical-device UAT pending

- The Enterprise Workspace no longer has its own in-page sidebar. Its modules are rendered into the global sidebar as groups with icons and titles, placed in the sidebar for the signed-in role. Each module page shows a single left-aligned header.
- Every sidebar group (static and workspace) collapses and expands by clicking or pressing Enter/Space on its label. The state is remembered per browser, and the group holding the current page always stays open. The tablet icon-only rail still shows every icon.
- The sidebar lists only workspace sections the server will open for the user. `GET /api/enterprise/access` returns a per-section map computed with the same checks as each section's route (`oxyfitPtFinCan`, `oxyfitPayrollCanManage`, `oxyfitInvoiceCan`, `oxyfitEntCan`, `rbac:view`, audit access). The client hides a section unless both its own rule and the server allow it. Previously branch managers saw PT Finance and Payroll periods, front desk saw PT Finance and Customer Invoices, and global managers saw Custom Roles, all of which then failed with 403.
- Every page in every role has a left-aligned header with icon, title and subtitle; actions sit on the right. Added for the six member portal sections, Deployment & Upgrades and Demo Data Management, and for the access-denied and error states of workspace modules.
- Layout fixes: the Attendance filter card wraps below 1280px instead of overflowing on tablet; the log retention controls wrap on phone and tablet so "Prune Expired" stays on screen; settings section titles are no longer centred.
- Evidence: `tests/ui_audit.mjs` signs in as root, admin, global manager, branch manager, staff, front desk and member on a throwaway database and opens every visible sidebar destination at desktop, tablet and phone sizes (714 page views, 0 issues); browser smoke checks for no nested nav, single active item, collapse/expand and persistence after reload.

Physical-device testing and browsers other than Chrome were not done. The audit measures layout geometry; it does not judge visual design.

## 6. Admin dashboard analytics — Done

The Administration Overview (and the staff dashboard) shows Revenue, Expenses, Net Profit, New/Active Members, Enquiries, Conversion, Check-ins, PT sessions and Outstanding. It also has charts, branch, sales and trainer performance tables, and a searchable, sortable, paged recent-leads table. Ranges: Today, This week, This month, Last month, Quarterly, Yearly and Custom. All figures are live data, branch-scoped, refreshed in the background every 5 minutes without a page reload. Evidence: browser smoke (cards, charts, leads table, range switch).

## 7. CRM Kanban board — Done

- Drag-and-drop plus an accessible stage select.
- Server-validated moves with optimistic UI that reverts on failure and reloads on conflict (409).
- Lost reason is captured for lost stages.
- Stages are configurable: add, rename, reorder, and remove with move-to.

Evidence: browser smoke (move updates in place and persists after reload) and the core suite.

## 8. Lead codes — Done

Format `OXY-LEAD-2026-000001`, configurable by ROOT only, allocated in a transaction, never reused. Evidence: core suite.

## 9. Ownership history, handovers, follow-ups — Done

These existed and were preserved. Board moves write `enquiry_activities` timeline entries. Evidence: enterprise suite.

## 10. Form builder and CRM enquiries — Done

The builder's save/publish/close flow was fixed, and Archive was added. A per-form "Create CRM lead" setting makes each submission create an enquiry with a lead code. Repeat submissions are logged on the existing enquiry instead of creating duplicates. Evidence: core suite.

## 11. Background sync / AJAX refresh — Partial

Analytics, board and coupon views refresh over AJAX with no page reloads, and the existing 1-minute cron continues to process scheduled jobs. Not every legacy screen was converted to background refresh.

## 12. PT enhancements — Partial

- Done and tested: the standard session statuses (including trainer arrived, member confirmed, missed, disputed and pending confirmation), trainer arrival, manager substitution with a reason, release of the trainer gate while an escalated session waits for review, trainer leave with approval, booking blocked during approved leave, invoice session balance (purchased, used, booked, remaining), invoice cancellation with a reason, and audited assignment overrides.
- Not done: nutrition plans, progress photos, structured trainer certifications, and a combined trainer pay statement (commission is on settlement statements, salary on payroll). BMI modules are unchanged.

## 13. Branch isolation — Done

New endpoints use `getScopedBranchIds` and `assertBranchAccess`. Coupon details outside the caller's branch scope return 404. Demo data is created on the tenant's real branch code. Evidence: core and VAPT suites.

## 14. Payment gateways (Stripe, Cashfree, BillDesk, Razorpay, Paytm) — Credentials

- In place: one adapter interface for all five providers; order creation; separate encrypted sandbox and live credentials with secrets masked in responses; activation only after a provider validation call succeeds; signed webhook verification; server-side status verification; idempotent completion; gateway refunds and reconciliation; membership activation only after verified payment.
- Tested only against stubbed provider responses. No credentials were supplied and no live or sandbox transaction was performed.

## 15. Manual bank transfer with UTR and proof — Done

- The member form accepts a UTR plus an optional JPG/PNG/WEBP/PDF proof up to 5 MB.
- Type is detected from file content, files get random names, and they're stored per tenant.
- Direct URL access is blocked in `.htaccess` and `router.php` (verified by the browser smoke test).
- Staff open proofs through a permission-, tenant- and branch-checked, audited endpoint.
- Orders stay pending until verified.
- The member must give the transfer date (not in the future, within the last year); staff see it in the verification queue.

Evidence: core suite and browser smoke.

## 16. Net banking only when a gateway is configured — Done

Net banking is offered only when the organisation toggle is on and Razorpay, Cashfree or BillDesk is enabled and credential-ready; it then goes through the gateway checkout. Manual UTR-based bank transfer remains a separate, staff-verified workflow (commit `6be2001`).

## 17. Branch-wise GST — Done (rules); filing integrations not implemented

- Branches carry an optional GSTIN and GST state. The GSTIN is checksum-validated, must match the chosen state and must share the organisation's PAN. Only Administrators can change it.
- Customer and PT invoices snapshot the supplier name, GSTIN, state, place of supply and the CGST/SGST or IGST split. A tenant without a GSTIN cannot charge GST.
- Invoice and payslip PDFs keep the Brand Kit layout and labels. CONZEX identity and footer appear only for the operator tenant; other tenants get their own.
- A branch run by a separate legal entity can have its own legal name, registered office, invoice address and a GSTIN under a different PAN. Issued invoices keep the supplier address that applied at issue.
- Customer invoices can be priced inclusive of tax. A GST report per branch registration (taxable value, CGST, SGST, IGST, credit-note tax, fee-receipt tax) is available with CSV export.
- Not implemented: e-invoicing (IRN/QR), e-way bills, GSTR returns, reverse charge and cess.

Evidence: `tests/test_gst.php` (38), branch GSTIN HTTP checks in `tests/run_tests.php`, browser smoke GST invoice step.

## 18. Coupons (bulk, collision-safe) and referrals — Done

- Coupons support single and bulk generation (unique-index retry), validate, redeem and reverse, activate/deactivate, archive, CSV export, and tenant/branch isolation.
- Referrals already existed, with settings, bonus calculation and actions.

Evidence: core suite, browser smoke (25-coupon batch) and the HTTP suite.

## 19. Support tickets and bug tracker isolation — Done

Existing implementation. Cross-tenant ticket detail returns 403, and attachments are permission-checked. Evidence: HTTP suite.

## 20. Version & Releases UI removal; release history from git — Done

The admin Version & Releases page was removed. No release notes were generated or back-dated. Real history is in `git log` (77 commits, 2026-12-26 to 2026-12-30) and `CHANGELOG.md`. The ROOT-only upgrade workflow is unchanged (deployment suites 232/37).

## 21. Data Export Centre — Done

A consolidated Export Centre (`includes/services/export_centre.php`, `/api/export-centre/*`, **Data Export Centre** page) covers 19 datasets in CSV, XLSX, PDF and JSON with field selection, filters, background processing for large exports, history and owner-only, hash-checked downloads that expire after 7 days. Field lists are whitelisted, so passwords, tokens, secrets and ID numbers cannot be exported. The per-module exports and the legacy `/exports/data` stream remain. Evidence: operations suite, HTTP suite.

## 22. Consolidated audit with UTC timestamps — Done (older rows unchanged)

All new audit rows are stamped in UTC and now store before and after values (`beforeJson`, `afterJson`). The audit explorer and the system, delivery and job logs are one **Logs & Activity** page; the old menu entry opens it, and its routes were kept. Earlier activity-feed rows keep their original offsets. Evidence: core and operations suites.

## 23. Institutions UI removed, tenancy kept — Done

The Institutions & Tenants admin page and nav link were removed. Tenancy tables, scoping and the domain mapping remain. Evidence: HTTP suite.

## 24. Demo data showing zero dashboards — Done

Root cause: demo rows used the branch id instead of the branch code and were dated outside the current period. Demo data now uses the branch code and current-month dates, with lead codes and stages. Evidence: core suite (revenue and new members increase after import).

## 25. Security policy defaults preserved on update — Done

Upgrades do not reset security policy settings. Evidence: security policy suite 16/16 and setup recovery suite.

## 26. Danger Zone — Done

- Scopes: CRM, members, finance, operations, logs, or all business data.
- Applies to one tenant or all tenants.
- Never touches schema, users, configuration, branches, tenant mapping, installation, audit logs or legal records.
- Requires ROOT password re-authentication and a typed scope phrase, with a preview of counts first.
- A verified backup is mandatory before any delete; the wipe runs in one transaction with full audit.

Evidence: core and HTTP suites, including a real wipe that keeps users, branches and login working.

## 27. Login page — Done

The public IP display was removed. The live clock is plain bottom-right text `UTC YYYY-MM-DD HH:MM:SS`, synchronised to server time, with no container and no timezone region. `/public/system-info` now returns only UTC timestamps. Evidence: browser smoke (format, no container, ticks live, no IP or region).

## 28. Versioned API, performance and security/VAPT — Partial

- `/api/v1` exists with rotation and unsupported-version rejection (HTTP suite).
- VAPT regression suites pass.
- **Not done:** load or performance benchmarking on production-size data, live MySQL/MariaDB execution, and an external penetration test.

## 29. Chunk 2: administration, tenancy, RBAC, CRM and forms

- **ROOT identity — Done.** ROOT displays as `ROOT`, is excluded from CRM owner, closer, contributor, handover and team lists, and cannot be credited with a conversion.
- **Secure provisioning — Done.** Fixed built-in passwords were removed; setup and clean reset use supplied or random temporary passwords that must be changed at first sign-in. The old passwords remain in public Git history, so existing installations must rotate them.
- **Tenancy — Partial.** Data isolation is enforced and tested; the obsolete Institutions UI was already removed (section 23). Payment gateway credentials are still platform-wide.
- **RBAC — Partial.** Team managers must be CRM-assignable users of the same tenant; handovers check ownership; won-lead handover is restricted to managers; commission configuration has its own permission. Menu hiding is not relied on: every new route checks permissions on the server. No full IDOR re-audit of every legacy route was done in this pass.
- **CRM — Done for the listed items.** Conversion records with closer, original owner, contributors and commission; reversal on reopening; commission policies; team distribution rules and targets; new automation triggers with a cron-driven scan; branch, lost-reason, forecast, commission and target reports; branch and last activity on pipeline cards. Not built: commission payout, a conversations inbox and automatic distribution of new leads.
- **Form builder — Done for the listed items.** One engine (`api/routes/platform_modules.php` plus `form.php`) with new field types, page breaks, conditional sections and pages, field mapping, purposes routed to CRM, pending membership applications, PT profiles and staff onboarding, server-side validation and a My Forms page. Feedback submissions are tagged only.

## 30. Chunk 4: business operations

- **Coupons — Done.** Coupons are redeemed at fee, PT invoice, customer invoice and retail checkout, with server-side rules and release on failure.
- **Messaging — Done in code, not live-verified.** Consent register, opt-out (STOP, unsubscribe, portal), consent-gated dispatch, rate limits, lifecycle automations with the expiry → renewal lead → renewal → confirmation flow. No real WhatsApp or email was sent.
- **Dashboards — Done.** ROOT platform, administrator, sales, trainer and member views from live, scoped records.
- **Inventory and equipment — Done.** Products, stock per branch, purchases, transfers, adjustments, POS sales and voids, movement history; equipment register, maintenance, moves and retirement.
- **Data export centre — Done** (section 21).
- **Logs — Done** (section 22).
- **Demo data — Done.** 20 categories; the zero income was caused by demo ledger rows using an entry type the reports ignore. Demo rows stay marker-scoped and are removed without touching genuine records.

## 31. Chunk 5: security, upgrades, performance and devices

- **Security policies — Done.** Defaults are stored once at installation, never reset by updates, and changed only through recorded migrations.
- **Danger Zone — Done.** Scoped resets (CRM, members, finance, operations, logs, demo) keep paid financial records, the ledger, expenses, salaries, redemptions, invoiced PT sessions and the audit trail; the schema, users, configuration and organisations are never touched.
- **Versioning and upgrades — Done, fixture-tested.** The version bump is retired; upgrades are ROOT-only with maintenance mode, cache reset, per-organisation status and rollback. No production upgrade was run.
- **Refreshes — Partial.** Overlapping refreshes are merged and hidden tabs stop polling, but about 49 actions still refetch the whole dataset (Known Limitations 49).
- **Login page — Done.** No IP or server details; UTC clock; financial timestamps in UTC.
- **Devices — Web done; native apps not built.** The UI audit covers phone, tablet and desktop; `/api/v1` is ready for future clients.
- **Performance and dependencies — Done.** No CDN scripts; pinned Tailwind build; vendored libraries with SRI; 0 known vulnerabilities in the bridge and build dependencies.
- **Security review — Done for this pass.** The retired bulk sync was the main finding; dynamic SQL sorting is whitelisted and route errors are sanitised.
- **Sales location sign-in — Done in code.** 2 km server-side check with manager exception workflow; not field-tested on physical devices.

## 32. Chunk 6: testing, production data protection and delivery

- **Role testing — Done.** Five job role templates are seeded per organisation. `tests/test_role_matrix.php` checks every role against 19 endpoints, plus isolation, escalation, ROOT invisibility and scoping.
- **Functional coverage — Done.** Every §36 area maps to an executed test (`docs/FINAL_DELIVERY_REPORT.md` section 24). Coupon expiry at checkout, and loading, error and empty states, were added.
- **Production data protection — Done for SQLite; MySQL needs staging.** The recovery drill backed up and restored this installation into an isolated directory with every table and file matching, and the live database untouched.
- **Performance — Baseline only.** Response times under 100 ms at 5,000 members; the payments list and full data load are unpaginated (Known Limitations 58).
- **Delivery report — Done.** `docs/FINAL_DELIVERY_REPORT.md`.

---

## Defects found and fixed during verification

- Custom roles based on Staff (Trainer, Fitness Coach) saw branch-wide PT sessions, payslips and CRM follow-ups because scope checks compared the raw `custom_*` key with built-in role names. Found by the role matrix suite.
- Custom trainer roles were missing from the PT trainer picker, and Sales custom roles had no CRM menu because the front end hard-coded the CRM role list. Found by the role matrix suite and the UI audit page lists.

- Demo ledger rows used `entryType = 'income'`, which no report reads, so demo income always showed zero.
- CRM follow-up notifications called an email-queue function that was not loaded in that request, so the notification silently failed.
- The "Clear Activity" purge could delete the audit trail for ROOT regardless of the immutability policy; it now refuses while the policy is immutable.
- The analytics/board/coupon module threw during load because its action registry was initialised after first use, so the board, coupon and lead-code buttons did nothing. Only the browser test exposed this.
- Analytics mounted only on the staff dashboard, so admins never saw it.
- The Danger Zone backup failed row verification under WAL because a statement was still open. Fixed with a fresh-connection `VACUUM INTO` retry and by closing the cursor.
- Payment proof files were reachable by direct URL until deny rules were added.
- Kanban filter toolbar and coupon table layouts were broken at desktop width.
- Follow-ups & Calendar failed for Front Desk, Staff and the "Mine" filter with an SQL syntax error (unprefixed column clauses in `oxyfitCrmFollowupList`).
- Database errors reached the browser verbatim (for example `SQLSTATE[HY000] … syntax error`) because `PDOException` is a `RuntimeException` and route handlers echoed exception messages. `oxyfitPublicErrorMessage` now logs database errors server-side and returns a generic message at all 67 route sites; the core suite fails if a route returns a raw exception message again.
- Winning a lead with an invalid closer (for example ROOT) saved the won stage before rejecting the closer, leaving a won lead with no conversion record. The closer is now validated before any change is saved.
- Forms saved as a bare list of fields lost all fields when loaded, the Save button was hidden from users with only create permission, and adding a page did not move later fields to it.

## Required before production

Staging rehearsal on MySQL/MariaDB with a sanitised copy of production; gateway sandbox then live verification; Nginx deny rule for `uploads/` if not on Apache; compiled Tailwind and SRI-pinned scripts; physical mobile/tablet UAT; legal review of policies. See `docs/KNOWN_LIMITATIONS.md` for the full list.
