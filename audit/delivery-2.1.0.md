# OxyFit v2.1.0 — Ecosystem Release 2026.12.27 Delivery, Verification & Rollback Report

**Release date:** 2026-12-27  
**Ecosystem release identifier:** `2026.12.27`  
**Project versions:** Core `2.1.0` · Public Website `2.1.0` · Documentation `2.1.0` · Legal Site `1.1.0` · Legal policy set `1.0` (independent, draft pending legal review)  
**Previous verified release:** ecosystem `2026.12.25` — Core/Public/Docs `2.0.0`, Legal Site `1.0.0`, policy set `1.0`  
**Product ownership:** OxyFit is a fitness and business management product of **CONZEX GLOBAL PRIVATE LIMITED** — **CIN: U62090PN2024PTC233073** — https://www.conzex.com  
**Repositories (sanitized, no customer data or live secrets):**
- Core: https://github.com/OxyFit/Core
- Public website: https://github.com/OxyFit/WWW
- Documentation: https://github.com/OxyFit/Docs
- Legal: https://github.com/OxyFit/Legal

The legacy `sumit-kumawat/oxyfit` remote was left untouched and was not pushed to. Exact final `main` commit hashes and release tags are reported in the final delivery response and can be confirmed with `git log -1 --oneline` / `git tag -l` in each repository.

---

## 1. Architecture and repositories

OxyFit remains a native **PHP 8.1+ / MySQL 8 or SQLite** Core application compatible with cPanel/Hostinger/Apache/LiteSpeed, with no mandatory Docker, Node.js, Redis or background daemon. The Public website, Docs portal and Legal site are separate deployable projects using PHP front controllers, static assets and the shared central domain configuration (`_domains.php`); they do not duplicate Core business logic and require no database.

| Repository | Deployable contents | Domain | Version | Ecosystem release |
|---|---|---|---|---|
| `OxyFit/Core` | Core application (`index.php`, `app.js`, `api/`, `includes/`, `config/`, `scripts/`, `audit/`, etc.) | `oxyfit.app`, `*.oxyfit.app`, `demo.oxyfit.app` | `2.1.0` | `2026.12.27` |
| `OxyFit/WWW` | Contents of `public/` (Public website, assets, public pricing data, bundled `docs/` source) | `www.oxyfit.org` | `2.1.0` | `2026.12.27` |
| `OxyFit/Docs` | Contents of `public/docs/` plus `_domains.php` | `docs.oxyfit.org` | `2.1.0` | `2026.12.27` |
| `OxyFit/Legal` | Contents of `legal/` plus `_domains.php` | `legal.oxyfit.org` | `1.1.0` (policy set `1.0`) | `2026.12.27` |

Preserved placeholders are kept for deployment metadata (`config/_domains.php`, `public/data/pricing.json`, `VERSION`, `release.json`, `CHANGELOG.md`, `config/release_metadata.json`). Genuine Git history in the workspace and sanitized mirrors was preserved; no force-push was used.

## 2. Core modules and preserved functionality

All prior Core modules and behaviors remain present and covered by regression suites:

- Canonical RBAC roles (`admin`, `global_manager`, `branch_manager`, `staff`, `front_desk`, `member`), tenant and branch isolation, internal Platform Operator (`root`) separation, server-side permissions and audit logging.
- Members, admissions, approvals, attendance/kiosk, plans/fees, belt exams, classes/schedule, CRM/enquiries, member portal, Personal Training, lifetime BMI analytics, dynamic forms, helpdesk/support, bug tracker, notifications/messages, SMTP/WhatsApp configuration, reports/exports, branding, banner/Instagram gallery, multi-tenant domain policy, demo data management, institutions/tenants, payment-gateway configuration and subscription management.
- Existing modules were not removed or replaced with static mockups. Functional/regression suites pass after the 2.1.0 changes (§11).

## 3. Pricing restore and branch calculator (Core + Public)

