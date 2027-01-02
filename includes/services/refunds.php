<?php
/**
 * Payment refunds and gateway reconciliation.
 *
 * Original payment orders, invoices and financial rows are never modified or deleted by a
 * refund: each refund is its own record and a successful refund posts one debit entry to the
 * financial ledger (referenceKey "refund:{id}", so it can never be posted twice).
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/payments.php';

const OXYFIT_REFUND_GATEWAYS = ['razorpay', 'stripe', 'cashfree', 'billdesk', 'paytm'];
const OXYFIT_REFUND_OPEN_STATUSES = ['requested', 'approved', 'processing', 'succeeded'];

function oxyfitPaymentHttpJson(string $provider, string $method, string $url, array $headers, ?string $body = null): array {
    $res = oxyfitPaymentHttp($method, $url, $headers, $body);
    $dec = json_decode($res['body'], true);
    if ($res['status'] < 200 || $res['status'] >= 300) {
        $msg = '';
        if (is_array($dec)) {
            $msg = (string)($dec['error']['description'] ?? $dec['error']['message'] ?? $dec['message'] ?? '');
        }
        throw new RuntimeException(ucfirst($provider) . ' refund request failed' . ($msg !== '' ? ': ' . $msg : ' (HTTP ' . $res['status'] . ').'));
    }
    if (!is_array($dec)) {
        throw new RuntimeException(ucfirst($provider) . ' returned an unreadable refund response.');
    }
    return $dec;
}

// --------------------------------------------------------------------------------------
// Provider adapters. Every adapter returns the same normalised shape:
//   ['providerRefundId' => string, 'status' => processing|succeeded|failed, 'providerStatus' => string, 'raw' => array]
// --------------------------------------------------------------------------------------

function oxyfitRefundMapStatus(string $provider, string $raw): string {
    $s = strtolower(trim($raw));
    $map = [
        'razorpay' => ['processed' => 'succeeded', 'failed' => 'failed'],
        'stripe' => ['succeeded' => 'succeeded', 'failed' => 'failed', 'canceled' => 'failed'],
        'cashfree' => ['success' => 'succeeded', 'failed' => 'failed', 'cancelled' => 'failed'],
        // BillDesk: 0799 = refund of a settled transaction, 0699 = cancellation of an unsettled one; both return the money.
        'billdesk' => ['0799' => 'succeeded', '0699' => 'succeeded'],
        'paytm' => ['txn_success' => 'succeeded', 'txn_failure' => 'failed'],
    ];
    return $map[$provider][$s] ?? 'processing';
}

/** Payment identifier the provider needs to refund this order, or '' when it is unknown. */
function oxyfitRefundProviderPaymentRef(array $order): string {
    $provider = strtolower((string)($order['provider'] ?? ''));
    if ($provider === 'cashfree') return (string)($order['providerOrderId'] ?? '');
    $txn = (string)($order['providerTransactionId'] ?? '');
    if (in_array($provider, ['billdesk', 'paytm'], true)) {
        return ($txn !== '' && (string)($order['providerOrderId'] ?? '') !== '') ? $txn : '';
    }
    if ($provider === 'razorpay' && strpos($txn, 'pay_') !== 0) return '';
    if ($provider === 'stripe' && strpos($txn, 'pi_') !== 0) return '';
    return $txn;
}

function oxyfitRefundCapability(PDO $db, array $order): array {
    $provider = strtolower((string)($order['provider'] ?? ''));
    if (!in_array($provider, OXYFIT_REFUND_GATEWAYS, true)) {
        return ['gateway' => false, 'reason' => 'This payment was not taken through an integrated refund gateway; pay the refund out manually and record its reference.'];
    }
    $settings = getPaymentGatewaySettings($db, $provider, (string)($order['providerMode'] ?? 'test'));
    $validated = in_array((string)($settings['validation']['state'] ?? ''), OXYFIT_GATEWAY_VALID_STATES, true);
    if (empty($settings['providerReady']) || !$validated || !oxyfitGatewayAdapter($provider)->capabilities()['refund']) {
        return ['gateway' => false, 'reason' => ucfirst($provider) . ' credentials for this payment are not configured and validated, so the refund must be issued from the provider dashboard and recorded manually.'];
    }
    if (oxyfitRefundProviderPaymentRef($order) === '') {
        return ['gateway' => false, 'reason' => 'The provider payment reference for this order is missing; refund it from the provider dashboard and record the reference.'];
    }
    return ['gateway' => true, 'reason' => '', 'settings' => $settings];
}

