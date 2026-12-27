# OxyFit v2.0.0 — Final Delivery, Verification & Rollback Report

**Release date:** 2026-12-27  
**Product ownership:** OxyFit is a fitness and business management product of **CONZEX GLOBAL PRIVATE LIMITED** — **CIN: U62090PN2024PTC233073** — https://www.conzex.com  
**Architecture:** Single PHP/MySQL/SQLite Core application with separate Public, Docs and Legal projects. No mandatory Docker, Node, Redis or background daemon is required for the Core app.  
**Repositories (sanitized, no customer data or live secrets):**
- Core: https://github.com/OxyFit/Core
- Public website: https://github.com/OxyFit/WWW
- Documentation: https://github.com/OxyFit/Docs
- Legal: https://github.com/OxyFit/Legal

The final verified commit hash for `main` in each repository is recorded in the final delivery response and can be confirmed with `git log -1 --oneline` in each repository. The legacy `sumit-kumawat/oxyfit` remote was left untouched and was not pushed to.

---

## 1. RBAC matrix

Canonical six customer roles are centralised in `includes/auth.php` (`OXYFIT_ROLES = admin, global_manager, branch_manager, staff, front_desk, member`). The internal platform operator `root` is **not** a tenant/customer role, is never assignable to customers and is shown only as **Platform Operator** internally. Legacy aliases (`tenant_admin/administrator → admin`, `manager/general_manager → global_manager`, `branch_admin → branch_manager`, `instructor/trainer/coach/viewer → staff`, `receptionist/frontdesk/reception → front_desk`, `student/candidate/client → member`) are normalised in migrations; raw deprecated keys such as `branch_admin` are rejected with HTTP 400 on creation APIs; custom roles are retired (410 / rejected). Menus and buttons are convenience only — every API route re-checks permissions, organisation and branch scope server-side.

| Capability / scope | Administrator | Global Manager | Branch Manager | Staff | Front Desk | Member |
|---|---|---|---|---|---|---|
| Own organisation scope | Own org | Authorised org / assigned branches | Assigned branch(es) only | Assigned branch(es) + assigned member activities | Assigned branch(es) reception scope | Self only |
| Branches | Create/update/reorder/status/delete own non-default branch (own `institutionId` forced server-side) | View authorised branches | View assigned branch | No branch administration | No branch administration | None |
| Staff & users | Create/edit own-org users, credentials reset, role permissions (audited) | Manage authorised staff within scope | Manage assigned-branch staff within scope | Own profile / assigned members | Reception-permitted member info only | Own profile |
| Members / admissions / attendance | Full own-org administration | Org-wide / assigned-branch operations | Assigned-branch operations | Assigned-member attendance/records; trainer-capable | Registration, check-in, attendance, permitted member info | Own membership, attendance, payments, plans, trainers, fitness records, forms, notifications |
| Enquiries & CRM | Allowed | Allowed | Allowed (own branch) | Denied (hard-deny server + UI) | Allowed (reception/CRM; `/api/enquiries`) | Denied |
| Personal Training / BMI | Manage org policy & records | Manage assigned scope | Manage assigned-branch scope | Trainer-capable: PT/BMI only for assigned members; unassigned sees empty lists/own trainer profile | Denied | Own limited records/goals/downloads; BP hidden; self-record forced `source=member` |
| Branding / business config | Own-org tenant-safe keys (branding override stored in `institutions.brandingConfigJson`; global `inst_default` keys synced) | No platform/root-only keys | No platform/root-only keys | No | No | No |
| Tax settings | Own-org tax config only (`institutionId` mismatch → 403) | No | No | No | No | No |
| Platform-only controls | Denied (403) | Denied | Denied | Denied | Denied | Denied |
| Platform Operator (`root`, internal only) | — | — | — | — | — | — |

**Platform-only controls (root only, enforced with `requireRoot()`):** institution/tenant creation & management (new root-only **Institutions & Tenants** admin section with create/switch/add branch/add admin/delete; `GET /api/institutions` scoped to own org for non-root, `POST/PUT/DELETE` root-only 403), OIDC/Google SSO, ecosystem ID variables, version/releases, platform pricing, demo data, platform security policy/MFA, danger wipe, platform payment-gateway writes (tenant admin GET returns masked secrets only), global bug tracker, full platform database backup/export, public website banner/Instagram gallery, `appTitle` and version display.

