<?php
require_once __DIR__ . '/services/alert_detection.php';
// OxyFit - Application Helper Functions, Audit Logging & Utilities

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_categories.php';
foreach ([__DIR__ . '/../config/_domains.php', __DIR__ . '/../public/_domains.php'] as $oxyDomainFile) {
    if (is_file($oxyDomainFile)) { require_once $oxyDomainFile; break; }
}

function jsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    // Compress large bodies when the client accepts gzip and nothing upstream already compresses.
    if (strlen((string)$json) > 8192 && !headers_sent() && function_exists('gzencode') && (int)ob_get_length() === 0
        && !filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOLEAN)
        && stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') !== false) {
        $gz = gzencode((string)$json, 5);
        if ($gz !== false) {
            header('Content-Encoding: gzip');
            header('Vary: Accept-Encoding');
            header('Content-Length: ' . strlen($gz));
            echo $gz;
            exit;
        }
    }
    echo $json;
    exit;
}

/**
 * " AND COALESCE(alias.isDemo, 0) = 0" for tables that carry demo markers, so reports, exports and
 * finance totals never count demo records; empty for tables without the column.
 */
function oxyfitExcludeDemoSql(string $table, string $alias = ''): string {
    static $hasMarker = [];
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || ($alias !== '' && !preg_match('/^[A-Za-z0-9_]+$/', $alias))) return '';
    if (!array_key_exists($table, $hasMarker)) {
        $hasMarker[$table] = false;
        try {
            $db = getDB();
            if ($db) {
                $cols = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? $db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN)
                    : array_column($db->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
                $hasMarker[$table] = in_array('isDemo', $cols, true);
            }
        } catch (Throwable $e) {}
    }
    return $hasMarker[$table] ? ' AND COALESCE(' . ($alias !== '' ? $alias . '.' : '') . 'isDemo, 0) = 0' : '';
}

/** Message safe to return to clients: database errors are logged and replaced with a generic message. */
function oxyfitPublicErrorMessage(Throwable $e): string {
    if ($e instanceof PDOException) {
        error_log('[DB Exception] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        return 'A database error occurred. Please try again or contact support.';
    }
    return $e->getMessage();
}

function jsonError($message, $statusCode = 400, $extra = []) {
    if ((int)$statusCode === 403 && stripos((string)$message, 'cross-tenant') !== false && function_exists('oxyfitAlertAuditSignal')) {
        oxyfitAlertAuditSignal('security', 'cross_tenant_denied', '', '', (string)getClientIp(), []);
    }
    if ((int)$statusCode === 429 && PHP_SAPI !== 'cli' && !headers_sent()) {
        $retry = max(1, (int)($extra['retryAfter'] ?? 60));
        $extra['retryAfter'] = $retry;
        header('Retry-After: ' . $retry);
    }
    jsonResponse(array_merge(['success' => false, 'error' => $message], $extra), $statusCode);
}

function getJsonBody() {
    $raw = file_get_contents('php://input');
    if (empty($raw)) return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function getClientIp() {
    // Only trust X-Forwarded-For when the direct peer is a proxy the operator listed in
    // OXYFIT_TRUSTED_PROXIES or a reverse proxy on the same host (loopback). Arbitrary private
    // LAN peers are not trusted, which would let any local client spoof the rate-limit IP.
    $remote = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $trusted = array_filter(array_map('trim', explode(',', (string)(getenv('OXYFIT_TRUSTED_PROXIES') ?: ''))));
    $isTrusted = static function (string $ip) use ($trusted): bool {
        return in_array($ip, $trusted, true) || $ip === '::1' || $ip === '0:0:0:0:0:0:0:1' || strpos($ip, '127.') === 0;
    };
    $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($xff === '' || !$isTrusted($remote)) {
        return $remote;
    }
    // Proxies append the peer they saw, so everything left of the last trusted hop is client-supplied.
    // The client address is the rightmost entry that is not itself a trusted proxy.
    $hops = array_reverse(array_map('trim', explode(',', $xff)));
    foreach ($hops as $hop) {
        if (!filter_var($hop, FILTER_VALIDATE_IP)) {
            return $remote;
        }
        if (!$isTrusted($hop)) {
            return $hop;
        }
    }
    return $remote;
}

// ==========================================
// CSRF Protection (Double-Submit Cookie + Header)
// ==========================================
function getOrCreateCsrfToken($rotate = false) {
    $existing = (string)($_COOKIE['oxyfit_csrf'] ?? '');
    if (!$rotate && preg_match('/^[a-f0-9]{64}$/', $existing)) {
        return $existing;
    }
    $token = bin2hex(random_bytes(32));
    if (php_sapi_name() !== 'cli' && !headers_sent()) {
        $secure = function_exists('oxyfit_is_https') ? oxyfit_is_https() : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        @setcookie('oxyfit_csrf', $token, [
            'expires' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => false,
            'samesite' => 'Lax'
        ]);
        header('X-CSRF-Token: ' . $token);
    }
    $_COOKIE['oxyfit_csrf'] = $token;
    return $token;
}

/**
 * True when a cookie-less request from the OxyFit product website (its own domain) targets one
 * of the public website endpoints. Extra origins: OXYFIT_PRODUCT_SITE_ORIGINS (comma separated).
 */
function oxyfitIsProductWebsiteRequest(): bool {
    $origin = rtrim(trim((string)($_SERVER['HTTP_ORIGIN'] ?? '')), '/');
    if ($origin === '' || !empty($_COOKIE['oxyfit_session'])) return false;
    $domain = oxyfitDomainConfig();
    $allowed = [$domain['publicUrl'], 'https://' . $domain['publicBareHost']];
    foreach (explode(',', (string)(getenv('OXYFIT_PRODUCT_SITE_ORIGINS') ?: '')) as $extra) {
        $extra = rtrim(trim($extra), '/');
        if ($extra !== '') $allowed[] = $extra;
    }
    if (!in_array(strtolower($origin), array_map('strtolower', array_unique($allowed)), true)) return false;
    $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
    return (bool)preg_match('#/api/public/(form-token|contact|enquiry|bug-report|pricing/quote|forms/submit)/?$#', $path);
}

function oxyfitRequestOriginMatches($origin) {
    $origin = trim((string)$origin);
    if ($origin === '') return false;
    $parts = @parse_url($origin);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return false;
    if (!empty($parts['user']) || !empty($parts['pass'])) return false;
    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') return false;
    $host = trim(strtolower((string)$parts['host']), '[]');
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
    $hostHeader = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($hostHeader === '') return false;
    $serverHost = $hostHeader;
    $serverPort = null;
    if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $hostHeader, $m)) {
        $serverHost = $m[1];
        $serverPort = isset($m[2]) ? (int)$m[2] : null;
    } elseif (substr_count($hostHeader, ':') === 1) {
        [$h, $pt] = explode(':', $hostHeader, 2);
        $serverHost = $h;
        $serverPort = ctype_digit($pt) ? (int)$pt : null;
    }
    $https = function_exists('oxyfit_is_https')
        ? oxyfit_is_https()
        : (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
    $serverScheme = $https ? 'https' : 'http';
    $serverPortEff = $serverPort !== null ? $serverPort : ($serverScheme === 'https' ? 443 : 80);
    return $host === trim($serverHost, '[]') && $scheme === $serverScheme && $port === $serverPortEff;
}

function verifyCsrfRequest() {
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return true;
    }
    // Explicit Bearer-token API calls are not ambient-credential (no CSRF vector).
    // Reject the bypass when the header merely repeats the session cookie token.
    $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($authHeader, 'Bearer ') === 0) {
        $bearer = trim(substr($authHeader, 7));
        $sessionCookie = (string)($_COOKIE['oxyfit_session'] ?? '');
        if ($bearer !== '' && !($sessionCookie !== '' && hash_equals($sessionCookie, $bearer))) {
            return true;
        }
    }
    // Cookie-authenticated browser requests MUST present matching CSRF header
    $hasSessionCookie = !empty($_COOKIE['oxyfit_session']);
    if ($hasSessionCookie) {
        $cookieToken = (string)($_COOKIE['oxyfit_csrf'] ?? '');
        $headerToken = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($cookieToken !== '' && $headerToken !== '' && hash_equals($cookieToken, $headerToken)) {
            return true;
        }
        return false;
    }
    // Unauthenticated mutations: enforce same-origin when browser supplies Origin/Referer
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '' && oxyfitIsProductWebsiteRequest()) {
        return true;
    }
    if ($origin !== '') {
        if (!oxyfitRequestOriginMatches($origin)) {
            return false;
        }
    }
    return true;
}

function getClientUserAgent() {
    return substr($_SERVER['HTTP_USER_AGENT'] ?? 'CLI/Unknown', 0, 250);
}

// Rate Limiting Helper (Database-backed sliding window)
function isRateLimitExceeded($key, $maxHits = 20, $windowSeconds = 60) {
    $db = getDB();
    if (!$db) return false;
    $now = time();
    try {
        $stmt = $db->prepare("SELECT hits, windowStart FROM rate_limits WHERE rateKey = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if (!$row || ($now - (int)$row['windowStart']) >= $windowSeconds) {
            return false;
        }
        return ((int)$row['hits'] >= $maxHits);
    } catch (Throwable $e) {
        return false;
    }
}

function rateLimitRetryAfter($key, $windowSeconds = 60) {
    $db = getDB();
    if (!$db) return (int)$windowSeconds;
    try {
        $stmt = $db->prepare("SELECT windowStart FROM rate_limits WHERE rateKey = ?");
        $stmt->execute([$key]);
        $start = $stmt->fetchColumn();
        return $start === false ? 1 : max(1, (int)$start + (int)$windowSeconds - time());
    } catch (Throwable $e) {
        return (int)$windowSeconds;
    }
}

function clearRateLimit($key) {
    $db = getDB();
    if (!$db) return;
    try {
        $db->prepare("DELETE FROM rate_limits WHERE rateKey = ?")->execute([$key]);
    } catch (Throwable $e) {}
}

function checkRateLimit($key, $maxHits = 20, $windowSeconds = 60) {
    $db = getDB();
    if (!$db) return true;
    $now = time();
    try {
        $stmt = $db->prepare("SELECT hits, windowStart FROM rate_limits WHERE rateKey = ?");
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if (!$row || ($now - (int)$row['windowStart']) >= $windowSeconds) {
            $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? "REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)"
                : "INSERT OR REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)";
            $db->prepare($sql)->execute([$key, $now]);
            return true;
        }
        if ((int)$row['hits'] >= $maxHits) {
            return false;
        }
        $db->prepare("UPDATE rate_limits SET hits = hits + 1 WHERE rateKey = ?")->execute([$key]);
        return true;
    } catch (Throwable $e) {
        return true;
    }
}

// ==========================================================================
// INVISIBLE FORM PROTECTION
// Signed, expiring form tokens combined with honeypot fields, CSRF and
// server-side rate limiting. No visible puzzle or arithmetic challenge is used.
// ==========================================================================
function oxyfitBase64UrlEncode($data) {
    return rtrim(strtr(base64_encode((string)$data), '+/', '-_'), '=');
}

function oxyfitBase64UrlDecode($data) {
    $pad = strlen((string)$data) % 4;
    if ($pad) $data .= str_repeat('=', 4 - $pad);
    return base64_decode(strtr((string)$data, '-_', '+/'), true);
}

function oxyfitAllowedFormTokenScopes() {
    return ['public', 'auth', 'support', 'admission', 'belt_exam', 'custom_form', 'bug_report', 'contact', 'quote', 'login', 'password_reset'];
}

function oxyfitFormTokenSecret() {
    return oxyfitGetAppKey();
}

function oxyfitIssueFormToken($scope = 'public') {
    $scope = strtolower(trim((string)$scope));
    if (!in_array($scope, oxyfitAllowedFormTokenScopes(), true)) $scope = 'public';
    $now = time();
    $payload = [
        'v' => 1,
        'scope' => $scope,
        'iat' => $now,
        'exp' => $now + 1800,
        'nonce' => bin2hex(random_bytes(12)),
    ];
    $body = oxyfitBase64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $sig = oxyfitBase64UrlEncode(hash_hmac('sha256', $body, oxyfitFormTokenSecret(), true));
    return [
        'success' => true,
        'formToken' => $body . '.' . $sig,
        'expiresIn' => 1800,
        'scope' => $scope,
    ];
}

function oxyfitParseFormToken($token) {
    $token = trim((string)$token);
    if ($token === '' || substr_count($token, '.') !== 1) return null;
    [$body, $sig] = explode('.', $token, 2);
    if ($body === '' || $sig === '') return null;
    $expected = oxyfitBase64UrlEncode(hash_hmac('sha256', $body, oxyfitFormTokenSecret(), true));
    if (!hash_equals($expected, $sig)) return null;
    $raw = oxyfitBase64UrlDecode($body);
    if (!is_string($raw)) return null;
    $payload = json_decode($raw, true);
    if (!is_array($payload) || (int)($payload['v'] ?? 0) !== 1) return null;
    $now = time();
    $iat = (int)($payload['iat'] ?? 0);
    $exp = (int)($payload['exp'] ?? 0);
    if ($iat <= 0 || $exp <= 0 || $exp < $now || $exp > $now + 3600 || $iat > $now + 120) return null;
    if (!in_array((string)($payload['scope'] ?? ''), oxyfitAllowedFormTokenScopes(), true)) return null;
    return $payload;
}

function oxyfitVerifyFormToken($token, $scope = 'public') {
    $payload = oxyfitParseFormToken($token);
    if (!$payload) return false;
    $expectedScope = strtolower(trim((string)$scope));
    $actualScope = (string)($payload['scope'] ?? '');
    return $actualScope === $expectedScope || $actualScope === 'public';
}

function oxyfitHoneypotTriggered(array $body) {
    foreach (['website', '_hp', 'company_website', 'fax'] as $field) {
        if (isset($body[$field]) && trim((string)$body[$field]) !== '') return true;
    }
    return false;
}

/**
 * Validate invisible form protection for a request body.
 * Returns true when valid. When invalid, $fieldErrors receives a user-safe field error.
 */
function oxyfitValidateFormProtection(array $body, $scope = 'public', array &$fieldErrors = []) {
    if (oxyfitHoneypotTriggered($body)) {
        $fieldErrors['formToken'] = 'Submission could not be verified.';
        return false;
    }
    $token = (string)($body['formToken'] ?? ($body['form_token'] ?? ''));
    if ($token === '' || !oxyfitVerifyFormToken($token, $scope)) {
        $fieldErrors['formToken'] = 'Your form session expired. Please refresh the page and try again.';
        return false;
    }
    return true;
}

// Ecosystem ID Format Configuration & Generator (e.g. OXYFITB001STDYYYYMM001)
function getDefaultEcosystemIdConfig() {
    return [
        'orgPrefix' => 'OXYFIT',
        'branchPrefix' => 'B',
        'branchDigits' => 3,
        'dateFormat' => 'YYYYMM',
        'seqDigits' => 3,
        'entities' => [
            'staff' => 'STF',
            'student' => 'STD',
            'ticket' => 'TKT',
            'admission' => 'ADM',
            'exam' => 'EXM',
            'invoice' => 'INV',
            'expense' => 'EXP',
            'ledger' => 'LED',
            'salary' => 'SAL',
            'enquiry' => 'ENQ'
        ]
    ];
}

function getEcosystemIdConfig(?PDO $db = null) {
    $cfg = getDefaultEcosystemIdConfig();
    $db = $db ?: getDB();
    if ($db) {
        try {
            $raw = $db->query("SELECT `value` FROM config WHERE `key` = 'id_format_config' LIMIT 1")->fetchColumn();
            if ($raw) {
                $decoded = json_decode((string)$raw, true);
                if (is_array($decoded)) {
                    $cfg['orgPrefix'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($decoded['orgPrefix'] ?? $cfg['orgPrefix']))) ?: 'OXYFIT';
                    $cfg['branchPrefix'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($decoded['branchPrefix'] ?? $cfg['branchPrefix']))) ?: 'B';
                    $cfg['branchDigits'] = max(1, min(5, (int)($decoded['branchDigits'] ?? $cfg['branchDigits'])));
                    $df = strtoupper(trim((string)($decoded['dateFormat'] ?? $cfg['dateFormat'])));
                    $cfg['dateFormat'] = in_array($df, ['YYYYMM', 'YYYY', 'YYMM', 'YYYYMMDD', 'NONE'], true) ? $df : 'YYYYMM';
                    $cfg['seqDigits'] = max(2, min(6, (int)($decoded['seqDigits'] ?? $cfg['seqDigits'])));
                    if (!empty($decoded['entities']) && is_array($decoded['entities'])) {
                        foreach ($cfg['entities'] as $k => $defCode) {
                            $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($decoded['entities'][$k] ?? $defCode)));
                            if ($v !== '') $cfg['entities'][$k] = $v;
                        }
                    }
                }
            }
        } catch (Throwable $e) {}
    }
    return $cfg;
}

function saveEcosystemIdConfig(PDO $db, array $input) {
    $base = getEcosystemIdConfig($db);
    if (isset($input['orgPrefix'])) {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$input['orgPrefix']));
        if ($v !== '') $base['orgPrefix'] = substr($v, 0, 10);
    }
    if (isset($input['branchPrefix'])) {
        $v = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$input['branchPrefix']));
        $base['branchPrefix'] = substr($v, 0, 6);
    }
    if (isset($input['branchDigits'])) {
        $base['branchDigits'] = max(1, min(5, (int)$input['branchDigits']));
    }
    if (isset($input['dateFormat'])) {
        $df = strtoupper(trim((string)$input['dateFormat']));
        $base['dateFormat'] = in_array($df, ['YYYYMM', 'YYYY', 'YYMM', 'YYYYMMDD', 'NONE'], true) ? $df : 'YYYYMM';
    }
    if (isset($input['seqDigits'])) {
        $base['seqDigits'] = max(2, min(6, (int)$input['seqDigits']));
    }
    if (!empty($input['entities']) && is_array($input['entities'])) {
        foreach ($base['entities'] as $k => $cur) {
            if (isset($input['entities'][$k])) {
                $ev = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$input['entities'][$k]));
                if ($ev !== '') $base['entities'][$k] = substr($ev, 0, 8);
            }
        }
    }
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $replacePrefix = $driver === 'mysql' ? 'REPLACE INTO' : 'INSERT OR REPLACE INTO';
    $db->prepare("{$replacePrefix} config (`key`, `value`) VALUES ('id_format_config', ?)")
       ->execute([json_encode($base)]);
    return $base;
}

function resolveBranchSerialCode(?PDO $db, $branchId = 'HQ', $institutionId = 'inst_default', ?array $cfg = null) {
    $cfg = $cfg ?: getEcosystemIdConfig($db);
    $bPrefix = $cfg['branchPrefix'] ?? 'B';
    $bDigits = (int)($cfg['branchDigits'] ?? 3);
    $cleanBranch = trim((string)$branchId);
    if ($cleanBranch === '' || strcasecmp($cleanBranch, 'all') === 0) {
        if (!function_exists('oxyfitResolveDefaultBranchId')) {
            require_once __DIR__ . '/services/identifiers.php';
        }
        if (function_exists('oxyfitResolveDefaultBranchId')) {
            $cleanBranch = oxyfitResolveDefaultBranchId($db, $institutionId);
        } else {
            $cleanBranch = 'HQ';
        }
    }
    $db = $db ?: getDB();
    if ($db) {
        try {
            $st = $db->prepare("SELECT id, code, serialCode FROM branches WHERE (code = ? OR id = ?) AND institutionId = ? LIMIT 1");
            $st->execute([$cleanBranch, $cleanBranch, $institutionId]);
            $row = $st->fetch();
            if ($row && !empty($row['serialCode'])) {
                $sc = strtoupper(trim((string)$row['serialCode']));
                if (preg_match('/(\d+)$/', $sc, $m)) {
                    return $bPrefix . str_pad((string)((int)$m[1]), $bDigits, '0', STR_PAD_LEFT);
                }
                return $sc;
            }
            $all = $db->query("SELECT id, code, serialCode FROM branches ORDER BY CASE WHEN UPPER(code) = 'HQ' OR id = 'HQ' THEN 0 ELSE 1 END ASC, createdAt ASC, id ASC")->fetchAll();
            foreach ($all as $idx => $b) {
                if (strcasecmp((string)$b['code'], $cleanBranch) === 0 || strcasecmp((string)$b['id'], $cleanBranch) === 0) {
                    $num = $idx + 1;
                    $serial = $bPrefix . str_pad((string)$num, $bDigits, '0', STR_PAD_LEFT);
                    try { $db->prepare("UPDATE branches SET serialCode = ? WHERE id = ?")->execute([$serial, $b['id']]); } catch (Throwable $ue) {}
                    return $serial;
                }
            }
        } catch (Throwable $e) {}
    }
    if (preg_match('/^B(\d+)$/i', $cleanBranch, $m)) {
        return $bPrefix . str_pad((string)((int)$m[1]), $bDigits, '0', STR_PAD_LEFT);
    }
    return $bPrefix . str_pad('1', $bDigits, '0', STR_PAD_LEFT);
}

function buildEcosystemDateSegment($dateFormat) {
    switch (strtoupper((string)$dateFormat)) {
        case 'YYYY': return date('Y');
        case 'YYMM': return date('ym');
        case 'YYYYMMDD': return date('Ymd');
        case 'NONE': return '';
        case 'YYYYMM':
        default: return date('Ym');
    }
}

function generateFormattedEcosystemId(?PDO $db, $entityKey, $branchId = 'HQ', $institutionId = 'inst_default') {
    $db = $db ?: getDB();
    $cfg = getEcosystemIdConfig($db);
    $org = $cfg['orgPrefix'] ?? 'OXYFIT';
    $branchSeg = resolveBranchSerialCode($db, $branchId, $institutionId ?: 'inst_default', $cfg);
    $entCode = $cfg['entities'][$entityKey] ?? strtoupper(substr($entityKey, 0, 3));
    $dateSeg = buildEcosystemDateSegment($cfg['dateFormat'] ?? 'YYYYMM');
    $seqDigits = max(2, min(6, (int)($cfg['seqDigits'] ?? 3)));
    $prefix = "{$org}{$branchSeg}{$entCode}{$dateSeg}";

    $tableMap = [
        'student' => ['students', 'studentId'],
        'staff' => ['users', 'staffId'],
        'ticket' => ['support_tickets', 'ticketId'],
        'admission' => ['pending_admissions', 'applicationId'],
        'exam' => ['belt_exams', 'examAppId'],
        'invoice' => ['financials', 'invoiceId'],
        'expense' => ['expenses', 'expenseId'],
        'ledger' => ['financial_ledger', 'entryNo'],
        'salary' => ['staff_salaries', 'invoiceId'],
        'enquiry' => ['enquiries', 'enquiryId']
    ];

    $maxSeq = 0;
    if ($db && isset($tableMap[$entityKey])) {
        [$tbl, $col] = $tableMap[$entityKey];
        try {
            $stmt = $db->prepare("SELECT {$col} FROM {$tbl} WHERE {$col} LIKE ?");
            $stmt->execute([$prefix . '%']);
            foreach ($stmt->fetchAll() as $r) {
                $val = (string)($r[$col] ?? '');
                if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/i', $val, $m)) {
                    $num = (int)$m[1];
                    if ($num > $maxSeq) $maxSeq = $num;
                }
            }
        } catch (Throwable $e) {}
    }

    return $prefix . str_pad((string)($maxSeq + 1), $seqDigits, '0', STR_PAD_LEFT);
}

// ID Generators
function generateUuid($prefix = 'id') {
    return $prefix . '_' . bin2hex(random_bytes(8));
}

function generateStudentId($institutionId = 'inst_default', $branchId = 'HQ') {
    if (!function_exists('oxyfitGenerateEntityId')) {
        require_once __DIR__ . '/services/identifiers.php';
    }
    return oxyfitGenerateEntityId(getDB(), 'student', $branchId, $institutionId);
}

