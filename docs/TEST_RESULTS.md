# Test Results

**Execution date:** 2027-01-02 (latest section); earlier sections keep their own dates  
**Environment:** macOS local PHP CLI and PHP built-in server; each automated test uses an isolated throwaway SQLite database and temporary JSON path; headless Chrome uses an isolated temporary profile. No production data or workspace runtime database was modified.

## 0-deep. Latest verification — release 2.3.0: deep clean, database integrity and glass design system (2027-01-02)

Environment: macOS PHP 8.6.0, Node 26.15.1, isolated SQLite databases, disposable MySQL 8.0.46 and MariaDB 10.6.28 Docker containers (started for the run and stopped afterwards), headless Chrome and Firefox. The engines ran one after another because `config/maintenance.json` is shared. No production host, production database or live provider was used.

**PHP suites (`tests/run_all.sh`):**

| Engine | Result |
|---|---|
| SQLite | 35 suites, **2,794 passed, 1 failed** in the chain run. The failure was fixed and that suite rerun (see below): **2,795 passed, 0 failed** |
| MySQL 8.0.46 | **30 suites, 2,361 passed, 0 failed** (5 SQLite-fixture suites skipped by design) |
| MariaDB 10.6.28 | **30 suites, 2,361 passed, 0 failed** (same 5 skipped) |

- The SQLite failure was `test_deployment_engine.php` 246/1, "Auto-upgrade records platform version history automatically". Its hypothetical "newer" package was numbered 2.3.0, which is now the real release, so the upgrade correctly recorded the real 2.3.0 title from `config/release_history.json`. The fixture packages were renumbered to 8.3.0, 8.4.0 and 8.5.0 with no assertion removed or relaxed. The standalone rerun gave **247 passed, 0 failed**. The full SQLite chain was not rerun after this test-only change.
- `test_db_integrity.php` (new): **26/26 on SQLite**, including a full upgrade through deployment entry 0002 of a scratch copy of the workspace database (10,231 rows and 176 tables, all preserved). **19/19 on MySQL and on MariaDB**; the copy-upgrade checks are SQLite-only.
- `test_hardening_regressions.php`: 132/0, including 3 new checks that branding links skip DNS lookups.
- `test_workflow_integration.php`: 42/0 on all three engines. Before the fix, the concurrent PT booking returned HTTP 500 because an IPv6 DNS lookup in branded email rendering had no timeout; this also reproduced on the previous commit.

**Browser suites:**

| Suite | Result |
|---|---|
| `glass_visual_qa.mjs` (new; ROOT, admin, front desk, trainer and member at 320, 360, 390, 768, 1024, 1280, 1440 and 1600px: glass fallbacks, solid data surfaces, contrast, no horizontal overflow) | 290/290 |
| `test_navigation_ui.mjs` | 509/509 |
| `browser_smoke.mjs` (Chrome) | 46/46 |
| `ecosystem_visual_qa.mjs` | 36/36 |
| `ecosystem_ui_flow.mjs` | 20/1 in the chain run. The test pinned the Docs badge to `v2.1.0`, but Docs inside Core shows `version.txt`; it now reads `version.txt`. Rerun: **21/21** |
| `ui_audit.mjs` (12 roles × desktop, tablet and phone, every sidebar destination) | The chain's 30-minute timeout stopped it on the last role with 0 issues so far. Full rerun: **1,134 pages, 0 issues** |
| `test_branch_ui.mjs` | 27/27 |
| `alerts_browser_smoke.mjs` | 12/12 |
| `setup_wizard_browser.mjs` | 22/22 |
| `test_gtm_client.mjs` | 62/62 |
| `cross_browser_smoke.mjs` with `BROWSER=firefox` | 14/14 |
| Safari | **BLOCKED** (unchanged: needs "Allow Remote Automation" from the machine owner) |

**Database tooling:** `tools/db/integrity_report.php` ran on a copy of the workspace database. The file hash was identical before and after. It reported 5 orphaned demo `batch_members` rows, 1 orphaned failed `payment_orders` row, 0 duplicate business keys, and 31 missing indexes (present after the schema sync). It changed nothing; see `docs/DATABASE_INTEGRITY_REPORT.md`.

**Security checks:** `tools/security/secret_scan.py` found 0 findings that aren't allowlisted. Static checks report 0 open issues. `npm audit` reports 0 vulnerabilities in both packages.

**Not verified in this pass:** Safari, physical devices, production hosts, live payment, SMTP, WhatsApp and OIDC providers, and a dark theme (not applicable: the application has no dark-theme architecture; see `docs/GLASSMORPHISM_DESIGN_SYSTEM.md`).

## 0-impl. Verification — release 2.2.0: setup, versioning, workflow integration, mandatory MFA, navigation and timezones (2027-01-02)

Environment: macOS PHP 8.6.0, Node 26.15.1, isolated SQLite databases, disposable MySQL 8.0 and MariaDB 10.6.28 Docker containers (started for each run and stopped afterwards), headless Chrome, Firefox through WebDriver BiDi. Synthetic accounts and data only; no production system or workspace runtime database was touched. The engines ran one after another on the final 2.2.0 code.

**PHP suites (`tests/run_all.sh`):**

| Engine | Result |
|---|---|
| SQLite | **33 suites, 2,743 passed, 0 failed** |
| MySQL 8.0 | **28 suites, 2,321 passed, 0 failed** (5 SQLite-fixture suites skipped by design) |
| MariaDB 10.6.28 | **28 suites, 2,321 passed, 0 failed** (same 5 skipped) — see the note below |

New suites in this release (they run on every engine):

| Suite | Checks |
|---|---|
| `test_workflow_integration.php` | 42 — concurrent enquiry to member (gym) and enquiry to admission (martial arts), one conversion and one audit entry per enquiry, salesperson = lead owner, branch refusal, lost audit, concurrent PT bookings against a one-session package, customer invoice branch guards, refund recorded on the receipt and in revenue |
| `test_mfa_enforcement.php` | 32 — default policy by environment, enrolment gate for ROOT and administrators, members and other staff unaffected, session revocation, disable refused while mandatory, CLI recovery, audit, no secrets in logs |
| `test_timezones.php` | 28 — resolution order, IANA validation on every write path, DST gap and overlap, display fields |
| `test_versioning.php` | 36 |
| `test_setup_wizard_e2e.php` (SQLite fixture) | 28 |

