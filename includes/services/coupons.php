<?php
/**
 * OxyFit coupons and promotional codes.
 *
 * Codes are unique per tenant (unique index on institutionId+code). Usage limits are enforced
 * with a conditional UPDATE so concurrent redemptions cannot exceed the limit, and a redemption
 * for the same reference (invoice/order) is idempotent.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

const OXYFIT_COUPON_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const OXYFIT_COUPON_BULK_MAX = 5000;

function oxyfitCouponRandomCode(string $prefix = '', int $length = 8): string {
    $length = max(4, min(16, $length));
    $alpha = OXYFIT_COUPON_ALPHABET;
    $max = strlen($alpha) - 1;
    $body = '';
    for ($i = 0; $i < $length; $i++) $body .= $alpha[random_int(0, $max)];
    $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefix));
    return $prefix !== '' ? substr($prefix, 0, 12) . '-' . $body : $body;
}

function oxyfitCouponNormalizeCode(string $code): string {
    return strtoupper(trim($code));
}

function oxyfitCouponValidCode(string $code): bool {
    return (bool)preg_match('/^[A-Z0-9][A-Z0-9-]{2,39}$/', $code);
}

function oxyfitCouponParseDate($value, bool $endOfDay = false): ?string {
    $v = trim((string)$value);
    if ($v === '' || strtolower($v) === 'lifetime') return null;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v .= $endOfDay ? 'T23:59:59Z' : 'T00:00:00Z';
    $ts = strtotime($v);
    if ($ts === false) throw new InvalidArgumentException('Invalid date: ' . $value);
    return gmdate('c', $ts);
}

/** Validate and normalise the editable coupon rule fields. */
function oxyfitCouponRules(array $body, array $existing = []): array {
    $get = static fn(string $k, $d = null) => array_key_exists($k, $body) ? $body[$k] : ($existing[$k] ?? $d);
    $type = strtolower((string)$get('discountType', 'percent'));
    if (!in_array($type, ['percent', 'fixed'], true)) throw new InvalidArgumentException('Discount type must be percent or fixed.');
    $value = round((float)$get('discountValue', 0), 2);
    if ($value <= 0) throw new InvalidArgumentException('Discount value must be greater than zero.');
    if ($type === 'percent' && $value > 100) throw new InvalidArgumentException('Percentage discount cannot exceed 100.');
    $appliesTo = strtolower((string)$get('appliesTo', 'any'));
    if (!in_array($appliesTo, ['any', 'membership', 'pt', 'plan', 'product'], true)) throw new InvalidArgumentException('Unsupported coupon scope.');
    $audience = strtolower((string)$get('audience', 'any'));
    if (!in_array($audience, ['any', 'new_member', 'renewal', 'referral'], true)) throw new InvalidArgumentException('Unsupported coupon audience.');
    $startsAt = array_key_exists('startsAt', $body) ? oxyfitCouponParseDate($body['startsAt']) : ($existing['startsAt'] ?? null);
    $lifetime = !empty($body['lifetime']);
    $expiresAt = $lifetime ? null : (array_key_exists('expiresAt', $body) ? oxyfitCouponParseDate($body['expiresAt'], true) : ($existing['expiresAt'] ?? null));
    if ($startsAt && $expiresAt && strtotime($expiresAt) <= strtotime($startsAt)) throw new InvalidArgumentException('Expiry must be after the start date.');
    $usageLimit = $get('usageLimit', null);
    $usageLimit = ($usageLimit === null || $usageLimit === '' || (int)$usageLimit <= 0) ? null : (int)$usageLimit;
    $perCustomer = $get('perCustomerLimit', 1);
    $perCustomer = ($perCustomer === null || $perCustomer === '' || (int)$perCustomer <= 0) ? null : (int)$perCustomer;
    $minPurchase = max(0, round((float)$get('minPurchase', 0), 2));
    $maxDiscount = $get('maxDiscount', null);
    $maxDiscount = ($maxDiscount === null || $maxDiscount === '' || (float)$maxDiscount <= 0) ? null : round((float)$maxDiscount, 2);
    $status = strtolower((string)$get('status', 'active'));
    if (!in_array($status, ['active', 'inactive', 'archived'], true)) $status = 'active';
    return [
        'discountType' => $type,
        'discountValue' => $value,
        'appliesTo' => $appliesTo,
        'planId' => trim((string)$get('planId', '')) ?: null,
        'audience' => $audience,
        'campaign' => oxyfitSafeText((string)$get('campaign', ''), 120) ?: null,
        'startsAt' => $startsAt,
        'expiresAt' => $expiresAt,
        'usageLimit' => $usageLimit,
        'perCustomerLimit' => $perCustomer,
        'minPurchase' => $minPurchase,
        'maxDiscount' => $maxDiscount,
        'status' => $status,
        'description' => oxyfitSafeText((string)$get('description', ''), 500) ?: null,
    ];
}

