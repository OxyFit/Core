<?php
/**
 * OxyFit CRM Enterprise service:
 * lead ownership & handover engine, teams, follow-ups, activity timeline,
 * attachments, automation rules, saved views, custom fields, campaigns and reports.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/crm.php';
require_once __DIR__ . '/crm_pipeline.php';

function oxyfitCrmNormDate($value): ?string {
    $v = trim((string)$value);
    if ($v === '') return null;
    $ts = strtotime($v);
    return $ts === false ? null : date('c', $ts);
}

function oxyfitCrmUserSummary(PDO $db, string $userId, string $institutionId): ?array {
    if ($userId === '') return null;
    $st = $db->prepare("SELECT id, username, name, email, role, branchId, status FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$userId, $institutionId]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}

function oxyfitCrmFindEnquiry(PDO $db, string $idOrCode, string $institutionId): ?array {
    $st = $db->prepare("SELECT * FROM enquiries WHERE (id = ? OR enquiryId = ?) AND institutionId = ? LIMIT 1");
    $st->execute([$idOrCode, $idOrCode, $institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function oxyfitCrmOwnershipActive(PDO $db, string $institutionId, string $enquiryId): ?array {
    $st = $db->prepare("SELECT * FROM crm_lead_ownership WHERE institutionId = ? AND enquiryId = ? ORDER BY isActive DESC, createdAt DESC LIMIT 1");
    $st->execute([$institutionId, $enquiryId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Ensure every lead has an ownership row. Safe, idempotent and additive.
 */
function oxyfitCrmEnsureOwnership(PDO $db, array $enq, array $actor = []): array {
    $instId = (string)($enq['institutionId'] ?? 'inst_default');
    $existing = oxyfitCrmOwnershipActive($db, $instId, (string)$enq['id']);
    if ($existing) return $existing;
    $now = date('c');
    $ownerId = (string)($enq['ownerUserId'] ?? ($enq['assignedTo'] ?? ''));
    $ownerName = '';
    if ($ownerId !== '') {
        $u = oxyfitCrmUserSummary($db, $ownerId, $instId);
        if (!$u && !empty($enq['assignedTo'])) {
            $u = oxyfitCrmUserSummary($db, (string)$enq['assignedTo'], $instId);
            if ($u) $ownerId = (string)$u['id'];
        }
        $ownerName = (string)($u['name'] ?? ($enq['assignedName'] ?? ''));
    }
    $id = generateUuid('own');
    $db->prepare("INSERT INTO crm_lead_ownership (id, institutionId, branchId, enquiryId, originalOwnerId, originalOwnerName, originalOwnerAt, currentOwnerId, currentOwnerName, currentResponsibleId, actualFollowerId, actualCloserId, teamId, handoverType, startDate, approvalStatus, isActive, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'permanent', ?, 'approved', 1, ?, ?, ?)")
        ->execute([
            $id, $instId, $enq['branchId'] ?? 'HQ', $enq['id'],
            $ownerId !== '' ? $ownerId : null, $ownerName !== '' ? $ownerName : null, $now,
            $ownerId !== '' ? $ownerId : null, $ownerName !== '' ? $ownerName : null,
            $ownerId !== '' ? $ownerId : null, null, null, $enq['teamId'] ?? null,
            $enq['ownershipStartedAt'] ?? $now, (string)($actor['id'] ?? 'system'), $now, $now,
        ]);
    try {
        $db->prepare("UPDATE enquiries SET currentOwnerId = COALESCE(currentOwnerId, ?), currentOwnerName = COALESCE(currentOwnerName, ?), ownershipStartedAt = COALESCE(ownershipStartedAt, ?), stage = COALESCE(NULLIF(stage, ''), status) WHERE id = ?")
            ->execute([$ownerId !== '' ? $ownerId : null, $ownerName !== '' ? $ownerName : null, $now, $enq['id']]);
    } catch (Throwable $e) {}
    return oxyfitCrmOwnershipActive($db, $instId, (string)$enq['id']) ?? [];
}

function oxyfitCrmOwnershipSnapshot(array $ownership): array {
    return [
        'originalOwnerId' => $ownership['originalOwnerId'] ?? null,
        'currentOwnerId' => $ownership['currentOwnerId'] ?? null,
        'temporaryAssigneeId' => $ownership['temporaryAssigneeId'] ?? null,
        'actualFollowerId' => $ownership['actualFollowerId'] ?? null,
        'actualCloserId' => $ownership['actualCloserId'] ?? null,
        'teamId' => $ownership['teamId'] ?? null,
        'handoverType' => $ownership['handoverType'] ?? 'permanent',
    ];
}

