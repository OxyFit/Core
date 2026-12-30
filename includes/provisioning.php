<?php
// OxyFit - Secure Account Provisioning & Reserved Core Account Guard
// The two built-in accounts have permanent identities (root/ROOT and admin/Administrator)
// and platform-specified default passwords. Environment variables or explicit setup/reset
// input may override the default passwords; the default localhost-only development path
// continues to require mustChangePassword=1.

require_once __DIR__ . '/localhost_dev.php';

function oxyfitReservedAccountDefaults(): array {
    return [
        'root' => [
            'id' => 'root_0',
            'username' => 'root',
            'name' => 'ROOT',
            'email' => 'root@platform.local',
            'default_password' => 'nE37(?IQu7uR',
        ],
        'admin' => [
            'id' => '1',
            'username' => 'admin',
            'name' => 'Administrator',
            'email' => 'admin@oxyfit.org',
            'default_password' => 'Adm1n@123',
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
        if ($isLocal && oxyfitLocalDevDefaultPassword() === '') {
            $isLocal = false;
        }
        if ($suppliedRootPass === null && $isLocal) {
            $rootPlain = oxyfitLocalDevDefaultPassword();
            $rootMustChange = 1;
        } else {
            $rootPlain = $suppliedRootPass ?: $rootIdentity['default_password'];
            $rootMustChange = $rootRequireChange ? 1 : 0;
        }
        $rootEmail = array_key_exists('rootEmail', $opts) ? trim((string)$opts['rootEmail']) : $rootIdentity['email'];
        $rootName = $rootIdentity['name'];
        $rootHash = password_hash($rootPlain, PASSWORD_BCRYPT, ['cost' => 12]);

        $pdo->prepare("INSERT INTO users (id, institutionId, username, password, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, status, createdAt, updatedAt, permissions, monthlySalary, staffId, isSystemReserved, mustChangePassword) VALUES (?, 'inst_default', ?, ?, ?, ?, '', 'root', 'HQ', ?, 'Core Platform Administrator', 'Platform Engineering', ?, 'active', ?, ?, ?, 0, NULL, 1, ?)")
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

        if ($isLocal && function_exists('logAudit')) {
            logAudit('security', 'local_dev_account_created', 'user', $rootIdentity['id'], 'Localhost ROOT account created with default password (must change on login).', ['status' => 'success'], ['id' => $rootIdentity['id'], 'username' => $rootIdentity['username'], 'role' => 'root', 'name' => $rootName]);
        }
    } else {
        // Normalize reserved root attributes permanently: username root, full name ROOT.
        $pdo->prepare("UPDATE users SET username = ?, name = ?, role = 'root', isSystemReserved = 1, staffId = NULL, status = 'active', updatedAt = ? WHERE id = ?")
            ->execute([$rootIdentity['username'], $rootIdentity['name'], $now, $existingRoot['id']]);
        if ($forceReset && $suppliedRootPass !== null) {
            $rootEmailUpd = array_key_exists('rootEmail', $opts) ? trim((string)$opts['rootEmail']) : (string)($existingRoot['email'] ?? $rootIdentity['email']);
            $pdo->prepare("UPDATE users SET username = ?, password = ?, email = ?, name = ?, mustChangePassword = ?, status = 'active', updatedAt = ? WHERE id = ?")
                ->execute([$rootIdentity['username'], password_hash($suppliedRootPass, PASSWORD_BCRYPT, ['cost' => 12]), $rootEmailUpd, $rootIdentity['name'], $rootRequireChange ? 1 : 0, $now, $existingRoot['id']]);
        }
    }

    // 2. Ensure single Reserved Default Tenant Administrator (username: 'admin', role: 'admin', institutionId: 'inst_default', permanent full name: Administrator)
    $adminStmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(username) = 'admin' OR id = '1' ORDER BY CASE WHEN LOWER(username) = 'admin' THEN 0 ELSE 1 END ASC LIMIT 1");
    $adminStmt->execute();
    $existingAdmin = $adminStmt->fetch(PDO::FETCH_ASSOC);

    $suppliedAdminPass = !empty($opts['adminPassword']) ? (string)$opts['adminPassword'] : getEnvCredential('OXYFIT_ADMIN_PASSWORD');

    if (!$existingAdmin) {
        $isLocal = oxyfitIsLocalDevelopmentEnvironment() && empty($opts['customerInstall']);
        if ($isLocal && oxyfitLocalDevDefaultPassword() === '') {
            $isLocal = false;
        }
        if ($suppliedAdminPass === null && $isLocal) {
            $adminPlain = oxyfitLocalDevDefaultPassword();
            $adminMustChange = 1;
        } else {
            $adminPlain = $suppliedAdminPass ?: $adminIdentity['default_password'];
            $adminMustChange = !empty($opts['requireChange']) ? 1 : 0;
        }
        $adminName = $adminIdentity['name'];
        $adminEmail = array_key_exists('adminEmail', $opts) ? trim((string)$opts['adminEmail']) : $adminIdentity['email'];
        $adminHash = password_hash($adminPlain, PASSWORD_BCRYPT, ['cost' => 12]);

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

        if ($isLocal && function_exists('logAudit')) {
            logAudit('security', 'local_dev_account_created', 'user', $adminIdentity['id'], 'Localhost ADMIN account created with default password (must change on login).', ['status' => 'success'], ['id' => $adminIdentity['id'], 'username' => $adminIdentity['username'], 'role' => 'admin', 'name' => $adminName]);
        }
    } else {
        $pdo->prepare("UPDATE users SET username = ?, name = ?, institutionId = 'inst_default', role = 'admin', isSystemReserved = 1, staffId = NULL, status = 'active', updatedAt = ? WHERE id = ?")
            ->execute([$adminIdentity['username'], $adminIdentity['name'], $now, $existingAdmin['id']]);
        if ($forceReset && $suppliedAdminPass !== null) {
            $admEmailUpd = array_key_exists('adminEmail', $opts) ? trim((string)$opts['adminEmail']) : (string)($existingAdmin['email'] ?? $adminIdentity['email']);
            $pdo->prepare("UPDATE users SET username = ?, password = ?, email = ?, name = ?, mustChangePassword = ?, status = 'active', updatedAt = ? WHERE id = ?")
                ->execute([$adminIdentity['username'], password_hash($suppliedAdminPass, PASSWORD_BCRYPT, ['cost' => 12]), $admEmailUpd, $adminIdentity['name'], !empty($opts['requireChange']) ? 1 : 0, $now, $existingAdmin['id']]);
        }
    }

    // Re-assert localhost defaults when accounts already exist but still require rotation.
    if (empty($opts['customerInstall'])) {
        oxyfitEnsureLocalDevDefaultAccounts($pdo);
    }
}