function oxyfitCouponBranch(PDO $db, array $user, $requested): string {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $b = trim((string)$requested);
    if ($b === '' || strtolower($b) === 'all') {
        if (!isRootUser($user) && !isTenantAdmin($user) && normalizeRoleKey($user['role'] ?? '') !== 'global_manager') {
            throw new DomainException('Only administrators and global managers can create coupons valid at all branches.');
        }
        return 'all';
    }
    $b = oxyfitNormalizeBranchId($db, $b, $instId);
    if (!isRootUser($user)) {
        $err = getBranchAccessError($user, $b, $instId);
        if ($err !== null) throw new DomainException($err);
    }
    return $b;
}

function oxyfitCouponInsert(PDO $db, array $user, string $code, string $branchId, array $rules, ?string $batchId = null, array $extra = []): array {
    $now = gmdate('c');
    $row = array_merge([
        'id' => generateUuid('cpn'),
        'institutionId' => (string)($user['institutionId'] ?? 'inst_default'),
        'branchId' => $branchId,
        'code' => $code,
        'batchId' => $batchId,
        'isReferral' => !empty($extra['isReferral']) ? 1 : 0,
        'referrerStudentId' => $extra['referrerStudentId'] ?? null,
        'usedCount' => 0,
        'createdBy' => (string)($user['id'] ?? ''),
        'createdByName' => (string)($user['name'] ?? ($user['username'] ?? '')),
        'createdAt' => $now,
        'updatedAt' => $now,
    ], $rules);
    $cols = array_keys($row);
    $db->prepare("INSERT INTO coupons (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")
        ->execute(array_values($row));
    return $row;
}

