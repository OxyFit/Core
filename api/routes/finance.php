<?php
// Financial Management, Vendors, Expenses, Ledger, PDF & CSV/Excel Export Routes

require_once __DIR__ . '/../../includes/services/ledger.php';
require_once __DIR__ . '/../../includes/services/pdf.php';
require_once __DIR__ . '/../../includes/services/workflows.php';

function handleFinanceRoutes($path, $method) {
    $db = getDB();

    // Branded payment receipt (download or email) for a recorded fee payment.
    if (preg_match('#^/financials/([A-Za-z0-9_-]+)/receipt-(pdf|email)$#', $path, $rm) && $method === ($rm[2] === 'pdf' ? 'GET' : 'POST')) {
        require_once __DIR__ . '/../../includes/services/documents.php';
        $user = requireAuth();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $fin = oxyfitDocFindReceipt($db, $instId, $rm[1]);
        if (!$fin) jsonError('Receipt not found.', 404);
        if (normalizeRoleKey($user['role'] ?? '') === 'member') {
            $own = array_map('strval', oxyfitPtMemberIdentifiers($db, $user));
            if (!in_array((string)$fin['studentId'], $own, true) || $rm[2] !== 'pdf') jsonError('403 Forbidden. This receipt does not belong to you.', 403);
        } else {
            if (!hasPermission($user, 'financials', 'view') && !isTenantAdmin($user) && !isRootUser($user)) jsonError('403 Forbidden. Missing financials view permission.', 403);
            assertBranchAccess($user, (string)($fin['branchId'] ?? 'HQ'), $instId);
        }
        $pdf = oxyfitReceiptPdf($db, $fin);
        $file = 'Receipt-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', (string)$fin['invoiceId']) . '.pdf';
        if ($rm[2] === 'pdf') {
            logAudit('financials', 'receipt_pdf_downloaded', 'financial', (string)$fin['id'], "Receipt {$fin['invoiceId']} PDF downloaded.", [], $user, $instId, (string)($fin['branchId'] ?? null));
            header('Content-Type: application/pdf');
            header('Content-Disposition: ' . (!empty($_GET['inline']) ? 'inline' : 'attachment') . '; filename="' . $file . '"');
            header('X-Content-Type-Options: nosniff');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
            exit;
        }
        require_once __DIR__ . '/../../includes/services/invoices.php';
        $body = getJsonBody();
        $st = $db->prepare("SELECT email, name FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
        $st->execute([$instId, $fin['studentId'], $fin['studentId']]);
        $mem = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $to = trim((string)($body['email'] ?? ($mem['email'] ?? '')));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) jsonError('The member has no valid email address.', 400);
        $res = oxyfitSendBrandedPdfEmail($db, $instId, (string)($fin['branchId'] ?? 'HQ'), $to, (string)($mem['name'] ?? $fin['studentName'] ?? ''), 'Payment receipt ' . $fin['invoiceId'], '<p>Thank you for your payment. Your receipt <strong>' . htmlspecialchars((string)$fin['invoiceId'], ENT_QUOTES, 'UTF-8') . '</strong> is attached.</p>', $file, $pdf);
        if (empty($res['success'])) jsonError((string)($res['error'] ?? 'Email delivery is not configured.'), 502);
        logAudit('financials', 'receipt_emailed', 'financial', (string)$fin['id'], "Receipt {$fin['invoiceId']} emailed.", ['to' => $to], $user, $instId, (string)($fin['branchId'] ?? null));
        jsonResponse(['success' => true, 'message' => "Receipt emailed to {$to}."]);
    }

    // Server-side totals for the finance overview (period KPIs, six-month trend, per-branch revenue).
    if ($path === '/financials/summary' && $method === 'GET') {
        require_once __DIR__ . '/../../includes/pagination.php';
        $user = requirePermission('financials', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        $where = oxyfitListApplyDateRange($where, $params, $_GET, 'COALESCE(date, createdAt)');
        $paid = "LOWER(COALESCE(status, '')) = 'paid'";
        $st = $db->prepare("SELECT COUNT(*) AS receipts, COALESCE(SUM(COALESCE(finalPaid, amount)), 0) AS recorded, COALESCE(SUM(CASE WHEN {$paid} THEN COALESCE(finalPaid, amount) ELSE 0 END), 0) AS verifiedPaid, COALESCE(SUM(CASE WHEN {$paid} THEN 1 ELSE 0 END), 0) AS verifiedCount, COALESCE(SUM(discount), 0) AS discount FROM financials WHERE {$where}");
        $st->execute($params);
        $totals = array_map('floatval', $st->fetch(PDO::FETCH_ASSOC) ?: []);
        $mParams = [];
        $mWhere = buildScopeWhere($user, '', $mParams, $_GET['branch'] ?? 'all') . " AND {$paid} AND SUBSTR(COALESCE(date, createdAt), 1, 7) >= ?";
        $mParams[] = date('Y-m', strtotime(date('Y-m-01') . ' -11 months'));
        $ms = $db->prepare("SELECT SUBSTR(COALESCE(date, createdAt), 1, 7) AS month, SUM(COALESCE(finalPaid, amount)) AS total FROM financials WHERE {$mWhere} GROUP BY SUBSTR(COALESCE(date, createdAt), 1, 7)");
        $ms->execute($mParams);
        $monthly = [];
        foreach ($ms->fetchAll(PDO::FETCH_ASSOC) as $r) $monthly[(string)$r['month']] = (float)$r['total'];
        $bParams = [];
        $bWhere = buildScopeWhere($user, '', $bParams, $_GET['branch'] ?? 'all') . " AND {$paid}";
        $bWhere = oxyfitListApplyDateRange($bWhere, $bParams, $_GET, 'COALESCE(date, createdAt)');
        $bs = $db->prepare("SELECT COALESCE(branchId, '') AS branchId, SUM(COALESCE(finalPaid, amount)) AS total, COUNT(*) AS receipts FROM financials WHERE {$bWhere} GROUP BY COALESCE(branchId, '')");
        $bs->execute($bParams);
        $byBranch = [];
        foreach ($bs->fetchAll(PDO::FETCH_ASSOC) as $r) $byBranch[(string)$r['branchId']] = ['total' => (float)$r['total'], 'receipts' => (int)$r['receipts']];
        jsonResponse(['success' => true, 'summary' => $totals + ['monthlyVerified' => $monthly, 'byBranch' => $byBranch]]);
    }

    // Single receipt by internal id or invoice number (same scope rules as the list).
    if (preg_match('#^/financials/([A-Za-z0-9_.-]{1,80})$#', $path, $fm) && $method === 'GET' && $fm[1] !== 'summary') {
        $user = requirePermission('financials', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, 'all');
        $stmt = $db->prepare("SELECT * FROM financials WHERE ({$where}) AND (id = ? OR invoiceId = ?) LIMIT 1");
        $stmt->execute(array_merge($params, [$fm[1], $fm[1]]));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) jsonError('Receipt not found.', 404);
        jsonResponse(['success' => true, 'financial' => $row]);
    }

    // 1. Financials (Tuition, Admission, Exam & Other Income)
    if ($path === '/financials') {
        if ($method === 'GET') {
            require_once __DIR__ . '/../../includes/pagination.php';
            $user = requirePermission('financials', 'view');
            $p = oxyfitListParams($_GET, [
                'date' => 'COALESCE(date, createdAt)', 'createdAt' => 'createdAt', 'amount' => 'COALESCE(finalPaid, amount)',
                'studentName' => 'studentName', 'invoiceId' => 'invoiceId', 'status' => 'status', 'paymentMethod' => 'paymentMethod',
            ], 'createdAt');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            $where = oxyfitListApplyDateRange($where, $params, $_GET, 'COALESCE(date, createdAt)');
            foreach (['status' => 'status', 'method' => 'paymentMethod', 'studentId' => 'studentId', 'category' => 'category'] as $key => $col) {
                $v = trim((string)($_GET[$key] ?? ''));
                if ($v === '' || $v === 'all') continue;
                if ($key === 'status' && strtolower($v) === 'refunded') {
                    $where .= " AND (LOWER(COALESCE(status, '')) = 'refunded' OR COALESCE(refundedAmount, 0) > 0)";
                    continue;
                }
                $where .= " AND LOWER(COALESCE({$col}, '')) = ?";
                $params[] = strtolower(substr($v, 0, 80));
            }
            $where = oxyfitListApplySearch($where, $params, $p['q'], ['invoiceId', 'id', 'studentName', 'studentId', 'category', 'paymentMethod', 'transactionRef']);
            $page = oxyfitListPage($db, 'financials', $where, $params, $p);
            $sum = $db->prepare("SELECT COALESCE(SUM(COALESCE(finalPaid, amount)), 0) AS recorded, COALESCE(SUM(CASE WHEN LOWER(COALESCE(status, '')) = 'paid' THEN COALESCE(finalPaid, amount) ELSE 0 END), 0) AS verifiedPaid, COALESCE(SUM(discount), 0) AS discount FROM financials WHERE {$where}");
            $sum->execute($params);
            jsonResponse(['success' => true, 'financials' => $page['rows'], 'pagination' => $page['pagination'], 'totals' => array_map('floatval', $sum->fetch(PDO::FETCH_ASSOC) ?: [])]);
        }
        if ($method === 'POST') {
            $user = requirePermission('financials', 'create');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $branchId = oxyfitNormalizeBranchId($db, $body['branchId'] ?? ($user['branchId'] ?? ''), $instId);
            $studentId = trim((string)($body['studentId'] ?? ''));

            $date = trim((string)($body['date'] ?? ''));
            if ($date === '') $date = date('Y-m-d');
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($date)) {
                jsonError('Invalid transaction date. Expected YYYY-MM-DD.', 400);
            }
            $dueDate = trim((string)($body['dueDate'] ?? ''));
            if ($dueDate === '') $dueDate = $date;
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($dueDate)) {
                jsonError('Invalid due date. Expected YYYY-MM-DD.', 400);
            }
            $status = trim((string)($body['status'] ?? 'Paid'));
            if ($status === '') $status = 'Paid';

            assertBranchAccess($user, $branchId, $instId);

            $postedFeeType = strtolower(trim((string)($body['feeType'] ?? 'tuition')));
            if ($postedFeeType === 'admission') {
                oxyfitRequireModuleEnabled($db, 'admissions', $instId);
            } elseif ($postedFeeType === 'exam') {
                oxyfitRequireModuleEnabled($db, 'exams', $instId);
            }

            // If a real student record exists, enforce branch access against the student's own branch.
            $studentLookup = null;
            if ($studentId !== '') {
                $sLookup = $db->prepare("SELECT * FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
                $sLookup->execute([$studentId, $studentId, $instId]);
                $studentLookup = $sLookup->fetch();
                if ($studentLookup) {
                    assertBranchAccess($user, $studentLookup['branchId'] ?? $branchId, $instId);
                }
            }

            $couponClaim = null;
            $couponCode = trim((string)($body['couponCode'] ?? ''));
            if ($couponCode !== '') {
                require_once __DIR__ . '/../../includes/services/coupons.php';
                if ((float)($body['discount'] ?? 0) > 0) jsonError('Use either a coupon or a manual discount, not both.', 400);
                $feeType = strtolower((string)($body['feeType'] ?? ''));
                $isMembershipFee = in_array($feeType, ['admission', 'membership_renewal', 'monthly', 'quarterly', 'half_yearly', 'halfyearly', 'yearly', 'annual', 'tuition'], true);
                try {
                    $couponClaim = oxyfitCouponClaim($db, $user, $couponCode, [
                        'amount' => (float)($body['origAmount'] ?? $body['amount'] ?? 0), 'branchId' => $branchId,
                        'appliesTo' => $isMembershipFee ? 'membership' : 'any',
                        'audience' => $feeType === 'admission' ? 'new_member' : ($feeType === 'membership_renewal' ? 'renewal' : ''),
                        'customerId' => $studentId, 'customerName' => $body['studentName'] ?? ($studentLookup['name'] ?? ''),
                    ]);
                } catch (InvalidArgumentException $ce) {
                    jsonError(oxyfitPublicErrorMessage($ce), 400);
                }
                $body['discount'] = $couponClaim['discountAmount'];
                $body['finalPaid'] = null;
                $body['notes'] = trim((string)($body['notes'] ?? '') . ' Coupon ' . $couponClaim['code'] . ' applied.');
            }

            try {
                $res = recordFeePaymentTransaction([
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'studentId' => $studentId,
                    'studentName' => $body['studentName'] ?? ($studentLookup['name'] ?? 'Student'),
                    'feeType' => $body['feeType'] ?? 'tuition',
                    'category' => $body['category'] ?? 'Tuition Fee',
                    'origAmount' => $body['origAmount'] ?? $body['amount'] ?? 0,
                    'discount' => $body['discount'] ?? 0,
                    'finalPaid' => $body['finalPaid'] ?? null,
                    'paymentMethod' => $body['paymentMethod'] ?? 'Cash',
                    'transactionRef' => $body['transactionRef'] ?? '',
                    'notes' => $body['notes'] ?? '',
                    'date' => $date,
                    'dueDate' => $dueDate,
                    'status' => $status
                ], $user);
                if ($couponClaim) oxyfitCouponFinalizeClaim($db, $couponClaim, 'receipt', (string)$res['invoiceId']);

                $membershipResult = null;
                if (($body['feeType'] ?? '') === 'membership_renewal' && $studentLookup && strcasecmp($status, 'Paid') === 0) {
                    require_once __DIR__ . '/../../includes/services/memberships.php';
                    try {
                        $membershipResult = oxyfitMembershipRenew($db, $studentLookup, ['plan' => $body['membershipPlan'] ?? ($studentLookup['membershipPlan'] ?? ''), 'sourceRef' => 'receipt:' . $res['invoiceId'], 'amount' => $res['finalPaid'] ?? 0], $user);
                    } catch (InvalidArgumentException $me) {
                        $membershipResult = ['error' => oxyfitPublicErrorMessage($me)];
                    }
                }

                // Fire fee_paid notification + workflow (WhatsApp mandatory + Email if valid)
                try {
                    $sStmt = $db->prepare("SELECT name, parentName, phone, email, dueAmount FROM students WHERE studentId = ? AND institutionId = ?");
                    $sStmt->execute([$studentId, $instId]);
                    $stRow = $sStmt->fetch();
                    if ($stRow) {
                        triggerWorkflowEvent($db, 'fee_paid', [
                            'institutionId' => $instId,
                            'branchId' => $branchId,
                            'entityId' => $res['invoiceId'],
                            'recipientName' => $stRow['parentName'] ?: $stRow['name'],
                            'recipientPhone' => $stRow['phone'] ?? '',
                            'recipientEmail' => $stRow['email'] ?? '',
                            'variables' => [
                                'studentName' => $stRow['name'],
                                'parentName' => $stRow['parentName'] ?: $stRow['name'],
                                'paymentAmount' => '₹' . number_format((float)$res['finalPaid'], 2),
                                'outstandingBalance' => '₹' . number_format((float)($stRow['dueAmount'] ?? 0), 2),
                                'receiptLink' => "#receipt={$res['invoiceId']}"
                            ]
                        ]);
                    }
                } catch (Throwable $we) {}

                jsonResponse(['success' => true, 'invoice' => $res, 'membership' => $membershipResult, 'coupon' => $couponClaim, 'message' => "Payment recorded: Invoice #{$res['invoiceId']}" . ($couponClaim ? " (coupon {$couponClaim['code']}: −" . number_format($couponClaim['discountAmount'], 2) . ')' : '') . (!empty($membershipResult['membership']['expiresAt']) ? "; membership valid until {$membershipResult['membership']['expiresAt']}" : '')]);
            } catch (Exception $e) {
                if ($couponClaim && empty($res['invoiceId'])) oxyfitCouponReleaseClaim($db, $user, $couponClaim);
                jsonError(oxyfitPublicErrorMessage($e), 400);
            }
        }
    }

    // 2. Email Receipt Endpoint
    if ($path === '/email-receipt' && $method === 'POST') {
        $user = requirePermission('financials', 'view');
        $body = getJsonBody();
        $instId = $user['institutionId'] ?? 'inst_default';

        $invInput = $body['invoiceObj'] ?? [];
        $invoiceKey = trim((string)($body['invoiceId'] ?? ($invInput['invoiceId'] ?? ($invInput['id'] ?? ''))));
        if ($invoiceKey === '') {
            jsonError('Invoice ID is required.', 400);
        }

        $invStmt = $db->prepare("SELECT * FROM financials WHERE institutionId = ? AND (invoiceId = ? OR id = ?) LIMIT 1");
        $invStmt->execute([$instId, $invoiceKey, $invoiceKey]);
        $invRow = $invStmt->fetch();
        if (!$invRow) {
            jsonError('Receipt/invoice not found.', 404);
        }
        assertBranchAccess($user, $invRow['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId)), $instId);

        $studentRow = null;
        $invStudentId = trim((string)($invRow['studentId'] ?? ''));
        if ($invStudentId !== '') {
            $stStmt = $db->prepare("SELECT id, studentId, name, email, branchId FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
            $stStmt->execute([$instId, $invStudentId, $invStudentId]);
            $studentRow = $stStmt->fetch();
        }

        $email = trim((string)($studentRow['email'] ?? ''));
        if ($email === '') {
            jsonError('No student email address is on file for this receipt.', 400);
        }
        $name = trim((string)($invRow['studentName'] ?? '')) ?: trim((string)($studentRow['name'] ?? 'Athlete'));
        $invId = trim((string)($invRow['invoiceId'] ?? '')) ?: (string)$invRow['id'];
        $amount = (float)($invRow['finalPaid'] ?? $invRow['amount'] ?? 0);
        $origAmount = (float)($invRow['origAmount'] ?? $invRow['amount'] ?? $amount);
        $discount = max(0.0, (float)($invRow['discount'] ?? 0));
        $method = trim((string)($invRow['paymentMethod'] ?? '')) ?: 'Online';
        $payDate = trim((string)($invRow['date'] ?? ''));
        $category = trim((string)($invRow['category'] ?? '')) ?: 'Membership Fee';
        $status = strtoupper(trim((string)($invRow['status'] ?? 'Paid'))) ?: 'PAID';
        $branchId = $invRow['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        $taxRate = (float)($invRow['taxRate'] ?? 0);
        $taxAmt = (float)($invRow['taxAmount'] ?? 0);
        $hasTax = $taxRate > 0 && $taxAmt > 0;
        $taxLabel = trim((string)($invRow['taxLabel'] ?? '')) ?: 'GST';
        $taxId = trim((string)($invRow['taxId'] ?? ''));
        $taxable = $hasTax ? (float)($invRow['taxableAmount'] ?? ($amount - $taxAmt)) : $amount;
        $isGst = strcasecmp($taxLabel, 'GST') === 0;

        $orgStmt = $db->prepare("SELECT * FROM institutions WHERE id = ? LIMIT 1");
        $orgStmt->execute([$instId]);
        $org = $orgStmt->fetch() ?: [];
        $brStmt = $db->prepare("SELECT * FROM branches WHERE (id = ? OR code = ?) AND institutionId = ? LIMIT 1");
        $brStmt->execute([$branchId, $branchId, $instId]);
        $branch = $brStmt->fetch() ?: [];
        $orgName = trim((string)($org['receiptHeader'] ?? '')) ?: (trim((string)($org['name'] ?? '')) ?: 'OxyFit');
        $legalName = trim((string)($org['legalName'] ?? ''));
        $orgAddress = trim(implode(', ', array_filter([$org['address'] ?? '', $org['city'] ?? '', $org['state'] ?? ''])));
        $orgContact = trim(implode(' • ', array_filter([$org['phone'] ?? '', $org['email'] ?? ''])));
        $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $inr = static fn($v) => '₹' . number_format((float)$v, 2);

        $rowsHtml = '<tr><td style="padding:8px 0;border-bottom:1px solid #e2e8f0;">' . $e($category) . '</td>'
            . '<td style="padding:8px 0;border-bottom:1px solid #e2e8f0;text-align:right;font-family:monospace;">' . $e($inr($origAmount)) . '</td></tr>';
        if ($discount > 0) {
            $rowsHtml .= '<tr><td style="padding:8px 0;border-bottom:1px solid #e2e8f0;color:#475569;">Discount</td>'
                . '<td style="padding:8px 0;border-bottom:1px solid #e2e8f0;text-align:right;font-family:monospace;color:#475569;">- ' . $e($inr($discount)) . '</td></tr>';
        }
        if ($hasTax) {
            $rowsHtml .= '<tr><td style="padding:8px 0 4px;color:#475569;">Taxable value</td>'
                . '<td style="padding:8px 0 4px;text-align:right;font-family:monospace;">' . $e($inr($taxable)) . '</td></tr>';
            if ($isGst) {
                $half = round($taxAmt / 2, 2);
                $rowsHtml .= '<tr><td style="padding:2px 0;color:#475569;">CGST @ ' . $e($taxRate / 2) . '%</td><td style="padding:2px 0;text-align:right;font-family:monospace;">' . $e($inr($half)) . '</td></tr>'
                    . '<tr><td style="padding:2px 0;color:#475569;">SGST @ ' . $e($taxRate / 2) . '%</td><td style="padding:2px 0;text-align:right;font-family:monospace;">' . $e($inr($taxAmt - $half)) . '</td></tr>';
            } else {
                $rowsHtml .= '<tr><td style="padding:2px 0;color:#475569;">' . $e($taxLabel) . ' @ ' . $e($taxRate) . '%</td><td style="padding:2px 0;text-align:right;font-family:monospace;">' . $e($inr($taxAmt)) . '</td></tr>';
            }
        }

        $contentHtml = '<div style="font-family:Arial,Helvetica,sans-serif;color:#0f172b;max-width:680px;margin:0 auto;background:#ffffff;">'
            . '<div style="border-bottom:3px solid #DA092D;padding-bottom:14px;margin-bottom:18px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
            . '<td style="vertical-align:top;">'
            . '<div style="font-size:20px;font-weight:800;color:#0f172b;">' . $e($orgName) . '</div>'
            . ($legalName !== '' && $legalName !== $orgName ? '<div style="font-size:12px;color:#475569;margin-top:2px;">' . $e($legalName) . '</div>' : '')
            . ($orgAddress !== '' ? '<div style="font-size:11px;color:#64748b;margin-top:2px;">' . $e($orgAddress) . '</div>' : '')
            . ($orgContact !== '' ? '<div style="font-size:11px;color:#64748b;margin-top:2px;">' . $e($orgContact) . '</div>' : '')
            . ($hasTax && $taxId !== '' ? '<div style="font-size:11px;color:#334155;margin-top:4px;font-weight:700;">' . $e($isGst ? 'GSTIN' : $taxLabel . ' No.') . ': ' . $e($taxId) . '</div>' : '')
            . '</td><td style="text-align:right;vertical-align:top;">'
            . '<div style="font-size:10px;letter-spacing:1.4px;text-transform:uppercase;color:#64748b;font-weight:700;">' . ($hasTax ? 'Tax Invoice' : 'Payment Receipt') . '</div>'
            . '<div style="font-family:monospace;font-size:16px;font-weight:800;color:#0f172b;margin-top:2px;">' . $e($invId) . '</div>'
            . ($payDate !== '' ? '<div style="font-size:11px;color:#64748b;margin-top:2px;">' . $e($payDate) . '</div>' : '')
            . '<div style="display:inline-block;margin-top:6px;padding:3px 8px;border:1px solid #059669;border-radius:6px;font-size:10px;font-weight:800;color:#047857;">' . $e($status) . '</div>'
            . '</td></tr></table></div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:16px;"><tr>'
            . '<td style="vertical-align:top;width:55%;"><div style="font-size:10px;letter-spacing:1.2px;text-transform:uppercase;color:#94a3b8;font-weight:700;">Received from</div>'
            . '<div style="font-size:15px;font-weight:800;color:#0f172b;margin-top:2px;">' . $e($name) . '</div>'
            . '<div style="font-family:monospace;font-size:11px;color:#64748b;">' . $e($invRow['studentId'] ?? '') . '</div></td>'
            . '<td style="vertical-align:top;text-align:right;width:45%;"><div style="font-size:10px;letter-spacing:1.2px;text-transform:uppercase;color:#94a3b8;font-weight:700;">Payment details</div>'
            . '<div style="font-size:12px;font-weight:700;color:#0f172b;margin-top:2px;">' . $e($method) . '</div>'
            . (!empty($invRow['transactionRef']) ? '<div style="font-family:monospace;font-size:11px;color:#64748b;">Ref ' . $e($invRow['transactionRef']) . '</div>' : '')
            . (!empty($branch['name']) ? '<div style="font-size:11px;color:#64748b;">Branch ' . $e($branch['name']) . '</div>' : '')
            . '</td></tr></table>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:12px;">'
            . '<thead><tr><th style="text-align:left;padding:6px 0;border-bottom:2px solid #0f172b;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:#64748b;">Description</th>'
            . '<th style="text-align:right;padding:6px 0;border-bottom:2px solid #0f172b;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:#64748b;">Amount</th></tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody>'
            . '<tfoot><tr><td style="padding:12px 0 4px;font-size:14px;font-weight:800;">Total received</td>'
            . '<td style="padding:12px 0 4px;text-align:right;font-size:14px;font-weight:800;font-family:monospace;">' . $e($inr($amount)) . '</td></tr></tfoot></table>'
            . ($hasTax ? '<div style="font-size:11px;color:#64748b;margin-top:4px;">Amount inclusive of ' . $e($taxLabel) . '.</div>' : '')
            . '<div style="border-top:1px solid #e2e8f0;margin-top:20px;padding-top:12px;font-size:11px;color:#64748b;">'
            . (!empty($org['receiptFooter']) ? '<div style="margin-bottom:4px;">' . $e($org['receiptFooter']) . '</div>' : '')
            . '<div>This is a computer-generated ' . ($hasTax ? 'tax invoice' : 'receipt') . ' and does not require a signature.</div>'
            . '<div style="margin-top:8px;font-weight:700;color:#334155;">' . $e($orgName) . ' — Authorised</div>'
            . '</div></div>';

        $res = dispatchAutomatedEmail([
            'institutionId' => $instId,
            'branchId' => $branchId,
            'category' => 'receipt',
            'targetEmail' => $email,
            'targetName' => $name,
            'subject' => ($hasTax ? 'Official Tax Invoice #' : 'Official Payment Receipt #') . $invId . ' - ' . $orgName,
            'subtitle' => $category . ' payment confirmation',
            'contentHtml' => $contentHtml,
            'triggeredBy' => $user['username']
        ]);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    // 2b. Email Payslip Endpoint
    if ($path === '/email-payslip' && $method === 'POST') {
        $user = requirePermission('financials', 'view');
        $body = getJsonBody();
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $salInput = is_array($body['payslip'] ?? null) ? $body['payslip'] : [];
        $salKey = trim((string)($body['invoiceId'] ?? ($body['id'] ?? ($salInput['invoiceId'] ?? ($salInput['id'] ?? '')))));
        if ($salKey === '') jsonError('Payslip ID is required.', 400);

        $salStmt = $db->prepare("SELECT * FROM staff_salaries WHERE institutionId = ? AND (invoiceId = ? OR id = ?) LIMIT 1");
        $salStmt->execute([$instId, $salKey, $salKey]);
        $sal = $salStmt->fetch();
        if (!$sal) jsonError('Payslip not found.', 404);
        $branchId = $sal['branchId'] ?? ($user['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
        assertBranchAccess($user, $branchId, $instId);

        $staffRow = null;
        $staffKey = trim((string)($sal['staffId'] ?? ''));
        if ($staffKey !== '') {
            $uStmt = $db->prepare("SELECT id, staffId, name, email, role, designation, department, branchId, joiningDate FROM users WHERE institutionId = ? AND (staffId = ? OR id = ? OR username = ?) LIMIT 1");
            $uStmt->execute([$instId, $staffKey, $staffKey, $staffKey]);
            $staffRow = $uStmt->fetch() ?: null;
        }
        $email = trim((string)($staffRow['email'] ?? ''));
        if ($email === '') jsonError('No email address is on file for this staff member.', 400);
        $name = trim((string)($sal['staffName'] ?? '')) ?: trim((string)($staffRow['name'] ?? 'Staff Member'));
        $payslipNo = trim((string)($sal['invoiceId'] ?? '')) ?: (string)$sal['id'];
        $month = trim((string)($sal['month'] ?? ''));
        $base = round((float)($sal['baseSalary'] ?? 0), 2);
        $bonus = round((float)($sal['bonus'] ?? 0), 2);
        $deductions = round((float)($sal['deductions'] ?? 0), 2);
        $gross = round($base + $bonus, 2);
        $net = round((float)($sal['paidAmount'] ?? max(0, $gross - $deductions)), 2);
        $method = trim((string)($sal['paymentMethod'] ?? '')) ?: 'Bank Direct Transfer';
        $payDate = trim((string)($sal['paymentDate'] ?? ''));
        $roleLabel = trim((string)($staffRow['designation'] ?? '')) ?: ucwords(str_replace('_', ' ', (string)($sal['role'] ?? 'Staff')));
        $empCode = trim((string)($sal['staffId'] ?? '')) ?: trim((string)($staffRow['staffId'] ?? ''));

        $orgStmt = $db->prepare("SELECT * FROM institutions WHERE id = ? LIMIT 1");
        $orgStmt->execute([$instId]);
        $org = $orgStmt->fetch() ?: [];
        $brStmt = $db->prepare("SELECT * FROM branches WHERE (id = ? OR code = ?) AND institutionId = ? LIMIT 1");
        $brStmt->execute([$branchId, $branchId, $instId]);
        $branch = $brStmt->fetch() ?: [];
        $orgName = trim((string)($org['receiptHeader'] ?? '')) ?: (trim((string)($org['name'] ?? '')) ?: 'OxyFit');
        $orgAddress = trim(implode(', ', array_filter([$org['address'] ?? '', $org['city'] ?? '', $org['state'] ?? ''])));
        $orgContact = trim(implode(' • ', array_filter([$org['phone'] ?? '', $org['email'] ?? ''])));
        $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $inr = static fn($v) => '₹' . number_format((float)$v, 2);
        $branchName = trim((string)($branch['name'] ?? '')) ?: $branchId;
        $rowHtml = static function ($label, $value, $e, $inr, $muted = false) {
            return '<tr><td style="padding:7px 0;border-bottom:1px solid #e2e8f0;color:' . ($muted ? '#64748b' : '#0f172b') . ';">' . $e($label) . '</td>'
                . '<td style="padding:7px 0;border-bottom:1px solid #e2e8f0;text-align:right;font-family:monospace;color:' . ($muted ? '#64748b' : '#0f172b') . ';">' . $e($inr($value)) . '</td></tr>';
        };
        $earnRows = $rowHtml('Basic Salary', $base, $e, $inr);
        if ($bonus > 0) $earnRows .= $rowHtml('Bonus / Incentive', $bonus, $e, $inr);
        $dedRows = $deductions > 0 ? $rowHtml('Deductions', $deductions, $e, $inr, true) : '<tr><td style="padding:7px 0;color:#64748b;">Deductions</td><td style="padding:7px 0;text-align:right;font-family:monospace;color:#64748b;">' . $e($inr(0)) . '</td></tr>';
        $metaRow = static function ($label, $value, $e) {
            return '<tr><td style="padding:3px 0;color:#94a3b8;font-size:10px;text-transform:uppercase;letter-spacing:1px;font-weight:700;width:38%;">' . $e($label) . '</td><td style="padding:3px 0;color:#0f172b;font-size:12px;font-weight:600;">' . $e($value) . '</td></tr>';
        };

        $contentHtml = '<div style="font-family:Arial,Helvetica,sans-serif;color:#0f172b;max-width:680px;margin:0 auto;background:#ffffff;">'
            . '<div style="border-bottom:3px solid #DA092D;padding-bottom:14px;margin-bottom:18px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
            . '<td style="vertical-align:top;">'
            . '<div style="font-size:20px;font-weight:800;color:#0f172b;">' . $e($orgName) . '</div>'
            . ($orgAddress !== '' ? '<div style="font-size:11px;color:#64748b;margin-top:2px;">' . $e($orgAddress) . '</div>' : '')
            . ($orgContact !== '' ? '<div style="font-size:11px;color:#64748b;margin-top:2px;">' . $e($orgContact) . '</div>' : '')
            . '</td><td style="text-align:right;vertical-align:top;">'
            . '<div style="font-size:10px;letter-spacing:1.4px;text-transform:uppercase;color:#64748b;font-weight:700;">Employee Payslip</div>'
            . '<div style="font-family:monospace;font-size:16px;font-weight:800;color:#0f172b;margin-top:2px;">' . $e($payslipNo) . '</div>'
            . ($month !== '' ? '<div style="font-size:11px;color:#64748b;margin-top:2px;">Payroll period: ' . $e($month) . '</div>' : '')
            . '<div style="display:inline-block;margin-top:6px;padding:3px 8px;border:1px solid #059669;border-radius:6px;font-size:10px;font-weight:800;color:#047857;">PAID</div>'
            . '</td></tr></table></div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:18px;"><tr>'
            . '<td style="vertical-align:top;width:50%;padding-right:12px;"><div style="font-size:10px;letter-spacing:1.2px;text-transform:uppercase;color:#94a3b8;font-weight:700;margin-bottom:4px;">Employee details</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . $metaRow('Name', $name, $e)
            . $metaRow('Employee ID', $empCode !== '' ? $empCode : '—', $e)
            . $metaRow('Designation', $roleLabel, $e)
            . $metaRow('Branch', $branchName, $e)
            . '</table></td>'
            . '<td style="vertical-align:top;width:50%;padding-left:12px;"><div style="font-size:10px;letter-spacing:1.2px;text-transform:uppercase;color:#94a3b8;font-weight:700;margin-bottom:4px;">Payment details</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">'
            . $metaRow('Payment Method', $method, $e)
            . $metaRow('Payment Date', $payDate !== '' ? $payDate : '—', $e)
            . $metaRow('Payroll Month', $month !== '' ? $month : '—', $e)
            . $metaRow('Status', 'PAID', $e)
            . '</table></td></tr></table>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:12px;margin-bottom:14px;">'
            . '<thead><tr><th style="text-align:left;padding:6px 0;border-bottom:2px solid #0f172b;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:#64748b;">Earnings</th>'
            . '<th style="text-align:right;padding:6px 0;border-bottom:2px solid #0f172b;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:#64748b;">Amount</th></tr></thead>'
            . '<tbody>' . $earnRows . '</tbody>'
            . '<tfoot><tr><td style="padding:8px 0 3px;font-weight:700;color:#334155;">Gross Pay</td><td style="padding:8px 0 3px;text-align:right;font-family:monospace;font-weight:700;">' . $e($inr($gross)) . '</td></tr></tfoot></table>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:12px;">'
            . '<thead><tr><th style="text-align:left;padding:6px 0;border-bottom:2px solid #0f172b;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:#64748b;">Deductions</th>'
            . '<th style="text-align:right;padding:6px 0;border-bottom:2px solid #0f172b;font-size:10px;text-transform:uppercase;letter-spacing:1px;color:#64748b;">Amount</th></tr></thead>'
            . '<tbody>' . $dedRows . '</tbody>'
            . '<tfoot><tr><td style="padding:12px 0 4px;font-size:14px;font-weight:800;">Net Pay</td>'
            . '<td style="padding:12px 0 4px;text-align:right;font-size:14px;font-weight:800;font-family:monospace;">' . $e($inr($net)) . '</td></tr></tfoot></table>'
            . '<div style="border-top:1px solid #e2e8f0;margin-top:20px;padding-top:12px;font-size:11px;color:#64748b;">'
            . (!empty($org['receiptFooter']) ? '<div style="margin-bottom:4px;">' . $e($org['receiptFooter']) . '</div>' : '')
            . '<div>This is a computer-generated payslip and does not require a signature.</div>'
            . '<div style="margin-top:8px;font-weight:700;color:#334155;">' . $e($orgName) . ' — Authorised Payroll</div>'
            . '</div></div>';

        $res = dispatchAutomatedEmail([
            'institutionId' => $instId,
            'branchId' => $branchId,
            'category' => 'payslip',
            'targetEmail' => $email,
            'targetName' => $name,
            'subject' => 'Payslip ' . $payslipNo . ($month !== '' ? ' — ' . $month : '') . ' — ' . $orgName,
            'subtitle' => 'Salary payslip for ' . ($month !== '' ? $month : 'this period'),
            'contentHtml' => $contentHtml,
            'triggeredBy' => $user['username']
        ]);
        jsonResponse($res, !empty($res['success']) ? 200 : 400);
    }

    // 3. Vendors Management
    if ($path === '/vendors') {
        if ($method === 'GET') {
            $user = requirePermission('expenses', 'view');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            $stmt = $db->prepare("SELECT * FROM vendors WHERE {$where} ORDER BY name ASC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'vendors' => $stmt->fetchAll()]);
        }
        if ($method === 'POST' || $method === 'PUT') {
            $user = requirePermission('expenses', $method === 'PUT' ? 'edit' : 'create');
            $body = getJsonBody();
            $name = trim($body['name'] ?? '');
            if ($name === '') jsonError('Vendor name is required.');
            $instId = $user['institutionId'] ?? 'inst_default';
            $providedId = trim((string)($body['id'] ?? ''));
            if ($providedId !== '' && !preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $providedId)) {
                jsonError('Invalid vendor ID format.', 400);
            }

            $existing = null;
            if ($providedId !== '') {
                $chk = $db->prepare("SELECT * FROM vendors WHERE id = ? LIMIT 1");
                $chk->execute([$providedId]);
                $existing = $chk->fetch() ?: null;
            }
            if ($existing && ($existing['institutionId'] ?? '') !== $instId && !isRootUser($user)) {
                jsonError('403 Forbidden. Cross-tenant vendor modification denied.', 403);
            }

            if ($method === 'PUT' && !$existing) {
                jsonError('Vendor not found.', 404);
            }

            if ($existing) {
                $targetInstId = $existing['institutionId'];
                assertBranchAccess($user, $existing['branchId'] ?? '', $targetInstId);
                $branchId = trim((string)($body['branchId'] ?? '')) ?: ($existing['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
                assertBranchAccess($user, $branchId, $targetInstId);
                $db->prepare("UPDATE vendors SET branchId = ?, name = ?, category = ?, phone = ?, email = ?, gstNumber = ?, address = ?, status = ? WHERE id = ? AND institutionId = ?")
                   ->execute([
                       $branchId,
                       $name,
                       trim($body['category'] ?? ($existing['category'] ?? 'General')),
                       trim($body['phone'] ?? ($existing['phone'] ?? '')),
                       trim($body['email'] ?? ($existing['email'] ?? '')),
                       trim($body['gstNumber'] ?? ($existing['gstNumber'] ?? '')),
                       trim($body['address'] ?? ($existing['address'] ?? '')),
                       trim((string)($body['status'] ?? ($existing['status'] ?? 'active'))) ?: 'active',
                       $existing['id'],
                       $targetInstId
                   ]);
                $id = $existing['id'];
                logAudit('expenses', 'vendor_saved', 'vendor', $id, "Updated vendor '{$name}'.", [], $user, $targetInstId, $branchId);
            } else {
                $branchId = oxyfitNormalizeBranchId($db, $body['branchId'] ?? ($user['branchId'] ?? ''), $instId);
                assertBranchAccess($user, $branchId, $instId);
                $id = $providedId !== '' ? $providedId : generateUuid('vnd');
                $db->prepare("INSERT INTO vendors (id, institutionId, branchId, name, category, phone, email, gstNumber, address, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                   ->execute([
                       $id,
                       $instId,
                       $branchId,
                       $name,
                       trim($body['category'] ?? 'General'),
                       trim($body['phone'] ?? ''),
                       trim($body['email'] ?? ''),
                       trim($body['gstNumber'] ?? ''),
                       trim($body['address'] ?? ''),
                       trim((string)($body['status'] ?? 'active')) ?: 'active',
                       gmdate('c')
                   ]);
                logAudit('expenses', 'vendor_saved', 'vendor', $id, "Saved vendor '{$name}'.", [], $user, $instId, $branchId);
            }

            $params = [];
            $where = buildScopeWhere($user, '', $params, 'all');
            $vStmt = $db->prepare("SELECT * FROM vendors WHERE {$where} ORDER BY name ASC");
            $vStmt->execute($params);
            jsonResponse(['success' => true, 'vendors' => $vStmt->fetchAll(), 'message' => 'Vendor saved.']);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('expenses', 'delete');
            $id = trim($_GET['id'] ?? '');
            if ($id === '') jsonError('Vendor ID is required.', 400);
            $instId = $user['institutionId'] ?? 'inst_default';
            $vStmt = $db->prepare("SELECT * FROM vendors WHERE id = ? AND institutionId = ? LIMIT 1");
            $vStmt->execute([$id, $instId]);
            $vendor = $vStmt->fetch();
            if (!$vendor) jsonError('Vendor not found.', 404);
            assertBranchAccess($user, $vendor['branchId'] ?? '', $instId);
            $db->prepare("DELETE FROM vendors WHERE id = ? AND institutionId = ?")->execute([$id, $instId]);
            logAudit('expenses', 'vendor_deleted', 'vendor', $id, "Deleted vendor '{$vendor['name']}'.", [], $user, $instId, $vendor['branchId'] ?? null);
            jsonResponse(['success' => true, 'message' => 'Vendor deleted.']);
        }
    }

    // 4. Expenses Management & Approval
    if ($path === '/expenses') {
        if ($method === 'GET') {
            $user = requirePermission('expenses', 'view');
            $params = [];
            $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
            $stmt = $db->prepare("SELECT * FROM expenses WHERE {$where} ORDER BY date DESC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'expenses' => $stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            $user = requirePermission('expenses', 'create');
            $body = getJsonBody();
            $instId = $user['institutionId'] ?? 'inst_default';
            $branchId = oxyfitNormalizeBranchId($db, $body['branchId'] ?? ($user['branchId'] ?? ''), $instId);
            assertBranchAccess($user, $branchId, $instId);

            $date = trim((string)($body['date'] ?? ''));
            if ($date === '') $date = date('Y-m-d');
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($date)) {
                jsonError('Invalid expense date. Expected YYYY-MM-DD.', 400);
            }

            // Only approvers can mark directly approved if approval workflow is used, default approved for admin/manager
            $canApprove = hasPermission($user, 'expenses', 'approve');
            $requestedApproval = strtolower(trim((string)($body['approvalStatus'] ?? 'approved')));
            if ($canApprove) {
                $approvalStatus = in_array($requestedApproval, ['approved', 'pending'], true) ? $requestedApproval : 'approved';
            } else {
                $approvalStatus = 'pending';
            }

            $vendorId = trim((string)($body['vendorId'] ?? ''));
            $vendorName = trim((string)($body['vendor'] ?? ''));
            if ($vendorId !== '') {
                $vStmt = $db->prepare("SELECT * FROM vendors WHERE id = ? AND institutionId = ? LIMIT 1");
                $vStmt->execute([$vendorId, $instId]);
                $vendorRow = $vStmt->fetch();
                if (!$vendorRow) jsonError('Vendor not found.', 400);
                assertBranchAccess($user, $vendorRow['branchId'] ?? '', $instId);
                if ($vendorName === '') $vendorName = (string)$vendorRow['name'];
            }
            if ($vendorName === '') $vendorName = 'Vendor';

            try {
                recordExpenseTransaction([
                    'institutionId' => $instId,
                    'branchId' => $branchId,
                    'date' => $date,
                    'category' => $body['category'] ?? 'Equipment',
                    'vendorId' => $vendorId !== '' ? $vendorId : null,
                    'vendor' => $vendorName,
                    'description' => $body['description'] ?? '',
                    'amount' => $body['amount'] ?? 0,
                    'receiptData' => $body['receiptData'] ?? null,
                    'approvalStatus' => $approvalStatus,
                    'status' => $approvalStatus === 'approved' ? ($body['status'] ?? 'paid') : 'pending_approval'
                ], $user);
            } catch (Exception $e) {
                jsonError(oxyfitPublicErrorMessage($e), 400);
            }

            $params = [];
            $where = buildScopeWhere($user, '', $params, 'all');
            $eStmt = $db->prepare("SELECT * FROM expenses WHERE {$where} ORDER BY date DESC");
            $eStmt->execute($params);
            jsonResponse(['success' => true, 'expenses' => $eStmt->fetchAll(), 'message' => 'Expense entry recorded.']);
        }
        if ($method === 'DELETE') {
            $user = requirePermission('expenses', 'delete');
            $id = trim($_GET['id'] ?? '');
            if ($id === '') jsonError('Expense ID is required.', 400);
            $instId = $user['institutionId'] ?? 'inst_default';
            $stmt = $db->prepare("SELECT * FROM expenses WHERE id = ? AND institutionId = ? LIMIT 1");
            $stmt->execute([$id, $instId]);
            $exp = $stmt->fetch();
            if (!$exp) jsonError('Expense not found.', 404);
            assertBranchAccess($user, $exp['branchId'], $instId);

            $removedEntries = [];
            dbRunInTransaction(function (PDO $tx) use ($exp, $id, $instId, &$removedEntries) {
                $lStmt = $tx->prepare("SELECT id, entryNo FROM financial_ledger WHERE institutionId = ? AND referenceKey = ?");
                $lStmt->execute([$instId, "exp:{$exp['id']}"]);
                $removedEntries = $lStmt->fetchAll();
                // Remove the linked expense ledger entry so books stay consistent with the deleted expense.
                $tx->prepare("DELETE FROM financial_ledger WHERE institutionId = ? AND referenceKey = ?")
                   ->execute([$instId, "exp:{$exp['id']}"]);
                $tx->prepare("DELETE FROM expenses WHERE id = ? AND institutionId = ?")->execute([$id, $instId]);
            });
            logAudit('expenses', 'expense_deleted', 'expense', $id, "Deleted expense {$exp['expenseId']}.", [
                'expenseId' => $exp['expenseId'],
                'removedLedgerEntries' => array_column($removedEntries, 'entryNo')
            ], $user, $instId, $exp['branchId']);
            jsonResponse(['success' => true, 'message' => 'Expense deleted.']);
        }
    }

    if ($path === '/expenses/approve' && $method === 'POST') {
        $user = requirePermission('expenses', 'approve');
        $body = getJsonBody();
        $id = trim($body['id'] ?? '');
        $decision = ($body['decision'] ?? 'approved') === 'rejected' ? 'rejected' : 'approved';
        $instId = $user['institutionId'] ?? 'inst_default';

        $stmt = $db->prepare("SELECT * FROM expenses WHERE id = ? AND institutionId = ? LIMIT 1");
        $stmt->execute([$id, $instId]);
        $exp = $stmt->fetch();
        if (!$exp) jsonError('Expense not found.', 404);
        assertBranchAccess($user, $exp['branchId'], $instId);
        if (($exp['approvalStatus'] ?? '') !== 'pending') {
            jsonError('Expense has already been processed.', 409);
        }

        try {
            dbRunInTransaction(function (PDO $tx) use ($id, $instId, $decision, $user) {
                $fStmt = $tx->prepare("SELECT * FROM expenses WHERE id = ? AND institutionId = ? LIMIT 1");
                $fStmt->execute([$id, $instId]);
                $fresh = $fStmt->fetch();
                if (!$fresh) throw new RuntimeException('Expense not found.', 404);
                if (($fresh['approvalStatus'] ?? '') !== 'pending') {
                    throw new RuntimeException('Expense has already been processed.', 409);
                }
                $now = gmdate('c');
                $newStatus = $decision === 'approved' ? 'paid' : 'rejected';
                $upd = $tx->prepare("UPDATE expenses SET approvalStatus = ?, approvedBy = ?, approvedAt = ?, status = ? WHERE id = ? AND institutionId = ? AND approvalStatus = 'pending'");
                $upd->execute([$decision, $user['username'], $now, $newStatus, $id, $instId]);
                if ($upd->rowCount() === 0) {
                    throw new RuntimeException('Expense has already been processed.', 409);
                }
                if ($decision === 'approved' && (float)$fresh['amount'] > 0) {
                    $ledgerDate = trim((string)($fresh['date'] ?? ''));
                    if ($ledgerDate === '' || (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($ledgerDate))) {
                        $ledgerDate = date('Y-m-d');
                    }
                    postLedgerEntry($tx, [
                        'institutionId' => $fresh['institutionId'],
                        'branchId' => $fresh['branchId'],
                        'txnDate' => $ledgerDate,
                        'entryType' => 'debit',
                        'category' => $fresh['category'] ?: 'Expense',
                        'sourceType' => 'expense',
                        'sourceId' => $fresh['expenseId'],
                        'referenceKey' => "exp:{$fresh['id']}",
                        'description' => ($fresh['category'] ?? 'Expense') . ' - ' . ($fresh['description'] ?? $fresh['vendor'] ?? ''),
                        'partyName' => $fresh['vendor'] ?? 'Vendor',
                        'amount' => (float)$fresh['amount'],
                        'createdBy' => $user['username']
                    ]);
                }
            });
        } catch (Throwable $e) {
            $code = (int)$e->getCode();
            if ($code === 409 || stripos($e->getMessage(), 'already been processed') !== false) {
                jsonError('Expense has already been processed.', 409);
            }
            if ($code === 404) {
                jsonError('Expense not found.', 404);
            }
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
        logAudit('expenses', "expense_{$decision}", 'expense', $id, "Marked expense {$exp['expenseId']} as {$decision}.", [], $user, $instId, $exp['branchId']);
        jsonResponse(['success' => true, 'message' => "Expense marked as {$decision}."]);
    }

    // 5. Financial Ledger Endpoint
    if ($path === '/ledger' && $method === 'GET') {
        $user = requirePermission('ledger', 'view');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $_GET['branch'] ?? 'all');
        if (!empty($_GET['type']) && in_array($_GET['type'], ['credit', 'debit'], true)) {
            $where .= " AND entryType = ?";
            $params[] = $_GET['type'];
        }
        if (!empty($_GET['from'])) {
            $from = trim((string)$_GET['from']);
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($from)) {
                jsonError('Invalid from date. Expected YYYY-MM-DD.', 400);
            }
            $where .= " AND txnDate >= ?";
            $params[] = $from;
        }
        if (!empty($_GET['to'])) {
            $to = trim((string)$_GET['to']);
            if (function_exists('oxyfitIsValidYmdDate') && !oxyfitIsValidYmdDate($to)) {
                jsonError('Invalid to date. Expected YYYY-MM-DD.', 400);
            }
            $where .= " AND txnDate <= ?";
            $params[] = $to;
        }

        $stmt = $db->prepare("SELECT * FROM financial_ledger WHERE {$where} ORDER BY txnDate DESC, createdAt DESC LIMIT 2000");
        $stmt->execute($params);
        $entries = $stmt->fetchAll();

        // Aggregate summary over the entire filtered dataset, not just the returned page.
        $sumStmt = $db->prepare("SELECT entryType, COALESCE(SUM(amount), 0) AS total FROM financial_ledger WHERE {$where} GROUP BY entryType");
        $sumStmt->execute($params);
        $totalCredits = 0.0;
        $totalDebits = 0.0;
        foreach ($sumStmt->fetchAll() as $bucket) {
            if (($bucket['entryType'] ?? '') === 'credit') $totalCredits += (float)$bucket['total'];
            else $totalDebits += (float)$bucket['total'];
        }

        jsonResponse([
            'success' => true,
            'entries' => $entries,
            'summary' => [
                'totalCredits' => round($totalCredits, 2),
                'totalDebits' => round($totalDebits, 2),
                'netBalance' => round($totalCredits - $totalDebits, 2)
            ]
        ]);
    }

    // 6. Financial Ledger PDF Statement Download
    if ($path === '/reports/financial-ledger-pdf' && $method === 'GET') {
        $user = requirePermission('reports', 'export');
        $branch = trim($_GET['branch'] ?? 'all');
        $params = [];
        $where = buildScopeWhere($user, '', $params, $branch);

        $lStmt = $db->prepare("SELECT txnDate, entryNo, entryType, category, partyName, branchId, amount FROM financial_ledger WHERE {$where} ORDER BY txnDate DESC LIMIT 500");
        $lStmt->execute($params);
        $entries = $lStmt->fetchAll();

        $sumStmt = $db->prepare("SELECT entryType, COALESCE(SUM(amount), 0) AS total FROM financial_ledger WHERE {$where} GROUP BY entryType");
        $sumStmt->execute($params);
        $credits = 0.0;
        $debits = 0.0;
        foreach ($sumStmt->fetchAll() as $bucket) {
            if (($bucket['entryType'] ?? '') === 'credit') $credits += (float)$bucket['total'];
            else $debits += (float)$bucket['total'];
        }

        $pdfRows = [];
        foreach ($entries as $e) {
            $amt = (float)$e['amount'];
            $pdfRows[] = [
                $e['txnDate'],
                $e['entryNo'],
                strtoupper($e['entryType']),
                $e['category'],
                $e['partyName'] ?: '-',
                $e['branchId'],
                'INR ' . number_format($amt, 2)
            ];
        }

        $pdfBytes = generateSimpleReportPdf(
            'OxyFit - Financial Ledger Statement',
            'Generated: ' . date('Y-m-d H:i') . ' | Scope: ' . strtoupper($branch) . ' | By: ' . $user['username'],
            [
                'Total Credits (Income): INR ' . number_format($credits, 2) . '   |   Total Debits (Expenses & Payroll): INR ' . number_format($debits, 2),
                'Net Account Balance: INR ' . number_format($credits - $debits, 2)
            ],
            ['Date', 'Entry #', 'Type', 'Category', 'Party', 'Branch', 'Amount'],
            $pdfRows
        );

        logAudit('reports', 'ledger_pdf_exported', 'financial_ledger', $branch, "Exported Financial Ledger PDF ({$branch}).", [], $user);

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="Financial_Ledger_Statement_' . date('Y-m-d') . '.pdf"');
        header('Content-Length: ' . strlen($pdfBytes));
        echo $pdfBytes;
        exit;
    }

    // 7. Comprehensive RBAC & Branch-Scoped Data Export (CSV / Excel)
    if ($path === '/exports/data' && $method === 'GET') {
        $dataset = trim($_GET['dataset'] ?? 'students');
        $format = strtolower(trim($_GET['format'] ?? 'csv'));
        $branch = trim($_GET['branch'] ?? 'all');

        // Align each export dataset with the granular RBAC matrix actions.
        $permMap = [
            'students' => ['students', 'export'],
            'staff' => ['users', 'view'],
            'attendance' => ['attendance', 'export'],
            'staff_attendance' => ['attendance', 'export'],
            'admissions' => ['applications', 'export'],
            'belt_exams' => ['exams', 'export'],
            'financials' => ['financials', 'export'],
            'expenses' => ['expenses', 'export'],
            'ledger' => ['ledger', 'export'],
            'branches' => ['branches', 'view'],
            'audit_logs' => ['audit_logs', 'view']
        ];
        if (!isset($permMap[$dataset])) {
            jsonError('Unknown export dataset.');
        }
        $user = requirePermission($permMap[$dataset][0], $permMap[$dataset][1]);
        if (in_array($dataset, ['admissions', 'belt_exams'], true)) {
            oxyfitRequireModuleEnabled($db, $dataset === 'admissions' ? 'admissions' : 'exams', $user['institutionId'] ?? null);
        }
        if (!function_exists('normalizeBusinessCategoryId')) {
            require_once __DIR__ . '/../../includes/business_categories.php';
        }
        $exportInstId = (string)($user['institutionId'] ?? 'inst_default');
        $exportCat = 'martial_arts';
        try {
            $catStmt = $db->prepare("SELECT businessCategory FROM institutions WHERE id = ? LIMIT 1");
            $catStmt->execute([$exportInstId]);
            $exportCat = normalizeBusinessCategoryId($catStmt->fetchColumn() ?: 'martial_arts');
        } catch (Throwable $e) {}
        $exportLevelLabel = $exportCat === 'martial_arts' ? 'Belt' : (getDefaultTerminologyForCategory($exportCat)['level'] ?? 'Level');
        $params = [];
        $headers = [];
        $rows = [];

        switch ($dataset) {
            case 'students':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT studentId, name, belt, gender, phone, email, branchId, membershipPlan, monthlyFee, accountStatus, joinDate FROM students WHERE {$where} ORDER BY name ASC");
                $stmt->execute($params);
                $headers = ['Student ID', 'Name', $exportLevelLabel, 'Gender', 'Phone', 'Email', 'Branch', 'Plan', 'Monthly Fee', 'Status', 'Join Date'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'staff':
                $where = buildScopeWhere($user, '', $params, $branch) . nonRootUsersWhere($user);
                $stmt = $db->prepare("SELECT staffId, username, name, email, phone, role, branchId, designation, monthlySalary, status FROM users WHERE {$where} ORDER BY name ASC");
                $stmt->execute($params);
                $headers = ['Staff ID', 'Username', 'Name', 'Email', 'Phone', 'Role', 'Branch', 'Designation', 'Monthly Salary', 'Status'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'attendance':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT date, studentId, studentName, branchId, time, status, checkInBy FROM attendance WHERE {$where} ORDER BY date DESC");
                $stmt->execute($params);
                $headers = ['Date', 'Student ID', 'Student Name', 'Branch', 'Time', 'Status', 'Marked By'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'staff_attendance':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT date, staffId, staffName, branchId, time, status, markedBy FROM staff_attendance WHERE {$where} ORDER BY date DESC");
                $stmt->execute($params);
                $headers = ['Date', 'Staff ID', 'Staff Name', 'Branch', 'Time', 'Status', 'Marked By'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'admissions':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT applicationId, name, email, phone, branchId, belt, membershipPlan, status, submittedAt FROM pending_admissions WHERE {$where} ORDER BY createdAt DESC");
                $stmt->execute($params);
                $headers = ['Application ID', 'Name', 'Email', 'Phone', 'Branch', 'Belt', 'Plan', 'Status', 'Submitted At'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'belt_exams':
                $where = buildScopeWhere($user, '', $params, $branch, 'dojoBranch');
                $stmt = $db->prepare("SELECT examAppId, studentId, candidateName, dojoBranch, currentBelt, targetBelt, status, submittedAt FROM belt_exams WHERE {$where} ORDER BY createdAt DESC");
                $stmt->execute($params);
                $headers = ['Exam Ref', 'Student ID', 'Candidate Name', 'Branch', 'Current Belt', 'Target Belt', 'Status', 'Submitted At'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'financials':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT invoiceId, date, studentId, studentName, branchId, category, origAmount, discount, finalPaid, paymentMethod, status FROM financials WHERE {$where} ORDER BY createdAt DESC");
                $stmt->execute($params);
                $headers = ['Invoice #', 'Date', 'Student ID', 'Student Name', 'Branch', 'Category', 'Original Amount', 'Discount', 'Final Paid', 'Method', 'Status'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'expenses':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT expenseId, date, category, vendor, branchId, amount, approvalStatus, status, description FROM expenses WHERE {$where} ORDER BY date DESC");
                $stmt->execute($params);
                $headers = ['Expense ID', 'Date', 'Category', 'Vendor', 'Branch', 'Amount', 'Approval', 'Status', 'Description'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'ledger':
                $where = buildScopeWhere($user, '', $params, $branch);
                $stmt = $db->prepare("SELECT entryNo, txnDate, entryType, category, sourceType, sourceId, partyName, branchId, paymentMethod, amount, status FROM financial_ledger WHERE {$where} ORDER BY txnDate DESC");
                $stmt->execute($params);
                $headers = ['Entry #', 'Date', 'Type', 'Category', 'Source', 'Ref ID', 'Party', 'Branch', 'Method', 'Amount', 'Status'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'branches':
                // Branch codes are what getScopedBranchIds() returns; match against both code and id.
                $params = [];
                $instId = $user['institutionId'] ?? 'inst_default';
                $clauses = ['institutionId = ?'];
                $params[] = $instId;
                $allowed = getScopedBranchIds($user);
                if ($branch !== '' && $branch !== 'all') {
                    if ($allowed !== null && !in_array($branch, $allowed, true)) {
                        jsonError("403 Forbidden. Access denied for branch '{$branch}'.", 403);
                    }
                    $clauses[] = "(code = ? OR id = ?)";
                    $params[] = $branch;
                    $params[] = $branch;
                } elseif ($allowed !== null) {
                    if (empty($allowed)) {
                        $clauses[] = '1 = 0';
                    } else {
                        $ph = implode(',', array_fill(0, count($allowed), '?'));
                        $clauses[] = "(code IN ({$ph}) OR id IN ({$ph}))";
                        foreach ($allowed as $b) $params[] = $b;
                        foreach ($allowed as $b) $params[] = $b;
                    }
                }
                $where = implode(' AND ', $clauses);
                $stmt = $db->prepare("SELECT id, code, name, city, state, phone, email, status FROM branches WHERE {$where} ORDER BY name ASC");
                $stmt->execute($params);
                $headers = ['ID', 'Code', 'Branch Name', 'City', 'State', 'Phone', 'Email', 'Status'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
            case 'audit_logs':
                $where = buildScopeWhere($user, '', $params, $branch) . visibleLogsWhere($user);
                $stmt = $db->prepare("SELECT createdAt, actorUsername, actorRole, branchId, module, action, entityType, entityId, summary, ipAddress FROM audit_logs WHERE {$where} ORDER BY createdAt DESC LIMIT 1000");
                $stmt->execute($params);
                $headers = ['Timestamp', 'Actor', 'Role', 'Branch', 'Module', 'Action', 'Entity Type', 'Entity ID', 'Summary', 'IP'];
                $rows = array_map('array_values', $stmt->fetchAll());
                break;
        }

        logAudit('exports', 'data_exported', $dataset, $branch, "Exported {$dataset} ({$format}) for branch {$branch}.", ['count' => count($rows)], $user);

        $dateStr = date('Y-m-d');
        if ($format === 'excel' || $format === 'xls') {
            outputExcelDownload("OXYFIT_{$dataset}_{$dateStr}.xls", ucfirst($dataset), $headers, $rows);
        } elseif ($format === 'pdf') {
            $pdfBytes = generateSimpleReportPdf(
                'OxyFit - ' . strtoupper($dataset) . ' Report',
                'Generated: ' . date('Y-m-d H:i') . ' | Scope: ' . strtoupper($branch) . ' | By: ' . $user['username'],
                ['Total Records: ' . count($rows)],
                array_slice($headers, 0, 7),
                array_map(fn($r) => array_slice($r, 0, 7), $rows)
            );
            header('Content-Type: application/pdf');
            header("Content-Disposition: attachment; filename=\"OXYFIT_{$dataset}_{$dateStr}.pdf\"");
            echo $pdfBytes;
            exit;
        } else {
            outputCsvDownload("OXYFIT_{$dataset}_{$dateStr}.csv", $headers, $rows);
        }
    }

    return false;
}
