# Deliverable 17 — VAPT Findings & Remediation (Enterprise Scope)

**Review date:** 2026-12-30  
**Scope:** New enterprise modules (CRM ownership/handover/automation, PT confirmation & finance, payroll, customer invoices, custom roles, geolocation, dashboards, audit explorer, login system info) plus their route/service/RBAC boundaries.  
**Method:** Source review, permission-boundary probes, isolated SQLite automated VAPT suite (`tests/test_enterprise_vapt.php`, 95 assertions), service-level negative tests, HTTP smoke probes and headless Chrome runtime smoke.

> Status: **No known open critical/high findings in the reviewed enterprise implementation.** Residual operational/design risks are recorded in deliverable 18.

## Findings remediated during enterprise VAPT

| ID | Severity | Area | Finding | Remediation / evidence |
|---|---|---|---|---|
| E-01 | High | PT finance / financial manipulation | `oxyfitPtGenerateSettlement()` accepted caller-supplied `sessionRate`/`commissionPct` body overrides from route callers, allowing non-admin finance users (e.g. Global Manager) to inflate trainer payouts outside the approved rate workflow. | Approved active `pt_trainer_rates` are now authoritative. Overrides are rejected with `403` unless caller is root/tenant Administrator; root/admin overrides are clamped, audited (`pt_settlements:rate_override_used`); missing retainer defaults to approved rate. VAPT test asserts Global Manager rejection, Admin override application + audit log. |
| E-02 | High | Geolocation / consent | Revoking a consent row could be bypassed by stale `user_geo_assignments.consentGivenAt` fallback and non-deterministic `grantedAt` ordering when old revoked/new rows shared a timestamp. | Consent evaluation now checks active `revokedAt IS NULL` rows; if any consent ledger rows exist, revoked consent is never resurrected from legacy assignment fields. Added test for revoked consent → `geo_consent_required` then re-grant works. |
| E-03 | High | Broken access control / service layer | Several financial mutation services (`oxyfitInvoiceCreate`, `oxyfitInvoiceRecordPayment`, `oxyfitInvoiceEmail`; PT invoice create/payment/refund/adjustment/settlement generation; payroll profile/period/adjustment/calculate/approve/lock/payslip generation) relied on route checks only, allowing bypass if called from another route/job. | Added service-layer permission guards using `oxyfitInvoiceCan`, `oxyfitPtFinCan`, `oxyfitPayrollCanManage` with `403` RuntimeExceptions. VAPT tests confirm staff payment denial, branch-manager settlement approval denial, etc. |
| E-04 | Medium | Privilege matrix mismatch | Customer invoice helper originally let legacy `financials` grants imply invoice access, allowing Front Desk `financials:view/create` to reach customer invoice APIs; route payment permission wording differed. | Customer invoices now require dedicated `customer_invoices` permission (except root/admin/global_manager); payment route/service requires `edit` or `approve`; PDF download requires `download` or `print`. Role matrix aligned and tested. |
| E-05 | Medium | CRM handover approval IDOR / role bypass | `oxyfitCrmApproveHandover()` lacked a service-level manager-role check and branch access check on the lead before applying approval. | Added manager authority check (root/admin/global_manager/branch_manager) and `getBranchAccessError` check for non-root; VAPT tests non-manager approval `403`, invalid decision rejection and rejection keeping owner. |
| E-06 | Medium | CRM data exposure | Handover listings returned `ownershipSnapshots` unscoped by branch, and duplicate lead lookup could reveal duplicates from branches outside caller scope. | Ownership snapshot query now uses shared tenant/branch scope helpers; duplicate results filtered through `getBranchAccessError`. VAPT tests branch-scoped follow-ups/reports and cross-tenant denial. |
| E-07 | Medium | Financial bounds / cancellation | PT refunds/adjustments lacked transaction+row lock consistency around cancelled-invoice checks and over-refund/over-adjustment bounds; issued lines could appear mutable. | Reworked `oxyfitPtRefundOrAdjust` with transaction, MySQL `FOR UPDATE`, cancelled-invoice rejection, paid/refund and unpaid/balance bounds; line items remain immutable. Added cancelled-invoice payment rejection and VAPT bounds tests. |
| E-08 | Medium | Settlement lifecycle integrity | Reopen/approve/payment transitions lacked explicit permission checks and paid-settlement immutability guards. | Settlement transitions enforce `approve/edit/manage` permissions; paid settlements immutable; non-admins cannot reopen; mark-paid requires payment reference. Tests cover branch-manager denial, non-admin reopen denied, paid immutability. |
| E-09 | Low/Medium | Audit / log injection / redaction | Security-denial logs could miss failure status when caller omitted it; details needed secret redaction verification. | `logAudit` infers failure status from action keywords; redacts sensitive keys; strips control/newlines; VAPT asserts status/role/IP/ISO timestamp/request ID/newline stripping/secret redaction + non-secret retention. |
| E-10 | Low | Dashboard/workspace runtime | Enterprise frontend bootstrap/API path integration risk in subfolder installs and post-login initialization. | Added `normalizeEntPath()` + `entApi` base handling, bootstrap hooks in `app.js` post-login/init, self-bootstrap polling; headless Chrome smoke confirmed admin login → workspace dashboard with 0 errors. |

## Controls verified by VAPT suite (95/0)

- Member hard denial from payroll/customer invoices/audit even with forged permissions; Staff denied CRM/invoices/payroll management; Front Desk denied invoice creation and handover approval.
- Custom-role privilege ceiling/unknown base/deactivated assignment/self-role change/cross-tenant assignment/ROOT protection.
- Geolocation tenant scoping, 2 km hard cap, override scope/expiry, non-sales unaffected, consent revocation, invalid/non-numeric/negative-accuracy/null-island/far-future/replay protection and validation log metadata.
- CRM cross-tenant lead/handover/follow-up isolation, target-owner validation (cross-tenant/member/non-CRM/inactive), branch scope, approval guard, circular reassignment automation block, report isolation.
- PT member/trainer ownership isolation, manager override denial for member/trainer, refund/adjustment bounds, cancelled invoice guards, line immutability, settlement rate override guard, approval permissions.
- Payroll negative salary/invalid PAN rejection, tenant-scoped profile lookup, member denial, self-only payslips.
- Customer invoice tenant isolation, overpayment rejection, partial payment, line immutability, paid cancellation guard, per-tenant numbering isolation, hostile PDF input escaping, staff payment denial.
- Audit failure status inference, metadata, ISO timestamps, request ID, injection stripping, redaction, export ledger table.

## Residual risks (accepted/operational)

1. **GPS spoofing** — browser geolocation can be spoofed by rooted devices/developer tools; mitigations are freshness/nonce/accuracy validation, 2 km server computation, device/IP/validation logs and management exception workflow. High-assurance needs MDM/attestation (not in scope).
2. **Audit immutability** — application permissions/retention controls protect rows but DB-level tamper evidence (append-only shipping/WORM) requires infrastructure setup.
3. **MySQL/MariaDB runtime** — tests used SQLite; MySQL-specific paths (`FOR UPDATE`, `SHOW INDEX`, DDL types) were implemented/reviewed but require staging execution before production claim.
4. **External providers** — SMTP/WhatsApp/payment callbacks not exercised end-to-end without credentials.
5. **Legal/privacy review** — geolocation notice/consent and privacy policy drafts require qualified Indian legal review before compliance claims.
6. **Prior VAPT residual items** in `audit/vapt-report.md` (payment gateway operational verification, push/email infrastructure, legal drafts, production hardening) remain applicable.
