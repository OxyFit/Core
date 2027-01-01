<?php
// OxyFit - Real SMTP Socket Client, Templates & Email Dispatch Service

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/identifiers.php';
require_once __DIR__ . '/messaging_consent.php';

function getEffectiveSmtpProfile(PDO $db, $institutionId = 'inst_default', $branchId = null) {
    // 1. Branch-specific active profile
    if ($branchId && $branchId !== 'all') {
        $stmt = $db->prepare("SELECT * FROM smtp_profiles WHERE institutionId = ? AND branchId = ? AND status = 'active' ORDER BY isDefault DESC LIMIT 1");
        $stmt->execute([$institutionId, $branchId]);
        $row = $stmt->fetch();
        if ($row) return $row;
    }

    // 2. Institution default active profile
    $stmt = $db->prepare("SELECT * FROM smtp_profiles WHERE institutionId = ? AND status = 'active' ORDER BY isDefault DESC, createdAt DESC LIMIT 1");
    $stmt->execute([$institutionId]);
    $row = $stmt->fetch();
    if ($row) return $row;

    // 3. Fallback to legacy config.smtp JSON
    $cfgStmt = $db->prepare("SELECT `value` FROM config WHERE `key` = 'smtp'");
    $cfgStmt->execute();
    $val = $cfgStmt->fetchColumn();
    if ($val) {
        $smtp = json_decode($val, true);
        if (is_array($smtp) && !empty($smtp['host'])) {
            return [
                'id' => 'cfg_default',
                'host' => $smtp['host'],
                'port' => (int)($smtp['port'] ?? 587),
                'encryption' => strtolower($smtp['encryption'] ?? 'tls'),
                'username' => $smtp['username'] ?? '',
                'passwordEnc' => $smtp['password'] ?? '',
                'fromName' => $smtp['fromName'] ?? 'OxyFit',
                'fromEmail' => $smtp['fromEmail'] ?? ($smtp['username'] ?? (defined('OXYFIT_NOREPLY_EMAIL') ? OXYFIT_NOREPLY_EMAIL : (function_exists('oxyfitDomainConfig') ? oxyfitDomainConfig()['noreplyEmail'] : 'noreply@oxyfit.org')))
            ];
        }
    }
    return null;
}

function smtpReadResponse($sock) {
    $data = '';
    while ($line = fgets($sock, 515)) {
        $data .= $line;
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

function smtpSendCommand($sock, $cmd, $expectedCodePrefix, $label = null) {
    fwrite($sock, $cmd . "\r\n");
    $resp = smtpReadResponse($sock);
    if (substr(trim($resp), 0, strlen((string)$expectedCodePrefix)) !== (string)$expectedCodePrefix) {
        // Never echo raw AUTH payloads (base64 credentials) in exception messages.
        $safeLabel = $label !== null ? $label : strtok($cmd, ' ');
        $code = (int)substr(trim($resp), 0, 3);
        $ex = new Exception("SMTP error after '{$safeLabel}': " . trim($resp));
        if ($code >= 400 && $code < 600) { $ex = new Exception("SMTP error after '{$safeLabel}': " . trim($resp), $code); }
        throw $ex;
    }
    return $resp;
}

/** True when a controlled local SMTP sandbox is explicitly enabled for automated tests only. */
function smtpSandboxLoopbackAllowed(string $host): bool {
    if ((string)getenv('OXYFIT_SMTP_ALLOW_LOOPBACK') !== '1') return false;
    $h = strtolower(trim($host, '[]'));
    return in_array($h, ['127.0.0.1', '::1', 'localhost'], true);
}

function smtpValidateTargetHost($host, $port, $enc) {
    if ($host === '' || strlen($host) > 253) {
        throw new Exception('Invalid SMTP hostname.');
    }
    if (!preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $host)) {
        throw new Exception('Invalid SMTP hostname.');
    }
    if ($port < 1 || $port > 65535) {
        throw new Exception('Invalid SMTP port.');
    }
    if (!in_array($enc, ['tls', 'ssl', 'starttls', 'none', ''], true)) {
        throw new Exception('Invalid SMTP encryption mode.');
    }
    // SSRF guard: resolve and reject loopback/private/link-local/metadata targets.
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $v4 = @gethostbyname($host);
        if (filter_var($v4, FILTER_VALIDATE_IP)) $ips[] = $v4;
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6']) && filter_var($rec['ipv6'], FILTER_VALIDATE_IP)) $ips[] = $rec['ipv6'];
                }
            }
        }
    }
    if (empty($ips)) {
        throw new Exception('Unable to resolve SMTP host.');
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            if (smtpSandboxLoopbackAllowed($host) && in_array($ip, ['127.0.0.1', '::1'], true)) {
                continue;
            }
            throw new Exception('SMTP host must resolve to a public internet address.');
        }
    }
}