function oxyfitGatewayRefundCreate(array $settings, array $order, array $refund): array {
    $provider = strtolower((string)$order['provider']);
    $paymentRef = oxyfitRefundProviderPaymentRef($order);
    $minor = (int)round(((float)$refund['amount']) * 100);
    if ($provider === 'razorpay') {
        $auth = base64_encode(trim((string)$settings['keyId']) . ':' . trim((string)$settings['keySecret']));
        $dec = oxyfitPaymentHttpJson('razorpay', 'POST', 'https://api.razorpay.com/v1/payments/' . rawurlencode($paymentRef) . '/refund', [
            'Authorization: Basic ' . $auth,
            'Content-Type: application/json',
        ], json_encode(['amount' => $minor, 'speed' => 'normal', 'receipt' => $refund['id'], 'notes' => ['oxyfit_refund_id' => $refund['id']]]));
        return ['providerRefundId' => (string)($dec['id'] ?? ''), 'providerStatus' => (string)($dec['status'] ?? ''), 'status' => oxyfitRefundMapStatus('razorpay', (string)($dec['status'] ?? '')), 'raw' => $dec];
    }
    if ($provider === 'stripe') {
        $secret = trim((string)($settings['keySecret'] ?? ''));
        $dec = oxyfitPaymentHttpJson('stripe', 'POST', 'https://api.stripe.com/v1/refunds', [
            'Authorization: Bearer ' . $secret,
            'Content-Type: application/x-www-form-urlencoded',
            'Idempotency-Key: oxyfit-refund-' . $refund['id'],
        ], http_build_query(['payment_intent' => $paymentRef, 'amount' => $minor, 'metadata' => ['oxyfit_refund_id' => $refund['id']]]));
        return ['providerRefundId' => (string)($dec['id'] ?? ''), 'providerStatus' => (string)($dec['status'] ?? ''), 'status' => oxyfitRefundMapStatus('stripe', (string)($dec['status'] ?? '')), 'raw' => $dec];
    }
    if ($provider === 'cashfree') {
        $dec = oxyfitPaymentHttpJson('cashfree', 'POST', cashfreeApiBase($settings) . '/pg/orders/' . rawurlencode($paymentRef) . '/refunds', oxyfitCashfreeHeaders($settings), json_encode([
            'refund_amount' => round((float)$refund['amount'], 2),
            'refund_id' => $refund['id'],
            'refund_note' => mb_substr((string)($refund['reason'] ?? 'Refund'), 0, 100),
            'refund_speed' => 'STANDARD',
        ]));
        return ['providerRefundId' => (string)($dec['cf_refund_id'] ?? $refund['id']), 'providerStatus' => (string)($dec['refund_status'] ?? ''), 'status' => oxyfitRefundMapStatus('cashfree', (string)($dec['refund_status'] ?? '')), 'raw' => $dec];
    }
    if ($provider === 'billdesk') {
        $txn = billdeskVerifyTransactionStatus((string)$order['providerOrderId'], $settings)['raw'] ?? [];
        $dec = billdeskApiCall(billdeskApiBase($settings) . '/payments/ve1_2/refunds/create', [
            'transactionid' => $paymentRef,
            'orderid' => (string)$order['providerOrderId'],
            'mercid' => trim((string)$settings['merchantId']),
            'transaction_date' => (string)($txn['transaction_date'] ?? ''),
            'txn_amount' => number_format((float)($txn['amount'] ?? oxyfitRefundPaidAmount($order)), 2, '.', ''),
            'refund_amount' => number_format((float)$refund['amount'], 2, '.', ''),
            'currency' => '356',
            'merc_refund_ref_no' => oxyfitRefundProviderRef($refund),
        ], $settings);
        if (isset($dec['error_type']) || isset($dec['error_code'])) {
            return ['providerRefundId' => '', 'providerStatus' => (string)($dec['error_code'] ?? 'error'), 'status' => 'failed', 'raw' => $dec];
        }
        $st = (string)($dec['refund_status'] ?? '');
        return ['providerRefundId' => (string)($dec['refundid'] ?? ''), 'providerStatus' => $st, 'status' => oxyfitRefundMapStatus('billdesk', $st), 'raw' => $dec];
    }
    if ($provider === 'paytm') {
        $body = oxyfitPaytmApi($settings, '/refund/apply', [
            'mid' => trim((string)$settings['merchantId']),
            'txnType' => 'REFUND',
            'orderId' => (string)$order['providerOrderId'],
            'txnId' => $paymentRef,
            'refId' => oxyfitRefundProviderRef($refund),
            'refundAmount' => number_format((float)$refund['amount'], 2, '.', ''),
        ]);
        $st = (string)($body['resultInfo']['resultStatus'] ?? '');
        return ['providerRefundId' => (string)($body['refundId'] ?? oxyfitRefundProviderRef($refund)), 'providerStatus' => $st, 'status' => oxyfitRefundMapStatus('paytm', $st), 'raw' => $body];
    }
    throw new RuntimeException('Refunds are not supported for this provider.');
}

/** Merchant refund reference accepted by providers that only allow letters and digits. */
function oxyfitRefundProviderRef(array $refund): string {
    return substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$refund['id']), 0, 35);
}

