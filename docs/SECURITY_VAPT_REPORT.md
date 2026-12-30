# Security Review and VAPT Report (Enterprise Scope)

**Review date:** 2026-12-30  
**Scope:** New/changed enterprise modules — CRM ownership/handover/automation, PT confirmation and finance, payroll, customer invoices, custom roles, geolocation, dashboards, audit explorer, login system-info, plus route/service/RBAC integration and existing security regression suites.  
**Method:** Manual source review, negative/boundary tests, isolated SQLite VAPT suite (`tests/test_enterprise_vapt.php`, 95 assertions), service-layer direct invocation tests, HTTP smoke probes and headless Chrome runtime smoke.

Detailed findings table: `audit/enterprise/17-vapt-findings-remediation.md`. Prior platform findings remain in `audit/vapt-report.md`.

## 1. Status

No known **open critical or high** findings remain in the reviewed enterprise implementation. All automated suites (including prior security/hardening suites) pass.

## 2. Findings identified and remediated

| ID | Severity | Area | Finding | Remediation / verification |
|---|---|---|---|---|
| E-01 | High | PT finance / financial manipulation | Settlement generation accepted caller-supplied `sessionRate`/`commissionPct` overrides, enabling non-admin inflation of trainer payouts. | Approved active `pt_trainer_rates` are authoritative. Non-root/Administrator overrides rejected `403`; root/admin overrides clamped and audited (`pt_settlements:rate_override_used`). VAPT asserts Global Manager rejection and Admin override + audit. |
| E-02 | High | Geolocation consent | Revoked consent could be bypassed via legacy `user_geo_assignments.consentGivenAt` fallback. | Consent ledger is authoritative once rows exist; only active `revokedAt IS NULL` consent counts. VAPT asserts revoked → denied then re-grant works. |
| E-03 | High | Service-layer access control | Financial mutations (customer invoice create/payment/email; PT invoice/payment/refund/adjust/settlement; payroll profile/period/adjustment/calc/approve/lock/payslip) relied on route checks only. | Service-level permission guards added (`oxyfitInvoiceCan`, `oxyfitPtFinCan`, `oxyfitPayrollCanManage`) throwing `403`. VAPT invokes services directly to verify denial. |
| E-04 | Medium | Permission matrix mismatch | Legacy `financials` grants could imply customer-invoice access; payment route permission wording differed. | Customer invoices require dedicated `customer_invoices` permission (except root/admin/global manager); payment requires `edit` or `approve`; PDF requires `download` or `print`. Matrix aligned and tested. |
| E-05 | Medium | CRM approval IDOR/role bypass | `oxyfitCrmApproveHandover()` lacked service-level manager-role and lead branch-access checks. | Manager authority (root/admin/global_manager/branch_manager) + branch access enforced; invalid decision rejected; rejection preserves owner. VAPT verifies non-manager `403`. |
| E-06 | Medium | CRM data exposure | Handover ownership snapshots lacked branch scoping; duplicate lookup could reveal out-of-scope branches. | Scope helpers applied to snapshot queries and duplicate filtering. VAPT verifies branch-scoped lists and cross-tenant denial. |
| E-07 | Medium | PT refunds/adjustments bounds | Refund/adjustment lacked consistent transaction/row lock and cancelled-invoice checks. | Reworked with transaction/`FOR UPDATE`, cancelled rejection, paid/refund and unpaid/balance bounds; issued lines immutable. VAPT tests bounds/cancelled payment. |
| E-08 | Medium | Settlement lifecycle | Approve/reopen/mark-paid transitions needed explicit permission/immutability checks. | Transitions require `approve`/`edit`/`manage`; paid immutable; non-admin reopen denied; payment reference required. Tests added. |
| E-09 | Low/Medium | Audit logging | Denial rows could miss failure status when caller omitted status; redaction/injection needed verification. | `logAudit` infers failure status for denial/failure keywords, redacts secrets, strips control/newlines. VAPT verifies metadata/redaction/non-secret retention. |
| E-10 | Low | Frontend runtime/API integration | Subfolder API path and post-login enterprise bootstrap risk. | `normalizeEntPath()`/entApi base handling, post-login/init bootstrap hooks, self-bootstrap polling; headless Chrome admin login/workspace smoke with 0 errors. |

