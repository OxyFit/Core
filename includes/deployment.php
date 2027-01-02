<?php
// OxyFit - Production Deployment, Installation-State, Upgrade, Backup & Rollback Engine
//
// Design rules:
// - Existing production installations are never treated as fresh installs.
// - Files are extracted into a separate staging directory; live files are only
//   switched after validation, verified backup and controlled migrations.
// - Protected customer files (config/database.php, app keys, installed.lock, .env,
//   uploads, backups, runtime DB files) are never overwritten by a release ZIP.
// - Database changes are non-destructive, versioned, dependency-checked and
//   recorded with execution status/timestamps. MySQL DDL implicit-commit behaviour
//   is tracked explicitly.
// - Rollback restores the previous release code only; database backups are never
//   restored automatically because newer customer transactions may exist.
// - All functions accept optional root/storageRoot/PDO overrides for isolated tests.

if (!defined('OXYFIT_DEPLOYMENT_LOCK_FILE')) {
    define('OXYFIT_DEPLOYMENT_LOCK_FILE', 'config/deployment.lock');
}
require_once __DIR__ . '/maintenance.php';

/* =========================================================================
 * Path, storage, filesystem & safe-logging helpers
 * ========================================================================= */

function oxyfitDeploymentRoot(array $opts = []): string {
    $root = !empty($opts['root']) ? (string)$opts['root'] : dirname(__DIR__);
    $real = realpath($root);
    $root = $real !== false ? $real : rtrim(str_replace('\\', '/', $root), '/');
    return rtrim(str_replace('\\', '/', $root), '/');
}

function oxyfitDeploymentStorageRoot(array $opts = []): string {
    if (!empty($opts['storageRoot'])) {
        return rtrim(str_replace('\\', '/', (string)$opts['storageRoot']), '/');
    }
    $env = getenv('OXYFIT_DEPLOYMENT_STORAGE_DIR');
    if ($env !== false && trim((string)$env) !== '') {
        return rtrim(str_replace('\\', '/', trim((string)$env)), '/');
    }
    $root = oxyfitDeploymentRoot($opts);
    $parent = dirname($root);
    if ($parent && $parent !== $root && is_dir($parent) && is_writable($parent)) {
        return rtrim(str_replace('\\', '/', $parent), '/') . '/.oxyfit-deployment';
    }
    return $root . '/backups/deployment';
}

function oxyfitDeploymentStoragePath(string $segment, array $opts = []): string {
    $base = oxyfitDeploymentStorageRoot($opts);
    $segment = trim(str_replace('\\', '/', $segment), '/');
    return $segment === '' ? $base : $base . '/' . $segment;
}

function oxyfitDeploymentLockPath(array $opts = []): string {
    return oxyfitDeploymentRoot($opts) . '/' . OXYFIT_DEPLOYMENT_LOCK_FILE;
}

function oxyfitDeploymentEnsureStorage(array $opts = []): array {
    $storage = oxyfitDeploymentStorageRoot($opts);
    $dirs = [
        $storage,
        $storage . '/uploads',
        $storage . '/staging',
        $storage . '/backups',
        $storage . '/releases',
        $storage . '/runs',
        $storage . '/logs',
    ];
    foreach ($dirs as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
    }
    if (!is_dir($storage)) {
        return ['ok' => false, 'error' => 'Deployment storage directory could not be created.'];
    }
    // Defense in depth if the fallback storage lives inside the webroot.
    $ht = $storage . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
    }
    if (!is_file($storage . '/index.html')) {
        @file_put_contents($storage . '/index.html', '');
    }
    foreach (['uploads', 'staging', 'backups', 'releases', 'runs', 'logs'] as $sub) {
        $subHt = $storage . '/' . $sub . '/.htaccess';
        if (!is_file($subHt)) {
            @file_put_contents($subHt, "Require all denied\n");
        }
    }
    if (!is_writable($storage)) {
        return ['ok' => false, 'error' => 'Deployment storage directory is not writable.'];
    }
    return ['ok' => true, 'storageRoot' => $storage];
}

function oxyfitDeploymentNormalizeRelativePath(string $path): string {
    $path = str_replace('\\', '/', $path);
    $path = preg_replace('#/+#', '/', $path) ?? $path;
    $path = ltrim($path, '/');
    if ($path === '' || $path === '.') return '';
    return rtrim($path, '/');
}

/**
 * Paths that represent customer data, secrets or runtime state. Release ZIPs may
 * never contain them and the release switch never overwrites them.
 */
function oxyfitDeploymentIsProtectedRelativePath(string $relPath): bool {
    $p = strtolower(oxyfitDeploymentNormalizeRelativePath($relPath));
    if ($p === '') return false;
    $base = basename($p);
    if ($p === '.env' || (strpos($base, '.env.') === 0 && $base !== '.env.example')) return true;
    if ($base === '.bootstrap_credentials.json' || $base === 'db.json') return true;
    if (preg_match('/\.sqlite(-wal|-shm)?$/', $base)) return true;
    if (preg_match('/\.(zip|tar|gz|tgz|rar|7z|phar)$/', $base)) return true;
    if ($p === 'config/database.php' || $p === 'config/app_key.php' || $p === 'config/installed.lock' || $p === 'config/local_dev_password.txt') return true;
    if (strpos($p, 'config/.bootstrap_credentials.json') === 0) return true;
    if ($p === 'config/deployment.lock' || $p === 'config/maintenance.json') return true;
    foreach (['uploads/', 'backups/', 'audit/', '.git/', '.agents/', 'whatsapp-bridge/sessions/', 'node_modules/', 'vendor/'] as $prefix) {
        if (strpos($p, $prefix) === 0) return true;
    }
    foreach (['uploads', 'backups', 'audit', '.git', '.agents'] as $dir) {
        if ($p === $dir) return true;
    }
    if ($p === '.cpanel.yml') return true;
    return false;
}

function oxyfitDeploymentIsHiddenPath(string $relPath): bool {
    $p = oxyfitDeploymentNormalizeRelativePath($relPath);
    if ($p === '') return false;
    foreach (explode('/', $p) as $part) {
        if ($part === '' || $part === '.' || $part === '..') return true;
        if (strpos($part, '.') === 0 && !in_array($part, ['.htaccess', '.gitkeep', '.well-known'], true)) {
            return true;
        }
    }
    return false;
}

function oxyfitDeploymentValidateId(string $id): bool {
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,110}$/', $id);
}

function oxyfitDeploymentSafePath(string $baseDir, string $relative): ?string {
    $relative = oxyfitDeploymentNormalizeRelativePath($relative);
    if ($relative === '' || strpos($relative, "\0") !== false) return null;
    if (strpos($relative, '../') !== false || $relative === '..' || strpos($relative, '/..') !== false) return null;
    if (preg_match('#^[A-Za-z]:#', $relative) || strpos($relative, '://') !== false) return null;
    $base = rtrim(str_replace('\\', '/', $baseDir), '/');
    return $base . '/' . $relative;
}

function oxyfitDeploymentRemoveTree(string $path): bool {
    if (!file_exists($path) && !is_link($path)) return true;
    if (is_file($path) || is_link($path)) return @unlink($path);
    $it = @new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    if ($it) {
        foreach ($it as $item) {
            $p = $item->getPathname();
            if ($item->isLink() || $item->isFile()) {
                @unlink($p);
            } else {
                @rmdir($p);
            }
        }
    }
    return @rmdir($path);
}

function oxyfitDeploymentCopyFile(string $src, string $dest): bool {
    $dir = dirname($dest);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $in = @fopen($src, 'rb');
    if (!$in) return false;
    $tmp = $dest . '.tmp_' . bin2hex(random_bytes(6));
    $out = @fopen($tmp, 'wb');
    if (!$out) {
        fclose($in);
        return false;
    }
    $ok = stream_copy_to_stream($in, $out) !== false;
    fclose($in);
    fclose($out);
    if (!$ok) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $dest)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function oxyfitDeploymentListFiles(string $root, array $excludeTopDirs = []): array {
    $root = rtrim(str_replace('\\', '/', $root), '/');
    if (!is_dir($root)) return [];
    $out = [];
    $skip = [];
    foreach ($excludeTopDirs as $d) $skip[strtolower(trim($d, '/'))] = true;
    $it = @new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    if (!$it) return [];
    foreach ($it as $item) {
        $full = str_replace('\\', '/', $item->getPathname());
        if (strpos($full, $root . '/') !== 0) continue;
        $rel = substr($full, strlen($root) + 1);
        $rel = oxyfitDeploymentNormalizeRelativePath($rel);
        if ($rel === '') continue;
        $first = strtolower(explode('/', $rel)[0]);
        if (isset($skip[$first])) {
            if ($item->isDir()) {
                // Skip directory subtree by checking prefix on each entry; SELF_FIRST cannot skip easily.
            }
            continue;
        }
        if ($item->isDir()) continue;
        if ($item->isLink()) continue;
        $out[] = $rel;
    }
    sort($out);
    return $out;
}

function oxyfitDeploymentCountTree(string $dir): array {
    $files = 0;
    $bytes = 0;
    if (!is_dir($dir)) return ['files' => 0, 'bytes' => 0];
    $it = @new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    if ($it) {
        foreach ($it as $item) {
            if ($item->isFile() && !$item->isLink()) {
                $files++;
                $bytes += (int)$item->getSize();
            }
        }
    }
    return ['files' => $files, 'bytes' => $bytes];
}

function oxyfitDeploymentSha256File(string $path): string {
    return is_file($path) ? (string)hash_file('sha256', $path) : '';
}

function oxyfitDeploymentReadJson(string $path): ?array {
    if (!is_file($path) || !is_readable($path)) return null;
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

function oxyfitDeploymentWriteJson(string $path, array $data): bool {
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return false;
    $tmp = $path . '.tmp_' . bin2hex(random_bytes(6));
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) return false;
    if (@file_put_contents($tmp, $json) === false) return false;
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function oxyfitDeploymentSanitizeData($value, int $depth = 0) {
    if ($depth > 6) return '[truncated]';
    if (is_array($value)) {
        $out = [];
        $i = 0;
        foreach ($value as $k => $v) {
            if ($i++ > 150) { $out['_truncated'] = true; break; }
            $key = is_string($k) ? $k : (string)$k;
            if (preg_match('/(pass(word)?|secret|token|api_?key|private_?key|credential|authorization|cookie)/i', $key)) {
                $out[$key] = ($v === '' || $v === null) ? '' : '[redacted]';
                continue;
            }
            $out[$key] = oxyfitDeploymentSanitizeData($v, $depth + 1);
        }
        return $out;
    }
    if (is_string($value)) {
        $s = $value;
        // Strip query-string secrets and bearer tokens from any logged message.
        $s = preg_replace('/(Bearer\s+)[A-Za-z0-9._\-]+/i', '$1[redacted]', $s) ?? $s;
        $s = preg_replace('/(password|passwd|pwd|secret|token|api[_-]?key)\s*[=:]\s*[^\s,;]+/i', '$1=[redacted]', $s) ?? $s;
        if (function_exists('mb_substr')) $s = mb_substr($s, 0, 1000);
        else $s = substr($s, 0, 1000);
        return $s;
    }
    return $value;
}

function oxyfitDeploymentStripPaths(string $message, array $opts = []): string {
    $root = oxyfitDeploymentRoot($opts);
    $storage = oxyfitDeploymentStorageRoot($opts);
    $message = str_replace([$storage, $root], ['[storage]', '[app]'], $message);
    $message = preg_replace('#(?:/Users|/home|/var|/tmp|/private)/[^\s\'"]+#', '[path]', $message) ?? $message;
    $message = preg_replace('#[A-Za-z]:\\\\\\\\[^\s\'"]+#', '[path]', $message) ?? $message;
    return trim($message);
}

function oxyfitDeploymentLogEvent(string $event, array $data = [], array $opts = []): void {
    $storage = oxyfitDeploymentStorageRoot($opts);
    if (!is_dir($storage . '/logs')) @mkdir($storage . '/logs', 0700, true);
    $line = [
        'at' => date('c'),
        'event' => $event,
        'data' => oxyfitDeploymentSanitizeData($data),
    ];
    $json = json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json !== false) {
        @file_put_contents($storage . '/logs/deployment.log', $json . "\n", FILE_APPEND | LOCK_EX);
    }
}

function oxyfitDeploymentAudit(string $action, string $summary, array $details = [], ?array $actor = null, array $opts = []): void {
    try {
        if (function_exists('logAudit')) {
            logAudit('deployment', $action, 'deployment', (string)($details['runId'] ?? ($details['uploadId'] ?? 'deployment')), $summary, oxyfitDeploymentSanitizeData($details), $actor);
        }
    } catch (Throwable $e) {
        // Audit persistence must never break a deployment response; file log still records it.
    }
    try {
        if (function_exists('logActivity')) {
            $who = is_array($actor) ? (string)($actor['username'] ?? 'root') : 'system';
            logActivity('Deployment: ' . ucfirst(str_replace('_', ' ', $action)), $summary, 'system', $who, 'deployment_' . $action, 'inst_default', 'HQ', is_array($actor) ? ($actor['id'] ?? null) : null, true);
        }
    } catch (Throwable $e) {}
    oxyfitDeploymentLogEvent('audit.' . $action, ['summary' => $summary, 'details' => $details], $opts);
}

/* =========================================================================
 * Release metadata, lazy schema helper, direct DB connection
 * ========================================================================= */

function oxyfitDeploymentEnsureSchemaHelpers(): void {
    if (!function_exists('inspectSchemaAgainstCodebase')) {
        require_once __DIR__ . '/migrations.php';
    }
}

function oxyfitDeploymentReadReleaseMeta(string $root): array {
    $versionFile = $root . '/version.txt';
    $metaFile = $root . '/config/release_metadata.json';
    $appVersion = is_file($versionFile) ? trim((string)@file_get_contents($versionFile)) : '';
    $meta = oxyfitDeploymentReadJson($metaFile) ?: [];
    $releaseVersion = trim((string)($meta['version'] ?? ''));
    $ecosystem = trim((string)($meta['ecosystemRelease'] ?? ''));
    $errors = [];
    if ($appVersion === '' || !preg_match('/^[0-9]+(\.[0-9]+){1,3}([-+.][A-Za-z0-9]+)?$/', $appVersion)) {
        $errors[] = 'version.txt is missing or not a valid version.';
    }
    if (!is_array($meta) || empty($meta)) {
        $errors[] = 'config/release_metadata.json is missing or invalid.';
    } elseif ($releaseVersion !== '' && $appVersion !== '' && $releaseVersion !== $appVersion) {
        $errors[] = 'version.txt and config/release_metadata.json versions do not match.';
    }
    return [
        'appVersion' => $appVersion,
        'releaseVersion' => $releaseVersion,
        'ecosystemRelease' => $ecosystem,
        'project' => (string)($meta['project'] ?? 'OxyFit'),
        'releaseDate' => (string)($meta['releaseDate'] ?? ''),
        'metadata' => $meta,
        'valid' => empty($errors),
        'errors' => $errors,
    ];
}

function oxyfitDeploymentBuildPdo(string $driver, array $cfg): ?PDO {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    try {
        if ($driver === 'mysql') {
            $host = (string)($cfg['host'] ?? '');
            $port = (string)($cfg['port'] ?? '3306');
            $name = (string)($cfg['name'] ?? '');
            $user = (string)($cfg['user'] ?? '');
            $pass = (string)($cfg['pass'] ?? '');
            $charset = (string)($cfg['charset'] ?? 'utf8mb4');
            if ($host === '' || $name === '' || $user === '') return null;
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";
            return new PDO($dsn, $user, $pass, $options + [PDO::ATTR_TIMEOUT => 4]);
        }
        if ($driver === 'sqlite') {
            $file = (string)($cfg['file'] ?? '');
            if ($file === '') return null;
            // Never create a new empty database while detecting/backing up.
            if ($file !== ':memory:' && !is_file($file)) return null;
            $pdo = new PDO('sqlite:' . $file, null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            $pdo->exec('PRAGMA busy_timeout = 5000;');
            return $pdo;
        }
    } catch (Throwable $e) {
        return null;
    }
    return null;
}

function oxyfitDeploymentConfigFromConstants(string $root): array {
    if (!function_exists('oxyfitDeploymentConstantsDefined')) {
        // helper wrapper defined below
    }
    if (!defined('DB_DRIVER')) {
        $cfgFile = $root . '/config/database.php';
        if (is_file($cfgFile) && is_readable($cfgFile)) {
            require_once $cfgFile;
        }
    }
    $driver = defined('DB_DRIVER') ? strtolower((string)(getenv('DB_DRIVER') ?: DB_DRIVER)) : 'auto';
    if ($driver === 'auto') {
        $driver = defined('DB_HOST') && defined('DB_NAME') ? 'mysql' : (defined('SQLITE_FILE') ? 'sqlite' : 'sqlite');
    }
    $cfg = [
        'driver' => $driver,
        'host' => defined('DB_HOST') ? (string)constant('DB_HOST') : '',
        'port' => defined('DB_PORT') ? (string)constant('DB_PORT') : '3306',
        'name' => defined('DB_NAME') ? (string)constant('DB_NAME') : '',
        'user' => defined('DB_USER') ? (string)constant('DB_USER') : '',
        'pass' => defined('DB_PASS') ? (string)constant('DB_PASS') : '',
        'charset' => defined('DB_CHARSET') ? (string)constant('DB_CHARSET') : 'utf8mb4',
        'file' => defined('SQLITE_FILE') ? (string)constant('SQLITE_FILE') : '',
    ];
    $envSqlite = getenv('SQLITE_FILE');
    if ($driver === 'sqlite' && $envSqlite !== false && trim((string)$envSqlite) !== '') {
        $cfg['file'] = trim((string)$envSqlite);
    }
    return $cfg;
}

/**
 * Connect directly from config/database.php without calling getDB() (which would
 * trigger automatic legacy migrations). Returns pdo/driver/config/error.
 */
function oxyfitDeploymentConnect(array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    if (!empty($opts['pdo']) && $opts['pdo'] instanceof PDO) {
        return [
            'pdo' => $opts['pdo'],
            'driver' => $opts['pdo']->getAttribute(PDO::ATTR_DRIVER_NAME),
            'config' => [],
            'error' => null,
        ];
    }
    $configFile = $root . '/config/database.php';
    if (!is_file($configFile) || !is_readable($configFile)) {
        return ['pdo' => null, 'driver' => 'none', 'config' => [], 'error' => 'Database configuration file is not present.'];
    }
    // Evaluates constants from config/database.php. When included in a process that
    // already defined them (tests), constants stay as the active environment values.
    $cfg = oxyfitDeploymentConfigFromConstants($root);
    $pdo = oxyfitDeploymentBuildPdo($cfg['driver'], $cfg);
    if (!$pdo) {
        return ['pdo' => null, 'driver' => $cfg['driver'], 'config' => $cfg, 'error' => 'Unable to connect to the configured database.'];
    }
    try {
        $pdo->query('SELECT 1');
    } catch (Throwable $e) {
        return ['pdo' => null, 'driver' => $cfg['driver'], 'config' => $cfg, 'error' => 'Database connection test failed.'];
    }
    return ['pdo' => $pdo, 'driver' => $cfg['driver'], 'config' => $cfg, 'error' => null];
}

function oxyfitDeploymentSqliteFileFromPdo(PDO $pdo): string {
    try {
        $stmt = $pdo->query('PRAGMA database_list');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        foreach ($rows as $row) {
            if (($row['name'] ?? '') === 'main') return (string)($row['file'] ?? '');
        }
    } catch (Throwable $e) {}
    return '';
}

function oxyfitDeploymentGetTableColumnsLite(PDO $pdo, string $table, string $driver): array {
    if (function_exists('getTableColumns')) {
        return getTableColumns($pdo, $table, $driver);
    }
    $cols = [];
    try {
        if ($driver === 'sqlite') {
            $rows = $pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) $cols[] = strtolower((string)($r['name'] ?? ''));
        } else {
            $rows = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) $cols[] = strtolower((string)($r['Field'] ?? ''));
        }
    } catch (Throwable $e) {}
    return $cols;
}

function oxyfitDeploymentSchemaSummary(PDO $pdo, array $opts = []): array {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $tables = [];
    try {
        if ($driver === 'sqlite') {
            $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        }
    } catch (Throwable $e) {}
    $tableMap = [];
    foreach ($tables as $t) $tableMap[strtolower((string)$t)] = true;
    $coreTables = ['config', 'institutions', 'branches', 'users', 'students', 'financials'];
    $appTableCount = 0;
    foreach ($coreTables as $ct) {
        if (isset($tableMap[$ct])) $appTableCount++;
    }
    $hasAppTables = $appTableCount > 0;
    $inspect = ['existingCount' => count($tables), 'missingTables' => [], 'missingColumns' => [], 'needsMigration' => false];
    if ($hasAppTables) {
        oxyfitDeploymentEnsureSchemaHelpers();
        if (function_exists('inspectSchemaAgainstCodebase')) {
            try { $inspect = inspectSchemaAgainstCodebase($pdo); } catch (Throwable $e) {}
        }
    }
    // Legacy/new tables missing from inspectSchemaAgainstCodebase are still checked via core table presence.
    if (!$hasAppTables) {
        $inspect['needsMigration'] = true;
    }
    return [
        'driver' => $driver,
        'tables' => $tables,
        'tableCount' => count($tables),
        'hasAppTables' => $hasAppTables,
        'coreTableCount' => $appTableCount,
        'hasMigrationRegistry' => isset($tableMap['schema_migrations']),
        'hasRunsTable' => isset($tableMap['deployment_runs']),
        'hasReleasesTable' => isset($tableMap['deployment_releases']),
        'hasBackupsTable' => isset($tableMap['deployment_backups']),
        'missingTables' => $inspect['missingTables'] ?? [],
        'missingColumns' => $inspect['missingColumns'] ?? [],
        'needsMigration' => !empty($inspect['needsMigration']) || empty($inspect['missingTables']) && $hasAppTables && ($inspect['existingCount'] ?? 0) < 20 ? false : !empty($inspect['needsMigration']),
    ];
}

