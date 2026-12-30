<?php
/**
 * Custom role management service (tenant-scoped, audited, escalation-safe).
 */

require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../auth.php';

function oxyfitCustomRoleCanManage(array $user): bool {
    if (isRootUser($user) || isTenantAdmin($user)) return true;
    return hasPermission($user, 'custom_roles', 'manage') || hasPermission($user, 'rbac', 'manage');
}

function oxyfitCustomRoleHistory(PDO $db, string $institutionId, string $roleKey, array $actor, string $action, ?array $before, ?array $after, string $note = ''): void {
    try {
        $db->prepare("INSERT INTO custom_role_history (id, institutionId, roleKey, action, beforeJson, afterJson, changedBy, changedByName, note, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                generateUuid('crh'),
                $institutionId,
                $roleKey,
                $action,
                $before ? json_encode($before) : null,
                $after ? json_encode($after) : null,
                (string)($actor['id'] ?? $actor['username'] ?? 'system'),
                (string)($actor['name'] ?? $actor['username'] ?? 'system'),
                $note,
                date('c'),
            ]);
    } catch (Throwable $e) {
        error_log('[CustomRoleHistory] ' . $e->getMessage());
    }
}

function oxyfitCustomRoleValidateInput(PDO $db, array $input, array $actor, string $institutionId, ?array $existing = null): array {
    $label = trim((string)($input['label'] ?? ($existing['label'] ?? '')));
    if ($label === '' || mb_strlen($label) > 120) {
        throw new InvalidArgumentException('Role label is required (max 120 characters).');
    }
    $rawBase = strtolower(trim((string)($input['baseRole'] ?? ($existing['baseRole'] ?? 'staff'))));
    $base = normalizeRoleKey($rawBase);
    if (!in_array($base, OXYFIT_ROLES, true)) {
        throw new InvalidArgumentException('Base role must be one of the six standard tenant roles.');
    }
    if (!isRootUser($actor)) {
        $actorRole = normalizeRoleKey($actor['role'] ?? '');
        if (in_array($base, ['admin', 'global_manager'], true) && !isTenantAdmin($actorRole)) {
            throw new InvalidArgumentException('Only an Administrator can create roles based on Administrator or Global Manager.');
        }
        if ($base === 'admin' && !isTenantAdmin($actorRole)) {
            throw new InvalidArgumentException('Insufficient authority to base a role on Administrator.');
        }
    }
    $permsInput = $input['permissions'] ?? ($input['permissionsJson'] ?? ($existing['permissions'] ?? []));
    if (is_string($permsInput)) {
        $decoded = json_decode($permsInput, true);
        $permsInput = is_array($decoded) ? $decoded : [];
    }
    $perms = oxyfit_sanitize_permission_map(is_array($permsInput) ? $permsInput : []);
    if (isset($perms['permissions']) && is_array($perms['permissions'])) {
        $perms = $perms['permissions'];
    }
    if (!isRootUser($actor)) {
        $perms = oxyfitFilterPermissionMapForCaller($perms, $actor);
    }
    // Clamp to base role's global ceiling to prevent privilege escalation through custom roles.
    $global = getGlobalRbacMatrix($db);
    if (!empty($global[$base])) {
        $perms = clampTenantRolePermissions($perms, $global[$base]);
    }
    if (empty($perms)) {
        throw new InvalidArgumentException('At least one valid permission is required for a custom role.');
    }
    $branchScope = $input['branchScope'] ?? ($input['branchScopeJson'] ?? ($existing['branchScope'] ?? []));
    if (is_string($branchScope)) {
        $decoded = json_decode($branchScope, true);
        $branchScope = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $branchScope)));
    }
    if (!is_array($branchScope)) $branchScope = [];
    $cleanScope = [];
    foreach ($branchScope as $b) {
        $b = trim((string)$b);
        if ($b === '') continue;
        if ($b === '*' || $b === 'all') {
            if (!isRootUser($actor) && !in_array($base, ['admin', 'global_manager'], true) && !isTenantAdmin($actor)) {
                throw new InvalidArgumentException('Only management roles may be granted all-branch scope.');
            }
            $cleanScope[] = '*';
            continue;
        }
        // Validate branch belongs to tenant.
        $st = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
        $st->execute([$institutionId, $b, $b]);
        $bid = $st->fetchColumn();
        if (!$bid) throw new InvalidArgumentException("Unknown branch '{$b}' for this organisation.");
        if (!isRootUser($actor) && !isTenantAdmin($actor)) {
            $err = getBranchAccessError($actor, (string)$bid, $institutionId);
            if ($err) throw new InvalidArgumentException('Cannot scope custom role to a branch outside your authority.');
        }
        $cleanScope[] = (string)$bid;
    }
    $cleanScope = array_values(array_unique($cleanScope));
    $tenantScope = strtolower(trim((string)($input['tenantScope'] ?? ($existing['tenantScope'] ?? 'tenant'))));
    if (!in_array($tenantScope, ['tenant', 'branch'], true)) $tenantScope = 'tenant';
    $dataVisibility = strtolower(trim((string)($input['dataVisibility'] ?? ($existing['dataVisibility'] ?? 'assigned'))));
    if (!in_array($dataVisibility, ['assigned', 'team', 'branch', 'all'], true)) $dataVisibility = 'assigned';
    if ($dataVisibility === 'all' && !isRootUser($actor) && !isTenantAdmin($actor) && $base !== 'global_manager') {
        throw new InvalidArgumentException('All-tenant data visibility requires Administrator authority.');
    }
    return [
        'label' => $label,
        'description' => trim((string)($input['description'] ?? ($existing['description'] ?? ''))),
        'baseRole' => $base,
        'permissions' => $perms,
        'branchScope' => $cleanScope,
        'tenantScope' => $tenantScope,
        'dataVisibility' => $dataVisibility,
        'status' => in_array(($input['status'] ?? ($existing['status'] ?? 'active')), ['active', 'inactive'], true) ? ($input['status'] ?? ($existing['status'] ?? 'active')) : 'active',
    ];
}