### Historical pricing source and exact values

The public subscription presentation was restored from verified historical commit **`9d05cc7`** (`9d05cc7:public/data/pricing.json`, workspace commit dated 2026-12-25):

| Billing cycle | Price | Display badge | Notes |
|---|---|---|---|
| Monthly (`monthly`) | **₹1,799** | — | Pay month to month; cancel any time |
| 3 months (`quarterly`) | **₹5,099** | `Save 5%` | Billed every 3 months |
| 6 months (`half_yearly`) | **₹9,699** | `Save 10%` | Billed every 6 months |
| Yearly (`yearly`) | **₹17,990** | `2 months free` | Pay for 10 months, get 12; popular |

- Every plan includes every feature; all six historical inclusion items restored.
- Tax note: `Prices exclude GST. GST is added to the invoice where applicable.`
- Billing note: `Every plan includes every feature. Longer billing cycles simply cost less per month.`
- No setup fee; onboarding help included.
- Historical `public/data/pricing.json` includes the same cycle values and badges as a fallback presentation source; server API/configuration remains authoritative for quotes.

### Calculator and configuration rules

- Server-side quote endpoint recomputes base subscription, included branches, additional branches, billing-cycle discounts, package discounts, add-ons, promotion codes, GST/tax and total from centrally saved configuration; client-supplied totals/prices are ignored.
- Default branch packages: `standard` (1–2 branches, 0%), `branch_3` (3 branches, 10% discount on eligible additional-branch charges), `up_to_5` (4–5, 0%), `up_to_10` (6–10, 0%), `enterprise` (11–500, Enterprise enquiry). Package tiers are configurable by authorised pricing managers, not hardcoded in the frontend.
- Required example: **1 included branch + 2 additional branches = 3 branches** matches `branch_3` and applies the **10% discount** to eligible additional-branch charges (verified by automated pricing tests).
- **No per-branch rate was invented.** The approved historical per-branch add-on rate is not present in recovered history, so `branchAddOnRate` remains `null`/unconfigured. Single-branch base plans quote normally; multi-branch quotes return an explicit tailored-quote/enquiry state; 11+ branches surface the Enterprise enquiry link. An authorised pricing manager must configure an approved rate before multi-branch quotes/checkout can be enabled.
- Authorised pricing managers: internal root operator, tenant `admin` and usernames listed in `pricingManagers`. Unauthorised roles receive 403. Partial updates merge omitted configuration keys so branch packages/managers/fixed prices/labels are preserved. Saves are validated, audit logged and create pricing versions.
- Issued subscriptions and invoices remain immutable: subscriptions store server-priced snapshots including `pricingVersion`; later pricing config changes do not silently alter historical snapshots or amounts.

### Pricing UI/API verification evidence

- Automated assertions in `tests/run_tests.php`: historical fixed cycle prices, 3-branch 10% discount math, unconfigured branch-rate error/state, root/admin/pricing-manager access, 403 non-manager, tampered client totals ignored, yearly fixed price, GST math, partial merge preservation, audit/version history, and subscription snapshot immutability with `pricingVersion`.
- Browser (Chromium CDP) at 1440×900 and 390×844: displayed cycles/badges and prices match; package strip shows five tiers and the 3-branch 10.00% discount; 1-branch monthly quote renders Base Subscription ₹1,799, GST ₹0, total ₹1,799; 1-branch yearly renders ₹17,990 with ₹3,598 billing-cycle saving; 3/5/11 branches show the explicit unconfigured tailored-quote state (Enterprise link visible at 11+); zero JS exceptions/console errors/failed requests.
- Authenticated tenant `admin` Core Pricing UI: Platform Pricing nav visible to authorised manager; root-only sections hidden; base ₹1,799 loaded; branch rate empty/unconfigured; 5 package rows and 4 cycle rows present; package row add/remove works; no overflow at 1440px or 390px; mobile More sheet exposes Platform Pricing.
- Local API suite verifies demo tenant isolation and authorised access on an isolated SQLite copy.

