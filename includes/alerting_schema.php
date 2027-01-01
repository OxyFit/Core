<?php
/**
 * Centralized SMTP, alerting, incident monitoring and notification schema.
 *
 * Additive, idempotent and portable across SQLite, MySQL and MariaDB. No existing
 * table or record is dropped or rewritten. Invoked from oxyfitEnterpriseMigrate()
 * (and therefore from the standard migration runner and deployment baseline).
 */

function oxyfitAlertingTableDdl(string $driver): array {
    $mysql = $driver === 'mysql';
    $pk = $mysql ? 'VARCHAR(80) NOT NULL PRIMARY KEY' : 'TEXT PRIMARY KEY';
    $v = static function (int $len = 80) use ($mysql): string {
        return $mysql ? "VARCHAR({$len})" : 'TEXT';
    };
    $txt = $mysql ? 'LONGTEXT' : 'TEXT';
    $int = $mysql ? 'INT' : 'INTEGER';
    $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

    $t = [];

    $t['system_smtp_config'] = "CREATE TABLE IF NOT EXISTS system_smtp_config (
        id {$pk}, host {$v(255)} NOT NULL DEFAULT 'mail.oxyfit.org', port {$int} NOT NULL DEFAULT 465,
        encryption {$v(20)} NOT NULL DEFAULT 'ssl', authEnabled {$int} NOT NULL DEFAULT 1,
        username {$v(255)} NULL, passwordEnc {$txt} NULL, fromName {$v(160)} NULL,
        fromEmail {$v(255)} NULL, replyTo {$v(255)} NULL, timeoutSeconds {$int} NOT NULL DEFAULT 12,
        maxAttempts {$int} NOT NULL DEFAULT 5, retryBaseSeconds {$int} NOT NULL DEFAULT 60,
        queueRetentionDays {$int} NOT NULL DEFAULT 14, sendingDisabled {$int} NOT NULL DEFAULT 0,
        status {$v(40)} NOT NULL DEFAULT 'pending_configuration', lastOkAt {$v(40)} NULL,
        lastFailAt {$v(40)} NULL, lastError {$txt} NULL, lastVerifiedAt {$v(40)} NULL,
        senderVerifiedAt {$v(40)} NULL, updatedAt {$v(40)} NULL, updatedBy {$v(160)} NULL
    ){$suffix}";

    $t['system_notification_recipients'] = "CREATE TABLE IF NOT EXISTS system_notification_recipients (
        id {$pk}, email {$v(255)} NOT NULL, name {$v(160)} NULL,
        recipientType {$v(20)} NOT NULL DEFAULT 'TO', scope {$v(40)} NOT NULL DEFAULT 'global',
        scopeValue {$v(160)} NULL, groupName {$v(120)} NULL, enabled {$int} NOT NULL DEFAULT 1,
        verifiedAt {$v(40)} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL,
        createdBy {$v(160)} NULL
    ){$suffix}";

    $t['system_notification_settings'] = "CREATE TABLE IF NOT EXISTS system_notification_settings (
        id {$pk}, settingKey {$v(120)} NOT NULL, valueJson {$txt} NULL,
        updatedAt {$v(40)} NULL, updatedBy {$v(160)} NULL
    ){$suffix}";

    $t['system_alert_products'] = "CREATE TABLE IF NOT EXISTS system_alert_products (
        id {$pk}, productKey {$v(60)} NOT NULL, name {$v(160)} NOT NULL,
        environment {$v(30)} NOT NULL DEFAULT 'production', secretEnc {$txt} NULL,
        enabled {$int} NOT NULL DEFAULT 1, expectedHeartbeatSeconds {$int} NOT NULL DEFAULT 300,
        lastHeartbeatAt {$v(40)} NULL, lastStatus {$v(30)} NOT NULL DEFAULT 'unknown',
        lastResponseMs {$int} NULL, lastIncidentAt {$v(40)} NULL, healthEndpoint {$v(255)} NULL,
        detailsJson {$txt} NULL, createdAt {$v(40)} NULL, updatedAt {$v(40)} NULL, updatedBy {$v(160)} NULL
    ){$suffix}";

    $t['system_alert_heartbeats'] = "CREATE TABLE IF NOT EXISTS system_alert_heartbeats (
        id {$pk}, productKey {$v(60)} NOT NULL, environment {$v(30)} NOT NULL,
        status {$v(30)} NOT NULL DEFAULT 'ok', responseMs {$int} NULL,
        detailsJson {$txt} NULL, receivedAt {$v(40)} NULL, createdAt {$v(40)} NULL
    ){$suffix}";

    $t['system_alert_incidents'] = "CREATE TABLE IF NOT EXISTS system_alert_incidents (
        id {$pk}, fingerprint {$v(190)} NOT NULL, productKey {$v(60)} NOT NULL,
        environment {$v(30)} NOT NULL DEFAULT 'production', module {$v(120)} NULL,
        component {$v(160)} NULL, severity {$v(20)} NOT NULL DEFAULT 'medium',
        category {$v(60)} NOT NULL DEFAULT 'application', title {$v(255)} NOT NULL,
        description {$txt} NULL, firstSeenAt {$v(40)} NULL, lastSeenAt {$v(40)} NULL,
        occurrenceCount {$int} NOT NULL DEFAULT 1, detectionSource {$v(120)} NULL,
        errorRef {$v(190)} NULL, logRefsJson {$txt} NULL, assignedTo {$v(160)} NULL,
        status {$v(30)} NOT NULL DEFAULT 'new', resolutionDetails {$txt} NULL,
        relatedIncidentId {$v(80)} NULL, notificationStatus {$v(30)} NOT NULL DEFAULT 'pending',
        notifiedAt {$v(40)} NULL, lastNotifiedAt {$v(40)} NULL, escalatedAt {$v(40)} NULL,
        acknowledgedAt {$v(40)} NULL, resolvedAt {$v(40)} NULL, closedAt {$v(40)} NULL,
        suppressedUntil {$v(40)} NULL, cooldownUntil {$v(40)} NULL, createdAt {$v(40)} NULL,
        updatedAt {$v(40)} NULL
    ){$suffix}";

    $t['system_alert_events'] = "CREATE TABLE IF NOT EXISTS system_alert_events (
        id {$pk}, incidentId {$v(80)} NULL, productKey {$v(60)} NULL,
        environment {$v(30)} NULL, eventType {$v(50)} NOT NULL,
        severity {$v(20)} NULL, message {$txt} NULL, payloadJson {$txt} NULL,
        actor {$v(160)} NULL, createdAt {$v(40)} NULL
    ){$suffix}";

    $t['system_alert_rules'] = "CREATE TABLE IF NOT EXISTS system_alert_rules (
        id {$pk}, ruleKey {$v(100)} NOT NULL, name {$v(160)} NOT NULL,
        category {$v(60)} NULL, severity {$v(20)} NOT NULL DEFAULT 'medium',
        enabled {$int} NOT NULL DEFAULT 1, thresholdCount {$int} NOT NULL DEFAULT 1,
        windowSeconds {$int} NOT NULL DEFAULT 300, cooldownSeconds {$int} NOT NULL DEFAULT 900,
        escalateAfterSeconds {$int} NOT NULL DEFAULT 1800, productKey {$v(60)} NULL,
        environment {$v(30)} NULL, configJson {$txt} NULL, updatedAt {$v(40)} NULL,
        updatedBy {$v(160)} NULL
    ){$suffix}";

    $t['system_notification_templates'] = "CREATE TABLE IF NOT EXISTS system_notification_templates (
        id {$pk}, templateKey {$v(100)} NOT NULL, name {$v(160)} NOT NULL,
        subject {$v(255)} NOT NULL, htmlBody {$txt} NULL, textBody {$txt} NULL,
        enabled {$int} NOT NULL DEFAULT 1, updatedAt {$v(40)} NULL, updatedBy {$v(160)} NULL
    ){$suffix}";

    $t['system_notification_queue'] = "CREATE TABLE IF NOT EXISTS system_notification_queue (
        id {$pk}, incidentId {$v(80)} NULL, templateKey {$v(100)} NULL,
        category {$v(40)} NOT NULL DEFAULT 'operational', recipient {$v(255)} NOT NULL,
        recipientType {$v(20)} NOT NULL DEFAULT 'TO', recipientName {$v(160)} NULL,
        ccJson {$txt} NULL, bccJson {$txt} NULL, subject {$v(255)} NOT NULL DEFAULT '',
        htmlBody {$txt} NULL, textBody {$txt} NULL, status {$v(30)} NOT NULL DEFAULT 'pending',
        attempts {$int} NOT NULL DEFAULT 0, maxAttempts {$int} NOT NULL DEFAULT 5,
        nextRetryAt {$v(40)} NULL, lastError {$txt} NULL, lockedAt {$v(40)} NULL,
        lockedBy {$v(80)} NULL, dedupeKey {$v(190)} NULL, expiresAt {$v(40)} NULL,
        createdAt {$v(40)} NULL, lastAttemptAt {$v(40)} NULL, sentAt {$v(40)} NULL,
        metaJson {$txt} NULL
    ){$suffix}";

    $t['system_notification_deliveries'] = "CREATE TABLE IF NOT EXISTS system_notification_deliveries (
        id {$pk}, messageId {$v(80)} NULL, queueId {$v(80)} NULL,
        incidentId {$v(80)} NULL, recipient {$v(255)} NULL, status {$v(30)} NOT NULL,
        smtpCode {$v(40)} NULL, error {$txt} NULL, attemptedAt {$v(40)} NULL,
        deliveredAt {$v(40)} NULL, metaJson {$txt} NULL
    ){$suffix}";

    $t['system_notification_preferences'] = "CREATE TABLE IF NOT EXISTS system_notification_preferences (
        id {$pk}, prefKey {$v(120)} NOT NULL, valueJson {$txt} NULL,
        updatedAt {$v(40)} NULL, updatedBy {$v(160)} NULL
    ){$suffix}";

    $t['system_notification_audit_logs'] = "CREATE TABLE IF NOT EXISTS system_notification_audit_logs (
        id {$pk}, actorId {$v(80)} NULL, actorName {$v(160)} NULL,
        action {$v(80)} NOT NULL, targetType {$v(60)} NULL, targetId {$v(80)} NULL,
        summary {$txt} NULL, detailsJson {$txt} NULL, ipAddress {$v(80)} NULL,
        createdAt {$v(40)} NULL
    ){$suffix}";

    $t['system_alert_ingest_nonces'] = "CREATE TABLE IF NOT EXISTS system_alert_ingest_nonces (
        id {$pk}, productKey {$v(60)} NOT NULL, environment {$v(30)} NOT NULL,
        nonce {$v(160)} NOT NULL, requestTimestamp {$int} NULL, expiresAt {$v(40)} NULL,
        createdAt {$v(40)} NULL
    ){$suffix}";

    $t['system_alert_locks'] = "CREATE TABLE IF NOT EXISTS system_alert_locks (
        lockKey {$pk}, owner {$v(80)} NULL, acquiredAt {$v(40)} NULL,
        expiresAt {$v(40)} NULL
    ){$suffix}";

    $t['form_notification_settings'] = "CREATE TABLE IF NOT EXISTS form_notification_settings (
        id {$pk}, formId {$v(80)} NOT NULL, institutionId {$v(80)} NOT NULL DEFAULT 'inst_default',
        enabled {$int} NOT NULL DEFAULT 1, recipientToJson {$txt} NULL,
        recipientCcJson {$txt} NULL, recipientBccJson {$txt} NULL,
        useGlobalRecipients {$int} NOT NULL DEFAULT 0, attachLinks {$int} NOT NULL DEFAULT 1,
        notifyRespondent {$int} NOT NULL DEFAULT 1, updatedBy {$v(160)} NULL,
        updatedAt {$v(40)} NULL, createdAt {$v(40)} NULL
    ){$suffix}";

    return $t;
}

