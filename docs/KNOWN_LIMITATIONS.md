# Known Limitations and External Dependencies

## 1. Environment and test coverage

1. **No live production database copy available.** The upgrade rehearsal (`tests/upgrade_rehearsal.php`, 2026-12-31) ran from v2.1.0 on data created through the old release's API, on MySQL 8.0.46 and MariaDB 10.6.28. A rehearsal on a sanitised copy of real production data is still required before production sign-off.
2. ~~MySQL/MariaDB runtime verification pending.~~ **Resolved 2026-12-31.** Every suite runs on SQLite, MySQL 8.0.46 and MariaDB 10.6.28 (`tests/run_all.sh`), including parallel-request concurrency tests. Three suites use SQLite-specific fixtures and run on SQLite only: deployment engine, setup recovery and security policy.
3. **No production DNS/TLS/hostnames configured by this work.** Host policy must include production hostnames and HTTPS before go-live (required for browser geolocation).
4. **External provider credentials not supplied.** SMTP, payment gateway, WhatsApp bridge, SMS/push and OIDC credentials are not configured. Without SMTP, invoice email returns a clear configuration error; WhatsApp CRM activity is rejected unless an approved integration is configured.
5. **Browser geolocation UAT pending on physical devices.** Automated tests cover validation logic and login DOM; real desktop/iOS/Android permission prompts and location behavior should be verified on target devices over HTTPS. Browser GPS can be spoofed on compromised devices; server validation/override controls mitigate but cannot guarantee client integrity.
6. **PDF font capabilities.** Pure-PHP PDF generator uses built-in Helvetica/WinAnsi fonts (no external service/Node dependency). PDF syntax escaping is implemented, but complex non-Latin scripts (e.g., Devanagari/Indic) may not render correctly; an embedded Unicode font upgrade would be needed if required.
7. **Audit tamper evidence is application-level.** RBAC/retention/export ledger protect rows; cryptographic WORM/off-site append-only log shipping requires infrastructure setup.
8. **Full visual/responsive UAT pending.** Headless Chrome verified login system info, admin login, sidebar navigation and role dashboard with 0 errors; complete visual click-through across every role/section and physical mobile/tablet devices remains recommended.
9. **No production-scale load/performance benchmark.** Key lookups have indexes, `tests/perf_probe.php` measures single-user response times with 5,000 members on a development server, and `tests/test_concurrency.php` fires up to 20 simultaneous requests at an 8-worker server on each engine. Sustained concurrent load on production hardware has not been benchmarked.

## 2. Policy/business configuration dependencies

10. **Legal and privacy review.** Geolocation notice/consent wording, privacy policy, retention terms and trainer settlement statement wording (`Trainer Settlement Statement`, explicitly not a tax invoice) require qualified Indian legal/accounting review before compliance claims. Existing legal policy drafts remain pending review.
11. **Tenant configuration required for useful operation:**
    - Employees/salespersons and geo locations/assignments/consents (only designated salespersons restricted; non-sales unaffected).
    - CRM teams, stages/sources/campaigns/custom fields/saved views/automation rules.
    - PT workflow thresholds and approved trainer rates before settlements.
    - Payroll profiles/structures/attendance linkage before payroll.
    - Invoice legal-entity/series/GST/branding details for compliant invoices.
    - Custom roles/permissions/branch scope within base-role ceilings.
12. **Live dashboards depend on real data/module configuration.** No demo figures are fabricated by dashboards/payslips; empty tenants show zero/empty states.
13. **Scheduled processing needs host cron/scheduler.** Hosting-compatible endpoints exist for PT deadlines (`/api/enterprise/pt/workflow/process-deadlines`), CRM auto-returns (`/api/enterprise/crm/returns/process`), CRM time-based and membership automation triggers (run by `api/cron.php` or `/api/enterprise/crm/automation/scan`) and audit retention; configure cron/scheduler on target host. No mandatory Docker/Redis/continuous Node.
14. **Email deliverability is operational.** SMTP/SPF/DKIM and bounce monitoring are host/provider responsibilities.
15. **Database foreign keys not retrofitted.** Existing schema uses application-level tenant/branch integrity plus indexes/unique constraints/transactions; retrofitting DB-level FKs onto legacy tables would be non-additive on SQLite and risky for legacy data. Any future FK migration should be staged with orphan cleanup and full staging verification.

## 3. Core platform pass residuals (2026-12-30)

