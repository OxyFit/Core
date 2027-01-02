<?php
/**
 * OxyFit — configurable password policy, lockouts, password history, optional TOTP MFA,
 * and ROOT step-up authentication helpers.
 *
 * Defaults are production-safe. ROOT accounts use a stricter profile.
 * MFA is optional and off until explicitly enabled by ROOT.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/password_hashing.php';
require_once __DIR__ . '/localhost_dev.php';

function oxyfitDefaultPasswordPolicy(): array {
    return [
        'minLength' => 8,
        'rootMinLength' => 12,
        'requireUpper' => true,
        'requireLower' => true,
        'requireDigit' => true,
        'requireSpecial' => false,
        'rootRequireSpecial' => true,
        'historyCount' => 3,
        'rootHistoryCount' => 5,
        'maxFailedAttempts' => 10,
        'rootMaxFailedAttempts' => 5,
        'lockoutMinutes' => 15,
        'rootLockoutMinutes' => 30,
        'loginRateLimit' => 15,
        'rootLoginRateLimit' => 5,
        'loginRateWindowSeconds' => 300,
        'mfaEnabledGlobally' => false,
        'rootMfaRequired' => oxyfitMfaMandatoryByDefault(),
        'privilegedMfaRequired' => oxyfitMfaMandatoryByDefault(),
        'sessionIdleSeconds' => defined('OXYFIT_SESSION_IDLE_SECONDS') ? (int)OXYFIT_SESSION_IDLE_SECONDS : 28800,
        'stepUpSeconds' => 900,
    ];
}

function getPasswordPolicy(?PDO $db = null): array {
    $policy = oxyfitDefaultPasswordPolicy();
    try {
        $db = $db ?: getDB();
        if ($db) {
            $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'password_policy_json' LIMIT 1");
            $stmt->execute();
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    foreach ($policy as $k => $default) {
                        if (!array_key_exists($k, $decoded)) {
                            continue;
                        }
                        if (is_bool($default)) {
                            $policy[$k] = filter_var($decoded[$k], FILTER_VALIDATE_BOOLEAN);
                        } elseif (is_int($default)) {
                            $policy[$k] = max(0, (int)$decoded[$k]);
                        } else {
                            $policy[$k] = $decoded[$k];
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Fall back to defaults — never block auth on config read failure.
    }
    return $policy;
}

function savePasswordPolicy(PDO $db, array $updates, array $actor = []): array {
    $current = getPasswordPolicy($db);
    $allowed = array_keys(oxyfitDefaultPasswordPolicy());
    foreach ($allowed as $key) {
        if (!array_key_exists($key, $updates)) {
            continue;
        }
        $default = $current[$key];
        if (is_bool($default)) {
            $current[$key] = filter_var($updates[$key], FILTER_VALIDATE_BOOLEAN);
        } elseif (is_int($default)) {
            $current[$key] = max(0, (int)$updates[$key]);
        }
    }
    // Keep sane floors so policy cannot be weakened into a bypass.
    $current['minLength'] = max(8, (int)$current['minLength']);
    $current['rootMinLength'] = max($current['minLength'], (int)$current['rootMinLength']);
    $current['maxFailedAttempts'] = max(3, (int)$current['maxFailedAttempts']);
    $current['rootMaxFailedAttempts'] = max(3, (int)$current['rootMaxFailedAttempts']);
    $current['lockoutMinutes'] = max(5, (int)$current['lockoutMinutes']);
    $current['rootLockoutMinutes'] = max(5, (int)$current['rootLockoutMinutes']);
    $current['loginRateLimit'] = max(3, (int)$current['loginRateLimit']);
    $current['rootLoginRateLimit'] = max(3, (int)$current['rootLoginRateLimit']);
    $current['historyCount'] = min(20, max(0, (int)$current['historyCount']));
    $current['rootHistoryCount'] = min(20, max(0, (int)$current['rootHistoryCount']));
    $current['stepUpSeconds'] = max(60, (int)$current['stepUpSeconds']);

    $before = getPasswordPolicy($db);
    $raw = oxyfitSecurityPolicyRaw($db) ?? [];
    oxyfitSecurityPolicyWriteRaw($db, $current + (isset($raw['_meta']) ? ['_meta' => $raw['_meta']] : []));
    if (function_exists('logAudit')) {
        $changed = array_keys(array_diff_assoc(array_map('json_encode', $current), array_map('json_encode', $before)));
        logAudit('security', 'password_policy_updated', 'config', 'password_policy_json', 'ROOT updated platform password/security policy.', [
            'keys' => array_keys($updates),
            'before' => array_intersect_key($before, array_flip($changed)),
            'after' => array_intersect_key($current, array_flip($changed)),
        ], $actor);
    }
    return $current;
}

function oxyfitSecurityPolicyRaw(PDO $db): ?array {
    $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'password_policy_json' LIMIT 1");
    $stmt->execute();
    $raw = $stmt->fetchColumn();
    $stmt->closeCursor();
    if (!is_string($raw) || $raw === '') return null;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function oxyfitSecurityPolicyWriteRaw(PDO $db, array $policy): void {
    $sql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? "INSERT INTO config (`key`, `value`) VALUES ('password_policy_json', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
        : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES ('password_policy_json', ?)";
    $db->prepare($sql)->execute([json_encode($policy, JSON_UNESCAPED_UNICODE)]);
}

/**
 * Persists the effective policy the first time an installation runs this code, so later changes to
 * the code defaults never silently alter an existing installation. Returns true if a baseline was written.
 */
