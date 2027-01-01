<?php
/**
 * Form response notifications: a branded email generated from the submitted form's own schema
 * (pages, sections, conditional fields, signatures, uploads), queued through the central notification
 * queue as a business message, separate from platform incidents. Attachments are never embedded;
 * the email carries signed, expiring links that still require an authorised OxyFit session.
 */

require_once __DIR__ . '/alerting.php';

const OXYFIT_FORM_LINK_TTL = 604800;
const OXYFIT_FORM_VALUE_MAX = 2000;

function oxyfitFormNotifyDefaults(array $form): array {
    $to = trim((string)($form['notifyEmail'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $domain = function_exists('oxyfitDomainConfig') ? oxyfitDomainConfig() : [];
        $to = (string)($domain['notifyEmail'] ?? ($domain['contactEmail'] ?? ''));
    }
    return ['enabled' => true, 'to' => filter_var($to, FILTER_VALIDATE_EMAIL) ? [strtolower($to)] : [], 'cc' => [], 'bcc' => [], 'useGlobalRecipients' => false, 'attachLinks' => true, 'notifyRespondent' => true, 'customised' => false];
}

function oxyfitFormNotifySettings(PDO $db, array $form): array {
    $d = oxyfitFormNotifyDefaults($form);
    try {
        $st = $db->prepare("SELECT * FROM form_notification_settings WHERE formId = ?");
        $st->execute([$form['id']]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $r = null; }
    if (!$r) return $d;
    return ['enabled' => !empty($r['enabled']), 'to' => oxyfitAlertDecode($r['recipientToJson'], []), 'cc' => oxyfitAlertDecode($r['recipientCcJson'], []), 'bcc' => oxyfitAlertDecode($r['recipientBccJson'], []),
        'useGlobalRecipients' => !empty($r['useGlobalRecipients']), 'attachLinks' => !empty($r['attachLinks']), 'notifyRespondent' => !empty($r['notifyRespondent']), 'customised' => true, 'updatedAt' => $r['updatedAt'], 'updatedBy' => $r['updatedBy']];
}

function oxyfitFormNotifySaveSettings(PDO $db, array $form, array $in, array $actor): array {
    $list = function ($v, string $label): array {
        $items = is_array($v) ? $v : preg_split('/[\s,;]+/', (string)$v);
        $out = [];
        foreach ($items as $e) {
            $e = strtolower(trim((string)$e));
            if ($e === '') continue;
            if (!oxyfitAlertValidEmail($e)) throw new InvalidArgumentException("{$label} contains an invalid email address.");
            $out[] = $e;
        }
        if (count($out) > 20) throw new InvalidArgumentException("{$label} allows at most 20 addresses.");
        return array_values(array_unique($out));
    };
    $to = $list($in['to'] ?? [], 'To');
    $cc = array_values(array_diff($list($in['cc'] ?? [], 'CC'), $to));
    $bcc = array_values(array_diff($list($in['bcc'] ?? [], 'BCC'), $to, $cc));
    $bool = fn($k, $def) => array_key_exists($k, $in) ? (filter_var($in[$k], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : $def;
    $enabled = $bool('enabled', 1);
    $useGlobal = $bool('useGlobalRecipients', 0);
    if ($enabled && !$to && !$useGlobal) throw new InvalidArgumentException('Add at least one To recipient, or disable response notifications for this form.');
    if ($useGlobal && !isRootUser($actor)) throw new InvalidArgumentException('Only ROOT can route form responses to platform alert recipients.');
    $now = date('c');
    $by = (string)($actor['username'] ?? '');
    $up = $db->prepare("UPDATE form_notification_settings SET enabled = ?, recipientToJson = ?, recipientCcJson = ?, recipientBccJson = ?, useGlobalRecipients = ?, attachLinks = ?, notifyRespondent = ?, updatedBy = ?, updatedAt = ? WHERE formId = ?");
    $vals = [$enabled, json_encode($to), json_encode($cc), json_encode($bcc), $useGlobal, $bool('attachLinks', 1), $bool('notifyRespondent', 1), $by, $now];
    $up->execute(array_merge($vals, [$form['id']]));
    if ($up->rowCount() === 0) {
        $db->prepare("INSERT INTO form_notification_settings (id, formId, institutionId, enabled, recipientToJson, recipientCcJson, recipientBccJson, useGlobalRecipients, attachLinks, notifyRespondent, updatedBy, updatedAt, createdAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute(array_merge([generateUuid('fns'), $form['id'], (string)$form['institutionId']], $vals, [$now]));
    }
    logAudit('forms', 'notification_settings_updated', 'dynamic_form', $form['id'], "Response notification settings updated for form '{$form['title']}'.", ['enabled' => (bool)$enabled, 'to' => count($to), 'cc' => count($cc), 'bcc' => count($bcc)], $actor, $form['institutionId'], $form['branchId'] ?: null);
    return oxyfitFormNotifySettings($db, $form);
}

// ---------------------------------------------------------------------------
// Signed attachment links
// ---------------------------------------------------------------------------

function oxyfitFormLinkKey(): string {
    return hash('sha256', 'form-attachment-link|' . oxyfitGetAppKey());
}

function oxyfitFormAttachmentToken(string $submissionId, string $fieldId, int $index, ?int $expires = null): string {
    $payload = rtrim(strtr(base64_encode(json_encode(['s' => $submissionId, 'f' => $fieldId, 'i' => $index, 'e' => $expires ?? time() + OXYFIT_FORM_LINK_TTL])), '+/', '-_'), '=');
    return $payload . '.' . substr(hash_hmac('sha256', $payload, oxyfitFormLinkKey()), 0, 40);
}

/** Returns ['s','f','i'] for a valid, unexpired token, otherwise null. */
function oxyfitFormAttachmentVerify(string $token): ?array {
    if (!preg_match('/^([A-Za-z0-9_-]{10,600})\.([0-9a-f]{40})$/', $token, $m)) return null;
    if (!hash_equals(substr(hash_hmac('sha256', $m[1], oxyfitFormLinkKey()), 0, 40), $m[2])) return null;
    $data = json_decode((string)base64_decode(strtr($m[1], '-_', '+/')), true);
    if (!is_array($data) || empty($data['s']) || empty($data['f']) || (int)($data['e'] ?? 0) < time()) return null;
    return ['s' => (string)$data['s'], 'f' => (string)$data['f'], 'i' => max(0, (int)($data['i'] ?? 0))];
}

// ---------------------------------------------------------------------------
// Email content
// ---------------------------------------------------------------------------

function oxyfitFormClip(string $v): string {
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    if (function_exists('mb_strlen') ? mb_strlen($v) > OXYFIT_FORM_VALUE_MAX : strlen($v) > OXYFIT_FORM_VALUE_MAX) {
        $v = (function_exists('mb_substr') ? mb_substr($v, 0, OXYFIT_FORM_VALUE_MAX) : substr($v, 0, OXYFIT_FORM_VALUE_MAX)) . '… (truncated; view the full response in OxyFit)';
    }
    return $v;
}

/** Display rows for an email, in schema order, with page and section headings. Unsubmitted and hidden fields are omitted. */
function oxyfitFormResponseRows(array $form, array $clean, string $submissionId, string $baseUrl, bool $links): array {
    $rows = [];
    $page = 1;
    $pageCount = max(1, (int)($form['pageCount'] ?? 1));
    $pendingHeading = $pageCount > 1 ? 'Page 1' : null;
    $label = static fn(array $f) => trim((string)($f['label'] ?? '')) !== '' ? (string)$f['label'] : (string)$f['id'];
    $optionLabel = static function (array $f, $v): string {
        foreach ((array)($f['options'] ?? []) as $o) if (is_array($o) && (string)($o['value'] ?? '') === (string)$v) return (string)($o['label'] ?? $v);
        return (string)$v;
    };
    foreach ((array)($form['fields'] ?? []) as $f) {
        if (!is_array($f) || empty($f['id'])) continue;
        $type = (string)($f['type'] ?? 'text');
        $fp = (int)($f['page'] ?? 0);
        if ($type === 'page_break') {
            $page++;
            $pendingHeading = 'Page ' . $page . (trim((string)($f['label'] ?? '')) !== '' ? ' · ' . $f['label'] : '');
            continue;
        }
        if ($fp > $page && $pageCount > 1) {
            $page = $fp;
            $pendingHeading = 'Page ' . $page;
        }
        if (in_array($type, ['section', 'heading'], true)) { $pendingHeading = $label($f); continue; }
        if (in_array($type, oxyfitFormDisplayTypes(), true)) continue;
        if (!array_key_exists($f['id'], $clean)) continue;
        $v = $clean[$f['id']];
        if ($v === '' || $v === null || $v === [] || ($v === false && $type !== 'yes_no')) continue;
        $items = [];
        $entries = (!empty($f['repeatable']) && is_array($v) && array_is_list($v)) ? $v : [$v];
        foreach ($entries as $ri => $entry) {
            $suffix = count($entries) > 1 ? ' #' . ($ri + 1) : '';
            if (in_array($type, ['file', 'image'], true)) {
                $files = is_array($entry) && isset($entry['storedName']) ? [$entry] : (is_array($entry) ? array_values(array_filter($entry, fn($x) => is_array($x) && !empty($x['storedName']))) : []);
                foreach ($files as $fi => $file) {
                    $name = (string)($file['name'] ?? 'Attachment');
                    $size = !empty($file['size']) ? ' (' . max(1, (int)round((int)$file['size'] / 1024)) . ' KB)' : '';
                    $item = ['label' => $label($f) . $suffix, 'value' => $name . $size];
                    if ($links && $baseUrl !== '') $item['link'] = rtrim($baseUrl, '/') . '/api/forms/attachment?t=' . oxyfitFormAttachmentToken($submissionId, (string)$f['id'], count($files) > 1 || isset($entry[0]) ? $fi : 0);
                    elseif ($links) $item['value'] .= ' — available in OxyFit';
                    $items[] = $item;
                }
                continue;
            }
            $text = match (true) {
                $type === 'signature' && is_array($entry) => ($entry['type'] ?? '') === 'typed' ? 'Signed as "' . (string)($entry['text'] ?? '') . '"' : 'Signature captured (view in OxyFit)',
                in_array($type, ['yes_no', 'consent', 'terms'], true) => $entry ? 'Yes' : 'No',
                in_array($type, ['dropdown', 'radio'], true) => $optionLabel($f, $entry),
                in_array($type, ['checkboxes', 'multiselect'], true) && is_array($entry) => implode(', ', array_map(fn($x) => $optionLabel($f, $x), $entry)),
                $type === 'date' && is_string($entry) && strtotime($entry) => date('d M Y', strtotime($entry)),
                $type === 'datetime' && is_string($entry) && strtotime($entry) => date('d M Y, H:i', strtotime($entry)),
                $type === 'rating' || $type === 'scale' => (string)$entry . (isset($f['validation']['max']) ? ' / ' . (int)$f['validation']['max'] : ''),
                is_array($entry) => (string)($entry['text'] ?? json_encode($entry, JSON_UNESCAPED_UNICODE)),
                is_bool($entry) => $entry ? 'Yes' : 'No',
                default => (string)$entry,
            };
            $items[] = ['label' => $label($f) . $suffix, 'value' => oxyfitFormClip($text)];
        }
        if (!$items) continue;
        if ($pendingHeading !== null) { $rows[] = ['section' => $pendingHeading]; $pendingHeading = null; }
        array_push($rows, ...$items);
        if (count($rows) > 400) { $rows[] = ['label' => 'More answers', 'value' => 'This response is long. View it in OxyFit for every answer.']; break; }
    }
    return $rows;
}

function oxyfitFormLookupName(PDO $db, string $table, ?string $id): string {
    if (!$id) return '';
    try {
        $st = $db->prepare("SELECT name FROM {$table} WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        return (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) { return ''; }
}

/**
 * Queue the administrator notification for a new submission. Never throws; outcomes are recorded as
 * submission events (notification_queued / notification_disabled / notification_skipped).
 */
function oxyfitFormQueueResponseNotification(PDO $db, array $form, array $clean, string $subId, string $instId, ?string $branchId, string $responderName, string $responderEmail, ?array $user): array {
    $event = function (string $action, string $note) use ($db, $subId, $form, $instId) {
        try {
            $db->prepare("INSERT INTO dynamic_form_submission_events (id, submissionId, formId, institutionId, action, actorId, actorName, note, createdAt) VALUES (?, ?, ?, ?, ?, NULL, 'System', ?, ?)")
                ->execute([generateUuid('subev'), $subId, $form['id'], $instId, $action, $note, date('c')]);
        } catch (Throwable $e) {}
    };
    try {
        $settings = oxyfitFormNotifySettings($db, $form);
        if (!$settings['enabled']) { $event('notification_disabled', 'Response notifications are disabled for this form.'); return ['status' => 'disabled', 'settings' => $settings]; }
        $policy = oxyfitAlertPolicy($db);
        if (empty($policy['formResponseNotifications'])) { $event('notification_skipped', 'Form response notifications are switched off platform-wide.'); return ['status' => 'skipped']; }
        $to = $settings['to']; $cc = $settings['cc']; $bcc = $settings['bcc'];
        if ($settings['useGlobalRecipients']) {
            $g = oxyfitAlertResolveRecipients($db, ['category' => 'forms']);
            $to = array_values(array_unique(array_merge($to, $g['to'])));
            $cc = array_values(array_unique(array_merge($cc, $g['cc'])));
            $bcc = array_values(array_unique(array_merge($bcc, $g['bcc'])));
        }
        if (!$to) { $event('notification_skipped', 'No recipients are configured for response notifications.'); return ['status' => 'no_recipients']; }
        $base = oxyfitAppBaseUrlForLinks($db);
        $rows = oxyfitFormResponseRows($form, $clean, $subId, $base, $settings['attachLinks']);
        $phone = '';
        foreach ((array)$form['fields'] as $f) if (($f['type'] ?? '') === 'phone' && !empty($clean[$f['id']]) && is_string($clean[$f['id']])) { $phone = $clean[$f['id']]; break; }
        $info = array_filter([
            'Form name' => (string)$form['title'], 'Form ID' => (string)$form['id'], 'Form version' => (string)$form['version'], 'Submission ID' => $subId,
            'Submitted' => oxyfitAlertFormatTime(date('c')), 'Submitted by' => $responderName !== '' ? $responderName : ($user ? (string)($user['username'] ?? '') : 'Guest'),
            'Email' => $responderEmail, 'Mobile' => $phone, 'Branch' => oxyfitFormLookupName($db, 'branches', $branchId),
            'Department' => (string)($form['settings']['department'] ?? ''), 'Organisation' => oxyfitFormLookupName($db, 'institutions', $instId), 'Status' => 'Submitted',
        ], fn($v) => $v !== '');
        $ref = strtoupper(substr($subId, -8));
        $vars = ['formTitle' => (string)$form['title'], 'formRef' => $ref, 'formVersion' => (string)$form['version'], 'greetingName' => 'OxyFit Team', 'fields' => $rows ?: [['label' => 'Answers', 'value' => 'No answers were provided.']],
            'submissionInfo' => $info, 'actionLabel' => 'View submission', 'actionUrl' => $base !== '' ? rtrim($base, '/') . '/#forms/submission/' . rawurlencode((string)$form['id']) . '/' . rawurlencode($subId) : ''];
        $msg = oxyfitAlertRenderTemplate($db, 'form_response', $vars);
        $qid = oxyfitNotifyEnqueue($db, ['templateKey' => 'form_response', 'category' => 'form_response', 'to' => $to, 'cc' => $cc, 'bcc' => $bcc, 'subject' => $msg['subject'], 'html' => $msg['html'], 'text' => $msg['text'],
            'institutionId' => $instId, 'meta' => ['submissionId' => $subId, 'formId' => $form['id']], 'dedupeKey' => 'form:' . $subId . ':admin', 'priority' => 2]);
        if (!$qid) { $event('notification_skipped', 'The notification could not be queued.'); return ['status' => 'not_queued']; }
        $event('notification_queued', 'Response notification queued for ' . count($to) . ' recipient(s)' . ($cc ? ' with ' . count($cc) . ' in copy' : '') . '.');
        oxyfitNotifyRequestImmediateSend($qid);
        return ['status' => 'queued', 'queueId' => $qid];
    } catch (Throwable $e) {
        error_log('[FormNotify] ' . $e->getMessage());
        $event('notification_failed', 'The notification could not be prepared.');
        return ['status' => 'error'];
    }
}
