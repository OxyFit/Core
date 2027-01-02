<?php
// OxyFit - read-only database integrity report (orphans, duplicates, index coverage, row counts).
// Issues SELECT / PRAGMA / INFORMATION_SCHEMA queries only. It never repairs or deletes: orphan and
// duplicate rows are reported for an authorised, backed-up cleanup, never removed automatically.

require_once __DIR__ . '/../migrations.php';

/**
 * Implicit parent links (the schema declares no FOREIGN KEYs). Parent matches accept either key the
 * application stores: students by id or studentId, branches by id or code, enquiries by id or enquiryId.
 * [label, child table, child column, parent table, parent key columns, same-tenant?]
 */
function oxyfitIntegrityRelations(): array {
    return [
        ['students.branchId', 'students', 'branchId', 'branches', ['id', 'code'], true],
        ['users.branchId', 'users', 'branchId', 'branches', ['id', 'code'], true],
        ['user_branches.userId', 'user_branches', 'userId', 'users', ['id'], true],
        ['financials.studentId', 'financials', 'studentId', 'students', ['id', 'studentId'], true],
        ['attendance.studentId', 'attendance', 'studentId', 'students', ['id', 'studentId'], true],
        ['membership_events.studentId', 'membership_events', 'studentId', 'students', ['id', 'studentId'], true],
        ['batch_members.studentId', 'batch_members', 'studentId', 'students', ['id', 'studentId'], true],
        ['batch_members.batchId', 'batch_members', 'batchId', 'training_batches', ['id'], true],
        ['payment_orders.studentId', 'payment_orders', 'studentId', 'students', ['id', 'studentId'], true],
        ['payment_refunds.paymentOrderId', 'payment_refunds', 'paymentOrderId', 'payment_orders', ['id'], true],
        ['enquiries.convertedStudentId', 'enquiries', 'convertedStudentId', 'students', ['id', 'studentId'], true],
        ['enquiry_activities.enquiryId', 'enquiry_activities', 'enquiryId', 'enquiries', ['id', 'enquiryId'], true],
        ['crm_followups.enquiryId', 'crm_followups', 'enquiryId', 'enquiries', ['id', 'enquiryId'], true],
        ['pt_sessions.assignmentId', 'pt_sessions', 'assignmentId', 'pt_assignments', ['id'], true],
        ['pt_assignments.memberId', 'pt_assignments', 'memberId', 'students', ['id', 'studentId'], true],
        ['pt_assignments.trainerId', 'pt_assignments', 'trainerId', 'users', ['id'], true],
        ['pt_invoice_items.invoiceId', 'pt_invoice_items', 'invoiceId', 'pt_client_invoices', ['id'], true],
        ['pt_payments.invoiceId', 'pt_payments', 'invoiceId', 'pt_client_invoices', ['id'], true],
        ['customer_invoice_items.invoiceId', 'customer_invoice_items', 'invoiceId', 'customer_invoices', ['id'], true],
        ['customer_invoice_payments.invoiceId', 'customer_invoice_payments', 'invoiceId', 'customer_invoices', ['id'], true],
        ['support_ticket_comments.ticketId', 'support_ticket_comments', 'ticketId', 'support_tickets', ['id', 'ticketId'], true],
        ['payroll_items.periodId', 'payroll_items', 'periodId', 'payroll_periods', ['id'], true],
        ['inventory_stock.productId', 'inventory_stock', 'productId', 'inventory_products', ['id'], true],
        ['session_bookings.sessionId', 'session_bookings', 'sessionId', 'bookable_sessions', ['id'], true],
        ['branches.institutionId', 'branches', 'institutionId', 'institutions', ['id'], false],
        ['users.institutionId', 'users', 'institutionId', 'institutions', ['id'], false],
        ['students.institutionId', 'students', 'institutionId', 'institutions', ['id'], false],
    ];
}

/** Natural keys that must be unique per tenant. [label, table, columns] */
function oxyfitIntegrityUniqueKeys(): array {
    return [
        ['students phone per tenant', 'students', ['institutionId', 'phone']],
        ['students studentId per tenant', 'students', ['institutionId', 'studentId']],
        ['enquiries phone per tenant', 'enquiries', ['institutionId', 'phone']],
        ['users username', 'users', ['username']],
        ['financials receipt number per tenant', 'financials', ['institutionId', 'invoiceId']],
        ['customer_invoices invoiceNo per tenant', 'customer_invoices', ['institutionId', 'invoiceNo']],
        ['payment_orders transactionRef per tenant', 'payment_orders', ['institutionId', 'transactionRef']],
        ['branches code per tenant', 'branches', ['institutionId', 'code']],
    ];
}