function oxyfitDeploymentReadRegistry(PDO $pdo, array $schema = []): array {
    $hasRegistry = $schema['hasMigrationRegistry'] ?? false;
    if (!$hasRegistry) {
        try {
            $chk = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='schema_migrations'")->fetchColumn()
                : $pdo->query("SHOW TABLES LIKE 'schema_migrations'")->fetchColumn();
            $hasRegistry = (bool)$chk;
        } catch (Throwable $e) {}
    }
    $migrations = [];
    if ($hasRegistry) {
        try {
            $migrations = $pdo->query('SELECT * FROM schema_migrations ORDER BY startedAt ASC, migrationId ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}
    }
    $runs = [];
    $runsTable = $schema['hasRunsTable'] ?? false;
    if (!$runsTable) {
        try {
            $chk = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deployment_runs'")->fetchColumn()
                : $pdo->query("SHOW TABLES LIKE 'deployment_runs'")->fetchColumn();
            $runsTable = (bool)$chk;
        } catch (Throwable $e) {}
    }
    if ($runsTable) {
        try {
            $runs = $pdo->query('SELECT * FROM deployment_runs ORDER BY startedAt DESC, createdAt DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}
    }
    $releases = [];
    $releasesTable = $schema['hasReleasesTable'] ?? false;
    if ($releasesTable) {
        try {
            $releases = $pdo->query('SELECT * FROM deployment_releases ORDER BY activatedAt DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}
    }
    $backups = [];
    $backupsTable = $schema['hasBackupsTable'] ?? false;
    if ($backupsTable) {
        try {
            $backups = $pdo->query('SELECT * FROM deployment_backups ORDER BY createdAt DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {}
    }
    $completed = [];
    $failedPartial = [];
    $failedClean = [];
    $running = [];
    foreach ($migrations as $m) {
        $st = strtolower((string)($m['status'] ?? ''));
        if ($st === 'completed') {
            $completed[(string)$m['migrationId']] = $m;
        } elseif ($st === 'running') {
            $running[] = $m;
            $failedPartial[] = $m;
        } elseif ($st === 'failed') {
            if ((int)($m['partial'] ?? 0) === 1) $failedPartial[] = $m;
            else $failedClean[] = $m;
        }
    }
    return [
        'hasRegistry' => $hasRegistry,
        'migrations' => $migrations,
        'completed' => $completed,
        'failedPartial' => $failedPartial,
        'failedClean' => $failedClean,
        'running' => $running,
        'runs' => $runs,
        'releases' => $releases,
        'backups' => $backups,
    ];
}

function oxyfitDeploymentInstallMetadata(PDO $pdo, array $schema = []): array {
    $info = [
        'installMarker' => '',
        'configKeys' => [],
        'recordedAppVersion' => '',
        'recordedSchemaVersion' => '',
        'appBaseUrl' => '',
        'hasAppBaseUrl' => false,
    ];
    $tables = [];
    foreach (($schema['tables'] ?? []) as $t) $tables[strtolower((string)$t)] = true;
    if (isset($tables['config'])) {
        try {
            $rows = $pdo->query("SELECT `key`, `value` FROM config WHERE `key` IN ('app_version_installed','schema_version','appBaseUrl','installedAt','appTitle')")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $k = (string)$r['key'];
                $v = (string)($r['value'] ?? '');
                if ($k === 'app_version_installed') $info['recordedAppVersion'] = trim($v);
                elseif ($k === 'schema_version') $info['recordedSchemaVersion'] = trim($v);
                elseif ($k === 'appBaseUrl') { $info['appBaseUrl'] = trim($v); $info['hasAppBaseUrl'] = $v !== ''; }
                if (in_array($k, ['appBaseUrl', 'installedAt', 'appTitle'], true)) $info['configKeys'][$k] = true;
            }
        } catch (Throwable $e) {}
    }
    return $info;
}

function oxyfitDeploymentTenantSummary(PDO $pdo, array $schema = []): array {
    $out = ['institutions' => 0, 'adminUsers' => 0, 'rootUsers' => 0, 'hasTenants' => false, 'hasAdmin' => false, 'queryable' => false];
    $tables = [];
    foreach (($schema['tables'] ?? []) as $t) $tables[strtolower((string)$t)] = true;
    if (isset($tables['institutions'])) {
        try {
            $out['institutions'] = (int)$pdo->query('SELECT COUNT(*) FROM institutions')->fetchColumn();
            $out['queryable'] = true;
        } catch (Throwable $e) {}
    }
    if (isset($tables['users'])) {
        try {
            $out['adminUsers'] = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) IN ('admin','root','super_admin','tenant_admin') OR LOWER(username) IN ('root','admin')")->fetchColumn();
            $out['rootUsers'] = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role) IN ('root','super_admin') OR LOWER(username) = 'root'")->fetchColumn();
            $out['queryable'] = true;
        } catch (Throwable $e) {}
    }
    $out['hasTenants'] = $out['institutions'] > 0;
    $out['hasAdmin'] = $out['adminUsers'] > 0;
    return $out;
}

function oxyfitDeploymentLockStatus(array $opts = []): array {
    $path = oxyfitDeploymentLockPath($opts);
    if (!is_file($path)) {
        return ['exists' => false, 'active' => false, 'stale' => false, 'data' => null];
    }
    $data = oxyfitDeploymentReadJson($path) ?: [];
    $expires = (int)($data['expiresAtTs'] ?? 0);
    if ($expires <= 0 && !empty($data['expiresAt'])) {
        $expires = strtotime((string)$data['expiresAt']) ?: 0;
    }
    $now = time();
    $active = $expires > $now;
    // A live flock held by another process always wins, even if its lease is near expiry.
    $fp = @fopen($path, 'r');
    if ($fp) {
        $wouldLock = @flock($fp, LOCK_EX | LOCK_NB);
        if (!$wouldLock) {
            $active = true;
        } elseif ($wouldLock) {
            @flock($fp, LOCK_UN);
        }
        @fclose($fp);
    }
    return [
        'exists' => true,
        'active' => $active,
        'stale' => !$active,
        'data' => $data,
    ];
}

function oxyfitDeploymentAcquireLock(string $runId, array $opts = []): array {
    $path = oxyfitDeploymentLockPath($opts);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Deployment lock directory is not available.'];
    }
    $fp = @fopen($path, 'c+');
    if (!$fp) {
        return ['ok' => false, 'error' => 'Deployment lock could not be opened.'];
    }
    if (!@flock($fp, LOCK_EX | LOCK_NB)) {
        @fclose($fp);
        $status = oxyfitDeploymentLockStatus($opts);
        return ['ok' => false, 'locked' => true, 'error' => 'Another deployment is already in progress.', 'lock' => $status['data']];
    }
    rewind($fp);
    $existingRaw = stream_get_contents($fp);
    $existing = is_string($existingRaw) ? (json_decode($existingRaw, true) ?: []) : [];
    $now = time();
    $ttl = (int)(getenv('OXYFIT_DEPLOYMENT_LOCK_TTL') ?: 1800);
    if ($ttl < 120) $ttl = 120;
    $existingExpires = (int)($existing['expiresAtTs'] ?? 0);
    if (!empty($existing['runId']) && $existing['runId'] !== $runId && $existingExpires > $now) {
        @flock($fp, LOCK_UN);
        @fclose($fp);
        return ['ok' => false, 'locked' => true, 'error' => 'Another deployment is already in progress.', 'lock' => $existing];
    }
    $data = [
        'runId' => $runId,
        'pid' => function_exists('getmypid') ? getmypid() : null,
        'startedAt' => date('c', $now),
        'startedAtTs' => $now,
        'expiresAt' => date('c', $now + $ttl),
        'expiresAtTs' => $now + $ttl,
        'mode' => (string)($opts['mode'] ?? 'deploy'),
    ];
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data, JSON_UNESCAPED_SLASHES));
    fflush($fp);
    $GLOBALS['__oxyfit_deployment_lock_handle'] = $fp;
    $GLOBALS['__oxyfit_deployment_lock_path'] = $path;
    $GLOBALS['__oxyfit_deployment_lock_run'] = $runId;
    $GLOBALS['__oxyfit_deployment_lock_root'] = oxyfitDeploymentRoot($opts);
    // Every locked operation (deploy, restore, repair, reset) runs in maintenance mode.
    oxyfitMaintenanceStart($runId, (string)$data['mode'], ['root' => oxyfitDeploymentRoot($opts)]);
    return ['ok' => true, 'runId' => $runId, 'path' => $path, 'data' => $data];
}

function oxyfitDeploymentReleaseLock(?string $runId = null): void {
    $fp = $GLOBALS['__oxyfit_deployment_lock_handle'] ?? null;
    $path = $GLOBALS['__oxyfit_deployment_lock_path'] ?? '';
    $owned = $GLOBALS['__oxyfit_deployment_lock_run'] ?? '';
    $lockRoot = $GLOBALS['__oxyfit_deployment_lock_root'] ?? ($path !== '' ? dirname($path, 2) : '');
    if ($lockRoot !== '') oxyfitMaintenanceEnd(($runId ?? $owned) ?: null, ['root' => $lockRoot]);
    if (is_resource($fp)) {
        if ($path !== '' && is_file($path)) {
            $current = oxyfitDeploymentReadJson($path);
            if (is_array($current) && ($runId === null || (string)($current['runId'] ?? '') === $owned)) {
                @unlink($path);
            }
        }
        @flock($fp, LOCK_UN);
        @fclose($fp);
    } elseif ($path !== '' && is_file($path) && $runId !== null) {
        $current = oxyfitDeploymentReadJson($path);
        if (is_array($current) && (string)($current['runId'] ?? '') === $runId) @unlink($path);
    }
    unset($GLOBALS['__oxyfit_deployment_lock_handle'], $GLOBALS['__oxyfit_deployment_lock_path'], $GLOBALS['__oxyfit_deployment_lock_run'], $GLOBALS['__oxyfit_deployment_lock_root']);
}

/* =========================================================================
 * Migration catalog, validation & execution engine
 * ========================================================================= */

function oxyfitDeploymentMigrationCatalog(?string $sourceRoot = null, array $opts = []): array {
    if (!empty($opts['catalog']) && is_array($opts['catalog'])) {
        return $opts['catalog'];
    }
    $root = $sourceRoot ? rtrim(str_replace('\\', '/', $sourceRoot), '/') : oxyfitDeploymentRoot($opts);
    $file = $root . '/includes/deployment_migrations.php';
    if (!is_file($file) || !is_readable($file)) {
        return [];
    }
    $catalog = @require $file;
    return is_array($catalog) ? $catalog : [];
}

function oxyfitDeploymentCallableSource($callable): string {
    if (!($callable instanceof Closure)) return '';
    try {
        $rf = new ReflectionFunction($callable);
        $file = $rf->getFileName();
        $start = $rf->getStartLine();
        $end = $rf->getEndLine();
        if (!$file || !is_file($file) || !$start || !$end) return '';
        $lines = @file($file);
        if (!is_array($lines)) return '';
        $slice = array_slice($lines, max(0, $start - 1), max(1, $end - $start + 1));
        return implode('', $slice);
    } catch (Throwable $e) {
        return '';
    }
}

function oxyfitDeploymentCallableSourceHash($callable): string {
    $src = oxyfitDeploymentCallableSource($callable);
    return $src === '' ? '' : hash('sha256', $src);
}

function oxyfitDeploymentMigrationChecksum(string $id, array $def): string {
    if (!empty($def['checksum'])) return hash('sha256', $id . '|' . (string)$def['checksum']);
    $parts = [
        'id' => $id,
        'description' => (string)($def['description'] ?? ''),
        'schemaVersion' => (string)($def['schemaVersion'] ?? ''),
        'appVersion' => (string)($def['appVersion'] ?? ''),
        'dependsOn' => array_values((array)($def['dependsOn'] ?? [])),
        'conflictsWith' => array_values((array)($def['conflictsWith'] ?? [])),
    ];
    if (!empty($def['operations']) && is_array($def['operations'])) {
        $ops = [];
        foreach ($def['operations'] as $op) {
            if (!is_array($op)) { $ops[] = $op; continue; }
            $copy = $op;
            if (isset($copy['callback']) && $copy['callback'] instanceof Closure) {
                $copy['callbackHash'] = oxyfitDeploymentCallableSourceHash($copy['callback']);
                unset($copy['callback']);
            }
            $ops[] = $copy;
        }
        $parts['operations'] = $ops;
    }
    if (isset($def['run']) && $def['run'] instanceof Closure) {
        $parts['runHash'] = oxyfitDeploymentCallableSourceHash($def['run']);
    }
    return hash('sha256', json_encode($parts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function oxyfitDeploymentDestructiveSqlReason(string $sql): ?string {
    $clean = preg_replace('/--[^\n]*/', '', $sql) ?? $sql;
    $clean = preg_replace('#/\*.*?\*/#s', '', $clean) ?? $clean;
    $clean = trim($clean);
    if ($clean === '') return null;
    $patterns = [
        '/\bDROP\s+(TABLE|DATABASE|SCHEMA|VIEW|TRIGGER|PROCEDURE|FUNCTION|COLUMN|INDEX)\b/i' => 'DROP is prohibited in automatic migrations',
        '/\bTRUNCATE\b/i' => 'TRUNCATE is prohibited in automatic migrations',
        '/\bRENAME\s+TABLE\b/i' => 'RENAME TABLE is prohibited in automatic migrations',
        '/\bALTER\s+TABLE\s+[^\s;]+\s+(DROP|RENAME|CHANGE|MODIFY)\b/i' => 'Destructive ALTER (DROP/RENAME/CHANGE/MODIFY) is prohibited; use expand-and-contract',
        '/\bDELETE\s+FROM\b/i' => 'DELETE is prohibited in automatic migrations',
        '/\bREPLACE\s+INTO\b/i' => 'REPLACE INTO (overwrite/reseed) is prohibited in automatic migrations',
        '/\bINSERT\s+OR\s+REPLACE\b/i' => 'INSERT OR REPLACE (overwrite/reseed) is prohibited in automatic migrations',
        '/\bRESET\b/i' => 'RESET is prohibited in automatic migrations',
    ];
    foreach ($patterns as $re => $reason) {
        if (preg_match($re, $clean)) return $reason;
    }
    // Block UPDATE statements without a WHERE clause (unbounded data rewrite).
    if (preg_match('/^\s*UPDATE\b/i', $clean) && !preg_match('/\bWHERE\b/i', $clean)) {
        return 'UPDATE without WHERE is prohibited in automatic migrations';
    }
    return null;
}

function oxyfitDeploymentSqlHasImplicitCommit(string $sql): bool {
    $clean = preg_replace('/--[^\n]*/', '', $sql) ?? $sql;
    $clean = trim($clean);
    if ($clean === '') return false;
    return (bool)preg_match('/^(CREATE|ALTER|DROP|TRUNCATE|RENAME|GRANT|REVOKE|LOCK\s+TABLES|UNLOCK\s+TABLES)\b/i', $clean);
}

function oxyfitDeploymentValidateMigrationCatalog(array $catalog): array {
    $errors = [];
    $ids = [];
    foreach ($catalog as $id => $def) {
        $id = (string)$id;
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{2,119}$/', $id)) {
            $errors[] = "Migration ID '{$id}' is invalid.";
            continue;
        }
        if (isset($ids[$id])) {
            $errors[] = "Duplicate migration ID '{$id}'.";
        }
        $ids[$id] = true;
        if (!is_array($def)) {
            $errors[] = "Migration '{$id}' definition must be an array.";
            continue;
        }
        if (!empty($def['destructive'])) {
            $errors[] = "Migration '{$id}' is marked destructive and cannot run automatically.";
        }
        $hasRun = isset($def['run']) && is_callable($def['run']);
        $hasOps = !empty($def['operations']) && is_array($def['operations']);
        if (!$hasRun && !$hasOps) {
            $errors[] = "Migration '{$id}' has no runnable operations.";
        }
        if ($hasRun) {
            $runSrc = oxyfitDeploymentCallableSource($def['run']);
            if ($runSrc !== '') {
                $reason = oxyfitDeploymentDestructiveSqlReason($runSrc);
                if ($reason !== null) {
                    $errors[] = "Migration '{$id}' callable source rejected: {$reason}.";
                }
            }
        }
        if ($hasOps) {
            foreach ($def['operations'] as $idx => $op) {
                if (!is_array($op) || empty($op['type'])) {
                    $errors[] = "Migration '{$id}' operation #{$idx} is invalid.";
                    continue;
                }
                $type = strtolower((string)$op['type']);
                if ($type === 'sql') {
                    $sql = (string)($op['sql'] ?? '');
                    if (trim($sql) === '') {
                        $errors[] = "Migration '{$id}' operation #{$idx} has empty SQL.";
                        continue;
                    }
                    $reason = oxyfitDeploymentDestructiveSqlReason($sql);
                    if ($reason !== null) {
                        $errors[] = "Migration '{$id}' operation #{$idx} rejected: {$reason}.";
                    }
                } elseif ($type === 'callable') {
                    if (empty($op['callback']) || !is_callable($op['callback'])) {
                        $errors[] = "Migration '{$id}' operation #{$idx} callback is not callable.";
                    } else {
                        $cbSrc = oxyfitDeploymentCallableSource($op['callback']);
                        if ($cbSrc !== '') {
                            $cbReason = oxyfitDeploymentDestructiveSqlReason($cbSrc);
                            if ($cbReason !== null) {
                                $errors[] = "Migration '{$id}' operation #{$idx} callback rejected: {$cbReason}.";
                            }
                        }
                    }
                } else {
                    $errors[] = "Migration '{$id}' operation #{$idx} type '{$type}' is unsupported.";
                }
            }
        }
        if (!empty($def['dependsOn']) && !is_array($def['dependsOn'])) {
            $errors[] = "Migration '{$id}' dependsOn must be an array.";
        }
        if (!empty($def['conflictsWith']) && !is_array($def['conflictsWith'])) {
            $errors[] = "Migration '{$id}' conflictsWith must be an array.";
        }
    }
    foreach ($catalog as $id => $def) {
        $id = (string)$id;
        if (!is_array($def)) continue;
        foreach ((array)($def['dependsOn'] ?? []) as $dep) {
            $dep = (string)$dep;
            if ($dep === $id) $errors[] = "Migration '{$id}' cannot depend on itself.";
            elseif (!isset($ids[$dep])) $errors[] = "Migration '{$id}' depends on unknown migration '{$dep}'.";
        }
        foreach ((array)($def['conflictsWith'] ?? []) as $conf) {
            $conf = (string)$conf;
            if ($conf === $id) $errors[] = "Migration '{$id}' cannot conflict with itself.";
        }
    }
    // Cycle detection via DFS.
    $state = [];
    $visit = function ($id, $stack) use (&$visit, &$state, $catalog, &$errors) {
        if (($state[$id] ?? 0) === 2) return;
        if (($state[$id] ?? 0) === 1) {
            $errors[] = "Migration dependency cycle detected involving '{$id}'.";
            return;
        }
        $state[$id] = 1;
        $def = $catalog[$id] ?? [];
        foreach ((array)($def['dependsOn'] ?? []) as $dep) {
            if (isset($catalog[(string)$dep])) $visit((string)$dep, array_merge($stack, [$id]));
        }
        $state[$id] = 2;
    };
    foreach (array_keys($catalog) as $id) {
        $visit((string)$id, []);
    }
    return array_values(array_unique($errors));
}

function oxyfitDeploymentTopologicalOrder(array $catalog): array {
    $visited = [];
    $visiting = [];
    $order = [];
    $visit = function (string $id) use (&$visit, &$visited, &$visiting, &$order, $catalog) {
        if (isset($visited[$id]) || isset($visiting[$id])) return;
        $visiting[$id] = true;
        $def = $catalog[$id] ?? [];
        foreach ((array)($def['dependsOn'] ?? []) as $dep) {
            $dep = (string)$dep;
            if (isset($catalog[$dep])) $visit($dep);
        }
        unset($visiting[$id]);
        $visited[$id] = true;
        $order[] = $id;
    };
    foreach (array_keys($catalog) as $id) $visit((string)$id);
    return $order;
}

function oxyfitDeploymentMigrationDefinitionFlags(string $id, array $def, string $driver): array {
    $implicit = !empty($def['mysqlImplicitCommit']);
    if (!$implicit && !empty($def['operations'])) {
        foreach ($def['operations'] as $op) {
            if (is_array($op) && strtolower((string)($op['type'] ?? '')) === 'sql' && oxyfitDeploymentSqlHasImplicitCommit((string)($op['sql'] ?? ''))) {
                $implicit = true;
                break;
            }
        }
    }
    $transactional = true;
    if (array_key_exists('transactional', $def) && $def['transactional'] === false) {
        $transactional = false;
    }
    if ($driver === 'mysql' && $implicit) {
        $transactional = false;
    }
    return [
        'transactional' => $transactional,
        'mysqlImplicitCommit' => $implicit,
        'destructive' => !empty($def['destructive']),
    ];
}

function oxyfitDeploymentPendingMigrations(PDO $pdo, array $catalog, array $opts = []): array {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $registry = oxyfitDeploymentReadRegistry($pdo);
    $completed = $registry['completed'];
    $all = oxyfitDeploymentReadRegistry($pdo)['migrations'] ?? [];
    $byId = [];
    foreach ($all as $row) $byId[(string)$row['migrationId']] = $row;
    $order = oxyfitDeploymentTopologicalOrder($catalog);
    $pending = [];
    foreach ($order as $id) {
        $def = $catalog[$id] ?? [];
        if (!is_array($def)) continue;
        $checksum = oxyfitDeploymentMigrationChecksum($id, $def);
        $flags = oxyfitDeploymentMigrationDefinitionFlags($id, $def, $driver);
        $row = $byId[$id] ?? null;
        $status = 'pending';
        $blocking = false;
        $reason = '';
        if (isset($completed[$id])) {
            if ((string)($completed[$id]['checksum'] ?? '') !== $checksum) {
                $status = 'checksum_mismatch';
                $blocking = true;
                $reason = 'Applied migration source checksum differs from the release catalog.';
            } else {
                $status = 'completed';
            }
        } elseif ($row && strtolower((string)$row['status']) === 'running') {
            $status = 'running';
            $blocking = true;
            $reason = 'Migration was interrupted while running and requires recovery review.';
        } elseif ($row && strtolower((string)$row['status']) === 'failed') {
            $status = ((int)($row['partial'] ?? 0) === 1) ? 'failed_partial' : 'failed_rolled_back';
            $blocking = ((int)($row['partial'] ?? 0) === 1);
            $reason = $blocking ? 'Previous attempt left partial changes; recovery review required.' : 'Previous attempt rolled back cleanly and can be retried.';
        }
        if (!$blocking) {
            foreach ((array)($def['conflictsWith'] ?? []) as $conf) {
                $conf = (string)$conf;
                if (isset($completed[$conf])) {
                    $blocking = true;
                    $status = 'conflict';
                    $reason = "Conflicts with already applied migration '{$conf}'.";
                    break;
                }
            }
        }
        $entry = [
            'id' => $id,
            'description' => (string)($def['description'] ?? ''),
            'schemaVersion' => (string)($def['schemaVersion'] ?? ''),
            'appVersion' => (string)($def['appVersion'] ?? ''),
            'dependsOn' => array_values((array)($def['dependsOn'] ?? [])),
            'conflictsWith' => array_values((array)($def['conflictsWith'] ?? [])),
            'destructive' => $flags['destructive'],
            'transactional' => $flags['transactional'],
            'mysqlImplicitCommit' => $flags['mysqlImplicitCommit'],
            'checksum' => $checksum,
            'status' => $status,
            'blocking' => $blocking,
            'reason' => $reason,
            'startedAt' => $row['startedAt'] ?? null,
            'finishedAt' => $row['finishedAt'] ?? null,
            'error' => $row['errorMessage'] ?? null,
        ];
        if ($status !== 'completed') $pending[] = $entry;
    }
    return [
        'pending' => $pending,
        'all' => $order,
        'errors' => oxyfitDeploymentValidateMigrationCatalog($catalog),
        'registry' => $registry,
    ];
}

function oxyfitDeploymentRegistryEnsureTable(PDO $pdo, array $catalog): void {
    if (!isset($catalog['2026_12_29_0001_deployment_engine_tables'])) return;
    $def = $catalog['2026_12_29_0001_deployment_engine_tables'];
    if (!empty($def['run']) && is_callable($def['run'])) {
        $def['run']($pdo, $pdo->getAttribute(PDO::ATTR_DRIVER_NAME), []);
    }
}

function oxyfitDeploymentRegistryRecord(PDO $pdo, string $id, array $def, string $checksum, string $actor, string $startedAt, string $status, ?string $finishedAt, int $executionMs, ?string $errorMessage, ?string $detailsJson, int $partial): void {
    try {
        $chk = $pdo->prepare('SELECT migrationId FROM schema_migrations WHERE migrationId = ? LIMIT 1');
        $chk->execute([$id]);
        $exists = (bool)$chk->fetchColumn();
        $now = date('c');
        if ($exists) {
            $stmt = $pdo->prepare("UPDATE schema_migrations SET appVersion = ?, schemaVersion = ?, description = ?, checksum = ?, status = ?, startedAt = ?, finishedAt = ?, executionMs = ?, errorMessage = ?, detailsJson = ?, partial = ?, appliedBy = ?, updatedAt = ? WHERE migrationId = ?");
            $stmt->execute([
                (string)($def['appVersion'] ?? ''),
                (string)($def['schemaVersion'] ?? ''),
                (string)($def['description'] ?? ''),
                $checksum,
                $status,
                $startedAt,
                $finishedAt,
                $executionMs,
                $errorMessage,
                $detailsJson,
                $partial,
                $actor,
                $now,
                $id,
            ]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO schema_migrations (migrationId, appVersion, schemaVersion, description, checksum, status, startedAt, finishedAt, executionMs, errorMessage, detailsJson, partial, appliedBy, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $id,
                (string)($def['appVersion'] ?? ''),
                (string)($def['schemaVersion'] ?? ''),
                (string)($def['description'] ?? ''),
                $checksum,
                $status,
                $startedAt,
                $finishedAt,
                $executionMs,
                $errorMessage,
                $detailsJson,
                $partial,
                $actor,
                $now,
            ]);
        }
    } catch (Throwable $e) {
        // Registry durability is best-effort if the table itself is unavailable.
    }
}

function oxyfitDeploymentRunMigrations(PDO $pdo, array $catalog, array $opts = []): array {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $validationErrors = oxyfitDeploymentValidateMigrationCatalog($catalog);
    $result = [
        'success' => false,
        'startedAt' => date('c'),
        'finishedAt' => null,
        'driver' => $driver,
        'applied' => [],
        'skipped' => [],
        'completedInRun' => [],
        'failed' => null,
        'partial' => false,
        'requiresRecovery' => false,
        'schemaVersionBefore' => '',
        'schemaVersionAfter' => '',
        'error' => null,
        'migrationErrors' => $validationErrors,
    ];
    if (!empty($validationErrors)) {
        $result['error'] = 'Migration catalog validation failed: ' . implode(' ', $validationErrors);
        return $result;
    }
    // Ensure engine registry tables exist before tracking; this is a tracked migration too.
    $registryTableExists = false;
    try {
        $registryTableExists = (bool)($driver === 'sqlite'
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='schema_migrations'")->fetchColumn()
            : $pdo->query("SHOW TABLES LIKE 'schema_migrations'")->fetchColumn());
    } catch (Throwable $e) {}
    $registry = oxyfitDeploymentReadRegistry($pdo);
    if (!$registryTableExists && !empty($opts['autoBootstrapRegistry'])) {
        oxyfitDeploymentRegistryEnsureTable($pdo, $catalog);
        $registry = oxyfitDeploymentReadRegistry($pdo);
    }
    $completed = $registry['completed'];
    $rowsById = [];
    foreach ($registry['migrations'] as $row) $rowsById[(string)$row['migrationId']] = $row;

    $schemaBefore = '';
    foreach ($completed as $m) {
        if (strcmp((string)($m['schemaVersion'] ?? ''), $schemaBefore) > 0) $schemaBefore = (string)$m['schemaVersion'];
    }
    $result['schemaVersionBefore'] = $schemaBefore;

    $order = oxyfitDeploymentTopologicalOrder($catalog);
    $targetIds = isset($opts['only']) && is_array($opts['only']) ? array_map('strval', $opts['only']) : $order;
    $actor = (string)($opts['actor'] ?? 'root');
    $runId = (string)($opts['runId'] ?? '');
    $now = date('c');

    // Detect blocking states before running anything.
    foreach ($order as $id) {
        $def = $catalog[$id] ?? [];
        if (!isset($completed[$id])) continue;
        $storedChecksum = (string)($completed[$id]['checksum'] ?? '');
        $currentChecksum = oxyfitDeploymentMigrationChecksum($id, $def);
        if ($storedChecksum !== '' && $storedChecksum !== $currentChecksum) {
            $result['error'] = "Applied migration '{$id}' has changed in the release catalog (checksum mismatch).";
            $result['finishedAt'] = date('c');
            return $result;
        }
    }
    foreach ($rowsById as $id => $row) {
        $st = strtolower((string)($row['status'] ?? ''));
        if ($st === 'running' || ($st === 'failed' && (int)($row['partial'] ?? 0) === 1)) {
            $result['error'] = "Migration '{$id}' has an interrupted or partial state. Administrator recovery review is required before further automatic migrations.";
            $result['partial'] = true;
            $result['requiresRecovery'] = true;
            $result['finishedAt'] = date('c');
            return $result;
        }
    }

    foreach ($order as $id) {
        if (!in_array($id, $targetIds, true)) continue;
        $def = $catalog[$id] ?? [];
        $checksum = oxyfitDeploymentMigrationChecksum($id, $def);
        $existingRow = $rowsById[$id] ?? null;
        if (isset($completed[$id])) {
            $result['skipped'][] = ['id' => $id, 'reason' => 'already_completed'];
            continue;
        }
        // Retry cleanly rolled-back previous failure is allowed.
        $retryClean = $existingRow && strtolower((string)$existingRow['status']) === 'failed' && (int)($existingRow['partial'] ?? 0) === 0;
        // Dependency & conflict validation against completed + earlier in this run.
        $depMissing = [];
        foreach ((array)($def['dependsOn'] ?? []) as $dep) {
            $dep = (string)$dep;
            if (!isset($completed[$dep]) && !in_array($dep, $result['completedInRun'], true)) $depMissing[] = $dep;
        }
        if (!empty($depMissing)) {
            $msg = "Dependencies not completed for migration '{$id}': " . implode(', ', $depMissing);
            $result['failed'] = ['id' => $id, 'error' => $msg, 'partial' => false, 'rolledBack' => true];
            $result['error'] = $msg;
            $result['partial'] = !empty($result['completedInRun']);
            $result['requiresRecovery'] = !empty($result['completedInRun']);
            break;
        }
        foreach ((array)($def['conflictsWith'] ?? []) as $conf) {
            $conf = (string)$conf;
            if (isset($completed[$conf]) || in_array($conf, $result['completedInRun'], true)) {
                $msg = "Migration '{$id}' conflicts with already applied migration '{$conf}'.";
                $result['failed'] = ['id' => $id, 'error' => $msg, 'partial' => false, 'rolledBack' => true];
                $result['error'] = $msg;
                $result['partial'] = !empty($result['completedInRun']);
                $result['requiresRecovery'] = !empty($result['completedInRun']);
                break 2;
            }
        }
        $flags = oxyfitDeploymentMigrationDefinitionFlags($id, $def, $driver);
        if ($flags['destructive']) {
            $msg = "Migration '{$id}' is destructive and requires a separately authorised maintenance operation.";
            $result['failed'] = ['id' => $id, 'error' => $msg, 'partial' => false, 'rolledBack' => true];
            $result['error'] = $msg;
            $result['partial'] = !empty($result['completedInRun']);
            $result['requiresRecovery'] = !empty($result['completedInRun']);
            break;
        }
        // Re-validate declarative SQL operations defensively right before execution.
        if (!empty($def['operations'])) {
            foreach ($def['operations'] as $op) {
                if (is_array($op) && strtolower((string)($op['type'] ?? '')) === 'sql') {
                    $reason = oxyfitDeploymentDestructiveSqlReason((string)($op['sql'] ?? ''));
                    if ($reason !== null) {
                        $msg = "Migration '{$id}' rejected before execution: {$reason}";
                        $result['failed'] = ['id' => $id, 'error' => $msg, 'partial' => false, 'rolledBack' => true];
                        $result['error'] = $msg;
                        $result['partial'] = !empty($result['completedInRun']);
                        $result['requiresRecovery'] = !empty($result['completedInRun']);
                        break 2;
                    }
                }
            }
        }

        // Ensure registry table can store status before first tracked migration.
        if (!$registryTableExists) {
            $bootstrapDef = $catalog['2026_12_29_0001_deployment_engine_tables'] ?? null;
            if ($bootstrapDef && $id !== '2026_12_29_0001_deployment_engine_tables') {
                oxyfitDeploymentRegistryEnsureTable($pdo, $catalog);
                $registryTableExists = true;
            }
        }

        $startedAt = date('c');
        $t0 = microtime(true);
        // Record running status in autocommit first: on MySQL DDL implicit commits this
        // guarantees interrupted deployments are visible to state detection.
        if ($registryTableExists) {
            try {
                if ($existingRow) {
                    $stmt = $pdo->prepare("UPDATE schema_migrations SET status = 'running', startedAt = ?, finishedAt = NULL, executionMs = 0, errorMessage = NULL, detailsJson = NULL, partial = 0, appliedBy = ?, updatedAt = ?, checksum = ?, appVersion = ?, schemaVersion = ?, description = ? WHERE migrationId = ?");
                    $stmt->execute([$startedAt, $actor, $startedAt, $checksum, (string)($def['appVersion'] ?? ''), (string)($def['schemaVersion'] ?? ''), (string)($def['description'] ?? ''), $id]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO schema_migrations (migrationId, appVersion, schemaVersion, description, checksum, status, startedAt, finishedAt, executionMs, errorMessage, detailsJson, partial, appliedBy, updatedAt) VALUES (?, ?, ?, ?, ?, 'running', ?, NULL, 0, NULL, NULL, 0, ?, ?)");
                    $stmt->execute([$id, (string)($def['appVersion'] ?? ''), (string)($def['schemaVersion'] ?? ''), (string)($def['description'] ?? ''), $checksum, $startedAt, $actor, $startedAt]);
                }
            } catch (Throwable $e) {}
        }

        $useTx = $flags['transactional'];
        $startedTx = false;
        $rolledBack = false;
        $failure = null;
        $notes = [];
        $driverForDef = strtolower((string)(getenv('DB_DRIVER') ?: ''));
        try {
            if ($useTx && !$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedTx = true;
            }
            $ctx = [
                'runId' => $runId,
                'migrationId' => $id,
                'actor' => $actor,
                'appVersion' => (string)($def['appVersion'] ?? ''),
                'schemaVersion' => (string)($def['schemaVersion'] ?? ''),
                'notes' => [],
            ];
            if (isset($def['run']) && is_callable($def['run'])) {
                $ret = $def['run']($pdo, $driver, $ctx);
                if (is_array($ret) && !empty($ret['notes'])) $notes = array_merge($notes, (array)$ret['notes']);
                if ($flags['mysqlImplicitCommit'] && $driver === 'mysql') {
                    $notes[] = 'MySQL DDL implicit commit: statements are not transactionally reversible.';
                }
            } elseif (!empty($def['operations']) && is_array($def['operations'])) {
                foreach ($def['operations'] as $op) {
                    $type = strtolower((string)($op['type'] ?? ''));
                    if ($type === 'sql') {
                        $opDriver = strtolower((string)($op['driver'] ?? 'both'));
                        if ($opDriver !== 'both' && $opDriver !== $driver) continue;
                        $sql = trim((string)$op['sql']);
                        $reason = oxyfitDeploymentDestructiveSqlReason($sql);
                        if ($reason !== null) throw new RuntimeException('Rejected destructive SQL: ' . $reason);
                        $pdo->exec($sql);
                        if ($driver === 'mysql' && oxyfitDeploymentSqlHasImplicitCommit($sql)) {
                            $notes[] = 'Statement implicitly committed on MySQL.';
                        }
                    } elseif ($type === 'callable') {
                        $cb = $op['callback'];
                        $ret = $cb($pdo, $driver, $ctx);
                        if (is_array($ret) && !empty($ret['notes'])) $notes = array_merge($notes, (array)$ret['notes']);
                    }
                }
            }
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
                $startedTx = false;
            }
        } catch (Throwable $e) {
            $failure = $e;
            if ($startedTx && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                    $rolledBack = true;
                } catch (Throwable $re) {
                    $rolledBack = false;
                }
            } elseif ($useTx && $pdo->inTransaction()) {
                try { $pdo->rollBack(); $rolledBack = true; } catch (Throwable $re) { $rolledBack = false; }
            }
            // If a transaction was requested and rolled back cleanly, no partial change remains.
            // When no transaction was used (MySQL implicit commit), assume partial/unknown.
            $partial = !$rolledBack;
        }
        $elapsedMs = (int)round((microtime(true) - $t0) * 1000);
        $finishedAt = date('c');

        if ($failure === null) {
            $partial = false;
            $detailsJson = json_encode(['notes' => $notes, 'transactional' => $useTx, 'mysqlImplicitCommit' => $flags['mysqlImplicitCommit']], JSON_UNESCAPED_SLASHES);
            oxyfitDeploymentRegistryRecord($pdo, $id, $def, $checksum, $actor, $startedAt, 'completed', $finishedAt, $elapsedMs, null, $detailsJson, 0);
            $registryTableExists = true;
            $completed[$id] = [
                'migrationId' => $id,
                'status' => 'completed',
                'schemaVersion' => (string)($def['schemaVersion'] ?? ''),
                'finishedAt' => $finishedAt,
                'executionMs' => $elapsedMs,
            ];
            $result['completedInRun'][] = $id;
            $result['applied'][] = [
                'id' => $id,
                'description' => (string)($def['description'] ?? ''),
                'schemaVersion' => (string)($def['schemaVersion'] ?? ''),
                'startedAt' => $startedAt,
                'finishedAt' => $finishedAt,
                'executionMs' => $elapsedMs,
                'transactional' => $useTx,
                'mysqlImplicitCommit' => $flags['mysqlImplicitCommit'],
                'notes' => $notes,
            ];
            $result['schemaVersionAfter'] = strcmp((string)($def['schemaVersion'] ?? ''), $result['schemaVersionAfter']) > 0
                ? (string)($def['schemaVersion'] ?? '')
                : $result['schemaVersionAfter'];
            continue;
        }

        $errorMsg = trim((string)$failure->getMessage());
        if (strlen($errorMsg) > 1200) $errorMsg = substr($errorMsg, 0, 1200);
        $failureDetailsJson = json_encode(['rolledBack' => $rolledBack, 'transactional' => $useTx, 'mysqlImplicitCommit' => $flags['mysqlImplicitCommit'], 'notes' => $notes], JSON_UNESCAPED_SLASHES);
        oxyfitDeploymentRegistryRecord($pdo, $id, $def, $checksum, $actor, $startedAt, 'failed', $finishedAt, $elapsedMs, $errorMsg, $failureDetailsJson, $partial ? 1 : 0);
        $priorCompleted = !empty($result['completedInRun']);
        // Only changes left behind by the failing migration itself are partial.
        // Earlier migrations completed in this run stay recorded and are skipped
        // on a clean retry; a cleanly rolled-back failure remains retryable.
        $partialOverall = $partial;
        $result['failed'] = [
            'id' => $id,
            'description' => (string)($def['description'] ?? ''),
            'error' => $errorMsg,
            'partial' => $partial,
            'rolledBack' => $rolledBack,
            'transactional' => $useTx,
            'mysqlImplicitCommit' => $flags['mysqlImplicitCommit'],
            'startedAt' => $startedAt,
            'finishedAt' => $finishedAt,
            'executionMs' => $elapsedMs,
            'priorCompletedInRun' => $priorCompleted,
        ];
        $result['error'] = "Migration '{$id}' failed: {$errorMsg}";
        $result['partial'] = $partialOverall;
        $result['requiresRecovery'] = $partialOverall;
        break;
    }

    $result['finishedAt'] = date('c');
    // Recompute final schema version from completed migrations.
    $finalSchema = $result['schemaVersionAfter'] ?: $result['schemaVersionBefore'];
    if ($finalSchema === '' && !empty($result['applied'])) {
        foreach ($result['applied'] as $m) {
            if (strcmp((string)$m['schemaVersion'], $finalSchema) > 0) $finalSchema = (string)$m['schemaVersion'];
        }
    }
    $result['schemaVersionAfter'] = $finalSchema;
    $result['success'] = ($result['failed'] === null && empty($result['migrationErrors']));
    return $result;
}

/* =========================================================================
 * Installation state detection (multi-signal, ambiguous stops for review)
 * ========================================================================= */

/** Higher of two semantic versions; empty strings are ignored. */
function oxyfitDeploymentHigherVersion(string $a, string $b): string {
    $a = trim($a); $b = trim($b);
    if ($a === '') return $b;
    if ($b === '') return $a;
    return version_compare($a, $b, '>=') ? $a : $b;
}

function oxyfitDeploymentStateLabels(): array {
    return [
        'not_installed' => ['Fresh installation', 'No existing installation was found. The setup wizard can create a new installation safely.'],
        'installation_incomplete' => ['Installation incomplete', 'Some installation records are missing or unreadable. Automatic fresh installation is blocked; an administrator must review and recover the installation.'],
        'existing_installation' => ['Existing installation', 'An existing production installation was detected and its database will be reused safely.'],
        'upgrade_available' => ['Upgrade available', 'An existing installation needs pending code or database migrations applied through the verified deployment flow.'],
        'upgrade_in_progress' => ['Upgrade in progress', 'A deployment is currently running. Wait for it to finish before starting another operation.'],
        'upgrade_completed' => ['Upgrade completed', 'The latest deployment completed successfully and all migrations are applied.'],
        'upgrade_failed' => ['Upgrade failed', 'The last deployment failed before completing and was safely stopped or rolled back. No partial database state remains; you can retry after review.'],
        'recovery_required' => ['Recovery required', 'A deployment or migration was interrupted or left partial changes. Automatic changes are blocked until an administrator reviews recovery options.'],
        'version_mismatch' => ['Code older than database', 'The deployed code is older than the version recorded in the database (a file rollback or partial restore). Automatic upgrades are paused; deploy a package at or above the recorded version, or roll back the database through a verified backup.'],
        'ambiguous' => ['Conflicting installation state', 'Independent installation checks disagree. Automatic installation or upgrade is blocked until an administrator verifies which installation and database are authoritative.'],
    ];
}

function oxyfitDeploymentDetectState(array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    $storage = oxyfitDeploymentStorageRoot($opts);
    $labels = oxyfitDeploymentStateLabels();
    $configFile = $root . '/config/database.php';
    $lockFile = $root . '/config/installed.lock';
    $configPresent = is_file($configFile) && filesize($configFile) > 50;
    $configReadable = $configPresent && is_readable($configFile);
    $lockPresent = is_file($lockFile);
    $releaseMeta = oxyfitDeploymentReadReleaseMeta($root);

    $usePdo = $opts['pdo'] ?? null;
    $conn = oxyfitDeploymentConnect($opts);
    $pdo = $conn['pdo'];
    $dbReachable = ($pdo instanceof PDO);
    $driver = $conn['driver'] ?: 'none';
    $schema = ['tables' => [], 'tableCount' => 0, 'hasAppTables' => false, 'coreTableCount' => 0, 'hasMigrationRegistry' => false, 'hasRunsTable' => false, 'hasReleasesTable' => false, 'hasBackupsTable' => false, 'missingTables' => [], 'missingColumns' => [], 'needsMigration' => true];
    $registry = ['hasRegistry' => false, 'migrations' => [], 'completed' => [], 'failedPartial' => [], 'failedClean' => [], 'running' => [], 'runs' => [], 'releases' => [], 'backups' => []];
    $installMeta = ['installMarker' => '', 'configKeys' => [], 'recordedAppVersion' => '', 'recordedSchemaVersion' => '', 'appBaseUrl' => '', 'hasAppBaseUrl' => false];
    $tenants = ['institutions' => 0, 'adminUsers' => 0, 'rootUsers' => 0, 'hasTenants' => false, 'hasAdmin' => false, 'queryable' => false];
    if ($dbReachable) {
        $schema = oxyfitDeploymentSchemaSummary($pdo, $opts);
        $registry = oxyfitDeploymentReadRegistry($pdo, $schema);
        $installMeta = oxyfitDeploymentInstallMetadata($pdo, $schema);
        $tenants = oxyfitDeploymentTenantSummary($pdo, $schema);
    }
    if ($lockPresent) {
        $installMeta['installMarker'] = trim((string)@file_get_contents($lockFile));
    }

    // Catalog/pending computation. Use staged catalog when previewing an upload.
    $catalog = oxyfitDeploymentMigrationCatalog(!empty($opts['catalogRoot']) ? (string)$opts['catalogRoot'] : null, $opts);
    $catalogErrors = oxyfitDeploymentValidateMigrationCatalog($catalog);
    $pending = [];
    $pendingError = null;
    if ($dbReachable) {
        try {
            $preview = oxyfitDeploymentPendingMigrations($pdo, $catalog, $opts);
            $pending = $preview['pending'];
            $pendingError = !empty($preview['errors']) ? implode(' ', $preview['errors']) : null;
        } catch (Throwable $e) {
            $pendingError = 'Unable to inspect migration state.';
        }
    }
    // On an existing installation that predates the versioned registry, a complete
    // schema is treated as an existing installation (not an available upgrade).
    // The baseline migrations are still recorded idempotently on the first deploy.
    $pendingForState = $pending;
    if ($dbReachable && empty($registry['hasRegistry']) && empty($schema['missingTables']) && empty($schema['missingColumns'])) {
        $bootstrapIds = ['2026_12_29_0001_deployment_engine_tables', '2026_12_29_0002_baseline_schema_sync'];
        $pendingForState = array_values(array_filter($pending, fn($m) => !in_array((string)$m['id'], $bootstrapIds, true)));
    }

    $lockStatus = oxyfitDeploymentLockStatus($opts);
    $lastRun = null;
    if (!empty($registry['runs'])) {
        $lastRun = $registry['runs'][0];
    } else {
        $diskRun = oxyfitDeploymentReadJson($storage . '/runs/latest.json');
        if (is_array($diskRun)) $lastRun = $diskRun;
    }
    $lastRunStatus = strtolower((string)($lastRun['status'] ?? ''));
    $lastRunRequiresRecovery = !empty($lastRun['requiresRecovery']) || (isset($lastRun['requiresRecovery']) && (int)$lastRun['requiresRecovery'] === 1);

    // Independent signal classification.
    $dbHasAppData = $dbReachable && ($schema['hasAppTables'] || $tenants['hasTenants'] || $tenants['hasAdmin']);
    $hasAnyArtifact = $configPresent || $lockPresent || $dbHasAppData || $registry['hasRegistry'] || ($installMeta['recordedAppVersion'] !== '');
    $hasRegistrySignal = $registry['hasRegistry'] || $installMeta['recordedAppVersion'] !== '' || $installMeta['recordedSchemaVersion'] !== '';
    $checks = [
        ['id' => 'config', 'label' => 'Configuration file', 'ok' => $configPresent, 'detail' => $configPresent ? ($configReadable ? 'Present and readable' : 'Present but unreadable') : 'Not present'],
        ['id' => 'lock', 'label' => 'Installation lock', 'ok' => $lockPresent, 'detail' => $lockPresent ? 'Present' : 'Not present'],
        ['id' => 'database', 'label' => 'Database connection', 'ok' => $dbReachable, 'detail' => $dbReachable ? 'Connected (' . strtoupper($driver) . ')' : (string)($conn['error'] ?: 'Unavailable')],
        ['id' => 'schema', 'label' => 'Application schema', 'ok' => $dbReachable && $schema['hasAppTables'] && empty($schema['missingTables']), 'detail' => $dbReachable ? ($schema['hasAppTables'] ? (empty($schema['missingTables']) ? 'Tables present' : 'Missing ' . count($schema['missingTables']) . ' table(s)') : 'No application tables found') : 'Not checked'],
        ['id' => 'migration_registry', 'label' => 'Migration registry', 'ok' => $registry['hasRegistry'], 'detail' => $registry['hasRegistry'] ? count($registry['migrations']) . ' recorded migration(s)' : 'Not initialised'],
        ['id' => 'metadata', 'label' => 'Installation metadata', 'ok' => $installMeta['hasAppBaseUrl'] || $installMeta['recordedAppVersion'] !== '' || $lockPresent, 'detail' => $lockPresent || $installMeta['recordedAppVersion'] !== '' ? 'Present' : 'Not present'],
        ['id' => 'release_metadata', 'label' => 'Release metadata', 'ok' => $releaseMeta['valid'], 'detail' => $releaseMeta['valid'] ? 'Version ' . $releaseMeta['appVersion'] . ' (' . ($releaseMeta['ecosystemRelease'] ?: 'ecosystem release unset') . ')' : implode(' ', $releaseMeta['errors'])],
        ['id' => 'tenants_admin', 'label' => 'Tenant and administrator records', 'ok' => $dbReachable && $tenants['hasTenants'] && $tenants['hasAdmin'], 'detail' => $dbReachable ? ($tenants['institutions'] . ' organisation(s), ' . $tenants['adminUsers'] . ' administrator account(s)') : 'Not checked'],
    ];

    $state = 'existing_installation';
    $message = $labels[$state][1];

    if (!$hasAnyArtifact) {
        $state = 'not_installed';
    } elseif (!empty($opts['setupMode']) && !$configPresent && !$lockPresent && !$dbReachable && !$dbHasAppData && empty($opts['postedDbChecked'])) {
        // Fresh setup wizard before the DB step: no installation artifacts yet.
        $state = 'not_installed';
    } elseif ($lockStatus['active']) {
        $state = 'upgrade_in_progress';
    } elseif ($lockStatus['exists'] && $lockStatus['stale']) {
        $state = 'recovery_required';
    } elseif (!$dbReachable) {
        if ($configPresent && $lockPresent) {
            $state = 'recovery_required';
        } elseif ($configPresent || $lockPresent) {
            $state = 'installation_incomplete';
        } else {
            $state = 'ambiguous';
        }
    } elseif (!$configPresent || !$lockPresent) {
        // Conflicting signals: DB/tenant/admin artefacts exist without installation files.
        if ($dbHasAppData || $tenants['hasAdmin'] || $tenants['hasTenants'] || $registry['hasRegistry']) {
            $state = 'ambiguous';
        } else {
            $state = 'installation_incomplete';
        }
    } elseif (!$schema['hasAppTables']) {
        $state = 'installation_incomplete';
    } elseif (!$tenants['hasTenants'] || !$tenants['hasAdmin']) {
        $state = 'installation_incomplete';
    } elseif (!empty($registry['running']) || !empty($registry['failedPartial'])) {
        $state = 'recovery_required';
    } elseif ($lastRunStatus === 'running' || $lastRunStatus === 'queued') {
        $state = $lastRunRequiresRecovery ? 'recovery_required' : 'upgrade_in_progress';
    } elseif ($lastRunStatus === 'recovery_required' || ($lastRunStatus === 'failed' && $lastRunRequiresRecovery)) {
        $state = 'recovery_required';
    } elseif (!empty($schema['missingTables']) || !empty($schema['missingColumns']) || !empty($pendingForState)) {
        // Any pending catalog migration or legacy missing schema -> upgrade available.
        // Failed-with-partial entries were already caught above; clean failed row is retryable.
        $hasBlocking = false;
        foreach ($pendingForState as $m) {
            if (!empty($m['blocking'])) $hasBlocking = true;
        }
        if ($hasBlocking) {
            $state = 'recovery_required';
        } else {
            $state = $lastRunStatus === 'failed' ? 'upgrade_failed' : 'upgrade_available';
        }
    } elseif ((string)$releaseMeta['appVersion'] !== '' && $installMeta['recordedAppVersion'] !== '' && version_compare($releaseMeta['appVersion'], $installMeta['recordedAppVersion'], '<')) {
        $state = 'version_mismatch';
    } elseif ($lastRunStatus === 'failed') {
        $state = 'upgrade_failed';
    } elseif ((string)$releaseMeta['appVersion'] !== '' && $installMeta['recordedAppVersion'] !== '' && version_compare($releaseMeta['appVersion'], $installMeta['recordedAppVersion'], '>')) {
        $state = 'upgrade_available';
    } elseif ($lastRunStatus === 'completed' && (string)($lastRun['toVersion'] ?? '') === (string)$releaseMeta['appVersion']) {
        $state = 'upgrade_completed';
    } else {
        $state = 'existing_installation';
    }

    if (!$releaseMeta['valid'] && $hasAnyArtifact && in_array($state, ['existing_installation', 'upgrade_completed', 'upgrade_available'], true)) {
        $state = 'installation_incomplete';
    }

    $message = $labels[$state][1];
    if ($state === 'recovery_required' && !empty($registry['failedPartial'])) {
        $m = $registry['failedPartial'][0];
        $message .= ' (' . (string)($m['migrationId'] ?? 'migration') . ' requires review.)';
    } elseif ($state === 'ambiguous') {
        $message .= ' Configuration, installation lock and database records do not agree.';
    } elseif (!$dbReachable && ($conn['error'] ?? '') !== '') {
        $message .= ' ' . (string)$conn['error'];
    }

    $safeToUpgrade = in_array($state, ['existing_installation', 'upgrade_available', 'upgrade_completed', 'upgrade_failed', 'version_mismatch'], true)
        && $releaseMeta['valid']
        && empty($catalogErrors);
    $safeToInstallFresh = ($state === 'not_installed');

    return [
        'state' => $state,
        'label' => $labels[$state][0],
        'message' => $message,
        'safeToInstallFresh' => $safeToInstallFresh,
        'safeToUpgrade' => $safeToUpgrade,
        'requiresAdminReview' => in_array($state, ['ambiguous', 'installation_incomplete', 'recovery_required', 'version_mismatch'], true),
        'checks' => $checks,
        'versions' => [
            'appVersion' => $releaseMeta['appVersion'] ?: (defined('APP_VERSION') ? (string)APP_VERSION : ''),
            'releaseVersion' => $releaseMeta['releaseVersion'],
            'ecosystemRelease' => $releaseMeta['ecosystemRelease'],
            'recordedAppVersion' => $installMeta['recordedAppVersion'],
            'effectiveVersion' => oxyfitDeploymentHigherVersion((string)($releaseMeta['appVersion'] ?: (defined('APP_VERSION') ? APP_VERSION : '')), $installMeta['recordedAppVersion']),
            'schemaVersion' => $installMeta['recordedSchemaVersion'],
            'dbDriver' => $driver,
        ],
        'releaseMeta' => $releaseMeta,
        'pendingMigrations' => $pendingForState,
        'pendingError' => $pendingError,
        'catalogErrors' => $catalogErrors,
        'lastRun' => $lastRun,
        'activeLock' => $lockStatus['active'] ? ($lockStatus['data'] ?? []) : null,
        'staleLock' => $lockStatus['exists'] && $lockStatus['stale'],
        'registry' => [
            'hasRegistry' => $registry['hasRegistry'],
            'migrationCount' => count($registry['migrations']),
            'completedCount' => count($registry['completed']),
            'failedPartialCount' => count($registry['failedPartial']),
            'failedCleanCount' => count($registry['failedClean']),
            'runningCount' => count($registry['running']),
        ],
        'counts' => [
            'institutions' => $tenants['institutions'],
            'adminUsers' => $tenants['adminUsers'],
            'rootUsers' => $tenants['rootUsers'],
            'tables' => $schema['tableCount'],
        ],
        'checksSignals' => [
            'configPresent' => $configPresent,
            'lockPresent' => $lockPresent,
            'dbReachable' => $dbReachable,
            'hasAppTables' => $schema['hasAppTables'],
            'hasRegistrySignal' => $hasRegistrySignal,
            'hasTenants' => $tenants['hasTenants'],
            'hasAdmin' => $tenants['hasAdmin'],
        ],
    ];
}



/* =========================================================================
 * Safe ZIP upload, archive validation and staged extraction
 * ========================================================================= */

function oxyfitDeploymentMaxUploadBytes(): int {
    $mb = (int)(getenv('OXYFIT_DEPLOYMENT_MAX_UPLOAD_MB') ?: 256);
    if ($mb < 8) $mb = 8;
    if ($mb > 2048) $mb = 2048;
    return $mb * 1024 * 1024;
}

function oxyfitDeploymentAllowedArchiveExts(): array {
    return ['php', 'css', 'js', 'json', 'html', 'htm', 'txt', 'md', 'markdown', 'sql', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'eot', 'map', 'xml', 'csv', 'pdf', 'htaccess', 'gitkeep', 'example'];
}

function oxyfitDeploymentForbiddenArchiveExts(): array {
    return ['sh', 'bash', 'zsh', 'bat', 'cmd', 'ps1', 'vbs', 'exe', 'dll', 'com', 'msi', 'msp', 'scr', 'so', 'dylib', 'bin', 'run', 'pl', 'pm', 'py', 'pyc', 'rb', 'jar', 'war', 'phar', 'cgi', 'asp', 'aspx', 'jsp', 'phtml', 'php3', 'php4', 'php5', 'php7', 'pht', 'shtml', 'zip', 'tar', 'gz', 'tgz', 'rar', '7z', 'sqlite', 'db', 'env', 'pem', 'key', 'p12', 'pfx'];
}

function oxyfitDeploymentIsSafeArchiveEntryName(string $name): ?string {
    if ($name === '' || strpos($name, "\0") !== false || strpos($name, '\\') !== false) return null;
    if (strpos($name, '/') === 0 || preg_match('#^[A-Za-z]:#', $name)) return null;
    $isDir = substr($name, -1) === '/';
    $trimmed = rtrim($name, '/');
    if ($trimmed === '') return null;
    $parts = explode('/', $trimmed);
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..') return null;
    }
    $normalized = implode('/', $parts) . ($isDir ? '/' : '');
    return $normalized;
}

function oxyfitDeploymentReadArchiveFile(ZipArchive $zip, string $name, int $maxBytes = 1048576): ?string {
    $idx = $zip->locateName($name);
    if ($idx === false) return null;
    $stat = $zip->statIndex($idx);
    if (!$stat || (int)$stat['size'] > $maxBytes) return null;
    $stream = $zip->getStream($name);
    if (!$stream) return null;
    $data = stream_get_contents($stream, $maxBytes + 1);
    fclose($stream);
    if (!is_string($data) || strlen($data) > $maxBytes) return null;
    return $data;
}

function oxyfitDeploymentValidateZipArchive(string $zipPath, array $opts = []): array {
    $errors = [];
    $warnings = [];
    $checks = [];
    $archive = [];
    $result = [
        'ok' => false,
        'errors' => [],
        'warnings' => [],
        'checks' => [],
        'archive' => [],
        'fileCount' => 0,
        'totalBytes' => 0,
        'sha256' => '',
        'sizeBytes' => 0,
        'release' => null,
        'version' => '',
        'ecosystemRelease' => '',
        'uploadId' => (string)($opts['uploadId'] ?? ''),
    ];
    $addCheck = function (string $id, string $label, bool $ok, string $detail = '') use (&$checks) {
        $checks[] = ['id' => $id, 'label' => $label, 'ok' => $ok, 'detail' => $detail];
    };
    $result['zipPath'] = $zipPath;
    if (!is_file($zipPath) || !is_readable($zipPath)) {
        $errors[] = 'Release ZIP file is missing or unreadable.';
        $addCheck('exists', 'ZIP archive present', false, 'File missing');
        return array_merge($result, ['errors' => $errors, 'checks' => $checks]);
    }
    $size = (int)filesize($zipPath);
    $result['sizeBytes'] = $size;
    $result['sha256'] = oxyfitDeploymentSha256File($zipPath);
    $maxUpload = oxyfitDeploymentMaxUploadBytes();
    if ($size <= 0) {
        $errors[] = 'Release ZIP file is empty.';
    } elseif ($size > $maxUpload) {
        $errors[] = 'Release ZIP exceeds the maximum allowed upload size of ' . (int)round($maxUpload / 1048576) . ' MB.';
    }
    $addCheck('size', 'ZIP file size', $size > 0 && $size <= $maxUpload, $size > 0 ? number_format($size / 1048576, 2) . ' MB' : 'Empty');

    if (!class_exists('ZipArchive')) {
        $errors[] = 'PHP Zip extension is not available on this server.';
        $addCheck('zip_ext', 'ZIP support', false, 'ZipArchive unavailable');
        return array_merge($result, ['errors' => $errors, 'checks' => $checks]);
    }
    $zip = new ZipArchive();
    $open = @$zip->open($zipPath, ZipArchive::RDONLY);
    if ($open !== true) {
        $errors[] = 'Release ZIP could not be opened or is corrupt.';
        $addCheck('integrity', 'ZIP integrity', false, 'Archive could not be opened');
        return array_merge($result, ['errors' => $errors, 'checks' => $checks, 'sha256' => $result['sha256'], 'sizeBytes' => $size]);
    }

    $maxFiles = (int)(getenv('OXYFIT_DEPLOYMENT_MAX_FILES') ?: 20000);
    $maxBytes = (int)(getenv('OXYFIT_DEPLOYMENT_MAX_UNCOMPRESSED_MB') ?: 768) * 1024 * 1024;
    $numFiles = $zip->numFiles;
    $totalBytes = 0;
    $seen = [];
    $required = ['index.php', 'version.txt', 'config/release_metadata.json', 'config/app.php', 'includes/db.php', 'includes/functions.php', 'includes/migrations.php', 'includes/deployment.php', 'includes/deployment_migrations.php', 'api/router.php', 'setup.php', 'schema.sql'];
    $present = [];
    $pathError = '';
    $execError = '';
    $protectedError = '';
    $hiddenError = '';
    $hasReleaseMeta = false;
    $hasVersion = false;

    if ($numFiles <= 0) {
        $errors[] = 'Release ZIP contains no files.';
    }
    if ($numFiles > $maxFiles) {
        $errors[] = 'Release ZIP contains too many entries (limit ' . $maxFiles . ').';
    } else {
        for ($i = 0; $i < $numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat || empty($stat['name'])) {
                $pathError = 'Archive contains an unreadable entry.';
                break;
            }
            $rawName = (string)$stat['name'];
            $safe = oxyfitDeploymentIsSafeArchiveEntryName($rawName);
            if ($safe === null) {
                $pathError = 'Unsafe path in archive: ' . oxyfitDeploymentStripPaths($rawName, $opts);
                break;
            }
            $isDir = substr($safe, -1) === '/';
            $rel = rtrim($safe, '/');
            if (isset($seen[$rel])) {
                $pathError = 'Duplicate archive entry detected.';
                break;
            }
            $seen[$rel] = true;
            if ($rel !== '') $present[$rel] = true;

            // Reject symlinks and special Unix entry types.
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === 3) {
                $mode = ($attr >> 16) & 0xFFFF;
                $type = $mode & 0170000;
                if ($type === 0120000) {
                    $pathError = 'Symbolic links are not allowed in release archives.';
                    break;
                }
                if ($type !== 0 && $type !== 0100000 && $type !== 0040000) {
                    $pathError = 'Special filesystem entries are not allowed in release archives.';
                    break;
                }
            }
            if (!empty($stat['encrypted'])) {
                $errors[] = 'Encrypted ZIP entries are not supported.';
            }
            $uncompressed = (int)($stat['size'] ?? 0);
            if ($uncompressed < 0) $uncompressed = 0;
            $totalBytes += $uncompressed;
            if ($totalBytes > $maxBytes) {
                $errors[] = 'Release ZIP expands beyond the maximum allowed size of ' . (int)round($maxBytes / 1048576) . ' MB.';
                break;
            }
            if ($isDir) {
                $archive[] = ['path' => $rel, 'dir' => true, 'size' => 0];
                continue;
            }
            $base = basename($rel);
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            if ($base !== '.htaccess' && in_array($ext, oxyfitDeploymentForbiddenArchiveExts(), true)) {
                $execError = "Executable or disallowed file type in archive: {$rel}";
                break;
            }
            if ($base === 'start.sh' || $base === 'start.bat' || $base === 'package-release.sh') {
                $execError = "Executable helper script is not allowed in a production release archive: {$rel}";
                break;
            }
            $protectedPlaceholder = (bool)preg_match('#^(uploads|backups)/(\.htaccess|\.gitkeep)$#i', $rel);
            if (oxyfitDeploymentIsProtectedRelativePath($rel) && !$protectedPlaceholder) {
                $protectedError = "Protected customer or secret path must not be included in a release archive: {$rel}";
                break;
            }
            if (oxyfitDeploymentIsHiddenPath($rel)) {
                $hiddenError = "Hidden or internal path is not allowed in a release archive: {$rel}";
                break;
            }
            if ($base === 'version.txt') $hasVersion = true;
            if ($base === 'release_metadata.json') $hasReleaseMeta = true;
            $archive[] = ['path' => $rel, 'dir' => false, 'size' => $uncompressed];
        }
    }

    if ($pathError !== '') { $errors[] = $pathError; $addCheck('paths', 'Path safety', false, $pathError); }
    else { $addCheck('paths', 'Path safety', true, 'No traversal, absolute paths, duplicates or links'); }
    if ($execError !== '') { $errors[] = $execError; $addCheck('executables', 'Executable content check', false, $execError); }
    else { $addCheck('executables', 'Executable content check', true, 'No executable or script payloads'); }
    if ($protectedError !== '') { $errors[] = $protectedError; $addCheck('protected', 'Protected files check', false, $protectedError); }
    else { $addCheck('protected', 'Protected files check', true, 'No customer data, secrets or runtime files'); }
    if ($hiddenError !== '') { $errors[] = $hiddenError; $addCheck('hidden', 'Hidden files check', false, $hiddenError); }
    else { $addCheck('hidden', 'Hidden files check', true, 'No hidden/internal paths'); }

    $missingRequired = [];
    foreach ($required as $req) {
        if (!isset($present[$req])) $missingRequired[] = $req;
    }
    if (!empty($missingRequired)) {
        $errors[] = 'Release ZIP is missing required application files: ' . implode(', ', $missingRequired);
        $addCheck('required', 'Release structure', false, 'Missing ' . count($missingRequired) . ' required file(s)');
    } else {
        $addCheck('required', 'Release structure', true, 'Required application files present');
    }

    // Validate release metadata without executing any packaged PHP.
    $pkgVersion = '';
    $pkgEco = '';
    $pkgMeta = [];
    if (!$hasVersion || !$hasReleaseMeta) {
        $errors[] = 'Release metadata is incomplete (version.txt and config/release_metadata.json are required).';
        $addCheck('release_meta', 'Release metadata', false, 'Missing version metadata');
    } else {
        $versionRaw = oxyfitDeploymentReadArchiveFile($zip, 'version.txt', 256);
        $metaRaw = oxyfitDeploymentReadArchiveFile($zip, 'config/release_metadata.json', 262144);
        $pkgVersion = $versionRaw !== null ? trim($versionRaw) : '';
        $pkgMeta = $metaRaw !== null ? (json_decode($metaRaw, true) ?: []) : [];
        $pkgEco = is_array($pkgMeta) ? trim((string)($pkgMeta['ecosystemRelease'] ?? '')) : '';
        $metaErrors = [];
        if ($pkgVersion === '' || !preg_match('/^[0-9]+(\.[0-9]+){1,3}([-+.][A-Za-z0-9]+)?$/', $pkgVersion)) {
            $metaErrors[] = 'version.txt in the package is invalid.';
        }
        if (!is_array($pkgMeta) || empty($pkgMeta)) {
            $metaErrors[] = 'config/release_metadata.json in the package is invalid JSON.';
        } else {
            $metaVersion = trim((string)($pkgMeta['version'] ?? ''));
            if ($metaVersion === '' || $metaVersion !== $pkgVersion) {
                $metaErrors[] = 'Package version.txt and release metadata version do not match.';
            }
            if (empty($pkgMeta['project'])) {
                $metaErrors[] = 'Package release metadata is missing the project identifier.';
            }
        }
        if (!empty($metaErrors)) {
            $errors = array_merge($errors, $metaErrors);
            $addCheck('release_meta', 'Release metadata', false, implode(' ', $metaErrors));
        } else {
            $addCheck('release_meta', 'Release metadata', true, 'Version ' . $pkgVersion . ($pkgEco !== '' ? ' (' . $pkgEco . ')' : ''));
        }
    }

    // Hosting / runtime compatibility.
    $minPhp = (string)($pkgMeta['minimumPhpVersion'] ?? ($pkgMeta['phpMinVersion'] ?? '8.0.0'));
    if (!preg_match('/^[0-9]+(\.[0-9]+){1,2}$/', $minPhp)) $minPhp = '8.0.0';
    $phpOk = version_compare(PHP_VERSION, $minPhp, '>=');
    if (!$phpOk) $errors[] = "This release requires PHP {$minPhp} or newer (current " . PHP_VERSION . ').';
    $addCheck('php_version', 'PHP version', $phpOk, 'PHP ' . PHP_VERSION . ' (requires ' . $minPhp . '+)');

    $requiredExts = ['json', 'mbstring', 'openssl', 'zip'];
    $metaExts = $pkgMeta['requiredExtensions'] ?? [];
    if (is_array($metaExts)) {
        foreach ($metaExts as $mx) {
            $mx = strtolower((string)$mx);
            if ($mx !== '' && !in_array($mx, $requiredExts, true)) $requiredExts[] = $mx;
        }
    }
    $missingExts = [];
    foreach ($requiredExts as $ext) {
        if (!extension_loaded($ext)) $missingExts[] = $ext;
    }
    $pdoDriverOk = extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite');
    if (!$pdoDriverOk) $missingExts[] = 'pdo_mysql/pdo_sqlite';
    if (!empty($missingExts)) {
        $errors[] = 'Required PHP extensions are missing: ' . implode(', ', $missingExts);
        $addCheck('extensions', 'PHP extensions', false, 'Missing: ' . implode(', ', $missingExts));
    } else {
        $addCheck('extensions', 'PHP extensions', true, 'Required extensions available');
    }
    if (!extension_loaded('curl')) {
        $warnings[] = 'PHP cURL extension is not enabled; outbound payment/OIDC/notification integrations may not function.';
    }

    // Version compatibility with the currently installed release.
    $currentVersion = trim((string)($opts['currentVersion'] ?? ''));
    if ($currentVersion === '' && !empty($opts['root'])) {
        $curMeta = oxyfitDeploymentReadReleaseMeta(oxyfitDeploymentRoot($opts));
        $currentVersion = (string)($curMeta['appVersion'] ?? '');
    }
    if ($pkgVersion !== '' && $currentVersion !== '') {
        if (version_compare($pkgVersion, $currentVersion, '<') && empty($opts['allowDowngrade'])) {
            $errors[] = "Package version {$pkgVersion} is older than the installed version {$currentVersion}. Downgrades are blocked by default.";
            $addCheck('version_compat', 'Version compatibility', false, "{$pkgVersion} < {$currentVersion}");
        } elseif (version_compare($pkgVersion, $currentVersion, '>')) {
            $addCheck('version_compat', 'Version compatibility', true, "Upgrade from {$currentVersion} to {$pkgVersion}");
        } else {
            $addCheck('version_compat', 'Version compatibility', true, "Same version {$pkgVersion} (safe re-deploy)");
        }
    } else {
        $addCheck('version_compat', 'Version compatibility', true, 'Fresh installation or version not yet recorded');
    }

    $zip->close();
    $result['archive'] = $archive;
    $result['fileCount'] = count(array_filter($archive, fn($e) => empty($e['dir'])));
    $result['totalBytes'] = $totalBytes;
    $result['release'] = is_array($pkgMeta) ? $pkgMeta : [];
    $result['version'] = $pkgVersion;
    $result['ecosystemRelease'] = $pkgEco;
    $result['checks'] = $checks;
    $result['errors'] = array_values(array_unique($errors));
    $result['warnings'] = array_values(array_unique($warnings));
    $result['ok'] = empty($result['errors']);
    return $result;
}