function oxyfitCustomRoleSave(PDO $db, array $input, array $actor, string $institutionId, string $mode = 'create'): array {
    $now = date('c');
    if ($mode === 'create' || $mode === 'duplicate') {
        $label = trim((string)($input['label'] ?? ''));
        if ($mode === 'duplicate') {
            $sourceKey = strtolower(trim((string)($input['sourceRoleKey'] ?? $input['roleKey'] ?? '')));
            $src = getCustomRoleDefinition($db, $sourceKey, $institutionId, false);
            if (!$src) throw new InvalidArgumentException('Source custom role not found.');
            $input = array_merge($src, $input);
            unset($input['roleKey'], $input['id']);
            $input['label'] = trim((string)($input['label'] ?? ($src['label'] . ' Copy')));
        }
        $reqKey = strtolower(trim((string)($input['roleKey'] ?? '')));
        if ($reqKey !== '' && strpos($reqKey, 'custom_') !== 0) $reqKey = 'custom_' . preg_replace('/[^a-z0-9_]/', '_', $reqKey);
        if ($reqKey === '' || !preg_match(OXYFIT_CUSTOM_ROLE_PATTERN, $reqKey)) {
            $slug = preg_replace('/[^a-z0-9]+/', '_', strtolower($label));
            $slug = trim(substr($slug, 0, 28), '_');
            if ($slug === '') $slug = 'role';
            $baseKey = 'custom_' . $slug;
            $reqKey = $baseKey;
            for ($i = 2; $i < 200; $i++) {
                $chk = $db->prepare("SELECT 1 FROM custom_roles WHERE institutionId = ? AND roleKey = ? LIMIT 1");
                $chk->execute([$institutionId, $reqKey]);
                if (!$chk->fetchColumn()) break;
                $reqKey = substr($baseKey, 0, 32) . '_' . $i;
            }
        }
        $data = oxyfitCustomRoleValidateInput($db, $input, $actor, $institutionId);
        $chk = $db->prepare("SELECT 1 FROM custom_roles WHERE institutionId = ? AND roleKey = ? LIMIT 1");
        $chk->execute([$institutionId, $reqKey]);
        if ($chk->fetchColumn()) throw new InvalidArgumentException("Role key '{$reqKey}' already exists.");
        $id = generateUuid('cr');
        $db->prepare("INSERT INTO custom_roles (id, institutionId, roleKey, label, description, baseRole, permissionsJson, branchScopeJson, tenantScope, dataVisibility, version, status, createdBy, createdByName, createdAt, updatedAt, activatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $id, $institutionId, $reqKey, $data['label'], $data['description'], $data['baseRole'],
                json_encode($data['permissions']), json_encode($data['branchScope']), $data['tenantScope'], $data['dataVisibility'],
                $data['status'], (string)($actor['username'] ?? $actor['id'] ?? 'system'), (string)($actor['name'] ?? ''),
                $now, $now, $data['status'] === 'active' ? $now : null,
            ]);
        $saved = getCustomRoleDefinition($db, $reqKey, $institutionId, false);
        oxyfitCustomRoleHistory($db, $institutionId, $reqKey, $actor, $mode === 'duplicate' ? 'duplicated' : 'created', null, $saved, "Custom role {$mode}");
        logAudit('rbac', 'custom_role_' . $mode, 'custom_role', $reqKey, "Custom role '{$data['label']}' {$mode}.", ['roleKey' => $reqKey, 'baseRole' => $data['baseRole'], 'permissions' => $data['permissions']], $actor, $institutionId);
        return $saved;
    }

    $roleKey = strtolower(trim((string)($input['roleKey'] ?? '')));
    $existing = getCustomRoleDefinition($db, $roleKey, $institutionId, false);
    if (!$existing) throw new InvalidArgumentException('Custom role not found.');
    if ($mode === 'status') {
        $status = strtolower(trim((string)($input['status'] ?? '')));
        if (!in_array($status, ['active', 'inactive'], true)) throw new InvalidArgumentException('Status must be active or inactive.');
        $db->prepare("UPDATE custom_roles SET status = ?, activatedAt = CASE WHEN ? = 'active' THEN ? ELSE activatedAt END, deactivatedAt = CASE WHEN ? = 'inactive' THEN ? ELSE deactivatedAt END, updatedBy = ?, updatedAt = ? WHERE id = ?")
            ->execute([$status, $status, $now, $status, $now, (string)($actor['username'] ?? ''), $now, $existing['id']]);
        $saved = getCustomRoleDefinition($db, $roleKey, $institutionId, false);
        oxyfitCustomRoleHistory($db, $institutionId, $roleKey, $actor, $status === 'active' ? 'activated' : 'deactivated', $existing, $saved);
        logAudit('rbac', 'custom_role_' . ($status === 'active' ? 'activated' : 'deactivated'), 'custom_role', $roleKey, "Custom role '{$existing['label']}' set {$status}.", [], $actor, $institutionId);
        return $saved;
    }
    $data = oxyfitCustomRoleValidateInput($db, $input, $actor, $institutionId, $existing);
    $nextVersion = ((int)$existing['version']) + 1;
    $db->prepare("UPDATE custom_roles SET label = ?, description = ?, baseRole = ?, permissionsJson = ?, branchScopeJson = ?, tenantScope = ?, dataVisibility = ?, status = ?, version = ?, updatedBy = ?, updatedAt = ?, activatedAt = CASE WHEN ? = 'active' AND activatedAt IS NULL THEN ? ELSE activatedAt END, deactivatedAt = CASE WHEN ? = 'inactive' THEN ? ELSE deactivatedAt END WHERE id = ?")
        ->execute([
            $data['label'], $data['description'], $data['baseRole'], json_encode($data['permissions']),
            json_encode($data['branchScope']), $data['tenantScope'], $data['dataVisibility'], $data['status'],
            $nextVersion, (string)($actor['username'] ?? ''), $now, $data['status'], $now, $data['status'], $now, $existing['id'],
        ]);
    $saved = getCustomRoleDefinition($db, $roleKey, $institutionId, false);
    oxyfitCustomRoleHistory($db, $institutionId, $roleKey, $actor, 'updated', $existing, $saved);
    logAudit('rbac', 'custom_role_updated', 'custom_role', $roleKey, "Custom role '{$data['label']}' updated (v{$nextVersion}).", ['changes' => ['baseRole' => $data['baseRole'], 'permissions' => $data['permissions']]], $actor, $institutionId);
    return $saved;
}

