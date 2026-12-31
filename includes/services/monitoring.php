<?php
// OxyFit - Operational monitoring: public liveness probe and platform operations health checks.

function oxyfitConfigPut(PDO $db, string $key, string $value): void {
    $up = $db->prepare("UPDATE config SET `value` = ? WHERE `key` = ?");
    $up->execute([$value, $key]);
    if ($up->rowCount() === 0) {
        try {
            $db->prepare("INSERT INTO config (`key`, `value`) VALUES (?, ?)")->execute([$key, $value]);
        } catch (PDOException $e) {
            // A concurrent writer inserted the key first; store this value over it.
            $db->prepare("UPDATE config SET `value` = ? WHERE `key` = ?")->execute([$value, $key]);
        }
    }
}

function oxyfitConfigGetValue(PDO $db, string $key): ?string {
    $st = $db->prepare("SELECT `value` FROM config WHERE `key` = ? LIMIT 1");
    $st->execute([$key]);
    $v = $st->fetchColumn();
    $st->closeCursor();
    return $v === false ? null : (string)$v;
}

function oxyfitRecordCronHeartbeat(PDO $db, array $stats): void {
    oxyfitConfigPut($db, 'cronLastRun', json_encode([
        'at' => gmdate('c'),
        'processed' => (int)($stats['processed'] ?? 0),
        'failed' => (int)($stats['failed'] ?? 0),
    ]));
}

/** Disk state of the application volume: ok, low (warn) or critical (fail). */
function oxyfitDiskState(string $path): array {
    $free = @disk_free_space($path);
    $total = @disk_total_space($path);
    if (!$free || !$total) return ['status' => 'warn', 'freeMB' => null, 'freePct' => null];
    $freeMb = $free / 1048576;
    $pct = $free / $total * 100;
    $status = ($freeMb < 500 || $pct < 2) ? 'fail' : (($freeMb < 2048 || $pct < 10) ? 'warn' : 'ok');
    return ['status' => $status, 'freeMB' => round($freeMb, 1), 'freePct' => round($pct, 1)];
}

/**
 * Unauthenticated liveness probe for uptime monitors and load balancers. Reports only pass/fail per check;
 * no versions, paths, counts or error text.
 */
function oxyfitPublicHealth(): array {
    $checks = ['database' => 'fail', 'disk' => 'fail'];
    try {
        $db = getDB();
        if ($db && (int)$db->query('SELECT 1')->fetchColumn() === 1) $checks['database'] = 'ok';
    } catch (Throwable $e) {}
    $disk = oxyfitDiskState(dirname(__DIR__, 2));
    $checks['disk'] = $disk['status'] === 'fail' ? 'fail' : 'ok';
    $ok = !in_array('fail', $checks, true);
    return ['httpStatus' => $ok ? 200 : 503, 'body' => ['status' => $ok ? 'ok' : 'down', 'checks' => $checks, 'time' => gmdate('c')]];
}

/** ISO timestamps are stored in mixed offsets; the earlier of the UTC and local renderings keeps windows inclusive. */
function oxyfitMonitorCutoff(int $secondsAgo): string {
    $t = time() - $secondsAgo;
    return min(gmdate('Y-m-d\TH:i:s', $t), date('Y-m-d\TH:i:s', $t));
}

