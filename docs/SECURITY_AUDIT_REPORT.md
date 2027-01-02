# OxyFit Security Audit Report

**Audit date:** 2027-01-01
**Scope:** OxyFit Core (this repository), WWW (`public/`), Docs (`public/docs/`), Legal (`legal/`) and Branding, as published at github.com/OxyFit/{Core,WWW,Docs,Legal,Branding}. Each product remains independently deployable.
**Environment:** local development only. PHP 8.6 CLI and built-in server, `php:8.1-apache` in Docker for `.htaccess` verification, throwaway SQLite databases, disposable MySQL 8 and MariaDB 10.6 containers, synthetic accounts and data. **No production host, DNS record, credential, database or data was accessed, tested or changed.**
**Companion documents:** `docs/SECURITY_REMEDIATION_CHECKLIST.md` (status of every finding), `docs/SECURITY_API_INVENTORY.md` (per-endpoint observed access matrix).

This report does not claim OxyFit is free of vulnerabilities. It records what was examined, what was found, what was fixed and how each fix was verified, and what remains open.

---

## 1. Executive summary

The platform already had a solid baseline: prepared statements throughout, server-side session/tenant resolution, double-submit CSRF, HMAC-verified and idempotent payment webhooks, upload type checking, a generic error handler and restrictive security headers. The audit still found and fixed several real weaknesses:

| ID | Severity | Finding | Status |
|---|---|---|---|
| SEC-01 | **High** | Any customer-tenant administrator could read and change the platform-wide pricing (`GET/PUT /api/root/pricing`), which drives the public website and checkout for every tenant (vertical + cross-tenant escalation). | Fixed and verified |
| SEC-02 | **High** | Google sign-in bypassed TOTP MFA, the geo-location sign-in policy and the tenant host check; the OAuth callback created a full session before any policy ran. | Fixed and verified |
| SEC-03 | Medium | Password reset did not revoke refresh tokens, so a stolen refresh token survived a reset. | Fixed and verified |
| SEC-04 | Medium | Session tokens were stored in plaintext in the `sessions` table; a database or backup read gave usable sessions. | Fixed and verified |
| SEC-05 | Medium | Login responses revealed whether an account exists, is disabled or is locked, before the password was checked. | Fixed and verified |
| SEC-06 | Medium | `getClientIp()` trusted the leftmost `X-Forwarded-For` entry behind a proxy, so clients could spoof their IP to evade every per-IP rate limit and falsify audit IPs. | Fixed and verified |
| SEC-07 | Medium | Customer-tenant administrators could read the platform payment-gateway configuration. | Fixed and verified |
| SEC-08 | Medium | In `auto` mode a MySQL outage silently switched production to a local SQLite file. | Fixed and verified |
| SEC-09 | Medium | HSTS sent `includeSubDomains` without verification of every subdomain. | Fixed and verified |
| SEC-10 | Low | Passwords used bcrypt; now Argon2id with transparent upgrade on login. | Fixed and verified |

Open items that need an owner decision or operator action (details in sections 4, 6, 12 and the checklist):

- **SEC-20 (High):** two historical default passwords (ROOT and platform administrator) are in the public Core Git history (commit `6b5492edc7`, value fingerprints `912ba7aeefeb`, `7060c4640fd2`). Removing them from the latest commit does not make them safe. Any deployment that ever used them must rotate; a history rewrite needs your authorisation.
- **SEC-21 (High) — FIXED AND VERIFIED on 2027-01-02:** MFA was optional for ROOT and administrators. Enrolment is now mandatory for privileged accounts outside local development (section 6a).
- **SEC-34 to SEC-39 (Core 2.4.0–2.4.1, 2027-01-02):**
  - The setup wizard no longer collects the ROOT password.
  - New MySQL/MariaDB installations use a least-privilege application database account.
  - Clean reset enforces the password policy.
  - The theme cookie is allow-listed.
  - Parallel SQLite sign-ins no longer fail.
  - Static caching on the local router.

  Details are in section 6c.
- **SEC-22 (Medium):** the application CSP still allows `'unsafe-inline'` scripts (about 610 inline handlers), and the bearer token is kept in Web Storage, so any future XSS would be able to read the session.

Verification: a new live-HTTP security suite (`tests/test_security_audit.php`, 50 checks over 3,750+ requests) and the full regression, all passing: SQLite 2,558, MySQL 8 2,170 and MariaDB 10.6 2,170 checks with 0 failures, plus 490 browser checks (section 20).

## 2. Scope, method and limitations

**Method.** Source review of every PHP entry point, route file, include and the SPA; automated secret, static and dependency scanning; a live role/route matrix against a real server; targeted manual probes for each OWASP Top 10 category; fixes with regression tests; three-engine regression. Tests map to OWASP ASVS 4.0.3 chapters V1–V14 (section 20).

**Hosts in scope and what was done:**