function oxyfitCustomRoleAssignUser(PDO $db, array $input, array $actor, string $institutionId): array {
    $targetId = trim((string)($input['userId'] ?? ''));
    $roleKey = strtolower(trim((string)($input['roleKey'] ?? '')));
    $action = strtolower(trim((string)($input['action'] ?? 'assign')));
    if ($targetId === '') throw new InvalidArgumentException('userId is required.');
    $st = $db->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
    $st->execute([$targetId]);
    $target = $st->fetch(PDO::FETCH_ASSOC);
    if (!$target) throw new InvalidArgumentException('User not found.');
    if (isRootUser($target) || isRootUser($target['role'] ?? '')) throw new InvalidArgumentException('Platform ROOT account roles cannot be modified.');
    if (!isRootUser($actor) && ($target['institutionId'] ?? '') !== $institutionId) throw new InvalidArgumentException('Cross-tenant role assignment denied.');
    if ((string)$target['id'] === (string)($actor['id'] ?? '') && !isRootUser($actor)) throw new InvalidArgumentException('You cannot change your own role.');
    $fromRole = normalizeRoleKey($target['role'] ?? '');
    if (!isRootUser($actor)) {
        if (in_array($fromRole, ['admin', 'global_manager'], true) && !isTenantAdmin($actor)) throw new InvalidArgumentException('Cannot modify peer/manager accounts.');
        if (in_array(normalizeRoleKey($actor['role'] ?? ''), ['global_manager', 'branch_manager'], true) && isCustomRoleKey($fromRole) && !hasPermission($actor, 'custom_roles', 'assign')) {
            throw new InvalidArgumentException('Insufficient permission to reassign custom roles.');
        }
    }
    $now = date('c');
    if ($action === 'remove' || $roleKey === '') {
        $fallback = normalizeRoleKey($input['fallbackRole'] ?? 'staff');
        if (!in_array($fallback, OXYFIT_ROLES, true)) $fallback = 'staff';
        $db->prepare("UPDATE users SET role = ?, updatedAt = ? WHERE id = ?")->execute([$fallback, $now, $targetId]);
        $toRole = $fallback;
        $histAction = 'removed';
    } else {
        $def = getCustomRoleDefinition($db, $roleKey, $institutionId, true);
        if (!$def) throw new InvalidArgumentException('Active custom role not found.');
        if (!isRootUser($actor) && !oxyfitCustomRoleCanManage($actor)) throw new InvalidArgumentException('Insufficient permission to assign custom roles.');
        $db->prepare("UPDATE users SET role = ?, updatedAt = ? WHERE id = ?")->execute([$def['roleKey'], $now, $targetId]);
        $toRole = $def['roleKey'];
        $histAction = 'assigned';
        // Apply scoped branch restriction if defined.
        if (!empty($def['branchScope']) && !in_array('*', $def['branchScope'], true)) {
            $branchIds = array_values(array_filter($def['branchScope'], static fn($b) => $b !== ''));
            $db->prepare("UPDATE users SET branchId = ?, branchIdsJson = ? WHERE id = ?")
                ->execute([$branchIds[0], json_encode($branchIds), $targetId]);
            try {
                $db->prepare("DELETE FROM user_branches WHERE userId = ?")->execute([$targetId]);
                foreach ($branchIds as $bid) {
                    $db->prepare("INSERT INTO user_branches (id, userId, institutionId, branchId, createdAt) VALUES (?, ?, ?, ?, ?)")
                        ->execute([generateUuid('ub'), $targetId, $institutionId, $bid, $now]);
                }
            } catch (Throwable $e) {}
        }
    }
    try {
        $db->prepare("INSERT INTO user_role_history (id, institutionId, userId, fromRole, toRole, changedBy, reason, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('urh'), $institutionId, $targetId, $fromRole, $toRole, (string)($actor['username'] ?? ''), (string)($input['reason'] ?? ''), $now]);
    } catch (Throwable $e) {}
    logAudit('rbac', 'custom_role_user_' . $histAction, 'user', $targetId, "User {$target['username']} role changed from {$fromRole} to {$toRole}.", ['fromRole' => $fromRole, 'toRole' => $toRole], $actor, $institutionId);
    return ['userId' => $targetId, 'fromRole' => $fromRole, 'toRole' => $toRole, 'action' => $histAction];
}
