<?php
// OxyFit - Payment Gateways Service (BillDesk, Razorpay, Stripe, Cashfree, Paytm, UPI)

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/ledger.php';

// ==========================================================================
// BILLDESK JWS & API HELPERS (HS256 Protocol)
// ==========================================================================

function billdeskSignJws(array $payload, string $clientId, string $hmacKey) {
    $header = [
        'alg' => 'HS256',
        'clientid' => $clientId
    ];
    $h = oxyfitBase64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES));
    $p = oxyfitBase64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $sig = oxyfitBase64UrlEncode(hash_hmac('sha256', "$h.$p", $hmacKey, true));
    return "$h.$p.$sig";
}

function billdeskVerifyJws(string $token, string $hmacKey) {
    if (trim($hmacKey) === '') {
        throw new Exception('BillDesk HMAC key not configured; refusing to verify unsigned JWS.');
    }
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        throw new Exception('Invalid JWS token format.');
    }
    [$h, $p, $s] = $parts;
    $calcSig = oxyfitBase64UrlEncode(hash_hmac('sha256', "$h.$p", $hmacKey, true));
    if (!hash_equals($calcSig, $s)) {
        throw new Exception('BillDesk JWS signature verification failed.');
    }
    $payloadJson = oxyfitBase64UrlDecode($p);
    $data = json_decode($payloadJson, true);
    if (!is_array($data)) {
        throw new Exception('Invalid JSON payload in BillDesk JWS response.');
    }
    return $data;
}

function billdeskApiBase(array $config): string {
    return (($config['mode'] ?? 'test') === 'live') ? 'https://api.billdesk.com' : 'https://uat1.billdesk.com/u2';
}

/** Signed BillDesk request. Returns the HTTP status, decoded data and whether the response JWS verified. */
function billdeskRequest(string $endpointUrl, array $requestBody, array $gatewayConfig): array {
    $clientId = trim((string)($gatewayConfig['clientId'] ?? ''));
    $hmacKey = (string)($gatewayConfig['hmacKey'] ?? '');
    if ($clientId === '' || $hmacKey === '') {
        throw new Exception('BillDesk client ID or HMAC key not configured.');
    }
    $headers = [
        'Content-Type: application/jose',
        'Accept: application/jose',
        'BD-Traceid: OXY' . strtoupper(bin2hex(random_bytes(8))),
        'BD-Timestamp: ' . gmdate('YmdHis'),
    ];
    try {
        $res = oxyfitPaymentHttp('POST', $endpointUrl, $headers, billdeskSignJws($requestBody, $clientId, $hmacKey));
    } catch (RuntimeException $e) {
        throw new Exception('BillDesk API network error: ' . $e->getMessage());
    }
    $raw = trim($res['body']);
    $data = null;
    $signed = false;
    if ($raw !== '' && substr_count($raw, '.') === 2 && strpos($raw, '{') === false) {
        try {
            $data = billdeskVerifyJws($raw, $hmacKey);
            $signed = true;
        } catch (Throwable $e) {
            $data = null;
        }
    }
    if ($data === null) {
        $dec = json_decode($raw, true);
        $data = is_array($dec) ? $dec : ['message' => mb_substr($raw, 0, 200)];
    }
    return ['status' => (int)$res['status'], 'data' => $data, 'signed' => $signed];
}

function billdeskApiCall(string $endpointUrl, array $requestBody, array $gatewayConfig) {
    $res = billdeskRequest($endpointUrl, $requestBody, $gatewayConfig);
    if ($res['status'] < 200 || $res['status'] >= 300) {
        $d = $res['data'];
        throw new Exception((string)($d['message'] ?? $d['error_description'] ?? ('BillDesk request failed with HTTP ' . $res['status'])));
    }
    if (!$res['signed']) {
        throw new Exception('BillDesk response signature could not be verified.');
    }
    return $res['data'];
}

function billdeskCreateOrder(array $opts, array $config) {
    $isLive = ($config['mode'] ?? 'test') === 'live';
    $url = billdeskApiBase($config) . '/payments/ve1_2/orders/create';

    $mercid = trim($config['merchantId'] ?? '');
    $rawOrderId = trim($opts['orderId'] ?? '');
    // In UAT, BillDesk often requires the merchant-configured order id prefix (e.g. "OXYFIT").
    $uatPrefix = trim((string)($config['uatPrefix'] ?? ''));
    if (!$isLive && $uatPrefix !== '' && strpos($rawOrderId, $uatPrefix) !== 0) {
        $orderId = $uatPrefix . $rawOrderId;
    } else {
        $orderId = $rawOrderId;
    }
    $amount = round((float)($opts['amount'] ?? 0), 2);
    $ru = trim($opts['returnUrl'] ?? '');
    $currencyCode = ($config['currency'] ?? 'INR') === 'INR' ? '356' : (string)($config['currency'] ?? '356');

    $req = [
        'mercid' => $mercid,
        'orderid' => $orderId,
        'order_date' => gmdate('c'),
        'amount' => number_format($amount, 2, '.', ''),
        'currency' => $currencyCode,
        'ru' => $ru,
        'additional_info' => [
            'additional_info1' => $opts['studentId'] ?? 'student',
            'additional_info2' => $opts['institutionId'] ?? 'inst_default',
            'additional_info3' => $opts['localOrderId'] ?? $rawOrderId
        ],
        'itemcode' => trim($config['itemCode'] ?? 'DIRECT'),
        'device' => [
            'init_channel' => 'internet',
            'ip' => getClientIp(),
            'user_agent' => getClientUserAgent()
        ]
    ];
    $customer = array_filter([
        'first_name' => trim((string)($opts['customerName'] ?? '')),
        'email' => trim((string)($opts['customerEmail'] ?? '')),
        'mobile' => trim((string)($opts['customerPhone'] ?? '')),
    ], static fn($v) => $v !== '');
    if ($customer) $req['customer'] = $customer;

    $res = billdeskApiCall($url, $req, $config);
    $bdOrderId = $res['bdorderid'] ?? ($res['orderid'] ?? '');
    $authToken = '';
    $redirectUrl = '';

    if (!empty($res['links']) && is_array($res['links'])) {
        foreach ($res['links'] as $link) {
            $rel = strtolower($link['rel'] ?? '');
            $method = strtoupper($link['http_method'] ?? $link['method'] ?? 'GET');
            if ($rel === 'order' || $method === 'POST') {
                $authToken = $link['headers']['authorization'] ?? ($link['headers']['Authorization'] ?? '');
            }
            if ($method === 'GET' && !empty($link['href'])) {
                $redirectUrl = $link['href'];
            }
        }
    }

    return [
        'orderid' => $res['orderid'] ?? $orderId,
        'providerOrderId' => $res['orderid'] ?? $orderId,
        'bdOrderId' => $bdOrderId,
        'authToken' => $authToken,
        'redirectUrl' => $redirectUrl,
        'amount' => number_format($amount, 2, '.', ''),
        'currency' => $currencyCode,
        'raw' => $res
    ];
}

