<?php
/**
 * Secure localhost development detection for OxyFit.
 *
 * Default ROOT/ADMIN dev passwords may ONLY be applied when this
 * function returns true. Detection uses request host + server address —
 * never a user-editable "I am local" flag alone.
 */

function oxyfitIsLoopbackHost(?string $host): bool {
    $host = strtolower(trim((string)$host));
    if ($host === '') {
        return false;
    }
    // Strip port
    if (substr_count($host, ':') === 1) {
        $host = explode(':', $host, 2)[0];
    } elseif (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $host, $m)) {
        $host = $m[1];
    }
    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
        return true;
    }
    // 127.0.0.0/8
    if (preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host)) {
        return true;
    }
    return false;
}

function oxyfitForwardingHeadersAreLoopbackOnly(): bool {
    $addresses = [];
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP'] as $h) {
        foreach (explode(',', (string)($_SERVER[$h] ?? '')) as $part) {
            if (trim($part) !== '') $addresses[] = trim($part);
        }
    }
    $forwarded = (string)($_SERVER['HTTP_FORWARDED'] ?? '');
    if ($forwarded !== '') {
        if (!preg_match_all('/\bfor=("?)\[?([^;,"\]]+)\]?\1/i', $forwarded, $m)) return false;
        foreach ($m[2] as $a) $addresses[] = $a;
        if (preg_match_all('/\bhost=("?)([^;,"]+)\1/i', $forwarded, $hm)) {
            foreach ($hm[2] as $fh) if (!oxyfitIsLoopbackHost($fh)) return false;
        }
    }
    foreach ($addresses as $a) {
        if (!oxyfitIsLoopbackHost($a)) return false;
    }
    foreach (explode(',', (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? '')) as $fh) {
        if (trim($fh) !== '' && !oxyfitIsLoopbackHost(trim($fh))) return false;
    }
    return true;
}

/**
 * True only when both the HTTP Host and the server bind address look like loopback,
 * OR when running under PHP CLI built-in server bound to 127.0.0.1 / ::1.
 */
function oxyfitIsLocalDevelopmentEnvironment(): bool {
    // Explicit production override — never treat as local.
    $forceProd = strtolower(trim((string)(getenv('OXYFIT_ENV') ?: ($_ENV['OXYFIT_ENV'] ?? ''))));
    if (in_array($forceProd, ['production', 'prod', 'staging', 'live'], true)) {
        return false;
    }

    // Behind a same-host reverse proxy REMOTE_ADDR is loopback and Host is client-controlled, so a
    // forwarding header naming any non-loopback client or host means the real client may be remote.
    // Chains that only name loopback (local proxies, dev tooling, browser extensions) stay local;
    // a remote client cannot produce one because the proxy appends the address it actually saw.
    if (!oxyfitForwardingHeadersAreLoopbackOnly()) {
        return false;
    }

    $httpHost = (string)($_SERVER['HTTP_HOST'] ?? '');
    $serverName = (string)($_SERVER['SERVER_NAME'] ?? '');
    $serverAddr = (string)($_SERVER['SERVER_ADDR'] ?? '');
    $remoteAddr = (string)($_SERVER['REMOTE_ADDR'] ?? '');

    $hostOk = oxyfitIsLoopbackHost($httpHost) || oxyfitIsLoopbackHost($serverName);
    $addrOk = oxyfitIsLoopbackHost($serverAddr) || $serverAddr === '' || $serverAddr === '0.0.0.0';
    // Built-in PHP server often reports SERVER_ADDR as empty; require remote also loopback.
    $remoteOk = oxyfitIsLoopbackHost($remoteAddr) || php_sapi_name() === 'cli';

    if ($hostOk && $addrOk && $remoteOk) {
        return true;
    }

    // CLI / local tooling without HTTP context
    if (php_sapi_name() === 'cli' && empty($_SERVER['HTTP_HOST'])) {
        // Only allow when not marked production.
        return $forceProd === '' || $forceProd === 'local' || $forceProd === 'development' || $forceProd === 'dev';
    }

    return false;
}

/**
 * Relaxed sign-in rules for confirmed localhost development only: a 6-character minimum with no
 * complexity, history or development-password rules, and no multi-factor step for the built-in
 * root/admin accounts. Never applies off loopback, under OXYFIT_ENV=production/staging, or to the
 * test suites (OXYFIT_ENV=test), which keep the real policy.
 */
