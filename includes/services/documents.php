<?php
/**
 * Financial documents rendered on the Brand Kit invoice layout: payment receipts, credit notes
 * and refund vouchers. Every value comes from the stored record; nothing is recalculated here.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/tax.php';

function oxyfitDocFindReceipt(PDO $db, string $institutionId, string $invoiceId): ?array {
    $st = $db->prepare("SELECT * FROM financials WHERE institutionId = ? AND invoiceId = ? ORDER BY createdAt ASC LIMIT 1");
    $st->execute([$institutionId, $invoiceId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function oxyfitDocMemberLines(PDO $db, string $institutionId, string $studentId, string $fallbackName): array {
    $st = $db->prepare("SELECT name, email, phone FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
    $st->execute([$institutionId, $studentId, $studentId]);
    $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return array_values(array_filter([(string)($s['name'] ?? $fallbackName), $studentId !== '' ? 'Member ID ' . $studentId : '', (string)($s['email'] ?? ''), (string)($s['phone'] ?? '')]));
}

/** Payment receipt for a fee payment recorded in financials. */
function oxyfitReceiptPdf(PDO $db, array $fin): string {
    $supplier = oxyfitInvoiceSupplierBlock($db, $fin);
    $amount = round((float)($fin['finalPaid'] ?? $fin['amount'] ?? 0), 2);
    $orig = round((float)($fin['origAmount'] ?? 0), 2) ?: $amount;
    $discount = round((float)($fin['discount'] ?? 0), 2);
    $taxRate = (float)($fin['taxRate'] ?? 0);
    $taxAmount = round((float)($fin['taxAmount'] ?? 0), 2);
    $taxable = $fin['taxableAmount'] !== null && $fin['taxableAmount'] !== '' ? round((float)$fin['taxableAmount'], 2) : $amount;
    $details = ['Payment method: ' . (string)($fin['paymentMethod'] ?? '—') . (!empty($fin['transactionRef']) ? ' | Reference: ' . $fin['transactionRef'] : '')];
    if ($discount > 0) $details[] = 'Discount applied: ' . number_format($discount, 2);
    if ($taxAmount > 0) $details[] = 'Amount received includes ' . ((string)($fin['taxLabel'] ?? '') ?: 'tax') . ' of ' . number_format($taxAmount, 2) . ' on a taxable value of ' . number_format($taxable, 2) . '.';
    $details[] = 'This receipt acknowledges money received. Status: ' . strtoupper((string)($fin['status'] ?? 'PAID'));
    return oxyfitInvoiceTemplatePdf([
        'documentTitle' => 'PAYMENT RECEIPT',
        'numberLabel' => 'Receipt number',
        'dueDateLabel' => 'Payment date',
        'billToLabel' => 'RECEIVED FROM',
        'totalLabel' => 'AMOUNT RECEIVED',
        'invoiceNo' => (string)$fin['invoiceId'],
        'issueDate' => substr((string)($fin['createdAt'] ?? $fin['date'] ?? ''), 0, 10),
        'dueDate' => (string)($fin['date'] ?? ''),
        'reference' => (string)($fin['category'] ?? $fin['feeType'] ?? ''),
        'currency' => 'INR',
        'supplierName' => $supplier['supplierName'],
        'supplierTagline' => $supplier['supplierTagline'],
        'supplierGstin' => $supplier['supplierGstin'],
        'fromLines' => $supplier['fromLines'],
        'footerLines' => $supplier['footerLines'],
        'toLines' => oxyfitDocMemberLines($db, (string)$fin['institutionId'], (string)($fin['studentId'] ?? ''), (string)($fin['studentName'] ?? 'Member')),
        'items' => [['description' => (string)($fin['category'] ?? 'Fee payment') . ($discount > 0 ? ' (after discount)' : ''), 'quantity' => 1, 'unitPrice' => $orig - $discount, 'amount' => $amount]],
        'subtotal' => $taxAmount > 0 ? $taxable : $amount,
        'taxRateLabel' => rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.') . '%',
        'taxAmount' => $taxAmount,
        'totalDue' => $amount,
        'paymentDetails' => $details,
    ]);
}