/**
 * Open an SMTP connection, perform EHLO/STARTTLS/auth and validate sender/recipient syntax.
 * Returns the connected socket; caller must close. Used by probe and message send.
 */
function smtpOpenAuthenticatedConnection(array $profile) {
    $host = trim((string)($profile['host'] ?? ''));
    $port = (int)($profile['port'] ?? 587);
    $enc = strtolower(trim((string)($profile['encryption'] ?? 'tls')));
    if ($enc === 'implicit_tls') $enc = 'ssl';
    $authEnabled = !array_key_exists('authEnabled', $profile) || (bool)$profile['authEnabled'];
    $username = trim((string)($profile['username'] ?? ''));
    $rawPassword = (string)($profile['passwordEnc'] ?? $profile['password'] ?? '');
    $password = $rawPassword !== '' ? oxyfitDecryptSecret($rawPassword) : '';
    $timeout = max(3, min(60, (int)($profile['timeoutSeconds'] ?? 12)));

    if ($host === '') throw new Exception('SMTP host is required.');
    if ($authEnabled && $username !== '' && $rawPassword !== '' && $password === '') {
        throw new Exception('Stored SMTP password could not be decrypted. Re-enter it in ROOT settings.');
    }
    smtpValidateTargetHost($host, $port, $enc);

    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $allowSelfSigned = !empty($profile['allowSelfSigned']);
    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => !$allowSelfSigned,
            'verify_peer_name' => !$allowSelfSigned,
            'allow_self_signed' => $allowSelfSigned,
            'SNI_enabled' => true,
            'peer_name' => $host
        ]
    ]);
    $errno = 0; $errstr = '';
    $sock = @stream_socket_client($remote, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        if ($enc === 'ssl' && $errno === 0) {
            throw new Exception("SSL/TLS handshake with SMTP server {$host}:{$port} failed. Check the port and encryption setting.");
        }
        throw new Exception("Unable to connect to SMTP server {$host}:{$port} ({$errstr})");
    }
    stream_set_timeout($sock, $timeout);
    try {
        $greeting = smtpReadResponse($sock);
        if (substr(trim($greeting), 0, 3) !== '220') {
            throw new Exception('Invalid SMTP greeting: ' . substr(trim($greeting), 0, 120));
        }
        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost'));
        if ($ehloHost === '') $ehloHost = 'localhost';
        smtpSendCommand($sock, "EHLO {$ehloHost}", '250');
        if ($enc === 'tls' || $enc === 'starttls') {
            smtpSendCommand($sock, 'STARTTLS', '220');
            $cryptoOk = @stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if (!$cryptoOk) {
                throw new Exception('Failed to negotiate STARTTLS encryption.');
            }
            smtpSendCommand($sock, "EHLO {$ehloHost}", '250');
        }
        if ($authEnabled && $username !== '') {
            if ($password === '') throw new Exception('SMTP authentication is enabled but the password is not configured.', 535);
            smtpSendCommand($sock, 'AUTH LOGIN', '334', 'AUTH LOGIN');
            smtpSendCommand($sock, base64_encode($username), '334', 'AUTH username');
            smtpSendCommand($sock, base64_encode($password), '235', 'AUTH password');
        }
        $profile['__ehloHost'] = $ehloHost;
        $GLOBALS['OXYFIT_SMTP_LAST_EHLO'] = $ehloHost;
    } catch (Throwable $e) {
        try { @fwrite($sock, "QUIT\r\n"); } catch (Throwable $ignored) {}
        fclose($sock);
        throw $e;
    }
    return $sock;
}

/** Probe connectivity, TLS and authentication without sending any message. */
function oxyfitSmtpProbe(array $profile): array {
    $start = microtime(true);
    $sock = smtpOpenAuthenticatedConnection($profile);
    try {
        smtpSendCommand($sock, 'NOOP', '250');
        @fwrite($sock, "QUIT\r\n");
    } finally {
        @fclose($sock);
    }
    return ['ok' => true, 'latencyMs' => (int)round((microtime(true) - $start) * 1000)];
}

/**
 * Send a multipart/alternative (plain text + HTML) message to one or more recipients.
 * All addresses are validated and stripped of CR/LF to prevent header injection.
 */
