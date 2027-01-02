# Workflow Integration Report

**Date:** 2027-01-02
**Scope:** how members, CRM enquiries, admissions, sales commission, personal training (PT), customer invoices, fee receipts, refunds and branch scoping connect on the server.
**Environment:** local development only (PHP 8.6, isolated SQLite databases, disposable MySQL 8 and MariaDB 10.6 containers, synthetic data). No production system or customer data was touched.

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## 1. How the workflows connect today

| Workflow | Chain (server) | Tables |
|---|---|---|
| Enquiry → member (gym and other non-martial tenants) | `POST /api/students` with `enquiryId` (new) — claims the enquiry, creates the member, closes the enquiry as converted, records the sales conversion | `enquiries`, `students`, `crm_conversions`, `financials`, `financial_ledger` |
| Enquiry → admission → member (martial-arts tenants) | `POST /api/enquiries/{id}/convert` → `pending_admissions`; `POST /api/admissions/approve` → `students` + admission fee, and the enquiry now records `convertedStudentId` | `enquiries`, `pending_admissions`, `students`, `financials`, `financial_ledger`, `crm_conversions` |
| Sales commission | `oxyfitCrmApplyOutcomeTransition` → `oxyfitCrmRecordConversion` on the first move into `won`/`converted`; reversed when the lead is reopened | `crm_conversions` |
| Fee receipt and refund | `recordFeePaymentTransaction` (receipt + ledger credit); `oxyfitRefundMarkSucceeded` (ledger debit, and now `financials.refundedAmount` / `refundStatus`) | `financials`, `financial_ledger`, `payment_orders`, `payment_refunds` |
| Customer invoices | `oxyfitInvoiceCreate` / record payment / void / adjust / cancel (separate from fee receipts) | `customer_invoices`, `customer_invoice_payments`, `customer_invoice_adjustments` |
| Personal training | PT packages → `pt_client_invoices` → `oxyfitPtScheduleSession` (picks an invoice with sessions left) → settlement | `pt_*` |
| Branch scoping | `assertBranchAccess`, `getBranchAccessError`, `buildScopeWhere`, PT `oxyfitEntPtBranchCheck` | — |

## 2. Findings

### WF-01 — Approving an admission did not link the member back to the enquiry (GAP 1)
- **Status:** FIXED AND VERIFIED
- **Problem:** `/admissions/approve` created the member but left `enquiries.convertedStudentId` empty, so reports and the renewal owner lookup could not find the enquiry a member came from.
- **Root cause:** the approve transaction never touched `enquiries`.
- **Files:** `api/routes/students_attendance.php`
- **Implementation:** inside the approval transaction, `UPDATE enquiries SET convertedStudentId = ? WHERE institutionId = ? AND convertedAdmissionId = ? AND convertedStudentId IS NULL/''`.
- **Tests:** `test_workflow_integration.php` — "enquiry links to the member created from it", "member keeps the enquiry branch".
- **Result:** pass on SQLite, MySQL 8 and MariaDB 10.6 (see `docs/TEST_RESULTS.md`).

### WF-02 — Gym tenants had no way to turn an enquiry into a member
- **Status:** FIXED AND VERIFIED
- **Problem:** the Convert button is shown only to martial-arts tenants with the admissions module (admissions are a martial-arts feature). Gyms marked a lead "won" and typed the member in separately, so the two records were never linked, the member's salesperson was not the lead owner and conversions could be credited without a member.
- **Files:** `api/routes/students_attendance.php`, `app.js`
- **Implementation:** `POST /api/students` accepts `enquiryId`. The server checks enquiry permission, tenant and branch, refuses converted or lost enquiries, claims the enquiry with a conditional `UPDATE … WHERE convertedStudentId IS NULL` inside the member-creation transaction, closes it as `converted` through `updateEnquiry` (one `crm_conversions` row), defaults the member's salesperson to the lead owner and audits both records. The enquiry list and detail show **Create member**, which opens the normal add-member form prefilled from the lead.
- **Tests:** five concurrent registrations from one enquiry → one 200 and four 409, exactly one member, enquiry linked, one conversion, salesperson = owner, one audit entry; re-registering is 409; an HQ branch manager cannot convert a KORA enquiry (403).
- **Limitations:** the UI flow was exercised through the API and code review; no dedicated browser test drives the Create member button.

