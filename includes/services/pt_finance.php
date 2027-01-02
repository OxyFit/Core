<?php
/**
 * PT Session confirmation workflow + separate PT finance module
 * (client PT invoices/packages/payments and trainer settlement statements).
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/tax.php';

const OXYFIT_PT_ACTIVE_STATES = [
    'scheduled', 'awaiting_client_confirmation', 'trainer_arrived', 'confirmed', 'in_progress',
    'awaiting_completion_confirmation', 'client_disputed', 'escalated',
];
const OXYFIT_PT_TERMINAL_STATES = ['completed', 'cancelled', 'client_absent', 'trainer_absent', 'rescheduled'];
const OXYFIT_PT_PENDING_CONFIRMATION_STATES = ['awaiting_client_confirmation', 'awaiting_completion_confirmation', 'client_disputed', 'escalated'];

// Stored workflow states mapped onto the session statuses shown to people.
const OXYFIT_PT_DISPLAY_STATUS = [
    'scheduled' => 'scheduled',
    'awaiting_client_confirmation' => 'pending_confirmation',
    'trainer_arrived' => 'trainer_arrived',
    'confirmed' => 'member_confirmed',
    'in_progress' => 'in_progress',
    'awaiting_completion_confirmation' => 'pending_confirmation',
    'completed' => 'completed',
    'cancelled' => 'cancelled',
    'rescheduled' => 'cancelled',
    'client_absent' => 'missed',
    'trainer_absent' => 'missed',
    'client_disputed' => 'disputed',
    'escalated' => 'pending_confirmation',
];

function oxyfitPtDisplayStatus(array $session): string {
    $state = (string)($session['confirmationStatus'] ?? '');
    if ($state === '') {
        $legacy = strtolower((string)($session['status'] ?? 'scheduled'));
        return in_array($legacy, ['no_show', 'missed'], true) ? 'missed' : (OXYFIT_PT_DISPLAY_STATUS[$legacy] ?? 'scheduled');
    }
    return OXYFIT_PT_DISPLAY_STATUS[$state] ?? 'scheduled';
}

function oxyfitPtIsManager(array $user): bool {
    return isRootUser($user) || isTenantAdmin($user) || in_array(normalizeRoleKey($user['role'] ?? ''), ['global_manager', 'branch_manager'], true) || hasPermission($user, 'pt', 'approve');
}

function oxyfitPtTrainerOnLeave(PDO $db, string $institutionId, string $trainerId, string $date): ?array {
    try {
        $st = $db->prepare("SELECT * FROM pt_trainer_leave WHERE institutionId = ? AND trainerId = ? AND status = 'approved' AND startDate <= ? AND endDate >= ? LIMIT 1");
        $st->execute([$institutionId, $trainerId, $date, $date]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function oxyfitPtFinCan(array $user, string $module, string $action = 'view'): bool {
    if (isRootUser($user) || isTenantAdmin($user) || in_array(normalizeRoleKey($user['role'] ?? ''), ['global_manager'], true)) return true;
    if (hasPermission($user, $module, $action)) return true;
    return false;
}

function oxyfitPtWorkflowSettings(PDO $db, string $institutionId): array {
    $defaults = ['confirmationDeadlineHours' => 24, 'reminderIntervalHours' => 6, 'maxReminders' => 2, 'autoEscalateAfterHours' => 48, 'trainerReleaseMode' => 'terminal_or_manager'];
    try {
        $st = $db->prepare("SELECT * FROM pt_workflow_settings WHERE institutionId = ? LIMIT 1");
        $st->execute([$institutionId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $db->prepare("INSERT INTO pt_workflow_settings (id, institutionId, updatedAt) VALUES (?, ?, ?)")->execute([generateUuid('ptws'), $institutionId, gmdate('c')]);
            return $defaults;
        }
        foreach ($defaults as $k => $v) {
            if (isset($row[$k]) && $row[$k] !== null && $row[$k] !== '') {
                $defaults[$k] = is_int($v) ? (int)$row[$k] : (string)$row[$k];
            }
        }
    } catch (Throwable $e) {}
    return $defaults;
}

function oxyfitPtSessionEvent(PDO $db, array $session, string $action, ?string $from, ?string $to, array $actor, string $note = '', array $meta = []): void {
    try {
        $db->prepare("INSERT INTO pt_session_events (id, institutionId, branchId, sessionId, action, fromStatus, toStatus, actorId, actorName, actorRole, note, metaJson, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                generateUuid('ptse'), $session['institutionId'] ?? 'inst_default', $session['branchId'] ?? 'HQ', $session['id'],
                $action, $from, $to, (string)($actor['id'] ?? 'system'), (string)($actor['name'] ?? $actor['username'] ?? 'System'),
                (string)($actor['role'] ?? 'system'), $note, $meta ? json_encode($meta) : null, gmdate('c'),
            ]);
    } catch (Throwable $e) {}
    logAudit('pt', 'session_' . $action, 'pt_session', (string)($session['id'] ?? ''), $note !== '' ? $note : "PT session {$action}", array_merge(['from' => $from, 'to' => $to], $meta), $actor, $session['institutionId'] ?? null, $session['branchId'] ?? null);
}

function oxyfitPtNotifyClient(PDO $db, array $session, string $subject, string $message, string $category = 'pt_session'): void {
    try {
        $st = $db->prepare("SELECT email, phone, name, linkedUserId FROM (SELECT s.email AS email, s.phone AS phone, s.name AS name, u.id AS linkedUserId FROM students s LEFT JOIN users u ON (u.linkedStudentId = s.id OR u.linkedStudentId = s.studentId) AND u.institutionId = s.institutionId WHERE s.institutionId = ? AND (s.id = ? OR s.studentId = ?) LIMIT 1) t");
        $st->execute([$session['institutionId'] ?? 'inst_default', $session['memberId'] ?? '', $session['memberId'] ?? '']);
        $m = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        if (function_exists('oxyfitPlatformNotify')) {
            oxyfitPlatformNotify($db, $session['institutionId'] ?? 'inst_default', $session['branchId'] ?? 'HQ', (string)($m['email'] ?? ''), (string)($m['name'] ?? ''), $subject, '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>', $category, ['sessionId' => $session['id'] ?? null]);
        } else {
            $db->prepare("INSERT INTO notifications (id, institutionId, branchId, eventCode, recipientType, recipientName, recipientPhone, recipientEmail, channel, subject, messageText, createdAt) VALUES (?, ?, ?, ?, 'student', ?, ?, ?, 'both', ?, ?, ?)")
                ->execute([generateUuid('ntf'), $session['institutionId'] ?? 'inst_default', $session['branchId'] ?? 'HQ', $category, (string)($m['name'] ?? ''), (string)($m['phone'] ?? ''), (string)($m['email'] ?? ''), $subject, $message, gmdate('c')]);
        }
    } catch (Throwable $e) {}
}

function oxyfitPtSessionState(PDO $db, string $sessionId, string $institutionId): ?array {
    $st = $db->prepare("SELECT * FROM pt_sessions WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$sessionId, $institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if (empty($row['confirmationStatus'])) {
        $row['confirmationStatus'] = $row['status'] === 'completed' ? 'completed' : ($row['status'] === 'cancelled' ? 'cancelled' : 'scheduled');
    }
    $row['displayStatus'] = oxyfitPtDisplayStatus($row);
    return $row;
}

function oxyfitPtUpdateSessionState(PDO $db, array $session, string $toState, array $extra = [], ?string $legacyStatus = null): void {
    $release = in_array($toState, OXYFIT_PT_TERMINAL_STATES, true) ? 'released' : ($toState === 'escalated' ? 'released_pending_review' : 'held');
    $fields = ['confirmationStatus = ?', 'updatedAt = ?', 'releaseStatus = ?'];
    $params = [$toState, gmdate('c'), $release];
    unset($extra['releaseStatus']);
    if ($legacyStatus !== null) { $fields[] = 'status = ?'; $params[] = $legacyStatus; }
    foreach ($extra as $col => $val) {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $col)) continue;
        $fields[] = "{$col} = ?";
        $params[] = $val;
    }
    $params[] = $session['id'];
    $db->prepare("UPDATE pt_sessions SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
}

/**
 * Schedule a session for an assignment with workflow notification and deadline.
 */
