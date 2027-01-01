<?php
// OxyFit - server-side global record search.
// Every record type is gated by the same feature, permission, tenant, branch and ownership rules as the
// screen that shows it; the browser never filters results for security.

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/feature_registry.php';

const OXYFIT_SEARCH_TYPES = ['members', 'leads', 'staff', 'branches', 'payments', 'invoices', 'expenses', 'refunds', 'pt', 'classes', 'tickets', 'forms', 'organisations'];
const OXYFIT_SEARCH_MIN_LENGTH = 2;
const OXYFIT_SEARCH_MAX_LENGTH = 80;

function oxyfitSearchLikeEscape(string $q): string {
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
}

/** Record visibility of the caller: all, team, branch or assigned (custom roles carry their own setting). */
function oxyfitSearchVisibility(PDO $db, array $user): string {
    if (isRootUser($user) || isTenantAdmin($user)) return 'all';
    $role = normalizeRoleKey($user['role'] ?? '');
    if (isCustomRoleKey($role)) {
        $def = getCustomRoleDefinition($db, $role, (string)($user['institutionId'] ?? 'inst_default'), false);
        $v = strtolower((string)($def['dataVisibility'] ?? 'assigned'));
        return in_array($v, ['assigned', 'team', 'branch', 'all'], true) ? $v : 'assigned';
    }
    return 'branch';
}

final class OxyfitSearchContext {
    public PDO $db;
    public array $user;
    public bool $root;
    public string $inst;
    public string $uid;
    public string $visibility;
    public string $scopeRole;
    public array $features = [];
    public string $q;
    public string $like;
    public string $prefix;
    public string $digits;
    public int $limit;
    public int $offset;
    public array $branchNames = [];
    public array $terms = [];

    public function __construct(PDO $db, array $user, string $q, int $limit, int $offset) {
        $this->db = $db;
        $this->user = $user;
        $this->root = isRootUser($user);
        $this->inst = (string)($user['institutionId'] ?? 'inst_default');
        $this->uid = (string)($user['id'] ?? '');
        $this->visibility = oxyfitSearchVisibility($db, $user);
        $this->scopeRole = oxyfitScopeRoleKey($user);
        $this->q = $q;
        $esc = oxyfitSearchLikeEscape($q);
        $this->like = '%' . $esc . '%';
        $this->prefix = $esc . '%';
        $d = preg_replace('/\D+/', '', $q) ?? '';
        $this->digits = strlen($d) >= 4 ? '%' . $d . '%' : '';
        $this->limit = $limit;
        $this->offset = $offset;
        try {
            $ctx = oxyfitFeatureContextForUser($db, $user);
            foreach (oxyfitFeatureResolveAll($ctx, $user) as $id => $r) $this->features[$id] = !empty($r['enabled']);
        } catch (Throwable $e) {
            $this->features = [];
        }
        try {
            $is = $db->prepare("SELECT businessCategory, terminologyJson FROM institutions WHERE id = ?");
            $is->execute([$this->inst]);
            $this->terms = resolveInstitutionTerminology($is->fetch(PDO::FETCH_ASSOC) ?: [], []);
        } catch (Throwable $e) {
            $this->terms = [];
        }
        try {
            $rows = $this->root
                ? $db->query("SELECT id, code, name FROM branches")->fetchAll(PDO::FETCH_ASSOC)
                : (function () use ($db) { $s = $db->prepare("SELECT id, code, name FROM branches WHERE institutionId = ?"); $s->execute([$this->inst]); return $s->fetchAll(PDO::FETCH_ASSOC); })();
            foreach ($rows as $b) {
                if (!empty($b['id'])) $this->branchNames[(string)$b['id']] = (string)$b['name'];
                if (!empty($b['code'])) $this->branchNames[(string)$b['code']] = (string)$b['name'];
            }
        } catch (Throwable $e) {}
    }

    public function feature(string $id): bool {
        return $this->root || !empty($this->features[$id]);
    }

    private ?array $leadOwners = null;

