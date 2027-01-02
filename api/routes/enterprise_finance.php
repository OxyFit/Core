<?php
/**
 * Enterprise payroll + customer invoice routes.
 */

require_once __DIR__ . '/enterprise_common.php';
require_once __DIR__ . '/../../includes/services/payroll.php';
require_once __DIR__ . '/../../includes/services/invoices.php';

function handleEnterpriseFinanceRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;
    $instIdOf = static fn(array $u): string => (string)($u['institutionId'] ?? 'inst_default');

    // =====================================================================
    // PAYROLL
    // =====================================================================
    if ($path === '/enterprise/payroll/me' && $method === 'GET') {
        $user = requireAuth();
        $instId = $instIdOf($user);
        $profile = oxyfitPayrollGetProfile($db, $instId, (string)($user['id'] ?? ''));
        $slips = oxyfitPayrollListPayslips($db, $user, ['selfOnly' => true]);
        jsonResponse(['success' => true, 'profile' => $profile, 'payslips' => $slips]);
    }

    if ($path === '/enterprise/payroll/profiles') {
        $user = requireAuth();
        $instId = $instIdOf($user);
        if ($method === 'GET') {
            if (!oxyfitPayrollCanManage($user, 'view')) {
                // Employees may fetch only their own profile.
                $profile = oxyfitPayrollGetProfile($db, $instId, (string)($user['id'] ?? ''));
                jsonResponse(['success' => true, 'profiles' => $profile ? [$profile] : [], 'selfOnly' => true]);
            }
            $params = [];
            $where = ['u.institutionId = ?'];
            $params[] = $instId;
            $where[] = "LOWER(COALESCE(u.role,'')) NOT IN ('member','root','super_admin','student','candidate')";
            if (!isRootUser($user) && !isTenantAdmin($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
                $scoped = getScopedBranchIds($user, $db);
                if (is_array($scoped)) {
                    $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
                    if (empty($clean)) $where[] = '1=0';
                    else { $where[] = 'u.branchId IN (' . implode(',', array_fill(0, count($clean), '?')) . ')'; foreach ($clean as $b) $params[] = $b; }
                }
            }
            if (!empty($_GET['q'])) {
                $q = '%' . trim((string)$_GET['q']) . '%';
                $where[] = '(u.name LIKE ? OR u.username LIKE ? OR u.staffId LIKE ? OR u.email LIKE ?)';
                array_push($params, $q, $q, $q, $q);
            }
            $st = $db->prepare("SELECT u.id, u.name, u.username, u.email, u.role, u.branchId, u.status, u.designation, u.department, p.id AS profileId, p.employeeCode, p.baseSalary, p.payType, p.status AS profileStatus FROM users u LEFT JOIN payroll_profiles p ON p.userId = u.id AND p.institutionId = u.institutionId WHERE " . implode(' AND ', $where) . " ORDER BY u.name ASC LIMIT 500");
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as &$r) {
                if (!empty($r['profileId'])) {
                    $r['profile'] = oxyfitPayrollGetProfile($db, $instId, (string)$r['id']);
                }
            }
            unset($r);
            jsonResponse(['success' => true, 'profiles' => $rows]);
        }
        if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
            if (!oxyfitPayrollCanManage($user, 'create') && !oxyfitPayrollCanManage($user, 'edit')) {
                jsonError("403 Forbidden. Missing permission 'payroll:create/edit'.", 403);
            }
            $body = getJsonBody();
            try {
                $profile = oxyfitPayrollUpsertProfile($db, $body, $user);
                jsonResponse(['success' => true, 'profile' => $profile], $method === 'POST' ? 201 : 200);
            } catch (InvalidArgumentException $e) {
                jsonError(oxyfitPublicErrorMessage($e), 400);
            } catch (RuntimeException $e) {
                jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
            }
        }
    }
    if (preg_match('#^/enterprise/payroll/profiles/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        $instId = $instIdOf($user);
        if (!oxyfitPayrollCanManage($user, 'view') && $m[1] !== (string)($user['id'] ?? '')) {
            jsonError("403 Forbidden. You can only view your own payroll profile.", 403);
        }
        $profile = oxyfitPayrollGetProfile($db, $instId, $m[1]);
        if (!$profile) jsonError('Payroll profile not found.', 404);
        jsonResponse(['success' => true, 'profile' => $profile]);
    }

    if ($path === '/enterprise/payroll/periods') {
        $user = requireAuth();
        $instId = $instIdOf($user);
        if ($method === 'GET') {
            if (!oxyfitPayrollCanManage($user, 'view')) jsonError("403 Forbidden. Missing permission 'payroll:view'.", 403);
            $params = [];
            $where = oxyfitPayrollScope($db, $user, $params, 'p');
            if (!empty($_GET['status'])) { $where .= ' AND p.status = ?'; $params[] = (string)$_GET['status']; }
            if (!empty($_GET['month'])) { $where .= ' AND p.month = ?'; $params[] = (string)$_GET['month']; }
            $st = $db->prepare("SELECT p.*, (SELECT COUNT(*) FROM payroll_items i WHERE i.periodId = p.id) AS itemCount FROM payroll_periods p WHERE {$where} ORDER BY p.month DESC, p.createdAt DESC LIMIT 200");
            $st->execute($params);
            jsonResponse(['success' => true, 'periods' => $st->fetchAll(PDO::FETCH_ASSOC) ?: []]);
        }
        if ($method === 'POST') {
            if (!oxyfitPayrollCanManage($user, 'create')) jsonError("403 Forbidden. Missing permission 'payroll:create'.", 403);
            try {
                $period = oxyfitPayrollCreatePeriod($db, getJsonBody(), $user);
                jsonResponse(['success' => true, 'period' => $period], 201);
            } catch (InvalidArgumentException $e) {
                jsonError(oxyfitPublicErrorMessage($e), 400);
            } catch (RuntimeException $e) {
                jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
            }
        }
    }
    if (preg_match('#^/enterprise/payroll/periods/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitPayrollCanManage($user, 'view')) jsonError("403 Forbidden. Missing permission 'payroll:view'.", 403);
        $period = oxyfitPayrollGetPeriod($db, $m[1], $instIdOf($user));
        if (!$period) jsonError('Payroll period not found.', 404);
        if (!isRootUser($user) && !isTenantAdmin($user) && oxyfitScopeRoleKey($user) !== 'global_manager' && $period['branchId'] !== 'all') {
            $err = getBranchAccessError($user, (string)$period['branchId'], $instIdOf($user));
            if ($err !== null) jsonError($err, 403);
        }
        jsonResponse(['success' => true, 'period' => $period]);
    }
    if (preg_match('#^/enterprise/payroll/periods/([A-Za-z0-9_-]+)/(calculate|approve|lock)$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        $act = $m[2];
        $perm = $act === 'calculate' ? 'edit' : 'approve';
        if (!oxyfitPayrollCanManage($user, $perm) && !($act === 'lock' && oxyfitPayrollCanManage($user, 'manage'))) {
            jsonError("403 Forbidden. Missing payroll authority for '{$act}'.", 403);
        }
        $period = oxyfitPayrollGetPeriod($db, $m[1], $instIdOf($user));
        if (!$period) jsonError('Payroll period not found.', 404);
        try {
            if ($act === 'calculate') $res = oxyfitPayrollCalculatePeriod($db, $m[1], $user);
            elseif ($act === 'approve') $res = oxyfitPayrollApprovePeriod($db, $m[1], $user);
            else $res = oxyfitPayrollLockPeriod($db, $m[1], $user);
            jsonResponse(['success' => true, 'result' => $res, 'period' => oxyfitPayrollGetPeriod($db, $m[1], $instIdOf($user))]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if (preg_match('#^/enterprise/payroll/periods/([A-Za-z0-9_-]+)/payslips$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitPayrollCanManage($user, 'create')) jsonError("403 Forbidden. Missing permission 'payslips:create'.", 403);
        try {
            $res = oxyfitPayrollGenerateAllPayslips($db, $m[1], $user);
            jsonResponse(['success' => true, 'result' => $res]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if ($path === '/enterprise/payroll/adjustments' && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitPayrollCanManage($user, 'edit')) jsonError("403 Forbidden. Missing permission 'payroll:edit'.", 403);
        try {
            $res = oxyfitPayrollAddAdjustment($db, getJsonBody(), $user);
            jsonResponse(['success' => true, 'adjustment' => $res], 201);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
    if (preg_match('#^/enterprise/payroll/items/([A-Za-z0-9_-]+)/payslip$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitPayrollCanManage($user, 'create')) jsonError("403 Forbidden. Missing permission 'payslips:create'.", 403);
        try {
            $slip = oxyfitPayrollGeneratePayslip($db, $m[1], $user);
            jsonResponse(['success' => true, 'payslip' => $slip], 201);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if ($path === '/enterprise/payroll/payslips' && $method === 'GET') {
        $user = requireAuth();
        $role = oxyfitScopeRoleKey($user);
        $filters = ['periodId' => trim((string)($_GET['periodId'] ?? '')), 'userId' => trim((string)($_GET['userId'] ?? '')), 'q' => trim((string)($_GET['q'] ?? ''))];
        if ($role === 'member') jsonResponse(['success' => true, 'payslips' => [], 'selfOnly' => true]);
        $canManage = oxyfitPayrollCanManage($user, 'view');
        if (!$canManage && in_array($role, ['staff', 'branch_manager'], true)) {
            // Staff always view own payslips; branch managers without payslips:view also self-only.
            $filters['selfOnly'] = true;
        } elseif ($role === 'staff') {
            $filters['selfOnly'] = true;
        }
        try {
            $slips = oxyfitPayrollListPayslips($db, $user, $filters);
            jsonResponse(['success' => true, 'payslips' => $slips]);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if ($path === '/enterprise/payroll/payslips/export' && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitPayrollCanManage($user, 'export')) jsonError("403 Forbidden. Missing permission 'payslips:export'.", 403);
        $slips = oxyfitPayrollListPayslips($db, $user, ['periodId' => trim((string)($_GET['periodId'] ?? '')), 'userId' => trim((string)($_GET['userId'] ?? ''))]);
        $rows = [];
        foreach ($slips as $s) {
            $rows[] = [$s['payslipNo'], $s['userId'], ($s['snapshot']['employee']['name'] ?? ''), ($s['snapshot']['month'] ?? ($s['issueDate'] ?? '')), $s['gross'], $s['deductions'], $s['net'], $s['currency'], $s['status'], $s['createdAt']];
        }
        logAudit('payslips', 'payslips_exported', 'payroll_payslip', '', 'Payslips exported (' . count($rows) . ' rows).', ['rows' => count($rows)], $user);
        oxyfitEntCsvResponse('oxyfit_payslips.csv', ['Payslip No', 'User ID', 'Employee', 'Month', 'Gross', 'Deductions', 'Net', 'Currency', 'Status', 'Generated At'], $rows);
    }
    if (preg_match('#^/enterprise/payroll/payslips/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        $slip = oxyfitPayrollGetPayslip($db, $m[1], $instIdOf($user));
        if (!$slip) jsonError('Payslip not found.', 404);
        $isSelf = (string)$slip['userId'] === (string)($user['id'] ?? '');
        if (!$isSelf && !oxyfitPayrollCanManage($user, 'view')) jsonError('403 Forbidden. You can only view your own payslips.', 403);
        if (!$isSelf) {
            $err = getBranchAccessError($user, (string)($slip['branchId'] ?? 'HQ'), $instIdOf($user));
            if ($err !== null) jsonError($err, 403);
        }
        jsonResponse(['success' => true, 'payslip' => $slip]);
    }
    if (preg_match('#^/enterprise/payroll/payslips/([A-Za-z0-9_-]+)/pdf$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        $slip = oxyfitPayrollGetPayslip($db, $m[1], $instIdOf($user));
        if (!$slip) jsonError('Payslip not found.', 404);
        $isSelf = (string)$slip['userId'] === (string)($user['id'] ?? '');
        if (!$isSelf) {
            if (!oxyfitPayrollCanManage($user, 'download') && !oxyfitPayrollCanManage($user, 'payslip')) jsonError("403 Forbidden. Missing payslip download permission.", 403);
            $err = getBranchAccessError($user, (string)($slip['branchId'] ?? 'HQ'), $instIdOf($user));
            if ($err !== null) jsonError($err, 403);
        }
        $pdf = oxyfitPayrollPayslipPdf($slip);
        logAudit('payslips', 'payslip_downloaded', 'payslip', (string)$slip['id'], "Payslip {$slip['payslipNo']} PDF downloaded.", ['self' => $isSelf], $user, $instIdOf($user), (string)($slip['branchId'] ?? null));
        oxyfitEntPdfResponse((string)$slip['payslipNo'] . '.pdf', $pdf, true);
    }

    if (preg_match('#^/enterprise/payroll/payslips/([A-Za-z0-9_-]+)/email$#', $path, $m) && $method === 'POST') {
        require_once __DIR__ . '/../../includes/services/invoices.php';
        $user = requireAuth();
        $slip = oxyfitPayrollGetPayslip($db, $m[1], $instIdOf($user));
        if (!$slip) jsonError('Payslip not found.', 404);
        if (!oxyfitPayrollCanManage($user, 'payslip') && !oxyfitPayrollCanManage($user, 'download')) jsonError('403 Forbidden. Missing payslip permission.', 403);
        $err = getBranchAccessError($user, (string)($slip['branchId'] ?? 'HQ'), $instIdOf($user));
        if ($err !== null) jsonError($err, 403);
        $u = $db->prepare("SELECT email, name FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
        $u->execute([$slip['userId'], $instIdOf($user)]);
        $emp = $u->fetch(PDO::FETCH_ASSOC) ?: [];
        $to = trim((string)($emp['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) jsonError('The employee has no valid email address.', 400);
        $res = oxyfitSendBrandedPdfEmail($db, $instIdOf($user), (string)($slip['branchId'] ?? 'HQ'), $to, (string)($emp['name'] ?? ''), 'Payslip ' . $slip['payslipNo'], '<p>Your payslip <strong>' . htmlspecialchars((string)$slip['payslipNo'], ENT_QUOTES, 'UTF-8') . '</strong> is attached.</p>', $slip['payslipNo'] . '.pdf', oxyfitPayrollPayslipPdf($slip));
        if (empty($res['success'])) jsonError((string)($res['error'] ?? 'Email delivery is not configured.'), 502);
        logAudit('payslips', 'payslip_emailed', 'payslip', (string)$slip['id'], "Payslip {$slip['payslipNo']} emailed to the employee.", [], $user, $instIdOf($user), (string)($slip['branchId'] ?? null));
        jsonResponse(['success' => true, 'message' => 'Payslip emailed.']);
    }

    if ($path === '/enterprise/tax/gst-report' && $method === 'GET') {
        require_once __DIR__ . '/../../includes/services/gst_report.php';
        $user = requireAuth();
        oxyfitEntRequire($user, 'financials', 'view');
        try {
            $report = oxyfitGstReport($db, $user, $_GET);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
        if (($_GET['format'] ?? '') === 'csv') {
            $cols = ['branchId', 'gstin', 'state', 'invoiceCount', 'taxableValue', 'cgst', 'sgst', 'igst', 'invoiceTotal', 'creditNoteCount', 'creditNoteValue', 'creditNoteTax', 'netTax', 'receiptCount', 'receiptTax'];
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="gst_report_' . $report['from'] . '_' . $report['to'] . '.csv"');
            $fh = fopen('php://output', 'w');
            fputcsv($fh, $cols);
            foreach ($report['rows'] as $r) fputcsv($fh, array_map(static fn($c) => is_string($r[$c]) && preg_match('/^[=+\-@]/', $r[$c]) ? "'" . $r[$c] : $r[$c], $cols));
            fclose($fh);
            exit;
        }
        jsonResponse(['success' => true, 'report' => $report]);
    }

    // =====================================================================
    // CUSTOMER INVOICES
    // =====================================================================
    if ($path === '/enterprise/invoices' && in_array($method, ['GET', 'POST'], true)) {
        $user = requireAuth();
        if ($method === 'GET') {
            if (!oxyfitInvoiceCan($user, 'view')) jsonError("403 Forbidden. Missing permission 'customer_invoices:view'.", 403);
            $filters = [
                'branch' => trim((string)($_GET['branch'] ?? 'all')),
                'status' => trim((string)($_GET['status'] ?? '')),
                'paymentStatus' => trim((string)($_GET['paymentStatus'] ?? '')),
                'customerId' => trim((string)($_GET['customerId'] ?? '')),
                'dateFrom' => trim((string)($_GET['dateFrom'] ?? '')),
                'dateTo' => trim((string)($_GET['dateTo'] ?? '')),
                'q' => trim((string)($_GET['q'] ?? '')),
                'limit' => (int)($_GET['limit'] ?? 200),
            ];
            if (isset($_GET['page'])) jsonResponse(['success' => true] + oxyfitInvoiceListPage($db, $user, $filters, $_GET));
            jsonResponse(['success' => true, 'invoices' => oxyfitInvoiceList($db, $user, $filters)]);
        }
        if (!oxyfitInvoiceCan($user, 'create')) jsonError("403 Forbidden. Missing permission 'customer_invoices:create'.", 403);
        try {
            $inv = oxyfitInvoiceCreate($db, getJsonBody(), $user);
            jsonResponse(['success' => true, 'invoice' => $inv], 201);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if ($path === '/enterprise/invoices/export' && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'export')) jsonError("403 Forbidden. Missing permission 'customer_invoices:export'.", 403);
        $rowsData = oxyfitInvoiceList($db, $user, ['branch' => trim((string)($_GET['branch'] ?? 'all')), 'status' => trim((string)($_GET['status'] ?? '')), 'paymentStatus' => trim((string)($_GET['paymentStatus'] ?? '')), 'dateFrom' => trim((string)($_GET['dateFrom'] ?? '')), 'dateTo' => trim((string)($_GET['dateTo'] ?? '')), 'limit' => 5000]);
        $rows = [];
        foreach ($rowsData as $r) {
            $rows[] = [$r['invoiceNo'], $r['invoiceDate'], $r['dueDate'], $r['customerName'], $r['customerEmail'], $r['customerGstin'], $r['subtotal'], $r['discountAmount'], $r['taxAmount'], $r['total'], $r['paidAmount'], $r['balance'], $r['currency'], $r['status'], $r['paymentStatus'], $r['branchId']];
        }
        logAudit('customer_invoices', 'invoices_exported', 'customer_invoice', '', 'Customer invoices exported (' . count($rows) . ' rows).', ['rows' => count($rows)], $user);
        oxyfitEntCsvResponse('oxyfit_customer_invoices.csv', ['Invoice No', 'Invoice Date', 'Due Date', 'Customer', 'Email', 'GSTIN', 'Subtotal', 'Discount', 'Tax', 'Total', 'Paid', 'Balance', 'Currency', 'Status', 'Payment Status', 'Branch'], $rows);
    }
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'view')) jsonError("403 Forbidden. Missing permission 'customer_invoices:view'.", 403);
        $inv = oxyfitInvoiceGet($db, $m[1], $instIdOf($user));
        if (!$inv) jsonError('Invoice not found.', 404);
        if (!isRootUser($user)) {
            $role = oxyfitScopeRoleKey($user);
            if ($role !== 'global_manager') {
                $err = getBranchAccessError($user, (string)($inv['branchId'] ?? 'HQ'), $instIdOf($user));
                if ($err !== null) jsonError($err, 403);
            }
        }
        jsonResponse(['success' => true, 'invoice' => $inv]);
    }
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)/payments$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'edit') && !oxyfitInvoiceCan($user, 'approve')) jsonError("403 Forbidden. Missing permission to record payments.", 403);
        $inv = oxyfitInvoiceGet($db, $m[1], $instIdOf($user));
        if (!$inv) jsonError('Invoice not found.', 404);
        if (!isRootUser($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
            $err = getBranchAccessError($user, (string)($inv['branchId'] ?? 'HQ'), $instIdOf($user));
            if ($err !== null) jsonError($err, 403);
        }
        try {
            $updated = oxyfitInvoiceRecordPayment($db, $m[1], getJsonBody(), $user);
            jsonResponse(['success' => true, 'invoice' => $updated]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
    // Invoice mutations stay inside the caller's branches (global managers and ROOT are organisation-wide).
    $assertInvoiceBranch = static function (array $user, string $invoiceId) use ($db, $instIdOf): void {
        $inv = oxyfitInvoiceGet($db, $invoiceId, $instIdOf($user));
        if (!$inv) jsonError('Invoice not found.', 404);
        if (!isRootUser($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
            $err = getBranchAccessError($user, (string)($inv['branchId'] ?? 'HQ'), $instIdOf($user));
            if ($err !== null) jsonError($err, 403);
        }
    };
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)/payments/([A-Za-z0-9_-]+)/void$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'approve')) jsonError("403 Forbidden. Missing permission to void payments.", 403);
        $assertInvoiceBranch($user, $m[1]);
        try {
            $updated = oxyfitInvoiceVoidPayment($db, $m[1], $m[2], getJsonBody(), $user);
            jsonResponse(['success' => true, 'invoice' => $updated]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)/adjustments$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'edit') && !oxyfitInvoiceCan($user, 'approve')) jsonError("403 Forbidden. Missing permission to record adjustments.", 403);
        $assertInvoiceBranch($user, $m[1]);
        try {
            $updated = oxyfitInvoiceRecordAdjustment($db, $m[1], getJsonBody(), $user);
            jsonResponse(['success' => true, 'invoice' => $updated], 201);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)/adjustments/([A-Za-z0-9_-]+)/(approve|reject)$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'approve')) jsonError("403 Forbidden. Missing permission to approve adjustments.", 403);
        $adjInv = $db->prepare("SELECT invoiceId FROM customer_invoice_adjustments WHERE id = ? AND institutionId = ? LIMIT 1");
        $adjInv->execute([$m[2], $instIdOf($user)]);
        $adjInvoiceId = (string)($adjInv->fetchColumn() ?: '');
        if ($adjInvoiceId === '' || $adjInvoiceId !== $m[1]) jsonError('Adjustment not found for this invoice.', 404);
        $assertInvoiceBranch($user, $adjInvoiceId);
        try {
            $updated = oxyfitInvoiceApproveAdjustment($db, $m[2], $m[3], getJsonBody(), $user);
            jsonResponse(['success' => true, 'invoice' => $updated]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)/cancel$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'approve')) jsonError("403 Forbidden. Missing permission to cancel invoices.", 403);
        $assertInvoiceBranch($user, $m[1]);
        try {
            $updated = oxyfitInvoiceCancel($db, $m[1], getJsonBody(), $user);
            jsonResponse(['success' => true, 'invoice' => $updated]);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        } catch (RuntimeException $e) {
            jsonError(oxyfitPublicErrorMessage($e), strpos($e->getMessage(), '403 Forbidden') === 0 ? 403 : 400);
        }
    }
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)/pdf$#', $path, $m) && $method === 'GET') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'download') && !oxyfitInvoiceCan($user, 'print')) jsonError("403 Forbidden. Missing invoice download permission.", 403);
        $inv = oxyfitInvoiceGet($db, $m[1], $instIdOf($user));
        if (!$inv) jsonError('Invoice not found.', 404);
        if (!isRootUser($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
            $err = getBranchAccessError($user, (string)($inv['branchId'] ?? 'HQ'), $instIdOf($user));
            if ($err !== null) jsonError($err, 403);
        }
        logAudit('customer_invoices', 'invoice_pdf_downloaded', 'customer_invoice', (string)$inv['id'], "Invoice {$inv['invoiceNo']} PDF downloaded.", [], $user, $instIdOf($user), (string)($inv['branchId'] ?? null));
        oxyfitEntPdfResponse((string)$inv['invoiceNo'] . '.pdf', oxyfitInvoicePdf($inv), true);
    }
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)/credit-notes/([A-Za-z0-9_-]+)/pdf$#', $path, $m) && $method === 'GET') {
        require_once __DIR__ . '/../../includes/services/documents.php';
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'download') && !oxyfitInvoiceCan($user, 'print')) jsonError("403 Forbidden. Missing invoice download permission.", 403);
        $inv = oxyfitInvoiceGet($db, $m[1], $instIdOf($user));
        if (!$inv) jsonError('Invoice not found.', 404);
        if (!isRootUser($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
            $err = getBranchAccessError($user, (string)($inv['branchId'] ?? 'HQ'), $instIdOf($user));
            if ($err !== null) jsonError($err, 403);
        }
        $adj = null;
        foreach ($inv['adjustments'] as $a) if ((string)$a['id'] === $m[2]) $adj = $a;
        if (!$adj) jsonError('Credit note not found on this invoice.', 404);
        try {
            $pdf = oxyfitCreditNotePdf($db, $inv, $adj);
        } catch (InvalidArgumentException $e) {
            jsonError(oxyfitPublicErrorMessage($e), 409);
        }
        logAudit('customer_invoices', 'credit_note_pdf_downloaded', 'customer_invoice', (string)$inv['id'], "Credit note {$adj['adjustmentNo']} PDF downloaded.", [], $user, $instIdOf($user), (string)($inv['branchId'] ?? null));
        oxyfitEntPdfResponse((string)$adj['adjustmentNo'] . '.pdf', $pdf, true);
    }
    if (preg_match('#^/enterprise/invoices/([A-Za-z0-9_-]+)/email$#', $path, $m) && $method === 'POST') {
        $user = requireAuth();
        if (!oxyfitInvoiceCan($user, 'edit') && !oxyfitInvoiceCan($user, 'create')) jsonError("403 Forbidden. Missing permission to email invoices.", 403);
        $inv = oxyfitInvoiceGet($db, $m[1], $instIdOf($user));
        if (!$inv) jsonError('Invoice not found.', 404);
        if (!isRootUser($user) && oxyfitScopeRoleKey($user) !== 'global_manager') {
            $err = getBranchAccessError($user, (string)($inv['branchId'] ?? 'HQ'), $instIdOf($user));
            if ($err !== null) jsonError($err, 403);
        }
        $body = getJsonBody();
        if (!empty($body['email'])) $inv['customerEmail'] = trim((string)$body['email']);
        try {
            $res = oxyfitInvoiceEmail($db, $inv, $user);
            jsonResponse(['success' => true, 'message' => 'Invoice emailed.', 'result' => $res]);
        } catch (Throwable $e) {
            jsonError(oxyfitPublicErrorMessage($e), 400);
        }
    }
}