function oxyfitSecurityPolicyEnsureBaseline(PDO $db): bool {
    $raw = oxyfitSecurityPolicyRaw($db);
    if ($raw !== null && isset($raw['_meta'])) return false;
    $policy = getPasswordPolicy($db);
    $policy['_meta'] = ['baselineAt' => gmdate('c'), 'migrations' => []];
    oxyfitSecurityPolicyWriteRaw($db, $policy);
    return true;
}

/**
 * Controlled policy changes shipped with a release. Each entry runs once per installation, in order,
 * and is recorded and audited. Entries must only tighten or add settings, never reset tenant choices.
 * Format: id => ['description' => string, 'apply' => callable(array $policy): array]
 */
function oxyfitSecurityPolicyMigrations(): array {
    return [];
}

function oxyfitSecurityPolicyRunMigrations(PDO $db, ?array $migrations = null): array {
    $migrations = $migrations ?? oxyfitSecurityPolicyMigrations();
    oxyfitSecurityPolicyEnsureBaseline($db);
    $raw = oxyfitSecurityPolicyRaw($db) ?? [];
    $meta = is_array($raw['_meta'] ?? null) ? $raw['_meta'] : ['migrations' => []];
    $done = array_column((array)($meta['migrations'] ?? []), 'id');
    $applied = [];
    foreach ($migrations as $id => $m) {
        if (in_array($id, $done, true) || !is_callable($m['apply'] ?? null)) continue;
        $before = getPasswordPolicy($db);
        $after = array_intersect_key(($m['apply'])($before), oxyfitDefaultPasswordPolicy()) + $before;
        $meta['migrations'][] = ['id' => (string)$id, 'appliedAt' => gmdate('c')];
        oxyfitSecurityPolicyWriteRaw($db, $after + ['_meta' => $meta]);
        $applied[] = (string)$id;
        if (function_exists('logAudit')) {
            $changed = array_keys(array_diff_assoc(array_map('json_encode', $after), array_map('json_encode', $before)));
            logAudit('security', 'password_policy_migrated', 'config', 'password_policy_json', 'Security policy migration ' . $id . ': ' . (string)($m['description'] ?? ''), [
                'migration' => (string)$id,
                'before' => array_intersect_key($before, array_flip($changed)),
                'after' => array_intersect_key($after, array_flip($changed)),
            ], ['id' => 'system', 'username' => 'system', 'role' => 'system']);
        }
    }
    return $applied;
}

function oxyfitIsPasswordHash(string $stored): bool {
    return strpos($stored, '$2y$') === 0 || strpos($stored, '$argon2') === 0;
}

