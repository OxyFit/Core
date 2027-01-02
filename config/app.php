<?php
// OxyFit - Application Configuration

// Production-safe defaults (entry pages inherit this when they require app.php).
if (function_exists('ini_set')) {
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
    @ini_set('log_errors', '1');
}
error_reporting(E_ALL);
if (!headers_sent()) header_remove('X-Powered-By');

define('APP_NAME', 'OxyFit Management Portal ERP');
// Central domain & ecosystem configuration (public oxyfit.org, docs.oxyfit.org, SaaS oxyfit.app).
foreach ([__DIR__ . '/_domains.php', __DIR__ . '/../public/_domains.php'] as $oxyDomainFile) {
    if (is_file($oxyDomainFile)) { require_once $oxyDomainFile; break; }
}
if (!function_exists('oxyfitDomainDefineConstants')) {
    throw new RuntimeException('OxyFit central domain configuration is missing.');
}
oxyfitDomainDefineConstants();

// version.txt is the single authoritative application version (semver MAJOR.MINOR.PATCH).
$versionFile = __DIR__ . '/../version.txt';
$appVersion = is_file($versionFile) ? trim((string)file_get_contents($versionFile)) : '';
if (!preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $appVersion)) {
    error_log('[oxyfit] version.txt is missing or not a semantic version; reporting 0.0.0-invalid.');
    $appVersion = '0.0.0-invalid';
}
define('APP_VERSION', $appVersion);

// Build identifier: content hash of the shipped client assets, cached by size+mtime.
// Used for cache busting and client reload detection only (never for key material).
$oxyBuildFiles = ['version.txt', 'index.php', 'app.js', 'styles.css', 'assets/app-shell.js', 'assets/app-shell.css',
    'assets/enterprise.js', 'assets/enterprise-modules.js', 'assets/enterprise-operations.js',
    'assets/notifications-centre.js', 'assets/enterprise.css', 'assets/oxyfit-tokens.css', 'assets/oxyfit-glass.css',
    'assets/vendor/tailwind-app.css', 'assets/oxyfit-analytics.js', 'assets/vendor/qrcode.min.js'];
$oxyBuildSig = APP_VERSION;
foreach ($oxyBuildFiles as $oxyRel) {
    $oxyPath = __DIR__ . '/../' . $oxyRel;
    $oxyBuildSig .= '|' . $oxyRel . ':' . (is_file($oxyPath) ? filesize($oxyPath) . ':' . filemtime($oxyPath) : '-');
}
$oxyBuildCache = __DIR__ . '/.build_id.cache';
$oxyBuildId = '';
$oxyCached = is_file($oxyBuildCache) ? @json_decode((string)@file_get_contents($oxyBuildCache), true) : null;
if (is_array($oxyCached) && ($oxyCached['sig'] ?? '') === hash('sha256', $oxyBuildSig) && preg_match('/^[a-f0-9]{12}$/', (string)($oxyCached['id'] ?? ''))) {
    $oxyBuildId = $oxyCached['id'];
} else {
    $oxyCtx = hash_init('sha256');
    hash_update($oxyCtx, APP_VERSION);
    foreach ($oxyBuildFiles as $oxyRel) {
        $oxyPath = __DIR__ . '/../' . $oxyRel;
        hash_update($oxyCtx, "\0" . $oxyRel . "\0");
        if (is_file($oxyPath)) hash_update_file($oxyCtx, $oxyPath);
    }
    $oxyBuildId = substr(hash_final($oxyCtx), 0, 12);
    @file_put_contents($oxyBuildCache, json_encode(['sig' => hash('sha256', $oxyBuildSig), 'id' => $oxyBuildId]), LOCK_EX);
}
define('SERVER_BUILD_ID', 'BUILD_' . $oxyBuildId);
unset($oxyBuildFiles, $oxyBuildSig, $oxyBuildCache, $oxyBuildId, $oxyCached, $oxyCtx, $oxyRel, $oxyPath);

