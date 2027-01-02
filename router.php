<?php
// OxyFit - Local PHP Server & Universal API Routing Handler

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$routerHost = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));

// Block direct HTTP access to sensitive config, SQLite/JSON data, scripts & dotfiles
if (preg_match('#^/(config/|includes/|scripts/|tests/|tools/|backups/|audit/|whatsapp-bridge/|agent-transcripts/|uploads/forms/|uploads/payment_proofs/|public/_[^/]*\.php$|schema\.sql$|db\.json$|seed\.php$|router\.php$|oxyfit_manager\.sqlite|version\.txt$|[^/]+\.(md|markdown)$|\.)#i', $uri)
    // Mirrors the .htaccess extension and upload-execution denials (docs/legal sources 404 in their handlers below).
    || preg_match('#(^|/)\.|\.(sqlite(-wal|-shm)?|sql|lock|log|bak|env|ini|sh|zip|tar|gz|tgz|rar|7z|phar)$#i', $uri)
    || preg_match('#^/uploads/.*\.(php[0-9]*|phtml|phar|pl|py|cgi|asp)$#i', $uri)) {
    http_response_code(403);
    exit('403 Forbidden');
}

if (strpos($uri, '/api/') === 0 || $uri === '/api') {
    require __DIR__ . '/api/router.php';
    exit;
}

$isReadRequest = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);
$queryString = (string)($_SERVER['QUERY_STRING'] ?? '');
$redirectClean = function (string $target) use ($queryString) {
    header('Location: ' . $target . ($queryString !== '' ? '?' . $queryString : ''), true, 301);
    exit;
};

// Addresses never show .php / .html: old links redirect to the clean form.
// Only GET/HEAD are redirected so form posts and API-style calls keep working.
$cleanAliases = [
    '/index.php' => '/',
    '/admission.php' => '/admission', '/admission.html' => '/admission',
    '/belt_exam.php' => '/belt-exam', '/belt_exam.html' => '/belt-exam', '/belt_exam' => '/belt-exam',
    '/verify.php' => '/verify',
    '/setup.php' => '/setup',
];
if ($isReadRequest && isset($cleanAliases[$uri])) {
    $redirectClean($cleanAliases[$uri]);
}

$portalPages = ['/admission' => 'admission.php', '/belt-exam' => 'belt_exam.php', '/verify' => 'verify.php', '/setup' => 'setup.php'];
$portalKey = rtrim($uri, '/');
if ($isReadRequest && isset($portalPages[$portalKey]) && $portalKey !== $uri) {
    $redirectClean($portalKey);
}
if (isset($portalPages[$portalKey]) || (!$isReadRequest && isset($cleanAliases[$uri]) && $uri !== '/index.php')) {
    $file = $portalPages[$portalKey] ?? ltrim($uri, '/');
    require __DIR__ . '/' . $file;
    exit;
}

