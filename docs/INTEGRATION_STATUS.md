# Payment Gateway and External Integration Status

**Checked:** 2026-12-31 (UTC). **Scope:** Stripe, Razorpay, Cashfree, BillDesk, Paytm, SMTP, WhatsApp, OIDC.

No credentials for any of these services exist in this environment: the installation's `config` table has no `paymentGatewayCreds:*` keys, `smtp_profiles` and `whatsapp_configs` are empty, there are no `oidc_*` settings, and no matching environment variables are set. Every "sandbox", "webhook", "refund", "reconciliation" and "production" cell below is therefore **No**. Nothing in this document reports a real transaction, delivery or sign-in, and no credentials were invented or simulated as real.

## 1. Payment gateway matrix

"Simulated tests passed" means the adapter was exercised against stubbed provider HTTP responses and locally signed webhooks written from the provider's published documentation (`tests/test_refunds.php` 103/103, `tests/test_concurrency.php` 8/8, plus gateway checks in `run_tests.php`, `test_core_platform.php` and `test_hardening_regressions.php`), on SQLite, MySQL 8.0.46 and MariaDB 10.6.28.

| Gateway | Code implemented | Simulated tests passed | Sandbox credentials configured | Sandbox transaction verified | Webhook verified | Refund verified | Reconciliation verified | Production credentials configured | Production transaction verified |
|---|---|---|---|---|---|---|---|---|---|
| Stripe | Yes | Yes | No | No | No | No | No | No | No |
| Razorpay | Yes | Yes | No | No | No | No | No | No | No |
| Cashfree | Yes | Yes | No | No | No | No | No | No | No |
| BillDesk | Yes (signing only, see blocker B3) | Yes | No | No | No | No | No | No | No |
| Paytm | Yes | Yes | No | No | No | No | No | No | No |

Each adapter implements checkout, status fetch, signed webhook parsing, credential validation, full and partial refunds and refund status. A membership or invoice is marked paid only after a server-side status fetch or a signature-verified webhook, never on the browser redirect alone. Duplicate and parallel webhook deliveries record exactly one receipt (concurrency suite, all three engines).

## 2. Review against official documentation

| Gateway | Integration used | Finding |
|---|---|---|
| Stripe | Checkout Sessions; `Stripe-Signature` (`t=…,v1=…`, HMAC-SHA256, 300 s tolerance); refunds `POST /v1/refunds` with `Idempotency-Key` | Matches the documentation. |
| Razorpay | Orders API, Checkout; `X-Razorpay-Signature` = HMAC-SHA256 of the raw body; refunds `POST /v1/payments/{id}/refund` | Matches the documentation. |
| Cashfree | PG API version `2023-08-01`; orders, payment sessions; webhook `x-webhook-signature` = base64(HMAC-SHA256(`x-webhook-timestamp` + raw body)) | **Defect fixed in this pass:** Cashfree sends `x-webhook-timestamp` in milliseconds, but the replay check treated it as seconds, so every genuine Cashfree webhook would have been rejected as stale. The signature is still computed over the header exactly as received. Regression tests cover millisecond and second timestamps, stale, tampered and wrong-secret cases. Newer API versions (`2025-01-01`, `2026-01-01`) exist; `2023-08-01` remains supported. |
| BillDesk | PG API v1.2 (`/u2/payments/ve1_2/orders/create`, `/transactions/get`, `/refunds/create`, `/refunds/get`) with JWS HS256 (`application/jose`, `BD-Traceid`, `BD-Timestamp`) | **Blocker B3:** BillDesk documents JWE encryption (A256GCM) plus JWS signing. The adapter signs but does not encrypt. Whether signing alone is accepted depends on the merchant's onboarding profile and must be confirmed with BillDesk before go-live. |
| Paytm | `securestage.paytmpayments.com` / `secure.paytmpayments.com`; `initiateTransaction`, `/v3/order/status`, checksum signatures; refunds `/refund/apply` with status polling | Matches the documentation. Refunds use the asynchronous `/refund/apply`; Paytm also offers `/refund/api/v1/refund/apply/sync`. Asynchronous refund plus status polling is supported, but should be confirmed during sandbox testing. |

## 3. Blockers

| ID | Blocker | Owner | Needed to clear it |
|---|---|---|---|
| B1 | No sandbox credentials for any gateway | Business / finance | Sandbox (test-mode) keys for each gateway that will be offered |
| B2 | No production credentials for any gateway | Business / finance | Live keys after KYC; switch only after sandbox sign-off |
| B3 | BillDesk JWE encryption not implemented | Engineering + BillDesk | Confirm with BillDesk whether the merchant profile requires JWE. If so, add A256GCM JWE around the existing JWS before enabling BillDesk. |
| B4 | Gateway credentials are platform-wide | Product decision | Per-tenant gateway accounts are not implemented (Known Limitations 25). Every organisation is paid into the same merchant account. |
| B5 | No public HTTPS hostname for webhook delivery | Operations | Production or staging hostname with a valid certificate, reachable by the gateways |