Verified by tests (`tests/run_tests.php`, `test_hardening_regressions.php`, `test_fitness_platform.php`, `test_security_policy.php`, `test_migration_rbac.php`) and browser probes across all six roles + root: zero console/page errors; Administrator UI hides all `.root-only-nav`; root retains all platform sections; Admin own-tenant branch CRUD / branding save / tax own-org and all root-only attempts returned 403.

## 2. Role mobile screenshots

Fresh captures from the actual running OxyFit mobile app (390×844 @2x, isolated demo SQLite, realistic sample data, no production data or credentials, no ROOT/internal labels), composed into branded presentation frames and published in the documentation role gallery (`public/docs/content/roles-permissions.md` → `/docs/roles-permissions`):

| Role | Screen captured | Asset |
|---|---|---|
| Administrator | Administration Overview | `public/docs/images/roles/administrator.jpg` |
| Global Manager | Finance, ledger & collections | `public/docs/images/roles/global-manager.jpg` |
| Branch Manager | Branch management for assigned locations | `public/docs/images/roles/branch-manager.jpg` |
| Staff | Daily attendance workspace | `public/docs/images/roles/staff.jpg` |
| Front Desk | Enquiries & CRM pipeline | `public/docs/images/roles/front-desk.jpg` |
| Member | Personal membership portal | `public/docs/images/roles/member.jpg` |

All six images load in browser (naturalWidth > 0), open in the docs lightbox, and show OxyFit branding with readable 390px mobile layouts. Header brand “OxyFit Demo Studio” renders untruncated at 390px with no horizontal overflow.

## 3. Public website changes

`https://www.oxyfit.org` (source `public/`, repo `OxyFit/WWW`):
- **Pricing:** exact placeholder rate removed everywhere. Default public pricing is **enquiry-led** from the central pricing configuration (`/api/public/pricing` currently returns `configured:false`; page shows proposal / branch-enquiry CTAs and “Request a tailored quote”, never invented or hard-coded rates). Backend platform pricing management is preserved; public endpoint exposes only approved, configured, active/effective pricing, never internal config or secrets. Checkout CTA remains disabled/hidden unless configured and enabled.
- **Store badges:** official Google Play and Apple App Store artwork supplied via Wikimedia URLs is bundled at `public/assets/img/store/google-play.png` and `public/assets/img/store/app-store.png`, rendered in hero, footer app-download and relevant promo areas with preserved aspect ratio, accessible alt text, responsive layout and hover/focus styling. Both central listing URLs (`OXYFIT_ANDROID_APP_URL`, `OXYFIT_IOS_APP_URL`) default blank and were not verified from official listings, so badges render as **unlinked status artwork** (`is-unlinked`) — no placeholder/broken destination. Play `com.conzex.oxyfit` returned 404 during verification.
- **Ownership/company block:** footer/about/company state “OxyFit is a fitness and business management product of CONZEX GLOBAL PRIVATE LIMITED.”, link https://www.conzex.com, show **CIN: U62090PN2024PTC233073**, link Privacy/Terms/Cookies to `https://www.conzex.com/legal/privacy`, `/terms`, `/cookies` (and internal OxyFit policies), without implying OxyFit is separately incorporated.
- **Design & navigation:** `#DA092D` primary / `#0F172B` secondary preserved; max 10px corner radius standard with true circles retained for avatars/dots/spinners; responsive desktop/tablet/mobile layouts; public lightbox for screenshots; nav/CTA “Live Demo” → demo host; no customer-facing ROOT/legacy labels; extensionless URLs; legal/docs links from central domain config.
- **Crawl:** 26 public pages/55 internal URLs across Host `www.oxyfit.org`, 0 broken links, 0 extension leaks, 0 console/page errors, 0 horizontal overflow and 0 radius violations at 390/768/1440px.

## 4. Ownership and CIN

- Company: **CONZEX GLOBAL PRIVATE LIMITED**
- CIN: **U62090PN2024PTC233073**
- Company URL: https://www.conzex.com
- Statement: “OxyFit is a fitness and business management product of CONZEX GLOBAL PRIVATE LIMITED.”
- Legal links: Privacy https://www.conzex.com/legal/privacy, Terms https://www.conzex.com/legal/terms, Cookies https://www.conzex.com/legal/cookies
- Applies to Public footer/about/company and standalone Legal site; no statement of separate incorporation.

## 5. Arithmetic-security-question removal report