**Browser suites** — **728 checks, 0 failed:**

| Suite | Result |
|---|---|
| `test_navigation_ui.mjs` (every demo role; desktop, tablet and phone widths; rail, headers, search, role home) | 509/509 |
| `browser_smoke.mjs` (Chrome) | 46/46 |
| `test_branch_ui.mjs` | 27/27 |
| `alerts_browser_smoke.mjs` | 12/12 |
| `setup_wizard_browser.mjs` (six steps, install, sign-in, phone layout) | 22/22 (eight consecutive runs) |
| `test_gtm_client.mjs` | 62/62 |
| `ecosystem_visual_qa.mjs` (Core, WWW, Docs, Legal at 8 viewports) | 36/36 |
| `cross_browser_smoke.mjs` with `BROWSER=firefox` | 14/14 |
| `cross_browser_smoke.mjs` with `BROWSER=safari` | **BLOCKED** — Safari refuses automation until "Allow Remote Automation" is enabled in Safari's Developer settings, which needs the machine owner |

**Problems found and fixed during verification:**
- `test_core_platform.php` caught the new timezone routes returning a raw exception message; they now use `oxyfitPublicErrorMessage`.
- `browser_smoke.mjs` and `cross_browser_smoke.mjs` still expected analytics cards on the dashboard, which the role home replaced. They now check the role home, confirm there is no duplicate analytics block, then run the same analytics checks (KPIs, charts, recent enquiries, period filter) on the Business Analytics page.
- `setup_wizard_browser.mjs` failed intermittently ("Cannot take screenshot with 0 width") because it looked for the verification list while the server-rendered result page was still loading. It now waits for the page to finish loading.
- The version bump exposed two tests coupled to the live version. `test_deployment_engine.php` copied the workspace `version.txt` into a fixture meant to be an installed 2.1.0 release, so it now pins its own baseline. The release assertion in `run_tests.php` now expects Core 2.2.0 on ecosystem `2027.01.02`, with Public, Docs and Legal still at 2.1.0, and the new row in the Docs compatibility matrix.

**Note on the MariaDB run:** the machine went to sleep for about five hours during the final MariaDB run, while `test_security_audit.php` was in progress. Its signed-in test sessions expired under the 15-minute idle timeout, so 10 checks got HTTP 401. That suite was rerun on MariaDB straight afterwards and passed 61/61. The other 27 MariaDB suites passed in the same run.

**Not verified in this pass:** Safari (blocked, above), physical phones and tablets (only responsive emulation was used), production hosts, live payment, SMTP, WhatsApp and OIDC providers, and the SPA MFA enrolment dialog in a browser (covered by API tests and code review). The desktop `ui_audit.mjs` sweep and `perf_probe.php` were not rerun.

## 0-sec. Earlier verification — security hardening and production security audit (2027-01-01)

Environment: macOS PHP 8.6.0, Node 26.15.1, isolated SQLite databases, disposable MySQL 8.0 and MariaDB 10.6.28 Docker containers (started for the run, stopped afterwards), headless Chrome. Synthetic accounts and data only; no production system or workspace runtime database was touched. Engines ran one after another because `config/maintenance.json` is shared.

| Run | Result |
|---|---|
| `tests/run_all.sh` SQLite | **28 suites, 2,558 passed, 0 failed** |
| `tests/run_all.sh` MySQL 8.0 | **24 suites, 2,170 passed, 0 failed** (4 SQLite-fixture suites skipped by design) |
| `tests/run_all.sh` MariaDB 10.6.28 | **24 suites, 2,170 passed, 0 failed** (same 4 skipped) |
| `tests/test_navigation_ui.mjs` | 407/407 |
| `tests/browser_smoke.mjs` | 44/44 |
| `tests/test_branch_ui.mjs` | 27/27 |
| `tests/alerts_browser_smoke.mjs` | 12/12 |
| `tools/security/secret_scan.py` (working tree) | 0 real secrets; 113 synthetic fixture matches in `tests/` allowlisted |
| `tools/security/secret_scan.py --history` (Core, WWW, Docs, Legal, Branding) | 2 findings, both in Core commit `6b5492edc7` (historical defaults, SEC-20) |
| `tools/security/static_checks.py` | 0 open findings, 4 allowlisted with reasons |
| `npm audit` (`tools/frontend`, `whatsapp-bridge`) | 0 vulnerabilities |
| PHP lint | Every tracked PHP file on PHP 8.1 (Docker) and 8.6 |

**New suite:** `tests/test_security_audit.php` — 50 checks on every engine: 3,750+ request role/route matrix (no 5xx, no stack traces/SQL/paths/hashes/session keys, anonymous access only on allow-listed routes), ROOT-only and admin-only refusal, platform pricing/gateway/plan/role escalation, cross-tenant IDOR on enquiries, financials, receipts and CRM leads, spoofed tenant/branch headers and body `institutionId`, member data scoping, Argon2id storage and legacy upgrade, hashed session storage and in-place migration, cookie flags, no enumeration, lockout with `Retry-After`, logout and disabled-account sessions, single-use reset revoking sessions and refresh tokens, per-account reset cap, Google exchange replay/MFA/disabled, CSRF refusal and acceptance, CORS origin matrix, CSP/frame/nosniff headers, `no-store`, HSTS scope, 25 sensitive paths and client-IP derivation. A deliberately reintroduced pricing escalation made two checks fail, confirming the suite detects it.

During the first SQLite pass `run_tests.php` caught one regression from this work (the development router returned 403 instead of 404 for `/docs/manifest.php`); the redundant rule was removed and all runs above are after that fix.

**Not verified in this pass:** production hosts, TLS, DNS, LiteSpeed itself (Apache 2.4 used for `.htaccess`), live MySQL grants, live SMTP/payment/OIDC providers, the SPA Google-MFA prompt in a browser, Safari and physical devices.

