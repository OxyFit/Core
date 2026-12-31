<?php
/**
 * Payment gateway adapters.
 *
 * Every provider implements OxyfitGatewayAdapter and only declares the capabilities the
 * provider really offers. The payment lifecycle (claiming an order, recording the receipt,
 * failing or expiring it, refunds, reconciliation) stays in payments.php / refunds.php so
 * it is written once for all providers.
 *
 * Credentials are stored per provider and per mode (test = sandbox, live = production) in
 * the config table as one encrypted JSON value, together with a validation record. A
 * gateway can only be activated after its credentials passed validateCredentials().
 */

require_once __DIR__ . '/payments.php';

const OXYFIT_GATEWAY_PROVIDERS = ['razorpay', 'stripe', 'cashfree', 'billdesk', 'paytm'];
const OXYFIT_GATEWAY_MODES = ['test', 'live'];
const OXYFIT_GATEWAY_VALID_STATES = ['validated', 'legacy_unverified'];

interface OxyfitGatewayAdapter
{
    public function key(): string;

    public function label(): string;

    /** @return array{checkout:bool,webhook:bool,statusFetch:bool,refund:bool,partialRefund:bool,refundStatus:bool,netbanking:bool} */
    public function capabilities(): array;

    /** field => ['label' => string, 'secret' => bool, 'required' => bool] */
    public function credentialFields(): array;

    /**
     * Creates the provider order/session for a stored payment order.
     * @return array{providerOrderId:string,authToken:string,redirectUrl:string,payload:array,checkout:array}
     */
    public function createCheckout(array $order, array $customer, array $cfg, string $returnUrl): array;

    /** Authoritative server-to-server status. @return array{status:string,transactionId:string,amount:?float,amountMinor:?int,currency:string,raw:array} */
    public function fetchStatus(array $order, array $cfg): array;

    /**
     * Verifies and normalises a webhook. Throws when the signature is invalid.
     * @return array{action:string,providerOrderId:string,localOrderId:string,verified:array,reason:string,event:string,eventKey:string,refund:?array}
     */
    public function parseWebhook(string $rawBody, array $headers, array $post, array $cfg): array;

    /** Makes an authenticated call to the provider. @return array{ok:bool,message:string} */
    public function validateCredentials(array $cfg): array;
}

function oxyfitGatewayCaps(array $on): array
{
    $all = ['checkout' => false, 'webhook' => false, 'statusFetch' => false, 'refund' => false, 'partialRefund' => false, 'refundStatus' => false, 'netbanking' => false];
    foreach ($on as $k) {
        $all[$k] = true;
    }
    return $all;
}

function oxyfitGatewayWebhookResult(): array
{
    return ['action' => 'none', 'providerOrderId' => '', 'localOrderId' => '', 'verified' => [], 'reason' => '', 'event' => '', 'eventKey' => '', 'refund' => null];
}

function oxyfitGatewayModeMatchesKey(string $key, string $mode, string $testPrefix, string $livePrefix): bool
{
    if ($key === '') return true;
    if (strpos($key, $testPrefix) === 0) return $mode === 'test';
    if (strpos($key, $livePrefix) === 0) return $mode === 'live';
    return true;
}

// ==========================================================================
// Razorpay
// ==========================================================================

final class OxyfitRazorpayGateway implements OxyfitGatewayAdapter
{
    public function key(): string { return 'razorpay'; }

    public function label(): string { return 'Razorpay'; }

    public function capabilities(): array
    {
        return oxyfitGatewayCaps(['checkout', 'webhook', 'statusFetch', 'refund', 'partialRefund', 'refundStatus', 'netbanking']);
    }

    public function credentialFields(): array
    {
        return [
            'keyId' => ['label' => 'Key ID', 'secret' => false, 'required' => true],
            'keySecret' => ['label' => 'Key Secret', 'secret' => true, 'required' => true],
            'webhookSecret' => ['label' => 'Webhook Secret', 'secret' => true, 'required' => false],
        ];
    }

    public function createCheckout(array $order, array $customer, array $cfg, string $returnUrl): array
    {
        $res = razorpayCreateOrder([
            'orderId' => $order['id'],
            'amount' => (float)$order['finalPaid'],
            'currency' => $order['currency'] ?? 'INR',
            'studentId' => $order['studentId'] ?? '',
            'institutionId' => $order['institutionId'] ?? '',
            'branchId' => $order['branchId'] ?? '',
            'customerName' => $customer['name'] ?? '',
            'customerEmail' => $customer['email'] ?? '',
        ], $cfg);
        $providerOrderId = (string)($res['providerOrderId'] ?? '');
        if ($providerOrderId === '') throw new RuntimeException('Razorpay did not return an order id.');
        return [
            'providerOrderId' => $providerOrderId,
            'authToken' => '',
            'redirectUrl' => '',
            'payload' => $res['raw'] ?? [],
            'checkout' => [
                'mode' => 'razorpay',
                'providerKeyId' => $cfg['keyId'] ?? '',
                'providerOrderId' => $providerOrderId,
                'amount' => (int)($res['amount'] ?? 0),
                'currency' => $res['currency'] ?? ($order['currency'] ?? 'INR'),
                'customerName' => $customer['name'] ?? '',
                'customerEmail' => $customer['email'] ?? '',
                'customerPhone' => $customer['phone'] ?? '',
            ],
        ];
    }

    public function fetchStatus(array $order, array $cfg): array
    {
        $ref = (string)($order['providerOrderId'] ?? '');
        if ($ref === '') throw new RuntimeException('Order has no Razorpay reference.');
        return razorpayVerifyOrderPayments($ref, $cfg);
    }

