# Glassmorphism Design System (Core application)

**Date:** 2027-01-02
**Scope:** the authenticated Core application shell (`index.php`): sidebar, header, role home, cards, popovers and modals. The public website, Docs, Legal and Branding repositories are unchanged.
**Brand:** the official OxyFit kit is kept as is. Red `#DA092D` (accent only), ink `#0F172B`, surface `#F8FAFC`, Plus Jakarta Sans, the official logos and icons, and a maximum radius of 10px. No new identity, colour or logo was introduced.
**Reference:** the layered, translucent, softly elevated look of sterlingtechnolabs.com was used as inspiration only. Values measured on the reference (`blur(8px)`, white at about 0.78, a 10% ink border, long soft shadows) were adapted to OxyFit's tokens. Its larger radii were capped at OxyFit's 10px maximum.

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## 1. Principles

1. **Glass is for chrome and overview surfaces only:** the header, sidebar, KPI cards, quick actions, trend and list cards, popovers and search results.
2. **Dense business data stays solid.** Tables, forms, inputs, selects, text areas, money views and any card containing a table are solid white, so figures keep full contrast.
3. **Red is an accent:** the active navigation icon, the KPI hover hairline, focus rings and primary buttons. It is never used as a surface colour.
4. **Every translucent rule has a solid fallback.** This covers browsers without `backdrop-filter`, users with `prefers-reduced-transparency` and Windows forced-colours mode.
5. **Motion is small and optional:** a 1px lift and a hairline fade on clickable KPI cards. Both are removed under `prefers-reduced-motion`.
6. **Blur is costly on low-end GPUs,** so phones (767px and narrower) keep translucency but drop blur on repeated cards.

## 2. Tokens (`assets/oxyfit-tokens.css`)

| Token | Value | Use |
|---|---|---|
| `--oxy-glass-bg` | `rgba(255,255,255,0.74)` | KPI, card and quick-action surfaces |
| `--oxy-glass-bg-strong` | `rgba(255,255,255,0.9)` | header, sidebar, phone cards |
| `--oxy-glass-solid` | `#FFFFFF` | tables, forms, inputs, modals, fallbacks |
| `--oxy-glass-border` | `rgba(15,23,43,0.08)` | glass borders |
| `--oxy-glass-border-strong` | `rgba(15,23,43,0.13)` | hover borders, controls, legacy panels |
| `--oxy-glass-highlight` | `inset 0 1px 0 rgba(255,255,255,0.75)` | top light edge |
| `--oxy-glass-blur` / `-strong` | `14px` / `20px` | cards / chrome and popovers |
| `--oxy-glass-saturate` | `150%` | backdrop colour lift |
| `--oxy-elev-1` / `-2` / `-3` | soft ink shadows (3 levels; level 3 is `0 30px 60px -30px rgba(15,23,43,0.38)`) | resting card, hover, floating layer |
| `--oxy-focus-glow` | brand-tinted ring | keyboard focus |
| `--oxy-gradient-accent` | `linear-gradient(135deg, #DA092D, #F0435F)` | active navigation icon |
| `--oxy-gradient-hairline` | brand hairline | KPI hover edge |
| `--oxy-app-backdrop` | `#F8FAFC→#F1F5F9` with a 7% brand tint (top right) and a 5% blue tint (bottom left) | workspace background |
| `--oxy-text-strong` / `--oxy-text` / `--oxy-text-muted` | `#0F172B` / `#334155` / `#64748B` | text on glass |

The legacy variables in `styles.css` (`--border-light`, `--glass-bg`, `--glass-card-bg`) now point to these tokens, with their previous values kept as fallbacks. Radius tokens are unchanged, and the 10px cap in `styles.css` still applies.

## 3. Layer (`assets/oxyfit-glass.css`)

Loaded last, after the Tailwind build, so its targeted rules are not reset by utility classes. It is included in `SERVER_BUILD_ID` (`config/app.php`), so a deploy changes the cache-busting query string.

| Surface | Treatment |
|---|---|
| Workspace | layered backdrop on `html`, `body` and `#app-wrapper`; the main scroll area is transparent |
| Header (desktop and phone) | strong glass, 20px blur, glass border and top highlight; controls are translucent white at equal height |
| Sidebar (pinned and rail) | strong glass; the expanded rail floats at elevation 3; the active item icon uses the accent gradient |
| KPI, card, quick actions | glass at 14px blur with elevation 1; clickable KPIs lift 1px and show a brand hairline on hover or focus |
| Popovers, profile menu, search results | 0.95 white, 20px blur, elevation 3 |
| Modals | solid white at elevation 3; the backdrop is 38% ink with a 4px blur |
| Tables, forms, inputs, cards with tables | solid white, no blur |
| Legacy module panels (`.bg-white.border`, `.bg-white.shadow-sm`) | solid, with the glass border and elevation 1 |

