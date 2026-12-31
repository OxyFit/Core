<?php
/**
 * Membership lifecycle (renew, change plan, freeze, cancel, branch access), the check-in access
 * policy shared by every attendance method, and attendance reports.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

const OXYFIT_MEMBERSHIP_PLAN_MONTHS = ['monthly' => 1, 'quarterly' => 3, 'half-yearly' => 6, 'half yearly' => 6, 'halfyearly' => 6, 'yearly' => 12, 'annual' => 12];
const OXYFIT_ATTENDANCE_METHODS = ['manual', 'kiosk', 'qr', 'barcode', 'card', 'rfid', 'biometric'];
const OXYFIT_ATTENDANCE_POLICY_DEFAULTS = ['blockExpired' => true, 'blockFrozen' => true, 'blockCancelled' => true, 'blockInactive' => true, 'expiryGraceDays' => 0, 'maxFreezeDays' => 90];

function oxyfitMembershipPlanMonths(string $plan): ?int {
    $key = strtolower(trim($plan));
    return OXYFIT_MEMBERSHIP_PLAN_MONTHS[$key] ?? null;
}

function oxyfitAttendancePolicy(PDO $db, string $institutionId): array {
    $policy = OXYFIT_ATTENDANCE_POLICY_DEFAULTS;
    try {
        $st = $db->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
        $st->execute(['attendancePolicy:' . $institutionId]);
        $saved = json_decode((string)$st->fetchColumn(), true);
        if (is_array($saved)) {
            foreach ($policy as $k => $v) {
                if (array_key_exists($k, $saved)) $policy[$k] = is_bool($v) ? (bool)$saved[$k] : max(0, (int)$saved[$k]);
            }
        }
    } catch (Throwable $e) {}
    return $policy;
}

function oxyfitAttendancePolicySave(PDO $db, string $institutionId, array $input, array $actor): array {
    $policy = oxyfitAttendancePolicy($db, $institutionId);
    foreach ($policy as $k => $v) {
        if (!array_key_exists($k, $input)) continue;
        $policy[$k] = is_bool($v) ? filter_var($input[$k], FILTER_VALIDATE_BOOLEAN) : max(0, min(365, (int)$input[$k]));
    }
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $db->prepare(($driver === 'mysql' ? 'REPLACE' : 'INSERT OR REPLACE') . " INTO config (`key`, `value`) VALUES (?, ?)")->execute(['attendancePolicy:' . $institutionId, json_encode($policy)]);
    logAudit('attendance', 'access_policy_updated', 'config', 'attendancePolicy', 'Check-in access policy updated.', $policy, $actor, $institutionId);
    return $policy;
}

/** Where a member's membership stands on a given day. */
function oxyfitMembershipState(array $student, ?string $today = null): array {
    $today = $today ?: date('Y-m-d');
    $status = strtolower((string)($student['membershipStatus'] ?? ''));
    $expires = substr((string)($student['membershipExpiresAt'] ?? ''), 0, 10);
    $freezeFrom = (string)($student['freezeFrom'] ?? '');
    $freezeUntil = (string)($student['freezeUntil'] ?? '');
    if (strtolower((string)($student['accountStatus'] ?? 'active')) === 'inactive') $state = 'inactive';
    elseif ($status === 'cancelled') $state = 'cancelled';
    elseif ($freezeFrom !== '' && $freezeUntil !== '' && $freezeFrom <= $today && $today <= $freezeUntil) $state = 'frozen';
    elseif ($expires !== '' && $expires < $today) $state = 'expired';
    elseif ($expires === '') $state = 'no_expiry';
    else $state = 'active';
    return ['state' => $state, 'expiresAt' => $expires ?: null, 'freezeFrom' => $freezeFrom ?: null, 'freezeUntil' => $freezeUntil ?: null, 'plan' => (string)($student['membershipPlan'] ?? '')];
}