## 0-eco. Earlier verification — ecosystem UI/UX rebuild, branch context, setup and GTM isolation (2027-01-01)

Environment: macOS PHP 8.6.0, Node 26.15.1, isolated SQLite databases and headless Chrome. No workspace runtime database was modified. MySQL/MariaDB containers were not available for this pass; the new setup/GTM/branch suites and the full SQLite suite ran locally.

**PHP suites** — `tests/run_all.sh` (SQLite): **27 suites, 2,508 passed, 0 failed.** New/changed suites:

| Suite | Result |
|---|---|
| `test_branch_scope.php` (new) | 36/36 |
| `test_gtm.php` (new) | 121/121 |
| `test_setup_install.php` (new, isolated fresh-install fixture) | 58/58 |
| `test_setup_recovery.php` | 59/59 |
| `run_tests.php` (shell assertions updated) | 378/378 |
| All other PHP suites (22) | 1,856/1,856 |

**Browser/client suites** — **609 checks, 0 failed:**

| Suite | Result |
|---|---|
| `tests/test_navigation_ui.mjs` (all roles, shell/header/sidebar/search) | 407/407 |
| `tests/browser_smoke.mjs` | 44/44 |
| `tests/alerts_browser_smoke.mjs` | 12/12 |
| `tests/test_branch_ui.mjs` (new) | 27/27 |
| `tests/test_gtm_client.mjs` (new, Node VM + localhost browser) | 62/62 |
| `tests/ecosystem_ui_flow.mjs` (WWW/Docs/Legal flows) | 21/21 |
| `tests/ecosystem_visual_qa.mjs` (8 viewports, Core/WWW/Docs/Legal) | 36/36 |

Additional layout audit: `tests/ui_audit.mjs` (desktop, all 12 demo roles, every sidebar destination) audited **379 pages with 0 issues** after updating its page-header selector to recognise the role-home header (`.oxy-home-head`). Tablet and phone coverage in this pass comes from `test_navigation_ui.mjs`, `test_branch_ui.mjs` and `ecosystem_visual_qa.mjs`.

**What the new tests prove:**
- **Branch scope (server):** All Branches aggregation/filtering for dashboard, search and database snapshot; CRM report partition; switch persistence through verify-session and `X-Branch-Id`; 403 for unauthorised branches for branch manager, front desk, member, ROOT and cross-institution callers; safe reset and old-branch loss after permission changes.
- **Branch selector (browser):** options, All Branches aggregation, busy/loading state, KPI scoping, request header, search filtering, refresh persistence, reset, rollback on server failure, invalid option rejection, branch-manager restrictions, client-side permission-loss reset, hidden control for ROOT/member.
- **GTM (server + client):** exact host matrix for `www.oxyfit.org`/apex → `GTM-PRNT6C8R` only and `www.oxyfit.app`/`demo.oxyfit.app`/customer `<tenant>.oxyfit.app` → `GTM-PZPQRRCC` only; substring/nested/reserved/wrong-surface/spoofed-meta/localhost rejects; single loader; consent defaults denied; noscript placement; no hardcoded containers; Docs/Legal clean; identical helper copies; allowlisted events with PII/phone/email/token/query stripping and 80-char truncation; deny drops events; grant flushes one page_view; stored grant restores; SPA pushState/replaceState/same-path dedupe; localhost emits no GTM script, meta, event or network request on Core and WWW.
- **Setup install (isolated HTTP server):** first-run page sections, no bootstrap passwords in HTML, no SMTP fields/requirement; missing/wrong CSRF and expired session rejected without writes; SQLite path traversal/non-`.sqlite`, missing/localhost/demo-without-opt-in URL and invalid timezone rejected; unreachable MySQL reports a clean error; interrupted/partial existing database blocks install and preserves its data; fresh install writes protected config/lock, creates/migrates SQLite, provisions separate reserved ROOT (`root`) and tenant admin (`admin`) accounts, persists config and stores no SMTP settings; success page masks credentials and rotates CSRF; credential download requires POST+session+current CSRF, supports JSON/TXT with `no-store`, and refuses other sessions; repeated POST redirects, setup GET redirects after completion, `force=1` requires platform administrator, and repeated/force attempts leave config/lock/data unchanged; config and lock are not world-readable/writable.
- **Ecosystem visual/flow:** Core/WWW/Docs/Legal shell at 1920×1080, 1600×900, 1440×900, 1366×768, 1024×768, 768×1024, 390×844 and 360×800 with no horizontal overflow, header clipping, label clipping, document scroll or breadcrumbs; WWW/Docs/Legal mobile navigation drawers, legal TOC/navigation/print styling, and no removed product features.

**Not verified in this pass:** live GTM container contents/tags in Tag Manager, production DNS/TLS/hostnames, Safari, physical devices, live SMTP/mailbox, payment/OIDC providers, MySQL/MariaDB rerun.

## 0-nav. Latest verification — navigation, global search and role dashboards (2027-01-01)

Command: `tests/run_all.sh` on SQLite, MySQL 8.0.46 and MariaDB 10.6.28 (disposable local Docker containers), plus the browser suites below. Totals: **SQLite 2,293 passed, 0 failed; MySQL 1,963 passed, 0 failed; MariaDB 1,963 passed, 0 failed.**

| Check | SQLite | MySQL 8.0.46 | MariaDB 10.6.28 |
|---|---|---|---|
| `test_global_search.php` (new) | 85/85 | 85/85 | 85/85 |
| `run_tests.php` | 378/378 | 378/378 | 378/378 |
| All other suites | 1,830/1,830 | 1,500/1,500 | 1,500/1,500 |
| `tests/test_navigation_ui.mjs` (new, headless Chrome, all 12 demo roles, 1440/834/390 px) | 267/267 | — | — |
| `tests/ui_audit.mjs` (ROOT, admin, front desk, trainer, member; desktop) | 195 pages, 0 issues | — | — |