function oxyfitAlertingIndexes(string $driver): array {
    return [
        'idx_sys_rcpt_scope' => ['system_notification_recipients', ['scope', 'scopeValue', 'enabled']],
        'idx_sys_rcpt_email' => ['system_notification_recipients', ['email']],
        'idx_sys_products_key' => ['system_alert_products', ['productKey', 'environment'], true],
        'idx_sys_hb_product' => ['system_alert_heartbeats', ['productKey', 'environment', 'receivedAt']],
        'idx_sys_inc_fingerprint' => ['system_alert_incidents', ['fingerprint', 'productKey', 'environment', 'status']],
        'idx_sys_inc_status' => ['system_alert_incidents', ['status', 'severity', 'lastSeenAt']],
        'idx_sys_inc_product' => ['system_alert_incidents', ['productKey', 'environment', 'lastSeenAt']],
        'idx_sys_events_incident' => ['system_alert_events', ['incidentId', 'createdAt']],
        'idx_sys_rules_key' => ['system_alert_rules', ['ruleKey'], true],
        'idx_sys_templates_key' => ['system_notification_templates', ['templateKey'], true],
        'idx_sys_queue_status' => ['system_notification_queue', ['status', 'nextRetryAt']],
        'idx_sys_queue_incident' => ['system_notification_queue', ['incidentId', 'createdAt']],
        'idx_sys_queue_category' => ['system_notification_queue', ['category', 'createdAt']],
        'idx_sys_queue_dedupe' => ['system_notification_queue', ['dedupeKey'], true],
        'idx_sys_deliveries_message' => ['system_notification_deliveries', ['messageId', 'attemptedAt']],
        'idx_sys_deliveries_incident' => ['system_notification_deliveries', ['incidentId', 'attemptedAt']],
        'idx_sys_prefs_key' => ['system_notification_preferences', ['prefKey'], true],
        'idx_sys_settings_key' => ['system_notification_settings', ['settingKey'], true],
        'idx_sys_audit_created' => ['system_notification_audit_logs', ['createdAt', 'action']],
        'idx_sys_nonces_expiry' => ['system_alert_ingest_nonces', ['expiresAt']],
        'idx_sys_nonces_unique' => ['system_alert_ingest_nonces', ['productKey', 'environment', 'nonce'], true],
        'idx_sys_inc_created' => ['system_alert_incidents', ['createdAt']],
        'idx_form_notif_form' => ['form_notification_settings', ['formId'], true],
    ];
}

