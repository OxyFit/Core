# Navigation, Global Search and Role Dashboards

This guide covers the application shell for every signed-in role: the grouped sidebar, the header, global record search and the role home dashboards. ROOT keeps its own platform dashboard and platform navigation; nothing in this document exposes ROOT-only data to tenants.

## 1. Files

| File | Purpose |
|---|---|
| `includes/services/global_search.php` | Server-side record search: permission, tenant, branch, ownership and feature checks, matching, ranking and paging |
| `includes/services/role_home.php` | Role home dashboard: profile selection, KPI catalogue, layouts, quick actions, lists, trend and branch table |
| `api/routes/workspace.php` | `GET /api/search` and `GET /api/dashboard/home` |
| `includes/enterprise_schema.php` | Additive scope indexes used by search and the dashboards |
| `assets/app-shell.js`, `assets/app-shell.css` | Expanded sidebar, no-title header (search left; branch selector, notification centre, help and profile right), search panel and role home rendering |
| `config/analytics.php`, `assets/oxyfit-analytics.js` | Exact-host GTM container routing, consent defaults and allowlisted client analytics |
| `tests/test_global_search.php` | Server-side security and correctness tests (85 assertions, all three database engines) |
| `tests/test_navigation_ui.mjs` | Headless Chrome checks for every demo role at desktop, tablet and phone sizes |
| `tests/test_branch_scope.php`, `tests/test_branch_ui.mjs` | Branch scope API enforcement and browser checks |
| `tests/test_gtm.php`, `tests/test_gtm_client.mjs` | GTM host isolation/markup and client consent/event/SPA checks |

`app.js` keeps its existing functions. `assets/app-shell.js` wraps a few of them (`applyRolePermissions`, `switchTab`, `renderDashboard`, `renderAdminDashboard`, `switchBranchContext`, `refreshMobileMoreSheet`, `updateSidebarNavHighlight`) to run its own step afterwards. If `app-shell.js` fails to load, `app.js` falls back to the previous client-side search and the legacy dashboard cards.

## 2. Sidebar

