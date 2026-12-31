<?php
/**
 * Data export centre: dataset catalogue, export requests (inline or queued), history and
 * owner-only secure downloads. The legacy GET /api/exports/data stream stays available.
 */

require_once __DIR__ . '/../../includes/services/export_centre.php';

function handleExportCentreRoutes($path, $method) {
    if (strpos($path, '/export-centre') !== 0) return;
    $db = getDB();
    if (!$db) return;
    oxyfitMessagingJsonErrors(function () use ($db, $path, $method) {
        if ($path === '/export-centre/datasets' && $method === 'GET') {
            $user = requireAuth();
            jsonResponse(['success' => true, 'datasets' => oxyfitExportAvailable($user), 'formats' => (isRootUser($user) || isTenantAdmin($user)) ? OXYFIT_EXPORT_FORMATS : ['csv', 'xlsx', 'pdf'], 'limits' => ['maxRows' => OXYFIT_EXPORT_MAX_ROWS, 'inlineRows' => OXYFIT_EXPORT_INLINE_ROWS, 'pdfMaxRows' => OXYFIT_EXPORT_PDF_MAX_ROWS, 'ttlDays' => OXYFIT_EXPORT_TTL_DAYS]]);
        }
        if ($path === '/export-centre/jobs') {
            $user = requireAuth();
            if ($method === 'GET') jsonResponse(['success' => true, 'jobs' => oxyfitExportHistory($db, $user, $_GET)]);
            if ($method === 'POST') jsonResponse(['success' => true, 'job' => oxyfitExportRequest($db, $user, getJsonBody())], 201);
        }
        if (preg_match('#^/export-centre/jobs/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'GET') {
            $user = requireAuth();
            jsonResponse(['success' => true, 'job' => oxyfitExportJob($db, $user, $m[1])]);
        }
        if (preg_match('#^/export-centre/jobs/([A-Za-z0-9_-]+)/download$#', $path, $m) && $method === 'GET') {
            $user = requireAuth();
            $file = oxyfitExportDownloadFile($db, $user, $m[1]);
            header('Content-Type: ' . $file['type']);
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $file['name']) . '"');
            header('Content-Length: ' . filesize($file['path']));
            header('X-Content-Type-Options: nosniff');
            readfile($file['path']);
            exit;
        }
    });
}