function oxyfitMembershipLoad(PDO $db, string $institutionId, string $studentKey): ?array {
    $st = $db->prepare("SELECT * FROM students WHERE institutionId = ? AND (id = ? OR LOWER(studentId) = LOWER(?)) LIMIT 1");
    $st->execute([$institutionId, $studentKey, $studentKey]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function oxyfitMembershipRecordEvent(PDO $db, array $student, string $action, array $data, ?array $actor): void {
    $db->prepare("INSERT INTO membership_events (id, institutionId, branchId, studentId, action, fromPlan, toPlan, fromExpiresAt, toExpiresAt, freezeFrom, freezeUntil, amount, reason, sourceRef, actorId, actorName, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            generateUuid('mev'), $student['institutionId'], $student['branchId'] ?? 'HQ', $student['id'], $action,
            $data['fromPlan'] ?? null, $data['toPlan'] ?? null, $data['fromExpiresAt'] ?? null, $data['toExpiresAt'] ?? null,
            $data['freezeFrom'] ?? null, $data['freezeUntil'] ?? null, (float)($data['amount'] ?? 0), $data['reason'] ?? null,
            $data['sourceRef'] ?? null, (string)($actor['id'] ?? 'system'), (string)($actor['name'] ?? $actor['username'] ?? 'System'), date('c'),
        ]);
    logAudit('membership', 'membership_' . $action, 'student', (string)$student['id'], "Membership {$action} for {$student['name']}.", $data, $actor, $student['institutionId'], $student['branchId'] ?? null);
}

function oxyfitMembershipAddMonths(string $ymd, int $months): string {
    $d = new DateTimeImmutable($ymd);
    $day = (int)$d->format('d');
    $target = $d->modify('first day of this month')->modify("+{$months} month");
    $last = (int)$target->format('t');
    return $target->setDate((int)$target->format('Y'), (int)$target->format('m'), min($day, $last))->format('Y-m-d');
}

/**
 * Extend a membership. A renewal starts from today if the membership has lapsed, otherwise from the
 * current expiry. The same sourceRef (e.g. a receipt number) never extends twice.
 */
function oxyfitMembershipRenew(PDO $db, array $student, array $input, ?array $actor): array {
    $sourceRef = trim((string)($input['sourceRef'] ?? ''));
    if ($sourceRef !== '') {
        $dup = $db->prepare("SELECT COUNT(*) FROM membership_events WHERE institutionId = ? AND studentId = ? AND action IN ('purchased','renewed') AND sourceRef = ?");
        $dup->execute([$student['institutionId'], $student['id'], $sourceRef]);
        if ((int)$dup->fetchColumn() > 0) return ['alreadyApplied' => true, 'membership' => oxyfitMembershipState($student)];
    }
    $plan = trim((string)($input['plan'] ?? $student['membershipPlan'] ?? ''));
    $months = isset($input['months']) ? (int)$input['months'] : (oxyfitMembershipPlanMonths($plan) ?? 0);
    if ($months < 1 || $months > 36) throw new InvalidArgumentException('Choose a plan with a known duration, or give the number of months (1–36).');
    $state = oxyfitMembershipState($student);
    if ($state['state'] === 'cancelled' && empty($input['reactivate'])) throw new InvalidArgumentException('This membership is cancelled. Reactivate it explicitly to renew.');
    $today = date('Y-m-d');
    $base = ($state['expiresAt'] && $state['expiresAt'] >= $today) ? $state['expiresAt'] : $today;
    $newExpiry = oxyfitMembershipAddMonths($base, $months);
    $action = $state['expiresAt'] ? 'renewed' : 'purchased';
    $db->prepare("UPDATE students SET membershipPlan = ?, membershipExpiresAt = ?, membershipStatus = 'active', membershipStartsAt = COALESCE(NULLIF(membershipStartsAt, ''), ?), updatedAt = ? WHERE id = ? AND institutionId = ?")
        ->execute([$plan !== '' ? $plan : ($student['membershipPlan'] ?? 'Monthly'), $newExpiry, $base, date('c'), $student['id'], $student['institutionId']]);
    oxyfitMembershipRecordEvent($db, $student, $action, ['fromPlan' => $student['membershipPlan'] ?? null, 'toPlan' => $plan, 'fromExpiresAt' => $state['expiresAt'], 'toExpiresAt' => $newExpiry, 'amount' => $input['amount'] ?? 0, 'sourceRef' => $sourceRef ?: null, 'reason' => $input['reason'] ?? null], $actor);
    require_once __DIR__ . '/workflows.php';
    oxyfitMembershipAfterRenewal($db, $student, $newExpiry, $sourceRef);
    return ['alreadyApplied' => false, 'membership' => oxyfitMembershipState(oxyfitMembershipLoad($db, $student['institutionId'], $student['id']))];
}

/** Upgrade or downgrade. Takes effect now; the expiry date only changes if one is given. No automatic proration. */
function oxyfitMembershipChangePlan(PDO $db, array $student, array $input, ?array $actor): array {
    $plan = trim((string)($input['plan'] ?? ''));
    if ($plan === '' || mb_strlen($plan) > 50) throw new InvalidArgumentException('Choose the new plan.');
    if (strcasecmp($plan, (string)($student['membershipPlan'] ?? '')) === 0) throw new InvalidArgumentException('The member is already on that plan.');
    $direction = in_array($input['direction'] ?? '', ['upgraded', 'downgraded'], true) ? $input['direction'] : 'plan_changed';
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('A reason is required to change the plan.');
    $newExpiry = trim((string)($input['expiresAt'] ?? ''));
    if ($newExpiry !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newExpiry)) throw new InvalidArgumentException('Expiry date must be YYYY-MM-DD.');
    $fields = 'membershipPlan = ?, updatedAt = ?'; $params = [$plan, date('c')];
    if (array_key_exists('monthlyFee', $input) && $input['monthlyFee'] !== '' && $input['monthlyFee'] !== null) {
        $fee = (float)$input['monthlyFee'];
        if ($fee < 0) throw new InvalidArgumentException('Fee cannot be negative.');
        $fields .= ', monthlyFee = ?'; $params[] = $fee;
    }
    if ($newExpiry !== '') { $fields .= ', membershipExpiresAt = ?'; $params[] = $newExpiry; }
    $params[] = $student['id']; $params[] = $student['institutionId'];
    $db->prepare("UPDATE students SET {$fields} WHERE id = ? AND institutionId = ?")->execute($params);
    oxyfitMembershipRecordEvent($db, $student, $direction, ['fromPlan' => $student['membershipPlan'] ?? null, 'toPlan' => $plan, 'fromExpiresAt' => $student['membershipExpiresAt'] ?? null, 'toExpiresAt' => $newExpiry ?: ($student['membershipExpiresAt'] ?? null), 'amount' => $input['amount'] ?? 0, 'reason' => $reason], $actor);
    return oxyfitMembershipState(oxyfitMembershipLoad($db, $student['institutionId'], $student['id']));
}