function billdeskVerifyTransactionStatus(string $orderId, array $config) {
    $url = billdeskApiBase($config) . '/payments/ve1_2/transactions/get';
    $mercid = trim($config['merchantId'] ?? '');

    $req = [
        'mercid' => $mercid,
        'orderid' => $orderId
    ];

    $res = billdeskApiCall($url, $req, $config);
    $authStatus = $res['auth_status'] ?? '';
    $txnId = $res['transactionid'] ?? '';
    $desc = $res['transaction_error_desc'] ?? '';

    $statusMap = [
        '0300' => 'succeeded',
        '0002' => 'pending',
        '0399' => 'failed',
        'NA' => 'failed'
    ];
    $status = $statusMap[$authStatus] ?? 'failed';
    $amount = null;
    foreach (['amount', 'transaction_amount', 'txn_amount', 'amount_paid'] as $ak) {
        if (isset($res[$ak]) && is_numeric($res[$ak]) && (float)$res[$ak] > 0) {
            $amount = (float)$res[$ak];
            break;
        }
    }
    return [
        'status' => $status,
        'authStatus' => $authStatus,
        'transactionId' => $txnId,
        'description' => $desc,
        'amount' => $amount,
        'raw' => $res
    ];
}

// ==========================================================================
// PAYMENT GATEWAY & ORDER MANAGEMENT HELPERS
// ==========================================================================

/**
 * Gateway settings for the active provider/mode, or for an explicit provider/mode (used to
 * verify, refund or reconcile an order taken through a provider that is no longer active).
 * Credentials come from the per-provider store; installations upgraded from the single
 * credential set keep using it for the provider/mode it was saved for until re-saved.
 */
function getPaymentGatewaySettings(PDO $db, ?string $provider = null, ?string $mode = null) {
    $cfg = [];
    foreach ($db->query("SELECT `key`, `value` FROM config WHERE `key` LIKE 'paymentGateway%'")->fetchAll() as $r) {
        $cfg[$r['key']] = $r['value'];
    }
    $activeProvider = strtolower((string)($cfg['paymentGatewayProvider'] ?? 'razorpay'));
    $activeMode = ($cfg['paymentGatewayMode'] ?? 'test') === 'live' ? 'live' : 'test';
    $provider = strtolower($provider ?? $activeProvider);
    $mode = ($mode ?? $activeMode) === 'live' ? 'live' : 'test';
    $isActive = $provider === $activeProvider && $mode === $activeMode;
    $isLive = $mode === 'live';

    $stored = null;
    $rawStored = $cfg['paymentGatewayCreds:' . $provider . ':' . $mode] ?? '';
    if ($rawStored !== '') {
        $dec = json_decode((string)oxyfitDecryptSecret($rawStored), true);
        $stored = is_array($dec) ? $dec : null;
    }
    $source = 'store';
    if ($stored === null && $isActive && ($cfg['paymentGatewayCredsVersion'] ?? '') !== '2') {
        $source = 'legacy';
        $keyId = (string)($cfg['paymentGatewayKeyId'] ?? '');
        $keySecret = oxyfitDecryptSecret($cfg['paymentGatewayKeySecret'] ?? '');
        $dec = static fn(string $k, string $fallback) => ($cfg[$k] ?? '') === '' ? $fallback : oxyfitDecryptSecret($cfg[$k]);
        $stored = [
            'keyId' => $keyId,
            'keySecret' => $keySecret,
            'clientId' => $dec('paymentGatewayClientId', $keyId),
            'hmacKey' => $dec('paymentGatewayHmacKey', $keySecret),
            'merchantId' => $dec('paymentGatewayMerchantId', $keyId),
            'webhookSecret' => $dec('paymentGatewayWebhookSecret', $keySecret),
        ];
    }
    $stored = $stored ?? [];
    $statusRaw = $cfg['paymentGatewayStatus:' . $provider . ':' . $mode] ?? '';
    $validation = $statusRaw !== '' ? json_decode($statusRaw, true) : null;
    if (!is_array($validation)) {
        $validation = $source === 'legacy' && trim((string)($stored['keyId'] ?? '')) !== ''
            ? ['state' => 'legacy_unverified', 'message' => 'Saved before credential validation existed; validate to confirm.', 'checkedAt' => null]
            : ['state' => 'awaiting_configuration', 'message' => '', 'checkedAt' => null];
    }

    $sdkBaseDefault = $isLive
        ? 'https://pay.billdesk.com/jssdk/v1/dist/'
        : 'https://uat.billdesk.com/jssdk/v1/dist/';
    $ready = in_array($provider, OXYFIT_GATEWAY_PROVIDERS, true) && oxyfitGatewayRequiredPresent($provider, $stored);
    $validated = in_array((string)($validation['state'] ?? ''), OXYFIT_GATEWAY_VALID_STATES, true);
    $flag = ($cfg['paymentGatewayEnabled'] ?? 'false') === 'true';

    return [
        'enabled' => $isActive && $flag && $ready && $validated,
        'active' => $isActive,
        'provider' => $provider,
        'mode' => $mode,
        'keyId' => (string)($stored['keyId'] ?? ''),
        'keySecret' => (string)($stored['keySecret'] ?? ''),
        'clientId' => (string)($stored['clientId'] ?? ''),
        'hmacKey' => (string)($stored['hmacKey'] ?? ''),
        'merchantId' => (string)($stored['merchantId'] ?? ''),
        'webhookSecret' => (string)(($stored['webhookSecret'] ?? '') !== '' ? $stored['webhookSecret'] : ($provider === 'cashfree' ? ($stored['keySecret'] ?? '') : '')),
        'website' => (string)($stored['website'] ?? ''),
        'itemCode' => $cfg['paymentGatewayItemCode'] ?? 'DIRECT',
        'uatPrefix' => $cfg['paymentGatewayUatPrefix'] ?? '',
        'merchantLogo' => $cfg['paymentGatewayMerchantLogo'] ?? '',
        'sdkBase' => ($cfg['paymentGatewaySdkBase'] ?? '') !== '' ? $cfg['paymentGatewaySdkBase'] : $sdkBaseDefault,
        'childWindow' => ($cfg['paymentGatewayChildWindow'] ?? 'false') === 'true',
        'retryCount' => $cfg['paymentGatewayRetryCount'] ?? '3',
        'currency' => $cfg['paymentGatewayCurrency'] ?? 'INR',
        'providerReady' => $ready,
        'validation' => $validation,
        'credentialsSource' => $source,
    ];
}