function oxyfitGatewayRefundFetch(array $settings, array $order, array $refund): array {
    $provider = strtolower((string)$order['provider']);
    $refId = (string)($refund['providerRefundId'] ?? '');
    if ($provider === 'razorpay') {
        $auth = base64_encode(trim((string)$settings['keyId']) . ':' . trim((string)$settings['keySecret']));
        $dec = oxyfitPaymentHttpJson('razorpay', 'GET', 'https://api.razorpay.com/v1/refunds/' . rawurlencode($refId), ['Authorization: Basic ' . $auth]);
        return ['providerRefundId' => $refId, 'providerStatus' => (string)($dec['status'] ?? ''), 'status' => oxyfitRefundMapStatus('razorpay', (string)($dec['status'] ?? '')), 'raw' => $dec];
    }
    if ($provider === 'stripe') {
        $dec = oxyfitPaymentHttpJson('stripe', 'GET', 'https://api.stripe.com/v1/refunds/' . rawurlencode($refId), ['Authorization: Bearer ' . trim((string)($settings['keySecret'] ?? ''))]);
        return ['providerRefundId' => $refId, 'providerStatus' => (string)($dec['status'] ?? ''), 'status' => oxyfitRefundMapStatus('stripe', (string)($dec['status'] ?? '')), 'raw' => $dec];
    }
    if ($provider === 'cashfree') {
        $url = cashfreeApiBase($settings) . '/pg/orders/' . rawurlencode(oxyfitRefundProviderPaymentRef($order)) . '/refunds/' . rawurlencode((string)$refund['id']);
        $dec = oxyfitPaymentHttpJson('cashfree', 'GET', $url, oxyfitCashfreeHeaders($settings));
        return ['providerRefundId' => (string)($dec['cf_refund_id'] ?? $refId), 'providerStatus' => (string)($dec['refund_status'] ?? ''), 'status' => oxyfitRefundMapStatus('cashfree', (string)($dec['refund_status'] ?? '')), 'raw' => $dec];
    }
    if ($provider === 'billdesk') {
        $dec = billdeskApiCall(billdeskApiBase($settings) . '/payments/ve1_2/refunds/get', array_filter([
            'mercid' => trim((string)$settings['merchantId']),
            'refundid' => $refId,
            'merc_refund_ref_no' => $refId === '' ? oxyfitRefundProviderRef($refund) : '',
        ], static fn($v) => $v !== ''), $settings);
        $st = (string)($dec['refund_status'] ?? '');
        return ['providerRefundId' => (string)($dec['refundid'] ?? $refId), 'providerStatus' => $st, 'status' => oxyfitRefundMapStatus('billdesk', $st), 'raw' => $dec];
    }
    if ($provider === 'paytm') {
        $body = oxyfitPaytmApi($settings, '/v2/refund/status', [
            'mid' => trim((string)$settings['merchantId']),
            'orderId' => (string)$order['providerOrderId'],
            'refId' => oxyfitRefundProviderRef($refund),
        ]);
        $st = (string)($body['resultInfo']['resultStatus'] ?? '');
        return ['providerRefundId' => (string)($body['refundId'] ?? $refId), 'providerStatus' => $st, 'status' => oxyfitRefundMapStatus('paytm', $st), 'raw' => $body];
    }
    throw new RuntimeException('Refund status checks are not supported for this provider.');
}

function oxyfitCashfreeHeaders(array $settings): array {
    return [
        'x-client-id: ' . trim((string)($settings['clientId'] ?? $settings['keyId'] ?? '')),
        'x-client-secret: ' . trim((string)($settings['keySecret'] ?? '')),
        'x-api-version: 2023-08-01',
        'Content-Type: application/json',
    ];
}

/** Keep only non-sensitive provider fields when storing a response payload. */
function oxyfitRefundSafePayload(array $raw): string {
    $keep = ['id', 'cf_refund_id', 'refund_id', 'refundid', 'refundId', 'status', 'refund_status', 'amount', 'refund_amount', 'refundAmount', 'currency', 'payment_id', 'payment_intent', 'order_id', 'orderid', 'orderId', 'created_at', 'processed_at', 'failure_reason', 'status_description', 'speed_processed', 'resultInfo'];
    return json_encode(array_intersect_key($raw, array_flip($keep)));
}

// --------------------------------------------------------------------------------------
// Refund lifecycle
// --------------------------------------------------------------------------------------

function oxyfitRefundScopeAllows(PDO $db, array $user, array $row): bool {
    if (isRootUser($user)) return true;
    if ((string)($row['institutionId'] ?? '') !== (string)($user['institutionId'] ?? '')) return false;
    $branches = getScopedBranchIds($user, $db);
    if ($branches === null) return true;
    return in_array((string)($row['branchId'] ?? ''), array_map('strval', (array)$branches), true);
}

function oxyfitRefundLoadOrder(PDO $db, array $user, string $orderId): array {
    $st = $db->prepare('SELECT * FROM payment_orders WHERE id = ? LIMIT 1');
    $st->execute([$orderId]);
    $order = $st->fetch(PDO::FETCH_ASSOC);
    if (!$order || !oxyfitRefundScopeAllows($db, $user, $order)) {
        throw new OutOfBoundsException('Payment not found.');
    }
    return $order;
}

