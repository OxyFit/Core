<?php
/**
 * Messaging consent, opt-out and automation routes.
 *  - /communications/consents          staff consent register (list / record / bulk)
 *  - /member/communication-preferences member self-service opt-in / opt-out
 *  - /public/unsubscribe               signed email unsubscribe link (GET confirm page, POST revoke)
 *  - /public/whatsapp-webhook/{inst}   Meta Cloud API inbound webhook (STOP keywords only revoke)
 *  - /public/whatsapp-optout/{inst}    WhatsApp Web bridge inbound STOP relay (bridge bearer token)
 */

require_once __DIR__ . '/../../includes/services/messaging_consent.php';
require_once __DIR__ . '/../../includes/services/whatsapp.php';

function oxyfitMessagingJsonErrors(callable $fn): void {
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        jsonError(oxyfitPublicErrorMessage($e), 400);
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
        if (strpos($msg, '403 Forbidden') === 0) jsonError($msg, 403);
        if (stripos($msg, 'not found') !== false) jsonError(oxyfitPublicErrorMessage($e), 404);
        jsonError(oxyfitPublicErrorMessage($e), 400);
    }
}

function handleMessagingRoutes($path, $method) {
    $db = getDB();
    if (!$db) return;

    if ($path === '/communications/consents') {
        oxyfitMessagingJsonErrors(function () use ($db, $method) {
            if ($method === 'GET') {
                $user = requirePermission('communications', 'view');
                $instId = (string)($user['institutionId'] ?? 'inst_default');
                jsonResponse(['success' => true] + oxyfitConsentList($db, $instId, $_GET));
            }
            if ($method === 'POST') {
                $user = requirePermission('communications', 'manage');
                $instId = (string)($user['institutionId'] ?? 'inst_default');
                $body = getJsonBody();
                $subject = null;
                $memberId = trim((string)($body['memberId'] ?? ''));
                if ($memberId !== '') {
                    $st = $db->prepare("SELECT studentId, name, phone, email, branchId FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
                    $st->execute([$instId, $memberId, $memberId]);
                    $subject = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                    if (!$subject) throw new RuntimeException('Member not found.');
                    assertBranchAccess($user, $subject['branchId'] ?? '', $instId);
                    if (trim((string)($body['address'] ?? '')) === '') {
                        $body['address'] = ($body['channel'] ?? '') === 'email' ? (string)$subject['email'] : (string)$subject['phone'];
                    }
                    $body['subjectId'] = $subject['studentId'];
                    $body['subjectName'] = $subject['name'];
                    $body['subjectType'] = 'member';
                }
                $body['source'] = in_array($body['source'] ?? '', ['staff', 'import', 'verbal', 'written_form'], true) ? $body['source'] : 'staff';
                if ($body['source'] === 'verbal' || $body['source'] === 'written_form') {
                    if (trim((string)($body['evidence'] ?? '')) === '') throw new InvalidArgumentException('Record how consent was obtained (for example: signed membership form).');
                }
                $row = oxyfitConsentRecord($db, $instId, $body, $user);
                jsonResponse(['success' => true, 'consent' => $row]);
            }
            jsonError('Method not allowed.', 405);
        });
    }

    if ($path === '/communications/consents/bulk' && $method === 'POST') {
        oxyfitMessagingJsonErrors(function () use ($db) {
            $user = requirePermission('communications', 'manage');
            $instId = (string)($user['institutionId'] ?? 'inst_default');
            $body = getJsonBody();
            $ids = array_values(array_unique(array_filter(array_map('trim', array_map('strval', (array)($body['memberIds'] ?? []))))));
            if (!$ids) throw new InvalidArgumentException('Select at least one member.');
            if (count($ids) > 1000) throw new InvalidArgumentException('Record at most 1000 members per request.');
            $channels = array_values(array_intersect((array)($body['channels'] ?? ['whatsapp']), OXYFIT_CONSENT_CHANNELS));
            if (!$channels) throw new InvalidArgumentException('Choose at least one channel.');
            $purpose = (string)($body['purpose'] ?? 'service');
            $status = (string)($body['status'] ?? 'granted');
            $evidence = trim((string)($body['evidence'] ?? ''));
            if ($status === 'granted' && $evidence === '') throw new InvalidArgumentException('Record how consent was obtained (for example: signed membership form).');
            $done = 0; $skipped = [];
            $st = $db->prepare("SELECT studentId, name, phone, email, branchId FROM students WHERE institutionId = ? AND (studentId = ? OR id = ?) LIMIT 1");
            foreach ($ids as $mid) {
                $st->execute([$instId, $mid, $mid]);
                $m = $st->fetch(PDO::FETCH_ASSOC);
                if (!$m || getBranchAccessError($user, $m['branchId'] ?? '', $instId) !== null) { $skipped[] = $mid; continue; }
                foreach ($channels as $ch) {
                    $addr = $ch === 'email' ? (string)$m['email'] : (string)$m['phone'];
                    try {
                        oxyfitConsentRecord($db, $instId, ['channel' => $ch, 'purpose' => $purpose, 'status' => $status, 'address' => $addr, 'subjectId' => $m['studentId'], 'subjectName' => $m['name'], 'subjectType' => 'member', 'source' => 'import', 'evidence' => $evidence], $user);
                        $done++;
                    } catch (InvalidArgumentException $e) {
                        $skipped[] = $mid . ' (' . $ch . ')';
                    }
                }
            }
            jsonResponse(['success' => true, 'recorded' => $done, 'skipped' => $skipped]);
        });
    }

    if ($path === '/member/communication-preferences') {
        oxyfitMessagingJsonErrors(function () use ($db, $method) {
            $user = requireAuth();
            if (!isMemberPortalRole($user['role'] ?? '')) jsonError('403 Forbidden. Member accounts only.', 403);
            $instId = (string)($user['institutionId'] ?? 'inst_default');
            $student = oxyfitResolveLinkedStudent($db, $user);
            if (!$student) throw new RuntimeException('Your account is not linked to a member record yet.');
            $phone = (string)($student['phone'] ?? '');
            $email = (string)($student['email'] ?? ($user['email'] ?? ''));
            $state = function () use ($db, $instId, $phone, $email) {
                $out = [];
                foreach (OXYFIT_CONSENT_CHANNELS as $ch) {
                    $addr = $ch === 'email' ? $email : $phone;
                    $rows = $addr !== '' ? oxyfitConsentRows($db, $instId, $ch, oxyfitConsentNormalizeAddress($ch, $addr)) : [];
                    foreach (OXYFIT_CONSENT_PURPOSES as $p) {
                        $out[$ch][$p] = isset($rows[$p]) ? $rows[$p]['status'] : 'not_recorded';
                    }
                    $out[$ch]['address'] = $addr !== '' ? ($ch === 'email' ? preg_replace('/(^.).*(@.*$)/', '$1***$2', $addr) : '***' . substr(preg_replace('/\D+/', '', $addr), -4)) : '';
                }
                return $out;
            };
            if ($method === 'GET') jsonResponse(['success' => true, 'preferences' => $state()]);
            if ($method === 'PUT' || $method === 'POST') {
                $body = getJsonBody();
                foreach (OXYFIT_CONSENT_CHANNELS as $ch) {
                    foreach (OXYFIT_CONSENT_PURPOSES as $p) {
                        if (!isset($body[$ch][$p])) continue;
                        $addr = $ch === 'email' ? $email : $phone;
                        if ($addr === '') continue;
                        $want = !empty($body[$ch][$p]) ? 'granted' : 'revoked';
                        oxyfitConsentRecord($db, $instId, ['channel' => $ch, 'purpose' => $p, 'status' => $want, 'address' => $addr, 'subjectId' => $student['studentId'] ?? null, 'subjectName' => $student['name'] ?? null, 'subjectType' => 'member', 'source' => 'member_portal', 'evidence' => 'Changed by the member in the portal.'], $user);
                    }
                }
                jsonResponse(['success' => true, 'preferences' => $state()]);
            }
            jsonError('Method not allowed.', 405);
        });
    }

    if ($path === '/public/unsubscribe') {
        $token = (string)($_GET['t'] ?? ($_POST['t'] ?? ''));
        $data = oxyfitUnsubscribeVerify($token);
        header('Content-Type: text/html; charset=utf-8');
        $page = static function (string $title, string $body): void {
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . htmlspecialchars($title) . '</title>'
                . '<style>body{font-family:system-ui,sans-serif;background:#f8fafc;color:#0f172a;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}main{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:32px;max-width:420px}button{background:#0f172a;color:#fff;border:0;border-radius:8px;padding:10px 18px;font-weight:600;cursor:pointer}</style></head><body><main>'
                . '<h1 style="font-size:20px;margin:0 0 12px">' . htmlspecialchars($title) . '</h1>' . $body . '</main></body></html>';
            exit;
        };
        if (!$data) {
            http_response_code(400);
            $page('Link not valid', '<p>This unsubscribe link is invalid or has been altered.</p>');
        }
        $masked = preg_replace('/(^.).*(@.*$)/', '$1***$2', $data['email']);
        if ($method === 'POST') {
            oxyfitConsentRecord($db, $data['institutionId'], ['channel' => 'email', 'purpose' => 'marketing', 'status' => 'revoked', 'address' => $data['email'], 'source' => 'unsubscribe_link'], null);
            $page('You are unsubscribed', '<p>' . htmlspecialchars($masked) . ' will no longer receive promotional email. Service messages about your membership and payments continue.</p>');
        }
        $page('Unsubscribe from promotional email', '<p>Stop promotional email to <strong>' . htmlspecialchars($masked) . '</strong>?</p><form method="post"><input type="hidden" name="t" value="' . htmlspecialchars($token, ENT_QUOTES) . '"><button type="submit">Unsubscribe</button></form>');
    }

    if (preg_match('#^/public/whatsapp-webhook/([A-Za-z0-9_-]+)$#', $path, $m)) {
        $instId = $m[1];
        $cfgStmt = $db->prepare("SELECT * FROM whatsapp_configs WHERE institutionId = ? AND provider = 'meta_cloud_api' ORDER BY updatedAt DESC LIMIT 1");
        $cfgStmt->execute([$instId]);
        $cfg = $cfgStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cfg) jsonError('Not found.', 404);
        if ($method === 'GET') {
            $verify = whatsappDecryptToken((string)($cfg['webhookVerifyToken'] ?? ''));
            if (($_GET['hub_mode'] ?? '') === 'subscribe' && $verify !== '' && hash_equals($verify, (string)($_GET['hub_verify_token'] ?? ''))) {
                header('Content-Type: text/plain');
                echo (string)($_GET['hub_challenge'] ?? '');
                exit;
            }
            jsonError('Verification failed.', 403);
        }
        if ($method === 'POST') {
            $secret = whatsappDecryptToken((string)($cfg['appSecretEnc'] ?? ''));
            $raw = (string)file_get_contents('php://input');
            $sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
            if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $sig)) {
                jsonError('Signature verification failed.', 403);
            }
            $payload = json_decode($raw, true) ?: [];
            $revoked = 0;
            foreach ((array)($payload['entry'] ?? []) as $entry) {
                foreach ((array)($entry['changes'] ?? []) as $change) {
                    foreach ((array)($change['value']['messages'] ?? []) as $msg) {
                        $text = (string)($msg['text']['body'] ?? ($msg['button']['text'] ?? ''));
                        $from = (string)($msg['from'] ?? '');
                        if ($from !== '' && oxyfitIsOptOutKeyword($text)) {
                            oxyfitConsentRecord($db, $instId, ['channel' => 'whatsapp', 'purpose' => 'service', 'status' => 'revoked', 'address' => $from, 'source' => 'whatsapp_keyword'], null);
                            $revoked++;
                        }
                    }
                }
            }
            jsonResponse(['success' => true, 'optOuts' => $revoked]);
        }
        jsonError('Method not allowed.', 405);
    }

    if (preg_match('#^/public/whatsapp-optout/([A-Za-z0-9_-]+)$#', $path, $m) && $method === 'POST') {
        $instId = $m[1];
        $cfg = getWhatsAppConfig($db, $instId, null);
        $expected = $cfg ? whatsappBridgeAuthHeader($cfg) : '';
        $given = 'Authorization: ' . trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if ($expected === '' || !hash_equals($expected, $given)) jsonError('Unauthorized.', 401);
        $body = getJsonBody();
        $from = (string)($body['phone'] ?? '');
        if ($from === '' || !oxyfitIsOptOutKeyword((string)($body['text'] ?? ''))) jsonResponse(['success' => true, 'optOut' => false]);
        oxyfitConsentRecord($db, $instId, ['channel' => 'whatsapp', 'purpose' => 'service', 'status' => 'revoked', 'address' => $from, 'source' => 'whatsapp_keyword'], null);
        jsonResponse(['success' => true, 'optOut' => true]);
    }

    if ($path === '/communications/automations/run' && $method === 'POST') {
        $user = requirePermission('workflows', 'manage');
        require_once __DIR__ . '/../../includes/services/workflows.php';
        $instId = (string)($user['institutionId'] ?? 'inst_default');
        $res = runScheduledWorkflows($db, $instId);
        logAudit('workflows', 'automations_run', 'automation', $instId, 'Ran scheduled message automations on demand.', $res, $user, $instId);
        jsonResponse(['success' => true] + $res);
    }
}