function paymentProviderPublicInfo(string $siteUrl) {
    $siteUrl = rtrim($siteUrl, '/');
    return [
        'razorpay' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/razorpay',
            'returnUrl' => $siteUrl . '/api/public/payment-return/razorpay'
        ],
        'stripe' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/stripe',
            'returnUrl' => $siteUrl . '/api/public/payment-return/stripe'
        ],
        'cashfree' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/cashfree',
            'returnUrl' => $siteUrl . '/api/public/payment-return/cashfree'
        ],
        'billdesk' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/billdesk',
            'returnUrl' => $siteUrl . '/api/public/payment-return/billdesk'
        ],
        'paytm' => [
            'webhookUrl' => $siteUrl . '/api/public/payment-webhook/paytm',
            'returnUrl' => $siteUrl . '/api/public/payment-return/paytm'
        ]
    ];
}

// ==========================================================================
// EXTENDED PAYMENT GATEWAY SETTINGS
// ==========================================================================

function providerCredentialReady(string $provider, array $creds): bool {
    return in_array($provider, OXYFIT_GATEWAY_PROVIDERS, true) && oxyfitGatewayRequiredPresent($provider, $creds);
}

/** Gateways whose hosted checkout offers Indian net banking. */
const OXYFIT_NETBANKING_GATEWAYS = ['razorpay', 'cashfree', 'billdesk', 'paytm'];

function oxyfitGatewaySupportsNetBanking(array $settings): bool {
    return !empty($settings['enabled']) && !empty($settings['providerReady'])
        && in_array(strtolower((string)($settings['provider'] ?? '')), OXYFIT_NETBANKING_GATEWAYS, true);
}

/** Net banking is offered only when the organisation allows it and a ready gateway can process it. */
function oxyfitNetBankingAvailable(array $instInfo, array $gatewaySettings): bool {
    $toggle = !array_key_exists('netBankingEnabled', $instInfo) || (int)$instInfo['netBankingEnabled'] === 1 || $instInfo['netBankingEnabled'] === true;
    return $toggle && oxyfitGatewaySupportsNetBanking($gatewaySettings);
}

// ==========================================================================
// RAZORPAY
// ==========================================================================

// --------------------------------------------------------------------------------------
// HTTP transport shared by the refund adapters. Tests may install a stub only when the
// application runs in the test environment.
// --------------------------------------------------------------------------------------

function oxyfitPaymentHttp(string $method, string $url, array $headers, ?string $body = null): array {
    $stub = $GLOBALS['OXYFIT_PAYMENT_HTTP_STUB'] ?? null;
    if (is_callable($stub) && getenv('OXYFIT_ENV') === 'test') {
        return $stub($method, $url, $headers, $body);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_CUSTOMREQUEST => $method,
    ]);
    if ($body !== null && $method !== 'GET') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    if ($raw === false) {
        throw new RuntimeException('Payment provider network error: ' . $err);
    }
    return ['status' => $status, 'body' => (string)$raw];
}

function razorpayApiCall(string $path, array $params = [], array $config = [], $method = 'POST') {
    $keyId = trim((string)($config['keyId'] ?? ''));
    $keySecret = trim((string)($config['keySecret'] ?? ''));
    if ($keyId === '' || $keySecret === '') {
        throw new Exception('Razorpay key id or secret not configured.');
    }
    $url = 'https://api.razorpay.com/v1/' . ltrim($path, '/');
    $body = null;
    if ($method === 'POST') {
        $body = json_encode($params);
    } elseif (!empty($params)) {
        $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
    }
    try {
        $res = oxyfitPaymentHttp($method === 'POST' ? 'POST' : 'GET', $url, [
            'Authorization: Basic ' . base64_encode("$keyId:$keySecret"),
            'Content-Type: application/json'
        ], $body);
    } catch (RuntimeException $e) {
        throw new Exception('Razorpay API network error: ' . $e->getMessage());
    }
    $raw = $res['body'];
    $httpCode = $res['status'];
    $dec = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($dec) ? ($dec['error']['description'] ?? $dec['error'] ?? 'Razorpay request failed') : 'Razorpay request failed';
        throw new Exception(is_string($msg) ? $msg : 'Razorpay request failed with HTTP ' . $httpCode);
    }
    return is_array($dec) ? $dec : ['raw' => $raw];
}

