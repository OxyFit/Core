<?php
// OxyFit - ROOT-only Production Deployment, Upgrade, Backup & Recovery Routes
//
// Security model:
// - Every route is restricted to the platform ROOT administrator (RBAC).
// - All mutating routes additionally require CSRF (router-level) and ROOT step-up
//   re-authentication. Backup restore requires an explicit phrase + step-up.
// - Rate limits are applied per account and client address.
// - Responses never include server paths, credentials, secrets or database dumps.

require_once __DIR__ . '/../../includes/deployment.php';

function oxyfitDeploymentRouteOpts(array $actor = []): array {
    $opts = [];
    if (!empty($actor)) $opts['actor'] = $actor;
    return $opts;
}

function oxyfitDeploymentRouteClean($value, array $opts, int $depth = 0) {
    $value = oxyfitDeploymentSanitizeData($value, $depth);
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            if ($k === '_dir' || $k === 'root' || $k === 'storageRoot' || $k === 'zipPath' || $k === 'stageDir') continue;
            $out[$k] = oxyfitDeploymentRouteClean($v, $opts, $depth + 1);
        }
        return $out;
    }
    if (is_string($value)) {
        return oxyfitDeploymentStripPaths($value, $opts);
    }
    return $value;
}

function oxyfitDeploymentRouteRequireRoot(string $action = '', string $rateKeySuffix = ''): array {
    $user = requireRoot();
    if ($action !== '') {
        $key = 'deployment_' . $action . '_' . (string)($user['id'] ?? 'root') . '_' . getClientIp() . ($rateKeySuffix !== '' ? '_' . $rateKeySuffix : '');
        $limits = [
            'upload' => [10, 300],
            'deploy' => [8, 300],
            'backup' => [10, 300],
            'restore_backup' => [3, 600],
            'restore_release' => [5, 300],
            'preview' => [40, 300],
            'auto_upgrade' => [6, 300],
        ];
        [$maxHits, $window] = $limits[$action] ?? [30, 60];
        if (!checkRateLimit($key, $maxHits, $window)) {
            jsonError('Too many deployment requests. Wait a few minutes and try again.', 429);
        }
    }
    return $user;
}