    public function parseWebhook(string $rawBody, array $headers, array $post, array $cfg): array
    {
        if (!razorpayVerifyWebhookSignature($rawBody, (string)($headers['x-razorpay-signature'] ?? ''), (string)($cfg['webhookSecret'] ?? ''))) {
            throw new RuntimeException('Invalid Razorpay webhook signature.');
        }
        $dec = json_decode($rawBody, true);
        if (!is_array($dec)) throw new RuntimeException('Invalid webhook payload.');
        $out = oxyfitGatewayWebhookResult();
        $out['event'] = (string)($dec['event'] ?? '');
        $out['eventKey'] = (string)($headers['x-razorpay-event-id'] ?? '');
        $pay = $dec['payload']['payment']['entity'] ?? null;
        $ord = $dec['payload']['order']['entity'] ?? null;
        if (is_array($pay)) $out['providerOrderId'] = (string)($pay['order_id'] ?? '');
        if ($out['providerOrderId'] === '' && is_array($ord)) {
            $out['providerOrderId'] = (string)($ord['id'] ?? '');
            $out['localOrderId'] = (string)($ord['receipt'] ?? '');
        }
        $refund = $dec['payload']['refund']['entity'] ?? null;
        if (strpos($out['event'], 'refund.') === 0 && is_array($refund)) {
            $out['refund'] = [(string)($refund['id'] ?? ''), (string)($refund['receipt'] ?? ($refund['notes']['oxyfit_refund_id'] ?? '')), (string)($refund['status'] ?? ''), $refund];
        } elseif (in_array($out['event'], ['payment.captured', 'order.paid'], true)) {
            $minor = is_array($pay) ? (int)($pay['amount'] ?? 0) : 0;
            if ($minor <= 0 && is_array($ord)) $minor = (int)($ord['amount_paid'] ?? ($ord['amount'] ?? 0));
            $txn = is_array($pay) ? (string)($pay['id'] ?? '') : '';
            $out['action'] = 'complete';
            $out['verified'] = [
                'transactionId' => $txn !== '' ? $txn : $out['providerOrderId'],
                'amountMinor' => $minor,
                'currency' => is_array($pay) ? (string)($pay['currency'] ?? '') : (is_array($ord) ? (string)($ord['currency'] ?? '') : ''),
                'raw' => $dec,
            ];
        } elseif (in_array($out['event'], ['payment.failed', 'order.payment.failed'], true)) {
            $out['action'] = 'fail';
            $out['reason'] = (string)($pay['error_description'] ?? $pay['error_code'] ?? 'Razorpay reported a failed payment.');
        }
        return $out;
    }

    public function validateCredentials(array $cfg): array
    {
        $keyId = trim((string)($cfg['keyId'] ?? ''));
        if (!oxyfitGatewayModeMatchesKey($keyId, (string)($cfg['mode'] ?? 'test'), 'rzp_test_', 'rzp_live_')) {
            return ['ok' => false, 'message' => 'The Key ID does not match the selected mode (rzp_test_ keys are sandbox, rzp_live_ keys are live).'];
        }
        try {
            razorpayApiCall('/orders', ['count' => 1], $cfg, 'GET');
            return ['ok' => true, 'message' => 'Razorpay accepted the API keys.'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Razorpay rejected the API keys: ' . $e->getMessage()];
        }
    }
}

// ==========================================================================
// Stripe
// ==========================================================================

final class OxyfitStripeGateway implements OxyfitGatewayAdapter
{
    public function key(): string { return 'stripe'; }

    public function label(): string { return 'Stripe'; }

    public function capabilities(): array
    {
        return oxyfitGatewayCaps(['checkout', 'webhook', 'statusFetch', 'refund', 'partialRefund', 'refundStatus']);
    }

    public function credentialFields(): array
    {
        return [
            'keyId' => ['label' => 'Publishable Key', 'secret' => false, 'required' => false],
            'keySecret' => ['label' => 'Secret Key', 'secret' => true, 'required' => true],
            'webhookSecret' => ['label' => 'Webhook Signing Secret', 'secret' => true, 'required' => false],
        ];
    }

    public function createCheckout(array $order, array $customer, array $cfg, string $returnUrl): array
    {
        $res = stripeCreateCheckoutSession([
            'orderId' => $order['id'],
            'amount' => (float)$order['finalPaid'],
            'currency' => strtolower((string)($order['currency'] ?? 'INR')),
            'successUrl' => $returnUrl,
            'cancelUrl' => $returnUrl,
            'customerName' => $customer['description'] ?? 'OxyFit Fee Payment',
            'studentId' => $order['studentId'] ?? '',
            'institutionId' => $order['institutionId'] ?? '',
        ], $cfg);
        $id = (string)($res['providerOrderId'] ?? '');
        $url = (string)($res['redirectUrl'] ?? '');
        if ($id === '' || $url === '') throw new RuntimeException('Stripe did not return a checkout session URL.');
        return [
            'providerOrderId' => $id,
            'authToken' => '',
            'redirectUrl' => $url,
            'payload' => $res['raw'] ?? [],
            'checkout' => ['mode' => 'redirect', 'providerOrderId' => $id, 'redirectUrl' => $url, 'publishableKey' => $cfg['keyId'] ?? ''],
        ];
    }

    public function fetchStatus(array $order, array $cfg): array
    {
        $ref = (string)($order['providerOrderId'] ?? '');
        if ($ref === '') throw new RuntimeException('Order has no Stripe reference.');
        return stripeRetrieveSession($ref, $cfg);
    }