/** Freeze for a date range; the expiry moves out by the frozen days so the member loses nothing. */
function oxyfitMembershipFreeze(PDO $db, array $student, array $input, ?array $actor): array {
    $from = trim((string)($input['from'] ?? ''));
    $until = trim((string)($input['until'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) throw new InvalidArgumentException('Freeze dates must be YYYY-MM-DD.');
    if ($until < $from) throw new InvalidArgumentException('Freeze end must be on or after the start.');
    if ($from < date('Y-m-d')) throw new InvalidArgumentException('A freeze cannot start in the past.');
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('A reason is required to freeze a membership.');
    $state = oxyfitMembershipState($student);
    if (in_array($state['state'], ['cancelled', 'inactive', 'expired'], true)) throw new InvalidArgumentException("A {$state['state']} membership cannot be frozen.");
    if (!empty($student['freezeUntil']) && (string)$student['freezeUntil'] >= date('Y-m-d')) throw new InvalidArgumentException('This membership already has a freeze in place. Unfreeze it first.');
    $days = (int)((new DateTimeImmutable($from))->diff(new DateTimeImmutable($until))->days) + 1;
    $policy = oxyfitAttendancePolicy($db, (string)$student['institutionId']);
    if ($days > (int)$policy['maxFreezeDays']) throw new InvalidArgumentException("A freeze can be at most {$policy['maxFreezeDays']} days.");
    $newExpiry = $state['expiresAt'] ? (new DateTimeImmutable($state['expiresAt']))->modify("+{$days} day")->format('Y-m-d') : null;
    $db->prepare("UPDATE students SET freezeFrom = ?, freezeUntil = ?, membershipExpiresAt = COALESCE(?, membershipExpiresAt), updatedAt = ? WHERE id = ? AND institutionId = ?")
        ->execute([$from, $until, $newExpiry, date('c'), $student['id'], $student['institutionId']]);
    oxyfitMembershipRecordEvent($db, $student, 'frozen', ['freezeFrom' => $from, 'freezeUntil' => $until, 'fromExpiresAt' => $state['expiresAt'], 'toExpiresAt' => $newExpiry, 'reason' => $reason], $actor);
    return oxyfitMembershipState(oxyfitMembershipLoad($db, $student['institutionId'], $student['id']));
}

/** End a freeze early; unused frozen days are taken back off the expiry. */
function oxyfitMembershipUnfreeze(PDO $db, array $student, array $input, ?array $actor): array {
    $from = (string)($student['freezeFrom'] ?? '');
    $until = (string)($student['freezeUntil'] ?? '');
    $today = date('Y-m-d');
    if ($from === '' || $until === '' || $until < $today) throw new InvalidArgumentException('This membership is not frozen.');
    $resumeOn = $from > $today ? $from : $today;
    $unused = (int)((new DateTimeImmutable($resumeOn))->diff(new DateTimeImmutable($until))->days) + ($from > $today ? 1 : 0);
    $expires = substr((string)($student['membershipExpiresAt'] ?? ''), 0, 10);
    $newExpiry = $expires !== '' ? (new DateTimeImmutable($expires))->modify("-{$unused} day")->format('Y-m-d') : null;
    $endedUntil = $from > $today ? null : (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
    $db->prepare("UPDATE students SET freezeFrom = ?, freezeUntil = ?, membershipExpiresAt = COALESCE(?, membershipExpiresAt), updatedAt = ? WHERE id = ? AND institutionId = ?")
        ->execute([$endedUntil ? $from : null, $endedUntil, $newExpiry, date('c'), $student['id'], $student['institutionId']]);
    oxyfitMembershipRecordEvent($db, $student, 'unfrozen', ['freezeFrom' => $from, 'freezeUntil' => $until, 'fromExpiresAt' => $expires ?: null, 'toExpiresAt' => $newExpiry, 'reason' => trim((string)($input['reason'] ?? '')) ?: 'Freeze ended early'], $actor);
    return oxyfitMembershipState(oxyfitMembershipLoad($db, $student['institutionId'], $student['id']));
}

/** Cancel: access stops; nothing is deleted. Any refund goes through the refund workflow. */
function oxyfitMembershipCancel(PDO $db, array $student, array $input, ?array $actor): array {
    $reason = trim((string)($input['reason'] ?? ''));
    if (mb_strlen($reason) < 3) throw new InvalidArgumentException('A cancellation reason is required.');
    if (strtolower((string)($student['membershipStatus'] ?? '')) === 'cancelled') throw new InvalidArgumentException('This membership is already cancelled.');
    $db->prepare("UPDATE students SET membershipStatus = 'cancelled', updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([date('c'), $student['id'], $student['institutionId']]);
    oxyfitMembershipRecordEvent($db, $student, 'cancelled', ['fromPlan' => $student['membershipPlan'] ?? null, 'fromExpiresAt' => $student['membershipExpiresAt'] ?? null, 'reason' => $reason], $actor);
    return oxyfitMembershipState(oxyfitMembershipLoad($db, $student['institutionId'], $student['id']));
}

function oxyfitMembershipReactivate(PDO $db, array $student, array $input, ?array $actor): array {
    if (strtolower((string)($student['membershipStatus'] ?? '')) !== 'cancelled') throw new InvalidArgumentException('Only a cancelled membership can be reactivated.');
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('A reason is required to reactivate.');
    $db->prepare("UPDATE students SET membershipStatus = 'active', updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([date('c'), $student['id'], $student['institutionId']]);
    oxyfitMembershipRecordEvent($db, $student, 'reactivated', ['reason' => $reason], $actor);
    return oxyfitMembershipState(oxyfitMembershipLoad($db, $student['institutionId'], $student['id']));
}

function oxyfitMembershipAccessBranches(array $student): array {
    $extra = json_decode((string)($student['accessBranchIdsJson'] ?? ''), true);
    $list = array_merge([(string)($student['branchId'] ?? 'HQ')], is_array($extra) ? array_map('strval', $extra) : []);
    return array_values(array_unique(array_filter($list, static fn($b) => $b !== '')));
}

function oxyfitMembershipSetBranches(PDO $db, array $student, array $branchIds, ?array $actor): array {
    $clean = [];
    $chk = $db->prepare("SELECT COUNT(*) FROM branches WHERE id = ? AND institutionId = ?");
    foreach ($branchIds as $b) {
        $b = trim((string)$b);
        if ($b === '' || $b === (string)$student['branchId']) continue;
        $chk->execute([$b, $student['institutionId']]);
        if ((int)$chk->fetchColumn() === 0) throw new InvalidArgumentException("Branch {$b} does not exist.");
        $clean[] = $b;
    }
    $clean = array_values(array_unique($clean));
    $db->prepare("UPDATE students SET accessBranchIdsJson = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([$clean ? json_encode($clean) : null, date('c'), $student['id'], $student['institutionId']]);
    oxyfitMembershipRecordEvent($db, $student, 'branch_access_changed', ['reason' => 'Additional branches: ' . ($clean ? implode(', ', $clean) : 'none')], $actor);
    return oxyfitMembershipAccessBranches(array_merge($student, ['accessBranchIdsJson' => $clean ? json_encode($clean) : null]));
}

function oxyfitMembershipHistory(PDO $db, array $student): array {
    $st = $db->prepare("SELECT * FROM membership_events WHERE institutionId = ? AND studentId = ? ORDER BY createdAt DESC LIMIT 200");
    $st->execute([$student['institutionId'], $student['id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Decide whether a member may check in at a branch today. Returns allowed plus a reason code when
 * not; the caller decides whether an authorised override applies.
 */
function oxyfitAttendanceAccessDecision(PDO $db, array $student, string $branchId, ?string $today = null): array {
    $policy = oxyfitAttendancePolicy($db, (string)$student['institutionId']);
    $state = oxyfitMembershipState($student, $today);
    $deny = static fn(string $code, string $msg) => ['allowed' => false, 'reasonCode' => $code, 'message' => $msg, 'membership' => $state];
    if ($state['state'] === 'inactive' && $policy['blockInactive']) return $deny('inactive', 'This member account is inactive.');
    if ($state['state'] === 'cancelled' && $policy['blockCancelled']) return $deny('cancelled', 'This membership is cancelled.');
    if ($state['state'] === 'frozen' && $policy['blockFrozen']) return $deny('frozen', "This membership is frozen until {$state['freezeUntil']}.");
    if ($state['state'] === 'expired' && $policy['blockExpired']) {
        $graceEnd = (new DateTimeImmutable($state['expiresAt']))->modify('+' . (int)$policy['expiryGraceDays'] . ' day')->format('Y-m-d');
        if (($today ?: date('Y-m-d')) > $graceEnd) return $deny('expired', "This membership expired on {$state['expiresAt']}.");
    }
    if (!in_array($branchId, oxyfitMembershipAccessBranches($student), true)) return $deny('branch_not_allowed', 'This membership does not include access to this branch.');
    return ['allowed' => true, 'reasonCode' => null, 'message' => '', 'membership' => $state];
}

function oxyfitAttendanceLogAccess(PDO $db, array $student, string $branchId, string $method, string $decision, ?string $reasonCode, ?array $actor, ?string $overrideReason = null, ?string $attendanceId = null): void {
    try {
        $db->prepare("INSERT INTO attendance_access_log (id, institutionId, branchId, studentId, method, decision, reasonCode, overrideBy, overrideReason, attendanceId, actorId, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('acl'), $student['institutionId'], $branchId, $student['studentId'] ?? $student['id'], $method, $decision, $reasonCode, $decision === 'override' ? (string)($actor['id'] ?? '') : null, $overrideReason, $attendanceId, (string)($actor['id'] ?? ''), date('c')]);
    } catch (Throwable $e) {}
}

/**
 * Attendance counts for daily, weekly or monthly buckets, plus check-ins by hour of day and by
 * weekday for peak-time analysis. Scoped by the caller's tenant and branches.
 */
function oxyfitAttendanceReport(PDO $db, array $user, array $filters): array {
    $period = in_array($filters['period'] ?? 'daily', ['daily', 'weekly', 'monthly'], true) ? ($filters['period'] ?? 'daily') : 'daily';
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($filters['to'] ?? '')) ? $filters['to'] : date('Y-m-d');
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($filters['from'] ?? '')) ? $filters['from'] : date('Y-m-d', strtotime($to . ' -29 days'));
    if ($from > $to) throw new InvalidArgumentException('The start date must be before the end date.');
    if ((strtotime($to) - strtotime($from)) / 86400 > 366) throw new InvalidArgumentException('Reports cover at most one year at a time.');
    $params = [];
    $where = buildScopeWhere($user, '', $params, $filters['branch'] ?? 'all');
    $where .= ' AND date BETWEEN ? AND ?';
    $params[] = $from; $params[] = $to;
    $st = $db->prepare("SELECT date, status, checkInAt, checkOutAt, accessMethod, accessOverrideBy FROM attendance WHERE {$where} LIMIT 200000");
    $st->execute($params);
    $buckets = []; $hours = array_fill(0, 24, 0); $weekdays = array_fill_keys(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], 0);
    $methods = []; $overrides = 0; $durations = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = (string)$r['date'];
        $key = $period === 'daily' ? $d : ($period === 'weekly' ? date('o-\WW', strtotime($d)) : substr($d, 0, 7));
        $buckets[$key] = $buckets[$key] ?? ['period' => $key, 'present' => 0, 'absent' => 0, 'excused' => 0];
        $status = in_array($r['status'], ['present', 'absent', 'excused'], true) ? $r['status'] : 'present';
        $buckets[$key][$status]++;
        if ($status !== 'present') continue;
        $weekdays[date('D', strtotime($d))]++;
        if (preg_match('/T(\d{2}):/', (string)$r['checkInAt'], $m)) $hours[(int)$m[1]]++;
        $method = (string)($r['accessMethod'] ?: 'manual');
        $methods[$method] = ($methods[$method] ?? 0) + 1;
        if (!empty($r['accessOverrideBy'])) $overrides++;
        if (!empty($r['checkOutAt']) && !empty($r['checkInAt'])) {
            $mins = (strtotime((string)$r['checkOutAt']) - strtotime((string)$r['checkInAt'])) / 60;
            if ($mins > 0 && $mins < 24 * 60) $durations[] = $mins;
        }
    }
    ksort($buckets);
    $peakHour = array_sum($hours) > 0 ? array_search(max($hours), $hours, true) : null;
    $dp = [];
    $dParams = [];
    $dWhere = buildScopeWhere($user, '', $dParams, $filters['branch'] ?? 'all');
    $dParams[] = $from; $dParams[] = $to;
    $denied = $db->prepare("SELECT reasonCode, COUNT(*) AS c FROM attendance_access_log WHERE {$dWhere} AND decision = 'denied' AND substr(createdAt, 1, 10) BETWEEN ? AND ? GROUP BY reasonCode");
    $denied->execute($dParams);
    foreach ($denied->fetchAll(PDO::FETCH_ASSOC) as $r) $dp[(string)$r['reasonCode']] = (int)$r['c'];
    return [
        'period' => $period, 'from' => $from, 'to' => $to,
        'buckets' => array_values($buckets),
        'byHour' => $hours, 'byWeekday' => $weekdays,
        'peakHour' => $peakHour === null ? null : sprintf('%02d:00–%02d:00', $peakHour, ($peakHour + 1) % 24),
        'byMethod' => $methods, 'overrides' => $overrides, 'deniedByReason' => $dp,
        'averageVisitMinutes' => $durations ? (int)round(array_sum($durations) / count($durations)) : null,
    ];
}