function oxyfitCouponCreate(PDO $db, array $user, array $body): array {
    $rules = oxyfitCouponRules($body);
    if (!empty($body['isReferral'])) {
        $ref = trim((string)($body['referrerStudentId'] ?? ''));
        if ($ref === '') throw new InvalidArgumentException('A referral coupon needs the referring member ID.');
        $chk = $db->prepare("SELECT studentId FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
        $chk->execute([(string)($user['institutionId'] ?? 'inst_default'), $ref, $ref]);
        $found = $chk->fetchColumn();
        if (!$found) throw new InvalidArgumentException('The referring member was not found.');
        $body['referrerStudentId'] = (string)$found;
        if ($rules['audience'] === 'any') $rules['audience'] = 'referral';
    }
    $branchId = oxyfitCouponBranch($db, $user, $body['branchId'] ?? 'all');
    $custom = oxyfitCouponNormalizeCode((string)($body['code'] ?? ''));
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    if ($custom !== '') {
        if (!oxyfitCouponValidCode($custom)) throw new InvalidArgumentException('Coupon code must be 3-40 characters using letters, digits and hyphens.');
        $chk = $db->prepare("SELECT COUNT(*) FROM coupons WHERE institutionId = ? AND code = ?");
        $chk->execute([$instId, $custom]);
        if ((int)$chk->fetchColumn() > 0) throw new InvalidArgumentException('A coupon with this code already exists.');
        $row = oxyfitCouponInsert($db, $user, $custom, $branchId, $rules, null, $body);
    } else {
        $row = null;
        for ($i = 0; $i < 10 && !$row; $i++) {
            try {
                $row = oxyfitCouponInsert($db, $user, oxyfitCouponRandomCode((string)($body['prefix'] ?? ''), (int)($body['length'] ?? 8)), $branchId, $rules, null, $body);
            } catch (PDOException $e) {
                if (!preg_match('/unique|duplicate/i', $e->getMessage())) throw $e;
            }
        }
        if (!$row) throw new RuntimeException('Could not generate a unique coupon code. Try a longer code length.');
    }
    logAudit('coupons', 'coupon_created', 'coupon', $row['id'], "Coupon {$row['code']} created.", ['rules' => $rules, 'branchId' => $branchId], $user, $instId, $branchId === 'all' ? null : $branchId);
    return $row;
}

/**
 * Bulk generation is capped per request; the caller can run further batches. Codes are
 * inserted in one transaction, retrying individual collisions with fresh random codes.
 */
function oxyfitCouponBulkGenerate(PDO $db, array $user, array $body): array {
    $qty = (int)($body['quantity'] ?? 0);
    if ($qty < 1 || $qty > OXYFIT_COUPON_BULK_MAX) throw new InvalidArgumentException('Quantity must be between 1 and ' . OXYFIT_COUPON_BULK_MAX . ' per batch.');
    $length = max(6, min(16, (int)($body['length'] ?? 8)));
    $prefix = (string)($body['prefix'] ?? '');
    // Keep the code space far larger than the batch so collisions stay rare.
    if (pow(strlen(OXYFIT_COUPON_ALPHABET), $length) < $qty * 1000) throw new InvalidArgumentException('Code length is too short for this quantity.');
    $rules = oxyfitCouponRules($body);
    $branchId = oxyfitCouponBranch($db, $user, $body['branchId'] ?? 'all');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $batchId = generateUuid('cpb');
    $codes = [];
    dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $qty, $length, $prefix, $rules, $branchId, $batchId, $instId, $body, &$codes) {
        $tx->prepare("INSERT INTO coupon_batches (id, institutionId, prefix, quantity, paramsJson, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$batchId, $instId, $prefix ?: null, $qty, json_encode(['rules' => $rules, 'branchId' => $branchId, 'length' => $length]), (string)($user['id'] ?? ''), gmdate('c')]);
        $attempts = 0;
        while (count($codes) < $qty) {
            if (++$attempts > $qty * 3 + 20) throw new RuntimeException('Too many code collisions. Use a longer code length.');
            $code = oxyfitCouponRandomCode($prefix, $length);
            if (isset($codes[$code])) continue;
            $sp = 'cpn_' . count($codes);
            $tx->exec("SAVEPOINT {$sp}");
            try {
                oxyfitCouponInsert($tx, $user, $code, $branchId, $rules, $batchId, $body);
                $tx->exec("RELEASE SAVEPOINT {$sp}");
                $codes[$code] = true;
            } catch (PDOException $e) {
                $tx->exec("ROLLBACK TO SAVEPOINT {$sp}");
                $tx->exec("RELEASE SAVEPOINT {$sp}");
                if (!preg_match('/unique|duplicate/i', $e->getMessage())) throw $e;
            }
        }
    });
    logAudit('coupons', 'coupons_bulk_generated', 'coupon_batch', $batchId, "{$qty} coupons generated.", ['rules' => $rules, 'branchId' => $branchId, 'prefix' => $prefix], $user, $instId, $branchId === 'all' ? null : $branchId);
    return ['batchId' => $batchId, 'quantity' => $qty, 'sample' => array_slice(array_keys($codes), 0, 20)];
}

/** Computed lifecycle state shown in the coupon table. */
function oxyfitCouponState(array $c, ?int $now = null): string {
    $now = $now ?? time();
    if (($c['status'] ?? '') === 'archived') return 'archived';
    if (($c['status'] ?? '') === 'inactive') return 'inactive';
    if (!empty($c['expiresAt']) && strtotime((string)$c['expiresAt']) < $now) return 'expired';
    if (!empty($c['startsAt']) && strtotime((string)$c['startsAt']) > $now) return 'scheduled';
    if ($c['usageLimit'] !== null && $c['usageLimit'] !== '' && (int)$c['usedCount'] >= (int)$c['usageLimit']) return 'exhausted';
    return 'active';
}