function oxyfitVerifyStoredPassword(string $plain, string $stored): bool {
    if ($stored === '') {
        return false;
    }
    if (oxyfitIsPasswordHash($stored)) {
        return password_verify($plain, $stored);
    }
    // Legacy plaintext upgrade path only — never accept empty.
    return hash_equals($stored, $plain);
}

/**
 * Validate password strength. $opts: forRoot (bool), username, name, email.
 * Returns ['valid'=>bool, 'error'=>string|null, 'policy'=>array]
 */
function validatePasswordAgainstPolicy(string $password, array $opts = [], ?PDO $db = null): array {
    // An explicit policy (the installer, before any database exists) avoids opening a connection.
    $policy = (isset($opts['policy']) && is_array($opts['policy'])) ? $opts['policy'] : getPasswordPolicy($db);
    if (!function_exists('oxyfitRelaxedLocalAuth')) {
        require_once __DIR__ . '/localhost_dev.php';
    }
    if (oxyfitRelaxedLocalAuth()) {
        $min = OXYFIT_RELAXED_LOCAL_MIN_LENGTH;
        return strlen($password) < $min
            ? ['valid' => false, 'error' => "Password must be at least {$min} characters long.", 'policy' => $policy]
            : ['valid' => true, 'error' => null, 'policy' => $policy];
    }
    $forRoot = !empty($opts['forRoot']);
    $minLen = $forRoot ? (int)$policy['rootMinLength'] : (int)$policy['minLength'];
    $requireSpecial = $forRoot ? !empty($policy['rootRequireSpecial']) : !empty($policy['requireSpecial']);

    if (strlen($password) < $minLen) {
        return ['valid' => false, 'error' => "Password must be at least {$minLen} characters long.", 'policy' => $policy];
    }
    if (!function_exists('oxyfitIsKnownDevDefaultPassword')) {
        require_once __DIR__ . '/localhost_dev.php';
    }
    if (oxyfitIsKnownDevDefaultPassword($password)) {
        return ['valid' => false, 'error' => 'This is a development password and cannot be used. Choose a different password.', 'policy' => $policy];
    }
    if (!empty($policy['requireUpper']) && !preg_match('/[A-Z]/', $password)) {
        return ['valid' => false, 'error' => 'Password must include at least one uppercase letter.', 'policy' => $policy];
    }
    if (!empty($policy['requireLower']) && !preg_match('/[a-z]/', $password)) {
        return ['valid' => false, 'error' => 'Password must include at least one lowercase letter.', 'policy' => $policy];
    }
    if (!empty($policy['requireDigit']) && !preg_match('/[0-9]/', $password)) {
        return ['valid' => false, 'error' => 'Password must include at least one number.', 'policy' => $policy];
    }
    if ($requireSpecial && !preg_match('/[^A-Za-z0-9]/', $password)) {
        return ['valid' => false, 'error' => 'Password must include at least one special character.', 'policy' => $policy];
    }

    // Reject passwords that embed the account username. Avoid short/common name or
    // email-local fragments (e.g. "north") that create false positives for valid passwords.
    $needles = [];
    $usernameNeedle = strtolower(trim((string)($opts['username'] ?? '')));
    if (strlen($usernameNeedle) >= 4) {
        $needles[] = $usernameNeedle;
    }
    $emailNeedle = strtolower(trim((string)($opts['email'] ?? '')));
    if ($emailNeedle !== '' && strpos($emailNeedle, '@') !== false) {
        $emailNeedle = explode('@', $emailNeedle, 2)[0];
    }
    if (strlen($emailNeedle) >= 8) {
        $needles[] = $emailNeedle;
    }
    $passLower = strtolower($password);
    foreach (array_unique($needles) as $n) {
        if ($n !== '' && strpos($passLower, $n) !== false) {
            return ['valid' => false, 'error' => 'Password must not contain your username.', 'policy' => $policy];
        }
    }

    return ['valid' => true, 'error' => null, 'policy' => $policy];
}

function oxyfitPasswordHistoryLimit(array $policy, bool $forRoot): int {
    return $forRoot ? (int)$policy['rootHistoryCount'] : (int)$policy['historyCount'];
}