Removed “What is 5 + 7?” and all visible arithmetic-question fields, labels, validation, JS handlers, templates, email templates, shared form/API references, config and legacy `captcha_*` challenge dependencies across Core, Public, Docs, Legal, admission/belt-exam/custom/public/support/bug/contact/quote/login/password-reset forms.

Replacement (invisible / privacy-conscious, no legitimate-form blocking):
- Signed, expiring HMAC **form tokens** issued by `GET /api/public/form-token?scope=<scope>` (`public/auth/support/admission/belt_exam/custom_form/bug_report/contact/quote/login/password_reset`) and verified server-side with scope binding + expiry; backend error key `formToken`; wording “form session expired” / verification.
- Honeypot fields (`website` / `_hp`) checked server-side; server-side input validation; CSRF double-submit with `hash_equals`; IP/username rate limits and throttle/lockout; abuse detection/logging; secure `HttpOnly`/`SameSite` sessions; optional invisible provider hooks only when configured.
- Frontend uses `loadFormToken` / `refreshSupportFormToken` and clears `*-form-token-error` elements; no captcha puzzle, image challenge or arithmetic question is rendered.
- Residual repository matches are limited to intentional migration pruning of obsolete `captcha_*` config rows in `includes/migrations.php`, comments stating no arithmetic challenge is used, migration test fixtures, and updated VAPT wording.

## 6. Login cleanup

- Login is authentication-only: default New Admission form/interface/scripts and belt-exam portal links were removed from the login page; admission workflow remains available in its designated module and public `/admission` route; belt-exam remains at `/belt-exam`.
- Password login uses username/password + CSRF + signed login form token + rate limiting/lockout; MFA/step-up, forced password change and session revocation preserved.
- Layout reviewed at 390/768/1440px: no overflow/overlap, OxyFit branding, readable spacing, responsive controls, zero console errors.

## 7. Store badge details

| Platform | Official artwork | Source | Public listing URL | Rendered state |
|---|---|---|---|---|
| Google Play | `public/assets/img/store/google-play.png` (3840×1138 PNG) | Official Google Play badge artwork via Wikimedia | `OXYFIT_ANDROID_APP_URL` blank (not verified; `com.conzex.oxyfit` 404) | Unlinked badge artwork, no dead link |
| Apple App Store | `public/assets/img/store/app-store.png` (3840×1138 PNG) | Official Apple App Store badge artwork via Wikimedia | `OXYFIT_IOS_APP_URL` blank (not verified) | Unlinked badge artwork, no dead link |

Hero + footer app-download + promo placements use `oxyPublicStoreBadges()`; fixed intrinsic dimensions/aspect ratio, responsive wrap, accessible alt, hover/focus styles; links are only emitted when a verified official URL is configured centrally. Badges are also exposed (blank unless verified) in `/api/public/mobile-config`. Do not claim official listings until verified URLs are supplied.

## 8. UI/UX cleanup summary

Inspected and corrected Core, Public, Docs, Demo (running Core) and Legal across desktop/tablet/mobile:
- Fixed public lightbox boot bug (`initLightbox` was out of scope and threw on every public page; moved into the main boot sequence) — public crawl now reports **0 JS/page errors**.
- Fixed front-desk mobile Enquiries contact cell wrapping so phone/email no longer overflow the table card.
- Added missing root-only **Institutions & Tenants** UI so platform operator can actually list/create/manage tenants, add branches/admins and delete empty tenants; verified Administrator cannot see it; tenant creation/deletion verified in browser on isolated demo DB; failed/duplicate errors surface cleanly.
- Fixed null/dropdown role badge canonical labels, branch UI `canReorder` reference bug, tab/module gating, and stale `captcha-error` DOM reference to `form-token-error`.
- Corrected Administrator vs platform-operator split across nav/forms/sections; Admin manages own branches/branding/tax/subscriptions/permissions while root-only platform sections stay hidden and server-enforced.
- Design system: shared radius max 10px enforced Core/Public/Docs/Legal (computed audit 0 >10px violations excluding true circles), red/dark tokens preserved, consistent typography/spacing/shadows/borders/hover/focus, no pill excess.
- Mobile: calm single-border search below 767px, brand title fit at 390px/360px, bottom nav caps to 4 slots + More, table-to-card conversion on phones; documents/legal responsive sidebars/mobile menus, print styles and accessible headings.
- Dead links/images/console errors and horizontal overflow checked across public/docs/legal pages (390/768/1440) and Core role views/sections (390/1440): 0 remaining issues.
- Local host-header routing for `www.oxyfit.org`, `docs.oxyfit.org`, `legal.oxyfit.org`, `demo.oxyfit.app` verified without tenant/demo redirects to public; app-root branding asset fallbacks added only for local monorepo host preview.
- Branding/ads/website tabs, subscriptions, pricing, bank/gateway/tax, forms, PT/BMI, support, bug tracker, exports and legal pages checked; no static mockups hiding missing functionality.