function generateInvoiceNo($studentId = '', $branchId = 'HQ', $institutionId = 'inst_default') {
    if (!function_exists('oxyfitGenerateEntityId')) {
        require_once __DIR__ . '/services/identifiers.php';
    }
    return oxyfitGenerateEntityId(getDB(), 'invoice', $branchId, $institutionId);
}

function generateStaffId($branchId = 'HQ', $institutionId = 'inst_default') {
    if (!function_exists('oxyfitGenerateEntityId')) {
        require_once __DIR__ . '/services/identifiers.php';
    }
    return oxyfitGenerateEntityId(getDB(), 'staff', $branchId, $institutionId);
}

function generateStaffInvoiceNo($staffId = '', $branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'salary', $branchId, $institutionId);
}

function generateLedgerEntryNo($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'ledger', $branchId, $institutionId);
}

function generateAdmissionId($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'admission', $branchId, $institutionId);
}

function generateBeltExamId($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'exam', $branchId, $institutionId);
}

function generateExpenseId($branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId(getDB(), 'expense', $branchId, $institutionId);
}

function generateSlug($text) {
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));
    return ($slug ?: 'form') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
}

// Validate Optional or Required Email Strictly
function validateEmailValue($email, $required = false) {
    $email = trim((string)$email);
    if ($email === '') {
        return $required ? ['valid' => false, 'error' => 'Email address is required.', 'email' => ''] : ['valid' => true, 'email' => ''];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['valid' => false, 'error' => 'Please enter a valid email address.', 'email' => $email];
    }
    return ['valid' => true, 'email' => strtolower($email)];
}

// Validate Aadhaar (12 digits), PAN (10-char official format), Passport (1 letter + 7 digits)
function validateGovIdNumber($govIdType, $govIdNumber) {
    $type = strtolower(trim((string)$govIdType));
    $raw = strtoupper(trim((string)$govIdNumber));
    $compact = preg_replace('/\s+/', '', $raw);
    if ($compact === '') {
        return ['valid' => false, 'error' => 'Government ID Number is required.', 'normalized' => ''];
    }
    if (strpos($type, 'aadhaar') !== false || strpos($type, 'aadhar') !== false) {
        if (!preg_match('/^\d{12}$/', $compact)) {
            return ['valid' => false, 'error' => 'Aadhaar number must be exactly 12 digits (no letters or special characters).', 'normalized' => $compact];
        }
        return ['valid' => true, 'normalized' => $compact];
    }
    if (strpos($type, 'pan') !== false) {
        if (!preg_match('/^[A-Z]{3}[PCHFATBLJG][A-Z](?!0000)\d{4}[A-Z]$/', $compact)) {
            return ['valid' => false, 'error' => 'PAN must be 10 characters: 3 letters (AAA-ZZZ), 4th holder status (P/C/H/F/A/T/B/L/J/G), 5th surname initial, 4 sequential digits (0001-9999), and 1 check letter.', 'normalized' => $compact];
        }
        return ['valid' => true, 'normalized' => $compact];
    }
    if (strpos($type, 'passport') !== false) {
        if (!preg_match('/^[A-Z]\d{7}$/', $compact)) {
            return ['valid' => false, 'error' => 'Passport number must be 8 characters: 1 uppercase letter followed by 7 digits.', 'normalized' => $compact];
        }
        return ['valid' => true, 'normalized' => $compact];
    }
    return ['valid' => true, 'normalized' => $compact];
}

// Auto-generate Unique Username from Full Name
function generateUniqueUsername(?PDO $db, $fullName) {
    $clean = strtolower(trim((string)$fullName));
    $parts = preg_split('/\s+/', preg_replace('/[^a-z0-9\s]/', '', $clean));
    $parts = array_values(array_filter($parts ?: []));
    $base = count($parts) >= 2 ? ($parts[0] . '.' . $parts[count($parts) - 1]) : ($parts[0] ?? 'member');
    $base = substr(preg_replace('/[^a-z0-9.]/', '', $base), 0, 24) ?: 'member';
    if (in_array($base, ['root', 'admin', 'super_admin'], true)) {
        $base .= '.user';
    }
    if (!$db) {
        return $base . rand(10, 99);
    }
    $candidate = $base;
    $seq = 1;
    $chk = $db->prepare("SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?)");
    while (true) {
        $chk->execute([$candidate]);
        if ((int)$chk->fetchColumn() === 0 && !in_array($candidate, ['root', 'admin'], true)) {
            return $candidate;
        }
        $seq++;
        $candidate = substr($base, 0, 20) . $seq;
    }
}

// Unique Support Ticket ID Generator
function generateSupportTicketId(?PDO $db, $branchId = 'HQ', $institutionId = 'inst_default') {
    return generateFormattedEcosystemId($db ?: getDB(), 'ticket', $branchId, $institutionId);
}

// Activity Logging
function logActivity($title, $subtitle, $type = 'system', $user = '', $action = '', $institutionId = 'inst_default', $branchId = 'HQ', $userId = null, $isPrivateRoot = null) {
    $db = getDB();
    if (!$db) return;
    $id = (string)(time() . random_int(100, 999));
    $timestamp = date('d/m/Y, h:i A');
    if ($isPrivateRoot === null) {
        $isPrivateRoot = (strtolower(trim((string)$user)) === 'root' || $userId === 'root_0') ? 1 : 0;
    }
    try {
        $stmt = $db->prepare("INSERT INTO activity_logs (id, institutionId, branchId, userId, title, subtitle, timestamp, type, user, action, isRead, isPrivateRoot) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)");
        $stmt->execute([$id, $institutionId, $branchId, $userId, $title, $subtitle, $timestamp, $type, $user, $action, (int)$isPrivateRoot]);
    } catch (Throwable $e) {}
}

/**
 * Resolve a durable actor identity snapshot from the users table when possible.
 * Historical audits keep these snapshotted fields even if the account is later renamed.
 */
function resolveAuditActorSnapshot(?array $actor, ?PDO $db = null): array {
    $snapshot = [
        'id' => $actor['id'] ?? null,
        'username' => trim((string)($actor['username'] ?? 'system')) ?: 'system',
        'name' => trim((string)($actor['name'] ?? '')),
        'role' => trim((string)($actor['role'] ?? 'system')) ?: 'system',
        'institutionId' => $actor['institutionId'] ?? 'inst_default',
        'branchId' => $actor['activeBranchId'] ?? ($actor['branchId'] ?? oxyfitResolveDefaultBranchId($db, $actor['institutionId'] ?? null)),
    ];
    if (!$db || empty($snapshot['id'])) {
        return $snapshot;
    }
    try {
        $stmt = $db->prepare("SELECT id, username, name, role, institutionId, branchId FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(string)$snapshot['id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $snapshot['id'] = $row['id'];
            $snapshot['username'] = trim((string)($row['username'] ?? $snapshot['username'])) ?: $snapshot['username'];
            $snapshot['name'] = trim((string)($row['name'] ?? $snapshot['name']));
            $snapshot['role'] = trim((string)($row['role'] ?? $snapshot['role'])) ?: $snapshot['role'];
            if (empty($actor['institutionId'])) {
                $snapshot['institutionId'] = $row['institutionId'] ?? $snapshot['institutionId'];
            }
            if (empty($actor['activeBranchId']) && empty($actor['branchId'])) {
                $snapshot['branchId'] = $row['branchId'] ?? $snapshot['branchId'];
            }
        }
    } catch (Throwable $e) {
        // Keep in-memory actor fields if the lookup fails.
    }
    return $snapshot;
}

/**
 * Recursively redact credentials/secrets and neutralise log-injection characters before
 * persisting audit detail payloads.
 */
function oxyfitRedactAuditValue($value, int $depth = 0) {
    if ($depth > 6) return '[truncated]';
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $key = strtolower((string)$k);
            if (preg_match('/(password|passwd|secret|token|authorization|cookie|api[_-]?key|card|cvv|otp|mfa|refresh|private[_-]?key|credential)/', $key)) {
                $out[$k] = '[REDACTED]';
                continue;
            }
            $out[$k] = oxyfitRedactAuditValue($v, $depth + 1);
        }
        return $out;
    }
    if (is_string($value)) {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', $value);
        $clean = str_replace(["\r", "\n"], ' ', (string)$clean);
        if (strlen($clean) > 4000) $clean = substr($clean, 0, 4000) . '…';
        return $clean;
    }
    return $value;
}

// Comprehensive Audit Trail Logging
function logAudit($module, $action, $entityType, $entityId, $summary, $details = [], $actor = null, $institutionId = null, $branchId = null) {
    $db = getDB();
    if (!$db) return;
    $id = generateUuid('aud');
    $snap = resolveAuditActorSnapshot(is_array($actor) ? $actor : null, $db);
    $instId = $institutionId ?: ($snap['institutionId'] ?? 'inst_default');
    $brId = $branchId ?: ($snap['branchId'] ?? oxyfitResolveDefaultBranchId($db, $instId));
    $actorId = $snap['id'];
    $actorUsername = $snap['username'] ?? 'system';
    $actorName = $snap['name'] ?? '';
    $actorRole = $snap['role'] ?? 'system';
    $isPrivateRoot = (strtolower((string)$actorUsername) === 'root' || in_array(strtolower((string)$actorRole), ['root', 'super_admin'], true)) ? 1 : 0;

    $detailsArr = is_array($details) ? $details : ['note' => (string)$details];
    $rawStatus = $detailsArr['status'] ?? ($detailsArr['result'] ?? ($detailsArr['outcome'] ?? null));
    if ($rawStatus === null) {
        // Infer failure outcome from the action when caller omitted an explicit status.
        $rawStatus = preg_match('/fail|denied|reject|error|lock(?:ed|out)?|unauthor|forbidden|invalid/i', (string)$action) ? 'failure' : 'success';
    }
    $status = is_scalar($rawStatus) ? strtolower(trim((string)$rawStatus)) : 'success';
    if (!in_array($status, ['success', 'failure', 'failed', 'denied', 'pending', 'error'], true)) {
        $status = 'success';
    }
    if (in_array($status, ['failed', 'denied', 'error'], true)) {
        $status = 'failure';
    }
    $tz = 'UTC';
    $detailsArr = oxyfitRedactAuditValue($detailsArr);
    $detailsArr['actorSnapshot'] = [
        'userId' => $actorId,
        'username' => $actorUsername,
        'name' => $actorName,
        'role' => $actorRole,
        'institutionId' => $instId,
        'branchId' => $brId,
    ];
    $detailsArr['timezone'] = $detailsArr['timezone'] ?? $tz;
    $detailsArr['status'] = $status;
    $sessionHash = '';
    if (!empty($_SESSION['token'])) {
        $sessionHash = hash('sha256', (string)$_SESSION['token']);
    }
    if ($sessionHash !== '' && !isset($detailsArr['sessionId'])) {
        $detailsArr['sessionId'] = substr($sessionHash, 0, 16);
    }

    $meta = function_exists('oxyfitGeoClientMetadata') ? oxyfitGeoClientMetadata() : [
        'ip' => getClientIp(), 'userAgent' => getClientUserAgent(), 'browser' => null, 'os' => null, 'deviceClass' => null,
    ];
    $cleanSummary = str_replace(["\r", "\n"], ' ', preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', ' ', (string)$summary));
    if (strlen($cleanSummary) > 1000) $cleanSummary = substr($cleanSummary, 0, 1000) . '…';
    $requestId = (string)($GLOBALS['OXYFIT_REQUEST_ID'] ?? ($_SERVER['HTTP_X_REQUEST_ID'] ?? ''));
    if ($requestId === '' || !preg_match('/^[A-Za-z0-9_\-]{4,64}$/', $requestId)) {
        $requestId = bin2hex(random_bytes(8));
    }
    $authMethod = strtolower(trim((string)($detailsArr['authMethod'] ?? '')));
    if ($authMethod === '' && $module === 'auth') {
        $authMethod = str_contains(strtolower((string)$action), 'mfa') ? 'mfa' : ($module === 'auth' && str_contains(strtolower((string)$action), 'login') ? 'password' : '');
    }
    $gpsVerified = !empty($detailsArr['gpsVerified']) || !empty($GLOBALS['OXYFIT_LOGIN_GEO_RESULT']['restricted']) ? 1 : 0;
    if ($module !== 'alerts' && function_exists('oxyfitAlertAuditSignal')) {
        oxyfitAlertAuditSignal((string)$module, (string)$action, (string)$actorUsername, (string)$instId, (string)($meta['ip'] ?? ''), $detailsArr);
    }

    try {
        $cols = 'id, institutionId, branchId, actorUserId, actorUsername, actorRole, module, action, entityType, entityId, summary, detailsJson, ipAddress, userAgent, isPrivateRoot, createdAt';
        $vals = [
            $id, $instId, $brId, $actorId, $actorUsername, $actorRole,
            $module, $action, $entityType, (string)$entityId, $cleanSummary,
            json_encode($detailsArr, JSON_UNESCAPED_UNICODE),
            $meta['ip'], $meta['userAgent'], $isPrivateRoot, gmdate('c')
        ];
        // Prefer enriched columns when migration has added them.
        try {
            $db->prepare("INSERT INTO audit_logs (id, institutionId, branchId, actorUserId, actorUsername, actorName, actorRole, module, action, entityType, entityId, summary, detailsJson, status, timezone, sessionHash, browser, os, deviceClass, authMethod, ipLocation, gpsVerified, geoValidationId, requestId, entityRef, ipAddress, userAgent, isPrivateRoot, createdAt, beforeJson, afterJson) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    $id, $instId, $brId, $actorId, $actorUsername, $actorName, $actorRole,
                    $module, $action, $entityType, (string)$entityId, $cleanSummary,
                    json_encode($detailsArr, JSON_UNESCAPED_UNICODE),
                    $status, $tz, $sessionHash ?: null, $meta['browser'] ?? null, $meta['os'] ?? null, $meta['deviceClass'] ?? null,
                    $authMethod ?: null, $detailsArr['ipLocation'] ?? null, $gpsVerified,
                    $detailsArr['geoValidationId'] ?? ($GLOBALS['OXYFIT_LOGIN_GEO_RESULT']['validationId'] ?? null),
                    $requestId, $detailsArr['entityRef'] ?? null,
                    $meta['ip'], $meta['userAgent'], $isPrivateRoot, gmdate('c'),
                    isset($detailsArr['before']) ? json_encode($detailsArr['before'], JSON_UNESCAPED_UNICODE) : null,
                    isset($detailsArr['after']) ? json_encode($detailsArr['after'], JSON_UNESCAPED_UNICODE) : null
                ]);
            return;
        } catch (Throwable $colErr) {
            // Fall back to legacy schema.
        }
        $stmt = $db->prepare("INSERT INTO audit_logs ({$cols}) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute($vals);
    } catch (Throwable $e) {
        error_log('[Audit Log Warning] ' . $e->getMessage());
    }
}

// Validate External HTTP/HTTPS URL Strictly (blocks SSRF against private/loopback/link-local IPs).
// $resolveDns = false is only for links the server never fetches (rendered hrefs that were fully validated
// when saved): it keeps the syntax, scheme, localhost and IP-literal checks but skips DNS, which has no timeout.
function isSafeExternalHttpUrl($url, $requireHttps = false, $resolveDns = true) {
    $url = trim((string)$url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if ($requireHttps ? ($scheme !== 'https') : !in_array($scheme, ['http', 'https'], true)) {
        return false;
    }
    $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
    if ($host === '' || $host === 'localhost' || substr($host, -6) === '.local') {
        return false;
    }
    // One resolution per host per request: branded emails validate the same footer/support/privacy/terms
    // host several times, and uncached AAAA lookups can take seconds each.
    static $resolved = [];
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } elseif (!$resolveDns) {
        return true;
    } elseif (isset($resolved[$host])) {
        $ips = $resolved[$host];
    } else {
        // Resolve IPv4 + IPv6
        $v4 = @gethostbyname($host);
        if (filter_var($v4, FILTER_VALIDATE_IP)) $ips[] = $v4;
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6']) && filter_var($rec['ipv6'], FILTER_VALIDATE_IP)) $ips[] = $rec['ipv6'];
                }
            }
        }
        if (count($resolved) < 64) $resolved[$host] = $ips;
    }
    if (empty($ips)) return false;
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

// Validate URL fields for branding/config (allow safe same-site relative paths or http(s) URLs)
function sanitizeConfigUrl($url, $allowRelative = true, $resolveDns = true) {
    $url = trim((string)$url);
    if ($url === '') return '';
    if (strlen($url) > 2048) return '';
    if ($allowRelative && strpos($url, '//') !== 0 && strpos($url, '..') === false && preg_match('/^(\/[A-Za-z0-9._~\-\/% ]*|assets\/[A-Za-z0-9._~\-\/% ]*|uploads\/[A-Za-z0-9._~\-\/% ]*)$/', $url)) {
        return $url;
    }
    if (isSafeExternalHttpUrl($url, false, $resolveDns)) {
        return $url;
    }
    return '';
}

// Validate & Sanitize Base64 or File Upload Payload (with Magic-Byte Verification)
function validateUploadedFileData($dataUri, $maxBytes = 5242880, $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']) {
    if (empty($dataUri)) return ['valid' => true, 'data' => ''];
    if (is_string($dataUri) && preg_match('/[\x00-\x1F\x7F"\'<>]/', $dataUri)) {
        return ['valid' => false, 'error' => 'File data contains disallowed characters.'];
    }
    if (is_string($dataUri) && (strpos($dataUri, 'https://') === 0 || strpos($dataUri, 'http://') === 0)) {
        if (!isSafeExternalHttpUrl($dataUri, false)) {
            return ['valid' => false, 'error' => 'URL must be a valid public http(s) address.'];
        }
        $ext = strtolower(pathinfo((string)parse_url($dataUri, PHP_URL_PATH), PATHINFO_EXTENSION));
        $urlMime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'][$ext] ?? '';
        if ($urlMime === '' || !in_array($urlMime, $allowedMimes, true)) {
            return ['valid' => false, 'error' => 'URL points to an unsupported file type.'];
        }
        return ['valid' => true, 'data' => $dataUri, 'mime' => $urlMime];
    }
    if (!preg_match('/^data:([a-zA-Z0-9\/+.-]+);base64,(.+)$/s', $dataUri, $m)) {
        return ['valid' => false, 'error' => 'Invalid file format.'];
    }
    $mime = strtolower($m[1]);
    if (!in_array($mime, $allowedMimes, true)) {
        return ['valid' => false, 'error' => "Unsupported file type ({$mime})."];
    }
    $decoded = base64_decode($m[2], true);
    if ($decoded === false || strlen($decoded) > $maxBytes) {
        return ['valid' => false, 'error' => 'File exceeds maximum allowed size (' . round($maxBytes / 1048576, 1) . 'MB).'];
    }
    // Verify file signature magic bytes to block spoofed HTML/script payloads
    if ($mime === 'image/jpeg' && substr($decoded, 0, 3) !== "\xFF\xD8\xFF") {
        return ['valid' => false, 'error' => 'Invalid JPEG file signature.'];
    }
    if ($mime === 'image/png' && substr($decoded, 0, 8) !== "\x89PNG\r\n\x1a\n") {
        return ['valid' => false, 'error' => 'Invalid PNG file signature.'];
    }
    if ($mime === 'image/webp' && (substr($decoded, 0, 4) !== 'RIFF' || substr($decoded, 8, 4) !== 'WEBP')) {
        return ['valid' => false, 'error' => 'Invalid WebP file signature.'];
    }
    if ($mime === 'application/pdf' && strpos(ltrim(substr($decoded, 0, 16)), '%PDF-') !== 0) {
        return ['valid' => false, 'error' => 'Invalid PDF file signature.'];
    }
    return ['valid' => true, 'data' => $dataUri, 'mime' => $mime, 'size' => strlen($decoded)];
}

/**
 * Validate and normalize uploaded document lists (admission/student documents).
 * Guarantees safe IDs, allowed MIME types and validated image/PDF data URIs or public URLs.
 */
function oxyfitNormalizeDocumentList($raw, int $maxDocs = 10): array {
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        $raw = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($raw)) $raw = [];
    $out = [];
    foreach ($raw as $idx => $doc) {
        if (count($out) >= $maxDocs) break;
        if (!is_array($doc)) continue;
        $name = mb_substr(preg_replace('/[^A-Za-z0-9._ -]/', '', (string)($doc['name'] ?? ('Document_' . ($idx + 1)))), 0, 120);
        if ($name === '') $name = 'Document_' . ($idx + 1);
        $dataCheck = validateUploadedFileData($doc['data'] ?? '', 5242880);
        if (!$dataCheck['valid']) {
            return ['ok' => false, 'error' => 'Document error: ' . ($dataCheck['error'] ?? 'Invalid file.')];
        }
        $data = (string)($dataCheck['data'] ?? '');
        if ($data === '') continue;
        $id = (string)($doc['id'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            $id = 'doc_' . substr(bin2hex(random_bytes(8)), 0, 12);
        }
        $type = (string)($dataCheck['mime'] ?? ($doc['type'] ?? 'application/octet-stream'));
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) {
            $type = 'application/octet-stream';
        }
        $out[] = [
            'id' => $id,
            'name' => $name,
            'size' => (int)($doc['size'] ?? ($dataCheck['size'] ?? 0)),
            'type' => $type,
            'data' => $data,
        ];
    }
    return ['ok' => true, 'documents' => $out, 'json' => json_encode($out, JSON_UNESCAPED_UNICODE) ?: '[]'];
}

// Neutralize CSV Spreadsheet Formula Injection (DDE / Excel Formula Execution)
function sanitizeCsvCell($val) {
    if ($val === null) return '';
    $s = (string)$val;
    if ($s === '') return '';
    $first = $s[0];
    if ($first === '=' || $first === '+' || $first === '@' || $first === "\t" || $first === "\r") {
        return "'" . $s;
    }
    if ($first === '-' && !preg_match('/^-\d+(\.\d+)?$/', $s)) {
        return "'" . $s;
    }
    return $s;
}

// Strict allowlist sanitizer for rich HTML stored in email logs / sent via email.
// Removes scripts, event handlers, dangerous URL schemes and unsupported embeds.
function sanitizeRichEmailHtml($html) {
    $html = (string)$html;
    if ($html === '') return '';
    if (strlen($html) > 200000) $html = substr($html, 0, 200000);
    $allowedTags = ['a','b','blockquote','br','caption','code','div','em','h1','h2','h3','h4','h5','h6','hr','i','img','li','ol','p','pre','small','span','strong','sub','sup','table','tbody','td','tfoot','th','thead','tr','u','ul'];
    $allowedAttrs = ['href','src','alt','title','width','height','colspan','rowspan','align','style','target','rel'];
    $safeUrl = static function ($val, $allowMail = false) {
        $v = trim((string)$val);
        if ($v === '') return '';
        if (preg_match('/^\s*(javascript|vbscript|data\s*:\s*text\/html|file):/i', $v)) return '';
        if (preg_match('/^data:image\/(png|jpe?g|webp|gif);base64,[a-z0-9+\/=\s]+$/i', $v)) return $v;
        if (preg_match('#^https?://#i', $v)) return $v;
        if ($allowMail && preg_match('/^(mailto:|tel:|#)/i', $v)) return $v;
        if (preg_match('#^/(?!/)#', $v)) return $v;
        return '';
    };
    if (!class_exists('DOMDocument')) {
        $clean = strip_tags($html, '<' . implode('><', $allowedTags) . '>');
        $clean = preg_replace("/\\s+on[a-z]+\\s*=\\s*(?:\"[^\"]*\"|'[^']*'|[^\\s>]+)/i", '', $clean);
        $clean = preg_replace("/\\b(href|src)\\s*=\\s*([\"'])\\s*(?:javascript|vbscript|data\\s*:\\s*text\\/html)[^\"']*\\2/i", '', $clean);
        return $clean;
    }
    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument('1.0', 'UTF-8');
    $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="__oxy_root">' . $html . '</div></body></html>';
    $doc->loadHTML('<?xml encoding="UTF-8">' . $wrapped, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $root = $doc->getElementById('__oxy_root');
    if (!$root) return '';
    $remove = ['script','style','iframe','object','embed','form','input','button','textarea','select','link','meta','base','svg','math','template','noscript'];
    $walk = static function (DOMNode $node) use (&$walk, $allowedTags, $allowedAttrs, $safeUrl, $remove, $doc) {
        $children = [];
        foreach ($node->childNodes as $child) $children[] = $child;
        foreach ($children as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, $remove, true)) { $node->removeChild($child); continue; }
                $walk($child);
                if (!in_array($tag, $allowedTags, true)) {
                    while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
                    $node->removeChild($child);
                    continue;
                }
                $attrs = [];
                foreach ($child->attributes as $attr) $attrs[] = $attr->name;
                foreach ($attrs as $attrName) {
                    $lower = strtolower($attrName);
                    if (strpos($lower, 'on') === 0 || !in_array($lower, $allowedAttrs, true)) {
                        $child->removeAttribute($attrName);
                        continue;
                    }
                    $val = $child->getAttribute($attrName);
                    if ($lower === 'href' || $lower === 'src') {
                        $cleanUrl = $safeUrl($val, $lower === 'href');
                        if ($cleanUrl === '') $child->removeAttribute($attrName);
                        else $child->setAttribute($attrName, $cleanUrl);
                    } elseif ($lower === 'style') {
                        $style = preg_replace('/expression\s*\(|url\s*\(\s*["\']?\s*javascript:|behavior\s*:|-moz-binding/i', '', $val);
                        $child->setAttribute($attrName, (string)$style);
                    } elseif ($lower === 'target') {
                        $child->setAttribute('target', '_blank');
                        $child->setAttribute('rel', 'noopener noreferrer');
                    }
                }
            } elseif ($child instanceof DOMComment) {
                $node->removeChild($child);
            }
        }
    };
    $walk($root);
    $out = '';
    foreach ($root->childNodes as $child) $out .= $doc->saveHTML($child);
    return $out;
}

