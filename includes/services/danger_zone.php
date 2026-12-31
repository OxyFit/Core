<?php
/**
 * ROOT Danger Zone: scoped business-data wipe.
 *
 * Only DELETEs rows from an explicit allow-list of business tables. Never drops tables, never touches
 * users, branches, institutions, configuration, sessions, RBAC, schema/deployment metadata, audit logs
 * or issued legal documents (tax invoices, credit notes, PT invoices and their payment records).
 *
 * Legal hold: rows that are statutory records (payments received, books of account, purchase bills,
 * payroll, coupon redemptions on documents, invoiced or settled PT sessions, messaging consent
 * evidence) are excluded by each table's `delete` condition and are never removed by any scope.
 */

/** PT sessions that are not on a client invoice or a trainer settlement. */
const OXYFIT_DANGER_PT_SESSION_DELETABLE = "clientInvoiceId IS NULL AND id NOT IN (SELECT sessionId FROM pt_settlement_items WHERE sessionId IS NOT NULL)";

function oxyfitDangerScopes(): array {
    $ptDeletable = OXYFIT_DANGER_PT_SESSION_DELETABLE;
    $ptSessionChild = "sessionId IS NULL OR sessionId IN (SELECT id FROM pt_sessions WHERE {$ptDeletable})";
    $ptAssignmentDeletable = "id NOT IN (SELECT assignmentId FROM pt_sessions WHERE assignmentId IS NOT NULL AND NOT ({$ptDeletable}))";
    return [
        'crm' => [
            'label' => 'CRM: enquiries, follow-ups, ownership, handovers and referrals (conversion and commission records are kept)',
            'tables' => ['crm_attachments', 'crm_followups', 'crm_handovers', 'crm_lead_ownership', 'crm_automation_runs', 'enquiry_activities', 'referrals', 'enquiries'],
        ],
        'members' => [
            'label' => 'Members: profiles, attendance, admissions, exams, BMI and PT (invoiced or settled PT sessions are kept)',
            'tables' => ['attendance', 'batch_members', 'belt_exams', 'pending_admissions', 'partial_payment_requests',
                'member_bmi_goals', 'member_bmi_preferences', 'member_bmi_records',
                ['table' => 'pt_session_events', 'delete' => $ptSessionChild],
                ['table' => 'pt_session_disputes', 'delete' => $ptSessionChild],
                ['table' => 'pt_sessions', 'delete' => $ptDeletable],
                ['table' => 'pt_assignment_history', 'delete' => "assignmentId IS NULL OR assignmentId IN (SELECT id FROM pt_assignments WHERE {$ptAssignmentDeletable})"],
                ['table' => 'pt_assignments', 'delete' => $ptAssignmentDeletable],
                'pt_diet_plans', 'pt_workout_plans', 'pt_member_profiles', 'students'],
        ],
        'finance' => [
            'label' => 'Finance: unpaid dues, unused coupons and unused vendors (payments received, ledger, expenses, salaries and redemptions are kept)',
            'tables' => [
                ['table' => 'financials', 'delete' => "COALESCE(finalPaid, 0) <= 0 AND UPPER(COALESCE(status, '')) NOT IN ('PAID', 'PARTIAL', 'PARTIALLY PAID', 'PARTIALLY_PAID', 'REFUNDED', 'PARTIALLY_REFUNDED')"],
                ['table' => 'coupons', 'delete' => "id NOT IN (SELECT couponId FROM coupon_redemptions WHERE couponId IS NOT NULL)"],
                ['table' => 'coupon_batches', 'delete' => "id NOT IN (SELECT batchId FROM coupons WHERE batchId IS NOT NULL AND id IN (SELECT couponId FROM coupon_redemptions WHERE couponId IS NOT NULL))"],
                ['table' => 'vendors', 'delete' => "id NOT IN (SELECT vendorId FROM expenses WHERE vendorId IS NOT NULL)"],
            ],
        ],
        'operations' => [
            'label' => 'Operations: schedules, batches, assets, support tickets and form responses',
            'tables' => ['training_schedules', 'training_batches', 'equipment_assets', 'facilities', 'staff_attendance',
                'support_ticket_attachments', 'support_ticket_comments', 'support_ticket_events', 'support_tickets',
                'dynamic_form_submission_events', 'dynamic_form_submissions', 'custom_applications'],
        ],
        'logs' => [
            'label' => 'Delivery logs and finished background jobs (security audit logs and pending jobs are kept)',
            'tables' => ['activity_logs', 'email_logs', 'whatsapp_logs', 'workflow_execution_logs', 'notifications',
                ['table' => 'job_queue', 'delete' => "status <> 'pending'"]],
        ],
    ];
}

