# OxyFit v2.0.0 Delivery, Verification & Rollback

**Release date:** 2026-12-27  
**Baseline commit:** `e3cf265` on `main` (all v2.0.0 changes applied on top of this baseline).  
**Repositories:** sanitized release repos prepared under `/private/var/folders/1c/kn3qmd4j1x7cx8_s2z7wcd580000gn/T/opencode/oxyfit_repos/{core,public,docs}`; legacy `sumit-kumawat/oxyfit` repository left untouched pending explicit confirmation.

## Files changed (high level)
- **Core backend:** `api/router.php` (host policy, CSRF, versioning, auth gate, rate limits), `api/routes/core.php` (native auth refresh/revoke/device), `api/routes/public.php` (webhooks/returns, mobile-config white-label, forms/pricing public routes, password reset), `api/routes/platform_modules.php` (forms builder/submissions/analytics/versioning/uploads, pricing/subscriptions, PT, BMI, exports), `api/routes/crm.php`, `includes/auth.php` (CRM hard RBAC, PT/BMI role helpers, sessions/MFA), `includes/functions.php` (CSRF/rate limit/SSRF/upload/CSV helpers), `includes/migrations.php` (idempotent schema/migrations/performance indexes), `includes/services/crm.php`, `includes/services/payments.php` (encrypted secrets/webhook verification/order completion), `includes/services/oidc.php` (OIDC endpoint HTTPS/SSRF validation), `schema.sql`, `config/app.php`, `form.php`, `router.php`, `.htaccess`.
- **Frontend app:** `app.js` (CRM restrictions, forms builder UI with pages/repeatable/conditional/theme/preview/submissions/analytics/versions, pricing/subscriptions UI, PT/BMI UI/analytics/exports, native API/white-label aware UI, Platform admin labels, escaping fixes), `index.php` (nav/labels/customer-facing role labels).
- **Public site/docs:** `public/` pages (`index.php`, `product.php`, `pricing.php`, `support.php`, `login.php`, `_layout.php`, `_domains.php`), `public/assets/site.js` (accessible lightbox), `public/assets/site.css`, recaptured sanitized screenshots `platform-admin-dashboard.jpg`, `platform-pricing.jpg`, `platform-security.jpg` (old `root-*.jpg` removed), `public/docs/index.php`, `public/docs/manifest.php` (version history/current version selector), updated docs topics + new `api-native-readiness.md`, `white-label-mobile.md`.
- **Tests:** `tests/run_tests.php` (expanded role/isolation/feature assertions), `tests/test_hardening_regressions.php`.
- **Internal audit reports:** `audit/` (`vapt-report.md`, `payment-audit.md`, `schema-review.md`, `delivery-2.0.0.md`); HTTP-blocked by `audit/.htaccess`, root `.htaccess` and `router.php`.

## Migrations / backups
- Additive/idempotent migrations only; no destructive drops. New migration marker `migration_crm_manager_only_v1` and role CRM migration; schema inspection on migrated copy passes (`missingTables=[]`, `missingColumns=[]`, `needsMigration=false`, 79 tables, integrity ok, 0 orphans/duplicates).
- Pre-change backup: `/private/var/folders/1c/kn3qmd4j1x7cx8_s2z7wcd580000gn/T/opencode/oxyfit_pre_platform_20261226_220934/` (`oxyfit_project.tar.gz`, `oxyfit_manager.sqlite`, `oxyfit_git_20261226_220934.bundle`).