function razorpayCreateOrder(array $opts, array $config): array {
    $amount = round((float)($opts['amount'] ?? 0), 2);
    $receipt = trim((string)($opts['orderId'] ?? 'order_' . bin2hex(random_bytes(6))));
    $res = razorpayApiCall('/orders', [
        'amount' => (int)($amount * 100),
        'currency' => $opts['currency'] ?? 'INR',
        'receipt' => $receipt,
        'notes' => [
            'student_id' => $opts['studentId'] ?? '',
            'institution_id' => $opts['institutionId'] ?? '',
            'branch_id' => $opts['branchId'] ?? '',
            'customer_name' => $opts['customerName'] ?? '',
            'customer_email' => $opts['customerEmail'] ?? ''
        ]
    ], $config);
    return [
        'orderId' => $res['id'] ?? '',
        'providerOrderId' => $res['id'] ?? '',
        'amount' => (int)($res['amount'] ?? 0),
        'currency' => $res['currency'] ?? 'INR',
        'keyId' => $config['keyId'] ?? '',
        'raw' => $res
    ];
}

function razorpayVerifyWebhookSignature(string $rawBody, string $signature, string $webhookSecret): bool {
    if ($signature === '' || $webhookSecret === '') {
        return false;
    }
    $calc = hash_hmac('sha256', $rawBody, $webhookSecret);
    return hash_equals($calc, $signature);
}

function razorpayVerifyPayment(string $paymentId, array $config): array {
    $res = razorpayApiCall('/payments/' . $paymentId, [], $config, 'GET');
    $status = strtolower($res['status'] ?? '');
    $mapped = $status === 'captured' ? 'succeeded' : ($status === 'failed' ? 'failed' : 'pending');
    return [
        'status' => $mapped,
        'transactionId' => $res['id'] ?? $paymentId,
        'orderId' => $res['order_id'] ?? '',
        'amount' => round(((int)($res['amount'] ?? 0)) / 100, 2),
        'amountMinor' => (int)($res['amount'] ?? 0),
        'currency' => $res['currency'] ?? 'INR',
        'raw' => $res
    ];
}

function razorpayVerifyOrderPayments(string $orderId, array $config): array {
    $res = razorpayApiCall('/orders/' . $orderId . '/payments', [], $config, 'GET');
    $items = $res['items'] ?? [];
    $latest = null;
    foreach ($items as $it) {
        if (strtolower((string)($it['status'] ?? '')) === 'captured') {
            $latest = $it;
            break;
        }
        if ($latest === null || ($it['created_at'] ?? 0) > ($latest['created_at'] ?? 0)) {
            $latest = $it;
        }
    }
    if ($latest === null) {
        return ['status' => 'pending', 'transactionId' => '', 'amount' => 0, 'raw' => $res];
    }
    $status = strtolower($latest['status'] ?? '');
    $mapped = $status === 'captured' ? 'succeeded' : ($status === 'failed' ? 'failed' : 'pending');
    return [
        'status' => $mapped,
        'transactionId' => $latest['id'] ?? '',
        'orderId' => $latest['order_id'] ?? $orderId,
        'amount' => round(((int)($latest['amount'] ?? 0)) / 100, 2),
        'amountMinor' => (int)($latest['amount'] ?? 0),
        'currency' => $latest['currency'] ?? 'INR',
        'raw' => $latest
    ];
}

// ==========================================================================
// STRIPE
// ==========================================================================

function stripeCreateCheckoutSession(array $opts, array $config): array {
    $secretKey = trim((string)($config['keySecret'] ?? $config['keyId'] ?? ''));
    if ($secretKey === '') {
        throw new Exception('Stripe secret key not configured.');
    }
    $amount = (int)round(((float)($opts['amount'] ?? 0)) * 100);
    $post = [];
    $post[] = 'success_url=' . rawurlencode(trim((string)($opts['successUrl'] ?? '')) . '?session_id={CHECKOUT_SESSION_ID}');
    $post[] = 'cancel_url=' . rawurlencode(trim((string)($opts['cancelUrl'] ?? '')));
    $post[] = 'line_items[0][price_data][currency]=' . rawurlencode($opts['currency'] ?? 'inr');
    $post[] = 'line_items[0][price_data][product_data][name]=' . rawurlencode($opts['customerName'] ?? 'OxyFit Fee Payment');
    $post[] = 'line_items[0][price_data][unit_amount]=' . (int)$amount;
    $post[] = 'line_items[0][quantity]=1';
    $post[] = 'mode=payment';
    if ($opts['orderId'] !== '') {
        $post[] = 'client_reference_id=' . rawurlencode($opts['orderId']);
    }
    $metadata = [
        'student_id' => $opts['studentId'] ?? '',
        'institution_id' => $opts['institutionId'] ?? '',
        'order_id' => $opts['orderId'] ?? ''
    ];
    foreach ($metadata as $mk => $mv) {
        if ($mv !== '') {
            $post[] = 'metadata[' . rawurlencode($mk) . ']=' . rawurlencode((string)$mv);
        }
    }
    $headers = [
        'Authorization: Bearer ' . $secretKey,
        'Content-Type: application/x-www-form-urlencoded'
    ];
    if (($opts['orderId'] ?? '') !== '') {
        $headers[] = 'Idempotency-Key: oxyfit-checkout-' . $opts['orderId'];
    }
    try {
        $res = oxyfitPaymentHttp('POST', 'https://api.stripe.com/v1/checkout/sessions', $headers, implode('&', $post));
    } catch (RuntimeException $e) {
        throw new Exception('Stripe API network error: ' . $e->getMessage());
    }
    $raw = $res['body'];
    $httpCode = $res['status'];
    $dec = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($dec) ? ($dec['error']['message'] ?? 'Stripe request failed') : 'Stripe request failed';
        throw new Exception(is_string($msg) ? $msg : 'Stripe request failed with HTTP ' . $httpCode);
    }
    return [
        'sessionId' => $dec['id'] ?? '',
        'providerOrderId' => $dec['id'] ?? '',
        'redirectUrl' => $dec['url'] ?? '',
        'amount' => (int)($dec['amount_total'] ?? $amount),
        'currency' => $dec['currency'] ?? 'inr',
        'raw' => $dec
    ];
}