/** Scopes handled outside the table plan. */
function oxyfitDangerSpecialScopes(): array {
    return ['demo' => 'Demo data only (rows marked as demo; genuine records are not touched)'];
}

/** Records that are never wiped, listed so the UI can show what is retained. */
function oxyfitDangerRetainedSummary(): array {
    return [
        'Users, roles, permissions and sessions',
        'Organisations, branches and all configuration (branding, gateways, email, security policy)',
        'Database structure, tenant mapping, migrations, deployment history and backups',
        'Audit logs, audit export history and messaging consent records',
        'Issued customer invoices, credit notes, refunds, PT invoices and their payment records',
        'Fee payments received, the ledger, expenses, salaries, payroll periods and payslips',
        'Coupon redemptions, sales conversions and commission records, retail sales and stock movements',
        'PT sessions on a client invoice or trainer settlement',
    ];
}

function oxyfitDangerPhrase(string $scope): string {
    return $scope === 'all' ? 'DESTROY ALL DATA' : 'WIPE ' . strtoupper($scope) . ' DATA';
}

/** Normalised table specs ([table, delete]) for a scope. */
function oxyfitDangerResolveSpecs(string $scope): array {
    $scopes = oxyfitDangerScopes();
    if ($scope === 'all') {
        $keys = array_keys($scopes);
    } elseif (isset($scopes[$scope])) {
        $keys = [$scope];
    } else {
        throw new InvalidArgumentException('Unknown wipe scope.');
    }
    $specs = [];
    foreach ($keys as $k) {
        foreach ($scopes[$k]['tables'] as $t) {
            $spec = is_array($t) ? $t : ['table' => $t];
            $specs[$spec['table']] = ['table' => $spec['table'], 'delete' => $spec['delete'] ?? null];
        }
    }
    return array_values($specs);
}

function oxyfitDangerResolveTables(string $scope): array {
    return array_column(oxyfitDangerResolveSpecs($scope), 'table');
}

function oxyfitDangerTableColumns(PDO $db, string $table): ?array {
    if (!preg_match('/^[a-z_0-9]+$/', $table)) return null;
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $rows = $db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) return null;
            return array_map(static fn($r) => (string)$r['name'], $rows);
        }
        $rows = $db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
        return $rows ? array_map(static fn($r) => (string)$r['Field'], $rows) : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Builds the per-table plan. A tenant-scoped wipe skips tables without an institutionId column
 * rather than deleting other tenants' rows.
 */
