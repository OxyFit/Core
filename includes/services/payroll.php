<?php
/**
 * OxyFit Payroll: employee payroll profiles, salary structures, payroll periods,
 * attendance/leave-linked calculations, approval workflow, immutable payslip snapshots
 * and branded payslip PDF generation.
 *
 * Design follows the official OxyFit Payslip workbook layout (branded header, employer /
 * employee metadata grid, earnings & deductions table, net pay highlight, legal footer).
 * All figures are derived from saved profile/structure/attendance/adjustment records only.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/tax.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/pdf.php';

function oxyfitPayrollCanManage(array $user, string $action = 'view'): bool {
    if (isRootUser($user) || isTenantAdmin($user)) return true;
    $role = normalizeRoleKey($user['role'] ?? '');
    if ($role === 'global_manager') return true;
    $module = $action === 'payslip' ? 'payslips' : 'payroll';
    if (hasPermission($user, $module, $action)) return true;
    if ($action === 'payslip' && hasPermission($user, 'payslips', 'view')) return true;
    return false;
}

function oxyfitPayrollScope(PDO $db, array $user, array &$params, string $alias = ''): string {
    $p = $alias !== '' ? $alias . '.' : '';
    $clauses = ["{$p}institutionId = ?"];
    $params[] = (string)($user['institutionId'] ?? 'inst_default');
    if (!isRootUser($user) && !isTenantAdmin($user)) {
        $role = normalizeRoleKey($user['role'] ?? '');
        if ($role !== 'global_manager') {
            $scoped = function_exists('getScopedBranchIds') ? getScopedBranchIds($user, $db) : null;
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

function oxyfitPayrollProfileDto(array $row, array $structure = []): array {
    $row['baseSalary'] = round((float)($row['baseSalary'] ?? 0), 2);
    $row['pfEnabled'] = (int)($row['pfEnabled'] ?? 0) === 1;
    $row['professionalTaxEnabled'] = (int)($row['professionalTaxEnabled'] ?? 0) === 1;
    $row['attendanceLinked'] = (int)($row['attendanceLinked'] ?? 0) === 1;
    $row['structures'] = $structure;
    return $row;
}

function oxyfitPayrollGetProfile(PDO $db, string $institutionId, string $userId): ?array {
    $st = $db->prepare("SELECT * FROM payroll_profiles WHERE institutionId = ? AND userId = ? LIMIT 1");
    $st->execute([$institutionId, $userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $s = $db->prepare("SELECT * FROM payroll_structures WHERE payrollProfileId = ? AND institutionId = ? ORDER BY sortOrder ASC, createdAt ASC");
    $s->execute([$row['id'], $institutionId]);
    return oxyfitPayrollProfileDto($row, $s->fetchAll(PDO::FETCH_ASSOC) ?: []);
}

function oxyfitPayrollUpsertProfile(PDO $db, array $body, array $user): array {
    if (!oxyfitPayrollCanManage($user, 'create') && !oxyfitPayrollCanManage($user, 'edit')) throw new RuntimeException('403 Forbidden. Missing permission to update payroll profiles.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $userId = trim((string)($body['userId'] ?? ($body['staffId'] ?? '')));
    if ($userId === '') throw new InvalidArgumentException('Employee user is required.');
    $uStmt = $db->prepare("SELECT * FROM users WHERE institutionId = ? AND (id = ? OR staffId = ? OR username = ?) AND LOWER(COALESCE(role,'')) <> 'member' LIMIT 1");
    $uStmt->execute([$instId, $userId, $userId, $userId]);
    $employee = $uStmt->fetch(PDO::FETCH_ASSOC);
    if (!$employee) throw new InvalidArgumentException('Employee not found in this organisation.');
    if (normalizeRoleKey($employee['role'] ?? '') === 'root') throw new InvalidArgumentException('Platform operator accounts cannot have tenant payroll profiles.');
    $userId = (string)$employee['id'];
    $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($employee['branchId'] ?? 'HQ')), $instId);
    if (!isRootUser($user) && function_exists('getBranchAccessError')) {
        $err = getBranchAccessError($user, $branchId, $instId);
        if ($err !== null) throw new RuntimeException($err);
    }
    $baseSalary = round((float)($body['baseSalary'] ?? ($employee['monthlySalary'] ?? 0)), 2);
    if ($baseSalary < 0) throw new InvalidArgumentException('Base salary cannot be negative.');
    $payType = strtolower(trim((string)($body['payType'] ?? 'monthly')));
    if (!in_array($payType, ['monthly', 'daily', 'hourly'], true)) $payType = 'monthly';
    $employmentType = strtolower(trim((string)($body['employmentType'] ?? 'full_time')));
    if (!in_array($employmentType, ['full_time', 'part_time', 'contract', 'intern'], true)) $employmentType = 'full_time';
    $bankAcct = preg_replace('/\D+/', '', (string)($body['bankAccountNumber'] ?? ''));
    $bankLast4 = trim((string)($body['bankAccountLast4'] ?? ''));
    if ($bankAcct !== '') $bankLast4 = substr($bankAcct, -4);
    $bankLast4 = substr(preg_replace('/\D+/', '', $bankLast4), -4);
    $pan = strtoupper(trim((string)($body['pan'] ?? '')));
    if ($pan !== '' && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $pan)) throw new InvalidArgumentException('PAN must be a valid 10-character PAN.');
    $now = gmdate('c');
    $existing = oxyfitPayrollGetProfile($db, $instId, $userId);
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        if ($existing) {
            $id = (string)$existing['id'];
            $db->prepare("UPDATE payroll_profiles SET branchId = ?, employeeCode = ?, designation = ?, department = ?, employmentType = ?, payType = ?, baseSalary = ?, currency = ?, bankName = ?, bankAccountLast4 = ?, pan = ?, uan = ?, pfEnabled = ?, professionalTaxEnabled = ?, attendanceLinked = ?, status = ?, effectiveFrom = ?, notes = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                ->execute([
                    $branchId,
                    trim((string)($body['employeeCode'] ?? ($employee['staffId'] ?? $existing['employeeCode'] ?? ''))),
                    trim((string)($body['designation'] ?? ($employee['designation'] ?? $existing['designation'] ?? ''))),
                    trim((string)($body['department'] ?? ($employee['department'] ?? $existing['department'] ?? ''))),
                    $employmentType, $payType, $baseSalary,
                    strtoupper(trim((string)($body['currency'] ?? ($existing['currency'] ?? 'INR')))) ?: 'INR',
                    trim((string)($body['bankName'] ?? ($existing['bankName'] ?? ''))),
                    $bankLast4 !== '' ? $bankLast4 : ($existing['bankAccountLast4'] ?? null),
                    $pan !== '' ? $pan : ($existing['pan'] ?? null),
                    trim((string)($body['uan'] ?? ($existing['uan'] ?? ''))) ?: null,
                    !empty($body['pfEnabled']) ? 1 : 0,
                    !empty($body['professionalTaxEnabled']) ? 1 : 0,
                    !empty($body['attendanceLinked']) ? 1 : 0,
                    in_array(($body['status'] ?? ($existing['status'] ?? 'active')), ['active', 'inactive'], true) ? ($body['status'] ?? $existing['status']) : 'active',
                    trim((string)($body['effectiveFrom'] ?? ($existing['effectiveFrom'] ?? date('Y-m-d')))) ?: date('Y-m-d'),
                    trim((string)($body['notes'] ?? ($existing['notes'] ?? ''))),
                    $now, $id, $instId,
                ]);
        } else {
            $id = generateUuid('payprof');
            $db->prepare("INSERT INTO payroll_profiles (id, institutionId, branchId, userId, employeeCode, designation, department, employmentType, payType, baseSalary, currency, bankName, bankAccountLast4, pan, uan, pfEnabled, professionalTaxEnabled, attendanceLinked, status, effectiveFrom, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $id, $instId, $branchId, $userId,
                    trim((string)($body['employeeCode'] ?? ($employee['staffId'] ?? ''))) ?: null,
                    trim((string)($body['designation'] ?? ($employee['designation'] ?? ''))) ?: null,
                    trim((string)($body['department'] ?? ($employee['department'] ?? ''))) ?: null,
                    $employmentType, $payType, $baseSalary,
                    strtoupper(trim((string)($body['currency'] ?? 'INR'))) ?: 'INR',
                    trim((string)($body['bankName'] ?? '')) ?: null,
                    $bankLast4 !== '' ? $bankLast4 : null,
                    $pan !== '' ? $pan : null,
                    trim((string)($body['uan'] ?? '')) ?: null,
                    !empty($body['pfEnabled']) ? 1 : 0,
                    !empty($body['professionalTaxEnabled']) ? 1 : 0,
                    !empty($body['attendanceLinked']) ? 1 : 0,
                    in_array(($body['status'] ?? 'active'), ['active', 'inactive'], true) ? ($body['status'] ?? 'active') : 'active',
                    trim((string)($body['effectiveFrom'] ?? date('Y-m-d'))) ?: date('Y-m-d'),
                    trim((string)($body['notes'] ?? '')) ?: null,
                    (string)($user['id'] ?? ''), $now, $now,
                ]);
        }
        if (isset($body['structures']) && is_array($body['structures'])) {
            $db->prepare("DELETE FROM payroll_structures WHERE payrollProfileId = ? AND institutionId = ?")->execute([$id, $instId]);
            $sort = 1;
            foreach ($body['structures'] as $c) {
                if (!is_array($c)) continue;
                $name = trim((string)($c['componentName'] ?? ($c['name'] ?? '')));
                if ($name === '') continue;
                $type = strtolower(trim((string)($c['componentType'] ?? 'earning')));
                if (!in_array($type, ['earning', 'allowance', 'incentive', 'bonus', 'deduction'], true)) $type = 'earning';
                $calc = strtolower(trim((string)($c['calcType'] ?? 'fixed')));
                if (!in_array($calc, ['fixed', 'percent_of_base', 'percent_of_gross'], true)) $calc = 'fixed';
                $amount = round((float)($c['amount'] ?? 0), 2);
                if ($amount < 0) throw new InvalidArgumentException('Salary component amount cannot be negative.');
                $db->prepare("INSERT INTO payroll_structures (id, institutionId, payrollProfileId, componentName, componentType, calcType, amount, taxable, sortOrder, status, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)")
                    ->execute([generateUuid('paystr'), $instId, $id, substr($name, 0, 120), $type, $calc, $amount, !empty($c['taxable']) ? 1 : 0, $sort++, $now]);
            }
        }
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('payroll', 'profile_saved', 'payroll_profile', $id, "Payroll profile saved for {$employee['name']} (base {$baseSalary}).", ['userId' => $userId, 'baseSalary' => $baseSalary], $user, $instId, $branchId);
    return oxyfitPayrollGetProfile($db, $instId, $userId) ?? [];
}

function oxyfitPayrollCreatePeriod(PDO $db, array $body, array $user): array {
    if (!oxyfitPayrollCanManage($user, 'create')) throw new RuntimeException('403 Forbidden. Missing permission to create payroll periods.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $month = trim((string)($body['month'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) throw new InvalidArgumentException('Payroll month must be YYYY-MM.');
    $branchId = trim((string)($body['branchId'] ?? 'all')) ?: 'all';
    if ($branchId !== 'all') {
        $branchId = oxyfitNormalizeBranchId($db, $branchId, $instId);
        if (!isRootUser($user) && function_exists('getBranchAccessError')) {
            $err = getBranchAccessError($user, $branchId, $instId);
            if ($err !== null) throw new RuntimeException($err);
        }
    }
    $dup = $db->prepare("SELECT id FROM payroll_periods WHERE institutionId = ? AND month = ? AND branchId = ? LIMIT 1");
    $dup->execute([$instId, $month, $branchId]);
    if ($dup->fetchColumn()) throw new InvalidArgumentException('A payroll period already exists for this month and branch scope.');
    $startDate = $month . '-01';
    $endDate = date('Y-m-t', strtotime($startDate));
    $now = gmdate('c');
    $id = generateUuid('payper');
    $db->prepare("INSERT INTO payroll_periods (id, institutionId, branchId, month, startDate, endDate, status, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, 'open', ?, ?, ?, ?)")
        ->execute([$id, $instId, $branchId, $month, $startDate, $endDate, trim((string)($body['notes'] ?? '')) ?: null, (string)($user['id'] ?? ''), $now, $now]);
    logAudit('payroll', 'period_created', 'payroll_period', $id, "Payroll period {$month} opened ({$branchId}).", ['month' => $month, 'branchId' => $branchId], $user, $instId, $branchId === 'all' ? null : $branchId);
    return oxyfitPayrollGetPeriod($db, $id, $instId) ?? [];
}

function oxyfitPayrollGetPeriod(PDO $db, string $id, string $institutionId): ?array {
    $st = $db->prepare("SELECT * FROM payroll_periods WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $it = $db->prepare("SELECT * FROM payroll_items WHERE periodId = ? AND institutionId = ? ORDER BY employeeName ASC");
    $it->execute([$id, $institutionId]);
    $items = $it->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($items as &$item) {
        $item['validationErrors'] = json_decode((string)($item['validationErrorsJson'] ?? '[]'), true) ?: [];
        $item['earnings'] = json_decode((string)($item['earningsJson'] ?? '[]'), true) ?: [];
        $item['deductions'] = json_decode((string)($item['deductionsJson'] ?? '[]'), true) ?: [];
    }
    unset($item);
    $row['items'] = $items;
    return $row;
}

function oxyfitPayrollAddAdjustment(PDO $db, array $body, array $user): array {
    if (!oxyfitPayrollCanManage($user, 'edit')) throw new RuntimeException('403 Forbidden. Missing permission to add payroll adjustments.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $periodId = trim((string)($body['periodId'] ?? ''));
    $userId = trim((string)($body['userId'] ?? ''));
    $type = strtolower(trim((string)($body['adjustmentType'] ?? 'bonus')));
    if (!in_array($type, ['bonus', 'incentive', 'allowance', 'deduction', 'overtime'], true)) throw new InvalidArgumentException('Invalid adjustment type.');
    $amount = round((float)($body['amount'] ?? 0), 2);
    if ($amount <= 0) throw new InvalidArgumentException('Adjustment amount must be greater than zero.');
    $period = oxyfitPayrollGetPeriod($db, $periodId, $instId);
    if (!$period) throw new InvalidArgumentException('Payroll period not found.');
    if (in_array($period['status'], ['approved', 'locked'], true)) throw new InvalidArgumentException('Approved/locked payroll periods cannot be adjusted.');
    if ($userId === '') throw new InvalidArgumentException('Employee is required.');
    $reason = trim((string)($body['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('Adjustment reason is required.');
    $id = generateUuid('payadj');
    $now = gmdate('c');
    $db->prepare("INSERT INTO payroll_adjustments (id, institutionId, periodId, userId, adjustmentType, amount, reason, status, createdBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?)")
        ->execute([$id, $instId, $periodId, $userId, $type, $amount, $reason, (string)($user['id'] ?? ''), $now]);
    logAudit('payroll', 'adjustment_added', 'payroll_adjustment', $id, "Payroll {$type} adjustment {$amount} added for user {$userId}.", ['periodId' => $periodId, 'amount' => $amount, 'reason' => $reason], $user, $instId);
    return ['id' => $id, 'periodId' => $periodId, 'userId' => $userId, 'adjustmentType' => $type, 'amount' => $amount];
}

function oxyfitPayrollPeriodWorkDays(string $startDate, string $endDate): int {
    $start = new DateTime($startDate);
    $end = new DateTime($endDate);
    $days = 0;
    while ($start <= $end) {
        // Monday-Saturday working week (Sunday off) commonly used in Indian gyms/retail.
        if ((int)$start->format('N') !== 7) $days++;
        $start->modify('+1 day');
    }
    return max(1, $days);
}

function oxyfitPayrollCalculatePeriod(PDO $db, string $periodId, array $user): array {
    if (!oxyfitPayrollCanManage($user, 'edit')) throw new RuntimeException('403 Forbidden. Missing permission to calculate payroll.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $period = oxyfitPayrollGetPeriod($db, $periodId, $instId);
    if (!$period) throw new InvalidArgumentException('Payroll period not found.');
    if (in_array($period['status'], ['approved', 'locked'], true)) throw new InvalidArgumentException('Period is already approved or locked.');
    // Profiles in scope
    $params = [$instId];
    $sql = "SELECT p.*, u.name AS userName, u.staffId AS userStaffId, u.role AS userRole, u.status AS userStatus FROM payroll_profiles p JOIN users u ON u.id = p.userId AND u.institutionId = p.institutionId WHERE p.institutionId = ? AND p.status = 'active'";
    if (($period['branchId'] ?? 'all') !== 'all') { $sql .= " AND p.branchId = ?"; $params[] = $period['branchId']; }
    $st = $db->prepare($sql);
    $st->execute($params);
    $profiles = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (empty($profiles)) throw new InvalidArgumentException('No active payroll profiles found for this period. Configure employee payroll profiles first.');

    $startDate = (string)($period['startDate'] ?: $period['month'] . '-01');
    $endDate = (string)($period['endDate'] ?: date('Y-m-t', strtotime($startDate)));
    $periodDays = oxyfitPayrollPeriodWorkDays($startDate, $endDate);
    $now = gmdate('c');
    $processed = [];
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        foreach ($profiles as $p) {
            // Skip locked/approved items to preserve approval immutability.
            $existingSt = $db->prepare("SELECT * FROM payroll_items WHERE periodId = ? AND userId = ? AND institutionId = ? LIMIT 1");
            $existingSt->execute([$periodId, $p['userId'], $instId]);
            $existing = $existingSt->fetch(PDO::FETCH_ASSOC);
            if ($existing && in_array($existing['status'], ['approved', 'paid'], true)) continue;

            $structuresSt = $db->prepare("SELECT * FROM payroll_structures WHERE payrollProfileId = ? AND institutionId = ? AND status = 'active' ORDER BY sortOrder ASC");
            $structuresSt->execute([$p['id'], $instId]);
            $structures = $structuresSt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $base = round((float)$p['baseSalary'], 2);
            $allowances = 0.0; $incentives = 0.0; $bonuses = 0.0; $otherEarnings = 0.0;
            $structDeductions = 0.0;
            $earningsRows = [['component' => 'Basic Salary', 'amount' => $base]];
            $deductionRows = [];
            $grossPctStructures = [];
            foreach ($structures as $c) {
                $amt = (float)$c['amount'];
                if ($c['calcType'] === 'percent_of_base') $amt = $base * $amt / 100.0;
                elseif ($c['calcType'] === 'percent_of_gross') { $grossPctStructures[] = $c; continue; }
                $amt = round($amt, 2);
                $type = strtolower((string)$c['componentType']);
                if ($type === 'deduction') {
                    $structDeductions += $amt;
                    $deductionRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                } elseif ($type === 'allowance' || stripos((string)$c['componentName'], 'allowance') !== false) {
                    $allowances += $amt;
                    $earningsRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                } elseif ($type === 'incentive') {
                    $incentives += $amt;
                    $earningsRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                } elseif ($type === 'bonus') {
                    $bonuses += $amt;
                    $earningsRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                } else {
                    $otherEarnings += $amt;
                    $earningsRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                }
            }

            // Approved adjustments for this period/employee.
            $adjSt = $db->prepare("SELECT * FROM payroll_adjustments WHERE institutionId = ? AND periodId = ? AND userId = ? AND status = 'approved'");
            $adjSt->execute([$instId, $periodId, $p['userId']]);
            foreach ($adjSt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $adj) {
                $a = round((float)$adj['amount'], 2);
                $label = ucfirst((string)$adj['adjustmentType']) . ': ' . trim((string)($adj['reason'] ?? ''));
                switch ($adj['adjustmentType']) {
                    case 'bonus': $bonuses += $a; $earningsRows[] = ['component' => $label, 'amount' => $a]; break;
                    case 'incentive': $incentives += $a; $earningsRows[] = ['component' => $label, 'amount' => $a]; break;
                    case 'allowance': $allowances += $a; $earningsRows[] = ['component' => $label, 'amount' => $a]; break;
                    case 'overtime': $otherEarnings += $a; $earningsRows[] = ['component' => $label, 'amount' => $a]; break;
                    case 'deduction': $structDeductions += $a; $deductionRows[] = ['component' => $label, 'amount' => $a]; break;
                }
            }

            // percent_of_gross components are based on total earnings excluding themselves.
            if (!empty($grossPctStructures)) {
                $preliminaryGross = $base + $allowances + $incentives + $bonuses + $otherEarnings;
                foreach ($grossPctStructures as $c) {
                    $amt = round($preliminaryGross * (float)$c['amount'] / 100.0, 2);
                    $type = strtolower((string)$c['componentType']);
                    if ($type === 'deduction') {
                        $structDeductions += $amt;
                        $deductionRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                    } elseif ($type === 'allowance' || stripos((string)$c['componentName'], 'allowance') !== false) {
                        $allowances += $amt;
                        $earningsRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                    } elseif ($type === 'incentive') {
                        $incentives += $amt;
                        $earningsRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                    } elseif ($type === 'bonus') {
                        $bonuses += $amt;
                        $earningsRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                    } else {
                        $otherEarnings += $amt;
                        $earningsRows[] = ['component' => (string)$c['componentName'], 'amount' => $amt];
                    }
                }
            }

            // Attendance-linked leave/LOP adjustment where configured on the profile.
            $attendanceDays = 0.0; $lopDays = 0.0; $leaveDeduction = 0.0;
            $validationErrors = [];
            if ((int)$p['attendanceLinked'] === 1) {
                $attSt = $db->prepare("SELECT status, COUNT(*) AS cnt FROM staff_attendance WHERE institutionId = ? AND (staffId = ? OR userId = ?) AND date >= ? AND date <= ? GROUP BY status");
                $attSt->execute([$instId, $p['userId'], $p['userId'], $startDate, $endDate]);
                $counts = [];
                foreach ($attSt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $counts[strtolower((string)$r['status'])] = (int)$r['cnt'];
                $present = (int)($counts['present'] ?? 0) + (int)($counts['late'] ?? 0) + (int)($counts['half_day'] ?? 0) * 0.5;
                $absent = (int)($counts['absent'] ?? 0) + (int)($counts['lop'] ?? 0);
                $attendanceDays = $present;
                if ($present + (int)($counts['absent'] ?? 0) + (int)($counts['leave'] ?? 0) <= 0) {
                    $validationErrors[] = 'Attendance-linked payroll requires approved staff attendance records for the period.';
                } else {
                    $lopDays = min((float)$periodDays, max((float)$absent, (float)$periodDays - $present - (int)($counts['leave'] ?? 0) - (int)($counts['paid_leave'] ?? 0)));
                    if ($lopDays < 0) $lopDays = 0.0;
                    if ($lopDays > 0) {
                        $perDay = ($base + $allowances) / $periodDays;
                        $leaveDeduction = round($perDay * $lopDays, 2);
                        $deductionRows[] = ['component' => 'Leave / LOP (' . rtrim(rtrim(number_format($lopDays, 2, '.', ''), '0'), '.') . ' day(s))', 'amount' => $leaveDeduction];
                    }
                }
            }

            // Statutory deductions where enabled.
            $otherDeductions = round($structDeductions, 2);
            if ((int)$p['pfEnabled'] === 1) {
                $pf = round(min($base, 15000.0) * 0.12, 2);
                $otherDeductions = round($otherDeductions + $pf, 2);
                $deductionRows[] = ['component' => 'Provident Fund (Employee 12%)', 'amount' => $pf];
                if (trim((string)($p['pan'] ?? '')) === '') $validationErrors[] = 'PAN is required for PF-enabled payroll profiles.';
            }
            if ((int)$p['professionalTaxEnabled'] === 1) {
                $pt = 200.0;
                $otherDeductions = round($otherDeductions + $pt, 2);
                $deductionRows[] = ['component' => 'Professional Tax', 'amount' => $pt];
            }
            if ($base <= 0) $validationErrors[] = 'Base salary must be greater than zero.';
            if (trim((string)$p['branchId']) === '') $validationErrors[] = 'Employee branch is missing.';
            $currency = strtoupper(trim((string)($p['currency'] ?? 'INR'))) ?: 'INR';

            $gross = round($base + $allowances + $incentives + $bonuses + $otherEarnings, 2);
            $totalDeductions = round($leaveDeduction + $otherDeductions, 2);
            if ($totalDeductions > $gross) {
                $validationErrors[] = 'Total deductions exceed gross earnings. Review salary structure and adjustments.';
            }
            $net = round(max(0.0, $gross - $totalDeductions), 2);

            $itemId = $existing ? (string)$existing['id'] : generateUuid('payitem');
            $vals = [
                $p['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId),
                $p['id'], (string)($p['userName'] ?? ''), (string)($p['employeeCode'] ?? ($p['userStaffId'] ?? '')),
                $base, round($allowances, 2), round($incentives, 2), round($bonuses, 2), round($otherEarnings, 2),
                $leaveDeduction, $otherDeductions, $gross, $totalDeductions, $net,
                round($attendanceDays, 2), round($lopDays, 2),
                json_encode($earningsRows, JSON_UNESCAPED_UNICODE), json_encode($deductionRows, JSON_UNESCAPED_UNICODE),
                json_encode($validationErrors, JSON_UNESCAPED_UNICODE), $now,
            ];
            if ($existing) {
                $db->prepare("UPDATE payroll_items SET branchId = ?, profileId = ?, employeeName = ?, employeeCode = ?, baseSalary = ?, allowances = ?, incentives = ?, bonuses = ?, overtimeAmount = ?, leaveDeduction = ?, otherDeductions = ?, grossEarnings = ?, totalDeductions = ?, netPay = ?, attendanceDays = ?, lopDays = ?, earningsJson = ?, deductionsJson = ?, validationErrorsJson = ?, status = 'draft', calculatedAt = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                    ->execute(array_merge($vals, [$now, $itemId, $instId]));
            } else {
                $db->prepare("INSERT INTO payroll_items (id, institutionId, branchId, periodId, userId, profileId, employeeName, employeeCode, baseSalary, allowances, incentives, bonuses, overtimeAmount, leaveDeduction, otherDeductions, grossEarnings, totalDeductions, netPay, attendanceDays, lopDays, earningsJson, deductionsJson, validationErrorsJson, status, calculatedAt, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?, ?, ?)")
                    ->execute(array_merge([$itemId, $instId], [$vals[0]], [$periodId, (string)$p['userId']], array_slice($vals, 1, 18), [$now, (string)($user['id'] ?? ''), $now, $now]));
            }
            $processed[] = ['itemId' => $itemId, 'userId' => (string)$p['userId'], 'employeeName' => (string)($p['userName'] ?? ''), 'gross' => $gross, 'netPay' => $net, 'validationErrors' => $validationErrors];
        }
        $db->prepare("UPDATE payroll_periods SET status = CASE WHEN status = 'open' THEN 'calculated' ELSE status END, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([$now, $periodId, $instId]);
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('payroll', 'period_calculated', 'payroll_period', $periodId, "Payroll period {$period['month']} calculated for " . count($processed) . ' employee(s).', ['periodId' => $periodId, 'items' => count($processed)], $user, $instId);
    return ['period' => oxyfitPayrollGetPeriod($db, $periodId, $instId), 'processed' => $processed];
}

function oxyfitPayrollApprovePeriod(PDO $db, string $periodId, array $user): array {
    if (!oxyfitPayrollCanManage($user, 'approve')) throw new RuntimeException('403 Forbidden. Missing permission to approve payroll.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $period = oxyfitPayrollGetPeriod($db, $periodId, $instId);
    if (!$period) throw new InvalidArgumentException('Payroll period not found.');
    if ($period['status'] === 'locked') throw new InvalidArgumentException('Payroll period is locked.');
    if ($period['status'] === 'approved') throw new InvalidArgumentException('Payroll period is already approved.');
    $items = $period['items'] ?? [];
    if (empty($items)) throw new InvalidArgumentException('Calculate the payroll period before approval.');
    $blocking = [];
    foreach ($items as $item) {
        $errs = $item['validationErrors'] ?? [];
        if (!empty($errs)) $blocking[] = ($item['employeeName'] ?: $item['userId']) . ': ' . implode(' ', $errs);
        elseif ($item['status'] === 'draft' && empty($item['calculatedAt'])) $blocking[] = ($item['employeeName'] ?: $item['userId']) . ': not calculated.';
    }
    if ($blocking) throw new InvalidArgumentException('Resolve payroll validation errors before approval: ' . implode(' | ', array_slice($blocking, 0, 5)));
    $now = gmdate('c');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $db->prepare("UPDATE payroll_items SET status = 'approved', approvedBy = ?, approvedAt = ?, updatedAt = ? WHERE periodId = ? AND institutionId = ? AND status = 'draft'")
            ->execute([(string)($user['id'] ?? ''), $now, $now, $periodId, $instId]);
        $db->prepare("UPDATE payroll_periods SET status = 'approved', approvedBy = ?, approvedAt = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([(string)($user['id'] ?? ''), $now, $now, $periodId, $instId]);
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('payroll', 'period_approved', 'payroll_period', $periodId, "Payroll period {$period['month']} approved.", ['items' => count($items)], $user, $instId);
    return oxyfitPayrollGetPeriod($db, $periodId, $instId) ?? [];
}

function oxyfitPayrollLockPeriod(PDO $db, string $periodId, array $user): array {
    if (!oxyfitPayrollCanManage($user, 'manage') && !oxyfitPayrollCanManage($user, 'approve')) throw new RuntimeException('403 Forbidden. Missing permission to lock payroll.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $period = oxyfitPayrollGetPeriod($db, $periodId, $instId);
    if (!$period) throw new InvalidArgumentException('Payroll period not found.');
    if (!in_array($period['status'], ['approved'], true)) throw new InvalidArgumentException('Only approved periods can be locked.');
    $now = gmdate('c');
    $db->prepare("UPDATE payroll_periods SET status = 'locked', lockedAt = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([$now, $now, $periodId, $instId]);
    logAudit('payroll', 'period_locked', 'payroll_period', $periodId, "Payroll period {$period['month']} locked.", [], $user, $instId);
    return oxyfitPayrollGetPeriod($db, $periodId, $instId) ?? [];
}

function oxyfitPayrollNextPayslipNo(PDO $db, string $institutionId, string $month): string {
    $now = gmdate('c');
    $seriesKey = 'PAYSLIP-' . $month;
    $prefix = 'PS-' . str_replace('-', '', $month);
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sel = $db->prepare("SELECT id, nextNumber FROM ent_invoice_sequences WHERE institutionId = ? AND legalEntityId = 'payroll' AND seriesKey = ? LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $sel->execute([$institutionId, $seriesKey]);
        $seq = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$seq) {
            try {
                $db->prepare("INSERT INTO ent_invoice_sequences (id, institutionId, legalEntityId, seriesKey, prefix, nextNumber, fiscalYear, resetPolicy, updatedAt) VALUES (?, ?, 'payroll', ?, ?, 1, ?, 'monthly', ?)")
                    ->execute([generateUuid('seq'), $institutionId, $seriesKey, $prefix, substr($month, 0, 4), $now]);
            } catch (Throwable $e) {}
            $sel->execute([$institutionId, $seriesKey]);
            $seq = $sel->fetch(PDO::FETCH_ASSOC);
        }
        $num = max(1, (int)($seq['nextNumber'] ?? 1));
        $db->prepare("UPDATE ent_invoice_sequences SET nextNumber = ?, updatedAt = ? WHERE id = ?")->execute([$num + 1, $now, $seq['id']]);
        if ($started && $db->inTransaction()) $db->commit();
        return sprintf('%s-%04d', $prefix, $num);
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function oxyfitPayrollGeneratePayslip(PDO $db, string $itemId, array $user): array {
    if (!oxyfitPayrollCanManage($user, 'create')) throw new RuntimeException('403 Forbidden. Missing permission to generate payslips.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $st = $db->prepare("SELECT i.*, p.month, p.status AS periodStatus, p.startDate AS periodStartDate, p.endDate AS periodEndDate FROM payroll_items i JOIN payroll_periods p ON p.id = i.periodId AND p.institutionId = i.institutionId WHERE i.id = ? AND i.institutionId = ? LIMIT 1");
    $st->execute([$itemId, $instId]);
    $item = $st->fetch(PDO::FETCH_ASSOC);
    if (!$item) throw new InvalidArgumentException('Payroll item not found.');
    if (!in_array($item['periodStatus'], ['approved', 'locked'], true)) throw new InvalidArgumentException('Approve the payroll period before generating final payslips.');
    if (!in_array($item['status'], ['approved', 'paid'], true)) throw new InvalidArgumentException('Payroll item must be approved before generating a payslip.');
    $errs = json_decode((string)($item['validationErrorsJson'] ?? '[]'), true) ?: [];
    if (!empty($errs)) throw new InvalidArgumentException('Resolve validation errors before generating the payslip: ' . implode(' ', $errs));
    $dup = $db->prepare("SELECT * FROM payroll_payslips WHERE payrollItemId = ? AND institutionId = ? LIMIT 1");
    $dup->execute([$itemId, $instId]);
    $existingSlip = $dup->fetch(PDO::FETCH_ASSOC);
    if ($existingSlip) return $existingSlip;

    $profile = $db->prepare("SELECT * FROM payroll_profiles WHERE id = ? AND institutionId = ? LIMIT 1");
    $profile->execute([$item['profileId'], $instId]);
    $profRow = $profile->fetch(PDO::FETCH_ASSOC) ?: [];
    $userStmt = $db->prepare("SELECT id, name, username, email, role, designation, department, branchId, joiningDate, staffId FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
    $userStmt->execute([$item['userId'], $instId]);
    $empRow = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $orgStmt = $db->prepare("SELECT * FROM institutions WHERE id = ? LIMIT 1");
    $orgStmt->execute([$instId]);
    $org = $orgStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $branchStmt = $db->prepare("SELECT * FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
    $branchStmt->execute([$instId, $item['branchId'], $item['branchId']]);
    $branch = $branchStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $employerIdentity = oxyfitSupplierIdentity($db, $instId, (string)$item['branchId']);

    $now = gmdate('c');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $payslipNo = oxyfitPayrollNextPayslipNo($db, $instId, (string)$item['month']);
        $id = generateUuid('payslip');
        $snapshot = [
            'payslipNo' => $payslipNo,
            'month' => $item['month'],
            'periodStart' => (string)($item['periodStartDate'] ?? ''),
            'periodEnd' => (string)($item['periodEndDate'] ?? ''),
            'issueDate' => date('Y-m-d'),
            'currency' => strtoupper((string)($profRow['currency'] ?? 'INR')) ?: 'INR',
            'employee' => [
                'id' => (string)$item['userId'],
                'name' => (string)($item['employeeName'] ?: ($empRow['name'] ?? '')),
                'code' => (string)($item['employeeCode'] ?? ($empRow['staffId'] ?? '')),
                'designation' => (string)($profRow['designation'] ?? ($empRow['designation'] ?? '')),
                'department' => (string)($profRow['department'] ?? ($empRow['department'] ?? '')),
                'pan' => (string)($profRow['pan'] ?? ''),
                'uan' => (string)($profRow['uan'] ?? ''),
                'bankName' => (string)($profRow['bankName'] ?? ''),
                'bankAccountLast4' => (string)($profRow['bankAccountLast4'] ?? ''),
                'attendanceDays' => (float)$item['attendanceDays'],
                'lopDays' => (float)$item['lopDays'],
            ],
            'employer' => [
                'name' => $employerIdentity['legalName'],
                'legalName' => $employerIdentity['legalName'],
                'tagline' => $employerIdentity['tagline'],
                'address' => (string)($org['address'] ?? ''),
                'branch' => (string)($branch['name'] ?? $item['branchId']),
            ],
            'earnings' => json_decode((string)($item['earningsJson'] ?? '[]'), true) ?: [],
            'deductions' => json_decode((string)($item['deductionsJson'] ?? '[]'), true) ?: [],
            'baseSalary' => (float)$item['baseSalary'],
            'allowances' => (float)$item['allowances'],
            'incentives' => (float)$item['incentives'],
            'bonuses' => (float)$item['bonuses'],
            'overtimeAmount' => (float)$item['overtimeAmount'],
            'leaveDeduction' => (float)$item['leaveDeduction'],
            'otherDeductions' => (float)$item['otherDeductions'],
            'gross' => (float)$item['grossEarnings'],
            'deductionsTotal' => (float)$item['totalDeductions'],
            'net' => (float)$item['netPay'],
            'paymentMethod' => (string)($item['paymentMethod'] ?? 'Bank Transfer'),
            'paymentRef' => (string)($item['paymentRef'] ?? ''),
        ];
        $db->prepare("INSERT INTO payroll_payslips (id, institutionId, branchId, periodId, payrollItemId, userId, payslipNo, issueDate, gross, deductions, net, currency, snapshotJson, status, generatedBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'issued', ?, ?)")
            ->execute([$id, $instId, $item['branchId'] ?? 'HQ', $item['periodId'], $itemId, $item['userId'], $payslipNo, date('Y-m-d'), $item['grossEarnings'], $item['totalDeductions'], $item['netPay'], $snapshot['currency'], json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (string)($user['id'] ?? ''), $now]);
        $db->prepare("UPDATE payroll_items SET payslipNo = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([$payslipNo, $now, $itemId, $instId]);
        // Mirror into legacy staff_salaries so existing payslip email/reporting surfaces remain informed.
        try {
            $salExisting = $db->prepare("SELECT id FROM staff_salaries WHERE institutionId = ? AND payslipId = ? LIMIT 1");
            $salExisting->execute([$instId, $id]);
            if (!$salExisting->fetchColumn()) {
                $db->prepare("INSERT INTO staff_salaries (id, institutionId, invoiceId, staffId, staffName, role, branchId, month, baseSalary, bonus, deductions, paidAmount, paymentDate, paymentMethod, status, createdBy, createdAt, periodId, payslipId) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PAID', ?, ?, ?, ?)")
                    ->execute([
                        generateUuid('sal'), $instId, $payslipNo, (string)$item['userId'],
                        (string)($item['employeeName'] ?: ($empRow['name'] ?? '')), (string)($empRow['role'] ?? 'staff'),
                        $item['branchId'] ?? 'HQ', (string)$item['month'], $item['baseSalary'],
                        round((float)$item['bonuses'] + (float)$item['incentives'], 2), $item['totalDeductions'],
                        $item['netPay'], date('Y-m-d'), (string)($item['paymentMethod'] ?? 'Bank Transfer'),
                        (string)($user['id'] ?? ''), $now, $item['periodId'], $id,
                    ]);
            }
        } catch (Throwable $e) {}
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('payslips', 'generated', 'payslip', $id, "Payslip {$payslipNo} generated for {$item['employeeName']} ({$item['month']}).", ['payslipNo' => $payslipNo, 'net' => $item['netPay']], $user, $instId, $item['branchId'] ?? null);
    return oxyfitPayrollGetPayslip($db, $id, $instId) ?? [];
}

function oxyfitPayrollGetPayslip(PDO $db, string $id, string $institutionId): ?array {
    $st = $db->prepare("SELECT * FROM payroll_payslips WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $row['snapshot'] = json_decode((string)($row['snapshotJson'] ?? '{}'), true) ?: [];
    return $row;
}

function oxyfitPayrollGenerateAllPayslips(PDO $db, string $periodId, array $user): array {
    if (!oxyfitPayrollCanManage($user, 'create')) throw new RuntimeException('403 Forbidden. Missing permission to generate payslips.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $period = oxyfitPayrollGetPeriod($db, $periodId, $instId);
    if (!$period) throw new InvalidArgumentException('Payroll period not found.');
    if (!in_array($period['status'], ['approved', 'locked'], true)) throw new InvalidArgumentException('Approve the payroll period before generating payslips.');
    $generated = [];
    $skipped = [];
    foreach ($period['items'] as $item) {
        try {
            $slip = oxyfitPayrollGeneratePayslip($db, (string)$item['id'], $user);
            $generated[] = ['id' => $slip['id'] ?? '', 'payslipNo' => $slip['payslipNo'] ?? '', 'userId' => $item['userId']];
        } catch (Throwable $e) {
            $skipped[] = ['userId' => $item['userId'], 'reason' => $e->getMessage()];
        }
    }
    return ['generated' => $generated, 'skipped' => $skipped, 'count' => count($generated)];
}

function oxyfitPayrollPayslipPdf(array $payslip): string {
    $s = $payslip['snapshot'] ?? (json_decode((string)($payslip['snapshotJson'] ?? '{}'), true) ?: []);
    $emp = $s['employee'] ?? [];
    $employer = $s['employer'] ?? [];
    $fmt = static fn($n) => number_format((float)$n, 2);

    $earners = ['Base pay' => 0.0, 'Overtime' => 0.0, 'Bonus or commission' => 0.0, 'Allowance' => 0.0, 'Other earnings' => 0.0];
    $deducts = ['Income tax' => 0.0, 'Retirement contribution' => 0.0, 'Insurance' => 0.0, 'Other deduction' => 0.0, 'Additional deduction' => 0.0];

    foreach (($s['earnings'] ?? []) as $row) {
        $name = strtolower(trim((string)($row['component'] ?? ($row['name'] ?? ''))));
        $amt = (float)($row['amount'] ?? 0);
        if ($amt == 0.0 && $name === '') continue;
        if (strpos($name, 'overtime') !== false) $earners['Overtime'] += $amt;
        elseif (strpos($name, 'bonus') !== false || strpos($name, 'commission') !== false || strpos($name, 'incentive') !== false) $earners['Bonus or commission'] += $amt;
        elseif (strpos($name, 'allowance') !== false || strpos($name, 'hra') !== false || strpos($name, 'dearness') !== false) $earners['Allowance'] += $amt;
        elseif (strpos($name, 'basic') !== false || strpos($name, 'base') !== false) $earners['Base pay'] += $amt;
        else $earners['Other earnings'] += $amt;
    }
    if (array_sum($earners) == 0.0) {
        $baseSalary = (float)($s['baseSalary'] ?? 0);
        $overtime = (float)($s['overtimeAmount'] ?? 0);
        $bonus = (float)($s['bonuses'] ?? 0) + (float)($s['incentives'] ?? 0);
        $allowance = (float)($s['allowances'] ?? 0);
        if ($baseSalary != 0.0 || $overtime != 0.0 || $bonus != 0.0 || $allowance != 0.0) {
            $earners['Base pay'] = $baseSalary;
            $earners['Overtime'] = $overtime;
            $earners['Bonus or commission'] = $bonus;
            $earners['Allowance'] = $allowance;
            $structuredSum = $baseSalary + $overtime + $bonus + $allowance;
            $gross = (float)($payslip['gross'] ?? ($s['gross'] ?? 0));
            if ($gross - $structuredSum > 0.009) $earners['Other earnings'] += round($gross - $structuredSum, 2);
        }
    }

    foreach (($s['deductions'] ?? []) as $row) {
        $name = strtolower(trim((string)($row['component'] ?? ($row['name'] ?? ''))));
        $amt = (float)($row['amount'] ?? 0);
        if ($amt == 0.0 && $name === '') continue;
        if (strpos($name, 'income tax') !== false || strpos($name, 'tds') !== false || strpos($name, 'tax') !== false) $deducts['Income tax'] += $amt;
        elseif (strpos($name, 'provident') !== false || strpos($name, 'pf') !== false || strpos($name, 'retirement') !== false || strpos($name, 'pension') !== false) $deducts['Retirement contribution'] += $amt;
        elseif (strpos($name, 'insurance') !== false || strpos($name, 'esi') !== false || strpos($name, 'health') !== false) $deducts['Insurance'] += $amt;
        elseif (strpos($name, 'other') !== false || strpos($name, 'leave') !== false || strpos($name, 'lop') !== false) $deducts['Other deduction'] += $amt;
        else $deducts['Additional deduction'] += $amt;
    }
    if (array_sum($deducts) == 0.0) {
        $leave = (float)($s['leaveDeduction'] ?? 0);
        $other = (float)($s['otherDeductions'] ?? 0);
        if ($leave != 0.0 || $other != 0.0) {
            $deducts['Other deduction'] = $leave;
            $deducts['Additional deduction'] = $other;
        }
    }

    $periodStart = trim((string)($s['periodStart'] ?? ''));
    $periodEnd = trim((string)($s['periodEnd'] ?? ''));
    $payPeriod = ($periodStart !== '' && $periodEnd !== '') ? ($periodStart . ' - ' . $periodEnd) : (string)($s['month'] ?? '');
    if (isset($employer['legalName'])) {
        $employerName = (string)$employer['legalName'];
        $employerTagline = (string)($employer['tagline'] ?? '');
    } else {
        // Payslips issued before the employer identity was snapshotted.
        $employerName = '';
        $employerTagline = null;
    }
    $identity = oxyfitSupplierIdentity(getDB(), (string)($payslip['institutionId'] ?? OXYFIT_OPERATOR_INSTITUTION), (string)($payslip['branchId'] ?? ''));
    if ($employerName === '') $employerName = $identity['legalName'];
    if ($employerTagline === null) $employerTagline = $identity['tagline'];

    return oxyfitPayslipTemplatePdf([
        'employer' => $employerName,
        'employerTagline' => $employerTagline,
        'footerLines' => $identity['footerLines'],
        'payPeriod' => $payPeriod,
        'employee' => (string)($emp['name'] ?? ''),
        'payDate' => (string)($payslip['issueDate'] ?? ($s['issueDate'] ?? '')),
        'employeeId' => (string)($emp['code'] ?? ($emp['id'] ?? '')),
        'currency' => strtoupper((string)($payslip['currency'] ?? ($s['currency'] ?? 'INR'))) ?: 'INR',
        'role' => (string)($emp['designation'] ?? ''),
        'department' => (string)($emp['department'] ?? ''),
        'earnings' => array_values($earners),
        'deductions' => array_values($deducts),
        'grossPay' => (float)($payslip['gross'] ?? ($s['gross'] ?? array_sum($earners))),
        'totalDeductions' => (float)($payslip['deductions'] ?? ($s['deductionsTotal'] ?? array_sum($deducts))),
        'netPay' => (float)($payslip['net'] ?? ($s['net'] ?? 0)),
        'paymentMethod' => (string)($s['paymentMethod'] ?? ''),
        'paymentReference' => (string)($s['paymentRef'] ?? ''),
    ]);
}

function oxyfitPayrollListPayslips(PDO $db, array $user, array $filters = []): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $role = normalizeRoleKey($user['role'] ?? '');
    $params = [$instId];
    $where = ['institutionId = ?'];
    if ($role === 'member') return [];
    $branchIds = null;
    if (!isRootUser($user) && !isTenantAdmin($user) && !in_array($role, ['global_manager'], true)) {
        $scoped = function_exists('getScopedBranchIds') ? getScopedBranchIds($user, $db) : null;
        if (is_array($scoped)) {
            $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
            if (empty($clean)) return [];
            $where[] = 'branchId IN (' . implode(',', array_fill(0, count($clean), '?')) . ')';
            foreach ($clean as $b) $params[] = $b;
        }
    }
    // Employees may always view their own payslips; non-managers are restricted to their own records.
    if (!empty($filters['selfOnly'])) {
        $where[] = 'userId = ?';
        $params[] = (string)($user['id'] ?? '');
    } elseif (!empty($filters['userId'])) {
        if (!oxyfitPayrollCanManage($user, 'view')) {
            if ((string)$filters['userId'] !== (string)($user['id'] ?? '')) throw new RuntimeException('403 Forbidden. You can only view your own payslips.');
        }
        $where[] = 'userId = ?';
        $params[] = (string)$filters['userId'];
    } elseif (!oxyfitPayrollCanManage($user, 'view')) {
        $where[] = 'userId = ?';
        $params[] = (string)($user['id'] ?? '');
    }
    if (!empty($filters['periodId'])) { $where[] = 'periodId = ?'; $params[] = (string)$filters['periodId']; }
    if (!empty($filters['q'])) {
        $where[] = '(payslipNo LIKE ? OR userId LIKE ?)';
        $q = '%' . $filters['q'] . '%';
        $params[] = $q; $params[] = $q;
    }
    $stmt = $db->prepare("SELECT * FROM payroll_payslips WHERE " . implode(' AND ', $where) . " ORDER BY createdAt DESC LIMIT 500");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$r) $r['snapshot'] = json_decode((string)($r['snapshotJson'] ?? '{}'), true) ?: [];
    unset($r);
    return $rows;
}