function stripeVerifyWebhookSignature(string $rawBody, string $signatureHeader, string $webhookSecret): array {
    if ($signatureHeader === '' || $webhookSecret === '') {
        throw new Exception('Missing Stripe signature or webhook secret.');
    }
    $t = null;
    $v1List = [];
    foreach (explode(',', $signatureHeader) as $part) {
        $part = trim($part);
        if (strpos($part, 't=') === 0) {
            $t = substr($part, 2);
        } elseif (strpos($part, 'v1=') === 0) {
            $v1List[] = substr($part, 3);
        }
    }
    if ($t === null || empty($v1List) || !ctype_digit((string)$t)) {
        throw new Exception('Invalid Stripe signature header.');
    }
    $expected = hash_hmac('sha256', "$t.$rawBody", $webhookSecret);
    $matched = false;
    foreach ($v1List as $candidate) {
        if (hash_equals($expected, $candidate)) { $matched = true; break; }
    }
    if (!$matched) {
        throw new Exception('Stripe webhook signature verification failed.');
    }
    $tolerance = 300;
    if (abs(time() - (int)$t) > $tolerance) {
        throw new Exception('Stripe webhook timestamp outside tolerance.');
    }
    return ['verified' => true];
}

function stripeRetrieveSession(string $sessionId, array $config): array {
    $secretKey = trim((string)($config['keySecret'] ?? $config['keyId'] ?? ''));
    $url = 'https://api.stripe.com/v1/checkout/sessions/' . rawurlencode($sessionId);
    try {
        $res = oxyfitPaymentHttp('GET', $url, ['Authorization: Bearer ' . $secretKey]);
    } catch (RuntimeException $e) {
        throw new Exception('Stripe API network error: ' . $e->getMessage());
    }
    $raw = $res['body'];
    $httpCode = $res['status'];
    $dec = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($dec) ? ($dec['error']['message'] ?? 'Stripe request failed') : 'Stripe request failed';
        throw new Exception(is_string($msg) ? $msg : 'Stripe request failed with HTTP ' . $httpCode);
    }
    $paymentStatus = strtolower($dec['payment_status'] ?? '');
    $sessionStatus = strtolower($dec['status'] ?? '');
    $mapped = $paymentStatus === 'paid' ? 'succeeded' : ($sessionStatus === 'expired' ? 'failed' : 'pending');
    return [
        'status' => $mapped,
        'transactionId' => $dec['payment_intent'] ?? '',
        'amount' => round(((int)($dec['amount_total'] ?? 0)) / 100, 2),
        'amountMinor' => (int)($dec['amount_total'] ?? 0),
        'currency' => $dec['currency'] ?? 'inr',
        'raw' => $dec
    ];
}

// ==========================================================================
// CASHFREE
// ==========================================================================

function cashfreeApiBase(array $config): string {
    return (($config['mode'] ?? 'test') === 'live') ? 'https://api.cashfree.com' : 'https://api-sandbox.cashfree.com';
}

function cashfreeApiCall(string $path, array $params = [], array $config = [], string $method = 'POST'): array {
    $clientId = trim((string)($config['clientId'] ?? $config['keyId'] ?? ''));
    $clientSecret = trim((string)($config['clientSecret'] ?? $config['keySecret'] ?? ''));
    if ($clientId === '' || $clientSecret === '') {
        throw new Exception('Cashfree client id or secret not configured.');
    }
    $url = cashfreeApiBase($config) . '/pg/orders' . $path;
    $headers = [
        'x-client-id: ' . $clientId,
        'x-client-secret: ' . $clientSecret,
        'x-api-version: 2023-08-01',
        'Content-Type: application/json'
    ];
    if ($method === 'GET' && !empty($params)) {
        $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
    }
    try {
        $res = oxyfitPaymentHttp($method === 'GET' ? 'GET' : 'POST', $url, $headers, $method === 'GET' ? null : json_encode($params));
    } catch (RuntimeException $e) {
        throw new Exception('Cashfree API network error: ' . $e->getMessage());
    }
    $raw = $res['body'];
    $httpCode = $res['status'];
    $dec = json_decode($raw, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($dec) ? ($dec['message'] ?? $dec['error'] ?? 'Cashfree request failed') : 'Cashfree request failed';
        throw new Exception(is_string($msg) ? $msg : 'Cashfree request failed with HTTP ' . $httpCode);
    }
    return is_array($dec) ? $dec : ['raw' => $raw];
}

function cashfreeCreateOrder(array $opts, array $config): array {
    $amount = round((float)($opts['amount'] ?? 0), 2);
    $orderId = trim((string)($opts['orderId'] ?? 'cf_' . bin2hex(random_bytes(6))));
    $res = cashfreeApiCall('', [
        'order_amount' => number_format($amount, 2, '.', ''),
        'order_currency' => $opts['currency'] ?? 'INR',
        'order_id' => $orderId,
        'customer_details' => [
            'customer_id' => $opts['studentId'] ?? $opts['customerName'] ?? 'member',
            'customer_name' => $opts['customerName'] ?? 'Member',
            'customer_email' => $opts['customerEmail'] ?? 'member@oxyfit.app',
            'customer_phone' => $opts['customerPhone'] ?? '9999999999'
        ],
        'order_meta' => [
            'return_url' => $opts['returnUrl'] ?? '',
            'payment_modes' => ['upi', 'netbanking', 'card', 'wallet']
        ]
    ], $config, 'POST');
    return [
        'orderId' => $res['order_id'] ?? $orderId,
        'providerOrderId' => $res['order_id'] ?? $orderId,
        'paymentSessionId' => $res['payment_session_id'] ?? '',
        'redirectUrl' => $res['order_meta']['redirect_url'] ?? ($res['order_meta']['return_url'] ?? ''),
        'amount' => number_format($amount, 2, '.', ''),
        'currency' => $res['order_currency'] ?? 'INR',
        'raw' => $res
    ];
}