function assertPasswordNotInHistory(PDO $db, string $userId, string $plainPassword, bool $forRoot = false): ?string {
    if (function_exists('oxyfitRelaxedLocalAuth') && oxyfitRelaxedLocalAuth()) {
        return null;
    }
    $policy = getPasswordPolicy($db);
    $limit = oxyfitPasswordHistoryLimit($policy, $forRoot);
    if ($limit <= 0 || $userId === '') {
        return null;
    }
    try {
        // Include current password hash as well.
        $hashes = [];
        $cur = $db->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
        $cur->execute([$userId]);
        $currentHash = (string)$cur->fetchColumn();
        if ($currentHash !== '') {
            $hashes[] = $currentHash;
        }
        $stmt = $db->prepare("SELECT passwordHash FROM password_history WHERE userId = ? ORDER BY createdAt DESC LIMIT " . (int)$limit);
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $h) {
            if (is_string($h) && $h !== '') {
                $hashes[] = $h;
            }
        }
        foreach ($hashes as $hash) {
            if (oxyfitIsPasswordHash($hash) && password_verify($plainPassword, $hash)) {
                return 'You cannot reuse a recently used password. Choose a new password.';
            }
        }
    } catch (Throwable $e) {
        // History table may not exist yet on very old installs mid-migration.
    }
    return null;
}

function recordPasswordHistory(PDO $db, string $userId, string $passwordHash): void {
    if ($userId === '' || $passwordHash === '') {
        return;
    }
    try {
        $id = function_exists('generateUuid') ? generateUuid('pwdh') : ('pwdh_' . bin2hex(random_bytes(8)));
        $db->prepare("INSERT INTO password_history (id, userId, passwordHash, createdAt) VALUES (?, ?, ?, ?)")
            ->execute([$id, $userId, $passwordHash, date('c')]);
        // Trim old rows beyond 20 to keep the table small.
        $keep = $db->prepare("SELECT id FROM password_history WHERE userId = ? ORDER BY createdAt DESC LIMIT 20");
        $keep->execute([$userId]);
        $keepIds = $keep->fetchAll(PDO::FETCH_COLUMN);
        if (count($keepIds) >= 20) {
            // nothing extra
        }
        $all = $db->prepare("SELECT id FROM password_history WHERE userId = ? ORDER BY createdAt DESC");
        $all->execute([$userId]);
        $ids = $all->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) > 20) {
            $drop = array_slice($ids, 20);
            $del = $db->prepare("DELETE FROM password_history WHERE id = ?");
            foreach ($drop as $dropId) {
                $del->execute([$dropId]);
            }
        }
    } catch (Throwable $e) {
        error_log('[PasswordHistory] ' . $e->getMessage());
    }
}

/**
 * Apply a validated password change: history + hash + optional mustChange clear.
 */
function oxyfitSetUserPassword(PDO $db, array $userRow, string $newPassword, array $opts = []): array {
    $forRoot = !empty($opts['forRoot']) || (function_exists('isRootUser') && isRootUser($userRow));
    $check = validatePasswordAgainstPolicy($newPassword, [
        'forRoot' => $forRoot,
        'username' => $userRow['username'] ?? '',
        'name' => $userRow['name'] ?? '',
        'email' => $userRow['email'] ?? '',
    ], $db);
    if (!$check['valid']) {
        return ['success' => false, 'error' => $check['error']];
    }
    $userId = (string)($userRow['id'] ?? '');
    $histErr = assertPasswordNotInHistory($db, $userId, $newPassword, $forRoot);
    if ($histErr) {
        return ['success' => false, 'error' => $histErr];
    }
    $oldHash = (string)($userRow['password'] ?? '');
    if ($oldHash !== '' && oxyfitIsPasswordHash($oldHash)) {
        recordPasswordHistory($db, $userId, $oldHash);
    }
    $newHash = oxyfitHashPassword($newPassword);
    $now = date('c');
    $mustChange = array_key_exists('mustChangePassword', $opts) ? ((int)!empty($opts['mustChangePassword'])) : 0;
    $db->prepare("UPDATE users SET password = ?, mustChangePassword = ?, passwordChangedAt = ?, updatedAt = ? WHERE id = ?")
        ->execute([$newHash, $mustChange, $now, $now, $userId]);
    oxyfitClearLoginFailures($db, $userId);
    return ['success' => true, 'hash' => $newHash];
}

