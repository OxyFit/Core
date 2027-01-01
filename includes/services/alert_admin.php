<?php
/**
 * ROOT-facing read models and actions for Notifications & Alerts, plus the signed product ingestion
 * endpoint used by WWW, Docs, Legal (and any other registered product).
 */

require_once __DIR__ . '/alerting.php';

const OXYFIT_ALERT_INGEST_MAX_BYTES = 65536;
const OXYFIT_ALERT_INGEST_SKEW = 300;

function oxyfitAlertPage(array $q, int $max = 100): array {
    $limit = max(1, min($max, (int)($q['limit'] ?? 25)));
    $page = max(1, (int)($q['page'] ?? 1));
    return [$limit, ($page - 1) * $limit, $page];
}

function oxyfitAlertOverview(PDO $db): array {
    oxyfitAlertWatchdog($db);
    $products = [];
    foreach ($db->query("SELECT * FROM system_alert_products ORDER BY CASE environment WHEN 'production' THEN 0 ELSE 1 END, environment, productKey")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $products[] = oxyfitAlertProductHealth($db, $p);
    }
    $bySev = [];
    $ph = implode(',', array_fill(0, count(OXYFIT_ALERT_OPEN_STATUSES), '?'));
    $st = $db->prepare("SELECT severity, COUNT(*) c FROM system_alert_incidents WHERE status IN ({$ph}) AND status <> 'suppressed' GROUP BY severity");
    $st->execute(OXYFIT_ALERT_OPEN_STATUSES);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $bySev[$r['severity']] = (int)$r['c'];
    return [
        'environment' => oxyfitAlertCurrentEnvironment(),
        'products' => $products,
        'services' => oxyfitAlertServiceHealth($db),
        'openBySeverity' => $bySev,
        'queue' => oxyfitNotifyQueueStats($db),
        'smtp' => oxyfitSmtpConfigPublic(oxyfitSmtpConfigRow($db)),
        'scheduler' => oxyfitAlertGetSetting($db, 'schedulerLastRun', null),
        'generatedAt' => oxyfitAlertNow(),
    ];
}

function oxyfitAlertIncidentDetail(PDO $db, string $id): array {
    $inc = oxyfitAlertIncident($db, $id);
    if (!$inc) throw new OutOfBoundsException('Incident not found.');
    $ev = $db->prepare("SELECT id, eventType, severity, message, actor, createdAt FROM system_alert_events WHERE incidentId = ? ORDER BY createdAt DESC LIMIT 200");
    $ev->execute([$id]);
    $q = $db->prepare("SELECT id, templateKey, recipient, status, attempts, nextRetryAt, lastError, createdAt, sentAt FROM system_notification_queue WHERE incidentId = ? ORDER BY createdAt DESC LIMIT 50");
    $q->execute([$id]);
    $d = $db->prepare("SELECT id, recipient, status, smtpCode, error, attemptedAt FROM system_notification_deliveries WHERE incidentId = ? ORDER BY attemptedAt DESC LIMIT 100");
    $d->execute([$id]);
    $related = [];
    if (!empty($inc['relatedIncidentId'])) $related[] = $inc['relatedIncidentId'];
    $r = $db->prepare("SELECT id FROM system_alert_incidents WHERE relatedIncidentId = ? LIMIT 10");
    $r->execute([$id]);
    $related = array_merge($related, $r->fetchAll(PDO::FETCH_COLUMN));
    $inc['logRefs'] = oxyfitAlertDecode($inc['logRefsJson'] ?? null, []);
    unset($inc['logRefsJson'], $inc['fingerprint']);
    return ['incident' => $inc, 'history' => $ev->fetchAll(PDO::FETCH_ASSOC), 'queue' => $q->fetchAll(PDO::FETCH_ASSOC), 'deliveries' => $d->fetchAll(PDO::FETCH_ASSOC), 'related' => $related];
}

