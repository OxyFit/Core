<?php
// OxyFit - Secure Account Provisioning & Reserved Core Account Guard
// The two built-in accounts have permanent identities (root/ROOT and admin/Administrator).
// No password is shipped in source: setup/reset use explicitly supplied passwords
// (input or OXYFIT_ROOT_PASSWORD / OXYFIT_ADMIN_PASSWORD) or generate a random temporary
// password, and a generated password always requires a change at first sign-in.

require_once __DIR__ . '/localhost_dev.php';
require_once __DIR__ . '/password_hashing.php';

function oxyfitReservedAccountDefaults(): array {
    return [
        'root' => [
            'id' => 'root_0',
            'username' => 'root',
            'name' => 'ROOT',
            'email' => 'root@platform.local',
        ],
        'admin' => [
            'id' => '1',
            'username' => 'admin',
            'name' => 'Administrator',
            'email' => 'admin@oxyfit.org',
        ],
    ];
}

function oxyfitReservedAccountFixedName($usernameOrRole): string {
    $key = strtolower(trim((string)$usernameOrRole));
    if (in_array($key, ['root', 'super_admin', 'platform_admin', 'root_user'], true)) return 'ROOT';
    if (in_array($key, ['admin', 'tenant_admin', 'administrator'], true)) return 'Administrator';
    return '';
}

