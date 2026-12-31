<?php
/**
 * Server-side list paging shared by collection endpoints.
 *
 * Callers build the authorised WHERE clause (tenant, branch and ownership scope) first; this helper
 * only adds search, validated sorting and LIMIT/OFFSET on top of it, so every page request goes
 * through the same authorisation as the first one.
 */

const OXYFIT_PAGE_SIZE_DEFAULT = 50;
const OXYFIT_PAGE_SIZE_MAX = 200;

/**
 * Validated paging input. $sortable maps public sort keys to SQL expressions; anything else falls
 * back to $defaultSort, so client input never reaches ORDER BY.
 */
function oxyfitListParams(array $q, array $sortable, string $defaultSort, string $defaultDir = 'desc', int $defaultSize = OXYFIT_PAGE_SIZE_DEFAULT, int $maxSize = OXYFIT_PAGE_SIZE_MAX): array {
    $page = max(1, min(100000, (int)($q['page'] ?? 1)));
    $size = (int)($q['pageSize'] ?? ($q['limit'] ?? $defaultSize));
    $size = max(1, min($maxSize, $size > 0 ? $size : $defaultSize));
    $sort = (string)($q['sort'] ?? $defaultSort);
    if (!isset($sortable[$sort])) $sort = $defaultSort;
    $dir = strtolower((string)($q['dir'] ?? $defaultDir)) === 'asc' ? 'asc' : 'desc';
    $search = trim((string)($q['q'] ?? ($q['search'] ?? '')));
    if (function_exists('mb_substr')) $search = mb_substr($search, 0, 100);
    else $search = substr($search, 0, 100);
    return ['page' => $page, 'pageSize' => $size, 'sort' => $sort, 'sortSql' => $sortable[$sort], 'dir' => $dir, 'q' => $search];
}

/** Appends a case-insensitive LIKE search over whitelisted columns to $where/$params. */
function oxyfitListApplySearch(string $where, array &$params, string $search, array $columns): string {
    if ($search === '' || empty($columns)) return $where;
    $needle = '%' . strtolower(strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_'])) . '%';
    $parts = [];
    foreach ($columns as $col) {
        $parts[] = "LOWER(COALESCE({$col}, '')) LIKE ? ESCAPE '!'";
        $params[] = $needle;
    }
    return '(' . $where . ') AND (' . implode(' OR ', $parts) . ')';
}

/**
 * Runs one page. $from is a trusted table expression and $where an already-authorised predicate.
 * Returns ['rows' => [...], 'pagination' => [...]].
 */
function oxyfitListPage(PDO $db, string $from, string $where, array $params, array $p, string $select = '*', string $tieBreaker = 'id'): array {
    $count = $db->prepare("SELECT COUNT(*) FROM {$from} WHERE {$where}");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $offset = ($p['page'] - 1) * $p['pageSize'];
    $order = $p['sortSql'] . ' ' . strtoupper($p['dir']) . ($tieBreaker !== '' ? ", {$tieBreaker} " . strtoupper($p['dir']) : '');
    $rows = [];
    if ($offset < $total) {
        $stmt = $db->prepare("SELECT {$select} FROM {$from} WHERE {$where} ORDER BY {$order} LIMIT " . (int)$p['pageSize'] . ' OFFSET ' . (int)$offset);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    return ['rows' => $rows, 'pagination' => oxyfitListMeta($p, $total)];
}

function oxyfitListMeta(array $p, int $total): array {
    return [
        'page' => $p['page'],
        'pageSize' => $p['pageSize'],
        'total' => $total,
        'totalPages' => max(1, (int)ceil($total / max(1, $p['pageSize']))),
        'sort' => $p['sort'],
        'dir' => $p['dir'],
        'q' => $p['q'],
        'maxPageSize' => OXYFIT_PAGE_SIZE_MAX,
    ];
}

/** Optional YYYY-MM-DD bound on a date column; invalid values are rejected rather than ignored. */
function oxyfitListApplyDateRange(string $where, array &$params, array $q, string $column): string {
    foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
        $v = trim((string)($q[$key] ?? ''));
        if ($v === '') continue;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $d) || !checkdate((int)$d[2], (int)$d[3], (int)$d[1])) jsonError("Invalid '{$key}' date. Expected YYYY-MM-DD.", 400);
        $where .= " AND SUBSTR(COALESCE({$column}, ''), 1, 10) {$op} ?";
        $params[] = $v;
    }
    return $where;
}