**How the totals were obtained.** The three engines were first run in parallel. That run exposed a test-environment conflict: the deployment suites of one engine switch on maintenance mode through the shared `config/maintenance.json`, which made unrelated suites of the other engines fail with `503 maintenance` (SQLite `test_booking` and `test_category_engine`, one MySQL `run_tests` assertion). Those suites were re-run one at a time and passed, and the figures above use the sequential results. No maintenance file was left behind. Run the engines one after another.

**What the server-side suite proves** (`test_global_search.php`, all 12 demo accounts plus a custom role and a second organisation): sign-in required (401) and GET only (405); members refused on both endpoints and ROOT refused on the tenant dashboard; no record of another organisation appears in search or dashboards, including for crafted `types`; ROOT searches across organisations but never lists the ROOT account; branch-restricted staff never see the other branch, and a forged `branch` parameter returns 403; sales executives see only their own leads, and CRM team visibility sees leads of team members; trainers see only their assigned members; each role sees only the record types its permissions allow; phone, exact-ID, wildcard, short-query, SQL-injection, limit and paging behaviour; no password fields and masked phone numbers; dashboard profiles, KPI shape and links, no finance KPIs or quick actions for non-finance roles, ownership-scoped counts, custom-role KPIs and the branch table; the scope indexes exist on each engine.

**What the browser suite proves (interface only):** fixed groups with no collapse toggles, icons and labels on every item, no empty or duplicate entries, no ROOT-only items for tenants, member-only groups for members, header items, role badge, role home with server KPIs and working KPI links, search panel and keyboard navigation, highlighting for the latest query only, empty state, Features & Navigation, every sidebar item opening without errors for six roles, fixed-shell layout at three sizes, and no console errors.

**Defects found and fixed in this pass:** the "my attendance" KPI counted absences and had no link; KPI cards linked to screens the role cannot open; the cached dashboard path left the legacy admin KPI grid visible after a re-render; the branch table counted absences as check-ins; the Geolocation Access link created an Administration group for trainers; the two legacy admin links duplicated consolidated sections; the browser harness API sign-in lacked the public form token.

## 0. Centralized alerting and notifications (2027-01-01)

Command: `tests/run_all.sh` on SQLite, MySQL 8.0.46 and MariaDB 10.6.28 (disposable local Docker containers). `test_alerting.php` was re-run on MySQL and MariaDB after the schema fix described below. Totals: **SQLite 2,208 passed, 0 failed; MySQL 1,878 passed, 0 failed; MariaDB 1,878 passed, 0 failed.** Every suite other than `test_alerting.php` has the same count as in the Phase 2 table below; the four suites marked "SQLite only" there are skipped on MySQL and MariaDB.

| Check | SQLite | MySQL 8.0.46 | MariaDB 10.6.28 |
|---|---|---|---|
| `test_alerting.php` (new) | 93/93 | 93/93 | 93/93 |
| All other suites | 2,115/2,115 | 1,785/1,785 | 1,785/1,785 |
| `tests/alerts_browser_smoke.mjs` (new, headless Chrome) | 12/12 | — | — |
| `tests/ui_audit.mjs` (ROOT and admin, desktop) | 133 pages, 0 issues | — | — |

**Verification level for email:** all delivery tests used `tests/lib/smtp_sandbox.php`, a loopback-only SMTP server that records each accepted message. This is sandbox verification. **No message was sent through `mail.oxyfit.org` and no real inbox was checked**, so real mailbox delivery and production behaviour are *not verified*.

**Defects found and fixed in this pass:**
- On MySQL and MariaDB, the extra alerting columns (`ruleKey`, `windowCount`, queue `priority` and others) were silently skipped. `SHOW COLUMNS … LIKE ?` cannot be prepared natively (`ATTR_EMULATE_PREPARES` is off; MySQL 8.0.46 and MariaDB 10.6.28 both return error 1064), and the error was caught. The column check now reads the unfiltered `SHOW COLUMNS` output and filters in PHP. (`SHOW INDEX … WHERE Key_name = ?` does prepare on both engines; the index check was changed the same way for consistency only.)
- The queue worker's `expired` count included every expired message ever, not only those expired in the current run.
- The form response builder dropped the first field on each new page.
- A successful sender validation did not clear an earlier SMTP failure.
- The WWW, Docs and Legal reporter printed a PHP 8.5 `curl_close` deprecation warning into its output.
- A test assumed that of two messages queued in the same second, the first would always be attempted first. That order is not guaranteed on MySQL, so the test now checks that exactly one of the two was attempted.

## 0a. SaaS Phase 2, shared booking foundation (2027-01-01)

Command: `tests/run_all.sh` on SQLite, MySQL 8.0.46 and MariaDB 10.6.28 (disposable local Docker containers, each suite creates and drops its own database). Each engine was run separately on this pass; the new booking and concurrency suites were also re-run on MySQL and MariaDB after each concurrency fix. `php -l` is clean for every changed PHP file; `php scripts/generate_category_catalogue.php --check` passes through `test_category_engine.php`. No production data or workspace runtime database was modified.

| Suite | SQLite | MySQL 8.0.46 | MariaDB 10.6.28 |
|---|---|---|---|
| `run_tests.php` | 378/378 | 378/378 | 378/378 |
| `test_backup_restore_db.php` | 16/16 | 16/16 | 16/16 |
| `test_booking.php` (new) | 53/53 | 53/53 | 53/53 |
| `test_category_engine.php` | 58/58 | 58/58 | 58/58 |
| `test_concurrency.php` | 14/14 | 14/14 | 14/14 |
| `test_core_platform.php` | 142/142 | 142/142 | 142/142 |
| `test_deployment_api.php` | 37/37 | 37/37 | 37/37 |
| `test_deployment_engine.php` | 243/243 | SQLite only | SQLite only |
| `test_enterprise.php` | 369/369 | 369/369 | 369/369 |
| `test_enterprise_vapt.php` | 107/107 | 107/107 | 107/107 |
| `test_fitness_platform.php` | 53/53 | 53/53 | 53/53 |
| `test_gst.php` | 38/38 | 38/38 | 38/38 |
| `test_hardening_regressions.php` | 129/129 | 129/129 | 129/129 |
| `test_memberships.php` | 32/32 | 32/32 | 32/32 |
| `test_migration_rbac.php` | 26/26 | 26/26 | 26/26 |
| `test_monitoring.php` | 20/20 | 20/20 | 20/20 |
| `test_operations.php` | 110/110 | 110/110 | 110/110 |
| `test_refunds.php` | 103/103 | 103/103 | 103/103 |
| `test_release_gates.php` | 52/52 | 52/52 | 52/52 |
| `test_role_matrix.php` | 48/48 | 48/48 | 48/48 |
| `test_security_policy.php` | 28/28 | SQLite only | SQLite only |
| `test_setup_recovery.php` | 59/59 | SQLite only | SQLite only |
| **Total** | **2,115 passed, 0 failed** | **1,785 passed, 0 failed** | **1,785 passed, 0 failed** |

