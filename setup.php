<?php
// OxyFit - First-Run Setup, Safe Existing-Database Repair & Installed Ecosystem Console

error_reporting(E_ALL);
ini_set('display_errors', '0');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$lockFile = __DIR__ . '/config/installed.lock';
$configFile = __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/deployment.php';

function setupDetectionState(?PDO $pdo = null, array $extra = []): array {
    $opts = ['root' => __DIR__];
    if ($pdo instanceof PDO) $opts['pdo'] = $pdo;
    $opts = array_merge($opts, $extra);
    $state = oxyfitDeploymentDetectState($opts);
    $state['message'] = oxyfitDeploymentStripPaths((string)($state['message'] ?? ''), $opts);
    return $state;
}

function setupScenarioForState(array $state, int $existingTables): array {
    $key = (string)($state['state'] ?? 'not_installed');
    if ($key === 'not_installed' && $existingTables === 0) {
        return ['code' => 'A', 'label' => 'Fresh installation', 'detail' => 'No existing database content or installation files were detected.'];
    }
    if (in_array($key, ['existing_installation', 'upgrade_completed'], true)) {
        return ['code' => 'B', 'label' => 'Existing installation', 'detail' => 'An installed OxyFit database and installation files were detected. Existing data will be preserved.'];
    }
    if (in_array($key, ['upgrade_available', 'upgrade_failed'], true)) {
        return ['code' => 'C', 'label' => 'Existing database with pending migrations', 'detail' => 'An existing installation needs pending migrations applied through the verified deployment flow.'];
    }
    if (in_array($key, ['ambiguous', 'installation_incomplete', 'recovery_required', 'upgrade_in_progress'], true)) {
        return ['code' => 'REVIEW', 'label' => 'Administrator review required', 'detail' => (string)($state['message'] ?? 'Installation state requires administrator review.')];
    }
    return ['code' => 'REVIEW', 'label' => 'Installation state requires review', 'detail' => (string)($state['message'] ?? '')];
}

function setupPublicState(array $state, int $existingTables = 0): array {
    $scenario = setupScenarioForState($state, $existingTables);
    $checks = [];
    $pathOpts = ['root' => __DIR__];
    foreach ((array)($state['checks'] ?? []) as $c) {
        $checks[] = [
            'id' => (string)($c['id'] ?? ''),
            'label' => oxyfitDeploymentStripPaths((string)($c['label'] ?? ''), $pathOpts),
            'ok' => !empty($c['ok']),
            'detail' => oxyfitDeploymentStripPaths((string)($c['detail'] ?? ''), $pathOpts),
        ];
    }
    $pending = [];
    foreach ((array)($state['pendingMigrations'] ?? []) as $m) {
        $pending[] = [
            'id' => (string)($m['id'] ?? ''),
            'description' => (string)($m['description'] ?? ''),
            'status' => (string)($m['status'] ?? ''),
            'blocking' => !empty($m['blocking']),
            'reason' => oxyfitDeploymentStripPaths((string)($m['reason'] ?? ''), $pathOpts),
        ];
    }
    return [
        'state' => (string)($state['state'] ?? 'not_installed'),
        'label' => (string)($state['label'] ?? ''),
        'message' => (string)($state['message'] ?? ''),
        'scenario' => $scenario,
        'requiresAdminReview' => !empty($state['requiresAdminReview']),
        'safeToUpgrade' => !empty($state['safeToUpgrade']),
        'safeToInstallFresh' => !empty($state['safeToInstallFresh']),
        'checks' => $checks,
        'pendingMigrations' => $pending,
        'versions' => [
            'appVersion' => (string)($state['versions']['appVersion'] ?? ''),
            'recordedAppVersion' => (string)($state['versions']['recordedAppVersion'] ?? ''),
            'schemaVersion' => (string)($state['versions']['schemaVersion'] ?? ''),
        ],
    ];
}

function buildSetupRequirements() {
    $uploadsDir = __DIR__ . '/uploads';
    $backupsDir = __DIR__ . '/backups';
    $configDir = __DIR__ . '/config';

    return [
        'php_version' => [
            'name' => 'PHP Runtime (7.4 or higher)',
            'pass' => version_compare(PHP_VERSION, '7.4.0', '>='),
            'current' => 'PHP ' . PHP_VERSION,
            'kind' => 'ext'
        ],
        'pdo_driver' => [
            'name' => 'PDO Database Driver (MySQL / SQLite)',
            'pass' => extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite'),
            'current' => trim((extension_loaded('pdo_mysql') ? 'MySQL ' : '') . (extension_loaded('pdo_sqlite') ? 'SQLite' : '')) ?: 'Missing',
            'kind' => 'ext'
        ],
        'json_ext' => [
            'name' => 'JSON Extension',
            'pass' => extension_loaded('json'),
            'current' => extension_loaded('json') ? 'Enabled' : 'Missing',
            'kind' => 'ext'
        ],
        'mbstring' => [
            'name' => 'Mbstring Extension',
            'pass' => extension_loaded('mbstring'),
            'current' => extension_loaded('mbstring') ? 'Enabled' : 'Missing',
            'kind' => 'ext'
        ],
        'openssl' => [
            'name' => 'OpenSSL Extension',
            'pass' => extension_loaded('openssl'),
            'current' => extension_loaded('openssl') ? 'Enabled' : 'Missing',
            'kind' => 'ext'
        ],
        'curl' => [
            'name' => 'cURL Extension (OIDC / payment gateways)',
            'pass' => extension_loaded('curl'),
            'current' => extension_loaded('curl') ? 'Enabled' : 'Missing',
            'kind' => 'ext'
        ],
        'root_writable' => [
            'name' => 'Application Directory Writable',
            'pass' => is_writable(__DIR__),
            'current' => is_writable(__DIR__) ? 'Writable' : 'Not Writable (chmod 755)',
            'kind' => 'perm'
        ],
        'config_writable' => [
            'name' => 'Config Directory (/config) Writable',
            'pass' => is_dir($configDir) ? is_writable($configDir) : is_writable(__DIR__),
            'current' => (is_dir($configDir) ? (is_writable($configDir) ? 'Writable' : 'Not Writable') : 'Will Auto-Create'),
            'kind' => 'perm'
        ],
        'uploads_writable' => [
            'name' => 'Uploads Directory (/uploads) Writable',
            'pass' => is_dir($uploadsDir) ? is_writable($uploadsDir) : is_writable(__DIR__),
            'current' => is_dir($uploadsDir) ? (is_writable($uploadsDir) ? 'Writable' : 'Not Writable') : (is_writable(__DIR__) ? 'Ready to Create' : 'Not Writable'),
            'kind' => 'perm'
        ],
        'backups_writable' => [
            'name' => 'Backups Directory (/backups) Writable',
            'pass' => is_dir($backupsDir) ? is_writable($backupsDir) : is_writable(__DIR__),
            'current' => is_dir($backupsDir) ? (is_writable($backupsDir) ? 'Writable' : 'Not Writable') : (is_writable(__DIR__) ? 'Ready to Create' : 'Not Writable'),
            'kind' => 'perm'
        ]
    ];
}

// Privileged setup actions (fix_perms, test_db, forced re-install) require an
// authenticated platform administrator / SUPER_ADMIN session against the installed database.
// Fresh installations (no DB yet) are exempt so the wizard keeps working.
function setup_is_installed() {
    $lockFile = __DIR__ . '/config/installed.lock';
    $configFile = __DIR__ . '/config/database.php';
    return file_exists($lockFile) && file_exists($configFile) && filesize($configFile) > 50;
}

function setup_root_session_user() {
    static $resolved = false;
    static $cached = null;
    if ($resolved) return $cached;
    $resolved = true;
    $cfgFile = __DIR__ . '/config/database.php';
    $db = null;
    if (is_readable($cfgFile)) {
        try {
            require_once __DIR__ . '/includes/db.php';
            $db = getDB(true);
        } catch (Throwable $e) {
            $db = null;
        }
    }
    if (!$db instanceof PDO) return null;
    try {
        $token = '';
        $auth = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if (stripos($auth, 'Bearer ') === 0) $token = substr($auth, 7);
        if ($token === '') $token = (string)($_COOKIE['oxyfit_session'] ?? '');
        if ($token === '') $token = (string)($_SESSION['token'] ?? '');
        if ($token === '' || !preg_match('/^[a-f0-9]{48}$/i', $token)) return null;
        $st = $db->prepare("SELECT s.expiresAt, s.userJson FROM sessions s WHERE s.token = ? AND s.expiresAt > ? LIMIT 1");
        $st->execute(['sha256:' . hash('sha256', $token), date('c')]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $u = json_decode((string)$row['userJson'], true);
        if (!is_array($u)) return null;
        $roleRaw = strtolower(trim((string)($u['role'] ?? ($u['user']['role'] ?? ''))));
        if (function_exists('normalizeRoleKey')) {
            $isRoot = normalizeRoleKey($roleRaw) === 'root';
        } else {
            $isRoot = in_array($roleRaw, ['root', 'super_admin', 'root_user', 'platform_admin'], true);
        }
        if (!$isRoot) return null;
        $cached = [
            'id' => (string)($u['id'] ?? ''),
            'username' => (string)($u['username'] ?? 'root'),
            'name' => (string)($u['name'] ?? 'Platform administrator'),
            'email' => (string)($u['email'] ?? ''),
            'role' => 'root',
            'rawRole' => $roleRaw,
        ];
        return $cached;
    } catch (Throwable $e) {
        return null;
    }
}

function setup_is_root_session_installed() {
    return setup_root_session_user() !== null;
}

function setup_deny_html_page(string $message, int $code = 403): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>Administrator Access Required • OxyFit</title><style>'
        . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#F8FAFC;color:#0F172B;font-family:"Plus Jakarta Sans",system-ui,-apple-system,sans-serif;padding:24px}'
        . '.card{max-width:520px;width:100%;background:#fff;border:1px solid #E2E8F0;border-radius:10px;padding:28px;box-shadow:0 10px 30px rgba(15,23,43,.08)}'
        . '.badge{display:inline-flex;align-items:center;gap:8px;font-size:11px;font-weight:700;color:#DA092D;background:#FEF2F2;border:1px solid #FECACA;border-radius:10px;padding:4px 10px}'
        . 'h1{font-size:20px;margin:14px 0 8px}p{font-size:13px;line-height:1.6;color:#475569}a{display:inline-block;margin-top:16px;background:#DA092D;color:#fff;text-decoration:none;font-size:12px;font-weight:700;border-radius:10px;padding:10px 16px}'
        . '</style></head><body><main class="card" role="main"><span class="badge">Administrator access required</span>'
        . '<h1>Installed setup is protected</h1><p>' . $safe . '</p>'
        . '<p>Sign in to the portal with a platform administrator account, then reopen the setup console from the installed application.</p>'
        . '<a href="./">Go to sign in</a></main></body></html>';
    exit;
}

function setup_require_root_or_deny(bool $htmlDeny = false) {
    // Fresh installs are allowed through so the wizard works on first run.
    if (!setup_is_installed()) return null;
    $user = setup_root_session_user();
    if ($user) return $user;
    if ($htmlDeny) {
        setup_deny_html_page('This action requires an active platform administrator session in the portal. Sign in as an administrator and retry from the installed application.');
    }
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'This action requires an active platform administrator session in the portal. Sign in as an administrator and retry from the installed application.'
    ]);
    exit;
}

/** Exclusive, non-blocking lock so concurrent or repeated submissions cannot install twice. */
function setup_acquire_install_lock() {
    $path = rtrim(sys_get_temp_dir(), '/\\') . '/oxyfit_setup_' . hash('sha256', __DIR__) . '.lock';
    $fh = @fopen($path, 'c');
    if (!$fh) return true;
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return false; }
    $GLOBALS['__oxyfit_setup_lock_handle'] = $fh;
    return $fh;
}

/** Post-install verification derived from the installed state (never assumed). */
function setup_build_verification(PDO $pdo, array $postAudit, array $migrations, array $credChecks, string $orgName, string $timezone, string $siteBase, string $configFile, string $lockFile): array {
    $cfg = function (string $key) use ($pdo): string {
        try {
            $st = $pdo->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
            $st->execute([$key]);
            return trim((string)$st->fetchColumn());
        } catch (Throwable $e) { return ''; }
    };
    $missingT = count((array)($postAudit['missingTables'] ?? []));
    $missingC = count((array)($postAudit['missingColumns'] ?? []));
    $installedVer = $cfg('app_version_installed');
    $inst = [];
    try {
        $inst = $pdo->query("SELECT name, timezone FROM institutions WHERE id = 'inst_default' LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}
    $accountsOk = !empty($credChecks) && count(array_filter($credChecks, fn($c) => !empty($c['found']) && !empty($c['passwordMatches']) && !empty($c['active']))) === count($credChecks);
    return [
        ['label' => 'Database schema', 'ok' => $missingT === 0 && $missingC === 0, 'detail' => (int)($postAudit['existingCount'] ?? 0) . " tables present; {$missingT} missing tables, {$missingC} missing columns"],
        ['label' => 'Migration registry', 'ok' => !empty($migrations['success']), 'detail' => 'Schema ' . ((string)($migrations['schemaVersionAfter'] ?? '') ?: 'not recorded')],
        ['label' => 'Installed version recorded', 'ok' => $installedVer !== '' && $installedVer === trim((string)@file_get_contents(__DIR__ . '/version.txt')), 'detail' => $installedVer !== '' ? 'v' . $installedVer : 'not recorded'],
        ['label' => 'Built-in accounts', 'ok' => $accountsOk, 'detail' => $accountsOk ? 'root and admin exist, are active and accept their passwords' : 'account verification failed'],
        ['label' => 'Organization', 'ok' => ($inst['name'] ?? '') === $orgName, 'detail' => ($inst['name'] ?? '?') . ' · ' . (($inst['timezone'] ?? '') ?: ($timezone ?: 'default timezone'))],
        ['label' => 'Application URL', 'ok' => $cfg('appBaseUrl') === rtrim($siteBase, '/'), 'detail' => $siteBase],
        ['label' => 'Configuration file', 'ok' => is_file($configFile), 'detail' => 'config/database.php'],
        ['label' => 'Setup closed', 'ok' => is_file($lockFile) && setup_is_installed(), 'detail' => 'installation lock written; this page now redirects to sign-in'],
    ];
}

function setup_action_json(array $payload, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function setup_audit_safe(string $action, string $summary, array $details = [], $actor = null): void {
    try {
        if (!function_exists('logAudit')) require_once __DIR__ . '/includes/functions.php';
        if (function_exists('logAudit')) {
            logAudit('deployment', $action, 'deployment', (string)($details['runId'] ?? 'setup'), $summary, $details, is_array($actor) ? $actor : null);
        }
    } catch (Throwable $e) {
        // Audit failures must not break setup safeguards.
    }
}

function setup_require_stepup_for_action($actor, string $actionLabel): array {
    require_once __DIR__ . '/includes/security_policy.php';
    if (oxyfitRootStepUpValid()) return ['ok' => true, 'verified' => false];
    $clientIp = function_exists('getClientIp') ? (string)getClientIp() : 'cli';
    $rateKey = 'setup_stepup_' . (string)($actor['id'] ?? $actor['username'] ?? 'admin') . '_' . $clientIp;
    if (function_exists('checkRateLimit') && !checkRateLimit($rateKey, 6, 300)) {
        return ['ok' => false, 'error' => 'Too many step-up authentication attempts. Wait a few minutes and try again.', 'code' => 429];
    }
    $pass = (string)($_POST['confirm_password'] ?? ($_POST['confirmPassword'] ?? ''));
    if ($pass === '') {
        return ['ok' => false, 'error' => 'Additional authentication required. Re-enter your administrator password to continue with ' . $actionLabel . '.', 'code' => 403, 'stepUpRequired' => true];
    }
    try {
        $db = getDB(true);
        if (!$db instanceof PDO) {
            return ['ok' => false, 'error' => 'Database connection is unavailable for step-up verification.', 'code' => 503];
        }
        $stmt = $db->prepare("SELECT id, username, role, password FROM users WHERE id = ? OR LOWER(username) = ? LIMIT 1");
        $stmt->execute([(string)($actor['id'] ?? ''), strtolower((string)($actor['username'] ?? 'root'))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !oxyfitVerifyStoredPassword($pass, (string)$row['password'])) {
            setup_audit_safe('stepup_failed', 'Administrator step-up password verification failed during setup console action.', ['action' => $actionLabel], $actor);
            return ['ok' => false, 'error' => 'Invalid administrator password. Sensitive action aborted.', 'code' => 403];
        }
        oxyfitMarkRootStepUp();
        setup_audit_safe('stepup_ok', 'Administrator step-up authentication succeeded during setup console action.', ['action' => $actionLabel], $actor);
        return ['ok' => true, 'verified' => true];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Step-up verification could not be completed.', 'code' => 500];
    }
}

function setup_clean_ecosystem_value($value, int $depth = 0) {
    if ($depth > 8) return '[truncated]';
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            if (in_array((string)$k, ['root', 'storageRoot', 'pdo', 'stageDir', 'zipPath', '_dir', 'prevRootEnv', 'prevAdminEnv'], true)) continue;
            $out[$k] = setup_clean_ecosystem_value($v, $depth + 1);
        }
        return $out;
    }
    if (is_string($value)) {
        $opts = ['root' => __DIR__];
        return oxyfitDeploymentStripPaths(oxyfitDeploymentSanitizeData($value), $opts);
    }
    return $value;
}

// Resolve a user-supplied SQLite path to a file directly inside the app root.
// Returns null for traversal/arbitrary paths so the installer can never open or
// create a database outside the application directory.
function setup_resolve_sqlite_path($input) {
    $raw = trim((string)$input);
    if ($raw === '') {
        return __DIR__ . '/oxyfit_manager.sqlite';
    }
    if (strpos($raw, "\0") !== false) {
        return null;
    }
    $isAbsolute = (strpos($raw, '/') === 0) || (bool)preg_match('/^[A-Za-z]:[\\\\\/]/', $raw);
    $candidate = $isAbsolute ? $raw : (__DIR__ . '/' . $raw);
    $appRoot = realpath(__DIR__);
    $realDir = realpath(dirname($candidate));
    if ($appRoot === false || $realDir === false || $realDir !== $appRoot) {
        return null;
    }
    $base = basename($candidate);
    if ($base === '' || $base === '.' || $base === '..' || !preg_match('/^[A-Za-z0-9._-]+\.sqlite$/i', $base)) {
        return null;
    }
    return $appRoot . DIRECTORY_SEPARATOR . $base;
}

// Verify an existing administrator/ROOT account against a legacy or current schema.
// Uses SELECT * so legacy tables missing newer columns still verify safely.
function setup_verify_existing_admin(PDO $pdo, string $username, string $password): array {
    $username = strtolower(trim($username));
    if ($username === '' || $password === '') {
        return ['ok' => false, 'error' => 'Enter the username and password of an existing OxyFit administrator or ROOT account to verify ownership of this database.'];
    }
    try {
        $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $usersTable = $driver === 'sqlite'
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()
            : $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
        if (!$usersTable) {
            return ['ok' => false, 'error' => 'The selected database does not contain an OxyFit users table.'];
        }
        $uSt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = ? LIMIT 1");
        $uSt->execute([$username]);
        $account = $uSt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Administrator credentials could not be checked on this database schema.'];
    }
    if (!is_array($account)) {
        return ['ok' => false, 'error' => 'Administrator credentials could not be verified for an active root/admin account. No changes were made.'];
    }
    $roleRaw = strtolower(trim((string)($account['role'] ?? '')));
    $normalizedRole = function_exists('normalizeRoleKey') ? normalizeRoleKey($roleRaw) : $roleRaw;
    $isAdminRole = in_array($roleRaw, ['root', 'super_admin', 'admin', 'tenant_admin', 'root_user', 'platform_admin'], true)
        || in_array($normalizedRole, ['root', 'admin'], true)
        || in_array($username, ['root', 'admin'], true);
    $statusOk = in_array(strtolower((string)($account['status'] ?? 'active')), ['active', ''], true)
        && !in_array(strtolower((string)($account['approvalStatus'] ?? 'approved')), ['pending', 'rejected', 'suspended', 'disabled'], true);
    $passOk = false;
    if ($isAdminRole && $statusOk) {
        try {
            $passOk = function_exists('oxyfitVerifyStoredPassword')
                ? oxyfitVerifyStoredPassword($password, (string)($account['password'] ?? ''))
                : password_verify($password, (string)($account['password'] ?? ''));
        } catch (Throwable $e) {
            $passOk = false;
        }
    }
    if (!$isAdminRole || !$statusOk || !$passOk) {
        return ['ok' => false, 'error' => 'Administrator credentials could not be verified for an active root/admin account. No changes were made.'];
    }
    return ['ok' => true, 'account' => $account, 'role' => $roleRaw];
}

// Non-destructive safe repair of an existing OxyFit database:
// 1. Creates and verifies a protected pre-repair backup.
// 2. Applies versioned non-destructive migrations and idempotent schema gap sync
//    (adds missing tables/columns/indexes, fixes missing schema).
// 3. Never drops or resets tables, records, protected config or uploads.
function setup_safe_repair_database(PDO $pdo, array $actor, string $runId): array {
    $driver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    $beforeSchema = oxyfitDeploymentSchemaSummary($pdo);
    if ((int)($beforeSchema['tableCount'] ?? 0) <= 0 || empty($beforeSchema['hasAppTables'])) {
        return ['ok' => false, 'error' => 'No existing OxyFit application database was detected to repair.'];
    }
    $beforeTables = oxyfitDeploymentListTableNames($pdo, $driver);
    $beforeCols = oxyfitDeploymentColumnMap($pdo, $driver, $beforeTables);
    $actorUsername = (string)($actor['username'] ?? 'root');
    $backup = oxyfitDeploymentBackupCreate([
        'root' => __DIR__,
        'pdo' => $pdo,
        'backupType' => 'pre_repair',
        'runId' => $runId,
        'actorUsername' => $actorUsername,
    ]);
    if (empty($backup['ok'])) {
        return ['ok' => false, 'error' => 'Pre-repair safety backup failed: ' . (string)($backup['error'] ?? 'unknown error') . ' No database changes were made.'];
    }
    $backupId = (string)($backup['backupId'] ?? '');
    $verify = oxyfitDeploymentVerifyBackup($backupId, ['root' => __DIR__]);
    if (empty($verify['ok'])) {
        return ['ok' => false, 'backupId' => $backupId, 'error' => 'Pre-repair safety backup failed verification: ' . implode(' ', array_slice((array)($verify['errors'] ?? []), 0, 3)) . ' No database changes were made.'];
    }
    try {
        $catalog = oxyfitDeploymentMigrationCatalog(__DIR__);
        $migrations = oxyfitDeploymentRunMigrations($pdo, $catalog, [
            'actor' => $actorUsername,
            'runId' => $runId,
            'autoBootstrapRegistry' => true,
        ]);
        if (empty($migrations['success'])) {
            return [
                'ok' => false,
                'backupId' => $backupId,
                'error' => 'Database migrations failed during safe repair: ' . (string)($migrations['error'] ?? 'unknown error'),
                'migrations' => $migrations,
            ];
        }
        require_once __DIR__ . '/includes/migrations.php';
        runDatabaseMigrations($pdo);
        $afterTables = oxyfitDeploymentListTableNames($pdo, $driver);
        $afterCols = oxyfitDeploymentColumnMap($pdo, $driver, $afterTables);
        $diff = oxyfitDeploymentSchemaDiff($beforeCols, $afterCols);
        $postSchema = oxyfitDeploymentSchemaSummary($pdo);
        $postAudit = inspectSchemaAgainstCodebase($pdo);
        if (!empty($diff['removedTables']) || !empty($postSchema['missingTables']) || !empty($postSchema['missingColumns'])) {
            $parts = [];
            if (!empty($diff['removedTables'])) $parts[] = 'unexpected removed table(s): ' . implode(', ', array_slice($diff['removedTables'], 0, 8));
            if (!empty($postSchema['missingTables'])) $parts[] = count($postSchema['missingTables']) . ' table(s) still missing';
            if (!empty($postSchema['missingColumns'])) $parts[] = count($postSchema['missingColumns']) . ' column(s) still missing';
            return [
                'ok' => false,
                'backupId' => $backupId,
                'error' => 'Safe repair verification failed (' . implode('; ', $parts) . '). The verified pre-repair backup is available.',
                'changes' => $diff,
            ];
        }
        $boundDefaultHost = '';
        try {
            if (function_exists('oxyfitRepairConfiguredDefaultHost')) {
                $boundDefaultHost = oxyfitRepairConfiguredDefaultHost($pdo);
            }
        } catch (Throwable $hostErr) {
            error_log('[Setup Safe Repair Host] ' . $hostErr->getMessage());
        }
        try {
            $releaseMeta = oxyfitDeploymentReadReleaseMeta(__DIR__);
            if (!empty($releaseMeta['appVersion'])) {
                oxyfitDeploymentUpsertConfigValue($pdo, 'app_version_installed', (string)$releaseMeta['appVersion']);
            }
            if (!empty($migrations['schemaVersionAfter'])) {
                oxyfitDeploymentUpsertConfigValue($pdo, 'schema_version', (string)$migrations['schemaVersionAfter']);
            }
            oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_at', date('c'));
            oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_status', 'repaired');
        } catch (Throwable $metaErr) {
            error_log('[Setup Safe Repair Meta] ' . $metaErr->getMessage());
        }
        $migrationApplied = [];
        foreach ((array)($migrations['applied'] ?? []) as $m) {
            $migrationApplied[] = is_array($m) ? (string)($m['id'] ?? '') : (string)$m;
        }
        return [
            'ok' => true,
            'backupId' => $backupId,
            'backupVerified' => true,
            'changes' => [
                'addedTables' => $diff['addedTables'],
                'removedTables' => $diff['removedTables'],
                'addedColumns' => $diff['addedColumns'],
                'defaultTenantHost' => $boundDefaultHost,
            ],
            'migrationsApplied' => $migrationApplied,
            'tableCountBefore' => (int)($beforeSchema['tableCount'] ?? 0),
            'tableCountAfter' => (int)($postSchema['tableCount'] ?? 0),
            'missingTablesBefore' => (array)($beforeSchema['missingTables'] ?? []),
            'missingColumnsBefore' => (array)($beforeSchema['missingColumns'] ?? []),
            'tablesVerified' => (int)($postAudit['existingCount'] ?? 0),
        ];
    } catch (Throwable $e) {
        return [
            'ok' => false,
            'backupId' => $backupId,
            'error' => 'Safe repair failed: ' . $e->getMessage() . ' The verified pre-repair backup is available.',
        ];
    }
}

// One-time credential backup download. The payload lives only in the installer
// session for 15 minutes and is never embedded in the rendered HTML/JS.
if (isset($_GET['action']) && $_GET['action'] === 'download_backup') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'POST required.']);
        exit;
    }
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    $sessToken = (string)($_SESSION['setup_csrf_token'] ?? '');
    if ($sessToken === '' || !hash_equals($sessToken, $postedCsrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Security token mismatch.']);
        exit;
    }
    $payload = $_SESSION['setup_backup_payload'] ?? null;
    $expires = (int)($_SESSION['setup_backup_expires'] ?? 0);
    if (!is_array($payload) || $expires < time()) {
        unset($_SESSION['setup_backup_payload'], $_SESSION['setup_backup_expires']);
        http_response_code(410);
        echo json_encode(['success' => false, 'error' => 'Credentials backup is no longer available. Sign in as a platform administrator to manage credentials.']);
        exit;
    }
    $format = strtolower(trim((string)($_POST['format'] ?? 'json')));
    if ($format !== 'txt' && $format !== 'json') {
        $format = 'json';
    }
    $filename = 'oxyfit-manager-credentials-backup.' . $format;
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    if ($format === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }
    $cron = is_array($payload['cron'] ?? null) ? $payload['cron'] : [];
    $lines = [
        'OxyFit MANAGER - INSTALLATION CREDENTIALS & DATABASE BACKUP',
        '==========================================================',
        'Installed At : ' . ($payload['installedAt'] ?? ''),
        'Portal URL   : ' . ($payload['appUrl'] ?? ''),
        '',
        '[1. PLATFORM ADMINISTRATOR ACCOUNT]',
        'Username     : ' . ($payload['rootAccount']['username'] ?? ''),
        'Display Name : ' . ($payload['rootAccount']['name'] ?? ''),
        'Email        : ' . (($payload['rootAccount']['email'] ?? '') !== '' ? $payload['rootAccount']['email'] : '(none)'),
        'Password     : ' . ($payload['rootAccount']['password'] ?? ''),
        '',
        '[2. DEFAULT TENANT ADMIN ACCOUNT]',
        'Username     : ' . ($payload['defaultAdminAccount']['username'] ?? ''),
        'Display Name : ' . ($payload['defaultAdminAccount']['name'] ?? ''),
        'Email        : ' . ($payload['defaultAdminAccount']['email'] ?? ''),
        'Password     : ' . ($payload['defaultAdminAccount']['password'] ?? ''),
        '',
        '[3. DATABASE CONFIGURATION]',
        'Driver       : ' . ($payload['database']['driver'] ?? ''),
        'Host         : ' . ($payload['database']['host'] ?? ''),
        'Port         : ' . ($payload['database']['port'] ?? ''),
        'DB Name      : ' . ($payload['database']['name'] ?? ''),
        'DB Username  : ' . ($payload['database']['username'] ?? ''),
        'DB Password  : ' . (($payload['database']['password'] ?? '') !== '' ? $payload['database']['password'] : '(none)'),
        'Install Mode : ' . ($payload['database']['mode'] ?? ''),
        'Tables Count : ' . ($payload['database']['tablesVerified'] ?? ''),
        '',
        '[4. CRON SYNC]',
        'Schedule     : ' . ($cron['schedule'] ?? '*/5 * * * *'),
        'CLI Command  : ' . ($cron['command'] ?? ''),
        'URL          : ' . ($cron['url'] ?? ''),
        'Header       : X-Cron-Secret: ' . ($cron['secret'] ?? ''),
        '',
        'KEEP THIS FILE SECURE AND DELETE FROM PUBLIC DOWNLOADS AFTER STORING.'
    ];
    header('Content-Type: text/plain; charset=utf-8');
    echo implode("\n", $lines);
    exit;
}

// Action: Attempt to create & set directory permissions safely
if (isset($_GET['action']) && $_GET['action'] === 'fix_perms') {
    setup_require_root_or_deny();
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'POST required.']);
        exit;
    }
    $permCsrf = (string)($_POST['csrf_token'] ?? '');
    $permSess = (string)($_SESSION['setup_csrf_token'] ?? '');
    if ($permSess === '' || !hash_equals($permSess, $permCsrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Security token mismatch. Please refresh and try again.']);
        exit;
    }
    $dirs = [__DIR__ . '/config', __DIR__ . '/uploads', __DIR__ . '/backups'];
    foreach ($dirs as $d) {
        if (!is_dir($d)) {
            @mkdir($d, 0755, true);
        }
        @chmod($d, 0755);
    }
    $reqs = buildSetupRequirements();
    $allOk = true;
    foreach ($reqs as $r) {
        if (!$r['pass']) { $allOk = false; break; }
    }
    echo json_encode(['success' => $allOk, 'requirements' => $reqs]);
    exit;
}