function oxyfitAlertingEnsureColumns(PDO $pdo, string $driver): void {
    $mysql = $driver === 'mysql';
    $columns = [
        ['dynamic_forms', 'notifyEmail', $mysql ? 'VARCHAR(255) NULL' : 'TEXT NULL'],
        ['system_alert_incidents', 'institutionId', $mysql ? 'VARCHAR(80) NULL' : 'TEXT NULL'],
        ['system_alert_incidents', 'windowStartedAt', $mysql ? 'VARCHAR(40) NULL' : 'TEXT NULL'],
        ['system_alert_incidents', 'windowCount', $mysql ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
        ['system_alert_incidents', 'escalationLevel', $mysql ? 'INT NOT NULL DEFAULT 0' : 'INTEGER NOT NULL DEFAULT 0'],
        ['system_alert_incidents', 'ruleKey', $mysql ? 'VARCHAR(100) NULL' : 'TEXT NULL'],
        ['system_notification_queue', 'priority', $mysql ? 'INT NOT NULL DEFAULT 3' : 'INTEGER NOT NULL DEFAULT 3'],
        ['system_notification_queue', 'institutionId', $mysql ? 'VARCHAR(80) NULL' : 'TEXT NULL'],
    ];
    foreach ($columns as [$table, $column, $type]) {
        try {
            if ($mysql) {
                $cols = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
                if (in_array($column, $cols, true)) continue;
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$type}");
            } else {
                $cols = array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
                if (in_array($column, $cols, true)) continue;
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$type}");
            }
        } catch (Throwable $e) {
            error_log("[Alerting Column {$table}.{$column}] " . $e->getMessage());
        }
    }
}