## Role verification results
Automated regression coverage in `tests/run_tests.php` (271 passed) and hardening suite (128 passed) includes:
- **ADMIN / Global Manager:** CRM allowed (server + UI); PT/BMI manage; forms builder; pricing/subscription management per permissions; tenant isolation.
- **Branch Manager:** CRM allowed within own branch; PT/BMI branch-scoped; cross-branch/tenant denied.
- **Trainer (instructor):** no CRM; only assigned members/own PT sessions/plans/profiles/availability; assigned member BMI only; self-assignment/cross-trainer denied.
- **Staff/receptionist & Viewer:** no CRM; PT/BMI management denied; member limited access denied appropriately.
- **Member:** no CRM; own limited profile/BMI/goals/downloads; sees only assigned trainer limited profile/programme/feedback; BP hidden; self-record forced `source=member`, inherits assigned trainer, cannot record BP; cross-member/tenant denied.
- **ROOT/internal platform:** retained internal platform console permissions; hidden from public website/docs/screenshots/customer labels.

## Feature verification
- **BMI lifetime analytics:** permanent chronological records with full measurement fields, validated formulas/conversions, unit precision, source/device/recorded-by/assigned-trainer, monthly/quarterly/yearly comparisons, charts, compositions, comparison, filters, timeline, summaries, exports/print, member own record/edit per policy/goals/downloads/trainer comments, immutable audit history, adult vs child/adolescent interpretation and screening-not-diagnosis disclaimers, empty/loading/error states. Regression suite passed.
- **Advanced forms:** all field types incl. consent/terms/signature/page breaks/conditional/repeatable, drag/drop & duplicate/delete/edit, validation/helper/required, conditional logic, page navigation, desktop/mobile preview, theme controls, draft/publish/unpublish, version history, submissions search/filter/export, notifications/analytics; public availability rules (schedule/timezone, lifetime until closed/unpublished, max submissions, one-per-member, optional auth, tenant/branch restricting, auto closure, clear closed/expired messages, backend timestamp validation); builder restricted to ADMIN/Global Manager + explicitly authorised roles (ROOT hidden from customer docs). Regression suite passed.
- **Pricing/subscriptions:** central platform plans/base price/included branches/additional branch rate/billing frequency/trial/add-ons/tax/currency/effective dates/active-inactive/history/discounts; calculator uses central quote endpoint; backend validates price/quantity/discount/tax; tenant subscriptions immutable snapshots + additive audited adjustments; no invented prices (configuration required). Regression suite passed.
- **Native API readiness:** stable `/api/v1` versioning, `X-OxyFit-Api-Version`/`X-OxyFit-Request-Id`, token auth + rotating hashed refresh tokens + revocation reuse detection, RBAC, tenant/branch scoping, consistent JSON errors, validation errors, rate limits, audit logging, pagination/filtering, secure file downloads, device registration, push capability metadata, backward compatibility; no secrets/ROOT credentials in apps. Docs topics added. Actual native apps/store builds are not claimed until real builds/signing/store verification.
- **White-label config:** server-side host-resolved branding (app name/icon/splash/colours/logo/typography/tenant ID/config/API env/deep links/push/privacy/terms/store metadata) in `/api/public/mobile-config`; no query-param tenant switching; store links verified only when real URLs configured. iOS store link remains hidden/unverified until valid App Store URL supplied.
- **Public site/design system:** OxyFit red `#DA092D` + slate `#0F172B`, consistent typography/logo/buttons/forms/cards/tables/modals/lightboxes/nav/titles/breadcrumbs/tabs/dropdowns/notifications/empty/loading/error/breakpoints; public nav removed Login, primary CTA **Live Demo** → `https://demo.oxyfit.app` with white background/red border/text and hover/focus/responsive states; tenant/demo hosts never redirect to public site or demo login incorrectly. Product screenshot lightbox: every product overview screenshot opens accessible lightbox with title, prev/next, close, Escape/keyboard, mobile swipe, aspect ratio, focus/scroll lock, accessible labels/alt; homepage hero screenshot also lightbox-enabled.
- **Email privacy:** public contact only `enquiry@oxyfit.org`; `notify@`/`support@`/`noreply@` absent from public pages/source/metadata/screenshots/docs; central internal sender config (`config/_domains.php`) and reply-to/routing verified by tests/crawl.
- **Docs versioning:** manifest contains `currentVersion` `2.0.0`, versions history; docs index shows `Current · v2.0.0`, release/version history table columns (version/date/status/type/summary/features/improvements/fixes/security/breaking changes/migrations/compatibility), version selector if multiple, no fabricated releases/dates, no internal ROOT references. Existing docs test expects 33 topics and passes.

