<?php
// OxyFit - Secure CLI Account Provisioning and Recovery Tool
//
// Verify the built-in accounts exist:
//   php scripts/provision_accounts.php
//
// Recover access (server shell only): set a new password for ROOT and/or the platform
// administrator, clear any lockout and sign out their existing sessions:
//   OXYFIT_ROOT_PASSWORD='NewStrongRootPassword' OXYFIT_ADMIN_PASSWORD='NewStrongAdminPassword' php scripts/provision_accounts.php --force
//   add --require-change to force another change at next sign-in.
// Passwords are read from the environment so they never appear in shell history or process lists
// as arguments. Development passwords and passwords that fail the platform policy are refused.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI access only.\n");
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/provisioning.php';
require_once __DIR__ . '/../includes/security_policy.php';
require_once __DIR__ . '/../includes/auth.php';

$db = getDB();
if (!$db) {
    fwrite(STDERR, "Database connection unavailable.\n");
    exit(1);
}

$force = in_array('--force', $argv ?? [], true);
$requireChange = in_array('--require-change', $argv ?? [], true);

$rootPass = getEnvCredential('OXYFIT_ROOT_PASSWORD');
$adminPass = getEnvCredential('OXYFIT_ADMIN_PASSWORD');

if ($force && (!$rootPass && !$adminPass)) {
    fwrite(STDERR, "Set OXYFIT_ROOT_PASSWORD and/or OXYFIT_ADMIN_PASSWORD environment variables when passing --force.\n");
    exit(1);
}

foreach (['root' => $rootPass, 'admin' => $adminPass] as $account => $plain) {
    if (!$plain) continue;
    $check = validatePasswordAgainstPolicy((string)$plain, ['forRoot' => $account === 'root', 'username' => $account], $db);
    if (empty($check['valid'])) {
        fwrite(STDERR, "The {$account} password was refused: " . ($check['error'] ?? 'it does not meet the password policy.') . "\n");
        exit(1);
    }
}

ensureReservedAccounts($db, [
    'rootPassword' => $rootPass,
    'adminPassword' => $adminPass,
    'forceReset' => $force,
    'requireChange' => $requireChange,
    'customerInstall' => true,
]);

if ($force) {
    foreach (['root' => $rootPass, 'admin' => $adminPass] as $account => $plain) {
        if (!$plain) continue;
        $row = $db->prepare("SELECT * FROM users WHERE LOWER(username) = ? LIMIT 1");
        $row->execute([$account]);
        $user = $row->fetch(PDO::FETCH_ASSOC);
        if (!$user) continue;
        $db->prepare("UPDATE users SET lockedUntil = NULL, failedLoginCount = 0, passwordChangedAt = ? WHERE id = ?")->execute([date('c'), $user['id']]);
        $db->prepare("DELETE FROM rate_limits WHERE rateKey LIKE ?")->execute(['login:%:' . $account]);
        revokeUserSessions($db, (string)$user['id']);
        logAudit('security', 'account_recovered_cli', 'user', (string)$user['id'], "Password for @{$account} reset from the server command line; lockout cleared and sessions revoked.", ['status' => 'success', 'requireChange' => $requireChange], ['id' => 'system', 'username' => 'system', 'role' => 'root', 'name' => 'Server CLI']);
        echo "@{$account}: password set, lockout cleared, existing sessions signed out.\n";
    }
}

echo "Reserved core accounts ('root' and 'admin') verified.\n";
