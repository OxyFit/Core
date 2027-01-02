# Deep Clean Report

**Date:** 2027-01-02
**Release:** Core 2.3.0
**Scope:** the Core repository (PHP API, services, SPA JavaScript, CSS, routes and dependencies), plus the database layer (see `docs/DATABASE_INTEGRITY_REPORT.md`) and the design layer (see `docs/GLASSMORPHISM_DESIGN_SYSTEM.md`).
**Environment:** local development only, synthetic data, a read-only copy of the workspace database, and disposable MySQL 8 and MariaDB 10.6 containers. Nothing was deployed.

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## 1. Method

The baseline inspection ran three independent read-only audits over the Git-tracked files:
1. unused PHP functions, JavaScript globals, files and routes, and duplicate implementations;
2. hard-coded or simulated UI data, and actions that report success without checking the server;
3. the database entity map, index coverage, types, orphans and duplicates.

Nothing was removed on the audits' word alone. Before each removal I re-checked it myself:
- `git grep -w <name>` across every tracked file (PHP, JS, MJS, HTML, JSON, tests, public, legal), ignoring only Markdown;
- a second search for names built at runtime (`window['open' + x]`, `'oxyfit' . $name`, `call_user_func`).

An item was removed only when its definition, or its definition plus a `window.X = X` export, was the only hit.

## 2. Removed (verified unused)

### DC-01 — Unused PHP helpers
- **Status:** FIXED AND VERIFIED

| Function | File | Evidence |
|---|---|---|
| `isPlatformRoleKey` | `includes/auth.php` | definition only; callers use `isRootUser` / `OXYFIT_PLATFORM_ROLE` |
| `oxyfitDeploymentCountTree` | `includes/deployment.php` | definition only |
| `oxyfitDeploymentAllowedArchiveExts` | `includes/deployment.php` | definition only; the forbidden-extension list is the one enforced |
| `oxyfitDeploymentWorkflowSteps` | `includes/deployment.php` | definition only |
| `providerCredentialReady` | `includes/services/payments.php` | definition only; the same check is inlined in `providerReady` |
| `oxyfitOutputPdfDownload` | `includes/services/pdf.php` | definition only; routes set PDF headers themselves |
| `oxyfitPtClientInvoiceDto` | `includes/services/pt_finance.php` | definition only (returned its input) |
| `oxyfitTodayFor` | `includes/timezone.php` | definition only; callers use `oxyfitLocalDate` |

`oxyfitDeploymentPruneObsoleteFiles` is also never called, but its comment states it is kept on purpose for explicit maintenance, so it stays.

### DC-02 — Unused JavaScript functions
- **Status:** FIXED AND VERIFIED

| Function | File | Note |
|---|---|---|
| `closeAllOxyRowActions` | `app.js` | never called |
| `getBranchLabel` | `app.js` | never called |
| `openAddInstitutionModal` | `app.js` | never called; institutions are created from the platform console |
| `closeStaffProfileModal` | `app.js` | never called; the modal closes through `closeSpecificModal` |
| `createCustomRbacRole`, `archiveCustomRbacRole`, `saveRbacPolicy` | `app.js` | retired stubs showing "custom roles retired" messages; never called (custom roles are managed in Enterprise → Custom roles) |
| `viewClosedSupportTicketModal` | `app.js` | alias of `viewSupportTicketModal`; never called |
| `platformMoney`, `renderPlatformError` | `app.js` | unused wrappers |
| `popModalStack`, `formatDateTime` | `app.js` | exported only; Escape uses `closeTopmostModal`, dates use `formatDate` |
| `htmlToTextSafe`, `isLoginVisible`, `refreshPreservingFilters` | `assets/enterprise.js` | never called |

The first removal attempt was reviewed as a dry run before it was applied. `closeStaffProfileModal` is a one-line arrow function, and the script's brace matcher would also have removed the next function, `getStaffSalaryRows`, which is in use. It was removed by hand instead, and `getStaffSalaryRows` and its caller were confirmed intact.