## 4. Public website (`www.oxyfit.org`)

- Rebuilt shell/header/footer and shared design tokens.
- Header main navigation contains only **Contact**, **About**, **Bug Tracker** (`Contact`, `About`, `Bug Tracker` in that order). On mobile they collapse into the menu button.
- Removed obsolete Public pages/routes: `/product`, `/features`, `/solutions`, `/company`, `/faq`, `/support`, `/demo`, `/services`, `/privacy`, `/terms`, `/cookie` (files deleted; requests return 404). Retained working pages: Home, Pricing (with calculator), Contact, About, Bug Tracker, 404, and `login.php` retained as a 302 redirect to the demo host.
- Pricing retains restored historical cycles, billing switch, calculator, package strip, feature explorer, Pricing FAQ, GST note and no setup fee.
- Footer rebuilt: logo enlarged ~40% to **56px** desktop/mobile; no mobile-app store badges/stickers; **Documentation** link (`https://docs.oxyfit.org/`), compatibility link and calculator/resources links; exact copyright wording:
  `© 2026 CONZEX. All rights reserved. Use of this site signifies your acceptance of CONZEX's terms and privacy practices. CONZEX is a brand of CONZEX GLOBAL PRIVATE LIMITED. All other trademarks remain the property of their respective owners.`
  plus `CIN: U62090PN2024PTC233073`; legal links only in footer legal section targeting canonical `https://legal.oxyfit.org/terms`, `https://legal.oxyfit.org/privacy`, `https://legal.oxyfit.org/cookies`.
- Existing public lightbox, search, feature explorer, bug/contact forms, dynamic branding/banner/gallery and extensionless URLs remain functional; browser audit reported 0 console/page errors and 0 horizontal overflow at 390px and 1440px.

## 5. Documentation (`docs.oxyfit.org`)

- Rebuilt header/footer to match Public branding/typography/colors/layout/buttons/responsiveness; main nav Contact/About/Bug Tracker; version badge shows `Current · v2.1.0`; Demo link retained.
- Documentation manifest now **34 topics** across 7 categories; added **Version history & release compatibility** (`reference` category, `/docs/release-compatibility`) with the shared ecosystem release identifier `2026.12.27` and four-project compatibility matrix.
- Renderer supports escaped Markdown pipe tables (`.docs-table-wrap` / `.docs-md-table`).
- Preserved search, sidebar/mobile drawer, breadcrumbs, on-page contents, prev/next navigation, callouts, image lightbox and all existing 33 topics; fixed stale home CTA link/button styles.
- Footer matches Public: 56px logo, Documentation link, compatibility/revisions/calculator links, exact CONZEX copyright/CIN, canonical legal links; no store badges.
- Version metadata displays Core/Public/Docs 2.1.0, Legal site 1.1.0 (policy set 1.0) and ecosystem release 2026.12.27; release history lists 2026.12.27 and previous 2026.12.25 only (no invented pre-2.0 matrix entries).

## 6. Legal site (`legal.oxyfit.org`)

- Rebuilt header/footer and tokens to match Public. Header contains only Contact/About/Bug Tracker plus policy version/demo controls — **no legal policy links**.
- Footer logo 56px, Documentation/compatibility/revisions/calculator links, exact CONZEX copyright wording and CIN, and Terms/Privacy/Cookies only in the footer legal section targeting canonical `https://legal.oxyfit.org/terms|/privacy|/cookies` (local dev relative links preserved for non-canonical navigation where intended).
- Duplicate ownership/CIN blocks removed from sidebar/home body; policy navigation remains in the sidebar; all separate policy URLs and pages preserved:
  `/legal`, `/legal/privacy`, `/legal/terms`, `/legal/cookies`, `/legal/data-processing`, `/legal/subscription-billing`, `/legal/refund-cancellation`, `/legal/acceptable-use`, `/legal/security`, `/legal/contact`.
