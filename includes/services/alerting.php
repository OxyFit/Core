<?php
/**
 * Centralized platform alerting: SMTP configuration, recipients, products, incidents, notification queue,
 * escalation, heartbeats and scheduled processing. Platform-level (ROOT) only; tenant business
 * notifications keep their own routing and use this queue only as a transport.
 */

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/smtp.php';
require_once __DIR__ . '/alert_templates.php';
require_once __DIR__ . '/monitoring.php';

const OXYFIT_ALERT_SEVERITIES = ['critical' => 5, 'high' => 4, 'medium' => 3, 'low' => 2, 'info' => 1];
const OXYFIT_ALERT_STATUSES = ['new', 'acknowledged', 'investigating', 'in_progress', 'resolved', 'closed', 'suppressed'];
const OXYFIT_ALERT_OPEN_STATUSES = ['new', 'acknowledged', 'investigating', 'in_progress', 'suppressed'];
const OXYFIT_ALERT_ENVIRONMENTS = ['development', 'staging', 'qa', 'demo', 'production'];
const OXYFIT_ALERT_CATEGORIES = ['application', 'database', 'security', 'module', 'infrastructure', 'availability', 'notification', 'deployment', 'integration', 'forms'];
const OXYFIT_ALERT_RECIPIENT_SCOPES = ['global', 'severity', 'product', 'environment', 'category', 'escalation', 'group'];

function oxyfitAlertNow(): string { return date('c'); }

function oxyfitAlertProductCatalog(): array {
    return [
        'core' => ['name' => 'OxyFit Core', 'expectedHeartbeatSeconds' => 300],
        'www' => ['name' => 'OxyFit WWW', 'expectedHeartbeatSeconds' => 600],
        'docs' => ['name' => 'OxyFit Docs', 'expectedHeartbeatSeconds' => 600],
        'legal' => ['name' => 'OxyFit Legal', 'expectedHeartbeatSeconds' => 600],
    ];
}

/** Environment of this Core installation; development and demo never masquerade as production. */
function oxyfitAlertCurrentEnvironment(): string {
    $raw = strtolower(trim((string)(getenv('OXYFIT_ALERT_ENVIRONMENT') ?: getenv('OXYFIT_ENV') ?: 'production')));
    $map = ['prod' => 'production', 'production' => 'production', 'live' => 'production', 'staging' => 'staging', 'stage' => 'staging',
        'qa' => 'qa', 'test' => 'qa', 'testing' => 'qa', 'demo' => 'demo', 'dev' => 'development', 'development' => 'development', 'local' => 'development'];
    return $map[$raw] ?? 'production';
}

function oxyfitAlertJson($value): string { return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'null'; }

function oxyfitAlertDecode($value, $default = []) {
    if ($value === null || $value === '') return $default;
    $d = json_decode((string)$value, true);
    return $d === null ? $default : $d;
}

function oxyfitAlertInsertIgnoreSql(PDO $db): string {
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
}

/** Strip secrets and reduce personal data in anything that may reach an incident, log or email. */
function oxyfitAlertRedact(string $text, int $max = 4000): string {
    $patterns = [
        '/(authorization\s*[:=]\s*)(bearer|basic)?\s*[A-Za-z0-9._~+\/=-]+/i' => '$1[redacted]',
        '/\b(bearer)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 [redacted]',
        '/((?:pass(?:word)?|passwd|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|client[_-]?secret|otp|session|cookie|signature)["\']?\s*[:=]\s*["\']?)[^"\'\s,&;}]+/i' => '$1[redacted]',
        '/(oxyfit_session=)[^;\s]+/i' => '$1[redacted]',
        '/\b[A-Fa-f0-9]{32,}\b/' => '[redacted-hex]',
        '/\b[A-Za-z0-9+\/]{40,}={0,2}/' => '[redacted-b64]',
        '/\b([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9.-]+\.[A-Za-z]{2,})\b/' => '$1***@$2',
    ];
    foreach ($patterns as $re => $rep) $text = preg_replace($re, $rep, $text) ?? $text;
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
    return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
}

// ---------------------------------------------------------------------------
// Policy (ROOT preferences)
// ---------------------------------------------------------------------------

function oxyfitAlertDefaultPolicy(): array {
    return [
        'globalEnabled' => true,
        'environments' => ['production' => true, 'staging' => false, 'qa' => false, 'demo' => false, 'development' => false],
        'severities' => [
            'critical' => ['mode' => 'immediate', 'confirmCount' => 1, 'cooldownMinutes' => 15, 'escalateAfterMinutes' => 15],
            'high' => ['mode' => 'immediate', 'confirmCount' => 1, 'cooldownMinutes' => 30, 'escalateAfterMinutes' => 60],
            'medium' => ['mode' => 'confirm', 'confirmCount' => 3, 'cooldownMinutes' => 60, 'escalateAfterMinutes' => 240],
            'low' => ['mode' => 'digest', 'confirmCount' => 1, 'cooldownMinutes' => 240, 'escalateAfterMinutes' => 0],
            'info' => ['mode' => 'dashboard', 'confirmCount' => 1, 'cooldownMinutes' => 0, 'escalateAfterMinutes' => 0],
        ],
        'categories' => array_fill_keys(OXYFIT_ALERT_CATEGORIES, true),
        'products' => array_fill_keys(array_keys(oxyfitAlertProductCatalog()), true),
        'recoveryNotifications' => true,
        'deploymentNotifications' => true,
        'formResponseNotifications' => true,
        'escalation' => ['enabled' => true, 'maxLevels' => 3],
        'dailyDigest' => ['enabled' => true, 'hour' => 9],
        'weeklySummary' => ['enabled' => true, 'weekday' => 1, 'hour' => 9],
        'quietHours' => ['enabled' => false, 'start' => '22:00', 'end' => '07:00'],
        'maintenanceWindows' => [],
        'suppressionRules' => [],
        'thresholds' => ['diskWarnPercent' => 85, 'diskCriticalPercent' => 95, 'queueBacklog' => 200, 'notificationDelayMinutes' => 30, 'tlsWarnDays' => 14, 'cronStaleMinutes' => 15, 'slowDbMs' => 1500],
    ];
}

function oxyfitAlertPolicy(PDO $db): array {
    $stored = [];
    try {
        $st = $db->prepare("SELECT valueJson FROM system_notification_preferences WHERE prefKey = 'policy'");
        $st->execute();
        $stored = oxyfitAlertDecode($st->fetchColumn() ?: null, []);
    } catch (Throwable $e) {}
    return array_replace_recursive(oxyfitAlertDefaultPolicy(), is_array($stored) ? $stored : []);
}

/** Validate and store ROOT preferences. Returns the effective policy; throws InvalidArgumentException on bad input. */
function oxyfitAlertSavePolicy(PDO $db, array $input, array $actor): array {
    $p = oxyfitAlertPolicy($db);
    $bool = static fn($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN);
    $time = static function ($v): string {
        $v = trim((string)$v);
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) throw new InvalidArgumentException('Times must use HH:MM (24-hour).');
        return $v;
    };
    if (array_key_exists('globalEnabled', $input)) $p['globalEnabled'] = $bool($input['globalEnabled']);
    foreach (['recoveryNotifications', 'deploymentNotifications', 'formResponseNotifications'] as $k) {
        if (array_key_exists($k, $input)) $p[$k] = $bool($input[$k]);
    }
    foreach ((array)($input['environments'] ?? []) as $env => $on) {
        if (!in_array($env, OXYFIT_ALERT_ENVIRONMENTS, true)) throw new InvalidArgumentException("Unknown environment {$env}.");
        $p['environments'][$env] = $bool($on);
    }
    foreach ((array)($input['categories'] ?? []) as $cat => $on) {
        if (!in_array($cat, OXYFIT_ALERT_CATEGORIES, true)) throw new InvalidArgumentException("Unknown category {$cat}.");
        $p['categories'][$cat] = $bool($on);
    }
    foreach ((array)($input['products'] ?? []) as $prod => $on) {
        if (!preg_match('/^[a-z0-9_-]{2,40}$/', (string)$prod)) throw new InvalidArgumentException('Invalid product key.');
        $p['products'][$prod] = $bool($on);
    }
    foreach ((array)($input['severities'] ?? []) as $sev => $cfg) {
        if (!isset(OXYFIT_ALERT_SEVERITIES[$sev]) || !is_array($cfg)) throw new InvalidArgumentException("Unknown severity {$sev}.");
        if (isset($cfg['mode'])) {
            if (!in_array($cfg['mode'], ['immediate', 'confirm', 'digest', 'dashboard'], true)) throw new InvalidArgumentException('Invalid delivery mode.');
            if ($sev === 'critical' && $cfg['mode'] !== 'immediate') throw new InvalidArgumentException('Critical incidents are always sent immediately.');
            $p['severities'][$sev]['mode'] = $cfg['mode'];
        }
        foreach (['confirmCount' => [1, 1000], 'cooldownMinutes' => [0, 10080], 'escalateAfterMinutes' => [0, 10080]] as $k => [$lo, $hi]) {
            if (!isset($cfg[$k])) continue;
            $n = filter_var($cfg[$k], FILTER_VALIDATE_INT);
            if ($n === false || $n < $lo || $n > $hi) throw new InvalidArgumentException("{$k} must be between {$lo} and {$hi}.");
            $p['severities'][$sev][$k] = $n;
        }
    }
    if (isset($input['escalation']) && is_array($input['escalation'])) {
        if (isset($input['escalation']['enabled'])) $p['escalation']['enabled'] = $bool($input['escalation']['enabled']);
        if (isset($input['escalation']['maxLevels'])) $p['escalation']['maxLevels'] = max(1, min(10, (int)$input['escalation']['maxLevels']));
    }
    if (isset($input['dailyDigest']) && is_array($input['dailyDigest'])) {
        if (isset($input['dailyDigest']['enabled'])) $p['dailyDigest']['enabled'] = $bool($input['dailyDigest']['enabled']);
        if (isset($input['dailyDigest']['hour'])) $p['dailyDigest']['hour'] = max(0, min(23, (int)$input['dailyDigest']['hour']));
    }
    if (isset($input['weeklySummary']) && is_array($input['weeklySummary'])) {
        if (isset($input['weeklySummary']['enabled'])) $p['weeklySummary']['enabled'] = $bool($input['weeklySummary']['enabled']);
        if (isset($input['weeklySummary']['weekday'])) $p['weeklySummary']['weekday'] = max(1, min(7, (int)$input['weeklySummary']['weekday']));
        if (isset($input['weeklySummary']['hour'])) $p['weeklySummary']['hour'] = max(0, min(23, (int)$input['weeklySummary']['hour']));
    }
    if (isset($input['quietHours']) && is_array($input['quietHours'])) {
        $q = $input['quietHours'];
        if (isset($q['enabled'])) $p['quietHours']['enabled'] = $bool($q['enabled']);
        if (isset($q['start'])) $p['quietHours']['start'] = $time($q['start']);
        if (isset($q['end'])) $p['quietHours']['end'] = $time($q['end']);
    }
    if (array_key_exists('maintenanceWindows', $input)) {
        $wins = [];
        foreach ((array)$input['maintenanceWindows'] as $w) {
            $s = strtotime((string)($w['start'] ?? '')); $e = strtotime((string)($w['end'] ?? ''));
            if (!$s || !$e || $e <= $s) throw new InvalidArgumentException('Each maintenance window needs a start before its end.');
            $wins[] = ['start' => date('c', $s), 'end' => date('c', $e), 'products' => array_values(array_filter(array_map('strval', (array)($w['products'] ?? [])), fn($x) => preg_match('/^[a-z0-9_-]{2,40}$/', $x))), 'note' => oxyfitAlertRedact((string)($w['note'] ?? ''), 200)];
        }
        $p['maintenanceWindows'] = array_slice($wins, 0, 50);
    }
    if (array_key_exists('suppressionRules', $input)) {
        $rules = [];
        foreach ((array)$input['suppressionRules'] as $r) {
            $rule = [
                'product' => preg_match('/^[a-z0-9_-]{2,40}$/', (string)($r['product'] ?? '')) ? (string)$r['product'] : '',
                'category' => in_array(($r['category'] ?? ''), OXYFIT_ALERT_CATEGORIES, true) ? (string)$r['category'] : '',
                'titleContains' => oxyfitAlertRedact((string)($r['titleContains'] ?? ''), 120),
                'until' => !empty($r['until']) && strtotime((string)$r['until']) ? date('c', strtotime((string)$r['until'])) : '',
            ];
            if ($rule['product'] === '' && $rule['category'] === '' && $rule['titleContains'] === '') throw new InvalidArgumentException('A suppression rule needs a product, category or title match.');
            $rules[] = $rule;
        }
        $p['suppressionRules'] = array_slice($rules, 0, 100);
    }
    if (isset($input['thresholds']) && is_array($input['thresholds'])) {
        $limits = ['diskWarnPercent' => [50, 99], 'diskCriticalPercent' => [60, 100], 'queueBacklog' => [10, 100000], 'notificationDelayMinutes' => [5, 1440], 'tlsWarnDays' => [1, 90], 'cronStaleMinutes' => [5, 1440], 'slowDbMs' => [100, 60000]];
        foreach ($limits as $k => [$lo, $hi]) {
            if (!isset($input['thresholds'][$k])) continue;
            $n = filter_var($input['thresholds'][$k], FILTER_VALIDATE_INT);
            if ($n === false || $n < $lo || $n > $hi) throw new InvalidArgumentException("{$k} must be between {$lo} and {$hi}.");
            $p['thresholds'][$k] = $n;
        }
    }
    $p['severities']['critical']['mode'] = 'immediate';
    oxyfitAlertPutKv($db, 'system_notification_preferences', 'prefKey', 'policy', $p, $actor);
    oxyfitAlertAudit($db, $actor, 'preferences_updated', 'preferences', 'policy', 'Notification preferences updated.', ['keys' => array_keys($input)]);
    return $p;
}

function oxyfitAlertPutKv(PDO $db, string $table, string $keyCol, string $key, $value, ?array $actor = null): void {
    $json = oxyfitAlertJson($value);
    $now = oxyfitAlertNow();
    $by = (string)($actor['username'] ?? 'system');
    $upd = $db->prepare("UPDATE {$table} SET valueJson = ?, updatedAt = ?, updatedBy = ? WHERE {$keyCol} = ?");
    $upd->execute([$json, $now, $by, $key]);
    if ($upd->rowCount() === 0) {
        $chk = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE {$keyCol} = ?");
        $chk->execute([$key]);
        if ((int)$chk->fetchColumn() === 0) {
            $db->prepare(oxyfitAlertInsertIgnoreSql($db) . " INTO {$table} (id, {$keyCol}, valueJson, updatedAt, updatedBy) VALUES (?, ?, ?, ?, ?)")
                ->execute([generateUuid('nset'), $key, $json, $now, $by]);
        }
    }
}

function oxyfitAlertGetSetting(PDO $db, string $key, $default = null) {
    try {
        $st = $db->prepare("SELECT valueJson FROM system_notification_settings WHERE settingKey = ?");
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? $default : oxyfitAlertDecode($v, $default);
    } catch (Throwable $e) { return $default; }
}

function oxyfitAlertSetSetting(PDO $db, string $key, $value): void {
    try { oxyfitAlertPutKv($db, 'system_notification_settings', 'settingKey', $key, $value); } catch (Throwable $e) {}
}

