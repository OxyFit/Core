<?php
// OxyFit - Product versioning
//
// Four distinct identifiers, one source each:
//   application version  version.txt (semver)                  -> APP_VERSION
//   ecosystem release    config/release_metadata.json          -> ecosystemRelease
//   build identifier     content hash of shipped assets        -> SERVER_BUILD_ID (cache busting only)
//   schema version       includes/deployment_migrations.php    -> expected; config.schema_version -> recorded
// The installed version (config.app_version_installed) is what the database was last upgraded to.

function oxyfitIsSemver(string $v): bool {
    return (bool)preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $v);
}

function oxyfitReleaseMetadata(): array {
    static $meta = null;
    if ($meta !== null) return $meta;
    $file = __DIR__ . '/../config/release_metadata.json';
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    $data = is_array($data) ? $data : [];
    $meta = [
        'ecosystemRelease' => (string)($data['ecosystemRelease'] ?? ''),
        'releaseDate' => (string)($data['releaseDate'] ?? ''),
        'metadataVersion' => (string)($data['version'] ?? ''),
    ];
    return $meta;
}

/** Highest schemaVersion declared by the deployment migration catalog shipped with this code. */
function oxyfitExpectedSchemaVersion(): string {
    static $expected = null;
    if ($expected !== null) return $expected;
    $expected = '';
    $file = __DIR__ . '/deployment_migrations.php';
    $catalog = is_file($file) ? (include $file) : [];
    foreach ((array)$catalog as $def) {
        $sv = (string)($def['schemaVersion'] ?? '');
        if ($sv !== '' && ($expected === '' || version_compare($sv, $expected, '>'))) $expected = $sv;
    }
    return $expected;
}

function oxyfitVersionConfigGet(PDO $pdo, string $key): string {
    try {
        $st = $pdo->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? '' : trim((string)$v);
    } catch (Throwable $e) {
        return '';
    }
}

function oxyfitVersionConfigSet(PDO $pdo, string $key, string $value): void {
    $up = $pdo->prepare("UPDATE config SET `value` = ? WHERE `key` = ?");
    $up->execute([$value, $key]);
    if ($up->rowCount() === 0) {
        $exists = $pdo->prepare("SELECT 1 FROM config WHERE `key` = ? LIMIT 1");
        $exists->execute([$key]);
        if (!$exists->fetchColumn()) {
            $pdo->prepare("INSERT INTO config (`key`, `value`) VALUES (?, ?)")->execute([$key, $value]);
        }
    }
}

/**
 * Compare running code with what the database records.
 * States: current, not_recorded, upgrade_pending, incompatible_downgrade, schema_ahead, schema_behind, invalid_version.
 */
function oxyfitVersionStatus(?PDO $pdo): array {
    $code = defined('APP_VERSION') ? (string)APP_VERSION : '';
    $installed = $pdo ? oxyfitVersionConfigGet($pdo, 'app_version_installed') : '';
    $recordedSchema = $pdo ? oxyfitVersionConfigGet($pdo, 'schema_version') : '';
    $expectedSchema = oxyfitExpectedSchemaVersion();
    $meta = oxyfitReleaseMetadata();

    if (!oxyfitIsSemver($code)) {
        $state = 'invalid_version';
        $message = 'version.txt does not contain a semantic version. Restore it from the release package.';
    } elseif ($installed === '') {
        $state = 'not_recorded';
        $message = 'The database has not recorded an installed version yet. It is recorded after the next successful migration run.';
    } elseif (oxyfitIsSemver($installed) && version_compare($code, $installed, '<')) {
        $state = 'incompatible_downgrade';
        $message = "The running code (v{$code}) is older than the database (v{$installed}). Restore the v{$installed} release or roll back through the deployment console; automatic upgrades are blocked.";
    } elseif ($recordedSchema !== '' && $expectedSchema !== '' && version_compare($recordedSchema, $expectedSchema, '>')) {
        $state = 'schema_ahead';
        $message = "The database schema ({$recordedSchema}) is newer than this code expects ({$expectedSchema}). Restore the matching release.";
    } elseif (oxyfitIsSemver($installed) && version_compare($code, $installed, '>')) {
        $state = 'upgrade_pending';
        $message = "Code v{$code} is deployed; the database is still recorded at v{$installed}. The upgrade completes on the next successful migration run.";
    } elseif ($recordedSchema !== '' && $expectedSchema !== '' && version_compare($recordedSchema, $expectedSchema, '<')) {
        $state = 'schema_behind';
        $message = "Schema migrations up to {$expectedSchema} are pending (recorded {$recordedSchema}). Apply them through the deployment console.";
    } else {
        $state = 'current';
        $message = "Running v{$code}; the database is up to date.";
    }

    return [
        'appVersion' => $code,
        'installedVersion' => $installed,
        'ecosystemRelease' => $meta['ecosystemRelease'],
        'releaseDate' => $meta['releaseDate'],
        'metadataInSync' => $meta['metadataVersion'] === '' || $meta['metadataVersion'] === $code,
        'buildId' => defined('SERVER_BUILD_ID') ? (string)SERVER_BUILD_ID : '',
        'expectedSchemaVersion' => $expectedSchema,
        'recordedSchemaVersion' => $recordedSchema,
        'schemaManagedByRegistry' => $recordedSchema !== '',
        'state' => $state,
        'compatible' => !in_array($state, ['incompatible_downgrade', 'schema_ahead', 'invalid_version'], true),
        'message' => $message,
    ];
}