| Host | Product | Tested |
|---|---|---|
| `www.oxyfit.app`, `demo.oxyfit.app`, `*.oxyfit.app` | Core (tenant resolution by host) | Locally with Host headers; not against production |
| `www.oxyfit.org` | WWW | Locally (`public/`), not production |
| `docs.oxyfit.org` | Docs | Locally (`public/docs`), not production |
| `legal.oxyfit.org` | Legal | Locally (`legal/`), not production |

**Limitations.** No production or staging system was probed (not authorised). TLS, DNS, WHM/cPanel, LiteSpeed configuration, firewall, real SMTP/payment/OIDC providers and the live MySQL grants were not observable. LiteSpeed reads `.htaccess` like Apache; the rules were verified under Apache 2.4 (`php:8.1-apache`), not LiteSpeed itself. Automated scanners can miss issues; absence of a scanner finding is not treated as proof of absence.

## 3. Architecture and attack surface

- **Core:** native PHP with PDO (SQLite, MySQL 8, MariaDB 10.6). Front controller `api/router.php` dispatches to `api/routes/*.php`; `index.php` renders the SPA shell; `app.js` is the client. `setup.php` is the one-time installer; `auth_google.php` handles OAuth; `api/cron.php` runs schedulers.
- **Identity:** `users` (role, institution, branches), `sessions` (hashed server-side session keys), `password_resets`, `rate_limits`. Built-in ROOT and platform administrator belong to the platform institution `inst_default`; customer tenants (for example `demo`) are separate institutions resolved from the session, never from the request.
- **Surface:** 469 discovered API routes (inventory in `docs/SECURITY_API_INVENTORY.md`): 23 public (form token, health/version, pricing, public forms, contact, enquiry, unsubscribe, MFA completion), signed callbacks (payments, messaging, `/alerts/ingest`), and authenticated routes gated by role, permission, feature flag, branch and ownership.
- **Other surfaces:** WWW/Docs/Legal are static-first PHP sites with small form endpoints; `whatsapp-bridge/` is a separate Node service (not web-served; denied by `.htaccess`).

## 4. Secrets management

**Working-tree scan** (`tools/security/secret_scan.py`, 14 rules: private keys, cloud/API tokens, Stripe/Razorpay live keys, JWTs, URL credentials, secret-named literal assignments): Core, WWW, Docs, Legal and Branding working trees contain **no secrets**. The 113 matches in Core are synthetic passwords in `tests/` (allowlisted by path with a reason; `tests/` is not deployed).

**History scan** (every blob in every commit of all five repositories):

| Repository | Commits | Findings |
|---|---|---|
| Core | 32 | 2: commit `6b5492edc7`, `includes/provisioning.php`, literal default passwords for ROOT (`912ba7aeefeb`) and platform administrator (`7060c4640fd2`) |
| WWW | 16 | 0 |
| Docs | 15 | 0 |
| Legal | 9 | 0 |
| Branding | 4 | 0 |

Values are identified by the first 12 hex characters of their SHA-256 only; they are not reproduced anywhere in this report.

**Secret inventory (names and locations only, no values):**

| Secret | Where it lives at runtime | Rotation |
|---|---|---|
| Database password (`DB_PASS`) | `config/database.php` or environment (git-ignored) | Change in MySQL, update config, restart PHP |
| Application encryption key | `config/app_key.php` (generated at install, git-ignored) | Re-encrypt stored secrets first (SMTP, gateway, OIDC); do not rotate blindly |
| ROOT / administrator passwords | `users.password` (Argon2id) | ROOT → My Account → Change password; revokes all sessions |
| SMTP password | `smtp_profiles`/alert SMTP config, encrypted with the app key | ROOT → Notifications & Alerts → SMTP (requires ROOT password). **Pending rotation before production (earlier item).** |
| Payment gateway keys and webhook secrets (Razorpay/Stripe/PhonePe/Cashfree) | Gateway config, encrypted | Rotate in provider dashboard, then update ROOT → Payment gateway |
| Google OAuth client secret, OIDC client secret | Config, encrypted | Rotate in Google Cloud / IdP, update settings |
| Alert ingestion HMAC secrets (per product and environment) | ROOT alert settings + each product's config | Generate new secret, update product, then retire the old |
| WhatsApp bridge session | `whatsapp-bridge/sessions/` (git-ignored) | Log out device, re-pair |
| Bootstrap credentials file | `.bootstrap_credentials.json` (session-scoped download, denied by web server) | Deleted after install |

**Environment separation:** `OXYFIT_ENV` distinguishes production/test; demo data lives in its own institution; tests use throwaway databases and synthetic env passwords; `getDB()` now refuses the SQLite fallback in production (SEC-08).

**SEC-20 rotation procedure (owner action):** (1) For every environment ever installed from a commit containing the defaults, sign in as ROOT and change the ROOT and administrator passwords; this revokes their sessions. (2) Review `audit_logs` for sign-ins by those accounts from unknown IPs. (3) Optionally rewrite Core history to remove the blob and force-push; this needs explicit authorisation, coordination with every clone and does not remove copies already fetched, so rotation is the real fix.

