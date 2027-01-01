<?php
/**
 * Email templates for platform alerts and form notifications: one branded, responsive layout with a
 * plain-text alternative. ROOT can override each template's subject and introduction; overrides are
 * plain text with {{variables}} and are escaped on render, so a template edit cannot inject HTML.
 */

const OXYFIT_BRAND_PRIMARY = '#DA092D';
const OXYFIT_BRAND_SECONDARY = '#0F172B';

function oxyfitAlertTemplateDefaults(): array {
    $inc = '[{{severityLabel}}] {{productName}} ({{environment}}): {{title}} · {{incidentId}}';
    $t = static fn(string $name, string $subject, string $heading, string $intro, string $group = 'operational') => compact('name', 'subject', 'heading', 'intro', 'group');
    return [
        'critical_incident' => $t('Critical system incident', $inc, 'Critical incident', 'A critical incident needs immediate attention.'),
        'high_incident' => $t('High-severity system incident', $inc, 'High-severity incident', 'A high-severity incident was detected.'),
        'medium_incident' => $t('Medium-severity system incident', $inc, 'Incident confirmed', 'A medium-severity incident has repeated and was confirmed.'),
        'low_digest' => $t('Low-severity incident digest', 'Low-severity incidents · {{period}}', 'Low-severity incidents', 'These low-severity incidents were recorded. No immediate action is required.'),
        'application_unavailable' => $t('Application unavailable', '[{{severityLabel}}] {{productName}} unavailable ({{environment}}) · {{incidentId}}', 'Application unavailable', '{{productName}} reported that it is unavailable.'),
        'application_recovered' => $t('Application recovered', '[Recovered] {{productName}} ({{environment}}): {{title}} · {{incidentId}}', 'Recovered', 'The incident below has been resolved.'),
        'database_unavailable' => $t('Database unavailable', '[{{severityLabel}}] Database unavailable on {{productName}} ({{environment}}) · {{incidentId}}', 'Database unavailable', 'The application could not reach its database.'),
        'database_recovered' => $t('Database recovered', '[Recovered] Database on {{productName}} ({{environment}}) · {{incidentId}}', 'Database recovered', 'The database is reachable again.'),
        'smtp_delivery_failure' => $t('SMTP delivery failure', '[{{severityLabel}}] SMTP delivery {{smtpState}} ({{environment}}) · {{incidentId}}', 'SMTP delivery', 'Alert email delivery was interrupted. Notifications were queued and retried.'),
        'queue_processing_failure' => $t('Queue processing failure', $inc, 'Queue processing failure', 'Notification or job queue processing is failing or delayed.'),
        'background_job_failure' => $t('Background job failure', $inc, 'Background job failure', 'Background jobs are failing repeatedly.'),
        'cron_execution_failure' => $t('Cron execution failure', $inc, 'Scheduled tasks stopped', 'Scheduled tasks have not run on time.'),
        'security_incident' => $t('Security incident', '[{{severityLabel}}] Security: {{title}} ({{environment}}) · {{incidentId}}', 'Security incident', 'A security-relevant event was detected. No secrets are included in this message.'),
        'suspicious_auth' => $t('Suspicious authentication activity', '[{{severityLabel}}] Suspicious sign-in activity ({{environment}}) · {{incidentId}}', 'Suspicious authentication activity', 'Repeated or unusual authentication events were detected.'),
        'payment_integration_failure' => $t('Payment integration failure', $inc, 'Payment integration failure', 'A payment provider call failed or timed out. Declined payments are not reported as incidents.'),
        'payment_webhook_failure' => $t('Payment webhook failure', $inc, 'Payment webhook failure', 'A payment webhook could not be processed.'),
        'file_upload_failure' => $t('File upload failure', $inc, 'File upload failure', 'Uploads are failing.'),
        'storage_threshold_warning' => $t('Storage threshold warning', $inc, 'Storage threshold reached', 'Storage usage crossed a configured threshold.'),
        'ssl_certificate_expiry' => $t('SSL certificate expiry warning', $inc, 'Certificate expiring', 'A TLS certificate is close to expiry.'),
        'product_heartbeat_missed' => $t('Product heartbeat missed', '[{{severityLabel}}] {{productName}} heartbeat missed ({{environment}}) · {{incidentId}}', 'Heartbeat missed', '{{productName}} stopped reporting its health.'),
        'product_recovered' => $t('Product recovered', '[Recovered] {{productName}} reporting again ({{environment}}) · {{incidentId}}', 'Product recovered', '{{productName}} is reporting its health again.'),
        'deployment_failure' => $t('Deployment failure', $inc, 'Deployment failed', 'A deployment did not complete.'),
        'deployment_completed' => $t('Deployment completed', '[Deployment] {{productName}} ({{environment}}): {{title}}', 'Deployment completed', 'A deployment completed.'),
        'form_response' => $t('New form response', 'New form response: {{formTitle}} [{{formRef}}]', 'New form response received', 'A new response has been submitted for {{formTitle}} (v{{formVersion}}).', 'business'),
        'form_processing_failure' => $t('Form submission processing failure', $inc, 'Form processing failure', 'Form submissions could not be processed.'),
        'daily_summary' => $t('Daily operational summary', 'OxyFit daily operational summary · {{date}}', 'Daily operational summary', 'Operational summary for the {{period}}.'),
        'weekly_summary' => $t('Weekly operational summary', 'OxyFit weekly operational summary · {{date}}', 'Weekly operational summary', 'Operational summary for the {{period}}.'),
        'smtp_test' => $t('SMTP test email', 'OxyFit Alerts test message', 'SMTP test message', 'This test message confirms that OxyFit can send alerts through {{host}} as {{fromEmail}}. Sent by {{actor}}.'),
    ];
}