function oxyfitRefundLoad(PDO $db, array $user, string $refundId): array {
    $st = $db->prepare('SELECT * FROM payment_refunds WHERE id = ? LIMIT 1');
    $st->execute([$refundId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || !oxyfitRefundScopeAllows($db, $user, $row)) {
        throw new OutOfBoundsException('Refund not found.');
    }
    return $row;
}

function oxyfitRefundPaidAmount(array $order): float {
    $paid = (float)($order['finalPaid'] ?? 0);
    return round($paid > 0 ? $paid : (float)($order['orderAmount'] ?? 0), 2);
}

/** Amount already committed to refunds (requested, approved, in progress or completed). */
function oxyfitRefundCommitted(PDO $db, string $orderId, string $excludeId = ''): float {
    $in = implode(',', array_fill(0, count(OXYFIT_REFUND_OPEN_STATUSES), '?'));
    $st = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM payment_refunds WHERE paymentOrderId = ? AND id <> ? AND status IN ({$in})");
    $st->execute(array_merge([$orderId, $excludeId], OXYFIT_REFUND_OPEN_STATUSES));
    return round((float)$st->fetchColumn(), 2);
}

function oxyfitRefundSummary(PDO $db, array $order): array {
    $paid = oxyfitRefundPaidAmount($order);
    $committed = oxyfitRefundCommitted($db, (string)$order['id']);
    $st = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM payment_refunds WHERE paymentOrderId = ? AND status = 'succeeded'");
    $st->execute([(string)$order['id']]);
    return [
        'paid' => $paid,
        'refunded' => round((float)$st->fetchColumn(), 2),
        'committed' => $committed,
        'refundable' => max(0.0, round($paid - $committed, 2)),
    ];
}

function oxyfitRefundRequest(PDO $db, array $user, array $body): array {
    $orderId = trim((string)($body['paymentOrderId'] ?? ''));
    $reason = trim((string)($body['reason'] ?? ''));
    $rawAmount = $body['amount'] ?? null;
    if ($orderId === '') throw new InvalidArgumentException('Choose the payment to refund.');
    if (mb_strlen($reason) < 5) throw new InvalidArgumentException('Give a reason for the refund (at least 5 characters).');
    if (!is_numeric($rawAmount) || !is_finite((float)$rawAmount)) throw new InvalidArgumentException('Enter a valid refund amount.');
    $amount = round((float)$rawAmount, 2);
    if ($amount <= 0) throw new InvalidArgumentException('The refund amount must be greater than zero.');

    $order = oxyfitRefundLoadOrder($db, $user, $orderId);
    if (strtolower((string)$order['status']) !== 'paid') {
        throw new InvalidArgumentException('Only completed payments can be refunded.');
    }
    $capability = oxyfitRefundCapability($db, $order);
    $id = generateUuid('rfd');
    $now = gmdate('c');

    dbRunInTransactionOn($db, function (PDO $db) use ($order, $amount, $reason, $user, $capability, $id, $now) {
        // Lock the parent order row so concurrent requests cannot both pass the refundable check.
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $db->prepare('SELECT id FROM payment_orders WHERE id = ? FOR UPDATE')->execute([$order['id']]);
        }
        $refundable = round(oxyfitRefundPaidAmount($order) - oxyfitRefundCommitted($db, (string)$order['id']), 2);
        if ($amount - $refundable > 0.001) {
            throw new InvalidArgumentException('The refund exceeds the refundable balance of ' . number_format(max(0, $refundable), 2) . '.');
        }
        $db->prepare('INSERT INTO payment_refunds (id, institutionId, branchId, paymentOrderId, invoiceId, studentId, studentName, provider, method, amount, currency, reason, status, requestedBy, requestedByName, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $id, $order['institutionId'], $order['branchId'], $order['id'],
                $order['recordedInvoiceId'] ?: ($order['invoiceId'] ?? null),
                $order['studentId'] ?? null, $order['studentName'] ?? null,
                strtolower((string)$order['provider']), $capability['gateway'] ? 'gateway' : 'manual',
                $amount, strtoupper((string)($order['currency'] ?: 'INR')), $reason, 'requested',
                (string)($user['id'] ?? ''), (string)($user['username'] ?? ''), $now, $now,
            ]);
    });

    logAudit('financials', 'refund_requested', 'payment_refund', $id, "Refund of {$amount} requested for payment {$orderId}.", [
        'paymentOrderId' => $orderId, 'amount' => $amount, 'method' => $capability['gateway'] ? 'gateway' : 'manual',
    ], $user);
    return ['refund' => oxyfitRefundLoad($db, $user, $id), 'capability' => array_diff_key($capability, ['settings' => 1])];
}

/** Approve or reject a requested refund. Approving a gateway refund starts it at the provider. */
function oxyfitRefundDecide(PDO $db, array $user, string $refundId, string $decision, string $note = ''): array {
    $refund = oxyfitRefundLoad($db, $user, $refundId);
    if ($refund['status'] !== 'requested') {
        throw new InvalidArgumentException('This refund has already been ' . $refund['status'] . '.');
    }
    if (!in_array($decision, ['approve', 'reject'], true)) throw new InvalidArgumentException('Unknown decision.');
    $self = (string)$refund['requestedBy'] !== '' && (string)$refund['requestedBy'] === (string)($user['id'] ?? '');
    $isAdmin = isRootUser($user) || isTenantAdmin($user['role'] ?? '');
    if ($self && !$isAdmin) {
        throw new DomainException('A refund must be approved by someone other than the person who requested it.');
    }
    if ($decision === 'reject' && mb_strlen(trim($note)) < 3) {
        throw new InvalidArgumentException('Give a reason for rejecting the refund.');
    }
    $newStatus = $decision === 'reject' ? 'rejected' : 'approved';
    $now = gmdate('c');
    $st = $db->prepare("UPDATE payment_refunds SET status = ?, decidedBy = ?, decidedByName = ?, decidedAt = ?, decisionNote = ?, selfApproved = ?, updatedAt = ? WHERE id = ? AND status = 'requested'");
    $st->execute([$newStatus, (string)($user['id'] ?? ''), (string)($user['username'] ?? ''), $now, trim($note), $self ? 1 : 0, $now, $refundId]);
    if ($st->rowCount() !== 1) {
        throw new InvalidArgumentException('This refund was decided by someone else in the meantime.');
    }
    logAudit('financials', $decision === 'reject' ? 'refund_rejected' : 'refund_approved', 'payment_refund', $refundId,
        ($decision === 'reject' ? 'Rejected' : 'Approved') . " refund of {$refund['amount']}" . ($self ? ' (self-approved by an administrator)' : '') . '.',
        ['selfApproved' => $self, 'note' => trim($note)], $user);

    if ($decision === 'approve' && $refund['method'] === 'gateway') {
        return oxyfitRefundSubmitToGateway($db, $user, $refundId);
    }
    return oxyfitRefundLoad($db, $user, $refundId);
}

