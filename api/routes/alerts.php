<?php
/**
 * ROOT > System Operations > Notifications & Alerts, and the signed product ingestion endpoint.
 * Every /alerts route except POST /alerts/ingest requires ROOT; OXYFIT_ALERT_ROOT_USERS (comma-separated
 * usernames) further restricts which ROOT identities may use these controls.
 */

require_once __DIR__ . '/../../includes/services/alert_admin.php';

function oxyfitAlertRequireRoot(): array {
    $user = requireRoot();
    $allow = array_filter(array_map('strtolower', array_map('trim', explode(',', (string)(getenv('OXYFIT_ALERT_ROOT_USERS') ?: '')))));
    if ($allow && !in_array(strtolower((string)($user['username'] ?? '')), $allow, true)) {
        logAudit('auth', 'root_access_denied', 'alerts', '', 'ROOT identity is not on the alerting allowlist.', [], $user);
        jsonError('403 Forbidden. Your ROOT identity is not permitted to manage alerting.', 403);
    }
    return $user;
}

function oxyfitAlertJsonErrors(callable $fn): void {
    try {
        $fn();
    } catch (OutOfBoundsException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 404);
    } catch (InvalidArgumentException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 422);
    } catch (PDOException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 500);
    } catch (RuntimeException $e) {
        error_log('[Alerting API] ' . $e->getMessage());
        jsonError('The alerting request could not be completed. Check the server log.', 500);
    }
}

function oxyfitAlertIngestHeaders(): array {
    $get = static fn(string $n) => (string)($_SERVER['HTTP_X_OXYFIT_' . strtoupper($n)] ?? '');
    return ['product' => $get('product'), 'environment' => $get('environment'), 'timestamp' => $get('timestamp'), 'nonce' => $get('nonce'), 'signature' => $get('signature')];
}

