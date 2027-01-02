# UI/UX Rebuild Report

**Date:** 2027-01-02
**Release:** Core 2.4.1
**Scope:** the application shell (sidebar and header), the light-only appearance, and the checks at the eight required viewports.
**Builds on:** the glass design system shipped in 2.3.0 (`docs/GLASSMORPHISM_DESIGN_SYSTEM.md`).
**Brand kit (unchanged):**
- colours: Brand Red `#DA092D`, Midnight `#0F172B`, Light `#F8FAFC`;
- Plus Jakarta Sans and Material Symbols;
- corner radius at most 10px.

No branding asset was modified.

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## Summary

| ID | Item | Status |
|---|---|---|
| UI-01 | Sidebar: compact rail that expands on hover or focus | FIXED AND VERIFIED |
| UI-02 | Header: search on the left, branch and actions on the right, no page title or breadcrumbs | FIXED AND VERIFIED (already in place; re-verified) |
| UI-03 | Light-only appearance with no theme switcher | FIXED AND VERIFIED |
| UI-04 | Light rendering cannot be overridden by cookie or OS preference | FIXED AND VERIFIED |
| UI-05 | Eight viewports | FIXED AND VERIFIED (Chromium) |
| UI-06 | Firefox and Safari rendering | Firefox: FIXED AND VERIFIED. Safari: IDENTIFIED — NOT FIXED (not automated here) |
| UI-07 | Printable ID card and email previews remain light | NOT APPLICABLE (interface is light-only) |

## UI-01 — Sidebar: compact rail that expands on hover or focus
- **Status:** FIXED AND VERIFIED
- **Problem:** at 1280px and wider, the sidebar opened fully by default and took 256px from the workspace. The brief asks for a fixed compact sidebar that expands on hover or focus.
- **Root cause:** `assets/app-shell.js` chose the default state from a `(min-width: 1280px)` media query.
- **Affected files:** `assets/app-shell.js`, `tests/browser_smoke.mjs`, `tests/test_navigation_ui.mjs`, `tests/ecosystem_visual_qa.mjs`
- **Fix:**
  - The 64px icon rail is the default at every desktop and tablet width.
  - It expands over the content without moving it:
    - on mouse hover, only for devices with a fine pointer (`(hover: hover) and (pointer: fine)`);
    - when keyboard focus enters it;
    - when the menu button is pressed, which pins it open.
  - The pinned state is remembered per user.
  - On phones the sidebar is the existing off-canvas drawer, opened by the menu button, so nothing depends on hover.
  - The sidebar and the main workspace scroll independently.
- **DB impact:** none.
- **Test:**
  - `tests/browser_smoke.mjs` checks the rail is 64px with `data-rail="1"`.
  - `tests/test_navigation_ui.mjs` checks the desktop rail is 56–72px.
  - `tests/ecosystem_visual_qa.mjs` checks a 64px rail and that the flyout popover opens beside it.
- **Actual result:** passed (see `docs/END_TO_END_TEST_REPORT.md`).
- **Remaining limitation:** none.

## UI-02 — Header layout
- **Status:** FIXED AND VERIFIED (no change needed)
- **Problem:** the brief asks for a header with no page title and no breadcrumbs, search on the left, and the branch selector and actions on the right.
- **Root cause:** not a defect. The 2.2.0 shell already met this.
- **Affected files:** none
- **Fix:** none.
- **DB impact:** none.
- **Test:** `tests/test_navigation_ui.mjs` and `tests/glass_visual_qa.mjs` check the header at every viewport.
- **Actual result:** passed.
- **Remaining limitation:** none.

## UI-03 — Light-only appearance
- **Status:** FIXED AND VERIFIED
- **Problem:** keep the default appearance light only and remove theme switching.
- **Root cause:** the 2.4.0 work added Light/Dark/System switching, a stored appearance cookie, generated dark stylesheet and header/profile theme controls.
- **Affected files:**
  - `index.php`, `assets/app-shell.js`, `assets/app-shell.css`;
  - removed `assets/oxyfit-dark.css`;
  - removed `tools/frontend/dark-theme.mjs`, and updated `tools/frontend/package.json`;
  - `config/app.php`.
