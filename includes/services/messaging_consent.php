<?php
// OxyFit - Per-recipient messaging consent, opt-out and outbound rate limiting.
//
// Policy enforced at the lowest send layer (WhatsApp + email dispatch):
// - security messages (password reset, OTP, MFA) are always delivered;
// - a revoked consent (opt-out) blocks every other message on that channel;
// - marketing / engagement messages need an explicit marketing opt-in;
// - service messages on WhatsApp need a recorded opt-in when the tenant requires consent;
// - service email is delivered unless the recipient opted out.

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

const OXYFIT_CONSENT_CHANNELS = ['whatsapp', 'email'];
const OXYFIT_CONSENT_PURPOSES = ['service', 'marketing'];
const OXYFIT_OPTOUT_KEYWORDS = ['STOP', 'STOP ALL', 'UNSUBSCRIBE', 'OPT OUT', 'OPTOUT', 'CANCEL'];

function oxyfitMessagePurpose(string $category, ?string $explicit = null): string {
    $explicit = strtolower(trim((string)$explicit));
    if (in_array($explicit, ['security', 'service', 'marketing'], true)) return $explicit;
    $c = strtolower(trim($category));
    $security = ['password_reset', 'staff_password_reset', 'otp', 'mfa', 'mfa_code', 'login_alert', 'email_verification', 'account_security', 'security_alert'];
    if (in_array($c, $security, true)) return 'security';
    $marketing = ['promotional', 'promotional_campaign', 'promotion', 'campaign', 'marketing', 'birthday_greeting', 'satisfaction_survey', 'feedback_request', 'newsletter', 'offer'];
    if (in_array($c, $marketing, true)) return 'marketing';
    return 'service';
}

function oxyfitConsentNormalizeAddress(string $channel, string $address): string {
    $address = trim($address);
    if ($channel === 'email') return strtolower($address);
    $digits = preg_replace('/\D+/', '', $address) ?? '';
    if (strlen($digits) === 10) $digits = '91' . $digits;
    return $digits;
}