    /** Owners whose leads the caller may see: null for no ownership restriction, else the caller (assigned/staff) or caller plus active CRM team peers (team). */
    public function leadOwnerIds(): ?array {
        if ($this->visibility !== 'assigned' && $this->visibility !== 'team' && $this->scopeRole !== 'staff') return null;
        if ($this->leadOwners !== null) return $this->leadOwners;
        $ids = [$this->uid];
        if ($this->visibility === 'team') {
            try {
                $s = $this->db->prepare("SELECT DISTINCT peer.userId FROM crm_team_members mine JOIN crm_team_members peer ON peer.teamId = mine.teamId
                    WHERE mine.userId = ? AND mine.institutionId = ? AND peer.institutionId = ? AND COALESCE(mine.status, 'active') = 'active' AND COALESCE(peer.status, 'active') = 'active'");
                $s->execute([$this->uid, $this->inst, $this->inst]);
                foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) if ((string)$id !== '') $ids[] = (string)$id;
            } catch (Throwable $e) {}
        }
        return $this->leadOwners = array_values(array_unique($ids));
    }

    /** SQL fragment restricting enquiries to leadOwnerIds(); empty when unrestricted. */
    public function leadOwnerClause(array &$p, array $cols = ['ownerUserId', 'assignedTo', 'currentOwnerId', 'temporaryAssigneeId', 'salespersonId']): string {
        $ids = $this->leadOwnerIds();
        if ($ids === null) return '';
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $parts = [];
        foreach ($cols as $col) { $parts[] = "{$col} IN ({$ph})"; array_push($p, ...$ids); }
        return ' AND (' . implode(' OR ', $parts) . ')';
    }

    public function can(string $module, string $action = 'view'): bool {
        return hasPermission($this->user, $module, $action);
    }

    public function tenantFull(): bool {
        return $this->root || isTenantAdmin($this->user);
    }

    public function member(): bool {
        return isMemberPortalRole($this->user['role'] ?? '');
    }

    public function branch(?string $id): string {
        $id = (string)$id;
        return $this->branchNames[$id] ?? $id;
    }

    /** Tenant and branch scope; ROOT is platform-wide. Active branch context narrows the permitted scope. */
    public function scope(string $alias, array &$params, string $branchCol = 'branchId'): string {
        if ($this->root) return '1=1';
        $active = trim((string)($this->user['activeBranchId'] ?? 'all'));
        if ($active === '' || $active === '*') $active = 'all';
        return buildScopeWhere($this->user, $alias, $params, $active, $branchCol);
    }

    /** True when the user has narrowed search to one explicit branch context. */
    public function activeBranch(): string {
        $active = trim((string)($this->user['activeBranchId'] ?? 'all'));
        return ($active === '' || $active === '*' || $active === 'all') ? 'all' : $active;
    }