function oxyfitRelaxedLocalAuth(): bool {
    $env = strtolower(trim((string)(getenv('OXYFIT_ENV') ?: ($_ENV['OXYFIT_ENV'] ?? ''))));
    if (in_array($env, ['test', 'testing', 'ci'], true)) {
        return false;
    }
    return oxyfitIsLocalDevelopmentEnvironment();
}

const OXYFIT_RELAXED_LOCAL_MIN_LENGTH = 6;

/**
 * Local-only bootstrap passwords. Read from environment variables or the gitignored
 * config/local_dev_password.txt so plaintext never ships in the repository or release packages.
 * Supported file formats:
 *   - a single line: used for both root and admin (legacy format)
 *   - root=<password> / admin=<password> lines (optional default=<password>)
 *   - JSON object with root/admin/default keys
 * Account-specific environment variables: OXYFIT_LOCAL_DEV_ROOT_PASSWORD,
 * OXYFIT_LOCAL_DEV_ADMIN_PASSWORD (OXYFIT_LOCAL_DEV_PASSWORD remains the shared fallback).
 * Returns '' per account when not configured, which disables that default account entirely.
 */
function oxyfitLocalDevPasswords(): array {
    $out = ['root' => '', 'admin' => '', 'default' => ''];

    $envValue = static function (string $key): string {
        $v = getenv($key);
        if ($v !== false && trim((string)$v) !== '') {
            return trim((string)$v);
        }
        if (!empty($_ENV[$key])) {
            return trim((string)$_ENV[$key]);
        }
        return '';
    };

    $out['root'] = $envValue('OXYFIT_LOCAL_DEV_ROOT_PASSWORD');
    $out['admin'] = $envValue('OXYFIT_LOCAL_DEV_ADMIN_PASSWORD');
    $out['default'] = $envValue('OXYFIT_LOCAL_DEV_PASSWORD');

    $file = __DIR__ . '/../config/local_dev_password.txt';
    if (is_file($file) && is_readable($file)) {
        $raw = (string)file_get_contents($file);
        $trimmed = trim($raw);
        if ($trimmed !== '' && $trimmed[0] === '{') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                foreach (['root', 'admin', 'default'] as $key) {
                    if (isset($decoded[$key]) && is_scalar($decoded[$key]) && trim((string)$decoded[$key]) !== '') {
                        $out[$key] = trim((string)$decoded[$key]);
                    }
                }
            }
        } else {
            foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                if (strpos($line, '=') !== false) {
                    [$key, $val] = explode('=', $line, 2);
                    $key = strtolower(trim($key));
                    $val = trim($val);
                    if (in_array($key, ['root', 'admin', 'default'], true) && $val !== '') {
                        $out[$key] = $val;
                    }
                } elseif ($out['default'] === '') {
                    $out['default'] = $line;
                }
            }
        }
    }

    if ($out['root'] === '') {
        $out['root'] = $out['default'];
    }
    if ($out['admin'] === '') {
        $out['admin'] = $out['default'];
    }
    return $out;
}

/** Local-only bootstrap password for one account (or the shared default when no account is given). */
function oxyfitLocalDevDefaultPassword(?string $account = null): string {
    $passwords = oxyfitLocalDevPasswords();
    $key = strtolower(trim((string)$account));
    if ($key === 'root' || $key === 'admin') {
        return $passwords[$key];
    }
    if ($passwords['root'] !== '') {
        return $passwords['root'];
    }
    if ($passwords['admin'] !== '') {
        return $passwords['admin'];
    }
    return $passwords['default'];
}

/** True for the well-known dev bootstrap passwords (matched by SHA-256 so plaintext is not shipped) or configured ones. */
function oxyfitIsKnownDevDefaultPassword(string $password): bool {
    if ($password === '') {
        return false;
    }
    $fingerprints = [
        '912ba7aeefeb067fd5adee61453a32aa0a3f1e9762c5532ebbbb15cebca2b90a', // legacy root dev default
        '7060c4640fd24892a9000b5c47997dd97822551498c5cb25946b7f7d99835550', // legacy admin dev default
    ];
    $hash = hash('sha256', $password);
    foreach ($fingerprints as $fingerprint) {
        if (hash_equals($fingerprint, $hash)) {
            return true;
        }
    }
    $passwords = oxyfitLocalDevPasswords();
    foreach (['root', 'admin', 'default'] as $key) {
        if ($passwords[$key] !== '' && hash_equals($passwords[$key], $password)) {
            return true;
        }
    }
    return false;
}