## 5. Admin and ROOT route security

- Every ROOT route calls `requireRoot()` on the server; destructive ROOT operations (deployment, restore, backups, SMTP/credentials, alert secrets, security policy) call `requireRootStepUp()`, which needs the ROOT password within a 15-minute window. Route obscurity, menus and `robots.txt` are not relied on.
- Live test: 11 ROOT-only endpoints refuse tenant administrator, global manager, front desk and member (401/403) and answer ROOT; admin-only data endpoints refuse members and front desk; tenant administrators cannot raise their own plan limits, grant ROOT, or let front desk promote itself.
- **SEC-01 fixed:** `oxyfitCanManagePlatformPricing()` now allows only ROOT and accounts of `inst_default`; the client helper no longer falls back to admin/manager roles.
- **SEC-07 fixed:** `GET /admin/payment-gateway` restricted to ROOT and platform administrators.
- Lockout: ROOT locks after 5 failures for 30 minutes, others after 10 for 15 minutes; temporary only (no attacker-triggered permanent lockout). All admin actions write `audit_logs`.
- **SEC-21 fixed:** MFA is mandatory for ROOT and administrators outside local development (section 6a).

## 6. Authentication and session management

| Control | Implementation | Verified |
|---|---|---|
| Password hashing | Argon2id (`memory_cost` 64 MiB, `time_cost` 4, 1 thread; bcrypt cost 12 fallback) in `includes/password_hashing.php`; `password_needs_rehash` upgrades legacy bcrypt on next login | Suite: legacy bcrypt upgraded on login |
| No enumeration | Unknown user, wrong password, disabled and locked accounts all return the same message before the password is proven; unknown users run a dummy hash verification to equalise timing | Suite + manual timing (residual below) |
| Lockout / throttle | Per-account and per-IP DB-backed limits; 429 with `Retry-After` header and `retryAfter` field; correct password refused while locked | Suite |
| Reset tokens | 256-bit random, stored as SHA-256, single use, 1-hour TTL, earlier tokens invalidated; reset link host from configuration or allowlist (no host-header injection); per-IP (10/5 min) and per-account (5/hour) caps with a generic response | Suite |
| Revocation | Logout deletes the server session; password change and reset revoke all sessions **and refresh tokens** (SEC-03); disabling an account blocks existing sessions immediately | Suite |
| Session storage | Server stores `sha256:` keys only (SEC-04); existing rows migrated in place without signing users out | Suite |
| Cookies | `oxyfit_session` HttpOnly, SameSite=Strict, Secure on HTTPS; CSRF cookie readable by JS by design (double submit) | Suite |
| Expiry | 15-minute sliding idle timeout, 12-hour absolute lifetime | Observed live (idle expiry returned `reason: inactivity`) |
| Regeneration | New random token on every login; PHP session id regenerated when a PHP session is active | Code review |
| Google sign-in | Callback stores only a 60-second single-use marker; `/auth/google/exchange` and sign-up enforce account status, tenant host, TOTP MFA and geo policy before issuing a session (SEC-02) | Suite: replay refused, MFA required, disabled refused |

**Residuals:** login timing for an existing account with a legacy bcrypt hash is measurably slower than for an unknown user (0.175 s vs 0.115 s locally) until all hashes are upgraded (SEC-25, Low). Reset-request handling for an existing account does more work (email) than for an unknown one (SEC-24, Low). OIDC sign-in delegates MFA to the identity provider (SEC-26, Informational).

## 6a. Follow-up findings (2027-01-02)

### SEC-21 — Mandatory MFA for privileged accounts
- **Status:** FIXED AND VERIFIED
- **Problem:** ROOT, tenant administrators and global managers could work with a password only unless they had chosen to enrol TOTP, and `rootMfaRequired` had no effect on an account that had never enrolled.
- **Root cause:** the policy was checked only at the TOTP step of sign-in, which is skipped when no secret exists.
- **Files:** `includes/security_policy.php`, `includes/auth.php`, `api/router.php`, `api/routes/core.php`, `api/routes/comms_admin.php`, `scripts/reset_mfa.php` (new), `app.js`, `index.php`, `tests/test_mfa_enforcement.php` (new).
- **Implementation:**
  - New policy `privilegedMfaRequired` next to `rootMfaRequired`. Both default to on unless `OXYFIT_ENV` is test, CI or development (or the host is detected as local development); production, staging and live always default to on. ROOT can still change either setting under Security policy.
  - A privileged account without MFA can sign in, but every API call except MFA enrolment, sign-out, session check and CSRF/form tokens is refused with 403 `mfa_enrolment_required` until enrolment finishes. The gate runs on the server in `getCurrentUser`, so hiding screens is not relied on.
  - The SPA opens a compulsory enrolment dialog (password → secret key and `otpauth://` link → 6-digit code). Enabling MFA revokes every other session of that account. Members are refused.
  - MFA cannot be switched off for an account while it is mandatory (403), and setup cannot silently replace an existing secret (409).
  - Lost device: `php scripts/reset_mfa.php --username=… [--institution=…] --reason="…"` — shell access only (refuses HTTP), clears the secret, revokes sessions and writes an `mfa_reset_recovery` audit entry; the account must enrol again at next sign-in.
  - Every enrolment, enable, disable and recovery is audited; password checks during setup are rate limited (10 per 15 minutes).