// Check whether an IP matches an allowlist entry (plain IP or CIDR).
function oxyfit_ip_in_list($ip, $list) {
    $ip = trim((string)$ip);
    if ($ip === '') return false;
    $ipBin = @inet_pton($ip);
    if ($ipBin === false) return false;
    foreach (preg_split('/[\s,]+/', (string)$list) as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;
        if (strpos($entry, '/') === false) {
            $eBin = @inet_pton($entry);
            if ($eBin !== false && $eBin === $ipBin) return true;
            continue;
        }
        [$subnet, $bits] = explode('/', $entry, 2);
        $subBin = @inet_pton($subnet);
        if ($subBin === false || !is_numeric($bits) || strlen($subBin) !== strlen($ipBin)) continue;
        $bits = (int)$bits;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) continue;
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) continue;
        if ($rem > 0) {
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subBin[$bytes]) & $mask)) continue;
        }
        return true;
    }
    return false;
}

function oxyfit_is_trusted_proxy() {
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($remote === '') return false;
    $configured = getenv('OXYFIT_TRUSTED_PROXIES');
    if ($configured === false || trim($configured) === '') {
        // Safe default: loopback proxies only. Override via OXYFIT_TRUSTED_PROXIES for
        // shared-hosting/Cloudflare setups that need to trust a specific proxy range.
        $configured = '127.0.0.1,::1';
    }
    return oxyfit_ip_in_list($remote, $configured);
}

