<?php
/**
 * OxyFit - Hosted demo tenant provisioning (demo.oxyfit.app)
 *
 * Creates or updates the isolated demo organisation, its branches, demo accounts,
 * default branding and the controlled demo dataset. Re-running is idempotent:
 * existing users keep their passwords unless an explicit OXYFIT_DEMO_*_PASSWORD
 * value is supplied (which updates the account) or --force resets them. Generated
 * passwords are always printed when created or reset so the operator can sign in.
 *
 * Usage:
 *   OXYFIT_DEMO_ADMIN_PASSWORD='...' \
 *   OXYFIT_DEMO_MANAGER_PASSWORD='...' \
 *   OXYFIT_DEMO_BRANCH_MANAGER_PASSWORD='...' \
 *   OXYFIT_DEMO_TRAINER_PASSWORD='...' \
 *   OXYFIT_DEMO_FRONTDESK_PASSWORD='...' \
 *   OXYFIT_DEMO_MEMBER_PASSWORD='...' \
 *   OXYFIT_DEMO_SALES_MANAGER_PASSWORD='...' OXYFIT_DEMO_SALES_EXEC_PASSWORD='...' \
 *   OXYFIT_DEMO_PT_TRAINER_PASSWORD='...' OXYFIT_DEMO_COACH_PASSWORD='...' OXYFIT_DEMO_ACCOUNTS_PASSWORD='...' \
 *   php scripts/setup_demo_tenant.php
 *
 * Options:
 *   --force     Reset demo account passwords from env values (or freshly generated)
 *   --no-data   Skip importing/restoring the demo dataset
 *   --show      Print the full account table including unchanged accounts and env passwords
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI access only.\n");
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/demo_data.php';
// Load auth/security policy and schema helpers before any CLI output so session
// ini settings in config/app.php are applied before headers are sent.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/enterprise_schema.php';

$db = getDB();
if (!$db) {
    fwrite(STDERR, "Database connection unavailable.\n");
    exit(1);
}

$argvList = $argv ?? [];
$force = in_array('--force', $argvList, true);
$skipData = in_array('--no-data', $argvList, true);
$show = in_array('--show', $argvList, true) || $force;

$demoId = preg_replace('/[^a-z0-9_\-]/', '', strtolower(trim((string)(getenv('OXYFIT_DEMO_ID') ?: 'demo'))));
$demoCode = preg_replace('/[^a-z0-9_\-]/', '', strtolower(trim((string)(getenv('OXYFIT_DEMO_CODE') ?: 'demo'))));
if ($demoId === '') $demoId = 'demo';
if ($demoCode === '') $demoCode = 'demo';
$demoName = trim((string)(getenv('OXYFIT_DEMO_NAME') ?: 'OxyFit Demo Studio'));
$demoHost = trim((string)(getenv('OXYFIT_DEMO_HOST') ?: 'demo.oxyfit.app'));

$now = date('c');

// 1. Demo institution with default branding and subdomain mapping.
$instCols = $db->query("SELECT * FROM institutions WHERE id = " . $db->quote($demoId) . " LIMIT 1")->fetch();
if (!$instCols) {
    $stmt = $db->prepare("INSERT INTO institutions (id, name, code, email, phone, address, city, state, logoUrl, primaryColor, plan, maxBranches, maxStudents, appTitle, appSubtitle, businessCategory, currency, timezone, locale, domain, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $demoId,
        $demoName,
        $demoCode,
        'enquiry@oxyfit.org',
        '+91 80070 60308',
        'Demo workspace (sample data only)',
        'Bengaluru',
        'Karnataka',
        'assets/oxyfit-logo.png',
        '#DA092D',
        'enterprise',
        5,
        500,
        $demoName,
        'Interactive demo workspace — sample data only',
        'gym',
        'INR',
        'Asia/Kolkata',
        'en-IN',
        $demoHost,
        'active',
        $now,
        $now,
    ]);
    echo "Created demo organisation: {$demoName} ({$demoCode})\n";
} else {
    $stmt = $db->prepare("UPDATE institutions SET name = ?, code = ?, email = ?, phone = ?, logoUrl = ?, primaryColor = ?, appTitle = ?, appSubtitle = ?, businessCategory = ?, domain = ?, status = 'active', updatedAt = ? WHERE id = ?");
    $stmt->execute([
        $demoName,
        $demoCode,
        'enquiry@oxyfit.org',
        '+91 80070 60308',
        'assets/oxyfit-logo.png',
        '#DA092D',
        $demoName,
        'Interactive demo workspace — sample data only',
        'gym',
        $demoHost,
        $now,
        $demoId,
    ]);
    echo "Updated demo organisation: {$demoName} ({$demoCode})\n";
}

// The reserved demo host belongs exclusively to the isolated demo tenant. If a
// fresh single-organisation install (including an explicitly confirmed demo
// setup) claimed it on the default tenant, release that mapping now so
// demo.oxyfit.app deterministically resolves to the provisioned demo org.
try {
    $demoHostNorm = strtolower(trim((string)(parse_url(strpos($demoHost, '://') === false ? 'https://' . $demoHost : $demoHost, PHP_URL_HOST) ?: $demoHost)));
    if ($demoHostNorm !== '') {
        $db->prepare("UPDATE institutions SET domain = NULL, updatedAt = ? WHERE id <> ? AND LOWER(TRIM(COALESCE(domain, ''))) = ?")
            ->execute([$now, $demoId, $demoHostNorm]);
    }
} catch (Throwable $e) {}

// 2. Demo branches (two branches so branch isolation can be demonstrated).
$branches = [
    ['id' => 'demo_hq', 'name' => 'Demo Studio — Indiranagar', 'code' => 'HQ', 'city' => 'Bengaluru'],
    ['id' => 'demo_kora', 'name' => 'Demo Studio — Koramangala', 'code' => 'KORA', 'city' => 'Bengaluru'],
];
foreach ($branches as $idx => $branch) {
    $stmt = $db->prepare("SELECT id FROM branches WHERE institutionId = ? AND (id = ? OR code = ?) LIMIT 1");
    $stmt->execute([$demoId, $branch['id'], $branch['code']]);
    $existingBranch = $stmt->fetchColumn();
    if ($existingBranch) {
        $db->prepare("UPDATE branches SET name = ?, code = ?, city = ?, status = 'active', isDefault = ?, sortOrder = ?, updatedAt = ? WHERE id = ?")
            ->execute([$branch['name'], $branch['code'], $branch['city'], $idx === 0 ? 1 : 0, $idx + 1, $now, $existingBranch]);
    } else {
        $db->prepare("INSERT INTO branches (id, institutionId, name, code, city, state, address, phone, email, accentColor, isDefault, sortOrder, status, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)")
            ->execute([
                $branch['id'], $demoId, $branch['name'], $branch['code'], $branch['city'], 'Karnataka',
                'Demo workspace (sample data only)', '+91 80070 60308', 'enquiry@oxyfit.org', '#DA092D',
                $idx === 0 ? 1 : 0, $idx + 1, $now, $now,
            ]);
    }
}
echo "Branches ready: " . implode(', ', array_map(static fn($b) => $b['code'], $branches)) . "\n";

// 3. Demo accounts. Passwords come from environment or are generated once and printed.
$accountDefs = [
    ['username' => 'demo.admin', 'name' => 'Demo Administrator', 'role' => 'admin', 'designation' => 'Administrator', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq', 'demo_kora'], 'env' => 'OXYFIT_DEMO_ADMIN_PASSWORD'],
    ['username' => 'demo.manager', 'name' => 'Demo Global Manager', 'role' => 'global_manager', 'designation' => 'Global Manager', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq', 'demo_kora'], 'env' => 'OXYFIT_DEMO_MANAGER_PASSWORD'],
    ['username' => 'demo.branchmanager', 'name' => 'Demo Branch Manager', 'role' => 'branch_manager', 'designation' => 'Branch Manager', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq'], 'env' => 'OXYFIT_DEMO_BRANCH_MANAGER_PASSWORD'],
    ['username' => 'demo.trainer', 'name' => 'Demo Staff Trainer', 'role' => 'staff', 'designation' => 'Personal Trainer', 'branchId' => 'demo_kora', 'branchIds' => ['demo_hq', 'demo_kora'], 'env' => 'OXYFIT_DEMO_TRAINER_PASSWORD'],
    ['username' => 'demo.frontdesk', 'name' => 'Demo Front Desk', 'role' => 'front_desk', 'designation' => 'Front Desk', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq'], 'env' => 'OXYFIT_DEMO_FRONTDESK_PASSWORD'],
    ['username' => 'demo.member', 'name' => 'Demo Member', 'role' => 'member', 'designation' => 'Member', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq'], 'env' => 'OXYFIT_DEMO_MEMBER_PASSWORD'],
    ['username' => 'demo.salesmanager', 'name' => 'Demo Sales Manager', 'role' => 'custom_sales_manager', 'designation' => 'Sales Manager', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq'], 'env' => 'OXYFIT_DEMO_SALES_MANAGER_PASSWORD'],
    ['username' => 'demo.salesexec', 'name' => 'Demo Sales Executive', 'role' => 'custom_sales_executive', 'designation' => 'Sales Executive', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq'], 'env' => 'OXYFIT_DEMO_SALES_EXEC_PASSWORD'],
    ['username' => 'demo.pttrainer', 'name' => 'Demo Personal Trainer', 'role' => 'custom_trainer', 'designation' => 'Personal Trainer', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq'], 'env' => 'OXYFIT_DEMO_PT_TRAINER_PASSWORD'],
    ['username' => 'demo.coach', 'name' => 'Demo Fitness Coach', 'role' => 'custom_fitness_coach', 'designation' => 'Fitness Coach', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq'], 'env' => 'OXYFIT_DEMO_COACH_PASSWORD'],
    ['username' => 'demo.accounts', 'name' => 'Demo Accounts', 'role' => 'custom_accounts_finance', 'designation' => 'Accounts and Finance', 'branchId' => 'demo_hq', 'branchIds' => ['demo_hq', 'demo_kora'], 'env' => 'OXYFIT_DEMO_ACCOUNTS_PASSWORD'],
];
oxyfitSeedRoleTemplates($db, $demoId);

$demoStudentId = '';
if (!$skipData) {
    $res = oxyfitDemoImport($db, $demoId, 'cli_provision', 'setup_demo_tenant', false, 'import');
    if (empty($res['success'])) {
        fwrite(STDERR, "Demo dataset import failed: " . ($res['error'] ?? 'unknown error') . "\n");
        exit(1);
    }
    oxyfitDemoUpdateState($db, $demoId, ['autoRestoreEnabled' => 1, 'nextRestoreAt' => date('c', time() + 3600)]);
    echo "Demo dataset: " . ($res['message'] ?? 'imported') . "\n";
} else {
    echo "Demo dataset skipped (--no-data).\n";
}
$stDemoStudent = $db->prepare("SELECT id FROM students WHERE institutionId = ? AND isDemo = 1 ORDER BY createdAt ASC LIMIT 1");
$stDemoStudent->execute([$demoId]);
$demoStudentId = (string)($stDemoStudent->fetchColumn() ?: '');

$createdCredentials = [];
$generatedCredentials = [];
foreach ($accountDefs as $def) {
    $stmt = $db->prepare("SELECT id, username, password FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1");
    $stmt->execute([$def['username']]);
    $existing = $stmt->fetch();
    $envPass = getenv($def['env']);
    $envPass = ($envPass !== false && trim((string)$envPass) !== '') ? trim((string)$envPass) : '';
    $userId = $existing ? (string)$existing['id'] : 'demo_' . preg_replace('/[^a-z0-9]/', '', $def['username']);
    $branchIds = $def['branchIds'] ?? ($def['role'] === 'member' ? ['demo_hq'] : ['demo_hq', 'demo_kora']);
    $permissions = '[]';
    $generatePlain = static function (): string {
        // Generate once and print; only a hash is stored.
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*';
        $plain = '';
        for ($i = 0; $i < 16; $i++) $plain .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        return $plain;
    };

    if (!$existing) {
        $generated = $envPass === '';
        $plain = $generated ? $generatePlain() : $envPass;
        $hash = oxyfitHashPassword($plain);
        $db->prepare("INSERT INTO users (id, institutionId, username, password, name, email, phone, role, branchId, branchIdsJson, designation, department, joiningDate, status, createdAt, updatedAt, permissions, isSystemReserved, mustChangePassword, linkedStudentId, approvalStatus, staffId) VALUES (?, ?, ?, ?, ?, ?, '', ?, ?, ?, ?, 'Demo', ?, 'active', ?, ?, ?, 0, 0, ?, 'approved', NULL)")
            ->execute([
                $userId, $demoId, $def['username'], $hash, $def['name'],
                $def['username'] . '@demo.oxyfit.app',
                $def['role'], $def['branchId'], json_encode($branchIds),
                $def['designation'], date('Y-m-d'), $now, $now, $permissions,
                $def['role'] === 'member' && $demoStudentId !== '' ? $demoStudentId : null,
            ]);
        $status = $generated ? 'created (generated password)' : 'created (environment password)';
        $createdCredentials[$def['username']] = ['role' => $def['role'], 'password' => $plain, 'status' => $status, 'generated' => $generated];
        if ($generated) $generatedCredentials[$def['username']] = $plain;
    } else {
        $updates = "institutionId = ?, name = ?, role = ?, branchId = ?, branchIdsJson = ?, designation = ?, status = 'active', mustChangePassword = 0, approvalStatus = 'approved', updatedAt = ?";
        $params = [$demoId, $def['name'], $def['role'], $def['branchId'], json_encode($branchIds), $def['designation'], $now];
        if ($def['role'] === 'member' && $demoStudentId !== '') {
            $updates .= ", linkedStudentId = ?";
            $params[] = $demoStudentId;
        }
        $plain = null;
        $generated = false;
        $status = 'existing (unchanged)';
        if ($force) {
            $generated = $envPass === '';
            $plain = $generated ? $generatePlain() : $envPass;
            $updates .= ", password = ?, passwordChangedAt = ?, lockedUntil = NULL, failedLoginCount = 0";
            $params[] = oxyfitHashPassword($plain);
            $params[] = $now;
            $status = $generated ? 'password reset (generated)' : 'password reset (environment)';
            if ($generated) $generatedCredentials[$def['username']] = $plain;
        } elseif ($envPass !== '') {
            // An explicitly supplied environment password is authoritative for the demo
            // accounts even on an idempotent re-run, so deployments can rotate/repair
            // credentials without remembering --force.
            $plain = $envPass;
            if (!oxyfitVerifyStoredPassword($envPass, (string)($existing['password'] ?? ''))) {
                $updates .= ", password = ?, passwordChangedAt = ?, lockedUntil = NULL, failedLoginCount = 0";
                $params[] = oxyfitHashPassword($envPass);
                $params[] = $now;
                $status = 'password updated (environment)';
            } else {
                $updates .= ", lockedUntil = NULL, failedLoginCount = 0";
                $status = 'existing (environment password verified)';
            }
        }
        $params[] = $userId;
        $db->prepare("UPDATE users SET {$updates} WHERE id = ?")->execute($params);
        $createdCredentials[$def['username']] = ['role' => $def['role'], 'password' => $plain, 'status' => $status, 'generated' => $generated];
    }

    // Explicit branch memberships for branch-scoped queries.
    foreach ($branchIds as $bId) {
        $chk = $db->prepare("SELECT id FROM user_branches WHERE userId = ? AND branchId = ? LIMIT 1");
        $chk->execute([$userId, $bId]);
        $ubId = $chk->fetchColumn();
        if (!$ubId) {
            $ubId = 'ub_' . $userId . '_' . $bId;
            $db->prepare("INSERT INTO user_branches (id, userId, institutionId, branchId, createdAt) VALUES (?, ?, ?, ?, ?)")
                ->execute([$ubId, $userId, $demoId, $bId, $now]);
        }
    }
}

echo "Demo accounts ready.\n";
if ($generatedCredentials) {
    echo "Generated demo credentials (store them now; only hashes are kept in the database):\n";
    foreach ($generatedCredentials as $username => $plain) {
        $role = $createdCredentials[$username]['role'] ?? '';
        echo "  {$username} [{$role}] — password: {$plain}\n";
    }
}
if ($show) {
    echo "Demo account status:\n";
    foreach ($createdCredentials as $username => $info) {
        $line = "  {$username} [{$info['role']}] — {$info['status']}";
        if ($info['password'] !== null) $line .= " — password: {$info['password']}";
        echo $line . "\n";
    }
}

echo "\nNext steps:\n";
echo "  1. Point {$demoHost} at this deployment (DNS + TLS + wildcard *.oxyfit.app recommended).\n";
echo "  2. Set OXYFIT_DEMO_LOGIN_HINT in the environment with the demo sign-in instructions shown on the demo login card.\n";
echo "  3. Reset demo data any time from the platform Demo Data Management screen or: php scripts/setup_demo_tenant.php --force\n";
echo "  4. Keep automatic hourly restoration enabled and run api/cron.php from hosting cron.\n";