function oxyfitIsAccountLocked(array $user): bool {
    $until = trim((string)($user['lockedUntil'] ?? ''));
    if ($until === '') {
        return false;
    }
    $ts = strtotime($until);
    return $ts !== false && $ts > time();
}

function oxyfitRegisterLoginFailure(PDO $db, array $user): array {
    $policy = getPasswordPolicy($db);
    $forRoot = function_exists('isRootUser') && isRootUser($user);
    $maxFails = $forRoot ? (int)$policy['rootMaxFailedAttempts'] : (int)$policy['maxFailedAttempts'];
    $lockMins = $forRoot ? (int)$policy['rootLockoutMinutes'] : (int)$policy['lockoutMinutes'];
    $fails = (int)($user['failedLoginCount'] ?? 0) + 1;
    $lockedUntil = null;
    if ($fails >= $maxFails) {
        $lockedUntil = date('c', time() + ($lockMins * 60));
        $fails = 0; // reset counter after lock engages
    }
    try {
        $db->prepare("UPDATE users SET failedLoginCount = ?, lockedUntil = ?, updatedAt = ? WHERE id = ?")
            ->execute([$fails, $lockedUntil, date('c'), $user['id']]);
    } catch (Throwable $e) {
        // Columns may be mid-migration.
    }
    return [
        'failedLoginCount' => $fails,
        'lockedUntil' => $lockedUntil,
        'locked' => $lockedUntil !== null,
        'lockoutMinutes' => $lockMins,
    ];
}

function oxyfitClearLoginFailures(PDO $db, string $userId): void {
    try {
        $db->prepare("UPDATE users SET failedLoginCount = 0, lockedUntil = NULL WHERE id = ?")->execute([$userId]);
    } catch (Throwable $e) {
    }
}

function oxyfitLoginRateLimitsForUser(?array $user): array {
    $policy = getPasswordPolicy();
    $forRoot = $user && function_exists('isRootUser') && isRootUser($user);
    return [
        'max' => $forRoot ? (int)$policy['rootLoginRateLimit'] : (int)$policy['loginRateLimit'],
        'window' => (int)$policy['loginRateWindowSeconds'],
    ];
}

/* -------------------- Optional TOTP MFA (ROOT / opted-in users) -------------------- */

function oxyfitBase32Encode(string $data): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $binary = '';
    foreach (str_split($data) as $c) {
        $binary .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $chunks = str_split($binary, 5);
    $out = '';
    foreach ($chunks as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }
        $out .= $alphabet[bindec($chunk)];
    }
    return $out;
}

function oxyfitBase32Decode(string $b32): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32));
    $binary = '';
    foreach (str_split($b32) as $c) {
        $pos = strpos($alphabet, $c);
        if ($pos === false) {
            continue;
        }
        $binary .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $bytes = str_split($binary, 8);
    $out = '';
    foreach ($bytes as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function oxyfitGenerateMfaSecret(int $bytes = 20): string {
    return oxyfitBase32Encode(random_bytes($bytes));
}

function oxyfitTotpCode(string $secret, ?int $timeSlice = null, int $digits = 6): string {
    $timeSlice = $timeSlice ?? (int)floor(time() / 30);
    $key = oxyfitBase32Decode($secret);
    $binTime = pack('N*', 0, $timeSlice);
    $hash = hash_hmac('sha1', $binTime, $key, true);
    $offset = ord(substr($hash, -1)) & 0x0f;
    $truncated = (
        ((ord($hash[$offset]) & 0x7f) << 24) |
        ((ord($hash[$offset + 1]) & 0xff) << 16) |
        ((ord($hash[$offset + 2]) & 0xff) << 8) |
        (ord($hash[$offset + 3]) & 0xff)
    );
    $code = $truncated % (10 ** $digits);
    return str_pad((string)$code, $digits, '0', STR_PAD_LEFT);
}

function oxyfitVerifyTotp(string $secret, string $code, int $window = 1): bool {
    $code = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^\d{6}$/', $code) || $secret === '') {
        return false;
    }
    $slice = (int)floor(time() / 30);
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(oxyfitTotpCode($secret, $slice + $i), $code)) {
            return true;
        }
    }
    return false;
}