function oxyfitAlertTemplateForIncident(array $inc, string $reason): string {
    $comp = (string)($inc['component'] ?? '');
    $cat = (string)$inc['category'];
    $mod = (string)($inc['module'] ?? '');
    if ($reason === 'recovered') {
        if (str_starts_with($comp, 'heartbeat:') || $comp === 'self_check') return 'product_recovered';
        if ($cat === 'database') return 'database_recovered';
        if ($comp === 'smtp') return 'smtp_delivery_failure';
        return 'application_recovered';
    }
    if (str_starts_with($comp, 'heartbeat:')) return 'product_heartbeat_missed';
    if ($comp === 'self_check') return 'application_unavailable';
    if ($cat === 'database' && stripos((string)$inc['title'], 'unavailable') !== false) return 'database_unavailable';
    if ($comp === 'smtp') return 'smtp_delivery_failure';
    if ($comp === 'notification_queue') return 'queue_processing_failure';
    if ($comp === 'job_queue') return 'background_job_failure';
    if ($comp === 'cron') return 'cron_execution_failure';
    if ($comp === 'tls') return 'ssl_certificate_expiry';
    if ($comp === 'storage' && $inc['severity'] !== 'high' && $inc['severity'] !== 'critical') return 'storage_threshold_warning';
    if ($comp === 'uploads') return 'file_upload_failure';
    if ($cat === 'security') return $mod === 'auth' ? 'suspicious_auth' : 'security_incident';
    if ($mod === 'payments') return $comp === 'webhook' ? 'payment_webhook_failure' : 'payment_integration_failure';
    if ($cat === 'forms') return 'form_processing_failure';
    if ($cat === 'deployment') return $inc['severity'] === 'info' ? 'deployment_completed' : 'deployment_failure';
    return match ($inc['severity']) { 'critical' => 'critical_incident', 'high' => 'high_incident', 'low', 'info' => 'low_digest', default => 'medium_incident' };
}

