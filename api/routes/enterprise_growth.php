<?php
/**
 * Enterprise growth routes: coupons/promotional codes and business analytics.
 */

require_once __DIR__ . '/enterprise_common.php';
require_once __DIR__ . '/../../includes/services/coupons.php';
require_once __DIR__ . '/../../includes/services/analytics.php';
require_once __DIR__ . '/../../includes/services/refunds.php';

function oxyfitCouponRequire(array $user, string $action): void {
    oxyfitEntRequire($user, 'coupons', $action, 'financials');
}

function oxyfitCouponGuard(callable $fn) {
    try {
        return $fn();
    } catch (OutOfBoundsException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 404);
    } catch (DomainException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 403);
    } catch (InvalidArgumentException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 422);
    }
}

function handleEnterpriseGrowthRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;

    if ($path === '/enterprise/coupons' && $method === 'GET') {
        $user = requireAuth();
        oxyfitCouponRequire($user, 'view');
        jsonResponse(['success' => true] + oxyfitCouponList($db, $user, $_GET));
    }
    if ($path === '/enterprise/coupons' && $method === 'POST') {
        $user = requireAuth();
        oxyfitCouponRequire($user, 'create');
        $body = getJsonBody();
        $coupon = oxyfitCouponGuard(fn() => oxyfitCouponCreate($db, $user, $body));
        jsonResponse(['success' => true, 'coupon' => $coupon], 201);
    }
    if ($path === '/enterprise/coupons/bulk' && $method === 'POST') {
        $user = requireAuth();
        oxyfitCouponRequire($user, 'create');
        $body = getJsonBody();
        $result = oxyfitCouponGuard(fn() => oxyfitCouponBulkGenerate($db, $user, $body));
        jsonResponse(['success' => true] + $result, 201);
    }
    if ($path === '/enterprise/coupons/validate' && $method === 'POST') {
        $user = requireAuth();
        oxyfitCouponRequire($user, 'view');
        $body = getJsonBody();
        $eval = oxyfitCouponEvaluate($db, (string)($user['institutionId'] ?? 'inst_default'), (string)($body['code'] ?? ''), $body);
        if ($eval['coupon']) $eval['coupon'] = array_intersect_key($eval['coupon'], array_flip(['id', 'code', 'discountType', 'discountValue', 'maxDiscount', 'expiresAt', 'appliesTo']));
        jsonResponse(['success' => true] + $eval);
    }
    if ($path === '/enterprise/coupons/redeem' && $method === 'POST') {
        $user = requireAuth();
        oxyfitCouponRequire($user, 'create');
        $body = getJsonBody();
        $result = oxyfitCouponGuard(fn() => oxyfitCouponRedeem($db, $user, $body));
        jsonResponse(['success' => true] + $result, $result['idempotent'] ? 200 : 201);
    }
    if (preg_match('#^/enterprise/coupons/redemptions/([A-Za-z0-9_-]+)/reverse$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        oxyfitCouponRequire($user, 'edit');
        $body = getJsonBody();
        $row = oxyfitCouponGuard(fn() => oxyfitCouponReverse($db, $user, $m[1], (string)($body['reason'] ?? '')));
        jsonResponse(['success' => true, 'redemption' => $row]);
    }
    if ($path === '/enterprise/coupons/export' && $method === 'GET') {
        $user = requireAuth();
        oxyfitCouponRequire($user, 'export');
        $filters = $_GET;
        $filters['limit'] = 200;
        $rows = [];
        for ($page = 1; $page <= 250; $page++) {
            $filters['page'] = $page;
            $chunk = oxyfitCouponList($db, $user, $filters);
            foreach ($chunk['coupons'] as $c) {
                $rows[] = [$c['code'], $c['discountType'], $c['discountValue'], $c['maxDiscount'], $c['minPurchase'], $c['appliesTo'], $c['audience'], (int)$c['isReferral'] ? 'Referral' : ($c['campaign'] ? 'Campaign' : 'Standard'), $c['branchId'], $c['startsAt'], $c['expiresAt'] ?: '', $c['expiresAt'] ? 'No' : 'Yes', $c['usageLimit'] ?? 'Unlimited', $c['perCustomerLimit'] ?? 'Unlimited', $c['usedCount'], $c['remaining'] ?? 'Unlimited', $c['state'], $c['campaign'], $c['createdByName'], $c['createdAt']];
            }
            if (count($chunk['coupons']) < 200) break;
        }
        logAudit('coupons', 'export', 'coupon', '', 'Coupons exported to CSV (' . count($rows) . ' rows).', ['rows' => count($rows)], $user);
        oxyfitEntAuditExportRecord($db, $user, 'csv', ['module' => 'coupons'] + $filters, count($rows));
        oxyfitEntCsvResponse('oxyfit_coupons.csv', ['Code', 'Type', 'Value', 'Max Discount', 'Min Purchase', 'Applies To', 'Audience', 'Kind', 'Branch', 'Starts', 'Expires', 'Lifetime', 'Usage Limit', 'Per Customer', 'Used', 'Remaining', 'State', 'Campaign', 'Created By', 'Created At'], $rows);
    }
    if (preg_match('#^/enterprise/coupons/([A-Za-z0-9_-]+)$#', $path, $m)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            oxyfitCouponRequire($user, 'view');
            $c = oxyfitCouponFind($db, $instId, $m[1]);
            if (!$c) jsonError('Coupon not found.', 404);
            $scoped = getScopedBranchIds($user);
            if ($scoped !== null && ($c['branchId'] ?? 'all') !== 'all' && !in_array($c['branchId'], $scoped, true)) jsonError('Coupon not found.', 404);
            $c['state'] = oxyfitCouponState($c);
            jsonResponse(['success' => true, 'coupon' => $c, 'redemptions' => oxyfitCouponRedemptions($db, $user, (string)$c['id'])]);
        }
        if ($method === 'PUT' || $method === 'PATCH') {
            oxyfitCouponRequire($user, 'edit');
            $body = getJsonBody();
            $c = oxyfitCouponGuard(fn() => oxyfitCouponUpdate($db, $user, $m[1], $body));
            jsonResponse(['success' => true, 'coupon' => $c]);
        }
        if ($method === 'DELETE') {
            oxyfitCouponRequire($user, 'delete');
            $c = oxyfitCouponGuard(fn() => oxyfitCouponUpdate($db, $user, $m[1], ['status' => 'archived']));
            jsonResponse(['success' => true, 'coupon' => $c, 'message' => 'Coupon archived. Redemption history is retained.']);
        }
    }

    if ($path === '/enterprise/analytics' && $method === 'GET') {
        $user = requireAuth();
        if (isMemberPortalRole($user['role'] ?? '')) jsonError('403 Forbidden.', 403);
        try {
            $range = oxyfitAnalyticsRange((string)($_GET['range'] ?? 'this_month'), (string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? ''));
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 422);
        }
        $data = oxyfitAnalyticsBuild($db, $user, $range, trim((string)($_GET['branch'] ?? 'all')) ?: 'all');
        $data['permissions'] = [
            'finance' => oxyfitEntCan($user, 'financials', 'view'),
            'crm' => oxyfitCanUseCrmRole($user) && oxyfitEntCan($user, 'enquiries', 'view'),
        ];
        if (!$data['permissions']['finance']) {
            foreach (['revenue', 'refunds', 'expenses', 'profit', 'memberDues', 'invoiceOutstanding', 'ptOutstanding', 'outstanding', 'pipelineValue'] as $k) $data['kpis'][$k] = null;
            foreach (['revenue', 'refunds', 'expenses', 'profit'] as $k) $data['previous'][$k] = null;
            foreach (['revenue', 'invoiceCollections', 'ptCollections', 'expenses', 'refunds', 'totalRevenue'] as $k) $data['series'][$k] = [];
            foreach ($data['branchPerformance'] as &$bp) { $bp['revenue'] = null; $bp['expenses'] = null; }
            unset($bp);
            foreach ($data['salesPerformance'] as &$sp) $sp['value'] = null;
            unset($sp);
            foreach ($data['pipeline'] as &$pp) $pp['value'] = null;
            unset($pp);
        }
        if (!$data['permissions']['crm']) {
            foreach (['newLeads', 'convertedLeads', 'conversionRate', 'openLeads', 'uncontactedLeads', 'overdueFollowups', 'pipelineValue'] as $k) $data['kpis'][$k] = null;
            foreach (['newLeads', 'convertedLeads'] as $k) $data['previous'][$k] = null;
            $data['series']['newLeads'] = [];
            $data['series']['conversions'] = [];
            $data['leadSources'] = [];
            $data['salesPerformance'] = [];
            $data['pipeline'] = [];
            foreach ($data['branchPerformance'] as &$bp) { $bp['leads'] = null; $bp['conversions'] = null; }
            unset($bp);
        }
        jsonResponse(['success' => true, 'analytics' => $data]);
    }
    if ($path === '/enterprise/analytics/recent-leads' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        jsonResponse(['success' => true] + oxyfitAnalyticsRecentLeads($db, $user, $_GET));
    }

    // ---- Refunds ----
    if ($path === '/enterprise/refunds' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'financials', 'view');
        jsonResponse(['success' => true] + oxyfitRefundList($db, $user, $_GET));
    }
    if (preg_match('#^/enterprise/refunds/payment/([A-Za-z0-9_\-]+)$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'financials', 'view');
        $order = oxyfitCouponGuard(fn() => oxyfitRefundLoadOrder($db, $user, $m[1]));
        $capability = oxyfitRefundCapability($db, $order);
        jsonResponse(['success' => true, 'payment' => [
            'id' => $order['id'], 'studentName' => $order['studentName'], 'provider' => $order['provider'], 'status' => $order['status'],
            'currency' => $order['currency'] ?: 'INR', 'invoiceId' => $order['recordedInvoiceId'] ?: $order['invoiceId'],
        ], 'summary' => oxyfitRefundSummary($db, $order), 'gateway' => $capability['gateway'], 'gatewayNote' => $capability['reason']]
            + oxyfitRefundList($db, $user, ['paymentOrderId' => $order['id']]));
    }
    if ($path === '/enterprise/refunds' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'financials', 'refund');
        $body = getJsonBody();
        $res = oxyfitCouponGuard(fn() => oxyfitRefundRequest($db, $user, $body));
        jsonResponse(['success' => true] + $res, 201);
    }
    if (preg_match('#^/enterprise/refunds/([A-Za-z0-9_\-]+)/pdf$#', $path, $m) && $method === 'GET') {
        require_once __DIR__ . '/../../includes/services/documents.php';
        $user = requireAuth();
        oxyfitEntRequire($user, 'financials', 'view');
        $refund = oxyfitCouponGuard(fn() => oxyfitRefundLoad($db, $user, $m[1]));
        try {
            $pdf = oxyfitRefundVoucherPdf($db, $refund);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 409);
        }
        logAudit('refunds', 'refund_voucher_downloaded', 'payment_refund', (string)$refund['id'], 'Refund voucher PDF downloaded.', [], $user, (string)$refund['institutionId'], (string)($refund['branchId'] ?? null));
        oxyfitEntPdfResponse('Refund-' . $refund['id'] . '.pdf', $pdf, true);
    }
    if (preg_match('#^/enterprise/refunds/([A-Za-z0-9_\-]+)/(decision|retry|refresh|complete|cancel)$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        $id = $m[1];
        $op = $m[2];
        oxyfitEntRequire($user, 'financials', in_array($op, ['decision', 'cancel'], true) ? 'approve' : 'refund');
        $body = getJsonBody();
        $refund = oxyfitCouponGuard(function () use ($db, $user, $id, $op, $body) {
            switch ($op) {
                case 'decision': return oxyfitRefundDecide($db, $user, $id, (string)($body['decision'] ?? ''), (string)($body['note'] ?? ''));
                case 'retry': return oxyfitRefundSubmitToGateway($db, $user, $id);
                case 'complete': return oxyfitRefundCompleteManual($db, $user, $id, (string)($body['payoutReference'] ?? ''));
                case 'cancel': return oxyfitRefundCancel($db, $user, $id, (string)($body['note'] ?? ''));
                default:
                    $row = oxyfitRefundLoad($db, $user, $id);
                    try {
                        oxyfitRefundRefresh($db, $row, $user);
                    } catch (RuntimeException $e) {
                        throw new InvalidArgumentException($e->getMessage());
                    }
                    return oxyfitRefundLoad($db, $user, $id);
            }
        });
        jsonResponse(['success' => true, 'refund' => $refund]);
    }

    // ---- Gateway reconciliation ----
    if ($path === '/enterprise/reconciliation' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'financials', 'reconcile');
        jsonResponse(['success' => true] + oxyfitReconcileRuns($db, $user, (int)($_GET['limit'] ?? 20)));
    }
    if ($path === '/enterprise/reconciliation/run' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'financials', 'reconcile');
        $body = getJsonBody();
        $result = oxyfitReconcilePayments($db, [
            'institutionId' => (string)($user['institutionId'] ?? 'inst_default'),
            'includePaid' => !empty($body['includePaid']),
            'sinceDays' => (int)($body['sinceDays'] ?? 7),
            'limit' => 50,
            'trigger' => 'manual',
            'actor' => $user,
        ]);
        logAudit('financials', 'reconciliation_run', 'payment_reconciliation', $result['runId'], "Reconciliation checked {$result['stats']['checked']} item(s): {$result['stats']['fixed']} fixed, {$result['stats']['mismatch']} mismatched, {$result['stats']['error']} errors.", $result['stats'], $user);
        jsonResponse(['success' => true] + $result);
    }
}