- **Fix:**
  - `index.php` always renders `<html class="light" lang="en" data-theme="light">` and never reads an appearance cookie.
  - The dark stylesheet link, desktop and mobile theme toggles and profile Appearance controls are removed.
  - The client theme cookie/toggle logic and `.oxy-theme-choice*` styles are removed.
  - The generated dark stylesheet and generator are removed and no longer part of the build.
  - Brand dark logo assets and the `--oxy-brand-dark` ink token are untouched brand assets.
- **DB impact:** none.
- **Test:**
  - `tests/test_dark_theme.php` checks the stylesheet, generator, controls, cookie handling and OS-preference rules are absent, and that the server renders light for stored and hostile cookies.
  - `tests/browser_smoke.mjs` checks the light dashboard has no theme controls or dark stylesheet and that a `oxyfit_theme=dark` cookie cannot change it after reload.
  - `tests/glass_visual_qa.mjs` checks the light-only glass interface at all eight viewports.
- **Actual result:** passed (see `docs/END_TO_END_TEST_REPORT.md`).
- **Remaining limitation:** none.

## UI-04 — Light rendering cannot be overridden
- **Status:** FIXED AND VERIFIED
- **Problem:** cookies or device dark-mode preferences must not change the light interface.
- **Root cause:** not a defect; this is a regression check.
- **Affected files:** none
- **Fix:** no theme cookie is read, no dark stylesheet or `prefers-color-scheme` rule exists, and the server attribute is fixed to `light`.
- **DB impact:** none.
- **Test:**
  - `tests/test_dark_theme.php` sends stored Light/Dark/System and hostile cookies and confirms the page stays light.
  - `tests/glass_visual_qa.mjs` runs its light pass for 5 roles at 8 viewports.
  - `tests/css_parity.mjs` (a before-and-after snapshot tool) was not used: a comparison with 2.3.0 would mostly report the intended sidebar change.
- **Actual result:** passed.
- **Remaining limitation:** none.

## UI-05 — Viewports
- **Status:** FIXED AND VERIFIED in Chromium
- **Viewports:** 1920×1080, 1600×900, 1440×900, 1366×768, 1024×768, 768×1024, 390×844 and 360×800.
- **Test:**
  - `tests/glass_visual_qa.mjs` covers all eight viewports for the administrator, front desk, trainer, accounts/finance and member.
  - `tests/test_navigation_ui.mjs` and `tests/ecosystem_visual_qa.mjs` cover navigation and layout.
- **Actual result:** see `docs/END_TO_END_TEST_REPORT.md`.
- **Remaining limitation:** see UI-06.

## UI-06 — Firefox and Safari
- **Status:** Firefox: FIXED AND VERIFIED (smoke level). Safari: IDENTIFIED — NOT FIXED.
- **Problem:** the detailed visual checks across the eight viewports drive Chromium only.
- **Root cause:** Safari automation (`safaridriver`) is not enabled on this machine.
- **Fix:** none.
- **DB impact:** none.
- **Test:** `tests/cross_browser_smoke.mjs` in Firefox 162 covers sign-in, the role home, analytics, server-paged payments, the member profile, the CRM board, four phone and tablet sizes with no horizontal overflow, and no JavaScript errors.
- **Actual result:** Firefox 14/0.
- **Remaining limitation:**
  - Safari needs a manual review before release.

## UI-07 — Printable ID card and email previews
- **Status:** NOT APPLICABLE (interface is light-only)
- **Problem:** these previews show exactly what will be printed or emailed and must remain light.
- **Root cause:** the whole interface is light-only, so no special handling is required.
- **Fix:** none.
- **DB impact:** none.
- **Test:** reviewed screenshots.
- **Actual result:** the previews remain light.
- **Remaining limitation:** none.