16. *(Superseded by item 33 and `docs/INTEGRATION_STATUS.md`: Paytm is integrated, and BillDesk and Paytm refunds now use the provider APIs.)* **Gateway refunds are implemented but not verified against a live or sandbox gateway.** Refund request, approval (maker-checker; administrator self-approval is allowed and flagged), Razorpay/Stripe/Cashfree refund APIs, status polling, signed refund webhooks, failure/retry, manual payouts with a reference, one ledger debit per completed refund and 15-minute cron reconciliation are implemented and tested with stubbed provider HTTP. No gateway credentials were supplied, so request formats follow the providers' published APIs but have not been exercised end to end. BillDesk refunds are recorded manually (no BillDesk refund API is wired). Paytm is not integrated at all. Gateway credentials are platform-wide, not per tenant.
17. **Net banking requires a configured gateway.** The organisation toggle is honoured only when Razorpay, Cashfree or BillDesk is enabled and credential-ready; net banking then goes through the gateway checkout. Manual UTR-based bank transfers remain a separate, staff-verified workflow. Legacy manual net banking orders created before this change can still be approved.
18. **Bank transfer proof storage is local.** Proofs are stored under `uploads/payment_proofs/<tenant>/` with a deny-all `.htaccess`, are blocked by the root `.htaccess` and `router.php`, and are served only through the authorised endpoint. Nginx deployments need an equivalent `location` deny rule. No antivirus scanning is performed.
19. **Danger Zone backups use the deployment backup engine.** A verified backup is mandatory before any wipe; backups are not purged by the wipe. Backup storage capacity and off-site copies are an operator responsibility.
20. **Release history UI removed.** The Version & Releases admin page was removed. Release history should be taken from `git log` and `CHANGELOG.md`; no release notes were generated or back-dated by this pass.
21. **Not completed in this pass:** a unified Data Export Centre page (module exports exist individually), consolidation of all audit views into one screen, and further PT/BMI enhancements. These remain open.
22. *(Updated by item 64.)* **Browser verification is headless Chrome only.** `tests/browser_smoke.mjs` covers key workflows at desktop width, and `tests/ui_audit.mjs` checks layout geometry for every sidebar destination of seven roles at desktop, tablet and phone sizes. Physical mobile/tablet devices, Safari and Firefox were not tested, and the audit does not judge visual design.
23. **Branch-wise GST is rule-based, not a filing integration.** Each branch may carry its own GSTIN (same PAN as the organisation, checksum-validated) and GST state. Invoices and PT invoices snapshot the supplier identity and split tax into CGST/SGST (same state) or IGST (customer GSTIN or chosen place of supply in another state). E-invoicing (IRN/QR), e-way bills, GSTR returns, reverse charge, cess and exports/SEZ zero-rating are not implemented. Tax-inclusive pricing is available on customer invoices only (PT invoices are always priced before tax). A branch run by a separate legal entity may use a GSTIN under a different PAN. Invoices issued before this change keep their original tax lines without a split. A tenant without any GSTIN cannot add GST to an invoice.
24. **Operator identity is limited to the operator tenant.** CONZEX GLOBAL PRIVATE LIMITED, its GSTIN, CIN and registered-office footer appear only on documents of the `inst_default` tenant. Other tenants' invoices, PT invoices and payslips use their own legal name, address, GSTIN and email, and the Brand Kit templates themselves are unchanged.

## 3a. Chunk 2 residuals (administration, tenancy, RBAC, CRM, forms)

25. **Payment gateway credentials are platform-wide.** Gateway settings are stored in the shared `config` table, so every tenant uses the same gateway account. Per-tenant payment configuration is not implemented; tenant-specific tax identity (branch GSTIN, supplier details) is.
26. **Old fixed built-in passwords are in public Git history.** Source no longer contains fixed passwords, but earlier commits of the public `OxyFit/Core` repository do, and history was not rewritten. Every installation provisioned before this change must rotate the `root` and `admin` passwords.
27. **Commission is calculated and attributed, not paid.** Conversions record the commission split under the active policy and appear in CRM reports. Nothing is posted to payroll automatically, and there is no commission approval or payout workflow.
28. **Lead distribution rules apply to team handovers only.** Round-robin and least-loaded assignment are used when leads are handed to a team; new inbound leads are not distributed automatically at creation.
29. **Membership triggers rely on the CRM link.** Membership purchased and renewed triggers find fee records through the student admission linked to a converted enquiry. Members added without a CRM conversion do not fire these triggers.
30. **No CRM conversations inbox.** Calls, emails, WhatsApp messages and notes are logged as lead activities; a shared two-way conversations inbox is not built.
31. **Form purposes are partly lightweight.** Feedback submissions are tagged only (there is no separate feedback module). PT assessment forms attach to the member's PT profile only when members submit their own assessment; trainer submissions on a member's behalf are stored but not linked. Staff onboarding links the submission to the staff account and the audit log; there is no onboarding checklist. Membership registration creates a pending application that staff must approve.
32. **Drawn signatures are browser-verified manually only.** Backend validation of signature values is tested automatically; the drawing canvas is not covered by the browser smoke test.