## 9. Lightbox verification

Verified in real browser (Puppeteer/Chrome) on `http://127.0.0.1:8099`:
- **Public** (`/public/` and `/public/product`): 7 triggers on home, 22 on product; click opens dialog, title `Administration dashboard overview`, caption/description, counter `1 / 7`, full-size image loaded (`naturalWidth=1440`), `body` scroll locked (`overflow:hidden`, `lightbox-open` class), focus moved to close; ArrowRight → `2 / 7 | tenant-admin-dashboard.jpg`; Escape closes and removes scroll lock; mobile swipe left (touchstart 300 → touchend 100) advances `1 / 22 → 2 / 22`; close button works; zero console errors.
- **Docs** (`/docs/roles-permissions`): all 6 role images loaded; click opens `docs-lightbox`, title `Administrator — Administration Overview`, counter `1 / 6`, image loaded, body scroll lock, focus close; ArrowRight → `2 / 6 | Global Manager — Finance, ledger and collections`; Escape closes; mobile swipe advances `1 / 6 → 2 / 6`; zero console errors.
- **Core:** ticket/bug-report screenshot viewer (`ticket-screenshot-modal`) verified accessible with keyboard support; bug-report draft screenshot preview opens the same modal; no fake/missing content images.
- Excluded logos, nav icons and decorative assets; underlying images are real product/platform screenshots; responsive scaling, focus trap, prev/next, close, Escape and touch swipe implemented in both Public and Docs lightboxes.

## 10. Legal site pages and URLs

Standalone project `legal/` → https://legal.oxyfit.org (repo `OxyFit/Legal`), independent from Core/Public, central `_domains.php`, matching visual language, max 10px radius, responsive, mobile nav, TOC, effective/last-updated dates (`2026-12-27`), version `1.0`, revision history, print styles, accessible headings/links, consistent header/footer, legal review status banner on all policy pages.

| Page | Local preview | Production URL |
|---|---|---|
| Legal home | `/legal/` | https://legal.oxyfit.org/ |
| Privacy Policy | `/legal/privacy` | https://legal.oxyfit.org/privacy |
| Terms & Conditions | `/legal/terms` | https://legal.oxyfit.org/terms |
| Cookie Policy | `/legal/cookies` | https://legal.oxyfit.org/cookies |
| Data Processing / Protection | `/legal/data-processing` | https://legal.oxyfit.org/data-processing |
| Subscription & Billing | `/legal/subscription-billing` | https://legal.oxyfit.org/subscription-billing |
| Refund & Cancellation | `/legal/refund-cancellation` | https://legal.oxyfit.org/refund-cancellation |
| Acceptable Use | `/legal/acceptable-use` | https://legal.oxyfit.org/acceptable-use |
| Security / Responsible Disclosure | `/legal/security` | https://legal.oxyfit.org/security |
| Contact / Legal Enquiries | `/legal/contact` | https://legal.oxyfit.org/contact |

Content adapts CONZEX GLOBAL PRIVATE LIMITED ownership/CIN/links accurately, avoids fabricated certifications/compliance commitments, and is marked **Draft for legal review — not yet approved for final publication** (manifest `reviewStatus`). `.htaccess` + router block markdown/manifest/content; crawl 11 pages/15 URLs, 0 issues at all viewports.

## 11. Database migration and data preservation

