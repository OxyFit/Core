<?php
/**
 * Business analytics for the administrator dashboard. Every figure is computed from the
 * tenant's own records through buildScopeWhere(), so branch-scoped roles only see the
 * branches they are assigned to.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/crm_pipeline.php';

function oxyfitAnalyticsRange(string $key, string $from = '', string $to = ''): array {
    $today = new DateTimeImmutable('today');
    switch ($key) {
        case 'today': $start = $today; $end = $today; $label = 'Today'; break;
        case 'this_week': $start = $today->modify('monday this week'); $end = $today; $label = 'This week'; break;
        case 'last_month': $start = $today->modify('first day of last month'); $end = $today->modify('last day of last month'); $label = 'Last month'; break;
        case 'quarter':
            $q = intdiv((int)$today->format('n') - 1, 3);
            $start = $today->setDate((int)$today->format('Y'), $q * 3 + 1, 1);
            $end = $today; $label = 'This quarter'; break;
        case 'year': $start = $today->setDate((int)$today->format('Y'), 1, 1); $end = $today; $label = 'This year'; break;
        case 'last_12_months': $start = $today->modify('first day of this month')->modify('-11 months'); $end = $today; $label = 'Last 12 months'; break;
        case 'custom':
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) throw new InvalidArgumentException('Custom range needs from and to dates (YYYY-MM-DD).');
            $start = new DateTimeImmutable($from); $end = new DateTimeImmutable($to);
            if ($end < $start) throw new InvalidArgumentException('The end date must be on or after the start date.');
            if ($start->diff($end)->days > 1100) throw new InvalidArgumentException('Custom range cannot exceed three years.');
            $label = $start->format('d M Y') . ' – ' . $end->format('d M Y'); break;
        case 'this_month':
        default: $key = 'this_month'; $start = $today->modify('first day of this month'); $end = $today; $label = 'This month';
    }
    $days = $start->diff($end)->days + 1;
    $prevEnd = $start->modify('-1 day');
    $prevStart = $prevEnd->modify('-' . ($days - 1) . ' days');
    return [
        'key' => $key, 'label' => $label,
        'from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d'),
        'prevFrom' => $prevStart->format('Y-m-d'), 'prevTo' => $prevEnd->format('Y-m-d'),
        'days' => $days, 'granularity' => $days > 62 ? 'month' : 'day',
    ];
}

function oxyfitAnalyticsBuckets(array $range): array {
    $out = [];
    $cur = new DateTimeImmutable($range['from']);
    $end = new DateTimeImmutable($range['to']);
    if ($range['granularity'] === 'month') {
        $cur = $cur->modify('first day of this month');
        while ($cur <= $end) { $out[] = $cur->format('Y-m'); $cur = $cur->modify('+1 month'); }
    } else {
        while ($cur <= $end) { $out[] = $cur->format('Y-m-d'); $cur = $cur->modify('+1 day'); }
    }
    return $out;
}

/** Sum/count a date column grouped into buckets. $valueSql is an aggregate expression. */
function oxyfitAnalyticsSeries(PDO $db, array $user, string $branch, string $table, string $dateCol, string $valueSql, array $range, string $extraWhere = '', array $extraParams = []): array {
    $len = $range['granularity'] === 'month' ? 7 : 10;
    $params = [];
    $scope = buildScopeWhere($user, 't', $params, $branch, 'branchId', 'institutionId');
    $sql = "SELECT substr(t.{$dateCol}, 1, {$len}) AS bucket, {$valueSql} AS v FROM {$table} t WHERE {$scope} AND substr(t.{$dateCol}, 1, 10) BETWEEN ? AND ?" . ($extraWhere !== '' ? " AND {$extraWhere}" : '') . " GROUP BY substr(t.{$dateCol}, 1, {$len})";
    $params[] = $range['from'];
    $params[] = $range['to'];
    foreach ($extraParams as $p) $params[] = $p;
    $map = [];
    try {
        $st = $db->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $map[(string)$r['bucket']] = (float)$r['v'];
    } catch (Throwable $e) {
        error_log('[Analytics series ' . $table . '] ' . $e->getMessage());
    }
    $series = [];
    foreach (oxyfitAnalyticsBuckets($range) as $b) $series[] = round($map[$b] ?? 0, 2);
    return $series;
}