## 3b. Chunk 3 residuals (PT, documents, memberships, payments, GST)

33. **No live or sandbox payment was made.** All five gateway adapters (Stripe, Razorpay, Cashfree, BillDesk, Paytm), credential validation, webhooks, refunds and reconciliation were tested against stubbed provider HTTP responses written from the providers' published API documentation. No real sandbox or live transaction, refund or webhook delivery was performed; each gateway must be verified with real sandbox credentials before going live.
34. **RFID and biometric check-in are method labels only.** The check-in API records these methods and applies the access rules, but no RFID reader or biometric device driver is included. Barcode and card readers work when they type into the kiosk field (keyboard-wedge mode).
35. **Plan changes are not prorated.** Changing a membership plan records the change and keeps the current expiry; any price difference must be charged or credited manually.
36. **Only an explicit renewal extends a membership.** Recording a fee as Membership Renewal extends the expiry; other fee types and online dues payments do not.
37. **PT gaps.** Nutrition plans, progress photos and structured trainer certifications are not built. Trainer pay is split between settlement statements (session commission) and payroll (salary); there is no single combined trainer pay statement.
38. **Fee receipts do not store a CGST/SGST/IGST split.** The GST report shows receipt tax as a total. Credit-note tax is apportioned using the original invoice's tax ratio.
39. **Receipt, credit-note and refund PDFs are generated on request.** They are rebuilt from the stored record each time (so they always show the recorded values) rather than archived as files; there is no separate regeneration history.

## 3c. Chunk 4 residuals (coupons, messaging, dashboards, inventory, exports, logs, demo)

40. **No live WhatsApp or email was sent.** Consent checks, opt-out handling, unsubscribe links, rate limits and queue behaviour were tested against an isolated database with no provider configured. Delivery through Meta Cloud API, the WhatsApp bridge and SMTP must be verified with real credentials. The Meta webhook rejects every call until an app secret is saved.
41. **The WhatsApp bridge uses an unofficial library.** `whatsapp-bridge/` is built on Baileys (WhatsApp Web), which is not an official WhatsApp API and may breach WhatsApp's terms or stop working without notice. Its dependencies install cleanly with 0 known vulnerabilities (`npm audit`), but the Meta Cloud API is the supported route for production.
42. **Message automations are seeded inactive.** The lifecycle workflows and templates exist for every organisation but do nothing until an administrator reviews and activates them. Existing members have no recorded consent, so WhatsApp service messages stay blocked until consent is recorded (or the organisation switches off the opt-in requirement).
43. **Sales targets are team targets.** The sales dashboard compares a salesperson's conversions with their team's target; there is no individual target setting.
44. **Retail sales have no printed bill yet.** Sales are recorded, taxed and posted to the ledger and can be viewed on screen, but there is no PDF retail receipt.
45. **Supplier records for purchases are by name.** Purchases accept a supplier name or an existing vendor; there is no purchase order, goods-received note or supplier payment tracking beyond the expense entry.
46. **Export PDFs are limited** to 2,000 rows and 8 fields; larger exports should use CSV or XLSX. Background exports need the cron job to be running.
47. **Older log rows keep their original timestamps.** Activity feed rows written before this change may carry local server time; audit rows are UTC.
48. **Demo retail sales are not seeded.** Sale line items have no organisation column, so they could not be removed safely by the marker-scoped demo cleanup; demo retail revenue is therefore zero until a real sale is recorded.

## 3d. Chunk 5 residuals (security, upgrades, performance, devices)

