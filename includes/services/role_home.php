<?php
// OxyFit - role-aware home dashboard for every signed-in role except ROOT.
// Widgets are chosen by job role and then filtered by permission, feature availability and branch scope;
// every figure is an aggregate query over live records (nothing is estimated or sampled).

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/feature_registry.php';
require_once __DIR__ . '/global_search.php';

/** Job profile used to pick widgets; custom roles created from a template keep that template's profile. */
function oxyfitHomeProfile(PDO $db, array $user): array {
    $role = normalizeRoleKey($user['role'] ?? '');
    $inst = (string)($user['institutionId'] ?? 'inst_default');
    $profiles = [
        'admin' => ['Administrator', 'Organisation-wide view of members, revenue, sales, operations and approvals.'],
        'global_manager' => ['Global Manager', 'Cross-branch performance, sales, revenue and operational exceptions for the branches you oversee.'],
        'branch_manager' => ['Branch Manager', "Today's operations, renewals, sales and collections for your branch."],
        'front_desk' => ['Front Desk', "Today's check-ins, registrations, renewals and quick desk actions."],
        'staff' => ['Staff', 'Your schedule, assigned members and tasks.'],
        'member' => ['Member', 'Your membership, bookings, payments and progress.'],
        'sales_manager' => ['Sales Manager', 'Team pipeline, conversions, follow-up compliance and targets.'],
        'sales_executive' => ['Sales Executive', 'Your leads, follow-ups, appointments and conversions.'],
        'trainer' => ['Trainer', 'Your sessions, assigned members, confirmations and follow-ups.'],
        'fitness_coach' => ['Fitness Coach', 'Your clients, progress, sessions and follow-up tasks.'],
        'accounts_finance' => ['Accounts & Finance', 'Collections, outstanding invoices, expenses, refunds and tax.'],
    ];
    $key = $role;
    $label = null;
    if (isCustomRoleKey($role)) {
        $tpl = preg_replace('/^custom_/', '', $role);
        $key = isset($profiles[$tpl]) ? $tpl : 'custom';
        $def = getCustomRoleDefinition($db, $role, $inst, false);
        $label = (string)($def['label'] ?? '');
    }
    if (!isset($profiles[$key]) && $key !== 'custom') $key = 'staff';
    if ($key === 'custom') {
        return ['key' => 'custom', 'label' => $label ?: 'Custom role', 'description' => 'Widgets and shortcuts based on the permissions assigned to your role.'];
    }
    return ['key' => $key, 'label' => $label ?: $profiles[$key][0], 'description' => $profiles[$key][1]];
}

final class OxyfitHomeContext {
    public PDO $db;
    public array $user;
    public OxyfitSearchContext $s;
    public string $branch;
    public string $today;
    public string $month;
    public bool $assigned;
    public bool $trainerScope;
    public array $terms;

    public function __construct(PDO $db, array $user, string $branch) {
        $this->db = $db;
        $this->user = $user;
        $this->s = new OxyfitSearchContext($db, $user, '', 5, 0);
        $this->branch = $branch;
        $this->today = date('Y-m-d');
        $this->month = date('Y-m-01');
        $this->assigned = $this->s->visibility === 'assigned';
        $this->trainerScope = $this->s->scopeRole === 'staff' || ($this->assigned && $this->s->scopeRole !== 'front_desk');
        $this->terms = $this->s->terms;
    }

    public function scope(string $alias, array &$p, string $branchCol = 'branchId'): string {
        return buildScopeWhere($this->user, $alias, $p, $this->branch, $branchCol);
    }

    public function val(string $sql, array $p, $default = 0) {
        try {
            $st = $this->db->prepare($sql);
            $st->execute($p);
            $v = $st->fetchColumn();
            return $v === false || $v === null ? $default : $v;
        } catch (Throwable $e) {
            error_log('[Role home] ' . $e->getMessage());
            return $default;
        }
    }

    public function rows(string $sql, array $p): array {
        try {
            $st = $this->db->prepare($sql);
            $st->execute($p);
            return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('[Role home] ' . $e->getMessage());
            return [];
        }
    }

    public function can(string $module, string $action = 'view'): bool {
        return hasPermission($this->user, $module, $action);
    }

    public function tenantFull(): bool {
        return isTenantAdmin($this->user);
    }

    public function members(): bool { return oxyfitSearchTypeMeta($this->s, 'members')[0]; }
    public function crm(): bool { return oxyfitSearchTypeMeta($this->s, 'leads')[0]; }
    public function pt(): bool { return oxyfitSearchTypeMeta($this->s, 'pt')[0]; }
    public function finance(): bool { return oxyfitSearchTypeMeta($this->s, 'payments')[0]; }
    public function income(): bool { return $this->finance() && oxyfitCanViewTotalIncome($this->user); }
    public function attendance(): bool { return $this->s->feature('attendance.checkin') && ($this->tenantFull() || $this->can('attendance')); }

    /** Own-record clause for CRM roles that work assigned leads. */
    public function leadOwner(array &$p): string {
        return $this->s->leadOwnerClause($p, ['ownerUserId', 'assignedTo', 'currentOwnerId', 'temporaryAssigneeId']);
    }