- **Tests:** `tests/test_mfa_enforcement.php`, 32 checks on SQLite, MySQL 8 and MariaDB 10.6: default policy by environment; unenrolled ROOT and tenant admin are refused on data routes but can reach enrolment; a member cannot enrol; wrong password and wrong code refused; enable revokes other sessions; a second setup is 409; disable refused while mandatory; after enrolment sign-in requires the code; staff without privilege are unaffected; the recovery script refuses HTTP and resets, revokes and audits from the CLI.
- **Limitations:** enrolment shows the secret as text and an `otpauth://` link, not a QR image. Whoever holds a privileged password before the owner enrols can enrol first — inherent to first-time enrolment, mitigated by the audit trail, session revocation and the recovery script. A public demo host must switch `privilegedMfaRequired` off deliberately if it shares privileged demo logins. The SPA enrolment dialog was verified by code review and API tests, not a dedicated browser test.

### SEC-27 — Customer invoice changes ignored branch scope
- **Status:** FIXED AND VERIFIED — void, adjust, adjustment approve/reject and cancel now apply the same branch check as recording a payment, and an adjustment must belong to the invoice in the URL. Details and tests: `docs/WORKFLOW_INTEGRATION_REPORT.md` (WF-09).

### SEC-28 — Enquiry conversion race and PT overbooking
- **Status:** FIXED AND VERIFIED — concurrent requests could create duplicate admissions or members from one enquiry, or overdraw a PT package. Both are now claimed atomically inside a transaction (WF-02, WF-03, WF-10).

### SEC-29 — Timezone values were not validated
- **Status:** FIXED AND VERIFIED — tenant, branch and user timezones are checked against the IANA list on every write path (settings, business category, branches, `POST /account/timezone`); invalid input is refused with 400/422 before anything is stored. Covered by `tests/test_timezones.php` (28 checks). Validation errors are returned through `oxyfitPublicErrorMessage`, which the static "no raw exception message" check enforces.

### SEC-30 — SQLite open-cursor lock
- **Status:** FIXED AND VERIFIED for PT scheduling; IDENTIFIED — NOT FIXED elsewhere
- **Problem:** an open single-row statement kept an SQLite read snapshot alive, so a later `BEGIN IMMEDIATE` failed instantly with "database is locked" (HTTP 500) under concurrency.
- **Impact:** availability only, on SQLite (development and test engine). MySQL and MariaDB, the production engines, are not affected. Other routes with the same pattern have not been audited.

## 6b. Deep clean pass (Core 2.3.0)

### SEC-31 — DNS lookup with no timeout on a request path
- **Status:** FIXED AND VERIFIED
- **Problem:** `getSiteBrandingConfig()` re-validated the footer, support, privacy and terms links with `isSafeExternalHttpUrl()` every time a branded email was rendered. That function calls `dns_get_record(DNS_AAAA)`, which has no timeout. When the resolver stalled, a PT booking's notification email exceeded PHP's 30-second limit and returned HTTP 500 after the booking had already committed. `test_workflow_integration.php` reproduced this on the unchanged 2.2.0 code as well.
- **Impact:** availability. A stalled resolver could turn successful requests that send a branded email into 500s, inviting retries.
- **Root cause:** SSRF validation, which is only needed for URLs the server fetches, was applied with live DNS to links the server never fetches.
- **Implementation:**
  - `isSafeExternalHttpUrl($url, $requireHttps, $resolveDns = true)` and `sanitizeConfigUrl(..., $resolveDns = true)` can skip DNS resolution. Only the four render-time link checks in `getSiteBrandingConfig()` pass `false`. Those values were fully validated, with DNS, when saved, and they are only ever rendered as `href`s.
  - With DNS skipped, the URL syntax, the scheme, `localhost`, `.local` and private, loopback, reserved or metadata IP literals are still refused.
  - Every other caller (saving branding, logos and assets, OIDC, WhatsApp, webhooks, uploads by URL) keeps full DNS checks.
  - Resolution is also cached per host for the rest of the request, so one request no longer repeats the same lookups.
- **Tests:**
  - `test_hardening_regressions.php`: without DNS, `127.0.0.1`, `10.0.0.5`, `169.254.169.254`, `[::1]`, `localhost`, `*.local`, `javascript:` and `ftp:` are rejected, https is still enforced when required, and `sanitizeConfigUrl` drops script and private-IP URLs;
  - `test_workflow_integration.php`: 42 passed, 0 failed (previously 40/2);
  - `run_tests.php`: the existing SSRF assertions pass.

