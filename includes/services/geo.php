<?php
/**
 * Geofenced salesperson access control (server-authoritative validation).
 *
 * Restriction is opt-in per user via user_geo_assignments. Non-sales roles and users
 * without an active assignment are never locked out. The browser geolocation payload is
 * untrusted input: coordinates, accuracy, freshness, device consistency and replay are
 * all validated server-side and every attempt is audited in geo_validation_log.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';

const OXYFIT_GEO_DEFAULT_RADIUS_METERS = 2000;
const OXYFIT_GEO_MAX_ACCURACY_METERS = 500.0;
const OXYFIT_GEO_MAX_CLOCK_SKEW_SECONDS = 120;

class GeoRestrictionException extends RuntimeException {
    public array $meta;
    public function __construct(string $message, array $meta = []) {
        parent::__construct($message);
        $this->meta = $meta;
    }
}

function oxyfitGeoHaversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $earth = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
    return $earth * $c;
}

function oxyfitGeoClientMetadata(): array {
    $ua = function_exists('getClientUserAgent') ? getClientUserAgent() : (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $browser = 'Unknown';
    $os = 'Unknown';
    $deviceClass = 'desktop';
    if (preg_match('/Edg\/([0-9.]+)/i', $ua)) $browser = 'Edge';
    elseif (preg_match('/OPR\/([0-9.]+)/i', $ua)) $browser = 'Opera';
    elseif (preg_match('/Chrome\/([0-9.]+)/i', $ua)) $browser = 'Chrome';
    elseif (preg_match('/Firefox\/([0-9.]+)/i', $ua)) $browser = 'Firefox';
    elseif (preg_match('/Safari\/([0-9.]+)/i', $ua)) $browser = 'Safari';
    if (preg_match('/iPhone|iPad|iPod/i', $ua)) { $os = 'iOS'; $deviceClass = 'mobile'; }
    elseif (preg_match('/Android/i', $ua)) { $os = 'Android'; $deviceClass = 'mobile'; }
    elseif (preg_match('/Windows/i', $ua)) $os = 'Windows';
    elseif (preg_match('/Mac OS X|Macintosh/i', $ua)) $os = 'macOS';
    elseif (preg_match('/Linux/i', $ua)) $os = 'Linux';
    if (preg_match('/iPad|Tablet/i', $ua)) $deviceClass = 'tablet';
    return [
        'ip' => getClientIp(),
        'userAgent' => substr($ua, 0, 500),
        'browser' => $browser,
        'os' => $os,
        'deviceClass' => $deviceClass,
    ];
}

function oxyfitGeoReadPayload(?array $body = null): array {
    $raw = null;
    if (!empty($_SERVER['HTTP_X_OXYFIT_GEO'])) {
        $decoded = json_decode((string)$_SERVER['HTTP_X_OXYFIT_GEO'], true);
        if (is_array($decoded)) $raw = $decoded;
    }
    if ($raw === null && is_array($body) && isset($body['geo']) && is_array($body['geo'])) {
        $raw = $body['geo'];
    }
    if ($raw === null && is_array($body) && (array_key_exists('latitude', $body) || array_key_exists('lat', $body) || array_key_exists('longitude', $body) || array_key_exists('lng', $body))) {
        // Allow a raw geolocation payload (as stored in OXYFIT_LOGIN_GEO) to be passed directly.
        $raw = $body;
    }
    if ($raw === null) return [];
    return [
        'latitude' => $raw['latitude'] ?? ($raw['lat'] ?? null),
        'longitude' => $raw['longitude'] ?? ($raw['lng'] ?? ($raw['lon'] ?? null)),
        'accuracy' => $raw['accuracy'] ?? null,
        'clientTimestamp' => $raw['timestamp'] ?? ($raw['clientTimestamp'] ?? null),
        'nonce' => isset($raw['nonce']) ? substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$raw['nonce']), 0, 80) : '',
        'method' => isset($raw['method']) ? substr(preg_replace('/[^a-z_]/', '', strtolower((string)$raw['method'])), 0, 40) : 'browser_geolocation',
    ];
}

function oxyfitGeoUserAssignments(PDO $db, string $institutionId, string $userId): array {
    try {
        $stmt = $db->prepare("SELECT a.*, l.name AS locationName, l.address AS locationAddress, l.latitude, l.longitude, l.radiusMeters AS locationRadius, l.status AS locationStatus, l.branchId AS locationBranchId FROM user_geo_assignments a JOIN geo_locations l ON l.id = a.locationId AND l.institutionId = a.institutionId WHERE a.institutionId = ? AND a.userId = ? AND a.status = 'active' AND l.status = 'active' ORDER BY a.createdAt DESC");
        $stmt->execute([$institutionId, $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function oxyfitGeoActiveException(PDO $db, string $institutionId, string $userId, string $purpose): ?array {
    try {
        $scopeIn = $purpose === 'login' ? "('login','login_and_sales','all')" : "('sales_operation','sales','login_and_sales','all')";
        // Expiry is compared as an instant: stored values may carry different UTC offsets.
        $stmt = $db->prepare("SELECT * FROM geo_override_exceptions WHERE institutionId = ? AND userId = ? AND status = 'active' AND scope IN {$scopeIn} ORDER BY createdAt DESC LIMIT 50");
        $stmt->execute([$institutionId, $userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $exp = strtotime((string)$row['expiresAt']);
            if ($exp !== false && $exp >= time()) return $row;
        }
        return null;
    } catch (Throwable $e) {
        return null;
    }
}

function oxyfitGeoLogAttempt(PDO $db, array $ctx): string {
    $id = generateUuid('geo');
    try {
        $db->prepare("INSERT INTO geo_validation_log (id, institutionId, userId, locationId, purpose, latitude, longitude, accuracyMeters, distanceMeters, method, confidence, result, reason, ipAddress, deviceHash, clientTimestamp, serverTimestamp, payloadHash, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $id,
                $ctx['institutionId'] ?? 'inst_default',
                $ctx['userId'] ?? null,
                $ctx['locationId'] ?? null,
                $ctx['purpose'] ?? 'login',
                oxyfitGeoCoarse($ctx['latitude'] ?? null),
                oxyfitGeoCoarse($ctx['longitude'] ?? null),
                $ctx['accuracyMeters'] ?? null,
                $ctx['distanceMeters'] ?? null,
                $ctx['method'] ?? 'browser_geolocation',
                $ctx['confidence'] ?? 'low',
                $ctx['result'] ?? 'denied',
                isset($ctx['reason']) ? substr((string)$ctx['reason'], 0, 240) : null,
                $ctx['ipAddress'] ?? getClientIp(),
                $ctx['deviceHash'] ?? null,
                $ctx['clientTimestamp'] ?? null,
                $ctx['serverTimestamp'] ?? date('c'),
                $ctx['payloadHash'] ?? null,
                date('c'),
            ]);
    } catch (Throwable $e) {
        // Duplicate payloadHash (replay) is handled by caller's pre-check; keep failure non-fatal.
        if (stripos($e->getMessage(), 'unique') !== false || stripos($e->getMessage(), 'duplicate') !== false) {
            return '';
        }
        error_log('[GeoLog] ' . $e->getMessage());
    }
    return $id;
}

/**
 * Evaluate geo restriction without terminating. Returns:
 *  allowed, restricted, override, validationId, distanceMeters, reason, code, location.
 */