function generateStrongInitialSecret($length = 16) {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/** Random temporary password containing upper, lower, digit and symbol characters (satisfies the default policy). */
function oxyfitGenerateInitialPassword(int $length = 20): string {
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%^&*-_=+'];
    $all = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) $chars[] = $set[random_int(0, strlen($set) - 1)];
    while (count($chars) < max(12, $length)) $chars[] = $all[random_int(0, strlen($all) - 1)];
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

function getEnvCredential($key) {
    $val = getenv($key);
    if ($val !== false && trim((string)$val) !== '') {
        return trim((string)$val);
    }
    if (!empty($_ENV[$key])) {
        return trim((string)$_ENV[$key]);
    }
    return null;
}

function ensureReservedAccounts(PDO $pdo, array $opts = []) {
    $now = date('c');
    $defaults = oxyfitReservedAccountDefaults();
    $rootIdentity = $defaults['root'];
    $adminIdentity = $defaults['admin'];

    // 1. Ensure single Root Core Administrator (username: 'root', role: 'root', permanent full name: ROOT)
    $rootStmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = 'root' OR LOWER(role) IN ('root', 'super_admin') ORDER BY CASE WHEN LOWER(username) = 'root' THEN 0 ELSE 1 END ASC LIMIT 1");
    $rootStmt->execute();
    $existingRoot = $rootStmt->fetch(PDO::FETCH_ASSOC);

    $suppliedRootPass = !empty($opts['rootPassword']) ? (string)$opts['rootPassword'] : getEnvCredential('OXYFIT_ROOT_PASSWORD');
    // The installer types ROOT's own password, so it may waive ROOT's forced change separately.
    $rootRequireChange = array_key_exists('requireRootChange', $opts) ? !empty($opts['requireRootChange']) : !empty($opts['requireChange']);
    $forceReset = !empty($opts['forceReset']);

    if (!$existingRoot) {
        $isLocal = oxyfitIsLocalDevelopmentEnvironment() && empty($opts['customerInstall']);
        $localRootPass = $isLocal ? oxyfitLocalDevDefaultPassword('root') : '';
        if ($isLocal && $localRootPass === '') {
            $isLocal = false;
        }
        if ($suppliedRootPass === null && $isLocal) {
            $rootPlain = $localRootPass;
            $rootMustChange = 1;
        } else {
            $rootPlain = $suppliedRootPass ?: oxyfitGenerateInitialPassword();
            $rootMustChange = ($rootRequireChange || !$suppliedRootPass) ? 1 : 0;
        }
        $rootEmail = array_key_exists('rootEmail', $opts) ? trim((string)$opts['rootEmail']) : $rootIdentity['email'];
        $rootName = $rootIdentity['name'];
        $rootHash = oxyfitHashPassword($rootPlain);

        $pdo->prepare("INSERT INTO users (id, institutionId, username, password, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, status, createdAt, updatedAt, permissions, monthlySalary, staffId, isSystemReserved, mustChangePassword) VALUES (?, 'inst_default', ?, ?, ?, ?, '', 'root', 'HQ', ?, 'Platform Owner', 'Platform Engineering', ?, 'active', ?, ?, ?, 0, NULL, 1, ?)")
            ->execute([
                $rootIdentity['id'],
                $rootIdentity['username'],
                $rootHash,
                $rootName,
                $rootEmail,
                json_encode(['*']),
                date('Y-m-d'),
                $now,
                $now,
                json_encode(['*']),
                $rootMustChange
            ]);

        if (!$isLocal && function_exists('logAudit')) {
            try { logAudit('security', 'reserved_account_provisioned', 'user', $rootIdentity['id'], 'Built-in ROOT account provisioned' . ($rootMustChange ? ' (password change required at first sign-in).' : '.'), ['status' => 'success', 'generated' => !$suppliedRootPass], ['id' => $rootIdentity['id'], 'username' => $rootIdentity['username'], 'role' => 'root', 'name' => $rootName]); } catch (Throwable $e) {}
        }
        if ($isLocal && function_exists('logAudit')) {
            logAudit('security', 'local_dev_account_created', 'user', $rootIdentity['id'], 'Localhost ROOT account created with default password (must change on login).', ['status' => 'success'], ['id' => $rootIdentity['id'], 'username' => $rootIdentity['username'], 'role' => 'root', 'name' => $rootName]);
        }
    } else {
        // Normalize reserved root attributes permanently: username root, full name ROOT.
        $pdo->prepare("UPDATE users SET username = ?, name = ?, role = 'root', isSystemReserved = 1, staffId = NULL, status = 'active', updatedAt = ? WHERE id = ?
            AND (COALESCE(username, '') <> ? OR COALESCE(name, '') <> ? OR COALESCE(role, '') <> 'root' OR COALESCE(isSystemReserved, 0) <> 1 OR staffId IS NOT NULL OR COALESCE(status, '') <> 'active')")
            ->execute([$rootIdentity['username'], $rootIdentity['name'], $now, $existingRoot['id'], $rootIdentity['username'], $rootIdentity['name']]);
        $pdo->prepare("UPDATE users SET designation = 'Platform Owner' WHERE id = ? AND designation = 'Core Platform Administrator'")->execute([$existingRoot['id']]);
        if ($forceReset && $suppliedRootPass !== null) {
            $rootEmailUpd = array_key_exists('rootEmail', $opts) ? trim((string)$opts['rootEmail']) : (string)($existingRoot['email'] ?? $rootIdentity['email']);
            $pdo->prepare("UPDATE users SET username = ?, password = ?, email = ?, name = ?, mustChangePassword = ?, status = 'active', updatedAt = ? WHERE id = ?")
                ->execute([$rootIdentity['username'], oxyfitHashPassword($suppliedRootPass), $rootEmailUpd, $rootIdentity['name'], $rootRequireChange ? 1 : 0, $now, $existingRoot['id']]);
        }
    }

    // 2. Ensure single Reserved Default Tenant Administrator (username: 'admin', role: 'admin', institutionId: 'inst_default', permanent full name: Administrator)
    $adminStmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = 'admin' OR id = '1' ORDER BY CASE WHEN LOWER(username) = 'admin' THEN 0 ELSE 1 END ASC LIMIT 1");
    $adminStmt->execute();
    $existingAdmin = $adminStmt->fetch(PDO::FETCH_ASSOC);

    $suppliedAdminPass = !empty($opts['adminPassword']) ? (string)$opts['adminPassword'] : getEnvCredential('OXYFIT_ADMIN_PASSWORD');

    if (!$existingAdmin) {
        $isLocal = oxyfitIsLocalDevelopmentEnvironment() && empty($opts['customerInstall']);
        $localAdminPass = $isLocal ? oxyfitLocalDevDefaultPassword('admin') : '';
        if ($isLocal && $localAdminPass === '') {
            $isLocal = false;
        }
        if ($suppliedAdminPass === null && $isLocal) {
            $adminPlain = $localAdminPass;
            $adminMustChange = 1;
        } else {
            $adminPlain = $suppliedAdminPass ?: oxyfitGenerateInitialPassword();
            $adminMustChange = (!empty($opts['requireChange']) || !$suppliedAdminPass) ? 1 : 0;
        }
        $adminName = $adminIdentity['name'];
        $adminEmail = array_key_exists('adminEmail', $opts) ? trim((string)$opts['adminEmail']) : $adminIdentity['email'];
        $adminHash = oxyfitHashPassword($adminPlain);

        $pdo->prepare("INSERT INTO users (id, institutionId, username, password, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, status, createdAt, updatedAt, permissions, monthlySalary, staffId, isSystemReserved, mustChangePassword) VALUES (?, 'inst_default', ?, ?, ?, ?, '', 'admin', 'HQ', ?, 'Tenant Administrator', 'Administration', ?, 'active', ?, ?, ?, 0, NULL, 1, ?)")
            ->execute([
                $adminIdentity['id'],
                $adminIdentity['username'],
                $adminHash,
                $adminName,
                $adminEmail,
                json_encode(['HQ']),
                date('Y-m-d'),
                $now,
                $now,
                json_encode([]),
                $adminMustChange
            ]);

        if (!$isLocal && function_exists('logAudit')) {
            try { logAudit('security', 'reserved_account_provisioned', 'user', $adminIdentity['id'], 'Built-in ADMIN account provisioned' . ($adminMustChange ? ' (password change required at first sign-in).' : '.'), ['status' => 'success', 'generated' => !$suppliedAdminPass], ['id' => $adminIdentity['id'], 'username' => $adminIdentity['username'], 'role' => 'admin', 'name' => $adminName]); } catch (Throwable $e) {}
        }
        if ($isLocal && function_exists('logAudit')) {
            logAudit('security', 'local_dev_account_created', 'user', $adminIdentity['id'], 'Localhost ADMIN account created with default password (must change on login).', ['status' => 'success'], ['id' => $adminIdentity['id'], 'username' => $adminIdentity['username'], 'role' => 'admin', 'name' => $adminName]);
        }
    } else {
        $pdo->prepare("UPDATE users SET username = ?, name = ?, institutionId = 'inst_default', role = 'admin', isSystemReserved = 1, staffId = NULL, status = 'active', updatedAt = ? WHERE id = ?
            AND (COALESCE(username, '') <> ? OR COALESCE(name, '') <> ? OR COALESCE(institutionId, '') <> 'inst_default' OR COALESCE(role, '') <> 'admin' OR COALESCE(isSystemReserved, 0) <> 1 OR staffId IS NOT NULL OR COALESCE(status, '') <> 'active')")
            ->execute([$adminIdentity['username'], $adminIdentity['name'], $now, $existingAdmin['id'], $adminIdentity['username'], $adminIdentity['name']]);
        if ($forceReset && $suppliedAdminPass !== null) {
            $admEmailUpd = array_key_exists('adminEmail', $opts) ? trim((string)$opts['adminEmail']) : (string)($existingAdmin['email'] ?? $adminIdentity['email']);
            $pdo->prepare("UPDATE users SET username = ?, password = ?, email = ?, name = ?, mustChangePassword = ?, status = 'active', updatedAt = ? WHERE id = ?")
                ->execute([$adminIdentity['username'], oxyfitHashPassword($suppliedAdminPass), $admEmailUpd, $adminIdentity['name'], !empty($opts['requireChange']) ? 1 : 0, $now, $existingAdmin['id']]);
        }
    }

    // Re-assert localhost defaults when accounts already exist but still require rotation.
    if (empty($opts['customerInstall'])) {
        oxyfitEnsureLocalDevDefaultAccounts($pdo);
    }
}