function oxyfitVersionEnsureUpgradeTable(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'mysql') {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `version_upgrades` (
            `id` VARCHAR(64) NOT NULL PRIMARY KEY,
            `fromVersion` VARCHAR(40) NULL,
            `toVersion` VARCHAR(40) NOT NULL,
            `schemaVersion` VARCHAR(60) NULL,
            `method` VARCHAR(30) NOT NULL,
            `status` VARCHAR(30) NOT NULL,
            `buildId` VARCHAR(40) NULL,
            `detail` TEXT NULL,
            `recordedAt` VARCHAR(40) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } else {
        $pdo->exec("CREATE TABLE IF NOT EXISTS version_upgrades (
            id TEXT PRIMARY KEY, fromVersion TEXT, toVersion TEXT NOT NULL, schemaVersion TEXT,
            method TEXT NOT NULL, status TEXT NOT NULL, buildId TEXT, detail TEXT, recordedAt TEXT NOT NULL)");
    }
}

function oxyfitVersionRecordUpgradeRow(PDO $pdo, string $from, string $to, string $method, string $status, string $detail = ''): void {
    oxyfitVersionEnsureUpgradeTable($pdo);
    $pdo->prepare("INSERT INTO version_upgrades (id, fromVersion, toVersion, schemaVersion, method, status, buildId, detail, recordedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            'vup_' . bin2hex(random_bytes(8)),
            $from === '' ? null : $from,
            $to,
            oxyfitVersionConfigGet($pdo, 'schema_version') ?: null,
            $method,
            $status,
            defined('SERVER_BUILD_ID') ? (string)SERVER_BUILD_ID : null,
            $detail === '' ? null : mb_substr($detail, 0, 2000),
            gmdate('Y-m-d\TH:i:s\Z'),
        ]);
}

/** Release notes for one version from config/release_history.json, or null. */
function oxyfitReleaseHistoryEntry(string $version): ?array {
    $file = __DIR__ . '/../config/release_history.json';
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    foreach ((array)($data['releases'] ?? []) as $r) {
        if ((string)($r['version'] ?? '') === $version) return $r;
    }
    return null;
}

/** Insert the running version into version_history once, using its shipped release notes. */
function oxyfitVersionEnsureHistoryRow(PDO $pdo, string $version): void {
    $st = $pdo->prepare("SELECT 1 FROM version_history WHERE version = ? LIMIT 1");
    $st->execute([$version]);
    if ($st->fetchColumn()) return;
    $title = "Release v{$version}";
    $notes = '';
    $releasedAt = gmdate('Y-m-d\TH:i:s\Z');
    $notesFile = __DIR__ . '/../config/release_notes.json';
    $cur = is_file($notesFile) ? json_decode((string)file_get_contents($notesFile), true) : null;
    $entry = (is_array($cur) && ltrim((string)($cur['version'] ?? ''), 'vV') === $version) ? $cur : oxyfitReleaseHistoryEntry($version);
    if (is_array($entry)) {
        $title = trim((string)($entry['title'] ?? '')) ?: $title;
        $notes = implode("\n", array_map('strval', (array)($entry['updates'] ?? [])));
        $releasedAt = (string)($entry['releasedAt'] ?? '') ?: $releasedAt;
    }
    $pdo->prepare("INSERT INTO version_history (id, version, title, notes, releasedBy, releasedAt) VALUES (?, ?, ?, ?, 'system', ?)")
        ->execute(['ver_' . preg_replace('/[^0-9A-Za-z]+/', '_', $version), $version, $title, $notes, $releasedAt]);
}