## 4. Configuration instructions (per gateway)

Credentials are entered only by ROOT, on the **Platform Online Payment Gateway** panel (`POST /api/admin/payment-gateway`). They are encrypted with the installation's application key (`config/app_key.php` or `OXYFIT_APP_KEY`) and never returned in clear. Saving resets validation; press **Validate** (`POST /api/admin/payment-gateway/validate`), which makes a read-only authenticated call to the provider. A gateway cannot be enabled until validation passes. Configure **test** mode first.

- **Webhook URL:** `https://<your-host>/api/public/payment-webhook/<provider>` (`stripe`, `razorpay`, `cashfree`, `billdesk`, `paytm`).
- **Return URL:** `https://<your-host>/api/public/payment-return/<provider>`. This URL is built automatically for each order.

| Gateway | Fields in OxyFit | Where to get them | Webhook set-up at the provider |
|---|---|---|---|
| Stripe | Secret Key (required), Publishable Key, Webhook Signing Secret | Dashboard → Developers → API keys | Developers → Webhooks → add endpoint; events `checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired`, `refund.created`, `refund.updated`, `refund.failed`; copy the `whsec_…` signing secret |
| Razorpay | Key ID, Key Secret (required), Webhook Secret | Dashboard → Account & Settings → API Keys | Settings → Webhooks; events `payment.captured`, `payment.failed`, `order.paid`, `order.payment.failed`, `refund.processed`, `refund.failed`; set a webhook secret and enter the same value |
| Cashfree | App ID, Secret Key (required), Webhook Secret (defaults to Secret Key) | Merchant Dashboard → Developers → API Keys | Developers → Webhooks; `PAYMENT_SUCCESS_WEBHOOK`, `PAYMENT_FAILED_WEBHOOK`, `PAYMENT_USER_DROPPED_WEBHOOK`, `REFUND_STATUS_WEBHOOK`, API version 2023-08-01 |
| BillDesk | Merchant ID (`mercid`), Client ID, HMAC Secret Key (all required) | Issued by BillDesk during onboarding | Provided to BillDesk as the return/notification URL during onboarding; resolve blocker B3 first |
| Paytm | MID, Merchant Key (required), Website (`WEBSTAGING` for test, `DEFAULT` for live) | Paytm for Business dashboard → Developer settings → API keys | Dashboard → Developer settings → Webhooks (payment and refund notifications) |

**Sandbox sign-off procedure (per gateway).** Do this on staging, never on the production database.
1. Save test credentials and validate them.
2. Create a member, start an online payment, complete it in the provider's test checkout and confirm:
   - one receipt;
   - the membership or invoice is updated;
   - an audit row exists;
   - the webhook event is `processed`.
3. Replay the same webhook from the provider dashboard and confirm no second receipt is created.
4. Issue a partial refund, then a full refund. Confirm the refund status, one ledger debit per refund, and the refund webhook.
5. Run reconciliation (cron) and confirm no mismatches.
6. Record each transaction ID and the date in the release record. Only then can the matrix cells be changed to Yes.
7. Repeat with live credentials for one small real transaction, authorised by the business, before opening the gateway to customers.

## 5. SMTP, WhatsApp and OIDC

| Integration | Code status | Verified externally | Blocker | Configuration |
|---|---|---|---|---|
| SMTP email | Implemented (profiles, test send, queue with retry, failure logging; invoice/payslip email returns a clear error when unconfigured) | **No.** No SMTP profile exists, so no email was sent. | SMTP host, port, username, password, sender domain with SPF, DKIM and DMARC | **Email & SMTP Config** (`/api/smtp-profiles`); send a test message, then confirm receipt and that the message is not marked spam |
| WhatsApp (Meta Cloud API) | Implemented (consent, opt-out, templates, signed webhook, rate limits) | **No.** No WhatsApp configuration exists, so no message was sent. | Meta Business verification, a WhatsApp Business phone number, approved message templates, an app secret and an access token | **WhatsApp Config**; webhook `https://<host>/api/public/whatsapp-webhook/<id>`. The Meta webhook rejects every call until the app secret is saved. |
| WhatsApp bridge (`whatsapp-bridge/`) | Present, built on the unofficial Baileys library | **No** | Not recommended for production (Known Limitations 41) | Use the Meta Cloud API instead |
| OIDC / Google sign-in | Implemented (PKCE, state cookie, discovery, ID-token checks; ROOT-configured) | **No.** No identity provider is configured. | Issuer URL, client ID and secret from the identity provider, redirect URI registration | ROOT → **OIDC / Google Sign-In** (`/api/admin/oidc-config`; saving secrets requires password confirmation); redirect URI `https://<host>/api/auth/oidc/callback`. Test with one non-admin account and with an unknown account (must be refused unless self-signup is enabled). |