function oxyfitAnalyticsScalar(PDO $db, array $user, string $branch, string $table, string $valueSql, string $where = '1=1', array $whereParams = []): float {
    $params = [];
    $scope = buildScopeWhere($user, 't', $params, $branch, 'branchId', 'institutionId');
    foreach ($whereParams as $p) $params[] = $p;
    try {
        $st = $db->prepare("SELECT {$valueSql} FROM {$table} t WHERE {$scope} AND {$where}");
        $st->execute($params);
        return (float)$st->fetchColumn();
    } catch (Throwable $e) {
        error_log('[Analytics scalar ' . $table . '] ' . $e->getMessage());
        return 0.0;
    }
}

function oxyfitAnalyticsGrouped(PDO $db, array $user, string $branch, string $table, string $groupSql, string $selectSql, string $where, array $whereParams, int $limit = 20, string $order = 'v DESC'): array {
    $params = [];
    $scope = buildScopeWhere($user, 't', $params, $branch, 'branchId', 'institutionId');
    foreach ($whereParams as $p) $params[] = $p;
    try {
        $st = $db->prepare("SELECT {$groupSql} AS k, {$selectSql} FROM {$table} t WHERE {$scope} AND {$where} GROUP BY {$groupSql} ORDER BY {$order} LIMIT {$limit}");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('[Analytics grouped ' . $table . '] ' . $e->getMessage());
        return [];
    }
}

/** SQL fragments for revenue that has actually been received and verified. */
function oxyfitAnalyticsPaidFinancialWhere(): string {
    return "LOWER(COALESCE(t.status, '')) IN ('paid', 'completed', 'success') AND LOWER(COALESCE(t.verificationStatus, 'verified')) NOT IN ('pending', 'rejected', 'pending_verification')";
}

function oxyfitAnalyticsFinancialAmountSql(): string {
    return "COALESCE(NULLIF(t.finalPaid, 0), t.amount - COALESCE(t.discount, 0), 0)";
}