function oxyfitConsentRows(PDO $db, string $instId, string $channel, string $address): array {
    try {
        $stmt = $db->prepare("SELECT * FROM communication_consents WHERE institutionId = ? AND channel = ? AND address = ?");
        $stmt->execute([$instId, $channel, $address]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['purpose']] = $r;
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Decide whether a message may be sent. Returns ['allowed' => bool, 'reason' => string, 'purpose' => string].
 */
function oxyfitConsentCheck(PDO $db, string $instId, string $channel, string $rawAddress, string $purpose, bool $tenantRequiresOptIn): array {
    $address = oxyfitConsentNormalizeAddress($channel, $rawAddress);
    if ($purpose === 'security') return ['allowed' => true, 'reason' => 'security', 'purpose' => $purpose];
    $rows = oxyfitConsentRows($db, $instId, $channel, $address);
    $service = $rows['service'] ?? null;
    $marketing = $rows['marketing'] ?? null;
    if ($service && $service['status'] === 'revoked') {
        return ['allowed' => false, 'reason' => 'The recipient has opted out of ' . $channel . ' messages.', 'purpose' => $purpose];
    }
    if ($purpose === 'marketing') {
        if ($marketing && $marketing['status'] === 'granted') return ['allowed' => true, 'reason' => 'marketing_opt_in', 'purpose' => $purpose];
        return ['allowed' => false, 'reason' => 'No marketing consent is recorded for this recipient on ' . $channel . '.', 'purpose' => $purpose];
    }
    if ($channel === 'whatsapp' && $tenantRequiresOptIn) {
        $granted = ($service && $service['status'] === 'granted') || ($marketing && $marketing['status'] === 'granted');
        if (!$granted) return ['allowed' => false, 'reason' => 'No WhatsApp consent is recorded for this recipient.', 'purpose' => $purpose];
    }
    return ['allowed' => true, 'reason' => 'service', 'purpose' => $purpose];
}

function oxyfitConsentRecord(PDO $db, string $instId, array $data, ?array $actor = null): array {
    $channel = strtolower(trim((string)($data['channel'] ?? '')));
    if (!in_array($channel, OXYFIT_CONSENT_CHANNELS, true)) throw new InvalidArgumentException('Channel must be whatsapp or email.');
    $purpose = strtolower(trim((string)($data['purpose'] ?? 'service')));
    if (!in_array($purpose, OXYFIT_CONSENT_PURPOSES, true)) throw new InvalidArgumentException('Purpose must be service or marketing.');
    $status = strtolower(trim((string)($data['status'] ?? 'granted')));
    if (!in_array($status, ['granted', 'revoked'], true)) throw new InvalidArgumentException('Status must be granted or revoked.');
    $address = oxyfitConsentNormalizeAddress($channel, (string)($data['address'] ?? ''));
    if ($channel === 'email' && !filter_var($address, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('A valid email address is required.');
    if ($channel === 'whatsapp' && strlen($address) < 10) throw new InvalidArgumentException('A valid phone number is required.');
    $source = substr(trim((string)($data['source'] ?? 'staff')), 0, 40) ?: 'staff';
    $evidence = substr(trim((string)($data['evidence'] ?? '')), 0, 1000);
    if ($status === 'granted' && in_array($source, ['staff', 'import'], true) && $evidence === '') {
        throw new InvalidArgumentException('Record how consent was obtained (for example: signed membership form).');
    }
    $now = gmdate('c');
    $existing = oxyfitConsentRows($db, $instId, $channel, $address)[$purpose] ?? null;
    $subjectId = trim((string)($data['subjectId'] ?? ($existing['subjectId'] ?? ''))) ?: null;
    $subjectName = trim((string)($data['subjectName'] ?? ($existing['subjectName'] ?? ''))) ?: null;
    $subjectType = trim((string)($data['subjectType'] ?? ($existing['subjectType'] ?? ($subjectId ? 'member' : '')))) ?: null;
    $actorId = $actor['id'] ?? null;
    $actorName = $actor['name'] ?? ($actor['username'] ?? ($actorId ? null : $source));
    if ($existing) {
        if ($existing['status'] === $status && $evidence === '' && $subjectId === $existing['subjectId']) {
            return $existing;
        }
        $db->prepare("UPDATE communication_consents SET status = ?, subjectType = ?, subjectId = ?, subjectName = ?, source = ?, evidence = ?, recordedBy = ?, recordedByName = ?, grantedAt = ?, revokedAt = ?, updatedAt = ? WHERE id = ?")
            ->execute([$status, $subjectType, $subjectId, $subjectName, $source, $evidence !== '' ? $evidence : $existing['evidence'], $actorId, $actorName,
                $status === 'granted' ? $now : $existing['grantedAt'], $status === 'revoked' ? $now : null, $now, $existing['id']]);
        $id = $existing['id'];
    } else {
        $id = generateUuid('cns');
        $db->prepare("INSERT INTO communication_consents (id, institutionId, channel, address, purpose, status, subjectType, subjectId, subjectName, source, evidence, recordedBy, recordedByName, grantedAt, revokedAt, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $instId, $channel, $address, $purpose, $status, $subjectType, $subjectId, $subjectName, $source, $evidence ?: null, $actorId, $actorName,
                $status === 'granted' ? $now : null, $status === 'revoked' ? $now : null, $now, $now]);
    }
    // Opting out of service messages also ends marketing on that channel.
    if ($status === 'revoked' && $purpose === 'service') {
        $db->prepare("UPDATE communication_consents SET status = 'revoked', revokedAt = ?, updatedAt = ? WHERE institutionId = ? AND channel = ? AND address = ? AND purpose = 'marketing' AND status = 'granted'")
            ->execute([$now, $now, $instId, $channel, $address]);
    }
    $masked = $channel === 'email' ? preg_replace('/(^.).*(@.*$)/', '$1***$2', $address) : ('***' . substr($address, -4));
    logAudit('communications', $status === 'granted' ? 'consent_granted' : 'consent_revoked', 'communication_consent', $id,
        ucfirst($purpose) . " {$channel} consent {$status} for {$masked} via {$source}.", ['channel' => $channel, 'purpose' => $purpose, 'source' => $source, 'subjectId' => $subjectId], $actor, $instId);
    $row = $db->prepare("SELECT * FROM communication_consents WHERE id = ?");
    $row->execute([$id]);
    return $row->fetch(PDO::FETCH_ASSOC) ?: [];
}

/** Record consents captured on a member/admission form. Unticked boxes record nothing. */
function oxyfitConsentCaptureFromForm(PDO $db, string $instId, array $body, array $subject, ?array $actor, string $source): void {
    $phone = (string)($subject['phone'] ?? '');
    $email = (string)($subject['email'] ?? '');
    $evidence = $source === 'public_form' ? 'Ticked on the online form.' : 'Ticked on the member form by staff.';
    $base = ['subjectId' => $subject['studentId'] ?? null, 'subjectName' => $subject['name'] ?? null, 'subjectType' => 'member', 'source' => $source, 'evidence' => $evidence];
    $truthy = static fn($v) => $v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'true' || $v === 'yes';
    try {
        if ($truthy($body['consentWhatsapp'] ?? null) && strlen(preg_replace('/\D+/', '', $phone)) >= 10) {
            oxyfitConsentRecord($db, $instId, $base + ['channel' => 'whatsapp', 'purpose' => 'service', 'address' => $phone], $actor);
        }
        if ($truthy($body['consentMarketing'] ?? null)) {
            if (strlen(preg_replace('/\D+/', '', $phone)) >= 10) oxyfitConsentRecord($db, $instId, $base + ['channel' => 'whatsapp', 'purpose' => 'marketing', 'address' => $phone], $actor);
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) oxyfitConsentRecord($db, $instId, $base + ['channel' => 'email', 'purpose' => 'marketing', 'address' => $email], $actor);
        }
    } catch (Throwable $e) {
        error_log('[Consent capture] ' . $e->getMessage());
    }
}

function oxyfitConsentList(PDO $db, string $instId, array $f): array {
    $where = ['institutionId = ?'];
    $params = [$instId];
    foreach (['channel', 'purpose', 'status'] as $k) {
        $v = strtolower(trim((string)($f[$k] ?? '')));
        if ($v !== '' && $v !== 'all') { $where[] = "{$k} = ?"; $params[] = $v; }
    }
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(address LIKE ? OR subjectId LIKE ? OR subjectName LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        array_push($params, $like, $like, $like);
    }
    $limit = max(1, min(200, (int)($f['limit'] ?? 50)));
    $page = max(1, (int)($f['page'] ?? 1));
    $w = implode(' AND ', $where);
    $cnt = $db->prepare("SELECT COUNT(*) FROM communication_consents WHERE {$w}");
    $cnt->execute($params);
    $stmt = $db->prepare("SELECT * FROM communication_consents WHERE {$w} ORDER BY updatedAt DESC LIMIT {$limit} OFFSET " . (($page - 1) * $limit));
    $stmt->execute($params);
    return ['consents' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$cnt->fetchColumn(), 'page' => $page, 'limit' => $limit];
}

function oxyfitIsOptOutKeyword(string $text): bool {
    return in_array(strtoupper(trim(preg_replace('/\s+/', ' ', $text) ?? '')), OXYFIT_OPTOUT_KEYWORDS, true);
}

/** Outbound rate limit per tenant and channel, counted from the delivery logs. */
function oxyfitMessagingRateLimited(PDO $db, string $instId, string $channel, int $perMinute): bool {
    if ($perMinute <= 0) return false;
    $since = date('c', time() - 60);
    try {
        if ($channel === 'whatsapp') {
            $stmt = $db->prepare("SELECT COUNT(*) FROM whatsapp_logs WHERE institutionId = ? AND status = 'sent' AND createdAt >= ?");
        } else {
            $stmt = $db->prepare("SELECT COUNT(*) FROM email_logs WHERE institutionId = ? AND status = 'sent' AND timestamp >= ?");
        }
        $stmt->execute([$instId, $since]);
        return (int)$stmt->fetchColumn() >= $perMinute;
    } catch (Throwable $e) {
        return false;
    }
}

/** Signed unsubscribe token for marketing email footers. */
function oxyfitUnsubscribeToken(string $instId, string $email): string {
    $payload = rtrim(strtr(base64_encode(json_encode(['i' => $instId, 'e' => strtolower(trim($email))])), '+/', '-_'), '=');
    $sig = hash_hmac('sha256', $payload, oxyfitUnsubscribeKey());
    return $payload . '.' . substr($sig, 0, 32);
}

function oxyfitUnsubscribeVerify(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 2) return null;
    $expected = substr(hash_hmac('sha256', $parts[0], oxyfitUnsubscribeKey()), 0, 32);
    if (!hash_equals($expected, $parts[1])) return null;
    $data = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/')), true);
    if (!is_array($data) || empty($data['i']) || !filter_var($data['e'] ?? '', FILTER_VALIDATE_EMAIL)) return null;
    return ['institutionId' => (string)$data['i'], 'email' => (string)$data['e']];
}

function oxyfitUnsubscribeKey(): string {
    return hash_hmac('sha256', 'oxyfit-unsubscribe', (string)oxyfitGetAppKey());
}

function oxyfitUnsubscribeUrl(string $instId, string $email): string {
    $base = function_exists('oxyfitDomainConfig') ? rtrim((string)(oxyfitDomainConfig()['saasUrl'] ?? ''), '/') : '';
    return $base . '/api/public/unsubscribe?t=' . rawurlencode(oxyfitUnsubscribeToken($instId, $email));
}