### DC-03 — A browser-only activity entry shown as if it were a server record
- **Status:** FIXED AND VERIFIED
- **Problem:** marking attendance pushed a client-only row into `appState.activityLogs` through a local `logActivity()` function. It appeared in the activity list next to persisted `activity_logs` rows, but was lost on reload.
- **Evidence:** the server already records every check-in (`oxyfitAttendanceLogAccess`). The client function had exactly one caller.
- **Fix:** both the call and the function were removed. The attendance view itself is unchanged.

## 3. Success shown without server confirmation

### DC-04 — Actions that reported success when the request failed
- **Status:** FIXED AND VERIFIED
- **Problem:** six actions showed a success toast or updated the UI without checking `res.ok`. Some also displayed the server's error text inside a success-looking toast.

| Action | Before | After |
|---|---|---|
| Switch institution context (ROOT) | state switched and "Switched institution context" shown even when the API refused | state changes only after a successful response; otherwise an error toast |
| Mark all logs as read | logs flipped to read and success shown even when the API failed | logs change only after success; otherwise an error toast |
| Run scheduled workflows | data reloaded and the server message shown regardless | error toast on failure |
| Log retention policy | `data.message || data.error || 'updated'` | error toast on failure; success text only on success |
| Receipt email | same pattern ("processed") | error toast on failure; "Receipt email sent" on success |
| Partial-payment decision | `… || 'Done.'` | error toast on failure; list reloads only on success |

- **File:** `app.js`

### DC-05 — Email success rate showed 100% with no email sent
- **Status:** FIXED AND VERIFIED
- **Problem:** the email log "Success Rate" started at a hard-coded `100%` in `index.php` and stayed at 100% when the total was 0.
- **Fix:** the rate shows `—` until at least one email exists. The initial markup shows `—` as well.

### DC-06 — Forms invented an "HQ" branch
- **Status:** FIXED AND VERIFIED
- **Problem:** 22 enterprise forms passed `activeBranchFilter() || 'HQ'` as the selected branch. When the user was on "All branches" and the tenant had no branch coded `HQ`, `branchOptions()` added an extra `HQ` option, selected it, and submitted `branchId = 'HQ'` for a branch that does not exist. An empty branch list also produced a fabricated `HQ` option.
- **Fix:**
  - `defaultFormBranch()` uses the active branch, otherwise the tenant's first real branch.
  - An empty list shows "No branches available" with an empty value, which the server rejects with a clear error.
  - Two tables that displayed `HQ` for a missing branch now show `—`.
- **Kept:** `oxyfitDefaultBranchId()` in `app.js` still ends with `'HQ'`. It mirrors the server's documented fallback in `includes/services/identifiers.php` and is used only when a tenant has no branch rows at all.
- **Files:** `assets/enterprise.js`, `assets/enterprise-modules.js`

## 4. Identified and kept (evidence, reason)

### DC-07 — Routes with no in-repository client
- **Status:** IDENTIFIED — NOT FIXED
- **Evidence:**
  - `POST /auth/step-up` has no caller; clients confirm with a password inside each request.
  - About 16 routes appear only in `docs/SECURITY_API_INVENTORY.md`:
    - `/admin/jobs*`, `/admin/rbac-policy`, `/admin/security/unlock-user`
    - `/custom-applications*`, `/email-templates`, `/enterprise/audit/export|retention`, `/enterprise/crm/duplicates`
    - `/memberships/me`, `/public/applications/submit`, `/public/enquiry`
    - `/users/delete`, `/whatsapp/bulk`
- **Why kept:** these are authenticated, permission-checked API endpoints that mobile apps, integrations or the public site may call. An in-repository search cannot see external clients, and removing them could break a customer integration. Recommendation: confirm with the owner, then deprecate with a logged warning for one release before removal.