function oxyfitAnalyticsBuild(PDO $db, array $user, array $range, string $branch = 'all'): array {
    $from = $range['from'];
    $to = $range['to'];
    $between = static fn(string $col) => "substr(t.{$col}, 1, 10) BETWEEN ? AND ?";
    $paid = oxyfitAnalyticsPaidFinancialWhere();
    $amt = oxyfitAnalyticsFinancialAmountSql();
    $expenseOk = "LOWER(COALESCE(t.approvalStatus, 'approved')) NOT IN ('pending', 'rejected')";
    $won = "LOWER(COALESCE(t.status, '')) IN ('converted', 'won')";

    $series = [
        'labels' => oxyfitAnalyticsBuckets($range),
        'revenue' => oxyfitAnalyticsSeries($db, $user, $branch, 'financials', 'date', "SUM({$amt})", $range, $paid),
        'invoiceCollections' => oxyfitAnalyticsSeries($db, $user, $branch, 'customer_invoice_payments', 'paidAt', 'SUM(t.amount)', $range, "LOWER(COALESCE(t.status, 'recorded')) <> 'voided'"),
        'ptCollections' => oxyfitAnalyticsSeries($db, $user, $branch, 'pt_payments', 'paidAt', 'SUM(t.amount)', $range, "LOWER(COALESCE(t.status, 'recorded')) NOT IN ('voided', 'refunded')"),
        'expenses' => oxyfitAnalyticsSeries($db, $user, $branch, 'expenses', 'date', 'SUM(t.amount)', $range, $expenseOk),
        'refunds' => oxyfitAnalyticsSeries($db, $user, $branch, 'payment_refunds', 'completedAt', 'SUM(t.amount)', $range, "t.status = 'succeeded'"),
        'newMembers' => oxyfitAnalyticsSeries($db, $user, $branch, 'students', 'joinDate', 'COUNT(*)', $range),
        'newLeads' => oxyfitAnalyticsSeries($db, $user, $branch, 'enquiries', 'createdAt', 'COUNT(*)', $range),
        'conversions' => oxyfitAnalyticsSeries($db, $user, $branch, 'enquiries', 'convertedAt', 'COUNT(*)', $range),
        'attendance' => oxyfitAnalyticsSeries($db, $user, $branch, 'attendance', 'date', 'COUNT(*)', $range, "LOWER(COALESCE(t.status, 'present')) IN ('present', 'late')"),
        'ptSessions' => oxyfitAnalyticsSeries($db, $user, $branch, 'pt_sessions', 'sessionDate', 'COUNT(*)', $range, "LOWER(COALESCE(t.confirmationStatus, t.status)) IN ('completed', 'confirmed', 'client_confirmed', 'manager_verified', 'auto_completed')"),
    ];
    $totalRevenueSeries = [];
    foreach ($series['labels'] as $i => $_) {
        $totalRevenueSeries[] = round($series['revenue'][$i] + $series['invoiceCollections'][$i] + $series['ptCollections'][$i] - $series['refunds'][$i], 2);
    }
    $series['totalRevenue'] = $totalRevenueSeries;

    $period = static function (string $f, string $t) use ($db, $user, $branch, $between, $paid, $amt, $expenseOk, $won): array {
        $revenue = oxyfitAnalyticsScalar($db, $user, $branch, 'financials', "COALESCE(SUM({$amt}), 0)", "{$paid} AND " . $between('date'), [$f, $t])
            + oxyfitAnalyticsScalar($db, $user, $branch, 'customer_invoice_payments', 'COALESCE(SUM(t.amount), 0)', "LOWER(COALESCE(t.status, 'recorded')) <> 'voided' AND " . $between('paidAt'), [$f, $t])
            + oxyfitAnalyticsScalar($db, $user, $branch, 'pt_payments', 'COALESCE(SUM(t.amount), 0)', "LOWER(COALESCE(t.status, 'recorded')) NOT IN ('voided', 'refunded') AND " . $between('paidAt'), [$f, $t]);
        $refunds = oxyfitAnalyticsScalar($db, $user, $branch, 'payment_refunds', 'COALESCE(SUM(t.amount), 0)', "t.status = 'succeeded' AND " . $between('completedAt'), [$f, $t]);
        $revenue -= $refunds;
        $expenses = oxyfitAnalyticsScalar($db, $user, $branch, 'expenses', 'COALESCE(SUM(t.amount), 0)', "{$expenseOk} AND " . $between('date'), [$f, $t]);
        $leads = oxyfitAnalyticsScalar($db, $user, $branch, 'enquiries', 'COUNT(*)', $between('createdAt'), [$f, $t]);
        return [
            'revenue' => round($revenue, 2),
            'refunds' => round($refunds, 2),
            'expenses' => round($expenses, 2),
            'profit' => round($revenue - $expenses, 2),
            'newMembers' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'students', 'COUNT(*)', $between('joinDate'), [$f, $t]),
            'newLeads' => (int)$leads,
            'convertedLeads' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'enquiries', 'COUNT(*)', "{$won} AND " . $between('convertedAt'), [$f, $t]),
            'attendance' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'attendance', 'COUNT(*)', "LOWER(COALESCE(t.status, 'present')) IN ('present', 'late') AND " . $between('date'), [$f, $t]),
        ];
    };
    $cur = $period($from, $to);
    $prev = $period($range['prevFrom'], $range['prevTo']);
    $cohortLeads = (int)oxyfitAnalyticsScalar($db, $user, $branch, 'enquiries', 'COUNT(*)', $between('createdAt'), [$from, $to]);
    $cohortWon = (int)oxyfitAnalyticsScalar($db, $user, $branch, 'enquiries', 'COUNT(*)', "{$won} AND " . $between('createdAt'), [$from, $to]);
    $todayStr = date('Y-m-d');
    $in30 = date('Y-m-d', strtotime('+30 days'));
    $kpis = $cur + [
        'conversionRate' => $cohortLeads > 0 ? round($cohortWon / $cohortLeads * 100, 1) : 0.0,
        'activeMembers' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'students', 'COUNT(*)', "LOWER(COALESCE(t.accountStatus, 'active')) = 'active'"),
        'renewalsDue30' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'students', 'COUNT(*)', "LOWER(COALESCE(t.accountStatus, 'active')) = 'active' AND t.membershipExpiresAt IS NOT NULL AND substr(t.membershipExpiresAt, 1, 10) BETWEEN ? AND ?", [$todayStr, $in30]),
        'membershipsExpired' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'students', 'COUNT(*)', "LOWER(COALESCE(t.accountStatus, 'active')) = 'active' AND t.membershipExpiresAt IS NOT NULL AND t.membershipExpiresAt <> '' AND substr(t.membershipExpiresAt, 1, 10) < ?", [$todayStr]),
        'memberDues' => round(oxyfitAnalyticsScalar($db, $user, $branch, 'students', 'COALESCE(SUM(t.dueAmount), 0)', 't.dueAmount > 0'), 2),
        'invoiceOutstanding' => round(oxyfitAnalyticsScalar($db, $user, $branch, 'customer_invoices', 'COALESCE(SUM(t.balance), 0)', "LOWER(COALESCE(t.status, '')) NOT IN ('cancelled', 'void', 'draft') AND t.balance > 0"), 2),
        'ptOutstanding' => round(oxyfitAnalyticsScalar($db, $user, $branch, 'pt_client_invoices', 'COALESCE(SUM(t.balance), 0)', "LOWER(COALESCE(t.status, '')) NOT IN ('cancelled', 'void', 'draft') AND t.balance > 0"), 2),
        'openLeads' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'enquiries', 'COUNT(*)', "LOWER(COALESCE(t.status, 'new')) NOT IN ('converted', 'won', 'lost', 'archived', 'unqualified')"),
        'uncontactedLeads' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'enquiries', 'COUNT(*)', "LOWER(COALESCE(t.status, 'new')) = 'new' AND (t.lastContactedAt IS NULL OR t.lastContactedAt = '')"),
        'overdueFollowups' => (int)oxyfitAnalyticsScalar($db, $user, $branch, 'crm_followups', 'COUNT(*)', "t.status = 'pending' AND t.dueAt < ?", [date('c')]),
        'pipelineValue' => round(oxyfitAnalyticsScalar($db, $user, $branch, 'enquiries', 'COALESCE(SUM(t.estimatedValue), 0)', "LOWER(COALESCE(t.status, 'new')) NOT IN ('converted', 'won', 'lost', 'archived', 'unqualified')"), 2),
        'ptSessionsCompleted' => (int)array_sum($series['ptSessions']),
    ];
    $kpis['outstanding'] = round($kpis['memberDues'] + $kpis['invoiceOutstanding'] + $kpis['ptOutstanding'], 2);

    // Branch performance (names resolved from the branches table).
    $branchNames = [];
    try {
        $bs = $db->prepare("SELECT id, code, name FROM branches WHERE institutionId = ?");
        $bs->execute([(string)($user['institutionId'] ?? 'inst_default')]);
        foreach ($bs->fetchAll(PDO::FETCH_ASSOC) ?: [] as $b) { $branchNames[$b['id']] = $b['name']; $branchNames[$b['code']] = $b['name']; }
    } catch (Throwable $e) {}
    $byBranch = [];
    $collect = static function (array $rows, string $metric) use (&$byBranch, $branchNames) {
        foreach ($rows as $r) {
            $name = $branchNames[(string)$r['k']] ?? ((string)$r['k'] ?: 'Unassigned');
            if (!isset($byBranch[$name])) $byBranch[$name] = ['branch' => $name, 'revenue' => 0, 'expenses' => 0, 'newMembers' => 0, 'leads' => 0, 'conversions' => 0, 'attendance' => 0];
            $byBranch[$name][$metric] += (float)$r['v'];
        }
    };
    $collect(oxyfitAnalyticsGrouped($db, $user, $branch, 'financials', 't.branchId', "SUM({$amt}) AS v", "{$paid} AND " . $between('date'), [$from, $to], 50), 'revenue');
    $collect(array_map(static fn($r) => ['k' => $r['k'], 'v' => -(float)$r['v']], oxyfitAnalyticsGrouped($db, $user, $branch, 'payment_refunds', 't.branchId', 'SUM(t.amount) AS v', "t.status = 'succeeded' AND " . $between('completedAt'), [$from, $to], 50)), 'revenue');
    $collect(oxyfitAnalyticsGrouped($db, $user, $branch, 'expenses', 't.branchId', 'SUM(t.amount) AS v', "{$expenseOk} AND " . $between('date'), [$from, $to], 50), 'expenses');
    $collect(oxyfitAnalyticsGrouped($db, $user, $branch, 'students', 't.branchId', 'COUNT(*) AS v', $between('joinDate'), [$from, $to], 50), 'newMembers');
    $collect(oxyfitAnalyticsGrouped($db, $user, $branch, 'enquiries', 't.branchId', 'COUNT(*) AS v', $between('createdAt'), [$from, $to], 50), 'leads');
    $collect(oxyfitAnalyticsGrouped($db, $user, $branch, 'enquiries', 't.branchId', 'COUNT(*) AS v', "{$won} AND " . $between('convertedAt'), [$from, $to], 50), 'conversions');
    $collect(oxyfitAnalyticsGrouped($db, $user, $branch, 'attendance', 't.branchId', 'COUNT(*) AS v', $between('date'), [$from, $to], 50), 'attendance');
    usort($byBranch, static fn($a, $b) => $b['revenue'] <=> $a['revenue'] ?: $b['leads'] <=> $a['leads']);

    $sources = array_map(static fn($r) => ['source' => (string)$r['k'] ?: 'unknown', 'leads' => (int)$r['v'], 'converted' => (int)$r['won']],
        oxyfitAnalyticsGrouped($db, $user, $branch, 'enquiries', "COALESCE(NULLIF(t.source, ''), 'unknown')", "COUNT(*) AS v, SUM(CASE WHEN {$won} THEN 1 ELSE 0 END) AS won", $between('createdAt'), [$from, $to], 12));

    $sales = array_map(static fn($r) => ['name' => (string)$r['k'] ?: 'Unassigned', 'leads' => (int)$r['v'], 'converted' => (int)$r['won'], 'value' => round((float)$r['val'], 2)],
        oxyfitAnalyticsGrouped($db, $user, $branch, 'enquiries', "COALESCE(NULLIF(t.currentOwnerName, ''), NULLIF(t.assignedName, ''), 'Unassigned')", "COUNT(*) AS v, SUM(CASE WHEN {$won} THEN 1 ELSE 0 END) AS won, SUM(CASE WHEN {$won} THEN COALESCE(t.estimatedValue, 0) ELSE 0 END) AS val", $between('createdAt'), [$from, $to], 12));

    $trainers = [];
    try {
        $params = [];
        $scope = buildScopeWhere($user, 't', $params, $branch, 'branchId', 'institutionId');
        $params[] = $from; $params[] = $to;
        $st = $db->prepare("SELECT t.trainerId, COALESCE(u.name, t.trainerId) AS name, COUNT(*) AS scheduled, SUM(CASE WHEN LOWER(COALESCE(t.confirmationStatus, t.status)) IN ('completed', 'confirmed', 'client_confirmed', 'manager_verified', 'auto_completed') THEN 1 ELSE 0 END) AS completed, SUM(CASE WHEN LOWER(COALESCE(t.confirmationStatus, t.status)) IN ('cancelled', 'no_show', 'missed') THEN 1 ELSE 0 END) AS missed FROM pt_sessions t LEFT JOIN users u ON u.id = t.trainerId WHERE {$scope} AND substr(t.sessionDate, 1, 10) BETWEEN ? AND ? GROUP BY t.trainerId, u.name ORDER BY completed DESC LIMIT 12");
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $trainers[] = ['name' => $r['name'], 'scheduled' => (int)$r['scheduled'], 'completed' => (int)$r['completed'], 'missed' => (int)$r['missed']];
    } catch (Throwable $e) {
        error_log('[Analytics trainers] ' . $e->getMessage());
    }

    $pipeline = [];
    if (function_exists('oxyfitCrmBoard')) {
        try {
            $board = oxyfitCrmBoard($db, $user, 'default', $branch);
            foreach ($board['columns'] as $c) $pipeline[] = ['stage' => $c['stage']['label'], 'color' => $c['stage']['color'], 'type' => $c['stage']['stageType'], 'count' => $c['count'], 'value' => round($c['value'], 2)];
        } catch (Throwable $e) {}
    }

    return [
        'range' => $range,
        'branch' => $branch,
        'kpis' => $kpis,
        'previous' => $prev,
        'series' => $series,
        'branchPerformance' => array_values($byBranch),
        'leadSources' => $sources,
        'salesPerformance' => $sales,
        'trainerPerformance' => $trainers,
        'pipeline' => $pipeline,
        'generatedAt' => gmdate('c'),
    ];
}