// CSV / Excel Export Helpers
function outputCsvDownload($filename, array $headers, array $rows) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map('sanitizeCsvCell', $headers), ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($out, array_map('sanitizeCsvCell', $row), ',', '"', '');
    }
    fclose($out);
    exit;
}

function outputExcelDownload($filename, $sheetTitle, array $headers, array $rows) {
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">' . "\n";
    echo '<Worksheet ss:Name="' . htmlspecialchars(substr($sheetTitle, 0, 31)) . '"><Table>' . "\n";
    echo '<Row>';
    foreach ($headers as $h) {
        echo '<Cell><Data ss:Type="String">' . htmlspecialchars((string)$h) . '</Data></Cell>';
    }
    echo "</Row>\n";
    foreach ($rows as $row) {
        echo '<Row>';
        foreach ($row as $cell) {
            $type = is_numeric($cell) && !preg_match('/^0\d+/', (string)$cell) ? 'Number' : 'String';
            echo '<Cell><Data ss:Type="' . $type . '">' . htmlspecialchars((string)($cell ?? '')) . '</Data></Cell>';
        }
        echo "</Row>\n";
    }
    echo "</Table></Worksheet></Workbook>";
    exit;
}

// Centralised Belt Examination Portal Visibility & Access Gate
function getBeltExamGateStatus(?PDO $db, $institutionId = null) {
    if (!$db) {
        return ['enabled' => false, 'reason' => 'Database connection unavailable.', 'categorySupported' => false];
    }
    $cfg = [];
    try {
        foreach ($db->query("SELECT `key`, `value` FROM config")->fetchAll() as $r) {
            $cfg[$r['key']] = $r['value'];
        }
    } catch (Throwable $e) {}

    if (!function_exists('resolveInstitutionEnabledModules')) {
        require_once __DIR__ . '/business_categories.php';
    }
    $beltGateInstId = $institutionId ?: resolveInstitutionIdByHost($db, 'inst_default');
    $instRow = null;
    if ($beltGateInstId) {
        try {
            $stmt = $db->prepare("SELECT beltExamEnabled, businessCategory, enabledModulesJson FROM institutions WHERE id = ?");
            $stmt->execute([$beltGateInstId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) $instRow = $row;
        } catch (Throwable $e) {}
    }
    $category = normalizeBusinessCategoryId($instRow['businessCategory'] ?? ($cfg['businessCategory'] ?? 'martial_arts'));
    if (!oxyfitIsMartialArtsCategory($category)) {
        return [
            'enabled' => false,
            'reason' => 'This application portal is not available for this organisation.',
            'categorySupported' => false
        ];
    }

    $globalActive = (($cfg['beltExamEnabled'] ?? 'false') === 'true') && (($cfg['belt_exam_active'] ?? '0') === '1');
    if (!$globalActive) {
        return ['enabled' => false, 'reason' => 'Belt Examination applications are currently disabled by administration.', 'categorySupported' => true];
    }

    if (is_array($instRow)) {
        if (isset($instRow['beltExamEnabled']) && $instRow['beltExamEnabled'] !== null && (int)$instRow['beltExamEnabled'] === 0) {
            return ['enabled' => false, 'reason' => 'Belt Examination portal is disabled for this institution.', 'categorySupported' => true];
        }
        $mods = resolveInstitutionEnabledModules($instRow, $cfg);
        if (is_array($mods) && !in_array('exams', $mods, true)) {
            return ['enabled' => false, 'reason' => 'The Belt Examination module is disabled for this organisation.', 'categorySupported' => true];
        }
    }

    $beltExamExpiry = $cfg['beltExamExpiry'] ?? '';
    if (!empty($beltExamExpiry) && strtotime($beltExamExpiry . ' 23:59:59') < time()) {
        return ['enabled' => false, 'reason' => 'Exam application deadline has passed.', 'categorySupported' => true];
    }

    $beltExamLimit = (int)($cfg['beltExamLimit'] ?? 0);
    if ($beltExamLimit > 0) {
        $beltExamCount = (int)$db->query("SELECT COUNT(*) FROM belt_exams")->fetchColumn();
        if ($beltExamCount >= $beltExamLimit) {
            return ['enabled' => false, 'reason' => 'Maximum exam application limit reached.', 'categorySupported' => true];
        }
    }

    return ['enabled' => true, 'reason' => null, 'categorySupported' => true];
}

// Centralised New Admission Portal Visibility & Access Gate
// Defaults to ENABLED when the configuration keys have never been set so the
// public New Admission link and /admission portal work out of the box.
function getNewAdmissionGateStatus(?PDO $db, $institutionId = null) {
    if (!$db) {
        return ['enabled' => false, 'reason' => 'Database connection unavailable.', 'categorySupported' => false];
    }
    $cfg = [];
    try {
        foreach ($db->query("SELECT `key`, `value` FROM config")->fetchAll() as $r) {
            $cfg[$r['key']] = $r['value'];
        }
    } catch (Throwable $e) {}

    if (!function_exists('resolveInstitutionEnabledModules')) {
        require_once __DIR__ . '/business_categories.php';
    }
    $gateInstId = $institutionId ?: resolveInstitutionIdByHost($db, 'inst_default');
    $instRow = [];
    try {
        $st = $db->prepare("SELECT businessCategory, enabledModulesJson, status FROM institutions WHERE id = ? LIMIT 1");
        $st->execute([$gateInstId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) $instRow = $row;
    } catch (Throwable $e) {}
    $category = normalizeBusinessCategoryId($instRow['businessCategory'] ?? ($cfg['businessCategory'] ?? 'martial_arts'));
    if (!oxyfitIsMartialArtsCategory($category)) {
        return [
            'enabled' => false,
            'reason' => 'This online intake is not available for this organisation.',
            'categorySupported' => false
        ];
    }

    $falsey = static function ($v) {
        if ($v === false || $v === 0 || $v === '0') return true;
        $s = strtolower(trim((string)$v));
        return in_array($s, ['0', 'false', 'off', 'no'], true);
    };

    $explicitOff = (array_key_exists('newAdmissionEnabled', $cfg) && $falsey($cfg['newAdmissionEnabled']))
        || (array_key_exists('new_admission_active', $cfg) && $falsey($cfg['new_admission_active']));
    if ($explicitOff) {
        return ['enabled' => false, 'reason' => 'New admissions are currently disabled by administration.', 'categorySupported' => true];
    }

    // Central module availability gate: the admissions module must be enabled for the tenant.
    try {
        $mods = resolveInstitutionEnabledModules($instRow, $cfg);
        if (is_array($mods) && !in_array('admissions', $mods, true)) {
            return ['enabled' => false, 'reason' => 'The New Admission module is disabled for this organisation.', 'categorySupported' => true];
        }
    } catch (Throwable $e) {}

    return ['enabled' => true, 'reason' => null, 'categorySupported' => true];
}

/**
 * Central module availability check for authenticated backend APIs.
 * Module availability and per-user RBAC permission are deliberately separate checks.
 * Returns ['enabled' => bool, 'reason' => ?string].
 */
function oxyfitGetModuleGateStatus(?PDO $db, $module, $institutionId = null) {
    $mod = strtolower(trim((string)$module));
    if (!$db || $mod === '') {
        return ['enabled' => true, 'reason' => null];
    }
    $cfg = [];
    try {
        foreach ($db->query("SELECT `key`, `value` FROM config")->fetchAll() as $r) {
            $cfg[$r['key']] = $r['value'];
        }
    } catch (Throwable $e) {}
    $instId = $institutionId ?: resolveInstitutionIdByHost($db, 'inst_default');
    $instRow = [];
    try {
        $st = $db->prepare("SELECT businessCategory, enabledModulesJson, status FROM institutions WHERE id = ? LIMIT 1");
        $st->execute([$instId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) $instRow = $row;
    } catch (Throwable $e) {}
    if (!function_exists('resolveInstitutionEnabledModules')) {
        require_once __DIR__ . '/business_categories.php';
    }
    $category = normalizeBusinessCategoryId($instRow['businessCategory'] ?? ($cfg['businessCategory'] ?? 'martial_arts'));
    if (!oxyfitCategorySupportsModule($category, $mod)) {
        return [
            'enabled' => false,
            'reason' => 'This feature is not available for this organisation.',
            'categorySupported' => false
        ];
    }
    $mods = resolveInstitutionEnabledModules($instRow, $cfg);
    if (is_array($mods) && !in_array($mod, $mods, true)) {
        return ['enabled' => false, 'reason' => "The {$mod} module is disabled for this organisation."];
    }
    return ['enabled' => true, 'reason' => null];
}

function oxyfitRequireModuleEnabled(?PDO $db, $module, $institutionId = null) {
    $gate = oxyfitGetModuleGateStatus($db, $module, $institutionId);
    if (empty($gate['enabled'])) {
        jsonError($gate['reason'] ?: 'This module is disabled for this organisation.', 403, [
            'code' => 'module_disabled',
            'module' => strtolower(trim((string)$module))
        ]);
    }
}

/**
 * Increment a semantic version (MAJOR.MINOR.PATCH). Segments never roll over:
 * 2.1.9 -> 2.1.10 (patch), 2.9.0 -> 2.10.0 (minor), 2.4.3 -> 3.0.0 (major).
 */
function incrementSemanticVersion($currentVersion, $bumpType = 'patch') {
    $clean = preg_replace('/[-+].*$/', '', ltrim(trim((string)$currentVersion), 'vV'));
    $parts = array_map('intval', explode('.', $clean));
    while (count($parts) < 3) {
        $parts[] = 0;
    }
    [$major, $minor, $patch] = array_slice($parts, 0, 3);
    $type = strtolower(trim((string)$bumpType));
    if ($type === 'major') {
        return ($major + 1) . '.0.0';
    }
    if ($type === 'minor') {
        return "{$major}." . ($minor + 1) . '.0';
    }
    return "{$major}.{$minor}." . ($patch + 1);
}

/**
 * Parse multiline or delimited release notes into concise short bullet points.
 */
function parseReleaseBulletPoints($notesText, $limit = 8) {
    $raw = str_replace(["\r\n", "\r"], "\n", trim((string)$notesText));
    if ($raw === '') {
        return [];
    }
    $lines = preg_split('/\n+|(?<=[.;])\s+(?=[A-Z0-9])/', $raw) ?: [];
    $points = [];
    foreach ($lines as $line) {
        $cleaned = trim(preg_replace('/^[\s\-\*\•\d\.)]+/', '', (string)$line));
        if ($cleaned !== '') {
            if (mb_strlen($cleaned) > 280) {
                $cleaned = rtrim(mb_substr($cleaned, 0, 277)) . '...';
            }
            $points[] = $cleaned;
        }
        if (count($points) >= $limit) {
            break;
        }
    }
    return $points;
}

/**
 * Release notes for the running application version only. Notes of another version
 * are never presented as current: returns empty updates when none are recorded.
 */
function getLatestReleaseUpdateInfo(?PDO $db = null) {
    $currentVer = defined('APP_VERSION') ? ltrim((string)APP_VERSION, 'vV') : '0.0.0';
    $clean = function ($list) {
        return array_slice(array_values(array_filter(array_map(fn($u) => trim((string)$u), is_array($list) ? $list : []))), 0, 8);
    };

    $notesFile = __DIR__ . '/../config/release_notes.json';
    $fileMeta = is_file($notesFile) ? json_decode((string)file_get_contents($notesFile), true) : null;
    if (is_array($fileMeta) && ltrim((string)($fileMeta['version'] ?? ''), 'vV') === $currentVer && $clean($fileMeta['updates'] ?? [])) {
        return [
            'version' => $currentVer,
            'title' => trim((string)($fileMeta['title'] ?? '')) ?: "Release v{$currentVer}",
            'updates' => $clean($fileMeta['updates']),
            'releasedAt' => (string)($fileMeta['releasedAt'] ?? ''),
        ];
    }

    if ($db) {
        try {
            $vStmt = $db->prepare("SELECT version, title, notes, releasedAt FROM version_history WHERE version = ? LIMIT 1");
            $vStmt->execute([$currentVer]);
            $row = $vStmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [
                    'version' => $currentVer,
                    'title' => trim((string)($row['title'] ?? '')) ?: "Release v{$currentVer}",
                    'updates' => parseReleaseBulletPoints($row['notes'] ?? ''),
                    'releasedAt' => (string)($row['releasedAt'] ?? ''),
                ];
            }
        } catch (Throwable $e) {}
    }

    return ['version' => $currentVer, 'title' => "Release v{$currentVer}", 'updates' => [], 'releasedAt' => ''];
}

// ==========================================================================
// SECRET ENCRYPTION AT REST (SMTP passwords, OAuth client secrets)
// ==========================================================================

/**
 * Return the 32-byte application encryption key.
 * Prefers OXYFIT_APP_KEY env var (base64), otherwise auto-generates and
 * stores config/app_key.php (blocked from web by .htaccess config dir rule).
 */
function oxyfitGetAppKey() {
    static $cachedKey = null;
    if ($cachedKey !== null) {
        return $cachedKey;
    }

    $envKey = getenv('OXYFIT_APP_KEY');
    if ((!is_string($envKey) || $envKey === '') && isset($_SERVER['OXYFIT_APP_KEY'])) {
        $envKey = (string)$_SERVER['OXYFIT_APP_KEY'];
    }
    if (is_string($envKey) && $envKey !== '') {
        $decoded = base64_decode($envKey, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            return $cachedKey = $decoded;
        }
        if (strlen($envKey) === 32) {
            return $cachedKey = $envKey;
        }
    }

    $keyFile = __DIR__ . '/../config/app_key.php';
    if (!file_exists($keyFile)) {
        $newKey = base64_encode(random_bytes(32));
        $php = "<?php\n// Auto-generated application encryption key. Do not commit or share.\nreturn '" . $newKey . "';\n";
        $prevUmask = umask(0077);
        $written = @file_put_contents($keyFile, $php, LOCK_EX);
        umask($prevUmask);
        if ($written === false) {
            @chmod($keyFile, 0600);
        } else {
            @chmod($keyFile, 0600);
        }
    }

    $stored = @include $keyFile;
    if (is_string($stored) && $stored !== '') {
        $decoded = base64_decode($stored, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            return $cachedKey = $decoded;
        }
        if (strlen($stored) === 32) {
            return $cachedKey = $stored;
        }
    }

    // Read-only host without app_key.php: derive from database credentials, which are
    // private and stable across releases (the build id is public and changes per release).
    error_log('[oxyfit] config/app_key.php is unavailable; using a credential-derived fallback key. Set OXYFIT_APP_KEY.');
    return $cachedKey = oxyfitFallbackAppKey();
}

function oxyfitFallbackAppKey(): string {
    $parts = [__DIR__];
    foreach (['DB_DRIVER', 'DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'SQLITE_FILE'] as $c) {
        $parts[] = defined($c) ? (string)constant($c) : '';
    }
    return hash_hmac('sha256', implode("\0", $parts), 'oxyfit-fallback-app-key-v2', true);
}

function isEncryptedSecret($value) {
    return is_string($value) && strpos($value, 'enc:v1:') === 0;
}

/**
 * Read the platform cron secret from config, decrypting when stored encrypted.
 * Legacy plaintext values continue to work until next write upgrades them.
 */
function oxyfitGetCronSecret(?PDO $db = null): string {
    try {
        $db = $db ?: (function_exists('getDB') ? getDB() : null);
        if (!$db) {
            return trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
        }
        $raw = trim((string)$db->query("SELECT `value` FROM config WHERE `key` = 'cron_secret' LIMIT 1")->fetchColumn());
        if ($raw === '') {
            return trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
        }
        $plain = oxyfitDecryptSecret($raw);
        return $plain !== '' ? $plain : $raw;
    } catch (Throwable $e) {
        return trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
    }
}

function oxyfitStoreCronSecret(PDO $db, string $plainSecret): void {
    $plainSecret = trim($plainSecret);
    if ($plainSecret === '') {
        return;
    }
    $stored = function_exists('oxyfitEncryptSecret') ? oxyfitEncryptSecret($plainSecret) : $plainSecret;
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sql = $driver === 'mysql'
        ? "INSERT INTO config (`key`, `value`) VALUES ('cron_secret', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES ('cron_secret', ?)";
    $db->prepare($sql)->execute([$stored]);
}

/**
 * Encrypt a secret for storage. Returns the prefixed ciphertext or the original
 * value if encryption fails (never silently drops data).
 */
function oxyfitEncryptSecret($plaintext) {
    $plaintext = (string)$plaintext;
    if ($plaintext === '' || isEncryptedSecret($plaintext)) {
        return $plaintext;
    }
    $key = oxyfitGetAppKey();
    try {
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
            return 'enc:v1:s:' . base64_encode($nonce . $cipher);
        }
        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
            if ($cipher !== false) {
                return 'enc:v1:o:' . base64_encode($iv . $tag . $cipher);
            }
        }
    } catch (Throwable $e) {
        error_log('[oxyfit] Secret encryption failed: ' . $e->getMessage());
    }
    return $plaintext;
}

/**
 * Decrypt a stored secret. Legacy plaintext values are returned unchanged.
 * Returns '' when a ciphertext cannot be authenticated.
 */
function oxyfitDecryptSecret($value) {
    $value = (string)$value;
    if ($value === '' || !isEncryptedSecret($value)) {
        return $value;
    }
    $body = substr($value, 7);
    $key = oxyfitGetAppKey();
    try {
        if (strpos($body, 's:') === 0) {
            $raw = base64_decode(substr($body, 2), true);
            if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                return '';
            }
            $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            if (!function_exists('sodium_crypto_secretbox_open')) {
                return '';
            }
            $plain = sodium_crypto_secretbox_open($cipher, $nonce, $key);
            return $plain === false ? '' : $plain;
        }
        if (strpos($body, 'o:') === 0) {
            $raw = base64_decode(substr($body, 2), true);
            if ($raw === false || strlen($raw) <= 28) {
                return '';
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $cipher = substr($raw, 28);
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return $plain === false ? '' : $plain;
        }
    } catch (Throwable $e) {
        error_log('[oxyfit] Secret decryption failed: ' . $e->getMessage());
    }
    return '';
}

function maskSecretValue($value) {
    return ((string)$value !== '') ? '••••••••' : '';
}

// ==========================================================================
// SITE BRANDING (ROOT-CONTROLLED)
// ==========================================================================

/**
 * Load raw config table into an associative array (values decoded from JSON
 * only when they were stored as JSON primitives/objects; plain strings pass through).
 */
function oxyfitLoadConfigMap(?PDO $db = null) {
    $map = [];
    if (!$db) {
        return $map;
    }
    try {
        $rows = $db->query("SELECT `key`, `value` FROM config")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = (string)($r['key'] ?? '');
            if ($k === '') continue;
            $map[$k] = $r['value'];
        }
    } catch (Throwable $e) {}
    return $map;
}

/**
 * Replace legacy OxyFit product defaults (left over from older releases) with the
 * current central OxyFit defaults. Tenant-specific custom values are left untouched.
 */
function oxyfitNormalizeLegacyBrandingValues(array $values): array {
    $domain = oxyfitDomainConfig();
    $productEmail = defined('OXYFIT_PRODUCT_EMAIL') ? OXYFIT_PRODUCT_EMAIL : $domain['contactEmail'];
    $productPhone = defined('OXYFIT_PRODUCT_PHONE') ? OXYFIT_PRODUCT_PHONE : '+91 80070 60308';
    $isLegacyPhone = static function ($value): bool {
        $digits = preg_replace('/\D+/', '', (string)$value);
        return $digits === '917040925257' || $digits === '7040925257';
    };
    foreach (['appTitle', 'receiptHeader', 'whatsappSignature'] as $key) {
        if (isset($values[$key]) && is_scalar($values[$key]) && preg_match('/^\s*oxyfit(\s+manager)?\s*$/i', trim((string)$values[$key]))) {
            $values[$key] = $key === 'receiptHeader' ? 'OXYFIT' : 'OxyFit';
        }
    }
    foreach (['appSubtitle', 'footerText', 'whatsappSignature'] as $key) {
        if (isset($values[$key]) && is_scalar($values[$key]) && strcasecmp(trim((string)$values[$key]), 'Where Champions Are Made') === 0) {
            $values[$key] = $key === 'appSubtitle' ? '' : 'OxyFit';
        }
    }
    foreach (['contactEmail', 'email'] as $key) {
        if (isset($values[$key]) && is_scalar($values[$key]) && in_array(strtolower(trim((string)$values[$key])), ['info@oxyfit.app', 'oxyfit@oxyfit.app', 'oxyfit@oxyfit.org'], true)) {
            $values[$key] = $productEmail;
        }
    }
    foreach (['contactPhone', 'phone'] as $key) {
        if (isset($values[$key]) && is_scalar($values[$key]) && $isLegacyPhone($values[$key])) {
            $values[$key] = $productPhone;
        }
    }
    if (isset($values['receiptFooter']) && is_scalar($values['receiptFooter'])) {
        $footer = (string)$values['receiptFooter'];
        $updated = preg_replace('/\+?91[\s\-]?70409[\s\-]?25257|\+?70409[\s\-]?25257/', $productPhone, $footer);
        if (is_string($updated)) $values['receiptFooter'] = $updated;
    }
    // Stored links that still point at legacy product domains are rewritten to the
    // canonical public / docs origins (tenant custom links are left untouched).
    $legacyHosts = ['www.oxyfit.app', 'oxyfit.app', 'www.oxyfit.org', 'oxyfit.org'];
    foreach (['footerLink', 'supportUrl', 'privacyUrl', 'termsUrl'] as $key) {
        if (!isset($values[$key]) || !is_scalar($values[$key])) continue;
        $raw = trim((string)$values[$key]);
        if ($raw === '') continue;
        $parts = @parse_url($raw);
        if (!is_array($parts) || empty($parts['host'])) continue;
        $host = strtolower((string)$parts['host']);
        if (!in_array($host, $legacyHosts, true)) continue;
        $path = (string)($parts['path'] ?? '');
        if ($path === '') $path = '/';
        $suffix = ($path === '/') ? '' : $path;
        if ($path === '/docs' || strpos($path, '/docs/') === 0) {
            $docsSuffix = substr($path, strlen('/docs'));
            $values[$key] = rtrim($domain['docsUrl'], '/') . ($docsSuffix === '' ? '/' : $docsSuffix);
        } else {
            $values[$key] = rtrim($domain['publicUrl'], '/') . $suffix;
        }
    }
    return $values;
}