function oxyfitDangerPlan(PDO $db, string $scope, string $institutionId): array {
    $plan = [];
    foreach (oxyfitDangerResolveSpecs($scope) as $spec) {
        $table = $spec['table'];
        $cols = oxyfitDangerTableColumns($db, $table);
        if ($cols === null) {
            $plan[] = ['table' => $table, 'exists' => false, 'rows' => 0, 'kept' => 0, 'where' => null, 'skipped' => 'Table not present in this installation.'];
            continue;
        }
        $conds = [];
        $params = [];
        if ($institutionId !== 'all') {
            if (!in_array('institutionId', $cols, true)) {
                $plan[] = ['table' => $table, 'exists' => true, 'rows' => 0, 'kept' => 0, 'where' => null, 'skipped' => 'No organisation column; only wiped in an all-organisations reset.'];
                continue;
            }
            $conds[] = 'institutionId = ?';
            $params[] = $institutionId;
        }
        $scopeWhere = $conds ? ' WHERE ' . implode(' AND ', $conds) : '';
        if ($spec['delete'] !== null) $conds[] = '(' . $spec['delete'] . ')';
        $where = $conds ? ' WHERE ' . implode(' AND ', $conds) : '';
        $st = $db->prepare("SELECT COUNT(*) FROM {$table}{$where}");
        $st->execute($params);
        $rows = (int)$st->fetchColumn();
        $kept = 0;
        if ($spec['delete'] !== null) {
            $all = $db->prepare("SELECT COUNT(*) FROM {$table}{$scopeWhere}");
            $all->execute($params);
            $kept = max(0, (int)$all->fetchColumn() - $rows);
        }
        $plan[] = ['table' => $table, 'exists' => true, 'rows' => $rows, 'kept' => $kept, 'where' => $where, 'params' => $params, 'skipped' => null];
    }
    return $plan;
}

function oxyfitDangerPreview(PDO $db, string $scope, string $institutionId): array {
    if ($scope === 'demo') {
        require_once __DIR__ . '/../demo_data.php';
        $tables = [];
        foreach (oxyfitDemoMarkedTables() as $table) {
            $cols = oxyfitDangerTableColumns($db, $table);
            if ($cols === null || !in_array('isDemo', $cols, true)) continue;
            $where = 'isDemo = 1' . ($institutionId !== 'all' && in_array('institutionId', $cols, true) ? ' AND institutionId = ?' : '');
            $st = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where}");
            $st->execute($institutionId !== 'all' && in_array('institutionId', $cols, true) ? [$institutionId] : []);
            $tables[] = ['table' => $table, 'rows' => (int)$st->fetchColumn(), 'kept' => 0, 'skipped' => null];
        }
        return ['scope' => 'demo', 'scopeLabel' => oxyfitDangerSpecialScopes()['demo'], 'institutionId' => $institutionId,
            'confirmPhrase' => oxyfitDangerPhrase('demo'), 'tables' => $tables, 'totalRows' => array_sum(array_column($tables, 'rows')),
            'totalKept' => 0, 'retained' => ['Every record that is not marked as demo data']];
    }
    $plan = oxyfitDangerPlan($db, $scope, $institutionId);
    return [
        'scope' => $scope,
        'scopeLabel' => $scope === 'all' ? 'All business data' : oxyfitDangerScopes()[$scope]['label'],
        'institutionId' => $institutionId,
        'confirmPhrase' => oxyfitDangerPhrase($scope),
        'tables' => array_map(static fn($p) => ['table' => $p['table'], 'rows' => $p['rows'], 'kept' => $p['kept'], 'skipped' => $p['skipped']], $plan),
        'totalRows' => array_sum(array_column($plan, 'rows')),
        'totalKept' => array_sum(array_column($plan, 'kept')),
        'retained' => oxyfitDangerRetainedSummary(),
    ];
}

/** Deletes rows per the plan inside one transaction; returns per-table deleted counts. */
function oxyfitDangerExecute(PDO $db, string $scope, string $institutionId): array {
    $plan = oxyfitDangerPlan($db, $scope, $institutionId);
    $deleted = [];
    dbRunInTransactionOn($db, function (PDO $tx) use ($plan, &$deleted) {
        foreach ($plan as $p) {
            if (!$p['exists'] || $p['skipped'] !== null) continue;
            $st = $tx->prepare("DELETE FROM {$p['table']}{$p['where']}");
            $st->execute($p['params']);
            $deleted[$p['table']] = $st->rowCount();
        }
    });
    return $deleted;
}
