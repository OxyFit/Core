<?php
/**
 * Customer invoices: concurrency-safe numbering per tenant/legal entity, server-side
 * line math, immutable issued invoices, partial payments, credit notes/adjustments
 * recorded separately, authorised cancellation, branded PDF and audited email delivery.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/smtp.php';
require_once __DIR__ . '/tax.php';

function oxyfitInvoiceCan(array $user, string $action = 'view'): bool {
    if (isRootUser($user) || isTenantAdmin($user)) return true;
    $role = normalizeRoleKey($user['role'] ?? '');
    if ($role === 'global_manager') return true;
    // Customer invoicing is a dedicated granular module; legacy 'financials' grants never imply it.
    return hasPermission($user, 'customer_invoices', $action);
}

function oxyfitInvoiceScope(array $user, string $alias, array &$params): string {
    $p = $alias !== '' ? $alias . '.' : '';
    $clauses = ["{$p}institutionId = ?"];
    $params[] = (string)($user['institutionId'] ?? 'inst_default');
    if (!isRootUser($user) && !isTenantAdmin($user)) {
        $role = normalizeRoleKey($user['role'] ?? '');
        if ($role !== 'global_manager') {
            $scoped = getScopedBranchIds($user);
            if (is_array($scoped)) {
                $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                if (empty($clean)) return implode(' AND ', $clauses) . ' AND 1=0';
                $clauses[] = "{$p}branchId IN (" . implode(',', array_fill(0, count($clean), '?')) . ')';
                foreach ($clean as $b) $params[] = $b;
            }
        }
    }
    return implode(' AND ', $clauses);
}

function oxyfitIsTransientTxError(Throwable $e): bool {
    if ($e instanceof PDOException) {
        $info = $e->errorInfo ?? [];
        // MySQL deadlock (1213) / lock wait timeout (1205), serialization failure, SQLite busy.
        if (in_array((string)($info[1] ?? ''), ['1213', '1205'], true) || (string)($info[0] ?? '') === '40001') return true;
        if (stripos($e->getMessage(), 'database is locked') !== false) return true;
    }
    return $e instanceof RuntimeException && $e->getMessage() === 'Invoice sequence contention; retry.';
}

function oxyfitInvoiceNextNo(PDO $db, string $institutionId, string $legalEntityId = 'default', string $prefix = 'INV'): string {
    $legalEntityId = trim($legalEntityId) ?: 'default';
    $prefix = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $prefix)) ?: 'INV';
    $cfgKey = "invoice_sequence_{$legalEntityId}_{$prefix}";
    $resetPolicy = 'yearly';
    $fiscalStartMonth = 4;
    try {
        $st = $db->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
        $st->execute([$cfgKey]);
        $cfg = json_decode((string)$st->fetchColumn(), true);
        if (is_array($cfg)) {
            if (!empty($cfg['prefix'])) $prefix = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string)$cfg['prefix'])) ?: $prefix;
            if (in_array(($cfg['resetPolicy'] ?? ''), ['never', 'yearly', 'monthly', 'financial_year'], true)) $resetPolicy = $cfg['resetPolicy'];
        }
    } catch (Throwable $e) {}
    $nowTs = time();
    $year = date('Y', $nowTs);
    if ($resetPolicy === 'never') $periodKey = 'ALL';
    elseif ($resetPolicy === 'monthly') $periodKey = date('Y-m', $nowTs);
    elseif ($resetPolicy === 'financial_year') {
        $m = (int)date('n', $nowTs);
        $fyStart = $m >= $fiscalStartMonth ? (int)$year : (int)$year - 1;
        $periodKey = 'FY' . $fyStart . '-' . substr((string)($fyStart + 1), -2);
    } else $periodKey = $year;
    $seriesKey = "{$prefix}-{$periodKey}";
    $now = gmdate('c');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sel = $db->prepare("SELECT id, nextNumber FROM ent_invoice_sequences WHERE institutionId = ? AND legalEntityId = ? AND seriesKey = ? LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $sel->execute([$institutionId, $legalEntityId, $seriesKey]);
        $seq = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$seq) {
            try {
                $db->prepare("INSERT INTO ent_invoice_sequences (id, institutionId, legalEntityId, seriesKey, prefix, nextNumber, fiscalYear, resetPolicy, updatedAt) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)")
                    ->execute([generateUuid('seq'), $institutionId, $legalEntityId, $seriesKey, $prefix, $periodKey, $resetPolicy, $now]);
            } catch (PDOException $e) {
                // Another request created the series first; a deadlock or lock timeout must surface for retry.
                if ((string)($e->errorInfo[0] ?? $e->getCode()) !== '23000') throw $e;
            }
            $sel->execute([$institutionId, $legalEntityId, $seriesKey]);
            $seq = $sel->fetch(PDO::FETCH_ASSOC);
        }
        if (!$seq) throw new RuntimeException('Unable to allocate invoice sequence.');
        $num = max(1, (int)$seq['nextNumber']);
        $upd = $db->prepare("UPDATE ent_invoice_sequences SET nextNumber = ?, updatedAt = ? WHERE id = ? AND nextNumber = ?");
        $upd->execute([$num + 1, $now, $seq['id'], $num]);
        if ($upd->rowCount() === 0) throw new RuntimeException('Invoice sequence contention; retry.');
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $numStr = str_pad((string)$num, 5, '0', STR_PAD_LEFT);
    // Non-default legal entities include an entity token so invoice numbers remain unique per tenant.
    $entityToken = '';
    if (strtolower($legalEntityId) !== 'default') {
        $entityToken = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $legalEntityId));
        $entityToken = substr($entityToken ?: 'ENTITY', 0, 20) . '-';
    }
    return $resetPolicy === 'never' ? "{$prefix}-{$entityToken}{$numStr}" : "{$prefix}-{$entityToken}{$periodKey}-{$numStr}";
}

function oxyfitInvoiceRecalcEffective(PDO $db, string $invoiceId, string $institutionId): array {
    $invSt = $db->prepare("SELECT * FROM customer_invoices WHERE id = ? AND institutionId = ? LIMIT 1");
    $invSt->execute([$invoiceId, $institutionId]);
    $inv = $invSt->fetch(PDO::FETCH_ASSOC);
    if (!$inv) throw new InvalidArgumentException('Invoice not found.');
    $adjSt = $db->prepare("SELECT COALESCE(SUM(CASE WHEN adjustmentType = 'credit_note' THEN -amount ELSE amount END), 0) AS net FROM customer_invoice_adjustments WHERE invoiceId = ? AND institutionId = ? AND status = 'approved'");
    $adjSt->execute([$invoiceId, $institutionId]);
    $netAdj = round((float)$adjSt->fetchColumn(), 2);
    $paySt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM customer_invoice_payments WHERE invoiceId = ? AND institutionId = ? AND status = 'recorded'");
    $paySt->execute([$invoiceId, $institutionId]);
    $paid = round((float)$paySt->fetchColumn(), 2);
    $effectiveTotal = round(max(0, (float)$inv['total'] + $netAdj), 2);
    $balance = round(max(0, $effectiveTotal - $paid), 2);
    if ($inv['status'] === 'cancelled') $balance = 0.0;
    $paymentStatus = $inv['status'] === 'cancelled' ? 'cancelled' : ($balance <= 0.009 ? 'paid' : ($paid > 0.009 ? 'partial' : 'unpaid'));
    $db->prepare("UPDATE customer_invoices SET paidAmount = ?, balance = ?, paymentStatus = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
        ->execute([$paid, $balance, $paymentStatus, gmdate('c'), $invoiceId, $institutionId]);
    return ['effectiveTotal' => $effectiveTotal, 'paid' => $paid, 'balance' => $balance, 'paymentStatus' => $paymentStatus, 'netAdjustments' => $netAdj];
}

function oxyfitInvoiceCreate(PDO $db, array $body, array $user): array {
    if (!oxyfitInvoiceCan($user, 'create')) throw new RuntimeException('403 Forbidden. Missing permission to create customer invoices.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $customerName = trim((string)($body['customerName'] ?? ''));
    $customerId = trim((string)($body['customerId'] ?? ($body['studentId'] ?? '')));
    if ($customerName === '' && $customerId !== '') {
        $st = $db->prepare("SELECT name, email, phone, address FROM students WHERE institutionId = ? AND (id = ? OR studentId = ?) LIMIT 1");
        $st->execute([$instId, $customerId, $customerId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if ($c) {
            $customerName = (string)$c['name'];
            if (empty($body['customerEmail'])) $body['customerEmail'] = $c['email'] ?? '';
            if (empty($body['customerPhone'])) $body['customerPhone'] = $c['phone'] ?? '';
            if (empty($body['billingAddress'])) $body['billingAddress'] = $c['address'] ?? '';
        }
    }
    if ($customerName === '') throw new InvalidArgumentException('Customer name is required.');
    $items = is_array($body['items'] ?? null) ? $body['items'] : [];
    if (empty($items)) throw new InvalidArgumentException('At least one invoice line item is required.');
    if (count($items) > 200) throw new InvalidArgumentException('Invoice cannot contain more than 200 line items.');
    $couponClaim = null;
    if (trim((string)($body['couponCode'] ?? '')) !== '') {
        require_once __DIR__ . '/coupons.php';
        $bases = [];
        foreach ($items as $k => $it) {
            if (!is_array($it)) continue;
            $gross = (float)($it['quantity'] ?? 1) * (float)($it['rate'] ?? ($it['unitRate'] ?? 0));
            $d = isset($it['discountAmount']) && is_numeric($it['discountAmount']) ? (float)$it['discountAmount'] : $gross * (float)($it['discountPct'] ?? 0) / 100;
            $bases[$k] = max(0.0, round($gross - $d, 2));
        }
        $couponClaim = oxyfitCouponClaim($db, $user, (string)$body['couponCode'], [
            'amount' => array_sum($bases), 'branchId' => (string)($body['branchId'] ?? ($user['branchId'] ?? 'HQ')),
            'appliesTo' => (string)($body['couponScope'] ?? 'any'), 'customerId' => $customerId, 'customerName' => $customerName,
        ]);
        foreach (oxyfitCouponDistribute($bases, $couponClaim['discountAmount']) as $k => $extra) {
            $gross = (float)($items[$k]['quantity'] ?? 1) * (float)($items[$k]['rate'] ?? ($items[$k]['unitRate'] ?? 0));
            $items[$k]['discountAmount'] = round($gross - $bases[$k] + $extra, 2);
        }
        $body['notes'] = trim((string)($body['notes'] ?? '') . "\nCoupon {$couponClaim['code']} applied: discount " . number_format($couponClaim['discountAmount'], 2) . '.');
    }
    try {
        $inv = oxyfitInvoiceCreateInner($db, $body, $user, $items, $instId, $customerId, $customerName);
    } catch (Throwable $e) {
        if ($couponClaim) oxyfitCouponReleaseClaim($db, $user, $couponClaim);
        throw $e;
    }
    if ($couponClaim) oxyfitCouponFinalizeClaim($db, $couponClaim, 'customer_invoice', (string)$inv['id']);
    return $inv;
}

function oxyfitInvoiceCreateInner(PDO $db, array $body, array $user, array $items, string $instId, string $customerId, string $customerName): array {
    $priceMode = strtolower(trim((string)($body['priceMode'] ?? 'exclusive')));
    if (!in_array($priceMode, ['exclusive', 'inclusive'], true)) throw new InvalidArgumentException('Price mode must be exclusive or inclusive of tax.');
    $subtotal = 0.0; $discountAmountTotal = 0.0; $taxTotal = 0.0;
    $clean = [];
    $order = 1;
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $desc = trim((string)($it['description'] ?? ''));
        if ($desc === '') throw new InvalidArgumentException("Line {$order}: description is required.");
        $qty = (float)($it['quantity'] ?? 1);
        if (!is_finite($qty) || $qty <= 0 || $qty > 100000) throw new InvalidArgumentException("Line {$order}: quantity must be greater than zero.");
        $rate = round((float)($it['rate'] ?? ($it['unitRate'] ?? 0)), 2);
        if (!is_finite($rate) || $rate < 0) throw new InvalidArgumentException("Line {$order}: rate cannot be negative.");
        $discPct = (float)($it['discountPct'] ?? 0);
        if (!is_finite($discPct) || $discPct < 0 || $discPct > 100) throw new InvalidArgumentException("Line {$order}: discount % must be 0-100.");
        $discAmt = round($qty * $rate * $discPct / 100, 2);
        if (isset($it['discountAmount']) && is_numeric($it['discountAmount'])) {
            $discAmt = round((float)$it['discountAmount'], 2);
        }
        $base = round($qty * $rate - $discAmt, 2);
        if ($base < 0) throw new InvalidArgumentException("Line {$order}: discount cannot exceed line amount.");
        $taxRate = (float)($it['taxRate'] ?? ($body['taxRate'] ?? 0));
        if (!is_finite($taxRate) || $taxRate < 0 || $taxRate > 100) throw new InvalidArgumentException("Line {$order}: tax rate must be 0-100.");
        if ($priceMode === 'inclusive') {
            // Rates already include tax: back the tax out of the discounted amount.
            $taxAmt = round($base * $taxRate / (100 + $taxRate), 2);
            $lineTotal = $base;
            $subtotal += round($base - $taxAmt + $discAmt, 2);
        } else {
            $taxAmt = round($base * $taxRate / 100, 2);
            $lineTotal = round($base + $taxAmt, 2);
            $subtotal += round($qty * $rate, 2);
        }
        $discountAmountTotal += $discAmt;
        $taxTotal += $taxAmt;
        $clean[] = [
            'itemType' => substr(trim((string)($it['itemType'] ?? 'service')) ?: 'service', 0, 40),
            'description' => substr($desc, 0, 240),
            'hsnSac' => substr(trim((string)($it['hsnSac'] ?? '')), 0, 30) ?: null,
            'quantity' => round($qty, 3), 'unit' => substr(trim((string)($it['unit'] ?? '')), 0, 30) ?: null,
            'rate' => $rate, 'discountPct' => round($discPct, 2), 'discountAmount' => $discAmt,
            'taxRate' => $taxRate, 'taxAmount' => $taxAmt, 'lineTotal' => $lineTotal, 'sortOrder' => $order++,
        ];
    }
    if (empty($clean)) throw new InvalidArgumentException('At least one valid invoice line item is required.');
    $subtotal = round($subtotal, 2);
    $discountAmountTotal = round($discountAmountTotal, 2);
    $taxTotal = round($taxTotal, 2);
    $rawTotal = round($subtotal - $discountAmountTotal + $taxTotal, 2);
    if ($rawTotal < 0) throw new InvalidArgumentException('Invoice total cannot be negative.');
    $total = round($rawTotal, 2);
    $roundOff = 0.0;
    $headerDiscount = max(0.0, round((float)($body['discountAmount'] ?? 0), 2));
    if ($headerDiscount > $total) throw new InvalidArgumentException('Bill-level discount exceeds invoice total.');
    $total = round($total - $headerDiscount, 2);
    $discountAmountTotal = round($discountAmountTotal + $headerDiscount, 2);
    $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($user['branchId'] ?? 'HQ')), $instId);
    if (!isRootUser($user) && function_exists('getBranchAccessError')) {
        $err = getBranchAccessError($user, $branchId, $instId);
        if ($err !== null) throw new RuntimeException($err);
    }
    $legalEntityId = substr(trim((string)($body['legalEntityId'] ?? 'default')) ?: 'default', 0, 80);
    $invoiceDate = trim((string)($body['invoiceDate'] ?? '')) ?: date('Y-m-d');
    $dueDate = trim((string)($body['dueDate'] ?? '')) ?: date('Y-m-d', strtotime('+7 days'));
    foreach ([$invoiceDate, $dueDate] as $d) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) throw new InvalidArgumentException('Invoice/due dates must be YYYY-MM-DD.');
    }
    if ($dueDate < $invoiceDate) throw new InvalidArgumentException('Due date cannot be before invoice date.');
    $customerGstin = strtoupper(preg_replace('/\s+/', '', (string)($body['customerGstin'] ?? '')));
    if ($customerGstin !== '' && !oxyfitGstinValid($customerGstin)) throw new InvalidArgumentException('Customer GSTIN is not valid.');
    $supplier = oxyfitSupplierIdentity($db, $instId, $branchId);
    $taxLabel = oxyfitLoadTaxSettings($db, $instId)['label'];
    if ($taxTotal > 0 && $taxLabel === 'GST' && $supplier['gstin'] === '') {
        throw new InvalidArgumentException('Add a GSTIN for this branch or organisation before charging GST.');
    }
    $gst = oxyfitGstSplit($taxTotal, $supplier['stateCode'], $customerGstin, trim((string)($body['placeOfSupply'] ?? '')));
    $now = gmdate('c');
    $started = !$db->inTransaction();
    for ($attempt = 1; ; $attempt++) {
    if ($started) $db->beginTransaction();
    try {
        $prefix = trim((string)($body['prefix'] ?? 'INV')) ?: 'INV';
        $invoiceNo = oxyfitInvoiceNextNo($db, $instId, $legalEntityId, $prefix);
        $id = generateUuid('cinv');
        $db->prepare("INSERT INTO customer_invoices (id, institutionId, branchId, legalEntityId, invoiceNo, customerId, customerName, billingAddress, customerEmail, customerPhone, customerGstin, invoiceDate, dueDate, currency, subtotal, discountAmount, taxRate, taxAmount, roundOff, total, paidAmount, balance, status, paymentStatus, notes, terms, templateCode, issuedBy, issuedAt, createdBy, createdAt, updatedAt, supplierName, supplierGstin, supplierStateCode, placeOfSupply, taxType, cgstAmount, sgstAmount, igstAmount, priceMode, supplierAddress) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 'issued', 'unpaid', ?, ?, 'oxyfit_invoice', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $id, $instId, $branchId, $legalEntityId, $invoiceNo, $customerId ?: null, $customerName,
                trim((string)($body['billingAddress'] ?? '')) ?: null,
                trim((string)($body['customerEmail'] ?? '')) ?: null,
                trim((string)($body['customerPhone'] ?? '')) ?: null,
                $customerGstin ?: null,
                $invoiceDate, $dueDate, strtoupper(trim((string)($body['currency'] ?? 'INR'))) ?: 'INR',
                $subtotal, $discountAmountTotal, (float)($body['taxRate'] ?? 0), $taxTotal, $roundOff, $total, $total,
                trim((string)($body['notes'] ?? '')) ?: null,
                trim((string)($body['terms'] ?? '')) ?: null,
                (string)($user['id'] ?? ''), $now, (string)($user['id'] ?? ''), $now, $now,
                $supplier['legalName'], $supplier['gstin'] ?: null, $supplier['stateCode'] ?: null, $gst['placeOfSupply'] ?: null,
                $gst['taxType'], $gst['cgstAmount'], $gst['sgstAmount'], $gst['igstAmount'],
                $priceMode, oxyfitSupplierAddressSnapshot($supplier),
            ]);
        foreach ($clean as $ci) {
            $db->prepare("INSERT INTO customer_invoice_items (id, institutionId, invoiceId, itemType, description, hsnSac, quantity, unit, rate, discountPct, discountAmount, taxRate, taxAmount, lineTotal, sortOrder, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([generateUuid('ciitem'), $instId, $id, $ci['itemType'], $ci['description'], $ci['hsnSac'], $ci['quantity'], $ci['unit'], $ci['rate'], $ci['discountPct'], $ci['discountAmount'], $ci['taxRate'], $ci['taxAmount'], $ci['lineTotal'], $ci['sortOrder'], $now]);
        }
        if ($started && $db->inTransaction()) $db->commit();
        break;
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        // Nothing was committed, so an invoice issued under contention can safely be retried as a whole.
        if ($started && $attempt < 5 && oxyfitIsTransientTxError($e)) {
            usleep(random_int(10000, 50000) * $attempt);
            continue;
        }
        throw $e;
    }
    }
    logAudit('customer_invoices', 'invoice_issued', 'customer_invoice', $id, "Customer invoice {$invoiceNo} issued to {$customerName} (total {$total}).", ['invoiceNo' => $invoiceNo, 'total' => $total], $user, $instId, $branchId);
    return oxyfitInvoiceGet($db, $id, $instId) ?? [];
}

function oxyfitInvoiceGet(PDO $db, string $id, string $institutionId): ?array {
    $st = $db->prepare("SELECT * FROM customer_invoices WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $items = $db->prepare("SELECT * FROM customer_invoice_items WHERE invoiceId = ? AND institutionId = ? ORDER BY sortOrder ASC");
    $items->execute([$id, $institutionId]);
    $row['items'] = $items->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $pays = $db->prepare("SELECT * FROM customer_invoice_payments WHERE invoiceId = ? AND institutionId = ? ORDER BY paidAt DESC");
    $pays->execute([$id, $institutionId]);
    $row['payments'] = $pays->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $adj = $db->prepare("SELECT * FROM customer_invoice_adjustments WHERE invoiceId = ? AND institutionId = ? ORDER BY createdAt DESC");
    $adj->execute([$id, $institutionId]);
    $row['adjustments'] = $adj->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $effective = 0.0;
    foreach ($row['adjustments'] as $a) {
        if (($a['status'] ?? '') === 'approved') $effective += ($a['adjustmentType'] === 'credit_note' ? -1 : 1) * (float)$a['amount'];
    }
    $row['effectiveTotal'] = round(max(0, (float)$row['total'] + $effective), 2);
    return $row;
}

function oxyfitInvoiceRecordPayment(PDO $db, string $invoiceId, array $body, array $user): array {
    if (!oxyfitInvoiceCan($user, 'edit') && !oxyfitInvoiceCan($user, 'approve')) throw new RuntimeException('403 Forbidden. Missing permission to record invoice payments.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $amount = round((float)($body['amount'] ?? 0), 2);
    if (!is_finite($amount) || $amount <= 0) throw new InvalidArgumentException('Payment amount must be greater than zero.');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $st = $db->prepare("SELECT * FROM customer_invoices WHERE id = ? AND institutionId = ? LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $st->execute([$invoiceId, $instId]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) throw new InvalidArgumentException('Invoice not found.');
        if ($inv['status'] === 'cancelled') throw new InvalidArgumentException('Cannot record payment on a cancelled invoice.');
        $eff = oxyfitInvoiceRecalcEffective($db, $invoiceId, $instId);
        if ($amount > $eff['balance'] + 0.009) throw new InvalidArgumentException('Payment exceeds outstanding balance (' . number_format($eff['balance'], 2) . ').');
        $payId = generateUuid('cinvpay');
        $now = gmdate('c');
        $method = substr(trim((string)($body['method'] ?? 'cash')) ?: 'cash', 0, 40);
        $db->prepare("INSERT INTO customer_invoice_payments (id, institutionId, branchId, invoiceId, amount, method, reference, paidAt, notes, status, recordedBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'recorded', ?, ?)")
            ->execute([$payId, $instId, $inv['branchId'] ?? 'HQ', $invoiceId, $amount, $method, substr(trim((string)($body['reference'] ?? '')), 0, 120) ?: null, trim((string)($body['paidAt'] ?? '')) ?: $now, substr(trim((string)($body['notes'] ?? '')), 0, 500) ?: null, (string)($user['id'] ?? ''), $now]);
        $eff = oxyfitInvoiceRecalcEffective($db, $invoiceId, $instId);
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('customer_invoices', 'payment_recorded', 'customer_invoice', $invoiceId, "Payment {$amount} recorded against {$inv['invoiceNo']}.", ['amount' => $amount, 'method' => $method, 'paymentId' => $payId, 'balance' => $eff['balance']], $user, $instId, $inv['branchId'] ?? null);
    return oxyfitInvoiceGet($db, $invoiceId, $instId) ?? [];
}

function oxyfitInvoiceVoidPayment(PDO $db, string $invoiceId, string $paymentId, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $reason = trim((string)($body['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('A reason is required to void a payment.');
    if (!oxyfitInvoiceCan($user, 'approve') && !isRootUser($user) && !isTenantAdmin($user)) throw new RuntimeException('403 Forbidden. Voiding payments requires approval authority.');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM customer_invoice_payments WHERE id = ? AND invoiceId = ? AND institutionId = ? LIMIT 1");
        $st->execute([$paymentId, $invoiceId, $instId]);
        $pay = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pay) throw new InvalidArgumentException('Payment not found.');
        if ($pay['status'] !== 'recorded') throw new InvalidArgumentException('Only recorded payments can be voided.');
        $db->prepare("UPDATE customer_invoice_payments SET status = 'voided', voidedBy = ?, voidedAt = ?, voidReason = ? WHERE id = ?")->execute([(string)($user['id'] ?? ''), gmdate('c'), $reason, $paymentId]);
        oxyfitInvoiceRecalcEffective($db, $invoiceId, $instId);
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('customer_invoices', 'payment_voided', 'customer_invoice', $invoiceId, "Payment {$paymentId} voided: {$reason}", ['paymentId' => $paymentId, 'reason' => $reason], $user, $instId);
    return oxyfitInvoiceGet($db, $invoiceId, $instId) ?? [];
}

function oxyfitInvoiceRecordAdjustment(PDO $db, string $invoiceId, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $canApprove = oxyfitInvoiceCan($user, 'approve') || isRootUser($user) || isTenantAdmin($user);
    $type = strtolower(trim((string)($body['adjustmentType'] ?? ($body['type'] ?? 'credit_note'))));
    if (!in_array($type, ['credit_note', 'debit_note', 'write_off'], true)) throw new InvalidArgumentException('Invalid adjustment type.');
    $amount = round((float)($body['amount'] ?? 0), 2);
    if (!is_finite($amount) || $amount <= 0) throw new InvalidArgumentException('Adjustment amount must be greater than zero.');
    $reason = trim((string)($body['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('Adjustment reason is required.');
    $st = $db->prepare("SELECT * FROM customer_invoices WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$invoiceId, $instId]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inv) throw new InvalidArgumentException('Invoice not found.');
    if ($inv['status'] === 'cancelled') throw new InvalidArgumentException('Cancelled invoices cannot be adjusted.');
    $status = $canApprove && !empty($body['approve']) ? 'approved' : 'pending';
    $now = gmdate('c');
    $id = generateUuid('cinvadj');
    $adjNo = 'ADJ-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO customer_invoice_adjustments (id, institutionId, branchId, invoiceId, adjustmentNo, adjustmentType, amount, reason, status, approvedBy, approvedAt, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $instId, $inv['branchId'] ?? 'HQ', $invoiceId, $adjNo, $type, $amount, $reason, $status, $status === 'approved' ? (string)($user['id'] ?? '') : null, $status === 'approved' ? $now : null, (string)($user['id'] ?? ''), $now]);
        if ($status === 'approved') oxyfitInvoiceRecalcEffective($db, $invoiceId, $instId);
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('customer_invoices', 'adjustment_' . $type, 'customer_invoice', $invoiceId, "{$type} {$adjNo} for {$amount} recorded on {$inv['invoiceNo']}: {$reason}", ['adjustmentId' => $id, 'amount' => $amount, 'status' => $status], $user, $instId);
    return oxyfitInvoiceGet($db, $invoiceId, $instId) ?? [];
}

function oxyfitInvoiceApproveAdjustment(PDO $db, string $adjustmentId, string $decision, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    if (!oxyfitInvoiceCan($user, 'approve') && !isRootUser($user) && !isTenantAdmin($user)) throw new RuntimeException('403 Forbidden. Adjustment approval requires approval authority.');
    $st = $db->prepare("SELECT * FROM customer_invoice_adjustments WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$adjustmentId, $instId]);
    $adj = $st->fetch(PDO::FETCH_ASSOC);
    if (!$adj) throw new InvalidArgumentException('Adjustment not found.');
    if ($adj['status'] !== 'pending') throw new InvalidArgumentException('Adjustment is not pending.');
    $decision = strtolower(trim($decision));
    if (!in_array($decision, ['approve', 'reject'], true)) throw new InvalidArgumentException('Invalid decision.');
    $now = gmdate('c');
    $status = $decision === 'approve' ? 'approved' : 'rejected';
    $db->prepare("UPDATE customer_invoice_adjustments SET status = ?, approvedBy = ?, approvedAt = ? WHERE id = ?")->execute([$status, (string)($user['id'] ?? ''), $now, $adjustmentId]);
    if ($status === 'approved') oxyfitInvoiceRecalcEffective($db, (string)$adj['invoiceId'], $instId);
    logAudit('customer_invoices', 'adjustment_' . $status, 'customer_invoice', (string)$adj['invoiceId'], "Adjustment {$adj['adjustmentNo']} {$status}.", ['adjustmentId' => $adjustmentId], $user, $instId);
    return oxyfitInvoiceGet($db, (string)$adj['invoiceId'], $instId) ?? [];
}

function oxyfitInvoiceCancel(PDO $db, string $invoiceId, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    if (!oxyfitInvoiceCan($user, 'approve') && !isRootUser($user) && !isTenantAdmin($user)) throw new RuntimeException('403 Forbidden. Cancelling an issued invoice requires approval authority.');
    $reason = trim((string)($body['reason'] ?? ''));
    if (strlen($reason) < 3) throw new InvalidArgumentException('A cancellation reason is required.');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM customer_invoices WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$invoiceId, $instId]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) throw new InvalidArgumentException('Invoice not found.');
        if ($inv['status'] === 'cancelled') throw new InvalidArgumentException('Invoice is already cancelled.');
        if ((float)$inv['paidAmount'] > 0.009) throw new InvalidArgumentException('Invoices with recorded payments cannot be cancelled; issue a credit note instead.');
        $now = gmdate('c');
        $db->prepare("UPDATE customer_invoices SET status = 'cancelled', paymentStatus = 'cancelled', balance = 0, cancelledAt = ?, cancelledBy = ?, cancelReason = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$now, (string)($user['id'] ?? ''), $reason, $now, $invoiceId, $instId]);
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('customer_invoices', 'invoice_cancelled', 'customer_invoice', $invoiceId, "Invoice {$inv['invoiceNo']} cancelled: {$reason}", ['reason' => $reason], $user, $instId);
    return oxyfitInvoiceGet($db, $invoiceId, $instId) ?? [];
}

function oxyfitInvoicePdf(array $invoice): string {
    $currency = strtoupper((string)($invoice['currency'] ?? 'INR')) ?: 'INR';
    $fmt = static fn($n) => number_format((float)$n, 2);
    $items = [];
    $computedSubtotal = 0.0;
    foreach (($invoice['items'] ?? []) as $it) {
        $qty = (float)($it['quantity'] ?? 0);
        $rate = (float)($it['rate'] ?? 0);
        $amount = round($qty * $rate, 2);
        if (($invoice['priceMode'] ?? 'exclusive') === 'inclusive') {
            // Show the taxable value so the lines add up to the subtotal; tax is listed below.
            $amount = round((float)$it['lineTotal'] - (float)$it['taxAmount'] + (float)$it['discountAmount'], 2);
            $rate = $qty > 0 ? round($amount / $qty, 2) : $amount;
        }
        $computedSubtotal += $amount;
        $items[] = [
            'description' => (string)($it['description'] ?? '') . (!empty($it['hsnSac']) ? ' (HSN/SAC ' . $it['hsnSac'] . ')' : ''),
            'quantity' => $qty,
            'unitPrice' => $rate,
            'amount' => $amount,
        ];
    }
    $subtotal = (float)($invoice['subtotal'] ?? 0);
    if ($subtotal <= 0 && $computedSubtotal > 0) $subtotal = round($computedSubtotal, 2);
    $discount = (float)($invoice['discountAmount'] ?? 0);
    $taxAmount = (float)($invoice['taxAmount'] ?? 0);
    $taxRate = (float)($invoice['taxRate'] ?? 0);
    if ($taxRate <= 0 && $taxAmount > 0) {
        $base = max(0.01, $subtotal - $discount);
        $taxRate = round(($taxAmount / $base) * 100, 2);
    }
    $taxRateLabel = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.') . '%';
    $total = (float)($invoice['total'] ?? ($subtotal - $discount + $taxAmount));

    $supplier = oxyfitInvoiceSupplierBlock(getDB(), $invoice);
    $toLines = array_values(array_filter([
        (string)($invoice['customerName'] ?? ''),
        (string)($invoice['billingAddress'] ?? ''),
        (string)($invoice['customerEmail'] ?? ''),
        (string)($invoice['customerPhone'] ?? ''),
        !empty($invoice['customerGstin']) ? 'GSTIN: ' . $invoice['customerGstin'] : '',
    ]));
    $paymentDetails = [];
    if ($discount > 0) $paymentDetails[] = 'Discount: ' . $fmt($discount);
    if (($invoice['priceMode'] ?? 'exclusive') === 'inclusive') $paymentDetails[] = 'Prices were quoted inclusive of tax; line amounts above show the taxable value.';
    if (!empty($invoice['notes'])) $paymentDetails[] = trim((string)$invoice['notes']);
    if (!empty($invoice['terms'])) $paymentDetails[] = trim((string)$invoice['terms']);
    $paymentDetails[] = 'Payment status: ' . strtoupper((string)($invoice['paymentStatus'] ?? 'unpaid')) . ' | Paid: ' . $fmt($invoice['paidAmount'] ?? 0) . ' | Balance: ' . $fmt($invoice['balance'] ?? ($total - (float)($invoice['paidAmount'] ?? 0)));
    if (($invoice['status'] ?? '') === 'cancelled') {
        $paymentDetails[] = 'CANCELLED: ' . (string)($invoice['cancelReason'] ?? '');
    }

    return oxyfitInvoiceTemplatePdf([
        'documentTitle' => 'INVOICE',
        'invoiceNo' => (string)($invoice['invoiceNo'] ?? ''),
        'issueDate' => (string)($invoice['invoiceDate'] ?? ''),
        'dueDate' => (string)($invoice['dueDate'] ?? ''),
        'reference' => trim((string)($invoice['reference'] ?? '')),
        'currency' => $currency,
        'supplierName' => $supplier['supplierName'],
        'supplierTagline' => $supplier['supplierTagline'],
        'supplierGstin' => $supplier['supplierGstin'],
        'placeOfSupply' => oxyfitGstStateLabel((string)($invoice['placeOfSupply'] ?? '')),
        'fromLines' => $supplier['fromLines'],
        'footerLines' => $supplier['footerLines'],
        'toLines' => $toLines,
        'items' => $items,
        'subtotal' => $subtotal,
        'taxRateLabel' => $taxRateLabel,
        'taxAmount' => $taxAmount,
        'taxLines' => oxyfitGstTaxLines($invoice, $taxRate),
        'totalDue' => $total,
        'paymentDetails' => $paymentDetails,
    ]);
}

/**
 * Send a branded PDF document by email using the tenant's active SMTP profile.
 * Returns ['success'=>bool,...]. Never leaks SMTP secrets.
 */