function oxyfitGeoEvaluate(PDO $db, array $userOrRow, string $purpose = 'sales_operation', ?array $geoPayload = null): array {
    $instId = (string)($userOrRow['institutionId'] ?? ($_SESSION['user']['institutionId'] ?? 'inst_default'));
    $userId = (string)($userOrRow['id'] ?? '');
    $purpose = in_array($purpose, ['login', 'sales_operation'], true) ? $purpose : 'sales_operation';
    $assignments = $userId !== '' ? oxyfitGeoUserAssignments($db, $instId, $userId) : [];
    if (empty($assignments)) {
        return ['allowed' => true, 'restricted' => false, 'override' => false, 'reason' => null];
    }
    $enforceField = $purpose === 'login' ? 'enforceLogin' : 'enforceSalesOps';
    $enforceAssignments = array_values(array_filter($assignments, static fn($a) => (int)($a[$enforceField] ?? 1) === 1));
    if (empty($enforceAssignments)) {
        return ['allowed' => true, 'restricted' => false, 'override' => false, 'reason' => null];
    }

    $meta = oxyfitGeoClientMetadata();
    $deviceHash = hash('sha256', $meta['userAgent'] . '|' . ($_SERVER['HTTP_X_DEVICE_ID'] ?? ($_SERVER['HTTP_X_OXYFIT_DEVICE_ID'] ?? '')) . '|' . $meta['ip']);
    $baseLog = [
        'institutionId' => $instId,
        'userId' => $userId,
        'purpose' => $purpose,
        'ipAddress' => $meta['ip'],
        'deviceHash' => $deviceHash,
        'serverTimestamp' => date('c'),
    ];

    $exception = oxyfitGeoActiveException($db, $instId, $userId, $purpose);
    if ($exception) {
        $validationId = oxyfitGeoLogAttempt($db, array_merge($baseLog, [
            'result' => 'override',
            'reason' => 'Active management override/exception: ' . (string)$exception['reason'],
            'confidence' => 'override',
            'method' => 'management_override',
        ]));
        return ['allowed' => true, 'restricted' => true, 'override' => true, 'validationId' => $validationId, 'reason' => null];
    }

    // Consent check (employee notice & consent for location processing).
    try {
        $consent = $db->prepare("SELECT grantedAt FROM geo_consents WHERE institutionId = ? AND userId = ? AND revokedAt IS NULL ORDER BY grantedAt DESC LIMIT 1");
        $consent->execute([$instId, $userId]);
        $hasConsent = (bool)$consent->fetchColumn();
        if (!$hasConsent) {
            // Explicit consent ledger is authoritative: once any consent record exists,
            // a revoked consent is never resurrected by legacy assignment fields.
            $anyConsent = $db->prepare("SELECT COUNT(*) FROM geo_consents WHERE institutionId = ? AND userId = ?");
            $anyConsent->execute([$instId, $userId]);
            if ((int)$anyConsent->fetchColumn() === 0) {
                $latestConsent = trim((string)($enforceAssignments[0]['consentGivenAt'] ?? ''));
                $hasConsent = $latestConsent !== '';
            }
        }
    } catch (Throwable $e) {
        $hasConsent = true;
    }

    $payload = is_array($geoPayload) && !empty($geoPayload) ? $geoPayload : oxyfitGeoReadPayload();
    // Tolerate raw browser payload aliases (lat/lng/timestamp) when callers pass them directly.
    if (!array_key_exists('latitude', $payload) && array_key_exists('lat', $payload)) $payload['latitude'] = $payload['lat'];
    if (!array_key_exists('longitude', $payload)) {
        if (array_key_exists('lng', $payload)) $payload['longitude'] = $payload['lng'];
        elseif (array_key_exists('lon', $payload)) $payload['longitude'] = $payload['lon'];
    }
    if (!array_key_exists('clientTimestamp', $payload) && array_key_exists('timestamp', $payload)) $payload['clientTimestamp'] = $payload['timestamp'];
    $lat = $payload['latitude'] ?? null;
    $lon = $payload['longitude'] ?? null;
    if (!$hasConsent) {
        $validationId = oxyfitGeoLogAttempt($db, array_merge($baseLog, ['result' => 'denied', 'reason' => 'Location consent not recorded', 'confidence' => 'none']));
        return [
            'allowed' => false,
            'restricted' => true,
            'override' => false,
            'code' => 'geo_consent_required',
            'reason' => 'Location consent is required before using geofenced salesperson access. Please accept location processing to continue.',
            'validationId' => $validationId,
        ];
    }
    if ($lat === null || $lon === null || $lat === '' || $lon === '') {
        $validationId = oxyfitGeoLogAttempt($db, array_merge($baseLog, ['result' => 'denied', 'reason' => 'Location coordinates missing', 'confidence' => 'none']));
        return [
            'allowed' => false,
            'restricted' => true,
            'override' => false,
            'code' => 'geo_location_required',
            'reason' => 'Location access is required for geofenced sales operations. Enable browser location permission and try again.',
            'validationId' => $validationId,
        ];
    }
    if (!is_numeric($lat) || !is_numeric($lon)) {
        $validationId = oxyfitGeoLogAttempt($db, array_merge($baseLog, ['result' => 'denied', 'reason' => 'Invalid coordinate format', 'confidence' => 'none']));
        return ['allowed' => false, 'restricted' => true, 'override' => false, 'code' => 'geo_invalid', 'reason' => 'Invalid location coordinates.', 'validationId' => $validationId];
    }
    $lat = (float)$lat;
    $lon = (float)$lon;
    if (!is_finite($lat) || !is_finite($lon) || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 || ($lat == 0.0 && $lon == 0.0)) {
        $validationId = oxyfitGeoLogAttempt($db, array_merge($baseLog, ['latitude' => $lat, 'longitude' => $lon, 'result' => 'denied', 'reason' => 'Coordinates outside valid range', 'confidence' => 'none']));
        return ['allowed' => false, 'restricted' => true, 'override' => false, 'code' => 'geo_invalid', 'reason' => 'Location coordinates are outside the valid range.', 'validationId' => $validationId];
    }

    $accuracy = isset($payload['accuracy']) && is_numeric($payload['accuracy']) ? (float)$payload['accuracy'] : null;
    $clientTsRaw = (string)($payload['clientTimestamp'] ?? '');
    $clientTs = null;
    if ($clientTsRaw !== '') {
        if (is_numeric($clientTsRaw)) {
            $clientTs = (int)$clientTsRaw > 1000000000000 ? (int)floor((int)$clientTsRaw / 1000) : (int)$clientTsRaw;
        } else {
            $parsed = strtotime($clientTsRaw);
            $clientTs = $parsed !== false ? $parsed : null;
        }
    }
    $now = time();
    $freshnessReason = '';
    if ($accuracy !== null && ($accuracy < 0 || $accuracy > OXYFIT_GEO_MAX_ACCURACY_METERS)) {
        $freshnessReason = 'Location accuracy is too low or invalid';
    } elseif ($clientTs === null) {
        $freshnessReason = 'Location timestamp missing';
    } elseif (abs($now - $clientTs) > OXYFIT_GEO_MAX_CLOCK_SKEW_SECONDS) {
        $freshnessReason = 'Location reading is stale or clock-skewed';
    } elseif (($payload['nonce'] ?? '') === '') {
        // Nonce strongly required for replay protection.
        $freshnessReason = 'Location request nonce missing';
    }
    if ($freshnessReason !== '') {
        $validationId = oxyfitGeoLogAttempt($db, array_merge($baseLog, [
            'latitude' => $lat, 'longitude' => $lon, 'accuracyMeters' => $accuracy,
            'result' => 'denied', 'reason' => $freshnessReason, 'confidence' => 'low',
            'clientTimestamp' => $clientTsRaw,
        ]));
        return ['allowed' => false, 'restricted' => true, 'override' => false, 'code' => 'geo_stale_or_untrusted', 'reason' => 'Geolocation check failed: ' . $freshnessReason . '. Refresh your location and try again.', 'validationId' => $validationId];
    }

    $payloadHash = hash('sha256', implode('|', [$userId, $purpose, number_format($lat, 6, '.', ''), number_format($lon, 6, '.', ''), $accuracy ?? '', $clientTsRaw, (string)$payload['nonce'], $deviceHash]));
    try {
        $dup = $db->prepare("SELECT id FROM geo_validation_log WHERE payloadHash = ? LIMIT 1");
        $dup->execute([$payloadHash]);
        if ($dup->fetchColumn()) {
            $validationId = oxyfitGeoLogAttempt($db, array_merge($baseLog, ['latitude' => $lat, 'longitude' => $lon, 'accuracyMeters' => $accuracy, 'result' => 'denied', 'reason' => 'Replayed location payload rejected', 'confidence' => 'none', 'clientTimestamp' => $clientTsRaw]));
            return ['allowed' => false, 'restricted' => true, 'override' => false, 'code' => 'geo_replay', 'reason' => 'This location reading was already used. Refresh your location and try again.', 'validationId' => $validationId];
        }
    } catch (Throwable $e) {}

    // Find nearest authorized location within its effective radius.
    $best = null;
    foreach ($enforceAssignments as $a) {
        $dist = oxyfitGeoHaversineMeters($lat, $lon, (float)$a['latitude'], (float)$a['longitude']);
        $radius = (int)($a['maxRadiusMeters'] ?? 0);
        $locRadius = (int)($a['locationRadius'] ?? OXYFIT_GEO_DEFAULT_RADIUS_METERS);
        $effectiveRadius = $radius > 0 ? min($radius, $locRadius > 0 ? $locRadius : $radius) : ($locRadius > 0 ? $locRadius : OXYFIT_GEO_DEFAULT_RADIUS_METERS);
        // Hard ceiling: never exceed configured 2 km authority unless management approved larger explicit value.
        $effectiveRadius = min($effectiveRadius, 2000);
        if ($best === null || $dist < $best['distance']) {
            $best = ['assignment' => $a, 'distance' => $dist, 'radius' => $effectiveRadius];
        }
    }
    $confidence = ($accuracy !== null && $accuracy <= 50) ? 'high' : (($accuracy !== null && $accuracy <= 200) ? 'medium' : 'low');
    $inRange = $best !== null && $best['distance'] <= $best['radius'];
    $validationId = oxyfitGeoLogAttempt($db, array_merge($baseLog, [
        'locationId' => $best['assignment']['locationId'] ?? null,
        'latitude' => $lat,
        'longitude' => $lon,
        'accuracyMeters' => $accuracy,
        'distanceMeters' => round((float)($best['distance'] ?? 0), 2),
        'method' => $payload['method'] ?? 'browser_geolocation',
        'confidence' => $confidence,
        'result' => $inRange ? 'allowed' : 'denied',
        'reason' => $inRange ? 'Within authorized location radius' : ('Outside authorized location radius (' . round((float)($best['distance'] ?? 0)) . ' m > ' . (int)($best['radius'] ?? 0) . ' m)'),
        'clientTimestamp' => $clientTsRaw,
        'payloadHash' => $payloadHash,
    ]));
    if ($inRange) {
        return [
            'allowed' => true,
            'restricted' => true,
            'override' => false,
            'validationId' => $validationId,
            'distanceMeters' => round((float)$best['distance'], 2),
            'radiusMeters' => (int)$best['radius'],
            'location' => ['id' => $best['assignment']['locationId'], 'name' => $best['assignment']['locationName'] ?? ''],
        ];
    }
    return [
        'allowed' => false,
        'restricted' => true,
        'override' => false,
        'code' => 'geo_out_of_range',
        'reason' => 'Access denied: you are approximately ' . round((float)($best['distance'] ?? 0)) . ' m from "' . ($best['assignment']['locationName'] ?? 'your authorized location') . '", outside the allowed ' . (int)($best['radius'] ?? 2000) . ' m radius. Move closer to the authorized location or request a management override.',
        'distanceMeters' => round((float)($best['distance'] ?? 0), 2),
        'radiusMeters' => (int)($best['radius'] ?? 2000),
        'validationId' => $validationId,
    ];
}

