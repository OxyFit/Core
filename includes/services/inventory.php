<?php
// OxyFit - Inventory, retail sales and equipment management.
//
// Stock is held per (tenant, branch, product). Every quantity change goes through
// oxyfitInvMove(), which updates the balance atomically, refuses to go negative and
// writes an inventory_movements row (the audit trail). Purchases, sales and transfers
// are never deleted: cancelling or voiding writes reversing movements.

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/ledger.php';

const OXYFIT_INV_CATEGORIES = ['supplement', 'merchandise', 'accessory', 'beverage', 'equipment_part', 'other'];
const OXYFIT_INV_UNITS = ['pcs', 'box', 'pack', 'bottle', 'kg', 'g', 'l', 'ml', 'set', 'pair'];
const OXYFIT_EQUIP_CONDITIONS = ['excellent', 'good', 'fair', 'needs_repair', 'out_of_service'];

function oxyfitInvInst(array $user): string {
    return (string)($user['institutionId'] ?? 'inst_default');
}

function oxyfitInvMoney($v, string $label, bool $allowZero = true): float {
    if ($v === null || $v === '') $v = 0;
    if (!is_numeric($v) || !is_finite((float)$v)) throw new InvalidArgumentException("{$label} must be a number.");
    $f = round((float)$v, 2);
    if ($f < 0 || (!$allowZero && $f == 0.0)) throw new InvalidArgumentException("{$label} must be " . ($allowZero ? 'zero or more.' : 'greater than zero.'));
    return $f;
}

function oxyfitInvQty($v, string $label = 'Quantity'): float {
    if (!is_numeric($v) || !is_finite((float)$v)) throw new InvalidArgumentException("{$label} must be a number.");
    $q = round((float)$v, 3);
    if ($q <= 0) throw new InvalidArgumentException("{$label} must be greater than zero.");
    if ($q > 1000000) throw new InvalidArgumentException("{$label} is too large.");
    return $q;
}

function oxyfitInvBranch(PDO $db, array $user, $branch, bool $required = true): string {
    $instId = oxyfitInvInst($user);
    $raw = trim((string)$branch);
    if ($raw === '' || $raw === 'all') {
        if ($required) throw new InvalidArgumentException('Choose a branch.');
        return '';
    }
    $code = oxyfitCanonicalBranchCode($db, $instId, $raw);
    $chk = $db->prepare("SELECT COUNT(*) FROM branches WHERE institutionId = ? AND code = ?");
    $chk->execute([$instId, $code]);
    if ((int)$chk->fetchColumn() === 0) throw new InvalidArgumentException('Branch not found.');
    $err = getBranchAccessError($user, $code, $instId);
    if ($err !== null) throw new RuntimeException($err);
    return $code;
}