function oxyfitDeploymentExtractArchive(string $zipPath, string $destDir, array $validation, array $opts = []): array {
    $errors = [];
    if (empty($validation['ok'])) {
        return ['ok' => false, 'errors' => ['Archive validation failed before extraction.'], 'files' => [], 'hashes' => []];
    }
    if (is_dir($destDir) && count(scandir($destDir) ?: []) > 2) {
        return ['ok' => false, 'errors' => ['Staging directory is not empty.'], 'files' => [], 'hashes' => []];
    }
    if (!is_dir($destDir) && !@mkdir($destDir, 0700, true) && !is_dir($destDir)) {
        return ['ok' => false, 'errors' => ['Staging directory could not be created.'], 'files' => [], 'hashes' => []];
    }
    $zip = new ZipArchive();
    if (@$zip->open($zipPath, ZipArchive::RDONLY) !== true) {
        return ['ok' => false, 'errors' => ['Release ZIP could not be reopened for extraction.'], 'files' => [], 'hashes' => []];
    }
    $written = [];
    $hashes = [];
    $expected = 0;
    try {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat || empty($stat['name'])) throw new RuntimeException('Archive entry cannot be read.');
            $safe = oxyfitDeploymentIsSafeArchiveEntryName((string)$stat['name']);
            if ($safe === null) throw new RuntimeException('Unsafe archive path encountered during extraction.');
            $isDir = substr($safe, -1) === '/';
            $rel = rtrim($safe, '/');
            $dest = oxyfitDeploymentSafePath($destDir, $rel);
            if ($dest === null) throw new RuntimeException('Archive path escaped the staging directory.');
            if ($isDir) {
                if (!is_dir($dest) && !@mkdir($dest, 0755, true) && !is_dir($dest)) throw new RuntimeException('Could not create staged directory.');
                continue;
            }
            $expected++;
            $parent = dirname($dest);
            if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) throw new RuntimeException('Could not create staging parent directory.');
            if (is_link($dest) || is_dir($dest)) throw new RuntimeException('Unexpected filesystem entry at staging destination.');
            $stream = $zip->getStream((string)$stat['name']);
            if (!$stream) throw new RuntimeException('Could not read archive entry stream.');
            $out = @fopen($dest, 'xb');
            if (!$out) { fclose($stream); throw new RuntimeException('Could not write staged file.'); }
            $ctx = hash_init('sha256');
            $crc = hash_init('crc32b');
            $copied = 0;
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) { fclose($stream); fclose($out); throw new RuntimeException('Failed reading archive entry stream.'); }
                if ($chunk === '') continue;
                $copied += strlen($chunk);
                if ($copied > (int)$stat['size']) { fclose($stream); fclose($out); throw new RuntimeException('Archive entry size mismatch during extraction.'); }
                hash_update($ctx, $chunk);
                hash_update($crc, $chunk);
                if (fwrite($out, $chunk) === false) { fclose($stream); fclose($out); throw new RuntimeException('Failed writing staged file.'); }
            }
            fclose($stream);
            fclose($out);
            @chmod($dest, 0644);
            if ($copied !== (int)$stat['size']) throw new RuntimeException('Archive entry was truncated during extraction.');
            $expectedCrc = sprintf('%08x', (int)($stat['crc'] ?? 0));
            if (hash_final($crc) !== $expectedCrc) throw new RuntimeException('Archive entry failed CRC integrity verification.');
            $fileHash = hash_final($ctx);
            $hashes[$rel] = $fileHash;
            $written[] = $rel;
        }
        $zip->close();
        // Post-extraction verification: no unexpected files or symlinks.
        $actual = oxyfitDeploymentListFiles($destDir);
        if (count($actual) !== count($written)) throw new RuntimeException('Extracted file count does not match archive manifest.');
        $writtenLookup = array_fill_keys($written, true);
        foreach ($actual as $rel) {
            if (!isset($writtenLookup[$rel])) throw new RuntimeException('Unexpected file present after extraction.');
            $full = $destDir . '/' . $rel;
            if (is_link($full) || !is_file($full)) throw new RuntimeException('Unexpected filesystem entry after extraction.');
            if (oxyfitDeploymentSha256File($full) !== ($hashes[$rel] ?? '')) throw new RuntimeException('Staged file hash verification failed.');
        }
        return ['ok' => true, 'errors' => [], 'files' => $written, 'hashes' => $hashes, 'stagingDir' => $destDir];
    } catch (Throwable $e) {
        try { $zip->close(); } catch (Throwable $ignored) {}
        oxyfitDeploymentCleanupFailedStaging($destDir);
        return ['ok' => false, 'errors' => ['Safe extraction failed: ' . $e->getMessage()], 'files' => [], 'hashes' => []];
    }
}

function oxyfitDeploymentCleanupFailedStaging(string $destDir): void {
    // Only remove the exact staging release directory we created.
    if ($destDir !== '' && is_dir($destDir) && strpos(str_replace('\\', '/', $destDir), '/staging/') !== false) {
        oxyfitDeploymentRemoveTree($destDir);
    }
}