function oxyfitAlertListQueue(PDO $db, array $q): array {
    [$limit, $offset, $page] = oxyfitAlertPage($q);
    $where = [];
    $args = [];
    if (!empty($q['status'])) { $where[] = 'status = ?'; $args[] = (string)$q['status']; }
    if (!empty($q['category'])) { $where[] = 'category = ?'; $args[] = (string)$q['category']; }
    $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $c = $db->prepare("SELECT COUNT(*) FROM system_notification_queue {$w}");
    $c->execute($args);
    $st = $db->prepare("SELECT id, incidentId, templateKey, category, recipient, ccJson, bccJson, subject, status, attempts, maxAttempts, nextRetryAt, lastError, createdAt, lastAttemptAt, sentAt, expiresAt FROM system_notification_queue {$w} ORDER BY createdAt DESC LIMIT {$limit} OFFSET {$offset}");
    $st->execute($args);
    $rows = array_map(function ($r) {
        $r['cc'] = oxyfitAlertDecode($r['ccJson'], []);
        $r['bcc'] = oxyfitAlertDecode($r['bccJson'], []);
        unset($r['ccJson'], $r['bccJson']);
        return $r;
    }, $st->fetchAll(PDO::FETCH_ASSOC));
    return ['items' => $rows, 'total' => (int)$c->fetchColumn(), 'page' => $page, 'limit' => $limit];
}

function oxyfitAlertListDeliveries(PDO $db, array $q): array {
    [$limit, $offset, $page] = oxyfitAlertPage($q);
    $where = '';
    $args = [];
    if (!empty($q['status'])) { $where = 'WHERE status = ?'; $args[] = (string)$q['status']; }
    $c = $db->prepare("SELECT COUNT(*) FROM system_notification_deliveries {$where}");
    $c->execute($args);
    $st = $db->prepare("SELECT id, messageId, queueId, incidentId, recipient, status, smtpCode, error, attemptedAt, deliveredAt FROM system_notification_deliveries {$where} ORDER BY attemptedAt DESC LIMIT {$limit} OFFSET {$offset}");
    $st->execute($args);
    return ['items' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$c->fetchColumn(), 'page' => $page, 'limit' => $limit];
}

function oxyfitAlertListAudit(PDO $db, array $q): array {
    [$limit, $offset, $page] = oxyfitAlertPage($q);
    $total = (int)$db->query("SELECT COUNT(*) FROM system_notification_audit_logs")->fetchColumn();
    $st = $db->query("SELECT id, actorName, action, targetType, targetId, summary, ipAddress, createdAt FROM system_notification_audit_logs ORDER BY createdAt DESC LIMIT {$limit} OFFSET {$offset}");
    return ['items' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'limit' => $limit];
}

function oxyfitAlertListRules(PDO $db): array {
    $out = [];
    foreach (array_keys(oxyfitAlertRuleDefaults()) as $key) $out[] = ['ruleKey' => $key] + oxyfitAlertRule($db, $key);
    return $out;
}