function oxyfitAlertAudit(PDO $db, ?array $actor, string $action, string $targetType, string $targetId, string $summary, array $details = []): void {
    try {
        $db->prepare("INSERT INTO system_notification_audit_logs (id, actorId, actorName, action, targetType, targetId, summary, detailsJson, ipAddress, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('nal'), (string)($actor['id'] ?? 'system'), (string)($actor['username'] ?? 'system'), $action, $targetType, $targetId, oxyfitAlertRedact($summary, 500), oxyfitAlertJson($details), function_exists('getClientIp') ? (string)getClientIp() : '', oxyfitAlertNow()]);
    } catch (Throwable $e) {}
    if ($actor && function_exists('logAudit')) {
        try { logAudit('alerts', $action, $targetType, $targetId, $summary, $details, $actor); } catch (Throwable $e) {}
    }
}

// ---------------------------------------------------------------------------
// Seeding (runs with migrations; never asks questions, never overwrites ROOT changes)
// ---------------------------------------------------------------------------

function oxyfitAlertingSeedDefaults(PDO $db): void {
    $now = oxyfitAlertNow();
    $ins = oxyfitAlertInsertIgnoreSql($db);
    try {
        $db->prepare("{$ins} INTO system_smtp_config (id, host, port, encryption, authEnabled, username, passwordEnc, fromName, fromEmail, replyTo, timeoutSeconds, maxAttempts, retryBaseSeconds, queueRetentionDays, sendingDisabled, status, updatedAt, updatedBy) VALUES ('default', 'mail.oxyfit.org', 465, 'ssl', 1, 'enquiry@oxyfit.org', NULL, 'OxyFit Alerts', 'noreply@oxyfit.org', 'noreply@oxyfit.org', 12, 5, 60, 14, 0, 'pending_configuration', ?, 'system')")
            ->execute([$now]);
    } catch (Throwable $e) { error_log('[Alerting Seed SMTP] ' . $e->getMessage()); }

    if (!oxyfitAlertGetSetting($db, 'recipientsSeeded', false)) {
        try {
            $has = (int)$db->query("SELECT COUNT(*) FROM system_notification_recipients")->fetchColumn();
            if ($has === 0) {
                foreach ([['sumit.kumawat@oxyfit.org', 'TO'], ['kumawatsumit45@gmail.com', 'CC']] as [$email, $type]) {
                    $db->prepare("INSERT INTO system_notification_recipients (id, email, name, recipientType, scope, scopeValue, groupName, enabled, createdAt, updatedAt, createdBy) VALUES (?, ?, NULL, ?, 'global', NULL, NULL, 1, ?, ?, 'system')")
                        ->execute([generateUuid('nrcp'), $email, $type, $now, $now]);
                }
            }
            oxyfitAlertSetSetting($db, 'recipientsSeeded', true);
        } catch (Throwable $e) { error_log('[Alerting Seed Recipients] ' . $e->getMessage()); }
    }

    $envs = array_unique(['production', oxyfitAlertCurrentEnvironment()]);
    foreach (oxyfitAlertProductCatalog() as $key => $meta) {
        foreach ($envs as $env) {
            try {
                $db->prepare("{$ins} INTO system_alert_products (id, productKey, name, environment, secretEnc, enabled, expectedHeartbeatSeconds, lastStatus, createdAt, updatedAt, updatedBy) VALUES (?, ?, ?, ?, NULL, 1, ?, 'unknown', ?, ?, 'system')")
                    ->execute(["prod_{$key}_{$env}", $key, $meta['name'], $env, $meta['expectedHeartbeatSeconds'], $now, $now]);
            } catch (Throwable $e) {}
        }
    }
}

// ---------------------------------------------------------------------------
// SMTP configuration
// ---------------------------------------------------------------------------

function oxyfitSmtpConfigRow(PDO $db): array {
    $st = $db->prepare("SELECT * FROM system_smtp_config WHERE id = 'default'");
    $st->execute();
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        oxyfitAlertingSeedDefaults($db);
        $st->execute();
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    return $row;
}

/** Safe view for the browser: the password is never returned, only whether one is stored. */
function oxyfitSmtpConfigPublic(array $row): array {
    $out = $row;
    unset($out['passwordEnc']);
    $out['hasPassword'] = !empty($row['passwordEnc']);
    foreach (['port', 'authEnabled', 'timeoutSeconds', 'maxAttempts', 'retryBaseSeconds', 'queueRetentionDays', 'sendingDisabled'] as $k) {
        if (isset($out[$k])) $out[$k] = (int)$out[$k];
    }
    $out['authEnabled'] = !empty($out['authEnabled']);
    $out['sendingDisabled'] = !empty($out['sendingDisabled']);
    $out['ready'] = oxyfitSmtpIsReady($row);
    $out['lastError'] = $row['lastError'] ? oxyfitAlertRedact((string)$row['lastError'], 300) : null;
    return $out;
}

function oxyfitSmtpIsReady(array $row): bool {
    if (empty($row['host']) || empty($row['fromEmail']) || !empty($row['sendingDisabled'])) return false;
    if (!empty($row['authEnabled']) && (empty($row['username']) || empty($row['passwordEnc']))) return false;
    return true;
}

function oxyfitSmtpProfileFromRow(array $row): array {
    return [
        'id' => 'system_smtp',
        'host' => (string)($row['host'] ?? ''),
        'port' => (int)($row['port'] ?? 465),
        'encryption' => (string)($row['encryption'] ?? 'ssl'),
        'authEnabled' => !empty($row['authEnabled']),
        'username' => (string)($row['username'] ?? ''),
        'passwordEnc' => (string)($row['passwordEnc'] ?? ''),
        'fromName' => (string)($row['fromName'] ?? 'OxyFit Alerts'),
        'fromEmail' => (string)($row['fromEmail'] ?? ''),
        'replyTo' => (string)($row['replyTo'] ?? ''),
        'timeoutSeconds' => (int)($row['timeoutSeconds'] ?? 12),
    ];
}

function oxyfitAlertValidEmail($email): bool {
    $email = (string)$email;
    return $email !== '' && strlen($email) <= 254 && !preg_match('/[\r\n<>,;"\s]/', $email) && (bool)filter_var($email, FILTER_VALIDATE_EMAIL);
}

function oxyfitSmtpConfigSave(PDO $db, array $in, array $actor): array {
    $row = oxyfitSmtpConfigRow($db);
    $next = $row;
    $changed = [];
    $set = function (string $k, $v) use (&$next, &$changed, $row) {
        if ((string)($row[$k] ?? '') !== (string)$v) $changed[] = $k;
        $next[$k] = $v;
    };
    if (array_key_exists('host', $in)) {
        $h = strtolower(trim((string)$in['host']));
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $h) && !filter_var($h, FILTER_VALIDATE_IP)) throw new InvalidArgumentException('Enter a valid SMTP hostname.');
        $set('host', $h);
    }
    if (array_key_exists('port', $in)) {
        $port = filter_var($in['port'], FILTER_VALIDATE_INT);
        if ($port === false || $port < 1 || $port > 65535) throw new InvalidArgumentException('Port must be between 1 and 65535.');
        $set('port', $port);
    }
    if (array_key_exists('encryption', $in)) {
        $enc = strtolower(trim((string)$in['encryption']));
        if ($enc === 'implicit_tls') $enc = 'ssl';
        if ($enc === 'starttls') $enc = 'tls';
        if (!in_array($enc, ['ssl', 'tls', 'none'], true)) throw new InvalidArgumentException('Encryption must be SSL/TLS, STARTTLS or none.');
        $set('encryption', $enc);
    }
    if (array_key_exists('authEnabled', $in)) $set('authEnabled', filter_var($in['authEnabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
    if (array_key_exists('username', $in)) {
        $u = trim((string)$in['username']);
        if (strlen($u) > 255 || preg_match('/[\r\n]/', $u)) throw new InvalidArgumentException('Invalid SMTP username.');
        $set('username', $u);
    }
    if (array_key_exists('fromName', $in)) {
        $n = trim((string)$in['fromName']);
        if ($n === '' || strlen($n) > 160 || preg_match('/[\r\n<>"]/', $n)) throw new InvalidArgumentException('Sender display name must be 1 to 160 characters without line breaks, quotes or angle brackets.');
        $set('fromName', $n);
    }
    foreach (['fromEmail' => 'From address', 'replyTo' => 'Reply-to address'] as $k => $label) {
        if (!array_key_exists($k, $in)) continue;
        $e = strtolower(trim((string)$in[$k]));
        if (!oxyfitAlertValidEmail($e)) throw new InvalidArgumentException("{$label} is not a valid email address.");
        $set($k, $e);
    }
    foreach (['timeoutSeconds' => [3, 60], 'maxAttempts' => [1, 10], 'retryBaseSeconds' => [15, 3600], 'queueRetentionDays' => [1, 365]] as $k => [$lo, $hi]) {
        if (!array_key_exists($k, $in)) continue;
        $n = filter_var($in[$k], FILTER_VALIDATE_INT);
        if ($n === false || $n < $lo || $n > $hi) throw new InvalidArgumentException("{$k} must be between {$lo} and {$hi}.");
        $set($k, $n);
    }
    if (array_key_exists('sendingDisabled', $in)) $set('sendingDisabled', filter_var($in['sendingDisabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
    $passwordChanged = false;
    if (!empty($in['clearPassword'])) {
        $next['passwordEnc'] = null; $passwordChanged = true;
    } elseif (isset($in['password']) && (string)$in['password'] !== '') {
        $pw = (string)$in['password'];
        if (strlen($pw) > 512 || preg_match('/[\r\n]/', $pw)) throw new InvalidArgumentException('Invalid SMTP password.');
        $enc = oxyfitEncryptSecret($pw);
        if (!$enc || $enc === $pw) throw new InvalidArgumentException('The password could not be encrypted. Check the application key before saving credentials.');
        $next['passwordEnc'] = $enc; $passwordChanged = true;
    }
    if ($passwordChanged) $changed[] = 'password';

    $connectionFields = ['host', 'port', 'encryption', 'authEnabled', 'username', 'password', 'fromEmail'];
    if (array_intersect($connectionFields, $changed)) {
        $next['senderVerifiedAt'] = null;
        $next['lastVerifiedAt'] = null;
    }
    if (!empty($next['sendingDisabled'])) $next['status'] = 'disabled';
    elseif (!oxyfitSmtpIsReady($next)) $next['status'] = 'pending_configuration';
    elseif (array_intersect($connectionFields, $changed) || in_array($row['status'] ?? '', ['pending_configuration', 'disabled'], true)) $next['status'] = 'configured_untested';

    $db->prepare("UPDATE system_smtp_config SET host = ?, port = ?, encryption = ?, authEnabled = ?, username = ?, passwordEnc = ?, fromName = ?, fromEmail = ?, replyTo = ?, timeoutSeconds = ?, maxAttempts = ?, retryBaseSeconds = ?, queueRetentionDays = ?, sendingDisabled = ?, status = ?, senderVerifiedAt = ?, lastVerifiedAt = ?, updatedAt = ?, updatedBy = ? WHERE id = 'default'")
        ->execute([$next['host'], (int)$next['port'], $next['encryption'], (int)$next['authEnabled'], $next['username'], $next['passwordEnc'], $next['fromName'], $next['fromEmail'], $next['replyTo'], (int)$next['timeoutSeconds'], (int)$next['maxAttempts'], (int)$next['retryBaseSeconds'], (int)$next['queueRetentionDays'], (int)$next['sendingDisabled'], $next['status'], $next['senderVerifiedAt'] ?? null, $next['lastVerifiedAt'] ?? null, oxyfitAlertNow(), (string)($actor['username'] ?? 'root')]);
    oxyfitAlertAudit($db, $actor, 'smtp_config_updated', 'smtp', 'default', 'SMTP configuration updated: ' . ($changed ? implode(', ', array_unique($changed)) : 'no changes') . '.', ['fields' => array_values(array_unique($changed))]);
    return oxyfitSmtpConfigRow($db);
}

/** Classify an SMTP failure so retries are bounded and permanent failures are not retried. */
function oxyfitSmtpClassifyError(Throwable $e): array {
    $msg = $e->getMessage();
    $code = (int)$e->getCode();
    if (!$code && preg_match("/after '[^']+': (\d{3})/", $msg, $m)) $code = (int)$m[1];
    $lower = strtolower($msg);
    $stage = preg_match("/after '([A-Za-z ]+)/", $msg, $sm) ? strtoupper(trim($sm[1])) : '';
    if (str_contains($lower, 'could not be decrypted') || str_contains($lower, 'password is not configured')) return ['kind' => 'configuration', 'scope' => 'connection', 'permanent' => true, 'code' => $code];
    if (str_starts_with($stage, 'AUTH') || in_array($code, [530, 534, 535], true) || str_contains($lower, 'authentication')) return ['kind' => 'authentication', 'scope' => 'connection', 'permanent' => false, 'code' => $code];
    if (str_contains($lower, 'unable to resolve') || str_contains($lower, 'getaddrinfo') || str_contains($lower, 'php_network_getaddresses') || str_contains($lower, 'could not resolve') || str_contains($lower, 'name or service not known') || str_contains($lower, 'nodename nor servname')) return ['kind' => 'dns', 'scope' => 'connection', 'permanent' => false, 'code' => $code];
    if (str_contains($lower, 'timed out') || str_contains($lower, 'timeout')) return ['kind' => 'timeout', 'scope' => 'connection', 'permanent' => false, 'code' => $code];
    if (str_contains($lower, 'starttls') || str_contains($lower, 'crypto') || str_contains($lower, 'ssl') || str_contains($lower, 'tls') || str_contains($lower, 'certificate')) return ['kind' => 'tls', 'scope' => 'connection', 'permanent' => false, 'code' => $code];
    if (str_contains($lower, 'unable to connect') || str_contains($lower, 'connection refused') || str_contains($lower, 'invalid smtp greeting') || str_contains($lower, 'public internet address') || str_contains($lower, 'invalid smtp hostname')) return ['kind' => 'connection', 'scope' => 'connection', 'permanent' => false, 'code' => $code];
    if ($stage === 'MAIL' || str_contains($lower, 'sender')) return ['kind' => 'sender_rejected', 'scope' => 'connection', 'permanent' => $code >= 500, 'code' => $code];
    if ($stage === 'RCPT' || str_contains($lower, 'invalid recipient')) return ['kind' => 'recipient_invalid', 'scope' => 'message', 'permanent' => $code >= 500 || $code === 0, 'code' => $code];
    if (in_array($code, [421, 450, 451, 452], true) && preg_match('/rate|too many|limit|throttl/i', $msg)) return ['kind' => 'rate_limited', 'scope' => 'connection', 'permanent' => false, 'code' => $code];
    if ($code >= 400 && $code < 500) return ['kind' => 'temporary', 'scope' => 'message', 'permanent' => false, 'code' => $code];
    if ($code >= 500) return ['kind' => 'rejected', 'scope' => 'message', 'permanent' => true, 'code' => $code];
    return ['kind' => 'unknown', 'scope' => 'connection', 'permanent' => false, 'code' => $code];
}

function oxyfitSmtpRecordResult(PDO $db, bool $ok, ?string $error = null, ?string $kind = null): void {
    $row = oxyfitSmtpConfigRow($db);
    $wasFailing = ($row['status'] ?? '') === 'failing';
    $now = oxyfitAlertNow();
    if ($ok) {
        $db->prepare("UPDATE system_smtp_config SET status = CASE WHEN sendingDisabled = 1 THEN 'disabled' ELSE 'healthy' END, lastOkAt = ?, lastVerifiedAt = ?, lastError = NULL WHERE id = 'default'")->execute([$now, $now]);
        if ($wasFailing) {
            foreach (oxyfitAlertOpenByComponent($db, 'notification', 'smtp') as $inc) {
                oxyfitAlertResolve($db, $inc, null, 'SMTP delivery recovered: the mail server accepted a message.', 'automatic');
            }
        }
        return;
    }
    $db->prepare("UPDATE system_smtp_config SET status = CASE WHEN sendingDisabled = 1 THEN 'disabled' ELSE 'failing' END, lastFailAt = ?, lastError = ? WHERE id = 'default'")
        ->execute([$now, oxyfitAlertRedact((string)$error, 500)]);
    oxyfitAlertRecord($db, [
        'product' => 'core', 'environment' => oxyfitAlertCurrentEnvironment(), 'category' => 'notification', 'module' => 'email', 'component' => 'smtp',
        'severity' => $kind === 'authentication' || $kind === 'configuration' ? 'high' : 'medium',
        'title' => 'SMTP delivery failure: ' . str_replace('_', ' ', (string)$kind),
        'description' => 'The platform mail server could not deliver alerts. Notifications stay queued until SMTP recovers. Last error: ' . oxyfitAlertRedact((string)$error, 400),
        'source' => 'notification_worker', 'fingerprintKey' => 'smtp:' . $kind,
    ]);
}

function oxyfitSmtpTestConnection(PDO $db, array $actor): array {
    $row = oxyfitSmtpConfigRow($db);
    if (empty($row['host'])) return ['ok' => false, 'error' => 'Enter the SMTP hostname first.', 'kind' => 'configuration'];
    try {
        $r = oxyfitSmtpProbe(oxyfitSmtpProfileFromRow($row));
        oxyfitSmtpRecordResult($db, true);
        oxyfitAlertAudit($db, $actor, 'smtp_connection_tested', 'smtp', 'default', 'SMTP connection test succeeded.', ['latencyMs' => $r['latencyMs']]);
        return ['ok' => true, 'latencyMs' => $r['latencyMs']];
    } catch (Throwable $e) {
        $c = oxyfitSmtpClassifyError($e);
        $err = oxyfitAlertRedact($e->getMessage(), 300);
        oxyfitSmtpRecordResult($db, false, $err, $c['kind']);
        oxyfitAlertAudit($db, $actor, 'smtp_connection_tested', 'smtp', 'default', 'SMTP connection test failed (' . $c['kind'] . ').', ['kind' => $c['kind']]);
        return ['ok' => false, 'kind' => $c['kind'], 'error' => $err];
    }
}

/**
 * Ask the server whether it accepts the configured From address for the authenticated mailbox.
 * Opens MAIL FROM and RCPT TO, then resets without sending DATA. Acceptance here is necessary but
 * not sufficient: some servers only reject unauthorised senders after DATA, so a test email is the
 * definitive check.
 */
function oxyfitSmtpValidateSender(PDO $db, array $actor): array {
    $row = oxyfitSmtpConfigRow($db);
    if (!oxyfitSmtpIsReady($row)) return ['ok' => false, 'kind' => 'configuration', 'error' => 'Complete the SMTP configuration (host, sender and password) first.'];
    $rcpt = oxyfitAlertResolveRecipients($db, [])['to'][0] ?? $row['fromEmail'];
    try {
        $sock = smtpOpenAuthenticatedConnection(oxyfitSmtpProfileFromRow($row));
        try {
            smtpSendCommand($sock, 'MAIL FROM:<' . $row['fromEmail'] . '>', '250');
            smtpSendCommand($sock, 'RCPT TO:<' . $rcpt . '>', '250');
            smtpSendCommand($sock, 'RSET', '250');
            @fwrite($sock, "QUIT\r\n");
        } finally { @fclose($sock); }
        $db->prepare("UPDATE system_smtp_config SET senderVerifiedAt = ? WHERE id = 'default'")->execute([oxyfitAlertNow()]);
        oxyfitSmtpRecordResult($db, true);
        oxyfitAlertAudit($db, $actor, 'smtp_sender_validated', 'smtp', 'default', "Mail server accepted {$row['fromEmail']} as sender for the authenticated mailbox.");
        return ['ok' => true, 'fromEmail' => $row['fromEmail'], 'note' => 'The server accepted this sender at the envelope stage. Send a test email to confirm final delivery.'];
    } catch (Throwable $e) {
        $c = oxyfitSmtpClassifyError($e);
        $db->prepare("UPDATE system_smtp_config SET senderVerifiedAt = NULL WHERE id = 'default'")->execute();
        oxyfitAlertAudit($db, $actor, 'smtp_sender_validated', 'smtp', 'default', 'Sender validation failed (' . $c['kind'] . ').', ['kind' => $c['kind']]);
        $hint = $c['kind'] === 'sender_rejected'
            ? "The server refused {$row['fromEmail']} for this mailbox. Ask the mail administrator to authorise it as a sender alias of " . ($row['username'] ?: 'the authenticated mailbox') . ', or set the From address to an authorised alias. OxyFit will not rewrite the sender silently.'
            : 'Fix the connection problem, then validate again.';
        return ['ok' => false, 'kind' => $c['kind'], 'error' => oxyfitAlertRedact($e->getMessage(), 300), 'hint' => $hint];
    }
}

/** Send a test email immediately (not queued) and record the delivery. */
function oxyfitSmtpSendTest(PDO $db, array $actor, array $to): array {
    $row = oxyfitSmtpConfigRow($db);
    if (!oxyfitSmtpIsReady($row)) return ['ok' => false, 'kind' => 'configuration', 'error' => 'SMTP is not ready: complete host, sender and password, and make sure sending is enabled.'];
    $to = array_values(array_unique(array_filter(array_map(fn($e) => strtolower(trim((string)$e)), $to))));
    if (!$to) $to = oxyfitAlertResolveRecipients($db, [])['to'];
    foreach ($to as $e) if (!oxyfitAlertValidEmail($e)) return ['ok' => false, 'kind' => 'recipient_invalid', 'error' => 'Invalid recipient address.'];
    if (!$to) return ['ok' => false, 'kind' => 'recipient_invalid', 'error' => 'Add at least one recipient.'];
    $msg = oxyfitAlertRenderTemplate($db, 'smtp_test', ['actor' => (string)($actor['username'] ?? 'root'), 'host' => $row['host'], 'fromEmail' => $row['fromEmail']]);
    $msgId = generateUuid('ntest');
    try {
        sendViaSmtpSocketMessage(oxyfitSmtpProfileFromRow($row), $to, $msg['subject'], $msg['html'], $msg['text'], ['headers' => ['X-OxyFit-Message' => $msgId]]);
        oxyfitSmtpRecordResult($db, true);
        oxyfitAlertLogDelivery($db, $msgId, null, null, implode(', ', $to), 'accepted', null, null);
        oxyfitAlertAudit($db, $actor, 'smtp_test_email_sent', 'smtp', 'default', 'Test email accepted by the mail server for ' . count($to) . ' recipient(s).');
        return ['ok' => true, 'messageId' => $msgId, 'recipients' => $to, 'note' => 'Accepted by the mail server. Confirm it arrived in the mailbox; acceptance is not proof of inbox delivery.'];
    } catch (Throwable $e) {
        $c = oxyfitSmtpClassifyError($e);
        $err = oxyfitAlertRedact($e->getMessage(), 300);
        if ($c['scope'] === 'connection') oxyfitSmtpRecordResult($db, false, $err, $c['kind']);
        oxyfitAlertLogDelivery($db, $msgId, null, null, implode(', ', $to), 'failed', (string)$c['code'], $err);
        oxyfitAlertAudit($db, $actor, 'smtp_test_email_sent', 'smtp', 'default', 'Test email failed (' . $c['kind'] . ').', ['kind' => $c['kind']]);
        return ['ok' => false, 'kind' => $c['kind'], 'error' => $err];
    }
}

function oxyfitAlertLogDelivery(PDO $db, string $messageId, ?string $queueId, ?string $incidentId, string $recipient, string $status, ?string $code, ?string $error): void {
    try {
        $now = oxyfitAlertNow();
        $db->prepare("INSERT INTO system_notification_deliveries (id, messageId, queueId, incidentId, recipient, status, smtpCode, error, attemptedAt, deliveredAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('ndlv'), $messageId, $queueId, $incidentId, substr($recipient, 0, 250), $status, $code, $error ? oxyfitAlertRedact($error, 500) : null, $now, $status === 'accepted' ? $now : null]);
    } catch (Throwable $e) {}
}

// ---------------------------------------------------------------------------
// Recipients
// ---------------------------------------------------------------------------

function oxyfitAlertRecipientList(PDO $db): array {
    return $db->query("SELECT id, email, name, recipientType, scope, scopeValue, groupName, enabled, verifiedAt, createdAt, updatedAt FROM system_notification_recipients ORDER BY scope, recipientType DESC, email")->fetchAll(PDO::FETCH_ASSOC);
}

function oxyfitAlertValidateRecipient(array $in): array {
    $email = strtolower(trim((string)($in['email'] ?? '')));
    if (!oxyfitAlertValidEmail($email)) throw new InvalidArgumentException('Enter a valid email address.');
    $type = strtoupper(trim((string)($in['recipientType'] ?? 'TO')));
    if (!in_array($type, ['TO', 'CC', 'BCC'], true)) throw new InvalidArgumentException('Recipient type must be TO, CC or BCC.');
    $scope = strtolower(trim((string)($in['scope'] ?? 'global')));
    if (!in_array($scope, OXYFIT_ALERT_RECIPIENT_SCOPES, true)) throw new InvalidArgumentException('Unknown recipient scope.');
    $value = trim((string)($in['scopeValue'] ?? ''));
    if ($scope === 'severity' && !isset(OXYFIT_ALERT_SEVERITIES[$value])) throw new InvalidArgumentException('Choose a severity for this recipient.');
    if ($scope === 'environment' && !in_array($value, OXYFIT_ALERT_ENVIRONMENTS, true)) throw new InvalidArgumentException('Choose an environment for this recipient.');
    if ($scope === 'category' && !in_array($value, OXYFIT_ALERT_CATEGORIES, true)) throw new InvalidArgumentException('Choose a category for this recipient.');
    if ($scope === 'product' && !preg_match('/^[a-z0-9_-]{2,40}$/', $value)) throw new InvalidArgumentException('Choose a product for this recipient.');
    if (in_array($scope, ['global', 'escalation'], true)) $value = '';
    $group = trim((string)($in['groupName'] ?? ''));
    if ($scope === 'group' && $group === '') throw new InvalidArgumentException('Enter a group name.');
    if (strlen($group) > 120) throw new InvalidArgumentException('Group name is too long.');
    $name = trim((string)($in['name'] ?? ''));
    if (strlen($name) > 160 || preg_match('/[\r\n<>"]/', $name)) throw new InvalidArgumentException('Invalid recipient name.');
    return ['email' => $email, 'recipientType' => $type, 'scope' => $scope, 'scopeValue' => $value !== '' ? $value : null, 'groupName' => $group !== '' ? $group : null, 'name' => $name !== '' ? $name : null,
        'enabled' => !array_key_exists('enabled', $in) || filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0];
}

function oxyfitAlertRecipientSave(PDO $db, array $in, array $actor, ?string $id = null): array {
    $r = oxyfitAlertValidateRecipient($in);
    $dup = $db->prepare("SELECT id FROM system_notification_recipients WHERE LOWER(email) = ? AND recipientType = ? AND scope = ? AND COALESCE(scopeValue, '') = ? AND COALESCE(groupName, '') = ?" . ($id ? ' AND id <> ?' : ''));
    $params = [$r['email'], $r['recipientType'], $r['scope'], (string)$r['scopeValue'], (string)$r['groupName']];
    if ($id) $params[] = $id;
    $dup->execute($params);
    if ($dup->fetchColumn()) throw new InvalidArgumentException('This recipient already exists with the same type and scope.');
    $now = oxyfitAlertNow();
    if ($id) {
        $cur = $db->prepare("SELECT email FROM system_notification_recipients WHERE id = ?");
        $cur->execute([$id]);
        $old = $cur->fetchColumn();
        if ($old === false) throw new OutOfBoundsException('Recipient not found.');
        $db->prepare("UPDATE system_notification_recipients SET email = ?, name = ?, recipientType = ?, scope = ?, scopeValue = ?, groupName = ?, enabled = ?, verifiedAt = CASE WHEN LOWER(email) = ? THEN verifiedAt ELSE NULL END, updatedAt = ? WHERE id = ?")
            ->execute([$r['email'], $r['name'], $r['recipientType'], $r['scope'], $r['scopeValue'], $r['groupName'], $r['enabled'], $r['email'], $now, $id]);
        oxyfitAlertAudit($db, $actor, 'recipient_updated', 'recipient', $id, "Alert recipient {$r['email']} updated ({$r['recipientType']}, {$r['scope']}).");
    } else {
        $id = generateUuid('nrcp');
        $db->prepare("INSERT INTO system_notification_recipients (id, email, name, recipientType, scope, scopeValue, groupName, enabled, createdAt, updatedAt, createdBy) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $r['email'], $r['name'], $r['recipientType'], $r['scope'], $r['scopeValue'], $r['groupName'], $r['enabled'], $now, $now, (string)($actor['username'] ?? 'root')]);
        oxyfitAlertAudit($db, $actor, 'recipient_added', 'recipient', $id, "Alert recipient {$r['email']} added ({$r['recipientType']}, {$r['scope']}).");
    }
    $st = $db->prepare("SELECT * FROM system_notification_recipients WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

function oxyfitAlertRecipientDelete(PDO $db, string $id, array $actor): void {
    $st = $db->prepare("SELECT email FROM system_notification_recipients WHERE id = ?");
    $st->execute([$id]);
    $email = $st->fetchColumn();
    if ($email === false) throw new OutOfBoundsException('Recipient not found.');
    $db->prepare("DELETE FROM system_notification_recipients WHERE id = ?")->execute([$id]);
    oxyfitAlertAudit($db, $actor, 'recipient_removed', 'recipient', $id, "Alert recipient {$email} removed.");
}

/**
 * Recipients for an incident or message. Global recipients always apply; scoped ones apply when they match.
 * Escalation recipients are added only for escalations. Duplicates are removed (TO wins over CC over BCC).
 */
function oxyfitAlertResolveRecipients(PDO $db, array $ctx, bool $escalation = false): array {
    $rows = $db->query("SELECT email, recipientType, scope, scopeValue, groupName FROM system_notification_recipients WHERE enabled = 1")->fetchAll(PDO::FETCH_ASSOC);
    $groups = (array)($ctx['groups'] ?? []);
    $out = ['to' => [], 'cc' => [], 'bcc' => []];
    foreach ($rows as $r) {
        $match = match ($r['scope']) {
            'global' => true,
            'severity' => ($ctx['severity'] ?? null) === $r['scopeValue'],
            'product' => ($ctx['product'] ?? null) === $r['scopeValue'],
            'environment' => ($ctx['environment'] ?? null) === $r['scopeValue'],
            'category' => ($ctx['category'] ?? null) === $r['scopeValue'],
            'escalation' => $escalation,
            'group' => in_array($r['groupName'], $groups, true),
            default => false,
        };
        if (!$match) continue;
        $out[strtolower($r['recipientType'])][] = strtolower($r['email']);
    }
    $out['to'] = array_values(array_unique($out['to']));
    $out['cc'] = array_values(array_diff(array_unique($out['cc']), $out['to']));
    $out['bcc'] = array_values(array_diff(array_unique($out['bcc']), $out['to'], $out['cc']));
    if (!$out['to'] && $out['cc']) $out['to'][] = array_shift($out['cc']);
    return $out;
}

// ---------------------------------------------------------------------------
// Products
// ---------------------------------------------------------------------------

function oxyfitAlertProductRow(PDO $db, string $productKey, string $environment): ?array {
    $st = $db->prepare("SELECT * FROM system_alert_products WHERE productKey = ? AND environment = ?");
    $st->execute([$productKey, $environment]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function oxyfitAlertProductPublic(array $row): array {
    $out = $row;
    unset($out['secretEnc']);
    $out['hasSecret'] = !empty($row['secretEnc']);
    $out['enabled'] = !empty($row['enabled']);
    return $out;
}

function oxyfitAlertProductSave(PDO $db, array $in, array $actor, ?string $id = null): array {
    $now = oxyfitAlertNow();
    if ($id) {
        $st = $db->prepare("SELECT * FROM system_alert_products WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new OutOfBoundsException('Product not found.');
        $enabled = array_key_exists('enabled', $in) ? (filter_var($in['enabled'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : (int)$row['enabled'];
        $hb = array_key_exists('expectedHeartbeatSeconds', $in) ? (int)$in['expectedHeartbeatSeconds'] : (int)$row['expectedHeartbeatSeconds'];
        if ($hb < 60 || $hb > 86400) throw new InvalidArgumentException('Heartbeat interval must be between 60 seconds and 24 hours.');
        $name = array_key_exists('name', $in) ? trim((string)$in['name']) : $row['name'];
        if ($name === '' || strlen($name) > 160) throw new InvalidArgumentException('Enter a product name.');
        $endpoint = array_key_exists('healthEndpoint', $in) ? trim((string)$in['healthEndpoint']) : (string)$row['healthEndpoint'];
        if ($endpoint !== '' && !preg_match('#^https://[^\s]+$#i', $endpoint)) throw new InvalidArgumentException('Health endpoint must be an https:// URL.');
        $db->prepare("UPDATE system_alert_products SET name = ?, enabled = ?, expectedHeartbeatSeconds = ?, healthEndpoint = ?, updatedAt = ?, updatedBy = ? WHERE id = ?")
            ->execute([$name, $enabled, $hb, $endpoint !== '' ? $endpoint : null, $now, (string)($actor['username'] ?? 'root'), $id]);
        oxyfitAlertAudit($db, $actor, 'product_updated', 'product', $id, "Monitored product {$row['productKey']} ({$row['environment']}) updated.");
    } else {
        $key = strtolower(trim((string)($in['productKey'] ?? '')));
        $env = strtolower(trim((string)($in['environment'] ?? '')));
        if (!preg_match('/^[a-z0-9_-]{2,40}$/', $key)) throw new InvalidArgumentException('Product key must be 2 to 40 lowercase letters, digits, dashes or underscores.');
        if (!in_array($env, OXYFIT_ALERT_ENVIRONMENTS, true)) throw new InvalidArgumentException('Choose an environment.');
        if (oxyfitAlertProductRow($db, $key, $env)) throw new InvalidArgumentException('This product is already registered for that environment.');
        $name = trim((string)($in['name'] ?? (oxyfitAlertProductCatalog()[$key]['name'] ?? '')));
        if ($name === '' || strlen($name) > 160) throw new InvalidArgumentException('Enter a product name.');
        $hb = (int)($in['expectedHeartbeatSeconds'] ?? 300);
        if ($hb < 60 || $hb > 86400) throw new InvalidArgumentException('Heartbeat interval must be between 60 seconds and 24 hours.');
        $id = "prod_{$key}_{$env}";
        $db->prepare("INSERT INTO system_alert_products (id, productKey, name, environment, secretEnc, enabled, expectedHeartbeatSeconds, lastStatus, createdAt, updatedAt, updatedBy) VALUES (?, ?, ?, ?, NULL, 1, ?, 'unknown', ?, ?, ?)")
            ->execute([$id, $key, $name, $env, $hb, $now, $now, (string)($actor['username'] ?? 'root')]);
        oxyfitAlertAudit($db, $actor, 'product_registered', 'product', $id, "Monitored product {$key} registered for {$env}.");
    }
    $st = $db->prepare("SELECT * FROM system_alert_products WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

/** Generate a new signing secret. The plaintext is returned once to ROOT and stored only encrypted. */
function oxyfitAlertProductRotateSecret(PDO $db, string $id, array $actor): array {
    $st = $db->prepare("SELECT * FROM system_alert_products WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new OutOfBoundsException('Product not found.');
    $secret = bin2hex(random_bytes(32));
    $enc = oxyfitEncryptSecret($secret);
    if (!$enc || $enc === $secret) throw new RuntimeException('The signing secret could not be encrypted.');
    $db->prepare("UPDATE system_alert_products SET secretEnc = ?, updatedAt = ?, updatedBy = ? WHERE id = ?")->execute([$enc, oxyfitAlertNow(), (string)($actor['username'] ?? 'root'), $id]);
    oxyfitAlertAudit($db, $actor, 'product_secret_rotated', 'product', $id, "Signing secret issued for {$row['productKey']} ({$row['environment']}). Previous secret revoked.");
    return ['productKey' => $row['productKey'], 'environment' => $row['environment'], 'secret' => $secret];
}

// ---------------------------------------------------------------------------
// Incidents
// ---------------------------------------------------------------------------

function oxyfitAlertNormaliseForFingerprint(string $s): string {
    $s = strtolower($s);
    $s = preg_replace('/\b[0-9a-f]{8,}\b/', '#', $s) ?? $s;
    $s = preg_replace('/\b[a-z]+_[0-9a-f]{6,}\b/', '#', $s) ?? $s;
    $s = preg_replace('/\d+/', '#', $s) ?? $s;
    return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
}

function oxyfitAlertFingerprint(array $ev): string {
    $parts = [$ev['product'], $ev['environment'], $ev['category'], (string)($ev['module'] ?? ''), (string)($ev['component'] ?? '')];
    $parts[] = !empty($ev['fingerprintKey']) ? (string)$ev['fingerprintKey'] : oxyfitAlertNormaliseForFingerprint((string)$ev['title']) . '|' . oxyfitAlertNormaliseForFingerprint((string)($ev['errorRef'] ?? ''));
    return hash('sha256', implode('|', $parts));
}

function oxyfitAlertNormaliseEvent(array $ev): array {
    $sev = strtolower((string)($ev['severity'] ?? 'medium'));
    if ($sev === 'informational') $sev = 'info';
    if (!isset(OXYFIT_ALERT_SEVERITIES[$sev])) $sev = 'medium';
    $env = strtolower((string)($ev['environment'] ?? oxyfitAlertCurrentEnvironment()));
    if (!in_array($env, OXYFIT_ALERT_ENVIRONMENTS, true)) $env = 'production';
    $cat = strtolower((string)($ev['category'] ?? 'application'));
    if (!in_array($cat, OXYFIT_ALERT_CATEGORIES, true)) $cat = 'application';
    $product = strtolower((string)($ev['product'] ?? 'core'));
    if (!preg_match('/^[a-z0-9_-]{2,40}$/', $product)) $product = 'core';
    $clip = static fn($v, $n) => oxyfitAlertRedact(trim((string)$v), $n);
    $title = $clip($ev['title'] ?? '', 200);
    if ($title === '') $title = 'Unnamed incident';
    return [
        'product' => $product, 'environment' => $env, 'category' => $cat, 'severity' => $sev,
        'module' => $clip($ev['module'] ?? '', 100) ?: null, 'component' => $clip($ev['component'] ?? '', 150) ?: null,
        'title' => $title, 'description' => $clip($ev['description'] ?? '', 4000),
        'errorRef' => $clip($ev['errorRef'] ?? '', 180) ?: null, 'source' => $clip($ev['source'] ?? ($ev['detectionSource'] ?? 'application'), 100),
        'logRefs' => array_slice(array_map(fn($x) => $clip($x, 300), (array)($ev['logRefs'] ?? [])), 0, 10),
        'fingerprintKey' => $clip($ev['fingerprintKey'] ?? '', 180), 'rule' => preg_replace('/[^a-z0-9_.-]/', '', strtolower((string)($ev['rule'] ?? ''))),
        'institutionId' => preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)($ev['institutionId'] ?? '')) ? (string)$ev['institutionId'] : null,
    ];
}

function oxyfitAlertEvent(PDO $db, ?string $incidentId, string $type, string $message, array $payload = [], ?array $actor = null, ?array $inc = null): void {
    try {
        $db->prepare("INSERT INTO system_alert_events (id, incidentId, productKey, environment, eventType, severity, message, payloadJson, actor, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([generateUuid('aev'), $incidentId, $inc['productKey'] ?? ($payload['product'] ?? null), $inc['environment'] ?? ($payload['environment'] ?? null), $type, $inc['severity'] ?? ($payload['severity'] ?? null), oxyfitAlertRedact($message, 1000), oxyfitAlertJson($payload), (string)($actor['username'] ?? 'system'), oxyfitAlertNow()]);
    } catch (Throwable $e) {}
}

function oxyfitAlertIncident(PDO $db, string $id): ?array {
    $st = $db->prepare("SELECT * FROM system_alert_incidents WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function oxyfitAlertOpenByComponent(PDO $db, string $category, string $component): array {
    $ph = implode(',', array_fill(0, count(OXYFIT_ALERT_OPEN_STATUSES), '?'));
    $st = $db->prepare("SELECT * FROM system_alert_incidents WHERE category = ? AND component = ? AND status IN ({$ph})");
    $st->execute(array_merge([$category, $component], OXYFIT_ALERT_OPEN_STATUSES));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function oxyfitAlertRuleDefaults(): array {
    return [
        'auth.failed_login' => ['name' => 'Repeated failed sign-ins', 'category' => 'security', 'severity' => 'medium', 'threshold' => 10, 'window' => 600],
        'auth.root_denied' => ['name' => 'Unauthorised ROOT access attempts', 'category' => 'security', 'severity' => 'high', 'threshold' => 5, 'window' => 600],
        'auth.permission_denied' => ['name' => 'Repeated permission denials', 'category' => 'security', 'severity' => 'low', 'threshold' => 20, 'window' => 600],
        'auth.reset_abuse' => ['name' => 'Password reset abuse', 'category' => 'security', 'severity' => 'medium', 'threshold' => 10, 'window' => 900],
        'security.cross_tenant' => ['name' => 'Blocked cross-tenant access attempts', 'category' => 'security', 'severity' => 'high', 'threshold' => 3, 'window' => 600],
        'payments.webhook_signature' => ['name' => 'Invalid payment webhook signatures', 'category' => 'integration', 'severity' => 'medium', 'threshold' => 5, 'window' => 900],
        'security.config_change' => ['name' => 'Security-sensitive configuration change', 'category' => 'security', 'severity' => 'info', 'threshold' => 1, 'window' => 60],
        'http.5xx' => ['name' => 'Server errors on an API route', 'category' => 'application', 'severity' => 'medium', 'threshold' => 3, 'window' => 600],
        'db.deadlock' => ['name' => 'Database deadlocks', 'category' => 'database', 'severity' => 'medium', 'threshold' => 3, 'window' => 600],
        'jobs.failed' => ['name' => 'Background job failures', 'category' => 'module', 'severity' => 'medium', 'threshold' => 3, 'window' => 3600],
    ];
}

function oxyfitAlertRule(PDO $db, string $key): ?array {
    $defaults = oxyfitAlertRuleDefaults();
    if (!isset($defaults[$key])) return null;
    $rule = $defaults[$key] + ['enabled' => true];
    try {
        $st = $db->prepare("SELECT * FROM system_alert_rules WHERE ruleKey = ?");
        $st->execute([$key]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $rule['severity'] = $r['severity']; $rule['threshold'] = (int)$r['thresholdCount']; $rule['window'] = (int)$r['windowSeconds']; $rule['enabled'] = (bool)$r['enabled'];
        }
    } catch (Throwable $e) {}
    return $rule;
}

/**
 * Record an occurrence. Repeats of an open incident with the same fingerprint are grouped; a repeat after
 * resolution opens a new incident linked to the old one. Never throws.
 */
function oxyfitAlertRecord(PDO $db, array $raw): ?array {
    static $depth = 0;
    if ($depth > 0) return null;
    $depth++;
    try {
        $ev = oxyfitAlertNormaliseEvent($raw);
        $rule = $ev['rule'] !== '' ? oxyfitAlertRule($db, $ev['rule']) : null;
        if ($rule && empty($rule['enabled'])) return null;
        if ($rule) { $ev['severity'] = $rule['severity']; $ev['category'] = $rule['category']; }
        $fp = oxyfitAlertFingerprint($ev);
        $now = oxyfitAlertNow();
        $ph = implode(',', array_fill(0, count(OXYFIT_ALERT_OPEN_STATUSES), '?'));
        $st = $db->prepare("SELECT * FROM system_alert_incidents WHERE fingerprint = ? AND status IN ({$ph}) ORDER BY createdAt DESC LIMIT 1");
        $st->execute(array_merge([$fp], OXYFIT_ALERT_OPEN_STATUSES));
        $open = $st->fetch(PDO::FETCH_ASSOC);
        $window = (int)($rule['window'] ?? 0);

        if ($open) {
            $winStart = (string)($open['windowStartedAt'] ?? '');
            $resetWindow = $window > 0 && ($winStart === '' || strtotime($winStart) < time() - $window);
            $newSev = OXYFIT_ALERT_SEVERITIES[$ev['severity']] > OXYFIT_ALERT_SEVERITIES[$open['severity']] ? $ev['severity'] : $open['severity'];
            $db->prepare("UPDATE system_alert_incidents SET occurrenceCount = occurrenceCount + 1, lastSeenAt = ?, severity = ?, windowStartedAt = ?, windowCount = ?, updatedAt = ? WHERE id = ?")
                ->execute([$now, $newSev, $resetWindow ? $now : ($winStart ?: $now), $resetWindow ? 1 : (int)$open['windowCount'] + 1, $now, $open['id']]);
            $inc = oxyfitAlertIncident($db, $open['id']);
            if ((int)$inc['occurrenceCount'] <= 20 || (int)$inc['occurrenceCount'] % 50 === 0) {
                oxyfitAlertEvent($db, $inc['id'], 'occurrence', 'Repeated occurrence #' . $inc['occurrenceCount'], ['source' => $ev['source'], 'errorRef' => $ev['errorRef']], null, $inc);
            }
            $reason = $newSev !== $open['severity'] ? 'severity_raised' : 'repeat';
            if ($inc['status'] !== 'suppressed' || (!empty($inc['suppressedUntil']) && strtotime($inc['suppressedUntil']) < time())) {
                oxyfitAlertMaybeNotify($db, $inc, $reason);
            }
            return ['action' => 'grouped', 'incident' => oxyfitAlertIncident($db, $open['id'])];
        }

        $prev = $db->prepare("SELECT id FROM system_alert_incidents WHERE fingerprint = ? ORDER BY createdAt DESC LIMIT 1");
        $prev->execute([$fp]);
        $related = $prev->fetchColumn() ?: null;
        $id = 'INC-' . strtoupper(substr(bin2hex(random_bytes(6)), 0, 10));
        $db->prepare("INSERT INTO system_alert_incidents (id, fingerprint, productKey, environment, module, component, severity, category, title, description, firstSeenAt, lastSeenAt, occurrenceCount, detectionSource, errorRef, logRefsJson, status, relatedIncidentId, notificationStatus, institutionId, windowStartedAt, windowCount, ruleKey, createdAt, updatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, 'new', ?, 'pending', ?, ?, 1, ?, ?, ?)")
            ->execute([$id, $fp, $ev['product'], $ev['environment'], $ev['module'], $ev['component'], $ev['severity'], $ev['category'], $ev['title'], $ev['description'], $now, $now, $ev['source'], $ev['errorRef'], oxyfitAlertJson($ev['logRefs']), $related, $ev['institutionId'], $now, $ev['rule'] ?: null, $now, $now]);
        $inc = oxyfitAlertIncident($db, $id);
        oxyfitAlertEvent($db, $id, $related ? 'recurred' : 'created', $related ? "Recurred after incident {$related} was resolved." : 'Incident opened.', ['source' => $ev['source']], null, $inc);
        try {
            $db->prepare("UPDATE system_alert_products SET lastIncidentAt = ? WHERE productKey = ? AND environment = ?")->execute([$now, $ev['product'], $ev['environment']]);
        } catch (Throwable $e) {}
        if (oxyfitAlertSuppressedByRule($db, $inc)) {
            $db->prepare("UPDATE system_alert_incidents SET notificationStatus = 'suppressed' WHERE id = ?")->execute([$id]);
        } else {
            oxyfitAlertMaybeNotify($db, $inc, $related ? 'recurred' : 'new');
        }
        return ['action' => $related ? 'recurred' : 'created', 'incident' => oxyfitAlertIncident($db, $id)];
    } catch (Throwable $e) {
        error_log('[Alerting Record] ' . $e->getMessage());
        return null;
    } finally {
        $depth--;
    }
}

function oxyfitAlertSuppressedByRule(PDO $db, array $inc): bool {
    $p = oxyfitAlertPolicy($db);
    foreach ($p['suppressionRules'] as $r) {
        if ($r['until'] !== '' && strtotime($r['until']) < time()) continue;
        if ($r['product'] !== '' && $r['product'] !== $inc['productKey']) continue;
        if ($r['category'] !== '' && $r['category'] !== $inc['category']) continue;
        if ($r['titleContains'] !== '' && stripos((string)$inc['title'], $r['titleContains']) === false) continue;
        return true;
    }
    return false;
}

function oxyfitAlertInMaintenance(array $policy, string $product, ?int $ts = null): bool {
    $ts = $ts ?? time();
    foreach ($policy['maintenanceWindows'] as $w) {
        if ($ts >= strtotime($w['start']) && $ts <= strtotime($w['end']) && (empty($w['products']) || in_array($product, $w['products'], true))) return true;
    }
    return false;
}

/** Unix time when quiet hours end, or null when not inside quiet hours. */
function oxyfitAlertQuietUntil(array $policy, ?int $ts = null): ?int {
    $q = $policy['quietHours'];
    if (empty($q['enabled'])) return null;
    $ts = $ts ?? time();
    $mins = (int)date('G', $ts) * 60 + (int)date('i', $ts);
    [$sh, $sm] = array_map('intval', explode(':', $q['start']));
    [$eh, $em] = array_map('intval', explode(':', $q['end']));
    $start = $sh * 60 + $sm; $end = $eh * 60 + $em;
    $inside = $start <= $end ? ($mins >= $start && $mins < $end) : ($mins >= $start || $mins < $end);
    if (!$inside) return null;
    $endTs = strtotime(date('Y-m-d', $ts) . ' ' . $q['end']);
    if ($endTs <= $ts) $endTs += 86400;
    return $endTs;
}

/**
 * Decide whether an incident change produces an email, and queue it. Reasons: new, recurred, repeat,
 * severity_raised, escalation, recovered, manual.
 */
function oxyfitAlertMaybeNotify(PDO $db, array $inc, string $reason): ?string {
    $policy = oxyfitAlertPolicy($db);
    $sev = $inc['severity'];
    $sp = $policy['severities'][$sev] ?? ['mode' => 'dashboard'];
    $skip = function (string $why) use ($db, $inc) {
        if (($inc['notificationStatus'] ?? '') === 'pending') {
            $db->prepare("UPDATE system_alert_incidents SET notificationStatus = ? WHERE id = ? AND notificationStatus = 'pending'")->execute([$why, $inc['id']]);
        }
        return null;
    };
    if (empty($policy['globalEnabled'])) return $skip('disabled');
    if (empty($policy['environments'][$inc['environment']])) return $skip('environment_muted');
    if (isset($policy['categories'][$inc['category']]) && !$policy['categories'][$inc['category']]) return $skip('category_muted');
    if (isset($policy['products'][$inc['productKey']]) && !$policy['products'][$inc['productKey']]) return $skip('product_muted');
    if ($reason === 'recovered' && empty($policy['recoveryNotifications'])) return null;
    if ($reason === 'recovered' && empty($inc['notifiedAt'])) return null;
    if ($sev !== 'critical' && oxyfitAlertInMaintenance($policy, $inc['productKey'])) return $skip('maintenance');

    // The alerting subsystem reports on itself locally; emailing through a failing mail server would loop.
    if ($inc['category'] === 'notification' && $reason !== 'recovered') {
        $smtp = oxyfitSmtpConfigRow($db);
        if (($smtp['status'] ?? '') !== 'healthy') return $skip('local_only');
    }

    if (!in_array($reason, ['escalation', 'recovered', 'manual'], true)) {
        if (in_array($sp['mode'], ['digest', 'dashboard'], true)) return $skip($sp['mode']);
        if ($sp['mode'] === 'confirm' && (int)$inc['occurrenceCount'] < (int)$sp['confirmCount'] && (int)($inc['windowCount'] ?? 0) < (int)$sp['confirmCount']) return null;
        if (!empty($inc['ruleKey'])) {
            $rule = oxyfitAlertRule($db, (string)$inc['ruleKey']);
            if ($rule && (int)($inc['windowCount'] ?? 0) < (int)$rule['threshold']) return null;
        }
        if ($reason === 'repeat' || $reason === 'severity_raised') {
            $last = (string)($inc['lastNotifiedAt'] ?? '');
            $cool = (int)$sp['cooldownMinutes'] * 60;
            if ($last !== '' && $reason === 'repeat') return null;
            if ($last !== '' && strtotime($last) > time() - $cool) return null;
        }
    }

    $templateKey = oxyfitAlertTemplateForIncident($inc, $reason);
    $recipients = oxyfitAlertResolveRecipients($db, ['severity' => $sev, 'product' => $inc['productKey'], 'environment' => $inc['environment'], 'category' => $inc['category']], $reason === 'escalation');
    if (!$recipients['to']) return $skip('no_recipients');
    $vars = oxyfitAlertIncidentVars($db, $inc, $reason);
    $msg = oxyfitAlertRenderTemplate($db, $templateKey, $vars);
    $seq = match ($reason) {
        'escalation' => 'esc' . ((int)$inc['escalationLevel']),
        'severity_raised' => 'sev-' . $sev,
        'manual' => 'manual-' . time(),
        default => $reason,
    };
    $quiet = ($sev !== 'critical') ? oxyfitAlertQuietUntil($policy) : null;
    $qid = oxyfitNotifyEnqueue($db, [
        'incidentId' => $inc['id'], 'templateKey' => $templateKey, 'category' => 'operational',
        'to' => $recipients['to'], 'cc' => $recipients['cc'], 'bcc' => $recipients['bcc'],
        'subject' => $msg['subject'], 'html' => $msg['html'], 'text' => $msg['text'],
        'dedupeKey' => "inc:{$inc['id']}:{$seq}", 'priority' => OXYFIT_ALERT_SEVERITIES[$sev],
        'notBefore' => $quiet ? date('c', $quiet) : null,
        'meta' => ['reason' => $reason, 'environment' => $inc['environment']],
    ]);
    if ($qid) {
        $now = oxyfitAlertNow();
        $db->prepare("UPDATE system_alert_incidents SET notificationStatus = 'queued', lastNotifiedAt = ?, notifiedAt = COALESCE(notifiedAt, ?), updatedAt = ? WHERE id = ?")->execute([$now, $now, $now, $inc['id']]);
        oxyfitAlertEvent($db, $inc['id'], 'notification_queued', "Notification queued ({$reason}) for " . count($recipients['to']) . ' primary recipient(s).', ['queueId' => $qid, 'template' => $templateKey], null, $inc);
        if (in_array($sev, ['critical', 'high'], true) && !$quiet) oxyfitNotifyRequestImmediateSend($qid);
    }
    return $qid;
}

function oxyfitAlertIncidentVars(PDO $db, array $inc, string $reason): array {
    $base = function_exists('oxyfitAppBaseUrlForLinks') ? oxyfitAppBaseUrlForLinks($db) : '';
    return [
        'incidentId' => $inc['id'], 'title' => $inc['title'], 'description' => (string)$inc['description'],
        'severity' => $inc['severity'], 'severityLabel' => ucfirst($inc['severity']),
        'product' => $inc['productKey'], 'productName' => oxyfitAlertProductCatalog()[$inc['productKey']]['name'] ?? ucfirst($inc['productKey']),
        'environment' => $inc['environment'], 'category' => $inc['category'], 'module' => (string)$inc['module'], 'component' => (string)$inc['component'],
        'status' => $inc['status'], 'occurrences' => (string)$inc['occurrenceCount'], 'firstSeen' => $inc['firstSeenAt'], 'lastSeen' => $inc['lastSeenAt'],
        'detectionSource' => (string)$inc['detectionSource'], 'errorRef' => (string)$inc['errorRef'], 'resolution' => (string)($inc['resolutionDetails'] ?? ''),
        'reason' => $reason, 'escalationLevel' => (string)$inc['escalationLevel'],
        'actionUrl' => rtrim($base, '/') . '/#admin-settings/alerts/incident/' . rawurlencode($inc['id']),
    ];
}

/** Application base URL for links in emails (never taken from the request Host header). */
function oxyfitAppBaseUrlForLinks(PDO $db): string {
    $env = trim((string)(getenv('OXYFIT_APP_URL') ?: ''));
    if ($env !== '') return rtrim($env, '/');
    try {
        $st = $db->prepare("SELECT `value` FROM config WHERE `key` = 'appBaseUrl'");
        $st->execute();
        $v = trim((string)($st->fetchColumn() ?: ''));
        if ($v !== '' && preg_match('#^https?://#i', $v)) return rtrim($v, '/');
    } catch (Throwable $e) {}
    // Web requests pass the router's host policy first, so the validated Host header can build links.
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if (PHP_SAPI !== 'cli' && preg_match('/^[a-z0-9.-]{1,253}(:\d{1,5})?$/', $host)) {
        $https = function_exists('oxyfit_is_https') ? oxyfit_is_https() : (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
        $uri = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $prefix = ($p = strpos($uri, '/api/')) !== false ? substr($uri, 0, $p) : '';
        if (!preg_match('#^[A-Za-z0-9/_.-]*$#', $prefix)) $prefix = '';
        return ($https ? 'https' : 'http') . '://' . $host . rtrim($prefix, '/');
    }
    return '';
}

const OXYFIT_ALERT_TRANSITIONS = [
    'acknowledge' => ['from' => ['new'], 'to' => 'acknowledged'],
    'investigate' => ['from' => ['new', 'acknowledged', 'in_progress'], 'to' => 'investigating'],
    'start' => ['from' => ['new', 'acknowledged', 'investigating'], 'to' => 'in_progress'],
    'resolve' => ['from' => ['new', 'acknowledged', 'investigating', 'in_progress', 'suppressed'], 'to' => 'resolved'],
    'close' => ['from' => ['resolved', 'suppressed'], 'to' => 'closed'],
    'suppress' => ['from' => ['new', 'acknowledged', 'investigating', 'in_progress'], 'to' => 'suppressed'],
    'reopen' => ['from' => ['resolved', 'closed', 'suppressed'], 'to' => 'acknowledged'],
];

function oxyfitAlertResolve(PDO $db, array $inc, ?array $actor, string $details, string $source = 'manual'): array {
    $now = oxyfitAlertNow();
    $db->prepare("UPDATE system_alert_incidents SET status = 'resolved', resolvedAt = ?, resolutionDetails = ?, updatedAt = ? WHERE id = ?")->execute([$now, oxyfitAlertRedact($details, 2000), $now, $inc['id']]);
    $inc = oxyfitAlertIncident($db, $inc['id']);
    oxyfitAlertEvent($db, $inc['id'], 'resolved', ($source === 'automatic' ? 'Resolved automatically: ' : 'Resolved: ') . $details, ['source' => $source], $actor, $inc);
    if (in_array($inc['severity'], ['critical', 'high'], true) || $inc['category'] === 'notification') oxyfitAlertMaybeNotify($db, $inc, 'recovered');
    return $inc;
}

/** ROOT lifecycle actions. Throws InvalidArgumentException for disallowed transitions. */
function oxyfitAlertTransition(PDO $db, string $id, string $action, array $actor, array $data = []): array {
    $inc = oxyfitAlertIncident($db, $id);
    if (!$inc) throw new OutOfBoundsException('Incident not found.');
    $now = oxyfitAlertNow();
    if ($action === 'assign') {
        $to = trim((string)($data['assignedTo'] ?? ''));
        if ($to === '' || strlen($to) > 160 || preg_match('/[\r\n<>]/', $to)) throw new InvalidArgumentException('Enter who owns this incident.');
        $db->prepare("UPDATE system_alert_incidents SET assignedTo = ?, updatedAt = ? WHERE id = ?")->execute([$to, $now, $id]);
        oxyfitAlertEvent($db, $id, 'assigned', "Assigned to {$to}.", [], $actor, $inc);
    } elseif ($action === 'escalate') {
        if (!in_array($inc['status'], OXYFIT_ALERT_OPEN_STATUSES, true)) throw new InvalidArgumentException('Only open incidents can be escalated.');
        $db->prepare("UPDATE system_alert_incidents SET escalationLevel = escalationLevel + 1, escalatedAt = ?, updatedAt = ? WHERE id = ?")->execute([$now, $now, $id]);
        $inc = oxyfitAlertIncident($db, $id);
        oxyfitAlertEvent($db, $id, 'escalated', 'Escalated manually to level ' . $inc['escalationLevel'] . '.', [], $actor, $inc);
        oxyfitAlertMaybeNotify($db, $inc, 'escalation');
    } elseif ($action === 'note') {
        $note = trim((string)($data['note'] ?? ''));
        if ($note === '') throw new InvalidArgumentException('Enter a note.');
        oxyfitAlertEvent($db, $id, 'note', $note, [], $actor, $inc);
    } else {
        $t = OXYFIT_ALERT_TRANSITIONS[$action] ?? null;
        if (!$t) throw new InvalidArgumentException('Unknown incident action.');
        if (!in_array($inc['status'], $t['from'], true)) throw new InvalidArgumentException("An incident that is {$inc['status']} cannot be changed with '{$action}'.");
        if ($action === 'resolve') {
            $details = trim((string)($data['resolution'] ?? ''));
            if ($details === '') throw new InvalidArgumentException('Describe how the incident was resolved.');
            $inc = oxyfitAlertResolve($db, $inc, $actor, $details);
        } elseif ($action === 'suppress') {
            $hours = max(1, min(720, (int)($data['hours'] ?? 24)));
            $db->prepare("UPDATE system_alert_incidents SET status = 'suppressed', suppressedUntil = ?, updatedAt = ? WHERE id = ?")->execute([date('c', time() + $hours * 3600), $now, $id]);
            oxyfitAlertEvent($db, $id, 'suppressed', "Notifications suppressed for {$hours} hour(s).", [], $actor, $inc);
        } else {
            $extra = match ($action) { 'acknowledge' => ', acknowledgedAt = ?', 'close' => ', closedAt = ?', default => '' };
            $params = [$t['to'], $now];
            if ($extra) $params[] = $now;
            $params[] = $id;
            $db->prepare("UPDATE system_alert_incidents SET status = ?, updatedAt = ?{$extra} WHERE id = ?")->execute($params);
            oxyfitAlertEvent($db, $id, $t['to'], ucfirst(str_replace('_', ' ', $t['to'])) . '.', [], $actor, $inc);
        }
    }
    oxyfitAlertAudit($db, $actor, 'incident_' . $action, 'incident', $id, "Incident {$id}: {$action}.");
    return oxyfitAlertIncident($db, $id);
}

function oxyfitAlertListIncidents(PDO $db, array $q): array {
    $where = []; $params = [];
    foreach (['status' => OXYFIT_ALERT_STATUSES, 'severity' => array_keys(OXYFIT_ALERT_SEVERITIES), 'environment' => OXYFIT_ALERT_ENVIRONMENTS, 'category' => OXYFIT_ALERT_CATEGORIES] as $k => $allowed) {
        $v = (string)($q[$k] ?? '');
        if ($v === '') continue;
        if ($k === 'status' && $v === 'open') {
            $where[] = 'status IN (' . implode(',', array_fill(0, count(OXYFIT_ALERT_OPEN_STATUSES), '?')) . ')';
            array_push($params, ...OXYFIT_ALERT_OPEN_STATUSES);
            continue;
        }
        if (!in_array($v, $allowed, true)) continue;
        $where[] = "{$k} = ?"; $params[] = $v;
    }
    if (!empty($q['product']) && preg_match('/^[a-z0-9_-]{2,40}$/', (string)$q['product'])) { $where[] = 'productKey = ?'; $params[] = $q['product']; }
    if (!empty($q['q'])) {
        $term = '%' . str_replace(['%', '_'], ['\\%', '\\_'], substr((string)$q['q'], 0, 100)) . '%';
        $where[] = "(id LIKE ? OR title LIKE ? OR description LIKE ? OR module LIKE ? OR component LIKE ?)";
        array_push($params, $term, $term, $term, $term, $term);
    }
    if (!empty($q['from']) && strtotime((string)$q['from'])) { $where[] = 'lastSeenAt >= ?'; $params[] = date('c', strtotime((string)$q['from'])); }
    if (!empty($q['to']) && strtotime((string)$q['to'])) { $where[] = 'firstSeenAt <= ?'; $params[] = date('c', strtotime((string)$q['to']) + 86399); }
    $sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $sorts = ['lastSeen' => 'lastSeenAt', 'firstSeen' => 'firstSeenAt', 'occurrences' => 'occurrenceCount', 'severity' => "CASE severity WHEN 'critical' THEN 5 WHEN 'high' THEN 4 WHEN 'medium' THEN 3 WHEN 'low' THEN 2 ELSE 1 END"];
    $sort = $sorts[$q['sort'] ?? 'lastSeen'] ?? 'lastSeenAt';
    $dir = strtolower((string)($q['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
    $limit = max(1, min(100, (int)($q['limit'] ?? 25)));
    $offset = max(0, (int)($q['offset'] ?? 0));
    $c = $db->prepare("SELECT COUNT(*) FROM system_alert_incidents{$sql}");
    $c->execute($params);
    $st = $db->prepare("SELECT * FROM system_alert_incidents{$sql} ORDER BY {$sort} {$dir}, id DESC LIMIT {$limit} OFFSET {$offset}");
    $st->execute($params);
    return ['incidents' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => (int)$c->fetchColumn(), 'limit' => $limit, 'offset' => $offset];
}

// ---------------------------------------------------------------------------
// Notification queue
// ---------------------------------------------------------------------------

/** Queue a message. Idempotent by dedupeKey: a second call with the same key returns the existing id. */
function oxyfitNotifyEnqueue(PDO $db, array $m): ?string {
    $to = array_values(array_filter(array_map('strtolower', (array)($m['to'] ?? [])), 'oxyfitAlertValidEmail'));
    if (!$to) return null;
    $cc = array_values(array_filter(array_map('strtolower', (array)($m['cc'] ?? [])), 'oxyfitAlertValidEmail'));
    $bcc = array_values(array_filter(array_map('strtolower', (array)($m['bcc'] ?? [])), 'oxyfitAlertValidEmail'));
    $dedupe = isset($m['dedupeKey']) ? substr((string)$m['dedupeKey'], 0, 190) : null;
    if ($dedupe) {
        $ex = $db->prepare("SELECT id FROM system_notification_queue WHERE dedupeKey = ?");
        $ex->execute([$dedupe]);
        if ($id = $ex->fetchColumn()) return (string)$id;
    }
    $smtp = oxyfitSmtpConfigRow($db);
    $id = generateUuid('nmsg');
    $now = oxyfitAlertNow();
    $expiryHours = (int)($m['expiryHours'] ?? (($m['category'] ?? 'operational') === 'operational' ? 72 : 168));
    try {
        $db->prepare("INSERT INTO system_notification_queue (id, incidentId, templateKey, category, recipient, recipientType, ccJson, bccJson, subject, htmlBody, textBody, status, attempts, maxAttempts, nextRetryAt, dedupeKey, expiresAt, createdAt, metaJson, priority, institutionId) VALUES (?, ?, ?, ?, ?, 'TO', ?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $m['incidentId'] ?? null, $m['templateKey'] ?? null, $m['category'] ?? 'operational', implode(', ', $to), oxyfitAlertJson($cc), oxyfitAlertJson($bcc),
                str_replace(["\r", "\n"], ' ', substr((string)$m['subject'], 0, 250)), (string)$m['html'], (string)$m['text'], max(1, (int)($smtp['maxAttempts'] ?? 5)),
                $m['notBefore'] ?? null, $dedupe, date('c', time() + $expiryHours * 3600), $now, oxyfitAlertJson($m['meta'] ?? []), (int)($m['priority'] ?? 3), $m['institutionId'] ?? null]);
    } catch (Throwable $e) {
        if ($dedupe) {
            $ex = $db->prepare("SELECT id FROM system_notification_queue WHERE dedupeKey = ?");
            $ex->execute([$dedupe]);
            if ($found = $ex->fetchColumn()) return (string)$found;
        }
        error_log('[Alerting Enqueue] ' . $e->getMessage());
        return null;
    }
    return $id;
}

/** After the response is sent (PHP-FPM), try to deliver urgent messages without waiting for cron. */
function oxyfitNotifyRequestImmediateSend(string $queueId): void {
    static $registered = false;
    $GLOBALS['OXYFIT_ALERT_URGENT'][] = $queueId;
    if ($registered || PHP_SAPI === 'cli' || !function_exists('fastcgi_finish_request')) return;
    $registered = true;
    register_shutdown_function(function () {
        try {
            @fastcgi_finish_request();
            $db = getDB();
            if ($db) oxyfitNotifyProcessQueue($db, 10);
        } catch (Throwable $e) {}
    });
}

function oxyfitAlertLockAcquire(PDO $db, string $key, int $ttl): ?string {
    $owner = bin2hex(random_bytes(6));
    $now = time();
    try {
        $db->prepare("DELETE FROM system_alert_locks WHERE lockKey = ? AND expiresAt < ?")->execute([$key, date('c', $now)]);
        $db->prepare("INSERT INTO system_alert_locks (lockKey, owner, acquiredAt, expiresAt) VALUES (?, ?, ?, ?)")->execute([$key, $owner, date('c', $now), date('c', $now + $ttl)]);
        return $owner;
    } catch (Throwable $e) {
        return null;
    }
}

function oxyfitAlertLockRelease(PDO $db, string $key, string $owner): void {
    try { $db->prepare("DELETE FROM system_alert_locks WHERE lockKey = ? AND owner = ?")->execute([$key, $owner]); } catch (Throwable $e) {}
}

function oxyfitNotifyBackoffSeconds(int $base, int $attempt): int {
    $delay = min(6 * 3600, $base * (2 ** max(0, $attempt - 1)));
    $jitter = (int)round($delay * (mt_rand(-20, 20) / 100));
    return max(15, $delay + $jitter);
}

/** SMTP profile for a message: tenant business mail uses the tenant's active profile when it has one. */
function oxyfitNotifyProfileFor(PDO $db, array $msg, array $smtpRow): ?array {
    if (($msg['category'] ?? '') !== 'operational' && !empty($msg['institutionId'])) {
        try {
            $st = $db->prepare("SELECT * FROM smtp_profiles WHERE institutionId = ? AND status = 'active' ORDER BY isDefault DESC, createdAt DESC LIMIT 1");
            $st->execute([$msg['institutionId']]);
            if ($p = $st->fetch(PDO::FETCH_ASSOC)) return $p;
        } catch (Throwable $e) {}
    }
    return oxyfitSmtpIsReady($smtpRow) ? oxyfitSmtpProfileFromRow($smtpRow) : null;
}

/**
 * Deliver due messages. Lock-protected (safe under overlapping cron runs), claims each row atomically,
 * retries transient failures with bounded exponential backoff and jitter, never retries permanent failures,
 * and stops the batch on connection-level failures so a dead server is not hammered.
 */
function oxyfitNotifyProcessQueue(PDO $db, int $limit = 25): array {
    $stats = ['processed' => 0, 'sent' => 0, 'retrying' => 0, 'failed' => 0, 'expired' => 0, 'smtp' => 'unknown', 'locked' => false];
    $owner = oxyfitAlertLockAcquire($db, 'notify_worker', 300);
    if (!$owner) { $stats['locked'] = true; return $stats; }
    try {
        $now = oxyfitAlertNow();
        $exp = $db->prepare("UPDATE system_notification_queue SET status = 'expired', lastError = 'Expired before delivery.' WHERE status = 'pending' AND expiresAt IS NOT NULL AND expiresAt < ?");
        $exp->execute([$now]);
        $stats['expired'] = $exp->rowCount();
        // A worker that died mid-send leaves rows in 'sending'; return them after 10 minutes (at-least-once delivery).
        $db->prepare("UPDATE system_notification_queue SET status = 'pending', lockedAt = NULL, lockedBy = NULL, lastError = 'Recovered after worker interruption.' WHERE status = 'sending' AND lockedAt < ?")->execute([date('c', time() - 600)]);

        $smtpRow = oxyfitSmtpConfigRow($db);
        $stats['smtp'] = (string)($smtpRow['status'] ?? 'unknown');
        $st = $db->prepare("SELECT * FROM system_notification_queue WHERE status = 'pending' AND (nextRetryAt IS NULL OR nextRetryAt <= ?) ORDER BY priority DESC, createdAt ASC LIMIT " . max(1, min(200, $limit)));
        $st->execute([$now]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $msg) {
            $profile = oxyfitNotifyProfileFor($db, $msg, $smtpRow);
            if (!$profile) continue;
            $claim = $db->prepare("UPDATE system_notification_queue SET status = 'sending', lockedAt = ?, lockedBy = ? WHERE id = ? AND status = 'pending'");
            $claim->execute([oxyfitAlertNow(), $owner, $msg['id']]);
            if ($claim->rowCount() !== 1) continue;
            $stats['processed']++;
            $attempt = (int)$msg['attempts'] + 1;
            $to = array_map('trim', explode(',', (string)$msg['recipient']));
            try {
                sendViaSmtpSocketMessage($profile, $to, (string)$msg['subject'], (string)$msg['htmlBody'], (string)$msg['textBody'], [
                    'cc' => oxyfitAlertDecode($msg['ccJson'], []), 'bcc' => oxyfitAlertDecode($msg['bccJson'], []),
                    'headers' => ['X-OxyFit-Message' => $msg['id'], 'X-OxyFit-Category' => (string)$msg['category']],
                ]);
                $t = oxyfitAlertNow();
                $db->prepare("UPDATE system_notification_queue SET status = 'sent', attempts = ?, sentAt = ?, lastAttemptAt = ?, lastError = NULL, lockedAt = NULL, lockedBy = NULL WHERE id = ?")->execute([$attempt, $t, $t, $msg['id']]);
                oxyfitAlertLogDelivery($db, $msg['id'], $msg['id'], $msg['incidentId'], (string)$msg['recipient'], 'accepted', '250', null);
                if ($msg['incidentId']) $db->prepare("UPDATE system_alert_incidents SET notificationStatus = 'sent' WHERE id = ?")->execute([$msg['incidentId']]);
                if (($profile['id'] ?? '') === 'system_smtp') {
                    if (($smtpRow['status'] ?? '') !== 'healthy') { oxyfitSmtpRecordResult($db, true); $smtpRow = oxyfitSmtpConfigRow($db); }
                }
                oxyfitNotifyAfterDelivery($db, $msg, 'sent', null);
                $stats['sent']++;
            } catch (Throwable $e) {
                $c = oxyfitSmtpClassifyError($e);
                $err = oxyfitAlertRedact($e->getMessage(), 500);
                $t = oxyfitAlertNow();
                $permanent = $c['permanent'] && $c['scope'] === 'message';
                $final = $permanent || $attempt >= (int)$msg['maxAttempts'];
                if ($final) {
                    $db->prepare("UPDATE system_notification_queue SET status = 'failed', attempts = ?, lastAttemptAt = ?, lastError = ?, lockedAt = NULL, lockedBy = NULL WHERE id = ?")->execute([$attempt, $t, $err, $msg['id']]);
                    $stats['failed']++;
                    if ($msg['incidentId']) $db->prepare("UPDATE system_alert_incidents SET notificationStatus = 'failed' WHERE id = ?")->execute([$msg['incidentId']]);
                    oxyfitNotifyAfterDelivery($db, $msg, 'failed', $err);
                } else {
                    $next = date('c', time() + oxyfitNotifyBackoffSeconds((int)($smtpRow['retryBaseSeconds'] ?? 60), $attempt));
                    $db->prepare("UPDATE system_notification_queue SET status = 'pending', attempts = ?, nextRetryAt = ?, lastAttemptAt = ?, lastError = ?, lockedAt = NULL, lockedBy = NULL WHERE id = ?")->execute([$attempt, $next, $t, $err, $msg['id']]);
                    $stats['retrying']++;
                }
                oxyfitAlertLogDelivery($db, $msg['id'], $msg['id'], $msg['incidentId'], (string)$msg['recipient'], $final ? 'failed' : 'deferred', (string)$c['code'], $err);
                if ($final && !$permanent) {
                    oxyfitAlertRecord($db, ['product' => 'core', 'environment' => oxyfitAlertCurrentEnvironment(), 'category' => 'notification', 'module' => 'email', 'component' => 'notification_queue', 'severity' => 'medium',
                        'title' => 'Notification gave up after repeated delivery failures', 'description' => "A message exhausted {$attempt} attempts. Last error: {$err}", 'source' => 'notification_worker', 'fingerprintKey' => 'queue:exhausted']);
                }
                if ($c['scope'] === 'connection' && ($profile['id'] ?? '') === 'system_smtp') {
                    oxyfitSmtpRecordResult($db, false, $err, $c['kind']);
                    break;
                }
            }
        }
    } finally {
        oxyfitAlertLockRelease($db, 'notify_worker', $owner);
    }
    return $stats;
}

/** Hook for message categories that track their own delivery (for example form responses). */
function oxyfitNotifyAfterDelivery(PDO $db, array $msg, string $status, ?string $error): void {
    if (($msg['category'] ?? '') !== 'form_response') return;
    $meta = oxyfitAlertDecode($msg['metaJson'], []);
    if (empty($meta['submissionId'])) return;
    try {
        $db->prepare("INSERT INTO dynamic_form_submission_events (id, submissionId, formId, institutionId, action, actorId, actorName, note, createdAt) VALUES (?, ?, ?, ?, ?, NULL, 'System', ?, ?)")
            ->execute([generateUuid('subev'), $meta['submissionId'], (string)($meta['formId'] ?? ''), (string)($msg['institutionId'] ?? 'inst_default'), $status === 'sent' ? 'notification_sent' : 'notification_failed',
                $status === 'sent' ? 'Response notification accepted by the mail server.' : ('Response notification failed: ' . oxyfitAlertRedact((string)$error, 200)), oxyfitAlertNow()]);
    } catch (Throwable $e) {}
}

function oxyfitNotifyQueueAction(PDO $db, string $id, string $action, array $actor): array {
    $st = $db->prepare("SELECT * FROM system_notification_queue WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new OutOfBoundsException('Message not found.');
    if ($action === 'retry') {
        if (!in_array($row['status'], ['failed', 'expired', 'cancelled'], true)) throw new InvalidArgumentException('Only failed, expired or cancelled messages can be retried.');
        $db->prepare("UPDATE system_notification_queue SET status = 'pending', attempts = 0, nextRetryAt = NULL, expiresAt = ?, lastError = NULL WHERE id = ?")->execute([date('c', time() + 72 * 3600), $id]);
    } elseif ($action === 'cancel') {
        if ($row['status'] !== 'pending') throw new InvalidArgumentException('Only pending messages can be cancelled.');
        $db->prepare("UPDATE system_notification_queue SET status = 'cancelled' WHERE id = ? AND status = 'pending'")->execute([$id]);
    } else {
        throw new InvalidArgumentException('Unknown queue action.');
    }
    oxyfitAlertAudit($db, $actor, 'queue_' . $action, 'notification', $id, "Notification {$id}: {$action}.");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

function oxyfitNotifyQueueStats(PDO $db): array {
    $by = [];
    foreach ($db->query("SELECT status, COUNT(*) c FROM system_notification_queue GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $r) $by[$r['status']] = (int)$r['c'];
    $since = date('c', time() - 86400);
    $d = $db->prepare("SELECT status, COUNT(*) c FROM system_notification_deliveries WHERE attemptedAt >= ? GROUP BY status");
    $d->execute([$since]);
    $last24 = [];
    foreach ($d->fetchAll(PDO::FETCH_ASSOC) as $r) $last24[$r['status']] = (int)$r['c'];
    $oldest = $db->query("SELECT MIN(createdAt) FROM system_notification_queue WHERE status = 'pending'")->fetchColumn();
    $lastSent = $db->query("SELECT MAX(sentAt) FROM system_notification_queue WHERE status = 'sent'")->fetchColumn();
    return ['byStatus' => $by, 'last24h' => $last24, 'oldestPendingAt' => $oldest ?: null, 'lastDeliveredAt' => $lastSent ?: null];
}

// ---------------------------------------------------------------------------
// Heartbeats, health and scheduled processing
// ---------------------------------------------------------------------------

function oxyfitAlertRecordHeartbeat(PDO $db, array $product, string $status, ?int $responseMs, array $details = []): void {
    $status = in_array($status, ['ok', 'degraded', 'down'], true) ? $status : 'ok';
    $now = oxyfitAlertNow();
    $db->prepare("INSERT INTO system_alert_heartbeats (id, productKey, environment, status, responseMs, detailsJson, receivedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([generateUuid('ahb'), $product['productKey'], $product['environment'], $status, $responseMs, oxyfitAlertJson(array_slice($details, 0, 20)), $now, $now]);
    $label = ['ok' => 'healthy', 'degraded' => 'degraded', 'down' => 'critical'][$status];
    $db->prepare("UPDATE system_alert_products SET lastHeartbeatAt = ?, lastStatus = ?, lastResponseMs = ?, detailsJson = ?, updatedAt = ? WHERE id = ?")
        ->execute([$now, $label, $responseMs, oxyfitAlertJson(array_slice($details, 0, 20)), $now, $product['id']]);
    $missed = oxyfitAlertOpenByComponent($db, 'availability', 'heartbeat:' . $product['productKey']);
    foreach ($missed as $inc) {
        if ($inc['environment'] === $product['environment']) oxyfitAlertResolve($db, $inc, null, 'Heartbeats resumed.', 'automatic');
    }
    if ($status === 'down') {
        oxyfitAlertRecord($db, ['product' => $product['productKey'], 'environment' => $product['environment'], 'category' => 'availability', 'component' => 'self_check', 'severity' => $product['environment'] === 'production' ? 'critical' : 'medium',
            'title' => "{$product['name']} reports itself unavailable", 'description' => 'Self-check failures: ' . oxyfitAlertRedact(oxyfitAlertJson($details), 800), 'source' => 'heartbeat', 'fingerprintKey' => 'selfcheck:down']);
    } elseif ($status === 'ok') {
        foreach (oxyfitAlertOpenByComponent($db, 'availability', 'self_check') as $inc) {
            if ($inc['productKey'] === $product['productKey'] && $inc['environment'] === $product['environment']) oxyfitAlertResolve($db, $inc, null, 'Self-check passed.', 'automatic');
        }
    }
}

/** Status for a dashboard card. Never "healthy" without a recent heartbeat. */
function oxyfitAlertProductHealth(PDO $db, array $p): array {
    $open = $db->prepare("SELECT severity, COUNT(*) c FROM system_alert_incidents WHERE productKey = ? AND environment = ? AND status IN ('new','acknowledged','investigating','in_progress') GROUP BY severity");
    $open->execute([$p['productKey'], $p['environment']]);
    $counts = [];
    foreach ($open->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[$r['severity']] = (int)$r['c'];
    $expected = max(60, (int)$p['expectedHeartbeatSeconds']);
    $age = $p['lastHeartbeatAt'] ? time() - strtotime($p['lastHeartbeatAt']) : null;
    if (empty($p['enabled'])) $status = 'unknown';
    elseif ($age === null) $status = 'unknown';
    elseif ($age > $expected * 3) $status = 'offline';
    elseif (!empty($counts['critical'])) $status = 'critical';
    elseif ($age > $expected * 1.5) $status = 'warning';
    elseif ($p['lastStatus'] === 'critical') $status = 'critical';
    elseif ($p['lastStatus'] === 'degraded' || !empty($counts['high'])) $status = 'degraded';
    elseif (!empty($counts['medium'])) $status = 'warning';
    else $status = 'healthy';
    $lastDelivery = $db->prepare("SELECT MAX(q.sentAt) FROM system_notification_queue q JOIN system_alert_incidents i ON i.id = q.incidentId WHERE i.productKey = ? AND i.environment = ?");
    $lastDelivery->execute([$p['productKey'], $p['environment']]);
    return ['key' => $p['productKey'] . ':' . $p['environment'], 'product' => $p['productKey'], 'environment' => $p['environment'], 'name' => $p['name'], 'status' => $status,
        'lastCheckAt' => $p['lastHeartbeatAt'], 'lastHeartbeatAt' => $p['lastHeartbeatAt'], 'heartbeatAgeSeconds' => $age, 'expectedHeartbeatSeconds' => $expected,
        'lastIncidentAt' => $p['lastIncidentAt'], 'openIncidents' => array_sum($counts), 'lastNotificationAt' => $lastDelivery->fetchColumn() ?: null, 'responseMs' => $p['lastResponseMs'] !== null ? (int)$p['lastResponseMs'] : null, 'hasSecret' => !empty($p['secretEnc'])];
}

/** Internal service cards computed from real measurements. Values the application cannot measure are reported as unknown. */
function oxyfitAlertServiceHealth(PDO $db): array {
    $cards = [];
    $policy = oxyfitAlertPolicy($db);
    $openFor = function (string $component) use ($db): array {
        $st = $db->prepare("SELECT COUNT(*) c, MAX(lastSeenAt) m FROM system_alert_incidents WHERE component = ? AND status IN ('new','acknowledged','investigating','in_progress')");
        $st->execute([$component]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $l = $db->prepare("SELECT MAX(lastSeenAt) FROM system_alert_incidents WHERE component = ?");
        $l->execute([$component]);
        return ['open' => (int)$r['c'], 'last' => $l->fetchColumn() ?: null];
    };
    $smtp = oxyfitSmtpConfigRow($db);
    $q = oxyfitNotifyQueueStats($db);
    $o = $openFor('smtp');
    $cards[] = ['key' => 'smtp', 'name' => 'SMTP service', 'status' => match ($smtp['status'] ?? '') { 'healthy' => 'healthy', 'failing' => 'critical', 'disabled' => 'warning', 'configured_untested' => 'unknown', default => 'unknown' },
        'detail' => match ($smtp['status'] ?? '') { 'pending_configuration' => 'Not configured yet. Alerts are recorded here and queued.', 'configured_untested' => 'Configured but not yet verified. Run a connection test.', 'disabled' => 'Sending is disabled; configuration is kept.', 'failing' => 'Delivery is failing. Messages are queued and retried.', default => 'Delivering.' },
        'lastCheckAt' => $smtp['lastVerifiedAt'] ?? null, 'lastHeartbeatAt' => $smtp['lastOkAt'] ?? null, 'lastIncidentAt' => $o['last'], 'openIncidents' => $o['open'], 'lastNotificationAt' => $q['lastDeliveredAt'], 'responseMs' => null];

    $start = microtime(true);
    $dbOk = true;
    try { $db->query('SELECT 1')->fetchColumn(); } catch (Throwable $e) { $dbOk = false; }
    $dbMs = (int)round((microtime(true) - $start) * 1000);
    $o = $openFor('database');
    $cards[] = ['key' => 'database', 'name' => 'Database service', 'status' => !$dbOk ? 'offline' : ($dbMs > (int)$policy['thresholds']['slowDbMs'] ? 'degraded' : ($o['open'] ? 'warning' : 'healthy')),
        'detail' => $db->getAttribute(PDO::ATTR_DRIVER_NAME) . ' responded in ' . $dbMs . ' ms.', 'lastCheckAt' => oxyfitAlertNow(), 'lastHeartbeatAt' => $dbOk ? oxyfitAlertNow() : null, 'lastIncidentAt' => $o['last'], 'openIncidents' => $o['open'], 'lastNotificationAt' => null, 'responseMs' => $dbMs];

    $pendingJobs = 0; $failedJobs = 0;
    try {
        $pendingJobs = (int)$db->query("SELECT COUNT(*) FROM job_queue WHERE status = 'pending'")->fetchColumn();
        $fj = $db->prepare("SELECT COUNT(*) FROM job_queue WHERE status = 'failed' AND createdAt >= ?");
        $fj->execute([date('c', time() - 86400)]);
        $failedJobs = (int)$fj->fetchColumn();
    } catch (Throwable $e) {}
    $pendingMsgs = (int)($q['byStatus']['pending'] ?? 0);
    $o = $openFor('notification_queue');
    $o2 = $openFor('job_queue');
    $cards[] = ['key' => 'queue', 'name' => 'Background jobs and queue', 'status' => ($o['open'] + $o2['open']) ? 'warning' : ($pendingJobs + $pendingMsgs > (int)$policy['thresholds']['queueBacklog'] ? 'degraded' : 'healthy'),
        'detail' => "{$pendingJobs} job(s) pending, {$failedJobs} failed in 24 h; {$pendingMsgs} notification(s) waiting.", 'lastCheckAt' => oxyfitAlertNow(), 'lastHeartbeatAt' => null, 'lastIncidentAt' => $o['last'] ?: $o2['last'], 'openIncidents' => $o['open'] + $o2['open'], 'lastNotificationAt' => $q['lastDeliveredAt'], 'responseMs' => null];

    $cron = null;
    try {
        $st = $db->prepare("SELECT `value` FROM config WHERE `key` = 'cronLastRun'");
        $st->execute();
        $cron = oxyfitAlertDecode($st->fetchColumn() ?: null, null);
    } catch (Throwable $e) {}
    $cronAt = is_array($cron) ? ($cron['at'] ?? null) : null;
    $cronAge = $cronAt ? time() - strtotime($cronAt) : null;
    $stale = (int)$policy['thresholds']['cronStaleMinutes'] * 60;
    $o = $openFor('cron');
    $cards[] = ['key' => 'cron', 'name' => 'Scheduled tasks (cron)', 'status' => $cronAge === null ? 'unknown' : ($cronAge > $stale ? 'offline' : ($cronAge > $stale / 2 ? 'warning' : 'healthy')),
        'detail' => $cronAge === null ? 'Cron has never reported. Schedule api/cron.php every minute.' : 'Last run ' . (int)round($cronAge / 60) . ' minute(s) ago.', 'lastCheckAt' => oxyfitAlertNow(), 'lastHeartbeatAt' => $cronAt, 'lastIncidentAt' => $o['last'], 'openIncidents' => $o['open'], 'lastNotificationAt' => null, 'responseMs' => null];

    $disk = function_exists('oxyfitDiskState') ? oxyfitDiskState(dirname(__DIR__, 2)) : null;
    $uploads = dirname(__DIR__, 2) . '/uploads';
    $writable = is_dir($uploads) && is_writable($uploads);
    $usedPct = null;
    $total = @disk_total_space(dirname(__DIR__, 2)); $free = @disk_free_space(dirname(__DIR__, 2));
    if ($total && $free !== false) $usedPct = (int)round(100 - ($free / $total * 100));
    $o = $openFor('storage');
    $cards[] = ['key' => 'storage', 'name' => 'File storage and uploads', 'status' => !$writable ? 'critical' : ($usedPct === null ? 'unknown' : ($usedPct >= (int)$policy['thresholds']['diskCriticalPercent'] ? 'critical' : ($usedPct >= (int)$policy['thresholds']['diskWarnPercent'] ? 'warning' : 'healthy'))),
        'detail' => ($writable ? 'Uploads folder writable. ' : 'Uploads folder is not writable. ') . ($usedPct !== null ? "Disk {$usedPct}% used." : 'Disk usage unavailable.'), 'lastCheckAt' => oxyfitAlertNow(), 'lastHeartbeatAt' => null, 'lastIncidentAt' => $o['last'], 'openIncidents' => $o['open'], 'lastNotificationAt' => null, 'responseMs' => null, 'diskUsedPercent' => $usedPct, 'diskState' => $disk['state'] ?? null];
    return $cards;
}

function oxyfitAlertCheck(PDO $db, bool $failing, array $event): void {
    if ($failing) { oxyfitAlertRecord($db, $event); return; }
    $ev = oxyfitAlertNormaliseEvent($event);
    $fp = oxyfitAlertFingerprint($ev);
    $st = $db->prepare("SELECT * FROM system_alert_incidents WHERE fingerprint = ? AND status IN ('new','acknowledged','investigating','in_progress','suppressed')");
    $st->execute([$fp]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $inc) oxyfitAlertResolve($db, $inc, null, 'Condition cleared on the latest check.', 'automatic');
}

/** Detect missed heartbeats for every enabled product that has reported at least once or has a secret. */
function oxyfitAlertDetectMissedHeartbeats(PDO $db): int {
    $n = 0;
    foreach ($db->query("SELECT * FROM system_alert_products WHERE enabled = 1")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        if ($p['productKey'] === 'core' && $p['environment'] === oxyfitAlertCurrentEnvironment()) continue;
        if (empty($p['lastHeartbeatAt']) && empty($p['secretEnc'])) continue;
        $ref = $p['lastHeartbeatAt'] ?: $p['updatedAt'];
        $age = time() - strtotime((string)$ref);
        if ($age <= max(60, (int)$p['expectedHeartbeatSeconds']) * 2) continue;
        $db->prepare("UPDATE system_alert_products SET lastStatus = 'offline' WHERE id = ?")->execute([$p['id']]);
        oxyfitAlertRecord($db, ['product' => $p['productKey'], 'environment' => $p['environment'], 'category' => 'availability', 'component' => 'heartbeat:' . $p['productKey'],
            'severity' => $p['environment'] === 'production' ? ($p['productKey'] === 'core' ? 'critical' : 'high') : 'medium',
            'title' => "{$p['name']} heartbeat missed", 'description' => $p['lastHeartbeatAt'] ? 'No heartbeat for ' . (int)round($age / 60) . ' minute(s); expected every ' . (int)round($p['expectedHeartbeatSeconds'] / 60) . ' minute(s).' : 'A signing secret was issued but the product has never reported.',
            'source' => 'heartbeat_monitor', 'fingerprintKey' => 'heartbeat:missed']);
        $n++;
    }
    return $n;
}

function oxyfitAlertEscalate(PDO $db): int {
    $policy = oxyfitAlertPolicy($db);
    if (empty($policy['escalation']['enabled'])) return 0;
    $n = 0;
    $st = $db->query("SELECT * FROM system_alert_incidents WHERE status = 'new' AND notifiedAt IS NOT NULL AND severity IN ('critical','high','medium')");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $inc) {
        $after = (int)($policy['severities'][$inc['severity']]['escalateAfterMinutes'] ?? 0) * 60;
        if ($after <= 0 || (int)$inc['escalationLevel'] >= (int)$policy['escalation']['maxLevels']) continue;
        $since = strtotime((string)($inc['escalatedAt'] ?: $inc['notifiedAt']));
        if ($since > time() - $after) continue;
        $now = oxyfitAlertNow();
        $db->prepare("UPDATE system_alert_incidents SET escalationLevel = escalationLevel + 1, escalatedAt = ?, updatedAt = ? WHERE id = ? AND escalationLevel = ?")->execute([$now, $now, $inc['id'], (int)$inc['escalationLevel']]);
        $inc = oxyfitAlertIncident($db, $inc['id']);
        oxyfitAlertEvent($db, $inc['id'], 'escalated', 'Not acknowledged within ' . (int)($after / 60) . ' minute(s); escalated to level ' . $inc['escalationLevel'] . '.', [], null, $inc);
        oxyfitAlertMaybeNotify($db, $inc, 'escalation');
        $n++;
    }
    return $n;
}

function oxyfitAlertInternalChecks(PDO $db): void {
    $policy = oxyfitAlertPolicy($db);
    $env = oxyfitAlertCurrentEnvironment();
    $core = oxyfitAlertProductRow($db, 'core', $env);
    if ($core) oxyfitAlertRecordHeartbeat($db, $core, 'ok', null, ['source' => 'cron']);
    foreach (oxyfitAlertServiceHealth($db) as $card) {
        if ($card['key'] === 'storage') {
            oxyfitAlertCheck($db, $card['status'] === 'critical', ['product' => 'core', 'environment' => $env, 'category' => 'infrastructure', 'component' => 'storage', 'severity' => 'high', 'title' => 'Storage capacity or uploads folder critical', 'description' => $card['detail'], 'source' => 'scheduled_check', 'fingerprintKey' => 'storage:critical']);
            oxyfitAlertCheck($db, $card['status'] === 'warning', ['product' => 'core', 'environment' => $env, 'category' => 'infrastructure', 'component' => 'storage', 'severity' => 'low', 'title' => 'Storage threshold warning', 'description' => $card['detail'], 'source' => 'scheduled_check', 'fingerprintKey' => 'storage:warning']);
        }
        if ($card['key'] === 'database') {
            oxyfitAlertCheck($db, $card['status'] === 'degraded', ['product' => 'core', 'environment' => $env, 'category' => 'database', 'component' => 'database', 'severity' => 'medium', 'title' => 'Database responding slowly', 'description' => $card['detail'], 'source' => 'scheduled_check', 'fingerprintKey' => 'db:slow']);
        }
    }
    $q = oxyfitNotifyQueueStats($db);
    $smtp = oxyfitSmtpConfigRow($db);
    $delayed = $q['oldestPendingAt'] && oxyfitSmtpIsReady($smtp) && strtotime($q['oldestPendingAt']) < time() - (int)$policy['thresholds']['notificationDelayMinutes'] * 60;
    oxyfitAlertCheck($db, (bool)$delayed, ['product' => 'core', 'environment' => $env, 'category' => 'notification', 'component' => 'notification_queue', 'severity' => 'medium', 'title' => 'Notification processing delayed', 'description' => 'The oldest queued notification has waited longer than ' . $policy['thresholds']['notificationDelayMinutes'] . ' minutes.', 'source' => 'scheduled_check', 'fingerprintKey' => 'queue:delayed']);
    $missing = !oxyfitSmtpIsReady($smtp) && empty($smtp['sendingDisabled']) && (int)$db->query("SELECT COUNT(*) FROM system_notification_queue WHERE status = 'pending'")->fetchColumn() > 0;
    oxyfitAlertCheck($db, $missing, ['product' => 'core', 'environment' => $env, 'category' => 'notification', 'component' => 'smtp', 'severity' => 'low', 'title' => 'SMTP configuration missing', 'description' => 'Alerts are being recorded and queued, but SMTP is not configured. Configure it in ROOT > Notifications & Alerts.', 'source' => 'scheduled_check', 'fingerprintKey' => 'smtp:missing']);
    try {
        $fj = $db->prepare("SELECT COUNT(*) FROM job_queue WHERE status = 'failed' AND createdAt >= ?");
        $fj->execute([date('c', time() - 3600)]);
        $failed = (int)$fj->fetchColumn();
        oxyfitAlertCheck($db, $failed >= 5, ['product' => 'core', 'environment' => $env, 'category' => 'module', 'component' => 'job_queue', 'severity' => 'medium', 'title' => 'Background jobs failing', 'description' => "{$failed} background job(s) failed in the last hour.", 'source' => 'scheduled_check', 'fingerprintKey' => 'jobs:failing']);
    } catch (Throwable $e) {}
    if (function_exists('oxyfitTlsCheck') && getenv('OXYFIT_HEALTH_TLS_HOST') && (int)oxyfitAlertGetSetting($db, 'tlsCheckAt', 0) < time() - 3600) {
        oxyfitAlertSetSetting($db, 'tlsCheckAt', time());
        try {
            $tls = oxyfitTlsCheck();
            $days = isset($tls[1]['daysLeft']) ? (int)$tls[1]['daysLeft'] : null;
            if ($days !== null) {
                oxyfitAlertCheck($db, $days <= (int)$policy['thresholds']['tlsWarnDays'], ['product' => 'core', 'environment' => $env, 'category' => 'infrastructure', 'component' => 'tls', 'severity' => $days <= 3 ? 'critical' : 'medium', 'title' => 'TLS certificate expiring soon', 'description' => "The certificate expires in {$days} day(s).", 'source' => 'scheduled_check', 'fingerprintKey' => 'tls:expiry']);
            }
        } catch (Throwable $e) {}
    }
}

/** Cron staleness can only be seen from outside cron; checked on ingestion and on the ROOT dashboard. */
function oxyfitAlertWatchdog(PDO $db): void {
    $last = (int)oxyfitAlertGetSetting($db, 'watchdogAt', 0);
    if ($last > time() - 60) return;
    oxyfitAlertSetSetting($db, 'watchdogAt', time());
    $policy = oxyfitAlertPolicy($db);
    try {
        $st = $db->prepare("SELECT `value` FROM config WHERE `key` = 'cronLastRun'");
        $st->execute();
        $cron = oxyfitAlertDecode($st->fetchColumn() ?: null, null);
        $at = is_array($cron) ? ($cron['at'] ?? null) : null;
        if (!$at) return;
        $stale = time() - strtotime($at) > (int)$policy['thresholds']['cronStaleMinutes'] * 60;
        oxyfitAlertCheck($db, $stale, ['product' => 'core', 'environment' => oxyfitAlertCurrentEnvironment(), 'category' => 'infrastructure', 'component' => 'cron', 'severity' => 'high', 'title' => 'Scheduled tasks (cron) stopped', 'description' => 'Cron last ran at ' . $at . '. Queued notifications, escalations and heartbeat checks are paused until it runs again.', 'source' => 'watchdog', 'fingerprintKey' => 'cron:stale']);
    } catch (Throwable $e) {}
}

function oxyfitAlertDigests(PDO $db): array {
    $policy = oxyfitAlertPolicy($db);
    $out = [];
    $make = function (string $kind, int $sinceTs, string $key) use ($db): ?string {
        $st = $db->prepare("SELECT severity, status, COUNT(*) c FROM system_alert_incidents WHERE lastSeenAt >= ? GROUP BY severity, status");
        $st->execute([date('c', $sinceTs)]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $low = $db->prepare("SELECT id, title, productKey, environment, severity, occurrenceCount, status FROM system_alert_incidents WHERE lastSeenAt >= ? ORDER BY CASE severity WHEN 'critical' THEN 5 WHEN 'high' THEN 4 WHEN 'medium' THEN 3 WHEN 'low' THEN 2 ELSE 1 END DESC, lastSeenAt DESC LIMIT 25");
        $low->execute([date('c', $sinceTs)]);
        $q = oxyfitNotifyQueueStats($db);
        $recipients = oxyfitAlertResolveRecipients($db, ['category' => 'infrastructure']);
        if (!$recipients['to']) return null;
        $msg = oxyfitAlertRenderTemplate($db, $kind === 'daily' ? 'daily_summary' : 'weekly_summary', ['period' => $kind === 'daily' ? 'last 24 hours' : 'last 7 days', 'summaryRows' => $rows, 'incidents' => $low->fetchAll(PDO::FETCH_ASSOC), 'queue' => $q, 'actionUrl' => rtrim(oxyfitAppBaseUrlForLinks($db), '/') . '/#admin-settings/alerts']);
        return oxyfitNotifyEnqueue($db, ['templateKey' => $kind === 'daily' ? 'daily_summary' : 'weekly_summary', 'category' => 'operational', 'to' => $recipients['to'], 'cc' => $recipients['cc'], 'bcc' => $recipients['bcc'], 'subject' => $msg['subject'], 'html' => $msg['html'], 'text' => $msg['text'], 'dedupeKey' => $key, 'priority' => 1]);
    };
    if (empty($policy['environments'][oxyfitAlertCurrentEnvironment()])) return $out;
    if (!empty($policy['dailyDigest']['enabled']) && (int)date('G') >= (int)$policy['dailyDigest']['hour']) {
        $out['daily'] = $make('daily', time() - 86400, 'digest:daily:' . date('Y-m-d'));
    }
    if (!empty($policy['weeklySummary']['enabled']) && (int)date('N') === (int)$policy['weeklySummary']['weekday'] && (int)date('G') >= (int)$policy['weeklySummary']['hour']) {
        $out['weekly'] = $make('weekly', time() - 7 * 86400, 'digest:weekly:' . date('o-\WW'));
    }
    return $out;
}

function oxyfitAlertRetention(PDO $db): void {
    $smtp = oxyfitSmtpConfigRow($db);
    $days = max(1, (int)($smtp['queueRetentionDays'] ?? 14));
    $cut = date('c', time() - $days * 86400);
    try {
        $db->prepare("DELETE FROM system_notification_queue WHERE status IN ('sent','failed','expired','cancelled') AND createdAt < ?")->execute([$cut]);
        $db->prepare("DELETE FROM system_notification_deliveries WHERE attemptedAt < ?")->execute([date('c', time() - 90 * 86400)]);
        $db->prepare("DELETE FROM system_alert_heartbeats WHERE receivedAt < ?")->execute([date('c', time() - 14 * 86400)]);
        $db->prepare("DELETE FROM system_alert_ingest_nonces WHERE expiresAt < ?")->execute([oxyfitAlertNow()]);
    } catch (Throwable $e) { error_log('[Alerting Retention] ' . $e->getMessage()); }
}

/** One scheduled tick (called from api/cron.php every minute). Lock-protected and idempotent. */
function oxyfitAlertRunScheduled(PDO $db): array {
    $owner = oxyfitAlertLockAcquire($db, 'alert_scheduler', 240);
    if (!$owner) return ['locked' => true];
    $out = [];
    try {
        $steps = [
            'spool' => fn() => function_exists('oxyfitAlertImportSpool') ? oxyfitAlertImportSpool($db) : 0,
            'heartbeats' => fn() => oxyfitAlertDetectMissedHeartbeats($db),
            'checks' => fn() => oxyfitAlertInternalChecks($db),
            'escalations' => fn() => oxyfitAlertEscalate($db),
            'digests' => fn() => oxyfitAlertDigests($db),
            'queue' => fn() => oxyfitNotifyProcessQueue($db, 50),
            'retention' => fn() => oxyfitAlertRetention($db),
        ];
        foreach ($steps as $name => $fn) {
            try { $out[$name] = $fn(); } catch (Throwable $e) { $out[$name] = 'error'; error_log("[Alerting Scheduler {$name}] " . $e->getMessage()); }
        }
        oxyfitAlertSetSetting($db, 'schedulerLastRun', ['at' => oxyfitAlertNow(), 'queue' => $out['queue'] ?? null]);
    } finally {
        oxyfitAlertLockRelease($db, 'alert_scheduler', $owner);
    }
    return $out;
}