### SEC-32 — Read-only database integrity tool
- **Status:** FIXED AND VERIFIED
- **Control:** `tools/db/integrity_report.php` is CLI-only: it returns 404 outside the command line, and `tools/` is denied by `.htaccess`.
  - SQLite files open with the read-only flag plus `PRAGMA query_only`; MySQL/MariaDB runs inside a `READ ONLY` transaction that is rolled back.
  - Output lists row IDs and counts only, never row contents.
  - Credentials come from the `DB_*` environment variables, never from arguments.
- **Tests:** `test_db_integrity.php` confirms the report changes no table and the CLI leaves the database file byte-identical.

### SEC-33 — UI reported success for refused server actions
- **Status:** FIXED AND VERIFIED
- **Problem:** six actions showed success without checking `res.ok`, including the ROOT institution-context switch, which changed the client's context even when the API refused. The server was always authoritative, so no authorization was bypassed, but the UI misrepresented refused actions. Details: `docs/DEEP_CLEAN_REPORT.md` DC-04.

## 6c. Installation, authentication and performance pass (Core 2.4.0–2.4.1)

### SEC-34 — The setup wizard collected the platform ROOT password
- **Status:** FIXED AND VERIFIED
- **Problem:** a tenant installer chose, and therefore knew, the platform owner's password.
- **Root cause:** ROOT provisioning and tenant installation were a single step.
- **Fix:**
  - ROOT comes from the protected `OXYFIT_ROOT_PASSWORD` environment value, or is generated. It must be changed at first sign-in either way.
  - A password taken from the environment is never repeated in the credentials download.
  - Password validation was not weakened, and no universal password exists.
  - Details: `docs/INSTALLATION_AND_AUTHENTICATION_REPORT.md`, AUTH-01.
- **Tests:** `test_setup_wizard_e2e.php` (33/0), `test_setup_install.php` (66/0), `setup_wizard_browser.mjs`.

### SEC-35 — The application connected with the database administrator account
- **Status:** FIXED AND VERIFIED for new MySQL/MariaDB installations. IDENTIFIED — NOT FIXED for existing installations and for the setup repair paths.
- **Problem:** the installer stored whatever account was typed, often the database administrator, so every request ran with server-wide privileges.
- **Fix:**
  - The installer creates, verifies and stores a dedicated `oxyfit_app_…` account with privileges on the OxyFit database only.
  - The typed administrator account is never written to `config/database.php`.
  - Details: `docs/DATABASE_PRESERVATION_REPORT.md`, DBP-04.
- **Tests:** `test_db_accounts.php` and `test_setup_mysql_account.php` on MySQL 8 and MariaDB 10.6. They check that the account cannot read `mysql.user`, create databases or create users.
- **Residual risk:**
  - The account holds `CREATE, ALTER, INDEX, DROP` because request-time migrations need them. This is broader than the runtime-only grants recommended in section 16.
  - Operators who want the strict split can set `OXYFIT_SKIP_AUTO_MIGRATIONS=1` and run migrations with a separate account.
  - The setup repair paths still save the typed account.

### SEC-36 — Clean reset accepted weak supplied passwords
- **Status:** FIXED AND VERIFIED
- **Problem:** the deployment clean reset accepted any ROOT or administrator password of 8 or more characters.
- **Root cause:** the reset path checked only the length and never called the password policy.
- **Fix:** supplied passwords now go through the full password policy.
- **Tests:** `test_deployment_engine.php` (249/0).

### SEC-37 — Theme cookie is ignored (light-only interface)
- **Status:** FIXED AND VERIFIED
- **Control:**
  - `index.php` renders a fixed `<html class="light" data-theme="light">` and never reads `oxyfit_theme`; the theme cookie, theme controls, dark stylesheet and OS-preference switching are removed.
  - No cookie value can alter the rendered theme or be reflected into the page, and the Content Security Policy is unchanged.
- **Tests:** `test_dark_theme.php` sends stored Light/Dark/System and hostile cookie values and confirms the page stays light, loads no dark stylesheet and never reflects the value.

### SEC-38 — Availability: SQLite "database is locked" under parallel sign-ins
- **Status:** FIXED AND VERIFIED
- **Problem:** parallel sign-ins returned HTTP 500 with "database is locked". This completes SEC-30, which fixed the same fault for PT scheduling only.
- **Root cause:** unfinished single-row statements kept a stale snapshot.
- **Fix:**
  - Single-row statements now release their cursor after the row is read, for every query on SQLite connections.
  - Request-time migrations are serialised with a lock. The lock file `<database>.migrate.lock` sits beside the database, which the `.htaccess` rules already deny, and is listed in `.gitignore`.
- **Impact:** SQLite only. MySQL and MariaDB are unaffected.
- **Tests:** `test_sqlite_concurrency.php` (11/0); 200 of 200 parallel sign-ins succeeded (previously 80 of 80 failed).