49. **Many actions still reload the whole dataset in the background.** About 49 older actions refetch `/api/db` after saving. There is no page reload, and overlapping refreshes are merged into one, but the data is not updated component by component.
50. **Automatic upgrades remain switched on.** The cron job applies a validated newer package only if a currently active ROOT account uploaded it, and runs it through the same checked workflow (backup, maintenance mode, migrations, health checks, rollback). It can be turned off in the deployment console.
51. **Business dates use the server's local date.** Payment and audit timestamps are now written in UTC; due dates, attendance dates and report periods still follow the server's timezone, and older financial rows may carry a local offset.
52. **The content security policy still allows inline scripts** (`'unsafe-inline'`), because the interface uses inline event handlers. External scripts are no longer loaded, and every vendored library has a recorded version and integrity hash.
53. **Browser location cannot prove where a device physically is.** The server checks freshness, accuracy, replay and distance, but a rooted phone or browser developer tools can report a false position. The restriction is a control and an audit trail, not proof. Stored coordinates are rounded to about 100 m and cleared after 90 days.
54. **No real-time channel.** WebSockets and server-sent events were not added because nothing currently needs sub-second updates. The one-minute cron runs background jobs only, and the version check pauses while the tab is hidden.
55. **No native apps exist.** The versioned `/api/v1` API and device-registration endpoints are ready for future iOS, Android, Windows and macOS clients, but none has been built.
56. **Upgrades were tested on fixtures and a rehearsal, not production.** The upgrade, maintenance and rollback path is covered by the deployment-engine suite against temporary installations. A v2.1.0 → candidate rehearsal passed on MySQL 8.0.46 and MariaDB 10.6.28 (43/43 each), covering backup, restore, upgrade, code-only rollback and full restore. No production upgrade was run.
57. **The bulk `POST /api/db` sync is retired (410).** It had no callers. Any external script that used it must switch to the module endpoints.

## 3e. Chunk 6 residuals (testing, data protection, delivery)

58. **Partially resolved 2026-12-31: the member directory still loads in full.**
    - **Now paginated on the server:** payments, attendance, staff, PT sessions, invoices, inventory, members and the audit log. Each list has a capped page size (maximum 200), validated sorting, search and filters that persist across pages, totals and authorisation on every page request.
    - **Payments screen:** pages through `/api/financials`.
    - **`/api/db` (startup data):** now carries at most 100 recent receipts plus totals, and a slim member directory without profile fields. The full profile loads when a member is opened. Responses are gzip-compressed.
    - **Exports:** large exports go through the Export Centre (permission-checked, background jobs).
    - **Measured** with 5,000 members, 20,000 payments and 50,000 audit rows (`tests/perf_probe.php`):
      - `/api/financials`: from 12.8 MB / 64 ms to 32 KB (1.2 KB on the wire) / 9 ms per page.
      - `/api/db`: from 8.65 MB to 5.2 MB decoded and 128 KB on the wire.
    - **Remaining:** the member directory (5,005 slim rows, about 5 MB decoded) is still sent at startup, because member pickers and search across many screens use it. Paginating it needs a front-end refactor of those screens.
59. **Job role templates are starting points.** Sales Manager, Sales Executive, Trainer, Fitness Coach and Accounts & Finance are seeded as active custom roles into every organisation (existing organisations at their next start-up) and are assigned to nobody. They are seeded only when missing: a template an organisation edited or deactivated is left as it is, and later changes to the template definitions are not pushed to organisations that already have them.
60. **Manual testing was browser automation, not human UAT.** Manual checks were run by driving Chrome, Edge and Firefox through the real interface and reviewing screenshots. No person has tested on physical phones or tablets, in Safari, or with real location permission prompts.

## 3f. Production readiness pass residuals (2026-12-31)