    public function parseWebhook(string $rawBody, array $headers, array $post, array $cfg): array
    {
        stripeVerifyWebhookSignature($rawBody, (string)($headers['stripe-signature'] ?? ''), (string)($cfg['webhookSecret'] ?? ''));
        $dec = json_decode($rawBody, true);
        if (!is_array($dec)) throw new RuntimeException('Invalid webhook payload.');
        $out = oxyfitGatewayWebhookResult();
        $out['event'] = (string)($dec['type'] ?? '');
        $out['eventKey'] = (string)($dec['id'] ?? '');
        $obj = is_array($dec['data']['object'] ?? null) ? $dec['data']['object'] : [];
        $out['providerOrderId'] = (string)($obj['id'] ?? '');
        $out['localOrderId'] = (string)($obj['metadata']['order_id'] ?? ($obj['client_reference_id'] ?? ''));
        $payStatus = strtolower((string)($obj['payment_status'] ?? ''));
        if (in_array($out['event'], ['refund.created', 'refund.updated', 'refund.failed', 'charge.refund.updated'], true) && ($obj['object'] ?? '') === 'refund') {
            $out['refund'] = [(string)($obj['id'] ?? ''), (string)($obj['metadata']['oxyfit_refund_id'] ?? ''), (string)($obj['status'] ?? ''), $obj];
        } elseif (in_array($out['event'], ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true) && $payStatus === 'paid') {
            $out['action'] = 'complete';
            $out['verified'] = [
                'transactionId' => (string)($obj['payment_intent'] ?? $out['providerOrderId']),
                'amountMinor' => (int)($obj['amount_total'] ?? 0),
                'currency' => (string)($obj['currency'] ?? ''),
                'raw' => $dec,
            ];
        } elseif (in_array($out['event'], ['checkout.session.expired', 'checkout.session.async_payment_failed'], true)) {
            $out['action'] = 'fail';
            $out['reason'] = 'Stripe reported an expired or failed checkout session.';
        }
        return $out;
    }

    public function validateCredentials(array $cfg): array
    {
        $mode = (string)($cfg['mode'] ?? 'test');
        $secret = trim((string)($cfg['keySecret'] ?? ''));
        $okSecret = oxyfitGatewayModeMatchesKey($secret, $mode, 'sk_test_', 'sk_live_') && oxyfitGatewayModeMatchesKey($secret, $mode, 'rk_test_', 'rk_live_');
        if (!$okSecret || !oxyfitGatewayModeMatchesKey(trim((string)($cfg['keyId'] ?? '')), $mode, 'pk_test_', 'pk_live_')) {
            return ['ok' => false, 'message' => 'The Stripe keys do not match the selected mode (test keys are sandbox, live keys are live).'];
        }
        try {
            $res = oxyfitPaymentHttp('GET', 'https://api.stripe.com/v1/balance', ['Authorization: Bearer ' . $secret]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Stripe could not be reached: ' . $e->getMessage()];
        }
        if ($res['status'] >= 200 && $res['status'] < 300) {
            return ['ok' => true, 'message' => 'Stripe accepted the secret key.'];
        }
        $dec = json_decode($res['body'], true);
        return ['ok' => false, 'message' => 'Stripe rejected the secret key: ' . (string)($dec['error']['message'] ?? ('HTTP ' . $res['status']))];
    }
}

// ==========================================================================
// Cashfree (PG API version 2023-08-01)
// ==========================================================================

final class OxyfitCashfreeGateway implements OxyfitGatewayAdapter
{
    public function key(): string { return 'cashfree'; }

    public function label(): string { return 'Cashfree'; }

    public function capabilities(): array
    {
        return oxyfitGatewayCaps(['checkout', 'webhook', 'statusFetch', 'refund', 'partialRefund', 'refundStatus', 'netbanking']);
    }

    public function credentialFields(): array
    {
        return [
            'keyId' => ['label' => 'App ID (Client ID)', 'secret' => false, 'required' => true],
            'keySecret' => ['label' => 'Secret Key', 'secret' => true, 'required' => true],
            'webhookSecret' => ['label' => 'Webhook Secret (defaults to the Secret Key)', 'secret' => true, 'required' => false],
        ];
    }

    public function createCheckout(array $order, array $customer, array $cfg, string $returnUrl): array
    {
        if (trim((string)($customer['phone'] ?? '')) === '') {
            throw new InvalidArgumentException('Cashfree requires the member\'s mobile number. Add it to the member profile and try again.');
        }
        $res = cashfreeCreateOrder([
            'orderId' => $order['id'],
            'amount' => (float)$order['finalPaid'],
            'currency' => $order['currency'] ?? 'INR',
            'studentId' => $order['studentId'] ?: ($order['id']),
            'customerName' => $customer['name'] ?? '',
            'customerEmail' => $customer['email'] ?? '',
            'customerPhone' => $customer['phone'],
            'returnUrl' => $returnUrl . (strpos($returnUrl, '?') === false ? '?' : '&') . 'order_id={order_id}',
        ], $cfg);
        $id = (string)($res['providerOrderId'] ?? '');
        $session = (string)($res['paymentSessionId'] ?? '');
        if ($id === '' || $session === '') throw new RuntimeException('Cashfree did not return a payment session.');
        return [
            'providerOrderId' => $id,
            'authToken' => $session,
            'redirectUrl' => (string)($res['redirectUrl'] ?? ''),
            'payload' => $res['raw'] ?? [],
            'checkout' => [
                'mode' => 'cashfree',
                'providerOrderId' => $id,
                'paymentSessionId' => $session,
                'redirectUrl' => (string)($res['redirectUrl'] ?? ''),
                'environment' => ($cfg['mode'] ?? 'test') === 'live' ? 'production' : 'sandbox',
            ],
        ];
    }

    public function fetchStatus(array $order, array $cfg): array
    {
        $ref = (string)($order['providerOrderId'] ?? '');
        if ($ref === '') throw new RuntimeException('Order has no Cashfree reference.');
        return cashfreeGetOrder($ref, $cfg);
    }