// Public website (/public): extensionless pages.
if ($uri === '/public') {
    $redirectClean('/public/');
}
if (preg_match('#^/public/([a-z\-]+)\.(php|html)$#', $uri, $pubMatch) && $isReadRequest) {
    $pubTarget = $pubMatch[1];
    $redirectClean($pubTarget === 'index' ? '/public/' : '/public/' . $pubTarget);
}
// Public login shortcut always redirects to the hosted OxyFit app sign-in page.
if ($uri === '/login' || $uri === '/login/') {
    require __DIR__ . '/public/login.php';
    exit;
}
// Documentation (served from public/docs at both /docs and /public/docs).
if (preg_match('#^(/public)?/docs(?:/(.*))?$#', $uri, $docsMatch)) {
    $docsBase = ($docsMatch[1] ?? '') === '/public' ? '/public/docs' : '/docs';
    $docsSub = (string)($docsMatch[2] ?? '');
    // Serve physical docs assets/images without exposing markdown or PHP internals.
    if (preg_match('#^(assets|images)/([A-Za-z0-9._\-/]+)$#', $docsSub, $assetMatch)) {
        $assetFile = __DIR__ . '/public/docs/' . $assetMatch[1] . '/' . $assetMatch[2];
        if (strpos($assetMatch[2], '..') === false && is_file($assetFile)) {
            $ext = strtolower(pathinfo($assetFile, PATHINFO_EXTENSION));
            $mimes = ['css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
            header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
            header('Cache-Control: public, max-age=86400');
            readfile($assetFile);
            exit;
        }
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    if (preg_match('#\.(md|php|json)$#i', $docsSub) && $docsSub !== 'index.php') {
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    $_SERVER['OXYFIT_DOCS_BASE_PATH'] = $docsBase;
    chdir(__DIR__ . '/public/docs');
    require __DIR__ . '/public/docs/index.php';
    exit;
}
// Documentation host (local Host-header testing for docs.oxyfit.org; production uses its own document root).
if ($routerHost === 'docs.oxyfit.org') {
    if (preg_match('#^/(assets|images)/([A-Za-z0-9._\-/]+)$#', $uri, $docsHostAsset)) {
        $assetFile = __DIR__ . '/public/docs/' . $docsHostAsset[1] . '/' . $docsHostAsset[2];
        // Local (monorepo) branding may reference app-root assets such as assets/oxyfit-logo.png.
        if (!is_file($assetFile) && $docsHostAsset[1] === 'assets' && strpos($docsHostAsset[2], '..') === false) {
            $assetFile = __DIR__ . '/assets/' . $docsHostAsset[2];
        }
        if (strpos($docsHostAsset[2], '..') === false && is_file($assetFile)) {
            $ext = strtolower(pathinfo($assetFile, PATHINFO_EXTENSION));
            $mimes = ['css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
            header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
            header('Cache-Control: public, max-age=86400');
            readfile($assetFile);
            exit;
        }
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    if (preg_match('#\.(md|php|json)$#i', $uri) && $uri !== '/index.php') {
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    $_SERVER['OXYFIT_DOCS_BASE_PATH'] = '';
    chdir(__DIR__ . '/public/docs');
    require __DIR__ . '/public/docs/index.php';
    exit;
}
// Legal policy site host (local Host-header testing for legal.oxyfit.org; production uses its own document root).
$routerHost = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
if ($routerHost === 'legal.oxyfit.org') {
    if (preg_match('#^/assets/([A-Za-z0-9._\-/]+)$#', $uri, $legalHostAsset)) {
        $assetFile = __DIR__ . '/legal/assets/' . $legalHostAsset[1];
        if (strpos($legalHostAsset[1], '..') === false && is_file($assetFile)) {
            $ext = strtolower(pathinfo($assetFile, PATHINFO_EXTENSION));
            $mimes = ['css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
            header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
            header('Cache-Control: public, max-age=86400');
            readfile($assetFile);
            exit;
        }
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    $_SERVER['OXYFIT_LEGAL_BASE_PATH'] = '';
    chdir(__DIR__ . '/legal');
    require __DIR__ . '/legal/index.php';
    exit;
}
// Legal policy site (served at /legal for local development; production uses legal.oxyfit.org).
if (preg_match('#^/legal(?:/(.*))?$#', $uri, $legalMatch)) {
    $legalSub = (string)($legalMatch[1] ?? '');
    if (preg_match('#^assets/([A-Za-z0-9._\-/]+)$#', $legalSub, $legalAsset)) {
        $assetFile = __DIR__ . '/legal/assets/' . $legalAsset[1];
        if (strpos($legalAsset[1], '..') === false && is_file($assetFile)) {
            $ext = strtolower(pathinfo($assetFile, PATHINFO_EXTENSION));
            $mimes = ['css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
            header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
            header('Cache-Control: public, max-age=86400');
            readfile($assetFile);
            exit;
        }
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    if (preg_match('#\.(md|php|json)$#i', $legalSub) && $legalSub !== 'index.php') {
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    $_SERVER['OXYFIT_LEGAL_BASE_PATH'] = '/legal';
    chdir(__DIR__ . '/legal');
    require __DIR__ . '/legal/index.php';
    exit;
}
// Public product website host (local Host-header testing for www.oxyfit.org; production uses its own document root).
if ($routerHost === 'www.oxyfit.org') {
    if (preg_match('#^/(assets|data)/([A-Za-z0-9._\-/]+)$#', $uri, $pubHostAsset)) {
        $assetFile = __DIR__ . '/public/' . $pubHostAsset[1] . '/' . $pubHostAsset[2];
        // Local (monorepo) branding may reference app-root assets such as assets/oxyfit-logo.png.
        if (!is_file($assetFile) && $pubHostAsset[1] === 'assets' && strpos($pubHostAsset[2], '..') === false) {
            $assetFile = __DIR__ . '/assets/' . $pubHostAsset[2];
        }
        if (strpos($pubHostAsset[2], '..') === false && is_file($assetFile)) {
            $ext = strtolower(pathinfo($assetFile, PATHINFO_EXTENSION));
            $mimes = ['css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'json' => 'application/json; charset=UTF-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
            header('Content-Type: ' . ($mimes[$ext] ?? 'application/octet-stream'));
            header('Cache-Control: public, max-age=86400');
            readfile($assetFile);
            exit;
        }
        http_response_code(404);
        require __DIR__ . '/public/404.php';
        exit;
    }
    if ($isReadRequest && !preg_match('#^/(public|docs|legal|api)(/|$)#', $uri)) {
        $pubHostPage = trim($uri, '/');
        if ($pubHostPage === '') $pubHostPage = 'index';
        if (preg_match('#^([a-z\-]+)$#', $pubHostPage, $pubHostMatch) && is_file(__DIR__ . '/public/' . $pubHostMatch[1] . '.php') && $pubHostMatch[1][0] !== '_') {
            chdir(__DIR__ . '/public');
            require __DIR__ . '/public/' . $pubHostMatch[1] . '.php';
            exit;
        }
        if ($pubHostPage !== '') {
            http_response_code(404);
            require __DIR__ . '/public/404.php';
            exit;
        }
    }
}

if ($uri === '/public/' || preg_match('#^/public/([a-z\-]+)/?$#', $uri, $pubMatch)) {
    $pubPage = $uri === '/public/' ? 'index' : $pubMatch[1];
    if ($uri !== '/public/' && substr($uri, -1) === '/' && $isReadRequest) {
        $redirectClean('/public/' . $pubPage);
    }
    if (is_file(__DIR__ . '/public/' . $pubPage . '.php') && $pubPage[0] !== '_') {
        chdir(__DIR__ . '/public');
        require __DIR__ . '/public/' . $pubPage . '.php';
        exit;
    }
}

// Standalone published dynamic form page (unique URL: /form?slug=... or /forms/<slug>).
if ($uri === '/form' || $uri === '/form/' || preg_match('#^/forms/([A-Za-z0-9_\-]+)/?$#', $uri)) {
    require __DIR__ . '/form.php';
    exit;
}
if ($uri === '/form.php' || preg_match('#^/forms/([A-Za-z0-9_\-]+)\.php$#', $uri)) {
    require __DIR__ . '/form.php';
    exit;
}

// Static assets on the local server: build-versioned URLs (?v=) are immutable, everything else
// revalidates by ETag, so a signed-in reload does not download every script and image again.
$staticTypes = ['css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'gif' => 'image/gif', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2'];
$staticExt = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
if ($isReadRequest && isset($staticTypes[$staticExt]) && strpos($uri, '..') === false && is_file(__DIR__ . $uri)) {
    $staticFile = __DIR__ . $uri;
    $staticEtag = '"' . dechex((int)filemtime($staticFile)) . '-' . dechex((int)filesize($staticFile)) . '"';
    header('Content-Type: ' . $staticTypes[$staticExt]);
    header('X-Content-Type-Options: nosniff');
    header('ETag: ' . $staticEtag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int)filemtime($staticFile)) . ' GMT');
    header(isset($_GET['v']) && $_GET['v'] !== '' ? 'Cache-Control: public, max-age=31536000, immutable' : 'Cache-Control: no-cache');
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $staticEtag) {
        http_response_code(304);
        exit;
    }
    header('Content-Length: ' . filesize($staticFile));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($staticFile);
    exit;
}

if ($uri !== '/' && file_exists(__DIR__ . $uri) && !is_dir(__DIR__ . $uri)) {
    return false;
}

if ($uri !== '/') {
    if (strpos($uri, '/public/') === 0) {
        chdir(__DIR__ . '/public');
        $_SERVER['SCRIPT_NAME'] = '/public/404.php';
        require __DIR__ . '/public/404.php';
    } else {
        require __DIR__ . '/404.php';
    }
    exit;
}

// 1st-Load Auto-Installer Redirect when deployed fresh on a server
$isInstalled = file_exists(__DIR__ . '/config/installed.lock') && file_exists(__DIR__ . '/config/database.php') && filesize(__DIR__ . '/config/database.php') > 50;
if (!$isInstalled) {
    header('Location: /setup');
    exit;
}

require __DIR__ . '/index.php';