61. **Concurrent writes on SQLite need PHP 8.4 or later.** SQLite write transactions now start as `IMMEDIATE`, so parallel writers queue instead of failing with "database is locked". The setting exists only in PHP 8.4+. On PHP 8.0–8.3, SQLite keeps deferred transactions and can return errors under simultaneous writes. Use MySQL or MariaDB for multi-user production; their row-level locking was verified by the concurrency suite.
62. **Demo records: reports exclude them, dashboards include them (decision needed).** The GST report and every Export Centre dataset now exclude rows marked `isDemo`. The dashboards, business analytics, finance screen and CRM board still count demo records, because the existing specifications and their tests require demo figures there. The product owner should decide whether demo rows should be visible on dashboards of tenants that also hold real customer data.
63. **BillDesk requests are signed, not encrypted.** BillDesk documents JWE (A256GCM) encryption plus JWS signing; the adapter only signs. Confirm the merchant profile with BillDesk before enabling it (`docs/INTEGRATION_STATUS.md`, blocker B3).
64. **Browser and device coverage.**
    - **Tested:** Chrome 159 and Edge 159 desktop (browser smoke suite, 44 checks each); Firefox 162 desktop (13-step cross-browser flow).
    - **Responsive emulation:** phone and tablet widths in Chrome (UI audit) and Firefox (iPhone 390×844, iPad 820×1180, Android phone 412×915, Android tablet 800×1280).
    - **Not tested:** Safari, because WebDriver sessions are refused until *Develop → Allow Remote Automation* is enabled on the test Mac; and any physical device.
65. **Request-time migrations follow a build fingerprint.** Migrations run when the application version, `schema.sql` or any file in `includes/` or `includes/services/` changes, and are re-validated hourly. Set `OXYFIT_FORCE_MIGRATIONS=1` for one request to force a run. Previously the full chain ran on every request (about 300 ms per request on MySQL).
66. **Monitoring needs external wiring.** `/api/public/health` and `/api/admin/operations-health` exist and are tested, but an uptime monitor, alert routing, `OXYFIT_MONITOR_TOKEN`, `OXYFIT_HEALTH_TLS_HOST`, cron and off-site backups must be set up by the operator (`docs/OPERATIONS_RUNBOOK.md`).
67. **Payment, email, WhatsApp and OIDC are unverified externally.** No credentials of any kind are configured. See the matrix and configuration instructions in `docs/INTEGRATION_STATUS.md`.

## 3g. SaaS Phase 1 residuals (2027-01-01)

68. **No category has 50 working features yet.** Every category has 35 to 39 working features plus 3 externally blocked ones; the rest of its catalogue is planned (`docs/CATEGORY_FEATURE_CATALOGUE.md`). Yoga, dance, cricket, football and basketball, and swimming have no category-specific workflows yet; booking, waitlists and batches are the first planned work (roadmap Phase 2).
69. **User and member plan limits are not enforced.** The branch limit is enforced; the user and member limits of each plan are defined and reported but not yet checked when users or members are created (roadmap Phase 3).
70. **No SaaS billing.** Plans are assigned by ROOT. There is no tenant subscription invoicing, trial, renewal or self-service upgrade (roadmap Phase 3).
71. **Plan restrictions apply to tenants explicitly on Starter or Pro.** Tenants on the default Enterprise plan are unaffected. Before assigning Starter or Pro to an existing tenant, check the features it would lose in `docs/CATEGORY_FEATURE_IMPLEMENTATION_MATRIX.md`.
72. **The route gate covers mapped prefixes only.** Features are enforced on direct API calls for the routes listed in `api/routes/platform_features.php`. Shared core routes (members, attendance, fees) are not gated because every plan and category includes them; new feature routes must be added to the gate map.

## 3h. Alerting and notifications residuals (2027-01-01)

73. **The SMTP password must be rotated.** The password for `enquiry@oxyfit.org` was shared in a chat conversation during development. Change it on the mail server and enter only the new password in **Notifications & Alerts → SMTP** before production use. It is not stored anywhere in the repository.
74. **Real mailbox delivery is not verified.** All email tests ran against a local loopback SMTP sandbox (`tests/lib/smtp_sandbox.php`). No message was sent through `mail.oxyfit.org`, and nobody confirmed arrival in `sumit.kumawat@oxyfit.org` or `kumawatsumit45@gmail.com`. Run **Test connection**, **Validate sender** and **Send test email** after installation and check both inboxes.
75. **Sender authorisation is unknown.** Whether `mail.oxyfit.org` lets `enquiry@oxyfit.org` send as `noreply@oxyfit.org` can only be established against the real server. If it refuses, authorise the alias or change the From address.
76. **Product reporters are not deployed.** WWW, Docs and Legal contain the signed reporter and heartbeat script, but they report nothing until a signing secret is issued and configured on each host and the heartbeat cron is scheduled. Their cards stay `unknown` until then.
77. **Immediate sending depends on PHP-FPM.** Critical alerts and form emails are sent right after the response only where `fastcgi_finish_request` exists; elsewhere they wait for the next cron run (one minute if cron is scheduled every minute).
78. **"Accepted" is not "delivered".** The queue records SMTP acceptance (250 after DATA). Bounces that arrive later by email are not processed.