    public function parseWebhook(string $rawBody, array $headers, array $post, array $cfg): array
    {
        $secret = (string)(($cfg['webhookSecret'] ?? '') !== '' ? $cfg['webhookSecret'] : ($cfg['keySecret'] ?? ''));
        if (!cashfreeVerifyWebhookSignature($rawBody, (string)($headers['x-webhook-signature'] ?? ''), (string)($headers['x-webhook-timestamp'] ?? ''), $secret)) {
            throw new RuntimeException('Invalid Cashfree webhook signature.');
        }
        $dec = json_decode($rawBody, true);
        if (!is_array($dec)) throw new RuntimeException('Invalid webhook payload.');
        $out = oxyfitGatewayWebhookResult();
        $out['event'] = (string)($dec['type'] ?? '');
        $out['eventKey'] = (string)($headers['x-idempotency-key'] ?? '');
        $data = is_array($dec['data'] ?? null) ? $dec['data'] : [];
        $ord = is_array($data['order'] ?? null) ? $data['order'] : [];
        $pay = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $out['providerOrderId'] = (string)($ord['order_id'] ?? ($data['order_id'] ?? ''));
        $out['localOrderId'] = (string)($ord['order_tags']['orderId'] ?? '');
        $refund = is_array($data['refund'] ?? null) ? $data['refund'] : null;
        if ($out['event'] === 'REFUND_STATUS_WEBHOOK' && $refund !== null) {
            $out['refund'] = [(string)($refund['cf_refund_id'] ?? ''), (string)($refund['refund_id'] ?? ''), (string)($refund['refund_status'] ?? ''), $refund];
        } elseif ($out['event'] === 'PAYMENT_SUCCESS_WEBHOOK') {
            $out['action'] = 'complete';
            $out['verified'] = [
                'transactionId' => (string)($pay['cf_payment_id'] ?? ($pay['payment_id'] ?? $out['providerOrderId'])),
                'amount' => (float)($pay['payment_amount'] ?? ($ord['order_amount'] ?? 0)),
                'currency' => (string)($ord['order_currency'] ?? ($pay['payment_currency'] ?? '')),
                'raw' => $dec,
            ];
        } elseif (in_array($out['event'], ['PAYMENT_FAILED_WEBHOOK', 'PAYMENT_USER_DROPPED_WEBHOOK'], true)) {
            $out['action'] = 'fail';
            $out['reason'] = (string)($pay['payment_message'] ?? 'Cashfree reported a failed payment.');
        }
        return $out;
    }

    public function validateCredentials(array $cfg): array
    {
        try {
            $res = oxyfitPaymentHttp('GET', cashfreeApiBase($cfg) . '/pg/orders/oxyfit_validate_' . bin2hex(random_bytes(6)), [
                'x-client-id: ' . trim((string)($cfg['keyId'] ?? '')),
                'x-client-secret: ' . trim((string)($cfg['keySecret'] ?? '')),
                'x-api-version: 2023-08-01',
            ]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Cashfree could not be reached: ' . $e->getMessage()];
        }
        if ($res['status'] === 404 || ($res['status'] >= 200 && $res['status'] < 300)) {
            return ['ok' => true, 'message' => 'Cashfree accepted the App ID and Secret Key.'];
        }
        $dec = json_decode($res['body'], true);
        return ['ok' => false, 'message' => 'Cashfree rejected the credentials: ' . (string)($dec['message'] ?? ('HTTP ' . $res['status']))];
    }
}

// ==========================================================================
// BillDesk (PG API v1.2, JWS HS256)
// ==========================================================================

final class OxyfitBillDeskGateway implements OxyfitGatewayAdapter
{
    public function key(): string { return 'billdesk'; }

    public function label(): string { return 'BillDesk'; }

    public function capabilities(): array
    {
        return oxyfitGatewayCaps(['checkout', 'webhook', 'statusFetch', 'refund', 'partialRefund', 'refundStatus', 'netbanking']);
    }

    public function credentialFields(): array
    {
        return [
            'merchantId' => ['label' => 'Merchant ID (mercid)', 'secret' => false, 'required' => true],
            'clientId' => ['label' => 'Client ID', 'secret' => true, 'required' => true],
            'hmacKey' => ['label' => 'HMAC Secret Key', 'secret' => true, 'required' => true],
        ];
    }

    public function createCheckout(array $order, array $customer, array $cfg, string $returnUrl): array
    {
        $res = billdeskCreateOrder([
            'orderId' => $order['id'],
            'localOrderId' => $order['id'],
            'amount' => (float)$order['finalPaid'],
            'currency' => $order['currency'] ?? 'INR',
            'returnUrl' => $returnUrl,
            'studentId' => $order['studentId'] ?? '',
            'institutionId' => $order['institutionId'] ?? '',
            'customerName' => $customer['name'] ?? '',
            'customerEmail' => $customer['email'] ?? '',
            'customerPhone' => $customer['phone'] ?? '',
        ], $cfg);
        $id = (string)($res['providerOrderId'] ?? '');
        $token = (string)($res['authToken'] ?? '');
        if ($id === '' || $token === '') throw new RuntimeException('BillDesk did not return an authentication token.');
        return [
            'providerOrderId' => $id,
            'authToken' => $token,
            'redirectUrl' => (string)($res['redirectUrl'] ?? ''),
            'payload' => $res['raw'] ?? [],
            'checkout' => [
                'mode' => 'billdesk',
                'providerOrderId' => $id,
                'bdOrderId' => $res['bdOrderId'] ?? '',
                'authToken' => $token,
                'merchantId' => $cfg['merchantId'] ?? '',
                'sdkBase' => $cfg['sdkBase'] ?? '',
                'merchantLogo' => $cfg['merchantLogo'] ?? '',
                'childWindow' => !empty($cfg['childWindow']),
                'retryCount' => (int)($cfg['retryCount'] ?? 3),
                'redirectUrl' => (string)($res['redirectUrl'] ?? ''),
            ],
        ];
    }

    public function fetchStatus(array $order, array $cfg): array
    {
        $ref = (string)($order['providerOrderId'] ?? '');
        if ($ref === '') throw new RuntimeException('Order has no BillDesk reference.');
        return billdeskVerifyTransactionStatus($ref, $cfg);
    }