function oxyfitDeploymentLintPhpFile(string $file, array $opts = []): array {
    if (!is_file($file)) return ['ok' => false, 'skipped' => false, 'error' => 'File is missing.'];
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    if (!function_exists('exec') || in_array('exec', $disabled, true)) {
        // Fallback: tokenize to catch gross corruption. Syntax errors are caught by health check later.
        $src = @file_get_contents($file);
        if ($src === false) return ['ok' => false, 'skipped' => false, 'error' => 'File is unreadable.'];
        try { @token_get_all($src, TOKEN_PARSE); return ['ok' => true, 'skipped' => true, 'error' => '']; }
        catch (Throwable $e) { return ['ok' => false, 'skipped' => false, 'error' => 'PHP parse error detected.']; }
    }
    $php = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
    $out = [];
    $code = 1;
    @exec(escapeshellarg($php) . ' -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    if ($code === 0) return ['ok' => true, 'skipped' => false, 'error' => ''];
    $msg = trim(implode(' ', $out));
    $msg = preg_replace('#\s+in\s+.+?\s+on line\s+\d+#i', '', $msg) ?? $msg;
    return ['ok' => false, 'skipped' => false, 'error' => $msg ?: 'PHP syntax check failed.'];
}

function oxyfitDeploymentRuntimeCompatibility(array $opts = []): array {
    $checks = [];
    $errors = [];
    $warnings = [];
    $add = function (string $id, string $label, bool $ok, string $detail, bool $critical = true) use (&$checks, &$errors, &$warnings) {
        $checks[] = ['id' => $id, 'label' => $label, 'ok' => $ok, 'detail' => $detail];
        if (!$ok) {
            if ($critical) $errors[] = $label . ': ' . $detail;
            else $warnings[] = $label . ': ' . $detail;
        }
    };
    $phpOk = version_compare(PHP_VERSION, '8.0.0', '>=');
    $add('php_version', 'PHP runtime', $phpOk, 'PHP ' . PHP_VERSION);
    $exts = ['json', 'mbstring', 'openssl', 'curl', 'zip'];
    $missing = [];
    foreach ($exts as $e) if (!extension_loaded($e)) $missing[] = $e;
    $add('extensions', 'PHP extensions', empty($missing), empty($missing) ? 'All required extensions enabled' : 'Missing: ' . implode(', ', $missing), false);
    $pdoOk = extension_loaded('pdo_mysql') || extension_loaded('pdo_sqlite');
    $add('pdo', 'PDO database driver', $pdoOk, $pdoOk ? 'Available' : 'No MySQL/SQLite PDO driver');
    $root = oxyfitDeploymentRoot($opts);
    $add('root_writable', 'Application directory writable', is_writable($root), is_writable($root) ? 'Writable' : 'Not writable');
    $configDir = $root . '/config';
    $add('config_writable', 'Config directory writable', is_dir($configDir) && is_writable($configDir), is_dir($configDir) && is_writable($configDir) ? 'Writable' : 'Not writable');
    $uploads = $root . '/uploads';
    $freshContext = !empty($opts['allowFreshInstall']) && !is_file($root . '/config/installed.lock');
    $uploadsOk = (is_dir($uploads) && is_writable($uploads)) || ($freshContext && is_dir($root) && is_writable($root));
    $uploadsDetail = (is_dir($uploads) && is_writable($uploads))
        ? 'Writable'
        : ($uploadsOk ? 'Will be created from the release package during fresh installation' : 'Not writable');
    $add('uploads_writable', 'Uploads directory writable', $uploadsOk, $uploadsDetail);
    $storage = oxyfitDeploymentStorageRoot($opts);
    $parent = dirname($storage);
    $storageOk = is_dir($storage) ? is_writable($storage) : (is_dir($parent) && is_writable($parent));
    $add('storage_writable', 'Deployment storage writable', $storageOk, $storageOk ? 'Writable' : 'Not writable');
    $free = $opts['availableDiskBytes'] ?? null;
    if (!is_numeric($free)) {
        $probe = is_dir($storage) ? $storage : (is_dir($parent) ? $parent : $root);
        $free = @disk_free_space($probe);
    }
    if (is_numeric($free)) {
        $needed = (int)($opts['requiredBytes'] ?? (20 * 1024 * 1024));
        $ok = (float)$free >= $needed;
        $add('disk_space', 'Available disk space', $ok, $ok ? number_format((float)$free / 1048576, 1) . ' MB free' : 'Insufficient free space for staging, backup and verification');
    }
    return ['ok' => empty($errors), 'errors' => $errors, 'warnings' => $warnings, 'checks' => $checks];
}

function oxyfitDeploymentValidateStagedRelease(string $stagedDir, array $validation, array $opts = []): array {
    $errors = [];
    $warnings = [];
    $checks = [];
    $add = function (string $id, string $label, bool $ok, string $detail) use (&$checks) {
        $checks[] = ['id' => $id, 'label' => $label, 'ok' => $ok, 'detail' => $detail];
    };
    $meta = oxyfitDeploymentReadReleaseMeta($stagedDir);
    if (!$meta['valid']) {
        $errors = array_merge($errors, $meta['errors']);
        $add('release_meta', 'Staged release metadata', false, implode(' ', $meta['errors']));
    } else {
        $add('release_meta', 'Staged release metadata', true, 'Version ' . $meta['appVersion'] . ' (' . ($meta['ecosystemRelease'] ?: 'unset') . ')');
    }
    $catalog = [];
    $catalogFile = $stagedDir . '/includes/deployment_migrations.php';
    if (!is_file($catalogFile)) {
        $errors[] = 'Release is missing the deployment migration catalog.';
        $add('migration_catalog', 'Migration catalog', false, 'Catalog file missing');
    } else {
        $lint = oxyfitDeploymentLintPhpFile($catalogFile, $opts);
        if (!$lint['ok']) {
            $errors[] = 'Migration catalog failed PHP validation: ' . $lint['error'];
            $add('migration_catalog', 'Migration catalog', false, $lint['error']);
        } else {
            try {
                $loaded = require $catalogFile;
                $catalog = is_array($loaded) ? $loaded : [];
                if (empty($catalog)) {
                    $errors[] = 'Migration catalog is empty.';
                    $add('migration_catalog', 'Migration catalog', false, 'No migrations declared');
                } else {
                    $catErrors = oxyfitDeploymentValidateMigrationCatalog($catalog);
                    if (!empty($catErrors)) {
                        $errors = array_merge($errors, $catErrors);
                        $add('migration_catalog', 'Migration catalog', false, implode(' ', array_slice($catErrors, 0, 4)));
                    } else {
                        $add('migration_catalog', 'Migration catalog', true, count($catalog) . ' versioned migration(s) valid');
                    }
                }
            } catch (Throwable $e) {
                $errors[] = 'Migration catalog could not be loaded: ' . $e->getMessage();
                $add('migration_catalog', 'Migration catalog', false, 'Catalog load failed');
            }
        }
    }
    $criticalPhp = ['index.php', 'setup.php', 'api/router.php', 'includes/db.php', 'includes/functions.php', 'includes/migrations.php', 'includes/deployment.php', 'includes/deployment_migrations.php', 'includes/auth.php', 'config/app.php'];
    $lintFailures = [];
    $lintSkipped = 0;
    $lintChecked = [];
    foreach ($criticalPhp as $rel) {
        if (!is_file($stagedDir . '/' . $rel)) $lintFailures[] = $rel . ' (missing)';
    }
    // Syntax-check every PHP file in the staged release so a broken helper can
    // never be switched live merely because it is not in the critical list.
    try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stagedDir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $item) {
            if (!$item->isFile()) continue;
            $path = str_replace('\\', '/', $item->getPathname());
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') continue;
            $rel = ltrim(substr($path, strlen(rtrim(str_replace('\\', '/', $stagedDir), '/'))), '/');
            if (isset($lintChecked[$rel])) continue;
            $lintChecked[$rel] = true;
            $lint = oxyfitDeploymentLintPhpFile($path, $opts);
            if (!$lint['ok']) $lintFailures[] = $rel . ': ' . $lint['error'];
            elseif (!empty($lint['skipped'])) $lintSkipped++;
        }
    } catch (Throwable $e) {
        $errors[] = 'Release PHP validation could not enumerate staged files.';
    }
    if (!empty($lintFailures)) {
        $errors[] = 'Release PHP validation failed: ' . implode('; ', array_slice($lintFailures, 0, 5));
        $add('php_lint', 'PHP syntax validation', false, implode('; ', array_slice($lintFailures, 0, 5)));
    } else {
        $add('php_lint', 'PHP syntax validation', true, $lintSkipped > 0 ? 'Validated with tokenizer fallback' : count($lintChecked) . ' PHP file(s) passed syntax checks');
    }
    $missingDirs = [];
    foreach (['api', 'config', 'includes', 'assets', 'uploads', 'backups'] as $dir) {
        if (!is_dir($stagedDir . '/' . $dir)) $missingDirs[] = $dir;
    }
    if (!empty($missingDirs)) {
        $warnings[] = 'Release is missing optional runtime directories that will be created/preserved on deploy: ' . implode(', ', $missingDirs);
        $add('structure', 'Runtime directories', true, 'Directories preserved or created during switch');
    } else {
        $add('structure', 'Runtime directories', true, 'All runtime directories present');
    }
    $add('dependencies', 'Dependencies / autoload', true, 'Native PHP release — no Composer/Node runtime required');
    return ['ok' => empty($errors), 'errors' => $errors, 'warnings' => $warnings, 'checks' => $checks, 'release' => $meta, 'catalog' => $catalog];
}

function oxyfitDeploymentSaveUploadMeta(string $uploadId, array $meta, array $opts = []): bool {
    if (!oxyfitDeploymentValidateId($uploadId)) return false;
    $path = oxyfitDeploymentStoragePath('uploads/' . $uploadId . '.json', $opts);
    return oxyfitDeploymentWriteJson($path, $meta);
}

function oxyfitDeploymentLoadUploadMeta(string $uploadId, array $opts = []): ?array {
    if (!oxyfitDeploymentValidateId($uploadId)) return null;
    $path = oxyfitDeploymentStoragePath('uploads/' . $uploadId . '.json', $opts);
    $meta = oxyfitDeploymentReadJson($path);
    if (!is_array($meta)) return null;
    $meta['uploadId'] = $uploadId;
    return $meta;
}

function oxyfitDeploymentListUploads(array $opts = []): array {
    $dir = oxyfitDeploymentStoragePath('uploads', $opts);
    $out = [];
    if (!is_dir($dir)) return [];
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $meta = oxyfitDeploymentReadJson($file);
        if (!is_array($meta)) continue;
        $uploadId = basename($file, '.json');
        $zip = $dir . '/' . $uploadId . '.zip';
        $out[] = [
            'uploadId' => $uploadId,
            'originalName' => (string)($meta['originalName'] ?? 'release.zip'),
            'version' => (string)($meta['version'] ?? ''),
            'ecosystemRelease' => (string)($meta['ecosystemRelease'] ?? ''),
            'sha256' => (string)($meta['sha256'] ?? ''),
            'sizeBytes' => (int)($meta['sizeBytes'] ?? 0),
            'uploadedAt' => (string)($meta['uploadedAt'] ?? ''),
            'uploadedBy' => (string)($meta['uploadedBy'] ?? ''),
            'status' => (string)($meta['status'] ?? 'uploaded'),
            'preview' => isset($meta['preview']) && is_array($meta['preview']) ? $meta['preview'] : null,
            'zipPresent' => is_file($zip),
        ];
    }
    usort($out, fn($a, $b) => strcmp($b['uploadedAt'], $a['uploadedAt']));
    return $out;
}

function oxyfitDeploymentStoreUpload(array $file, array $opts = []): array {
    $storage = oxyfitDeploymentEnsureStorage($opts);
    if (empty($storage['ok'])) return ['ok' => false, 'error' => $storage['error'] ?? 'Deployment storage unavailable.'];
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        $map = [
            UPLOAD_ERR_INI_SIZE => 'Uploaded ZIP exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'Uploaded ZIP exceeds the form size limit.',
            UPLOAD_ERR_PARTIAL => 'Upload was interrupted. Please retry.',
            UPLOAD_ERR_NO_FILE => 'No ZIP file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server temporary upload directory is unavailable.',
            UPLOAD_ERR_CANT_WRITE => 'Server could not write the uploaded file.',
            UPLOAD_ERR_EXTENSION => 'Upload was blocked by a PHP extension.',
        ];
        return ['ok' => false, 'error' => $map[$err] ?? 'File upload failed.'];
    }
    $origName = basename(str_replace('\\', '/', (string)($file['name'] ?? 'release.zip')));
    if (!preg_match('/\.zip$/i', $origName)) return ['ok' => false, 'error' => 'Only .zip release archives are accepted.'];
    $tmp = (string)($file['tmp_name'] ?? '');
    $allowNonUploaded = !empty($opts['allowNonUploaded']);
    $validSource = is_file($tmp) && ($allowNonUploaded || is_uploaded_file($tmp));
    if (!$validSource) return ['ok' => false, 'error' => 'Uploaded temporary file is invalid.'];
    $size = (int)filesize($tmp);
    $max = oxyfitDeploymentMaxUploadBytes();
    if ($size <= 0) return ['ok' => false, 'error' => 'Uploaded file is empty.'];
    if ($size > $max) return ['ok' => false, 'error' => 'Uploaded ZIP exceeds the maximum allowed size of ' . (int)round($max / 1048576) . ' MB.'];
    $head = @file_get_contents($tmp, false, null, 0, 4);
    if (!is_string($head) || strpos($head, "PK") !== 0) {
        return ['ok' => false, 'error' => 'Uploaded file is not a valid ZIP archive.'];
    }
    $uploadId = 'upl_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $dest = oxyfitDeploymentStoragePath('uploads/' . $uploadId . '.zip', $opts);
    $moved = @move_uploaded_file($tmp, $dest);
    if (!$moved) $moved = @copy($tmp, $dest);
    if (!$moved) return ['ok' => false, 'error' => 'Could not store the uploaded archive securely.'];
    @chmod($dest, 0600);
    $sha = oxyfitDeploymentSha256File($dest);
    // Basic streaming sanity: validate archive before accepting into the queue.
    $validation = oxyfitDeploymentValidateZipArchive($dest, array_merge($opts, ['uploadId' => $uploadId]));
    $meta = [
        'uploadId' => $uploadId,
        'originalName' => $origName,
        'sizeBytes' => $size,
        'sha256' => $sha,
        'uploadedAt' => date('c'),
        'uploadedBy' => (string)($opts['actorUsername'] ?? 'root'),
        'uploadedById' => (string)($opts['actor']['id'] ?? ''),
        'status' => $validation['ok'] ? 'validated' : 'rejected',
        'version' => (string)$validation['version'],
        'ecosystemRelease' => (string)$validation['ecosystemRelease'],
        'preview' => [
            'ok' => $validation['ok'],
            'errors' => $validation['errors'],
            'warnings' => $validation['warnings'],
            'checks' => $validation['checks'],
            'fileCount' => $validation['fileCount'],
            'totalBytes' => $validation['totalBytes'],
            'sha256' => $validation['sha256'],
            'release' => [
                'version' => (string)($validation['release']['version'] ?? ''),
                'ecosystemRelease' => (string)($validation['release']['ecosystemRelease'] ?? ''),
                'releaseDate' => (string)($validation['release']['releaseDate'] ?? ''),
                'project' => (string)($validation['release']['project'] ?? 'OxyFit'),
            ],
        ],
    ];
    oxyfitDeploymentSaveUploadMeta($uploadId, $meta, $opts);
    if (!$validation['ok']) {
        @unlink($dest);
        return ['ok' => false, 'uploadId' => $uploadId, 'error' => 'Release ZIP rejected: ' . implode(' ', array_slice($validation['errors'], 0, 4)), 'validation' => $meta['preview']];
    }
    return ['ok' => true, 'uploadId' => $uploadId, 'meta' => $meta, 'validation' => $meta['preview']];
}

function oxyfitDeploymentPrepareStagedUpload(string $uploadId, array $opts = []): array {
    $meta = oxyfitDeploymentLoadUploadMeta($uploadId, $opts);
    if (!$meta) return ['ok' => false, 'errors' => ['Uploaded release was not found.'], 'stageDir' => null];
    $zipPath = oxyfitDeploymentStoragePath('uploads/' . $uploadId . '.zip', $opts);
    if (!is_file($zipPath)) return ['ok' => false, 'errors' => ['Uploaded release ZIP is no longer present. Please upload it again.'], 'stageDir' => null];
    $state = oxyfitDeploymentDetectState($opts);
    $validation = oxyfitDeploymentValidateZipArchive($zipPath, array_merge($opts, [
        'uploadId' => $uploadId,
        'currentVersion' => (string)($state['versions']['effectiveVersion'] ?? ($state['versions']['appVersion'] ?? '')),
    ]));
    if (!$validation['ok']) return ['ok' => false, 'errors' => $validation['errors'], 'validation' => $validation, 'stageDir' => null];
    $stageDir = oxyfitDeploymentStoragePath('staging/' . $uploadId . '/release', $opts);
    if (is_dir($stageDir)) oxyfitDeploymentRemoveTree($stageDir);
    $extracted = oxyfitDeploymentExtractArchive($zipPath, $stageDir, $validation, $opts);
    if (empty($extracted['ok'])) return ['ok' => false, 'errors' => $extracted['errors'], 'validation' => $validation, 'stageDir' => null];
    $staged = oxyfitDeploymentValidateStagedRelease($stageDir, $validation, $opts);
    if (empty($staged['ok'])) {
        oxyfitDeploymentRemoveTree($stageDir);
        return ['ok' => false, 'errors' => $staged['errors'], 'validation' => $validation, 'stageDir' => null];
    }
    return [
        'ok' => true,
        'errors' => [],
        'warnings' => array_values(array_unique(array_merge($validation['warnings'], $staged['warnings']))),
        'stageDir' => $stageDir,
        'zipPath' => $zipPath,
        'meta' => $meta,
        'validation' => $validation,
        'staged' => $staged,
        'catalog' => $staged['catalog'],
        'checks' => array_merge($validation['checks'], $staged['checks']),
    ];
}

function oxyfitDeploymentPreviewUpload(string $uploadId, array $opts = []): array {
    $meta = oxyfitDeploymentLoadUploadMeta($uploadId, $opts);
    if (!$meta) return ['ok' => false, 'errors' => ['Uploaded release was not found.']];
    $zipPath = oxyfitDeploymentStoragePath('uploads/' . $uploadId . '.zip', $opts);
    if (!is_file($zipPath)) return ['ok' => false, 'errors' => ['Uploaded release ZIP is no longer present.']];
    $state = oxyfitDeploymentDetectState($opts);
    $validation = oxyfitDeploymentValidateZipArchive($zipPath, array_merge($opts, ['uploadId' => $uploadId, 'currentVersion' => (string)($state['versions']['effectiveVersion'] ?? ($state['versions']['appVersion'] ?? ''))]));
    if (!$validation['ok']) return ['ok' => false, 'errors' => $validation['errors'], 'validation' => $validation, 'state' => $state];
    $stageDir = oxyfitDeploymentStoragePath('staging/' . $uploadId . '/release', $opts);
    if (is_dir($stageDir)) oxyfitDeploymentRemoveTree($stageDir);
    $extracted = oxyfitDeploymentExtractArchive($zipPath, $stageDir, $validation, $opts);
    if (empty($extracted['ok'])) return ['ok' => false, 'errors' => $extracted['errors'], 'validation' => $validation];
    $staged = oxyfitDeploymentValidateStagedRelease($stageDir, $validation, $opts);
    if (empty($staged['ok'])) {
        oxyfitDeploymentRemoveTree($stageDir);
        return ['ok' => false, 'errors' => $staged['errors'], 'validation' => $validation];
    }
    $compat = oxyfitDeploymentRuntimeCompatibility(array_merge($opts, ['requiredBytes' => ((int)$validation['totalBytes']) * 2 + 20 * 1024 * 1024]));
    $pendingPreview = [];
    $blocking = [];
    $freshPreview = ($state['state'] === 'not_installed' && !empty($opts['allowFreshInstall']) && !empty($state['safeToInstallFresh']));
    $conn = $freshPreview ? ['pdo' => null] : oxyfitDeploymentConnect($opts);
    if ($conn['pdo'] instanceof PDO) {
        try {
            $preview = oxyfitDeploymentPendingMigrations($conn['pdo'], $staged['catalog'], $opts);
            foreach ($preview['pending'] as $m) {
                $pendingPreview[] = [
                    'id' => $m['id'],
                    'description' => $m['description'],
                    'schemaVersion' => $m['schemaVersion'],
                    'appVersion' => $m['appVersion'],
                    'status' => $m['status'],
                    'transactional' => $m['transactional'],
                    'mysqlImplicitCommit' => $m['mysqlImplicitCommit'],
                    'destructive' => $m['destructive'],
                    'blocking' => $m['blocking'],
                    'reason' => $m['reason'],
                ];
                if (!empty($m['blocking'])) $blocking[] = $m;
            }
        } catch (Throwable $e) {
            $blocking[] = ['id' => 'inspection_failed', 'reason' => 'Unable to inspect migration state.'];
        }
    } elseif (!$freshPreview) {
        $blocking[] = ['id' => 'database_unavailable', 'reason' => 'Database connection is unavailable for migration preview.'];
    }
    if (!$compat['ok']) $blocking[] = ['id' => 'compatibility', 'reason' => implode(' ', $compat['errors'])];
    if (!in_array($state['state'], ['existing_installation', 'upgrade_available', 'upgrade_completed', 'upgrade_failed'], true) && !$freshPreview && empty($opts['allowFreshInstall'])) {
        $blocking[] = ['id' => 'installation_state', 'reason' => 'Installation state requires administrator review before deployment.'];
    }
    $result = [
        'ok' => true,
        'uploadId' => $uploadId,
        'originalName' => (string)($meta['originalName'] ?? 'release.zip'),
        'package' => [
            'version' => (string)$staged['release']['appVersion'],
            'ecosystemRelease' => (string)$staged['release']['ecosystemRelease'],
            'releaseDate' => (string)$staged['release']['releaseDate'],
            'sha256' => (string)$validation['sha256'],
            'sizeBytes' => (int)$validation['sizeBytes'],
            'fileCount' => (int)$validation['fileCount'],
        ],
        'current' => [
            'version' => (string)($state['versions']['appVersion'] ?? ''),
            'ecosystemRelease' => (string)($state['versions']['ecosystemRelease'] ?? ''),
            'recordedAppVersion' => (string)($state['versions']['recordedAppVersion'] ?? ''),
            'schemaVersion' => (string)($state['versions']['schemaVersion'] ?? ''),
        ],
        'installation' => [
            'state' => $state['state'],
            'label' => $state['label'],
            'message' => $state['message'],
            'safeToUpgrade' => $state['safeToUpgrade'],
        ],
        'migrationPreview' => $pendingPreview,
        'checks' => array_merge($validation['checks'], $staged['checks'], $compat['checks']),
        'warnings' => array_values(array_unique(array_merge($validation['warnings'], $staged['warnings'], $compat['warnings']))),
        'blocking' => $blocking,
        'canDeploy' => empty($blocking),
        'rollbackStrategy' => 'The previous release code is snapshotted before switching. Failures restore previous code only; database backups are never restored automatically.',
    ];
    $meta['version'] = $result['package']['version'];
    $meta['ecosystemRelease'] = $result['package']['ecosystemRelease'];
    $meta['preview'] = [
        'ok' => true,
        'errors' => [],
        'warnings' => $result['warnings'],
        'checks' => $result['checks'],
        'fileCount' => $result['package']['fileCount'],
        'totalBytes' => (int)$validation['totalBytes'],
        'sha256' => $result['package']['sha256'],
        'canDeploy' => $result['canDeploy'],
        'blocking' => $result['blocking'],
        'release' => [
            'version' => $result['package']['version'],
            'ecosystemRelease' => $result['package']['ecosystemRelease'],
            'releaseDate' => $result['package']['releaseDate'],
            'project' => (string)($staged['release']['project'] ?? 'OxyFit'),
        ],
    ];
    $meta['status'] = 'previewed';
    oxyfitDeploymentSaveUploadMeta($uploadId, $meta, $opts);
    oxyfitDeploymentRemoveTree($stageDir);
    return $result;
}

/* =========================================================================
 * Verified backups (database + config/secrets + uploads + release metadata)
 * ========================================================================= */

function oxyfitDeploymentBackupLocalConfigFiles(): array {
    return [
        'config/database.php',
        'config/app_key.php',
        'config/installed.lock',
        'config/local_dev_password.txt',
        'config/.bootstrap_credentials.json',
        '.env',
        '.bootstrap_credentials.json',
    ];
}

function oxyfitDeploymentQuoteIdentifier(string $name, string $driver): string {
    $clean = str_replace(['`', '"'], '', $name);
    return $driver === 'mysql' ? "`{$clean}`" : '"' . str_replace('"', '""', $clean) . '"';
}

function oxyfitDeploymentSqliteRowCounts(PDO $pdo, bool $queryOnly = false): array {
    $counts = [];
    try {
        if ($queryOnly) { try { $pdo->exec('PRAGMA query_only = ON'); } catch (Throwable $e) {} }
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($tables as $t) {
            $name = (string)$t;
            $counts[$name] = (int)$pdo->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', $name) . '"')->fetchColumn();
        }
    } catch (Throwable $e) {
        // Caller decides how to surface failure.
    }
    return $counts;
}

function oxyfitDeploymentBackupDatabaseSqlite(PDO $pdo, string $destFile, array $opts = []): array {
    $errors = [];
    if (is_file($destFile)) @unlink($destFile);
    $liveFile = oxyfitDeploymentSqliteFileFromPdo($pdo);
    if ($liveFile === '' || !is_file($liveFile)) {
        return ['ok' => false, 'error' => 'SQLite database file could not be located for backup.', 'tableCount' => 0, 'rowCounts' => []];
    }
    try {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Database has an open transaction; retry backup when idle.');
        }
        try { $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)'); } catch (Throwable $e) {}
        try {
            $quoted = $pdo->quote($destFile);
            $pdo->exec('VACUUM INTO ' . $quoted);
        } catch (Throwable $vacErr) {
            if (is_file($destFile)) @unlink($destFile);
            // The request connection may still hold open statements ("SQL statements in progress").
            // A fresh connection sees the same committed data including WAL frames; a raw file copy may not.
            $vacuumed = false;
            try {
                $fresh = new PDO('sqlite:' . $liveFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $fresh->exec('PRAGMA busy_timeout = 5000');
                $fresh->exec('VACUUM INTO ' . $fresh->quote($destFile));
                $fresh = null;
                $vacuumed = is_file($destFile);
            } catch (Throwable $freshErr) {
                if (is_file($destFile)) @unlink($destFile);
            }
            if (!$vacuumed && !oxyfitDeploymentCopyFile($liveFile, $destFile)) {
                throw new RuntimeException('SQLite database could not be copied for backup.');
            }
        }
        if (!is_file($destFile) || filesize($destFile) <= 0) {
            throw new RuntimeException('SQLite backup file was not created.');
        }
        $check = new PDO('sqlite:' . $destFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $integrity = (string)$check->query('PRAGMA integrity_check')->fetchColumn();
        if (strtolower($integrity) !== 'ok') {
            throw new RuntimeException('SQLite backup integrity check failed.');
        }
        $rowCounts = oxyfitDeploymentSqliteRowCounts($check, true);
        $liveCounts = oxyfitDeploymentSqliteRowCounts($pdo, false);
        foreach ($liveCounts as $table => $cnt) {
            if (isset($rowCounts[$table]) && $rowCounts[$table] !== $cnt) {
                throw new RuntimeException('SQLite backup row count verification failed for table ' . $table . '.');
            }
        }
        return ['ok' => true, 'error' => null, 'format' => 'sqlite', 'tableCount' => count($rowCounts), 'rowCounts' => $rowCounts];
    } catch (Throwable $e) {
        if (is_file($destFile)) @unlink($destFile);
        return ['ok' => false, 'error' => $e->getMessage(), 'tableCount' => 0, 'rowCounts' => []];
    }
}

function oxyfitDeploymentBackupDatabaseMysql(PDO $pdo, string $destFile, array $opts = []): array {
    $errors = [];
    $fh = null;
    try {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $tables = array_values(array_map('strval', $tables));
        sort($tables);
        $rowCounts = [];
        $fh = @fopen($destFile, 'wb');
        if (!$fh) throw new RuntimeException('Could not create MySQL backup file.');
        fwrite($fh, '{"format":"oxyfit-db-json-v1","driver":"mysql","createdAt":' . json_encode(date('c')) . ',"tables":[');
        $startedTx = false;
        if (!$pdo->inTransaction()) { try { $pdo->beginTransaction(); $startedTx = true; } catch (Throwable $e) {} }
        $firstTable = true;
        foreach ($tables as $table) {
            $quoted = oxyfitDeploymentQuoteIdentifier($table, 'mysql');
            $createRow = $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM);
            $createSql = $createRow && isset($createRow[1]) ? (string)$createRow[1] : '';
            if ($createSql === '') throw new RuntimeException('Could not read schema for table ' . $table . '.');
            $cols = [];
            foreach ($pdo->query('SHOW COLUMNS FROM ' . $quoted)->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[] = (string)($c['Field'] ?? '');
            }
            $count = (int)$pdo->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
            $rowCounts[$table] = $count;
            $header = [
                'name' => $table,
                'createSql' => $createSql,
                'columns' => $cols,
                'rowCount' => $count,
                'rows' => [],
            ];
            if (!$firstTable) fwrite($fh, ',');
            $firstTable = false;
            // Header ends in "rows":[]} — dropping "]}" leaves the rows array open for streaming.
            $prefix = substr(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, -2);
            fwrite($fh, $prefix);
            $stmt = $pdo->query('SELECT * FROM ' . $quoted);
            $firstRow = true;
            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                $encoded = [];
                foreach ($row as $v) {
                    $encoded[] = $v === null ? null : base64_encode((string)$v);
                }
                if (!$firstRow) fwrite($fh, ',');
                $firstRow = false;
                fwrite($fh, json_encode($encoded, JSON_UNESCAPED_SLASHES));
            }
            fwrite($fh, ']}');
        }
        fwrite($fh, ']}');
        fclose($fh);
        $fh = null;
        if ($startedTx && $pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Throwable $e) {}
        }
        if (!is_file($destFile) || filesize($destFile) <= 0) throw new RuntimeException('MySQL backup file is empty.');
        $decoded = json_decode((string)file_get_contents($destFile), true);
        if (!is_array($decoded) || ($decoded['format'] ?? '') !== 'oxyfit-db-json-v1') {
            throw new RuntimeException('MySQL backup verification failed: dump is not valid.');
        }
        if (count($decoded['tables'] ?? []) !== count($tables)) {
            throw new RuntimeException('MySQL backup verification failed: table count mismatch.');
        }
        return ['ok' => true, 'error' => null, 'format' => 'mysql-json', 'tableCount' => count($tables), 'rowCounts' => $rowCounts];
    } catch (Throwable $e) {
        if (is_resource($fh)) fclose($fh);
        if (is_file($destFile)) @unlink($destFile);
        return ['ok' => false, 'error' => $e->getMessage(), 'tableCount' => 0, 'rowCounts' => []];
    }
}

function oxyfitDeploymentBackupDatabase(PDO $pdo, string $destDir, array $opts = []): array {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $dest = $destDir . '/database.sqlite';
        $res = oxyfitDeploymentBackupDatabaseSqlite($pdo, $dest, $opts);
        if (!empty($res['ok'])) $res['file'] = 'database.sqlite';
        return $res;
    }
    if ($driver === 'mysql') {
        $dest = $destDir . '/database.json';
        $res = oxyfitDeploymentBackupDatabaseMysql($pdo, $dest, $opts);
        if (!empty($res['ok'])) $res['file'] = 'database.json';
        return $res;
    }
    return ['ok' => false, 'error' => 'Unsupported database driver for backup.', 'tableCount' => 0, 'rowCounts' => []];
}

function oxyfitDeploymentVerifySqliteBackupFile(string $file, array $expectedRowCounts = [], array $opts = []): array {
    $errors = [];
    if (!is_file($file) || filesize($file) <= 0) return ['ok' => false, 'errors' => ['SQLite backup file is missing or empty.']];
    try {
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        try { $pdo->exec('PRAGMA query_only = ON'); } catch (Throwable $e) {}
        $integrity = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
        if (strtolower($integrity) !== 'ok') $errors[] = 'SQLite backup failed integrity verification.';
        $counts = oxyfitDeploymentSqliteRowCounts($pdo, true);
        foreach ($expectedRowCounts as $table => $cnt) {
            if (!array_key_exists($table, $counts)) {
                $errors[] = 'SQLite backup is missing table: ' . $table;
            } elseif ((int)$counts[$table] !== (int)$cnt) {
                $errors[] = 'SQLite backup row count mismatch for table: ' . $table;
            }
        }
    } catch (Throwable $e) {
        $errors[] = 'SQLite backup could not be opened for verification.';
    }
    return ['ok' => empty($errors), 'errors' => $errors];
}

function oxyfitDeploymentVerifyMysqlBackupFile(string $file, array $expectedRowCounts = [], array $opts = []): array {
    $errors = [];
    if (!is_file($file) || filesize($file) <= 0) return ['ok' => false, 'errors' => ['MySQL backup file is missing or empty.']];
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') return ['ok' => false, 'errors' => ['MySQL backup file is unreadable.']];
    $data = json_decode($raw, true);
    if (!is_array($data) || ($data['format'] ?? '') !== 'oxyfit-db-json-v1' || ($data['driver'] ?? '') !== 'mysql') {
        return ['ok' => false, 'errors' => ['MySQL backup verification failed: invalid backup format.']];
    }
    $counts = [];
    foreach (($data['tables'] ?? []) as $table) {
        if (!is_array($table) || empty($table['name']) || empty($table['createSql']) || !isset($table['rows']) || !is_array($table['rows'])) {
            $errors[] = 'MySQL backup contains an incomplete table entry.';
            continue;
        }
        $name = (string)$table['name'];
        if (isset($counts[$name])) $errors[] = 'MySQL backup contains duplicate table: ' . $name;
        $counts[$name] = count($table['rows']);
        $expectedCount = (int)($table['rowCount'] ?? -1);
        if ($expectedCount !== $counts[$name]) $errors[] = 'MySQL backup row count metadata mismatch for table: ' . $name;
        $colCount = count((array)($table['columns'] ?? []));
        foreach ($table['rows'] as $row) {
            if (!is_array($row) || count($row) !== $colCount) {
                $errors[] = 'MySQL backup row structure mismatch for table: ' . $name;
                break;
            }
            foreach ($row as $cell) {
                if ($cell !== null && (!is_string($cell) || base64_decode($cell, true) === false)) {
                    $errors[] = 'MySQL backup contains invalid encoded data in table: ' . $name;
                    break 2;
                }
            }
        }
    }
    foreach ($expectedRowCounts as $t => $cnt) {
        if (!array_key_exists($t, $counts)) $errors[] = 'MySQL backup is missing table: ' . $t;
        elseif ((int)$counts[$t] !== (int)$cnt) $errors[] = 'MySQL backup row count mismatch for table: ' . $t;
    }
    return ['ok' => empty($errors), 'errors' => array_values(array_unique($errors))];
}