### WF-03 — Concurrent "Convert" created duplicate admissions (GAP 3)
- **Status:** FIXED AND VERIFIED
- **Problem:** convert checked the status, inserted a pending admission and then updated the enquiry with no transaction, so parallel clicks produced several admissions.
- **Files:** `includes/services/crm.php`, `api/routes/crm.php`
- **Implementation:** `convertEnquiryToAdmission` runs in `dbRunInTransactionOn` and claims the enquiry with a conditional `UPDATE` (allowed again only when the previous admission was rejected). Losers get `alreadyConverted: true`; the route audits only a real conversion.
- **Tests:** five concurrent converts → exactly one admission, one audit entry, one active conversion; a rejected admission lets the reopened enquiry convert again.

### WF-04 — "Won" and "Convert" mean different things (GAP 2)
- **Status:** IDENTIFIED — NOT FIXED
- **Problem:** moving a lead to won on the pipeline board records commission but creates no admission or member; Convert creates an admission. Both end in status `converted`.
- **Why not fixed:** choosing one meaning changes how sales teams work (commission at win vs at membership) and needs an owner decision. WF-02 gives gyms a linked path; the board behaviour is unchanged.
- **Suggested fix:** keep `won` (commercial agreement) and `converted` (member exists) as separate statuses, or require the member link before a lead can be closed.

### WF-05 — Commission uses the estimated lead value and is not clawed back on refund (GAP 4, GAP 14)
- **Status:** IDENTIFIED — NOT FIXED
- **Problem:** commission is calculated from `conversionValue`/`estimatedValue` at the moment of winning, not from the fee actually paid; refunds never touch `crm_conversions`.
- **Why not fixed:** changing the commission basis alters payouts and needs a policy decision (accrue on payment, or claw back proportionally).
- **Suggested fix:** update `crm_conversions.conversionValue` from the first verified payment, and call a proportional reversal from `oxyfitRefundMarkSucceeded`.

### WF-06 — Member salesperson is not the CRM closer on the admission path (GAP 5)
- **Status:** FIXED AND VERIFIED for the direct enquiry → member path (WF-02); IDENTIFIED — NOT FIXED for martial-arts admissions
- **Detail:** pending admissions still take the salesperson from the referral fields on the form.

### WF-07 — Renewal follow-up owner lookup (GAP 6)
- **Status:** FIXED — VERIFICATION PENDING
- **Detail:** `workflows.php` finds the original owner via `enquiries.convertedStudentId`, which WF-01 and WF-02 now fill. The link is tested; the renewal task owner itself is not asserted by a test yet.

### WF-08 — Refunds left the receipt looking fully paid (GAP 7)
- **Status:** FIXED AND VERIFIED
- **Problem:** a succeeded refund posted a ledger debit but the `financials` receipt stayed Paid with no trace of the refund.
- **Root cause:** `oxyfitRefundMarkSucceeded` only wrote the ledger.
- **Files:** `includes/services/refunds.php`, `includes/enterprise_schema.php` (additive `financials.refundedAmount`, `financials.refundStatus`), `api/routes/finance.php`, `app.js`
- **Implementation:** in the same transaction the receipt's `refundedAmount` grows by the refund and `refundStatus` becomes `partial` or `full`. The receipt status stays Paid on purpose: analytics revenue is paid receipts minus succeeded refunds, so flipping the status would subtract the refund twice. The Refunded filter matches refunded receipts and the list shows a Refunded / Part refunded badge.
- **Tests:** partial refund → `partial`, receipt still paid; revenue for the day drops by exactly the refund; second refund → `full`; the Refunded filter lists it; one ledger debit per refund.

### WF-09 — Customer invoice changes ignored the invoice's branch (GAP 12)
- **Status:** FIXED AND VERIFIED
- **Problem:** recording a payment checked the branch, but void, adjustment, adjustment approve/reject and cancel only checked the module permission, so a branch-scoped manager with invoice authority could change another branch's invoice. Adjustment approval also did not check that the adjustment belonged to the invoice in the URL.
- **Files:** `api/routes/enterprise_finance.php`
- **Implementation:** `$assertInvoiceBranch` loads the invoice (404 if absent) and applies the branch check (ROOT and global managers excepted); adjustment approve/reject resolves the adjustment's invoice and returns 404 on mismatch.
- **Tests:** an HQ branch manager granted invoice approval gets 403 on open, void, adjust, cancel and adjustment approval for a KORA invoice; approving a KORA adjustment through an HQ invoice URL is 404; the tenant administrator can void.