function oxyfitDeploymentRouteStatePayload(array $state, array $opts): array {
    $lastRun = is_array($state['lastRun'] ?? null) ? oxyfitDeploymentRouteRunPayload($state['lastRun'], $opts) : null;
    $pending = [];
    foreach ((array)($state['pendingMigrations'] ?? []) as $m) {
        $pending[] = [
            'id' => (string)($m['id'] ?? ''),
            'description' => (string)($m['description'] ?? ''),
            'schemaVersion' => (string)($m['schemaVersion'] ?? ''),
            'appVersion' => (string)($m['appVersion'] ?? ''),
            'status' => (string)($m['status'] ?? 'pending'),
            'transactional' => !empty($m['transactional']),
            'mysqlImplicitCommit' => !empty($m['mysqlImplicitCommit']),
            'destructive' => !empty($m['destructive']),
            'blocking' => !empty($m['blocking']),
            'reason' => oxyfitDeploymentStripPaths((string)($m['reason'] ?? ''), $opts),
        ];
    }
    $checks = [];
    foreach ((array)($state['checks'] ?? []) as $c) {
        $checks[] = [
            'id' => (string)($c['id'] ?? ''),
            'label' => (string)($c['label'] ?? ''),
            'ok' => !empty($c['ok']),
            'detail' => oxyfitDeploymentStripPaths((string)($c['detail'] ?? ''), $opts),
        ];
    }
    $activeLock = null;
    if (!empty($state['activeLock']) && is_array($state['activeLock'])) {
        $activeLock = [
            'runId' => (string)($state['activeLock']['runId'] ?? ''),
            'mode' => (string)($state['activeLock']['mode'] ?? ''),
            'startedAt' => (string)($state['activeLock']['startedAt'] ?? ''),
            'expiresAt' => (string)($state['activeLock']['expiresAt'] ?? ''),
        ];
    }
    return [
        'state' => (string)($state['state'] ?? 'ambiguous'),
        'label' => (string)($state['label'] ?? 'Installation state unknown'),
        'message' => oxyfitDeploymentStripPaths((string)($state['message'] ?? ''), $opts),
        'safeToUpgrade' => !empty($state['safeToUpgrade']),
        'safeToInstallFresh' => !empty($state['safeToInstallFresh']),
        'requiresAdminReview' => !empty($state['requiresAdminReview']),
        'checks' => $checks,
        'versions' => [
            'appVersion' => (string)($state['versions']['appVersion'] ?? ''),
            'releaseVersion' => (string)($state['versions']['releaseVersion'] ?? ''),
            'ecosystemRelease' => (string)($state['versions']['ecosystemRelease'] ?? ''),
            'recordedAppVersion' => (string)($state['versions']['recordedAppVersion'] ?? ''),
            'schemaVersion' => (string)($state['versions']['schemaVersion'] ?? ''),
            'dbDriver' => (string)($state['versions']['dbDriver'] ?? ''),
        ],
        'pendingMigrations' => $pending,
        'pendingError' => $state['pendingError'] ? oxyfitDeploymentStripPaths((string)$state['pendingError'], $opts) : null,
        'catalogErrors' => array_map(fn($e) => oxyfitDeploymentStripPaths((string)$e, $opts), (array)($state['catalogErrors'] ?? [])),
        'lastRun' => $lastRun,
        'activeLock' => $activeLock,
        'staleLock' => !empty($state['staleLock']),
        'registry' => [
            'hasRegistry' => !empty($state['registry']['hasRegistry']),
            'migrationCount' => (int)($state['registry']['migrationCount'] ?? 0),
            'completedCount' => (int)($state['registry']['completedCount'] ?? 0),
            'failedPartialCount' => (int)($state['registry']['failedPartialCount'] ?? 0),
            'failedCleanCount' => (int)($state['registry']['failedCleanCount'] ?? 0),
            'runningCount' => (int)($state['registry']['runningCount'] ?? 0),
        ],
        'counts' => [
            'institutions' => (int)($state['counts']['institutions'] ?? 0),
            'adminUsers' => (int)($state['counts']['adminUsers'] ?? 0),
            'rootUsers' => (int)($state['counts']['rootUsers'] ?? 0),
            'tables' => (int)($state['counts']['tables'] ?? 0),
        ],
        'releaseMetadata' => [
            'valid' => !empty($state['releaseMeta']['valid']),
            'errors' => array_map(fn($e) => oxyfitDeploymentStripPaths((string)$e, $opts), (array)($state['releaseMeta']['errors'] ?? [])),
            'appVersion' => (string)($state['releaseMeta']['appVersion'] ?? ''),
            'ecosystemRelease' => (string)($state['releaseMeta']['ecosystemRelease'] ?? ''),
            'releaseDate' => (string)($state['releaseMeta']['releaseDate'] ?? ''),
        ],
    ];
}