function oxyfitGeoRequireSales(PDO $db, array $user, ?array $body = null): array {
    $res = oxyfitGeoEvaluate($db, $user, 'sales_operation', oxyfitGeoReadPayload($body));
    if (empty($res['allowed'])) {
        logAudit('geolocation', 'access_denied', 'user', (string)($user['id'] ?? ''), (string)($res['reason'] ?? 'Geo restriction denied'), ['purpose' => 'sales_operation', 'code' => $res['code'] ?? '', 'validationId' => $res['validationId'] ?? ''], $user);
        throw new GeoRestrictionException((string)$res['reason'], $res);
    }
    return $res;
}

function oxyfitGeoLoginCheck(PDO $db, array $userRow, array $body = []): array {
    if (!is_array($body)) $body = [];
    $res = oxyfitGeoEvaluate($db, $userRow, 'login', oxyfitGeoReadPayload($body));
    if (empty($res['allowed'])) {
        logAudit('geolocation', 'login_denied', 'user', (string)($userRow['id'] ?? ''), (string)($res['reason'] ?? 'Geo login restriction denied'), ['purpose' => 'login', 'code' => $res['code'] ?? '', 'validationId' => $res['validationId'] ?? ''], $userRow);
        return ['allowed' => false, 'error' => (string)$res['reason'], 'code' => $res['code'] ?? 'geo_denied', 'geoRequired' => true, 'validationId' => $res['validationId'] ?? null];
    }
    return ['allowed' => true, 'override' => !empty($res['override']), 'validationId' => $res['validationId'] ?? null, 'restricted' => !empty($res['restricted'])];
}