- Policy set version remains **`1.0`** independent of site version **`1.1.0`**; effective/last-updated dates 2026-12-27; revision history and print action preserved; all policy pages retain the **Draft for legal review — not yet approved for final publication** notice. No policy approval or compliance is claimed.

## 7. Unified design system

- Typography: `Plus Jakarta Sans` across Core/Public/Docs/Legal/Demo; Material Symbols icons.
- Brand tokens: brand `#DA092D`, ink `#0F172B`; shared spacing/typography/button/card/focus components.
- Radius rule: global max **10px** on UI surfaces, with true circles retained only for avatars/dots/spinners; computed browser audit found no >10px UI radius (only `.browser-bar i` 50% decorative browser dots).
- Verification: computed body font `Plus Jakarta Sans` on every audited Public/Docs/Legal page; consistent header/footer structures; no horizontal overflow at 390px/1440px; footer logo 56px; responsive mobile menu.
- Full v2.0.0 role-mobile gallery and Docs/Legal assets preserved; existing tests assert unified shell/header/footer/typography/radius/config.

## 8. Unified release metadata and compatibility matrix

Internal release metadata exists in each repository and is grouped by ecosystem release `2026.12.27`:

- Core: `version.txt` (`2.1.0`), `config/release_metadata.json`, `config/release_notes.json`, `CHANGELOG.md`.
- Public: `public/VERSION` (`2.1.0`), `public/release.json`, `public/CHANGELOG.md`.
- Docs: `public/docs/VERSION` (`2.1.0`), `public/docs/release.json`, `public/docs/CHANGELOG.md`, `public/docs/manifest.php` (`currentVersion`, `ecosystemRelease`, project versions, two version entries).
- Legal: `legal/VERSION` (`1.1.0`), `legal/release.json`, `legal/CHANGELOG.md`, `legal/manifest.php` (`siteVersion` 1.1.0, `ecosystemRelease` 2026.12.27, policy `version` 1.0, revision history, review status).

Published compatibility matrix (`https://docs.oxyfit.org/release-compatibility`):

| Ecosystem release | Release date | Core | Public website | Docs | Legal site | Legal policy set |
|---|---|---|---|---|---|---|
| `2026.12.27` (current) | 2026-12-27 | 2.1.0 | 2.1.0 | 2.1.0 | 1.1.0 | 1.0 (independent) |
| `2026.12.25` | 2026-12-25 | 2.0.0 | 2.0.0 | 2.0.0 | 1.0.0 | 1.0 (independent) |

Release tags published on each repository: Core/Public/Docs `v2.1.0` plus ecosystem tag `release-2026.12.27`; Legal `v1.1.0` plus `release-2026.12.27`. Tags point to the release commits and are verified after push.

## 9. VAPT / security review

Full details in `audit/vapt-report.md` (v2.0.0 findings V-01..V-20 plus **v2.1.0 Addendum** V-21..V-26). Summary:

- **Verified in 2.1.0:** pricing manager authorisation (root/tenant admin/pricingManagers; 403 others), partial-update merge preservation and audit/version logging; server-side quote recomputation ignoring client totals, validation of branch counts/cycles/packages/add-ons/promotions/tax; unconfigured branch-rate explicit error state; immutable subscription snapshots with `pricingVersion`; Public/Docs/Legal navigation/link cleanup, obsolete route removal, canonical legal links, escaped Markdown tables, no footer store badges; independent version/policy metadata and archive secret exclusions.
- **Retained from v2.0.0:** RBAC/CRM/PT/BMI/forms/branch/tax tenant isolation, payment secret encryption/webhook signature/return verification/idempotency, host-header policy, XSS/CSRF/session/token controls, password-reset throttling, upload/download safety, SSRF hardening, CSV injection protection, private file blocks, SQLi/debug disclosure review, invisible form tokens.
- **Residual / not claimed:** no third-party penetration test was performed; payment gateway credentials/sandbox end-to-end verification and refund gateway automation remain outstanding; SMTP/push/bridge delivery requires real credentials; DB-level FKs not declared; inline handler interpolation is defense-in-depth; approved per-branch rate is unconfigured; app-store listing URLs unverified (badges removed); legal content remains draft pending qualified legal review; production DNS/TLS/HSTS/host mappings/backups require deployment verification.
- This is an internal code/config review plus local dynamic/browser testing, not a claim of completed production VAPT certification.

