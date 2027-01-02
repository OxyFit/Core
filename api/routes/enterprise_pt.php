<?php
/**
 * Enterprise PT confirmation workflow + separate PT finance routes.
 */

require_once __DIR__ . '/enterprise_common.php';
require_once __DIR__ . '/../../includes/services/pt_finance.php';

function oxyfitEntPtRequireFin(array $user, string $module, string $action): void {
    if (!oxyfitPtFinCan($user, $module, $action)) {
        logAudit('rbac', 'permission_denied', $module, '', "Denied '{$action}' on '{$module}' for {$user['username']} ({$user['role']}).", [], $user);
        jsonError("403 Forbidden. Missing permission '{$module}:{$action}'.", 403);
    }
}

function oxyfitEntPtBranchCheck(PDO $db, array $user, ?string $branchId, string $instId): void {
    if (isRootUser($user) || isTenantAdmin($user)) return;
    $err = getBranchAccessError($user, $branchId, $instId);
    if ($err !== null) jsonError($err, 403);
}

function oxyfitEntPtInvoiceScope(PDO $db, array $user, array &$params, string $alias = 'i', array $filters = []): string {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $where = ["{$alias}.institutionId = ?"];
    $params[] = $instId;
    $role = oxyfitScopeRoleKey($user);
    if ($role === 'member') {
        $ids = function_exists('oxyfitPtMemberIdentifiers') ? oxyfitPtMemberIdentifiers($db, $user) : [(string)($user['linkedStudentId'] ?? '')];
        $ids = array_values(array_filter($ids, static fn($v) => $v !== ''));
        if (empty($ids)) return implode(' AND ', $where) . ' AND 1=0';
        $where[] = "{$alias}.memberId IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
        foreach ($ids as $id) $params[] = $id;
        return implode(' AND ', $where);
    }
    if (!isRootUser($user) && !isTenantAdmin($user) && $role !== 'global_manager') {
        $scoped = getScopedBranchIds($user, $db);
        if (is_array($scoped)) {
            $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
            if (empty($clean)) return implode(' AND ', $where) . ' AND 1=0';
            $where[] = "{$alias}.branchId IN (" . implode(',', array_fill(0, count($clean), '?')) . ')';
            foreach ($clean as $b) $params[] = $b;
        }
    }
    if (!empty($filters['branch']) && $filters['branch'] !== 'all') {
        $where[] = "{$alias}.branchId = ?";
        $params[] = (string)$filters['branch'];
    }
    return implode(' AND ', $where);
}

function handleEnterprisePtRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;

    // ---------------- Workflow settings ----------------
    if ($path === '/enterprise/pt/workflow/settings') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            if (!in_array(oxyfitScopeRoleKey($user), ['root', 'admin', 'global_manager', 'branch_manager', 'staff'], true) && !hasPermission($user, 'pt', 'view') && !hasPermission($user, 'pt', 'manage')) {
                jsonError('403 Forbidden. Personal Training access denied.', 403);
            }
            jsonResponse(['success' => true, 'settings' => oxyfitPtWorkflowSettings($db, $instId)]);
        }
        if ($method === 'PUT' || $method === 'PATCH') {
            if (!isRootUser($user) && !isTenantAdmin($user) && !in_array(oxyfitScopeRoleKey($user), ['global_manager'], true) && !hasPermission($user, 'pt', 'manage') && !hasPermission($user, 'pt', 'configure')) {
                jsonError('403 Forbidden. Manager authority required to configure PT workflow.', 403);
            }
            $body = getJsonBody();
            $current = oxyfitPtWorkflowSettings($db, $instId);
            $deadline = max(1, min(720, (int)($body['confirmationDeadlineHours'] ?? $current['confirmationDeadlineHours'])));
            $reminder = max(1, min(168, (int)($body['reminderIntervalHours'] ?? $current['reminderIntervalHours'])));
            $maxRem = max(0, min(20, (int)($body['maxReminders'] ?? $current['maxReminders'])));
            $escalate = max(1, min(1440, (int)($body['autoEscalateAfterHours'] ?? $current['autoEscalateAfterHours'])));
            $mode = (string)($body['trainerReleaseMode'] ?? $current['trainerReleaseMode']);
            if (!in_array($mode, ['terminal_or_manager', 'terminal_only', 'manager_only'], true)) $mode = 'terminal_or_manager';
            $now = date('c');
            $exists = $db->prepare("SELECT id FROM pt_workflow_settings WHERE institutionId = ? LIMIT 1");
            $exists->execute([$instId]);
            if ($exists->fetchColumn()) {
                $db->prepare("UPDATE pt_workflow_settings SET confirmationDeadlineHours = ?, reminderIntervalHours = ?, maxReminders = ?, autoEscalateAfterHours = ?, trainerReleaseMode = ?, updatedBy = ?, updatedAt = ? WHERE institutionId = ?")
                    ->execute([$deadline, $reminder, $maxRem, $escalate, $mode, (string)($user['id'] ?? ''), $now, $instId]);
            } else {
                $db->prepare("INSERT INTO pt_workflow_settings (id, institutionId, confirmationDeadlineHours, reminderIntervalHours, maxReminders, autoEscalateAfterHours, trainerReleaseMode, updatedBy, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([generateUuid('ptws'), $instId, $deadline, $reminder, $maxRem, $escalate, $mode, (string)($user['id'] ?? ''), $now]);
            }
            logAudit('pt', 'workflow_settings_updated', 'pt_workflow_settings', $instId, 'PT confirmation workflow settings updated.', ['confirmationDeadlineHours' => $deadline, 'reminderIntervalHours' => $reminder, 'maxReminders' => $maxRem, 'autoEscalateAfterHours' => $escalate, 'trainerReleaseMode' => $mode], $user, $instId);
            jsonResponse(['success' => true, 'settings' => oxyfitPtWorkflowSettings($db, $instId)]);
        }
    }

    // ---------------- Sessions list ----------------
    if ($path === '/enterprise/pt/sessions' && $method === 'GET') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $role = oxyfitScopeRoleKey($user);
        $params = [];
        $where = ['s.institutionId = ?'];
        $params[] = $instId;
        if ($role === 'member') {
            $ids = function_exists('oxyfitPtMemberIdentifiers') ? oxyfitPtMemberIdentifiers($db, $user) : [(string)($user['linkedStudentId'] ?? '')];
            $ids = array_values(array_filter($ids, static fn($v) => $v !== ''));
            if (empty($ids)) {
                jsonResponse(['success' => true, 'sessions' => []]);
            }
            $where[] = 's.memberId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            foreach ($ids as $id) $params[] = $id;
        } elseif ($role === 'staff') {
            $where[] = 's.trainerId = ?';
            $params[] = (string)($user['id'] ?? '');
        } elseif (!isRootUser($user) && !isTenantAdmin($user)) {
            $scoped = getScopedBranchIds($user, $db);
            if (is_array($scoped)) {
                $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                if (empty($clean)) $where[] = '1=0';
                else {
                    $where[] = 's.branchId IN (' . implode(',', array_fill(0, count($clean), '?')) . ')';
                    foreach ($clean as $b) $params[] = $b;
                }
            }
        }
        if (!empty($_GET['status'])) { $where[] = 'COALESCE(s.confirmationStatus, s.status) = ?'; $params[] = (string)$_GET['status']; }
        if (!empty($_GET['trainerId']) && in_array($role, ['root', 'admin', 'global_manager', 'branch_manager'], true)) { $where[] = 's.trainerId = ?'; $params[] = (string)$_GET['trainerId']; }
        if (!empty($_GET['from'])) { $where[] = 's.sessionDate >= ?'; $params[] = (string)$_GET['from']; }
        if (!empty($_GET['to'])) { $where[] = 's.sessionDate <= ?'; $params[] = (string)$_GET['to']; }
        if (!empty($_GET['pending'])) { $where[] = "COALESCE(s.confirmationStatus,'') IN ('awaiting_client_confirmation','awaiting_completion_confirmation','client_disputed','escalated')"; }
        $pagination = null;
        $limitSql = 'LIMIT 500';
        if (isset($_GET['page'])) {
            require_once __DIR__ . '/../../includes/pagination.php';
            $p = oxyfitListParams($_GET, ['sessionDate' => 's.sessionDate'], 'sessionDate');
            $cnt = $db->prepare("SELECT COUNT(*) FROM pt_sessions s WHERE " . implode(' AND ', $where));
            $cnt->execute($params);
            $pagination = oxyfitListMeta($p, (int)$cnt->fetchColumn());
            $limitSql = 'LIMIT ' . (int)$p['pageSize'] . ' OFFSET ' . (int)(($p['page'] - 1) * $p['pageSize']);
        }
        $stmt = $db->prepare("SELECT s.*, COALESCE(c.name, s.memberId) AS clientName, COALESCE(u.name, s.trainerId) AS trainerName FROM pt_sessions s LEFT JOIN students c ON (c.id = s.memberId OR c.studentId = s.memberId) AND c.institutionId = s.institutionId LEFT JOIN users u ON u.id = s.trainerId WHERE " . implode(' AND ', $where) . " ORDER BY s.sessionDate DESC, s.startTime DESC, s.id DESC {$limitSql}");
        $stmt->execute($params);
        $sessions = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($sessions as &$s) {
            $s['displayStatus'] = oxyfitPtDisplayStatus($s);
            $s['status'] = (string)($s['confirmationStatus'] ?: ($s['status'] ?? 'scheduled'));
            $s['confirmationStatus'] = $s['status'];
        }
        unset($s);
        jsonResponse(['success' => true, 'sessions' => $sessions] + ($pagination ? ['pagination' => $pagination] : []));
    }

    // ---------------- Schedule session ----------------
    if ($path === '/enterprise/pt/sessions/schedule' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $assignmentId = trim((string)($body['assignmentId'] ?? ''));
        if ($assignmentId === '') jsonError('assignmentId is required.', 400);
        $st = $db->prepare("SELECT * FROM pt_assignments WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$assignmentId, $instId]);
        $assignment = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!$assignment) jsonError('Assignment not found.', 404);
        $role = oxyfitScopeRoleKey($user);
        $isAssignedTrainer = (string)($assignment['trainerId'] ?? '') === (string)($user['id'] ?? '');
        $isManager = isRootUser($user) || isTenantAdmin($user) || in_array($role, ['global_manager', 'branch_manager'], true) || hasPermission($user, 'pt', 'manage');
        if (!$isAssignedTrainer && !$isManager) jsonError('403 Forbidden. Only the assigned trainer or an authorised manager can schedule this session.', 403);
        if ($isAssignedTrainer && !$isManager) oxyfitEntPtBranchCheck($db, $user, (string)($assignment['branchId'] ?? 'HQ'), $instId);
        if (strtolower((string)($assignment['status'] ?? '')) !== 'active') jsonError('Sessions can only be scheduled for an active assignment.', 400);
        if (empty($body['sessionDate'])) $body['sessionDate'] = oxyfitLocalDate(oxyfitResolveTimezone($db, [], (string)($assignment['branchId'] ?? ''), $instId)['timezone']);
        try {
            $session = oxyfitPtScheduleSession($db, $assignment, $body, $user);
            logAudit('pt', 'session_scheduled', 'pt_session', (string)$session['id'], "PT session scheduled for {$session['sessionDate']}; awaiting client confirmation.", ['assignmentId' => $assignmentId], $user, $instId, (string)($assignment['branchId'] ?? 'HQ'));
            jsonResponse(['success' => true, 'session' => $session, 'message' => 'Session scheduled and client notified for confirmation.'], 201);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }

    // ---------------- Session detail + actions ----------------
    if (preg_match('#^/enterprise/pt/sessions/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $session = oxyfitPtSessionState($db, $m[1], $instId);
        if (!$session) jsonError('Session not found.', 404);
        $role = oxyfitScopeRoleKey($user);
        if ($role === 'member') {
            $ids = function_exists('oxyfitPtMemberIdentifiers') ? oxyfitPtMemberIdentifiers($db, $user) : [(string)($user['linkedStudentId'] ?? '')];
            if (!in_array((string)$session['memberId'], array_map('strval', $ids), true)) jsonError('403 Forbidden. This session does not belong to you.', 403);
        } elseif ($role === 'staff') {
            if ((string)($session['trainerId'] ?? '') !== (string)($user['id'] ?? '')) jsonError('403 Forbidden. Session is not assigned to you.', 403);
        } else {
            oxyfitEntPtBranchCheck($db, $user, (string)($session['branchId'] ?? 'HQ'), $instId);
        }
        $eStmt = $db->prepare("SELECT * FROM pt_session_events WHERE sessionId = ? AND institutionId = ? ORDER BY createdAt ASC LIMIT 300");
        $eStmt->execute([$m[1], $instId]);
        $dStmt = $db->prepare("SELECT * FROM pt_session_disputes WHERE sessionId = ? AND institutionId = ? ORDER BY createdAt DESC");
        $dStmt->execute([$m[1], $instId]);
        jsonResponse(['success' => true, 'session' => $session, 'events' => $eStmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'disputes' => $dStmt->fetchAll(PDO::FETCH_ASSOC) ?: []]);
    }

    if (preg_match('#^/enterprise/pt/sessions/([A-Za-z0-9_-]+)/action$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $action = strtolower(trim((string)($body['action'] ?? '')));
        if ($action === '') jsonError('Action is required.', 400);
        try {
            $updated = oxyfitPtSessionTransition($db, $m[1], $action, $body, $user);
            $newStatus = (string)($updated['confirmationStatus'] ?? $updated['status'] ?? '');
            logAudit('pt', 'session_' . $action, 'pt_session', $m[1], "PT session action '{$action}' applied; state now {$newStatus}.", ['action' => $action, 'toStatus' => $newStatus], $user, (string)($updated['institutionId'] ?? ''), (string)($updated['branchId'] ?? null));
            jsonResponse(['success' => true, 'session' => $updated, 'status' => $newStatus]);
        } catch (RuntimeException $e) {
            $isForbidden = strpos($e->getMessage(), '403 Forbidden') === 0;
            jsonError(oxyfitPublicErrorMessage($e), $isForbidden ? 403 : 400);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }

    // ---------------- Disputes ----------------
    if ($path === '/enterprise/pt/disputes' && $method === 'GET') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if (!isRootUser($user) && !isTenantAdmin($user) && !in_array(oxyfitScopeRoleKey($user), ['global_manager', 'branch_manager'], true) && !hasPermission($user, 'pt', 'approve')) {
            jsonError('403 Forbidden. Manager authority required to view disputes.', 403);
        }
        $params = [$instId];
        $where = ['d.institutionId = ?'];
        if (!empty($_GET['status'])) { $where[] = 'd.status = ?'; $params[] = (string)$_GET['status']; }
        if (!isRootUser($user) && !isTenantAdmin($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
            $scoped = getScopedBranchIds($user, $db);
            if (is_array($scoped)) {
                $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                if (empty($clean)) $where[] = '1=0';
                else { $where[] = 's.branchId IN (' . implode(',', array_fill(0, count($clean), '?')) . ')'; foreach ($clean as $b) $params[] = $b; }
            }
        }
        $stmt = $db->prepare("SELECT d.*, s.sessionDate, s.trainerId, s.memberId, s.branchId AS sessionBranchId, s.confirmationStatus FROM pt_session_disputes d LEFT JOIN pt_sessions s ON s.id = d.sessionId WHERE " . implode(' AND ', $where) . " ORDER BY d.createdAt DESC LIMIT 300");
        $stmt->execute($params);
        jsonResponse(['success' => true, 'disputes' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []]);
    }

    if (preg_match('#^/enterprise/pt/disputes/([A-Za-z0-9_-]+)/resolve$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if (!isRootUser($user) && !isTenantAdmin($user) && !in_array(oxyfitScopeRoleKey($user), ['global_manager', 'branch_manager'], true) && !hasPermission($user, 'pt', 'approve')) {
            jsonError('403 Forbidden. Manager authority required to resolve disputes.', 403);
        }
        $st = $db->prepare("SELECT * FROM pt_session_disputes WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) jsonError('Dispute not found.', 404);
        $resolution = trim((string)($body['resolution'] ?? ''));
        if ($resolution === '') jsonError('Resolution note is required.', 400);
        $outcome = strtolower(trim((string)($body['outcome'] ?? 'completed')));
        if (!in_array($outcome, ['completed', 'cancelled', 'client_absent', 'trainer_absent'], true)) $outcome = 'completed';
        try {
            $session = oxyfitPtSessionTransition($db, (string)$d['sessionId'], 'manager_complete', ['note' => $resolution, 'outcome' => $outcome], $user);
            $now = date('c');
            $db->prepare("UPDATE pt_session_disputes SET status = 'resolved', resolution = ?, resolvedBy = ?, resolvedAt = ?, updatedAt = ? WHERE id = ?")->execute([$resolution, (string)($user['id'] ?? ''), $now, $now, $m[1]]);
            logAudit('pt', 'dispute_resolved', 'pt_session_dispute', $m[1], "Dispute resolved with outcome {$outcome}: {$resolution}", ['sessionId' => $d['sessionId'], 'outcome' => $outcome], $user, $instId);
            jsonResponse(['success' => true, 'session' => $session]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }

    // ---------------- Deadlines + trainer gate ----------------
    if ($path === '/enterprise/pt/workflow/process-deadlines' && $method === 'POST') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if (!isRootUser($user) && !isTenantAdmin($user) && !in_array(oxyfitScopeRoleKey($user), ['global_manager', 'branch_manager'], true) && !hasPermission($user, 'pt', 'manage')) {
            jsonError('403 Forbidden. Manager authority required to process PT deadlines.', 403);
        }
        $result = oxyfitPtProcessDeadlines($db, $instId, trim((string)($_GET['sessionId'] ?? '')) ?: null);
        logAudit('pt', 'deadlines_processed', 'pt_workflow', $instId, 'PT confirmation deadlines processed.', $result, $user, $instId);
        jsonResponse(['success' => true, 'result' => $result]);
    }
    if ($path === '/enterprise/pt/trainer-gate' && $method === 'GET') {
        $user = requireAuth();
        if (!isRootUser($user) && !isTenantAdmin($user) && !in_array(oxyfitScopeRoleKey($user), ['global_manager', 'branch_manager'], true) && !hasPermission($user, 'pt', 'manage')) {
            jsonError('403 Forbidden.', 403);
        }
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $trainerId = trim((string)($_GET['trainerId'] ?? ''));
        if ($trainerId === '') jsonError('trainerId is required.', 400);
        jsonResponse(['success' => true, 'gate' => oxyfitPtTrainerPendingGate($db, $trainerId, $instId)]);
    }

    // ---------------- Packages ----------------
    if ($path === '/enterprise/pt/packages' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            oxyfitEntPtRequireFin($user, 'pt_finance', 'view');
            $params = [];
            $where = oxyfitEntPtInvoiceScope($db, $user, $params, 'p', ['branch' => trim((string)($_GET['branch'] ?? 'all'))]);
            $where .= " AND p.status <> 'archived'";
            $st = $db->prepare("SELECT p.* FROM pt_packages p WHERE {$where} ORDER BY p.createdAt DESC LIMIT 300");
            $st->execute($params);
            jsonResponse(['success' => true, 'packages' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        oxyfitEntPtRequireFin($user, 'pt_finance', 'create');
        $body = getJsonBody();
        $name = oxyfitSafeText($body['name'] ?? '', 160);
        if ($name === '') jsonError('Package name is required.', 400);
        $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($user['branchId'] ?? 'HQ')), $instId);
        oxyfitEntPtBranchCheck($db, $user, $branchId, $instId);
        $id = generateUuid('ptpkg');
        $now = date('c');
        $db->prepare("INSERT INTO pt_packages (id, institutionId, branchId, name, sessionCount, price, validityDays, trainerId, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)")
            ->execute([$id, $instId, $branchId, $name, max(0, (int)($body['sessionCount'] ?? 0)), max(0, round((float)($body['price'] ?? 0), 2)), max(1, (int)($body['validityDays'] ?? 90)), trim((string)($body['trainerId'] ?? '')) ?: null, $now, $now]);
        logAudit('pt_finance', 'package_created', 'pt_package', $id, "PT package '{$name}' created.", ['price' => (float)($body['price'] ?? 0), 'sessionCount' => (int)($body['sessionCount'] ?? 0)], $user, $instId, $branchId);
        jsonResponse(['success' => true, 'id' => $id], 201);
    }
    if (preg_match('#^/enterprise/pt/packages/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_finance', $method === 'DELETE' ? 'edit' : 'edit');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM pt_packages WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $pkg = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pkg) jsonError('Package not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($pkg['branchId'] ?? 'HQ'), $instId);
        if ($method === 'DELETE') {
            $db->prepare("UPDATE pt_packages SET status = 'archived', updatedAt = ? WHERE id = ?")->execute([date('c'), $pkg['id']]);
            logAudit('pt_finance', 'package_archived', 'pt_package', (string)$pkg['id'], "PT package '{$pkg['name']}' archived.", [], $user, $instId, (string)($pkg['branchId'] ?? null));
            jsonResponse(['success' => true]);
        }
        $body = getJsonBody();
        $db->prepare("UPDATE pt_packages SET name = ?, sessionCount = ?, price = ?, validityDays = ?, trainerId = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([
                oxyfitSafeText($body['name'] ?? $pkg['name'], 160) ?: $pkg['name'],
                array_key_exists('sessionCount', $body) ? max(0, (int)$body['sessionCount']) : $pkg['sessionCount'],
                array_key_exists('price', $body) ? max(0, round((float)$body['price'], 2)) : $pkg['price'],
                array_key_exists('validityDays', $body) ? max(1, (int)$body['validityDays']) : $pkg['validityDays'],
                array_key_exists('trainerId', $body) ? (trim((string)$body['trainerId']) ?: null) : $pkg['trainerId'],
                in_array(($body['status'] ?? $pkg['status']), ['active', 'inactive', 'archived'], true) ? ($body['status'] ?? $pkg['status']) : $pkg['status'],
                date('c'), $pkg['id'], $instId,
            ]);
        logAudit('pt_finance', 'package_updated', 'pt_package', (string)$pkg['id'], "PT package '{$pkg['name']}' updated.", [], $user, $instId, (string)($pkg['branchId'] ?? null));
        jsonResponse(['success' => true]);
    }

    // ---------------- PT client invoices ----------------
    if ($path === '/enterprise/pt/client-invoices' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $role = oxyfitScopeRoleKey($user);
        if ($method === 'GET') {
            if ($role !== 'member') oxyfitEntPtRequireFin($user, 'pt_finance', 'view');
            $params = [];
            $where = oxyfitEntPtInvoiceScope($db, $user, $params, 'i', ['branch' => trim((string)($_GET['branch'] ?? 'all'))]);
            if (!empty($_GET['status'])) { $where .= ' AND i.status = ?'; $params[] = (string)$_GET['status']; }
            if (!empty($_GET['trainerId'])) { $where .= ' AND i.trainerId = ?'; $params[] = (string)$_GET['trainerId']; }
            if (!empty($_GET['q'])) {
                $q = '%' . trim((string)$_GET['q']) . '%';
                $where .= ' AND (i.invoiceNo LIKE ? OR i.clientName LIKE ? OR i.clientEmail LIKE ? OR i.clientPhone LIKE ?)';
                array_push($params, $q, $q, $q, $q);
            }
            $st = $db->prepare("SELECT i.* FROM pt_client_invoices i WHERE {$where} ORDER BY i.createdAt DESC LIMIT 500");
            $st->execute($params);
            jsonResponse(['success' => true, 'invoices' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        oxyfitEntPtRequireFin($user, 'pt_finance', 'create');
        $body = getJsonBody();
        $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($user['branchId'] ?? 'HQ')), $instId);
        oxyfitEntPtBranchCheck($db, $user, $branchId, $instId);
        $body['branchId'] = $branchId;
        try {
            $inv = oxyfitPtCreateClientInvoice($db, $body, $user);
            jsonResponse(['success' => true, 'invoice' => $inv], 201);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
    if ($path === '/enterprise/pt/client-invoices/export' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_finance', 'export');
        $params = [];
        $where = oxyfitEntPtInvoiceScope($db, $user, $params, 'i', ['branch' => trim((string)($_GET['branch'] ?? 'all'))]);
        if (!empty($_GET['status'])) { $where .= ' AND i.status = ?'; $params[] = (string)$_GET['status']; }
        $st = $db->prepare("SELECT i.invoiceNo, i.clientName, i.clientEmail, i.trainerId, i.invoiceType, i.issueDate, i.dueDate, i.subtotal, i.discount, i.taxAmount, i.total, i.paidAmount, i.balance, i.currency, i.status, i.branchId FROM pt_client_invoices i WHERE {$where} ORDER BY i.createdAt DESC LIMIT 5000");
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_NUM) ?: [];
        logAudit('pt_finance', 'invoices_exported', 'pt_client_invoice', '', 'PT client invoices exported (' . count($rows) . ' rows).', ['rows' => count($rows)], $user);
        oxyfitEntCsvResponse('oxyfit_pt_invoices.csv', ['Invoice No', 'Client', 'Email', 'Trainer', 'Type', 'Issue Date', 'Due Date', 'Subtotal', 'Discount', 'Tax', 'Total', 'Paid', 'Balance', 'Currency', 'Status', 'Branch'], $rows);
    }
    if (preg_match('#^/enterprise/pt/client-invoices/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $inv = oxyfitPtGetClientInvoice($db, $m[1], $instId);
        if (!$inv) jsonError('PT invoice not found.', 404);
        $role = oxyfitScopeRoleKey($user);
        if ($role === 'member') {
            $ids = function_exists('oxyfitPtMemberIdentifiers') ? oxyfitPtMemberIdentifiers($db, $user) : [(string)($user['linkedStudentId'] ?? '')];
            if (!in_array((string)$inv['memberId'], array_map('strval', $ids), true)) jsonError('403 Forbidden. This invoice does not belong to you.', 403);
        } else {
            oxyfitEntPtRequireFin($user, 'pt_finance', 'view');
            oxyfitEntPtBranchCheck($db, $user, (string)($inv['branchId'] ?? 'HQ'), $instId);
        }
        jsonResponse(['success' => true, 'invoice' => $inv]);
    }
    if (preg_match('#^/enterprise/pt/client-invoices/([A-Za-z0-9_-]+)/payments$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_finance', 'edit');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $inv = oxyfitPtGetClientInvoice($db, $m[1], $instId);
        if (!$inv) jsonError('PT invoice not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($inv['branchId'] ?? 'HQ'), $instId);
        try {
            $updated = oxyfitPtRecordPayment($db, $m[1], getJsonBody(), $user);
            jsonResponse(['success' => true, 'invoice' => $updated]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
    if (preg_match('#^/enterprise/pt/client-invoices/([A-Za-z0-9_-]+)/cancel$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_finance', 'approve');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $inv = oxyfitPtGetClientInvoice($db, $m[1], $instId);
        if (!$inv) jsonError('PT invoice not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($inv['branchId'] ?? 'HQ'), $instId);
        try {
            jsonResponse(['success' => true, 'invoice' => oxyfitPtCancelClientInvoice($db, $m[1], getJsonBody(), $user)]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }

    // ---------------- Trainer leave ----------------
    if ($path === '/enterprise/pt/leave') {
        $user = requireAuth();
        if (oxyfitScopeRoleKey($user) === 'member') jsonError('403 Forbidden.', 403);
        try {
            if ($method === 'GET') {
                jsonResponse(['success' => true, 'leave' => oxyfitPtLeaveList($db, $user, ['trainerId' => $_GET['trainerId'] ?? '', 'status' => $_GET['status'] ?? ''])]);
            }
            if ($method === 'POST') {
                jsonResponse(['success' => true, 'leave' => oxyfitPtLeaveRequest($db, getJsonBody(), $user)], 201);
            }
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
    if (preg_match('#^/enterprise/pt/leave/([A-Za-z0-9_-]+)/(approve|reject|cancel)$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (oxyfitScopeRoleKey($user) === 'member') jsonError('403 Forbidden.', 403);
        try {
            jsonResponse(['success' => true, 'leave' => oxyfitPtLeaveDecide($db, $m[1], $m[2], getJsonBody(), $user)]);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }

    if (preg_match('#^/enterprise/pt/client-invoices/([A-Za-z0-9_-]+)/(refund|adjust)$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_finance', 'approve');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $inv = oxyfitPtGetClientInvoice($db, $m[1], $instId);
        if (!$inv) jsonError('PT invoice not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($inv['branchId'] ?? 'HQ'), $instId);
        $body = getJsonBody();
        if ($m[2] === 'adjust' && empty($body['type'])) $body['type'] = 'adjustment';
        try {
            $updated = oxyfitPtRefundOrAdjust($db, $m[1], $body, $user);
            jsonResponse(['success' => true, 'invoice' => $updated]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
    if (preg_match('#^/enterprise/pt/client-invoices/([A-Za-z0-9_-]+)/pdf$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $inv = oxyfitPtGetClientInvoice($db, $m[1], $instId);
        if (!$inv) jsonError('PT invoice not found.', 404);
        $role = oxyfitScopeRoleKey($user);
        if ($role === 'member') {
            $ids = function_exists('oxyfitPtMemberIdentifiers') ? oxyfitPtMemberIdentifiers($db, $user) : [(string)($user['linkedStudentId'] ?? '')];
            if (!in_array((string)$inv['memberId'], array_map('strval', $ids), true)) jsonError('403 Forbidden. This invoice does not belong to you.', 403);
        } else {
            oxyfitEntPtRequireFin($user, 'pt_finance', 'print');
            oxyfitEntPtBranchCheck($db, $user, (string)($inv['branchId'] ?? 'HQ'), $instId);
        }
        logAudit('pt_finance', 'invoice_pdf_downloaded', 'pt_client_invoice', (string)$inv['id'], "PT invoice {$inv['invoiceNo']} PDF downloaded.", [], $user, $instId, (string)($inv['branchId'] ?? null));
        oxyfitEntPdfResponse((string)$inv['invoiceNo'] . '.pdf', oxyfitPtClientInvoicePdf($inv), true);
    }
    if (preg_match('#^/enterprise/pt/client-invoices/([A-Za-z0-9_-]+)/email$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_finance', 'edit');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $inv = oxyfitPtGetClientInvoice($db, $m[1], $instId);
        if (!$inv) jsonError('PT invoice not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($inv['branchId'] ?? 'HQ'), $instId);
        $body = getJsonBody();
        if (!empty($body['email'])) $inv['clientEmail'] = trim((string)$body['email']);
        try {
            $res = oxyfitPtClientInvoiceEmail($db, $inv, $user);
            jsonResponse(['success' => true, 'message' => 'PT invoice emailed.', 'result' => $res]);
        } catch (Throwable $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }

    // ---------------- Trainer rates ----------------
    if ($path === '/enterprise/pt/trainer-rates' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_settlements', $method === 'GET' ? 'view' : 'create');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            $params = [$instId];
            $where = ['r.institutionId = ?'];
            if (!empty($_GET['trainerId'])) { $where[] = 'r.trainerId = ?'; $params[] = (string)$_GET['trainerId']; }
            if (!isRootUser($user) && !isTenantAdmin($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
                $scoped = getScopedBranchIds($user, $db);
                if (is_array($scoped)) {
                    $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                    if (empty($clean)) $where[] = '1=0';
                    else { $where[] = 'r.branchId IN (' . implode(',', array_fill(0, count($clean), '?')) . ')'; foreach ($clean as $b) $params[] = $b; }
                }
            }
            $st = $db->prepare("SELECT r.*, u.name AS trainerName FROM pt_trainer_rates r LEFT JOIN users u ON u.id = r.trainerId WHERE " . implode(' AND ', $where) . " ORDER BY r.createdAt DESC LIMIT 300");
            $st->execute($params);
            jsonResponse(['success' => true, 'rates' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        $body = getJsonBody();
        $trainerId = trim((string)($body['trainerId'] ?? ''));
        if ($trainerId === '') jsonError('trainerId is required.', 400);
        $t = $db->prepare("SELECT id, name, branchId FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
        $t->execute([$trainerId, $instId]);
        $trainer = $t->fetch(PDO::FETCH_ASSOC);
        if (!$trainer) jsonError('Trainer not found.', 404);
        $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($trainer['branchId'] ?? $user['branchId'] ?? 'HQ')), $instId);
        oxyfitEntPtBranchCheck($db, $user, $branchId, $instId);
        $id = generateUuid('ptrate');
        $now = date('c');
        $db->prepare("INSERT INTO pt_trainer_rates (id, institutionId, branchId, trainerId, sessionRate, commissionPct, monthlyRetainer, effectiveFrom, effectiveTo, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)")
            ->execute([$id, $instId, $branchId, $trainerId, max(0, round((float)($body['sessionRate'] ?? 0), 2)), max(0, min(100, (float)($body['commissionPct'] ?? 0))), max(0, round((float)($body['monthlyRetainer'] ?? 0), 2)), trim((string)($body['effectiveFrom'] ?? '')) ?: date('Y-m-d'), trim((string)($body['effectiveTo'] ?? '')) ?: null, $now, $now]);
        logAudit('pt_settlements', 'trainer_rate_created', 'pt_trainer_rate', $id, "PT compensation rate created for {$trainer['name']}.", ['trainerId' => $trainerId], $user, $instId, $branchId);
        jsonResponse(['success' => true, 'id' => $id], 201);
    }
    if (preg_match('#^/enterprise/pt/trainer-rates/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH'], true)) {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_settlements', 'edit');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM pt_trainer_rates WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $rate = $st->fetch(PDO::FETCH_ASSOC);
        if (!$rate) jsonError('Rate not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($rate['branchId'] ?? 'HQ'), $instId);
        $body = getJsonBody();
        $db->prepare("UPDATE pt_trainer_rates SET sessionRate = ?, commissionPct = ?, monthlyRetainer = ?, effectiveFrom = ?, effectiveTo = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([
                array_key_exists('sessionRate', $body) ? max(0, round((float)$body['sessionRate'], 2)) : $rate['sessionRate'],
                array_key_exists('commissionPct', $body) ? max(0, min(100, (float)$body['commissionPct'])) : $rate['commissionPct'],
                array_key_exists('monthlyRetainer', $body) ? max(0, round((float)$body['monthlyRetainer'], 2)) : $rate['monthlyRetainer'],
                array_key_exists('effectiveFrom', $body) ? (trim((string)$body['effectiveFrom']) ?: $rate['effectiveFrom']) : $rate['effectiveFrom'],
                array_key_exists('effectiveTo', $body) ? (trim((string)$body['effectiveTo']) ?: null) : $rate['effectiveTo'],
                in_array(($body['status'] ?? $rate['status']), ['active', 'inactive'], true) ? ($body['status'] ?? $rate['status']) : $rate['status'],
                date('c'), $rate['id'], $instId,
            ]);
        logAudit('pt_settlements', 'trainer_rate_updated', 'pt_trainer_rate', (string)$rate['id'], 'PT compensation rate updated.', [], $user, $instId, (string)($rate['branchId'] ?? null));
        jsonResponse(['success' => true]);
    }

    // ---------------- Trainer settlements ----------------
    if ($path === '/enterprise/pt/settlements' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            oxyfitEntPtRequireFin($user, 'pt_settlements', 'view');
            $params = [$instId];
            $where = ['s.institutionId = ?'];
            if (!empty($_GET['status'])) { $where[] = 's.status = ?'; $params[] = (string)$_GET['status']; }
            if (!empty($_GET['trainerId'])) { $where[] = 's.trainerId = ?'; $params[] = (string)$_GET['trainerId']; }
            if (!isRootUser($user) && !isTenantAdmin($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
                $scoped = getScopedBranchIds($user, $db);
                if (is_array($scoped)) {
                    $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                    if (empty($clean)) $where[] = '1=0';
                    else { $where[] = 's.branchId IN (' . implode(',', array_fill(0, count($clean), '?')) . ')'; foreach ($clean as $b) $params[] = $b; }
                }
            }
            $st = $db->prepare("SELECT s.* FROM pt_trainer_settlements s WHERE " . implode(' AND ', $where) . " ORDER BY s.createdAt DESC LIMIT 500");
            $st->execute($params);
            jsonResponse(['success' => true, 'settlements' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        oxyfitEntPtRequireFin($user, 'pt_settlements', 'create');
        $body = getJsonBody();
        $trainerId = trim((string)($body['trainerId'] ?? ''));
        if ($trainerId === '') jsonError('trainerId is required.', 400);
        $t = $db->prepare("SELECT id, branchId FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
        $t->execute([$trainerId, $instId]);
        $tr = $t->fetch(PDO::FETCH_ASSOC);
        if (!$tr) jsonError('Trainer not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($body['branchId'] ?? ($tr['branchId'] ?? 'HQ')), $instId);
        try {
            $s = oxyfitPtGenerateSettlement($db, $body, $user);
            jsonResponse(['success' => true, 'settlement' => $s], 201);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
    if (preg_match('#^/enterprise/pt/settlements/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_settlements', 'view');
        $s = oxyfitPtGetSettlement($db, $m[1], (string)($user['institutionId'] ?? 'inst_default'));
        if (!$s) jsonError('Settlement not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($s['branchId'] ?? 'HQ'), (string)($user['institutionId'] ?? 'inst_default'));
        jsonResponse(['success' => true, 'settlement' => $s]);
    }
    if (preg_match('#^/enterprise/pt/settlements/([A-Za-z0-9_-]+)/(approve|reject|mark_paid|reopen)$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        $act = $m[2];
        $perm = in_array($act, ['approve', 'reject'], true) ? 'approve' : ($act === 'reopen' ? 'manage' : 'edit');
        oxyfitEntPtRequireFin($user, 'pt_settlements', $perm);
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $s = oxyfitPtGetSettlement($db, $m[1], $instId);
        if (!$s) jsonError('Settlement not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($s['branchId'] ?? 'HQ'), $instId);
        try {
            $updated = oxyfitPtSettlementTransition($db, $m[1], $act, getJsonBody(), $user);
            jsonResponse(['success' => true, 'settlement' => $updated]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if (preg_match('#^/enterprise/pt/settlements/([A-Za-z0-9_-]+)/pdf$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_settlements', 'print');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $s = oxyfitPtGetSettlement($db, $m[1], $instId);
        if (!$s) jsonError('Settlement not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($s['branchId'] ?? 'HQ'), $instId);
        logAudit('pt_settlements', 'settlement_pdf_downloaded', 'pt_trainer_settlement', (string)$s['id'], "Trainer settlement statement {$s['settlementNo']} PDF downloaded.", [], $user, $instId, (string)($s['branchId'] ?? null));
        oxyfitEntPdfResponse((string)$s['settlementNo'] . '.pdf', oxyfitPtSettlementPdf($s), true);
    }
    if (preg_match('#^/enterprise/pt/settlements/([A-Za-z0-9_-]+)/email$#', $path, $m) && $method === 'POST') {
        require_once __DIR__ . '/../../includes/services/invoices.php';
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_settlements', 'print');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $s = oxyfitPtGetSettlement($db, $m[1], $instId);
        if (!$s) jsonError('Settlement not found.', 404);
        oxyfitEntPtBranchCheck($db, $user, (string)($s['branchId'] ?? 'HQ'), $instId);
        $u = $db->prepare("SELECT email, name FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
        $u->execute([$s['trainerId'], $instId]);
        $tr = $u->fetch(PDO::FETCH_ASSOC) ?: [];
        $to = trim((string)($tr['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) jsonError('The trainer has no valid email address.', 400);
        $res = oxyfitSendBrandedPdfEmail($db, $instId, (string)($s['branchId'] ?? 'HQ'), $to, (string)($tr['name'] ?? ''), 'Trainer settlement statement ' . $s['settlementNo'], '<p>Your settlement statement <strong>' . htmlspecialchars((string)$s['settlementNo'], ENT_QUOTES, 'UTF-8') . '</strong> is attached. This is a payout statement, not a tax invoice.</p>', $s['settlementNo'] . '.pdf', oxyfitPtSettlementPdf($s));
        if (empty($res['success'])) jsonError((string)($res['error'] ?? 'Email delivery is not configured.'), 502);
        logAudit('pt_settlements', 'settlement_emailed', 'pt_trainer_settlement', (string)$s['id'], "Settlement {$s['settlementNo']} emailed to the trainer.", [], $user, $instId, (string)($s['branchId'] ?? null));
        jsonResponse(['success' => true, 'message' => 'Statement emailed.']);
    }
    if ($path === '/enterprise/pt/finance/summary' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntPtRequireFin($user, 'pt_finance', 'view');
        $filters = ['branch' => trim((string)($_GET['branch'] ?? 'all'))];
        if (!isRootUser($user) && !isTenantAdmin($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
            $scoped = getScopedBranchIds($user, $db);
            if (is_array($scoped)) {
                $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                if (count($clean) === 1) $filters['branch'] = $clean[0];
            }
        }
        jsonResponse(['success' => true, 'summary' => oxyfitPtFinanceSummary($db, $user, $filters)]);
    }
}
