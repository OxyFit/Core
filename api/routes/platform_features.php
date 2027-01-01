<?php
// Category engine: resolved features, category switch preview and history, feature toggles.

// Organisation-level feature gate for module routes. The route's own authentication and permission
// checks still run afterwards; unauthenticated requests are left for the route to reject.
$oxyfitGatedRoutes = [
    '/enterprise/payroll' => 'payroll.payslips',
    '/email-payslip' => 'payroll.payslips',
    '/rbac-policy/custom-role' => 'rbac.custom_roles',
    '/inventory' => 'inventory.stock',
    '/equipment' => 'inventory.equipment',
    '/enterprise/crm/board' => 'crm.pipeline',
    '/enterprise/crm/teams' => 'crm.teams',
    '/enterprise/crm/automation' => 'crm.automation',
    '/exports' => 'reports.export_centre',
    '/enterprise/coupons' => 'finance.coupons',
    '/enterprise/refunds' => 'finance.refunds',
    '/enterprise/invoices' => 'finance.invoices_gst',
    '/pt/diet-plans' => 'pt.programmes',
    '/pt/workout-plans' => 'pt.programmes',
    '/pt' => 'pt.sessions',
    '/enterprise/pt/packages' => 'pt.packages',
    '/enterprise/pt/client-invoices' => 'pt.packages',
    '/enterprise/pt/settlements' => 'pt.settlements',
    '/enterprise/pt/trainer-rates' => 'pt.settlements',
    '/enterprise/pt' => 'pt.sessions',
    '/belt-exams' => 'martial.belt_exams',
    '/admissions' => 'martial.admissions',
    '/booking/sessions' => 'booking.sessions',
    '/booking/bookings' => 'booking.sessions',
    '/booking/waitlist' => 'booking.waitlist',
    '/booking/packs' => 'booking.packs',
    '/booking/member-packs' => 'booking.packs',
    '/booking/resources' => 'booking.resources',
    '/booking/resource-bookings' => 'booking.resources',
    '/booking/batches' => 'batches.management',
];
$oxyfitGateFeature = null;
$oxyfitGateLen = 0;
foreach ($oxyfitGatedRoutes as $prefix => $featureId) {
    if (($path === $prefix || str_starts_with($path, $prefix . '/')) && strlen($prefix) > $oxyfitGateLen) {
        $oxyfitGateFeature = $featureId;
        $oxyfitGateLen = strlen($prefix);
    }
}
if ($oxyfitGateFeature !== null && ($oxyfitGateUser = getCurrentUser())) {
    require_once __DIR__ . '/../../includes/services/feature_registry.php';
    oxyfitRequireFeature(getDB(), $oxyfitGateUser, $oxyfitGateFeature, false);
}
unset($oxyfitGatedRoutes, $oxyfitGateFeature, $oxyfitGateLen, $oxyfitGateUser);

