# OxyFit Security Remediation Checklist

Companion to `docs/SECURITY_AUDIT_REPORT.md` (audit date 2027-01-01). Statuses: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **ACCEPTED RISK**, **NOT APPLICABLE**, **BLOCKED**. No finding in this list maps to a published CVE in OxyFit's own code; CWE identifiers are given instead. "Suite" means `tests/test_security_audit.php`; "regression" means `tests/run_all.sh` on SQLite, MySQL 8 and MariaDB 10.6.

## Findings

| ID | Priority | Finding (CWE) | Status | Fix | Verification |
|---|---|---|---|---|---|
| SEC-01 | High | Customer-tenant admins could read and change platform-wide pricing via `/api/root/pricing` (CWE-269, CWE-639) | FIXED AND VERIFIED | `oxyfitCanManagePlatformPricing()` limits to ROOT and `inst_default` accounts; client helper no longer trusts admin/manager roles | Suite (GET/PUT refused, config unchanged, platform admin allowed, `canManagePricing=false`); `run_tests` pricing assertions; mutation test (suite fails when the check is removed) |
| SEC-02 | High | Google sign-in bypassed TOTP MFA, geo policy and tenant host checks; callback issued a session directly (CWE-287, CWE-308) | FIXED AND VERIFIED | Callback stores a 60 s single-use hashed marker only; exchange and sign-up run `googleEnforceLoginPolicy` (status, tenant host, MFA challenge, geo) before `saveTokenInDb`; SPA completes the MFA step | Suite (session once, replay refused, MFA user gets `mfaRequired` with no token, TOTP completes, disabled user refused); `run_tests` Google tests. The SPA MFA prompt has no browser test (code review only) |
| SEC-03 | Medium | Password reset left refresh tokens valid (CWE-613) | FIXED AND VERIFIED | `/auth/reset-password` calls `revokeUserSessions` | Suite (old session and refresh token refused after reset) |
| SEC-04 | Medium | Session tokens stored in plaintext (CWE-312, CWE-522) | FIXED AND VERIFIED | Server stores `sha256:` keys (`oxyfitSessionKey`) in auth, revoke, branch switch, setup, Google/OIDC markers; `oxyfitMigrateHashSessionTokens` re-keys old rows | Suite (no raw tokens, legacy row migrated and still valid); manual check of 10 live sessions |
| SEC-05 | Medium | Login revealed account existence, disabled or locked state before password proof (CWE-204, CWE-203) | FIXED AND VERIFIED | Generic failure and throttle messages; disabled/retired checked after password; locked accounts still verify for timing; dummy hash for unknown users | Suite (same message for unknown/wrong/disabled-wrong; locked + correct password gets the same 429) |
| SEC-06 | Medium | Leftmost `X-Forwarded-For` trusted behind proxies: per-IP rate-limit bypass and audit IP spoofing (CWE-348) | FIXED AND VERIFIED | `getClientIp()` takes the rightmost hop that is not a trusted proxy (`OXYFIT_TRUSTED_PROXIES` or loopback) | Suite (5 cases: direct spoof, appended chain, trusted CDN chain, untrusted LAN peer, malformed hop) |
| SEC-07 | Medium | Tenant admins could read platform payment-gateway configuration (CWE-200, CWE-285) | FIXED AND VERIFIED | `GET /admin/payment-gateway` limited to ROOT and `inst_default` admins | Suite (tenant admin 403, platform admin 200) |
| SEC-08 | Medium | Production could silently fall back to SQLite when MySQL failed (CWE-636) | FIXED AND VERIFIED | `getDB()` refuses the fallback when `OXYFIT_ENV=production` or a DB password is set | Regression on all engines; code review of the guard |
| SEC-09 | Medium | HSTS `includeSubDomains` sent without verifying every subdomain (CWE-16) | FIXED AND VERIFIED | `max-age=31536000` only; `includeSubDomains` opt-in via `OXYFIT_HSTS_INCLUDE_SUBDOMAINS`; no preload | Suite (static check of `.htaccess` directives and `config/app.php`) |
| SEC-10 | Low | bcrypt password hashing; upgrade to Argon2id (CWE-916) | FIXED AND VERIFIED | `includes/password_hashing.php`; all hashing call sites use `oxyfitHashPassword`; `password_needs_rehash` upgrade on login | Suite (Argon2id after login, legacy bcrypt upgraded); `run_tests` |
| SEC-11 | Low | 429 responses lacked `Retry-After` (CWE-770 usability of control) | FIXED AND VERIFIED | `jsonError` sets `Retry-After` and `retryAfter` for 429 | Suite |
| SEC-12 | Low | Password-reset requests could flood one account from many IPs (CWE-799) | FIXED AND VERIFIED | Per-account cap 5/hour with generic response and audit entry | Suite (≤5 rows from 7 requests, identical messages) |
| SEC-13 | Low | Development router did not mirror `.htaccess` denials for data, archive, log and dot files and executable uploads (CWE-538) | FIXED AND VERIFIED | Extra deny patterns in `router.php` | Suite (25 sensitive paths); `run_tests` docs routing (404 behaviour preserved) |
| SEC-14 | Low | PHP session id not regenerated at login (CWE-384) | FIXED AND VERIFIED | `session_regenerate_id(true)` in `saveTokenInDb` when a PHP session is active | Code review; login flows in regression |
| SEC-15 | Informational | UPI payee name double-escaped (functional defect found during XSS review) | FIXED AND VERIFIED | Escape only at the `innerHTML` sink | Browser suites |
| SEC-20 | High | Historical default ROOT and administrator passwords in public Core history, commit `6b5492edc7` (fingerprints `912ba7aeefeb`, `7060c4640fd2`) (CWE-798, CWE-540) | IDENTIFIED — NOT FIXED | Owner action: rotate both passwords on every environment ever installed from that history and review sign-in audit logs. History rewrite and force-push need explicit authorisation and do not remove existing clones | History scan of all five repositories; CI keeps a non-blocking history scan |
| SEC-21 | High | MFA was optional for ROOT and administrators; `rootMfaRequired` had no effect until TOTP was enrolled (CWE-308) | FIXED AND VERIFIED | Mandatory enrolment for ROOT, tenant administrators and global managers outside local development; server-side enrolment gate; disable refused while mandatory; CLI recovery `scripts/reset_mfa.php` | `tests/test_mfa_enforcement.php` 32/32 on SQLite, MySQL 8, MariaDB 10.6 |
| SEC-22 | Medium | CSP `script-src 'unsafe-inline'` (about 610 inline handlers, 11 inline scripts) and bearer token in Web Storage, so an XSS could read the session (CWE-1021, CWE-922) | IDENTIFIED — NOT FIXED | Move handlers to `addEventListener`, nonce remaining inline scripts, drop `'unsafe-inline'`; move the SPA to cookie-only auth. No `'unsafe-eval'` was added | Handler count by source scan; XSS sink review found no exploitable sink today |
| SEC-23 | Low | Rate limiter fails open on database errors (CWE-636) | IDENTIFIED — NOT FIXED | Deliberate availability trade-off; database outage already alerts. Optional: fail closed for login/reset only | Code review |
| SEC-24 | Low | Reset-request timing differs for existing vs unknown accounts (CWE-208) | IDENTIFIED — NOT FIXED | Queue the email asynchronously or pad response time | Code review |
| SEC-25 | Low | Login timing residual for accounts still on bcrypt (0.175 s vs 0.115 s locally) (CWE-208) | IDENTIFIED — NOT FIXED | Converges as hashes upgrade to Argon2id; optional forced reset of dormant accounts | Manual timing measurement |
| SEC-26 | Informational | OIDC sign-in delegates MFA to the identity provider | IDENTIFIED — NOT FIXED | Document requirement: IdP must enforce MFA for OxyFit admins | Code review |
| SEC-27 | Informational | Google Tag Manager third-party script on public website surfaces | IDENTIFIED — NOT FIXED | Business decision; app CSP blocks it; consent defaults denied | Code review, GTM suites |
| SEC-28 | Informational | Front desk can run the tenant-scoped CRM automation scan via the `enquiries:edit` fallback | IDENTIFIED — NOT FIXED | Optional dedicated permission | Live probe |
| SEC-29 | Medium | Production MySQL grants unknown; runtime user likely holds DDL for request-time migrations (CWE-250) | BLOCKED | Needs operator access and approval. Apply report section 16: DML-only runtime user with `OXYFIT_SKIP_AUTO_MIGRATIONS=1`, separate migration user | Not verifiable locally |
| SEC-30 | Medium | SMTP password pending rotation before production (earlier item) | BLOCKED | Owner rotates in the mail host, then updates ROOT → Notifications & Alerts → SMTP | Not verifiable locally |
| SEC-31 | — | Live verification on www.oxyfit.org, www.oxyfit.app, demo.oxyfit.app, *.oxyfit.app, docs.oxyfit.org, legal.oxyfit.org (TLS, headers, exposed paths, LiteSpeed behaviour) | BLOCKED | Requires authorisation for non-destructive checks against production | — |