function sendViaSmtpSocketMessage(array $profile, array $recipients, string $subject, string $htmlBody, string $textBody = '', array $opts = []) {
    $fromEmail = trim((string)($profile['fromEmail'] ?? ($profile['username'] ?? '')));
    $fromName = str_replace(["\r", "\n"], '', trim((string)($profile['fromName'] ?? 'OxyFit Alerts')));
    $replyTo = trim((string)($opts['replyTo'] ?? ($profile['replyTo'] ?? $fromEmail)));
    $subject = str_replace(["\r", "\n"], ' ', trim($subject));
    if ($subject === '') $subject = 'OxyFit Notification';
    if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
        throw new Exception('Invalid sender email address.');
    }
    if ($replyTo === '' || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $replyTo = $fromEmail;
    $cleanRecipients = [];
    foreach ($recipients as $rcpt) {
        if (is_string($rcpt)) { $rcpt = ['email' => $rcpt, 'name' => '']; }
        $email = trim((string)($rcpt['email'] ?? ''));
        $name = str_replace(["\r", "\n"], '', trim((string)($rcpt['name'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Invalid recipient email address.', 550);
        }
        $cleanRecipients[] = ['email' => $email, 'name' => $name];
    }
    if (empty($cleanRecipients)) throw new Exception('At least one recipient is required.');
    $cleanCopies = ['cc' => [], 'bcc' => []];
    foreach (['cc', 'bcc'] as $kind) {
        foreach ((array)($opts[$kind] ?? []) as $addr) {
            $addr = trim((string)(is_array($addr) ? ($addr['email'] ?? '') : $addr));
            if ($addr === '') continue;
            if (preg_match('/[\r\n<>,;]/', $addr) || !filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                throw new Exception('Invalid recipient email address.', 550);
            }
            $cleanCopies[$kind][] = $addr;
        }
    }

    $sock = smtpOpenAuthenticatedConnection($profile);
    $ehloHost = (string)($GLOBALS['OXYFIT_SMTP_LAST_EHLO'] ?? 'localhost');
    try {
        smtpSendCommand($sock, "MAIL FROM:<{$fromEmail}>", '250');
        foreach ($cleanRecipients as $rcpt) {
            smtpSendCommand($sock, "RCPT TO:<{$rcpt['email']}>", '250');
        }
        foreach (array_merge($cleanCopies['cc'], $cleanCopies['bcc']) as $copy) {
            smtpSendCommand($sock, "RCPT TO:<{$copy}>", '250');
        }
        smtpSendCommand($sock, 'DATA', '354');

        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $msgId = '<' . bin2hex(random_bytes(10)) . '@' . ($ehloHost ?: 'oxyfit-erp.local') . '>';
        if ($textBody === '') {
            $textBody = trim(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", preg_replace('/<\/(p|div|tr|h[1-6])>/i', "\n", $htmlBody))));
        }
        $boundary = 'oxy_' . bin2hex(random_bytes(12));
        $toHeader = [];
        foreach ($cleanRecipients as $rcpt) {
            $toHeader[] = $rcpt['name'] !== '' ? $rcpt['name'] . " <{$rcpt['email']}>" : $rcpt['email'];
        }
        $headers = [
            'Date: ' . date('r'),
            "From: {$fromName} <{$fromEmail}>",
            'To: ' . implode(', ', $toHeader),
            "Reply-To: {$replyTo}",
        ];
        if ($cleanCopies['cc']) $headers[] = 'Cc: ' . implode(', ', $cleanCopies['cc']);
        $headers = array_merge($headers, [
            "Subject: {$encodedSubject}",
            "Message-ID: {$msgId}",
            'MIME-Version: 1.0',
            "Content-Type: multipart/alternative; boundary=\"{$boundary}\""
        ]);
        if (!empty($opts['headers']) && is_array($opts['headers'])) {
            foreach ($opts['headers'] as $k => $v) {
                if (preg_match('/^[A-Za-z0-9-]+$/', (string)$k) && !preg_match('/[\r\n]/', (string)$v)) {
                    $headers[] = $k . ': ' . $v;
                }
            }
        }
        $bodyParts = [];
        $bodyParts[] = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($textBody));
        $bodyParts[] = "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($htmlBody));
        $bodyParts[] = "--{$boundary}--";
        $payload = implode("\r\n", $headers) . "\r\n\r\n" . implode("\r\n", $bodyParts) . "\r\n.";
        smtpSendCommand($sock, $payload, '250');
        @fwrite($sock, "QUIT\r\n");
    } finally {
        @fclose($sock);
    }
    return true;
}

function sendViaSmtpSocket(array $profile, $toEmail, $toName, $subject, $htmlBody) {
    return sendViaSmtpSocketMessage($profile, [['email' => $toEmail, 'name' => $toName]], $subject, $htmlBody, '', [
        'replyTo' => $profile['replyTo'] ?? ($profile['fromEmail'] ?? ''),
    ]);
}

function renderBrandedEmailHtml($subject, $subtitle, $recipientName, $contentHtml) {
    $safeSubject = htmlspecialchars($subject);
    $safeSubtitle = htmlspecialchars($subtitle ?: 'Official Portal Notification');
    $safeRecipient = htmlspecialchars($recipientName ?: 'Athlete');
    $brandName = 'OxyFit';
    $brandFooter = 'OxyFit Management Portal ERP';
    try {
        $brand = getSiteBrandingConfig(getDB());
        $headerCandidate = trim((string)($brand['receiptHeader'] ?? ''));
        if ($headerCandidate === '' || stripos($headerCandidate, 'KARATE ACADEMY') !== false) {
            $headerCandidate = trim((string)($brand['appTitle'] ?? '')) ?: 'OxyFit';
        }
        $brandName = $headerCandidate;
        $footerCandidate = trim((string)($brand['footerText'] ?? '')) ?: $brandName;
        $brandFooter = $footerCandidate . ' Management Portal ERP';
    } catch (Throwable $e) {}
    $safeBrandName = htmlspecialchars($brandName);
    $safeBrandFooter = htmlspecialchars($brandFooter);

    return "<!DOCTYPE html>
<html>
<head><meta charset=\"UTF-8\"><title>{$safeSubject}</title></head>
<body style=\"margin:0;padding:24px;background:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#0F172B;\">
  <div style=\"max-width:580px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;\">
    <div style=\"background:#ffffff;padding:20px 24px;border-top:4px solid #DA092D;border-bottom:1px solid #e2e8f0;\">
      <h2 style=\"margin:0;font-size:18px;font-weight:800;color:#0F172B;\">{$safeBrandName}</h2>
      <p style=\"margin:4px 0 0 0;font-size:11px;font-weight:700;color:#DA092D;text-transform:uppercase;letter-spacing:0.6px;\">{$safeSubtitle}</p>
    </div>
    <div style=\"padding:24px;font-size:13px;line-height:1.6;color:#334155;\">
      <p style=\"margin:0 0 12px 0;font-weight:700;color:#0F172B;\">Dear {$safeRecipient},</p>
      {$contentHtml}
    </div>
    <div style=\"background:#f8fafc;padding:14px 24px;border-top:1px solid #e2e8f0;font-size:11px;color:#64748b;\">
      {$safeBrandFooter} • Automated Notification
    </div>
  </div>
</body>
</html>";
}

function dispatchAutomatedEmail(array $opts) {
    $db = getDB();
    $institutionId = $opts['institutionId'] ?? 'inst_default';
    $branchId = $opts['branchId'] ?? oxyfitResolveDefaultBranchId($db, $institutionId);
    $category = $opts['category'] ?? 'general';
    $targetEmail = trim((string)($opts['targetEmail'] ?? ''));
    $targetName = trim((string)($opts['targetName'] ?? 'Athlete'));
    $subject = trim((string)($opts['subject'] ?? $opts['customSubject'] ?? 'Notice - OxyFit'));
    $subtitle = trim((string)($opts['subtitle'] ?? 'Official Notification'));
    $rawBody = $opts['contentHtml'] ?? $opts['customBody'] ?? '';
    if ($rawBody !== '' && strip_tags($rawBody) === $rawBody) {
        $rawBody = nl2br(htmlspecialchars($rawBody));
    } elseif ($rawBody !== '') {
        $rawBody = function_exists('sanitizeRichEmailHtml') ? sanitizeRichEmailHtml($rawBody) : strip_tags($rawBody);
    }
    $triggeredBy = $opts['triggeredBy'] ?? 'System';
    $profileId = $opts['profileId'] ?? null;
    $existingLogId = $opts['logId'] ?? null;

    if (empty($targetEmail) || !filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'error' => 'Invalid recipient email address.'];
    }

    $purpose = oxyfitMessagePurpose((string)$category, $opts['purpose'] ?? null);
    if ($db) {
        $consent = oxyfitConsentCheck($db, (string)$institutionId, 'email', $targetEmail, $purpose, false);
        if (!$consent['allowed']) {
            $blockedId = $existingLogId ?: generateUuid('eml');
            try {
                if ($existingLogId) {
                    $db->prepare("UPDATE email_logs SET status = 'blocked', error = ?, timestamp = ? WHERE id = ?")->execute([$consent['reason'], date('c'), $existingLogId]);
                } else {
                    $db->prepare("INSERT INTO email_logs (id, institutionId, branchId, profileId, category, targetEmail, targetName, subject, subtitle, contentHtml, triggeredBy, status, retryCount, error, timestamp, metaJson) VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, 'blocked', 0, ?, ?, ?)")
                       ->execute([$blockedId, $institutionId, $branchId, $category, $targetEmail, $targetName, $subject, $subtitle, $rawBody, $triggeredBy, $consent['reason'], date('c'), json_encode($opts['meta'] ?? [])]);
                }
            } catch (Throwable $e) {}
            return ['success' => false, 'logId' => $blockedId, 'status' => 'blocked', 'consentBlocked' => true, 'error' => $consent['reason'], 'message' => $consent['reason']];
        }
    }
    if ($purpose === 'marketing') {
        $unsub = htmlspecialchars(oxyfitUnsubscribeUrl((string)$institutionId, $targetEmail), ENT_QUOTES, 'UTF-8');
        $rawBody .= '<p style="font-size:11px;color:#64748b;margin-top:24px">You are receiving this because you opted in to updates. <a href="' . $unsub . '">Unsubscribe</a></p>';
    }

    $htmlBody = renderBrandedEmailHtml($subject, $subtitle, $targetName, $rawBody);
    $profile = null;
    if ($db) {
        if ($profileId) {
            $pStmt = $db->prepare("SELECT * FROM smtp_profiles WHERE id = ? AND institutionId = ?");
            $pStmt->execute([$profileId, $institutionId]);
            $profile = $pStmt->fetch();
        }
        if (!$profile) {
            $profile = getEffectiveSmtpProfile($db, $institutionId, $branchId);
        }
    }

    $sent = false;
    $errorMsg = null;

    if ($db && oxyfitMessagingRateLimited($db, (string)$institutionId, 'email', (int)($profile['rateLimitPerMinute'] ?? 60))) {
        return ['success' => false, 'status' => 'rate_limited', 'rateLimited' => true, 'error' => 'Outbound email rate limit reached for this organisation. Retry shortly.', 'message' => 'Outbound email rate limit reached.'];
    }

    if ($profile && !empty($profile['host'])) {
        try {
            $sent = sendViaSmtpSocket($profile, $targetEmail, $targetName, $subject, $htmlBody);
        } catch (Throwable $e) {
            $sent = false;
            $errorMsg = $e->getMessage();
        }
    } else {
        $fromEmail = defined('OXYFIT_NOREPLY_EMAIL') ? OXYFIT_NOREPLY_EMAIL : (function_exists('oxyfitDomainConfig') ? oxyfitDomainConfig()['noreplyEmail'] : 'noreply@oxyfit.org');
        $headers = "MIME-Version: 1.0\r\nContent-type: text/html; charset=utf-8\r\nFrom: OxyFit <{$fromEmail}>\r\n";
        $sent = @mail($targetEmail, $subject, $htmlBody, $headers);
        if (!$sent) {
            $errorMsg = 'SMTP profile not configured and PHP mail() returned false.';
        }
    }

    $logId = $existingLogId ?: generateUuid('eml');
    $status = $sent ? 'sent' : 'failed';
    $timestamp = date('c');

    if ($db) {
        try {
            if ($existingLogId) {
                $db->prepare("UPDATE email_logs SET status = ?, error = ?, retryCount = retryCount + 1, timestamp = ? WHERE id = ?")
                   ->execute([$status, $errorMsg, $timestamp, $existingLogId]);
            } else {
                $stmt = $db->prepare("INSERT INTO email_logs (id, institutionId, branchId, profileId, category, targetEmail, targetName, subject, subtitle, contentHtml, triggeredBy, status, retryCount, error, timestamp, metaJson) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)");
                $stmt->execute([
                    $logId,
                    $institutionId,
                    $branchId,
                    $profile['id'] ?? null,
                    $category,
                    $targetEmail,
                    $targetName,
                    $subject,
                    $subtitle,
                    $rawBody,
                    $triggeredBy,
                    $status,
                    $errorMsg,
                    $timestamp,
                    json_encode($opts['meta'] ?? [])
                ]);
            }
        } catch (Throwable $e) {}
    }

    return [
        'success' => $sent,
        'logId' => $logId,
        'status' => $status,
        'error' => $errorMsg,
        'message' => $sent ? "Email sent successfully to {$targetEmail}" : ($errorMsg ?: 'Email delivery failed.')
    ];
}