- From 768px wide the sidebar is permanently expanded (264px desktop, 240px tablet) and independently scrollable. There is no collapsed rail, flyout, collapse button or accordion. The legacy collapse keys `oxyfit_sidebar_groups` and `oxyfit_sidebar_collapsed` are deleted from local storage on load.
- Groups are fixed and always expanded with every authorised item visible.
- Groups, in order: Overview, *Members* & Membership (uses the organisation's member term, for example "Students & Membership"), Classes & Attendance, Personal Training, CRM & Sales, Finance & Billing, GST & Compliance, Communication, Forms & Engagement, Reports & Analytics, Staff & Workforce, Operations, Administration, Support, and Platform (ROOT only). Anything unmapped falls into More. Members see My Membership, Training & Progress, and Help & Preferences.
- Every group and every link shows an icon; links carry `title` and `aria-label` for tooltips and the collapsed rail.
- A group is shown only when it contains at least one visible link, so roles never see empty groups.
- The sidebar only arranges links that the existing permission code has already shown. It does not grant access: every screen and API keeps its own server-side check.
- The legacy "Data Export Center" and "System & Audit Logs" admin links are hidden when the consolidated "Data Export Centre" and "Logs & Activity" sections are available, because `enterprise-operations.js` already redirects them there.
- The enterprise "Dashboard" section is relabelled "Workspace Insights" so it is not confused with the role home.
- On phones the bottom navigation stays, and the "More" sheet lists the same groups with headings.

## 3. Header

- There is **no page title, dashboard title or breadcrumb trail** in the header; the `#oxy-page-title` element no longer exists. Content sections keep their own headings.
- **Search** on the left (section 4), fixed width: 340px desktop, 280px at 1024–1279px, 190px tablet, hidden for members. Shortcuts: `/` or Ctrl/Cmd+K focuses the search box, Esc closes it.
- **Branch selector** on the right: All Branches plus the branches in the caller's authorised scope (140px tablet, 176px at 1024–1279px, desktop auto/fixed control). The selection persists in the server session across refresh and sign-in. Changing branch reloads dashboards, tables, lists, reports and search with a busy state; an unauthorised selection is rejected (server 403) and rolled back, and a branch lost through a permission change is reset safely to All Branches. Hidden for ROOT and member portal roles.
- **Notification centre** (bell): lists the caller's own dashboard figures that need attention (warning or danger KPIs with a value above zero) and links to them. Users with `communications:view` also get a link to the message log; ROOT gets a link to Notifications & Alerts. There is no per-user inbox (Known Limitations 79). Hidden for members.
- **Help**: documentation (docs.oxyfit.org), contact support (opens the support section where the role has it) and the keyboard shortcuts.
- **Profile menu**: existing profile and logout, plus **Preferences** (clear recent pages, change password; navigation is always expanded).
- All header controls have fixed dimensions and do not clip or wrap at any supported viewport.

## 4. Global search

### 4.1 API

`GET /api/search?q=<text>&types=<csv>&limit=<1-25>&offset=<0-500>`

- Requires a signed-in session. Only GET is accepted (405 otherwise). Members are refused (403): the member portal has page search only.
- Rate limit: 120 searches per user per minute (429).
- `q` is trimmed, whitespace is collapsed, and it is cut to 80 characters. Fewer than 2 characters returns no groups.
- `types` can only narrow the search; unknown or unauthorised types are ignored.
- The response lists `available` types for the caller and `groups` of results: `{type, label, items[], more}`. Each item has `title`, `identifier`, `meta`, `branch`, `status` and an `open` target. A type that fails returns `error: true` for that group only, and the error is logged server-side.
- No password, token, secret or full phone number is returned. Phone numbers appear masked (`•••• 7123`).

### 4.2 Record types and who can search them

A type is searched only when its platform feature is available to the organisation and the caller passes the check below. "Admin" means a tenant administrator (or ROOT).

| Type | Permission check | Extra scoping |
|---|---|---|
| Members | admin, or `students` / `members` view | branch; roles with assigned visibility see only members they coach, train or signed up |
| Leads & Enquiries | `enquiries` view | branch; assigned visibility (and staff-scope roles) see only their own leads, team visibility also sees leads owned by members of their CRM teams |
| Staff | admin, or `users` view | branch |
| Branches | admin, or `branches` view | only branches assigned to the caller |
| Payments & Receipts | `financials` view | branch |
| GST Invoices | `customer_invoices` view | branch |
| Expenses | `expenses` view | branch |
| Refunds | `financials` view | branch |
| Personal Training | `pt` view | branch; staff-scope roles and assigned visibility see only their own assignments |
| Classes & Schedule | admin, or `schedules` view | branch |
| Support Tickets | admin, or `support` view | organisation-wide for admins and tenant-wide ticket managers, otherwise branch |
| Form Responses | form `view` permission | organisation; branch-limited users see only forms for their branches |
| Organisations | ROOT only | — |

Every query includes the caller's `institutionId` from the session (never from the request). ROOT searches across organisations but never sees the ROOT account itself. Branch scope uses the existing `buildScopeWhere`, which refuses branches outside the caller's assignment.

### 4.3 Matching and performance

- Partial matches on names, codes and email addresses (`LIKE` with escaped wildcards, so `%` and `_` in the query match literally).
- Exact identifier matches (member ID, invoice number, ticket ID) rank first, then titles starting with the query.
- Phone matching when the query has four or more digits, ignoring spaces, dashes, brackets and `+`.
- Queries are prepared statements with bound parameters.
- Each type returns at most `limit` rows plus one to detect "more". Additive indexes back the scoped lookups: `idx_students_scope`, `idx_students_code`, `idx_students_expiry`, `idx_users_scope`, `idx_financials_scope`, `idx_financials_invoice`, `idx_attendance_day`, `idx_enquiries_scope`.

### 4.4 Search panel

- Opens as a listbox with two areas: **Features & Navigation** (pages the caller can open, matching quick actions, and the six most recent pages when the box is empty) and record groups.
- Page matches appear instantly. Record search runs 160 ms after the last keystroke; earlier requests are aborted, and a sequence guard discards stale responses.
- Matches are highlighted, and each result shows an icon, type, identifier, branch, extra detail and a status chip.
- "Show more" opens a single type with 20 results per page (Next/Back).
- Shows a loading state, an empty state, an error state (typing again retries) and a separate message when the rate limit is reached.
- Keyboard: arrow keys move through results (`aria-activedescendant`), Enter opens, Esc closes.
- Opening a result uses the existing screens (member profile, lead detail, receipt, invoice, ticket, form submission and so on). The screen loads the record through its own API, which applies its own permission check again.
- Recent pages are stored per user in local storage (`oxyfit_recent_nav:<userId>`). Only page keys are stored, never record data.

## 5. Role home dashboards

### 5.1 API

`GET /api/dashboard/home?branch=<id|all>` returns `{success, home: {profile, user, terms, scope, kpis, actions, lists, trend, branches, generatedAt}}`.

- ROOT is refused (403: ROOT uses the platform dashboard). Members are refused (403: members use the member portal).
- A branch outside the caller's scope is refused (403).
- Rate limit: 60 requests per user per minute.

### 5.2 Profiles

The profile comes from the role. Custom roles built from a template use that template's profile; other custom roles get the **custom** profile, which shows every KPI the role's permissions allow. The role badge shows the custom role's label.

| Profile | KPIs (shown only when the role has the permission and the feature is available) |
|---|---|
| Administrator | active members, new members, expiring memberships, check-ins today, open leads, conversion, collections this month, dues, approvals, PT today, open tickets, active staff |
| Global Manager | active members, new members, collections, conversion, check-ins, open leads, expiring, approvals, tickets, staff |
| Branch Manager | active members, check-ins, new members, expiring, classes today, PT today, collections, dues, open leads, overdue follow-ups, tickets |
| Front Desk | check-ins, new members, expiring, classes today, dues, new leads, follow-ups today, collections today |
| Sales Manager | open leads, new leads, conversion, follow-ups today, overdue follow-ups, new members |
| Sales Executive | own open leads, follow-ups today, overdue follow-ups, conversion, new leads, assigned members |
| Trainer | PT today, pending confirmations, PT clients, classes today, assigned members, own attendance |
| Fitness Coach | assigned members, PT today, PT clients, classes today, own attendance |
| Accounts & Finance | collections this month, collections today, pending verification, outstanding invoices, expenses this month, pending refunds, dues |
| Staff | PT today, PT clients, classes today, check-ins, tickets, own attendance |

- Every value is a live aggregate query scoped to the caller's organisation, branch and ownership. There are no placeholder or demo numbers: an organisation with no records shows zeros.
- Each KPI has an icon, a value, an explanation and a link to the screen behind it. If the caller cannot open that screen, the card is shown without a link.
- Income figures need `oxyfitCanViewTotalIncome`.
- **Quick actions** (up to six) are returned only when the role can perform them. The browser maps each key to the existing dialog or screen.
- **Lists:** upcoming PT sessions, follow-ups due, renewals due, recent transactions and open tickets, each within the caller's scope.
- **Trend:** a 7-day series from server aggregates: collections for Accounts & Finance, new enquiries for sales roles, PT sessions for trainers and coaches, and check-ins (present or late) for the others. It is drawn as CSS bars with a screen-reader table.
- **Branch table:** members, check-ins and collections per branch, only for administrators and global managers with more than one branch in scope.
- The page keeps the legacy KPI grid in the page but hides it while the role home is loaded. If the role home fails to load, the legacy cards are shown again with an error notice and a Retry button.

## 6. Layout

- On tablet and desktop (`>=768px`) the shell is full height: the header and sidebar stay fixed, the sidebar and the main content scroll independently, and the document itself does not scroll.
- On phones (`<768px`) the header stays fixed, the content scrolls, and the bottom navigation and grouped More sheet replace the sidebar.
- Verified with no horizontal overflow, clipped labels or clipped header controls at 1920×1080, 1600×900, 1440×900, 1366×768, 1024×768, 768×1024, 390×844 and 360×800 (`tests/ecosystem_visual_qa.mjs`, `tests/test_navigation_ui.mjs`).

## 7. Tests

- `php tests/test_global_search.php` (set `OXYFIT_TEST_DB=mysql` and the `OXYFIT_TEST_MYSQL_*` variables to run on MySQL or MariaDB). It seeds the demo tenant, a second tenant and synthetic records, signs in all 12 demo accounts plus a custom role, and checks authentication, method, member refusal, tenant isolation, branch restriction (including a forged `branch` parameter), assigned and team lead ownership, hidden modules per role, phone, exact-ID and wildcard handling, SQL injection, limits, paging, masking, dashboard profiles, KPI shape, finance exclusion, ownership counts, custom-role KPIs and the presence of the scope indexes.
- `node tests/test_navigation_ui.mjs [--shots=dir] [role…]` checks, for every demo role: grouped sidebar with no toggles, icons and labels on every item, no empty groups, no ROOT-only items for tenants, member-only groups for members, no-title header with no breadcrumbs, fixed-width search, branch/profile layout, role badge, role home with server KPIs, KPI click-through, search panel, highlighting, keyboard navigation, empty state, Features & Navigation, click-through of every sidebar item (six roles), layout at three sizes, and console errors.
- `php tests/test_branch_scope.php` checks server-side branch scope for dashboards, search, database snapshots, CRM reports/exports, switch persistence across refresh and `X-Branch-Id`, unauthorised branch refusals for branch manager, front desk, member, ROOT and cross-institution callers, and safe reset after permission changes.
- `node tests/test_branch_ui.mjs` checks selector options, All Branches aggregation, loading state, KPI scoping, request header, search filtering, refresh persistence, reset, rollback on failure, invalid options, branch-manager restrictions, client-side permission-loss reset, and the hidden control for ROOT/members.
- `php tests/test_gtm.php` and `node tests/test_gtm_client.mjs` prove exact-host GTM isolation, single loader/noscript placement, consent defaults/banner/update, allowlisted and sanitised events, query/PII/token stripping, SPA page-view dedupe, and no GTM output on localhost, Docs or Legal.
- Browser tests prove the interface only. Server-side authorisation is proven by `test_global_search.php`, `test_branch_scope.php` and the existing RBAC suites.