    public function trainerClause(array &$p, string $col = 'trainerId'): string {
        if (!$this->trainerScope) return '';
        $p[] = (string)($this->user['id'] ?? '');
        return " AND {$col} = ?";
    }

    public function memberOwner(array &$p): string {
        if (!$this->assigned) return '';
        $u = (string)($this->user['id'] ?? '');
        $inst = (string)($this->user['institutionId'] ?? 'inst_default');
        array_push($p, $u, $u, $inst, $u, $inst, $u);
        return ' AND (coachUserId = ? OR salespersonId = ? OR studentId IN (SELECT memberId FROM pt_assignments WHERE institutionId = ? AND trainerId = ?) OR id IN (SELECT memberId FROM pt_assignments WHERE institutionId = ? AND trainerId = ?))';
    }
}

const OXYFIT_LEAD_CLOSED = "('won','converted','lost','archived','unqualified')";

/**
 * KPI catalogue. Each entry: availability check and value builder. Links point at screens that exist;
 * the browser re-checks navigation permission before following them.
 */
function oxyfitHomeKpis(OxyfitHomeContext $h): array {
    $m = (string)($h->terms['member_plural'] ?? 'Members');
    $m1 = (string)($h->terms['member'] ?? 'Member');
    $k = [];
    $k['members_active'] = [fn() => $h->members(), function () use ($h, $m) {
        $p = []; $w = $h->scope('', $p) . $h->memberOwner($p);
        return ['label' => ($h->assigned ? 'My ' : 'Active ') . strtolower($m), 'icon' => 'groups', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM students WHERE {$w} AND COALESCE(accountStatus, 'active') <> 'inactive'", $p),
            'hint' => $h->assigned ? "{$m} you coach, train or signed up." : "{$m} with an active account in your branches.", 'link' => ['kind' => 'tab', 'tab' => 'directory']];
    }];
    $k['members_new'] = [fn() => $h->members(), function () use ($h, $m) {
        $p = []; $w = $h->scope('', $p) . $h->memberOwner($p); $p[] = $h->month;
        return ['label' => 'New registrations', 'icon' => 'person_add', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM students WHERE {$w} AND joinDate >= ?", $p),
            'hint' => "{$m} who joined since " . date('j M', strtotime($h->month)) . '.', 'link' => ['kind' => 'tab', 'tab' => 'directory']];
    }];
    $k['memberships_expiring'] = [fn() => $h->members(), function () use ($h) {
        $p = []; $w = $h->scope('', $p) . $h->memberOwner($p); array_push($p, $h->today, date('Y-m-d', strtotime('+14 days')) . 'T23:59:59');
        return ['label' => 'Expiring in 14 days', 'icon' => 'event_busy', 'format' => 'number', 'tone' => 'warning',
            'value' => (int)$h->val("SELECT COUNT(*) FROM students WHERE {$w} AND membershipExpiresAt IS NOT NULL AND membershipExpiresAt >= ? AND membershipExpiresAt <= ? AND COALESCE(accountStatus, 'active') <> 'inactive'", $p),
            'hint' => 'Memberships that need a renewal conversation.', 'link' => $h->s->feature('members.memberships') ? ['kind' => 'ent', 'section' => 'memberships'] : ['kind' => 'tab', 'tab' => 'directory']];
    }];
    $k['attendance_today'] = [fn() => $h->attendance(), function () use ($h) {
        $p = []; $w = $h->scope('', $p); $p[] = $h->today;
        return ['label' => "Today's check-ins", 'icon' => 'how_to_reg', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM attendance WHERE {$w} AND date = ? AND LOWER(COALESCE(status, 'present')) IN ('present', 'late')", $p),
            'hint' => 'Members marked present today.', 'link' => ['kind' => 'tab', 'tab' => 'attendance']];
    }];
    $k['classes_today'] = [fn() => $h->s->feature('schedules.timetable') && ($h->tenantFull() || $h->can('schedules')), function () use ($h) {
        $p = [(string)($h->user['institutionId'] ?? 'inst_default'), date('l')];
        return ['label' => 'Classes today', 'icon' => 'calendar_month', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM training_schedules WHERE institutionId = ? AND dayOfWeek = ? AND COALESCE(isActive, 1) = 1", $p),
            'hint' => 'Active timetable slots for ' . date('l') . '.', 'link' => ['kind' => 'tab', 'tab' => 'schedule']];
    }];
    $k['pt_today'] = [fn() => $h->pt(), function () use ($h) {
        $p = []; $w = $h->scope('', $p) . $h->trainerClause($p); $p[] = $h->today;
        return ['label' => $h->trainerScope ? 'My sessions today' : 'PT sessions today', 'icon' => 'fitness_center', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM pt_sessions WHERE {$w} AND sessionDate = ? AND LOWER(COALESCE(status, '')) NOT IN ('cancelled', 'canceled')", $p),
            'hint' => 'Scheduled personal training sessions today.', 'link' => ['kind' => 'tab', 'tab' => 'pt']];
    }];
    $k['pt_pending'] = [fn() => $h->pt(), function () use ($h) {
        $p = []; $w = $h->scope('', $p) . $h->trainerClause($p);
        return ['label' => 'Awaiting confirmation', 'icon' => 'pending_actions', 'format' => 'number', 'tone' => 'warning',
            'value' => (int)$h->val("SELECT COUNT(*) FROM pt_sessions WHERE {$w} AND LOWER(COALESCE(confirmationStatus, '')) IN ('pending', 'awaiting_client', 'awaiting_trainer', 'disputed')", $p),
            'hint' => 'Sessions whose completion is not yet confirmed.', 'link' => ['kind' => 'ent', 'section' => 'pt-sessions']];
    }];
    $k['pt_clients'] = [fn() => $h->pt(), function () use ($h, $m) {
        $p = []; $w = $h->scope('', $p) . $h->trainerClause($p);
        return ['label' => $h->trainerScope ? 'My PT clients' : 'Active PT clients', 'icon' => 'sports', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(DISTINCT memberId) FROM pt_assignments WHERE {$w} AND LOWER(COALESCE(status, 'active')) = 'active'", $p),
            'hint' => "{$m} with an active personal training assignment.", 'link' => ['kind' => 'tab', 'tab' => 'pt']];
    }];
    $k['leads_open'] = [fn() => $h->crm(), function () use ($h) {
        $p = []; $w = $h->scope('', $p) . $h->leadOwner($p);
        return ['label' => ($h->assigned ? 'My open leads' : 'Open leads'), 'icon' => 'trending_up', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM enquiries WHERE {$w} AND COALESCE(status, '') NOT IN " . OXYFIT_LEAD_CLOSED, $p),
            'hint' => 'Leads still in the pipeline.', 'link' => ['kind' => 'tab', 'tab' => 'enquiries']];
    }];
    $k['leads_new'] = [fn() => $h->crm(), function () use ($h) {
        $p = []; $w = $h->scope('', $p) . $h->leadOwner($p); $p[] = $h->month;
        return ['label' => 'New enquiries', 'icon' => 'contact_phone', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM enquiries WHERE {$w} AND createdAt >= ?", $p),
            'hint' => 'Enquiries received since ' . date('j M', strtotime($h->month)) . '.', 'link' => ['kind' => 'tab', 'tab' => 'enquiries']];
    }];
    $k['followups_today'] = [fn() => $h->crm(), function () use ($h) {
        $p = []; $w = $h->scope('', $p) . $h->leadOwner($p); array_push($p, $h->today, $h->today . 'T23:59:59');
        return ['label' => "Today's follow-ups", 'icon' => 'event_note', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM enquiries WHERE {$w} AND nextFollowUpAt >= ? AND nextFollowUpAt <= ? AND COALESCE(status, '') NOT IN " . OXYFIT_LEAD_CLOSED, $p),
            'hint' => 'Follow-ups due today.', 'link' => ['kind' => 'ent', 'section' => 'crm-followups']];
    }];
    $k['followups_overdue'] = [fn() => $h->crm(), function () use ($h) {
        $p = []; $w = $h->scope('', $p) . $h->leadOwner($p); $p[] = $h->today;
        return ['label' => 'Overdue follow-ups', 'icon' => 'alarm', 'format' => 'number', 'tone' => 'danger',
            'value' => (int)$h->val("SELECT COUNT(*) FROM enquiries WHERE {$w} AND nextFollowUpAt IS NOT NULL AND nextFollowUpAt <> '' AND nextFollowUpAt < ? AND COALESCE(status, '') NOT IN " . OXYFIT_LEAD_CLOSED, $p),
            'hint' => 'Follow-ups whose due date has passed.', 'link' => ['kind' => 'ent', 'section' => 'crm-followups']];
    }];
    $k['conversion'] = [fn() => $h->crm(), function () use ($h) {
        $p = []; $w = $h->scope('', $p) . $h->leadOwner($p); $p[] = $h->month;
        $row = $h->rows("SELECT COUNT(*) AS total, SUM(CASE WHEN status IN ('won', 'converted') THEN 1 ELSE 0 END) AS won FROM enquiries WHERE {$w} AND createdAt >= ?", $p)[0] ?? ['total' => 0, 'won' => 0];
        $total = (int)$row['total'];
        return ['label' => ($h->assigned ? 'My conversion' : 'Lead conversion'), 'icon' => 'conversion_path', 'format' => 'percent',
            'value' => $total > 0 ? round(((int)$row['won'] / $total) * 100, 1) : null,
            'hint' => $total > 0 ? ((int)$row['won'] . " of {$total} enquiries this month converted.") : 'No enquiries this month yet.', 'link' => ['kind' => 'tab', 'tab' => 'enquiries']];
    }];
    $k['collections_month'] = [fn() => $h->income(), function () use ($h) {
        $p = []; $w = $h->scope('', $p); $p[] = $h->month;
        return ['label' => 'Collections this month', 'icon' => 'payments', 'format' => 'money',
            'value' => round((float)$h->val("SELECT COALESCE(SUM(COALESCE(finalPaid, amount)), 0) FROM financials WHERE {$w} AND LOWER(COALESCE(status, '')) = 'paid' AND date >= ?", $p), 2),
            'hint' => 'Verified payments received since ' . date('j M', strtotime($h->month)) . '.', 'link' => ['kind' => 'tab', 'tab' => 'financials']];
    }];
    $k['collections_today'] = [fn() => $h->income(), function () use ($h) {
        $p = []; $w = $h->scope('', $p); $p[] = $h->today;
        return ['label' => 'Collected today', 'icon' => 'point_of_sale', 'format' => 'money',
            'value' => round((float)$h->val("SELECT COALESCE(SUM(COALESCE(finalPaid, amount)), 0) FROM financials WHERE {$w} AND LOWER(COALESCE(status, '')) = 'paid' AND date = ?", $p), 2),
            'hint' => 'Verified payments received today.', 'link' => ['kind' => 'tab', 'tab' => 'financials']];
    }];
    $k['pending_verification'] = [fn() => $h->finance(), function () use ($h) {
        $p = []; $w = $h->scope('', $p);
        return ['label' => 'Payments to verify', 'icon' => 'fact_check', 'format' => 'number', 'tone' => 'warning',
            'value' => (int)$h->val("SELECT COUNT(*) FROM financials WHERE {$w} AND LOWER(COALESCE(status, '')) IN ('pending', 'pending_verification', 'unverified')", $p),
            'hint' => 'Recorded payments not yet verified.', 'link' => ['kind' => 'tab', 'tab' => 'financials']];
    }];
    $k['dues'] = [fn() => $h->finance() && $h->members(), function () use ($h, $m) {
        $p = []; $w = $h->scope('', $p) . $h->memberOwner($p);
        return ['label' => 'Members with dues', 'icon' => 'account_balance_wallet', 'format' => 'number', 'tone' => 'warning',
            'value' => (int)$h->val("SELECT COUNT(*) FROM students WHERE {$w} AND COALESCE(dueAmount, 0) > 0 AND COALESCE(accountStatus, 'active') <> 'inactive'", $p),
            'hint' => "{$m} with an outstanding balance on their record.", 'link' => ['kind' => 'tab', 'tab' => 'financials']];
    }];
    $k['invoices_outstanding'] = [fn() => oxyfitSearchTypeMeta($h->s, 'invoices')[0], function () use ($h) {
        $p = []; $w = $h->scope('', $p);
        return ['label' => 'Outstanding invoices', 'icon' => 'receipt_long', 'format' => 'money', 'tone' => 'warning',
            'value' => round((float)$h->val("SELECT COALESCE(SUM(balance), 0) FROM customer_invoices WHERE {$w} AND COALESCE(balance, 0) > 0 AND LOWER(COALESCE(status, '')) NOT IN ('cancelled', 'void', 'draft')", $p), 2),
            'hint' => 'Unpaid balance on issued GST invoices.', 'link' => ['kind' => 'ent', 'section' => 'invoices']];
    }];
    $k['expenses_month'] = [fn() => oxyfitSearchTypeMeta($h->s, 'expenses')[0], function () use ($h) {
        $p = []; $w = $h->scope('', $p); $p[] = $h->month;
        return ['label' => 'Expenses this month', 'icon' => 'shopping_cart', 'format' => 'money',
            'value' => round((float)$h->val("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE {$w} AND date >= ?", $p), 2),
            'hint' => 'Expenses recorded since ' . date('j M', strtotime($h->month)) . '.', 'link' => ['kind' => 'tab', 'tab' => 'financials', 'sub' => 'expenses']];
    }];
    $k['refunds_pending'] = [fn() => oxyfitSearchTypeMeta($h->s, 'refunds')[0], function () use ($h) {
        $p = []; $w = $h->scope('', $p);
        return ['label' => 'Refunds awaiting action', 'icon' => 'currency_exchange', 'format' => 'number', 'tone' => 'warning',
            'value' => (int)$h->val("SELECT COUNT(*) FROM payment_refunds WHERE {$w} AND LOWER(COALESCE(status, '')) IN ('requested', 'pending', 'approved', 'processing')", $p),
            'hint' => 'Refund requests not yet completed.', 'link' => ['kind' => 'ent', 'section' => 'refunds']];
    }];
    $k['approvals_pending'] = [fn() => $h->tenantFull() || $h->can('users', 'approve') || $h->can('users', 'manage'), function () use ($h) {
        $p = []; $w = $h->scope('', $p);
        return ['label' => 'Pending approvals', 'icon' => 'how_to_reg', 'format' => 'number', 'tone' => 'warning',
            'value' => (int)$h->val("SELECT COUNT(*) FROM users WHERE {$w} AND LOWER(COALESCE(role, '')) = 'member' AND LOWER(COALESCE(approvalStatus, '')) = 'pending'", $p),
            'hint' => 'Member sign-ups waiting for approval.', 'link' => ['kind' => 'admin', 'sec' => 'approvals']];
    }];
    $k['tickets_open'] = [fn() => oxyfitSearchTypeMeta($h->s, 'tickets')[0], function () use ($h) {
        $p = [];
        $w = (isTenantAdmin($h->user) || (function_exists('supportTicketIsTenantWideManager') && supportTicketIsTenantWideManager($h->user)))
            ? 'institutionId = ?' : $h->scope('', $p);
        if ($w === 'institutionId = ?') $p[] = (string)($h->user['institutionId'] ?? 'inst_default');
        return ['label' => 'Open support tickets', 'icon' => 'support_agent', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM support_tickets WHERE {$w} AND LOWER(COALESCE(status, 'open')) NOT IN ('closed', 'resolved')", $p),
            'hint' => 'Tickets still waiting for a resolution.', 'link' => ['kind' => 'tab', 'tab' => 'support']];
    }];
    $k['staff_active'] = [fn() => oxyfitSearchTypeMeta($h->s, 'staff')[0], function () use ($h) {
        $p = []; $w = $h->scope('', $p);
        return ['label' => 'Active staff', 'icon' => 'badge', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM users WHERE {$w} AND LOWER(COALESCE(role, '')) NOT IN ('member', 'student', 'root') AND LOWER(COALESCE(status, 'active')) = 'active'", $p),
            'hint' => 'Staff accounts that can sign in.', 'link' => ['kind' => 'admin', 'sec' => 'users']];
    }];
    $k['my_attendance'] = [fn() => true, function () use ($h) {
        $p = [(string)($h->user['institutionId'] ?? 'inst_default'), (string)($h->user['id'] ?? ''), (string)($h->user['id'] ?? ''), $h->month];
        return ['label' => 'My attendance this month', 'icon' => 'work_history', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM staff_attendance WHERE institutionId = ? AND (userId = ? OR staffId = ?) AND date >= ? AND LOWER(COALESCE(status, 'present')) IN ('present', 'late')", $p),
            'hint' => 'Days you were marked present this month.', 'link' => ['kind' => 'tab', 'tab' => 'staff-attendance']];
    }];
    $k['forms_week'] = [fn() => oxyfitSearchTypeMeta($h->s, 'forms')[0], function () use ($h) {
        $p = [(string)($h->user['institutionId'] ?? 'inst_default'), date('c', strtotime('-7 days'))];
        return ['label' => 'Form responses (7 days)', 'icon' => 'dynamic_form', 'format' => 'number',
            'value' => (int)$h->val("SELECT COUNT(*) FROM dynamic_form_submissions WHERE institutionId = ? AND createdAt >= ?", $p),
            'hint' => 'Responses received in the last seven days.', 'link' => ['kind' => 'tab', 'tab' => 'forms']];
    }];
    return $k;
}

