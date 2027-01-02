# Implementation Report — Platform Repair, Security, Workflow Integration and UI Modernisation

**Release:** 2.2.0
**Date:** 2027-01-02
**Environment:** local development only (macOS, PHP 8.6, Node 26, isolated SQLite databases, disposable MySQL 8.0 and MariaDB 10.6.28 containers, headless Chrome and Firefox, synthetic data). Nothing was deployed; no production host, database, credential, DNS record or customer record was accessed or changed.
**Companion reports:** `docs/WORKFLOW_INTEGRATION_REPORT.md` (members, CRM, commission, PT, payments, branch scope), `docs/SECURITY_AUDIT_REPORT.md` (section 6a for this pass), `docs/TEST_RESULTS.md` (section "0-impl" for the numbers).

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## Summary

| # | Area | Status |
|---|---|---|
| 1 | Inspection | Done — findings feed every item below |
| 2 | "Default development credentials are disabled…" error | FIXED AND VERIFIED |
| 3 | Versioning | FIXED AND VERIFIED |
| 4 | Six-step setup wizard | FIXED AND VERIFIED |
| 5 | End-to-end workflow integration | 8 gaps FIXED AND VERIFIED, 1 FIXED — VERIFICATION PENDING, 6 IDENTIFIED — NOT FIXED (see workflow report) |
| 6 | Google-Cloud-style sidebar rail | FIXED AND VERIFIED |
| 7 | Per-role dashboards | FIXED AND VERIFIED |
| 8 | Animated rainbow search box | FIXED AND VERIFIED |
| 9 | Consistent header heights | FIXED AND VERIFIED |
| 10 | Timezones | Resolution, validation and new UI FIXED AND VERIFIED; historical timestamp normalisation IDENTIFIED — NOT FIXED |
| 11 | Security (mandatory MFA for privileged accounts and related) | FIXED AND VERIFIED (SEC-21, SEC-27 to SEC-29); SEC-30 partly |
| 12 | Performance and cleanup | Reviewed; no confirmed dead code removed (details below) |
| 13 | Testing | SQLite, MySQL 8, MariaDB 10.6, Chrome and Firefox all pass; Safari BLOCKED; physical devices not tested |
| 14 | Documentation | This report plus the three companion reports |

## 1. Inspection

The code was read before any change: the front controller and routes, the auth, session and security-policy services, the CRM, admissions, students, finance, refunds, invoices and PT services, the SPA shell (`app.js`, `assets/app-shell.js`, `assets/enterprise-modules.js`) and `setup.php`. A read-only server-side workflow map produced 14 numbered integration gaps, recorded with file and line evidence in the workflow report. The full test suites were run first to get a baseline.

## 2. "Default development credentials are disabled on this server…"

- **Status:** FIXED AND VERIFIED
- **Problem:** the ROOT and admin accounts were refused with that message even on the developer's own machine, and on a real server the message gave no way to recover.
- **Root cause:**
  1. The local-environment check (`oxyfitIsLocalDevelopmentEnvironment`) treated the *presence* of any forwarding header (`X-Forwarded-For`, `Forwarded`, `X-Real-IP` …) as proof of a remote client. Local proxies, dev tooling and some browser extensions add these headers with loopback addresses, so a genuine localhost request was classed as remote.
  2. IPv6 host parsing was wrong for bracketed hosts with ports.
  3. The refusal ran before the password was verified and offered no recovery path.
- **Files:** `includes/localhost_dev.php`, `includes/auth.php`, `scripts/provision_accounts.php`, `includes/security_policy.php`, `index.php`, `app.js`.
- **Implementation:**
  - Forwarding headers now keep a request local only when every address and host they name is loopback. A remote client cannot forge such a chain through a real proxy, because the proxy appends the address it actually saw.
  - Bracketed IPv6 hosts parse correctly.
  - The development password is refused only *after* it has been verified. The refusal returns `code: dev_password_refused` with instructions, counts towards the rate limit and is audited.
  - `scripts/provision_accounts.php` is now the documented recovery tool. It runs from a shell only and reads the new passwords from environment variables, never arguments. It refuses development passwords and anything that fails the password policy, clears lockouts, revokes existing sessions and can force a password change at next sign-in.
  - The historical default values are public in Git history (SEC-20, fingerprints `912ba7aeefeb` and `7060c4640fd2`) and are still refused on every non-local host.
