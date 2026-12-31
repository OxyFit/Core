<?php
// OxyFit - Data export centre.
//
// Every dataset is an explicit whitelist of columns (no SELECT *), so credentials,
// tokens, gateway payloads and other secrets can never be exported. Scope is always
// the requesting user's tenant + permitted branches (buildScopeWhere), re-checked when
// a queued job runs. Files live under backups/exports (web access denied), expire after
// EXPORT_TTL_DAYS and can only be downloaded by the user who requested them.

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../auth.php';

const OXYFIT_EXPORT_MAX_ROWS = 100000;
const OXYFIT_EXPORT_INLINE_ROWS = 5000;
const OXYFIT_EXPORT_PDF_MAX_ROWS = 2000;
const OXYFIT_EXPORT_TTL_DAYS = 7;
const OXYFIT_EXPORT_FORMATS = ['csv', 'xlsx', 'json', 'pdf'];

function oxyfitExportDir(): string {
    return dirname(__DIR__, 2) . '/backups/exports';
}

/**
 * Dataset registry. fields: key => [label, SQL expression]. perms: any one grants access.
 * date/branch/status: SQL columns used by the common filters.
 */
function oxyfitExportDatasets(): array {
    return [
        'members' => ['label' => 'Members', 'from' => 'students t', 'perms' => [['students', 'export'], ['members', 'export']], 'date' => 't.joinDate', 'branch' => 'branchId', 'status' => 't.accountStatus', 'statuses' => ['active', 'inactive', 'suspended'],
            'fields' => ['studentId' => ['Member ID', 't.studentId'], 'name' => ['Name', 't.name'], 'gender' => ['Gender', 't.gender'], 'dob' => ['Date of birth', 't.dob'], 'phone' => ['Phone', 't.phone'], 'email' => ['Email', 't.email'], 'branchId' => ['Branch', 't.branchId'], 'joinDate' => ['Joined', 't.joinDate'], 'membershipPlan' => ['Plan', 't.membershipPlan'], 'membershipStatus' => ['Membership status', 't.membershipStatus'], 'membershipExpiresAt' => ['Expires', 't.membershipExpiresAt'], 'monthlyFee' => ['Monthly fee', 't.monthlyFee'], 'dueAmount' => ['Due', 't.dueAmount'], 'accountStatus' => ['Account status', 't.accountStatus'], 'city' => ['City', 't.city'], 'referredByName' => ['Referred by', 't.referredByName'], 'salespersonName' => ['Salesperson', 't.salespersonName']],
            'default' => ['studentId', 'name', 'phone', 'email', 'branchId', 'joinDate', 'membershipPlan', 'membershipExpiresAt', 'accountStatus']],
        'leads' => ['label' => 'Leads', 'from' => 'enquiries t', 'perms' => [['enquiries', 'export']], 'date' => 't.createdAt', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['new', 'contacted', 'qualified', 'trial', 'negotiation', 'converted', 'lost'],
            'fields' => ['leadCode' => ['Lead code', 'COALESCE(t.leadCode, t.enquiryId)'], 'name' => ['Name', 't.name'], 'phone' => ['Phone', 't.phone'], 'email' => ['Email', 't.email'], 'source' => ['Source', 't.source'], 'interest' => ['Interest', 't.interest'], 'status' => ['Status', 't.status'], 'stage' => ['Stage', 't.stage'], 'priority' => ['Priority', 't.priority'], 'owner' => ['Owner', 't.currentOwnerName'], 'campaign' => ['Campaign', 't.campaign'], 'estimatedValue' => ['Estimated value', 't.estimatedValue'], 'score' => ['Score', 't.score'], 'branchId' => ['Branch', 't.branchId'], 'nextFollowUpAt' => ['Next follow-up', 't.nextFollowUpAt'], 'createdAt' => ['Created', 't.createdAt'], 'convertedAt' => ['Converted', 't.convertedAt'], 'lostReason' => ['Lost reason', 't.lostReason']],
            'default' => ['leadCode', 'name', 'phone', 'source', 'status', 'owner', 'branchId', 'createdAt']],
        'crm_followups' => ['label' => 'CRM follow-ups', 'from' => 'crm_followups t LEFT JOIN enquiries e ON e.id = t.enquiryId', 'perms' => [['enquiries', 'export']], 'date' => 't.dueAt', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['pending', 'completed', 'cancelled'],
            'fields' => ['lead' => ['Lead', 'e.name'], 'leadCode' => ['Lead code', 'COALESCE(e.leadCode, e.enquiryId)'], 'dueAt' => ['Due', 't.dueAt'], 'status' => ['Status', 't.status'], 'priority' => ['Priority', 't.priority'], 'channel' => ['Channel', 't.channel'], 'assignedName' => ['Assigned to', 'COALESCE(t.assignedName, t.ownerName)'], 'notes' => ['Notes', 't.notes'], 'outcome' => ['Outcome', 't.outcome'], 'completedAt' => ['Completed', 't.completedAt'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['lead', 'dueAt', 'status', 'priority', 'assignedName', 'outcome']],
        'sales' => ['label' => 'Sales conversions', 'from' => 'crm_conversions t LEFT JOIN enquiries e ON e.id = t.enquiryId', 'perms' => [['enquiries', 'export']], 'date' => 't.convertedAt', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['active', 'reversed'],
            'fields' => ['lead' => ['Lead', 'e.name'], 'convertedAt' => ['Converted', 't.convertedAt'], 'originalOwnerName' => ['Original owner', 't.originalOwnerName'], 'closerName' => ['Closed by', 't.closerName'], 'conversionValue' => ['Value', 't.conversionValue'], 'status' => ['Status', 't.status'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['lead', 'convertedAt', 'originalOwnerName', 'closerName', 'conversionValue', 'status']],
        'commissions' => ['label' => 'Sales commissions', 'from' => 'crm_conversions t LEFT JOIN enquiries e ON e.id = t.enquiryId', 'perms' => [['financials', 'export']], 'date' => 't.convertedAt', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['active', 'reversed'],
            'fields' => ['lead' => ['Lead', 'e.name'], 'convertedAt' => ['Converted', 't.convertedAt'], 'closerName' => ['Closed by', 't.closerName'], 'originalOwnerName' => ['Original owner', 't.originalOwnerName'], 'conversionValue' => ['Value', 't.conversionValue'], 'commissionTotal' => ['Commission total', 't.commissionTotal'], 'commissionJson' => ['Commission split', 't.commissionJson'], 'status' => ['Status', 't.status']],
            'default' => ['lead', 'convertedAt', 'closerName', 'conversionValue', 'commissionTotal', 'status']],
        'memberships' => ['label' => 'Membership changes', 'from' => 'membership_events t LEFT JOIN students s ON s.id = t.studentId', 'perms' => [['students', 'export'], ['members', 'export']], 'date' => 't.createdAt', 'branch' => 'branchId', 'status' => 't.action', 'statuses' => ['purchased', 'renewed', 'upgraded', 'downgraded', 'frozen', 'unfrozen', 'cancelled', 'reactivated'],
            'fields' => ['member' => ['Member', 's.name'], 'memberId' => ['Member ID', 's.studentId'], 'action' => ['Action', 't.action'], 'fromPlan' => ['From plan', 't.fromPlan'], 'toPlan' => ['To plan', 't.toPlan'], 'fromExpiresAt' => ['Previous expiry', 't.fromExpiresAt'], 'toExpiresAt' => ['New expiry', 't.toExpiresAt'], 'amount' => ['Amount', 't.amount'], 'reason' => ['Reason', 't.reason'], 'sourceRef' => ['Reference', 't.sourceRef'], 'actorName' => ['By', 't.actorName'], 'createdAt' => ['When', 't.createdAt']],
            'default' => ['member', 'memberId', 'action', 'toPlan', 'toExpiresAt', 'amount', 'createdAt']],
        'attendance' => ['label' => 'Attendance', 'from' => 'attendance t', 'perms' => [['attendance', 'export']], 'date' => 't.date', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['present', 'absent', 'late', 'leave'],
            'fields' => ['date' => ['Date', 't.date'], 'studentId' => ['Member ID', 't.studentId'], 'studentName' => ['Member', 't.studentName'], 'status' => ['Status', 't.status'], 'time' => ['Time', 't.time'], 'checkOutAt' => ['Checked out', 't.checkOutAt'], 'accessMethod' => ['Method', 't.accessMethod'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['date', 'studentId', 'studentName', 'status', 'time', 'branchId']],
        'trainers' => ['label' => 'Trainers & staff', 'from' => 'users t', 'perms' => [['users', 'export'], ['reports', 'export']], 'date' => 't.joiningDate', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['active', 'inactive'], 'where' => "LOWER(t.role) NOT IN ('root','super_admin','member','student','candidate')",
            'fields' => ['staffId' => ['Staff ID', 't.staffId'], 'name' => ['Name', 't.name'], 'role' => ['Role', 't.role'], 'designation' => ['Designation', 't.designation'], 'department' => ['Department', 't.department'], 'phone' => ['Phone', 't.phone'], 'email' => ['Email', 't.email'], 'branchId' => ['Branch', 't.branchId'], 'joiningDate' => ['Joined', 't.joiningDate'], 'status' => ['Status', 't.status'], 'lastLoginAt' => ['Last login', 't.lastLoginAt']],
            'default' => ['staffId', 'name', 'role', 'designation', 'branchId', 'status']],
        'pt_sessions' => ['label' => 'PT sessions', 'from' => 'pt_sessions t LEFT JOIN students s ON s.institutionId = t.institutionId AND (s.studentId = t.memberId OR s.id = t.memberId) LEFT JOIN users u ON u.id = t.trainerId', 'perms' => [['pt', 'manage'], ['reports', 'export']], 'date' => 't.sessionDate', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['scheduled', 'confirmed', 'completed', 'cancelled', 'missed', 'disputed'],
            'fields' => ['sessionDate' => ['Date', 't.sessionDate'], 'startTime' => ['Start', 't.startTime'], 'member' => ['Member', 's.name'], 'memberId' => ['Member ID', 't.memberId'], 'trainer' => ['Trainer', 'u.name'], 'status' => ['Status', 't.status'], 'confirmationStatus' => ['Confirmation', 't.confirmationStatus'], 'trainerOutcome' => ['Outcome', 't.trainerOutcome'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['sessionDate', 'startTime', 'member', 'trainer', 'status', 'confirmationStatus']],
        'invoices' => ['label' => 'Customer invoices', 'from' => 'customer_invoices t', 'perms' => [['customer_invoices', 'export'], ['financials', 'export']], 'date' => 't.invoiceDate', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['draft', 'issued', 'paid', 'partially_paid', 'cancelled'],
            'fields' => ['invoiceNo' => ['Invoice no', 't.invoiceNo'], 'invoiceDate' => ['Date', 't.invoiceDate'], 'customerName' => ['Customer', 't.customerName'], 'customerGstin' => ['Customer GSTIN', 't.customerGstin'], 'subtotal' => ['Subtotal', 't.subtotal'], 'discountAmount' => ['Discount', 't.discountAmount'], 'taxAmount' => ['Tax', 't.taxAmount'], 'cgstAmount' => ['CGST', 't.cgstAmount'], 'sgstAmount' => ['SGST', 't.sgstAmount'], 'igstAmount' => ['IGST', 't.igstAmount'], 'total' => ['Total', 't.total'], 'paidAmount' => ['Paid', 't.paidAmount'], 'balance' => ['Balance', 't.balance'], 'status' => ['Status', 't.status'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['invoiceNo', 'invoiceDate', 'customerName', 'taxAmount', 'total', 'paidAmount', 'balance', 'status']],
        'pt_invoices' => ['label' => 'PT invoices', 'from' => 'pt_client_invoices t', 'perms' => [['pt_finance', 'export'], ['financials', 'export']], 'date' => 't.issueDate', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['issued', 'paid', 'partially_paid', 'cancelled'],
            'fields' => ['invoiceNo' => ['Invoice no', 't.invoiceNo'], 'issueDate' => ['Date', 't.issueDate'], 'clientName' => ['Client', 't.clientName'], 'memberId' => ['Member ID', 't.memberId'], 'subtotal' => ['Subtotal', 't.subtotal'], 'discount' => ['Discount', 't.discount'], 'taxAmount' => ['Tax', 't.taxAmount'], 'total' => ['Total', 't.total'], 'paidAmount' => ['Paid', 't.paidAmount'], 'balance' => ['Balance', 't.balance'], 'status' => ['Status', 't.status'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['invoiceNo', 'issueDate', 'clientName', 'total', 'paidAmount', 'balance', 'status']],
        'payments' => ['label' => 'Payments (receipts)', 'from' => 'financials t', 'perms' => [['financials', 'export']], 'date' => 't.date', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['PAID', 'PENDING', 'REFUNDED'],
            'fields' => ['invoiceId' => ['Receipt no', 't.invoiceId'], 'date' => ['Date', 't.date'], 'studentId' => ['Member ID', 't.studentId'], 'studentName' => ['Member', 't.studentName'], 'feeType' => ['Fee type', 't.feeType'], 'category' => ['Category', 't.category'], 'origAmount' => ['Amount', 't.origAmount'], 'discount' => ['Discount', 't.discount'], 'taxAmount' => ['Tax', 't.taxAmount'], 'finalPaid' => ['Paid', 't.finalPaid'], 'paymentMethod' => ['Method', 't.paymentMethod'], 'transactionRef' => ['Transaction ref', 't.transactionRef'], 'status' => ['Status', 't.status'], 'verificationStatus' => ['Verification', 't.verificationStatus'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['invoiceId', 'date', 'studentName', 'category', 'finalPaid', 'paymentMethod', 'status']],
        'refunds' => ['label' => 'Refunds', 'from' => 'payment_refunds t', 'perms' => [['financials', 'refund'], ['financials', 'export']], 'date' => 't.createdAt', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['requested', 'approved', 'processing', 'completed', 'rejected', 'failed'],
            'fields' => ['createdAt' => ['Requested', 't.createdAt'], 'studentName' => ['Member', 't.studentName'], 'amount' => ['Amount', 't.amount'], 'method' => ['Method', 't.method'], 'provider' => ['Provider', 't.provider'], 'status' => ['Status', 't.status'], 'reason' => ['Reason', 't.reason'], 'requestedByName' => ['Requested by', 't.requestedByName'], 'decidedByName' => ['Decided by', 't.decidedByName'], 'providerRefundId' => ['Provider refund ID', 't.providerRefundId'], 'completedAt' => ['Completed', 't.completedAt'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['createdAt', 'studentName', 'amount', 'method', 'status', 'decidedByName']],
        'expenses' => ['label' => 'Expenses', 'from' => 'expenses t', 'perms' => [['expenses', 'export']], 'date' => 't.date', 'branch' => 'branchId', 'status' => 't.approvalStatus', 'statuses' => ['approved', 'pending', 'rejected'],
            'fields' => ['expenseId' => ['Expense ID', 't.expenseId'], 'date' => ['Date', 't.date'], 'category' => ['Category', 't.category'], 'vendor' => ['Vendor', 't.vendor'], 'description' => ['Description', 't.description'], 'amount' => ['Amount', 't.amount'], 'approvalStatus' => ['Approval', 't.approvalStatus'], 'status' => ['Status', 't.status'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['expenseId', 'date', 'category', 'vendor', 'amount', 'approvalStatus']],
        'payroll' => ['label' => 'Payroll', 'from' => 'payroll_items t LEFT JOIN payroll_periods p ON p.id = t.periodId', 'perms' => [['payroll', 'export']], 'date' => 'p.startDate', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['draft', 'calculated', 'approved', 'paid'],
            'fields' => ['month' => ['Month', 'p.month'], 'employeeCode' => ['Employee code', 't.employeeCode'], 'employeeName' => ['Employee', 't.employeeName'], 'baseSalary' => ['Base salary', 't.baseSalary'], 'grossEarnings' => ['Gross', 't.grossEarnings'], 'totalDeductions' => ['Deductions', 't.totalDeductions'], 'netPay' => ['Net pay', 't.netPay'], 'attendanceDays' => ['Days', 't.attendanceDays'], 'lopDays' => ['LOP days', 't.lopDays'], 'status' => ['Status', 't.status'], 'paidAt' => ['Paid', 't.paidAt'], 'payslipNo' => ['Payslip no', 't.payslipNo'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['month', 'employeeCode', 'employeeName', 'grossEarnings', 'totalDeductions', 'netPay', 'status']],
        'inventory' => ['label' => 'Inventory stock', 'from' => 'inventory_stock t JOIN inventory_products p ON p.id = t.productId', 'perms' => [['inventory', 'export']], 'date' => null, 'branch' => 'branchId', 'status' => 'p.status', 'statuses' => ['active', 'inactive'],
            'fields' => ['sku' => ['SKU', 'p.sku'], 'name' => ['Product', 'p.name'], 'category' => ['Category', 'p.category'], 'branchId' => ['Branch', 't.branchId'], 'quantity' => ['Quantity', 't.quantity'], 'unit' => ['Unit', 'p.unit'], 'reorderLevel' => ['Reorder level', 'p.reorderLevel'], 'costPrice' => ['Cost price', 'p.costPrice'], 'salePrice' => ['Sale price', 'p.salePrice'], 'stockValue' => ['Stock value', 'ROUND(t.quantity * p.costPrice, 2)']],
            'default' => ['sku', 'name', 'category', 'branchId', 'quantity', 'reorderLevel', 'stockValue']],
        'inventory_movements' => ['label' => 'Stock movements', 'from' => 'inventory_movements t LEFT JOIN inventory_products p ON p.id = t.productId', 'perms' => [['inventory', 'export']], 'date' => 't.createdAt', 'branch' => 'branchId', 'status' => 't.movementType', 'statuses' => ['opening', 'purchase', 'purchase_return', 'sale', 'sale_void', 'transfer_in', 'transfer_out', 'adjustment', 'damage', 'count'],
            'fields' => ['createdAt' => ['When', 't.createdAt'], 'sku' => ['SKU', 'p.sku'], 'product' => ['Product', 'p.name'], 'movementType' => ['Type', 't.movementType'], 'quantity' => ['Quantity', 't.quantity'], 'balanceAfter' => ['Balance after', 't.balanceAfter'], 'unitCost' => ['Unit cost', 't.unitCost'], 'note' => ['Note', 't.note'], 'actorName' => ['By', 't.actorName'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['createdAt', 'sku', 'product', 'movementType', 'quantity', 'balanceAfter', 'actorName']],
        'support_tickets' => ['label' => 'Support tickets', 'from' => 'support_tickets t', 'perms' => [['support', 'manage']], 'date' => 't.createdAt', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['open', 'in_progress', 'resolved', 'closed'],
            'fields' => ['ticketId' => ['Ticket', 't.ticketId'], 'createdAt' => ['Opened', 't.createdAt'], 'requesterName' => ['Requester', 't.requesterName'], 'category' => ['Category', 't.category'], 'subject' => ['Subject', 't.subject'], 'priority' => ['Priority', 't.priority'], 'status' => ['Status', 't.status'], 'assignedTo' => ['Assigned to', 't.assignedTo'], 'resolvedAt' => ['Resolved', 't.resolvedAt'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['ticketId', 'createdAt', 'requesterName', 'subject', 'priority', 'status']],
        'audit_logs' => ['label' => 'Audit logs', 'from' => 'audit_logs t', 'perms' => 'audit', 'date' => 't.createdAt', 'branch' => 'branchId', 'status' => 't.status', 'statuses' => ['success', 'failure', 'pending'],
            'fields' => ['createdAt' => ['When (UTC)', 't.createdAt'], 'actorUsername' => ['Actor', 't.actorUsername'], 'actorRole' => ['Role', 't.actorRole'], 'module' => ['Module', 't.module'], 'action' => ['Action', 't.action'], 'entityType' => ['Target type', 't.entityType'], 'entityId' => ['Target', 't.entityId'], 'summary' => ['Summary', 't.summary'], 'status' => ['Result', 't.status'], 'ipAddress' => ['IP', 't.ipAddress'], 'requestId' => ['Request ID', 't.requestId'], 'branchId' => ['Branch', 't.branchId']],
            'default' => ['createdAt', 'actorUsername', 'module', 'action', 'entityId', 'summary', 'status']],
    ];
}

function oxyfitExportCanAccess(array $user, array $ds, string $format = 'csv'): bool {
    if ($format === 'json' && !(isRootUser($user) || isTenantAdmin($user))) return false;
    if ($ds['perms'] === 'audit') {
        return function_exists('oxyfitAuditCanAccess') ? oxyfitAuditCanAccess($user, 'export') : (isRootUser($user) || isTenantAdmin($user));
    }
    if (isRootUser($user) || isTenantAdmin($user)) return true;
    foreach ($ds['perms'] as $p) {
        if (hasPermission($user, $p[0], $p[1])) return true;
    }
    return false;
}

function oxyfitExportAvailable(array $user): array {
    $out = [];
    foreach (oxyfitExportDatasets() as $key => $ds) {
        if (!oxyfitExportCanAccess($user, $ds)) continue;
        $out[] = ['key' => $key, 'label' => $ds['label'], 'hasDate' => !empty($ds['date']), 'statuses' => $ds['statuses'], 'default' => $ds['default'],
            'fields' => array_map(fn($k, $f) => ['key' => $k, 'label' => $f[0]], array_keys($ds['fields']), $ds['fields'])];
    }
    return $out;
}

/** Validate a request and return the normalised spec. */
function oxyfitExportSpec(array $user, array $in): array {
    $datasets = oxyfitExportDatasets();
    $key = (string)($in['dataset'] ?? '');
    if (!isset($datasets[$key])) throw new InvalidArgumentException('Choose a dataset to export.');
    $ds = $datasets[$key];
    $format = strtolower((string)($in['format'] ?? 'csv'));
    if (!in_array($format, OXYFIT_EXPORT_FORMATS, true)) throw new InvalidArgumentException('Format must be CSV, XLSX, JSON or PDF.');
    if (!oxyfitExportCanAccess($user, $ds, $format)) {
        throw new RuntimeException($format === 'json' ? '403 Forbidden. JSON exports are limited to administrators.' : '403 Forbidden. You do not have export access to ' . $ds['label'] . '.');
    }
    $fields = array_values(array_intersect(array_map('strval', (array)($in['fields'] ?? [])), array_keys($ds['fields'])));
    if (!$fields) $fields = $ds['default'];
    if ($format === 'pdf' && count($fields) > 8) throw new InvalidArgumentException('PDF exports can include at most 8 columns. Use CSV or XLSX for more.');
    $from = trim((string)($in['from'] ?? ''));
    $to = trim((string)($in['to'] ?? ''));
    if ($from !== '' && !oxyfitIsValidYmdDate($from)) throw new InvalidArgumentException('Invalid start date.');
    if ($to !== '' && !oxyfitIsValidYmdDate($to)) throw new InvalidArgumentException('Invalid end date.');
    if ($from !== '' && $to !== '' && $from > $to) throw new InvalidArgumentException('Start date must be before the end date.');
    $status = trim((string)($in['status'] ?? ''));
    if ($status !== '' && !in_array($status, $ds['statuses'], true)) throw new InvalidArgumentException('Choose a valid status filter.');
    $branch = trim((string)($in['branchId'] ?? 'all')) ?: 'all';
    if ($branch !== 'all') {
        $err = getBranchAccessError($user, $branch, (string)($user['institutionId'] ?? 'inst_default'));
        if ($err !== null) throw new RuntimeException($err);
    }
    return ['dataset' => $key, 'format' => $format, 'fields' => $fields, 'filters' => ['from' => $from, 'to' => $to, 'status' => $status, 'branchId' => $branch]];
}

function oxyfitExportQuery(array $user, array $spec): array {
    $ds = oxyfitExportDatasets()[$spec['dataset']];
    $params = [];
    $where = buildScopeWhere($user, 't', $params, $spec['filters']['branchId'], $ds['branch']);
    if ($spec['dataset'] === 'audit_logs') $where .= visibleLogsWhere($user, 't');
    if (preg_match('/^([A-Za-z0-9_]+)\s+t\b/', (string)$ds['from'], $fromTable)) $where .= oxyfitExcludeDemoSql($fromTable[1], 't');
    if (!empty($ds['where'])) $where .= ' AND ' . $ds['where'];
    $f = $spec['filters'];
    if (!empty($ds['date'])) {
        if ($f['from'] !== '') { $where .= " AND {$ds['date']} >= ?"; $params[] = $f['from']; }
        if ($f['to'] !== '') { $where .= " AND {$ds['date']} < ?"; $params[] = date('Y-m-d', strtotime($f['to'] . ' +1 day')); }
    }
    if ($f['status'] !== '' && !empty($ds['status'])) { $where .= " AND {$ds['status']} = ?"; $params[] = $f['status']; }
    $select = implode(', ', array_map(fn($k) => $ds['fields'][$k][1] . ' AS ' . $k, $spec['fields']));
    $order = !empty($ds['date']) ? " ORDER BY {$ds['date']} DESC" : '';
    return ['select' => "SELECT {$select} FROM {$ds['from']} WHERE {$where}{$order}", 'count' => "SELECT COUNT(*) FROM {$ds['from']} WHERE {$where}", 'params' => $params,
        'headers' => array_map(fn($k) => $ds['fields'][$k][0], $spec['fields']), 'label' => $ds['label']];
}

/** Create an export job. Small exports are generated immediately; large ones are queued. */
function oxyfitExportRequest(PDO $db, array $user, array $in): array {
    $spec = oxyfitExportSpec($user, $in);
    $q = oxyfitExportQuery($user, $spec);
    $cnt = $db->prepare($q['count']);
    $cnt->execute($q['params']);
    $rows = (int)$cnt->fetchColumn();
    if ($rows > OXYFIT_EXPORT_MAX_ROWS) throw new InvalidArgumentException('This export has ' . number_format($rows) . ' rows. Narrow the date range or filters to ' . number_format(OXYFIT_EXPORT_MAX_ROWS) . ' rows or fewer.');
    if ($spec['format'] === 'pdf' && $rows > OXYFIT_EXPORT_PDF_MAX_ROWS) throw new InvalidArgumentException('PDF exports are limited to ' . number_format(OXYFIT_EXPORT_PDF_MAX_ROWS) . ' rows. Use CSV or XLSX for larger exports.');
    $recent = $db->prepare("SELECT COUNT(*) FROM data_export_jobs WHERE institutionId = ? AND userId = ? AND status IN ('queued','processing')");
    $recent->execute([$user['institutionId'] ?? 'inst_default', $user['id']]);
    if ((int)$recent->fetchColumn() >= 3) throw new InvalidArgumentException('You already have 3 exports in progress. Wait for them to finish.');
    $id = generateUuid('dex');
    $now = date('c');
    $db->prepare("INSERT INTO data_export_jobs (id, institutionId, branchId, userId, userName, dataset, format, fieldsJson, filtersJson, status, rowCount, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'queued', ?, ?)")
        ->execute([$id, $user['institutionId'] ?? 'inst_default', $spec['filters']['branchId'], $user['id'], $user['name'] ?? ($user['username'] ?? ''), $spec['dataset'], $spec['format'], json_encode($spec['fields']), json_encode($spec['filters']), $rows, $now]);
    logAudit('exports', 'data_export_requested', 'data_export', $id, "Requested {$q['label']} export ({$spec['format']}, {$rows} rows).", ['dataset' => $spec['dataset'], 'format' => $spec['format'], 'filters' => $spec['filters'], 'fields' => $spec['fields']], $user);
    if ($rows <= OXYFIT_EXPORT_INLINE_ROWS) {
        oxyfitExportRun($db, $id);
    } else {
        require_once __DIR__ . '/queue.php';
        enqueueJob($db, 'export', ['exportJobId' => $id], $user['institutionId'] ?? 'inst_default', $user['branchId'] ?? 'HQ', 2);
    }
    return oxyfitExportJob($db, $user, $id);
}

/** Generate the file for a job. Re-loads the requester and re-checks access before reading data. */
function oxyfitExportRun(PDO $db, string $jobId): array {
    $stmt = $db->prepare("SELECT * FROM data_export_jobs WHERE id = ?");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$job) return ['success' => false, 'error' => 'Export job not found.'];
    $claim = $db->prepare("UPDATE data_export_jobs SET status = 'processing', startedAt = ? WHERE id = ? AND status = 'queued'");
    $claim->execute([date('c'), $jobId]);
    if ($claim->rowCount() !== 1) return ['success' => false, 'error' => 'Export job is not queued.'];
    $fail = function (string $msg) use ($db, $jobId) {
        $db->prepare("UPDATE data_export_jobs SET status = 'failed', error = ?, completedAt = ? WHERE id = ?")->execute([substr($msg, 0, 500), date('c'), $jobId]);
        return ['success' => false, 'error' => $msg];
    };
    try {
        $u = $db->prepare("SELECT * FROM users WHERE id = ? AND institutionId = ?");
        $u->execute([$job['userId'], $job['institutionId']]);
        $row = $u->fetch(PDO::FETCH_ASSOC);
        if (!$row || strtolower((string)($row['status'] ?? 'active')) !== 'active') return $fail('The requesting account is no longer active.');
        $user = sanitizeUserDto($row, $db);
        $filters = json_decode((string)$job['filtersJson'], true) ?: [];
        $spec = oxyfitExportSpec($user, ['dataset' => $job['dataset'], 'format' => $job['format'], 'fields' => json_decode((string)$job['fieldsJson'], true) ?: []] + $filters);
        $q = oxyfitExportQuery($user, $spec);
        $sel = $db->prepare($q['select'] . ' LIMIT ' . (OXYFIT_EXPORT_MAX_ROWS + 1));
        $sel->execute($q['params']);
        $dir = oxyfitExportDir() . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$job['institutionId']);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return $fail('Export storage is not writable.');
        $ext = $spec['format'];
        $path = $dir . '/' . $jobId . '.' . $ext;
        $count = oxyfitExportWrite($sel, $path, $spec, $q, $job);
        if ($count > OXYFIT_EXPORT_MAX_ROWS) { @unlink($path); return $fail('Too many rows; narrow the filters.'); }
        $fileName = $spec['dataset'] . '_' . date('Ymd_His') . '.' . $ext;
        $db->prepare("UPDATE data_export_jobs SET status = 'completed', rowCount = ?, fileName = ?, filePath = ?, fileSize = ?, sha256 = ?, expiresAt = ?, completedAt = ? WHERE id = ?")
            ->execute([$count, $fileName, $path, filesize($path) ?: 0, hash_file('sha256', $path), date('c', time() + OXYFIT_EXPORT_TTL_DAYS * 86400), date('c'), $jobId]);
        return ['success' => true, 'rows' => $count];
    } catch (Throwable $e) {
        error_log('[Export] ' . $jobId . ': ' . $e->getMessage());
        return $fail(function_exists('oxyfitPublicErrorMessage') ? oxyfitPublicErrorMessage($e) : 'Export failed.');
    }
}

function oxyfitExportWrite(PDOStatement $sel, string $path, array $spec, array $q, array $job): int {
    $count = 0;
    if ($spec['format'] === 'csv') {
        $fh = fopen($path, 'w');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_map('sanitizeCsvCell', $q['headers']), ',', '"', '');
        while ($r = $sel->fetch(PDO::FETCH_NUM)) {
            fputcsv($fh, array_map('sanitizeCsvCell', $r), ',', '"', '');
            $count++;
        }
        fclose($fh);
        return $count;
    }
    if ($spec['format'] === 'json') {
        $fh = fopen($path, 'w');
        fwrite($fh, '{"dataset":' . json_encode($spec['dataset']) . ',"generatedAt":' . json_encode(gmdate('c')) . ',"filters":' . json_encode($spec['filters']) . ',"rows":[');
        while ($r = $sel->fetch(PDO::FETCH_ASSOC)) {
            fwrite($fh, ($count ? ',' : '') . json_encode($r, JSON_UNESCAPED_UNICODE));
            $count++;
        }
        fwrite($fh, ']}');
        fclose($fh);
        return $count;
    }
    if ($spec['format'] === 'xlsx') {
        $tmp = $path . '.sheet';
        $fh = fopen($tmp, 'w');
        $count = oxyfitXlsxWriteSheet($fh, $q['headers'], function () use ($sel) { return $sel->fetch(PDO::FETCH_NUM); });
        fclose($fh);
        oxyfitXlsxPackage($path, $tmp, substr($q['label'], 0, 31));
        @unlink($tmp);
        return $count;
    }
    // PDF
    require_once __DIR__ . '/pdf.php';
    $rows = [];
    while ($r = $sel->fetch(PDO::FETCH_NUM)) {
        $rows[] = array_map(fn($v) => mb_strimwidth((string)($v ?? ''), 0, 40, '…'), $r);
        $count++;
    }
    $f = $spec['filters'];
    $meta = [['Generated (UTC)', gmdate('Y-m-d H:i')], ['Rows', (string)$count], ['Branch', $f['branchId'] === 'all' ? 'All permitted branches' : $f['branchId']]];
    if ($f['from'] !== '' || $f['to'] !== '') $meta[] = ['Period', ($f['from'] ?: '…') . ' to ' . ($f['to'] ?: '…')];
    if ($f['status'] !== '') $meta[] = ['Status', $f['status']];
    $pdf = oxyfitGenerateBrandedDocumentPdf(['title' => $q['label'] . ' export', 'docNoLabel' => 'Export', 'docNo' => substr((string)$job['id'], -10), 'meta' => $meta, 'sectionTitle' => $q['label'], 'headers' => $q['headers'], 'rows' => $rows, 'footerLines' => ['Requested by ' . ($job['userName'] ?: 'user') . '. Contains personal data: handle according to your privacy policy.']]);
    file_put_contents($path, $pdf);
    return $count;
}

function oxyfitXlsxCol(int $i): string {
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}

function oxyfitXlsxCell(int $col, int $row, $v): string {
    $ref = oxyfitXlsxCol($col) . $row;
    if ($v === null || $v === '') return '';
    if (is_numeric($v) && !preg_match('/^(0\d|\+)/', (string)$v) && strlen((string)$v) < 16) return '<c r="' . $ref . '"><v>' . (0 + $v) . '</v></c>';
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v);
    return '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>';
}

/** Stream worksheet XML; values are inline strings or numbers (never formulas). */
function oxyfitXlsxWriteSheet($fh, array $headers, callable $next): int {
    fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n" . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData>');
    $line = '<row r="1">';
    foreach ($headers as $i => $h) $line .= str_replace('<c ', '<c s="1" ', oxyfitXlsxCell($i, 1, (string)$h));
    fwrite($fh, $line . '</row>');
    $n = 0;
    while (($r = $next()) !== false && $r !== null) {
        $n++;
        $line = '<row r="' . ($n + 1) . '">';
        foreach (array_values($r) as $i => $v) $line .= oxyfitXlsxCell($i, $n + 1, $v);
        fwrite($fh, $line . '</row>');
    }
    fwrite($fh, '</sheetData></worksheet>');
    return $n;
}

function oxyfitXlsxPackage(string $path, string $sheetFile, string $sheetName): void {
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the XLSX file.');
    $name = htmlspecialchars(preg_replace('#[\\\\/?*\[\]:]#', ' ', $sheetName) ?: 'Export', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>');
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>' . $name . '</dc:title><dc:creator>OxyFit</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $name . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf fontId="0"/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>');
    $zip->addFile($sheetFile, 'xl/worksheets/sheet1.xml');
    $zip->close();
}

function oxyfitExportPublic(array $j): array {
    unset($j['filePath'], $j['sha256']);
    $j['fields'] = json_decode((string)($j['fieldsJson'] ?? ''), true) ?: [];
    $j['filters'] = json_decode((string)($j['filtersJson'] ?? ''), true) ?: [];
    unset($j['fieldsJson'], $j['filtersJson']);
    $j['downloadable'] = $j['status'] === 'completed' && (empty($j['expiresAt']) || strtotime((string)$j['expiresAt']) > time());
    return $j;
}

function oxyfitExportJob(PDO $db, array $user, string $id): array {
    $stmt = $db->prepare("SELECT * FROM data_export_jobs WHERE id = ? AND institutionId = ?");
    $stmt->execute([$id, $user['institutionId'] ?? 'inst_default']);
    $j = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$j || ($j['userId'] !== ($user['id'] ?? '') && !isTenantAdmin($user) && !isRootUser($user))) throw new RuntimeException('Export not found.');
    return oxyfitExportPublic($j);
}

/** History: own exports; tenant administrators see every export in their tenant. */
function oxyfitExportHistory(PDO $db, array $user, array $f): array {
    $where = 'institutionId = ?';
    $params = [$user['institutionId'] ?? 'inst_default'];
    if (!(isTenantAdmin($user) || isRootUser($user)) || !empty($f['mine'])) { $where .= ' AND userId = ?'; $params[] = $user['id']; }
    $stmt = $db->prepare("SELECT * FROM data_export_jobs WHERE {$where} ORDER BY createdAt DESC LIMIT 100");
    $stmt->execute($params);
    return array_map(function ($j) use ($user) { $p = oxyfitExportPublic($j); $p['mine'] = $j['userId'] === ($user['id'] ?? ''); return $p; }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Only the requesting user may download, and only before expiry and if the file is intact. */
function oxyfitExportDownloadFile(PDO $db, array $user, string $id): array {
    $stmt = $db->prepare("SELECT * FROM data_export_jobs WHERE id = ? AND institutionId = ? AND userId = ?");
    $stmt->execute([$id, $user['institutionId'] ?? 'inst_default', $user['id'] ?? '']);
    $j = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$j) throw new RuntimeException('Export not found.');
    if ($j['status'] !== 'completed') throw new InvalidArgumentException('This export is not ready.');
    if (!empty($j['expiresAt']) && strtotime((string)$j['expiresAt']) <= time()) throw new InvalidArgumentException('This export has expired. Request it again.');
    $path = (string)$j['filePath'];
    $base = realpath(oxyfitExportDir());
    $real = realpath($path);
    if (!$base || !$real || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) throw new RuntimeException('Export file not found.');
    if (!hash_equals((string)$j['sha256'], hash_file('sha256', $real))) throw new RuntimeException('Export file failed its integrity check. Request it again.');
    $db->prepare("UPDATE data_export_jobs SET downloadCount = downloadCount + 1 WHERE id = ?")->execute([$id]);
    logAudit('exports', 'data_export_downloaded', 'data_export', $id, "Downloaded {$j['dataset']} export ({$j['format']}, {$j['rowCount']} rows).", ['dataset' => $j['dataset']], $user);
    $types = ['csv' => 'text/csv; charset=utf-8', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'json' => 'application/json', 'pdf' => 'application/pdf'];
    return ['path' => $real, 'name' => (string)$j['fileName'], 'type' => $types[$j['format']] ?? 'application/octet-stream'];
}

/** Delete expired export files (job rows are kept as history). */
function oxyfitExportPurgeExpired(PDO $db): int {
    $stmt = $db->prepare("SELECT id, filePath FROM data_export_jobs WHERE status = 'completed' AND expiresAt IS NOT NULL AND expiresAt <= ?");
    $stmt->execute([date('c')]);
    $n = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $base = realpath(oxyfitExportDir());
        $real = $j['filePath'] ? realpath((string)$j['filePath']) : false;
        if ($base && $real && strpos($real, $base . DIRECTORY_SEPARATOR) === 0) @unlink($real);
        $db->prepare("UPDATE data_export_jobs SET status = 'expired', filePath = NULL WHERE id = ?")->execute([$j['id']]);
        $n++;
    }
    return $n;
}
