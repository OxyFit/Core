# UI/UX Rebuild Report

**Date:** 2027-01-02
**Release:** Core 2.4.0
**Scope:** the application shell (sidebar and header), Light, Dark and System appearance, and the checks at the eight required viewports.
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
| UI-03 | Dark mode, and a System mode that follows the device | FIXED AND VERIFIED |
| UI-04 | Light mode unchanged | FIXED AND VERIFIED |
| UI-05 | Eight viewports, both themes | FIXED AND VERIFIED (Chromium) |
| UI-06 | Firefox and Safari rendering | Firefox: FIXED AND VERIFIED. Safari: IDENTIFIED — NOT FIXED (not automated here) |
| UI-07 | Printable ID card and email previews stay light in dark mode | NOT APPLICABLE (intentional) |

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
- **Affected files:** `index.php` (the theme toggle was added to the actions group only)
- **Fix:** none beyond the new theme toggle.
- **DB impact:** none.
- **Test:** `tests/test_navigation_ui.mjs` and `tests/glass_visual_qa.mjs` check the header at every viewport.
- **Actual result:** passed.
- **Remaining limitation:** none.

## UI-03 — Dark mode and System mode
- **Status:** FIXED AND VERIFIED
- **Problem:** the application had only a light theme. The brief requires light and dark modes with fallbacks.
- **Root cause:** every colour came from light-only stylesheets, the compiled Tailwind utilities and the glass layer. No dark variant existed.
- **Affected files:**
  - `index.php`, `assets/app-shell.js`, `assets/app-shell.css`;
  - new `assets/oxyfit-dark.css`;
  - new `tools/frontend/dark-theme.mjs`, and `tools/frontend/package.json`;
  - `config/app.php`.
- **Fix:**
  - **Choosing a theme:**
    - Users choose Light, Dark or System from a sun/moon toggle in the header (desktop and mobile) or from the profile menu.
    - The choice is stored in the `oxyfit_theme` cookie (`SameSite=Lax`, `Secure` on HTTPS, one year).
    - `index.php` renders it on `<html data-theme>`, so the first paint is already correct. No inline script was added, and the Content Security Policy is unchanged.
    - Unknown cookie values fall back to Light and are never reflected into the page.
  - **Generating the dark styles:**
    - `tools/frontend/dark-theme.mjs` reads the existing stylesheets in load order and writes a dark variant of every rule that sets a light surface, dark text or a light border.
    - Neutral light surfaces become layered Midnight surfaces.
    - Dark body text becomes light text.
    - Light status tints become dark tints of the same hue.
    - Brand red, saturated buttons and badges keep their colours.
    - Each rule is emitted twice: for `data-theme="dark"`, and for `data-theme="system"` inside `@media (prefers-color-scheme: dark)`.
    - The generator runs as part of `npm run build:css`.
  - **Glass and fallbacks:** in dark mode the glass tokens switch to translucent Midnight. The existing fallbacks (no `backdrop-filter`, `prefers-reduced-transparency`, forced colours, reduced motion) still apply, because they are plain rules that the dark layer also covers.
- **DB impact:** none.
- **Test:**
  - `tests/test_dark_theme.php` (8/0) checks:
    - the stylesheet loads after the glass layer;
    - every selector is scoped to `html[data-theme]`;
    - System mode has its own rules;
    - the generated file matches the current sources;
    - the server renders the cookie value and ignores hostile values;
    - the controls are in the template.
  - `tests/browser_smoke.mjs` checks the toggle, dark rendering after a reload with no light flash, and System/Light from the profile menu.
  - `tests/glass_visual_qa.mjs` checks dark mode at all eight viewports: dark surfaces, no horizontal overflow, KPI text contrast of at least 4.5:1, and solid tables and inputs. It also checks that System follows an emulated dark preference.
- **Actual result:** passed. Screenshots were reviewed for the dashboard, enquiries, users, the profile menu, the login page, the member home and a 390px phone.
- **Remaining limitation:**
  - The dark stylesheet is about 141 KB (about 11 KB gzipped) and loads for every user.
  - The file is generated, so colour changes belong in the source stylesheets, followed by a rebuild.

## UI-04 — Light mode unchanged
- **Status:** FIXED AND VERIFIED
- **Problem:** adding a dark theme must not change the light theme.
- **Root cause:** not a defect; this is a regression check.
- **Affected files:** none
- **Fix:** every dark rule requires `html[data-theme="dark"]`, or `system` combined with a dark device preference.
- **DB impact:** none.
- **Test:**
  - `tests/test_dark_theme.php` confirms that every selector in `assets/oxyfit-dark.css` is scoped to `html[data-theme]`.
  - `tests/glass_visual_qa.mjs` runs its light pass for 5 roles at 8 viewports.
  - `tests/css_parity.mjs` (a before-and-after snapshot tool) was not used: a comparison with 2.3.0 would mostly report the intended sidebar change.
- **Actual result:** passed.
- **Remaining limitation:** none.

## UI-05 — Viewports
- **Status:** FIXED AND VERIFIED in Chromium
- **Viewports:** 1920×1080, 1600×900, 1440×900, 1366×768, 1024×768, 768×1024, 390×844 and 360×800.
- **Test:**
  - `tests/glass_visual_qa.mjs` covers all eight viewports for the administrator, front desk, trainer, member and ROOT, in both themes.
  - `tests/test_navigation_ui.mjs` and `tests/ecosystem_visual_qa.mjs` cover navigation and layout.
- **Actual result:** see `docs/END_TO_END_TEST_REPORT.md`.
- **Remaining limitation:** see UI-06.

## UI-06 — Firefox and Safari
- **Status:** Firefox: FIXED AND VERIFIED (smoke level). Safari: IDENTIFIED — NOT FIXED.
- **Problem:** the detailed visual checks, including the dark theme and the eight viewports, drive Chromium only.
- **Root cause:** Safari automation (`safaridriver`) is not enabled on this machine.
- **Fix:** none.
- **DB impact:** none.
- **Test:** `tests/cross_browser_smoke.mjs` in Firefox 162 covers sign-in, the role home, analytics, server-paged payments, the member profile, the CRM board, four phone and tablet sizes with no horizontal overflow, and no JavaScript errors.
- **Actual result:** Firefox 14/0.
- **Remaining limitation:**
  - The dark theme has not been checked in Firefox.
  - Safari needs a manual review before release.

## UI-07 — Printable ID card and email previews
- **Status:** NOT APPLICABLE (intentional)
- **Problem:** in dark mode, the ID card and branded email previews keep light colours.
- **Root cause:** these previews show exactly what will be printed or emailed. They use inline colours and are deliberately left out of the dark layer.
- **Fix:** none.
- **DB impact:** none.
- **Test:** reviewed screenshots.
- **Actual result:** the previews stay light inside the dark shell.
- **Remaining limitation:** none.
