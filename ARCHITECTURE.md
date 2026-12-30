# OxyFit System Architecture

## Overview
OxyFit is a multi-tenant fitness and business management SaaS for gyms, fitness studios, martial arts academies and sports academies. It is built with a PHP backend API router, a MySQL/MariaDB or SQLite data access layer, a vanilla JS single-page application shell, and separate standalone public website, documentation and legal policy projects.

## Core System Architecture

```
+-----------------------------------------------------------------------+
|                           CLIENT BROWSER                              |
|   Index.php SPA Shell | App.js Router & View Engines | Styles.css      |
+-----------------------------------+-----------------------------------+
                                    | HTTP / JSON API
                                    v
+-----------------------------------------------------------------------+
|                            PHP API ROUTER                             |
|                    (api/router.php & includes/*)                      |
+-----------------------------------+-----------------------------------+
                                    | PDO DB Access Layer
                                    v
+-----------------------------------------------------------------------+
|                          MYSQL DATABASE                               |
|         Tables: users, students, attendance, financials,              |
|   expenses, staff_salaries, pending_admissions, belt_exams, etc.      |
+-----------------------------------------------------------------------+
```

---

## Data Schema & Entities

- **`institutions` & `branches`**: Multi-tenant organisation and branch records, branding, feature/module flags, payment configuration.
- **`users`**: RBAC user credentials (six assignable canonical roles: `admin`, `global_manager`, `branch_manager`, `staff`, `front_desk`, `member`; internal reserved platform operator `root`), password hashes, MFA state, branch scoping, `linkedStudentId`, and OIDC binding (`oauthIssuer`, `oauthSubject`). Legacy stored role names are normalised to the canonical roles during migration and raw deprecated role keys are rejected by staff APIs.
- **`students`**: Student athlete directory, belt ranks, contact information, tuition plan, and attendance history.
- **`attendance`**: Daily check-in timestamps, mat hours, and attendance statuses (`present`, `absent`).
- **`financials`**: Tuition fee payments, invoice records, payment methods, and financial ledger data.
- **`payment_orders` & `partial_payment_requests`**: Gateway payment orders (amount/currency verification, idempotent completion) and member partial-payment approvals.
- **`expenses`**: Operational expenditures, equipment purchases, and vendor payments.
- **`staff_salaries`**: Salary payroll generation and direct bank transfer records.
- **`pending_admissions`**: Public online athlete admission applications and verification statuses (`pending`, `approved`, `rejected`).
- **`belt_exams`**: Online belt rank examination candidacy applications and promotion status (`pending`, `approved`, `rejected`).
- **`enquiries` & `enquiry_activities`**: CRM enquiries and follow-up activity log.
- **`sessions`**: Bearer token session authentication records.
- **`rbac_policies` & `custom_roles`**: Granular per-role permission policies plus tenant-scoped configurable custom roles (`custom_*` keys) clamped to their canonical base-role ceiling, with assignment/history tables (`custom_role_history`, `user_role_history`) and audit logging.
- **`email_logs` & `notifications`**: System activity notifications, automated email dispatches, and delivery logs.
- **`config`**: Dynamic system configuration settings, branding, secrets and module flags.

---

## Role-Based Access Control (RBAC) & Navigation Architecture

