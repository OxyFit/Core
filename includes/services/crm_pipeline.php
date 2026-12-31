<?php
/**
 * OxyFit CRM pipeline service: ROOT-configurable lead codes, configurable pipelines and
 * stages, Kanban stage moves, and assignability rules for CRM owners.
 *
 * Lead codes come from a monotonic sequence table (`crm_lead_code_sequences`), so an issued
 * code is never reissued even if leads are deleted or the format changes.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

const OXYFIT_LEAD_CODE_CONFIG_KEY = 'crm_lead_code_format';

function oxyfitLeadCodeDefaults(): array {
    return [
        'prefix' => 'OXY-LEAD',
        'format' => '{PREFIX}-{YYYY}-{SEQ}',
        'padding' => 6,
        'scope' => 'global',
        'resetPolicy' => 'yearly',
    ];
}

function oxyfitLeadCodeNormalize(array $in, ?array $base = null): array {
    $cfg = $base ?? oxyfitLeadCodeDefaults();
    $errors = [];
    if (array_key_exists('prefix', $in)) {
        $p = strtoupper(trim((string)$in['prefix']));
        if ($p === '' || !preg_match('/^[A-Z0-9][A-Z0-9-]{0,23}$/', $p)) {
            $errors[] = 'Prefix must be 1-24 characters using letters, digits and hyphens.';
        } else {
            $cfg['prefix'] = $p;
        }
    }
    if (array_key_exists('format', $in)) {
        $f = trim((string)$in['format']);
        if (strpos($f, '{SEQ}') === false) {
            $errors[] = 'Format must include the {SEQ} token.';
        } elseif (!preg_match('/^(\{(PREFIX|YYYY|YY|MM|SEQ|BRANCH)\}|[A-Za-z0-9\-_\/])+$/', $f) || strlen($f) > 80) {
            $errors[] = 'Format may contain only {PREFIX}, {YYYY}, {YY}, {MM}, {BRANCH}, {SEQ} and the characters A-Z, 0-9, -, _, /.';
        } else {
            $cfg['format'] = $f;
        }
    }
    if (array_key_exists('padding', $in)) {
        $cfg['padding'] = max(3, min(10, (int)$in['padding']));
    }
    if (array_key_exists('scope', $in)) {
        $cfg['scope'] = in_array($in['scope'], ['global', 'tenant'], true) ? $in['scope'] : 'global';
    }
    if (array_key_exists('resetPolicy', $in)) {
        $cfg['resetPolicy'] = in_array($in['resetPolicy'], ['never', 'yearly'], true) ? $in['resetPolicy'] : 'never';
    }
    // A yearly reset without a year token would re-issue earlier codes.
    if ($cfg['resetPolicy'] === 'yearly' && strpos($cfg['format'], '{YYYY}') === false && strpos($cfg['format'], '{YY}') === false) {
        if (array_key_exists('resetPolicy', $in) && $in['resetPolicy'] === 'yearly') {
            $errors[] = 'Yearly sequence reset requires {YYYY} or {YY} in the format.';
        }
        $cfg['resetPolicy'] = 'never';
    }
    $cfg['errors'] = $errors;
    return $cfg;
}

function oxyfitLeadCodeConfig(PDO $db): array {
    $cfg = oxyfitLeadCodeDefaults();
    try {
        $st = $db->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
        $st->execute([OXYFIT_LEAD_CODE_CONFIG_KEY]);
        $raw = $st->fetchColumn();
        $decoded = $raw ? json_decode((string)$raw, true) : null;
        if (is_array($decoded)) {
            $cfg = oxyfitLeadCodeNormalize($decoded, $cfg);
            unset($cfg['errors']);
        }
    } catch (Throwable $e) {}
    return $cfg;
}

function oxyfitLeadCodeSaveConfig(PDO $db, array $input, array $actor): array {
    $before = oxyfitLeadCodeConfig($db);
    $cfg = oxyfitLeadCodeNormalize($input, $before);
    if (!empty($cfg['errors'])) throw new InvalidArgumentException(implode(' ', $cfg['errors']));
    unset($cfg['errors']);
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sql = $driver === 'mysql'
        ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
    $db->prepare($sql)->execute([OXYFIT_LEAD_CODE_CONFIG_KEY, json_encode($cfg)]);
    logAudit('platform', 'lead_code_format_updated', 'config', OXYFIT_LEAD_CODE_CONFIG_KEY, 'CRM lead code format updated.', ['before' => $before, 'after' => $cfg], $actor, 'global');
    return $cfg;
}

function oxyfitLeadCodeBranchSegment(PDO $db, string $instId, string $branchId): string {
    try {
        $st = $db->prepare("SELECT code FROM branches WHERE (id = ? OR code = ?) AND institutionId = ? LIMIT 1");
        $st->execute([$branchId, $branchId, $instId]);
        $code = (string)($st->fetchColumn() ?: $branchId);
    } catch (Throwable $e) {
        $code = $branchId;
    }
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    return $code !== '' ? substr($code, 0, 10) : 'HQ';
}

function oxyfitLeadCodeRender(array $cfg, int $seq, string $branchSeg = 'HQ', ?int $ts = null): string {
    $ts = $ts ?? time();
    return strtr($cfg['format'], [
        '{PREFIX}' => $cfg['prefix'],
        '{YYYY}' => gmdate('Y', $ts),
        '{YY}' => gmdate('y', $ts),
        '{MM}' => gmdate('m', $ts),
        '{BRANCH}' => $branchSeg,
        '{SEQ}' => str_pad((string)$seq, (int)$cfg['padding'], '0', STR_PAD_LEFT),
    ]);
}

function oxyfitLeadCodeSequenceKey(array $cfg, string $instId, ?int $ts = null): string {
    $scope = $cfg['scope'] === 'tenant' ? 'tenant:' . $instId : 'global';
    $period = $cfg['resetPolicy'] === 'yearly' ? gmdate('Y', $ts ?? time()) : 'all';
    return $scope . ':' . $period;
}

/**
 * Reserve the next number for a sequence key. The UPDATE takes a row lock (MySQL) or the
 * database write lock (SQLite) before the read, so concurrent callers never get the same number.
 */