function oxyfitSafeText($value, $maxLen = 200) {
    $value = trim((string)$value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
    if (mb_strlen($value) > $maxLen) {
        $value = mb_substr($value, 0, $maxLen);
    }
    return $value;
}

/**
 * Validate a strict YYYY-MM-DD date string.
 */
function oxyfitIsValidYmdDate($value) {
    $value = trim((string)$value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
    $dt = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$dt) return false;
    $errors = DateTime::getLastErrors();
    if ($errors && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) return false;
    return $dt->format('Y-m-d') === $value;
}

/**
 * Resolve an admission/join date from request input. Returns YYYY-MM-DD.
 * Defaults to today when missing/empty. Returns null when a value was supplied
 * but is not a valid YYYY-MM-DD date.
 */
function oxyfitResolveAdmissionDate($input, $defaultToday = true) {
    if (is_array($input)) {
        $raw = $input['admissionDate'] ?? $input['joinDate'] ?? '';
    } else {
        $raw = $input;
    }
    $raw = trim((string)$raw);
    if ($raw === '') {
        return $defaultToday ? date('Y-m-d') : null;
    }
    if (!oxyfitIsValidYmdDate($raw)) return null;
    return $raw;
}

/**
 * Compute fee/finance state for a student from admission/join date and payments.
 * - admission date in the future => "upcoming" (no dues collected/shown)
 * - admission date today or in the past:
 *     paid == expected => "paid"
 *     paid <  expected => "due" (pending dues = expected - paid)
 *     paid >  expected => "advance" (excess = paid - expected)
 *
 * @param array $student Student row/array (joinDate, admissionDate, monthlyFee).
 * @param float $paid Sum of final payments for this student.
 * @param string|null $today Optional override date (YYYY-MM-DD).
 * @return array{key:string,label:string,dueAmount:float,advanceAmount:float,expected:float,paid:float,admissionDate:string,isUpcoming:bool}
 */
/** Organisation's configured monthly fee (config `monthlyFee`), used when a member has none recorded. */
const OXYFIT_FEE_KEYS = ['regFee', 'monthlyFee', 'quarterlyFee', 'halfYearlyFee', 'yearlyFee', 'uniformFee'];

/** Organisation plan fees: per-institution values override the platform defaults (all 0 on a fresh install). */
function oxyfitInstitutionFees(?string $instId = null): array {
    static $cache = [];
    $key = $instId ?? '_platform';
    if (isset($cache[$key])) return $cache[$key];
    $fees = array_fill_keys(OXYFIT_FEE_KEYS, 0.0);
    try {
        $db = function_exists('getDB') ? getDB() : null;
        if ($db) {
            $in = implode(',', array_fill(0, count(OXYFIT_FEE_KEYS), '?'));
            $stmt = $db->prepare("SELECT `key`, `value` FROM config WHERE `key` IN ({$in})");
            $stmt->execute(OXYFIT_FEE_KEYS);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $fees[$r['key']] = max(0.0, (float)$r['value']);
            if ($instId !== null && $instId !== '') {
                $iStmt = $db->prepare("SELECT feePlansJson FROM institutions WHERE id = ? LIMIT 1");
                $iStmt->execute([$instId]);
                $json = json_decode((string)($iStmt->fetchColumn() ?: ''), true);
                if (is_array($json)) {
                    foreach (OXYFIT_FEE_KEYS as $k) {
                        if (isset($json[$k]) && is_numeric($json[$k])) $fees[$k] = max(0.0, (float)$json[$k]);
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Fees stay at 0 when the database is unavailable.
    }
    return $cache[$key] = $fees;
}

function oxyfitDefaultMonthlyFee(?string $instId = null): float {
    return (float)oxyfitInstitutionFees($instId)['monthlyFee'];
}

function oxyfitComputeStudentFeeStatus(array $student, $paid = 0.0, $today = null) {
    $today = ($today && oxyfitIsValidYmdDate($today)) ? $today : date('Y-m-d');
    $admRaw = $student['admissionDate'] ?? $student['joinDate'] ?? '';
    $adm = oxyfitIsValidYmdDate($admRaw) ? trim((string)$admRaw) : $today;

    $rawFee = $student['monthlyFee'] ?? null;
    $expected = ($rawFee === null || $rawFee === '') ? oxyfitDefaultMonthlyFee($student['institutionId'] ?? null) : max(0.0, (float)$rawFee);
    $paid = round((float)$paid, 2);

    if ($adm > $today) {
        return [
            'key' => 'upcoming',
            'label' => 'Upcoming',
            'dueAmount' => 0.0,
            'advanceAmount' => 0.0,
            'expected' => $expected,
            'paid' => $paid,
            'admissionDate' => $adm,
            'isUpcoming' => true,
        ];
    }

    $diff = round($paid - $expected, 2);
    if ($diff < 0) {
        return [
            'key' => 'due',
            'label' => 'Due',
            'dueAmount' => round(abs($diff), 2),
            'advanceAmount' => 0.0,
            'expected' => $expected,
            'paid' => $paid,
            'admissionDate' => $adm,
            'isUpcoming' => false,
        ];
    }
    if ($diff > 0) {
        return [
            'key' => 'advance',
            'label' => 'Advance',
            'dueAmount' => 0.0,
            'advanceAmount' => $diff,
            'expected' => $expected,
            'paid' => $paid,
            'admissionDate' => $adm,
            'isUpcoming' => false,
        ];
    }
    return [
        'key' => 'paid',
        'label' => 'Paid',
        'dueAmount' => 0.0,
        'advanceAmount' => 0.0,
        'expected' => $expected,
        'paid' => $paid,
        'admissionDate' => $adm,
        'isUpcoming' => false,
    ];
}

/**
 * Resolve effective branding for the public site and app shell.
 * Root-managed global config keys are canonical; the default institution row
 * supplies legacy fallbacks (tenant overrides remain supported for tenant views).
 *
 * @param PDO|null $db
 * @param string $institutionId
 * @param bool $includeSecrets Only true for root-only admin responses.
 * @return array
 */
/**
 * Normalise and strictly validate an HTTP Host header. Returns '' for malformed,
 * injected or control-character host values (never trust raw Host).
 */
function oxyfitNormalizeRequestHost($host = null) {
    $raw = $host === null ? (string)($_SERVER['HTTP_HOST'] ?? '') : (string)$host;
    $raw = strtolower(trim($raw));
    if ($raw === '' || strpos($raw, "\n") !== false || strpos($raw, "\r") !== false || strpos($raw, "\0") !== false) return '';
    if (strpos($raw, ',') !== false || strpos($raw, ' ') !== false || strpos($raw, '/') !== false) return '';
    // IPv6 literal with optional port
    if (preg_match('/^(\[[0-9a-f:]+\])(?::\d+)?$/', $raw, $m)) {
        return $m[1];
    }
    $hostOnly = preg_replace('/:\d+$/', '', $raw);
    if ($hostOnly === '' || strpos($hostOnly, '..') !== false) return '';
    if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $hostOnly)) return '';
    return rtrim($hostOnly, '.');
}

/**
 * Extract a strict hostname from an explicitly configured deployment origin
 * (persisted appBaseUrl or canonical OXYFIT_SITE_URL / APP_URL). Returns '' for
 * malformed, credentialed, query/fragment-bearing or non-HTTP(S) URLs. This
 * never reads the request Host header.
 */
function oxyfitConfiguredHostFromUrl(string $url): string {
    $raw = trim($url);
    if ($raw === '' || strpos($raw, '://') === false) return '';
    $parts = @parse_url($raw);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return '';
    $scheme = strtolower((string)$parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') return '';
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return '';
    if (isset($parts['port']) && ((int)$parts['port'] < 1 || (int)$parts['port'] > 65535)) return '';
    return oxyfitNormalizeRequestHost((string)$parts['host']);
}

/**
 * Explicitly configured deployment origins: canonical OXYFIT_SITE_URL / APP_URL
 * environment values plus the persisted Application Base URL (appBaseUrl).
 */
function oxyfitConfiguredDeploymentOrigins(?PDO $db = null): array {
    $urls = [];
    foreach (['OXYFIT_SITE_URL', 'APP_URL'] as $envKey) {
        $envUrl = getenv($envKey);
        if ($envUrl !== false && trim((string)$envUrl) !== '') {
            $urls[] = trim((string)$envUrl);
        }
    }
    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    if ($db instanceof PDO) {
        try {
            $val = $db->query("SELECT `value` FROM config WHERE `key` = 'appBaseUrl' LIMIT 1")->fetchColumn();
            if (is_string($val) && trim($val) !== '') $urls[] = trim($val);
        } catch (Throwable $e) {}
    }
    return array_values(array_unique($urls));
}

/** Hostnames derived from the explicitly configured deployment origins. */
function oxyfitConfiguredDeploymentHosts(?PDO $db = null): array {
    $hosts = [];
    foreach (oxyfitConfiguredDeploymentOrigins($db) as $url) {
        $host = oxyfitConfiguredHostFromUrl($url);
        if ($host !== '') $hosts[$host] = true;
    }
    return array_keys($hosts);
}

/**
 * Whether an explicitly configured deployment origin is exactly the canonical
 * HTTPS demo origin. This is the persisted evidence of an explicitly confirmed
 * "Is this a demo?" setup; a bare host match is never enough for demo.oxyfit.app.
 */
function oxyfitConfiguredDemoOrigin(?PDO $db = null): bool {
    $domain = oxyfitDomainConfig();
    $demoHost = strtolower((string)($domain['demoHost'] ?? 'demo.oxyfit.app'));
    if ($demoHost === '') return false;
    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    if (!$db instanceof PDO) return false;
    try {
        $val = $db->query("SELECT `value` FROM config WHERE `key` = 'appBaseUrl' LIMIT 1")->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
    if (!is_string($val) || trim($val) === '') return false;
    $parts = @parse_url(trim($val));
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return false;
    if (strtolower((string)$parts['scheme']) !== 'https') return false;
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) return false;
    if (strtolower((string)$parts['host']) !== $demoHost) return false;
    $path = (string)($parts['path'] ?? '');
    if ($path !== '' && $path !== '/') return false;
    return true;
}

/**
 * Resolve the active default tenant for an explicitly configured deployment host
 * when its domain mapping is blank or already equal. A blank default domain is
 * safely bound to that configured host. Non-default mappings, inactive accounts
 * and reserved hosts are never touched; demo.oxyfit.app requires allowDemo plus
 * an exact configured demo origin.
 */
function oxyfitResolveConfiguredDefaultTenantHost(?PDO $db, string $host, bool $allowDemo = false): ?string {
    if (!$db instanceof PDO) return null;
    $host = oxyfitNormalizeRequestHost($host);
    if ($host === '') return null;
    $domain = oxyfitDomainConfig();
    $demoHost = strtolower((string)($domain['demoHost'] ?? 'demo.oxyfit.app'));
    if ($host === $demoHost && !$allowDemo) return null;
    $class = oxyfitDomainClassifyHost($host);
    $kind = (string)($class['kind'] ?? 'unknown');
    if (in_array($kind, ['local', 'public', 'public_legacy', 'docs', 'docs_legacy', 'legal', 'app'], true)) return null;
    try {
        $stmt = $db->prepare("SELECT id, domain FROM institutions WHERE id = 'inst_default' AND LOWER(COALESCE(status, 'active')) = 'active' LIMIT 1");
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return null;
        $bound = strtolower(trim((string)($row['domain'] ?? '')));
        if ($bound === $host) return 'inst_default';
        if ($bound !== '') return null;
        // Never bind the default tenant to a host already owned by another
        // active tenant (exact domain or www./apex alternate), or to a platform
        // tenant label owned by another active tenant's code or id.
        $altHost = strpos($host, 'www.') === 0 ? substr($host, 4) : 'www.' . $host;
        $owner = $db->prepare("SELECT id FROM institutions WHERE LOWER(COALESCE(id, '')) <> 'inst_default' AND LOWER(COALESCE(status, 'active')) = 'active' AND (LOWER(TRIM(COALESCE(domain, ''))) = ? OR LOWER(TRIM(COALESCE(domain, ''))) = ?) LIMIT 1");
        $owner->execute([$host, $altHost]);
        if ($owner->fetchColumn()) return null;
        if ($kind === 'tenant_candidate') {
            $label = '';
            foreach (oxyfitPlatformDomainList() as $platform) {
                $suffix = '.' . $platform;
                if (substr($host, -strlen($suffix)) === $suffix) {
                    $candidate = substr($host, 0, -strlen($suffix));
                    if ($candidate !== '' && strpos($candidate, '.') === false) {
                        $label = $candidate;
                        break;
                    }
                }
            }
            if ($label !== '') {
                $ownerLabel = $db->prepare("SELECT id FROM institutions WHERE LOWER(COALESCE(id, '')) <> 'inst_default' AND LOWER(COALESCE(status, 'active')) = 'active' AND (LOWER(COALESCE(id, '')) = ? OR LOWER(TRIM(COALESCE(code, ''))) = ?) LIMIT 1");
                $ownerLabel->execute([$label, $label]);
                if ($ownerLabel->fetchColumn()) return null;
            }
        }
        $upd = $db->prepare("UPDATE institutions SET domain = ?, updatedAt = ? WHERE id = 'inst_default' AND LOWER(COALESCE(status, 'active')) = 'active' AND (domain IS NULL OR TRIM(domain) = '')");
        $upd->execute([$host, date('c')]);
        if ($upd->rowCount() > 0) return 'inst_default';
        // Re-read after a concurrent update or a read-only database failure.
        $stmt->execute();
        $row2 = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row2)) return null;
        $bound2 = strtolower(trim((string)($row2['domain'] ?? '')));
        if ($bound2 === '' || $bound2 === $host) return 'inst_default';
        return null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Bind the active default tenant to its explicitly configured deployment origin
 * (used by safe repair) when the default domain mapping is blank. Never touches
 * a non-empty mapping, reserved/local host or demo host without an exact
 * canonical demo origin. Returns the configured host that now resolves, or ''.
 */
function oxyfitRepairConfiguredDefaultHost(?PDO $db): string {
    if (!$db instanceof PDO) return '';
    $domain = oxyfitDomainConfig();
    $demoHost = strtolower((string)($domain['demoHost'] ?? 'demo.oxyfit.app'));
    $demoOrigin = oxyfitConfiguredDemoOrigin($db);
    foreach (oxyfitConfiguredDeploymentOrigins($db) as $origin) {
        $host = oxyfitConfiguredHostFromUrl($origin);
        if ($host === '') continue;
        if ($host === $demoHost && !$demoOrigin) continue;
        $resolved = oxyfitResolveConfiguredDefaultTenantHost($db, $host, $host === $demoHost);
        if ($resolved === 'inst_default') return $host;
    }
    return '';
}

/** Configured platform domains (base + public + docs + app + env overrides). */
function oxyfitPlatformDomainList(): array {
    $c = oxyfitDomainConfig();
    $domains = ['oxyfit.app', 'oxyfit.org', $c['saasDomain'], $c['publicBareHost'], $c['publicHost'], $c['docsHost'], $c['legalHost']];
    $env = getenv('OXYFIT_PLATFORM_DOMAINS');
    if ($env !== false && trim((string)$env) !== '') {
        foreach (preg_split('/[\s,]+/', (string)$env) as $d) {
            $d = strtolower(trim($d));
            if ($d !== '' && preg_match('/^[a-z0-9.-]+$/', $d)) $domains[] = $d;
        }
    }
    return array_values(array_unique(array_filter($domains, static fn($d) => $d !== '')));
}

/**
 * Bind a freshly installed single-organisation deployment to the host used during
 * setup, so the default tenant works immediately on that hostname without needing
 * an allowlist entry. Existing tenant mappings are never overwritten and reserved
 * public/docs/legal/app/local hosts are ignored.
 */
function oxyfitPersistDefaultTenantHost(?PDO $db, string $requestHost = '', string $baseUrl = '', bool $demoConfirmed = false): string {
    // Fresh installs must be bound to the explicit Application Base URL supplied
    // during setup — never to the request host or a reserved platform host.
    // demo.oxyfit.app is only accepted when the administrator explicitly confirms
    // the "Is this a demo?" checkbox; the exact URL is enforced by the validator.
    $validated = oxyfitValidateSetupHost($baseUrl, $demoConfirmed);
    if (empty($validated['valid'])) return '';
    $host = oxyfitNormalizeRequestHost((string)($validated['host'] ?? ''));
    if ($host === '') return '';

    $domain = oxyfitDomainConfig();
    if (in_array($host, $domain['localHosts'], true)) return '';
    $demoHost = strtolower((string)($domain['demoHost'] ?? ''));
    $isDemoHost = ($demoHost !== '' && $host === $demoHost);
    if ($isDemoHost && !$demoConfirmed) return '';

    if (!$isDemoHost) {
        $class = oxyfitDomainClassifyHost($host);
        $kind = (string)($class['kind'] ?? 'unknown');
        // tenant_candidate is allowed here only because oxyfitValidateSetupHost()
        // already accepted a concrete public tenant subdomain (https://<tenant>.oxyfit.app).
        if (in_array($kind, ['public', 'public_legacy', 'docs', 'docs_legacy', 'legal', 'app'], true)) {
            return '';
        }
    }
    if (!$db) return '';

    try {
        $stmt = $db->prepare("UPDATE institutions SET domain = ?, updatedAt = ? WHERE id = 'inst_default' AND LOWER(COALESCE(status, 'active')) = 'active' AND (domain IS NULL OR TRIM(domain) = '')");
        $stmt->execute([$host, date('c')]);
        return $stmt->rowCount() > 0 ? $host : '';
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Resolve the HTTP host into a strict routing context.
 * - Reserved public (www.oxyfit.org) and docs (docs.oxyfit.org) hosts map to the platform default.
 * - Legacy public/docs hosts keep their routing kind but carry a canonical redirect target.
 * - Tenant subdomains resolve to their institution and never redirect; demo.oxyfit.app resolves to the provisioned demo tenant, or to the default tenant only for an explicitly confirmed demo setup (never an unconditional fallback).
 * - Unknown hosts NEVER cross over to a tenant; institutionId stays null.
 */
function oxyfitResolveHostContext(?PDO $db = null, $host = null): array {
    $normalized = oxyfitNormalizeRequestHost($host);
    $domain = oxyfitDomainConfig();
    $local = in_array($normalized, $domain['localHosts'], true);
    $ctx = ['host' => $normalized, 'kind' => 'unknown', 'institutionId' => null, 'canonicalHost' => $normalized, 'redirect' => '', 'isLocal' => $local, 'valid' => $normalized !== ''];
    if ($normalized === '') return $ctx;
    if ($local) return array_merge($ctx, ['kind' => 'app', 'institutionId' => 'inst_default']);

    $class = oxyfitDomainClassifyHost($normalized);
    $reserved = (string)($class['kind'] ?? 'unknown');
    if (in_array($reserved, ['public', 'docs', 'legal', 'app'], true)) {
        return array_merge($ctx, [
            'kind' => $reserved,
            'institutionId' => 'inst_default',
            'canonicalHost' => (string)($class['canonicalHost'] ?? $normalized),
            'redirect' => (string)($class['redirect'] ?? ''),
        ]);
    }
    if ($reserved === 'public_legacy' || $reserved === 'docs_legacy') {
        $kind = $reserved === 'docs_legacy' ? 'docs_legacy' : 'public_legacy';
        return array_merge($ctx, [
            'kind' => $kind,
            'institutionId' => 'inst_default',
            'canonicalHost' => (string)($class['canonicalHost'] ?? $normalized),
            'redirect' => (string)($class['redirect'] ?? ''),
        ]);
    }

    // Explicit env allowlist hosts are treated as platform app hosts (never tenants).
    $envAllowed = getenv('OXYFIT_ALLOWED_HOSTS');
    if ($envAllowed !== false && trim((string)$envAllowed) !== '') {
        foreach (preg_split('/[\s,]+/', (string)$envAllowed) as $allow) {
            $allow = oxyfitNormalizeRequestHost(trim($allow));
            if ($allow !== '' && $allow === $normalized) {
                return array_merge($ctx, ['kind' => 'app', 'institutionId' => 'inst_default']);
            }
        }
    }

    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    if ($db) {
        try {
            // demo.oxyfit.app is reserved for the provisioned demo tenant
            // (scripts/setup_demo_tenant.php) or an explicitly confirmed
            // "Is this a demo?" setup (appBaseUrl = https://demo.oxyfit.app with
            // the default tenant bound to the demo host). It never resolves to
            // another customer tenant.
            $demoHost = strtolower((string)($domain['demoHost'] ?? ''));
            $isDemoHost = ($demoHost !== '' && $normalized === $demoHost);
            // Custom tenant domains take priority over suffix heuristics.
            if ($isDemoHost) {
                $stmt = $db->prepare("SELECT id FROM institutions WHERE LOWER(TRIM(COALESCE(domain, ''))) = ? AND LOWER(COALESCE(status, 'active')) = 'active' AND (LOWER(id) = 'demo' OR LOWER(TRIM(COALESCE(code, ''))) = 'demo') LIMIT 1");
                $stmt->execute([$normalized]);
                $id = $stmt->fetchColumn();
                if (!$id) {
                    try {
                        $stmtDemoInstall = $db->prepare("SELECT i.id FROM institutions i WHERE i.id = 'inst_default' AND LOWER(COALESCE(i.status, 'active')) = 'active' AND LOWER(TRIM(COALESCE(i.domain, ''))) = ? AND EXISTS (SELECT 1 FROM config c WHERE c.`key` = 'appBaseUrl' AND TRIM(c.`value`) = ?) LIMIT 1");
                        $stmtDemoInstall->execute([$normalized, 'https://' . $demoHost]);
                        $id = $stmtDemoInstall->fetchColumn();
                    } catch (Throwable $ignoredDemoLookup) {
                        $id = false;
                    }
                }
            } else {
                $stmt = $db->prepare("SELECT id FROM institutions WHERE LOWER(TRIM(COALESCE(domain, ''))) = ? AND LOWER(COALESCE(status, 'active')) = 'active' LIMIT 1");
                $stmt->execute([$normalized]);
                $id = $stmt->fetchColumn();
            }
            if ($id) return array_merge($ctx, ['kind' => 'tenant', 'institutionId' => (string)$id]);
            if (!$isDemoHost) {
                $alt = strpos($normalized, 'www.') === 0 ? substr($normalized, 4) : 'www.' . $normalized;
                $stmt->execute([$alt]);
                $id = $stmt->fetchColumn();
                if ($id) return array_merge($ctx, ['kind' => 'tenant', 'institutionId' => (string)$id]);
            }

            // Tenant subdomain / demo host of the SaaS base or configured platform domains.
            if ($reserved === 'tenant_candidate') {
                foreach (oxyfitPlatformDomainList() as $platform) {
                    $suffix = '.' . $platform;
                    if (substr($normalized, -strlen($suffix)) !== $suffix) continue;
                    $label = substr($normalized, 0, -strlen($suffix));
                    if ($label === '' || strpos($label, '.') !== false) continue;
                    if (in_array($label, ['www', 'docs', 'legal', 'app', 'api', 'admin', 'static', 'cdn', 'mail'], true)) continue;
                    if ($label === 'demo') {
                        // The demo subdomain is exclusive to the demo tenant id/code.
                        $stmt2 = $db->prepare("SELECT id FROM institutions WHERE LOWER(COALESCE(status, 'active')) = 'active' AND (LOWER(id) = 'demo' OR LOWER(TRIM(COALESCE(code, ''))) = 'demo') LIMIT 1");
                        $stmt2->execute();
                    } else {
                        $stmt2 = $db->prepare("SELECT id FROM institutions WHERE LOWER(COALESCE(status, 'active')) = 'active' AND (LOWER(TRIM(COALESCE(code, ''))) = ? OR LOWER(id) = ? OR LOWER(TRIM(COALESCE(domain, ''))) = ? OR LOWER(TRIM(COALESCE(domain, ''))) = ?) LIMIT 1");
                        $stmt2->execute([$label, $label, $normalized, $label . '.' . $platform]);
                    }
                    $id = $stmt2->fetchColumn();
                    if ($id) return array_merge($ctx, ['kind' => 'tenant', 'institutionId' => (string)$id]);
                }
            }

            // Explicitly configured deployment origin (persisted appBaseUrl or
            // canonical OXYFIT_SITE_URL / APP_URL). Only the active default tenant
            // with a blank or matching domain resolves; another tenant mapping is
            // never displaced and arbitrary request hosts stay unknown.
            if (in_array($reserved, ['unknown', 'tenant_candidate'], true)) {
                $configuredHosts = oxyfitConfiguredDeploymentHosts($db);
                if (!empty($configuredHosts) && in_array($normalized, $configuredHosts, true)) {
                    $allowDemo = $isDemoHost ? oxyfitConfiguredDemoOrigin($db) : true;
                    if ($allowDemo) {
                        $defaultId = oxyfitResolveConfiguredDefaultTenantHost($db, $normalized, $isDemoHost);
                        if ($defaultId) return array_merge($ctx, ['kind' => 'tenant', 'institutionId' => $defaultId]);
                    }
                }
            }
        } catch (Throwable $e) {}
    }
    return $ctx;
}

/** Strict host validation helper for entry points / API requests. */
function oxyfitIsHostAllowed(?PDO $db = null): bool {
    $ctx = oxyfitResolveHostContext($db);
    if (!$ctx['valid']) return false;
    if ($ctx['kind'] !== 'unknown') return true;
    $allow = strtolower(trim((string)(getenv('OXYFIT_ALLOW_UNKNOWN_HOSTS') ?: '')));
    return in_array($allow, ['1', 'true', 'yes'], true);
}

/** Emit a minimal host-policy error page and stop. */
function oxyfitFailHostPolicy(int $status = 400): void {
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Unrecognized host</title></head><body style="font-family:system-ui,sans-serif;padding:2rem;color:#0F172B"><h1 style="margin:0 0 .5rem">' . ($status === 421 ? '421 Misdirected Request' : '400 — Unrecognized host') . '</h1><p style="margin:0;color:#475569">This domain is not configured for this OxyFit deployment. Contact the platform administrator to add it to the allowed domains.</p></body></html>';
    exit;
}

/**
 * Central entry-point host policy. Rejects malformed or unconfigured hosts (prevents
 * host-header injection, tenant crossover and cache poisoning), enforces the strict
 * public (www.oxyfit.org) / docs (docs.oxyfit.org) / SaaS (oxyfit.app + tenant
 * subdomains) separation and canonical HTTPS redirects.
 */
function oxyfitEnforceHostPolicy(?PDO $db = null, string $entry = 'app'): void {
    $ctx = oxyfitResolveHostContext($db);
    if (empty($ctx['valid']) || !oxyfitIsHostAllowed($db)) {
        oxyfitFailHostPolicy(400);
    }
    if (!empty($ctx['isLocal'])) return;

    $domain = oxyfitDomainConfig();
    $host = (string)$ctx['host'];
    $kind = (string)$ctx['kind'];
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $isRead = in_array($method, ['GET', 'HEAD'], true);
    $https = function_exists('oxyfit_is_https') ? oxyfit_is_https() : (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    if ($uri === '' || $uri[0] !== '/') $uri = '/';
    $query = (string)($_SERVER['QUERY_STRING'] ?? '');
    $redirect = static function (string $target, string $path = '/') use ($query): void {
        $path = ($path === '' || $path[0] !== '/') ? '/' : $path;
        $target = rtrim($target, '/');
        if ($path !== '/') $target .= $path;
        else $target .= '/';
        if ($query !== '') $target .= '?' . $query;
        header('Location: ' . $target, true, 301);
        exit;
    };

    // Legacy public/docs hosts always 301 to their canonical ecosystem domain.
    if ($kind === 'public_legacy' || $kind === 'docs_legacy') {
        $target = $kind === 'docs_legacy' ? $domain['docsUrl'] : $domain['publicUrl'];
        $path = $uri;
        if ($kind === 'docs_legacy') {
            // Strip legacy /docs prefix when moving to the dedicated docs host root.
            if (preg_match('#^/(?:public/)?docs(?:/(.*))?$#', $uri, $m)) {
                $path = '/' . (string)($m[1] ?? '');
            }
        }
        $redirect($target, $path);
    }

    // Canonical bare public host -> https + www.
    if ($host === $domain['publicBareHost']) {
        $redirect($domain['publicUrl'], $uri);
    }
    // HTTP public/docs requests always upgrade to canonical HTTPS.
    if (!$https && $kind === 'public') {
        $redirect($domain['publicUrl'], $uri);
    }
    if (!$https && $kind === 'docs') {
        $redirect($domain['docsUrl'], $uri);
    }
    if (!$https && $kind === 'legal') {
        $redirect($domain['legalUrl'], $uri);
    }

    // SaaS apex may be designated (env) to redirect public-facing GET/HEAD to the website,
    // while /api and auth endpoints stay available on oxyfit.app for mobile/API clients.
    if ($kind === 'app' && $host === $domain['saasDomain'] && !empty($domain['apexRedirectToPublic']) && $isRead) {
        $pathOnly = (string)(parse_url($uri, PHP_URL_PATH) ?: '/');
        if (!preg_match('#^/(api|cron)(/|$)#', $pathOnly)) {
            $redirect($domain['publicUrl'], $pathOnly);
        }
    }

    // Strict ecosystem entry separation.
    if ($entry === 'app') {
        if ($kind === 'public') {
            $redirect($domain['publicUrl'], $uri);
        }
        if ($kind === 'docs' || $kind === 'legal') {
            oxyfitFailHostPolicy(421);
        }
        return;
    }
    if ($entry === 'public') {
        if ($kind === 'legal') {
            $redirect($domain['legalUrl'], $uri);
        }
        if ($kind === 'docs') {
            oxyfitFailHostPolicy(421);
        }
        if ($kind === 'app') {
            // The SaaS apex/base host must never serve the public website.
            if ($host === $domain['saasDomain'] && !empty($domain['apexRedirectToPublic'])) {
                $redirect($domain['publicUrl'], $uri);
            }
            oxyfitFailHostPolicy(421);
        }
        if ($kind === 'tenant') {
            // Tenant subdomains serve the SaaS workspace, never the public website.
            oxyfitFailHostPolicy(421);
        }
        return;
    }
    if ($entry === 'docs') {
        if ($kind === 'legal') {
            $redirect($domain['legalUrl'], $uri);
        }
        if ($kind === 'public') {
            // Dedicated documentation host is canonical in production; strip /docs prefix.
            $path = $uri;
            if (preg_match('#^/(?:public/)?docs(?:/(.*))?$#', $uri, $m)) {
                $path = '/' . (string)($m[1] ?? '');
            }
            $redirect($domain['docsUrl'], $path);
        }
        if ($kind === 'app') {
            oxyfitFailHostPolicy(421);
        }
        return;
    }
    if ($entry === 'legal') {
        if ($kind === 'public' || $kind === 'docs') {
            $redirect($domain['legalUrl'], $uri);
        }
        if ($kind === 'app' || $kind === 'tenant' || $kind === 'tenant_candidate') {
            oxyfitFailHostPolicy(421);
        }
        return;
    }
}

/** Resolve the validated tenant bound to the current request host, or null. */
function oxyfitRequestHostTenantId(?PDO $db = null): ?string {
    $ctx = oxyfitResolveHostContext($db);
    return ($ctx['kind'] === 'tenant' && !empty($ctx['institutionId'])) ? (string)$ctx['institutionId'] : null;
}

/**
 * Resolve tenant institution from HTTP Host. Reserved public/docs/app hosts and
 * localhost map to the default tenant. Configured custom domains and tenant
 * subdomains map to their institution. Unknown hosts fall back only to the
 * supplied fallback (never to another tenant).
 */
function resolveInstitutionIdByHost(?PDO $db = null, $fallback = 'inst_default') {
    $ctx = oxyfitResolveHostContext($db);
    if (!empty($ctx['institutionId'])) return (string)$ctx['institutionId'];
    return $fallback;
}

/**
 * Branding and configuration keys an organisation Administrator may manage for
 * their own institution. Platform product identity (appTitle), public website
 * marketing banner/gallery, SSO/OIDC, payment gateway, ecosystem IDs and
 * platform security settings stay restricted to the platform operator.
 */
function oxyfitTenantBrandingConfigKeys(): array {
    return [
        'appSubtitle', 'logoUrl', 'faviconUrl', 'appIcon', 'loginBackgroundUrl', 'primaryColor',
        'footerText', 'footerLink', 'supportUrl', 'privacyUrl', 'termsUrl', 'legalContent',
        'receiptHeader', 'receiptFooter', 'whatsappSignature',
        'contactPhone', 'contactEmail',
        'sidebarShowLogo', 'sidebarShowTitle', 'sidebarShowSubtitle', 'sidebarLogoIconOnly',
        'sidebarLogoUrl', 'sidebarTitle', 'sidebarSubtitle',
        'loginShowLogo', 'loginShowTitle', 'loginShowSubtitle', 'loginShowVersion', 'loginLogoIconOnly',
        'loginLogoUrl', 'loginTitle', 'loginSubtitle',
        'mobileShowLogo', 'mobileShowTitle', 'mobileLogoIconOnly', 'mobileLogoUrl', 'mobileTitle',
        'idCardShowLogo', 'idCardShowTitle', 'idCardShowBranch', 'idCardShowContact', 'idCardShowQr',
        'idCardLogoIconOnly', 'idCardLogoUrl', 'idCardTitle', 'idCardFooterNote',
        'idCardContactPhone', 'idCardContactEmail'
    ];
}

/** Decode an institution's stored tenant-safe branding overrides JSON. */
function oxyfitDecodeTenantBrandingConfig($raw): array {
    if (is_array($raw)) return $raw;
    if (!is_string($raw) || trim($raw) === '') return [];
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function getSiteBrandingConfig(?PDO $db = null, $institutionId = 'inst_default', $includeSecrets = false) {
    $cfg = oxyfitLoadConfigMap($db);
    $inst = [];
    if ($db) {
        try {
            $stmt = $db->prepare("SELECT * FROM institutions WHERE id = ? LIMIT 1");
            $stmt->execute([$institutionId ?: 'inst_default']);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $inst = $row;
            }
        } catch (Throwable $e) {}
    }

    $isTenantContext = $institutionId !== '' && $institutionId !== 'inst_default';
    // Tenant-scoped branding overrides (stored in institutions.brandingConfigJson) layer over
    // global defaults only for that institution; they never leak to other tenants.
    $effectiveCfg = $cfg;
    if ($isTenantContext) {
        $tenantBrandOverrides = oxyfitDecodeTenantBrandingConfig($inst['brandingConfigJson'] ?? '');
        foreach ($tenantBrandOverrides as $overrideKey => $overrideVal) {
            if (!is_string($overrideKey) || $overrideKey === '' || $overrideKey[0] === '_') continue;
            if (is_scalar($overrideVal) || $overrideVal === null) {
                $effectiveCfg[$overrideKey] = $overrideVal === null ? '' : $overrideVal;
            }
        }
    }
    $pick = static function ($key, $instKey = null, $default = '') use ($effectiveCfg, $inst, $isTenantContext) {
        $cfg = $effectiveCfg;
        $cfgVal = $cfg[$key] ?? null;
        $instVal = ($instKey !== null && isset($inst[$instKey])) ? $inst[$instKey] : null;
        // Custom tenant branding only overrides when a non-empty value is configured for that tenant.
        if ($isTenantContext && $instVal !== null && $instVal !== '') {
            $v = $instVal;
        } else {
            $v = ($cfgVal !== null && $cfgVal !== '') ? $cfgVal : $instVal;
        }
        if ($v === null || $v === '') {
            return $default;
        }
        return $v;
    };
    $resolveBrandAsset = static function ($raw, $fallback) {
        $url = sanitizeConfigUrl((string)$raw);
        if ($url === '' || strpos($url, '..') !== false) return $fallback;
        if (preg_match('#^https?://#i', $url)) return $url;
        $appRootDir = dirname(__DIR__);
        $rel = ltrim($url, '/');
        if (is_file($appRootDir . '/' . $rel)) return $url;
        return $fallback;
    };

    $siteUrl = function_exists('oxyfit_site_url') ? oxyfit_site_url() : '';
    $version = defined('APP_VERSION') ? (string)APP_VERSION : '1.0.0';

    $title = oxyfitSafeText($pick('appTitle', 'appTitle', 'OxyFit'), 120);
    if ($title === '') $title = 'OxyFit';
    $subtitle = oxyfitSafeText($pick('appSubtitle', 'appSubtitle', ''), 120);

    $defaultLogo = 'assets/oxyfit-logo.png';
    $defaultIcon = 'assets/oxyfit-icon.png';
    $logo = $resolveBrandAsset($pick('logoUrl', 'logoUrl', $defaultLogo), $defaultLogo);
    $favicon = $resolveBrandAsset($pick('faviconUrl', 'faviconUrl', ''), $defaultIcon);
    $appIcon = $resolveBrandAsset($pick('appIcon', 'appIcon', ''), $defaultIcon);

    $primaryColor = trim((string)$pick('primaryColor', 'primaryColor', '#DA092D'));
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) {
        $primaryColor = '#DA092D';
    }

    $domainCfg = oxyfitDomainConfig();
    $productBase = $domainCfg['publicUrl'];
    $footerText = oxyfitSafeText($pick('footerText', 'footerText', 'OxyFit'), 200);
    $footerLinkRaw = $pick('footerLink', 'footerLink', $productBase);
    // Footer/support/legal values are rendered links only, validated with DNS when saved.
    $footerLink = sanitizeConfigUrl($footerLinkRaw, true, false);
    if ($footerLink === '') $footerLink = $productBase;
    $supportUrl = sanitizeConfigUrl($pick('supportUrl', '', $productBase . '/support'), true, false);
    $privacyUrl = sanitizeConfigUrl($pick('privacyUrl', '', $productBase . '/privacy'), true, false);
    $termsUrl = sanitizeConfigUrl($pick('termsUrl', '', $productBase . '/terms'), true, false);
    $loginBackground = sanitizeConfigUrl($pick('loginBackgroundUrl', 'loginBackgroundUrl', 'assets/brandkit/backgrounds/Oxyfit-Studio.png'));
    $legalContent = (string)($effectiveCfg['legalContent'] ?? '');
    if (mb_strlen($legalContent) > 20000) {
        $legalContent = mb_substr($legalContent, 0, 20000);
    }

    $receiptHeader = oxyfitSafeText($pick('receiptHeader', 'receiptHeader', 'OXYFIT'), 200);
    $receiptFooter = oxyfitSafeText($pick('receiptFooter', 'receiptFooter', ''), 500);
    $whatsappSignature = oxyfitSafeText($pick('whatsappSignature', 'whatsappSignature', ''), 200);

    $defaultPhone = defined('OXYFIT_PRODUCT_PHONE') ? OXYFIT_PRODUCT_PHONE : '+91 80070 60308';
    $defaultEmail = $domainCfg['contactEmail'];
    $contactPhone = oxyfitSafeText(($effectiveCfg['contactPhone'] ?? '') ?: ($inst['phone'] ?? '') ?: $defaultPhone, 40);
    $contactEmail = oxyfitSafeText(($effectiveCfg['contactEmail'] ?? '') ?: ($inst['email'] ?? '') ?: $defaultEmail, 160);
    $legacyNormalized = oxyfitNormalizeLegacyBrandingValues([
        'appTitle' => $title,
        'appSubtitle' => $subtitle,
        'footerText' => $footerText,
        'receiptHeader' => $receiptHeader,
        'receiptFooter' => $receiptFooter,
        'whatsappSignature' => $whatsappSignature,
        'contactPhone' => $contactPhone,
        'contactEmail' => $contactEmail,
        'footerLink' => $footerLink,
        'supportUrl' => $supportUrl,
        'privacyUrl' => $privacyUrl,
        'termsUrl' => $termsUrl,
    ]);
    $title = $legacyNormalized['appTitle'];
    $subtitle = $legacyNormalized['appSubtitle'];
    $footerText = $legacyNormalized['footerText'];
    $receiptHeader = $legacyNormalized['receiptHeader'];
    $receiptFooter = $legacyNormalized['receiptFooter'];
    $whatsappSignature = $legacyNormalized['whatsappSignature'];
    $contactPhone = $legacyNormalized['contactPhone'];
    $contactEmail = $legacyNormalized['contactEmail'];
    $footerLink = $legacyNormalized['footerLink'] ?? $footerLink;
    $supportUrl = $legacyNormalized['supportUrl'] ?? $supportUrl;
    $privacyUrl = $legacyNormalized['privacyUrl'] ?? $privacyUrl;
    $termsUrl = $legacyNormalized['termsUrl'] ?? $termsUrl;

    // Per-area branding controls (Section Visibility + overrides). Empty override = inherit core value.
    $bool = static function ($key, $default = true) use ($effectiveCfg) {
        if (!array_key_exists($key, $effectiveCfg)) return $default;
        $v = $effectiveCfg[$key];
        if (is_bool($v)) return $v;
        if ($v === null || $v === '') return $default;
        $s = strtolower(trim((string)$v));
        return !in_array($s, ['0', 'false', 'off', 'no'], true);
    };
    $overrideUrl = static function ($key) use ($effectiveCfg, $resolveBrandAsset) {
        $raw = is_scalar($effectiveCfg[$key] ?? null) ? trim((string)$effectiveCfg[$key]) : '';
        return $raw === '' ? '' : $resolveBrandAsset($raw, '');
    };
    $overrideText = static function ($key, $maxLen = 120) use ($effectiveCfg) {
        return oxyfitSafeText($effectiveCfg[$key] ?? '', $maxLen);
    };

    $sidebarShowLogo = $bool('sidebarShowLogo', true);
    $sidebarShowTitle = $bool('sidebarShowTitle', true);
    $sidebarShowSubtitle = $bool('sidebarShowSubtitle', false);
    $sidebarLogoUrl = $overrideUrl('sidebarLogoUrl') ?: $logo;
    $sidebarTitle = $overrideText('sidebarTitle', 120) ?: $title;
    $sidebarSubtitle = $overrideText('sidebarSubtitle', 120) ?: $footerText;

    $sidebarLogoIconOnly = $bool('sidebarLogoIconOnly', true);
    $loginShowLogo = $bool('loginShowLogo', true);
    $loginShowTitle = $bool('loginShowTitle', true);
    $loginShowSubtitle = $bool('loginShowSubtitle', true);
    $loginShowVersion = $bool('loginShowVersion', true);
    $loginLogoIconOnly = $bool('loginLogoIconOnly', true);
    $loginLogoUrl = $overrideUrl('loginLogoUrl') ?: ($loginLogoIconOnly ? $appIcon : $logo);
    $loginTitle = $overrideText('loginTitle', 120) ?: $title;
    $loginSubtitle = $overrideText('loginSubtitle', 120) ?: $subtitle;

    $mobileShowLogo = $bool('mobileShowLogo', true);
    $mobileShowTitle = $bool('mobileShowTitle', true);
    $mobileLogoIconOnly = $bool('mobileLogoIconOnly', true);
    $mobileLogoUrl = $overrideUrl('mobileLogoUrl') ?: ($mobileLogoIconOnly ? $appIcon : $logo);
    $mobileTitle = $overrideText('mobileTitle', 120) ?: $title;

    $idCardShowLogo = $bool('idCardShowLogo', true);
    $idCardShowTitle = $bool('idCardShowTitle', true);
    $idCardShowBranch = $bool('idCardShowBranch', true);
    $idCardShowContact = $bool('idCardShowContact', true);
    $idCardShowQr = $bool('idCardShowQr', true);
    $idCardLogoIconOnly = $bool('idCardLogoIconOnly', false);
    $idCardLogoUrl = $overrideUrl('idCardLogoUrl') ?: ($idCardLogoIconOnly ? $appIcon : $logo);
    $idCardTitle = $overrideText('idCardTitle', 120) ?: $title;
    $idCardFooterNote = $overrideText('idCardFooterNote', 200) ?: 'Scan QR to verify authenticity';
    $idCardContactPhone = $overrideText('idCardContactPhone', 40) ?: $contactPhone;
    $idCardContactEmail = $overrideText('idCardContactEmail', 160) ?: $contactEmail;

    $googleEnabled = !empty($cfg['googleOAuthEnabled']) && (string)$cfg['googleOAuthEnabled'] !== '0' && (string)$cfg['googleOAuthEnabled'] !== 'false';
    $googleClientId = oxyfitSafeText($cfg['googleClientId'] ?? '', 200);
    $googleClientSecretRaw = (string)($cfg['googleClientSecret'] ?? '');
    $googleClientSecretStored = $googleClientSecretRaw;
    $googleClientSecretPlain = $googleClientSecretRaw !== '' ? oxyfitDecryptSecret($googleClientSecretRaw) : '';
    $googleLoginReady = $googleEnabled && $googleClientId !== '' && $googleClientSecretPlain !== '';

    // Read OIDC flags from the already-loaded config map (avoid oidcGetProviderConfig → branding recursion).
    $oidcIssuer = rtrim(trim((string)($cfg['oidc_issuer'] ?? '')), '/');
    $oidcClientId = trim((string)($cfg['oidc_client_id'] ?? ''));
    $oidcSecretEnc = (string)($cfg['oidc_client_secret'] ?? '');
    $oidcSecretPlain = $oidcSecretEnc !== '' ? oxyfitDecryptSecret($oidcSecretEnc) : '';
    $oidcFlag = filter_var($cfg['oidc_enabled'] ?? '0', FILTER_VALIDATE_BOOLEAN);
    $oidcEnabled = $oidcFlag && $oidcIssuer !== '' && $oidcClientId !== '' && $oidcSecretPlain !== '';
    $oidcProviderLabel = trim((string)($cfg['oidc_provider_label'] ?? 'OpenID Connect')) ?: 'OpenID Connect';

    $businessCategory = normalizeBusinessCategoryId($cfg['businessCategory'] ?? ($inst['businessCategory'] ?? 'martial_arts'));
    $terminology = resolveInstitutionTerminology($inst ?: [], $cfg);
    $enabledModules = resolveInstitutionEnabledModules($inst ?: [], $cfg);
    $currency = oxyfitSafeText($cfg['currency'] ?? ($inst['currency'] ?? 'INR'), 10) ?: 'INR';
    $timezone = oxyfitSafeText(($inst['timezone'] ?? '') ?: ($cfg['timezone'] ?? 'Asia/Kolkata'), 64) ?: 'Asia/Kolkata';
    $locale = oxyfitSafeText($cfg['locale'] ?? ($inst['locale'] ?? 'en-IN'), 20) ?: 'en-IN';

    $bannerCfg = oxyfitNormalizeMainBannerConfig($effectiveCfg['mainBannerConfig'] ?? []);
    $galleryCfg = oxyfitNormalizeInstagramGalleryConfig($effectiveCfg['instagramGalleryConfig'] ?? []);

    $data = [
        'mainBannerConfig' => $bannerCfg,
        'instagramGalleryConfig' => $galleryCfg,
        'appTitle' => $title,
        'appSubtitle' => $subtitle,
        'version' => $version,
        'logoUrl' => $logo,
        'faviconUrl' => $favicon,
        'appIcon' => $appIcon,
        'primaryColor' => $primaryColor,
        'footerText' => $footerText,
        'footerLink' => $footerLink,
        'supportUrl' => $supportUrl,
        'privacyUrl' => $privacyUrl,
        'termsUrl' => $termsUrl,
        'loginBackgroundUrl' => $loginBackground,
        'legalContent' => $legalContent,
        'receiptHeader' => $receiptHeader,
        'receiptFooter' => $receiptFooter,
        'whatsappSignature' => $whatsappSignature,
        'contactPhone' => $contactPhone,
        'contactEmail' => $contactEmail,
        'businessCategory' => $businessCategory,
        'businessCategoryLabel' => getBusinessCategoryDefinition($businessCategory)['name'],
        'terminology' => $terminology,
        'enabledModules' => $enabledModules,
        'currency' => $currency,
        'timezone' => $timezone,
        'locale' => $locale,
        'sidebarShowLogo' => $sidebarShowLogo,
        'sidebarShowTitle' => $sidebarShowTitle,
        'sidebarShowSubtitle' => $sidebarShowSubtitle,
        'sidebarLogoIconOnly' => $sidebarLogoIconOnly,
        'sidebarLogoUrl' => $sidebarLogoUrl,
        'sidebarTitle' => $sidebarTitle,
        'sidebarSubtitle' => $sidebarSubtitle,
        'loginShowLogo' => $loginShowLogo,
        'loginShowTitle' => $loginShowTitle,
        'loginShowSubtitle' => $loginShowSubtitle,
        'loginShowVersion' => $loginShowVersion,
        'loginLogoIconOnly' => $loginLogoIconOnly,
        'loginLogoUrl' => $loginLogoUrl,
        'loginTitle' => $loginTitle,
        'loginSubtitle' => $loginSubtitle,
        'mobileShowLogo' => $mobileShowLogo,
        'mobileShowTitle' => $mobileShowTitle,
        'mobileLogoIconOnly' => $mobileLogoIconOnly,
        'mobileLogoUrl' => $mobileLogoUrl,
        'mobileTitle' => $mobileTitle,
        'idCardShowLogo' => $idCardShowLogo,
        'idCardShowTitle' => $idCardShowTitle,
        'idCardShowBranch' => $idCardShowBranch,
        'idCardShowContact' => $idCardShowContact,
        'idCardShowQr' => $idCardShowQr,
        'idCardLogoIconOnly' => $idCardLogoIconOnly,
        'idCardLogoUrl' => $idCardLogoUrl,
        'idCardTitle' => $idCardTitle,
        'idCardFooterNote' => $idCardFooterNote,
        'idCardContactPhone' => $idCardContactPhone,
        'idCardContactEmail' => $idCardContactEmail,
        'siteUrl' => $siteUrl,
        'productDomain' => $domainCfg['saasDomain'],
        'productUrl' => $domainCfg['publicUrl'],
        'docsUrl' => $domainCfg['docsUrl'],
        'googleOAuthEnabled' => $googleLoginReady,
        'googleLoginConfigured' => $googleLoginReady,
        'googleClientId' => $googleLoginReady ? $googleClientId : '',
        'googleRedirectUri' => $siteUrl . '/api/auth/google/callback',
        'oidcEnabled' => $oidcEnabled,
        'oidcProviderLabel' => $oidcProviderLabel,
    ];

    if ($includeSecrets) {
        $data['googleClientIdStored'] = $googleClientId;
        $data['googleClientSecret'] = $googleClientSecretPlain;
        $data['googleClientSecretMasked'] = maskSecretValue($googleClientSecretPlain);
    }

    return $data;
}

/**
 * Branding payload safe to expose on unauthenticated pages / public APIs.
 */
function getPublicBrandingPayload(?PDO $db = null) {
    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    $instId = resolveInstitutionIdByHost($db, 'inst_default');
    $b = getSiteBrandingConfig($db, $instId, false);
    return [
        'mainBannerConfig' => $b['mainBannerConfig'] ?? oxyfitDefaultMainBannerConfig(),
        'instagramGalleryConfig' => $b['instagramGalleryConfig'] ?? oxyfitDefaultInstagramGalleryConfig(),
        'appTitle' => $b['appTitle'],
        'appSubtitle' => $b['appSubtitle'],
        'version' => $b['version'],
        'logoUrl' => $b['logoUrl'],
        'faviconUrl' => $b['faviconUrl'],
        'appIcon' => $b['appIcon'],
        'primaryColor' => $b['primaryColor'],
        'footerText' => $b['footerText'],
        'footerLink' => $b['footerLink'],
        'supportUrl' => $b['supportUrl'],
        'privacyUrl' => $b['privacyUrl'],
        'termsUrl' => $b['termsUrl'],
        'loginBackgroundUrl' => $b['loginBackgroundUrl'],
        'legalContent' => $b['legalContent'],
        'contactPhone' => $b['contactPhone'],
        'contactEmail' => $b['contactEmail'],
        'businessCategory' => $b['businessCategory'] ?? 'martial_arts',
        'businessCategoryLabel' => $b['businessCategoryLabel'] ?? '',
        'terminology' => $b['terminology'] ?? getDefaultTerminologyForCategory('martial_arts'),
        'enabledModules' => $b['enabledModules'] ?? getDefaultModulesForCategory('martial_arts'),
        'currency' => $b['currency'] ?? 'INR',
        'timezone' => $b['timezone'] ?? 'Asia/Kolkata',
        'locale' => $b['locale'] ?? 'en-IN',
        'sidebarShowLogo' => $b['sidebarShowLogo'],
        'sidebarShowTitle' => $b['sidebarShowTitle'],
        'sidebarShowSubtitle' => $b['sidebarShowSubtitle'],
        'sidebarLogoIconOnly' => $b['sidebarLogoIconOnly'],
        'sidebarLogoUrl' => $b['sidebarLogoUrl'],
        'sidebarTitle' => $b['sidebarTitle'],
        'sidebarSubtitle' => $b['sidebarSubtitle'],
        'loginShowLogo' => $b['loginShowLogo'],
        'loginShowTitle' => $b['loginShowTitle'],
        'loginShowSubtitle' => $b['loginShowSubtitle'],
        'loginShowVersion' => $b['loginShowVersion'],
        'loginLogoIconOnly' => $b['loginLogoIconOnly'],
        'loginLogoUrl' => $b['loginLogoUrl'],
        'loginTitle' => $b['loginTitle'],
        'loginSubtitle' => $b['loginSubtitle'],
        'mobileShowLogo' => $b['mobileShowLogo'],
        'mobileShowTitle' => $b['mobileShowTitle'],
        'mobileLogoIconOnly' => $b['mobileLogoIconOnly'],
        'mobileLogoUrl' => $b['mobileLogoUrl'],
        'mobileTitle' => $b['mobileTitle'],
        'idCardShowLogo' => $b['idCardShowLogo'],
        'idCardShowTitle' => $b['idCardShowTitle'],
        'idCardShowBranch' => $b['idCardShowBranch'],
        'idCardShowContact' => $b['idCardShowContact'],
        'idCardShowQr' => $b['idCardShowQr'],
        'idCardLogoIconOnly' => $b['idCardLogoIconOnly'],
        'idCardLogoUrl' => $b['idCardLogoUrl'],
        'idCardTitle' => $b['idCardTitle'],
        'idCardFooterNote' => $b['idCardFooterNote'],
        'idCardContactPhone' => $b['idCardContactPhone'],
        'idCardContactEmail' => $b['idCardContactEmail'],
        'googleOAuthEnabled' => $b['googleOAuthEnabled'],
        'googleClientId' => $b['googleClientId'],
        'googleRedirectUri' => $b['googleRedirectUri'],
        'oidcEnabled' => !empty($b['oidcEnabled']),
        'oidcProviderLabel' => $b['oidcProviderLabel'] ?? 'OpenID Connect',
    ];
}

/**
 * Central website Main Banner and Instagram Gallery configuration (stored in config table,
 * editable by ROOT under Branding → Website banner & gallery). No scraping or credentials.
 */
function oxyfitDefaultMainBannerConfig() {
    return ['enabled' => false, 'imageUrl' => '', 'alt' => '', 'linkUrl' => '', 'heading' => '', 'body' => ''];
}

function oxyfitDefaultInstagramGalleryConfig() {
    return ['enabled' => false, 'profileUrl' => '', 'title' => '', 'subtitle' => '', 'items' => []];
}

function oxyfitDecodeConfigJson($value, $default = []) {
    if (is_array($value)) return $value;
    if (is_string($value) && trim($value) !== '') {
        $decoded = json_decode($value, true);
        if (is_array($decoded)) return $decoded;
    }
    return $default;
}

function oxyfitIsValidImageAssetUrl($url) {
    $url = trim((string)$url);
    if ($url === '') return false;
    $clean = sanitizeConfigUrl($url);
    if ($clean === '') return false;
    $path = (string)(parse_url($clean, PHP_URL_PATH) ?? $clean);
    return (bool)preg_match('/\.(png|jpe?g|webp|gif|avif)$/i', $path);
}

function oxyfitNormalizeMainBannerConfig($value, array &$errors = []) {
    $defaults = oxyfitDefaultMainBannerConfig();
    $in = oxyfitDecodeConfigJson($value, []);
    $out = $defaults;
    if (array_key_exists('enabled', $in)) {
        $out['enabled'] = is_bool($in['enabled']) ? $in['enabled'] : filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN);
    }
    $imageUrl = is_scalar($in['imageUrl'] ?? null) ? trim((string)$in['imageUrl']) : '';
    if ($imageUrl !== '') {
        if (strlen($imageUrl) > 2048) {
            $errors[] = 'Banner image URL is too long.';
        } elseif (!oxyfitIsValidImageAssetUrl($imageUrl)) {
            $errors[] = 'Banner image must be a PNG, JPG, WebP, GIF or AVIF URL.';
        } else {
            $out['imageUrl'] = sanitizeConfigUrl($imageUrl);
        }
    }
    $alt = is_scalar($in['alt'] ?? null) ? trim(strip_tags((string)$in['alt'])) : '';
    if (mb_strlen($alt) > 160) $alt = mb_substr($alt, 0, 160);
    $out['alt'] = oxyfitSafeText($alt, 160);
    $linkUrl = is_scalar($in['linkUrl'] ?? null) ? trim((string)$in['linkUrl']) : '';
    if ($linkUrl !== '') {
        if (strlen($linkUrl) > 2048) {
            $errors[] = 'Banner link URL is too long.';
        } elseif (sanitizeConfigUrl($linkUrl) === '') {
            $errors[] = 'Banner link must be a valid http(s) URL or safe path.';
        } else {
            $out['linkUrl'] = sanitizeConfigUrl($linkUrl);
        }
    }
    $out['heading'] = oxyfitSafeText($in['heading'] ?? '', 120);
    $out['body'] = oxyfitSafeText($in['body'] ?? '', 240);
    return $out;
}

function oxyfitNormalizeInstagramGalleryConfig($value, array &$errors = []) {
    $defaults = oxyfitDefaultInstagramGalleryConfig();
    $in = oxyfitDecodeConfigJson($value, []);
    $out = $defaults;
    if (array_key_exists('enabled', $in)) {
        $out['enabled'] = is_bool($in['enabled']) ? $in['enabled'] : filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN);
    }
    $isInstagram = static function ($url) {
        $parts = parse_url((string)$url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') return false;
        $host = strtolower((string)($parts['host'] ?? ''));
        return in_array($host, ['instagram.com', 'www.instagram.com'], true);
    };
    $profileUrl = is_scalar($in['profileUrl'] ?? null) ? trim((string)$in['profileUrl']) : '';
    if ($profileUrl !== '') {
        if (strlen($profileUrl) > 2048 || !$isInstagram($profileUrl) || !preg_match('#^/[_A-Za-z0-9.]+/?$#', (string)(parse_url($profileUrl, PHP_URL_PATH) ?: ''))) {
            $errors[] = 'Instagram profile URL must be a profile link such as https://www.instagram.com/yourbusiness/.';
        } else {
            $out['profileUrl'] = rtrim($profileUrl, '/') . '/';
        }
    }
    $out['title'] = oxyfitSafeText($in['title'] ?? '', 120);
    $out['subtitle'] = oxyfitSafeText($in['subtitle'] ?? '', 240);
    $items = is_array($in['items'] ?? null) ? $in['items'] : [];
    $cleanItems = [];
    foreach ($items as $idx => $item) {
        if (!is_array($item)) continue;
        $url = is_scalar($item['url'] ?? null) ? trim((string)$item['url']) : '';
        if ($url === '') continue;
        $path = (string)(parse_url($url, PHP_URL_PATH) ?: '');
        if (count($cleanItems) >= 24) {
            $errors[] = 'Instagram gallery supports at most 24 posts.';
            break;
        }
        if (strlen($url) > 2048 || !$isInstagram($url) || !preg_match('#^/(p|reel|tv)/[A-Za-z0-9_\-]+/?$#', $path)) {
            $errors[] = 'Gallery item ' . ($idx + 1) . ' must be an Instagram post, reel or TV link.';
            continue;
        }
        $entry = [
            'url' => rtrim($url, '/') . '/',
            'caption' => oxyfitSafeText($item['caption'] ?? '', 160),
            'alt' => oxyfitSafeText($item['alt'] ?? '', 160),
        ];
        $img = is_scalar($item['imageUrl'] ?? null) ? trim((string)$item['imageUrl']) : '';
        if ($img !== '') {
            if (!oxyfitIsValidImageAssetUrl($img)) {
                $errors[] = 'Gallery item ' . ($idx + 1) . ' image must be a PNG, JPG or WebP URL.';
            } else {
                $entry['imageUrl'] = sanitizeConfigUrl($img);
            }
        }
        $cleanItems[] = $entry;
    }
    $out['items'] = $cleanItems;
    return $out;
}

/**
 * Validate and normalise a map of admin/branding config keys for persistence.
 * Only explicitly allowed keys are accepted; values are sanitised by type.
 *
 * @param array $input     Raw requested key => value pairs.
 * @param array $existing  Current config map (key => stored value).
 * @param bool  $allowSecrets Whether secret/smtp keys may be written (Root only).
 * @return array ['updates' => array<string,string>, 'errors' => string[]]
 */
function oxyfitSanitizeConfigUpdates(array $input, array $existing = [], $allowSecrets = true) {
    $updates = [];
    $errors = [];

    $urlKeys = [
        'logoUrl' => 2048, 'faviconUrl' => 2048, 'appIcon' => 2048,
        'footerLink' => 2048, 'supportUrl' => 2048, 'privacyUrl' => 2048,
        'termsUrl' => 2048, 'loginBackgroundUrl' => 2048,
        'sidebarLogoUrl' => 2048, 'loginLogoUrl' => 2048,
        'mobileLogoUrl' => 2048, 'idCardLogoUrl' => 2048
    ];
    $textKeys = [
        'appTitle' => 120, 'appSubtitle' => 120, 'footerText' => 200,
        'receiptHeader' => 200, 'receiptFooter' => 500, 'whatsappSignature' => 200,
        'sidebarTitle' => 120, 'sidebarSubtitle' => 120,
        'loginTitle' => 120, 'loginSubtitle' => 120,
        'mobileTitle' => 120,
        'idCardTitle' => 120, 'idCardFooterNote' => 200,
        'businessCategory' => 50, 'currency' => 10, 'timezone' => 64, 'locale' => 20,
        'terminologyJson' => 8000, 'enabledModules' => 4000
    ];

    $boolKeys = [
        'sidebarShowLogo', 'sidebarShowTitle', 'sidebarShowSubtitle',
        'loginShowLogo', 'loginShowTitle', 'loginShowSubtitle', 'loginShowVersion',
        'mobileShowLogo', 'mobileShowTitle',
        'idCardShowLogo', 'idCardShowTitle', 'idCardShowBranch', 'idCardShowContact', 'idCardShowQr',
        // Full logo vs icon-only display mode (mutually exclusive per area; 'true' = icon-only)
        'sidebarLogoIconOnly', 'loginLogoIconOnly', 'mobileLogoIconOnly', 'idCardLogoIconOnly'
    ];
    foreach ($boolKeys as $key) {
        if (!array_key_exists($key, $input)) continue;
        $rawBool = is_bool($input[$key]) ? $input[$key] : filter_var($input[$key], FILTER_VALIDATE_BOOLEAN);
        $updates[$key] = $rawBool ? 'true' : 'false';
    }

    foreach ($urlKeys as $key => $maxLen) {
        if (!array_key_exists($key, $input)) continue;
        $raw = is_scalar($input[$key]) ? trim((string)$input[$key]) : '';
        if ($raw === '') {
            $updates[$key] = '';
            continue;
        }
        if (strlen($raw) > $maxLen) {
            $errors[] = "The value for {$key} is too long.";
            continue;
        }
        $clean = sanitizeConfigUrl($raw);
        if ($clean === '') {
            $errors[] = "The value for {$key} is not a valid URL or safe path.";
            continue;
        }
        $updates[$key] = $clean;
    }

    foreach ($textKeys as $key => $maxLen) {
        if (!array_key_exists($key, $input)) continue;
        if (!is_scalar($input[$key]) && $input[$key] !== null) {
            $errors[] = "The value for {$key} must be text.";
            continue;
        }
        if ($key === 'timezone') {
            $tzRaw = trim((string)($input[$key] ?? ''));
            if ($tzRaw === '' || !function_exists('oxyfitIsValidTimezone') || oxyfitIsValidTimezone($tzRaw)) {
                $updates[$key] = $tzRaw;
            } else {
                $errors[] = 'Unknown time zone. Use an IANA identifier such as Asia/Kolkata or Europe/London.';
            }
            continue;
        }
        $updates[$key] = oxyfitSafeText((string)($input[$key] ?? ''), $maxLen);
    }

    if (array_key_exists('primaryColor', $input)) {
        $color = is_scalar($input['primaryColor']) ? trim((string)$input['primaryColor']) : '';
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $errors[] = 'Brand accent color must be a hex color like #DA092D.';
        } else {
            $updates['primaryColor'] = strtolower($color);
        }
    }

    if (array_key_exists('legalContent', $input)) {
        if (!is_scalar($input['legalContent']) && $input['legalContent'] !== null) {
            $errors[] = 'Legal content must be text.';
        } else {
            $text = str_replace(["\r\n", "\r"], "\n", (string)($input['legalContent'] ?? ''));
            $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
            $text = trim($text);
            if (mb_strlen($text) > 20000) {
                $errors[] = 'Legal content must be 20,000 characters or fewer.';
            } else {
                $updates['legalContent'] = $text;
            }
        }
    }

    if (array_key_exists('contactPhone', $input)) {
        $phone = is_scalar($input['contactPhone']) ? trim((string)$input['contactPhone']) : '';
        if ($phone !== '' && !preg_match('/^\+?[0-9][0-9\s\-().]{5,29}$/', $phone)) {
            $errors[] = 'Contact phone number is invalid.';
        } else {
            $updates['contactPhone'] = $phone;
        }
    }

    if (array_key_exists('contactEmail', $input)) {
        $email = is_scalar($input['contactEmail']) ? trim((string)$input['contactEmail']) : '';
        if ($email !== '') {
            $ev = validateEmailValue($email, false);
            if (empty($ev['valid'])) {
                $errors[] = 'Contact email address is invalid.';
            } else {
                $updates['contactEmail'] = $ev['email'];
            }
        } else {
            $updates['contactEmail'] = '';
        }
    }

    if (array_key_exists('idCardContactPhone', $input)) {
        $phone = is_scalar($input['idCardContactPhone']) ? trim((string)$input['idCardContactPhone']) : '';
        if ($phone !== '' && !preg_match('/^\+?[0-9][0-9\s\-().]{5,29}$/', $phone)) {
            $errors[] = 'ID card contact phone number is invalid.';
        } else {
            $updates['idCardContactPhone'] = $phone;
        }
    }

    if (array_key_exists('idCardContactEmail', $input)) {
        $email = is_scalar($input['idCardContactEmail']) ? trim((string)$input['idCardContactEmail']) : '';
        if ($email !== '') {
            $ev = validateEmailValue($email, false);
            if (empty($ev['valid'])) {
                $errors[] = 'ID card contact email address is invalid.';
            } else {
                $updates['idCardContactEmail'] = $ev['email'];
            }
        } else {
            $updates['idCardContactEmail'] = '';
        }
    }

    if (array_key_exists('newAdmissionEnabled', $input)) {
        $updates['newAdmissionEnabled'] = filter_var($input['newAdmissionEnabled'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $updates['new_admission_active'] = filter_var($input['newAdmissionEnabled'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
    }
    if (array_key_exists('new_admission_active', $input)) {
        $updates['new_admission_active'] = filter_var($input['new_admission_active'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
    }
    if (array_key_exists('beltExamEnabled', $input)) {
        $updates['beltExamEnabled'] = filter_var($input['beltExamEnabled'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        $updates['belt_exam_active'] = filter_var($input['beltExamEnabled'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
    }
    if (array_key_exists('belt_exam_active', $input)) {
        $updates['belt_exam_active'] = filter_var($input['belt_exam_active'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
    }
    if (array_key_exists('beltExamLimit', $input)) {
        $limit = is_numeric($input['beltExamLimit']) ? (int)$input['beltExamLimit'] : -1;
        if ($limit < 0 || $limit > 100000) {
            $errors[] = 'Belt exam limit must be between 0 and 100000.';
        } else {
            $updates['beltExamLimit'] = (string)$limit;
        }
    }
    if (array_key_exists('mainBannerConfig', $input)) {
        $bannerErrors = [];
        $banner = oxyfitNormalizeMainBannerConfig($input['mainBannerConfig'], $bannerErrors);
        if ($bannerErrors) $errors = array_merge($errors, $bannerErrors);
        else $updates['mainBannerConfig'] = json_encode($banner, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if (array_key_exists('instagramGalleryConfig', $input)) {
        $galleryErrors = [];
        $gallery = oxyfitNormalizeInstagramGalleryConfig($input['instagramGalleryConfig'], $galleryErrors);
        if ($galleryErrors) $errors = array_merge($errors, $galleryErrors);
        else $updates['instagramGalleryConfig'] = json_encode($gallery, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if (array_key_exists('beltExamExpiry', $input)) {
        $expiry = is_scalar($input['beltExamExpiry']) ? trim((string)$input['beltExamExpiry']) : '';
        if ($expiry !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $expiry);
            if (!$dt || $dt->format('Y-m-d') !== $expiry) {
                $errors[] = 'Belt exam expiry must be a valid date in YYYY-MM-DD format.';
            } else {
                $updates['beltExamExpiry'] = $expiry;
            }
        } else {
            $updates['beltExamExpiry'] = '';
        }
    }

    if (!$allowSecrets) {
        return ['updates' => $updates, 'errors' => $errors];
    }

    if (array_key_exists('googleOAuthEnabled', $input)) {
        $updates['googleOAuthEnabled'] = filter_var($input['googleOAuthEnabled'], FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
    }
    if (array_key_exists('googleClientId', $input)) {
        $cid = is_scalar($input['googleClientId']) ? trim((string)$input['googleClientId']) : '';
        if ($cid !== '' && !preg_match('/^[A-Za-z0-9._\-]{6,190}\.apps\.googleusercontent\.com$/', $cid)) {
            $errors[] = 'Google Client ID must end with .apps.googleusercontent.com.';
        } else {
            $updates['googleClientId'] = $cid;
        }
    }
    $existingSecretStored = (string)($existing['googleClientSecret'] ?? '');
    $existingSecretExists = $existingSecretStored !== '' && oxyfitDecryptSecret($existingSecretStored) !== '';
    if (!empty($input['googleClientSecretClear'])) {
        $updates['googleClientSecret'] = '';
    } elseif (array_key_exists('googleClientSecret', $input)) {
        $secret = is_scalar($input['googleClientSecret']) ? trim((string)$input['googleClientSecret']) : '';
        $isMask = ($secret === '••••••••' || $secret === '********');
        if ($isMask || $secret === '') {
            if (!$existingSecretExists && $secret === '') {
                // Nothing to preserve; leave unset unless explicitly clearing.
            }
        } elseif (!preg_match('/^[A-Za-z0-9_\-\/+]{6,200}$/', $secret)) {
            $errors[] = 'Google Client Secret contains invalid characters.';
        } else {
            $updates['googleClientSecret'] = oxyfitEncryptSecret($secret);
        }
    }

    if (array_key_exists('smtp', $input)) {
        if (!is_array($input['smtp'])) {
            $errors[] = 'SMTP configuration must be an object.';
        } else {
            $in = $input['smtp'];
            $existingSmtp = [];
            if (!empty($existing['smtp'])) {
                $decodedExisting = is_string($existing['smtp']) ? json_decode($existing['smtp'], true) : $existing['smtp'];
                if (is_array($decodedExisting)) $existingSmtp = $decodedExisting;
            }
            $host = is_scalar($in['host'] ?? null) ? trim((string)$in['host']) : '';
            $port = is_numeric($in['port'] ?? null) ? (int)$in['port'] : 587;
            $enc = strtolower(trim((string)($in['encryption'] ?? 'tls')));
            $username = oxyfitSafeText($in['username'] ?? '', 200);
            $fromName = oxyfitSafeText($in['fromName'] ?? '', 120);
            $fromEmail = trim((string)($in['fromEmail'] ?? ''));
            $passIn = is_scalar($in['password'] ?? null) ? trim((string)$in['password']) : '';

            if ($host === '' || strlen($host) > 253 || !preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $host)) {
                $errors[] = 'SMTP host is invalid.';
            }
            if ($port < 1 || $port > 65535) {
                $errors[] = 'SMTP port must be between 1 and 65535.';
            }
            if (!in_array($enc, ['tls', 'ssl', 'none', ''], true)) {
                $errors[] = 'SMTP encryption must be tls, ssl, or none.';
            }
            if ($fromEmail !== '') {
                $ev = validateEmailValue($fromEmail, false);
                if (empty($ev['valid'])) {
                    $errors[] = 'SMTP from email address is invalid.';
                } else {
                    $fromEmail = $ev['email'];
                }
            }
            $passStored = '';
            if ($passIn !== '' && $passIn !== '••••••••' && $passIn !== '********') {
                $passStored = oxyfitEncryptSecret($passIn);
            } elseif (!empty($existingSmtp['password'])) {
                $passStored = (string)$existingSmtp['password'];
            } elseif (!empty($existingSmtp['passwordEnc'])) {
                $passStored = (string)$existingSmtp['passwordEnc'];
            }
            if (empty($errors)) {
                $updates['smtp'] = json_encode([
                    'host' => $host,
                    'port' => $port,
                    'encryption' => ($enc === 'none') ? '' : $enc,
                    'username' => $username,
                    'password' => $passStored,
                    'fromName' => $fromName,
                    'fromEmail' => $fromEmail,
                    'isDefault' => true
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
    }

    return ['updates' => $updates, 'errors' => $errors];
}

/**
 * Platform public subscription pricing configuration (ROOT-controlled).
 * Rates are never invented: until ROOT saves real values, pricing stays unconfigured and checkout disabled.
 */
function oxyfitDefaultPricingConfig() {
    return [
        'configured' => false,
        'checkoutEnabled' => false,
        'active' => true,
        'effectiveFrom' => null,
        'trialDays' => 0,
        'version' => 1,
        'currency' => 'INR',
        'currencySymbol' => '₹',
        'includedBranches' => 1,
        // Approved base monthly price restored from the historical public pricing page (v1.5.10, commit 9d05cc7).
        // Per-branch add-on rates are deliberately left unset until an authorised manager configures them;
        // they are never guessed or fabricated.
        'baseSubscription' => 1799.0,
        'branchAddOnRate' => null,
        'taxRate' => 0.0,
        'taxLabel' => 'GST',
        'taxNote' => 'Prices exclude GST. GST is added to the invoice where applicable.',
        'billingNote' => 'Every plan includes every feature. Longer billing cycles simply cost less per month.',
        'billingCycles' => [
            ['key' => 'monthly', 'label' => 'Monthly', 'months' => 1, 'discountPct' => 0, 'price' => 1799.0, 'badge' => '', 'summary' => 'Pay month to month. Cancel any time.', 'popular' => false],
            ['key' => 'quarterly', 'label' => '3 months', 'months' => 3, 'discountPct' => 5.0, 'price' => 5099.0, 'badge' => 'Save 5%', 'summary' => 'Billed every 3 months.', 'popular' => false],
            ['key' => 'half_yearly', 'label' => '6 months', 'months' => 6, 'discountPct' => 10.0, 'price' => 9699.0, 'badge' => 'Save 10%', 'summary' => 'Billed every 6 months.', 'popular' => false],
            ['key' => 'yearly', 'label' => 'Yearly', 'months' => 12, 'discountPct' => 16.67, 'price' => 17990.0, 'badge' => '2 months free', 'summary' => 'Billed once a year — pay for 10 months, get 12.', 'popular' => true],
        ],
        'defaultCycle' => 'monthly',
        'planName' => 'OxyFit Subscription',
        'planSummary' => 'Complete OxyFit platform with one branch included. Every subscription includes every product feature; additional branches are charged at the configured branch rate.',
        'plans' => [],
        'inclusions' => [
            'Every module and every role',
            'Member portal with online fee payment',
            'Multiple branches and staff accounts',
            'Email and WhatsApp notifications',
            'Data export to CSV and Excel',
            'Onboarding help and email support',
        ],
        'addons' => [],
        'addonCatalog' => [],
        'discounts' => [],
        // Configurable multi-branch package rules. The 3-branch (1 included + 2 additional) 10%
        // discount is the approved rule; other tier discounts are configurable by authorised managers.
        'branchPackages' => [
            ['id' => 'standard', 'label' => 'Standard (pay per additional branch)', 'minBranches' => 1, 'maxBranches' => 2, 'discountPct' => 0.0, 'enterprise' => false, 'active' => true],
            ['id' => 'branch_3', 'label' => '3-branch package', 'minBranches' => 3, 'maxBranches' => 3, 'discountPct' => 10.0, 'enterprise' => false, 'active' => true],
            ['id' => 'up_to_5', 'label' => 'Up to 5 branches', 'minBranches' => 4, 'maxBranches' => 5, 'discountPct' => 0.0, 'enterprise' => false, 'active' => true],
            ['id' => 'up_to_10', 'label' => 'Up to 10 branches', 'minBranches' => 6, 'maxBranches' => 10, 'discountPct' => 0.0, 'enterprise' => false, 'active' => true],
            ['id' => 'enterprise', 'label' => 'Enterprise (11+ branches)', 'minBranches' => 11, 'maxBranches' => 500, 'discountPct' => 0.0, 'enterprise' => true, 'active' => true],
        ],
        'pricingManagers' => [],
        'notes' => 'Prices exclude GST. GST is added to the invoice where applicable. Every plan includes every feature. Additional branches are charged per branch as configured. Existing subscriptions and issued invoices are never altered by later price changes.',
        'updatedAt' => null,
        'updatedBy' => null,
    ];
}

function oxyfitGetPricingConfig(?PDO $db = null) {
    $defaults = oxyfitDefaultPricingConfig();
    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    if (!$db) return $defaults;
    try {
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'platformPricingConfig' LIMIT 1");
        $stmt->execute();
        $raw = $stmt->fetchColumn();
        if ($raw === false || $raw === null || trim((string)$raw) === '') return $defaults;
        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) return $defaults;
        $merged = array_merge($defaults, $decoded);
        $merged['configured'] = is_numeric($merged['baseSubscription'] ?? null) && (float)$merged['baseSubscription'] > 0
            && is_numeric($merged['branchAddOnRate'] ?? null) && (float)$merged['branchAddOnRate'] > 0;
        $merged['checkoutEnabled'] = $merged['configured'] && !empty($decoded['checkoutEnabled']);
        return $merged;
    } catch (Throwable $e) {
        return $defaults;
    }
}

function oxyfitNormalizePricingConfig(array $in, array &$errors = []) {
    $out = oxyfitDefaultPricingConfig();
    $currency = strtoupper(trim((string)($in['currency'] ?? 'INR')));
    if (!preg_match('/^[A-Z]{3}$/', $currency)) {
        $errors[] = 'Currency must be a 3-letter ISO code.';
        $currency = 'INR';
    }
    $out['currency'] = $currency;
    $symbolMap = ['INR' => '₹', 'USD' => '$', 'GBP' => '£', 'EUR' => '€', 'AED' => 'د.إ', 'AUD' => 'A$', 'CAD' => 'C$', 'SGD' => 'S$'];
    $symbolIn = trim((string)($in['currencySymbol'] ?? ''));
    if ($symbolIn !== '') {
        if (function_exists('mb_substr')) $symbolIn = mb_substr($symbolIn, 0, 6);
        $out['currencySymbol'] = $symbolIn;
    } else {
        $out['currencySymbol'] = $symbolMap[$currency] ?? $currency;
    }

    $parseMoney = static function ($value, string $label, bool $required, array &$errors, bool $allowZero = false) {
        if ($value === null || $value === '' || (is_string($value) && trim($value) === '')) {
            if ($required) $errors[] = $label . ' is required.';
            return null;
        }
        if (!is_numeric($value) || (float)$value < 0 || (float)$value > 100000000) {
            $errors[] = $label . ' must be a valid non-negative amount.';
            return null;
        }
        if (!$allowZero && (float)$value <= 0) {
            $errors[] = $label . ' must be greater than zero.';
            return null;
        }
        return round((float)$value, 2);
    };
    // Rates may be left empty to keep pricing unconfigured (draft); they are never guessed or defaulted.
    $base = $parseMoney($in['baseSubscription'] ?? null, 'Base subscription', false, $errors);
    $addon = $parseMoney($in['branchAddOnRate'] ?? null, 'Branch add-on rate', false, $errors);
    if ($addon !== null && $addon <= 0) {
        $errors[] = 'Branch add-on rate must be greater than zero so additional branches are paid add-ons.';
    }
    $out['baseSubscription'] = $base;
    $out['branchAddOnRate'] = $addon;
    $out['includedBranches'] = 1; // Legacy top-level config always includes one branch.

    $taxRate = $in['taxRate'] ?? 0;
    if (!is_numeric($taxRate) || (float)$taxRate < 0 || (float)$taxRate > 100) {
        $errors[] = 'Tax rate must be between 0 and 100 percent.';
        $taxRate = 0;
    }
    $out['taxRate'] = round((float)$taxRate, 4);
    $out['taxLabel'] = oxyfitSafeText($in['taxLabel'] ?? 'Applicable taxes', 80) ?: 'Applicable taxes';

    $cyclesIn = $in['billingCycles'] ?? null;
    if (is_array($cyclesIn) && !empty($cyclesIn)) {
        $cycles = [];
        $seen = [];
        foreach ($cyclesIn as $c) {
            if (!is_array($c)) continue;
            $key = strtolower(trim((string)($c['key'] ?? '')));
            $key = preg_replace('/[^a-z0-9_]/', '', $key);
            if ($key === '' || isset($seen[$key]) || strlen($key) > 20) continue;
            $label = oxyfitSafeText($c['label'] ?? ucfirst($key), 40);
            $months = (int)($c['months'] ?? 1);
            if ($months < 1 || $months > 36) {
                $errors[] = 'Each billing cycle must have a duration between 1 and 36 months.';
                $months = 1;
            }
            $discount = is_numeric($c['discountPct'] ?? 0) ? (float)$c['discountPct'] : 0;
            if ($discount < 0 || $discount > 90) {
                $errors[] = 'Billing cycle discount must be between 0 and 90 percent.';
                $discount = 0;
            }
            $fixedPrice = null;
            $priceIn = $c['price'] ?? ($c['fixedPrice'] ?? null);
            if ($priceIn !== null && $priceIn !== '' && !(is_string($priceIn) && trim($priceIn) === '')) {
                if (!is_numeric($priceIn) || (float)$priceIn <= 0 || (float)$priceIn > 100000000) {
                    $errors[] = 'Billing cycle fixed price must be a valid amount greater than zero (or left blank).';
                } else {
                    $fixedPrice = round((float)$priceIn, 2);
                }
            }
            $seen[$key] = true;
            $cycles[] = [
                'key' => $key,
                'label' => $label,
                'months' => $months,
                'discountPct' => round($discount, 2),
                'price' => $fixedPrice,
                'badge' => oxyfitSafeText($c['badge'] ?? '', 40),
                'summary' => oxyfitSafeText($c['summary'] ?? '', 300),
                'popular' => filter_var($c['popular'] ?? false, FILTER_VALIDATE_BOOLEAN) === true,
            ];
        }
        if (empty($cycles)) $errors[] = 'At least one valid billing cycle is required.';
        $out['billingCycles'] = $cycles ?: $out['billingCycles'];
    }
    $defCycle = strtolower(trim((string)($in['defaultCycle'] ?? 'monthly')));
    $validKeys = array_column($out['billingCycles'], 'key');
    if (!in_array($defCycle, $validKeys, true)) $defCycle = $validKeys[0] ?? 'monthly';
    $out['defaultCycle'] = $defCycle;

    $out['planName'] = oxyfitSafeText($in['planName'] ?? $out['planName'], 120) ?: $out['planName'];
    $out['planSummary'] = oxyfitSafeText($in['planSummary'] ?? $out['planSummary'], 600);
    $cleanList = static function ($list, int $maxItems, int $maxLen) {
        $res = [];
        if (!is_array($list)) return $res;
        foreach ($list as $item) {
            $val = is_array($item) ? ($item['label'] ?? $item['name'] ?? '') : $item;
            $val = oxyfitSafeText($val, $maxLen);
            if ($val !== '') $res[] = $val;
            if (count($res) >= $maxItems) break;
        }
        return array_values(array_unique($res));
    };
    $out['inclusions'] = $cleanList($in['inclusions'] ?? [], 40, 180);
    $out['addons'] = $cleanList($in['addons'] ?? [], 30, 180);
    $out['taxNote'] = oxyfitSafeText($in['taxNote'] ?? $out['taxNote'], 500);
    $out['billingNote'] = oxyfitSafeText($in['billingNote'] ?? $out['billingNote'], 500);
    $out['notes'] = oxyfitSafeText($in['notes'] ?? '', 1200);
    $out['checkoutEnabled'] = filter_var($in['checkoutEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN) === true;
    $out['active'] = array_key_exists('active', $in) ? filter_var($in['active'], FILTER_VALIDATE_BOOLEAN) === true : true;
    $trialDays = isset($in['trialDays']) && $in['trialDays'] !== '' ? (int)$in['trialDays'] : 0;
    if ($trialDays < 0 || $trialDays > 365) { $errors[] = 'Trial days must be between 0 and 365.'; $trialDays = 0; }
    $out['trialDays'] = $trialDays;
    $effectiveFrom = trim((string)($in['effectiveFrom'] ?? ''));
    if ($effectiveFrom !== '') {
        $ed = DateTime::createFromFormat('Y-m-d', $effectiveFrom);
        if (!$ed || $ed->format('Y-m-d') !== $effectiveFrom) {
            $errors[] = 'Effective date must be a valid YYYY-MM-DD date.';
            $effectiveFrom = '';
        }
    }
    $out['effectiveFrom'] = $effectiveFrom !== '' ? $effectiveFrom : null;
    $out['updatedAt'] = date('c');
    $out['updatedBy'] = 'root';

    // Multi-plan catalog. Plans carry their own branch inclusion, add-on pricing, trial and effective date.
    $plansIn = $in['plans'] ?? null;
    $plans = [];
    if (is_array($plansIn) && !empty($plansIn)) {
        $seenPlanIds = [];
        foreach ($plansIn as $idx => $planIn) {
            if (!is_array($planIn)) continue;
            $pid = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($planIn['id'] ?? '')) ?? '';
            if ($pid === '' || isset($seenPlanIds[$pid])) $pid = 'plan_' . ($idx + 1);
            if (isset($seenPlanIds[$pid])) $pid .= '_' . ($idx + 1);
            $seenPlanIds[$pid] = true;
            $pname = oxyfitSafeText($planIn['name'] ?? ('Plan ' . ($idx + 1)), 120);
            if ($pname === '') $pname = 'Plan ' . ($idx + 1);
            $pBase = $parseMoney($planIn['basePrice'] ?? ($planIn['baseSubscription'] ?? null), "Plan '{$pname}' base price", false, $errors);
            $pAddon = $parseMoney($planIn['additionalBranchPrice'] ?? ($planIn['branchAddOnRate'] ?? null), "Plan '{$pname}' additional branch price", false, $errors);
            $pIncluded = isset($planIn['includedBranches']) ? (int)$planIn['includedBranches'] : 1;
            if ($pIncluded < 1 || $pIncluded > 500) { $errors[] = "Plan '{$pname}' included branches must be between 1 and 500."; $pIncluded = 1; }
            $pEffective = trim((string)($planIn['effectiveFrom'] ?? ''));
            if ($pEffective !== '') {
                $pd = DateTime::createFromFormat('Y-m-d', $pEffective);
                if (!$pd || $pd->format('Y-m-d') !== $pEffective) {
                    $errors[] = "Plan '{$pname}' effective date must be YYYY-MM-DD.";
                    $pEffective = '';
                }
            }
            $pTrials = isset($planIn['trialDays']) && $planIn['trialDays'] !== '' ? (int)$planIn['trialDays'] : 0;
            if ($pTrials < 0 || $pTrials > 365) { $errors[] = "Plan '{$pname}' trial days must be between 0 and 365."; $pTrials = 0; }
            $plans[] = [
                'id' => $pid,
                'name' => $pname,
                'summary' => oxyfitSafeText($planIn['summary'] ?? '', 600),
                'basePrice' => $pBase,
                'includedBranches' => $pIncluded,
                'additionalBranchPrice' => $pAddon,
                'trialDays' => $pTrials,
                'effectiveFrom' => $pEffective !== '' ? $pEffective : null,
                'active' => array_key_exists('active', $planIn) ? filter_var($planIn['active'], FILTER_VALIDATE_BOOLEAN) === true : true,
            ];
            if (count($plans) >= 50) break;
        }
    }
    if (empty($plans) && ($base !== null || $addon !== null || !array_key_exists('plans', $in))) {
        $plans[] = [
            'id' => 'default',
            'name' => $out['planName'],
            'summary' => $out['planSummary'],
            'basePrice' => $base,
            'includedBranches' => 1,
            'additionalBranchPrice' => $addon,
            'trialDays' => $out['trialDays'],
            'effectiveFrom' => $out['effectiveFrom'],
            'active' => $out['active'],
        ];
    }
    $out['plans'] = $plans;
    // Keep legacy top-level fields synchronised with the primary active plan for backward compatibility.
    if (!empty($plans)) {
        $primary = null;
        foreach ($plans as $pl) { if (!empty($pl['active']) && $pl['basePrice'] !== null) { $primary = $pl; break; } }
        if (!$primary) $primary = $plans[0];
        if (array_key_exists('plans', $in) && !array_key_exists('baseSubscription', $in)) $out['baseSubscription'] = $primary['basePrice'];
        if (array_key_exists('plans', $in) && !array_key_exists('branchAddOnRate', $in)) $out['branchAddOnRate'] = $primary['additionalBranchPrice'];
        if (array_key_exists('plans', $in) && $base === null) $base = $primary['basePrice'];
        if (array_key_exists('plans', $in) && $addon === null) $addon = $primary['additionalBranchPrice'];
    }

    // Priced add-on catalogue (legacy plain-text addons remain supported above).
    $addonCatalogIn = $in['addonCatalog'] ?? [];
    $addonCatalog = [];
    if (is_array($addonCatalogIn)) {
        foreach ($addonCatalogIn as $idx => $ad) {
            if (!is_array($ad)) continue;
            $aid = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($ad['id'] ?? '')) ?? '';
            if ($aid === '') $aid = 'addon_' . ($idx + 1);
            $alabel = oxyfitSafeText($ad['label'] ?? ($ad['name'] ?? ''), 120);
            if ($alabel === '') continue;
            $aprice = $parseMoney($ad['price'] ?? null, "Add-on '{$alabel}' price", true, $errors, true);
            if ($aprice === null) continue;
            $aunit = strtolower(trim((string)($ad['unit'] ?? 'monthly')));
            if (!in_array($aunit, ['monthly', 'cycle'], true)) $aunit = 'monthly';
            $addonCatalog[] = [
                'id' => $aid, 'label' => $alabel, 'price' => $aprice, 'unit' => $aunit,
                'active' => array_key_exists('active', $ad) ? filter_var($ad['active'], FILTER_VALIDATE_BOOLEAN) === true : true,
            ];
            if (count($addonCatalog) >= 30) break;
        }
    }
    $out['addonCatalog'] = $addonCatalog;

    // Discount codes / promotions (optional; applied only when explicitly supplied in a quote).
    $discountsIn = $in['discounts'] ?? [];
    $discounts = [];
    if (is_array($discountsIn)) {
        $seenCodes = [];
        foreach ($discountsIn as $dcIn) {
            if (!is_array($dcIn)) continue;
            $code = strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($dcIn['code'] ?? '')) ?? '');
            if ($code === '' || isset($seenCodes[$code])) continue;
            $dtype = strtolower(trim((string)($dcIn['type'] ?? 'percent')));
            if (!in_array($dtype, ['percent', 'fixed'], true)) $dtype = 'percent';
            $dval = is_numeric($dcIn['value'] ?? null) ? (float)$dcIn['value'] : -1;
            if ($dval < 0 || ($dtype === 'percent' && $dval > 100)) {
                $errors[] = "Discount '{$code}' has an invalid value.";
                continue;
            }
            $exp = trim((string)($dcIn['expiresAt'] ?? ''));
            if ($exp !== '') {
                $xd = DateTime::createFromFormat('Y-m-d', $exp);
                if (!$xd || $xd->format('Y-m-d') !== $exp) { $errors[] = "Discount '{$code}' expiry must be YYYY-MM-DD."; $exp = ''; }
            }
            $seenCodes[$code] = true;
            $discounts[] = [
                'code' => $code, 'label' => oxyfitSafeText($dcIn['label'] ?? $code, 100), 'type' => $dtype,
                'value' => round($dval, 2), 'expiresAt' => $exp !== '' ? $exp : null,
                'active' => array_key_exists('active', $dcIn) ? filter_var($dcIn['active'], FILTER_VALIDATE_BOOLEAN) === true : true,
            ];
            if (count($discounts) >= 30) break;
        }
    }
    $out['discounts'] = $discounts;

    // Multi-branch package/discount tiers (configurable; never hardcoded on the public frontend).
    if (array_key_exists('branchPackages', $in) && is_array($in['branchPackages'])) {
        $packages = [];
        $seenPkgIds = [];
        foreach ($in['branchPackages'] as $idx => $pkgIn) {
            if (!is_array($pkgIn)) continue;
            $pkgId = strtolower(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)($pkgIn['id'] ?? '')) ?? '');
            if ($pkgId === '' || isset($seenPkgIds[$pkgId])) $pkgId = 'package_' . ($idx + 1);
            if (isset($seenPkgIds[$pkgId])) $pkgId .= '_' . ($idx + 1);
            $pkgLabel = oxyfitSafeText($pkgIn['label'] ?? '', 120);
            if ($pkgLabel === '') $pkgLabel = ucfirst(str_replace('_', ' ', $pkgId));
            $minB = isset($pkgIn['minBranches']) ? (int)$pkgIn['minBranches'] : 1;
            $maxB = isset($pkgIn['maxBranches']) ? (int)$pkgIn['maxBranches'] : 500;
            if ($minB < 1 || $minB > 500 || $maxB < 1 || $maxB > 500 || $minB > $maxB) {
                $errors[] = "Package '{$pkgLabel}' has an invalid branch range (1–500, min ≤ max).";
                continue;
            }
            $pkgDisc = is_numeric($pkgIn['discountPct'] ?? 0) ? (float)$pkgIn['discountPct'] : 0;
            if ($pkgDisc < 0 || $pkgDisc > 90) {
                $errors[] = "Package '{$pkgLabel}' discount must be between 0 and 90 percent.";
                $pkgDisc = 0;
            }
            $seenPkgIds[$pkgId] = true;
            $packages[] = [
                'id' => $pkgId,
                'label' => $pkgLabel,
                'minBranches' => $minB,
                'maxBranches' => $maxB,
                'discountPct' => round($pkgDisc, 2),
                'enterprise' => filter_var($pkgIn['enterprise'] ?? false, FILTER_VALIDATE_BOOLEAN) === true,
                'active' => array_key_exists('active', $pkgIn) ? filter_var($pkgIn['active'], FILTER_VALIDATE_BOOLEAN) === true : true,
            ];
            if (count($packages) >= 30) break;
        }
        $out['branchPackages'] = $packages;
    }
    // Usernames explicitly authorised to manage platform pricing in addition to ROOT/Administrator roles.
    $managers = [];
    $managersIn = $in['pricingManagers'] ?? $out['pricingManagers'] ?? [];
    if (is_string($managersIn)) $managersIn = preg_split('/[\r\n,]+/', $managersIn);
    if (is_array($managersIn)) {
        foreach ($managersIn as $mgr) {
            $mgr = strtolower(trim((string)$mgr));
            if ($mgr === '' || !preg_match('/^[a-z0-9._\-]{2,60}$/', $mgr)) continue;
            $managers[] = $mgr;
            if (count($managers) >= 50) break;
        }
    }
    $out['pricingManagers'] = array_values(array_unique($managers));

    $out['configured'] = $base !== null && $base > 0 && $addon !== null && $addon > 0;
    if (!$out['configured']) {
        $out['checkoutEnabled'] = false;
    }
    $out['version'] = max(1, (int)($in['version'] ?? 1));
    return $out;
}
function oxyfitPublicPricingPayload(array $cfg) {
    $today = gmdate('Y-m-d');
    $baseConfigured = is_numeric($cfg['baseSubscription'] ?? null) && (float)$cfg['baseSubscription'] > 0;
    $branchRateConfigured = is_numeric($cfg['branchAddOnRate'] ?? null) && (float)$cfg['branchAddOnRate'] > 0;
    $plans = [];
    foreach (($cfg['plans'] ?? []) as $pl) {
        if (!is_array($pl) || empty($pl['active'])) continue;
        $eff = trim((string)($pl['effectiveFrom'] ?? ''));
        if ($eff !== '' && $eff > $today) continue;
        $plBase = is_numeric($pl['basePrice'] ?? null) && (float)$pl['basePrice'] > 0;
        $plAddon = is_numeric($pl['additionalBranchPrice'] ?? null) && (float)$pl['additionalBranchPrice'] > 0;
        $plans[] = [
            'id' => $pl['id'] ?? '', 'name' => $pl['name'] ?? '', 'summary' => $pl['summary'] ?? '',
            'basePrice' => $plBase ? round((float)$pl['basePrice'], 2) : null,
            'includedBranches' => (int)($pl['includedBranches'] ?? 1),
            'additionalBranchPrice' => $plAddon ? round((float)$pl['additionalBranchPrice'], 2) : null,
            'trialDays' => (int)($pl['trialDays'] ?? 0),
            'effectiveFrom' => $pl['effectiveFrom'] ?? null,
            'baseConfigured' => $plBase,
            'configured' => $plBase && $plAddon,
        ];
    }
    $addonCatalog = [];
    foreach (($cfg['addonCatalog'] ?? []) as $ad) {
        if (!is_array($ad) || empty($ad['active'])) continue;
        $addonCatalog[] = ['id' => $ad['id'] ?? '', 'label' => $ad['label'] ?? '', 'price' => $ad['price'] ?? null, 'unit' => $ad['unit'] ?? 'monthly'];
    }
    $cycles = [];
    foreach (($cfg['billingCycles'] ?? []) as $cy) {
        if (!is_array($cy)) continue;
        $fixed = (isset($cy['price']) && is_numeric($cy['price']) && (float)$cy['price'] > 0) ? round((float)$cy['price'], 2) : null;
        $months = max(1, (int)($cy['months'] ?? 1));
        $cycles[] = [
            'key' => (string)($cy['key'] ?? ''),
            'label' => (string)($cy['label'] ?? ''),
            'months' => $months,
            'discountPct' => (float)($cy['discountPct'] ?? 0),
            'price' => $fixed,
            'badge' => (string)($cy['badge'] ?? ''),
            'summary' => (string)($cy['summary'] ?? ''),
            'popular' => !empty($cy['popular']),
            'perMonth' => $fixed !== null ? round($fixed / $months, 2) : null,
        ];
    }
    $packages = [];
    foreach (($cfg['branchPackages'] ?? []) as $pkg) {
        if (!is_array($pkg) || empty($pkg['active'])) continue;
        $packages[] = [
            'id' => (string)($pkg['id'] ?? ''),
            'label' => (string)($pkg['label'] ?? ''),
            'minBranches' => (int)($pkg['minBranches'] ?? 1),
            'maxBranches' => (int)($pkg['maxBranches'] ?? 500),
            'discountPct' => (float)($pkg['discountPct'] ?? 0),
            'enterprise' => !empty($pkg['enterprise']),
        ];
    }
    $effectiveFrom = $cfg['effectiveFrom'] ?? null;
    $activeNow = !array_key_exists('active', $cfg) || $cfg['active'] !== false;
    if ($effectiveFrom && $effectiveFrom > $today) $activeNow = false;
    $configured = $baseConfigured && $branchRateConfigured;
    return [
        'configured' => $configured,
        'baseConfigured' => $baseConfigured,
        'branchRateConfigured' => $branchRateConfigured,
        'checkoutEnabled' => $configured && (bool)$cfg['checkoutEnabled'],
        'active' => $activeNow,
        'effectiveFrom' => $effectiveFrom,
        'trialDays' => (int)($cfg['trialDays'] ?? 0),
        'version' => (int)($cfg['version'] ?? 1),
        'currency' => $cfg['currency'],
        'currencySymbol' => $cfg['currencySymbol'],
        'includedBranches' => 1,
        'baseSubscription' => $baseConfigured ? round((float)$cfg['baseSubscription'], 2) : null,
        'branchAddOnRate' => $branchRateConfigured ? round((float)$cfg['branchAddOnRate'], 2) : null,
        'taxRate' => $cfg['taxRate'],
        'taxLabel' => $cfg['taxLabel'],
        'taxNote' => (string)($cfg['taxNote'] ?? ''),
        'billingNote' => (string)($cfg['billingNote'] ?? ''),
        'billingCycles' => $cycles,
        'defaultCycle' => $cfg['defaultCycle'],
        'planName' => $cfg['planName'],
        'planSummary' => $cfg['planSummary'],
        'plans' => $plans,
        'inclusions' => $cfg['inclusions'],
        'addons' => $cfg['addons'],
        'addonCatalog' => $addonCatalog,
        'branchPackages' => $packages,
        'notes' => $cfg['notes'],
        'formula' => 'Subtotal = Base subscription for the billing period + eligible additional-branch charges (after billing-cycle and package discounts) + optional add-ons. Tax is added to the subtotal where applicable.',
    ];
}

/**
 * Server-side authoritative quote computation. Never accepts client-supplied prices or totals.
 * All branch package rules and cycle fixed prices come from the saved central configuration.
 */
function oxyfitComputePricingQuote(array $cfg, $branches, $cycleKey = '', array $options = []) {
    $today = gmdate('Y-m-d');
    if (array_key_exists('active', $cfg) && $cfg['active'] === false) {
        return ['success' => false, 'error' => 'Subscription pricing is currently inactive. Please contact us for a quote.'];
    }
    if (!empty($cfg['effectiveFrom']) && (string)$cfg['effectiveFrom'] > $today) {
        return ['success' => false, 'error' => 'Subscription pricing is not effective yet. Please contact us for a quote.'];
    }
    if (is_string($branches) && !preg_match('/^\d+$/', trim($branches))) {
        return ['success' => false, 'error' => 'Number of branches must be a whole number.'];
    }
    if (!is_int($branches) && !(is_float($branches) && floor($branches) == $branches)) {
        $b = filter_var($branches, FILTER_VALIDATE_INT);
        if ($b === false) return ['success' => false, 'error' => 'Number of branches must be a whole number.'];
        $branches = (int)$b;
    }
    $branches = (int)$branches;
    if ($branches < 1 || $branches > 500) {
        return ['success' => false, 'error' => 'Number of branches must be between 1 and 500.'];
    }
    $cycleKey = strtolower(trim((string)$cycleKey));
    $cycles = $cfg['billingCycles'] ?? [];
    $cycle = null;
    foreach ($cycles as $c) {
        if (($c['key'] ?? '') === $cycleKey) { $cycle = $c; break; }
    }
    if (!$cycle) {
        $def = $cfg['defaultCycle'] ?? 'monthly';
        foreach ($cycles as $c) {
            if (($c['key'] ?? '') === $def) { $cycle = $c; break; }
        }
    }
    if (!$cycle) $cycle = ['key' => 'monthly', 'label' => 'Monthly', 'months' => 1, 'discountPct' => 0, 'price' => null];

    // Resolve the selected plan (server-side catalogue only; client-supplied prices are ignored).
    $base = is_numeric($cfg['baseSubscription'] ?? null) ? round((float)$cfg['baseSubscription'], 2) : null;
    $rate = is_numeric($cfg['branchAddOnRate'] ?? null) ? round((float)$cfg['branchAddOnRate'], 2) : null;
    $included = 1;
    $planId = trim((string)($options['planId'] ?? ''));
    $planName = (string)($cfg['planName'] ?? 'OxyFit Subscription');
    $trialDays = (int)($cfg['trialDays'] ?? 0);
    $plans = is_array($cfg['plans'] ?? null) ? $cfg['plans'] : [];
    $selectedPlan = null;
    if ($planId !== '') {
        foreach ($plans as $pl) {
            if (is_array($pl) && (string)($pl['id'] ?? '') === $planId) { $selectedPlan = $pl; break; }
        }
        if (!$selectedPlan) return ['success' => false, 'error' => 'The selected subscription plan is not available.'];
    } else {
        foreach ($plans as $pl) {
            if (!is_array($pl) || empty($pl['active'])) continue;
            $eff = trim((string)($pl['effectiveFrom'] ?? ''));
            if ($eff !== '' && $eff > $today) continue;
            if (is_numeric($pl['basePrice'] ?? null) && (float)$pl['basePrice'] > 0) { $selectedPlan = $pl; break; }
        }
    }
    if ($selectedPlan) {
        if (empty($selectedPlan['active'])) return ['success' => false, 'error' => 'The selected subscription plan is inactive.'];
        $pEff = trim((string)($selectedPlan['effectiveFrom'] ?? ''));
        if ($pEff !== '' && $pEff > $today) return ['success' => false, 'error' => 'The selected subscription plan is not effective yet.'];
        if (!is_numeric($selectedPlan['basePrice'] ?? null) || (float)$selectedPlan['basePrice'] <= 0) {
            return ['success' => false, 'error' => 'The selected subscription plan is not fully configured.'];
        }
        $base = round((float)$selectedPlan['basePrice'], 2);
        $rate = is_numeric($selectedPlan['additionalBranchPrice'] ?? null) && (float)$selectedPlan['additionalBranchPrice'] > 0
            ? round((float)$selectedPlan['additionalBranchPrice'], 2) : null;
        $included = max(1, (int)($selectedPlan['includedBranches'] ?? 1));
        $planName = (string)($selectedPlan['name'] ?? $planName);
        $trialDays = (int)($selectedPlan['trialDays'] ?? $trialDays);
        $planId = (string)($selectedPlan['id'] ?? 'default');
    }
    if ($base === null || $base <= 0) {
        return ['success' => false, 'error' => 'Pricing has not been configured yet. Please contact us for a quote.'];
    }
    $additional = max(0, $branches - $included);
    if ($additional > 0 && ($rate === null || $rate <= 0)) {
        return ['success' => false, 'error' => 'Additional branch pricing has not been configured yet. Please contact us for a branch quote.'];
    }
    $months = max(1, (int)($cycle['months'] ?? 1));
    $discountPct = max(0, min(90, (float)($cycle['discountPct'] ?? 0)));
    $fixedPrice = isset($cycle['price']) && is_numeric($cycle['price']) && (float)$cycle['price'] > 0 ? round((float)$cycle['price'], 2) : null;

    // Base subscription for the selected billing period. Fixed cycle prices (e.g. ₹5,099 for 3 months)
    // take precedence over percentage arithmetic; otherwise the cycle discount is applied to monthly base.
    $baseListPrice = round($base * $months, 2);
    $baseCharge = $fixedPrice !== null ? $fixedPrice : round($baseListPrice * (1 - ($discountPct / 100)), 2);
    $baseCycleSavings = max(0, round($baseListPrice - $baseCharge, 2));

    // Additional branch charges for the billing period before discounts.
    $branchGross = round($additional * ($rate ?? 0) * $months, 2);
    $branchCycleDiscount = round($branchGross * ($discountPct / 100), 2);
    $branchAfterCycle = max(0, round($branchGross - $branchCycleDiscount, 2));

    // Resolve the applicable multi-branch package (configuration-driven, never frontend-hardcoded).
    $packages = [];
    foreach (($cfg['branchPackages'] ?? []) as $pkg) {
        if (is_array($pkg) && !empty($pkg['active'])) $packages[] = $pkg;
    }
    $packageId = trim((string)($options['packageId'] ?? ($options['package'] ?? '')));
    $selectedPackage = null;
    if ($packageId !== '') {
        foreach ($packages as $pkg) {
            if ((string)($pkg['id'] ?? '') === $packageId) { $selectedPackage = $pkg; break; }
        }
        if (!$selectedPackage) return ['success' => false, 'error' => 'The selected branch package is not available.'];
        $pkgMin = (int)($selectedPackage['minBranches'] ?? 1);
        $pkgMax = (int)($selectedPackage['maxBranches'] ?? 500);
        if ($branches < $pkgMin || $branches > $pkgMax) {
            return ['success' => false, 'error' => sprintf('The selected package %s covers %d–%d branches, but %d branches were entered.', (string)($selectedPackage['label'] ?? $packageId), $pkgMin, $pkgMax, $branches)];
        }
    } else {
        foreach ($packages as $pkg) {
            if ($branches >= (int)($pkg['minBranches'] ?? 1) && $branches <= (int)($pkg['maxBranches'] ?? 500)) { $selectedPackage = $pkg; break; }
        }
    }
    $packageDiscountPct = $selectedPackage ? max(0, min(90, (float)($selectedPackage['discountPct'] ?? 0))) : 0.0;
    $packageDiscountAmount = round($branchAfterCycle * ($packageDiscountPct / 100), 2);
    $branchAfterPackage = max(0, round($branchAfterCycle - $packageDiscountAmount, 2));
    $enterpriseEnquiry = $selectedPackage ? !empty($selectedPackage['enterprise']) : ($branches > 10);

    // Optional priced add-ons selected by id and quantity.
    $addonLines = [];
    $addonTotal = 0.0;
    $requestedAddons = is_array($options['addons'] ?? null) ? $options['addons'] : [];
    $catalog = is_array($cfg['addonCatalog'] ?? null) ? $cfg['addonCatalog'] : [];
    foreach ($requestedAddons as $req) {
        $aid = is_array($req) ? (string)($req['id'] ?? '') : (string)$req;
        $qty = is_array($req) && isset($req['quantity']) ? (int)$req['quantity'] : 1;
        if ($aid === '') continue;
        if ($qty < 1 || $qty > 1000) return ['success' => false, 'error' => 'Add-on quantity must be between 1 and 1,000.'];
        $found = null;
        foreach ($catalog as $ad) {
            if (is_array($ad) && (string)($ad['id'] ?? '') === $aid && !empty($ad['active'])) { $found = $ad; break; }
        }
        if (!$found) return ['success' => false, 'error' => 'One of the selected add-ons is not available.'];
        if (!is_numeric($found['price'] ?? null) || (float)$found['price'] < 0) return ['success' => false, 'error' => 'Add-on pricing is not configured.'];
        $unitPrice = round((float)$found['price'], 2);
        $lineMultiplier = (($found['unit'] ?? 'monthly') === 'cycle') ? 1 : $months;
        $lineTotal = round($unitPrice * $lineMultiplier * $qty, 2);
        $addonTotal = round($addonTotal + $lineTotal, 2);
        $addonLines[] = ['id' => $found['id'], 'label' => (string)$found['label'], 'quantity' => $qty, 'unit' => (string)($found['unit'] ?? 'monthly'), 'unitPrice' => $unitPrice, 'total' => $lineTotal];
        if (count($addonLines) >= 30) break;
    }

    $prePromoSubtotal = max(0, round($baseCharge + $branchAfterPackage + $addonTotal, 2));

    // Optional promotion/discount code (validated against central config).
    $promoCode = strtoupper(trim((string)($options['discountCode'] ?? '')));
    $promoDiscountAmount = 0.0;
    $promoApplied = null;
    if ($promoCode !== '') {
        $promo = null;
        foreach (($cfg['discounts'] ?? []) as $dc) {
            if (is_array($dc) && strtoupper((string)($dc['code'] ?? '')) === $promoCode && !empty($dc['active'])) { $promo = $dc; break; }
        }
        if (!$promo) return ['success' => false, 'error' => 'The discount code is invalid or inactive.'];
        if (!empty($promo['expiresAt']) && (string)$promo['expiresAt'] < $today) return ['success' => false, 'error' => 'The discount code has expired.'];
        if (($promo['type'] ?? 'percent') === 'fixed') $promoDiscountAmount = min($prePromoSubtotal, round((float)$promo['value'], 2));
        else $promoDiscountAmount = round($prePromoSubtotal * ((float)$promo['value'] / 100), 2);
        $promoApplied = ['code' => $promo['code'], 'label' => $promo['label'] ?? $promo['code'], 'type' => $promo['type'] ?? 'percent', 'value' => (float)$promo['value']];
    }
    $cycleDiscountAmount = round($baseCycleSavings + $branchCycleDiscount, 2);
    $discountAmount = round($cycleDiscountAmount + $packageDiscountAmount + $promoDiscountAmount, 2);
    $subtotal = max(0, round($prePromoSubtotal - $promoDiscountAmount, 2));
    $taxRate = (float)($cfg['taxRate'] ?? 0);
    $taxAmount = round($subtotal * ($taxRate / 100), 2);
    $total = round($subtotal + $taxAmount, 2);
    $formula = 'Total = Base for billing period + additional branch charges after cycle/package discounts + optional add-ons − promo code + applicable taxes';
    return [
        'success' => true,
        'quote' => [
            'currency' => $cfg['currency'],
            'currencySymbol' => $cfg['currencySymbol'],
            'branches' => $branches,
            'planId' => $planId !== '' ? $planId : 'default',
            'planName' => $planName,
            'includedBranches' => $included,
            'additionalBranches' => $additional,
            'baseSubscription' => $baseCharge,
            'baseSubscriptionMonthly' => $base,
            'baseListPrice' => $baseListPrice,
            'baseCycleSavings' => $baseCycleSavings,
            'fixedCyclePrice' => $fixedPrice,
            'branchAddOnRate' => $rate ?? 0.0,
            'branchAddOns' => $branchGross,
            'branchCycleDiscountAmount' => $branchCycleDiscount,
            'branchAddOnsAfterCycle' => $branchAfterCycle,
            'packageId' => $selectedPackage['id'] ?? null,
            'packageLabel' => $selectedPackage['label'] ?? null,
            'packageMinBranches' => isset($selectedPackage['minBranches']) ? (int)$selectedPackage['minBranches'] : null,
            'packageMaxBranches' => isset($selectedPackage['maxBranches']) ? (int)$selectedPackage['maxBranches'] : null,
            'packageDiscountPct' => $packageDiscountPct,
            'packageDiscountAmount' => $packageDiscountAmount,
            'packageEnterprise' => $enterpriseEnquiry,
            'enterpriseEnquiry' => $enterpriseEnquiry,
            'addonLines' => $addonLines,
            'addonTotal' => $addonTotal,
            'trialDays' => $trialDays,
            'billingCycle' => $cycle['key'],
            'billingCycleLabel' => $cycle['label'],
            'billingMonths' => $months,
            'discountPct' => $discountPct,
            'cycleDiscountAmount' => $cycleDiscountAmount,
            'discountCode' => $promoApplied,
            'promoDiscountAmount' => $promoDiscountAmount,
            'discountAmount' => $discountAmount,
            'subtotal' => $subtotal,
            'taxRate' => $taxRate,
            'taxLabel' => $cfg['taxLabel'],
            'taxAmount' => $taxAmount,
            'total' => $total,
            'formula' => $formula,
            'calculateAt' => date('c'),
        ],
    ];
}

/**
 * Returns true for ROOT, tenant Administrator and explicitly authorised pricing-manager usernames.
 */
function oxyfitCanManagePlatformPricing(array $user, ?array $cfg = null): bool {
    if (isRootUser($user)) return true;
    // Pricing is one platform-wide record (public site, checkout for every tenant), so only
    // accounts of the platform's own institution may manage it, never a customer tenant's admin.
    if ((string)($user['institutionId'] ?? '') !== 'inst_default') return false;
    $role = normalizeRoleKey($user['role'] ?? '');
    if ($role === 'admin') return true;
    $cfg = $cfg ?? oxyfitGetPricingConfig();
    $username = strtolower(trim((string)($user['username'] ?? '')));
    if ($username === '') return false;
    $managers = array_map(static fn($m) => strtolower(trim((string)$m)), (array)($cfg['pricingManagers'] ?? []));
    return in_array($username, $managers, true);
}

function oxyfitSavePricingConfig(PDO $db, array $cfg, ?array $actor = null) {
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $upsert = static function (string $key, string $value) use ($db, $driver) {
        $sql = $driver === 'mysql'
            ? "REPLACE INTO config (`key`, `value`) VALUES (?, ?)"
            : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
        $db->prepare($sql)->execute([$key, $value]);
    };
    $previous = oxyfitGetPricingConfig($db);
    $history = [];
    try {
        $hStmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'platformPricingHistory' LIMIT 1");
        $hStmt->execute();
        $decodedHistory = json_decode((string)$hStmt->fetchColumn(), true);
        if (is_array($decodedHistory)) $history = $decodedHistory;
    } catch (Throwable $e) {}
    $newVersion = max(1, (int)($previous['version'] ?? 1)) + 1;
    $cfg['version'] = $newVersion;
    $cfg['updatedAt'] = date('c');
    $cfg['updatedBy'] = $actor ? (string)($actor['username'] ?? ($actor['id'] ?? 'root')) : ($cfg['updatedBy'] ?? 'root');
    $entry = [
        'version' => $newVersion,
        'savedAt' => $cfg['updatedAt'],
        'savedBy' => $cfg['updatedBy'],
        'configured' => !empty($cfg['configured']),
        'checkoutEnabled' => !empty($cfg['checkoutEnabled']),
        'active' => !array_key_exists('active', $cfg) || $cfg['active'] !== false,
        'currency' => $cfg['currency'] ?? 'INR',
        'planCount' => count($cfg['plans'] ?? []),
        'summary' => sprintf('v%d saved: %d plan(s), tax %s%%, checkout %s', $newVersion, count($cfg['plans'] ?? []), (string)($cfg['taxRate'] ?? 0), !empty($cfg['checkoutEnabled']) ? 'enabled' : 'disabled'),
        'config' => $cfg,
    ];
    array_unshift($history, $entry);
    if (count($history) > 50) $history = array_slice($history, 0, 50);
    $json = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $upsert('platformPricingConfig', $json);
    $upsert('platformPricingHistory', json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $cfg;
}

function oxyfitGetPricingHistory(?PDO $db = null): array {
    $db = $db ?: (function_exists('getDB') ? getDB() : null);
    if (!$db) return [];
    try {
        $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'platformPricingHistory' LIMIT 1");
        $stmt->execute();
        $decoded = json_decode((string)$stmt->fetchColumn(), true);
        return is_array($decoded) ? $decoded : [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Resolve a member portal account's linked student record (same strict explicit link used by payments).
 */
function oxyfitResolveLinkedStudent(PDO $db, array $user) {
    $instId = (string)($user['institutionId'] ?? 'inst_default');
    $linked = trim((string)($user['linkedStudentId'] ?? ''));
    if ($linked === '') return null;
    $stmt = $db->prepare("SELECT * FROM students WHERE (studentId = ? OR id = ?) AND institutionId = ? LIMIT 1");
    $stmt->execute([$linked, $linked, $instId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