function oxyfitGeoGrantConsent(PDO $db, array $user, string $version = '2026-12', string $purpose = 'Geofenced salesperson login and sales operations'): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $userId = (string)($user['id'] ?? '');
    $now = date('c');
    $db->prepare("INSERT INTO geo_consents (id, institutionId, userId, consentVersion, purpose, grantedAt, ipAddress) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([generateUuid('geoc'), $instId, $userId, $version, $purpose, $now, getClientIp()]);
    $db->prepare("UPDATE user_geo_assignments SET consentGivenAt = ?, consentVersion = ?, updatedAt = ? WHERE institutionId = ? AND userId = ? AND status = 'active'")
        ->execute([$now, $version, $now, $instId, $userId]);
    logAudit('geolocation', 'consent_granted', 'user', $userId, "Location processing consent recorded (v{$version}).", ['version' => $version, 'purpose' => $purpose], $user);
    return ['consentVersion' => $version, 'grantedAt' => $now];
}

/**
 * Stored coordinates are rounded to 3 decimals (about 110 m). The distance decision is made on the
 * precise reading before storage; the audit trail only needs the distance, accuracy and rough area.
 */
function oxyfitGeoCoarse($value): ?float {
    return is_numeric($value) ? round((float)$value, 3) : null;
}

const OXYFIT_GEO_COORDINATE_RETENTION_DAYS = 90;
const OXYFIT_GEO_EXCEPTION_REQUEST_WINDOW_SECONDS = 900;