function oxyfitInvNextNo(PDO $db, string $table, string $col, string $instId, string $prefix): string {
    $stem = $prefix . '-' . date('Ym') . '-';
    $stmt = $db->prepare("SELECT {$col} FROM {$table} WHERE institutionId = ? AND {$col} LIKE ? ORDER BY {$col} DESC LIMIT 1");
    $stmt->execute([$instId, $stem . '%']);
    $last = (string)$stmt->fetchColumn();
    $n = $last !== '' ? ((int)substr($last, strlen($stem))) + 1 : 1;
    return $stem . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

function oxyfitInvProductLoad(PDO $db, string $instId, string $id): array {
    $stmt = $db->prepare("SELECT * FROM inventory_products WHERE institutionId = ? AND (id = ? OR sku = ?) LIMIT 1");
    $stmt->execute([$instId, $id, $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new RuntimeException('Product not found.');
    return $row;
}

function oxyfitInvStockQty(PDO $db, string $instId, string $branchId, string $productId): float {
    $stmt = $db->prepare("SELECT quantity FROM inventory_stock WHERE institutionId = ? AND branchId = ? AND productId = ?");
    $stmt->execute([$instId, $branchId, $productId]);
    $q = $stmt->fetchColumn();
    return $q === false ? 0.0 : (float)$q;
}

/**
 * Apply a signed quantity change. Must run inside the caller's transaction.
 * Returns the new balance. Never allows the balance to go below zero.
 */
function oxyfitInvMove(PDO $db, string $instId, string $branchId, array $product, float $delta, string $type, ?string $refType, ?string $refId, ?array $actor, float $unitCost = 0, string $note = ''): float {
    $now = gmdate('c');
    $productId = (string)$product['id'];
    $upd = $db->prepare("UPDATE inventory_stock SET quantity = quantity + ?, updatedAt = ? WHERE institutionId = ? AND branchId = ? AND productId = ? AND quantity + ? >= 0");
    $upd->execute([$delta, $now, $instId, $branchId, $productId, $delta]);
    if ($upd->rowCount() !== 1) {
        $exists = $db->prepare("SELECT quantity FROM inventory_stock WHERE institutionId = ? AND branchId = ? AND productId = ?");
        $exists->execute([$instId, $branchId, $productId]);
        $cur = $exists->fetchColumn();
        if ($cur !== false || $delta < 0) {
            $have = $cur === false ? 0 : (float)$cur;
            throw new InvalidArgumentException("Not enough stock of {$product['name']} at {$branchId} (available " . rtrim(rtrim(number_format($have, 3, '.', ''), '0'), '.') . ').');
        }
        $db->prepare("INSERT INTO inventory_stock (id, institutionId, branchId, productId, quantity, updatedAt) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('stk'), $instId, $branchId, $productId, $delta, $now]);
    }
    $balance = oxyfitInvStockQty($db, $instId, $branchId, $productId);
    $db->prepare("INSERT INTO inventory_movements (id, institutionId, branchId, productId, movementType, quantity, unitCost, balanceAfter, referenceType, referenceId, note, actorId, actorName, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([generateUuid('mov'), $instId, $branchId, $productId, $type, $delta, round($unitCost, 2), $balance, $refType, $refId, $note !== '' ? substr($note, 0, 500) : null, $actor['id'] ?? null, $actor['name'] ?? ($actor['username'] ?? 'system'), $now]);
    $reorder = (float)($product['reorderLevel'] ?? 0);
    if ($delta < 0 && $reorder > 0 && $balance <= $reorder && ($balance - $delta) > $reorder) {
        logActivity('Low stock', "{$product['name']} ({$product['sku']}) at {$branchId} is down to {$balance} (reorder level {$reorder}).", 'inventory_low_stock', $actor['username'] ?? 'system', '', $instId, $branchId);
    }
    return $balance;
}

// ---------------------------------------------------------------------------
// Products
// ---------------------------------------------------------------------------

function oxyfitInvProductSave(PDO $db, array $user, array $body): array {
    $instId = oxyfitInvInst($user);
    $id = trim((string)($body['id'] ?? ''));
    $existing = $id !== '' ? oxyfitInvProductLoad($db, $instId, $id) : null;
    $name = trim((string)($body['name'] ?? ($existing['name'] ?? '')));
    if ($name === '' || strlen($name) > 190) throw new InvalidArgumentException('Product name is required (up to 190 characters).');
    $sku = strtoupper(trim((string)($body['sku'] ?? ($existing['sku'] ?? ''))));
    if ($sku === '') $sku = 'SKU-' . strtoupper(bin2hex(random_bytes(3)));
    if (!preg_match('/^[A-Z0-9][A-Z0-9._-]{1,79}$/', $sku)) throw new InvalidArgumentException('SKU may contain letters, numbers, dot, dash and underscore.');
    $dup = $db->prepare("SELECT id FROM inventory_products WHERE institutionId = ? AND sku = ? AND id <> ?");
    $dup->execute([$instId, $sku, $existing['id'] ?? '']);
    if ($dup->fetchColumn()) throw new InvalidArgumentException("SKU {$sku} is already used by another product.");
    $category = strtolower(trim((string)($body['category'] ?? ($existing['category'] ?? 'merchandise'))));
    if (!in_array($category, OXYFIT_INV_CATEGORIES, true)) throw new InvalidArgumentException('Choose a valid product category.');
    $unit = strtolower(trim((string)($body['unit'] ?? ($existing['unit'] ?? 'pcs'))));
    if (!in_array($unit, OXYFIT_INV_UNITS, true)) throw new InvalidArgumentException('Choose a valid unit.');
    $sale = oxyfitInvMoney($body['salePrice'] ?? ($existing['salePrice'] ?? 0), 'Sale price');
    $cost = oxyfitInvMoney($body['costPrice'] ?? ($existing['costPrice'] ?? 0), 'Cost price');
    $tax = oxyfitInvMoney($body['taxRate'] ?? ($existing['taxRate'] ?? 0), 'Tax rate');
    if ($tax > 40) throw new InvalidArgumentException('Tax rate cannot exceed 40%.');
    $reorder = oxyfitInvMoney($body['reorderLevel'] ?? ($existing['reorderLevel'] ?? 0), 'Reorder level');
    $hsn = trim((string)($body['hsnCode'] ?? ($existing['hsnCode'] ?? '')));
    if ($hsn !== '' && !preg_match('/^\d{4,8}$/', $hsn)) throw new InvalidArgumentException('HSN code must be 4 to 8 digits.');
    $vendorId = trim((string)($body['vendorId'] ?? ($existing['vendorId'] ?? '')));
    if ($vendorId !== '') {
        $v = $db->prepare("SELECT COUNT(*) FROM vendors WHERE id = ? AND institutionId = ?");
        $v->execute([$vendorId, $instId]);
        if ((int)$v->fetchColumn() === 0) throw new InvalidArgumentException('Supplier not found.');
    }
    $status = strtolower(trim((string)($body['status'] ?? ($existing['status'] ?? 'active'))));
    if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';
    $desc = substr(trim((string)($body['description'] ?? ($existing['description'] ?? ''))), 0, 2000);
    $now = gmdate('c');
    $fields = ['sku' => $sku, 'name' => $name, 'category' => $category, 'unit' => $unit, 'salePrice' => $sale, 'costPrice' => $cost, 'taxRate' => $tax, 'hsnCode' => $hsn ?: null, 'reorderLevel' => $reorder, 'vendorId' => $vendorId ?: null, 'description' => $desc ?: null, 'status' => $status];
    if ($existing) {
        $before = array_intersect_key($existing, $fields);
        $db->prepare("UPDATE inventory_products SET sku = ?, name = ?, category = ?, unit = ?, salePrice = ?, costPrice = ?, taxRate = ?, hsnCode = ?, reorderLevel = ?, vendorId = ?, description = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute(array_merge(array_values($fields), [$now, $existing['id'], $instId]));
        logAudit('inventory', 'product_updated', 'inventory_product', $existing['id'], "Updated product {$name} ({$sku}).", ['before' => $before, 'after' => $fields], $user, $instId);
        return oxyfitInvProductLoad($db, $instId, $existing['id']);
    }
    $newId = generateUuid('prd');
    $db->prepare("INSERT INTO inventory_products (id, institutionId, sku, name, category, unit, salePrice, costPrice, taxRate, hsnCode, reorderLevel, vendorId, description, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute(array_merge([$newId, $instId], array_values($fields), [$user['id'] ?? null, $now, $now]));
    logAudit('inventory', 'product_created', 'inventory_product', $newId, "Created product {$name} ({$sku}).", ['after' => $fields], $user, $instId);
    $product = oxyfitInvProductLoad($db, $instId, $newId);
    $opening = $body['openingStock'] ?? null;
    if ($opening !== null && $opening !== '' && (float)$opening > 0) {
        $branch = oxyfitInvBranch($db, $user, $body['branchId'] ?? ($user['branchId'] ?? ''));
        dbRunInTransaction(function (PDO $tx) use ($instId, $branch, $product, $opening, $user, $cost) {
            oxyfitInvMove($tx, $instId, $branch, $product, oxyfitInvQty($opening, 'Opening stock'), 'opening', 'product', $product['id'], $user, $cost, 'Opening stock');
        });
    }
    return $product;
}

function oxyfitInvProductList(PDO $db, array $user, array $f): array {
    $instId = oxyfitInvInst($user);
    $branch = trim((string)($f['branchId'] ?? ''));
    $allowed = getScopedBranchIds($user, $db);
    $branchFilter = '';
    $params = [];
    if ($branch !== '' && $branch !== 'all') {
        $branch = oxyfitInvBranch($db, $user, $branch);
        $branchFilter = ' AND s.branchId = ?';
        $params[] = $branch;
    } elseif ($allowed !== null) {
        $allowed = $allowed ?: ['__none__'];
        $branchFilter = ' AND s.branchId IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
        $params = array_merge($params, $allowed);
    }
    $where = ['p.institutionId = ?'];
    $wParams = [$instId];
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        $where[] = '(p.name LIKE ? OR p.sku LIKE ?)';
        array_push($wParams, $like, $like);
    }
    $cat = trim((string)($f['category'] ?? ''));
    if ($cat !== '' && in_array($cat, OXYFIT_INV_CATEGORIES, true)) { $where[] = 'p.category = ?'; $wParams[] = $cat; }
    $status = trim((string)($f['status'] ?? 'active'));
    if (in_array($status, ['active', 'inactive'], true)) { $where[] = 'p.status = ?'; $wParams[] = $status; }
    $sql = "SELECT p.*, COALESCE((SELECT SUM(s.quantity) FROM inventory_stock s WHERE s.institutionId = p.institutionId AND s.productId = p.id{$branchFilter}), 0) AS stockQty, v.name AS vendorName FROM inventory_products p LEFT JOIN vendors v ON v.id = p.vendorId WHERE " . implode(' AND ', $where);
    $stmt = $db->prepare($sql . ' ORDER BY p.name ASC');
    $stmt->execute(array_merge($params, $wParams));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    $stockValue = 0.0;
    foreach ($rows as $r) {
        $r['stockQty'] = (float)$r['stockQty'];
        $r['isLow'] = (float)$r['reorderLevel'] > 0 && $r['stockQty'] <= (float)$r['reorderLevel'];
        $stockValue += $r['stockQty'] * (float)$r['costPrice'];
        if (!empty($f['lowStock']) && !$r['isLow']) continue;
        $out[] = $r;
    }
    return ['products' => $out, 'total' => count($out), 'stockValue' => round($stockValue, 2), 'lowStockCount' => count(array_filter($rows, fn($r) => (float)$r['reorderLevel'] > 0 && (float)$r['stockQty'] <= (float)$r['reorderLevel']))];
}

/** Per-branch stock breakdown for one product. */
function oxyfitInvProductStock(PDO $db, array $user, string $productId): array {
    $instId = oxyfitInvInst($user);
    $p = oxyfitInvProductLoad($db, $instId, $productId);
    $stmt = $db->prepare("SELECT branchId, quantity, updatedAt FROM inventory_stock WHERE institutionId = ? AND productId = ? ORDER BY branchId");
    $stmt->execute([$instId, $p['id']]);
    $rows = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), fn($r) => getBranchAccessError($user, $r['branchId'], $instId) === null));
    return ['product' => $p, 'stock' => $rows];
}

function oxyfitInvAdjust(PDO $db, array $user, array $body): array {
    $instId = oxyfitInvInst($user);
    $product = oxyfitInvProductLoad($db, $instId, (string)($body['productId'] ?? ''));
    $branch = oxyfitInvBranch($db, $user, $body['branchId'] ?? '');
    $type = (string)($body['type'] ?? 'adjustment');
    if (!in_array($type, ['adjustment', 'damage', 'opening', 'count'], true)) throw new InvalidArgumentException('Choose a valid adjustment type.');
    $reason = trim((string)($body['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('Give a reason for the stock adjustment.');
    $current = oxyfitInvStockQty($db, $instId, $branch, $product['id']);
    if ($type === 'count') {
        if (!is_numeric($body['countedQty'] ?? null) || (float)$body['countedQty'] < 0) throw new InvalidArgumentException('Enter the counted quantity.');
        $delta = round((float)$body['countedQty'] - $current, 3);
        if ($delta == 0.0) return ['balance' => $current, 'delta' => 0];
    } else {
        $raw = $body['quantity'] ?? null;
        if (!is_numeric($raw) || (float)$raw == 0.0) throw new InvalidArgumentException('Enter a non-zero quantity.');
        $delta = round((float)$raw, 3);
        if ($type === 'damage') $delta = -abs($delta);
        if ($type === 'opening') $delta = abs($delta);
    }
    $balance = dbRunInTransaction(function (PDO $tx) use ($instId, $branch, $product, $delta, $type, $user, $reason) {
        return oxyfitInvMove($tx, $instId, $branch, $product, $delta, $type, 'adjustment', null, $user, (float)$product['costPrice'], $reason);
    });
    logAudit('inventory', 'stock_adjusted', 'inventory_product', $product['id'], "Stock {$type} of {$delta} for {$product['name']} at {$branch}: {$reason}", ['before' => ['quantity' => $current], 'after' => ['quantity' => $balance], 'reason' => $reason], $user, $instId, $branch);
    return ['balance' => $balance, 'delta' => $delta];
}

function oxyfitInvMovements(PDO $db, array $user, array $f): array {
    $instId = oxyfitInvInst($user);
    $where = ['m.institutionId = ?'];
    $params = [$instId];
    $allowed = getScopedBranchIds($user, $db);
    if (!empty($f['branchId']) && $f['branchId'] !== 'all') {
        $where[] = 'm.branchId = ?';
        $params[] = oxyfitInvBranch($db, $user, $f['branchId']);
    } elseif ($allowed !== null) {
        $allowed = $allowed ?: ['__none__'];
        $where[] = 'm.branchId IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
        $params = array_merge($params, $allowed);
    }
    if (!empty($f['productId'])) { $where[] = 'm.productId = ?'; $params[] = (string)$f['productId']; }
    if (!empty($f['type'])) { $where[] = 'm.movementType = ?'; $params[] = (string)$f['type']; }
    if (!empty($f['from']) && oxyfitIsValidYmdDate((string)$f['from'])) { $where[] = 'm.createdAt >= ?'; $params[] = $f['from']; }
    if (!empty($f['to']) && oxyfitIsValidYmdDate((string)$f['to'])) { $where[] = 'm.createdAt < ?'; $params[] = date('Y-m-d', strtotime($f['to'] . ' +1 day')); }
    $limit = max(1, min(200, (int)($f['limit'] ?? 50)));
    $page = max(1, (int)($f['page'] ?? 1));
    $w = implode(' AND ', $where);
    $cnt = $db->prepare("SELECT COUNT(*) FROM inventory_movements m WHERE {$w}");
    $cnt->execute($params);
    $stmt = $db->prepare("SELECT m.*, p.name AS productName, p.sku FROM inventory_movements m LEFT JOIN inventory_products p ON p.id = m.productId WHERE {$w} ORDER BY m.createdAt DESC, m.id DESC LIMIT {$limit} OFFSET " . (($page - 1) * $limit));
    $stmt->execute($params);
    return ['movements' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$cnt->fetchColumn(), 'page' => $page, 'limit' => $limit];
}

// ---------------------------------------------------------------------------
// Purchases (goods received from suppliers)
// ---------------------------------------------------------------------------

function oxyfitInvPurchaseCreate(PDO $db, array $user, array $body): array {
    $instId = oxyfitInvInst($user);
    $branch = oxyfitInvBranch($db, $user, $body['branchId'] ?? '');
    $vendorId = trim((string)($body['vendorId'] ?? ''));
    $vendorName = trim((string)($body['vendorName'] ?? ''));
    if ($vendorId !== '') {
        $v = $db->prepare("SELECT id, name FROM vendors WHERE id = ? AND institutionId = ?");
        $v->execute([$vendorId, $instId]);
        $vr = $v->fetch(PDO::FETCH_ASSOC);
        if (!$vr) throw new InvalidArgumentException('Supplier not found.');
        $vendorName = (string)$vr['name'];
    }
    if ($vendorName === '') throw new InvalidArgumentException('Choose a supplier.');
    $date = trim((string)($body['purchaseDate'] ?? date('Y-m-d')));
    if (!oxyfitIsValidYmdDate($date) || $date > date('Y-m-d')) throw new InvalidArgumentException('Purchase date must be a valid date that is not in the future.');
    $items = [];
    foreach ((array)($body['items'] ?? []) as $it) {
        if (!is_array($it) || trim((string)($it['productId'] ?? '')) === '') continue;
        $p = oxyfitInvProductLoad($db, $instId, (string)$it['productId']);
        $qty = oxyfitInvQty($it['quantity'] ?? 0);
        $cost = oxyfitInvMoney($it['unitCost'] ?? $p['costPrice'], 'Unit cost');
        $rate = oxyfitInvMoney($it['taxRate'] ?? $p['taxRate'], 'Tax rate');
        $items[] = ['product' => $p, 'quantity' => $qty, 'unitCost' => $cost, 'taxRate' => $rate, 'net' => round($qty * $cost, 2)];
    }
    if (!$items) throw new InvalidArgumentException('Add at least one product line.');
    if (count($items) > 200) throw new InvalidArgumentException('A purchase can have at most 200 lines.');
    $subtotal = round(array_sum(array_column($items, 'net')), 2);
    $tax = round(array_sum(array_map(fn($i) => $i['net'] * $i['taxRate'] / 100, $items)), 2);
    $total = round($subtotal + $tax, 2);
    $recordExpense = !array_key_exists('recordExpense', $body) || !empty($body['recordExpense']);
    $purchase = dbRunInTransaction(function (PDO $tx) use ($instId, $branch, $vendorId, $vendorName, $date, $items, $subtotal, $tax, $total, $body, $user, $recordExpense) {
        $id = generateUuid('pur');
        $no = oxyfitInvNextNo($tx, 'inventory_purchases', 'purchaseNo', $instId, 'PUR');
        $now = gmdate('c');
        $tx->prepare("INSERT INTO inventory_purchases (id, institutionId, branchId, purchaseNo, vendorId, vendorName, supplierInvoiceRef, purchaseDate, status, subtotal, taxAmount, total, notes, createdBy, createdByName, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'received', ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $instId, $branch, $no, $vendorId ?: null, $vendorName, substr(trim((string)($body['supplierInvoiceRef'] ?? '')), 0, 80) ?: null, $date, $subtotal, $tax, $total, substr(trim((string)($body['notes'] ?? '')), 0, 1000) ?: null, $user['id'] ?? null, $user['name'] ?? null, $now, $now]);
        foreach ($items as $i) {
            $tx->prepare("INSERT INTO inventory_purchase_items (id, purchaseId, productId, productName, quantity, unitCost, taxRate, lineTotal) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([generateUuid('pui'), $id, $i['product']['id'], $i['product']['name'], $i['quantity'], $i['unitCost'], $i['taxRate'], round($i['net'] * (1 + $i['taxRate'] / 100), 2)]);
            oxyfitInvMove($tx, $instId, $branch, $i['product'], $i['quantity'], 'purchase', 'purchase', $id, $user, $i['unitCost'], $no);
            $tx->prepare("UPDATE inventory_products SET costPrice = ?, updatedAt = ? WHERE id = ?")->execute([$i['unitCost'], $now, $i['product']['id']]);
        }
        if ($recordExpense && $total > 0) {
            recordExpenseTransaction(['institutionId' => $instId, 'branchId' => $branch, 'date' => $date, 'amount' => $total, 'category' => 'Inventory Purchase', 'vendorId' => $vendorId ?: null, 'vendor' => $vendorName, 'description' => "Stock purchase {$no}", 'paymentMethod' => (string)($body['paymentMethod'] ?? 'Bank/Cash')], $user);
        }
        return ['id' => $id, 'purchaseNo' => $no];
    });
    logAudit('inventory', 'purchase_received', 'inventory_purchase', $purchase['id'], "Received purchase {$purchase['purchaseNo']} from {$vendorName} ({$total}).", ['after' => ['total' => $total, 'lines' => count($items), 'branchId' => $branch]], $user, $instId, $branch);
    return oxyfitInvPurchaseGet($db, $user, $purchase['id']);
}

function oxyfitInvPurchaseGet(PDO $db, array $user, string $id): array {
    $instId = oxyfitInvInst($user);
    $stmt = $db->prepare("SELECT * FROM inventory_purchases WHERE id = ? AND institutionId = ?");
    $stmt->execute([$id, $instId]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new RuntimeException('Purchase not found.');
    if (getBranchAccessError($user, $p['branchId'], $instId) !== null) throw new RuntimeException('403 Forbidden. Access denied for this branch.');
    $it = $db->prepare("SELECT * FROM inventory_purchase_items WHERE purchaseId = ?");
    $it->execute([$id]);
    $p['items'] = $it->fetchAll(PDO::FETCH_ASSOC);
    return $p;
}

function oxyfitInvPurchaseCancel(PDO $db, array $user, string $id, string $reason): array {
    $instId = oxyfitInvInst($user);
    $reason = trim($reason);
    if ($reason === '') throw new InvalidArgumentException('Give a reason for cancelling the purchase.');
    $p = oxyfitInvPurchaseGet($db, $user, $id);
    if ($p['status'] !== 'received') throw new InvalidArgumentException('Only received purchases can be cancelled.');
    dbRunInTransaction(function (PDO $tx) use ($instId, $p, $user, $reason) {
        $claim = $tx->prepare("UPDATE inventory_purchases SET status = 'cancelled', cancelReason = ?, updatedAt = ? WHERE id = ? AND status = 'received'");
        $claim->execute([$reason, gmdate('c'), $p['id']]);
        if ($claim->rowCount() !== 1) throw new InvalidArgumentException('This purchase was already cancelled.');
        foreach ($p['items'] as $i) {
            $prod = oxyfitInvProductLoad($tx, $instId, $i['productId']);
            oxyfitInvMove($tx, $instId, $p['branchId'], $prod, -(float)$i['quantity'], 'purchase_return', 'purchase', $p['id'], $user, (float)$i['unitCost'], 'Cancelled: ' . $reason);
        }
    });
    logAudit('inventory', 'purchase_cancelled', 'inventory_purchase', $p['id'], "Cancelled purchase {$p['purchaseNo']}: {$reason}", ['before' => ['status' => 'received'], 'after' => ['status' => 'cancelled'], 'reason' => $reason], $user, $instId, $p['branchId']);
    return oxyfitInvPurchaseGet($db, $user, $p['id']);
}

function oxyfitInvList(PDO $db, array $user, string $table, string $branchCol, array $f, string $order): array {
    $instId = oxyfitInvInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    $allowed = getScopedBranchIds($user, $db);
    if ($allowed !== null) {
        $allowed = $allowed ?: ['__none__'];
        $ph = implode(',', array_fill(0, count($allowed), '?'));
        if ($table === 'inventory_transfers') {
            $where[] = "(fromBranchId IN ({$ph}) OR toBranchId IN ({$ph}))";
            $params = array_merge($params, $allowed, $allowed);
        } else {
            $where[] = "{$branchCol} IN ({$ph})";
            $params = array_merge($params, $allowed);
        }
    }
    if (!empty($f['branchId']) && $f['branchId'] !== 'all' && $table !== 'inventory_transfers') { $where[] = "{$branchCol} = ?"; $params[] = (string)$f['branchId']; }
    if (!empty($f['status'])) { $where[] = 'status = ?'; $params[] = (string)$f['status']; }
    $dateCol = $table === 'inventory_purchases' ? 'purchaseDate' : 'createdAt';
    if (!empty($f['from']) && oxyfitIsValidYmdDate((string)$f['from'])) { $where[] = "{$dateCol} >= ?"; $params[] = $f['from']; }
    if (!empty($f['to']) && oxyfitIsValidYmdDate((string)$f['to'])) { $where[] = "{$dateCol} < ?"; $params[] = date('Y-m-d', strtotime($f['to'] . ' +1 day')); }
    $limit = max(1, min(200, (int)($f['limit'] ?? 50)));
    $page = max(1, (int)($f['page'] ?? 1));
    $w = implode(' AND ', $where);
    $cnt = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE {$w}");
    $cnt->execute($params);
    $stmt = $db->prepare("SELECT * FROM {$table} WHERE {$w} ORDER BY {$order} LIMIT {$limit} OFFSET " . (($page - 1) * $limit));
    $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$cnt->fetchColumn(), 'page' => $page, 'limit' => $limit];
}

// ---------------------------------------------------------------------------
// Branch transfers
// ---------------------------------------------------------------------------

function oxyfitInvTransferCreate(PDO $db, array $user, array $body): array {
    $instId = oxyfitInvInst($user);
    $from = oxyfitInvBranch($db, $user, $body['fromBranchId'] ?? '');
    $toRaw = trim((string)($body['toBranchId'] ?? ''));
    if ($toRaw === '') throw new InvalidArgumentException('Choose the destination branch.');
    $to = oxyfitCanonicalBranchCode($db, $instId, $toRaw);
    $chk = $db->prepare("SELECT COUNT(*) FROM branches WHERE institutionId = ? AND code = ? AND status = 'active'");
    $chk->execute([$instId, $to]);
    if ((int)$chk->fetchColumn() === 0) throw new InvalidArgumentException('Destination branch not found.');
    if ($from === $to) throw new InvalidArgumentException('Source and destination branches must differ.');
    $items = [];
    foreach ((array)($body['items'] ?? []) as $it) {
        if (!is_array($it) || trim((string)($it['productId'] ?? '')) === '') continue;
        $items[] = ['product' => oxyfitInvProductLoad($db, $instId, (string)$it['productId']), 'quantity' => oxyfitInvQty($it['quantity'] ?? 0)];
    }
    if (!$items) throw new InvalidArgumentException('Add at least one product to transfer.');
    $res = dbRunInTransaction(function (PDO $tx) use ($instId, $from, $to, $items, $body, $user) {
        $id = generateUuid('trf');
        $no = oxyfitInvNextNo($tx, 'inventory_transfers', 'transferNo', $instId, 'TRF');
        foreach ($items as $i) {
            oxyfitInvMove($tx, $instId, $from, $i['product'], -$i['quantity'], 'transfer_out', 'transfer', $id, $user, (float)$i['product']['costPrice'], "{$no} to {$to}");
            oxyfitInvMove($tx, $instId, $to, $i['product'], $i['quantity'], 'transfer_in', 'transfer', $id, $user, (float)$i['product']['costPrice'], "{$no} from {$from}");
        }
        $tx->prepare("INSERT INTO inventory_transfers (id, institutionId, transferNo, fromBranchId, toBranchId, status, itemsJson, notes, createdBy, createdByName, createdAt) VALUES (?, ?, ?, ?, ?, 'completed', ?, ?, ?, ?, ?)")
            ->execute([$id, $instId, $no, $from, $to, json_encode(array_map(fn($i) => ['productId' => $i['product']['id'], 'name' => $i['product']['name'], 'sku' => $i['product']['sku'], 'quantity' => $i['quantity']], $items)), substr(trim((string)($body['notes'] ?? '')), 0, 1000) ?: null, $user['id'] ?? null, $user['name'] ?? null, gmdate('c')]);
        return ['id' => $id, 'transferNo' => $no];
    });
    logAudit('inventory', 'stock_transferred', 'inventory_transfer', $res['id'], "Transferred stock {$res['transferNo']} from {$from} to {$to}.", ['after' => ['lines' => count($items)]], $user, $instId, $from);
    return $res;
}

// ---------------------------------------------------------------------------
// Retail sales (point of sale)
// ---------------------------------------------------------------------------

function oxyfitInvSaleCreate(PDO $db, array $user, array $body): array {
    $instId = oxyfitInvInst($user);
    $branch = oxyfitInvBranch($db, $user, $body['branchId'] ?? ($user['branchId'] ?? ''));
    $lines = [];
    foreach ((array)($body['items'] ?? []) as $it) {
        if (!is_array($it) || trim((string)($it['productId'] ?? '')) === '') continue;
        $p = oxyfitInvProductLoad($db, $instId, (string)$it['productId']);
        if ($p['status'] !== 'active') throw new InvalidArgumentException("{$p['name']} is not available for sale.");
        $qty = oxyfitInvQty($it['quantity'] ?? 0);
        $lines[] = ['product' => $p, 'quantity' => $qty, 'unitPrice' => (float)$p['salePrice'], 'unitCost' => (float)$p['costPrice'], 'taxRate' => (float)$p['taxRate'], 'gross' => round($qty * (float)$p['salePrice'], 2)];
    }
    if (!$lines) throw new InvalidArgumentException('Add at least one product to the sale.');
    if (count($lines) > 100) throw new InvalidArgumentException('A sale can have at most 100 lines.');
    $subtotal = round(array_sum(array_column($lines, 'gross')), 2);
    $method = trim((string)($body['paymentMethod'] ?? 'Cash'));
    if (!in_array($method, ['Cash', 'UPI', 'Card', 'Bank Transfer'], true)) throw new InvalidArgumentException('Choose a valid payment method.');
    $studentId = trim((string)($body['studentId'] ?? ''));
    $customerName = trim((string)($body['customerName'] ?? ''));
    if ($studentId !== '') {
        $s = $db->prepare("SELECT studentId, name FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
        $s->execute([$instId, $studentId, $studentId]);
        $sr = $s->fetch(PDO::FETCH_ASSOC);
        if (!$sr) throw new InvalidArgumentException('Member not found.');
        $studentId = $sr['studentId'];
        if ($customerName === '') $customerName = $sr['name'];
    }
    $manual = oxyfitInvMoney($body['discount'] ?? 0, 'Discount');
    $couponCode = trim((string)($body['couponCode'] ?? ''));
    if ($couponCode !== '' && $manual > 0) throw new InvalidArgumentException('Use either a coupon or a manual discount, not both.');
    $claim = null;
    if ($couponCode !== '') {
        require_once __DIR__ . '/coupons.php';
        $claim = oxyfitCouponClaim($db, $user, $couponCode, ['amount' => $subtotal, 'branchId' => $branch, 'appliesTo' => 'product', 'customerId' => $studentId ?: null]);
        $manual = (float)$claim['discountAmount'];
    }
    if ($manual > $subtotal) throw new InvalidArgumentException('Discount cannot exceed the sale amount.');
    require_once __DIR__ . '/coupons.php';
    $shares = $manual > 0 ? oxyfitCouponDistribute(array_column($lines, 'gross'), $manual) : array_fill(0, count($lines), 0.0);
    $tax = 0.0;
    $cost = 0.0;
    foreach ($lines as $k => $l) {
        $net = $l['gross'] - $shares[$k];
        $lines[$k]['lineTotal'] = round($net * (1 + $l['taxRate'] / 100), 2);
        $tax += $net * $l['taxRate'] / 100;
        $cost += $l['quantity'] * $l['unitCost'];
    }
    $tax = round($tax, 2);
    $total = round($subtotal - $manual + $tax, 2);
    try {
        $sale = dbRunInTransaction(function (PDO $tx) use ($instId, $branch, $lines, $subtotal, $manual, $tax, $total, $cost, $method, $studentId, $customerName, $body, $user) {
            $id = generateUuid('sal');
            $no = oxyfitInvNextNo($tx, 'inventory_sales', 'saleNo', $instId, 'POS');
            foreach ($lines as $l) {
                oxyfitInvMove($tx, $instId, $branch, $l['product'], -$l['quantity'], 'sale', 'sale', $id, $user, $l['unitCost'], $no);
                $tx->prepare("INSERT INTO inventory_sale_items (id, saleId, productId, productName, quantity, unitPrice, unitCost, taxRate, lineTotal) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([generateUuid('sli'), $id, $l['product']['id'], $l['product']['name'], $l['quantity'], $l['unitPrice'], $l['unitCost'], $l['taxRate'], $l['lineTotal']]);
            }
            $led = postLedgerEntry($tx, ['institutionId' => $instId, 'branchId' => $branch, 'entryType' => 'credit', 'category' => 'Retail Sales', 'sourceType' => 'retail_sale', 'sourceId' => $no, 'referenceKey' => "invsale:{$id}", 'description' => "Retail sale {$no}", 'partyName' => $customerName ?: 'Walk-in customer', 'paymentMethod' => $method, 'amount' => $total, 'createdBy' => $user['username'] ?? 'system']);
            $tx->prepare("INSERT INTO inventory_sales (id, institutionId, branchId, saleNo, customerName, studentId, paymentMethod, subtotal, discount, taxAmount, total, costTotal, status, ledgerEntryId, notes, createdBy, createdByName, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'completed', ?, ?, ?, ?, ?)")
                ->execute([$id, $instId, $branch, $no, $customerName ?: null, $studentId ?: null, $method, $subtotal, $manual, $tax, $total, round($cost, 2), $led['id'] ?? null, substr(trim((string)($body['notes'] ?? '')), 0, 500) ?: null, $user['id'] ?? null, $user['name'] ?? null, gmdate('c')]);
            return ['id' => $id, 'saleNo' => $no];
        });
    } catch (Throwable $e) {
        if ($claim) oxyfitCouponReleaseClaim($db, $user, $claim);
        throw $e;
    }
    if ($claim) oxyfitCouponFinalizeClaim($db, $claim, 'retail_sale', $sale['id']);
    logAudit('inventory', 'retail_sale_completed', 'inventory_sale', $sale['id'], "Retail sale {$sale['saleNo']} for {$total} at {$branch}.", ['after' => ['total' => $total, 'discount' => $manual, 'coupon' => $claim['code'] ?? null, 'lines' => count($lines)]], $user, $instId, $branch);
    return oxyfitInvSaleGet($db, $user, $sale['id']);
}

function oxyfitInvSaleGet(PDO $db, array $user, string $id): array {
    $instId = oxyfitInvInst($user);
    $stmt = $db->prepare("SELECT * FROM inventory_sales WHERE id = ? AND institutionId = ?");
    $stmt->execute([$id, $instId]);
    $s = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$s) throw new RuntimeException('Sale not found.');
    if (getBranchAccessError($user, $s['branchId'], $instId) !== null) throw new RuntimeException('403 Forbidden. Access denied for this branch.');
    $it = $db->prepare("SELECT * FROM inventory_sale_items WHERE saleId = ?");
    $it->execute([$id]);
    $s['items'] = $it->fetchAll(PDO::FETCH_ASSOC);
    return $s;
}

function oxyfitInvSaleVoid(PDO $db, array $user, string $id, string $reason): array {
    $instId = oxyfitInvInst($user);
    $reason = trim($reason);
    if ($reason === '') throw new InvalidArgumentException('Give a reason for voiding the sale.');
    $s = oxyfitInvSaleGet($db, $user, $id);
    if ($s['status'] !== 'completed') throw new InvalidArgumentException('Only completed sales can be voided.');
    dbRunInTransaction(function (PDO $tx) use ($instId, $s, $user, $reason) {
        $claim = $tx->prepare("UPDATE inventory_sales SET status = 'voided', voidReason = ?, voidedBy = ?, voidedAt = ? WHERE id = ? AND status = 'completed'");
        $claim->execute([$reason, $user['id'] ?? null, gmdate('c'), $s['id']]);
        if ($claim->rowCount() !== 1) throw new InvalidArgumentException('This sale was already voided.');
        foreach ($s['items'] as $i) {
            $prod = oxyfitInvProductLoad($tx, $instId, $i['productId']);
            oxyfitInvMove($tx, $instId, $s['branchId'], $prod, (float)$i['quantity'], 'sale_void', 'sale', $s['id'], $user, (float)$i['unitCost'], 'Voided: ' . $reason);
        }
        postLedgerEntry($tx, ['institutionId' => $instId, 'branchId' => $s['branchId'], 'entryType' => 'debit', 'category' => 'Retail Sales', 'sourceType' => 'retail_sale_void', 'sourceId' => $s['saleNo'], 'referenceKey' => "invsalevoid:{$s['id']}", 'description' => "Void of retail sale {$s['saleNo']}: {$reason}", 'partyName' => $s['customerName'] ?: 'Walk-in customer', 'paymentMethod' => $s['paymentMethod'], 'amount' => (float)$s['total'], 'createdBy' => $user['username'] ?? 'system']);
    });
    $red = $db->prepare("SELECT id FROM coupon_redemptions WHERE referenceType = 'retail_sale' AND referenceId = ? AND status = 'redeemed' LIMIT 1");
    $red->execute([$s['id']]);
    if ($rid = $red->fetchColumn()) {
        require_once __DIR__ . '/coupons.php';
        try { oxyfitCouponReverse($db, $user, (string)$rid, 'Retail sale voided.'); } catch (Throwable $e) { error_log('[POS void coupon] ' . $e->getMessage()); }
    }
    logAudit('inventory', 'retail_sale_voided', 'inventory_sale', $s['id'], "Voided retail sale {$s['saleNo']}: {$reason}", ['before' => ['status' => 'completed'], 'after' => ['status' => 'voided'], 'reason' => $reason], $user, $instId, $s['branchId']);
    return oxyfitInvSaleGet($db, $user, $s['id']);
}

function oxyfitInvSummary(PDO $db, array $user): array {
    $instId = oxyfitInvInst($user);
    $products = oxyfitInvProductList($db, $user, ['status' => 'active']);
    $allowed = getScopedBranchIds($user, $db);
    $bw = '';
    $bp = [];
    if ($allowed !== null) {
        $allowed = $allowed ?: ['__none__'];
        $bw = ' AND branchId IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
        $bp = $allowed;
    }
    $monthStart = date('Y-m-01');
    $s = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total), 0) AS revenue, COALESCE(SUM(costTotal), 0) AS cost FROM inventory_sales WHERE institutionId = ? AND status = 'completed' AND createdAt >= ?{$bw}");
    $s->execute(array_merge([$instId, $monthStart], $bp));
    $sales = $s->fetch(PDO::FETCH_ASSOC);
    $eq = $db->prepare("SELECT COUNT(*) FROM equipment_assets WHERE institutionId = ? AND status = 'active' AND nextMaintenanceAt IS NOT NULL AND nextMaintenanceAt <> '' AND nextMaintenanceAt <= ?{$bw}");
    $eq->execute(array_merge([$instId, date('Y-m-d', strtotime('+7 days'))], $bp));
    $low = $db->prepare("SELECT COUNT(*) FROM inventory_stock s JOIN inventory_products p ON p.id = s.productId WHERE s.institutionId = ? AND p.status = 'active' AND p.reorderLevel > 0 AND s.quantity <= p.reorderLevel" . str_replace('branchId', 's.branchId', $bw));
    $low->execute(array_merge([$instId], $bp));
    return [
        'activeProducts' => $products['total'], 'stockValue' => $products['stockValue'], 'lowStockCount' => (int)$low->fetchColumn(),
        'salesThisMonth' => (int)$sales['cnt'], 'salesRevenueThisMonth' => round((float)$sales['revenue'], 2), 'grossMarginThisMonth' => round((float)$sales['revenue'] - (float)$sales['cost'], 2),
        'maintenanceDueSoon' => (int)$eq->fetchColumn(),
    ];
}

// ---------------------------------------------------------------------------
// Equipment assets, allocation and maintenance
// ---------------------------------------------------------------------------

function oxyfitEquipLoad(PDO $db, array $user, string $id): array {
    $instId = oxyfitInvInst($user);
    $stmt = $db->prepare("SELECT * FROM equipment_assets WHERE institutionId = ? AND (id = ? OR assetCode = ?) LIMIT 1");
    $stmt->execute([$instId, $id, $id]);
    $a = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$a) throw new RuntimeException('Equipment not found.');
    if (getBranchAccessError($user, $a['branchId'], $instId) !== null) throw new RuntimeException('403 Forbidden. Access denied for this branch.');
    return $a;
}

function oxyfitEquipSave(PDO $db, array $user, array $body): array {
    $instId = oxyfitInvInst($user);
    $id = trim((string)($body['id'] ?? ''));
    $ex = $id !== '' ? oxyfitEquipLoad($db, $user, $id) : null;
    $name = trim((string)($body['name'] ?? ($ex['name'] ?? '')));
    if ($name === '') throw new InvalidArgumentException('Equipment name is required.');
    $branch = $ex ? $ex['branchId'] : oxyfitInvBranch($db, $user, $body['branchId'] ?? '');
    $cond = strtolower(trim((string)($body['conditionStatus'] ?? ($ex['conditionStatus'] ?? 'good'))));
    if (!in_array($cond, OXYFIT_EQUIP_CONDITIONS, true)) throw new InvalidArgumentException('Choose a valid condition.');
    $qty = (int)($body['quantity'] ?? ($ex['quantity'] ?? 1));
    if ($qty < 1 || $qty > 10000) throw new InvalidArgumentException('Quantity must be between 1 and 10000.');
    $interval = (int)($body['maintenanceIntervalDays'] ?? ($ex['maintenanceIntervalDays'] ?? 0));
    if ($interval < 0 || $interval > 3650) throw new InvalidArgumentException('Maintenance interval must be 0 to 3650 days.');
    foreach (['purchaseDate', 'warrantyUntil', 'nextMaintenanceAt'] as $d) {
        $v = trim((string)($body[$d] ?? ($ex[$d] ?? '')));
        if ($v !== '' && !oxyfitIsValidYmdDate($v)) throw new InvalidArgumentException("Invalid date for {$d}.");
    }
    $vendorId = trim((string)($body['vendorId'] ?? ($ex['vendorId'] ?? '')));
    if ($vendorId !== '') {
        $v = $db->prepare("SELECT COUNT(*) FROM vendors WHERE id = ? AND institutionId = ?");
        $v->execute([$vendorId, $instId]);
        if ((int)$v->fetchColumn() === 0) throw new InvalidArgumentException('Supplier not found.');
    }
    $code = trim((string)($body['assetCode'] ?? ($ex['assetCode'] ?? '')));
    if ($code === '') $code = 'EQ-' . strtoupper(bin2hex(random_bytes(3)));
    $dup = $db->prepare("SELECT id FROM equipment_assets WHERE institutionId = ? AND assetCode = ? AND id <> ?");
    $dup->execute([$instId, $code, $ex['id'] ?? '']);
    if ($dup->fetchColumn()) throw new InvalidArgumentException("Asset code {$code} is already in use.");
    $purchaseDate = trim((string)($body['purchaseDate'] ?? ($ex['purchaseDate'] ?? '')));
    $next = trim((string)($body['nextMaintenanceAt'] ?? ($ex['nextMaintenanceAt'] ?? '')));
    if ($next === '' && $interval > 0) $next = date('Y-m-d', strtotime(($purchaseDate ?: date('Y-m-d')) . " +{$interval} days"));
    $fields = [
        'name' => $name, 'category' => substr(trim((string)($body['category'] ?? ($ex['category'] ?? 'General'))), 0, 60) ?: 'General', 'assetCode' => $code,
        'quantity' => $qty, 'conditionStatus' => $cond, 'notes' => substr(trim((string)($body['notes'] ?? ($ex['notes'] ?? ''))), 0, 2000) ?: null,
        'serialNo' => substr(trim((string)($body['serialNo'] ?? ($ex['serialNo'] ?? ''))), 0, 120) ?: null,
        'location' => substr(trim((string)($body['location'] ?? ($ex['location'] ?? ''))), 0, 120) ?: null,
        'vendorId' => $vendorId ?: null, 'purchaseDate' => $purchaseDate ?: null,
        'purchaseCost' => oxyfitInvMoney($body['purchaseCost'] ?? ($ex['purchaseCost'] ?? 0), 'Purchase cost'),
        'warrantyUntil' => trim((string)($body['warrantyUntil'] ?? ($ex['warrantyUntil'] ?? ''))) ?: null,
        'maintenanceIntervalDays' => $interval, 'nextMaintenanceAt' => $next ?: null,
    ];
    $now = gmdate('c');
    if ($ex) {
        $sets = implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($fields)));
        $db->prepare("UPDATE equipment_assets SET {$sets}, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute(array_merge(array_values($fields), [$now, $ex['id'], $instId]));
        logAudit('equipment', 'equipment_updated', 'equipment', $ex['id'], "Updated equipment {$name} ({$code}).", ['before' => array_intersect_key($ex, $fields), 'after' => $fields], $user, $instId, $branch);
        return oxyfitEquipLoad($db, $user, $ex['id']);
    }
    $newId = generateUuid('eqp');
    $cols = array_merge(['id', 'institutionId', 'branchId', 'status', 'createdBy', 'createdAt', 'updatedAt'], array_keys($fields));
    $db->prepare("INSERT INTO equipment_assets (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")
        ->execute(array_merge([$newId, $instId, $branch, 'active', $user['id'] ?? null, $now, $now], array_values($fields)));
    logAudit('equipment', 'equipment_created', 'equipment', $newId, "Registered equipment {$name} ({$code}) at {$branch}.", ['after' => $fields], $user, $instId, $branch);
    return oxyfitEquipLoad($db, $user, $newId);
}

function oxyfitEquipList(PDO $db, array $user, array $f): array {
    $instId = oxyfitInvInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    $allowed = getScopedBranchIds($user, $db);
    if ($allowed !== null) {
        $allowed = $allowed ?: ['__none__'];
        $where[] = 'branchId IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
        $params = array_merge($params, $allowed);
    }
    if (!empty($f['branchId']) && $f['branchId'] !== 'all') { $where[] = 'branchId = ?'; $params[] = (string)$f['branchId']; }
    $status = (string)($f['status'] ?? 'active');
    if (in_array($status, ['active', 'retired'], true)) { $where[] = 'status = ?'; $params[] = $status; }
    if (!empty($f['condition'])) { $where[] = 'conditionStatus = ?'; $params[] = (string)$f['condition']; }
    if (!empty($f['due'])) { $where[] = "nextMaintenanceAt IS NOT NULL AND nextMaintenanceAt <> '' AND nextMaintenanceAt <= ?"; $params[] = date('Y-m-d', strtotime('+7 days')); }
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        $where[] = '(name LIKE ? OR assetCode LIKE ? OR serialNo LIKE ? OR category LIKE ?)';
        array_push($params, $like, $like, $like, $like);
    }
    $stmt = $db->prepare("SELECT * FROM equipment_assets WHERE " . implode(' AND ', $where) . " ORDER BY name ASC LIMIT 500");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $today = date('Y-m-d');
    foreach ($rows as &$r) {
        $nm = (string)($r['nextMaintenanceAt'] ?? '');
        $r['maintenanceState'] = $nm === '' ? 'none' : ($nm < $today ? 'overdue' : ($nm <= date('Y-m-d', strtotime('+7 days')) ? 'due_soon' : 'scheduled'));
    }
    return ['equipment' => $rows, 'total' => count($rows)];
}

function oxyfitEquipAllocate(PDO $db, array $user, string $id, array $body): array {
    $instId = oxyfitInvInst($user);
    $a = oxyfitEquipLoad($db, $user, $id);
    if ($a['status'] !== 'active') throw new InvalidArgumentException('Retired equipment cannot be moved.');
    $toBranch = trim((string)($body['toBranchId'] ?? '')) !== '' ? oxyfitInvBranch($db, $user, $body['toBranchId']) : $a['branchId'];
    $toLocation = substr(trim((string)($body['toLocation'] ?? '')), 0, 120);
    if ($toBranch === $a['branchId'] && $toLocation === (string)($a['location'] ?? '')) throw new InvalidArgumentException('Choose a different branch or location.');
    $now = gmdate('c');
    dbRunInTransaction(function (PDO $tx) use ($a, $toBranch, $toLocation, $instId, $user, $body, $now) {
        $tx->prepare("UPDATE equipment_assets SET branchId = ?, location = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([$toBranch, $toLocation ?: null, $now, $a['id'], $instId]);
        $tx->prepare("INSERT INTO equipment_allocations (id, institutionId, assetId, fromBranchId, toBranchId, fromLocation, toLocation, note, actorId, actorName, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('eqa'), $instId, $a['id'], $a['branchId'], $toBranch, $a['location'] ?? null, $toLocation ?: null, substr(trim((string)($body['note'] ?? '')), 0, 500) ?: null, $user['id'] ?? null, $user['name'] ?? null, $now]);
    });
    logAudit('equipment', 'equipment_allocated', 'equipment', $a['id'], "Moved {$a['name']} ({$a['assetCode']}) to {$toBranch}" . ($toLocation !== '' ? " / {$toLocation}" : '') . '.', ['before' => ['branchId' => $a['branchId'], 'location' => $a['location'] ?? null], 'after' => ['branchId' => $toBranch, 'location' => $toLocation ?: null]], $user, $instId, $toBranch);
    return oxyfitEquipLoad($db, $user, $a['id']);
}

function oxyfitEquipRetire(PDO $db, array $user, string $id, string $reason): array {
    $instId = oxyfitInvInst($user);
    $a = oxyfitEquipLoad($db, $user, $id);
    if (trim($reason) === '') throw new InvalidArgumentException('Give a reason for retiring the equipment.');
    $db->prepare("UPDATE equipment_assets SET status = 'retired', notes = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
        ->execute([trim(((string)($a['notes'] ?? '')) . "\nRetired " . date('Y-m-d') . ': ' . trim($reason)), gmdate('c'), $a['id'], $instId]);
    logAudit('equipment', 'equipment_retired', 'equipment', $a['id'], "Retired {$a['name']} ({$a['assetCode']}): {$reason}", ['before' => ['status' => $a['status']], 'after' => ['status' => 'retired']], $user, $instId, $a['branchId']);
    return oxyfitEquipLoad($db, $user, $a['id']);
}

function oxyfitEquipMaintenanceSchedule(PDO $db, array $user, string $assetId, array $body): array {
    $instId = oxyfitInvInst($user);
    $a = oxyfitEquipLoad($db, $user, $assetId);
    $type = (string)($body['maintenanceType'] ?? 'preventive');
    if (!in_array($type, ['preventive', 'repair', 'inspection'], true)) throw new InvalidArgumentException('Choose a valid maintenance type.');
    $date = trim((string)($body['scheduledFor'] ?? ''));
    if (!oxyfitIsValidYmdDate($date)) throw new InvalidArgumentException('Choose the scheduled date.');
    $id = generateUuid('mnt');
    $now = gmdate('c');
    $db->prepare("INSERT INTO equipment_maintenance (id, institutionId, branchId, assetId, maintenanceType, scheduledFor, status, vendorId, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?, ?, ?, ?, ?)")
        ->execute([$id, $instId, $a['branchId'], $a['id'], $type, $date, trim((string)($body['vendorId'] ?? '')) ?: null, substr(trim((string)($body['notes'] ?? '')), 0, 1000) ?: null, $user['id'] ?? null, $now, $now]);
    if (empty($a['nextMaintenanceAt']) || $date < $a['nextMaintenanceAt']) {
        $db->prepare("UPDATE equipment_assets SET nextMaintenanceAt = ?, updatedAt = ? WHERE id = ?")->execute([$date, $now, $a['id']]);
    }
    if ($type === 'repair' && $a['conditionStatus'] !== 'out_of_service') {
        $db->prepare("UPDATE equipment_assets SET conditionStatus = 'needs_repair', updatedAt = ? WHERE id = ?")->execute([$now, $a['id']]);
    }
    logAudit('equipment', 'maintenance_scheduled', 'equipment', $a['id'], "Scheduled {$type} maintenance for {$a['name']} on {$date}.", ['maintenanceId' => $id], $user, $instId, $a['branchId']);
    return ['id' => $id];
}

function oxyfitEquipMaintenanceComplete(PDO $db, array $user, string $maintenanceId, array $body): array {
    $instId = oxyfitInvInst($user);
    $stmt = $db->prepare("SELECT * FROM equipment_maintenance WHERE id = ? AND institutionId = ?");
    $stmt->execute([$maintenanceId, $instId]);
    $m = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$m) throw new RuntimeException('Maintenance record not found.');
    $a = oxyfitEquipLoad($db, $user, $m['assetId']);
    if ($m['status'] !== 'scheduled') throw new InvalidArgumentException('This maintenance is already closed.');
    $cost = oxyfitInvMoney($body['cost'] ?? 0, 'Cost');
    $cond = strtolower(trim((string)($body['conditionStatus'] ?? 'good')));
    if (!in_array($cond, OXYFIT_EQUIP_CONDITIONS, true)) throw new InvalidArgumentException('Choose a valid condition.');
    $today = date('Y-m-d');
    $now = gmdate('c');
    $interval = (int)($a['maintenanceIntervalDays'] ?? 0);
    $next = $interval > 0 ? date('Y-m-d', strtotime("{$today} +{$interval} days")) : null;
    dbRunInTransaction(function (PDO $tx) use ($m, $a, $cost, $cond, $body, $user, $now, $next, $instId) {
        $claim = $tx->prepare("UPDATE equipment_maintenance SET status = 'completed', completedAt = ?, cost = ?, performedBy = ?, notes = ?, updatedAt = ? WHERE id = ? AND status = 'scheduled'");
        $claim->execute([$now, $cost, substr(trim((string)($body['performedBy'] ?? '')), 0, 160) ?: null, trim(((string)($m['notes'] ?? '')) . "\n" . trim((string)($body['notes'] ?? ''))) ?: null, $now, $m['id']]);
        if ($claim->rowCount() !== 1) throw new InvalidArgumentException('This maintenance is already closed.');
        $pending = $tx->prepare("SELECT MIN(scheduledFor) FROM equipment_maintenance WHERE assetId = ? AND status = 'scheduled'");
        $pending->execute([$a['id']]);
        $nextPending = $pending->fetchColumn() ?: null;
        $nextDue = $nextPending && (!$next || $nextPending < $next) ? $nextPending : $next;
        $tx->prepare("UPDATE equipment_assets SET lastMaintenanceAt = ?, nextMaintenanceAt = ?, conditionStatus = ?, updatedAt = ? WHERE id = ?")->execute([$now, $nextDue, $cond, $now, $a['id']]);
        if ($cost > 0 && !empty($body['recordExpense'])) {
            recordExpenseTransaction(['institutionId' => $instId, 'branchId' => $a['branchId'], 'amount' => $cost, 'category' => 'Equipment Maintenance', 'vendorId' => $m['vendorId'] ?: null, 'vendor' => trim((string)($body['performedBy'] ?? '')) ?: 'Maintenance', 'description' => "Maintenance of {$a['name']} ({$a['assetCode']})"], $user);
        }
    });
    logAudit('equipment', 'maintenance_completed', 'equipment', $a['id'], "Completed {$m['maintenanceType']} maintenance for {$a['name']} (cost {$cost}).", ['before' => ['conditionStatus' => $a['conditionStatus']], 'after' => ['conditionStatus' => $cond, 'nextMaintenanceAt' => $next]], $user, $instId, $a['branchId']);
    return oxyfitEquipLoad($db, $user, $a['id']);
}

function oxyfitEquipHistory(PDO $db, array $user, string $assetId): array {
    $a = oxyfitEquipLoad($db, $user, $assetId);
    $m = $db->prepare("SELECT * FROM equipment_maintenance WHERE assetId = ? ORDER BY COALESCE(completedAt, scheduledFor) DESC");
    $m->execute([$a['id']]);
    $al = $db->prepare("SELECT * FROM equipment_allocations WHERE assetId = ? ORDER BY createdAt DESC");
    $al->execute([$a['id']]);
    return ['equipment' => $a, 'maintenance' => $m->fetchAll(PDO::FETCH_ASSOC), 'allocations' => $al->fetchAll(PDO::FETCH_ASSOC)];
}