function oxyfitCouponScopeWhere(array $user, array &$params): string {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $params[] = $instId;
    $sql = 'c.institutionId = ?';
    $scoped = getScopedBranchIds($user);
    if ($scoped !== null && !isRootUser($user) && !isTenantAdmin($user) && normalizeRoleKey($user['role'] ?? '') !== 'global_manager') {
        $branches = array_values(array_map('strval', $scoped));
        $branches[] = 'all';
        $sql .= ' AND c.branchId IN (' . implode(',', array_fill(0, count($branches), '?')) . ')';
        foreach ($branches as $b) $params[] = $b;
    }
    return $sql;
}

function oxyfitCouponList(PDO $db, array $user, array $f): array {
    $params = [];
    $where = [oxyfitCouponScopeWhere($user, $params)];
    $nowIso = gmdate('c');
    if (!empty($f['q'])) {
        $q = '%' . trim((string)$f['q']) . '%';
        $where[] = '(c.code LIKE ? OR c.campaign LIKE ? OR c.description LIKE ?)';
        array_push($params, $q, $q, $q);
    }
    if (!empty($f['discountType'])) { $where[] = 'c.discountType = ?'; $params[] = (string)$f['discountType']; }
    if (!empty($f['branchId']) && $f['branchId'] !== 'any') { $where[] = 'c.branchId = ?'; $params[] = (string)$f['branchId']; }
    if (!empty($f['batchId'])) { $where[] = 'c.batchId = ?'; $params[] = (string)$f['batchId']; }
    if (!empty($f['appliesTo'])) { $where[] = 'c.appliesTo = ?'; $params[] = (string)$f['appliesTo']; }
    if (!empty($f['kind'])) {
        if ($f['kind'] === 'referral') $where[] = 'c.isReferral = 1';
        elseif ($f['kind'] === 'campaign') $where[] = "c.campaign IS NOT NULL AND c.campaign <> ''";
    }
    $state = (string)($f['state'] ?? '');
    switch ($state) {
        case 'active':
            $where[] = "c.status = 'active' AND (c.expiresAt IS NULL OR c.expiresAt >= ?) AND (c.startsAt IS NULL OR c.startsAt <= ?) AND (c.usageLimit IS NULL OR c.usedCount < c.usageLimit)";
            array_push($params, $nowIso, $nowIso);
            break;
        case 'expired': $where[] = "c.status <> 'archived' AND c.expiresAt IS NOT NULL AND c.expiresAt < ?"; $params[] = $nowIso; break;
        case 'scheduled': $where[] = "c.status = 'active' AND c.startsAt IS NOT NULL AND c.startsAt > ?"; $params[] = $nowIso; break;
        case 'exhausted': $where[] = "c.usageLimit IS NOT NULL AND c.usedCount >= c.usageLimit"; break;
        case 'inactive': $where[] = "c.status = 'inactive'"; break;
        case 'archived': $where[] = "c.status = 'archived'"; break;
        case 'lifetime': $where[] = "c.expiresAt IS NULL AND c.status <> 'archived'"; break;
        default: $where[] = "c.status <> 'archived'";
    }
    $sortable = ['code' => 'c.code', 'createdAt' => 'c.createdAt', 'startsAt' => 'c.startsAt', 'expiresAt' => 'c.expiresAt', 'usedCount' => 'c.usedCount', 'discountValue' => 'c.discountValue', 'usageLimit' => 'c.usageLimit', 'branchId' => 'c.branchId'];
    $sort = $sortable[(string)($f['sort'] ?? 'createdAt')] ?? 'c.createdAt';
    $dir = strtolower((string)($f['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
    $page = max(1, (int)($f['page'] ?? 1));
    $limit = max(1, min(200, (int)($f['limit'] ?? 25)));
    $whereSql = implode(' AND ', $where);
    $cnt = $db->prepare("SELECT COUNT(*) FROM coupons c WHERE {$whereSql}");
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();
    $st = $db->prepare("SELECT c.* FROM coupons c WHERE {$whereSql} ORDER BY {$sort} {$dir}, c.id ASC LIMIT {$limit} OFFSET " . (($page - 1) * $limit));
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$r) {
        $r['state'] = oxyfitCouponState($r);
        $r['remaining'] = $r['usageLimit'] === null ? null : max(0, (int)$r['usageLimit'] - (int)$r['usedCount']);
    }
    unset($r);
    return ['coupons' => $rows, 'total' => $total, 'page' => $page, 'limit' => $limit];
}

function oxyfitCouponFind(PDO $db, string $instId, string $idOrCode): ?array {
    $st = $db->prepare("SELECT * FROM coupons WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
    $st->execute([$instId, $idOrCode, oxyfitCouponNormalizeCode($idOrCode)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Check whether a code applies to a purchase and compute the discount. Never mutates state.
 * $ctx: amount, branchId, appliesTo, planId, customerId, audience.
 */
function oxyfitCouponEvaluate(PDO $db, string $instId, string $code, array $ctx): array {
    $c = oxyfitCouponFind($db, $instId, $code);
    $fail = static fn(string $reason) => ['valid' => false, 'reason' => $reason, 'discountAmount' => 0.0, 'coupon' => null];
    if (!$c) return $fail('Coupon code not found.');
    $state = oxyfitCouponState($c);
    $messages = ['inactive' => 'This coupon is not active.', 'archived' => 'This coupon is no longer available.', 'expired' => 'This coupon has expired.', 'scheduled' => 'This coupon is not valid yet.', 'exhausted' => 'This coupon has reached its usage limit.'];
    if ($state !== 'active') return $fail($messages[$state] ?? 'This coupon cannot be used.');
    $branch = trim((string)($ctx['branchId'] ?? ''));
    if ($c['branchId'] !== 'all' && $branch !== '' && strcasecmp($c['branchId'], $branch) !== 0) return $fail('This coupon is not valid at this branch.');
    $applies = (string)($ctx['appliesTo'] ?? 'any');
    if ($c['appliesTo'] !== 'any' && $c['appliesTo'] !== $applies) return $fail('This coupon does not apply to this purchase.');
    if ($c['appliesTo'] === 'plan' && !empty($c['planId']) && (string)($ctx['planId'] ?? '') !== (string)$c['planId']) return $fail('This coupon applies to a different plan.');
    if ($c['audience'] !== 'any' && (string)($ctx['audience'] ?? '') !== $c['audience']) return $fail('This coupon is not available for this customer type.');
    $amount = round((float)($ctx['amount'] ?? 0), 2);
    if ($amount <= 0) return $fail('Purchase amount must be greater than zero.');
    if ($amount < (float)$c['minPurchase']) return $fail('Minimum purchase for this coupon is ' . number_format((float)$c['minPurchase'], 2) . '.');
    $customer = trim((string)($ctx['customerId'] ?? ''));
    if ($customer !== '' && $c['perCustomerLimit'] !== null) {
        $used = $db->prepare("SELECT COUNT(*) FROM coupon_redemptions WHERE couponId = ? AND customerId = ? AND status = 'redeemed'");
        $used->execute([$c['id'], $customer]);
        if ((int)$used->fetchColumn() >= (int)$c['perCustomerLimit']) return $fail('This customer has already used this coupon.');
    }
    if ($c['isReferral'] && $customer !== '' && (string)$c['referrerStudentId'] === $customer) return $fail('A referral coupon cannot be used by the referring member.');
    $discount = $c['discountType'] === 'percent' ? $amount * ((float)$c['discountValue'] / 100) : (float)$c['discountValue'];
    if ($c['maxDiscount'] !== null) $discount = min($discount, (float)$c['maxDiscount']);
    $discount = round(min($discount, $amount), 2);
    return ['valid' => true, 'reason' => '', 'discountAmount' => $discount, 'finalAmount' => round($amount - $discount, 2), 'coupon' => $c];
}

function oxyfitCouponRedeem(PDO $db, array $user, array $body): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $code = oxyfitCouponNormalizeCode((string)($body['code'] ?? ''));
    $refType = oxyfitSafeText((string)($body['referenceType'] ?? ''), 40);
    $refId = oxyfitSafeText((string)($body['referenceId'] ?? ''), 80);
    return dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $body, $instId, $code, $refType, $refId) {
        $c = oxyfitCouponFind($tx, $instId, $code);
        // MySQL/MariaDB: serialise redemptions of one coupon and read the latest committed redemptions, so
        // parallel requests for the same reference cannot each pass the duplicate check.
        $lock = $tx->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        if ($c && $lock !== '') $tx->prepare("SELECT id FROM coupons WHERE id = ?" . $lock)->execute([$c['id']]);
        if ($c && $refType !== '' && $refId !== '') {
            $dup = $tx->prepare("SELECT * FROM coupon_redemptions WHERE couponId = ? AND referenceType = ? AND referenceId = ? AND status = 'redeemed' LIMIT 1" . $lock);
            $dup->execute([$c['id'], $refType, $refId]);
            if ($existing = $dup->fetch(PDO::FETCH_ASSOC)) return ['redemption' => $existing, 'idempotent' => true];
        }
        $eval = oxyfitCouponEvaluate($tx, $instId, $code, $body);
        if (!$eval['valid']) throw new InvalidArgumentException($eval['reason']);
        $c = $eval['coupon'];
        $upd = $tx->prepare("UPDATE coupons SET usedCount = usedCount + 1, updatedAt = ? WHERE id = ? AND status = 'active' AND (usageLimit IS NULL OR usedCount < usageLimit)");
        $upd->execute([gmdate('c'), $c['id']]);
        if ($upd->rowCount() !== 1) throw new InvalidArgumentException('This coupon has reached its usage limit.');
        $row = [
            'id' => generateUuid('cpr'),
            'institutionId' => $instId,
            'branchId' => trim((string)($body['branchId'] ?? '')) ?: (string)($user['branchId'] ?? 'HQ'),
            'couponId' => $c['id'],
            'code' => $c['code'],
            'customerId' => trim((string)($body['customerId'] ?? '')) ?: null,
            'customerName' => oxyfitSafeText((string)($body['customerName'] ?? ''), 180) ?: null,
            'referenceType' => $refType ?: null,
            'referenceId' => $refId ?: null,
            'orderAmount' => round((float)($body['amount'] ?? 0), 2),
            'discountAmount' => $eval['discountAmount'],
            'status' => 'redeemed',
            'redeemedBy' => (string)($user['id'] ?? ''),
            'createdAt' => gmdate('c'),
        ];
        $cols = array_keys($row);
        $tx->prepare("INSERT INTO coupon_redemptions (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")->execute(array_values($row));
        logAudit('coupons', 'coupon_redeemed', 'coupon', $c['id'], "Coupon {$c['code']} redeemed for " . number_format($eval['discountAmount'], 2) . '.', ['redemptionId' => $row['id'], 'reference' => $refType . ':' . $refId], $user, $instId, $row['branchId']);
        return ['redemption' => $row, 'idempotent' => false];
    });
}

function oxyfitCouponReverse(PDO $db, array $user, string $redemptionId, string $reason): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    if (trim($reason) === '') throw new InvalidArgumentException('A reason is required to reverse a redemption.');
    return dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $redemptionId, $reason, $instId) {
        $st = $tx->prepare("SELECT * FROM coupon_redemptions WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$redemptionId, $instId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new OutOfBoundsException('Redemption not found.');
        if ($r['status'] !== 'redeemed') throw new InvalidArgumentException('This redemption has already been reversed.');
        $tx->prepare("UPDATE coupon_redemptions SET status = 'reversed', reversedBy = ?, reversedAt = ?, reason = ? WHERE id = ?")
            ->execute([(string)($user['id'] ?? ''), gmdate('c'), oxyfitSafeText($reason, 500), $r['id']]);
        $tx->prepare("UPDATE coupons SET usedCount = CASE WHEN usedCount > 0 THEN usedCount - 1 ELSE 0 END, updatedAt = ? WHERE id = ?")->execute([gmdate('c'), $r['couponId']]);
        logAudit('coupons', 'coupon_redemption_reversed', 'coupon', $r['couponId'], "Coupon {$r['code']} redemption reversed.", ['redemptionId' => $r['id'], 'reason' => $reason], $user, $instId, $r['branchId']);
        return array_merge($r, ['status' => 'reversed']);
    });
}

function oxyfitCouponUpdate(PDO $db, array $user, string $id, array $body): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $c = oxyfitCouponFind($db, $instId, $id);
    if (!$c) throw new OutOfBoundsException('Coupon not found.');
    if (!isRootUser($user) && $c['branchId'] !== 'all') {
        $err = getBranchAccessError($user, (string)$c['branchId'], $instId);
        if ($err !== null) throw new DomainException($err);
    }
    if ($c['branchId'] === 'all' && !isRootUser($user) && !isTenantAdmin($user) && normalizeRoleKey($user['role'] ?? '') !== 'global_manager') {
        throw new DomainException('Only administrators and global managers can change all-branch coupons.');
    }
    // Once used, the discount terms are frozen so past redemptions stay explainable.
    if ((int)$c['usedCount'] > 0) {
        foreach (['discountType', 'discountValue', 'appliesTo', 'maxDiscount'] as $locked) {
            if (array_key_exists($locked, $body) && (string)$body[$locked] !== (string)$c[$locked]) {
                throw new InvalidArgumentException('Discount terms cannot change after a coupon has been used. Create a new coupon instead.');
            }
        }
    }
    $rules = oxyfitCouponRules($body, $c);
    $sets = [];
    $params = [];
    foreach ($rules as $k => $v) { $sets[] = "{$k} = ?"; $params[] = $v; }
    $sets[] = 'updatedAt = ?';
    $params[] = gmdate('c');
    $params[] = $c['id'];
    $db->prepare("UPDATE coupons SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
    $after = oxyfitCouponFind($db, $instId, $c['id']);
    logAudit('coupons', 'coupon_updated', 'coupon', $c['id'], "Coupon {$c['code']} updated.", ['before' => array_intersect_key($c, $rules), 'after' => $rules], $user, $instId, $c['branchId'] === 'all' ? null : $c['branchId']);
    return $after;
}

function oxyfitCouponRedemptions(PDO $db, array $user, string $couponId): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $st = $db->prepare("SELECT * FROM coupon_redemptions WHERE institutionId = ? AND couponId = ? ORDER BY createdAt DESC LIMIT 500");
    $st->execute([$instId, $couponId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Reserve a coupon for a purchase that is about to be created. The redemption is recorded
 * against a temporary reference, then pointed at the real document by oxyfitCouponFinalizeClaim
 * or reversed by oxyfitCouponReleaseClaim if creating the document fails.
 */
function oxyfitCouponClaim(PDO $db, array $user, string $code, array $ctx): array {
    $code = oxyfitCouponNormalizeCode($code);
    if ($code === '') throw new InvalidArgumentException('Enter a coupon code.');
    $res = oxyfitCouponRedeem($db, $user, $ctx + ['code' => $code, 'referenceType' => 'pending', 'referenceId' => generateUuid('cpclaim')]);
    $r = $res['redemption'];
    return ['redemptionId' => $r['id'], 'couponId' => $r['couponId'], 'code' => $r['code'], 'discountAmount' => (float)$r['discountAmount']];
}

function oxyfitCouponFinalizeClaim(PDO $db, array $claim, string $refType, string $refId): void {
    $db->prepare("UPDATE coupon_redemptions SET referenceType = ?, referenceId = ? WHERE id = ?")->execute([$refType, $refId, $claim['redemptionId']]);
}

function oxyfitCouponReleaseClaim(PDO $db, array $user, array $claim): void {
    try {
        oxyfitCouponReverse($db, $user, $claim['redemptionId'], 'Purchase was not completed.');
    } catch (Throwable $e) {
        error_log('Coupon claim release failed: ' . $e->getMessage());
    }
}

/** Split a discount across lines in proportion to their amounts; the rounding remainder goes to the largest line. */
function oxyfitCouponDistribute(array $bases, float $discount): array {
    $total = array_sum($bases);
    $out = array_fill_keys(array_keys($bases), 0.0);
    if ($total <= 0 || $discount <= 0) return $out;
    $given = 0.0;
    foreach ($bases as $k => $b) { $out[$k] = round($discount * $b / $total, 2); $given += $out[$k]; }
    $big = array_search(max($bases), $bases, true);
    $out[$big] = round($out[$big] + ($discount - $given), 2);
    return $out;
}
