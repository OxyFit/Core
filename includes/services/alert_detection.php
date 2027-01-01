<?php
/**
 * Core automatic incident detection. This file has no load-time dependencies so it can be installed
 * before configuration or the database are available; signals fall back to a spool file when the
 * database cannot be reached and are imported by the scheduled alert runner.
 */

const OXYFIT_ALERT_SPOOL_MAX_BYTES = 2097152;

function oxyfitAlertSpoolPath(): string {
    $dir = trim((string)(getenv('OXYFIT_ALERT_SPOOL_DIR') ?: ''));
    return ($dir !== '' ? rtrim($dir, '/') : dirname(__DIR__, 2) . '/backups/alerts') . '/spool.jsonl';
}

function oxyfitAlertSpoolWrite(array $event): bool {
    $path = oxyfitAlertSpoolPath();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    if (is_file($path) && filesize($path) > OXYFIT_ALERT_SPOOL_MAX_BYTES) return false;
    $event['spooledAt'] = gmdate('c');
    $line = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line === false) return false;
    return @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
}

function oxyfitAlertImportSpool(PDO $db): int {
    $path = oxyfitAlertSpoolPath();
    if (!is_file($path) || filesize($path) === 0) return 0;
    $fh = @fopen($path, 'c+');
    if (!$fh) return 0;
    $n = 0;
    try {
        if (!flock($fh, LOCK_EX)) return 0;
        $events = [];
        while (($line = fgets($fh)) !== false) {
            $e = json_decode(trim($line), true);
            if (is_array($e)) $events[] = $e;
        }
        ftruncate($fh, 0);
        fflush($fh);
        flock($fh, LOCK_UN);
        foreach (array_slice($events, 0, 1000) as $e) {
            unset($e['spooledAt']);
            if (oxyfitAlertRecord($db, $e)) $n++;
        }
    } finally {
        fclose($fh);
    }
    return $n;
}

/** Record a signal: to the database when available, otherwise to the spool. Never throws. */
function oxyfitAlertSignal(array $event): void {
    static $depth = 0;
    if ($depth > 0) return;
    $depth++;
    try {
        $db = null;
        if (function_exists('getDB') && (!function_exists('getDbLastError') || getDbLastError() === null)) {
            $db = getDB();
        }
        if ($db instanceof PDO) {
            require_once __DIR__ . '/alerting.php';
            if (oxyfitAlertRecord($db, $event) !== null) return;
        }
        oxyfitAlertSpoolWrite($event);
    } catch (Throwable $e) {
        oxyfitAlertSpoolWrite($event);
    } finally {
        $depth--;
    }
}

function oxyfitAlertNormaliseRoute(string $path): string {
    $path = parse_url($path, PHP_URL_PATH) ?: '/';
    $segments = array_map(static function ($s) {
        if ($s === '') return $s;
        if (preg_match('/^\d+$/', $s) || preg_match('/^[a-z]{2,8}_[A-Za-z0-9]{6,}$/', $s) || preg_match('/^[0-9a-f-]{16,}$/i', $s) || strlen($s) > 40) return ':id';
        return $s;
    }, explode('/', $path));
    return substr(implode('/', $segments), 0, 160);
}