    /** "(a LIKE ? OR b LIKE ? …)" over text columns, plus digit-only phone matching when the query has 4+ digits. */
    public function match(array $textCols, array &$params, array $phoneCols = [], array $exactCols = []): string {
        $parts = [];
        foreach ($textCols as $c) { $parts[] = "{$c} LIKE ? ESCAPE '!'"; $params[] = $this->like; }
        foreach ($exactCols as $c) { $parts[] = "{$c} = ?"; $params[] = $this->q; }
        if ($this->digits !== '') {
            foreach ($phoneCols as $c) { $parts[] = "REPLACE(REPLACE(REPLACE(REPLACE(COALESCE({$c}, ''), ' ', ''), '-', ''), '+', ''), '(', '') LIKE ?"; $params[] = $this->digits; }
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    /** Orders exact identifier matches first, then titles starting with the query. */
    public function rank(string $idCol, string $titleCol, array &$params): string {
        $params[] = $this->q;
        $params[] = $this->prefix;
        return "CASE WHEN {$idCol} = ? THEN 0 WHEN {$titleCol} LIKE ? ESCAPE '!' THEN 1 ELSE 2 END, {$titleCol}";
    }

    public function page(string $sql, array $params): array {
        $st = $this->db->prepare($sql . ' LIMIT ' . ($this->limit + 1) . ' OFFSET ' . $this->offset);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $more = count($rows) > $this->limit;
        return [array_slice($rows, 0, $this->limit), $more];
    }
}

function oxyfitSearchMaskPhone($phone): string {
    $d = preg_replace('/\D+/', '', (string)$phone) ?? '';
    return strlen($d) >= 4 ? '•••• ' . substr($d, -4) : '';
}

function oxyfitSearchMoney($amount): string {
    return number_format((float)$amount, 2);
}

/** @return array{0: bool, 1: string} whether the type is available to the caller, and its label. */
function oxyfitSearchTypeMeta(OxyfitSearchContext $c, string $type): array {
    $memberPlural = (string)($c->terms['member_plural'] ?? 'Members');
    switch ($type) {
        case 'members':
            return [!$c->member() && $c->feature('members.directory') && ($c->tenantFull() || $c->can('students') || $c->can('members')), $memberPlural];
        case 'leads':
            return [!$c->member() && $c->feature('crm.leads') && $c->can('enquiries'), 'Leads & Enquiries'];
        case 'staff':
            return [!$c->member() && $c->feature('staff.directory') && ($c->tenantFull() || $c->can('users')), 'Staff'];
        case 'branches':
            return [!$c->member() && $c->feature('branches.management') && ($c->tenantFull() || $c->can('branches')), 'Branches'];
        case 'payments':
            return [!$c->member() && $c->feature('finance.fees') && $c->can('financials'), 'Payments & Receipts'];
        case 'invoices':
            return [!$c->member() && $c->feature('finance.invoices_gst') && $c->can('customer_invoices'), 'GST Invoices'];
        case 'expenses':
            return [!$c->member() && $c->feature('finance.expenses') && $c->can('expenses'), 'Expenses'];
        case 'refunds':
            return [!$c->member() && $c->feature('finance.refunds') && $c->can('financials'), 'Refunds'];
        case 'pt':
            return [!$c->member() && $c->feature('pt.sessions') && $c->can('pt'), 'Personal Training'];
        case 'classes':
            return [!$c->member() && $c->feature('schedules.timetable') && ($c->tenantFull() || $c->can('schedules')), 'Classes & Schedule'];
        case 'tickets':
            return [!$c->member() && $c->feature('support.tickets') && ($c->tenantFull() || $c->can('support')), 'Support Tickets'];
        case 'forms':
            $formsOk = function_exists('oxyfitFormCan') ? oxyfitFormCan($c->user, 'view') : $c->can('forms');
            return [!$c->member() && $c->feature('forms.builder') && $formsOk, 'Form Responses'];
        case 'organisations':
            return [$c->root, 'Organisations'];
    }
    return [false, $type];
}

function oxyfitSearchMembers(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->scope('', $p);
    $where .= ' AND ' . $c->match(['name', 'email', 'studentId'], $p, ['phone']);
    if ($c->visibility === 'assigned') {
        // Job roles that work "assigned" records see the members they coach, train or signed up.
        $where .= " AND (coachUserId = ? OR salespersonId = ? OR studentId IN (SELECT memberId FROM pt_assignments WHERE institutionId = ? AND trainerId = ?) OR id IN (SELECT memberId FROM pt_assignments WHERE institutionId = ? AND trainerId = ?))";
        array_push($p, $c->uid, $c->uid, $c->inst, $c->uid, $c->inst, $c->uid);
    }
    $order = $c->rank('studentId', 'name', $p);
    [$rows, $more] = $c->page("SELECT id, studentId, name, phone, branchId, accountStatus, membershipPlan, membershipStatus, membershipExpiresAt, avatar, institutionId FROM students WHERE {$where} ORDER BY {$order}", $p);
    $items = array_map(static function ($r) use ($c) {
        $meta = array_values(array_filter([(string)($r['membershipPlan'] ?? ''), oxyfitSearchMaskPhone($r['phone'] ?? '')]));
        return [
            'id' => (string)$r['id'], 'title' => (string)$r['name'], 'identifier' => (string)$r['studentId'],
            'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => $meta,
            'status' => (string)(($r['membershipStatus'] ?? '') ?: ($r['accountStatus'] ?? '')),
            'open' => ['kind' => 'member', 'id' => (string)$r['id'], 'studentId' => (string)$r['studentId'], 'name' => (string)$r['name'],
                'branchId' => (string)($r['branchId'] ?? ''), 'accountStatus' => (string)($r['accountStatus'] ?? ''), 'avatar' => (string)($r['avatar'] ?? '')],
        ];
    }, $rows);
    return [$items, $more];
}

function oxyfitSearchLeads(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->scope('', $p);
    $where .= ' AND ' . $c->match(['name', 'email', 'enquiryId', 'leadCode'], $p, ['phone']);
    $where .= $c->leadOwnerClause($p);
    $order = $c->rank('enquiryId', 'name', $p);
    [$rows, $more] = $c->page("SELECT id, enquiryId, leadCode, name, phone, status, stage, branchId, COALESCE(currentOwnerName, assignedName, '') AS ownerName, nextFollowUpAt FROM enquiries WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static function ($r) use ($c) {
        $meta = array_values(array_filter([
            $r['ownerName'] !== '' ? 'Owner: ' . $r['ownerName'] : '',
            !empty($r['nextFollowUpAt']) ? 'Follow-up ' . substr((string)$r['nextFollowUpAt'], 0, 10) : '',
            oxyfitSearchMaskPhone($r['phone'] ?? ''),
        ]));
        return ['id' => (string)$r['id'], 'title' => (string)$r['name'], 'identifier' => (string)(($r['leadCode'] ?? '') ?: ($r['enquiryId'] ?? '')),
            'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => $meta, 'status' => (string)(($r['stage'] ?? '') ?: ($r['status'] ?? '')),
            'open' => ['kind' => 'lead', 'id' => (string)$r['id']]];
    }, $rows), $more];
}