function oxyfitAlertSaveRule(PDO $db, string $key, array $in, array $actor): array {
    if (!isset(oxyfitAlertRuleDefaults()[$key])) throw new OutOfBoundsException('Rule not found.');
    $cur = oxyfitAlertRule($db, $key);
    $sev = strtolower((string)($in['severity'] ?? $cur['severity']));
    if (!isset(OXYFIT_ALERT_SEVERITIES[$sev])) throw new InvalidArgumentException('Choose a valid severity.');
    $threshold = (int)($in['threshold'] ?? $cur['threshold']);
    $window = (int)($in['window'] ?? $cur['window']);
    if ($threshold < 1 || $threshold > 10000) throw new InvalidArgumentException('Threshold must be between 1 and 10000.');
    if ($window < 30 || $window > 604800) throw new InvalidArgumentException('Window must be between 30 seconds and 7 days.');
    $enabled = array_key_exists('enabled', $in) ? (filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : (int)$cur['enabled'];
    $now = oxyfitAlertNow();
    $up = $db->prepare("UPDATE system_alert_rules SET severity = ?, thresholdCount = ?, windowSeconds = ?, enabled = ?, updatedAt = ? WHERE ruleKey = ?");
    $up->execute([$sev, $threshold, $window, $enabled, $now, $key]);
    if ($up->rowCount() === 0) {
        $def = oxyfitAlertRuleDefaults()[$key];
        $db->prepare("INSERT INTO system_alert_rules (id, ruleKey, name, category, severity, thresholdCount, windowSeconds, enabled, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('arl'), $key, $def['name'], $def['category'], $sev, $threshold, $window, $enabled, $now, $now]);
    }
    oxyfitAlertAudit($db, $actor, 'rule_updated', 'rule', $key, "Detection rule {$key} updated.", ['severity' => $sev, 'threshold' => $threshold, 'window' => $window, 'enabled' => (bool)$enabled]);
    return ['ruleKey' => $key] + oxyfitAlertRule($db, $key);
}

// ---------------------------------------------------------------------------
// Templates
// ---------------------------------------------------------------------------

function oxyfitAlertTemplateList(PDO $db): array {
    $over = [];
    foreach ($db->query("SELECT templateKey, subject, htmlBody, enabled, updatedAt, updatedBy FROM system_notification_templates")->fetchAll(PDO::FETCH_ASSOC) as $r) $over[$r['templateKey']] = $r;
    $out = [];
    foreach (oxyfitAlertTemplateDefaults() as $key => $def) {
        $o = $over[$key] ?? null;
        $active = $o && !empty($o['enabled']);
        $out[] = ['key' => $key, 'name' => $def['name'], 'group' => $def['group'], 'defaultSubject' => $def['subject'], 'defaultIntro' => $def['intro'],
            'subject' => $active && $o['subject'] !== '' ? $o['subject'] : $def['subject'], 'intro' => $active && (string)$o['htmlBody'] !== '' ? $o['htmlBody'] : $def['intro'],
            'customised' => $active, 'updatedAt' => $o['updatedAt'] ?? null, 'updatedBy' => $o['updatedBy'] ?? null];
    }
    return $out;
}

function oxyfitAlertTemplateValidate(string $key, array $in): array {
    if (!isset(oxyfitAlertTemplateDefaults()[$key])) throw new OutOfBoundsException('Template not found.');
    $subject = trim((string)($in['subject'] ?? ''));
    $intro = trim((string)($in['intro'] ?? ''));
    if ($subject === '' || strlen($subject) > 200 || preg_match('/[\r\n]/', $subject)) throw new InvalidArgumentException('Subject is required, must be a single line and at most 200 characters.');
    if ($intro === '' || strlen($intro) > 2000) throw new InvalidArgumentException('Introduction is required and must be at most 2000 characters.');
    if (preg_match('/\{\{\s*\w*(password|secret|token|apikey|api_key)\w*\s*\}\}/i', $subject . $intro)) throw new InvalidArgumentException('Templates cannot reference credential variables.');
    return ['subject' => $subject, 'htmlBody' => $intro, 'enabled' => 1];
}

function oxyfitAlertTemplatePreview(PDO $db, string $key, array $in): array {
    $draft = (isset($in['subject']) || isset($in['intro'])) ? oxyfitAlertTemplateValidate($key, $in) : null;
    if (!isset(oxyfitAlertTemplateDefaults()[$key])) throw new OutOfBoundsException('Template not found.');
    return oxyfitAlertRenderTemplate($db, $key, oxyfitAlertPreviewVars($key), $draft);
}

function oxyfitAlertTemplateSave(PDO $db, string $key, array $in, array $actor): array {
    $clean = oxyfitAlertTemplateValidate($key, $in);
    $def = oxyfitAlertTemplateDefaults()[$key];
    $now = oxyfitAlertNow();
    $by = (string)($actor['username'] ?? 'root');
    $up = $db->prepare("UPDATE system_notification_templates SET subject = ?, htmlBody = ?, enabled = 1, updatedAt = ?, updatedBy = ? WHERE templateKey = ?");
    $up->execute([$clean['subject'], $clean['htmlBody'], $now, $by, $key]);
    if ($up->rowCount() === 0) {
        $db->prepare("INSERT INTO system_notification_templates (id, templateKey, name, subject, htmlBody, textBody, enabled, updatedAt, updatedBy) VALUES (?, ?, ?, ?, ?, NULL, 1, ?, ?)")
            ->execute([generateUuid('ntp'), $key, $def['name'], $clean['subject'], $clean['htmlBody'], $now, $by]);
    }
    oxyfitAlertAudit($db, $actor, 'template_updated', 'template', $key, "Notification template {$key} customised.");
    return oxyfitAlertRenderTemplate($db, $key, oxyfitAlertPreviewVars($key));
}

function oxyfitAlertTemplateReset(PDO $db, string $key, array $actor): void {
    if (!isset(oxyfitAlertTemplateDefaults()[$key])) throw new OutOfBoundsException('Template not found.');
    $db->prepare("DELETE FROM system_notification_templates WHERE templateKey = ?")->execute([$key]);
    oxyfitAlertAudit($db, $actor, 'template_reset', 'template', $key, "Notification template {$key} reset to the default.");
}

/** Send a verification message to one recipient; verifiedAt is set only when the SMTP server accepts it. */
function oxyfitAlertRecipientVerify(PDO $db, string $id, array $actor): array {
    $st = $db->prepare("SELECT * FROM system_notification_recipients WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new OutOfBoundsException('Recipient not found.');
    $res = oxyfitSmtpSendTest($db, $actor, [$r['email']]);
    if (!empty($res['ok'])) {
        $db->prepare("UPDATE system_notification_recipients SET verifiedAt = ?, updatedAt = ? WHERE id = ?")->execute([oxyfitAlertNow(), oxyfitAlertNow(), $id]);
        oxyfitAlertAudit($db, $actor, 'recipient_verified', 'recipient', $id, 'Verification message accepted by the SMTP server for ' . oxyfitAlertRedact($r['email'], 200) . '.');
    }
    return $res;
}

// ---------------------------------------------------------------------------
// Signed product ingestion
// ---------------------------------------------------------------------------

function oxyfitAlertIngestSignature(string $secret, string $ts, string $nonce, string $product, string $env, string $body): string {
    return hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . $product . "\n" . $env . "\n" . hash('sha256', $body), $secret);
}

/**
 * Verify and apply one signed ingestion request. Returns [httpStatus, responseArray].
 * Rejections are recorded as events (without the body) for the audit trail.
 */
function oxyfitAlertIngest(PDO $db, array $h, string $body, string $ip): array {
    $reject = function (int $code, string $reason, ?string $product = null, ?string $env = null) use ($db, $ip): array {
        oxyfitAlertEvent($db, null, 'ingest_rejected', $reason, ['product' => $product, 'environment' => $env, 'ip' => $ip]);
        return [$code, ['success' => false, 'error' => $reason]];
    };
    if (!checkRateLimit('alert_ingest_ip:' . $ip, 600, 60)) return [429, ['success' => false, 'error' => 'Rate limit exceeded.']];
    if (strlen($body) > OXYFIT_ALERT_INGEST_MAX_BYTES) return $reject(413, 'Payload too large.');
    $product = strtolower(trim((string)($h['product'] ?? '')));
    $env = strtolower(trim((string)($h['environment'] ?? '')));
    $ts = trim((string)($h['timestamp'] ?? ''));
    $nonce = trim((string)($h['nonce'] ?? ''));
    $sig = strtolower(trim((string)($h['signature'] ?? '')));
    if (!preg_match('/^[a-z0-9_-]{2,40}$/', $product) || !in_array($env, OXYFIT_ALERT_ENVIRONMENTS, true)) return $reject(400, 'Missing or invalid product or environment header.');
    if (!preg_match('/^\d{9,11}$/', $ts) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) || !preg_match('/^[0-9a-f]{64}$/', $sig)) return $reject(400, 'Missing or invalid signature headers.', $product, $env);
    if (abs(time() - (int)$ts) > OXYFIT_ALERT_INGEST_SKEW) return $reject(401, 'Request timestamp outside the allowed window.', $product, $env);
    $row = oxyfitAlertProductRow($db, $product, $env);
    if (!$row || empty($row['enabled']) || empty($row['secretEnc'])) return $reject(401, 'Product is not registered for this environment.', $product, $env);
    $secret = (string)oxyfitDecryptSecret((string)$row['secretEnc']);
    if ($secret === '' || !hash_equals(oxyfitAlertIngestSignature($secret, $ts, $nonce, $product, $env, $body), $sig)) return $reject(401, 'Invalid signature.', $product, $env);
    if (!checkRateLimit("alert_ingest:{$product}:{$env}", 240, 60)) return [429, ['success' => false, 'error' => 'Rate limit exceeded.']];
    try {
        $db->prepare("INSERT INTO system_alert_ingest_nonces (id, productKey, environment, nonce, requestTimestamp, expiresAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('ain'), $product, $env, $nonce, (int)$ts, date('c', time() + 2 * OXYFIT_ALERT_INGEST_SKEW + 60), oxyfitAlertNow()]);
    } catch (PDOException $e) {
        return $reject(409, 'Replay detected: nonce already used.', $product, $env);
    }
    $data = json_decode($body, true);
    if (!is_array($data)) return $reject(400, 'Body must be a JSON object.', $product, $env);
    if (isset($data['environment']) && strtolower((string)$data['environment']) !== $env) return $reject(400, 'Payload environment does not match the signed environment.', $product, $env);
    if (isset($data['product']) && strtolower((string)$data['product']) !== $product) return $reject(400, 'Payload product does not match the signed product.', $product, $env);
    $type = (string)($data['type'] ?? '');
    $base = ['product' => $product, 'environment' => $env, 'source' => 'ingest:' . $product];

    if ($type === 'heartbeat') {
        $status = (string)($data['status'] ?? 'ok');
        if (!in_array($status, ['ok', 'degraded', 'down'], true)) return $reject(400, 'Heartbeat status must be ok, degraded or down.', $product, $env);
        $ms = isset($data['responseMs']) && is_numeric($data['responseMs']) ? max(0, min(600000, (int)$data['responseMs'])) : null;
        $checks = [];
        foreach (array_slice((array)($data['checks'] ?? []), 0, 20, true) as $k => $v) {
            if (is_string($k) && preg_match('/^[A-Za-z0-9_.-]{1,60}$/', $k)) $checks[$k] = is_scalar($v) ? substr((string)$v, 0, 200) : null;
        }
        oxyfitAlertRecordHeartbeat($db, $row, $status, $ms, $checks);
        oxyfitAlertWatchdog($db);
        return [200, ['success' => true, 'accepted' => 'heartbeat']];
    }
    if (in_array($type, ['event', 'security'], true)) {
        $title = trim((string)($data['title'] ?? ''));
        if ($title === '' || strlen($title) > 200) return $reject(400, 'Event title is required (max 200 characters).', $product, $env);
        $sev = strtolower((string)($data['severity'] ?? 'medium'));
        if (!isset(OXYFIT_ALERT_SEVERITIES[$sev])) return $reject(400, 'Invalid severity.', $product, $env);
        $cat = $type === 'security' ? 'security' : strtolower((string)($data['category'] ?? 'application'));
        if (!in_array($cat, OXYFIT_ALERT_CATEGORIES, true)) return $reject(400, 'Invalid category.', $product, $env);
        $res = oxyfitAlertRecord($db, $base + ['severity' => $sev, 'category' => $cat, 'title' => $title, 'description' => (string)($data['description'] ?? ''), 'module' => (string)($data['module'] ?? ''),
            'component' => (string)($data['component'] ?? ''), 'errorRef' => (string)($data['errorRef'] ?? ''), 'fingerprintKey' => (string)($data['fingerprintKey'] ?? ''), 'logRefs' => (array)($data['logRefs'] ?? [])]);
        if (!$res) return [500, ['success' => false, 'error' => 'The event could not be recorded.']];
        return [202, ['success' => true, 'accepted' => $res['action'], 'incidentId' => $res['incident']['id']]];
    }
    if ($type === 'recovery') {
        $cat = strtolower((string)($data['category'] ?? 'application'));
        $ev = $base + ['category' => in_array($cat, OXYFIT_ALERT_CATEGORIES, true) ? $cat : 'application', 'title' => (string)($data['title'] ?? ''), 'module' => (string)($data['module'] ?? ''),
            'component' => (string)($data['component'] ?? ''), 'errorRef' => (string)($data['errorRef'] ?? ''), 'fingerprintKey' => (string)($data['fingerprintKey'] ?? '')];
        if (trim($ev['title']) === '' && trim($ev['fingerprintKey']) === '') return $reject(400, 'Recovery needs the original title or fingerprintKey.', $product, $env);
        oxyfitAlertCheck($db, false, $ev);
        return [200, ['success' => true, 'accepted' => 'recovery']];
    }
    if ($type === 'deployment') {
        $status = (string)($data['status'] ?? '');
        $version = substr(preg_replace('/[^A-Za-z0-9._+-]/', '', (string)($data['version'] ?? '')), 0, 60);
        if (!in_array($status, ['succeeded', 'failed'], true)) return $reject(400, 'Deployment status must be succeeded or failed.', $product, $env);
        if ($status === 'failed') {
            $res = oxyfitAlertRecord($db, $base + ['category' => 'deployment', 'severity' => $env === 'production' ? 'high' : 'medium', 'title' => "Deployment {$version} failed", 'description' => (string)($data['description'] ?? ''), 'component' => 'deploy', 'fingerprintKey' => 'deploy:failed']);
            return [202, ['success' => true, 'accepted' => 'deployment_failed', 'incidentId' => $res['incident']['id'] ?? null]];
        }
        oxyfitAlertCheck($db, false, $base + ['category' => 'deployment', 'component' => 'deploy', 'fingerprintKey' => 'deploy:failed', 'title' => 'x']);
        oxyfitAlertEvent($db, null, 'deployment', "Deployment {$version} completed on {$product} ({$env}).", $base + ['severity' => 'info']);
        $policy = oxyfitAlertPolicy($db);
        if (!empty($policy['deploymentNotifications']) && !empty($policy['environments'][$env])) {
            $rcpt = oxyfitAlertResolveRecipients($db, ['product' => $product, 'environment' => $env, 'category' => 'deployment', 'severity' => 'info']);
            if ($rcpt['to']) {
                $name = $row['name'];
                $msg = oxyfitAlertRenderTemplate($db, 'deployment_completed', ['productName' => $name, 'environment' => $env, 'title' => "Version {$version}", 'severity' => 'info', 'actionUrl' => rtrim(oxyfitAppBaseUrlForLinks($db), '/') . '/#admin-settings/alerts']);
                oxyfitNotifyEnqueue($db, ['templateKey' => 'deployment_completed', 'category' => 'operational', 'to' => $rcpt['to'], 'cc' => $rcpt['cc'], 'bcc' => $rcpt['bcc'], 'subject' => $msg['subject'], 'html' => $msg['html'], 'text' => $msg['text'], 'dedupeKey' => "deploy:{$product}:{$env}:{$version}:{$nonce}", 'priority' => 2]);
            }
        }
        return [200, ['success' => true, 'accepted' => 'deployment']];
    }
    return $reject(400, 'Unknown event type.', $product, $env);
}
