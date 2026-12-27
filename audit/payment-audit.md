# OxyFit Payment Gateway Audit — v2.0.0

**Date:** 2026-12-27  
**Scope:** `includes/services/payments.php`, `api/routes/public.php` (checkout/order/webhook/return), gateway config storage/admin routes, tenant subscription pricing integration.

## Reviewed controls

### Configuration and secrets
- Gateway config stored in per-tenant/platform config; secret fields (`keySecret`, `hmacKey`, webhook secret, API secret) are encrypted at rest using `oxyfitEncryptSecret()` (`enc:v1:` envelope, libsodium/OpenSSL with app key).
- Platform ROOT writes are privileged; tenant admin GET returns masked secret placeholders (`••••••••`) and does not expose raw secrets. Secrets are not returned in public/mobile branding/pricing endpoints.
- Sandbox vs live selection is explicit in gateway configuration; unknown/disabled provider cannot start checkout. Checkout creation is gated on platform/tenant pricing configuration (`checkoutEnabled` / configured central pricing) and returns clear errors instead of inventing amounts.

### Checkout and order creation
- Order amounts are computed server-side from central pricing/subscription configuration; browser-submitted price/quantity/tax/discount values are validated/recomputed server-side. Pricing quote endpoint validates plan, add-ons, discount code, billing cycle, tax and currency and rejects invalid requests (400).
- Orders persist tenant, branch, amount, currency, provider order reference and status; duplicate/idempotent completion is handled atomically (`oxyfitCompletePaymentOrder` claims pending/failed/expired orders safely) and records a gateway transaction exactly once (`alreadyRecorded`).
- Tenant subscriptions store immutable server-priced snapshots; later authorised adjustments are additive audited history rows, preserving historical invoices/subscriptions.

### Webhooks
- **Razorpay:** HMAC-SHA256 signature over raw body with tenant webhook secret, verified with `hash_equals`; rejects missing/short secrets and invalid signatures (400).
- **Stripe:** `Stripe-Signature` timestamp/signature parser with HMAC-SHA256 over `timestamp.rawBody`, constant-time comparison and timestamp tolerance check; rejects invalid signatures.
- **Cashfree:** HMAC-SHA256 base64 signature over `timestamp + rawBody` verified with `hash_equals`; requires signature and timestamp.
- **BillDesk:** JWS-compatible token (`JWS|` prefix supported) verified with HMAC key and header/payload signature comparison; webhook/return applies signature verification before order lookup/state change. Amount/currency are taken from authoritative provider API/JWS when present; unknown orders are acknowledged without state change to avoid retry storms.
- Webhook paths bypass only the CSRF cookie-header check (never cookie auth) and are authenticated solely by provider signatures/server-side verification. All state transitions are server-side.

### Return callbacks
- Browser redirects are not trusted alone. Razorpay return verifies signature and then calls provider payment API to confirm status/prevent amount tampering; Stripe/Cashfree retrieve session/order server-side; BillDesk verifies JWS and re-checks transaction status API when available.
- If authoritative verification is unavailable or pending, order remains pending/failed rather than being marked paid. Failures are recorded without marking success.
- Verified late callbacks can complete pending/failed/expired orders atomically; already-paid orders return idempotent success.

## Test evidence
- Payment hardening regression tests in `tests/test_hardening_regressions.php` (128 passed total) cover:
  - masked secret response for tenant admin vs privileged config access;
  - encrypted secret storage/decryption/masking;
  - signature verification rejection/acceptance paths;
  - late verified capture/idempotent completion;
  - pricing quote validation and subscription server-side pricing.
- `tests/run_tests.php` (271 passed) covers pricing/subscription immutability and access controls.

## Findings / gaps

| Item | Severity | Status / remediation |
|---|---|---|
| No valid sandbox/live gateway credentials available for operational end-to-end testing | High (operational) | **Not claimed operational.** Code paths are hardened and tested with synthetic signatures/unit tests; validate each configured provider in sandbox (checkout, webhook, return, failure, duplicate, refund) before enabling live traffic. |
| Refund gateway API execution not implemented | Medium | Refunds are manual/provider-dashboard workflow with audited adjustment/history records. Do not expose an automatic refund endpoint until provider-specific signed refund APIs are implemented and tested. |
| BillDesk amount/currency absent in some provider payloads | Low | If authoritative provider API omits amount/currency, order completion uses verified order/transaction binding and existing order snapshot; monitor/reconcile with provider reports. |
| Provider API version/network errors | Medium (operational) | Pending/failed states are preserved and logged; configure cron/monitoring and reconcile pending orders. Never mark paid from redirect/screenshot alone. |
| Webhook replay | Low | Signature validation plus idempotent order/transaction state handling prevents duplicate financial effects; provider timestamp tolerance used where provider supplies timestamps. |

## External configuration still required
- Approved plan prices, included branches, additional-branch rates, billing frequencies, trials, add-ons, tax rates, currency and discount rules (no invented prices are seeded/claimed).
- Provider merchant IDs, key IDs/secrets, webhook secrets, sandbox/live mode, webhook URLs and return URLs configured in the platform/tenant admin.
- Provider dashboard webhook endpoint configuration and sandbox transaction test evidence before enabling checkout.