## 3i. Navigation, search and dashboard residuals (2027-01-01)

79. **No per-user notification inbox.** The header bell lists the caller's own dashboard figures that need attention and links to the message log (`communications:view`) or, for ROOT, Notifications & Alerts. There is no per-user read/unread notification store yet.
80. **Team visibility is enforced in search and the role home only.** `team` data visibility on custom roles limits leads to the CRM team in `/api/search` and `/api/dashboard/home`. Other existing screens still apply branch scope only, as before.
81. **Recent items are pages, not records.** The search panel remembers the last six pages per user in local storage. Recently opened records are not stored, so no record data is kept in the browser.
82. **Some search results open the list, not the record.** Expenses, refunds, PT assignments, classes and branches open their screen rather than a single record, because those screens have no record-level deep link yet. Staff open the profile when the staff directory is already loaded, otherwise the staff list. Members, leads, payments, invoices and tickets open the record itself, and form responses open the submissions list filtered to that response.
83. **Browser coverage.** The navigation test ran in headless Chrome at three screen sizes. Safari, Firefox and physical devices were not tested in this pass.

## 3j. Ecosystem UI/UX rebuild residuals (2027-01-01)

84. **Live GTM workspace content is not verified.** Exact-host container routing, single loader/noscript placement, consent defaults/update, allowlisted/sanitised events and SPA dedupe are verified in PHP and via Node VM plus localhost browser checks. The tags, triggers and variables configured inside `GTM-PRNT6C8R` and `GTM-PZPQRRCC` in the real Tag Manager accounts were not available, and no live production hostname was exercised.
85. **Production hostnames/DNS/TLS remain unverified.** GTM host classification was tested with simulated hosts and request metadata; production DNS, TLS and actual `www.oxyfit.org` / `*.oxyfit.app` delivery are operator responsibilities.
86. **MySQL/MariaDB were not rerun in the final ecosystem pass.** Containers were unavailable locally, so the final verification ran on SQLite only. The schema/API changes in this pass are additive (branch-session normalization, reporting branch assertions and search scoping) and the prior three-engine baseline remains the latest MySQL/MariaDB run.

## 3k. Security audit residuals (2027-01-01)

Full detail and status in `docs/SECURITY_REMEDIATION_CHECKLIST.md`.

87. **Historical default passwords in Core history (High, owner action).** Commit `6b5492edc7` contains the former default ROOT and administrator passwords. Rotate both on every environment ever installed from that history; a history rewrite needs explicit authorisation and does not remove existing clones.
88. **MFA is optional (High).** ROOT and administrators without TOTP enrolment sign in with a password only, and `rootMfaRequired` has no effect until enrolment. Enrol ROOT before go-live; compulsory enrolment is a planned code change.
89. **CSP allows `'unsafe-inline'` scripts and the SPA keeps its bearer token in Web Storage (Medium).** About 610 inline handlers must move to `addEventListener` before the directive can be dropped; cookie-only SPA authentication would remove token exposure to scripts.
90. **Rate limiter fails open if the database errors (Low)** and small timing differences remain for password-reset requests and for accounts still on bcrypt hashes (Low).
91. **OIDC sign-in relies on the identity provider for MFA (Informational).**
92. **Production database grants, SMTP password rotation and live-host checks are outstanding** and need operator access and approval (report sections 16 and 21).

## 4. Earlier platform residuals

Previously documented residual items remain applicable and are recorded in `audit/vapt-report.md`, `audit/payment-audit.md`, `audit/schema-review.md` and `audit/delivery-2.1.0.md`, including payment-gateway live verification/refund automation, push/email infrastructure, legacy inline handler interpolation considerations and production deployment hardening.

## 5. Pre-production checklist

- Verified backup (database + config/secrets + uploads) with restore test: run `php scripts/verify_backup_restore.php` on the staging copy (SQLite) or rehearse the ROOT backup and restore on a separate staging database (MySQL).
- Staging upgrade rehearsal preserving existing users/passwords/sessions/data/invoices/payroll/audit.
- Production host/TLS/DNS and cron configured.
- External providers configured and tested.
- Legal/privacy review completed.
- Branch/role/geo configuration verified with representative users.
- Final release ZIP rebuilt excluding secrets/runtime artifacts and pushed only to exact OxyFit mirrors.