/** Insert-only backfill of shipped releases up to the running version; existing rows are never changed. */
function oxyfitVersionSyncHistory(PDO $pdo, string $code): void {
    oxyfitVersionEnsureHistoryRow($pdo, $code);
    $file = __DIR__ . '/../config/release_history.json';
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    foreach ((array)($data['releases'] ?? []) as $r) {
        $v = (string)($r['version'] ?? '');
        if (oxyfitIsSemver($v) && version_compare($v, $code, '<')) {
            oxyfitVersionEnsureHistoryRow($pdo, $v);
        }
    }
}

/**
 * Called after request-time migrations complete. Records the first observed version,
 * upgrades (code newer than database) and refuses to record downgrades.
 */
function oxyfitVersionRecordMigrationRun(PDO $pdo): array {
    $code = defined('APP_VERSION') ? (string)APP_VERSION : '';
    if (!oxyfitIsSemver($code)) return ['recorded' => false, 'reason' => 'invalid_version'];
    $installed = oxyfitVersionConfigGet($pdo, 'app_version_installed');
    $result = ['recorded' => false, 'from' => $installed, 'to' => $code];
    try {
        oxyfitVersionSyncHistory($pdo, $code);
        if ($installed === '') {
            oxyfitVersionConfigSet($pdo, 'app_version_installed', $code);
            oxyfitVersionRecordUpgradeRow($pdo, '', $code, 'baseline', 'completed', 'First version recorded for this database.');
            $result['recorded'] = true;
        } elseif (oxyfitIsSemver($installed) && version_compare($code, $installed, '>')) {
            oxyfitVersionConfigSet($pdo, 'app_version_installed', $code);
            oxyfitVersionRecordUpgradeRow($pdo, $installed, $code, 'request_time', 'completed', 'Code upgraded by file deployment; request-time migrations completed.');
            if (function_exists('logAudit')) {
                logAudit('system', 'platform_version_upgraded', 'platform', $code, "Platform upgraded from v{$installed} to v{$code}.", ['from' => $installed, 'to' => $code], null, null);
            }
            $result['recorded'] = true;
        } elseif (oxyfitIsSemver($installed) && version_compare($code, $installed, '<')) {
            $noticeKey = $code . '<' . $installed;
            if (oxyfitVersionConfigGet($pdo, 'version_downgrade_notice') !== $noticeKey) {
                oxyfitVersionConfigSet($pdo, 'version_downgrade_notice', $noticeKey);
                oxyfitVersionRecordUpgradeRow($pdo, $installed, $code, 'request_time', 'refused_downgrade', 'Running code is older than the database; installed version left unchanged.');
                error_log("[oxyfit] Code v{$code} is older than database v{$installed}; installed version not changed.");
            }
            $result['reason'] = 'downgrade_refused';
        }
    } catch (Throwable $e) {
        error_log('[oxyfit] Version recording failed: ' . $e->getMessage());
        $result['error'] = 'recording_failed';
    }
    return $result;
}

/** ROOT-only upgrade history: request-time upgrades plus deployment-engine runs, newest first. */
function oxyfitVersionUpgradeHistory(PDO $pdo, int $limit = 50): array {
    $rows = [];
    try {
        oxyfitVersionEnsureUpgradeTable($pdo);
        foreach ($pdo->query("SELECT fromVersion, toVersion, schemaVersion, method, status, detail, recordedAt FROM version_upgrades ORDER BY recordedAt DESC LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = $r;
        }
    } catch (Throwable $e) {}
    try {
        foreach ($pdo->query("SELECT fromVersion, toVersion, schemaTo AS schemaVersion, mode AS method, status, finishedAt, startedAt FROM deployment_runs ORDER BY startedAt DESC LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'fromVersion' => $r['fromVersion'], 'toVersion' => $r['toVersion'], 'schemaVersion' => $r['schemaVersion'],
                'method' => 'deployment_' . $r['method'], 'status' => $r['status'], 'detail' => null,
                'recordedAt' => $r['finishedAt'] ?: $r['startedAt'],
            ];
        }
    } catch (Throwable $e) {}
    usort($rows, fn($a, $b) => strcmp((string)$b['recordedAt'], (string)$a['recordedAt']));
    return array_slice($rows, 0, $limit);
}