/** Credit note for an approved adjustment on a customer invoice. */
function oxyfitCreditNotePdf(PDO $db, array $invoice, array $adj): string {
    if (($adj['adjustmentType'] ?? '') !== 'credit_note') throw new InvalidArgumentException('Only credit note adjustments have a credit note document.');
    if (($adj['status'] ?? '') !== 'approved') throw new InvalidArgumentException('A credit note document is only issued once the credit note is approved.');
    $supplier = oxyfitInvoiceSupplierBlock($db, $invoice);
    $amount = round((float)$adj['amount'], 2);
    $taxRate = (float)($invoice['taxRate'] ?? 0);
    // The credit is split in the same tax proportion as the original invoice.
    $invTotal = (float)($invoice['total'] ?? 0);
    $invTax = (float)($invoice['taxAmount'] ?? 0);
    $taxPart = $invTotal > 0 ? round($amount * $invTax / $invTotal, 2) : 0.0;
    $taxLines = [];
    if ($taxPart > 0) {
        $type = (string)($invoice['taxType'] ?? '');
        if ($type === 'intra') { $half = round($taxPart / 2, 2); $taxLines = [['CGST', $half], ['SGST', round($taxPart - $half, 2)]]; }
        elseif ($type === 'inter') $taxLines = [['IGST', $taxPart]];
    }
    return oxyfitInvoiceTemplatePdf([
        'documentTitle' => 'CREDIT NOTE',
        'numberLabel' => 'Credit note number',
        'dueDateLabel' => 'Original invoice',
        'totalLabel' => 'TOTAL CREDIT',
        'invoiceNo' => (string)$adj['adjustmentNo'],
        'issueDate' => substr((string)($adj['approvedAt'] ?? $adj['createdAt'] ?? ''), 0, 10),
        'dueDate' => (string)($invoice['invoiceNo'] ?? ''),
        'reference' => 'Against invoice ' . (string)($invoice['invoiceNo'] ?? '') . ' dated ' . substr((string)($invoice['invoiceDate'] ?? ''), 0, 10),
        'currency' => (string)($invoice['currency'] ?? 'INR'),
        'supplierName' => $supplier['supplierName'],
        'supplierTagline' => $supplier['supplierTagline'],
        'supplierGstin' => $supplier['supplierGstin'],
        'placeOfSupply' => oxyfitGstStateLabel((string)($invoice['placeOfSupply'] ?? '')),
        'fromLines' => $supplier['fromLines'],
        'footerLines' => $supplier['footerLines'],
        'toLines' => array_values(array_filter([(string)($invoice['customerName'] ?? ''), (string)($invoice['billingAddress'] ?? ''), !empty($invoice['customerGstin']) ? 'GSTIN ' . $invoice['customerGstin'] : '', (string)($invoice['customerEmail'] ?? '')])),
        'items' => [['description' => 'Credit: ' . trim((string)($adj['reason'] ?? 'Adjustment')), 'quantity' => 1, 'unitPrice' => round($amount - $taxPart, 2), 'amount' => round($amount - $taxPart, 2)]],
        'subtotal' => round($amount - $taxPart, 2),
        'taxRateLabel' => rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.') . '%',
        'taxAmount' => $taxPart,
        'taxLines' => $taxLines,
        'totalDue' => $amount,
        'paymentDetails' => ['This credit note reduces the amount payable on invoice ' . (string)($invoice['invoiceNo'] ?? '') . '.', 'Approved ' . substr((string)($adj['approvedAt'] ?? ''), 0, 10)],
    ]);
}

/** Refund voucher for a completed refund. */
function oxyfitRefundVoucherPdf(PDO $db, array $refund): string {
    if (($refund['status'] ?? '') !== 'succeeded') throw new InvalidArgumentException('A refund voucher is only issued once the refund has completed.');
    $supplier = oxyfitInvoiceSupplierBlock($db, $refund);
    $amount = round((float)$refund['amount'], 2);
    $ref = (string)($refund['providerRefundId'] ?? '') ?: (string)($refund['payoutReference'] ?? '');
    return oxyfitInvoiceTemplatePdf([
        'documentTitle' => 'REFUND VOUCHER',
        'numberLabel' => 'Voucher number',
        'dueDateLabel' => 'Refunded on',
        'billToLabel' => 'REFUNDED TO',
        'totalLabel' => 'AMOUNT REFUNDED',
        'invoiceNo' => 'RFV-' . strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$refund['id']), -10)),
        'issueDate' => substr((string)($refund['completedAt'] ?? $refund['updatedAt'] ?? ''), 0, 10),
        'dueDate' => substr((string)($refund['completedAt'] ?? ''), 0, 10),
        'reference' => 'Original receipt ' . ((string)($refund['invoiceId'] ?? '') ?: (string)$refund['paymentOrderId']),
        'currency' => (string)($refund['currency'] ?? 'INR'),
        'supplierName' => $supplier['supplierName'],
        'supplierTagline' => $supplier['supplierTagline'],
        'supplierGstin' => $supplier['supplierGstin'],
        'fromLines' => $supplier['fromLines'],
        'footerLines' => $supplier['footerLines'],
        'toLines' => oxyfitDocMemberLines($db, (string)$refund['institutionId'], (string)($refund['studentId'] ?? ''), (string)($refund['studentName'] ?? 'Member')),
        'items' => [['description' => 'Refund: ' . trim((string)($refund['reason'] ?? '')), 'quantity' => 1, 'unitPrice' => $amount, 'amount' => $amount]],
        'subtotal' => $amount,
        'taxRateLabel' => '—',
        'taxAmount' => 0,
        'totalDue' => $amount,
        'paymentDetails' => array_values(array_filter([
            'Refunded via ' . ($refund['method'] === 'gateway' ? ucfirst((string)$refund['provider']) : 'manual payout') . ($ref !== '' ? ' | Reference: ' . $ref : ''),
            'Approved by ' . (string)($refund['decidedByName'] ?? '—'),
            'This voucher records money returned. It does not itself adjust tax; a GST adjustment needs a credit note.',
        ])),
    ]);
}