function oxyfitPtScheduleSession(PDO $db, array $assignment, array $body, array $user): array {
    $instId = (string)($assignment['institutionId'] ?? 'inst_default');
    $settings = oxyfitPtWorkflowSettings($db, $instId);
    $date = trim((string)($body['sessionDate'] ?? ($body['date'] ?? '')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new InvalidArgumentException('Session date must be YYYY-MM-DD.');
    $start = trim((string)($body['startTime'] ?? ''));
    $end = trim((string)($body['endTime'] ?? ''));
    if ($start !== '' && !preg_match('/^\d{2}:\d{2}$/', $start)) throw new InvalidArgumentException('Start time must be HH:MM.');
    if ($end !== '' && !preg_match('/^\d{2}:\d{2}$/', $end)) throw new InvalidArgumentException('End time must be HH:MM.');
    if ($start !== '' && $end !== '' && $end <= $start) throw new InvalidArgumentException('End time must be after start time.');
    $session = dbRunInTransactionOn($db, static function (PDO $db) use ($assignment, $body, $user, $instId, $settings, $date, $start, $end) {
    // Write first: locks the assignment and the member's PT invoices (row locks on MySQL/MariaDB, the
    // write lock on SQLite) so concurrent bookings cannot both draw the last session on an invoice.
    $db->prepare("UPDATE pt_assignments SET updatedAt = updatedAt WHERE id = ? AND institutionId = ?")->execute([$assignment['id'], $instId]);
    $db->prepare("UPDATE pt_client_invoices SET updatedAt = updatedAt WHERE institutionId = ? AND memberId = ?")->execute([$instId, (string)$assignment['memberId']]);
    // Prevent duplicate active schedule for same assignment/date/time.
    $dup = $db->prepare("SELECT id FROM pt_sessions WHERE institutionId = ? AND assignmentId = ? AND sessionDate = ? AND COALESCE(startTime,'') = ? AND confirmationStatus NOT IN ('cancelled','rescheduled') LIMIT 1");
    $dup->execute([$instId, $assignment['id'], $date, $start]);
    if ($dup->fetchColumn()) throw new InvalidArgumentException('A session already exists for this assignment at that date and time.');
    if (oxyfitPtTrainerOnLeave($db, $instId, (string)$assignment['trainerId'], $date)) {
        throw new InvalidArgumentException('The trainer is on approved leave on that date. Choose another date or schedule with a substitute trainer.');
    }
    $invoiceId = oxyfitPtPickSessionInvoice($db, $instId, (string)$assignment['memberId'], trim((string)($body['clientInvoiceId'] ?? '')));
    $id = generateUuid('ptsess');
    $now = gmdate('c');
    $deadline = gmdate('c', time() + max(1, (int)$settings['confirmationDeadlineHours']) * 3600);
    $notes = trim((string)($body['notes'] ?? ''));
    $db->prepare("INSERT INTO pt_sessions (id, institutionId, branchId, assignmentId, memberId, trainerId, sessionDate, startTime, endTime, status, notes, createdBy, createdAt, updatedAt, confirmationStatus, clientNotifiedAt, confirmationDeadline, reminderCount, releaseStatus, clientInvoiceId) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'scheduled', ?, ?, ?, ?, 'awaiting_client_confirmation', ?, ?, 0, 'held', ?)")
        ->execute([$id, $instId, $assignment['branchId'] ?? 'HQ', $assignment['id'], $assignment['memberId'], $assignment['trainerId'], $date, $start ?: null, $end ?: null, $notes, (string)($user['id'] ?? ''), $now, $now, $now, $deadline, $invoiceId]);
    $session = oxyfitPtSessionState($db, $id, $instId);
    oxyfitPtSessionEvent($db, $session, 'scheduled', 'scheduled', 'awaiting_client_confirmation', $user, "Session scheduled for {$date} {$start}; client confirmation requested.", ['confirmationDeadline' => $deadline]);
    try {
        $db->prepare("INSERT INTO pt_assignment_history (id, assignmentId, institutionId, branchId, action, note, actorId, actorName, actorRole, createdAt) VALUES (?, ?, ?, ?, 'session_scheduled', ?, ?, ?, ?, ?)")
            ->execute([generateUuid('pth'), $assignment['id'], $instId, $assignment['branchId'] ?? 'HQ', "Session scheduled for {$date} ({$start}) awaiting client confirmation", (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), (string)($user['role'] ?? ''), $now]);
    } catch (Throwable $e) {}
    return $session;
    });
    $deadline = (string)($session['confirmationDeadline'] ?? '');
    oxyfitPtNotifyClient($db, $session, 'Confirm your OxyFit PT session', "Your personal training session is scheduled for {$date} " . ($start ?: '') . ". Please confirm or raise a dispute from your member portal before {$deadline}.");
    return $session;
}

function oxyfitPtSessionTransition(PDO $db, string $sessionId, string $action, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $isMember = normalizeRoleKey($user['role'] ?? '') === 'member';
    if ($isMember) {
        // Members act on their own linked member records only.
        $identifiers = function_exists('oxyfitPtMemberIdentifiers') ? oxyfitPtMemberIdentifiers($db, $user) : [(string)($user['linkedStudentId'] ?? $user['id'] ?? '')];
        $st = $db->prepare("SELECT * FROM pt_sessions WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$sessionId, (string)($user['institutionId'] ?? 'inst_default')]);
        $session = $st->fetch(PDO::FETCH_ASSOC);
        if (!$session) throw new InvalidArgumentException('Session not found.');
        if (!in_array((string)$session['memberId'], array_map('strval', $identifiers), true)) throw new RuntimeException('403 Forbidden. This session does not belong to you.');
        $instId = (string)$session['institutionId'];
    } else {
        $session = oxyfitPtSessionState($db, $sessionId, $instId);
        if (!$session) throw new InvalidArgumentException('Session not found.');
        $isTrainer = (string)($session['trainerId'] ?? '') === (string)($user['id'] ?? '');
        $isManager = oxyfitPtIsManager($user);
        if (!$isTrainer && !$isManager) throw new RuntimeException('403 Forbidden. Only the assigned trainer, client or an authorised manager can act on this session.');
        if (!isRootUser($user) && $isTrainer && !$isManager) assertBranchAccess($user, (string)($session['branchId'] ?? 'HQ'), $instId);
    }
    $current = (string)($session['confirmationStatus'] ?? 'scheduled');
    if ($current === '' || $current === 'scheduled') $current = strtolower((string)($session['status'] ?? 'scheduled'));
    if (empty($session['confirmationStatus'])) $session['confirmationStatus'] = $current;
    $now = gmdate('c');
    $note = trim((string)($body['note'] ?? ($body['reason'] ?? '')));
    $isManager = !$isMember && oxyfitPtIsManager($user);

    if ($action === 'substitute') {
        if (!$isManager) throw new RuntimeException('403 Forbidden. Manager authority required to substitute a trainer.');
        if (!in_array($current, ['scheduled', 'awaiting_client_confirmation', 'confirmed', 'trainer_arrived', 'escalated'], true)) {
            throw new InvalidArgumentException("A trainer cannot be substituted once the session is '{$current}'.");
        }
        if ($note === '') throw new InvalidArgumentException('A reason is required to substitute the trainer.');
        $subId = trim((string)($body['substituteTrainerId'] ?? ''));
        if ($subId === '' || $subId === (string)$session['trainerId']) throw new InvalidArgumentException('Choose a different trainer as the substitute.');
        $t = $db->prepare("SELECT id, name, branchId, role, status FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
        $t->execute([$subId, $instId]);
        $sub = $t->fetch(PDO::FETCH_ASSOC);
        if (!$sub || normalizeRoleKey((string)$sub['role']) === 'member' || in_array(strtolower((string)($sub['status'] ?? 'active')), ['inactive', 'disabled', 'suspended'], true)) {
            throw new InvalidArgumentException('Substitute trainer not found or not active.');
        }
        if (oxyfitPtTrainerOnLeave($db, $instId, $subId, (string)$session['sessionDate'])) throw new InvalidArgumentException('The substitute trainer is on approved leave on that date.');
        $settings = oxyfitPtWorkflowSettings($db, $instId);
        oxyfitPtUpdateSessionState($db, $session, 'awaiting_client_confirmation', [
            'trainerId' => $subId,
            'originalTrainerId' => (string)($session['originalTrainerId'] ?: $session['trainerId']),
            'substitutedBy' => (string)($user['id'] ?? ''), 'substitutedAt' => $now, 'substitutionReason' => $note,
            'clientConfirmedAt' => null, 'trainerArrivedAt' => null, 'reminderCount' => 0, 'clientNotifiedAt' => $now,
            'confirmationDeadline' => gmdate('c', time() + max(1, (int)$settings['confirmationDeadlineHours']) * 3600),
        ], 'scheduled');
        $updated = oxyfitPtSessionState($db, $sessionId, $instId);
        oxyfitPtSessionEvent($db, $updated, 'trainer_substituted', $current, 'awaiting_client_confirmation', $user, $note, ['fromTrainerId' => $session['trainerId'], 'toTrainerId' => $subId]);
        oxyfitPtNotifyClient($db, $updated, 'Your PT session has a substitute trainer', "Your session on {$session['sessionDate']} will be taken by {$sub['name']}. Please confirm the session from your member portal.");
        return $updated;
    }

    // Manager can explicitly approve manual completion/no-show from any non-terminal state.
    $manualActions = ['manager_complete', 'manager_verify', 'verify_no_show', 'manual_complete'];
    if (in_array($action, $manualActions, true)) {
        if (!$isManager) throw new RuntimeException('403 Forbidden. Manager authority required for manual completion/verification.');
        if (in_array($current, OXYFIT_PT_TERMINAL_STATES, true)) throw new InvalidArgumentException('Session is already in a terminal state.');
        if ($note === '') throw new InvalidArgumentException('A verification note is required.');
        $outcome = strtolower(trim((string)($body['outcome'] ?? 'completed')));
        if (!in_array($outcome, ['completed', 'client_absent', 'trainer_absent', 'cancelled'], true)) $outcome = 'completed';
        oxyfitPtUpdateSessionState($db, $session, $outcome, ['completedAt' => $now, 'completedBy' => (string)($user['id'] ?? ''), 'managerVerifiedBy' => (string)($user['id'] ?? ''), 'managerVerifiedAt' => $now, 'trainerOutcome' => $outcome, 'outcomeNotes' => $note], $outcome === 'completed' ? 'completed' : ($outcome === 'client_absent' || $outcome === 'trainer_absent' ? 'no_show' : 'cancelled'));
        $updated = oxyfitPtSessionState($db, $sessionId, $instId);
        oxyfitPtSessionEvent($db, $updated, 'manager_verified_' . $outcome, $current, $outcome, $user, $note, ['manualOverride' => true]);
        return $updated;
    }

    $validActions = [
        'client_confirm' => ['awaiting_client_confirmation', 'scheduled', 'trainer_arrived'],
        'client_dispute' => ['awaiting_client_confirmation', 'confirmed', 'trainer_arrived', 'awaiting_completion_confirmation', 'in_progress', 'scheduled'],
        'client_confirm_completion' => ['awaiting_completion_confirmation'],
        'trainer_arrive' => ['awaiting_client_confirmation', 'scheduled', 'confirmed'],
        'trainer_start' => ['confirmed', 'trainer_arrived'],
        'trainer_record_outcome' => ['in_progress', 'confirmed'],
        'cancel' => OXYFIT_PT_ACTIVE_STATES,
        'reschedule' => OXYFIT_PT_ACTIVE_STATES,
        'escalate' => ['awaiting_client_confirmation', 'awaiting_completion_confirmation', 'client_disputed', 'scheduled'],
    ];
    if (!isset($validActions[$action])) throw new InvalidArgumentException('Unsupported session action.');
    if ($action === 'client_confirm_completion') {
        // Both client and manager may confirm completion
    } elseif (in_array($action, ['client_confirm', 'client_dispute', 'client_confirm_completion'], true)) {
        if (!$isMember && !$isManager) throw new RuntimeException('403 Forbidden. Client confirmation must come from the client or an authorised manager.');
    } elseif (!in_array($action, ['cancel', 'escalate', 'reschedule'], true)) {
        $isAssignedTrainer = (string)($session['trainerId'] ?? '') !== '' && (string)($session['trainerId'] ?? '') === (string)($user['id'] ?? '');
        if (!$isAssignedTrainer && !$isManager) throw new RuntimeException('403 Forbidden. Only the assigned trainer can record this action.');
    }
    if (!in_array($current, $validActions[$action], true)) {
        throw new InvalidArgumentException("Action '{$action}' is not allowed from state '{$current}'.");
    }
    if (in_array($action, ['cancel', 'client_dispute', 'trainer_record_outcome', 'escalate', 'reschedule'], true) && $note === '') {
        throw new InvalidArgumentException('A reason/note is required for this action.');
    }

    $targetState = $current;
    $extra = [];
    $legacy = null;
    $notify = null;
    switch ($action) {
        case 'client_confirm':
            $targetState = 'confirmed'; $legacy = 'scheduled';
            $extra['clientConfirmedAt'] = $now;
            $notify = ['PT session confirmed', 'You confirmed your PT session. Your trainer has been notified.'];
            break;
        case 'client_dispute':
            $targetState = 'client_disputed'; $legacy = (string)$session['status'];
            $extra['clientDisputedAt'] = $now; $extra['disputeReason'] = $note;
            $db->prepare("INSERT INTO pt_session_disputes (id, institutionId, sessionId, raisedBy, raisedByName, reason, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, 'open', ?, ?)")
                ->execute([generateUuid('ptd'), $instId, $sessionId, (string)($user['id'] ?? ''), (string)($user['name'] ?? ''), $note, $now, $now]);
            $notify = ['PT session dispute raised', 'Your dispute has been recorded and will be reviewed by a manager.'];
            break;
        case 'client_confirm_completion':
            $targetState = 'completed'; $legacy = 'completed';
            $extra['completionConfirmedAt'] = $now; $extra['completedAt'] = $session['completedAt'] ?? $now;
            break;
        case 'trainer_arrive':
            $targetState = 'trainer_arrived'; $legacy = 'scheduled';
            $extra['trainerArrivedAt'] = $now;
            $notify = ['Your trainer has arrived', 'Your trainer has checked in for your PT session. Please confirm the session from your member portal.'];
            break;
        case 'trainer_start':
            if ($current === 'trainer_arrived' && empty($session['clientConfirmedAt'])) {
                throw new InvalidArgumentException('The member must confirm the session before it can start.');
            }
            $targetState = 'in_progress'; $legacy = 'scheduled';
            break;
        case 'trainer_record_outcome':
            $outcome = strtolower(trim((string)($body['outcome'] ?? 'completed')));
            $extra['trainerOutcome'] = $outcome;
            $extra['outcomeNotes'] = $note;
            if ($outcome === 'client_absent') { $targetState = 'client_absent'; $legacy = 'no_show'; $extra['completedAt'] = $now; $extra['completedBy'] = (string)($user['id'] ?? ''); }
            elseif ($outcome === 'trainer_absent') { $targetState = 'trainer_absent'; $legacy = 'no_show'; $extra['completedAt'] = $now; }
            elseif ($outcome === 'client_disputed') { $targetState = 'client_disputed'; }
            else { $targetState = 'awaiting_completion_confirmation'; $legacy = 'completed'; }
            $notify = ['Please confirm your PT session completion', 'Your trainer recorded the session outcome. Please confirm completion or raise a dispute.'];
            break;
        case 'cancel':
            $targetState = 'cancelled'; $legacy = 'cancelled';
            $extra['cancelledBy'] = (string)($user['id'] ?? ''); $extra['cancelReason'] = $note;
            $notify = ['PT session cancelled', "Your PT session was cancelled: {$note}"];
            break;
        case 'reschedule':
            $targetState = 'rescheduled'; $legacy = 'cancelled';
            $extra['cancelReason'] = $note;
            $newDate = trim((string)($body['sessionDate'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate)) throw new InvalidArgumentException('New sessionDate (YYYY-MM-DD) is required to reschedule.');
            $newStart = trim((string)($body['startTime'] ?? ''));
            $newEnd = trim((string)($body['endTime'] ?? ''));
            $newId = generateUuid('ptsess');
            $settings = oxyfitPtWorkflowSettings($db, $instId);
            $deadline = gmdate('c', time() + max(1, (int)$settings['confirmationDeadlineHours']) * 3600);
            $db->prepare("INSERT INTO pt_sessions (id, institutionId, branchId, assignmentId, memberId, trainerId, sessionDate, startTime, endTime, status, notes, createdBy, createdAt, updatedAt, confirmationStatus, clientNotifiedAt, confirmationDeadline, reminderCount, releaseStatus, rescheduleOf) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'scheduled', ?, ?, ?, ?, 'awaiting_client_confirmation', ?, ?, 0, 'held', ?)")
                ->execute([$newId, $instId, $session['branchId'] ?? 'HQ', $session['assignmentId'], $session['memberId'], $session['trainerId'], $newDate, $newStart ?: null, $newEnd ?: null, $note, (string)($user['id'] ?? ''), $now, $now, $now, $deadline, $sessionId]);
            $extra['rescheduledTo'] = $newId;
            $notify = ['PT session rescheduled', "Your PT session was rescheduled to {$newDate} {$newStart}. Please confirm."];
            break;
        case 'escalate':
            $targetState = 'escalated'; $legacy = (string)$session['status'];
            $extra['escalatedAt'] = $now; $extra['escalationReason'] = $note;
            break;
    }
    if ($targetState === 'completed') $extra['completedAt'] = $extra['completedAt'] ?? $now;
    oxyfitPtUpdateSessionState($db, $session, $targetState, $extra, $legacy);
    $updated = oxyfitPtSessionState($db, $sessionId, $instId);
    oxyfitPtSessionEvent($db, $updated, $action, $current, $targetState, $user, $note, ['outcome' => $body['outcome'] ?? null]);
    if ($notify) oxyfitPtNotifyClient($db, $updated, $notify[0], $notify[1]);
    return $updated;
}

/**
 * Record trainer outcome via standard route action.
 */
function oxyfitPtProcessDeadlines(PDO $db, string $institutionId, ?string $sessionId = null): array {
    $settings = oxyfitPtWorkflowSettings($db, $institutionId);
    $nowTs = time();
    $where = ["institutionId = ?", "confirmationStatus IN ('awaiting_client_confirmation','awaiting_completion_confirmation')"];
    $params = [$institutionId];
    if ($sessionId) { $where[] = 'id = ?'; $params[] = $sessionId; }
    $st = $db->prepare("SELECT * FROM pt_sessions WHERE " . implode(' AND ', $where) . " LIMIT 300");
    $st->execute($params);
    $out = ['reminders' => 0, 'escalated' => 0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
        if (($s['confirmationStatus'] ?? '') === 'awaiting_client_confirmation') {
            $deadline = !empty($s['confirmationDeadline']) ? strtotime((string)$s['confirmationDeadline']) : null;
            $notifiedAt = !empty($s['clientNotifiedAt']) ? strtotime((string)$s['clientNotifiedAt']) : null;
            $reminders = (int)($s['reminderCount'] ?? 0);
            $autoEscalateAt = $notifiedAt ? $notifiedAt + max(1, (int)$settings['autoEscalateAfterHours']) * 3600 : null;
            if ($deadline && $nowTs > $deadline + max(1, (int)$settings['autoEscalateAfterHours']) * 3600 || ($autoEscalateAt && $nowTs > $autoEscalateAt && $reminders >= (int)$settings['maxReminders'])) {
                $db->prepare("UPDATE pt_sessions SET confirmationStatus = 'escalated', escalatedAt = ?, escalationReason = ?, releaseStatus = 'released_pending_review', updatedAt = ? WHERE id = ?")
                    ->execute([gmdate('c'), 'Client did not confirm within deadline/reminder limit', gmdate('c'), $s['id']]);
                $upd = oxyfitPtSessionState($db, $s['id'], $institutionId);
                oxyfitPtSessionEvent($db, $upd, 'auto_escalated', 'awaiting_client_confirmation', 'escalated', ['id' => 'system', 'name' => 'System', 'role' => 'system'], 'Automated escalation after client non-response; trainer released, session awaits management review', ['trainerReleased' => true]);
                $out['escalated']++;
            } elseif ($deadline && $nowTs > $deadline && $reminders < (int)$settings['maxReminders']) {
                $lastReminder = $notifiedAt ? $notifiedAt + ($reminders + 1) * max(1, (int)$settings['reminderIntervalHours']) * 3600 : 0;
                if ($nowTs >= $lastReminder) {
                    $db->prepare("UPDATE pt_sessions SET reminderCount = reminderCount + 1, updatedAt = ? WHERE id = ?")->execute([gmdate('c'), $s['id']]);
                    oxyfitPtNotifyClient($db, $s, 'Reminder: confirm your PT session', 'Please confirm or dispute your upcoming PT session. Unconfirmed sessions are escalated to a manager.');
                    $out['reminders']++;
                }
            }
        } elseif (($s['confirmationStatus'] ?? '') === 'awaiting_completion_confirmation') {
            $notifiedAt = !empty($s['completedAt']) ? strtotime((string)$s['completedAt']) : (!empty($s['updatedAt']) ? strtotime((string)$s['updatedAt']) : null);
            $reminders = (int)($s['reminderCount'] ?? 0);
            $autoEscalateAt = $notifiedAt ? $notifiedAt + max(1, (int)$settings['autoEscalateAfterHours']) * 3600 : null;
            if ($autoEscalateAt && $nowTs > $autoEscalateAt) {
                $db->prepare("UPDATE pt_sessions SET confirmationStatus = 'escalated', escalatedAt = ?, escalationReason = ?, releaseStatus = 'released_pending_review', updatedAt = ? WHERE id = ?")
                    ->execute([gmdate('c'), 'Client did not confirm completion within deadline', gmdate('c'), $s['id']]);
                $upd = oxyfitPtSessionState($db, $s['id'], $institutionId);
                oxyfitPtSessionEvent($db, $upd, 'auto_escalated', 'awaiting_completion_confirmation', 'escalated', ['id' => 'system', 'name' => 'System', 'role' => 'system'], 'Automated escalation after completion confirmation timeout; trainer released, session awaits management review', ['trainerReleased' => true]);
                $out['escalated']++;
            } elseif ($notifiedAt && $nowTs > $notifiedAt + max(1, (int)$settings['confirmationDeadlineHours']) * 3600 && $reminders < (int)$settings['maxReminders']) {
                $lastReminder = $notifiedAt + ($reminders + 1) * max(1, (int)$settings['reminderIntervalHours']) * 3600;
                if ($nowTs >= $lastReminder) {
                    $db->prepare("UPDATE pt_sessions SET reminderCount = reminderCount + 1, updatedAt = ? WHERE id = ?")->execute([gmdate('c'), $s['id']]);
                    oxyfitPtNotifyClient($db, $s, 'Reminder: confirm your PT session completion', 'Please confirm completion or raise a dispute for your recent PT session.');
                    $out['reminders']++;
                }
            }
        }
    }
    return $out;
}

/**
 * Trainer gating: trainers with required confirmations still pending cannot receive a new active
 * client assignment; terminal/manager-approved sessions release trainer availability.
 */
function oxyfitPtTrainerPendingGate(PDO $db, string $trainerId, string $institutionId): array {
    $settings = oxyfitPtWorkflowSettings($db, $institutionId);
    $mode = (string)($settings['trainerReleaseMode'] ?? 'terminal_or_manager');
    $states = $mode === 'manager_only'
        ? "('scheduled','awaiting_client_confirmation','trainer_arrived','confirmed','in_progress','awaiting_completion_confirmation','client_disputed','escalated')"
        : "('awaiting_client_confirmation','awaiting_completion_confirmation','client_disputed','escalated')";
    // Sessions escalated after the member stopped responding sit with management, so they no longer hold the trainer.
    $st = $db->prepare("SELECT COUNT(*) FROM pt_sessions WHERE institutionId = ? AND trainerId = ? AND confirmationStatus IN {$states} AND COALESCE(managerVerifiedBy, '') = '' AND COALESCE(releaseStatus, '') <> 'released_pending_review'");
    $st->execute([$institutionId, $trainerId]);
    $pending = (int)$st->fetchColumn();
    return ['blocked' => $pending > 0, 'pendingCount' => $pending, 'releaseMode' => $mode, 'message' => $pending > 0 ? "Trainer has {$pending} session confirmation(s) pending. Complete or resolve them (or obtain manager approval) before assigning a new active client." : ''];
}

// ============================================================================
// PT Finance: client invoices / packages / payments
// ============================================================================

function oxyfitPtNextInvoiceNo(PDO $db, string $institutionId, string $prefix = 'PTINV'): string {
    $now = gmdate('c'); $year = date('Y');
    $seriesKey = $prefix . '-' . $year;
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sel = $db->prepare("SELECT id, nextNumber FROM ent_invoice_sequences WHERE institutionId = ? AND legalEntityId = 'default' AND seriesKey = ? LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $sel->execute([$institutionId, $seriesKey]);
        $seq = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$seq) {
            $id = generateUuid('seq');
            try {
                $db->prepare("INSERT INTO ent_invoice_sequences (id, institutionId, legalEntityId, seriesKey, prefix, nextNumber, fiscalYear, resetPolicy, updatedAt) VALUES (?, ?, 'default', ?, ?, 1, ?, 'yearly', ?)")
                    ->execute([$id, $institutionId, $seriesKey, $prefix, $year, $now]);
            } catch (Throwable $e) {}
            $sel->execute([$institutionId, $seriesKey]);
            $seq = $sel->fetch(PDO::FETCH_ASSOC);
        }
        $num = max(1, (int)($seq['nextNumber'] ?? 1));
        $db->prepare("UPDATE ent_invoice_sequences SET nextNumber = ?, updatedAt = ? WHERE id = ?")->execute([$num + 1, $now, $seq['id']]);
        if ($started && $db->inTransaction()) $db->commit();
        return sprintf('%s-%s-%05d', $prefix, $year, $num);
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function oxyfitPtClientInvoiceDto(array $row): array {
    $row['items'] = $row['items'] ?? [];
    return $row;
}

function oxyfitPtCreateClientInvoice(PDO $db, array $body, array $user): array {
    if (!isRootUser($user) && !isTenantAdmin($user) && !oxyfitPtFinCan($user, 'pt_finance', 'create')) throw new RuntimeException('403 Forbidden. Missing permission to create PT client invoices.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($user['branchId'] ?? 'HQ')), $instId);
    $clientName = trim((string)($body['clientName'] ?? ''));
    $memberId = trim((string)($body['memberId'] ?? ''));
    if ($clientName === '' && $memberId !== '') {
        $m = $db->prepare("SELECT name FROM students WHERE institutionId = ? AND (id = ? OR studentId = ?) LIMIT 1");
        $m->execute([$instId, $memberId, $memberId]);
        $clientName = (string)($m->fetchColumn() ?: '');
        if ($clientName === '') throw new InvalidArgumentException('Member not found.');
    }
    if ($clientName === '') throw new InvalidArgumentException('Client name or member is required.');
    $items = is_array($body['items'] ?? null) ? $body['items'] : [];
    if (empty($items)) {
        $desc = trim((string)($body['description'] ?? 'Personal Training'));
        $items = [['description' => $desc, 'quantity' => 1, 'unitRate' => (float)($body['amount'] ?? ($body['unitRate'] ?? 0)), 'discount' => (float)($body['discount'] ?? 0), 'taxRate' => (float)($body['taxRate'] ?? 0), 'sessionCount' => (int)($body['sessionCount'] ?? 0)]];
    }
    $couponClaim = null;
    if (trim((string)($body['couponCode'] ?? '')) !== '') {
        require_once __DIR__ . '/coupons.php';
        $bases = [];
        foreach ($items as $k => $it) {
            $bases[$k] = max(0.0, round(max(0.0001, (float)($it['quantity'] ?? 1)) * max(0.0, (float)($it['unitRate'] ?? ($it['rate'] ?? 0))) - max(0.0, (float)($it['discount'] ?? 0)), 2));
        }
        $couponClaim = oxyfitCouponClaim($db, $user, (string)$body['couponCode'], [
            'amount' => array_sum($bases), 'branchId' => $branchId, 'appliesTo' => 'pt',
            'customerId' => $memberId, 'customerName' => $clientName,
        ]);
        foreach (oxyfitCouponDistribute($bases, $couponClaim['discountAmount']) as $k => $extra) {
            $items[$k]['discount'] = round(max(0.0, (float)($items[$k]['discount'] ?? 0)) + $extra, 2);
        }
        $body['notes'] = trim((string)($body['notes'] ?? '') . ' Coupon ' . $couponClaim['code'] . ' applied: discount ' . number_format($couponClaim['discountAmount'], 2) . '.');
    }
    try {
        $inv = oxyfitPtCreateClientInvoiceInner($db, $body, $user, $items, $instId, $branchId, $clientName, $memberId);
    } catch (Throwable $e) {
        if ($couponClaim) oxyfitCouponReleaseClaim($db, $user, $couponClaim);
        throw $e;
    }
    if ($couponClaim) oxyfitCouponFinalizeClaim($db, $couponClaim, 'pt_invoice', (string)$inv['id']);
    return $inv;
}

function oxyfitPtCreateClientInvoiceInner(PDO $db, array $body, array $user, array $items, string $instId, string $branchId, string $clientName, string $memberId): array {
    $subtotal = 0.0; $discountTotal = 0.0; $taxTotal = 0.0;
    $cleanItems = [];
    foreach ($items as $it) {
        $qty = max(0.0001, (float)($it['quantity'] ?? 1));
        $rate = max(0.0, (float)($it['unitRate'] ?? ($it['rate'] ?? 0)));
        $disc = max(0.0, (float)($it['discount'] ?? 0));
        $taxRate = max(0.0, min(100.0, (float)($it['taxRate'] ?? 0)));
        $base = round($qty * $rate - $disc, 2);
        if ($base < 0) $base = 0.0;
        $tax = round($base * $taxRate / 100, 2);
        $line = round($base + $tax, 2);
        $subtotal += $qty * $rate;
        $discountTotal += $disc;
        $taxTotal += $tax;
        $cleanItems[] = [
            'description' => trim((string)($it['description'] ?? 'Personal Training')) ?: 'Personal Training',
            'quantity' => $qty, 'unitRate' => $rate, 'discount' => $disc, 'taxRate' => $taxRate,
            'lineTotal' => $line, 'sessionCount' => max(0, (int)($it['sessionCount'] ?? 0)), 'packageId' => $it['packageId'] ?? null,
        ];
    }
    $subtotal = round($subtotal, 2); $discountTotal = round($discountTotal, 2); $taxTotal = round($taxTotal, 2);
    $total = round($subtotal - $discountTotal + $taxTotal, 2);
    if ($total < 0) throw new InvalidArgumentException('Invoice total cannot be negative.');
    $supplier = oxyfitSupplierIdentity($db, $instId, (string)$branchId);
    if ($taxTotal > 0 && oxyfitLoadTaxSettings($db, $instId)['label'] === 'GST' && $supplier['gstin'] === '') {
        throw new InvalidArgumentException('Add a GSTIN for this branch or organisation before charging GST.');
    }
    $gst = oxyfitGstSplit($taxTotal, $supplier['stateCode']);
    $now = gmdate('c');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $invoiceNo = oxyfitPtNextInvoiceNo($db, $instId, 'PTINV');
        $id = generateUuid('ptinv');
        $issueDate = trim((string)($body['issueDate'] ?? '')) ?: date('Y-m-d');
        $dueDate = trim((string)($body['dueDate'] ?? '')) ?: date('Y-m-d', strtotime('+7 days'));
        $db->prepare("INSERT INTO pt_client_invoices (id, institutionId, branchId, invoiceNo, memberId, clientName, clientEmail, clientPhone, trainerId, packageId, invoiceType, issueDate, dueDate, subtotal, discount, taxRate, taxAmount, total, paidAmount, balance, currency, status, notes, createdBy, createdAt, updatedAt, supplierName, supplierGstin, supplierStateCode, placeOfSupply, taxType, cgstAmount, sgstAmount, igstAmount, supplierAddress) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 'issued', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $instId, $branchId, $invoiceNo, $memberId ?: null, $clientName, trim((string)($body['clientEmail'] ?? '')) ?: null, trim((string)($body['clientPhone'] ?? '')) ?: null, trim((string)($body['trainerId'] ?? '')) ?: null, $body['packageId'] ?? null, (string)($body['invoiceType'] ?? 'package'), $issueDate, $dueDate, $subtotal, $discountTotal, 0, $taxTotal, $total, $total, strtoupper((string)($body['currency'] ?? 'INR')), trim((string)($body['notes'] ?? '')), (string)($user['id'] ?? ''), $now, $now,
                $supplier['legalName'], $supplier['gstin'] ?: null, $supplier['stateCode'] ?: null, $gst['placeOfSupply'] ?: null, $gst['taxType'], $gst['cgstAmount'], $gst['sgstAmount'], $gst['igstAmount'], oxyfitSupplierAddressSnapshot($supplier)]);
        foreach ($cleanItems as $ci) {
            $db->prepare("INSERT INTO pt_invoice_items (id, institutionId, invoiceId, description, quantity, unitRate, discount, taxRate, lineTotal, sessionCount, packageId, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([generateUuid('pti'), $instId, $id, $ci['description'], $ci['quantity'], $ci['unitRate'], $ci['discount'], $ci['taxRate'], $ci['lineTotal'], $ci['sessionCount'], $ci['packageId'], $now]);
        }
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('pt_finance', 'client_invoice_created', 'pt_client_invoice', $id, "PT client invoice {$invoiceNo} created for {$clientName} (total {$total}).", ['invoiceNo' => $invoiceNo, 'total' => $total], $user, $instId, $branchId);
    return oxyfitPtGetClientInvoice($db, $id, $instId);
}

function oxyfitPtGetClientInvoice(PDO $db, string $id, string $institutionId): ?array {
    $st = $db->prepare("SELECT * FROM pt_client_invoices WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $it = $db->prepare("SELECT * FROM pt_invoice_items WHERE invoiceId = ? AND institutionId = ? ORDER BY createdAt ASC");
    $it->execute([$id, $institutionId]);
    $row['items'] = $it->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $pays = $db->prepare("SELECT * FROM pt_payments WHERE invoiceId = ? AND institutionId = ? ORDER BY paidAt DESC");
    $pays->execute([$id, $institutionId]);
    $row['payments'] = $pays->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $row['sessionBalance'] = oxyfitPtInvoiceSessionBalance($db, $row);
    return $row;
}

/**
 * Sessions bought on a PT invoice versus sessions used. A client no-show uses the session; sessions
 * still in progress through the workflow are reserved, not yet used.
 */
function oxyfitPtInvoiceSessionBalance(PDO $db, array $invoice): array {
    $purchased = 0;
    if (isset($invoice['items'])) {
        foreach ($invoice['items'] as $it) $purchased += max(0, (int)($it['sessionCount'] ?? 0));
    } else {
        $st = $db->prepare("SELECT COALESCE(SUM(sessionCount), 0) FROM pt_invoice_items WHERE invoiceId = ? AND institutionId = ?");
        $st->execute([$invoice['id'], $invoice['institutionId']]);
        $purchased = (int)$st->fetchColumn();
    }
    $st = $db->prepare("SELECT SUM(CASE WHEN confirmationStatus IN ('completed','client_absent') THEN 1 ELSE 0 END) AS used, SUM(CASE WHEN confirmationStatus IN ('" . implode("','", OXYFIT_PT_ACTIVE_STATES) . "') THEN 1 ELSE 0 END) AS reserved FROM pt_sessions WHERE institutionId = ? AND clientInvoiceId = ?");
    $st->execute([$invoice['institutionId'], $invoice['id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $used = (int)($r['used'] ?? 0);
    $reserved = (int)($r['reserved'] ?? 0);
    return [
        'purchased' => $purchased,
        'consumed' => $used,
        'scheduled' => $reserved,
        'remaining' => max(0, $purchased - $used),
        'available' => max(0, $purchased - $used - $reserved),
    ];
}

/**
 * Choose the PT invoice a new session draws from. An explicit invoice must belong to the member and
 * have sessions left; otherwise the oldest open invoice with sessions left is used, if any.
 */
function oxyfitPtPickSessionInvoice(PDO $db, string $institutionId, string $memberId, string $explicitId = ''): ?string {
    if ($explicitId !== '') {
        $st = $db->prepare("SELECT id, institutionId FROM pt_client_invoices WHERE id = ? AND institutionId = ? AND memberId = ? AND status <> 'cancelled' LIMIT 1");
        $st->execute([$explicitId, $institutionId, $memberId]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) throw new InvalidArgumentException('That PT invoice was not found for this member.');
        if (oxyfitPtInvoiceSessionBalance($db, $inv)['available'] < 1) throw new InvalidArgumentException('No sessions are left on that PT invoice.');
        return (string)$inv['id'];
    }
    if ($memberId === '') return null;
    $st = $db->prepare("SELECT id, institutionId FROM pt_client_invoices WHERE institutionId = ? AND memberId = ? AND status IN ('issued','partial','paid') ORDER BY COALESCE(issueDate, createdAt) ASC, createdAt ASC, invoiceNo ASC LIMIT 50");
    $st->execute([$institutionId, $memberId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $inv) {
        if (oxyfitPtInvoiceSessionBalance($db, $inv)['available'] > 0) return (string)$inv['id'];
    }
    return null;
}

function oxyfitPtCancelClientInvoice(PDO $db, string $invoiceId, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $inv = oxyfitPtGetClientInvoice($db, $invoiceId, $instId);
    if (!$inv) throw new InvalidArgumentException('PT invoice not found.');
    if (($inv['status'] ?? '') === 'cancelled') throw new InvalidArgumentException('This PT invoice is already cancelled.');
    $reason = trim((string)($body['reason'] ?? ''));
    if (mb_strlen($reason) < 3) throw new InvalidArgumentException('A cancellation reason is required.');
    if ((float)($inv['paidAmount'] ?? 0) > 0.009) throw new InvalidArgumentException('Payments are recorded on this invoice. Refund them before cancelling.');
    if ($inv['sessionBalance']['consumed'] > 0) throw new InvalidArgumentException('Sessions on this invoice have already been used, so it cannot be cancelled. Issue an adjustment instead.');
    $now = gmdate('c');
    $db->prepare("UPDATE pt_client_invoices SET status = 'cancelled', balance = 0, cancelledAt = ?, cancelledBy = ?, cancelReason = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
        ->execute([$now, (string)($user['id'] ?? ''), $reason, $now, $invoiceId, $instId]);
    $unlinked = $db->prepare("UPDATE pt_sessions SET clientInvoiceId = NULL, updatedAt = ? WHERE institutionId = ? AND clientInvoiceId = ?");
    $unlinked->execute([$now, $instId, $invoiceId]);
    logAudit('pt_finance', 'invoice_cancelled', 'pt_client_invoice', $invoiceId, "PT invoice {$inv['invoiceNo']} cancelled: {$reason}", ['previousStatus' => $inv['status'], 'total' => (float)$inv['total'], 'unlinkedSessions' => $unlinked->rowCount()], $user, $instId, (string)($inv['branchId'] ?? null));
    return oxyfitPtGetClientInvoice($db, $invoiceId, $instId);
}

// ---------------- Trainer leave ----------------

function oxyfitPtLeaveList(PDO $db, array $user, array $filters = []): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $where = ['l.institutionId = ?']; $params = [$instId];
    if (!oxyfitPtIsManager($user)) { $where[] = 'l.trainerId = ?'; $params[] = (string)($user['id'] ?? ''); }
    elseif (!isRootUser($user) && !isTenantAdmin($user)) {
        $scoped = getScopedBranchIds($user, $db);
        if (is_array($scoped)) {
            $clean = array_values(array_filter(array_map('strval', $scoped), static fn($b) => $b !== '' && $b !== 'all'));
            if (empty($clean)) $where[] = '1=0';
            else { $where[] = 'l.branchId IN (' . implode(',', array_fill(0, count($clean), '?')) . ')'; foreach ($clean as $b) $params[] = $b; }
        }
    }
    if (!empty($filters['trainerId'])) { $where[] = 'l.trainerId = ?'; $params[] = (string)$filters['trainerId']; }
    if (!empty($filters['status'])) { $where[] = 'l.status = ?'; $params[] = (string)$filters['status']; }
    $st = $db->prepare("SELECT l.*, COALESCE(u.name, l.trainerId) AS trainerName FROM pt_trainer_leave l LEFT JOIN users u ON u.id = l.trainerId WHERE " . implode(' AND ', $where) . " ORDER BY l.startDate DESC LIMIT 300");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function oxyfitPtLeaveRequest(PDO $db, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $trainerId = trim((string)($body['trainerId'] ?? ($user['id'] ?? '')));
    $isManager = oxyfitPtIsManager($user);
    if ($trainerId !== (string)($user['id'] ?? '') && !$isManager) throw new RuntimeException('403 Forbidden. You can only request leave for yourself.');
    $t = $db->prepare("SELECT id, name, branchId, role FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
    $t->execute([$trainerId, $instId]);
    $trainer = $t->fetch(PDO::FETCH_ASSOC);
    if (!$trainer || normalizeRoleKey((string)$trainer['role']) === 'member') throw new InvalidArgumentException('Trainer not found.');
    if ($isManager && !isRootUser($user) && !isTenantAdmin($user)) assertBranchAccess($user, (string)($trainer['branchId'] ?? 'HQ'), $instId);
    $from = trim((string)($body['startDate'] ?? ''));
    $to = trim((string)($body['endDate'] ?? $from));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) throw new InvalidArgumentException('Leave dates must be YYYY-MM-DD.');
    if ($to < $from) throw new InvalidArgumentException('Leave end date must be on or after the start date.');
    $reason = trim((string)($body['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('A leave reason is required.');
    $ov = $db->prepare("SELECT COUNT(*) FROM pt_trainer_leave WHERE institutionId = ? AND trainerId = ? AND status IN ('pending','approved') AND startDate <= ? AND endDate >= ?");
    $ov->execute([$instId, $trainerId, $to, $from]);
    if ((int)$ov->fetchColumn() > 0) throw new InvalidArgumentException('This leave overlaps an existing leave request.');
    $id = generateUuid('ptlv');
    $now = gmdate('c');
    $db->prepare("INSERT INTO pt_trainer_leave (id, institutionId, branchId, trainerId, startDate, endDate, reason, status, requestedBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)")
        ->execute([$id, $instId, (string)($trainer['branchId'] ?? 'HQ'), $trainerId, $from, $to, $reason, (string)($user['id'] ?? ''), $now, $now]);
    logAudit('pt', 'trainer_leave_requested', 'pt_trainer_leave', $id, "Leave requested for {$trainer['name']} ({$from} to {$to}).", ['reason' => $reason], $user, $instId, (string)($trainer['branchId'] ?? null));
    return oxyfitPtLeaveGet($db, $instId, $id);
}

function oxyfitPtLeaveGet(PDO $db, string $instId, string $id): array {
    $st = $db->prepare("SELECT * FROM pt_trainer_leave WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $instId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new InvalidArgumentException('Leave request not found.');
    $s = $db->prepare("SELECT id, sessionDate, startTime, memberId, confirmationStatus FROM pt_sessions WHERE institutionId = ? AND trainerId = ? AND sessionDate BETWEEN ? AND ? AND confirmationStatus IN ('" . implode("','", OXYFIT_PT_ACTIVE_STATES) . "') ORDER BY sessionDate, startTime");
    $s->execute([$instId, $row['trainerId'], $row['startDate'], $row['endDate']]);
    $row['affectedSessions'] = $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
    return $row;
}

function oxyfitPtLeaveDecide(PDO $db, string $id, string $decision, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $leave = oxyfitPtLeaveGet($db, $instId, $id);
    $isManager = oxyfitPtIsManager($user);
    $isOwn = (string)$leave['trainerId'] === (string)($user['id'] ?? '');
    if ($decision === 'cancel') {
        if (!$isOwn && !$isManager) throw new RuntimeException('403 Forbidden.');
        if (!in_array($leave['status'], ['pending', 'approved'], true)) throw new InvalidArgumentException('Only pending or approved leave can be cancelled.');
    } else {
        if (!$isManager) throw new RuntimeException('403 Forbidden. Manager authority required to decide leave.');
        if ($isOwn && !isRootUser($user) && !isTenantAdmin($user)) throw new RuntimeException('403 Forbidden. You cannot approve your own leave.');
        if ($leave['status'] !== 'pending') throw new InvalidArgumentException('This leave request has already been decided.');
        if (!in_array($decision, ['approve', 'reject'], true)) throw new InvalidArgumentException('Unsupported decision.');
    }
    if (!isRootUser($user) && !isTenantAdmin($user)) assertBranchAccess($user, (string)($leave['branchId'] ?? 'HQ'), $instId);
    $note = trim((string)($body['note'] ?? ''));
    if ($decision === 'reject' && $note === '') throw new InvalidArgumentException('A reason is required to reject leave.');
    $status = ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'][$decision];
    $now = gmdate('c');
    $db->prepare("UPDATE pt_trainer_leave SET status = ?, decidedBy = ?, decidedAt = ?, decisionNote = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
        ->execute([$status, (string)($user['id'] ?? ''), $now, $note, $now, $id, $instId]);
    logAudit('pt', 'trainer_leave_' . $status, 'pt_trainer_leave', $id, "Trainer leave {$status} ({$leave['startDate']} to {$leave['endDate']}).", ['note' => $note, 'affectedSessions' => count($leave['affectedSessions'])], $user, $instId, (string)($leave['branchId'] ?? null));
    return oxyfitPtLeaveGet($db, $instId, $id);
}

function oxyfitPtRecordPayment(PDO $db, string $invoiceId, array $body, array $user): array {
    if (!isRootUser($user) && !isTenantAdmin($user) && !oxyfitPtFinCan($user, 'pt_finance', 'edit')) throw new RuntimeException('403 Forbidden. Missing permission to record PT payments.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $amount = round((float)($body['amount'] ?? 0), 2);
    if ($amount <= 0) throw new InvalidArgumentException('Payment amount must be greater than zero.');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $st = $db->prepare("SELECT * FROM pt_client_invoices WHERE id = ? AND institutionId = ? LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $st->execute([$invoiceId, $instId]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) throw new InvalidArgumentException('PT invoice not found.');
        if ((string)$inv['status'] === 'cancelled') throw new InvalidArgumentException('Cannot record payment on a cancelled invoice.');
        if ($amount > (float)$inv['balance'] + 0.009) throw new InvalidArgumentException('Payment exceeds outstanding balance (' . number_format((float)$inv['balance'], 2) . ').');
        $now = gmdate('c');
        $payId = generateUuid('ptpay');
        $method = trim((string)($body['method'] ?? 'cash')) ?: 'cash';
        $db->prepare("INSERT INTO pt_payments (id, institutionId, branchId, invoiceId, amount, method, reference, paidAt, status, notes, recordedBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'recorded', ?, ?, ?)")
            ->execute([$payId, $instId, $inv['branchId'] ?? 'HQ', $invoiceId, $amount, $method, trim((string)($body['reference'] ?? '')) ?: null, trim((string)($body['paidAt'] ?? '')) ?: $now, trim((string)($body['notes'] ?? '')), (string)($user['id'] ?? ''), $now]);
        $newPaid = round((float)$inv['paidAmount'] + $amount, 2);
        $newBalance = round(max(0, (float)$inv['total'] - $newPaid), 2);
        $status = $newBalance <= 0.009 ? 'paid' : 'partial';
        $db->prepare("UPDATE pt_client_invoices SET paidAmount = ?, balance = ?, status = ?, updatedAt = ? WHERE id = ?")->execute([$newPaid, $newBalance, $status, $now, $invoiceId]);
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('pt_finance', 'client_payment_recorded', 'pt_client_invoice', $invoiceId, "PT payment {$amount} recorded against invoice {$inv['invoiceNo']}.", ['amount' => $amount, 'method' => $method, 'paymentId' => $payId], $user, $instId, $inv['branchId'] ?? null);
    return oxyfitPtGetClientInvoice($db, $invoiceId, $instId) ?? [];
}

function oxyfitPtRefundOrAdjust(PDO $db, string $invoiceId, array $body, array $user): array {
    if (!isRootUser($user) && !isTenantAdmin($user) && !oxyfitPtFinCan($user, 'pt_finance', 'approve')) throw new RuntimeException('403 Forbidden. Missing permission to refund or adjust PT invoices.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $amount = round((float)($body['amount'] ?? 0), 2);
    $type = strtolower(trim((string)($body['type'] ?? 'refund')));
    if (!in_array($type, ['refund', 'adjustment', 'discount'], true)) throw new InvalidArgumentException('Invalid adjustment type.');
    if (!is_finite($amount) || $amount <= 0) throw new InvalidArgumentException('Adjustment amount must be greater than zero.');
    $reason = trim((string)($body['reason'] ?? ''));
    if ($reason === '') throw new InvalidArgumentException('Reason is required.');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $st = $db->prepare("SELECT * FROM pt_client_invoices WHERE id = ? AND institutionId = ? LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $st->execute([$invoiceId, $instId]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) throw new InvalidArgumentException('PT invoice not found.');
        if ((string)$inv['status'] === 'cancelled') throw new InvalidArgumentException('Cancelled invoice cannot be refunded or adjusted.');
        $now = gmdate('c');
        $adjId = generateUuid('ptadj');
        if ($type === 'refund') {
            if ($amount > (float)$inv['paidAmount'] + 0.009) throw new InvalidArgumentException('Refund exceeds paid amount.');
            $db->prepare("INSERT INTO pt_payments (id, institutionId, branchId, invoiceId, amount, method, reference, paidAt, status, notes, recordedBy, createdAt) VALUES (?, ?, ?, ?, ?, 'refund', ?, ?, 'refunded', ?, ?, ?)")
                ->execute([$adjId, $instId, $inv['branchId'] ?? 'HQ', $invoiceId, -$amount, trim((string)($body['reference'] ?? '')) ?: null, $now, $reason, (string)($user['id'] ?? ''), $now]);
            $newPaid = round(max(0, (float)$inv['paidAmount'] - $amount), 2);
            $newBalance = round(max(0, (float)$inv['total'] - $newPaid), 2);
            $status = $newBalance <= 0.009 ? 'paid' : ($newPaid > 0 ? 'partial' : 'issued');
            $db->prepare("UPDATE pt_client_invoices SET paidAmount = ?, balance = ?, status = ?, updatedAt = ? WHERE id = ?")->execute([$newPaid, $newBalance, $status, $now, $invoiceId]);
        } else {
            // Authorised adjustment recorded separately; issued invoice line items are never silently mutated.
            $maxAdjust = round((float)$inv['total'] - (float)$inv['paidAmount'], 2);
            if ($amount > $maxAdjust + 0.009) throw new InvalidArgumentException('Adjustment exceeds the unpaid balance of the invoice.');
            $newTotal = round((float)$inv['total'] - $amount, 2);
            $newBalance = round(max(0, $newTotal - (float)$inv['paidAmount']), 2);
            $status = $newBalance <= 0.009 ? 'paid' : ((float)$inv['paidAmount'] > 0 ? 'partial' : 'issued');
            $mergedNotes = trim((string)($inv['notes'] ?? '')) . "\n[{$type}] {$amount}: {$reason}";
            $db->prepare("UPDATE pt_client_invoices SET discount = discount + ?, total = ?, balance = ?, status = ?, notes = ?, updatedAt = ? WHERE id = ?")
                ->execute([$amount, $newTotal, $newBalance, $status, $mergedNotes, $now, $invoiceId]);
            $db->prepare("INSERT INTO pt_payments (id, institutionId, branchId, invoiceId, amount, method, reference, paidAt, status, notes, recordedBy, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'adjustment', ?, ?, ?)")
                ->execute([$adjId, $instId, $inv['branchId'] ?? 'HQ', $invoiceId, -$amount, $type, null, $now, $reason, (string)($user['id'] ?? ''), $now]);
        }
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('pt_finance', 'client_invoice_' . $type, 'pt_client_invoice', $invoiceId, ucfirst($type) . " of {$amount} recorded on {$inv['invoiceNo']}: {$reason}", ['amount' => $amount, 'reason' => $reason], $user, $instId, $inv['branchId'] ?? null);
    return oxyfitPtGetClientInvoice($db, $invoiceId, $instId) ?? [];
}

function oxyfitPtClientInvoicePdf(array $invoice): string {
    $currency = strtoupper((string)($invoice['currency'] ?? 'INR')) ?: 'INR';
    $fmt = static fn($n) => number_format((float)$n, 2);
    $items = [];
    $computedSubtotal = 0.0;
    foreach (($invoice['items'] ?? []) as $it) {
        $qty = (float)($it['quantity'] ?? 0);
        $rate = (float)($it['unitRate'] ?? ($it['rate'] ?? 0));
        $amount = round($qty * $rate, 2);
        $computedSubtotal += $amount;
        $items[] = [
            'description' => (string)($it['description'] ?? 'Personal Training'),
            'quantity' => $qty,
            'unitPrice' => $rate,
            'amount' => $amount,
        ];
    }
    $subtotal = (float)($invoice['subtotal'] ?? 0);
    if ($subtotal <= 0 && $computedSubtotal > 0) $subtotal = round($computedSubtotal, 2);
    $discount = (float)($invoice['discount'] ?? 0);
    $taxAmount = (float)($invoice['taxAmount'] ?? 0);
    $taxRate = (float)($invoice['taxRate'] ?? 0);
    if ($taxRate <= 0 && $taxAmount > 0) {
        $base = max(0.01, $subtotal - $discount);
        $taxRate = round(($taxAmount / $base) * 100, 2);
    } elseif ($taxRate <= 0) {
        // Derive from line items when header tax is zero but item-level tax exists.
        foreach (($invoice['items'] ?? []) as $it) {
            $tr = (float)($it['taxRate'] ?? 0);
            if ($tr > 0) { $taxRate = $tr; break; }
        }
    }
    $taxRateLabel = rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.') . '%';
    $total = (float)($invoice['total'] ?? ($subtotal - $discount + $taxAmount));
    $supplier = oxyfitInvoiceSupplierBlock(getDB(), $invoice);
    $paymentDetails = [];
    $paymentDetails[] = 'Payment status: ' . strtoupper((string)($invoice['status'] ?? 'issued')) . ' | Paid: ' . $fmt($invoice['paidAmount'] ?? 0) . ' | Balance: ' . $fmt($invoice['balance'] ?? ($total - (float)($invoice['paidAmount'] ?? 0)));
    if ($discount > 0) $paymentDetails[] = 'Discount: ' . $fmt($discount);
    $bal = $invoice['sessionBalance'] ?? null;
    if ($bal && $bal['purchased'] > 0) $paymentDetails[] = "Sessions: purchased {$bal['purchased']} | used {$bal['consumed']} | remaining {$bal['remaining']}";
    if (($invoice['status'] ?? '') === 'cancelled') $paymentDetails[] = 'CANCELLED' . (!empty($invoice['cancelReason']) ? ': ' . trim((string)$invoice['cancelReason']) : '');
    if (!empty($invoice['notes'])) $paymentDetails[] = trim((string)$invoice['notes']);
    return oxyfitInvoiceTemplatePdf([
        'documentTitle' => 'INVOICE',
        'invoiceNo' => (string)($invoice['invoiceNo'] ?? ''),
        'issueDate' => (string)($invoice['issueDate'] ?? ''),
        'dueDate' => (string)($invoice['dueDate'] ?? ''),
        'reference' => trim((string)($invoice['packageId'] ?? ($invoice['invoiceType'] ?? ''))) ?: trim((string)($invoice['trainerId'] ?? '')),
        'currency' => $currency,
        'supplierName' => $supplier['supplierName'],
        'supplierTagline' => $supplier['supplierTagline'],
        'supplierGstin' => $supplier['supplierGstin'],
        'placeOfSupply' => oxyfitGstStateLabel((string)($invoice['placeOfSupply'] ?? '')),
        'fromLines' => $supplier['fromLines'],
        'footerLines' => $supplier['footerLines'],
        'toLines' => array_values(array_filter([(string)($invoice['clientName'] ?? ''), (string)($invoice['clientEmail'] ?? ''), (string)($invoice['clientPhone'] ?? '')])),
        'items' => $items,
        'subtotal' => $subtotal,
        'taxRateLabel' => $taxRateLabel,
        'taxAmount' => $taxAmount,
        'taxLines' => oxyfitGstTaxLines($invoice, $taxRate),
        'totalDue' => $total,
        'paymentDetails' => $paymentDetails,
    ]);
}

function oxyfitPtClientInvoiceEmail(PDO $db, array $invoice, array $user): array {
    $to = trim((string)($invoice['clientEmail'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Client email is missing or invalid.');
    require_once __DIR__ . '/invoices.php';
    $pdf = oxyfitPtClientInvoicePdf($invoice);
    $filename = preg_replace('/[^A-Za-z0-9_.-]/', '_', (string)$invoice['invoiceNo']) . '.pdf';
    $html = '<p>Please find attached your personal training invoice <strong>' . htmlspecialchars((string)$invoice['invoiceNo'], ENT_QUOTES, 'UTF-8') . '</strong> for ' . htmlspecialchars((string)($invoice['currency'] ?? 'INR'), ENT_QUOTES, 'UTF-8') . ' ' . number_format((float)$invoice['total'], 2) . '.</p>';
    $res = oxyfitSendBrandedPdfEmail($db, (string)$invoice['institutionId'], (string)($invoice['branchId'] ?? 'HQ'), $to, (string)$invoice['clientName'], 'PT Invoice ' . $invoice['invoiceNo'], $html, $filename, $pdf);
    if (empty($res['success'])) throw new RuntimeException((string)($res['error'] ?? 'SMTP email delivery is not configured.'));
    logAudit('pt_finance', 'client_invoice_emailed', 'pt_client_invoice', (string)$invoice['id'], "PT invoice {$invoice['invoiceNo']} emailed to {$to}.", [], $user, (string)$invoice['institutionId'], (string)($invoice['branchId'] ?? null));
    return $res;
}

// ============================================================================
// Trainer statements / settlements
// ============================================================================

function oxyfitPtNextSettlementNo(PDO $db, string $institutionId): string {
    $now = gmdate('c'); $year = date('Y');
    $seriesKey = 'PTSET-' . $year;
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sel = $db->prepare("SELECT id, nextNumber FROM ent_invoice_sequences WHERE institutionId = ? AND legalEntityId = 'default' AND seriesKey = ? LIMIT 1" . ($driver === 'mysql' ? ' FOR UPDATE' : ''));
        $sel->execute([$institutionId, $seriesKey]);
        $seq = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$seq) {
            try { $db->prepare("INSERT INTO ent_invoice_sequences (id, institutionId, legalEntityId, seriesKey, prefix, nextNumber, fiscalYear, resetPolicy, updatedAt) VALUES (?, ?, 'default', ?, 'PTSET', 1, ?, 'yearly', ?)")->execute([generateUuid('seq'), $institutionId, $seriesKey, $year, $now]); } catch (Throwable $e) {}
            $sel->execute([$institutionId, $seriesKey]);
            $seq = $sel->fetch(PDO::FETCH_ASSOC);
        }
        $num = max(1, (int)($seq['nextNumber'] ?? 1));
        $db->prepare("UPDATE ent_invoice_sequences SET nextNumber = ?, updatedAt = ? WHERE id = ?")->execute([$num + 1, $now, $seq['id']]);
        if ($started && $db->inTransaction()) $db->commit();
        return sprintf('PTSET-%s-%05d', $year, $num);
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function oxyfitPtGenerateSettlement(PDO $db, array $body, array $user): array {
    if (!isRootUser($user) && !isTenantAdmin($user) && !oxyfitPtFinCan($user, 'pt_settlements', 'create')) throw new RuntimeException('403 Forbidden. Missing permission to generate trainer settlements.');
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $trainerId = trim((string)($body['trainerId'] ?? ''));
    if ($trainerId === '') throw new InvalidArgumentException('Trainer is required.');
    $t = $db->prepare("SELECT id, name, branchId, role, institutionId FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
    $t->execute([$trainerId, $instId]);
    $trainer = $t->fetch(PDO::FETCH_ASSOC);
    if (!$trainer) throw new InvalidArgumentException('Trainer not found.');
    $branchId = oxyfitNormalizeBranchId($db, (string)($body['branchId'] ?? ($trainer['branchId'] ?? 'HQ')), $instId);
    $from = trim((string)($body['periodStart'] ?? date('Y-m-01')));
    $to = trim((string)($body['periodEnd'] ?? date('Y-m-t')));
    foreach ([$from, $to] as $d) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) throw new InvalidArgumentException('Period dates must be YYYY-MM-DD.');
    }
    if ($from > $to) throw new InvalidArgumentException('Period start must be before end.');
    // Approved/effective trainer rate (authoritative; body overrides are admin-only and audited).
    $rateStmt = $db->prepare("SELECT * FROM pt_trainer_rates WHERE institutionId = ? AND trainerId = ? AND status = 'active' ORDER BY effectiveFrom DESC LIMIT 1");
    $rateStmt->execute([$instId, $trainerId]);
    $rate = $rateStmt->fetch(PDO::FETCH_ASSOC) ?: ['sessionRate' => 0, 'commissionPct' => 0, 'monthlyRetainer' => 0];
    $approvedSessionRate = max(0.0, (float)($rate['sessionRate'] ?? 0));
    $approvedCommissionPct = max(0.0, min(100.0, (float)($rate['commissionPct'] ?? 0)));
    $approvedRetainer = max(0.0, (float)($rate['monthlyRetainer'] ?? 0));
    $overrideRequested = (array_key_exists('sessionRate', $body) && abs((float)$body['sessionRate'] - $approvedSessionRate) > 0.0001)
        || (array_key_exists('commissionPct', $body) && abs((float)$body['commissionPct'] - $approvedCommissionPct) > 0.0001);
    if ($overrideRequested) {
        if (!isRootUser($user) && !isTenantAdmin($user)) {
            throw new RuntimeException('403 Forbidden. Approved trainer compensation rates can only be changed through the trainer rates workflow.');
        }
        $sessionRate = max(0.0, (float)($body['sessionRate'] ?? $approvedSessionRate));
        $commissionPct = max(0.0, min(100.0, (float)($body['commissionPct'] ?? $approvedCommissionPct)));
        logAudit('pt_settlements', 'rate_override_used', 'user', $trainerId, "Administrator overrode approved trainer rate during settlement draft (sessionRate={$sessionRate}, commissionPct={$commissionPct}).", ['approvedSessionRate' => $approvedSessionRate, 'approvedCommissionPct' => $approvedCommissionPct], $user, $instId, $branchId);
    } else {
        $sessionRate = $approvedSessionRate;
        $commissionPct = $approvedCommissionPct;
    }

    // Only completed, non-disputed sessions count towards compensation.
    $sStmt = $db->prepare("SELECT s.*, COALESCE(c.name, s.memberId) AS clientName FROM pt_sessions s LEFT JOIN students c ON (c.id = s.memberId OR c.studentId = s.memberId) AND c.institutionId = s.institutionId WHERE s.institutionId = ? AND s.trainerId = ? AND s.sessionDate >= ? AND s.sessionDate <= ? AND (s.confirmationStatus = 'completed' OR (s.confirmationStatus IS NULL AND s.status = 'completed')) AND COALESCE(s.confirmationStatus, '') NOT IN ('client_disputed', 'escalated')");
    $sStmt->execute([$instId, $trainerId, $from, $to]);
    $sessions = $sStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if (empty($sessions) && empty($body['allowEmpty'])) throw new InvalidArgumentException('No completed sessions found for this trainer in the selected period.');

    $gross = 0.0; $commission = 0.0; $items = [];
    foreach ($sessions as $s) {
        $qty = 1.0;
        $lineAmount = round($sessionRate > 0 ? $sessionRate : (float)($body['defaultSessionRate'] ?? $rate['sessionRate'] ?? 0), 2);
        $gross += $lineAmount;
        $commission += $commissionPct > 0 ? round($lineAmount * $commissionPct / 100, 2) : 0.0;
        $items[] = ['sessionId' => $s['id'], 'serviceDate' => $s['sessionDate'], 'clientId' => $s['memberId'], 'serviceType' => 'PT Session', 'quantity' => $qty, 'rate' => $lineAmount, 'amount' => $lineAmount, 'notes' => (string)($s['notes'] ?? '')];
    }
    $retainer = max(0.0, (float)($body['monthlyRetainer'] ?? $approvedRetainer));
    $gross = round($gross + $retainer, 2);
    $adjustments = round((float)($body['adjustments'] ?? 0), 2);
    $deductions = round((float)($body['deductions'] ?? 0), 2);
    $net = round($gross + $commission + $adjustments - $deductions, 2);
    if ($net < 0) throw new InvalidArgumentException('Net payable cannot be negative; review adjustments/deductions.');

    $now = gmdate('c');
    $started = !$db->inTransaction();
    if ($started) $db->beginTransaction();
    try {
        $settlementNo = oxyfitPtNextSettlementNo($db, $instId);
        $id = generateUuid('ptset');
        $db->prepare("INSERT INTO pt_trainer_settlements (id, institutionId, branchId, settlementNo, trainerId, trainerName, periodStart, periodEnd, grossCompensation, commissionAmount, adjustments, deductions, netPayable, status, documentLabel, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', 'Trainer Settlement Statement', ?, ?, ?, ?)")
            ->execute([$id, $instId, $branchId, $settlementNo, $trainerId, (string)($trainer['name'] ?? ''), $from, $to, $gross, round($commission, 2), $adjustments, $deductions, $net, trim((string)($body['notes'] ?? '')), (string)($user['id'] ?? ''), $now, $now]);
        foreach ($items as $it) {
            $db->prepare("INSERT INTO pt_settlement_items (id, institutionId, settlementId, sessionId, serviceDate, clientId, serviceType, quantity, rate, amount, notes, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([generateUuid('ptsi'), $instId, $id, $it['sessionId'], $it['serviceDate'], $it['clientId'], $it['serviceType'], $it['quantity'], $it['rate'], $it['amount'], $it['notes'], $now]);
        }
        if ($started && $db->inTransaction()) $db->commit();
    } catch (Throwable $e) {
        if ($started && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    logAudit('pt_settlements', 'settlement_created', 'pt_trainer_settlement', $id, "Trainer settlement {$settlementNo} drafted for {$trainer['name']} ({$from} to {$to}) net {$net}.", ['netPayable' => $net, 'sessions' => count($sessions)], $user, $instId, $branchId);
    return oxyfitPtGetSettlement($db, $id, $instId) ?? [];
}

function oxyfitPtGetSettlement(PDO $db, string $id, string $institutionId): ?array {
    $st = $db->prepare("SELECT * FROM pt_trainer_settlements WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $institutionId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $it = $db->prepare("SELECT * FROM pt_settlement_items WHERE settlementId = ? AND institutionId = ? ORDER BY serviceDate ASC");
    $it->execute([$id, $institutionId]);
    $row['items'] = $it->fetchAll(PDO::FETCH_ASSOC) ?: [];
    return $row;
}

function oxyfitPtSettlementTransition(PDO $db, string $id, string $action, array $body, array $user): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $st = $db->prepare("SELECT * FROM pt_trainer_settlements WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $instId]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) throw new InvalidArgumentException('Settlement not found.');
    $requiredPerm = in_array($action, ['approve', 'reject'], true) ? 'approve' : ($action === 'mark_paid' ? 'edit' : 'manage');
    if (!isRootUser($user) && !isTenantAdmin($user) && !oxyfitPtFinCan($user, 'pt_settlements', $requiredPerm)) {
        throw new RuntimeException('403 Forbidden. Missing permission to ' . $action . ' trainer settlements.');
    }
    $now = gmdate('c');
    $status = (string)$s['status'];
    if ($action === 'approve') {
        if ($status !== 'draft' && $status !== 'pending') throw new InvalidArgumentException('Only draft/pending settlements can be approved.');
        $db->prepare("UPDATE pt_trainer_settlements SET status = 'approved', approvedBy = ?, approvedAt = ?, updatedAt = ? WHERE id = ?")->execute([(string)($user['id'] ?? ''), $now, $now, $id]);
    } elseif ($action === 'reject') {
        if (!in_array($status, ['draft', 'pending', 'approved'], true)) throw new InvalidArgumentException('Settlement cannot be rejected in its current state.');
        $rejNotes = trim((string)($s['notes'] ?? '')) . "\n[Rejected] " . trim((string)($body['reason'] ?? ''));
        $db->prepare("UPDATE pt_trainer_settlements SET status = 'rejected', notes = ?, updatedAt = ? WHERE id = ?")->execute([$rejNotes, $now, $id]);
    } elseif ($action === 'mark_paid') {
        if ($status !== 'approved') throw new InvalidArgumentException('Settlement must be approved before marking paid.');
        $ref = trim((string)($body['paymentRef'] ?? ''));
        if ($ref === '') throw new InvalidArgumentException('Payment reference is required.');
        $paidNotes = trim((string)($s['notes'] ?? '')) . "\n[Paid] Ref: {$ref}";
        $db->prepare("UPDATE pt_trainer_settlements SET status = 'paid', paidAt = ?, paymentRef = ?, notes = ?, updatedAt = ? WHERE id = ?")->execute([$now, $ref, $paidNotes, $now, $id]);
    } elseif ($action === 'reopen') {
        if (!in_array($status, ['approved', 'rejected'], true)) throw new InvalidArgumentException('Settlement cannot be reopened.');
        if (!isRootUser($user) && !isTenantAdmin($user)) throw new RuntimeException('403 Forbidden. Administrator authority required to reopen a settlement.');
        $db->prepare("UPDATE pt_trainer_settlements SET status = 'draft', approvedBy = NULL, approvedAt = NULL, updatedAt = ? WHERE id = ?")->execute([$now, $id]);
    } else {
        throw new InvalidArgumentException('Unsupported settlement action.');
    }
    logAudit('pt_settlements', 'settlement_' . $action, 'pt_trainer_settlement', $id, "Settlement {$s['settlementNo']} {$action}.", [], $user, $instId, $s['branchId'] ?? null);
    return oxyfitPtGetSettlement($db, $id, $instId) ?? [];
}

function oxyfitPtSettlementPdf(array $s): string {
    $rows = [];
    foreach (($s['items'] ?? []) as $it) {
        $rows[] = [(string)($it['serviceDate'] ?? ''), (string)($it['serviceType'] ?? 'PT Session'), (string)(1 + 0), number_format((float)$it['rate'], 2), number_format((float)$it['amount'], 2)];
    }
    return oxyfitGenerateBrandedDocumentPdf([
        'title' => 'Trainer Settlement Statement',
        'docNoLabel' => 'Statement No.',
        'docNo' => (string)$s['settlementNo'],
        'meta' => [
            ['Period start', (string)($s['periodStart'] ?? '')],
            ['Period end', (string)($s['periodEnd'] ?? '')],
            ['Status', strtoupper((string)($s['status'] ?? 'draft'))],
            ['Document', 'Settlement Statement (not a tax invoice)'],
        ],
        'fromTitle' => 'Issued By',
        'fromLines' => ['CONZEX GLOBAL PRIVATE LIMITED (Oxyfit)', 'Trainer Compensation Statement'],
        'toTitle' => 'Trainer',
        'toLines' => [(string)($s['trainerName'] ?? ''), 'Trainer ID: ' . (string)$s['trainerId']],
        'headers' => ['Service Date', 'Service', 'Qty', 'Rate', 'Amount'],
        'colWidths' => [100, 210, 40, 85, 100],
        'rows' => $rows,
        'totals' => [
            ['Gross Compensation', number_format((float)$s['grossCompensation'], 2)],
            ['Commission', number_format((float)$s['commissionAmount'], 2)],
            ['Adjustments', number_format((float)$s['adjustments'], 2)],
            ['Deductions', number_format((float)$s['deductions'], 2)],
            ['Net Payable', number_format((float)$s['netPayable'], 2), true],
        ],
        'notesTitle' => 'Important',
        'notes' => ['This document is a trainer settlement statement recording compensation payable and paid. It is not a GST tax invoice unless separately issued under applicable law.'],
    ]);
}

function oxyfitPtFinanceSummary(PDO $db, array $user, array $filters = []): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $scopeParts = ['institutionId = ?']; $params = [$instId];
    if (!isRootUser($user) && !isTenantAdmin($user)) {
        $scoped = getScopedBranchIds($user, $db);
        if (is_array($scoped)) {
            if (empty($scoped)) $scopeParts[] = '1=0';
            else { $scopeParts[] = 'branchId IN (' . implode(',', array_fill(0, count($scoped), '?')) . ')'; foreach ($scoped as $b) $params[] = $b; }
        }
    }
    if (!empty($filters['branch']) && $filters['branch'] !== 'all') { $scopeParts[] = 'branchId = ?'; $params[] = $filters['branch']; }
    $scopeSql = implode(' AND ', $scopeParts);
    $out = [
        'clientInvoiceRevenue' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0, 'invoiceCount' => 0, 'unpaidInvoices' => 0,
        'trainerPayoutsApproved' => 0.0, 'trainerPayoutsPaid' => 0.0, 'trainerPayoutsPending' => 0.0, 'settlementCount' => 0,
        'completedSessions' => 0, 'pendingConfirmations' => 0, 'escalatedSessions' => 0, 'disputedSessions' => 0,
        'byTrainer' => [], 'byBranch' => [], 'profitability' => 0.0,
    ];
    try {
        $st = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total),0) AS revenue, COALESCE(SUM(paidAmount),0) AS collected, COALESCE(SUM(balance),0) AS outstanding, SUM(CASE WHEN balance > 0.009 AND status <> 'cancelled' THEN 1 ELSE 0 END) AS unpaid FROM pt_client_invoices WHERE {$scopeSql} AND status <> 'cancelled'");
        $st->execute($params);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['invoiceCount'] = (int)($r['cnt'] ?? 0); $out['clientInvoiceRevenue'] = round((float)($r['revenue'] ?? 0), 2);
        $out['collected'] = round((float)($r['collected'] ?? 0), 2); $out['outstanding'] = round((float)($r['outstanding'] ?? 0), 2); $out['unpaidInvoices'] = (int)($r['unpaid'] ?? 0);
    } catch (Throwable $e) {}
    try {
        $st = $db->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN status = 'approved' THEN netPayable ELSE 0 END),0) AS approved, COALESCE(SUM(CASE WHEN status = 'paid' THEN netPayable ELSE 0 END),0) AS paid, COALESCE(SUM(CASE WHEN status IN ('draft','pending') THEN netPayable ELSE 0 END),0) AS pending FROM pt_trainer_settlements WHERE {$scopeSql}");
        $st->execute($params);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['settlementCount'] = (int)($r['cnt'] ?? 0); $out['trainerPayoutsApproved'] = round((float)($r['approved'] ?? 0), 2);
        $out['trainerPayoutsPaid'] = round((float)($r['paid'] ?? 0), 2); $out['trainerPayoutsPending'] = round((float)($r['pending'] ?? 0), 2);
    } catch (Throwable $e) {}
    try {
        $st = $db->prepare("SELECT SUM(CASE WHEN confirmationStatus = 'completed' THEN 1 ELSE 0 END) AS completed, SUM(CASE WHEN confirmationStatus IN ('awaiting_client_confirmation','awaiting_completion_confirmation') THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN confirmationStatus = 'escalated' THEN 1 ELSE 0 END) AS escalated, SUM(CASE WHEN confirmationStatus = 'client_disputed' THEN 1 ELSE 0 END) AS disputed FROM pt_sessions WHERE {$scopeSql}");
        $st->execute($params);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['completedSessions'] = (int)($r['completed'] ?? 0); $out['pendingConfirmations'] = (int)($r['pending'] ?? 0);
        $out['escalatedSessions'] = (int)($r['escalated'] ?? 0); $out['disputedSessions'] = (int)($r['disputed'] ?? 0);
    } catch (Throwable $e) {}
    try {
        $st = $db->prepare("SELECT branchId, COUNT(*) AS invoices, COALESCE(SUM(total),0) AS revenue, COALESCE(SUM(paidAmount),0) AS collected, COALESCE(SUM(balance),0) AS outstanding FROM pt_client_invoices WHERE {$scopeSql} AND status <> 'cancelled' GROUP BY branchId");
        $st->execute($params);
        $out['byBranch'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}
    try {
        $scopeSqlI = implode(' AND ', array_map(static function ($p) {
            return preg_replace('/^(institutionId|branchId)\b/', 'i.$1', $p);
        }, $scopeParts));
        $st = $db->prepare("SELECT i.trainerId, COALESCE(u.name, i.trainerId) AS trainerName, COUNT(*) AS invoices, COALESCE(SUM(i.total),0) AS revenue, COALESCE(SUM(i.paidAmount),0) AS collected, COALESCE(SUM(i.balance),0) AS outstanding FROM pt_client_invoices i LEFT JOIN users u ON u.id = i.trainerId WHERE {$scopeSqlI} AND i.status <> 'cancelled' AND i.trainerId IS NOT NULL AND i.trainerId <> '' GROUP BY i.trainerId, u.name");
        $st->execute($params);
        $out['byTrainer'] = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}
    $out['profitability'] = round($out['clientInvoiceRevenue'] - $out['trainerPayoutsApproved'] - $out['trainerPayoutsPaid'], 2);
    return $out;
}