- All new migrations are additive/idempotent (`brandingConfigJson` on `institutions`, RBAC role migration, CRM migration, PT/BMI/forms/API/subscriptions tables/indexes, legacy `captcha_*` config cleanup only). No existing customer tables/permissions/history were blindly dropped; user access is preserved by mapping legacy role aliases to canonical roles, with retirement markers for custom roles.
- Permanent test `tests/test_migration_rbac.php` builds a legacy fixture with custom roles/role permissions, runs `includes/migrations.php`, and asserts migration to canonical roles, preservation of `brandingConfigJson`/column behaviour, idempotency and permission mapping — **26 passed, 0 failed**.
- Pre-change backup retained outside webroot: `/private/var/folders/1c/kn3qmd4j1x7cx8_s2z7wcd580000gn/T/opencode/oxyfit_pre_platform_20261226_220934/` (`oxyfit_project.tar.gz`, `oxyfit_manager.sqlite`, `oxyfit_git_20261226_220934.bundle`).
- Demo SQLite (`.../oxyfit_role_shots/demo.sqlite`) verified with six role accounts, branches, demo records (60 records/12 categories preserved), relational refs, dashboard outputs; schema 79 tables, no missing schema objects, zero orphans/duplicates. No DB-level foreign keys declared; application-level integrity enforced and documented as residual recommendation.
- Reversible: take verified DB + files backup, deploy code, run `/setup`/auto-migration; rollback by restoring backup or previous code (all migrations additive; older code tolerates added tables/columns) and invalidating sessions/refresh tokens as needed.

## 12. VAPT findings and remediation

Full details in `audit/vapt-report.md` (updated for final rebuild). Summary:
- **Fixed / verified:** broken access control & CRM role separation (including front desk CRM, hard deny Staff/Member), PT/BMI tenant/branch/member authorization and BP privacy, payment secrets encryption + webhook signature/return verification + idempotent completion, host-header/cross-tenant resolution, stored/reflected XSS escaping, session/CSRF/API token/refresh rotation/revocation, password reset enumeration/throttling/signed form token, upload/download safety, SSRF hardening, CSV formula injection, private file exposure blocks, SQLi review, debug/error disclosure, dependency audit (0 prod vulns in optional bridge), customer-facing role wording, Administrator vs platform-operator split, retired custom roles, invisible form-token abuse protection.
- **Residual operational/design:** no real payment sandbox/live credentials so payment processing is not claimed operational (refund automation manual); push/email/SMTP/bridge credentials and delivery not verified; DB-level FKs not declared; inline handler interpolation residual defense-in-depth; production TLS/HSTS/least-privilege DB/file permissions/backup monitoring must be applied; no production DNS/TLS/deploy verification yet.
- **Final scan:** no arithmetic question/captcha puzzle references remain in runtime code/templates; private paths (`config/`, `includes/`, `scripts/`, `tests/`, `backups/`, `audit/`, `whatsapp-bridge/`, `uploads/forms/`, `.md`, `.sqlite`, `db.json`, `schema.sql`, `seed.php`, `router.php`, `version.txt`, dotfiles) blocked by root `.htaccess` + `router.php`; public/docs/legal standalone `.htaccess` block partials/sources.

## 13. Tests run (final)

| Suite / check | Result |
|---|---|
| `php tests/run_tests.php` | **271 passed, 0 failed** |
| `php tests/test_hardening_regressions.php` | **128 passed, 0 failed** |
| `php tests/test_fitness_platform.php` | **29 passed, 0 failed** |
| `php tests/test_security_policy.php` | **16 passed, 0 failed** |
| `php tests/test_migration_rbac.php` | **26 passed, 0 failed** |
| PHP lint all changed PHP (`php -l`) | No syntax errors |
| `node --check app.js`, `public/assets/site.js`, docs/legal JS | Pass |
| Browser role login console/page errors (6 roles + root) | 0 |
| Public/docs/legal responsive+overflow+radius+broken-image audit (390/768/1440) | 0 problems |
| Core role views/sections audit (390/1440) | 0 functional problems |
| Host-header crawl (www/docs/legal/demo) | 26/35/11/1 pages, 0 broken/extension/JS issues |
| Lightbox desktop+keyboard+mobile swipe (Public/Docs) | Pass |
| Root institutions UI create/delete, Admin branch UI create/edit/delete, tax/branding/root-only 403 probes | Pass |
| `npm audit --omit=dev` in optional `whatsapp-bridge` | 0 vulnerabilities (previous run) |

## 14. Four repositories and verified commits

- https://github.com/OxyFit/Core — sanitized Core application (no `public/`, `legal/`, secrets or runtime DB; audit reports included and HTTP-blocked in app).
- https://github.com/OxyFit/WWW — standalone public website (`public/` incl. docs renderer, assets, screenshots, store badges).
- https://github.com/OxyFit/Docs — standalone documentation (`public/docs/` + `_domains.php`, role gallery included).
- https://github.com/OxyFit/Legal — standalone legal policy site (`legal/` + `_domains.php`).

Exact final commit hashes are reported in the final delivery response after pushing `main` to each repository (no force-push; no push to legacy origin).

## 15. Deployment instructions (cPanel/Hostinger/Apache/LiteSpeed)