function oxyfitHomeLayout(string $profile): array {
    return [
        'admin' => ['members_active', 'members_new', 'memberships_expiring', 'attendance_today', 'leads_open', 'conversion', 'collections_month', 'dues', 'approvals_pending', 'pt_today', 'tickets_open', 'staff_active'],
        'global_manager' => ['members_active', 'members_new', 'collections_month', 'conversion', 'attendance_today', 'leads_open', 'memberships_expiring', 'approvals_pending', 'tickets_open', 'staff_active'],
        'branch_manager' => ['members_active', 'attendance_today', 'members_new', 'memberships_expiring', 'classes_today', 'pt_today', 'collections_month', 'dues', 'leads_open', 'followups_overdue', 'tickets_open'],
        'front_desk' => ['attendance_today', 'members_new', 'memberships_expiring', 'classes_today', 'dues', 'leads_new', 'followups_today', 'collections_today'],
        'sales_manager' => ['leads_open', 'leads_new', 'conversion', 'followups_today', 'followups_overdue', 'members_new'],
        'sales_executive' => ['leads_open', 'followups_today', 'followups_overdue', 'conversion', 'leads_new', 'members_active'],
        'trainer' => ['pt_today', 'pt_pending', 'pt_clients', 'classes_today', 'members_active', 'my_attendance'],
        'fitness_coach' => ['members_active', 'pt_today', 'pt_clients', 'classes_today', 'my_attendance'],
        'accounts_finance' => ['collections_month', 'collections_today', 'pending_verification', 'invoices_outstanding', 'expenses_month', 'refunds_pending', 'dues'],
        'staff' => ['pt_today', 'pt_clients', 'classes_today', 'attendance_today', 'tickets_open', 'my_attendance'],
    ][$profile] ?? [];
}

