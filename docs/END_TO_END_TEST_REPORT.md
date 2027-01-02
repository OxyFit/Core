# End-to-End Test Report

**Date:** 2027-01-02
**Release:** Core 2.4.1
**Environment:** local development only.
- PHP 8.6 CLI and built-in server;
- SQLite 3.54;
- disposable Docker containers MySQL 8.0.46 (`oxy-mysql8`) and MariaDB 10.6.28 (`oxy-maria106`), started for the run and stopped afterwards;
- headless Google Chrome and Firefox 162.

**Data:**
- Each suite creates its own throwaway database with synthetic accounts and records.
- Sign-in and performance checks on real data ran against copies of the workspace database in `/tmp/oxy_live/`.
- `tests/run_all.sh` fails the run if any suite changes the workspace database or runtime config. No run reported a change.

**Scope:** nothing here was run against production, and no result here is production verification.

Every number below comes from a run made for this release. Nothing is estimated.

## 1. PHP suites on three database engines

Runner: `tests/run_all.sh` (one summary line per suite, logs kept per run).

| Engine | Suites | Checks passed | Failed | Notes |
|---|---|---|---|---|
| SQLite 3.54 | 39 | 2,823 | 0 | all suites |
| MySQL 8.0.46 | 34 | 2,390 | 0 | 5 suites built on SQLite fixtures are skipped by design |
| MariaDB 10.6.28 | 34 | 2,390 | 0 | same 5 suites skipped |

The five suites built on SQLite fixtures are `test_deployment_engine`, `test_setup_install`, `test_setup_recovery`, `test_setup_wizard_e2e` and `test_security_policy`.

New or changed suites in this release:

| Suite | SQLite | MySQL 8 | MariaDB 10.6 | Covers |
|---|---|---|---|---|
| `test_sqlite_concurrency.php` | 11/0 | 1/0 (SQLite-only checks skipped) | 1/0 | single-row cursors release the snapshot; a control without the fix fails; migration under concurrent commits makes 0 stale writes; the migration lock is exclusive and is released |
| `test_dark_theme.php` | 6/0 | not re-run | not re-run | light-only interface: no dark stylesheet/generator/controls/cookie/OS-preference rules; stored and hostile cookies are ignored |
| `test_db_accounts.php` | 1/0 (server checks skipped) | 11/0 | 11/0 | least-privilege account: can read, write and migrate; cannot read `mysql.user`, create databases or create users; failed verification leaves no account |
| `test_setup_mysql_account.php` | skipped (MySQL only) | 9/0 | 9/0 | a real wizard install stores `oxyfit_app_…`; the administrator password appears nowhere; sign-in works |
| `test_setup_wizard_e2e.php` | 33/0 | — | — | no ROOT password field; posted ROOT values ignored; credential handling |
| `test_setup_install.php` | 66/0 | — | — | the ROOT password from the environment is never repeated in the credentials download (JSON and TXT) |
| `test_setup_recovery.php` | 60/0 | — | — | safe repair also binds a blank default tenant host from the persisted Application Base URL |
| `test_deployment_engine.php` | 249/0 | — | — | the clean reset refuses a weak supplied password |
| `run_tests.php` | 380/0 | not re-run | not re-run | release pins for 2.4.1, configured deployment origin resolution/binding and HTTP host-policy regressions |

## 2. Browser suites

All browser suites ran in headless Chrome unless noted. Each starts its own PHP server on a throwaway database.

| Suite | Result | Covers |
|---|---|---|
| `browser_smoke.mjs` | 49/0 | sign-in submitted before the form token loads; QR, screenshot and PDF libraries load on demand with integrity hashes; light-only interface has no theme controls or dark stylesheet and a dark theme cookie cannot change it; compact rail |
| `test_navigation_ui.mjs` | 533/0 | 12 roles: rail by default, keyboard focus expands it over the content with labels, it returns to the rail when focus leaves; header with no title or breadcrumbs, search left, actions right; RBAC-filtered navigation; independent scrolling at desktop, tablet and phone sizes |
| `glass_visual_qa.mjs` | 290/0 | 5 roles at 8 viewports (1920×1080, 1600×900, 1440×900, 1366×768, 1024×768, 768×1024, 390×844, 360×800) in the light-only interface; no overflow; KPI contrast of at least 4.5:1; solid tables and inputs; reduced-transparency and reduced-motion fallbacks |
| `ui_audit.mjs` | 1,134 pages, 0 issues | 12 roles × desktop, tablet and phone, every sidebar destination: horizontal overflow, whole-page scrolling, header structure, overlapping or off-screen buttons, JavaScript errors |
| `ecosystem_visual_qa.mjs` | 36/0 | 64px rail with the popover beside it; ecosystem layouts |
| `setup_wizard_browser.mjs` | 23/0 | ROOT-less wizard, end to end to sign-in |
| `test_branch_ui.mjs` | 27/0 | branch selector and branch scope |
| `alerts_browser_smoke.mjs` | 12/0 | ROOT alert centre; tenant administrator refused |
| `ecosystem_ui_flow.mjs` | 21/0 | Public, Docs and Legal flows; Docs version badge matches `version.txt` |
| `test_gtm_client.mjs` | 62/0 | analytics client |
| `cross_browser_smoke.mjs` (Firefox 162) | 14/0 | sign-in, role home, analytics, server-paged payments, member profile, CRM board, 4 phone and tablet sizes |