function oxyfitMonitorCount(PDO $db, string $sql, array $params = []): ?int {
    try {
        $st = $db->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Platform operations health for ROOT and external monitoring. Each check reports ok / warn / fail with the
 * measured value and its thresholds. Counts are platform-wide aggregates; no personal data, message
 * content, credentials or error text is returned.
 */
function oxyfitOperationsHealth(PDO $db): array {
    $checks = [];
    $add = function (string $key, string $status, $value, string $rule) use (&$checks) {
        $checks[$key] = ['status' => $status, 'value' => $value, 'rule' => $rule];
    };
    $day = oxyfitMonitorCutoff(86400);
    $hour = oxyfitMonitorCutoff(3600);

    $t = microtime(true);
    try {
        $db->query('SELECT 1')->fetchColumn();
        $ms = (int)round((microtime(true) - $t) * 1000);
        $add('database', $ms > 500 ? 'warn' : 'ok', ['latencyMs' => $ms, 'driver' => $db->getAttribute(PDO::ATTR_DRIVER_NAME)], 'warn above 500 ms');
    } catch (Throwable $e) {
        $add('database', 'fail', null, 'query must succeed');
    }
    $state = json_decode((string)oxyfitConfigGetValue($db, 'schema_migration_state'), true);
    $current = is_array($state) && function_exists('oxyfitMigrationFingerprint') && ($state['fingerprint'] ?? '') === oxyfitMigrationFingerprint();
    $add('schema', $current ? 'ok' : 'warn', ['current' => $current, 'lastMigratedAt' => is_array($state) && !empty($state['completedAt']) ? gmdate('c', (int)$state['completedAt']) : null], 'migrations for this build must have completed');

    $disk = oxyfitDiskState(dirname(__DIR__, 2));
    $add('disk', $disk['status'], ['freeMB' => $disk['freeMB'], 'freePct' => $disk['freePct']], 'warn below 2 GB or 10%, fail below 500 MB or 2%');

    $logFile = (string)ini_get('error_log');
    if ($logFile === '' || !is_file($logFile) || !is_readable($logFile)) {
        $add('php_errors', 'warn', ['configured' => false], 'configure error_log to a readable file');
    } else {
        $size = filesize($logFile);
        $fh = fopen($logFile, 'rb');
        fseek($fh, max(0, $size - 262144));
        $tail = (string)stream_get_contents($fh);
        fclose($fh);
        $fatal = preg_match_all('/PHP (Fatal error|Parse error)|\[(DB|API) Exception\]/', $tail);
        $add('php_errors', $fatal > 0 ? 'warn' : 'ok', ['configured' => true, 'recentFatalOrException' => $fatal, 'logModifiedAt' => gmdate('c', (int)filemtime($logFile))], 'warn on any fatal error or unhandled exception in the last 256 KB of the log');
    }

    $cron = json_decode((string)oxyfitConfigGetValue($db, 'cronLastRun'), true);
    $age = is_array($cron) && !empty($cron['at']) ? time() - (int)strtotime((string)$cron['at']) : null;
    $add('cron', $age === null ? 'fail' : ($age > 3600 ? 'fail' : ($age > 900 ? 'warn' : 'ok')), ['lastRunAt' => $cron['at'] ?? null, 'ageSeconds' => $age], 'warn after 15 min, fail after 60 min or if it has never run');

    $failedJobs = oxyfitMonitorCount($db, "SELECT COUNT(*) FROM job_queue WHERE status = 'failed' AND COALESCE(completedAt, createdAt) >= ?", [$day]);
    $overdue = oxyfitMonitorCount($db, "SELECT COUNT(*) FROM job_queue WHERE status = 'pending' AND runAt IS NOT NULL AND runAt < ?", [oxyfitMonitorCutoff(1800)]);
    $add('jobs', ($failedJobs ?? 0) > 0 || ($overdue ?? 0) > 0 ? 'warn' : 'ok', ['failed24h' => $failedJobs, 'overduePending' => $overdue], 'warn on any failed job in 24 h or pending job overdue by 30 min');

    $payFailed = oxyfitMonitorCount($db, "SELECT COUNT(*) FROM payment_orders WHERE LOWER(status) = 'failed' AND updatedAt >= ?", [$day]);
    $hookErrors = oxyfitMonitorCount($db, "SELECT COUNT(*) FROM payment_webhook_events WHERE outcome = 'error' AND updatedAt >= ?", [$day]);
    $hookStuck = oxyfitMonitorCount($db, "SELECT COUNT(*) FROM payment_webhook_events WHERE outcome = 'processing' AND updatedAt < ?", [oxyfitMonitorCutoff(900)]);
    $add('payments', ($hookErrors ?? 0) > 0 || ($hookStuck ?? 0) > 0 ? 'fail' : (($payFailed ?? 0) >= 10 ? 'warn' : 'ok'), ['failedOrders24h' => $payFailed, 'webhookErrors24h' => $hookErrors, 'webhooksStuck' => $hookStuck], 'fail on webhook recording errors or webhooks processing over 15 min; warn at 10 failed orders in 24 h');

    $mailFailed = oxyfitMonitorCount($db, "SELECT COUNT(*) FROM email_logs WHERE LOWER(status) = 'failed' AND timestamp >= ?", [$day]);
    $add('email', ($mailFailed ?? 0) > 0 ? 'warn' : 'ok', ['failed24h' => $mailFailed, 'smtpProfiles' => oxyfitMonitorCount($db, "SELECT COUNT(*) FROM smtp_profiles")], 'warn on any failed email in 24 h');
    $waFailed = oxyfitMonitorCount($db, "SELECT COUNT(*) FROM whatsapp_logs WHERE LOWER(status) = 'failed' AND createdAt >= ?", [$day]);
    $add('whatsapp', ($waFailed ?? 0) > 0 ? 'warn' : 'ok', ['failed24h' => $waFailed, 'configured' => oxyfitMonitorCount($db, "SELECT COUNT(*) FROM whatsapp_configs")], 'warn on any failed WhatsApp message in 24 h');

    $loginFailed = oxyfitMonitorCount($db, "SELECT COUNT(*) FROM audit_logs WHERE action = 'login_failed' AND createdAt >= ?", [$hour]);
    $add('auth', ($loginFailed ?? 0) >= 100 ? 'fail' : (($loginFailed ?? 0) >= 20 ? 'warn' : 'ok'), ['failedSignIns1h' => $loginFailed], 'warn at 20 failed sign-ins per hour, fail at 100');

    $latest = null;
    if (function_exists('oxyfitDeploymentListBackups')) {
        foreach (oxyfitDeploymentListBackups() as $b) { if (!empty($b['verified'])) { $latest = $b; break; } }
    }
    $bAge = $latest ? time() - (int)strtotime((string)$latest['verifiedAt']) : null;
    $add('backups', $bAge === null ? 'fail' : ($bAge > 259200 ? 'fail' : ($bAge > 93600 ? 'warn' : 'ok')), ['latestVerifiedAt' => $latest['verifiedAt'] ?? null, 'ageSeconds' => $bAge], 'warn after 26 h, fail after 72 h or if no verified backup exists');

    $add('tls', ...oxyfitTlsCheck());

    $rank = ['ok' => 0, 'warn' => 1, 'fail' => 2];
    $overall = 'ok';
    foreach ($checks as $c) if ($rank[$c['status']] > $rank[$overall]) $overall = $c['status'];
    return ['status' => $overall, 'checkedAt' => gmdate('c'), 'checks' => $checks];
}

/** Certificate expiry for OXYFIT_HEALTH_TLS_HOST (production hostname); skipped when not configured. */
function oxyfitTlsCheck(): array {
    $host = trim((string)(getenv('OXYFIT_HEALTH_TLS_HOST') ?: ''));
    $rule = 'warn within 21 days of expiry, fail within 7 days or if the certificate cannot be read';
    if ($host === '' || !preg_match('/^[A-Za-z0-9.-]+$/', $host)) return ['warn', ['configured' => false], 'set OXYFIT_HEALTH_TLS_HOST to the production hostname; ' . $rule];
    $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $conn = @stream_socket_client("ssl://{$host}:443", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
    if (!$conn) return ['fail', ['configured' => true, 'host' => $host, 'valid' => false], $rule];
    $cert = openssl_x509_parse(stream_context_get_params($conn)['options']['ssl']['peer_certificate'] ?? '');
    fclose($conn);
    $expires = (int)($cert['validTo_time_t'] ?? 0);
    $days = $expires ? (int)floor(($expires - time()) / 86400) : null;
    $status = $days === null || $days < 7 ? 'fail' : ($days < 21 ? 'warn' : 'ok');
    return [$status, ['configured' => true, 'host' => $host, 'valid' => true, 'expiresAt' => $expires ? gmdate('c', $expires) : null, 'daysLeft' => $days], $rule];
}