/** Classify a throwable into an alert event. */
function oxyfitAlertEventFromThrowable(Throwable $e, string $route): array {
    $msg = $e->getMessage();
    $where = basename($e->getFile()) . ':' . $e->getLine();
    $base = ['product' => 'core', 'module' => 'api', 'component' => $route, 'detectionSource' => 'core.exception', 'errorRef' => get_class($e) . '@' . $where];
    if ($e instanceof PDOException) {
        $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int)($e->errorInfo[1] ?? 0);
        $base['category'] = 'database';
        $base['module'] = 'database';
        if ($sqlState === '40001' || $driverCode === 1213 || stripos($msg, 'deadlock') !== false) {
            return $base + ['severity' => 'medium', 'rule' => 'db.deadlock', 'title' => 'Database deadlock detected', 'fingerprintKey' => 'db.deadlock:' . $route, 'description' => 'A transaction was rolled back because of a deadlock on ' . $route . '.'];
        }
        if ($driverCode === 1205 || stripos($msg, 'lock wait timeout') !== false || stripos($msg, 'database is locked') !== false) {
            return $base + ['severity' => 'medium', 'rule' => 'db.deadlock', 'title' => 'Database lock wait timeout', 'fingerprintKey' => 'db.lockwait:' . $route];
        }
        if (in_array($driverCode, [2002, 2003, 2006, 2013], true) || preg_match('/gone away|connection refused|lost connection|server has gone/i', $msg)) {
            return $base + ['severity' => 'critical', 'title' => 'Database unavailable', 'component' => 'database', 'fingerprintKey' => 'db.unavailable', 'description' => 'The database connection failed or was lost.'];
        }
        if ($driverCode === 1045 || stripos($msg, 'access denied') !== false) {
            return $base + ['severity' => 'critical', 'title' => 'Database authentication failed', 'component' => 'database', 'fingerprintKey' => 'db.auth'];
        }
        if ($driverCode === 1114 || preg_match('/disk full|no space left|database or disk is full/i', $msg)) {
            return $base + ['severity' => 'critical', 'title' => 'Database storage exhausted', 'component' => 'database', 'fingerprintKey' => 'db.storage'];
        }
        if (in_array($sqlState, ['42S02', '42S22'], true) || preg_match('/no such (table|column)|unknown column|doesn\'t exist/i', $msg)) {
            return $base + ['severity' => 'high', 'title' => 'Database schema mismatch', 'fingerprintKey' => 'db.schema:' . $route, 'description' => 'A query referenced a missing table or column (migration may be incomplete).'];
        }
        return $base + ['severity' => 'high', 'title' => 'Database query failure on ' . $route, 'fingerprintKey' => 'db.query:' . $where];
    }
    return $base + ['category' => 'application', 'severity' => 'high', 'title' => 'Unhandled ' . get_class($e) . ' on ' . $route, 'fingerprintKey' => 'exception:' . get_class($e) . ':' . $where,
        'description' => 'An unhandled exception was raised while serving ' . $route . '. Message: ' . substr($msg, 0, 400)];
}

/** Called from the API router's global catch. */
function oxyfitAlertCaptureException(Throwable $e, string $path): void {
    $GLOBALS['OXYFIT_ALERT_CAPTURED'] = true;
    oxyfitAlertSignal(oxyfitAlertEventFromThrowable($e, oxyfitAlertNormaliseRoute($path)));
}

/** Install shutdown detection for fatal errors and 5xx responses on the current request. */
function oxyfitAlertInstallCoreHandlers(string $path): void {
    if (!empty($GLOBALS['OXYFIT_ALERT_HANDLERS'])) return;
    $GLOBALS['OXYFIT_ALERT_HANDLERS'] = true;
    $route = oxyfitAlertNormaliseRoute($path);
    register_shutdown_function(static function () use ($route) {
        if (!empty($GLOBALS['OXYFIT_ALERT_CAPTURED'])) return;
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            oxyfitAlertSignal(['product' => 'core', 'category' => 'application', 'module' => 'php', 'component' => $route, 'severity' => 'critical',
                'title' => 'Fatal PHP error on ' . $route, 'detectionSource' => 'core.fatal', 'errorRef' => basename((string)$err['file']) . ':' . $err['line'],
                'fingerprintKey' => 'fatal:' . basename((string)$err['file']) . ':' . $err['line'], 'description' => substr((string)$err['message'], 0, 500)]);
            return;
        }
        $code = (int)http_response_code();
        if ($code < 500 || !empty($GLOBALS['OXYFIT_ALERT_EXPECTED_5XX'])) return;
        if (function_exists('getDbLastError') && getDbLastError() !== null) {
            oxyfitAlertSignal(['product' => 'core', 'category' => 'database', 'module' => 'database', 'component' => 'database', 'severity' => 'critical',
                'title' => 'Database unavailable', 'detectionSource' => 'core.http', 'fingerprintKey' => 'db.unavailable', 'description' => 'Requests are failing because the database connection could not be opened.']);
            return;
        }
        oxyfitAlertSignal(['product' => 'core', 'category' => 'application', 'module' => 'http', 'component' => $route, 'severity' => 'medium', 'rule' => 'http.5xx',
            'title' => "HTTP {$code} responses on {$route}", 'detectionSource' => 'core.http', 'fingerprintKey' => "http{$code}:{$route}"]);
    });
}

