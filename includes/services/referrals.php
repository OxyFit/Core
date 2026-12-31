<?php
// OxyFit - Referral Bonus & Salesperson Attribution Service

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

/**
 * Default referral bonus configuration for an organisation.
 */
function oxyfitReferralDefaults(): array {
    return [
        'enabled' => false,
        'bonusType' => 'fixed',
        'bonusValue' => 0.0,
        'minFeeAmount' => 0.0,
        'description' => '',
    ];
}

/**
 * Load referral bonus settings for an institution. Falls back to safe defaults
 * when no row has been stored yet.
 */
function oxyfitLoadReferralBonusSettings(PDO $db, $institutionId): array {
    $institutionId = trim((string)$institutionId) ?: 'inst_default';
    $defaults = oxyfitReferralDefaults();
    try {
        $stmt = $db->prepare("SELECT * FROM referral_bonus_settings WHERE institutionId = ? LIMIT 1");
        $stmt->execute([$institutionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $row = null;
    }
    if (!$row) return $defaults;
    return [
        'enabled' => (int)($row['enabled'] ?? 0) === 1,
        'bonusType' => strtolower((string)($row['bonusType'] ?? 'fixed')) === 'percentage' ? 'percentage' : 'fixed',
        'bonusValue' => round((float)($row['bonusValue'] ?? 0), 2),
        'minFeeAmount' => round((float)($row['minFeeAmount'] ?? 0), 2),
        'description' => (string)($row['description'] ?? ''),
        'updatedBy' => $row['updatedBy'] ?? null,
        'updatedAt' => $row['updatedAt'] ?? null,
    ];
}

/**
 * Validate referral bonus configuration input.
 */
function oxyfitValidateReferralBonusInput(array $body): array {
    $enabled = !empty($body['enabled']) && $body['enabled'] !== 'false' && $body['enabled'] !== '0';
    $bonusType = strtolower(trim((string)($body['bonusType'] ?? 'fixed')));
    if (!in_array($bonusType, ['fixed', 'percentage'], true)) {
        return ['ok' => false, 'error' => 'Bonus type must be fixed amount or percentage.'];
    }
    $rawValue = $body['bonusValue'] ?? 0;
    if ($rawValue === '' || $rawValue === null) $rawValue = 0;
    if (!is_numeric($rawValue) || !is_finite((float)$rawValue) || (float)$rawValue < 0) {
        return ['ok' => false, 'error' => 'Bonus value must be a valid non-negative number.'];
    }
    $bonusValue = round((float)$rawValue, 2);
    if ($bonusType === 'percentage' && $bonusValue > 100) {
        return ['ok' => false, 'error' => 'Percentage bonus cannot exceed 100%.'];
    }
    if ($bonusType === 'fixed' && $bonusValue > 10000000) {
        return ['ok' => false, 'error' => 'Fixed bonus amount is too large.'];
    }
    $rawMin = $body['minFeeAmount'] ?? 0;
    if ($rawMin === '' || $rawMin === null) $rawMin = 0;
    if (!is_numeric($rawMin) || !is_finite((float)$rawMin) || (float)$rawMin < 0) {
        return ['ok' => false, 'error' => 'Minimum fee amount must be a valid non-negative number.'];
    }
    $minFee = round((float)$rawMin, 2);
    $desc = oxyfitSafeText($body['description'] ?? '', 500);
    return [
        'ok' => true,
        'data' => [
            'enabled' => $enabled ? 1 : 0,
            'bonusType' => $bonusType,
            'bonusValue' => $bonusValue,
            'minFeeAmount' => $minFee,
            'description' => $desc,
        ],
    ];
}

/**
 * Persist referral bonus settings for one institution (portable across MySQL + SQLite).
 */
function oxyfitSaveReferralBonusSettings(PDO $db, $institutionId, array $data, $username = 'system'): array {
    $institutionId = trim((string)$institutionId) ?: 'inst_default';
    $now = date('c');
    $chk = $db->prepare("SELECT id FROM referral_bonus_settings WHERE institutionId = ? LIMIT 1");
    $chk->execute([$institutionId]);
    $existingId = $chk->fetchColumn();
    if ($existingId) {
        $db->prepare("UPDATE referral_bonus_settings SET enabled = ?, bonusType = ?, bonusValue = ?, minFeeAmount = ?, description = ?, updatedBy = ?, updatedAt = ? WHERE id = ?")
            ->execute([
                (int)$data['enabled'],
                $data['bonusType'],
                $data['bonusValue'],
                $data['minFeeAmount'],
                $data['description'] ?? '',
                $username,
                $now,
                $existingId,
            ]);
    } else {
        $id = 'rbs_' . substr(bin2hex(random_bytes(8)), 0, 16);
        $db->prepare("INSERT INTO referral_bonus_settings (id, institutionId, enabled, bonusType, bonusValue, minFeeAmount, description, updatedBy, updatedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $id,
                $institutionId,
                (int)$data['enabled'],
                $data['bonusType'],
                $data['bonusValue'],
                $data['minFeeAmount'],
                $data['description'] ?? '',
                $username,
                $now,
                $now,
            ]);
    }
    return oxyfitLoadReferralBonusSettings($db, $institutionId);
}

/**
 * Normalize and resolve referral + salesperson attribution fields from request
 * payloads, falling back to an existing row when present.
 */
function oxyfitNormalizeReferralFields(PDO $db, array $input, array $existing = [], $institutionId = 'inst_default'): array {
    $institutionId = trim((string)$institutionId) ?: 'inst_default';
    $pick = static function (array $keys, $fallback) use ($input, $existing) {
        foreach ($keys as $key) {
            if (array_key_exists($key, $input)) {
                return trim((string)($input[$key] ?? ''));
            }
        }
        foreach ($keys as $key) {
            if (array_key_exists($key, $existing) && trim((string)($existing[$key] ?? '')) !== '') {
                return trim((string)$existing[$key]);
            }
        }
        return trim((string)($fallback ?? ''));
    };
    $code = oxyfitSafeText($pick(['referralCode', 'referredByCode'], ''), 50);
    $referredByCode = oxyfitSafeText($pick(['referredByCode', 'referralCode'], $code), 50);
    if ($code === '' && $referredByCode !== '') $code = $referredByCode;
    if ($referredByCode === '' && $code !== '') $referredByCode = $code;
    $referredByName = oxyfitSafeText($pick(['referredByName', 'referrerName'], ''), 150);
    $referredByPhone = oxyfitSafeText($pick(['referredByPhone', 'referrerPhone'], ''), 50);
    $salespersonId = oxyfitSafeText($pick(['salespersonId'], ''), 50);
    $salespersonName = oxyfitSafeText($pick(['salespersonName'], ''), 150);
    if ($salespersonId !== '') {
        try {
            $stmt = $db->prepare("SELECT id, staffId, username, name, role FROM users WHERE institutionId = ? AND (id = ? OR username = ? OR staffId = ?) LIMIT 1");
            $stmt->execute([$institutionId, $salespersonId, $salespersonId, $salespersonId]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            $platformOrMember = $u && (in_array(strtolower((string)($u['role'] ?? '')), ['root', 'super_admin', 'platform_admin', 'member', 'student', 'candidate'], true) || strtolower((string)($u['username'] ?? '')) === 'root');
            if ($platformOrMember) {
                $salespersonId = '';
                $salespersonName = '';
            } elseif ($u) {
                $salespersonId = (string)$u['id'];
                $salespersonName = trim((string)($u['name'] ?? '')) ?: trim((string)($u['username'] ?? '')) ?: $salespersonName;
            }
        } catch (Throwable $e) {}
    }
    return [
        'referralCode' => $code,
        'referredByName' => $referredByName,
        'referredByPhone' => $referredByPhone,
        'referredByCode' => $referredByCode,
        'salespersonId' => $salespersonId,
        'salespersonName' => $salespersonName,
    ];
}

/**
 * Calculate the referral bonus for a given fee amount and settings.
 */
function oxyfitCalculateReferralBonus(array $settings, $sourceFeeAmount): array {
    $enabled = !empty($settings['enabled']);
    $type = strtolower((string)($settings['bonusType'] ?? 'fixed')) === 'percentage' ? 'percentage' : 'fixed';
    $value = round((float)($settings['bonusValue'] ?? 0), 2);
    $minFee = round((float)($settings['minFeeAmount'] ?? 0), 2);
    $fee = max(0.0, round((float)$sourceFeeAmount, 2));
    $eligible = $enabled && $value > 0 && $fee > 0 && $fee >= $minFee;
    $amount = 0.0;
    if ($eligible) {
        $amount = $type === 'percentage' ? round($fee * $value / 100, 2) : round($value, 2);
    }
    return [
        'eligible' => $eligible && $amount > 0,
        'bonusType' => $type,
        'bonusValue' => $value,
        'bonusAmount' => $amount,
    ];
}

/**
 * Record a referral attribution row for a newly enrolled student. Safe to call
 * multiple times: existing referrals for the same student/admission are reused.
 */
function oxyfitRecordReferralForEnrollment(PDO $db, array $opts): ?array {
    $institutionId = trim((string)($opts['institutionId'] ?? 'inst_default')) ?: 'inst_default';
    $branchId = trim((string)($opts['branchId'] ?? 'HQ')) ?: 'HQ';
    $code = trim((string)($opts['referralCode'] ?? $opts['referredByCode'] ?? ''));
    $referrerName = trim((string)($opts['referredByName'] ?? $opts['referrerName'] ?? ''));
    $referrerPhone = trim((string)($opts['referredByPhone'] ?? $opts['referrerPhone'] ?? ''));
    $referrerEmail = trim((string)($opts['referrerEmail'] ?? ''));
    $referredStudentId = trim((string)($opts['referredStudentId'] ?? ''));
    $referredAdmissionId = trim((string)($opts['referredAdmissionId'] ?? ''));
    $salespersonId = trim((string)($opts['salespersonId'] ?? ''));
    $salespersonName = trim((string)($opts['salespersonName'] ?? ''));
    $hasReferrer = $code !== '' || $referrerName !== '' || $referrerPhone !== '' || $referrerEmail !== '';
    $hasSalesperson = $salespersonId !== '' || $salespersonName !== '';
    if (!$hasReferrer && !$hasSalesperson) return null;

    try {
        if ($referredStudentId !== '' || $referredAdmissionId !== '') {
            $clauses = [];
            $params = [$institutionId];
            if ($referredStudentId !== '') { $clauses[] = 'referredStudentId = ?'; $params[] = $referredStudentId; }
            if ($referredAdmissionId !== '') { $clauses[] = 'referredAdmissionId = ?'; $params[] = $referredAdmissionId; }
            $dup = $db->prepare("SELECT * FROM referrals WHERE institutionId = ? AND (" . implode(' OR ', $clauses) . ") LIMIT 1");
            $dup->execute($params);
            $existing = $dup->fetch(PDO::FETCH_ASSOC);
            if ($existing) return $existing;
        }
    } catch (Throwable $e) {}

    $settings = oxyfitLoadReferralBonusSettings($db, $institutionId);
    $fee = max(0.0, round((float)($opts['sourceFeeAmount'] ?? 0), 2));
    $calc = oxyfitCalculateReferralBonus($settings, $fee);
    $now = date('c');
    $id = 'ref_' . substr(bin2hex(random_bytes(8)), 0, 16);
    $status = !empty($calc['eligible']) ? 'qualified' : 'pending';
    $qualifiedAt = $status === 'qualified' ? $now : null;
    $studentName = trim((string)($opts['referredStudentName'] ?? ''));
    $actor = (string)($opts['createdBy'] ?? 'system');

    $stmt = $db->prepare("INSERT INTO referrals (id, institutionId, branchId, referralCode, referrerName, referrerPhone, referrerEmail, referredType, referredStudentId, referredStudentName, referredAdmissionId, salespersonId, salespersonName, sourceFeeAmount, status, bonusType, bonusValue, bonusAmount, currency, qualifiedAt, paidAt, paidBy, payoutReference, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, 'student', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'INR', ?, NULL, NULL, NULL, ?, ?, ?, ?)");
    $stmt->execute([
        $id,
        $institutionId,
        $branchId,
        $code !== '' ? $code : null,
        $referrerName !== '' ? $referrerName : null,
        $referrerPhone !== '' ? $referrerPhone : null,
        $referrerEmail !== '' ? $referrerEmail : null,
        $referredStudentId !== '' ? $referredStudentId : null,
        $studentName !== '' ? $studentName : null,
        $referredAdmissionId !== '' ? $referredAdmissionId : null,
        $salespersonId !== '' ? $salespersonId : null,
        $salespersonName !== '' ? $salespersonName : null,
        $fee,
        $status,
        $calc['bonusType'],
        $calc['bonusValue'],
        $calc['bonusAmount'],
        $qualifiedAt,
        trim((string)($opts['notes'] ?? '')),
        $actor,
        $now,
        $now,
    ]);

    return getReferralById($db, $id, $institutionId);
}

function getReferralById(PDO $db, $idOrCode, $institutionId = null): ?array {
    $sql = "SELECT * FROM referrals WHERE id = ?";
    $params = [$idOrCode];
    if ($institutionId !== null && $institutionId !== '') {
        $sql .= " AND institutionId = ?";
        $params[] = $institutionId;
    }
    $sql .= " LIMIT 1";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * List referrals with optional scope filters.
 */
function oxyfitListReferrals(PDO $db, array $filters = []): array {
    $where = ['1 = 1'];
    $params = [];
    if (!empty($filters['institutionId'])) {
        $where[] = 'institutionId = ?';
        $params[] = $filters['institutionId'];
    }
    if (!empty($filters['branchId']) && $filters['branchId'] !== 'all') {
        $where[] = 'branchId = ?';
        $params[] = $filters['branchId'];
    }
    if (!empty($filters['branchIds']) && is_array($filters['branchIds'])) {
        $ids = array_values(array_filter(array_map('strval', $filters['branchIds']), static fn($b) => $b !== ''));
        if (empty($ids)) return [];
        $where[] = 'branchId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        foreach ($ids as $b) $params[] = $b;
    }
    if (!empty($filters['status'])) {
        $where[] = 'status = ?';
        $params[] = $filters['status'];
    }
    $stmt = $db->prepare("SELECT * FROM referrals WHERE " . implode(' AND ', $where) . " ORDER BY createdAt DESC LIMIT 1000");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Admin/root action on a referral: qualify, pay, void, or update notes/
 * payout details. Returns the updated row. Audit logging is done by caller.
 */
function oxyfitApplyReferralAction(PDO $db, $id, $action, array $body, array $actor = []): array {
    $institutionId = isRootUser($actor ?? []) ? null : (string)($actor['institutionId'] ?? 'inst_default');
    $existing = getReferralById($db, $id, $institutionId);
    if (!$existing) {
        throw new RuntimeException('Referral not found.');
    }
    $action = strtolower(trim((string)$action));
    if (!in_array($action, ['qualify', 'pay', 'void', 'update'], true)) {
        throw new InvalidArgumentException('Unsupported referral action.');
    }
    $now = date('c');
    $actorName = (string)($actor['username'] ?? $actor['name'] ?? 'system');
    $fields = [];
    $params = [];
    $notes = array_key_exists('notes', $body) ? oxyfitSafeText($body['notes'], 1000) : null;
    if ($notes !== null) {
        $fields[] = 'notes = ?';
        $params[] = $notes;
    }
    $payoutRef = array_key_exists('payoutReference', $body) ? oxyfitSafeText($body['payoutReference'], 120) : null;
    if ($payoutRef !== null && $payoutRef !== '') {
        $fields[] = 'payoutReference = ?';
        $params[] = $payoutRef;
    }
    if ($action === 'qualify') {
        if ($existing['status'] === 'paid' || $existing['status'] === 'void') {
            throw new RuntimeException('Only pending referrals can be qualified.');
        }
        if (!empty($body['sourceFeeAmount']) && is_numeric($body['sourceFeeAmount']) && (float)$body['sourceFeeAmount'] >= 0) {
            $fee = round((float)$body['sourceFeeAmount'], 2);
            $settings = oxyfitLoadReferralBonusSettings($db, $existing['institutionId']);
            $calc = oxyfitCalculateReferralBonus($settings, $fee);
            $fields[] = 'sourceFeeAmount = ?'; $params[] = $fee;
            $fields[] = 'bonusType = ?'; $params[] = $calc['bonusType'];
            $fields[] = 'bonusValue = ?'; $params[] = $calc['bonusValue'];
            $fields[] = 'bonusAmount = ?'; $params[] = $calc['bonusAmount'];
        } elseif (isset($body['bonusAmount']) && is_numeric($body['bonusAmount']) && (float)$body['bonusAmount'] >= 0) {
            $fields[] = 'bonusAmount = ?'; $params[] = round((float)$body['bonusAmount'], 2);
        }
        $fields[] = "status = 'qualified'";
        $fields[] = 'qualifiedAt = ?';
        $params[] = $now;
    } elseif ($action === 'pay') {
        if ($existing['status'] === 'void') {
            throw new RuntimeException('Voided referrals cannot be marked paid.');
        }
        if (isset($body['bonusAmount']) && is_numeric($body['bonusAmount']) && (float)$body['bonusAmount'] >= 0) {
            $fields[] = 'bonusAmount = ?'; $params[] = round((float)$body['bonusAmount'], 2);
        }
        if ($existing['status'] === 'pending') {
            $fields[] = 'qualifiedAt = ?';
            $params[] = $existing['qualifiedAt'] ?: $now;
        }
        $fields[] = "status = 'paid'";
        $fields[] = 'paidAt = ?'; $params[] = $now;
        $fields[] = 'paidBy = ?'; $params[] = $actorName;
    } elseif ($action === 'void') {
        if ($existing['status'] === 'paid') {
            throw new RuntimeException('Paid referrals cannot be voided.');
        }
        $fields[] = "status = 'void'";
    }
    if (empty($fields)) {
        return $existing;
    }
    $fields[] = 'updatedAt = ?';
    $params[] = $now;
    $params[] = $existing['id'];
    $db->prepare('UPDATE referrals SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
    return getReferralById($db, $existing['id'], $existing['institutionId']) ?: $existing;
}