function oxyfitAlertTemplateOverride(?PDO $db, string $key): ?array {
    if (!$db) return null;
    try {
        $st = $db->prepare("SELECT subject, htmlBody, enabled FROM system_notification_templates WHERE templateKey = ?");
        $st->execute([$key]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r && !empty($r['enabled']) ? $r : null;
    } catch (Throwable $e) { return null; }
}

function oxyfitAlertFill(string $text, array $vars): string {
    return preg_replace_callback('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', fn($m) => is_scalar($vars[$m[1]] ?? null) ? (string)$vars[$m[1]] : '', $text) ?? $text;
}

function oxyfitAlertFormatTime(?string $iso): string {
    if (!$iso) return '—';
    $ts = strtotime($iso);
    return $ts ? date('D, d M Y H:i T', $ts) : $iso;
}

/**
 * Render a template. Returns subject, html and text. $vars['fields'] (form responses) and
 * $vars['summaryRows'] / $vars['incidents'] (digests) produce tables; everything else is escaped.
 */
function oxyfitAlertRenderTemplate(?PDO $db, string $key, array $vars, ?array $draft = null): array {
    $defs = oxyfitAlertTemplateDefaults();
    $def = $defs[$key] ?? $defs['medium_incident'];
    $ov = $draft ?? oxyfitAlertTemplateOverride($db, $key);
    $vars += ['date' => date('d M Y'), 'smtpState' => (($vars['reason'] ?? '') === 'recovered' ? 'recovered' : 'failing')];
    $subject = str_replace(["\r", "\n"], ' ', oxyfitAlertFill(trim((string)($ov['subject'] ?? '')) !== '' ? $ov['subject'] : $def['subject'], $vars));
    $subject = function_exists('mb_substr') ? mb_substr($subject, 0, 200) : substr($subject, 0, 200);
    $heading = $def['heading'];
    if (($vars['reason'] ?? '') === 'escalation') $heading = 'Escalated (level ' . ($vars['escalationLevel'] ?? '1') . '): ' . $heading;
    if (($vars['reason'] ?? '') === 'recurred') $heading .= ' (recurred)';
    $intro = oxyfitAlertFill(($ov['htmlBody'] ?? '') !== '' ? $ov['htmlBody'] : $def['intro'], $vars);

    $rows = [];
    $sections = [];
    if (isset($vars['incidentId'])) {
        $rows = [
            'Incident ID' => $vars['incidentId'], 'Product' => $vars['productName'] ?? '', 'Environment' => ucfirst((string)($vars['environment'] ?? '')),
            'Severity' => $vars['severityLabel'] ?? '', 'Category' => ucfirst((string)($vars['category'] ?? '')),
            'Module / component' => trim(($vars['module'] ?? '') . ' / ' . ($vars['component'] ?? ''), ' /') ?: '—',
            'Status' => ucfirst(str_replace('_', ' ', (string)($vars['status'] ?? ''))), 'First seen' => oxyfitAlertFormatTime($vars['firstSeen'] ?? null),
            'Last seen' => oxyfitAlertFormatTime($vars['lastSeen'] ?? null), 'Occurrences' => $vars['occurrences'] ?? '1',
            'Detected by' => $vars['detectionSource'] ?? '', 'Error reference' => ($vars['errorRef'] ?? '') ?: '—',
        ];
        if (($vars['resolution'] ?? '') !== '') $rows['Resolution'] = $vars['resolution'];
        if (($vars['description'] ?? '') !== '') $sections[] = ['Details', [['text' => $vars['description']]]];
    }
    if (isset($vars['fields'])) {
        $sections[] = ['Submission details', $vars['fields'], true];
        $rows = $vars['submissionInfo'] ?? [];
    }
    if (isset($vars['summaryRows'])) {
        $agg = [];
        foreach ($vars['summaryRows'] as $r) $agg[$r['severity']] = ($agg[$r['severity']] ?? 0) + (int)$r['c'];
        foreach (['critical', 'high', 'medium', 'low', 'info'] as $s) $rows[ucfirst($s) . ' incidents'] = (string)($agg[$s] ?? 0);
        $q = $vars['queue'] ?? [];
        $rows['Notifications accepted (24 h)'] = (string)($q['last24h']['accepted'] ?? 0);
        $rows['Notification failures (24 h)'] = (string)($q['last24h']['failed'] ?? 0);
        $rows['Waiting in queue'] = (string)($q['byStatus']['pending'] ?? 0);
        $list = [];
        foreach ($vars['incidents'] ?? [] as $i) $list[] = ['label' => $i['id'] . ' · ' . ucfirst($i['severity']) . ' · ' . $i['productKey'] . '/' . $i['environment'], 'value' => $i['title'] . ' (' . $i['occurrenceCount'] . '×, ' . str_replace('_', ' ', $i['status']) . ')'];
        if ($list) $sections[] = ['Incidents in this period', $list, true];
        $vars['severity'] = 'info';
    }
    $sev = (string)($vars['severity'] ?? 'info');
    return [
        'subject' => $subject,
        'html' => oxyfitAlertEmailHtml($heading, $intro, $sev, $vars, $rows, $sections, $def['group']),
        'text' => oxyfitAlertEmailText($heading, $intro, $vars, $rows, $sections),
    ];
}

function oxyfitAlertEsc($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function oxyfitAlertSeverityColour(string $sev): string {
    return ['critical' => OXYFIT_BRAND_PRIMARY, 'high' => '#C2410C', 'medium' => '#B45309', 'low' => '#1D4ED8', 'info' => '#475569'][$sev] ?? '#475569';
}

function oxyfitAlertEmailHtml(string $heading, string $intro, string $sev, array $vars, array $rows, array $sections, string $group): string {
    $e = 'oxyfitAlertEsc';
    $colour = oxyfitAlertSeverityColour($sev);
    $isBusiness = $group === 'business';
    $badge = $isBusiness ? '' : '<span style="display:inline-block;padding:3px 10px;border-radius:10px;background:' . $colour . ';color:#ffffff;font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase">' . $e($sev === 'info' ? 'Info' : ucfirst($sev)) . '</span>';
    $meta = [];
    if (!$isBusiness && !empty($vars['productName'])) $meta[] = $e($vars['productName']);
    if (!$isBusiness && !empty($vars['environment'])) $meta[] = $e(ucfirst((string)$vars['environment']));
    if (!empty($vars['incidentId'])) $meta[] = '<strong style="color:' . OXYFIT_BRAND_SECONDARY . '">' . $e($vars['incidentId']) . '</strong>';
    $metaHtml = $meta ? '<p style="margin:8px 0 0;font-size:13px;color:#475569">' . implode(' &middot; ', $meta) . '</p>' : '';
    $tr = '';
    foreach ($rows as $k => $v) {
        $tr .= '<tr><td style="padding:8px 12px;border-bottom:1px solid #E2E8F0;color:#64748B;font-size:13px;width:38%;vertical-align:top">' . $e($k) . '</td><td style="padding:8px 12px;border-bottom:1px solid #E2E8F0;color:' . OXYFIT_BRAND_SECONDARY . ';font-size:14px;vertical-align:top;word-break:break-word">' . nl2br($e($v)) . '</td></tr>';
    }
    $table = $tr ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #E2E8F0;border-radius:10px;border-collapse:separate;margin:16px 0">' . $tr . '</table>' : '';
    $secHtml = '';
    foreach ($sections as $sec) {
        [$title, $items] = $sec;
        $isTable = !empty($sec[2]);
        $secHtml .= '<h2 style="margin:20px 0 8px;font-size:15px;color:' . OXYFIT_BRAND_SECONDARY . '">' . $e($title) . '</h2>';
        if ($isTable) {
            $inner = '';
            foreach ($items as $it) {
                if (!empty($it['section'])) { $inner .= '<tr><td colspan="2" style="padding:10px 12px 6px;background:#F8FAFC;color:' . OXYFIT_BRAND_SECONDARY . ';font-size:13px;font-weight:700">' . $e($it['section']) . '</td></tr>'; continue; }
                $val = isset($it['link']) ? '<a href="' . $e($it['link']) . '" style="color:' . OXYFIT_BRAND_PRIMARY . ';font-weight:600">' . $e($it['value']) . '</a>' : nl2br($e($it['value']));
                $inner .= '<tr><td style="padding:8px 12px;border-bottom:1px solid #E2E8F0;color:#64748B;font-size:13px;width:38%;vertical-align:top">' . $e($it['label']) . '</td><td style="padding:8px 12px;border-bottom:1px solid #E2E8F0;color:' . OXYFIT_BRAND_SECONDARY . ';font-size:14px;vertical-align:top;word-break:break-word">' . $val . '</td></tr>';
            }
            $secHtml .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #E2E8F0;border-radius:10px;border-collapse:separate">' . $inner . '</table>';
        } else {
            foreach ($items as $it) $secHtml .= '<p style="margin:0 0 8px;font-size:14px;line-height:1.55;color:#334155;white-space:pre-wrap;word-break:break-word">' . $e($it['text']) . '</p>';
        }
    }
    $button = '';
    if (!empty($vars['actionUrl']) && preg_match('#^https?://#i', (string)$vars['actionUrl'])) {
        $label = $vars['actionLabel'] ?? ($isBusiness ? 'View submission' : 'Open in ROOT panel');
        $button = '<p style="margin:24px 0 8px"><a href="' . $e($vars['actionUrl']) . '" style="display:inline-block;background:' . OXYFIT_BRAND_PRIMARY . ';color:#ffffff;text-decoration:none;font-weight:700;font-size:14px;padding:11px 20px;border-radius:8px">' . $e($label) . '</a></p>';
    }
    $greeting = $isBusiness ? '<p style="margin:0 0 12px;font-size:14px;color:#334155">Dear ' . $e($vars['greetingName'] ?? 'OxyFit Team') . ',</p>' : '';
    $footer = $isBusiness ? 'OxyFit Management Portal ERP &bull; Automated Notification' : 'OxyFit Alerts &bull; Automated operational notification &bull; ' . $e(oxyfitAlertFormatTime(date('c')));
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e($heading) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#F1F5F9;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F1F5F9;padding:24px 12px"><tr><td align="center">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #E2E8F0">'
        . '<tr><td style="background:' . OXYFIT_BRAND_SECONDARY . ';padding:16px 24px;border-bottom:3px solid ' . ($isBusiness ? OXYFIT_BRAND_PRIMARY : $colour) . '"><span style="color:#ffffff;font-size:16px;font-weight:800;letter-spacing:.02em">Oxy<span style="color:' . OXYFIT_BRAND_PRIMARY . '">Fit</span></span><span style="color:#CBD5E1;font-size:12px;margin-left:8px">' . ($isBusiness ? 'Management Portal' : 'Alerts') . '</span></td></tr>'
        . '<tr><td style="padding:24px">' . $badge . '<h1 style="margin:10px 0 0;font-size:20px;line-height:1.3;color:' . OXYFIT_BRAND_SECONDARY . '">' . $e($heading) . '</h1>' . $metaHtml
        . '<div style="margin-top:16px">' . $greeting . '<p style="margin:0;font-size:14px;line-height:1.55;color:#334155">' . $e($intro) . '</p></div>'
        . ($isBusiness ? $secHtml . $table : $table . $secHtml) . $button . '</td></tr>'
        . '<tr><td style="padding:14px 24px;background:#F8FAFC;border-top:1px solid #E2E8F0;color:#64748B;font-size:12px;text-align:center">' . $footer . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function oxyfitAlertEmailText(string $heading, string $intro, array $vars, array $rows, array $sections): string {
    $lines = [strtoupper($heading), str_repeat('=', min(60, strlen($heading))), ''];
    if (!empty($vars['greetingName'])) $lines[] = 'Dear ' . $vars['greetingName'] . ',';
    $lines[] = $intro;
    $lines[] = '';
    $textSections = [];
    foreach ($sections as $sec) {
        [$title, $items] = $sec;
        $block = [$title, str_repeat('-', strlen($title))];
        foreach ($items as $it) {
            if (!empty($it['section'])) { $block[] = ''; $block[] = '[' . $it['section'] . ']'; continue; }
            $block[] = isset($it['text']) ? $it['text'] : ($it['label'] . ': ' . $it['value'] . (isset($it['link']) ? ' <' . $it['link'] . '>' : ''));
        }
        $textSections[] = implode("\n", $block);
    }
    $rowLines = [];
    foreach ($rows as $k => $v) $rowLines[] = $k . ': ' . $v;
    if (isset($vars['fields'])) { $lines = array_merge($lines, $textSections, [''], $rowLines); }
    else { $lines = array_merge($lines, $rowLines, [''], $textSections); }
    if (!empty($vars['actionUrl']) && preg_match('#^https?://#i', (string)$vars['actionUrl'])) { $lines[] = ''; $lines[] = ($vars['actionLabel'] ?? 'Open') . ': ' . $vars['actionUrl']; }
    $lines[] = '';
    $lines[] = isset($vars['fields']) ? 'OxyFit Management Portal ERP • Automated Notification' : 'OxyFit Alerts • Automated operational notification';
    return implode("\n", $lines);
}

/** Sample variables used for ROOT template previews (clearly fictitious, never real incidents). */
function oxyfitAlertPreviewVars(string $key): array {
    if ($key === 'form_response') {
        return ['formTitle' => 'Module Intake Form', 'formRef' => 'PREVIEW', 'formVersion' => '2', 'greetingName' => 'OxyFit Team', 'actionUrl' => 'https://example.org/#forms', 'actionLabel' => 'View submission',
            'fields' => [['section' => 'Page 1'], ['label' => 'Full name', 'value' => 'Preview Respondent'], ['label' => 'Can we contact you?', 'value' => 'Yes'], ['label' => 'Attachment', 'value' => 'Secure attachment link', 'link' => 'https://example.org/#preview']],
            'submissionInfo' => ['Form name' => 'Module Intake Form', 'Form ID' => 'PREVIEW', 'Form version' => '2', 'Submission ID' => 'sub_preview', 'Submitted' => oxyfitAlertFormatTime(date('c')), 'Status' => 'Submitted']];
    }
    if (in_array($key, ['daily_summary', 'weekly_summary', 'low_digest'], true)) {
        return ['period' => 'preview period', 'summaryRows' => [['severity' => 'medium', 'status' => 'new', 'c' => 2]], 'incidents' => [['id' => 'INC-PREVIEW', 'severity' => 'medium', 'productKey' => 'core', 'environment' => 'qa', 'title' => 'Preview incident', 'occurrenceCount' => 3, 'status' => 'new']], 'queue' => ['byStatus' => [], 'last24h' => []], 'actionUrl' => 'https://example.org/#admin-settings/alerts'];
    }
    if ($key === 'smtp_test') return ['actor' => 'root', 'host' => 'mail.example.org', 'fromEmail' => 'noreply@example.org'];
    return ['incidentId' => 'INC-PREVIEW', 'title' => 'Preview incident title', 'description' => 'This is a preview with sample values.', 'severity' => 'high', 'severityLabel' => 'High', 'product' => 'core', 'productName' => 'OxyFit Core',
        'environment' => 'qa', 'category' => 'application', 'module' => 'api', 'component' => 'preview', 'status' => 'new', 'occurrences' => '3', 'firstSeen' => date('c', time() - 600), 'lastSeen' => date('c'),
        'detectionSource' => 'preview', 'errorRef' => 'PREVIEW-1', 'reason' => 'new', 'escalationLevel' => '0', 'actionUrl' => 'https://example.org/#admin-settings/alerts/incident/INC-PREVIEW'];
}