/** Map security-relevant audit events to alert signals (called from logAudit). */
function oxyfitAlertAuditSignal(string $module, string $action, string $actor, string $institutionId, string $ip, array $details): void {
    static $map = [
        'login_failed' => ['auth.failed_login', 'Repeated failed sign-ins from one address', 'ip'],
        'mfa_failed' => ['auth.failed_login', 'Repeated failed MFA verifications', 'ip'],
        'permission_denied' => ['auth.permission_denied', 'Repeated permission denials for one account', 'actor'],
        'root_access_denied' => ['auth.root_denied', 'ROOT-only area accessed by a non-ROOT account', 'actor'],
        'password_reset_requested' => ['auth.reset_abuse', 'Unusual volume of password reset requests', 'ip'],
        'cross_tenant_denied' => ['security.cross_tenant', 'Cross-tenant access attempts blocked', 'ip'],
    ];
    if ($module === 'alerts') return;
    if (isset($map[$action])) {
        [$rule, $title, $by] = $map[$action];
        $key = $by === 'ip' ? 'ip:' . $ip : 'actor:' . strtolower($actor);
        oxyfitAlertSignal(['product' => 'core', 'category' => 'security', 'module' => 'auth', 'component' => $action, 'rule' => $rule,
            'title' => $title, 'detectionSource' => 'core.audit', 'fingerprintKey' => $rule . ':' . $key, 'institutionId' => $institutionId,
            'description' => 'Source address ' . ($ip !== '' ? $ip : 'unknown') . '; account ' . ($actor !== '' ? $actor : 'unknown') . '.']);
        return;
    }
    if (in_array($module, ['security', 'rbac', 'roles', 'oidc', 'sso', 'payments', 'gateway'], true) && preg_match('/(update|change|delete|disable|rotate|grant|revoke)/i', $action)) {
        try {
            if (function_exists('getDB') && ($db = getDB())) {
                require_once __DIR__ . '/alerting.php';
                oxyfitAlertEvent($db, null, 'security_config_change', "Security-sensitive change {$module}/{$action} by {$actor}",
                    ['product' => 'core', 'environment' => oxyfitAlertCurrentEnvironment(), 'severity' => 'info', 'institutionId' => $institutionId]);
            }
        } catch (Throwable $e) {}
    }
}

/** Background job permanently failed (called from the job queue). */
function oxyfitAlertJobFailed(string $jobType, string $error): void {
    oxyfitAlertSignal(['product' => 'core', 'category' => 'module', 'module' => 'jobs', 'component' => 'job:' . substr($jobType, 0, 60), 'rule' => 'jobs.failed',
        'title' => "Background job '{$jobType}' failed permanently", 'detectionSource' => 'core.jobs', 'fingerprintKey' => 'job:' . $jobType, 'description' => substr($error, 0, 400)]);
}

function oxyfitAlertPaymentSignal(string $provider, string $kind, string $detail = ''): void {
    $webhook = str_starts_with($kind, 'webhook');
    oxyfitAlertSignal(['product' => 'core', 'category' => 'integration', 'module' => 'payments', 'component' => $webhook ? 'webhook' : 'gateway',
        'rule' => $kind === 'webhook_signature' ? 'payments.webhook_signature' : null, 'severity' => $kind === 'webhook_signature' ? 'medium' : 'high',
        'title' => match ($kind) { 'webhook_signature' => "Repeated invalid {$provider} webhook signatures", 'webhook_processing' => "{$provider} webhook could not be recorded", default => "{$provider} gateway call failed" },
        'detectionSource' => 'core.payments', 'fingerprintKey' => "payments:{$provider}:{$kind}", 'description' => substr($detail, 0, 300)]);
}