/** Quick actions the caller may perform; the browser maps keys to the existing screens and dialogs. */
function oxyfitHomeActions(OxyfitHomeContext $h, string $profile): array {
    $all = [
        'add_member' => [fn() => $h->members() && ($h->tenantFull() || $h->can('students', 'create') || $h->can('members', 'create')), 'Add member', 'person_add'],
        'register_attendance' => [fn() => $h->attendance() && ($h->tenantFull() || $h->can('attendance', 'create')), 'Register attendance', 'how_to_reg'],
        'scan_qr' => [fn() => $h->attendance() && ($h->tenantFull() || $h->can('attendance', 'create')) && in_array($profile, ['front_desk', 'branch_manager', 'trainer', 'staff'], true), 'Scan member QR', 'qr_code_scanner'],
        'create_lead' => [fn() => $h->crm() && $h->can('enquiries', 'create'), 'Create lead', 'add_call'],
        'view_followups' => [fn() => $h->crm() && $h->s->feature('crm.teams'), 'View follow-ups', 'event_note'],
        'record_payment' => [fn() => $h->finance() && ($h->tenantFull() || $h->can('financials', 'create')), 'Record payment', 'payments'],
        'create_invoice' => [fn() => oxyfitSearchTypeMeta($h->s, 'invoices')[0] && $h->can('customer_invoices', 'create'), 'Create invoice', 'receipt_long'],
        'add_expense' => [fn() => oxyfitSearchTypeMeta($h->s, 'expenses')[0] && $h->can('expenses', 'create'), 'Add expense', 'shopping_cart'],
        'schedule_class' => [fn() => $h->s->feature('schedules.timetable') && ($h->tenantFull() || $h->can('schedules', 'edit') || $h->can('schedules', 'manage') || in_array(normalizeRoleKey($h->user['role'] ?? ''), ['global_manager', 'branch_manager'], true)), 'Schedule class', 'calendar_add_on'],
        'pt_sessions' => [fn() => $h->pt(), 'PT sessions', 'fitness_center'],
        'create_ticket' => [fn() => oxyfitSearchTypeMeta($h->s, 'tickets')[0] && ($h->tenantFull() || $h->can('support', 'create')), 'Create support ticket', 'support_agent'],
    ];
    $order = [
        'front_desk' => ['register_attendance', 'scan_qr', 'add_member', 'record_payment', 'create_lead', 'create_ticket'],
        'sales_manager' => ['create_lead', 'view_followups', 'add_member'],
        'sales_executive' => ['create_lead', 'view_followups', 'add_member'],
        'trainer' => ['pt_sessions', 'register_attendance', 'scan_qr', 'create_ticket'],
        'fitness_coach' => ['pt_sessions', 'create_ticket'],
        'accounts_finance' => ['record_payment', 'create_invoice', 'add_expense'],
    ][$profile] ?? array_keys($all);
    $out = [];
    foreach ($order as $key) {
        if (!isset($all[$key])) continue;
        [$ok, $label, $icon] = $all[$key];
        if ($ok()) $out[] = ['key' => $key, 'label' => $label, 'icon' => $icon];
        if (count($out) >= 6) break;
    }
    return $out;
}