- **Tests:** `test_security_audit.php` (a development password through a loopback-only forwarding chain is accepted locally; the same password from a remote forwarded address is refused with `dev_password_refused` and the recovery instructions) and `test_setup_recovery.php` (the recovery command).
- **Limitations:** rotating passwords on any real deployment that ever used the historical defaults is an owner action (SEC-20).

## 3. Versioning

- **Status:** FIXED AND VERIFIED
- **Problem:** the application version, the ecosystem release, the cache-busting build id and the schema version were mixed up. There was no record of which version the database had been upgraded to, and `bump-version.js` could roll `1.4.9` over to `1.5.0`.
- **Files:** `includes/versioning.php` (new), `config/app.php`, `config/release_history.json` (new), `includes/deployment.php`, `includes/db.php`, `scripts/bump-version.js`, `scripts/package-release.sh`, `api/routes/core.php`, `index.php`, `app.js`.
- **Implementation:**
  - There are four identifiers, each from one source: `version.txt` (semantic version), `config/release_metadata.json` (ecosystem release), a content hash of the shipped assets (build id, used only for cache busting) and the deployment migration registry (schema version).
  - The installed version is stored in `config.app_version_installed`, and every upgrade is recorded exactly once.
  - Downgrades are refused and recorded as `incompatible_downgrade`. A schema ahead of or behind the code is reported, and deployment shows `version_mismatch`.
  - `bump-version.js` follows semver (`1.4.9 → 1.4.10`, minor → `x.(y+1).0`, major → `(x+1).0.0`) and appends to an append-only release history.
  - The fallback encryption key is no longer derived from the public build id.
  - ROOT sees a version panel with running, installed and schema versions plus the release history.
- **Tests:** `test_versioning.php` (36 checks) and semver cases in `run_tests.php`.

## 4. Six-step setup wizard

- **Status:** FIXED AND VERIFIED
- **Problem:** the old wizard (see your screenshot) was one long form with a confusing banner, asked for the organisation name twice, had no password confirmation and validated only on submit.
- **Files:** `setup.php`, `tests/setup_wizard_browser.mjs` (new), `tests/test_setup_wizard_e2e.php` (new), `tests/test_setup_install.php`, `tests/test_setup_recovery.php`.
- **Implementation:**
  - Six steps with a clickable stepper: Welcome, Environment, Database, Organization, Administrator and Verification. A step validates on the server before the wizard moves on, and jumping ahead re-validates the steps in between.
  - Errors appear inline. The organisation name is asked for once, and both the ROOT and administrator passwords must be confirmed (`autocomplete="new-password"`).
  - The Verification step shows a review summary before install, then an eight-point post-install checklist, and hands over to the normal sign-in page.
  - The banner now reads "First-time installation only — empty databases are provisioned; existing data is never overwritten.", and setup cannot reopen once installed.
  - The layout works on phones: no horizontal overflow and 44px touch targets.
- **Tests:** `setup_wizard_browser.mjs` (22 checks in headless Chrome: gating, inline errors, database test, review, install, verification, sign-in, phone layout), `test_setup_wizard_e2e.php` (28), `test_setup_install.php` (60), `test_setup_recovery.php` (59).
- **Result:** during this pass the browser test failed intermittently because it took a screenshot before the server-rendered result page had finished loading. The test now waits for the page to finish loading and has passed eight runs in a row. This was a test timing issue, not a product defect.

## 5. End-to-end workflow integration

See `docs/WORKFLOW_INTEGRATION_REPORT.md` for each item. The headline changes:

- **Enquiry to member is one linked flow.** Gyms get a Create member action, and martial-arts approvals link the member back to the enquiry. Both flows are atomic under concurrent clicks.
- **Sales attribution.** The member's salesperson defaults to the lead owner, and exactly one commission conversion is recorded per enquiry.
- **Refunds.** The receipt now records the refunded amount (`partial` or `full`), revenue drops by exactly the refund, and the Refunded filter works.
- **Branch scope.** Customer invoice void, adjust, approve and cancel enforce the invoice's branch.
- **PT.** Bookings can no longer overdraw a package.
- **Audit.** Losing an enquiry is audited.