function oxyfitAlertingMigrate(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    foreach (oxyfitAlertingTableDdl($driver) as $ddl) {
        try {
            $pdo->exec($ddl);
        } catch (Throwable $e) {
            error_log('[Alerting Schema] ' . $e->getMessage());
        }
    }
    oxyfitAlertingEnsureColumns($pdo, $driver);
    foreach (oxyfitAlertingIndexes($driver) as $name => $spec) {
        [$table, $cols] = [$spec[0], $spec[1]];
        $unique = !empty($spec[2]);
        try {
            if ($driver === 'mysql') {
                $existing = array_column($pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
                if (in_array($name, $existing, true)) continue;
                $colSql = '`' . implode('`, `', $cols) . '`';
                $pdo->exec("ALTER TABLE `{$table}` ADD " . ($unique ? 'UNIQUE ' : '') . "INDEX `{$name}` ({$colSql})");
            } else {
                $colSql = implode(', ', $cols);
                $pdo->exec("CREATE " . ($unique ? 'UNIQUE ' : '') . "INDEX IF NOT EXISTS {$name} ON {$table} ({$colSql})");
            }
        } catch (Throwable $e) {
            if (!preg_match('/already exists|duplicate key name/i', $e->getMessage())) {
                error_log("[Alerting Index {$name}] " . $e->getMessage());
            }
        }
    }
    if (is_file(__DIR__ . '/services/alerting.php')) {
        require_once __DIR__ . '/services/alerting.php';
        if (function_exists('oxyfitAlertingSeedDefaults')) {
            oxyfitAlertingSeedDefaults($pdo);
        }
    }
}