Notes:
- `tests/test_booking.php` covers feature resolution and direct-API gates (category layer for batches, Starter plan refusal for packs and resources), session validation, tenant and branch isolation, session booking and duplicate protection, `409 session_full`, ordered waitlist and first-member promotion with notification, member self-service ownership, class pack sale/consumption/depletion/refund with ledger entries, resource quote and overlap/adjacency plus branch and member checks, batch capacity, soft member removal and restore on the same row, soft batch deactivation, role permission refusals and the audit trail.
- `tests/test_concurrency.php` adds six parallel scenarios on an 8-worker server: 10 members racing for 3 places (exactly 3 book, 7 get `409 session_full`), one member booking 10 times (one active booking), 10 pack bookings consuming exactly 3 credits, 10 resource bookings for one slot (one success, 9 `409 resource_conflict`), two simultaneous cancellations promoting the first two waitlisted members in order, and 10 batch assignments filling exactly 3 places.
- The MySQL/MariaDB runs caught two real booking races (D9 waitlist promotion/positions and D10 batch overfill) that SQLite could not show because SQLite serializes writers. Both were fixed with locking current reads in `includes/services/booking.php` and re-verified. A related pack ledger locking gap (D11) was fixed in the same pass. The final full runs above are after those fixes.
- D8 (intermittent `run_tests` member-approval rejection history assertion on MySQL 8) did not reproduce in any Phase 2 run and remains open in `OXYFIT_KNOWN_DEFECTS.md`.
- No frontend, CSS or public-site files changed in Phase 2, so the browser smoke and UI audit results below were not re-run for this pass.

## 0b. Verification — SaaS Phase 1, category and feature engine (2027-01-01)

Command: `tests/run_all.sh` on SQLite, MySQL 8.0.46 and MariaDB 10.6.28 (disposable local Docker containers, each suite creates and drops its own database), run in parallel. `php -l` clean for every tracked PHP file; `node --check app.js` clean; `node tests/browser_smoke.mjs` 44 passed, 0 failed, no uncaught JavaScript errors.

| Suite | SQLite | MySQL 8.0.46 | MariaDB 10.6.28 |
|---|---|---|---|
| `run_tests.php` | 378/378 | 378/378 | 378/378 |
| `test_backup_restore_db.php` | 16/16 | 16/16 | 16/16 |
| `test_category_engine.php` (new) | 58/58 | 58/58 | 58/58 |
| `test_concurrency.php` | 8/8 | 8/8 | 8/8 |
| `test_core_platform.php` | 142/142 | 142/142 | 142/142 |
| `test_deployment_api.php` | 37/37 | 37/37 | 37/37 |
| `test_deployment_engine.php` | 243/243 | SQLite only | SQLite only |
| `test_enterprise.php` | 369/369 | 369/369 | 369/369 |
| `test_enterprise_vapt.php` | 107/107 | 107/107 | 107/107 |
| `test_fitness_platform.php` | 53/53 | 53/53 | 53/53 |
| `test_gst.php` | 38/38 | 38/38 | 38/38 |
| `test_hardening_regressions.php` | 129/129 | 129/129 | 129/129 |
| `test_memberships.php` | 32/32 | 32/32 | 32/32 |
| `test_migration_rbac.php` | 26/26 | 26/26 | 26/26 |
| `test_monitoring.php` | 20/20 | 20/20 | 20/20 |
| `test_operations.php` | 110/110 | 110/110 | 110/110 |
| `test_refunds.php` | 103/103 | 103/103 | 103/103 |
| `test_release_gates.php` | 52/52 | 52/52 | 52/52 |
| `test_role_matrix.php` | 48/48 | 48/48 | 48/48 |
| `test_security_policy.php` | 28/28 | SQLite only | SQLite only |
| `test_setup_recovery.php` | 59/59 | SQLite only | SQLite only |
| **Total** | **2,056 passed, 0 failed** | **1,726 passed, 0 failed** | **1,726 passed, 0 failed** |

Notes:
- `test_fitness_platform.php` crashed on MySQL and MariaDB in an earlier run this pass because a fixture used SQLite-only `INSERT OR IGNORE`; the fixture now uses the driver's syntax, assertions unchanged (D7 in `OXYFIT_KNOWN_DEFECTS.md`).
- In an earlier parallel run this pass, one `run_tests.php` assertion (member-approval rejection history) failed once on MySQL 8. It passed when rerun alone and in this final parallel run. Tracked as D8, open.
- `test_category_engine.php` covers registry integrity (routes, tables and tests exist, no dependency cycles), the 8 categories and aliases, the legacy ID migration, each resolution layer, martial-only features across all categories, plan limits and per-category entitlements, catalogue honesty and generated-doc freshness, and over HTTP: direct-API refusal on the Starter plan, branch limit, unknown plan, switch preview, 409 without confirmation, data preserved and history and audit written, tenant, branch and platform switches including cross-tenant attempts, and the browser start-up and enterprise section payloads.

## 0a. Business category exclusivity & sidebar navigation (2026-12-31)

Command: `bash tests/run_all.sh` on isolated SQLite databases (PHP CLI 8.6.0). All 20 suites exited `0`:

| Suite | Result |
|---|---|
| `run_tests.php` | 378/378 |
| `test_backup_restore_db.php` | 16/16 |
| `test_concurrency.php` | 8/8 |
| `test_core_platform.php` | 142/142 |
| `test_deployment_api.php` | 37/37 |
| `test_deployment_engine.php` | 243/243 |
| `test_enterprise.php` | 369/369 |
| `test_enterprise_vapt.php` | 107/107 |
| `test_fitness_platform.php` | 53/53 |
| `test_gst.php` | 38/38 |
| `test_hardening_regressions.php` | 129/129 |
| `test_memberships.php` | 32/32 |
| `test_migration_rbac.php` | 26/26 |
| `test_monitoring.php` | 20/20 |
| `test_operations.php` | 110/110 |
| `test_refunds.php` | 103/103 |
| `test_release_gates.php` | 52/52 |
| `test_role_matrix.php` | 48/48 |
| `test_security_policy.php` | 28/28 |
| `test_setup_recovery.php` | 59/59 |
| **Total** | **1,998 passed, 0 failed** |

Coverage added in this pass:
- `tests/test_fitness_platform.php`: every non-martial category has no admissions/exams modules and no belt/kyu/dan terminology or level options; Karate / Martial Arts retains both modules; stored terminology resolution and `applyBusinessCategoryToInstitution` force non-martial tenants off; tenant gates deny portals/modules without leaking feature names; CRM enquiry → admission conversion is blocked; demo tables hide belt exams/pending admissions for non-martial tenants only.
- `tests/run_tests.php`: public `/admission` and `/belt-exam` non-martial handling, custom legacy form submission path, legacy import category levels, CRM convert UI gating, category-gated markup/options/CSS, and sidebar collapse/rail/group polish assertions.
- `php -l` passed for all modified PHP files and `node --check` passed for `app.js` and `assets/enterprise.js`.

The MySQL/MariaDB matrix was re-run on all three engines in the Phase 1 and Phase 2 sections above after these changes; no live production database was modified.

## 0. Production readiness verification (2026-12-31)

**Engines:** SQLite 3 (PHP 8.6.0 PDO), MySQL 8.0.46 and MariaDB 10.6.28 (`10.6.28-MariaDB-ubu2204`), the last two in disposable local Docker containers. Command: `tests/run_all.sh`, with `OXYFIT_TEST_DB=mysql OXYFIT_TEST_MYSQL_PORT=… OXYFIT_TEST_MYSQL_PASS=…` for MySQL/MariaDB. Every suite creates and drops its own database.

| Suite | SQLite | MySQL 8.0.46 | MariaDB 10.6.28 |
|---|---|---|---|
| `run_tests.php` | 374/374 | 374/374 | 374/374 |
| `test_backup_restore_db.php` | 16/16 | 16/16 | 16/16 |
| `test_concurrency.php` (parallel requests, 8 workers) | 8/8 | 8/8 | 8/8 |
| `test_core_platform.php` | 142/142 | 142/142 | 142/142 |
| `test_deployment_api.php` | 37/37 | 37/37 | 37/37 |
| `test_deployment_engine.php` | 243/243 | SQLite only | SQLite only |
| `test_enterprise.php` | 369/369 | 369/369 | 369/369 ¹ |
| `test_enterprise_vapt.php` | 107/107 | 107/107 | 107/107 |
| `test_fitness_platform.php` | 29/29 | 29/29 | 29/29 |
| `test_gst.php` | 38/38 | 38/38 | 38/38 |
| `test_hardening_regressions.php` | 129/129 | 129/129 | 129/129 |
| `test_memberships.php` | 32/32 | 32/32 | 32/32 |
| `test_migration_rbac.php` | 26/26 | 26/26 | 26/26 |
| `test_monitoring.php` | 20/20 | 20/20 | 20/20 |
| `test_operations.php` | 110/110 | 110/110 | 110/110 |
| `test_refunds.php` | 103/103 | 103/103 | 103/103 |
| `test_release_gates.php` (pagination + 12 negative security tests) | 52/52 | 52/52 | 52/52 |
| `test_role_matrix.php` | 48/48 | 48/48 | 48/48 |
| `test_security_policy.php` | 28/28 | SQLite only | SQLite only |
| `test_setup_recovery.php` | 59/59 | SQLite only | SQLite only |
| **Total** | **1,998** | **1,640** | **1,640** |

² Earlier MySQL/MariaDB matrix counts before the business-category exclusivity and sidebar navigation pass; re-run in staging after deployment.

¹ The final matrix run exposed a non-deterministic "oldest PT invoice" choice when two invoices were created in the same second (MariaDB returned them in either order). The invoice number was added as a tie-breaker in `oxyfitPtPickSessionInvoice`. The suite then passed 3/3 times on MariaDB and once each on MySQL 8 and SQLite.

| Additional verification | Result |
|---|---|
| `tests/upgrade_rehearsal.php` (v2.1.0 → candidate) | MySQL 8.0.46: 43/43. MariaDB 10.6.28: 43/43 |
| `scripts/verify_backup_restore.php` on this installation | 15/15; live database SHA-256 unchanged |
| `tests/perf_probe.php` (5,000 members, 20,000 payments, 50,000 audit rows), before (`fdaaaf9`) and after | All 18 endpoints 200, all medians under 100 ms; payments page 12.8 MB → 32 KB |
| `npm audit` (`tools/frontend`, `whatsapp-bridge`) | 0 vulnerabilities, production and dev dependencies |
| Brand Kit Excel templates (invoice, payslip) | SHA-256 identical: 8 copies in Core, the Branding repository (`65b9096`) and the local Brand Kit source |

## 1. Automated test suites (Chunk 6 baseline)