### SEC-39 — Static file caching
- **Status:** FIXED AND VERIFIED
- **Control:**
  - The local development router (`router.php`) now caches static files.
  - Caching applies only to static file types: CSS, JavaScript, images and fonts.
  - The router's deny rules (configuration, includes, private upload folders, the database and its lock file) run before the caching block, so denied paths are still refused.
  - Only URLs carrying the build's `?v=` parameter are marked `immutable`. Everything else, including public uploads such as logos, is `no-cache` and revalidated by `ETag`, so a replaced file is never served stale.
  - PHP responses and API JSON are not affected by this change, so no tenant data can end up in a shared cache.
  - Production hosts apply their own static caching through LiteSpeed/Apache; this router is for local development.
- **Tests:** `run_tests.php`; the page-load benchmark (`docs/PERFORMANCE_REPORT.md`, PERF-01).

## 7. Authorization, RBAC, tenant and branch isolation

- Institution and branch always come from the server session (`getCurrentUser`, `oxyfitEffectiveBranchScope`); request-supplied `institutionId`, `X-Institution-Id`, `X-Branch-Id` and body role/permission fields are ignored or validated against the caller's scope.
- Live tests (synthetic second tenant): GET/PUT/DELETE/lose on another tenant's enquiry, GET of its financial record and receipt PDF, CRM lead detail and PATCH all return 403/404 for the demo administrator, global manager and front desk, and the record is unchanged. Spoofed tenant/branch headers never change the tenant context or reveal the other tenant's members. A body `institutionId` on create is ignored. Members see only their own attendance and receive no other members, staff or finance rows in `/db`.
- Existing suites (`test_role_matrix`, `test_branch_scope`, `test_enterprise_vapt`, `test_global_search`) cover branch isolation, custom roles and search scoping on all three engines.
- Informational (SEC-28): front desk can trigger the tenant-scoped, idempotent CRM automation scan through the `enquiries:edit` fallback.

## 8. Injection, XSS, CSRF and related classes

| Class | Result |
|---|---|
| SQL injection | All values bound via PDO; every dynamic identifier (sort columns, table names in exports) is allowlisted. Static check for superglobals in SQL: 0 findings. |
| XSS | Server templates escape with `$esc`/`htmlspecialchars`; Markdown renderers escape before formatting; the SPA uses `escapeHtml` at `innerHTML` sinks (heuristic scan of `app.js` found no unescaped user data sink). A double-escaping defect in the UPI payee name was corrected. |
| CSRF | Double-submit cookie/header on every cookie-authenticated mutation; non-hex or mismatched tokens refused; Bearer requests exempt unless the bearer repeats the cookie; unauthenticated cross-origin mutations refused. Verified live. |
| IDOR | Section 7. |
| SSRF | Outbound calls go only to configured provider endpoints (payment, SMTP, WhatsApp bridge, OIDC discovery set by ROOT); no user-supplied URL fetches. |
| Path traversal / LFI / RFI | No include of request data (static check); file downloads resolve IDs to stored paths; release upload validates archive entries. |
| Deserialisation | No `unserialize` of untrusted data (static check); JSON only. |
| Open redirect | OAuth and login redirects use fixed or validated same-origin targets. |
| Command injection | Three `shell_exec`/`exec` uses (cron self-update, deployment, backup verification) take no request input; each is allowlisted with a reason. |
| SSTI | No template engine evaluates user input; email templates substitute escaped variables and refuse credential variables. |
| Clickjacking | `X-Frame-Options: SAMEORIGIN` and `frame-ancestors 'self'`. |
| Host-header injection / cache poisoning | Reset and email links use configured base URL or allowlisted host; API responses `no-store`. |
| Race conditions | Payment/webhook claim tables, unique indexes and the concurrency suite (14 checks) guard double-processing. |

## 9. API security

- Inventory: `docs/SECURITY_API_INVENTORY.md` lists all 469 routes with the status each role received. The security suite fails if any non-allowlisted route answers an anonymous caller, any route returns 5xx for empty/probe input, or any response contains stack traces, SQL errors, file paths, password hashes or session keys.
- Webhooks: HMAC verified with `hash_equals`; timestamp and nonce replay protection for alert ingestion; webhook claim tables make processing idempotent.
- Payments: an order is marked paid only from a verified server-side callback or provider API verification, never from a browser redirect.
- Errors: generic 500 with details logged server-side; PDO messages masked by `oxyfitPublicErrorMessage`.

## 10. Rate limiting

DB-backed fixed-window limiter (works on shared hosting; no Redis dependency). Limits include login per account and per IP (300/5 min per IP), MFA, form tokens, public forms, password reset (per IP and per account), bug reports, contact, pricing quotes and search. Responses are 429 with `Retry-After`. **SEC-06** fixed the client-IP derivation: behind a proxy the client address is now the rightmost `X-Forwarded-For` entry that is not a trusted proxy (`OXYFIT_TRUSTED_PROXIES` or loopback), so client-supplied entries cannot rotate the limiter key. **SEC-23 (Low, open):** the limiter fails open if the database errors, chosen so an outage does not lock everyone out; the database outage itself raises an alert.