function oxyfitAnalyticsRecentLeads(PDO $db, array $user, array $f): array {
    $params = [];
    $where = [buildScopeWhere($user, 'e', $params, trim((string)($f['branch'] ?? 'all')) ?: 'all', 'branchId', 'institutionId')];
    $where[] = "COALESCE(e.status, '') <> 'archived'";
    if (!empty($f['q'])) {
        $q = '%' . trim((string)$f['q']) . '%';
        $where[] = '(e.name LIKE ? OR e.phone LIKE ? OR e.email LIKE ? OR e.enquiryId LIKE ? OR e.leadCode LIKE ?)';
        array_push($params, $q, $q, $q, $q, $q);
    }
    if (!empty($f['source'])) { $where[] = 'e.source = ?'; $params[] = (string)$f['source']; }
    if (!empty($f['stage'])) { $where[] = 'COALESCE(e.stage, e.status) = ?'; $params[] = (string)$f['stage']; }
    $sortable = ['createdAt' => 'e.createdAt', 'name' => 'e.name', 'nextFollowUpAt' => 'e.nextFollowUpAt', 'lastActivityAt' => 'e.lastActivityAt', 'leadCode' => 'e.leadCode'];
    $sort = $sortable[(string)($f['sort'] ?? 'createdAt')] ?? 'e.createdAt';
    $dir = strtolower((string)($f['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
    $page = max(1, (int)($f['page'] ?? 1));
    $limit = max(5, min(50, (int)($f['limit'] ?? 10)));
    $whereSql = implode(' AND ', $where);
    $cnt = $db->prepare("SELECT COUNT(*) FROM enquiries e WHERE {$whereSql}");
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();
    $st = $db->prepare("SELECT e.id, COALESCE(e.leadCode, e.enquiryId) AS leadCode, e.name, e.phone, e.email, e.source, e.branchId, COALESCE(NULLIF(e.stage, ''), e.status) AS stage, e.status, e.priority, o.originalOwnerName, COALESCE(NULLIF(e.currentOwnerName, ''), e.assignedName) AS currentAssignee, COALESCE(e.lastActivityAt, e.lastContactedAt) AS lastInteraction, e.nextFollowUpAt, e.createdAt FROM enquiries e LEFT JOIN crm_lead_ownership o ON o.enquiryId = e.id AND o.isActive = 1 AND o.institutionId = e.institutionId WHERE {$whereSql} ORDER BY {$sort} {$dir}, e.id ASC LIMIT {$limit} OFFSET " . (($page - 1) * $limit));
    $st->execute($params);
    return ['leads' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total, 'page' => $page, 'limit' => $limit];
}