// Action: AJAX DB Connection Test + Codebase Table/Column Inspection
if (isset($_GET['action']) && $_GET['action'] === 'test_db') {
    setup_require_root_or_deny();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') setup_action_json(['success' => false, 'error' => 'POST required.'], 405);
    if (empty($_SESSION['setup_csrf_token']) || !hash_equals((string)$_SESSION['setup_csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        setup_action_json(['success' => false, 'error' => 'Security token mismatch. Refresh the page and try again.'], 403);
    }
    header('Content-Type: application/json');
    require_once __DIR__ . '/includes/migrations.php';

    $dbDriver = strtolower(trim($_POST['db_driver'] ?? 'mysql'));
    $dbHost = trim($_POST['db_host'] ?? '');
    $dbPort = trim($_POST['db_port'] ?? '') ?: '3306';
    $dbName = trim($_POST['db_name'] ?? '');
    $dbUser = trim($_POST['db_user'] ?? '');
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $sqliteFile = setup_resolve_sqlite_path($_POST['sqlite_file'] ?? '');

    if ($dbDriver === 'sqlite') {
        if (!extension_loaded('pdo_sqlite')) {
            echo json_encode(['success' => false, 'error' => 'PDO SQLite extension is not enabled on this PHP runtime.']);
            exit;
        }
        if ($sqliteFile === null) {
            echo json_encode(['success' => false, 'error' => 'SQLite database file must be a .sqlite file inside the application root directory.']);
            exit;
        }
        try {
            $dir = dirname($sqliteFile);
            if (!is_dir($dir) || !is_writable($dir)) {
                throw new Exception("Directory is not writable for SQLite database: {$dir}");
            }
            $pdo = new PDO('sqlite:' . $sqliteFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $audit = inspectSchemaAgainstCodebase($pdo);
            $targetState = setupDetectionState($pdo);
            $publicState = setupPublicState($targetState, (int)$audit['existingCount']);
            echo json_encode([
                'success' => true,
                'dbName' => basename($sqliteFile),
                'existingTables' => $audit['existingCount'],
                'missingTables' => $audit['missingTables'],
                'missingColumns' => $audit['missingColumns'],
                'needsMigration' => $audit['needsMigration'],
                'installationState' => $publicState,
                'message' => $audit['existingCount'] > 0
                    ? "Connected to existing SQLite DB ({$audit['existingCount']} tables found). Existing customer data is protected and fresh installation is blocked. Use Safe Repair below with verified existing administrator credentials to add only missing tables/columns (preserves all data), or Recover & Link when only config/lock files are missing."
                    : 'SQLite database path verified cleanly and ready for fresh installation.'
            ]);
            exit;
        } catch (Throwable $t) {
            echo json_encode(['success' => false, 'error' => 'SQLite Error: ' . $t->getMessage()]);
            exit;
        }
    }

    if (empty($dbHost) || empty($dbName) || empty($dbUser)) {
        echo json_encode(['success' => false, 'error' => 'Please enter DB Host, DB Name, and DB Username before testing.']);
        exit;
    }

    try {
        $dbPortValue = preg_replace('/[^0-9]/', '', $dbPort) ?: '3306';
        $dsnWithDb = "mysql:host={$dbHost};port={$dbPortValue};dbname={$dbName};charset=utf8mb4";
        $dsnNoDb = "mysql:host={$dbHost};port={$dbPortValue};charset=utf8mb4";
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4];

        $pdo = null;
        $dbSelected = false;
        try {
            $pdo = new PDO($dsnWithDb, $dbUser, $dbPass, $options);
            $dbSelected = true;
        } catch (PDOException $e) {
            $pdo = new PDO($dsnNoDb, $dbUser, $dbPass, $options);
        }

        $test = $pdo->query("SELECT 1");
        if (!$test || $test->fetchColumn() != 1) {
            echo json_encode(['success' => false, 'error' => 'Could not execute test query on database server.']);
            exit;
        }

        $audit = ['existingCount' => 0, 'missingTables' => [], 'missingColumns' => [], 'needsMigration' => true];
        if ($dbSelected) {
            $audit = inspectSchemaAgainstCodebase($pdo);
        }

        $msg = $audit['existingCount'] > 0
            ? "Connected to '{$dbName}' ({$audit['existingCount']} existing tables detected). Existing customer data is protected and fresh installation is blocked. Use Safe Repair below with verified existing administrator credentials to add only missing tables/columns (preserves all data), or Recover & Link when only config/lock files are missing."
            : "Database connection & credentials verified for '{$dbName}'. Ready to build fresh schema.";
        $targetState = setupDetectionState($dbSelected ? $pdo : null);
        $publicState = setupPublicState($targetState, (int)$audit['existingCount']);

        echo json_encode([
            'success' => true,
            'dbName' => $dbName,
            'existingTables' => $audit['existingCount'],
            'missingTables' => $audit['missingTables'],
            'missingColumns' => $audit['missingColumns'],
            'needsMigration' => $audit['needsMigration'],
            'installationState' => $publicState,
            'message' => $msg
        ]);
        exit;
    } catch (Throwable $t) {
        echo json_encode(['success' => false, 'error' => 'Database Connection Failed: ' . $t->getMessage()]);
        exit;
    }
}

// Action: Explicit administrator-authorised overwrite repair/update (non-destructive).
if (isset($_GET['action']) && $_GET['action'] === 'repair') {
    $actor = setup_require_root_or_deny();
    if (!setup_is_installed()) setup_action_json(['success' => false, 'error' => 'Overwrite repair is only available for an installed OxyFit system.'], 409);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') setup_action_json(['success' => false, 'error' => 'POST required.'], 405);
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    $sessToken = (string)($_SESSION['setup_csrf_token'] ?? '');
    if ($sessToken === '' || !hash_equals($sessToken, $postedCsrf)) {
        setup_action_json(['success' => false, 'error' => 'Security token mismatch. Refresh the page and try again.'], 403);
    }
    require_once __DIR__ . '/includes/functions.php';
    $clientIp = function_exists('getClientIp') ? (string)getClientIp() : 'cli';
    if (function_exists('checkRateLimit') && !checkRateLimit('setup_repair_' . (string)($actor['id'] ?? 'admin') . '_' . $clientIp, 5, 600)) {
        setup_action_json(['success' => false, 'error' => 'Too many repair requests. Wait a few minutes and try again.'], 429);
    }
    $stepUp = setup_require_stepup_for_action($actor, 'overwrite repair');
    if (empty($stepUp['ok'])) {
        setup_action_json(array_filter([
            'success' => false,
            'error' => (string)$stepUp['error'],
            'stepUpRequired' => !empty($stepUp['stepUpRequired']),
        ], fn($v) => $v !== null), (int)($stepUp['code'] ?? 403));
    }
    $explicit = filter_var($_POST['explicit_authorised'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $phrase = (string)($_POST['confirm_phrase'] ?? '');
    if (!$explicit || !hash_equals('REPAIR AND UPDATE', $phrase)) {
        setup_audit_safe('repair_denied', 'Overwrite repair request denied before execution due to missing explicit authorisation or confirmation phrase.', ['reason' => 'confirmation'], $actor);
        setup_action_json(['success' => false, 'error' => 'Explicit authorisation is required. Tick the authorisation checkbox and type "REPAIR AND UPDATE" exactly.'], 400);
    }
    $opts = [
        'root' => __DIR__,
        'actor' => $actor,
        'actorUsername' => (string)($actor['username'] ?? 'root'),
        'explicitAuthorised' => true,
        'confirmationPhrase' => $phrase,
    ];
    $stageDir = '';
    $uploadId = trim((string)($_POST['repair_upload_id'] ?? ''));
    try {
        if ($uploadId !== '') {
            if (!oxyfitDeploymentValidateId($uploadId)) {
                setup_action_json(['success' => false, 'error' => 'Selected release package identifier is invalid.'], 400);
            }
            $prep = oxyfitDeploymentPrepareStagedUpload($uploadId, $opts);
            if (empty($prep['ok'])) {
                $errs = array_map(fn($e) => oxyfitDeploymentStripPaths((string)$e, $opts), (array)($prep['errors'] ?? ['Selected release package could not be staged.']));
                setup_action_json(['success' => false, 'error' => 'Release package staging failed: ' . implode(' ', array_slice($errs, 0, 4))], 422);
            }
            $stageDir = (string)($prep['stageDir'] ?? '');
            $stagedFiles = [];
            foreach ((array)($prep['validation']['archive'] ?? []) as $entry) {
                if (empty($entry['dir']) && !empty($entry['path'])) $stagedFiles[] = (string)$entry['path'];
            }
            $opts['catalog'] = $prep['catalog'] ?? oxyfitDeploymentMigrationCatalog();
            $opts['catalogRoot'] = $stageDir;
            $opts['stagedRelease'] = ['stageDir' => $stageDir, 'files' => $stagedFiles];
        }
        $res = oxyfitDeploymentOverwriteRepair($opts);
        $ok = !empty($res['ok']);
        $status = (string)($res['status'] ?? ($ok ? 'completed' : 'failed'));
        $code = $ok ? 200 : ($status === 'blocked' ? 409 : ($status === 'denied' ? 403 : 422));
        $safe = setup_clean_ecosystem_value($res);
        setup_action_json([
            'success' => $ok,
            'status' => $status,
            'message' => $ok ? (string)($res['message'] ?? 'Overwrite repair completed.') : (string)($res['error'] ?? 'Overwrite repair failed.'),
            'result' => $safe,
            'stepUpValid' => function_exists('oxyfitRootStepUpValid') ? oxyfitRootStepUpValid() : false,
        ], $code);
    } finally {
        if ($stageDir !== '' && is_dir($stageDir) && function_exists('oxyfitDeploymentRemoveTree')) {
            oxyfitDeploymentRemoveTree($stageDir);
        }
    }
}

// Action: Explicit administrator-authorised destructive clean reset.
if (isset($_GET['action']) && $_GET['action'] === 'clean_reset') {
    $actor = setup_require_root_or_deny();
    if (!setup_is_installed()) setup_action_json(['success' => false, 'error' => 'Clean reset is only available for an installed OxyFit system. Use fresh installation instead.'], 409);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') setup_action_json(['success' => false, 'error' => 'POST required.'], 405);
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    $sessToken = (string)($_SESSION['setup_csrf_token'] ?? '');
    if ($sessToken === '' || !hash_equals($sessToken, $postedCsrf)) {
        setup_action_json(['success' => false, 'error' => 'Security token mismatch. Refresh the page and try again.'], 403);
    }
    require_once __DIR__ . '/includes/functions.php';
    require_once __DIR__ . '/includes/provisioning.php';
    $reservedResetDefaults = oxyfitReservedAccountDefaults();
    $clientIp = function_exists('getClientIp') ? (string)getClientIp() : 'cli';
    if (function_exists('checkRateLimit') && !checkRateLimit('setup_clean_reset_' . (string)($actor['id'] ?? 'admin') . '_' . $clientIp, 2, 900)) {
        setup_action_json(['success' => false, 'error' => 'Too many reset requests. Wait several minutes and try again.'], 429);
    }
    $stepUp = setup_require_stepup_for_action($actor, 'clean reset');
    if (empty($stepUp['ok'])) {
        setup_action_json(array_filter([
            'success' => false,
            'error' => (string)$stepUp['error'],
            'stepUpRequired' => !empty($stepUp['stepUpRequired']),
        ], fn($v) => $v !== null), (int)($stepUp['code'] ?? 403));
    }
    $explicit = filter_var($_POST['explicit_authorised'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $acknowledged = filter_var($_POST['reset_acknowledge'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $phrase = (string)($_POST['confirm_phrase'] ?? '');
    if (!$explicit || !$acknowledged || !hash_equals('CLEAN RESET ALL DATA', $phrase)) {
        setup_audit_safe('reset_denied', 'Clean reset request denied before execution due to missing explicit authorisation, acknowledgement or confirmation phrase.', ['reason' => 'confirmation'], $actor);
        setup_action_json(['success' => false, 'error' => 'Explicit authorisation is required. Confirm the warning, tick the authorisation checkbox and type "CLEAN RESET ALL DATA" exactly.'], 400);
    }
    $setupDomainFile = is_file(__DIR__ . '/config/_domains.php') ? __DIR__ . '/config/_domains.php' : (is_file(__DIR__ . '/public/_domains.php') ? __DIR__ . '/public/_domains.php' : '');
    if ($setupDomainFile !== '') require_once $setupDomainFile;
    $provision = [
        'rootName' => $reservedResetDefaults['root']['name'],
        'rootEmail' => trim((string)($_POST['reset_root_email'] ?? '')),
        'rootPassword' => '',
        'adminName' => $reservedResetDefaults['admin']['name'],
        'adminEmail' => trim((string)($_POST['reset_admin_email'] ?? '')) ?: $reservedResetDefaults['admin']['email'],
        'adminPassword' => (string)($_POST['reset_admin_pass'] ?? ''),
        'orgName' => trim((string)($_POST['reset_org_name'] ?? '')) ?: 'OxyFit',
        'orgCode' => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['reset_org_code'] ?? ''))),
        'appTitle' => trim((string)($_POST['reset_app_title'] ?? '')),
        'businessCategory' => trim((string)($_POST['reset_business_category'] ?? 'gym_fitness')),
        'modules' => isset($_POST['reset_modules']) && is_array($_POST['reset_modules']) ? $_POST['reset_modules'] : null,
        'appBaseUrl' => trim((string)($_POST['reset_app_url'] ?? '')),
        'isDemo' => filter_var($_POST['reset_is_demo'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ];
    if ($provision['rootEmail'] !== '' && !filter_var($provision['rootEmail'], FILTER_VALIDATE_EMAIL)) {
        setup_action_json(['success' => false, 'error' => 'Enter a valid administrator email address or leave it blank.'], 400);
    }
    if ($provision['adminEmail'] !== '' && !filter_var($provision['adminEmail'], FILTER_VALIDATE_EMAIL)) {
        setup_action_json(['success' => false, 'error' => 'Enter a valid organisation administrator email address or leave it blank.'], 400);
    }
    if ($provision['adminPassword'] !== '') {
        require_once __DIR__ . '/includes/security_policy.php';
        $resetAdminPolicy = validatePasswordAgainstPolicy($provision['adminPassword'], ['username' => 'admin', 'email' => $provision['adminEmail'], 'policy' => oxyfitDefaultPasswordPolicy()]);
        if (empty($resetAdminPolicy['valid'])) {
            setup_action_json(['success' => false, 'error' => 'Administrator password: ' . (string)$resetAdminPolicy['error'] . ' Leave it blank to generate a one-time password.'], 400);
        }
    }
    if ($provision['appBaseUrl'] !== '' && function_exists('oxyfitValidateSetupHost')) {
        $urlCheck = oxyfitValidateSetupHost($provision['appBaseUrl'], $provision['isDemo']);
        if (empty($urlCheck['valid'])) {
            setup_action_json(['success' => false, 'error' => 'Application Base URL is invalid for clean reset: ' . (string)($urlCheck['error'] ?? 'validation failed') . ' If this is the demo workspace, tick "Is this a demo?" and use exactly https://demo.oxyfit.app.'], 400);
        }
        $provision['appBaseUrl'] = (string)$urlCheck['url'];
    }
    $opts = [
        'root' => __DIR__,
        'actor' => $actor,
        'actorUsername' => (string)($actor['username'] ?? 'root'),
        'explicitAuthorised' => true,
        'confirmationPhrase' => $phrase,
        'provision' => $provision,
    ];
    $res = oxyfitDeploymentCleanReset($opts);
    $ok = !empty($res['ok']);
    $status = (string)($res['status'] ?? ($ok ? 'completed' : 'failed'));
    $code = $ok ? 200 : ($status === 'blocked' ? 409 : ($status === 'denied' ? 403 : 422));
    $safe = setup_clean_ecosystem_value($res);
    unset($safe['credentials']);
    if ($ok) {
        unset($_SESSION['oxyfit_root_stepup_at'], $_SESSION['setup_backup_payload'], $_SESSION['setup_backup_expires']);
        $safe['signedOut'] = true;
    }
    setup_action_json([
        'success' => $ok,
        'status' => $status,
        'message' => $ok ? (string)($res['message'] ?? 'Clean reset completed.') : (string)($res['error'] ?? 'Clean reset failed.'),
        'result' => $safe,
    ], $code);
}

// Action: Safe verified recovery/linking of an existing installation when runtime
// installation files (config/database.php and/or installed.lock) are missing but the
// database already contains a complete, authentic OxyFit installation.
// Non-destructive: never creates, drops, seeds or migrates any table or record.
if (isset($_GET['action']) && $_GET['action'] === 'recover_existing') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        setup_action_json(['success' => false, 'error' => 'POST required.'], 405);
    }
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    $sessToken = (string)($_SESSION['setup_csrf_token'] ?? '');
    if ($sessToken === '' || !hash_equals($sessToken, $postedCsrf)) {
        setup_action_json(['success' => false, 'error' => 'Security token mismatch. Refresh the page and try again.'], 403);
    }
    if (setup_is_installed()) {
        setup_action_json(['success' => false, 'error' => 'This installation is already linked. Use the authenticated deployment console for upgrades or repair.'], 409);
    }
    require_once __DIR__ . '/includes/functions.php';
    require_once __DIR__ . '/includes/security_policy.php';
    require_once __DIR__ . '/includes/migrations.php';

    $clientIp = function_exists('getClientIp') ? (string)getClientIp() : 'cli';
    $rateKey = 'setup_recover_' . substr(hash('sha256', $clientIp), 0, 24);
    $rateWindow = 600;
    $rateMax = 5;
    $now = time();
    if (!isset($_SESSION['setup_recover_rate']) || !is_array($_SESSION['setup_recover_rate'])) {
        $_SESSION['setup_recover_rate'] = [];
    }
    $bucket = $_SESSION['setup_recover_rate'][$rateKey] ?? ['hits' => 0, 'start' => $now];
    if (($now - (int)$bucket['start']) >= $rateWindow) $bucket = ['hits' => 0, 'start' => $now];
    if ((int)$bucket['hits'] >= $rateMax) {
        setup_action_json(['success' => false, 'error' => 'Too many recovery attempts. Wait a few minutes and try again.'], 429);
    }
    $bucket['hits'] = (int)$bucket['hits'] + 1;
    $_SESSION['setup_recover_rate'][$rateKey] = $bucket;

    $configExists = is_file(__DIR__ . '/config/database.php') && filesize(__DIR__ . '/config/database.php') > 50;
    $dbDriver = strtolower(trim((string)($_POST['db_driver'] ?? 'mysql')));
    $dbHost = trim((string)($_POST['db_host'] ?? ''));
    $dbPort = preg_replace('/[^0-9]/', '', (string)($_POST['db_port'] ?? '')) ?: '3306';
    $dbName = trim((string)($_POST['db_name'] ?? ''));
    $dbUser = trim((string)($_POST['db_user'] ?? ''));
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $sqliteInput = trim((string)($_POST['sqlite_file'] ?? ''));
    $sqlitePath = setup_resolve_sqlite_path($sqliteInput);
    $pdo = null;

    try {
        if ($configExists) {
            // Never overwrite existing protected configuration from an unauthenticated request.
            $conn = oxyfitDeploymentConnect(['root' => __DIR__]);
            $pdo = $conn['pdo'];
            if (!$pdo instanceof PDO) {
                setup_action_json(['success' => false, 'error' => 'Existing config/database.php cannot connect to its database. Fix or restore the configuration through the deployment workflow before recovery.'], 409);
            }
            $dbDriver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            $cfgUsed = (array)($conn['config'] ?? []);
            $dbHost = (string)($cfgUsed['host'] ?? $dbHost);
            $dbPort = (string)($cfgUsed['port'] ?? $dbPort);
            $dbName = (string)($cfgUsed['name'] ?? $dbName);
            $dbUser = (string)($cfgUsed['user'] ?? $dbUser);
            $dbPass = (string)($cfgUsed['pass'] ?? $dbPass);
            $sqlitePath = (string)($cfgUsed['file'] ?? $sqlitePath);
        } elseif ($dbDriver === 'sqlite') {
            if (!extension_loaded('pdo_sqlite')) {
                setup_action_json(['success' => false, 'error' => 'PDO SQLite extension is not enabled on this PHP runtime.'], 422);
            }
            if ($sqlitePath === null || !is_file($sqlitePath)) {
                setup_action_json(['success' => false, 'error' => 'Existing SQLite database file was not found inside the application root. Recovery never creates a new database.'], 422);
            }
            $pdo = new PDO('sqlite:' . $sqlitePath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $dbHost = 'localhost';
            $dbName = basename($sqlitePath);
            $dbUser = '';
            $dbPass = '';
        } elseif ($dbDriver === 'mysql') {
            if ($dbHost === '' || $dbName === '' || $dbUser === '') {
                setup_action_json(['success' => false, 'error' => 'Enter DB Host, DB Name and DB Username for the existing database.'], 422);
            }
            $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
                PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
            ]);
            $sqlitePath = null;
        } else {
            setup_action_json(['success' => false, 'error' => 'Unsupported database driver for recovery.'], 422);
        }
        $pdo->query('SELECT 1');
    } catch (Throwable $e) {
        setup_action_json(['success' => false, 'error' => 'Unable to connect to the existing database: ' . $e->getMessage()], 422);
    }

    // Database-backed rate limit in addition to the session limiter.
    try {
        $rlNow = time();
        $rlSt = $pdo->prepare("SELECT hits, windowStart FROM rate_limits WHERE rateKey = ?");
        $rlSt->execute([$rateKey]);
        $rlRow = $rlSt->fetch(PDO::FETCH_ASSOC);
        if (!$rlRow || ($rlNow - (int)$rlRow['windowStart']) >= $rateWindow) {
            $adv = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? "REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)"
                : "INSERT OR REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)";
            $pdo->prepare($adv)->execute([$rateKey, $rlNow]);
        } elseif ((int)$rlRow['hits'] >= $rateMax) {
            setup_action_json(['success' => false, 'error' => 'Too many recovery attempts. Wait a few minutes and try again.'], 429);
        } else {
            $pdo->prepare("UPDATE rate_limits SET hits = hits + 1 WHERE rateKey = ?")->execute([$rateKey]);
        }
    } catch (Throwable $ignored) {
        // Fall back to the session limiter when rate_limits is not available.
    }

    // Validate: complete application schema, tenant records and administrator/root accounts.
    $schema = oxyfitDeploymentSchemaSummary($pdo);
    if (empty($schema['hasAppTables']) || !empty($schema['missingTables']) || !empty($schema['missingColumns'])) {
        $detail = [];
        if (!empty($schema['missingTables'])) $detail[] = count($schema['missingTables']) . ' missing table(s)';
        if (!empty($schema['missingColumns'])) $detail[] = count($schema['missingColumns']) . ' missing column(s)';
        setup_action_json([
            'success' => false,
            'error' => 'Recovery requires a complete OxyFit schema. ' . (empty($detail) ? 'No application tables were found.' : 'Database has ' . implode(' and ', $detail) . '.') . ' Use the verified deployment upgrade workflow instead of linking an incomplete schema.',
            'missingTables' => array_slice((array)$schema['missingTables'], 0, 20),
            'missingColumns' => array_slice((array)$schema['missingColumns'], 0, 20),
        ], 409);
    }
    $tenants = oxyfitDeploymentTenantSummary($pdo, $schema);
    if (empty($tenants['hasTenants']) || empty($tenants['hasAdmin']) || (int)$tenants['rootUsers'] < 1) {
        setup_action_json(['success' => false, 'error' => 'Recovery requires existing organisation and active root/admin account records. The database does not contain a verifiable OxyFit installation.'], 409);
    }

    // Verify existing administrator/root credentials before writing installation files.
    $recoverUsername = strtolower(trim((string)($_POST['recover_username'] ?? '')));
    $recoverPassword = (string)($_POST['recover_password'] ?? '');
    if ($recoverUsername === '' || $recoverPassword === '') {
        setup_action_json(['success' => false, 'error' => 'Enter the username and password of an existing OxyFit administrator or ROOT account to verify ownership of this database.'], 422);
    }
    try {
        $uSt = $pdo->prepare("SELECT id, institutionId, branchId, username, name, email, role, password, status, COALESCE(approvalStatus, 'approved') AS approvalStatus FROM users WHERE LOWER(username) = ? LIMIT 1");
        $uSt->execute([$recoverUsername]);
        $account = $uSt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        // approvalStatus column may be absent on some legacy schemas.
        $uSt = $pdo->prepare("SELECT id, institutionId, branchId, username, name, email, role, password, status, 'approved' AS approvalStatus FROM users WHERE LOWER(username) = ? LIMIT 1");
        $uSt->execute([$recoverUsername]);
        $account = $uSt->fetch(PDO::FETCH_ASSOC);
    }
    $roleRaw = strtolower(trim((string)($account['role'] ?? '')));
    $isAdminRole = in_array($roleRaw, ['root', 'super_admin', 'admin', 'tenant_admin', 'root_user', 'platform_admin'], true)
        || in_array($recoverUsername, ['root', 'admin'], true);
    $statusOk = in_array(strtolower((string)($account['status'] ?? 'active')), ['active', ''], true)
        && !in_array(strtolower((string)($account['approvalStatus'] ?? 'approved')), ['pending', 'rejected', 'suspended', 'disabled'], true);
    $passOk = false;
    if ($account && $isAdminRole && $statusOk) {
        try {
            $passOk = function_exists('oxyfitVerifyStoredPassword')
                ? oxyfitVerifyStoredPassword($recoverPassword, (string)$account['password'])
                : password_verify($recoverPassword, (string)$account['password']);
        } catch (Throwable $e) {
            $passOk = false;
        }
    }
    if (!$account || !$isAdminRole || !$statusOk || !$passOk) {
        setup_action_json(['success' => false, 'error' => 'Administrator credentials could not be verified for an active root/admin account. Recovery aborted; no files were written.'], 403);
    }

    // Write protected configuration only when missing (never overwrite existing config).
    $configFile = __DIR__ . '/config/database.php';
    $lockFile = __DIR__ . '/config/installed.lock';
    require_once __DIR__ . '/includes/provisioning.php';
    try {
        if (!is_dir(__DIR__ . '/config')) {
            if (!@mkdir(__DIR__ . '/config', 0755, true) && !is_dir(__DIR__ . '/config')) {
                throw new RuntimeException('Unable to create config directory.');
            }
        }
        if (!$configExists) {
            if ($dbDriver === 'sqlite') {
                $sqliteExport = ($sqlitePath === __DIR__ . '/oxyfit_manager.sqlite')
                    ? "__DIR__ . '/../oxyfit_manager.sqlite'"
                    : var_export($sqlitePath, true);
            } else {
                $sqliteExport = "(__DIR__ . '/../oxyfit_manager.sqlite')";
            }
            $configContent = "<?php\n" .
                "// OxyFit - Production Database Configuration (verified existing-install recovery)\n\n" .
                "define('DB_DRIVER', getenv('DB_DRIVER') ?: " . var_export($dbDriver, true) . ");\n" .
                "define('DB_HOST', getenv('DB_HOST') ?: " . var_export($dbHost ?: '127.0.0.1', true) . ");\n" .
                "define('DB_PORT', getenv('DB_PORT') ?: " . var_export($dbPort, true) . ");\n" .
                "define('DB_NAME', getenv('DB_NAME') ?: " . var_export($dbName ?: 'oxyfit_manager', true) . ");\n" .
                "define('DB_USER', getenv('DB_USER') ?: " . var_export($dbUser ?: 'root', true) . ");\n" .
                "define('DB_PASS', getenv('DB_PASS') ?: " . var_export($dbPass, true) . ");\n" .
                "define('DB_CHARSET', 'utf8mb4');\n\n" .
                "define('SQLITE_FILE', getenv('SQLITE_FILE') ?: {$sqliteExport});\n" .
                "define('JSON_DB_FILE', getenv('JSON_DB_FILE') ?: (__DIR__ . '/../db.json'));\n";
            if (@file_put_contents($configFile, $configContent) === false) {
                throw new RuntimeException('Unable to write config/database.php. Check /config directory permissions.');
            }
            @chmod($configFile, 0640);
        }
        if (!file_exists($lockFile)) {
            if (@file_put_contents($lockFile, "INSTALLED_ON=" . date('c') . "\nRECOVERED_EXISTING=1\n") === false) {
                throw new RuntimeException('Unable to write config/installed.lock. Check /config directory permissions.');
            }
            @chmod($lockFile, 0640);
        }
    } catch (Throwable $e) {
        setup_action_json(['success' => false, 'error' => $e->getMessage()], 500);
    }

    $actor = [
        'id' => (string)$account['id'],
        'username' => (string)$account['username'],
        'name' => (string)($account['name'] ?? ''),
        'role' => $roleRaw,
        'institutionId' => (string)($account['institutionId'] ?? 'inst_default'),
        'branchId' => (string)($account['branchId'] ?? ''),
    ];
    try {
        // Write the audit entry directly on the verified connection so recovery never
        // triggers request-time migrations or opens a different/default database.
        $auditId = function_exists('generateUuid') ? generateUuid('aud') : ('aud_' . bin2hex(random_bytes(8)));
        $auditDetails = [
            'state' => 'recovered',
            'driver' => $dbDriver,
            'tableCount' => (int)($schema['tableCount'] ?? 0),
            'configWritten' => !$configExists,
            'lockWritten' => true,
            'status' => 'success',
            'actorSnapshot' => [
                'userId' => $actor['id'],
                'username' => $actor['username'],
                'name' => $actor['name'],
                'role' => $actor['role'],
                'institutionId' => $actor['institutionId'],
                'branchId' => $actor['branchId'],
            ],
        ];
        $auditStmt = $pdo->prepare("INSERT INTO audit_logs (id, institutionId, branchId, actorUserId, actorUsername, actorRole, module, action, entityType, entityId, summary, detailsJson, ipAddress, userAgent, isPrivateRoot, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $auditStmt->execute([
            $auditId,
            $actor['institutionId'] ?: 'inst_default',
            $actor['branchId'] ?: null,
            $actor['id'],
            $actor['username'],
            $actor['role'],
            'deployment',
            'installation_recovered',
            'deployment',
            'setup_recovery',
            'Existing installation recovered by verifying database schema and administrator credentials.',
            json_encode($auditDetails, JSON_UNESCAPED_UNICODE),
            $clientIp,
            function_exists('getClientUserAgent') ? getClientUserAgent() : null,
            (strtolower($actor['username']) === 'root' || in_array($roleRaw, ['root', 'super_admin'], true)) ? 1 : 0,
            date('c'),
        ]);
    } catch (Throwable $ignored) {}

    $postState = setupDetectionState(null, ['setupMode' => true]);
    $postPublic = setupPublicState($postState, 0);
    $needsUpgrade = in_array((string)($postState['state'] ?? ''), ['upgrade_available', 'upgrade_failed', 'recovery_required'], true);
    setup_action_json([
        'success' => true,
        'message' => 'Existing OxyFit installation verified and linked safely. No database tables or records were modified. Sign in with your administrator account and open Deployment to apply any pending upgrades.',
        'state' => $postPublic,
        'needsUpgrade' => $needsUpgrade,
        'redirectUrl' => './',
        'deploymentUrl' => './#deployment',
    ], 200);
}

// Action: Safe non-destructive repair of an existing database. Verifies existing
// administrator/ROOT credentials, creates a verified backup, applies only additive
// migrations and missing schema/table/column fixes, and preserves all customer data,
// protected configuration and uploads. No tables are dropped or reset.
if (isset($_GET['action']) && $_GET['action'] === 'repair_existing') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        setup_action_json(['success' => false, 'error' => 'POST required.'], 405);
    }
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    $sessToken = (string)($_SESSION['setup_csrf_token'] ?? '');
    if ($sessToken === '' || !hash_equals($sessToken, $postedCsrf)) {
        setup_action_json(['success' => false, 'error' => 'Security token mismatch. Refresh the page and try again.'], 403);
    }
    if (setup_is_installed()) {
        setup_action_json(['success' => false, 'error' => 'This installation is already linked. Use the authenticated Deployment console for upgrades or repair.'], 409);
    }
    require_once __DIR__ . '/includes/functions.php';
    require_once __DIR__ . '/includes/security_policy.php';
    require_once __DIR__ . '/includes/migrations.php';

    $clientIp = function_exists('getClientIp') ? (string)getClientIp() : 'cli';
    $rateKey = 'setup_repair_existing_' . substr(hash('sha256', $clientIp), 0, 24);
    $rateWindow = 600;
    $rateMax = 5;
    $now = time();
    if (!isset($_SESSION['setup_repair_existing_rate']) || !is_array($_SESSION['setup_repair_existing_rate'])) {
        $_SESSION['setup_repair_existing_rate'] = [];
    }
    $bucket = $_SESSION['setup_repair_existing_rate'][$rateKey] ?? ['hits' => 0, 'start' => $now];
    if (($now - (int)$bucket['start']) >= $rateWindow) $bucket = ['hits' => 0, 'start' => $now];
    if ((int)$bucket['hits'] >= $rateMax) {
        setup_action_json(['success' => false, 'error' => 'Too many repair attempts. Wait a few minutes and try again.'], 429);
    }
    $bucket['hits'] = (int)$bucket['hits'] + 1;
    $_SESSION['setup_repair_existing_rate'][$rateKey] = $bucket;

    $acknowledged = filter_var($_POST['repair_ack'] ?? ($_POST['explicit_authorised'] ?? false), FILTER_VALIDATE_BOOLEAN);
    $phrase = (string)($_POST['confirm_phrase'] ?? '');
    if (!$acknowledged || !hash_equals('REPAIR DATABASE', $phrase)) {
        setup_audit_safe('repair_existing_denied', 'Safe existing-database repair denied before execution due to missing acknowledgement or confirmation phrase.', ['reason' => 'confirmation']);
        setup_action_json(['success' => false, 'error' => 'Confirm that existing data is preserved, tick the authorisation checkbox and type "REPAIR DATABASE" exactly.'], 400);
    }

    $configExists = is_file(__DIR__ . '/config/database.php') && filesize(__DIR__ . '/config/database.php') > 50;
    $dbDriver = strtolower(trim((string)($_POST['db_driver'] ?? 'mysql')));
    $dbHost = trim((string)($_POST['db_host'] ?? ''));
    $dbPort = preg_replace('/[^0-9]/', '', (string)($_POST['db_port'] ?? '')) ?: '3306';
    $dbName = trim((string)($_POST['db_name'] ?? ''));
    $dbUser = trim((string)($_POST['db_user'] ?? ''));
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $sqliteInput = trim((string)($_POST['sqlite_file'] ?? ''));
    $sqlitePath = setup_resolve_sqlite_path($sqliteInput);
    $pdo = null;

    try {
        if ($configExists) {
            $conn = oxyfitDeploymentConnect(['root' => __DIR__]);
            $pdo = $conn['pdo'];
            if (!$pdo instanceof PDO) {
                setup_action_json(['success' => false, 'error' => 'Existing config/database.php cannot connect to its database. Fix or restore the configuration through the deployment workflow before repair.'], 409);
            }
            $dbDriver = strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
            $cfgUsed = (array)($conn['config'] ?? []);
            $dbHost = (string)($cfgUsed['host'] ?? $dbHost);
            $dbPort = (string)($cfgUsed['port'] ?? $dbPort);
            $dbName = (string)($cfgUsed['name'] ?? $dbName);
            $dbUser = (string)($cfgUsed['user'] ?? $dbUser);
            $dbPass = (string)($cfgUsed['pass'] ?? $dbPass);
            $sqlitePath = (string)($cfgUsed['file'] ?? $sqlitePath);
        } elseif ($dbDriver === 'sqlite') {
            if (!extension_loaded('pdo_sqlite')) {
                setup_action_json(['success' => false, 'error' => 'PDO SQLite extension is not enabled on this PHP runtime.'], 422);
            }
            if ($sqlitePath === null || !is_file($sqlitePath)) {
                setup_action_json(['success' => false, 'error' => 'Existing SQLite database file was not found inside the application root. Safe repair never creates a database.'], 422);
            }
            $pdo = new PDO('sqlite:' . $sqlitePath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $dbHost = 'localhost';
            $dbName = basename($sqlitePath);
            $dbUser = '';
            $dbPass = '';
        } elseif ($dbDriver === 'mysql') {
            if ($dbHost === '' || $dbName === '' || $dbUser === '') {
                setup_action_json(['success' => false, 'error' => 'Enter DB Host, DB Name and DB Username for the existing database.'], 422);
            }
            $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
                PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
            ]);
            $sqlitePath = null;
        } else {
            setup_action_json(['success' => false, 'error' => 'Unsupported database driver for safe repair.'], 422);
        }
        $pdo->query('SELECT 1');
    } catch (Throwable $e) {
        setup_action_json(['success' => false, 'error' => 'Unable to connect to the existing database: ' . $e->getMessage()], 422);
    }

    // Database-backed rate limiter when the rate_limits table is available.
    try {
        $rlNow = time();
        $rlSt = $pdo->prepare("SELECT hits, windowStart FROM rate_limits WHERE rateKey = ?");
        $rlSt->execute([$rateKey]);
        $rlRow = $rlSt->fetch(PDO::FETCH_ASSOC);
        if (!$rlRow || ($rlNow - (int)$rlRow['windowStart']) >= $rateWindow) {
            $adv = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? "REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)"
                : "INSERT OR REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)";
            $pdo->prepare($adv)->execute([$rateKey, $rlNow]);
        } elseif ((int)$rlRow['hits'] >= $rateMax) {
            setup_action_json(['success' => false, 'error' => 'Too many repair attempts. Wait a few minutes and try again.'], 429);
        } else {
            $pdo->prepare("UPDATE rate_limits SET hits = hits + 1 WHERE rateKey = ?")->execute([$rateKey]);
        }
    } catch (Throwable $ignored) {
        // Legacy/incomplete schemas may not have rate_limits yet.
    }

    $schema = oxyfitDeploymentSchemaSummary($pdo);
    if ((int)($schema['tableCount'] ?? 0) <= 0) {
        setup_action_json(['success' => false, 'error' => 'No existing tables were found in this database. Use first-time installation for an empty database.'], 422);
    }
    if (empty($schema['hasAppTables'])) {
        setup_action_json(['success' => false, 'error' => 'This database does not contain recognizable OxyFit application tables. Safe repair refuses to modify an unrelated database.'], 409);
    }

    $repairUsername = (string)($_POST['repair_username'] ?? ($_POST['recover_username'] ?? ''));
    $repairPassword = (string)($_POST['repair_password'] ?? ($_POST['recover_password'] ?? ''));
    $credCheck = setup_verify_existing_admin($pdo, $repairUsername, $repairPassword);
    if (empty($credCheck['ok'])) {
        setup_action_json(['success' => false, 'error' => (string)$credCheck['error']], 403);
    }
    $account = $credCheck['account'];
    $roleRaw = (string)($credCheck['role'] ?? ($account['role'] ?? ''));

    // Preflight protected config path before touching the database.
    if (!is_dir(__DIR__ . '/config')) {
        if (!@mkdir(__DIR__ . '/config', 0755, true) && !is_dir(__DIR__ . '/config')) {
            setup_action_json(['success' => false, 'error' => 'Unable to create the /config directory before safe repair.'], 500);
        }
    }
    if (!is_writable(__DIR__ . '/config') && (!$configExists || !file_exists(__DIR__ . '/config/installed.lock'))) {
        setup_action_json(['success' => false, 'error' => 'The /config directory is not writable. No database changes were made.'], 500);
    }

    $actor = [
        'id' => (string)($account['id'] ?? ''),
        'username' => (string)($account['username'] ?? $repairUsername),
        'name' => (string)($account['name'] ?? ''),
        'role' => $roleRaw,
        'institutionId' => (string)($account['institutionId'] ?? 'inst_default'),
        'branchId' => (string)($account['branchId'] ?? ''),
    ];
    $runId = 'setup_repair_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $repair = setup_safe_repair_database($pdo, $actor, $runId);
    if (empty($repair['ok'])) {
        setup_action_json(array_filter([
            'success' => false,
            'error' => (string)($repair['error'] ?? 'Safe repair failed.'),
            'backupId' => (string)($repair['backupId'] ?? ''),
            'changes' => $repair['changes'] ?? null,
            'missingTables' => array_slice((array)($schema['missingTables'] ?? []), 0, 20),
            'missingColumns' => array_slice((array)($schema['missingColumns'] ?? []), 0, 20),
        ], fn($v) => $v !== null && $v !== ''), 422);
    }

    // Post-repair credential verification proves existing accounts and data were preserved.
    $credAfter = setup_verify_existing_admin($pdo, $repairUsername, $repairPassword);
    if (empty($credAfter['ok'])) {
        setup_action_json(['success' => false, 'error' => 'Safe repair verification failed because the existing administrator credential no longer verifies. Restore the verified backup: ' . (string)($repair['backupId'] ?? '')], 500);
    }

    $configFile = __DIR__ . '/config/database.php';
    $lockFile = __DIR__ . '/config/installed.lock';
    try {
        if (!$configExists) {
            if ($dbDriver === 'sqlite') {
                $sqliteExport = ($sqlitePath === __DIR__ . '/oxyfit_manager.sqlite')
                    ? "__DIR__ . '/../oxyfit_manager.sqlite'"
                    : var_export($sqlitePath, true);
            } else {
                $sqliteExport = "(__DIR__ . '/../oxyfit_manager.sqlite')";
            }
            $configContent = "<?php\n" .
                "// OxyFit - Production Database Configuration (verified existing-database repair)\n\n" .
                "define('DB_DRIVER', getenv('DB_DRIVER') ?: " . var_export($dbDriver, true) . ");\n" .
                "define('DB_HOST', getenv('DB_HOST') ?: " . var_export($dbHost ?: '127.0.0.1', true) . ");\n" .
                "define('DB_PORT', getenv('DB_PORT') ?: " . var_export($dbPort, true) . ");\n" .
                "define('DB_NAME', getenv('DB_NAME') ?: " . var_export($dbName ?: 'oxyfit_manager', true) . ");\n" .
                "define('DB_USER', getenv('DB_USER') ?: " . var_export($dbUser ?: 'root', true) . ");\n" .
                "define('DB_PASS', getenv('DB_PASS') ?: " . var_export($dbPass, true) . ");\n" .
                "define('DB_CHARSET', 'utf8mb4');\n\n" .
                "define('SQLITE_FILE', getenv('SQLITE_FILE') ?: {$sqliteExport});\n" .
                "define('JSON_DB_FILE', getenv('JSON_DB_FILE') ?: (__DIR__ . '/../db.json'));\n";
            if (@file_put_contents($configFile, $configContent) === false) {
                throw new RuntimeException('Database repaired, but unable to write config/database.php. Check /config directory permissions.');
            }
            @chmod($configFile, 0640);
        }
        if (!file_exists($lockFile)) {
            if (@file_put_contents($lockFile, "INSTALLED_ON=" . date('c') . "\nREPAIRED_EXISTING=1\n") === false) {
                throw new RuntimeException('Database repaired, but unable to write config/installed.lock. Check /config directory permissions.');
            }
            @chmod($lockFile, 0640);
        }
    } catch (Throwable $e) {
        setup_action_json(['success' => false, 'error' => $e->getMessage(), 'backupId' => (string)($repair['backupId'] ?? '')], 500);
    }

    try {
        $auditId = function_exists('generateUuid') ? generateUuid('aud') : ('aud_' . bin2hex(random_bytes(8)));
        $auditDetails = [
            'state' => 'repaired',
            'driver' => $dbDriver,
            'runId' => $runId,
            'backupId' => (string)($repair['backupId'] ?? ''),
            'configWritten' => !$configExists,
            'lockWritten' => true,
            'changes' => $repair['changes'] ?? [],
            'migrationsApplied' => $repair['migrationsApplied'] ?? [],
            'status' => 'success',
            'actorSnapshot' => [
                'userId' => $actor['id'],
                'username' => $actor['username'],
                'name' => $actor['name'],
                'role' => $actor['role'],
                'institutionId' => $actor['institutionId'],
                'branchId' => $actor['branchId'],
            ],
        ];
        $auditStmt = $pdo->prepare("INSERT INTO audit_logs (id, institutionId, branchId, actorUserId, actorUsername, actorRole, module, action, entityType, entityId, summary, detailsJson, ipAddress, userAgent, isPrivateRoot, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $auditStmt->execute([
            $auditId,
            $actor['institutionId'] ?: 'inst_default',
            $actor['branchId'] ?: null,
            $actor['id'],
            $actor['username'],
            $actor['role'],
            'deployment',
            'installation_repaired',
            'deployment',
            'setup_repair',
            'Existing database safely repaired by applying additive migrations and missing schema fixes while preserving customer data, configuration and uploads.',
            json_encode($auditDetails, JSON_UNESCAPED_UNICODE),
            $clientIp,
            function_exists('getClientUserAgent') ? getClientUserAgent() : null,
            (strtolower($actor['username']) === 'root' || in_array(strtolower($roleRaw), ['root', 'super_admin'], true)) ? 1 : 0,
            date('c'),
        ]);
    } catch (Throwable $ignored) {}

    $postState = setupDetectionState(null, ['setupMode' => true]);
    $postPublic = setupPublicState($postState, 0);
    $addedT = (array)($repair['changes']['addedTables'] ?? []);
    $addedC = (array)($repair['changes']['addedColumns'] ?? []);
    $boundDefaultHost = (string)($repair['changes']['defaultTenantHost'] ?? '');
    setup_action_json([
        'success' => true,
        'message' => 'Existing database safely repaired. Added ' . count($addedT) . ' missing table(s) and ' . count($addedC) . ' missing column(s); applied ' . count((array)($repair['migrationsApplied'] ?? [])) . ' migration(s).' . ($boundDefaultHost !== '' ? ' Bound default tenant host to ' . $boundDefaultHost . '.' : '') . ' Existing customer data, configuration and uploads were preserved. Verified pre-repair backup: ' . (string)($repair['backupId'] ?? ''),
        'backupId' => (string)($repair['backupId'] ?? ''),
        'changes' => $repair['changes'] ?? [],
        'migrationsApplied' => $repair['migrationsApplied'] ?? [],
        'tablesVerified' => (int)($repair['tablesVerified'] ?? 0),
        'state' => $postPublic,
        'redirectUrl' => './',
        'deploymentUrl' => './#deployment',
    ], 200);
}