## 10. Database migration, backups and data preservation

- **No destructive database schema migration** was introduced in 2.1.0. Existing schema, members, subscriptions, invoices and snapshots remain compatible.
- Pricing configuration normalisation is additive/lazy (branch packages, `pricingManagers`, fixed cycle prices, labels, version history defaults) and preserves existing saved configuration where present. New subscription snapshots record `pricingVersion`; historical snapshots are untouched.
- Existing v2.0.0 migration fixture persists (`tests/test_migration_rbac.php`: 26 passed, 0 failed) and prior backups remain outside webroot (`.../oxyfit_pre_platform_20261226_220934/`).
- New pre-release backup created for 2.1.0 at `/private/var/folders/1c/kn3qmd4j1x7cx8_s2z7wcd580000gn/T/opencode/oxyfit_pre_2.1.0_20261227/` containing `oxyfit_manager.sqlite` and workspace Git bundle `oxyfit_workspace_77f082b.bundle` (36 MB). No production data or secrets were added to repositories/archives.
- Demo verification used copied isolated SQLite (`oxyfit_ui_test.sqlite`), never production data: `scripts/setup_demo_tenant.php --force` created 2 branches, 60 records and 6 demo accounts; host probes confirmed demo branding, login, 5 demo students scoped to `demo`, and authorised pricing read.
- Rollback: restore pre-release DB/files backup, redeploy previous repository commit/tag, invalidate sessions/refresh tokens if needed; pricing configuration changes are additive and older code tolerates stored config, while snapshots remain intact.

## 11. Tests and verification evidence

| Suite / check | Result |
|---|---|
| `php tests/run_tests.php` | **273 passed, 0 failed** |
| `php tests/test_hardening_regressions.php` | **128 passed, 0 failed** |
| `php tests/test_fitness_platform.php` | **29 passed, 0 failed** |
| `php tests/test_security_policy.php` | **16 passed, 0 failed** |
| `php tests/test_migration_rbac.php` | **26 passed, 0 failed** |
| PHP lint all changed PHP files (`php -l`) | No syntax errors |
| `node --check app.js`, Public/Docs/Legal JS | Pass |
| Local route probe Public/Docs/Legal (56 checks) | 56/56 passed |
| Chromium CDP audit Public/Docs/Legal 1440/390 | 0 JS exceptions, 0 console errors, 0 failed requests, 0 overflow; header/footer/legal links/copyright/CIN/doc version verified; no store badge elements |
| Pricing calculator browser verification | Prices/badges, package tiers, 1-branch monthly/yearly quotes, unconfigured multi-branch tailored-quote state, Enterprise link at 11+; 0 errors |
| Core Platform Pricing UI admin probe | Nav/visibility, base 1799, unconfigured branch rate, 5 packages/4 cycles, add/remove row, no overflow at 1440/390 |
| Demo host/tenant isolation probe | demo branding 200, login 200, 5 demo students only, shell 200, pricing base 1799, 0 cross-tenant rows |
| Release archive inspection | Versions/metadata present; no secrets/runtime DB/tests/audit/obsolete pages |
| `npm audit --omit=dev` (optional whatsapp-bridge, prior run) | 0 vulnerabilities (no bridge dependency changes in 2.1.0) |

## 12. Release archives