function oxyfitDeploymentRouteRunPayload(array $run, array $opts): array {
    $steps = [];
    foreach ((array)($run['steps'] ?? []) as $s) {
        $steps[] = [
            'id' => (string)($s['id'] ?? ''),
            'label' => (string)($s['label'] ?? ''),
            'status' => (string)($s['status'] ?? ''),
            'detail' => oxyfitDeploymentStripPaths((string)($s['detail'] ?? ''), $opts),
            'at' => (string)($s['at'] ?? ''),
        ];
    }
    $rollback = [];
    if (is_array($run['rollback'] ?? null)) {
        foreach ($run['rollback'] as $k => $v) {
            if (is_scalar($v) || $v === null) $rollback[$k] = is_string($v) ? oxyfitDeploymentStripPaths($v, $opts) : $v;
        }
    }
    $migrations = [];
    if (is_array($run['migrations'] ?? null)) {
        $mig = $run['migrations'];
        $migrations = [
            'success' => !empty($mig['success']),
            'applied' => array_map(fn($m) => is_scalar($m) ? (string)$m : (string)($m['id'] ?? ''), (array)($mig['applied'] ?? [])),
            'skipped' => array_map(fn($m) => is_scalar($m) ? (string)$m : (string)($m['id'] ?? ''), (array)($mig['skipped'] ?? [])),
            'schemaVersionAfter' => (string)($mig['schemaVersionAfter'] ?? ''),
            'error' => isset($mig['error']) ? oxyfitDeploymentStripPaths((string)$mig['error'], $opts) : null,
            'partial' => !empty($mig['partial']),
            'freshInstall' => !empty($mig['freshInstall']),
        ];
    }
    return [
        'id' => (string)($run['id'] ?? ''),
        'mode' => (string)($run['mode'] ?? ''),
        'status' => (string)($run['status'] ?? ''),
        'fromVersion' => (string)($run['fromVersion'] ?? ''),
        'toVersion' => (string)($run['toVersion'] ?? ''),
        'schemaFrom' => (string)($run['schemaFrom'] ?? ''),
        'schemaTo' => (string)($run['schemaTo'] ?? ''),
        'uploadId' => (string)($run['uploadId'] ?? ''),
        'backupId' => (string)($run['backupId'] ?? ''),
        'previousReleaseId' => (string)($run['previousReleaseId'] ?? ''),
        'startedAt' => (string)($run['startedAt'] ?? ''),
        'finishedAt' => (string)($run['finishedAt'] ?? ''),
        'actorUsername' => (string)($run['actorUsername'] ?? ''),
        'summary' => oxyfitDeploymentStripPaths((string)($run['summary'] ?? ''), $opts),
        'errorMessage' => oxyfitDeploymentStripPaths((string)($run['errorMessage'] ?? ''), $opts),
        'requiresRecovery' => !empty($run['requiresRecovery']),
        'steps' => $steps,
        'rollback' => $rollback,
        'migrations' => $migrations,
        'createdAt' => (string)($run['createdAt'] ?? ''),
        'updatedAt' => (string)($run['updatedAt'] ?? ''),
    ];
}

function oxyfitDeploymentRouteLogs(array $opts): array {
    $file = oxyfitDeploymentStoragePath('logs/deployment.log', $opts);
    if (!is_file($file)) return [];
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return [];
    $slice = array_slice($lines, -200);
    $entries = [];
    foreach ($slice as $line) {
        $entry = json_decode((string)$line, true);
        if (!is_array($entry)) continue;
        $entries[] = [
            'at' => (string)($entry['at'] ?? ''),
            'event' => (string)($entry['event'] ?? ''),
            'data' => oxyfitDeploymentRouteClean($entry['data'] ?? [], $opts),
        ];
    }
    return $entries;
}