function oxyfitDeploymentBackupManifestChecksum(array $files): string {
    $canonical = [];
    foreach ($files as $f) {
        $canonical[] = [
            'path' => (string)($f['path'] ?? ''),
            'sizeBytes' => (int)($f['sizeBytes'] ?? 0),
            'sha256' => (string)($f['sha256'] ?? ''),
        ];
    }
    usort($canonical, fn($a, $b) => strcmp($a['path'], $b['path']));
    return hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

function oxyfitDeploymentVerifyBackupDir(string $backupDir, array $opts = []): array {
    $errors = [];
    $manifestPath = $backupDir . '/manifest.json';
    $manifest = oxyfitDeploymentReadJson($manifestPath);
    if (!is_array($manifest)) return ['ok' => false, 'errors' => ['Backup manifest is missing or unreadable.'], 'files' => []];
    if (($manifest['format'] ?? '') !== 'oxyfit-deployment-backup-v1') {
        return ['ok' => false, 'errors' => ['Backup manifest format is unsupported.'], 'files' => []];
    }
    $files = is_array($manifest['files'] ?? null) ? $manifest['files'] : [];
    $expectedChecksum = oxyfitDeploymentBackupManifestChecksum($files);
    if (!hash_equals((string)($manifest['checksum'] ?? ''), $expectedChecksum)) {
        $errors[] = 'Backup manifest checksum mismatch.';
    }
    $expectedPaths = [];
    foreach ($files as $f) {
        $rel = oxyfitDeploymentNormalizeRelativePath((string)($f['path'] ?? ''));
        if ($rel === '' || strpos($rel, '..') !== false) { $errors[] = 'Backup manifest contains an unsafe path.'; continue; }
        $expectedPaths[$rel] = true;
        $full = $backupDir . '/' . $rel;
        if (!is_file($full) || is_link($full)) {
            $errors[] = 'Backup file missing: ' . $rel;
            continue;
        }
        if ((int)filesize($full) !== (int)($f['sizeBytes'] ?? -1)) {
            $errors[] = 'Backup file size mismatch: ' . $rel;
        }
        if (!hash_equals((string)($f['sha256'] ?? ''), oxyfitDeploymentSha256File($full))) {
            $errors[] = 'Backup file checksum mismatch: ' . $rel;
        }
    }
    // Ensure no unlisted payload files were injected into the backup directory.
    $actual = oxyfitDeploymentListFiles($backupDir);
    foreach ($actual as $rel) {
        if ($rel === 'manifest.json') continue;
        if (!isset($expectedPaths[$rel])) $errors[] = 'Unexpected unlisted file in backup: ' . $rel;
    }
    $db = is_array($manifest['database'] ?? null) ? $manifest['database'] : [];
    $dbFile = oxyfitDeploymentNormalizeRelativePath((string)($db['file'] ?? ''));
    if ($dbFile === '') {
        $errors[] = 'Backup manifest is missing database metadata.';
    } else {
        $dbFull = $backupDir . '/' . $dbFile;
        $rowCounts = is_array($db['rowCounts'] ?? null) ? $db['rowCounts'] : [];
        if (($db['format'] ?? '') === 'sqlite') {
            $res = oxyfitDeploymentVerifySqliteBackupFile($dbFull, $rowCounts, $opts);
            $errors = array_merge($errors, $res['errors']);
        } elseif (($db['format'] ?? '') === 'mysql-json') {
            $res = oxyfitDeploymentVerifyMysqlBackupFile($dbFull, $rowCounts, $opts);
            $errors = array_merge($errors, $res['errors']);
        } else {
            $errors[] = 'Backup database format is unknown.';
        }
    }
    return [
        'ok' => empty($errors),
        'errors' => array_values(array_unique($errors)),
        'backupId' => (string)($manifest['backupId'] ?? basename($backupDir)),
        'manifestChecksum' => $expectedChecksum,
        'manifest' => $manifest,
        'files' => $files,
    ];
}

function oxyfitDeploymentBackupCreate(array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    $storage = oxyfitDeploymentEnsureStorage($opts);
    if (empty($storage['ok'])) return ['ok' => false, 'error' => $storage['error'] ?? 'Deployment storage unavailable.'];
    $conn = oxyfitDeploymentConnect($opts);
    $pdo = $conn['pdo'];
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Database connection is unavailable; backup cannot be created.'];
    }
    $backupType = (string)($opts['backupType'] ?? 'pre_deploy');
    if (!preg_match('/^[a-z_]{3,30}$/', $backupType)) $backupType = 'pre_deploy';
    $backupId = !empty($opts['backupId']) ? (string)$opts['backupId'] : ('bkp_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)));
    if (!oxyfitDeploymentValidateId($backupId)) return ['ok' => false, 'error' => 'Backup identifier is invalid.'];
    $backupDir = oxyfitDeploymentStoragePath('backups/' . $backupId, $opts);
    if (is_dir($backupDir)) return ['ok' => false, 'error' => 'Backup identifier already exists.'];
    if (!@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
        return ['ok' => false, 'error' => 'Backup directory could not be created.'];
    }
    try {
        $dbResult = oxyfitDeploymentBackupDatabase($pdo, $backupDir, $opts);
        if (empty($dbResult['ok'])) {
            throw new RuntimeException((string)($dbResult['error'] ?? 'Database backup failed.'));
        }
        $filesDir = $backupDir . '/files';
        if (!@mkdir($filesDir, 0700, true) && !is_dir($filesDir)) throw new RuntimeException('Backup files directory could not be created.');

        // Config and local secrets (all config files for evidence, excluding deployment lock).
        $configDir = $root . '/config';
        if (is_dir($configDir)) {
            $configFiles = oxyfitDeploymentListFiles($configDir);
            foreach ($configFiles as $rel) {
                if (strtolower($rel) === 'deployment.lock') continue;
                $src = $configDir . '/' . $rel;
                $dest = $filesDir . '/config/' . $rel;
                if (!oxyfitDeploymentCopyFile($src, $dest)) throw new RuntimeException('Could not back up configuration file: config/' . $rel);
            }
        }
        foreach (['.env', '.bootstrap_credentials.json', 'version.txt'] as $single) {
            $src = $root . '/' . $single;
            if (is_file($src)) {
                if (!oxyfitDeploymentCopyFile($src, $filesDir . '/' . $single)) throw new RuntimeException('Could not back up protected file: ' . $single);
            }
        }
        // Customer uploads (all files under uploads, including empty directory markers).
        $uploadsDir = $root . '/uploads';
        if (is_dir($uploadsDir)) {
            $uploadFiles = oxyfitDeploymentListFiles($uploadsDir);
            foreach ($uploadFiles as $rel) {
                $src = $uploadsDir . '/' . $rel;
                $dest = $filesDir . '/uploads/' . $rel;
                if (!oxyfitDeploymentCopyFile($src, $dest)) throw new RuntimeException('Could not back up uploaded file.');
            }
        }
        // Record explicit release metadata snapshot for recovery evidence.
        $relMeta = oxyfitDeploymentReadReleaseMeta($root);
        $files = [];
        foreach (oxyfitDeploymentListFiles($backupDir) as $rel) {
            $full = $backupDir . '/' . $rel;
            $files[] = [
                'path' => $rel,
                'sizeBytes' => (int)filesize($full),
                'sha256' => oxyfitDeploymentSha256File($full),
            ];
        }
        usort($files, fn($a, $b) => strcmp($a['path'], $b['path']));
        $totalSize = 0;
        foreach ($files as $f) $totalSize += (int)$f['sizeBytes'];
        $manifest = [
            'format' => 'oxyfit-deployment-backup-v1',
            'backupId' => $backupId,
            'backupType' => $backupType,
            'createdAt' => date('c'),
            'runId' => (string)($opts['runId'] ?? ''),
            'appVersion' => (string)$relMeta['appVersion'],
            'ecosystemRelease' => (string)$relMeta['ecosystemRelease'],
            'dbDriver' => (string)$conn['driver'],
            'sizeBytes' => $totalSize,
            'database' => [
                'file' => (string)$dbResult['file'],
                'format' => (string)$dbResult['format'],
                'tableCount' => (int)$dbResult['tableCount'],
                'rowCounts' => $dbResult['rowCounts'],
            ],
            'files' => $files,
            'checksum' => oxyfitDeploymentBackupManifestChecksum($files),
            'verifiedAt' => null,
            'verifiedBy' => (string)($opts['actorUsername'] ?? 'root'),
        ];
        if (!oxyfitDeploymentWriteJson($backupDir . '/manifest.json', $manifest)) {
            throw new RuntimeException('Backup manifest could not be written.');
        }
        $verify = oxyfitDeploymentVerifyBackupDir($backupDir, $opts);
        if (empty($verify['ok'])) {
            throw new RuntimeException('Backup verification failed: ' . implode(' ', array_slice($verify['errors'], 0, 3)));
        }
        $manifest['verifiedAt'] = date('c');
        oxyfitDeploymentWriteJson($backupDir . '/manifest.json', $manifest);
        $record = [
            'backupId' => $backupId,
            'backupType' => $backupType,
            'verified' => true,
            'manifestChecksum' => (string)$verify['manifestChecksum'],
            'sizeBytes' => $totalSize,
            'dbDriver' => (string)$conn['driver'],
            'createdAt' => $manifest['createdAt'],
            'files' => count($files),
            'tableCount' => (int)$dbResult['tableCount'],
            'appVersion' => (string)$relMeta['appVersion'],
            'ecosystemRelease' => (string)$relMeta['ecosystemRelease'],
        ];
        oxyfitDeploymentRecordBackupRow($record, $pdo, $opts);
        oxyfitDeploymentLogEvent('backup.verified', ['backupId' => $backupId, 'type' => $backupType, 'files' => count($files), 'sizeBytes' => $totalSize], $opts);
        return ['ok' => true, 'error' => null] + $record;
    } catch (Throwable $e) {
        oxyfitDeploymentRemoveTree($backupDir);
        oxyfitDeploymentLogEvent('backup.failed', ['type' => $backupType, 'error' => $e->getMessage()], $opts);
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function oxyfitDeploymentVerifyBackup(string $backupId, array $opts = []): array {
    if (!oxyfitDeploymentValidateId($backupId)) return ['ok' => false, 'errors' => ['Backup identifier is invalid.']];
    $dir = oxyfitDeploymentStoragePath('backups/' . $backupId, $opts);
    if (!is_dir($dir)) return ['ok' => false, 'errors' => ['Backup was not found.'], 'backupId' => $backupId];
    $res = oxyfitDeploymentVerifyBackupDir($dir, $opts);
    $res['backupId'] = $backupId;
    return $res;
}

function oxyfitDeploymentRecordBackupRow(array $record, ?PDO $pdo = null, array $opts = []): void {
    if (!$pdo instanceof PDO) {
        $conn = oxyfitDeploymentConnect($opts);
        $pdo = $conn['pdo'];
    }
    if (!$pdo instanceof PDO) return;
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $exists = $driver === 'sqlite'
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deployment_backups'")->fetchColumn()
            : $pdo->query("SHOW TABLES LIKE 'deployment_backups'")->fetchColumn();
        if (!$exists) return;
        $sql = $driver === 'mysql'
            ? "INSERT INTO deployment_backups (id, runId, backupType, status, dbDriver, manifestChecksum, sizeBytes, createdAt, verifiedAt, verifiedBy, notes) VALUES (?, ?, ?, 'verified', ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), manifestChecksum = VALUES(manifestChecksum), verifiedAt = VALUES(verifiedAt)"
            : "INSERT OR REPLACE INTO deployment_backups (id, runId, backupType, status, dbDriver, manifestChecksum, sizeBytes, createdAt, verifiedAt, verifiedBy, notes) VALUES (?, ?, ?, 'verified', ?, ?, ?, ?, ?, ?, ?)";
        $pdo->prepare($sql)->execute([
            (string)$record['backupId'],
            (string)($opts['runId'] ?? ''),
            (string)$record['backupType'],
            (string)($record['dbDriver'] ?? ''),
            (string)($record['manifestChecksum'] ?? ''),
            (int)($record['sizeBytes'] ?? 0),
            (string)($record['createdAt'] ?? date('c')),
            date('c'),
            (string)($opts['actorUsername'] ?? 'root'),
            'Verified backup',
        ]);
    } catch (Throwable $e) {
        // Disk manifest remains authoritative for backup verification and restore.
    }
}

function oxyfitDeploymentListBackups(array $opts = []): array {
    $base = oxyfitDeploymentStoragePath('backups', $opts);
    $out = [];
    if (!is_dir($base)) return [];
    foreach (glob($base . '/*/manifest.json') ?: [] as $manifestFile) {
        $manifest = oxyfitDeploymentReadJson($manifestFile);
        if (!is_array($manifest)) continue;
        $dir = dirname($manifestFile);
        $out[] = [
            'backupId' => (string)($manifest['backupId'] ?? basename($dir)),
            'backupType' => (string)($manifest['backupType'] ?? 'pre_deploy'),
            'createdAt' => (string)($manifest['createdAt'] ?? ''),
            'verifiedAt' => (string)($manifest['verifiedAt'] ?? ''),
            'verified' => !empty($manifest['verifiedAt']),
            'appVersion' => (string)($manifest['appVersion'] ?? ''),
            'ecosystemRelease' => (string)($manifest['ecosystemRelease'] ?? ''),
            'dbDriver' => (string)($manifest['dbDriver'] ?? ''),
            'sizeBytes' => (int)($manifest['sizeBytes'] ?? 0),
            'fileCount' => is_array($manifest['files'] ?? null) ? count($manifest['files']) : 0,
            'tableCount' => (int)($manifest['database']['tableCount'] ?? 0),
            'manifestChecksum' => (string)($manifest['checksum'] ?? ''),
        ];
    }
    usort($out, fn($a, $b) => strcmp($b['createdAt'], $a['createdAt']));
    return $out;
}

function oxyfitDeploymentRestoreDatabaseFromBackup(array $manifest, string $backupDir, PDO $pdo, array $opts = []): array {
    $db = is_array($manifest['database'] ?? null) ? $manifest['database'] : [];
    $dbFile = $backupDir . '/' . oxyfitDeploymentNormalizeRelativePath((string)($db['file'] ?? ''));
    if (!is_file($dbFile)) return ['ok' => false, 'error' => 'Backup database file is missing.'];
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $expectedCounts = is_array($db['rowCounts'] ?? null) ? $db['rowCounts'] : [];
    try {
        if (($db['format'] ?? '') === 'sqlite' && $driver === 'sqlite') {
            $liveFile = oxyfitDeploymentSqliteFileFromPdo($pdo);
            if ($liveFile === '') throw new RuntimeException('Live SQLite path could not be determined.');
            // Detach the active PDO handle before replacing the file.
            $pdo = null;
            if (isset($GLOBALS['__oxyfit_deployment_restore_pdo'])) unset($GLOBALS['__oxyfit_deployment_restore_pdo']);
            try {
                $fresh = new PDO('sqlite:' . $liveFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $fresh->exec('PRAGMA wal_checkpoint(TRUNCATE)');
                $fresh = null;
            } catch (Throwable $e) {}
            $tmp = $liveFile . '.restore_' . bin2hex(random_bytes(4));
            if (!oxyfitDeploymentCopyFile($dbFile, $tmp)) throw new RuntimeException('Could not stage restored SQLite database file.');
            if (!@rename($tmp, $liveFile)) { @unlink($tmp); throw new RuntimeException('Could not replace SQLite database file.'); }
            @unlink($liveFile . '-wal');
            @unlink($liveFile . '-shm');
            $verify = oxyfitDeploymentVerifySqliteBackupFile($liveFile, $expectedCounts, $opts);
            if (empty($verify['ok'])) throw new RuntimeException('Restored SQLite database verification failed: ' . implode(' ', $verify['errors']));
            return ['ok' => true, 'error' => null, 'format' => 'sqlite', 'tables' => count($expectedCounts)];
        }
        if (($db['format'] ?? '') === 'mysql-json' && $driver === 'mysql') {
            $raw = (string)file_get_contents($dbFile);
            $data = json_decode($raw, true);
            if (!is_array($data) || ($data['format'] ?? '') !== 'oxyfit-db-json-v1') throw new RuntimeException('MySQL backup format is invalid.');
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            try {
                $currentTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
                foreach ($currentTables as $ct) {
                    $pdo->exec('DROP TABLE IF EXISTS ' . oxyfitDeploymentQuoteIdentifier((string)$ct, 'mysql'));
                }
                foreach (($data['tables'] ?? []) as $table) {
                    $name = (string)($table['name'] ?? '');
                    $createSql = (string)($table['createSql'] ?? '');
                    $columns = array_values(array_map('strval', (array)($table['columns'] ?? [])));
                    if ($name === '' || $createSql === '' || empty($columns)) throw new RuntimeException('Backup table metadata is incomplete.');
                    $pdo->exec($createSql);
                    $quotedTable = oxyfitDeploymentQuoteIdentifier($name, 'mysql');
                    $quotedCols = implode(', ', array_map(fn($c) => oxyfitDeploymentQuoteIdentifier($c, 'mysql'), $columns));
                    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                    $insert = $pdo->prepare("INSERT INTO {$quotedTable} ({$quotedCols}) VALUES ({$placeholders})");
                    // CREATE TABLE commits implicitly, so each table's rows get their own transaction.
                    $pdo->beginTransaction();
                    try {
                        foreach (($table['rows'] ?? []) as $row) {
                            $values = [];
                            foreach ((array)$row as $cell) {
                                $values[] = $cell === null ? null : base64_decode((string)$cell, true);
                            }
                            $insert->execute($values);
                        }
                        $pdo->commit();
                    } catch (Throwable $rowErr) {
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        throw $rowErr;
                    }
                }
            } finally {
                try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Throwable $e) {}
            }
            // Verify live row counts against backup metadata.
            $liveCounts = [];
            foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [] as $t) {
                $liveCounts[(string)$t] = (int)$pdo->query('SELECT COUNT(*) FROM ' . oxyfitDeploymentQuoteIdentifier((string)$t, 'mysql'))->fetchColumn();
            }
            foreach ($expectedCounts as $t => $cnt) {
                if ((int)($liveCounts[$t] ?? -1) !== (int)$cnt) throw new RuntimeException('Restored MySQL row count verification failed for table ' . $t . '.');
            }
            return ['ok' => true, 'error' => null, 'format' => 'mysql-json', 'tables' => count($liveCounts)];
        }
        return ['ok' => false, 'error' => 'Backup database format is not compatible with the active database driver.'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function oxyfitDeploymentRestoreBackup(string $backupId, array $opts = []): array {
    if (empty($opts['explicitAuthorised'])) {
        return ['ok' => false, 'error' => 'Explicit administrator authorisation is required to restore a backup.'];
    }
    if (!oxyfitDeploymentValidateId($backupId)) return ['ok' => false, 'error' => 'Backup identifier is invalid.'];
    $storage = oxyfitDeploymentEnsureStorage($opts);
    if (empty($storage['ok'])) return ['ok' => false, 'error' => $storage['error'] ?? 'Deployment storage unavailable.'];
    $verify = oxyfitDeploymentVerifyBackup($backupId, $opts);
    if (empty($verify['ok'])) {
        return ['ok' => false, 'error' => 'Backup failed verification: ' . implode(' ', $verify['errors']), 'verification' => $verify];
    }
    $backupDir = oxyfitDeploymentStoragePath('backups/' . $backupId, $opts);
    $manifest = $verify['manifest'];
    $runId = 'restore_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $lock = oxyfitDeploymentAcquireLock($runId, array_merge($opts, ['mode' => 'restore']));
    if (empty($lock['ok'])) return ['ok' => false, 'error' => $lock['error'] ?? 'Another deployment is in progress.'];
    $safety = null;
    try {
        // Always create a fresh verified safety backup before an explicit restore.
        $safety = oxyfitDeploymentBackupCreate(array_merge($opts, [
            'backupType' => 'pre_restore',
            'runId' => $runId,
        ]));
        if (empty($safety['ok'])) {
            throw new RuntimeException('Pre-restore safety backup failed: ' . (string)($safety['error'] ?? 'unknown error'));
        }
        $conn = oxyfitDeploymentConnect($opts);
        $pdo = $conn['pdo'];
        if (!$pdo instanceof PDO) throw new RuntimeException('Database connection is unavailable for restore.');
        $root = oxyfitDeploymentRoot($opts);
        // Restore local secret/config files that were explicitly backed up.
        $restoredFiles = 0;
        foreach ((array)($manifest['files'] ?? []) as $f) {
            $rel = oxyfitDeploymentNormalizeRelativePath((string)($f['path'] ?? ''));
            if (strpos($rel, 'files/') !== 0) continue;
            $backupRel = substr($rel, 6);
            if (in_array($backupRel, oxyfitDeploymentBackupLocalConfigFiles(), true)) {
                $src = $backupDir . '/' . $rel;
                $dest = $root . '/' . $backupRel;
                if (!oxyfitDeploymentCopyFile($src, $dest)) throw new RuntimeException('Could not restore protected configuration file.');
                @chmod($dest, 0600);
                $restoredFiles++;
            }
        }
        // Restore uploads snapshot exactly (newer uploads remain in the verified pre-restore safety backup).
        $backupUploads = $backupDir . '/files/uploads';
        $liveUploads = $root . '/uploads';
        if (is_dir($backupUploads)) {
            if (!is_dir($liveUploads)) @mkdir($liveUploads, 0755, true);
            foreach (oxyfitDeploymentListFiles($liveUploads) as $rel) {
                $target = $liveUploads . '/' . $rel;
                if (is_file($target) && !in_array($rel, ['.htaccess', '.gitkeep'], true)) @unlink($target);
            }
            foreach (oxyfitDeploymentListFiles($backupUploads) as $rel) {
                $dest = $liveUploads . '/' . $rel;
                if (!oxyfitDeploymentCopyFile($backupUploads . '/' . $rel, $dest)) throw new RuntimeException('Could not restore uploaded file from backup.');
                $restoredFiles++;
            }
        }
        $dbRes = oxyfitDeploymentRestoreDatabaseFromBackup($manifest, $backupDir, $pdo, $opts);
        if (empty($dbRes['ok'])) throw new RuntimeException((string)($dbRes['error'] ?? 'Database restore failed.'));
        $result = [
            'ok' => true,
            'backupId' => $backupId,
            'safetyBackupId' => (string)($safety['backupId'] ?? ''),
            'database' => $dbRes,
            'filesRestored' => $restoredFiles,
            'restoredAt' => date('c'),
            'requiresRecovery' => false,
            'message' => 'Verified backup restored. Pre-restore safety backup was created first.',
        ];
        oxyfitDeploymentAudit('backup_restored', 'Administrator restored a verified backup (' . $backupId . ').', [
            'runId' => $runId,
            'backupId' => $backupId,
            'safetyBackupId' => $result['safetyBackupId'],
            'filesRestored' => $restoredFiles,
        ], $opts['actor'] ?? null, $opts);
        return $result;
    } catch (Throwable $e) {
        $err = 'Backup restore failed: ' . $e->getMessage();
        oxyfitDeploymentAudit('backup_restore_failed', $err, ['runId' => $runId, 'backupId' => $backupId], $opts['actor'] ?? null, $opts);
        return [
            'ok' => false,
            'error' => $err,
            'backupId' => $backupId,
            'safetyBackupId' => (string)($safety['backupId'] ?? ''),
            'requiresRecovery' => true,
            'recommendedRecovery' => 'Automatic changes are paused. Review the pre-restore safety backup and migration status before retrying; follow the documented recovery procedure.',
        ];
    } finally {
        oxyfitDeploymentReleaseLock($runId);
    }
}

/* =========================================================================
 * Release code snapshots, switching, health checks & orchestration
 * ========================================================================= */

function oxyfitDeploymentSnapshotExcludeTopDirs(): array {
    return ['uploads', 'backups', 'audit', 'tests', '.git', '.agents', 'node_modules', 'vendor', 'logs', 'whatsapp-bridge'];
}

function oxyfitDeploymentSnapshotRelease(string $releaseId, array $opts = []): array {
    if (!oxyfitDeploymentValidateId($releaseId)) return ['ok' => false, 'error' => 'Release snapshot identifier is invalid.'];
    $root = oxyfitDeploymentRoot($opts);
    $storage = oxyfitDeploymentEnsureStorage($opts);
    if (empty($storage['ok'])) return ['ok' => false, 'error' => $storage['error'] ?? 'Deployment storage unavailable.'];
    if (!is_dir($root)) return ['ok' => false, 'error' => 'Application directory is unavailable.'];
    $snapDir = oxyfitDeploymentStoragePath('releases/' . $releaseId, $opts);
    if (is_dir($snapDir)) return ['ok' => false, 'error' => 'Release snapshot already exists.'];
    $filesDir = $snapDir . '/files';
    if (!@mkdir($filesDir, 0700, true) && !is_dir($filesDir)) return ['ok' => false, 'error' => 'Release snapshot directory could not be created.'];
    try {
        $all = oxyfitDeploymentListFiles($root, oxyfitDeploymentSnapshotExcludeTopDirs());
        $manifestFiles = [];
        foreach ($all as $rel) {
            if (oxyfitDeploymentIsProtectedRelativePath($rel)) continue;
            if (strtolower($rel) === 'config/deployment.lock') continue;
            $src = $root . '/' . $rel;
            if (!is_file($src) || is_link($src)) continue;
            $dest = $filesDir . '/' . $rel;
            if (!oxyfitDeploymentCopyFile($src, $dest)) throw new RuntimeException('Could not snapshot current release file.');
            $manifestFiles[] = [
                'path' => $rel,
                'sizeBytes' => (int)filesize($src),
                'sha256' => oxyfitDeploymentSha256File($src),
            ];
        }
        $meta = oxyfitDeploymentReadReleaseMeta($root);
        $manifest = [
            'format' => 'oxyfit-release-snapshot-v1',
            'releaseId' => $releaseId,
            'createdAt' => date('c'),
            'appVersion' => (string)$meta['appVersion'],
            'ecosystemRelease' => (string)$meta['ecosystemRelease'],
            'fileCount' => count($manifestFiles),
            'files' => $manifestFiles,
        ];
        if (!oxyfitDeploymentWriteJson($snapDir . '/manifest.json', $manifest)) throw new RuntimeException('Release snapshot manifest could not be written.');
        oxyfitDeploymentLogEvent('release.snapshot', ['releaseId' => $releaseId, 'files' => count($manifestFiles), 'version' => $manifest['appVersion']], $opts);
        return ['ok' => true, 'error' => null, 'releaseId' => $releaseId, 'manifest' => $manifest];
    } catch (Throwable $e) {
        oxyfitDeploymentRemoveTree($snapDir);
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

function oxyfitDeploymentLoadReleaseSnapshot(string $releaseId, array $opts = []): ?array {
    if (!oxyfitDeploymentValidateId($releaseId)) return null;
    $snapDir = oxyfitDeploymentStoragePath('releases/' . $releaseId, $opts);
    $manifest = oxyfitDeploymentReadJson($snapDir . '/manifest.json');
    if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'oxyfit-release-snapshot-v1') return null;
    $manifest['_dir'] = $snapDir;
    return $manifest;
}

function oxyfitDeploymentVerifyReleaseSnapshot(string $releaseId, array $opts = []): array {
    $manifest = oxyfitDeploymentLoadReleaseSnapshot($releaseId, $opts);
    if (!$manifest) return ['ok' => false, 'errors' => ['Previous release snapshot is unavailable.']];
    $errors = [];
    $dir = (string)$manifest['_dir'];
    foreach ((array)($manifest['files'] ?? []) as $f) {
        $rel = oxyfitDeploymentNormalizeRelativePath((string)($f['path'] ?? ''));
        if ($rel === '' || strpos($rel, '..') !== false) { $errors[] = 'Release snapshot contains an unsafe path.'; continue; }
        $full = $dir . '/files/' . $rel;
        if (!is_file($full)) { $errors[] = 'Release snapshot file missing.'; continue; }
        if (!hash_equals((string)($f['sha256'] ?? ''), oxyfitDeploymentSha256File($full))) $errors[] = 'Release snapshot checksum mismatch.';
    }
    return ['ok' => empty($errors), 'errors' => array_values(array_unique($errors)), 'manifest' => $manifest];
}

function oxyfitDeploymentApplyStagedRelease(string $stageDir, array $stagedFiles, ?array $previousSnapshot = null, array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    $written = [];
    $created = [];
    $preserved = [];
    $removed = [];
    $errors = [];
    $stagedSet = [];
    foreach ($stagedFiles as $rel) {
        $rel = oxyfitDeploymentNormalizeRelativePath((string)$rel);
        if ($rel === '') continue;
        $stagedSet[$rel] = true;
        if (oxyfitDeploymentIsProtectedRelativePath($rel)) {
            $preserved[] = $rel;
            $placeholderAllowed = in_array($rel, ['uploads/.htaccess', 'uploads/.gitkeep', 'backups/.htaccess', 'backups/.gitkeep'], true);
            $destProtected = oxyfitDeploymentSafePath($root, $rel);
            $srcProtected = $stageDir . '/' . $rel;
            if ($placeholderAllowed && $destProtected !== null && !file_exists($destProtected) && is_file($srcProtected)) {
                if (oxyfitDeploymentCopyFile($srcProtected, $destProtected)) $created[] = $rel;
            }
            continue;
        }
        $src = $stageDir . '/' . $rel;
        $dest = oxyfitDeploymentSafePath($root, $rel);
        if ($dest === null || !is_file($src)) {
            $errors[] = 'Staged release file is missing or invalid: ' . $rel;
            continue;
        }
        $existed = file_exists($dest);
        if (!oxyfitDeploymentCopyFile($src, $dest)) {
            $errors[] = 'Could not write release file into the application directory.';
            break;
        }
        $written[] = $rel;
        if (!$existed) $created[] = $rel;
    }
    // Remove obsolete code files from the previous release only after successful writes.
    if (empty($errors) && $previousSnapshot && is_array($previousSnapshot['files'] ?? null)) {
        foreach ($previousSnapshot['files'] as $f) {
            $rel = oxyfitDeploymentNormalizeRelativePath((string)($f['path'] ?? ''));
            if ($rel === '' || isset($stagedSet[$rel])) continue;
            if (oxyfitDeploymentIsProtectedRelativePath($rel)) continue;
            $dest = oxyfitDeploymentSafePath($root, $rel);
            if ($dest === null || !is_file($dest)) continue;
            if (@unlink($dest)) $removed[] = $rel;
        }
    }
    return [
        'ok' => empty($errors),
        'error' => empty($errors) ? null : $errors[0],
        'written' => $written,
        'created' => $created,
        'preserved' => $preserved,
        'removed' => $removed,
    ];
}

function oxyfitDeploymentRestoreReleaseSnapshot(string $releaseId, array $createdFiles = [], array $opts = []): array {
    $verify = oxyfitDeploymentVerifyReleaseSnapshot($releaseId, $opts);
    if (empty($verify['ok'])) return ['ok' => false, 'error' => implode(' ', $verify['errors']), 'restored' => 0, 'removed' => 0];
    $manifest = $verify['manifest'];
    $dir = (string)$manifest['_dir'];
    $root = oxyfitDeploymentRoot($opts);
    $errors = [];
    $restored = 0;
    $snapshotSet = [];
    foreach ((array)($manifest['files'] ?? []) as $f) {
        $rel = oxyfitDeploymentNormalizeRelativePath((string)($f['path'] ?? ''));
        if ($rel === '' || oxyfitDeploymentIsProtectedRelativePath($rel)) continue;
        $snapshotSet[$rel] = true;
        $src = $dir . '/files/' . $rel;
        $dest = oxyfitDeploymentSafePath($root, $rel);
        if ($dest === null || !is_file($src)) { $errors[] = 'Snapshot file unavailable during rollback.'; continue; }
        if (!oxyfitDeploymentCopyFile($src, $dest)) { $errors[] = 'Could not restore previous release file.'; break; }
        $restored++;
    }
    $removed = 0;
    if (empty($errors)) {
        foreach ($createdFiles as $rel) {
            $rel = oxyfitDeploymentNormalizeRelativePath((string)$rel);
            if ($rel === '' || isset($snapshotSet[$rel]) || oxyfitDeploymentIsProtectedRelativePath($rel)) continue;
            $dest = oxyfitDeploymentSafePath($root, $rel);
            if ($dest !== null && is_file($dest) && @unlink($dest)) $removed++;
        }
    }
    return [
        'ok' => empty($errors),
        'error' => empty($errors) ? null : $errors[0],
        'restored' => $restored,
        'removed' => $removed,
    ];
}

function oxyfitDeploymentProtectedConfigHashes(array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    $hashes = [];
    foreach (oxyfitDeploymentBackupLocalConfigFiles() as $rel) {
        $file = $root . '/' . $rel;
        if (is_file($file)) $hashes[$rel] = oxyfitDeploymentSha256File($file);
    }
    return $hashes;
}

function oxyfitDeploymentGetConfigValue(PDO $pdo, string $key): string {
    try {
        $stmt = $pdo->prepare('SELECT `value` FROM config WHERE `key` = ? LIMIT 1');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? '' : (string)$v;
    } catch (Throwable $e) {
        return '';
    }
}

function oxyfitDeploymentUpsertConfigValue(PDO $pdo, string $key, string $value): bool {
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $stmt = $pdo->prepare("INSERT INTO config (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
        } else {
            $stmt = $pdo->prepare("INSERT OR REPLACE INTO config (`key`, `value`) VALUES (?, ?)");
        }
        return (bool)$stmt->execute([$key, $value]);
    } catch (Throwable $e) {
        return false;
    }
}

function oxyfitDeploymentPruneObsoleteFiles(string $root, array $candidateRels): void {
    // Retained for explicit maintenance; never called by automatic deployment.
}

function oxyfitDeploymentHealthCheck(array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    $checks = [];
    $errors = [];
    $add = function (string $id, string $label, bool $ok, string $detail, bool $critical = true) use (&$checks, &$errors) {
        $checks[] = ['id' => $id, 'label' => $label, 'ok' => $ok, 'detail' => $detail];
        if (!$ok && $critical) $errors[] = $label . ': ' . $detail;
    };
    $expectVersion = (string)($opts['expectVersion'] ?? '');
    $releaseMeta = oxyfitDeploymentReadReleaseMeta($root);
    $versionOk = $releaseMeta['valid'] && ($expectVersion === '' || (string)$releaseMeta['appVersion'] === $expectVersion);
    $add('release_version', 'Release metadata', $versionOk, $releaseMeta['valid'] ? ('Version ' . $releaseMeta['appVersion']) : implode(' ', $releaseMeta['errors']));
    $required = ['index.php', 'setup.php', 'api/router.php', 'includes/db.php', 'includes/functions.php', 'includes/migrations.php', 'includes/deployment.php', 'includes/deployment_migrations.php', 'config/app.php'];
    $missing = [];
    foreach ($required as $rel) if (!is_file($root . '/' . $rel)) $missing[] = $rel;
    $add('files', 'Critical application files', empty($missing), empty($missing) ? 'All critical files present' : 'Missing: ' . implode(', ', $missing));
    $lintFailures = [];
    foreach (['index.php', 'api/router.php', 'includes/db.php', 'includes/functions.php', 'includes/deployment.php', 'config/app.php'] as $rel) {
        if (!is_file($root . '/' . $rel)) continue;
        $lint = oxyfitDeploymentLintPhpFile($root . '/' . $rel, $opts);
        if (!$lint['ok']) $lintFailures[] = $rel;
    }
    $add('php_syntax', 'PHP syntax', empty($lintFailures), empty($lintFailures) ? 'Critical files parse cleanly' : 'Syntax failure in ' . implode(', ', $lintFailures));
    $conn = oxyfitDeploymentConnect($opts);
    $pdo = $conn['pdo'];
    $dbOk = $pdo instanceof PDO;
    $add('database', 'Database connectivity', $dbOk, $dbOk ? 'Connected (' . strtoupper((string)$conn['driver']) . ')' : ((string)($conn['error'] ?? 'Unavailable')), empty($opts['skipDatabase']));
    $schemaOk = false;
    $schemaDetail = 'Not checked';
    $tenantDetail = 'Not checked';
    if ($dbOk && empty($opts['skipDatabase'])) {
        $schema = oxyfitDeploymentSchemaSummary($pdo, $opts);
        $schemaOk = $schema['hasAppTables'] && empty($schema['missingTables']) && empty($schema['missingColumns']);
        $schemaDetail = $schema['hasAppTables'] ? ($schemaOk ? 'Schema complete' : 'Schema gaps: ' . count($schema['missingTables']) . ' table(s), ' . count($schema['missingColumns']) . ' column(s)') : 'No application tables';
        $tenants = oxyfitDeploymentTenantSummary($pdo, $schema);
        $tenantOk = $tenants['hasTenants'] && $tenants['hasAdmin'];
        $tenantDetail = $tenants['institutions'] . ' organisation(s), ' . $tenants['adminUsers'] . ' admin(s)';
        $add('schema', 'Database schema', $schemaOk, $schemaDetail);
        $add('tenants', 'Tenant and admin records', $tenantOk, $tenantDetail);
        // Verify migration catalog state (using staged catalog when supplied).
        $catalog = !empty($opts['catalog']) && is_array($opts['catalog']) ? $opts['catalog'] : oxyfitDeploymentMigrationCatalog($root, $opts);
        if (!empty($catalog)) {
            $preview = oxyfitDeploymentPendingMigrations($pdo, $catalog, $opts);
            $pendingCount = count($preview['pending']);
            $blocking = false;
            foreach ($preview['pending'] as $m) if (!empty($m['blocking'])) $blocking = true;
            $ok = empty($preview['errors']) && $pendingCount === 0 && !$blocking;
            $add('migrations', 'Migration registry', $ok, $ok ? 'All release migrations completed' : ($pendingCount . ' pending/incomplete migration(s)'));
        }
    }
    $expectedHashes = is_array($opts['expectedConfigHashes'] ?? null) ? $opts['expectedConfigHashes'] : [];
    if (!empty($expectedHashes)) {
        $changed = [];
        foreach ($expectedHashes as $rel => $hash) {
            $file = $root . '/' . $rel;
            if (!is_file($file) || !hash_equals((string)$hash, oxyfitDeploymentSha256File($file))) $changed[] = $rel;
        }
        $add('protected_config', 'Protected configuration preservation', empty($changed), empty($changed) ? 'Local configuration and secrets unchanged' : 'Protected file changed: ' . implode(', ', $changed));
    }
    $uploads = $root . '/uploads';
    $add('uploads', 'Uploads directory', is_dir($uploads) && is_writable($uploads), is_dir($uploads) && is_writable($uploads) ? 'Writable' : 'Not writable');
    $storage = oxyfitDeploymentStorageRoot($opts);
    $add('storage', 'Deployment storage', is_dir($storage) && is_writable($storage), is_dir($storage) && is_writable($storage) ? 'Writable' : 'Not writable', false);
    $appUrl = '';
    if ($dbOk && empty($opts['skipDatabase'])) $appUrl = oxyfitDeploymentGetConfigValue($pdo, 'appBaseUrl');
    if ($appUrl !== '') {
        $urlOk = (bool)preg_match('#^https?://[A-Za-z0-9.-]+#', $appUrl);
        $add('domain', 'Configured application URL', $urlOk, $urlOk ? 'Configured production domain present' : 'Configured URL is invalid', false);
    }
    return [
        'ok' => empty($errors),
        'errors' => array_values(array_unique($errors)),
        'checks' => $checks,
        'version' => (string)$releaseMeta['appVersion'],
        'ecosystemRelease' => (string)$releaseMeta['ecosystemRelease'],
        'checkedAt' => date('c'),
    ];
}

function oxyfitDeploymentPersistRun(?PDO $pdo, array $run, array $opts = []): void {
    $storage = oxyfitDeploymentStorageRoot($opts);
    $dir = $storage . '/runs';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $runId = (string)($run['id'] ?? '');
    if ($runId !== '' && oxyfitDeploymentValidateId($runId)) {
        oxyfitDeploymentWriteJson($dir . '/' . $runId . '.json', $run);
        oxyfitDeploymentWriteJson($dir . '/latest.json', $run);
    }
    if (!$pdo instanceof PDO || $runId === '') return;
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $exists = $driver === 'sqlite'
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deployment_runs'")->fetchColumn()
            : $pdo->query("SHOW TABLES LIKE 'deployment_runs'")->fetchColumn();
        if (!$exists) return;
        $cols = [
            'id', 'mode', 'status', 'fromVersion', 'toVersion', 'schemaFrom', 'schemaTo', 'uploadId',
            'packageChecksum', 'backupId', 'previousReleaseId', 'startedAt', 'finishedAt', 'actorId',
            'actorUsername', 'summary', 'errorMessage', 'migrationsJson', 'stepsJson', 'rollbackJson',
            'requiresRecovery', 'createdAt', 'updatedAt',
        ];
        $values = [
            $runId,
            (string)($run['mode'] ?? 'upgrade'),
            (string)($run['status'] ?? 'running'),
            (string)($run['fromVersion'] ?? ''),
            (string)($run['toVersion'] ?? ''),
            (string)($run['schemaFrom'] ?? ''),
            (string)($run['schemaTo'] ?? ''),
            (string)($run['uploadId'] ?? ''),
            (string)($run['packageChecksum'] ?? ''),
            (string)($run['backupId'] ?? ''),
            (string)($run['previousReleaseId'] ?? ''),
            (string)($run['startedAt'] ?? date('c')),
            (string)($run['finishedAt'] ?? ''),
            (string)($run['actorId'] ?? ''),
            (string)($run['actorUsername'] ?? ''),
            (string)($run['summary'] ?? ''),
            (string)($run['errorMessage'] ?? ''),
            json_encode(oxyfitDeploymentSanitizeData($run['migrations'] ?? []), JSON_UNESCAPED_SLASHES),
            json_encode(oxyfitDeploymentSanitizeData($run['steps'] ?? []), JSON_UNESCAPED_SLASHES),
            json_encode(oxyfitDeploymentSanitizeData($run['rollback'] ?? []), JSON_UNESCAPED_SLASHES),
            !empty($run['requiresRecovery']) ? 1 : 0,
            (string)($run['createdAt'] ?? date('c')),
            date('c'),
        ];
        if ($driver === 'mysql') {
            $ph = implode(', ', array_fill(0, count($cols), '?'));
            $updates = [];
            foreach ($cols as $c) {
                if ($c === 'id' || $c === 'createdAt') continue;
                $updates[] = "`{$c}` = VALUES(`{$c}`)";
            }
            $sql = 'INSERT INTO deployment_runs (`' . implode('`, `', $cols) . '`) VALUES (' . $ph . ') ON DUPLICATE KEY UPDATE ' . implode(', ', $updates);
        } else {
            $ph = implode(', ', array_fill(0, count($cols), '?'));
            $sql = 'INSERT OR REPLACE INTO deployment_runs (' . implode(', ', $cols) . ') VALUES (' . $ph . ')';
        }
        $pdo->prepare($sql)->execute($values);
    } catch (Throwable $e) {
        // Disk run log remains authoritative if the DB write fails mid-upgrade.
    }
}

function oxyfitDeploymentRecordRelease(?PDO $pdo, array $release, array $opts = []): void {
    if (!$pdo instanceof PDO) return;
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $exists = $driver === 'sqlite'
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='deployment_releases'")->fetchColumn()
            : $pdo->query("SHOW TABLES LIKE 'deployment_releases'")->fetchColumn();
        if (!$exists) return;
        $now = date('c');
        $pdo->prepare("UPDATE deployment_releases SET status = 'superseded', deactivatedAt = ? WHERE status = 'active'")->execute([$now]);
        $sql = $driver === 'mysql'
            ? "INSERT INTO deployment_releases (id, version, ecosystemRelease, packageChecksum, backupId, previousReleaseId, status, activatedAt, metadataJson, createdAt) VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?, ?) ON DUPLICATE KEY UPDATE status = 'active', activatedAt = VALUES(activatedAt)"
            : "INSERT OR REPLACE INTO deployment_releases (id, version, ecosystemRelease, packageChecksum, backupId, previousReleaseId, status, activatedAt, metadataJson, createdAt) VALUES (?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)";
        $pdo->prepare($sql)->execute([
            (string)$release['releaseId'],
            (string)($release['version'] ?? ''),
            (string)($release['ecosystemRelease'] ?? ''),
            (string)($release['packageChecksum'] ?? ''),
            (string)($release['backupId'] ?? ''),
            (string)($release['previousReleaseId'] ?? ''),
            $now,
            json_encode(oxyfitDeploymentSanitizeData($release['metadata'] ?? []), JSON_UNESCAPED_SLASHES),
            $now,
        ]);
    } catch (Throwable $e) {}
}

function oxyfitDeploymentListRuns(array $opts = []): array {
    $dir = oxyfitDeploymentStoragePath('runs', $opts);
    $out = [];
    if (!is_dir($dir)) return [];
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        if (basename($file) === 'latest.json') continue;
        $run = oxyfitDeploymentReadJson($file);
        if (!is_array($run)) continue;
        $out[] = [
            'id' => (string)($run['id'] ?? ''),
            'mode' => (string)($run['mode'] ?? 'upgrade'),
            'status' => (string)($run['status'] ?? ''),
            'fromVersion' => (string)($run['fromVersion'] ?? ''),
            'toVersion' => (string)($run['toVersion'] ?? ''),
            'startedAt' => (string)($run['startedAt'] ?? ''),
            'finishedAt' => (string)($run['finishedAt'] ?? ''),
            'summary' => (string)($run['summary'] ?? ''),
            'errorMessage' => (string)($run['errorMessage'] ?? ''),
            'requiresRecovery' => !empty($run['requiresRecovery']),
            'backupId' => (string)($run['backupId'] ?? ''),
            'previousReleaseId' => (string)($run['previousReleaseId'] ?? ''),
            'steps' => array_map(function ($s) {
                return [
                    'id' => (string)($s['id'] ?? ''),
                    'label' => (string)($s['label'] ?? ''),
                    'status' => (string)($s['status'] ?? ''),
                    'detail' => (string)($s['detail'] ?? ''),
                    'at' => (string)($s['at'] ?? ''),
                ];
            }, (array)($run['steps'] ?? [])),
            'rollback' => is_array($run['rollback'] ?? null) ? $run['rollback'] : [],
        ];
    }
    usort($out, fn($a, $b) => strcmp($b['startedAt'], $a['startedAt']));
    return $out;
}

function oxyfitDeploymentLoadRun(string $runId, array $opts = []): ?array {
    if (!oxyfitDeploymentValidateId($runId)) return null;
    return oxyfitDeploymentReadJson(oxyfitDeploymentStoragePath('runs/' . $runId . '.json', $opts));
}

function oxyfitDeploymentListReleases(array $opts = []): array {
    $dir = oxyfitDeploymentStoragePath('releases', $opts);
    $out = [];
    if (!is_dir($dir)) return [];
    foreach (glob($dir . '/*/manifest.json') ?: [] as $manifestFile) {
        $manifest = oxyfitDeploymentReadJson($manifestFile);
        if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'oxyfit-release-snapshot-v1') continue;
        $releaseId = (string)($manifest['releaseId'] ?? basename(dirname($manifestFile)));
        if (!oxyfitDeploymentValidateId($releaseId)) continue;
        $out[] = [
            'releaseId' => $releaseId,
            'createdAt' => (string)($manifest['createdAt'] ?? ''),
            'appVersion' => (string)($manifest['appVersion'] ?? ''),
            'ecosystemRelease' => (string)($manifest['ecosystemRelease'] ?? ''),
            'fileCount' => (int)($manifest['fileCount'] ?? 0),
            'verified' => is_file(dirname($manifestFile) . '/manifest.json'),
        ];
    }
    usort($out, fn($a, $b) => strcmp($b['createdAt'], $a['createdAt']));
    return $out;
}