## 11. CORS

Only the application's own origin receives `Access-Control-Allow-Origin` with credentials. Verified live: foreign, look-alike (`oxyfit.app.evil.example`), `null` and cross-product origins (`www.oxyfit.org`) get no CORS headers on authenticated endpoints; preflight from foreign origins gets no allow-origin.

| Origin | Authenticated API | Public form endpoints |
|---|---|---|
| Same origin | Allowed with credentials | Allowed |
| Other OxyFit product sites | No ACAO | Product-website requests accepted by design for public forms only |
| Any other / `null` | No ACAO | Mutation refused (403) |

## 12. Security headers and CSP

All pages: `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy`, CSP with `default-src 'self'`, `object-src 'none'`, `base-uri 'self'`, `frame-ancestors 'self'`, no `'unsafe-eval'`. API: `Cache-Control: no-store`.

**HSTS (SEC-09):** `max-age=31536000` on HTTPS only; `includeSubDomains` is opt-in via `OXYFIT_HSTS_INCLUDE_SUBDOMAINS` after every subdomain is confirmed on TLS; no `preload`.

**SEC-22 (Medium, open):** `script-src` still contains `'unsafe-inline'` because of about 610 inline event handlers (389 in `index.php`, 174 in `app.js` templates, 33 in `setup.php`) and about 11 inline scripts. It was not removed because doing so would break the application; adding `'unsafe-eval'` or widening the policy was not done either. Plan: move handlers to delegated `addEventListener` bindings module by module, add per-request nonces for the remaining inline scripts, then drop `'unsafe-inline'`. Related: the bearer token is kept in `localStorage`/`sessionStorage` for the SPA's API calls, so an XSS could read it; moving the SPA to cookie-only authentication removes that exposure.

## 13. Debug mode and information disclosure

`display_errors` is off in every entry point; errors go to the server log and the alerting spool. Public `system-info`, `health`, `version` and `mobile-config` return no paths, versions of server software, or configuration secrets. The route matrix found no leaks in 3,750+ responses.

## 14. Dependencies and supply chain

- `npm audit`: 0 vulnerabilities in `tools/frontend` and `whatsapp-bridge`.
- Vendored browser libraries: jsQR 1.4.0, html2canvas 1.4.1, html2pdf.js 0.14.0, Tailwind 3.4.19 (build-time). No known CVEs affecting the used functionality were identified at the audit date; they are pinned and should be reviewed on each release.
- No Composer dependencies. PHP lint passes for every tracked PHP file on PHP 8.1 (Docker) and 8.6.
- The only third-party script is Google Tag Manager on the public website surfaces (SEC-27, Informational); the application CSP does not allow it.

## 15. Exposed files and server configuration

`.htaccess` denies configuration, includes, scripts, tests, tools, backups, logs, SQL/SQLite, archives, dotfiles, Markdown sources, upload execution and private upload folders. Verified under Apache 2.4 with `AllowOverride All`: every sensitive path returned 403/404. The PHP built-in development router now mirrors the extension and upload-execution denials (docs and legal sources still return 404 from their handlers). The security suite checks 25 sensitive paths on every run.

## 16. Database least privilege

Recommended production grants (requires operator action; production grants were not visible):

- **Runtime user:** `SELECT, INSERT, UPDATE, DELETE` on the OxyFit schema only; no `FILE`, `SUPER`, `GRANT`, `DROP` or access to other schemas.
- **Migration user:** adds `CREATE, ALTER, INDEX, REFERENCES` (and `DROP` only if a reviewed migration needs it), used by the deployment engine.
- Set `OXYFIT_SKIP_AUTO_MIGRATIONS=1` for the runtime user so request-time migrations never need DDL; run migrations during deployment with the migration user.
- Bind MySQL to localhost/private network; separate users per environment; never reuse the production user for demo or tests.

## 17. Uploads and downloads

Magic-byte and `finfo` MIME checks, size limits, random server-side names, no SVG, storage in denied directories, downloads only through authorised routes with tenant checks and `Content-Disposition`. The only multipart upload on the web surface is the ROOT release package (step-up required, archive entries validated).

## 18. Security logging and alerting

`audit_logs` (written from 234 call sites in the route files) record security-relevant events such as sign-ins and failures, lockouts, reset requests, role and permission changes, ROOT operations and audit-log exports, with user, institution and IP (the IP can no longer be spoofed, SEC-06). Secrets, passwords and tokens are never logged. The alert engine raises incidents for failed sign-in bursts, webhook signature failures, 5xx, fatal errors, database outages, job failures and missed heartbeats, with deduplication and escalation to configured recipients.

## 19. Git and CI security