// Detect HTTPS. Proxy headers are only honoured when the request arrived from a trusted proxy.
function oxyfit_is_https() {
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    if (!oxyfit_is_trusted_proxy()) return false;
    $proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    if ($proto === 'https') return true;
    if (stripos((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https') !== false) return true;
    return false;
}

function oxyfit_normalize_canonical_url($url) {
    $url = trim((string)$url);
    if ($url === '') return '';
    $parts = @parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return '';
    $scheme = strtolower($parts['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') return '';
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return '';
    $host = strtolower($parts['host']);
    if (!preg_match('/^[a-z0-9.\-:\[\]]+$/', $host)) return '';
    $port = isset($parts['port']) ? ':' . (int)$parts['port'] : '';
    $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
    return $scheme . '://' . $host . $port . $path;
}

// Canonical site URL (canonical env/config first; Host header only when allowlisted/local)
function oxyfit_site_url() {
    foreach (['OXYFIT_SITE_URL', 'APP_URL'] as $envKey) {
        $envUrl = getenv($envKey);
        if ($envUrl !== false) {
            $normalized = oxyfit_normalize_canonical_url($envUrl);
            if ($normalized !== '') return $normalized;
        }
    }
    // Fresh installs persist the required production FQDN in the config table.
    // Prefer it dynamically for links/emails/cron over request headers.
    if (function_exists('getDB')) {
        try {
            $cfgDb = getDB();
            if ($cfgDb instanceof PDO) {
                $persisted = $cfgDb->query("SELECT `value` FROM config WHERE `key` = 'appBaseUrl' LIMIT 1")->fetchColumn();
                $normalized = oxyfit_normalize_canonical_url($persisted);
                if ($normalized !== '') return $normalized;
            }
        } catch (Throwable $e) {}
    }
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) $host = '';
    $hostLower = strtolower($host);
    $bareHost = preg_replace('/:\d+$/', '', $hostLower);
    $isLocal = in_array($bareHost, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    $allowed = getenv('OXYFIT_ALLOWED_HOSTS');
    $serverName = strtolower((string)($_SERVER['SERVER_NAME'] ?? ''));
    $isAllowed = false;
    if ($hostLower !== '') {
        if ($allowed !== false && trim((string)$allowed) !== '') {
            foreach (preg_split('/[\s,]+/', (string)$allowed) as $allowHost) {
                $allowHost = strtolower(trim($allowHost));
                if ($allowHost !== '' && ($allowHost === $hostLower || $allowHost === $bareHost)) {
                    $isAllowed = true;
                    break;
                }
            }
        } elseif ($serverName !== '' && ($serverName === $hostLower || $serverName === $bareHost)) {
            $isAllowed = true;
        }
    }
    if ($hostLower === '' || (!$isLocal && !$isAllowed)) {
        $host = 'localhost';
    }
    $scheme = oxyfit_is_https() ? 'https' : 'http';
    return $scheme . '://' . $host . oxyfit_base_path();
}

/** URL folder the app is installed in ("" at the web root, "/oxyfit" in a sub-folder). */
function oxyfit_base_path(): string {
    static $base = null;
    if ($base !== null) return $base;
    $base = '';
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $scriptFile = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $root = realpath(dirname(__DIR__));
    if ($scriptName === '' || !$scriptFile || !$root || strpos($scriptFile, $root) !== 0) return $base;
    $rel = str_replace('\\', '/', substr($scriptFile, strlen($root)));
    if ($rel !== '' && substr($scriptName, -strlen($rel)) === $rel) {
        $candidate = rtrim(substr($scriptName, 0, -strlen($rel)), '/');
        if (preg_match('#^(/[A-Za-z0-9._~\-]+)*$#', $candidate)) $base = $candidate;
    }
    return $base;
}

// Security & Session Settings
if (php_sapi_name() !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    // Geolocation is needed for geofenced sign-in, the camera for the attendance kiosk scanner.
    header('Permissions-Policy: geolocation=(self), microphone=(), camera=(self)');
    if (oxyfit_is_https()) {
        // includeSubDomains is opt-in: it pins HTTPS on every subdomain of the serving host,
        // so enable it only after verifying TLS on all of them.
        $hstsSub = in_array(strtolower(trim((string)getenv('OXYFIT_HSTS_INCLUDE_SUBDOMAINS'))), ['1', 'true', 'yes', 'on'], true);
        header('Strict-Transport-Security: max-age=31536000' . ($hstsSub ? '; includeSubDomains' : ''));
    }
    // Content-Security-Policy: browser libraries are vendored under assets/vendor, so only payment-provider
    // and Google font/sign-in origins are allowed. Keep identical to the policy in .htaccess, which
    // replaces this header on Apache.
    $csp = "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' https://checkout.razorpay.com https://js.stripe.com https://sdk.cashfree.com https://uat.billdesk.com https://uat1.billdesk.com https://pay.billdesk.com; "
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://checkout.razorpay.com https://uat.billdesk.com https://pay.billdesk.com; "
        . "font-src 'self' https://fonts.gstatic.com data:; "
        . "img-src 'self' data: blob: https:; "
        . "media-src 'self' data: blob:; "
        . "frame-ancestors 'self'; "
        . "connect-src 'self' https://accounts.google.com https://oauth2.googleapis.com https://www.googleapis.com https://api.razorpay.com https://lumberjack.razorpay.com https://api.stripe.com https://api.cashfree.com https://api-sandbox.cashfree.com https://uat1.billdesk.com https://securestage.paytmpayments.com https://secure.paytmpayments.com https://api.billdesk.com; "
        . "frame-src 'self' https://accounts.google.com https://api.razorpay.com https://checkout.razorpay.com https://js.stripe.com https://checkout.stripe.com https://payments.cashfree.com https://uat.billdesk.com https://pay.billdesk.com https://uat1.billdesk.com https://securestage.paytmpayments.com https://secure.paytmpayments.com https://api.billdesk.com; "
        . "object-src 'none'; base-uri 'self'; "
        . "form-action 'self' https://accounts.google.com https://api.razorpay.com https://checkout.razorpay.com https://checkout.stripe.com https://payments.cashfree.com https://uat.billdesk.com https://pay.billdesk.com https://uat1.billdesk.com https://securestage.paytmpayments.com https://secure.paytmpayments.com https://api.billdesk.com";
    header('Content-Security-Policy: ' . $csp);
}
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = oxyfit_is_https();
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_samesite', 'Lax');
    if ($isHttps) {
        ini_set('session.cookie_secure', '1');
    }
    @session_start();
}