/** Clears PHP's compiled-code cache so the new release files are used immediately. */
function oxyfitDeploymentResetCaches(): array {
    if (function_exists('opcache_get_status') && function_exists('opcache_reset')) {
        $st = @opcache_get_status(false);
        if (is_array($st) && !empty($st['opcache_enabled'])) {
            return ['reset' => @opcache_reset(), 'detail' => 'PHP OPcache reset; browser assets are versioned by build.'];
        }
    }
    return ['reset' => false, 'detail' => 'PHP OPcache not enabled; browser assets are versioned by build.'];
}

/**
 * Per-organisation post-migration checks. All organisations share one schema, so schema migrations
 * apply to every tenant at once; this verifies each tenant's own records are consistent afterwards.
 */
function oxyfitDeploymentTenantMigrationStatus(?PDO $pdo): array {
    if (!$pdo) return [];
    $out = [];
    try {
        $insts = $pdo->query("SELECT id, name, status FROM institutions ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $count = function (string $sql, array $p) use ($pdo): ?int {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($p);
            return (int)$st->fetchColumn();
        } catch (Throwable $e) {
            return null;
        }
    };
    foreach ($insts as $i) {
        $id = (string)$i['id'];
        $checks = [
            'branches' => $count("SELECT COUNT(*) FROM branches WHERE institutionId = ?", [$id]),
            'administrators' => $count("SELECT COUNT(*) FROM users WHERE institutionId = ? AND LOWER(role) IN ('admin','tenant_admin') AND LOWER(COALESCE(status, 'active')) = 'active'", [$id]),
            'messageTemplates' => $count("SELECT COUNT(*) FROM message_templates WHERE institutionId = ?", [$id]),
        ];
        $issues = [];
        if (($checks['branches'] ?? 0) < 1) $issues[] = 'No branch';
        if (($checks['administrators'] ?? 0) < 1) $issues[] = 'No active administrator';
        if ($checks['messageTemplates'] === null) $issues[] = 'Message templates table unavailable';
        $out[] = ['institutionId' => $id, 'name' => (string)($i['name'] ?? $id), 'status' => (string)($i['status'] ?? ''), 'checks' => $checks, 'issues' => $issues, 'ok' => empty($issues)];
    }
    return $out;
}

function oxyfitDeploymentDeployUpload(string $uploadId, array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    $storage = oxyfitDeploymentEnsureStorage($opts);
    if (empty($storage['ok'])) return ['ok' => false, 'status' => 'failed', 'error' => $storage['error'] ?? 'Deployment storage unavailable.'];
    $actor = is_array($opts['actor'] ?? null) ? $opts['actor'] : [];
    $actorId = (string)($actor['id'] ?? '');
    $actorUsername = (string)($actor['username'] ?? 'root');
    $state = oxyfitDeploymentDetectState($opts);
    if ($state['state'] === 'upgrade_in_progress' || !empty($state['activeLock'])) {
        return ['ok' => false, 'status' => 'blocked', 'error' => 'Another deployment is already in progress. Wait for it to finish.'];
    }
    if ($state['state'] === 'ambiguous' || $state['state'] === 'installation_incomplete' || $state['state'] === 'recovery_required') {
        return ['ok' => false, 'status' => 'blocked', 'error' => $state['message'], 'recommendedRecovery' => 'Review installation state and resolve conflicts before deploying.'];
    }
    $freshMode = ($state['state'] === 'not_installed' && !empty($opts['allowFreshInstall']));
    if ($state['state'] === 'not_installed' && !$freshMode) {
        return ['ok' => false, 'status' => 'blocked', 'error' => 'No existing installation was detected. Use the setup wizard for a fresh installation.'];
    }
    $runId = 'run_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $startedAt = date('c');
    $run = [
        'id' => $runId,
        'mode' => $freshMode ? 'fresh_install' : 'upgrade',
        'status' => 'running',
        'fromVersion' => (string)($state['versions']['appVersion'] ?? ''),
        'toVersion' => '',
        'schemaFrom' => (string)($state['versions']['schemaVersion'] ?? ''),
        'schemaTo' => '',
        'uploadId' => $uploadId,
        'packageChecksum' => '',
        'backupId' => '',
        'previousReleaseId' => '',
        'startedAt' => $startedAt,
        'finishedAt' => '',
        'actorId' => $actorId,
        'actorUsername' => $actorUsername,
        'summary' => '',
        'errorMessage' => '',
        'migrations' => [],
        'steps' => [],
        'rollback' => [],
        'requiresRecovery' => false,
        'createdAt' => $startedAt,
        'updatedAt' => $startedAt,
    ];
    $step = function (string $id, string $label, string $status, string $detail = '') use (&$run) {
        $now = date('c');
        $found = false;
        foreach ($run['steps'] as &$s) {
            if ($s['id'] === $id) {
                $s['status'] = $status;
                $s['detail'] = $detail;
                $s['at'] = $now;
                $found = true;
                break;
            }
        }
        unset($s);
        if (!$found) $run['steps'][] = ['id' => $id, 'label' => $label, 'status' => $status, 'detail' => $detail, 'at' => $now];
        $run['updatedAt'] = $now;
    };
    $lock = oxyfitDeploymentAcquireLock($runId, array_merge($opts, ['mode' => $run['mode']]));
    if (empty($lock['ok'])) {
        return ['ok' => false, 'status' => 'blocked', 'error' => $lock['error'] ?? 'Another deployment is already in progress.'];
    }
    oxyfitDeploymentAudit('deployment_started', 'Deployment started for uploaded release package.', ['runId' => $runId, 'uploadId' => $uploadId, 'fromVersion' => $run['fromVersion']], $actor, $opts);
    $stageDirToCleanup = '';
    $pdo = null;
    $switched = false;
    $newFiles = [];
    $snapshotId = '';
    $snapshotManifest = null;
    $migrationsApplied = false;
    $backupId = '';
    $preserveHashes = oxyfitDeploymentProtectedConfigHashes($opts);
    $persist = function () use (&$run, &$pdo, $opts) {
        oxyfitDeploymentPersistRun($pdo, $run, $opts);
    };
    try {
        $step('validate', 'Validate uploaded package', 'running', 'Checking archive integrity, path safety, release metadata and compatibility');
        $persist();
        $prep = oxyfitDeploymentPrepareStagedUpload($uploadId, array_merge($opts, ['stateCache' => $state]));
        if (empty($prep['ok'])) {
            $run['errorMessage'] = implode(' ', array_slice((array)($prep['errors'] ?? ['Package validation failed.']), 0, 4));
            $step('validate', 'Validate uploaded package', 'failed', $run['errorMessage']);
            $run['status'] = 'failed';
            $run['summary'] = 'Package rejected before any changes were made.';
            $run['finishedAt'] = date('c');
            $persist();
            return ['ok' => false, 'runId' => $runId, 'status' => 'failed', 'error' => $run['errorMessage'], 'steps' => $run['steps']];
        }
        $stageDirToCleanup = (string)$prep['stageDir'];
        $validation = $prep['validation'];
        $staged = $prep['staged'];
        $catalog = $prep['catalog'];
        $run['toVersion'] = (string)$staged['release']['appVersion'];
        $run['packageChecksum'] = (string)$validation['sha256'];
        $step('validate', 'Validate uploaded package', 'completed', 'Version ' . $run['toVersion'] . ' validated (' . (int)$validation['fileCount'] . ' files)');

        if ($freshMode) {
            // Fresh-install package deployment: stage validated files into a clean app root,
            // preserving installer bootstrap files and never touching any database.
            $step('backup', 'Verified pre-deployment backup', 'skipped', 'Fresh installation has no customer database or uploads to back up yet.');
            $step('migrations', 'Database migrations', 'skipped', 'Run the setup wizard after files are installed to create the database.');
            $step('switch', 'Switch release files', 'running', 'Installing validated release files');
            $persist();
            $snapshotId = 'rel_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
            $freshSnapshot = oxyfitDeploymentSnapshotRelease($snapshotId, $opts);
            if (empty($freshSnapshot['ok'])) throw new RuntimeException('Pre-install release snapshot failed: ' . (string)($freshSnapshot['error'] ?? 'unknown error'));
            $run['previousReleaseId'] = $snapshotId;
            // Pass exact extracted file list from archive validation (non-dir entries).
            $stagedFileRels = [];
            foreach ((array)($validation['archive'] ?? []) as $entry) {
                if (empty($entry['dir'])) $stagedFileRels[] = (string)$entry['path'];
            }
            $run['installedFiles'] = $stagedFileRels;
            $apply = oxyfitDeploymentApplyStagedRelease($stageDirToCleanup, $stagedFileRels, null, $opts);
            if (empty($apply['ok'])) throw new RuntimeException((string)($apply['error'] ?? 'Could not install release files.'));
            $newFiles = $apply['created'] ?? [];
            foreach (['uploads', 'backups'] as $runtimeDir) {
                $dirPath = $root . '/' . $runtimeDir;
                if (!is_dir($dirPath)) {
                    @mkdir($dirPath, 0755, true);
                    $newFiles[] = $runtimeDir;
                }
            }
            $switched = true;
            $step('switch', 'Switch release files', 'completed', count($apply['written']) . ' file(s) installed');
            $step('health', 'Post-deploy health checks', 'running', 'Checking installed release files');
            $persist();
            $health = oxyfitDeploymentHealthCheck(array_merge($opts, ['skipDatabase' => true, 'expectVersion' => $run['toVersion']]));
            if (empty($health['ok'])) {
                throw new RuntimeException('Fresh install health check failed: ' . implode(' ', array_slice($health['errors'], 0, 3)));
            }
            $switched = false;
            $step('health', 'Post-deploy health checks', 'completed', 'Release files healthy; setup wizard required to complete database installation');
            $run['status'] = 'completed';
            $run['summary'] = 'Release files installed for fresh installation. Complete the setup wizard to configure the database and administrator account.';
            $run['finishedAt'] = date('c');
            $run['migrations'] = ['applied' => [], 'skipped' => [], 'freshInstall' => true];
            $run['rollback'] = [
                'performed' => false,
                'available' => true,
                'previousReleaseId' => $snapshotId,
                'databaseRestored' => false,
                'note' => 'No database or customer data existed before fresh installation.',
            ];
            $persist();
            $meta = oxyfitDeploymentLoadUploadMeta($uploadId, $opts);
            if ($meta) {
                $meta['status'] = 'deployed';
                $meta['deployedAt'] = date('c');
                $meta['runId'] = $runId;
                oxyfitDeploymentSaveUploadMeta($uploadId, $meta, $opts);
            }
            if ($stageDirToCleanup !== '') oxyfitDeploymentRemoveTree($stageDirToCleanup);
            oxyfitDeploymentAudit('deployment_completed', $run['summary'], ['runId' => $runId, 'mode' => 'fresh_install', 'version' => $run['toVersion'], 'previousReleaseId' => $snapshotId], $actor, $opts);
            return ['ok' => true, 'runId' => $runId, 'status' => 'completed', 'message' => $run['summary'], 'steps' => $run['steps'], 'version' => $run['toVersion'], 'freshInstall' => true, 'previousReleaseId' => $snapshotId, 'rollback' => $run['rollback']];
        }

        $conn = oxyfitDeploymentConnect($opts);
        $pdo = $conn['pdo'];
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('Database connection failed: ' . (string)($conn['error'] ?? 'database unavailable'));
        }
        $compat = oxyfitDeploymentRuntimeCompatibility(array_merge($opts, ['requiredBytes' => ((int)$validation['totalBytes']) * 2 + 20 * 1024 * 1024]));
        if (empty($compat['ok'])) {
            throw new RuntimeException('Compatibility check failed: ' . implode(' ', $compat['errors']));
        }
        // Pre-flight migration state: stop on blocking/interrupted states before backup or changes.
        $pendingView = oxyfitDeploymentPendingMigrations($pdo, $catalog, $opts);
        if (!empty($pendingView['errors'])) {
            throw new RuntimeException('Migration catalog validation failed: ' . implode(' ', $pendingView['errors']));
        }
        $blockingMigrations = [];
        foreach ($pendingView['pending'] as $m) if (!empty($m['blocking'])) $blockingMigrations[] = $m['id'] . ' (' . $m['reason'] . ')';
        if (!empty($blockingMigrations)) {
            throw new RuntimeException('Migration state requires administrator recovery review: ' . implode('; ', $blockingMigrations));
        }

        $step('backup', 'Verified pre-deployment backup', 'running', 'Backing up database, configuration/secrets and uploads');
        $persist();
        $backup = oxyfitDeploymentBackupCreate(array_merge($opts, [
            'runId' => $runId,
            'backupType' => 'pre_deploy',
            'actorUsername' => $actorUsername,
            'pdo' => $pdo,
        ]));
        if (empty($backup['ok'])) {
            throw new RuntimeException('Pre-deployment backup failed verification or could not be created: ' . (string)($backup['error'] ?? 'unknown error'));
        }
        $backupId = (string)$backup['backupId'];
        $run['backupId'] = $backupId;
        $backupVerify = oxyfitDeploymentVerifyBackup($backupId, $opts);
        if (empty($backupVerify['ok'])) {
            throw new RuntimeException('Pre-deployment backup failed independent verification: ' . implode(' ', $backupVerify['errors']));
        }
        $step('backup', 'Verified pre-deployment backup', 'completed', 'Verified backup created (database, config/secrets, uploads, release metadata)');

        $step('snapshot', 'Snapshot current release', 'running', 'Preserving current application code for safe rollback');
        $persist();
        $snapshotId = 'rel_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $snapshot = oxyfitDeploymentSnapshotRelease($snapshotId, $opts);
        if (empty($snapshot['ok'])) throw new RuntimeException('Current release snapshot failed: ' . (string)($snapshot['error'] ?? 'unknown error'));
        $snapshotManifest = $snapshot['manifest'];
        $run['previousReleaseId'] = $snapshotId;
        $step('snapshot', 'Snapshot current release', 'completed', 'Previous release code snapshotted safely outside the webroot');

        $step('migrations', 'Database migrations', 'running', 'Running versioned non-destructive migrations');
        $persist();
        $mig = oxyfitDeploymentRunMigrations($pdo, $catalog, [
            'runId' => $runId,
            'actor' => $actorUsername,
            'autoBootstrapRegistry' => true,
        ]);
        $run['migrations'] = $mig;
        $run['schemaTo'] = (string)($mig['schemaVersionAfter'] ?? '');
        $migrationsApplied = !empty($mig['applied']) || !empty($mig['completedInRun']);
        if (empty($mig['success'])) {
            $run['status'] = 'failed';
            $run['errorMessage'] = (string)($mig['error'] ?? 'Migration failed.');
            $run['requiresRecovery'] = !empty($mig['requiresRecovery']) || !empty($mig['partial']);
            $run['summary'] = 'Deployment stopped during migrations. Live application code was not switched.';
            $step('migrations', 'Database migrations', 'failed', $run['errorMessage']);
            $run['finishedAt'] = date('c');
            $persist();
            oxyfitDeploymentAudit('deployment_failed', $run['summary'], ['runId' => $runId, 'stage' => 'migrations', 'requiresRecovery' => $run['requiresRecovery']], $actor, $opts);
            if ($stageDirToCleanup !== '') oxyfitDeploymentRemoveTree($stageDirToCleanup);
            return [
                'ok' => false,
                'runId' => $runId,
                'status' => 'failed',
                'error' => $run['errorMessage'],
                'requiresRecovery' => $run['requiresRecovery'],
                'backupId' => $backupId,
                'recommendedRecovery' => $run['requiresRecovery']
                    ? 'Automatic changes are paused. Administrator review is required using the verified backup and migration status; live code was not switched.'
                    : 'No live code was switched. Resolve the migration error and retry the upgrade safely.',
                'steps' => $run['steps'],
                'migrations' => $mig,
            ];
        }
        $step('migrations', 'Database migrations', 'completed', count($mig['applied'] ?? []) . ' migration(s) applied, ' . count($mig['skipped'] ?? []) . ' already current');

        $step('switch', 'Switch release files', 'running', 'Applying validated staged release while preserving protected files');
        $persist();
        $stagedFileRels = [];
        foreach ((array)($validation['archive'] ?? []) as $entry) {
            if (empty($entry['dir'])) $stagedFileRels[] = (string)$entry['path'];
        }
        $run['installedFiles'] = $stagedFileRels;
        $apply = oxyfitDeploymentApplyStagedRelease($stageDirToCleanup, $stagedFileRels, $snapshotManifest, $opts);
        $newFiles = $apply['created'] ?? [];
        if (empty($apply['ok'])) {
            // Attempt immediate code rollback.
            $rollback = oxyfitDeploymentRestoreReleaseSnapshot($snapshotId, $newFiles, $opts);
            $prevHealth = oxyfitDeploymentHealthCheck(array_merge($opts, ['expectVersion' => $run['fromVersion'], 'pdo' => $pdo, 'catalog' => oxyfitDeploymentMigrationCatalog(null, $opts)]));
            $run['rollback'] = [
                'performed' => true,
                'reason' => 'Release file switch failed',
                'previousReleaseId' => $snapshotId,
                'restored' => !empty($rollback['ok']),
                'previousHealthy' => !empty($prevHealth['ok']),
                'databaseRestored' => false,
                'note' => 'Database backup was not restored automatically because newer transactions may exist.',
            ];
            $run['requiresRecovery'] = empty($rollback['ok']) || empty($prevHealth['ok']);
            $run['status'] = 'failed';
            $run['errorMessage'] = (string)($apply['error'] ?? 'Could not switch release files.');
            $run['summary'] = 'Release switch failed. Previous release code was restored automatically.';
            $step('switch', 'Switch release files', 'failed', $run['errorMessage']);
            $run['finishedAt'] = date('c');
            $persist();
            oxyfitDeploymentAudit('deployment_rollback', $run['summary'], ['runId' => $runId, 'rollback' => $run['rollback']], $actor, $opts);
            if ($stageDirToCleanup !== '') oxyfitDeploymentRemoveTree($stageDirToCleanup);
            return ['ok' => false, 'runId' => $runId, 'status' => 'failed', 'error' => $run['errorMessage'], 'rollback' => $run['rollback'], 'requiresRecovery' => $run['requiresRecovery'], 'backupId' => $backupId, 'steps' => $run['steps']];
        }
        $switched = true;
        $step('switch', 'Switch release files', 'completed', count($apply['written'] ?? []) . ' file(s) updated, ' . count($apply['preserved'] ?? []) . ' protected file(s) preserved');

        $step('health', 'Post-deploy health checks', 'running', 'Verifying release files, database schema, migrations, protected files and runtime compatibility');
        $persist();
        $health = oxyfitDeploymentHealthCheck(array_merge($opts, [
            'expectVersion' => $run['toVersion'],
            'pdo' => $pdo,
            'catalog' => $catalog,
            'expectedConfigHashes' => $preserveHashes,
        ]));
        if (empty($health['ok'])) {
            $step('health', 'Post-deploy health checks', 'failed', implode(' ', array_slice($health['errors'], 0, 3)));
            $rollback = oxyfitDeploymentRestoreReleaseSnapshot($snapshotId, $newFiles, $opts);
            $previousCatalog = oxyfitDeploymentMigrationCatalog(null, $opts);
            $prevHealth = oxyfitDeploymentHealthCheck(array_merge($opts, [
                'expectVersion' => $run['fromVersion'],
                'pdo' => $pdo,
                'catalog' => $previousCatalog,
                'expectedConfigHashes' => $preserveHashes,
            ]));
            $rollbackOk = !empty($rollback['ok']);
            $prevOk = !empty($prevHealth['ok']);
            if ($rollbackOk) $switched = false;
            $run['rollback'] = [
                'performed' => true,
                'reason' => 'Post-deploy health check failed',
                'previousReleaseId' => $snapshotId,
                'restored' => $rollbackOk,
                'previousHealthy' => $prevOk,
                'databaseRestored' => false,
                'migrationsApplied' => $migrationsApplied,
                'note' => 'Previous release code restored and health-checked. Database backup was not restored automatically because newer customer transactions may exist.',
            ];
            $run['requiresRecovery'] = !$rollbackOk || !$prevOk;
            $run['status'] = 'failed';
            $run['errorMessage'] = 'Post-deploy health check failed: ' . implode(' ', array_slice($health['errors'], 0, 4));
            $run['summary'] = $rollbackOk && $prevOk
                ? 'Health check failed after switch; previous release code was restored and verified healthy.'
                : 'Health check failed and automatic code rollback needs administrator review.';
            $run['finishedAt'] = date('c');
            $persist();
            oxyfitDeploymentAudit('deployment_rollback', $run['summary'], ['runId' => $runId, 'rollback' => $run['rollback']], $actor, $opts);
            if ($stageDirToCleanup !== '') oxyfitDeploymentRemoveTree($stageDirToCleanup);
            return [
                'ok' => false,
                'runId' => $runId,
                'status' => 'failed',
                'error' => $run['errorMessage'],
                'rollback' => $run['rollback'],
                'requiresRecovery' => $run['requiresRecovery'],
                'backupId' => $backupId,
                'recommendedRecovery' => $run['requiresRecovery']
                    ? 'Administrator review required. Do not restore the database backup automatically; inspect transactions and migration status first.'
                    : 'Previous release is healthy. Resolve the health check failure and retry safely.',
                'steps' => $run['steps'],
            ];
        }
        $step('health', 'Post-deploy health checks', 'completed', 'Application, database schema, migrations and protected files healthy');

        $cache = oxyfitDeploymentResetCaches();
        $step('cache', 'Clear application caches', 'completed', $cache['detail']);
        $run['tenantStatus'] = oxyfitDeploymentTenantMigrationStatus($pdo);
        $attention = count(array_filter($run['tenantStatus'], static fn($t) => empty($t['ok'])));
        $step('tenants', 'Organisation migration status', 'completed', count($run['tenantStatus']) . ' organisation(s) checked' . ($attention ? ", {$attention} need attention" : ', all current'));

        // Record successful release metadata.
        $schemaVersion = (string)($mig['schemaVersionAfter'] ?? '');
        oxyfitDeploymentUpsertConfigValue($pdo, 'app_version_installed', (string)$run['toVersion']);
        if ($schemaVersion !== '') oxyfitDeploymentUpsertConfigValue($pdo, 'schema_version', $schemaVersion);
        oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_at', date('c'));
        oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_status', 'completed');
        $releaseId = 'rel_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        oxyfitDeploymentRecordRelease($pdo, [
            'releaseId' => $releaseId,
            'version' => $run['toVersion'],
            'ecosystemRelease' => (string)($staged['release']['ecosystemRelease'] ?? ''),
            'packageChecksum' => $run['packageChecksum'],
            'backupId' => $backupId,
            'previousReleaseId' => $snapshotId,
            'metadata' => [
                'fromVersion' => $run['fromVersion'],
                'schemaVersion' => $schemaVersion,
                'migrationsApplied' => $mig['applied'] ?? [],
            ],
        ], $opts);
        oxyfitDeploymentRecordPlatformVersion($pdo, (string)$run['fromVersion'], (string)$run['toVersion'], (array)($staged['release'] ?? []), $opts);
        $run['status'] = 'completed';
        $run['finishedAt'] = date('c');
        $run['summary'] = 'Deployment completed successfully. Version ' . $run['toVersion'] . ' is active with verified backup and applied migrations.';
        $run['rollback'] = [
            'performed' => false,
            'available' => true,
            'previousReleaseId' => $snapshotId,
            'backupId' => $backupId,
            'note' => 'Previous release snapshot and verified backup are retained for explicit recovery if needed.',
        ];
        $persist();
        $meta = oxyfitDeploymentLoadUploadMeta($uploadId, $opts);
        if ($meta) {
            $meta['status'] = 'deployed';
            $meta['deployedAt'] = date('c');
            $meta['runId'] = $runId;
            oxyfitDeploymentSaveUploadMeta($uploadId, $meta, $opts);
        }
        oxyfitDeploymentAudit('deployment_completed', $run['summary'], [
            'runId' => $runId,
            'fromVersion' => $run['fromVersion'],
            'toVersion' => $run['toVersion'],
            'backupId' => $backupId,
            'previousReleaseId' => $snapshotId,
        ], $actor, $opts);
        if ($stageDirToCleanup !== '') oxyfitDeploymentRemoveTree($stageDirToCleanup);
        return [
            'ok' => true,
            'runId' => $runId,
            'status' => 'completed',
            'message' => $run['summary'],
            'fromVersion' => $run['fromVersion'],
            'toVersion' => $run['toVersion'],
            'backupId' => $backupId,
            'previousReleaseId' => $snapshotId,
            'migrations' => $mig,
            'health' => $health,
            'steps' => $run['steps'],
            'rollback' => $run['rollback'],
        ];
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $run['status'] = 'failed';
        $run['errorMessage'] = $msg;
        $run['finishedAt'] = date('c');
        $run['summary'] = $run['summary'] !== '' ? $run['summary'] : 'Deployment failed before completion.';
        if ($switched && $snapshotId !== '') {
            $rollback = oxyfitDeploymentRestoreReleaseSnapshot($snapshotId, $newFiles, $opts);
            $run['rollback'] = [
                'performed' => true,
                'reason' => 'Unexpected deployment error after release switch',
                'previousReleaseId' => $snapshotId,
                'restored' => !empty($rollback['ok']),
                'databaseRestored' => false,
                'note' => 'Database backup was not restored automatically.',
            ];
            if (empty($rollback['ok'])) $run['requiresRecovery'] = true;
        } elseif ($migrationsApplied) {
            $run['requiresRecovery'] = true;
        }
        $persist();
        oxyfitDeploymentAudit('deployment_failed', $run['summary'] . ' ' . $msg, ['runId' => $runId, 'error' => $msg, 'requiresRecovery' => !empty($run['requiresRecovery'])], $actor, $opts);
        if ($stageDirToCleanup !== '') oxyfitDeploymentRemoveTree($stageDirToCleanup);
        return [
            'ok' => false,
            'runId' => $runId,
            'status' => 'failed',
            'error' => $msg,
            'requiresRecovery' => !empty($run['requiresRecovery']),
            'backupId' => $backupId,
            'rollback' => $run['rollback'] ?? [],
            'steps' => $run['steps'],
            'recommendedRecovery' => !empty($run['requiresRecovery'])
                ? 'Administrator review is required before further automatic changes. Inspect the recorded failure and verified backup.'
                : 'No release switch remained. Resolve the reported failure and retry safely.',
        ];
    } finally {
        oxyfitDeploymentReleaseLock($runId);
    }
}