| Suite | Command | Result |
|---|---|---|
| Enterprise functional (adds PT arrival/substitution/leave/session balance/invoice cancellation, receipts, credit notes, refund vouchers, branch legal entities, tax-inclusive pricing, invoice snapshots, GST report, coupons on PT and customer invoices) | `php tests/test_enterprise.php` | **369 passed, 0 failed** |
| Enterprise VAPT/security | `php tests/test_enterprise_vapt.php` | **107 passed, 0 failed** |
| Core regression (includes refund HTTP permission, tenant isolation, forged-webhook, branch GSTIN, CRM commission/conversion/team/scan routes, form builder, gateway validation gate, check-in access rules, membership renewal, bank transfer date, receipt PDF and GST report routes, coupon checkout, consent/unsubscribe/opt-out, Meta webhook signature, inventory, equipment, export centre, 20-category demo data, category-gated public portals/markup and sidebar polish) | `php tests/run_tests.php` | **378 passed, 0 failed** |
| Migration/RBAC compatibility | `php tests/test_migration_rbac.php` | **26 passed, 0 failed** |
| Security policy | `php tests/test_security_policy.php` | **28 passed, 0 failed** |
| Hardening regressions | `php tests/test_hardening_regressions.php` | **129 passed, 0 failed** |
| Fitness platform (business category module/terminology exclusivity, tenant gates, CRM conversion block, demo table gating) | `php tests/test_fitness_platform.php` | **53 passed, 0 failed** |
| Deployment engine | `php tests/test_deployment_engine.php` | **243 passed, 0 failed** |
| Setup safe recovery & repair | `php tests/test_setup_recovery.php` | **59 passed, 0 failed** |
| Deployment API | `php tests/test_deployment_api.php` | **37 passed, 0 failed** |
| Core platform (analytics, CRM board, lead codes, coupons incl. expiry and start date at checkout, demo data, Danger Zone, form→CRM, payment proofs, UTC audit stamps, CSP/SRI, net banking availability) | `php tests/test_core_platform.php` | **142 passed, 0 failed** |
| Role permission matrix (isolated organisation via the ROOT API, two branches, one real account per role: ROOT, 6 tenant roles, 5 job role templates, 1 organisation-defined custom role; 19 endpoints each; escalation, branch/organisation isolation, ROOT invisibility, PT and payslip scoping, exports, ROOT-only Danger Zone and deployment, `crmAccess`) | `php tests/test_role_matrix.php` | **48 passed, 0 failed** |
| Refunds, gateway adapters and reconciliation (provider HTTP stubbed; no live or sandbox gateway) | `php tests/test_refunds.php` | **99 passed, 0 failed** |
| Memberships and check-in (renewal, plan change, freeze, access decisions, reports) | `php tests/test_memberships.php` | **32 passed, 0 failed** |
| Branch-wise GST (GSTIN checksum, per-tenant supplier identity, CGST/SGST/IGST split, invoice/PT snapshots, PDFs, payslip employer) | `php tests/test_gst.php` | **38 passed, 0 failed** |
| Business operations (consent-gated dispatch, rate limiting, blocked jobs, expiry → renewal lead → renewal confirmation, inventory/POS/voids/transfers, equipment, export centre incl. background export over 5,000 rows and download security, role dashboards, before/after audit, demo isolation and non-zero demo dashboards) | `php tests/test_operations.php` | **110 passed, 0 failed** |
| Browser smoke (headless Chrome, real login form, refunds, reconciliation, modal stacking, GST invoice, global sidebar groups, loading/error/empty states with a held and failed request) | `node tests/browser_smoke.mjs` | **38 passed, 0 failed** |
| UI layout audit (headless Chrome; 12 roles (ROOT, 6 tenant roles, 5 job role templates) × desktop 1440×900, tablet 834×1112, phone 390×844; every visible sidebar destination checked for horizontal overflow, whole-page scroll, missing/misaligned page header and icon, off-screen or overlapping buttons, bottom bar covering content, JavaScript errors) | `node tests/ui_audit.mjs` | **1,134 page views, 0 issues, 0 JavaScript errors** (378 per viewport) |
| Backup and recovery drill on this installation (database, configuration, uploads; integrity; tamper and authorisation refusal; isolated restore compared table by table and file by file; live database unchanged) | `php scripts/verify_backup_restore.php` | **15 passed, 0 failed** |
| Response-time probe (demo organisation plus 5,000 members, 20,000 payments, 50,000 audit rows; 13 endpoints × 7 runs) | `php tests/perf_probe.php` | **13 endpoints 200, all medians under 100 ms** (payments list 12.8 MB and full data load 8.7 MB unpaginated: Known Limitations 58) |

All suites exited with code `0`. **Total: 1,870 PHP assertions plus 38 browser checks passed, 0 failed;** the UI audit reported 0 issues across 1,134 page views. No live or sandbox payment transaction was performed.

## 2. Coverage added by enterprise suites

### `tests/test_enterprise.php` (369)
- Custom role create/update/duplicate/status, assignment/history, base-role ceiling clamping, legacy compatibility.
- Geolocation consent, radius boundary, replay, stale timestamp, poor accuracy, invalid/missing payload, overrides scope/expiry, non-sales unaffected, validation logging.
- Geo exception requests: only a denied login from the last 15 minutes qualifies, one request per refusal, branch-scoped manager list and decision, no self-approval, 1–72 hour login-only override, rejection needs a reason, decisions are final and audited; coordinates stored to 3 decimals and cleared after 90 days; override expiry compared across UTC offsets.
- CRM ownership bootstrap, handover modes/permanent/temporary/pending approval, auto-return/unavailable owner, actual closer preservation, follow-up realignment, circular guard, automation idempotency/disabled rules, WhatsApp gating, attachments, reports.
- CRM conversion records (closer resolution, original owner kept, contributors, explicit/invalid closer, idempotency), commission policies and splits, reversal on reopening, won-lead handover and auto-return protection, team distribution rules and targets, scheduled and membership automation triggers, branch/lost-reason/forecast/commission/target reports.
- PT scheduling/confirm/dispute/start/outcome/completion confirmation, trainer gate, deadlines/reminders/escalation, reschedule, manager verification, invalid transitions.
- PT finance totals, partial payment, overpayment rejection, refunds/adjustments, line immutability, settlement generation/net/label/numbering/approval/payment ref/immutability/reopen restrictions, branch summary, PDF.
- Payroll profile validation, attendance-linked calculation/missing-attendance blocking, adjustments, approval/lock, payslip generation/idempotency/number/PDF, self-only listing, manager access.
- Customer invoice numbering/legal entity uniqueness, payment/partial/overpayment, credit notes, cancellation guards, PDF/SMTP-unconfigured behavior.
- Audit redaction/log injection/status inference; branded PDF sanity.