New `.github/workflows/security.yml` (push to main, pull requests, weekly, manual): working-tree secret scan, PHP lint on 8.1 and 8.4, static security checks (`tools/security/static_checks.py`, 0 open findings, 4 allowlisted with reasons), `npm audit --audit-level=high` for both Node projects — all blocking — plus a non-blocking history secret scan that keeps SEC-20 visible until it is resolved. `.gitignore` covers config secrets, databases, backups, sessions and uploads. No history was rewritten and nothing was force-pushed.

## 20. Testing and verification

**New suite:** `tests/test_security_audit.php` runs a real server against an isolated database with the synthetic demo tenant and a synthetic second tenant.

| ASVS chapter / OWASP Top 10 | Checks |
|---|---|
| V2 Authentication / A07 | Argon2id storage and legacy upgrade, no enumeration (unknown, wrong, disabled), lockout 429 + Retry-After, correct password refused while locked, temporary lock, reset single use + revocation + per-account cap + generic responses, Google exchange replay/MFA/disabled |
| V3 Session / A07 | Hashed session storage, legacy migration, HttpOnly/SameSite cookie, logout, disabled account sessions |
| V4 Access control / A01 | 3,750+ request role/route matrix, anonymous allowlist, ROOT-only and admin-only refusal, pricing/gateway/plan/role escalation, cross-tenant IDOR, header and body tenant spoofing, member data scoping |
| V5 Validation / A03 | No 5xx for empty/probe input on any route; CSRF refusal and acceptance |
| V7 Errors / A05 | No stack traces, SQL, paths, hashes or session keys in any response |
| V13 API / V14 Config / A05 | CORS matrix, CSP/XFO/nosniff, `no-store`, HSTS scope, 25 sensitive paths, client-IP derivation |

The suite was checked against a deliberately reintroduced SEC-01 defect: it failed two checks, as intended, and passed again once the fix was restored.

**Follow-up (2027-01-02, release 2.2.0):** with `test_mfa_enforcement.php`, `test_workflow_integration.php` and `test_timezones.php` added, the full regression is SQLite 33 suites / 2,743 checks, MySQL 8 and MariaDB 10.6 28 suites / 2,321 checks each, all with 0 failures, plus 728 browser checks (`docs/TEST_RESULTS.md`, section 0-impl). The table below is the original audit run.

**Regression (full `tests/run_all.sh`):**

| Engine | Result |
|---|---|
| SQLite | 28 suites, 2,558 passed, 0 failed |
| MySQL 8.0 (disposable container) | 24 suites, 2,170 passed, 0 failed (4 SQLite-fixture suites skipped by design) |
| MariaDB 10.6.28 (disposable container) | 24 suites, 2,170 passed, 0 failed (same 4 skipped) |
| Browser (headless Chrome): `test_navigation_ui`, `browser_smoke`, `test_branch_ui`, `alerts_browser_smoke` | 490 passed, 0 failed |

Not covered by an automated browser test: the SPA's Google-MFA prompt (`promptGoogleMfa`). The server side of that flow is covered by the suite; the UI step was verified by code review only. The desktop `ui_audit.mjs` layout sweep was not rerun because this audit changed no layout.

During the SQLite run `run_tests.php` caught a behaviour change introduced by this audit: the development router answered `/docs/manifest.php` with 403 instead of the expected 404. The redundant rule was removed (the docs and legal handlers already return 404 for sources) and the suite passed 378/378.

## 21. Deployment safety and residual risk

**Deploy notes (no production deployment was performed):**

1. Back up the database and files (ROOT → Backups or the deployment engine's pre-deploy snapshot).
2. Deploy Core; the first request runs one data migration that re-keys existing session rows to SHA-256 (users stay signed in). No table or column changes. Password hashes upgrade to Argon2id gradually on each successful login; no bulk rewrite.
3. If Core runs behind a CDN or a proxy that is not on the same host, set `OXYFIT_TRUSTED_PROXIES` to its addresses; otherwise rate limits key on the proxy.
4. Keep HSTS without `includeSubDomains` until every `*.oxyfit.app` and `*.oxyfit.org` host serves valid TLS; then set `OXYFIT_HSTS_INCLUDE_SUBDOMAINS=1`.
5. Rollback: restore the previous release; the hashed session keys remain valid for the new code only, so a rollback signs users out once. Argon2id hashes verify under the old code (PHP `password_verify` supports both).

**MFA roll-out (SEC-21):** after deploying, every ROOT, tenant administrator and global manager without MFA is asked to enrol at the next sign-in and can do nothing else until they finish. Tell them beforehand and make sure each has an authenticator app. Keep shell access available for `scripts/reset_mfa.php` in case someone loses their device.

**Residual risk (owner decisions):** SEC-20 rotation and optional history rewrite, SEC-22 CSP/token storage refactor, SEC-23 fail-open limiter, SEC-24/25 timing residuals, production grant review (section 16), SMTP password rotation, and live verification on production hosts once authorised.