function oxyfitSendBrandedPdfEmail(PDO $db, string $institutionId, string $branchId, string $toEmail, string $toName, string $subject, string $htmlBody, string $filename, string $pdfBytes): array {
    $toEmail = trim($toEmail);
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return ['success' => false, 'error' => 'Recipient email is missing or invalid.'];
    $profile = getEffectiveSmtpProfile($db, $institutionId, $branchId);
    if (!$profile || empty($profile['host'])) return ['success' => false, 'error' => 'SMTP email delivery is not configured for this organisation.'];
    $host = trim((string)$profile['host']);
    $port = (int)($profile['port'] ?? 587);
    $enc = strtolower(trim((string)($profile['encryption'] ?? 'tls')));
    $username = trim((string)($profile['username'] ?? ''));
    $password = function_exists('oxyfitDecryptSecret') ? oxyfitDecryptSecret((string)($profile['passwordEnc'] ?? ($profile['password'] ?? ''))) : (string)($profile['password'] ?? '');
    $fromEmail = trim((string)($profile['fromEmail'] ?? $username));
    $fromName = str_replace(["\r", "\n"], '', trim((string)($profile['fromName'] ?? 'OxyFit')));
    if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) return ['success' => false, 'error' => 'SMTP sender email is not configured.'];
    if (function_exists('smtpValidateTargetHost')) {
        try { smtpValidateTargetHost($host, $port, $enc); } catch (Throwable $e) { return ['success' => false, 'error' => $e->getMessage()]; }
    }
    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $allowSelfSigned = !empty($profile['allowSelfSigned']);
    $ctx = stream_context_create(['ssl' => ['verify_peer' => !$allowSelfSigned, 'verify_peer_name' => !$allowSelfSigned, 'allow_self_signed' => $allowSelfSigned]]);
    $sock = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) return ['success' => false, 'error' => "Unable to connect to SMTP server ({$errstr})."];
    stream_set_timeout($sock, 12);
    $read = static function ($socket) {
        $data = '';
        while (($line = fgets($socket, 515)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $data;
    };
    $cmd = static function ($socket, $command, $expectCode) use ($read) {
        fwrite($socket, $command . "\r\n");
        $resp = $read($socket);
        if (substr(trim($resp), 0, 3) !== (string)$expectCode) throw new RuntimeException('SMTP command failed.');
        return $resp;
    };
    try {
        if (substr(trim($read($sock)), 0, 3) !== '220') throw new RuntimeException('Invalid SMTP greeting.');
        $ehlo = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost';
        $cmd($sock, "EHLO {$ehlo}", '250');
        if ($enc === 'tls' || $enc === 'starttls') {
            $cmd($sock, 'STARTTLS', '220');
            if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('STARTTLS negotiation failed.');
            $cmd($sock, "EHLO {$ehlo}", '250');
        }
        if ($username !== '' && $password !== '') {
            $cmd($sock, 'AUTH LOGIN', '334');
            $cmd($sock, base64_encode($username), '334');
            $cmd($sock, base64_encode($password), '235');
        }
        $cmd($sock, "MAIL FROM:<{$fromEmail}>", '250');
        $cmd($sock, "RCPT TO:<{$toEmail}>", '250');
        $cmd($sock, 'DATA', '354');
        $boundary = 'oxyfit_' . bin2hex(random_bytes(8));
        $safeTo = str_replace(["\r", "\n", '<', '>'], '', $toName ?: $toEmail);
        $safeFile = preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename);
        $headers = [
            'Date: ' . date('r'),
            "From: {$fromName} <{$fromEmail}>",
            "To: {$safeTo} <{$toEmail}>",
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'MIME-Version: 1.0',
            "Content-Type: multipart/mixed; boundary=\"{$boundary}\"",
        ];
        $body = '--' . $boundary . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($htmlBody))
            . '--' . $boundary . "\r\nContent-Type: application/pdf; name=\"{$safeFile}\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"{$safeFile}\"\r\n\r\n" . chunk_split(base64_encode($pdfBytes))
            . '--' . $boundary . "--\r\n";
        $payload = implode("\r\n", $headers) . "\r\n\r\n" . $body . '.';
        $resp = $cmd($sock, rtrim($payload), '250');
        @fwrite($sock, "QUIT\r\n");
    } catch (Throwable $e) {
        fclose($sock);
        return ['success' => false, 'error' => 'Email delivery failed: ' . $e->getMessage()];
    }
    fclose($sock);
    return ['success' => true, 'message' => 'Email sent.', 'recipient' => $toEmail];
}