function oxyfitSearchStaff(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->scope('', $p);
    $where .= " AND LOWER(COALESCE(role, '')) NOT IN ('member', 'student')";
    if (!$c->root) $where .= " AND LOWER(COALESCE(role, '')) <> 'root'";
    $where .= ' AND ' . $c->match(['name', 'username', 'email', 'staffId'], $p, ['phone']);
    $order = $c->rank('username', 'name', $p);
    [$rows, $more] = $c->page("SELECT id, username, name, role, staffId, designation, branchId, status FROM users WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static function ($r) use ($c) {
        return ['id' => (string)$r['id'], 'title' => (string)(($r['name'] ?? '') ?: $r['username']), 'identifier' => (string)(($r['staffId'] ?? '') ?: '@' . $r['username']),
            'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter([roleDisplayLabel(normalizeRoleKey($r['role'] ?? '')), (string)($r['designation'] ?? '')])),
            'status' => (string)($r['status'] ?? 'active'), 'open' => ['kind' => 'staff', 'id' => (string)$r['id']]];
    }, $rows), $more];
}

function oxyfitSearchBranches(OxyfitSearchContext $c): array {
    $p = [];
    if ($c->root) {
        $where = '1=1';
    } else {
        $where = 'institutionId = ?';
        $p[] = $c->inst;
        $allowed = getScopedBranchIds($c->user, $c->db);
        if (is_array($allowed)) {
            $allowed = array_values(array_filter(array_map('strval', $allowed), static fn($b) => $b !== '' && $b !== 'all'));
            if (!$allowed) return [[], false];
            $ph = implode(',', array_fill(0, count($allowed), '?'));
            $where .= " AND (id IN ({$ph}) OR code IN ({$ph}))";
            array_push($p, ...$allowed, ...$allowed);
        }
    }
    $where .= ' AND ' . $c->match(['name', 'code', 'city'], $p, ['phone']);
    $order = $c->rank('code', 'name', $p);
    [$rows, $more] = $c->page("SELECT id, code, name, city, status FROM branches WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)$r['name'], 'identifier' => (string)($r['code'] ?? ''),
        'branch' => '', 'meta' => array_values(array_filter([(string)($r['city'] ?? '')])), 'status' => (string)($r['status'] ?? 'active'),
        'open' => ['kind' => 'branch', 'id' => (string)$r['id']]], $rows), $more];
}

