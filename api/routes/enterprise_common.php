<?php
/**
 * Shared helpers for enterprise routes (CRM, PT workflow/finance, payroll, customer invoices,
 * geolocation administration, audit explorer, role dashboards).
 */

require_once __DIR__ . '/../../includes/services/geo.php';
require_once __DIR__ . '/../../includes/services/pdf.php';
require_once __DIR__ . '/../../includes/services/smtp.php';

function oxyfitEntCan(array $user, string $module, string $action = 'view', ?string $fallbackModule = null): bool {
    if (isRootUser($user) || isTenantAdmin($user)) return true;
    if (hasPermission($user, $module, $action)) return true;
    if ($fallbackModule !== null && $fallbackModule !== '' && hasPermission($user, $fallbackModule, $action)) return true;
    return false;
}

/**
 * Workspace sections the user may open, evaluated with the same checks as each section's
 * primary GET route. Keep in sync with those routes; the client hides sections mapped to false.
 */
function oxyfitEntSectionAccess(array $user): array {
    $role = normalizeRoleKey($user['role'] ?? '');
    $isMember = $role === 'member';
    $privileged = isRootUser($user) || isTenantAdmin($user);
    $crm = !$isMember && oxyfitEntCan($user, 'enquiries', 'view');
    $ptFinance = !$isMember && oxyfitPtFinCan($user, 'pt_finance', 'view');
    $ptSettle = !$isMember && oxyfitPtFinCan($user, 'pt_settlements', 'view');
    $payrollManage = !$isMember && oxyfitPayrollCanManage($user, 'view');
    $map = [
        'crm-leads' => $crm,
        'crm-followups' => $crm,
        'crm-setup' => $crm,
        'crm-handovers' => !$isMember && oxyfitEntCan($user, 'crm_handover', 'view', 'enquiries'),
        'crm-teams' => !$isMember && oxyfitEntCan($user, 'crm_teams', 'view', 'enquiries'),
        'crm-automation' => !$isMember && oxyfitEntCan($user, 'crm_automation', 'view', 'enquiries'),
        'crm-reports' => !$isMember && oxyfitEntCan($user, 'crm_reports', 'view', 'enquiries'),
        'pt-disputes' => !$isMember && ($privileged || in_array($role, ['global_manager', 'branch_manager'], true) || hasPermission($user, 'pt', 'approve')),
        'pt-finance' => $ptFinance,
        'pt-packages' => $ptFinance,
        'pt-invoices' => $isMember || $ptFinance,
        'pt-rates' => $ptSettle,
        'pt-settlements' => $ptSettle,
        'payroll-manage' => $payrollManage,
        'payroll-profiles' => $payrollManage,
        'invoices' => !$isMember && oxyfitInvoiceCan($user, 'view'),
        'custom-roles' => !$isMember && hasPermission($user, 'rbac', 'view'),
    ];
    if (function_exists('oxyfitAuditCanAccess')) $map['audit'] = !$isMember && oxyfitAuditCanAccess($user, 'view');

    // Sections whose feature the organisation does not have (plan, category, switches) are hidden too.
    require_once __DIR__ . '/../../includes/services/feature_registry.php';
    $ctx = oxyfitFeatureContextForUser(getDB(), $user);
    $sectionFeatures = [
        'crm-leads' => 'crm.leads', 'crm-followups' => 'crm.leads', 'crm-setup' => 'crm.leads', 'crm-reports' => 'crm.leads',
        'crm-handovers' => 'crm.teams', 'crm-teams' => 'crm.teams', 'crm-automation' => 'crm.automation',
        'pt-sessions' => 'pt.sessions', 'pt-leave' => 'pt.sessions', 'pt-disputes' => 'pt.sessions', 'pt-settings' => 'pt.sessions',
        'pt-finance' => 'pt.packages', 'pt-packages' => 'pt.packages', 'pt-invoices' => 'pt.packages', 'pt-rates' => 'pt.settlements', 'pt-settlements' => 'pt.settlements',
        'payroll' => 'payroll.payslips', 'payroll-manage' => 'payroll.payslips', 'payroll-profiles' => 'payroll.payslips', 'payroll-payslips' => 'payroll.payslips',
        'memberships' => 'members.memberships', 'invoices' => 'finance.invoices_gst', 'gst-report' => 'finance.invoices_gst', 'geo' => 'geo.signin_restrictions',
        'custom-roles' => 'rbac.custom_roles', 'audit' => 'audit.logs',
        'inventory' => 'inventory.stock', 'equipment' => 'inventory.equipment', 'export-centre' => 'reports.export_centre',
    ];
    foreach ($sectionFeatures as $section => $featureId) {
        if (!oxyfitFeatureEvaluate($ctx, $featureId)['enabled']) $map[$section] = false;
    }
    return $map;
}

/** Team manager must be an active CRM-capable user of the same tenant (never ROOT or a member); empty clears it. */
function oxyfitCrmValidTeamManager(PDO $db, $managerUserId, string $instId): ?string {
    $id = trim((string)$managerUserId);
    if ($id === '') return null;
    $u = oxyfitCrmUserSummary($db, $id, $instId);
    if (!$u || !oxyfitIsCrmAssignableUser($u)) jsonError('Team manager not found or cannot manage CRM work.', 400);
    return (string)$u['id'];
}

function oxyfitEntRequire(array $user, string $module, string $action = 'view', ?string $fallbackModule = null): void {
    if (!oxyfitEntCan($user, $module, $action, $fallbackModule)) {
        logAudit('rbac', 'permission_denied', $module, '', "Denied '{$action}' on '{$module}' for {$user['username']} ({$user['role']}).", [], $user);
        jsonError("403 Forbidden. Missing permission '{$module}:{$action}'.", 403);
    }
}

function oxyfitEntScopedWhere(PDO $db, array $user, string $alias, bool $hasBranch, array &$params, string $requestedBranch = 'all'): string {
    return buildScopeWhere($user, $alias, $params, $requestedBranch, $hasBranch ? 'branchId' : null, 'institutionId');
}

function oxyfitEntAuditExportRecord(PDO $db, array $user, string $format, array $filters, int $rowCount): void {
    try {
        $db->prepare("INSERT INTO audit_exports (id, institutionId, userId, format, filtersJson, rowCount, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('audx'), (string)($user['institutionId'] ?? 'inst_default'), (string)($user['id'] ?? ''), $format, json_encode($filters), $rowCount, date('c')]);
    } catch (Throwable $e) {}
}

function oxyfitEntPdfResponse(string $filename, string $pdfBytes, bool $inline = false): void {
    $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename);
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . strlen($pdfBytes));
    echo $pdfBytes;
    exit;
}

function oxyfitEntCsvResponse(string $filename, array $headers, array $rows): void {
    outputCsvDownload($filename, $headers, $rows);
}