### WF-10 — Concurrent PT bookings could overdraw a session package (GAP 10)
- **Status:** FIXED AND VERIFIED
- **Problem:** the remaining session count was checked and the session inserted without a transaction, so parallel bookings could exceed the package.
- **Files:** `includes/services/pt_finance.php`, `api/routes/enterprise_pt.php`
- **Implementation:** `oxyfitPtScheduleSession` runs in a transaction that first touch-locks the assignment and the member's PT invoices, then re-checks duplicates, leave and availability before inserting; the client notification is sent after commit.
- **Tests:** five concurrent bookings against a one-session invoice → one 201, four 400, one session on the invoice; repeated four times in a row without a failure.

### WF-11 — SQLite "database is locked" under concurrent PT bookings
- **Status:** FIXED AND VERIFIED for PT scheduling; IDENTIFIED — NOT FIXED as a general pattern
- **Problem:** some losing bookings returned HTTP 500 instead of a clean refusal.
- **Root cause:** the route read the assignment with a single `fetch()` and kept the statement alive, which holds an SQLite read snapshot open; when another writer committed first, `BEGIN IMMEDIATE` could not upgrade the stale snapshot and failed at once (busy timeout does not apply).
- **Fix:** `closeCursor()` after the read. Other routes that keep a one-row statement open before a transaction may show the same behaviour on SQLite under concurrency. MySQL/MariaDB (production) are not affected.

### WF-12 — Marking an enquiry lost was not audited (GAP 13)
- **Status:** FIXED AND VERIFIED — `/enquiries/{id}/lose` writes `logAudit('enquiries', 'lost', …)`.

### WF-13 — Customer invoices and PT money are outside the fee ledger (GAP 8, GAP 9)
- **Status:** IDENTIFIED — NOT FIXED
- **Problem:** customer invoice payments and PT payments live only in their own tables; the fee ledger and receipts do not include them, so books built from `financial_ledger` miss that income. Analytics adds customer invoice and PT payments separately.
- **Why not fixed:** posting them to the ledger changes every financial report and needs an accounting decision and a backfill plan for historical payments.

### WF-14 — Payroll does not import CRM commission (GAP 11)
- **Status:** IDENTIFIED — NOT FIXED — commission exists in `crm_conversions` and sales dashboards only.

### WF-15 — A committed PT booking could return HTTP 500 (Core 2.3.0)
- **Status:** FIXED AND VERIFIED
- **Problem:** in the five-way concurrent booking check, the one booking that won committed its session (exactly one session existed) but returned 500. The client therefore saw five failures and might retry.
- **Root cause:** after the commit, the booking sends the member a branded notification email. Rendering it validated the footer and legal links with a live IPv6 DNS lookup (`dns_get_record`, no timeout). On a slow resolver this exceeded PHP's 30-second limit. The same failure reproduced on unchanged 2.2.0 code, so it was triggered by the network, not by a code change in this pass.
- **Implementation:** see `docs/SECURITY_AUDIT_REPORT.md` SEC-31. Render-time link checks no longer resolve DNS, and outbound checks cache resolution per host.
- **Tests:** `test_workflow_integration.php`, "five concurrent bookings on a one-session invoice: one succeeds, four are refused" and "no PHP errors in the server log", now pass.

### WF-16 — Forms could submit a branch that does not exist (Core 2.3.0)
- **Status:** FIXED AND VERIFIED
- **Problem:** 22 enterprise forms defaulted the branch to a literal `HQ` when the user was on "All branches". For a tenant with no branch coded `HQ`, the form submitted a branch that does not exist. Whether each endpoint rejected or stored that value was not audited one by one; the client no longer sends it.
- **Implementation:** the default is now the active branch, otherwise the tenant's first real branch. An empty list shows "No branches available". See `docs/DEEP_CLEAN_REPORT.md` DC-06.

## 3. Verification

`tests/test_workflow_integration.php` (42 checks) runs a real server with several PHP workers against the synthetic demo tenant and uses parallel HTTP requests for the race conditions. It runs on SQLite, MySQL 8 and MariaDB 10.6 as part of `tests/run_all.sh`. The existing suites that cover these areas (`test_enterprise`, `test_refunds`, `test_fitness_platform`, `test_core_platform`, `test_branch_scope`, `run_tests.php`) pass unchanged.
