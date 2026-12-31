<?php
/**
 * ROOT Danger Zone: scoped business-data wipe.
 *
 * Only DELETEs rows from an explicit allow-list of business tables. Never drops tables, never touches
 * users, branches, institutions, configuration, sessions, RBAC, schema/deployment metadata, audit logs
 * or issued legal documents (tax invoices, credit notes, PT invoices and their payment records).
 */

function oxyfitDangerScopes(): array {
    return [
        'crm' => [
            'label' => 'CRM: enquiries, follow-ups, ownership, handovers and referrals',
            'tables' => ['crm_attachments', 'crm_followups', 'crm_handovers', 'crm_lead_ownership', 'crm_automation_runs', 'enquiry_activities', 'referrals', 'enquiries'],
        ],
        'members' => [
            'label' => 'Members: profiles, attendance, admissions, exams, BMI and PT sessions',
            'tables' => ['attendance', 'batch_members', 'belt_exams', 'pending_admissions', 'partial_payment_requests',
                'member_bmi_goals', 'member_bmi_preferences', 'member_bmi_records',
                'pt_session_events', 'pt_session_disputes', 'pt_sessions', 'pt_assignment_history', 'pt_assignments',
                'pt_diet_plans', 'pt_workout_plans', 'pt_member_profiles', 'students'],
        ],
        'finance' => [
            'label' => 'Finance: fee payments, ledger, expenses, vendors, salaries and coupons (issued invoices are kept)',
            'tables' => ['financial_ledger', 'financials', 'expenses', 'vendors', 'staff_salaries', 'coupon_redemptions', 'coupons', 'coupon_batches'],
        ],
        'operations' => [
            'label' => 'Operations: schedules, batches, assets, support tickets and form responses',
            'tables' => ['training_schedules', 'training_batches', 'equipment_assets', 'facilities', 'staff_attendance',
                'support_ticket_attachments', 'support_ticket_comments', 'support_ticket_events', 'support_tickets',
                'dynamic_form_submission_events', 'dynamic_form_submissions', 'custom_applications'],
        ],
        'logs' => [
            'label' => 'Delivery logs and notifications (security audit logs are kept)',
            'tables' => ['activity_logs', 'email_logs', 'whatsapp_logs', 'workflow_execution_logs', 'notifications', 'job_queue'],
        ],
    ];
}

/** Tables that are never wiped, listed so the UI can show what is retained. */
function oxyfitDangerRetainedSummary(): array {
    return [
        'Users, roles, permissions and sessions',
        'Organisations, branches and all configuration (branding, gateways, email, security policy)',
        'Audit logs and audit export history',
        'Issued customer invoices, credit notes, PT invoices and their payment records',
        'Payroll periods and payslips',
        'Database structure, migrations, deployment history and backups',
    ];
}

function oxyfitDangerPhrase(string $scope): string {
    return $scope === 'all' ? 'DESTROY ALL DATA' : 'WIPE ' . strtoupper($scope) . ' DATA';
}

function oxyfitDangerResolveTables(string $scope): array {
    $scopes = oxyfitDangerScopes();
    if ($scope === 'all') {
        $tables = [];
        foreach ($scopes as $s) $tables = array_merge($tables, $s['tables']);
        return array_values(array_unique($tables));
    }
    if (!isset($scopes[$scope])) throw new InvalidArgumentException('Unknown wipe scope.');
    return $scopes[$scope]['tables'];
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
    foreach (oxyfitDangerResolveTables($scope) as $table) {
        $cols = oxyfitDangerTableColumns($db, $table);
        if ($cols === null) {
            $plan[] = ['table' => $table, 'exists' => false, 'rows' => 0, 'where' => null, 'skipped' => 'Table not present in this installation.'];
            continue;
        }
        $where = '';
        $params = [];
        if ($institutionId !== 'all') {
            if (!in_array('institutionId', $cols, true)) {
                $plan[] = ['table' => $table, 'exists' => true, 'rows' => 0, 'where' => null, 'skipped' => 'No organisation column; only wiped in an all-organisations reset.'];
                continue;
            }
            $where = ' WHERE institutionId = ?';
            $params[] = $institutionId;
        }
        $st = $db->prepare("SELECT COUNT(*) FROM {$table}{$where}");
        $st->execute($params);
        $plan[] = ['table' => $table, 'exists' => true, 'rows' => (int)$st->fetchColumn(), 'where' => $where, 'params' => $params, 'skipped' => null];
    }
    return $plan;
}

function oxyfitDangerPreview(PDO $db, string $scope, string $institutionId): array {
    $plan = oxyfitDangerPlan($db, $scope, $institutionId);
    return [
        'scope' => $scope,
        'scopeLabel' => $scope === 'all' ? 'All business data' : oxyfitDangerScopes()[$scope]['label'],
        'institutionId' => $institutionId,
        'confirmPhrase' => oxyfitDangerPhrase($scope),
        'tables' => array_map(static fn($p) => ['table' => $p['table'], 'rows' => $p['rows'], 'skipped' => $p['skipped']], $plan),
        'totalRows' => array_sum(array_column($plan, 'rows')),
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
