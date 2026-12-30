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