function cashfreeVerifyWebhookSignature(string $rawBody, string $signature, string $timestamp, string $webhookSecret): bool {
    if ($signature === '' || $timestamp === '' || $webhookSecret === '') {
        return false;
    }
    // Cashfree documents x-webhook-timestamp in epoch milliseconds (13 digits); seconds are accepted too.
    // The signature is computed over the header value exactly as received.
    if (!ctype_digit((string)$timestamp)) {
        return false;
    }
    $sentAt = strlen($timestamp) >= 13 ? intdiv((int)$timestamp, 1000) : (int)$timestamp;
    $tolerance = 300;
    if (abs(time() - $sentAt) > $tolerance) {
        return false;
    }
    $calc = base64_encode(hash_hmac('sha256', $timestamp . $rawBody, $webhookSecret, true));
    return hash_equals($calc, $signature);
}

function cashfreeGetOrder(string $orderId, array $config): array {
    $res = cashfreeApiCall('/' . rawurlencode($orderId), [], $config, 'GET');
    $status = strtoupper((string)($res['order_status'] ?? ''));
    $mapped = $status === 'PAID' ? 'succeeded' : (in_array($status, ['FAILED', 'CANCELLED', 'EXPIRED', 'TERMINATED'], true) ? 'failed' : 'pending');
    return [
        'status' => $mapped,
        'transactionId' => $res['payment_id'] ?? ($res['txn_id'] ?? ($res['cf_payment_id'] ?? '')),
        'orderId' => $res['order_id'] ?? $orderId,
        'amount' => (float)($res['order_amount'] ?? 0),
        'currency' => $res['order_currency'] ?? 'INR',
        'raw' => $res
    ];
}

// ==========================================================================
// UPI PAYLOAD URL
// ==========================================================================

function oxyfitUpiPayloadUrl(array $bank, float $amount, string $customerUpi = ''): string {
    if (!function_exists('oxyfitBuildUpiPayUri')) {
        require_once __DIR__ . '/branch_payments.php';
    }
    $uri = oxyfitBuildUpiPayUri($bank, $amount);
    // Optional customer UPI (payer) is not part of Intent QR; retained for API compatibility.
    unset($customerUpi);
    return $uri;
}

// ==========================================================================
// PAYMENT ORDERS CRUD & IDEMPOTENT COMPLETION
// ==========================================================================

const OXYFIT_PAYMENT_PROOF_MAX_BYTES = 5 * 1024 * 1024;

function oxyfitPaymentProofDir(): string {
    return dirname(__DIR__, 2) . '/uploads/payment_proofs';
}

/**
 * Validates and stores a member-supplied transfer receipt ({name, data: data-URL}).
 * The type is detected from the file contents, not the client-declared MIME.
 * Files are served only through the authorised proof download route.
 */
function oxyfitStorePaymentProof($proof, string $institutionId): ?array {
    if (!is_array($proof) || trim((string)($proof['data'] ?? '')) === '') return null;
    $data = (string)$proof['data'];
    $comma = strpos($data, ',');
    $raw = base64_decode($comma !== false ? substr($data, $comma + 1) : $data, true);
    if ($raw === false || $raw === '') throw new InvalidArgumentException('Payment proof could not be read.');
    if (strlen($raw) > OXYFIT_PAYMENT_PROOF_MAX_BYTES) throw new InvalidArgumentException('Payment proof must be 5 MB or smaller.');
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
    $mime = '';
    if (function_exists('finfo_buffer')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        $mime = (string)finfo_buffer($fi, $raw);
    } elseif (strncmp($raw, '%PDF', 4) === 0) {
        $mime = 'application/pdf';
    } elseif (strncmp($raw, "\x89PNG", 4) === 0) {
        $mime = 'image/png';
    } elseif (strncmp($raw, "\xFF\xD8\xFF", 3) === 0) {
        $mime = 'image/jpeg';
    }
    if (!isset($allowed[$mime])) throw new InvalidArgumentException('Payment proof must be a JPG, PNG, WEBP image or a PDF.');
    $safeInst = preg_replace('/[^A-Za-z0-9_\-]/', '', $institutionId) ?: 'inst';
    $dir = oxyfitPaymentProofDir() . '/' . $safeInst;
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Proof storage is unavailable.');
    $deny = oxyfitPaymentProofDir() . '/.htaccess';
    if (!is_file($deny)) @file_put_contents($deny, "Require all denied\nDeny from all\n");
    $stored = 'p_' . bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    if (@file_put_contents($dir . '/' . $stored, $raw) === false) throw new RuntimeException('Payment proof could not be saved.');
    $name = preg_replace('/[^\w .\-()]/u', '', (string)($proof['name'] ?? 'proof')) ?: 'proof';
    return ['storedName' => $safeInst . '/' . $stored, 'name' => mb_substr($name, 0, 120), 'mime' => $mime, 'size' => strlen($raw), 'sha256' => hash('sha256', $raw), 'uploadedAt' => gmdate('c')];
}

function oxyfitPaymentProofPath(array $proof): ?string {
    $rel = (string)($proof['storedName'] ?? '');
    if (!preg_match('#^[A-Za-z0-9_\-]+/p_[a-f0-9]{32}\.(jpg|png|webp|pdf)$#', $rel)) return null;
    $path = oxyfitPaymentProofDir() . '/' . $rel;
    return is_file($path) ? $path : null;
}

