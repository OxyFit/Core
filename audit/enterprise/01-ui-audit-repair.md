# Deliverable 1 — UI Audit & Repair Report

## Scope

Reviewed the authenticated SPA shell (`index.php`, `app.js`, `styles.css`) and the new Enterprise Workspace layer (`assets/enterprise.js`, `assets/enterprise.css`) across Administrator, Global Manager, Branch Manager, Staff, Front Desk, Member and custom-role surfaces, including modals, mobile navigation and the login screen.

## Repairs implemented

### 1. Left-aligned titles everywhere

- Added reusable title-alignment rules in `assets/enterprise.css` for:
  - `#app-main-scroll h1/h2/h3`, `.page-title`, `.section-title`
  - `.modal-box h1/h2/h3`, `.modal-title`, `[role="dialog"] h1/h2/h3`
  - enterprise headings `.oxy-page-title`, `.oxy-section-title`
- Centered wrapper headings under `#app-main-scroll .text-center > h1/h2/h3` are explicitly left-aligned so no role screen inherits centered page titles.
- Section/modal headers and action rows use left alignment with a right-aligned, wrapping footer action row (`.modal-actions`, `.modal-footer`).

### 2. Modal clipping, overflow and double scrollbars

- `.modal-backdrop-container` uses `z-index: 90`, `overflow-y: auto`, `overscroll-behavior: contain` and safe padding; modal boxes stay above sidebar/mobile header (`z-index: 50–60`) and below toasts.
- `.modal-box` is a bounded flex column (`max-height: calc(100dvh - 2rem)`) with a non-shrinking header and a single scrollable body/form region (`min-height: 0; overflow-y: auto`). This removes clipped footers and nested double scrollbars on small screens.
- Mobile modals use `max-height: calc(100dvh - 1rem)` and bottom-aligned presentation; radii remain ≤10px except intentional circles.
- Removed accidental nested vertical scroll on `#app-main-scroll .tab-content > .overflow-y-auto`.

### 3. Mobile navigation and header

- Mobile sidebar/backdrop layering normalised (`#desktop-sidebar` `z-index: 60`; backdrop `z-index: 55`), maximum width 85vw.
- Main scroll area reserves bottom padding (`5.25rem`) for the fixed mobile navigation bar.
- Enterprise navigation link is injected into the correct sidebar group:
  - `#administrative-sidebar-section` for root/Administrator
  - `#operational-sidebar-nav` for operational roles
  - `#member-sidebar-nav` for Member (labelled “My Training & Billing”)
- After injection, `applyRolePermissions()` and `refreshMobileMoreSheet()` are invoked so hidden/authorised states are consistent on desktop and mobile.

### 4. Brand and design-system consistency

- Preserved OxyFit brand tokens (`#DA092D` primary, `#0F172B` ink), Plus Jakarta Sans, Material Symbols and the existing max-10px radius rules in `styles.css`.
- Enterprise surfaces use reusable classes/tokens (`.oxy-*`) rather than inline overrides.
- Page titles, empty states, permission-denied states, loading skeletons and consistent toast/error patterns are shared across enterprise sections.

### 5. Login screen — professional system info and live time

- Added a left-aligned `#login-system-info` section on the login card with:
  - **Public IP** (public-only lookup via `/api/public/system-info`; graceful “Unavailable” fallback; non-blocking).
  - **Server Time (UTC)** from the authoritative server timestamp.
  - A live bottom-right clock enhanced by `enterprise.js` that auto-detects the browser timezone, shows abbreviation/UTC offset and reacts to timezone changes; server timestamps remain authoritative for audit records.
- Added geo-consent notice and location-required messaging for geofenced salespersons without exposing server internals.
- Preserved `space-y-6` login layout spacing and accessibility labels/live regions.

### 6. ROOT identity and customer-facing text

- Internal platform identity displays as `ROOT`; it is not renamed/merged with tenant Administrator and remains non-assignable.
- Public/customer-facing documents and pages do not display ROOT/OWNER internal labels.

## Verification

- Static: `node --check assets/enterprise.js` and `node --check app.js` pass.
- Headless Chrome (isolated SQLite): login DOM contains `#login-system-info`, “Public IP” (graceful `Unavailable` when no public egress lookup), and a rendered UTC server time.
- Headless Chrome Admin login: Enterprise Workspace link present and opens the role dashboard with 23 section buttons, live API data and **0 console/runtime error events**.
- Existing responsive/radius/no-overflow evidence from `audit/delivery-2.1.0.md` remains applicable; new enterprise CSS keeps the max-10px radius and does not introduce horizontal overflow.

## Residual notes

- Title alignment uses a small set of guarded `!important` rules for legacy generated markup; new screens should use `.oxy-page-title` / `.oxy-section-title` directly.
- Visual review on real iOS/Android devices is recommended as part of production UAT.