Open items that need a business decision: won vs converted semantics, the commission basis and refund claw-back, putting invoices and PT money in the ledger, and payroll import of commission.

## 6. Sidebar rail

- **Status:** FIXED AND VERIFIED
- **Files:** `assets/app-shell.js`, `assets/app-shell.css`, `styles.css`, `index.php`, `app.js`.
- **Implementation:**
  - On laptop widths the sidebar starts as an icon rail. Hovering or keyboard focus expands it as an overlay without moving the content, and moving away or pressing Escape collapses it.
  - A single menu button (`aria-controls="desktop-sidebar"`) pins the expanded sidebar into the layout. The choice is remembered per user (`oxyfit_sidebar_pinned:<user>`).
  - Phones use the drawer.
- **Tests:** `test_navigation_ui.mjs` checks, for every demo role: starts as a rail, hover overlay, collapse, focus and Escape, pin, remembered after reload, unpin. Static assertions are in `run_tests.php`.

## 7. Per-role dashboards

- **Status:** FIXED AND VERIFIED
- **Files:** `includes/services/platform_home.php`, `includes/services/role_dashboards.php`, `api/routes/workspace.php`, `assets/app-shell.js`, `assets/enterprise-modules.js`.
- **Implementation:**
  - Every role opens on one server-built home with KPIs and quick actions for that role, computed with the caller's permissions and branch scope.
  - ROOT gets a platform console covering tenants, members, check-ins, running version, last backup, failed jobs, delivery failures, failed sign-ins and demo tenants. It never shows a tenant dashboard.
  - The old duplicate analytics block was removed from the dashboard. Business Analytics stays available as its own page.
  - When a role has no figures, the home says so instead of showing zeros.
- **Tests:** `test_global_search.php` (role home content and permissions on the server), `test_navigation_ui.mjs`, `browser_smoke.mjs` and `cross_browser_smoke.mjs`. The two smoke tests were updated in this pass to check the role home and then the separate Business Analytics page; none of their analytics checks were removed.

## 8. Animated rainbow search box

- **Status:** FIXED AND VERIFIED
- **Implementation:** the header search has a 1.5px rainbow border that drifts slowly (a 12-second loop) with a faint halo that brightens on focus. It stops moving when the user prefers reduced motion and falls back to a system colour in forced-colours (high-contrast) mode. It is pure CSS in `styles.css`, with no script cost.
- **Tests:** `test_navigation_ui.mjs` checks the header search size and position for every role; the visual was reviewed in screenshots.

## 9. Consistent headers

- **Status:** FIXED AND VERIFIED
- **Implementation:** the sidebar header and the application header share one height token; header controls (branch selector, bell, help, profile) have a fixed 32–44px height. Pages no longer repeat a page title or breadcrumb inside the header.
- **Tests:** `test_navigation_ui.mjs`: "sidebar and app headers align at one height with uniform controls and no page title or breadcrumb", run for every role at desktop, tablet and phone widths. `ecosystem_visual_qa.mjs` covers WWW, Docs and Legal at eight viewports.

## 10. Timezones

- **Status:** FIXED AND VERIFIED for resolution, validation and display; IDENTIFIED — NOT FIXED for historical storage normalisation
- **Files:** `includes/timezone.php` (new), `includes/enterprise_schema.php` (additive `branches.timezone` and `users.timezone`, both nullable), `includes/auth.php`, `includes/functions.php`, `api/routes/core.php`, `api/routes/enterprise_pt.php`, `app.js`, `index.php`.
- **Implementation:**
  - **Resolution order:** user preference, then branch, then tenant, then platform setting, then UTC.
  - **Validation:** every value is checked against the IANA list on every write path.
  - **DST-safe conversion:** local times that fall in a spring-forward gap are moved forward and flagged. Ambiguous fall-back times take the first occurrence and are flagged.
  - **New endpoint:** `POST /account/timezone` lets each user set their own zone (audited).
  - **Profile and branches:** the profile shows a timezone selector. The browser's zone is offered only as a suggestion ("This device is set to X. Use it?") and is never saved without a click. Branch forms gain a timezone field.
  - **Display:** calendar dates are shown as dates, and instants are shown in the user's effective zone. The PT default session date uses the branch zone.