### `tests/test_enterprise_vapt.php` (107)
- Follow-up lists load for Front Desk and Staff (own follow-ups only) and with the "Mine" filter; workspace section access map equals the route checks for each role.
- RBAC boundaries/hard denials for Member/Staff/Front Desk/Branch Manager/Global Manager/Admin.
- Custom-role escalation/ceiling/deactivation/self-change/cross-tenant/ROOT protections.
- Geo tenant scope, revoked consent, 2 km cap, override scope, malformed/negative accuracy/null-island/future payloads, validation metadata.
- CRM cross-tenant isolation, owner target validation, branch scope, approval guard, circular automation block, report isolation.
- PT member/trainer isolation, manager override denial, refund/adjustment bounds, cancelled invoice guards, line immutability, settlement rate override/approval guard.
- Payroll negative salary/invalid PAN, tenant lookup, Member denial, self-only payslips.
- Customer invoice tenant isolation, overpayment, partial payment, immutability, paid cancellation guard, numbering isolation, PDF escaping, Staff payment denial.
- Audit status/metadata/timestamp/request ID/injection/redaction/export ledger assertions.

### Chunk 5 additions in other suites
- `tests/run_tests.php`: maintenance mode returns 503 to non-ROOT users while the matching deployment lock is held (ROOT and `/api/version` stay available, a lock from another run is ignored); the bulk `POST /api/db` sync returns 410 and writes nothing; the public geo exception endpoint rejects unknown attempts; the manual version bump returns 410 without touching `version.txt`.
- `tests/test_core_platform.php`: no wipe scope includes the ledger, expenses, salaries, coupon redemptions or refunds; the finance wipe keeps paid, partly paid and refunded rows; the members wipe keeps invoiced PT sessions; demo reset is a separate scope previewing demo-flagged rows.
- `tests/test_security_policy.php`: baseline written once, customised policy survives ordinary updates, migrations apply once, change only their own known keys and are recorded.
- `tests/test_deployment_engine.php`: upgrade records cache and per-organisation steps, maintenance clears after the run, packages without an active ROOT uploader are refused, maintenance is lock-bound and expires with the lease.

### Chunk 6 additions
- `tests/test_role_matrix.php` (new) found two real defects: custom roles based on Staff saw branch-wide PT sessions, payslips and follow-ups, and custom trainers were missing from the trainer picker. A negative control (scoping helper disabled) makes the Trainer and Fitness Coach checks fail. `ROLE_MATRIX_DUMP=1` prints the observed matrix.
- The UI audit's page lists showed that Sales custom roles had no CRM menu; after the fix they list the CRM pages and Accounts & Finance does not.
- §36 functional areas mapped to executed tests: `docs/FINAL_DELIVERY_REPORT.md` section 24.

## 3. Static verification

- `php -l` passed for all modified/new PHP files.
- `node --check` passed for `app.js`, `assets/enterprise.js` and `assets/enterprise-modules.js`.

## 4. Runtime/HTTP/browser smoke

- `GET /` returned HTTP 200 SPA shell with enterprise CSS/JS references.
- `GET /api/public/system-info` returns only `serverTimestampUtc`, `serverTimestampUnix` and `serverTimestampMs` (no IP, timezone, region or version), with `no-store` caching.
- Unauthenticated `GET /api/health` and `GET /api/enterprise/crm/leads` returned 401 without data.
- `tests/browser_smoke.mjs` (headless Chrome, isolated profile and throwaway SQLite database) verifies: the login clock reads `UTC YYYY-MM-DD HH:MM:SS`, has no background/border container and ticks live; no public IP or timezone region is rendered; the Administrator signs in through the real login form; the Administration Overview renders the Business Analytics KPI cards, charts and recent-enquiries table and the period filter refreshes them without a page reload; the Sales Pipeline Board renders stage columns and lead cards with `OXY-LEAD-YYYY-NNNNNN` codes, a stage move updates in place and persists after reload; a bulk coupon batch of 25 lists in the coupon table; and no uncaught JavaScript errors occur.
- The browser smoke run found and fixed two defects that the PHP suites could not see: the analytics/Kanban/coupon module threw during load because its action registry was initialised after first use (actions never registered), and analytics only mounted on the staff dashboard, not the Administration Overview.
- Setup recovery/repair and always-auto-upgrade suites cover verified existing-database recovery, non-destructive safe repair of incomplete/legacy schemas (verified backup, additive tables/columns, preserved data, audit row, credential/CSRF/rate-limit/installed-state gates), deployment safety gates, version-history sync and automatic cron/post-upload upgrade paths.
- Headless Chrome authenticated Administrator login succeeded (`role=admin`, dashboard), `#nav-enterprise-link` opened Enterprise Workspace, `/api/enterprise/dashboard` returned 200, Role Dashboard rendered 23 authorized section buttons from live DB data with **0 console/runtime errors**.

Full manual/runtime evidence: `audit/enterprise/16-manual-testing-results.md`.

## 5. Not covered automatically

- MySQL/MariaDB execution against a copy of the production database or the production server version (local disposable MySQL 8.0.46 and MariaDB 10.6.28 containers are covered in §0; a staging upgrade rehearsal is still required).
- Real SMTP/WhatsApp/payment-provider delivery (no credentials supplied).
- Physical iOS/Android/desktop browser UAT for responsive UI and geolocation permission prompts.
- Load/performance benchmarking on production-size tenant datasets.

## 6. Known test-environment notes

- PHP CLI tests invoke services directly and use temporary SQLite files; helper patterns may avoid response-terminating helpers (`jsonError`/`assertBranchAccess`) by testing lower-level scope/error helpers.
- Deployment test fixtures copy a fixed subset and exclude `enterprise_schema.php`; migration integration is guarded by `file_exists` so those suites remain compatible.