## 3. Security controls verified

### Access control and isolation
- Member hard-denied from payroll/customer invoices/enterprise audit even with forged permissions; Staff denied CRM/invoices/payroll management; Front Desk denied invoice creation and handover approval.
- Custom role privilege escalation blocked: unknown base rejected, ceiling clamped, administrator-based role creation restricted to Administrator, deactivated role not assignable, self-role change blocked, cross-tenant assignment denied, ROOT protected.
- Cross-tenant CRM leads/handovers/follow-ups/reports/invoices/payroll profiles/geo assignments denied or resolve not found; branch scope on follow-up lists/reports/handover snapshots.
- Handover target owner validated (same tenant, active, CRM-authorized, not Member); circular reassignment blocked for automation/system.

### PT and finance
- Member/trainer ownership isolation on PT sessions; unassigned trainer cannot act; member/trainer cannot invoke manager completion/verification.
- Refund/adjustment bounds, cancelled invoice rejection, issued line immutability, settlement rate override denial, approval permission guards.
- Customer invoice overpayment rejection, partial payments, line immutability after payment, paid cancellation guard, per-tenant/legal-entity numbering isolation, hostile PDF input escaping, Staff payment denial.
- Payroll negative salary/invalid PAN rejection, tenant-scoped profile lookup, Member denial, non-manager self-only payslip access.

### Geolocation
- Tenant-scoped assignments, hard 2 km cap even when settings/assignment request 5 km, login-only override does not unlock sales operations, revoked consent denial, malformed/non-numeric/negative-accuracy/null-island/far-future payload rejection, stale/replay protection, validation log captures method/confidence/server timestamp.

### Audit and general controls
- Failure-stat us inference, actor role/IP capture, ISO UTC timestamp, request ID, newline stripping, secret redaction with non-secret retention, export ledger table.
- Existing suites continue to cover SQLi/CSRF/XSS/IDOR/host policy/upload/secret redaction/hardening (`test_security_policy.php` 16/0, `test_hardening_regressions.php` 128/0, `run_tests.php` 281/0, `test_deployment_engine.php` 225/0, `test_deployment_api.php` 37/0).
- CSV exports neutralise formula-injection prefixes; uploads validated; PDF text escaped; passwords/tokens/secrets redacted from audit and backup exports.
- Financial operations use transactions/row locks where supported; uniqueness indexes guard numbering/actions/replays.

## 4. Residual risks / accepted operational limits

1. **GPS spoofing:** browser geolocation can be manipulated on compromised/rooted devices or developer tools. Mitigations: server-side haversine calculation, freshness/nonce/accuracy/device context validation, 2 km cap, validation logs and manager overrides. High-assurance presence requires MDM/device attestation (out of scope).
2. **Audit tamper evidence:** application RBAC/retention/export ledger protects rows; cryptographic WORM/off-site append-only log shipping needs infrastructure configuration.
3. **MySQL/MariaDB runtime:** automated tests used SQLite; MySQL-specific `FOR UPDATE`, `SHOW INDEX`, DDL types were implemented/reviewed but need staging execution.
4. **External providers:** SMTP/WhatsApp/payment callbacks need real credentials/config for end-to-end verification.
5. **Legal/privacy:** geolocation notice/consent and settlement wording require qualified Indian legal/accounting review before compliance claims.
6. **Prior VAPT residuals** in `audit/vapt-report.md` (payment provider live verification, push/email infrastructure, legal drafts, production hardening) remain applicable.

## 5. Recommendations before production

- Run the VAPT/hardening tests plus a staging MySQL/MariaDB security regression after deploy.
- Enforce HTTPS/HSTS and browser geolocation permission flow on production hostnames.
- Configure secure off-site audit export or DB audit plugin for stronger tamper evidence.
- Restrict database/cron/config access at host level; rotate any production credentials after deployment per operator policy (do not change credentials without authorisation).
