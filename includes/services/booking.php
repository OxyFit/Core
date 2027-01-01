<?php
// OxyFit - Shared booking foundation: bookable sessions, capacity and waitlist, class packs,
// bookable resources and coaching batches.
//
// Every write is scoped to the signed-in user's organisation. Capacity, pack credits and
// resource availability are enforced inside a database transaction with conditional updates
// so parallel requests cannot over-book. Repeated cancellations and refunds never delete rows:
// status changes and ledger entries preserve the history.

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/notifications.php';

const OXYFIT_BOOKING_SESSION_TYPES = ['class', 'court', 'lane', 'net', 'workshop', 'resource', 'other'];
const OXYFIT_BOOKING_RESOURCE_TYPES = ['court', 'turf', 'lane', 'net', 'room', 'equipment', 'other'];

/** Structured conflict/status error returned to API clients with a machine-readable code. */
class OxyfitBookingException extends RuntimeException {
    public $statusCode;
    public $errorCode;
    public $extra;

    public function __construct(string $message, int $statusCode = 409, string $errorCode = 'booking_conflict', array $extra = []) {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->errorCode = $errorCode;
        $this->extra = $extra;
    }
}

function oxyfitBookingInst(array $user): string {
    return (string)($user['institutionId'] ?? 'inst_default') ?: 'inst_default';
}

function oxyfitBookingIsMember(array $user): bool {
    return normalizeRoleKey($user['role'] ?? '') === 'member';
}

function oxyfitBookingActorName(array $user): string {
    $name = trim((string)($user['name'] ?? ''));
    return $name !== '' ? $name : (string)($user['username'] ?? 'system');
}

function oxyfitBookingDriver(PDO $db): string {
    return strtolower((string)$db->getAttribute(PDO::ATTR_DRIVER_NAME));
}

/** Row-locking suffix for MySQL current reads; SQLite transactions already hold the write lock. */
function oxyfitBookingForUpdate(PDO $db): string {
    return oxyfitBookingDriver($db) === 'mysql' ? ' FOR UPDATE' : '';
}

function oxyfitBookingMoney($v, string $label): float {
    if ($v === null || $v === '') $v = 0;
    if (!is_numeric($v) || !is_finite((float)$v)) throw new InvalidArgumentException("{$label} must be a number.");
    $f = round((float)$v, 2);
    if ($f < 0) throw new InvalidArgumentException("{$label} cannot be negative.");
    if ($f > 10000000) throw new InvalidArgumentException("{$label} is too large.");
    return $f;
}

function oxyfitBookingDateTime($v, string $label): string {
    $raw = trim((string)$v);
    if ($raw === '') throw new InvalidArgumentException("{$label} is required.");
    $ts = strtotime($raw);
    if ($ts === false) throw new InvalidArgumentException("{$label} must be a valid date and time.");
    return gmdate('c', $ts);
}

function oxyfitBookingAssertRange(string $startsAt, string $endsAt, string $label = 'Time slot'): void {
    if (strcmp($endsAt, $startsAt) <= 0) throw new InvalidArgumentException("{$label} end must be after its start.");
}

function oxyfitBookingBranch(PDO $db, array $user, $branch, bool $required = false): string {
    $instId = oxyfitBookingInst($user);
    $raw = trim((string)$branch);
    if ($raw === '' || $raw === 'all') {
        if ($required) throw new InvalidArgumentException('Choose a branch.');
        $raw = trim((string)($user['branchId'] ?? ''));
        if ($raw === '' || $raw === 'all') $raw = oxyfitResolveDefaultBranchId($db, $instId);
    }
    $code = oxyfitCanonicalBranchCode($db, $instId, $raw);
    $chk = $db->prepare("SELECT id, code FROM branches WHERE institutionId = ? AND (code = ? OR id = ?) LIMIT 1");
    $chk->execute([$instId, $code, $raw]);
    $row = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new InvalidArgumentException('Branch not found.');
    $resolved = trim((string)($row['code'] ?? '')) ?: trim((string)($row['id'] ?? ''));
    $err = getBranchAccessError($user, $resolved, $instId);
    if ($err !== null) throw new RuntimeException($err);
    return $resolved;
}

/** Returns [sqlFragment, params] restricting a branch column to the caller's permitted branches. */
function oxyfitBookingBranchFilter(PDO $db, array $user, $requested, string $column): array {
    $raw = trim((string)$requested);
    if ($raw !== '' && $raw !== 'all') {
        $code = oxyfitBookingBranch($db, $user, $raw);
        return ["{$column} = ?", [$code]];
    }
    $allowed = getScopedBranchIds($user, $db);
    if ($allowed === null) return ['', []];
    $allowed = array_values(array_filter(array_map('strval', $allowed), static fn($v) => $v !== ''));
    if (!$allowed) $allowed = ['__none__'];
    $ph = implode(',', array_fill(0, count($allowed), '?'));
    return ["{$column} IN ({$ph})", $allowed];
}

function oxyfitBookingBranchAssert(PDO $db, array $user, ?string $branchId): void {
    $branchId = trim((string)$branchId);
    if ($branchId === '') return;
    $err = getBranchAccessError($user, $branchId, oxyfitBookingInst($user));
    if ($err !== null) throw new RuntimeException($err);
}