## Control areas confirmed without new findings

| Area | Status | Evidence |
|---|---|---|
| SQL injection | NOT APPLICABLE (no finding) | Bound parameters throughout, allowlisted identifiers; static check 0 findings |
| CSRF | FIXED AND VERIFIED (existing control) | Suite: missing, mismatched and echoed-bearer requests refused; valid token accepted |
| CORS | FIXED AND VERIFIED (existing control) | Suite: foreign, look-alike and null origins get no ACAO |
| Tenant/branch isolation, IDOR | FIXED AND VERIFIED (existing control) | Suite cross-tenant and spoofing checks; `test_role_matrix`, `test_branch_scope`, `test_enterprise_vapt` |
| Error disclosure | FIXED AND VERIFIED (existing control) | Suite: no leaks across 3,750+ responses, no 5xx |
| Uploads/downloads | FIXED AND VERIFIED (existing control) | Code review; existing upload tests |
| Payment trust and webhooks | FIXED AND VERIFIED (existing control) | HMAC + claim tables; existing payment/refund suites |
| Deserialisation, command injection, LFI/RFI, SSTI, open redirect | NOT APPLICABLE (no finding) | Static checks; manual redirect probes |
| Dependencies | FIXED AND VERIFIED | `npm audit` 0 vulnerabilities; CI gate |
| Secrets in working trees | FIXED AND VERIFIED | Secret scan: 0 real secrets in all five repositories |
| CI security gates | FIXED — VERIFICATION PENDING | Workflow added; first GitHub Actions run happens after push |

## Acceptance criteria

| Criterion | Met |
|---|---|
| Admin/ROOT routes enforced on the server | Yes (suite) |
| No tenant can read or change another tenant's or the platform's data | Yes for tested surfaces (suite, role and branch suites) |
| Strong password storage, no enumeration, safe lockout, session revocation | Yes (suite) |
| MFA for privileged accounts | **Mandatory** outside local development (SEC-21) |
| No secrets in current source; historical exposure documented with rotation steps | Yes (SEC-20 needs owner rotation) |
| Security headers, CORS and CSRF verified | Yes; CSP still needs `'unsafe-inline'` removal (SEC-22) |
| Automated security tests in the regression and CI | Yes |
| Full regression on SQLite, MySQL and MariaDB | Yes: 2,558 / 2,170 / 2,170 passed, 0 failed; 490 browser checks passed |
| No production system, data or configuration changed | Yes |