### DC-08 — Modals with no opener
- **Status:** IDENTIFIED — NOT FIXED
- **Evidence:** `openActivityLogsModal` and `openSendEmailModal` are never called, but their modal markup and submit handlers exist and are wired at start-up.
- **Why kept:** whether to expose them (for example "Send email" on a member profile) or retire them is a product decision. They are not reachable, so they are not dead buttons.

### DC-09 — Lists loaded whole and filtered in the browser
- **Status:** IDENTIFIED — NOT FIXED
- **Evidence:**
  - the member directory and attendance roster filter `appState.students`, which `/api/db` loads without a limit;
  - enquiries take the first 200 from `/api/enquiries` and search only on the client;
  - expenses come from a bootstrap capped at 1,000 rows;
  - staff lists use `appState.users`.
- **Existing alternatives:** paged server endpoints already exist for members (`GET /api/students`), staff, enterprise CRM leads and receipts (the receipts table already uses server paging).
- **Why not fixed in this pass:** moving each screen to server paging changes how the screens load, sort, select and bulk-act. Each needs its own browser regression. The safe order is: directory, then enquiries, then attendance, then expenses.

### DC-10 — Legacy dashboard fallback uses capped client arrays
- **Status:** IDENTIFIED — NOT FIXED
- **Evidence:** when `/api/dashboard/home` fails, the legacy KPI grid (`renderDashboard`) sums `appState.financials` (the latest 100) and `appState.expenses` (capped at 1,000). It can show smaller totals than the truth.
- **Mitigation:** the role home (server aggregates) is the normal path, and the fallback appears only when that request fails. Recommendation: show an error state instead of client totals.

### DC-11 — Duplicate CSS selectors and parallel helpers
- **Status:** IDENTIFIED — NOT FIXED
- **Evidence:**
  - about 34 selectors are defined in more than one of `styles.css`, `app-shell.css` and `enterprise.css` (for example `#desktop-sidebar` five times, `.oxy-card` three times);
  - two toast paths exist (`showToast` and enterprise `notify`, which calls it);
  - two modal systems exist (the core modal stack and enterprise `openModal`);
  - module-local `esc()` copies exist inside isolated scripts.
- **Why not fixed:** the later rule wins by design (load order), and each module's local helper keeps the files independent. Merging them is a large visual-regression risk for no user-visible gain. The glass layer is loaded last and overrides only what it owns.

### DC-12 — Dependencies
- **Status:** NOT APPLICABLE (none unused)
- **Evidence:** every dependency in `tools/frontend/package.json` (Tailwind and plugins, `html2canvas`, `html2pdf.js`, `jsqr`) and in `whatsapp-bridge/package.json` (`@whiskeysockets/baileys`, `pino`, `qrcode`) is imported. There is no root `package.json`. No PHP Composer dependencies.

## 5. Audit findings that were false positives

| Finding | Why it is not a defect |
|---|---|
| "BMI trainer list omits custom trainer roles" | `normalizeRoleKey()` maps every `custom_*` role to `staff`, so custom trainers and fitness coaches are included |
| "`oxyfitSearchMembers` … are unused" | called dynamically through `'oxyfitSearch' . ucfirst($type)` in `global_search.php` |
| `form.php`, `verify.php`, `schema.sql`, `seed.php` | reachable public pages, or required by install and migrate (`schema.sql` and `seed.php` are HTTP-denied) |
| `assets/oxyfit-glass.css` "referenced but untracked" | new in this pass and committed with it |

## 6. Files changed in this pass

- **Removed code:**
  - `includes/auth.php`, `includes/deployment.php`, `includes/timezone.php`
  - `includes/services/payments.php`, `includes/services/pdf.php`, `includes/services/pt_finance.php`
  - `app.js`, `assets/enterprise.js`
- **Behaviour fixes:** `app.js`, `index.php`, `assets/enterprise.js`, `assets/enterprise-modules.js`, `assets/app-shell.js`, `assets/app-shell.css`
- **Database:**
  - `includes/migrations.php`: index list, ensure and verify helpers, and the guarded email-identity update;
  - `includes/provisioning.php`: guarded reserved-account normalisation;
  - `includes/services/db_integrity.php` (new), `tools/db/integrity_report.php` (new).