/**
 * Privileged accounts must use MFA on every deployed environment. Local development and automated
 * test runs default to off so fixtures can sign in; a stored policy value always wins.
 */
function oxyfitMfaMandatoryByDefault(): bool {
    $env = strtolower(trim((string)(getenv('OXYFIT_ENV') ?: ($_ENV['OXYFIT_ENV'] ?? ''))));
    if (in_array($env, ['test', 'testing', 'ci', 'development', 'dev', 'local'], true)) return false;
    if (in_array($env, ['production', 'prod', 'staging', 'live'], true)) return true;
    return !(function_exists('oxyfitIsLocalDevelopmentEnvironment') && oxyfitIsLocalDevelopmentEnvironment());
}

/** 'root', 'admin' (tenant administrator or global manager) or null for accounts outside the MFA mandate. */
function oxyfitPrivilegedMfaTier(array $user): ?string {
    if (function_exists('isRootUser') && isRootUser($user)) return 'root';
    $role = function_exists('normalizeRoleKey') ? normalizeRoleKey($user['role'] ?? '') : strtolower((string)($user['role'] ?? ''));
    if (in_array($role, ['admin', 'global_manager'], true)) return 'admin';
    if (function_exists('isTenantAdmin') && isTenantAdmin($user)) return 'admin';
    return null;
}

function oxyfitMfaMandatoryFor(array $user, ?PDO $db = null): bool {
    $tier = oxyfitPrivilegedMfaTier($user);
    if ($tier === null) return false;
    if (function_exists('oxyfitRelaxedLocalAuth') && oxyfitRelaxedLocalAuth()) return false;
    $policy = getPasswordPolicy($db);
    return $tier === 'root' ? !empty($policy['rootMfaRequired']) : !empty($policy['privilegedMfaRequired']);
}

/** The account falls under the mandate but has not finished enrolling an authenticator yet. */
function oxyfitMfaEnrolmentRequired(array $user, ?PDO $db = null): bool {
    if (!empty($user['mfaEnabled']) && trim((string)($user['mfaSecret'] ?? '')) !== '') return false;
    return oxyfitMfaMandatoryFor($user, $db);
}

/**
 * Sessions of un-enrolled privileged accounts may only enrol, inspect their MFA state or sign out.
 * Applies to API requests; page rendering stays available so the enrolment dialog can load.
 */
function oxyfitEnforceMfaEnrolmentGate(): void {
    $path = $GLOBALS['OXYFIT_API_PATH'] ?? null;
    if (!is_string($path)) return;
    if (in_array($path, ['/account/mfa/status', '/account/mfa/setup', '/account/mfa/enable', '/logout', '/auth/logout', '/verify-session', '/csrf-token', '/public/form-token'], true)) return;
    jsonError('Multi-factor authentication must be set up before this account can continue.', 403, ['code' => 'mfa_enrolment_required']);
}

function oxyfitUserRequiresMfa(array $user, ?PDO $db = null): bool {
    if (function_exists('oxyfitRelaxedLocalAuth') && oxyfitRelaxedLocalAuth()
        && in_array(strtolower((string)($user['username'] ?? '')), ['root', 'admin'], true)) {
        return false;
    }
    $policy = getPasswordPolicy($db);
    $enabled = !empty($user['mfaEnabled']) && trim((string)($user['mfaSecret'] ?? '')) !== '';
    if (!$enabled) {
        return false;
    }
    if (function_exists('isRootUser') && isRootUser($user) && !empty($policy['rootMfaRequired'])) {
        return true;
    }
    return !empty($policy['mfaEnabledGlobally']) || $enabled;
}