/** Send an approved (or previously failed) gateway refund to the provider. */
function oxyfitRefundSubmitToGateway(PDO $db, array $user, string $refundId): array {
    $refund = oxyfitRefundLoad($db, $user, $refundId);
    if ($refund['method'] !== 'gateway' || !in_array($refund['status'], ['approved', 'failed'], true)) {
        throw new InvalidArgumentException('Only approved or failed gateway refunds can be sent to the provider.');
    }
    if ($refund['status'] === 'failed') {
        $committed = oxyfitRefundCommitted($db, (string)$refund['paymentOrderId'], $refundId);
        $order = oxyfitRefundLoadOrder($db, $user, (string)$refund['paymentOrderId']);
        if ((float)$refund['amount'] - (oxyfitRefundPaidAmount($order) - $committed) > 0.001) {
            throw new InvalidArgumentException('Retrying this refund would exceed the refundable balance.');
        }
    }
    $order = oxyfitRefundLoadOrder($db, $user, (string)$refund['paymentOrderId']);
    $capability = oxyfitRefundCapability($db, $order);
    if (!$capability['gateway']) {
        throw new InvalidArgumentException($capability['reason']);
    }
    $now = gmdate('c');
    $claim = $db->prepare("UPDATE payment_refunds SET status = 'processing', attempts = attempts + 1, failureReason = NULL, updatedAt = ? WHERE id = ? AND status IN ('approved', 'failed')");
    $claim->execute([$now, $refundId]);
    if ($claim->rowCount() !== 1) {
        throw new InvalidArgumentException('This refund is already being processed.');
    }
    try {
        $result = oxyfitGatewayRefundCreate($capability['settings'], $order, $refund);
    } catch (Throwable $e) {
        $db->prepare("UPDATE payment_refunds SET status = 'failed', failureReason = ?, updatedAt = ? WHERE id = ?")
            ->execute([mb_substr($e->getMessage(), 0, 500), gmdate('c'), $refundId]);
        logAudit('financials', 'refund_failed', 'payment_refund', $refundId, 'Provider rejected the refund: ' . $e->getMessage(), [], $user);
        return oxyfitRefundLoad($db, $user, $refundId);
    }
    oxyfitRefundApplyProviderResult($db, $refundId, $result, $user);
    return oxyfitRefundLoad($db, $user, $refundId);
}

function oxyfitRefundApplyProviderResult(PDO $db, string $refundId, array $result, ?array $actor = null): void {
    $now = gmdate('c');
    $db->prepare('UPDATE payment_refunds SET providerRefundId = COALESCE(NULLIF(?, \'\'), providerRefundId), providerStatus = ?, providerPayload = ?, lastCheckedAt = ?, updatedAt = ? WHERE id = ?')
        ->execute([(string)($result['providerRefundId'] ?? ''), (string)($result['providerStatus'] ?? ''), oxyfitRefundSafePayload((array)($result['raw'] ?? [])), $now, $now, $refundId]);
    if (($result['status'] ?? '') === 'succeeded') {
        oxyfitRefundMarkSucceeded($db, $refundId, '', $actor);
    } elseif (($result['status'] ?? '') === 'failed') {
        $st = $db->prepare("UPDATE payment_refunds SET status = 'failed', failureReason = ?, updatedAt = ? WHERE id = ? AND status = 'processing'");
        $st->execute(['Provider reported the refund as ' . ($result['providerStatus'] ?? 'failed') . '.', $now, $refundId]);
        if ($st->rowCount() === 1) {
            logAudit('financials', 'refund_failed', 'payment_refund', $refundId, 'Provider reported the refund as failed.', [], $actor);
        }
    }
}

/** Finalise a refund exactly once and post its ledger debit. */
function oxyfitRefundMarkSucceeded(PDO $db, string $refundId, string $payoutReference = '', ?array $actor = null): bool {
    $now = gmdate('c');
    return dbRunInTransactionOn($db, function (PDO $db) use ($refundId, $payoutReference, $actor, $now) {
        $st = $db->prepare("UPDATE payment_refunds SET status = 'succeeded', completedAt = ?, payoutReference = COALESCE(NULLIF(?, ''), payoutReference), updatedAt = ? WHERE id = ? AND status IN ('processing', 'approved')");
        $st->execute([$now, $payoutReference, $now, $refundId]);
        if ($st->rowCount() !== 1) return false;
        $row = $db->prepare('SELECT * FROM payment_refunds WHERE id = ?');
        $row->execute([$refundId]);
        $refund = $row->fetch(PDO::FETCH_ASSOC);
        $ledger = postLedgerEntry($db, [
            'institutionId' => $refund['institutionId'],
            'branchId' => $refund['branchId'],
            'txnDate' => gmdate('Y-m-d'),
            'entryType' => 'debit',
            'category' => 'Refund',
            'sourceType' => 'payment_refund',
            'sourceId' => $refund['id'],
            'referenceKey' => 'refund:' . $refund['id'],
            'description' => 'Refund for payment ' . $refund['paymentOrderId'] . ($refund['invoiceId'] ? ' (invoice ' . $refund['invoiceId'] . ')' : ''),
            'partyName' => (string)($refund['studentName'] ?? ''),
            'paymentMethod' => $refund['method'] === 'gateway' ? ucfirst((string)$refund['provider']) . ' refund' : 'Manual refund',
            'amount' => (float)$refund['amount'],
            'createdBy' => (string)($actor['username'] ?? 'system'),
        ]);
        $db->prepare('UPDATE payment_refunds SET ledgerEntryId = ? WHERE id = ?')->execute([(string)($ledger['id'] ?? ''), $refundId]);
        // The receipt keeps its paid status (revenue is paid receipts minus succeeded refunds); it records
        // how much was refunded so receipts and statements show the refund.
        if (!empty($refund['invoiceId'])) {
            $fin = $db->prepare('SELECT id, COALESCE(NULLIF(finalPaid, 0), amount) AS paid, COALESCE(refundedAmount, 0) AS refunded FROM financials WHERE institutionId = ? AND invoiceId = ? LIMIT 1');
            $fin->execute([$refund['institutionId'], $refund['invoiceId']]);
            if ($receipt = $fin->fetch(PDO::FETCH_ASSOC)) {
                $refunded = round((float)$receipt['refunded'] + (float)$refund['amount'], 2);
                $db->prepare('UPDATE financials SET refundedAmount = ?, refundStatus = ? WHERE id = ?')
                    ->execute([$refunded, $refunded + 0.005 >= (float)$receipt['paid'] ? 'full' : 'partial', $receipt['id']]);
            }
        }
        logAudit('financials', 'refund_succeeded', 'payment_refund', $refundId, "Refund of {$refund['amount']} completed.", [
            'paymentOrderId' => $refund['paymentOrderId'], 'ledgerEntryId' => $ledger['id'] ?? null,
        ], $actor);
        return true;
    });
}