/** Clears stored coordinates older than the retention period; the audit rows themselves are kept. */
function oxyfitGeoPurgeOldCoordinates(PDO $db): int {
    $cutoff = gmdate('c', time() - OXYFIT_GEO_COORDINATE_RETENTION_DAYS * 86400);
    $st = $db->prepare("UPDATE geo_validation_log SET latitude = NULL, longitude = NULL WHERE createdAt < ? AND (latitude IS NOT NULL OR longitude IS NOT NULL)");
    $st->execute([$cutoff]);
    return $st->rowCount();
}

/**
 * A salesperson refused at sign-in asks for an exception. The validation id is only returned after the
 * password was verified, so it identifies the requester without a session; it must belong to a denied
 * login attempt from the last 15 minutes and can be used once.
 */
function oxyfitGeoExceptionRequestCreate(PDO $db, string $validationId, string $reason): array {
    $reason = trim(preg_replace('/\s+/', ' ', strip_tags($reason)));
    if (mb_strlen($reason) < 10 || mb_strlen($reason) > 500) throw new InvalidArgumentException('Explain the reason in 10 to 500 characters.');
    $st = $db->prepare("SELECT * FROM geo_validation_log WHERE id = ? LIMIT 1");
    $st->execute([$validationId]);
    $log = $st->fetch(PDO::FETCH_ASSOC);
    $created = $log ? strtotime((string)$log['createdAt']) : false;
    if (!$log || (string)$log['purpose'] !== 'login' || in_array((string)$log['result'], ['allowed', 'override'], true)
        || $created === false || time() - $created > OXYFIT_GEO_EXCEPTION_REQUEST_WINDOW_SECONDS || empty($log['userId'])) {
        throw new InvalidArgumentException('This sign-in attempt cannot be used for an exception request. Sign in again and request it straight after the refusal.');
    }
    $dup = $db->prepare("SELECT id, status FROM geo_exception_requests WHERE validationId = ? LIMIT 1");
    $dup->execute([$validationId]);
    if ($existing = $dup->fetch(PDO::FETCH_ASSOC)) return ['id' => (string)$existing['id'], 'status' => (string)$existing['status'], 'duplicate' => true];
    $instId = (string)$log['institutionId'];
    $userId = (string)$log['userId'];
    $pending = $db->prepare("SELECT COUNT(*) FROM geo_exception_requests WHERE institutionId = ? AND userId = ? AND status = 'pending'");
    $pending->execute([$instId, $userId]);
    if ((int)$pending->fetchColumn() >= 3) throw new InvalidArgumentException('You already have pending exception requests. Ask your manager to review them.');
    $u = $db->prepare("SELECT id, username, name, role, branchId FROM users WHERE id = ? AND institutionId = ? LIMIT 1");
    $u->execute([$userId, $instId]);
    $requester = $u->fetch(PDO::FETCH_ASSOC);
    if (!$requester) throw new InvalidArgumentException('This sign-in attempt cannot be used for an exception request.');
    $id = generateUuid('geoexc');
    $now = gmdate('c');
    $db->prepare("INSERT INTO geo_exception_requests (id, institutionId, userId, branchId, validationId, purpose, reason, status, distanceMeters, accuracyMeters, ipAddress, requestedAt) VALUES (?, ?, ?, ?, ?, 'login', ?, 'pending', ?, ?, ?, ?)")
        ->execute([$id, $instId, $userId, (string)($requester['branchId'] ?? ''), $validationId, $reason, $log['distanceMeters'], $log['accuracyMeters'], getClientIp(), $now]);
    logAudit('geolocation', 'exception_requested', 'geo_exception_request', $id, "Location exception requested by @{$requester['username']}: {$reason}",
        ['validationId' => $validationId, 'distanceMeters' => $log['distanceMeters'], 'reason' => (string)$log['reason']],
        ['id' => $userId, 'username' => (string)$requester['username'], 'name' => (string)$requester['name'], 'role' => (string)$requester['role']], $instId, (string)($requester['branchId'] ?? ''));
    return ['id' => $id, 'status' => 'pending', 'duplicate' => false];
}