function oxyfitBookingStudent(PDO $db, string $instId, string $key, bool $required = true): ?array {
    $key = trim($key);
    if ($key === '') {
        if ($required) throw new InvalidArgumentException('Choose a member.');
        return null;
    }
    $st = $db->prepare("SELECT * FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
    $st->execute([$instId, $key, $key]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        if ($required) throw new OxyfitBookingException('Member not found.', 404, 'member_not_found');
        return null;
    }
    return $row;
}

function oxyfitBookingStudentKey(array $student): string {
    $code = trim((string)($student['studentId'] ?? ''));
    return $code !== '' ? $code : (string)($student['id'] ?? '');
}

function oxyfitBookingLinkedStudent(PDO $db, array $user): array {
    $instId = oxyfitBookingInst($user);
    $linked = trim((string)($user['linkedStudentId'] ?? ''));
    if ($linked === '') {
        throw new OxyfitBookingException('No member profile is linked to this account.', 403, 'member_not_linked');
    }
    $st = $db->prepare("SELECT * FROM students WHERE institutionId = ? AND (id = ? OR studentId = ?) LIMIT 1");
    $st->execute([$instId, $linked, $linked]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new OxyfitBookingException('Linked member profile not found.', 404, 'member_not_found');
    return $row;
}

/** Resolve the member a booking/waitlist/pack action targets and enforce member self-only access. */
function oxyfitBookingTargetStudent(PDO $db, array $user, array $body, bool $required = true): ?array {
    $instId = oxyfitBookingInst($user);
    $requested = trim((string)($body['studentId'] ?? ''));
    if (oxyfitBookingIsMember($user)) {
        $self = oxyfitBookingLinkedStudent($db, $user);
        if ($requested !== '' && $requested !== (string)$self['id'] && $requested !== (string)$self['studentId']) {
            throw new OxyfitBookingException('403 Forbidden. Members can only act on their own records.', 403, 'member_ownership');
        }
        return $self;
    }
    return oxyfitBookingStudent($db, $instId, $requested, $required);
}

function oxyfitBookingAssertOwnStudent(array $user, string $studentId, ?string $studentRecordId = null): void {
    if (!oxyfitBookingIsMember($user)) return;
    $linked = trim((string)($user['linkedStudentId'] ?? ''));
    if ($linked === '') throw new OxyfitBookingException('403 Forbidden. Member profile not linked.', 403, 'member_ownership');
    $studentId = trim($studentId);
    $studentRecordId = trim((string)$studentRecordId);
    if ($studentId !== $linked && $studentRecordId !== $linked) {
        throw new OxyfitBookingException('403 Forbidden. Members can only access their own records.', 403, 'member_ownership');
    }
}

function oxyfitBookingLockRow(PDO $tx, string $table, string $id, string $instId): void {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) return;
    if (oxyfitBookingDriver($tx) === 'mysql') {
        $st = $tx->prepare("SELECT id FROM {$table} WHERE id = ? AND institutionId = ? LIMIT 1 FOR UPDATE");
        $st->execute([$id, $instId]);
        return;
    }
    // SQLite: a write statement takes the IMMEDIATE write lock for the transaction.
    try {
        $tx->prepare("UPDATE {$table} SET updatedAt = updatedAt WHERE id = ? AND institutionId = ?")->execute([$id, $instId]);
    } catch (Throwable $e) {
        // Some legacy tables (batch_members) may not have updatedAt before migration; the row read is enough.
    }
}

// ---------------------------------------------------------------------------
// Bookable sessions
// ---------------------------------------------------------------------------
function oxyfitBookingLoadSession(PDO $db, string $instId, string $id): array {
    $st = $db->prepare("SELECT * FROM bookable_sessions WHERE institutionId = ? AND id = ? LIMIT 1");
    $st->execute([$instId, $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new OxyfitBookingException('Session not found.', 404, 'session_not_found');
    return $row;
}

function oxyfitBookingSessionList(PDO $db, array $user, array $f): array {
    $instId = oxyfitBookingInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    [$branchSql, $branchParams] = oxyfitBookingBranchFilter($db, $user, $f['branchId'] ?? '', 'branchId');
    if ($branchSql !== '') { $where[] = $branchSql; $params = array_merge($params, $branchParams); }
    $status = strtolower(trim((string)($f['status'] ?? '')));
    if ($status === 'cancelled' && oxyfitBookingIsMember($user)) $status = '';
    if (in_array($status, ['scheduled', 'cancelled', 'completed'], true)) { $where[] = 'status = ?'; $params[] = $status; }
    if (!empty($f['from'])) {
        $fromTs = strtotime((string)$f['from']);
        if ($fromTs !== false) { $where[] = 'startsAt >= ?'; $params[] = gmdate('c', $fromTs); }
    }
    if (!empty($f['to'])) {
        $toTs = strtotime((string)$f['to']);
        if ($toTs !== false) { $where[] = 'startsAt <= ?'; $params[] = gmdate('c', $toTs); }
    }
    $limit = max(1, min(200, (int)($f['limit'] ?? 100)));
    $page = max(1, (int)($f['page'] ?? 1));
    $w = implode(' AND ', array_unique($where));
    $cnt = $db->prepare("SELECT COUNT(*) FROM bookable_sessions WHERE {$w}");
    $cnt->execute($params);
    $st = $db->prepare("SELECT * FROM bookable_sessions WHERE {$w} ORDER BY startsAt ASC, createdAt ASC LIMIT {$limit} OFFSET " . (($page - 1) * $limit));
    $st->execute($params);
    return ['sessions' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$cnt->fetchColumn(), 'page' => $page, 'limit' => $limit];
}

function oxyfitBookingSessionSave(PDO $db, array $user, array $body): array {
    $instId = oxyfitBookingInst($user);
    $id = trim((string)($body['id'] ?? ''));
    $existing = $id !== '' ? oxyfitBookingLoadSession($db, $instId, $id) : null;
    if ($existing) oxyfitBookingBranchAssert($db, $user, $existing['branchId']);
    $branch = oxyfitBookingBranch($db, $user, $body['branchId'] ?? ($existing['branchId'] ?? ''));
    $title = oxyfitSafeText($body['title'] ?? ($existing['title'] ?? ''), 180);
    if ($title === '') throw new InvalidArgumentException('Session title is required.');
    $description = oxyfitSafeText($body['description'] ?? ($existing['description'] ?? ''), 2000);
    $type = strtolower(trim((string)($body['sessionType'] ?? ($existing['sessionType'] ?? 'class'))));
    if (!in_array($type, OXYFIT_BOOKING_SESSION_TYPES, true)) throw new InvalidArgumentException('Choose a valid session type.');
    $startsAt = oxyfitBookingDateTime($body['startsAt'] ?? ($existing['startsAt'] ?? ''), 'Start');
    $endsAt = oxyfitBookingDateTime($body['endsAt'] ?? ($existing['endsAt'] ?? ''), 'End');
    oxyfitBookingAssertRange($startsAt, $endsAt, 'Session');
    $capacity = (int)($body['capacity'] ?? ($existing['capacity'] ?? 10));
    if ($capacity < 1 || $capacity > 10000) throw new InvalidArgumentException('Capacity must be between 1 and 10000.');
    if ($existing && $capacity < (int)$existing['bookedCount']) {
        throw new OxyfitBookingException('Capacity cannot be lower than the number of confirmed bookings.', 409, 'capacity_below_booked', ['bookedCount' => (int)$existing['bookedCount']]);
    }
    $price = oxyfitBookingMoney($body['price'] ?? ($existing['price'] ?? 0), 'Price');
    $location = oxyfitSafeText($body['location'] ?? ($existing['location'] ?? ''), 190);
    $instructorName = oxyfitSafeText($body['instructorName'] ?? ($existing['instructorName'] ?? ''), 160);
    $status = strtolower(trim((string)($body['status'] ?? ($existing['status'] ?? 'scheduled'))));
    if (!in_array($status, ['scheduled', 'cancelled', 'completed'], true)) $status = 'scheduled';
    $resourceId = trim((string)($body['resourceId'] ?? ($existing['resourceId'] ?? '')));
    if ($resourceId !== '') {
        $rs = $db->prepare("SELECT * FROM booking_resources WHERE institutionId = ? AND id = ? LIMIT 1");
        $rs->execute([$instId, $resourceId]);
        $res = $rs->fetch(PDO::FETCH_ASSOC);
        if (!$res) throw new InvalidArgumentException('Resource not found.');
        if ((string)$res['branchId'] !== $branch) throw new InvalidArgumentException('Resource belongs to another branch.');
    }
    $notes = oxyfitSafeText($body['notes'] ?? ($existing['notes'] ?? ''), 2000);
    $now = gmdate('c');
    if ($existing) {
        $before = array_intersect_key($existing, array_flip(['title', 'branchId', 'startsAt', 'endsAt', 'capacity', 'price', 'status']));
        // The capacity guard is part of the update so a concurrent booking cannot be squeezed out
        // by lowering capacity between the read above and this write.
        $db->prepare("UPDATE bookable_sessions SET branchId = ?, title = ?, description = ?, sessionType = ?, resourceId = ?, instructorName = ?, startsAt = ?, endsAt = ?, capacity = ?, price = ?, location = ?, status = ?, notes = ?, updatedAt = ? WHERE id = ? AND institutionId = ? AND bookedCount <= ?")
            ->execute([$branch, $title, $description ?: null, $type, $resourceId ?: null, $instructorName ?: null, $startsAt, $endsAt, $capacity, $price, $location ?: null, $status, $notes ?: null, $now, $existing['id'], $instId, $capacity]);
        $row = oxyfitBookingLoadSession($db, $instId, $existing['id']);
        if ($capacity < (int)$row['bookedCount']) {
            throw new OxyfitBookingException('Capacity cannot be lower than the number of confirmed bookings.', 409, 'capacity_below_booked', ['bookedCount' => (int)$row['bookedCount']]);
        }
        logAudit('booking', 'session_updated', 'bookable_session', $existing['id'], "Updated session {$title}.", ['before' => $before, 'after' => array_intersect_key($row, array_flip(['title', 'branchId', 'startsAt', 'endsAt', 'capacity', 'price', 'status']))], $user, $instId, $branch);
        return $row;
    }
    $newId = generateUuid('ses');
    $db->prepare("INSERT INTO bookable_sessions (id, institutionId, branchId, title, description, sessionType, resourceId, instructorName, startsAt, endsAt, capacity, bookedCount, price, location, status, notes, createdBy, createdByName, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$newId, $instId, $branch, $title, $description ?: null, $type, $resourceId ?: null, $instructorName ?: null, $startsAt, $endsAt, $capacity, $price, $location ?: null, $status, $notes ?: null, $user['id'] ?? null, oxyfitBookingActorName($user), $now, $now]);
    $row = oxyfitBookingLoadSession($db, $instId, $newId);
    logAudit('booking', 'session_created', 'bookable_session', $newId, "Created session {$title} at {$branch}.", ['after' => array_intersect_key($row, array_flip(['title', 'branchId', 'startsAt', 'endsAt', 'capacity', 'price', 'status']))], $user, $instId, $branch);
    return $row;
}

function oxyfitBookingSessionDelete(PDO $db, array $user, string $id): array {
    $instId = oxyfitBookingInst($user);
    return dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $id) {
        $session = oxyfitBookingLoadSession($tx, $instId, $id);
        oxyfitBookingBranchAssert($tx, $user, $session['branchId']);
        oxyfitBookingLockRow($tx, 'bookable_sessions', $session['id'], $instId);
        $session = oxyfitBookingLoadSession($tx, $instId, $session['id']);
        if ($session['status'] === 'cancelled') {
            throw new OxyfitBookingException('Session is already cancelled.', 409, 'already_cancelled');
        }
        $cnt = $tx->prepare("SELECT id FROM session_bookings WHERE institutionId = ? AND sessionId = ? AND activeMarker = 'active'" . oxyfitBookingForUpdate($tx));
        $cnt->execute([$instId, $session['id']]);
        if (count($cnt->fetchAll(PDO::FETCH_COLUMN)) > 0) {
            throw new OxyfitBookingException('Cancel or move the confirmed bookings before cancelling this session.', 409, 'session_has_bookings');
        }
        $now = gmdate('c');
        $tx->prepare("UPDATE bookable_sessions SET status = 'cancelled', updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([$now, $session['id'], $instId]);
        return oxyfitBookingLoadSession($tx, $instId, $session['id']);
    }) + [];
}

// ---------------------------------------------------------------------------
// Session bookings and capacity
// ---------------------------------------------------------------------------
function oxyfitBookingLoadBooking(PDO $db, string $instId, string $id): array {
    $st = $db->prepare("SELECT * FROM session_bookings WHERE institutionId = ? AND id = ? LIMIT 1");
    $st->execute([$instId, $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new OxyfitBookingException('Booking not found.', 404, 'booking_not_found');
    return $row;
}

function oxyfitBookingAssertOwnBooking(array $user, array $booking): void {
    oxyfitBookingAssertOwnStudent($user, (string)($booking['studentId'] ?? ''), (string)($booking['studentRecordId'] ?? ''));
}

function oxyfitBookingConsumePack(PDO $tx, string $instId, array $student, string $memberPackId, string $bookingId, array $actor, ?string $expectedStudentKey = null): int {
    $st = $tx->prepare("SELECT * FROM member_class_packs WHERE institutionId = ? AND id = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
    $st->execute([$instId, $memberPackId]);
    $pack = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pack) throw new OxyfitBookingException('Class pack not found.', 404, 'pack_not_found');
    $studentKey = oxyfitBookingStudentKey($student);
    $ownerKey = trim((string)($pack['studentId'] ?? ''));
    $expected = $expectedStudentKey ?? $studentKey;
    if ($ownerKey !== $studentKey && $ownerKey !== trim((string)($student['id'] ?? '')) && $ownerKey !== $expected) {
        throw new OxyfitBookingException('403 Forbidden. This class pack belongs to another member.', 403, 'pack_not_owned');
    }
    if (strtolower((string)$pack['status']) !== 'active') {
        throw new OxyfitBookingException('This class pack is not active.', 409, 'pack_inactive');
    }
    $expires = trim((string)($pack['expiresAt'] ?? ''));
    if ($expires !== '') {
        $expTs = strtotime($expires);
        if ($expTs !== false && $expTs < time()) {
            throw new OxyfitBookingException('This class pack has expired.', 409, 'pack_expired');
        }
    }
    $now = gmdate('c');
    $upd = $tx->prepare("UPDATE member_class_packs SET creditsRemaining = creditsRemaining - 1, updatedAt = ? WHERE id = ? AND institutionId = ? AND status = 'active' AND creditsRemaining >= 1");
    $upd->execute([$now, $pack['id'], $instId]);
    if ($upd->rowCount() !== 1) {
        throw new OxyfitBookingException('This class pack has no credits left.', 409, 'insufficient_credits');
    }
    $bal = $tx->prepare("SELECT creditsRemaining FROM member_class_packs WHERE id = ? AND institutionId = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
    $bal->execute([$pack['id'], $instId]);
    $balanceAfter = (int)$bal->fetchColumn();
    $tx->prepare("INSERT INTO class_pack_ledger (id, institutionId, memberPackId, studentId, bookingId, entryType, creditsDelta, balanceAfter, note, actorId, actorName, createdAt) VALUES (?, ?, ?, ?, ?, 'consume', -1, ?, ?, ?, ?, ?)")
        ->execute([generateUuid('cpl'), $instId, $pack['id'], $studentKey, $bookingId, $balanceAfter, 'Consumed 1 credit for session booking.', (string)($actor['id'] ?? ''), oxyfitBookingActorName($actor), $now]);
    return $balanceAfter;
}

function oxyfitBookingRefundPackCredit(PDO $tx, array $booking, array $actor): ?array {
    if ((int)($booking['creditsUsed'] ?? 0) <= 0 || trim((string)($booking['memberPackId'] ?? '')) === '') return null;
    $instId = (string)$booking['institutionId'];
    $st = $tx->prepare("SELECT * FROM member_class_packs WHERE institutionId = ? AND id = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
    $st->execute([$instId, $booking['memberPackId']]);
    $pack = $st->fetch(PDO::FETCH_ASSOC);
    if (!$pack) return null;
    $now = gmdate('c');
    $credits = max(1, (int)$booking['creditsUsed']);
    $tx->prepare("UPDATE member_class_packs SET creditsRemaining = creditsRemaining + ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
        ->execute([$credits, $now, $pack['id'], $instId]);
    $bal = $tx->prepare("SELECT creditsRemaining FROM member_class_packs WHERE id = ? AND institutionId = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
    $bal->execute([$pack['id'], $instId]);
    $balanceAfter = (int)$bal->fetchColumn();
    $tx->prepare("INSERT INTO class_pack_ledger (id, institutionId, memberPackId, studentId, bookingId, entryType, creditsDelta, balanceAfter, note, actorId, actorName, createdAt) VALUES (?, ?, ?, ?, ?, 'refund', ?, ?, ?, ?, ?, ?)")
        ->execute([generateUuid('cpl'), $instId, $pack['id'], (string)($booking['studentId'] ?? ''), (string)$booking['id'], $credits, $balanceAfter, 'Credit returned after booking cancellation.', (string)($actor['id'] ?? ''), oxyfitBookingActorName($actor), $now]);
    return ['memberPackId' => $pack['id'], 'credits' => $credits, 'balanceAfter' => $balanceAfter];
}

function oxyfitBookingPromoteWaitlist(PDO $tx, array $session, string $instId, array $actor): ?array {
    for ($attempt = 0; $attempt < 25; $attempt++) {
        $wst = $tx->prepare("SELECT * FROM booking_waitlist WHERE institutionId = ? AND sessionId = ? AND status = 'waiting' AND activeMarker = 'active' ORDER BY position ASC, createdAt ASC, id ASC LIMIT 1" . oxyfitBookingForUpdate($tx));
        $wst->execute([$instId, $session['id']]);
        $candidate = $wst->fetch(PDO::FETCH_ASSOC);
        if (!$candidate) return null;
        $now = gmdate('c');
        $dup = $tx->prepare("SELECT id FROM session_bookings WHERE institutionId = ? AND sessionId = ? AND studentId = ? AND activeMarker = 'active' LIMIT 1");
        $dup->execute([$instId, $session['id'], $candidate['studentId']]);
        if ($dup->fetchColumn()) {
            $tx->prepare("UPDATE booking_waitlist SET status = 'cancelled', activeMarker = NULL, cancelledAt = ?, cancelReason = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                ->execute([$now, 'Member already has a booking for this session.', $now, $candidate['id'], $instId]);
            continue;
        }
        $upd = $tx->prepare("UPDATE bookable_sessions SET bookedCount = bookedCount + 1, updatedAt = ? WHERE id = ? AND institutionId = ? AND status = 'scheduled' AND bookedCount < capacity");
        $upd->execute([$now, $session['id'], $instId]);
        if ($upd->rowCount() !== 1) return null;

        $bookingId = generateUuid('bkg');
        $creditsUsed = 0;
        $usedPackId = null;
        $packId = trim((string)($candidate['memberPackId'] ?? ''));
        if ($packId !== '') {
            $studentRow = ['studentId' => (string)$candidate['studentId'], 'id' => (string)($candidate['studentRecordId'] ?? '')];
            try {
                oxyfitBookingConsumePack($tx, $instId, $studentRow, $packId, $bookingId, $actor, (string)$candidate['studentId']);
                $creditsUsed = 1;
                $usedPackId = $packId;
            } catch (OxyfitBookingException $e) {
                // The member keeps their place; the booking is created without consuming an unusable pack.
                $creditsUsed = 0;
                $usedPackId = null;
            }
        }
        try {
            $tx->prepare("INSERT INTO session_bookings (id, institutionId, branchId, sessionId, studentId, studentRecordId, studentName, memberUserId, status, activeMarker, source, memberPackId, creditsUsed, notes, bookedBy, bookedByName, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'booked', 'active', 'waitlist', ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$bookingId, $instId, $session['branchId'], $session['id'], $candidate['studentId'], $candidate['studentRecordId'] ?: null, $candidate['studentName'] ?: null, $candidate['memberUserId'] ?: null, $usedPackId, $creditsUsed, 'Promoted from waitlist.', (string)($actor['id'] ?? ''), oxyfitBookingActorName($actor), $now, $now]);
        } catch (PDOException $e) {
            // A concurrent promotion inserted the same member; undo the capacity increment and retry the queue.
            $tx->prepare("UPDATE bookable_sessions SET bookedCount = CASE WHEN bookedCount > 0 THEN bookedCount - 1 ELSE 0 END, updatedAt = ? WHERE id = ? AND institutionId = ?")
                ->execute([$now, $session['id'], $instId]);
            $tx->prepare("UPDATE booking_waitlist SET status = 'cancelled', activeMarker = NULL, cancelledAt = ?, cancelReason = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                ->execute([$now, 'Member already has a booking for this session.', $now, $candidate['id'], $instId]);
            continue;
        }
        $tx->prepare("UPDATE booking_waitlist SET status = 'promoted', activeMarker = NULL, promotedBookingId = ?, notifiedAt = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$bookingId, $now, $now, $candidate['id'], $instId]);
        $booking = oxyfitBookingLoadBooking($tx, $instId, $bookingId);
        return ['booking' => $booking, 'waitlist' => $candidate, 'session' => $session];
    }
    return null;
}

function oxyfitBookingNotifyPromotion(PDO $db, array $promotion): void {
    try {
        $instId = (string)($promotion['session']['institutionId'] ?? 'inst_default');
        $branchId = (string)($promotion['session']['branchId'] ?? 'HQ');
        $studentId = (string)($promotion['waitlist']['studentId'] ?? '');
        $st = $db->prepare("SELECT name, email, phone FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
        $st->execute([$instId, $studentId, (string)($promotion['waitlist']['studentRecordId'] ?? $studentId)]);
        $member = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $name = trim((string)($member['name'] ?? ($promotion['waitlist']['studentName'] ?? 'Member')));
        $email = trim((string)($member['email'] ?? ''));
        $title = (string)($promotion['session']['title'] ?? 'Session');
        dispatchCentralNotification($db, [
            'institutionId' => $instId,
            'branchId' => $branchId,
            'eventCode' => 'booking_waitlist_promoted',
            'recipientType' => 'student',
            'recipientName' => $name,
            'recipientPhone' => trim((string)($member['phone'] ?? '')),
            'recipientEmail' => $email,
            'channel' => 'email',
            'subject' => 'A place opened up: ' . $title,
            'messageText' => "A place opened up in {$title} and your waitlisted booking is now confirmed.",
            'triggeredBy' => 'booking_waitlist',
            'variables' => ['studentName' => $name, 'examDetails' => $title],
        ]);
    } catch (Throwable $e) {
        error_log('[Booking Waitlist Notify] ' . $e->getMessage());
    }
}

function oxyfitBookingBook(PDO $db, array $user, string $sessionId, array $body): array {
    $instId = oxyfitBookingInst($user);
    $student = oxyfitBookingTargetStudent($db, $user, $body, true);
    $memberPackId = trim((string)($body['memberPackId'] ?? ''));
    $notes = oxyfitSafeText($body['notes'] ?? '', 1000);
    $isMember = oxyfitBookingIsMember($user);
    $source = $isMember ? 'member' : 'staff';
    $booking = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $sessionId, $student, $memberPackId, $notes, $isMember, $source, $body) {
        $session = oxyfitBookingLoadSession($tx, $instId, $sessionId);
        oxyfitBookingBranchAssert($tx, $user, $session['branchId']);
        if ($session['status'] !== 'scheduled') {
            throw new OxyfitBookingException('This session is not open for booking.', 409, 'session_unavailable');
        }
        $studentKey = oxyfitBookingStudentKey($student);
        $dup = $tx->prepare("SELECT id FROM session_bookings WHERE institutionId = ? AND sessionId = ? AND studentId = ? AND activeMarker = 'active' LIMIT 1");
        $dup->execute([$instId, $session['id'], $studentKey]);
        if ($dup->fetchColumn()) {
            throw new OxyfitBookingException('This member already has an active booking for this session.', 409, 'already_booked');
        }
        $now = gmdate('c');
        $upd = $tx->prepare("UPDATE bookable_sessions SET bookedCount = bookedCount + 1, updatedAt = ? WHERE id = ? AND institutionId = ? AND status = 'scheduled' AND bookedCount < capacity");
        $upd->execute([$now, $session['id'], $instId]);
        if ($upd->rowCount() !== 1) {
            $cur = oxyfitBookingLoadSession($tx, $instId, $session['id']);
            if ($cur['status'] !== 'scheduled') throw new OxyfitBookingException('This session is not open for booking.', 409, 'session_unavailable');
            throw new OxyfitBookingException('This session is full.', 409, 'session_full', ['sessionId' => $cur['id'], 'capacity' => (int)$cur['capacity'], 'bookedCount' => (int)$cur['bookedCount']]);
        }
        $bookingId = generateUuid('bkg');
        $creditsUsed = 0;
        $usedPackId = null;
        if ($memberPackId !== '') {
            oxyfitBookingConsumePack($tx, $instId, $student, $memberPackId, $bookingId, $user);
            $creditsUsed = 1;
            $usedPackId = $memberPackId;
        }
        try {
            $tx->prepare("INSERT INTO session_bookings (id, institutionId, branchId, sessionId, studentId, studentRecordId, studentName, memberUserId, status, activeMarker, source, memberPackId, creditsUsed, notes, bookedBy, bookedByName, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'booked', 'active', ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$bookingId, $instId, $session['branchId'], $session['id'], $studentKey, $student['id'] ?? null, $student['name'] ?? null, $isMember ? ($user['id'] ?? null) : null, $source, $usedPackId, $creditsUsed, $notes ?: null, (string)($user['id'] ?? ''), oxyfitBookingActorName($user), $now, $now]);
        } catch (PDOException $e) {
            if (preg_match('/unique|duplicate/i', $e->getMessage())) {
                throw new OxyfitBookingException('This member already has an active booking for this session.', 409, 'already_booked');
            }
            throw $e;
        }
        return oxyfitBookingLoadBooking($tx, $instId, $bookingId);
    });
    logAudit('booking', 'session_booked', 'session_booking', $booking['id'], "Booked {$booking['studentName']} into session {$booking['sessionId']}.", ['after' => ['sessionId' => $booking['sessionId'], 'studentId' => $booking['studentId'], 'creditsUsed' => (int)$booking['creditsUsed']]], $user, $instId, $booking['branchId'] ?? null);
    return $booking;
}

function oxyfitBookingList(PDO $db, array $user, array $f): array {
    $instId = oxyfitBookingInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    [$branchSql, $branchParams] = oxyfitBookingBranchFilter($db, $user, $f['branchId'] ?? '', 'branchId');
    if ($branchSql !== '') { $where[] = $branchSql; $params = array_merge($params, $branchParams); }
    if (oxyfitBookingIsMember($user)) {
        $self = oxyfitBookingLinkedStudent($db, $user);
        $where[] = '(studentId = ? OR studentRecordId = ?)';
        $params[] = oxyfitBookingStudentKey($self);
        $params[] = (string)$self['id'];
    }
    if (!empty($f['sessionId'])) { $where[] = 'sessionId = ?'; $params[] = (string)$f['sessionId']; }
    if (!empty($f['status'])) { $where[] = 'status = ?'; $params[] = strtolower((string)$f['status']); }
    $limit = max(1, min(200, (int)($f['limit'] ?? 100)));
    $page = max(1, (int)($f['page'] ?? 1));
    $w = implode(' AND ', $where);
    $cnt = $db->prepare("SELECT COUNT(*) FROM session_bookings WHERE {$w}");
    $cnt->execute($params);
    $st = $db->prepare("SELECT * FROM session_bookings WHERE {$w} ORDER BY createdAt DESC LIMIT {$limit} OFFSET " . (($page - 1) * $limit));
    $st->execute($params);
    return ['bookings' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$cnt->fetchColumn(), 'page' => $page, 'limit' => $limit];
}

function oxyfitBookingCancel(PDO $db, array $user, string $bookingId, string $reason = ''): array {
    $instId = oxyfitBookingInst($user);
    $reason = oxyfitSafeText($reason, 500);
    $result = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $bookingId, $reason) {
        $booking = oxyfitBookingLoadBooking($tx, $instId, $bookingId);
        oxyfitBookingBranchAssert($tx, $user, $booking['branchId']);
        oxyfitBookingAssertOwnBooking($user, $booking);
        if ($booking['status'] === 'cancelled' || $booking['activeMarker'] !== 'active') {
            throw new OxyfitBookingException('Booking is already cancelled.', 409, 'already_cancelled');
        }
        $now = gmdate('c');
        $upd = $tx->prepare("UPDATE session_bookings SET status = 'cancelled', activeMarker = NULL, cancelledAt = ?, cancelledBy = ?, cancelReason = ?, updatedAt = ? WHERE id = ? AND institutionId = ? AND activeMarker = 'active'");
        $upd->execute([$now, (string)($user['id'] ?? ''), $reason ?: null, $now, $booking['id'], $instId]);
        if ($upd->rowCount() !== 1) {
            throw new OxyfitBookingException('Booking is already cancelled.', 409, 'already_cancelled');
        }
        $tx->prepare("UPDATE bookable_sessions SET bookedCount = CASE WHEN bookedCount > 0 THEN bookedCount - 1 ELSE 0 END, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$now, $booking['sessionId'], $instId]);
        $refund = oxyfitBookingRefundPackCredit($tx, $booking, $user);
        $session = oxyfitBookingLoadSession($tx, $instId, $booking['sessionId']);
        $promotion = oxyfitBookingPromoteWaitlist($tx, $session, $instId, $user);
        return ['booking' => oxyfitBookingLoadBooking($tx, $instId, $booking['id']), 'refund' => $refund, 'promotion' => $promotion];
    });
    $cancelled = $result['booking'];
    logAudit('booking', 'booking_cancelled', 'session_booking', $cancelled['id'], "Cancelled booking {$cancelled['id']} for {$cancelled['studentName']}.", ['after' => ['status' => 'cancelled', 'reason' => $reason, 'packRefund' => $result['refund']]], $user, $instId, $cancelled['branchId'] ?? null);
    if (!empty($result['promotion'])) {
        $promoted = $result['promotion']['booking'];
        logAudit('booking', 'waitlist_promoted', 'session_booking', $promoted['id'], "Promoted {$promoted['studentName']} from the waitlist into session {$promoted['sessionId']}.", ['after' => ['waitlistId' => $result['promotion']['waitlist']['id'] ?? null]], $user, $instId, $promoted['branchId'] ?? null);
        oxyfitBookingNotifyPromotion($db, $result['promotion']);
    }
    return $result;
}

// ---------------------------------------------------------------------------
// Waitlist
// ---------------------------------------------------------------------------
function oxyfitBookingWaitlistList(PDO $db, array $user, array $f): array {
    $instId = oxyfitBookingInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    [$branchSql, $branchParams] = oxyfitBookingBranchFilter($db, $user, $f['branchId'] ?? '', 'branchId');
    if ($branchSql !== '') { $where[] = $branchSql; $params = array_merge($params, $branchParams); }
    if (oxyfitBookingIsMember($user)) {
        $self = oxyfitBookingLinkedStudent($db, $user);
        $where[] = '(studentId = ? OR studentRecordId = ?)';
        $params[] = oxyfitBookingStudentKey($self);
        $params[] = (string)$self['id'];
    }
    if (!empty($f['sessionId'])) { $where[] = 'sessionId = ?'; $params[] = (string)$f['sessionId']; }
    if (!empty($f['status'])) { $where[] = 'status = ?'; $params[] = strtolower((string)$f['status']); }
    $limit = max(1, min(200, (int)($f['limit'] ?? 100)));
    $w = implode(' AND ', $where);
    $st = $db->prepare("SELECT * FROM booking_waitlist WHERE {$w} ORDER BY sessionId ASC, position ASC, createdAt ASC LIMIT {$limit}");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['waitlist' => $rows, 'total' => count($rows)];
}

function oxyfitBookingWaitlistJoin(PDO $db, array $user, array $body): array {
    $instId = oxyfitBookingInst($user);
    $sessionId = trim((string)($body['sessionId'] ?? ''));
    if ($sessionId === '') throw new InvalidArgumentException('Choose a session.');
    $student = oxyfitBookingTargetStudent($db, $user, $body, true);
    $memberPackId = trim((string)($body['memberPackId'] ?? ''));
    $notes = oxyfitSafeText($body['notes'] ?? '', 500);
    $isMember = oxyfitBookingIsMember($user);
    $row = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $sessionId, $student, $memberPackId, $notes, $isMember) {
        $session = oxyfitBookingLoadSession($tx, $instId, $sessionId);
        oxyfitBookingBranchAssert($tx, $user, $session['branchId']);
        if ($session['status'] !== 'scheduled') {
            throw new OxyfitBookingException('This session is not open for bookings.', 409, 'session_unavailable');
        }
        $studentKey = oxyfitBookingStudentKey($student);
        $dup = $tx->prepare("SELECT id FROM session_bookings WHERE institutionId = ? AND sessionId = ? AND studentId = ? AND activeMarker = 'active' LIMIT 1");
        $dup->execute([$instId, $session['id'], $studentKey]);
        if ($dup->fetchColumn()) {
            throw new OxyfitBookingException('This member already has an active booking for this session.', 409, 'already_booked');
        }
        $wd = $tx->prepare("SELECT id FROM booking_waitlist WHERE institutionId = ? AND sessionId = ? AND studentId = ? AND activeMarker = 'active' LIMIT 1");
        $wd->execute([$instId, $session['id'], $studentKey]);
        if ($wd->fetchColumn()) {
            throw new OxyfitBookingException('This member is already on the waitlist for this session.', 409, 'already_waitlisted');
        }
        if ((int)$session['bookedCount'] < (int)$session['capacity']) {
            throw new OxyfitBookingException('This session still has places available; book directly instead.', 409, 'session_available');
        }
        if ($memberPackId !== '') {
            $ps = $tx->prepare("SELECT id, studentId FROM member_class_packs WHERE institutionId = ? AND id = ? AND status = 'active' LIMIT 1");
            $ps->execute([$instId, $memberPackId]);
            $pack = $ps->fetch(PDO::FETCH_ASSOC);
            if (!$pack) throw new InvalidArgumentException('Class pack not found.');
            if ((string)$pack['studentId'] !== $studentKey && (string)$pack['studentId'] !== (string)($student['id'] ?? '')) {
                throw new OxyfitBookingException('403 Forbidden. This class pack belongs to another member.', 403, 'pack_not_owned');
            }
        }
        oxyfitBookingLockRow($tx, 'bookable_sessions', $session['id'], $instId);
        $pos = $tx->prepare("SELECT position FROM booking_waitlist WHERE institutionId = ? AND sessionId = ? AND status = 'waiting'" . oxyfitBookingForUpdate($tx));
        $pos->execute([$instId, $session['id']]);
        $position = 1;
        foreach ($pos->fetchAll(PDO::FETCH_COLUMN) as $queuedPosition) {
            $position = max($position, (int)$queuedPosition + 1);
        }
        $now = gmdate('c');
        $id = generateUuid('wl');
        try {
            $tx->prepare("INSERT INTO booking_waitlist (id, institutionId, branchId, sessionId, studentId, studentRecordId, studentName, memberUserId, position, status, activeMarker, memberPackId, notes, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'waiting', 'active', ?, ?, ?, ?, ?)")
                ->execute([$id, $instId, $session['branchId'], $session['id'], $studentKey, $student['id'] ?? null, $student['name'] ?? null, $isMember ? ($user['id'] ?? null) : null, $position, $memberPackId ?: null, $notes ?: null, (string)($user['id'] ?? ''), $now, $now]);
        } catch (PDOException $e) {
            if (preg_match('/unique|duplicate/i', $e->getMessage())) {
                throw new OxyfitBookingException('This member is already on the waitlist for this session.', 409, 'already_waitlisted');
            }
            throw $e;
        }
        $st = $tx->prepare("SELECT * FROM booking_waitlist WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$id, $instId]);
        return $st->fetch(PDO::FETCH_ASSOC);
    });
    logAudit('booking', 'waitlist_joined', 'booking_waitlist', $row['id'], "Added {$row['studentName']} to the waitlist for session {$row['sessionId']}.", ['after' => ['position' => (int)$row['position']]], $user, $instId, $row['branchId'] ?? null);
    return $row;
}

function oxyfitBookingWaitlistCancel(PDO $db, array $user, string $id, string $reason = ''): array {
    $instId = oxyfitBookingInst($user);
    $reason = oxyfitSafeText($reason, 500);
    $row = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $id, $reason) {
        $st = $tx->prepare("SELECT * FROM booking_waitlist WHERE institutionId = ? AND id = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
        $st->execute([$instId, $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new OxyfitBookingException('Waitlist entry not found.', 404, 'waitlist_not_found');
        oxyfitBookingBranchAssert($tx, $user, $row['branchId']);
        oxyfitBookingAssertOwnStudent($user, (string)$row['studentId'], (string)($row['studentRecordId'] ?? ''));
        if ($row['status'] !== 'waiting' || $row['activeMarker'] !== 'active') {
            throw new OxyfitBookingException('Waitlist entry is no longer waiting.', 409, 'waitlist_resolved');
        }
        $now = gmdate('c');
        $tx->prepare("UPDATE booking_waitlist SET status = 'cancelled', activeMarker = NULL, cancelledAt = ?, cancelReason = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$now, $reason ?: null, $now, $row['id'], $instId]);
        $row['status'] = 'cancelled';
        $row['activeMarker'] = null;
        $row['cancelledAt'] = $now;
        return $row;
    });
    logAudit('booking', 'waitlist_cancelled', 'booking_waitlist', $row['id'], "Removed {$row['studentName']} from the waitlist.", ['after' => ['status' => 'cancelled']], $user, $instId, $row['branchId'] ?? null);
    return $row;
}

// ---------------------------------------------------------------------------
// Class packs
// ---------------------------------------------------------------------------
function oxyfitBookingLoadPack(PDO $db, string $instId, string $id): array {
    $st = $db->prepare("SELECT * FROM class_packs WHERE institutionId = ? AND id = ? LIMIT 1");
    $st->execute([$instId, $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new OxyfitBookingException('Class pack not found.', 404, 'pack_not_found');
    return $row;
}

function oxyfitBookingPackList(PDO $db, array $user, array $f): array {
    $instId = oxyfitBookingInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    [$branchSql, $branchParams] = oxyfitBookingBranchFilter($db, $user, $f['branchId'] ?? '', 'branchId');
    if ($branchSql !== '') { $where[] = $branchSql; $params = array_merge($params, $branchParams); }
    if (!empty($f['status'])) { $where[] = 'status = ?'; $params[] = strtolower((string)$f['status']); }
    $w = implode(' AND ', $where);
    $st = $db->prepare("SELECT * FROM class_packs WHERE {$w} ORDER BY createdAt DESC");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['packs' => $rows, 'total' => count($rows)];
}

function oxyfitBookingPackSave(PDO $db, array $user, array $body): array {
    $instId = oxyfitBookingInst($user);
    $id = trim((string)($body['id'] ?? ''));
    $existing = $id !== '' ? oxyfitBookingLoadPack($db, $instId, $id) : null;
    if ($existing) oxyfitBookingBranchAssert($db, $user, $existing['branchId']);
    $branch = oxyfitBookingBranch($db, $user, $body['branchId'] ?? ($existing['branchId'] ?? ''));
    $name = oxyfitSafeText($body['name'] ?? ($existing['name'] ?? ''), 180);
    if ($name === '') throw new InvalidArgumentException('Pack name is required.');
    $description = oxyfitSafeText($body['description'] ?? ($existing['description'] ?? ''), 2000);
    $credits = (int)($body['credits'] ?? ($existing['credits'] ?? 1));
    if ($credits < 1 || $credits > 10000) throw new InvalidArgumentException('Credits must be between 1 and 10000.');
    $price = oxyfitBookingMoney($body['price'] ?? ($existing['price'] ?? 0), 'Price');
    $validityDays = (int)($body['validityDays'] ?? ($existing['validityDays'] ?? 90));
    if ($validityDays < 1 || $validityDays > 3650) throw new InvalidArgumentException('Validity must be between 1 and 3650 days.');
    $status = strtolower(trim((string)($body['status'] ?? ($existing['status'] ?? 'active'))));
    if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';
    $now = gmdate('c');
    if ($existing) {
        $db->prepare("UPDATE class_packs SET branchId = ?, name = ?, description = ?, credits = ?, price = ?, validityDays = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$branch, $name, $description ?: null, $credits, $price, $validityDays, $status, $now, $existing['id'], $instId]);
        $row = oxyfitBookingLoadPack($db, $instId, $existing['id']);
        logAudit('booking', 'pack_updated', 'class_pack', $existing['id'], "Updated class pack {$name}.", ['after' => array_intersect_key($row, array_flip(['name', 'credits', 'price', 'validityDays', 'status']))], $user, $instId, $branch);
        return $row;
    }
    $newId = generateUuid('pk');
    $db->prepare("INSERT INTO class_packs (id, institutionId, branchId, name, description, credits, price, validityDays, status, createdBy, createdByName, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$newId, $instId, $branch, $name, $description ?: null, $credits, $price, $validityDays, $status, $user['id'] ?? null, oxyfitBookingActorName($user), $now, $now]);
    $row = oxyfitBookingLoadPack($db, $instId, $newId);
    logAudit('booking', 'pack_created', 'class_pack', $newId, "Created class pack {$name} ({$credits} credits).", ['after' => array_intersect_key($row, array_flip(['name', 'credits', 'price', 'validityDays', 'status']))], $user, $instId, $branch);
    return $row;
}

function oxyfitBookingMemberPackList(PDO $db, array $user, array $f): array {
    $instId = oxyfitBookingInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    [$branchSql, $branchParams] = oxyfitBookingBranchFilter($db, $user, $f['branchId'] ?? '', 'branchId');
    if ($branchSql !== '') { $where[] = $branchSql; $params = array_merge($params, $branchParams); }
    if (oxyfitBookingIsMember($user)) {
        $self = oxyfitBookingLinkedStudent($db, $user);
        $where[] = '(studentId = ? OR studentRecordId = ?)';
        $params[] = oxyfitBookingStudentKey($self);
        $params[] = (string)$self['id'];
    } elseif (!empty($f['studentId'])) {
        $st = oxyfitBookingStudent($db, $instId, (string)$f['studentId']);
        $where[] = '(studentId = ? OR studentRecordId = ?)';
        $params[] = oxyfitBookingStudentKey($st);
        $params[] = (string)$st['id'];
    }
    if (!empty($f['status'])) { $where[] = 'status = ?'; $params[] = strtolower((string)$f['status']); }
    $w = implode(' AND ', $where);
    $st = $db->prepare("SELECT * FROM member_class_packs WHERE {$w} ORDER BY createdAt DESC");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['memberPacks' => $rows, 'total' => count($rows)];
}

function oxyfitBookingPackSell(PDO $db, array $user, string $packId, array $body): array {
    $instId = oxyfitBookingInst($user);
    $student = oxyfitBookingStudent($db, $instId, (string)($body['studentId'] ?? ''), true);
    $sourceRef = oxyfitSafeText($body['sourceRef'] ?? '', 120);
    $memberPack = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $packId, $student, $sourceRef) {
        $pack = oxyfitBookingLoadPack($tx, $instId, $packId);
        oxyfitBookingBranchAssert($tx, $user, $pack['branchId']);
        if (strtolower((string)$pack['status']) !== 'active') {
            throw new OxyfitBookingException('This class pack is not on sale.', 409, 'pack_inactive');
        }
        $now = gmdate('c');
        $expiresAt = gmdate('c', time() + max(1, (int)$pack['validityDays']) * 86400);
        $id = generateUuid('mpk');
        $credits = max(1, (int)$pack['credits']);
        $tx->prepare("INSERT INTO member_class_packs (id, institutionId, branchId, packId, packName, studentId, studentRecordId, studentName, creditsTotal, creditsRemaining, pricePaid, purchasedAt, expiresAt, status, sourceRef, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?)")
            ->execute([$id, $instId, $pack['branchId'], $pack['id'], $pack['name'], oxyfitBookingStudentKey($student), $student['id'] ?? null, $student['name'] ?? null, $credits, $credits, (float)$pack['price'], $now, $expiresAt, $sourceRef ?: null, (string)($user['id'] ?? ''), $now, $now]);
        $tx->prepare("INSERT INTO class_pack_ledger (id, institutionId, memberPackId, studentId, bookingId, entryType, creditsDelta, balanceAfter, note, actorId, actorName, createdAt) VALUES (?, ?, ?, ?, NULL, 'purchase', ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('cpl'), $instId, $id, oxyfitBookingStudentKey($student), $credits, $credits, "Purchased {$pack['name']}.", (string)($user['id'] ?? ''), oxyfitBookingActorName($user), $now]);
        $st = $tx->prepare("SELECT * FROM member_class_packs WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$id, $instId]);
        return $st->fetch(PDO::FETCH_ASSOC);
    });
    logAudit('booking', 'pack_sold', 'member_class_pack', $memberPack['id'], "Sold class pack {$memberPack['packName']} to {$memberPack['studentName']} ({$memberPack['creditsTotal']} credits).", ['after' => ['packId' => $memberPack['packId'], 'credits' => (int)$memberPack['creditsTotal'], 'pricePaid' => (float)$memberPack['pricePaid']]], $user, $instId, $memberPack['branchId'] ?? null);
    return $memberPack;
}

function oxyfitBookingMemberPackRefund(PDO $db, array $user, string $memberPackId, array $body): array {
    $instId = oxyfitBookingInst($user);
    $reason = oxyfitSafeText($body['reason'] ?? '', 500);
    $result = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $memberPackId, $body, $reason) {
        $st = $tx->prepare("SELECT * FROM member_class_packs WHERE institutionId = ? AND id = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
        $st->execute([$instId, $memberPackId]);
        $pack = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pack) throw new OxyfitBookingException('Member class pack not found.', 404, 'member_pack_not_found');
        oxyfitBookingBranchAssert($tx, $user, $pack['branchId']);
        if (strtolower((string)$pack['status']) === 'refunded') {
            throw new OxyfitBookingException('This class pack has already been refunded.', 409, 'already_refunded');
        }
        $remaining = (int)$pack['creditsRemaining'];
        if ($remaining <= 0) {
            throw new OxyfitBookingException('This class pack has no remaining credits to refund.', 409, 'no_credits_to_refund');
        }
        $requested = $body['credits'] ?? null;
        if ($requested !== null && $requested !== '') {
            if (!is_numeric($requested) || (int)$requested != $requested) throw new InvalidArgumentException('Refund credits must be a whole number.');
            $refundCredits = (int)$requested;
            if ($refundCredits < 1 || $refundCredits > $remaining) throw new InvalidArgumentException("Refund credits must be between 1 and {$remaining}.");
        } else {
            $refundCredits = $remaining;
        }
        $newRemaining = $remaining - $refundCredits;
        $newStatus = $newRemaining > 0 ? 'active' : 'refunded';
        $total = max(1, (int)$pack['creditsTotal']);
        $refundAmount = round((float)$pack['pricePaid'] * $refundCredits / $total, 2);
        $now = gmdate('c');
        $tx->prepare("UPDATE member_class_packs SET creditsRemaining = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$newRemaining, $newStatus, $now, $pack['id'], $instId]);
        $tx->prepare("INSERT INTO class_pack_ledger (id, institutionId, memberPackId, studentId, bookingId, entryType, creditsDelta, balanceAfter, note, actorId, actorName, createdAt) VALUES (?, ?, ?, ?, NULL, 'refund', ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('cpl'), $instId, $pack['id'], (string)$pack['studentId'], -$refundCredits, $newRemaining, trim("Refunded {$refundCredits} credit(s), amount " . number_format($refundAmount, 2, '.', '') . ($reason !== '' ? " ({$reason})" : '')), (string)($user['id'] ?? ''), oxyfitBookingActorName($user), $now]);
        $st2 = $tx->prepare("SELECT * FROM member_class_packs WHERE id = ? AND institutionId = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
        $st2->execute([$pack['id'], $instId]);
        return ['memberPack' => $st2->fetch(PDO::FETCH_ASSOC), 'refundCredits' => $refundCredits, 'refundAmount' => $refundAmount];
    });
    logAudit('booking', 'member_pack_refunded', 'member_class_pack', $memberPackId, "Refunded {$result['refundCredits']} credit(s) from member pack {$memberPackId} (amount {$result['refundAmount']}).", ['after' => ['refundCredits' => $result['refundCredits'], 'refundAmount' => $result['refundAmount'], 'status' => $result['memberPack']['status'] ?? '']], $user, $instId, $result['memberPack']['branchId'] ?? null);
    return $result;
}

// ---------------------------------------------------------------------------
// Bookable resources
// ---------------------------------------------------------------------------
function oxyfitBookingLoadResource(PDO $db, string $instId, string $id): array {
    $st = $db->prepare("SELECT * FROM booking_resources WHERE institutionId = ? AND id = ? LIMIT 1");
    $st->execute([$instId, $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new OxyfitBookingException('Resource not found.', 404, 'resource_not_found');
    return $row;
}

function oxyfitBookingResourceList(PDO $db, array $user, array $f): array {
    $instId = oxyfitBookingInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    [$branchSql, $branchParams] = oxyfitBookingBranchFilter($db, $user, $f['branchId'] ?? '', 'branchId');
    if ($branchSql !== '') { $where[] = $branchSql; $params = array_merge($params, $branchParams); }
    if (!empty($f['status'])) { $where[] = 'status = ?'; $params[] = strtolower((string)$f['status']); }
    if (!empty($f['resourceType'])) { $where[] = 'resourceType = ?'; $params[] = strtolower((string)$f['resourceType']); }
    $w = implode(' AND ', $where);
    $st = $db->prepare("SELECT * FROM booking_resources WHERE {$w} ORDER BY name ASC");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['resources' => $rows, 'total' => count($rows)];
}

function oxyfitBookingResourceSave(PDO $db, array $user, array $body): array {
    $instId = oxyfitBookingInst($user);
    $id = trim((string)($body['id'] ?? ''));
    $existing = $id !== '' ? oxyfitBookingLoadResource($db, $instId, $id) : null;
    if ($existing) oxyfitBookingBranchAssert($db, $user, $existing['branchId']);
    $branch = oxyfitBookingBranch($db, $user, $body['branchId'] ?? ($existing['branchId'] ?? ''));
    $name = oxyfitSafeText($body['name'] ?? ($existing['name'] ?? ''), 180);
    if ($name === '') throw new InvalidArgumentException('Resource name is required.');
    $type = strtolower(trim((string)($body['resourceType'] ?? ($existing['resourceType'] ?? 'other'))));
    if (!in_array($type, OXYFIT_BOOKING_RESOURCE_TYPES, true)) throw new InvalidArgumentException('Choose a valid resource type.');
    $rate = oxyfitBookingMoney($body['hourlyRate'] ?? ($existing['hourlyRate'] ?? 0), 'Hourly rate');
    $status = strtolower(trim((string)($body['status'] ?? ($existing['status'] ?? 'active'))));
    if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';
    $description = oxyfitSafeText($body['description'] ?? ($existing['description'] ?? ''), 1000);
    $now = gmdate('c');
    if ($existing) {
        $db->prepare("UPDATE booking_resources SET branchId = ?, name = ?, resourceType = ?, description = ?, hourlyRate = ?, status = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$branch, $name, $type, $description ?: null, $rate, $status, $now, $existing['id'], $instId]);
        $row = oxyfitBookingLoadResource($db, $instId, $existing['id']);
        logAudit('booking', 'resource_updated', 'booking_resource', $existing['id'], "Updated bookable resource {$name}.", ['after' => array_intersect_key($row, array_flip(['name', 'resourceType', 'hourlyRate', 'status']))], $user, $instId, $branch);
        return $row;
    }
    $newId = generateUuid('res');
    $db->prepare("INSERT INTO booking_resources (id, institutionId, branchId, name, resourceType, description, hourlyRate, status, createdBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$newId, $instId, $branch, $name, $type, $description ?: null, $rate, $status, $user['id'] ?? null, $now, $now]);
    $row = oxyfitBookingLoadResource($db, $instId, $newId);
    logAudit('booking', 'resource_created', 'booking_resource', $newId, "Created bookable resource {$name} at {$branch}.", ['after' => array_intersect_key($row, array_flip(['name', 'resourceType', 'hourlyRate', 'status']))], $user, $instId, $branch);
    return $row;
}

function oxyfitBookingResourceDelete(PDO $db, array $user, string $id): array {
    $instId = oxyfitBookingInst($user);
    $row = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $id) {
        $res = oxyfitBookingLoadResource($tx, $instId, $id);
        oxyfitBookingBranchAssert($tx, $user, $res['branchId']);
        oxyfitBookingLockRow($tx, 'booking_resources', $res['id'], $instId);
        $cnt = $tx->prepare("SELECT id FROM resource_bookings WHERE institutionId = ? AND resourceId = ? AND status = 'booked' AND endsAt > ?" . oxyfitBookingForUpdate($tx));
        $cnt->execute([$instId, $res['id'], gmdate('c')]);
        if (count($cnt->fetchAll(PDO::FETCH_COLUMN)) > 0) {
            throw new OxyfitBookingException('Cancel the upcoming bookings before retiring this resource.', 409, 'resource_has_bookings');
        }
        $tx->prepare("UPDATE booking_resources SET status = 'inactive', updatedAt = ? WHERE id = ? AND institutionId = ?")->execute([gmdate('c'), $res['id'], $instId]);
        return oxyfitBookingLoadResource($tx, $instId, $res['id']);
    });
    logAudit('booking', 'resource_retired', 'booking_resource', $row['id'], "Retired bookable resource {$row['name']}.", ['after' => ['status' => 'inactive']], $user, $instId, $row['branchId'] ?? null);
    return $row;
}

function oxyfitBookingResourceBookings(PDO $db, array $user, array $f): array {
    $instId = oxyfitBookingInst($user);
    $where = ['institutionId = ?'];
    $params = [$instId];
    [$branchSql, $branchParams] = oxyfitBookingBranchFilter($db, $user, $f['branchId'] ?? '', 'branchId');
    if ($branchSql !== '') { $where[] = $branchSql; $params = array_merge($params, $branchParams); }
    if (oxyfitBookingIsMember($user)) {
        $self = oxyfitBookingLinkedStudent($db, $user);
        $where[] = '(studentId = ? OR studentRecordId = ?)';
        $params[] = oxyfitBookingStudentKey($self);
        $params[] = (string)$self['id'];
    }
    if (!empty($f['resourceId'])) { $where[] = 'resourceId = ?'; $params[] = (string)$f['resourceId']; }
    if (!empty($f['status'])) { $where[] = 'status = ?'; $params[] = strtolower((string)$f['status']); }
    $w = implode(' AND ', $where);
    $st = $db->prepare("SELECT * FROM resource_bookings WHERE {$w} ORDER BY startsAt ASC, createdAt DESC LIMIT 200");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['resourceBookings' => $rows, 'total' => count($rows)];
}

function oxyfitBookingResourceBook(PDO $db, array $user, array $body): array {
    $instId = oxyfitBookingInst($user);
    $resourceId = trim((string)($body['resourceId'] ?? ''));
    if ($resourceId === '') throw new InvalidArgumentException('Choose a resource.');
    $startsAt = oxyfitBookingDateTime($body['startsAt'] ?? '', 'Start');
    $endsAt = oxyfitBookingDateTime($body['endsAt'] ?? '', 'End');
    oxyfitBookingAssertRange($startsAt, $endsAt, 'Resource booking');
    $student = oxyfitBookingTargetStudent($db, $user, $body, oxyfitBookingIsMember($user));
    $studentName = oxyfitSafeText($body['studentName'] ?? ($student['name'] ?? ''), 180);
    $notes = oxyfitSafeText($body['notes'] ?? '', 1000);
    $isMember = oxyfitBookingIsMember($user);
    $booking = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $resourceId, $startsAt, $endsAt, $student, $studentName, $notes, $isMember) {
        if (oxyfitBookingDriver($tx) === 'mysql') {
            $st = $tx->prepare("SELECT id FROM booking_resources WHERE institutionId = ? AND id = ? LIMIT 1 FOR UPDATE");
            $st->execute([$instId, $resourceId]);
            $found = $st->fetchColumn();
            if (!$found) throw new OxyfitBookingException('Resource not found.', 404, 'resource_not_found');
        } else {
            // No-op write acquires the SQLite write lock for the overlap check below.
            $tx->prepare("UPDATE booking_resources SET updatedAt = updatedAt WHERE institutionId = ? AND id = ?")->execute([$instId, $resourceId]);
        }
        $res = oxyfitBookingLoadResource($tx, $instId, $resourceId);
        oxyfitBookingBranchAssert($tx, $user, $res['branchId']);
        if (strtolower((string)$res['status']) !== 'active') {
            throw new OxyfitBookingException('This resource is not available for booking.', 409, 'resource_unavailable');
        }
        $conflict = $tx->prepare("SELECT id FROM resource_bookings WHERE institutionId = ? AND resourceId = ? AND status = 'booked' AND startsAt < ? AND endsAt > ? LIMIT 1");
        $conflict->execute([$instId, $res['id'], $endsAt, $startsAt]);
        $conflictId = $conflict->fetchColumn();
        if ($conflictId) {
            throw new OxyfitBookingException('This resource is already booked for the requested time.', 409, 'resource_conflict', ['conflictingBookingId' => $conflictId]);
        }
        $hours = max(0.0, (strtotime($endsAt) - strtotime($startsAt)) / 3600);
        $quoted = round((float)$res['hourlyRate'] * $hours, 2);
        $now = gmdate('c');
        $id = generateUuid('rkb');
        $tx->prepare("INSERT INTO resource_bookings (id, institutionId, branchId, resourceId, studentId, studentRecordId, studentName, memberUserId, startsAt, endsAt, status, quotedAmount, notes, createdBy, createdByName, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'booked', ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $instId, $res['branchId'], $res['id'], $student ? oxyfitBookingStudentKey($student) : null, $student['id'] ?? null, $studentName ?: null, $isMember ? ($user['id'] ?? null) : null, $startsAt, $endsAt, $quoted, $notes ?: null, (string)($user['id'] ?? ''), oxyfitBookingActorName($user), $now, $now]);
        $st2 = $tx->prepare("SELECT * FROM resource_bookings WHERE id = ? AND institutionId = ? LIMIT 1");
        $st2->execute([$id, $instId]);
        return $st2->fetch(PDO::FETCH_ASSOC);
    });
    logAudit('booking', 'resource_booked', 'resource_booking', $booking['id'], "Booked resource {$booking['resourceId']} for {$booking['startsAt']} to {$booking['endsAt']}.", ['after' => ['resourceId' => $booking['resourceId'], 'quotedAmount' => (float)$booking['quotedAmount']]], $user, $instId, $booking['branchId'] ?? null);
    return $booking;
}

function oxyfitBookingResourceCancel(PDO $db, array $user, string $id, string $reason = ''): array {
    $instId = oxyfitBookingInst($user);
    $reason = oxyfitSafeText($reason, 500);
    $row = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $id, $reason) {
        $st = $tx->prepare("SELECT * FROM resource_bookings WHERE institutionId = ? AND id = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
        $st->execute([$instId, $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new OxyfitBookingException('Resource booking not found.', 404, 'resource_booking_not_found');
        oxyfitBookingBranchAssert($tx, $user, $row['branchId']);
        oxyfitBookingAssertOwnStudent($user, (string)($row['studentId'] ?? ''), (string)($row['studentRecordId'] ?? ''));
        if ($row['status'] !== 'booked') throw new OxyfitBookingException('Resource booking is already cancelled.', 409, 'already_cancelled');
        $now = gmdate('c');
        $tx->prepare("UPDATE resource_bookings SET status = 'cancelled', cancelledAt = ?, cancelledBy = ?, cancelReason = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$now, (string)($user['id'] ?? ''), $reason ?: null, $now, $row['id'], $instId]);
        $st2 = $tx->prepare("SELECT * FROM resource_bookings WHERE id = ? AND institutionId = ? LIMIT 1");
        $st2->execute([$row['id'], $instId]);
        return $st2->fetch(PDO::FETCH_ASSOC);
    });
    logAudit('booking', 'resource_booking_cancelled', 'resource_booking', $row['id'], "Cancelled resource booking {$row['id']}.", ['after' => ['status' => 'cancelled', 'reason' => $reason]], $user, $instId, $row['branchId'] ?? null);
    return $row;
}

// ---------------------------------------------------------------------------
// Coaching batches (training_batches + batch_members)
// ---------------------------------------------------------------------------
function oxyfitBookingLoadBatch(PDO $db, string $instId, string $id): array {
    $st = $db->prepare("SELECT * FROM training_batches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
    $st->execute([$instId, $id, $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new OxyfitBookingException('Batch not found.', 404, 'batch_not_found');
    return $row;
}

function oxyfitBookingBatchActiveCount(PDO $db, string $instId, string $batchId, bool $currentRead = false): int {
    $sql = "SELECT id FROM batch_members WHERE institutionId = ? AND batchId = ? AND COALESCE(status, 'active') = 'active'";
    if ($currentRead) $sql .= oxyfitBookingForUpdate($db);
    $st = $db->prepare($sql);
    $st->execute([$instId, $batchId]);
    return count($st->fetchAll(PDO::FETCH_COLUMN));
}

function oxyfitBookingBatchList(PDO $db, array $user, array $f): array {
    $instId = oxyfitBookingInst($user);
    $where = ['b.institutionId = ?'];
    $params = [$instId];
    $requested = trim((string)($f['branchId'] ?? ''));
    if ($requested !== '' && $requested !== 'all') {
        $code = oxyfitBookingBranch($db, $user, $requested);
        $where[] = 'b.branchId = ?';
        $params[] = $code;
    } else {
        $allowed = getScopedBranchIds($user, $db);
        if ($allowed !== null) {
            $allowed = array_values(array_map('strval', $allowed)) ?: ['__none__'];
            $where[] = 'b.branchId IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
            $params = array_merge($params, $allowed);
        }
    }
    if (!empty($f['status'])) { $where[] = 'b.status = ?'; $params[] = strtolower((string)$f['status']); }
    $w = implode(' AND ', $where);
    $st = $db->prepare("SELECT b.*, (SELECT COUNT(*) FROM batch_members bm WHERE bm.institutionId = b.institutionId AND bm.batchId = b.id AND COALESCE(bm.status, 'active') = 'active') AS memberCount FROM training_batches b WHERE {$w} ORDER BY b.createdAt DESC, b.name ASC");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return ['batches' => $rows, 'total' => count($rows)];
}

function oxyfitBookingBatchGet(PDO $db, array $user, string $id): array {
    $instId = oxyfitBookingInst($user);
    $batch = oxyfitBookingLoadBatch($db, $instId, $id);
    oxyfitBookingBranchAssert($db, $user, $batch['branchId']);
    $st = $db->prepare("SELECT * FROM batch_members WHERE institutionId = ? AND batchId = ? ORDER BY assignedAt ASC");
    $st->execute([$instId, $batch['id']]);
    $members = $st->fetchAll(PDO::FETCH_ASSOC);
    $batch['memberCount'] = count(array_filter($members, static fn($m) => strtolower((string)($m['status'] ?? 'active')) === 'active'));
    $batch['members'] = $members;
    return $batch;
}

function oxyfitBookingBatchSave(PDO $db, array $user, array $body): array {
    $instId = oxyfitBookingInst($user);
    $id = trim((string)($body['id'] ?? ''));
    $existing = $id !== '' ? oxyfitBookingLoadBatch($db, $instId, $id) : null;
    if ($existing) oxyfitBookingBranchAssert($db, $user, $existing['branchId']);
    $branch = oxyfitBookingBranch($db, $user, $body['branchId'] ?? ($existing['branchId'] ?? ''));
    $name = oxyfitSafeText($body['name'] ?? ($existing['name'] ?? ''), 150);
    if ($name === '') throw new InvalidArgumentException('Batch name is required.');
    $code = oxyfitSafeText($body['code'] ?? ($existing['code'] ?? ''), 50);
    if ($code !== '') {
        $dup = $db->prepare("SELECT id FROM training_batches WHERE institutionId = ? AND code = ? AND id <> ?");
        $dup->execute([$instId, $code, $existing['id'] ?? '']);
        if ($dup->fetchColumn()) throw new InvalidArgumentException("Batch code {$code} is already used.");
    }
    $program = oxyfitSafeText($body['program'] ?? ($existing['program'] ?? ''), 150);
    $levelLabel = oxyfitSafeText($body['levelLabel'] ?? ($existing['levelLabel'] ?? ''), 100);
    $coachUserId = trim((string)($body['coachUserId'] ?? ($existing['coachUserId'] ?? '')));
    if ($coachUserId !== '') {
        $cs = $db->prepare("SELECT COUNT(*) FROM users WHERE institutionId = ? AND id = ?");
        $cs->execute([$instId, $coachUserId]);
        if ((int)$cs->fetchColumn() === 0) throw new InvalidArgumentException('Coach account not found.');
    }
    $coachName = oxyfitSafeText($body['coachName'] ?? ($existing['coachName'] ?? ''), 150);
    $capacity = (int)($body['capacity'] ?? ($existing['capacity'] ?? 30));
    if ($capacity < 1 || $capacity > 10000) throw new InvalidArgumentException('Capacity must be between 1 and 10000.');
    $scheduleRaw = $body['scheduleJson'] ?? ($existing['scheduleJson'] ?? '');
    if (is_array($scheduleRaw)) {
        $scheduleJson = json_encode($scheduleRaw);
    } else {
        $scheduleJson = trim((string)$scheduleRaw);
        if ($scheduleJson !== '' && json_decode($scheduleJson, true) === null) throw new InvalidArgumentException('Schedule must be valid JSON.');
    }
    $status = strtolower(trim((string)($body['status'] ?? ($existing['status'] ?? 'active'))));
    if (!in_array($status, ['active', 'inactive'], true)) $status = 'active';
    $description = oxyfitSafeText($body['description'] ?? ($existing['description'] ?? ''), 2000);
    $now = gmdate('c');
    if ($existing) {
        $row = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $existing, $branch, $name, $code, $program, $levelLabel, $coachUserId, $coachName, $capacity, $scheduleJson, $status, $description, $now) {
            oxyfitBookingLockRow($tx, 'training_batches', $existing['id'], $instId);
            $activeCount = oxyfitBookingBatchActiveCount($tx, $instId, $existing['id'], true);
            if ($capacity < $activeCount) {
                throw new OxyfitBookingException('Capacity cannot be lower than the active member count.', 409, 'capacity_below_members', ['activeCount' => $activeCount]);
            }
            $tx->prepare("UPDATE training_batches SET branchId = ?, name = ?, code = ?, program = ?, levelLabel = ?, coachUserId = ?, coachName = ?, capacity = ?, scheduleJson = ?, status = ?, description = ?, updatedBy = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
                ->execute([$branch, $name, $code ?: null, $program ?: null, $levelLabel ?: null, $coachUserId ?: null, $coachName ?: null, $capacity, $scheduleJson ?: null, $status, $description ?: null, (string)($user['id'] ?? ''), $now, $existing['id'], $instId]);
            return oxyfitBookingLoadBatch($tx, $instId, $existing['id']);
        });
        logAudit('booking', 'batch_updated', 'training_batch', $existing['id'], "Updated batch {$name}.", ['after' => array_intersect_key($row, array_flip(['name', 'code', 'capacity', 'status']))], $user, $instId, $branch);
        return $row;
    }
    $newId = generateUuid('bat');
    $db->prepare("INSERT INTO training_batches (id, institutionId, branchId, name, code, program, levelLabel, coachUserId, coachName, capacity, scheduleJson, status, description, updatedBy, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$newId, $instId, $branch, $name, $code ?: null, $program ?: null, $levelLabel ?: null, $coachUserId ?: null, $coachName ?: null, $capacity, $scheduleJson ?: null, $status, $description ?: null, (string)($user['id'] ?? ''), $now, $now]);
    $row = oxyfitBookingLoadBatch($db, $instId, $newId);
    logAudit('booking', 'batch_created', 'training_batch', $newId, "Created batch {$name} at {$branch}.", ['after' => array_intersect_key($row, array_flip(['name', 'code', 'capacity', 'status']))], $user, $instId, $branch);
    return $row;
}

function oxyfitBookingBatchDelete(PDO $db, array $user, string $id): array {
    $instId = oxyfitBookingInst($user);
    $row = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $id) {
        $batch = oxyfitBookingLoadBatch($tx, $instId, $id);
        oxyfitBookingBranchAssert($tx, $user, $batch['branchId']);
        oxyfitBookingLockRow($tx, 'training_batches', $batch['id'], $instId);
        if (oxyfitBookingBatchActiveCount($tx, $instId, $batch['id'], true) > 0) {
            throw new OxyfitBookingException('Remove or deactivate the active batch members first.', 409, 'batch_has_members');
        }
        $now = gmdate('c');
        $tx->prepare("UPDATE training_batches SET status = 'inactive', updatedBy = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([(string)($user['id'] ?? ''), $now, $batch['id'], $instId]);
        return oxyfitBookingLoadBatch($tx, $instId, $batch['id']);
    });
    logAudit('booking', 'batch_deactivated', 'training_batch', $row['id'], "Deactivated batch {$row['name']}.", ['after' => ['status' => 'inactive']], $user, $instId, $row['branchId'] ?? null);
    return $row;
}

function oxyfitBookingBatchAssignMember(PDO $db, array $user, string $batchIdentifier, array $body): array {
    $instId = oxyfitBookingInst($user);
    $student = oxyfitBookingStudent($db, $instId, (string)($body['studentId'] ?? ''), true);
    $result = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $batchIdentifier, $student) {
        $batch = oxyfitBookingLoadBatch($tx, $instId, $batchIdentifier);
        oxyfitBookingBranchAssert($tx, $user, $batch['branchId']);
        if (strtolower((string)$batch['status']) !== 'active') {
            throw new OxyfitBookingException('This batch is not active.', 409, 'batch_inactive');
        }
        oxyfitBookingLockRow($tx, 'training_batches', $batch['id'], $instId);
        $studentKey = oxyfitBookingStudentKey($student);
        $existingStmt = $tx->prepare("SELECT * FROM batch_members WHERE institutionId = ? AND batchId = ? AND studentId = ? LIMIT 1" . oxyfitBookingForUpdate($tx));
        $existingStmt->execute([$instId, $batch['id'], $studentKey]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing && strtolower((string)($existing['status'] ?? 'active')) === 'active') {
            throw new OxyfitBookingException('This member is already in the batch.', 409, 'already_member');
        }
        $activeCount = oxyfitBookingBatchActiveCount($tx, $instId, $batch['id'], true);
        if ($activeCount >= (int)$batch['capacity']) {
            throw new OxyfitBookingException('This batch is full.', 409, 'batch_full', ['capacity' => (int)$batch['capacity'], 'activeCount' => $activeCount]);
        }
        $now = gmdate('c');
        if ($existing) {
            $tx->prepare("UPDATE batch_members SET status = 'active', assignedAt = ?, removedAt = NULL, removedBy = NULL, removalReason = NULL, updatedAt = ? WHERE id = ? AND institutionId = ?")
                ->execute([$now, $now, $existing['id'], $instId]);
            $memberId = $existing['id'];
        } else {
            $memberId = generateUuid('bm');
            try {
                $tx->prepare("INSERT INTO batch_members (id, institutionId, batchId, studentId, assignedAt, status, updatedAt) VALUES (?, ?, ?, ?, ?, 'active', ?)")
                    ->execute([$memberId, $instId, $batch['id'], $studentKey, $now, $now]);
            } catch (PDOException $e) {
                if (preg_match('/unique|duplicate/i', $e->getMessage())) {
                    throw new OxyfitBookingException('This member is already in the batch.', 409, 'already_member');
                }
                throw $e;
            }
        }
        $st = $tx->prepare("SELECT * FROM batch_members WHERE id = ? AND institutionId = ? LIMIT 1");
        $st->execute([$memberId, $instId]);
        return ['batch' => $batch, 'member' => $st->fetch(PDO::FETCH_ASSOC)];
    });
    logAudit('booking', 'batch_member_assigned', 'batch_member', $result['member']['id'] ?? '', "Added {$student['name']} to batch {$result['batch']['name']}.", ['after' => ['batchId' => $result['batch']['id'], 'studentId' => oxyfitBookingStudentKey($student), 'status' => 'active']], $user, $instId, $result['batch']['branchId'] ?? null);
    return $result['member'];
}

function oxyfitBookingBatchRemoveMember(PDO $db, array $user, string $batchIdentifier, string $memberIdentifier, string $reason = ''): array {
    $instId = oxyfitBookingInst($user);
    $reason = oxyfitSafeText($reason, 500);
    $result = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $batchIdentifier, $memberIdentifier, $reason) {
        $batch = oxyfitBookingLoadBatch($tx, $instId, $batchIdentifier);
        oxyfitBookingBranchAssert($tx, $user, $batch['branchId']);
        oxyfitBookingLockRow($tx, 'training_batches', $batch['id'], $instId);
        $st = $tx->prepare("SELECT * FROM batch_members WHERE institutionId = ? AND batchId = ? AND (studentId = ? OR id = ?) LIMIT 1" . oxyfitBookingForUpdate($tx));
        $st->execute([$instId, $batch['id'], $memberIdentifier, $memberIdentifier]);
        $member = $st->fetch(PDO::FETCH_ASSOC);
        if (!$member) throw new OxyfitBookingException('Batch member not found.', 404, 'batch_member_not_found');
        if (strtolower((string)($member['status'] ?? 'active')) !== 'active') {
            throw new OxyfitBookingException('This member is already removed from the batch.', 409, 'already_removed');
        }
        $now = gmdate('c');
        $tx->prepare("UPDATE batch_members SET status = 'removed', removedAt = ?, removedBy = ?, removalReason = ?, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$now, (string)($user['id'] ?? ''), $reason ?: null, $now, $member['id'], $instId]);
        $st2 = $tx->prepare("SELECT * FROM batch_members WHERE id = ? AND institutionId = ? LIMIT 1");
        $st2->execute([$member['id'], $instId]);
        return ['batch' => $batch, 'member' => $st2->fetch(PDO::FETCH_ASSOC)];
    });
    logAudit('booking', 'batch_member_removed', 'batch_member', $result['member']['id'] ?? '', "Removed member {$result['member']['studentId']} from batch {$result['batch']['name']}.", ['after' => ['status' => 'removed', 'reason' => $reason]], $user, $instId, $result['batch']['branchId'] ?? null);
    return $result['member'];
}

function oxyfitBookingBatchRestoreMember(PDO $db, array $user, string $batchIdentifier, string $memberIdentifier): array {
    $instId = oxyfitBookingInst($user);
    $result = dbRunInTransactionOn($db, static function (PDO $tx) use ($user, $instId, $batchIdentifier, $memberIdentifier) {
        $batch = oxyfitBookingLoadBatch($tx, $instId, $batchIdentifier);
        oxyfitBookingBranchAssert($tx, $user, $batch['branchId']);
        if (strtolower((string)$batch['status']) !== 'active') {
            throw new OxyfitBookingException('This batch is not active.', 409, 'batch_inactive');
        }
        oxyfitBookingLockRow($tx, 'training_batches', $batch['id'], $instId);
        $st = $tx->prepare("SELECT * FROM batch_members WHERE institutionId = ? AND batchId = ? AND (studentId = ? OR id = ?) LIMIT 1" . oxyfitBookingForUpdate($tx));
        $st->execute([$instId, $batch['id'], $memberIdentifier, $memberIdentifier]);
        $member = $st->fetch(PDO::FETCH_ASSOC);
        if (!$member) throw new OxyfitBookingException('Batch member not found.', 404, 'batch_member_not_found');
        if (strtolower((string)($member['status'] ?? 'active')) === 'active') {
            throw new OxyfitBookingException('This member is already active in the batch.', 409, 'already_member');
        }
        $activeCount = oxyfitBookingBatchActiveCount($tx, $instId, $batch['id'], true);
        if ($activeCount >= (int)$batch['capacity']) {
            throw new OxyfitBookingException('This batch is full.', 409, 'batch_full', ['capacity' => (int)$batch['capacity'], 'activeCount' => $activeCount]);
        }
        $now = gmdate('c');
        $tx->prepare("UPDATE batch_members SET status = 'active', assignedAt = ?, removedAt = NULL, removedBy = NULL, removalReason = NULL, updatedAt = ? WHERE id = ? AND institutionId = ?")
            ->execute([$now, $now, $member['id'], $instId]);
        $st2 = $tx->prepare("SELECT * FROM batch_members WHERE id = ? AND institutionId = ? LIMIT 1");
        $st2->execute([$member['id'], $instId]);
        return ['batch' => $batch, 'member' => $st2->fetch(PDO::FETCH_ASSOC)];
    });
    logAudit('booking', 'batch_member_restored', 'batch_member', $result['member']['id'] ?? '', "Restored member {$result['member']['studentId']} to batch {$result['batch']['name']}.", ['after' => ['status' => 'active']], $user, $instId, $result['batch']['branchId'] ?? null);
    return $result['member'];
}