function oxyfitLeadCodeReserve(PDO $db, string $seqKey): int {
    return dbRunInTransactionOn($db, static function (PDO $tx) use ($seqKey): int {
        $now = gmdate('c');
        $upd = $tx->prepare("UPDATE crm_lead_code_sequences SET nextNumber = nextNumber + 1, updatedAt = ? WHERE id = ?");
        $upd->execute([$now, $seqKey]);
        if ($upd->rowCount() === 0) {
            try {
                $tx->prepare("INSERT INTO crm_lead_code_sequences (id, nextNumber, updatedAt) VALUES (?, 2, ?)")->execute([$seqKey, $now]);
                return 1;
            } catch (Throwable $e) {
                // Another request created the row first; fall through to increment it.
                $upd->execute([$now, $seqKey]);
            }
        }
        $sel = $tx->prepare("SELECT nextNumber FROM crm_lead_code_sequences WHERE id = ?");
        $sel->execute([$seqKey]);
        return max(1, (int)$sel->fetchColumn() - 1);
    });
}

function oxyfitGenerateLeadCode(PDO $db, string $instId, string $branchId = 'HQ'): string {
    $cfg = oxyfitLeadCodeConfig($db);
    $branchSeg = strpos($cfg['format'], '{BRANCH}') !== false ? oxyfitLeadCodeBranchSegment($db, $instId, $branchId) : 'HQ';
    $seqKey = oxyfitLeadCodeSequenceKey($cfg, $instId);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $code = oxyfitLeadCodeRender($cfg, oxyfitLeadCodeReserve($db, $seqKey), $branchSeg);
        $chk = $db->prepare("SELECT COUNT(*) FROM enquiries WHERE leadCode = ? OR enquiryId = ?");
        $chk->execute([$code, $code]);
        if ((int)$chk->fetchColumn() === 0) return $code;
    }
    throw new RuntimeException('Unable to allocate a unique lead code.');
}

/* ---------------------------------------------------------------------------
 * Assignability: ROOT/platform operators and members can never own CRM work.
 * ------------------------------------------------------------------------- */

function oxyfitIsCrmAssignableUser(?array $u): bool {
    if (!$u) return false;
    $role = strtolower((string)($u['role'] ?? ''));
    if (in_array($role, ['root', 'super_admin', 'platform_admin', 'member', 'student', 'candidate'], true)) return false;
    if (strtolower((string)($u['username'] ?? '')) === 'root') return false;
    if (isset($u['status']) && in_array(strtolower((string)$u['status']), ['inactive', 'disabled', 'suspended', 'deleted', 'archived'], true)) return false;
    return function_exists('oxyfitCanUseCrmRole') ? oxyfitCanUseCrmRole($u) : true;
}

