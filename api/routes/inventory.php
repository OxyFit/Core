<?php
/**
 * Inventory, retail (POS) and equipment routes. RBAC: module "inventory" for stock and
 * sales, module "equipment" for assets and maintenance. Suppliers reuse /api/vendors.
 */

require_once __DIR__ . '/../../includes/services/inventory.php';

function handleInventoryRoutes($path, $method) {
    if (strpos($path, '/inventory') !== 0 && strpos($path, '/equipment') !== 0) return;
    $db = getDB();
    if (!$db) return;
    oxyfitMessagingJsonErrors(function () use ($db, $path, $method) {
        oxyfitInventoryDispatch($db, $path, $method);
    });
}

function oxyfitInventoryDispatch(PDO $db, string $path, string $method): void {
    $body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? getJsonBody() : [];

    if ($path === '/inventory/summary' && $method === 'GET') {
        $user = requirePermission('inventory', 'view');
        jsonResponse(['success' => true, 'summary' => oxyfitInvSummary($db, $user)]);
    }
    if ($path === '/inventory/products') {
        if ($method === 'GET') {
            $user = requirePermission('inventory', 'view');
            $list = oxyfitInvProductList($db, $user, $_GET);
            if (isset($_GET['page'])) {
                // Stock value and low-stock counts stay organisation-wide; only the rows are paged.
                require_once __DIR__ . '/../../includes/pagination.php';
                $p = oxyfitListParams($_GET, ['name' => 'name'], 'name', 'asc');
                $list['pagination'] = oxyfitListMeta($p, count($list['products']));
                $list['products'] = array_slice($list['products'], ($p['page'] - 1) * $p['pageSize'], $p['pageSize']);
            }
            jsonResponse(['success' => true] + $list);
        }
        if ($method === 'POST') {
            $user = requirePermission('inventory', 'create');
            jsonResponse(['success' => true, 'product' => oxyfitInvProductSave($db, $user, array_diff_key($body, ['id' => 1]))], 201);
        }
    }
    if (preg_match('#^/inventory/products/([A-Za-z0-9_.-]+)$#', $path, $m)) {
        if ($method === 'GET') {
            $user = requirePermission('inventory', 'view');
            jsonResponse(['success' => true] + oxyfitInvProductStock($db, $user, $m[1]));
        }
        if ($method === 'PUT') {
            $user = requirePermission('inventory', 'edit');
            unset($body['openingStock']);
            jsonResponse(['success' => true, 'product' => oxyfitInvProductSave($db, $user, ['id' => $m[1]] + $body)]);
        }
    }
    if ($path === '/inventory/adjustments' && $method === 'POST') {
        $user = requirePermission('inventory', 'edit');
        jsonResponse(['success' => true] + oxyfitInvAdjust($db, $user, $body));
    }
    if ($path === '/inventory/movements' && $method === 'GET') {
        $user = requirePermission('inventory', 'view');
        jsonResponse(['success' => true] + oxyfitInvMovements($db, $user, $_GET));
    }
    if ($path === '/inventory/purchases') {
        if ($method === 'GET') {
            $user = requirePermission('inventory', 'view');
            $res = oxyfitInvList($db, $user, 'inventory_purchases', 'branchId', $_GET, 'purchaseDate DESC, createdAt DESC');
            jsonResponse(['success' => true, 'purchases' => $res['rows'], 'total' => $res['total'], 'page' => $res['page'], 'limit' => $res['limit']]);
        }
        if ($method === 'POST') {
            $user = requirePermission('inventory', 'create');
            jsonResponse(['success' => true, 'purchase' => oxyfitInvPurchaseCreate($db, $user, $body)], 201);
        }
    }
    if (preg_match('#^/inventory/purchases/([A-Za-z0-9_.-]+)$#', $path, $m) && $method === 'GET') {
        $user = requirePermission('inventory', 'view');
        jsonResponse(['success' => true, 'purchase' => oxyfitInvPurchaseGet($db, $user, $m[1])]);
    }
    if (preg_match('#^/inventory/purchases/([A-Za-z0-9_.-]+)/cancel$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('inventory', 'manage');
        jsonResponse(['success' => true, 'purchase' => oxyfitInvPurchaseCancel($db, $user, $m[1], (string)($body['reason'] ?? ''))]);
    }
    if ($path === '/inventory/transfers') {
        if ($method === 'GET') {
            $user = requirePermission('inventory', 'view');
            $res = oxyfitInvList($db, $user, 'inventory_transfers', 'fromBranchId', $_GET, 'createdAt DESC');
            foreach ($res['rows'] as &$r) { $r['items'] = json_decode((string)$r['itemsJson'], true) ?: []; unset($r['itemsJson']); }
            jsonResponse(['success' => true, 'transfers' => $res['rows'], 'total' => $res['total'], 'page' => $res['page'], 'limit' => $res['limit']]);
        }
        if ($method === 'POST') {
            $user = requirePermission('inventory', 'edit');
            jsonResponse(['success' => true, 'transfer' => oxyfitInvTransferCreate($db, $user, $body)], 201);
        }
    }
    if ($path === '/inventory/sales') {
        if ($method === 'GET') {
            $user = requirePermission('inventory', 'view');
            $res = oxyfitInvList($db, $user, 'inventory_sales', 'branchId', $_GET, 'createdAt DESC');
            jsonResponse(['success' => true, 'sales' => $res['rows'], 'total' => $res['total'], 'page' => $res['page'], 'limit' => $res['limit']]);
        }
        if ($method === 'POST') {
            $user = requirePermission('inventory', 'create');
            jsonResponse(['success' => true, 'sale' => oxyfitInvSaleCreate($db, $user, $body)], 201);
        }
    }
    if (preg_match('#^/inventory/sales/([A-Za-z0-9_.-]+)$#', $path, $m) && $method === 'GET') {
        $user = requirePermission('inventory', 'view');
        jsonResponse(['success' => true, 'sale' => oxyfitInvSaleGet($db, $user, $m[1])]);
    }
    if (preg_match('#^/inventory/sales/([A-Za-z0-9_.-]+)/void$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('inventory', 'manage');
        jsonResponse(['success' => true, 'sale' => oxyfitInvSaleVoid($db, $user, $m[1], (string)($body['reason'] ?? ''))]);
    }

    if ($path === '/equipment') {
        if ($method === 'GET') {
            $user = requirePermission('equipment', 'view');
            jsonResponse(['success' => true] + oxyfitEquipList($db, $user, $_GET));
        }
        if ($method === 'POST') {
            $user = requirePermission('equipment', 'create');
            jsonResponse(['success' => true, 'equipment' => oxyfitEquipSave($db, $user, array_diff_key($body, ['id' => 1]))], 201);
        }
    }
    if (preg_match('#^/equipment/([A-Za-z0-9_.-]+)$#', $path, $m)) {
        if ($method === 'GET') {
            $user = requirePermission('equipment', 'view');
            jsonResponse(['success' => true] + oxyfitEquipHistory($db, $user, $m[1]));
        }
        if ($method === 'PUT') {
            $user = requirePermission('equipment', 'edit');
            jsonResponse(['success' => true, 'equipment' => oxyfitEquipSave($db, $user, ['id' => $m[1]] + $body)]);
        }
    }
    if (preg_match('#^/equipment/([A-Za-z0-9_.-]+)/allocate$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('equipment', 'edit');
        jsonResponse(['success' => true, 'equipment' => oxyfitEquipAllocate($db, $user, $m[1], $body)]);
    }
    if (preg_match('#^/equipment/([A-Za-z0-9_.-]+)/retire$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('equipment', 'manage');
        jsonResponse(['success' => true, 'equipment' => oxyfitEquipRetire($db, $user, $m[1], (string)($body['reason'] ?? ''))]);
    }
    if (preg_match('#^/equipment/([A-Za-z0-9_.-]+)/maintenance$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('equipment', 'edit');
        jsonResponse(['success' => true] + oxyfitEquipMaintenanceSchedule($db, $user, $m[1], $body), 201);
    }
    if (preg_match('#^/equipment/maintenance/([A-Za-z0-9_.-]+)/complete$#', $path, $m) && $method === 'POST') {
        $user = requirePermission('equipment', 'edit');
        jsonResponse(['success' => true, 'equipment' => oxyfitEquipMaintenanceComplete($db, $user, $m[1], $body)]);
    }
}