function oxyfitCreateMfaChallenge(PDO $db, array $user): string {
    $token = bin2hex(random_bytes(24));
    $payload = json_encode([
        'userId' => $user['id'],
        'username' => $user['username'] ?? '',
        'exp' => time() + 300,
    ]);
    try {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'mysql'
            ? "REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)"
            : "INSERT OR REPLACE INTO rate_limits (rateKey, hits, windowStart) VALUES (?, 1, ?)";
        // Store challenge payload in a dedicated table when available; fallback uses sessions via config.
        $db->prepare(
            "INSERT INTO mfa_challenges (id, userId, payloadJson, expiresAt, createdAt) VALUES (?, ?, ?, ?, ?)"
        )->execute([
            $token,
            $user['id'],
            $payload,
            date('c', time() + 300),
            date('c'),
        ]);
    } catch (Throwable $e) {
        // Fallback: encrypt into PHP session file via config row
        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $key = 'mfa_challenge_' . $token;
            $sql = $driver === 'mysql'
                ? "INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)"
                : "INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)";
            $db->prepare($sql)->execute([$key, $payload]);
        } catch (Throwable $e2) {
            error_log('[MFA Challenge] ' . $e2->getMessage());
        }
    }
    return $token;
}

function oxyfitConsumeMfaChallenge(PDO $db, string $token, bool $consume = true): ?array {
    if ($token === '' || strlen($token) > 80) {
        return null;
    }
    $payload = null;
    try {
        $stmt = $db->prepare("SELECT payloadJson, expiresAt, userId FROM mfa_challenges WHERE id = ? LIMIT 1");
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if ($consume) {
                $db->prepare("DELETE FROM mfa_challenges WHERE id = ?")->execute([$token]);
            }
            if (strtotime((string)$row['expiresAt']) < time()) {
                return null;
            }
            $payload = json_decode((string)$row['payloadJson'], true);
        }
    } catch (Throwable $e) {
        try {
            $key = 'mfa_challenge_' . $token;
            $stmt = $db->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
            $stmt->execute([$key]);
            $raw = $stmt->fetchColumn();
            if ($consume) {
                $db->prepare("DELETE FROM config WHERE `key` = ?")->execute([$key]);
            }
            $payload = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($payload) && (int)($payload['exp'] ?? 0) < time()) {
                return null;
            }
        } catch (Throwable $e2) {
            return null;
        }
    }
    return is_array($payload) ? $payload : null;
}

/* -------------------- ROOT step-up -------------------- */

function oxyfitMarkRootStepUp(): void {
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $_SESSION['oxyfit_root_stepup_at'] = time();
}

function oxyfitRootStepUpValid(?array $policy = null): bool {
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $policy = $policy ?: getPasswordPolicy();
    $at = (int)($_SESSION['oxyfit_root_stepup_at'] ?? 0);
    if ($at <= 0) {
        return false;
    }
    return (time() - $at) <= max(60, (int)$policy['stepUpSeconds']);
}

/**
 * Require recent password confirmation for sensitive ROOT operations.
 * Call after requireRoot(). Pass $body['confirmPassword'] or rely on valid step-up window.
 */
function requireRootStepUp(array $body = []): array {
    $user = requireRoot();
    if (oxyfitRootStepUpValid()) {
        return $user;
    }
    $password = (string)($body['confirmPassword'] ?? ($body['rootPassword'] ?? ($body['password'] ?? '')));
    if ($password === '') {
        jsonError('Additional authentication required. Re-enter your password to continue.', 403);
    }
    $db = getDB();
    $stmt = $db->prepare("SELECT id, username, password, role FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$user['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !oxyfitVerifyStoredPassword($password, (string)$row['password'])) {
        if (function_exists('logAudit')) {
            logAudit('security', 'stepup_failed', 'user', $user['id'], 'ROOT step-up password verification failed.', [], $user);
        }
        jsonError('Invalid password. Sensitive action aborted.', 403);
    }
    oxyfitMarkRootStepUp();
    if (function_exists('logAudit')) {
        logAudit('security', 'stepup_ok', 'user', $user['id'], 'ROOT step-up authentication succeeded.', [], $user);
    }
    return $user;
}
