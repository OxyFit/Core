<?php
// OxyFit - Background Queue Worker & cPanel CLI Cron Job Executor

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/queue.php';
require_once __DIR__ . '/../includes/services/workflows.php';
require_once __DIR__ . '/../includes/demo_data.php';
require_once __DIR__ . '/../includes/deployment.php';
require_once __DIR__ . '/../includes/services/refunds.php';
require_once __DIR__ . '/../includes/services/crm_enterprise.php';

$isAuthorizedCron = (php_sapi_name() === 'cli');
if (!$isAuthorizedCron) {
    // Secrets are accepted only via the X-Cron-Secret header (never query string, which leaks in logs/referrers).
    $providedSecret = trim((string)($_SERVER['HTTP_X_CRON_SECRET'] ?? ''));
    $envSecret = trim((string)(getenv('OXYFIT_CRON_SECRET') ?: ''));
    $dbSecret = '';
    if ($dbChk = getDB()) {
        try { $dbSecret = oxyfitGetCronSecret($dbChk); } catch (Throwable $e) {}
    }
    $expectedSecret = $envSecret !== '' ? $envSecret : $dbSecret;
    if ($expectedSecret !== '' && $providedSecret !== '' && hash_equals($expectedSecret, $providedSecret)) {
        $isAuthorizedCron = true;
    } else {
        $cronUser = getCurrentUser();
        if ($cronUser && isRootUser($cronUser)) {
            $isAuthorizedCron = true;
        }
    }
}

if (!$isAuthorizedCron) {
    http_response_code(403);
    die("403 Forbidden: CLI, Valid Cron Secret, or Root Administrator Access Required.\n");
}

error_reporting(E_ALL);
ini_set('display_errors', '0');

$timestamp = date('Y-m-d H:i:s');
$db = getDB();
$jobStats = ['processed' => 0, 'succeeded' => 0, 'failed' => 0];
$wfStats = ['scheduledExecuted' => 0];
$demoStats = ['ran' => false, 'skipped' => true, 'status' => 'idle', 'message' => ''];
$autoUpgradeStats = ['status' => 'skipped', 'message' => 'Installation is not ready for automatic upgrade.'];

$maintenanceActive = !empty(oxyfitMaintenanceStatus()['active']);
if ($db && !$maintenanceActive) {
    try {
        $wfStats = runScheduledWorkflows($db);
        $jobStats = processPendingJobs($db, 50);
        try {
            require_once __DIR__ . '/../includes/services/export_centre.php';
            oxyfitExportPurgeExpired($db);
        } catch (Throwable $t) {
            error_log('[Cron Export Purge] ' . $t->getMessage());
        }
        // Hourly idempotent demo dataset restoration (respects enable/disable + 1h interval).
        $demoStats = oxyfitDemoCronTick($db);
        try {
            $lastRecon = (string)($db->query("SELECT MAX(startedAt) FROM payment_reconciliation_runs WHERE triggerSource = 'cron'")->fetchColumn() ?: '');
            if ($lastRecon === '' || strtotime($lastRecon) <= time() - 900) {
                $recon = oxyfitReconcilePayments($db, ['institutionId' => null, 'limit' => 20, 'trigger' => 'cron']);
                if ($recon['stats']['fixed'] + $recon['stats']['mismatch'] + $recon['stats']['error'] > 0) {
                    logActivity('Payment Reconciliation', "Checked {$recon['stats']['checked']} payment item(s): {$recon['stats']['fixed']} fixed, {$recon['stats']['mismatch']} need review, {$recon['stats']['error']} errors.", 'system', 'cPanel Cron');
                }
            }
        } catch (Throwable $t) {
            error_log('[Cron Reconciliation Error] ' . $t->getMessage());
        }
        try {
            $crmReturns = oxyfitCrmProcessDueReturns($db);
            $crmTriggers = oxyfitCrmRunScheduledTriggers($db, null, 300);
            if (($crmReturns['returned'] ?? 0) + ($crmTriggers['rulesExecuted'] ?? 0) > 0) {
                logActivity('CRM Automation', "Returned " . (int)($crmReturns['returned'] ?? 0) . " covered lead(s); executed {$crmTriggers['rulesExecuted']} scheduled rule run(s).", 'system', 'cPanel Cron');
            }
        } catch (Throwable $t) {
            error_log('[Cron CRM Error] ' . $t->getMessage());
        }
        try {
            require_once __DIR__ . '/../includes/services/geo.php';
            oxyfitGeoPurgeOldCoordinates($db);
        } catch (Throwable $t) {
            error_log('[Cron Geo Retention] ' . $t->getMessage());
        }
        $demoNote = !empty($demoStats['ran'])
            ? " demo restore: {$demoStats['status']} ({$demoStats['message']})"
            : " demo restore: skipped" . (!empty($demoStats['reason']) ? " ({$demoStats['reason']})" : '');
        logActivity(
            'Automated Cron Sync',
            "Cron executed: {$jobStats['processed']} jobs processed ({$jobStats['succeeded']} succeeded, {$jobStats['failed']} failed), {$wfStats['scheduledExecuted']} scheduled workflow(s).{$demoNote}",
            'system',
            'cPanel Cron'
        );
    } catch (Throwable $t) {
        error_log('[Cron Error] ' . $t->getMessage());
    }
}