function handleAlertRoutes($path, $method) {
    if (strpos($path, '/alerts') !== 0) return;
    $db = getDB();
    if (!$db) return;

    if ($path === '/alerts/ingest' && $method === 'POST') {
        $body = (string)file_get_contents('php://input', false, null, 0, OXYFIT_ALERT_INGEST_MAX_BYTES + 1);
        [$code, $res] = oxyfitAlertIngest($db, oxyfitAlertIngestHeaders(), $body, (string)getClientIp());
        if ($code >= 500) $GLOBALS['OXYFIT_ALERT_EXPECTED_5XX'] = true;
        jsonResponse($res, $code);
    }

    oxyfitAlertJsonErrors(function () use ($db, $path, $method) {
        $user = oxyfitAlertRequireRoot();

        if ($path === '/alerts/overview' && $method === 'GET') {
            jsonResponse(['success' => true] + oxyfitAlertOverview($db));
        }

        // SMTP
        if ($path === '/alerts/smtp' && $method === 'GET') {
            jsonResponse(['success' => true, 'smtp' => oxyfitSmtpConfigPublic(oxyfitSmtpConfigRow($db)), 'stats' => oxyfitNotifyQueueStats($db)]);
        }
        if ($path === '/alerts/smtp' && $method === 'PUT') {
            $body = getJsonBody();
            $cur = oxyfitSmtpConfigRow($db);
            $credentialChange = (string)($body['smtpPassword'] ?? '') !== '' || !empty($body['clearPassword'])
                || (isset($body['username']) && trim((string)$body['username']) !== (string)$cur['username'])
                || (isset($body['host']) && strtolower(trim((string)$body['host'])) !== (string)$cur['host']);
            if ($credentialChange) requireRootStepUp(['confirmPassword' => (string)($body['confirmPassword'] ?? '')]);
            $in = array_intersect_key($body, array_flip(['host', 'port', 'encryption', 'authEnabled', 'username', 'fromName', 'fromEmail', 'replyTo', 'timeoutSeconds', 'maxAttempts', 'retryBaseSeconds', 'queueRetentionDays', 'sendingDisabled', 'clearPassword']));
            if (isset($body['smtpPassword']) && (string)$body['smtpPassword'] !== '') $in['password'] = (string)$body['smtpPassword'];
            $row = oxyfitSmtpConfigSave($db, $in, $user);
            jsonResponse(['success' => true, 'smtp' => oxyfitSmtpConfigPublic($row)]);
        }
        if ($path === '/alerts/smtp/sending' && $method === 'POST') {
            $body = getJsonBody();
            $row = oxyfitSmtpConfigSave($db, ['sendingDisabled' => empty($body['enabled'])], $user);
            jsonResponse(['success' => true, 'smtp' => oxyfitSmtpConfigPublic($row)]);
        }
        if (in_array($path, ['/alerts/smtp/test-connection', '/alerts/smtp/validate-sender', '/alerts/smtp/test-email'], true) && $method === 'POST') {
            if (!checkRateLimit('alert_smtp_test:' . ($user['id'] ?? 'root'), 10, 300)) jsonError('Too many SMTP tests. Wait a few minutes and try again.', 429);
            $res = match ($path) {
                '/alerts/smtp/test-connection' => oxyfitSmtpTestConnection($db, $user),
                '/alerts/smtp/validate-sender' => oxyfitSmtpValidateSender($db, $user),
                default => oxyfitSmtpSendTest($db, $user, (array)(getJsonBody()['to'] ?? [])),
            };
            jsonResponse(['success' => !empty($res['ok'])] + $res + ['smtp' => oxyfitSmtpConfigPublic(oxyfitSmtpConfigRow($db))]);
        }

        // Recipients
        if ($path === '/alerts/recipients' && $method === 'GET') {
            jsonResponse(['success' => true, 'recipients' => oxyfitAlertRecipientList($db), 'scopes' => OXYFIT_ALERT_RECIPIENT_SCOPES]);
        }
        if ($path === '/alerts/recipients' && $method === 'POST') {
            jsonResponse(['success' => true, 'recipient' => oxyfitAlertRecipientSave($db, getJsonBody(), $user)], 201);
        }
        if (preg_match('#^/alerts/recipients/([A-Za-z0-9_-]+)$#', $path, $m)) {
            if ($method === 'PUT') jsonResponse(['success' => true, 'recipient' => oxyfitAlertRecipientSave($db, getJsonBody(), $user, $m[1])]);
            if ($method === 'DELETE') { oxyfitAlertRecipientDelete($db, $m[1], $user); jsonResponse(['success' => true]); }
        }
        if (preg_match('#^/alerts/recipients/([A-Za-z0-9_-]+)/verify$#', $path, $m) && $method === 'POST') {
            if (!checkRateLimit('alert_smtp_test:' . ($user['id'] ?? 'root'), 10, 300)) jsonError('Too many test messages. Wait a few minutes and try again.', 429);
            $res = oxyfitAlertRecipientVerify($db, $m[1], $user);
            jsonResponse(['success' => !empty($res['ok'])] + $res);
        }

        // Products
        if ($path === '/alerts/products' && $method === 'GET') {
            $rows = $db->query("SELECT * FROM system_alert_products ORDER BY environment, productKey")->fetchAll(PDO::FETCH_ASSOC);
            jsonResponse(['success' => true, 'products' => array_map('oxyfitAlertProductPublic', $rows), 'environments' => OXYFIT_ALERT_ENVIRONMENTS, 'catalog' => oxyfitAlertProductCatalog()]);
        }
        if ($path === '/alerts/products' && $method === 'POST') {
            jsonResponse(['success' => true, 'product' => oxyfitAlertProductPublic(oxyfitAlertProductSave($db, getJsonBody(), $user))], 201);
        }
        if (preg_match('#^/alerts/products/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'PUT') {
            jsonResponse(['success' => true, 'product' => oxyfitAlertProductPublic(oxyfitAlertProductSave($db, getJsonBody(), $user, $m[1]))]);
        }
        if (preg_match('#^/alerts/products/([A-Za-z0-9_-]+)/rotate-secret$#', $path, $m) && $method === 'POST') {
            requireRootStepUp(['confirmPassword' => (string)(getJsonBody()['confirmPassword'] ?? '')]);
            jsonResponse(['success' => true, 'issued' => oxyfitAlertProductRotateSecret($db, $m[1], $user), 'notice' => 'Copy this secret now. It is shown once and stored only in encrypted form.']);
        }

        // Incidents
        if ($path === '/alerts/incidents' && $method === 'GET') {
            jsonResponse(['success' => true] + oxyfitAlertListIncidents($db, $_GET));
        }
        if (preg_match('#^/alerts/incidents/(INC-[A-Z0-9]{6,16})$#', $path, $m) && $method === 'GET') {
            jsonResponse(['success' => true] + oxyfitAlertIncidentDetail($db, $m[1]));
        }
        if (preg_match('#^/alerts/incidents/(INC-[A-Z0-9]{6,16})/(acknowledge|investigate|start|resolve|close|suppress|reopen|assign|escalate|note)$#', $path, $m) && $method === 'POST') {
            $inc = oxyfitAlertTransition($db, $m[1], $m[2], $user, getJsonBody());
            jsonResponse(['success' => true, 'incident' => $inc]);
        }

        // Queue and deliveries
        if ($path === '/alerts/queue' && $method === 'GET') {
            jsonResponse(['success' => true] + oxyfitAlertListQueue($db, $_GET) + ['stats' => oxyfitNotifyQueueStats($db)]);
        }
        if ($path === '/alerts/queue/process' && $method === 'POST') {
            $res = oxyfitNotifyProcessQueue($db, 25);
            oxyfitAlertAudit($db, $user, 'queue_processed', 'notification', 'queue', 'Notification queue processed manually.', is_array($res) ? $res : []);
            jsonResponse(['success' => true, 'result' => $res, 'stats' => oxyfitNotifyQueueStats($db)]);
        }
        if (preg_match('#^/alerts/queue/([A-Za-z0-9_-]+)/(retry|cancel)$#', $path, $m) && $method === 'POST') {
            jsonResponse(['success' => true, 'message' => oxyfitNotifyQueueAction($db, $m[1], $m[2], $user)]);
        }
        if ($path === '/alerts/deliveries' && $method === 'GET') {
            jsonResponse(['success' => true] + oxyfitAlertListDeliveries($db, $_GET));
        }

        // Templates
        if ($path === '/alerts/templates' && $method === 'GET') {
            jsonResponse(['success' => true, 'templates' => oxyfitAlertTemplateList($db)]);
        }
        if (preg_match('#^/alerts/templates/([a-z_]+)/preview$#', $path, $m) && $method === 'POST') {
            jsonResponse(['success' => true, 'preview' => oxyfitAlertTemplatePreview($db, $m[1], getJsonBody())]);
        }
        if (preg_match('#^/alerts/templates/([a-z_]+)$#', $path, $m)) {
            if ($method === 'PUT') jsonResponse(['success' => true, 'preview' => oxyfitAlertTemplateSave($db, $m[1], getJsonBody(), $user)]);
            if ($method === 'DELETE') { oxyfitAlertTemplateReset($db, $m[1], $user); jsonResponse(['success' => true]); }
        }

        // Preferences and rules
        if ($path === '/alerts/preferences' && $method === 'GET') {
            jsonResponse(['success' => true, 'preferences' => oxyfitAlertPolicy($db), 'defaults' => oxyfitAlertDefaultPolicy(), 'rules' => oxyfitAlertListRules($db), 'environment' => oxyfitAlertCurrentEnvironment()]);
        }
        if ($path === '/alerts/preferences' && $method === 'PUT') {
            jsonResponse(['success' => true, 'preferences' => oxyfitAlertSavePolicy($db, getJsonBody(), $user)]);
        }
        if (preg_match('#^/alerts/rules/([a-z0-9_.-]+)$#', $path, $m) && $method === 'PUT') {
            jsonResponse(['success' => true, 'rule' => oxyfitAlertSaveRule($db, $m[1], getJsonBody(), $user)]);
        }

        // Audit
        if ($path === '/alerts/audit' && $method === 'GET') {
            jsonResponse(['success' => true] + oxyfitAlertListAudit($db, $_GET));
        }
        if ($path === '/alerts/run-checks' && $method === 'POST') {
            $res = oxyfitAlertRunScheduled($db);
            oxyfitAlertAudit($db, $user, 'scheduler_run', 'scheduler', 'alerts', 'Alert checks run manually.');
            jsonResponse(['success' => true, 'result' => $res]);
        }

        jsonError('Alerting endpoint not found.', 404);
    });
}