function oxyfitCreatePaymentOrder(PDO $db, array $opts): array {
    $orderId = trim((string)($opts['id'] ?? 'ord_' . bin2hex(random_bytes(8))));
    $referenceKey = trim((string)($opts['referenceKey'] ?? ("order:{$orderId}")));
    if ($referenceKey === '') {
        $referenceKey = "order:{$orderId}";
    }
    $providerOrderId = $opts['providerOrderId'] ?? null;
    $providerTransactionId = $opts['providerTransactionId'] ?? null;
    if ($providerOrderId === '') { $providerOrderId = null; }
    if ($providerTransactionId === '') { $providerTransactionId = null; }
    $stmt = $db->prepare("INSERT INTO payment_orders (
        id, institutionId, branchId, userId, studentId, studentName, invoiceId,
        provider, providerMode, orderMode, orderAmount, discount, finalPaid,
        paymentMethod, paymentInstructions, upiId, upiPayloadUrl, referenceKey,
        providerOrderId, providerTransactionId, providerAuthToken, providerRedirectUrl,
        providerPayload, status, currency, transactionRef, customerUpi, failureReason,
        expiresAt, recordedInvoiceId, createdBy, createdAt, updatedAt
    ) VALUES (
        :id, :institutionId, :branchId, :userId, :studentId, :studentName, :invoiceId,
        :provider, :providerMode, :orderMode, :orderAmount, :discount, :finalPaid,
        :paymentMethod, :paymentInstructions, :upiId, :upiPayloadUrl, :referenceKey,
        :providerOrderId, :providerTransactionId, :providerAuthToken, :providerRedirectUrl,
        :providerPayload, :status, :currency, :transactionRef, :customerUpi, :failureReason,
        :expiresAt, :recordedInvoiceId, :createdBy, :createdAt, :updatedAt
    )");
    $now = gmdate('c');
    $expiresAt = $opts['expiresAt'] ?? gmdate('c', strtotime('+30 minutes'));
    $stmt->execute([
        ':id' => $orderId,
        ':institutionId' => $opts['institutionId'] ?? 'inst_default',
        ':branchId' => $opts['branchId'] ?? oxyfitResolveDefaultBranchId($db, $opts['institutionId'] ?? null),
        ':userId' => $opts['userId'] ?? null,
        ':studentId' => $opts['studentId'] ?? null,
        ':studentName' => $opts['studentName'] ?? '',
        ':invoiceId' => $opts['invoiceId'] ?? null,
        ':provider' => $opts['provider'],
        ':providerMode' => $opts['providerMode'] ?? 'test',
        ':orderMode' => $opts['orderMode'] ?? 'upi',
        ':orderAmount' => (float)($opts['orderAmount'] ?? 0),
        ':discount' => (float)($opts['discount'] ?? 0),
        ':finalPaid' => (float)($opts['finalPaid'] ?? 0),
        ':paymentMethod' => $opts['paymentMethod'] ?? null,
        ':paymentInstructions' => $opts['paymentInstructions'] ?? null,
        ':upiId' => $opts['upiId'] ?? null,
        ':upiPayloadUrl' => $opts['upiPayloadUrl'] ?? null,
        ':referenceKey' => $referenceKey,
        ':providerOrderId' => $providerOrderId,
        ':providerTransactionId' => $providerTransactionId,
        ':providerAuthToken' => $opts['providerAuthToken'] ?? null,
        ':providerRedirectUrl' => $opts['providerRedirectUrl'] ?? null,
        ':providerPayload' => $opts['providerPayload'] ?? null,
        ':status' => 'pending',
        ':currency' => $opts['currency'] ?? 'INR',
        ':transactionRef' => $opts['transactionRef'] ?? null,
        ':customerUpi' => $opts['customerUpi'] ?? null,
        ':failureReason' => null,
        ':expiresAt' => $expiresAt,
        ':recordedInvoiceId' => null,
        ':createdBy' => $opts['createdBy'] ?? 'system',
        ':createdAt' => $now,
        ':updatedAt' => $now
    ]);
    if (!empty($opts['partialApprovalId'])) {
        $db->prepare("UPDATE payment_orders SET partialApprovalId = ? WHERE id = ?")->execute([$opts['partialApprovalId'], $orderId]);
    }
    return oxyfitGetPaymentOrder($db, $orderId);
}

function oxyfitGetPaymentOrder(PDO $db, string $orderId): ?array {
    $stmt = $db->prepare("SELECT * FROM payment_orders WHERE id = ?");
    $stmt->execute([$orderId]);
    return $stmt->fetch() ?: null;
}