Built by `./scripts/package-release.sh` with independent project versions and ecosystem release `2026.12.27`. Staged timestamps are normalised and `zip -X` is used, so repeated builds of the same source tree produce identical archives and checksums (verified by two consecutive builds):

| Archive | Size | SHA-256 | Contents / exclusions verified |
|---|---|---|---|
| `oxyfit-core-2.1.0.zip` | 14 MB | `a237a6f7d94183bb982dc86f90f7ea66f9007bb64748d5cc48f83af468bc6ee4` | Core app + `config/_domains.php`, `version.txt` 2.1.0, `config/release_metadata.json`, `CHANGELOG.md`; excludes `public/`, `legal/`, `tests/`, `audit/`, SQLite/JSON DB, local database/app-key/install/bootstrap credentials, `.env`, logs, runtime uploads/backups |
| `oxyfit-public-2.1.0.zip` | 8.1 MB | `a146e4b3c252d0f6503b62b1975aca0627f37625d1be915ca36cb0dd43f9606f` | Public site + `VERSION`/`release.json`/`CHANGELOG.md`, pricing data, bundled docs; obsolete Public pages absent |
| `oxyfit-docs-2.1.0.zip` | 4.4 MB | `7281faf60fde8c835699ef615ad0c53cdcf384849b69c7d396fde0d9cd177a61` | Docs app, manifest, 34 content files incl. `release-compatibility.md`, `VERSION`/`release.json`/`CHANGELOG.md`, `_domains.php` |
| `oxyfit-legal-1.1.0.zip` | 624 KB | `ae4fd5e7416da702636a0b940d71b708cfa279236c3eb8cc32fba04974ae7cb6` | Legal site, manifest (siteVersion 1.1.0, policy 1.0, draft status), content, `VERSION`/`release.json`/`CHANGELOG.md`, `_domains.php` |

Archives are stored outside the repositories at `/private/var/folders/1c/kn3qmd4j1x7cx8_s2z7wcd580000gn/T/opencode/oxyfit_release/` and must not be web-served from a docroot. Prior v2.0.0 archives remain in the same directory.

## 13. Repositories, commits and tags

Sanitized mirrors at `/private/var/folders/1c/kn3qmd4j1x7cx8_s2z7wcd580000gn/T/opencode/oxyfit_repos/{core,public,docs,legal}` were synced from the workspace and pushed (fast-forward, no force-push) to the exact remotes:

| Repository | Previous verified `main` | 2.1.0 `main` | Tags |
|---|---|---|---|
| https://github.com/OxyFit/Core | `012674956e43a0d26715a38fa122cd3a00bb7ddb` | Reported in final delivery response | `v2.1.0`, `release-2026.12.27` |
| https://github.com/OxyFit/WWW | `d35f7757b6386e91a293288307be88177d914afe` | Reported in final delivery response | `v2.1.0`, `release-2026.12.27` |
| https://github.com/OxyFit/Docs | `5cb290c6b77cc8e3b6d5ffad507bc160c89f3c81` | Reported in final delivery response | `v2.1.0`, `release-2026.12.27` |
| https://github.com/OxyFit/Legal | `dbe78f02afccd6d1aea54cb422775ca6d8b38b6f` | Reported in final delivery response | `v1.1.0`, `release-2026.12.27` |

Sanitization preserved: Core repository excludes `public/`, `legal/`, `tests/` and local secrets/runtime data; Public mirror is `public/`; Docs mirror is `public/docs/` + `_domains.php`; Legal mirror is `legal/` + `_domains.php`. Core `audit/` reports are included internally and HTTP-blocked in the app.

## 14. Deployment instructions (cPanel/Hostinger/Apache/LiteSpeed)