function oxyfitInvoiceEmail(PDO $db, array $invoice, array $user): array {
    if (!oxyfitInvoiceCan($user, 'edit') && !oxyfitInvoiceCan($user, 'create') && !oxyfitInvoiceCan($user, 'approve')) throw new RuntimeException('403 Forbidden. Missing permission to email customer invoices.');
    $to = trim((string)($invoice['customerEmail'] ?? ''));
    if ($to === '') throw new InvalidArgumentException('Customer email is missing.');
    $pdf = oxyfitInvoicePdf($invoice);
    $subject = 'Invoice ' . $invoice['invoiceNo'] . ' - OxyFit';
    $html = '<p>Dear ' . htmlspecialchars((string)$invoice['customerName'], ENT_QUOTES, 'UTF-8') . ',</p><p>Please find attached invoice <strong>' . htmlspecialchars((string)$invoice['invoiceNo'], ENT_QUOTES, 'UTF-8') . '</strong> for ' . htmlspecialchars((string)($invoice['currency'] ?? 'INR'), ENT_QUOTES, 'UTF-8') . ' ' . number_format((float)$invoice['total'], 2) . '. Balance due: ' . htmlspecialchars((string)($invoice['currency'] ?? 'INR'), ENT_QUOTES, 'UTF-8') . ' ' . number_format((float)$invoice['balance'], 2) . '.</p>';
    $res = oxyfitSendBrandedPdfEmail($db, (string)$invoice['institutionId'], (string)($invoice['branchId'] ?? 'HQ'), $to, (string)$invoice['customerName'], $subject, $html, preg_replace('/[^A-Za-z0-9_.-]/', '_', (string)$invoice['invoiceNo']) . '.pdf', $pdf);
    if (empty($res['success'])) throw new RuntimeException((string)($res['error'] ?? 'Email delivery failed.'));
    logAudit('customer_invoices', 'invoice_emailed', 'customer_invoice', (string)$invoice['id'], "Invoice {$invoice['invoiceNo']} emailed to {$to}.", [], $user, (string)$invoice['institutionId'], (string)($invoice['branchId'] ?? null));
    return $res;
}

