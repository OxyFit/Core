# Deliverable 16 — Manual / Runtime Testing Results

**Date:** 2026-12-30  
**Environment:** Local macOS, PHP built-in server serving the workspace against a freshly migrated throwaway SQLite database and temporary JSON DB path; isolated Chrome headless profile. No production data touched.

## 1. HTTP smoke probes

| Probe | Expected | Observed |
|---|---|---|
| `GET /` (Host: localhost) | 200 SPA shell with enterprise assets | **200**, 19,089 bytes; `<title>` present; `assets/enterprise.css` and `assets/enterprise.js` referenced with build query |
| `GET /api/public/system-info` | 200 JSON with UTC timestamp, version, graceful IP | **200** `{success:true, publicIp:null, ipAvailable:false, serverTimestampUtc:"2026-12-30T08:45:20Z", serverTimestampUnix:..., serverTimezone:"UTC", serverUtcOffset:"+00:00", version:"2.1.0"}` |
| `GET /api/health` unauthenticated | 401 JSON | **401** `Unauthorized. Session expired or invalid token.` |
| `GET /api/enterprise/crm/leads` unauthenticated | 401 JSON (no data leak) | **401** same structured denial |

Malformed JSON/unknown route handling and host/private-path blocking were covered by prior hardening suites (128/0) and VAPT report; not re-run on production.

## 2. Login page DOM (Chrome headless)

Loaded `/` with `--dump-dom` and virtual time budget:
- `#login-system-info` rendered with `aria-label="Connection and system information"`.
- Public IP block displayed graceful `Unavailable` fallback with title indicating lookup unavailable.
- Server time block rendered live server UTC (`08:46:04 UTC`).
- Public IP remains public-only and non-blocking.

## 3. Authenticated Enterprise Workspace (Chrome headless + CDP)

Using a temporary isolated database with a test Administrator account (password changed only in the throwaway DB):
1. Navigated to `/`, login form token present.
2. Submitted credentials; `appState.userRole` became `admin`, `appState.activeTab` `admin-dashboard`.
3. `#nav-enterprise-link` present in sidebar; clicked it.
4. Workspace switched to `enterprise`; enterprise nav rendered 23 sections:
   `dashboard, crm-leads, crm-handovers, crm-followups, crm-teams, crm-automation, crm-reports, crm-setup, pt-sessions, pt-disputes, pt-settings, pt-finance, pt-invoices, pt-packages, pt-rates, pt-settlements, payroll, payroll-profiles, payroll-payslips, invoices, geo, custom-roles, audit`.
5. `GET /api/enterprise/dashboard` returned **200**; content rendered “Role Dashboard — Administrator” with generated timestamp and live overview metrics (members/staff/branches/active counts) from DB.
6. Console/runtime error events captured during load/login/workspace: **0**.

## 4. Backend role/permission verification

Automated suites served as the primary role matrix verification (see deliverable 15). Additional static review confirmed frontend `normalizeEntPath` prepends `/api` for subfolder-compatible API paths, `getApiUrl` uses detected base path, sidebar injection targets admin/ops/member nav containers, and `switchTab('enterprise')` calls `window.oxyfitLoadEnterpriseWorkspace()`.

## 5. Encoding / UI checks

- `node --check assets/enterprise.js` and `node --check app.js` pass.
- CSS token/radius selectors inspected: primary `#DA092D`, ink `#0F172B`, max 10px non-circular radius rule maintained; reusable title/modal/mobile fixes present in `assets/enterprise.css`.

## 6. Manual gaps / recommended UAT

- Full visual click-through of every enterprise section on desktop and mobile devices was not performed in a real browser GUI; dashboard/navigation/login runtime was smoke-tested headlessly.
- No live MySQL/MariaDB instance was available locally for upgrade rehearsal; use staging/production copy per deliverable 14.
- External provider flows (SMTP invoice email delivery, WhatsApp integration, payment gateway callbacks) require real credentials/config for end-to-end manual verification.
- Geolocation browser permission prompt was exercised at code/DOM level and via backend tests; real device GPS/HTTPS permission UAT is recommended on target mobile browsers.

## 7. Test data safety

All temporary SQLite/JSON files, Chrome profiles and test processes were removed/terminated after probes. No runtime configuration files in the workspace were modified by these tests.