function oxyfitHomeLists(OxyfitHomeContext $h, string $profile): array {
    $lists = [];
    $crmFirst = in_array($profile, ['sales_manager', 'sales_executive', 'front_desk', 'branch_manager', 'admin', 'global_manager', 'custom'], true);
    if ($h->pt() && in_array($profile, ['trainer', 'fitness_coach', 'staff', 'branch_manager', 'custom'], true)) {
        $p = []; $w = $h->scope('s', $p) . $h->trainerClause($p, 's.trainerId'); $p[] = $h->today;
        $rows = $h->rows("SELECT s.id, s.sessionDate, s.startTime, s.endTime, s.status, s.confirmationStatus, a.memberName, a.trainerName FROM pt_sessions s LEFT JOIN pt_assignments a ON a.id = s.assignmentId WHERE {$w} AND s.sessionDate >= ? AND LOWER(COALESCE(s.status, '')) NOT IN ('cancelled', 'canceled', 'completed') ORDER BY s.sessionDate, s.startTime LIMIT 6", $p);
        $lists[] = ['key' => 'sessions', 'title' => $h->trainerScope ? 'My upcoming sessions' : 'Upcoming PT sessions', 'icon' => 'fitness_center', 'empty' => 'No upcoming sessions.',
            'link' => ['kind' => 'tab', 'tab' => 'pt'],
            'items' => array_map(static fn($r) => ['title' => (string)($r['memberName'] ?? 'Member'), 'meta' => trim(substr((string)$r['sessionDate'], 0, 10) . ' ' . ($r['startTime'] ?? '')) . (!$h->trainerScope && !empty($r['trainerName']) ? ' · ' . $r['trainerName'] : ''), 'status' => (string)(($r['confirmationStatus'] ?? '') ?: ($r['status'] ?? ''))], $rows)];
    }
    if ($h->crm() && $crmFirst) {
        $p = []; $w = $h->scope('', $p) . $h->leadOwner($p); $p[] = $h->today . 'T23:59:59';
        $rows = $h->rows("SELECT id, name, status, stage, nextFollowUpAt, COALESCE(currentOwnerName, assignedName, '') AS ownerName FROM enquiries WHERE {$w} AND nextFollowUpAt IS NOT NULL AND nextFollowUpAt <> '' AND nextFollowUpAt <= ? AND COALESCE(status, '') NOT IN " . OXYFIT_LEAD_CLOSED . " ORDER BY nextFollowUpAt LIMIT 6", $p);
        $lists[] = ['key' => 'followups', 'title' => $h->assigned ? 'My follow-ups due' : 'Follow-ups due', 'icon' => 'event_note', 'empty' => 'No follow-ups due. You are up to date.',
            'link' => ['kind' => 'tab', 'tab' => 'enquiries'],
            'items' => array_map(static fn($r) => ['title' => (string)$r['name'], 'meta' => 'Due ' . substr((string)$r['nextFollowUpAt'], 0, 10) . (!$h->assigned && $r['ownerName'] !== '' ? ' · ' . $r['ownerName'] : ''), 'status' => (string)(($r['stage'] ?? '') ?: ($r['status'] ?? '')), 'open' => ['kind' => 'lead', 'id' => (string)$r['id']]], $rows)];
    }
    if ($h->members() && in_array($profile, ['admin', 'global_manager', 'branch_manager', 'front_desk', 'sales_executive', 'sales_manager', 'custom'], true)) {
        $p = []; $w = $h->scope('', $p) . $h->memberOwner($p); array_push($p, $h->today, date('Y-m-d', strtotime('+14 days')) . 'T23:59:59');
        $rows = $h->rows("SELECT id, studentId, name, membershipPlan, membershipExpiresAt, branchId, accountStatus, avatar FROM students WHERE {$w} AND membershipExpiresAt IS NOT NULL AND membershipExpiresAt >= ? AND membershipExpiresAt <= ? AND COALESCE(accountStatus, 'active') <> 'inactive' ORDER BY membershipExpiresAt LIMIT 6", $p);
        $lists[] = ['key' => 'expiring', 'title' => 'Renewals due soon', 'icon' => 'event_busy', 'empty' => 'No memberships expire in the next 14 days.',
            'link' => $h->s->feature('members.memberships') ? ['kind' => 'ent', 'section' => 'memberships'] : ['kind' => 'tab', 'tab' => 'directory'],
            'items' => array_map(static fn($r) => ['title' => (string)$r['name'], 'meta' => trim(($r['membershipPlan'] ?? '') . ' · expires ' . substr((string)$r['membershipExpiresAt'], 0, 10), ' ·'), 'status' => 'expiring',
                'open' => ['kind' => 'member', 'id' => (string)$r['id'], 'studentId' => (string)$r['studentId'], 'name' => (string)$r['name'], 'branchId' => (string)($r['branchId'] ?? ''), 'accountStatus' => (string)($r['accountStatus'] ?? ''), 'avatar' => (string)($r['avatar'] ?? '')]], $rows)];
    }
    if ($h->finance() && in_array($profile, ['accounts_finance', 'admin', 'branch_manager', 'front_desk'], true)) {
        $p = []; $w = $h->scope('', $p);
        $rows = $h->rows("SELECT id, invoiceId, studentName, date, COALESCE(finalPaid, amount) AS paid, status, paymentMethod FROM financials WHERE {$w} ORDER BY createdAt DESC LIMIT 6", $p);
        $lists[] = ['key' => 'payments', 'title' => 'Recent transactions', 'icon' => 'receipt', 'empty' => 'No payments recorded yet.',
            'link' => ['kind' => 'tab', 'tab' => 'financials'],
            'items' => array_map(static fn($r) => ['title' => (string)(($r['studentName'] ?? '') ?: ($r['invoiceId'] ?? '')), 'meta' => trim((string)($r['invoiceId'] ?? '') . ' · ' . substr((string)($r['date'] ?? ''), 0, 10) . ' · ₹' . number_format((float)$r['paid'], 2), ' ·'), 'status' => (string)($r['status'] ?? ''), 'open' => ['kind' => 'receipt', 'id' => (string)$r['id']]], $rows)];
    }
    if (oxyfitSearchTypeMeta($h->s, 'tickets')[0] && in_array($profile, ['admin', 'global_manager', 'branch_manager', 'staff', 'custom'], true)) {
        $p = [];
        $tenantWide = isTenantAdmin($h->user) || (function_exists('supportTicketIsTenantWideManager') && supportTicketIsTenantWideManager($h->user));
        if ($tenantWide) { $w = 'institutionId = ?'; $p[] = (string)($h->user['institutionId'] ?? 'inst_default'); } else { $w = $h->scope('', $p); }
        $rows = $h->rows("SELECT id, ticketId, subject, requesterName, priority, status FROM support_tickets WHERE {$w} AND LOWER(COALESCE(status, 'open')) NOT IN ('closed', 'resolved') ORDER BY createdAt DESC LIMIT 5", $p);
        $lists[] = ['key' => 'tickets', 'title' => 'Open support tickets', 'icon' => 'support_agent', 'empty' => 'No open tickets.',
            'link' => ['kind' => 'tab', 'tab' => 'support'],
            'items' => array_map(static fn($r) => ['title' => (string)$r['subject'], 'meta' => trim(($r['ticketId'] ?? '') . ' · ' . ($r['requesterName'] ?? ''), ' ·'), 'status' => (string)($r['status'] ?? ''), 'open' => ['kind' => 'ticket', 'id' => (string)$r['id'], 'ticketId' => (string)($r['ticketId'] ?? '')]], $rows)];
    }
    return $lists;
}