1. **Backup first:** snapshot DB (MySQL dump or SQLite copy/verified backup) and `config/`, `uploads/`, `backups/`; verify restore works.
2. **Build archives:** `./scripts/package-release.sh [out-dir]` creates the four archives above using each project's VERSION and ecosystem release from `config/release_metadata.json`.
3. **Core (`oxyfit.app`, `*.oxyfit.app`, `demo.oxyfit.app`):** deploy `oxyfit-core-2.1.0.zip` to app docroot preserving production `config/database.php`, `config/app_key.php`, `config/installed.lock`, `uploads/`, `backups/`; ensure `config/_domains.php` present; set production env (`OXYFIT_ENV=production`, DB, strong bootstrap credentials, SMTP/etc.); keep `display_errors=0`; run migration/setup per existing instructions; verify host policy and tenant isolation.
4. **Public (`www.oxyfit.org`, apex 301 → www):** deploy `oxyfit-public-2.1.0.zip`; keep `.htaccess`; configure central domain overrides only if needed. Historical pricing presentation works immediately; multi-branch quotes remain tailored-quote/enquiry until an authorised pricing manager configures an approved branch rate.
5. **Docs (`docs.oxyfit.org`):** deploy `oxyfit-docs-2.1.0.zip`; no database required; `.htaccess` blocks markdown/manifest/content sources; verify `/release-compatibility`.
6. **Legal (`legal.oxyfit.org`):** deploy `oxyfit-legal-1.1.0.zip`; `.htaccess` blocks sources; retain draft legal-review banner until qualified legal review approves policies; update manifest dates/version only on approval.
7. **DNS/TLS:** records for `www`, apex, `docs`, `legal`, `oxyfit.app`, `*.oxyfit.app`, `demo.oxyfit.app`; AutoSSL/wildcard; Force HTTPS; HSTS at TLS layer; never point tenant/demo hosts at Public/Docs/Legal docroots.
8. **Integrations:** approved per-branch rate and tax/currency/discounts (if multi-branch quotes/checkout wanted); payment gateway sandbox/live credentials + webhook endpoints/secrets verified end-to-end; SMTP/mailbox; optional push provider and loopback-only WhatsApp bridge; backup schedule/monitoring.
9. **Smoke tests:** login six roles + root; branch/org/tax/branding scopes; root-only 403 checks; public pricing cycles/1-branch quote/branch unconfigured state; public/docs/legal link crawl, footers/copyright/CIN/canonical legal links; forms/invisible tokens; demo host isolation; private paths 403/404; pricing manager save/version/snapshot immutability.
10. **Rollback:** restore pre-release files/DB backup, redeploy previous commit/tag, invalidate sessions/refresh tokens; confirm login, host resolution, Public/Docs/Legal and pricing snapshots.

## 15. Remaining blockers and external requirements

1. **Per-branch pricing rate:** no approved historical/current per-branch rate is available; it is intentionally unconfigured and must not be invented. Multi-branch quotes and checkout remain tailored-quote/enquiry until an authorised pricing manager saves an approved value in Platform Pricing.
2. **Legal review:** all nine policies remain drafts; qualified legal review/approval is required before removing the draft banner or claiming compliance/publication approval.
3. **Payments:** real sandbox/live merchant credentials, webhook registration and end-to-end provider verification are required before claiming operational payment processing; refund gateway automation remains manual/unimplemented.
4. **Email/push/bridge:** SMTP credentials/delivery test, inbound email-to-ticket mailbox, push provider credentials/delivery and optional WhatsApp bridge deployment remain external.
5. **App store listings:** no verified official Google Play/App Store listing URLs; footer store badges were removed per requirements and no official listings are claimed.
6. **Infrastructure/deployment verification:** production DNS/TLS/HSTS, tenant host mappings, secrets outside git, least-privilege DB user, off-webroot backups, `display_errors=0`, production smoke-test sign-off and confirmation that target host honors `.htaccess`/equivalent rules were not available in this local environment.
7. **Legacy repository:** `sumit-kumawat/oxyfit` remains untouched and awaits explicit confirmation before archiving/retirement.
