<?php
// OxyFit - Workflow Automation & Scheduled Follow-Up Engine

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/queue.php';

function triggerWorkflowEvent(PDO $db, $triggerEvent, array $ctx) {
    $institutionId = $ctx['institutionId'] ?? 'inst_default';
    $branchId = $ctx['branchId'] ?? oxyfitResolveDefaultBranchId($db, $institutionId);
    $entityId = trim((string)($ctx['entityId'] ?? ''));
    $bucket = trim((string)($ctx['bucket'] ?? date('Y-m-d')));

    $stmt = $db->prepare("SELECT * FROM automation_workflows WHERE institutionId = ? AND triggerEvent = ? AND isActive = 1 AND (branchId = 'all' OR branchId = ?)");
    $stmt->execute([$institutionId, $triggerEvent, $branchId]);
    $workflows = $stmt->fetchAll();

    // If no tenant-specific workflow matches and not inst_default, fallback only if tenant has workflows? No: tenant isolation!
    $executed = 0;
    $results = [];
    $now = date('c');

    foreach ($workflows as $wf) {
        $targetKey = "{$wf['id']}:{$triggerEvent}:{$entityId}:{$bucket}";
        $dup = $db->prepare("SELECT id FROM workflow_execution_logs WHERE targetKey = ?");
        $dup->execute([$targetKey]);
        if ($dup->fetch()) {
            continue; // Duplicate prevention
        }

        $payload = [
            'institutionId' => $institutionId,
            'branchId' => $branchId,
            'eventCode' => $triggerEvent,
            'recipientType' => $wf['targetAudience'] ?? ($ctx['recipientType'] ?? 'parent'),
            'recipientName' => $ctx['recipientName'] ?? ($ctx['variables']['studentName'] ?? 'Applicant'),
            'recipientPhone' => $ctx['recipientPhone'] ?? '',
            'recipientEmail' => $ctx['recipientEmail'] ?? '',
            'channel' => $wf['channel'] ?? 'both',
            'templateCode' => $wf['templateCode'] ?: $triggerEvent,
            'variables' => $ctx['variables'] ?? [],
            'maxAttempts' => (int)($wf['maxRetries'] ?? 3),
            'triggeredBy' => "Workflow: {$wf['name']}"
        ];

        $delayMins = (int)($wf['delayMinutes'] ?? 0);
        $status = 'executed';
        $notifId = null;
        $details = '';

        if ($delayMins > 0) {
            $runAt = date('c', time() + ($delayMins * 60));
            $jobId = enqueueJob($db, 'notification', $payload, $institutionId, $branchId, (int)($wf['maxRetries'] ?? 3), $runAt);
            $status = 'queued';
            $details = "Scheduled job {$jobId} with {$delayMins}m delay.";
        } else {
            $res = dispatchCentralNotification($db, $payload);
            $notifId = $res['notificationId'] ?? null;
            $status = !empty($res['success']) ? 'executed' : 'failed';
            $details = $res['error'] ?? "Sent via {$wf['channel']}";
        }

        $logId = generateUuid('wfel');
        $db->prepare("INSERT INTO workflow_execution_logs (id, workflowId, institutionId, branchId, targetKey, triggerEvent, status, notificationId, details, executedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$logId, $wf['id'], $institutionId, $branchId, $targetKey, $triggerEvent, $status, $notifId, $details, $now]);

        $db->prepare("UPDATE automation_workflows SET lastRunAt = ? WHERE id = ?")->execute([$now, $wf['id']]);
        $executed++;
        $results[] = ['workflowId' => $wf['id'], 'status' => $status, 'notificationId' => $notifId, 'details' => $details];
    }

    return ['executed' => $executed, 'results' => $results];
}

function runScheduledWorkflows(PDO $db, ?string $onlyInstitutionId = null) {
    $today = date('Y-m-d');
    $totalExecuted = 0;
    $renewalTasks = 0;

    $wfSql = "SELECT * FROM automation_workflows WHERE isActive = 1 AND scheduleCron IS NOT NULL AND scheduleCron != '' AND scheduleCron != 'immediate'";
    if ($onlyInstitutionId !== null) {
        $wfStmt = $db->prepare($wfSql . " AND institutionId = ?");
        $wfStmt->execute([$onlyInstitutionId]);
        $workflows = $wfStmt->fetchAll();
    } else {
        $workflows = $db->query($wfSql)->fetchAll();
    }

    foreach ($workflows as $wf) {
        $instId = $wf['institutionId'];
        $branchScope = $wf['branchId'];
        $trigger = $wf['triggerEvent'];
        $offsetDays = max(0, (int)($wf['offsetDays'] ?? 0));

        // 1. Overdue Tuition Fee Reminder / Due-Date Reminder
        if ($trigger === 'fee_overdue' || $trigger === 'fee_on_due') {
            $sql = "SELECT id, studentId, name, parentName, phone, email, branchId, dueAmount, monthlyFee, joinDate FROM students WHERE institutionId = ? AND accountStatus = 'active' AND dueAmount > 0";
            $params = [$instId];
            if ($branchScope !== 'all') {
                $sql .= " AND branchId = ?";
                $params[] = $branchScope;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $st) {
                // Due date is derived from the admission/join date plus the workflow's offset.
                $joinDate = (string)($st['joinDate'] ?? '');
                if ($trigger === 'fee_on_due') {
                    // Remind exactly on the due date only (joinDate + offsetDays == today).
                    if (!oxyfitIsValidYmdDate($joinDate)) continue;
                    $dueTs = strtotime($joinDate . ' +' . $offsetDays . ' days');
                    if ($dueTs === false || date('Y-m-d', $dueTs) !== $today) continue;
                } else {
                    // Overdue: remind only once the due date has passed (joinDate + offsetDays < today).
                    if (oxyfitIsValidYmdDate($joinDate)) {
                        $dueTs = strtotime($joinDate . ' +' . $offsetDays . ' days');
                        if ($dueTs !== false && date('Y-m-d', $dueTs) >= $today) continue;
                    }
                }
                $res = triggerWorkflowEvent($db, $trigger, [
                    'institutionId' => $instId,
                    'branchId' => $st['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId),
                    'entityId' => $st['studentId'],
                    'bucket' => $today,
                    'recipientName' => $st['parentName'] ?: $st['name'],
                    'recipientPhone' => $st['phone'] ?? '',
                    'recipientEmail' => $st['email'] ?? '',
                    'variables' => [
                        'studentName' => $st['name'],
                        'parentName' => $st['parentName'] ?: $st['name'],
                        'outstandingBalance' => '₹' . number_format((float)$st['dueAmount'], 2),
                        'paymentAmount' => '₹' . number_format((float)$st['monthlyFee'], 2)
                    ]
                ]);
                $totalExecuted += $res['executed'];
            }
        }

        // 2. Pending Admission Reminder to Branch/Tenant Admin
        if ($trigger === 'pending_approval_reminder' || $trigger === 'admission_incomplete_followup') {
            $sql = "SELECT id, applicationId, name, parentName, phone, email, branchId, createdAt FROM pending_admissions WHERE institutionId = ? AND status = 'pending'";
            $params = [$instId];
            if ($branchScope !== 'all') {
                $sql .= " AND branchId = ?";
                $params[] = $branchScope;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $adm) {
                $res = triggerWorkflowEvent($db, $trigger, [
                    'institutionId' => $instId,
                    'branchId' => $adm['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId),
                    'entityId' => $adm['applicationId'],
                    'bucket' => $today,
                    'recipientName' => $adm['parentName'] ?: $adm['name'],
                    'recipientPhone' => $adm['phone'] ?? '',
                    'recipientEmail' => $adm['email'] ?? '',
                    'variables' => [
                        'studentName' => $adm['name'],
                        'parentName' => $adm['parentName'] ?: $adm['name'],
                        'applicationNumber' => $adm['applicationId']
                    ]
                ]);
                $totalExecuted += $res['executed'];
            }
        }

        // Member lifecycle automations (expiry, birthday, survey, workout, PT reminder, feedback).
        if (in_array($trigger, ['membership_expiry_reminder', 'birthday_greeting', 'satisfaction_survey', 'workout_reminder', 'pt_session_reminder', 'feedback_request'], true)) {
            foreach (oxyfitAutomationCandidates($db, $instId, $branchScope, $trigger, $offsetDays, $today) as $c) {
                $res = triggerWorkflowEvent($db, $trigger, [
                    'institutionId' => $instId,
                    'branchId' => $c['branchId'] ?: oxyfitResolveDefaultBranchId($db, $instId),
                    'entityId' => $c['entityId'],
                    'bucket' => $c['bucket'],
                    'recipientType' => 'member',
                    'recipientName' => $c['name'],
                    'recipientPhone' => $c['phone'] ?? '',
                    'recipientEmail' => $c['email'] ?? '',
                    'variables' => $c['variables']
                ]);
                $totalExecuted += $res['executed'];
                if ($trigger === 'membership_expiry_reminder' && oxyfitRenewalFollowupEnsure($db, $instId, $c['student'], $c['bucket'])) {
                    $renewalTasks++;
                }
            }
        }

        // 3. Daily Attendance Summary for Tenant / Branch Admins
        if ($trigger === 'attendance_daily_summary') {
            $bSql = "SELECT code, name FROM branches WHERE institutionId = ? AND status = 'active'";
            $bParams = [$instId];
            if ($branchScope !== 'all') {
                $bSql .= " AND code = ?";
                $bParams[] = $branchScope;
            }
            $bStmt = $db->prepare($bSql);
            $bStmt->execute($bParams);
            foreach ($bStmt->fetchAll() as $br) {
                $pCnt = (int)$db->query("SELECT COUNT(*) FROM attendance WHERE institutionId = " . $db->quote($instId) . " AND branchId = " . $db->quote($br['code']) . " AND date = " . $db->quote($today) . " AND status = 'present'")->fetchColumn();
                $aCnt = (int)$db->query("SELECT COUNT(*) FROM attendance WHERE institutionId = " . $db->quote($instId) . " AND branchId = " . $db->quote($br['code']) . " AND date = " . $db->quote($today) . " AND status = 'absent'")->fetchColumn();
                // Prefer branch manager(s) of this branch, then tenant admins.
                $admStmt = $db->prepare("SELECT name, phone, email FROM users WHERE institutionId = ? AND role IN ('branch_manager', 'admin', 'global_manager') AND status = 'active' AND (branchId = ? OR role IN ('admin', 'global_manager') OR branchId IS NULL OR branchId = '' OR branchId = 'all') ORDER BY CASE WHEN branchId = ? THEN 0 WHEN role = 'admin' THEN 1 ELSE 2 END LIMIT 1");
                $admStmt->execute([$instId, $br['code'], $br['code']]);
                $admUser = $admStmt->fetch();
                if ($admUser) {
                    $res = triggerWorkflowEvent($db, $trigger, [
                        'institutionId' => $instId,
                        'branchId' => $br['code'],
                        'entityId' => $br['code'],
                        'bucket' => $today,
                        'recipientName' => $admUser['name'],
                        'recipientPhone' => $admUser['phone'] ?? '',
                        'recipientEmail' => $admUser['email'] ?? '',
                        'variables' => [
                            'branchName' => $br['name'],
                            'attendanceDate' => $today,
                            'examDetails' => "Daily Summary for {$br['name']} ({$today}): {$pCnt} Present, {$aCnt} Absent."
                        ]
                    ]);
                    $totalExecuted += $res['executed'];
                }
            }
        }
    }

    return ['scheduledExecuted' => $totalExecuted, 'renewalTasksCreated' => $renewalTasks];
}


/** Members due for a lifecycle automation today. Each candidate carries a stable bucket for de-duplication. */
function oxyfitAutomationCandidates(PDO $db, string $instId, string $branchScope, string $trigger, int $offsetDays, string $today): array {
    $branchSql = $branchScope !== 'all' ? ' AND s.branchId = ?' : '';
    $bind = static function (array $p) use ($branchScope) { if ($branchScope !== 'all') $p[] = $branchScope; return $p; };
    $out = [];
    $mk = static function (array $s, string $bucket, array $vars) {
        return ['entityId' => (string)$s['studentId'], 'bucket' => $bucket, 'branchId' => (string)($s['branchId'] ?? ''), 'name' => (string)$s['name'], 'phone' => (string)($s['phone'] ?? ''), 'email' => (string)($s['email'] ?? ''), 'student' => $s,
            'variables' => $vars + ['studentName' => $s['name'], 'parentName' => $s['name'], 'membershipPlan' => (string)($s['membershipPlan'] ?? '')]];
    };
    $cols = "s.id, s.institutionId, s.studentId, s.name, s.phone, s.email, s.branchId, s.membershipPlan, s.membershipExpiresAt, s.dob, s.joinDate";
    $active = "s.institutionId = ? AND COALESCE(s.accountStatus, 'active') = 'active' AND COALESCE(s.isDemo, 0) = 0";
    try {
        if ($trigger === 'membership_expiry_reminder') {
            $target = date('Y-m-d', strtotime($today . ' +' . ($offsetDays > 0 ? $offsetDays : 7) . ' days'));
            $st = $db->prepare("SELECT {$cols} FROM students s WHERE {$active} AND s.membershipExpiresAt LIKE ? AND COALESCE(s.membershipStatus, 'active') NOT IN ('cancelled')" . $branchSql);
            $st->execute($bind([$instId, $target . '%']));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $out[] = $mk($s, 'exp:' . $target, ['expiryDate' => $target, 'examDetails' => 'Membership expires on ' . $target]);
        } elseif ($trigger === 'birthday_greeting') {
            $st = $db->prepare("SELECT {$cols} FROM students s WHERE {$active} AND s.dob LIKE ?" . $branchSql);
            $st->execute($bind([$instId, '%-' . substr($today, 5, 5)]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $out[] = $mk($s, 'bday:' . substr($today, 0, 4), []);
        } elseif ($trigger === 'satisfaction_survey') {
            $joined = date('Y-m-d', strtotime($today . ' -' . ($offsetDays > 0 ? $offsetDays : 30) . ' days'));
            $st = $db->prepare("SELECT {$cols} FROM students s WHERE {$active} AND s.joinDate LIKE ?" . $branchSql);
            $st->execute($bind([$instId, $joined . '%']));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $out[] = $mk($s, 'survey:' . $joined, []);
        } elseif ($trigger === 'workout_reminder') {
            $since = date('Y-m-d', strtotime($today . ' -' . ($offsetDays > 0 ? $offsetDays : 3) . ' days'));
            $st = $db->prepare("SELECT DISTINCT {$cols}, w.title AS planTitle FROM students s JOIN pt_workout_plans w ON w.institutionId = s.institutionId AND (w.memberId = s.studentId OR w.memberId = s.id) AND w.status = 'active' WHERE {$active}" . $branchSql
                . " AND NOT EXISTS (SELECT 1 FROM attendance a WHERE a.institutionId = s.institutionId AND (a.studentId = s.studentId OR a.studentId = s.id) AND a.date >= ? AND a.status = 'present')");
            $st->execute(array_merge($bind([$instId]), [$since]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $out[] = $mk($s, 'wk:' . $today, ['examDetails' => 'Workout plan: ' . ($s['planTitle'] ?? '')]);
        } elseif ($trigger === 'pt_session_reminder' || $trigger === 'feedback_request') {
            $day = $trigger === 'pt_session_reminder' ? date('Y-m-d', strtotime($today . ' +1 day')) : date('Y-m-d', strtotime($today . ' -1 day'));
            $status = $trigger === 'pt_session_reminder' ? "p.status IN ('scheduled','confirmed')" : "p.status = 'completed'";
            $st = $db->prepare("SELECT {$cols}, p.id AS sessionId, p.startTime, u.name AS trainerName FROM pt_sessions p JOIN students s ON s.institutionId = p.institutionId AND (s.studentId = p.memberId OR s.id = p.memberId) LEFT JOIN users u ON u.id = p.trainerId WHERE {$active} AND p.sessionDate = ? AND {$status}" . $branchSql);
            $st->execute(array_merge([$instId, $day], $branchScope !== 'all' ? [$branchScope] : []));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $c = $mk($s, 'pt:' . $s['sessionId'], ['examDetails' => trim('PT session ' . $day . ' ' . ($s['startTime'] ?? '') . ' with ' . ($s['trainerName'] ?? 'your trainer')), 'trainerName' => (string)($s['trainerName'] ?? '')]);
                $c['entityId'] = (string)$s['sessionId'];
                $out[] = $c;
            }
        }
    } catch (Throwable $e) {
        error_log('[Automation candidates] ' . $trigger . ': ' . $e->getMessage());
    }
    return $out;
}

/**
 * Renewal opportunity in the CRM: one open renewal lead per member and expiry date, with a follow-up
 * task for the member's original salesperson (or a branch manager). Returns true when created.
 */
function oxyfitRenewalFollowupEnsure(PDO $db, string $instId, array $student, string $bucket): bool {
    try {
        $sid = (string)$student['studentId'];
        $chk = $db->prepare("SELECT id FROM enquiries WHERE institutionId = ? AND memberStudentId = ? AND category = 'renewal' AND status NOT IN ('converted','lost') LIMIT 1");
        $chk->execute([$instId, $sid]);
        if ($chk->fetchColumn()) return false;
        $own = $db->prepare("SELECT currentOwnerId, currentOwnerName FROM enquiries WHERE institutionId = ? AND convertedStudentId = ? AND currentOwnerId IS NOT NULL ORDER BY convertedAt DESC LIMIT 1");
        $own->execute([$instId, $sid]);
        $owner = $own->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$owner) {
            $bm = $db->prepare("SELECT id AS currentOwnerId, name AS currentOwnerName FROM users WHERE institutionId = ? AND status = 'active' AND role IN ('branch_manager','admin') ORDER BY CASE WHEN branchId = ? THEN 0 WHEN role = 'branch_manager' THEN 1 ELSE 2 END LIMIT 1");
            $bm->execute([$instId, (string)($student['branchId'] ?? '')]);
            $owner = $bm->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        require_once __DIR__ . '/crm.php';
        $expiry = substr((string)($student['membershipExpiresAt'] ?? ''), 0, 10);
        $enq = createEnquiry($db, [
            'institutionId' => $instId, 'branchId' => $student['branchId'] ?? '', 'name' => $student['name'],
            'phone' => (string)($student['phone'] ?? ''), 'email' => (string)($student['email'] ?? ''),
            'source' => 'membership_renewal', 'interest' => trim('Renewal ' . ($student['membershipPlan'] ?? '')),
            'priority' => 'high', 'notes' => 'Membership expires on ' . $expiry . '. Contact the member about renewal.',
            'ownerUserId' => $owner['currentOwnerId'] ?? null, 'confirmDuplicate' => true, 'nextFollowUpAt' => date('c'),
        ], ['username' => 'automation', 'institutionId' => $instId]);
        $now = date('c');
        $db->prepare("UPDATE enquiries SET category = 'renewal', memberStudentId = ?, currentOwnerId = ?, currentOwnerName = ? WHERE id = ?")
            ->execute([$sid, $owner['currentOwnerId'] ?? null, $owner['currentOwnerName'] ?? null, $enq['id']]);
        $db->prepare("INSERT INTO crm_followups (id, institutionId, branchId, enquiryId, ownerUserId, ownerName, assignedTo, assignedName, dueAt, status, priority, channel, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'high', 'call', ?, 'automation', ?, ?)")
            ->execute([generateUuid('fol'), $instId, $enq['branchId'], $enq['id'], $owner['currentOwnerId'] ?? null, $owner['currentOwnerName'] ?? null, $owner['currentOwnerId'] ?? null, $owner['currentOwnerName'] ?? null, $now,
                'Renewal call: membership expires ' . $expiry . '.', $now, $now]);
        logAudit('crm', 'renewal_task_created', 'enquiry', $enq['id'], "Renewal follow-up created for member {$sid} (expires {$expiry}).", ['bucket' => $bucket], ['username' => 'automation', 'role' => 'system'], $instId, $enq['branchId']);
        return true;
    } catch (Throwable $e) {
        error_log('[Renewal follow-up] ' . $e->getMessage());
        return false;
    }
}

/** After a verified renewal: close the open renewal lead and send the confirmation workflow. */
function oxyfitMembershipAfterRenewal(PDO $db, array $student, string $newExpiry, string $sourceRef): void {
    try {
        $instId = (string)$student['institutionId'];
        $sid = (string)($student['studentId'] ?? '');
        $now = date('c');
        $open = $db->prepare("SELECT id FROM enquiries WHERE institutionId = ? AND memberStudentId = ? AND category = 'renewal' AND status NOT IN ('converted','lost')");
        $open->execute([$instId, $sid]);
        foreach ($open->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $db->prepare("UPDATE enquiries SET status = 'converted', convertedAt = ?, convertedStudentId = ?, updatedAt = ? WHERE id = ?")->execute([$now, $sid, $now, $eid]);
            $db->prepare("UPDATE crm_followups SET status = 'completed', outcome = ?, completedAt = ?, completedBy = 'automation', updatedAt = ? WHERE enquiryId = ? AND status = 'pending'")
                ->execute(['Membership renewed until ' . $newExpiry . ($sourceRef !== '' ? ' (' . $sourceRef . ')' : '') . '.', $now, $now, $eid]);
        }
        triggerWorkflowEvent($db, 'membership_renewed', [
            'institutionId' => $instId, 'branchId' => $student['branchId'] ?? null, 'entityId' => $sid, 'bucket' => $newExpiry,
            'recipientType' => 'member', 'recipientName' => $student['name'] ?? 'Member', 'recipientPhone' => $student['phone'] ?? '', 'recipientEmail' => $student['email'] ?? '',
            'variables' => ['studentName' => $student['name'] ?? '', 'parentName' => $student['name'] ?? '', 'expiryDate' => $newExpiry, 'membershipPlan' => (string)($student['membershipPlan'] ?? ''), 'examDetails' => 'Membership renewed until ' . $newExpiry],
        ]);
    } catch (Throwable $e) {
        error_log('[Renewal confirmation] ' . $e->getMessage());
    }
}