function oxyfitSearchPayments(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->scope('', $p);
    $where .= ' AND ' . $c->match(['invoiceId', 'studentName', 'transactionRef', 'studentId'], $p);
    $order = $c->rank('invoiceId', 'studentName', $p);
    [$rows, $more] = $c->page("SELECT id, invoiceId, studentName, date, COALESCE(finalPaid, amount) AS paid, paymentMethod, status, branchId FROM financials WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)(($r['invoiceId'] ?? '') ?: $r['id']), 'identifier' => (string)($r['studentName'] ?? ''),
        'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter(['₹' . oxyfitSearchMoney($r['paid']), (string)($r['paymentMethod'] ?? ''), substr((string)($r['date'] ?? ''), 0, 10)])),
        'status' => (string)($r['status'] ?? ''), 'open' => ['kind' => 'receipt', 'id' => (string)$r['id']]], $rows), $more];
}

function oxyfitSearchInvoices(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->scope('', $p);
    $where .= ' AND ' . $c->match(['invoiceNo', 'customerName', 'customerEmail', 'customerGstin'], $p, ['customerPhone']);
    $order = $c->rank('invoiceNo', 'customerName', $p);
    [$rows, $more] = $c->page("SELECT id, invoiceNo, customerName, total, currency, status, paymentStatus, invoiceDate, branchId FROM customer_invoices WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)(($r['invoiceNo'] ?? '') ?: 'Draft invoice'), 'identifier' => (string)($r['customerName'] ?? ''),
        'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter([($r['currency'] ?: 'INR') . ' ' . oxyfitSearchMoney($r['total']), substr((string)($r['invoiceDate'] ?? ''), 0, 10)])),
        'status' => (string)(($r['paymentStatus'] ?? '') ?: ($r['status'] ?? '')), 'open' => ['kind' => 'ent', 'section' => 'invoices', 'id' => (string)$r['id']]], $rows), $more];
}

function oxyfitSearchExpenses(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->scope('', $p);
    $where .= ' AND ' . $c->match(['expenseId', 'vendor', 'description', 'category'], $p);
    $order = $c->rank('expenseId', 'vendor', $p);
    [$rows, $more] = $c->page("SELECT id, expenseId, vendor, category, description, amount, date, status, approvalStatus, branchId FROM expenses WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)(($r['vendor'] ?? '') ?: ($r['category'] ?? 'Expense')), 'identifier' => (string)(($r['expenseId'] ?? '') ?: ''),
        'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter(['₹' . oxyfitSearchMoney($r['amount']), (string)($r['category'] ?? ''), substr((string)($r['date'] ?? ''), 0, 10)])),
        'status' => (string)(($r['approvalStatus'] ?? '') ?: ($r['status'] ?? '')), 'open' => ['kind' => 'tab', 'tab' => 'financials', 'sub' => 'expenses']], $rows), $more];
}

function oxyfitSearchRefunds(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->scope('', $p);
    $where .= ' AND ' . $c->match(['studentName', 'invoiceId', 'providerRefundId', 'id'], $p);
    $order = $c->rank('invoiceId', 'studentName', $p);
    [$rows, $more] = $c->page("SELECT id, invoiceId, studentName, amount, currency, status, createdAt, branchId FROM payment_refunds WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)(($r['studentName'] ?? '') ?: 'Refund'), 'identifier' => (string)($r['invoiceId'] ?? ''),
        'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter([($r['currency'] ?: 'INR') . ' ' . oxyfitSearchMoney($r['amount']), substr((string)($r['createdAt'] ?? ''), 0, 10)])),
        'status' => (string)($r['status'] ?? ''), 'open' => ['kind' => 'ent', 'section' => 'refunds']], $rows), $more];
}

function oxyfitSearchPt(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->scope('', $p);
    $where .= ' AND ' . $c->match(['memberName', 'trainerName', 'groupName'], $p);
    if ($c->scopeRole === 'staff' || $c->visibility === 'assigned') {
        $where .= ' AND trainerId = ?';
        $p[] = $c->uid;
    }
    $order = $c->rank('memberId', 'memberName', $p);
    [$rows, $more] = $c->page("SELECT id, memberId, memberName, trainerName, assignmentType, groupName, startDate, endDate, status, branchId FROM pt_assignments WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)(($r['memberName'] ?? '') ?: ($r['groupName'] ?? 'PT assignment')), 'identifier' => (string)(($r['trainerName'] ?? '') !== '' ? 'Trainer: ' . $r['trainerName'] : ''),
        'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter([ucfirst((string)($r['assignmentType'] ?? '')), trim(substr((string)($r['startDate'] ?? ''), 0, 10) . (!empty($r['endDate']) ? ' → ' . substr((string)$r['endDate'], 0, 10) : ''))])),
        'status' => (string)($r['status'] ?? ''), 'open' => ['kind' => 'tab', 'tab' => 'pt']], $rows), $more];
}

