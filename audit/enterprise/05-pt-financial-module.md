# Deliverable 5 — PT Financial Module

## Separation from generic CRM/finance

Personal Training finance is a dedicated module with its own tables, routes and granular permissions (`pt_finance`, `pt_settlements`). It does not reuse the generic customer-invoice series and never labels trainer payouts as tax invoices.

## Client PT billing

- Packages: `pt_packages` (name, sessions, price, validity, optional trainer, branch, status) managed via `/api/enterprise/pt/packages`.
- Client invoices: `pt_client_invoices` + `pt_invoice_items` support package, session-based, monthly, custom and trainer/branch rate billing; line items store description, quantity, unit rate, discount, tax rate, line total and session count.
- Totals (subtotal/discount/tax/total), paid amount, balance and status (`issued`, `partial`, `paid`, `cancelled`) are calculated server-side.
- Payments: `pt_payments` records cash/other methods, references, payer timestamps and recorded-by; partial payments supported; overpayment and payments on cancelled invoices are rejected.
- Refunds/adjustments: `oxyfitPtRefundOrAdjust` records refunds (negative payment) or adjustments/discounts separately with reason. Refund cannot exceed paid amount; adjustment cannot exceed unpaid balance. Issued invoice line items remain immutable; adjustments update the invoice totals/notes and write an adjustment payment row inside a transaction.
- Invoice numbering uses `pt_client_invoices.invoiceNo` per tenant with transaction/row lock (`FOR UPDATE` on MySQL) for concurrency safety.
- PDF: `oxyfitPtClientInvoicePdf` renders a branded client PT invoice; route `/api/enterprise/pt/client-invoices/.../pdf` requires PT finance download/print permission.
- History/search/filter/export: listing by branch/status/trainer/query; export endpoint with permissions; audit log on create/payment/refund/adjustment/cancel.

## Trainer rates & settlement statements

- `pt_trainer_rates` stores approved effective trainer compensation (`sessionRate`, `commissionPct`, `monthlyRetainer`) per tenant/branch/trainer with effective dates and active status; managed through `/api/enterprise/pt/trainer-rates`.
- `pt_trainer_settlements` + `pt_settlement_items` generate settlement statements from completed/approved sessions in a period. Document label defaults to **“Trainer Settlement Statement”** (payout/statement, intentionally not called a tax invoice).
- Settlement calculation uses the approved active rate; body attempts to override `sessionRate`/`commissionPct` are rejected (`403`) for non-root/non-tenant-admin callers. Root/Administrator explicit overrides are applied and audit logged (`pt_settlements:rate_override_used`); missing `monthlyRetainer` defaults to the approved rate.
- Settlement lifecycle: `draft` → `approved` / `rejected`; approved → `paid` requires `paymentRef`; `paid` is immutable and cannot be reopened. Non-admins cannot reopen; only root/Administrator can reopen approved/rejected settlements. All actions permission-checked (`pt_settlements:approve` for approve/reject, `edit` for mark-paid, `manage` for reopen).
- Settlement PDF (`oxyfitPtSettlementPdf`) renders branded statement; history and payment references retained.
- Summary `/api/enterprise/pt/finance/summary` reports PT revenue, client invoices, trainer settlements, completed sessions, pending confirmations, unpaid/outstanding, trainer-wise and branch-wise profitability/collections from live scoped records.

## Permissions and isolation

- `oxyfitPtFinCan` grants root/tenant admin/global manager full PT finance; other roles require explicit `pt_finance`/`pt_settlements` permissions (default grants: Administrator full; Global Manager most finance operations; Branch Manager only governed overlaps; Staff/Front Desk/Member denied).
- Service-layer permission guards added for client invoice creation, payment recording, refund/adjustment and settlement generation so route bypass cannot mutate finance.
- Tenant/branch scope is enforced on all queries; cross-tenant IDs resolve as not found; manager override/reopen is audit logged.
- Financial mutation operations use transactions and row locks (MySQL `FOR UPDATE`) for invoice numbering/payments/refunds/settlements; SQLite uses serialized transactions.

## Verification

`tests/test_enterprise.php` covers PT client invoice totals, partial payment, overpayment, refunds/adjustments, immutability, settlement net/label/numbering/approval/payment reference/immutability/reopen restrictions, branch summary and PDF. `tests/test_enterprise_vapt.php` covers refund/adjustment bounds, cancelled invoice rejection, settlement rate override rejection and audit logging, branch-manager settlement approval denial and line-item immutability.
