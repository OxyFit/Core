<?php
/**
 * Enterprise geolocation administration + role-specific dashboards.
 */

require_once __DIR__ . '/enterprise_common.php';
require_once __DIR__ . '/../../includes/services/geo.php';

function oxyfitEntSafeCount(PDO $db, string $sql, array $params = []): int {
    try {
        $st = $db->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function oxyfitEntSafeSum(PDO $db, string $sql, array $params = []): float {
    try {
        $st = $db->prepare($sql);
        $st->execute($params);
        return round((float)$st->fetchColumn(), 2);
    } catch (Throwable $e) {
        return 0.0;
    }
}

/**
 * Branch scope SQL fragment for dashboard queries. Returns [sqlPart, params].
 */
function oxyfitEntDashScope(PDO $db, array $user, string $alias, string $instId, array &$params): string {
    $p = $alias !== '' ? $alias . '.' : '';
    $sql = "{$p}institutionId = ?";
    $params[] = $instId;
    $role = normalizeRoleKey($user['role'] ?? '');
    if (!isRootUser($user) && !isTenantAdmin($user) && $role !== 'global_manager') {
        $scoped = getScopedBranchIds($user, $db);
        if (is_array($scoped)) {
            $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
            if (empty($clean)) return $sql . ' AND 1=0';
            $sql .= " AND {$p}branchId IN (" . implode(',', array_fill(0, count($clean), '?')) . ')';
            foreach ($clean as $b) $params[] = $b;
        }
    }
    return $sql;
}

function oxyfitEntGeoCan(array $user, string $action): bool {
    return oxyfitEntCan($user, 'geolocation', $action, null);
}

require_once __DIR__ . '/../../includes/services/role_dashboards.php';

function handleEnterpriseAdminRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;

    if ($path === '/enterprise/access' && $method === 'GET') {
        $user = requireAuth();
        jsonResponse(['success' => true, 'access' => oxyfitEntSectionAccess($user)]);
    }

    // =====================================================================
    // GEOLOCATION
    // =====================================================================
    if ($path === '/enterprise/geo/me' && $method === 'GET') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $userId = (string)($user['id'] ?? '');
        $assignments = oxyfitGeoUserAssignments($db, $instId, $userId);
        $consent = null;
        try {
            $c = $db->prepare("SELECT * FROM geo_consents WHERE institutionId = ? AND userId = ? AND revokedAt IS NULL ORDER BY grantedAt DESC LIMIT 1");
            $c->execute([$instId, $userId]);
            $consent = $c->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {}
        $exception = oxyfitGeoActiveException($db, $instId, $userId, 'sales_operation');
        jsonResponse([
            'success' => true,
            'restricted' => !empty($assignments),
            'assignments' => array_map(static fn($a) => [
                'id' => $a['id'], 'locationId' => $a['locationId'], 'locationName' => $a['locationName'] ?? '',
                'branchId' => $a['branchId'] ?? 'HQ', 'maxRadiusMeters' => (int)($a['maxRadiusMeters'] ?? 2000),
                'enforceLogin' => (int)($a['enforceLogin'] ?? 1), 'enforceSalesOps' => (int)($a['enforceSalesOps'] ?? 1),
            ], $assignments),
            'consent' => $consent ? ['grantedAt' => $consent['grantedAt'], 'version' => $consent['consentVersion']] : null,
            'activeOverride' => $exception ? ['expiresAt' => $exception['expiresAt'], 'scope' => $exception['scope']] : null,
        ]);
    }

    if ($path === '/enterprise/geo/consent' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $version = trim((string)($body['version'] ?? '2026-12')) ?: '2026-12';
        $purpose = trim((string)($body['purpose'] ?? 'Geofenced salesperson login and sales operations'));
        $res = oxyfitGeoGrantConsent($db, $user, $version, $purpose);
        jsonResponse(['success' => true, 'consent' => $res]);
    }

    if ($path === '/enterprise/geo/locations' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            if (!oxyfitEntGeoCan($user, 'view')) jsonError("403 Forbidden. Missing permission 'geolocation:view'.", 403);
            $params = [];
            $where = [oxyfitEntDashScope($db, $user, 'l', $instId, $params)];
            if (!empty($_GET['status'])) { $where[] = 'l.status = ?'; $params[] = (string)$_GET['status']; }
            $st = $db->prepare("SELECT l.* FROM geo_locations l WHERE " . implode(' AND ', $where) . " ORDER BY l.name ASC LIMIT 300");
            $st->execute($params);
            jsonResponse(['success' => true, 'locations' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        if (!oxyfitEntGeoCan($user, 'create')) jsonError("403 Forbidden. Missing permission 'geolocation:create'.", 403);
        $body = getJsonBody();
        $name = oxyfitSafeText($body['name'] ?? '', 180);
        if ($name === '') jsonError('Location name is required.', 400);
        $lat = $body['latitude'] ?? null; $lon = $body['longitude'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lon)) jsonError('Valid latitude and longitude are required.', 400);
        $lat = (float)$lat; $lon = (float)$lon;
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 || ($lat == 0.0 && $lon == 0.0)) jsonError('Coordinates are outside the valid range.', 400);
        $radius = (int)($body['radiusMeters'] ?? 2000);
        if ($radius < 50 || $radius > 2000) {
            jsonError('Radius must be between 50 and 2000 metres (maximum permitted salesperson geofence is 2 km).', 400);
        }
        $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($user['branchId'] ?? 'HQ')), $instId);
        if (!isRootUser($user) && !isTenantAdmin($user)) { $err = getBranchAccessError($user, $branchId, $instId); if ($err !== null) jsonError($err, 403); }
        $id = generateUuid('geoloc');
        $now = date('c');
        $db->prepare("INSERT INTO geo_locations (id, institutionId, branchId, name, address, latitude, longitude, radiusMeters, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)")
            ->execute([$id, $instId, $branchId, $name, oxyfitSafeText($body['address'] ?? '', 500) ?: null, round($lat, 7), round($lon, 7), $radius, (string)($user['id'] ?? ''), $now, $now]);
        logAudit('geolocation', 'location_created', 'geo_location', $id, "Authorized location '{$name}' created (radius {$radius} m).", ['latitude' => round($lat, 7), 'longitude' => round($lon, 7), 'radiusMeters' => $radius], $user, $instId, $branchId);
        jsonResponse(['success' => true, 'location' => ['id' => $id, 'name' => $name, 'radiusMeters' => $radius]], 201);
    }
    if (preg_match('#^/enterprise/geo/locations/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if (!oxyfitEntGeoCan($user, $method === 'DELETE' ? 'delete' : 'edit')) jsonError('403 Forbidden. Missing geolocation management permission.', 403);
        $st = $db->prepare("SELECT * FROM geo_locations WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $loc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$loc) jsonError('Location not found.', 404);
        if (!isRootUser($user) && !isTenantAdmin($user)) { $err = getBranchAccessError($user, (string)($loc['branchId'] ?? 'HQ'), $instId); if ($err !== null) jsonError($err, 403); }
        $now = date('c');
        if ($method === 'DELETE') {
            $db->prepare("UPDATE geo_locations SET status = 'inactive', updatedAt = ? WHERE id = ?")->execute([$now, $loc['id']]);
            $db->prepare("UPDATE user_geo_assignments SET status = 'inactive', updatedAt = ? WHERE locationId = ? AND institutionId = ?")->execute([$now, $loc['id'], $instId]);
            logAudit('geolocation', 'location_deactivated', 'geo_location', (string)$loc['id'], "Location '{$loc['name']}' deactivated and assignments revoked.", [], $user, $instId, (string)($loc['branchId'] ?? null));
            jsonResponse(['success' => true]);
        }
        $body = getJsonBody();
        $lat = array_key_exists('latitude', $body) ? (float)$body['latitude'] : (float)$loc['latitude'];
        $lon = array_key_exists('longitude', $body) ? (float)$body['longitude'] : (float)$loc['longitude'];
        if ($lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 || ($lat == 0.0 && $lon == 0.0)) jsonError('Coordinates are outside the valid range.', 400);
        $radius = array_key_exists('radiusMeters', $body) ? (int)$body['radiusMeters'] : (int)$loc['radiusMeters'];
        if ($radius < 50 || $radius > 2000) jsonError('Radius must be between 50 and 2000 metres.', 400);
        $status = in_array(($body['status'] ?? $loc['status']), ['active', 'inactive'], true) ? ($body['status'] ?? $loc['status']) : $loc['status'];
        $db->prepare("UPDATE geo_locations SET name = ?, address = ?, latitude = ?, longitude = ?, radiusMeters = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([oxyfitSafeText($body['name'] ?? $loc['name'], 180) ?: $loc['name'], array_key_exists('address', $body) ? (oxyfitSafeText($body['address'], 500) ?: null) : $loc['address'], round($lat, 7), round($lon, 7), $radius, $status, $now, $loc['id'], $instId]);
        logAudit('geolocation', 'location_updated', 'geo_location', (string)$loc['id'], "Location '{$loc['name']}' updated.", ['radiusMeters' => $radius, 'status' => $status], $user, $instId, (string)($loc['branchId'] ?? null));
        jsonResponse(['success' => true]);
    }

    if ($path === '/enterprise/geo/assignments' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            if (!oxyfitEntGeoCan($user, 'view')) jsonError("403 Forbidden. Missing permission 'geolocation:view'.", 403);
            $params = [$instId];
            $where = ['a.institutionId = ?'];
            if (!isRootUser($user) && !isTenantAdmin($user) && normalizeRoleKey($user['role'] ?? '') !== 'global_manager') {
                $scoped = getScopedBranchIds($user, $db);
                if (is_array($scoped)) {
                    $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                    if (empty($clean)) $where[] = '1=0';
                    else { $where[] = 'a.branchId IN (' . implode(',', array_fill(0, count($clean), '?')) . ')'; foreach ($clean as $b) $params[] = $b; }
                }
            }
            $st = $db->prepare("SELECT a.*, u.name AS userName, u.role AS userRole, l.name AS locationName, l.latitude, l.longitude, l.radiusMeters AS locationRadius FROM user_geo_assignments a LEFT JOIN users u ON u.id = a.userId LEFT JOIN geo_locations l ON l.id = a.locationId WHERE " . implode(' AND ', $where) . " ORDER BY a.createdAt DESC LIMIT 500");
            $st->execute($params);
            jsonResponse(['success' => true, 'assignments' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        if (!oxyfitEntGeoCan($user, 'manage') && !oxyfitEntGeoCan($user, 'create')) jsonError('403 Forbidden. Missing geolocation assignment permission.', 403);
        $body = getJsonBody();
        $userId = trim((string)($body['userId'] ?? ''));
        $locationId = trim((string)($body['locationId'] ?? ''));
        if ($userId === '' || $locationId === '') jsonError('User and location are required.', 400);
        $uStmt = $db->prepare("SELECT id, name, role, branchId, institutionId FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
        $uStmt->execute([$userId, $instId]);
        $target = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) jsonError('User not found in this organisation.', 404);
        if (isRootUser($target) || normalizeRoleKey($target['role'] ?? '') === 'member') jsonError('Geo restrictions can only be assigned to tenant staff/sales users, never members or platform operators.', 400);
        $lStmt = $db->prepare("SELECT * FROM geo_locations WHERE id = ? AND institutionId = ? AND status = 'active' LIMIT 1");
        $lStmt->execute([$locationId, $instId]);
        $loc = $lStmt->fetch(PDO::FETCH_ASSOC);
        if (!$loc) jsonError('Active location not found.', 404);
        $maxRadius = (int)($body['maxRadiusMeters'] ?? min(2000, (int)$loc['radiusMeters']));
        if ($maxRadius < 50 || $maxRadius > 2000) jsonError('Maximum radius must be between 50 and 2000 metres.', 400);
        $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($target['branchId'] ?? $loc['branchId'] ?? 'HQ')), $instId);
        if (!isRootUser($user) && !isTenantAdmin($user)) { $err = getBranchAccessError($user, $branchId, $instId); if ($err !== null) jsonError($err, 403); }
        $existingStmt = $db->prepare("SELECT id FROM user_geo_assignments WHERE institutionId = ? AND userId = ? AND locationId = ? AND status = 'active' LIMIT 1");
        $existingStmt->execute([$instId, $userId, $locationId]);
        if ($existingStmt->fetchColumn()) jsonError('This user already has an active assignment to that location.', 409);
        $id = generateUuid('geoasg');
        $now = date('c');
        $db->prepare("INSERT INTO user_geo_assignments (id, institutionId, userId, locationId, branchId, maxRadiusMeters, enforceLogin, enforceSalesOps, consentGivenAt, consentVersion, status, assignedBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)")
            ->execute([$id, $instId, $userId, $locationId, $branchId, $maxRadius, array_key_exists('enforceLogin', $body) ? (!empty($body['enforceLogin']) ? 1 : 0) : 1, array_key_exists('enforceSalesOps', $body) ? (!empty($body['enforceSalesOps']) ? 1 : 0) : 1, trim((string)($body['consentGivenAt'] ?? '')) ?: null, trim((string)($body['consentVersion'] ?? '')) ?: null, (string)($user['id'] ?? ''), $now, $now]);
        logAudit('geolocation', 'assignment_created', 'user_geo_assignment', $id, "Geo restriction assigned to {$target['name']} at '{$loc['name']}' (max {$maxRadius} m).", ['userId' => $userId, 'locationId' => $locationId, 'maxRadiusMeters' => $maxRadius], $user, $instId, $branchId);
        jsonResponse(['success' => true, 'assignment' => ['id' => $id, 'userId' => $userId, 'locationId' => $locationId, 'maxRadiusMeters' => $maxRadius]], 201);
    }
    if (preg_match('#^/enterprise/geo/assignments/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if (!oxyfitEntGeoCan($user, 'manage') && !oxyfitEntGeoCan($user, 'edit')) jsonError('403 Forbidden. Missing geolocation assignment permission.', 403);
        $st = $db->prepare("SELECT * FROM user_geo_assignments WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) jsonError('Assignment not found.', 404);
        if (!isRootUser($user) && !isTenantAdmin($user)) { $err = getBranchAccessError($user, (string)($a['branchId'] ?? 'HQ'), $instId); if ($err !== null) jsonError($err, 403); }
        $now = date('c');
        if ($method === 'DELETE') {
            $db->prepare("UPDATE user_geo_assignments SET status = 'inactive', updatedAt = ? WHERE id = ?")->execute([$now, $a['id']]);
            logAudit('geolocation', 'assignment_revoked', 'user_geo_assignment', (string)$a['id'], "Geo restriction assignment revoked for user {$a['userId']}.", [], $user, $instId, (string)($a['branchId'] ?? null));
            jsonResponse(['success' => true]);
        }
        $body = getJsonBody();
        $maxRadius = array_key_exists('maxRadiusMeters', $body) ? (int)$body['maxRadiusMeters'] : (int)$a['maxRadiusMeters'];
        if ($maxRadius < 50 || $maxRadius > 2000) jsonError('Maximum radius must be between 50 and 2000 metres.', 400);
        $status = in_array(($body['status'] ?? $a['status']), ['active', 'inactive'], true) ? ($body['status'] ?? $a['status']) : $a['status'];
        $db->prepare("UPDATE user_geo_assignments SET maxRadiusMeters = ?, enforceLogin = ?, enforceSalesOps = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$maxRadius, array_key_exists('enforceLogin', $body) ? (!empty($body['enforceLogin']) ? 1 : 0) : (int)$a['enforceLogin'], array_key_exists('enforceSalesOps', $body) ? (!empty($body['enforceSalesOps']) ? 1 : 0) : (int)$a['enforceSalesOps'], $status, $now, $a['id'], $instId]);
        logAudit('geolocation', 'assignment_updated', 'user_geo_assignment', (string)$a['id'], "Geo restriction assignment updated (max {$maxRadius} m, status {$status}).", ['maxRadiusMeters' => $maxRadius, 'status' => $status], $user, $instId, (string)($a['branchId'] ?? null));
        jsonResponse(['success' => true]);
    }

    if ($path === '/enterprise/geo/overrides' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            if (!oxyfitEntGeoCan($user, 'view')) jsonError("403 Forbidden. Missing permission 'geolocation:view'.", 403);
            $st = $db->prepare("SELECT o.*, u.name AS userName, g.name AS grantedByName FROM geo_override_exceptions o LEFT JOIN users u ON u.id = o.userId LEFT JOIN users g ON g.id = o.grantedBy WHERE o.institutionId = ? ORDER BY o.createdAt DESC LIMIT 300");
            $st->execute([$instId]);
            jsonResponse(['success' => true, 'overrides' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        if (!oxyfitEntGeoCan($user, 'override') && !oxyfitEntGeoCan($user, 'manage') && !oxyfitEntGeoCan($user, 'approve')) jsonError('403 Forbidden. Management override authority required.', 403);
        $body = getJsonBody();
        $userId = trim((string)($body['userId'] ?? ''));
        $reason = oxyfitSafeText($body['reason'] ?? '', 1000);
        $expiresAtRaw = trim((string)($body['expiresAt'] ?? ''));
        if ($userId === '' || strlen($reason) < 5) jsonError('User and a reason (min 5 chars) are required.', 400);
        $expiresTs = $expiresAtRaw !== '' ? strtotime($expiresAtRaw) : false;
        if ($expiresTs === false) jsonError('A valid expiresAt timestamp is required.', 400);
        $nowTs = time();
        if ($expiresTs <= $nowTs) jsonError('Override expiry must be in the future.', 400);
        if ($expiresTs > $nowTs + 7 * 86400) jsonError('Temporary overrides may not exceed 7 days.', 400);
        $uStmt = $db->prepare("SELECT id, name FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
        $uStmt->execute([$userId, $instId]);
        if (!$uStmt->fetch(PDO::FETCH_ASSOC)) jsonError('User not found.', 404);
        $scope = in_array(($body['scope'] ?? 'login_and_sales'), ['login', 'sales_operation', 'login_and_sales'], true) ? $body['scope'] : 'login_and_sales';
        $id = generateUuid('geoovr');
        $now = date('c');
        $db->prepare("INSERT INTO geo_override_exceptions (id, institutionId, userId, grantedBy, reason, scope, expiresAt, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?)")
            ->execute([$id, $instId, $userId, (string)($user['id'] ?? ''), $reason, $scope, date('c', $expiresTs), $now]);
        logAudit('geolocation', 'override_granted', 'geo_override_exception', $id, "Temporary geo override granted for user {$userId} until " . date('c', $expiresTs) . ": {$reason}", ['userId' => $userId, 'expiresAt' => date('c', $expiresTs), 'scope' => $scope], $user, $instId);
        jsonResponse(['success' => true, 'override' => ['id' => $id, 'expiresAt' => date('c', $expiresTs)]], 201);
    }
    if (preg_match('#^/enterprise/geo/overrides/([A-Za-z0-9_-]+)/revoke$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if (!oxyfitEntGeoCan($user, 'override') && !oxyfitEntGeoCan($user, 'manage')) jsonError('403 Forbidden. Override authority required.', 403);
        $st = $db->prepare("SELECT * FROM geo_override_exceptions WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $o = $st->fetch(PDO::FETCH_ASSOC);
        if (!$o) jsonError('Override not found.', 404);
        $db->prepare("UPDATE geo_override_exceptions SET status = 'revoked', revokedBy = ?, revokedAt = ? WHERE id = ?")->execute([(string)($user['id'] ?? ''), date('c'), $o['id']]);
        logAudit('geolocation', 'override_revoked', 'geo_override_exception', (string)$o['id'], "Temporary geo override revoked for user {$o['userId']}.", [], $user, $instId);
        jsonResponse(['success' => true]);
    }

    if ($path === '/enterprise/geo/exception-requests' && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitEntGeoCan($user, 'view')) jsonError("403 Forbidden. Missing permission 'geolocation:view'.", 403);
        jsonResponse(['success' => true, 'requests' => oxyfitGeoExceptionRequestList($db, $user, (string)($_GET['status'] ?? 'pending'))]);
    }
    if (preg_match('#^/enterprise/geo/exception-requests/([A-Za-z0-9_-]+)/(approve|reject)$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitEntGeoCan($user, 'override') && !oxyfitEntGeoCan($user, 'manage') && !oxyfitEntGeoCan($user, 'approve')) jsonError('403 Forbidden. Management override authority required.', 403);
        try {
            jsonResponse(['success' => true, 'request' => oxyfitGeoExceptionRequestDecide($db, $user, $m[1], $m[2], getJsonBody())]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            $msg = oxyfitPublicErrorMessage($e);
            jsonError($msg, str_starts_with($msg, '403') ? 403 : 404);
        }
    }

    if ($path === '/enterprise/geo/validation-log' && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitEntGeoCan($user, 'view')) jsonError("403 Forbidden. Missing permission 'geolocation:view'.", 403);
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $params = [$instId];
        $where = ['v.institutionId = ?'];
        if (!empty($_GET['userId'])) { $where[] = 'v.userId = ?'; $params[] = (string)$_GET['userId']; }
        if (!empty($_GET['result'])) { $where[] = 'v.result = ?'; $params[] = (string)$_GET['result']; }
        if (!empty($_GET['purpose'])) { $where[] = 'v.purpose = ?'; $params[] = (string)$_GET['purpose']; }
        if (!empty($_GET['from'])) { $where[] = 'v.createdAt >= ?'; $params[] = (string)$_GET['from']; }
        if (!empty($_GET['to'])) { $where[] = 'v.createdAt <= ?'; $params[] = (string)$_GET['to'] . 'T23:59:59Z'; }
        $st = $db->prepare("SELECT v.*, u.name AS userName FROM geo_validation_log v LEFT JOIN users u ON u.id = v.userId WHERE " . implode(' AND ', $where) . " ORDER BY v.createdAt DESC LIMIT 500");
        $st->execute($params);
        jsonResponse(['success' => true, 'log' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
    }
    if ($path === '/enterprise/geo/consents' && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitEntGeoCan($user, 'view')) jsonError("403 Forbidden. Missing permission 'geolocation:view'.", 403);
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT c.*, u.name AS userName FROM geo_consents c LEFT JOIN users u ON u.id = c.userId WHERE c.institutionId = ? ORDER BY c.grantedAt DESC LIMIT 500");
        $st->execute([$instId]);
        jsonResponse(['success' => true, 'consents' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
    }

    // =====================================================================
    // ROLE-SPECIFIC DASHBOARD (real DB records, branch/permission scoped)
    // =====================================================================
    if ($path === '/enterprise/dashboard' && $method === 'GET') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $userId = (string)($user['id'] ?? '');
        $role = normalizeRoleKey($user['role'] ?? '');
        $isCustom = isCustomRoleKey($role);
        $isManager = isRootUser($user) || isTenantAdmin($user) || in_array($role, ['global_manager', 'branch_manager'], true);
        $now = date('c');
        $today = date('Y-m-d');
        $data = ['role' => $isCustom ? 'custom' : $role, 'roleLabel' => function_exists('roleDisplayLabel') ? roleDisplayLabel($role) : ucfirst($role), 'generatedAt' => $now, 'scope' => []];

        $scopeCount = static function (string $table, array $extraWhere = [], array $extraParams = []) use ($db, $user, $instId): int {
            $params = [];
            $where = oxyfitEntDashScope($db, $user, 't', $instId, $params);
            foreach ($extraWhere as $w) $where .= ' AND ' . $w;
            $params = array_merge($params, $extraParams);
            return oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM {$table} t WHERE {$where}", $params);
        };
        $scopeSum = static function (string $expr, string $table, array $extraWhere = [], array $extraParams = []) use ($db, $user, $instId): float {
            $params = [];
            $where = oxyfitEntDashScope($db, $user, 't', $instId, $params);
            foreach ($extraWhere as $w) $where .= ' AND ' . $w;
            $params = array_merge($params, $extraParams);
            return oxyfitEntSafeSum($db, "SELECT COALESCE(SUM({$expr}),0) FROM {$table} t WHERE {$where}", $params);
        };

        if ($role === 'member') {
            $ids = function_exists('oxyfitPtMemberIdentifiers') ? oxyfitPtMemberIdentifiers($db, $user) : [(string)($user['linkedStudentId'] ?? '')];
            $ids = array_values(array_filter($ids, static fn($v) => $v !== ''));
            $in = empty($ids) ? null : $ids;
            $sessionsUpcoming = 0; $pending = 0; $completed = 0; $trainer = null; $outstanding = 0.0; $invoices = [];
            if ($in !== null) {
                $ph = implode(',', array_fill(0, count($in), '?'));
                $sessionsUpcoming = oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND memberId IN ($ph) AND sessionDate >= ? AND COALESCE(confirmationStatus,'scheduled') NOT IN ('cancelled','completed','rescheduled')", array_merge([$instId], $in, [$today]));
                $pending = oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND memberId IN ($ph) AND confirmationStatus IN ('awaiting_client_confirmation','awaiting_completion_confirmation','client_disputed','escalated')", array_merge([$instId], $in));
                $completed = oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND memberId IN ($ph) AND COALESCE(confirmationStatus, status) = 'completed'", array_merge([$instId], $in));
                $outstanding = oxyfitEntSafeSum($db, "SELECT COALESCE(SUM(balance),0) FROM pt_client_invoices WHERE institutionId = ? AND memberId IN ($ph) AND status <> 'cancelled'", array_merge([$instId], $in));
                $tr = $db->prepare("SELECT u.name FROM pt_assignments a LEFT JOIN users u ON u.id = a.trainerId WHERE a.institutionId = ? AND a.memberId IN ($ph) AND a.status = 'active' LIMIT 1");
                $tr->execute(array_merge([$instId], $in));
                $trainer = $tr->fetchColumn() ?: null;
                $inv = $db->prepare("SELECT id, invoiceNo, issueDate, total, paidAmount, balance, status, currency FROM pt_client_invoices WHERE institutionId = ? AND memberId IN ($ph) ORDER BY createdAt DESC LIMIT 5");
                $inv->execute(array_merge([$instId], $in));
                $invoices = $inv->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
            $data['member'] = [
                'upcomingSessions' => $sessionsUpcoming,
                'sessionsAwaitingMyAction' => $pending,
                'completedSessions' => $completed,
                'activeTrainer' => $trainer,
                'ptOutstandingBalance' => $outstanding,
                'recentInvoices' => $invoices,
            ] + oxyfitDashMember($db, $user);
            jsonResponse(['success' => true, 'dashboard' => $data]);
        }

        if ($role === 'staff' && !$isCustom) {
            $pending = oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND trainerId = ? AND confirmationStatus IN ('awaiting_client_confirmation','awaiting_completion_confirmation','client_disputed','escalated')", [$instId, $userId]);
            $data['staff'] = [
                'assignedClients' => oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pt_assignments WHERE institutionId = ? AND trainerId = ? AND status = 'active'", [$instId, $userId]),
                'sessionsToday' => oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND trainerId = ? AND sessionDate = ?", [$instId, $userId, $today]),
                'sessionsUpcoming' => oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND trainerId = ? AND sessionDate >= ? AND COALESCE(confirmationStatus,'scheduled') NOT IN ('cancelled','completed','rescheduled')", [$instId, $userId, $today]),
                'completedThisMonth' => oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND trainerId = ? AND COALESCE(confirmationStatus, status) = 'completed' AND sessionDate >= ?", [$instId, $userId, date('Y-m-01')]),
                'pendingConfirmations' => $pending,
                'blockedFromNewClients' => $pending > 0,
                'myPayslips' => oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM payroll_payslips WHERE institutionId = ? AND userId = ?", [$instId, $userId]),
                'assignedFollowups' => oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM crm_followups WHERE institutionId = ? AND assignedTo = ? AND status = 'pending'", [$instId, $userId]),
                'overdueFollowups' => oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM crm_followups WHERE institutionId = ? AND assignedTo = ? AND status = 'pending' AND dueAt < ?", [$instId, $userId, $now]),
            ] + oxyfitDashTrainer($db, $user);
            if (hasPermission($user, 'enquiries', 'view')) $data['sales'] = oxyfitDashSales($db, $user);
            jsonResponse(['success' => true, 'dashboard' => $data]);
        }

        if ($role === 'front_desk' && !$isCustom) {
            $data['frontDesk'] = [
                'newLeadsToday' => $scopeCount('enquiries', ['t.createdAt >= ?'], [$today]),
                'openLeads' => $scopeCount('enquiries', ["COALESCE(t.status,'') NOT IN ('won','lost','converted','archived','unqualified')"]),
                'followupsDueToday' => $scopeCount('crm_followups', ["t.status = 'pending'", 't.dueAt >= ?', 't.dueAt <= ?'], [$today, $today . 'T23:59:59Z']),
                'overdueFollowups' => $scopeCount('crm_followups', ["t.status = 'pending'", 't.dueAt < ?'], [$now]),
                'totalMembers' => $scopeCount('students'),
                'sessionsToday' => $scopeCount('pt_sessions', ['t.sessionDate = ?'], [$today]),
                'pendingSessionConfirmations' => $scopeCount('pt_sessions', ["COALESCE(t.confirmationStatus,'') IN ('awaiting_client_confirmation','awaiting_completion_confirmation','client_disputed','escalated')"]),
                'pendingAdmissions' => !empty(oxyfitGetModuleGateStatus($db, 'admissions', $instId)['enabled'])
                    ? oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM pending_admissions WHERE institutionId = ? AND LOWER(COALESCE(status,'')) = 'pending'", [$instId])
                    : null,
            ];
            if (hasPermission($user, 'enquiries', 'view')) $data['sales'] = oxyfitDashSales($db, $user);
            jsonResponse(['success' => true, 'dashboard' => $data]);
        }

        // Managerial / administrator / custom-role dashboard, module-filtered by permissions.
        $canCrm = $isManager || hasPermission($user, 'enquiries', 'view');
        $canPt = $isManager || hasPermission($user, 'pt', 'view') || $role === 'staff';
        $canFin = $isManager || hasPermission($user, 'customer_invoices', 'view') || hasPermission($user, 'financials', 'view');
        $canPayroll = isRootUser($user) || isTenantAdmin($user) || in_array($role, ['global_manager'], true) || hasPermission($user, 'payroll', 'view');
        $canPtFin = isRootUser($user) || isTenantAdmin($user) || in_array($role, ['global_manager'], true) || hasPermission($user, 'pt_finance', 'view') || hasPermission($user, 'pt_settlements', 'view');
        $canAudit = isRootUser($user) || isTenantAdmin($user) || hasPermission($user, 'audit_logs', 'view') || hasPermission($user, 'enterprise_audit', 'view');

        $overview = [
            'totalMembers' => $scopeCount('students'),
            'activeStaff' => $scopeCount('users', ["LOWER(COALESCE(t.role,'')) IN ('staff','front_desk','branch_manager','global_manager','admin')", "LOWER(COALESCE(t.status,'active')) NOT IN ('inactive','disabled','suspended')"]),
            'branchesCount' => oxyfitEntSafeCount($db, "SELECT COUNT(*) FROM branches WHERE institutionId = ?", [$instId]),
            'activeAssignments' => $scopeCount('pt_assignments', ["t.status = 'active'"]),
            'sessionsToday' => $scopeCount('pt_sessions', ['t.sessionDate = ?'], [$today]),
        ];
        $data['overview'] = $overview;

        if ($canCrm) {
            $data['crm'] = [
                'totalLeads' => $scopeCount('enquiries'),
                'openLeads' => $scopeCount('enquiries', ["COALESCE(t.status,'') NOT IN ('won','lost','converted','archived','unqualified')"]),
                'wonLeads' => $scopeCount('enquiries', ["t.status IN ('won','converted')"]),
                'lostLeads' => $scopeCount('enquiries', ["t.status = 'lost'"]),
                'pipelineValue' => $scopeSum('COALESCE(t.estimatedValue,0)', 'enquiries', ["COALESCE(t.status,'') NOT IN ('won','lost','converted','archived','unqualified')"]),
                'overdueFollowups' => $scopeCount('crm_followups', ["t.status = 'pending'", 't.dueAt < ?'], [$now]),
                'pendingFollowups' => $scopeCount('crm_followups', ["t.status = 'pending'"]),
                'handoversPendingApproval' => $scopeCount('crm_handovers', ["t.approvalStatus = 'pending'"]),
            ];
        }
        if ($canPt) {
            $data['pt'] = [
                'activeAssignments' => $scopeCount('pt_assignments', ["t.status = 'active'"]),
                'sessionsToday' => $scopeCount('pt_sessions', ['t.sessionDate = ?'], [$today]),
                'pendingConfirmations' => $scopeCount('pt_sessions', ["COALESCE(t.confirmationStatus,'') IN ('awaiting_client_confirmation','awaiting_completion_confirmation','client_disputed','escalated')"]),
                'disputedSessions' => $scopeCount('pt_sessions', ["t.confirmationStatus = 'client_disputed'"]),
                'escalatedSessions' => $scopeCount('pt_sessions', ["t.confirmationStatus = 'escalated'"]),
                'completedSessions' => $scopeCount('pt_sessions', ["COALESCE(t.confirmationStatus,'') = 'completed' OR (t.confirmationStatus IS NULL AND t.status = 'completed')"]),
            ];
        }
        if ($canFin) {
            $data['finance'] = [
                'customerInvoicesTotal' => $scopeSum('COALESCE(t.total,0)', 'customer_invoices', ["t.status <> 'cancelled'"]),
                'customerInvoicesCollected' => $scopeSum('COALESCE(t.paidAmount,0)', 'customer_invoices', ["t.status <> 'cancelled'"]),
                'customerInvoicesOutstanding' => $scopeSum('COALESCE(t.balance,0)', 'customer_invoices', ["t.status <> 'cancelled'"]),
                'customerInvoiceCount' => $scopeCount('customer_invoices', ["t.status <> 'cancelled'"]),
                'unpaidInvoiceCount' => $scopeCount('customer_invoices', ["t.status <> 'cancelled'", 't.balance > 0.009']),
            ];
        }
        if ($canPtFin) {
            $data['ptFinance'] = [
                'clientInvoiceRevenue' => $scopeSum('COALESCE(t.total,0)', 'pt_client_invoices', ["t.status <> 'cancelled'"]),
                'clientInvoiceCollected' => $scopeSum('COALESCE(t.paidAmount,0)', 'pt_client_invoices', ["t.status <> 'cancelled'"]),
                'clientInvoiceOutstanding' => $scopeSum('COALESCE(t.balance,0)', 'pt_client_invoices', ["t.status <> 'cancelled'"]),
                'trainerSettlementsPending' => $scopeSum('COALESCE(t.netPayable,0)', 'pt_trainer_settlements', ["t.status IN ('draft','pending')"]),
                'trainerSettlementsApproved' => $scopeSum('COALESCE(t.netPayable,0)', 'pt_trainer_settlements', ["t.status = 'approved'"]),
                'trainerSettlementsPaid' => $scopeSum('COALESCE(t.netPayable,0)', 'pt_trainer_settlements', ["t.status = 'paid'"]),
            ];
        }
        if ($canPayroll) {
            $latest = null;
            try {
                $lp = $db->prepare("SELECT id, month, status, branchId, approvedAt, lockedAt FROM payroll_periods WHERE institutionId = ? ORDER BY month DESC, createdAt DESC LIMIT 1");
                $lp->execute([$instId]);
                $latest = $lp->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $e) {}
            $data['payroll'] = [
                'latestPeriod' => $latest,
                'totalPayrollNetLastApproved' => $scopeSum('COALESCE(t.netPay,0)', 'payroll_items', ["t.status IN ('approved','paid')"]),
                'payslipsGenerated' => $scopeCount('payroll_payslips'),
                'profilesConfigured' => $scopeCount('payroll_profiles'),
            ];
        }
        if ($canAudit) {
            $data['audit'] = [
                'recentEvents24h' => $scopeCount('audit_logs', ['t.createdAt >= ?'], [date('c', time() - 86400)]),
                'failedLogins24h' => $scopeCount('audit_logs', ["t.action = 'login_failed'", 't.createdAt >= ?'], [date('c', time() - 86400)]),
                'totalEvents' => $scopeCount('audit_logs'),
            ];
        }
        if ($isManager || ($canFin && $canCrm)) $data['admin'] = oxyfitDashAdmin($db, $user);
        if ($canCrm && !$isManager) $data['sales'] = oxyfitDashSales($db, $user);
        if (isRootUser($user)) $data['platform'] = oxyfitDashPlatform($db);
        if ($isCustom) {
            $matrix = function_exists('getGranularRbacMatrix') ? getGranularRbacMatrix($db, $instId) : [];
            $data['customPermissions'] = $matrix[$role] ?? [];
        }
        jsonResponse(['success' => true, 'dashboard' => $data]);
    }
}