function oxyfitSearchClasses(OxyfitSearchContext $c): array {
    $p = [];
    if ($c->root) {
        $where = '1=1';
    } else {
        // Timetable rows may target every branch ('all').
        $where = 'institutionId = ?';
        $p[] = $c->inst;
        $active = $c->activeBranch();
        if ($active !== 'all') {
            $where .= " AND (branchId = 'all' OR branchId = ?)";
            $p[] = $active;
        } else {
            $allowed = getScopedBranchIds($c->user, $c->db);
            if (is_array($allowed)) {
                $allowed = array_values(array_filter(array_map('strval', $allowed), static fn($b) => $b !== '' && $b !== 'all'));
                $ph = $allowed ? implode(',', array_fill(0, count($allowed), '?')) : "''";
                $where .= " AND (branchId = 'all' OR branchId IN ({$ph}))";
                array_push($p, ...$allowed);
            }
        }
    }
    $where .= ' AND ' . $c->match(['sessionTitle', 'programFocus', 'instructorName', 'dayOfWeek'], $p);
    $order = $c->rank('id', 'sessionTitle', $p);
    [$rows, $more] = $c->page("SELECT id, sessionTitle, programFocus, instructorName, dayOfWeek, startTime, endTime, isActive, branchId FROM training_schedules WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)$r['sessionTitle'], 'identifier' => (string)(($r['instructorName'] ?? '') !== '' ? $r['instructorName'] : ''),
        'branch' => ($r['branchId'] ?? '') === 'all' ? 'All branches' : $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter([trim(($r['dayOfWeek'] ?? '') . ' ' . ($r['startTime'] ?? '') . '–' . ($r['endTime'] ?? '')), (string)($r['programFocus'] ?? '')])),
        'status' => !empty($r['isActive']) ? 'active' : 'inactive', 'open' => ['kind' => 'tab', 'tab' => 'schedule']], $rows), $more];
}

function oxyfitSearchTickets(OxyfitSearchContext $c): array {
    $p = [];
    if ($c->root) {
        $where = '1=1';
    } elseif (isTenantAdmin($c->user) || (function_exists('supportTicketIsTenantWideManager') && supportTicketIsTenantWideManager($c->user))) {
        $where = 'institutionId = ?';
        $p[] = $c->inst;
        $active = $c->activeBranch();
        if ($active !== 'all') { $where .= ' AND branchId = ?'; $p[] = $active; }
    } else {
        $where = $c->scope('', $p);
    }
    $where .= ' AND ' . $c->match(['ticketId', 'subject', 'requesterName', 'category'], $p);
    $order = $c->rank('ticketId', 'subject', $p);
    [$rows, $more] = $c->page("SELECT id, ticketId, subject, requesterName, priority, status, createdAt, branchId FROM support_tickets WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)$r['subject'], 'identifier' => (string)($r['ticketId'] ?? ''),
        'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter([(string)($r['requesterName'] ?? ''), ucfirst((string)($r['priority'] ?? ''))])),
        'status' => (string)($r['status'] ?? ''), 'open' => ['kind' => 'ticket', 'id' => (string)$r['id'], 'ticketId' => (string)($r['ticketId'] ?? '')]], $rows), $more];
}