- **Tests:** `test_timezones.php` (28 checks): resolution order, invalid input refused on each write path, DST gap and overlap in `America/New_York`, Kolkata offsets, DTO fields.
- **Limitations (IDENTIFIED — NOT FIXED):**
  - About 460 writes use `date('c')` in the server's PHP zone, and the production `php.ini` zone is unknown. Mixed offsets break lexical date comparisons, so moving all stored timestamps to UTC needs a data-normalisation plan and a backup-first migration. It was deliberately not done blind.
  - About 30 remaining client `toLocaleString` calls are not yet zone-aware.

## 11. Security

Details are in `docs/SECURITY_AUDIT_REPORT.md` section 6a.

- **SEC-21, mandatory MFA for ROOT, tenant administrators and global managers:** FIXED AND VERIFIED. It includes a server-side enrolment gate, a compulsory enrolment dialog, session revocation on enable, refusal to disable MFA while it is mandatory, and audited CLI recovery (`scripts/reset_mfa.php`).
- **SEC-27, invoice branch scope:** FIXED AND VERIFIED.
- **SEC-28, conversion and PT races:** FIXED AND VERIFIED.
- **SEC-29, timezone validation:** FIXED AND VERIFIED.
- **SEC-30, SQLite open-cursor lock:** fixed for PT scheduling; other routes IDENTIFIED — NOT FIXED (SQLite only).
- **Unchanged open items:** SEC-20 (historical defaults in Git history; rotation is an owner action), SEC-22 (CSP `unsafe-inline` and token storage), and SMTP password rotation before production.

## 12. Performance and cleanup

- **Status:** reviewed; nothing removed
- Searched for leftover debug output (`console.log`, `var_dump`, `print_r`, `error_log` left from debugging) and for code orphaned by the sidebar and dashboard changes (old group toggles and chevrons, the dashboard analytics mount). None was found in shipped code apart from intentional logging.
- Policy and timezone lookups are cached per request only, not across requests, so one tenant's settings cannot leak to another and changes apply immediately.
- The new timezone resolver and MFA gate add one cached lookup per request. The workflow fixes add one conditional `UPDATE` per conversion.
- No large refactor was attempted without a measured problem. The response-time probe (`tests/perf_probe.php`) was not rerun in this pass.

## 13. Testing

Numbers are in `docs/TEST_RESULTS.md` section "0-impl". In short:

- **PHP suites:** SQLite 33 suites with 0 failures; MySQL 8 and MariaDB 10.6 28 suites each with 0 failures (5 SQLite-fixture suites skipped by design).
- **Browser:** the navigation UI test covers every role at desktop, tablet and phone widths (509 checks). Smoke, branch, alerts, wizard, GTM client and ecosystem visual QA (8 viewports) all pass in Chrome, and the cross-browser smoke passes in Firefox.
- **BLOCKED:** Safari needs "Allow Remote Automation" enabled in Safari's Developer settings on this Mac, which only the machine owner can do.
- **Not tested:** physical phones and tablets (only responsive emulation was used), production hosts, live payment, SMTP, WhatsApp and OIDC providers.

## 14. Deployment notes (not performed)

1. Back up the database and files first.
2. The first request adds four columns: `branches.timezone`, `users.timezone` and `financials.refundStatus` (nullable) and `financials.refundedAmount` (default 0). This is additive only; no existing data is rewritten.
3. Warn every ROOT, tenant administrator and global manager that MFA enrolment will be required at their next sign-in, and keep shell access for `scripts/reset_mfa.php`.
4. A public demo host that shares privileged demo logins must switch `privilegedMfaRequired` off in the ROOT security policy.
5. Rollback: restore the previous release. The new columns are ignored by older code.
