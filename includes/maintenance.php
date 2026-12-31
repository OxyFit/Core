<?php
/**
 * Upgrade maintenance mode. While a ROOT upgrade changes the database or application files,
 * non-ROOT API requests receive 503 so no business write lands mid-migration.
 *
 * Maintenance is only honoured while the deployment lock is held. If the upgrade process dies,
 * the lock lease expires and normal service resumes without manual intervention.
 */

const OXYFIT_MAINTENANCE_FILE = 'config/maintenance.json';
const OXYFIT_MAINTENANCE_MAX_SECONDS = 7200;

function oxyfitMaintenanceRoot(array $opts = []): string {
    return !empty($opts['root']) ? rtrim((string)$opts['root'], '/') : dirname(__DIR__);
}

function oxyfitMaintenanceStatus(array $opts = []): array {
    $root = oxyfitMaintenanceRoot($opts);
    $file = $root . '/' . OXYFIT_MAINTENANCE_FILE;
    if (!is_file($file)) return ['active' => false];
    $data = json_decode((string)@file_get_contents($file), true) ?: [];
    $started = (int)($data['startedAtTs'] ?? 0);
    $lock = json_decode((string)@file_get_contents($root . '/config/deployment.lock'), true) ?: [];
    $lockActive = !empty($lock['runId']) && (int)($lock['expiresAtTs'] ?? 0) > time()
        && (string)$lock['runId'] === (string)($data['runId'] ?? '');
    $fresh = $started > 0 && (time() - $started) < OXYFIT_MAINTENANCE_MAX_SECONDS;
    return [
        'active' => $lockActive && $fresh,
        'stale' => !($lockActive && $fresh),
        'runId' => (string)($data['runId'] ?? ''),
        'startedAt' => (string)($data['startedAt'] ?? ''),
        'reason' => (string)($data['reason'] ?? ''),
    ];
}

function oxyfitMaintenanceStart(string $runId, string $reason, array $opts = []): bool {
    $file = oxyfitMaintenanceRoot($opts) . '/' . OXYFIT_MAINTENANCE_FILE;
    $now = time();
    $ok = @file_put_contents($file, json_encode([
        'runId' => $runId,
        'reason' => $reason,
        'startedAt' => gmdate('c', $now),
        'startedAtTs' => $now,
    ], JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
    if ($ok) @chmod($file, 0640);
    return $ok;
}

/** Ends maintenance. With a run id, only that run's maintenance is cleared. */
function oxyfitMaintenanceEnd(?string $runId = null, array $opts = []): void {
    $file = oxyfitMaintenanceRoot($opts) . '/' . OXYFIT_MAINTENANCE_FILE;
    if (!is_file($file)) return;
    if ($runId !== null) {
        $data = json_decode((string)@file_get_contents($file), true) ?: [];
        if ((string)($data['runId'] ?? '') !== $runId) return;
    }
    @unlink($file);
}

/** API paths that stay available during maintenance (sign-in, version, status, the deployment console). */
function oxyfitMaintenanceAllowedPath(string $path): bool {
    if (in_array($path, ['/version', '/public/version', '/public/system-info', '/public/health', '/admin/operations-health', '/public/branding', '/login', '/login/mfa', '/logout', '/verify-session', '/auth/refresh'], true)) return true;
    return strpos($path, '/deployment/') === 0 || $path === '/deployment';
}