    public function parseWebhook(string $rawBody, array $headers, array $post, array $cfg): array
    {
        $token = trim($rawBody);
        $decJson = json_decode($rawBody, true);
        if (is_array($decJson)) {
            $token = trim((string)($decJson['transaction_response'] ?? ($decJson['txn_response'] ?? ($decJson['response'] ?? ($decJson['payload'] ?? $rawBody)))));
        } elseif (strpos($rawBody, '=') !== false && strpos($rawBody, '.') === false) {
            $parsed = [];
            parse_str($rawBody, $parsed);
            $token = trim((string)($parsed['transaction_response'] ?? ($parsed['txn_response'] ?? ($parsed['response'] ?? $rawBody))));
        }
        if (stripos($token, 'JWS|') === 0) $token = substr($token, 4);
        $payload = billdeskVerifyJws($token, (string)($cfg['hmacKey'] ?? ''));
        $out = oxyfitGatewayWebhookResult();
        $out['event'] = (string)($payload['auth_status'] ?? ($payload['transaction_status'] ?? ''));
        $out['providerOrderId'] = (string)($payload['orderid'] ?? ($payload['order_id'] ?? ''));
        $out['localOrderId'] = (string)($payload['additional_info']['additional_info3'] ?? ($payload['additional_info3'] ?? ''));
        $txn = (string)($payload['transactionid'] ?? ($payload['transaction_id'] ?? ''));
        $out['eventKey'] = $txn !== '' ? $txn . ':' . $out['event'] : '';
        if (isset($payload['refundid'])) {
            $out['refund'] = [(string)$payload['refundid'], (string)($payload['merc_refund_ref_no'] ?? ''), (string)($payload['refund_status'] ?? ''), $payload];
            return $out;
        }
        if ($out['event'] === '0300') {
            $out['action'] = 'complete';
            $out['verified'] = ['transactionId' => $txn !== '' ? $txn : $out['providerOrderId'], 'raw' => $payload];
            if (isset($payload['amount']) && is_numeric($payload['amount']) && (float)$payload['amount'] > 0) {
                $out['verified']['amount'] = (float)$payload['amount'];
            }
        } elseif ($out['event'] === '0002') {
            $out['action'] = 'pending';
        } else {
            $out['action'] = 'fail';
            $out['reason'] = (string)($payload['transaction_error_desc'] ?? 'BillDesk reported an unsuccessful transaction.');
        }
        return $out;
    }

    public function validateCredentials(array $cfg): array
    {
        try {
            $res = billdeskRequest(billdeskApiBase($cfg) . '/payments/ve1_2/transactions/get', [
                'mercid' => trim((string)($cfg['merchantId'] ?? '')),
                'orderid' => 'OXYVAL' . strtoupper(bin2hex(random_bytes(5))),
            ], $cfg);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'BillDesk could not be reached: ' . $e->getMessage()];
        }
        if (in_array($res['status'], [401, 403], true)) {
            return ['ok' => false, 'message' => 'BillDesk rejected the Client ID or HMAC key (HTTP ' . $res['status'] . ').'];
        }
        if ($res['signed']) {
            return ['ok' => true, 'message' => 'BillDesk answered with a response signed by the configured HMAC key.'];
        }
        return ['ok' => false, 'message' => 'BillDesk did not return a signed response, so the credentials could not be confirmed (' . (string)($res['data']['message'] ?? ('HTTP ' . $res['status'])) . ').'];
    }
}

// ==========================================================================
// Paytm Payments (paytmpayments.com; checksum = official PaytmChecksum v2 algorithm)
// ==========================================================================

const OXYFIT_PAYTM_IV = '@@@@&&&&####$$$$';

function oxyfitPaytmHost(array $cfg): string
{
    return (($cfg['mode'] ?? 'test') === 'live') ? 'https://secure.paytmpayments.com' : 'https://securestage.paytmpayments.com';
}

function oxyfitPaytmParamString(array $params): string
{
    unset($params['CHECKSUMHASH']);
    ksort($params);
    $params = array_map(static function ($v) {
        $v = is_scalar($v) || $v === null ? (string)$v : '';
        return strtolower($v) !== 'null' ? $v : '';
    }, $params);
    return implode('|', $params);
}

/** @param string|array $params JSON body string (API calls) or form fields (callbacks). */
function oxyfitPaytmSign($params, string $merchantKey): string
{
    $str = is_array($params) ? oxyfitPaytmParamString($params) : (string)$params;
    $chars = '9876543210ZYXWVUTSRQPONMLKJIHGFEDCBAabcdefghijklmnopqrstuvwxyz!@#$&_';
    $salt = '';
    for ($i = 0; $i < 4; $i++) {
        $salt .= $chars[random_int(0, strlen($chars) - 1)];
    }
    $hash = hash('sha256', $str . '|' . $salt) . $salt;
    $enc = openssl_encrypt($hash, 'AES-128-CBC', html_entity_decode($merchantKey), 0, OXYFIT_PAYTM_IV);
    if ($enc === false) throw new RuntimeException('Paytm checksum could not be generated.');
    return $enc;
}

/** @param string|array $params */
function oxyfitPaytmVerify($params, string $merchantKey, string $checksum): bool
{
    if ($checksum === '' || $merchantKey === '') return false;
    $str = is_array($params) ? oxyfitPaytmParamString($params) : (string)$params;
    $dec = openssl_decrypt($checksum, 'AES-128-CBC', html_entity_decode($merchantKey), 0, OXYFIT_PAYTM_IV);
    if (!is_string($dec) || strlen($dec) < 5) return false;
    $salt = substr($dec, -4);
    return hash_equals(hash('sha256', $str . '|' . $salt) . $salt, $dec);
}

/** Calls a Paytm JSON API with {"body":…,"head":{"signature":…}} and returns the decoded body. */
function oxyfitPaytmApi(array $cfg, string $path, array $body): array
{
    $key = trim((string)($cfg['keySecret'] ?? ''));
    if ($key === '' || trim((string)($cfg['merchantId'] ?? '')) === '') {
        throw new RuntimeException('Paytm MID or Merchant Key is not configured.');
    }
    $bodyJson = json_encode($body, JSON_UNESCAPED_SLASHES);
    $payload = '{"body":' . $bodyJson . ',"head":{"signature":' . json_encode(oxyfitPaytmSign($bodyJson, $key)) . '}}';
    try {
        $res = oxyfitPaymentHttp('POST', oxyfitPaytmHost($cfg) . $path, ['Content-Type: application/json'], $payload);
    } catch (RuntimeException $e) {
        throw new RuntimeException('Paytm API network error: ' . $e->getMessage());
    }
    $dec = json_decode($res['body'], true);
    if ($res['status'] < 200 || $res['status'] >= 300 || !is_array($dec)) {
        throw new RuntimeException('Paytm request failed (HTTP ' . $res['status'] . ').');
    }
    return is_array($dec['body'] ?? null) ? $dec['body'] : [];
}

function oxyfitPaytmMapStatus(string $resultStatus): string
{
    $s = strtoupper($resultStatus);
    if ($s === 'TXN_SUCCESS') return 'succeeded';
    if ($s === 'TXN_FAILURE') return 'failed';
    return 'pending';
}

final class OxyfitPaytmGateway implements OxyfitGatewayAdapter
{
    public function key(): string { return 'paytm'; }