function oxyfitCompletePaymentOrder(PDO $db, array $order, array $verified, ?array $actor = null): array {
    if (($order['status'] ?? '') === 'paid') {
        return [
            'alreadyRecorded' => true,
            'orderId' => $order['id'],
            'invoiceId' => $order['recordedInvoiceId'] ?? $order['invoiceId'] ?? '',
            'status' => 'paid'
        ];
    }
    // A late gateway confirmation may legitimately arrive after an earlier failure/expiry
    // (for example a delayed capture or provider retry). Verified amount/currency checks below
    // still apply, and the atomic claim prevents double-recording.
    if (!in_array(($order['status'] ?? 'pending'), ['pending', 'failed', 'expired'], true)) {
        throw new RuntimeException('Payment order is no longer pending (status: ' . ($order['status'] ?? 'unknown') . ').');
    }

    // Verify gateway-confirmed amount & currency against the stored order.
    $expectedPaid = (float)($order['finalPaid'] ?? 0);
    if ($expectedPaid <= 0) { $expectedPaid = (float)($order['orderAmount'] ?? 0); }
    if ($expectedPaid <= 0) {
        throw new RuntimeException('Payment order has no payable amount.');
    }
    // Gateways report amounts either in major units (rupees) or minor units (paise/cents).
    // Prefer amountMinor when supplied and normalize to major units before comparing.
    $verifiedMinor = $verified['amountMinor'] ?? null;
    if ($verifiedMinor !== null && $verifiedMinor !== '' && (float)$verifiedMinor > 0) {
        $verifiedAmount = ((float)$verifiedMinor) / 100;
    } else {
        $verifiedAmount = $verified['amount'] ?? null;
    }
    $provider = strtolower((string)($order['provider'] ?? ''));
    $amountProvided = ($verifiedAmount !== null && $verifiedAmount !== '' && is_numeric($verifiedAmount) && (float)$verifiedAmount > 0);
    // Every gateway must confirm the amount; without it the order stays pending for reconciliation.
    if (!$amountProvided) {
        throw new RuntimeException('Gateway confirmation did not include a verified payment amount.');
    }
    if ($amountProvided && abs((float)$verifiedAmount - $expectedPaid) > 0.01) {
        throw new RuntimeException('Gateway-confirmed amount does not match the payment order.');
    }
    $expectedCurrency = strtoupper((string)($order['currency'] ?? 'INR'));
    $verifiedCurrency = strtoupper((string)($verified['currency'] ?? ''));
    if ($verifiedCurrency !== '' && $verifiedCurrency !== $expectedCurrency) {
        throw new RuntimeException('Gateway-confirmed currency does not match the payment order.');
    }

    $instId = $order['institutionId'] ?? 'inst_default';
    $branchId = $order['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId);
    $studentId = $order['studentId'] ?? '';
    $studentName = $order['studentName'] ?? '';
    $txnId = $verified['transactionId'] ?? ($order['providerOrderId'] ?? '');
    if ($txnId === '' || $txnId === null) {
        $txnId = (string)$order['id'];
    }
    $referenceKey = "pg:{$instId}:{$order['provider']}:{$txnId}";
    $invoiceId = $order['invoiceId'] ?? null;
    if ($invoiceId === null || $invoiceId === '') {
        $invoiceId = generateInvoiceNo($studentId, $branchId, $instId);
    }
    $paymentMethod = ucfirst($order['provider']) . ' Gateway';

    $startedTx = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $startedTx = true;
    }
    try {
        // Atomically claim the order first so concurrent callbacks cannot double-record.
        $claim = $db->prepare("UPDATE payment_orders SET status = 'paid', failureReason = NULL, verifiedAt = :va, updatedAt = :ua WHERE id = :oid AND status IN ('pending', 'failed', 'expired')");
        $claim->execute([
            ':va' => gmdate('c'),
            ':ua' => gmdate('c'),
            ':oid' => $order['id']
        ]);
        if ($claim->rowCount() === 0) {
            $fresh = oxyfitGetPaymentOrder($db, (string)$order['id']);
            if ($startedTx && $db->inTransaction()) { $db->commit(); }
            if (($fresh['status'] ?? '') === 'paid') {
                return [
                    'alreadyRecorded' => true,
                    'orderId' => $order['id'],
                    'invoiceId' => $fresh['recordedInvoiceId'] ?? $fresh['invoiceId'] ?? '',
                    'status' => 'paid'
                ];
            }
            throw new RuntimeException('Payment order is no longer pending (status: ' . ($fresh['status'] ?? 'unknown') . ').');
        }
        $res = recordFeePaymentTransaction([
            'institutionId' => $instId,
            'branchId' => $branchId,
            'studentId' => $studentId,
            'studentName' => $studentName,
            'feeType' => 'tuition',
            'category' => 'Online Gateway Payment (' . ucfirst($order['provider']) . ')',
            'origAmount' => $order['orderAmount'],
            'discount' => $order['discount'],
            'finalPaid' => $order['finalPaid'],
            'paymentMethod' => $paymentMethod,
            'transactionRef' => $referenceKey,
            'date' => date('Y-m-d'),
            'invoiceId' => $invoiceId,
            'referenceKey' => $referenceKey,
            'notes' => 'Verified via ' . ucfirst($order['provider']) . ' payment gateway (order ' . $order['id'] . ').',
            'status' => 'Paid',
            'createdBy' => $actor['username'] ?? 'system'
        ], $actor);
        $db->prepare("UPDATE payment_orders SET recordedInvoiceId = :ri, providerTransactionId = :pt, updatedAt = :ua WHERE id = :oid")
            ->execute([
                ':ri' => $res['invoiceId'] ?? $invoiceId,
                ':pt' => ($verified['transactionId'] ?? $order['providerTransactionId'] ?? null),
                ':ua' => gmdate('c'),
                ':oid' => $order['id']
            ]);
        logAudit('financials', 'payment_recorded', 'financials', $res['invoiceId'] ?? $invoiceId,
            "Online payment verified via {$order['provider']} for order {$order['id']}.", [], $actor, $instId);
        if ($startedTx && $db->inTransaction()) { $db->commit(); }
        return [
            'alreadyRecorded' => false,
            'orderId' => $order['id'],
            'invoiceId' => $res['invoiceId'] ?? $invoiceId,
            'status' => 'paid'
        ];
    } catch (Throwable $e) {
        if ($startedTx && $db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function oxyfitFailPaymentOrder(PDO $db, array $order, string $reason = '', string $finalStatus = 'failed'): array {
    if (in_array(($order['status'] ?? ''), ['paid', 'failed', 'expired'], true)) {
        return ['orderId' => $order['id'], 'status' => $order['status']];
    }
    $finalStatus = $finalStatus === 'expired' ? 'expired' : 'failed';
    $db->prepare("UPDATE payment_orders SET status = :st, failureReason = :fr, updatedAt = :ua WHERE id = :oid AND status = 'pending'")
        ->execute([
            ':st' => $finalStatus,
            ':fr' => $reason,
            ':ua' => gmdate('c'),
            ':oid' => $order['id']
        ]);
    return ['orderId' => $order['id'], 'status' => $finalStatus];
}

require_once __DIR__ . '/payment_gateways.php';