/** Seven-day trend for the caller's most relevant metric (check-ins, collections or new enquiries). */
function oxyfitHomeTrend(OxyfitHomeContext $h, string $profile): ?array {
    $days = [];
    for ($i = 6; $i >= 0; $i--) $days[] = date('Y-m-d', strtotime("-{$i} days"));
    $from = $days[0];
    if (in_array($profile, ['accounts_finance'], true) && $h->income()) {
        $p = []; $w = $h->scope('', $p); $p[] = $from;
        $rows = $h->rows("SELECT date AS d, SUM(COALESCE(finalPaid, amount)) AS v FROM financials WHERE {$w} AND LOWER(COALESCE(status, '')) = 'paid' AND date >= ? GROUP BY date", $p);
        $title = 'Collections, last 7 days'; $format = 'money';
    } elseif (in_array($profile, ['sales_manager', 'sales_executive'], true) && $h->crm()) {
        $p = []; $w = $h->scope('', $p) . $h->leadOwner($p); $p[] = $from;
        $rows = $h->rows("SELECT SUBSTR(createdAt, 1, 10) AS d, COUNT(*) AS v FROM enquiries WHERE {$w} AND createdAt >= ? GROUP BY SUBSTR(createdAt, 1, 10)", $p);
        $title = 'New enquiries, last 7 days'; $format = 'number';
    } elseif ($h->attendance() && !in_array($profile, ['trainer', 'fitness_coach'], true)) {
        $p = []; $w = $h->scope('', $p); $p[] = $from;
        $rows = $h->rows("SELECT date AS d, COUNT(*) AS v FROM attendance WHERE {$w} AND date >= ? AND LOWER(COALESCE(status, 'present')) IN ('present', 'late') GROUP BY date", $p);
        $title = 'Check-ins, last 7 days'; $format = 'number';
    } elseif ($h->pt()) {
        $p = []; $w = $h->scope('', $p) . $h->trainerClause($p); $p[] = $from; $p[] = $h->today;
        $rows = $h->rows("SELECT sessionDate AS d, COUNT(*) AS v FROM pt_sessions WHERE {$w} AND sessionDate >= ? AND sessionDate <= ? AND LOWER(COALESCE(status, '')) NOT IN ('cancelled', 'canceled') GROUP BY sessionDate", $p);
        $title = $h->trainerScope ? 'My sessions, last 7 days' : 'PT sessions, last 7 days'; $format = 'number';
    } else {
        return null;
    }
    $map = [];
    foreach ($rows as $r) $map[substr((string)$r['d'], 0, 10)] = (float)$r['v'];
    return ['title' => $title, 'format' => $format, 'points' => array_map(static fn($d) => ['date' => $d, 'label' => date('D', strtotime($d)), 'value' => $map[$d] ?? 0], $days)];
}