## Tests run at release
- `php tests/run_tests.php` → **271 passed, 0 failed**
- `php tests/test_fitness_platform.php` → **29 passed, 0 failed**
- `php tests/test_security_policy.php` → **16 passed, 0 failed**
- `php tests/test_hardening_regressions.php` → **128 passed, 0 failed** (test-only PHP session ini warnings in CLI output; assertions pass)
- `php -l` on key backend files → no syntax errors
- `node --check app.js`, `node --check public/assets/site.js` → pass
- `npm audit --omit=dev` in `whatsapp-bridge` → 0 vulnerabilities
- Public crawl 15 pages / docs crawl 33 topics → 0 issues (no internal emails/ROOT/Login CTA; Live Demo present); docs index version markers present.

## External configuration still required before production claims
- Approved pricing plans/rates/tax/currency/discounts (no invented values); configure in platform pricing before enabling public checkout.
- Payment gateway sandbox/live credentials, webhook secrets/URLs, provider dashboard webhook setup and sandbox transaction verification; refunds remain manual/provider-dashboard until automation implemented/tested.
- Real iOS App Store URL (and Android Play URL if applicable) for verified store links; do not claim native apps exist before build/signing/store verification.
- SMTP/mailbox credentials for real password reset/system email delivery and inbound email-to-ticket mailbox config/test.
- Push provider credentials and delivery verification; device registration/push readiness is capability only until verified.
- Production tenant domains/subdomains (`cus1.oxyfit.app`, `abc.oxyfit.app`, `demo.oxyfit.app`), DNS, TLS/HSTS, demo-host credentials/hint configuration; platform/tenant secrets in `config/` outside git.
- Cron secret/update automation (optional) and backup schedule/monitoring.

## Deployment checklist (cPanel/Hostinger/Apache/LiteSpeed)
1. Take verified backup of files + database.
2. Deploy core app via `oxyfit-core-2.0.0.zip` (or git pull on app host) keeping `config/database.php`, `config/app_key.php`, `config/installed.lock`, uploads/backups intact. Ensure `config/_domains.php` is present.
3. Deploy `oxyfit-public-2.0.0.zip` contents to public website docroot and `oxyfit-docs-2.0.0.zip` to docs host root (with `_domains.php`).
4. Ensure `.htaccess` files active (root/public/docs) and `audit/`, `tests/`, `config/`, `includes/` inaccessible over HTTP. For Nginx replicate blocking/try-files rules and pass Host header.
5. Run `/setup` migration or allow auto-migration; verify `inspectSchemaAgainstCodebase()` clean and DB integrity/backup first. Configure cron if needed.
6. Configure tenant host mappings and external integrations listed above; run smoke tests for login, roles, tenant isolation, checkout in sandbox, webhook/return, email, forms, BMI/PT, downloads, public/docs pages.
7. Confirm `display_errors=0`, TLS/HSTS, backups, logs/monitoring.

## Rollback procedure
1. Put site into maintenance/disable checkout if needed (pricing `checkoutEnabled`/gateway config).
2. Restore files from pre-release archive/zip and database from pre-change SQLite/MySQL backup; configuration files that were not changed remain.
3. Run previous version schema/migration compatibility check (migrations are additive; older code tolerates added tables/columns) or restore DB snapshot for clean rollback.
4. Invalidate sessions/refresh tokens if security rollback needed (`sessions`/`api_refresh_tokens` cleanup) and notify administrators.
5. Verify login, tenant host resolution, public site/docs, and payment/webhook endpoints after rollback.
