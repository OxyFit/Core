<?php
/**
 * Enterprise CRM routes: teams, lead ownership/handover, follow-ups & calendar,
 * activities/attachments, custom fields, campaigns, saved views, automation, reports,
 * import/export and bulk operations.
 */

require_once __DIR__ . '/enterprise_common.php';
require_once __DIR__ . '/../../includes/services/crm_enterprise.php';
require_once __DIR__ . '/../../includes/services/crm.php';

function oxyfitEntCrmCan(array $user, string $action, string $module = 'enquiries'): bool {
    return oxyfitEntCan($user, $module, $action, 'enquiries');
}

function oxyfitEntCrmGeo(PDO $db, array $user, array $body): void {
    // Non-restricted users pass immediately with no logging; restricted salespersons are validated.
    oxyfitGeoRequireSales($db, $user, $body);
}

function handleEnterpriseCrmRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;

    // ---------------- Lead code format (ROOT only) ----------------
    if ($path === '/enterprise/crm/lead-code-format') {
        $user = requireRoot();
        if ($method === 'GET') {
            $cfg = oxyfitLeadCodeConfig($db);
            jsonResponse(['success' => true, 'config' => $cfg, 'preview' => oxyfitLeadCodeRender($cfg, 1, 'HQ')]);
        }
        if ($method === 'PUT' || $method === 'POST') {
            $body = getJsonBody();
            if (!empty($body['previewOnly'])) {
                $cfg = oxyfitLeadCodeNormalize($body, oxyfitLeadCodeConfig($db));
                if (!empty($cfg['errors'])) jsonError(implode(' ', $cfg['errors']), 400);
                unset($cfg['errors']);
                jsonResponse(['success' => true, 'config' => $cfg, 'preview' => oxyfitLeadCodeRender($cfg, 1, 'HQ')]);
            }
            try {
                $cfg = oxyfitLeadCodeSaveConfig($db, $body, $user);
            } catch (InvalidArgumentException $e) {
                jsonError(oxyfitPublicErrorMessage($e), 400);
            }
            jsonResponse(['success' => true, 'config' => $cfg, 'preview' => oxyfitLeadCodeRender($cfg, 1, 'HQ'), 'message' => 'Lead code format saved. Already-issued codes are unchanged.']);
        }
    }

    // ---------------- Assignable CRM users (never ROOT/platform/members) ----------------
    if ($path === '/enterprise/crm/assignees' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $branchIds = (isRootUser($user) || isTenantAdmin($user)) ? [] : array_map('strval', (array)getScopedBranchIds($user));
        jsonResponse(['success' => true, 'users' => oxyfitCrmAssignableUsers($db, $instId, $branchIds)]);
    }

    // ---------------- Pipelines, stages and Kanban board ----------------
    if ($path === '/enterprise/crm/pipelines' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $pipelines = oxyfitCrmPipelines($db, $instId);
        foreach ($pipelines as &$p) $p['stages'] = oxyfitCrmStages($db, $instId, (string)$p['pipelineKey']);
        unset($p);
        jsonResponse(['success' => true, 'pipelines' => $pipelines]);
    }
    if ($path === '/enterprise/crm/board' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $pipelineKey = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($_GET['pipeline'] ?? 'default'))) ?: 'default';
        try {
            $board = oxyfitCrmBoard($db, $user, $pipelineKey, trim((string)($_GET['branch'] ?? 'all')) ?: 'all', [
                'ownerId' => $_GET['ownerId'] ?? '', 'priority' => $_GET['priority'] ?? '', 'source' => $_GET['source'] ?? '', 'q' => $_GET['q'] ?? '',
            ]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 404);
        }
        jsonResponse(['success' => true, 'board' => $board]);
    }
    if ($path === '/enterprise/crm/board/move' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'edit');
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $enquiryId = trim((string)($body['enquiryId'] ?? ''));
        $toStage = trim((string)($body['toStage'] ?? ''));
        if ($enquiryId === '' || $toStage === '') jsonError('Lead and target stage are required.', 400);
        try {
            $result = oxyfitCrmMoveStage($db, $user, $enquiryId, $toStage, $body);
        } catch (OutOfBoundsException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 404);
        } catch (DomainException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 403);
        } catch (LengthException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 409, ['code' => 'stage_conflict']);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 422);
        }
        jsonResponse(['success' => true] + $result);
    }
    if ($path === '/enterprise/crm/stages' && in_array($method, ['POST', 'PUT'], true)) {
        $user = requireAuth();
        if (!isRootUser($user) && !isTenantAdmin($user) && oxyfitScopeRoleKey($user) !== 'global_manager' && !hasPermission($user, 'enquiries', 'configure')) {
            jsonError("403 Forbidden. Missing permission 'enquiries:configure'.", 403);
        }
        $body = getJsonBody();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        try {
            if (!empty($body['order']) && is_array($body['order'])) {
                oxyfitCrmReorderStages($db, $instId, (string)($body['pipelineKey'] ?? 'default'), $body['order'], $user);
                jsonResponse(['success' => true, 'stages' => oxyfitCrmStages($db, $instId, (string)($body['pipelineKey'] ?? 'default'))]);
            }
            $stage = oxyfitCrmSaveStage($db, $instId, $body, $user);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
        jsonResponse(['success' => true, 'stage' => $stage], $method === 'POST' && empty($body['id']) ? 201 : 200);
    }
    if (preg_match('#^/enterprise/crm/stages/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'DELETE') {
        $user = requireAuth();
        if (!isRootUser($user) && !isTenantAdmin($user) && oxyfitScopeRoleKey($user) !== 'global_manager' && !hasPermission($user, 'enquiries', 'configure')) {
            jsonError("403 Forbidden. Missing permission 'enquiries:configure'.", 403);
        }
        try {
            oxyfitCrmDeactivateStage($db, (string)($user['institutionId'] ?? 'inst_default'), $m[1], trim((string)($_GET['moveTo'] ?? '')), $user);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
        jsonResponse(['success' => true, 'message' => 'Stage removed.']);
    }

    // ---------------- Teams ----------------
    if ($path === '/enterprise/crm/teams') {
        if ($method === 'GET') {
            $user = requireAuth();
            oxyfitEntRequire($user, 'crm_teams', 'view', 'enquiries');
            $params = [];
            $where = [oxyfitEntScopedWhere($db, $user, 't', true, $params, trim((string)($_GET['branch'] ?? 'all')))];
            if (!empty($_GET['status'])) { $where[] = 't.status = ?'; $params[] = (string)$_GET['status']; }
            $stmt = $db->prepare("SELECT t.* FROM crm_teams t WHERE " . implode(' AND ', $where) . " ORDER BY t.name ASC LIMIT 300");
            $stmt->execute($params);
            $teams = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($teams as &$t) {
                $m = $db->prepare("SELECT m.*, u.name AS userName, u.email AS userEmail, u.role AS userRole FROM crm_team_members m LEFT JOIN users u ON u.id = m.userId WHERE m.teamId = ? AND m.institutionId = ? ORDER BY m.createdAt ASC");
                $m->execute([$t['id'], $t['institutionId']]);
                $t['members'] = $m->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
            unset($t);
            jsonResponse(['success' => true, 'teams' => $teams]);
        }
        if ($method === 'POST') {
            $user = requireAuth();
            oxyfitEntRequire($user, 'crm_teams', 'create', 'enquiries');
            $body = getJsonBody();
            $instId = (string)($user['institutionId'] ?? 'inst_default');
            $name = oxyfitSafeText($body['name'] ?? '', 160);
            if ($name === '') jsonError('Team name is required.', 400);
            $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($user['branchId'] ?? 'HQ')), $instId);
            if (!isRootUser($user)) { $err = getBranchAccessError($user, $branchId, $instId); if ($err !== null) jsonError($err, 403); }
            $managerId = oxyfitCrmValidTeamManager($db, $body['managerUserId'] ?? '', $instId);
            try { $settings = oxyfitCrmTeamSettings($db, $instId, $body); } catch (InvalidArgumentException $e) { jsonError(oxyfitPublicErrorMessage($e), 400); }
            $id = generateUuid('crmteam');
            $now = date('c');
            $db->prepare("INSERT INTO crm_teams (id, institutionId, branchId, name, code, managerUserId, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)")
                ->execute([$id, $instId, $branchId, $name, oxyfitSafeText($body['code'] ?? '', 60) ?: null, $managerId, (string)($user['id'] ?? ''), $now, $now]);
            if ($settings) {
                $db->prepare("UPDATE crm_teams SET " . implode(', ', array_map(static fn($k) => "{$k} = ?", array_keys($settings))) . " WHERE id = ?")->execute(array_merge(array_values($settings), [$id]));
            }
            logAudit('crm_teams', 'team_created', 'crm_team', $id, "CRM team '{$name}' created.", ['branchId' => $branchId], $user, $instId, $branchId);
            jsonResponse(['success' => true, 'team' => ['id' => $id, 'name' => $name]], 201);
        }
    }
    if (preg_match('#^/enterprise/crm/teams/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM crm_teams WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $team = $st->fetch(PDO::FETCH_ASSOC);
        if (!$team) jsonError('Team not found.', 404);
        if (!isRootUser($user)) { $err = getBranchAccessError($user, (string)$team['branchId'], $instId); if ($err !== null) jsonError($err, 403); }
        if ($method === 'DELETE') {
            oxyfitEntRequire($user, 'crm_teams', 'delete', 'enquiries');
            $now = date('c');
            $db->prepare("UPDATE crm_teams SET status = 'archived', updatedAt = ? WHERE id = ?")->execute([$now, $team['id']]);
            $db->prepare("UPDATE crm_team_members SET status = 'inactive' WHERE teamId = ? AND institutionId = ?")->execute([$team['id'], $instId]);
            logAudit('crm_teams', 'team_archived', 'crm_team', (string)$team['id'], "CRM team '{$team['name']}' archived.", [], $user, $instId, (string)$team['branchId']);
            jsonResponse(['success' => true, 'message' => 'Team archived.']);
        }
        oxyfitEntRequire($user, 'crm_teams', 'edit', 'enquiries');
        $body = getJsonBody();
        $name = array_key_exists('name', $body) ? oxyfitSafeText($body['name'], 160) : (string)$team['name'];
        if ($name === '') jsonError('Team name is required.', 400);
        $status = array_key_exists('status', $body) && in_array($body['status'], ['active', 'inactive', 'archived'], true) ? $body['status'] : (string)$team['status'];
        $managerId = array_key_exists('managerUserId', $body) ? oxyfitCrmValidTeamManager($db, $body['managerUserId'], $instId) : $team['managerUserId'];
        try { $settings = oxyfitCrmTeamSettings($db, $instId, $body, $team); } catch (InvalidArgumentException $e) { jsonError(oxyfitPublicErrorMessage($e), 400); }
        $db->prepare("UPDATE crm_teams SET name = ?, code = ?, managerUserId = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$name, array_key_exists('code', $body) ? (oxyfitSafeText($body['code'], 60) ?: null) : $team['code'], $managerId, $status, date('c'), $team['id'], $instId]);
        if ($settings) {
            $db->prepare("UPDATE crm_teams SET " . implode(', ', array_map(static fn($k) => "{$k} = ?", array_keys($settings))) . " WHERE id = ? AND institutionId = ?")->execute(array_merge(array_values($settings), [$team['id'], $instId]));
        }
        logAudit('crm_teams', 'team_updated', 'crm_team', (string)$team['id'], "CRM team '{$name}' updated.", ['settings' => $settings], $user, $instId, (string)$team['branchId']);
        jsonResponse(['success' => true, 'message' => 'Team updated.']);
    }
    if ($path === '/enterprise/crm/teams/members' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_teams', 'manage', 'enquiries');
        $body = getJsonBody();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $teamId = trim((string)($body['teamId'] ?? ''));
        $userId = trim((string)($body['userId'] ?? ''));
        if ($teamId === '' || $userId === '') jsonError('Team and user are required.', 400);
        $t = $db->prepare("SELECT * FROM crm_teams WHERE id = ? AND institutionId = ? LIMIT 1");
        $t->execute([$teamId, $instId]);
        $team = $t->fetch(PDO::FETCH_ASSOC);
        if (!$team) jsonError('Team not found.', 404);
        if (!isRootUser($user)) { $err = getBranchAccessError($user, (string)$team['branchId'], $instId); if ($err !== null) jsonError($err, 403); }
        $u = oxyfitCrmUserSummary($db, $userId, $instId);
        if (!$u || !oxyfitIsCrmAssignableUser($u)) jsonError('User not found or cannot be assigned CRM work.', 400);
        $roleInTeam = in_array(($body['roleInTeam'] ?? 'member'), ['lead', 'member', 'manager'], true) ? $body['roleInTeam'] : 'member';
        try {
            $db->prepare("INSERT INTO crm_team_members (id, institutionId, teamId, userId, roleInTeam, status, createdAt) VALUES (?, ?, ?, ?, ?, 'active', ?)")
                ->execute([generateUuid('crmtm'), $instId, $teamId, (string)$u['id'], $roleInTeam, date('c')]);
        } catch (Throwable $e) {
            jsonError('User is already a member of this team.', 409);
        }
        logAudit('crm_teams', 'member_added', 'crm_team', $teamId, "User {$u['name']} added to team {$team['name']}.", ['userId' => $u['id']], $user, $instId, (string)$team['branchId']);
        jsonResponse(['success' => true, 'message' => 'Team member added.'], 201);
    }
    if (preg_match('#^/enterprise/crm/teams/([A-Za-z0-9_-]+)/members/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'DELETE') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_teams', 'manage', 'enquiries');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $t = $db->prepare("SELECT * FROM crm_teams WHERE id = ? AND institutionId = ? LIMIT 1");
        $t->execute([$m[1], $instId]);
        $team = $t->fetch(PDO::FETCH_ASSOC);
        if (!$team) jsonError('Team not found.', 404);
        if (!isRootUser($user)) { $err = getBranchAccessError($user, (string)$team['branchId'], $instId); if ($err !== null) jsonError($err, 403); }
        $db->prepare("UPDATE crm_team_members SET status = 'inactive' WHERE teamId = ? AND userId = ? AND institutionId = ?")->execute([$m[1], $m[2], $instId]);
        logAudit('crm_teams', 'member_removed', 'crm_team', $m[1], "User {$m[2]} removed from team.", [], $user, $instId);
        jsonResponse(['success' => true, 'message' => 'Team member removed.']);
    }

    // ---------------- Leads search / list / duplicates / export ----------------
    if ($path === '/enterprise/crm/leads' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $params = [];
        $where = [oxyfitEntScopedWhere($db, $user, 'e', true, $params, trim((string)($_GET['branch'] ?? 'all')))];
        if (!empty($_GET['status']) && $_GET['status'] !== 'all') { $where[] = 'e.status = ?'; $params[] = (string)$_GET['status']; }
        if (!empty($_GET['stage']) && $_GET['stage'] !== 'all') { $where[] = 'COALESCE(e.stage, e.status) = ?'; $params[] = (string)$_GET['stage']; }
        if (!empty($_GET['priority']) && $_GET['priority'] !== 'all') { $where[] = 'e.priority = ?'; $params[] = (string)$_GET['priority']; }
        if (!empty($_GET['source']) && $_GET['source'] !== 'all') { $where[] = 'e.source = ?'; $params[] = (string)$_GET['source']; }
        if (!empty($_GET['qualificationStatus']) && $_GET['qualificationStatus'] !== 'all') { $where[] = 'e.qualificationStatus = ?'; $params[] = (string)$_GET['qualificationStatus']; }
        if (!empty($_GET['ownerId'])) { $where[] = '(o.currentOwnerId = ? OR e.currentOwnerId = ?)'; $params[] = (string)$_GET['ownerId']; $params[] = (string)$_GET['ownerId']; }
        if (!empty($_GET['teamId'])) { $where[] = '(o.teamId = ? OR e.teamId = ?)'; $params[] = (string)$_GET['teamId']; $params[] = (string)$_GET['teamId']; }
        if (!empty($_GET['campaign'])) { $where[] = 'e.campaign = ?'; $params[] = (string)$_GET['campaign']; }
        if (!empty($_GET['archived'])) { $where[] = 'e.archivedAt IS NOT NULL'; } elseif (empty($_GET['includeArchived'])) { $where[] = "COALESCE(e.status,'') <> 'archived'"; }
        if (!empty($_GET['q'])) {
            $q = '%' . trim((string)$_GET['q']) . '%';
            $where[] = '(e.name LIKE ? OR e.phone LIKE ? OR e.email LIKE ? OR e.enquiryId LIKE ? OR COALESCE(e.companyName, e.interest) LIKE ?)';
            array_push($params, $q, $q, $q, $q, $q);
        }
        if (!empty($_GET['due']) || !empty($_GET['overdue'])) {
            $where[] = "e.nextFollowUpAt IS NOT NULL AND e.nextFollowUpAt <> '' AND e.nextFollowUpAt <= ?";
            $params[] = date('c');
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;
        $whereSql = implode(' AND ', $where);
        $countStmt = $db->prepare("SELECT COUNT(*) FROM enquiries e LEFT JOIN crm_lead_ownership o ON o.enquiryId = e.id AND o.isActive = 1 AND o.institutionId = e.institutionId WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();
        $stmt = $db->prepare("SELECT e.*, o.originalOwnerId, o.originalOwnerName, o.currentOwnerId AS ownCurrentOwnerId, o.currentOwnerName AS ownCurrentOwnerName, o.temporaryAssigneeId AS ownTempAssigneeId, o.actualFollowerId, o.actualCloserId AS ownCloserId, o.teamId AS ownTeamId, o.handoverType, o.approvalStatus, o.autoReturnAt FROM enquiries e LEFT JOIN crm_lead_ownership o ON o.enquiryId = e.id AND o.isActive = 1 AND o.institutionId = e.institutionId WHERE {$whereSql} ORDER BY e.updatedAt DESC, e.createdAt DESC LIMIT {$limit} OFFSET {$offset}");
        $stmt->execute($params);
        jsonResponse(['success' => true, 'leads' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }
    if ($path === '/enterprise/crm/leads' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'create');
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($user['activeBranchId'] ?? $user['branchId'] ?? 'HQ')), $instId);
        if (!isRootUser($user)) { $err = getBranchAccessError($user, $branchId, $instId); if ($err !== null) jsonError($err, 403); }
        $body['institutionId'] = $instId;
        $body['branchId'] = $branchId;
        if (empty($body['ownerUserId'])) {
            $body['ownerUserId'] = !empty($body['assignedTo']) ? (string)$body['assignedTo'] : (string)($user['id'] ?? '');
        }
        try {
            $enq = createEnquiry($db, $body, $user);
        } catch (EnquiryDuplicateException $e) {
            jsonResponse(['success' => false, 'error' => $e->getMessage(), 'duplicate' => true, 'duplicates' => $e->duplicates], 409);
        }
        $ownership = oxyfitCrmEnsureOwnership($db, $enq, $user);
        $patch = [];
        foreach (['stage', 'qualificationStatus', 'category', 'campaign', 'estimatedValue', 'tags', 'customFields'] as $k) {
            if (array_key_exists($k, $body)) $patch[$k] = $body[$k];
        }
        if (array_key_exists('score', $body)) $patch['score'] = max(0, min(100, (int)$body['score']));
        elseif (empty($enq['score'])) $patch['score'] = oxyfitCrmLeadScore(array_merge($enq, $body));
        if (!empty($patch)) {
            $enq = oxyfitCrmPatchLead($db, (string)$enq['id'], $patch, $user);
        }
        try { oxyfitCrmRunAutomations($db, 'lead_created', (string)$enq['id'], $body, $user, $instId); } catch (Throwable $e) {}
        logAudit('enquiries', 'created', 'enquiry', (string)$enq['id'], "Lead {$enq['enquiryId']} created for {$enq['name']}.", [], $user, $instId, $branchId);
        jsonResponse(['success' => true, 'enquiry' => $enq, 'ownership' => $ownership], 201);
    }
    if ($path === '/enterprise/crm/leads/export' && $method === 'GET') {
        $user = requireAuth();
        if (!isRootUser($user) && !isTenantAdmin($user) && !hasPermission($user, 'enquiries', 'export') && !hasPermission($user, 'crm_reports', 'export')) {
            jsonError("403 Forbidden. Missing permission 'enquiries:export'.", 403);
        }
        $params = [];
        $where = [oxyfitEntScopedWhere($db, $user, 'e', true, $params, trim((string)($_GET['branch'] ?? 'all')))];
        if (!empty($_GET['status']) && $_GET['status'] !== 'all') { $where[] = 'e.status = ?'; $params[] = (string)$_GET['status']; }
        if (!empty($_GET['q'])) {
            $q = '%' . trim((string)$_GET['q']) . '%';
            $where[] = '(e.name LIKE ? OR e.phone LIKE ? OR e.email LIKE ? OR e.enquiryId LIKE ?)';
            array_push($params, $q, $q, $q, $q);
        }
        $stmt = $db->prepare("SELECT e.enquiryId, e.name, e.phone, e.email, e.source, e.interest, e.status, COALESCE(e.stage,e.status) AS stage, e.priority, e.qualificationStatus, e.score, e.estimatedValue, e.branchId, e.assignedName, o.originalOwnerName, o.currentOwnerName, o.temporaryAssigneeId, o.actualFollowerId, o.actualCloserId, o.handoverType, e.nextFollowUpAt, e.createdAt, e.updatedAt FROM enquiries e LEFT JOIN crm_lead_ownership o ON o.enquiryId = e.id AND o.isActive = 1 AND o.institutionId = e.institutionId WHERE " . implode(' AND ', $where) . " ORDER BY e.createdAt DESC LIMIT 5000");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM) ?: [];
        logAudit('enquiries', 'export', 'enquiry', '', 'CRM leads exported to CSV (' . count($rows) . ' rows).', ['rows' => count($rows)], $user);
        $headers = ['Lead ID', 'Name', 'Phone', 'Email', 'Source', 'Interest', 'Status', 'Stage', 'Priority', 'Qualification', 'Score', 'Estimated Value', 'Branch', 'Assigned Name', 'Original Owner', 'Current Owner', 'Temp Assignee', 'Actual Follower', 'Actual Closer', 'Handover Type', 'Next Follow-up', 'Created', 'Updated'];
        oxyfitEntCsvResponse('oxyfit_crm_leads.csv', $headers, $rows);
    }
    if ($path === '/enterprise/crm/duplicates' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $dupes = findDuplicateEnquiries($db, $instId, trim((string)($_GET['phone'] ?? '')), trim((string)($_GET['email'] ?? '')));
        // Never reveal duplicate leads from branches outside the caller's scope.
        if (!isRootUser($user) && !isTenantAdmin($user) && is_array($dupes)) {
            $dupes = array_values(array_filter($dupes, static function ($row) use ($user, $instId) {
                $branch = is_array($row) ? (string)($row['branchId'] ?? '') : '';
                return getBranchAccessError($user, $branch, $instId) === null;
            }));
        }
        jsonResponse(['success' => true, 'duplicates' => array_values(is_array($dupes) ? $dupes : [])]);
    }
    if (preg_match('#^/enterprise/crm/leads/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PATCH', 'PUT'], true)) {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'edit');
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $enq = oxyfitCrmPatchLead($db, $m[1], $body, $user);
        jsonResponse(['success' => true, 'enquiry' => $enq]);
    }
    if (preg_match('#^/enterprise/crm/leads/([A-Za-z0-9_-]+)/detail$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $enq = oxyfitCrmFindEnquiry($db, $m[1], $instId);
        if (!$enq) jsonError('Lead not found.', 404);
        if (!isRootUser($user)) assertBranchAccess($user, (string)($enq['branchId'] ?? 'HQ'), $instId);
        $ownership = oxyfitCrmEnsureOwnership($db, $enq, $user);
        $nameFor = static function (string $uid) use ($db, $instId): string {
            if ($uid === '') return '';
            $u = oxyfitCrmUserSummary($db, $uid, $instId);
            return $u ? (string)($u['name'] ?? $uid) : $uid;
        };
        $ownership['currentOwnerName'] = (string)($ownership['currentOwnerName'] ?? '') ?: $nameFor((string)($ownership['currentOwnerId'] ?? ''));
        $ownership['originalOwnerName'] = (string)($ownership['originalOwnerName'] ?? '') ?: $nameFor((string)($ownership['originalOwnerId'] ?? ''));
        $ownership['temporaryAssigneeName'] = $nameFor((string)($ownership['temporaryAssigneeId'] ?? ''));
        $ownership['actualFollowerName'] = $nameFor((string)($ownership['actualFollowerId'] ?? ''));
        $ownership['actualCloserName'] = $nameFor((string)($ownership['actualCloserId'] ?? ''));
        if (!empty($ownership['teamId'])) {
            try {
                $tStmt = $db->prepare("SELECT name FROM crm_teams WHERE id = ? AND institutionId = ? LIMIT 1");
                $tStmt->execute([(string)$ownership['teamId'], $instId]);
                $ownership['teamName'] = (string)($tStmt->fetchColumn() ?: $ownership['teamId']);
            } catch (Throwable $e) {}
        }
        $hStmt = $db->prepare("SELECT * FROM crm_handovers WHERE institutionId = ? AND enquiryId = ? ORDER BY createdAt DESC");
        $hStmt->execute([$instId, $enq['id']]);
        $fStmt = $db->prepare("SELECT * FROM crm_followups WHERE institutionId = ? AND enquiryId = ? ORDER BY dueAt ASC");
        $fStmt->execute([$instId, $enq['id']]);
        $aStmt = $db->prepare("SELECT * FROM enquiry_activities WHERE institutionId = ? AND enquiryId = ? ORDER BY createdAt DESC LIMIT 300");
        $aStmt->execute([$instId, $enq['id']]);
        $isManager = isRootUser($user) || isTenantAdmin($user) || in_array(oxyfitScopeRoleKey($user), ['global_manager', 'branch_manager'], true);
        $activities = [];
        foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $act) {
            if (($act['visibility'] ?? 'team') === 'private' && !$isManager && (string)($act['actorId'] ?? '') !== (string)($user['id'] ?? '')) continue;
            if (($act['visibility'] ?? 'team') === 'managers' && !$isManager) continue;
            $activities[] = $act;
        }
        $attStmt = $db->prepare("SELECT id, fileName, mimeType, sizeBytes, uploadedBy, uploadedByName, createdAt FROM crm_attachments WHERE institutionId = ? AND entityType = 'enquiry' AND entityId = ? ORDER BY createdAt DESC");
        $attStmt->execute([$instId, $enq['id']]);
        $attachments = $attStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $cfStmt = $db->prepare("SELECT * FROM crm_custom_fields WHERE institutionId = ? AND entityType = 'enquiry' AND status = 'active' ORDER BY label ASC");
        $cfStmt->execute([$instId]);
        jsonResponse([
            'success' => true,
            'enquiry' => $enq,
            'ownership' => $ownership,
            'handovers' => $hStmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'followups' => $fStmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'activities' => $activities,
            'attachments' => $attachments,
            'customFields' => $cfStmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
        ]);
    }

    // ---------------- Handover / ownership ----------------
    if ($path === '/enterprise/crm/handover' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_handover', 'create', 'enquiries');
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $res = oxyfitCrmHandover($db, $body, $user);
        jsonResponse(['success' => true] + $res);
    }
    if ($path === '/enterprise/crm/handovers' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_handover', 'view', 'enquiries');
        $params = [];
        $where = [oxyfitEntScopedWhere($db, $user, 'h', true, $params, trim((string)($_GET['branch'] ?? 'all')))];
        if (!empty($_GET['enquiryId'])) { $where[] = 'h.enquiryId = ?'; $params[] = (string)$_GET['enquiryId']; }
        if (!empty($_GET['approvalStatus'])) { $where[] = 'h.approvalStatus = ?'; $params[] = (string)$_GET['approvalStatus']; }
        if (!empty($_GET['status'])) { $where[] = 'h.status = ?'; $params[] = (string)$_GET['status']; }
        if (!empty($_GET['handoverType'])) { $where[] = 'h.handoverType = ?'; $params[] = (string)$_GET['handoverType']; }
        $stmt = $db->prepare("SELECT h.*, e.name AS leadName, e.enquiryId AS leadCode FROM crm_handovers h LEFT JOIN enquiries e ON e.id = h.enquiryId WHERE " . implode(' AND ', $where) . " ORDER BY h.createdAt DESC LIMIT 500");
        $stmt->execute($params);
        // Ownership snapshots must follow the same tenant + branch scope as the handover list.
        $ownParams = [];
        $ownWhere = [oxyfitEntScopedWhere($db, $user, 'o', true, $ownParams, trim((string)($_GET['branch'] ?? 'all')))];
        if (!empty($_GET['enquiryId'])) { $ownWhere[] = 'o.enquiryId = ?'; $ownParams[] = (string)$_GET['enquiryId']; }
        $ownStmt = $db->prepare("SELECT o.*, e.name AS leadName, e.enquiryId AS leadCode FROM crm_lead_ownership o LEFT JOIN enquiries e ON e.id = o.enquiryId WHERE " . implode(' AND ', $ownWhere) . " ORDER BY o.isActive DESC, o.updatedAt DESC LIMIT 500");
        $ownStmt->execute($ownParams);
        jsonResponse(['success' => true, 'handovers' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [], 'ownershipSnapshots' => $ownStmt->fetchAll(PDO::FETCH_ASSOC) ?: []]);
    }
    if (preg_match('#^/enterprise/crm/handovers/([A-Za-z0-9_-]+)/approve$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_handover', 'approve', 'enquiries');
        $body = getJsonBody();
        $res = oxyfitCrmApproveHandover($db, $m[1], (string)($body['decision'] ?? 'approve'), $user);
        jsonResponse(['success' => true] + $res);
    }
    if ($path === '/enterprise/crm/returns/process' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_handover', 'manage', 'enquiries');
        $body = getJsonBody();
        $res = oxyfitCrmProcessDueReturns($db, isRootUser($user) ? (trim((string)($body['institutionId'] ?? '')) ?: null) : (string)($user['institutionId'] ?? 'inst_default'), trim((string)($body['enquiryId'] ?? '')) ?: null);
        jsonResponse(['success' => true] + $res);
    }

    // ---------------- Follow-ups & calendar ----------------
    if ($path === '/enterprise/crm/followups' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $filters = [
            'mine' => !empty($_GET['mine']),
            'status' => trim((string)($_GET['status'] ?? '')),
            'from' => trim((string)($_GET['from'] ?? '')),
            'to' => trim((string)($_GET['to'] ?? '')),
        ];
        $rows = oxyfitCrmFollowupList($db, $user, $filters);
        jsonResponse(['success' => true, 'followups' => $rows]);
    }
    if ($path === '/enterprise/crm/followups' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'edit');
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $res = oxyfitCrmAddFollowup($db, $body, $user);
        jsonResponse(['success' => true] + $res, 201);
    }
    if (preg_match('#^/enterprise/crm/followups/([A-Za-z0-9_-]+)/complete$#', $path, $m) && in_array($method, ['POST', 'PUT'], true)) {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'edit');
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $res = oxyfitCrmCompleteFollowup($db, $m[1], $body, $user);
        jsonResponse(['success' => true] + $res);
    }
    if ($path === '/enterprise/crm/calendar' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $from = trim((string)($_GET['from'] ?? date('Y-m-01')));
        $to = trim((string)($_GET['to'] ?? date('Y-m-t')));
        $params = [];
        $where = [oxyfitEntScopedWhere($db, $user, 'f', true, $params, trim((string)($_GET['branch'] ?? 'all')))];
        $where[] = "(f.dueAt >= ? AND f.dueAt <= ?)";
        $params[] = $from;
        $params[] = $to . 'T23:59:59+23:59';
        $role = oxyfitScopeRoleKey($user);
        if (!empty($_GET['mine']) || in_array($role, ['staff', 'front_desk'], true)) {
            $where[] = '(f.assignedTo = ? OR f.ownerUserId = ?)';
            $params[] = (string)($user['id'] ?? '');
            $params[] = (string)($user['id'] ?? '');
        }
        $stmt = $db->prepare("SELECT f.*, e.name AS leadName, e.enquiryId AS leadCode FROM crm_followups f LEFT JOIN enquiries e ON e.id = f.enquiryId WHERE " . implode(' AND ', $where) . " ORDER BY f.dueAt ASC LIMIT 500");
        $stmt->execute($params);
        $followups = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // Include pending CRM tasks (activities with dueAt) in unified calendar
        $tp = [];
        $tw = [oxyfitEntScopedWhere($db, $user, 'a', true, $tp, trim((string)($_GET['branch'] ?? 'all')))];
        $tw[] = "a.dueAt IS NOT NULL AND a.dueAt >= ? AND a.dueAt <= ?";
        $tp[] = $from; $tp[] = $to . 'T23:59:59+23:59';
        if (!empty($_GET['mine']) || in_array($role, ['staff', 'front_desk'], true)) { $tw[] = '(a.actorId = ? OR a.performerId = ?)'; $tp[] = (string)($user['id'] ?? ''); $tp[] = (string)($user['id'] ?? ''); }
        $tasks = [];
        try {
            $tStmt = $db->prepare("SELECT a.*, e.name AS leadName FROM enquiry_activities a LEFT JOIN enquiries e ON e.id = a.enquiryId WHERE " . implode(' AND ', $tw) . " ORDER BY a.dueAt ASC LIMIT 500");
            $tStmt->execute($tp);
            $tasks = $tStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}
        jsonResponse(['success' => true, 'from' => $from, 'to' => $to, 'followups' => $followups, 'tasks' => $tasks]);
    }

    // ---------------- Activities & attachments ----------------
    if ($path === '/enterprise/crm/activities' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'edit');
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $res = oxyfitCrmAddActivity($db, $body, $user);
        jsonResponse(['success' => true] + $res, 201);
    }
    if (preg_match('#^/enterprise/crm/attachments$#', $path) && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'edit');
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $res = oxyfitCrmAddAttachment($db, $body, $user);
        jsonResponse(['success' => true, 'attachment' => $res], 201);
    }
    if (preg_match('#^/enterprise/crm/attachments/([A-Za-z0-9_-]+)/download$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM crm_attachments WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $att = $st->fetch(PDO::FETCH_ASSOC);
        if (!$att) jsonError('Attachment not found.', 404);
        if (!isRootUser($user)) assertBranchAccess($user, (string)($att['branchId'] ?? 'HQ'), $instId);
        $bin = base64_decode((string)($att['contentData'] ?? ''), true);
        if ($bin === false) jsonError('Attachment data unavailable.', 404);
        $ext = strtolower(pathinfo((string)$att['fileName'], PATHINFO_EXTENSION));
        $mimeMap = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8', 'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xls' => 'application/vnd.ms-excel', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
        $mime = $mimeMap[$ext] ?? 'application/octet-stream';
        logAudit('crm', 'attachment_downloaded', 'enquiry', (string)$att['entityId'], "Attachment '{$att['fileName']}' downloaded.", ['attachmentId' => $att['id']], $user, $instId, (string)($att['branchId'] ?? null));
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', (string)$att['fileName']) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($bin));
        echo $bin;
        exit;
    }
    if (preg_match('#^/enterprise/crm/attachments/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'DELETE') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'edit');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM crm_attachments WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $att = $st->fetch(PDO::FETCH_ASSOC);
        if (!$att) jsonError('Attachment not found.', 404);
        if (!isRootUser($user)) assertBranchAccess($user, (string)($att['branchId'] ?? 'HQ'), $instId);
        $db->prepare("DELETE FROM crm_attachments WHERE id = ? AND institutionId = ?")->execute([$m[1], $instId]);
        logAudit('crm', 'attachment_deleted', 'enquiry', (string)$att['entityId'], "Attachment '{$att['fileName']}' deleted.", ['attachmentId' => $m[1]], $user, $instId, (string)($att['branchId'] ?? null));
        jsonResponse(['success' => true, 'message' => 'Attachment deleted.']);
    }

    // ---------------- Custom fields ----------------
    if ($path === '/enterprise/crm/custom-fields' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            oxyfitEntRequire($user, 'enquiries', 'view');
            $st = $db->prepare("SELECT * FROM crm_custom_fields WHERE institutionId = ? ORDER BY label ASC");
            $st->execute([$instId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as &$r) $r['options'] = json_decode((string)($r['optionsJson'] ?? '[]'), true) ?: [];
            unset($r);
            jsonResponse(['success' => true, 'customFields' => $rows]);
        }
        oxyfitEntRequire($user, 'enquiries', 'manage', 'enquiries');
        $body = getJsonBody();
        $fieldKey = strtolower(trim((string)($body['fieldKey'] ?? '')));
        if (!preg_match('/^[a-z][a-z0-9_]{1,60}$/', $fieldKey)) jsonError('Field key must start with a letter and contain lowercase letters, digits or underscore.', 400);
        $label = oxyfitSafeText($body['label'] ?? '', 160);
        if ($label === '') jsonError('Field label is required.', 400);
        $type = strtolower(trim((string)($body['fieldType'] ?? 'text')));
        if (!in_array($type, ['text', 'number', 'date', 'select', 'multiselect', 'checkbox', 'textarea'], true)) jsonError('Unsupported field type.', 400);
        $options = is_array($body['options'] ?? null) ? array_values(array_map(static fn($o) => oxyfitSafeText($o, 120), $body['options'])) : [];
        $entityType = in_array(($body['entityType'] ?? 'enquiry'), ['enquiry', 'lead'], true) ? 'enquiry' : 'enquiry';
        try {
            $db->prepare("INSERT INTO crm_custom_fields (id, institutionId, entityType, fieldKey, label, fieldType, optionsJson, isRequired, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)")
                ->execute([generateUuid('crmcf'), $instId, $entityType, $fieldKey, $label, $type, json_encode($options), !empty($body['isRequired']) ? 1 : 0, date('c'), date('c')]);
        } catch (Throwable $e) {
            jsonError('A custom field with this key already exists.', 409);
        }
        logAudit('crm', 'custom_field_created', 'crm_custom_field', $fieldKey, "Custom field '{$label}' created.", [], $user, $instId);
        jsonResponse(['success' => true, 'fieldKey' => $fieldKey], 201);
    }
    if (preg_match('#^/enterprise/crm/custom-fields/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'manage', 'enquiries');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM crm_custom_fields WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $f = $st->fetch(PDO::FETCH_ASSOC);
        if (!$f) jsonError('Custom field not found.', 404);
        if ($method === 'DELETE') {
            $db->prepare("UPDATE crm_custom_fields SET status = 'archived', updatedAt = ? WHERE id = ?")->execute([date('c'), $f['id']]);
            logAudit('crm', 'custom_field_archived', 'crm_custom_field', (string)$f['id'], "Custom field '{$f['label']}' archived.", [], $user, $instId);
            jsonResponse(['success' => true]);
        }
        $body = getJsonBody();
        $label = array_key_exists('label', $body) ? oxyfitSafeText($body['label'], 160) : (string)$f['label'];
        $type = array_key_exists('fieldType', $body) && in_array($body['fieldType'], ['text', 'number', 'date', 'select', 'multiselect', 'checkbox', 'textarea'], true) ? $body['fieldType'] : (string)$f['fieldType'];
        $options = array_key_exists('options', $body) && is_array($body['options']) ? json_encode(array_values(array_map(static fn($o) => oxyfitSafeText($o, 120), $body['options']))) : $f['optionsJson'];
        $status = array_key_exists('status', $body) && in_array($body['status'], ['active', 'inactive', 'archived'], true) ? $body['status'] : (string)$f['status'];
        $db->prepare("UPDATE crm_custom_fields SET label = ?, fieldType = ?, optionsJson = ?, isRequired = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$label, $type, $options, array_key_exists('isRequired', $body) ? (!empty($body['isRequired']) ? 1 : 0) : $f['isRequired'], $status, date('c'), $f['id'], $instId]);
        jsonResponse(['success' => true]);
    }

    // ---------------- Campaigns / sources ----------------
    if ($path === '/enterprise/crm/campaigns' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            oxyfitEntRequire($user, 'enquiries', 'view');
            $st = $db->prepare("SELECT * FROM crm_campaigns WHERE institutionId = ? ORDER BY createdAt DESC LIMIT 200");
            $st->execute([$instId]);
            jsonResponse(['success' => true, 'campaigns' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        oxyfitEntRequire($user, 'enquiries', 'manage', 'enquiries');
        $body = getJsonBody();
        $name = oxyfitSafeText($body['name'] ?? '', 160);
        if ($name === '') jsonError('Campaign name is required.', 400);
        $id = generateUuid('crmcamp');
        $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($user['branchId'] ?? 'HQ')), $instId);
        if (!isRootUser($user)) { $err = getBranchAccessError($user, $branchId, $instId); if ($err !== null) jsonError($err, 403); }
        $db->prepare("INSERT INTO crm_campaigns (id, institutionId, branchId, name, source, channel, budget, startDate, endDate, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)")
            ->execute([$id, $instId, $branchId, $name, oxyfitSafeText($body['source'] ?? '', 80) ?: null, oxyfitSafeText($body['channel'] ?? '', 40) ?: null, max(0, (float)($body['budget'] ?? 0)), trim((string)($body['startDate'] ?? '')) ?: null, trim((string)($body['endDate'] ?? '')) ?: null, date('c'), date('c')]);
        logAudit('crm', 'campaign_created', 'crm_campaign', $id, "Campaign '{$name}' created.", [], $user, $instId, $branchId);
        jsonResponse(['success' => true, 'id' => $id], 201);
    }
    if (preg_match('#^/enterprise/crm/campaigns/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'manage', 'enquiries');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM crm_campaigns WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) jsonError('Campaign not found.', 404);
        if ($method === 'DELETE') {
            $db->prepare("UPDATE crm_campaigns SET status = 'archived', updatedAt = ? WHERE id = ?")->execute([date('c'), $c['id']]);
            logAudit('crm', 'campaign_archived', 'crm_campaign', (string)$c['id'], "Campaign '{$c['name']}' archived.", [], $user, $instId);
            jsonResponse(['success' => true]);
        }
        $body = getJsonBody();
        $db->prepare("UPDATE crm_campaigns SET name = ?, source = ?, channel = ?, budget = ?, startDate = ?, endDate = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([
                oxyfitSafeText($body['name'] ?? $c['name'], 160) ?: $c['name'],
                array_key_exists('source', $body) ? (oxyfitSafeText($body['source'], 80) ?: null) : $c['source'],
                array_key_exists('channel', $body) ? (oxyfitSafeText($body['channel'], 40) ?: null) : $c['channel'],
                array_key_exists('budget', $body) ? max(0, (float)$body['budget']) : $c['budget'],
                array_key_exists('startDate', $body) ? (trim((string)$body['startDate']) ?: null) : $c['startDate'],
                array_key_exists('endDate', $body) ? (trim((string)$body['endDate']) ?: null) : $c['endDate'],
                in_array(($body['status'] ?? $c['status']), ['active', 'paused', 'completed', 'archived'], true) ? ($body['status'] ?? $c['status']) : $c['status'],
                date('c'), $c['id'], $instId,
            ]);
        jsonResponse(['success' => true]);
    }

    // ---------------- Saved views ----------------
    if ($path === '/enterprise/crm/saved-views' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            $st = $db->prepare("SELECT * FROM crm_saved_views WHERE institutionId = ? AND (userId = ? OR isShared = 1) ORDER BY createdAt DESC LIMIT 200");
            $st->execute([$instId, (string)($user['id'] ?? '')]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as &$r) $r['filters'] = json_decode((string)($r['filtersJson'] ?? '{}'), true) ?: [];
            unset($r);
            jsonResponse(['success' => true, 'savedViews' => $rows]);
        }
        $body = getJsonBody();
        $name = oxyfitSafeText($body['name'] ?? '', 160);
        if ($name === '') jsonError('View name is required.', 400);
        $filters = is_array($body['filters'] ?? null) ? $body['filters'] : [];
        $id = generateUuid('crmsv');
        $db->prepare("INSERT INTO crm_saved_views (id, institutionId, userId, name, filtersJson, isShared, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $instId, (string)($user['id'] ?? ''), $name, json_encode($filters), !empty($body['isShared']) ? 1 : 0, date('c')]);
        jsonResponse(['success' => true, 'id' => $id], 201);
    }
    if (preg_match('#^/enterprise/crm/saved-views/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'DELETE') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'enquiries', 'view');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM crm_saved_views WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $v = $st->fetch(PDO::FETCH_ASSOC);
        if (!$v) jsonError('Saved view not found.', 404);
        if ((string)$v['userId'] !== (string)($user['id'] ?? '') && !isRootUser($user) && !isTenantAdmin($user)) jsonError('403 Forbidden. You can only delete your own saved views.', 403);
        $db->prepare("DELETE FROM crm_saved_views WHERE id = ? AND institutionId = ?")->execute([$m[1], $instId]);
        jsonResponse(['success' => true]);
    }

    // ---------------- Conversions & commission ----------------
    if ($path === '/enterprise/crm/commission-policy' && in_array($method, ['GET', 'PUT', 'POST'], true)) {
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            oxyfitEntRequire($user, 'crm_reports', 'view', 'enquiries');
            $st = $db->prepare("SELECT * FROM crm_commission_policies WHERE institutionId = ? AND status = 'active' ORDER BY teamId ASC");
            $st->execute([$instId]);
            jsonResponse(['success' => true, 'policies' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'canConfigure' => oxyfitCrmCanConfigureCommission($user)]);
        }
        try {
            $policy = oxyfitCrmSaveCommissionPolicy($db, $instId, getJsonBody(), $user);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
        jsonResponse(['success' => true, 'policy' => $policy]);
    }
    if ($path === '/enterprise/crm/conversions' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_reports', 'view', 'enquiries');
        $p = [];
        $where = [oxyfitEntScopedWhere($db, $user, 'c', true, $p, trim((string)($_GET['branch'] ?? 'all')))];
        $status = trim((string)($_GET['status'] ?? 'active'));
        if ($status !== 'all') { $where[] = 'c.status = ?'; $p[] = $status === 'reversed' ? 'reversed' : 'active'; }
        if (!empty($_GET['enquiryId'])) { $where[] = 'c.enquiryId = ?'; $p[] = (string)$_GET['enquiryId']; }
        $st = $db->prepare("SELECT c.*, e.enquiryId AS leadNumber, e.leadCode, e.name AS leadName FROM crm_conversions c LEFT JOIN enquiries e ON e.id = c.enquiryId AND e.institutionId = c.institutionId WHERE " . implode(' AND ', $where) . " ORDER BY c.convertedAt DESC LIMIT 300");
        $st->execute($p);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['contributors'] = json_decode((string)($r['contributorsJson'] ?? '[]'), true) ?: [];
            $r['commission'] = json_decode((string)($r['commissionJson'] ?? '{}'), true) ?: [];
            unset($r['contributorsJson'], $r['commissionJson']);
        }
        unset($r);
        jsonResponse(['success' => true, 'conversions' => $rows]);
    }
    if ($path === '/enterprise/crm/automation/scan' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_automation', 'edit', 'enquiries');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $stats = oxyfitCrmRunScheduledTriggers($db, $instId, 300);
        logAudit('crm_automation', 'scheduled_scan', 'crm_automation', $instId, 'CRM scheduled triggers scanned manually.', $stats, $user, $instId);
        jsonResponse(['success' => true, 'stats' => $stats]);
    }

    // ---------------- Automation ----------------
    if ($path === '/enterprise/crm/automation' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_automation', 'view', 'enquiries');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        if ($method === 'GET') {
            $branch = trim((string)($_GET['branch'] ?? 'all'));
            $p = [];
            $where = [oxyfitEntScopedWhere($db, $user, 'r', true, $p, $branch)];
            $st = $db->prepare("SELECT r.* FROM crm_automation_rules r WHERE " . implode(' AND ', $where) . " ORDER BY r.createdAt DESC LIMIT 300");
            $st->execute($p);
            jsonResponse(['success' => true, 'rules' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        oxyfitEntRequire($user, 'crm_automation', 'create', 'enquiries');
        $body = getJsonBody();
        $name = oxyfitSafeText($body['name'] ?? '', 180);
        if ($name === '') jsonError('Rule name is required.', 400);
        $triggers = OXYFIT_CRM_AUTOMATION_TRIGGERS;
        $trigger = strtolower(trim((string)($body['triggerEvent'] ?? '')));
        if (!in_array($trigger, $triggers, true)) jsonError('Unsupported trigger event.', 400);
        $actions = is_array($body['actions'] ?? null) ? $body['actions'] : [];
        if (empty($actions)) jsonError('At least one action is required.', 400);
        $allowedActions = ['assign_owner', 'assign_lead', 'set_priority', 'set_stage', 'add_tag', 'create_followup', 'update_score', 'notify'];
        $cleanActions = [];
        foreach ($actions as $a) {
            if (!is_array($a)) continue;
            $type = strtolower(trim((string)($a['type'] ?? '')));
            if (!in_array($type, $allowedActions, true)) jsonError("Unsupported automation action '{$type}'.", 400);
            $cleanActions[] = ['type' => $type, 'params' => is_array($a['params'] ?? null) ? $a['params'] : []];
        }
        if (empty($cleanActions)) jsonError('At least one valid action is required.', 400);
        if (count($cleanActions) > 10) jsonError('A rule can have at most 10 actions.', 400);
        $conditions = is_array($body['conditions'] ?? null) ? $body['conditions'] : [];
        $branchId = trim((string)($body['branchId'] ?? 'all')) ?: 'all';
        if ($branchId !== 'all') {
            $branchId = oxyfitNormalizeBranchId($db, $branchId, $instId);
            if (!isRootUser($user)) { $err = getBranchAccessError($user, $branchId, $instId); if ($err !== null) jsonError($err, 403); }
        }
        $id = generateUuid('crmrule');
        $db->prepare("INSERT INTO crm_automation_rules (id, institutionId, branchId, name, description, triggerEvent, conditionsJson, actionsJson, isActive, executionCount, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)")
            ->execute([$id, $instId, $branchId, $name, oxyfitSafeText($body['description'] ?? '', 1000) ?: null, $trigger, json_encode($conditions), json_encode($cleanActions), array_key_exists('isActive', $body) ? (!empty($body['isActive']) ? 1 : 0) : 1, (string)($user['id'] ?? ''), date('c'), date('c')]);
        logAudit('crm_automation', 'rule_created', 'crm_automation_rule', $id, "CRM automation rule '{$name}' created.", ['trigger' => $trigger, 'actions' => count($cleanActions)], $user, $instId, $branchId === 'all' ? null : $branchId);
        jsonResponse(['success' => true, 'id' => $id], 201);
    }
    if (preg_match('#^/enterprise/crm/automation/([A-Za-z0-9_-]+)$#', $path, $m) && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_automation', 'edit', 'enquiries');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $st = $db->prepare("SELECT * FROM crm_automation_rules WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$m[1], $instId]);
        $rule = $st->fetch(PDO::FETCH_ASSOC);
        if (!$rule) jsonError('Automation rule not found.', 404);
        if ($method === 'DELETE') {
            oxyfitEntRequire($user, 'crm_automation', 'delete', 'enquiries');
            $db->prepare("UPDATE crm_automation_rules SET isActive = 0, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([date('c'), $rule['id'], $instId]);
            logAudit('crm_automation', 'rule_disabled', 'crm_automation_rule', (string)$rule['id'], "Rule '{$rule['name']}' disabled.", [], $user, $instId);
            jsonResponse(['success' => true]);
        }
        $body = getJsonBody();
        $isActive = array_key_exists('isActive', $body) ? (!empty($body['isActive']) ? 1 : 0) : (int)$rule['isActive'];
        $name = array_key_exists('name', $body) ? (oxyfitSafeText($body['name'], 180) ?: (string)$rule['name']) : (string)$rule['name'];
        $conditions = array_key_exists('conditions', $body) && is_array($body['conditions']) ? json_encode($body['conditions']) : $rule['conditionsJson'];
        $actionsJson = $rule['actionsJson'];
        if (array_key_exists('actions', $body) && is_array($body['actions'])) {
            $allowed = ['assign_owner', 'assign_lead', 'set_priority', 'set_stage', 'add_tag', 'create_followup', 'update_score', 'notify'];
            $clean = [];
            foreach ($body['actions'] as $a) {
                if (!is_array($a)) continue;
                $type = strtolower(trim((string)($a['type'] ?? '')));
                if (!in_array($type, $allowed, true)) jsonError("Unsupported automation action '{$type}'.", 400);
                $clean[] = ['type' => $type, 'params' => is_array($a['params'] ?? null) ? $a['params'] : []];
            }
            if (empty($clean)) jsonError('At least one valid action is required.', 400);
            $actionsJson = json_encode($clean);
        }
        $db->prepare("UPDATE crm_automation_rules SET name = ?, description = ?, conditionsJson = ?, actionsJson = ?, isActive = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$name, array_key_exists('description', $body) ? (oxyfitSafeText($body['description'], 1000) ?: null) : $rule['description'], $conditions, $actionsJson, $isActive, date('c'), $rule['id'], $instId]);
        logAudit('crm_automation', 'rule_updated', 'crm_automation_rule', (string)$rule['id'], "Rule '{$name}' updated (active={$isActive}).", [], $user, $instId);
        jsonResponse(['success' => true]);
    }
    if ($path === '/enterprise/crm/automation/run' && $method === 'POST') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_automation', 'manage', 'enquiries');
        $body = getJsonBody();
        $trigger = strtolower(trim((string)($body['trigger'] ?? 'lead_updated')));
        $enquiryId = trim((string)($body['enquiryId'] ?? ''));
        if ($enquiryId === '') jsonError('Lead ID is required.', 400);
        $res = oxyfitCrmRunAutomations($db, $trigger, $enquiryId, is_array($body['context'] ?? null) ? $body['context'] : [], $user, (string)($user['institutionId'] ?? 'inst_default'));
        jsonResponse(['success' => true, 'executed' => $res]);
    }
    if ($path === '/enterprise/crm/automation/runs' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_automation', 'view', 'enquiries');
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $params = [$instId];
        $where = ['institutionId = ?'];
        if (!empty($_GET['ruleId'])) { $where[] = 'ruleId = ?'; $params[] = (string)$_GET['ruleId']; }
        if (!empty($_GET['entityId'])) { $where[] = 'entityId = ?'; $params[] = (string)$_GET['entityId']; }
        $st = $db->prepare("SELECT * FROM crm_automation_runs WHERE " . implode(' AND ', $where) . " ORDER BY createdAt DESC LIMIT 300");
        $st->execute($params);
        jsonResponse(['success' => true, 'runs' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
    }

    // ---------------- Reports ----------------
    if ($path === '/enterprise/crm/reports' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_reports', 'view', 'enquiries');
        $reportBranch = trim((string)($_GET['branch'] ?? 'all'));
        if ($reportBranch !== '' && $reportBranch !== 'all') assertBranchAccess($user, $reportBranch);
        $filters = ['branch' => $reportBranch, 'dateFrom' => trim((string)($_GET['dateFrom'] ?? '')), 'dateTo' => trim((string)($_GET['dateTo'] ?? ''))];
        $reports = oxyfitCrmBuildReports($db, $user, $filters);
        jsonResponse(['success' => true, 'reports' => $reports, 'generatedAt' => date('c')]);
    }
    if ($path === '/enterprise/crm/reports/export' && $method === 'GET') {
        $user = requireAuth();
        oxyfitEntRequire($user, 'crm_reports', 'export', 'enquiries');
        $exportBranch = trim((string)($_GET['branch'] ?? 'all'));
        if ($exportBranch !== '' && $exportBranch !== 'all') assertBranchAccess($user, $exportBranch);
        $reports = oxyfitCrmBuildReports($db, $user, ['branch' => $exportBranch]);
        $rows = [];
        $sum = $reports['summary'] ?? [];
        $rows[] = ['SUMMARY', 'Total Leads', $sum['totalLeads'] ?? 0, 'Won', $sum['won'] ?? 0, 'Lost', $sum['lost'] ?? 0, 'Pipeline Value', $sum['pipelineValue'] ?? 0, 'Conversion %', $sum['conversionRate'] ?? 0];
        $rows[] = ['BY SALESPERSON'];
        foreach (($reports['bySalesperson'] ?? []) as $r) $rows[] = ['Salesperson', $r['ownerName'] ?? '', $r['total'] ?? 0, $r['won'] ?? 0, $r['lost'] ?? 0, $r['pipelineValue'] ?? 0, $r['conversionRate'] ?? 0];
        $rows[] = ['BY TEAM'];
        foreach (($reports['byTeam'] ?? []) as $r) $rows[] = ['Team', $r['teamName'] ?? '', $r['total'] ?? 0, $r['won'] ?? 0, $r['lost'] ?? 0, $r['pipelineValue'] ?? 0];
        $rows[] = ['ORIGINAL VS CURRENT OWNER'];
        foreach (($reports['originalVsCurrent'] ?? []) as $r) $rows[] = ['Owner', $r['ownerName'] ?? '', 'Original', $r['originalCount'] ?? 0, 'Retained', $r['retained'] ?? 0, 'Moved', $r['moved'] ?? 0];
        $rows[] = ['FOLLOW-UPS BY SALESPERSON'];
        foreach (($reports['followupsBySalesperson'] ?? []) as $r) $rows[] = ['User', $r['userName'] ?? '', 'Total', $r['total'] ?? 0, 'Pending', $r['pending'] ?? 0, 'Completed', $r['completed'] ?? 0, 'Overdue', $r['overdue'] ?? 0, 'Completion %', $r['completionRate'] ?? 0];
        $rows[] = ['ACTUAL CLOSERS'];
        foreach (($reports['actualClosers'] ?? []) as $r) $rows[] = ['Closer', $r['closerName'] ?? '', 'Won', $r['won'] ?? 0, 'Won Value', $r['wonValue'] ?? 0];
        $rows[] = ['SOURCE PERFORMANCE'];
        foreach (($reports['sourcePerformance'] ?? []) as $r) $rows[] = ['Source', $r['source'] ?? '', 'Total', $r['total'] ?? 0, 'Won', $r['won'] ?? 0, 'Conversion %', $r['conversionRate'] ?? 0];
        logAudit('crm_reports', 'report_exported', 'report', 'crm_reports', 'CRM report exported to CSV.', [], $user);
        oxyfitEntCsvResponse('oxyfit_crm_report_' . date('Ymd_His') . '.csv', ['Section', 'Metric/Name', 'Value 1', 'Value 2', 'Value 3', 'Value 4', 'Value 5', 'Value 6', 'Value 7'], $rows);
    }

    // ---------------- Bulk operations & import ----------------
    if ($path === '/enterprise/crm/bulk' && $method === 'POST') {
        $user = requireAuth();
        $body = getJsonBody();
        $action = strtolower(trim((string)($body['action'] ?? '')));
        $ids = is_array($body['enquiryIds'] ?? null) ? array_values(array_unique(array_filter(array_map('strval', $body['enquiryIds'])))) : [];
        if ($action === '') jsonError('Bulk action is required.', 400);
        if (empty($ids)) jsonError('Select at least one lead.', 400);
        if (count($ids) > 200) jsonError('Bulk operations are limited to 200 leads per request.', 400);
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $permissionMap = [
            'assign' => ['crm_handover', 'create'], 'reassign' => ['crm_handover', 'create'], 'transfer' => ['crm_handover', 'create'],
            'stage' => ['enquiries', 'edit'], 'priority' => ['enquiries', 'edit'], 'tag' => ['enquiries', 'edit'], 'archive' => ['enquiries', 'edit'],
            'owner' => ['crm_handover', 'create'],
        ];
        if (!isset($permissionMap[$action])) jsonError('Unsupported bulk action.', 400);
        oxyfitEntRequire($user, $permissionMap[$action][0], $permissionMap[$action][1], 'enquiries');
        if (in_array($action, ['assign', 'reassign', 'transfer', 'owner'], true)) oxyfitEntCrmGeo($db, $user, $body);
        $results = []; $failures = [];
        foreach ($ids as $id) {
            $enq = oxyfitCrmFindEnquiry($db, $id, $instId);
            if (!$enq) { $failures[] = ['id' => $id, 'error' => 'Not found']; continue; }
            if (!isRootUser($user)) {
                $err = getBranchAccessError($user, (string)($enq['branchId'] ?? 'HQ'), $instId);
                if ($err !== null) { $failures[] = ['id' => $id, 'error' => 'Branch access denied']; continue; }
            }
            try {
                if (in_array($action, ['assign', 'reassign', 'transfer', 'owner'], true)) {
                    $res = oxyfitCrmHandover($db, [
                        'enquiryId' => $enq['id'],
                        'toOwnerId' => trim((string)($body['toOwnerId'] ?? '')),
                        'handoverType' => (string)($body['handoverType'] ?? 'manual'),
                        'reason' => trim((string)($body['reason'] ?? 'Bulk reassignment')),
                        'autoReturnAt' => $body['autoReturnAt'] ?? null,
                        'requiresApproval' => !empty($body['requiresApproval']),
                    ], $user);
                    $results[] = ['id' => $enq['id'], 'handoverId' => $res['handoverId'] ?? null];
                } elseif ($action === 'archive') {
                    oxyfitCrmPatchLead($db, (string)$enq['id'], ['archive' => true], $user);
                    $results[] = ['id' => $enq['id'], 'archived' => true];
                } else {
                    $patch = [];
                    if ($action === 'stage') $patch['stage'] = $body['stage'] ?? '';
                    if ($action === 'priority') {
                        $pr = strtolower((string)($body['priority'] ?? 'normal'));
                        if (!in_array($pr, ['low', 'normal', 'high', 'urgent'], true)) throw new InvalidArgumentException('Invalid priority.');
                        $db->prepare("UPDATE enquiries SET priority = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([$pr, date('c'), $enq['id'], $instId]);
                        $results[] = ['id' => $enq['id'], 'priority' => $pr];
                        continue;
                    }
                    if ($action === 'tag') {
                        $tag = trim((string)($body['tag'] ?? ''));
                        if ($tag === '') throw new InvalidArgumentException('Tag is required.');
                        $tags = json_decode((string)($enq['tagsJson'] ?? '[]'), true) ?: [];
                        $tags = is_array($tags) ? $tags : [];
                        $op = ($body['tagOp'] ?? 'add') === 'remove' ? 'remove' : 'add';
                        if ($op === 'add' && !in_array($tag, $tags, true)) $tags[] = $tag;
                        if ($op === 'remove') $tags = array_values(array_diff($tags, [$tag]));
                        $patch['tags'] = $tags;
                    }
                    oxyfitCrmPatchLead($db, (string)$enq['id'], $patch, $user);
                    $results[] = ['id' => $enq['id'], 'updated' => true];
                }
            } catch (Throwable $e) {
                $failures[] = ['id' => $id, 'error' => preg_replace('/^403 Forbidden\.\s*/', '', $e->getMessage())];
            }
        }
        logAudit('crm', 'bulk_' . $action, 'enquiry', implode(',', array_slice($ids, 0, 20)), "Bulk {$action} processed on " . count($results) . ' lead(s), ' . count($failures) . ' failed.', ['action' => $action, 'success' => count($results), 'failed' => count($failures)], $user, $instId);
        jsonResponse(['success' => true, 'processed' => count($results), 'failed' => count($failures), 'results' => $results, 'failures' => $failures]);
    }
    if ($path === '/enterprise/crm/import' && $method === 'POST') {
        $user = requireAuth();
        if (!isRootUser($user) && !isTenantAdmin($user) && !hasPermission($user, 'enquiries', 'import') && !hasPermission($user, 'enquiries', 'create')) {
            jsonError("403 Forbidden. Missing permission to import leads.", 403);
        }
        $body = getJsonBody();
        oxyfitEntCrmGeo($db, $user, $body);
        $rows = is_array($body['rows'] ?? null) ? $body['rows'] : [];
        if (empty($rows) && !empty($body['csv']) && is_string($body['csv'])) {
            $lines = preg_split('/\r\n|\n|\r/', trim($body['csv']));
            $headers = str_getcsv(array_shift($lines) ?: '');
            $rows = [];
            foreach ($lines as $line) {
                if (trim($line) === '') continue;
                $vals = str_getcsv($line);
                if (count($vals) === 0) continue;
                $row = [];
                foreach ($headers as $i => $h) {
                    $k = strtolower(trim((string)$h));
                    if ($k !== '') $row[$k] = $vals[$i] ?? '';
                }
                $rows[] = $row;
            }
        }
        if (empty($rows)) jsonError('No import rows provided.', 400);
        if (count($rows) > 1000) jsonError('Import is limited to 1000 rows per request.', 400);
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $created = 0; $skipped = 0; $errors = [];
        $allowDup = !empty($body['allowDuplicates']);
        foreach ($rows as $idx => $row) {
            if (!is_array($row)) continue;
            try {
                $data = [
                    'institutionId' => $instId,
                    'branchId' => (string)($row['branchId'] ?? ($row['branch'] ?? ($user['branchId'] ?? 'HQ'))),
                    'name' => trim((string)($row['name'] ?? '')),
                    'phone' => trim((string)($row['phone'] ?? '')),
                    'email' => trim((string)($row['email'] ?? '')),
                    'source' => trim((string)($row['source'] ?? 'import')) ?: 'import',
                    'interest' => trim((string)($row['interest'] ?? '')),
                    'priority' => trim((string)($row['priority'] ?? 'normal')) ?: 'normal',
                    'notes' => trim((string)($row['notes'] ?? '')),
                    'confirmDuplicate' => $allowDup,
                ];
                if (!isRootUser($user)) {
                    $err = getBranchAccessError($user, (string)$data['branchId'], $instId);
                    if ($err !== null) throw new RuntimeException('Branch access denied');
                }
                if (!empty($row['assignedTo'])) $data['assignedTo'] = trim((string)$row['assignedTo']);
                if (empty($data['ownerUserId'])) $data['ownerUserId'] = $data['assignedTo'] ?? (string)($user['id'] ?? '');
                $enq = createEnquiry($db, $data, $user);
                oxyfitCrmEnsureOwnership($db, $enq, $user);
                $created++;
            } catch (Throwable $e) {
                $skipped++;
                if (count($errors) < 25) $errors[] = ['row' => $idx + 1, 'error' => $e->getMessage()];
            }
        }
        logAudit('crm', 'bulk_import', 'enquiry', 'import', "CRM lead import: {$created} created, {$skipped} skipped.", ['created' => $created, 'skipped' => $skipped], $user, $instId);
        jsonResponse(['success' => true, 'created' => $created, 'skipped' => $skipped, 'errors' => $errors]);
    }
}
