<?php
// OxyFit - Background Job Queue & Retry Processor

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/smtp.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/notifications.php';

function enqueueJob(PDO $db, $jobType, array $payload, $institutionId = 'inst_default', $branchId = 'HQ', $maxAttempts = 3, $runAt = null) {
    $id = generateUuid('job');
    $now = date('c');
    $stmt = $db->prepare("INSERT INTO job_queue (id, institutionId, branchId, jobType, payloadJson, status, attempts, maxAttempts, runAt, createdAt) VALUES (?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?)");
    $stmt->execute([
        $id,
        $institutionId,
        $branchId,
        $jobType,
        json_encode($payload),
        $maxAttempts,
        $runAt ?: $now,
        $now
    ]);
    return $id;
}

function processPendingJobs(PDO $db, $limit = 20) {
    $now = date('c');
    $safeLimit = max(1, min(100, (int)$limit));
    $stmt = $db->prepare("SELECT * FROM job_queue WHERE status = 'pending' AND (runAt IS NULL OR runAt <= ?) ORDER BY createdAt ASC LIMIT {$safeLimit}");
    $stmt->execute([$now]);
    $jobs = $stmt->fetchAll();

    $processed = 0;
    $succeeded = 0;
    $failed = 0;

    foreach ($jobs as $job) {
        $maxAttempts = max(1, (int)$job['maxAttempts']);
        $payload = json_decode($job['payloadJson'] ?? '{}', true) ?: [];

        // Atomic claim: only one worker may pick up a pending job. The rowCount
        // guard prevents duplicate processing when two cron runs overlap.
        $claim = $db->prepare("UPDATE job_queue SET status = 'processing', attempts = attempts + 1 WHERE id = ? AND status = 'pending'");
        $claim->execute([$job['id']]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        $processed++;
        $attempts = ((int)$job['attempts']) + 1;

        $ok = false;
        $err = null;
        $res = [];
        try {
            if ($job['jobType'] === 'email') {
                $res = dispatchAutomatedEmail($payload);
                $ok = !empty($res['success']);
                $err = $res['error'] ?? null;
            } elseif ($job['jobType'] === 'whatsapp') {
                $res = dispatchWhatsAppMessage($db, $payload);
                $ok = !empty($res['success']);
                $err = $res['error'] ?? null;
            } elseif ($job['jobType'] === 'export') {
                require_once __DIR__ . '/export_centre.php';
                $res = oxyfitExportRun($db, (string)($payload['exportJobId'] ?? ''));
                $ok = !empty($res['success']);
                $err = $res['error'] ?? null;
            } elseif ($job['jobType'] === 'notification') {
                $res = dispatchCentralNotification($db, $payload);
                $ok = !empty($res['success']);
                $err = $res['error'] ?? null;
            } else {
                $err = "Unknown job type: {$job['jobType']}";
            }
        } catch (Throwable $e) {
            $ok = false;
            $err = $e->getMessage();
        }

        if (!$ok && !empty($res['rateLimited'])) {
            $db->prepare("UPDATE job_queue SET status = 'pending', attempts = attempts - 1, runAt = ?, lastError = ? WHERE id = ?")
               ->execute([date('c', time() + 60), $err, $job['id']]);
            continue;
        }
        if (!$ok && !empty($res['consentBlocked'])) {
            $failed++;
            $db->prepare("UPDATE job_queue SET status = 'blocked', lastError = ? WHERE id = ?")->execute([$err, $job['id']]);
            continue;
        }
        if ($ok) {
            $succeeded++;
            $db->prepare("UPDATE job_queue SET status = 'completed', completedAt = ?, lastError = NULL WHERE id = ?")
               ->execute([date('c'), $job['id']]);
        } else {
            if ($attempts < $maxAttempts) {
                $nextRun = date('c', time() + (60 * pow(2, $attempts)));
                $db->prepare("UPDATE job_queue SET status = 'pending', runAt = ?, lastError = ? WHERE id = ?")
                   ->execute([$nextRun, $err, $job['id']]);
            } else {
                $failed++;
                $db->prepare("UPDATE job_queue SET status = 'failed', lastError = ? WHERE id = ?")
                   ->execute([$err, $job['id']]);
                if (function_exists('oxyfitAlertJobFailed')) oxyfitAlertJobFailed((string)$job['jobType'], (string)$err);
            }
        }
    }

    return ['processed' => $processed, 'succeeded' => $succeeded, 'failed' => $failed];
}

/** Queue a transactional email for background delivery (consent and rate limits apply at send time). */
function oxyfitQueueEmail(PDO $db, string $institutionId, string $branchId, string $toEmail, string $toName, string $subject, string $html, string $category = 'general', array $meta = []): string {
    return enqueueJob($db, 'email', [
        'institutionId' => $institutionId, 'branchId' => $branchId, 'targetEmail' => $toEmail, 'targetName' => $toName,
        'subject' => $subject, 'contentHtml' => $html, 'category' => $category, 'meta' => $meta, 'triggeredBy' => 'Automation',
    ], $institutionId, $branchId, 3);
}
