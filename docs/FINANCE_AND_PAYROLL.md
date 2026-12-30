# Finance and Payroll

## 1. Customer invoices (`includes/services/invoices.php`)

### Data model
`ent_invoice_sequences`, `customer_invoices`, `customer_invoice_items`, `customer_invoice_payments`, `customer_invoice_adjustments`.

### Capabilities
- Create invoices with customer/branch/legal-entity details, dates, line items (products/services, HSN/SAC, qty/unit/rate/discount/tax) and server-calculated subtotal/discount/tax/round-off/total. Client-supplied totals are ignored.
- Concurrency-safe numbering via `oxyfitInvoiceNextNo()` using `ent_invoice_sequences` keyed by tenant + legal entity + series + fiscal year, transaction and MySQL `FOR UPDATE`; unique `(institutionId, invoiceNo)`. Non-default legal entities include an entity token.
- Payment recording/voiding with partial payments, live outstanding balance/payment status, overpayment and cancelled-invoice rejection.
- Issued invoice lines are immutable; adjustments/credit notes are separate records with pending/approved/rejected workflow and approval recalculation. Cancellation requires permission/reason and is blocked when payments exist unless handled through credit/refund workflow.
- Branded PDF via pure-PHP `oxyfitGenerateBrandedDocumentPdf`; text escaped for PDF syntax safety.
- Email via configured SMTP; returns explicit configuration error if SMTP not configured.
- List/search/filter/export and audit logging.

### Routes (`api/routes/enterprise_finance.php`)
`GET/POST /enterprise/invoices`, `GET /enterprise/invoices/export`, `GET /enterprise/invoices/{id}`, `POST /enterprise/invoices/{id}/payments`, `POST /enterprise/invoices/{id}/payments/{paymentId}/void`, `POST /enterprise/invoices/{id}/adjustments`, `POST /enterprise/invoices/{id}/adjustments/{adjustmentId}/approve|reject`, `POST /enterprise/invoices/{id}/cancel`, `GET /enterprise/invoices/{id}/pdf`, `POST /enterprise/invoices/{id}/email`.

## 2. PT finance (`includes/services/pt_finance.php`)

Separate from customer/membership invoices.

### Client PT billing
Tables: `pt_packages`, `pt_client_invoices`, `pt_invoice_items`, `pt_payments`.

- Package, session-based, monthly, custom and trainer/branch rate invoicing.
- Server-side line totals/discount/tax/total, paid/balance/status.
- Payments, partial payments, overpayment rejection, cancelled-invoice rejection.
- Refunds/adjustments recorded separately with reason; refund bounded by paid amount, adjustment bounded by unpaid balance; transaction/row lock; issued lines immutable.
- Tenant invoice numbering (`pt_client_invoices` unique tenant invoice no), PDF/email/history/export/audit.

### Trainer rates and settlements
Tables: `pt_trainer_rates`, `pt_trainer_settlements`, `pt_settlement_items`.

- Rates per tenant/branch/trainer with effective dates, session rate, commission %, monthly retainer, active status.
- Settlement generation from completed/approved sessions in a period using the approved active rate. Caller-supplied rate/commission overrides are rejected (`403`) unless root/Administrator; root/admin overrides are bounded/audited (`rate_override_used`).
- Status lifecycle: `draft` → `approved`/`rejected`; `approved` → `paid` requires payment reference; `paid` immutable; reopening is root/Administrator-only and audited.
- Output label **Trainer Settlement Statement** (not a tax invoice).
- Branded statement PDF, history, payment references.
- Summary endpoint reports PT revenue, client invoices, settlements, completed sessions, pending confirmations, unpaid/outstanding, trainer-wise/branch-wise profitability.

### Routes (`api/routes/enterprise_pt.php`)
`/enterprise/pt/packages`, `/client-invoices` (+ payments/refund/adjust/pdf/email/export), `/trainer-rates`, `/settlements` (+ approve/reject/mark_paid/reopen/pdf), `/finance/summary`.

## 3. Payroll (`includes/services/payroll.php`)

### Data model
`payroll_profiles`, `payroll_structures`, `payroll_periods`, `payroll_items`, `payroll_adjustments`, `payroll_payslips`; optional `staff_salaries` links.

### Workflow
1. Upsert employee payroll profiles (employee code/designation/department/base salary/currency/bank last-4/PAN/UAN/PF/PT/attendance-linked/status/effective date). Validation rejects negative salaries/invalid PAN etc.
2. Configure salary structure components (earnings/deductions, fixed/percentage, taxable, ordering).
3. Create monthly period (unique tenant/month/branch scope).
4. Add adjustments (bonus/incentive/deduction/allowance/overtime etc.).
5. Calculate period: earnings/deductions/net from profiles, structures, adjustments and attendance/leave when `attendanceLinked`; missing attendance for an attendance-linked profile creates a blocking validation error preventing final payslip from incomplete data. No sample/hardcoded figures.
6. Approve period (blocked with unresolved validations), generate individual/bulk payslips, lock period.
7. Payslip number `PS-YYYYMM-NNNN`, unique per tenant, idempotent generation with snapshot JSON/pdf hash; subsequent profile/period changes do not alter issued payslip snapshots.
8. Branded payslip PDF using Brand Kit layout cues (`assets/brandkit/finance/oxyfit-payslip.xlsx` reference).

### Access
- Management via `payroll`/`payslips` permissions and service-level guards; Administrator full, Global Manager operational/approval/export/print without `manage`; Member hard-denied.
- Employee self-service `GET /enterprise/payroll/me` and payslip listing returns only own records; non-managers cannot list others.
- Every profile/period/calc/approval/lock/payslip action audited.

### Routes (`api/routes/enterprise_finance.php`)
`/enterprise/payroll/me`, `/profiles` (+id), `/periods` (+id, calculate/approve/lock/payslips), `/adjustments`, `/items/{id}/payslip`, `/payslips` (+export/id/pdf).

## 4. Branding and PDFs

- Official Brand Kit templates remain source assets: `assets/brandkit/finance/oxyfit-invoice.xlsx`, `assets/brandkit/finance/oxyfit-payslip.xlsx` and 17 other official source files.
- Pure-PHP renderer in `includes/services/pdf.php` embeds brand color/headers/logo when available, supports line-item tables/totals and escapes text for PDF syntax safety. It uses built-in Helvetica/WinAnsi fonts, so complex non-Latin scripts may need a future Unicode font upgrade.

## 5. Verification

Covered by `tests/test_enterprise.php` and `tests/test_enterprise_vapt.php`: invoice totals/partial/overpayment/immutability/cancel/credit notes/numbering/PDF escaping; PT totals/partial/refunds/adjustments/bounds/rate overrides/settlement lifecycle/permissions; payroll profile validation/attendance blocking/adjustments/approval/lock/payslip numbering/idempotency/self-only/PDF; permission boundaries for member/staff/front desk/branch manager/global manager.