function oxyfitCrmRealignFollowups(PDO $db, string $enquiryId, string $newOwnerId, string $newOwnerName, string $reason = ''): int {
    try {
        $st = $db->prepare("UPDATE crm_followups SET assignedTo = ?, assignedName = ?, ownerUserId = COALESCE(ownerUserId, ?), updatedAt = ? WHERE enquiryId = ? AND status IN ('pending', 'rescheduled')");
        $st->execute([$newOwnerId !== '' ? $newOwnerId : null, $newOwnerName !== '' ? $newOwnerName : null, $newOwnerId !== '' ? $newOwnerId : null, date('c'), $enquiryId]);
        oxyfitCrmSyncNextFollowup($db, $enquiryId);
        return $st->rowCount();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Keep the lead's nextFollowUpAt aligned with the earliest open follow-up so
 * lead lists, dashboards and calendars never show stale follow-up dates.
 */
function oxyfitCrmSyncNextFollowup(PDO $db, string $enquiryId): ?string {
    try {
        $st = $db->prepare("SELECT MIN(dueAt) FROM crm_followups WHERE enquiryId = ? AND status IN ('pending', 'rescheduled') AND dueAt IS NOT NULL AND dueAt <> ''");
        $st->execute([$enquiryId]);
        $next = $st->fetchColumn();
        $next = ($next === false || $next === null || $next === '') ? null : (string)$next;
        $db->prepare("UPDATE enquiries SET nextFollowUpAt = ?, updatedAt = ? WHERE id = ?")->execute([$next, date('c'), $enquiryId]);
        return $next;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Handover / reassignment engine. Never rewrites historic rows.
 */
function oxyfitCrmHandover(PDO $db, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $enqId = trim((string)($body['enquiryId'] ?? ''));
    $enq = oxyfitCrmFindEnquiry($db, $enqId, $instId);
    if (!$enq) throw new InvalidArgumentException('Lead/enquiry not found.');
    if (!isRootUser($user)) assertBranchAccess($user, (string)($enq['branchId'] ?? 'HQ'), $instId);

    $allowedTypes = ['manual', 'permanent', 'leave', 'absence', 'manager_approved', 'team', 'workload_auto', 'auto_return'];
    $type = strtolower(trim((string)($body['handoverType'] ?? 'permanent')));
    if (!in_array($type, $allowedTypes, true)) throw new InvalidArgumentException('Invalid handover type.');
    $reason = trim((string)($body['reason'] ?? ''));
    if (strlen($reason) < 3) throw new InvalidArgumentException('A handover reason is required.');

    $ownership = oxyfitCrmEnsureOwnership($db, $enq, $user);
    $fromOwnerId = (string)($ownership['currentOwnerId'] ?? '');
    $fromOwnerName = (string)($ownership['currentOwnerName'] ?? '');

    $actorId = (string)($user['id'] ?? '');
    $actorIsManager = isRootUser($user) || isTenantAdmin($user) || in_array(normalizeRoleKey($user['role'] ?? ''), ['global_manager', 'branch_manager'], true);
    $actorIsSystem = in_array(strtolower((string)($user['username'] ?? '')), ['automation', 'system'], true) || $actorId === 'system';
    $actorHolds = $actorId !== '' && in_array($actorId, array_filter([$fromOwnerId, (string)($ownership['currentResponsibleId'] ?? ''), (string)($ownership['temporaryAssigneeId'] ?? '')]), true);
    if (!$actorIsManager && !$actorIsSystem && !$actorHolds && !hasPermission($user, 'enquiries', 'reassign') && !hasPermission($user, 'crm_handover', 'reassign')) {
        throw new RuntimeException('403 Forbidden. Only the current owner, the covering salesperson or a manager can hand over this lead.');
    }
    if (in_array(strtolower((string)($enq['status'] ?? '')), OXYFIT_CRM_CLOSED_STATUSES, true) && ($actorIsSystem || !$actorIsManager)) {
        throw new RuntimeException('403 Forbidden. Won leads keep their closing record and can only be reassigned manually by a manager.');
    }

    $toOwnerId = trim((string)($body['toOwnerId'] ?? ($body['toOwner'] ?? '')));
    $teamId = trim((string)($body['teamId'] ?? ($ownership['teamId'] ?? '')));
    if ($toOwnerId === '' && $type === 'team' && $teamId !== '') {
        $toOwnerId = oxyfitCrmPickTeamAssignee($db, $instId, $teamId, $fromOwnerId);
    }
    if ($toOwnerId === '' && !in_array($type, ['auto_return', 'permanent'], true) && empty($body['unassign'])) {
        throw new InvalidArgumentException('Target owner is required for this handover.');
    }
    if ($toOwnerId === $fromOwnerId && empty($body['temporaryAssigneeId'])) {
        throw new InvalidArgumentException('Target owner is already the current responsible owner.');
    }
    $toUser = null;
    if ($toOwnerId !== '') {
        $toUser = oxyfitCrmUserSummary($db, $toOwnerId, $instId);
        if (!$toUser) throw new InvalidArgumentException('Target owner was not found in this organisation.');
        if (strtolower((string)($toUser['status'] ?? 'active')) !== 'active') throw new InvalidArgumentException('Target owner is not active.');
        if (normalizeRoleKey($toUser['role'] ?? '') === 'member') throw new InvalidArgumentException('Members cannot own CRM leads.');
        if (!oxyfitIsCrmAssignableUser($toUser)) throw new InvalidArgumentException('Selected user is not authorised to own CRM leads.');
    }
    $tempId = trim((string)($body['temporaryAssigneeId'] ?? ''));
    if ($tempId !== '') {
        $tempUser = oxyfitCrmUserSummary($db, $tempId, $instId);
        if (!$tempUser || !oxyfitIsCrmAssignableUser($tempUser)) throw new InvalidArgumentException('Temporary assignee was not found or is not CRM-authorised.');
        if (strtolower((string)($tempUser['status'] ?? 'active')) !== 'active') throw new InvalidArgumentException('Temporary assignee is not available.');
        if ($tempId === $fromOwnerId) throw new InvalidArgumentException('Temporary assignee is already the current owner.');
    }

    $isManager = isRootUser($user) || isTenantAdmin($user) || in_array(normalizeRoleKey($user['role'] ?? ''), ['global_manager', 'branch_manager'], true);
    $requiresApproval = !$isManager && in_array($type, ['manager_approved', 'leave', 'absence', 'permanent'], true) && !empty($body['requiresApproval']);
    $approvalStatus = $requiresApproval ? 'pending' : 'approved';
    $startDate = oxyfitCrmNormDate($body['startDate'] ?? '') ?? date('c');
    $endDate = oxyfitCrmNormDate($body['endDate'] ?? '');
    $autoReturnAt = oxyfitCrmNormDate($body['autoReturnAt'] ?? ($body['returnAt'] ?? ''));
    if ($autoReturnAt === null && $endDate !== null) $autoReturnAt = $endDate;
    if (in_array($type, ['leave', 'absence', 'manager_approved', 'team', 'workload_auto', 'auto_return'], true) && $autoReturnAt === null && !empty($body['autoReturn'])) {
        $hours = max(1, min(720, (int)$body['autoReturnHours']));
        $autoReturnAt = date('c', time() + $hours * 3600);
    }

    $now = date('c');
    $startedOwnTx = !$db->inTransaction();
    if ($startedOwnTx) $db->beginTransaction();
    try {
        // Circular reassignment prevention: cannot bounce a lead straight back to the owner who just
        // handed it away. Applies to non-managers and to automation (which runs as system actor).
        $actorIsAutomation = in_array(strtolower((string)($user['username'] ?? '')), ['automation', 'system'], true) || (string)($user['id'] ?? '') === 'system';
        if ($toOwnerId !== '' && (!$isManager || $actorIsAutomation)) {
            $recent = $db->prepare("SELECT fromOwnerId, toOwnerId, createdAt FROM crm_handovers WHERE institutionId = ? AND enquiryId = ? AND toOwnerId = ? AND approvalStatus = 'approved' ORDER BY createdAt DESC LIMIT 1");
            $recent->execute([$instId, $enq['id'], $fromOwnerId]);
            $lastForward = $recent->fetch(PDO::FETCH_ASSOC);
            if ($lastForward && !empty($lastForward['createdAt']) && (time() - strtotime($lastForward['createdAt'])) < 300
                && (string)($lastForward['fromOwnerId'] ?? '') === $toOwnerId) {
                throw new InvalidArgumentException('Circular reassignment blocked: this lead was recently transferred from that owner.');
            }
        }
        $handoverId = generateUuid('hov');
        $ownershipId = generateUuid('own');
        $newOriginalId = $type === 'permanent' ? ($toOwnerId !== '' ? $toOwnerId : null) : ($ownership['originalOwnerId'] ?? null);
        $newOriginalName = $type === 'permanent' ? (string)($toUser['name'] ?? '') : ($ownership['originalOwnerName'] ?? null);
        $effectiveOwnerId = $toOwnerId !== '' ? $toOwnerId : ($tempId !== '' ? $tempId : ($fromOwnerId !== '' ? $fromOwnerId : null));
        $effectiveOwnerName = $toOwnerId !== '' ? (string)($toUser['name'] ?? '') : ($tempId !== '' ? (string)(oxyfitCrmUserSummary($db, $tempId, $instId)['name'] ?? '') : $fromOwnerName);
        $approvalStatusForState = $approvalStatus === 'pending' ? 'pending' : 'approved';

        // History row (immutable log)
        $db->prepare("INSERT INTO crm_handovers (id, institutionId, branchId, enquiryId, fromOwnerId, fromOwnerName, toOwnerId, toOwnerName, temporaryAssigneeId, handoverType, startDate, endDate, autoReturnAt, returnToOwnerId, reason, approvalStatus, approvedBy, approvedAt, status, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $handoverId, $instId, $enq['branchId'] ?? 'HQ', $enq['id'],
                $fromOwnerId !== '' ? $fromOwnerId : null, $fromOwnerName !== '' ? $fromOwnerName : null,
                $toOwnerId !== '' ? $toOwnerId : null, $toOwnerId !== '' ? ($toUser['name'] ?? '') : null,
                $tempId !== '' ? $tempId : null, $type, $startDate, $endDate, $autoReturnAt,
                $type === 'permanent' ? null : ($ownership['originalOwnerId'] ?? $fromOwnerId),
                $reason, $approvalStatus, $approvalStatus === 'approved' ? (string)($user['id'] ?? '') : null,
                $approvalStatus === 'approved' ? $now : null,
                $approvalStatus === 'pending' ? 'pending_approval' : 'active',
                (string)($user['id'] ?? ''), $now,
            ]);

        // Snapshot new ownership row (old row is deactivated, never deleted)
        $db->prepare("UPDATE crm_lead_ownership SET isActive = 0, updatedAt = ? WHERE institutionId = ? AND enquiryId = ? AND isActive = 1")
            ->execute([$now, $instId, $enq['id']]);
        $db->prepare("INSERT INTO crm_lead_ownership (id, institutionId, branchId, enquiryId, originalOwnerId, originalOwnerName, originalOwnerAt, currentOwnerId, currentOwnerName, currentResponsibleId, temporaryAssigneeId, actualFollowerId, actualCloserId, teamId, handoverType, startDate, endDate, returnToOwnerId, autoReturnAt, reason, approvalStatus, approvedBy, approvedAt, isActive, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)")
            ->execute([
                $ownershipId, $instId, $enq['branchId'] ?? 'HQ', $enq['id'],
                $newOriginalId, $newOriginalName, $ownership['originalOwnerAt'] ?? $now,
                $approvalStatus === 'pending' ? ($fromOwnerId !== '' ? $fromOwnerId : null) : $effectiveOwnerId,
                $approvalStatus === 'pending' ? ($fromOwnerName !== '' ? $fromOwnerName : null) : $effectiveOwnerName,
                $approvalStatus === 'pending' ? ($fromOwnerId !== '' ? $fromOwnerId : null) : $effectiveOwnerId,
                $tempId !== '' ? $tempId : null,
                $ownership['actualFollowerId'] ?? null, $ownership['actualCloserId'] ?? null,
                $teamId !== '' ? $teamId : null, $type, $startDate, $endDate,
                $type === 'permanent' ? null : ($ownership['originalOwnerId'] ?? $fromOwnerId),
                $autoReturnAt, $reason, $approvalStatus, $approvalStatus === 'approved' ? (string)($user['id'] ?? '') : null,
                $approvalStatus === 'approved' ? $now : null,
                (string)($user['id'] ?? ''), $now, $now,
            ]);

        if ($approvalStatus === 'approved' && $effectiveOwnerId) {
            $db->prepare("UPDATE enquiries SET currentOwnerId = ?, currentOwnerName = ?, temporaryAssigneeId = ?, teamId = ?, assignedTo = ?, assignedName = ?, ownershipStartedAt = ?, lastActivityAt = ?, updatedAt = ? WHERE id = ?")
                ->execute([
                    $effectiveOwnerId, $effectiveOwnerName, $tempId !== '' ? $tempId : null, $teamId !== '' ? $teamId : null,
                    $effectiveOwnerId, $effectiveOwnerName, $now, $now, $now, $enq['id'],
                ]);
            $realigned = oxyfitCrmRealignFollowups($db, (string)$enq['id'], $effectiveOwnerId, $effectiveOwnerName, $reason);
        } else {
            $realigned = 0;
            $db->prepare("UPDATE enquiries SET updatedAt = ? WHERE id = ?")->execute([$now, $enq['id']]);
        }

        // Activity records retain performer + ownership snapshot.
        $meta = ['handoverId' => $handoverId, 'type' => $type, 'from' => $fromOwnerId, 'to' => $effectiveOwnerId, 'temporaryAssigneeId' => $tempId ?: null, 'approvalStatus' => $approvalStatus, 'followupsRealigned' => $realigned];
        $db->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, subject, note, actorId, actorName, actorRole, metaJson, performerId, performerName, ownershipSnapshotJson, createdAt, updatedAt) VALUES (?, ?, ?, ?, 'handover', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                generateUuid('ena'), $enq['id'], $instId, $enq['branchId'] ?? 'HQ',
                'Lead handover (' . $type . ')', $reason, (string)($user['id'] ?? ''), (string)($user['name'] ?? $user['username'] ?? ''),
                (string)($user['role'] ?? ''), json_encode($meta), (string)($user['id'] ?? ''), (string)($user['name'] ?? ''),
                json_encode(oxyfitCrmOwnershipSnapshot(['originalOwnerId' => $newOriginalId, 'currentOwnerId' => $effectiveOwnerId, 'temporaryAssigneeId' => $tempId ?: null, 'teamId' => $teamId ?: null])), $now, $now,
            ]);
        logAudit('crm', $approvalStatus === 'pending' ? 'handover_requested' : 'handover_completed', 'enquiry', (string)$enq['id'], "Lead handover ({$type}) from {$fromOwnerName} to {$effectiveOwnerName}", $meta, $user, $instId, $enq['branchId'] ?? null);
        if ($approvalStatus === 'approved' && $effectiveOwnerId) {
            oxyfitCrmRunAutomations($db, 'handover_completed', $enq['id'], ['toOwnerId' => $effectiveOwnerId, 'handoverType' => $type], $user, $instId);
            if (in_array($type, ['leave', 'absence'], true)) {
                oxyfitCrmRunAutomations($db, 'owner_leave', $enq['id'], ['fromOwnerId' => $fromOwnerId, 'toOwnerId' => $effectiveOwnerId, 'handoverType' => $type], $user, $instId);
            }
        }
        if ($startedOwnTx) $db->commit();
    } catch (Throwable $e) {
        if ($startedOwnTx && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $freshEnq = oxyfitCrmFindEnquiry($db, (string)$enq['id'], $instId);
    return [
        'handoverId' => $handoverId,
        'ownership' => oxyfitCrmOwnershipActive($db, $instId, (string)$enq['id']),
        'enquiry' => $freshEnq,
        'followupsRealigned' => $realigned,
        'approvalStatus' => $approvalStatus,
    ];
}

function oxyfitCrmApproveHandover(PDO $db, string $handoverId, string $decision, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $actorRole = normalizeRoleKey($user['role'] ?? '');
    if (!isRootUser($user) && !isTenantAdmin($user) && !in_array($actorRole, ['global_manager', 'branch_manager'], true)) {
        throw new RuntimeException('403 Forbidden. Manager authority required to approve lead handovers.');
    }
    $st = $db->prepare("SELECT * FROM crm_handovers WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$handoverId, $instId]);
    $h = $st->fetch(PDO::FETCH_ASSOC);
    if (!$h) throw new InvalidArgumentException('Handover request not found.');
    if (($h['approvalStatus'] ?? '') !== 'pending') throw new InvalidArgumentException('Handover is not pending approval.');
    $decision = strtolower(trim($decision));
    if (!in_array($decision, ['approve', 'reject'], true)) throw new InvalidArgumentException('Invalid approval decision.');
    $now = date('c');
    $enq = oxyfitCrmFindEnquiry($db, (string)$h['enquiryId'], $instId);
    if (!$enq) throw new InvalidArgumentException('Lead not found.');
    if (!isRootUser($user)) {
        $branchErr = getBranchAccessError($user, (string)($enq['branchId'] ?? 'HQ'), $instId);
        if ($branchErr !== null) throw new RuntimeException($branchErr);
    }
    if ($decision === 'approve') {
        $db->prepare("UPDATE crm_handovers SET approvalStatus = 'approved', status = 'active', approvedBy = ?, approvedAt = ? WHERE id = ?")
            ->execute([(string)($user['id'] ?? ''), $now, $h['id']]);
        $ownerId = (string)($h['toOwnerId'] ?: ($h['returnToOwnerId'] ?? ''));
        $ownerName = (string)($h['toOwnerName'] ?? '');
        $db->prepare("UPDATE crm_lead_ownership SET approvalStatus = 'approved', approvedBy = ?, approvedAt = ?, currentOwnerId = ?, currentOwnerName = ?, currentResponsibleId = ?, updatedAt = ? WHERE institutionId = ? AND enquiryId = ? AND isActive = 1")
            ->execute([(string)($user['id'] ?? ''), $now, $ownerId ?: null, $ownerName ?: null, $ownerId ?: null, $now, $instId, $h['enquiryId']]);
        if ($ownerId !== '') {
            $db->prepare("UPDATE enquiries SET currentOwnerId = ?, currentOwnerName = ?, assignedTo = ?, assignedName = ?, ownershipStartedAt = ?, updatedAt = ? WHERE id = ?")
                ->execute([$ownerId, $ownerName ?: null, $ownerId, $ownerName ?: null, $now, $now, $enq['id']]);
            oxyfitCrmRealignFollowups($db, (string)$enq['id'], $ownerId, $ownerName, 'approval');
        }
        logAudit('crm', 'handover_approved', 'enquiry', (string)$enq['id'], "Handover {$h['id']} approved.", [], $user, $instId, $enq['branchId'] ?? null);
    } else {
        $db->prepare("UPDATE crm_handovers SET approvalStatus = 'rejected', status = 'rejected', approvedBy = ?, approvedAt = ? WHERE id = ?")->execute([(string)($user['id'] ?? ''), $now, $h['id']]);
        $db->prepare("UPDATE crm_lead_ownership SET approvalStatus = 'rejected', updatedAt = ? WHERE institutionId = ? AND enquiryId = ? AND isActive = 1")->execute([$now, $instId, $h['enquiryId']]);
        logAudit('crm', 'handover_rejected', 'enquiry', (string)$enq['id'], "Handover {$h['id']} rejected.", [], $user, $instId, $enq['branchId'] ?? null);
    }
    return ['handoverId' => $h['id'], 'decision' => $decision];
}

/**
 * Process temporary handovers due for auto-return. Returns count returned/escalated.
 * Original owner availability is checked before returning (disabled/leave/unavailable owners are skipped).
 */
function oxyfitCrmProcessDueReturns(PDO $db, ?string $institutionId = null, ?string $enquiryId = null): array {
    $now = date('c');
    $where = ["isActive = 1", "autoReturnAt IS NOT NULL", "autoReturnAt <= ?", "handoverType <> 'permanent'"];
    $params = [$now];
    if ($institutionId) { $where[] = 'institutionId = ?'; $params[] = $institutionId; }
    if ($enquiryId) { $where[] = 'enquiryId = ?'; $params[] = $enquiryId; }
    $st = $db->prepare("SELECT * FROM crm_lead_ownership WHERE " . implode(' AND ', $where) . " LIMIT 200");
    $st->execute($params);
    $out = ['returned' => 0, 'escalated' => 0, 'closed' => 0, 'items' => []];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $own) {
        $instId = (string)$own['institutionId'];
        $leadSt = $db->prepare("SELECT status, archivedAt FROM enquiries WHERE id = ? AND institutionId = ? LIMIT 1");
        $leadSt->execute([$own['enquiryId'], $instId]);
        $leadRow = $leadSt->fetch(PDO::FETCH_ASSOC) ?: [];
        if (in_array(strtolower((string)($leadRow['status'] ?? '')), ['converted', 'won', 'lost', 'closed', 'archived'], true) || !empty($leadRow['archivedAt'])) {
            // A closed lead keeps its closing owner: end the cover without reassigning anything.
            $nowStr = date('c');
            $db->prepare("UPDATE crm_lead_ownership SET autoReturnAt = NULL, updatedAt = ? WHERE id = ?")->execute([$nowStr, $own['id']]);
            try {
                $db->prepare("UPDATE crm_handovers SET status = 'ended', endedAt = ?, endedReason = ? WHERE institutionId = ? AND enquiryId = ? AND status = 'active' AND handoverType <> 'permanent'")
                    ->execute([$nowStr, 'Temporary cover ended; lead already closed so it was not returned', $instId, $own['enquiryId']]);
            } catch (Throwable $e) {}
            logAudit('crm', 'handover_return_skipped_closed', 'enquiry', (string)$own['enquiryId'], 'Temporary cover ended without return because the lead is already closed.', ['ownershipId' => $own['id'], 'leadStatus' => $leadRow['status'] ?? ''], null, $instId, $own['branchId'] ?? null);
            $out['closed']++;
            continue;
        }
        $returnId = (string)($own['returnToOwnerId'] ?: ($own['originalOwnerId'] ?? ''));
        $returnUser = $returnId !== '' ? oxyfitCrmUserSummary($db, $returnId, $instId) : null;
        $available = $returnUser && strtolower((string)($returnUser['status'] ?? 'active')) === 'active';
        if (!$available) {
            // Never return to unavailable owner: flag for manager review, keep temp assignment active.
            try {
                $newReason = trim((string)($own['reason'] ?? '')) . " [Auto-return blocked: original owner unavailable]";
                $db->prepare("UPDATE crm_lead_ownership SET approvalStatus = 'pending_manager_review', reason = ?, autoReturnAt = ?, updatedAt = ? WHERE id = ?")
                    ->execute([$newReason, date('c', time() + 3600), date('c'), $own['id']]);
                logAudit('crm', 'handover_return_blocked', 'enquiry', (string)$own['enquiryId'], 'Auto-return blocked because original owner is unavailable.', ['ownershipId' => $own['id']], null, $instId, $own['branchId'] ?? null);
            } catch (Throwable $e) {}
            $out['escalated']++;
            continue;
        }
        $returnName = (string)($returnUser['name'] ?? '');
        $curId = (string)($own['currentOwnerId'] ?? '');
        $nowStr = date('c');
        $db->prepare("UPDATE crm_lead_ownership SET isActive = 0, updatedAt = ? WHERE id = ?")->execute([$nowStr, $own['id']]);
        $db->prepare("INSERT INTO crm_lead_ownership (id, institutionId, branchId, enquiryId, originalOwnerId, originalOwnerName, originalOwnerAt, currentOwnerId, currentOwnerName, currentResponsibleId, actualFollowerId, actualCloserId, teamId, handoverType, startDate, reason, approvalStatus, approvedBy, approvedAt, isActive, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'auto_return', ?, ?, 'approved', 'system', ?, 1, 'system', ?, ?)")
            ->execute([
                generateUuid('own'), $instId, $own['branchId'] ?? 'HQ', $own['enquiryId'],
                $returnId, $returnName, $own['originalOwnerAt'] ?? $nowStr,
                $returnId, $returnName, $returnId, $own['actualFollowerId'] ?? null, $own['actualCloserId'] ?? null, $own['teamId'] ?? null,
                $nowStr, 'Automatic return after temporary handover expiry', $nowStr, $nowStr, $nowStr,
            ]);
        $db->prepare("UPDATE enquiries SET currentOwnerId = ?, currentOwnerName = ?, temporaryAssigneeId = NULL, assignedTo = ?, assignedName = ?, ownershipStartedAt = ?, lastActivityAt = ?, updatedAt = ? WHERE id = ?")
            ->execute([$returnId, $returnName, $returnId, $returnName, $nowStr, $nowStr, $nowStr, $own['enquiryId']]);
        oxyfitCrmRealignFollowups($db, (string)$own['enquiryId'], $returnId, $returnName, 'auto-return');
        $db->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, subject, note, actorId, actorName, performerId, performerName, ownershipSnapshotJson, createdAt) VALUES (?, ?, ?, ?, 'auto_return', ?, ?, 'system', 'System', 'system', 'System', ?, ?)")
            ->execute([generateUuid('ena'), $own['enquiryId'], $instId, $own['branchId'] ?? 'HQ', 'Temporary handover auto-returned', "Returned from {$curId} to {$returnName}", json_encode(['originalOwnerId' => $returnId, 'currentOwnerId' => $returnId, 'handoverType' => 'auto_return']), $nowStr]);
        try {
            $db->prepare("UPDATE crm_handovers SET status = 'auto_returned', endedAt = ?, endedReason = ? WHERE institutionId = ? AND enquiryId = ? AND status = 'active' AND handoverType <> 'permanent'")
                ->execute([$nowStr, 'Automatic return after temporary handover expiry', $instId, $own['enquiryId']]);
        } catch (Throwable $e) {}
        logAudit('crm', 'handover_auto_returned', 'enquiry', (string)$own['enquiryId'], "Temporary handover auto-returned to {$returnName}.", ['from' => $curId, 'to' => $returnId], null, $instId, $own['branchId'] ?? null);
        $out['returned']++;
        $out['items'][] = ['enquiryId' => $own['enquiryId'], 'returnedTo' => $returnId];
    }
    return $out;
}

function oxyfitCrmAddFollowup(PDO $db, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $enq = oxyfitCrmFindEnquiry($db, trim((string)($body['enquiryId'] ?? '')), $instId);
    if (!$enq) throw new InvalidArgumentException('Lead/enquiry not found.');
    if (!isRootUser($user)) assertBranchAccess($user, (string)($enq['branchId'] ?? 'HQ'), $instId);
    $ownership = oxyfitCrmEnsureOwnership($db, $enq, $user);
    $due = oxyfitCrmNormDate($body['dueAt'] ?? ($body['dueDate'] ?? ''));
    if (!$due) throw new InvalidArgumentException('A valid follow-up due date/time is required.');
    $assignedTo = trim((string)($body['assignedTo'] ?? ($ownership['currentOwnerId'] ?? '')));
    $assignedName = '';
    if ($assignedTo !== '') {
        $u = oxyfitCrmUserSummary($db, $assignedTo, $instId);
        if (!$u) throw new InvalidArgumentException('Assigned follow-up user not found.');
        if (normalizeRoleKey((string)($u['role'] ?? '')) === 'member') throw new InvalidArgumentException('Members cannot be assigned CRM follow-ups.');
        $assignedTo = (string)$u['id'];
        $assignedName = (string)$u['name'];
    }
    $priority = strtolower(trim((string)($body['priority'] ?? 'normal')));
    if (!in_array($priority, ['low', 'normal', 'high', 'urgent'], true)) $priority = 'normal';
    $channel = strtolower(trim((string)($body['channel'] ?? 'call')));
    if (!in_array($channel, ['call', 'meeting', 'email', 'whatsapp', 'visit', 'sms', 'task', 'note'], true)) $channel = 'call';
    $id = generateUuid('fol');
    $now = date('c');
    $db->prepare("INSERT INTO crm_followups (id, institutionId, branchId, enquiryId, ownerUserId, ownerName, assignedTo, assignedName, dueAt, status, priority, channel, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?)")
        ->execute([$id, $instId, $enq['branchId'] ?? 'HQ', $enq['id'], $ownership['currentOwnerId'] ?? null, $ownership['currentOwnerName'] ?? null, $assignedTo ?: null, $assignedName ?: null, $due, $priority, $channel, trim((string)($body['notes'] ?? '')), (string)($user['id'] ?? ''), $now, $now]);
    oxyfitCrmSyncNextFollowup($db, (string)$enq['id']);
    // Also record timeline activity
    $db->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, subject, note, nextFollowUpAt, channel, actorId, actorName, actorRole, performerId, performerName, dueAt, ownershipSnapshotJson, createdAt, updatedAt) VALUES (?, ?, ?, ?, 'followup', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([generateUuid('ena'), $enq['id'], $instId, $enq['branchId'] ?? 'HQ', 'Follow-up scheduled', trim((string)($body['notes'] ?? 'Follow-up')), $due, $channel, (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), (string)($user['role'] ?? ''), (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), $due, json_encode(oxyfitCrmOwnershipSnapshot($ownership)), $now, $now]);
    logAudit('crm', 'followup_created', 'enquiry', (string)$enq['id'], "Follow-up scheduled for {$due}.", ['followupId' => $id, 'assignedTo' => $assignedTo], $user, $instId, $enq['branchId'] ?? null);
    try { oxyfitCrmRunAutomations($db, 'followup_created', (string)$enq['id'], ['followupId' => $id, 'dueAt' => $due], $user, $instId); } catch (Throwable $e) {}
    return ['id' => $id, 'dueAt' => $due, 'assignedTo' => $assignedTo];
}

function oxyfitCrmCompleteFollowup(PDO $db, string $id, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $st = $db->prepare("SELECT * FROM crm_followups WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $instId]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) throw new InvalidArgumentException('Follow-up not found.');
    if (!isRootUser($user)) assertBranchAccess($user, (string)($f['branchId'] ?? 'HQ'), $instId);
    $status = strtolower(trim((string)($body['status'] ?? 'completed')));
    if (!in_array($status, ['completed', 'cancelled', 'rescheduled', 'no_response'], true)) $status = 'completed';
    $now = date('c');
    if ($status === 'rescheduled' && empty($body['rescheduleAt'])) throw new InvalidArgumentException('A new due date/time is required to reschedule a follow-up.');
    $due = !empty($body['rescheduleAt']) ? oxyfitCrmNormDate($body['rescheduleAt']) : null;
    if ($status === 'rescheduled' && !$due) throw new InvalidArgumentException('Invalid reschedule date/time.');
    $outcomeText = trim((string)($body['outcome'] ?? ''));
    if ($outcomeText === '' && !empty($body['notes'])) $outcomeText = trim((string)$body['notes']);
    $newNotes = trim((string)($f['notes'] ?? ''));
    if ($outcomeText !== '') $newNotes = trim($newNotes . "\n[Outcome: {$status}] " . $outcomeText);
    $db->prepare("UPDATE crm_followups SET status = ?, outcome = ?, notes = ?, completedAt = ?, completedBy = ?, dueAt = COALESCE(?, dueAt), updatedAt = ? WHERE id = ?")
        ->execute([$status, $outcomeText !== '' ? $outcomeText : null, $newNotes, $now, (string)($user['id'] ?? ''), $due, $now, $id]);
    $enq = oxyfitCrmFindEnquiry($db, (string)$f['enquiryId'], $instId);
    if ($enq) {
        $ownership = oxyfitCrmEnsureOwnership($db, $enq, $user);
        $db->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, subject, note, actorId, actorName, actorRole, performerId, performerName, completedAt, ownershipSnapshotJson, createdAt, updatedAt) VALUES (?, ?, ?, ?, 'followup', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('ena'), $enq['id'], $instId, $enq['branchId'] ?? 'HQ', "Follow-up {$status}", $outcomeText, (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), (string)($user['role'] ?? ''), (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), $now, json_encode(oxyfitCrmOwnershipSnapshot($ownership)), $now, $now]);
        // Actual follower tracking
        $db->prepare("UPDATE crm_lead_ownership SET actualFollowerId = COALESCE(actualFollowerId, ?), updatedAt = ? WHERE institutionId = ? AND enquiryId = ? AND isActive = 1")
            ->execute([(string)($user['id'] ?? ''), $now, $instId, $enq['id']]);
        $db->prepare("UPDATE enquiries SET lastActivityAt = ?, updatedAt = ? WHERE id = ?")->execute([$now, $now, $enq['id']]);
        oxyfitCrmSyncNextFollowup($db, (string)$enq['id']);
    }
    logAudit('crm', 'followup_' . $status, 'enquiry', (string)($f['enquiryId'] ?? ''), "Follow-up {$id} marked {$status}.", ['outcome' => $outcomeText, 'rescheduleAt' => $due], $user, $instId, $f['branchId'] ?? null);
    return ['id' => $id, 'status' => $status, 'outcome' => $outcomeText];
}

function oxyfitCrmAddActivity(PDO $db, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $enq = oxyfitCrmFindEnquiry($db, trim((string)($body['enquiryId'] ?? '')), $instId);
    if (!$enq) throw new InvalidArgumentException('Lead/enquiry not found.');
    if (!isRootUser($user)) assertBranchAccess($user, (string)($enq['branchId'] ?? 'HQ'), $instId);
    $ownership = oxyfitCrmEnsureOwnership($db, $enq, $user);
    $type = strtolower(trim((string)($body['activityType'] ?? 'note')));
    if ($type === 'comment') $type = 'internal_comment';
    if (!in_array($type, ['call', 'meeting', 'email', 'whatsapp', 'reminder', 'task', 'internal_comment', 'note', 'sms', 'followup'], true)) {
        throw new InvalidArgumentException('Unsupported activity type.');
    }
    if ($type === 'whatsapp') {
        // WhatsApp activities are only recorded manually unless an approved integration exists.
        $cfg = $db->query("SELECT COUNT(*) FROM whatsapp_configs WHERE institutionId = " . $db->quote($instId) . " AND LOWER(COALESCE(status,'')) = 'active'")->fetchColumn();
        if ((int)$cfg === 0 && empty($body['manualRecord'])) {
            throw new InvalidArgumentException('WhatsApp integration is not active. Use manual activity logging with manualRecord=true.');
        }
    }
    $subject = trim((string)($body['subject'] ?? ''));
    if ($subject === '') $subject = ucfirst($type);
    $note = trim((string)($body['note'] ?? ''));
    $dueAt = oxyfitCrmNormDate($body['dueAt'] ?? '');
    $reminderAt = oxyfitCrmNormDate($body['reminderAt'] ?? '');
    $visibility = strtolower(trim((string)($body['visibility'] ?? 'team')));
    if (!in_array($visibility, ['team', 'private', 'managers'], true)) $visibility = 'team';
    $id = generateUuid('ena');
    $now = date('c');
    $db->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, subject, note, nextFollowUpAt, channel, actorId, actorName, actorRole, metaJson, performerId, performerName, ownershipSnapshotJson, completedAt, dueAt, reminderAt, visibility, parentId, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $id, $enq['id'], $instId, $enq['branchId'] ?? 'HQ', $type, $subject, $note,
            $body['nextFollowUpAt'] ?? null, $type, (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), (string)($user['role'] ?? ''),
            json_encode(['performedAt' => $now, 'ownership' => oxyfitCrmOwnershipSnapshot($ownership)]),
            (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), json_encode(oxyfitCrmOwnershipSnapshot($ownership)),
            !empty($body['completed']) ? $now : null, $dueAt, $reminderAt, $visibility, !empty($body['parentId']) ? (string)$body['parentId'] : null, $now, $now,
        ]);
    $db->prepare("UPDATE crm_lead_ownership SET actualFollowerId = COALESCE(actualFollowerId, ?), updatedAt = ? WHERE institutionId = ? AND enquiryId = ? AND isActive = 1")
        ->execute([(string)($user['id'] ?? ''), $now, $instId, $enq['id']]);
    $db->prepare("UPDATE enquiries SET lastActivityAt = ?, lastContactedAt = CASE WHEN ? IN ('call','meeting','email','whatsapp','sms') THEN ? ELSE lastContactedAt END, updatedAt = ? WHERE id = ?")
        ->execute([$now, $type, $now, $now, $enq['id']]);
    logAudit('crm', 'activity_logged', 'enquiry', (string)$enq['id'], "CRM activity logged: {$type} - {$subject}", ['activityId' => $id, 'type' => $type], $user, $instId, $enq['branchId'] ?? null);
    try { oxyfitCrmRunAutomations($db, 'activity_logged', (string)$enq['id'], ['activityType' => $type], $user, $instId); } catch (Throwable $e) {}
    if (empty($enq['lastContactedAt']) && in_array($type, ['call', 'meeting', 'email', 'whatsapp', 'sms'], true)) {
        $minutes = !empty($enq['createdAt']) ? max(0, (int)round((time() - strtotime((string)$enq['createdAt'])) / 60)) : null;
        try { oxyfitCrmRunAutomations($db, 'first_response', (string)$enq['id'], ['activityType' => $type, 'responseMinutes' => $minutes], $user, $instId); } catch (Throwable $e) {}
    }
    return ['id' => $id];
}