### Roles, Scope & Permission Enforcement
- **ROOT (`root`, internal reserved role)**: Platform owner; manages platform-level configuration, institutions, versions, OIDC, security policy, tax/payment platform settings and full backups. It is never assignable through customer staff APIs, displays as `ROOT`, and is excluded from customer-facing documents/public pages.
- **Administrator (`admin`)**: Manages the organisation, branches, staff, members, configuration, subscriptions and permissions. Cannot access platform-operator-only settings.
- **Global Manager (`global_manager`)**: Manages authorised organisation-wide operations, assigned branches, reports, staff and members.
- **Branch Manager (`branch_manager`)**: Manages only assigned branches, their staff, members, reports and branch settings.
- **Staff (`staff`)**: Accesses assigned modules and member activities/records; includes trainer capability for assigned Personal Training and BMI work.
- **Front Desk (`front_desk`)**: Handles reception, member registration/check-in, attendance, enquiries/CRM and permitted member information.
- **Member (`member`)**: Member portal only — own profile, membership and payments, assigned trainers/plans, own attendance and fitness records, permitted forms and notifications.
- **Canonical permissions and scope**: `includes/auth.php` centralises roles, legacy aliases and permission policies. Non-platform callers cannot edit their own permissions, modify `admin`/`global_manager` targets, or grant permissions they do not hold; saves are clamped to the caller's ceiling. Configured active custom roles are supported within base-role ceilings; legacy unconfigured custom roles are retired, legacy aliases normalise to canonical roles, and raw deprecated role keys (such as `branch_admin`) are rejected with `400`.
- **Tenant/branch isolation**: Routes require tenant/branch ownership. Non-admin `/api/db` payloads are projected/redacted by permission (no staff email/phone/salary/permissions without `users:view`; institutions redacted of bank/UPI/tax/payment secrets; branches hidden unless platform operator/Administrator/`settings:view|configure`; secret config values masked; `local_dev_*` keys stripped).
- **Sidebar/UI gating**: Navigation links and modules render based on role, granular permissions, and `TAB_MODULES`/`isModuleEnabled` module flags; server-side permission checks remain authoritative. Member portal uses a dedicated member sidebar and member-only APIs.

### Routing & Navigation Engine
- **`switchTab(tabId, pushHistory)`**: Toggles view container visibility, updates URL state (`#tabId`), and triggers non-blocking view renderers.
- **`updateSidebarNavHighlight(tabId, adminSec)`**: Computes active menu item highlighting dynamically based on active tab and user role, maintaining a single active link with `aria-current="page"`.
- **`setupBrowserHistoryNavigation()`**: Handles browser `popstate` and `hashchange` events to ensure immediate navigation without page reloads.
- **Responsive navigation**: Desktop sidebar collapses below mobile breakpoints; mobile bottom nav and drawers share the same permission/module visibility rules; open modals adapt to 12px radius and stacked focus handling.

---

## Security & Hardening Architecture

- **Authentication**: Password policy (`includes/security_policy.php`) with bcrypt hashing, login throttling, session idle/max lifetimes, TOTP MFA support, CSRF double-submit cookie + header (`verifyCsrfRequest`), and same-origin scheme+host+effective-port validation (`oxyfitRequestOriginMatches`). CORS reflects same-origin or `OXYFIT_ALLOWED_ORIGINS`; trusted proxies for HTTPS/X-Forwarded-* are loopback-only unless `OXYFIT_TRUSTED_PROXIES` is set.
- **OIDC / Google Sign-In**: `includes/services/oidc.php` performs fail-closed verification (RS256 signature, HTTPS-only JWKS, issuer/audience/exp/nbf/nonce/`email_verified`), binds accounts by `(oauthIssuer, oauthSubject)`, links verified emails only for non-platform-operator users, never signs in/links the platform operator account, and provisions new OIDC users as pending members.
- **Member portal & payments**: Member routes (`/api/member/*`) require the member role and resolve the payer only from explicit `users.linkedStudentId` within the same institution. `includes/services/payments.php` creates provider orders, verifies authoritative API amount/currency/transaction IDs, and completes orders idempotently in a transaction (rejecting mismatch/failed verification); partial-payment approvals expire.
- **Secrets & privacy**: `oxyfitEncryptSecret` encrypts stored SMTP/WhatsApp/provider secrets via `OXYFIT_APP_KEY` or generated `config/app_key.php`; API responses mask secrets; backup exports redact password/token/secret columns via `oxyfitRedactBackupRow`; email HTML is sanitized and client previews use sandboxed iframes; uploads are validated via normalized document lists.
- **Installer & setup**: `setup.php` enforces setup-session CSRF for privileged POST actions, requires an installed platform-operator session for post-install privileged actions, fails loudly if bootstrap credentials/lock cannot be written, and escapes dynamic output.
- **Database layer**: PDO MySQL/MariaDB or SQLite with `CREATE TABLE IF NOT EXISTS` + additive column checks (`includes/migrations.php`); nested transactions use savepoints (`includes/db.php`). No destructive migrations in this release; new nullable `users.oauthIssuer`/`users.oauthSubject` columns preserve existing rows.
- **Frontend safety**: Inline-handler interpolation uses `escHtmlJs`/`escHtml`, row actions use JSON `data-rec-actions`, and a shared modal/lightbox stack enforces focus trapping/restoration, Escape/backdrop closing, `aria-modal`, and topmost-only dismissal.