/** Per-branch comparison for organisation-wide roles (members, today's check-ins and, when allowed, month collections). */
function oxyfitHomeBranches(OxyfitHomeContext $h, string $profile): array {
    if (!in_array($profile, ['admin', 'global_manager'], true) || !oxyfitSearchTypeMeta($h->s, 'branches')[0]) return [];
    $p = []; $w = $h->scope('', $p, 'code');
    $branches = $h->rows("SELECT id, code, name FROM branches WHERE {$w} AND LOWER(COALESCE(status, 'active')) <> 'inactive' ORDER BY name LIMIT 12", $p);
    if (count($branches) < 2) return [];
    $out = [];
    foreach ($branches as $b) {
        $ids = array_values(array_unique(array_filter([(string)$b['id'], (string)$b['code']])));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $inst = (string)($h->user['institutionId'] ?? 'inst_default');
        $row = ['name' => (string)$b['name'], 'code' => (string)$b['code'],
            'members' => $h->members() ? (int)$h->val("SELECT COUNT(*) FROM students WHERE institutionId = ? AND branchId IN ({$ph}) AND COALESCE(accountStatus, 'active') <> 'inactive'", array_merge([$inst], $ids)) : null,
            'checkins' => $h->attendance() ? (int)$h->val("SELECT COUNT(*) FROM attendance WHERE institutionId = ? AND branchId IN ({$ph}) AND date = ? AND LOWER(COALESCE(status, 'present')) IN ('present', 'late')", array_merge([$inst], $ids, [$h->today])) : null,
            'collections' => $h->income() ? round((float)$h->val("SELECT COALESCE(SUM(COALESCE(finalPaid, amount)), 0) FROM financials WHERE institutionId = ? AND branchId IN ({$ph}) AND LOWER(COALESCE(status, '')) = 'paid' AND date >= ?", array_merge([$inst], $ids, [$h->month])), 2) : null];
        $out[] = $row;
    }
    return $out;
}