function oxyfitSearchForms(OxyfitSearchContext $c): array {
    $p = [];
    if ($c->root) {
        $where = '1=1';
    } else {
        $where = 'f.institutionId = ?';
        $p[] = $c->inst;
        $tenantWide = function_exists('oxyfitPlatformIsTenantWide') ? oxyfitPlatformIsTenantWide($c->user) : $c->tenantFull();
        $active = $c->activeBranch();
        if ($active !== 'all') {
            $where .= " AND (f.branchId IS NULL OR f.branchId = '' OR f.branchId = ?)";
            $p[] = $active;
        } elseif (!$tenantWide) {
            $allowed = getScopedBranchIds($c->user, $c->db);
            if (is_array($allowed)) {
                $allowed = array_values(array_filter(array_map('strval', $allowed), static fn($b) => $b !== '' && $b !== 'all'));
                $ph = $allowed ? implode(',', array_fill(0, count($allowed), '?')) : "''";
                $where .= " AND (f.branchId IS NULL OR f.branchId = '' OR f.branchId IN ({$ph}))";
                array_push($p, ...$allowed);
            }
        }
    }
    $where .= ' AND ' . $c->match(['s.responderName', 's.responderEmail', 'f.title', 's.id'], $p);
    $order = $c->rank('s.id', 's.responderName', $p);
    [$rows, $more] = $c->page("SELECT s.id, s.formId, s.responderName, s.responderEmail, s.status, s.createdAt, f.title, f.branchId FROM dynamic_form_submissions s JOIN dynamic_forms f ON f.id = s.formId WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)(($r['responderName'] ?? '') ?: 'Anonymous response'), 'identifier' => (string)($r['title'] ?? ''),
        'branch' => $c->branch($r['branchId'] ?? ''), 'meta' => array_values(array_filter([substr((string)($r['createdAt'] ?? ''), 0, 10)])),
        'status' => (string)($r['status'] ?? ''), 'open' => ['kind' => 'form', 'formId' => (string)$r['formId'], 'id' => (string)$r['id']]], $rows), $more];
}

function oxyfitSearchOrganisations(OxyfitSearchContext $c): array {
    $p = [];
    $where = $c->match(['name', 'code', 'email', 'domain'], $p, ['phone']);
    $order = $c->rank('code', 'name', $p);
    [$rows, $more] = $c->page("SELECT id, name, code, plan, status, businessCategory FROM institutions WHERE {$where} ORDER BY {$order}", $p);
    return [array_map(static fn($r) => ['id' => (string)$r['id'], 'title' => (string)$r['name'], 'identifier' => (string)($r['code'] ?? ''),
        'branch' => '', 'meta' => array_values(array_filter([ucwords(str_replace('_', ' ', (string)($r['businessCategory'] ?? ''))), ucfirst((string)($r['plan'] ?? ''))])),
        'status' => (string)($r['status'] ?? 'active'), 'open' => ['kind' => 'admin', 'sec' => 'branches']], $rows), $more];
}

/**
 * Runs the search. $types limits the record types (unavailable types are skipped silently, so a crafted
 * request can only narrow results). Returns groups in a fixed order.
 */
function oxyfitGlobalSearch(PDO $db, array $user, string $q, array $types = [], int $limit = 5, int $offset = 0): array {
    $q = trim(preg_replace('/\s+/', ' ', $q) ?? '');
    if (mb_strlen($q) > OXYFIT_SEARCH_MAX_LENGTH) $q = mb_substr($q, 0, OXYFIT_SEARCH_MAX_LENGTH);
    $started = microtime(true);
    $out = ['query' => $q, 'groups' => [], 'available' => []];
    $c = new OxyfitSearchContext($db, $user, $q, max(1, min(25, $limit)), max(0, min(500, $offset)));
    $want = $types ? array_values(array_intersect(OXYFIT_SEARCH_TYPES, $types)) : OXYFIT_SEARCH_TYPES;
    foreach (OXYFIT_SEARCH_TYPES as $type) {
        [$ok, $label] = oxyfitSearchTypeMeta($c, $type);
        if (!$ok) continue;
        $out['available'][] = ['type' => $type, 'label' => $label];
        if (mb_strlen($q) < OXYFIT_SEARCH_MIN_LENGTH || !in_array($type, $want, true)) continue;
        $fn = 'oxyfitSearch' . ucfirst($type);
        try {
            [$items, $more] = $fn($c);
        } catch (Throwable $e) {
            error_log('[Global search] ' . $type . ': ' . $e->getMessage());
            $out['groups'][] = ['type' => $type, 'label' => $label, 'items' => [], 'more' => false, 'error' => true];
            continue;
        }
        if ($items) $out['groups'][] = ['type' => $type, 'label' => $label, 'items' => $items, 'more' => $more];
    }
    $out['tookMs'] = (int)round((microtime(true) - $started) * 1000);
    return $out;
}