    public function label(): string { return 'Paytm Payments'; }

    public function capabilities(): array
    {
        return oxyfitGatewayCaps(['checkout', 'webhook', 'statusFetch', 'refund', 'partialRefund', 'refundStatus', 'netbanking']);
    }

    public function credentialFields(): array
    {
        return [
            'merchantId' => ['label' => 'MID', 'secret' => false, 'required' => true],
            'keySecret' => ['label' => 'Merchant Key', 'secret' => true, 'required' => true],
            'website' => ['label' => 'Website name (WEBSTAGING for test, DEFAULT for live)', 'secret' => false, 'required' => true],
        ];
    }

    public function createCheckout(array $order, array $customer, array $cfg, string $returnUrl): array
    {
        $mid = trim((string)$cfg['merchantId']);
        $userInfo = ['custId' => (string)($order['studentId'] ?: ($order['userId'] ?? $order['id']))];
        if (preg_match('/^\d{10}$/', (string)($customer['phone'] ?? ''))) $userInfo['mobile'] = (string)$customer['phone'];
        if (filter_var((string)($customer['email'] ?? ''), FILTER_VALIDATE_EMAIL)) $userInfo['email'] = (string)$customer['email'];
        $body = [
            'requestType' => 'Payment',
            'mid' => $mid,
            'websiteName' => (string)($cfg['website'] ?? ''),
            'orderId' => (string)$order['id'],
            'callbackUrl' => $returnUrl,
            'txnAmount' => ['value' => number_format((float)$order['finalPaid'], 2, '.', ''), 'currency' => 'INR'],
            'userInfo' => $userInfo,
        ];
        $res = oxyfitPaytmApi($cfg, '/theia/api/v1/initiateTransaction?mid=' . rawurlencode($mid) . '&orderId=' . rawurlencode((string)$order['id']), $body);
        $token = (string)($res['txnToken'] ?? '');
        if (strtoupper((string)($res['resultInfo']['resultStatus'] ?? '')) !== 'S' || $token === '') {
            throw new RuntimeException('Paytm did not return a transaction token: ' . (string)($res['resultInfo']['resultMsg'] ?? 'unknown error'));
        }
        $action = oxyfitPaytmHost($cfg) . '/theia/api/v1/showPaymentPage?mid=' . rawurlencode($mid) . '&orderId=' . rawurlencode((string)$order['id']);
        return [
            'providerOrderId' => (string)$order['id'],
            'authToken' => $token,
            'redirectUrl' => '',
            'payload' => ['resultInfo' => $res['resultInfo'] ?? []],
            'checkout' => ['mode' => 'paytm', 'providerOrderId' => (string)$order['id'], 'actionUrl' => $action, 'mid' => $mid, 'txnToken' => $token],
        ];
    }

    public function fetchStatus(array $order, array $cfg): array
    {
        $orderId = (string)($order['providerOrderId'] ?: $order['id']);
        $res = oxyfitPaytmApi($cfg, '/v3/order/status', ['mid' => trim((string)$cfg['merchantId']), 'orderId' => $orderId]);
        if ((string)($res['orderId'] ?? $orderId) !== $orderId) {
            throw new RuntimeException('Paytm status response does not belong to this order.');
        }
        $status = oxyfitPaytmMapStatus((string)($res['resultInfo']['resultStatus'] ?? ''));
        return [
            'status' => $status,
            'transactionId' => (string)($res['txnId'] ?? ''),
            'orderId' => $orderId,
            'amount' => isset($res['txnAmount']) && is_numeric($res['txnAmount']) ? (float)$res['txnAmount'] : null,
            'amountMinor' => null,
            'currency' => 'INR',
            'description' => (string)($res['resultInfo']['resultMsg'] ?? ''),
            'raw' => $res,
        ];
    }