function handleDeploymentRoutes($path, $method) {
    if ($path !== '/deployment' && strpos($path, '/deployment/') !== 0) return;
    $isGet = $method === 'GET';

    /* -------------------- Status (read-only) -------------------- */
    if (($path === '/deployment/status' || $path === '/deployment') && $isGet) {
        $user = oxyfitDeploymentRouteRequireRoot();
        $opts = oxyfitDeploymentRouteOpts($user);
        $storage = oxyfitDeploymentEnsureStorage($opts);
        $state = oxyfitDeploymentDetectState($opts);
        $uploads = [];
        foreach (oxyfitDeploymentListUploads($opts) as $u) {
            $uploads[] = oxyfitDeploymentRouteClean($u, $opts);
        }
        $runs = [];
        foreach (array_slice(oxyfitDeploymentListRuns($opts), 0, 25) as $r) {
            $runs[] = oxyfitDeploymentRouteRunPayload($r, $opts);
        }
        $backups = [];
        foreach (oxyfitDeploymentListBackups($opts) as $b) {
            $backups[] = oxyfitDeploymentRouteClean($b, $opts);
        }
        $releases = [];
        foreach (oxyfitDeploymentListReleases($opts) as $rel) {
            $releases[] = [
                'releaseId' => (string)$rel['releaseId'],
                'createdAt' => (string)$rel['createdAt'],
                'appVersion' => (string)$rel['appVersion'],
                'ecosystemRelease' => (string)$rel['ecosystemRelease'],
                'fileCount' => (int)$rel['fileCount'],
            ];
        }
        $maxUploadBytes = oxyfitDeploymentMaxUploadBytes();
        $upgradeCandidates = oxyfitDeploymentUpgradeCandidates($opts);
        $pendingAutoUpgrade = null;
        if (!empty($upgradeCandidates[0])) {
            $pendingAutoUpgrade = [
                'uploadId' => (string)$upgradeCandidates[0]['uploadId'],
                'version' => (string)$upgradeCandidates[0]['version'],
                'originalName' => (string)($upgradeCandidates[0]['originalName'] ?? 'release.zip'),
            ];
        }
        jsonResponse([
            'success' => true,
            'installation' => oxyfitDeploymentRouteStatePayload($state, $opts),
            'uploads' => $uploads,
            'runs' => $runs,
            'backups' => $backups,
            'releases' => $releases,
            'logs' => oxyfitDeploymentRouteLogs($opts),
            'autoUpgrade' => [
                'enabled' => true,
                'policy' => 'A release package uploaded by a ROOT user is applied automatically, on that user\'s behalf, through the verified deployment workflow (backup, maintenance mode, migrations, health checks, rollback) when the installation is healthy and all checks pass.',
                'pending' => $pendingAutoUpgrade,
            ],
            'limits' => [
                'maxUploadMb' => (int)round($maxUploadBytes / 1048576),
                'phpUploadLimit' => (string)(ini_get('upload_max_filesize') ?: ''),
            ],
            'stepUpValid' => oxyfitRootStepUpValid(),
            'storageReady' => !empty($storage['ok']),
            'timestamp' => date('c'),
        ]);
    }

    /* -------------------- Upload release ZIP -------------------- */
    if ($path === '/deployment/upload' && $method === 'POST') {
        $user = oxyfitDeploymentRouteRequireRoot('upload');
        requireRootStepUp($_POST);
        if (!isset($_FILES['release']) || !is_array($_FILES['release'])) {
            jsonError('Select a release ZIP file to upload.', 400);
        }
        $opts = array_merge(oxyfitDeploymentRouteOpts($user), ['actorUsername' => (string)($user['username'] ?? 'root')]);
        $res = oxyfitDeploymentStoreUpload($_FILES['release'], $opts);
        if (empty($res['ok'])) {
            logAudit('deployment', 'upload_rejected', 'deployment', (string)($res['uploadId'] ?? 'upload'), 'Release ZIP rejected by validation.', ['error' => (string)($res['error'] ?? '')], $user);
            jsonError((string)($res['error'] ?? 'Release ZIP could not be uploaded.'), 422, [
                'uploadId' => (string)($res['uploadId'] ?? ''),
                'validation' => oxyfitDeploymentRouteClean($res['validation'] ?? null, $opts),
            ]);
        }
        logAudit('deployment', 'upload_accepted', 'deployment', (string)$res['uploadId'], 'Release ZIP uploaded and validated.', ['package' => (string)($res['meta']['preview']['sha256'] ?? ''), 'version' => (string)($res['meta']['version'] ?? '')], $user);
        // Always auto-upgrade: a validated newer package is automatically previewed
        // and applied through the full verified deployment workflow when safe.
        $auto = oxyfitDeploymentAutoUpgrade($opts);
        $autoClean = oxyfitDeploymentRouteClean($auto, $opts);
        $message = 'Release package uploaded and validated safely.';
        if (!empty($auto['ok']) && ($auto['status'] ?? '') === 'completed') {
            $message = 'Release package uploaded, validated and automatically upgraded to v' . (string)($auto['toVersion'] ?? '');
        } elseif (($auto['status'] ?? '') === 'blocked' || ($auto['status'] ?? '') === 'failed') {
            $message = (string)($auto['message'] ?? $auto['error'] ?? 'Release package uploaded; automatic upgrade needs review.');
        }
        jsonResponse([
            'success' => true,
            'message' => $message,
            'uploadId' => (string)$res['uploadId'],
            'upload' => oxyfitDeploymentRouteClean($res['meta'], $opts),
            'autoUpgrade' => $autoClean,
        ]);
    }

    /* -------------------- Always auto-upgrade -------------------- */
    if ($path === '/deployment/auto-upgrade' && $method === 'POST') {
        $user = oxyfitDeploymentRouteRequireRoot('auto_upgrade');
        $body = getJsonBody();
        requireRootStepUp($body);
        $opts = array_merge(oxyfitDeploymentRouteOpts($user), ['actorUsername' => (string)($user['username'] ?? 'root')]);
        $res = oxyfitDeploymentAutoUpgrade($opts);
        $clean = oxyfitDeploymentRouteClean($res, $opts);
        $ok = !empty($res['ok']);
        $status = (string)($res['status'] ?? '');
        $statusCode = $ok ? 200 : (in_array($status, ['blocked', 'skipped'], true) ? 409 : 422);
        $message = $ok
            ? ($status === 'completed'
                ? 'Verified automatic upgrade completed for v' . (string)($res['toVersion'] ?? '')
                : (string)($res['message'] ?? 'Platform is already up to date.'))
            : (string)($res['message'] ?? $res['error'] ?? 'Automatic upgrade was not applied.');
        if ($status === 'completed' || $status === 'failed' || $status === 'blocked') {
            logAudit('deployment', 'auto_upgrade_' . $status, 'deployment', (string)($res['runId'] ?? $res['uploadId'] ?? 'auto-upgrade'), $message, ['fromVersion' => (string)($res['fromVersion'] ?? ''), 'toVersion' => (string)($res['toVersion'] ?? '')], $user);
        }
        jsonResponse([
            'success' => $ok,
            'message' => $message,
            'autoUpgrade' => $clean,
        ], $statusCode);
    }

    /* -------------------- Preview package / migration plan -------------------- */
    if ($path === '/deployment/preview' && $method === 'POST') {
        $user = oxyfitDeploymentRouteRequireRoot('preview');
        $body = getJsonBody();
        $uploadId = trim((string)($body['uploadId'] ?? ''));
        if (!oxyfitDeploymentValidateId($uploadId)) jsonError('Uploaded package identifier is invalid.', 400);
        $opts = oxyfitDeploymentRouteOpts($user);
        $previewState = oxyfitDeploymentDetectState($opts);
        if (($previewState['state'] ?? '') === 'not_installed' && !empty($previewState['safeToInstallFresh'])) {
            $opts['allowFreshInstall'] = true;
        }
        $res = oxyfitDeploymentPreviewUpload($uploadId, $opts);
        if (empty($res['ok'])) {
            $errs = array_map(fn($e) => oxyfitDeploymentStripPaths((string)$e, $opts), (array)($res['errors'] ?? ['Release preview failed.']));
            jsonError('Release preview failed: ' . implode(' ', array_slice($errs, 0, 4)), 422, [
                'preview' => oxyfitDeploymentRouteClean($res, $opts),
            ]);
        }
        jsonResponse([
            'success' => true,
            'message' => !empty($res['canDeploy']) ? 'Release package is compatible and ready for deployment.' : 'Release package validated, but blocking checks require attention.',
            'preview' => oxyfitDeploymentRouteClean($res, $opts),
        ]);
    }

    /* -------------------- Deploy / upgrade -------------------- */
    if ($path === '/deployment/deploy' && $method === 'POST') {
        $user = oxyfitDeploymentRouteRequireRoot('deploy');
        $body = getJsonBody();
        requireRootStepUp($body);
        $uploadId = trim((string)($body['uploadId'] ?? ''));
        if (!oxyfitDeploymentValidateId($uploadId)) jsonError('Uploaded package identifier is invalid.', 400);
        $opts = array_merge(oxyfitDeploymentRouteOpts($user), ['actorUsername' => (string)($user['username'] ?? 'root')]);
        $state = oxyfitDeploymentDetectState($opts);
        if (($state['state'] ?? '') === 'not_installed') {
            if (empty($body['confirmFreshInstall']) || empty($body['allowFreshInstall'])) {
                jsonError('Fresh installation requires explicit confirmation. Existing data is never overwritten.', 400);
            }
            $opts['allowFreshInstall'] = true;
        } else {
            if (empty($body['confirmUpgrade'])) {
                jsonError('Confirm the upgrade before starting deployment.', 400);
            }
        }
        $res = oxyfitDeploymentDeployUpload($uploadId, $opts);
        $ok = !empty($res['ok']);
        $statusCode = $ok ? 200 : ((($res['status'] ?? '') === 'blocked') ? 409 : 422);
        $clean = oxyfitDeploymentRouteClean($res, $opts);
        jsonResponse([
            'success' => $ok,
            'message' => $ok
                ? (string)($res['message'] ?? 'Deployment completed successfully.')
                : (string)($res['error'] ?? 'Deployment did not complete.'),
            'deploy' => $clean,
        ], $statusCode);
    }

    /* -------------------- Run history & logs -------------------- */
    if (($path === '/deployment/runs' || $path === '/deployment/run') && $isGet) {
        $user = oxyfitDeploymentRouteRequireRoot();
        $opts = oxyfitDeploymentRouteOpts($user);
        if ($path === '/deployment/run' || !empty($_GET['runId'])) {
            $runId = trim((string)($_GET['runId'] ?? ''));
            if (!oxyfitDeploymentValidateId($runId)) jsonError('Deployment run identifier is invalid.', 400);
            $run = oxyfitDeploymentLoadRun($runId, $opts);
            if (!is_array($run)) jsonError('Deployment run was not found.', 404);
            jsonResponse(['success' => true, 'run' => oxyfitDeploymentRouteRunPayload($run, $opts)]);
        }
        $runs = [];
        foreach (array_slice(oxyfitDeploymentListRuns($opts), 0, 100) as $r) {
            $runs[] = oxyfitDeploymentRouteRunPayload($r, $opts);
        }
        jsonResponse(['success' => true, 'runs' => $runs]);
    }

    if ($path === '/deployment/logs' && $isGet) {
        $user = oxyfitDeploymentRouteRequireRoot();
        $opts = oxyfitDeploymentRouteOpts($user);
        jsonResponse(['success' => true, 'logs' => oxyfitDeploymentRouteLogs($opts)]);
    }

    /* -------------------- Releases / previous release restore -------------------- */
    if ($path === '/deployment/releases' && $isGet) {
        $user = oxyfitDeploymentRouteRequireRoot();
        $opts = oxyfitDeploymentRouteOpts($user);
        $out = [];
        foreach (oxyfitDeploymentListReleases($opts) as $rel) {
            $out[] = [
                'releaseId' => (string)$rel['releaseId'],
                'createdAt' => (string)$rel['createdAt'],
                'appVersion' => (string)$rel['appVersion'],
                'ecosystemRelease' => (string)$rel['ecosystemRelease'],
                'fileCount' => (int)$rel['fileCount'],
            ];
        }
        jsonResponse(['success' => true, 'releases' => $out]);
    }

    if ($path === '/deployment/restore-release' && $method === 'POST') {
        $user = oxyfitDeploymentRouteRequireRoot('restore_release');
        $body = getJsonBody();
        requireRootStepUp($body);
        $releaseId = trim((string)($body['releaseId'] ?? ''));
        if (!oxyfitDeploymentValidateId($releaseId)) jsonError('Release snapshot identifier is invalid.', 400);
        if (empty($body['confirmRestore'])) jsonError('Confirm restoring the previous release files.', 400);
        $opts = oxyfitDeploymentRouteOpts($user);
        $res = oxyfitDeploymentRestoreRelease($releaseId, $opts);
        $ok = !empty($res['ok']);
        $statusCode = $ok ? 200 : ((($res['status'] ?? '') === 'blocked') ? 409 : 422);
        jsonResponse([
            'success' => $ok,
            'message' => $ok ? (string)($res['message'] ?? 'Previous release restored.') : (string)($res['error'] ?? 'Previous release restore failed.'),
            'restore' => oxyfitDeploymentRouteClean($res, $opts),
        ], $statusCode);
    }

    /* -------------------- Backups -------------------- */
    if ($path === '/deployment/backups' && $isGet) {
        $user = oxyfitDeploymentRouteRequireRoot();
        $opts = oxyfitDeploymentRouteOpts($user);
        $backups = [];
        foreach (oxyfitDeploymentListBackups($opts) as $b) {
            $backups[] = oxyfitDeploymentRouteClean($b, $opts);
        }
        jsonResponse(['success' => true, 'backups' => $backups]);
    }

    if ($path === '/deployment/backup' && $method === 'POST') {
        $user = oxyfitDeploymentRouteRequireRoot('backup');
        $body = getJsonBody();
        requireRootStepUp($body);
        $opts = array_merge(oxyfitDeploymentRouteOpts($user), ['actorUsername' => (string)($user['username'] ?? 'root')]);
        $res = oxyfitDeploymentBackupCreate(array_merge($opts, ['backupType' => 'manual']));
        if (empty($res['ok'])) {
            jsonError('Backup failed: ' . oxyfitDeploymentStripPaths((string)($res['error'] ?? 'unknown error'), $opts), 422);
        }
        jsonResponse([
            'success' => true,
            'message' => 'Verified backup created safely outside the webroot.',
            'backup' => oxyfitDeploymentRouteClean($res, $opts),
        ]);
    }

    if ($path === '/deployment/backups/verify' && $method === 'POST') {
        $user = oxyfitDeploymentRouteRequireRoot();
        $body = getJsonBody();
        $backupId = trim((string)($body['backupId'] ?? ''));
        if (!oxyfitDeploymentValidateId($backupId)) jsonError('Backup identifier is invalid.', 400);
        $opts = oxyfitDeploymentRouteOpts($user);
        $res = oxyfitDeploymentVerifyBackup($backupId, $opts);
        $ok = !empty($res['ok']);
        jsonResponse([
            'success' => $ok,
            'message' => $ok ? 'Backup integrity verified successfully.' : 'Backup verification failed.',
            'verification' => oxyfitDeploymentRouteClean($res, $opts),
        ], $ok ? 200 : 422);
    }

    if ($path === '/deployment/restore-backup' && $method === 'POST') {
        $user = oxyfitDeploymentRouteRequireRoot('restore_backup');
        $body = getJsonBody();
        requireRootStepUp($body);
        $backupId = trim((string)($body['backupId'] ?? ''));
        if (!oxyfitDeploymentValidateId($backupId)) jsonError('Backup identifier is invalid.', 400);
        $phrase = strtoupper(trim((string)($body['confirmPhrase'] ?? '')));
        if ($phrase !== 'RESTORE VERIFIED BACKUP' || empty($body['explicitAuthorised'])) {
            jsonError("Explicit authorisation is required. Type 'RESTORE VERIFIED BACKUP' to confirm this maintenance operation.", 400);
        }
        $opts = array_merge(oxyfitDeploymentRouteOpts($user), [
            'explicitAuthorised' => true,
            'actorUsername' => (string)($user['username'] ?? 'root'),
        ]);
        $res = oxyfitDeploymentRestoreBackup($backupId, $opts);
        $ok = !empty($res['ok']);
        logAudit('deployment', $ok ? 'backup_restored_via_api' : 'backup_restore_failed_via_api', 'deployment', $backupId, $ok ? 'Verified backup restored via Deployment console.' : 'Backup restore failed via Deployment console.', ['backupId' => $backupId, 'safetyBackupId' => (string)($res['safetyBackupId'] ?? '')], $user);
        jsonResponse([
            'success' => $ok,
            'message' => $ok ? (string)($res['message'] ?? 'Verified backup restored.') : (string)($res['error'] ?? 'Backup restore failed.'),
            'restore' => oxyfitDeploymentRouteClean($res, $opts),
        ], $ok ? 200 : 422);
    }

    jsonError('Method not allowed for deployment route.', 405);
}