1. **Backup first:** snapshot/export MySQL or copy SQLite/JSON DB and `config/`, `uploads/`, `backups/`; verify restore works.
2. **Build release archives:** `./scripts/package-release.sh` creates `oxyfit-core-2.0.0.zip`, `oxyfit-public-2.0.0.zip`, `oxyfit-docs-2.0.0.zip`, `oxyfit-legal-2.0.0.zip` (core excludes `public/`, `legal/`, tests, secrets; archives must not be web-served from docroot).
3. **Core (`oxyfit.app`, `*.oxyfit.app` tenant hosts, `demo.oxyfit.app`):** deploy `oxyfit-core` to app docroot, preserving `config/database.php`, `config/app_key.php`, `config/installed.lock`, `uploads/`, `backups/`; ensure `config/_domains.php` exists; set production env/config (`OXYFIT_ENV=production`, DB, strong root/admin bootstrap passwords, SMTP, etc.); keep `display_errors=0`; run `/setup` migration or CLI `php scripts/provision_accounts.php` as documented; verify host policy and tenant isolation.
4. **Public (`www.oxyfit.org`, bare apex 301 → www):** deploy `oxyfit-public` to its docroot; keep `.htaccess`; configure central env overrides only if domains differ; add verified store URLs when official listings exist; optional configured pricing makes calculator live, otherwise enquiry-led.
5. **Docs (`docs.oxyfit.org`):** deploy `oxyfit-docs` to docs docroot (standalone, no DB required); `.htaccess` blocks markdown/manifest/content; canonical host from `_domains.php`.
6. **Legal (`legal.oxyfit.org`):** deploy `oxyfit-legal` to legal docroot; `.htaccess` blocks sources; obtain legal review/approval, update manifest `reviewStatus`/dates/version when approved, then remove draft banner only after approval.
7. **DNS/TLS:** A/AAAA/CNAME records for `www`, apex, `docs`, `legal`, `oxyfit.app`, `*.oxyfit.app`, `demo.oxyfit.app`; AutoSSL/wildcard cert; Force HTTPS; HSTS at TLS layer; never point tenant subdomains to public site/docroot.
8. **Integrations:** approved pricing plans/rates/tax/currency/discounts; payment sandbox/live merchant credentials + webhook URLs/secrets tested end-to-end; SMTP/mailbox; optional push provider and WhatsApp bridge loopback-only; backup schedule/monitoring.
9. **Smoke tests:** login for six roles + root; branch/org/tax/branding scopes; root-only 403 checks; public pricing enquiry state; store badges unlinked until verified URLs; public/docs/legal link crawl; lightbox; forms with invisible tokens; payment sandbox checkout/webhook/return/duplicate/refund; verify private paths return 403/404.
10. **Rollback:** disable checkout if needed; restore pre-release files/DB backup; older code tolerates additive migrations or restore DB snapshot; invalidate sessions/refresh tokens; confirm login, host resolution, public/docs/legal and payment webhooks.

## 16. Remaining external / legal approval requirements

1. **Pricing:** approved plan rates, included branches, additional-branch rates, billing cycles/trials/add-ons, tax, currency, discounts; until configured, public page stays enquiry-led and checkout disabled (no invented rates).
2. **App store listings:** official Google Play and Apple App Store URLs/listing verification; badges stay unlinked until URLs supplied and verified (`OXYFIT_ANDROID_APP_URL`, `OXYFIT_IOS_APP_URL`).
3. **Payments:** real merchant/sandbox credentials, webhook registration, provider dashboard config and end-to-end sandbox/live verification; refund gateway automation remains unimplemented/manual until built and tested.
4. **Email/comms:** SMTP/mailbox credentials, real reset/system email and inbound email-to-ticket delivery test; push provider credentials/delivery verification; WhatsApp bridge deployment if required (non-public loopback).
5. **Legal review:** all nine legal policies + ownership/CIN wording require qualified legal review/approval before removing the draft banner or claiming publication compliance; CONZEX links are reference/ownership links only and must not be misrepresented.
6. **Infrastructure:** production DNS/TLS/HSTS, tenant host mappings, secrets outside git, least-privilege DB user, backup verification/monitoring, production smoke test/sign-off; no production deployment/credentials were available in this environment.
7. **Legacy repository retirement:** old `sumit-kumawat/oxyfit` repository awaits explicit confirmation before archiving/deletion; it was never pushed to with current work.