## 4. Themes

### GL-01 — Light-only theme
- **Status:** FIXED AND VERIFIED
- **Requirement:** keep the Core interface light-only by default and in every session.
- **Implementation:** the Core interface renders a fixed `<html class="light" data-theme="light">`; there is no theme switch, stored appearance cookie, dark stylesheet, generated dark layer or `prefers-color-scheme` rule. Styles remain spread across `styles.css`, `enterprise.css`, `app-shell.css`, the glass layer and the Tailwind build, with hard-coded light colours. Brand dark logo assets and the `--oxy-brand-dark` ink token are brand assets, not a UI theme.
- **Evidence:** `tests/test_dark_theme.php`, `tests/browser_smoke.mjs` and `tests/glass_visual_qa.mjs`.

## 5. Changes to existing rules

### GL-02 — Older "solid chrome" rules blocked the header and sidebar glass
- **Status:** FIXED AND VERIFIED
- **Problem:** the new visual test found that the header had no blur at any width.
- **Root cause:** three older rules:
  - `styles.css` forced `background-color: #fff !important; backdrop-filter: none !important` on `#desktop-sidebar` and the header (the "calm solid surfaces" rule from an earlier design pass);
  - `app-shell.css` forced `background: #fff !important` on `.oxy-app-header`;
  - a higher-specificity `#app-wrapper .bg-white` rule removed blur on the phone header.
- **Implementation:** the header and sidebar were removed from the legacy solid rule, which now covers only `.glass-surface` and `#mobile-bottom-nav`. `app-shell.css` uses `var(--oxy-glass-bg-strong, #fff)`, and the phone header selector in the glass layer now outranks the `.bg-white` rule.

### GL-03 — Role home overflowed sideways on phones and at 1600px
- **Status:** FIXED AND VERIFIED
- **Problem:** the workspace scrolled sideways by 26px at 390px wide, 33px at 360px and 9px at 1600px.
- **Root causes:**
  1. Each trend chart's screen-reader data table used `class="oxy-sr-only"` on the `<table>` itself. Browsers ignore `width: 1px` and `overflow: hidden` on tables, so the hidden table grew to its content width.
  2. Alert tiles sat in grid tracks sized by content (`minmax(210px, 1fr)`, then `1fr`, whose minimum is the content width).
  3. List-row meta text could not shrink next to status badges.
- **Implementation:**
  1. The accessible table is wrapped in a `<div class="oxy-sr-only">`, so it is still read by screen readers.
  2. The alert grid uses `minmax(min(210px, 100%), 1fr)` on wide screens and `minmax(0, 1fr)` on phones, with `min-width: 0` on the tiles.
  3. List meta truncates with an ellipsis (maximum 45% of the row).
- **Files:** `assets/app-shell.js`, `assets/app-shell.css`

## 6. Verification

`tests/glass_visual_qa.mjs` runs headless Chrome against a seeded demo tenant. It signs in as Administrator, Branch Manager, Trainer, Accounts & Finance and Member, and checks each role at all eight target viewports: 1920×1080, 1600×900, 1440×900, 1366×768, 1024×768, 768×1024, 390×844 and 360×800. At every viewport it checks that:
- the role home renders with the glass layer loaded;
- there is no horizontal overflow in the document or the workspace;
- the page itself does not scroll (the workspace scrolls inside the shell);
- the header is near-opaque glass (alpha at least 0.85) with backdrop blur at 768px and wider;
- all KPI text has at least 4.5:1 contrast against the card's glass composited over the surface colour;
- no table or input inside the workspace is translucent.

For each role it also checks that `prefers-reduced-transparency` removes the blur, that `prefers-reduced-motion` removes card transitions, and that no console errors occur.

**Result:** 290 passed, 0 failed (see `docs/TEST_RESULTS.md`). The existing navigation, smoke and ecosystem visual suites also pass with the layer applied.

| Desktop, Administrator (1440×900) | Phone, Accounts & Finance (390×844) |
|---|---|
| Sidebar and header on glass over the tinted backdrop; KPI cards with live demo-tenant values | Glass header, stacked alerts, quick actions and KPI grid with no sideways scroll |