/** Record that an approved manual refund has been paid out (bank transfer, cash, provider dashboard). */
function oxyfitRefundCompleteManual(PDO $db, array $user, string $refundId, string $payoutReference): array {
    $refund = oxyfitRefundLoad($db, $user, $refundId);
    $payoutReference = trim($payoutReference);
    if ($refund['status'] !== 'approved') throw new InvalidArgumentException('Only approved refunds can be marked as paid out.');
    if ($refund['method'] !== 'manual') throw new InvalidArgumentException('Gateway refunds are completed by the provider, not manually.');
    if (mb_strlen($payoutReference) < 4) throw new InvalidArgumentException('Enter the payout reference (UTR, transaction or cheque number).');
    oxyfitRefundMarkSucceeded($db, $refundId, $payoutReference, $user);
    return oxyfitRefundLoad($db, $user, $refundId);
}

function oxyfitRefundCancel(PDO $db, array $user, string $refundId, string $note): array {
    $refund = oxyfitRefundLoad($db, $user, $refundId);
    if (!in_array($refund['status'], ['approved', 'failed'], true) || ($refund['status'] === 'approved' && $refund['method'] === 'gateway')) {
        throw new InvalidArgumentException('Only failed refunds or approved manual refunds that were not paid out can be cancelled.');
    }
    if (mb_strlen(trim($note)) < 3) throw new InvalidArgumentException('Give a reason for cancelling the refund.');
    $st = $db->prepare("UPDATE payment_refunds SET status = 'cancelled', decisionNote = ?, updatedAt = ? WHERE id = ? AND status IN ('approved', 'failed')");
    $st->execute([trim($note), gmdate('c'), $refundId]);
    logAudit('financials', 'refund_cancelled', 'payment_refund', $refundId, 'Refund cancelled: ' . trim($note), [], $user);
    return oxyfitRefundLoad($db, $user, $refundId);
}

/** Ask the provider for the latest status of a processing gateway refund. */
function oxyfitRefundRefresh(PDO $db, array $refund, ?array $actor = null): array {
    if ($refund['status'] !== 'processing' || $refund['method'] !== 'gateway' || (string)$refund['providerRefundId'] === '') {
        return ['status' => $refund['status'], 'changed' => false];
    }
    $st = $db->prepare('SELECT * FROM payment_orders WHERE id = ?');
    $st->execute([$refund['paymentOrderId']]);
    $order = $st->fetch(PDO::FETCH_ASSOC);
    $capability = $order ? oxyfitRefundCapability($db, $order) : ['gateway' => false];
    if (!$capability['gateway']) {
        return ['status' => $refund['status'], 'changed' => false, 'error' => 'Gateway not configured.'];
    }
    $result = oxyfitGatewayRefundFetch($capability['settings'], $order, $refund);
    oxyfitRefundApplyProviderResult($db, (string)$refund['id'], $result, $actor);
    $after = $db->prepare('SELECT status FROM payment_refunds WHERE id = ?');
    $after->execute([$refund['id']]);
    $status = (string)$after->fetchColumn();
    return ['status' => $status, 'changed' => $status !== $refund['status'], 'providerStatus' => $result['providerStatus']];
}

/** Apply a signed provider refund webhook. Returns false when no matching refund exists. */
function oxyfitRefundApplyWebhook(PDO $db, string $provider, string $providerRefundId, string $localRefundId, string $providerStatus, array $raw): bool {
    $st = $db->prepare('SELECT * FROM payment_refunds WHERE provider = ? AND ((providerRefundId <> \'\' AND providerRefundId = ?) OR id = ?) LIMIT 1');
    $st->execute([$provider, $providerRefundId, $localRefundId !== '' ? $localRefundId : '__none__']);
    $refund = $st->fetch(PDO::FETCH_ASSOC);
    if (!$refund) return false;
    if ($refund['status'] !== 'processing') return true;
    oxyfitRefundApplyProviderResult($db, (string)$refund['id'], [
        'providerRefundId' => $providerRefundId,
        'providerStatus' => $providerStatus,
        'status' => oxyfitRefundMapStatus($provider, $providerStatus),
        'raw' => $raw,
    ], ['id' => 'system', 'username' => $provider . '-webhook', 'role' => 'system', 'institutionId' => $refund['institutionId']]);
    return true;
}