function oxyfitIntegrityTables(PDO $pdo, string $driver): array {
    if ($driver === 'sqlite') {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }
    return $pdo->query("SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN);
}

function oxyfitIntegrityReport(PDO $pdo, array $opts = []): array {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite';
    $sampleSize = max(0, (int)($opts['samples'] ?? 5));
    $tables = oxyfitIntegrityTables($pdo, $driver);
    $has = array_flip($tables);
    $q = static fn(string $id) => '`' . str_replace('`', '', $id) . '`';
    $nonEmpty = static fn(string $col) => "{$col} IS NOT NULL AND {$col} != ''";

    $counts = [];
    foreach ($tables as $t) $counts[$t] = (int)$pdo->query('SELECT COUNT(*) FROM ' . $q($t))->fetchColumn();

    $orphans = [];
    foreach (oxyfitIntegrityRelations() as [$label, $child, $col, $parent, $keys, $sameTenant]) {
        $need = [$child => array_merge([$col], $sameTenant ? ['institutionId'] : []), $parent => array_merge($keys, $sameTenant ? ['institutionId'] : [])];
        $ok = isset($has[$child], $has[$parent]);
        foreach ($need as $t => $cols) $ok = $ok && oxyfitIndexColumnsPresent($pdo, $driver, $t, $cols);
        if (!$ok) { $orphans[] = ['relation' => $label, 'status' => 'skipped', 'reason' => 'table or column not present']; continue; }
        $c = 'c.' . $q($col);
        $match = '(' . implode(' OR ', array_map(static fn($k) => 'p.' . $q($k) . " = {$c}", $keys)) . ')';
        $tenant = $sameTenant ? ' AND p.institutionId = c.institutionId' : '';
        $where = $nonEmpty($c) . " AND NOT EXISTS (SELECT 1 FROM {$q($parent)} p WHERE {$match}{$tenant})";
        $n = (int)$pdo->query("SELECT COUNT(*) FROM {$q($child)} c WHERE {$where}")->fetchColumn();
        $row = ['relation' => $label, 'status' => $n ? 'orphans' : 'ok', 'count' => $n];
        if ($n && $sampleSize && oxyfitIndexColumnsPresent($pdo, $driver, $child, ['id'])) {
            $row['sampleIds'] = $pdo->query("SELECT c.id FROM {$q($child)} c WHERE {$where} ORDER BY c.id LIMIT {$sampleSize}")->fetchAll(PDO::FETCH_COLUMN);
        }
        $orphans[] = $row;
    }

    $duplicates = [];
    foreach (oxyfitIntegrityUniqueKeys() as [$label, $table, $cols]) {
        if (!isset($has[$table]) || !oxyfitIndexColumnsPresent($pdo, $driver, $table, $cols)) { $duplicates[] = ['key' => $label, 'status' => 'skipped']; continue; }
        $colSql = implode(', ', array_map($q, $cols));
        $last = $q(end($cols));
        $n = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT {$colSql} FROM {$q($table)} WHERE " . $nonEmpty($last) . " GROUP BY {$colSql} HAVING COUNT(*) > 1) d")->fetchColumn();
        $duplicates[] = ['key' => $label, 'status' => $n ? 'duplicates' : 'ok', 'groups' => $n];
    }

    $noPk = [];
    foreach ($tables as $t) {
        if ($driver === 'sqlite') {
            $pk = array_filter($pdo->query('PRAGMA table_info(' . $q($t) . ')')->fetchAll(PDO::FETCH_ASSOC), static fn($r) => (int)$r['pk'] > 0);
        } else {
            $st = $pdo->prepare("SELECT 1 FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'PRIMARY KEY'");
            $st->execute([$t]);
            $pk = $st->fetchAll();
        }
        if (!$pk) $noPk[] = $t;
    }

    $foreignKeys = 0;
    if ($driver === 'sqlite') {
        foreach ($tables as $t) $foreignKeys += count($pdo->query('PRAGMA foreign_key_list(' . $q($t) . ')')->fetchAll());
    } else {
        $foreignKeys = (int)$pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()")->fetchColumn();
    }

    $missingIndexes = oxyfitMissingIndexes($pdo, $driver, oxyfitTenantHotPathIndexes());
    $orphanTotal = array_sum(array_column($orphans, 'count'));
    $dupTotal = array_sum(array_column($duplicates, 'groups'));
    return [
        'driver' => $driver,
        'tables' => count($tables),
        'nonEmptyTables' => count(array_filter($counts)),
        'rows' => array_sum($counts),
        'rowCounts' => $counts,
        'foreignKeyConstraints' => $foreignKeys,
        'tablesWithoutPrimaryKey' => $noPk,
        'orphans' => $orphans,
        'duplicates' => $duplicates,
        'missingIndexes' => $missingIndexes,
        'summary' => ['orphanRows' => $orphanTotal, 'duplicateGroups' => $dupTotal, 'missingIndexes' => count($missingIndexes), 'clean' => !$orphanTotal && !$dupTotal && !$missingIndexes],
    ];
}