/**
 * Keep the platform version history and release-notes metadata aligned with the
 * version activated by a verified deployment. This is additive/idempotent and
 * never touches existing release history rows.
 */
function oxyfitDeploymentRecordPlatformVersion(PDO $pdo, string $fromVersion, string $toVersion, array $release = [], array $opts = []): void {
    $toVersion = ltrim(trim($toVersion), 'vV');
    $fromVersion = ltrim(trim($fromVersion), 'vV');
    if ($toVersion === '') return;
    try {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $exists = $driver === 'sqlite'
            ? $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='version_history'")->fetchColumn()
            : $pdo->query("SHOW TABLES LIKE 'version_history'")->fetchColumn();
        if ($exists) {
            $check = $pdo->prepare('SELECT id FROM version_history WHERE version = ? LIMIT 1');
            $check->execute([$toVersion]);
            if (!$check->fetchColumn()) {
                $actor = (string)($opts['actorUsername'] ?? (is_array($opts['actor'] ?? null) ? ($opts['actor']['username'] ?? '') : ''));
                if ($actor === '') $actor = 'auto-upgrade';
                $now = date('c');
                $title = 'Platform upgraded to v' . $toVersion;
                $notes = $fromVersion !== '' && $fromVersion !== $toVersion
                    ? "Verified deployment upgraded OxyFit from v{$fromVersion} to v{$toVersion}."
                    : "Verified deployment activated OxyFit v{$toVersion}.";
                $eco = trim((string)($release['ecosystemRelease'] ?? ''));
                if ($eco !== '') $notes .= " Ecosystem release {$eco}.";
                $pdo->prepare("INSERT INTO version_history (id, version, title, notes, releasedBy, releasedAt) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute(['ver_' . str_replace('.', '_', $toVersion), $toVersion, $title, $notes, $actor, $now]);
            }
        }
    } catch (Throwable $e) {
        // Version history bookkeeping must never fail an otherwise verified deployment.
    }
    try {
        $root = oxyfitDeploymentRoot($opts);
        $notesFile = $root . '/config/release_notes.json';
        if (is_file($notesFile) && is_writable($notesFile)) {
            $current = json_decode((string)@file_get_contents($notesFile), true);
            if (!is_array($current) || ltrim((string)($current['version'] ?? ''), 'vV') !== $toVersion) {
                $updates = [];
                if ($fromVersion !== '' && $fromVersion !== $toVersion) $updates[] = "Upgraded from v{$fromVersion} to v{$toVersion} through the verified deployment workflow.";
                else $updates[] = "Activated platform release v{$toVersion} through the verified deployment workflow.";
                $eco = trim((string)($release['ecosystemRelease'] ?? ''));
                if ($eco !== '') $updates[] = "Ecosystem release {$eco}.";
                $payload = [
                    'version' => $toVersion,
                    'title' => 'Platform release v' . $toVersion,
                    'updates' => $updates,
                    'releasedAt' => date('c'),
                ];
                @file_put_contents($notesFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
    } catch (Throwable $e) {
        // Release-notes metadata is best-effort and never blocks deployment.
    }
}

/**
 * Return validated uploaded release packages that are newer than the currently
 * installed version and can be considered for safe automatic upgrade.
 */
function oxyfitDeploymentUpgradeCandidates(array $opts = []): array {
    $state = oxyfitDeploymentDetectState($opts);
    if (empty($state['safeToUpgrade']) || !empty($state['activeLock']) || !empty($state['staleLock']) || !empty($state['requiresAdminReview'])) return [];
    if (!in_array((string)($state['state'] ?? ''), ['existing_installation', 'upgrade_available', 'upgrade_completed'], true)) return [];
    $current = ltrim(trim((string)($state['versions']['appVersion'] ?? '')), 'vV');
    if ($current === '') return [];
    $candidates = [];
    foreach (oxyfitDeploymentListUploads($opts) as $u) {
        if (empty($u['zipPresent']) || ($u['status'] ?? '') === 'deployed') continue;
        $ver = ltrim(trim((string)($u['version'] ?? '')), 'vV');
        if ($ver === '' || !version_compare($ver, $current, '>')) continue;
        $u['version'] = $ver;
        $candidates[] = $u;
    }
    usort($candidates, function ($a, $b) {
        $cmp = version_compare((string)$b['version'], (string)$a['version']);
        if ($cmp !== 0) return $cmp;
        return strcmp((string)($b['uploadedAt'] ?? ''), (string)($a['uploadedAt'] ?? ''));
    });
    return $candidates;
}

/** The active ROOT account recorded as the package uploader, or null. */
function oxyfitDeploymentRootUploader(string $uploadId, array $opts = []): ?array {
    $meta = oxyfitDeploymentLoadUploadMeta($uploadId, $opts) ?: [];
    $uid = (string)($meta['uploadedById'] ?? '');
    if ($uid === '') return null;
    $pdo = $opts['pdo'] ?? null;
    if (!$pdo instanceof PDO) {
        $conn = oxyfitDeploymentConnect($opts);
        $pdo = $conn['pdo'] ?? null;
    }
    if (!$pdo instanceof PDO) return null;
    try {
        $st = $pdo->prepare("SELECT id, username, role, status FROM users WHERE id = ? LIMIT 1");
        $st->execute([$uid]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return null;
    }
    if (!$u || strtolower((string)($u['status'] ?? 'active')) !== 'active') return null;
    if (!in_array(strtolower((string)$u['role']), ['root', 'super_admin'], true)) return null;
    return ['id' => (string)$u['id'], 'username' => (string)$u['username'], 'role' => (string)$u['role']];
}

/**
 * Always-auto-upgrade: automatically preview and apply the newest validated
 * uploaded release package when the installation is healthy and the full safe
 * deployment checks pass. Blocked/failed states are left for administrator
 * review; no destructive action or automatic database restore is ever taken.
 */
function oxyfitDeploymentAutoUpgrade(array $opts = []): array {
    $state = oxyfitDeploymentDetectState($opts);
    $current = (string)($state['versions']['effectiveVersion'] ?? ($state['versions']['appVersion'] ?? ''));
    if (!empty($state['activeLock'])) {
        return ['ok' => false, 'status' => 'skipped', 'autoUpgrade' => true, 'message' => 'A deployment is already in progress.'];
    }
    if (empty($state['safeToUpgrade']) || !empty($state['requiresAdminReview']) || !empty($state['staleLock'])) {
        return ['ok' => false, 'status' => 'skipped', 'autoUpgrade' => true, 'message' => 'Installation state requires administrator review; automatic upgrade skipped.'];
    }
    $candidates = oxyfitDeploymentUpgradeCandidates($opts);
    if (empty($candidates)) {
        return ['ok' => true, 'status' => 'up_to_date', 'autoUpgrade' => true, 'currentVersion' => $current, 'message' => 'No newer validated release package is waiting to be applied.'];
    }
    $candidate = $candidates[0];
    $uploadId = (string)$candidate['uploadId'];
    $preview = oxyfitDeploymentPreviewUpload($uploadId, $opts);
    if (empty($preview['ok']) || empty($preview['canDeploy'])) {
        $reason = !empty($preview['errors'])
            ? implode(' ', array_slice(array_map('strval', (array)$preview['errors']), 0, 3))
            : 'Blocking deployment checks require administrator review.';
        return [
            'ok' => false,
            'status' => 'blocked',
            'autoUpgrade' => true,
            'uploadId' => $uploadId,
            'version' => (string)$candidate['version'],
            'blocking' => $preview['blocking'] ?? [],
            'message' => 'Automatic upgrade paused before changes: ' . $reason,
        ];
    }
    $pkgVersion = (string)($preview['package']['version'] ?? $candidate['version']);
    if ($current !== '' && !version_compare($pkgVersion, $current, '>')) {
        return ['ok' => true, 'status' => 'up_to_date', 'autoUpgrade' => true, 'currentVersion' => $current, 'message' => 'Package is not newer than the installed version.'];
    }
    // Only ROOT initiates upgrades: an automatic run applies a package only on behalf of the active
    // ROOT account that uploaded it (upload requires ROOT and step-up re-authentication).
    $uploader = oxyfitDeploymentRootUploader($uploadId, $opts);
    if ($uploader === null) {
        return [
            'ok' => false,
            'status' => 'blocked',
            'autoUpgrade' => true,
            'uploadId' => $uploadId,
            'version' => (string)$candidate['version'],
            'message' => 'Automatic upgrade paused: the package has no recorded active ROOT uploader. A ROOT user must deploy it from the deployment console.',
        ];
    }
    $deployOpts = array_merge($opts, ['confirmUpgrade' => true, 'autoUpgrade' => true]);
    $deployOpts['actor'] = $uploader + ['initiatedVia' => 'auto_upgrade'];
    $deployOpts['actorUsername'] = (string)$uploader['username'];
    $res = oxyfitDeploymentDeployUpload($uploadId, $deployOpts);
    $res['autoUpgrade'] = true;
    $res['uploadId'] = $uploadId;
    $res['fromVersion'] = $res['fromVersion'] ?? $current;
    $res['toVersion'] = $res['toVersion'] ?? $pkgVersion;
    return $res;
}

/**
 * Explicit, authorisation-gated restore of a previously snapshotted release.
 * Code is restored and health-checked; the database is never rolled back here.
 * The current release is snapshotted first so the restore itself is reversible.
 */
function oxyfitDeploymentRestoreRelease(string $releaseId, array $opts = []): array {
    if (!oxyfitDeploymentValidateId($releaseId)) {
        return ['ok' => false, 'error' => 'Release snapshot identifier is invalid.'];
    }
    $storage = oxyfitDeploymentEnsureStorage($opts);
    if (empty($storage['ok'])) return ['ok' => false, 'error' => $storage['error'] ?? 'Deployment storage unavailable.'];
    $state = oxyfitDeploymentDetectState($opts);
    if ($state['state'] === 'upgrade_in_progress' || !empty($state['activeLock'])) {
        return ['ok' => false, 'status' => 'blocked', 'error' => 'Another deployment or recovery operation is in progress.'];
    }
    if ($state['state'] === 'ambiguous') {
        return ['ok' => false, 'status' => 'blocked', 'error' => $state['message']];
    }
    $actor = is_array($opts['actor'] ?? null) ? $opts['actor'] : [];
    $verify = oxyfitDeploymentVerifyReleaseSnapshot($releaseId, $opts);
    if (empty($verify['ok'])) {
        return ['ok' => false, 'error' => 'Previous release snapshot failed verification: ' . implode(' ', array_slice($verify['errors'], 0, 3))];
    }
    $manifest = $verify['manifest'];
    $snapDir = (string)$manifest['_dir'];
    $snapRoot = $snapDir . '/files';
    $snapMeta = oxyfitDeploymentReadReleaseMeta($snapRoot);
    if (empty($snapMeta['valid'])) {
        return ['ok' => false, 'error' => 'Previous release snapshot is missing valid release metadata.'];
    }
    $required = ['index.php', 'setup.php', 'api/router.php', 'includes/db.php', 'includes/functions.php', 'includes/migrations.php', 'includes/deployment.php', 'includes/deployment_migrations.php', 'config/app.php'];
    $missing = [];
    foreach ($required as $rel) if (!is_file($snapRoot . '/' . $rel)) $missing[] = $rel;
    if (!empty($missing)) {
        return ['ok' => false, 'error' => 'Previous release snapshot is incomplete.'];
    }
    foreach (['index.php', 'api/router.php', 'includes/db.php', 'includes/functions.php', 'includes/deployment.php', 'config/app.php'] as $rel) {
        $lint = oxyfitDeploymentLintPhpFile($snapRoot . '/' . $rel, $opts);
        if (empty($lint['ok'])) return ['ok' => false, 'error' => 'Previous release snapshot failed PHP syntax validation.'];
    }
    $conn = oxyfitDeploymentConnect($opts);
    $pdo = $conn['pdo'];
    if (!$pdo instanceof PDO) {
        return ['ok' => false, 'error' => 'Database connection is unavailable; release restore requires database compatibility verification.'];
    }
    $targetCatalog = oxyfitDeploymentMigrationCatalog($snapRoot, $opts);
    if (!empty($targetCatalog)) {
        $catErrors = oxyfitDeploymentValidateMigrationCatalog($targetCatalog);
        if (!empty($catErrors)) return ['ok' => false, 'error' => 'Previous release migration catalog is invalid.'];
    }
    $runId = 'restore_release_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $lock = oxyfitDeploymentAcquireLock($runId, array_merge($opts, ['mode' => 'restore_release']));
    if (empty($lock['ok'])) return ['ok' => false, 'status' => 'blocked', 'error' => $lock['error'] ?? 'Another deployment is in progress.'];
    $preSnapId = '';
    $protectedHashes = oxyfitDeploymentProtectedConfigHashes($opts);
    $currentMeta = oxyfitDeploymentReadReleaseMeta(oxyfitDeploymentRoot($opts));
    try {
        // Preserve the current release so this explicit restore is itself reversible.
        $preSnapId = 'rel_pre_restore_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $preSnap = oxyfitDeploymentSnapshotRelease($preSnapId, $opts);
        if (empty($preSnap['ok'])) throw new RuntimeException('Could not snapshot the current release before restore.');

        // Determine files introduced by the currently active deployment so obsolete
        // new-release-only files can be removed safely.
        $createdByCurrent = [];
        $latest = oxyfitDeploymentReadJson(oxyfitDeploymentStoragePath('runs/latest.json', $opts));
        if (is_array($latest) && !empty($latest['installedFiles']) && is_array($latest['installedFiles'])) {
            $snapSet = [];
            foreach ((array)($manifest['files'] ?? []) as $f) {
                $snapSet[oxyfitDeploymentNormalizeRelativePath((string)($f['path'] ?? ''))] = true;
            }
            foreach ($latest['installedFiles'] as $rel) {
                $rel = oxyfitDeploymentNormalizeRelativePath((string)$rel);
                if ($rel !== '' && !isset($snapSet[$rel]) && !oxyfitDeploymentIsProtectedRelativePath($rel)) {
                    $createdByCurrent[] = $rel;
                }
            }
        }
        $restore = oxyfitDeploymentRestoreReleaseSnapshot($releaseId, $createdByCurrent, $opts);
        if (empty($restore['ok'])) {
            throw new RuntimeException('Could not restore previous release files: ' . (string)($restore['error'] ?? 'unknown error'));
        }
        $health = oxyfitDeploymentHealthCheck(array_merge($opts, [
            'expectVersion' => (string)$snapMeta['appVersion'],
            'pdo' => $pdo,
            'catalog' => $targetCatalog,
            'expectedConfigHashes' => $protectedHashes,
        ]));
        if (empty($health['ok'])) {
            $msg = 'Previous release health check failed: ' . implode(' ', array_slice($health['errors'], 0, 3));
            $revert = oxyfitDeploymentRestoreReleaseSnapshot($preSnapId, [], $opts);
            $revertHealth = oxyfitDeploymentHealthCheck(array_merge($opts, [
                'expectVersion' => (string)$currentMeta['appVersion'],
                'pdo' => $pdo,
                'expectedConfigHashes' => $protectedHashes,
            ]));
            $revertedOk = !empty($revert['ok']) && !empty($revertHealth['ok']);
            oxyfitDeploymentAudit('release_restore_failed', $msg, ['runId' => $runId, 'releaseId' => $releaseId, 'reverted' => $revertedOk], $actor, $opts);
            return [
                'ok' => false,
                'status' => 'failed',
                'error' => $msg,
                'restored' => false,
                'revertedToCurrent' => $revertedOk,
                'requiresRecovery' => !$revertedOk,
                'health' => $health,
                'recommendedRecovery' => $revertedOk
                    ? 'Current release was kept active. Resolve the reported compatibility issue before restoring an older release.'
                    : 'Administrator review required. Current release snapshot was preserved for manual recovery; database backup was not restored automatically.',
            ];
        }
        $restoredVersion = (string)$snapMeta['appVersion'];
        try {
            oxyfitDeploymentUpsertConfigValue($pdo, 'app_version_installed', $restoredVersion);
            oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_at', date('c'));
            oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_status', 'previous_release_restored');
        } catch (Throwable $e) {}
        $newReleaseId = 'rel_restored_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        oxyfitDeploymentRecordRelease($pdo, [
            'releaseId' => $newReleaseId,
            'version' => $restoredVersion,
            'ecosystemRelease' => (string)$snapMeta['ecosystemRelease'],
            'packageChecksum' => '',
            'backupId' => '',
            'previousReleaseId' => $preSnapId,
            'metadata' => [
                'restoredFromSnapshot' => $releaseId,
                'previousVersion' => (string)$currentMeta['appVersion'],
                'databaseRestored' => false,
            ],
        ], $opts);
        oxyfitDeploymentAudit('release_restored', 'Administrator restored previous release ' . $restoredVersion . ' with health verification.', [
            'runId' => $runId,
            'releaseId' => $releaseId,
            'preRestoreReleaseId' => $preSnapId,
            'fromVersion' => (string)$currentMeta['appVersion'],
            'toVersion' => $restoredVersion,
            'databaseRestored' => false,
        ], $actor, $opts);
        return [
            'ok' => true,
            'status' => 'completed',
            'releaseId' => $releaseId,
            'preRestoreReleaseId' => $preSnapId,
            'fromVersion' => (string)$currentMeta['appVersion'],
            'toVersion' => $restoredVersion,
            'restored' => true,
            'previousHealthy' => true,
            'databaseRestored' => false,
            'health' => $health,
            'message' => 'Previous release files were restored and verified healthy. The database was not rolled back; newer customer transactions are preserved.',
        ];
    } catch (Throwable $e) {
        $msg = 'Previous release restore failed: ' . $e->getMessage();
        $reverted = false;
        if ($preSnapId !== '' && is_file(oxyfitDeploymentStoragePath('releases/' . $preSnapId . '/manifest.json', $opts))) {
            $rev = oxyfitDeploymentRestoreReleaseSnapshot($preSnapId, [], $opts);
            $reverted = !empty($rev['ok']);
        }
        oxyfitDeploymentAudit('release_restore_failed', $msg, ['runId' => $runId, 'releaseId' => $releaseId, 'revertedToCurrent' => $reverted], $actor, $opts);
        return [
            'ok' => false,
            'status' => 'failed',
            'error' => $msg,
            'restored' => false,
            'revertedToCurrent' => $reverted,
            'previousReleaseId' => $preSnapId,
            'requiresRecovery' => !$reverted,
            'databaseRestored' => false,
            'recommendedRecovery' => $reverted
                ? 'Current release remains active. Review the failed restore log and retry after resolving the issue.'
                : 'Administrator review required. Database backup was not restored automatically.',
        ];
    } finally {
        oxyfitDeploymentReleaseLock($runId);
    }
}

/* =========================================================================
 * Explicit administrator-authorised overwrite repair & clean reset workflows
 * ========================================================================= */

function oxyfitDeploymentExplicitActorCheck(array $opts, string $operation): array {
    $actor = is_array($opts['actor'] ?? null) ? $opts['actor'] : [];
    $username = trim((string)($actor['username'] ?? ($opts['actorUsername'] ?? '')));
    $roleRaw = strtolower(trim((string)($actor['role'] ?? '')));
    $role = function_exists('normalizeRoleKey') ? normalizeRoleKey($roleRaw) : (in_array($roleRaw, ['root', 'super_admin', 'root_user', 'platform_admin'], true) ? 'root' : $roleRaw);
    if ($username === '' || $role !== 'root') {
        return ['ok' => false, 'error' => 'An authenticated platform administrator session is required for ' . $operation . '.'];
    }
    if (!isset($actor['role']) || $roleRaw === '') $actor['role'] = 'root';
    return ['ok' => true, 'actor' => $actor];
}

function oxyfitDeploymentExplicitPhraseCheck(array $opts, string $expected, string $operation): array {
    if (empty($opts['explicitAuthorised'])) {
        return ['ok' => false, 'error' => 'Explicit administrator authorisation is required for ' . $operation . '.'];
    }
    $phrase = (string)($opts['confirmationPhrase'] ?? '');
    if (!hash_equals($expected, $phrase)) {
        return ['ok' => false, 'error' => 'The typed confirmation phrase does not match. Type "' . $expected . '" exactly to authorise ' . $operation . '.'];
    }
    return ['ok' => true];
}

function oxyfitDeploymentListTableNames(PDO $pdo, string $driver): array {
    try {
        if ($driver === 'sqlite') {
            $rows = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $rows = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        }
        return array_values(array_map('strval', $rows ?: []));
    } catch (Throwable $e) {
        return [];
    }
}

function oxyfitDeploymentColumnMap(PDO $pdo, string $driver, array $tables): array {
    oxyfitDeploymentEnsureSchemaHelpers();
    $map = [];
    foreach ($tables as $table) {
        $name = strtolower((string)$table);
        if ($name === '') continue;
        $map[$name] = array_values(oxyfitDeploymentGetTableColumnsLite($pdo, (string)$table, $driver));
    }
    ksort($map);
    return $map;
}

function oxyfitDeploymentDropAllTables(PDO $pdo, string $driver): array {
    $tables = oxyfitDeploymentListTableNames($pdo, $driver);
    $dropped = [];
    if ($driver === 'sqlite') {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        try {
            $views = $pdo->query("SELECT name FROM sqlite_master WHERE type='view'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            foreach ($views as $view) {
                $quoted = '"' . str_replace('"', '""', (string)$view) . '"';
                $pdo->exec('DROP VIEW IF EXISTS ' . $quoted);
            }
            foreach ($tables as $table) {
                $quoted = '"' . str_replace('"', '""', $table) . '"';
                $pdo->exec('DROP TABLE IF EXISTS ' . $quoted);
                $dropped[] = $table;
            }
        } finally {
            try { $pdo->exec('PRAGMA foreign_keys = ON'); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'dropped' => $dropped, 'error' => null];
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ($tables as $table) {
            $quoted = oxyfitDeploymentQuoteIdentifier($table, 'mysql');
            $pdo->exec('DROP TABLE IF EXISTS ' . $quoted);
            $dropped[] = $table;
        }
    } finally {
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Throwable $e) {}
    }
    return ['ok' => true, 'dropped' => $dropped, 'error' => null];
}

function oxyfitDeploymentSchemaDiff(array $beforeCols, array $afterCols): array {
    $addedTables = [];
    $removedTables = [];
    $addedColumns = [];
    foreach ($afterCols as $table => $cols) {
        if (!isset($beforeCols[$table])) {
            $addedTables[] = $table;
        } else {
            $newCols = array_values(array_diff($cols, $beforeCols[$table]));
            foreach ($newCols as $col) $addedColumns[] = $table . '.' . $col;
        }
    }
    foreach ($beforeCols as $table => $cols) {
        if (!isset($afterCols[$table])) $removedTables[] = $table;
    }
    return [
        'addedTables' => $addedTables,
        'removedTables' => $removedTables,
        'addedColumns' => $addedColumns,
    ];
}

function oxyfitDeploymentWorkflowSteps(): array {
    return [
        'authorise' => 'Verify explicit administrator authorisation',
        'backup' => 'Create and independently verify safety backup',
        'migrate' => 'Apply non-destructive schema and migrations',
        'verify' => 'Verify schema, health and protected files',
    ];
}

function oxyfitDeploymentOverwriteRepair(array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    $storage = oxyfitDeploymentEnsureStorage($opts);
    if (empty($storage['ok'])) return ['ok' => false, 'status' => 'failed', 'error' => $storage['error'] ?? 'Deployment storage unavailable.'];
    $actorCheck = oxyfitDeploymentExplicitActorCheck($opts, 'overwrite repair');
    if (empty($actorCheck['ok'])) return ['ok' => false, 'status' => 'denied', 'error' => $actorCheck['error']];
    $phraseCheck = oxyfitDeploymentExplicitPhraseCheck($opts, 'REPAIR AND UPDATE', 'overwrite repair');
    if (empty($phraseCheck['ok'])) return ['ok' => false, 'status' => 'denied', 'error' => $phraseCheck['error']];
    $actor = $actorCheck['actor'];
    $state = oxyfitDeploymentDetectState($opts);
    if ($state['state'] === 'upgrade_in_progress' || !empty($state['activeLock'])) {
        return ['ok' => false, 'status' => 'blocked', 'error' => 'Another deployment, repair or reset operation is already in progress.'];
    }
    if (in_array((string)$state['state'], ['not_installed', 'ambiguous', 'installation_incomplete', 'recovery_required'], true)) {
        return ['ok' => false, 'status' => 'blocked', 'error' => (string)$state['message'], 'recommendedRecovery' => 'Review installation state and resolve blocking conditions before overwrite repair.'];
    }
    $conn = oxyfitDeploymentConnect($opts);
    $pdo = $conn['pdo'];
    if (!$pdo instanceof PDO) return ['ok' => false, 'status' => 'failed', 'error' => 'Database connection is unavailable for overwrite repair.'];
    $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $catalog = oxyfitDeploymentMigrationCatalog($root, $opts);
    $catalogErrors = oxyfitDeploymentValidateMigrationCatalog($catalog);
    if (!empty($catalogErrors)) {
        return ['ok' => false, 'status' => 'failed', 'error' => 'Migration catalog validation failed: ' . implode(' ', $catalogErrors)];
    }
    $runId = 'repair_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $startedAt = date('c');
    $run = [
        'id' => $runId,
        'mode' => 'repair',
        'status' => 'running',
        'fromVersion' => (string)($state['versions']['appVersion'] ?? ''),
        'toVersion' => (string)($state['versions']['appVersion'] ?? ''),
        'schemaFrom' => (string)($state['versions']['schemaVersion'] ?? ''),
        'schemaTo' => '',
        'uploadId' => '',
        'packageChecksum' => '',
        'backupId' => '',
        'previousReleaseId' => '',
        'startedAt' => $startedAt,
        'finishedAt' => '',
        'actorId' => (string)($actor['id'] ?? ''),
        'actorUsername' => (string)($actor['username'] ?? 'root'),
        'summary' => '',
        'errorMessage' => '',
        'migrations' => [],
        'steps' => [],
        'rollback' => [],
        'requiresRecovery' => false,
        'createdAt' => $startedAt,
        'updatedAt' => $startedAt,
    ];
    $step = function (string $id, string $label, string $status, string $detail = '') use (&$run): void {
        $now = date('c');
        foreach ($run['steps'] as &$s) {
            if ($s['id'] === $id) {
                $s['status'] = $status;
                $s['detail'] = $detail;
                $s['at'] = $now;
                unset($s);
                $run['updatedAt'] = $now;
                return;
            }
        }
        unset($s);
        $run['steps'][] = ['id' => $id, 'label' => $label, 'status' => $status, 'detail' => $detail, 'at' => $now];
        $run['updatedAt'] = $now;
    };
    $lock = oxyfitDeploymentAcquireLock($runId, array_merge($opts, ['mode' => 'repair']));
    if (empty($lock['ok'])) {
        return ['ok' => false, 'status' => 'blocked', 'error' => $lock['error'] ?? 'Another operation is already in progress.'];
    }
    $protectedHashes = oxyfitDeploymentProtectedConfigHashes($opts);
    $snapshotId = '';
    $codeApplied = false;
    $backup = null;
    $persist = function () use (&$run, $pdo, $opts): void {
        oxyfitDeploymentPersistRun($pdo, $run, $opts);
    };
    try {
        $step('authorise', 'Verify explicit administrator authorisation', 'completed', 'Authorised by ' . (string)$actor['username'] . ' with exact confirmation phrase');
        oxyfitDeploymentAudit('repair_started', 'Explicit administrator-authorised overwrite repair started.', ['runId' => $runId, 'fromVersion' => $run['fromVersion']], $actor, $opts);
        $beforeTables = oxyfitDeploymentListTableNames($pdo, $driver);
        $beforeCols = oxyfitDeploymentColumnMap($pdo, $driver, $beforeTables);

        $step('backup', 'Create and independently verify safety backup', 'running', 'Creating verified pre-repair backup of database, protected config, uploads and release metadata');
        $persist();
        $backup = oxyfitDeploymentBackupCreate(array_merge($opts, [
            'backupType' => 'pre_repair',
            'runId' => $runId,
            'actorUsername' => (string)$actor['username'],
        ]));
        if (empty($backup['ok'])) {
            throw new RuntimeException('Pre-repair safety backup failed: ' . (string)($backup['error'] ?? 'unknown error'));
        }
        $backupId = (string)$backup['backupId'];
        $run['backupId'] = $backupId;
        $verify = oxyfitDeploymentVerifyBackup($backupId, $opts);
        if (empty($verify['ok'])) {
            throw new RuntimeException('Pre-repair backup failed independent verification: ' . implode(' ', array_slice((array)($verify['errors'] ?? []), 0, 3)));
        }
        $step('backup', 'Create and independently verify safety backup', 'completed', 'Verified backup ' . $backupId . ' created before any changes');
        $persist();

        $snapshotId = 'rel_pre_repair_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $snapshot = oxyfitDeploymentSnapshotRelease($snapshotId, $opts);
        if (empty($snapshot['ok'])) throw new RuntimeException('Could not snapshot current release before repair: ' . (string)($snapshot['error'] ?? 'unknown error'));
        $run['previousReleaseId'] = $snapshotId;

        $step('migrate', 'Apply non-destructive schema and migrations', 'running', 'Applying versioned migrations and legacy schema gap sync without dropping customer data');
        $persist();
        $migrations = oxyfitDeploymentRunMigrations($pdo, $catalog, [
            'actor' => (string)$actor['username'],
            'runId' => $runId,
            'autoBootstrapRegistry' => true,
        ]);
        $run['migrations'] = [
            'success' => !empty($migrations['success']),
            'applied' => array_map(fn($m) => is_array($m) ? (string)($m['id'] ?? '') : (string)$m, (array)($migrations['applied'] ?? [])),
            'skipped' => array_map(fn($m) => is_array($m) ? (string)($m['id'] ?? '') : (string)$m, (array)($migrations['skipped'] ?? [])),
            'failed' => $migrations['failed'] ?? null,
        ];
        if (empty($migrations['success'])) {
            throw new RuntimeException((string)($migrations['error'] ?? 'Database migrations failed during overwrite repair.'));
        }
        require_once __DIR__ . '/migrations.php';
        $runDatabaseMigrationsExists = function_exists('runDatabaseMigrations');
        if ($runDatabaseMigrationsExists) {
            runDatabaseMigrations($pdo);
        }
        $step('migrate', 'Apply non-destructive schema and migrations', 'completed', count((array)($migrations['applied'] ?? [])) . ' versioned migration(s) applied; schema gaps synchronized');

        $filesWritten = 0;
        $filesPreserved = [];
        $staged = is_array($opts['stagedRelease'] ?? null) ? $opts['stagedRelease'] : [];
        if (!empty($staged['stageDir']) && is_dir((string)$staged['stageDir'])) {
            $stageDir = (string)$staged['stageDir'];
            $stagedFiles = isset($staged['files']) && is_array($staged['files']) ? $staged['files'] : [];
            if (empty($stagedFiles)) {
                foreach (oxyfitDeploymentListFiles($stageDir) as $rel) {
                    if (oxyfitDeploymentIsProtectedRelativePath($rel)) $filesPreserved[] = $rel;
                    else $stagedFiles[] = $rel;
                }
            }
            $apply = oxyfitDeploymentApplyStagedRelease($stageDir, $stagedFiles, null, $opts);
            if (empty($apply['ok'])) throw new RuntimeException('Could not apply staged repair files: ' . (string)($apply['error'] ?? 'unknown error'));
            $filesWritten = count((array)($apply['written'] ?? []));
            $filesPreserved = array_values(array_unique(array_merge($filesPreserved, (array)($apply['protected'] ?? []))));
            $codeApplied = true;
        }

        $afterTables = oxyfitDeploymentListTableNames($pdo, $driver);
        $afterCols = oxyfitDeploymentColumnMap($pdo, $driver, $afterTables);
        $schemaDiff = oxyfitDeploymentSchemaDiff($beforeCols, $afterCols);
        $afterRelease = oxyfitDeploymentReadReleaseMeta($root);
        $toVersion = (string)($afterRelease['appVersion'] ?? $run['fromVersion']);
        $run['toVersion'] = $toVersion;
        $run['schemaTo'] = (string)($migrations['schemaVersionAfter'] ?? '');
        if ($run['schemaTo'] !== '') oxyfitDeploymentUpsertConfigValue($pdo, 'schema_version', (string)$run['schemaTo']);
        if ($toVersion !== '') oxyfitDeploymentUpsertConfigValue($pdo, 'app_version_installed', $toVersion);
        oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_at', date('c'));
        oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_status', 'repaired');

        $step('verify', 'Verify schema, health and protected files', 'running', 'Running post-repair schema and health checks');
        $persist();
        $health = oxyfitDeploymentHealthCheck(array_merge($opts, [
            'expectVersion' => $toVersion,
            'pdo' => $pdo,
            'catalog' => $catalog,
            'expectedConfigHashes' => $protectedHashes,
        ]));
        if (empty($health['ok'])) {
            throw new RuntimeException('Post-repair health check failed: ' . implode(' ', array_slice((array)($health['errors'] ?? []), 0, 3)));
        }
        $step('verify', 'Verify schema, health and protected files', 'completed', 'Schema complete, migration registry current and protected files unchanged');
        $releaseId = 'rel_repaired_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        oxyfitDeploymentRecordRelease($pdo, [
            'releaseId' => $releaseId,
            'version' => $toVersion,
            'ecosystemRelease' => (string)($afterRelease['ecosystemRelease'] ?? ''),
            'packageChecksum' => '',
            'backupId' => $backupId,
            'previousReleaseId' => $snapshotId,
            'metadata' => [
                'mode' => 'overwrite_repair',
                'addedTables' => $schemaDiff['addedTables'],
                'addedColumns' => $schemaDiff['addedColumns'],
                'filesWritten' => $filesWritten,
            ],
        ], $opts);
        $run['status'] = 'completed';
        $run['finishedAt'] = date('c');
        $run['summary'] = 'Overwrite repair completed without dropping customer data. Verified backup ' . $backupId . ' retained.';
        $run['rollback'] = [
            'performed' => false,
            'available' => true,
            'previousReleaseId' => $snapshotId,
            'backupId' => $backupId,
            'databaseRestored' => false,
            'note' => 'Customer data and uploads were preserved. A verified pre-repair backup is available for explicit restore.',
        ];
        $persist();
        oxyfitDeploymentAudit('repair_completed', 'Overwrite repair completed and verified.', [
            'runId' => $runId,
            'backupId' => $backupId,
            'addedTables' => $schemaDiff['addedTables'],
            'addedColumns' => $schemaDiff['addedColumns'],
            'migrationsApplied' => count((array)($migrations['applied'] ?? [])),
            'filesWritten' => $filesWritten,
        ], $actor, $opts);
        return [
            'ok' => true,
            'status' => 'completed',
            'runId' => $runId,
            'backupId' => $backupId,
            'backupVerified' => true,
            'previousReleaseId' => $snapshotId,
            'fromVersion' => (string)$run['fromVersion'],
            'toVersion' => $toVersion,
            'schemaVersion' => (string)$run['schemaTo'],
            'migrations' => $run['migrations'],
            'changes' => [
                'addedTables' => $schemaDiff['addedTables'],
                'removedTables' => $schemaDiff['removedTables'],
                'addedColumns' => $schemaDiff['addedColumns'],
                'filesWritten' => $filesWritten,
            ],
            'preserved' => [
                'protectedFiles' => array_keys($protectedHashes),
                'uploads' => true,
                'customerData' => count($schemaDiff['removedTables']) === 0,
            ],
            'health' => $health,
            'finishedAt' => $run['finishedAt'],
            'message' => 'Overwrite repair and update completed. Existing customer data, protected configuration, secrets and uploads were preserved; a verified pre-repair backup was created first.',
        ];
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $reverted = true;
        if ($codeApplied && $snapshotId !== '') {
            $rev = oxyfitDeploymentRestoreReleaseSnapshot($snapshotId, [], $opts);
            $reverted = !empty($rev['ok']);
        }
        $failStep = 'migrate';
        foreach ($run['steps'] as $s) {
            if (($s['status'] ?? '') === 'running') { $failStep = (string)$s['id']; break; }
        }
        $step($failStep, (string)($run['steps'][count($run['steps']) - 1]['label'] ?? 'Overwrite repair'), 'failed', $msg);
        $run['status'] = 'failed';
        $run['errorMessage'] = $msg;
        $run['finishedAt'] = date('c');
        $run['requiresRecovery'] = !$reverted || !empty($migrations['requiresRecovery'] ?? false);
        $run['summary'] = 'Overwrite repair failed before completion. No data was intentionally dropped.';
        $run['rollback'] = [
            'performed' => $codeApplied,
            'revertedToCurrent' => $reverted,
            'previousReleaseId' => $snapshotId,
            'backupId' => (string)($backup['backupId'] ?? ''),
            'databaseRestored' => false,
            'note' => 'Database changes are not automatically rolled back. Use the verified pre-repair backup if explicit restore is required.',
        ];
        $persist();
        oxyfitDeploymentAudit('repair_failed', 'Overwrite repair failed: ' . $msg, [
            'runId' => $runId,
            'backupId' => (string)($backup['backupId'] ?? ''),
            'revertedToCurrent' => $reverted,
        ], $actor, $opts);
        return [
            'ok' => false,
            'status' => 'failed',
            'runId' => $runId,
            'backupId' => (string)($backup['backupId'] ?? ''),
            'previousReleaseId' => $snapshotId,
            'error' => 'Overwrite repair failed: ' . $msg,
            'revertedToCurrent' => $reverted,
            'requiresRecovery' => !empty($run['requiresRecovery']),
            'steps' => $run['steps'],
            'recommendedRecovery' => 'Review the run log. A verified pre-repair backup is available for explicit restore; database changes were not automatically rolled back.',
        ];
    } finally {
        oxyfitDeploymentReleaseLock($runId);
    }
}

function oxyfitDeploymentCleanReset(array $opts = []): array {
    $root = oxyfitDeploymentRoot($opts);
    $storage = oxyfitDeploymentEnsureStorage($opts);
    if (empty($storage['ok'])) return ['ok' => false, 'status' => 'failed', 'error' => $storage['error'] ?? 'Deployment storage unavailable.'];
    $actorCheck = oxyfitDeploymentExplicitActorCheck($opts, 'clean reset');
    if (empty($actorCheck['ok'])) return ['ok' => false, 'status' => 'denied', 'error' => $actorCheck['error']];
    $phraseCheck = oxyfitDeploymentExplicitPhraseCheck($opts, 'CLEAN RESET ALL DATA', 'clean reset');
    if (empty($phraseCheck['ok'])) return ['ok' => false, 'status' => 'denied', 'error' => $phraseCheck['error']];
    $actor = $actorCheck['actor'];
    $state = oxyfitDeploymentDetectState($opts);
    if ($state['state'] === 'upgrade_in_progress' || !empty($state['activeLock'])) {
        return ['ok' => false, 'status' => 'blocked', 'error' => 'Another deployment, repair or reset operation is already in progress.'];
    }
    if ($state['state'] === 'not_installed') {
        return ['ok' => false, 'status' => 'blocked', 'error' => 'No installed database was detected to reset. Use a fresh installation instead.'];
    }
    if (in_array((string)$state['state'], ['ambiguous', 'installation_incomplete'], true)) {
        return ['ok' => false, 'status' => 'blocked', 'error' => (string)$state['message'], 'recommendedRecovery' => 'Verify the authoritative database and installation files before clean reset.'];
    }
    $conn = oxyfitDeploymentConnect($opts);
    $pdo = $conn['pdo'];
    if (!$pdo instanceof PDO) return ['ok' => false, 'status' => 'failed', 'error' => 'Database connection is unavailable for clean reset.'];
    $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $catalog = oxyfitDeploymentMigrationCatalog($root, $opts);
    $catalogErrors = oxyfitDeploymentValidateMigrationCatalog($catalog);
    if (!empty($catalogErrors)) {
        return ['ok' => false, 'status' => 'failed', 'error' => 'Migration catalog validation failed: ' . implode(' ', $catalogErrors)];
    }
    $provision = is_array($opts['provision'] ?? null) ? $opts['provision'] : [];
    $appBaseUrl = trim((string)($provision['appBaseUrl'] ?? ''));
    if ($appBaseUrl === '') {
        $appBaseUrl = trim(oxyfitDeploymentGetConfigValue($pdo, 'appBaseUrl'));
    }
    $isDemo = !empty($provision['isDemo']);
    if ($appBaseUrl !== '') {
        require_once __DIR__ . '/functions.php';
        if (!function_exists('oxyfitValidateSetupHost')) {
            $domainFile = is_file($root . '/config/_domains.php') ? $root . '/config/_domains.php' : (is_file($root . '/public/_domains.php') ? $root . '/public/_domains.php' : '');
            if ($domainFile !== '') require_once $domainFile;
        }
        if (function_exists('oxyfitValidateSetupHost')) {
            $urlCheck = oxyfitValidateSetupHost($appBaseUrl, $isDemo);
            if (empty($urlCheck['valid'])) {
                return ['ok' => false, 'status' => 'failed', 'error' => 'Application Base URL is invalid for clean reset: ' . (string)($urlCheck['error'] ?? 'validation failed')];
            }
            $appBaseUrl = (string)$urlCheck['url'];
        }
    }
    require_once __DIR__ . '/provisioning.php';
    $reservedDefaults = oxyfitReservedAccountDefaults();
    $rootPassword = trim((string)($provision['rootPassword'] ?? ''));
    $adminPassword = trim((string)($provision['adminPassword'] ?? ''));
    $generatedRoot = $rootPassword === '';
    $generatedAdmin = $adminPassword === '';
    if ($generatedRoot) { $rootPassword = oxyfitGenerateInitialPassword(); }
    if ($generatedAdmin) { $adminPassword = oxyfitGenerateInitialPassword(); }
    if (strlen($rootPassword) < 8) return ['ok' => false, 'status' => 'failed', 'error' => 'Administrator password must be at least 8 characters long for clean reset.'];
    if (strlen($adminPassword) < 8) return ['ok' => false, 'status' => 'failed', 'error' => 'Administrator password must be at least 8 characters long.'];
    $runId = 'reset_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    $startedAt = date('c');
    $run = [
        'id' => $runId,
        'mode' => 'reset',
        'status' => 'running',
        'fromVersion' => (string)($state['versions']['appVersion'] ?? ''),
        'toVersion' => '',
        'schemaFrom' => (string)($state['versions']['schemaVersion'] ?? ''),
        'schemaTo' => '',
        'uploadId' => '',
        'packageChecksum' => '',
        'backupId' => '',
        'previousReleaseId' => '',
        'startedAt' => $startedAt,
        'finishedAt' => '',
        'actorId' => (string)($actor['id'] ?? ''),
        'actorUsername' => (string)($actor['username'] ?? 'root'),
        'summary' => '',
        'errorMessage' => '',
        'migrations' => [],
        'steps' => [],
        'rollback' => [],
        'requiresRecovery' => false,
        'createdAt' => $startedAt,
        'updatedAt' => $startedAt,
    ];
    $step = function (string $id, string $label, string $status, string $detail = '') use (&$run): void {
        $now = date('c');
        foreach ($run['steps'] as &$s) {
            if ($s['id'] === $id) {
                $s['status'] = $status;
                $s['detail'] = $detail;
                $s['at'] = $now;
                unset($s);
                $run['updatedAt'] = $now;
                return;
            }
        }
        unset($s);
        $run['steps'][] = ['id' => $id, 'label' => $label, 'status' => $status, 'detail' => $detail, 'at' => $now];
        $run['updatedAt'] = $now;
    };
    $lock = oxyfitDeploymentAcquireLock($runId, array_merge($opts, ['mode' => 'reset']));
    if (empty($lock['ok'])) {
        return ['ok' => false, 'status' => 'blocked', 'error' => $lock['error'] ?? 'Another operation is already in progress.'];
    }
    $protectedHashes = oxyfitDeploymentProtectedConfigHashes($opts);
    $backup = null;
    $rootBootstrap = '';
    $adminBootstrap = '';
    $prevRootEnv = getenv('OXYFIT_ROOT_PASSWORD');
    $prevAdminEnv = getenv('OXYFIT_ADMIN_PASSWORD');
    $envChanged = false;
    try {
        $step('authorise', 'Verify explicit administrator authorisation', 'completed', 'Authorised by ' . (string)$actor['username'] . ' with exact confirmation phrase');
        oxyfitDeploymentAudit('reset_started', 'Explicit administrator-authorised clean reset started.', ['runId' => $runId, 'fromVersion' => $run['fromVersion']], $actor, $opts);
        $beforeTables = oxyfitDeploymentListTableNames($pdo, $driver);
        $beforeCounts = [];
        foreach ($beforeTables as $t) {
            try {
                $beforeCounts[$t] = (int)$pdo->query('SELECT COUNT(*) FROM ' . oxyfitDeploymentQuoteIdentifier($t, $driver))->fetchColumn();
            } catch (Throwable $e) {}
        }

        $step('backup', 'Create and independently verify pre-reset backup', 'running', 'Backing up database, protected configuration, secrets, uploads and release metadata');
        $backup = oxyfitDeploymentBackupCreate(array_merge($opts, [
            'backupType' => 'pre_reset',
            'runId' => $runId,
            'actorUsername' => (string)$actor['username'],
        ]));
        if (empty($backup['ok'])) {
            throw new RuntimeException('Pre-reset safety backup failed: ' . (string)($backup['error'] ?? 'unknown error'));
        }
        $backupId = (string)$backup['backupId'];
        $run['backupId'] = $backupId;
        $backupVerify = oxyfitDeploymentVerifyBackup($backupId, $opts);
        if (empty($backupVerify['ok'])) {
            throw new RuntimeException('Pre-reset backup failed independent verification: ' . implode(' ', array_slice((array)($backupVerify['errors'] ?? []), 0, 3)));
        }
        $step('backup', 'Create and independently verify pre-reset backup', 'completed', 'Verified backup ' . $backupId . ' includes database, protected files and uploads');

        $step('drop', 'Drop existing database tables', 'running', 'Removing existing tables while protected files and uploads remain untouched');
        $drop = oxyfitDeploymentDropAllTables($pdo, $driver);
        if (empty($drop['ok'])) throw new RuntimeException((string)($drop['error'] ?? 'Could not drop existing tables.'));
        $step('drop', 'Drop existing database tables', 'completed', count((array)$drop['dropped']) . ' table(s) dropped');

        $step('migrate', 'Rebuild clean schema and provision baseline accounts', 'running', 'Creating a clean schema, applying versioned migrations and provisioning baseline administrator accounts');
        putenv('OXYFIT_ROOT_PASSWORD=' . $rootPassword);
        putenv('OXYFIT_ADMIN_PASSWORD=' . $adminPassword);
        $envChanged = true;
        require_once __DIR__ . '/migrations.php';
        runDatabaseMigrations($pdo);
        $migrations = oxyfitDeploymentRunMigrations($pdo, $catalog, [
            'actor' => (string)$actor['username'],
            'runId' => $runId,
            'autoBootstrapRegistry' => true,
        ]);
        $run['migrations'] = [
            'success' => !empty($migrations['success']),
            'applied' => array_map(fn($m) => is_array($m) ? (string)($m['id'] ?? '') : (string)$m, (array)($migrations['applied'] ?? [])),
            'skipped' => array_map(fn($m) => is_array($m) ? (string)($m['id'] ?? '') : (string)$m, (array)($migrations['skipped'] ?? [])),
            'failed' => $migrations['failed'] ?? null,
        ];
        if (empty($migrations['success'])) {
            throw new RuntimeException((string)($migrations['error'] ?? 'Database migrations failed during clean reset.'));
        }

        $rootName = $reservedDefaults['root']['name'];
        $rootEmail = trim((string)($provision['rootEmail'] ?? ''));
        $adminName = $reservedDefaults['admin']['name'];
        $adminEmail = trim((string)($provision['adminEmail'] ?? '')) ?: $reservedDefaults['admin']['email'];
        ensureReservedAccounts($pdo, [
            'rootPassword' => $rootPassword,
            'rootName' => $rootName,
            'rootEmail' => $rootEmail,
            'adminPassword' => $adminPassword,
            'adminName' => $adminName,
            'adminEmail' => $adminEmail,
            'forceReset' => true,
            'requireChange' => $generatedAdmin || !empty($provision['requirePasswordChange']),
            'requireRootChange' => $generatedRoot || !empty($provision['requireRootPasswordChange']),
            'customerInstall' => true,
        ]);

        $orgName = trim((string)($provision['orgName'] ?? '')) ?: 'OxyFit';
        $orgCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($provision['orgCode'] ?? '')));
        if ($orgCode === '') $orgCode = 'OXYFIT';
        $appTitle = trim((string)($provision['appTitle'] ?? '')) ?: $orgName;
        $businessCategory = trim((string)($provision['businessCategory'] ?? 'gym_fitness')) ?: 'gym_fitness';
        $selectedModules = isset($provision['modules']) && is_array($provision['modules']) ? $provision['modules'] : null;
        $now = date('c');
        $pdo->prepare("UPDATE institutions SET name = ?, code = ?, appTitle = ?, updatedAt = ? WHERE id = 'inst_default'")
            ->execute([$orgName, $orgCode, $appTitle, $now]);
        try {
            require_once __DIR__ . '/business_categories.php';
            $businessCategory = normalizeBusinessCategoryId($businessCategory);
            $mods = getDefaultModulesForCategory($businessCategory);
            if ($selectedModules !== null) {
                $cleanSel = [];
                foreach ($selectedModules as $mSel) {
                    $mSel = strtolower(trim((string)$mSel));
                    if (in_array($mSel, ['admissions', 'exams'], true)) $cleanSel[] = $mSel;
                }
                $mods = array_values(array_diff($mods, ['admissions', 'exams']));
                foreach (['admissions', 'exams'] as $optMod) {
                    if (in_array($optMod, $cleanSel, true)) $mods[] = $optMod;
                }
            }
            $mods = array_values(array_unique($mods));
            applyBusinessCategoryToInstitution($pdo, 'inst_default', $businessCategory, ['modules' => $mods]);
        } catch (Throwable $catErr) {
            error_log('[Reset Category] ' . $catErr->getMessage());
        }

        if ($appBaseUrl !== '') {
            oxyfitDeploymentUpsertConfigValue($pdo, 'appBaseUrl', $appBaseUrl);
            try { oxyfitPersistDefaultTenantHost($pdo, '', $appBaseUrl, $isDemo); } catch (Throwable $hostEx) {}
        }
        oxyfitDeploymentUpsertConfigValue($pdo, 'appTitle', $appTitle);

        $afterRelease = oxyfitDeploymentReadReleaseMeta($root);
        $version = (string)($afterRelease['appVersion'] ?? $run['fromVersion']);
        $schemaVersion = (string)($migrations['schemaVersionAfter'] ?? '');
        $run['toVersion'] = $version;
        $run['schemaTo'] = $schemaVersion;
        if ($version !== '') oxyfitDeploymentUpsertConfigValue($pdo, 'app_version_installed', $version);
        if ($schemaVersion !== '') oxyfitDeploymentUpsertConfigValue($pdo, 'schema_version', $schemaVersion);
        oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_at', date('c'));
        oxyfitDeploymentUpsertConfigValue($pdo, 'last_deployment_status', 'reset_completed');
        if (is_array($backup)) {
            oxyfitDeploymentRecordBackupRow([
                'backupId' => (string)$backup['backupId'],
                'backupType' => (string)($backup['backupType'] ?? 'pre_reset'),
                'manifestChecksum' => (string)($backup['manifestChecksum'] ?? ''),
                'sizeBytes' => (int)($backup['sizeBytes'] ?? 0),
                'dbDriver' => (string)($backup['dbDriver'] ?? $driver),
                'createdAt' => (string)($backup['createdAt'] ?? date('c')),
                'files' => (int)($backup['files'] ?? 0),
                'tableCount' => (int)($backup['tableCount'] ?? count($beforeTables)),
                'appVersion' => (string)($backup['appVersion'] ?? $run['fromVersion']),
                'ecosystemRelease' => (string)($backup['ecosystemRelease'] ?? ''),
            ], $pdo, $opts);
        }

        $health = oxyfitDeploymentHealthCheck(array_merge($opts, [
            'expectVersion' => $version,
            'pdo' => $pdo,
            'catalog' => $catalog,
            'expectedConfigHashes' => $protectedHashes,
        ]));
        if (empty($health['ok'])) {
            throw new RuntimeException('Post-reset health check failed: ' . implode(' ', array_slice((array)($health['errors'] ?? []), 0, 3)));
        }
        $afterTables = oxyfitDeploymentListTableNames($pdo, $driver);
        $step('migrate', 'Rebuild clean schema and provision baseline accounts', 'completed', count($afterTables) . ' clean table(s) created and baseline administrator accounts provisioned');
        $step('verify', 'Verify clean schema, health and protected files', 'completed', 'Schema complete, accounts verified and protected files unchanged');

        $releaseId = 'rel_reset_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        oxyfitDeploymentRecordRelease($pdo, [
            'releaseId' => $releaseId,
            'version' => $version,
            'ecosystemRelease' => (string)($afterRelease['ecosystemRelease'] ?? ''),
            'packageChecksum' => '',
            'backupId' => (string)($backup['backupId'] ?? ''),
            'previousReleaseId' => '',
            'metadata' => [
                'mode' => 'clean_reset',
                'droppedTables' => count((array)$drop['dropped']),
                'appBaseUrl' => $appBaseUrl,
                'isDemo' => $isDemo,
            ],
        ], $opts);
        $run['status'] = 'completed';
        $run['finishedAt'] = date('c');
        $run['summary'] = 'Clean reset completed. ' . count((array)$drop['dropped']) . ' table(s) dropped and ' . count($afterTables) . ' clean table(s) rebuilt. Verified backup ' . (string)$backup['backupId'] . ' retained.';
        $run['rollback'] = [
            'performed' => false,
            'available' => true,
            'backupId' => (string)$backup['backupId'],
            'databaseRestored' => false,
            'note' => 'Clean reset is intentionally destructive to database state. The verified pre-reset backup can be restored explicitly if required.',
        ];
        $persist = function () use (&$run, $pdo, $opts): void { oxyfitDeploymentPersistRun($pdo, $run, $opts); };
        $persist();
        oxyfitDeploymentAudit('reset_completed', 'Clean reset completed and baseline accounts provisioned.', [
            'runId' => $runId,
            'backupId' => (string)$backup['backupId'],
            'droppedTables' => count((array)$drop['dropped']),
            'tablesAfter' => count($afterTables),
            'migrationsApplied' => count((array)($migrations['applied'] ?? [])),
        ], $actor, $opts);
        $result = [
            'ok' => true,
            'status' => 'completed',
            'runId' => $runId,
            'backupId' => (string)$backup['backupId'],
            'backupVerified' => true,
            'droppedTables' => $drop['dropped'],
            'droppedTableCount' => count((array)$drop['dropped']),
            'tableCount' => count($afterTables),
            'tables' => $afterTables,
            'beforeRowCounts' => $beforeCounts,
            'schemaVersion' => $schemaVersion,
            'version' => $version,
            'migrations' => $run['migrations'],
            'filesPreserved' => true,
            'uploadsPreserved' => true,
            'protectedConfigHashesUnchanged' => true,
            'health' => $health,
            'finishedAt' => $run['finishedAt'],
            'message' => 'Clean reset completed. Existing database tables were dropped and rebuilt cleanly; protected configuration files, secrets and uploads were preserved. A verified pre-reset backup was created first.',
        ];
        if (!empty($opts['returnCredentials']) || $generatedRoot || $generatedAdmin) {
            $result['credentials'] = [
                'root' => ['username' => $reservedDefaults['root']['username'], 'name' => $reservedDefaults['root']['name'], 'email' => $rootEmail, 'password' => $rootPassword, 'generated' => $generatedRoot],
                'admin' => ['username' => $reservedDefaults['admin']['username'], 'name' => $reservedDefaults['admin']['name'], 'email' => $adminEmail, 'password' => $adminPassword, 'generated' => $generatedAdmin],
            ];
        }
        return $result;
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        $failStep = 'migrate';
        foreach ($run['steps'] as $s) {
            if (($s['status'] ?? '') === 'running') { $failStep = (string)$s['id']; break; }
        }
        $label = 'Clean reset';
        foreach ($run['steps'] as $s) if (($s['id'] ?? '') === $failStep) $label = (string)($s['label'] ?? $label);
        $step($failStep, $label, 'failed', $msg);
        $run['status'] = 'failed';
        $run['errorMessage'] = $msg;
        $run['finishedAt'] = date('c');
        $run['requiresRecovery'] = true;
        $run['summary'] = 'Clean reset failed. Verified pre-reset backup was retained for explicit recovery.';
        $run['rollback'] = [
            'performed' => false,
            'available' => !empty($backup['backupId']),
            'backupId' => (string)($backup['backupId'] ?? ''),
            'databaseRestored' => false,
            'note' => 'Clean reset does not automatically restore the database. Use the verified pre-reset backup explicitly if recovery is needed.',
        ];
        try { oxyfitDeploymentPersistRun($pdo, $run, $opts); } catch (Throwable $persistErr) {
            oxyfitDeploymentPersistRun(null, $run, $opts);
        }
        oxyfitDeploymentAudit('reset_failed', 'Clean reset failed: ' . $msg, [
            'runId' => $runId,
            'backupId' => (string)($backup['backupId'] ?? ''),
        ], $actor, $opts);
        return [
            'ok' => false,
            'status' => 'failed',
            'runId' => $runId,
            'backupId' => (string)($backup['backupId'] ?? ''),
            'error' => 'Clean reset failed: ' . $msg,
            'requiresRecovery' => true,
            'steps' => $run['steps'],
            'recommendedRecovery' => 'Administrator review required. The verified pre-reset backup was retained and must be restored explicitly if rollback is needed.',
        ];
    } finally {
        if ($envChanged) {
            if ($prevRootEnv === false) putenv('OXYFIT_ROOT_PASSWORD'); else putenv('OXYFIT_ROOT_PASSWORD=' . $prevRootEnv);
            if ($prevAdminEnv === false) putenv('OXYFIT_ADMIN_PASSWORD'); else putenv('OXYFIT_ADMIN_PASSWORD=' . $prevAdminEnv);
        }
        oxyfitDeploymentReleaseLock($runId);
    }
}