/** One page of invoices with the same scope and filters as oxyfitInvoiceList. */
function oxyfitInvoiceListPage(PDO $db, array $user, array $filters, array $q): array {
    require_once __DIR__ . '/../pagination.php';
    $p = oxyfitListParams($q, ['createdAt' => 'i.createdAt', 'invoiceDate' => 'i.invoiceDate', 'total' => 'i.total', 'customerName' => 'i.customerName', 'invoiceNo' => 'i.invoiceNo'], 'createdAt');
    return oxyfitInvoiceList($db, $user, array_merge($filters, ['q' => $p['q']]), $p);
}

function oxyfitInvoiceList(PDO $db, array $user, array $filters = [], ?array $page = null): array {
    $params = [];
    $where = [oxyfitInvoiceScope($user, 'i', $params)];
    if (!empty($filters['branch']) && $filters['branch'] !== 'all') {
        $where[] = 'i.branchId = ?';
        $params[] = (string)$filters['branch'];
    }
    if (!empty($filters['status'])) { $where[] = 'i.status = ?'; $params[] = (string)$filters['status']; }
    if (!empty($filters['paymentStatus'])) { $where[] = 'i.paymentStatus = ?'; $params[] = (string)$filters['paymentStatus']; }
    if (!empty($filters['customerId'])) { $where[] = 'i.customerId = ?'; $params[] = (string)$filters['customerId']; }
    if (!empty($filters['dateFrom'])) { $where[] = 'i.invoiceDate >= ?'; $params[] = (string)$filters['dateFrom']; }
    if (!empty($filters['dateTo'])) { $where[] = 'i.invoiceDate <= ?'; $params[] = (string)$filters['dateTo']; }
    if (!empty($filters['q'])) {
        $q = '%' . $filters['q'] . '%';
        $where[] = '(i.invoiceNo LIKE ? OR i.customerName LIKE ? OR i.customerEmail LIKE ? OR i.customerPhone LIKE ?)';
        array_push($params, $q, $q, $q, $q);
    }
    if ($page !== null) {
        $res = oxyfitListPage($db, 'customer_invoices i', implode(' AND ', $where), $params, $page, 'i.*', 'i.id');
        return ['invoices' => $res['rows'], 'pagination' => $res['pagination']];
    }
    $limit = max(1, min(500, (int)($filters['limit'] ?? 200)));
    $stmt = $db->prepare("SELECT i.* FROM customer_invoices i WHERE " . implode(' AND ', $where) . " ORDER BY i.createdAt DESC LIMIT {$limit}");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}