- **Design:** `assets/oxyfit-tokens.css`, `assets/oxyfit-glass.css` (new), `styles.css`, `assets/app-shell.css`, `index.php`, `config/app.php`
- **Tests:** `tests/test_db_integrity.php` (new), `tests/glass_visual_qa.mjs` (new)

## 7. Core 2.4.0–2.4.1 pass

No files were deleted in the 2.4.0 pass. In 2.4.1, `assets/oxyfit-dark.css` and `tools/frontend/dark-theme.mjs` were deleted when the light-only requirement removed theme switching. Every removal below replaces behaviour that the requirements made obsolete, and each one was checked with repository-wide searches.

### DC-13 — Platform ROOT password step in the setup wizard
- **Status:** FIXED AND VERIFIED
- **Problem:** the wizard collected, validated and echoed a platform ROOT password. The installation brief forbids that step.
- **Root cause:** ROOT provisioning and tenant installation were a single step.
- **Affected files:** `setup.php`
- **Fix:**
  - Removed the `root_email`, `root_password` and `root_password_confirm` inputs and their server-side validation.
  - Removed the platform administrator password input from the clean-reset form (`reset_root_pass`); the optional ROOT email stays.
  - Removed the "you chose both passwords" wording from the completion page.
  - ROOT provisioning is described in `docs/INSTALLATION_AND_AUTHENTICATION_REPORT.md`, AUTH-01.
- **DB impact:** none.
- **Test:** `tests/test_setup_wizard_e2e.php` asserts the field is absent (33/0). `rg "root_password|reset_root_pass" setup.php` finds nothing.
- **Actual result:** passed.
- **Remaining limitation:** none.

### DC-14 — Width-based sidebar expansion
- **Status:** FIXED AND VERIFIED
- **Problem:** at 1280px and wider, the sidebar opened fully by default. The brief requires a compact rail that expands on hover or focus.
- **Root cause:** `assets/app-shell.js` chose the default from a `(min-width: 1280px)` media query and listened for width changes.
- **Affected files:** `assets/app-shell.js`
- **Fix:** removed `wideQuery` and its listener. The rail is the default at every width, and pinning is a per-user choice.
- **DB impact:** none.
- **Test:** `tests/browser_smoke.mjs`, `tests/test_navigation_ui.mjs`, `tests/ecosystem_visual_qa.mjs` and `tests/glass_visual_qa.mjs` expect a 64px rail on desktop.
- **Actual result:** passed (see `docs/END_TO_END_TEST_REPORT.md`).
- **Remaining limitation:** none.

### DC-15 — Vendor libraries loaded on every page
- **Status:** FIXED AND VERIFIED
- **Problem:** `jsQR`, `html2canvas` and `html2pdf` (4.4 MB uncompressed) were parsed on every page load, although only the QR scanner, screenshots and PDF export use them.
- **Root cause:** plain `<script>` tags in `index.php`.
- **Affected files:** `index.php`, `app.js`
- **Fix:** moved the tags into an inert `<template>`. `loadVendorScript()` injects a library with its original SRI hash the first time a feature needs it. Nothing was deleted.
- **DB impact:** none.
- **Test:** `tests/test_core_platform.php` checks that each library still matches its manifest and its SRI hash in `index.php`. The page-load benchmark confirms the libraries are no longer fetched on sign-in (`docs/PERFORMANCE_REPORT.md`, PERF-02).
- **Actual result:** passed.
- **Remaining limitation:** none.

### DC-16 — Identified and kept
- **Status:** IDENTIFIED — NOT FIXED
- The findings in sections 4 and 5 (DC-07 to DC-12) are unchanged. They remain owner decisions or have been confirmed as false positives.
- The Core interface is light-only; `tests/test_dark_theme.php` confirms no dark stylesheet, theme switcher, theme cookie handling or OS-preference switching is shipped.
