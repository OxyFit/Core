<?php
/**
 * Backup and recovery drill (CLI only).
 *
 * Backs up this installation's database, uploads and configuration with the same deployment
 * engine ROOT uses, verifies the backup independently, proves a tampered copy is rejected, then
 * restores it into a throwaway directory and compares every table's row count and every upload and
 * configuration file hash with the source. The source database is opened query-only and backups go
 * to a temporary storage directory, so the drill never writes to the live installation.
 *
 * Usage:
 *   php scripts/verify_backup_restore.php [--keep] [--json=/path/report.json]
 *
 * Exit code 0 only when every check passes. Secret values are never printed; only hashes and counts.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = realpath(__DIR__ . '/..');
$args = array_slice($argv, 1);
$keep = in_array('--keep', $args, true);
$jsonOut = '';
foreach ($args as $a) if (strpos($a, '--json=') === 0) $jsonOut = substr($a, 7);

// Resolve the live database in a child process, then point this process's own connection at a
// scratch file: the engine records restore events through logAudit(), and those must not reach
// the live installation.
$probe = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($root . '/config/database.php', true) . '; echo DB_DRIVER, "\n", SQLITE_FILE;'));
[$driver, $sourceFile] = array_pad(explode("\n", trim($probe), 2), 2, '');
$driver = strtolower($driver);
$sourceFile = (string)(realpath($sourceFile) ?: $sourceFile);
if ($driver === 'mysql' || $sourceFile === '' || !is_file($sourceFile)) {
    fwrite(STDERR, "This drill restores SQLite installations into a throwaway file. For MySQL, run the ROOT backup and restore it into a separate staging database.\n");
    exit(2);
}
$work = sys_get_temp_dir() . '/oxyfit_drill_' . bin2hex(random_bytes(4));
@mkdir($work, 0700, true);
putenv('SQLITE_FILE=' . $work . '/scratch.sqlite');
putenv('DB_DRIVER=sqlite');

require_once $root . '/includes/functions.php';
require_once $root . '/includes/deployment.php';

$checks = [];
$fail = 0;
function drill(string $name, bool $ok, string $detail = ''): void {
    global $checks, $fail;
    $checks[] = ['check' => $name, 'ok' => $ok, 'detail' => $detail];
    if (!$ok) $fail++;
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . ($detail !== '' ? " ({$detail})" : '') . "\n";
}
function hashTree(string $dir): array {
    $out = [];
    if (!is_dir($dir)) return $out;
    foreach (oxyfitDeploymentListFiles($dir) as $rel) $out[$rel] = hash_file('sha256', $dir . '/' . $rel);
    ksort($out);
    return $out;
}

$storage = $work . '/storage';
$isoRoot = $work . '/isolated';
@mkdir($isoRoot . '/config', 0700, true);
@mkdir($isoRoot . '/uploads', 0700, true);
$isoDb = $isoRoot . '/restored.sqlite';
touch($isoDb);

echo "=== Backup and recovery drill ===\n";
echo 'Source database: ' . basename($sourceFile) . ' (' . number_format(filesize($sourceFile)) . " bytes)\n";

$sourceHashBefore = hash_file('sha256', $sourceFile);
$src = new PDO('sqlite:' . $sourceFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$src->exec('PRAGMA busy_timeout = 5000');
$src->exec('PRAGMA query_only = ON');
$sourceCounts = oxyfitDeploymentSqliteRowCounts($src, true);
$critical = array_values(array_intersect(['students', 'financials', 'invoices', 'enquiries', 'audit_logs', 'users', 'payslips', 'refunds'], array_keys($sourceCounts)));
// VACUUM renumbers implicit rowids, so tables are compared as sorted row sets.
$rowSets = function (PDO $p) use ($critical): array {
    $out = [];
    foreach ($critical as $t) {
        $rows = array_map('serialize', $p->query('SELECT * FROM "' . $t . '"')->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $out[$t] = hash('sha256', implode("\n", $rows));
    }
    return $out;
};
$sourceSets = $rowSets($src);

// 1. Backup.
$started = microtime(true);
$backup = oxyfitDeploymentBackupCreate(['root' => $root, 'storageRoot' => $storage, 'pdo' => $src, 'backupType' => 'manual_drill', 'actorUsername' => 'drill']);
$backupSecs = round(microtime(true) - $started, 2);
drill('Backup of database, configuration and uploads created and self-verified', !empty($backup['ok']), !empty($backup['ok']) ? "{$backup['files']} files, {$backup['tableCount']} tables, {$backupSecs}s" : (string)($backup['error'] ?? ''));
if (empty($backup['ok'])) { exit(1); }
$backupId = (string)$backup['backupId'];
$backupDir = $storage . '/backups/' . $backupId;
$manifest = json_decode((string)file_get_contents($backupDir . '/manifest.json'), true);

$paths = array_column((array)$manifest['files'], 'path');
$hasConfig = (bool)array_filter($paths, fn($p) => strpos($p, 'files/config/') === 0);
$hasUploads = (bool)array_filter($paths, fn($p) => strpos($p, 'files/uploads/') === 0);
drill('Backup contains the database, configuration and uploads', in_array((string)$manifest['database']['file'], $paths, true) && $hasConfig && $hasUploads);
drill('Backup row counts match the live database', $manifest['database']['rowCounts'] == $sourceCounts, count($sourceCounts) . ' tables, ' . array_sum($sourceCounts) . ' rows');

// 2. Independent integrity verification.
$verify = oxyfitDeploymentVerifyBackup($backupId, ['root' => $root, 'storageRoot' => $storage]);
drill('Independent verification: manifest checksum, file hashes, SQLite integrity and row counts', !empty($verify['ok']), implode(' ', (array)($verify['errors'] ?? [])));
$manifestJson = (string)file_get_contents($backupDir . '/manifest.json');
$leaks = [];
foreach (['config/app_key.php'] as $secretFile) {
    if (!is_file($root . '/' . $secretFile)) continue;
    if (preg_match_all("/'([A-Za-z0-9+\\/=_\\-]{24,})'/", (string)file_get_contents($root . '/' . $secretFile), $m)) {
        foreach ($m[1] as $secret) if (strpos($manifestJson, $secret) !== false) $leaks[] = $secretFile;
    }
}
drill('Manifest does not contain secret values', empty($leaks));

// 3. Tamper detection on a copy.
$tamperId = $backupId . '_tamper';
$tamperDir = $storage . '/backups/' . $tamperId;
foreach (oxyfitDeploymentListFiles($backupDir) as $rel) oxyfitDeploymentCopyFile($backupDir . '/' . $rel, $tamperDir . '/' . $rel);
$tm = json_decode((string)file_get_contents($tamperDir . '/manifest.json'), true);
$tm['backupId'] = $tamperId;
file_put_contents($tamperDir . '/manifest.json', json_encode($tm));
$dbCopy = $tamperDir . '/' . $manifest['database']['file'];
$fh = fopen($dbCopy, 'r+b'); fseek($fh, (int)(filesize($dbCopy) / 2)); $b = fread($fh, 1); fseek($fh, (int)(filesize($dbCopy) / 2)); fwrite($fh, chr(ord($b) ^ 0xFF)); fclose($fh);
$vt = oxyfitDeploymentVerifyBackup($tamperId, ['root' => $root, 'storageRoot' => $storage]);
drill('A tampered backup fails verification', empty($vt['ok']));
$rt = oxyfitDeploymentRestoreBackup($tamperId, ['root' => $isoRoot, 'storageRoot' => $storage, 'pdo' => new PDO('sqlite:' . $isoDb), 'explicitAuthorised' => true]);
drill('A tampered backup is refused for restore', empty($rt['ok']));
oxyfitDeploymentRemoveTree($tamperDir);

// 4. Restore without authorisation is refused.
$ru = oxyfitDeploymentRestoreBackup($backupId, ['root' => $isoRoot, 'storageRoot' => $storage, 'pdo' => new PDO('sqlite:' . $isoDb)]);
drill('Restore without explicit authorisation is refused', empty($ru['ok']));

// 5. Restore into the isolated directory.
$started = microtime(true);
$isoPdo = new PDO('sqlite:' . $isoDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$restore = oxyfitDeploymentRestoreBackup($backupId, ['root' => $isoRoot, 'storageRoot' => $storage, 'pdo' => $isoPdo, 'explicitAuthorised' => true, 'actorUsername' => 'drill']);
$isoPdo = null;
$restoreSecs = round(microtime(true) - $started, 2);
drill('Authorised restore into an isolated directory succeeds (with a pre-restore safety backup)', !empty($restore['ok']) && !empty($restore['safetyBackupId']), !empty($restore['ok']) ? "{$restoreSecs}s" : (string)($restore['error'] ?? ''));

$restored = new PDO('sqlite:' . $isoDb, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
drill('Restored database passes PRAGMA integrity_check', strtolower((string)$restored->query('PRAGMA integrity_check')->fetchColumn()) === 'ok');
$restoredCounts = oxyfitDeploymentSqliteRowCounts($restored, true);
$diff = [];
foreach ($sourceCounts as $t => $c) if (($restoredCounts[$t] ?? -1) !== $c) $diff[] = "{$t}: {$c} vs " . ($restoredCounts[$t] ?? 'missing');
drill('Every table has the same row count after restore', empty($diff) && count($restoredCounts) === count($sourceCounts), empty($diff) ? count($restoredCounts) . ' tables' : implode('; ', array_slice($diff, 0, 5)));
$restoredSets = $rowSets($restored);
$critDiff = array_keys(array_diff_assoc($sourceSets, $restoredSets));
drill('Members, payments, invoices, CRM, audit, users, payslips and refunds are identical row by row', empty($critDiff),
    empty($critDiff) ? implode(', ', array_map(fn($t) => "{$t}={$sourceCounts[$t]}", $critical)) : 'differs: ' . implode(', ', $critDiff));
$restored = null;

$srcUploads = hashTree($root . '/uploads');
$isoUploads = hashTree($isoRoot . '/uploads');
drill('Every uploaded file restored with the same SHA-256', $srcUploads === $isoUploads, count($srcUploads) . ' files');
$cfgOk = true; $cfgCount = 0;
foreach (oxyfitDeploymentBackupLocalConfigFiles() as $rel) {
    if (!is_file($root . '/' . $rel)) continue;
    $cfgCount++;
    if (!is_file($isoRoot . '/' . $rel) || hash_file('sha256', $root . '/' . $rel) !== hash_file('sha256', $isoRoot . '/' . $rel)) $cfgOk = false;
}
drill('Configuration and local secret files restored with the same SHA-256', $cfgOk, "{$cfgCount} files");

// 6. Source untouched.
$liveAfterCounts = oxyfitDeploymentSqliteRowCounts($src, true);
$liveAfterSets = $rowSets($src);
$src = null;
drill('Live database was not modified by the drill (file hash, every row count, critical row sets)',
    hash_file('sha256', $sourceFile) === $sourceHashBefore && $liveAfterCounts === $sourceCounts && $liveAfterSets === $sourceSets);

$report = [
    'ranAt' => gmdate('c'),
    'source' => basename($sourceFile),
    'sourceBytes' => filesize($sourceFile),
    'tables' => count($sourceCounts),
    'rows' => array_sum($sourceCounts),
    'backupId' => $backupId,
    'backupFiles' => count($paths),
    'backupBytes' => (int)$manifest['sizeBytes'],
    'manifestChecksum' => (string)$manifest['checksum'],
    'backupSeconds' => $backupSecs,
    'restoreSeconds' => $restoreSecs,
    'checks' => $checks,
    'failed' => $fail,
];
if ($jsonOut !== '') file_put_contents($jsonOut, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
if (!$keep) oxyfitDeploymentRemoveTree($work); else echo "Kept drill directory: {$work}\n";
echo "\n" . (count($checks) - $fail) . " passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