    public function parseWebhook(string $rawBody, array $headers, array $post, array $cfg): array
    {
        $fields = $post;
        if (!$fields) parse_str($rawBody, $fields);
        if (!oxyfitPaytmVerify($fields, (string)($cfg['keySecret'] ?? ''), (string)($fields['CHECKSUMHASH'] ?? ''))) {
            throw new RuntimeException('Invalid Paytm checksum.');
        }
        if (trim((string)($fields['MID'] ?? '')) !== trim((string)($cfg['merchantId'] ?? ''))) {
            throw new RuntimeException('Paytm notification is for a different merchant.');
        }
        $out = oxyfitGatewayWebhookResult();
        $out['event'] = (string)($fields['STATUS'] ?? '');
        $out['providerOrderId'] = (string)($fields['ORDERID'] ?? '');
        $out['localOrderId'] = $out['providerOrderId'];
        $txn = (string)($fields['TXNID'] ?? '');
        $out['eventKey'] = $txn !== '' ? $txn . ':' . $out['event'] : '';
        $status = oxyfitPaytmMapStatus($out['event']);
        if ($status === 'succeeded') {
            $out['action'] = 'complete';
            $out['verified'] = ['transactionId' => $txn, 'amount' => (float)($fields['TXNAMOUNT'] ?? 0), 'currency' => (string)($fields['CURRENCY'] ?? 'INR'), 'raw' => array_diff_key($fields, ['CHECKSUMHASH' => 1])];
        } elseif ($status === 'failed') {
            $out['action'] = 'fail';
            $out['reason'] = (string)($fields['RESPMSG'] ?? 'Paytm reported a failed payment.');
        } else {
            $out['action'] = 'pending';
        }
        return $out;
    }