function oxyfitRoleHome(PDO $db, array $user, string $branch = 'all'): array {
    $profile = oxyfitHomeProfile($db, $user);
    $h = new OxyfitHomeContext($db, $user, $branch === '' ? 'all' : $branch);
    $catalogue = oxyfitHomeKpis($h);
    $keys = oxyfitHomeLayout($profile['key']);
    if (!$keys) {
        // Custom roles: every KPI the role can see, in catalogue order.
        $keys = array_keys($catalogue);
    }
    $kpis = [];
    foreach ($keys as $key) {
        if (!isset($catalogue[$key])) continue;
        [$available, $build] = $catalogue[$key];
        if (!$available()) continue;
        $kpis[] = ['key' => $key] + $build();
        if (count($kpis) >= 12) break;
    }
    $greetingName = trim((string)(($user['name'] ?? '') ?: ($user['username'] ?? '')));
    return [
        'profile' => $profile,
        'user' => ['name' => $greetingName, 'branchId' => (string)($user['branchId'] ?? '')],
        'terms' => ['member' => (string)($h->terms['member'] ?? 'Member'), 'memberPlural' => (string)($h->terms['member_plural'] ?? 'Members')],
        'scope' => ['branch' => $h->branch, 'visibility' => $h->s->visibility],
        'kpis' => $kpis,
        'actions' => oxyfitHomeActions($h, $profile['key']),
        'lists' => oxyfitHomeLists($h, $profile['key']),
        'trend' => oxyfitHomeTrend($h, $profile['key']),
        'branches' => oxyfitHomeBranches($h, $profile['key']),
        'generatedAt' => date('c'),
    ];
}