function oxyfitGeoExceptionRequestList(PDO $db, array $user, string $status = 'pending'): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $params = [$instId];
    $where = 'r.institutionId = ?';
    if ($status !== 'all') {
        $where .= ' AND r.status = ?';
        $params[] = in_array($status, ['pending', 'approved', 'rejected'], true) ? $status : 'pending';
    }
    $st = $db->prepare("SELECT r.id, r.userId, r.branchId, r.reason, r.status, r.distanceMeters, r.accuracyMeters, r.requestedAt, r.decidedAt, r.decisionNote, r.overrideExpiresAt,
            u.name AS userName, u.username, d.name AS decidedByName
        FROM geo_exception_requests r LEFT JOIN users u ON u.id = r.userId LEFT JOIN users d ON d.id = r.decidedBy
        WHERE {$where} ORDER BY r.requestedAt DESC LIMIT 200");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    return array_values(array_filter($rows, static fn($r) => (string)$r['branchId'] === '' || getBranchAccessError($user, (string)$r['branchId'], $instId) === null));
}

function oxyfitGeoExceptionRequestDecide(PDO $db, array $user, string $id, string $decision, array $body): array {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    if (!in_array($decision, ['approve', 'reject'], true)) throw new InvalidArgumentException('Unknown decision.');
    $st = $db->prepare("SELECT * FROM geo_exception_requests WHERE id = ? AND institutionId = ? LIMIT 1");
    $st->execute([$id, $instId]);
    $req = $st->fetch(PDO::FETCH_ASSOC);
    if (!$req) throw new RuntimeException('Exception request not found.');
    if ((string)$req['branchId'] !== '' && getBranchAccessError($user, (string)$req['branchId'], $instId) !== null) throw new RuntimeException('Exception request not found.');
    if ((string)$req['userId'] === (string)($user['id'] ?? '')) throw new RuntimeException('403 Forbidden. You cannot decide your own exception request.');
    if ($req['status'] !== 'pending') throw new InvalidArgumentException('This request has already been decided.');
    $note = trim(oxyfitSafeText($body['note'] ?? '', 500));
    $now = gmdate('c');
    $overrideId = null;
    $expiresAt = null;
    if ($decision === 'approve') {
        $hours = (int)($body['hours'] ?? 8);
        if ($hours < 1 || $hours > 72) throw new InvalidArgumentException('Approve the exception for 1 to 72 hours.');
        $expiresAt = gmdate('c', time() + $hours * 3600);
        $overrideId = generateUuid('geoovr');
    } elseif (mb_strlen($note) < 3) {
        throw new InvalidArgumentException('Give a short reason for rejecting the request.');
    }
    $status = $decision === 'approve' ? 'approved' : 'rejected';
    dbRunInTransactionOn($db, function (PDO $tx) use ($id, $status, $user, $now, $note, $overrideId, $expiresAt, $instId, $req) {
        $upd = $tx->prepare("UPDATE geo_exception_requests SET status = ?, decidedBy = ?, decidedAt = ?, decisionNote = ?, overrideId = ?, overrideExpiresAt = ? WHERE id = ? AND status = 'pending'");
        $upd->execute([$status, (string)($user['id'] ?? ''), $now, $note, $overrideId, $expiresAt, $id]);
        if ($upd->rowCount() !== 1) throw new InvalidArgumentException('This request has already been decided.');
        if ($overrideId !== null) {
            $tx->prepare("INSERT INTO geo_override_exceptions (id, institutionId, userId, grantedBy, reason, scope, expiresAt, status, createdAt) VALUES (?, ?, ?, ?, ?, 'login', ?, 'active', ?)")
                ->execute([$overrideId, $instId, $req['userId'], (string)($user['id'] ?? ''), 'Exception request ' . $id . ': ' . $req['reason'] . ($note !== '' ? ' — ' . $note : ''), $expiresAt, $now]);
        }
    });
    logAudit('geolocation', 'exception_' . $status, 'geo_exception_request', $id,
        "Location exception request {$status}" . ($expiresAt ? " until {$expiresAt}" : '') . ($note !== '' ? ": {$note}" : '.'),
        ['before' => ['status' => 'pending'], 'after' => ['status' => $status, 'overrideId' => $overrideId, 'expiresAt' => $expiresAt], 'requesterId' => $req['userId']],
        $user, $instId, (string)($req['branchId'] ?? ''));
    return ['id' => $id, 'status' => $status, 'overrideId' => $overrideId, 'expiresAt' => $expiresAt];
}