/**
 * Apply localhost-only default credentials for root/admin when:
 * - Environment is confirmed local
 * - Account exists
 * - Account still has mustChangePassword OR was never given a custom password marker
 *
 * Returns notes for logging (never return the password to HTTP clients in production paths).
 */
function oxyfitEnsureLocalDevDefaultAccounts(PDO $pdo): array {
    if (!oxyfitIsLocalDevelopmentEnvironment()) {
        return ['applied' => false, 'reason' => 'not_localhost'];
    }
    // Explicit env credentials or test harness — never clobber with the dev default.
    $envFlag = strtolower(trim((string)(getenv('OXYFIT_ENV') ?: ($_ENV['OXYFIT_ENV'] ?? ''))));
    if (in_array($envFlag, ['test', 'testing', 'ci'], true)) {
        return ['applied' => false, 'reason' => 'test_env'];
    }
    $hasEnvRoot = (getenv('OXYFIT_ROOT_PASSWORD') !== false && trim((string)getenv('OXYFIT_ROOT_PASSWORD')) !== '')
        || (!empty($_ENV['OXYFIT_ROOT_PASSWORD']));
    $hasEnvAdmin = (getenv('OXYFIT_ADMIN_PASSWORD') !== false && trim((string)getenv('OXYFIT_ADMIN_PASSWORD')) !== '')
        || (!empty($_ENV['OXYFIT_ADMIN_PASSWORD']));
    if ($hasEnvRoot || $hasEnvAdmin) {
        return ['applied' => false, 'reason' => 'env_credentials_present'];
    }
    if (!function_exists('oxyfitHashPassword')) {
        require_once __DIR__ . '/security_policy.php';
    }
    $credentials = oxyfitLocalDevPasswords();
    if ($credentials['root'] === '' && $credentials['admin'] === '' && $credentials['default'] === '') {
        return ['applied' => false, 'reason' => 'no_local_dev_password_configured'];
    }
    $now = date('c');
    $applied = [];

    foreach ([['root', 'root_0'], ['admin', '1']] as [$username, $fallbackId]) {
        $plain = oxyfitLocalDevDefaultPassword($username);
        if ($plain === '') {
            continue;
        }
        $stmt = $pdo->prepare("SELECT id, username, role, password, mustChangePassword, passwordChangedAt FROM users WHERE LOWER(username) = ? LIMIT 1");
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            continue;
        }
        // Only set the well-known local password when:
        // - account still requires a change, OR
        // - marker is pending, OR
        // - marker never applied and password was never rotated (fresh/legacy local bootstrap).
        $must = (int)($row['mustChangePassword'] ?? 0) === 1;
        $neverRotated = empty($row['passwordChangedAt']);
        $markerKey = 'local_dev_default_' . $username;
        $marker = '';
        try {
            $mStmt = $pdo->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
            $mStmt->execute([$markerKey]);
            $marker = (string)$mStmt->fetchColumn();
        } catch (Throwable $e) {
        }
        if ($marker === 'applied') {
            continue;
        }
        if (!$must && $marker !== 'pending' && !($marker === '' && $neverRotated)) {
            continue;
        }
        $hash = oxyfitHashPassword($plain);
        $pdo->prepare("UPDATE users SET password = ?, mustChangePassword = 1, passwordChangedAt = NULL, updatedAt = ? WHERE id = ?")
            ->execute([$hash, $now, $row['id']]);
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql'
            ? "INSERT INTO config (`key`, `value`) VALUES (?, 'applied') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
            : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, 'applied')";
        $pdo->prepare($sql)->execute([$markerKey]);
        $applied[] = $username;
        if (function_exists('logAudit')) {
            logAudit('security', 'local_dev_default_password', 'user', $row['id'], "Localhost-only default password applied for @{$username} (must change on next login).", ['status' => 'success', 'environment' => 'localhost'], [
                'id' => $row['id'], 'username' => $username, 'role' => $row['role'] ?? $username, 'name' => $username
            ]);
        }
    }

    return ['applied' => !empty($applied), 'accounts' => $applied];
}
