<?php
/**
 * GST summary per branch registration (GSTIN): tax invoices, PT invoices, credit notes and fee receipts.
 * Figures are read from the values stored on each issued document, so later changes to branch or tax
 * settings never alter a past period.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/tax.php';

function oxyfitGstReport(PDO $db, array $user, array $filters): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $from = trim((string)($filters['from'] ?? '')) ?: date('Y-m-01');
    $to = trim((string)($filters['to'] ?? '')) ?: date('Y-m-d');
    foreach ([$from, $to] as $d) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) throw new InvalidArgumentException('Report dates must be YYYY-MM-DD.');
    }
    if ($to < $from) throw new InvalidArgumentException('The end date cannot be before the start date.');
    if ((strtotime($to) - strtotime($from)) > 366 * 86400) throw new InvalidArgumentException('The GST report covers at most one year at a time.');

    $branch = trim((string)($filters['branch'] ?? 'all'));
    $scoped = function_exists('getScopedBranchIds') ? getScopedBranchIds($user, $db) : null;
    $branchIds = null;
    if ($branch !== '' && $branch !== 'all') {
        if (is_array($scoped) && !in_array($branch, $scoped, true)) throw new RuntimeException('403 Forbidden. You do not have access to this branch.');
        $branchIds = [$branch];
    } elseif (is_array($scoped)) {
        $branchIds = $scoped;
    }
    $branchSql = static function (string $col, array &$params) use ($branchIds): string {
        if ($branchIds === null) return '';
        if (!$branchIds) return ' AND 1 = 0';
        foreach ($branchIds as $b) $params[] = $b;
        return " AND COALESCE({$col}, 'HQ') IN (" . implode(',', array_fill(0, count($branchIds), '?')) . ')';
    };

    $rows = [];
    $key = static fn($b, $g) => ($b ?: 'HQ') . '|' . ($g ?: '');
    $row = static function (array &$rows, string $k, string $branchId, string $gstin) {
        if (!isset($rows[$k])) {
            $rows[$k] = ['branchId' => $branchId ?: 'HQ', 'gstin' => $gstin, 'invoiceCount' => 0, 'taxableValue' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0,
                'invoiceTotal' => 0.0, 'creditNoteCount' => 0, 'creditNoteValue' => 0.0, 'creditNoteTax' => 0.0, 'receiptCount' => 0, 'receiptTax' => 0.0];
        }
    };

    foreach ([
        ['customer_invoices', 'invoiceDate', 'discountAmount'],
        ['pt_client_invoices', 'issueDate', 'discount'],
    ] as [$table, $dateCol, $discCol]) {
        $params = [$instId, $from, $to];
        $sql = "SELECT branchId, supplierGstin, COUNT(*) n, SUM(subtotal - {$discCol}) taxable, SUM(cgstAmount) cgst, SUM(sgstAmount) sgst, SUM(igstAmount) igst, SUM(total) total
                FROM {$table} WHERE institutionId = ? AND {$dateCol} BETWEEN ? AND ? AND status <> 'cancelled'" . oxyfitExcludeDemoSql($table) . $branchSql('branchId', $params) . " GROUP BY branchId, supplierGstin";
        $st = $db->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = $key($r['branchId'], (string)$r['supplierGstin']);
            $row($rows, $k, (string)$r['branchId'], (string)$r['supplierGstin']);
            $rows[$k]['invoiceCount'] += (int)$r['n'];
            $rows[$k]['taxableValue'] += (float)$r['taxable'];
            $rows[$k]['cgst'] += (float)$r['cgst'];
            $rows[$k]['sgst'] += (float)$r['sgst'];
            $rows[$k]['igst'] += (float)$r['igst'];
            $rows[$k]['invoiceTotal'] += (float)$r['total'];
        }
    }

    // Approved credit notes in the period; tax is apportioned in the same ratio as the original invoice.
    $params = [$instId, $from . ' 00:00:00', $to . ' 23:59:59'];
    $st = $db->prepare("SELECT i.branchId, i.supplierGstin, a.amount, i.total, i.taxAmount FROM customer_invoice_adjustments a JOIN customer_invoices i ON i.id = a.invoiceId AND i.institutionId = a.institutionId
        WHERE a.institutionId = ? AND a.adjustmentType = 'credit_note' AND a.status = 'approved' AND REPLACE(a.approvedAt, 'T', ' ') BETWEEN ? AND ?" . oxyfitExcludeDemoSql('customer_invoices', 'i') . $branchSql('i.branchId', $params));
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = $key($r['branchId'], (string)$r['supplierGstin']);
        $row($rows, $k, (string)$r['branchId'], (string)$r['supplierGstin']);
        $rows[$k]['creditNoteCount']++;
        $rows[$k]['creditNoteValue'] += (float)$r['amount'];
        $rows[$k]['creditNoteTax'] += (float)$r['total'] > 0 ? round((float)$r['amount'] * (float)$r['taxAmount'] / (float)$r['total'], 2) : 0;
    }

    // Fee receipts that carried tax. The CGST/SGST/IGST split is not stored on receipts, so only the total is reported.
    $params = [$instId, $from, $to];
    $st = $db->prepare("SELECT branchId, COUNT(*) n, SUM(taxAmount) tax FROM financials WHERE institutionId = ? AND date BETWEEN ? AND ? AND COALESCE(taxAmount, 0) > 0 AND LOWER(COALESCE(status, 'paid')) = 'paid'" . oxyfitExcludeDemoSql('financials') . $branchSql('branchId', $params) . " GROUP BY branchId");
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $gstin = oxyfitSupplierIdentity($db, $instId, (string)$r['branchId'])['gstin'];
        $k = $key($r['branchId'], $gstin);
        $row($rows, $k, (string)$r['branchId'], $gstin);
        $rows[$k]['receiptCount'] += (int)$r['n'];
        $rows[$k]['receiptTax'] += (float)$r['tax'];
    }

    $totals = ['invoiceCount' => 0, 'taxableValue' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0, 'invoiceTotal' => 0.0, 'creditNoteCount' => 0, 'creditNoteValue' => 0.0, 'creditNoteTax' => 0.0, 'receiptCount' => 0, 'receiptTax' => 0.0];
    $out = [];
    foreach ($rows as $r) {
        foreach ($r as $f => $v) if (is_float($v)) $r[$f] = round($v, 2);
        $r['netTax'] = round($r['cgst'] + $r['sgst'] + $r['igst'] - $r['creditNoteTax'], 2);
        $r['stateCode'] = oxyfitGstinStateCode($r['gstin']);
        $r['state'] = oxyfitGstStateLabel($r['stateCode']);
        foreach ($totals as $f => $_) $totals[$f] += $r[$f];
        $out[] = $r;
    }
    foreach ($totals as $f => $v) if (is_float($v)) $totals[$f] = round($v, 2);
    $totals['netTax'] = round($totals['cgst'] + $totals['sgst'] + $totals['igst'] - $totals['creditNoteTax'], 2);
    usort($out, static fn($a, $b) => strcmp($a['branchId'] . $a['gstin'], $b['branchId'] . $b['gstin']));
    return ['from' => $from, 'to' => $to, 'rows' => $out, 'totals' => $totals,
        'notes' => ['Fee receipt tax is shown as a total because receipts do not record the CGST/SGST/IGST split.', 'Credit note tax follows the tax ratio of the original invoice.']];
}