function oxyfitCrmAssignableUsers(PDO $db, string $instId, array $branchIds = []): array {
    $st = $db->prepare("SELECT id, username, name, role, branchId, status FROM users WHERE institutionId = ? AND LOWER(role) NOT IN ('root','super_admin','platform_admin','member','student','candidate') AND LOWER(username) <> 'root' ORDER BY name ASC");
    $st->execute([$instId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
        if (!oxyfitIsCrmAssignableUser($u)) continue;
        if ($branchIds && !in_array((string)$u['branchId'], $branchIds, true) && !in_array(strtolower((string)$u['role']), ['admin', 'global_manager'], true)) continue;
        $out[] = ['id' => $u['id'], 'name' => $u['name'] ?: $u['username'], 'role' => $u['role'], 'branchId' => $u['branchId']];
    }
    return $out;
}

/* ---------------------------------------------------------------------------
 * Pipelines and stages
 * ------------------------------------------------------------------------- */

function oxyfitCrmDefaultStages(): array {
    return [
        ['stageKey' => 'new', 'label' => 'New', 'color' => '#64748B', 'stageType' => 'open', 'probability' => 10],
        ['stageKey' => 'contacted', 'label' => 'Contacted', 'color' => '#0EA5E9', 'stageType' => 'open', 'probability' => 20],
        ['stageKey' => 'qualified', 'label' => 'Qualified', 'color' => '#6366F1', 'stageType' => 'open', 'probability' => 40],
        ['stageKey' => 'trial', 'label' => 'Trial / Visit', 'color' => '#8B5CF6', 'stageType' => 'open', 'probability' => 55],
        ['stageKey' => 'proposal', 'label' => 'Proposal', 'color' => '#F59E0B', 'stageType' => 'open', 'probability' => 70],
        ['stageKey' => 'negotiation', 'label' => 'Negotiation', 'color' => '#F97316', 'stageType' => 'open', 'probability' => 85],
        ['stageKey' => 'won', 'label' => 'Won', 'color' => '#16A34A', 'stageType' => 'won', 'probability' => 100],
        ['stageKey' => 'lost', 'label' => 'Lost', 'color' => '#DA092D', 'stageType' => 'lost', 'probability' => 0],
    ];
}

function oxyfitCrmEnsurePipeline(PDO $db, string $instId, string $pipelineKey = 'default'): array {
    $st = $db->prepare("SELECT * FROM crm_pipelines WHERE institutionId = ? AND pipelineKey = ? LIMIT 1");
    $st->execute([$instId, $pipelineKey]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if ($p) return $p;
    if ($pipelineKey !== 'default') throw new InvalidArgumentException('Pipeline not found.');
    $now = gmdate('c');
    $id = generateUuid('pipe');
    try {
        $db->prepare("INSERT INTO crm_pipelines (id, institutionId, pipelineKey, name, isDefault, status, createdAt, updatedAt) VALUES (?, ?, 'default', 'Membership Sales', 1, 'active', ?, ?)")
            ->execute([$id, $instId, $now, $now]);
        $ins = $db->prepare("INSERT INTO crm_pipeline_stages (id, institutionId, pipelineKey, stageKey, label, color, stageType, probability, sortOrder, isActive, createdAt, updatedAt) VALUES (?, ?, 'default', ?, ?, ?, ?, ?, ?, 1, ?, ?)");
        foreach (oxyfitCrmDefaultStages() as $i => $s) {
            $ins->execute([generateUuid('stg'), $instId, $s['stageKey'], $s['label'], $s['color'], $s['stageType'], $s['probability'], ($i + 1) * 10, $now, $now]);
        }
    } catch (Throwable $e) {
        // Concurrent first access; the other request seeded the pipeline.
    }
    $st->execute([$instId, $pipelineKey]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}

function oxyfitCrmPipelines(PDO $db, string $instId): array {
    oxyfitCrmEnsurePipeline($db, $instId, 'default');
    $st = $db->prepare("SELECT * FROM crm_pipelines WHERE institutionId = ? AND status <> 'archived' ORDER BY isDefault DESC, name ASC");
    $st->execute([$instId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function oxyfitCrmStages(PDO $db, string $instId, string $pipelineKey = 'default', bool $includeInactive = false): array {
    oxyfitCrmEnsurePipeline($db, $instId, $pipelineKey);
    $sql = "SELECT * FROM crm_pipeline_stages WHERE institutionId = ? AND pipelineKey = ?" . ($includeInactive ? '' : ' AND isActive = 1') . " ORDER BY sortOrder ASC, createdAt ASC";
    $st = $db->prepare($sql);
    $st->execute([$instId, $pipelineKey]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function oxyfitCrmFindStage(PDO $db, string $instId, string $pipelineKey, string $stageKey): ?array {
    foreach (oxyfitCrmStages($db, $instId, $pipelineKey) as $s) {
        if ($s['stageKey'] === $stageKey) return $s;
    }
    return null;
}

/** Map a lead's stored stage/status onto a stage of the given pipeline. */
function oxyfitCrmLeadStageKey(array $lead, array $stages): string {
    $keys = array_column($stages, 'stageKey');
    $stage = strtolower(trim((string)($lead['stage'] ?? '')));
    if ($stage !== '' && in_array($stage, $keys, true)) return $stage;
    $status = strtolower(trim((string)($lead['status'] ?? 'new')));
    $aliases = ['converted' => 'won', 'follow_up' => 'contacted', 'in_progress' => 'contacted', 'interested' => 'qualified', 'unqualified' => 'lost'];
    foreach ([$status, $aliases[$status] ?? ''] as $candidate) {
        if ($candidate !== '' && in_array($candidate, $keys, true)) return $candidate;
    }
    foreach ($stages as $s) {
        if ($status === 'converted' && $s['stageType'] === 'won') return $s['stageKey'];
        if ($status === 'lost' && $s['stageType'] === 'lost') return $s['stageKey'];
    }
    return $keys[0] ?? 'new';
}

function oxyfitCrmSaveStage(PDO $db, string $instId, array $body, array $actor): array {
    $pipelineKey = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($body['pipelineKey'] ?? 'default'))) ?: 'default';
    oxyfitCrmEnsurePipeline($db, $instId, $pipelineKey);
    $label = trim(strip_tags((string)($body['label'] ?? '')));
    if ($label === '' || mb_strlen($label) > 60) throw new InvalidArgumentException('Stage label is required (max 60 characters).');
    $type = in_array($body['stageType'] ?? 'open', ['open', 'won', 'lost'], true) ? ($body['stageType'] ?? 'open') : 'open';
    $color = preg_match('/^#[0-9A-Fa-f]{6}$/', (string)($body['color'] ?? '')) ? strtoupper($body['color']) : '#64748B';
    $prob = max(0, min(100, (int)($body['probability'] ?? ($type === 'won' ? 100 : 0))));
    $now = gmdate('c');
    if (!empty($body['id'])) {
        $st = $db->prepare("SELECT * FROM crm_pipeline_stages WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([(string)$body['id'], $instId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new InvalidArgumentException('Stage not found.');
        $sort = array_key_exists('sortOrder', $body) ? (int)$body['sortOrder'] : (int)$row['sortOrder'];
        $db->prepare("UPDATE crm_pipeline_stages SET label = ?, color = ?, stageType = ?, probability = ?, sortOrder = ?, updatedAt = ? WHERE id = ?")
            ->execute([$label, $color, $type, $prob, $sort, $now, $row['id']]);
        logAudit('crm', 'stage_updated', 'crm_stage', (string)$row['id'], "Pipeline stage '{$label}' updated.", ['before' => $row], $actor, $instId);
        return array_merge($row, ['label' => $label, 'color' => $color, 'stageType' => $type, 'probability' => $prob, 'sortOrder' => $sort]);
    }
    $key = preg_replace('/[^a-z0-9_]/', '_', strtolower((string)($body['stageKey'] ?? $label)));
    $key = trim(preg_replace('/_+/', '_', $key), '_');
    if ($key === '') throw new InvalidArgumentException('Stage key is invalid.');
    $existing = oxyfitCrmStages($db, $instId, $pipelineKey, true);
    foreach ($existing as $s) {
        if ($s['stageKey'] === $key) throw new InvalidArgumentException('A stage with this key already exists in the pipeline.');
    }
    $maxSort = 0;
    foreach ($existing as $s) $maxSort = max($maxSort, (int)$s['sortOrder']);
    $id = generateUuid('stg');
    $db->prepare("INSERT INTO crm_pipeline_stages (id, institutionId, pipelineKey, stageKey, label, color, stageType, probability, sortOrder, isActive, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)")
        ->execute([$id, $instId, $pipelineKey, $key, $label, $color, $type, $prob, (int)($body['sortOrder'] ?? $maxSort + 10), $now, $now]);
    logAudit('crm', 'stage_created', 'crm_stage', $id, "Pipeline stage '{$label}' created.", ['stageKey' => $key, 'pipelineKey' => $pipelineKey], $actor, $instId);
    return ['id' => $id, 'stageKey' => $key, 'label' => $label, 'color' => $color, 'stageType' => $type, 'probability' => $prob];
}

function oxyfitCrmReorderStages(PDO $db, string $instId, string $pipelineKey, array $orderedIds, array $actor): void {
    dbRunInTransactionOn($db, static function (PDO $tx) use ($instId, $pipelineKey, $orderedIds) {
        $upd = $tx->prepare("UPDATE crm_pipeline_stages SET sortOrder = ?, updatedAt = ? WHERE id = ? AND institutionId = ? AND pipelineKey = ?");
        foreach (array_values($orderedIds) as $i => $id) {
            $upd->execute([($i + 1) * 10, gmdate('c'), (string)$id, $instId, $pipelineKey]);
        }
    });
    logAudit('crm', 'stages_reordered', 'crm_pipeline', $pipelineKey, 'Pipeline stages reordered.', ['order' => $orderedIds], $actor, $instId);
}

function oxyfitCrmDeactivateStage(PDO $db, string $instId, string $stageId, string $moveTo, array $actor): void {
    $st = $db->prepare("SELECT * FROM crm_pipeline_stages WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$stageId, $instId]);
    $stage = $st->fetch(PDO::FETCH_ASSOC);
    if (!$stage) throw new InvalidArgumentException('Stage not found.');
    $active = oxyfitCrmStages($db, $instId, (string)$stage['pipelineKey']);
    if (count($active) <= 2) throw new InvalidArgumentException('A pipeline needs at least two active stages.');
    $cnt = $db->prepare("SELECT COUNT(*) FROM enquiries WHERE institutionId = ? AND COALESCE(pipelineKey, 'default') = ? AND stage = ? AND archivedAt IS NULL");
    $cnt->execute([$instId, $stage['pipelineKey'], $stage['stageKey']]);
    $inStage = (int)$cnt->fetchColumn();
    if ($inStage > 0) {
        $target = $moveTo !== '' ? oxyfitCrmFindStage($db, $instId, (string)$stage['pipelineKey'], $moveTo) : null;
        if (!$target || $target['stageKey'] === $stage['stageKey']) {
            throw new InvalidArgumentException("{$inStage} lead(s) are in this stage. Choose another stage to move them to before removing it.");
        }
        $db->prepare("UPDATE enquiries SET stage = ?, updatedAt = ? WHERE institutionId = ? AND COALESCE(pipelineKey, 'default') = ? AND stage = ?")
            ->execute([$target['stageKey'], gmdate('c'), $instId, $stage['pipelineKey'], $stage['stageKey']]);
    }
    $db->prepare("UPDATE crm_pipeline_stages SET isActive = 0, updatedAt = ? WHERE id = ?")->execute([gmdate('c'), $stageId]);
    logAudit('crm', 'stage_removed', 'crm_stage', $stageId, "Pipeline stage '{$stage['label']}' removed.", ['movedLeads' => $inStage, 'moveTo' => $moveTo], $actor, $instId);
}

/**
 * Board payload: active stages with their leads (capped per column) plus counts and values.
 */
function oxyfitCrmBoard(PDO $db, array $user, string $pipelineKey, string $branch, array $filters = []): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $stages = oxyfitCrmStages($db, $instId, $pipelineKey);
    $params = [];
    $where = [buildScopeWhere($user, 'e', $params, $branch, 'branchId', 'institutionId')];
    $where[] = 'e.archivedAt IS NULL';
    $where[] = "COALESCE(e.status, '') <> 'archived'";
    $where[] = "COALESCE(e.pipelineKey, 'default') = ?";
    $params[] = $pipelineKey;
    if (!empty($filters['ownerId'])) {
        $where[] = '(e.currentOwnerId = ? OR e.assignedTo = ?)';
        $params[] = (string)$filters['ownerId'];
        $params[] = (string)$filters['ownerId'];
    }
    if (!empty($filters['priority'])) { $where[] = 'e.priority = ?'; $params[] = (string)$filters['priority']; }
    if (!empty($filters['source'])) { $where[] = 'e.source = ?'; $params[] = (string)$filters['source']; }
    if (!empty($filters['q'])) {
        $q = '%' . trim((string)$filters['q']) . '%';
        $where[] = '(e.name LIKE ? OR e.phone LIKE ? OR e.email LIKE ? OR e.enquiryId LIKE ? OR e.leadCode LIKE ?)';
        array_push($params, $q, $q, $q, $q, $q);
    }
    $st = $db->prepare("SELECT e.id, e.enquiryId, e.leadCode, e.name, e.phone, e.email, e.source, e.interest, e.status, e.stage, e.priority, e.score, e.estimatedValue, e.branchId, e.assignedName, e.currentOwnerId, e.currentOwnerName, e.nextFollowUpAt, e.lastActivityAt, e.createdAt, e.updatedAt, o.originalOwnerName FROM enquiries e LEFT JOIN crm_lead_ownership o ON o.enquiryId = e.id AND o.isActive = 1 AND o.institutionId = e.institutionId WHERE " . implode(' AND ', $where) . " ORDER BY e.updatedAt DESC LIMIT 2000");
    $st->execute($params);
    $columns = [];
    foreach ($stages as $s) {
        $columns[$s['stageKey']] = ['stage' => $s, 'count' => 0, 'value' => 0.0, 'leads' => []];
    }
    $now = time();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $lead) {
        $key = oxyfitCrmLeadStageKey($lead, $stages);
        if (!isset($columns[$key])) continue;
        $columns[$key]['count']++;
        $columns[$key]['value'] += (float)($lead['estimatedValue'] ?? 0);
        $lead['stageKey'] = $key;
        $lead['leadCode'] = $lead['leadCode'] ?: $lead['enquiryId'];
        $lead['followupOverdue'] = !empty($lead['nextFollowUpAt']) && strtotime((string)$lead['nextFollowUpAt']) < $now;
        if (count($columns[$key]['leads']) < 100) $columns[$key]['leads'][] = $lead;
    }
    $totalValue = 0.0;
    $weighted = 0.0;
    foreach ($columns as $c) {
        if ($c['stage']['stageType'] !== 'open') continue;
        $totalValue += $c['value'];
        $weighted += $c['value'] * ((int)$c['stage']['probability'] / 100);
    }
    return [
        'pipelineKey' => $pipelineKey,
        'columns' => array_values($columns),
        'openValue' => round($totalValue, 2),
        'weightedValue' => round($weighted, 2),
        'generatedAt' => gmdate('c'),
    ];
}

/**
 * Move a lead to another stage. Validates tenant/branch scope, the target stage and an
 * optional expected source stage (optimistic concurrency), then records the activity and
 * runs `stage_changed` automations.
 */
function oxyfitCrmMoveStage(PDO $db, array $user, string $enquiryId, string $toStage, array $body = []): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $st = $db->prepare("SELECT * FROM enquiries WHERE (id = ? OR enquiryId = ?) AND institutionId = ? LIMIT 1");
    $st->execute([$enquiryId, $enquiryId, $instId]);
    $lead = $st->fetch(PDO::FETCH_ASSOC);
    if (!$lead) throw new OutOfBoundsException('Lead not found.');
    if (!isRootUser($user)) {
        $err = getBranchAccessError($user, (string)($lead['branchId'] ?? 'HQ'), $instId);
        if ($err !== null) throw new DomainException($err);
    }
    if (!empty($lead['archivedAt']) || ($lead['status'] ?? '') === 'archived') throw new InvalidArgumentException('Archived leads cannot be moved.');
    $pipelineKey = (string)($lead['pipelineKey'] ?? '') ?: 'default';
    $stages = oxyfitCrmStages($db, $instId, $pipelineKey);
    $target = null;
    foreach ($stages as $s) if ($s['stageKey'] === $toStage) $target = $s;
    if (!$target) throw new InvalidArgumentException('Target stage does not exist in this pipeline.');
    $fromStage = oxyfitCrmLeadStageKey($lead, $stages);
    $expected = trim((string)($body['fromStage'] ?? ''));
    if ($expected !== '' && $expected !== $fromStage) {
        throw new LengthException('This lead was moved by someone else. The board has been refreshed.');
    }
    if ($fromStage === $toStage) return ['lead' => $lead, 'changed' => false, 'fromStage' => $fromStage, 'toStage' => $toStage];
    $lostReason = trim(strip_tags((string)($body['lostReason'] ?? '')));
    if ($target['stageType'] === 'lost' && $lostReason === '') throw new InvalidArgumentException('A reason is required when marking a lead as lost.');
    if ($target['stageType'] === 'won' && function_exists('oxyfitCrmAssertValidCloser')) oxyfitCrmAssertValidCloser($db, $instId, $body);

    $now = gmdate('c');
    $status = (string)($lead['status'] ?? 'new');
    if ($target['stageType'] === 'won') $status = 'converted';
    elseif ($target['stageType'] === 'lost') $status = 'lost';
    elseif (in_array($status, ['converted', 'lost', 'won'], true)) $status = 'in_progress';
    elseif ($status === 'new' && $toStage !== 'new') $status = 'in_progress';

    dbRunInTransactionOn($db, static function (PDO $tx) use ($lead, $toStage, $status, $target, $lostReason, $now, $user, $instId, $fromStage) {
        $sql = "UPDATE enquiries SET stage = ?, status = ?, lastActivityAt = ?, updatedAt = ?";
        $params = [$toStage, $status, $now, $now];
        if ($target['stageType'] === 'won') { $sql .= ', convertedAt = COALESCE(convertedAt, ?)'; $params[] = $now; }
        if ($target['stageType'] === 'lost') { $sql .= ', lostReason = ?'; $params[] = $lostReason; }
        $sql .= ' WHERE id = ? AND institutionId = ?';
        $params[] = $lead['id'];
        $params[] = $instId;
        $tx->prepare($sql)->execute($params);
        $actorName = (string)($user['name'] ?? ($user['username'] ?? ''));
        $tx->prepare("INSERT INTO enquiry_activities (id, enquiryId, institutionId, branchId, activityType, statusFrom, statusTo, note, actorId, actorName, actorRole, performerId, performerName, createdAt) VALUES (?, ?, ?, ?, 'stage_changed', ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('act'), $lead['id'], $instId, $lead['branchId'] ?? 'HQ', $fromStage, $toStage, $lostReason !== '' ? 'Lost reason: ' . $lostReason : 'Stage changed on pipeline board.', (string)($user['id'] ?? ''), $actorName, (string)($user['role'] ?? ''), (string)($user['id'] ?? ''), $actorName, $now]);
    });
    logAudit('crm', 'stage_changed', 'enquiry', (string)$lead['id'], "Lead {$lead['enquiryId']} moved from {$fromStage} to {$toStage}.", ['before' => ['stage' => $fromStage, 'status' => $lead['status']], 'after' => ['stage' => $toStage, 'status' => $status]], $user, $instId, $lead['branchId'] ?? null);
    $conversion = null;
    if (function_exists('oxyfitCrmApplyOutcomeTransition')) {
        $conversion = oxyfitCrmApplyOutcomeTransition($db, (string)$lead['id'], strtolower((string)($lead['status'] ?? '')), strtolower($status), $user, $body + ['lostReason' => $lostReason]);
    }
    $automation = [];
    if (function_exists('oxyfitCrmRunAutomations')) {
        try {
            $automation = oxyfitCrmRunAutomations($db, 'stage_changed', (string)$lead['id'], ['fromStage' => $fromStage, 'toStage' => $toStage, 'stage' => $toStage], $user, $instId);
        } catch (Throwable $e) {
            error_log('[CRM Stage Automation] ' . $e->getMessage());
        }
    }
    $st->execute([$lead['id'], $lead['id'], $instId]);
    return ['lead' => $st->fetch(PDO::FETCH_ASSOC) ?: $lead, 'changed' => true, 'fromStage' => $fromStage, 'toStage' => $toStage, 'automation' => $automation, 'conversion' => $conversion];
}