`tests/css_parity.mjs` is a before-and-after snapshot tool, not a pass/fail suite. It was not used for this release.

## 3. Checks on a copy of the real database

| Check | Result |
|---|---|
| Live workspace database unchanged | SHA-256 starts with `3a20fe4ce7974e63` before and after all work; write-ahead log empty |
| Upgrade from 2.2.0 on a copy | additive only; indexes 164 → 195; no rows lost (`docs/DATABASE_PRESERVATION_REPORT.md`) |
| Sign-in and user lifecycle probe (24 checks) | 24/24: wrong password refused; sign-in for `admin` and `root`; weak password refused; create, list, sign-in, server-side 403s, edit, sign-out on role change, reset, forced change, own change, disable, reactivate, identical reset-request answers, ROOT delete, logout |
| Parallel sign-ins (SQLite) | 200 of 200 succeeded; previously 80 of 80 failed |
| Three rounds of 192 requests straight after a code update | all returned 200, with no new "database is locked" log entries (previously 8 per round) |
| Page-load benchmark | returning sign-in transfers 610 KB, down from 11,058 KB; sign-in to home takes 275 ms, down from 300 ms (`docs/PERFORMANCE_REPORT.md`) |

The probe and stress scripts are kept outside the repository because they need the copied database and its test passwords. The numbers are recorded here and in the performance report.

## 4. Test changes made during this release, and why

| Test | Change | Reason |
|---|---|---|
| `test_navigation_ui.mjs`, `browser_smoke.mjs`, `ecosystem_visual_qa.mjs` | expect a 64px rail instead of a sidebar that opens fully at 1280px and wider | The brief requires a compact rail that expands on hover or focus. The new navigation checks are stricter: keyboard focus must expand the rail with visible labels, and the rail must collapse when focus leaves. |
| `test_navigation_ui.mjs` | enables CDP focus emulation around the focus check | Headless pages have no window focus, so the browser never fires `focusin`. A probe confirmed the rail opens once focus events are delivered. |
| `alerts_browser_smoke.mjs` | reads the link's accessible name instead of its visible text | In the rail the label is visually hidden; the link is still named "Notification & Alert". |
| `test_setup_install.php` | asserts the ROOT password from the environment is *not* in the credentials download | 2.4.0 stops repeating operator-held secrets. The old check required the opposite. |
| `test_setup_wizard_e2e.php`, `setup_wizard_browser.mjs` | assert there is no ROOT password field | The wizard requirement changed. |
| `test_deployment_engine.php` | reset passwords meet the policy; a weak one is refused | The clean reset now enforces the policy. |
| `test_dark_theme.php`, `browser_smoke.mjs`, `glass_visual_qa.mjs` | assert the light-only interface and that stored/hostile theme cookies and OS preference cannot switch it | The requirement is to keep the default appearance light only; theme switching, dark styles and the generated dark layer were removed. |

No check was removed to make a run pass.

## 5. Not covered

| Area | Status | Reason |
|---|---|---|
| Safari | BLOCKED | `safaridriver` automation is not enabled on this machine |
| Dark theme | NOT APPLICABLE | the interface is intentionally light-only |
| Email delivery (password-reset links, alerts) | BLOCKED | no SMTP credentials are configured; sending is covered only up to the queue |
| Payment gateways | BLOCKED | no provider credentials; webhook signature handling is covered by existing suites |
| Production or staging | NOT APPLICABLE | no deployment was made, as required |
| Moving an existing MySQL installation to a least-privilege account | IDENTIFIED — NOT FIXED | manual step; documented in the 2.4.0 upgrade notes |