if (str_starts_with($path, '/platform/feature') || str_starts_with($path, '/admin/business-category/') || $path === '/admin/features' || preg_match('#^/admin/branches/[^/]+/features$#', $path)) {
    require_once __DIR__ . '/../../includes/services/feature_registry.php';
    $db = getDB();

    $featureSettingsUser = static function () {
        $user = requireAuth();
        if (!isRootUser($user) && !isTenantAdmin($user) && !hasPermission($user, 'settings', 'configure')) {
            jsonError('403 Forbidden. Administrator access required.', 403);
        }
        return $user;
    };
    $targetInstitution = static function (array $user, $requested) use ($db): string {
        $instId = isRootUser($user) && trim((string)$requested) !== '' ? trim((string)$requested) : (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT COUNT(*) FROM institutions WHERE id = ?");
        $st->execute([$instId]);
        if ((int)$st->fetchColumn() === 0) jsonError('Organisation not found.', 404);
        return $instId;
    };
    $validFeatureIds = static function ($list): array {
        if (!is_array($list)) jsonError('disabled must be a list of feature IDs.', 422);
        $registry = oxyfitFeatureRegistry();
        $ids = oxyfitDecodeIdList($list);
        $unknown = array_values(array_diff($ids, array_keys($registry)));
        if ($unknown) jsonError('Unknown feature: ' . implode(', ', $unknown), 422);
        return $ids;
    };

    // Features available to the signed-in user, with the reason for each unavailable one.
    if ($path === '/platform/features' && $method === 'GET') {
        $user = requireAuth();
        $ctx = oxyfitFeatureContextForUser($db, $user);
        $catalog = getBusinessCategoryCatalog();
        jsonResponse([
            'success' => true,
            'category' => ['id' => $ctx['category'], 'name' => $catalog[$ctx['category']]['name']],
            'plan' => ['id' => $ctx['plan'], 'name' => oxyfitSaasPlans()[$ctx['plan']]['name'], 'limits' => oxyfitPlanLimits($ctx)],
            'branchId' => $ctx['branchId'],
            'features' => oxyfitFeatureResolveAll($ctx, $user),
        ]);
    }

    // Full registry with implementation status (platform operator only).
    if ($path === '/platform/feature-registry' && $method === 'GET') {
        requireRoot();
        jsonResponse(['success' => true, 'layers' => OXYFIT_FEATURE_LAYERS, 'plans' => oxyfitSaasPlans(), 'features' => array_values(oxyfitFeatureRegistry())]);
    }

    // Platform-wide kill switch (platform operator only).
    if ($path === '/platform/features/disabled' && $method === 'PUT') {
        $user = requireRoot();
        $ids = $validFeatureIds(getJsonBody()['disabled'] ?? null);
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql'
            ? "INSERT INTO config (`key`, `value`) VALUES ('platformDisabledFeatures', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
            : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES ('platformDisabledFeatures', ?)";
        $db->prepare($sql)->execute([json_encode($ids)]);
        logAudit('platform', 'platform_features_updated', 'config', 'platformDisabledFeatures', 'Platform-disabled features: ' . ($ids ? implode(', ', $ids) : 'none') . '.', ['disabled' => $ids], $user);
        jsonResponse(['success' => true, 'disabled' => $ids]);
    }

    if ($path === '/admin/business-category/preview' && $method === 'GET') {
        $user = $featureSettingsUser();
        $instId = $targetInstitution($user, $_GET['institutionId'] ?? '');
        $to = strtolower(trim((string)($_GET['category'] ?? '')));
        if (!oxyfitIsKnownBusinessCategory($to)) jsonError('Unknown business category.', 422);
        jsonResponse(['success' => true, 'preview' => oxyfitCategorySwitchPreview($db, $instId, $to)]);
    }

    if ($path === '/admin/business-category/history' && $method === 'GET') {
        $user = $featureSettingsUser();
        $instId = $targetInstitution($user, $_GET['institutionId'] ?? '');
        $st = $db->prepare("SELECT id, fromCategory, toCategory, reason, actorName, createdAt FROM tenant_category_history WHERE institutionId = ? ORDER BY createdAt DESC LIMIT 100");
        $st->execute([$instId]);
        jsonResponse(['success' => true, 'history' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    }

    // Organisation-level feature switches. They can only narrow what the plan and category allow.
    if ($path === '/admin/features' && $method === 'PUT') {
        $user = $featureSettingsUser();
        $body = getJsonBody();
        $instId = $targetInstitution($user, $body['institutionId'] ?? '');
        $ids = $validFeatureIds($body['disabled'] ?? null);
        $db->prepare("UPDATE institutions SET disabledFeaturesJson = ?, updatedAt = ? WHERE id = ?")->execute([json_encode($ids), date('c'), $instId]);
        logAudit('settings', 'tenant_features_updated', 'institution', $instId, 'Organisation-disabled features: ' . ($ids ? implode(', ', $ids) : 'none') . '.', ['disabled' => $ids], $user, $instId);
        jsonResponse(['success' => true, 'disabled' => $ids]);
    }

    if (preg_match('#^/admin/branches/([^/]+)/features$#', $path, $m) && $method === 'PUT') {
        $user = $featureSettingsUser();
        $body = getJsonBody();
        $instId = $targetInstitution($user, $body['institutionId'] ?? '');
        $st = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
        $st->execute([$instId, $m[1], $m[1]]);
        $branchId = $st->fetchColumn();
        if (!$branchId) jsonError('Branch not found.', 404);
        $ids = $validFeatureIds($body['disabled'] ?? null);
        $db->prepare("UPDATE branches SET disabledFeaturesJson = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([json_encode($ids), date('c'), $branchId, $instId]);
        logAudit('settings', 'branch_features_updated', 'branch', $branchId, "Branch-disabled features: " . ($ids ? implode(', ', $ids) : 'none') . '.', ['disabled' => $ids], $user, $instId, $branchId);
        jsonResponse(['success' => true, 'branchId' => $branchId, 'disabled' => $ids]);
    }
}