function oxyfitCrmAddAttachment(PDO $db, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $enq = oxyfitCrmFindEnquiry($db, trim((string)($body['enquiryId'] ?? '')), $instId);
    if (!$enq) throw new InvalidArgumentException('Lead/enquiry not found.');
    if (!isRootUser($user)) assertBranchAccess($user, (string)($enq['branchId'] ?? 'HQ'), $instId);
    $fileName = trim((string)($body['fileName'] ?? ''));
    $fileName = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/', '_', $fileName);
    if ($fileName === '' || strlen($fileName) > 180) throw new InvalidArgumentException('A valid file name is required.');
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $allowedExt = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt'];
    if (!in_array($ext, $allowedExt, true)) throw new InvalidArgumentException('File type is not permitted.');
    $b64 = (string)($body['contentBase64'] ?? '');
    $b64 = preg_replace('/^data:[^;]+;base64,/', '', $b64);
    $bin = base64_decode($b64, true);
    if ($bin === false) throw new InvalidArgumentException('Invalid attachment data.');
    if (strlen($bin) > 5 * 1024 * 1024) throw new InvalidArgumentException('Attachment exceeds the 5 MB limit.');
    $mime = strtolower(trim((string)($body['mimeType'] ?? 'application/octet-stream')));
    if (!preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime)) $mime = 'application/octet-stream';
    // Reject executable/script content masquerading as documents.
    if (preg_match('/<\?php|<script/i', substr($bin, 0, 4096))) throw new InvalidArgumentException('Attachment content rejected by safety scan.');
    $id = generateUuid('att');
    $now = date('c');
    $db->prepare("INSERT INTO crm_attachments (id, institutionId, branchId, entityType, entityId, fileName, mimeType, sizeBytes, contentData, uploadedBy, uploadedByName, createdAt) VALUES (?, ?, ?, 'enquiry', ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$id, $instId, $enq['branchId'] ?? 'HQ', $enq['id'], $fileName, $mime, strlen($bin), base64_encode($bin), (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), $now]);
    logAudit('crm', 'attachment_uploaded', 'enquiry', (string)$enq['id'], "Attachment '{$fileName}' uploaded.", ['attachmentId' => $id, 'size' => strlen($bin)], $user, $instId, $enq['branchId'] ?? null);
    return ['id' => $id, 'fileName' => $fileName, 'sizeBytes' => strlen($bin)];
}