function oxyfitRefundList(PDO $db, array $user, array $f): array {
    $params = [];
    $where = [buildScopeWhere($user, 'r', $params, (string)($f['branchId'] ?? 'all'), 'branchId', 'institutionId')];
    if (!empty($f['status']) && $f['status'] !== 'all') { $where[] = 'r.status = ?'; $params[] = (string)$f['status']; }
    if (!empty($f['paymentOrderId'])) { $where[] = 'r.paymentOrderId = ?'; $params[] = (string)$f['paymentOrderId']; }
    if (!empty($f['q'])) {
        $q = '%' . trim((string)$f['q']) . '%';
        $where[] = '(r.studentName LIKE ? OR r.paymentOrderId LIKE ? OR r.invoiceId LIKE ? OR r.providerRefundId LIKE ?)';
        array_push($params, $q, $q, $q, $q);
    }
    $limit = max(1, min(200, (int)($f['limit'] ?? 50)));
    $st = $db->prepare('SELECT r.id, r.branchId, r.paymentOrderId, r.invoiceId, r.studentName, r.provider, r.method, r.amount, r.currency, r.reason, r.status, r.requestedByName, r.decidedByName, r.decidedAt, r.decisionNote, r.selfApproved, r.providerRefundId, r.providerStatus, r.payoutReference, r.failureReason, r.attempts, r.completedAt, r.createdAt FROM payment_refunds r WHERE ' . implode(' AND ', $where) . " ORDER BY r.createdAt DESC LIMIT {$limit}");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $counts = [];
    $cp = [];
    $cs = $db->prepare('SELECT r.status, COUNT(*) AS n, COALESCE(SUM(r.amount), 0) AS total FROM payment_refunds r WHERE ' . buildScopeWhere($user, 'r', $cp, (string)($f['branchId'] ?? 'all'), 'branchId', 'institutionId') . ' GROUP BY r.status');
    $cs->execute($cp);
    foreach ($cs->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) $counts[$c['status']] = ['count' => (int)$c['n'], 'amount' => round((float)$c['total'], 2)];
    return ['refunds' => $rows, 'counts' => $counts];
}

// --------------------------------------------------------------------------------------
// Reconciliation: compare gateway orders and refunds with the provider and fix only the
// safe direction (provider confirms success or failure of a pending item). A local "paid"
// order the provider does not confirm is reported as a mismatch for a person to review.
// --------------------------------------------------------------------------------------

function oxyfitReconcileProviderStatus(array $settings, array $order): array {
    $provider = strtolower((string)$order['provider']);
    if ((string)($order['providerOrderId'] ?? '') === '') throw new RuntimeException('Order has no provider reference.');
    if (!oxyfitIsGatewayProvider($provider)) throw new RuntimeException('Provider cannot be reconciled.');
    return oxyfitGatewayAdapter($provider)->fetchStatus($order, $settings);
}