---

## Testing & Verification Architecture

- **`tests/run_tests.php`**: Main HTTP integration/security suite (auth, RBAC, branch isolation, ledger, attendance, applications, exports, OIDC/payment/config routes, clean URLs, CORS/public-site exceptions).
- **`tests/test_hardening_regressions.php`**: Focused regression suite for installer guards, `/api/db` redaction/projections, RBAC escalation ceilings, member linked-payer enforcement, attendance/email/ID-card privacy, admission/belt-exam validation, workflow ownership, WhatsApp masking, backup redaction, form-token/reset ambiguity, CORS origin matching, transaction savepoints, OIDC fail-closed linking/provisioning, and payment completion invariants.
- **`tests/test_security_policy.php`** and **`tests/test_fitness_platform.php`**: Password policy/MFA/hash and platform/category/schema checks.
- All suites use isolated temporary SQLite databases and local built-in PHP servers; they never touch local or production data.

---

## Resilience & Network Fetch Engine

- **`fetchWithRetry(url, options, retries, delay)`**:
  - Enforces a 15-second timeout via `AbortController`.
  - Performs 2 retries with exponential backoff on network failure.
  - Resolves cleanly to `{ data, error }` to prevent UI freezes or white/blank screens.

---

## Auto-Versioning System

- **`version.txt`**: Saved at repository root, tracks current version (starting at `1.0.0`).
- **`scripts/bump-version.js`**: Node.js script implementing segment rolling increments:
  - `1.0.0` → `1.0.1` ... → `1.0.9` → `1.1.0` ... → `1.1.9` → `1.2.0`.
- **`config/app.php`**: Reads `version.txt` dynamically to define `APP_VERSION`.
- **UI Header/Footer**: Displays `APP_VERSION` dynamically on login screens, navigation headers, and footers.


## Domain architecture

`public/_domains.php` (copied into packaged projects as `config/_domains.php`, `docs/_domains.php` and `legal/_domains.php`) is the single source of truth for OxyFit URLs and host classification:

- **Public website**: `https://www.oxyfit.org` (`www.oxyfit.app`, bare `oxyfit.org` and HTTP requests redirect here). Pages cover product overview, features, services, FAQ, about, contact, demo booking, pricing and the public Bug Tracker, with Product/Services mega menus, a Company dropdown (About, FAQ, Contact, Bug Tracker) and a Contact Us header CTA. Subscription pricing is dynamic and platform-controlled (enquiry-led until approved rates are configured); legal policies live on the standalone Legal site.
- **Documentation**: `https://docs.oxyfit.org` only (legacy docs hosts and cross-host `/docs` links redirect there; docs hosts reject app/API/public entry points with 421).
- **Legal**: `https://legal.oxyfit.org` only — standalone OxyFit-specific policy pages. Public/docs policy links point here; legal hosts reject app/API/public entry points with 421 and redirect HTTP to HTTPS.
- **SaaS / tenants / mobile**: `https://oxyfit.app`, `https://<tenant>.oxyfit.app` (including `demo.oxyfit.app`) and custom tenant domains. Host resolution is strict, sessions are tenant-bound, and mobile clients read `https://oxyfit.app/api/public/mobile-config` instead of hardcoding a tenant or the public website.
- **Public forms**: `/api/public/contact` validates and stores demo/contact leads in the tenant CRM; `/api/public/bug-report` validates signed form token/honeypot/rate-limit and stores private reports in `public_bug_reports`, separate from internal `bug_reports`.

### Project repositories and deployment boundaries

- `https://github.com/OxyFit/Core` — SaaS application (`oxyfit-core` release), deployed to `oxyfit.app` and tenant hosts.
- `https://github.com/OxyFit/WWW` — public website (`oxyfit-public` release), deployed to `www.oxyfit.org`.
- `https://github.com/OxyFit/Docs` — documentation portal (`oxyfit-docs` release), deployed to `docs.oxyfit.org`.
- `https://github.com/OxyFit/Legal` — legal policy site (`oxyfit-legal` release), deployed to `legal.oxyfit.org`.

The public, docs and legal projects never duplicate the Core application; the demo at `demo.oxyfit.app` runs the actual Core application with an isolated demo tenant and data set.