/**
 * CRM automation engine. Rule runs are idempotent per (rule, entity, trigger, action)
 * via the unique actionKey so duplicate jobs/requests cannot double-execute.
 */
function oxyfitCrmRunAutomations(PDO $db, string $trigger, string $enquiryId, array $context = [], array $actor = [], ?string $institutionId = null): array {
    $enq = oxyfitCrmFindEnquiry($db, $enquiryId, (string)($institutionId ?: ($actor['institutionId'] ?? 'inst_default')));
    if (!$enq) return [];
    $instId = (string)$enq['institutionId'];
    try {
        $st = $db->prepare("SELECT * FROM crm_automation_rules WHERE institutionId = ? AND triggerEvent = ? AND isActive = 1 AND (branchId = 'all' OR branchId = ? OR branchId = '' OR branchId IS NULL) ORDER BY createdAt ASC");
        $st->execute([$instId, $trigger, $enq['branchId'] ?? 'HQ']);
        $rules = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
    $executed = [];
    foreach ($rules as $rule) {
        try {
            $cond = json_decode((string)($rule['conditionsJson'] ?? '{}'), true) ?: [];
            $actions = json_decode((string)($rule['actionsJson'] ?? '[]'), true) ?: [];
            if (!oxyfitCrmAutomationMatches($rule, $cond, $enq, $context)) continue;
            $resultActions = [];
            foreach ($actions as $action) {
                if (!is_array($action)) continue;
                $type = strtolower(trim((string)($action['type'] ?? '')));
                if ($type === '') continue;
                $actionKey = hash('sha256', implode('|', [$rule['id'], $enq['id'], $trigger, $type, json_encode($action['params'] ?? $action), (string)($context['runKey'] ?? '')]));
                // Idempotent insert: unique index on actionKey blocks duplicate execution.
                try {
                    $db->prepare("INSERT INTO crm_automation_runs (id, ruleId, institutionId, entityType, entityId, actionKey, status, detailsJson, createdAt) VALUES (?, ?, ?, 'enquiry', ?, ?, 'executed', ?, ?)")
                        ->execute([generateUuid('arun'), $rule['id'], $instId, $enq['id'], $actionKey, json_encode(['trigger' => $trigger, 'action' => $type]), date('c')]);
                } catch (Throwable $dup) {
                    $resultActions[] = ['type' => $type, 'skipped' => 'duplicate_execution'];
                    continue;
                }
                $params = is_array($action['params'] ?? null) ? $action['params'] : $action;
                $res = oxyfitCrmAutomationApply($db, $type, $params, $enq, $rule, $actor, $instId);
                $resultActions[] = ['type' => $type] + $res;
            }
            $db->prepare("UPDATE crm_automation_rules SET executionCount = COALESCE(executionCount, 0) + 1, lastRunAt = ?, updatedAt = ? WHERE id = ?")
                ->execute([date('c'), date('c'), $rule['id']]);
            $executed[] = ['ruleId' => $rule['id'], 'actions' => $resultActions];
        } catch (Throwable $e) {
            error_log('[CRM Automation] ' . $e->getMessage());
        }
    }
    return $executed;
}

function oxyfitCrmAutomationMatches(array $rule, array $cond, array $enq, array $context): bool {
    $check = static function ($actual, $expected, string $op): bool {
        $op = $op ?: 'eq';
        if ($op === 'neq') return strcasecmp((string)$actual, (string)$expected) !== 0;
        if ($op === 'in') return in_array(strtolower((string)$actual), array_map('strtolower', (array)$expected), true);
        if ($op === 'not_in') return !in_array(strtolower((string)$actual), array_map('strtolower', (array)$expected), true);
        if ($op === 'gte') return (float)$actual >= (float)$expected;
        if ($op === 'lte') return (float)$actual <= (float)$expected;
        if ($op === 'contains') return stripos((string)$actual, (string)$expected) !== false;
        return strcasecmp((string)$actual, (string)$expected) === 0;
    };
    foreach ($cond as $field => $spec) {
        $op = 'eq'; $expected = $spec;
        if (is_array($spec) && array_key_exists('op', $spec)) { $op = (string)$spec['op']; $expected = $spec['value'] ?? null; }
        $actual = $enq[$field] ?? ($context[$field] ?? null);
        if ($field === 'minScore') {
            if ((int)($enq['score'] ?? 0) < (int)$expected) return false;
            continue;
        }
        if ($field === 'noActivityDays') {
            $last = $enq['lastActivityAt'] ?? $enq['lastContactedAt'] ?? $enq['updatedAt'] ?? null;
            if (!$last || (time() - strtotime($last)) < (int)$expected * 86400) return false;
            continue;
        }
        if (!is_array($expected) && !$check($actual, $expected, $op)) return false;
        if (is_array($expected) && !$check($actual, $expected, $op)) return false;
    }
    return true;
}

function oxyfitCrmAutomationApply(PDO $db, string $type, array $params, array $enq, array $rule, array $actor, string $instId): array {
    $now = date('c');
    $enqId = (string)$enq['id'];
    switch ($type) {
        case 'assign_owner':
        case 'assign_lead':
            if (in_array(strtolower((string)($enq['status'] ?? '')), OXYFIT_CRM_CLOSED_STATUSES, true)) return ['skipped' => 'closed_lead'];
            $target = trim((string)($params['userId'] ?? ($params['toOwnerId'] ?? '')));
            if ($target === '' || $target === (string)($enq['currentOwnerId'] ?? '')) return ['skipped' => 'same_or_missing_owner'];
            // Prevent automation loops: never reassign back to a user who was owner earlier in this same run chain.
            $visited = $db->prepare("SELECT COUNT(*) FROM crm_automation_runs WHERE entityId = ? AND ruleId = ? AND actionKey LIKE ?");
            $u = oxyfitCrmUserSummary($db, $target, $instId);
            if (!$u || !oxyfitIsCrmAssignableUser($u)) return ['skipped' => 'invalid_owner'];
            try {
                oxyfitCrmHandover($db, ['enquiryId' => $enqId, 'toOwnerId' => $target, 'handoverType' => 'workload_auto', 'reason' => 'Automation rule: ' . $rule['name'], 'autoReturnHours' => (int)($params['autoReturnHours'] ?? 0) ?: null], ['id' => 'system', 'username' => 'automation', 'name' => 'Automation', 'role' => 'root', 'institutionId' => $instId]);
            } catch (Throwable $e) {
                return ['skipped' => 'handover_blocked', 'error' => $e->getMessage()];
            }
            return ['assignedTo' => $target];
        case 'set_priority':
            $p = strtolower(trim((string)($params['priority'] ?? 'normal')));
            if (!in_array($p, ['low', 'normal', 'high', 'urgent'], true)) $p = 'normal';
            $db->prepare("UPDATE enquiries SET priority = ?, updatedAt = ? WHERE id = ?")->execute([$p, $now, $enqId]);
            return ['priority' => $p];
        case 'set_stage':
            $stage = trim((string)($params['stage'] ?? ''));
            if ($stage === '') return ['skipped' => 'missing_stage'];
            $db->prepare("UPDATE enquiries SET stage = ?, updatedAt = ? WHERE id = ?")->execute([$stage, $now, $enqId]);
            return ['stage' => $stage];
        case 'add_tag':
            $tag = trim((string)($params['tag'] ?? ''));
            if ($tag === '') return ['skipped' => 'missing_tag'];
            $tags = json_decode((string)($enq['tagsJson'] ?? '[]'), true) ?: [];
            $tags = is_array($tags) ? $tags : [];
            if (!in_array($tag, $tags, true)) $tags[] = $tag;
            $db->prepare("UPDATE enquiries SET tagsJson = ?, updatedAt = ? WHERE id = ?")->execute([json_encode($tags), $now, $enqId]);
            return ['tag' => $tag];
        case 'create_followup':
            $hours = max(1, min(720, (int)($params['afterHours'] ?? 24)));
            $due = date('c', time() + $hours * 3600);
            $owner = trim((string)($enq['currentOwnerId'] ?? ''));
            $db->prepare("INSERT INTO crm_followups (id, institutionId, branchId, enquiryId, ownerUserId, assignedTo, dueAt, status, priority, channel, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, 'automation', ?, ?)")
                ->execute([generateUuid('fol'), $instId, $enq['branchId'] ?? 'HQ', $enqId, $owner ?: null, $owner ?: null, $due, (string)($params['priority'] ?? 'normal'), (string)($params['channel'] ?? 'call'), trim((string)($params['notes'] ?? 'Automated follow-up')), $now, $now]);
            $db->prepare("UPDATE enquiries SET nextFollowUpAt = ?, updatedAt = ? WHERE id = ?")->execute([$due, $now, $enqId]);
            return ['followupDue' => $due];
        case 'update_score':
            $delta = (int)($params['delta'] ?? 0);
            $curScore = (int)($enq['score'] ?? 0);
            $db->prepare("UPDATE enquiries SET score = ?, updatedAt = ? WHERE id = ?")->execute([max(0, min(100, $curScore + $delta)), $now, $enqId]);
            return ['scoreDelta' => $delta];
        case 'notify':
            try {
                $owner = $enq['currentOwnerId'] ?? null;
                $recipient = $owner ? oxyfitCrmUserSummary($db, (string)$owner, $instId) : null;
                if ($recipient && !empty($recipient['email'])) {
                    require_once __DIR__ . '/queue.php';
                    if (function_exists('oxyfitQueueEmail')) {
                        oxyfitQueueEmail($db, $instId, $enq['branchId'] ?? 'HQ', (string)$recipient['email'], (string)$recipient['name'], trim((string)($params['subject'] ?? 'CRM automation alert')) . ' - OxyFit', '<p>' . htmlspecialchars((string)($params['message'] ?? 'A CRM automation rule was triggered.'), ENT_QUOTES, 'UTF-8') . '</p>', 'crm_automation', ['enquiryId' => $enqId]);
                    }
                }
            } catch (Throwable $e) {}
            return ['notified' => true];
        default:
            return ['skipped' => 'unknown_action'];
    }
}

function oxyfitCrmLeadScore(array $data): int {
    $score = 0;
    if (!empty($data['phone'])) $score += 15;
    if (!empty($data['email'])) $score += 10;
    if (!empty($data['interest'])) $score += 10;
    $source = strtolower((string)($data['source'] ?? ''));
    if (in_array($source, ['referral', 'website', 'google', 'campaign', 'social'], true)) $score += 15;
    if (in_array(strtolower((string)($data['priority'] ?? 'normal')), ['high', 'urgent'], true)) $score += 15;
    if (!empty($data['estimatedValue']) && (float)$data['estimatedValue'] >= 10000) $score += 10;
    if (!empty($data['nextFollowUpAt'])) $score += 10;
    $qual = strtolower((string)($data['qualificationStatus'] ?? ''));
    if (in_array($qual, ['qualified', 'hot'], true)) $score += 25;
    return min(100, $score);
}

/**
 * Patch lead fields not covered by the legacy updateEnquiry() (stage, score, category,
 * campaign, qualification, custom fields, estimated value, archive).
 */
function oxyfitCrmPatchLead(PDO $db, string $enquiryId, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $enq = oxyfitCrmFindEnquiry($db, $enquiryId, $instId);
    if (!$enq) throw new InvalidArgumentException('Lead/enquiry not found.');
    if (!isRootUser($user)) assertBranchAccess($user, (string)($enq['branchId'] ?? 'HQ'), $instId);
    $fields = [];
    $params = [];
    foreach (['stage' => 'stage', 'qualificationStatus' => 'qualificationStatus', 'category' => 'category', 'campaign' => 'campaign', 'lostReason' => 'lostReason'] as $key => $col) {
        if (array_key_exists($key, $body)) {
            $fields[] = "{$col} = ?";
            $params[] = trim((string)$body[$key]) !== '' ? trim((string)$body[$key]) : null;
        }
    }
    // Core editable lead fields from the lead detail form (name, contact, notes, priority, next follow-up).
    if (array_key_exists('name', $body)) {
        $name = trim((string)$body['name']);
        if ($name === '') throw new InvalidArgumentException('Lead name is required.');
        $fields[] = 'name = ?';
        $params[] = $name;
    }
    foreach (['phone', 'email', 'source', 'interest', 'notes'] as $coreKey) {
        if (array_key_exists($coreKey, $body)) {
            $fields[] = "{$coreKey} = ?";
            $params[] = trim((string)$body[$coreKey]);
        }
    }
    if (array_key_exists('email', $body)) {
        $em = strtolower(trim((string)$body['email']));
        if ($em !== '' && !filter_var($em, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
    }
    if (array_key_exists('priority', $body)) {
        $pr = strtolower(trim((string)$body['priority']));
        if (!in_array($pr, ['low', 'normal', 'high', 'urgent'], true)) $pr = 'normal';
        $fields[] = 'priority = ?';
        $params[] = $pr;
    }
    if (array_key_exists('nextFollowUpAt', $body)) {
        $nextFollow = trim((string)($body['nextFollowUpAt'] ?? ''));
        $normalizedNext = $nextFollow !== '' ? (oxyfitCrmNormDate($nextFollow) ?? '') : '';
        if ($nextFollow !== '' && $normalizedNext === '') throw new InvalidArgumentException('Invalid next follow-up date/time.');
        $fields[] = 'nextFollowUpAt = ?';
        $params[] = $normalizedNext !== '' ? $normalizedNext : null;
    }
    if (array_key_exists('score', $body)) {
        $fields[] = 'score = ?';
        $params[] = max(0, min(100, (int)$body['score']));
    }
    if (array_key_exists('estimatedValue', $body)) {
        $fields[] = 'estimatedValue = ?';
        $params[] = max(0, round((float)$body['estimatedValue'], 2));
    }
    if (array_key_exists('tags', $body)) {
        $tags = is_array($body['tags']) ? $body['tags'] : array_filter(array_map('trim', explode(',', (string)$body['tags'])));
        $fields[] = 'tagsJson = ?';
        $params[] = json_encode(array_values(array_unique(array_map('strval', $tags))));
    }
    if (array_key_exists('customFields', $body) && is_array($body['customFields'])) {
        $fields[] = 'customFieldsJson = ?';
        $params[] = json_encode($body['customFields']);
    }
    if (!empty($body['archive'])) {
        $fields[] = "archivedAt = ?";
        $params[] = date('c');
        $fields[] = "status = ?";
        $params[] = 'archived';
    }
    oxyfitCrmAssertValidCloser($db, $instId, $body);
    if (!empty($body['status'])) {
        $st = strtolower(trim((string)$body['status']));
        if (in_array($st, ['new', 'contacted', 'qualified', 'proposal', 'negotiation', 'converted', 'won', 'lost', 'unqualified', 'archived', 'follow_up'], true)) {
            $fields[] = 'status = ?';
            $params[] = $st;
            if (in_array($st, ['converted', 'won'], true)) {
                $fields[] = 'convertedAt = COALESCE(convertedAt, ?)';
                $params[] = date('c');
            }
        }
    }
    $now = date('c');
    $fields[] = 'lastActivityAt = ?';
    $params[] = $now;
    $fields[] = 'updatedAt = ?';
    $params[] = $now;
    $params[] = $enq['id'];
    $db->prepare("UPDATE enquiries SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);

    $oldStatus = strtolower((string)($enq['status'] ?? ''));
    $newStatus = strtolower((string)($body['status'] ?? ($body['archive'] ?? false ? 'archived' : $oldStatus)));
    oxyfitCrmEnsureOwnership($db, $enq, $user);
    logAudit('crm', 'lead_updated', 'enquiry', (string)$enq['id'], 'Lead attributes updated.', ['fields' => array_keys($body)], $user, $instId, $enq['branchId'] ?? null);
    oxyfitCrmApplyOutcomeTransition($db, (string)$enq['id'], $oldStatus, $newStatus, $user, $body);
    try { oxyfitCrmRunAutomations($db, 'lead_updated', (string)$enq['id'], $body, $user, $instId); } catch (Throwable $e) {}
    return oxyfitCrmFindEnquiry($db, (string)$enq['id'], $instId) ?? [];
}

function oxyfitCrmBuildReports(PDO $db, array $user, array $filters = []): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $where = ['e.institutionId = ?'];
    $params = [$instId];
    if (!isRootUser($user) && !isTenantAdmin($user)) {
        $scoped = getScopedBranchIds($user, $db);
        if (is_array($scoped)) {
            if (empty($scoped)) $where[] = '1=0';
            else { $in = implode(',', array_fill(0, count($scoped), '?')); $where[] = "e.branchId IN ($in)"; foreach ($scoped as $b) $params[] = $b; }
        }
    }
    if (!empty($filters['branch']) && $filters['branch'] !== 'all') { $where[] = 'e.branchId = ?'; $params[] = $filters['branch']; }
    $impl = implode(' AND ', $where);

    $rows = $db->prepare("SELECT e.*, o.originalOwnerId, o.originalOwnerName, o.currentOwnerId AS ownCurrentOwnerId, o.currentOwnerName AS ownCurrentOwnerName, o.temporaryAssigneeId, o.actualCloserId AS ownCloserId, o.actualFollowerId, o.teamId, o.handoverType
        FROM enquiries e
        LEFT JOIN crm_lead_ownership o ON o.enquiryId = e.id AND o.isActive = 1 AND o.institutionId = e.institutionId
        WHERE {$impl}");
    $rows->execute($params);
    $leads = $rows->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $bySales = []; $byTeam = []; $bySource = []; $originalVsCurrent = []; $followups = [];
    $byBranch = []; $lostReasons = []; $forecastByStage = []; $stageCache = [];
    $summary = ['totalLeads' => 0, 'won' => 0, 'lost' => 0, 'converted' => 0, 'unqualified' => 0, 'pipelineValue' => 0.0, 'wonValue' => 0.0, 'conversionRate' => 0.0];
    $userNames = [];
    $userLabel = function ($id) use (&$userNames, $db, $instId) {
        $id = (string)$id;
        if ($id === '') return 'Unassigned';
        if (!isset($userNames[$id])) {
            $u = oxyfitCrmUserSummary($db, $id, $instId);
            $userNames[$id] = $u ? (string)$u['name'] : $id;
        }
        return $userNames[$id];
    };
    foreach ($leads as $l) {
        $status = strtolower((string)($l['status'] ?? 'new'));
        $value = (float)($l['estimatedValue'] ?? 0);
        $currentOwner = (string)($l['ownCurrentOwnerId'] ?: ($l['currentOwnerId'] ?? ''));
        $origOwner = (string)($l['originalOwnerId'] ?: ($l['ownerUserId'] ?? ''));
        $closer = (string)($l['ownCloserId'] ?: ($l['actualCloserId'] ?? ''));
        $teamId = (string)($l['teamId'] ?? '');
        $summary['totalLeads']++;
        if (in_array($status, ['won', 'converted'], true)) { $summary['won']++; $summary['wonValue'] += $value; }
        if ($status === 'lost') $summary['lost']++;
        if ($status === 'converted') $summary['converted']++;
        if ($status === 'unqualified') $summary['unqualified']++;
        if (!in_array($status, ['lost', 'unqualified', 'archived'], true)) $summary['pipelineValue'] += $value;

        $curKey = $currentOwner ?: '__unassigned';
        if (!isset($bySales[$curKey])) {
            $bySales[$curKey] = ['ownerId' => $currentOwner, 'ownerName' => $userLabel($currentOwner), 'total' => 0, 'won' => 0, 'lost' => 0, 'pipelineValue' => 0.0, 'currentCount' => 0, 'originalCount' => 0];
        }
        $bySales[$curKey]['total']++;
        if (in_array($status, ['won', 'converted'], true)) $bySales[$curKey]['won']++;
        if ($status === 'lost') $bySales[$curKey]['lost']++;
        if (!in_array($status, ['lost', 'unqualified', 'archived'], true)) $bySales[$curKey]['pipelineValue'] += $value;
        $bySales[$curKey]['currentCount']++;

        $origKey = $origOwner ?: '__unassigned';
        if (!isset($originalVsCurrent[$origKey])) {
            $originalVsCurrent[$origKey] = ['ownerId' => $origOwner, 'ownerName' => $userLabel($origOwner), 'originalCount' => 0, 'currentCount' => 0, 'retained' => 0, 'moved' => 0];
        }
        $originalVsCurrent[$origKey]['originalCount']++;
        if ($origOwner !== '' && $origOwner === $currentOwner) {
            $originalVsCurrent[$origKey]['retained']++;
            $originalVsCurrent[$origKey]['currentCount']++;
        } else {
            $originalVsCurrent[$origKey]['moved']++;
        }

        $br = (string)($l['branchId'] ?? 'HQ') ?: 'HQ';
        if (!isset($byBranch[$br])) $byBranch[$br] = ['branchId' => $br, 'total' => 0, 'won' => 0, 'lost' => 0, 'pipelineValue' => 0.0, 'wonValue' => 0.0, 'conversionRate' => 0.0];
        $byBranch[$br]['total']++;
        if (in_array($status, ['won', 'converted'], true)) { $byBranch[$br]['won']++; $byBranch[$br]['wonValue'] += $value; }
        if ($status === 'lost') {
            $byBranch[$br]['lost']++;
            $reason = trim((string)($l['lostReason'] ?? '')) ?: 'Not recorded';
            $rk = strtolower($reason);
            if (!isset($lostReasons[$rk])) $lostReasons[$rk] = ['reason' => $reason, 'count' => 0, 'value' => 0.0];
            $lostReasons[$rk]['count']++;
            $lostReasons[$rk]['value'] += $value;
        }
        if (!in_array($status, ['won', 'converted', 'lost', 'unqualified', 'archived'], true)) {
            $byBranch[$br]['pipelineValue'] += $value;
            $pk = (string)($l['pipelineKey'] ?? '') ?: 'default';
            if (!isset($stageCache[$pk])) { try { $stageCache[$pk] = oxyfitCrmStages($db, $instId, $pk); } catch (Throwable $e) { $stageCache[$pk] = []; } }
            $sk = $stageCache[$pk] ? oxyfitCrmLeadStageKey($l, $stageCache[$pk]) : ((string)($l['stage'] ?? '') ?: 'new');
            $prob = 0.0; $label = $sk;
            foreach ($stageCache[$pk] as $stg) if ($stg['stageKey'] === $sk) { $prob = (float)($stg['probability'] ?? 0); $label = (string)($stg['label'] ?? $stg['name'] ?? $sk); }
            $fk = $pk . ':' . $sk;
            if (!isset($forecastByStage[$fk])) $forecastByStage[$fk] = ['pipelineKey' => $pk, 'stage' => $sk, 'label' => $label, 'probability' => $prob, 'count' => 0, 'value' => 0.0, 'weightedValue' => 0.0];
            $forecastByStage[$fk]['count']++;
            $forecastByStage[$fk]['value'] += $value;
            $forecastByStage[$fk]['weightedValue'] += $value * $prob / 100;
        }

        $src = (string)($l['source'] ?? 'unknown') ?: 'unknown';
        if (!isset($bySource[$src])) $bySource[$src] = ['source' => $src, 'total' => 0, 'won' => 0, 'lost' => 0, 'converted' => 0, 'conversionRate' => 0.0, 'pipelineValue' => 0.0];
        $bySource[$src]['total']++;
        if (in_array($status, ['won', 'converted'], true)) $bySource[$src]['won']++;
        if ($status === 'converted') $bySource[$src]['converted']++;
        if ($status === 'lost') $bySource[$src]['lost']++;
        if (!in_array($status, ['lost', 'unqualified', 'archived'], true)) $bySource[$src]['pipelineValue'] += $value;

        if ($teamId !== '') {
            if (!isset($byTeam[$teamId])) $byTeam[$teamId] = ['teamId' => $teamId, 'teamName' => $teamId, 'total' => 0, 'won' => 0, 'lost' => 0, 'pipelineValue' => 0.0];
            $byTeam[$teamId]['total']++;
            if (in_array($status, ['won', 'converted'], true)) $byTeam[$teamId]['won']++;
            if ($status === 'lost') $byTeam[$teamId]['lost']++;
            if (!in_array($status, ['lost', 'unqualified', 'archived'], true)) $byTeam[$teamId]['pipelineValue'] += $value;
        }
        $closerKey = $closer ?: '__none';
        if (!isset($bySales['__closers'][$closerKey])) {
            $bySales['__closers'][$closerKey] ??= ['closerId' => $closer, 'closerName' => $closer ? $userLabel($closer) : 'Not closed', 'won' => 0, 'wonValue' => 0.0];
        }
        if (in_array($status, ['won', 'converted'], true)) {
            $bySales['__closers'][$closerKey]['won']++;
            $bySales['__closers'][$closerKey]['wonValue'] += $value;
        }
    }
    $closers = $bySales['__closers'] ?? [];
    unset($bySales['__closers']);
    foreach ($bySales as &$r) { $r['conversionRate'] = $r['total'] > 0 ? round($r['won'] / $r['total'] * 100, 1) : 0.0; }
    unset($r);
    foreach ($bySource as &$r) { $r['conversionRate'] = $r['total'] > 0 ? round($r['converted'] / $r['total'] * 100, 1) : 0.0; }
    unset($r);
    $summary['conversionRate'] = $summary['totalLeads'] > 0 ? round($summary['converted'] / $summary['totalLeads'] * 100, 1) : 0.0;
    $summary['pipelineValue'] = round($summary['pipelineValue'], 2);
    $summary['wonValue'] = round($summary['wonValue'], 2);

    // Teams names
    try {
        $teamStmt = $db->prepare("SELECT id, name FROM crm_teams WHERE institutionId = ?");
        $teamStmt->execute([$instId]);
        foreach ($teamStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $t) {
            if (isset($byTeam[$t['id']])) $byTeam[$t['id']]['teamName'] = (string)$t['name'];
        }
    } catch (Throwable $e) {}

    // Follow-up metrics per salesperson
    $fuWhere = ['institutionId = ?'];
    $fuParams = [$instId];
    if (!empty($filters['branch']) && $filters['branch'] !== 'all') { $fuWhere[] = 'branchId = ?'; $fuParams[] = $filters['branch']; }
    $fuRows = $db->prepare("SELECT * FROM crm_followups WHERE " . implode(' AND ', $fuWhere));
    $fuRows->execute($fuParams);
    $fuByUser = [];
    $nowTs = time();
    foreach ($fuRows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $f) {
        $uid = (string)($f['assignedTo'] ?: ($f['ownerUserId'] ?? '')) ?: '__unassigned';
        if (!isset($fuByUser[$uid])) $fuByUser[$uid] = ['userId' => $uid === '__unassigned' ? '' : $uid, 'userName' => $uid === '__unassigned' ? 'Unassigned' : $userLabel($uid), 'total' => 0, 'pending' => 0, 'completed' => 0, 'overdue' => 0, 'cancelled' => 0, 'completionRate' => 0.0];
        $fuByUser[$uid]['total']++;
        $st = strtolower((string)$f['status']);
        if ($st === 'completed') $fuByUser[$uid]['completed']++;
        elseif ($st === 'cancelled') $fuByUser[$uid]['cancelled']++;
        else {
            $fuByUser[$uid]['pending']++;
            if (!empty($f['dueAt']) && strtotime((string)$f['dueAt']) < $nowTs) $fuByUser[$uid]['overdue']++;
        }
    }
    foreach ($fuByUser as &$f) { $f['completionRate'] = ($f['total'] - $f['cancelled']) > 0 ? round($f['completed'] / max(1, $f['total'] - $f['cancelled']) * 100, 1) : 0.0; }
    unset($f);

    // Handover stats
    $handovers = [];
    try {
        $hStmt = $db->prepare("SELECT handoverType, status, COUNT(*) AS cnt FROM crm_handovers WHERE institutionId = ? GROUP BY handoverType, status");
        $hStmt->execute([$instId]);
        $handovers = $hStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}

    // Workload (active pending leads per current owner)
    $workload = [];
    try {
        $wStmt = $db->prepare("SELECT o.currentOwnerId, o.currentOwnerName, COUNT(*) AS activeLeads FROM crm_lead_ownership o JOIN enquiries e ON e.id = o.enquiryId WHERE o.institutionId = ? AND o.isActive = 1 AND e.status NOT IN ('converted','won','lost','unqualified','archived') GROUP BY o.currentOwnerId, o.currentOwnerName ORDER BY activeLeads DESC");
        $wStmt->execute([$instId]);
        $workload = $wStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}

    // Transfers / temporary handovers detail
    $transfers = [];
    try {
        $tWhere = ['institutionId = ?'];
        $tParams = [$instId];
        if (!isRootUser($user) && !isTenantAdmin($user)) {
            $scoped = getScopedBranchIds($user, $db);
            if (is_array($scoped)) {
                if (empty($scoped)) $tWhere[] = '1=0';
                else { $in = implode(',', array_fill(0, count($scoped), '?')); $tWhere[] = "branchId IN ($in)"; foreach ($scoped as $b) $tParams[] = $b; }
            }
        }
        if (!empty($filters['branch']) && $filters['branch'] !== 'all') { $tWhere[] = 'branchId = ?'; $tParams[] = $filters['branch']; }
        $tStmt = $db->prepare("SELECT * FROM crm_handovers WHERE " . implode(' AND ', $tWhere) . " ORDER BY createdAt DESC LIMIT 200");
        $tStmt->execute($tParams);
        $transfers = $tStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}

    foreach ($byBranch as &$r) { $r['conversionRate'] = $r['total'] > 0 ? round($r['won'] / $r['total'] * 100, 1) : 0.0; $r['pipelineValue'] = round($r['pipelineValue'], 2); $r['wonValue'] = round($r['wonValue'], 2); }
    unset($r);
    usort($lostReasons, static fn($a, $b) => $b['count'] <=> $a['count']);
    $forecastTotal = 0.0; $forecastUnweighted = 0.0;
    foreach ($forecastByStage as &$r) { $r['value'] = round($r['value'], 2); $r['weightedValue'] = round($r['weightedValue'], 2); $forecastTotal += $r['weightedValue']; $forecastUnweighted += $r['value']; }
    unset($r);

    // Commission attribution from active (non-reversed) conversion records
    $commissionByUser = [];
    $conversionCount = 0;
    try {
        $cWhere = ['institutionId = ?', "status = 'active'"];
        $cParams = [$instId];
        if (!empty($filters['branch']) && $filters['branch'] !== 'all') { $cWhere[] = 'branchId = ?'; $cParams[] = $filters['branch']; }
        if (!isRootUser($user) && !isTenantAdmin($user)) {
            $scoped = getScopedBranchIds($user, $db);
            if (is_array($scoped)) {
                if (empty($scoped)) $cWhere[] = '1=0';
                else { $cWhere[] = 'branchId IN (' . implode(',', array_fill(0, count($scoped), '?')) . ')'; foreach ($scoped as $b) $cParams[] = $b; }
            }
        }
        $cStmt = $db->prepare("SELECT closerId, originalOwnerId, conversionValue, commissionJson FROM crm_conversions WHERE " . implode(' AND ', $cWhere));
        $cStmt->execute($cParams);
        foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $conversionCount++;
            $comm = json_decode((string)($c['commissionJson'] ?? '{}'), true) ?: [];
            foreach (($comm['allocations'] ?? []) as $a) {
                $uid = (string)($a['userId'] ?? '');
                if ($uid === '') continue;
                if (!isset($commissionByUser[$uid])) $commissionByUser[$uid] = ['userId' => $uid, 'userName' => $userLabel($uid), 'conversions' => 0, 'commission' => 0.0, 'asCloser' => 0, 'asOriginalOwner' => 0, 'asContributor' => 0];
                $commissionByUser[$uid]['conversions']++;
                $commissionByUser[$uid]['commission'] = round($commissionByUser[$uid]['commission'] + (float)($a['amount'] ?? 0), 2);
                foreach (explode(',', (string)($a['basis'] ?? '')) as $basis) {
                    if ($basis === 'closer') $commissionByUser[$uid]['asCloser']++;
                    elseif ($basis === 'original_owner') $commissionByUser[$uid]['asOriginalOwner']++;
                    elseif ($basis === 'contributor') $commissionByUser[$uid]['asContributor']++;
                }
            }
        }
    } catch (Throwable $e) {}
    usort($commissionByUser, static fn($a, $b) => $b['commission'] <=> $a['commission']);

    // Team targets for the current period
    $teamTargets = [];
    try {
        $ttWhere = "institutionId = ? AND status = 'active' AND (COALESCE(targetLeads,0) > 0 OR COALESCE(targetWon,0) > 0 OR COALESCE(targetValue,0) > 0)";
        $ttParams = [$instId];
        if (!isRootUser($user) && !isTenantAdmin($user)) {
            $scoped = getScopedBranchIds($user, $db);
            if (is_array($scoped)) {
                if (empty($scoped)) $ttWhere .= ' AND 1=0';
                else { $ttWhere .= ' AND branchId IN (' . implode(',', array_fill(0, count($scoped), '?')) . ')'; foreach ($scoped as $b) $ttParams[] = $b; }
            }
        }
        if (!empty($filters['branch']) && $filters['branch'] !== 'all') { $ttWhere .= ' AND branchId = ?'; $ttParams[] = $filters['branch']; }
        $tt = $db->prepare("SELECT id, name, targetPeriod, targetLeads, targetWon, targetValue FROM crm_teams WHERE {$ttWhere}");
        $tt->execute($ttParams);
        foreach ($tt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $t) {
            $period = (string)($t['targetPeriod'] ?: 'monthly');
            $start = $period === 'yearly' ? date('Y-01-01') : ($period === 'quarterly' ? date('Y-') . str_pad((string)(intdiv((int)date('n') - 1, 3) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01' : date('Y-m-01'));
            $q = $db->prepare("SELECT COUNT(*) AS leads, SUM(CASE WHEN e.status IN ('won','converted') THEN 1 ELSE 0 END) AS won, SUM(CASE WHEN e.status IN ('won','converted') THEN COALESCE(e.estimatedValue,0) ELSE 0 END) AS wonValue FROM enquiries e LEFT JOIN crm_lead_ownership o ON o.enquiryId = e.id AND o.isActive = 1 AND o.institutionId = e.institutionId WHERE e.institutionId = ? AND COALESCE(o.teamId, e.teamId) = ? AND e.createdAt >= ?");
            $q->execute([$instId, $t['id'], $start]);
            $a = $q->fetch(PDO::FETCH_ASSOC) ?: [];
            $teamTargets[] = ['teamId' => $t['id'], 'teamName' => $t['name'], 'period' => $period, 'periodStart' => $start,
                'targetLeads' => (int)$t['targetLeads'], 'actualLeads' => (int)($a['leads'] ?? 0),
                'targetWon' => (int)$t['targetWon'], 'actualWon' => (int)($a['won'] ?? 0),
                'targetValue' => (float)$t['targetValue'], 'actualValue' => round((float)($a['wonValue'] ?? 0), 2)];
        }
    } catch (Throwable $e) {}

    return [
        'summary' => $summary,
        'byBranch' => array_values($byBranch),
        'lostReasons' => array_values($lostReasons),
        'forecast' => ['weightedValue' => round($forecastTotal, 2), 'openValue' => round($forecastUnweighted, 2), 'byStage' => array_values($forecastByStage)],
        'commissionBySalesperson' => array_values($commissionByUser),
        'conversionCount' => $conversionCount,
        'teamTargets' => $teamTargets,
        'bySalesperson' => array_values($bySales),
        'byTeam' => array_values($byTeam),
        'originalVsCurrent' => array_values($originalVsCurrent),
        'actualClosers' => array_values($closers),
        'followupsBySalesperson' => array_values($fuByUser),
        'handoverStats' => $handovers,
        'workload' => $workload,
        'sourcePerformance' => array_values($bySource),
        'transfers' => $transfers,
    ];
}

function oxyfitCrmFollowupList(PDO $db, array $user, array $filters = []): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $where = ['f.institutionId = ?'];
    $params = [$instId];
    if (!isRootUser($user)) {
        $scoped = getScopedBranchIds($user, $db);
        if (is_array($scoped)) {
            if (empty($scoped)) $where[] = '1=0';
            else { $in = implode(',', array_fill(0, count($scoped), '?')); $where[] = "f.branchId IN ($in)"; foreach ($scoped as $b) $params[] = $b; }
        }
    }
    $role = normalizeRoleKey($user['role'] ?? '');
    if (!empty($filters['mine']) || in_array($role, ['staff', 'front_desk'], true)) {
        $where[] = '(f.assignedTo = ? OR f.ownerUserId = ?)';
        $params[] = (string)$user['id'];
        $params[] = (string)$user['id'];
    }
    if (!empty($filters['status'])) { $where[] = 'f.status = ?'; $params[] = $filters['status']; }
    if (!empty($filters['from'])) { $where[] = 'f.dueAt >= ?'; $params[] = (string)$filters['from']; }
    if (!empty($filters['to'])) { $where[] = 'f.dueAt <= ?'; $params[] = (string)$filters['to']; }
    $stmt = $db->prepare("SELECT f.*, e.name AS leadName, e.enquiryId AS leadCode, e.status AS leadStatus FROM crm_followups f LEFT JOIN enquiries e ON e.id = f.enquiryId WHERE " . implode(' AND ', $where) . " ORDER BY f.dueAt ASC LIMIT 500");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $now = time();
    foreach ($rows as &$r) {
        $r['overdue'] = in_array(strtolower((string)$r['status']), ['pending', 'rescheduled'], true) && !empty($r['dueAt']) && strtotime((string)$r['dueAt']) < $now;
    }
    unset($r);
    return $rows;
}

// ---------------------------------------------------------------------------
// Conversions, contributors and commission attribution
// ---------------------------------------------------------------------------

const OXYFIT_CRM_CLOSED_STATUSES = ['converted', 'won'];
const OXYFIT_CRM_COMMISSION_MODES = ['closer', 'original_owner', 'split'];

/** Active commission policy: a team-specific policy overrides the tenant default. */
function oxyfitCrmCommissionPolicy(PDO $db, string $instId, ?string $teamId = null): ?array {
    if ($teamId) {
        $st = $db->prepare("SELECT * FROM crm_commission_policies WHERE institutionId = ? AND teamId = ? AND status = 'active' ORDER BY updatedAt DESC LIMIT 1");
        $st->execute([$instId, $teamId]);
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) return $row;
    }
    $st = $db->prepare("SELECT * FROM crm_commission_policies WHERE institutionId = ? AND (teamId IS NULL OR teamId = '') AND status = 'active' ORDER BY updatedAt DESC LIMIT 1");
    $st->execute([$instId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function oxyfitCrmCanConfigureCommission(array $user): bool {
    return isRootUser($user) || isTenantAdmin($user) || normalizeRoleKey($user['role'] ?? '') === 'global_manager' || hasPermission($user, 'crm_commissions', 'configure');
}

function oxyfitCrmSaveCommissionPolicy(PDO $db, string $instId, array $body, array $actor): array {
    if (!oxyfitCrmCanConfigureCommission($actor)) throw new RuntimeException('403 Forbidden. Configuring commission policy requires Administrator or Global Manager authority.');
    $mode = strtolower(trim((string)($body['mode'] ?? 'closer')));
    if (!in_array($mode, OXYFIT_CRM_COMMISSION_MODES, true)) throw new InvalidArgumentException('Commission mode must be closer, original_owner or split.');
    $rate = round((float)($body['ratePercent'] ?? 0), 2);
    if ($rate < 0 || $rate > 100) throw new InvalidArgumentException('Commission rate must be between 0 and 100 percent.');
    $owner = round((float)($body['ownerSharePercent'] ?? 0), 2);
    $closer = round((float)($body['closerSharePercent'] ?? ($mode === 'split' ? 0 : 100)), 2);
    $contrib = round((float)($body['contributorSharePercent'] ?? 0), 2);
    if ($mode === 'split') {
        foreach ([$owner, $closer, $contrib] as $p) if ($p < 0 || $p > 100) throw new InvalidArgumentException('Each share must be between 0 and 100 percent.');
        if (abs(($owner + $closer + $contrib) - 100) > 0.01) throw new InvalidArgumentException('Owner, closer and contributor shares must add up to 100 percent.');
    } else {
        $owner = $mode === 'original_owner' ? 100 : 0;
        $closer = $mode === 'closer' ? 100 : 0;
        $contrib = 0;
    }
    $teamId = trim((string)($body['teamId'] ?? ''));
    if ($teamId !== '') {
        $t = $db->prepare("SELECT id FROM crm_teams WHERE id = ? AND institutionId = ? LIMIT 1");
        $t->execute([$teamId, $instId]);
        if (!$t->fetchColumn()) throw new InvalidArgumentException('Sales team not found.');
    }
    $now = date('c');
    $db->prepare("UPDATE crm_commission_policies SET status = 'superseded', updatedAt = ? WHERE institutionId = ? AND COALESCE(teamId, '') = ? AND status = 'active'")->execute([$now, $instId, $teamId]);
    $id = generateUuid('crmcp');
    $db->prepare("INSERT INTO crm_commission_policies (id, institutionId, teamId, mode, ratePercent, ownerSharePercent, closerSharePercent, contributorSharePercent, status, updatedBy, updatedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)")
        ->execute([$id, $instId, $teamId !== '' ? $teamId : null, $mode, $rate, $owner, $closer, $contrib, (string)($actor['id'] ?? ''), $now, $now]);
    logAudit('crm', 'commission_policy_updated', 'crm_commission_policy', $id, "CRM commission policy set to {$mode} at {$rate}%.", ['teamId' => $teamId, 'owner' => $owner, 'closer' => $closer, 'contributors' => $contrib], $actor, $instId);
    return oxyfitCrmCommissionPolicy($db, $instId, $teamId !== '' ? $teamId : null) ?? [];
}

/** Everyone who owned, covered or worked the lead, with the roles they played. */
function oxyfitCrmContributors(PDO $db, string $instId, string $enquiryId): array {
    $roles = [];
    $add = static function ($id, string $role) use (&$roles) {
        $id = trim((string)$id);
        if ($id === '' || in_array(strtolower($id), ['system', 'automation'], true)) return;
        $roles[$id][$role] = true;
    };
    $own = $db->prepare("SELECT originalOwnerId, currentOwnerId, currentResponsibleId, temporaryAssigneeId, actualFollowerId FROM crm_lead_ownership WHERE institutionId = ? AND enquiryId = ?");
    $own->execute([$instId, $enquiryId]);
    foreach ($own->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $add($r['originalOwnerId'], 'original_owner');
        $add($r['currentOwnerId'], 'owner');
        $add($r['currentResponsibleId'], 'owner');
        $add($r['temporaryAssigneeId'], 'temporary_cover');
        $add($r['actualFollowerId'], 'follow_up');
    }
    $act = $db->prepare("SELECT DISTINCT performerId FROM enquiry_activities WHERE institutionId = ? AND enquiryId = ? AND performerId IS NOT NULL AND activityType IN ('call','meeting','email','whatsapp','sms','note','followup','task','reminder','internal_comment','stage_changed')");
    $act->execute([$instId, $enquiryId]);
    foreach ($act->fetchAll(PDO::FETCH_COLUMN) ?: [] as $pid) $add($pid, 'interaction');
    $fu = $db->prepare("SELECT DISTINCT completedBy FROM crm_followups WHERE institutionId = ? AND enquiryId = ? AND status = 'completed' AND completedBy IS NOT NULL");
    $fu->execute([$instId, $enquiryId]);
    foreach ($fu->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) $add($cid, 'follow_up');
    $out = [];
    foreach ($roles as $id => $set) {
        $u = oxyfitCrmUserSummary($db, (string)$id, $instId);
        if (!$u || !oxyfitIsCrmAssignableUser(array_merge($u, ['status' => 'active']))) continue;
        $out[] = ['userId' => (string)$id, 'name' => (string)$u['name'], 'roles' => array_keys($set)];
    }
    return $out;
}

function oxyfitCrmAssertValidCloser(PDO $db, string $instId, array $body): void {
    $explicit = trim((string)($body['closerId'] ?? ''));
    if ($explicit === '') return;
    $u = oxyfitCrmUserSummary($db, $explicit, $instId);
    if (!$u || !oxyfitIsCrmAssignableUser($u)) throw new InvalidArgumentException('Closing salesperson must be an active CRM user of this organisation.');
}

/** Closer: explicit valid closerId, else the actor when they hold or originally owned the lead, else the current responsible owner. */
function oxyfitCrmResolveCloser(PDO $db, string $instId, array $enq, ?array $ownership, array $user, array $body = []): array {
    $explicit = trim((string)($body['closerId'] ?? ''));
    if ($explicit !== '') {
        $u = oxyfitCrmUserSummary($db, $explicit, $instId);
        if (!$u || !oxyfitIsCrmAssignableUser($u)) throw new InvalidArgumentException('Closing salesperson must be an active CRM user of this organisation.');
        return ['id' => (string)$u['id'], 'name' => (string)$u['name']];
    }
    $actorId = (string)($user['id'] ?? '');
    $holders = array_filter([(string)($ownership['currentOwnerId'] ?? ''), (string)($ownership['temporaryAssigneeId'] ?? ''), (string)($ownership['currentResponsibleId'] ?? '')]);
    $attributable = array_merge($holders, array_filter([(string)($ownership['originalOwnerId'] ?? '')]));
    if ($actorId !== '' && in_array($actorId, $attributable, true) && oxyfitIsCrmAssignableUser($user)) {
        return ['id' => $actorId, 'name' => (string)($user['name'] ?? $user['username'] ?? '')];
    }
    foreach ($holders as $hid) {
        $u = oxyfitCrmUserSummary($db, $hid, $instId);
        if ($u) return ['id' => (string)$u['id'], 'name' => (string)$u['name']];
    }
    $fallback = (string)($enq['assignedTo'] ?? '') ?: $actorId;
    $u = oxyfitCrmUserSummary($db, $fallback, $instId);
    return ['id' => $fallback, 'name' => (string)($u['name'] ?? ($user['name'] ?? ''))];
}

function oxyfitCrmAllocateCommission(?array $policy, float $value, string $ownerId, string $closerId, array $contributors): array {
    if (!$policy || (float)$policy['ratePercent'] <= 0 || $value <= 0) {
        return ['status' => $policy ? 'zero' : 'no_policy', 'total' => 0.0, 'allocations' => []];
    }
    $total = round($value * (float)$policy['ratePercent'] / 100, 2);
    $shares = [];
    $credit = static function (string $id, float $pct, string $basis) use (&$shares) {
        if ($id === '' || $pct <= 0) return;
        if (!isset($shares[$id])) $shares[$id] = ['userId' => $id, 'sharePercent' => 0.0, 'basis' => []];
        $shares[$id]['sharePercent'] += $pct;
        $shares[$id]['basis'][] = $basis;
    };
    $mode = (string)$policy['mode'];
    if ($mode === 'original_owner') {
        $credit($ownerId !== '' ? $ownerId : $closerId, 100, 'original_owner');
    } elseif ($mode === 'split') {
        $others = array_values(array_filter(array_map(static fn($c) => $c['userId'], $contributors), static fn($id) => $id !== $ownerId && $id !== $closerId));
        $contribPct = (float)$policy['contributorSharePercent'];
        $closerPct = (float)$policy['closerSharePercent'] + (empty($others) ? $contribPct : 0);
        $credit($ownerId !== '' ? $ownerId : $closerId, (float)$policy['ownerSharePercent'], 'original_owner');
        $credit($closerId, $closerPct, 'closer');
        if (!empty($others)) foreach ($others as $oid) $credit($oid, $contribPct / count($others), 'contributor');
    } else {
        $credit($closerId, 100, 'closer');
    }
    $allocations = [];
    $assigned = 0.0;
    foreach ($shares as $s) {
        $amount = round($total * $s['sharePercent'] / 100, 2);
        $assigned += $amount;
        $allocations[] = ['userId' => $s['userId'], 'sharePercent' => round($s['sharePercent'], 2), 'amount' => $amount, 'basis' => implode(',', array_unique($s['basis']))];
    }
    $diff = round($total - $assigned, 2);
    if ($diff != 0.0 && !empty($allocations)) {
        foreach ($allocations as &$a) { if ($a['userId'] === $closerId) { $a['amount'] = round($a['amount'] + $diff, 2); $diff = 0.0; break; } }
        unset($a);
        if ($diff != 0.0) $allocations[0]['amount'] = round($allocations[0]['amount'] + $diff, 2);
    }
    return ['status' => 'calculated', 'total' => $total, 'allocations' => $allocations];
}

/** Records the won event once (idempotent while active). Never overwrites the original owner. */
function oxyfitCrmRecordConversion(PDO $db, string $enquiryId, array $user, array $body = []): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $enq = oxyfitCrmFindEnquiry($db, $enquiryId, $instId);
    if (!$enq) throw new InvalidArgumentException('Lead/enquiry not found.');
    $existing = $db->prepare("SELECT * FROM crm_conversions WHERE institutionId = ? AND enquiryId = ? AND status = 'active' LIMIT 1");
    $existing->execute([$instId, $enq['id']]);
    if ($row = $existing->fetch(PDO::FETCH_ASSOC)) return $row;

    $ownership = oxyfitCrmEnsureOwnership($db, $enq, $user);
    $closer = !empty($enq['actualCloserId']) && trim((string)($body['closerId'] ?? '')) === ''
        ? ['id' => (string)$enq['actualCloserId'], 'name' => (string)(oxyfitCrmUserSummary($db, (string)$enq['actualCloserId'], $instId)['name'] ?? '')]
        : oxyfitCrmResolveCloser($db, $instId, $enq, $ownership, $user, $body);
    $ownerId = (string)($ownership['originalOwnerId'] ?? ($enq['ownerUserId'] ?? ''));
    $ownerName = (string)($ownership['originalOwnerName'] ?? '');
    $contributors = oxyfitCrmContributors($db, $instId, (string)$enq['id']);
    if ($closer['id'] !== '' && !in_array($closer['id'], array_column($contributors, 'userId'), true)) {
        $contributors[] = ['userId' => $closer['id'], 'name' => $closer['name'], 'roles' => ['closer']];
    } else {
        foreach ($contributors as &$c) if ($c['userId'] === $closer['id'] && !in_array('closer', $c['roles'], true)) $c['roles'][] = 'closer';
        unset($c);
    }
    $value = round(max(0, (float)($body['conversionValue'] ?? ($enq['estimatedValue'] ?? 0))), 2);
    $teamId = (string)($ownership['teamId'] ?? ($enq['teamId'] ?? ''));
    $policy = oxyfitCrmCommissionPolicy($db, $instId, $teamId !== '' ? $teamId : null);
    $commission = oxyfitCrmAllocateCommission($policy, $value, $ownerId, $closer['id'], $contributors);
    $now = date('c');
    $id = generateUuid('crmconv');
    $db->prepare("INSERT INTO crm_conversions (id, institutionId, branchId, enquiryId, teamId, originalOwnerId, originalOwnerName, closerId, closerName, contributorsJson, conversionValue, commissionPolicyJson, commissionJson, commissionTotal, status, convertedBy, convertedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)")
        ->execute([$id, $instId, $enq['branchId'] ?? 'HQ', $enq['id'], $teamId !== '' ? $teamId : null, $ownerId ?: null, $ownerName ?: null, $closer['id'] ?: null, $closer['name'] ?: null, json_encode($contributors), $value, $policy ? json_encode(array_intersect_key($policy, array_flip(['id', 'mode', 'ratePercent', 'ownerSharePercent', 'closerSharePercent', 'contributorSharePercent', 'teamId']))) : null, json_encode($commission), $commission['total'], (string)($user['id'] ?? ''), $now, $now]);
    if ($closer['id'] !== '') {
        $db->prepare("UPDATE enquiries SET actualCloserId = COALESCE(actualCloserId, ?), convertedAt = COALESCE(convertedAt, ?) WHERE id = ? AND institutionId = ?")->execute([$closer['id'], $now, $enq['id'], $instId]);
        $db->prepare("UPDATE crm_lead_ownership SET actualCloserId = COALESCE(actualCloserId, ?), updatedAt = ? WHERE institutionId = ? AND enquiryId = ? AND isActive = 1")->execute([$closer['id'], $now, $instId, $enq['id']]);
    }
    $actorName = (string)($user['name'] ?? ($user['username'] ?? ''));
    $db->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, subject, note, actorId, actorName, performerId, performerName, ownershipSnapshotJson, createdAt) VALUES (?, ?, ?, ?, 'conversion', ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([generateUuid('ena'), $enq['id'], $instId, $enq['branchId'] ?? 'HQ', 'Lead won', 'Closed by ' . ($closer['name'] ?: 'unknown') . '; original owner ' . ($ownerName ?: 'unassigned') . '; ' . count($contributors) . ' contributor(s).', (string)($user['id'] ?? ''), $actorName, $closer['id'] ?: (string)($user['id'] ?? ''), $closer['name'] ?: $actorName, json_encode(['originalOwnerId' => $ownerId, 'closerId' => $closer['id'], 'conversionId' => $id]), $now]);
    logAudit('crm', 'lead_converted', 'enquiry', (string)$enq['id'], "Lead {$enq['enquiryId']} won; closer {$closer['name']}, original owner {$ownerName}.", ['conversionId' => $id, 'closerId' => $closer['id'], 'originalOwnerId' => $ownerId, 'contributors' => array_column($contributors, 'userId'), 'commissionTotal' => $commission['total']], $user, $instId, $enq['branchId'] ?? null);
    $st = $db->prepare("SELECT * FROM crm_conversions WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}

/** Reopening a won lead reverses (never deletes) its active conversion record. */
function oxyfitCrmReverseConversion(PDO $db, string $enquiryId, array $user, string $reason = 'Lead reopened'): int {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $now = date('c');
    $st = $db->prepare("UPDATE crm_conversions SET status = 'reversed', reversedAt = ?, reversedBy = ? WHERE institutionId = ? AND enquiryId = ? AND status = 'active'");
    $st->execute([$now, (string)($user['id'] ?? ''), $instId, $enquiryId]);
    $n = $st->rowCount();
    if ($n > 0) logAudit('crm', 'conversion_reversed', 'enquiry', $enquiryId, "Conversion reversed: {$reason}.", [], $user, $instId);
    return $n;
}

/** Shared by lead patch and pipeline moves: records/reverses conversions and fires won/lost automations. */
function oxyfitCrmApplyOutcomeTransition(PDO $db, string $enquiryId, string $oldStatus, string $newStatus, array $user, array $body = []): ?array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $wasWon = in_array($oldStatus, OXYFIT_CRM_CLOSED_STATUSES, true);
    $isWon = in_array($newStatus, OXYFIT_CRM_CLOSED_STATUSES, true);
    $conversion = null;
    if ($isWon && !$wasWon) {
        $conversion = oxyfitCrmRecordConversion($db, $enquiryId, $user, $body);
        try { oxyfitCrmRunAutomations($db, 'lead_won', $enquiryId, ['conversionId' => $conversion['id'] ?? null, 'closerId' => $conversion['closerId'] ?? null], $user, $instId); } catch (Throwable $e) {}
    } elseif ($wasWon && !$isWon) {
        if (oxyfitCrmReverseConversion($db, $enquiryId, $user, "Status changed from {$oldStatus} to {$newStatus}") > 0) {
            $db->prepare("UPDATE enquiries SET actualCloserId = NULL WHERE id = ? AND institutionId = ?")->execute([$enquiryId, $instId]);
            $db->prepare("UPDATE crm_lead_ownership SET actualCloserId = NULL WHERE institutionId = ? AND enquiryId = ? AND isActive = 1")->execute([$instId, $enquiryId]);
        }
    }
    if ($newStatus === 'lost' && $oldStatus !== 'lost') {
        try { oxyfitCrmRunAutomations($db, 'lead_lost', $enquiryId, ['lostReason' => (string)($body['lostReason'] ?? '')], $user, $instId); } catch (Throwable $e) {}
    }
    return $conversion;
}

const OXYFIT_CRM_AUTOMATION_TRIGGERS = [
    'lead_created', 'lead_updated', 'handover_completed', 'followup_created', 'activity_logged',
    'stage_changed', 'lead_won', 'lead_lost', 'first_response', 'owner_leave',
    'no_contact', 'followup_overdue', 'lead_inactive', 'membership_purchased', 'membership_renewed',
];

/**
 * Time-based and membership triggers. Bounded per run; each event carries a runKey so a
 * rule fires once per event (per overdue follow-up, per inactivity window, per payment).
 */
function oxyfitCrmRunScheduledTriggers(PDO $db, ?string $institutionId = null, int $limit = 300): array {
    $limit = max(1, min(1000, $limit));
    $stats = ['followup_overdue' => 0, 'no_contact' => 0, 'lead_inactive' => 0, 'membership_purchased' => 0, 'membership_renewed' => 0, 'rulesExecuted' => 0];
    $instSql = $institutionId !== null ? ' AND institutionId = ?' : '';
    $rulesSt = $db->prepare("SELECT institutionId, triggerEvent, conditionsJson FROM crm_automation_rules WHERE isActive = 1 AND triggerEvent IN ('followup_overdue','no_contact','lead_inactive','membership_purchased','membership_renewed'){$instSql}");
    $rulesSt->execute($institutionId !== null ? [$institutionId] : []);
    $byInst = [];
    foreach ($rulesSt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        $cond = json_decode((string)($r['conditionsJson'] ?? '{}'), true) ?: [];
        $hours = max(1, (int)($cond['afterHours'] ?? 24));
        $byInst[(string)$r['institutionId']][(string)$r['triggerEvent']] = min($byInst[(string)$r['institutionId']][(string)$r['triggerEvent']] ?? PHP_INT_MAX, $hours);
    }
    $system = static fn(string $inst) => ['id' => 'system', 'username' => 'automation', 'name' => 'Automation', 'role' => 'root', 'institutionId' => $inst];
    $open = "status NOT IN ('converted','won','lost','unqualified','archived') AND archivedAt IS NULL";
    $fire = static function (string $trigger, string $inst, string $enqId, array $ctx) use ($db, $system, &$stats) {
        $res = oxyfitCrmRunAutomations($db, $trigger, $enqId, $ctx, $system($inst), $inst);
        $stats[$trigger]++;
        $stats['rulesExecuted'] += count($res);
    };
    foreach ($byInst as $inst => $triggers) {
        $inst = (string)$inst;
        if (isset($triggers['followup_overdue'])) {
            $st = $db->prepare("SELECT f.id, f.enquiryId, f.dueAt FROM crm_followups f JOIN enquiries e ON e.id = f.enquiryId WHERE f.institutionId = ? AND f.status = 'pending' AND f.dueAt IS NOT NULL AND f.dueAt < ? AND e.status NOT IN ('converted','won','lost','unqualified','archived') ORDER BY f.dueAt ASC LIMIT {$limit}");
            $st->execute([$inst, date('c')]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $f) $fire('followup_overdue', $inst, (string)$f['enquiryId'], ['followupId' => $f['id'], 'dueAt' => $f['dueAt'], 'runKey' => 'fu:' . $f['id']]);
        }
        if (isset($triggers['no_contact'])) {
            $cut = date('c', time() - $triggers['no_contact'] * 3600);
            $st = $db->prepare("SELECT id, createdAt FROM enquiries WHERE institutionId = ? AND {$open} AND lastContactedAt IS NULL AND createdAt < ? ORDER BY createdAt ASC LIMIT {$limit}");
            $st->execute([$inst, $cut]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $e) $fire('no_contact', $inst, (string)$e['id'], ['runKey' => 'nc']);
        }
        if (isset($triggers['lead_inactive'])) {
            $cut = date('c', time() - $triggers['lead_inactive'] * 3600);
            $st = $db->prepare("SELECT id, COALESCE(lastActivityAt, updatedAt, createdAt) AS lastAt FROM enquiries WHERE institutionId = ? AND {$open} AND COALESCE(lastActivityAt, updatedAt, createdAt) < ? ORDER BY lastAt ASC LIMIT {$limit}");
            $st->execute([$inst, $cut]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $e) $fire('lead_inactive', $inst, (string)$e['id'], ['lastActivityAt' => $e['lastAt'], 'runKey' => 'ia:' . $e['lastAt']]);
        }
        if (isset($triggers['membership_purchased']) || isset($triggers['membership_renewed'])) {
            $since = date('c', time() - 7 * 86400);
            $st = $db->prepare("SELECT f.id, f.feeType, f.finalPaid, e.id AS enquiryId FROM financials f JOIN students s ON s.studentId = f.studentId AND s.institutionId = f.institutionId JOIN enquiries e ON e.convertedAdmissionId = s.admissionRef AND e.institutionId = s.institutionId WHERE f.institutionId = ? AND f.createdAt >= ? AND COALESCE(f.status, 'paid') NOT IN ('void','cancelled','refunded','failed') ORDER BY f.createdAt ASC LIMIT {$limit}");
            $st->execute([$inst, $since]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $trigger = strtolower((string)$row['feeType']) === 'admission' ? 'membership_purchased' : 'membership_renewed';
                if (isset($triggers[$trigger])) $fire($trigger, $inst, (string)$row['enquiryId'], ['financialId' => $row['id'], 'amount' => (float)$row['finalPaid'], 'runKey' => 'fin:' . $row['id']]);
            }
        }
    }
    return $stats;
}

const OXYFIT_CRM_DISTRIBUTION_RULES = ['manual', 'round_robin', 'least_loaded'];

function oxyfitCrmTeamSettings(PDO $db, string $instId, array $body, array $existing = []): array {
    $out = [];
    if (array_key_exists('distributionRule', $body)) {
        $rule = strtolower(trim((string)$body['distributionRule']));
        if (!in_array($rule, OXYFIT_CRM_DISTRIBUTION_RULES, true)) throw new InvalidArgumentException('Distribution rule must be manual, round_robin or least_loaded.');
        $out['distributionRule'] = $rule;
    }
    if (array_key_exists('targetPeriod', $body)) {
        $p = strtolower(trim((string)$body['targetPeriod']));
        if (!in_array($p, ['monthly', 'quarterly', 'yearly'], true)) throw new InvalidArgumentException('Target period must be monthly, quarterly or yearly.');
        $out['targetPeriod'] = $p;
    }
    foreach (['targetLeads', 'targetWon'] as $k) {
        if (array_key_exists($k, $body)) {
            $n = (int)$body[$k];
            if ($n < 0 || $n > 1000000) throw new InvalidArgumentException('Targets must be zero or a positive number.');
            $out[$k] = $n;
        }
    }
    if (array_key_exists('targetValue', $body)) {
        $v = round((float)$body['targetValue'], 2);
        if ($v < 0) throw new InvalidArgumentException('Revenue target cannot be negative.');
        $out['targetValue'] = $v;
    }
    if (array_key_exists('pipelineKey', $body)) {
        $key = trim((string)$body['pipelineKey']);
        if ($key !== '' && $key !== 'default') {
            $st = $db->prepare("SELECT COUNT(*) FROM crm_pipelines WHERE institutionId = ? AND pipelineKey = ?");
            $st->execute([$instId, $key]);
            if (!(int)$st->fetchColumn()) throw new InvalidArgumentException('Pipeline not found.');
        }
        $out['pipelineKey'] = $key !== '' ? $key : null;
    }
    return $out;
}

/** Next owner for a team handover according to the team's distribution rule. */
function oxyfitCrmPickTeamAssignee(PDO $db, string $instId, string $teamId, string $excludeUserId = ''): string {
    $t = $db->prepare("SELECT * FROM crm_teams WHERE id = ? AND institutionId = ? LIMIT 1");
    $t->execute([$teamId, $instId]);
    $team = $t->fetch(PDO::FETCH_ASSOC);
    if (!$team) return '';
    $m = $db->prepare("SELECT m.userId FROM crm_team_members m JOIN users u ON u.id = m.userId AND u.institutionId = m.institutionId WHERE m.teamId = ? AND m.institutionId = ? AND m.status = 'active' AND LOWER(COALESCE(u.status, 'active')) = 'active' ORDER BY m.createdAt ASC, m.userId ASC");
    $m->execute([$teamId, $instId]);
    $members = [];
    foreach ($m->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uid) {
        $u = oxyfitCrmUserSummary($db, (string)$uid, $instId);
        if ($u && oxyfitIsCrmAssignableUser($u) && (string)$uid !== $excludeUserId) $members[] = (string)$uid;
    }
    if (empty($members)) return '';
    $rule = (string)($team['distributionRule'] ?? 'manual');
    if ($rule === 'least_loaded') {
        $in = implode(',', array_fill(0, count($members), '?'));
        $w = $db->prepare("SELECT o.currentOwnerId, COUNT(*) AS n FROM crm_lead_ownership o JOIN enquiries e ON e.id = o.enquiryId WHERE o.institutionId = ? AND o.isActive = 1 AND o.currentOwnerId IN ($in) AND e.status NOT IN ('converted','won','lost','unqualified','archived') GROUP BY o.currentOwnerId");
        $w->execute(array_merge([$instId], $members));
        $load = array_fill_keys($members, 0);
        foreach ($w->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $load[(string)$r['currentOwnerId']] = (int)$r['n'];
        $pick = $members[0];
        foreach ($members as $uid) if ($load[$uid] < $load[$pick]) $pick = $uid;
    } elseif ($rule === 'round_robin') {
        $last = (string)($team['lastAssignedUserId'] ?? '');
        $idx = array_search($last, $members, true);
        $pick = $members[$idx === false ? 0 : ($idx + 1) % count($members)];
    } else {
        $pick = $members[0];
    }
    $db->prepare("UPDATE crm_teams SET lastAssignedUserId = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([$pick, date('c'), $teamId, $instId]);
    return $pick;
}