function oxyfitReconcilePayments(PDO $db, array $opts): array {
    $institutionId = $opts['institutionId'] ?? null;
    $limit = max(1, min(200, (int)($opts['limit'] ?? 25)));
    $includePaid = !empty($opts['includePaid']);
    $sinceDays = max(1, min(90, (int)($opts['sinceDays'] ?? 7)));
    $actor = $opts['actor'] ?? ['id' => 'system', 'username' => 'reconciliation', 'role' => 'system'];
    $runId = generateUuid('rec');
    $now = gmdate('c');
    $db->prepare('INSERT INTO payment_reconciliation_runs (id, institutionId, triggerSource, startedBy, startedAt) VALUES (?, ?, ?, ?, ?)')
        ->execute([$runId, $institutionId, (string)($opts['trigger'] ?? 'manual'), (string)($actor['username'] ?? 'system'), $now]);
    $stats = ['checked' => 0, 'matched' => 0, 'fixed' => 0, 'mismatch' => 0, 'error' => 0];
    $items = [];
    $record = static function (array $row, string $type, string $local, string $providerStatus, string $outcome, string $note) use ($db, $runId, &$stats, &$items) {
        $stats['checked']++;
        $stats[$outcome]++;
        $db->prepare('INSERT INTO payment_reconciliation_items (id, runId, institutionId, branchId, entityType, entityId, provider, localStatus, providerStatus, outcome, note, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([generateUuid('rci'), $runId, $row['institutionId'], $row['branchId'], $type, $row['id'], $row['provider'], $local, $providerStatus, $outcome, mb_substr($note, 0, 500), gmdate('c')]);
        $items[] = ['entityType' => $type, 'entityId' => $row['id'], 'provider' => $row['provider'], 'localStatus' => $local, 'providerStatus' => $providerStatus, 'outcome' => $outcome, 'note' => $note];
    };

    $readyModes = [];
    foreach (OXYFIT_GATEWAY_PROVIDERS as $p) {
        foreach (OXYFIT_GATEWAY_MODES as $m) {
            $cfg = getPaymentGatewaySettings($db, $p, $m);
            if ($cfg['providerReady'] && in_array((string)($cfg['validation']['state'] ?? ''), OXYFIT_GATEWAY_VALID_STATES, true)) {
                $readyModes["{$p}:{$m}"] = $cfg;
            }
        }
    }
    $ready = $readyModes !== [];
    if ($ready) {
        $pendingCutoff = gmdate('c', time() - 600);
        $paidSince = gmdate('c', time() - $sinceDays * 86400);
        $placeholders = implode(',', array_fill(0, count(OXYFIT_GATEWAY_PROVIDERS), '?'));
        $params = array_merge(OXYFIT_GATEWAY_PROVIDERS, [$pendingCutoff]);
        $where = "provider IN ({$placeholders}) AND providerOrderId IS NOT NULL AND providerOrderId <> '' AND ((status IN ('pending', 'expired') AND createdAt <= ?)";
        if ($includePaid) {
            $where .= " OR (status = 'paid' AND COALESCE(reconcileStatus, '') <> 'matched' AND createdAt >= ?)";
            $params[] = $paidSince;
        }
        $where .= ')';
        if ($institutionId !== null) { $where .= ' AND institutionId = ?'; $params[] = $institutionId; }
        $st = $db->prepare("SELECT * FROM payment_orders WHERE {$where} ORDER BY COALESCE(reconciledAt, '') ASC, createdAt ASC LIMIT {$limit}");
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $order) {
            $local = (string)$order['status'];
            $settings = $readyModes[strtolower((string)$order['provider']) . ':' . (((string)($order['providerMode'] ?? 'test')) === 'live' ? 'live' : 'test')] ?? null;
            if ($settings === null) {
                $record($order, 'order', $local, '', 'error', 'No validated credentials for this provider and mode.');
                continue;
            }
            try {
                $remote = oxyfitReconcileProviderStatus($settings, $order);
                $rs = (string)($remote['status'] ?? 'pending');
                $outcome = 'matched';
                $note = '';
                if ($local === 'paid') {
                    if ($rs !== 'succeeded') { $outcome = 'mismatch'; $note = 'Recorded as paid but the provider reports ' . $rs . '. Review before taking action.'; }
                } elseif ($rs === 'succeeded') {
                    $done = oxyfitCompletePaymentOrder($db, $order, $remote, $actor);
                    $outcome = 'fixed';
                    $note = 'Provider confirmed payment; recorded invoice ' . ($done['invoiceId'] ?? '') . '.';
                } elseif ($rs === 'failed' && $local === 'pending') {
                    oxyfitFailPaymentOrder($db, $order, 'Provider reported the payment as failed during reconciliation.');
                    $outcome = 'fixed';
                    $note = 'Provider reported failure; order marked failed.';
                }
                $db->prepare('UPDATE payment_orders SET reconciledAt = ?, reconcileStatus = ? WHERE id = ?')->execute([gmdate('c'), $outcome === 'fixed' ? 'matched' : $outcome, $order['id']]);
                $record($order, 'order', $local, $rs, $outcome, $note);
            } catch (Throwable $e) {
                $db->prepare('UPDATE payment_orders SET reconciledAt = ?, reconcileStatus = ? WHERE id = ?')->execute([gmdate('c'), 'error', $order['id']]);
                $record($order, 'order', $local, '', 'error', $e->getMessage());
            }
        }
    }

    $rp = [];
    $rw = "status = 'processing' AND method = 'gateway'";
    if ($institutionId !== null) { $rw .= ' AND institutionId = ?'; $rp[] = $institutionId; }
    $rs = $db->prepare("SELECT * FROM payment_refunds WHERE {$rw} ORDER BY COALESCE(lastCheckedAt, '') ASC LIMIT {$limit}");
    $rs->execute($rp);
    foreach ($rs->fetchAll(PDO::FETCH_ASSOC) ?: [] as $refund) {
        try {
            $res = oxyfitRefundRefresh($db, $refund, $actor);
            if (!empty($res['error'])) {
                $record($refund, 'refund', 'processing', '', 'error', (string)$res['error']);
            } else {
                $record($refund, 'refund', 'processing', (string)($res['providerStatus'] ?? ''), $res['changed'] ? 'fixed' : 'matched', $res['changed'] ? 'Refund is now ' . $res['status'] . '.' : 'Still processing at the provider.');
            }
        } catch (Throwable $e) {
            $db->prepare('UPDATE payment_refunds SET lastCheckedAt = ? WHERE id = ?')->execute([gmdate('c'), $refund['id']]);
            $record($refund, 'refund', 'processing', '', 'error', $e->getMessage());
        }
    }

    $db->prepare('UPDATE payment_reconciliation_runs SET checkedCount = ?, matchedCount = ?, fixedCount = ?, mismatchCount = ?, errorCount = ?, finishedAt = ? WHERE id = ?')
        ->execute([$stats['checked'], $stats['matched'], $stats['fixed'], $stats['mismatch'], $stats['error'], gmdate('c'), $runId]);
    return ['runId' => $runId, 'gatewayConfigured' => $ready, 'stats' => $stats, 'items' => $items];
}

function oxyfitReconcileRuns(PDO $db, array $user, int $limit = 20): array {
    $limit = max(1, min(100, $limit));
    if (isRootUser($user)) {
        $st = $db->query("SELECT * FROM payment_reconciliation_runs ORDER BY startedAt DESC LIMIT {$limit}");
    } else {
        $st = $db->prepare("SELECT * FROM payment_reconciliation_runs WHERE institutionId = ? ORDER BY startedAt DESC LIMIT {$limit}");
        $st->execute([(string)($user['institutionId'] ?? '')]);
    }
    $runs = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $params = [];
    $scope = buildScopeWhere($user, 'i', $params, 'all', 'branchId', 'institutionId');
    $mi = $db->prepare("SELECT i.* FROM payment_reconciliation_items i WHERE {$scope} AND i.outcome IN ('mismatch', 'error') ORDER BY i.createdAt DESC LIMIT 50");
    $mi->execute($params);
    return ['runs' => $runs, 'exceptions' => $mi->fetchAll(PDO::FETCH_ASSOC) ?: []];
}