    public function validateCredentials(array $cfg): array
    {
        if (trim((string)($cfg['website'] ?? '')) === '') {
            return ['ok' => false, 'message' => 'Enter the Paytm website name (WEBSTAGING for test, DEFAULT for live unless Paytm gave you another value).'];
        }
        try {
            $res = oxyfitPaytmApi($cfg, '/v3/order/status', ['mid' => trim((string)$cfg['merchantId']), 'orderId' => 'OXYVAL' . strtoupper(bin2hex(random_bytes(5)))]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Paytm could not be reached: ' . $e->getMessage()];
        }
        $code = (string)($res['resultInfo']['resultCode'] ?? '');
        $msg = (string)($res['resultInfo']['resultMsg'] ?? '');
        if ($code === '334' || stripos($msg, 'invalid order') !== false) {
            return ['ok' => true, 'message' => 'Paytm accepted the MID and checksum (an unknown test order was correctly reported as invalid).'];
        }
        return ['ok' => false, 'message' => 'Paytm did not accept the credentials' . ($msg !== '' ? ': ' . $msg . ($code !== '' ? " ({$code})" : '') : '.')];
    }
}

// ==========================================================================
// Registry, credential store and validation
// ==========================================================================

function oxyfitGatewayAdapter(string $provider): OxyfitGatewayAdapter
{
    switch (strtolower($provider)) {
        case 'razorpay': return new OxyfitRazorpayGateway();
        case 'stripe': return new OxyfitStripeGateway();
        case 'cashfree': return new OxyfitCashfreeGateway();
        case 'billdesk': return new OxyfitBillDeskGateway();
        case 'paytm': return new OxyfitPaytmGateway();
    }
    throw new InvalidArgumentException('Unsupported payment gateway provider.');
}

function oxyfitIsGatewayProvider(string $provider): bool
{
    return in_array(strtolower($provider), OXYFIT_GATEWAY_PROVIDERS, true);
}

function oxyfitGatewayCredKey(string $provider, string $mode): string
{
    return 'paymentGatewayCreds:' . $provider . ':' . $mode;
}

function oxyfitGatewayStatusKey(string $provider, string $mode): string
{
    return 'paymentGatewayStatus:' . $provider . ':' . $mode;
}

function oxyfitGatewayConfigGet(PDO $db, string $key): ?string
{
    $st = $db->prepare('SELECT `value` FROM config WHERE `key` = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

function oxyfitGatewayConfigSet(PDO $db, string $key, string $value): void
{
    $prefix = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
    $db->prepare("{$prefix} config (`key`, `value`) VALUES (?, ?)")->execute([$key, $value]);
}

/** Stored credential values (decrypted) for one provider and mode, or null when none were saved. */
function oxyfitGatewayStoredCreds(PDO $db, string $provider, string $mode): ?array
{
    $raw = oxyfitGatewayConfigGet($db, oxyfitGatewayCredKey($provider, $mode));
    if ($raw === null || $raw === '') return null;
    $dec = json_decode((string)oxyfitDecryptSecret($raw), true);
    return is_array($dec) ? $dec : null;
}

function oxyfitGatewayStatus(PDO $db, string $provider, string $mode): array
{
    $raw = oxyfitGatewayConfigGet($db, oxyfitGatewayStatusKey($provider, $mode));
    $dec = $raw !== null ? json_decode($raw, true) : null;
    return is_array($dec) ? $dec : ['state' => 'awaiting_configuration', 'message' => '', 'checkedAt' => null];
}

function oxyfitGatewaySetStatus(PDO $db, string $provider, string $mode, string $state, string $message, ?array $actor = null): array
{
    $row = ['state' => $state, 'message' => mb_substr($message, 0, 300), 'checkedAt' => gmdate('c'), 'checkedBy' => (string)($actor['username'] ?? 'system')];
    oxyfitGatewayConfigSet($db, oxyfitGatewayStatusKey($provider, $mode), json_encode($row));
    return $row;
}

function oxyfitGatewayRequiredPresent(string $provider, array $creds): bool
{
    foreach (oxyfitGatewayAdapter($provider)->credentialFields() as $field => $meta) {
        if (!empty($meta['required']) && trim((string)($creds[$field] ?? '')) === '') return false;
    }
    return true;
}

/**
 * Saves credentials for one provider/mode. Empty or masked values keep the stored value.
 * Any change resets the validation state so the gateway has to be validated again.
 * @return array{changed:bool,creds:array}
 */
function oxyfitGatewaySaveCreds(PDO $db, string $provider, string $mode, array $input, ?array $actor = null): array
{
    $adapter = oxyfitGatewayAdapter($provider);
    $current = oxyfitGatewayStoredCreds($db, $provider, $mode) ?? [];
    $next = $current;
    $mask = '••••••••';
    foreach ($adapter->credentialFields() as $field => $meta) {
        if (!array_key_exists($field, $input)) continue;
        $val = trim((string)$input[$field]);
        if (!empty($meta['secret']) && ($val === '' || $val === $mask || strpos($val, 'enc:v1:') === 0)) continue;
        $next[$field] = $val;
    }
    $changed = $next !== $current;
    if ($changed) {
        oxyfitGatewayConfigSet($db, oxyfitGatewayCredKey($provider, $mode), oxyfitEncryptSecret(json_encode($next)));
        $state = oxyfitGatewayRequiredPresent($provider, $next) ? 'awaiting_validation' : 'awaiting_configuration';
        oxyfitGatewaySetStatus($db, $provider, $mode, $state, $state === 'awaiting_validation' ? 'Credentials changed; validate them before activating.' : 'Required credentials are missing.', $actor);
    }
    oxyfitGatewayConfigSet($db, 'paymentGatewayCredsVersion', '2');
    return ['changed' => $changed, 'creds' => $next];
}

/** Runs the provider's authenticated check and records the result (never logs secrets). */
function oxyfitGatewayValidate(PDO $db, string $provider, string $mode, ?array $actor = null): array
{
    $settings = getPaymentGatewaySettings($db, $provider, $mode);
    if (!$settings['providerReady']) {
        return oxyfitGatewaySetStatus($db, $provider, $mode, 'awaiting_configuration', 'Required credentials are missing.', $actor) + ['ok' => false];
    }
    try {
        $res = oxyfitGatewayAdapter($provider)->validateCredentials($settings);
    } catch (Throwable $e) {
        $res = ['ok' => false, 'message' => 'Validation failed: ' . $e->getMessage()];
    }
    $row = oxyfitGatewaySetStatus($db, $provider, $mode, $res['ok'] ? 'validated' : 'validation_failed', (string)$res['message'], $actor);
    if (function_exists('logAudit')) {
        logAudit('settings', $res['ok'] ? 'payment_gateway_validated' : 'payment_gateway_validation_failed', 'config', "payment_gateway:{$provider}:{$mode}",
            ucfirst($provider) . " {$mode} credentials " . ($res['ok'] ? 'validated' : 'failed validation') . '.', ['provider' => $provider, 'mode' => $mode], $actor);
    }
    return $row + ['ok' => (bool)$res['ok']];
}

/** Public, secret-free summary of every provider/mode for the settings screen. */
function oxyfitGatewayOverview(PDO $db): array
{
    $out = [];
    foreach (OXYFIT_GATEWAY_PROVIDERS as $p) {
        $adapter = oxyfitGatewayAdapter($p);
        $modes = [];
        foreach (OXYFIT_GATEWAY_MODES as $m) {
            $s = getPaymentGatewaySettings($db, $p, $m);
            $configured = [];
            $values = [];
            foreach ($adapter->credentialFields() as $field => $meta) {
                $configured[$field] = trim((string)($s[$field] ?? '')) !== '';
                if (empty($meta['secret'])) $values[$field] = (string)($s[$field] ?? '');
            }
            $modes[$m] = ['credentialsComplete' => (bool)$s['providerReady'], 'configured' => $configured, 'values' => $values, 'validation' => $s['validation']];
        }
        $out[$p] = ['label' => $adapter->label(), 'capabilities' => $adapter->capabilities(), 'fields' => $adapter->credentialFields(), 'modes' => $modes];
    }
    return $out;
}

/** Header map with lower-case names for adapters. */
function oxyfitGatewayRequestHeaders(): array
{
    $h = [];
    foreach ($_SERVER as $k => $v) {
        if (strpos($k, 'HTTP_') === 0) $h[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
    }
    return $h;
}

/**
 * Records a verified webhook delivery. Returns false when the same event was already
 * processed, so duplicates are acknowledged without being applied twice.
 */
function oxyfitGatewayWebhookClaim(PDO $db, string $provider, string $eventKey, string $eventType, string $rawBody): array
{
    $key = $eventKey !== '' ? $eventKey : 'sha256:' . hash('sha256', $rawBody);
    $id = 'whe_' . bin2hex(random_bytes(8));
    try {
        $db->prepare('INSERT INTO payment_webhook_events (id, provider, eventKey, eventType, outcome, attempts, receivedAt, updatedAt) VALUES (?, ?, ?, ?, ?, 1, ?, ?)')
            ->execute([$id, $provider, mb_substr($key, 0, 190), mb_substr($eventType, 0, 80), 'processing', gmdate('c'), gmdate('c')]);
        return ['id' => $id, 'duplicate' => false];
    } catch (PDOException $e) {
        $st = $db->prepare('SELECT id, outcome FROM payment_webhook_events WHERE provider = ? AND eventKey = ?');
        $st->execute([$provider, mb_substr($key, 0, 190)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!$row) throw $e;
        $db->prepare('UPDATE payment_webhook_events SET attempts = attempts + 1, updatedAt = ? WHERE id = ?')->execute([gmdate('c'), $row['id']]);
        return ['id' => (string)$row['id'], 'duplicate' => in_array((string)$row['outcome'], ['processed', 'ignored'], true)];
    }
}

function oxyfitGatewayWebhookFinish(PDO $db, string $id, string $outcome, string $orderId = '', string $note = ''): void
{
    $db->prepare('UPDATE payment_webhook_events SET outcome = ?, orderId = ?, note = ?, updatedAt = ? WHERE id = ?')
        ->execute([$outcome, $orderId !== '' ? $orderId : null, mb_substr($note, 0, 300), gmdate('c'), $id]);
}
