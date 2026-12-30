# Deliverable 7 — Customer Invoice & PDF

## Data model

Additive tables: `ent_invoice_sequences`, `customer_invoices`, `customer_invoice_items`, `customer_invoice_payments`, `customer_invoice_adjustments`.

- Invoice header: tenant, branch, legal entity, invoice number, customer ID/name/billing address/email/phone/GSTIN, invoice date, due date, currency, subtotal, discount, tax rate/amount, round-off, total, paid, balance, status (`issued`/`cancelled`), payment status (`unpaid`/`partial`/`paid`), notes, terms, template code, issued/cancelled metadata.
- Line items: item type, description, HSN/SAC, quantity, unit, rate, discount %, discount amount, tax rate, tax amount, line total, sort order.
- Payments: amount, method, reference, paid timestamp, notes, status, recorded/void metadata.
- Adjustments/credit notes: adjustment number, type, amount, reason, approval status/metadata.

## Numbering (tenant/legal-entity unique, concurrency-safe)

`oxyfitInvoiceNextNo` uses `ent_invoice_sequences` keyed by tenant + legal entity + series + fiscal year and a transaction with MySQL `FOR UPDATE` (serialized transaction on SQLite). Format includes fiscal-year and zero-padded sequence; non-default legal entities include the legal entity token (e.g. `INV-ENTITYB-2026-00001`) so series remain unique per tenant while isolated by legal entity. `customer_invoices` has a unique `(institutionId, invoiceNo)` index.

## Creation and calculation

`oxyfitInvoiceCreate` validates customer/branch/items and computes subtotal, line discounts, tax and total server-side from item inputs; client-supplied totals are ignored. Branch/tenant scope is enforced; legal entity defaults to `default`. Creation logs audit and records issued metadata.

## Payments, outstanding and partial payments

- `oxyfitInvoiceRecordPayment` validates positive finite amount and rejects overpayment beyond outstanding balance; records partial/full payments and recalculates `paidAmount`, `balance`, `paymentStatus` inside a transaction/row lock.
- Voiding a payment is permission-checked and audit logged.
- Outstanding balances are computed live and exposed in list/dashboard/report views.

## Immutability, credit notes and cancellation

- Issued invoice line items and core totals are **never silently modified**. Authorized adjustments are recorded as separate `customer_invoice_adjustments` (credit notes) with pending/approved/rejected workflow; approval adjusts effective paid/balance/status via `oxyfitInvoiceRecalcEffective` while preserving original invoice lines and adjustment history.
- Cancellation requires permission and reason; a paid invoice cannot be cancelled without an approved credit note/refund handling — cancellation is rejected when payments exist (`credit note` guidance), preventing silent revenue manipulation.
- All create/payment/void/adjustment/approval/cancel actions audit logged.

## PDF and email

- `oxyfitInvoicePdf($invoice)` renders a branded PDF using the Brandkit invoice layout cues (logo, brand colour `#DA092D`, org/branch/customer details, invoice number/dates, itemised table, discount/tax/total, payment/outstanding summary, terms/footer).
- PDF text escaping neutralises parentheses/backslashes/control characters so hostile customer/product strings cannot break PDF syntax.
- `oxyfitInvoiceEmail` sends the PDF via configured SMTP; when SMTP is not configured it returns a clear configuration error rather than claiming delivery.
- Download/print routes require `customer_invoices:download` or `print`; email requires create/edit/approve permission.

## Search, export, history and permissions

- List endpoint filters by branch, status, payment status, customer, date range, query text and limit.
- Export endpoint (`/enterprise/invoices/export`) supports bulk export with permissions and CSV safety.
- Permissions use the dedicated granular module `customer_invoices` (not legacy `financials`): Administrator full; Global Manager full operational; Branch Manager `view/view_financial/create/export/print/download` (no edit/approve); Staff/Front Desk/Member denied unless granted by a custom/tenant role within ceiling. Service-layer guards enforce create/edit/approve/email.
- Tenant isolation: cross-tenant IDs return not found; lists are tenant/branch scoped.

## PDF implementation & verification

Uses the pure-PHP branded document renderer (`includes/services/pdf.php`); no external service. Tests in `tests/test_enterprise.php` cover sequential numbering, legal-entity uniqueness, payment/partial/overpayment, credit note/cancel guards, PDF generation and SMTP unconfigured error. `tests/test_enterprise_vapt.php` covers cross-tenant lookup/list isolation, overpayment, line immutability after payment, cancellation-with-payment guard, independent per-tenant numbering and hostile PDF input escaping.