// Always auto-upgrade: validated newer release packages are applied through the
// safe verified deployment workflow when the installation is healthy.
if (is_file(__DIR__ . '/../config/database.php') && is_file(__DIR__ . '/../config/installed.lock')) {
    try {
        $auto = oxyfitDeploymentAutoUpgrade([
            'actor' => ['id' => 'system', 'username' => 'auto-upgrade', 'role' => 'root'],
            'actorUsername' => 'auto-upgrade',
        ]);
        $autoUpgradeStats = [
            'status' => (string)($auto['status'] ?? 'skipped'),
            'message' => (string)($auto['message'] ?? $auto['error'] ?? ''),
            'fromVersion' => (string)($auto['fromVersion'] ?? ''),
            'toVersion' => (string)($auto['toVersion'] ?? ''),
        ];
        if (in_array($autoUpgradeStats['status'], ['completed', 'failed', 'blocked'], true)) {
            logActivity(
                $autoUpgradeStats['status'] === 'completed' ? 'Automatic Platform Upgrade' : 'Automatic Platform Upgrade Paused',
                $autoUpgradeStats['status'] === 'completed'
                    ? "Platform automatically upgraded to v{$autoUpgradeStats['toVersion']} through the verified deployment workflow."
                    : 'Automatic platform upgrade needs administrator review: ' . $autoUpgradeStats['message'],
                'system',
                'Auto Upgrade'
            );
        }
    } catch (Throwable $t) {
        $autoUpgradeStats = ['status' => 'failed', 'message' => 'Automatic upgrade check failed.'];
        error_log('[Cron Auto-Upgrade Error] ' . $t->getMessage());
    }
}

if ($db) {
    try {
        require_once __DIR__ . '/../includes/services/monitoring.php';
        oxyfitRecordCronHeartbeat($db, $jobStats);
    } catch (Throwable $t) {
        error_log('[Cron Heartbeat Error] ' . $t->getMessage());
    }
    try {
        require_once __DIR__ . '/../includes/services/alerting.php';
        $alertStats = oxyfitAlertRunScheduled($db);
        $q = $alertStats['queue'] ?? null;
        if (is_array($q) && (($q['sent'] ?? 0) + ($q['failed'] ?? 0)) > 0) {
            logActivity('Alert Notifications', "Alert queue: " . (int)($q['sent'] ?? 0) . " accepted by SMTP, " . (int)($q['failed'] ?? 0) . " failed, " . (int)($q['retrying'] ?? 0) . " retrying.", 'system', 'cPanel Cron');
        }
    } catch (Throwable $t) {
        error_log('[Cron Alerting Error] ' . $t->getMessage());
    }
} elseif (is_file(__DIR__ . '/../config/installed.lock')) {
    oxyfitAlertSpoolWrite(['product' => 'core', 'category' => 'database', 'module' => 'database', 'component' => 'database', 'severity' => 'critical',
        'title' => 'Database unavailable', 'source' => 'cron', 'fingerprintKey' => 'db.unavailable', 'description' => 'Scheduled tasks could not connect to the database.']);
}

echo "[{$timestamp}] OxyFit Cron Sync Completed (Processed: {$jobStats['processed']}, Succeeded: {$jobStats['succeeded']}, Failed: {$jobStats['failed']}, Workflows: {$wfStats['scheduledExecuted']}, DemoRestore: " . (!empty($demoStats['ran']) ? (string)$demoStats['status'] : 'skipped') . ", AutoUpgrade: {$autoUpgradeStats['status']}).\n";
