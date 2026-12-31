<?php
// OxyFit - role dashboard sections (sales, trainer, member, administrator, ROOT platform).
// Every figure is read from live records, scoped to the caller's organisation and branches.
// A missing optional table yields zero for that figure instead of failing the dashboard.

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

function oxyfitDashScopeSql(PDO $db, array $user, string $alias, array &$params): string {
    $p = $alias !== '' ? $alias . '.' : '';
    $sql = "{$p}institutionId = ?";
    $params[] = (string)($user['institutionId'] ?? 'inst_default');
    if (!isRootUser($user) && !isTenantAdmin($user) && normalizeRoleKey($user['role'] ?? '') !== 'global_manager') {
        $scoped = getScopedBranchIds($user, $db);
        if (is_array($scoped)) {
            $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
            if (!$clean) return $sql . ' AND 1=0';
            $sql .= " AND {$p}branchId IN (" . implode(',', array_fill(0, count($clean), '?')) . ')';
            foreach ($clean as $b) $params[] = $b;
        }
    }
    return $sql;
}

function oxyfitDashVal(PDO $db, string $sql, array $params, $default = 0) {
    try {
        $st = $db->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false || $v === null ? $default : $v;
    } catch (Throwable $e) {
        return $default;
    }
}

function oxyfitDashRows(PDO $db, string $sql, array $params): array {
    try {
        $st = $db->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Salesperson view: own leads, follow-ups, conversion, pipeline, commission and team target. */
function oxyfitDashSales(PDO $db, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $uid = (string)($user['id'] ?? '');
    $month = date('Y-m-01');
    $now = date('c');
    $today = date('Y-m-d');
    $mine = "institutionId = ? AND (ownerUserId = ? OR assignedTo = ?)";
    $mp = [$instId, $uid, $uid];
    $closed = "('won','converted','lost','archived','unqualified')";
    $won = (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM enquiries WHERE {$mine} AND status IN ('won','converted')", $mp);
    $lost = (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM enquiries WHERE {$mine} AND status = 'lost'", $mp);
    $commission = 0.0;
    foreach (oxyfitDashRows($db, "SELECT commissionJson FROM crm_conversions WHERE institutionId = ? AND status = 'active' AND convertedAt >= ?", [$instId, $month]) as $c) {
        $comm = json_decode((string)($c['commissionJson'] ?? '{}'), true) ?: [];
        foreach (($comm['allocations'] ?? []) as $a) {
            if ((string)($a['userId'] ?? '') === $uid) $commission += (float)($a['amount'] ?? 0);
        }
    }
    $target = null;
    $team = oxyfitDashRows($db, "SELECT t.id, t.name, t.targetPeriod, t.targetWon, t.targetValue FROM crm_team_members m JOIN crm_teams t ON t.id = m.teamId WHERE m.institutionId = ? AND m.userId = ? AND m.status = 'active' AND t.status = 'active' LIMIT 1", [$instId, $uid]);
    if ($team) {
        $t = $team[0];
        $period = (string)($t['targetPeriod'] ?: 'monthly');
        $start = $period === 'yearly' ? date('Y-01-01') : ($period === 'quarterly' ? date('Y-') . str_pad((string)(intdiv((int)date('n') - 1, 3) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01' : $month);
        $target = [
            'teamName' => $t['name'], 'period' => $period, 'periodStart' => $start,
            'targetWon' => (int)$t['targetWon'], 'targetValue' => (float)$t['targetValue'],
            'myWon' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM enquiries WHERE {$mine} AND status IN ('won','converted') AND COALESCE(convertedAt, updatedAt) >= ?", array_merge($mp, [$start])),
            'myWonValue' => round((float)oxyfitDashVal($db, "SELECT COALESCE(SUM(estimatedValue),0) FROM enquiries WHERE {$mine} AND status IN ('won','converted') AND COALESCE(convertedAt, updatedAt) >= ?", array_merge($mp, [$start])), 2),
        ];
    }
    return [
        'openLeads' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM enquiries WHERE {$mine} AND COALESCE(status,'') NOT IN {$closed}", $mp),
        'newLeadsThisMonth' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM enquiries WHERE {$mine} AND createdAt >= ?", array_merge($mp, [$month])),
        'wonThisMonth' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM enquiries WHERE {$mine} AND status IN ('won','converted') AND COALESCE(convertedAt, updatedAt) >= ?", array_merge($mp, [$month])),
        'conversionRate' => ($won + $lost) > 0 ? round($won * 100 / ($won + $lost), 1) : null,
        'pipelineValue' => round((float)oxyfitDashVal($db, "SELECT COALESCE(SUM(estimatedValue),0) FROM enquiries WHERE {$mine} AND COALESCE(status,'') NOT IN {$closed}", $mp), 2),
        'followupsDueToday' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM crm_followups WHERE institutionId = ? AND assignedTo = ? AND status = 'pending' AND dueAt >= ? AND dueAt <= ?", [$instId, $uid, $today, $today . 'T23:59:59Z']),
        'overdueFollowups' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM crm_followups WHERE institutionId = ? AND assignedTo = ? AND status = 'pending' AND dueAt < ?", [$instId, $uid, $now]),
        'commissionThisMonth' => round($commission, 2),
        'target' => $target,
        'pipeline' => oxyfitDashRows($db, "SELECT COALESCE(status,'new') AS stage, COUNT(*) AS leads, COALESCE(SUM(estimatedValue),0) AS value FROM enquiries WHERE {$mine} AND COALESCE(status,'') NOT IN {$closed} GROUP BY COALESCE(status,'new') ORDER BY leads DESC", $mp),
        'recentLeads' => oxyfitDashRows($db, "SELECT id, enquiryId, name, status, source, nextFollowUpAt, createdAt FROM enquiries WHERE {$mine} ORDER BY createdAt DESC LIMIT 6", $mp),
    ];
}

/** Trainer view: workout plans, member progress and own session performance. */
function oxyfitDashTrainer(PDO $db, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $uid = (string)($user['id'] ?? '');
    $month = date('Y-m-01');
    $today = date('Y-m-d');
    $members = oxyfitDashRows($db, "SELECT a.memberId, a.memberName, a.startDate,
            (SELECT COUNT(*) FROM pt_workout_plans w WHERE w.institutionId = a.institutionId AND w.memberId = a.memberId AND w.trainerId = a.trainerId AND w.status = 'active') AS activePlans,
            (SELECT MAX(sessionDate) FROM pt_sessions s WHERE s.institutionId = a.institutionId AND s.memberId = a.memberId AND s.trainerId = a.trainerId AND COALESCE(s.confirmationStatus, s.status) = 'completed') AS lastSession,
            (SELECT MAX(measuredDate) FROM member_bmi_records b WHERE b.institutionId = a.institutionId AND b.studentId = a.memberId AND COALESCE(b.isDeleted,0) = 0) AS lastProgress
        FROM pt_assignments a WHERE a.institutionId = ? AND a.trainerId = ? AND a.status = 'active' ORDER BY a.memberName LIMIT 50", [$instId, $uid]);
    $scheduled = (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND trainerId = ? AND sessionDate >= ? AND sessionDate <= ? AND COALESCE(confirmationStatus,'') NOT IN ('rescheduled')", [$instId, $uid, $month, $today]);
    $completed = (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND trainerId = ? AND sessionDate >= ? AND sessionDate <= ? AND COALESCE(confirmationStatus, status) = 'completed'", [$instId, $uid, $month, $today]);
    return [
        'activeWorkoutPlans' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM pt_workout_plans WHERE institutionId = ? AND trainerId = ? AND status = 'active'", [$instId, $uid]),
        'membersWithoutPlan' => count(array_filter($members, static fn($m) => (int)$m['activePlans'] === 0)),
        'progressRecordsThisMonth' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM member_bmi_records b WHERE b.institutionId = ? AND COALESCE(b.isDeleted,0) = 0 AND b.measuredDate >= ? AND (b.trainerId = ? OR b.studentId IN (SELECT memberId FROM pt_assignments WHERE institutionId = ? AND trainerId = ? AND status = 'active'))", [$instId, $month, $uid, $instId, $uid]),
        'sessionsScheduledThisMonth' => $scheduled,
        'sessionsCompletedThisMonth' => $completed,
        'completionRate' => $scheduled > 0 ? round($completed * 100 / $scheduled, 1) : null,
        'assignedMembers' => $members,
    ];
}

/** Member view: membership, payments, attendance, PT trainer, workout plan and progress. */
function oxyfitDashMember(PDO $db, array $user): array {
    $student = function_exists('oxyfitResolveLinkedStudent') ? oxyfitResolveLinkedStudent($db, $user) : null;
    if (!$student) return ['linked' => false];
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $sid = (string)$student['studentId'];
    $exp = (string)($student['membershipExpiresAt'] ?? '');
    $expDate = $exp !== '' ? substr($exp, 0, 10) : '';
    $daysLeft = $expDate !== '' ? (int)floor((strtotime($expDate) - strtotime(date('Y-m-d'))) / 86400) : null;
    $progress = oxyfitDashRows($db, "SELECT measuredDate, weightKg, bmi, bodyFatPct, muscleMassKg FROM member_bmi_records WHERE institutionId = ? AND studentId = ? AND COALESCE(isDeleted,0) = 0 ORDER BY measuredDate DESC, createdAt DESC LIMIT 2", [$instId, $sid]);
    $plan = oxyfitDashRows($db, "SELECT w.title, w.goal, w.startDate, w.endDate, u.name AS trainerName FROM pt_workout_plans w LEFT JOIN users u ON u.id = w.trainerId WHERE w.institutionId = ? AND w.memberId IN (?, ?) AND w.status = 'active' ORDER BY w.createdAt DESC LIMIT 1", [$instId, $sid, (string)($student['id'] ?? '')]);
    return [
        'linked' => true,
        'membership' => [
            'plan' => $student['membershipPlan'] ?? null,
            'status' => $student['membershipStatus'] ?? ($daysLeft !== null && $daysLeft < 0 ? 'expired' : 'active'),
            'startsAt' => $student['membershipStartsAt'] ?? ($student['joinDate'] ?? null),
            'expiresAt' => $expDate ?: null,
            'daysLeft' => $daysLeft,
            'feeStatus' => $student['feeStatus'] ?? null,
            'dueAmount' => round((float)($student['dueAmount'] ?? 0), 2),
        ],
        'attendanceThisMonth' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM attendance WHERE institutionId = ? AND studentId = ? AND date >= ? AND LOWER(COALESCE(status,'present')) = 'present'", [$instId, $sid, date('Y-m-01')]),
        'recentAttendance' => oxyfitDashRows($db, "SELECT date, time, status FROM attendance WHERE institutionId = ? AND studentId = ? ORDER BY date DESC LIMIT 5", [$instId, $sid]),
        'payments' => oxyfitDashRows($db, "SELECT invoiceId, date, category, finalPaid, paymentMethod, status FROM financials WHERE institutionId = ? AND studentId = ? ORDER BY date DESC, createdAt DESC LIMIT 5", [$instId, $sid]),
        'workoutPlan' => $plan[0] ?? null,
        'latestProgress' => $progress[0] ?? null,
        'previousProgress' => $progress[1] ?? null,
    ];
}

/** Administrator view: revenue, memberships, attendance, branch performance, profitability and recent activity. */
function oxyfitDashAdmin(PDO $db, array $user): array {
    $month = date('Y-m-01');
    $today = date('Y-m-d');
    $in7 = date('Y-m-d', strtotime('+7 days'));
    $sc = function (string $alias) use ($db, $user): array { $p = []; $w = oxyfitDashScopeSql($db, $user, $alias, $p); return [$w, $p]; };
    [$sw, $sp] = $sc('');
    $active = "LOWER(COALESCE(accountStatus,'active')) NOT IN ('inactive','archived','deleted')";
    $feeRevenue = (float)oxyfitDashVal($db, "SELECT COALESCE(SUM(finalPaid),0) FROM financials WHERE {$sw} AND UPPER(COALESCE(status,'PAID')) = 'PAID' AND date >= ?", array_merge($sp, [$month]));
    $retail = (float)oxyfitDashVal($db, "SELECT COALESCE(SUM(total),0) FROM inventory_sales WHERE {$sw} AND status = 'completed' AND createdAt >= ?", array_merge($sp, [$month]));
    $ledgerIn = (float)oxyfitDashVal($db, "SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE {$sw} AND entryType = 'credit' AND status = 'posted' AND txnDate >= ?", array_merge($sp, [$month]));
    $ledgerOut = (float)oxyfitDashVal($db, "SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE {$sw} AND entryType = 'debit' AND status = 'posted' AND txnDate >= ?", array_merge($sp, [$month]));
    $expenses = (float)oxyfitDashVal($db, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE {$sw} AND LOWER(COALESCE(approvalStatus,'approved')) = 'approved' AND date >= ?", array_merge($sp, [$month]));
    [$bw, $bp] = $sc('b');
    $branches = oxyfitDashRows($db, "SELECT b.code AS branchId, b.name,
            (SELECT COUNT(*) FROM students s WHERE s.institutionId = b.institutionId AND s.branchId = b.code AND LOWER(COALESCE(s.accountStatus,'active')) NOT IN ('inactive','archived','deleted')) AS members,
            (SELECT COALESCE(SUM(f.finalPaid),0) FROM financials f WHERE f.institutionId = b.institutionId AND f.branchId = b.code AND UPPER(COALESCE(f.status,'PAID')) = 'PAID' AND f.date >= ?) AS revenue,
            (SELECT COUNT(*) FROM enquiries e WHERE e.institutionId = b.institutionId AND e.branchId = b.code AND e.createdAt >= ?) AS newLeads,
            (SELECT COUNT(*) FROM enquiries e WHERE e.institutionId = b.institutionId AND e.branchId = b.code AND e.status IN ('won','converted') AND COALESCE(e.convertedAt, e.updatedAt) >= ?) AS conversions,
            (SELECT COUNT(*) FROM attendance a WHERE a.institutionId = b.institutionId AND a.branchId = b.code AND a.date >= ?) AS checkIns
        FROM branches b WHERE " . str_replace('b.branchId', 'b.code', $bw) . " ORDER BY b.name LIMIT 50", array_merge([$month, $month, $month, $month], $bp));
    $logParams = [];
    $logWhere = buildScopeWhere($user, '', $logParams, 'all') . (function_exists('visibleLogsWhere') ? visibleLogsWhere($user) : '');
    return [
        'memberships' => [
            'active' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM students WHERE {$sw} AND {$active} AND (membershipExpiresAt IS NULL OR membershipExpiresAt = '' OR substr(membershipExpiresAt,1,10) >= ?)", array_merge($sp, [$today])),
            'expiringIn7Days' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM students WHERE {$sw} AND {$active} AND substr(membershipExpiresAt,1,10) BETWEEN ? AND ?", array_merge($sp, [$today, $in7])),
            'expired' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM students WHERE {$sw} AND {$active} AND membershipExpiresAt IS NOT NULL AND membershipExpiresAt <> '' AND substr(membershipExpiresAt,1,10) < ?", array_merge($sp, [$today])),
            'newThisMonth' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM students WHERE {$sw} AND joinDate >= ?", array_merge($sp, [$month])),
        ],
        'revenue' => [
            'feesThisMonth' => round($feeRevenue, 2),
            'retailThisMonth' => round($retail, 2),
            'ledgerIncomeThisMonth' => round($ledgerIn, 2),
            'ledgerOutgoingThisMonth' => round($ledgerOut, 2),
            'expensesThisMonth' => round($expenses, 2),
            'netThisMonth' => round($ledgerIn - $ledgerOut, 2),
            'outstandingFees' => round((float)oxyfitDashVal($db, "SELECT COALESCE(SUM(dueAmount),0) FROM students WHERE {$sw} AND {$active} AND dueAmount > 0", $sp), 2),
        ],
        'attendanceToday' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM attendance WHERE {$sw} AND date = ?", array_merge($sp, [$today])),
        'attendanceThisMonth' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM attendance WHERE {$sw} AND date >= ?", array_merge($sp, [$month])),
        'branchPerformance' => $branches,
        'recentLeads' => oxyfitDashRows($db, "SELECT id, enquiryId, name, status, source, assignedName, branchId, createdAt FROM enquiries WHERE {$sw} ORDER BY createdAt DESC LIMIT 6", $sp),
        'recentActivity' => oxyfitDashRows($db, "SELECT createdAt, module, action, summary, actorName, actorUsername, status FROM audit_logs WHERE {$logWhere} ORDER BY createdAt DESC LIMIT 8", $logParams),
    ];
}

/** ROOT platform view: tenants, version, jobs, errors, security, backups, demo and integrations. */
function oxyfitDashPlatform(PDO $db): array {
    $day = gmdate('c', time() - 86400);
    $latest = oxyfitDashRows($db, "SELECT version, title, releasedAt FROM version_history ORDER BY releasedAt DESC LIMIT 1", []);
    $backup = oxyfitDashRows($db, "SELECT backupType, status, sizeBytes, createdAt, verifiedAt FROM deployment_backups ORDER BY createdAt DESC LIMIT 1", []);
    $demo = oxyfitDashRows($db, "SELECT institutionId, activeBatchId, lastImportedAt, lastRunStatus FROM demo_data_state WHERE activeBatchId IS NOT NULL AND activeBatchId <> ''", []);
    return [
        'tenants' => [
            'total' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM institutions", []),
            'active' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM institutions WHERE LOWER(COALESCE(status,'active')) = 'active'", []),
            'suspended' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM institutions WHERE LOWER(COALESCE(status,'')) IN ('suspended','inactive','disabled')", []),
        ],
        'usage' => [
            'users' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM users WHERE LOWER(COALESCE(role,'')) <> 'root'", []),
            'members' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM students", []),
            'branches' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM branches", []),
            'checkIns24h' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM attendance WHERE date >= ?", [date('Y-m-d', time() - 86400)]),
        ],
        'version' => [
            'running' => defined('APP_VERSION') ? (string)APP_VERSION : null,
            'latestRecorded' => $latest[0] ?? null,
        ],
        'jobs' => [
            'pending' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM job_queue WHERE status = 'pending'", []),
            'failed' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM job_queue WHERE status = 'failed'", []),
            'failed24h' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM job_queue WHERE status = 'failed' AND createdAt >= ?", [$day]),
            'oldestPending' => oxyfitDashVal($db, "SELECT MIN(createdAt) FROM job_queue WHERE status = 'pending'", [], null),
        ],
        'errors24h' => [
            'auditFailures' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM audit_logs WHERE status = 'failure' AND createdAt >= ?", [$day]),
            'emailFailures' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM email_logs WHERE LOWER(COALESCE(status,'')) IN ('failed','error') AND timestamp >= ?", [$day]),
            'whatsappFailures' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM whatsapp_logs WHERE LOWER(COALESCE(status,'')) IN ('failed','error') AND createdAt >= ?", [$day]),
            'workflowFailures' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM workflow_execution_logs WHERE LOWER(COALESCE(status,'')) IN ('failed','error') AND executedAt >= ?", [$day]),
        ],
        'security24h' => [
            'failedLogins' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM audit_logs WHERE action IN ('login_failed','mfa_failed') AND createdAt >= ?", [$day]),
            'permissionDenied' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM audit_logs WHERE action = 'permission_denied' AND createdAt >= ?", [$day]),
            'rootActions' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM audit_logs WHERE isPrivateRoot = 1 AND createdAt >= ?", [$day]),
        ],
        'backup' => $backup[0] ?? null,
        'demo' => ['tenantsWithDemoData' => count($demo), 'batches' => $demo],
        'integrations' => [
            'whatsappConfigured' => (int)oxyfitDashVal($db, "SELECT COUNT(DISTINCT institutionId) FROM whatsapp_configs WHERE LOWER(COALESCE(status,'')) = 'active' OR LOWER(COALESCE(connectionStatus,'')) = 'connected'", []),
            'smtpConfigured' => (int)oxyfitDashVal($db, "SELECT COUNT(DISTINCT institutionId) FROM smtp_profiles WHERE LOWER(COALESCE(status,'active')) = 'active'", []),
            'paymentGatewaysValidated' => (int)oxyfitDashVal($db, "SELECT COUNT(*) FROM config WHERE `key` LIKE 'paymentGatewayStatus:%' AND `value` LIKE '%\"validated\"%'", []),
        ],
    ];
}