// Permanent Lockdown Check unless explicitly forced or not yet installed.
// Forcing the wizard against an already-installed system requires a platform administrator.
$force = isset($_GET['force']) && $_GET['force'] === '1';
$installed = setup_is_installed();
$setupRootUser = null;
if ($installed && $force) {
    $setupRootUser = setup_require_root_or_deny(true);
}
if (!$force && $installed) {
    header("Location: ./");
    exit;
}
$ecosystemMode = $installed && $force && is_array($setupRootUser);
// Multi-signal installation-state detection. Existing, incomplete, ambiguous or
// recovery states are surfaced for administrator review and never installed over.
$setupPreState = setupDetectionState(null, ['setupMode' => true]);
$setupPreStatePublic = setupPublicState($setupPreState, 0);
$setupBlocked = $installed || $setupPreState['state'] !== 'not_installed' || !empty($setupPreState['requiresAdminReview']) || !empty($setupPreState['staleLock']);

if (empty($_SESSION['setup_csrf_token'])) {
    $_SESSION['setup_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['setup_csrf_token'];

$requirements = buildSetupRequirements();
$allRequirementsPassed = true;
foreach ($requirements as $req) {
    if (!$req['pass']) {
        $allRequirementsPassed = false;
        break;
    }
}

$error = '';
$success = '';
$installSummary = null;

$dbDriver = strtolower(trim($_POST['db_driver'] ?? 'mysql'));
$dbHost = trim($_POST['db_host'] ?? '');
$dbPort = trim($_POST['db_port'] ?? '');
$dbName = trim($_POST['db_name'] ?? '');
$dbUser = trim($_POST['db_user'] ?? '');
$dbPass = (string)($_POST['db_pass'] ?? '');
$sqliteFileRaw = trim($_POST['sqlite_file'] ?? '');
$sqliteFileInput = setup_resolve_sqlite_path($sqliteFileRaw);

require_once __DIR__ . '/includes/provisioning.php';
$reservedDefaults = oxyfitReservedAccountDefaults();
// The two built-in accounts are auto-provisioned with permanent identities and one-time
// temporary passwords (operator-supplied via environment, otherwise randomly generated).
// They are delivered only through the one-time credentials download and must be changed
// at first sign-in. No account form fields are collected.
$rootName = $reservedDefaults['root']['name'];
$rootEmail = $reservedDefaults['root']['email'];
// A development password supplied through the environment would be refused at sign-in on any
// non-local host, so it is replaced by a generated one (delivered in the credentials download).
$setupEnvPass = static function (string $key): string {
    $v = (string)getEnvCredential($key);
    return ($v !== '' && !oxyfitIsKnownDevDefaultPassword($v)) ? $v : oxyfitGenerateInitialPassword();
};
// Platform ROOT is provisioned separately from the tenant installation: the installer is never
// asked for its password. It comes from the protected OXYFIT_ROOT_PASSWORD environment value or
// is generated, is delivered only through the one-time credentials download when generated, and
// must be changed at first sign-in either way.
$rootEnvPass = (string)getEnvCredential('OXYFIT_ROOT_PASSWORD');
$rootPassFromEnv = $rootEnvPass !== '' && !oxyfitIsKnownDevDefaultPassword($rootEnvPass);
$rootPass = $rootPassFromEnv ? $rootEnvPass : oxyfitGenerateInitialPassword();
unset($rootEnvPass);
$adminName = $reservedDefaults['admin']['name'];
$adminEmail = $reservedDefaults['admin']['email'];
$adminPass = $setupEnvPass('OXYFIT_ADMIN_PASSWORD');
// Administrator step: either the installer sets the administrator password now, or a one-time
// password is generated and delivered through the credentials download (changed at first sign-in).
$accountMode = (($_POST['account_mode'] ?? '') === 'set') ? 'set' : 'generate';
$postedAdminEmail = trim((string)($_POST['admin_email'] ?? ''));
$postedAdminPass = (string)($_POST['admin_password'] ?? '');
$postedAdminPass2 = (string)($_POST['admin_password_confirm'] ?? '');
// Organization step. Category defaults apply; modules can be refined later in Administration.
$orgName = trim((string)($_POST['org_name'] ?? ''));
$orgCode = '';
$businessCategory = 'gym_fitness';
$cronInterval = $_POST['cron_interval'] ?? '5';
$dbMode = strtolower(trim($_POST['db_mode'] ?? ''));
$overwriteDb = ($dbMode === 'fresh') || !empty($_POST['overwrite_db']);
$appTitle = trim((string)($_POST['app_title'] ?? ''));
$appSubtitle = trim((string)($_POST['app_subtitle'] ?? ''));
$appTimezone = trim((string)($_POST['app_timezone'] ?? ''));
$appBaseUrl = trim((string)($_POST['app_url'] ?? ''));
$isDemoSetup = filter_var($_POST['is_demo'] ?? false, FILTER_VALIDATE_BOOLEAN);
$demoImport = filter_var($_POST['demo_import'] ?? false, FILTER_VALIDATE_BOOLEAN);

// Domain validation helper for the required Application Base URL.
$setupDomainFile = is_file(__DIR__ . '/config/_domains.php') ? __DIR__ . '/config/_domains.php' : (is_file(__DIR__ . '/public/_domains.php') ? __DIR__ . '/public/_domains.php' : '');
if ($setupDomainFile !== '') { require_once $setupDomainFile; }
// Auto-detect the current installation origin for the initial field value; the
// submitted value is always validated independently below.
$detectedAppBaseUrl = function_exists('oxyfitDetectSetupBaseUrl') ? oxyfitDetectSetupBaseUrl() : '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && $appBaseUrl === '' && $detectedAppBaseUrl !== '') {
    $appBaseUrl = $detectedAppBaseUrl;
}
$appBaseUrlCheck = function_exists('oxyfitValidateSetupHost')
    ? oxyfitValidateSetupHost($appBaseUrl, $isDemoSetup)
    : ['valid' => false, 'host' => '', 'url' => '', 'error' => 'Domain validation is unavailable. Restore config/_domains.php and retry.'];
$showDemoOption = $isDemoSetup || empty($appBaseUrlCheck['valid']);

// Optional Branding step inputs (all skippable)
$brandingInputs = [
    'logo' => ['data' => (string)($_POST['brand_logo_data'] ?? ''), 'url' => trim((string)($_POST['brand_logo_url'] ?? ''))],
    'icon' => ['data' => (string)($_POST['brand_icon_data'] ?? ''), 'url' => trim((string)($_POST['brand_icon_url'] ?? ''))],
    'bg' => ['data' => (string)($_POST['brand_bg_data'] ?? ''), 'url' => trim((string)($_POST['brand_bg_url'] ?? ''))],
];

$errorStep = 6;
if ($orgName === '') $orgName = $appTitle !== '' ? $appTitle : 'OxyFit';
$accountError = '';
if ($accountMode === 'set') {
    require_once __DIR__ . '/includes/security_policy.php';
    if ($postedAdminEmail !== '' && !filter_var($postedAdminEmail, FILTER_VALIDATE_EMAIL)) {
        $accountError = 'Enter a valid email address for the administrator.';
    } elseif ($postedAdminPass === '') {
        $accountError = 'Enter a password for the administrator, or choose a generated one-time password.';
    } elseif (!hash_equals($postedAdminPass, $postedAdminPass2)) {
        $accountError = 'The administrator passwords do not match.';
    } else {
        $adminPolicy = validatePasswordAgainstPolicy($postedAdminPass, ['username' => 'admin', 'email' => $postedAdminEmail, 'policy' => oxyfitDefaultPasswordPolicy()]);
        if (empty($adminPolicy['valid'])) $accountError = 'Administrator password: ' . $adminPolicy['error'];
    }
    if ($accountError === '') {
        $adminPass = $postedAdminPass;
        if ($postedAdminEmail !== '') $adminEmail = $postedAdminEmail;
    }
}
if (hash_equals($rootPass, $adminPass)) {
    $rootPass = oxyfitGenerateInitialPassword();
    $rootPassFromEnv = false;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['setup_csrf_token'], $postedCsrf)) {
        $error = 'Security Token Mismatch. Please refresh the page and try again.';
        $errorStep = 1;
    } elseif (!$allRequirementsPassed) {
        $error = 'Environment prerequisite or directory permission checks failed. Please fix permissions before continuing.';
        $errorStep = 2;
    } elseif ($setupBlocked) {
        $error = $setupPreStatePublic['label'] . ': ' . $setupPreStatePublic['message'] . ' Fresh installation is blocked to protect existing or incomplete installations. Existing installations must be upgraded through the verified Deployment workflow, and review states need an administrator to resolve them first.';
        $errorStep = 3;
    } elseif ($dbDriver === 'sqlite' && $sqliteFileInput === null) {
        $error = 'SQLite database file must be a .sqlite file inside the application root directory.';
        $errorStep = 3;
    } elseif ($dbDriver === 'mysql' && (empty($dbHost) || empty($dbName) || empty($dbUser))) {
        $error = 'The database step requires DB Host, DB Name, and DB Username.';
        $errorStep = 3;
    } elseif (strlen($orgName) > 120 || ($appTitle !== '' && strlen($appTitle) > 120)) {
        $error = 'Organization name and application title must be 120 characters or fewer.';
        $errorStep = 4;
    } elseif ($appTimezone !== '' && !in_array($appTimezone, timezone_identifiers_list(), true)) {
        $error = 'Please choose a valid application timezone.';
        $errorStep = 4;
    } elseif (empty($appBaseUrlCheck['valid'])) {
        $error = (string)($appBaseUrlCheck['error'] ?: 'Application Base URL is required. Enter the production FQDN where this OxyFit installation will run.');
        if (stripos($error, 'Is this a demo?') === false) {
            $error .= ' If this is the demo workspace hosted at https://demo.oxyfit.app, tick "Is this a demo?".';
        }
        $errorStep = 4;
    } elseif ($accountError !== '') {
        $error = $accountError;
        $errorStep = 5;
    } else {
        $appBaseUrl = (string)$appBaseUrlCheck['url'];
        // Validate optional branding inputs up front (before touching the database).
        require_once __DIR__ . '/includes/functions.php';
        $brandingAssets = [];
        $brandingError = '';
        $brandingAllowedImageMimes = ['image/jpeg', 'image/png', 'image/webp'];
        foreach ($brandingInputs as $bSlot => $bVal) {
            $bData = $bVal['data'];
            $bUrl = $bVal['url'];
            if ($bData !== '') {
                if (preg_match('/^https?:\/\//i', trim($bData))) {
                    $brandingError = 'Branding images must be uploaded as files, not remote URLs.';
                    break;
                }
                $bChk = validateUploadedFileData($bData, 5242880, $brandingAllowedImageMimes);
                if (empty($bChk['valid'])) {
                    $brandingError = 'Branding image (' . $bSlot . '): ' . ($bChk['error'] ?? 'Invalid image file.');
                    break;
                }
                if (!preg_match('/^data:([a-zA-Z0-9\/+.-]+);base64,(.+)$/s', $bData, $bm)) {
                    $brandingError = 'Branding image (' . $bSlot . ') has an invalid format.';
                    break;
                }
                $bExt = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][strtolower($bm[1])] ?? '';
                if ($bExt === '') {
                    $brandingError = 'Branding image (' . $bSlot . ') must be PNG, JPG or WebP.';
                    break;
                }
                $bDecoded = base64_decode($bm[2], true);
                if ($bDecoded === false || $bDecoded === '') {
                    $brandingError = 'Branding image (' . $bSlot . ') could not be decoded.';
                    break;
                }
                $brandingAssets[$bSlot] = ['type' => 'data', 'bytes' => $bDecoded, 'ext' => $bExt];
            } elseif ($bUrl !== '') {
                $bSafe = sanitizeConfigUrl($bUrl);
                if ($bSafe === '') {
                    $brandingError = 'Branding URL (' . $bSlot . ') is not a valid URL or app path.';
                    break;
                }
                $brandingAssets[$bSlot] = ['type' => 'url', 'url' => $bSafe];
            }
        }
        if ($brandingError !== '') {
            $error = $brandingError;
            $errorStep = 4;
        } elseif (!($setupInstallLock = setup_acquire_install_lock())) {
            $error = 'Another installation request is already running for this application. Wait for it to finish, then reload this page.';
        } elseif (setup_is_installed()) {
            $error = 'OxyFit has already been installed. Setup is closed; sign in to the portal instead.';
        } else {
        try {
            $dbPortValue = preg_replace('/[^0-9]/', '', $dbPort) ?: '3306';
            $pdo = null;

            if ($dbDriver === 'sqlite') {
                $pdo = new PDO('sqlite:' . $sqliteFileInput, null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
                ]);
                $pdo->exec('PRAGMA journal_mode = WAL;');
                $pdo->exec('PRAGMA foreign_keys = ON;');
                $dbHost = 'localhost';
                $dbName = basename($sqliteFileInput);
            } else {
                $dsnWithDb = "mysql:host={$dbHost};port={$dbPortValue};dbname={$dbName};charset=utf8mb4";
                $dsnNoDb = "mysql:host={$dbHost};port={$dbPortValue};charset=utf8mb4";
                $options = [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4"
                ];

                try {
                    $pdo = new PDO($dsnWithDb, $dbUser, $dbPass, $options);
                } catch (PDOException $ex) {
                    try {
                        $pdo = new PDO($dsnNoDb, $dbUser, $dbPass, $options);
                        $safeDbName = str_replace('`', '', $dbName);
                        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDbName}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");
                        $pdo->exec("USE `{$safeDbName}`;");
                    } catch (PDOException $ex2) {
                        throw new Exception("Could not connect to MySQL database: " . $ex2->getMessage());
                    }
                }
            }

            $test = $pdo->query("SELECT 1");
            if (!$test || $test->fetchColumn() != 1) {
                throw new Exception("Database connection verified, but test query failed.");
            }

            require_once __DIR__ . '/includes/provisioning.php';
            require_once __DIR__ . '/includes/migrations.php';
            require_once __DIR__ . '/includes/functions.php';

            // Never drop, reset, reseed or overwrite an existing database from setup.
            // Fresh installation is only permitted when every independent signal agrees
            // that no installation or database content exists.
            $targetState = setupDetectionState($pdo);
            $preAudit = inspectSchemaAgainstCodebase($pdo);
            $existingTableCount = 0;
            try {
                if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                    $existingTableCount = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchColumn();
                } else {
                    $existingTableCount = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
                }
            } catch (Throwable $countErr) {
                $existingTableCount = max($existingTableCount, (int)($preAudit['existingCount'] ?? 0));
            }
            $targetPublicState = setupPublicState($targetState, $existingTableCount);
            if ($existingTableCount > 0 || $targetState['state'] !== 'not_installed' || !empty($targetState['requiresAdminReview']) || $setupBlocked) {
                $blockedMsg = 'Existing database or installation content was detected. Fresh installation is blocked to protect customer data, credentials, uploads and records.';
                if (!empty($targetPublicState['scenario']['code']) && $targetPublicState['scenario']['code'] === 'REVIEW') {
                    $blockedMsg .= ' ' . $targetPublicState['scenario']['detail'];
                } elseif (in_array($targetPublicState['scenario']['code'] ?? '', ['B', 'C'], true)) {
                    $blockedMsg .= ' Use the verified Deployment upgrade workflow from the administrator portal instead.';
                }
                throw new Exception($blockedMsg);
            }
            // Existing installations are blocked above; this flag never triggers destructive SQL.
            if ($overwriteDb) {
                $overwriteDb = false;
            }

            // Create/verify all required codebase tables & columns on a verified-empty database.
            if ($dbDriver !== 'sqlite') {
                $schemaFile = __DIR__ . '/schema.sql';
                if (file_exists($schemaFile)) {
                    $schemaSql = preg_replace('/--.*$/m', '', file_get_contents($schemaFile) ?: '');
                    $statements = array_filter(array_map('trim', explode(';', $schemaSql)));
                    foreach ($statements as $stmtSql) {
                        if (!empty($stmtSql)) {
                            $pdo->exec($stmtSql);
                        }
                    }
                }
            }
            runDatabaseMigrations($pdo);
            // Bootstrap the versioned deployment migration registry idempotently.
            $setupCatalog = oxyfitDeploymentMigrationCatalog();
            $setupMigrations = oxyfitDeploymentRunMigrations($pdo, $setupCatalog, [
                'actor' => 'setup',
                'autoBootstrapRegistry' => true,
            ]);
            if (empty($setupMigrations['success'])) {
                throw new Exception('Installation registry initialization failed: ' . (string)($setupMigrations['error'] ?? 'unknown error'));
            }
            $postAudit = inspectSchemaAgainstCodebase($pdo);
            try {
                $setupReleaseMeta = oxyfitDeploymentReadReleaseMeta(__DIR__);
                if (!empty($setupReleaseMeta['appVersion'])) {
                    oxyfitDeploymentUpsertConfigValue($pdo, 'app_version_installed', (string)$setupReleaseMeta['appVersion']);
                }
                if (!empty($setupMigrations['schemaVersionAfter'])) {
                    oxyfitDeploymentUpsertConfigValue($pdo, 'schema_version', (string)$setupMigrations['schemaVersionAfter']);
                }
                oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_status', 'installed');
            } catch (Throwable $metaErr) {
                error_log('[Setup Deployment Meta] ' . $metaErr->getMessage());
            }

            // Persist optional first-run branding (logo, icon-only logo, login background)
            $brandingApplied = [];
            if (!empty($brandingAssets)) {
                $brandRelDir = 'uploads/branding';
                $brandAbsDir = __DIR__ . '/' . $brandRelDir;
                if (!is_dir($brandAbsDir) && !@mkdir($brandAbsDir, 0755, true) && !is_dir($brandAbsDir)) {
                    throw new Exception('Unable to create uploads/branding directory. Check /uploads permissions.');
                }
                $brandWrites = [];
                foreach ($brandingAssets as $bSlot => $bAsset) {
                    if ($bAsset['type'] === 'data') {
                        $bFile = sprintf('%s-%s-%s.%s', $bSlot, date('Ymd'), bin2hex(random_bytes(8)), $bAsset['ext']);
                        $bAbsFile = $brandAbsDir . '/' . $bFile;
                        if (@file_put_contents($bAbsFile, $bAsset['bytes']) === false) {
                            throw new Exception('Failed to save uploaded branding image (' . $bSlot . ').');
                        }
                        @chmod($bAbsFile, 0644);
                        $bPublic = $brandRelDir . '/' . $bFile;
                        if (sanitizeConfigUrl($bPublic) === '') {
                            @unlink($bAbsFile);
                            throw new Exception('Uploaded branding image path was rejected by validation.');
                        }
                    } else {
                        $bPublic = $bAsset['url'];
                    }
                    if ($bSlot === 'logo') {
                        $brandWrites['logoUrl'] = $bPublic;
                    } elseif ($bSlot === 'icon') {
                        $brandWrites['appIcon'] = $bPublic;
                        $brandWrites['faviconUrl'] = $bPublic;
                    } elseif ($bSlot === 'bg') {
                        $brandWrites['loginBackgroundUrl'] = $bPublic;
                    }
                }
                if (!empty($brandWrites)) {
                    $brandDriver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                    $brandSql = $brandDriver === 'mysql'
                        ? "REPLACE INTO config (`key`, `value`) VALUES (?, ?)"
                        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
                    $brandStmt = $pdo->prepare($brandSql);
                    foreach ($brandWrites as $bk => $bv) {
                        $brandStmt->execute([$bk, $bv]);
                        $brandingApplied[] = $bk;
                    }
                    // Keep institution fallback columns in sync for the default institution
                    try {
                        $instCols = ['logoUrl', 'appIcon', 'faviconUrl', 'loginBackgroundUrl'];
                        foreach (['logoUrl' => $brandWrites['logoUrl'] ?? null, 'appIcon' => $brandWrites['appIcon'] ?? null, 'faviconUrl' => $brandWrites['faviconUrl'] ?? null, 'loginBackgroundUrl' => $brandWrites['loginBackgroundUrl'] ?? null] as $ic => $iv) {
                            if ($iv !== null) {
                                $pdo->prepare("UPDATE institutions SET {$ic} = ? WHERE id = 'inst_default'")->execute([$iv]);
                            }
                        }
                    } catch (Throwable $ignored) {}
                }
            }

            // Auto-provision both built-in accounts with permanent identities and temporary
            // passwords that must be changed at first sign-in. Customer installs never use
            // localhost dev passwords.
            ensureReservedAccounts($pdo, [
                'rootPassword' => $rootPass,
                'rootName' => $rootName,
                'rootEmail' => $rootEmail,
                'adminPassword' => $adminPass,
                'adminName' => $adminName,
                'adminEmail' => $adminEmail,
                'forceReset' => true,
                'requireChange' => $accountMode !== 'set',
                'requireRootChange' => true,
                'customerInstall' => true,
            ]);

            // Apply organisation identity + business category (modules, terminology, fees)
            require_once __DIR__ . '/includes/business_categories.php';
            $businessCategory = normalizeBusinessCategoryId($businessCategory);
            $catDef = getBusinessCategoryDefinition($businessCategory);
            try {
                if ($orgName !== '') {
                    $pdo->prepare("UPDATE institutions SET name = ?, appTitle = COALESCE(NULLIF(appTitle, ''), ?), updatedAt = ? WHERE id = 'inst_default'")
                        ->execute([$orgName, $orgName, date('c')]);
                    $cfgUpsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                        ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
                        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
                    $pdo->prepare($cfgUpsert)->execute(['appTitle', $orgName]);
                }
                if ($orgCode !== '') {
                    $pdo->prepare("UPDATE institutions SET code = ? WHERE id = 'inst_default'")->execute([$orgCode]);
                }
                // Application configuration step: title, subtitle, timezone and required production FQDN.
                $cfgUpsertApp = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
                    : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
                $appCfgStmt = $pdo->prepare($cfgUpsertApp);
                if ($appTitle !== '') {
                    $pdo->prepare("UPDATE institutions SET appTitle = ?, updatedAt = ? WHERE id = 'inst_default'")->execute([$appTitle, date('c')]);
                    $appCfgStmt->execute(['appTitle', $appTitle]);
                }
                if ($appSubtitle !== '') {
                    $pdo->prepare("UPDATE institutions SET appSubtitle = ? WHERE id = 'inst_default'")->execute([$appSubtitle]);
                    $appCfgStmt->execute(['appSubtitle', $appSubtitle]);
                }
                if ($appTimezone !== '' && in_array($appTimezone, timezone_identifiers_list(), true)) {
                    $pdo->prepare("UPDATE institutions SET timezone = ? WHERE id = 'inst_default'")->execute([$appTimezone]);
                }
                if ($appBaseUrl !== '') {
                    $appCfgStmt->execute(['appBaseUrl', rtrim($appBaseUrl, '/')]);
                }
                // Member / invoice / staff IDs should carry the customer's prefix, not the vendor's.
                $currentIdCfg = getEcosystemIdConfig($pdo);
                $prefixIsVendorDefault = strtoupper((string)($currentIdCfg['orgPrefix'] ?? '')) === strtoupper((string)(getDefaultEcosystemIdConfig()['orgPrefix'] ?? ''));
                $noMembersYet = (int)$pdo->query("SELECT COUNT(*) FROM students")->fetchColumn() === 0;
                if ($prefixIsVendorDefault && $noMembersYet && ($orgCode !== '' || $orgName !== '')) {
                    $prefixSource = $orgCode;
                    if ($prefixSource === '') {
                        $words = preg_split('/[^A-Za-z0-9]+/', $orgName, -1, PREG_SPLIT_NO_EMPTY);
                        $prefixSource = count($words) > 1 ? implode('', array_map(fn($w) => $w[0], $words)) : ($words[0] ?? '');
                    }
                    $prefix = substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $prefixSource)), 0, 6);
                    if (strlen($prefix) >= 2) {
                        saveEcosystemIdConfig($pdo, ['orgPrefix' => $prefix]);
                    }
                }
                // Module selection is no longer part of setup; use the category defaults.
                // Belt exams and admission intake are exclusive to Karate / Martial Arts.
                $selectedModules = array_values(array_unique(getDefaultModulesForCategory($businessCategory)));
                $catApplied = applyBusinessCategoryToInstitution($pdo, 'inst_default', $businessCategory, ['modules' => $selectedModules]);
                $selectedModules = $catApplied['enabledModules'] ?? $selectedModules;
                $admissionsOn = !empty($catApplied['newAdmissionEnabled']);
                $examsOn = !empty($catApplied['beltExamEnabled']);
                $pdo->prepare("UPDATE institutions SET enabledModulesJson = ?, beltExamEnabled = ?, updatedAt = ? WHERE id = 'inst_default'")
                    ->execute([json_encode($selectedModules, JSON_UNESCAPED_UNICODE), $examsOn ? 1 : 0, date('c')]);
                $cfgUpsertMod = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
                    : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
                $modCfgStmt = $pdo->prepare($cfgUpsertMod);
                $modCfgStmt->execute(['enabledModules', json_encode($selectedModules, JSON_UNESCAPED_UNICODE)]);
                $modCfgStmt->execute(['newAdmissionEnabled', $admissionsOn ? 'true' : 'false']);
                $modCfgStmt->execute(['new_admission_active', $admissionsOn ? '1' : '0']);
                $modCfgStmt->execute(['beltExamEnabled', $examsOn ? 'true' : 'false']);
                $modCfgStmt->execute(['belt_exam_active', $examsOn ? '1' : '0']);
            } catch (Throwable $catEx) {
                error_log('[Setup Category] ' . $catEx->getMessage());
            }

            // Bind the default organisation to the explicit Application Base URL supplied
            // during setup so the fresh deployment works immediately on its own hostname.
            // demo.oxyfit.app is only persisted when the administrator explicitly ticked
            // "Is this a demo?" and supplied exactly https://demo.oxyfit.app.
            try {
                oxyfitPersistDefaultTenantHost($pdo, '', $appBaseUrl, $isDemoSetup);
            } catch (Throwable $hostEx) {
                error_log('[Setup Host Binding] ' . $hostEx->getMessage());
            }

            // Post-install credential verification: prove the temporary passwords actually work now
            $credChecks = [];
            foreach ([
                ['root', 'root', $rootPass],
                ['admin', 'admin', $adminPass]
            ] as $chk) {
                $chkStmt = $pdo->prepare("SELECT password, status FROM users WHERE LOWER(username) = ? LIMIT 1");
                $chkStmt->execute([$chk[1]]);
                $chkRow = $chkStmt->fetch(PDO::FETCH_ASSOC);
                $credChecks[$chk[1]] = [
                    'found' => (bool)$chkRow,
                    'status' => $chkRow['status'] ?? '',
                    'passwordMatches' => !empty($chkRow) && password_verify($chk[2], $chkRow['password'] ?? ''),
                    'active' => in_array($chkRow['status'] ?? '', ['active', ''], true)
                ];
            }
            foreach ($credChecks as $credName => $credRes) {
                if (!$credRes['found'] || !$credRes['passwordMatches'] || !$credRes['active']) {
                    throw new Exception("Verification failed for reserved '{$credName}' account after install — credentials were not written correctly. Re-run this step or contact support before launching.");
                }
            }

            // Ensure directories exist cleanly
            foreach ([__DIR__ . '/config', __DIR__ . '/uploads', __DIR__ . '/backups'] as $ensureDir) {
                if (!is_dir($ensureDir)) {
                    @mkdir($ensureDir, 0755, true);
                }
            }

            $appDbAccount = ['ok' => false, 'created' => false, 'reason' => 'SQLite needs no database account.'];
            if ($dbDriver === 'mysql') {
                require_once __DIR__ . '/includes/db_accounts.php';
                $appDbAccount = oxyfitProvisionAppDbUser($pdo, ['host' => $dbHost, 'port' => $dbPortValue, 'name' => $dbName]);
                if (!empty($appDbAccount['ok'])) {
                    $dbUser = (string)$appDbAccount['username'];
                    $dbPass = (string)$appDbAccount['password'];
                }
            }

            $sqliteExport = ($sqliteFileInput === __DIR__ . '/oxyfit_manager.sqlite')
                ? "__DIR__ . '/../oxyfit_manager.sqlite'"
                : var_export($sqliteFileInput, true);
            $configContent = "<?php\n" .
                "// OxyFit - Production Database Configuration\n\n" .
                "define('DB_DRIVER', getenv('DB_DRIVER') ?: " . var_export($dbDriver, true) . ");\n" .
                "define('DB_HOST', getenv('DB_HOST') ?: " . var_export($dbHost ?: '127.0.0.1', true) . ");\n" .
                "define('DB_PORT', getenv('DB_PORT') ?: " . var_export($dbPortValue, true) . ");\n" .
                "define('DB_NAME', getenv('DB_NAME') ?: " . var_export($dbName ?: 'oxyfit_manager', true) . ");\n" .
                "define('DB_USER', getenv('DB_USER') ?: " . var_export($dbUser ?: 'root', true) . ");\n" .
                "define('DB_PASS', getenv('DB_PASS') ?: " . var_export($dbPass, true) . ");\n" .
                "define('DB_CHARSET', 'utf8mb4');\n\n" .
                "define('SQLITE_FILE', getenv('SQLITE_FILE') ?: {$sqliteExport});\n" .
                "define('JSON_DB_FILE', getenv('JSON_DB_FILE') ?: (__DIR__ . '/../db.json'));\n";

            if (@file_put_contents($configFile, $configContent) === false) {
                throw new Exception("Database initialized, but unable to write config/database.php. Check /config directory permissions.");
            }
            @chmod($configFile, 0640);
            if (@file_put_contents($lockFile, "INSTALLED_ON=" . date('c')) === false) {
                throw new Exception("Database initialized, but unable to write config/installed.lock. Check /config directory permissions before launching.");
            }
            @chmod($lockFile, 0640);

            // Post-install site and cron URLs always use the required production FQDN.
            $siteBase = rtrim($appBaseUrl, '/');
            $cronCliPath = realpath(__DIR__ . '/api/cron.php') ?: (__DIR__ . '/api/cron.php');

            $installSummary = [
                'installedAt' => date('c'),
                'appUrl' => $siteBase,
                'database' => [
                    'driver' => $dbDriver,
                    'host' => $dbHost,
                    'port' => $dbPortValue,
                    'name' => $dbName,
                    'username' => $dbDriver === 'sqlite' ? 'sqlite_local' : $dbUser,
                    'password' => $dbDriver === 'sqlite' ? '' : $dbPass,
                    'sqliteFile' => $dbDriver === 'sqlite' ? $sqliteFileInput : '',
                    'mode' => 'Verified Fresh Install (empty database)',
                    'tablesVerified' => $postAudit['existingCount'],
                    'repairedTables' => $preAudit['missingTables'],
                    'repairedColumns' => $preAudit['missingColumns'],
                    'dedicatedAccount' => !empty($appDbAccount['created']),
                    'accountNote' => !empty($appDbAccount['created']) ? 'Dedicated application account limited to this database; the account typed into the installer is not stored.' : (string)($appDbAccount['reason'] ?? '')
                ],
                'rootAccount' => [
                    'username' => $reservedDefaults['root']['username'],
                    'name' => $rootName,
                    'email' => $rootEmail,
                    'password' => $rootPassFromEnv ? '' : $rootPass,
                    'passwordSetByInstaller' => false,
                    'passwordFromEnvironment' => $rootPassFromEnv
                ],
                'defaultAdminAccount' => [
                    'username' => $reservedDefaults['admin']['username'],
                    'name' => $adminName,
                    'email' => $adminEmail,
                    'password' => $accountMode === 'set' ? '' : $adminPass,
                    'passwordSetByInstaller' => $accountMode === 'set'
                ],
                'credentialsVerified' => true,
                'brandingApplied' => $brandingApplied
            ];

            // Generate a persistent cron secret for URL-based cron runners (shared hosting / cPanel).
            // Stored encrypted at rest (same envelope as SMTP/OAuth/payment secrets).
            $cronSecret = '';
            try {
                require_once __DIR__ . '/includes/functions.php';
                $cronSecret = function_exists('oxyfitGetCronSecret') ? oxyfitGetCronSecret($pdo) : '';
                if ($cronSecret === '') {
                    $cronSecret = bin2hex(random_bytes(24));
                    if (function_exists('oxyfitStoreCronSecret')) {
                        oxyfitStoreCronSecret($pdo, $cronSecret);
                    } else {
                        $cronStmt = $pdo->prepare("INSERT INTO config (`key`, `value`) VALUES ('cron_secret', ?)");
                        $cronStmt->execute([$cronSecret]);
                    }
                } elseif (function_exists('oxyfitStoreCronSecret') && function_exists('isEncryptedSecret')) {
                    // Upgrade legacy plaintext cron secrets on successful install completion.
                    $rawRow = (string)$pdo->query("SELECT `value` FROM config WHERE `key` = 'cron_secret' LIMIT 1")->fetchColumn();
                    if ($rawRow !== '' && !isEncryptedSecret($rawRow)) {
                        oxyfitStoreCronSecret($pdo, $cronSecret);
                    }
                }
            } catch (Throwable $t) {
                $cronSecret = '';
            }
            $intervalMins = preg_replace('/[^0-9]/', '', (string)$cronInterval) ?: '5';
            $installSummary['cron'] = [
                'intervalMinutes' => $intervalMins,
                'schedule' => '*/' . $intervalMins . ' * * * *',
                'phpBinary' => PHP_BINARY ?: 'php',
                'scriptPath' => $cronCliPath,
                'command' => escapeshellarg(PHP_BINARY ?: 'php') . ' ' . escapeshellarg($cronCliPath),
                'url' => $siteBase . '/api/cron.php',
                'secret' => $cronSecret
            ];

            // Optional demo dataset import (clearly marked, removable later).
            $demoSummary = ['imported' => false, 'requested' => $demoImport, 'message' => 'Skipped during setup.', 'total' => 0];
            if ($demoImport) {
                try {
                    require_once __DIR__ . '/includes/demo_data.php';
                    $demoRes = oxyfitDemoImport($pdo, 'inst_default', 'setup', 'setup', false, 'import');
                    $demoSummary = [
                        'imported' => !empty($demoRes['success']),
                        'requested' => true,
                        'message' => $demoRes['message'] ?? ($demoRes['error'] ?? 'Demo import completed.'),
                        'total' => (int)($demoRes['total'] ?? 0)
                    ];
                } catch (Throwable $demoEx) {
                    $demoSummary = ['imported' => false, 'requested' => true, 'message' => 'Demo import failed: ' . $demoEx->getMessage(), 'total' => 0];
                }
            }
            $installSummary['demoData'] = $demoSummary;
            $installSummary['modules'] = [
                'admissions' => $admissionsOn,
                'exams' => $examsOn
            ];
            $installSummary['application'] = [
                'title' => $appTitle !== '' ? $appTitle : ($orgName !== '' ? $orgName : 'OxyFit'),
                'subtitle' => $appSubtitle,
                'timezone' => $appTimezone !== '' ? $appTimezone : date_default_timezone_get(),
                'url' => $siteBase
            ];

            // Deliver full credentials only through a one-time, session-backed download.
            // The rendered page never embeds passwords or secrets in HTML/JS.
            session_regenerate_id(true);
            $_SESSION['setup_csrf_token'] = bin2hex(random_bytes(32));
            $csrfToken = $_SESSION['setup_csrf_token'];
            $_SESSION['setup_backup_payload'] = $installSummary;
            $_SESSION['setup_backup_expires'] = time() + 900;

            $displaySummary = $installSummary;
            $displaySummary['database']['password'] = $installSummary['database']['password'] !== '' ? '••••••••' : '';
            $displaySummary['rootAccount']['password'] = '••••••••';
            $displaySummary['defaultAdminAccount']['password'] = '••••••••';
            $displaySummary['cron']['secret'] = $installSummary['cron']['secret'] !== '' ? '••••••••' : '';
            $installSummary = $displaySummary;

            $installSummary['verification'] = setup_build_verification($pdo, $postAudit, $setupMigrations, $credChecks, $orgName, $appTimezone, $siteBase, $configFile, $lockFile);

            $success = "Installation Completed! Database verified ({$postAudit['existingCount']} tables ready) and both built-in administrator accounts were provisioned and verified." . ($isDemoSetup ? ' Explicit demo installation confirmed for https://demo.oxyfit.app.' : '') . ($demoImport ? ' ' . $demoSummary['message'] : '');
        } catch (Throwable $t) {
            $error = "Installation Error: " . $t->getMessage();
        }
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-50">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $ecosystemMode ? 'Ecosystem Console' : 'First-Run Setup' ?> • OxyFit</title>
  <link rel="icon" type="image/png" href="assets/oxyfit-icon.png" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" rel="stylesheet" />
  <link rel="stylesheet" href="styles.css" />
  <link rel="stylesheet" href="assets/vendor/tailwind-public.css" />
  <style>
    .setup-timeline { list-style: none; margin: 0; padding: 0; position: relative; }
    .setup-timeline::before { content: ""; position: absolute; left: 19px; top: 18px; bottom: 18px; width: 2px; background: #E2E8F0; z-index: 0; }
    .setup-step { position: relative; z-index: 1; background: #fff; border: 1px solid #E2E8F0; border-radius: 10px; transition: border-color .15s ease, box-shadow .15s ease; }
    .setup-step[data-state="active"] { border-color: #FECACA; box-shadow: 0 8px 24px rgba(218, 9, 45, .08); }
    .setup-step[data-state="completed"] { background: #F8FAFC; }
    .setup-step-head { width: 100%; display: flex; align-items: center; gap: 12px; text-align: left; padding: 12px; border-radius: 10px; cursor: pointer; background: transparent; }
    .setup-step-head:focus-visible { outline: 2px solid #DA092D; outline-offset: 2px; }
    .setup-step-badge { width: 32px; height: 32px; border-radius: 10px; font-size: 11px; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .setup-step-label { min-width: 0; flex: 1 1 0%; }
    .setup-step-heading { display: flex; flex-direction: column; gap: 2px; }
    .setup-step-title { font-size: 13px; font-weight: 700; line-height: 1.25; }
    .setup-step-sub { font-size: 11px; color: #64748B; line-height: 1.3; }
    .setup-step-chevron { font-size: 20px; color: #94A3B8; transition: transform .18s ease; flex-shrink: 0; }
    .setup-step-panel { padding: 0 14px 16px; }
    .setup-step[data-state="future"] .setup-step-head { opacity: .88; }
    .setup-step[data-state="future"] .setup-step-head:hover { opacity: 1; }
    .eco-panel[hidden] { display: none !important; }
    .setup-panel[hidden], #btn-submit[hidden], #setup-next[hidden] { display: none !important; }
    [id^="summary-"] { min-width: 0; overflow-wrap: anywhere; }
    [id^="summary-"] + *, .flex > span + [id^="summary-"] { flex: 1 1 auto; }
    .setup-wiz-steps { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 6px; }
    .setup-wiz-step { width: 100%; display: flex; flex-direction: column; align-items: center; gap: 6px; padding: 8px 4px; border-radius: 10px; border: 1px solid #E2E8F0; background: #fff; color: #64748B; font-size: 11px; font-weight: 600; cursor: pointer; min-height: 44px; }
    .setup-wiz-step:focus-visible { outline: 2px solid #DA092D; outline-offset: 2px; }
    .setup-wiz-num { width: 24px; height: 24px; border-radius: 999px; display: inline-flex; align-items: center; justify-content: center; background: #F1F5F9; color: #475569; font-size: 11px; font-weight: 700; }
    .setup-wiz-step[aria-current="step"] { border-color: #FECACA; color: #0F172A; box-shadow: 0 6px 18px rgba(218, 9, 45, .08); }
    .setup-wiz-step[aria-current="step"] .setup-wiz-num { background: #DA092D; color: #fff; }
    .setup-wiz-step[data-done="1"] .setup-wiz-num { background: #059669; color: #fff; }
    .setup-wiz-step[disabled] { cursor: not-allowed; opacity: .6; }
    @media (max-width: 640px) { .setup-wiz-name { display: none; } .setup-wiz-step[aria-current="step"] .setup-wiz-name { display: inline; } }
  </style>
</head>
<body class="bg-slate-50 text-slate-900 font-sans antialiased min-h-screen flex flex-col justify-between p-3 sm:p-4 md:p-8 overflow-x-hidden">

  <?php
  // Full catalogue of valid timezones for the Application Configuration step.
  require_once __DIR__ . '/includes/business_categories.php';
  $setupCats = getBusinessCategoryCatalog();
  $selectedCat = normalizeBusinessCategoryId($businessCategory ?: 'gym_fitness');
  $selectedTz = ($appTimezone !== '' && in_array($appTimezone, timezone_identifiers_list(), true))
      ? $appTimezone
      : 'Asia/Kolkata';
  require_once __DIR__ . '/includes/security_policy.php';
  $setupPolicy = oxyfitDefaultPasswordPolicy();
  $setupPolicyHint = 'at least ' . (int)$setupPolicy['minLength'] . ' characters (' . (int)$setupPolicy['rootMinLength'] . ' for the platform administrator)'
      . (!empty($setupPolicy['requireUpper']) ? ', an upper-case letter' : '') . (!empty($setupPolicy['requireLower']) ? ', a lower-case letter' : '')
      . (!empty($setupPolicy['requireDigit']) ? ', a number' : '') . (!empty($setupPolicy['requireSpecial']) ? ', a symbol' : '') . '.';
  ?>

  <header class="max-w-5xl mx-auto w-full flex items-center justify-between py-4 border-b border-slate-200 mb-6">
    <div class="flex items-center gap-3">
      <div class="w-11 h-11 rounded-[12px] bg-white p-1.5 shadow-sm border border-slate-200 flex items-center justify-center">
        <img src="assets/oxyfit-logo.png" alt="OxyFit Logo" class="max-w-full max-h-full object-contain" />
      </div>
      <div>
        <h1 class="font-bold text-lg text-slate-900 tracking-tight flex items-center gap-2">
          <span>OxyFit</span>
          <span class="text-[10px] font-semibold px-2 py-0.5 rounded-[12px] bg-red-50 text-red-600 border border-red-200"><?= $ecosystemMode ? 'Ecosystem Console' : 'First-Run Setup' ?></span>
        </h1>
        <p class="text-xs text-slate-500"><?= $ecosystemMode ? 'Installed ecosystem maintenance for repair, clean reset and verified release deployment' : 'First-time installation for an empty database, with safe existing-database repair that preserves all data' ?></p>
      </div>
    </div>
    <div class="hidden sm:flex items-center gap-2 text-xs font-medium text-slate-600 bg-white px-3 py-1.5 rounded-[10px] border border-slate-200 shadow-sm">
      <span class="material-symbols-outlined text-emerald-600 text-sm">verified_user</span>
      <span><?= $ecosystemMode ? 'Administrator Session Verified' : 'Secure First-Run Installer' ?></span>
    </div>
  </header>

  <main class="max-w-5xl mx-auto w-full bg-white rounded-[12px] border border-slate-200 shadow-lg overflow-hidden my-auto">

    <?php if ($ecosystemMode): ?>
      <div class="bg-slate-100/80 border-b border-slate-200 p-3 sm:p-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div class="flex items-center gap-2 text-xs font-bold text-slate-800">
            <span class="material-symbols-outlined text-red-600 text-base">hub</span>
            <span id="wizard-progress-label">Installed ecosystem console</span>
          </div>
          <div class="flex items-center gap-2 text-[11px] text-slate-500">
            <span>Signed in as <strong class="text-slate-700"><?= htmlspecialchars((string)($setupRootUser['username'] ?? 'root')) ?></strong></span>
            <a href="./" class="px-2.5 py-1 rounded-[10px] bg-white border border-slate-200 font-semibold text-slate-700 hover:bg-slate-50">Open portal</a>
          </div>
        </div>
        <p class="text-[11px] text-slate-500 mt-1">Repair/update preserves customer data, protected configuration, secrets and uploads. Clean reset is destructive and always creates and verifies a pre-reset backup first.</p>
      </div>
    <?php elseif ($success && $installSummary): ?>
      <div class="bg-emerald-50/70 border-b border-emerald-200 p-4 sm:p-5">
        <div class="flex items-center gap-2 font-bold text-emerald-900 text-xs">
          <span class="material-symbols-outlined text-emerald-600">task_alt</span>
          <span>Installation Complete</span>
        </div>
      </div>
    <?php else: ?>
      <div class="bg-slate-100/80 border-b border-slate-200 p-3 sm:p-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-[11px]">
          <span class="font-semibold text-slate-600">First-time installation only — empty databases are provisioned; existing data is never overwritten.</span>
          <span class="text-slate-500">Existing database? Use <strong>Safe Repair</strong> (preserves all data).</span>
        </div>
      </div>
    <?php endif; ?>

    <div class="p-4 sm:p-6 md:p-8">

      <?php if ($ecosystemMode): ?>
        <?php
        $ecoUploads = [];
        $ecoStorageReady = false;
        try {
            $ecoStorage = oxyfitDeploymentEnsureStorage(['root' => __DIR__]);
            $ecoStorageReady = !empty($ecoStorage['ok']);
            if ($ecoStorageReady) $ecoUploads = oxyfitDeploymentListUploads(['root' => __DIR__]);
        } catch (Throwable $ecoErr) {
            $ecoStorageReady = false;
            $ecoUploads = [];
        }
        $ecoState = $setupPreStatePublic;
        ?>
        <div class="space-y-5" id="ecosystem-console" data-csrf="<?= htmlspecialchars($csrfToken) ?>">
          <div class="p-4 sm:p-5 rounded-[10px] border border-slate-200 bg-slate-50 space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
              <div>
                <h2 class="text-base font-bold text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-red-600 text-xl">hub</span>
                  <span>Installed Ecosystem Console</span>
                </h2>
                <p class="text-xs text-slate-500 mt-1">Choose the safe repair/update workflow, deploy a verified release package, or perform a destructive clean reset with verified pre-reset backup.</p>
              </div>
              <a href="./" class="shrink-0 text-xs font-semibold text-red-600 hover:text-red-700 inline-flex items-center gap-1">
                <span class="material-symbols-outlined text-sm">arrow_back</span>
                <span>Back to portal</span>
              </a>
            </div>
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-2 text-xs">
              <div class="p-3 rounded-[10px] bg-white border border-slate-200">
                <div class="text-[10px] font-semibold text-slate-400 uppercase tracking-wider">Installation state</div>
                <div id="eco-install-state" class="font-bold text-slate-900 mt-1"><?= htmlspecialchars((string)($ecoState['label'] ?? $ecoState['state'] ?? 'Unknown')) ?></div>
              </div>
              <div class="p-3 rounded-[10px] bg-white border border-slate-200">
                <div class="text-[10px] font-semibold text-slate-400 uppercase tracking-wider">Current version</div>
                <div id="eco-current-version" class="font-bold text-slate-900 mt-1"><?= htmlspecialchars(($ecoState['versions']['appVersion'] ?? '') !== '' ? 'v' . $ecoState['versions']['appVersion'] : '—') ?></div>
              </div>
              <div class="p-3 rounded-[10px] bg-white border border-slate-200">
                <div class="text-[10px] font-semibold text-slate-400 uppercase tracking-wider">Schema version</div>
                <div id="eco-schema-version" class="font-bold text-slate-900 mt-1"><?= htmlspecialchars(($ecoState['versions']['schemaVersion'] ?? '') !== '' ? $ecoState['versions']['schemaVersion'] : 'Not recorded') ?></div>
              </div>
              <div class="p-3 rounded-[10px] bg-white border border-slate-200">
                <div class="text-[10px] font-semibold text-slate-400 uppercase tracking-wider">Deployment storage</div>
                <div id="eco-storage-note" class="font-bold <?= $ecoStorageReady ? 'text-emerald-700' : 'text-amber-700' ?> mt-1"><?= $ecoStorageReady ? 'Protected storage ready' : 'Needs administrator review' ?></div>
              </div>
            </div>
            <div id="eco-state-banner" class="p-3.5 rounded-[10px] border text-xs <?= !empty($ecoState['requiresAdminReview']) ? 'border-red-200 bg-red-50 text-red-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900' ?>">
              <strong class="block text-sm mb-0.5"><?= htmlspecialchars((string)($ecoState['label'] ?? 'Installation state')) ?></strong>
              <span id="eco-state-message"><?= htmlspecialchars((string)($ecoState['message'] ?? '')) ?></span>
            </div>
          </div>

          <ol class="setup-timeline space-y-3" id="ecosystem-timeline" aria-label="Ecosystem maintenance workflow">
            <li class="setup-step" data-eco-step="0" data-state="active">
              <button type="button" id="eco-tab-0" class="setup-step-head" aria-expanded="true" aria-controls="eco-panel-0" onclick="ecoGoTab(0)">
                <span class="setup-step-badge bg-red-600 text-white shadow-sm">1</span>
                <span class="setup-step-label"><span class="setup-step-heading"><span class="setup-step-title text-slate-900">Verify installation &amp; create verified backup</span><span class="setup-step-sub">Health checks, schema gaps and protected backups</span></span></span>
                <span class="material-symbols-outlined setup-step-chevron rotate-180" aria-hidden="true">expand_more</span>
              </button>
              <div id="eco-panel-0" role="region" aria-labelledby="eco-tab-0" class="eco-panel setup-step-panel space-y-3">
                <div id="eco-checks-list" class="grid grid-cols-1 md:grid-cols-2 gap-2 text-xs">
                  <?php foreach ((array)($ecoState['checks'] ?? []) as $chk): ?>
                    <div class="flex items-start gap-2 p-2.5 rounded-[10px] border <?= !empty($chk['ok']) ? 'border-emerald-200 bg-emerald-50/60' : 'border-amber-200 bg-amber-50/60' ?>">
                      <span class="material-symbols-outlined text-[16px] <?= !empty($chk['ok']) ? 'text-emerald-600' : 'text-amber-600' ?>"><?= !empty($chk['ok']) ? 'check_circle' : 'warning' ?></span>
                      <div class="min-w-0"><strong class="block text-slate-900"><?= htmlspecialchars((string)($chk['label'] ?? $chk['id'] ?? '')) ?></strong><span class="text-slate-600"><?= htmlspecialchars((string)($chk['detail'] ?? '')) ?></span></div>
                    </div>
                  <?php endforeach; ?>
                </div>
                <div class="rounded-[10px] border border-slate-200 overflow-hidden">
                  <div class="px-3 py-2 bg-slate-50 text-[11px] font-bold text-slate-700">Pending database migrations</div>
                  <div id="eco-pending-list" class="divide-y divide-slate-100 text-xs">
                    <?php if (empty($ecoState['pendingMigrations'])): ?>
                      <div class="px-3 py-2.5 text-slate-400">No pending migrations. Current database schema matches the release catalog.</div>
                    <?php else: ?>
                      <?php foreach ((array)$ecoState['pendingMigrations'] as $pm): ?>
                        <div class="px-3 py-2 flex items-center justify-between gap-2"><span class="font-mono text-[11px] text-slate-800"><?= htmlspecialchars((string)($pm['id'] ?? '')) ?></span><span class="text-[11px] text-slate-500"><?= htmlspecialchars((string)($pm['description'] ?? '')) ?></span></div>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="flex flex-col sm:flex-row sm:items-end gap-2 text-xs">
                  <div class="flex-1">
                    <label for="eco-backup-password" class="block text-xs font-semibold text-slate-700 mb-1">Administrator password (step-up)</label>
                    <input type="password" id="eco-backup-password" autocomplete="current-password" placeholder="Re-enter your administrator password" class="w-full font-mono" />
                  </div>
                  <div class="flex items-center gap-2">
                    <button type="button" onclick="ecoRefreshStatus()" class="px-3.5 py-2 bg-white hover:bg-slate-50 border border-slate-300 text-slate-700 font-semibold text-xs rounded-[10px] inline-flex items-center gap-1.5">
                      <span class="material-symbols-outlined text-sm">refresh</span><span>Refresh Status</span>
                    </button>
                    <button type="button" onclick="ecoCreateBackup()" class="px-3.5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[10px] inline-flex items-center gap-1.5">
                      <span class="material-symbols-outlined text-sm">backup</span><span>Create Verified Backup</span>
                    </button>
                  </div>
                </div>
                <div id="eco-backup-result" class="hidden p-3 rounded-[10px] text-xs border"></div>
                <div class="space-y-2">
                  <div class="flex items-center justify-between gap-2">
                    <div class="text-[11px] font-bold text-slate-700">Verified backups</div>
                    <span class="text-[10px] text-slate-400">Protected outside webroot · explicit restore requires exact phrase + step-up</span>
                  </div>
                  <div id="eco-backups-list" class="space-y-2 text-xs"><div class="text-slate-400">Loading verified backups…</div></div>
                </div>
              </div>
            </li>

            <li class="setup-step" data-eco-step="1" data-state="future">
              <button type="button" id="eco-tab-1" class="setup-step-head" aria-expanded="false" aria-controls="eco-panel-1" onclick="ecoGoTab(1)">
                <span class="setup-step-badge bg-slate-200 text-slate-600">2</span>
                <span class="setup-step-label"><span class="setup-step-heading"><span class="setup-step-title text-slate-900">Overwrite Repair &amp; Update</span><span class="setup-step-sub">Non-destructive code, schema, table and database repair (preserves data)</span></span></span>
                <span class="material-symbols-outlined setup-step-chevron" aria-hidden="true">expand_more</span>
              </button>
              <div id="eco-panel-1" role="region" aria-labelledby="eco-tab-1" class="eco-panel setup-step-panel space-y-3" hidden>
                <div class="p-3.5 rounded-[10px] bg-blue-50 border border-blue-200 text-[11px] text-blue-900 space-y-1">
                  <p class="font-bold">Safe update and repair behavior</p>
                  <p>Creates and independently verifies a pre-repair backup first, snapshots current release files, applies new database migrations and schema/table/column gap synchronization, and can optionally overwrite application code from a validated release package. Protected configuration, secrets, uploads, backups and customer data are always preserved. No tables are dropped.</p>
                </div>
                <form id="eco-repair-form" onsubmit="return ecoRunRepair(event)" class="space-y-3 text-xs" autocomplete="off">
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                      <label for="repair-upload-id" class="block text-xs font-semibold text-slate-700 mb-1">Optional release package (code update)</label>
                      <select id="repair-upload-id" name="repair_upload_id" class="w-full">
                        <option value="">— Repair code, schema and database only (no package) —</option>
                        <?php foreach ($ecoUploads as $u): ?>
                          <option value="<?= htmlspecialchars((string)($u['uploadId'] ?? '')) ?>"><?= htmlspecialchars((string)($u['originalName'] ?? 'release.zip')) ?><?= !empty($u['version']) ? ' · v' . htmlspecialchars((string)$u['version']) : '' ?></option>
                        <?php endforeach; ?>
                      </select>
                      <p class="text-[11px] text-slate-500 mt-1">Uploaded packages are validated before staging; protected paths cannot be overwritten.</p>
                    </div>
                    <div>
                      <label for="eco-repair-password" class="block text-xs font-semibold text-slate-700 mb-1">Administrator password (step-up) <span class="text-red-600">*</span></label>
                      <input type="password" id="eco-repair-password" autocomplete="current-password" placeholder="Re-enter your administrator password" class="w-full font-mono" />
                    </div>
                  </div>
                  <label class="flex items-start gap-2 p-3 rounded-[10px] bg-amber-50 border border-amber-200 cursor-pointer">
                    <input type="checkbox" id="eco-repair-auth" class="mt-0.5 text-red-600" />
                    <span class="text-amber-950">I am an authorised platform administrator and explicitly authorise this overwrite repair/update. I understand existing customer data is preserved, a verified pre-repair backup is created first, and schema migrations will be applied.</span>
                  </label>
                  <div>
                    <label for="eco-repair-phrase" class="block text-xs font-semibold text-slate-700 mb-1">Type <span class="font-mono text-red-600">REPAIR AND UPDATE</span> to confirm <span class="text-red-600">*</span></label>
                    <input type="text" id="eco-repair-phrase" autocomplete="off" placeholder="REPAIR AND UPDATE" class="w-full font-mono" />
                  </div>
                  <button type="submit" id="eco-repair-submit" class="px-4 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[10px] shadow-sm inline-flex items-center gap-2 disabled:opacity-60">
                    <span class="material-symbols-outlined text-sm">build</span><span>Run Overwrite Repair &amp; Update</span>
                  </button>
                </form>
                <div id="eco-repair-result" class="hidden p-3.5 rounded-[10px] text-xs border"></div>
              </div>
            </li>

            <li class="setup-step" data-eco-step="2" data-state="future">
              <button type="button" id="eco-tab-2" class="setup-step-head" aria-expanded="false" aria-controls="eco-panel-2" onclick="ecoGoTab(2)">
                <span class="setup-step-badge bg-slate-200 text-slate-600">3</span>
                <span class="setup-step-label"><span class="setup-step-heading"><span class="setup-step-title text-slate-900">Release Package Deployment</span><span class="setup-step-sub">Upload validated ZIP, preview changes, deploy with backup and rollback</span></span></span>
                <span class="material-symbols-outlined setup-step-chevron" aria-hidden="true">expand_more</span>
              </button>
              <div id="eco-panel-2" role="region" aria-labelledby="eco-tab-2" class="eco-panel setup-step-panel space-y-3" hidden>
                <div class="p-3.5 rounded-[10px] bg-slate-50 border border-slate-200 text-[11px] text-slate-600">
                  Packages are stored outside the webroot and scanned for unsafe paths, executables, protected files, version metadata and runtime compatibility before any change. Deploying creates a verified backup and previous-release snapshot; failed health checks restore previous code automatically. Database restore is never automatic and requires explicit approval.
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                  <div class="p-3.5 rounded-[10px] border border-slate-200 space-y-2">
                    <div class="font-bold text-slate-800">Upload release ZIP</div>
                    <input type="file" id="eco-release-file" accept=".zip,application/zip" class="w-full text-[11px]" />
                    <label for="eco-release-password" class="block text-xs font-semibold text-slate-700">Administrator password (step-up)</label>
                    <input type="password" id="eco-release-password" autocomplete="current-password" placeholder="Re-enter your administrator password" class="w-full font-mono" />
                    <button type="button" onclick="ecoUploadRelease()" id="eco-upload-btn" class="px-4 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-[10px] inline-flex items-center gap-2 disabled:opacity-60">
                      <span class="material-symbols-outlined text-sm">upload</span><span>Upload &amp; Validate Package</span>
                    </button>
                    <div id="eco-upload-note" class="text-[10px] text-slate-400">Max upload limit is shown after status refresh.</div>
                  </div>
                  <div class="p-3.5 rounded-[10px] border border-slate-200 space-y-2">
                    <div class="font-bold text-slate-800">Preview &amp; deploy</div>
                    <div id="eco-preview" class="text-[11px] text-slate-500">Upload or select a validated package to preview changes.</div>
                    <div class="flex flex-wrap items-center gap-2">
                      <button type="button" id="eco-deploy-btn" onclick="ecoDeploySelected()" class="hidden px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[10px] inline-flex items-center gap-2 disabled:opacity-60">
                        <span class="material-symbols-outlined text-sm">rocket_launch</span><span>Deploy Selected Package</span>
                      </button>
                    </div>
                    <div id="eco-deploy-result" class="hidden p-3 rounded-[10px] text-[11px] border"></div>
                  </div>
                </div>
                <div class="space-y-2">
                  <div class="text-[11px] font-bold text-slate-700">Uploaded release packages</div>
                  <div id="eco-uploads-list" class="space-y-2 text-xs"><div class="text-slate-400">Loading uploaded packages…</div></div>
                </div>
                <div class="space-y-2">
                  <div class="text-[11px] font-bold text-slate-700">Previous release snapshots</div>
                  <div id="eco-releases-list" class="space-y-2 text-xs"><div class="text-slate-400">Loading release snapshots…</div></div>
                </div>
              </div>
            </li>

            <li class="setup-step" data-eco-step="3" data-state="future">
              <button type="button" id="eco-tab-3" class="setup-step-head" aria-expanded="false" aria-controls="eco-panel-3" onclick="ecoGoTab(3)">
                <span class="setup-step-badge bg-slate-200 text-slate-600">4</span>
                <span class="setup-step-label"><span class="setup-step-heading"><span class="setup-step-title text-slate-900">Clean Reset (Destructive)</span><span class="setup-step-sub">Drop and rebuild all database tables after a verified pre-reset backup</span></span></span>
                <span class="material-symbols-outlined setup-step-chevron" aria-hidden="true">expand_more</span>
              </button>
              <div id="eco-panel-3" role="region" aria-labelledby="eco-tab-3" class="eco-panel setup-step-panel space-y-3" hidden>
                <div class="p-3.5 rounded-[10px] bg-red-50 border border-red-200 text-[11px] text-red-900 space-y-1">
                  <p class="font-bold">Explicit destructive confirmation required — this cannot be undone without restoring the verified backup</p>
                  <p>This permanently deletes all customers, members, staff, fees, attendance, application records, config rows and other tenant data by dropping database tables and rebuilding a clean schema. Protected configuration files, secrets and uploads remain untouched. A verified pre-reset backup is created first, and your session is signed out on completion.</p>
                </div>
                <form id="eco-reset-form" onsubmit="return ecoRunReset(event)" class="space-y-3 text-xs" autocomplete="off">
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                      <label for="reset-org-name" class="block text-xs font-semibold text-slate-700 mb-1">Organisation name</label>
                      <input type="text" id="reset-org-name" name="reset_org_name" placeholder="OxyFit" class="w-full" />
                    </div>
                    <div>
                      <label for="reset-org-code" class="block text-xs font-semibold text-slate-700 mb-1">Organisation code</label>
                      <input type="text" id="reset-org-code" name="reset_org_code" placeholder="OXYFIT" class="w-full font-mono uppercase" />
                    </div>
                    <div>
                      <label for="reset-app-title" class="block text-xs font-semibold text-slate-700 mb-1">Application title</label>
                      <input type="text" id="reset-app-title" name="reset_app_title" placeholder="Defaults to organisation name" class="w-full" />
                    </div>
                    <div>
                      <label for="reset-business-category" class="block text-xs font-semibold text-slate-700 mb-1">Business category</label>
                      <select id="reset-business-category" name="reset_business_category" class="w-full" onchange="ecoResetCategoryChanged()">
                        <?php foreach ($setupCats as $cid => $cdef): ?>
                          <option value="<?= htmlspecialchars($cid) ?>"<?= $cid === $selectedCat ? ' selected' : '' ?>><?= htmlspecialchars($cdef['name']) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="md:col-span-2">
                      <label for="reset-app-url" class="block text-xs font-semibold text-slate-700 mb-1">Application Base URL</label>
                      <input type="url" id="reset-app-url" name="reset_app_url" value="" placeholder="<?= htmlspecialchars($detectedAppBaseUrl ?: 'https://app.yourcompany.com') ?>" class="w-full font-mono" />
                      <p class="text-[11px] text-slate-500 mt-1">Leave blank to preserve the currently configured base URL. Production FQDN validation applies; public tenant subdomains under <span class="font-mono">https://&lt;subdomain&gt;.oxyfit.app</span> (HTTPS only) are accepted; localhost, IPs, apex/nested and reserved hosts are rejected.</p>
                      <label class="mt-2 inline-flex items-start gap-2 p-2.5 rounded-[10px] bg-amber-50 border border-amber-200 cursor-pointer">
                        <input type="checkbox" id="reset-is-demo" name="reset_is_demo" value="1" class="mt-0.5 text-red-600" onchange="ecoResetDemoToggle()" />
                        <span class="text-amber-950"><strong>Is this a demo?</strong> Tick only for https://demo.oxyfit.app (locks the URL to exactly that address).</span>
                      </label>
                    </div>
                  </div>
                  <div class="grid grid-cols-1 md:grid-cols-2 gap-3 p-3.5 rounded-[10px] bg-slate-50 border border-slate-200">
                    <div class="md:col-span-2 text-[11px] font-bold text-slate-700 uppercase tracking-wider">Re-provision built-in accounts (names and usernames are permanent; ROOT always receives a new one-time password; a blank administrator password is generated)</div>
                    <div class="md:col-span-2 p-2.5 rounded-[10px] bg-white border border-slate-200 text-slate-600">
                      Platform administrator: <strong class="font-mono">root</strong> (name <strong>ROOT</strong>) · Administrator: <strong class="font-mono">admin</strong> (name <strong>Administrator</strong>)
                    </div>
                    <div>
                      <label for="reset-root-email" class="block text-xs font-semibold text-slate-700 mb-1">Platform administrator email</label>
                      <input type="email" id="reset-root-email" name="reset_root_email" placeholder="Optional" class="w-full" />
                    </div>
                    <div>
                      <label for="reset-admin-email" class="block text-xs font-semibold text-slate-700 mb-1">Administrator email</label>
                      <input type="email" id="reset-admin-email" name="reset_admin_email" placeholder="admin@oxyfit.org" class="w-full" />
                    </div>
                    <div>
                      <label for="reset-admin-pass" class="block text-xs font-semibold text-slate-700 mb-1">Administrator password</label>
                      <input type="password" id="reset-admin-pass" name="reset_admin_pass" autocomplete="new-password" placeholder="Blank = random temporary password · min 8 characters" class="w-full font-mono" />
                    </div>
                    <div id="reset-martial-modules" class="md:col-span-2 flex flex-wrap items-center gap-4"<?= oxyfitIsMartialArtsCategory($selectedCat) ? '' : ' style="display:none"' ?>>
                      <label class="inline-flex items-center gap-2"><input type="checkbox" id="reset-module-admissions" value="admissions"<?= oxyfitIsMartialArtsCategory($selectedCat) ? ' checked' : '' ?> class="text-red-600" /> <span>Admissions module</span></label>
                      <label class="inline-flex items-center gap-2"><input type="checkbox" id="reset-module-exams" value="exams" class="text-red-600" /> <span>Belt Exams module</span></label>
                      <span class="text-[11px] text-slate-500 w-full">Admissions and belt exams are exclusive to Karate / Martial Arts academies.</span>
                    </div>
                  </div>
                  <div class="space-y-2 p-3.5 rounded-[10px] bg-red-50/60 border border-red-200">
                    <label class="flex items-start gap-2 cursor-pointer">
                      <input type="checkbox" id="reset-acknowledge" class="mt-0.5 text-red-600" />
                      <span class="text-red-900"><strong>I understand this permanently deletes all tenant/business data.</strong> I have reviewed the warnings and understand the verified pre-reset backup must be restored explicitly if recovery is needed.</span>
                    </label>
                    <label class="flex items-start gap-2 cursor-pointer">
                      <input type="checkbox" id="reset-explicit-auth" class="mt-0.5 text-red-600" />
                      <span class="text-red-900">I am an authorised platform administrator and explicitly authorise this destructive clean reset.</span>
                    </label>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-1">
                      <div>
                        <label for="eco-reset-password" class="block text-xs font-semibold text-slate-700 mb-1">Administrator password (step-up) <span class="text-red-600">*</span></label>
                        <input type="password" id="eco-reset-password" autocomplete="current-password" placeholder="Re-enter your administrator password" class="w-full font-mono" />
                      </div>
                      <div>
                        <label for="eco-reset-phrase" class="block text-xs font-semibold text-slate-700 mb-1">Type <span class="font-mono text-red-600">CLEAN RESET ALL DATA</span> to confirm <span class="text-red-600">*</span></label>
                        <input type="text" id="eco-reset-phrase" autocomplete="off" placeholder="CLEAN RESET ALL DATA" class="w-full font-mono" />
                      </div>
                    </div>
                  </div>
                  <button type="submit" id="eco-reset-submit" class="px-4 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-[10px] shadow-sm inline-flex items-center gap-2 disabled:opacity-60">
                    <span class="material-symbols-outlined text-sm">delete_forever</span><span>Run Clean Reset (Destructive)</span>
                  </button>
                </form>
                <div id="eco-reset-result" class="hidden p-3.5 rounded-[10px] text-xs border"></div>
              </div>
            </li>
          </ol>

          <div class="p-4 rounded-[10px] border border-slate-200 bg-slate-50 space-y-2">
            <div class="flex items-center justify-between gap-2">
              <div class="text-xs font-bold text-slate-800">Deployment run history</div>
              <button type="button" onclick="ecoRefreshStatus()" class="text-[11px] font-semibold text-red-600 hover:text-red-700 inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">refresh</span><span>Refresh</span></button>
            </div>
            <div id="eco-runs-list" class="space-y-2 text-xs"><div class="text-slate-400">Loading deployment runs…</div></div>
          </div>
          <div class="p-4 rounded-[10px] border border-slate-200 bg-slate-50 space-y-2">
            <div class="text-xs font-bold text-slate-800">Sanitized deployment log</div>
            <div id="eco-logs-list" class="max-h-64 overflow-y-auto space-y-1 text-[11px] font-mono text-slate-600"><div class="text-slate-400">Loading sanitized logs…</div></div>
          </div>
        </div>
      <?php elseif ($error): ?>
        <div class="p-4 rounded-[12px] bg-red-50 border border-red-200 text-red-700 text-xs font-semibold flex items-start gap-3 mb-6">
          <span class="material-symbols-outlined text-red-600 text-lg">error</span>
          <div>
            <div class="font-bold">Installation could not complete</div>
            <div class="font-medium mt-0.5"><?= htmlspecialchars($error) ?></div>
            <div class="font-medium mt-1 text-red-600">Review the highlighted fields and submit again.</div>
          </div>
        </div>
      <?php endif; ?>

      <?php if ($ecosystemMode): ?>
      <?php elseif ($success && $installSummary): ?>
        <div class="p-6 rounded-[12px] bg-emerald-50 border border-emerald-200 text-emerald-950 space-y-5">
          <div class="text-center space-y-2">
            <div class="w-14 h-14 rounded-[12px] bg-emerald-600 text-white mx-auto flex items-center justify-center shadow">
              <span class="material-symbols-outlined text-2xl">check_circle</span>
            </div>
            <h2 class="text-xl font-bold text-emerald-900">Installation Complete</h2>
            <p class="text-xs text-emerald-800 font-medium"><?= htmlspecialchars($success) ?></p>
          </div>

          <?php if (!empty($installSummary['verification'])): ?>
          <div class="bg-white p-4 rounded-[12px] border border-emerald-200 text-xs">
            <div class="font-semibold text-slate-800 uppercase tracking-wider text-[11px] border-b border-slate-100 pb-1 mb-2">Verification</div>
            <ul class="grid grid-cols-1 sm:grid-cols-2 gap-2" id="setup-verification">
              <?php foreach ($installSummary['verification'] as $v): ?>
                <li class="flex items-start gap-2 p-2.5 rounded-[10px] border <?= !empty($v['ok']) ? 'border-emerald-200 bg-emerald-50/60' : 'border-red-200 bg-red-50' ?>" data-ok="<?= !empty($v['ok']) ? '1' : '0' ?>">
                  <span class="material-symbols-outlined text-[16px] <?= !empty($v['ok']) ? 'text-emerald-600' : 'text-red-600' ?>"><?= !empty($v['ok']) ? 'check_circle' : 'error' ?></span>
                  <span><strong class="block text-slate-900"><?= htmlspecialchars($v['label']) ?></strong><span class="text-slate-600"><?= htmlspecialchars($v['detail']) ?></span></span>
                </li>
              <?php endforeach; ?>
            </ul>
            <div class="mt-3"><a href="./" class="inline-flex items-center gap-1.5 px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-[12px]"><span class="material-symbols-outlined text-sm">login</span><span>Go to sign-in</span></a></div>
          </div>
          <?php endif; ?>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs bg-white p-4 rounded-[12px] border border-emerald-200">
            <div class="space-y-1.5">
              <div class="font-semibold text-slate-800 uppercase tracking-wider text-[11px] border-b border-slate-100 pb-1">Built-in Accounts (Auto-Provisioned)</div>
              <div>Platform administrator username: <strong class="font-mono text-red-600">root</strong> · name: <strong>ROOT</strong></div>
              <div>Platform administrator password: <strong class="font-mono text-red-600"><?= !empty($installSummary['rootAccount']['passwordFromEnvironment']) ? 'from OXYFIT_ROOT_PASSWORD' : htmlspecialchars($installSummary['rootAccount']['password']) ?></strong> <?php if (!empty($installSummary['credentialsVerified'])): ?><span class="text-emerald-700 font-bold inline-flex items-center gap-1 ml-1"><span class="material-symbols-outlined text-sm">verified</span>Verified</span><?php endif; ?></div>
              <div>Name: <strong><?= htmlspecialchars($installSummary['rootAccount']['name']) ?></strong></div>
              <div>Email: <strong class="font-mono"><?= $installSummary['rootAccount']['email'] !== '' ? htmlspecialchars($installSummary['rootAccount']['email']) : '<span class="text-slate-400">(none provided)</span>' ?></strong></div>
              <div class="pt-1 mt-2 border-t border-slate-100">Administrator username: <strong class="font-mono">admin</strong> · name: <strong>Administrator</strong></div>
              <div>Administrator password: <strong class="font-mono text-amber-600"><?= !empty($installSummary['defaultAdminAccount']['passwordSetByInstaller']) ? 'set during setup' : htmlspecialchars($installSummary['defaultAdminAccount']['password']) ?></strong> <?php if (!empty($installSummary['credentialsVerified'])): ?><span class="text-emerald-700 font-bold inline-flex items-center gap-1 ml-1"><span class="material-symbols-outlined text-sm">verified</span>Verified</span><?php endif; ?></div>
              <div class="text-[11px] text-slate-500 pt-1"><?php
                $rootFromEnv = !empty($installSummary['rootAccount']['passwordFromEnvironment']);
                $adminSet = !empty($installSummary['defaultAdminAccount']['passwordSetByInstaller']);
                if ($rootFromEnv && $adminSet) {
                    echo 'ROOT uses the password from the protected environment and you chose the administrator password; neither is shown or included in the backup file. ROOT must change its password at first sign-in.';
                } elseif ($adminSet) {
                    echo 'You chose the administrator password; it is not shown or included in the backup file. The platform ROOT one-time password is masked here: use <strong>Download Backup</strong> below to save it (available only in this browser session for 15 minutes). ROOT must change it at first sign-in.';
                } else {
                    echo 'One-time passwords are masked here. Use <strong>Download Backup</strong> below to save them (available only in this browser session for 15 minutes); they must be changed at first sign-in.';
                }
              ?></div>
            </div>
            <div class="space-y-1.5">
              <div class="font-semibold text-slate-800 uppercase tracking-wider text-[11px] border-b border-slate-100 pb-1">Installation Summary</div>
              <div>Application: <strong><?= htmlspecialchars($installSummary['application']['title'] ?? 'OxyFit') ?></strong></div>
              <div>Application Base URL: <strong class="font-mono"><?= htmlspecialchars($installSummary['application']['url'] ?? '') ?></strong><?= $isDemoSetup ? ' <span class="text-amber-700">(demo)</span>' : '' ?></div>
              <div>Database: <strong class="uppercase"><?= htmlspecialchars($installSummary['database']['driver']) ?></strong> — <strong class="font-mono"><?= htmlspecialchars($installSummary['database']['host']) ?> / <?= htmlspecialchars($installSummary['database']['name']) ?></strong></div>
              <div>Tables Verified: <strong><?= (int)$installSummary['database']['tablesVerified'] ?></strong> · Mode: <strong><?= htmlspecialchars($installSummary['database']['mode']) ?></strong></div>
              <div>Demo dataset: <strong><?= !empty($installSummary['demoData']['imported']) ? 'Imported (' . (int)$installSummary['demoData']['total'] . ' records)' : (!empty($installSummary['demoData']['requested']) ? htmlspecialchars($installSummary['demoData']['message']) : 'Skipped (optional)') ?></strong></div>
              <?php if (($installSummary['database']['driver'] ?? '') === 'mysql'): ?>
              <div id="setup-db-account">Application database account: <strong class="font-mono"><?= htmlspecialchars((string)$installSummary['database']['username']) ?></strong> — <?= htmlspecialchars((string)($installSummary['database']['accountNote'] ?? '')) ?></div>
              <?php endif; ?>
              <div class="text-[11px] text-slate-500 pt-1">Database username and password are included in the credentials backup file only.</div>
            </div>
          </div>

          <div class="p-4 bg-white rounded-[12px] border border-emerald-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
              <div class="text-xs font-bold text-slate-900">Download Credentials &amp; DB Backup File</div>
              <div class="text-[11px] text-slate-500">Save your built-in administrator logins and Database connection credentials locally before launching. Nothing plaintext is stored on the server.</div>
            </div>
            <div class="flex items-center gap-2 shrink-0 flex-wrap">
              <button type="button" onclick="downloadInstallBackup('txt')" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] inline-flex items-center gap-1.5">
                <span class="material-symbols-outlined text-sm">download</span>
                <span>Download .TXT Backup</span>
              </button>
              <button type="button" onclick="downloadInstallBackup('json')" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 font-semibold text-xs rounded-[12px] border border-slate-300 inline-flex items-center gap-1.5">
                <span class="material-symbols-outlined text-sm">data_object</span>
                <span>Download .JSON</span>
              </button>
            </div>
          </div>

          <div class="p-4 bg-white rounded-[12px] border border-slate-200 text-left space-y-3 text-xs">
            <div>
              <div class="font-semibold text-slate-800 uppercase tracking-wider text-[11px]">Optional Hosting Cron Sync (Every <?= htmlspecialchars($installSummary['cron']['intervalMinutes'] ?? $cronInterval) ?> Mins)</div>
              <p class="text-[11px] text-slate-500 mt-1">Pick the method your hosting panel supports. Never paste the schedule (<span class="font-mono">*/N * * * *</span>) into the Command field — cPanel/Webmin have separate schedule fields. When a field is split, copy each box separately. Hourly demo restoration runs on the same cron once enabled.</p>
            </div>
            <div class="space-y-2">
              <div>
                <div class="font-semibold text-slate-700 text-[11px]">Option A — PHP CLI (cPanel "Add Cron Job" / system crontab)</div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 mt-1">
                  <div>
                    <div class="text-[10px] text-slate-500 mb-0.5">Schedule field(s)</div>
                    <input type="text" readonly class="w-full font-mono text-[11px] bg-slate-900 text-emerald-400 border-slate-700" value="<?= htmlspecialchars($installSummary['cron']['schedule'] ?? '') ?>" onclick="this.select()" />
                  </div>
                  <div>
                    <div class="text-[10px] text-slate-500 mb-0.5">Command field (no redirection needed)</div>
                    <input type="text" readonly class="w-full font-mono text-[11px] bg-slate-900 text-emerald-400 border-slate-700" value="<?= htmlspecialchars($installSummary['cron']['command'] ?? '') ?>" onclick="this.select()" />
                  </div>
                </div>
              </div>
              <div>
                <div class="font-semibold text-slate-700 text-[11px]">Option B — URL Cron (shared hosting, no CLI required)</div>
                <div class="text-[10px] text-slate-500 mb-0.5 mt-1">Cron target URL</div>
                <input type="text" readonly class="w-full font-mono text-[11px] bg-slate-900 text-emerald-400 border-slate-700" value="<?= htmlspecialchars($installSummary['cron']['url'] ?? '') ?>" onclick="this.select()" />
                <div class="text-[10px] text-slate-500 mt-1">Send header <span class="font-mono">X-Cron-Secret: <?= htmlspecialchars($installSummary['cron']['secret'] ?? '') ?></span> with the request. Copy the exact secret value from your downloaded backup file — the secret is stored encrypted in the database and is never placed in the URL.</div>
              </div>
            </div>
          </div>

          <div class="p-4 bg-white rounded-[12px] border border-slate-200 text-[11px] text-slate-600">
            <strong class="text-slate-800">Post-install security:</strong> the installer is locked and redirects away from this page. Sign in with your administrator account, you will be asked to replace each temporary password at first sign-in, review <strong>System → Demo Data Management</strong> if you imported demo data, and keep the credentials backup in a safe place.
          </div>

          <div class="text-center pt-1">
            <a href="./" class="inline-flex items-center gap-2 px-7 py-3 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-[12px] shadow transition">
              <span>Launch OxyFit</span>
              <span class="material-symbols-outlined text-sm">arrow_forward</span>
            </a>
          </div>
        </div>
        <script>
          async function downloadInstallBackup(ext) {
            const format = ext === 'json' ? 'json' : 'txt';
            try {
              const body = new URLSearchParams();
              body.set('csrf_token', __OxyFit_SETUP_CSRF);
              body.set('format', format);
              const res = await fetch('setup?action=download_backup', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
              });
              if (!res.ok) {
                let message = 'Credentials backup is no longer available.';
                try {
                  const data = await res.json();
                  if (data && data.error) message = data.error;
                } catch (_) {}
                alert(message);
                return;
              }
              const blob = await res.blob();
              const url = URL.createObjectURL(blob);
              const a = document.createElement('a');
              a.href = url;
              a.download = 'oxyfit-manager-credentials-backup.' + format;
              document.body.appendChild(a);
              a.click();
              a.remove();
              setTimeout(() => URL.revokeObjectURL(url), 1000);
            } catch (err) {
              alert('Could not download the credentials backup. Please try again.');
            }
          }
        </script>
      <?php elseif ($setupBlocked): ?>
        <div class="p-5 rounded-[12px] bg-amber-50 border border-amber-200 space-y-4 text-xs">
          <div class="flex items-start gap-3">
            <span class="material-symbols-outlined text-amber-700 text-2xl">shield</span>
            <div>
              <div class="text-sm font-bold text-amber-950"><?= htmlspecialchars($setupPreStatePublic['label']) ?> — Fresh installation blocked</div>
              <p class="text-amber-800 mt-1"><?= htmlspecialchars($setupPreStatePublic['message']) ?></p>
              <p class="text-amber-800 mt-2">Scenario <?= htmlspecialchars($setupPreStatePublic['scenario']['code']) ?>: <strong><?= htmlspecialchars($setupPreStatePublic['scenario']['label']) ?></strong> — <?= htmlspecialchars($setupPreStatePublic['scenario']['detail']) ?></p>
            </div>
          </div>
          <div class="bg-white rounded-[12px] border border-amber-200 divide-y divide-amber-100">
            <?php foreach ($setupPreStatePublic['checks'] as $chk): ?>
              <div class="flex items-center justify-between gap-3 px-3 py-2">
                <div class="flex items-center gap-2">
                  <span class="material-symbols-outlined text-base <?= $chk['ok'] ? 'text-emerald-600' : 'text-amber-600' ?>"><?= $chk['ok'] ? 'check_circle' : 'warning' ?></span>
                  <span class="font-semibold text-slate-800"><?= htmlspecialchars($chk['label']) ?></span>
                </div>
                <span class="text-[11px] text-slate-600 text-right"><?= htmlspecialchars($chk['detail']) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="text-[11px] text-amber-900 bg-white p-3 rounded-[12px] border border-amber-200 space-y-1">
            <div class="font-bold">Required next step for administrator</div>
            <?php if ($installed): ?>
              <p>Sign in to the portal as a platform administrator and open <strong>Administration → Deployment</strong> to preview, back up and apply upgrades safely. Setup never overwrites an existing installation or its database.</p>
            <?php elseif (!empty($setupPreState['staleLock']) || ($setupPreStatePublic['state'] ?? '') === 'recovery_required'): ?>
              <p>An interrupted deployment may have left a protection lock. Review deployment logs and follow the recovery procedure before any further changes. Automatic fresh installation remains blocked.</p>
            <?php else: ?>
              <p>Verify that the correct database is configured and that the application files match the server. If this is an existing OxyFit database with missing tables or columns, use <strong>Safe Repair</strong> below (verified administrator credentials required) to add only what is missing while preserving all customer data. Ambiguous states require administrator review before a fresh install.</p>
            <?php endif; ?>
          </div>
          <?php
          $recoverConfigExists = is_file(__DIR__ . '/config/database.php') && filesize(__DIR__ . '/config/database.php') > 50;
          $recoverStateKey = (string)($setupPreStatePublic['state'] ?? '');
          $canRecoverExisting = !$installed && in_array($recoverStateKey, ['ambiguous', 'installation_incomplete'], true);
          ?>
          <?php if ($canRecoverExisting): ?>
          <div id="setup-recover-box" class="bg-white p-4 rounded-[12px] border border-slate-200 space-y-3">
            <div>
              <div class="text-sm font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-lg">link</span>
                <span>Recover &amp; link existing installation</span>
              </div>
              <p class="text-[11px] text-slate-600 mt-1">If this database already contains a complete OxyFit installation, verify an existing ROOT or administrator account to restore the protected config/lock files safely. No tables or records are created, dropped or modified.</p>
            </div>
            <form id="setup-recover-form" autocomplete="off" class="space-y-3">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
              <?php if ($recoverConfigExists): ?>
                <div class="p-2.5 rounded-[10px] bg-slate-50 border border-slate-200 text-[11px] text-slate-600">Existing <span class="font-mono">config/database.php</span> will be used as-is. Recovery will only verify the database and restore the missing installation lock.</div>
              <?php else: ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <label class="block text-[11px] font-semibold text-slate-700">Database driver
                    <select name="db_driver" id="recover-db-driver" class="w-full mt-1" onchange="setupRecoverToggleDriver()">
                      <option value="mysql">MySQL / MariaDB</option>
                      <option value="sqlite">SQLite</option>
                    </select>
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700" id="recover-sqlite-wrap" style="display:none">SQLite file path (inside app root)
                    <input type="text" name="sqlite_file" id="recover-sqlite-file" class="w-full font-mono mt-1" placeholder="oxyfit_manager.sqlite" />
                  </label>
                </div>
                <div id="recover-mysql-fields" class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <label class="block text-[11px] font-semibold text-slate-700">DB Host
                    <input type="text" name="db_host" class="w-full font-mono mt-1" placeholder="localhost" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700">DB Port
                    <input type="text" name="db_port" class="w-full font-mono mt-1" placeholder="3306" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700">DB Name
                    <input type="text" name="db_name" class="w-full font-mono mt-1" placeholder="oxyfit_manager" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700">DB Username
                    <input type="text" name="db_user" class="w-full font-mono mt-1" autocomplete="off" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700 sm:col-span-2">DB Password
                    <input type="password" name="db_pass" class="w-full font-mono mt-1" autocomplete="new-password" />
                  </label>
                </div>
              <?php endif; ?>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <label class="block text-[11px] font-semibold text-slate-700">Existing admin / ROOT username
                  <input type="text" name="recover_username" class="w-full font-mono mt-1" placeholder="root" autocomplete="username" required />
                </label>
                <label class="block text-[11px] font-semibold text-slate-700">Existing admin / ROOT password
                  <input type="password" name="recover_password" class="w-full font-mono mt-1" autocomplete="current-password" required />
                </label>
              </div>
              <button type="submit" id="setup-recover-submit" class="px-4 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-[10px] shadow-sm inline-flex items-center gap-2 disabled:opacity-60">
                <span class="material-symbols-outlined text-sm">verified_user</span>
                <span>Verify &amp; Recover Installation</span>
              </button>
              <div id="setup-recover-result" class="hidden p-3 rounded-[10px] text-xs border"></div>
            </form>
          </div>
          <script>
            function setupRecoverToggleDriver() {
              var driver = (document.getElementById('recover-db-driver') || {}).value || 'mysql';
              var mysqlWrap = document.getElementById('recover-mysql-fields');
              var sqliteWrap = document.getElementById('recover-sqlite-wrap');
              if (mysqlWrap) mysqlWrap.style.display = driver === 'mysql' ? '' : 'none';
              if (sqliteWrap) sqliteWrap.style.display = driver === 'sqlite' ? '' : 'none';
            }
            (function () {
              var form = document.getElementById('setup-recover-form');
              if (!form) return;
              form.addEventListener('submit', async function (ev) {
                ev.preventDefault();
                var btn = document.getElementById('setup-recover-submit');
                var box = document.getElementById('setup-recover-result');
                if (box) { box.className = 'hidden p-3 rounded-[10px] text-xs border'; box.textContent = ''; }
                if (btn) btn.disabled = true;
                try {
                  var fd = new FormData(form);
                  var res = await fetch('setup?action=recover_existing', { method: 'POST', credentials: 'same-origin', body: fd });
                  var data = await res.json().catch(function () { return { success: false, error: 'Unexpected server response.' }; });
                  if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Recovery failed.');
                  }
                  if (box) {
                    box.className = 'p-3 rounded-[10px] text-xs border border-emerald-200 bg-emerald-50 text-emerald-900';
                    box.innerHTML = '<strong class="block mb-1">Installation recovered</strong>' + (data.message || '') +
                      '<div class="mt-2"><a class="font-semibold underline" href="./">Open portal sign-in</a></div>';
                  }
                  setTimeout(function () { window.location.href = data.redirectUrl || './'; }, 1400);
                } catch (err) {
                  if (box) {
                    box.className = 'p-3 rounded-[10px] text-xs border border-red-200 bg-red-50 text-red-900';
                    box.textContent = err && err.message ? err.message : 'Recovery failed.';
                  }
                  if (btn) btn.disabled = false;
                }
              });
              setupRecoverToggleDriver();
            })();
          </script>
          <div id="setup-repair-box" class="bg-white p-4 rounded-[12px] border border-slate-200 space-y-3">
            <div>
              <div class="text-sm font-bold text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600 text-lg">build</span>
                <span>Safe Repair existing database (preserves all data)</span>
              </div>
              <p class="text-[11px] text-slate-600 mt-1">Use this when the database already contains OxyFit data but is missing tables or columns. Safe Repair verifies an existing ROOT or administrator account, creates and verifies a protected backup, applies additive migrations and adds only missing tables/columns. It never drops tables, resets records or overwrites uploads.</p>
            </div>
            <form id="setup-repair-form" autocomplete="off" class="space-y-3">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />
              <?php if ($recoverConfigExists): ?>
                <div class="p-2.5 rounded-[10px] bg-slate-50 border border-slate-200 text-[11px] text-slate-600">Existing <span class="font-mono">config/database.php</span> will be used as-is. Safe Repair never overwrites protected configuration or uploads.</div>
              <?php else: ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <label class="block text-[11px] font-semibold text-slate-700">Database driver
                    <select name="db_driver" id="repair-db-driver" class="w-full mt-1" onchange="setupRepairToggleDriver()">
                      <option value="mysql">MySQL / MariaDB</option>
                      <option value="sqlite">SQLite</option>
                    </select>
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700" id="repair-sqlite-wrap" style="display:none">SQLite file path (inside app root)
                    <input type="text" name="sqlite_file" class="w-full font-mono mt-1" placeholder="oxyfit_manager.sqlite" />
                  </label>
                </div>
                <div id="repair-mysql-fields" class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <label class="block text-[11px] font-semibold text-slate-700">DB Host
                    <input type="text" name="db_host" class="w-full font-mono mt-1" placeholder="localhost" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700">DB Port
                    <input type="text" name="db_port" class="w-full font-mono mt-1" placeholder="3306" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700">DB Name
                    <input type="text" name="db_name" class="w-full font-mono mt-1" placeholder="oxyfit_manager" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700">DB Username
                    <input type="text" name="db_user" class="w-full font-mono mt-1" autocomplete="off" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700 sm:col-span-2">DB Password
                    <input type="password" name="db_pass" class="w-full font-mono mt-1" autocomplete="new-password" />
                  </label>
                </div>
              <?php endif; ?>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <label class="block text-[11px] font-semibold text-slate-700">Existing admin / ROOT username
                  <input type="text" name="repair_username" class="w-full font-mono mt-1" placeholder="root" autocomplete="username" required />
                </label>
                <label class="block text-[11px] font-semibold text-slate-700">Existing admin / ROOT password
                  <input type="password" name="repair_password" class="w-full font-mono mt-1" autocomplete="current-password" required />
                </label>
              </div>
              <label class="flex items-start gap-2 p-2.5 rounded-[10px] bg-amber-50 border border-amber-200 text-[11px] text-amber-900 cursor-pointer">
                <input type="checkbox" name="repair_ack" value="1" id="setup-repair-ack" class="mt-0.5 text-red-600" required />
                <span>I authorise non-destructive Safe Repair. Existing customer data, configuration and uploads will be preserved; only missing schema objects will be added.</span>
              </label>
              <label class="block text-[11px] font-semibold text-slate-700">Type <span class="font-mono text-red-600">REPAIR DATABASE</span> to confirm
                <input type="text" name="confirm_phrase" id="setup-repair-phrase" class="w-full font-mono mt-1" placeholder="REPAIR DATABASE" autocomplete="off" required />
              </label>
              <button type="submit" id="setup-repair-submit" class="px-4 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-[10px] shadow-sm inline-flex items-center gap-2 disabled:opacity-60">
                <span class="material-symbols-outlined text-sm">build</span>
                <span>Run Safe Repair (Preserve Data)</span>
              </button>
              <div id="setup-repair-result" class="hidden p-3 rounded-[10px] text-xs border"></div>
            </form>
          </div>
          <script>
            function setupRepairToggleDriver() {
              var driver = (document.getElementById('repair-db-driver') || {}).value || 'mysql';
              var mysqlWrap = document.getElementById('repair-mysql-fields');
              var sqliteWrap = document.getElementById('repair-sqlite-wrap');
              if (mysqlWrap) mysqlWrap.style.display = driver === 'mysql' ? '' : 'none';
              if (sqliteWrap) sqliteWrap.style.display = driver === 'sqlite' ? '' : 'none';
            }
            (function () {
              var form = document.getElementById('setup-repair-form');
              if (!form) return;
              form.addEventListener('submit', async function (ev) {
                ev.preventDefault();
                var btn = document.getElementById('setup-repair-submit');
                var box = document.getElementById('setup-repair-result');
                if (box) { box.className = 'hidden p-3 rounded-[10px] text-xs border'; box.textContent = ''; }
                var phrase = String((document.getElementById('setup-repair-phrase') || {}).value || '').trim();
                var ack = !!(document.getElementById('setup-repair-ack') || {}).checked;
                if (!ack) {
                  if (box) { box.className = 'p-3 rounded-[10px] text-xs border border-red-200 bg-red-50 text-red-900'; box.textContent = 'Tick the authorisation checkbox before running Safe Repair.'; }
                  return;
                }
                if (phrase !== 'REPAIR DATABASE') {
                  if (box) { box.className = 'p-3 rounded-[10px] text-xs border border-red-200 bg-red-50 text-red-900'; box.textContent = 'Type REPAIR DATABASE exactly to confirm Safe Repair.'; }
                  return;
                }
                if (btn) btn.disabled = true;
                try {
                  var fd = new FormData(form);
                  var res = await fetch('setup?action=repair_existing', { method: 'POST', credentials: 'same-origin', body: fd });
                  var data = await res.json().catch(function () { return { success: false, error: 'Unexpected server response.' }; });
                  if (!res.ok || !data.success) {
                    throw new Error(data.error || 'Safe repair failed.');
                  }
                  if (box) {
                    box.className = 'p-3 rounded-[10px] text-xs border border-emerald-200 bg-emerald-50 text-emerald-900';
                    box.innerHTML = '<strong class="block mb-1">Database safely repaired</strong>' + (data.message || '') +
                      '<div class="mt-2"><a class="font-semibold underline" href="./">Open portal sign-in</a></div>';
                  }
                  setTimeout(function () { window.location.href = data.redirectUrl || './'; }, 1600);
                } catch (err) {
                  if (box) {
                    box.className = 'p-3 rounded-[10px] text-xs border border-red-200 bg-red-50 text-red-900';
                    box.textContent = err && err.message ? err.message : 'Safe repair failed.';
                  }
                  if (btn) btn.disabled = false;
                }
              });
              setupRepairToggleDriver();
            })();
          </script>
          <?php endif; ?>
        </div>
      <?php else: ?>

        <form method="POST" id="setup-form" autocomplete="off" novalidate data-initial-step="<?= (int)($error !== '' ? $errorStep : 1) ?>">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>" />

          <nav aria-label="Setup progress" class="mb-6">
            <ol class="setup-wiz-steps">
            <li><button type="button" class="setup-wiz-step" data-goto="1" aria-controls="setup-panel-1"><span class="setup-wiz-num">1</span><span class="setup-wiz-name">Welcome</span></button></li>
            <li><button type="button" class="setup-wiz-step" data-goto="2" aria-controls="setup-panel-2"><span class="setup-wiz-num">2</span><span class="setup-wiz-name">Environment</span></button></li>
            <li><button type="button" class="setup-wiz-step" data-goto="3" aria-controls="setup-panel-3"><span class="setup-wiz-num">3</span><span class="setup-wiz-name">Database</span></button></li>
            <li><button type="button" class="setup-wiz-step" data-goto="4" aria-controls="setup-panel-4"><span class="setup-wiz-num">4</span><span class="setup-wiz-name">Organization</span></button></li>
            <li><button type="button" class="setup-wiz-step" data-goto="5" aria-controls="setup-panel-5"><span class="setup-wiz-num">5</span><span class="setup-wiz-name">Administrator</span></button></li>
            <li><button type="button" class="setup-wiz-step" data-goto="6" aria-controls="setup-panel-6"><span class="setup-wiz-num">6</span><span class="setup-wiz-name">Verification</span></button></li>
            </ol>
          </nav>

          <div id="setup-step-error" class="hidden mb-4 p-3.5 rounded-[12px] bg-red-50 border border-red-200 text-red-800 text-xs font-semibold" role="alert" aria-live="assertive"></div>

          <!-- STEP 1: WELCOME -->
          <section class="setup-panel space-y-4" id="setup-panel-1" data-step="1" aria-labelledby="setup-panel-1-title">
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2" tabindex="-1" id="setup-panel-1-title">
                <span class="material-symbols-outlined text-red-600 text-xl">waving_hand</span>
                <span>Welcome to OxyFit</span>
              </h2>
              <p class="text-xs text-slate-500">This wizard installs OxyFit on an empty database in six short steps. Nothing is written until you confirm on the last step.</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs">
              <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200">
                <span class="material-symbols-outlined text-red-600 text-xl">checklist</span>
                <div class="font-bold text-slate-900 mt-1.5">What you need</div>
                <p class="text-slate-500 mt-1 text-[11px]">MySQL or MariaDB credentials (or use SQLite), your organization name and timezone, and the production address (FQDN) this installation will run on. Email (SMTP) is not needed now; configure it later in Administration.</p>
              </div>
              <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200">
                <span class="material-symbols-outlined text-red-600 text-xl">security</span>
                <div class="font-bold text-slate-900 mt-1.5">Built-in accounts</div>
                <p class="text-slate-500 mt-1 text-[11px]">The platform administrator (<code>root</code>) and administrator (<code>admin</code>) are created for you. Set their passwords in the Administrator step, or let setup generate one-time passwords that must be changed at first sign-in.</p>
              </div>
              <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200">
                <span class="material-symbols-outlined text-red-600 text-xl">lock</span>
                <div class="font-bold text-slate-900 mt-1.5">Safe by design</div>
                <p class="text-slate-500 mt-1 text-[11px]">Existing databases are never overwritten. After installation setup locks itself and only an authenticated platform administrator can reopen its maintenance console.</p>
              </div>
            </div>
            <div class="p-3.5 rounded-[12px] bg-blue-50 border border-blue-200 text-[11px] text-blue-900 font-medium">
              Already have OxyFit data in this database? Continue to the Database step: setup detects it and offers <strong>Safe Repair</strong> (adds only missing tables and columns after a verified backup) or <strong>Recover &amp; Link</strong> (restores missing configuration files) instead of installing over it.
            </div>
          </section>

          <!-- STEP 2: ENVIRONMENT -->
          <section class="setup-panel space-y-4" id="setup-panel-2" data-step="2" aria-labelledby="setup-panel-2-title" hidden>
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h2 class="text-base font-bold text-slate-900 flex items-center gap-2" tabindex="-1" id="setup-panel-2-title">
                  <span class="material-symbols-outlined text-red-600 text-xl">fact_check</span>
                  <span>Environment</span>
                </h2>
                <p class="text-xs text-slate-500">PHP version, extensions and writable folders. Every check must pass before continuing.</p>
              </div>
              <button type="button" onclick="attemptFixPermissions()" class="px-3.5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] inline-flex items-center gap-1.5 shrink-0">
                <span class="material-symbols-outlined text-sm">build</span>
                <span>Create &amp; Fix Permissions</span>
              </button>
            </div>
            <div id="requirements-list" class="space-y-2">
              <?php foreach ($requirements as $req): ?>
                <div class="flex items-center justify-between p-3 rounded-[12px] border <?= $req['pass'] ? 'bg-emerald-50/50 border-emerald-200' : 'bg-red-50/60 border-red-200' ?>">
                  <div class="flex items-center gap-2.5">
                    <span class="material-symbols-outlined text-base <?= $req['pass'] ? 'text-emerald-600' : 'text-red-600' ?>"><?= $req['pass'] ? 'check_circle' : 'cancel' ?></span>
                    <span class="text-xs font-semibold text-slate-800"><?= htmlspecialchars($req['name']) ?></span>
                  </div>
                  <span class="text-xs font-mono font-semibold px-2.5 py-1 rounded-[12px] <?= $req['pass'] ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800' ?>">
                    <?= htmlspecialchars($req['current']) ?>
                  </span>
                </div>
              <?php endforeach; ?>
            </div>
            <div id="perm-warning-banner" class="<?= $allRequirementsPassed ? 'hidden' : '' ?> p-3.5 rounded-[12px] bg-red-50 border border-red-200 text-red-800 text-xs font-semibold">
              One or more prerequisites or folder permissions failed. Click <strong>Create &amp; Fix Permissions</strong> or set <code>chmod 755</code> on your server folders, then refresh.
            </div>
          </section>

          <!-- STEP 3: DATABASE -->
          <section class="setup-panel space-y-4" id="setup-panel-3" data-step="3" aria-labelledby="setup-panel-3-title" hidden>
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2" tabindex="-1" id="setup-panel-3-title">
                <span class="material-symbols-outlined text-red-600 text-xl">database</span>
                <span>Database</span>
              </h2>
              <p class="text-xs text-slate-500">Choose MySQL/MariaDB or SQLite and test the connection. Installation only proceeds on a verified-empty database.</p>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
              <label class="flex items-center gap-2.5 p-3 bg-slate-50 border border-slate-200 rounded-[12px] cursor-pointer">
                <input type="radio" name="db_driver" value="mysql"<?= $dbDriver !== 'sqlite' ? ' checked' : '' ?> onchange="toggleDbDriverFields()" class="text-red-600" />
                <div><strong class="block text-slate-900">MySQL / MariaDB (Hosting Standard)</strong><span class="text-slate-500 text-[11px]">Host, Port, DB Name, Username &amp; Password</span></div>
              </label>
              <label class="flex items-center gap-2.5 p-3 bg-slate-50 border border-slate-200 rounded-[12px] cursor-pointer">
                <input type="radio" name="db_driver" value="sqlite"<?= $dbDriver === 'sqlite' ? ' checked' : '' ?> onchange="toggleDbDriverFields()" class="text-red-600" />
                <div><strong class="block text-slate-900">SQLite (Embedded Local File)</strong><span class="text-slate-500 text-[11px]">Single-file database inside the application directory</span></div>
              </label>
            </div>
            <div id="db-test-status" class="hidden p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2"></div>
            <div id="db-existing-options" class="hidden p-4 rounded-[12px] bg-amber-50 border border-amber-200 space-y-2.5 text-xs"></div>
            <div id="sqlite-fields-wrap" class="hidden">
              <label class="block text-xs font-semibold text-slate-700 mb-1">SQLite Database Path</label>
              <input type="text" name="sqlite_file" id="sqlite_file" value="<?= htmlspecialchars(__DIR__ . '/oxyfit_manager.sqlite') ?>" class="w-full font-mono" />
              <p class="text-[11px] text-slate-500 mt-1">Must be a <code>.sqlite</code> file directly inside the application root directory.</p>
            </div>
            <div id="mysql-fields-wrap" class="space-y-3.5">
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">DB Host <span class="text-red-600">*</span></label>
                  <input type="text" name="db_host" id="db_host" value="<?= htmlspecialchars($dbHost) ?>" autocomplete="off" placeholder="e.g. localhost or 127.0.0.1" class="w-full font-mono" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">DB Port</label>
                  <input type="text" name="db_port" id="db_port" value="<?= htmlspecialchars($dbPort) ?>" autocomplete="off" placeholder="3306" class="w-full font-mono" />
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-700 mb-1">DB Name <span class="text-red-600">*</span></label>
                <input type="text" name="db_name" id="db_name" value="<?= htmlspecialchars($dbName) ?>" autocomplete="off" placeholder="Enter target database name" class="w-full font-mono" />
              </div>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">DB Username <span class="text-red-600">*</span></label>
                  <input type="text" name="db_user" id="db_user" value="<?= htmlspecialchars($dbUser) ?>" autocomplete="new-password" placeholder="Enter database user" class="w-full font-mono" />
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-700 mb-1">DB Password</label>
                  <input type="password" name="db_pass" id="db_pass" value="" autocomplete="new-password" placeholder="Enter database password" class="w-full font-mono" />
                </div>
              </div>
            </div>
            <div class="pt-1">
              <button type="button" onclick="testDbConnection()" id="btn-test-db" class="px-4 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] shadow-sm transition inline-flex items-center gap-2">
                <span class="material-symbols-outlined text-sm text-emerald-400">sync</span>
                <span>Test Database Connection</span>
              </button>
            </div>
          </section>

          <!-- STEP 4: ORGANIZATION -->
          <section class="setup-panel space-y-4" id="setup-panel-4" data-step="4" aria-labelledby="setup-panel-4-title" hidden>
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2" tabindex="-1" id="setup-panel-4-title">
                <span class="material-symbols-outlined text-red-600 text-xl">apartment</span>
                <span>Organization</span>
              </h2>
              <p class="text-xs text-slate-500">Your organization identity, home timezone and the address members and staff will use.</p>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5 text-xs">
              <div>
                <label for="org_name" class="block text-xs font-semibold text-slate-700 mb-1">Organization name <span class="text-red-600">*</span></label>
                <input type="text" name="org_name" id="org_name" value="<?= htmlspecialchars($_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['org_name'] ?? '') : '') ?>" maxlength="120" required autocomplete="organization" placeholder="e.g. Peak Fitness" class="w-full" />
              </div>
              <div>
                <label for="app_title" class="block text-xs font-semibold text-slate-700 mb-1">Application title <span class="text-slate-400 font-medium">(optional, defaults to the organization name)</span></label>
                <input type="text" name="app_title" id="app_title" value="<?= htmlspecialchars($appTitle) ?>" maxlength="120" placeholder="e.g. Peak Fitness Portal" class="w-full" />
              </div>
              <div>
                <label for="app_subtitle" class="block text-xs font-semibold text-slate-700 mb-1">Application subtitle <span class="text-slate-400 font-medium">(optional)</span></label>
                <input type="text" name="app_subtitle" id="app_subtitle" value="<?= htmlspecialchars($appSubtitle) ?>" maxlength="120" placeholder="e.g. Member &amp; Operations Portal" class="w-full" />
              </div>
              <div>
                <label for="app_timezone" class="block text-xs font-semibold text-slate-700 mb-1">Organization timezone <span class="text-red-600">*</span></label>
                <select name="app_timezone" id="app_timezone" class="w-full" required>
                  <?php foreach (timezone_identifiers_list() as $tzId): ?>
                    <option value="<?= htmlspecialchars($tzId) ?>"<?= $tzId === $selectedTz ? ' selected' : '' ?>><?= htmlspecialchars($tzId) ?></option>
                  <?php endforeach; ?>
                </select>
                <p class="text-[11px] text-slate-500 mt-1">Used for schedules, reports and reminders. Branches and users can override it later. <button type="button" id="tz-suggest" class="hidden font-semibold text-red-700 underline"></button></p>
              </div>
              <div class="md:col-span-2">
                <label class="block text-xs font-semibold text-slate-700 mb-1">Application Base URL (Production FQDN) <span class="text-red-600">*</span></label>
                <input type="url" name="app_url" id="app_url" value="<?= htmlspecialchars($appBaseUrl) ?>" placeholder="https://app.yourcompany.com" class="w-full font-mono"<?= $isDemoSetup ? ' readonly' : '' ?> />
                <p class="text-[11px] text-slate-500 mt-1">Auto-detected from the current address and prefilled. Use the explicit production FQDN where this installation will run, including any public tenant subdomain under <span class="font-mono">https://&lt;subdomain&gt;.oxyfit.app</span> (HTTPS only). Used to bind the default organisation and for links in emails and cron. Localhost, IP addresses, the <span class="font-mono">oxyfit.app</span> apex, nested hosts and reserved OxyFit platform hosts (www, docs, legal, app, api, admin, static, cdn, mail) are rejected unless this is the demo workspace confirmed below.</p>
                <div id="app-url-detected-note" class="text-[11px] mt-2 text-slate-600"></div>
                <label id="demo-url-option" class="mt-3 flex items-start gap-3 p-3.5 rounded-[12px] bg-amber-50 border border-amber-200 cursor-pointer text-xs<?= $showDemoOption ? '' : ' hidden' ?>">
                  <input type="checkbox" name="is_demo" value="1" id="is_demo" class="mt-0.5 text-red-600"<?= $isDemoSetup ? ' checked' : '' ?> />
                  <div>
                    <strong class="block text-amber-950">Is this a demo?</strong>
                    <span class="block text-amber-800 text-[11px] mt-1">Tick only when this installation is the OxyFit demo workspace hosted at <span class="font-mono">https://demo.oxyfit.app</span>. This locks the Application Base URL to exactly <span class="font-mono">https://demo.oxyfit.app</span>. Otherwise leave unticked and enter your own production FQDN or a public tenant subdomain such as <span class="font-mono">https://studio.oxyfit.app</span>.</span>
                  </div>
                </label>
              </div>
            </div>
            <details class="rounded-[12px] border border-slate-200 bg-white">
              <summary class="cursor-pointer select-none px-4 py-3 text-xs font-semibold text-slate-800">Branding (optional): logo, icon and sign-in background</summary>
              <div class="px-4 pb-4">
                <p class="text-[11px] text-slate-500 mb-3">PNG, JPG or WebP up to 5 MB each, validated on the server. You can also change branding later in Administration.</p>
              <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
                <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200 space-y-2.5">
                  <div class="font-semibold text-slate-800 text-[11px] uppercase tracking-wider">Full Logo</div>
                  <div class="flex items-center gap-3">
                    <div class="w-14 h-14 rounded-[12px] bg-white border border-slate-200 flex items-center justify-center overflow-hidden p-1">
                      <img id="brand-logo-preview" alt="Logo preview" class="max-w-full max-h-full object-contain hidden" />
                      <span class="material-symbols-outlined text-slate-300 text-2xl" id="brand-logo-placeholder">image</span>
                    </div>
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[12px] bg-white border border-slate-300 font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                      <span class="material-symbols-outlined text-sm">upload</span>
                      <span>Upload PNG/JPG/WebP</span>
                      <input type="file" class="hidden" id="brand_logo_file" accept="image/png,image/jpeg,image/webp" onchange="handleSetupBrandUpload(this, 'logo')" />
                    </label>
                  </div>
                  <input type="hidden" name="brand_logo_data" id="brand_logo_data" value="" />
                  <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Or Logo URL / app path</label>
                    <input type="text" name="brand_logo_url" id="brand_logo_url" value="" placeholder="assets/oxyfit-logo.png" class="w-full font-mono text-[11px]" />
                  </div>
                </div>
                <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200 space-y-2.5">
                  <div class="font-semibold text-slate-800 text-[11px] uppercase tracking-wider">Icon-Only Logo</div>
                  <div class="flex items-center gap-3">
                    <div class="w-14 h-14 rounded-[12px] bg-white border border-slate-200 flex items-center justify-center overflow-hidden p-1">
                      <img id="brand-icon-preview" alt="Icon preview" class="max-w-full max-h-full object-contain hidden" />
                      <span class="material-symbols-outlined text-slate-300 text-2xl" id="brand-icon-placeholder">apps</span>
                    </div>
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[12px] bg-white border border-slate-300 font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                      <span class="material-symbols-outlined text-sm">upload</span>
                      <span>Upload PNG/JPG/WebP</span>
                      <input type="file" class="hidden" id="brand_icon_file" accept="image/png,image/jpeg,image/webp" onchange="handleSetupBrandUpload(this, 'icon')" />
                    </label>
                  </div>
                  <input type="hidden" name="brand_icon_data" id="brand_icon_data" value="" />
                  <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Or Icon URL / app path</label>
                    <input type="text" name="brand_icon_url" id="brand_icon_url" value="" placeholder="assets/oxyfit-icon.png" class="w-full font-mono text-[11px]" />
                  </div>
                </div>
                <div class="p-4 rounded-[12px] bg-slate-50 border border-slate-200 space-y-2.5">
                  <div class="font-semibold text-slate-800 text-[11px] uppercase tracking-wider">Login Background Image</div>
                  <div class="flex items-center gap-3">
                    <div class="w-14 h-14 rounded-[12px] bg-white border border-slate-200 flex items-center justify-center overflow-hidden p-1">
                      <img id="brand-bg-preview" alt="Background preview" class="max-w-full max-h-full object-cover hidden" />
                      <span class="material-symbols-outlined text-slate-300 text-2xl" id="brand-bg-placeholder">wallpaper</span>
                    </div>
                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-[12px] bg-white border border-slate-300 font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                      <span class="material-symbols-outlined text-sm">upload</span>
                      <span>Upload PNG/JPG/WebP</span>
                      <input type="file" class="hidden" id="brand_bg_file" accept="image/png,image/jpeg,image/webp" onchange="handleSetupBrandUpload(this, 'bg')" />
                    </label>
                  </div>
                  <input type="hidden" name="brand_bg_data" id="brand_bg_data" value="" />
                  <div>
                    <label class="block text-[11px] font-semibold text-slate-600 mb-1">Or Background URL / app path</label>
                    <input type="text" name="brand_bg_url" id="brand_bg_url" value="" placeholder="assets/brandkit/backgrounds/Oxyfit-Studio.png" class="w-full font-mono text-[11px]" />
                  </div>
                </div>
              </div>
              </div>
            </details>
          </section>

          <!-- STEP 5: ADMINISTRATOR -->
          <section class="setup-panel space-y-4" id="setup-panel-5" data-step="5" aria-labelledby="setup-panel-5-title" hidden>
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2" tabindex="-1" id="setup-panel-5-title">
                <span class="material-symbols-outlined text-red-600 text-xl">admin_panel_settings</span>
                <span>Administrator</span>
              </h2>
              <p class="text-xs text-slate-500">The organization administrator account <code>admin</code>. The platform ROOT account is provisioned separately: this wizard never asks for its password.</p>
            </div>
            <fieldset class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
              <legend class="sr-only">How should the administrator password be set?</legend>
              <label class="flex items-start gap-2.5 p-3 bg-slate-50 border border-slate-200 rounded-[10px] cursor-pointer">
                <input type="radio" name="account_mode" value="set" class="mt-0.5 text-red-600"<?= ($accountMode === 'set' || $_SERVER['REQUEST_METHOD'] !== 'POST') ? ' checked' : '' ?> />
                <span><strong class="block text-slate-900">Set the password now (recommended)</strong><span class="text-slate-500 text-[11px]">You choose the administrator password. It is never shown or downloaded afterwards.</span></span>
              </label>
              <label class="flex items-start gap-2.5 p-3 bg-slate-50 border border-slate-200 rounded-[10px] cursor-pointer">
                <input type="radio" name="account_mode" value="generate" class="mt-0.5 text-red-600"<?= ($accountMode === 'generate' && $_SERVER['REQUEST_METHOD'] === 'POST') ? ' checked' : '' ?> />
                <span><strong class="block text-slate-900">Generate a one-time password</strong><span class="text-slate-500 text-[11px]">Delivered once in the credentials download on the final screen; it must be changed at first sign-in.</span></span>
              </label>
            </fieldset>
            <div id="account-set-fields" class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
              <div class="p-4 rounded-[10px] border border-slate-200 space-y-2.5">
                <div class="font-semibold text-slate-800">Administrator <span class="font-mono text-slate-500">admin</span></div>
                <label class="block">Email <span class="text-slate-400">(optional)</span>
                  <input type="email" name="admin_email" id="admin_email" value="<?= htmlspecialchars($postedAdminEmail) ?>" autocomplete="email" class="w-full mt-1" />
                </label>
                <label class="block">Password
                  <input type="password" name="admin_password" id="admin_password" autocomplete="new-password" class="w-full mt-1 font-mono" />
                </label>
                <label class="block">Confirm password
                  <input type="password" name="admin_password_confirm" id="admin_password_confirm" autocomplete="new-password" class="w-full mt-1 font-mono" />
                </label>
              </div>
              <p class="text-[11px] text-slate-500 self-end" id="account-policy-hint">The password must meet the platform password policy (checked on the server): <?= htmlspecialchars($setupPolicyHint) ?> Development passwords are refused.</p>
            </div>
            <div class="p-3 rounded-[10px] border border-slate-200 bg-slate-50 text-[11px] text-slate-600" id="root-provisioning-note">
              <strong class="text-slate-800">Platform ROOT</strong> uses the server's protected <code>OXYFIT_ROOT_PASSWORD</code> value when one is configured; otherwise a one-time password is generated and delivered only in the credentials download. Either way ROOT must set its own password at first sign-in. To recover ROOT later, set <code>OXYFIT_ROOT_PASSWORD</code> and run <code>php scripts/provision_accounts.php --force</code> on the server.
            </div>
          </section>

          <!-- STEP 6: VERIFICATION -->
          <section class="setup-panel space-y-4" id="setup-panel-6" data-step="6" aria-labelledby="setup-panel-6-title" hidden>
            <div class="border-b border-slate-100 pb-3">
              <h2 class="text-base font-bold text-slate-900 flex items-center gap-2" tabindex="-1" id="setup-panel-6-title">
                <span class="material-symbols-outlined text-red-600 text-xl">verified</span>
                <span>Verification</span>
              </h2>
              <p class="text-xs text-slate-500">Review your choices, then install. Setup verifies the schema, accounts, configuration and lock before reporting success.</p>
            </div>
            <div class="bg-slate-50 p-4 rounded-[12px] border border-slate-200 space-y-2.5 text-xs">
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Organization:</span><strong id="summary-app" class="text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Built-in accounts:</span><strong id="summary-accounts" class="font-mono text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Database:</span><strong id="summary-db" class="font-mono text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Database mode:</span><strong id="summary-db-mode" class="text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4 border-b border-slate-200 pb-2"><span class="text-slate-500">Demo data:</span><strong id="summary-demo" class="text-slate-900 text-right">-</strong></div>
              <div class="flex justify-between gap-4"><span class="text-slate-500">Branding:</span><strong id="summary-branding" class="text-slate-900 text-right">Skipped (configure later)</strong></div>
            </div>
            <label class="flex items-start gap-3 p-4 rounded-[12px] bg-slate-50 border border-slate-200 cursor-pointer text-xs">
              <input type="checkbox" name="demo_import" value="1" id="demo_import" class="mt-0.5 text-red-600" />
              <div>
                <strong class="block text-slate-900">Import demo dataset after installation</strong>
                <span class="block text-slate-500 text-[11px] mt-1">Creates 5 clearly marked demo records for core modules (members, attendance, fee payments, vendors, expenses, schedules, batches, batch members, enquiries and ledger entries) plus belt exams and pending admissions when Karate / Martial Arts is selected. Every row carries a dedicated demo marker, and deletion never touches genuine records. You can import, restore, schedule or delete it later from System → Demo Data Management.</span>
              </div>
            </label>
            <div class="flex items-center gap-2 p-3.5 rounded-[12px] bg-amber-50 border border-amber-200 text-[11px] text-amber-900 font-medium">
              <span class="material-symbols-outlined text-sm">warning</span>
              <span>Skip this step for a clean production install. Demo data can be added or removed at any time without affecting real business records.</span>
            </div>
          </section>

          <div class="flex items-center justify-between gap-3 pt-5 mt-6 border-t border-slate-100">
            <button type="button" id="setup-back" class="px-4 py-2.5 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 font-semibold text-xs rounded-[12px] inline-flex items-center gap-1.5">
              <span class="material-symbols-outlined text-sm">arrow_back</span><span>Back</span>
            </button>
            <button type="button" id="setup-next" class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[12px] inline-flex items-center gap-1.5">
              <span>Continue</span><span class="material-symbols-outlined text-sm">arrow_forward</span>
            </button>
            <button type="submit" id="btn-submit" hidden class="px-6 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-[12px] shadow transition inline-flex items-center justify-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed">
              <span class="material-symbols-outlined text-base" id="btn-submit-icon">check_circle</span>
              <span id="btn-submit-label">Install &amp; Verify</span>
            </button>
          </div>
        </form>


      <?php endif; ?>
    </div>
  </main>

  <footer class="max-w-5xl mx-auto w-full text-center py-4 text-xs text-slate-400">
    OxyFit • First-Run Setup
  </footer>

  <script>
    const __OxyFit_SETUP_CSRF = <?= json_encode($csrfToken, JSON_UNESCAPED_SLASHES) ?>;
    const SETUP_DETECTED_URL = <?= json_encode($detectedAppBaseUrl, JSON_UNESCAPED_SLASHES) ?>;
    const SETUP_DEMO_URL = 'https://demo.oxyfit.app';
    let prerequisitesOk = <?= $allRequirementsPassed ? 'true' : 'false' ?>;
    let isDbTestedAndVerified = false;
    let isSubmitting = false;

    function escSetupHtml(value) {
      return String(value == null ? '' : value)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function setupVal(id) {
      const el = document.getElementById(id);
      if (!el) return '';
      return el.type === 'checkbox' ? (el.checked ? '1' : '') : String(el.value || '').trim();
    }

    function populateReviewSummary() {
      const setText = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
      const drv = document.querySelector('input[name="db_driver"]:checked')?.value || 'mysql';
      const host = drv === 'sqlite' ? 'SQLite' : (setupVal('db_host') || 'localhost');
      const dbName = drv === 'sqlite' ? (setupVal('sqlite_file') || 'oxyfit_manager.sqlite') : (setupVal('db_name') || '-');
      setText('summary-db', `${drv.toUpperCase()} (${host} / ${dbName})`);
      setText('summary-db-mode', 'Verified fresh installation on an empty database (existing data protected; no tables are dropped)');
      const orgName = setupVal('org_name') || '-';
      const appTitle = setupVal('app_title');
      const tz = setupVal('app_timezone') || 'Default';
      const appUrlSummary = setupVal('app_url') ? (setupVal('app_url') + (document.getElementById('is_demo')?.checked ? ' (demo)' : '')) : '';
      setText('summary-app', `${orgName}${appTitle && appTitle !== orgName ? ' (' + appTitle + ')' : ''} • ${tz}${appUrlSummary ? ' • ' + appUrlSummary : ''}`);
      const mode = document.querySelector('input[name="account_mode"]:checked')?.value || 'set';
      setText('summary-accounts', (mode === 'set' ? 'admin: password set in this wizard' : 'admin: one-time password (download after install, change at first sign-in)') + ' · root: provisioned separately (change at first sign-in)');
      setText('summary-demo', document.getElementById('demo_import')?.checked ? 'Yes — 5 records per category (marked demo batch)' : 'No — skipped (optional)');
      const brandBits = [];
      if (setupVal('brand_logo_data') || setupVal('brand_logo_url')) brandBits.push('Full logo');
      if (setupVal('brand_icon_data') || setupVal('brand_icon_url')) brandBits.push('Icon-only logo');
      if (setupVal('brand_bg_data') || setupVal('brand_bg_url')) brandBits.push('Login background');
      setText('summary-branding', brandBits.length ? brandBits.join(', ') : 'Skipped (configure later)');
    }

    async function attemptFixPermissions() {
      try {
        const body = new URLSearchParams();
        body.set('csrf_token', __OxyFit_SETUP_CSRF);
        const res = await fetch('setup?action=fix_perms', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: body.toString()
        });
        const data = await res.json();
        prerequisitesOk = Boolean(data.success);
        const list = document.getElementById('requirements-list');
        if (list && data.requirements) {
          list.innerHTML = Object.values(data.requirements).map(r => `
            <div class="flex items-center justify-between p-3 rounded-[12px] border ${r.pass ? 'bg-emerald-50/50 border-emerald-200' : 'bg-red-50/60 border-red-200'}">
              <div class="flex items-center gap-2.5">
                <span class="material-symbols-outlined text-base ${r.pass ? 'text-emerald-600' : 'text-red-600'}">${r.pass ? 'check_circle' : 'cancel'}</span>
                <span class="text-xs font-semibold text-slate-800">${escSetupHtml(r.name)}</span>
              </div>
              <span class="text-xs font-mono font-semibold px-2.5 py-1 rounded-[12px] ${r.pass ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800'}">${escSetupHtml(r.current)}</span>
            </div>
          `).join('');
        }
        document.getElementById('perm-warning-banner')?.classList.toggle('hidden', prerequisitesOk);
      } catch (e) {}
    }

    function setupIsDemoChecked() {
      return !!document.getElementById('is_demo')?.checked;
    }

    function setupIsExactDemoUrl(raw) {
      const value = String(raw || '').trim();
      if (!/^https:\/\/demo\.oxyfit\.app\/?$/i.test(value)) return false;
      try {
        const parsed = new URL(value);
        return parsed.protocol === 'https:' && parsed.hostname.toLowerCase() === 'demo.oxyfit.app' && !parsed.port && !parsed.username && !parsed.password && !parsed.search && !parsed.hash && (parsed.pathname === '/' || parsed.pathname === '');
      } catch (_) { return false; }
    }

    function validateSetupProductionHost(url) {
      const raw = String(url || '').trim();
      if (!raw) return 'Application Base URL is required. Enter the production FQDN where this installation will run.';
      let parsed;
      try { parsed = new URL(/^https?:\/\//i.test(raw) ? raw : ('https://' + raw)); } catch (_) { return 'Please enter a valid Application Base URL with a production FQDN.'; }
      if (!/^https?:$/i.test(parsed.protocol)) return 'Application Base URL must start with http:// or https://.';
      if (parsed.username || parsed.password || parsed.port || parsed.search || parsed.hash) return 'Application Base URL must be a clean production FQDN without credentials, port, query string or fragment.';
      const host = parsed.hostname.toLowerCase().replace(/\.$/, '');
      const ipLike = /^\d{1,3}(?:\.\d{1,3}){3}$/.test(host) || host.includes(':') || host.startsWith('[');
      if (ipLike) return 'IP addresses and local hosts cannot be used. Enter a production FQDN such as app.yourcompany.com.';
      if (host === 'demo.oxyfit.app') return 'demo.oxyfit.app is only allowed for a demo installation. Tick "Is this a demo?" to use https://demo.oxyfit.app, or enter your own production FQDN.';
      if (!/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/.test(host)) return 'Enter a valid production FQDN with a public domain suffix (for example app.yourcompany.com).';
      const tld = host.split('.').pop();
      if (['localhost','local','localdomain','test','invalid','example','internal','lan','home','arpa','onion'].includes(tld)) return 'Local, test and reserved domains cannot be used. Enter a production FQDN.';
      // Public tenant subdomains under https://*.oxyfit.app are valid application base URLs.
      let isOxyfitPublicSubdomain = false;
      if (host.endsWith('.oxyfit.app')) {
        const label = host.slice(0, -'.oxyfit.app'.length);
        if (label && !label.includes('.')) {
          if (['www','docs','legal','app','api','admin','static','cdn','mail'].includes(label)) return 'Reserved OxyFit platform hosts (www, docs, legal, app, api, admin, static, cdn, mail) cannot be used for a new installation. Enter your own production FQDN or a public tenant subdomain such as https://studio.oxyfit.app.';
          if (parsed.protocol !== 'https:') return 'OxyFit public tenant subdomains (https://*.oxyfit.app) require HTTPS. Enter https://' + host + '.';
          isOxyfitPublicSubdomain = true;
        }
      }
      if (!isOxyfitPublicSubdomain && (host === 'oxyfit.app' || host === 'oxyfit.org' || /\.oxyfit\.(app|org)$/.test(host))) return 'Reserved OxyFit platform hosts cannot be used for a new installation. Enter your own production FQDN or a public tenant subdomain such as https://studio.oxyfit.app.';
      if (['demo','www','docs','legal','app','api','admin','static','cdn','mail'].includes(host.split('.')[0]) && host.split('.').length <= 2) return 'Reserved host labels cannot be used. Enter a production FQDN such as app.yourcompany.com.';
      return '';
    }

    function validateSetupProductionUrl(url) {
      const raw = String(url || '').trim();
      if (setupIsDemoChecked()) {
        return setupIsExactDemoUrl(raw) ? '' : 'When "Is this a demo?" is checked, Application Base URL must be exactly https://demo.oxyfit.app.';
      }
      return validateSetupProductionHost(raw);
    }

    function updateSetupUrlDetection() {
      const input = document.getElementById('app_url');
      const option = document.getElementById('demo-url-option');
      const note = document.getElementById('app-url-detected-note');
      const demo = document.getElementById('is_demo');
      if (!input || !option || !note || !demo) return;
      if (demo.checked) {
        if (input.value !== SETUP_DEMO_URL) input.value = SETUP_DEMO_URL;
        input.readOnly = true;
        option.classList.remove('hidden');
        note.className = 'text-[11px] mt-2 text-red-700 font-medium';
        note.textContent = 'Demo installation confirmed: Application Base URL is locked to https://demo.oxyfit.app. Untick to enter your own production FQDN.';
        return;
      }
      input.readOnly = false;
      const raw = String(input.value || '').trim();
      const productionOk = raw !== '' && validateSetupProductionHost(raw) === '';
      if (productionOk) {
        option.classList.add('hidden');
        note.className = 'text-[11px] mt-2 text-emerald-700 font-medium';
        note.textContent = raw === SETUP_DETECTED_URL
          ? 'Detected the current domain and prefilled a valid production FQDN. You can edit it if needed.'
          : 'This looks like a valid production FQDN.';
      } else {
        option.classList.remove('hidden');
        note.className = 'text-[11px] mt-2 text-amber-800 font-medium';
        if (raw && raw.toLowerCase().replace(/\/$/, '') === 'https://demo.oxyfit.app') {
          note.textContent = 'demo.oxyfit.app is only accepted when "Is this a demo?" is ticked.';
        } else {
          note.textContent = (raw ? 'The detected/entered address is not a valid production FQDN. ' : 'Enter your own production FQDN. ') + 'Tick "Is this a demo?" only to install the demo at https://demo.oxyfit.app.';
        }
      }
    }

    function validateAppConfig(showAlert = true) {
      const title = setupVal('app_title');
      const url = setupVal('app_url');
      if (title.length > 120) { if (showAlert) alert('Application title must be 120 characters or fewer.'); return false; }
      const urlError = validateSetupProductionUrl(url);
      if (urlError) { if (showAlert) { alert(urlError); document.getElementById('app_url')?.focus(); } return false; }
      return true;
    }

    function handleSetupBrandUpload(input, slot) {
      const file = input.files && input.files[0];
      if (!file) return;
      if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
        alert('Only PNG, JPG or WebP images are allowed.');
        input.value = '';
        return;
      }
      if (file.size > 5 * 1024 * 1024) {
        alert('Image is too large. Maximum size is 5MB.');
        input.value = '';
        return;
      }
      const reader = new FileReader();
      reader.onload = (ev) => {
        const dataField = document.getElementById('brand_' + slot + '_data');
        if (dataField) dataField.value = ev.target.result;
        const img = document.getElementById('brand-' + slot + '-preview');
        const placeholder = document.getElementById('brand-' + slot + '-placeholder');
        if (img) { img.src = ev.target.result; img.classList.remove('hidden'); }
        if (placeholder) placeholder.classList.add('hidden');
        const urlField = document.getElementById('brand_' + slot + '_url');
        if (urlField) urlField.value = '';
        populateReviewSummary();
      };
      reader.onerror = () => alert('Could not read the selected image.');
      reader.readAsDataURL(file);
    }

    function toggleDbDriverFields() {
      const driver = document.querySelector('input[name="db_driver"]:checked')?.value || 'mysql';
      const isSqlite = driver === 'sqlite';
      document.getElementById('mysql-fields-wrap')?.classList.toggle('hidden', isSqlite);
      document.getElementById('sqlite-fields-wrap')?.classList.toggle('hidden', !isSqlite);
      resetDbTestStatus();
    }

    function resetDbTestStatus() {
      isDbTestedAndVerified = false;
      const status = document.getElementById('db-test-status');
      if (status) status.classList.add('hidden');
      const opts = document.getElementById('db-existing-options');
      if (opts) opts.classList.add('hidden');
      populateReviewSummary();
    }

    function setupShowConflictResult(box, ok, html) {
      if (!box) return;
      box.className = 'p-3 rounded-[10px] text-xs border ' + (ok
        ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
        : 'border-red-200 bg-red-50 text-red-900');
      box.innerHTML = html;
      box.classList.remove('hidden');
    }

    async function setupSubmitConflictAction(endpoint, fields, box, btn) {
      if (btn) btn.disabled = true;
      if (box) { box.classList.add('hidden'); box.textContent = ''; }
      try {
        const fd = new FormData();
        Object.keys(fields).forEach(k => {
          if (fields[k] !== undefined && fields[k] !== null) fd.append(k, fields[k]);
        });
        const res = await fetch('setup?action=' + endpoint, { method: 'POST', credentials: 'same-origin', body: fd });
        const data = await res.json().catch(() => ({ success: false, error: 'Unexpected server response.' }));
        if (!res.ok || !data.success) {
          throw new Error(data.error || (endpoint === 'repair_existing' ? 'Safe repair failed.' : 'Recovery failed.'));
        }
        setupShowConflictResult(box, true, '<strong class="block mb-1">' + (endpoint === 'repair_existing' ? 'Database safely repaired' : 'Installation recovered') + '</strong>' + escSetupHtml(data.message || '') +
          '<div class="mt-2"><a class="font-semibold underline" href="./">Open portal sign-in</a></div>');
        setTimeout(function () { window.location.href = data.redirectUrl || './'; }, 1600);
      } catch (err) {
        setupShowConflictResult(box, false, escSetupHtml(err && err.message ? err.message : 'Action failed.'));
        if (btn) btn.disabled = false;
      }
    }

    function setupBindConflictActions(db) {
      const recoverBtn = document.getElementById('db-recover-submit');
      if (recoverBtn) {
        recoverBtn.addEventListener('click', function () {
          const ru = setupVal('db-recover-username');
          const rp = document.getElementById('db-recover-password')?.value || '';
          const box = document.getElementById('db-recover-result');
          if (!ru || !rp) {
            setupShowConflictResult(box, false, 'Enter the username and password of an existing OxyFit administrator or ROOT account.');
            return;
          }
          setupSubmitConflictAction('recover_existing', Object.assign({ csrf_token: __OxyFit_SETUP_CSRF, recover_username: ru, recover_password: rp }, db), box, recoverBtn);
        });
      }
      const repairBtn = document.getElementById('db-repair-submit');
      if (repairBtn) {
        repairBtn.addEventListener('click', function () {
          const ru = setupVal('db-repair-username');
          const rp = document.getElementById('db-repair-password')?.value || '';
          const ack = !!document.getElementById('db-repair-ack')?.checked;
          const phrase = String(document.getElementById('db-repair-phrase')?.value || '').trim();
          const box = document.getElementById('db-repair-result');
          if (!ru || !rp) {
            setupShowConflictResult(box, false, 'Enter the username and password of an existing OxyFit administrator or ROOT account.');
            return;
          }
          if (!ack) {
            setupShowConflictResult(box, false, 'Tick the authorisation checkbox confirming existing data must be preserved.');
            return;
          }
          if (phrase !== 'REPAIR DATABASE') {
            setupShowConflictResult(box, false, 'Type REPAIR DATABASE exactly to confirm safe non-destructive repair.');
            return;
          }
          setupSubmitConflictAction('repair_existing', Object.assign({
            csrf_token: __OxyFit_SETUP_CSRF,
            repair_username: ru,
            repair_password: rp,
            repair_ack: '1',
            confirm_phrase: phrase
          }, db), box, repairBtn);
        });
      }
    }

    async function testDbConnection() {
      const driver = document.querySelector('input[name="db_driver"]:checked')?.value || 'mysql';
      const host = setupVal('db_host');
      const name = setupVal('db_name');
      const user = setupVal('db_user');
      const pass = document.getElementById('db_pass')?.value || '';
      const port = setupVal('db_port');
      const sqliteFile = setupVal('sqlite_file');
      const status = document.getElementById('db-test-status');
      const optionsContainer = document.getElementById('db-existing-options');
      const testBtn = document.getElementById('btn-test-db');

      if (driver === 'mysql' && (!host || !name || !user)) {
        isDbTestedAndVerified = false;
        status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-red-50 text-red-700 border border-red-200';
        status.innerHTML = '<span class="material-symbols-outlined text-red-600 text-base">error</span><span>Enter DB Host, DB Name, and DB Username before testing.</span>';
        status.classList.remove('hidden');
        return false;
      }

      if (testBtn) testBtn.disabled = true;
      status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-blue-50 text-blue-700 border border-blue-200';
      status.innerHTML = '<span class="material-symbols-outlined text-blue-600 text-base animate-spin">sync</span><span>Verifying database credentials &amp; inspecting existing schema...</span>';
      status.classList.remove('hidden');
      if (optionsContainer) optionsContainer.classList.add('hidden');

      const fd = new FormData();
      fd.append('db_driver', driver);
      fd.append('db_host', host);
      fd.append('db_port', port);
      fd.append('db_name', name);
      fd.append('db_user', user);
      fd.append('db_pass', pass);
      fd.append('sqlite_file', sqliteFile);
      fd.append('csrf_token', __OxyFit_SETUP_CSRF);

      try {
        const res = await fetch('setup?action=test_db', { method: 'POST', credentials: 'same-origin', body: fd });
        const data = await res.json();
        if (data.success) {
          status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-emerald-50 text-emerald-800 border border-emerald-200';
          status.innerHTML = `<span class="material-symbols-outlined text-emerald-600 text-base">check_circle</span><span>${escSetupHtml(data.message)}</span>`;

          const instState = data.installationState || {};
          const scenarioCode = instState.scenario && instState.scenario.code ? instState.scenario.code : 'A';
          const hasExisting = !!(data.existingTables && data.existingTables > 0) || scenarioCode !== 'A' || (instState.state && instState.state !== 'not_installed');
          if (hasExisting) {
            isDbTestedAndVerified = false;
            const missT = (data.missingTables || []).length;
            const missC = (data.missingColumns || []).length;
            const diffTxt = (missT || missC)
              ? `Detected <strong>${missT}</strong> missing table(s) and <strong>${missC}</strong> missing column(s) needed by this codebase.`
              : `Required codebase tables and columns are present.`;
            const stateLabel = instState.label || 'Existing installation data detected';
            const stateMsg = instState.message || 'Existing customer data is protected.';
            const scenarioTxt = instState.scenario ? `${instState.scenario.code}: ${instState.scenario.label} — ${instState.scenario.detail}` : '';
            optionsContainer.innerHTML = `
              <div class="font-bold text-amber-950">${escSetupHtml(stateLabel)} (${Number(data.existingTables) || 0} tables in '${escSetupHtml(data.dbName)}')</div>
              <div class="text-amber-800">${escSetupHtml(stateMsg)} ${diffTxt}</div>
              ${scenarioTxt ? `<div class="text-amber-900 font-semibold">${escSetupHtml(scenarioTxt)}</div>` : ''}
              <div class="p-2.5 bg-white rounded-[12px] border border-amber-300 text-amber-900">
                <strong>Fresh setup is blocked here to protect existing databases.</strong> No tables will be dropped, reset or overwritten. Choose <strong>Safe Repair</strong> to add missing tables/columns with a verified backup, or <strong>Recover &amp; Link</strong> if the schema is already complete and only config/lock files are missing.
              </div>
              <div class="p-3 bg-white rounded-[12px] border border-slate-200 space-y-2.5">
                <div class="font-bold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600 text-base">build</span><span>Safe Repair existing database (preserves all data)</span></div>
                <p class="text-[11px] text-slate-600">Verify an existing ROOT or administrator account. A verified pre-repair backup is created first, then non-destructive migrations add only missing tables/columns. Existing customer data, configuration and uploads are preserved.</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <label class="block text-[11px] font-semibold text-slate-700">Existing admin / ROOT username
                    <input type="text" id="db-repair-username" class="w-full font-mono mt-1" placeholder="root" autocomplete="username" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700">Existing admin / ROOT password
                    <input type="password" id="db-repair-password" class="w-full font-mono mt-1" autocomplete="current-password" />
                  </label>
                </div>
                <label class="flex items-start gap-2 p-2.5 rounded-[10px] bg-amber-50 border border-amber-200 text-[11px] text-amber-900 cursor-pointer">
                  <input type="checkbox" id="db-repair-ack" class="mt-0.5 text-red-600" />
                  <span>I authorise non-destructive Safe Repair. Existing customer data, configuration and uploads will be preserved; only missing schema objects will be added.</span>
                </label>
                <div>
                  <label class="block text-[11px] font-semibold text-slate-700">Type <span class="font-mono text-red-600">REPAIR DATABASE</span> to confirm
                    <input type="text" id="db-repair-phrase" class="w-full font-mono mt-1" placeholder="REPAIR DATABASE" autocomplete="off" />
                  </label>
                </div>
                <button type="button" id="db-repair-submit" class="px-4 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-[10px] shadow-sm inline-flex items-center gap-2 disabled:opacity-60">
                  <span class="material-symbols-outlined text-sm">build</span>
                  <span>Run Safe Repair (Preserve Data)</span>
                </button>
                <div id="db-repair-result" class="hidden p-3 rounded-[10px] text-xs border"></div>
              </div>
              <div class="p-3 bg-white rounded-[12px] border border-slate-200 space-y-2.5">
                <div class="font-bold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600 text-base">link</span><span>Recover &amp; link existing installation</span></div>
                <p class="text-[11px] text-slate-600">If this database already contains a complete OxyFit installation, verify an existing ROOT or administrator account to restore the protected config/lock files safely. No tables or records are created, dropped or modified.</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  <label class="block text-[11px] font-semibold text-slate-700">Existing admin / ROOT username
                    <input type="text" id="db-recover-username" class="w-full font-mono mt-1" placeholder="root" autocomplete="username" />
                  </label>
                  <label class="block text-[11px] font-semibold text-slate-700">Existing admin / ROOT password
                    <input type="password" id="db-recover-password" class="w-full font-mono mt-1" autocomplete="current-password" />
                  </label>
                </div>
                <button type="button" id="db-recover-submit" class="px-4 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-[10px] shadow-sm inline-flex items-center gap-2 disabled:opacity-60">
                  <span class="material-symbols-outlined text-sm">verified_user</span>
                  <span>Verify &amp; Recover Installation</span>
                </button>
                <div id="db-recover-result" class="hidden p-3 rounded-[10px] text-xs border"></div>
              </div>
            `;
            optionsContainer.classList.remove('hidden');
            setupBindConflictActions({
              db_driver: driver,
              db_host: host,
              db_port: port,
              db_name: name,
              db_user: user,
              db_pass: pass,
              sqlite_file: sqliteFile
            });
            populateReviewSummary();
            return false;
          }
          isDbTestedAndVerified = true;
          populateReviewSummary();
          return true;
        } else {
          isDbTestedAndVerified = false;
          status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-red-50 text-red-700 border border-red-200';
          status.innerHTML = `<span class="material-symbols-outlined text-red-600 text-base">cancel</span><span>${escSetupHtml(data.error || 'Connection Failed')}</span>`;
          return false;
        }
      } catch (err) {
        isDbTestedAndVerified = false;
        status.className = 'p-3.5 rounded-[12px] text-xs font-semibold flex items-center gap-2 bg-red-50 text-red-700 border border-red-200';
        status.innerHTML = `<span class="material-symbols-outlined text-red-600 text-base">error</span><span>Request failed: ${escSetupHtml(err && err.message ? err.message : 'Network error')}</span>`;
        return false;
      } finally {
        if (testBtn) testBtn.disabled = false;
      }
    }

    // Six-step wizard: Welcome, Environment, Database, Organization, Administrator, Verification.
    const SETUP_STEP_COUNT = 6;
    let setupStep = 1;
    let setupMaxReached = 1;

    function setupStepError(msg) {
      const box = document.getElementById('setup-step-error');
      if (!box) return;
      box.textContent = msg || '';
      box.classList.toggle('hidden', !msg);
    }

    function setupAccountMode() {
      return document.querySelector('input[name="account_mode"]:checked')?.value || 'set';
    }

    function setupToggleAccountFields() {
      const wrap = document.getElementById('account-set-fields');
      if (wrap) wrap.hidden = setupAccountMode() !== 'set';
    }

    async function setupValidateStep(n) {
      if (n === 2 && !prerequisitesOk) return 'Resolve the failed environment checks (or use Create & Fix Permissions) before continuing.';
      if (n === 3 && !isDbTestedAndVerified) {
        const ok = await testDbConnection();
        if (!ok) return 'Test the database connection successfully on an empty database before continuing.';
      }
      if (n === 4) {
        const org = setupVal('org_name');
        if (!org) { document.getElementById('org_name')?.focus(); return 'Enter your organization name.'; }
        if (org.length > 120) return 'Organization name must be 120 characters or fewer.';
        if (!setupVal('app_timezone')) return 'Choose your organization timezone.';
        if (setupVal('app_title').length > 120) return 'Application title must be 120 characters or fewer.';
        const urlError = validateSetupProductionUrl(setupVal('app_url'));
        if (urlError) { document.getElementById('app_url')?.focus(); return urlError; }
      }
      if (n === 5 && setupAccountMode() === 'set') {
        const ap = document.getElementById('admin_password')?.value || '';
        const ap2 = document.getElementById('admin_password_confirm')?.value || '';
        if (!ap) return 'Enter the administrator password, or choose a generated one-time password.';
        if (ap !== ap2) return 'The administrator passwords do not match.';
        const el = document.getElementById('admin_email');
        if (el && el.value && !el.checkValidity()) return 'Enter a valid email address or leave it empty.';
      }
      return '';
    }

    function setupRender() {
      document.querySelectorAll('.setup-panel').forEach(p => { p.hidden = Number(p.dataset.step) !== setupStep; });
      document.querySelectorAll('.setup-wiz-step').forEach(b => {
        const n = Number(b.dataset.goto);
        if (n === setupStep) b.setAttribute('aria-current', 'step'); else b.removeAttribute('aria-current');
        b.dataset.done = n < setupStep ? '1' : '';
        b.disabled = n > setupMaxReached;
      });
      const back = document.getElementById('setup-back');
      const next = document.getElementById('setup-next');
      const submit = document.getElementById('btn-submit');
      if (back) back.style.visibility = setupStep === 1 ? 'hidden' : 'visible';
      if (next) next.hidden = setupStep === SETUP_STEP_COUNT;
      if (submit) submit.hidden = setupStep !== SETUP_STEP_COUNT;
      if (setupStep === SETUP_STEP_COUNT) populateReviewSummary();
    }

    function setupGoTo(n, focus = true) {
      setupStep = Math.min(Math.max(1, n), SETUP_STEP_COUNT);
      setupMaxReached = Math.max(setupMaxReached, setupStep);
      setupRender();
      if (focus) document.getElementById('setup-panel-' + setupStep + '-title')?.focus();
    }

    async function setupNext() {
      const err = await setupValidateStep(setupStep);
      setupStepError(err);
      if (!err) setupGoTo(setupStep + 1);
    }

    async function setupJumpTo(target) {
      if (target <= setupStep) { setupStepError(''); setupGoTo(target); return; }
      for (let n = setupStep; n < target; n++) {
        const err = await setupValidateStep(n);
        if (err) { setupStepError(err); setupGoTo(n); return; }
      }
      setupStepError('');
      setupGoTo(target);
    }

    function setupInitWizard() {
      const form = document.getElementById('setup-form');
      if (!form) return;
      document.getElementById('setup-next')?.addEventListener('click', setupNext);
      document.getElementById('setup-back')?.addEventListener('click', () => { setupStepError(''); setupGoTo(setupStep - 1); });
      document.querySelectorAll('.setup-wiz-step').forEach(b => b.addEventListener('click', () => setupJumpTo(Number(b.dataset.goto))));
      document.querySelectorAll('input[name="account_mode"]').forEach(r => r.addEventListener('change', () => { setupToggleAccountFields(); populateReviewSummary(); }));
      form.addEventListener('keydown', (ev) => {
        if (ev.key === 'Enter' && ev.target instanceof HTMLInputElement && ev.target.type !== 'checkbox' && setupStep < SETUP_STEP_COUNT) {
          ev.preventDefault();
          setupNext();
        }
      });
      const tzSelect = document.getElementById('app_timezone');
      const tzBtn = document.getElementById('tz-suggest');
      let detected = '';
      try { detected = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (_) {}
      if (tzSelect && tzBtn && detected && detected !== tzSelect.value && Array.from(tzSelect.options).some(o => o.value === detected)) {
        tzBtn.textContent = 'Use this browser\u2019s timezone (' + detected + ')';
        tzBtn.classList.remove('hidden');
        tzBtn.addEventListener('click', () => { tzSelect.value = detected; tzBtn.classList.add('hidden'); populateReviewSummary(); });
      }
      setupToggleAccountFields();
      const initial = Number(form.dataset.initialStep || 1);
      setupMaxReached = initial;
      setupGoTo(initial, initial !== 1);
    }

    // Final submit: re-validate every step, then block duplicate submissions.
    document.getElementById('setup-form')?.addEventListener('submit', async (ev) => {
      if (isSubmitting) { ev.preventDefault(); return; }
      if (ev.submitter?.id !== 'btn-submit' || setupStep !== SETUP_STEP_COUNT) { ev.preventDefault(); return; }
      ev.preventDefault();
      for (let n = 2; n < SETUP_STEP_COUNT; n++) {
        const err = await setupValidateStep(n);
        if (err) { setupStepError(err); setupGoTo(n); return; }
      }
      isSubmitting = true;
      setupStepError('');
      const btn = document.getElementById('btn-submit');
      const label = document.getElementById('btn-submit-label');
      const icon = document.getElementById('btn-submit-icon');
      if (btn) btn.disabled = true;
      if (label) label.textContent = 'Installing… do not close this window';
      if (icon) { icon.textContent = 'sync'; icon.classList.add('animate-spin'); }
      ev.target.submit();
    });

    window.addEventListener('pageshow', () => {
      // Restore button if the page was restored from bfcache after navigation.
      isSubmitting = false;
      const btn = document.getElementById('btn-submit');
      const label = document.getElementById('btn-submit-label');
      const icon = document.getElementById('btn-submit-icon');
      if (btn) btn.disabled = false;
      if (label) label.textContent = 'Install & Verify';
      if (icon) { icon.textContent = 'check_circle'; icon.classList.remove('animate-spin'); }
    });

    document.addEventListener('DOMContentLoaded', () => {
      if (document.getElementById('ecosystem-console')) {
        ecoInit();
        return;
      }
      if (!document.getElementById('setup-form')) return;
      if (document.getElementById('app_url') && !setupVal('app_url') && SETUP_DETECTED_URL) {
        document.getElementById('app_url').value = SETUP_DETECTED_URL;
      }
      const initialDemo = document.getElementById('is_demo');
      const initialAppUrl = document.getElementById('app_url');
      if (initialDemo && initialAppUrl && initialDemo.checked) {
        initialAppUrl.value = SETUP_DEMO_URL;
        initialAppUrl.readOnly = true;
      }
      updateSetupUrlDetection();
      ['db_host', 'db_port', 'db_name', 'db_user', 'db_pass', 'sqlite_file'].forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('input', resetDbTestStatus);
        el.addEventListener('change', resetDbTestStatus);
      });
      document.querySelectorAll('input[name="db_driver"]').forEach(el => {
        el.addEventListener('change', () => { toggleDbDriverFields(); populateReviewSummary(); });
      });
      ['org_name', 'app_title', 'app_subtitle', 'app_url', 'brand_logo_url', 'brand_icon_url', 'brand_bg_url'].forEach(id => {
        const el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('input', () => { if (id === 'app_url') updateSetupUrlDetection(); populateReviewSummary(); });
      });
      document.getElementById('is_demo')?.addEventListener('change', () => {
        const input = document.getElementById('app_url');
        const demo = document.getElementById('is_demo');
        if (input && demo) {
          if (demo.checked) {
            input.value = SETUP_DEMO_URL;
            input.readOnly = true;
          } else {
            input.readOnly = false;
            if (input.value === SETUP_DEMO_URL) input.value = SETUP_DETECTED_URL || '';
          }
        }
        updateSetupUrlDetection();
        populateReviewSummary();
      });
      ['app_timezone'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('change', populateReviewSummary);
      });
      document.getElementById('demo_import')?.addEventListener('change', populateReviewSummary);
      toggleDbDriverFields();
      populateReviewSummary();
      setupInitWizard();
    });

    /* ======================================================================
       Installed Ecosystem Console (repair, clean reset, release deployment)
       ====================================================================== */
    let ecoCsrf = '';
    let ecoStateData = null;
    let ecoPreviewData = null;
    let ecoPreviewUploadId = '';
    let ecoBusy = false;
    let ecoResetCompleted = false;

    function ecoReadCookie(name) {
      const parts = (typeof document !== 'undefined' && document.cookie ? document.cookie : '').split('; ');
      const found = parts.find(c => c.startsWith(name + '='));
      return found ? decodeURIComponent(found.split('=').slice(1).join('=')) : '';
    }

    function ecoResultBox(id, ok, message, extraHtml = '') {
      const el = document.getElementById(id);
      if (!el) return;
      el.className = 'p-3.5 rounded-[10px] text-xs border ' + (ok ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-red-50 border-red-200 text-red-900');
      el.innerHTML = `<div class="flex items-start gap-2"><span class="material-symbols-outlined text-base ${ok ? 'text-emerald-600' : 'text-red-600'}">${ok ? 'check_circle' : 'error'}</span><div class="min-w-0 space-y-1.5"><div class="font-bold">${ecoEsc(ok ? 'Completed' : 'Action did not complete')}</div><div>${ecoEsc(message || '')}</div>${extraHtml || ''}</div></div>`;
      el.classList.remove('hidden');
    }

    function ecoRenderStepList(steps) {
      if (!Array.isArray(steps) || !steps.length) return '';
      return `<ul class="space-y-1 mt-2">${steps.map(s => {
        const st = String(s.status || '');
        const icon = st === 'completed' || st === 'skipped' ? 'check_circle' : (st === 'failed' ? 'error' : 'pending');
        const cls = st === 'completed' || st === 'skipped' ? 'text-emerald-600' : (st === 'failed' ? 'text-red-600' : 'text-amber-600');
        return `<li class="flex items-start gap-2"><span class="material-symbols-outlined text-[15px] ${cls}">${icon}</span><span><strong>${ecoEsc(s.label || s.id || 'Step')}:</strong> ${ecoEsc(s.detail || st)}</span></li>`;
      }).join('')}</ul>`;
    }

    function ecoRenderChanges(changes) {
      if (!changes || typeof changes !== 'object') return '';
      const addedT = Array.isArray(changes.addedTables) ? changes.addedTables : [];
      const addedC = Array.isArray(changes.addedColumns) ? changes.addedColumns : [];
      const bits = [];
      if (addedT.length) bits.push(`${addedT.length} new table(s): ${addedT.map(ecoEsc).join(', ')}`);
      if (addedC.length) bits.push(`${addedC.length} new column(s)`);
      if (changes.filesWritten !== undefined) bits.push(`${Number(changes.filesWritten) || 0} file(s) updated`);
      return bits.length ? `<div class="mt-2 p-2.5 rounded-[10px] bg-white/70 border border-slate-200 text-[11px]"><strong>Change report:</strong> ${bits.join(' · ')}</div>` : '';
    }

    async function ecoApiFetch(path, opts = {}) {
      const method = String(opts.method || 'GET').toUpperCase();
      if (!ecoCsrf) ecoCsrf = ecoReadCookie('oxyfit_csrf');
      if (method !== 'GET' && method !== 'HEAD' && !ecoCsrf) {
        try {
          const bootstrap = await fetch('/api/deployment/status', { method: 'GET', credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
          ecoCsrf = bootstrap.headers.get('X-CSRF-Token') || ecoReadCookie('oxyfit_csrf') || '';
        } catch (_) {}
      }
      const headers = Object.assign({ 'Accept': 'application/json' }, opts.headers || {});
      if (ecoCsrf) headers['X-CSRF-Token'] = ecoCsrf;
      const res = await fetch(path, Object.assign({ credentials: 'same-origin' }, opts, { headers }));
      const headerToken = res.headers.get('X-CSRF-Token');
      if (headerToken) ecoCsrf = headerToken;
      else { const c = ecoReadCookie('oxyfit_csrf'); if (c) ecoCsrf = c; }
      let data = {};
      try { data = await res.json(); } catch (_) { data = {}; }
      return { res, data };
    }

    function ecoJsonFetch(path, payload) {
      return ecoApiFetch(path, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload || {})
      });
    }

    function ecoBadge(status) {
      const s = String(status || 'unknown').toLowerCase();
      const ok = ['completed', 'existing_installation', 'upgrade_completed', 'verified', 'validated', 'safe'].includes(s);
      const bad = ['failed', 'recovery_required', 'ambiguous', 'rejected', 'blocked', 'error'].includes(s);
      const warn = ['upgrade_available', 'upgrade_in_progress', 'upgrade_failed', 'pending', 'running', 'not_installed', 'installation_incomplete'].includes(s);
      const cls = ok ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : (bad ? 'bg-red-50 text-red-700 border-red-200' : (warn ? 'bg-amber-50 text-amber-700 border-amber-200' : 'bg-slate-100 text-slate-600 border-slate-200'));
      return `<span class="px-2 py-0.5 rounded-[10px] text-[10px] font-bold border ${cls}">${ecoEsc(String(status || 'unknown').replace(/_/g, ' ').toUpperCase())}</span>`;
    }

    function ecoFmtDate(v) {
      if (!v) return '—';
      const d = new Date(v);
      return isNaN(d.getTime()) ? String(v) : d.toLocaleString();
    }

    function ecoRenderStatus(data) {
      const inst = data.installation || {};
      const setText = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
      setText('eco-install-state', inst.label || String(inst.state || 'unknown').replace(/_/g, ' '));
      const versions = inst.versions || {};
      setText('eco-current-version', versions.appVersion ? 'v' + versions.appVersion : '—');
      setText('eco-schema-version', versions.schemaVersion ? versions.schemaVersion : 'Not recorded');
      setText('eco-storage-note', data.storageReady ? 'Protected storage ready' : 'Needs administrator review');
      const banner = document.getElementById('eco-state-banner');
      if (banner) {
        const bad = ['ambiguous', 'installation_incomplete', 'recovery_required', 'upgrade_failed', 'version_mismatch'].includes(inst.state);
        const warn = ['upgrade_in_progress', 'upgrade_available', 'not_installed'].includes(inst.state);
        banner.className = 'p-3.5 rounded-[10px] border text-xs ' + (bad ? 'border-red-200 bg-red-50 text-red-900' : (warn ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900'));
        const lockNote = inst.activeLock && inst.activeLock.runId ? ` Deployment in progress (${inst.activeLock.mode || 'operation'}), started ${ecoFmtDate(inst.activeLock.startedAt)}.` : (inst.staleLock ? ' A stale deployment lock requires administrator review before continuing.' : '');
        const reviewNote = inst.requiresAdminReview ? ' Administrator review is required before changes can be made.' : '';
        banner.innerHTML = `<strong class="block text-sm mb-0.5">${ecoEsc(inst.label || 'Installation state')}</strong><span>${ecoEsc(inst.message || '')}${ecoEsc(lockNote + reviewNote)}</span>`;
      }
      const checksEl = document.getElementById('eco-checks-list');
      if (checksEl) {
        const checks = Array.isArray(inst.checks) ? inst.checks : [];
        checksEl.innerHTML = checks.length ? checks.map(c => `
          <div class="flex items-start gap-2 p-2.5 rounded-[10px] border ${c.ok ? 'border-emerald-200 bg-emerald-50/60' : 'border-amber-200 bg-amber-50/60'}">
            <span class="material-symbols-outlined text-[16px] ${c.ok ? 'text-emerald-600' : 'text-amber-600'}">${c.ok ? 'check_circle' : 'warning'}</span>
            <div class="min-w-0"><strong class="block text-slate-900">${ecoEsc(c.label || c.id || '')}</strong><span class="text-slate-600">${ecoEsc(c.detail || '')}</span></div>
          </div>`).join('') : '<div class="text-slate-400">No checks available.</div>';
      }
      const pendingEl = document.getElementById('eco-pending-list');
      if (pendingEl) {
        const pending = Array.isArray(inst.pendingMigrations) ? inst.pendingMigrations : [];
        pendingEl.innerHTML = pending.length ? pending.map(m => `<div class="px-3 py-2 flex flex-col sm:flex-row sm:items-center justify-between gap-1"><span class="font-mono text-[11px] text-slate-800">${ecoEsc(m.id)}</span><span class="text-[11px] text-slate-500">${ecoEsc(m.description || '')}${m.reason ? ' — ' + ecoEsc(m.reason) : ''}</span></div>`).join('') : '<div class="px-3 py-2.5 text-slate-400">No pending migrations. Current database schema matches the release catalog.</div>';
      }
      const note = document.getElementById('eco-upload-note');
      if (note && data.limits) note.textContent = `Upload limit: ${Number(data.limits.maxUploadMb || 0)} MB. Packages are scanned for unsafe paths, executables, protected files and runtime compatibility before any change.`;
      ecoUpdateRepairOptions(Array.isArray(data.uploads) ? data.uploads : []);
    }

    function ecoUpdateRepairOptions(uploads) {
      const select = document.getElementById('repair-upload-id');
      if (!select) return;
      const current = select.value;
      select.innerHTML = '<option value="">— Repair code, schema and database only (no package) —</option>' + uploads.map(u => `<option value="${ecoEsc(u.uploadId || '')}">${ecoEsc(u.originalName || 'release.zip')}${u.version ? ' · v' + ecoEsc(u.version) : ''}</option>`).join('');
      if (current && Array.from(select.options).some(o => o.value === current)) select.value = current;
    }

    function ecoRenderUploads(uploads) {
      const el = document.getElementById('eco-uploads-list');
      if (!el) return;
      if (!uploads.length) { el.innerHTML = '<div class="text-slate-400">No uploaded release packages yet.</div>'; return; }
      el.innerHTML = uploads.map(u => `
        <div class="p-3 rounded-[10px] border border-slate-200 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div class="min-w-0">
            <div class="font-semibold text-slate-900 truncate">${ecoEsc(u.originalName || 'release.zip')} ${u.version ? '<span class="text-slate-500 font-normal">v' + ecoEsc(u.version) + '</span>' : ''}</div>
            <div class="text-[10px] text-slate-500">${ecoEsc(u.uploadId || '')} · ${ecoFmtDate(u.uploadedAt)} · ${(Number(u.sizeBytes || 0) / 1048576).toFixed(2)} MB</div>
          </div>
          <div class="flex items-center gap-2 shrink-0 flex-wrap">
            ${ecoBadge(u.status || 'validated')}
            ${u.zipPresent ? `<button type="button" onclick="ecoPreviewUpload('${ecoEsc(u.uploadId || '')}')" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 border border-slate-300 rounded-[10px] text-[11px] font-semibold text-slate-700">Preview</button>` : '<span class="text-[11px] text-slate-400">ZIP unavailable</span>'}
          </div>
        </div>`).join('');
    }

    function ecoRenderReleases(releases) {
      const el = document.getElementById('eco-releases-list');
      if (!el) return;
      if (!releases.length) { el.innerHTML = '<div class="text-slate-400">No previous release snapshots recorded yet.</div>'; return; }
      el.innerHTML = releases.map(r => `
        <div class="p-3 rounded-[10px] border border-slate-200 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div class="min-w-0">
            <div class="font-semibold text-slate-900">${ecoEsc(r.releaseId || '')}</div>
            <div class="text-[10px] text-slate-500">${ecoFmtDate(r.createdAt)} ${r.appVersion ? '· v' + ecoEsc(r.appVersion) : ''} · ${Number(r.fileCount || 0)} file(s)</div>
          </div>
          <button type="button" onclick="ecoRestoreRelease('${ecoEsc(r.releaseId || '')}')" class="px-2.5 py-1 bg-amber-50 hover:bg-amber-100 border border-amber-300 rounded-[10px] text-[11px] font-semibold text-amber-900 shrink-0">Restore Previous Release…</button>
        </div>`).join('');
    }

    function ecoRenderBackups(backups) {
      const el = document.getElementById('eco-backups-list');
      if (!el) return;
      if (!backups.length) { el.innerHTML = '<div class="text-slate-400">No verified backups yet. Create one before repair or reset.</div>'; return; }
      el.innerHTML = backups.map(b => `
        <div class="p-3 rounded-[10px] border border-slate-200 bg-white flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div class="min-w-0">
            <div class="font-semibold text-slate-900">${ecoEsc(b.backupId || '')}</div>
            <div class="text-[10px] text-slate-500">${ecoEsc(String(b.backupType || 'backup').replace(/_/g, ' '))} · ${ecoFmtDate(b.createdAt)} ${b.appVersion ? '· v' + ecoEsc(b.appVersion) : ''}</div>
          </div>
          <div class="flex items-center gap-2 shrink-0 flex-wrap">
            ${ecoBadge(b.verified ? 'verified' : 'pending')}
            <button type="button" onclick="ecoVerifyBackup('${ecoEsc(b.backupId || '')}')" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 border border-slate-300 rounded-[10px] text-[11px] font-semibold text-slate-700">Verify</button>
            <button type="button" onclick="ecoOpenRestoreBackup('${ecoEsc(b.backupId || '')}')" class="px-2.5 py-1 bg-red-50 hover:bg-red-100 border border-red-300 rounded-[10px] text-[11px] font-semibold text-red-800">Restore…</button>
          </div>
        </div>`).join('');
    }

    function ecoRenderRuns(runs) {
      const el = document.getElementById('eco-runs-list');
      if (!el) return;
      if (!runs.length) { el.innerHTML = '<div class="text-slate-400">No deployment runs recorded yet.</div>'; return; }
      el.innerHTML = runs.slice(0, 10).map(r => `
        <div class="p-3 rounded-[10px] border border-slate-200 bg-white space-y-1">
          <div class="flex flex-wrap items-center gap-2">
            <strong class="text-slate-900">${ecoEsc(r.runId || r.id || '')}</strong>
            ${ecoBadge(r.status || 'unknown')}
            <span class="text-[10px] text-slate-500">${ecoEsc(String(r.mode || '').replace(/_/g, ' '))} ${r.fromVersion ? '· v' + ecoEsc(r.fromVersion) + (r.toVersion ? ' → v' + ecoEsc(r.toVersion) : '') : ''} · ${ecoFmtDate(r.startedAt)}</span>
          </div>
          <div class="text-[11px] text-slate-700">${ecoEsc(r.summary || '')}</div>
          ${r.errorMessage ? `<div class="text-[11px] text-red-700">${ecoEsc(r.errorMessage)}</div>` : ''}
          ${ecoRenderStepList(r.steps || [])}
        </div>`).join('');
    }

    function ecoRenderLogs(logs) {
      const el = document.getElementById('eco-logs-list');
      if (!el) return;
      if (!logs.length) { el.innerHTML = '<div class="text-slate-400">No deployment log entries yet.</div>'; return; }
      el.innerHTML = logs.slice(-100).map(e => {
        const d = e.data && typeof e.data === 'object' ? JSON.stringify(e.data) : String(e.data || '');
        return `<div class="whitespace-pre-wrap break-words"><span class="text-slate-400">${ecoEsc(e.at || '')}</span> <strong>${ecoEsc(e.event || '')}</strong> ${ecoEsc(d.slice(0, 400))}</div>`;
      }).join('');
    }

    async function ecoRefreshStatus() {
      try {
        const { res, data } = await ecoApiFetch('/api/deployment/status', { method: 'GET' });
        if (!res.ok || !data.success) {
          const msg = data.error || 'Unable to load deployment status.';
          const banner = document.getElementById('eco-state-banner');
          if (banner) { banner.className = 'p-3.5 rounded-[10px] border text-xs border-red-200 bg-red-50 text-red-900'; banner.textContent = msg; }
          return false;
        }
        ecoStateData = data;
        ecoRenderStatus(data);
        ecoRenderUploads(Array.isArray(data.uploads) ? data.uploads : []);
        ecoRenderReleases(Array.isArray(data.releases) ? data.releases : []);
        ecoRenderBackups(Array.isArray(data.backups) ? data.backups : []);
        ecoRenderRuns(Array.isArray(data.runs) ? data.runs : []);
        ecoRenderLogs(Array.isArray(data.logs) ? data.logs : []);
        if (ecoPreviewData && ecoPreviewUploadId) ecoRenderPreview();
        return true;
      } catch (e) {
        const banner = document.getElementById('eco-state-banner');
        if (banner) { banner.className = 'p-3.5 rounded-[10px] border text-xs border-red-200 bg-red-50 text-red-900'; banner.textContent = 'Network error while loading deployment status. Refresh and try again.'; }
        return false;
      }
    }

    function ecoRenderPreview() {
      const el = document.getElementById('eco-preview');
      const btn = document.getElementById('eco-deploy-btn');
      if (!el) return;
      if (!ecoPreviewData) {
        el.innerHTML = 'Upload or select a validated package to preview changes.';
        if (btn) btn.classList.add('hidden');
        return;
      }
      const p = ecoPreviewData;
      const pkg = p.package || {};
      const cur = p.current || {};
      const blocking = Array.isArray(p.blocking) ? p.blocking : (Array.isArray(p.blockingIssues) ? p.blockingIssues : []);
      const migrations = Array.isArray(p.migrationPreview) ? p.migrationPreview : (Array.isArray(p.migrations) ? p.migrations : []);
      const warnings = Array.isArray(p.warnings) ? p.warnings : [];
      el.innerHTML = `
        <div class="space-y-2">
          <div class="grid grid-cols-2 gap-2 text-[11px]">
            <div class="p-2 rounded-[10px] bg-slate-50 border border-slate-200"><span class="block text-slate-400 text-[10px]">Uploaded package</span><strong>v${ecoEsc(pkg.version || p.version || '—')}</strong><span class="block text-slate-500">${Number(pkg.fileCount || p.fileCount || 0)} files</span></div>
            <div class="p-2 rounded-[10px] bg-slate-50 border border-slate-200"><span class="block text-slate-400 text-[10px]">Currently installed</span><strong>v${ecoEsc(cur.version || '—')}</strong><span class="block text-slate-500">${ecoEsc(cur.schemaVersion ? 'Schema ' + cur.schemaVersion : 'Schema not recorded')}</span></div>
          </div>
          <div class="flex items-center gap-2">${ecoBadge(p.canDeploy ? 'ready' : 'blocked')} <span class="text-[11px] text-slate-600">${ecoEsc(p.canDeploy ? 'Ready to deploy with backup and rollback protection.' : (blocking[0] && (blocking[0].reason || blocking[0].message)) || 'Resolve blocking checks before deployment.')}</span></div>
          ${blocking.length ? `<div class="p-2.5 rounded-[10px] border border-red-200 bg-red-50 text-red-800 text-[11px]"><strong>Blocking issues:</strong> ${blocking.map(b => ecoEsc(b.reason || b.message || b)).join('; ')}</div>` : ''}
          ${warnings.length ? `<div class="p-2.5 rounded-[10px] border border-amber-200 bg-amber-50 text-amber-900 text-[11px]"><strong>Warnings:</strong> ${warnings.map(w => ecoEsc(w)).join('; ')}</div>` : ''}
          ${migrations.length ? `<div class="text-[11px]"><strong>Planned migrations:</strong> ${migrations.map(m => ecoEsc(m.id || m)).join(', ')}</div>` : '<div class="text-[11px] text-slate-500">No new database migrations required.</div>'}
        </div>`;
      if (btn) {
        btn.classList.toggle('hidden', !ecoPreviewUploadId);
        btn.disabled = !(p.canDeploy);
      }
    }

    function ecoGoTab(index) {
      const root = document.getElementById('ecosystem-timeline');
      if (!root) return;
      root.querySelectorAll('[data-eco-step]').forEach(li => {
        const idx = String(li.getAttribute('data-eco-step'));
        const active = idx === String(index);
        li.dataset.state = active ? 'active' : 'future';
        const btn = document.getElementById('eco-tab-' + idx);
        const panel = document.getElementById('eco-panel-' + idx);
        if (btn) {
          btn.setAttribute('aria-expanded', active ? 'true' : 'false');
          const chev = btn.querySelector('.setup-step-chevron');
          if (chev) chev.classList.toggle('rotate-180', active);
        }
        if (panel) { panel.hidden = !active; panel.classList.toggle('hidden', !active); }
      });
    }

    async function ecoPreviewUpload(uploadId) {
      if (!uploadId || ecoBusy) return;
      ecoBusy = true;
      try {
        const { res, data } = await ecoJsonFetch('/api/deployment/preview', { uploadId });
        if (!res.ok || !data.success) {
          ecoPreviewData = null; ecoPreviewUploadId = ''; ecoRenderPreview();
          const p = data.preview || {};
          const errs = Array.isArray(p.errors) ? p.errors.join(' ') : '';
          ecoResultBox('eco-deploy-result', false, (data.error || 'Release preview failed.') + (errs ? ' ' + errs : ''));
          return;
        }
        ecoPreviewData = data.preview || null;
        ecoPreviewUploadId = uploadId;
        ecoRenderPreview();
        ecoGoTab(2);
      } catch (e) {
        ecoResultBox('eco-deploy-result', false, 'Network error while previewing the release package.');
      } finally {
        ecoBusy = false;
      }
    }

    async function ecoUploadRelease() {
      if (ecoBusy) return;
      const input = document.getElementById('eco-release-file');
      const file = input && input.files && input.files[0];
      const passEl = document.getElementById('eco-release-password');
      const password = passEl ? String(passEl.value || '') : '';
      if (!file) { ecoResultBox('eco-deploy-result', false, 'Select a release ZIP file first.'); return; }
      if (!/\.zip$/i.test(file.name)) { ecoResultBox('eco-deploy-result', false, 'Only .zip release archives are accepted.'); return; }
      if (!password) { ecoResultBox('eco-deploy-result', false, 'Re-enter your administrator password to authorise this upload.'); return; }
      ecoBusy = true;
      const btn = document.getElementById('eco-upload-btn');
      if (btn) btn.disabled = true;
      let uploadedId = '';
      try {
        const fd = new FormData();
        fd.append('release', file);
        fd.append('confirmPassword', password);
        const { res, data } = await ecoApiFetch('/api/deployment/upload', { method: 'POST', body: fd });
        if (!res.ok || !data.success) {
          const errs = data.validation && Array.isArray(data.validation.errors) ? data.validation.errors.join(' ') : '';
          ecoResultBox('eco-deploy-result', false, (data.error || 'Release package upload failed.') + (errs ? ' ' + errs : ''));
          return;
        }
        if (input) input.value = '';
        if (passEl) passEl.value = '';
        ecoResultBox('eco-deploy-result', true, data.message || 'Release package uploaded and validated.');
        await ecoRefreshStatus();
        uploadedId = data.uploadId || '';
      } catch (e) {
        ecoResultBox('eco-deploy-result', false, 'Network error while uploading the release package.');
      } finally {
        if (btn) btn.disabled = false;
        ecoBusy = false;
      }
      if (uploadedId) await ecoPreviewUpload(uploadedId);
    }

    async function ecoDeploySelected() {
      if (ecoBusy || !ecoPreviewUploadId) return;
      const passEl = document.getElementById('eco-release-password');
      const password = passEl ? String(passEl.value || '') : '';
      if (!password) { ecoResultBox('eco-deploy-result', false, 'Re-enter your administrator password to authorise deployment.'); return; }
      if (ecoPreviewData && !ecoPreviewData.canDeploy) { ecoResultBox('eco-deploy-result', false, 'Resolve the blocking checks in the preview before starting deployment.'); return; }
      if (!window.confirm('Deploy this validated release package? A verified backup and previous-release snapshot are created first. Previous code is restored automatically if health checks fail.')) return;
      ecoBusy = true;
      const btn = document.getElementById('eco-deploy-btn');
      if (btn) btn.disabled = true;
      try {
        const uploadId = ecoPreviewUploadId;
        const { res, data } = await ecoJsonFetch('/api/deployment/deploy', {
          uploadId,
          confirmUpgrade: true,
          confirmPassword: password
        });
        if (!res.ok || !data.success) {
          const dep = data.deploy || {};
          const extra = dep.recommendedRecovery ? ` Recommended recovery: ${dep.recommendedRecovery}` : '';
          ecoResultBox('eco-deploy-result', false, (data.message || data.error || dep.error || 'Deployment did not complete.') + extra);
        } else {
          ecoResultBox('eco-deploy-result', true, data.message || 'Deployment completed successfully.');
        }
        ecoPreviewData = null; ecoPreviewUploadId = '';
        ecoRenderPreview();
        if (passEl) passEl.value = '';
        await ecoRefreshStatus();
      } catch (e) {
        ecoResultBox('eco-deploy-result', false, 'Network error while deploying the release package.');
      } finally {
        ecoBusy = false;
        const btn2 = document.getElementById('eco-deploy-btn');
        if (btn2) btn2.disabled = !(ecoPreviewData && ecoPreviewData.canDeploy);
      }
    }

    async function ecoCreateBackup() {
      if (ecoBusy) return;
      const passEl = document.getElementById('eco-backup-password');
      const password = passEl ? String(passEl.value || '') : '';
      if (!password) { ecoResultBox('eco-backup-result', false, 'Re-enter your administrator password to create a verified backup.'); return; }
      ecoBusy = true;
      try {
        const { res, data } = await ecoJsonFetch('/api/deployment/backup', { confirmPassword: password });
        if (!res.ok || !data.success) {
          ecoResultBox('eco-backup-result', false, data.error || 'Backup could not be completed.');
          return;
        }
        ecoResultBox('eco-backup-result', true, data.message || 'Verified backup created safely outside the webroot.');
        if (passEl) passEl.value = '';
        await ecoRefreshStatus();
      } catch (e) {
        ecoResultBox('eco-backup-result', false, 'Network error while creating a verified backup.');
      } finally {
        ecoBusy = false;
      }
    }

    async function ecoVerifyBackup(backupId) {
      if (!backupId || ecoBusy) return;
      ecoBusy = true;
      try {
        const { res, data } = await ecoJsonFetch('/api/deployment/backups/verify', { backupId });
        const v = data.verification || {};
        if (!res.ok || !data.success) {
          const errs = Array.isArray(v.errors) ? v.errors.join(' ') : '';
          ecoResultBox('eco-backup-result', false, (data.error || data.message || 'Backup verification failed.') + (errs ? ' ' + errs : ''));
          return;
        }
        ecoResultBox('eco-backup-result', true, data.message || 'Backup integrity verified successfully.');
        await ecoRefreshStatus();
      } catch (e) {
        ecoResultBox('eco-backup-result', false, 'Network error while verifying the backup.');
      } finally {
        ecoBusy = false;
      }
    }

    function ecoOpenRestoreBackup(backupId) {
      const el = document.getElementById('eco-backup-result');
      if (!el) return;
      el.className = 'p-3.5 rounded-[10px] text-xs border bg-red-50 border-red-200 text-red-900 space-y-2';
      el.innerHTML = `
        <div class="font-bold">Restore verified backup ${ecoEsc(backupId)}</div>
        <p>Restoring replaces live database state from this verified backup and creates a verified pre-restore safety backup first. This maintenance operation requires step-up authentication and the exact confirmation phrase.</p>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
          <div><label class="block text-[11px] font-semibold mb-1" for="eco-restore-password">Administrator password (step-up)</label><input type="password" id="eco-restore-password" autocomplete="current-password" class="w-full font-mono" /></div>
          <div><label class="block text-[11px] font-semibold mb-1" for="eco-restore-phrase">Type RESTORE VERIFIED BACKUP</label><input type="text" id="eco-restore-phrase" autocomplete="off" placeholder="RESTORE VERIFIED BACKUP" class="w-full font-mono" /></div>
        </div>
        <label class="flex items-start gap-2"><input type="checkbox" id="eco-restore-auth" class="mt-0.5" /><span>I explicitly authorise restoring this verified backup.</span></label>
        <div class="flex flex-wrap items-center gap-2">
          <button type="button" onclick="ecoConfirmRestoreBackup('${ecoEsc(backupId)}')" class="px-3 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-[10px]">Restore Verified Backup</button>
          <button type="button" onclick="document.getElementById('eco-backup-result').classList.add('hidden')" class="px-3 py-2 bg-white border border-slate-300 rounded-[10px] font-semibold text-xs text-slate-700">Cancel</button>
        </div>`;
      el.classList.remove('hidden');
    }

    async function ecoConfirmRestoreBackup(backupId) {
      if (!backupId || ecoBusy) return;
      const password = String(document.getElementById('eco-restore-password')?.value || '');
      const phrase = String(document.getElementById('eco-restore-phrase')?.value || '').trim().toUpperCase();
      const auth = !!document.getElementById('eco-restore-auth')?.checked;
      if (!auth || phrase !== 'RESTORE VERIFIED BACKUP' || !password) {
        ecoResultBox('eco-backup-result', false, 'Tick explicit authorisation, type RESTORE VERIFIED BACKUP exactly, and re-enter your administrator password.');
        return;
      }
      if (!window.confirm('Restore this verified backup? A pre-restore safety backup will be created first.')) return;
      ecoBusy = true;
      try {
        const { res, data } = await ecoJsonFetch('/api/deployment/restore-backup', {
          backupId, confirmPassword: password, explicitAuthorised: true, confirmPhrase: phrase
        });
        if (!res.ok || !data.success) {
          ecoResultBox('eco-backup-result', false, data.message || data.error || 'Backup restore failed.');
          return;
        }
        ecoResultBox('eco-backup-result', true, data.message || 'Verified backup restored.');
        await ecoRefreshStatus();
      } catch (e) {
        ecoResultBox('eco-backup-result', false, 'Network error while restoring the verified backup.');
      } finally {
        ecoBusy = false;
      }
    }

    async function ecoRestoreRelease(releaseId) {
      if (!releaseId || ecoBusy) return;
      const passEl = document.getElementById('eco-release-password');
      const password = passEl ? String(passEl.value || '') : '';
      if (!password) { ecoResultBox('eco-deploy-result', false, 'Enter your administrator password in the Release Package Deployment panel to restore a previous release.'); ecoGoTab(2); return; }
      if (!window.confirm('Restore the previous release code snapshot? Current code files are replaced; protected configuration, secrets and uploads are preserved. Databases are not restored automatically.')) return;
      ecoBusy = true;
      try {
        const { res, data } = await ecoJsonFetch('/api/deployment/restore-release', {
          releaseId, confirmRestore: true, confirmPassword: password
        });
        if (!res.ok || !data.success) {
          ecoResultBox('eco-deploy-result', false, data.message || data.error || 'Previous release restore failed.');
          return;
        }
        ecoResultBox('eco-deploy-result', true, data.message || 'Previous release restored.');
        if (passEl) passEl.value = '';
        await ecoRefreshStatus();
      } catch (e) {
        ecoResultBox('eco-deploy-result', false, 'Network error while restoring the previous release.');
      } finally {
        ecoBusy = false;
      }
    }

    async function ecoSetupAction(action, body, resultId) {
      const res = await fetch('setup?action=' + encodeURIComponent(action), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
        body: body.toString()
      });
      let data = {};
      try { data = await res.json(); } catch (_) { data = {}; }
      return { res, data };
    }

    async function ecoRunRepair(event) {
      if (event) event.preventDefault();
      if (ecoBusy) return false;
      const password = String(document.getElementById('eco-repair-password')?.value || '');
      const auth = !!document.getElementById('eco-repair-auth')?.checked;
      const phrase = String(document.getElementById('eco-repair-phrase')?.value || '').trim();
      const uploadId = String(document.getElementById('repair-upload-id')?.value || '');
      if (!auth) { ecoResultBox('eco-repair-result', false, 'Tick the explicit authorisation checkbox before running overwrite repair.'); return false; }
      if (phrase !== 'REPAIR AND UPDATE') { ecoResultBox('eco-repair-result', false, 'Type REPAIR AND UPDATE exactly to confirm overwrite repair.'); return false; }
      if (!password) { ecoResultBox('eco-repair-result', false, 'Re-enter your administrator password for step-up authentication.'); return false; }
      const body = new URLSearchParams();
      body.set('csrf_token', __OxyFit_SETUP_CSRF);
      body.set('confirm_password', password);
      body.set('explicit_authorised', '1');
      body.set('confirm_phrase', phrase);
      if (uploadId) body.set('repair_upload_id', uploadId);
      ecoBusy = true;
      const btn = document.getElementById('eco-repair-submit');
      if (btn) btn.disabled = true;
      try {
        const { res, data } = await ecoSetupAction('repair', body, 'eco-repair-result');
        const result = data.result || {};
        if (!res.ok || !data.success) {
          const rec = result.recommendedRecovery ? ` Recommended recovery: ${result.recommendedRecovery}` : '';
          ecoResultBox('eco-repair-result', false, (data.message || data.error || 'Overwrite repair failed.') + rec, ecoRenderStepList(result.steps || []));
        } else {
          const extra = ecoRenderChanges(result.changes || {}) + (result.backupId ? `<div class="mt-2 text-[11px]">Verified pre-repair backup: <strong class="font-mono">${ecoEsc(result.backupId)}</strong></div>` : '') + ecoRenderStepList(result.steps || []);
          ecoResultBox('eco-repair-result', true, data.message || 'Overwrite repair completed.', extra);
          const passEl = document.getElementById('eco-repair-password'); if (passEl) passEl.value = '';
          const phraseEl = document.getElementById('eco-repair-phrase'); if (phraseEl) phraseEl.value = '';
          const authEl = document.getElementById('eco-repair-auth'); if (authEl) authEl.checked = false;
          await ecoRefreshStatus();
        }
      } catch (e) {
        ecoResultBox('eco-repair-result', false, 'Network error while running overwrite repair.');
      } finally {
        if (btn) btn.disabled = false;
        ecoBusy = false;
      }
      return false;
    }

    function ecoResetDemoToggle() {
      const demo = document.getElementById('reset-is-demo');
      const url = document.getElementById('reset-app-url');
      if (!demo || !url) return;
      if (demo.checked) {
        url.value = 'https://demo.oxyfit.app';
        url.readOnly = true;
      } else {
        url.readOnly = false;
        if (url.value === 'https://demo.oxyfit.app') url.value = '';
      }
    }

    function ecoResetCategoryChanged() {
      const sel = document.getElementById('reset-business-category');
      const box = document.getElementById('reset-martial-modules');
      if (!sel || !box) return;
      const val = String(sel.value || '').toLowerCase();
      const isMartial = val === 'martial_arts' || val === 'karate' || val === 'martial';
      box.style.display = isMartial ? '' : 'none';
      ['reset-module-admissions', 'reset-module-exams'].forEach(id => {
        const chk = document.getElementById(id);
        if (!chk) return;
        chk.disabled = !isMartial && id === 'reset-module-exams';
        if (!isMartial && id === 'reset-module-admissions') chk.checked = false;
        if (!isMartial && id === 'reset-module-exams') chk.checked = false;
      });
    }
    window.ecoResetCategoryChanged = ecoResetCategoryChanged;

    async function ecoRunReset(event) {
      if (event) event.preventDefault();
      if (ecoBusy || ecoResetCompleted) return false;
      const ack = !!document.getElementById('reset-acknowledge')?.checked;
      const auth = !!document.getElementById('reset-explicit-auth')?.checked;
      const phrase = String(document.getElementById('eco-reset-phrase')?.value || '').trim();
      const password = String(document.getElementById('eco-reset-password')?.value || '');
      if (!ack) { ecoResultBox('eco-reset-result', false, 'Acknowledge that clean reset permanently deletes all tenant/business data.'); return false; }
      if (!auth) { ecoResultBox('eco-reset-result', false, 'Tick explicit platform administrator authorisation before clean reset.'); return false; }
      if (phrase !== 'CLEAN RESET ALL DATA') { ecoResultBox('eco-reset-result', false, 'Type CLEAN RESET ALL DATA exactly to confirm this destructive action.'); return false; }
      if (!password) { ecoResultBox('eco-reset-result', false, 'Re-enter your administrator password for step-up authentication.'); return false; }
      if (!window.confirm('Clean reset permanently drops all database tables and rebuilds a clean schema after creating and verifying a pre-reset backup. Continue?')) return false;
      const body = new URLSearchParams();
      body.set('csrf_token', __OxyFit_SETUP_CSRF);
      body.set('confirm_password', password);
      body.set('explicit_authorised', '1');
      body.set('reset_acknowledge', '1');
      body.set('confirm_phrase', phrase);
      const map = {
        reset_root_email: 'reset-root-email',
        reset_admin_email: 'reset-admin-email', reset_admin_pass: 'reset-admin-pass',
        reset_org_name: 'reset-org-name', reset_org_code: 'reset-org-code', reset_app_title: 'reset-app-title',
        reset_business_category: 'reset-business-category', reset_app_url: 'reset-app-url'
      };
      Object.keys(map).forEach(key => {
        const el = document.getElementById(map[key]);
        if (el) body.set(key, String(el.value || '').trim());
      });
      if (document.getElementById('reset-is-demo')?.checked) body.set('reset_is_demo', '1');
      if (document.getElementById('reset-module-admissions')?.checked) body.append('reset_modules[]', 'admissions');
      if (document.getElementById('reset-module-exams')?.checked) body.append('reset_modules[]', 'exams');
      ecoBusy = true;
      const btn = document.getElementById('eco-reset-submit');
      if (btn) btn.disabled = true;
      try {
        const { res, data } = await ecoSetupAction('clean_reset', body, 'eco-reset-result');
        const result = data.result || {};
        if (!res.ok || !data.success) {
          const rec = result.recommendedRecovery ? ` Recommended recovery: ${result.recommendedRecovery}` : '';
          ecoResultBox('eco-reset-result', false, (data.message || data.error || 'Clean reset failed.') + rec, ecoRenderStepList(result.steps || []));
        } else {
          ecoResetCompleted = true;
          const extra = `${result.backupId ? `<div class="mt-2 text-[11px]">Verified pre-reset backup: <strong class="font-mono">${ecoEsc(result.backupId)}</strong></div>` : ''}${result.droppedTableCount !== undefined ? `<div class="mt-1 text-[11px]">Tables dropped: ${Number(result.droppedTableCount) || 0} · Clean tables rebuilt: ${Number(result.tableCount) || 0}</div>` : ''}<div class="mt-2 text-[11px]">Built-in accounts were re-provisioned with permanent identities (platform administrator <strong>root</strong> / name <strong>ROOT</strong>; administrator <strong>admin</strong> / name <strong>Administrator</strong>) using supplied passwords or platform defaults.</div>${ecoRenderStepList(result.steps || [])}<div class="mt-2 text-[11px]">You have been signed out. <a href="./" class="underline font-semibold">Sign in again</a></div>`;
          ecoResultBox('eco-reset-result', true, data.message || 'Clean reset completed.', extra);
          ['reset-admin-pass', 'eco-reset-password', 'eco-reset-phrase'].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });
          document.getElementById('reset-acknowledge').checked = false;
          document.getElementById('reset-explicit-auth').checked = false;
        }
      } catch (e) {
        ecoResultBox('eco-reset-result', false, 'Network error while running clean reset. Check deployment state before retrying.');
      } finally {
        ecoBusy = false;
        if (btn) btn.disabled = false;
      }
      return false;
    }

    function ecoInit() {
      ecoCsrf = ecoReadCookie('oxyfit_csrf');
      ecoRefreshStatus();
    }
  </script>
</body>
</html>
