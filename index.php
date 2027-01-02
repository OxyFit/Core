<?php
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/analytics.php';

$lockFile = __DIR__ . '/config/installed.lock';
$configFile = __DIR__ . '/config/database.php';

if (!file_exists($lockFile) || !file_exists($configFile)) {
    header("Location: setup");
    exit;
}

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';
if (!checkDBConnection()) {
    renderDatabaseErrorPage();
    exit;
}
oxyfitEnforceHostPolicy(getDB(), 'app');
// Never serve a cached copy of the portal shell: after logout or session expiry the browser
// must re-ask the server, which renders the dashboard only for a live authenticated session.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
// Server-side authentication decision. When no valid session exists, the internal dashboard
// markup is not emitted at all (never a frontend-only redirect).
$serverAuthUser = getCurrentUser();
$authNoticeReason = '';
if (is_file(__DIR__ . '/config/installed.lock') && is_file(__DIR__ . '/config/database.php')) {
    require_once __DIR__ . '/includes/auth.php';
    $authNoticeReason = oxyfitAuthNoticeFromRequest();
    if ($authNoticeReason !== '') {
        $validNoticeReasons = oxyfitAuthNoticeReasons();
        if (!in_array($authNoticeReason, $validNoticeReasons, true)) $authNoticeReason = '';
        oxyfitClearAuthNotice();
    }
}
// Server-side root branding: title, subtitle, logo, favicon, icons, colors,
// footer/support/privacy/terms links, login background, legal copy, Google OAuth.
$hostInstitutionId = resolveInstitutionIdByHost(getDB(), 'inst_default');
$brand = getSiteBrandingConfig(getDB(), $hostInstitutionId ?: 'inst_default', false);
$esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
// Appearance preference (light | dark | system) is rendered server-side so the page never flashes the other theme.
$uiTheme = in_array($_COOKIE['oxyfit_theme'] ?? '', ['light', 'dark', 'system'], true) ? $_COOKIE['oxyfit_theme'] : 'light';
$srvRoleKey = $serverAuthUser ? (function_exists('normalizeRoleKey') ? normalizeRoleKey($serverAuthUser['role'] ?? '') : strtolower((string)($serverAuthUser['role'] ?? ''))) : '';
$srvRoleLabel = $serverAuthUser ? (function_exists('roleDisplayLabel') ? roleDisplayLabel($serverAuthUser['role'] ?? '') : ucfirst($srvRoleKey)) : '';
$googleSignInEnabled = !empty($brand['googleOAuthEnabled']);
$oidcSignInEnabled = !empty($brand['oidcEnabled']);
$oidcSignInLabel = trim((string)($brand['oidcProviderLabel'] ?? 'OpenID Connect')) ?: 'OpenID Connect';

// Demo host sign-in instructions (demo.oxyfit.app): shown only on the demo tenant host.
$isDemoHost = false;
try {
    $currentHostCtx = oxyfitResolveHostContext(getDB());
    $domainCfg = oxyfitDomainConfig();
    $isDemoHost = (($currentHostCtx['kind'] ?? '') === 'tenant' && ($currentHostCtx['host'] ?? '') === ($domainCfg['demoHost'] ?? ''));
} catch (Throwable $e) {}
$demoLoginHint = '';
if ($isDemoHost) {
    $envDemoHint = getenv('OXYFIT_DEMO_LOGIN_HINT');
    if ($envDemoHint !== false && trim((string)$envDemoHint) !== '') {
        $demoLoginHint = trim((string)$envDemoHint);
    } else {
        try {
            $cfgMapDemo = oxyfitLoadConfigMap(getDB());
            $demoLoginHint = trim((string)($cfgMapDemo['demoLoginHint'] ?? ''));
        } catch (Throwable $e) {}
    }
    if ($demoLoginHint === '') {
        $demoLoginHint = 'Demo workspace with sample data only. Sign in with the demo account shared by the OxyFit team, or request access at oxyfit.org/demo.';
    }
    $demoLoginHint = mb_substr($demoLoginHint, 0, 500);
}
?>
<!DOCTYPE html>
<html class="light" lang="en" data-theme="<?= $esc($uiTheme) ?>">

<head>
  <meta charset="utf-8" />
  <meta content="width=device-width, initial-scale=1.0" name="viewport" />
  <title id="html-title"><?= $esc($brand['appTitle']) ?> — Portal</title>
  <meta name="description" content="<?= $esc($brand['appTitle']) ?> — ERP Management Portal." />
  <meta name="theme-color" content="<?= $esc($brand['primaryColor']) ?>" />
  <link id="html-favicon" rel="icon" type="image/png" href="<?= $esc($brand['faviconUrl']) ?>" />
  <link rel="apple-touch-icon" id="html-app-icon" href="<?= $esc($brand['appIcon']) ?>" />

  <!-- Fonts & Icons -->
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet" />
  <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet" />

  <link href="assets/oxyfit-tokens.css?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>" rel="stylesheet" />
  <link href="styles.css?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>" rel="stylesheet" />
  <link href="assets/enterprise.css?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>" rel="stylesheet" />
  <link href="assets/app-shell.css?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>" rel="stylesheet" />
  <!-- Compiled Tailwind (tools/frontend). Loaded last to keep the cascade of the former Play CDN, which appended its styles after these sheets. -->
  <link href="assets/vendor/tailwind-app.css?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>" rel="stylesheet" />
  <!-- Glass layer after Tailwind so its targeted shell/overview rules are not reset by utility classes. -->
  <link href="assets/oxyfit-glass.css?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>" rel="stylesheet" />
  <!-- Dark theme (generated by tools/frontend/dark-theme.mjs); inert unless <html data-theme> selects it. -->
  <link href="assets/oxyfit-dark.css?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>" rel="stylesheet" />

  <!-- Vendored libraries (pinned versions and SRI hashes in assets/vendor/manifest.json) -->
  <script src="assets/vendor/qrcode.min.js?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>"></script>
  <!-- Loaded on demand (QR scanning, ID card capture, PDF export) with the same SRI hashes. -->
  <template id="oxy-vendor-scripts">
    <script data-vendor="jsQR" src="assets/vendor/jsQR.js" integrity="sha384-b5Ya4Bq3qCyz39m2ISh+4DxjAIljdeFwK/BsXLuj9gugaNwAcj/ia15fxNZL9Nlx"></script>
    <script data-vendor="html2canvas" src="assets/vendor/html2canvas.min.js" integrity="sha384-ZZ1pncU3bQe8y31yfZdMFdSpttDoPmOZg2wguVK9almUodir1PghgT0eY7Mrty8H"></script>
    <script data-vendor="html2pdf" src="assets/vendor/html2pdf.bundle.min.js" integrity="sha384-EaWTV/aVUkLz3tfwg3+5ycX7Q/d9ET9ruOKUgUuFIRUCfzHO1eo2J62a844iWPmY"></script>
  </template>
  <script src="assets/oxyfit-analytics.js?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>" defer></script>
<?= oxyfitRenderGtmHead('app') ?>
</head>

<body class="bg-slate-50 text-slate-900 font-sans antialiased min-h-screen" data-auth-notice="<?= htmlspecialchars($authNoticeReason, ENT_QUOTES, 'UTF-8') ?>">
<?= oxyfitRenderGtmNoscript('app') ?>
  <a href="#app-main-scroll" class="oxy-skip-link">Skip to main content</a>

  <!-- ========================================== -->
  <!-- VIEW 0: LOGIN VIEW (AUTHENTICATION)        -->
  <!-- ========================================== -->
  <div id="view-login" class="<?= $serverAuthUser ? 'hidden ' : '' ?>fixed inset-0 z-50 flex flex-col items-center justify-center p-4<?= ($brand['loginBackgroundUrl'] ?? '') !== '' ? ' has-login-bg' : '' ?>" style="<?= $serverAuthUser ? 'display:none;' : '' ?><?= ($brand['loginBackgroundUrl'] ?? '') !== '' ? '--login-bg-image:url(' . htmlspecialchars($brand['loginBackgroundUrl'], ENT_QUOTES, 'UTF-8') . ');' : '' ?>">
    <div class="bg-white/95 backdrop-blur-md w-full max-w-md rounded-xl shadow-2xl border border-slate-200 p-5 sm:p-8 space-y-6 oxy-login-card">
      <div class="flex flex-col items-center text-center space-y-2">
        <div id="login-logo-box" class="logo-display-full items-center justify-center mb-1<?= $brand['loginShowLogo'] ? ' flex' : ' hidden' ?>">
          <img id="login-logo" src="<?= $esc($brand['loginLogoUrl']) ?>" alt="<?= $esc($brand['loginTitle']) ?>" class="max-w-full max-h-full object-contain mx-auto" onerror="this.onerror=null; this.src='assets/oxyfit-icon.png';" />
        </div>
        <h1 id="login-title-wrap" class="font-extrabold text-2xl text-slate-900 tracking-tight flex items-center justify-center gap-2 text-center<?= $brand['loginShowTitle'] ? '' : ' hidden' ?>">
          <span id="login-app-title"><?= $esc($brand['loginTitle']) ?></span>
        </h1>
        <p id="login-subtitle" class="text-xs text-slate-500 font-medium text-center<?= ($brand['loginSubtitle'] !== '' && $brand['loginShowSubtitle']) ? '' : ' hidden' ?>"><?= $esc($brand['loginSubtitle']) ?></p>
        <span class="px-3.5 py-1 rounded-full text-[11px] font-semibold text-slate-600 bg-slate-100 border border-slate-200 shadow-sm mx-auto<?= $brand['loginShowVersion'] ? '' : ' hidden' ?>" id="login-app-version-line">v<?= htmlspecialchars(APP_VERSION) ?></span>
      </div>

      <form id="login-form" class="space-y-4" onsubmit="return false;">
<?php if ($isDemoHost): ?>
        <div id="login-demo-hint" role="note" class="p-3 rounded-xl bg-slate-50 border border-slate-200 text-slate-700 text-[11px] leading-relaxed text-center">
          <strong class="block text-slate-900 mb-0.5">Live demo workspace</strong>
          <?= $esc($demoLoginHint) ?>
        </div>
<?php endif; ?>
        <div id="inactivity-logout-alert" class="hidden p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs font-medium flex items-center gap-2">
          <span class="material-symbols-outlined text-base text-amber-600" aria-hidden="true">timer_off</span>
          <span data-auth-notice-text>Your session expired due to inactivity. Please sign in again.</span>
        </div>

        <div id="login-error" class="hidden p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-bold text-center">
          Invalid username or password.
        </div>

        <div id="login-reset-success" class="hidden p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-bold text-center"></div>

        <!-- Geolocation consent prompt for designated geofenced salespersons (shown only when required by server) -->
        <div id="login-geo-notice" class="hidden p-3 rounded-xl bg-sky-50 border border-sky-200 text-sky-900 text-xs space-y-2 text-left" role="alert">
          <div class="flex items-start gap-2">
            <span class="material-symbols-outlined text-base text-sky-700 shrink-0" aria-hidden="true">location_on</span>
            <div class="space-y-1">
              <p class="font-bold">Location verification required</p>
              <p id="login-geo-notice-text" class="text-[11px] leading-relaxed text-sky-800">Your account is designated for geofenced sales access. We only use your browser location at sign-in and for sensitive sales actions to confirm you are within your authorised location radius. Coordinates are validated server-side; the audit record keeps only an approximate position (about 100 m), which is cleared after 90 days. You can withdraw consent via your administrator.</p>
            </div>
          </div>
          <button type="button" id="btn-login-geo-consent" class="w-full py-2.5 bg-sky-600 hover:bg-sky-700 text-white font-bold text-[11px] rounded-lg shadow transition flex items-center justify-center gap-1.5">
            <span class="material-symbols-outlined text-sm" aria-hidden="true">my_location</span>
            <span>Allow location &amp; continue sign in</span>
          </button>
        </div>

        <!-- Shown after a location refusal: asks a manager for a time-limited sign-in exception -->
        <div id="login-geo-exception" class="hidden p-3 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-xs space-y-2 text-left">
          <p class="font-bold">Working away from your assigned location?</p>
          <p class="text-[11px] leading-relaxed">Ask your manager for a temporary sign-in exception. They will see the distance from your assigned location, not your exact position.</p>
          <label class="sr-only" for="login-geo-exception-reason">Reason for the exception</label>
          <textarea id="login-geo-exception-reason" rows="2" maxlength="500" class="w-full p-2 border border-amber-200 rounded-lg text-xs bg-white" placeholder="Reason, e.g. client visit at a partner gym"></textarea>
          <input type="hidden" id="login-geo-exception-validation">
          <button type="button" id="btn-login-geo-exception" onclick="oxyfitRequestGeoException()" class="w-full py-2 bg-amber-600 hover:bg-amber-700 text-white font-bold text-[11px] rounded-lg shadow transition">Request exception</button>
          <p id="login-geo-exception-status" class="hidden text-[11px] font-semibold" role="status"></p>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1" for="login-username">Username or Email</label>
          <input type="text" id="login-username" required autocomplete="username" placeholder="Enter your username"
            class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium text-slate-900 focus:ring-2 focus:ring-red-600 focus:bg-white focus:outline-none" />
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-700 mb-1" for="login-password">Password</label>
          <div class="relative">
            <input type="password" id="login-password" required autocomplete="current-password" placeholder="Enter your password"
              class="w-full px-3.5 py-2.5 pr-11 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium text-slate-900 focus:ring-2 focus:ring-red-600 focus:bg-white focus:outline-none" />
            <button type="button" id="btn-toggle-login-password" class="absolute inset-y-0 right-0 px-3 text-slate-500 hover:text-slate-800" aria-label="Show password" title="Show password">
              <span class="material-symbols-outlined text-base" id="icon-toggle-login-password">visibility</span>
            </button>
          </div>
        </div>

        <input type="hidden" id="login-form-token" value="" />
        <div class="hidden" aria-hidden="true"><input type="text" id="login-hp" name="website" tabindex="-1" autocomplete="off" /></div>
        <p class="hidden" id="login-form-token-error" role="alert"></p>

        <div id="login-mfa-wrap" class="hidden">
          <label class="block text-xs font-semibold text-slate-700 mb-1" for="login-mfa-code">Authentication code</label>
          <input type="text" id="login-mfa-code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" placeholder="6-digit MFA code"
            class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-mono font-medium text-slate-900 focus:ring-2 focus:ring-red-600 focus:bg-white focus:outline-none" />
          <input type="hidden" id="login-mfa-token" value="" />
          <p class="mt-1 text-[11px] text-slate-500">Enter the code from your authenticator app.</p>
        </div>

        <label class="flex items-center gap-2 cursor-pointer select-none">
          <input type="checkbox" id="login-remember" class="oxy-check" />
          <span class="text-xs font-medium text-slate-600">Remember me on this device</span>
        </label>

        <button type="submit" id="btn-login-submit"
          class="w-full py-3 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-xl shadow transition flex items-center justify-center gap-2">
          <span class="material-symbols-outlined text-sm">login</span>
          <span>Sign In to Portal</span>
        </button>

<?php if ($googleSignInEnabled || $oidcSignInEnabled): ?>
        <div class="pt-1 space-y-2">
          <div class="flex items-center gap-3 text-[10px] font-semibold uppercase tracking-wider text-slate-400">
            <span class="flex-1 border-t border-slate-200"></span>
            <span>or</span>
            <span class="flex-1 border-t border-slate-200"></span>
          </div>
<?php if ($googleSignInEnabled): ?>
          <button type="button" id="btn-google-login"
            class="w-full py-3 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold text-xs rounded-xl shadow-sm transition flex items-center justify-center gap-2">
            <svg viewBox="0 0 24 24" class="w-4 h-4 shrink-0" aria-hidden="true">
              <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.1z"/>
              <path fill="#34A853" d="M12 23c2.97 0 5.46-.99 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84A11 11 0 0 0 12 23z"/>
              <path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18A11 11 0 0 0 1 12c0 1.77.43 3.45 1.18 4.93l2.85-2.22.85-.62z"/>
              <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 9.03 1 6.36 2.21 4.47 4.06l3.37 2.72c.87-2.6 3.3-4.4 4.16-4.4z"/>
            </svg>
            <span>Continue with Google</span>
          </button>
<?php endif; ?>
<?php if ($oidcSignInEnabled): ?>
          <button type="button" id="btn-oidc-login"
            class="w-full py-3 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold text-xs rounded-xl shadow-sm transition flex items-center justify-center gap-2">
            <span class="material-symbols-outlined text-base text-indigo-600">fingerprint</span>
            <span>Continue with <?= $esc($oidcSignInLabel) ?></span>
          </button>
<?php endif; ?>
        </div>
<?php endif; ?>

        <div class="pt-1 text-center">
          <button type="button" id="link-forgot-password" class="text-[11px] font-semibold text-red-600 hover:text-red-700 underline-offset-2 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-600 rounded">
            Forgot password?
          </button>
        </div>

      </form>

      <!-- SELF-SERVICE: FORGOT PASSWORD REQUEST PANEL -->
      <div id="login-forgot-panel" class="hidden space-y-4">
        <div class="text-center space-y-1">
          <h2 class="font-bold text-base text-slate-900">Reset your password</h2>
          <p class="text-[11px] text-slate-500 leading-relaxed">Enter your username or email address and we will email you a secure link to reset your password.</p>
        </div>
        <div id="login-forgot-error" class="hidden p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-bold text-center"></div>
        <div id="login-forgot-success" class="hidden p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-bold text-center"></div>
        <form id="forgot-password-form" class="space-y-3" onsubmit="return false;">
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Username or Email</label>
            <input type="text" id="forgot-identifier" required autocomplete="username" placeholder="Enter your username or email"
              class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium text-slate-900 focus:ring-2 focus:ring-red-600 focus:bg-white focus:outline-none" />
          </div>
          <input type="hidden" id="forgot-form-token" value="" />
          <div class="hidden" aria-hidden="true"><input type="text" id="forgot-hp" name="website" tabindex="-1" autocomplete="off" /></div>
          <button type="submit" id="btn-forgot-submit"
            class="w-full py-3 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-xl shadow transition flex items-center justify-center gap-2">
            <span class="material-symbols-outlined text-sm">mail</span>
            <span>Send Reset Link</span>
          </button>
        </form>
        <button type="button" id="btn-forgot-back" class="w-full text-xs font-semibold text-slate-600 hover:text-slate-900 py-2 inline-flex items-center justify-center gap-1">
          <span class="material-symbols-outlined text-sm">arrow_back</span><span>Back to sign in</span>
        </button>
      </div>

      <!-- SELF-SERVICE: RESET PASSWORD WITH TOKEN (opened from email link ?reset_token=...) -->
      <div id="login-reset-panel" class="hidden space-y-4">
        <div class="text-center space-y-1">
          <h2 class="font-bold text-base text-slate-900">Set a new password</h2>
          <p class="text-[11px] text-slate-500 leading-relaxed">Choose a password of at least 6 characters with upper-case, lower-case and a number.</p>
        </div>
        <div id="login-reset-panel-error" class="hidden p-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-xs font-bold text-center"></div>
        <div id="login-reset-panel-success" class="hidden p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-bold text-center"></div>
        <form id="reset-token-form" class="space-y-3" onsubmit="return false;">
          <input type="hidden" id="reset-token-value" />
          <input type="hidden" id="reset-form-token" value="" />
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">New Password</label>
            <input type="password" id="reset-new-password" required minlength="6" autocomplete="new-password" placeholder="New password (min. 6 characters)"
              class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium text-slate-900 focus:ring-2 focus:ring-red-600 focus:bg-white focus:outline-none" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-slate-700 mb-1">Confirm New Password</label>
            <input type="password" id="reset-confirm-password" required minlength="6" autocomplete="new-password" placeholder="Re-enter new password"
              class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium text-slate-900 focus:ring-2 focus:ring-red-600 focus:bg-white focus:outline-none" />
          </div>
          <button type="submit" id="btn-reset-token-submit"
            class="w-full py-3 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-xl shadow transition flex items-center justify-center gap-2">
            <span class="material-symbols-outlined text-sm">lock_reset</span>
            <span>Update Password</span>
          </button>
        </form>
        <button type="button" id="btn-reset-back" class="w-full text-xs font-semibold text-slate-600 hover:text-slate-900 py-2 inline-flex items-center justify-center gap-1">
          <span class="material-symbols-outlined text-sm">arrow_back</span><span>Back to sign in</span>
        </button>
      </div>
    </div>

    <p id="legal-copy" class="<?= $brand['legalContent'] !== '' ? '' : 'hidden' ?> mt-2 w-full max-w-md text-center text-[10px] leading-relaxed text-white/70 px-2"><?= $esc($brand['legalContent']) ?></p>

    <p id="login-live-clock" class="oxy-login-clock" role="timer" aria-live="off" aria-label="Current time in UTC"><span id="login-live-clock-time">UTC <?= gmdate('Y-m-d H:i:s') ?></span></p>
  </div>

  <?php if ($serverAuthUser): ?>
  <!-- MAIN AUTHENTICATED STATIC SHELL WRAPPER (emitted only for a verified server-side session) -->
  <div id="app-wrapper" class="h-[100dvh] w-full overflow-hidden flex">

    <!-- MOBILE SIDEBAR BACKDROP -->
    <div id="mobile-sidebar-backdrop" onclick="toggleMobileSidebar(false)" class="hidden fixed inset-0 z-40 bg-slate-900/50 backdrop-blur-xs md:hidden"></div>

    <!-- ========================================== -->
    <!-- STATIC SIDEBAR NAVIGATION (DRAWER ON SM)   -->
    <!-- ========================================== -->
    <nav id="desktop-sidebar" aria-label="Primary navigation">
      <div class="oxy-sidebar-inner">
        <!-- Logo Header -->
        <div class="sidebar-header h-14 border-b border-slate-200 px-3 flex items-center justify-between shrink-0 gap-2">
          <div class="flex items-center gap-2 cursor-pointer group min-w-0 flex-1" id="sidebar-logo-container" role="button" tabindex="0" aria-label="Refresh portal data" title="Click to refresh portal data" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();this.click();}">
            <div id="sidebar-logo-box" class="sidebar-logo-slot shrink-0<?= $brand['sidebarShowLogo'] ? ' flex' : ' hidden' ?><?= !empty($brand['sidebarLogoIconOnly']) ? ' logo-display-icon' : ' logo-display-full' ?>">
              <img id="nav-logo" src="<?= $esc($brand['sidebarLogoUrl']) ?>" alt="<?= $esc($brand['sidebarTitle']) ?>" class="object-contain" onerror="this.onerror=null; this.src='assets/oxyfit-logo.png';" />
            </div>
            <div id="sidebar-title-group" class="min-w-0<?= (($brand['sidebarShowTitle'] || $brand['sidebarShowSubtitle']) && !($brand['sidebarShowLogo'] && empty($brand['sidebarLogoIconOnly']))) ? '' : ' hidden' ?>">
              <h1 id="sidebar-title-row" class="font-semibold text-[14px] tracking-tight text-slate-900 items-center gap-1.5 group-hover:text-red-600 transition truncate<?= $brand['sidebarShowTitle'] ? ' flex' : ' hidden' ?>">
                <span id="nav-app-title" class="truncate"><?= $esc($brand['sidebarTitle']) ?></span>
                <span id="app-version-badge" class="text-[9px] font-mono px-1.5 py-0.5 rounded-full border border-slate-200 bg-slate-50 text-slate-600 font-semibold shrink-0">v<?= htmlspecialchars(APP_VERSION) ?></span>
              </h1>
              <p class="text-[11px] text-slate-500 font-normal truncate<?= $brand['sidebarShowSubtitle'] ? '' : ' hidden' ?>" id="nav-app-subtitle"><?= $esc($brand['sidebarSubtitle']) ?></p>
            </div>
          </div>
          <button type="button" id="oxy-sidebar-pin" class="oxy-sidebar-pin" aria-controls="desktop-sidebar" aria-pressed="true" aria-label="Collapse navigation to icons" title="Collapse navigation to icons">
            <span class="material-symbols-outlined" aria-hidden="true">menu</span>
          </button>
        </div>

        <div class="sidebar-scroll-area oxy-sidebar-scroll" id="sidebar-scroll-area">

          <!-- OPERATIONAL CONSOLE (OPERATIONAL ROLES ONLY — HIDDEN FOR ROOT & ADMIN) -->
          <div id="operational-sidebar-nav" class="hidden space-y-0.5">
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1">Dashboard</div>
            <a href="#" data-tab="dashboard" id="nav-dashboard-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">dashboard</span>
              <span class="truncate">Dashboard</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2" data-crm-block>CRM &amp; Enquiries</div>
            <a href="#" data-tab="enquiries" id="nav-enquiries-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">handshake</span>
              <span class="truncate">Enquiries &amp; CRM</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Members &amp; Directory</div>
            <a href="#" data-tab="directory" id="nav-directory-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">groups</span>
              <span class="truncate term-members-label">Member Directory</span>
            </a>
            <a href="#" data-tab="belt-exam" id="nav-belt-exam-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">folder_copy</span>
              <span class="truncate">Applications Console</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Operations &amp; Classes</div>
            <a href="#" data-tab="attendance" id="nav-attendance-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">event_available</span>
              <span class="truncate term-attendance-label">Member Attendance</span>
            </a>
            <a href="#" data-tab="staff-attendance" id="nav-staff-attendance-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">work_history</span>
              <span class="truncate">Staff Attendance</span>
            </a>
            <a href="#" data-tab="kiosk" id="nav-kiosk-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">qr_code_scanner</span>
              <span class="truncate">QR Attendance Scan</span>
            </a>
            <a href="#" data-tab="schedule" id="nav-classes-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">calendar_month</span>
              <span class="truncate">Training Schedule</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Finance &amp; Payments</div>
            <a href="#" data-tab="financials" id="nav-financials-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">account_balance_wallet</span>
              <span class="truncate">Finance, Ledger &amp; Expenses</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Staff &amp; Branches</div>
            <a href="#" data-tab="branches" id="nav-branches-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">apartment</span>
              <span class="truncate">Branch Management</span>
            </a>
            <div id="bottom-manager-users-box" class="hidden">
              <a href="#" data-tab="manager-users" id="nav-manager-users-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
                <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">person</span>
                <span class="truncate">Staff Directory</span>
              </a>
            </div>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Support</div>
            <a href="#" data-tab="support" id="nav-ops-support-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">support_agent</span>
              <span class="truncate">Support Tickets</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Training &amp; Analytics</div>
            <a href="#" data-tab="forms" id="nav-ops-forms-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">dynamic_form</span>
              <span class="truncate">Form Builder</span>
            </a>
            <a href="#" data-tab="pt" id="nav-ops-pt-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">fitness_center</span>
              <span class="truncate">Personal Training</span>
            </a>
            <a href="#" data-tab="bmi" id="nav-ops-bmi-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">monitor_weight</span>
              <span class="truncate">BMI Analytics</span>
            </a>
          </div>

          <!-- CANDIDATE / MEMBER PORTAL (SEPARATE MEMBER SIDEBAR) -->
          <div id="member-sidebar-nav" class="hidden space-y-0.5">
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1">Member Portal</div>
            <a href="#" data-tab="member-portal" data-member-sec="profile" id="nav-member-profile-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">person</span>
              <span class="truncate">My Profile</span>
            </a>
            <a href="#" data-tab="member-portal" data-member-sec="fees" id="nav-member-fees-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">payments</span>
              <span class="truncate">Fees &amp; Payment</span>
            </a>
            <a href="#" data-tab="member-portal" data-member-sec="support" id="nav-member-support-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">support_agent</span>
              <span class="truncate">Support Cases</span>
            </a>
            <a href="#" data-tab="member-portal" data-member-sec="attendance" id="nav-member-attendance-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">calendar_month</span>
              <span class="truncate">Attendance &amp; Schedule</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Training &amp; Health</div>
            <a href="#" data-tab="member-portal" data-member-sec="training" id="nav-member-training-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">fitness_center</span>
              <span class="truncate">My Training</span>
            </a>
            <a href="#" data-tab="member-portal" data-member-sec="bmi" id="nav-member-bmi-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">monitor_weight</span>
              <span class="truncate">My BMI &amp; Progress</span>
            </a>
          </div>

          <!-- ADMINISTRATIVE & PLATFORM MODULES -->
          <div id="administrative-sidebar-section" class="hidden space-y-0.5">
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1">Dashboard</div>
            <a href="#" data-tab="admin-dashboard" id="nav-admin-dashboard-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">analytics</span>
              <span class="truncate">Administration Overview</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2" data-crm-block>CRM &amp; Enquiries</div>
            <a href="#" data-tab="enquiries" id="nav-admin-enquiries-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">handshake</span>
              <span class="truncate">Enquiries &amp; CRM</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Training &amp; Forms</div>
            <a href="#" data-tab="forms" id="nav-admin-forms-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">dynamic_form</span>
              <span class="truncate">Form Builder</span>
            </a>
            <a href="#" data-tab="pt" id="nav-admin-pt-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">fitness_center</span>
              <span class="truncate">Personal Training</span>
            </a>
            <a href="#" data-tab="bmi" id="nav-admin-bmi-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">monitor_weight</span>
              <span class="truncate">BMI Analytics</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Configuration &amp; Branding</div>
            <a href="#" data-tab="admin-settings" data-admin-sec="branches" id="nav-admin-branches-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">apartment</span>
              <span class="truncate">Multi-Branch Management</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="branding" id="nav-admin-branding-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">palette</span>
              <span class="truncate">Core Branding & Config</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="oidc" id="nav-admin-oidc-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">fingerprint</span>
              <span class="truncate">OIDC / Google Sign-In</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="ecosystem-id" id="nav-admin-ecosystem-id-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">tag</span>
              <span class="truncate">Ecosystem ID Variables</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Staff &amp; Users</div>
            <a href="#" data-tab="admin-settings" data-admin-sec="rbac" id="nav-admin-rbac-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">verified_user</span>
              <span class="truncate">RBAC Policy</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="users" id="nav-admin-users-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">manage_accounts</span>
              <span class="truncate">User Management</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="approvals" id="nav-admin-approvals-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">how_to_reg</span>
              <span class="truncate">Member Approvals</span>
              <span id="nav-admin-approvals-badge" class="hidden ml-auto text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-800 border border-amber-200">0</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Communication</div>
            <a href="#" data-tab="admin-settings" data-admin-sec="smtp" id="nav-admin-smtp-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">mail</span>
              <span class="truncate">Email & SMTP Config</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="whatsapp" id="nav-admin-whatsapp-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="w-5 h-5 inline-flex items-center justify-center shrink-0 text-emerald-600" aria-hidden="true">
                <svg viewBox="0 0 24 24" class="w-4 h-4 fill-current"><path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91 0-2.65-1.03-5.14-2.9-7.01A9.816 9.816 0 0 0 12.04 2m5.81 13.99c-.24.68-1.41 1.31-1.96 1.39-.51.08-1.15.11-1.85-.12-.43-.14-.98-.32-1.69-.63-2.98-1.29-4.92-4.29-5.07-4.49-.15-.2-1.21-1.61-1.21-3.07 0-1.46.76-2.18 1.03-2.48.27-.3.59-.37.79-.37.2 0 .4 0 .57.01.18.01.43-.07.67.51.25.6.84 2.05.91 2.2.07.15.12.33.02.53-.1.2-.15.32-.3.5-.15.17-.31.38-.44.51-.15.15-.3.31-.13.61.17.3.77 1.27 1.65 2.06 1.13 1.01 2.09 1.32 2.39 1.47.3.15.48.13.66-.08.18-.2.75-.87.95-1.17.2-.3.4-.25.67-.15.27.1 1.72.81 2.01.96.3.15.49.22.56.34.08.12.08.69-.16 1.37Z"/></svg>
              </span>
              <span class="truncate">WhatsApp Config</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="templates" id="nav-admin-templates-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">article</span>
              <span class="truncate">Message Templates</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="notifications" id="nav-admin-notifications-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">notifications_active</span>
              <span class="truncate">Notification Center</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="workflows" id="nav-admin-workflows-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">account_tree</span>
              <span class="truncate">Workflow Automation</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Finance &amp; Payments</div>
            <a href="#" data-tab="admin-settings" data-admin-sec="plans" id="nav-admin-plans-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">sell</span>
              <span class="truncate">Plans &amp; Fees</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="pricing" id="nav-admin-pricing-link" data-pricing-nav="1" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">request_quote</span>
              <span class="truncate">Platform Pricing</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="subscription" id="nav-admin-subscription-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">autorenew</span>
              <span class="truncate">Organisation Subscription</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="payments" id="nav-admin-payments-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">credit_card</span>
              <span class="truncate">Payment Gateway</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="tax" id="nav-admin-tax-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">gavel</span>
              <span class="truncate">Tax &amp; Legal</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="referrals" id="nav-admin-referrals-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">handshake</span>
              <span class="truncate">Referrals &amp; Sales</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="bank" id="nav-admin-bank-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">account_balance</span>
              <span class="truncate">Bank & Payment Details</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="orders" id="nav-admin-orders-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">fact_check</span>
              <span class="truncate">Payment Verification</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">Support &amp; Bug Tracker</div>
            <a href="#" data-tab="admin-settings" data-admin-sec="support" id="nav-admin-support-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">support_agent</span>
              <span class="truncate">Support Tickets</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="bug-tracker" id="nav-admin-bug-tracker-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">bug_report</span>
              <span class="truncate">Bug Tracker</span>
              <span id="nav-admin-bug-tracker-badge" class="hidden ml-auto text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-red-100 text-red-700 border border-red-200">0</span>
            </a>
            <div class="sidebar-section-label root-only-nav text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">System Operations</div>
            <a href="#" data-tab="admin-settings" data-admin-sec="alerts" id="nav-admin-alerts-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">notifications_active</span>
              <span class="truncate">Notifications &amp; Alerts</span>
            </a>
            <div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2">System Administration</div>
            <a href="#" data-tab="admin-settings" data-admin-sec="deployment" id="nav-admin-deployment-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">rocket_launch</span>
              <span class="truncate">Deployment &amp; Upgrades</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="exports" id="nav-admin-exports-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">download</span>
              <span class="truncate">Data Export Center</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="logs" id="nav-admin-logs-link" class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">assignment</span>
              <span class="truncate">System & Audit Logs</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="demo-data" id="nav-admin-demo-data-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">dataset</span>
              <span class="truncate">Demo Data Management</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="security" id="nav-admin-security-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px]">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">shield_lock</span>
              <span class="truncate">Security Policy</span>
            </a>
            <a href="#" data-tab="admin-settings" data-admin-sec="danger" id="nav-admin-danger-link" class="sidebar-nav-item root-only-nav flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px] text-red-700 hover:bg-red-50">
              <span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-red-600">warning</span>
              <span class="truncate">Danger Zone (Wipe)</span>
            </a>
          </div>

        </div>

        <a href="javascript:void(0)" id="sidebar-report-bug-btn" onclick="event.preventDefault(); openBugReportWizard(); return false;" class="block border-t border-slate-200 shrink-0 py-2.5 px-2 text-center group hover:bg-red-50 transition-colors">
          <span class="flex items-center justify-center gap-1.5 text-[11px] font-semibold text-red-600 group-hover:text-red-700 transition-colors">
            <span class="material-symbols-outlined text-sm">bug_report</span>
            <span class="report-bug-label">Report a Bug</span>
          </span>
        </a>
      </div>
    </nav>

    <!-- ========================================== -->
    <!-- RIGHT APP COLUMN: STATIC HEADER + SCROLL   -->
    <!-- ========================================== -->
    <div id="app-main-column" class="flex-1 flex flex-col min-w-0 h-full overflow-hidden">

      <!-- MOBILE STATIC HEADER (H-14) -->
      <header class="md:hidden shrink-0 z-30 bg-white border-b border-slate-200 px-2.5 sm:px-3 h-14 flex items-center justify-between gap-1.5 sm:gap-2 oxy-mobile-header">
        <div class="flex items-center gap-2 shrink-0">
          <div id="mobile-brand-box" class="flex items-center gap-1.5 bg-white p-1 rounded-xl border border-slate-200 shadow-sm cursor-pointer h-9<?= ($brand['mobileShowLogo'] || $brand['mobileShowTitle']) ? '' : ' hidden' ?>" role="button" tabindex="0" aria-label="Go to home" onclick="goHome()" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();goHome();}">
            <img id="mobile-nav-logo" src="<?= $esc($brand['mobileLogoUrl']) ?>" alt="<?= $esc($brand['mobileTitle']) ?>" class="w-6 h-6 object-contain<?= $brand['mobileShowLogo'] ? '' : ' hidden' ?>" onerror="this.onerror=null; this.src='assets/oxyfit-icon.png';" />
            <span id="mobile-nav-title" class="font-bold text-xs text-slate-900 pr-1 truncate max-w-[110px]<?= $brand['mobileShowTitle'] ? '' : ' hidden' ?>"><?= $esc($brand['mobileTitle']) ?></span>
          </div>
        </div>

        <div class="modern-search-wrapper flex-1 relative">
          <input id="mobile-search-input" type="text" placeholder="Search..." class="input-with-icon input-with-icon-right w-full h-9 bg-slate-100 border border-slate-200 text-xs font-medium rounded-xl" />
          <span class="material-symbols-outlined absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-400 text-base pointer-events-none">search</span>
          <button id="mobile-search-clear-btn" class="search-clear-btn hidden absolute right-1.5 top-1/2 -translate-y-1/2" type="button" title="Clear search">
            <span class="material-symbols-outlined text-xs font-bold">close</span>
          </button>
          <div id="mobile-search-dropdown" class="hidden absolute left-0 right-0 top-full mt-1.5 bg-white rounded-xl shadow-2xl border border-slate-200 py-3 z-50 max-h-80 overflow-y-auto text-xs"></div>
        </div>

        <div id="mobile-header-actions" class="flex items-center gap-1.5 shrink-0 ml-auto relative">
          <button type="button" class="oxy-theme-toggle h-9 w-9 rounded-xl bg-slate-100 text-slate-700 border border-slate-200 flex items-center justify-center" data-theme-toggle aria-label="Switch to dark theme" title="Switch to dark theme">
            <span class="material-symbols-outlined text-lg" aria-hidden="true">dark_mode</span>
          </button>
          <button onclick="openPendingAdmissionsModal()" id="mobile-admissions-btn" aria-label="Pending admission applications" title="Pending admissions" class="hidden relative h-9 w-9 rounded-xl bg-red-50 text-red-600 border border-red-200 flex items-center justify-center shrink-0">
            <span class="material-symbols-outlined text-lg" aria-hidden="true">how_to_reg</span>
            <span id="mobile-admissions-badge" class="absolute -top-1.5 -right-1.5 min-w-[16px] h-4 px-1 inline-flex items-center justify-center bg-red-600 text-white font-mono text-[9px] font-bold rounded-full leading-none">0</span>
          </button>
          <button id="mobile-profile-btn" class="h-9 w-9 rounded-xl bg-slate-100 text-slate-700 border border-slate-200 flex items-center justify-center" title="Profile & Sign Out">
            <span class="material-symbols-outlined text-lg">account_circle</span>
          </button>
        </div>
      </header>

      <!-- DESKTOP / TABLET HEADER: search left, branch selector + notifications + help + profile right. No page title, no breadcrumbs. -->
      <header class="hidden md:flex shrink-0 z-40 oxy-app-header">
        <div class="oxy-header-inner">
          <div id="oxy-header-left" class="oxy-header-left">
            <div class="modern-search-wrapper oxy-header-search" role="search">
              <span class="material-symbols-outlined oxy-header-search-icon" aria-hidden="true">search</span>
              <input id="global-search-input" type="search" placeholder="Search records and pages…" class="modern-search-input" aria-label="Search records and pages" autocomplete="off" />
              <button id="global-search-clear-btn" class="search-clear-btn hidden" type="button" title="Clear search" aria-label="Clear search">
                <span class="material-symbols-outlined" aria-hidden="true">close</span>
              </button>
              <div id="global-search-results-dropdown" class="hidden oxy-search-panel"></div>
            </div>
          </div>

          <div id="oxy-header-right" class="oxy-header-right">
            <div class="oxy-branch-control">
              <span class="material-symbols-outlined oxy-branch-icon" aria-hidden="true">apartment</span>
              <select id="header-branch-switcher" onchange="switchBranchContext(this.value)" class="oxy-branch-switcher" title="Active branch scope" aria-label="Active branch scope">
                <option value="all">All Branches</option>
              </select>
            </div>

            <div id="header-right-actions" class="oxy-header-actions">
              <button type="button" class="oxy-header-icon-btn oxy-theme-toggle" data-theme-toggle aria-label="Switch to dark theme" title="Switch to dark theme">
                <span class="material-symbols-outlined" aria-hidden="true">dark_mode</span>
              </button>
              <button id="admin-profile-btn" type="button" class="oxy-profile-btn" aria-haspopup="menu" aria-expanded="false" aria-label="Account menu">
                <span class="material-symbols-outlined oxy-profile-avatar" aria-hidden="true">account_circle</span>
                <span class="oxy-profile-meta">
                  <span class="oxy-profile-name" id="header-user-display">admin</span>
                  <span id="header-role-badge" class="role-badge role-<?= $esc($srvRoleKey ?: 'staff') ?>"><?= $esc($srvRoleLabel) ?></span>
                </span>
                <span class="material-symbols-outlined oxy-profile-caret" aria-hidden="true">expand_more</span>
              </button>

              <!-- PROFILE DROPDOWN -->
              <div id="admin-profile-dropdown" class="hidden oxy-profile-dropdown" role="menu">
                <div class="oxy-profile-dropdown-head">
                  <div class="oxy-profile-dropdown-name" id="dropdown-user-name">OxyFit Administrator</div>
                  <div class="oxy-profile-dropdown-email" id="dropdown-user-email">admin@oxyfit.org</div>
                  <div class="mt-1"><span id="dropdown-user-role-badge" class="role-badge role-<?= $esc($srvRoleKey ?: 'staff') ?>"><?= $esc($srvRoleLabel) ?></span></div>
                </div>
                <a href="#" id="menu-view-profile" class="oxy-profile-menu-item" role="menuitem">
                  <span class="material-symbols-outlined" aria-hidden="true">person</span><span>View Profile</span>
                </a>
                <a href="#" id="menu-reset-password" class="oxy-profile-menu-item" role="menuitem">
                  <span class="material-symbols-outlined" aria-hidden="true">lock_reset</span><span>Change Password</span>
                </a>
                <div class="oxy-theme-choice" role="group" aria-label="Appearance">
                  <span class="oxy-theme-choice-label">Appearance</span>
                  <div class="oxy-theme-choice-options">
                    <button type="button" data-theme-choice="light" aria-pressed="false"><span class="material-symbols-outlined" aria-hidden="true">light_mode</span>Light</button>
                    <button type="button" data-theme-choice="dark" aria-pressed="false"><span class="material-symbols-outlined" aria-hidden="true">dark_mode</span>Dark</button>
                    <button type="button" data-theme-choice="system" aria-pressed="false"><span class="material-symbols-outlined" aria-hidden="true">contrast</span>System</button>
                  </div>
                </div>
                <a href="#" id="menu-dropdown-logout" onclick="event.preventDefault(); triggerLogout();" class="oxy-profile-menu-item is-danger" role="menuitem">
                  <span class="material-symbols-outlined" aria-hidden="true">logout</span><span>Sign Out</span>
                </a>
              </div>
            </div>
          </div>
        </div>
      </header>

    <!-- MAIN SCROLLABLE CONTAINERED VIEWPORT -->
    <main id="app-main-scroll" class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden w-full">
      <div class="w-full max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-5 space-y-5">

      <!-- GLOBAL NON-BLOCKING DATA LOAD ERROR BANNER -->
      <div id="dashboard-error-banner" class="hidden p-4 rounded-xl bg-red-50 border border-red-200 text-red-800 flex items-center justify-between gap-4 text-xs">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600">error</span>
          <div>
            <strong class="font-bold block">Data Synchronization Warning</strong>
            <span id="dashboard-error-text">Unable to refresh data from the server.</span>
          </div>
        </div>
        <button type="button" onclick="retryLoadAllData()" class="px-3.5 py-1.5 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-lg shrink-0">Retry</button>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 0: ADMIN OVERVIEW & TENANT CARDS    -->
      <!-- ========================================== -->
      <div id="view-admin-dashboard" class="tab-content hidden space-y-5">
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4" id="admin-kpi-grid">
          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-teal-300 transition min-h-[118px] h-full flex flex-col justify-between" id="dash-kpi-branches-card" role="button" tabindex="0" onclick="openDashboardMetric('branches')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('branches');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Branches</span>
              <span class="w-8 h-8 rounded-xl bg-teal-50 text-teal-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">apartment</span></span>
            </div>
            <h3 id="adm-kpi-total-branches" class="text-2xl font-bold text-slate-900">0</h3>
            <p class="text-[11px] text-slate-500">Active &amp; Inactive Centers</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-blue-300 transition min-h-[118px] h-full flex flex-col justify-between" id="dash-kpi-students-card" role="button" tabindex="0" onclick="openDashboardMetric('members')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('members');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider" data-term="member_plural">Members</span>
              <span class="w-8 h-8 rounded-xl bg-blue-50 text-blue-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">school</span></span>
            </div>
            <h3 id="adm-kpi-total-students" class="text-2xl font-bold text-slate-900">0</h3>
            <p id="adm-kpi-students-sub" class="text-[11px] text-slate-500">0 Active • 0 Inactive</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-purple-300 transition min-h-[118px] h-full flex flex-col justify-between" id="dash-kpi-staff-card" role="button" tabindex="0" onclick="openDashboardMetric('staff')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('staff');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Staff</span>
              <span class="w-8 h-8 rounded-xl bg-purple-50 text-purple-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">person</span></span>
            </div>
            <h3 id="adm-kpi-total-staff" class="text-2xl font-bold text-slate-900">0</h3>
            <p id="adm-kpi-staff-sub" class="text-[11px] text-slate-500">0 Active Staff</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-emerald-300 transition min-h-[118px] h-full flex flex-col justify-between financial-sensitive-ui income-sensitive-ui" id="dash-kpi-revenue-card" data-income-card role="button" tabindex="0" onclick="openDashboardMetric('revenue')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('revenue');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-emerald-700 uppercase tracking-wider">Total Income</span>
              <span class="w-8 h-8 rounded-xl bg-emerald-50 text-emerald-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">account_balance_wallet</span></span>
            </div>
            <h3 id="adm-kpi-total-revenue" class="text-2xl font-bold text-emerald-700">—</h3>
            <p id="adm-kpi-revenue-sub" class="text-[11px] text-slate-500">Lifetime verified income</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-red-300 transition min-h-[118px] h-full flex flex-col justify-between financial-sensitive-ui" id="dash-kpi-expenses-card" role="button" tabindex="0" onclick="openDashboardMetric('expenses')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('expenses');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-red-700 uppercase tracking-wider">Expenses</span>
              <span class="w-8 h-8 rounded-xl bg-red-50 text-red-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">shopping_bag</span></span>
            </div>
            <h3 id="adm-kpi-total-expenses" class="text-2xl font-bold text-red-600">—</h3>
            <p id="adm-kpi-expenses-sub" class="text-[11px] text-slate-500">Ops &amp; Payroll</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-amber-300 transition min-h-[118px] h-full flex flex-col justify-between financial-sensitive-ui" id="dash-kpi-dues-card" role="button" tabindex="0" onclick="openDashboardMetric('dues')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('dues');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-amber-700 uppercase tracking-wider">Dues</span>
              <span class="w-8 h-8 rounded-xl bg-amber-50 text-amber-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">pending_actions</span></span>
            </div>
            <h3 id="adm-kpi-outstanding-dues" class="text-2xl font-bold text-amber-600">—</h3>
            <p id="adm-kpi-dues-sub" class="text-[11px] text-slate-500">Unpaid Balances</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-emerald-300 transition min-h-[118px] h-full flex flex-col justify-between" id="dash-kpi-attendance-card" role="button" tabindex="0" onclick="openDashboardMetric('attendance')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('attendance');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Attendance</span>
              <span class="w-8 h-8 rounded-xl bg-emerald-50 text-emerald-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">event_available</span></span>
            </div>
            <h3 id="adm-kpi-attendance-rate" class="text-2xl font-bold text-emerald-700">0%</h3>
            <p id="adm-kpi-attendance-sub" class="text-[11px] text-slate-500">0 Present Today</p>
          </div>

          <div class="root-only-nav p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-rose-300 transition min-h-[118px] h-full flex flex-col justify-between" id="dash-kpi-tickets-card" role="button" tabindex="0" onclick="openDashboardMetric('tickets')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('tickets');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Support Tickets</span>
              <span class="w-8 h-8 rounded-xl bg-rose-50 text-rose-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">support_agent</span></span>
            </div>
            <h3 id="adm-kpi-open-tickets" class="text-2xl font-bold text-slate-900">0</h3>
            <p class="text-[11px] text-slate-500">Open &amp; Active Queries</p>
          </div>
        </div>

        <!-- Fee/payment detail lives in Financials — dashboard keeps a single KPI strip only. -->
        <div id="admin-finance-breakdown" class="hidden" aria-hidden="true">
          <span id="adm-fin-upcoming"></span><span id="adm-fin-upcoming-sub"></span>
          <span id="adm-fin-advance"></span><span id="adm-fin-advance-sub"></span>
          <span id="adm-fin-due"></span><span id="adm-fin-due-sub"></span>
          <span id="adm-fin-paid"></span><span id="adm-fin-paid-sub"></span>
          <span id="adm-fin-history-count"></span>
          <tbody id="adm-fin-history-body" class="hidden"></tbody>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 1: OPERATIONAL DASHBOARD VIEW       -->
      <!-- ========================================== -->
      <div id="view-dashboard" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
          <button data-perm="financials:create" class="open-record-payment-modal action-btn-write px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-xs rounded-xl shadow transition flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm">payments</span>
            <span>Record Payment</span>
          </button>
          <button data-perm="students:create" class="open-add-student-modal action-btn-write px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-xl shadow transition flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm">person_add</span>
            <span>Register Member</span>
          </button>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 items-stretch" id="main-dash-stats-grid">
          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-blue-300 transition min-h-[120px] h-full flex flex-col justify-between" id="stat-total-students-card" role="button" tabindex="0" onclick="openDashboardMetric('members')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('members');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider term-members-plural">Total Members</span>
              <span class="w-8 h-8 rounded-xl bg-blue-50 text-blue-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">groups</span></span>
            </div>
            <h3 id="stat-total-students" class="text-2xl font-bold text-slate-900">0</h3>
            <p id="stat-total-students-sub" class="text-[11px] text-slate-500">Active Profiles</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-emerald-300 transition min-h-[120px] h-full flex flex-col justify-between" id="stat-attendance-card" role="button" tabindex="0" onclick="openDashboardMetric('attendance')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('attendance');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Today's Attendance</span>
              <span class="w-8 h-8 rounded-xl bg-emerald-50 text-emerald-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">fact_check</span></span>
            </div>
            <h3 id="stat-attendance-rate" class="text-2xl font-bold text-slate-900">0%</h3>
            <p id="stat-attendance-counts" class="text-[11px] text-slate-500 font-medium">
              <span class="text-emerald-700 font-semibold" id="stat-present-count">0 Present</span> •
              <span class="text-red-600 font-semibold" id="stat-absent-count">0 Absent</span>
            </p>
          </div>

          <div class="module-admissions-only p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-indigo-300 transition min-h-[120px] h-full flex flex-col justify-between" id="stat-new-admissions-card" role="button" tabindex="0" onclick="openDashboardMetric('admissions')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('admissions');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">New Admissions</span>
              <span class="w-8 h-8 rounded-xl bg-indigo-50 text-indigo-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">person_add</span></span>
            </div>
            <h3 id="stat-new-admissions" class="text-2xl font-bold text-indigo-700">0</h3>
            <p class="text-[11px] text-slate-500">Enrolled This Month</p>
          </div>

          <div class="module-admissions-only p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-red-400 transition min-h-[120px] h-full flex flex-col justify-between" id="stat-pending-admissions-card" role="button" tabindex="0" onclick="openDashboardMetric('pendingAdmissions')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('pendingAdmissions');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Pending Admissions</span>
              <span class="w-8 h-8 rounded-xl bg-amber-50 text-amber-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">pending_actions</span></span>
            </div>
            <h3 id="stat-pending-admissions" class="text-2xl font-bold text-amber-600">0</h3>
            <p class="text-[11px] text-slate-500 font-medium">Applications To Verify</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-emerald-300 transition min-h-[120px] h-full flex flex-col justify-between financial-sensitive-ui income-sensitive-ui" id="stat-revenue-card" data-income-card role="button" tabindex="0" onclick="openDashboardMetric('revenue')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('revenue');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-emerald-700 uppercase tracking-wider">Verified Income</span>
              <span class="w-8 h-8 rounded-xl bg-emerald-50 text-emerald-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">payments</span></span>
            </div>
            <h3 id="stat-monthly-revenue" class="text-2xl font-bold text-emerald-700">—</h3>
            <p class="text-[11px] text-slate-500">Verified received payments</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-red-300 transition min-h-[120px] h-full flex flex-col justify-between financial-sensitive-ui" id="stat-dues-card" role="button" tabindex="0" onclick="openDashboardMetric('dues')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('dues');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-red-700 uppercase tracking-wider">Pending Dues</span>
              <span class="w-8 h-8 rounded-xl bg-red-50 text-red-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">account_balance_wallet</span></span>
            </div>
            <h3 id="stat-total-dues-display" class="text-2xl font-bold text-red-600">—</h3>
            <p class="text-[11px] text-slate-500">Outstanding Balances</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-amber-300 transition min-h-[120px] h-full flex flex-col justify-between module-exams-only" id="stat-belt-card" role="button" tabindex="0" onclick="openDashboardMetric('exams')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('exams');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider term-exam-label">Exam Candidates</span>
              <span class="w-8 h-8 rounded-xl bg-amber-50 text-amber-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">military_tech</span></span>
            </div>
            <h3 id="stat-belt-candidates" class="text-2xl font-bold text-slate-900">0 Ready</h3>
            <p class="text-[11px] text-slate-500">Pending Assessments</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-violet-300 transition min-h-[120px] h-full flex flex-col justify-between" id="stat-enquiries-card" role="button" tabindex="0" onclick="openDashboardMetric('enquiries')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('enquiries');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Open Enquiries</span>
              <span class="w-8 h-8 rounded-xl bg-violet-50 text-violet-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">handshake</span></span>
            </div>
            <h3 id="stat-open-enquiries" class="text-2xl font-bold text-slate-900">0</h3>
            <p class="text-[11px] text-slate-500">CRM pipeline leads</p>
          </div>

          <div class="p-4 rounded-xl bg-white border border-slate-200 shadow-sm cursor-pointer hover:border-rose-300 transition min-h-[120px] h-full flex flex-col justify-between" id="stat-support-card" role="button" tabindex="0" onclick="openDashboardMetric('support')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDashboardMetric('support');}">
            <div class="flex items-center justify-between gap-2">
              <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Open Support</span>
              <span class="w-8 h-8 rounded-xl bg-rose-50 text-rose-600 inline-flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-[18px]">support_agent</span></span>
            </div>
            <h3 id="stat-open-tickets" class="text-2xl font-bold text-slate-900">0</h3>
            <p class="text-[11px] text-slate-500">Active Member Queries</p>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE: CRM ENQUIRIES & FOLLOW-UPS         -->
      <!-- ========================================== -->
      <div id="view-enquiries" class="tab-content hidden space-y-5">
        <div class="oxy-page-header">
          <div>
            <h2 class="oxy-page-title text-base font-semibold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-violet-600">handshake</span><span>Enquiries &amp; CRM</span></h2>
            <p class="oxy-page-sub text-xs text-slate-500">Track every lead from first contact through follow-ups to a converted member.</p>
          </div>
          <div class="oxy-page-header-actions">
            <button type="button" data-perm="enquiries:create" onclick="openEnquiryCreateModal()" class="action-btn-write px-4 py-2 bg-violet-600 hover:bg-violet-700 text-white font-semibold text-xs rounded-xl shadow transition flex items-center gap-1.5">
              <span class="material-symbols-outlined text-sm">person_add</span>
              <span>New Enquiry</span>
            </button>
          </div>
        </div>
        <div id="enquiry-pipeline-cards" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3"></div>
        <div class="bg-white border border-slate-200 rounded-2xl shadow-sm overflow-hidden">
          <div class="p-3 border-b border-slate-100 flex flex-col sm:flex-row gap-2 sm:items-center justify-between">
            <input type="search" id="enquiry-search" placeholder="Search name, phone, email, ID…" class="w-full sm:max-w-xs text-xs px-3 py-2 rounded-xl border border-slate-200" oninput="renderEnquiriesTable()" />
            <select id="enquiry-status-filter" class="text-xs px-3 py-2 rounded-xl border border-slate-200" onchange="renderEnquiriesTable()">
              <option value="">All statuses</option>
              <option value="new">New</option>
              <option value="follow_up">Follow-up</option>
              <option value="in_progress">In Progress</option>
              <option value="interested">Interested</option>
              <option value="converted">Converted</option>
              <option value="lost">Lost</option>
            </select>
          </div>
          <div class="table-scroll-container">
            <table class="w-full text-left text-xs oxy-data-table">
              <thead class="bg-slate-50 text-slate-500 uppercase tracking-wider text-[10px]">
                <tr>
                  <th class="px-4 py-3 font-semibold">ID</th>
                  <th class="px-4 py-3 font-semibold">Name</th>
                  <th class="px-4 py-3 font-semibold">Contact</th>
                  <th class="px-4 py-3 font-semibold">Interest</th>
                  <th class="px-4 py-3 font-semibold">Status</th>
                  <th class="px-4 py-3 font-semibold">Follow-up</th>
                  <th class="px-4 py-3 font-semibold">Owner</th>
                  <th class="px-4 py-3 font-semibold text-right">Actions</th>
                </tr>
              </thead>
              <tbody id="enquiries-table-body" class="divide-y divide-slate-100"></tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 2: STUDENT ATTENDANCE TRACKER       -->
      <!-- ========================================== -->
      <div id="view-attendance" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
          <button id="mark-all-present-btn" data-perm="attendance:create" class="action-btn-write px-3 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-xs rounded-xl transition flex items-center gap-1">
            <span class="material-symbols-outlined text-sm">done_all</span>
            <span>Mark All Present</span>
          </button>
          <button id="send-holiday-notice-btn" data-perm="attendance:manage" onclick="openHolidayNoticeModal()" class="action-btn-write px-3 py-2 bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 font-semibold text-xs rounded-xl transition flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm text-amber-600">beach_access</span>
            <span>Holiday Notice</span>
          </button>
          <button id="export-attendance-csv" class="px-3 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-xl shadow transition flex items-center gap-1">
            <span class="material-symbols-outlined text-sm">download</span>
            <span>Export CSV</span>
          </button>
        </div>

        <div class="p-4 rounded-2xl bg-white border border-slate-200 shadow-sm flex flex-col xl:flex-row xl:items-center justify-between gap-4">
          <div class="flex items-center gap-2.5 w-full xl:w-auto min-w-0 flex-wrap">
            <div class="flex items-center gap-1.5">
              <label class="text-xs font-bold text-slate-600">Date:</label>
              <input type="date" id="attendance-date" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-800" />
              <button id="btn-attendance-today" type="button" class="px-2.5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold text-xs rounded-xl border border-slate-200 transition">Today</button>
            </div>
            <div class="relative flex-1 sm:w-56">
              <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-base pointer-events-none">search</span>
              <input type="text" id="attendance-search-input" placeholder="Search member name or ID..." class="input-with-icon w-full pr-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium" />
            </div>
            <select id="attendance-belt-filter" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700">
              <option value="all" data-term="level" data-term-tpl="All {term}s">All Levels</option>
            </select>
            <select id="attendance-branch-filter" onchange="renderAttendance()" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold text-slate-700">
              <option value="all">All Branches</option>
            </select>
          </div>

          <div class="flex items-center gap-2 text-xs font-bold xl:shrink-0 flex-wrap">
            <span class="text-emerald-700 bg-emerald-50 px-3 py-1.5 rounded-xl border border-emerald-200">Present: <strong id="count-present">0</strong></span>
            <span class="text-amber-700 bg-amber-50 px-3 py-1.5 rounded-xl border border-amber-200">Excused: <strong id="count-excused">0</strong></span>
            <span class="text-red-700 bg-red-50 px-3 py-1.5 rounded-xl border border-red-200">Absent: <strong id="count-absent">0</strong></span>
          </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
          <div class="overflow-x-auto table-scroll-container">
            <table class="w-full text-left text-xs text-slate-700">
              <thead class="bg-slate-50 text-slate-500 uppercase font-bold text-[11px] border-b border-slate-200">
                <tr>
                  <th class="py-3.5 px-6" data-term="member">Member</th>
                  <th class="py-3.5 px-6">Member ID</th>
                  <th class="py-3.5 px-6" data-term="level" data-term-tpl="Branch &amp; {term}">Branch &amp; Level</th>
                  <th class="py-3.5 px-6">Status</th>
                  <th class="py-3.5 px-6 text-right">Actions</th>
                </tr>
              </thead>
              <tbody id="attendance-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 2.5: STAFF ATTENDANCE MANAGEMENT    -->
      <!-- ========================================== -->
      <div id="view-staff-attendance" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
          <input type="date" id="staff-attendance-date" onchange="renderStaffAttendance()" class="px-3 py-2 bg-white border border-slate-200 rounded-xl text-xs font-semibold" />
          <button type="button" onclick="exportDataset('staff_attendance', 'csv')" class="px-3.5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-xl shadow transition flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm">download</span>
            <span>Export CSV</span>
          </button>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
          <div class="overflow-x-auto table-scroll-container">
            <table class="w-full text-left text-xs text-slate-700">
              <thead class="bg-slate-50 text-slate-500 uppercase font-bold text-[11px] border-b border-slate-200">
                <tr>
                  <th class="py-3.5 px-6">Staff Member</th>
                  <th class="py-3.5 px-6">Staff ID & Role</th>
                  <th class="py-3.5 px-6">Branch</th>
                  <th class="py-3.5 px-6">Status</th>
                  <th class="py-3.5 px-6">Check-In Time</th>
                  <th class="py-3.5 px-6 text-right">Mark Attendance</th>
                </tr>
              </thead>
              <tbody id="staff-attendance-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 3: SCAN FOR ATTENDANCE VIEW         -->
      <!-- ========================================== -->
      <div id="view-kiosk" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end">
          <button id="toggle-camera-btn" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-xl shadow transition flex items-center gap-2">
            <span class="material-symbols-outlined text-sm">videocam</span>
            <span>Toggle Camera Scanner</span>
          </button>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <div class="lg:col-span-2 p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="relative w-full aspect-video bg-slate-900 rounded-2xl overflow-hidden flex flex-col items-center justify-center border-2 border-dashed border-red-500 shadow-inner">
              <video id="qr-video" class="hidden w-full h-full object-cover" autoplay playsinline muted></video>
              <canvas id="qr-canvas" class="hidden"></canvas>
              <div id="camera-placeholder" class="flex flex-col items-center text-center p-6 space-y-3">
                <span class="material-symbols-outlined text-red-500 text-6xl animate-pulse">qr_code_scanner</span>
                <p class="text-sm font-bold text-white" id="camera-status-text">Starting camera scanner...</p>
                <button id="retry-camera-btn" onclick="toggleCameraScanner()" class="hidden px-4 py-2 bg-red-600 text-white text-xs font-bold rounded-xl hover:bg-red-700">Retry Camera</button>
              </div>
            </div>
            <div class="pt-2 flex items-center gap-2">
              <input type="text" id="manual-qr-input" placeholder="Scan or type Member ID" class="flex-1 px-4 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold" />
              <button id="manual-qr-submit" class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow transition">Log Attendance</button>
            </div>
          </div>

          <div class="space-y-6">
            <div class="p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
              <h3 class="font-semibold text-sm text-slate-900 border-b border-slate-100 pb-3 flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600">verified</span>
                <span>Last Scanned Result</span>
              </h3>
              <div id="kiosk-last-result" class="text-center p-6 bg-slate-50 rounded-xl border border-slate-200 space-y-3">
                <p class="text-xs text-slate-500 font-medium">No QR code scanned yet in this session.</p>
              </div>
            </div>

            <div class="p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
              <h3 class="font-semibold text-sm text-slate-900">Today's Attendance Scan Log</h3>
              <div id="kiosk-recent-list" class="divide-y divide-slate-100 text-xs"></div>
            </div>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 4: TRAINING SCHEDULE & TIMINGS      -->
      <!-- ========================================== -->
      <div id="view-schedule" class="tab-content hidden space-y-5">
        <div class="bg-white p-3.5 rounded-xl border border-slate-200 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
          <div class="flex items-center gap-2.5 flex-wrap flex-1">
            <div class="relative flex-1 min-w-0 max-w-xs w-full">
              <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-base pointer-events-none">search</span>
              <input type="text" id="schedule-search-input" onkeyup="renderTrainingSchedule()" placeholder="Search day, session, instructor..." class="input-with-icon w-full text-xs bg-slate-50 border border-slate-200 rounded-xl" />
            </div>
            <select id="schedule-branch-filter" onchange="renderTrainingSchedule()" class="bg-slate-50 border border-slate-200 text-xs font-medium rounded-xl w-full sm:w-auto sm:min-w-[150px]">
              <option value="all">All Branches</option>
            </select>
          </div>
          <button id="btn-add-schedule-slot" type="button" onclick="openScheduleEditorModal(null)" class="hidden action-btn-write px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-xl shadow transition inline-flex items-center gap-1.5 shrink-0">
            <span class="material-symbols-outlined text-sm">add_circle</span>
            <span>+ Add Schedule Slot</span>
          </button>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <div class="overflow-x-auto table-scroll-container">
            <table class="w-full text-left text-xs text-slate-800">
              <thead class="bg-slate-100 text-slate-700 uppercase font-semibold text-[11px] border-b border-slate-200">
                <tr>
                  <th class="py-3.5 px-5 w-32">Day</th>
                  <th class="py-3.5 px-5 w-36">Timing</th>
                  <th class="py-3.5 px-5">Training Session</th>
                  <th class="py-3.5 px-5">Program / Focus</th>
                  <th class="py-3.5 px-5">Instructor</th>
                  <th class="py-3.5 px-5">Branch</th>
                  <th class="py-3.5 px-5">Status</th>
                  <th class="py-3.5 px-5 text-right schedule-manage-col">Actions</th>
                </tr>
              </thead>
              <tbody id="training-schedule-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 5: STUDENT DIRECTORY VIEW          -->
      <!-- ========================================== -->
      <div id="view-directory" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
          <input type="file" id="students-csv-file-input" accept=".csv" class="hidden" />
          <button id="btn-import-students-csv" data-perm="students:create" type="button" class="action-btn-write px-3.5 py-2 bg-white hover:bg-slate-50 text-slate-800 font-medium text-xs rounded-xl border border-slate-200 transition flex items-center gap-1.5">
            <svg viewBox="0 0 24 24" class="w-4 h-4 fill-none stroke-blue-600 shrink-0" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="18" x2="12" y2="12"/><polyline points="9 15 12 12 15 15"/></svg>
            <span>Import Members (CSV)</span>
          </button>
          <button id="btn-export-students-csv" type="button" class="px-3.5 py-2 bg-white hover:bg-slate-50 text-slate-800 font-medium text-xs rounded-xl border border-slate-200 transition flex items-center gap-1.5">
            <svg viewBox="0 0 24 24" class="w-4 h-4 fill-none stroke-emerald-600 shrink-0" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
            <span>Export CSV</span>
          </button>
          <button type="button" onclick="exportDataset('students', 'excel')" class="px-3.5 py-2 bg-white hover:bg-slate-50 text-slate-800 font-medium text-xs rounded-xl border border-slate-200 transition flex items-center gap-1.5">
            <svg viewBox="0 0 24 24" class="w-4 h-4 fill-none stroke-emerald-700 shrink-0" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="9" y1="21" x2="9" y2="9"/></svg>
            <span>Export Excel</span>
          </button>
          <button data-perm="students:create" class="open-add-student-modal action-btn-write px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-medium text-xs rounded-xl shadow transition flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm">person_add</span>
            <span>+ Add Member</span>
          </button>
        </div>

        <div class="bg-white p-4 rounded-xl border border-slate-200 shadow-sm flex flex-col lg:flex-row items-center gap-3">
          <div class="relative flex-1 w-full">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-base pointer-events-none">search</span>
            <input type="text" id="dir-search-input" placeholder="Search by member name, Member ID, phone, email..." class="input-with-icon w-full pr-4 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium" />
          </div>
          <div class="flex items-center gap-2 w-full lg:w-auto flex-wrap">
            <select id="dir-belt-filter" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold">
              <option value="all" data-term="level" data-term-tpl="All {term}s">All Levels</option>
            </select>
            <select id="dir-status-filter" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold">
              <option value="all">All Accounts</option>
              <option value="active">Active Only</option>
              <option value="inactive">Inactive Only</option>
              <option value="due">Fees Due</option>
            </select>
            <select id="dir-branch-filter" onchange="renderDirectory()" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold">
              <option value="all">All Branches</option>
            </select>
            <select id="dir-sort-select" onchange="renderDirectory()" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold">
              <option value="newest">Sort: Newest</option>
              <option value="name_asc">Name (A-Z)</option>
              <option value="id_asc">Member ID</option>
              <option value="belt" data-term="level">Level</option>
            </select>
          </div>
        </div>

        <div id="student-bulk-actions-bar" class="hidden bg-slate-900 text-white p-3.5 rounded-xl border border-slate-800 flex items-center justify-between gap-3 text-xs font-bold shadow-lg">
          <div class="flex items-center gap-2">
            <span class="material-symbols-outlined text-sm text-red-500">check_box</span>
            <span id="selected-students-count" class="font-extrabold text-white">0 Members Selected</span>
          </div>
          <div class="flex items-center gap-2 flex-wrap">
            <button type="button" data-perm="students:edit" onclick="bulkChangeStudentBranch()" class="action-btn-write px-3.5 py-1.5 bg-teal-600 hover:bg-teal-700 text-white rounded-xl text-xs font-bold transition flex items-center gap-1">
              <span class="material-symbols-outlined text-xs">storefront</span> Change Branch
            </button>
            <button type="button" onclick="bulkExportSelectedStudents()" class="px-3.5 py-1.5 bg-slate-800 hover:bg-slate-700 text-slate-200 rounded-xl text-xs font-bold transition flex items-center gap-1">
              <span class="material-symbols-outlined text-xs">download</span> Export Selected
            </button>
            <button type="button" data-perm="idcards:view" onclick="bulkSendIdCardsEmail()" class="action-btn-write px-3.5 py-1.5 bg-red-600 hover:bg-red-700 text-white rounded-xl text-xs font-bold transition flex items-center gap-1">
              <span class="material-symbols-outlined text-xs">badge</span> Bulk ID Cards Email
            </button>
          </div>
        </div>

        <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
          <div class="table-scroll-container">
            <table class="w-full text-left text-xs text-slate-700 table-auto">
              <thead class="bg-slate-50 text-slate-500 uppercase font-bold text-[11px] border-b border-slate-200">
                <tr>
                  <th class="py-3 px-3 sm:px-4 w-10 text-center">
                    <input type="checkbox" id="select-all-students-checkbox" onchange="toggleSelectAllStudents(this)" class="oxy-check cursor-pointer" aria-label="Select all students" />
                  </th>
                  <th class="py-3 px-3 sm:px-4">Member ID</th>
                  <th class="py-3 px-3 sm:px-4" data-term="member" data-term-tpl="{term} Name">Member Name</th>
                  <th class="py-3 px-3 sm:px-4" data-term="level" data-term-tpl="Branch &amp; {term}">Branch &amp; Level</th>
                  <th class="py-3 px-3 sm:px-4 hidden md:table-cell">Contact</th>
                  <th class="py-3 px-3 sm:px-4">Status</th>
                </tr>
              </thead>
              <tbody id="student-directory-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
          <div id="directory-pagination" class="p-3 bg-slate-50 border-t border-slate-200 flex items-center justify-between text-xs"></div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 7: FINANCE, LEDGER & EXPENSES HUB   -->
      <!-- ========================================== -->
      <div id="view-financials" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
            <button id="btn-download-financial-pdf" onclick="downloadFinancialLedgerPDF()" class="h-10 px-3.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-xl shadow transition inline-flex items-center gap-1.5">
              <span class="material-symbols-outlined text-sm text-red-400 shrink-0">picture_as_pdf</span>
              <span>PDF Statement</span>
            </button>

            <button type="button" onclick="exportDataset('ledger', 'csv')" class="h-10 px-3.5 bg-white hover:bg-slate-50 text-slate-800 border border-slate-200 font-semibold text-xs rounded-xl transition inline-flex items-center gap-1.5">
              <span class="material-symbols-outlined text-sm text-emerald-600 shrink-0">download</span>
              <span>CSV</span>
            </button>

            <button data-perm="financials:create" class="open-record-payment-modal action-btn-write h-10 px-4 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-xl shadow transition inline-flex items-center gap-1.5">
              <span class="material-symbols-outlined text-sm shrink-0">payments</span>
              <span>Record Payment</span>
            </button>

            <button id="btn-fin-add-expense" data-perm="expenses:create" onclick="openAddExpenseModal()" class="action-btn-write h-10 px-3.5 bg-amber-600 hover:bg-amber-700 text-white font-semibold text-xs rounded-xl shadow transition inline-flex items-center gap-1.5">
              <span class="material-symbols-outlined text-sm shrink-0">add_circle</span>
              <span>+ Add Expense</span>
            </button>

            <button id="btn-fin-add-vendor" data-perm="expenses:create" onclick="openAddVendorModal()" class="action-btn-write h-10 px-3.5 bg-slate-800 hover:bg-slate-900 text-white font-semibold text-xs rounded-xl shadow transition inline-flex items-center gap-1.5">
              <span class="material-symbols-outlined text-sm shrink-0">store</span>
              <span>+ Add Vendor</span>
            </button>
        </div>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div class="oxy-seg" id="fin-period-seg" role="tablist" aria-label="Reporting period">
            <button type="button" data-period="month" aria-selected="true">This Month</button>
            <button type="button" data-period="last-month" aria-selected="false">Last Month</button>
            <button type="button" data-period="90d" aria-selected="false">90 Days</button>
            <button type="button" data-period="year" aria-selected="false">This Year</button>
            <button type="button" data-period="all" aria-selected="false">All Time</button>
          </div>
          <div class="relative w-full sm:w-72">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-base pointer-events-none">search</span>
            <input type="search" id="fin-search-input" placeholder="Search name, invoice, vendor…" class="input-with-icon w-full text-xs bg-white border border-slate-200 rounded-xl" />
          </div>
        </div>

        <div id="fin-kpi-grid" class="grid grid-cols-2 lg:grid-cols-4 gap-3">
          <button type="button" class="fin-kpi" data-fin-target="invoices">
            <span class="fin-kpi-label"><span class="material-symbols-outlined text-emerald-600">account_balance_wallet</span>Collected</span>
            <strong id="ledger-total-earnings" class="fin-kpi-value text-emerald-700">—</strong>
            <span id="fin-kpi-earn-sub" class="fin-kpi-sub">—</span>
          </button>
          <button type="button" class="fin-kpi" data-fin-target="expenses">
            <span class="fin-kpi-label"><span class="material-symbols-outlined text-rose-600">shopping_bag</span>Expenses</span>
            <strong id="ledger-total-expenses" class="fin-kpi-value text-rose-700">—</strong>
            <span id="fin-kpi-exp-sub" class="fin-kpi-sub">—</span>
          </button>
          <button type="button" class="fin-kpi" data-fin-target="dues">
            <span class="fin-kpi-label"><span class="material-symbols-outlined text-amber-600">pending_actions</span>Outstanding Dues</span>
            <strong id="ledger-total-dues" class="fin-kpi-value text-amber-700">—</strong>
            <span id="fin-kpi-due-sub" class="fin-kpi-sub">—</span>
          </button>
          <button type="button" class="fin-kpi" data-fin-target="ledger">
            <span class="fin-kpi-label"><span class="material-symbols-outlined text-blue-600">balance</span>Net</span>
            <strong id="ledger-net-balance" class="fin-kpi-value text-blue-700">—</strong>
            <span id="fin-kpi-net-sub" class="fin-kpi-sub">—</span>
          </button>
        </div>

        <div class="bg-white border border-slate-200 rounded-2xl p-4">
          <div class="flex items-center justify-between gap-2 mb-3">
            <h3 class="text-sm font-semibold text-slate-900">Last 6 months</h3>
            <div class="flex items-center gap-3 text-[11px] text-slate-500">
              <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-emerald-500"></span>Collected</span>
              <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-sm bg-rose-400"></span>Expenses</span>
            </div>
          </div>
          <div id="fin-trend-chart" class="fin-trend" role="img" aria-label="Collections and expenses for the last six months"></div>
        </div>

        <!-- Unified Financial & Expenses Multi-Tabs -->
        <div class="flex items-center gap-2 border-b border-slate-200 pb-2 flex-wrap">
          <button type="button" id="fin-tab-invoices" onclick="switchFinanceTab('invoices')" class="px-4 py-2 rounded-xl font-semibold text-xs bg-red-600 text-white">Fee Receipts &amp; Invoices</button>
          <button type="button" id="fin-tab-ledger" onclick="switchFinanceTab('ledger')" class="px-4 py-2 rounded-xl font-semibold text-xs bg-slate-100 text-slate-700 hover:bg-slate-200">General Ledger (Credits &amp; Debits)</button>
          <button type="button" id="fin-tab-expenses" onclick="switchFinanceTab('expenses')" class="px-4 py-2 rounded-xl font-semibold text-xs bg-slate-100 text-slate-700 hover:bg-slate-200">Operational Expenses</button>
          <button type="button" id="fin-tab-vendors" onclick="switchFinanceTab('vendors')" class="px-4 py-2 rounded-xl font-semibold text-xs bg-slate-100 text-slate-700 hover:bg-slate-200">Registered Vendors</button>
        </div>

        <div id="fin-sec-invoices" class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <div class="overflow-x-auto table-scroll-container">
            <table class="w-full text-left text-xs text-slate-700">
              <thead class="bg-slate-50 text-slate-500 uppercase font-semibold text-[11px] border-b border-slate-200">
                <tr>
                  <th class="py-3.5 px-6">Invoice #</th>
                  <th class="py-3.5 px-6">Member Name</th>
                  <th class="py-3.5 px-6">Category &amp; Branch</th>
                  <th class="py-3.5 px-6">Original Fee</th>
                  <th class="py-3.5 px-6">Discount</th>
                  <th class="py-3.5 px-6">Final Paid</th>
                  <th class="py-3.5 px-6">Status</th>
                  <th class="py-3.5 px-6 text-right">Actions</th>
                </tr>
              </thead>
              <tbody id="financials-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
          <div id="fin-pager" class="oxy-pager px-4 pb-3" aria-live="polite"></div>
        </div>

        <div id="fin-sec-ledger" class="hidden bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <div class="overflow-x-auto table-scroll-container">
            <table class="w-full text-left text-xs text-slate-700">
              <thead class="bg-slate-50 text-slate-500 uppercase font-semibold text-[11px] border-b border-slate-200">
                <tr>
                  <th class="py-3.5 px-6">Entry #</th>
                  <th class="py-3.5 px-6">Date</th>
                  <th class="py-3.5 px-6">Type</th>
                  <th class="py-3.5 px-6">Category &amp; Description</th>
                  <th class="py-3.5 px-6">Party &amp; Branch</th>
                  <th class="py-3.5 px-6 text-right">Amount</th>
                </tr>
              </thead>
              <tbody id="ledger-entries-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
        </div>

        <div id="fin-sec-expenses" class="hidden space-y-4">
          <div class="bg-white p-4 rounded-xl border border-slate-200 shadow-sm flex flex-col sm:flex-row items-center gap-3">
            <div class="relative flex-1 w-full">
              <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-base pointer-events-none">search</span>
              <input type="text" id="expense-search-input" onkeyup="renderExpenses()" placeholder="Search payee, vendor, reference #, description..." class="input-with-icon w-full pr-4 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-medium" />
            </div>
            <select id="expense-category-filter" onchange="renderExpenses()" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-semibold text-slate-700">
              <option value="all">All Categories</option>
              <option value="Utilities">Utilities &amp; Rent</option>
              <option value="Equipment">Martial Arts Equipment</option>
              <option value="Salaries">Staff Salaries</option>
              <option value="Marketing">Marketing &amp; Ads</option>
              <option value="Maintenance">Maintenance &amp; Repairs</option>
              <option value="Misc">Miscellaneous</option>
            </select>
            <select id="expense-branch-filter" onchange="renderExpenses()" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-semibold text-slate-700">
              <option value="all">All Branches</option>
            </select>
          </div>

          <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <div class="overflow-x-auto table-scroll-container">
              <table class="w-full text-left text-xs text-slate-700">
                <thead class="bg-slate-50 text-slate-500 uppercase font-semibold text-[11px] border-b border-slate-200">
                  <tr>
                    <th class="py-3.5 px-6">Expense Ref #</th>
                    <th class="py-3.5 px-6">Category</th>
                    <th class="py-3.5 px-6">Payee / Vendor</th>
                    <th class="py-3.5 px-6">Branch</th>
                    <th class="py-3.5 px-6">Date</th>
                    <th class="py-3.5 px-6">Amount</th>
                    <th class="py-3.5 px-6">Approval</th>
                    <th class="py-3.5 px-6 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody id="expenses-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
          </div>
        </div>

        <div id="fin-sec-vendors" class="hidden bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-3">
          <div class="flex items-center justify-between border-b border-slate-100 pb-2.5">
            <h3 class="font-semibold text-sm text-slate-900">Registered Vendors Directory</h3>
            <button data-perm="expenses:create" onclick="openAddVendorModal()" class="action-btn-write px-3 py-1.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-xl inline-flex items-center gap-1">
              <span class="material-symbols-outlined text-sm">store</span>
              <span>+ Add Vendor</span>
            </button>
          </div>
          <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
            <table class="w-full text-left text-xs text-slate-700">
              <thead class="bg-slate-50 text-slate-500 uppercase font-semibold text-[10px] border-b border-slate-200">
                <tr>
                  <th class="py-2.5 px-4">Vendor Name</th>
                  <th class="py-2.5 px-4">Category</th>
                  <th class="py-2.5 px-4">Phone &amp; Email</th>
                  <th class="py-2.5 px-4">Branch</th>
                  <th class="py-2.5 px-4 text-right">Actions</th>
                </tr>
              </thead>
              <tbody id="vendors-table-body" class="divide-y divide-slate-100"></tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 7.6: MULTIPLE BRANCH MANAGEMENT     -->
      <!-- ========================================== -->
      <div id="view-branches" class="tab-content hidden space-y-5">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 bg-white p-3.5 rounded-xl border border-slate-200 shadow-sm">
          <div class="text-xs text-slate-600 flex items-center gap-2">
            <span class="material-symbols-outlined text-slate-400 text-base">drag_indicator</span>
            <span>Drag any branch to the top position to set it as the <strong>Default Branch</strong> (top is always default).</span>
          </div>
          <button id="btn-create-branch-header" data-perm="branches:create" onclick="openAddBranchModal()" class="hidden action-btn-write px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-xs rounded-xl shadow transition inline-flex items-center gap-1.5 shrink-0">
            <span class="material-symbols-outlined text-sm shrink-0">add_business</span>
            <span>+ Create New Branch</span>
          </button>
        </div>

        <div class="space-y-3" id="branches-container"></div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 8: STAFF DIRECTORY (TABULAR FORMAT) -->
      <!-- ========================================== -->
      <div id="view-manager-users" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end">
          <button data-perm="users:create" onclick="openAddStaffModal()" type="button" class="action-btn-write px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white font-semibold text-xs rounded-xl shadow transition inline-flex items-center gap-1.5 shrink-0">
            <span class="material-symbols-outlined text-sm shrink-0">person_add</span>
            <span>+ Create Staff Account</span>
          </button>
        </div>

        <div id="manager-users-container" class="space-y-4">
          <div class="bg-white p-4 rounded-xl border border-slate-200 shadow-sm flex flex-col md:flex-row items-center justify-between gap-3">
            <div class="relative w-full md:w-80">
              <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-base pointer-events-none">search</span>
              <input type="text" id="staff-search-input" onkeyup="renderManagerUsers()" placeholder="Search staff name, ID, username..." class="input-with-icon w-full pr-3.5 py-2 text-xs border border-slate-300 rounded-xl bg-white" />
            </div>

            <div class="flex items-center gap-2.5 flex-wrap w-full md:w-auto">
              <select id="staff-role-filter" onchange="renderManagerUsers()" class="px-3 py-2 bg-white border border-slate-300 rounded-xl font-semibold text-xs text-slate-700">
                <option value="all">All Roles</option>
                <option value="admin">Administrator</option>
                <option value="global_manager">Global Manager</option>
                <option value="branch_manager">Branch Manager</option>
                <option value="staff">Staff</option>
                <option value="front_desk">Front Desk</option>
                <option value="member">Member</option>
              </select>
              <select id="staff-branch-filter" onchange="renderManagerUsers()" class="px-3 py-2 bg-white border border-slate-300 rounded-xl font-semibold text-xs text-slate-700">
                <option value="all">All Branches</option>
              </select>
              <select id="staff-status-filter" onchange="renderManagerUsers()" class="px-3 py-2 bg-white border border-slate-300 rounded-xl font-semibold text-xs text-slate-700">
                <option value="all">All Status</option>
                <option value="active">Active</option>
                <option value="disabled">Disabled</option>
                <option value="retired">Retired</option>
              </select>
            </div>
          </div>

          <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <div class="overflow-x-auto table-scroll-container">
              <table class="w-full text-left text-xs text-slate-700">
                <thead class="bg-slate-50 text-slate-600 uppercase font-semibold text-[11px] border-b border-slate-200">
                  <tr>
                    <th class="py-3.5 px-5">Staff ID</th>
                    <th class="py-3.5 px-5">Staff Member</th>
                    <th class="py-3.5 px-5">Role</th>
                    <th class="py-3.5 px-5">Branch &amp; Designation</th>
                    <th class="py-3.5 px-5">Salary</th>
                    <th class="py-3.5 px-5">Status</th>
                  </tr>
                </thead>
                <tbody id="staff-directory-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE: APPLICATION CONSOLE (3 TABS)       -->
      <!-- ========================================== -->
      <div id="view-belt-exam" class="tab-content hidden space-y-5">
        <div class="flex items-center gap-2 border-b border-slate-200 pb-2 flex-wrap">
          <button type="button" id="app-console-tab-admissions" onclick="switchAppConsoleTab('admissions')" class="module-admissions-only px-4 py-2.5 rounded-2xl font-extrabold text-xs transition bg-red-600 text-white shadow-sm flex items-center gap-2">
            <span class="material-symbols-outlined text-sm">how_to_reg</span>
            <span data-term="admission" data-term-tpl="New {term} Applications">New Admission Applications</span>
            <span id="admissions-console-count-badge" class="px-2 py-0.5 rounded-full bg-white/20 text-white font-mono text-[10px]">0</span>
          </button>
          <button type="button" id="app-console-tab-beltexams" onclick="switchAppConsoleTab('beltexams')" class="module-exams-only px-4 py-2.5 rounded-xl font-extrabold text-xs transition bg-slate-100 text-slate-600 hover:bg-slate-200 flex items-center gap-2">
            <span class="material-symbols-outlined text-sm">military_tech</span>
            <span data-term="exam" data-term-tpl="{term} Applications">Exam Applications</span>
            <span id="beltexam-console-count-badge" class="px-2 py-0.5 rounded-full bg-slate-200 text-slate-700 font-mono text-[10px]">0</span>
          </button>
          <button type="button" id="app-console-tab-customforms" onclick="switchAppConsoleTab('customforms')" class="px-4 py-2.5 rounded-xl font-extrabold text-xs transition bg-slate-100 text-slate-600 hover:bg-slate-200 flex items-center gap-2">
            <span class="material-symbols-outlined text-sm">dynamic_form</span>
            <span>Custom Forms & Dynamic Links</span>
          </button>
        </div>

        <!-- TAB 1: NEW ADMISSION APPLICATIONS -->
        <div id="app-console-sec-admissions" class="space-y-6 module-admissions-only">
          <div class="bg-white p-6 rounded-2xl border border-slate-200 shadow-sm space-y-4" data-perm="applications:manage">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3">
              <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600">tune</span>
                <h3 class="font-extrabold text-sm text-slate-900 uppercase tracking-wider" data-term="admission" data-term-tpl="New {term} Portal Access">New Admission Portal Access</h3>
              </div>
              <span id="new-admission-active-status-badge" class="px-3 py-1 bg-emerald-50 text-emerald-700 font-bold text-xs rounded-full border border-emerald-200">Active</span>
            </div>
            <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 flex items-center justify-between gap-4">
              <label for="cfg-new-admission-enabled" class="cursor-pointer min-w-0">
                <h4 class="font-semibold text-xs text-slate-900">Enable New Admission</h4>
                <p class="text-[11px] text-slate-500">Controls availability of the public /admission form and submission intake</p>
              </label>
              <label for="cfg-new-admission-enabled" class="inline-flex items-center gap-2 shrink-0 cursor-pointer">
                <input type="checkbox" id="cfg-new-admission-enabled" onchange="toggleNewAdmissionActivation(this.checked)" class="oxy-check" />
                <span class="text-[11px] font-semibold text-slate-700">Enabled</span>
              </label>
            </div>
          </div>

          <div class="bg-white p-6 rounded-2xl border border-slate-200 shadow-sm space-y-4">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3">
              <div class="flex items-center gap-2 text-slate-900">
                <span class="material-symbols-outlined text-red-600">link</span>
                <h3 class="font-extrabold text-sm uppercase tracking-wider">Public Admission Application URL</h3>
              </div>
              <a href="admission" id="public-admission-open-link" target="_blank" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-lg shadow transition flex items-center gap-1.5">
                <span class="material-symbols-outlined text-sm">open_in_new</span>
                <span>Open Public Portal</span>
              </a>
            </div>
            <div class="flex items-center gap-2">
              <input type="text" readonly id="public-admission-url-display" value="" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono text-xs font-bold text-slate-800" />
              <button type="button" onclick="copyAdmissionUrl()" class="px-3.5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow transition shrink-0 flex items-center gap-1">
                <span class="material-symbols-outlined text-sm">content_copy</span>
                <span>Copy</span>
              </button>
            </div>
          </div>

          <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div class="bg-white p-5 rounded-2xl border border-slate-200 shadow-sm space-y-4">
              <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <h3 class="font-extrabold text-sm text-slate-900">Submissions Queue</h3>
                <select id="adm-status-filter" onchange="loadPendingAdmissions()" class="px-2.5 py-1 bg-slate-50 border border-slate-200 rounded-lg text-xs font-bold">
                  <option value="all">All</option>
                  <option value="pending" selected>Pending</option>
                  <option value="approved">Approved</option>
                  <option value="rejected">Rejected</option>
                </select>
              </div>
              <div id="console-admissions-list" class="space-y-2 max-h-[550px] overflow-y-auto pr-1"></div>
            </div>

            <div class="lg:col-span-2 bg-white p-6 rounded-2xl border border-slate-200 shadow-sm space-y-4">
              <div id="console-admission-detail">
                <div class="h-full flex flex-col items-center justify-center text-slate-400 space-y-2 py-16">
                  <span class="material-symbols-outlined text-5xl text-slate-300">how_to_reg</span>
                  <p class="text-xs font-bold text-slate-700">Select an Application to Review</p>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- TAB 2: BELT EXAM APPLICATIONS -->
        <div id="app-console-sec-beltexams" class="hidden space-y-6 module-exams-only">
          <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div class="bg-white p-6 rounded-2xl border border-slate-200 shadow-sm space-y-4">
              <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <div class="flex items-center gap-2 text-slate-900">
                  <span class="material-symbols-outlined text-amber-600">link</span>
                  <h3 class="font-extrabold text-sm uppercase tracking-wider">Public Exam URL</h3>
                </div>
                <a href="belt-exam" target="_blank" class="px-3 py-1.5 bg-slate-900 text-white font-bold text-[11px] rounded-lg flex items-center gap-1">
                  <span class="material-symbols-outlined text-xs">open_in_new</span>
                  <span>Open</span>
                </a>
              </div>
              <div class="flex items-center gap-2">
                <input type="text" readonly id="belt-exam-url-display" value="" class="w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl font-mono text-xs font-bold text-slate-800" />
                <button type="button" onclick="copyBeltExamUrl()" class="px-3.5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow transition shrink-0 flex items-center gap-1">
                  <span class="material-symbols-outlined text-sm">content_copy</span>
                  <span>Copy</span>
                </button>
              </div>
            </div>

            <div class="lg:col-span-2 bg-white p-6 rounded-2xl border border-slate-200 shadow-sm space-y-4">
              <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <div class="flex items-center gap-2">
                  <span class="material-symbols-outlined text-red-600">tune</span>
                  <h3 class="font-extrabold text-sm text-slate-900 uppercase tracking-wider">Exam Application Rules & Expiry</h3>
                </div>
                <span id="belt-exam-active-status-badge" class="px-3 py-1 bg-emerald-50 text-emerald-700 font-bold text-xs rounded-full border border-emerald-200">Active</span>
              </div>

              <form id="belt-exam-config-form" class="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs">
                <div>
                  <label class="block font-bold text-slate-700 mb-1">Public Form Status</label>
                  <select id="be-cfg-enabled" class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-semibold text-slate-900">
                    <option value="false" selected>Inactive (Applications Closed)</option>
                    <option value="true">Active (Accepting Submissions)</option>
                  </select>
                </div>
                <div>
                  <label class="block font-bold text-slate-700 mb-1">Max Submissions (0 = Unlimited)</label>
                  <input type="number" id="be-cfg-limit" min="0" value="0" class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-bold text-slate-900" />
                </div>
                <div>
                  <label class="block font-bold text-slate-700 mb-1">Link Expiry Date</label>
                  <input type="date" id="be-cfg-expiry" class="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl font-medium text-slate-900" />
                </div>
                <div class="sm:col-span-3 flex justify-end pt-2">
                  <button type="submit" class="px-6 py-2.5 bg-red-600 hover:bg-red-700 text-white font-extrabold text-xs rounded-lg shadow transition flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">save</span>
                    <span>Save Configuration</span>
                  </button>
                </div>
              </form>
            </div>
          </div>

          <div class="bg-white p-6 rounded-2xl border border-slate-200 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-slate-100 pb-4">
              <div>
                <h3 class="font-extrabold text-base text-slate-900" data-term="exam" data-term-tpl="Submitted {term} Applications">Submitted Exam Applications</h3>
                <p class="text-xs text-slate-500">Review candidate submissions, update target levels, and approve promotions.</p>
              </div>
              <div class="flex items-center gap-3 flex-wrap">
                <input type="text" id="be-search-input" onkeyup="renderBeltExamApplications()" placeholder="Search candidate, ID..." class="px-3.5 py-2 text-xs border border-slate-300 rounded-xl bg-white w-48" />
                <select id="be-status-filter" onchange="renderBeltExamApplications()" class="px-3.5 py-2 bg-white border border-slate-300 rounded-xl font-bold text-xs text-slate-700">
                  <option value="all">All Status</option>
                  <option value="pending" selected>Pending Review</option>
                  <option value="approved">Approved</option>
                  <option value="rejected">Rejected</option>
                </select>
              </div>
            </div>

            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-3 px-4">Ref ID</th>
                    <th class="py-3 px-4">Member Candidate</th>
                    <th class="py-3 px-4">Branch</th>
                    <th class="py-3 px-4" data-term="level" data-term-tpl="Current {term}">Current Level</th>
                    <th class="py-3 px-4" data-term="level" data-term-tpl="Target {term}">Target Level</th>
                    <th class="py-3 px-4">Date</th>
                    <th class="py-3 px-4">Status</th>
                    <th class="py-3 px-4 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody id="belt-exam-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
          </div>
        </div>

        <!-- TAB 3: DYNAMIC CUSTOM APPLICATION FORMS & LINKS -->
        <div id="app-console-sec-customforms" class="hidden space-y-5">
          <div class="bg-white p-5 rounded-2xl border border-slate-200 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3">
              <div>
                <h3 class="font-semibold text-base text-slate-900">Configured Application Links</h3>
                <p class="text-xs text-slate-500">Shareable branch-specific <span class="module-admissions-only">admission, </span><span class="module-exams-only">exam, </span>and custom application links with configurable expiry.</p>
              </div>
              <button type="button" data-perm="applications:configure" onclick="openCustomFormModal()" class="action-btn-write px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl shadow text-xs flex items-center gap-1.5 shrink-0">
                <span class="material-symbols-outlined text-sm">add_link</span>
                <span>+ Create Application Link</span>
              </button>
            </div>
            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-3 px-4">Form Title & Type</th>
                    <th class="py-3 px-4">Branch</th>
                    <th class="py-3 px-4">Shareable Link</th>
                    <th class="py-3 px-4">Expires</th>
                    <th class="py-3 px-4">Submissions</th>
                    <th class="py-3 px-4">Status</th>
                    <th class="py-3 px-4 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody id="application-forms-table-body" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 8.5: SUPPORT TICKETS (OPS PORTAL)   -->
      <!-- ========================================== -->
      <div id="view-support" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
          <select id="ops-support-status-filter" onchange="loadSupportTickets('ops')" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-auto sm:min-w-[140px]">
            <option value="all">All Tickets</option>
            <option value="open">Open</option>
            <option value="in_progress">In Progress</option>
            <option value="resolved">Resolved</option>
            <option value="closed">Closed</option>
          </select>
          <button type="button" data-perm="support:create" onclick="openCreateSupportTicketModal('ops')" class="action-btn-write px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-xs font-medium rounded-xl shadow flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm">add_comment</span>
            <span>+ New Support Ticket</span>
          </button>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-x-auto table-scroll-container">
          <table class="w-full text-left text-xs">
            <thead class="bg-slate-100 text-slate-600 uppercase text-[10px] border-b border-slate-200">
              <tr>
                <th class="py-3 px-4">Ticket ID</th>
                <th class="py-3 px-4">Requester</th>
                <th class="py-3 px-4">Category & Subject</th>
                <th class="py-3 px-4">Status</th>
                <th class="py-3 px-4">Created</th>
                <th class="py-3 px-4 text-right">Actions</th>
              </tr>
            </thead>
            <tbody id="ops-support-tickets-table-body" class="divide-y divide-slate-100"></tbody>
          </table>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE: DYNAMIC FORM BUILDER               -->
      <!-- ========================================== -->
      <div id="view-forms" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
          <select id="forms-status-filter" onchange="loadFormsSection()" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-auto sm:min-w-[140px]">
            <option value="">Active Forms</option>
            <option value="draft">Drafts</option>
            <option value="published">Published</option>
            <option value="archived">Archived</option>
            <option value="all">All</option>
          </select>
          <button type="button" onclick="loadFormsSection()" class="px-3 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-xs font-semibold rounded-xl">Refresh</button>
          <button type="button" data-perm="forms:create" onclick="startNewFormBuilder()" class="action-btn-write px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-xs font-medium rounded-xl shadow flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">add</span><span>New Form</span></button>
        </div>
        <div class="grid grid-cols-1 xl:grid-cols-12 gap-5">
          <div class="xl:col-span-4 bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <div class="p-3.5 border-b border-slate-100 font-semibold text-sm text-slate-900">Forms Library</div>
            <div class="overflow-x-auto table-scroll-container max-h-[620px]">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200 sticky top-0"><tr><th class="py-2.5 px-3">Form</th><th class="py-2.5 px-3">Status</th><th class="py-2.5 px-3 text-right">Action</th></tr></thead>
                <tbody id="forms-library-body" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </div>
          <div class="xl:col-span-8 bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-4">
            <div class="flex items-center justify-between gap-2 flex-wrap">
              <div>
                <h3 class="text-sm font-semibold text-slate-900" id="forms-builder-heading">Form Builder</h3>
                <p class="text-[11px] text-slate-500">Build drag-and-drop forms, configure access, preview, publish and review responses.</p>
              </div>
              <div class="flex items-center gap-2 flex-wrap">
                <button type="button" onclick="previewCurrentForm()" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">Preview</button>
                <button type="button" data-perm="forms:export" onclick="openCurrentFormSubmissions()" class="action-btn-write px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">Submissions</button>
                <button type="button" data-perm="forms:edit" onclick="openFormNotificationSettings()" class="action-btn-write px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">Notifications</button>
                <button type="button" data-perm="forms:export" onclick="openCurrentFormAnalytics()" class="action-btn-write px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">Analytics</button>
                <button type="button" data-perm="forms:view" onclick="openCurrentFormVersions()" class="action-btn-write px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">Versions</button>
                <button type="button" data-perm="forms:delete" onclick="archiveCurrentForm()" class="action-btn-write px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-red-700 text-xs font-semibold" id="forms-archive-btn">Archive</button>
                <button type="button" data-perm="forms:edit" onclick="toggleCurrentFormClosed()" class="action-btn-write px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold" id="forms-close-btn">Close Form</button>
                <button type="button" data-perm="forms:publish" onclick="publishCurrentForm()" class="action-btn-write px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold" id="forms-publish-btn">Publish</button>
                <button type="button" data-perm="forms:create|forms:edit" onclick="saveCurrentForm()" class="action-btn-write px-4 py-1.5 rounded-lg bg-red-600 hover:bg-red-700 text-white text-xs font-semibold" id="forms-save-btn">Save Form</button>
              </div>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
              <div><label class="block font-semibold text-slate-700 mb-1">Title *</label><input id="fb-title" type="text" class="w-full" placeholder="e.g. Member enquiry form" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Unique URL slug</label><input id="fb-slug" type="text" class="w-full font-mono" placeholder="auto-generated from title" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Branch</label><select id="fb-branch" class="w-full"><option value="">All branches / organisation-wide</option></select></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Notification email</label><input id="fb-notify-email" type="email" class="w-full" placeholder="notify@oxyfit.org" /></div>
              <div class="md:col-span-2"><label class="block font-semibold text-slate-700 mb-1">Description</label><textarea id="fb-description" rows="2" class="w-full" placeholder="Shown at the top of the form"></textarea></div>
              <div class="md:col-span-2"><label class="block font-semibold text-slate-700 mb-1">Confirmation message</label><input id="fb-submit-message" type="text" class="w-full" placeholder="Thank you. Your response has been received." /></div>
              <div class="md:col-span-2 rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-2">
                <label class="flex items-center gap-2 font-semibold text-slate-700"><input type="checkbox" id="fb-allow-public" class="accent-red-600" onchange="document.getElementById('fb-require-auth').disabled=this.checked" /> Allow public submissions (unique public URL when published)</label>
                <label class="flex items-center gap-2 font-semibold text-slate-700"><input type="checkbox" id="fb-require-auth" class="accent-red-600" checked /> Require signed-in user</label>
                <div class="text-[11px] text-slate-500">Access restriction by role (optional — leave clear to allow authorised staff only):</div>
                <div id="fb-allowed-roles" class="flex flex-wrap gap-2 text-[11px]">
                  <label class="inline-flex items-center gap-1"><input type="checkbox" value="admin" class="accent-red-600" /> Administrator</label>
                  <label class="inline-flex items-center gap-1"><input type="checkbox" value="global_manager" class="accent-red-600" /> Global Manager</label>
                  <label class="inline-flex items-center gap-1"><input type="checkbox" value="branch_manager" class="accent-red-600" /> Branch Manager</label>
                  <label class="inline-flex items-center gap-1"><input type="checkbox" value="staff" class="accent-red-600" /> Staff</label>
                  <label class="inline-flex items-center gap-1"><input type="checkbox" value="front_desk" class="accent-red-600" /> Front Desk</label>
                  <label class="inline-flex items-center gap-1"><input type="checkbox" value="member" class="accent-red-600" /> Member</label>
                </div>
              </div>
            </div>
            <div id="forms-status-banner" class="hidden rounded-xl border px-3.5 py-2.5 text-[11px]"></div>
            <details class="rounded-xl border border-slate-200 bg-slate-50/60 p-3 text-xs">
              <summary class="font-semibold text-slate-800 cursor-pointer">Availability &amp; access schedule</summary>
              <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mt-3">
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-starts-at">Opens at (local to timezone)</label><input id="fb-starts-at" type="datetime-local" class="w-full" /></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-ends-at">Closes at (local to timezone)</label><input id="fb-ends-at" type="datetime-local" class="w-full" /></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-timezone">Timezone</label><input id="fb-timezone" type="text" list="fb-tz-list" class="w-full" placeholder="UTC" /><datalist id="fb-tz-list"><option value="UTC"></option><option value="Asia/Kolkata"></option><option value="Asia/Dubai"></option><option value="Europe/London"></option><option value="Europe/Berlin"></option><option value="America/New_York"></option><option value="America/Chicago"></option><option value="America/Los_Angeles"></option><option value="Australia/Sydney"></option><option value="Asia/Singapore"></option></datalist></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-max-submissions">Max submissions (0 = unlimited)</label><input id="fb-max-submissions" type="number" min="0" max="1000000" step="1" value="0" class="w-full" /></div>
                <label class="inline-flex items-center gap-2 font-semibold text-slate-700 sm:col-span-2"><input type="checkbox" id="fb-one-per-member" class="accent-red-600" /> One response per signed-in member (or per email for guests)</label>
                <label class="inline-flex items-center gap-2 font-semibold text-slate-700 sm:col-span-2"><input type="checkbox" id="fb-create-crm-lead" class="accent-red-600" /> Create a CRM enquiry from each response (uses the fields mapped to name, email and phone; repeat visitors are added to their existing enquiry)</label>
                <div class="sm:col-span-2"><label class="block font-semibold text-slate-600 mb-1" for="fb-purpose">Form purpose (where responses go)</label><select id="fb-purpose" class="w-full"><option value="general">General: responses only</option><option value="enquiry">Enquiry: create a CRM lead</option><option value="membership_registration">Membership registration: pending application for staff approval</option><option value="feedback">Feedback</option><option value="pt_assessment">PT assessment: attach to the member's PT profile (sign-in required)</option><option value="staff_onboarding">Staff onboarding: linked to the staff account (sign-in required)</option><option value="custom_workflow">Custom workflow</option></select></div>
                <div class="sm:col-span-4 text-[11px] text-slate-500">Forms stay available until closed/unpublished or the end date passes. When a start time is in the future, or a cap/expiry is reached, visitors see a clear message and the backend rejects late responses automatically.</div>
              </div>
            </details>
            <details class="rounded-xl border border-slate-200 bg-slate-50/60 p-3 text-xs">
              <summary class="font-semibold text-slate-800 cursor-pointer">Theme &amp; branding</summary>
              <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mt-3">
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-theme-primary">Primary colour</label><input id="fb-theme-primary" type="text" class="w-full font-mono" placeholder="#DA092D" maxlength="9" /></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-theme-bg">Background colour</label><input id="fb-theme-bg" type="text" class="w-full font-mono" placeholder="#f1f5f9" maxlength="9" /></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-theme-text">Text colour</label><input id="fb-theme-text" type="text" class="w-full font-mono" placeholder="#0F172B" maxlength="9" /></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-theme-font">Font family</label><input id="fb-theme-font" type="text" class="w-full" placeholder="Plus Jakarta Sans" maxlength="80" /></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-theme-layout">Layout</label><select id="fb-theme-layout" class="w-full"><option value="card">Centered card</option><option value="wide">Wide card</option><option value="minimal">Minimal</option></select></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-theme-logo">Logo URL (https)</label><input id="fb-theme-logo" type="url" class="w-full" placeholder="https://…" maxlength="300" /></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-theme-cover">Cover image URL (https)</label><input id="fb-theme-cover" type="url" class="w-full" placeholder="https://…" maxlength="300" /></div>
                <div><label class="block font-semibold text-slate-600 mb-1" for="fb-theme-secondary">Secondary colour</label><input id="fb-theme-secondary" type="text" class="w-full font-mono" placeholder="#0F172B" maxlength="9" /></div>
              </div>
            </details>
            <div class="rounded-xl border border-slate-200 p-3 space-y-2">
              <div class="flex items-center justify-between gap-2 flex-wrap"><div class="text-xs font-semibold text-slate-700">Add a field</div><div class="flex items-center gap-1.5 text-[11px] text-slate-500"><span>Active page for new fields:</span><select id="fb-active-page" class="text-[11px]"></select><button type="button" onclick="addFormPageBreak()" class="px-2 py-1 rounded-lg bg-white border border-slate-300 hover:bg-slate-50 font-semibold text-slate-700">+ Page break</button></div></div>
              <div id="fb-palette" class="flex flex-wrap gap-1.5"></div>
            </div>
            <div>
              <div class="flex items-center justify-between mb-1.5">
                <div class="text-xs font-semibold text-slate-700">Form Fields (drag to reorder)</div>
                <div class="text-[11px] text-slate-500" id="fb-page-info">1 page</div>
              </div>
              <div id="fb-fields-list" class="space-y-2"></div>
            </div>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE: PERSONAL TRAINING                  -->
      <!-- ========================================== -->
      <div id="view-pt" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
          <select id="pt-branch-filter" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-auto sm:min-w-[140px]"></select>
          <button type="button" onclick="loadPtSection()" class="px-3 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-xs font-semibold rounded-xl">Refresh</button>
          <div class="flex flex-wrap items-center gap-2">
            <button type="button" onclick="openPtTrainerProfile()" class="px-3 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-xs font-medium rounded-xl" id="pt-profile-btn"><span class="material-symbols-outlined text-sm align-middle">badge</span> Trainer Profile</button>
            <button type="button" onclick="openPtAssignModal()" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-xs font-medium rounded-xl shadow flex items-center gap-1.5" id="pt-assign-btn"><span class="material-symbols-outlined text-sm">person_add</span><span>Assign Member to Trainer</span></button>
          </div>
        </div>
        <div class="flex flex-wrap gap-2 text-xs font-semibold" id="pt-tabs">
          <button type="button" data-pt-tab="assignments" class="px-3 py-1.5 rounded-lg bg-red-600 text-white">Assignments</button>
          <button type="button" data-pt-tab="availability" class="px-3 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-700">Trainer Availability &amp; Workload</button>
          <button type="button" data-pt-tab="audit" class="px-3 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-700">Audit History</button>
        </div>
        <div id="pt-panel-assignments" class="space-y-5">
          <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <div class="p-3.5 border-b border-slate-100 font-semibold text-sm text-slate-900">Personal Training Assignments</div>
            <div class="overflow-x-auto table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2.5 px-3">Member</th><th class="py-2.5 px-3">Trainer</th><th class="py-2.5 px-3">Type</th><th class="py-2.5 px-3">Dates</th><th class="py-2.5 px-3">Status</th><th class="py-2.5 px-3 text-right">Actions</th></tr></thead>
              <tbody id="pt-assignments-body" class="divide-y divide-slate-100"></tbody>
            </table>
            </div>
          </div>
        </div>
        <div id="pt-panel-availability" class="hidden grid grid-cols-1 lg:grid-cols-2 gap-5">
          <div id="pt-settings-card" class="hidden lg:col-span-2 rounded-xl border border-slate-200 bg-white p-4 text-xs flex flex-wrap items-center justify-between gap-3">
            <div><div class="font-semibold text-slate-900">Multiple trainers per member</div><div class="text-[11px] text-slate-500">When disabled, a member can only have one active Personal Training assignment at a time.</div></div>
            <div class="flex items-center gap-3">
              <label class="inline-flex items-center gap-2 font-semibold text-slate-700"><input type="checkbox" id="pt-settings-multiple" class="accent-red-600" /> Allow</label>
              <button type="button" onclick="savePtSettings()" class="px-3 py-1.5 rounded-lg bg-red-600 text-white font-semibold">Save Setting</button>
            </div>
          </div>
          <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
            <h3 class="text-sm font-semibold text-slate-900">Add Availability Slot</h3>
            <form id="pt-availability-form" class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
              <div><label class="block font-semibold text-slate-700 mb-1">Trainer *</label><select id="pt-av-trainer" class="w-full" required></select></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Day *</label><select id="pt-av-day" class="w-full"><option value="Mon">Monday</option><option value="Tue">Tuesday</option><option value="Wed">Wednesday</option><option value="Thu">Thursday</option><option value="Fri">Friday</option><option value="Sat">Saturday</option><option value="Sun">Sunday</option></select></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Start *</label><input id="pt-av-start" type="time" class="w-full" required /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">End *</label><input id="pt-av-end" type="time" class="w-full" required /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Max clients</label><input id="pt-av-max" type="number" min="1" max="100" value="1" class="w-full" /></div>
              <div class="flex items-end"><button type="submit" class="w-full py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Save Slot</button></div>
            </form>
            <div class="border-t border-slate-100 pt-3"><div class="text-xs font-semibold text-slate-700 mb-2">Trainer Workload</div><div id="pt-workload-list" class="space-y-1 text-xs"></div></div>
          </div>
          <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <div class="p-3.5 border-b border-slate-100 font-semibold text-sm text-slate-900">Availability Slots</div>
            <div class="overflow-x-auto table-scroll-container"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2.5 px-3">Trainer</th><th class="py-2.5 px-3">Day</th><th class="py-2.5 px-3">Time</th><th class="py-2.5 px-3">Capacity</th><th class="py-2.5 px-3 text-right">Action</th></tr></thead><tbody id="pt-availability-body" class="divide-y divide-slate-100"></tbody></table></div>
          </div>
        </div>
        <div id="pt-panel-audit" class="hidden bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <div class="p-3.5 border-b border-slate-100 font-semibold text-sm text-slate-900">Personal Training Audit History</div>
          <div class="overflow-x-auto table-scroll-container"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2.5 px-3">When</th><th class="py-2.5 px-3">Actor</th><th class="py-2.5 px-3">Entity</th><th class="py-2.5 px-3">Action</th><th class="py-2.5 px-3">Details</th></tr></thead><tbody id="pt-audit-body" class="divide-y divide-slate-100"></tbody></table></div>
        </div>
        <div id="pt-workspace" class="hidden bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-4">
          <div class="flex items-center justify-between gap-2 flex-wrap border-b border-slate-100 pb-3">
            <div><h3 class="text-sm font-semibold text-slate-900" id="pt-workspace-title">Training Workspace</h3><p class="text-[11px] text-slate-500" id="pt-workspace-sub"></p></div>
            <button type="button" onclick="closePtWorkspace()" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">Close</button>
          </div>
          <div class="flex flex-wrap gap-2 text-xs font-semibold" id="pt-workspace-tabs">
            <button type="button" data-pt-wtab="profile" class="px-3 py-1.5 rounded-lg bg-red-600 text-white">Member Profile &amp; Goals</button>
            <button type="button" data-pt-wtab="workout" class="px-3 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-700">Workout Plans</button>
            <button type="button" data-pt-wtab="diet" class="px-3 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-700">Diet Plans</button>
            <button type="button" data-pt-wtab="sessions" class="px-3 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-700">Sessions &amp; Attendance</button>
            <button type="button" data-pt-wtab="history" class="px-3 py-1.5 rounded-lg bg-white border border-slate-300 text-slate-700">History</button>
          </div>
          <div id="pt-wpanel-profile" class="pt-workspace-panel space-y-3 text-xs"></div>
          <div id="pt-wpanel-workout" class="pt-workspace-panel hidden space-y-3 text-xs"></div>
          <div id="pt-wpanel-diet" class="pt-workspace-panel hidden space-y-3 text-xs"></div>
          <div id="pt-wpanel-sessions" class="pt-workspace-panel hidden space-y-3 text-xs"></div>
          <div id="pt-wpanel-history" class="pt-workspace-panel hidden space-y-3 text-xs"></div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE: MONTHLY BMI ANALYTICS              -->
      <!-- ========================================== -->
      <div id="view-bmi" class="tab-content hidden space-y-5">
        <div class="flex items-center justify-end gap-2 flex-wrap">
          <select id="bmi-member-filter" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-auto sm:min-w-[180px]"></select>
          <input id="bmi-from" type="date" class="bg-white border border-slate-300 text-xs font-medium" title="From date" />
          <input id="bmi-to" type="date" class="bg-white border border-slate-300 text-xs font-medium" title="To date" />
          <button type="button" onclick="loadBmiSection()" class="px-3 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-xs font-semibold rounded-xl">Apply Filters</button>
          <button type="button" onclick="openBmiPrint()" class="px-3 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-xs font-semibold rounded-xl">Print / PDF</button>
          <button type="button" onclick="exportBmiCsv()" class="px-3 py-2 bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold rounded-xl">Export CSV</button>
          <button type="button" id="bmi-settings-toggle" onclick="toggleBmiSettings()" class="hidden px-3 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-xs font-semibold rounded-xl">BMI Policy</button>
        </div>
        <div id="bmi-settings-panel" class="hidden bg-white rounded-xl border border-slate-200 shadow-sm p-4 text-xs space-y-3">
          <div class="font-semibold text-slate-900">Organisation BMI Policy</div>
          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <label class="inline-flex items-center gap-2"><input type="checkbox" id="bmi-set-member-record" class="accent-red-600" /> Members can record own measurements</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" id="bmi-set-member-edit" class="accent-red-600" /> Members can edit own measurements</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" id="bmi-set-comments" class="accent-red-600" /> Show trainer comments to members</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" id="bmi-set-bp" class="accent-red-600" /> Show blood pressure to members</label>
          </div>
          <button type="button" onclick="saveBmiSettings()" class="px-3 py-1.5 rounded-lg bg-red-600 text-white font-semibold">Save BMI Policy</button>
        </div>
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-[11px] text-amber-900" id="bmi-caveat">BMI is a screening indicator only and is not a medical diagnosis. Children and adolescents require age-specific BMI-for-age percentile review; consult a qualified health professional for interpretation.</div>
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
          <div class="lg:col-span-4 bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
            <h3 class="text-sm font-semibold text-slate-900">Record Monthly Measurement</h3>
            <form id="bmi-record-form" class="grid grid-cols-2 gap-3 text-xs">
              <div class="col-span-2"><label class="block font-semibold text-slate-700 mb-1">Member *</label><select id="bmi-form-member" class="w-full" required></select></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Measurement date *</label><input id="bmi-date" type="date" class="w-full" required /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Height unit</label><select id="bmi-height-unit" class="w-full"><option value="cm">cm</option><option value="m">m</option><option value="in">in</option><option value="ft_in">ft + in</option></select></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Height *</label><input id="bmi-height" type="number" step="0.1" min="1" class="w-full" required /></div>
              <div id="bmi-height-in-wrap" class="hidden"><label class="block font-semibold text-slate-700 mb-1">Additional inches</label><input id="bmi-height-in" type="number" step="0.1" min="0" max="11.9" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Weight unit</label><select id="bmi-weight-unit" class="w-full"><option value="kg">kg</option><option value="lb">lb</option></select></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Weight *</label><input id="bmi-weight" type="number" step="0.1" min="1" class="w-full" required /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Measurement time</label><input id="bmi-time" type="time" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Waist (cm)</label><input id="bmi-waist" type="number" step="0.1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Hip (cm)</label><input id="bmi-hip" type="number" step="0.1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Body fat (%)</label><input id="bmi-body-fat" type="number" step="0.1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Lean mass (kg)</label><input id="bmi-lean-mass" type="number" step="0.1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Muscle mass (kg)</label><input id="bmi-muscle-mass" type="number" step="0.1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Body water (%)</label><input id="bmi-body-water" type="number" step="0.1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Bone mass (kg)</label><input id="bmi-bone-mass" type="number" step="0.1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Resting heart rate</label><input id="bmi-rhr" type="number" step="1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">BP systolic</label><input id="bmi-bp-sys" type="number" step="1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">BP diastolic</label><input id="bmi-bp-dia" type="number" step="1" class="w-full" /></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Source</label><select id="bmi-source" class="w-full"><option value="manual">Manual</option><option value="trainer">Trainer</option><option value="device">Device</option><option value="clinic">Clinic</option><option value="import">Import</option></select></div>
              <div><label class="block font-semibold text-slate-700 mb-1">Device / method</label><input id="bmi-device-method" type="text" class="w-full" placeholder="e.g. InBody, tape" /></div>
              <div class="col-span-2"><label class="block font-semibold text-slate-700 mb-1">Custom measurements (Label: value unit; one per line)</label><textarea id="bmi-custom" rows="2" class="w-full" placeholder="e.g. Neck: 38 cm"></textarea></div>
              <div class="col-span-2"><label class="block font-semibold text-slate-700 mb-1">Trainer reference</label><select id="bmi-trainer" class="w-full"><option value="">None</option></select></div>
              <div class="col-span-2"><label class="block font-semibold text-slate-700 mb-1">Trainer comment (visible per policy)</label><textarea id="bmi-trainer-comment" rows="2" class="w-full"></textarea></div>
              <div class="col-span-2"><label class="block font-semibold text-slate-700 mb-1">Notes</label><textarea id="bmi-notes" rows="2" class="w-full"></textarea></div>
              <div class="col-span-2"><button type="submit" class="w-full py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Save Measurement</button></div>
            </form>
            <div class="border-t border-slate-100 pt-3 space-y-2 text-xs">
              <div class="font-semibold text-slate-700">Display Preferences</div>
              <div class="grid grid-cols-3 gap-2">
                <select id="bmi-pref-unit" class="w-full"><option value="metric">Metric</option><option value="imperial">Imperial</option></select>
                <select id="bmi-pref-locale" class="w-full"><option value="en-IN">en-IN</option><option value="en-US">en-US</option><option value="en-GB">en-GB</option></select>
                <select id="bmi-pref-date" class="w-full"><option value="YYYY-MM-DD">YYYY-MM-DD</option><option value="DD/MM/YYYY">DD/MM/YYYY</option><option value="MM/DD/YYYY">MM/DD/YYYY</option><option value="DD MMM YYYY">DD MMM YYYY</option></select>
              </div>
              <button type="button" onclick="saveBmiPreferences()" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold">Save Preferences</button>
            </div>
          </div>
          <div class="lg:col-span-8 space-y-5">
            <div id="bmi-summary-cards" class="grid grid-cols-2 md:grid-cols-4 gap-3"></div>
            <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
              <div class="flex items-center justify-between"><h3 class="text-sm font-semibold text-slate-900">BMI &amp; Weight Trend</h3><span class="text-[11px] text-slate-500" id="bmi-formula-label">BMI = Weight (kg) / Height (m)²</span></div>
              <div id="bmi-charts" class="grid grid-cols-1 md:grid-cols-2 gap-4"></div>
              <div id="bmi-composition-charts" class="grid grid-cols-1 md:grid-cols-2 gap-4"></div>
              <div id="bmi-safeguards" class="text-[11px] text-slate-500 border-t border-slate-100 pt-3"></div>
            </div>
            <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
              <div class="flex items-center justify-between gap-2 flex-wrap"><h3 class="text-sm font-semibold text-slate-900">Period Comparisons</h3><select id="bmi-compare-period" onchange="renderBmiComparisons()" class="text-xs border border-slate-300 rounded-lg"><option value="monthly">Monthly</option><option value="quarterly">Quarterly</option><option value="yearly">Yearly</option></select></div>
              <div class="overflow-x-auto table-scroll-container"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2 px-2">Period</th><th class="py-2 px-2">Entries</th><th class="py-2 px-2">BMI change</th><th class="py-2 px-2">Weight change</th><th class="py-2 px-2">Body fat change</th><th class="py-2 px-2">Waist change</th><th class="py-2 px-2">WHR change</th></tr></thead><tbody id="bmi-comparisons-body" class="divide-y divide-slate-100"></tbody></table></div>
            </div>
            <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
              <div class="flex items-center justify-between gap-2"><h3 class="text-sm font-semibold text-slate-900">Goals</h3><span class="text-[11px] text-slate-500">Select a single member to manage goals</span></div>
              <div id="bmi-goals-list" class="space-y-2 text-xs"></div>
              <form id="bmi-goal-form" class="hidden grid grid-cols-2 md:grid-cols-4 gap-2 text-xs border-t border-slate-100 pt-3">
                <select id="bmi-goal-type" class="w-full"><option value="weight">Weight (kg)</option><option value="bmi">BMI</option><option value="waist">Waist (cm)</option><option value="hip">Hip (cm)</option><option value="body_fat">Body fat (%)</option><option value="lean_mass">Lean mass (kg)</option><option value="whr">WHR</option></select>
                <input id="bmi-goal-target" type="number" step="0.1" placeholder="Target value *" required class="w-full" />
                <input id="bmi-goal-date" type="date" class="w-full" title="Target date" />
                <div class="flex gap-2"><button type="submit" class="px-3 py-1.5 rounded-lg bg-red-600 text-white font-semibold">Add Goal</button></div>
                <input id="bmi-goal-notes" type="text" placeholder="Notes" class="w-full md:col-span-4" />
              </form>
            </div>
            <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
              <div class="p-3.5 border-b border-slate-100 font-semibold text-sm text-slate-900">Measurement History</div>
              <div class="overflow-x-auto table-scroll-container"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2.5 px-3">Date / time</th><th class="py-2.5 px-3">Member</th><th class="py-2.5 px-3">BMI</th><th class="py-2.5 px-3">Category</th><th class="py-2.5 px-3">Composition</th><th class="py-2.5 px-3">Recorded by / source</th><th class="py-2.5 px-3 text-right">Actions</th></tr></thead><tbody id="bmi-records-body" class="divide-y divide-slate-100"></tbody></table></div>
            </div>
            <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
              <div class="p-3.5 border-b border-slate-100 flex items-center justify-between gap-2 flex-wrap"><div class="font-semibold text-sm text-slate-900">Audit History</div><button type="button" onclick="loadBmiAudit()" class="text-[11px] font-semibold text-red-600 hover:underline">Refresh timeline</button></div>
              <div id="bmi-audit-timeline" class="p-4 text-xs space-y-2"></div>
            </div>
          </div>
        </div>
      </div>

      <!-- ========================================== -->
      <!-- MODULE 8.6: MEMBER / CANDIDATE PORTAL      -->
      <!-- ========================================== -->
      <div id="view-member-portal" class="tab-content hidden space-y-5">

        <!-- Member Section 1: My Profile (Default Landing) -->
        <div id="member-sec-profile" class="member-sec-panel hidden space-y-5">
          <div id="member-approval-banner" class="hidden rounded-xl border p-4 text-xs"></div>
          <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 items-stretch">
            <div class="lg:col-span-2 bg-white p-5 rounded-xl border border-slate-200 shadow-sm flex flex-col justify-between space-y-4">
              <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <h3 class="text-base font-semibold text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-red-600">badge</span>
                  <span>Membership Details</span>
                </h3>
                <span class="text-[11px] font-medium px-2.5 py-0.5 rounded-xl bg-emerald-50 text-emerald-700 border border-emerald-200">Live Member Record</span>
              </div>
              <div class="grid grid-cols-2 sm:grid-cols-3 gap-3 text-xs bg-slate-50 p-4 rounded-xl border border-slate-200">
                <div><span class="text-slate-400 block">Institution</span><strong id="mp-inst" class="font-medium text-slate-800">-</strong></div>
                <div><span class="text-slate-400 block">Branch</span><strong id="mp-branch" class="font-medium text-slate-800">-</strong></div>
                <div><span class="text-slate-400 block">Plan</span><strong id="mp-plan" class="font-medium text-slate-800">-</strong></div>
                <div><span class="text-slate-400 block">Attendance Days</span><strong id="mp-attendance" class="font-medium text-emerald-700">0</strong></div>
                <div><span class="text-slate-400 block">Join Date</span><strong id="mp-join-date" class="font-medium text-slate-800">-</strong></div>
                <div><span class="text-slate-400 block">Monthly Fee</span><strong id="mp-fee" class="font-medium text-slate-900">—</strong></div>
              </div>
              <div class="flex flex-wrap items-center gap-2.5 pt-1">
                <button type="button" onclick="switchMemberSection('fees')" class="px-4 py-2 bg-slate-900 hover:bg-slate-800 text-white text-xs font-semibold rounded-xl inline-flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">payments</span>
                  <span>Fees &amp; Payment</span>
                </button>
                <button type="button" onclick="switchMemberSection('support')" class="px-4 py-2 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 text-xs font-semibold rounded-xl inline-flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">support_agent</span>
                  <span>Raise Support Case</span>
                </button>
              </div>
            </div>

            <!-- Member Profile Card at Right (Consistent with Header/Staff Profile Card) -->
            <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-sm flex flex-col justify-between space-y-4">
              <div class="flex items-center gap-3.5 border-b border-slate-100 pb-3">
                <div class="relative shrink-0">
                  <img id="mp-avatar" src="assets/user.jpg" alt="Member" class="w-14 h-14 rounded-xl object-cover border border-red-500 bg-white" />
                  <button type="button" id="mp-avatar-upi-btn" class="hidden absolute -bottom-1 -right-1 w-7 h-7 rounded-lg border border-indigo-200 bg-white shadow-sm overflow-hidden p-0.5" title="UPI payment QR" onclick="openMemberAvatarUpiQr()">
                    <img id="mp-avatar-upi-thumb" src="" alt="UPI QR" class="w-full h-full object-contain" />
                  </button>
                </div>
                <div class="min-w-0">
                  <h3 id="mp-name" class="text-base font-semibold text-slate-900 truncate">Member Name</h3>
                  <div id="mp-code" class="font-mono text-xs text-red-600">-</div>
                  <div id="mp-rank" class="text-xs text-slate-500">-</div>
                </div>
              </div>
              <div class="space-y-2 text-xs text-slate-600">
                <div class="flex items-center justify-between"><span class="text-slate-400">Role:</span><span class="role-badge role-member">MEMBER</span></div>
                <div class="flex items-center justify-between"><span class="text-slate-400">Portal Access:</span><strong id="mp-portal-access-status" class="text-emerald-700">Active</strong></div>
              </div>
              <div class="space-y-2">
                <a id="mp-verify-link" href="verify" target="_blank" class="w-full py-2.5 bg-slate-900 hover:bg-slate-800 text-white text-xs font-medium rounded-xl flex items-center justify-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">qr_code_2</span>
                  <span>View Public Verification Profile</span>
                </a>
                <button type="button" onclick="openUserProfileModal()" class="w-full py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-medium rounded-xl border border-slate-200 flex items-center justify-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">manage_accounts</span>
                  <span>Account &amp; Password Settings</span>
                </button>
              </div>
            </div>
          </div>
          <div id="mp-idcard-section" class="hidden bg-white p-5 rounded-xl border border-slate-200 shadow-sm space-y-4">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3 gap-2">
              <h3 class="text-base font-semibold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">badge</span><span>My ID Card</span></h3>
              <div class="flex gap-2 text-xs font-semibold">
                <button type="button" onclick="downloadIDCardPNG('self','student')" class="px-3 py-1.5 rounded-xl bg-slate-900 hover:bg-slate-800 text-white inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">download</span>Download</button>
                <button type="button" onclick="printDocumentHtml('ID Card', document.getElementById('mp-idcard-mount').innerHTML)" class="px-3 py-1.5 rounded-xl bg-white border border-slate-300 hover:bg-slate-50 text-slate-800 inline-flex items-center gap-1"><span class="material-symbols-outlined text-sm">print</span>Print</button>
              </div>
            </div>
            <div id="mp-idcard-mount" class="flex justify-center overflow-hidden"></div>
          </div>
        </div>

        <!-- Member Section 2: Fees & Payment -->
        <div id="member-sec-fees" class="member-sec-panel hidden space-y-5">
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-stretch">
            <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-sm flex flex-col justify-between space-y-4">
              <div class="space-y-4">
                <div class="border-b border-slate-100 pb-3 flex items-center justify-between">
                  <h3 class="text-base font-semibold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-emerald-600">payments</span><span>Fee Payment</span></h3>
                  <span id="mp-gateway-badge" class="text-xs px-2.5 py-0.5 rounded-xl bg-slate-100 text-slate-600">Bank Transfer</span>
                </div>
                <div id="mp-bank-details-box" class="p-3.5 rounded-xl bg-slate-50 border border-slate-200 text-xs space-y-1"></div>
              </div>
              <form id="member-pay-form" class="space-y-3 text-xs">
                <div id="mp-payable-summary" class="rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-1.5">
                  <div class="flex items-center justify-between gap-2">
                    <span class="text-slate-600 font-semibold">Fee Status</span>
                    <span id="mp-dues-badge" class="text-[10px] px-2 py-0.5 rounded-full bg-slate-200 text-slate-700 font-semibold">—</span>
                  </div>
                  <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 text-center">
                    <div class="rounded-lg bg-white border border-slate-100 py-1.5"><div class="text-[10px] text-slate-500">Pending Dues</div><div id="mp-dues-due" class="font-bold text-slate-900">—</div></div>
                    <div class="rounded-lg bg-white border border-slate-100 py-1.5"><div class="text-[10px] text-slate-500">Paid</div><div id="mp-dues-paid" class="font-bold text-emerald-700">—</div></div>
                    <div class="rounded-lg bg-white border border-slate-100 py-1.5"><div id="mp-dues-payable-label" class="text-[10px] text-slate-500">Payable Now</div><div id="mp-dues-payable" class="font-bold text-indigo-700">—</div></div>
                  </div>
                </div>
                <div>
                  <label class="text-slate-700 block mb-1">Payment Mode * <span class="text-red-500 font-bold">(Must select)</span></label>
                  <div id="mp-pay-mode-group" class="space-y-1.5">
                    <label id="mp-pay-mode-upi-option" class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 cursor-pointer hover:border-red-300 has-checked:border-red-400 has-checked:bg-red-50">
                      <input type="radio" id="mp-pay-mode-upi" name="mp-pay-mode" value="upi" class="accent-red-600" />
                      <span class="font-medium text-slate-800">UPI — Pay Now (QR / UPI App)</span>
                    </label>
                    <label id="mp-pay-mode-netbanking-option" class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 cursor-pointer hover:border-red-300 has-checked:border-red-400 has-checked:bg-red-50">
                      <input type="radio" id="mp-pay-mode-netbanking" name="mp-pay-mode" value="netbanking" class="accent-red-600" />
                      <span class="font-medium text-slate-800">Net Banking — NEFT / IMPS Transfer (submit UTR)</span>
                    </label>
                    <label id="mp-pay-mode-bank_transfer-option" class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 cursor-pointer hover:border-red-300 has-checked:border-red-400 has-checked:bg-red-50">
                      <input type="radio" id="mp-pay-mode-bank_transfer" name="mp-pay-mode" value="bank_transfer" class="accent-red-600" />
                      <span class="font-medium text-slate-800">Bank / UPI Manual Transfer (submit UTR)</span>
                    </label>
                    <label id="mp-pay-gateway-option" class="hidden items-center gap-2 p-2.5 rounded-xl border border-slate-200 cursor-pointer hover:border-red-300 has-checked:border-red-400 has-checked:bg-red-50">
                      <input type="radio" name="mp-pay-mode" value="gateway" class="accent-red-600" />
                      <span class="font-medium text-slate-800">Online Gateway (Card / UPI via <span id="mp-gw-provider-label">Gateway</span>)</span>
                    </label>
                  </div>
                </div>
                <div>
                  <label class="text-slate-700 block mb-1">Amount to Pay</label>
                  <input type="number" id="mp-pay-amount" required min="1" step="0.01" value="" readonly class="w-full bg-slate-50 text-slate-900 font-semibold cursor-default" aria-readonly="true" />
                  <p id="mp-pay-amount-note" class="text-[10px] text-slate-500 mt-1">The payable amount is set by your centre.</p>
                  <div id="mp-partial-box" class="hidden mt-2 rounded-xl border border-slate-200 bg-white p-2.5 text-[11px] space-y-2">
                    <div id="mp-partial-status" class="text-slate-600"></div>
                    <button type="button" id="mp-partial-request-btn" onclick="openMemberPartialRequest()" class="hidden px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-800 font-semibold">Request a partial payment</button>
                  </div>
                </div>
                <div id="mp-upi-qr-box" class="hidden rounded-2xl border border-indigo-200 bg-gradient-to-br from-indigo-50 via-white to-emerald-50 p-3.5 space-y-3">
                  <div class="flex items-center justify-between gap-2 pb-2 border-b border-indigo-100">
                    <div class="flex items-center gap-1.5 text-[11px] text-slate-600">
                      <span class="material-symbols-outlined text-base text-emerald-600">verified_user</span>
                      <span>Secured by <strong id="mp-upi-platform-name" class="text-slate-900">OxyFit</strong></span>
                    </div>
                    <img id="mp-upi-platform-logo" src="" alt="" class="hidden h-6 max-w-[84px] object-contain" />
                  </div>
                  <div class="flex items-center gap-2.5">
                    <img id="mp-upi-logo" src="" alt="" class="hidden w-10 h-10 rounded-xl object-contain bg-white border border-slate-200 p-1" />
                    <div id="mp-upi-logo-fallback" class="w-10 h-10 rounded-xl bg-indigo-600 text-white flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-xl">qr_code_2</span></div>
                    <div class="min-w-0">
                      <div id="mp-upi-brand-name" class="font-bold text-slate-900 text-sm truncate">Institution UPI</div>
                      <div id="mp-upi-branch-label" class="text-[11px] text-slate-500 truncate"></div>
                    </div>
                  </div>
                  <div id="mp-upi-qr-canvas" class="mx-auto w-fit p-2 bg-white border border-slate-200 rounded-xl shadow-sm"></div>
                  <div class="rounded-xl bg-white/80 border border-slate-200 p-2.5 space-y-1 text-[11px]">
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-slate-500">Paying to</span>
                      <span id="mp-upi-payee-name" class="font-semibold text-slate-800 truncate">Institution</span>
                    </div>
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-slate-500">Amount</span>
                      <span id="mp-upi-amount-label" class="font-bold text-emerald-700">—</span>
                    </div>
                  </div>
                  <p id="mp-upi-guidance" class="text-center text-[11px] text-slate-500">Scan this QR with any UPI app, or tap <strong>Pay Now</strong> on your phone to open your installed UPI app.</p>
                  <div class="flex gap-2">
                    <button type="button" id="mp-upi-pay-now-btn" onclick="initiateMemberUpiOrder()" class="flex-1 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold rounded-xl text-xs flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-base">bolt</span><span>Pay Now</span></button>
                    <a id="mp-upi-open-link" href="#" style="display:none" class="flex-1 text-center py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold rounded-xl text-xs flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-base">open_in_new</span><span>Open UPI App</span></a>
                  </div>
                  <div id="mp-upi-status-box" class="hidden rounded-xl border p-2.5 space-y-1.5 text-[11px]">
                    <div class="flex items-center justify-between gap-2">
                      <span class="flex items-center gap-1.5 font-semibold">
                        <span id="mp-upi-status-badge" class="px-2 py-0.5 rounded-full text-[10px] bg-amber-100 text-amber-800">Pending</span>
                        <span id="mp-upi-status-title">Payment Status</span>
                      </span>
                      <button type="button" id="mp-upi-refresh-status-btn" onclick="refreshMemberUpiStatus()" class="px-2 py-1 rounded-lg bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 font-semibold text-[10px]">Refresh Status</button>
                    </div>
                    <ol id="mp-upi-steps" class="grid grid-cols-4 gap-1 text-[10px] font-semibold text-center"></ol>
                    <div id="mp-upi-status-text" class="text-slate-600"></div>
                    <button type="button" id="mp-upi-confirm-paid-btn" onclick="confirmMemberUpiPaid()" class="hidden w-full py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-xl text-xs">I have paid</button>
                    <div id="mp-upi-order-id" class="font-mono text-[10px] text-slate-400"></div>
                  </div>
                  <div id="mp-upi-order-note" class="hidden text-[11px] rounded-xl px-2.5 py-2 bg-amber-50 border border-amber-200 text-amber-800"></div>
                  <div class="pt-1 border-t border-indigo-100">
                    <button type="button" id="mp-upi-utr-toggle" onclick="toggleMemberUpiUtr()" class="text-[11px] text-indigo-700 hover:underline font-medium">Have the UPI reference (UTR)? Add it — optional</button>
                    <div id="mp-upi-utr-wrap" class="hidden space-y-1.5 pt-2">
                      <label class="text-slate-700 block font-semibold">UPI Reference / UTR <span class="font-normal text-slate-400">(optional — speeds up manual review)</span></label>
                      <input type="text" id="mp-upi-utr" placeholder="e.g. 412345678901" class="w-full font-mono" autocomplete="off" />
                      <button type="submit" id="mp-btn-confirm-upi" class="w-full py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-xl">Submit Reference for Verification</button>
                      <p class="text-[10px] text-slate-500">Your payment stays <strong>Pending</strong> until the server verifies it with the administration.</p>
                    </div>
                  </div>
                </div>
                <div id="mp-pay-customer-upi-wrap" class="hidden"><label class="text-slate-700 block mb-1">Your UPI ID (optional, for records)</label><input type="text" id="mp-pay-customer-upi" placeholder="yourname@okhdfc" class="w-full font-mono" /></div>
                <div id="mp-pay-ref-wrap" class="hidden"><label id="mp-pay-ref-label" class="text-slate-700 block mb-1">Transaction / UTR Reference * <span class="font-normal text-slate-400">(Bank transfer only)</span></label><input type="text" id="mp-pay-ref" placeholder="Enter Bank Transfer UTR / Reference" class="w-full font-mono" autocomplete="off" /><label for="mp-pay-transfer-date" class="text-slate-700 block mt-2 mb-1">Transfer date *</label><input type="date" id="mp-pay-transfer-date" class="w-full" /><label for="mp-pay-proof" class="text-slate-700 block mt-2 mb-1">Payment proof <span class="font-normal text-slate-400">(optional — screenshot or PDF receipt, max 5 MB)</span></label><input type="file" id="mp-pay-proof" accept="image/jpeg,image/png,image/webp,application/pdf" class="w-full text-xs" /></div>
                <div id="mp-pay-no-methods" class="hidden text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2">No online payment methods are currently enabled for this institution. Please contact the administration.</div>
                <div class="flex gap-2">
                  <button type="submit" id="mp-btn-pay-bank" class="flex-1 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-medium rounded-xl">Continue</button>
                  <button type="button" id="mp-btn-pay-gateway" onclick="submitMemberGatewayPayment()" class="hidden flex-1 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-medium rounded-xl">Pay Online Now</button>
                </div>
              </form>
            </div>

            <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden flex flex-col">
              <div class="p-4 border-b border-slate-100 font-semibold text-sm text-slate-900">Recent Payment History</div>
              <div class="overflow-x-auto flex-1 table-scroll-container">
                <table class="w-full text-left text-xs">
                  <thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200">
                    <tr><th class="py-2.5 px-4">Receipt #</th><th class="py-2.5 px-4">Category</th><th class="py-2.5 px-4">Amount</th><th class="py-2.5 px-4">Date</th></tr>
                  </thead>
                  <tbody id="mp-invoices-body" class="divide-y divide-slate-100"></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- Member Section 3: Support Cases -->
        <div id="member-sec-support" class="member-sec-panel hidden space-y-5">
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-stretch">
            <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-sm flex flex-col justify-between space-y-4">
              <div class="border-b border-slate-100 pb-3">
                <h3 class="text-base font-semibold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">support_agent</span><span>Submit Support Case</span></h3>
                <p class="text-xs text-slate-500">Generates a tracked Support Ticket ID automatically.</p>
              </div>
              <form id="member-support-form" class="space-y-3 text-xs flex-1 flex flex-col justify-between">
                <div class="space-y-3">
                  <div>
                    <label class="text-slate-700 block mb-1">Category</label>
                    <select id="mp-tkt-category" class="w-full">
                      <option value="Membership & Profile">Membership &amp; Profile</option>
                      <option value="Fee Payment & Receipt">Fee Payment &amp; Receipt</option>
                      <option value="Attendance & Schedule">Attendance &amp; Schedule</option>
                      <option value="General Query">General Query</option>
                    </select>
                  </div>
                  <div><label class="text-slate-700 block mb-1">Subject *</label><input type="text" id="mp-tkt-subject" required placeholder="Brief summary of your query" class="w-full" /></div>
                  <div><label class="text-slate-700 block mb-1">Details *</label><textarea id="mp-tkt-desc" rows="4" required placeholder="Describe your query or issue..." class="w-full"></textarea></div>
                  <input type="hidden" id="mp-tkt-form-token" value="" />
                  <div class="hidden" aria-hidden="true"><input type="text" id="mp-tkt-hp" name="website" tabindex="-1" autocomplete="off" /></div>
                  <p class="hidden" id="mp-tkt-form-token-error" role="alert"></p>
                </div>
                <button type="submit" class="w-full py-2.5 bg-red-600 hover:bg-red-700 text-white font-medium rounded-xl">Submit Support Case</button>
              </form>
            </div>

            <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden flex flex-col">
              <div class="p-4 border-b border-slate-100 font-semibold text-sm text-slate-900">My Support Cases</div>
              <div class="overflow-x-auto flex-1 table-scroll-container">
                <table class="w-full text-left text-xs">
                  <thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200">
                    <tr><th class="py-2.5 px-4">Ticket ID</th><th class="py-2.5 px-4">Subject</th><th class="py-2.5 px-4">Status</th><th class="py-2.5 px-4">Reply</th></tr>
                  </thead>
                  <tbody id="mp-tickets-body" class="divide-y divide-slate-100"></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- Member Section 4: Attendance & Training Schedule -->
        <div id="member-sec-attendance" class="member-sec-panel hidden space-y-5">
          <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-stretch">
            <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden flex flex-col">
              <div class="p-4 border-b border-slate-100 font-semibold text-sm text-slate-900">Recent Attendance Check-Ins</div>
              <div class="overflow-x-auto flex-1 table-scroll-container">
                <table class="w-full text-left text-xs">
                  <thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200">
                    <tr><th class="py-2.5 px-4">Date</th><th class="py-2.5 px-4">Time</th><th class="py-2.5 px-4">Branch</th><th class="py-2.5 px-4">Status</th></tr>
                  </thead>
                  <tbody id="mp-attendance-body" class="divide-y divide-slate-100"></tbody>
                </table>
              </div>
            </div>
            <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden flex flex-col">
              <div class="p-4 border-b border-slate-100 font-semibold text-sm text-slate-900">Branch Training Schedule</div>
              <div class="overflow-x-auto flex-1 table-scroll-container">
                <table class="w-full text-left text-xs">
                  <thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200">
                    <tr><th class="py-2.5 px-4">Day</th><th class="py-2.5 px-4">Timing</th><th class="py-2.5 px-4">Session</th></tr>
                  </thead>
                  <tbody id="mp-schedule-body" class="divide-y divide-slate-100"></tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- Member Section 5: My Training (PT) -->
        <div id="member-sec-training" class="member-sec-panel hidden space-y-5">
          <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-sm space-y-4">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3">
              <h3 class="text-base font-semibold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">fitness_center</span><span>My Personal Training</span></h3>
              <button type="button" onclick="loadMemberTrainingSection()" class="px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold">Refresh</button>
            </div>
            <div id="member-pt-content" class="space-y-4 text-xs"></div>
          </div>
        </div>

        <!-- Member Section 6: My BMI -->
        <div id="member-sec-bmi" class="member-sec-panel hidden space-y-5">
          <div class="rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-[11px] text-amber-900">BMI is a screening indicator only and is not a medical diagnosis. Children and adolescents require age-specific BMI-for-age percentile review. Your data is private and visible only to you and authorised trainers or administrators.</div>
          <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
            <div class="lg:col-span-4 bg-white p-5 rounded-xl border border-slate-200 shadow-sm space-y-3">
              <div class="flex items-center justify-between gap-2"><h3 class="text-base font-semibold text-slate-900">Add My Measurement</h3><div class="flex gap-1.5"><button type="button" onclick="openMemberBmiPrint()" class="px-2 py-1 rounded-lg bg-slate-100 text-[10px] font-semibold">Print</button><button type="button" onclick="exportMemberBmiCsv()" class="px-2 py-1 rounded-lg bg-slate-100 text-[10px] font-semibold">CSV</button></div></div>
              <div id="member-bmi-policy-note" class="text-[11px] text-slate-500"></div>
              <form id="member-bmi-form" class="grid grid-cols-2 gap-3 text-xs">
                <div><label class="block font-semibold text-slate-700 mb-1">Date *</label><input id="mbmi-date" type="date" class="w-full" required /></div>
                <div><label class="block font-semibold text-slate-700 mb-1">Time</label><input id="mbmi-time" type="time" class="w-full" /></div>
                <div><label class="block font-semibold text-slate-700 mb-1">Height (cm) *</label><input id="mbmi-height" type="number" step="0.1" min="1" class="w-full" required /></div>
                <div><label class="block font-semibold text-slate-700 mb-1">Weight (kg) *</label><input id="mbmi-weight" type="number" step="0.1" min="1" class="w-full" required /></div>
                <div><label class="block font-semibold text-slate-700 mb-1">Waist (cm)</label><input id="mbmi-waist" type="number" step="0.1" class="w-full" /></div>
                <div><label class="block font-semibold text-slate-700 mb-1">Hip (cm)</label><input id="mbmi-hip" type="number" step="0.1" class="w-full" /></div>
                <div><label class="block font-semibold text-slate-700 mb-1">Body fat (%)</label><input id="mbmi-body-fat" type="number" step="0.1" class="w-full" /></div>
                <div><label class="block font-semibold text-slate-700 mb-1">Lean mass (kg)</label><input id="mbmi-lean-mass" type="number" step="0.1" class="w-full" /></div>
                <div class="col-span-2"><label class="block font-semibold text-slate-700 mb-1">Notes</label><textarea id="mbmi-notes" rows="2" class="w-full"></textarea></div>
                <div class="col-span-2"><button type="submit" class="w-full py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Save Measurement</button></div>
              </form>
              <div class="border-t border-slate-100 pt-3">
                <div class="font-semibold text-slate-700 mb-2">My Goals</div>
                <div id="member-bmi-goals" class="space-y-1.5 text-xs"></div>
              </div>
            </div>
            <div class="lg:col-span-8 space-y-5">
              <div id="member-bmi-summary" class="grid grid-cols-2 md:grid-cols-4 gap-3"></div>
              <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
                <h3 class="text-sm font-semibold text-slate-900">My BMI &amp; Weight Trend</h3>
                <div id="member-bmi-charts" class="grid grid-cols-1 md:grid-cols-2 gap-4"></div>
                <div id="member-bmi-composition-charts" class="grid grid-cols-1 md:grid-cols-2 gap-4"></div>
              </div>
              <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 space-y-3">
                <h3 class="text-sm font-semibold text-slate-900">My Comparisons</h3>
                <div id="member-bmi-comparisons" class="overflow-x-auto text-xs"></div>
              </div>
              <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                <div class="p-3.5 border-b border-slate-100 font-semibold text-sm text-slate-900">My Lifetime History</div>
                <div class="overflow-x-auto table-scroll-container"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2.5 px-3">Date / time</th><th class="py-2.5 px-3">BMI</th><th class="py-2.5 px-3">Category</th><th class="py-2.5 px-3">Composition</th><th class="py-2.5 px-3">Notes / trainer comment</th><th class="py-2.5 px-3 text-right">Actions</th></tr></thead><tbody id="member-bmi-body" class="divide-y divide-slate-100"></tbody></table></div>
              </div>
              <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                <div class="font-semibold text-sm text-slate-900 mb-2">My Measurement Timeline</div>
                <div id="member-bmi-timeline" class="space-y-2 text-xs"></div>
              </div>
            </div>
          </div>
        </div>

      </div>

      <!-- ========================================== -->
      <!-- MODULE 9: SYSTEM ADMINISTRATION PANEL      -->
      <!-- ========================================== -->
      <div id="view-admin-settings" class="tab-content hidden space-y-5">
        <div class="space-y-5">
          <!-- Area 0.5: Root-Only Multi-Branch Management (Single Organization) -->
          <div id="admin-sec-branches" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-teal-600">apartment</span>
                  <span>Multi-Branch Management</span>
                </h3>
                <p class="text-xs text-slate-500">Add and edit branches, switch them on or off, and drag a branch to the top to make it the default.</p>
              </div>
              <div class="flex items-center gap-2 flex-wrap">
                <button type="button" data-perm="branches:create" onclick="openAddRootBranchModal()" class="action-btn-write px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold text-xs rounded-xl shadow flex items-center gap-1.5 shrink-0">
                  <span class="material-symbols-outlined text-sm">add_business</span>
                  <span>+ Create Branch</span>
                </button>
              </div>
            </div>
            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-3 px-4">Branch Name & Code</th>
                    <th class="py-3 px-4">City / Contact</th>
                    <th class="py-3 px-4">Status</th>
                    <th class="py-3 px-4 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody id="root-branches-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
          </div>

          <!-- Area 1: Branding & Config (ROOT only — hidden from Admin) -->
          <div id="admin-sec-branding" class="admin-tab-area oxy-sec hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="oxy-page-header oxy-sec-header">
              <div class="min-w-0">
                <h3 class="oxy-page-title font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">tune</span><span>Branding &amp; Application Configuration</span></h3>
                <p class="oxy-page-sub text-xs text-slate-500">Your business details, wording, logos and how they appear across the app, receipts and ID cards.</p>
              </div>
              <span id="branding-scope-badge" class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200">Platform / Tenant Scoped</span>
            </div>
            <div class="oxy-sec-body">
            <div class="oxy-cfg-layout text-xs">
              <nav class="oxy-cfg-nav" id="branding-nav" aria-label="Branding sections">
              <button type="button" data-cfg-tab="business" onclick="setBrandingTab('business')" class="active"><span class="material-symbols-outlined">storefront</span><span><strong>Business</strong><small>Type, wording &amp; region</small></span></button>
              <button type="button" data-cfg-tab="identity" onclick="setBrandingTab('identity')"><span class="material-symbols-outlined">palette</span><span><strong>Brand identity</strong><small>Name, colour &amp; logos</small></span></button>
              <button type="button" data-cfg-tab="links" onclick="setBrandingTab('links')"><span class="material-symbols-outlined">contact_page</span><span><strong>Links &amp; contact</strong><small>Receipts, footer &amp; legal</small></span></button>
              <button type="button" data-cfg-tab="placement" onclick="setBrandingTab('placement')"><span class="material-symbols-outlined">view_quilt</span><span><strong>Logo placement</strong><small>Sidebar, login &amp; mobile</small></span></button>
              <button type="button" data-cfg-tab="idcard" onclick="setBrandingTab('idcard')"><span class="material-symbols-outlined">badge</span><span><strong>ID cards</strong><small>Card design</small></span></button>
              <button type="button" data-cfg-tab="portals" onclick="setBrandingTab('portals')"><span class="material-symbols-outlined">toggle_on</span><span><strong>Portals</strong><small>Public access</small></span></button>
              <button type="button" data-cfg-tab="website" class="root-only-nav" onclick="setBrandingTab('website')"><span class="material-symbols-outlined">web</span><span><strong>Website</strong><small>Banner &amp; Instagram</small></span></button>
              </nav>
              <div class="oxy-cfg-panels min-w-0">
              <section data-cfg-panel="business" class="oxy-cfg-panel">
                <header class="oxy-cfg-panel-head"><span class="material-symbols-outlined">storefront</span><div><h4>Business</h4><p>Tell OxyFit what kind of business you run and the words you use.</p></div></header>
            <div id="admin-business-category-card" class="space-y-4 text-xs">
              <div class="oxy-cfg-group">
                <div class="oxy-cfg-group-head"><h5>Business type</h5><p>Choose the kind of business. OxyFit adjusts its default modules and wording to match.</p></div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                  <div class="sm:col-span-2"><label for="cfg-business-category" class="font-semibold text-slate-700 block mb-1">Business category</label><select id="cfg-business-category" class="w-full"></select></div>
                </div>
              </div>
              <div class="oxy-cfg-group">
                <div class="oxy-cfg-group-head"><h5>Your wording</h5><p>The words members and staff see across the app, receipts and messages.</p></div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div><label for="cfg-term-member" class="font-semibold text-slate-700 block mb-1">Member label</label><input type="text" id="cfg-term-member" class="w-full" placeholder="Member" maxlength="60" /></div>
                    <div><label for="cfg-term-member-plural" class="font-semibold text-slate-700 block mb-1">Members (plural)</label><input type="text" id="cfg-term-member-plural" class="w-full" placeholder="Members" maxlength="60" /></div>
                    <div><label for="cfg-term-staff" class="font-semibold text-slate-700 block mb-1">Staff / trainer label</label><input type="text" id="cfg-term-staff" class="w-full" placeholder="Trainer" maxlength="60" /></div>
                    <div><label for="cfg-term-branch" class="font-semibold text-slate-700 block mb-1">Branch label</label><input type="text" id="cfg-term-branch" class="w-full" placeholder="Branch" maxlength="60" /></div>
                </div>
              </div>
              <div class="oxy-cfg-group">
                <div class="oxy-cfg-group-head"><h5>Region &amp; domain</h5><p>Currency and time zone for fees, receipts and schedules.</p></div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div><label for="cfg-currency" class="font-semibold text-slate-700 block mb-1">Currency code</label><input type="text" id="cfg-currency" class="w-full" placeholder="INR" maxlength="10" /></div>
                    <div><label for="cfg-timezone" class="font-semibold text-slate-700 block mb-1">Time zone</label><input type="text" id="cfg-timezone" class="w-full" placeholder="Asia/Kolkata" maxlength="64" /></div>
                    <div class="sm:col-span-2"><label for="cfg-institution-domain" class="font-semibold text-slate-700 block mb-1">Custom domain (optional)</label><input type="text" id="cfg-institution-domain" class="w-full" placeholder="club.yourdomain.com" maxlength="255" /><p class="text-[10px] text-slate-400 mt-1">When set, this address shows this organisation's branding. Leave blank for the shared address.</p></div>
                </div>
              </div>
              <div class="oxy-cfg-savebar"><span>Business settings are saved separately from branding.</span><button type="button" data-oxy-save="1" data-required-perm="settings:configure" onclick="saveBusinessCategorySettings()" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">save</span>Save Business Settings</button></div>
            </div>
              </section>
              <form id="admin-config-form" data-required-perm="settings:configure" class="text-xs">
              <section data-cfg-panel="identity" class="oxy-cfg-panel hidden">
                <header class="oxy-cfg-panel-head"><span class="material-symbols-outlined">palette</span><div><h4>Brand identity</h4><p>Your name, colour and logos.</p></div></header>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Name &amp; colour</h5><p>Shown in the sidebar, login page, receipts and emails.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="root-only-nav sm:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div><label for="cfg-app-title" class="font-semibold text-slate-700 block mb-1">Application title</label><input type="text" id="cfg-app-title" class="w-full" placeholder="" maxlength="120" /></div>
                    <div><label for="cfg-app-version" class="font-semibold text-slate-700 block mb-1">Application version</label><input type="text" id="cfg-app-version" readonly class="w-full bg-slate-100 font-mono" title="Managed in Version &amp; Releases" /><p class="text-[10px] text-slate-400 mt-1">Updated automatically with each release.</p></div>
                    </div>
                    <div><label for="cfg-app-subtitle" class="font-semibold text-slate-700 block mb-1">Organisation name *</label><input type="text" id="cfg-app-subtitle" required class="w-full" maxlength="120" /></div>
                    <div><label for="cfg-primary-color" class="font-semibold text-slate-700 block mb-1">Brand accent colour</label><div class="flex items-center gap-2"><input type="color" class="oxy-cfg-swatch" aria-label="Pick accent colour" oninput="document.getElementById('cfg-primary-color').value=this.value" /><input type="text" id="cfg-primary-color" value="#DA092D" placeholder="#DA092D" class="w-full font-mono" pattern="^#[0-9a-fA-F]{6}$" oninput="if(/^#[0-9a-fA-F]{6}$/.test(this.value))this.previousElementSibling.value=this.value" /></div></div>
                  </div>
                </div>
                <div>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Logos &amp; images</h5><p>Upload images or paste a link. Use a transparent PNG for the best result.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="sm:col-span-2">
                    <div class="oxy-cfg-upload">
                      <img id="cfg-logo-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                      <div class="min-w-0 flex-1 space-y-1.5">
                        <label for="cfg-logo-url" class="font-semibold text-slate-700 block">Full logo</label>
                        <input type="text" id="cfg-logo-url" class="w-full" placeholder="assets/oxyfit-logo.png" />
                        <div class="flex items-center gap-2 flex-wrap">
                          <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                            <span class="material-symbols-outlined text-sm">upload</span> Upload
                            <input type="file" class="hidden brand-upload-input" id="cfg-logo-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="logo" data-brand-target="cfg-logo-url" data-brand-preview="cfg-logo-preview" />
                          </label>
                          <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-logo-url" data-brand-preview="cfg-logo-preview">Reset</button>
                          <span class="text-[10px] text-slate-400">Wide logo, PNG, JPG or WebP up to 5 MB</span>
                        </div>
                      </div>
                    </div>
                    </div>
                    <div>
                    <div class="oxy-cfg-upload">
                      <img id="cfg-app-icon-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                      <div class="min-w-0 flex-1 space-y-1.5">
                        <label for="cfg-app-icon" class="font-semibold text-slate-700 block">Icon (app &amp; PWA)</label>
                        <input type="text" id="cfg-app-icon" class="w-full" placeholder="assets/oxyfit-icon.png" />
                        <div class="flex items-center gap-2 flex-wrap">
                          <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                            <span class="material-symbols-outlined text-sm">upload</span> Upload
                            <input type="file" class="hidden brand-upload-input" id="cfg-appicon-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="appicon" data-brand-target="cfg-app-icon" data-brand-preview="cfg-app-icon-preview" />
                          </label>
                          <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-app-icon" data-brand-preview="cfg-app-icon-preview">Reset</button>
                          <span class="text-[10px] text-slate-400">Square, at least 192 px</span>
                        </div>
                      </div>
                    </div>
                    </div>
                    <div>
                    <div class="oxy-cfg-upload">
                      <img id="cfg-favicon-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                      <div class="min-w-0 flex-1 space-y-1.5">
                        <label for="cfg-favicon-url" class="font-semibold text-slate-700 block">Browser favicon</label>
                        <input type="text" id="cfg-favicon-url" class="w-full" placeholder="assets/oxyfit-icon.png" />
                        <div class="flex items-center gap-2 flex-wrap">
                          <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                            <span class="material-symbols-outlined text-sm">upload</span> Upload
                            <input type="file" class="hidden brand-upload-input" id="cfg-favicon-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="favicon" data-brand-target="cfg-favicon-url" data-brand-preview="cfg-favicon-preview" />
                          </label>
                          <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-favicon-url" data-brand-preview="cfg-favicon-preview">Reset</button>
                          <span class="text-[10px] text-slate-400">Square, 32–64 px</span>
                        </div>
                      </div>
                    </div>
                    </div>
                    <div class="sm:col-span-2">
                    <div class="oxy-cfg-upload">
                      <img id="cfg-login-background-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                      <div class="min-w-0 flex-1 space-y-1.5">
                        <label for="cfg-login-background-url" class="font-semibold text-slate-700 block">Login background</label>
                        <input type="text" id="cfg-login-background-url" class="w-full" placeholder="assets/brandkit/backgrounds/Oxyfit-Studio.png" />
                        <div class="flex items-center gap-2 flex-wrap">
                          <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                            <span class="material-symbols-outlined text-sm">upload</span> Upload
                            <input type="file" class="hidden brand-upload-input" id="cfg-loginbackground-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="loginbackground" data-brand-target="cfg-login-background-url" data-brand-preview="cfg-login-background-preview" />
                          </label>
                          <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-login-background-url" data-brand-preview="cfg-login-background-preview">Reset</button>
                          <span class="text-[10px] text-slate-400">Landscape photo, JPG or WebP up to 5 MB</span>
                        </div>
                      </div>
                    </div>
                    </div>
                  </div>
                </div>
                </div>
              </section>
              <section data-cfg-panel="links" class="oxy-cfg-panel hidden">
                <header class="oxy-cfg-panel-head"><span class="material-symbols-outlined">contact_page</span><div><h4>Links &amp; contact</h4><p>How customers reach you, and the links in your footer.</p></div></header>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Receipts &amp; messages</h5><p>Printed on receipts and added to WhatsApp messages.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div><label for="cfg-receipt-header" class="font-semibold text-slate-700 block mb-1">Receipt header title</label><input type="text" id="cfg-receipt-header" class="w-full" placeholder="Your business name" maxlength="200" /></div>
                    <div><label for="cfg-wa-signature" class="font-semibold text-slate-700 block mb-1">WhatsApp signature</label><input type="text" id="cfg-wa-signature" class="w-full" placeholder="— Team Peak Fitness" maxlength="200" /></div>
                  </div>
                </div>
                <div>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Contact details</h5><p>Shown on the login page, receipts and ID cards.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div><label for="cfg-contact-phone" class="font-semibold text-slate-700 block mb-1">Contact phone</label><input type="text" id="cfg-contact-phone" class="w-full" placeholder="e.g. +91 98765 43210" maxlength="40" /></div>
                    <div><label for="cfg-contact-email" class="font-semibold text-slate-700 block mb-1">Contact email</label><input type="text" id="cfg-contact-email" class="w-full" placeholder="e.g. contact@yourbusiness.com" maxlength="160" /></div>
                  </div>
                </div>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Footer &amp; legal links</h5><p>Links shown in the app footer and on the login page.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div><label for="cfg-footer-text" class="font-semibold text-slate-700 block mb-1">Footer text</label><input type="text" id="cfg-footer-text" class="w-full" placeholder="OxyFit" maxlength="200" /></div>
                    <div><label for="cfg-footer-link" class="font-semibold text-slate-700 block mb-1">Footer link</label><input type="text" id="cfg-footer-link" class="w-full" placeholder="<?= htmlspecialchars(OXYFIT_PUBLIC_URL, ENT_QUOTES, 'UTF-8') ?>" /></div>
                    <div><label for="cfg-support-url" class="font-semibold text-slate-700 block mb-1">Support page</label><input type="text" id="cfg-support-url" class="w-full" placeholder="<?= htmlspecialchars(OXYFIT_PUBLIC_URL . '/support', ENT_QUOTES, 'UTF-8') ?>" /></div>
                    <div><label for="cfg-privacy-url" class="font-semibold text-slate-700 block mb-1">Privacy policy</label><input type="text" id="cfg-privacy-url" class="w-full" placeholder="<?= htmlspecialchars(OXYFIT_PUBLIC_URL . '/privacy', ENT_QUOTES, 'UTF-8') ?>" /></div>
                    <div class="sm:col-span-2"><label for="cfg-terms-url" class="font-semibold text-slate-700 block mb-1">Terms of service</label><input type="text" id="cfg-terms-url" class="w-full" placeholder="<?= htmlspecialchars(OXYFIT_PUBLIC_URL . '/terms', ENT_QUOTES, 'UTF-8') ?>" /></div>
                    <div class="sm:col-span-2"><label for="cfg-legal-content" class="font-semibold text-slate-700 block mb-1">Copyright &amp; legal note</label><textarea id="cfg-legal-content" rows="3" class="w-full"></textarea><p class="text-[10px] text-slate-400 mt-1">Shown in the footer. Up to 20,000 characters.</p></div>
                  </div>
                </div>
                </div>
              </section>
              <section data-cfg-panel="placement" class="oxy-cfg-panel hidden">
                <header class="oxy-cfg-panel-head"><span class="material-symbols-outlined">view_quilt</span><div><h4>Logo placement</h4><p>Choose what appears in the sidebar, on the login page and on phones.</p></div></header>
                <p class="oxy-cfg-note">Leave an override blank to use the logo and title from Brand identity.</p>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Sidebar</h5><p>The logo block at the top of the menu.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-sidebar-show-logo" class="oxy-check" /> Show logo</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-sidebar-show-title" class="oxy-check" /> Show title</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-sidebar-show-subtitle" class="oxy-check" /> Show subtitle</label>
                    </div>
                    <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-sidebar-logo-full" class="oxy-check" onchange="syncLogoDisplayMode('sidebar', this)" /> Full logo</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-sidebar-logo-icon-only" class="oxy-check" onchange="syncLogoDisplayMode('sidebar', this)" /> Icon only</label>
                    </div>
                    <div class="sm:col-span-2">
                    <div class="oxy-cfg-upload">
                      <img id="cfg-sidebar-logo-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                      <div class="min-w-0 flex-1 space-y-1.5">
                        <label for="cfg-sidebar-logo-url" class="font-semibold text-slate-700 block">Sidebar logo override</label>
                        <input type="text" id="cfg-sidebar-logo-url" class="w-full" placeholder="Uses the full logo" />
                        <div class="flex items-center gap-2 flex-wrap">
                          <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                            <span class="material-symbols-outlined text-sm">upload</span> Upload
                            <input type="file" class="hidden brand-upload-input" id="cfg-sidebarlogo-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="sidebarlogo" data-brand-target="cfg-sidebar-logo-url" data-brand-preview="cfg-sidebar-logo-preview" />
                          </label>
                          <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-sidebar-logo-url" data-brand-preview="cfg-sidebar-logo-preview">Reset</button>
                          <span class="text-[10px] text-slate-400">PNG, JPG or WebP up to 5 MB</span>
                        </div>
                      </div>
                    </div>
                    </div>
                    <div><label for="cfg-sidebar-title" class="font-semibold text-slate-700 block mb-1">Sidebar title override</label><input type="text" id="cfg-sidebar-title" class="w-full" placeholder="Uses the application title" maxlength="120" /></div>
                    <div><label for="cfg-sidebar-subtitle" class="font-semibold text-slate-700 block mb-1">Sidebar subtitle override</label><input type="text" id="cfg-sidebar-subtitle" class="w-full" placeholder="Uses the footer text" maxlength="120" /></div>
                  </div>
                </div>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Login page</h5><p>What people see before they sign in.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-login-show-logo" class="oxy-check" /> Show logo</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-login-show-title" class="oxy-check" /> Show title</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-login-show-subtitle" class="oxy-check" /> Show subtitle</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-login-show-version" class="oxy-check" /> Show version</label>
                    </div>
                    <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-login-logo-full" class="oxy-check" onchange="syncLogoDisplayMode('login', this)" /> Full logo</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-login-logo-icon-only" class="oxy-check" onchange="syncLogoDisplayMode('login', this)" /> Icon only</label>
                    </div>
                    <div class="sm:col-span-2">
                    <div class="oxy-cfg-upload">
                      <img id="cfg-login-logo-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                      <div class="min-w-0 flex-1 space-y-1.5">
                        <label for="cfg-login-logo-url" class="font-semibold text-slate-700 block">Login logo override</label>
                        <input type="text" id="cfg-login-logo-url" class="w-full" placeholder="Uses the icon" />
                        <div class="flex items-center gap-2 flex-wrap">
                          <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                            <span class="material-symbols-outlined text-sm">upload</span> Upload
                            <input type="file" class="hidden brand-upload-input" id="cfg-loginlogo-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="loginlogo" data-brand-target="cfg-login-logo-url" data-brand-preview="cfg-login-logo-preview" />
                          </label>
                          <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-login-logo-url" data-brand-preview="cfg-login-logo-preview">Reset</button>
                          <span class="text-[10px] text-slate-400">PNG, JPG or WebP up to 5 MB</span>
                        </div>
                      </div>
                    </div>
                    </div>
                    <div><label for="cfg-login-title" class="font-semibold text-slate-700 block mb-1">Login title override</label><input type="text" id="cfg-login-title" class="w-full" placeholder="Uses the application title" maxlength="120" /></div>
                    <div><label for="cfg-login-subtitle" class="font-semibold text-slate-700 block mb-1">Login subtitle override</label><input type="text" id="cfg-login-subtitle" class="w-full" placeholder="Uses the organisation name" maxlength="120" /></div>
                  </div>
                </div>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Mobile header</h5><p>The top bar on phones.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-mobile-show-logo" class="oxy-check" /> Show logo</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-mobile-show-title" class="oxy-check" /> Show title</label>
                    </div>
                    <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-mobile-logo-full" class="oxy-check" onchange="syncLogoDisplayMode('mobile', this)" /> Full logo</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-mobile-logo-icon-only" class="oxy-check" onchange="syncLogoDisplayMode('mobile', this)" /> Icon only</label>
                    </div>
                    <div class="sm:col-span-2">
                    <div class="oxy-cfg-upload">
                      <img id="cfg-mobile-logo-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                      <div class="min-w-0 flex-1 space-y-1.5">
                        <label for="cfg-mobile-logo-url" class="font-semibold text-slate-700 block">Mobile logo override</label>
                        <input type="text" id="cfg-mobile-logo-url" class="w-full" placeholder="Uses the icon" />
                        <div class="flex items-center gap-2 flex-wrap">
                          <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                            <span class="material-symbols-outlined text-sm">upload</span> Upload
                            <input type="file" class="hidden brand-upload-input" id="cfg-mobilelogo-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="mobilelogo" data-brand-target="cfg-mobile-logo-url" data-brand-preview="cfg-mobile-logo-preview" />
                          </label>
                          <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-mobile-logo-url" data-brand-preview="cfg-mobile-logo-preview">Reset</button>
                          <span class="text-[10px] text-slate-400">PNG, JPG or WebP up to 5 MB</span>
                        </div>
                      </div>
                    </div>
                    </div>
                    <div class="sm:col-span-2"><label for="cfg-mobile-title" class="font-semibold text-slate-700 block mb-1">Mobile title override</label><input type="text" id="cfg-mobile-title" class="w-full" placeholder="Uses the application title" maxlength="120" /></div>
                  </div>
                </div>
              </section>
              <section data-cfg-panel="idcard" class="oxy-cfg-panel hidden">
                <header class="oxy-cfg-panel-head"><span class="material-symbols-outlined">badge</span><div><h4>ID cards</h4><p>How digital ID cards look for members and staff.</p></div></header>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Card design</h5><p>Applies to member and staff cards, previews and PNG downloads.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-idcard-show-logo" class="oxy-check" /> Show logo</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-idcard-show-title" class="oxy-check" /> Show title</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-idcard-show-branch" class="oxy-check" /> Show branch</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-idcard-show-contact" class="oxy-check" /> Show contact</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-idcard-show-qr" class="oxy-check" /> Show QR code</label>
                    </div>
                    <div class="sm:col-span-2 flex flex-wrap items-center gap-x-5 gap-y-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-idcard-logo-full" class="oxy-check" onchange="syncLogoDisplayMode('idcard', this)" /> Full logo</label>
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-idcard-logo-icon-only" class="oxy-check" onchange="syncLogoDisplayMode('idcard', this)" /> Icon only</label>
                    </div>
                    <div class="sm:col-span-2">
                    <div class="oxy-cfg-upload">
                      <img id="cfg-idcard-logo-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                      <div class="min-w-0 flex-1 space-y-1.5">
                        <label for="cfg-idcard-logo-url" class="font-semibold text-slate-700 block">Card logo override</label>
                        <input type="text" id="cfg-idcard-logo-url" class="w-full" placeholder="Uses the full logo" />
                        <div class="flex items-center gap-2 flex-wrap">
                          <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                            <span class="material-symbols-outlined text-sm">upload</span> Upload
                            <input type="file" class="hidden brand-upload-input" id="cfg-idcardlogo-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="idcardlogo" data-brand-target="cfg-idcard-logo-url" data-brand-preview="cfg-idcard-logo-preview" />
                          </label>
                          <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-idcard-logo-url" data-brand-preview="cfg-idcard-logo-preview">Reset</button>
                          <span class="text-[10px] text-slate-400">PNG, JPG or WebP up to 5 MB</span>
                        </div>
                      </div>
                    </div>
                    </div>
                    <div><label for="cfg-idcard-title" class="font-semibold text-slate-700 block mb-1">Card title override</label><input type="text" id="cfg-idcard-title" class="w-full" placeholder="Uses the application title" maxlength="120" /></div>
                    <div><label for="cfg-idcard-contact-phone" class="font-semibold text-slate-700 block mb-1">Card phone override</label><input type="text" id="cfg-idcard-contact-phone" class="w-full" placeholder="Uses the contact phone" maxlength="40" /></div>
                    <div><label for="cfg-idcard-contact-email" class="font-semibold text-slate-700 block mb-1">Card email override</label><input type="text" id="cfg-idcard-contact-email" class="w-full" placeholder="Uses the contact email" maxlength="160" /></div>
                    <div><label for="cfg-idcard-footer-note" class="font-semibold text-slate-700 block mb-1">Footer note (next to QR)</label><input type="text" id="cfg-idcard-footer-note" class="w-full" placeholder="Scan QR to verify authenticity" maxlength="200" /></div>
                  </div>
                </div>
              </section>
              <section data-cfg-panel="website" class="oxy-cfg-panel root-only-nav hidden">
                <header class="oxy-cfg-panel-head"><span class="material-symbols-outlined">web</span><div><h4>Website banner &amp; Instagram</h4><p>Publish an announcement banner and gallery on the public OxyFit website.</p></div></header>
                <div class="root-only-nav">
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Main banner</h5><p>Shown near the top of public website pages. Upload an image or paste an image URL.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="sm:col-span-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-banner-enabled" class="oxy-check" onchange="window.syncBannerPreview?.()" /> Enable main banner</label>
                    </div>
                    <div class="sm:col-span-2">
                      <div class="oxy-cfg-upload">
                        <img id="cfg-banner-image-preview" class="oxy-cfg-thumb" alt="" src="" onerror="this.style.visibility='hidden'" onload="this.style.visibility='visible'" />
                        <div class="min-w-0 flex-1 space-y-1.5">
                          <label for="cfg-banner-image-url" class="font-semibold text-slate-700 block">Banner image</label>
                          <input type="text" id="cfg-banner-image-url" class="w-full" placeholder="uploads/branding/banner.jpg or https://..." oninput="window.syncBannerPreview?.()" />
                          <div class="flex items-center gap-2 flex-wrap">
                            <label class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-white border border-slate-300 text-[11px] font-semibold text-slate-700 cursor-pointer hover:bg-slate-100">
                              <span class="material-symbols-outlined text-sm">upload</span> Upload
                              <input type="file" class="hidden brand-upload-input" id="cfg-mainbanner-file" accept="image/png,image/jpeg,image/webp" data-brand-kind="mainbanner" data-brand-target="cfg-banner-image-url" data-brand-preview="cfg-banner-image-preview" />
                            </label>
                            <button type="button" class="text-[11px] font-semibold text-slate-500 hover:text-red-600 px-1" data-brand-reset="cfg-banner-image-url" data-brand-preview="cfg-banner-image-preview" onclick="setTimeout(()=>window.syncBannerPreview?.(),0)">Remove</button>
                            <span class="text-[10px] text-slate-400">Wide landscape image, PNG, JPG or WebP up to 5 MB</span>
                          </div>
                        </div>
                      </div>
                    </div>
                    <div><label for="cfg-banner-alt" class="font-semibold text-slate-700 block mb-1">Alt text</label><input type="text" id="cfg-banner-alt" class="w-full" maxlength="160" placeholder="Describe the banner image" /></div>
                    <div><label for="cfg-banner-link-url" class="font-semibold text-slate-700 block mb-1">Link URL (optional)</label><input type="text" id="cfg-banner-link-url" class="w-full" placeholder="https://... or /product" /></div>
                    <div><label for="cfg-banner-heading" class="font-semibold text-slate-700 block mb-1">Heading (optional)</label><input type="text" id="cfg-banner-heading" class="w-full" maxlength="120" oninput="window.syncBannerPreview?.()" /></div>
                    <div><label for="cfg-banner-body" class="font-semibold text-slate-700 block mb-1">Short text (optional)</label><input type="text" id="cfg-banner-body" class="w-full" maxlength="240" oninput="window.syncBannerPreview?.()" /></div>
                    <div class="sm:col-span-2">
                      <div class="oxy-banner-preview" id="cfg-banner-preview" aria-live="polite">
                        <img id="cfg-banner-preview-img" alt="" src="" onerror="this.style.display='none'" />
                        <div><strong id="cfg-banner-preview-heading">Banner preview</strong><small id="cfg-banner-preview-body">Enable the banner and choose an image to preview it here.</small></div>
                      </div>
                    </div>
                  </div>
                </div>
                <div class="oxy-cfg-group">
                  <div class="oxy-cfg-group-head"><h5>Instagram gallery</h5><p>Shown on the homepage. Add Instagram profile and post links only — no scraping or credentials.</p></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="sm:col-span-2">
                      <label class="inline-flex items-center gap-2 font-semibold text-slate-700 cursor-pointer"><input type="checkbox" id="cfg-gallery-enabled" class="oxy-check" /> Enable Instagram gallery</label>
                    </div>
                    <div><label for="cfg-gallery-profile-url" class="font-semibold text-slate-700 block mb-1">Instagram profile URL</label><input type="text" id="cfg-gallery-profile-url" class="w-full" placeholder="https://www.instagram.com/yourbusiness/" /></div>
                    <div><label for="cfg-gallery-title" class="font-semibold text-slate-700 block mb-1">Gallery title (optional)</label><input type="text" id="cfg-gallery-title" class="w-full" maxlength="120" placeholder="Follow OxyFit on Instagram" /></div>
                    <div class="sm:col-span-2"><label for="cfg-gallery-subtitle" class="font-semibold text-slate-700 block mb-1">Gallery subtitle (optional)</label><input type="text" id="cfg-gallery-subtitle" class="w-full" maxlength="240" /></div>
                    <div class="sm:col-span-2">
                      <div class="flex items-center justify-between gap-2 mb-2">
                        <span class="font-semibold text-slate-700">Posts &amp; reels</span>
                        <button type="button" class="oxy-btn oxy-btn-ghost" onclick="window.addGalleryItem?.()"><span class="material-symbols-outlined">add</span>Add post link</button>
                      </div>
                      <div id="cfg-gallery-items" class="space-y-2"></div>
                      <p class="text-[10px] text-slate-400 mt-1">Use post, reel or TV URLs such as https://www.instagram.com/p/XXXX/. Up to 24 items. If no items are added, the site links to your profile instead.</p>
                      <div id="cfg-gallery-preview" class="oxy-gallery-preview mt-2"></div>
                    </div>
                  </div>
                </div>
                </div>
              </section>
                <div class="oxy-cfg-savebar hidden" id="branding-savebar"><span>Saves brand identity, links, logo placement, ID card and website settings.</span><button type="submit" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">save</span>Save Branding</button></div>
              </form>
              <section data-cfg-panel="portals" class="oxy-cfg-panel hidden">
                <header class="oxy-cfg-panel-head"><span class="material-symbols-outlined">toggle_on</span><div><h4>Portals</h4><p>Control public pages linked from the login screen.</p></div></header>
            <div class="oxy-cfg-group module-exams-only">
              <div class="oxy-cfg-group-head"><h5 data-term="exam" data-term-tpl="{term} portal">Exam portal</h5><p>Show or hide the public exam application link on the login page. When off, the portal address is also blocked.</p></div>
              <label for="cfg-belt-exam-enabled" class="flex items-center justify-between gap-4 p-3.5 bg-white border border-slate-200 rounded-xl cursor-pointer">
                <span class="min-w-0"><span class="block font-semibold text-slate-900">Portal enabled</span><span class="block text-[11px] text-slate-500">Changes apply straight away.</span></span>
                <input type="checkbox" id="cfg-belt-exam-enabled" onchange="toggleBeltExamActivation(this.checked)" class="oxy-check shrink-0" />
              </label>
            </div>
              </section>
              </div>
            </div>
            </div>
          </div>

          <!-- Area 1A-OIDC: OIDC / Google Sign-In (Root-Only, Dedicated Sidebar Item) -->
          <div id="admin-sec-oidc" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-3">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-indigo-600">fingerprint</span>
                  <span>OIDC / Google Sign-In</span>
                </h3>
                <p class="text-xs text-slate-500">Configure single sign-on for the login panel. Separate from Branding &amp; Application Configuration.</p>
              </div>
              <span class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200">Platform Settings</span>
            </div>
            <form id="admin-oidc-form" class="space-y-3 text-xs" data-required-root="1" data-required-perm="settings:manage">
              <div class="p-3.5 bg-slate-50 border border-slate-200 rounded-xl space-y-3">
                <div class="text-[11px] font-semibold text-indigo-700 flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">fingerprint</span>
                  <span>Google Sign-In (OAuth 2.0 / OIDC)</span>
                </div>
                <div class="flex items-center gap-2">
                  <input type="checkbox" id="cfg-google-oauth-enabled" class="oxy-check" />
                  <label for="cfg-google-oauth-enabled" class="font-semibold text-slate-700 cursor-pointer">Enable Google Sign-In on the login panel</label>
                </div>
                <div>
                  <label class="font-semibold text-slate-700 block mb-1">Google OAuth Client ID</label>
                  <input type="text" id="cfg-google-client-id" class="w-full font-mono" placeholder="1234567890-abc.apps.googleusercontent.com" />
                </div>
                <div>
                  <label class="font-semibold text-slate-700 block mb-1">Google OAuth Client Secret</label>
                  <input type="password" id="cfg-google-client-secret" class="w-full font-mono" placeholder="••••••••" autocomplete="off" />
                  <p class="text-[10px] text-slate-400 mt-0.5">Leave the masked value unchanged to keep the current secret. Entering a new secret replaces it.</p>
                </div>
                <div class="flex items-center gap-2">
                  <span class="text-[10px] font-semibold text-slate-500 shrink-0">Redirect URI to register in Google Cloud Console:</span>
                  <code id="google-redirect-uri-display" class="font-mono text-[10px] bg-white border border-slate-200 rounded px-2 py-0.5 truncate"><?= $esc($brand['siteUrl']) ?>/api/auth/google/callback</code>
                </div>
              </div>

              <div class="p-3.5 bg-indigo-50/60 border border-indigo-100 rounded-xl space-y-3">
                <div class="text-[11px] font-semibold text-indigo-800 flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">hub</span>
                  <span>Generic OIDC (Microsoft Entra ID &amp; compatible IdPs)</span>
                </div>
                <p class="text-[11px] text-slate-600">Uses authorization code + PKCE, discovery, state/nonce and ID-token validation. Never auto-provisions privileged accounts.</p>
                <div class="flex items-center gap-2">
                  <input type="checkbox" id="cfg-oidc-enabled" class="oxy-check" />
                  <label for="cfg-oidc-enabled" class="font-semibold text-slate-700 cursor-pointer">Enable generic OIDC provider</label>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div class="sm:col-span-2">
                    <label class="font-semibold text-slate-700 block mb-1">Issuer URL</label>
                    <input type="url" id="cfg-oidc-issuer" class="w-full font-mono" placeholder="https://login.microsoftonline.com/{tenant}/v2.0" />
                  </div>
                  <div>
                    <label class="font-semibold text-slate-700 block mb-1">Client ID</label>
                    <input type="text" id="cfg-oidc-client-id" class="w-full font-mono" placeholder="Application (client) ID" />
                  </div>
                  <div>
                    <label class="font-semibold text-slate-700 block mb-1">Client Secret</label>
                    <input type="password" id="cfg-oidc-client-secret" class="w-full font-mono" placeholder="••••••••" autocomplete="off" />
                  </div>
                  <div>
                    <label class="font-semibold text-slate-700 block mb-1">Button label</label>
                    <input type="text" id="cfg-oidc-label" class="w-full" placeholder="Sign in with Microsoft" maxlength="80" />
                  </div>
                  <div>
                    <label class="font-semibold text-slate-700 block mb-1">Scopes</label>
                    <input type="text" id="cfg-oidc-scopes" class="w-full font-mono" placeholder="openid email profile" />
                  </div>
                </div>
                <div class="flex items-center gap-2">
                  <span class="text-[10px] font-semibold text-slate-500 shrink-0">Redirect URI:</span>
                  <code id="oidc-redirect-uri-display" class="font-mono text-[10px] bg-white border border-slate-200 rounded px-2 py-0.5 truncate"><?= $esc($brand['siteUrl']) ?>/api/auth/oidc/callback</code>
                </div>
                <div>
                  <label class="font-semibold text-slate-700 block mb-1">Confirm your password to save OIDC secrets</label>
                  <input type="password" id="cfg-oidc-confirm-password" class="w-full" autocomplete="current-password" placeholder="Required when changing OIDC secrets" />
                </div>
              </div>
              <div class="pt-2">
                <button type="submit" class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow transition">Save OIDC Configuration</button>
              </div>
            </form>
          </div>

          <!-- Area 1B: Ecosystem ID Variables (Root-Only, Dedicated Sidebar Item) -->
          <div id="admin-sec-ecosystem-id" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-100 pb-3">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-indigo-600">tag</span>
                  <span>Ecosystem ID Variables</span>
                </h3>
                <p class="text-xs text-slate-500">Configure ID format variables for Staff, Members, Tickets<span class="module-admissions-only">, Admissions</span><span class="module-exams-only">, Exams</span> &amp; Finance. Leave blank until you set your organisation standard.</p>
              </div>
              <span class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-amber-50 text-amber-700 border border-amber-200">Platform-wide</span>
            </div>
              <!-- Root-Only Ecosystem ID Variables Config — placeholders only, no hardcoded demo values -->
              <form id="root-id-format-form" class="root-only-nav p-4 bg-slate-50 border border-slate-200 rounded-xl space-y-3 text-xs">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-slate-200 pb-2">
                  <div>
                    <h4 class="font-semibold text-xs text-slate-900 flex items-center gap-1.5">
                      <span class="material-symbols-outlined text-sm text-indigo-600">tag</span>
                      <span>Ecosystem ID Variables</span>
                    </h4>
                    <p class="text-[11px] text-slate-500">Enter your organisation prefixes. Preview updates as you type.</p>
                  </div>
                  <span id="idfmt-live-preview" class="font-mono text-[11px] font-semibold bg-white text-red-600 px-2.5 py-1 rounded-xl border border-slate-200">ORG…</span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
                  <div><label class="font-semibold text-slate-700 block mb-1">Org Prefix</label><input type="text" id="idfmt-org" value="" placeholder="e.g. YOURORG" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="font-semibold text-slate-700 block mb-1">Branch Prefix</label><input type="text" id="idfmt-branch-prefix" value="" placeholder="e.g. B" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="font-semibold text-slate-700 block mb-1">Branch Digits</label><input type="number" id="idfmt-branch-digits" value="" placeholder="3" min="1" max="5" oninput="renderIdFormatPreview()" class="w-full font-mono" /></div>
                  <div>
                    <label class="font-semibold text-slate-700 block mb-1">Date Format</label>
                    <select id="idfmt-date-format" onchange="renderIdFormatPreview()" class="w-full font-mono">
                      <option value="">Select…</option>
                      <option value="YYYYMM">YYYYMM</option>
                      <option value="YYYY">YYYY</option>
                      <option value="YYMM">YYMM</option>
                      <option value="YYYYMMDD">YYYYMMDD</option>
                      <option value="NONE">None</option>
                    </select>
                  </div>
                  <div><label class="font-semibold text-slate-700 block mb-1">Sequence Digits</label><input type="number" id="idfmt-seq-digits" value="" placeholder="3" min="2" max="6" oninput="renderIdFormatPreview()" class="w-full font-mono" /></div>
                </div>
                <div class="grid grid-cols-3 sm:grid-cols-5 lg:grid-cols-9 gap-2 text-[11px]">
                  <div><label class="text-slate-600 block mb-0.5">Staff</label><input type="text" id="idfmt-ent-staff" value="" placeholder="STF" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="text-slate-600 block mb-0.5">Member</label><input type="text" id="idfmt-ent-student" value="" placeholder="MBR" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="text-slate-600 block mb-0.5">Ticket</label><input type="text" id="idfmt-ent-ticket" value="" placeholder="TKT" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div class="module-admissions-only"><label class="text-slate-600 block mb-0.5">Admission</label><input type="text" id="idfmt-ent-admission" value="" placeholder="ADM" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div class="module-exams-only"><label class="text-slate-600 block mb-0.5">Exam</label><input type="text" id="idfmt-ent-exam" value="" placeholder="EXM" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="text-slate-600 block mb-0.5">Invoice</label><input type="text" id="idfmt-ent-invoice" value="" placeholder="INV" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="text-slate-600 block mb-0.5">Expense</label><input type="text" id="idfmt-ent-expense" value="" placeholder="EXP" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="text-slate-600 block mb-0.5">Ledger</label><input type="text" id="idfmt-ent-ledger" value="" placeholder="LED" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="text-slate-600 block mb-0.5">Salary</label><input type="text" id="idfmt-ent-salary" value="" placeholder="SAL" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                  <div><label class="text-slate-600 block mb-0.5">CRM Enquiry</label><input type="text" id="idfmt-ent-enquiry" value="" placeholder="ENQ" oninput="renderIdFormatPreview()" class="w-full font-mono uppercase" /></div>
                </div>
                <div id="idfmt-sample-badges" class="flex flex-wrap gap-2 text-[10px] font-mono text-slate-600"></div>
                <div class="flex justify-end">
                  <button type="submit" class="px-5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold text-xs rounded-xl shadow transition">Save ID Format Variables</button>
                </div>
              </form>
          </div>

          <!-- Area 2A: DEDICATED RBAC POLICY PAGE (FULL NAMED PERMISSIONS + 1-CLICK TOGGLE) -->
          <div id="admin-sec-rbac" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-5">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 pb-3">
              <div>
                <h3 class="font-bold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-amber-600">verified_user</span>
                  <span>Roles &amp; Permissions</span>
                </h3>
                <p class="text-xs text-slate-500">Choose what each role can see and do. Changes are saved as soon as you toggle them.</p>
              </div>
              <div class="flex items-center gap-2">
                <span id="rbac-scope-badge" class="text-[11px] bg-amber-50 text-amber-800 font-semibold px-2.5 py-1 rounded-full border border-amber-200">Global / Tenant Scope</span>
              </div>
            </div>

            <div id="rbac-summary-cards" class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs"></div>

            <div id="rbac-policy-manager-card" class="bg-slate-50 p-4 rounded-xl border border-slate-200 space-y-4">
              <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div>
                  <h4 class="font-bold text-xs text-slate-900 uppercase tracking-wider">Role-Based Permission Matrix</h4>
                  <p class="text-[11px] text-slate-500" id="rbac-ceiling-hint">Administrators manage staff role permissions for their organisation.</p>
                </div>
                <div class="flex items-center gap-2 flex-wrap w-full sm:w-auto">
                  <label class="text-xs font-semibold text-slate-600 shrink-0">Role:</label>
                  <select id="rbac-active-role-select" onchange="selectRbacRole(this.value)" class="bg-white border border-slate-300 text-xs font-semibold flex-1 sm:flex-none sm:min-w-[180px] min-w-0"></select>
                </div>
              </div>
              <div id="rbac-role-selector-tabs" class="flex flex-wrap gap-1.5"></div>
              <div id="rbac-effective-preview" class="text-[11px] text-slate-500"></div>
              <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="rbacSelectAllForActiveRole(true)" class="px-3 py-2 bg-white border border-slate-300 text-xs font-semibold rounded-xl hover:bg-slate-100 transition">Enable all permitted</button>
                <button type="button" onclick="rbacSelectAllForActiveRole(false)" class="px-3 py-2 bg-white border border-slate-300 text-xs font-semibold rounded-xl hover:bg-slate-100 transition">Clear role</button>
                <div class="flex items-center gap-1.5">
                  <label for="rbac-copy-from-role" class="text-[11px] font-semibold text-slate-600">Copy from</label>
                  <select id="rbac-copy-from-role" class="bg-white border border-slate-300 text-xs font-medium rounded-xl"></select>
                  <button type="button" onclick="rbacCopyPermissionsFromRole()" class="px-3 py-2 bg-white border border-slate-300 text-xs font-semibold rounded-xl hover:bg-slate-100 transition">Copy</button>
                </div>
              </div>
              <div id="rbac-full-permissions-list" class="grid grid-cols-1 md:grid-cols-2 gap-3"></div>
              <p class="text-[11px] text-slate-500 pt-3 border-t border-slate-200">OxyFit supports six standard roles: Administrator, Global Manager, Branch Manager, Staff, Front Desk and Member.</p>
            </div>
          </div>

          <!-- Area 2B: DEDICATED USER MANAGEMENT PAGE -->
          <div id="admin-sec-users" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex items-center justify-between flex-wrap gap-2">
              <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-red-600">manage_accounts</span>
                <div>
                  <h3 class="font-semibold text-base text-slate-900">User Management</h3>
                  <p class="text-xs text-slate-500" id="adm-users-scope-desc">Manage administrators, managers, and staff accounts across permitted scopes (Admin pinned at top).</p>
                </div>
              </div>
              <div class="flex items-center gap-2 flex-wrap">
                <span class="text-[10px] bg-red-50 text-red-600 font-semibold px-2.5 py-1 rounded-xl border border-red-200" id="adm-users-scope-badge">Tenant &amp; Branch Scoped</span>
                <button type="button" data-perm="users:create" onclick="openCreateUserModal()" class="action-btn-write px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-xl shadow transition inline-flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-sm shrink-0">person_add</span>
                  <span>+ Create User Account</span>
                </button>
              </div>
            </div>

            <div class="flex flex-col sm:flex-row items-center gap-2.5 bg-slate-50 p-3 rounded-xl border border-slate-200">
              <div class="relative flex-1 w-full">
                <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-base pointer-events-none">search</span>
                <input type="text" id="adm-users-search" onkeyup="renderAdminUsersTable()" placeholder="Search name, @username, Staff ID, email..." class="input-with-icon w-full text-xs bg-white border border-slate-300 rounded-xl" />
              </div>
              <select id="adm-users-role-filter" onchange="renderAdminUsersTable()" class="bg-white border border-slate-300 text-xs font-medium rounded-xl w-full sm:w-auto sm:min-w-[150px]">
                <option value="all">All Roles</option>
                <option value="admin">Administrator</option>
                <option value="global_manager">Global Manager</option>
                <option value="branch_manager">Branch Manager</option>
                <option value="staff">Staff</option>
                <option value="front_desk">Front Desk</option>
                <option value="member">Member</option>
              </select>
            </div>

            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-2.5 px-4">User &amp; Last Login</th>
                    <th class="py-2.5 px-4">Staff ID</th>
                    <th class="py-2.5 px-4">Role</th>
                    <th class="py-2.5 px-4">Branch Scope</th>
                    <th class="py-2.5 px-4">Status</th>
                  </tr>
                </thead>
                <tbody id="admin-users-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
          </div>

          <!-- Area 2C: MEMBER APPROVAL WORKFLOW -->
          <div id="admin-sec-approvals" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-amber-600">how_to_reg</span>
                <div>
                  <h3 class="font-semibold text-base text-slate-900">Member Approvals</h3>
                  <p class="text-xs text-slate-500">Review newly registered members before they gain access to portal features.</p>
                </div>
              </div>
              <button type="button" onclick="loadMemberApprovalsSection()" class="oxy-btn-refresh">
                <span class="material-symbols-outlined">refresh</span>
                <span>Refresh</span>
              </button>
            </div>
            <div id="approvals-status-tabs" class="flex flex-wrap gap-1.5">
              <button type="button" data-approval-status="pending" onclick="setMemberApprovalsFilter('pending')" class="approvals-filter-btn px-3 py-1.5 text-xs font-semibold rounded-xl border">Pending <span id="approvals-count-pending" class="ml-1 text-[10px] opacity-80">0</span></button>
              <button type="button" data-approval-status="approved" onclick="setMemberApprovalsFilter('approved')" class="approvals-filter-btn px-3 py-1.5 text-xs font-semibold rounded-xl border">Approved <span id="approvals-count-approved" class="ml-1 text-[10px] opacity-80">0</span></button>
              <button type="button" data-approval-status="rejected" onclick="setMemberApprovalsFilter('rejected')" class="approvals-filter-btn px-3 py-1.5 text-xs font-semibold rounded-xl border">Rejected <span id="approvals-count-rejected" class="ml-1 text-[10px] opacity-80">0</span></button>
              <button type="button" data-approval-status="all" onclick="setMemberApprovalsFilter('all')" class="approvals-filter-btn px-3 py-1.5 text-xs font-semibold rounded-xl border">All</button>
            </div>
            <div id="admin-approvals-list" class="space-y-2.5"></div>
          </div>

          <!-- Area 5: SMTP Config & Templates Manager -->
          <div id="admin-sec-smtp" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-5">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-blue-600">mail</span>
                <span>Email &amp; SMTP Configuration</span>
              </h3>
              <p class="text-[11px] text-slate-500">Connect your mail server so receipts, password resets and notices are delivered by email. Branches can use their own sender profile.</p>
            </div>

            <div class="flex items-center gap-2 flex-wrap text-xs">
              <button type="button" onclick="applySmtpPreset('gmail')" class="px-3 py-1.5 bg-red-50 text-red-700 font-bold rounded-xl border border-red-200">Gmail / Google</button>
              <button type="button" onclick="applySmtpPreset('hostinger')" class="px-3 py-1.5 bg-purple-50 text-purple-700 font-bold rounded-xl border border-purple-200">Hostinger</button>
              <button type="button" onclick="applySmtpPreset('zoho')" class="px-3 py-1.5 bg-emerald-50 text-emerald-700 font-bold rounded-xl border border-emerald-200">Zoho Mail</button>
              <button type="button" onclick="applySmtpPreset('outlook')" class="px-3 py-1.5 bg-blue-50 text-blue-700 font-bold rounded-xl border border-blue-200">Outlook / 365</button>
              <button type="button" onclick="applySmtpPreset('custom')" class="px-3 py-1.5 bg-slate-100 text-slate-700 font-bold rounded-xl border border-slate-300">Custom cPanel</button>
            </div>

            <form id="admin-smtp-config-form" class="space-y-4 text-xs">
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div><label class="font-semibold text-slate-700 block mb-1">SMTP Host *</label><input type="text" id="smtp-host" required placeholder="smtp.gmail.com" class="w-full font-mono" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">SMTP Port *</label><input type="number" id="smtp-port" required placeholder="465" class="w-full font-mono" /></div>
                <div>
                  <label class="font-semibold text-slate-700 block mb-1">Encryption *</label>
                  <select id="smtp-encryption" class="w-full font-bold">
                    <option value="ssl">SSL (Port 465)</option>
                    <option value="tls">STARTTLS (Port 587)</option>
                    <option value="none">Plain (Port 25)</option>
                  </select>
                </div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div><label class="font-semibold text-slate-700 block mb-1">SMTP Username / Email *</label><input type="email" id="smtp-user" required class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">SMTP Password *</label><input type="password" id="smtp-pass" required class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">Sender Display Name</label><input type="text" id="smtp-from-name" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">Sender Email Address</label><input type="email" id="smtp-from-email" class="w-full" /></div>
              </div>
              <div id="smtp-gmail-guide-box" class="hidden p-3 bg-blue-50 border border-blue-200 rounded-xl text-xs text-blue-900">
                Use a Google 16-character App Password when 2-Step Verification is enabled.
              </div>
              <div class="flex items-center justify-between pt-3 border-t border-slate-100 gap-3 flex-wrap">
                <button type="button" id="btn-test-smtp-config" class="px-4 py-2.5 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 font-bold text-xs rounded-lg transition flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">send</span>
                  <span>Test Connection & Send Test Email</span>
                </button>
                <button type="submit" class="px-6 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow transition">Save SMTP Configuration</button>
              </div>
            </form>
          </div>

          <!-- Area 5.5: Tenant-Level WhatsApp Business & Experimental QR Configuration -->
          <div id="admin-sec-whatsapp" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-5">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-emerald-600">chat</span>
                  <span>WhatsApp Integration & Configuration</span>
                </h3>
                <p class="text-[11px] text-slate-500">Send reminders and receipts on WhatsApp through the official Meta Cloud API or by linking a phone with a QR code.</p>
              </div>
              <span id="wa-connection-badge" class="status-badge status-unmarked">Not Checked</span>
            </div>

            <!-- Free vs Paid Provider Selector Cards (Click Card to Select) -->
            <div class="space-y-1.5">
              <div class="text-xs font-medium text-slate-600">Select Provider Mode (click any card to switch configuration):</div>
              <div id="wa-providers-comparison" class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs w-full"></div>
            </div>

            <form id="whatsapp-config-form" class="space-y-4 text-xs">
              <input type="hidden" id="wa-provider" value="meta_cloud_api" />
              <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                <div id="wa-field-sender-name">
                  <label class="font-semibold text-slate-700 block mb-1">Sender Display Name</label>
                  <input type="text" id="wa-sender-name" placeholder="Business display name" class="w-full" />
                </div>
                <div id="wa-field-sender-phone">
                  <label class="font-semibold text-slate-700 block mb-1">Sender Phone Number</label>
                  <input type="text" id="wa-sender-phone" placeholder="+91 XXXXX XXXXX" class="w-full font-mono" />
                </div>
                <div id="wa-field-phone-id">
                  <label class="font-semibold text-slate-700 block mb-1">Phone Number ID (Meta API)</label>
                  <input type="text" id="wa-phone-id" placeholder="e.g. 102938475612345" class="w-full font-mono" />
                </div>
                <div id="wa-field-waba-id">
                  <label class="font-semibold text-slate-700 block mb-1">Business Account ID (WABA)</label>
                  <input type="text" id="wa-waba-id" placeholder="e.g. 987654321098765" class="w-full font-mono" />
                </div>
                <div id="wa-field-api-token">
                  <label id="wa-api-token-label" class="font-semibold text-slate-700 block mb-1">API Access Token *</label>
                  <input type="password" id="wa-api-token" placeholder="EAAG…" class="w-full font-mono" autocomplete="new-password" />
                </div>
                <div id="wa-field-signature">
                  <label class="font-semibold text-slate-700 block mb-1">Message Signature</label>
                  <input type="text" id="wa-signature" placeholder="Your team signature" class="w-full" />
                </div>
                <div>
                  <label class="font-semibold text-slate-700 block mb-1">Status</label>
                  <select id="wa-status" class="w-full font-semibold">
                    <option value="active">Active</option>
                    <option value="inactive">Inactive</option>
                  </select>
                </div>
              </div>

              <div id="wa-field-consent" class="flex items-center gap-2 p-3 bg-slate-50 border border-slate-200 rounded-xl">
                <input type="checkbox" id="wa-consent-required" checked class="oxy-check" />
                <label for="wa-consent-required" class="font-medium text-slate-700">Require student/parent communication consent & approved template compliance</label>
              </div>

              <!-- WhatsApp Web QR pairing — account session first (white-label) -->
              <div id="wa-qr-pairing-panel" class="hidden p-4 bg-slate-50 border border-slate-200 rounded-xl space-y-3">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                  <div>
                    <h4 class="font-semibold text-slate-900">Linked Device Session</h4>
                    <p class="text-[11px] text-slate-500">Scan once to connect a dedicated business number. When linked, account details appear below.</p>
                  </div>
                  <button type="button" onclick="requestWhatsAppQr()" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-xl shrink-0">Generate QR Code</button>
                </div>
                <div id="wa-qr-connected-info" class="p-3.5 bg-white border border-slate-200 rounded-xl flex flex-col sm:flex-row sm:items-center gap-3 text-xs">
                  <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 flex-1 min-w-0">
                    <div class="min-w-0"><span class="text-[10px] font-semibold uppercase text-slate-400 block">Connection</span><strong id="wa-qr-device-name" class="text-slate-900">Not linked</strong></div>
                    <div class="min-w-0"><span class="text-[10px] font-semibold uppercase text-slate-400 block">Logged-in account</span><strong id="wa-qr-account-name" class="text-slate-900 truncate block">—</strong></div>
                    <div class="min-w-0"><span class="text-[10px] font-semibold uppercase text-slate-400 block">Phone number</span><strong id="wa-qr-account-phone" class="font-mono text-emerald-700">—</strong></div>
                  </div>
                  <div class="flex items-center gap-2 sm:shrink-0">
                    <button type="button" onclick="disconnectWhatsApp(false)" class="oxy-icon-btn is-danger" title="Remove connection" aria-label="Remove connection"><span class="material-symbols-outlined">link_off</span></button>
                    <button type="button" id="btn-wa-logout-all" onclick="disconnectWhatsApp(true)" class="oxy-icon-btn is-danger" title="Log out all linked devices" aria-label="Log out all linked devices"><span class="material-symbols-outlined">logout</span></button>
                  </div>
                </div>
                <div id="wa-qr-display-box" class="hidden p-4 bg-white border border-slate-200 rounded-xl flex flex-col items-center gap-2"></div>
                <div id="wa-qr-bridge-hint" class="hidden p-3 bg-amber-50 border border-amber-200 rounded-xl text-[11px] text-amber-900 space-y-1"></div>
                <details class="text-[11px] text-slate-600 bg-white border border-slate-200 rounded-[10px] p-3">
                  <summary class="font-semibold cursor-pointer">Bridge setup (administrators)</summary>
                  <div class="mt-2 space-y-1.5 leading-relaxed">
                    <p>The QR bridge is detected automatically on this server. For a hosted bridge, your server administrator sets the <code>WA_BRIDGE_URL</code> and <code>WA_BRIDGE_TOKEN</code> environment variables.</p>
                  </div>
                </details>
              </div>

              <div class="flex items-center justify-between pt-2 border-t border-slate-100 flex-wrap gap-2">
                <div class="flex items-center gap-2 flex-wrap">
                  <button type="button" onclick="testWhatsAppConnection()" class="px-4 py-2 bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-semibold rounded-xl flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">verified</span>
                    <span>Verify / Reconnect</span>
                  </button>
                  <button type="button" id="btn-wa-remove-meta" onclick="disconnectWhatsApp(false)" class="px-4 py-2 bg-red-50 hover:bg-red-100 text-red-700 border border-red-200 font-semibold rounded-xl flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">link_off</span>
                    <span>Remove Connection</span>
                  </button>
                </div>
                <button type="submit" class="px-6 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold rounded-xl shadow">Save WhatsApp Config</button>
              </div>
            </form>

            <div class="table-scroll-container border border-slate-200 rounded-xl">
              <table class="oxy-data-table w-full text-left">
                <thead>
                  <tr>
                    <th>Time</th>
                    <th>Recipient</th>
                    <th>Category</th>
                    <th>Preview</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody id="whatsapp-logs-table-body" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </div>

          <!-- Area 5.6: Dynamic Message Templates Manager (Create/Edit via Lightbox Modal Only) -->
          <div id="admin-sec-templates" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-indigo-600">article</span>
                  <span>Message Templates</span>
                </h3>
                <p class="text-[11px] text-slate-500">Edit the wording of every email and WhatsApp message. Placeholders such as the member name are filled in automatically.</p>
              </div>
              <button type="button" data-perm="communications:configure" onclick="openTemplateEditorModal(null)" class="action-btn-write px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold text-xs rounded-xl shadow flex items-center gap-1.5 shrink-0">
                <span class="material-symbols-outlined text-sm">add_circle</span>
                <span>+ Create Template</span>
              </button>
            </div>

            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-2.5 px-4">Template</th>
                    <th class="py-2.5 px-4">Channel</th>
                    <th class="py-2.5 px-4">WhatsApp Body Preview</th>
                    <th class="py-2.5 px-4">Status</th>
                    <th class="py-2.5 px-4 text-right">Action</th>
                  </tr>
                </thead>
                <tbody id="message-templates-table-body" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </div>

          <!-- Area 5.7: Centralised Notification Management -->
          <div id="admin-sec-notifications" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-rose-600">notifications_active</span>
                  <span>Notification Center</span>
                </h3>
                <p class="text-[11px] text-slate-500">See every message sent to members and staff, check delivery status and retry failed messages.</p>
              </div>
              <div class="flex items-center gap-2">
                <button type="button" onclick="openGlobalNotificationsModal('bulk')" class="px-3.5 py-1.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-xl flex items-center gap-1">
                  <span class="material-symbols-outlined text-sm">campaign</span>
                  <span>Bulk Broadcast</span>
                </button>
                <button type="button" onclick="loadNotificationsCenter()" class="oxy-btn-refresh">
                  <span class="material-symbols-outlined">refresh</span>
                  <span>Refresh</span>
                </button>
              </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
              <div class="p-3.5 bg-slate-50 border border-slate-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-slate-500">Total Dispatches</div><div class="text-lg font-bold text-slate-900 mt-1" id="nt-stat-total">0</div></div>
              <div class="p-3.5 bg-emerald-50 border border-emerald-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-emerald-700">Delivered / Sent</div><div class="text-lg font-bold text-emerald-700 mt-1" id="nt-stat-sent">0</div></div>
              <div class="p-3.5 bg-red-50 border border-red-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-red-700">Failed Alerts</div><div class="text-lg font-bold text-red-700 mt-1" id="nt-stat-failed">0</div></div>
              <div class="p-3.5 bg-amber-50 border border-amber-200 rounded-xl"><div class="text-[10px] font-semibold uppercase text-amber-700">Pending</div><div class="text-lg font-bold text-amber-700 mt-1" id="nt-stat-pending">0</div></div>
            </div>

            <!-- Dynamic Email & WhatsApp Tags Reference & Quick Copy -->
            <div class="p-3.5 bg-indigo-50/70 border border-indigo-200 rounded-xl space-y-2 text-xs">
              <div class="flex items-center justify-between">
                <span class="font-semibold text-indigo-900 flex items-center gap-1.5"><span class="material-symbols-outlined text-sm text-indigo-600">sell</span><span>Supported Dynamic Email &amp; WhatsApp Tags (click to copy or insert in Broadcast)</span></span>
              </div>
              <div id="nt-dynamic-tags-bar" class="flex flex-wrap gap-1.5"></div>
            </div>

            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-2.5 px-4">Time & Event</th>
                    <th class="py-2.5 px-4">Recipient</th>
                    <th class="py-2.5 px-4">WhatsApp</th>
                    <th class="py-2.5 px-4">Email</th>
                    <th class="py-2.5 px-4">Error / Info</th>
                    <th class="py-2.5 px-4 text-right">Action</th>
                  </tr>
                </thead>
                <tbody id="notifications-center-table-body" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </div>

          <!-- Area 5.8: Workflow Automation & Scheduled Follow-Ups -->
          <div id="admin-sec-workflows" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-cyan-600">account_tree</span>
                  <span>Workflow Automation</span>
                </h3>
                <p class="text-[11px] text-slate-500">Automatic follow-ups for <span class="module-admissions-only">admissions, </span>attendance, fee reminders<span class="module-exams-only"> and exams</span>, sent once per event.</p>
              </div>
              <div class="flex items-center gap-2">
                <button type="button" data-perm="workflows:manage" onclick="openWorkflowEditorModal()" class="action-btn-write px-3.5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-xl shadow flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">add_circle</span>
                  <span>+ Create Workflow</span>
                </button>
                <button type="button" data-perm="workflows:manage" onclick="runScheduledWorkflowsNow()" class="action-btn-write px-3.5 py-2 bg-cyan-600 hover:bg-cyan-700 text-white font-semibold text-xs rounded-xl shadow flex items-center gap-1.5">
                  <span class="material-symbols-outlined text-sm">play_arrow</span>
                  <span>Run Scheduled</span>
                </button>
              </div>
            </div>

            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-2.5 px-4">Workflow</th>
                    <th class="py-2.5 px-4">Trigger & Schedule</th>
                    <th class="py-2.5 px-4">Channel & Scope</th>
                    <th class="py-2.5 px-4">Status</th>
                    <th class="py-2.5 px-4 text-right">Action</th>
                  </tr>
                </thead>
                <tbody id="workflows-table-body" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>

          </div>

          <!-- Area 6.1: Online Payment Gateway Configuration (Root Only) -->
          <div id="admin-sec-payments" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex items-center justify-between">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-emerald-600">credit_card</span><span>Platform Online Payment Gateway</span></h3>
                <p class="text-xs text-slate-500">Enable online fee payments for members across tenants.</p>
              </div>
            </div>
            <form id="admin-payment-gateway-form" class="space-y-4 text-xs">
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                  <label class="text-slate-700 block mb-1">Gateway Provider</label>
                  <select id="pg-provider" class="w-full" onchange="onPaymentProviderChange()">
                    <option value="razorpay">Razorpay</option>
                    <option value="stripe">Stripe</option>
                    <option value="cashfree">Cashfree</option>
                    <option value="billdesk">BillDesk</option>
                    <option value="paytm">Paytm Payments</option>
                  </select>
                </div>
                <div>
                  <label class="text-slate-700 block mb-1">Mode</label>
                  <select id="pg-mode" class="w-full" onchange="onPaymentProviderChange()">
                    <option value="test">Test / Sandbox</option>
                    <option value="live">Production Live</option>
                  </select>
                </div>
                <div>
                  <label class="text-slate-700 block mb-1">Currency</label>
                  <input type="text" id="pg-currency" placeholder="INR" maxlength="3" class="w-full font-mono uppercase" />
                </div>
              </div>

              <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 space-y-3">
                <div class="flex items-center justify-between gap-2">
                  <span class="font-semibold text-slate-800 flex items-center gap-1.5"><span class="material-symbols-outlined text-base text-emerald-600">key</span><span>Provider Credentials</span></span>
                  <span id="pg-ready-badge" class="text-[11px] px-2.5 py-0.5 rounded-xl bg-slate-200 text-slate-600">Checking…</span>
                </div>
                <p class="text-[11px] text-slate-500">Sandbox and live credentials are stored separately for each provider. A gateway can only be enabled after its credentials pass validation with the provider.</p>
                <div class="flex flex-wrap items-center gap-2">
                  <button type="button" id="pg-validate-btn" onclick="validatePaymentGateway()" class="px-3 py-1.5 rounded-lg border border-emerald-300 bg-white text-emerald-800 font-semibold hover:bg-emerald-50">Validate credentials</button>
                  <span id="pg-validation-status" class="text-[11px] text-slate-600"></span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div id="pg-key-id-wrap"><label class="text-slate-700 block mb-1"><span id="pg-key-id-label">Key ID</span></label><input type="text" id="pg-key-id" placeholder="rzp_live_..." class="w-full font-mono" autocomplete="off" /></div>
                  <div><label class="text-slate-700 block mb-1"><span id="pg-key-secret-label">Secret Key</span></label><input type="password" id="pg-key-secret" placeholder="Enter gateway secret (leave blank to keep saved)" class="w-full font-mono" autocomplete="new-password" /></div>
                  <div id="pg-webhook-wrap"><label class="text-slate-700 block mb-1">Webhook Secret <span class="font-normal text-slate-400">(needed to verify webhooks)</span></label><input type="password" id="pg-webhook-secret" placeholder="Leave blank to keep saved" class="w-full font-mono" autocomplete="new-password" /></div>
                  <div id="pg-mid-wrap" class="hidden"><label class="text-slate-700 block mb-1"><span id="pg-merchant-id-label">Merchant ID</span></label><input type="text" id="pg-merchant-id" placeholder="e.g. OXYFIT001" class="w-full font-mono" autocomplete="off" /></div>
                  <div id="pg-paytm-fields" class="hidden"><label class="text-slate-700 block mb-1">Website name</label><input type="text" id="pg-paytm-website" placeholder="WEBSTAGING (test) or DEFAULT (live)" class="w-full font-mono" autocomplete="off" /></div>
                </div>
                <div id="pg-billdesk-fields" class="hidden grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1 border-t border-slate-200">
                  <div><label class="text-slate-700 block mb-1">BillDesk Client ID</label><input type="text" id="pg-client-id" placeholder="BillDesk clientid (JWS header)" class="w-full font-mono" autocomplete="off" /></div>
                  <div><label class="text-slate-700 block mb-1">BillDesk HMAC Key</label><input type="password" id="pg-hmac-key" placeholder="Leave blank to keep saved" class="w-full font-mono" autocomplete="new-password" /></div>
                  <div><label class="text-slate-700 block mb-1">Item Code</label><input type="text" id="pg-item-code" placeholder="DIRECT" class="w-full font-mono" autocomplete="off" /></div>
                  <div><label class="text-slate-700 block mb-1">UAT Merchant Prefix <span class="font-normal text-slate-400">(test only, optional)</span></label><input type="text" id="pg-uat-prefix" placeholder="e.g. OXY" class="w-full font-mono" autocomplete="off" /></div>
                  <div><label class="text-slate-700 block mb-1">Merchant Logo URL</label><input type="text" id="pg-merchant-logo" placeholder="https://.../logo.png" class="w-full font-mono" autocomplete="off" /></div>
                  <div><label class="text-slate-700 block mb-1">SDK Base URL <span class="font-normal text-slate-400">(optional override)</span></label><input type="text" id="pg-sdk-base" placeholder="https://uat.billdesk.com/jssdk/v1/dist/" class="w-full font-mono" autocomplete="off" /></div>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div><label class="text-slate-700 block mb-1">Retry Count</label><input type="number" id="pg-retry-count" min="0" max="10" value="3" class="w-full font-mono" /></div>
                    <div><label class="text-slate-700 block mb-1">Child Window</label><select id="pg-child-window" class="w-full"><option value="false">No</option><option value="true">Yes</option></select></div>
                  </div>
                </div>
              </div>

              <label class="flex items-center gap-2 text-slate-700 cursor-pointer"><input type="checkbox" id="pg-enabled" onchange="togglePaymentGatewayEnabled(this.checked)" /><span>Enable Online Payment Gateway for Member Portal</span></label>
              <div class="text-[11px] text-slate-400 -mt-1.5">Toggling applies instantly — no Save button needed. Fields below still save on submit.</div>
              <button type="submit" class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-medium rounded-xl shadow">Save Payment Gateway</button>
            </form>

            <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 space-y-3 text-xs">
              <div class="flex items-center justify-between gap-2">
                <div>
                  <div class="font-semibold text-slate-900 flex items-center gap-1.5"><span class="material-symbols-outlined text-base text-indigo-600">link</span><span>Gateway Portal Setup Links</span></div>
                  <div class="text-[11px] text-slate-500">Setup links update automatically for the selected gateway only (sandbox vs live).</div>
                </div>
                <span id="pg-site-url-label" class="text-[11px] text-slate-400 font-mono truncate max-w-[200px]"></span>
              </div>
              <div id="pg-links-body" class="grid grid-cols-1 gap-2.5"></div>
            </div>
          </div>

          <!-- Area 6.2: Tenant Bank & UPI Payment Details -->
          <div id="admin-sec-plans" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3">
              <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-indigo-600">sell</span><span>Plans &amp; Fees</span></h3>
              <p class="text-xs text-slate-500">Standard prices for new registrations. You can still give any member a custom monthly fee from their profile.</p>
            </div>
            <form id="plan-fees-form" class="space-y-4 text-xs" onsubmit="event.preventDefault(); savePlanFees();">
              <div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_300px] gap-4 items-start">
                <div class="space-y-4 min-w-0">
                  <div class="oxy-cfg-group">
                    <div class="oxy-cfg-group-head"><h5>One-time charges</h5><p>Collected once when a member joins. Leave at 0 if you don't charge them.</p></div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                      <div><label for="fee-regFee" class="font-semibold text-slate-700 block mb-1">Registration fee</label><div class="oxy-money-input"><span data-cur-symbol>₹</span><input type="number" id="fee-regFee" min="0" step="0.01" placeholder="0" class="w-full" oninput="updatePlanFeePreview()" /></div></div>
                      <div><label for="fee-uniformFee" class="font-semibold text-slate-700 block mb-1">Joining kit fee</label><div class="oxy-money-input"><span data-cur-symbol>₹</span><input type="number" id="fee-uniformFee" min="0" step="0.01" placeholder="0" class="w-full" oninput="updatePlanFeePreview()" /></div></div>
                    </div>
                  </div>
                  <div class="oxy-cfg-group">
                    <div class="oxy-cfg-group-head"><h5>Membership plans</h5><p>Set a price for each billing cycle you offer. A plan at 0 is hidden from the registration form.</p></div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div class="oxy-plan-card" data-plan-card="monthlyFee" data-months="1">
                    <div class="flex items-start justify-between gap-2">
                      <div><h5>Monthly</h5><p>Billed every month</p></div>
                      <span class="oxy-plan-state" data-plan-state></span>
                    </div>
                    <label for="fee-monthlyFee" class="sr-only">Monthly price</label>
                    <div class="oxy-money-input"><span data-cur-symbol>₹</span><input type="number" id="fee-monthlyFee" min="0" step="0.01" placeholder="0" class="w-full" oninput="updatePlanFeePreview()" /></div>
                    <div class="oxy-plan-meta" data-plan-meta>&nbsp;</div>
                  </div>
                  <div class="oxy-plan-card" data-plan-card="quarterlyFee" data-months="3">
                    <div class="flex items-start justify-between gap-2">
                      <div><h5>Quarterly</h5><p>Billed every 3 months</p></div>
                      <span class="oxy-plan-state" data-plan-state></span>
                    </div>
                    <label for="fee-quarterlyFee" class="sr-only">Quarterly price</label>
                    <div class="oxy-money-input"><span data-cur-symbol>₹</span><input type="number" id="fee-quarterlyFee" min="0" step="0.01" placeholder="0" class="w-full" oninput="updatePlanFeePreview()" /></div>
                    <div class="oxy-plan-meta" data-plan-meta>&nbsp;</div>
                  </div>
                  <div class="oxy-plan-card" data-plan-card="halfYearlyFee" data-months="6">
                    <div class="flex items-start justify-between gap-2">
                      <div><h5>Half-yearly</h5><p>Billed every 6 months</p></div>
                      <span class="oxy-plan-state" data-plan-state></span>
                    </div>
                    <label for="fee-halfYearlyFee" class="sr-only">Half-yearly price</label>
                    <div class="oxy-money-input"><span data-cur-symbol>₹</span><input type="number" id="fee-halfYearlyFee" min="0" step="0.01" placeholder="0" class="w-full" oninput="updatePlanFeePreview()" /></div>
                    <div class="oxy-plan-meta" data-plan-meta>&nbsp;</div>
                  </div>
                  <div class="oxy-plan-card" data-plan-card="yearlyFee" data-months="12">
                    <div class="flex items-start justify-between gap-2">
                      <div><h5>Yearly</h5><p>Billed once a year</p></div>
                      <span class="oxy-plan-state" data-plan-state></span>
                    </div>
                    <label for="fee-yearlyFee" class="sr-only">Yearly price</label>
                    <div class="oxy-money-input"><span data-cur-symbol>₹</span><input type="number" id="fee-yearlyFee" min="0" step="0.01" placeholder="0" class="w-full" oninput="updatePlanFeePreview()" /></div>
                    <div class="oxy-plan-meta" data-plan-meta>&nbsp;</div>
                  </div>
                    </div>
                  </div>
                </div>
                <aside class="oxy-cfg-group xl:sticky xl:top-2" aria-live="polite">
                  <div class="oxy-cfg-group-head"><h5>What a new member pays</h5><p>First payment on each plan, including one-time charges.</p></div>
                  <ul id="plan-fee-preview" class="space-y-2"></ul>
                  <p class="text-[10px] text-slate-400">Tax is applied on receipts according to Tax &amp; Legal settings.</p>
                </aside>
              </div>
              <div class="oxy-cfg-savebar"><span>Changes apply to new registrations and renewals from now on.</span><button type="submit" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">save</span>Save Plans &amp; Fees</button></div>
            </form>
          </div>

          <div id="admin-sec-tax" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <div class="min-w-0">
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-slate-700">gavel</span><span>Tax &amp; Legal</span></h3>
                <p class="text-xs text-slate-500">Tax registration printed on receipts. Fees are treated as tax-inclusive; each receipt keeps the rate that applied when it was issued.</p>
              </div>
              <select id="tax-inst-select" onchange="renderTaxSettingsForm()" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-60"></select>
            </div>
            <form id="tax-settings-form" class="space-y-4 text-xs" onsubmit="event.preventDefault(); saveTaxSettings();">
              <label class="flex items-center gap-2 p-3 rounded-xl border border-slate-200 cursor-pointer"><input type="checkbox" id="tax-enabled" class="oxy-check" /><span class="font-semibold text-slate-800">Charge tax on fee receipts</span></label>
              <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <div><label class="text-slate-700 block mb-1 font-semibold">Tax Name</label><input type="text" id="tax-label" maxlength="20" placeholder="GST" class="w-full uppercase" /></div>
                <div class="lg:col-span-2"><label class="text-slate-700 block mb-1 font-semibold">Registration Number</label><input type="text" id="tax-id" maxlength="30" placeholder="e.g. 27ABCDE1234F1Z5" class="w-full font-mono uppercase" autocomplete="off" /></div>
                <div><label class="text-slate-700 block mb-1 font-semibold">Rate (%)</label><input type="number" id="tax-rate" min="0" max="50" step="0.01" placeholder="18" class="w-full" /></div>
              </div>
              <div><label class="text-slate-700 block mb-1 font-semibold">Registered Legal Name</label><input type="text" id="tax-legal-name" maxlength="150" placeholder="As shown on the tax certificate" class="w-full" /></div>
              <div id="tax-preview" class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-[11px] text-slate-600"></div>
              <div class="flex justify-end"><button type="submit" class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold rounded-xl">Save Tax Settings</button></div>
            </form>
          </div>

          <div id="admin-sec-referrals" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-5">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <div class="min-w-0">
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-slate-700">handshake</span><span>Referral Bonuses &amp; Sales Team</span></h3>
                <p class="text-xs text-slate-500">Record who referred each customer and who onboarded them, configure referral bonus rules, and manage payouts.</p>
              </div>
              <select id="referral-inst-select" onchange="renderReferralSettingsForm()" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-60"></select>
            </div>
            <form id="referral-settings-form" class="space-y-4 text-xs" onsubmit="event.preventDefault(); saveReferralSettings();">
              <label class="flex items-center gap-2 p-3 rounded-xl border border-slate-200 cursor-pointer"><input type="checkbox" id="referral-enabled" class="oxy-check" /><span class="font-semibold text-slate-800">Enable referral bonuses for new enrollments</span></label>
              <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <div><label class="text-slate-700 block mb-1 font-semibold">Bonus Type</label><select id="referral-bonus-type" class="w-full"><option value="fixed">Fixed amount (₹)</option><option value="percentage">Percentage of fee (%)</option></select></div>
                <div><label class="text-slate-700 block mb-1 font-semibold">Bonus Value</label><input type="number" id="referral-bonus-value" min="0" step="0.01" placeholder="e.g. 500" class="w-full font-mono" oninput="updateReferralPreview()" /></div>
                <div><label class="text-slate-700 block mb-1 font-semibold">Minimum Fee Amount</label><input type="number" id="referral-min-fee" min="0" step="0.01" placeholder="e.g. 1000" class="w-full font-mono" oninput="updateReferralPreview()" /></div>
                <div><label class="text-slate-700 block mb-1 font-semibold">Payout Note</label><input type="text" id="referral-description" maxlength="500" placeholder="e.g. Credited after 30 days" class="w-full" /></div>
              </div>
              <div id="referral-preview" class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-[11px] text-slate-600"></div>
              <div class="flex justify-end"><button type="submit" class="px-5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold rounded-xl">Save Referral Bonus Settings</button></div>
            </form>
            <div id="referral-summary-cards" class="grid grid-cols-2 lg:grid-cols-4 gap-3"></div>
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pt-3 border-t border-slate-100">
              <h4 class="font-extrabold text-sm text-slate-900">Referral Attribution &amp; Payouts</h4>
              <div class="flex items-center gap-2">
                <select id="referral-status-filter" onchange="renderAdminReferralsTable()" class="bg-white border border-slate-300 text-xs font-medium">
                  <option value="all">All statuses</option><option value="pending">Pending</option><option value="qualified">Qualified</option><option value="paid">Paid</option><option value="void">Void</option>
                </select>
                <button type="button" onclick="loadAdminReferrals()" class="px-3 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold rounded-xl inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">refresh</span>Refresh</button>
              </div>
            </div>
            <div class="border border-slate-200 rounded-xl overflow-x-auto table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2.5 px-3">Student</th><th class="py-2.5 px-3">Referrer</th><th class="py-2.5 px-3">Salesperson</th><th class="py-2.5 px-3">Fee</th><th class="py-2.5 px-3">Bonus</th><th class="py-2.5 px-3">Status</th><th class="py-2.5 px-3 text-right">Actions</th></tr></thead>
                <tbody id="referral-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
            <div class="pt-4 border-t border-slate-100 space-y-2">
              <h4 class="font-extrabold text-sm text-slate-900">Salesperson Summary</h4>
              <div class="border border-slate-200 rounded-xl overflow-x-auto table-scroll-container">
                <table class="w-full text-left text-xs">
                  <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2.5 px-3">Salesperson</th><th class="py-2.5 px-3">Referrals</th><th class="py-2.5 px-3">Paid Referrals</th><th class="py-2.5 px-3">Bonus Paid</th><th class="py-2.5 px-3 text-right">Pending Bonus</th></tr></thead>
                  <tbody id="salesperson-summary-body" class="divide-y divide-slate-100 font-medium"></tbody>
                </table>
              </div>
            </div>
          </div>

          <div id="admin-sec-bank" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-indigo-600">account_balance</span><span>Bank &amp; Payment Details</span></h3>
                <p class="text-xs text-slate-500">Organisation defaults with optional per-branch payment overrides for member fees.</p>
              </div>
              <div class="flex items-center gap-2 flex-wrap">
                <select id="bank-config-branch" onchange="loadTenantBankDetails()" class="hidden" aria-hidden="true" tabindex="-1">
                  <option value="">Organisation defaults</option>
                </select>
                <button type="button" id="bank-revert-branch-btn" onclick="revertBranchPaymentOverrides()" class="hidden px-3.5 py-2 bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 text-xs font-medium rounded-xl">Revert branch</button>
                <button type="button" onclick="loadTenantBankDetails()" class="px-3.5 py-2 bg-slate-800 hover:bg-slate-900 text-white text-xs font-medium rounded-xl shadow inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">refresh</span>Refresh</button>
              </div>
            </div>
            <div><p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-1.5">Editing details for</p><div id="bank-branch-chips" class="oxy-scope-chips" role="group" aria-label="Choose organisation or branch"></div></div>
            <div id="bank-scope-banner" class="hidden text-[11px] px-3 py-2 rounded-xl border border-amber-200 bg-amber-50 text-amber-900"></div>
            <form id="tenant-bank-details-form" class="space-y-4 text-xs">
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div><label class="text-slate-700 block mb-1">Bank Name</label><input type="text" id="bank-name" placeholder="e.g. HDFC Bank" class="w-full" /></div>
                <div><label class="text-slate-700 block mb-1">Account Holder Name</label><input type="text" id="bank-account-name" placeholder="e.g. OxyFit" class="w-full" /></div>
                <div><label class="text-slate-700 block mb-1">Account Number</label><input type="text" id="bank-account-number" placeholder="Account number" class="w-full font-mono" /></div>
                <div><label class="text-slate-700 block mb-1">IFSC Code</label><input type="text" id="bank-ifsc" placeholder="HDFC0001234" class="w-full font-mono uppercase" /></div>
                <div class="sm:col-span-2"><label class="text-slate-700 block mb-1">Payment Instructions</label><input type="text" id="bank-instructions" placeholder="Share UTR reference after transfer" class="w-full" /></div>
              </div>

              <div class="rounded-xl border border-indigo-200 bg-gradient-to-br from-indigo-50/70 via-white to-emerald-50/70 p-3.5 space-y-3">
                <div class="flex items-center justify-between gap-2">
                  <div>
                    <div class="font-semibold text-slate-900 flex items-center gap-1.5"><span class="material-symbols-outlined text-base text-indigo-600">qr_code_2</span><span>UPI ID (VPA) &amp; Branding Panel</span></div>
                    <div class="text-[11px] text-slate-500">Controls the dynamic UPI QR card shown to members — payee name, branding, logo and VPA.</div>
                  </div>
                </div>
                <div class="grid grid-cols-1 lg:grid-cols-5 gap-3 items-start">
                  <div class="lg:col-span-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="sm:col-span-2"><label class="text-slate-700 block mb-1">UPI ID (VPA) *</label><input type="text" id="bank-upi-id" placeholder="yourgym@hdfcbank" class="w-full font-mono" oninput="renderAdminUpiPreview()" /></div>
                    <div><label class="text-slate-700 block mb-1">Payee Display Name</label><input type="text" id="bank-upi-payee-name" placeholder="e.g. Peak Fitness Studio" class="w-full" oninput="renderAdminUpiPreview()" /></div>
                    <div><label class="text-slate-700 block mb-1">Brand Name</label><input type="text" id="bank-upi-brand-name" placeholder="e.g. OxyFit Fitness" class="w-full" oninput="renderAdminUpiPreview()" /></div>
                    <div><label class="text-slate-700 block mb-1">Branch / Location Label</label><input type="text" id="bank-upi-branch-label" placeholder="e.g. Main Branch — Jaipur" class="w-full" oninput="renderAdminUpiPreview()" /></div>
                    <div><label class="text-slate-700 block mb-1">Branding Logo URL <span class="font-normal text-slate-400">(optional)</span></label><input type="text" id="bank-upi-logo-url" placeholder="https://.../logo.png" class="w-full font-mono" oninput="renderAdminUpiPreview()" /></div>
                  </div>
                  <div class="lg:col-span-2 rounded-2xl bg-white border border-slate-200 p-3 space-y-2.5 shadow-sm">
                    <div class="text-[10px] uppercase tracking-wide text-slate-400 font-semibold">Live UPI QR Preview</div>
                    <div class="flex items-center gap-2.5">
                      <img id="bank-upi-preview-logo" src="" alt="" class="hidden w-9 h-9 rounded-lg object-contain bg-white border border-slate-200 p-0.5" />
                      <div id="bank-upi-preview-logo-fallback" class="w-9 h-9 rounded-lg bg-indigo-600 text-white flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-lg">qr_code_2</span></div>
                      <div class="min-w-0">
                        <div id="bank-upi-preview-brand" class="font-bold text-slate-900 text-xs truncate">Brand Name</div>
                        <div id="bank-upi-preview-branch" class="text-[10px] text-slate-500 truncate">Branch label</div>
                      </div>
                    </div>
                    <div id="bank-upi-preview-qr" class="mx-auto w-fit p-1 bg-white border border-slate-200 rounded-xl min-h-[7.25rem] flex items-center justify-center"></div>
                    <div id="bank-upi-preview-error" class="text-[11px] text-center text-slate-500">Enter a UPI ID (VPA) to preview QR</div>
                    <div class="grid grid-cols-2 gap-2">
                      <div>
                        <label class="text-[10px] text-slate-500 block mb-0.5" for="bank-upi-preview-amount">Sample amount</label>
                        <input type="number" id="bank-upi-preview-amount" min="1" step="0.01" value="1.00" class="w-full font-mono text-[11px]" oninput="renderAdminUpiPreview()" />
                      </div>
                      <div class="flex items-end">
                        <button type="button" onclick="oxyfitCopyText(document.getElementById('bank-upi-id')?.value||'','UPI ID')" class="w-full py-2 text-[11px] font-semibold border border-slate-200 rounded-xl hover:bg-slate-50">Copy VPA</button>
                      </div>
                    </div>
                    <div class="text-[11px] space-y-0.5">
                      <div class="text-slate-500">Payee</div>
                      <div id="bank-upi-preview-payee" class="font-semibold text-slate-800 truncate">Payee Name</div>
                      <div class="text-slate-500 pt-1">UPI ID (VPA)</div>
                      <div id="bank-upi-preview-vpa" class="font-mono text-slate-900 truncate">vpa@bank</div>
                    </div>
                    <div id="bank-upi-preview-disabled" class="hidden text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5">UPI is disabled for members.</div>
                  </div>
                </div>
              </div>
              <div class="rounded-xl border border-slate-200 bg-slate-50 p-3.5 space-y-2">
                <div class="font-semibold text-slate-900 flex items-center gap-1.5"><span class="material-symbols-outlined text-base text-slate-600">tune</span><span>Payment Method Availability</span></div>
                <p class="text-[11px] text-slate-500">Enable or disable each payment method independently. Disabled methods are hidden from the member portal and rejected by the server.</p>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                  <label class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 bg-white cursor-pointer"><input type="checkbox" id="bank-upi-enabled" onchange="renderAdminUpiPreview()" checked /><span class="font-medium text-slate-800">UPI</span></label>
                  <label class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 bg-white cursor-pointer"><input type="checkbox" id="bank-netbanking-enabled" checked /><span class="font-medium text-slate-800">Net Banking <span class="block text-[10px] font-normal text-slate-500">Shown to members only when Razorpay, Cashfree or BillDesk is configured</span></span></label>
                  <label class="flex items-center gap-2 p-2.5 rounded-xl border border-slate-200 bg-white cursor-pointer"><input type="checkbox" id="bank-transfer-enabled" checked /><span class="font-medium text-slate-800">Bank Transfer</span></label>
                </div>
              </div>
              <button type="submit" class="px-5 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-xl shadow">Save Bank &amp; UPI Details</button>
            </form>
          </div>

          <!-- Area 6.2b: Manual Payment Verification Queue (UPI / Bank Transfer) + Partial Payment Requests -->
          <div id="admin-sec-orders" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
              <div class="min-w-0">
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-indigo-600">fact_check</span><span>Payment Verification</span></h3>
                <p class="text-xs text-slate-500">Review member-submitted payments and partial payment requests. Approving a payment records the receipt and updates dues instantly.</p>
              </div>
              <div id="pv-tabs" class="oxy-seg lg:shrink-0" role="tablist">
                <button type="button" data-pv-tab="all" class="active" onclick="setPaymentVerificationTab('all')">All</button>
                <button type="button" data-pv-tab="orders" onclick="setPaymentVerificationTab('orders')">Payments <span id="pv-count-orders" class="oxy-seg-count"></span></button>
                <button type="button" data-pv-tab="partial" onclick="setPaymentVerificationTab('partial')">Partial Requests <span id="pv-count-partial" class="oxy-seg-count"></span></button>
              </div>
            </div>
            <div id="pv-block-orders" class="space-y-3">
              <div class="flex flex-col md:flex-row md:items-center justify-between gap-2">
                <p id="pv-summary" class="text-xs text-slate-500">Members can pay a different amount only after an administrator or manager approves a partial request. Approvals last 7 days.</p>
                <div class="flex flex-col sm:flex-row sm:items-center gap-2 md:shrink-0">
                  <select id="admin-orders-status-filter" onchange="loadAdminPaymentOrders()" aria-label="Status" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-44">
                    <option value="all" selected>All Status</option>
                    <option value="pending">Awaiting Decision</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected / Declined</option>
                    <option value="expired">Expired</option>
                  </select>
                  <select id="admin-orders-provider-filter" onchange="loadAdminPaymentOrders()" aria-label="Payment method" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-44">
                    <option value="all" selected>All Methods</option>
                    <option value="manual">UPI, Net Banking &amp; Bank Transfer</option>
                    <option value="upi">UPI Only</option>
                    <option value="netbanking">Net Banking Only</option>
                    <option value="bank_transfer">Bank Transfer Only</option>
                    <option value="gateway">Online Gateway</option>
                  </select>
                  <button type="button" onclick="loadAdminPaymentOrders()" class="oxy-btn oxy-btn-dark"><span class="material-symbols-outlined">refresh</span>Refresh</button>
                </div>
              </div>
              <div class="table-scroll-container border border-slate-200 rounded-xl">
                <table class="oxy-data-table w-full text-left">
                  <thead>
                    <tr>
                      <th>Type</th>
                      <th>Member</th>
                      <th>Branch</th>
                      <th>Amount</th>
                      <th>Method / Reason</th>
                      <th>Reference</th>
                      <th>Submitted</th>
                      <th>Status</th>
                      <th class="text-right">Actions</th>
                    </tr>
                  </thead>
                  <tbody id="admin-payment-orders-table-body" class="divide-y divide-slate-100"></tbody>
                </table>
              </div>
            </div>
          </div>

          <!-- Area 6.3: Support Tickets Management (System Administration) -->
          <div id="admin-sec-support" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">support_agent</span><span>Support Tickets & Queries</span></h3>
                <p class="text-xs text-slate-500">Manage member, student, and staff support tickets across permitted scopes.</p>
              </div>
              <div class="flex items-center gap-2 flex-wrap">
                <select id="admin-support-status-filter" onchange="loadSupportTickets('admin')" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-auto sm:min-w-[140px]">
                  <option value="all">All Status</option>
                  <option value="open">Open</option>
                  <option value="in_progress">In Progress</option>
                  <option value="resolved">Resolved</option>
                  <option value="closed">Closed</option>
                </select>
                <button type="button" onclick="loadSupportTickets('admin')" class="oxy-btn-refresh"><span class="material-symbols-outlined">refresh</span>Refresh</button>
                <button type="button" data-perm="support:create" onclick="openCreateSupportTicketModal('admin')" class="action-btn-write px-3.5 py-2 bg-red-600 hover:bg-red-700 text-white text-xs font-medium rounded-xl shadow">+ Create Ticket</button>
              </div>
            </div>
            <div class="table-scroll-container border border-slate-200 rounded-xl">
              <table class="w-full text-left text-xs oxy-data-table">
                <thead class="bg-slate-100 text-slate-600 uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-2.5 px-4">Ticket ID</th>
                    <th class="py-2.5 px-4">Requester</th>
                    <th class="py-2.5 px-4">Category & Subject</th>
                    <th class="py-2.5 px-4">Status</th>
                    <th class="py-2.5 px-4">Created</th>
                    <th class="py-2.5 px-4 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody id="admin-support-tickets-table-body" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
          </div>

          <!-- Root-only Bug Tracker (central store of user-submitted bug reports) -->
          <div id="admin-sec-alerts" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3">
              <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">notifications_active</span><span>Notifications &amp; Alerts</span></h3>
              <p class="text-xs text-slate-500">Platform health, incidents, alert email (SMTP), recipients and delivery. Visible to authorised ROOT accounts only.</p>
            </div>
            <div id="alerts-centre-root"></div>
          </div>
          <div id="admin-sec-bug-tracker" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">bug_report</span><span>Bug Tracker</span></h3>
                <p class="text-xs text-slate-500">Bug reports submitted by users. Reporters can only see their own submissions.</p>
              </div>
              <div class="flex items-center gap-2 flex-wrap">
                <select id="bug-tracker-status-filter" onchange="loadBugTrackerSection()" class="bg-white border border-slate-300 text-xs font-medium w-full sm:w-auto sm:min-w-[140px]">
                  <option value="all">All Status</option>
                  <option value="open">Open</option>
                  <option value="in_progress">In Progress</option>
                  <option value="resolved">Resolved</option>
                  <option value="closed">Closed</option>
                </select>
                <button type="button" onclick="loadBugTrackerSection()" class="px-3.5 py-2 bg-slate-800 hover:bg-slate-900 text-white text-xs font-medium rounded-xl shadow inline-flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">refresh</span>Refresh</button>
              </div>
            </div>
            <div id="bug-tracker-stats" class="grid grid-cols-2 sm:grid-cols-5 gap-2.5"></div>
            <div class="table-scroll-container border border-slate-200 rounded-xl">
              <table class="w-full text-left text-xs oxy-data-table">
                <thead class="bg-slate-100 text-slate-600 uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-2.5 px-3">Report</th>
                    <th class="py-2.5 px-3">Reporter</th>
                    <th class="py-2.5 px-3">Description &amp; Error Info</th>
                    <th class="py-2.5 px-3">Status</th>
                    <th class="py-2.5 px-3">Submitted</th>
                    <th class="py-2.5 px-3 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody id="bug-tracker-table-body" class="divide-y divide-slate-100"></tbody>
              </table>
            </div>
            <div id="bug-tracker-empty" class="hidden text-center text-xs text-slate-500 py-8">No bug reports yet.</div>
          </div>

          <!-- Area 6: Email Delivery Logs -->
          <div id="admin-sec-emails" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-5">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-blue-600">outgoing_mail</span>
                  <span>Email Delivery Logs & Retry Console</span>
                </h3>
                <p class="text-xs text-slate-500">Outbound mail history with preview and one-click retry for failed deliveries.</p>
              </div>
              <div class="flex items-center gap-2">
                <button type="button" onclick="loadAdminEmailLogs()" class="oxy-btn-refresh">
                  <span class="material-symbols-outlined">refresh</span>
                  <span>Refresh</span>
                </button>
                <button type="button" onclick="clearAllEmailLogs()" class="px-3 py-1.5 bg-red-50 hover:bg-red-100 text-red-600 border border-red-200 font-bold text-xs rounded-xl flex items-center gap-1">
                  <span class="material-symbols-outlined text-sm">delete_sweep</span>
                  <span>Clear Logs</span>
                </button>
              </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
              <div class="p-3.5 bg-slate-50 border border-slate-200 rounded-lg"><div class="text-[11px] font-bold text-slate-500 uppercase">Total</div><div class="text-xl font-extrabold text-slate-900 mt-1" id="email-stat-total">0</div></div>
              <div class="p-3.5 bg-emerald-50 border border-emerald-200 rounded-lg"><div class="text-[11px] font-bold text-emerald-700 uppercase">Sent</div><div class="text-xl font-extrabold text-emerald-700 mt-1" id="email-stat-sent">0</div></div>
              <div class="p-3.5 bg-red-50 border border-red-200 rounded-lg"><div class="text-[11px] font-bold text-red-700 uppercase">Failed</div><div class="text-xl font-extrabold text-red-700 mt-1" id="email-stat-failed">0</div></div>
              <div class="p-3.5 bg-blue-50 border border-blue-200 rounded-lg"><div class="text-[11px] font-bold text-blue-700 uppercase">Success Rate</div><div class="text-xl font-extrabold text-blue-700 mt-1" id="email-stat-rate">—</div></div>
            </div>

            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <div class="flex items-center gap-2 flex-wrap">
                <select id="email-filter-status" onchange="filterAdminEmailLogs()" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold">
                  <option value="all">All Statuses</option>
                  <option value="sent">Sent</option>
                  <option value="failed">Failed</option>
                  <option value="pending">Pending</option>
                </select>
                <select id="email-filter-category" onchange="filterAdminEmailLogs()" class="px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs font-bold">
                  <option value="all">All Categories</option>
                  <option value="id_card">ID Card</option>
                  <option value="receipt">Receipt</option>
                  <option value="attendance_present">Attendance</option>
                  <option value="admission_approved" class="module-admissions-only">Admission</option>
                  <option value="custom">Custom</option>
                </select>
              </div>
              <input type="text" id="email-search-input" oninput="filterAdminEmailLogs()" placeholder="Search recipient, email, subject..." class="w-full sm:w-64 px-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs" />
            </div>

            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-2.5 px-4">Date & Time</th>
                    <th class="py-2.5 px-4">Recipient</th>
                    <th class="py-2.5 px-4">Category</th>
                    <th class="py-2.5 px-4">Subject</th>
                    <th class="py-2.5 px-4">Status</th>
                    <th class="py-2.5 px-4 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody id="admin-email-logs-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
          </div>

          <!-- Area 6.8: Centralised Data Export Center (Tabular Format) -->
          <div id="admin-sec-exports" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <div>
                <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-teal-600">download</span>
                  <span>Data Export Center</span>
                </h3>
                <p class="text-xs text-slate-500">Download members, attendance, finance and other records as CSV, Excel or PDF for the branches you can access.</p>
              </div>
              <div id="root-full-db-export-bar" class="root-only-nav flex items-center gap-2 flex-wrap">
                <span class="text-[11px] font-semibold text-red-700 uppercase">Full Database:</span>
                <button type="button" onclick="downloadFullDatabaseBackup('sql')" class="px-3 py-1.5 bg-slate-900 hover:bg-slate-800 text-white text-xs font-medium rounded-xl">SQL Dump</button>
                <button type="button" onclick="downloadFullDatabaseBackup('json')" class="px-3 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-medium rounded-xl">JSON Backup</button>
                <button type="button" onclick="downloadFullDatabaseBackup('csv')" class="px-3 py-1.5 bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-medium rounded-xl">CSV Global</button>
              </div>
            </div>
            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200">
                  <tr>
                    <th class="py-2.5 px-4">Dataset Module</th>
                    <th class="py-2.5 px-4">Scope & Permissions</th>
                    <th class="py-2.5 px-4 text-right">Download Format</th>
                  </tr>
                </thead>
                <tbody id="exports-center-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
          </div>

          <!-- Area 7: CENTRALISED SYSTEM & AUDIT LOGS (14 TABS) -->
          <div id="admin-sec-logs" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-4">
            <div class="border-b border-slate-100 pb-3 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
              <div>
                <h3 class="font-bold text-base text-slate-900 flex items-center gap-2">
                  <span class="material-symbols-outlined text-rose-600">assignment</span>
                  <span>System & Audit Logs</span>
                </h3>
                <p class="text-xs text-slate-500" id="logs-isolation-hint">Centralised audit, security, activity, communication & background job logs.</p>
              </div>
              <div class="flex items-center gap-2 flex-wrap">
                <button type="button" onclick="loadSystemLogsTab(appState.activeLogsTab || 'overview')" class="oxy-btn-refresh">
                  <span class="material-symbols-outlined">refresh</span>
                  <span>Refresh</span>
                </button>
                <button type="button" onclick="exportSystemLogs('csv')" class="px-3 py-1.5 bg-slate-900 hover:bg-slate-800 text-white font-semibold text-xs rounded-lg flex items-center gap-1">
                  <span class="material-symbols-outlined text-sm">download</span>
                  <span>Export CSV</span>
                </button>
                <button type="button" onclick="exportSystemLogs('pdf')" class="px-3 py-1.5 bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 font-semibold text-xs rounded-lg">Export PDF</button>
                <button id="btn-admin-clear-logs" onclick="clearAllAdminLogs()" class="px-3 py-1.5 bg-red-50 hover:bg-red-100 text-red-600 border border-red-200 font-semibold text-xs rounded-lg flex items-center gap-1">
                  <span class="material-symbols-outlined text-sm">delete_sweep</span>
                  <span>Clear Activity</span>
                </button>
              </div>
            </div>

            <!-- 14 Log Category Tabs -->
            <div id="system-logs-tabs-bar" class="flex flex-wrap gap-1.5 pb-1 border-b border-slate-100 text-[11px]"></div>

            <!-- Overview Metrics Row -->
            <div id="system-logs-overview-cards" class="grid grid-cols-2 sm:grid-cols-5 gap-2.5 text-xs"></div>

            <!-- Centralised Filter Toolbar -->
            <div class="bg-slate-50 p-3 rounded-xl border border-slate-200 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2 text-xs">
              <div class="lg:col-span-2">
                <input type="text" id="syslog-search" oninput="debounceSystemLogsLoad()" placeholder="Search events, actors, details..." class="w-full" />
              </div>
              <div>
                <input type="date" id="syslog-date-from" onchange="loadSystemLogsTab()" title="From Date" class="w-full" />
              </div>
              <div>
                <input type="date" id="syslog-date-to" onchange="loadSystemLogsTab()" title="To Date" class="w-full" />
              </div>
              <div>
                <select id="syslog-user-filter" onchange="loadSystemLogsTab()" class="w-full font-semibold">
                  <option value="all">All Users</option>
                </select>
              </div>
              <div class="flex gap-1.5">
                <select id="syslog-status-filter" onchange="loadSystemLogsTab()" class="w-full font-semibold">
                  <option value="all">All Status</option>
                  <option value="success">Success</option>
                  <option value="failed">Failed / Blocked</option>
                  <option value="pending">Pending</option>
                </select>
              </div>
              <div class="lg:col-span-2">
                <select id="syslog-branch-filter" onchange="loadSystemLogsTab()" class="w-full font-semibold">
                  <option value="all">All Permitted Branches</option>
                </select>
              </div>
              <div id="syslog-inst-filter-wrap" class="hidden lg:col-span-2">
                <select id="syslog-inst-filter" onchange="loadSystemLogsTab()" class="w-full font-semibold">
                  <option value="">Active Tenant Only</option>
                  <option value="all">All Organisations</option>
                </select>
              </div>
              <div id="syslog-retention-controls" class="lg:col-span-2 flex flex-wrap items-center gap-2 hidden">
                <input type="number" id="syslog-retention-days" min="7" max="3650" value="90" class="w-24 font-mono" aria-label="Retention days" title="Retention Days" />
                <button type="button" data-oxy-save="1" onclick="saveLogRetentionPolicy(false)" class="oxy-btn oxy-btn-primary shrink-0">Save Retention (Days)</button>
                <button type="button" onclick="saveLogRetentionPolicy(true)" class="px-3 py-2 bg-amber-50 border border-amber-200 hover:bg-amber-100 text-amber-800 font-semibold rounded-lg text-xs shrink-0">Prune Expired</button>
              </div>
            </div>

            <!-- Unified Log Table -->
            <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
              <table class="w-full text-left text-xs">
                <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                  <tr>
                    <th class="py-2.5 px-3">Timestamp</th>
                    <th class="py-2.5 px-3">Actor & Branch</th>
                    <th class="py-2.5 px-3">Category</th>
                    <th class="py-2.5 px-3">Event Summary</th>
                    <th class="py-2.5 px-3">Status</th>
                    <th class="py-2.5 px-3 text-right">Details / IP</th>
                  </tr>
                </thead>
                <tbody id="system-logs-unified-body" class="divide-y divide-slate-100 font-medium"></tbody>
              </table>
            </div>
          </div>

          <!-- Area 6c: ROOT DEPLOYMENT & UPGRADES -->
          <div id="admin-sec-deployment" class="admin-tab-area root-only-nav oxy-sec hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm">
            <div class="oxy-section-stack">
              <div class="oxy-section-head oxy-page-header oxy-sec-header flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                <div class="min-w-0">
                  <h3 class="oxy-page-title flex items-center gap-2"><span class="material-symbols-outlined text-red-600">rocket_launch</span><span>Deployment &amp; Upgrades</span></h3>
                  <p class="oxy-section-desc">Safely install release packages and upgrade existing installations. Existing databases, customer records, uploads, credentials and integrations are protected and never reset. Packages are validated in a separate staging area, backed up, migrated without destructive SQL, and rolled back automatically if health checks fail.</p>
                </div>
                <button type="button" onclick="loadDeploymentSection()" class="oxy-btn-refresh shrink-0"><span class="material-symbols-outlined">refresh</span><span>Refresh</span></button>
              </div>

              <div id="deploy-state-banner" class="p-3.5 rounded-xl border border-slate-200 bg-slate-50 text-xs text-slate-700">Loading installation state…</div>

              <div class="flex flex-col sm:flex-row sm:items-center gap-2">
                <div id="deploy-auto-upgrade-note" class="flex-1 p-3 rounded-xl border border-emerald-200 bg-emerald-50 text-xs text-emerald-900">Always auto-upgrade is enabled: newer validated release packages are automatically previewed and applied through the verified deployment workflow when safe.</div>
                <button type="button" data-oxy-save="1" data-required-root="1" onclick="deploymentRunAutoUpgrade()" class="oxy-btn oxy-btn-secondary shrink-0"><span class="material-symbols-outlined">upgrade</span><span>Run Auto-Upgrade</span></button>
              </div>

              <div class="oxy-card-grid">
                <div class="oxy-card"><span class="oxy-card-sub">Current application version</span><strong id="deploy-current-version" class="oxy-card-title">—</strong><span id="deploy-recorded-version" class="oxy-card-sub">—</span></div>
                <div class="oxy-card"><span class="oxy-card-sub">Installation state</span><strong id="deploy-install-state" class="oxy-card-title">—</strong><span id="deploy-install-state-note" class="oxy-card-sub">—</span></div>
                <div class="oxy-card"><span class="oxy-card-sub">Schema &amp; migration registry</span><strong id="deploy-schema-version" class="oxy-card-title">—</strong><span id="deploy-registry-note" class="oxy-card-sub">—</span></div>
                <div class="oxy-card"><span class="oxy-card-sub">Verified backups</span><strong id="deploy-backup-count" class="oxy-card-title">0</strong><span id="deploy-last-backup" class="oxy-card-sub">—</span></div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Version status</h4><p>Application version (version.txt), installed version recorded in the database, schema version and build identifier.</p></div>
                <div id="deploy-version-status" class="p-3 rounded-xl border border-slate-200 bg-slate-50 text-xs text-slate-700">Loading version status…</div>
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 mt-3">
                  <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
                    <table class="w-full text-left text-xs oxy-data-table">
                      <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                        <tr><th class="py-2.5 px-3">Upgrade</th><th class="py-2.5 px-3">Method</th><th class="py-2.5 px-3">Status</th><th class="py-2.5 px-3 text-right">Recorded</th></tr>
                      </thead>
                      <tbody id="deploy-upgrade-history-body" class="divide-y divide-slate-100 font-medium"></tbody>
                    </table>
                  </div>
                  <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
                    <table class="w-full text-left text-xs oxy-data-table">
                      <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                        <tr><th class="py-2.5 px-3">Release</th><th class="py-2.5 px-3">Notes</th><th class="py-2.5 px-3 text-right">Released</th></tr>
                      </thead>
                      <tbody id="deploy-release-notes-body" class="divide-y divide-slate-100 font-medium"></tbody>
                    </table>
                  </div>
                </div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Installation checks</h4><p>Multiple independent signals are inspected before any upgrade or installation action is allowed.</p></div>
                <div id="deploy-checks-list" class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs"></div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Pending migrations</h4><p>Review these database changes before deploying. Destructive operations (drop, truncate, rename, reseed, reset) are prohibited automatically.</p></div>
                <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
                  <table class="w-full text-left text-xs oxy-data-table">
                    <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                      <tr>
                        <th class="py-2.5 px-3">Migration</th>
                        <th class="py-2.5 px-3">Description</th>
                        <th class="py-2.5 px-3">Schema</th>
                        <th class="py-2.5 px-3">Mode</th>
                        <th class="py-2.5 px-3">Status</th>
                      </tr>
                    </thead>
                    <tbody id="deploy-pending-body" class="divide-y divide-slate-100 font-medium"></tbody>
                  </table>
                </div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Upload release ZIP</h4><p>Upload a signed release package built from the OxyFit source tree. Only validated, non-executable, non-protected files are accepted.</p></div>
                <div class="flex flex-col sm:flex-row gap-2 items-stretch sm:items-center">
                  <input type="file" id="deploy-zip-input" accept=".zip,application/zip" class="flex-1 text-xs" />
                  <button type="button" data-oxy-save="1" data-required-root="1" onclick="deploymentUploadZip()" class="oxy-btn oxy-btn-primary shrink-0"><span class="material-symbols-outlined">upload_file</span>Upload &amp; Validate</button>
                </div>
                <p id="deploy-upload-note" class="text-[11px] text-slate-500 mt-2">The archive is stored outside the webroot, checked for unsafe paths, hidden files, executables, protected files, version metadata and runtime compatibility before preview.</p>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Uploaded packages</h4><p>Newest first. Preview validates the staged release; Deploy starts the verified upgrade workflow.</p></div>
                <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
                  <table class="w-full text-left text-xs oxy-data-table">
                    <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                      <tr>
                        <th class="py-2.5 px-3">Uploaded</th>
                        <th class="py-2.5 px-3">Package</th>
                        <th class="py-2.5 px-3">Version</th>
                        <th class="py-2.5 px-3">Status</th>
                        <th class="py-2.5 px-3 text-right">Actions</th>
                      </tr>
                    </thead>
                    <tbody id="deploy-uploads-body" class="divide-y divide-slate-100 font-medium"></tbody>
                  </table>
                </div>
              </div>

              <div id="deploy-preview-box" class="oxy-section hidden">
                <div class="oxy-section-head"><h4>Release preview</h4><p id="deploy-preview-summary">Validate a package to see compatibility checks and migrations.</p></div>
                <div id="deploy-preview-content" class="space-y-3 text-xs"></div>
                <div class="flex flex-wrap gap-2 pt-2">
                  <button type="button" id="deploy-start-btn" data-oxy-save="1" data-required-root="1" onclick="deploymentStartUpgrade()" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">rocket_launch</span>Start Verified Upgrade</button>
                </div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Deployment progress &amp; history</h4><p>Every step, migration result, rollback and recovery recommendation is recorded in the audit trail.</p></div>
                <div id="deploy-latest-run" class="p-3.5 rounded-xl border border-slate-200 bg-slate-50 text-xs text-slate-700 space-y-2">No deployment runs yet.</div>
                <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container mt-3">
                  <table class="w-full text-left text-xs oxy-data-table">
                    <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                      <tr>
                        <th class="py-2.5 px-3">Started</th>
                        <th class="py-2.5 px-3">Mode</th>
                        <th class="py-2.5 px-3">Version</th>
                        <th class="py-2.5 px-3">Status</th>
                        <th class="py-2.5 px-3">Summary</th>
                      </tr>
                    </thead>
                    <tbody id="deploy-runs-body" class="divide-y divide-slate-100 font-medium"></tbody>
                  </table>
                </div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Backups &amp; recovery</h4><p>Verified backups include the database, configuration/secrets, uploads and release metadata, stored outside the webroot. Restoring a backup is an explicit maintenance operation and always creates a fresh safety backup first.</p></div>
                <div class="flex flex-wrap gap-2 mb-3">
                  <button type="button" data-oxy-save="1" data-required-root="1" onclick="deploymentCreateBackup()" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">backup</span>Create Verified Backup</button>
                </div>
                <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
                  <table class="w-full text-left text-xs oxy-data-table">
                    <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                      <tr>
                        <th class="py-2.5 px-3">Created</th>
                        <th class="py-2.5 px-3">Type</th>
                        <th class="py-2.5 px-3">Version</th>
                        <th class="py-2.5 px-3">Contents</th>
                        <th class="py-2.5 px-3">Status</th>
                        <th class="py-2.5 px-3 text-right">Actions</th>
                      </tr>
                    </thead>
                    <tbody id="deploy-backups-body" class="divide-y divide-slate-100 font-medium"></tbody>
                  </table>
                </div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Previous release snapshots</h4><p>Safe previous-release restore switches application files back and verifies health. The database is never rolled back automatically because newer customer transactions may exist.</p></div>
                <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
                  <table class="w-full text-left text-xs oxy-data-table">
                    <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                      <tr>
                        <th class="py-2.5 px-3">Snapshot</th>
                        <th class="py-2.5 px-3">Version</th>
                        <th class="py-2.5 px-3">Files</th>
                        <th class="py-2.5 px-3 text-right">Actions</th>
                      </tr>
                    </thead>
                    <tbody id="deploy-releases-body" class="divide-y divide-slate-100 font-medium"></tbody>
                  </table>
                </div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Deployment log</h4><p>Sanitised recent deployment events. Secrets, credentials and server paths are never shown.</p></div>
                <div id="deploy-logs-box" class="max-h-64 overflow-y-auto rounded-xl border border-slate-200 bg-slate-50 p-3 text-[11px] font-mono text-slate-700 space-y-1">No log entries yet.</div>
              </div>
            </div>
          </div>

          <!-- Area 7a: ROOT DEMO DATA MANAGEMENT -->
          <div id="admin-sec-demo-data" class="admin-tab-area root-only-nav oxy-sec hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm">
            <div class="oxy-section-stack">
              <div class="oxy-section-head oxy-page-header oxy-sec-header flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                <div class="min-w-0">
                  <h3 class="oxy-page-title flex items-center gap-2"><span class="material-symbols-outlined text-violet-600">dataset</span><span>Demo Data Management</span></h3>
                  <p class="oxy-section-desc">ROOT control of the clearly marked demo dataset (five records per applicable category). Demo records are isolated by batch markers and cleanup never touches genuine records.</p>
                </div>
                <button type="button" onclick="loadDemoDataStatus()" class="oxy-btn-refresh shrink-0"><span class="material-symbols-outlined">refresh</span><span>Refresh</span></button>
              </div>

              <div id="demo-data-status-cards" class="oxy-card-grid">
                <div class="oxy-card"><span class="oxy-card-sub">Dataset status</span><strong id="demo-status-active" class="oxy-card-title">Loading…</strong><span id="demo-status-batch" class="oxy-card-sub">—</span></div>
                <div class="oxy-card"><span class="oxy-card-sub">Demo records</span><strong id="demo-status-total" class="oxy-card-title">0</strong><span class="oxy-card-sub">Marked demo rows only</span></div>
                <div class="oxy-card"><span class="oxy-card-sub">Automatic hourly restoration</span><strong id="demo-status-auto" class="oxy-card-title">—</strong><span id="demo-status-next" class="oxy-card-sub">—</span></div>
                <div class="oxy-card"><span class="oxy-card-sub">Last restored</span><strong id="demo-status-restored" class="oxy-card-title">—</strong><span id="demo-status-run" class="oxy-card-sub">—</span></div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Category counts</h4><p>Default seed creates exactly five records per category with valid relationships.</p></div>
                <div id="demo-data-counts" class="oxy-card-grid"></div>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Actions</h4><p>Import or restore replaces only the active demo batch. Delete removes all marked demo rows for this organisation.</p></div>
                <div class="flex flex-wrap gap-2">
                  <button type="button" data-oxy-save="1" data-required-root="1" onclick="demoDataImport()" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">download</span>Import Demo Data</button>
                  <button type="button" data-oxy-save="1" data-required-root="1" onclick="demoDataRestore()" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">restore</span>Restore Default Demo Data</button>
                  <button type="button" data-oxy-save="1" data-required-root="1" onclick="demoDataRunNow()" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">play_arrow</span>Run Restoration Now</button>
                  <button type="button" data-oxy-save="1" data-required-root="1" onclick="demoDataDelete()" class="oxy-btn oxy-btn-danger"><span class="material-symbols-outlined">delete</span>Delete Demo Data</button>
                </div>
                <div class="oxy-savebar">
                  <label class="flex items-center gap-2 text-xs font-medium text-slate-700" for="demo-auto-restore-toggle">
                    <input type="checkbox" id="demo-auto-restore-toggle" class="rounded border-slate-300" />
                    <span>Enable automatic hourly demo restoration (idempotent, runs via cron/CLI)</span>
                  </label>
                  <div class="oxy-savebar-actions">
                    <button type="button" data-oxy-save="1" data-required-root="1" onclick="demoDataSaveSettings()" class="oxy-btn oxy-btn-primary"><span class="material-symbols-outlined">save</span>Save Demo Settings</button>
                  </div>
                </div>
                <p id="demo-data-run-message" class="text-[11px] text-slate-500"></p>
              </div>

              <div class="oxy-section">
                <div class="oxy-section-head"><h4>Recent runs</h4><p>Import, delete, manual run and hourly restoration history with status and timestamps.</p></div>
                <div class="overflow-x-auto border border-slate-200 rounded-xl table-scroll-container">
                  <table class="w-full text-left text-xs oxy-data-table">
                    <thead class="bg-slate-100 text-slate-600 font-semibold uppercase text-[10px] border-b border-slate-200 sticky top-0">
                      <tr>
                        <th class="py-2.5 px-3">Completed</th>
                        <th class="py-2.5 px-3">Type</th>
                        <th class="py-2.5 px-3">Trigger</th>
                        <th class="py-2.5 px-3">Status</th>
                        <th class="py-2.5 px-3">Message</th>
                        <th class="py-2.5 px-3">Actor</th>
                      </tr>
                    </thead>
                    <tbody id="demo-data-runs-body" class="divide-y divide-slate-100 font-medium"></tbody>
                  </table>
                </div>
              </div>
            </div>
          </div>

          <!-- Area 7b: ROOT SECURITY POLICY + MFA -->
          <div id="admin-sec-security" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-5">
            <div class="border-b border-slate-100 pb-3">
              <h3 class="font-semibold text-base text-slate-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-slate-600">shield_lock</span>
                <span>Platform Security Policy</span>
              </h3>
              <p class="text-xs text-slate-600 mt-1">Password rules, brute-force lockouts, optional MFA, and sensitive-action step-up. Administrators never see this panel.</p>
            </div>
            <form id="security-policy-form" class="space-y-4 text-xs" onsubmit="return false;">
              <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                <div><label class="font-semibold text-slate-700 block mb-1">Min password length</label><input type="number" id="sec-min-length" min="8" max="64" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">ROOT min length</label><input type="number" id="sec-root-min-length" min="8" max="64" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">Password history (users)</label><input type="number" id="sec-history" min="0" max="20" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">Password history (ROOT)</label><input type="number" id="sec-root-history" min="0" max="20" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">Max failed logins</label><input type="number" id="sec-max-fails" min="3" max="50" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">ROOT max failed logins</label><input type="number" id="sec-root-max-fails" min="3" max="50" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">Lockout minutes</label><input type="number" id="sec-lockout" min="5" max="1440" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">ROOT lockout minutes</label><input type="number" id="sec-root-lockout" min="5" max="1440" class="w-full" /></div>
                <div><label class="font-semibold text-slate-700 block mb-1">Step-up window (seconds)</label><input type="number" id="sec-stepup" min="60" max="7200" class="w-full" /></div>
              </div>
              <div class="flex flex-wrap gap-4">
                <label class="inline-flex items-center gap-2 font-medium text-slate-700"><input type="checkbox" id="sec-req-upper" /> Uppercase</label>
                <label class="inline-flex items-center gap-2 font-medium text-slate-700"><input type="checkbox" id="sec-req-lower" /> Lowercase</label>
                <label class="inline-flex items-center gap-2 font-medium text-slate-700"><input type="checkbox" id="sec-req-digit" /> Digit</label>
                <label class="inline-flex items-center gap-2 font-medium text-slate-700"><input type="checkbox" id="sec-req-special" /> Special (users)</label>
                <label class="inline-flex items-center gap-2 font-medium text-slate-700"><input type="checkbox" id="sec-root-req-special" /> Special (platform admin)</label>
                <label class="inline-flex items-center gap-2 font-medium text-slate-700"><input type="checkbox" id="sec-mfa-global" /> MFA available platform-wide</label>
                <label class="inline-flex items-center gap-2 font-medium text-slate-700"><input type="checkbox" id="sec-root-mfa-required" /> Require MFA for the platform admin account</label>
                <label class="inline-flex items-center gap-2 font-medium text-slate-700"><input type="checkbox" id="sec-privileged-mfa-required" /> Require MFA for organisation administrators and global managers</label>
              </div>
              <div class="flex flex-col sm:flex-row gap-3 pt-2 border-t border-slate-100">
                <input type="password" id="sec-confirm-password" placeholder="Confirm your password to save" class="flex-1" autocomplete="current-password" />
                <button type="button" id="btn-save-security-policy" data-oxy-save="1" data-required-perm="security:manage" class="oxy-btn oxy-btn-primary">Save Security Policy</button>
              </div>
            </form>
            <div class="p-4 rounded-xl border border-slate-200 bg-slate-50 space-y-3 text-xs">
              <div class="flex items-center justify-between gap-3">
                <div>
                  <strong class="text-slate-900 block">ROOT Multi-Factor Authentication (TOTP)</strong>
                  <span id="sec-mfa-status" class="text-slate-600">Status: loading…</span>
                </div>
                <div class="flex flex-wrap gap-2">
                  <button type="button" id="btn-mfa-setup" class="px-3 py-1.5 bg-indigo-600 text-white rounded-xl font-medium">Setup MFA</button>
                  <button type="button" id="btn-mfa-disable" class="px-3 py-1.5 bg-slate-200 text-slate-700 rounded-xl font-medium">Disable MFA</button>
                </div>
              </div>
              <div id="sec-mfa-setup-box" class="hidden space-y-2">
                <p class="text-slate-600">Add this secret to Google Authenticator / Authy, then enter a 6-digit code.</p>
                <code id="sec-mfa-secret" class="block font-mono text-[11px] break-all bg-white border border-slate-200 rounded-xl p-2"></code>
                <div class="flex flex-col sm:flex-row gap-2">
                  <input type="text" id="sec-mfa-code" maxlength="8" placeholder="6-digit code" class="flex-1 font-mono" autocomplete="one-time-code" />
                  <input type="password" id="sec-mfa-confirm-password" placeholder="Your password" class="flex-1" autocomplete="current-password" />
                  <button type="button" id="btn-mfa-enable" class="px-4 py-2 bg-emerald-600 text-white rounded-xl font-semibold">Enable MFA</button>
                </div>
              </div>
            </div>
          </div>

          <!-- Area 8: ROOT DANGER ZONE (3-STEP DEEP CLEAN WIPE WIZARD) -->
          <div id="admin-sec-pricing" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-5">
            <div class="border-b border-slate-100 pb-3">
              <h3 class="text-base font-semibold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">request_quote</span><span>Platform Subscription Pricing</span></h3>
              <p class="text-xs text-slate-500">Controls the public pricing shown on www.oxyfit.org. One branch is always included in the base subscription; additional branches are paid add-ons. Checkout remains disabled until rates are configured and enabled. Existing tenant billing is unaffected.</p>
            </div>
            <form id="platform-pricing-form" class="space-y-4 text-xs" novalidate>
              <div id="platform-pricing-status" class="rounded-xl border border-amber-200 bg-amber-50 text-amber-900 px-3.5 py-2.5 text-[11px]">Loading pricing configuration…</div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div><label class="block font-bold text-slate-700 mb-1">Plan name</label><input id="pp-plan-name" type="text" class="w-full" /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Currency (ISO)</label><input id="pp-currency" type="text" maxlength="3" class="w-full uppercase font-mono" placeholder="INR" /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Currency symbol</label><input id="pp-currency-symbol" type="text" maxlength="6" class="w-full" placeholder="₹" /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Base subscription (monthly) *</label><input id="pp-base" type="number" step="0.01" min="0" class="w-full" placeholder="Not configured" /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Branch add-on rate (per additional branch / month) *</label><input id="pp-addon" type="number" step="0.01" min="0" class="w-full" placeholder="Not configured" /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Tax rate (%)</label><input id="pp-tax-rate" type="number" step="0.0001" min="0" max="100" class="w-full" value="0" /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Tax label</label><input id="pp-tax-label" type="text" class="w-full" placeholder="GST" /></div>
                <div class="sm:col-span-2"><label class="block font-bold text-slate-700 mb-1">Plan summary</label><input id="pp-summary" type="text" class="w-full" /></div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div class="sm:col-span-2"><label class="block font-bold text-slate-700 mb-1">Tax note</label><input id="pp-tax-note" type="text" class="w-full" placeholder="Prices exclude GST. GST is added to the invoice where applicable." /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Default billing cycle</label><select id="pp-default-cycle" class="w-full"><option value="monthly">monthly</option><option value="quarterly">quarterly</option><option value="half_yearly">half_yearly</option><option value="yearly">yearly</option><option value="annual">annual</option></select></div>
              </div>
              <div><label class="block font-bold text-slate-700 mb-1">Billing note</label><input id="pp-billing-note" type="text" class="w-full" /></div>
              <div class="space-y-2">
                <div class="flex items-center justify-between gap-2 flex-wrap"><div><div class="font-bold text-slate-800">Billing cycles</div><div class="text-[11px] text-slate-500">Fixed cycle price overrides percentage arithmetic when set. Leave price blank to calculate from the monthly base and discount percentage.</div></div></div>
                <div id="pp-cycles-list" class="grid grid-cols-1 md:grid-cols-2 gap-3"></div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div><label class="block font-bold text-slate-700 mb-1">Inclusions (one per line)</label><textarea id="pp-inclusions" rows="3" class="w-full" placeholder="One inclusion per line"></textarea></div>
                <div><label class="block font-bold text-slate-700 mb-1">Add-ons (one per line)</label><textarea id="pp-addons" rows="3" class="w-full" placeholder="One add-on per line"></textarea></div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div><label class="block font-bold text-slate-700 mb-1">Public notes</label><textarea id="pp-notes" rows="2" class="w-full"></textarea></div>
                <div><label class="block font-bold text-slate-700 mb-1">Authorised pricing managers (usernames, one per line or comma separated)</label><textarea id="pp-pricing-managers" rows="2" class="w-full" placeholder="Administrator and ROOT accounts always have access"></textarea></div>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <div><label class="block font-bold text-slate-700 mb-1">Configuration effective from</label><input id="pp-effective-from" type="date" class="w-full" /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Default trial days</label><input id="pp-trial-days" type="number" min="0" max="365" step="1" value="0" class="w-full" /></div>
                <label class="flex items-center gap-2 font-bold text-slate-700 pt-5"><input type="checkbox" id="pp-active" class="accent-red-600" checked /> Pricing configuration active</label>
              </div>
              <div class="rounded-xl border border-slate-200 p-4 space-y-3">
                <div class="flex items-center justify-between gap-2 flex-wrap"><div><div class="font-bold text-slate-800">Multi-branch packages &amp; discounts</div><div class="text-[11px] text-slate-500">Tiers are evaluated by total branch count (including the 1 included branch). Discounts apply to eligible additional-branch charges. Enterprise tiers route to an enquiry instead of instant pricing.</div></div><button type="button" onclick="addPricingPackageRow()" class="px-3 py-1.5 rounded-lg bg-slate-900 text-white font-semibold">Add package</button></div>
                <div id="pp-packages-list" class="space-y-2"></div>
              </div>
              <div class="rounded-xl border border-slate-200 p-4 space-y-3">
                <div class="flex items-center justify-between gap-2 flex-wrap"><div><div class="font-bold text-slate-800">Plan catalogue</div><div class="text-[11px] text-slate-500">Optional advanced multi-plan catalogue. Each plan defines its own base price, included branches, additional branch price, trial and effective date. Only active, effective plans appear publicly.</div></div><button type="button" onclick="addPricingPlanRow()" class="px-3 py-1.5 rounded-lg bg-slate-900 text-white font-semibold">Add plan</button></div>
                <div id="pp-plans-list" class="space-y-3"></div>
              </div>
              <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div class="rounded-xl border border-slate-200 p-4 space-y-3">
                  <div class="flex items-center justify-between gap-2"><div class="font-bold text-slate-800">Priced add-on catalogue</div><button type="button" onclick="addPricingAddonRow()" class="px-3 py-1.5 rounded-lg bg-slate-900 text-white font-semibold">Add add-on</button></div>
                  <div id="pp-addon-catalog-list" class="space-y-2"></div>
                </div>
                <div class="rounded-xl border border-slate-200 p-4 space-y-3">
                  <div class="flex items-center justify-between gap-2"><div class="font-bold text-slate-800">Discount codes</div><button type="button" onclick="addPricingDiscountRow()" class="px-3 py-1.5 rounded-lg bg-slate-900 text-white font-semibold">Add discount</button></div>
                  <div id="pp-discounts-list" class="space-y-2"></div>
                </div>
              </div>
              <label class="flex items-center gap-2 font-bold text-slate-700"><input type="checkbox" id="pp-checkout-enabled" class="accent-red-600" /> Enable checkout enquiry on the public pricing page (requires configured base and add-on rates)</label>
              <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-[11px] text-amber-900">Saving a new version never alters existing subscriptions or issued invoices: each subscription stores an immutable price snapshot.</div>
              <div class="flex justify-end gap-2"><button type="submit" class="px-4 py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Save Pricing Configuration</button></div>
            </form>
            <div class="rounded-xl border border-slate-200 overflow-hidden">
              <div class="p-3.5 border-b border-slate-100 flex items-center justify-between gap-2 flex-wrap"><div><div class="font-semibold text-slate-900">Pricing Version History</div><div class="text-[11px] text-slate-500">Immutable snapshots of every saved pricing configuration.</div></div><button type="button" onclick="loadPricingHistory()" class="text-[11px] font-semibold text-red-600 hover:underline">Refresh</button></div>
              <div class="overflow-x-auto table-scroll-container"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2 px-3">Version</th><th class="py-2 px-3">Saved</th><th class="py-2 px-3">Currency</th><th class="py-2 px-3">Plans</th><th class="py-2 px-3">Active</th><th class="py-2 px-3">Summary</th></tr></thead><tbody id="pp-history-body" class="divide-y divide-slate-100"></tbody></table></div>
            </div>
          </div>

          <div id="admin-sec-subscription" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-slate-200 shadow-sm space-y-5">
            <div class="border-b border-slate-100 pb-3">
              <h3 class="text-base font-semibold text-slate-900 flex items-center gap-2"><span class="material-symbols-outlined text-red-600">autorenew</span><span>Organisation Subscription</span></h3>
              <p class="text-xs text-slate-500">Create and manage your organisation's OxyFit subscription using centrally configured plans. Prices are calculated by the server and stored as an immutable snapshot; only authorised status changes and billing adjustments are recorded in history.</p>
            </div>
            <div id="tenant-subscription-status" class="rounded-xl border border-slate-200 bg-slate-50 text-slate-700 px-3.5 py-2.5 text-[11px]">Loading subscription data…</div>
            <form id="tenant-subscription-form" class="space-y-3 text-xs">
              <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <div><label class="block font-bold text-slate-700 mb-1">Plan</label><select id="ts-plan" class="w-full"></select></div>
                <div><label class="block font-bold text-slate-700 mb-1">Branches</label><input id="ts-branches" type="number" min="1" max="500" step="1" value="1" class="w-full" required /></div>
                <div><label class="block font-bold text-slate-700 mb-1">Billing cycle</label><select id="ts-cycle" class="w-full"></select></div>
                <div><label class="block font-bold text-slate-700 mb-1">Discount code</label><input id="ts-discount" type="text" maxlength="40" class="w-full" placeholder="Optional" /></div>
              </div>
              <div id="ts-addons-wrap" class="hidden rounded-xl border border-slate-200 bg-slate-50 p-3 space-y-2"><div class="font-bold text-slate-700">Optional add-ons</div><div id="ts-addons-list" class="grid grid-cols-1 sm:grid-cols-2 gap-2"></div></div>
              <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div class="sm:col-span-2"><label class="block font-bold text-slate-700 mb-1">Notes</label><input id="ts-notes" type="text" maxlength="500" class="w-full" /></div>
                <label class="flex items-center gap-2 font-bold text-slate-700 pt-5"><input type="checkbox" id="ts-start-trial" class="accent-red-600" /> Start trial when available</label>
              </div>
              <div id="ts-quote-preview" class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-600">Calculate a server-validated quote before creating the subscription.</div>
              <div class="flex flex-wrap items-center justify-end gap-2">
                <button type="button" onclick="previewTenantSubscriptionQuote()" class="px-3 py-2 rounded-xl bg-white border border-slate-300 text-slate-700 font-semibold">Calculate Quote</button>
                <button type="submit" class="px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white font-semibold">Create Subscription</button>
              </div>
            </form>
            <div class="rounded-xl border border-slate-200 overflow-hidden">
              <div class="p-3.5 border-b border-slate-100 font-semibold text-sm text-slate-900">Subscription Records</div>
              <div class="overflow-x-auto table-scroll-container"><table class="w-full text-left text-xs"><thead class="bg-slate-50 text-slate-600 uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2 px-3">Plan / Cycle</th><th class="py-2 px-3">Branches</th><th class="py-2 px-3">Total</th><th class="py-2 px-3">Status</th><th class="py-2 px-3">Period</th><th class="py-2 px-3 text-right">Actions</th></tr></thead><tbody id="tenant-subscriptions-body" class="divide-y divide-slate-100"></tbody></table></div>
            </div>
            <div class="rounded-xl border border-slate-200 p-4 space-y-2">
              <div class="font-semibold text-slate-900 text-sm">Subscription History</div>
              <div id="tenant-subscription-history" class="space-y-2 text-xs text-slate-500">Select View History on a subscription to see its immutable audit timeline.</div>
            </div>
          </div>

          <div id="admin-sec-danger" class="admin-tab-area hidden p-5 rounded-2xl bg-white border border-red-200 shadow-sm space-y-5">
            <div class="border-b border-red-100 pb-3 flex items-center justify-between">
              <div>
                <h3 class="font-semibold text-base text-red-700 flex items-center gap-2">
                  <span class="material-symbols-outlined text-red-600">warning</span>
                  <span>Danger Zone — Wipe Business Data</span>
                </h3>
                <p class="text-xs text-slate-600">Remove business records for a chosen scope. The database structure, users, organisations, branches, configuration and audit logs are always kept, and legally required financial records (payments received, invoices, ledger, expenses and payroll) are never removed.</p>
              </div>
              <span class="px-2.5 py-1 bg-red-100 text-red-700 text-[11px] font-semibold rounded-xl" id="wipe-step-badge">Step 1 of 3</span>
            </div>

            <!-- Wizard Step 1: Scope, organisation and impact preview -->
            <div id="wipe-wizard-step-1" class="space-y-4 text-xs">
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <label class="block"><span class="font-semibold text-slate-700 block mb-1">What to wipe *</span>
                  <select id="wipe-scope" class="w-full" onchange="loadDangerWipePreview()">
                    <option value="demo">Demo data only (genuine records are not touched)</option>
                    <option value="crm">CRM: enquiries, follow-ups, ownership, handovers and referrals</option>
                    <option value="members">Members: profiles, attendance, BMI and uninvoiced PT</option>
                    <option value="finance">Finance: unpaid dues, unused coupons and unused vendors</option>
                    <option value="operations">Operations: schedules, batches, assets, support tickets and form responses</option>
                    <option value="logs">Delivery logs and finished background jobs</option>
                    <option value="all">All business data (every scope above except demo)</option>
                  </select>
                </label>
                <label class="block"><span class="font-semibold text-slate-700 block mb-1">Organisation *</span>
                  <select id="wipe-institution" class="w-full" onchange="loadDangerWipePreview()"></select>
                </label>
              </div>
              <div id="wipe-preview" class="p-4 bg-red-50 border border-red-200 rounded-xl text-red-900">Choose a scope to see exactly what will be removed.</div>
              <div class="p-3.5 bg-slate-50 border border-slate-200 rounded-xl text-slate-700">
                <strong class="text-slate-900 block">A verified server backup is created automatically before anything is removed.</strong>
                <span class="text-slate-500">If the backup cannot be created and verified, the wipe does not run. You can also download an offline copy now.</span>
                <div class="flex items-center gap-2 mt-2">
                  <button type="button" onclick="downloadFullDatabaseBackup('sql')" class="px-3 py-1.5 bg-slate-900 text-white rounded-xl font-medium">Download SQL</button>
                  <button type="button" onclick="downloadFullDatabaseBackup('json')" class="px-3 py-1.5 bg-indigo-600 text-white rounded-xl font-medium">Download JSON</button>
                </div>
              </div>
              <div class="flex justify-end pt-2 border-t border-slate-100">
                <button type="button" onclick="setDangerWipeStep(2)" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Continue to Confirmation &rarr;</button>
              </div>
            </div>

            <!-- Wizard Step 2: Type Phrase -->
            <div id="wipe-wizard-step-2" class="hidden space-y-4 text-xs">
              <div class="p-4 bg-amber-50 border border-amber-200 rounded-xl text-amber-900">
                To prevent accidental removal, type the exact phrase <strong class="font-mono select-all" id="wipe-phrase-hint">WIPE CRM DATA</strong> below.
              </div>
              <div>
                <label class="font-semibold text-slate-700 block mb-1">Confirmation Phrase *</label>
                <input type="text" id="wipe-confirm-phrase" autocomplete="off" class="w-full font-mono uppercase" />
              </div>
              <div class="flex items-center justify-between pt-2 border-t border-slate-100">
                <button type="button" onclick="setDangerWipeStep(1)" class="px-4 py-2 bg-slate-100 text-slate-700 font-medium rounded-xl">&larr; Back</button>
                <button type="button" onclick="validateWipeStep2()" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Verify Phrase &rarr;</button>
              </div>
            </div>

            <!-- Wizard Step 3: Verify Root Password -->
            <form id="danger-wipe-wizard-form" class="hidden space-y-4 text-xs wipe-wizard-step" data-step="3">
              <div class="p-4 bg-red-50 border border-red-200 rounded-xl text-red-900 font-medium">
                Final authorisation: enter your <strong>password</strong>. A verified backup is taken, then the selected records are removed in a single transaction.
              </div>
              <div>
                <label class="font-semibold text-slate-700 block mb-1">Your Password *</label>
                <input type="password" id="wipe-root-password" required placeholder="Enter your password" class="w-full" />
              </div>
              <div class="flex items-center justify-between pt-2 border-t border-slate-100">
                <button type="button" onclick="setDangerWipeStep(2)" class="px-4 py-2 bg-slate-100 text-slate-700 font-medium rounded-xl">&larr; Back</button>
                <button type="submit" class="px-5 py-2 bg-red-700 hover:bg-red-800 text-white font-semibold rounded-xl shadow">Back Up &amp; Wipe Selected Data</button>
              </div>
            </form>
          </div>
        </div>
      </div>

      </div>
    </main>

    <!-- MOBILE STATIC BOTTOM NAVIGATION BAR -->
    <nav id="mobile-bottom-nav" class="md:hidden shrink-0 z-30 bg-white border-t border-slate-200 px-2 py-1.5 shadow-lg flex items-stretch">
      <div id="mobile-ops-bottom-links" class="hidden flex-1 min-w-0 flex items-center justify-around">
        <a href="#" data-tab="dashboard" data-mob-tab="dashboard" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-red-600 font-bold">
          <span class="material-symbols-outlined text-xl">dashboard</span>
          <span class="text-[10px]">Dashboard</span>
        </a>
        <a href="#" data-tab="attendance" data-mob-tab="attendance" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">event_available</span>
          <span class="text-[10px]">Attendance</span>
        </a>
        <a href="#" data-tab="kiosk" data-mob-tab="kiosk" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">qr_code_scanner</span>
          <span class="text-[10px]">Scan</span>
        </a>
        <a href="#" data-tab="financials" data-mob-tab="financials" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">account_balance_wallet</span>
          <span class="text-[10px]">Ledger</span>
        </a>
        <a href="#" data-tab="directory" data-mob-tab="directory" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">school</span>
          <span class="text-[10px]" data-term="member_plural">Members</span>
        </a>
      </div>
      <div id="mobile-admin-bottom-links" class="hidden flex-1 min-w-0 flex items-center justify-around">
        <a href="#" data-tab="admin-dashboard" data-mob-tab="admin-dashboard" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-red-600 font-semibold">
          <span class="material-symbols-outlined text-xl">analytics</span>
          <span class="text-[10px]">Overview</span>
        </a>
        <a href="#" data-tab="admin-settings" data-admin-sec="rbac" data-mob-tab="admin-rbac" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">verified_user</span>
          <span class="text-[10px]">RBAC</span>
        </a>
        <a href="#" data-tab="admin-settings" data-admin-sec="users" data-mob-tab="admin-users" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">manage_accounts</span>
          <span class="text-[10px]">Users</span>
        </a>
        <a href="#" data-tab="admin-settings" data-admin-sec="branches" data-mob-tab="admin-branches" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">apartment</span>
          <span class="text-[10px]">Branches</span>
        </a>
        <a href="#" data-tab="admin-settings" data-admin-sec="logs" data-mob-tab="admin-logs" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">assignment</span>
          <span class="text-[10px]">Logs</span>
        </a>
        <a href="#" data-tab="admin-settings" data-admin-sec="bug-tracker" data-mob-tab="admin-bug-tracker" class="root-only-nav flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">bug_report</span>
          <span class="text-[10px]">Bugs</span>
        </a>
      </div>
      <div id="mobile-member-bottom-links" class="hidden flex-1 min-w-0 flex items-center justify-around">
        <a href="#" data-tab="member-portal" data-member-sec="profile" data-mob-tab="member-profile" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-red-600 font-semibold">
          <span class="material-symbols-outlined text-xl">person</span>
          <span class="text-[10px]">Profile</span>
        </a>
        <a href="#" data-tab="member-portal" data-member-sec="fees" data-mob-tab="member-fees" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">payments</span>
          <span class="text-[10px]">Fees</span>
        </a>
        <a href="#" data-tab="member-portal" data-member-sec="support" data-mob-tab="member-support" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">support_agent</span>
          <span class="text-[10px]">Support</span>
        </a>
        <a href="#" data-tab="member-portal" data-member-sec="attendance" data-mob-tab="member-attendance" class="flex flex-col items-center gap-1 p-1.5 rounded-xl text-slate-500 font-medium">
          <span class="material-symbols-outlined text-xl">calendar_month</span>
          <span class="text-[10px]">Schedule</span>
        </a>
      </div>
      <button type="button" id="mobile-more-btn" onclick="toggleMobileMoreSheet(true)" class="shrink-0 flex flex-col items-center justify-center gap-1 px-1 py-1.5 rounded-xl text-slate-500 font-medium" aria-label="More navigation" aria-controls="mobile-more-sheet" aria-expanded="false">
        <span class="material-symbols-outlined text-xl">grid_view</span>
        <span class="text-[10px]">More</span>
      </button>
    </nav>

    <!-- MOBILE "MORE" NAVIGATION BOTTOM SHEET -->
    <div id="mobile-more-backdrop" class="hidden md:hidden" onclick="toggleMobileMoreSheet(false)"></div>
    <div id="mobile-more-sheet" role="dialog" aria-modal="true" aria-labelledby="mobile-more-title" class="md:hidden">
      <div class="mobile-more-header">
        <div class="min-w-0">
          <p id="mobile-more-title" class="text-sm font-bold text-slate-900">Navigation</p>
          <p id="mobile-more-subtitle" class="text-[11px] text-slate-500 truncate">All menu items for your role</p>
        </div>
        <button type="button" onclick="toggleMobileMoreSheet(false)" class="h-8 w-8 rounded-lg bg-slate-100 text-slate-600 flex items-center justify-center shrink-0" aria-label="Close navigation menu">
          <span class="material-symbols-outlined text-lg">close</span>
        </button>
      </div>
      <div id="mobile-more-list"></div>
    </div>

    </div><!-- /#app-main-column -->
  </div>

  <!-- ========================================== -->
  <!-- MODALS                                     -->
  <!-- ========================================== -->

  <!-- MODAL: GLOBAL NOTIFICATION CENTER (HEADER BELL) -->
  <div id="global-notifications-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-4xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] modal-box">
      <div class="p-4 sm:p-5 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-2xl">notifications_active</span>
          <div>
            <h3 class="font-bold text-base text-slate-900">Global Notification Center</h3>
            <p class="text-xs text-slate-500">Real-time notifications, read states, individual alerts & bulk tenant broadcasts</p>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <button type="button" onclick="markAllNotificationsRead()" class="px-3 py-1.5 bg-red-50 hover:bg-red-100 text-red-600 font-semibold text-xs rounded-lg border border-red-200 transition flex items-center gap-1">
            <span class="material-symbols-outlined text-sm">done_all</span>
            <span>Mark All Read</span>
          </button>
          <button type="button" onclick="closeSpecificModal('global-notifications-modal')" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700 transition">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>
      </div>

      <!-- Notification Center Mode Tabs (Global Header = History & Bulk Broadcast Only) -->
      <div class="px-4 py-2 bg-slate-100 border-b border-slate-200 flex items-center gap-2 text-xs font-semibold overflow-x-auto shrink-0">
        <button type="button" id="gnt-tab-history" onclick="switchGlobalNotifTab('history')" class="px-3.5 py-1.5 rounded-lg bg-slate-900 text-white">Notification History</button>
        <button type="button" id="gnt-tab-bulk" onclick="switchGlobalNotifTab('bulk')" class="px-3.5 py-1.5 rounded-lg bg-white text-slate-700 hover:bg-slate-200">Bulk Notification Broadcast</button>
      </div>

      <!-- TAB 1: HISTORY & DELIVERY STATUS -->
      <div id="gnt-sec-history" class="flex-1 overflow-hidden flex flex-col min-h-0">
        <div class="p-3 bg-white border-b border-slate-100 flex flex-wrap items-center gap-2 text-xs shrink-0">
          <select id="gnt-filter-status" onchange="loadGlobalNotificationsHistory()" class="px-2.5 text-xs font-semibold">
            <option value="all">All Delivery States</option>
            <option value="unread">Unread Only</option>
            <option value="sent">Delivered / Sent</option>
            <option value="failed">Failed Alerts</option>
            <option value="pending">Pending</option>
          </select>
          <select id="gnt-filter-channel" onchange="loadGlobalNotificationsHistory()" class="px-2.5 text-xs font-semibold">
            <option value="all">All Channels</option>
            <option value="both">WhatsApp + Email</option>
            <option value="whatsapp">WhatsApp Only</option>
            <option value="email">Email Only</option>
          </select>
          <select id="gnt-filter-event" onchange="loadGlobalNotificationsHistory()" class="px-2.5 text-xs font-semibold">
            <option value="all">All Events</option>
            <option value="fee_overdue">Payment Reminder</option>
            <option value="fee_paid">Payment Receipt</option>
            <option value="admission_submitted" class="module-admissions-only">Admission Update</option>
            <option value="attendance_present">Attendance Present</option>
            <option value="attendance_absent">Attendance Absent</option>
            <option value="exam_notification" class="module-exams-only">Exam Reminder</option>
            <option value="announcement">Announcement</option>
          </select>
          <button type="button" onclick="loadGlobalNotificationsHistory()" class="ml-auto px-3 py-1.5 bg-slate-100 hover:bg-slate-200 rounded-lg font-semibold text-slate-700">Refresh</button>
        </div>
        <div id="gnt-history-list" class="p-4 overflow-y-auto flex-1 space-y-2.5 text-xs"></div>
      </div>

      <!-- TAB 2: BULK NOTIFICATION COMPOSER ONLY -->
      <form id="gnt-bulk-form" class="hidden p-5 overflow-y-auto flex-1 space-y-3.5 text-xs">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Target Audience *</label>
            <select id="gnt-bulk-audience" class="w-full font-semibold">
              <option value="all_students">All Active Members</option>
              <option value="fee_defaulters">Members with Pending / Overdue Fees</option>
              <option value="exam_candidates" class="module-exams-only term-exam-label">Exam Candidates</option>
            </select>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Branch Scope</label>
            <select id="gnt-bulk-branch" class="w-full font-semibold">
              <option value="all">All Permitted Branches</option>
            </select>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Delivery Channel</label>
            <select id="gnt-bulk-channel" class="w-full font-semibold">
              <option value="both">WhatsApp + Email</option>
              <option value="whatsapp">WhatsApp Only</option>
              <option value="email">Email Only</option>
            </select>
          </div>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Message Type</label>
          <select id="gnt-bulk-purpose" class="w-full font-semibold">
            <option value="marketing">Promotion or offer (only members who opted in to promotions)</option>
            <option value="service">Service notice about memberships, timings or closures (excludes members who opted out)</option>
          </select>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Insert Dynamic Tag (Email &amp; WhatsApp)</label>
          <div id="gnt-dynamic-tags-bar" class="flex flex-wrap gap-1.5"></div>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Announcement Subject</label>
          <input type="text" id="gnt-bulk-subject" placeholder="Important Notice - {institutionName}" class="w-full" />
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Message Content *</label>
          <textarea id="gnt-bulk-message" rows="3" required placeholder="Message sent respecting tenant boundaries and member consent..." class="w-full"></textarea>
        </div>
        <div class="flex justify-end pt-2 border-t border-slate-100">
          <button type="submit" class="px-5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold rounded-xl shadow flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm">campaign</span>
            <span>Dispatch Bulk Notification</span>
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: INDIVIDUAL STUDENT / USER NOTIFICATION LIGHTBOX -->
  <div id="individual-notification-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-lg rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-xl">send</span>
          <div>
            <h3 class="font-semibold text-base text-slate-900">Send Individual Notification</h3>
            <p class="text-xs text-slate-500" id="ind-notif-subtitle">Manual notification for specific student or staff member</p>
          </div>
        </div>
        <button type="button" onclick="closeSpecificModal('individual-notification-modal')" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="individual-notification-form" class="p-5 overflow-y-auto space-y-3.5 text-xs">
        <input type="hidden" id="ind-notif-target-type" value="student" />
        <input type="hidden" id="ind-notif-target-id" value="" />
        <div class="p-3 bg-slate-50 border border-slate-200 rounded-xl flex items-center justify-between">
          <strong class="text-slate-900" id="ind-notif-target-name">Recipient</strong>
          <span class="text-[11px] font-mono text-slate-500" id="ind-notif-target-meta">-</span>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Notification Type *</label>
            <select id="ind-notif-event" onchange="onIndividualEventPresetChange()" class="w-full font-semibold">
              <option value="fee_overdue">Payment Reminder</option>
              <option value="admission_approved" class="module-admissions-only">Admission Status Update</option>
              <option value="attendance_absent">Attendance Notification</option>
              <option value="exam_notification" class="module-exams-only">Examination Reminder</option>
              <option value="announcement">Custom Message</option>
            </select>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Channel *</label>
            <select id="ind-notif-channel" class="w-full font-semibold">
              <option value="both">WhatsApp + Email (If Available)</option>
              <option value="whatsapp">WhatsApp Only</option>
              <option value="email">Email Only</option>
            </select>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Mobile Number</label>
            <input type="text" id="ind-notif-phone" class="w-full font-mono" />
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Email (Optional)</label>
            <input type="email" id="ind-notif-email" class="w-full" />
          </div>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Insert Dynamic Tag</label>
          <div id="ind-dynamic-tags-bar" class="flex flex-wrap gap-1.5"></div>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Message *</label>
          <textarea id="ind-notif-message" rows="3" required class="w-full"></textarea>
        </div>
        <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
          <button type="button" onclick="closeSpecificModal('individual-notification-modal')" class="px-4 py-2 bg-slate-100 text-slate-700 font-semibold rounded-xl">Cancel</button>
          <button type="submit" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl shadow flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">send</span><span>Send Now</span></button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: TEMPLATE EDITOR LIGHTBOX -->
  <div id="template-editor-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-indigo-600 text-xl">article</span>
          <div>
            <h3 class="font-semibold text-base text-slate-900" id="template-modal-title">Create / Edit Message Template</h3>
            <p class="text-xs text-slate-500">Customise WhatsApp & Email message content and dynamic placeholders</p>
          </div>
        </div>
        <button type="button" onclick="closeSpecificModal('template-editor-modal')" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="message-template-form" class="p-5 overflow-y-auto space-y-3.5 text-xs">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Template Code *</label>
            <select id="mt-code" onchange="loadSelectedMessageTemplate(this.value)" class="w-full font-semibold">
              <option value="admission_submitted" class="module-admissions-only">Application Submission</option>
              <option value="admission_confirmation" class="module-admissions-only">Admission Confirmation</option>
              <option value="admission_approved" class="module-admissions-only">Application Approval</option>
              <option value="admission_rejected" class="module-admissions-only">Application Rejection</option>
              <option value="attendance_present">Attendance Present</option>
              <option value="attendance_absent">Attendance Absent</option>
              <option value="fee_payment">Fee Payment Confirmation</option>
              <option value="payment_receipt">Payment Receipt</option>
              <option value="fee_overdue">Overdue Fee Reminder</option>
              <option value="exam_notification" class="module-exams-only">Examination Notification</option>
              <option value="follow_up">Follow-Up Message</option>
              <option value="announcement">General Announcement</option>
            </select>
          </div>
          <div><label class="font-semibold text-slate-700 block mb-1">Template Name *</label><input type="text" id="mt-name" required class="w-full" /></div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Channel *</label>
            <select id="mt-channel" class="w-full font-semibold">
              <option value="both">WhatsApp + Email</option>
              <option value="whatsapp">WhatsApp Only</option>
              <option value="email">Email Only</option>
            </select>
          </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div><label class="font-semibold text-slate-700 block mb-1">Email Subject *</label><input type="text" id="mt-subject" required class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Approved WhatsApp Template Name</label><input type="text" id="mt-wa-name" class="w-full font-mono" /></div>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Insert Dynamic Variable</label>
          <div class="flex flex-wrap gap-1.5" id="mt-variable-chips"></div>
        </div>
        <div><label class="font-semibold text-slate-700 block mb-1">WhatsApp Message Body *</label><textarea id="mt-wa-body" rows="3" required class="w-full"></textarea></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Email HTML Body</label><textarea id="mt-email-body" rows="3" class="w-full font-mono"></textarea></div>
        <div class="flex items-center justify-between pt-2 border-t border-slate-100">
          <label class="flex items-center gap-2 font-semibold text-slate-700"><input type="checkbox" id="mt-active" checked /><span>Template Active</span></label>
          <div class="flex gap-2">
            <button type="button" onclick="closeSpecificModal('template-editor-modal')" class="px-4 py-2 bg-slate-100 text-slate-700 font-semibold rounded-xl">Cancel</button>
            <button type="submit" class="px-5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold rounded-xl shadow">Save Template</button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: CREATE USER LIGHTBOX -->
  <div id="create-user-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-xl">person_add</span>
          <div><h3 class="font-semibold text-base text-slate-900">Create User Account</h3><p class="text-xs text-slate-500">Assign tenant, branch scope, and system role</p></div>
        </div>
        <button type="button" onclick="closeSpecificModal('create-user-modal')" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="admin-create-user-form" class="p-5 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 gap-3.5 text-xs">
        <div><label class="font-semibold text-slate-700 block mb-1">Full Name *</label><input type="text" id="usr-name" oninput="autoFillUsernameFromName(this, 'usr-username')" required placeholder="e.g. Vikram Sharma" class="w-full" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Username (Auto-Generated / Editable) *</label><input type="text" id="usr-username" oninput="this.dataset.manual='1'" required placeholder="e.g. vikram.sharma" class="w-full" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Email Address *</label><input type="email" id="usr-email" required placeholder="e.g. vikram@example.com" class="w-full" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Password *</label><input type="password" id="usr-password" required placeholder="Minimum 6 chars" class="w-full" /></div>
        <div id="usr-institution-wrapper" class="hidden"><label class="font-semibold text-slate-700 block mb-1">Assigned Tenant</label><select id="usr-institution" class="w-full font-semibold"></select></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Primary Branch *</label><select id="usr-branch" class="w-full font-semibold"><option value="">Select branch</option></select></div>
        <div class="sm:col-span-2">
          <label class="font-semibold text-slate-700 block mb-1">Assign System Role *</label>
          <select id="usr-role" onchange="window.updateCreateUserRoleHints()" class="w-full font-semibold">
            <option value="admin" id="usr-role-tenant-admin-option">Administrator</option>
            <option value="global_manager">Global Manager — Multi-Branch Operations</option>
            <option value="branch_manager">Branch Manager — Single Branch Management</option>
            <option value="staff">Staff — Assigned Modules &amp; Member Records</option>
            <option value="front_desk">Front Desk — Reception &amp; Member Registration</option>
            <option value="member">Member — Member Portal</option>
          </select>
          <div id="usr-role-hint" class="mt-2 p-2.5 rounded-xl bg-slate-50 border border-slate-200 text-[11px] text-slate-600 leading-relaxed"></div>
        </div>
        <div class="sm:col-span-2 flex justify-end gap-2 pt-2 border-t border-slate-100">
          <button type="button" onclick="closeSpecificModal('create-user-modal')" class="px-4 py-2 bg-slate-100 text-slate-700 font-semibold rounded-xl">Cancel</button>
          <button type="submit" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl shadow flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">person_add</span><span>Create User</span></button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: WORKFLOW AUTOMATION LIGHTBOX -->
  <div id="workflow-editor-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-cyan-600 text-xl">account_tree</span>
          <div><h3 class="font-semibold text-base text-slate-900">Create Workflow Automation</h3><p class="text-xs text-slate-500">Configure event triggers, schedules, and notification channels</p></div>
        </div>
        <button type="button" onclick="closeSpecificModal('workflow-editor-modal')" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="workflow-automation-form" class="p-5 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 gap-3.5 text-xs">
        <div><label class="font-semibold text-slate-700 block mb-1">Workflow Name *</label><input type="text" id="wf-name" required placeholder="e.g. Overdue Fee Follow-up" class="w-full" /></div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Category *</label>
          <select id="wf-category" class="w-full font-semibold">
            <option value="admission" class="module-admissions-only">Admission Follow-ups</option>
            <option value="attendance">Attendance Automation</option>
            <option value="fee_collection">Fee Collection Automation</option>
            <option value="examination" class="module-exams-only">Examination Automation</option>
          </select>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Trigger Event *</label>
          <select id="wf-trigger" class="w-full font-semibold">
            <option value="admission_submitted" class="module-admissions-only">Admission Submitted</option>
            <option value="admission_incomplete_followup" class="module-admissions-only">Incomplete Admission Follow-Up (Scheduled)</option>
            <option value="pending_approval_reminder">Pending Approval Admin Reminder (Scheduled)</option>
            <option value="admission_approved" class="module-admissions-only">Application Approved</option>
            <option value="admission_rejected" class="module-admissions-only">Application Rejected</option>
            <option value="attendance_present">Attendance Marked Present</option>
            <option value="attendance_absent">Attendance Marked Absent</option>
            <option value="attendance_daily_summary">Daily Attendance Summary (Scheduled)</option>
            <option value="fee_paid">Fee Payment Received</option>
            <option value="fee_overdue">Fee Overdue Reminder (Scheduled)</option>
            <option value="exam_submitted" class="module-exams-only">Examination Submitted</option>
            <option value="exam_notification" class="module-exams-only">Examination Result / Schedule</option>
          </select>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Schedule</label>
          <select id="wf-schedule" class="w-full font-semibold">
            <option value="immediate">Immediate on Event</option>
            <option value="0 9 * * *">Daily Scheduled (09:00)</option>
          </select>
        </div>
        <div><label class="font-semibold text-slate-700 block mb-1">Message Template Code</label><input type="text" id="wf-template" value="fee_overdue" class="w-full font-mono" /></div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Channel & Branch Scope</label>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            <select id="wf-channel" class="font-semibold"><option value="both">WhatsApp + Email</option><option value="whatsapp">WhatsApp</option><option value="email">Email</option></select>
            <select id="wf-branch" class="font-semibold"><option value="all">All Branches</option></select>
          </div>
        </div>
        <div class="sm:col-span-2 flex items-center justify-between pt-2 border-t border-slate-100">
          <label class="flex items-center gap-2 font-semibold text-slate-700"><input type="checkbox" id="wf-active" checked /><span>Workflow Active</span></label>
          <div class="flex gap-2">
            <button type="button" onclick="closeSpecificModal('workflow-editor-modal')" class="px-4 py-2 bg-slate-100 text-slate-700 font-semibold rounded-xl">Cancel</button>
            <button type="submit" class="px-5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-semibold rounded-xl shadow">Save Workflow</button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: DYNAMIC APPLICATION LINK LIGHTBOX -->
  <div id="custom-form-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-xl">add_link</span>
          <div><h3 class="font-semibold text-base text-slate-900">Create Dynamic Application Link</h3><p class="text-xs text-slate-500"><span class="module-admissions-only">Admission, </span><span class="module-exams-only">exam, </span>or custom application link</p></div>
        </div>
        <button type="button" onclick="closeSpecificModal('custom-form-modal')" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="custom-form-builder-form" class="p-5 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 gap-3.5 text-xs">
        <div><label class="font-semibold text-slate-700 block mb-1">Form Title *</label><input type="text" id="cf-title" required placeholder="e.g. Summer Camp 2027 Registration" class="w-full" /></div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Form Type *</label>
          <select id="cf-type" class="w-full font-semibold">
            <option value="admission" class="module-admissions-only">New Admission Link</option>
            <option value="exam" class="module-exams-only" data-term="exam" data-term-tpl="{term} Link">Exam Link</option>
            <option value="custom">Custom Application Form</option>
          </select>
        </div>
        <div><label class="font-semibold text-slate-700 block mb-1">Branch *</label><select id="cf-branch" class="w-full font-semibold"><option value="">Select branch</option></select></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Link Expiration Date/Time</label><input type="datetime-local" id="cf-expires" class="w-full" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Max Submissions (0 = Unlimited)</label><input type="number" id="cf-max" min="0" value="0" class="w-full" /></div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Access Control</label>
          <select id="cf-access" class="w-full font-semibold">
            <option value="public">Public Link</option>
            <option value="token">Invite-Only (Access Token Required)</option>
          </select>
        </div>
        <div class="sm:col-span-2"><label class="font-semibold text-slate-700 block mb-1">Description / Instructions</label><input type="text" id="cf-desc" placeholder="Instructions shown on the public application page..." class="w-full" /></div>
        <div class="sm:col-span-2 flex justify-end gap-2 pt-2 border-t border-slate-100">
          <button type="button" onclick="closeSpecificModal('custom-form-modal')" class="px-4 py-2 bg-slate-100 text-slate-700 font-semibold rounded-xl">Cancel</button>
          <button type="submit" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl shadow flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">add_link</span><span>Generate Link</span></button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: SYSTEM ACTIVITY LOGS -->
  <div id="activity-logs-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[85vh] h-[580px] modal-box">
      <div class="p-5 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-2xl">notifications</span>
          <div>
            <h3 class="font-semibold text-base text-slate-900">System Activity Logs</h3>
            <p class="text-xs text-slate-500">Complete Audit Trail of Application Operations</p>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <button onclick="markAllLogsAsRead()" class="px-3 py-1.5 bg-red-50 hover:bg-red-100 text-red-600 font-bold text-xs rounded-xl border border-red-200 transition flex items-center gap-1">
            <span class="material-symbols-outlined text-sm">done_all</span>
            <span>Mark All Read</span>
          </button>
          <button id="close-logs-modal" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700 transition">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>
      </div>
      <div class="p-3 bg-slate-100 border-b border-slate-200 flex items-center gap-1.5 text-xs font-bold overflow-x-auto shrink-0">
        <button data-log-filter="all" class="log-filter-btn px-3 py-1.5 rounded-xl bg-red-600 text-white">All Logs</button>
        <button data-log-filter="attendance" class="log-filter-btn px-3 py-1.5 rounded-xl bg-white text-slate-600">Attendance</button>
        <button data-log-filter="enrollment" class="log-filter-btn px-3 py-1.5 rounded-xl bg-white text-slate-600" data-term="member_plural">Members</button>
        <button data-log-filter="payment" class="log-filter-btn px-3 py-1.5 rounded-xl bg-white text-slate-600">Financials</button>
        <button data-log-filter="system" class="log-filter-btn px-3 py-1.5 rounded-xl bg-white text-slate-600">System</button>
      </div>
      <div class="p-5 overflow-y-auto flex-1 space-y-3 text-xs min-h-0" id="logs-modal-container"></div>
      <div class="p-4 bg-slate-50 border-t border-slate-200 flex items-center justify-end shrink-0">
        <button id="btn-close-logs-modal" class="px-5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow">Close Logs</button>
      </div>
    </div>
  </div>

  <!-- MODAL: STUDENT DETAILS LIGHTBOX -->
  <div id="student-details-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-4xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col h-auto max-h-[90vh] md:h-[700px] modal-box">
      <div class="p-6 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-4 min-w-0">
          <img id="sd-header-photo" src="" alt="Student" class="w-14 h-14 rounded-full object-cover border-2 border-red-500 shadow" />
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <h3 class="font-extrabold text-lg text-slate-900 truncate" id="sd-header-name">Member Name</h3>
              <span id="sd-header-belt" class="belt-badge text-[10px] py-0.5 px-2"></span>
            </div>
            <div class="text-xs text-slate-500 font-mono flex items-center gap-2 mt-0.5">
              <span>ID: <strong class="text-red-600" id="sd-header-id">—</strong></span>
              <span>•</span>
              <span id="sd-header-status" class="status-badge status-active text-[9px]">Active</span>
            </div>
          </div>
        </div>
        <div class="flex items-center gap-2 shrink-0">
          <button type="button" id="sd-back-to-verification" onclick="returnFromPaymentVerification()" class="hidden px-3 py-2 rounded-xl bg-white border border-slate-300 hover:bg-slate-100 text-slate-700 text-xs font-semibold items-center gap-1.5">
            <span class="material-symbols-outlined text-base">arrow_back</span><span>Payment Verification</span>
          </button>
          <button id="close-sd-modal" class="p-2 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-700 transition" aria-label="Close member profile">
            <span class="material-symbols-outlined">close</span>
          </button>
        </div>
      </div>

      <div class="flex border-b border-slate-200 bg-slate-100 text-xs font-bold px-6 gap-2 shrink-0 overflow-x-auto">
        <button data-sd-tab="profile" class="sd-tab-btn px-4 py-3 border-b-2 border-red-600 text-red-600 flex items-center gap-1.5 font-bold">
          <span class="material-symbols-outlined text-sm">person</span><span>Profile & Contact</span>
        </button>
        <button data-sd-tab="fees" id="sd-tab-btn-fees" class="sd-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 flex items-center gap-1.5 font-bold">
          <span class="material-symbols-outlined text-sm">payments</span><span>Fees & Payments</span>
        </button>
        <button data-sd-tab="idcard" class="sd-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 flex items-center gap-1.5 font-bold">
          <span class="material-symbols-outlined text-sm">badge</span><span>Digital ID Card</span>
        </button>
        <button data-sd-tab="attendance" class="sd-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 flex items-center gap-1.5 font-bold">
          <span class="material-symbols-outlined text-sm">fact_check</span><span>Attendance History</span>
        </button>
      </div>

      <div class="p-4 sm:p-6 overflow-y-auto flex-1 min-h-0 max-h-[530px] space-y-6 text-xs text-slate-700">
        <div id="sd-tab-profile" class="sd-tab-content hidden space-y-4">
          <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
              <span class="text-[10px] font-bold text-slate-400 uppercase">Personal Information</span>
              <div class="space-y-1.5">
                <div class="flex justify-between"><span class="text-slate-500">Gender:</span> <strong id="sd-gender" class="text-slate-900">Male</strong></div>
                <div class="flex justify-between"><span class="text-slate-500">Date of Birth:</span> <strong id="sd-dob" class="text-slate-900">N/A</strong></div>
                <div class="flex justify-between"><span class="text-slate-500"><span data-term="admission" data-term-tpl="{term} Date">Admission Date</span>:</span> <strong id="sd-joindate" class="text-slate-900">N/A</strong></div>
                <div class="flex justify-between"><span class="text-slate-500">Fee Status:</span> <span id="sd-fee-status-badge" class="status-badge status-unmarked text-[10px]">—</span></div>
                <div class="flex justify-between"><span class="text-slate-500">Account Status:</span> <strong id="sd-account-status" class="text-slate-900">ACTIVE</strong></div>
              </div>
            </div>
            <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
              <span class="text-[10px] font-bold text-slate-400 uppercase">Primary Contact</span>
              <div class="space-y-1.5">
                <div class="flex justify-between"><span class="text-slate-500">Contact Person:</span> <strong id="sd-contact-name" class="text-slate-900">N/A</strong></div>
                <div class="flex justify-between"><span class="text-slate-500">Phone Number:</span> <strong id="sd-phone" class="font-mono text-slate-900">N/A</strong></div>
                <div class="flex justify-between"><span class="text-slate-500">Email Address:</span> <strong id="sd-email" class="text-slate-900">N/A</strong></div>
              </div>
            </div>
          </div>
          <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
            <span class="text-[10px] font-bold text-slate-400 uppercase">Full Residential Address</span>
            <p id="sd-full-address" class="font-medium text-slate-800 leading-relaxed">N/A</p>
          </div>
          <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
            <span class="text-[10px] font-bold text-slate-400 uppercase">Emergency Contact</span>
            <div class="flex justify-between items-center">
              <div>
                <div class="font-bold text-slate-900" id="sd-emerg-name">N/A</div>
                <div class="text-[10px] text-slate-500" id="sd-emerg-rel">Parent / Guardian</div>
              </div>
              <div class="font-mono font-bold text-red-600" id="sd-emerg-phone">N/A</div>
            </div>
          </div>
        </div>

        <div id="sd-tab-fees" class="sd-tab-content hidden space-y-4">
          <div id="sd-txn-context" class="hidden oxy-txn-context" role="status" aria-live="polite"></div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div class="p-4 bg-slate-50 rounded-xl border border-slate-200"><span class="text-[10px] font-bold text-slate-400 uppercase">Plan Fee</span><div class="text-xl font-extrabold text-slate-900 mt-1" id="sd-plan-fee">—</div></div>
            <div class="p-4 bg-emerald-50 rounded-xl border border-emerald-200"><span class="text-[10px] font-bold text-emerald-700 uppercase">Total Paid</span><div class="text-xl font-extrabold text-emerald-800 mt-1" id="sd-total-paid">—</div></div>
            <div class="p-4 bg-rose-50 rounded-xl border border-rose-200"><span class="text-[10px] font-bold text-rose-700 uppercase">Pending Due</span><div class="text-xl font-extrabold text-rose-800 mt-1" id="sd-fee-due">—</div></div>
            <div class="p-4 bg-blue-50 rounded-xl border border-blue-200"><span class="text-[10px] font-bold text-blue-700 uppercase">Fee Status</span><div class="text-sm font-extrabold text-blue-800 mt-1" id="sd-fee-status-note">—</div></div>
          </div>
          <div class="border border-slate-200 rounded-2xl overflow-hidden overflow-x-auto table-scroll-container">
            <table class="w-full text-left text-xs">
              <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px]"><tr><th class="py-2.5 px-4">Invoice #</th><th class="py-2.5 px-4">Date</th><th class="py-2.5 px-4">Method</th><th class="py-2.5 px-4">Paid</th><th class="py-2.5 px-4 text-right">Receipt</th></tr></thead>
              <tbody id="sd-invoices-list" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
        </div>

        <div id="sd-tab-idcard" class="sd-tab-content hidden space-y-4">
          <div class="flex justify-center" id="sd-idcard-mount"></div>
        </div>

        <div id="sd-tab-attendance" class="sd-tab-content hidden space-y-4">
          <div class="border border-slate-200 rounded-2xl overflow-hidden overflow-x-auto table-scroll-container">
            <table class="w-full text-left text-xs">
              <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px]"><tr><th class="py-2.5 px-4">Date</th><th class="py-2.5 px-4">Time</th><th class="py-2.5 px-4">Status</th></tr></thead>
              <tbody id="sd-attendance-list" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
        </div>
      </div>

      <div class="p-4 bg-slate-50 border-t border-slate-200 flex items-center justify-between gap-3 shrink-0">
        <div id="sd-status-toggle-box" class="oxy-profile-actions flex-1 min-w-0"></div>
        <button id="btn-close-sd-modal" class="px-5 py-2 bg-slate-900 hover:bg-slate-800 text-white font-bold text-xs rounded-xl shadow shrink-0">Close</button>
      </div>
    </div>
  </div>

  <!-- MODAL: EDIT STUDENT PROFILE -->
  <div id="edit-student-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-3xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col h-auto max-h-[90vh] modal-box">
      <div class="p-5 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-3">
          <span class="material-symbols-outlined text-amber-600 text-2xl">edit_square</span>
          <div><h3 class="font-extrabold text-base text-slate-900">Edit Member Profile</h3><p class="text-xs text-slate-500">Update member records</p></div>
        </div>
        <button id="close-edit-student-modal" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="edit-student-form" class="p-6 overflow-y-auto flex-1 space-y-4 text-xs">
        <input type="hidden" id="edit-student-id-hidden" />
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div><label class="font-semibold text-slate-700 block mb-1">Full Name *</label><input type="text" id="edit-student-name" required class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Gender *</label><select id="edit-student-gender" required class="w-full"><option value="Male">Male</option><option value="Female">Female</option><option value="Other">Other</option></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Date of Birth</label><input type="date" id="edit-student-dob" class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1"><span data-term="admission" data-term-tpl="{term} Date">Admission Date</span> *</label><input type="date" id="edit-student-join-date" required class="w-full font-bold" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1"><span data-term="level">Level</span> *</label><select id="edit-student-belt" required class="w-full font-bold"></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Phone *</label><input type="tel" id="edit-student-phone" required class="w-full font-mono" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Email *</label><input type="email" id="edit-student-email" required class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Emergency Contact Person</label><input type="text" id="edit-student-emerg-name" class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Emergency Phone</label><input type="tel" id="edit-student-emerg-phone" class="w-full font-mono" /></div>
          <div class="sm:col-span-2"><label class="font-semibold text-slate-700 block mb-1">Address</label><input type="text" id="edit-student-address" class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">City</label><input type="text" id="edit-student-city" class="w-full" /></div>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-2"><div><label class="font-semibold text-slate-700 block mb-1">State</label><input type="text" id="edit-student-state" class="w-full" /></div><div><label class="font-semibold text-slate-700 block mb-1">Pincode</label><input type="text" id="edit-student-pincode" class="w-full font-mono" /></div></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Membership Plan</label><select id="edit-student-plan" class="w-full"><option value="Monthly Plan">Monthly Plan</option><option value="Quarterly Plan (3 Months)">Quarterly Plan (3 Months)</option><option value="Half-Yearly Plan (6 Months)">Half-Yearly Plan (6 Months)</option><option value="Annual Plan (12 Months)">Annual Plan (12 Months)</option></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Monthly Fee</label><input type="number" id="edit-student-monthly-fee" class="w-full font-mono font-bold" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Account Status</label><select id="edit-student-status" class="w-full font-bold"><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Branch *</label><select id="edit-student-branch" required class="w-full font-bold"><option value="">Select branch</option></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Referral Code</label><input type="text" id="edit-student-referral-code" maxlength="50" class="w-full font-mono" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Salesperson / Onboarded By</label><select id="edit-student-salesperson" class="w-full"><option value="">— Select salesperson —</option></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Referrer Name</label><input type="text" id="edit-student-referrer-name" maxlength="150" class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Referrer Phone</label><input type="tel" id="edit-student-referrer-phone" maxlength="50" class="w-full font-mono" /></div>
          <div class="sm:col-span-2"><label class="font-semibold text-slate-700 block mb-1">Photo URL</label><input type="url" id="edit-student-avatar" class="w-full" /></div>
        </div>
        <div class="pt-4 border-t border-slate-200 flex items-center justify-end gap-3">
          <button type="button" id="btn-cancel-edit-student" class="px-4 py-2 bg-slate-200 text-slate-700 font-bold rounded-xl">Cancel</button>
          <button type="submit" class="px-6 py-2 bg-amber-600 hover:bg-amber-700 text-white font-bold rounded-xl shadow">Save Changes</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: RESET PASSWORD -->
  <div id="reset-password-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-md rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-amber-600 text-xl">lock_reset</span>
          <div><h3 class="font-semibold text-base text-slate-900">Change Account Password</h3><p class="text-xs text-slate-500">Choose a strong password you have not used before</p></div>
        </div>
        <button type="button" id="close-reset-pass-modal" aria-label="Close" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="reset-password-form" class="p-5 overflow-y-auto space-y-3.5 text-xs">
        <div><label class="font-semibold text-slate-700 block mb-1">Current Password *</label><input type="password" id="reset-old-pass" required class="w-full" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">New Password *</label><input type="password" id="reset-new-pass" required minlength="6" autocomplete="new-password" placeholder="Min. 6 chars with upper, lower &amp; a number" class="w-full" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Confirm New Password *</label><input type="password" id="reset-confirm-pass" required class="w-full" /></div>
        <div class="flex justify-end gap-2 pt-2">
          <button type="button" id="btn-cancel-reset-pass" class="px-4 py-2 bg-slate-100 text-slate-700 font-bold rounded-xl">Cancel</button>
          <button type="submit" class="px-5 py-2 bg-amber-600 hover:bg-amber-700 text-white font-bold rounded-xl shadow">Update Password</button>
        </div>
      </form>
    </div>
  </div>

<?php endif; // $serverAuthUser (authenticated shell + internal modals) ?>

  <!-- MODAL: ENTERPRISE LIGHTBOX FEEDBACK SYSTEM (available on login screen for alerts/confirmations) -->
  <div id="oxyfit-lightbox-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div data-lb-panel class="bg-white w-full max-w-lg rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box relative">
      <div class="oxy-modal-head p-5 bg-slate-50 flex items-center justify-between gap-3 border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5 min-w-0">
          <span id="lb-icon-box" class="oxy-modal-icon text-red-600"><span class="material-symbols-outlined text-xl" id="lb-icon">info</span></span>
          <div class="min-w-0">
            <h3 class="font-semibold text-base text-slate-900 truncate" id="lb-title">System Message</h3>
            <p class="text-xs text-slate-500 hidden" id="lb-subtitle"></p>
          </div>
        </div>
        <button type="button" id="lb-btn-close" aria-label="Close" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700 shrink-0"><span class="material-symbols-outlined">close</span></button>
      </div>
      <div class="p-5 overflow-y-auto flex-1 min-h-0 space-y-3.5 text-xs" id="lb-body">
        <div class="text-xs text-slate-600 leading-relaxed" id="lb-message">Notification details...</div>
        <div id="lb-fields-container" class="hidden grid grid-cols-1 gap-3.5"></div>
        <div id="lb-error-box" class="hidden p-3 bg-red-50 border border-red-200 text-red-700 text-xs font-semibold rounded-xl"></div>
      </div>
      <div class="oxy-modal-foot px-5 py-4 border-t border-slate-100 flex items-center justify-end gap-2 shrink-0" id="lb-actions">
        <button id="lb-btn-cancel" type="button" class="hidden oxy-btn oxy-btn-secondary">Cancel</button>
        <button id="lb-btn-confirm" type="button" class="oxy-btn oxy-btn-primary">
          <span id="lb-confirm-text">OK</span>
        </button>
      </div>
    </div>
  </div>

  <?php if ($serverAuthUser): ?>
  <!-- MODAL: PAYMENT GATEWAY CHECKOUT LIGHTBOX -->
  <div id="oxyfit-gateway-modal" class="hidden fixed inset-0 z-[60] bg-slate-900/70 backdrop-blur-sm flex items-center justify-center p-3 modal-backdrop-container" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl max-h-[94vh] rounded-3xl shadow-2xl border border-slate-200 flex flex-col overflow-hidden">
      <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between gap-3 shrink-0">
        <div class="flex items-center gap-3 min-w-0">
          <div id="gw-modal-icon" class="w-10 h-10 rounded-xl bg-emerald-100 text-emerald-700 flex items-center justify-center shrink-0"><span class="material-symbols-outlined text-xl">lock</span></div>
          <div class="min-w-0">
            <h3 id="gw-modal-title" class="font-extrabold text-base text-slate-900 truncate">Secure Checkout</h3>
            <p id="gw-modal-subtitle" class="text-[11px] text-slate-500 truncate">Complete your payment securely</p>
          </div>
        </div>
        <div class="flex items-center gap-2 shrink-0">
          <span id="gw-modal-amount" class="text-sm font-extrabold text-emerald-700 bg-emerald-50 border border-emerald-200 px-3 py-1 rounded-xl">—</span>
          <button type="button" id="gw-modal-close" onclick="closeGatewayCheckout()" class="p-1.5 rounded-lg hover:bg-slate-100 text-slate-500" title="Cancel payment"><span class="material-symbols-outlined">close</span></button>
        </div>
      </div>
      <div class="px-5 py-3 border-b border-slate-100 bg-slate-50/70 flex items-center gap-2 text-[11px] text-slate-600 shrink-0">
        <span class="material-symbols-outlined text-base text-emerald-600">verified_user</span>
        <span id="gw-modal-status">Initialising secure gateway session…</span>
      </div>
      <div id="gw-modal-body" class="flex-1 overflow-auto bg-slate-50 p-4 min-h-[320px] flex flex-col items-center justify-center">
        <div id="gw-modal-loading" class="text-center space-y-3 py-10">
          <div class="w-10 h-10 border-4 border-emerald-200 border-t-emerald-600 rounded-full animate-spin mx-auto"></div>
          <p class="text-xs text-slate-500 font-medium">Preparing secure checkout…</p>
        </div>
        <div id="gw-modal-mount" class="hidden w-full"></div>
        <iframe id="gw-modal-frame" class="hidden w-full rounded-xl border border-slate-200 bg-white" style="height:70vh" title="Payment gateway checkout"></iframe>
      </div>
      <div class="px-5 py-3 border-t border-slate-100 flex items-center justify-between gap-3 shrink-0 text-[11px] text-slate-500">
        <span id="gw-modal-order-ref" class="font-mono truncate"></span>
        <div class="flex items-center gap-2">
          <button type="button" id="gw-modal-verify-btn" onclick="verifyGatewayCheckout()" class="hidden px-3 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-xl text-xs">I've Completed Payment — Verify</button>
          <button type="button" id="gw-modal-cancel-btn" onclick="closeGatewayCheckout()" class="px-3 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold rounded-xl text-xs">Cancel</button>
        </div>
      </div>
    </div>
  </div>

  <!-- MODAL: USER PROFILE -->
  <div id="user-profile-modal" class="hidden fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-lg rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-xl">account_circle</span>
          <div><h3 class="font-semibold text-base text-slate-900">My Profile</h3><p class="text-xs text-slate-500">Your name and email shown across the workspace</p></div>
        </div>
        <button type="button" id="close-user-profile-modal" aria-label="Close" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="user-profile-form" class="p-5 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 gap-3.5 text-xs">
        <div class="sm:col-span-2 flex items-center gap-3 p-3.5 bg-slate-50 rounded-xl border border-slate-200">
          <div class="w-11 h-11 rounded-xl bg-red-100 text-red-600 flex items-center justify-center border border-red-200 shrink-0"><span class="material-symbols-outlined text-2xl">person</span></div>
          <div class="min-w-0 space-y-1">
            <h4 class="font-semibold text-sm text-slate-900 truncate" id="prof-display-name">User Name</h4>
            <div class="flex items-center gap-2 flex-wrap"><span class="text-[11px] font-mono text-slate-500" id="prof-display-username">@username</span><span id="prof-role-badge" class="role-badge role-admin">Administrator</span></div>
          </div>
        </div>
        <div><label for="prof-input-name" class="font-semibold text-slate-700 block mb-1">Full Name *</label><input type="text" id="prof-input-name" required class="w-full" /></div>
        <div><label for="prof-input-email" class="font-semibold text-slate-700 block mb-1">Email Address *</label><input type="email" id="prof-input-email" required class="w-full" /></div>
        <div class="sm:col-span-2">
          <label for="prof-input-timezone" class="font-semibold text-slate-700 block mb-1">Time zone</label>
          <select id="prof-input-timezone" class="w-full"></select>
          <p id="prof-tz-hint" class="text-[11px] text-slate-500 mt-1"></p>
          <button type="button" id="prof-tz-suggest" class="hidden mt-1 text-[11px] font-semibold text-violet-700 underline"></button>
        </div>
        <div class="sm:col-span-2 flex items-center justify-between gap-2 pt-2 border-t border-slate-100">
          <button type="button" onclick="closeSpecificModal('user-profile-modal'); triggerLogout();" class="px-4 py-2 bg-red-50 hover:bg-red-100 text-red-600 border border-red-200 font-semibold rounded-xl flex items-center gap-1.5">
            <span class="material-symbols-outlined text-sm">logout</span>
            <span>Sign Out</span>
          </button>
          <div class="flex gap-2">
            <button type="button" id="btn-cancel-profile" class="px-4 py-2 bg-slate-100 text-slate-700 font-semibold rounded-xl">Cancel</button>
            <button type="submit" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl shadow flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">save</span><span>Save Profile</span></button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: ADD STUDENT -->
  <div id="add-student-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col h-auto max-h-[90vh] modal-box">
      <div class="p-6 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-3.5">
          <div class="w-12 h-12 rounded-xl bg-red-50 border border-red-200 flex items-center justify-center text-red-600 shrink-0"><span class="material-symbols-outlined text-2xl">person_add</span></div>
          <div><h3 class="font-extrabold text-lg text-slate-900">Register New Member</h3><p class="text-xs text-slate-500 font-medium">Create a member profile and digital ID card</p></div>
        </div>
        <button id="close-add-student-modal" class="p-2 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>

      <form id="add-student-form" class="p-6 overflow-y-auto space-y-4 text-xs flex-1">
        <div class="bg-red-50/60 p-4 rounded-xl border border-red-200 space-y-1.5">
          <label class="font-extrabold text-red-900 block text-xs">Select <span data-term="branch">Branch</span> * (Mandatory)</label>
          <select id="new-student-branch" required class="w-full font-bold"><option value="">-- Choose Branch --</option></select>
        </div>

        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <label class="font-semibold text-slate-800 block text-xs">Member Profile Photo</label>
          <div class="flex items-center gap-4">
            <div class="w-16 h-16 rounded-full bg-white border border-slate-200 overflow-hidden shrink-0"><img id="photo-preview-img" src="assets/user.jpg" alt="Preview" class="w-full h-full object-cover" /></div>
            <div class="space-y-1.5 flex-1">
              <input type="file" id="new-student-photo-file" accept="image/png, image/jpeg, image/jpg" class="w-full text-xs" />
              <input type="url" id="new-student-photo-url" placeholder="https://domain.com/photo.jpg" class="w-full" />
            </div>
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div><label class="font-semibold text-slate-700 block mb-1">First Name *</label><input type="text" id="new-student-first-name" required class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Middle Name</label><input type="text" id="new-student-middle-name" class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Last Name *</label><input type="text" id="new-student-last-name" required class="w-full" /></div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
          <div><label class="font-semibold text-slate-700 block mb-1"><span data-term="level">Level</span> *</label><select id="new-student-belt" class="w-full font-bold"></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Gender</label><select id="new-student-gender" class="w-full font-bold"><option value="Male">Male</option><option value="Female">Female</option><option value="Other">Other</option></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Date of Birth</label><input type="date" id="new-student-dob" class="w-full" /></div>
          <div><label class="font-extrabold text-red-700 block mb-1"><span data-term="admission" data-term-tpl="{term} Date">Admission Date</span> *</label><input type="date" id="new-student-join-date" required value="<?= date('Y-m-d') ?>" class="w-full font-bold border-red-300" /></div>
        </div>

        <div class="p-3 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
          <label class="font-semibold text-slate-800 block text-[11px] uppercase">Residential Address</label>
          <input type="text" id="new-student-address" placeholder="Street Address" class="w-full" />
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
            <input type="text" id="new-student-city" placeholder="City" />
            <input type="text" id="new-student-state" placeholder="State" />
            <input type="text" id="new-student-pincode" placeholder="Pincode" />
          </div>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div class="p-3 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
            <label class="font-semibold text-slate-800 block text-[11px] uppercase">Primary Contact *</label>
            <input type="text" id="new-student-contact-name" placeholder="Contact Person Name" class="w-full" />
            <input type="text" id="new-student-contact-phone" required placeholder="Primary Phone *" class="w-full font-bold" />
            <input type="email" id="new-student-contact-email" required placeholder="Primary Email *" class="w-full font-bold" />
            <label class="flex items-start gap-2 text-[11px] text-slate-700"><input type="checkbox" id="new-student-consent-whatsapp" class="mt-0.5" /><span>Member agrees to WhatsApp messages about membership, payments and sessions</span></label>
            <label class="flex items-start gap-2 text-[11px] text-slate-700"><input type="checkbox" id="new-student-consent-marketing" class="mt-0.5" /><span>Member agrees to receive offers and promotions (WhatsApp and email)</span></label>
          </div>
          <div class="p-3 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
            <label class="font-semibold text-slate-800 block text-[11px] uppercase">Emergency Contact</label>
            <input type="text" id="new-student-emerg-name" placeholder="Emergency Name" class="w-full" />
            <input type="text" id="new-student-emerg-phone" placeholder="Emergency Phone" class="w-full" />
            <input type="text" id="new-student-emerg-rel" placeholder="Relation" class="w-full" />
          </div>
        </div>

        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <h4 class="font-semibold text-slate-900 uppercase text-[11px]">Referral &amp; Salesperson Attribution</h4>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div><label class="font-semibold text-slate-700 block mb-1">Referral Code</label><input type="text" id="new-student-referral-code" maxlength="50" placeholder="e.g. REF-101" class="w-full font-mono" /></div>
            <div><label class="font-semibold text-slate-700 block mb-1">Salesperson / Onboarded By</label><select id="new-student-salesperson" class="w-full"><option value="">— Select salesperson —</option></select></div>
            <div><label class="font-semibold text-slate-700 block mb-1">Referrer Name</label><input type="text" id="new-student-referrer-name" maxlength="150" placeholder="Who referred this member?" class="w-full" /></div>
            <div><label class="font-semibold text-slate-700 block mb-1">Referrer Phone</label><input type="tel" id="new-student-referrer-phone" maxlength="50" placeholder="Referrer mobile number" class="w-full font-mono" /></div>
          </div>
        </div>

        <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <h4 class="font-semibold text-slate-900 uppercase text-[11px]">Membership Plan & Fee Calculator</h4>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div><label class="font-semibold text-slate-700 block mb-1">Membership</label><select id="new-student-plan" class="w-full font-bold"><option value="0" data-plan="Monthly" data-months="1">No plans configured</option></select></div>
            <div><label class="font-semibold text-slate-700 block mb-1">Discount</label><input type="number" id="new-student-discount" value="0" min="0" class="w-full font-bold" /></div>
          </div>
          <div id="new-student-kit-row" class="flex items-center justify-between p-3 bg-white rounded-xl border border-slate-200">
            <label class="flex items-center gap-2 cursor-pointer font-bold text-slate-800 text-xs">
              <input type="checkbox" id="new-student-uniform-check" checked class="oxy-check" />
              <span>Joining Kit Fee</span>
            </label>
            <span id="calc-kit-label" class="font-extrabold text-slate-900 text-xs"></span>
          </div>
          <div class="p-3 bg-white rounded-xl border border-slate-200 text-xs space-y-1">
            <div class="flex justify-between text-slate-600"><span>Registration Fee</span> <strong id="calc-reg-display"></strong></div>
            <div class="flex justify-between text-slate-600"><span>Membership Plan</span> <strong id="calc-orig"></strong></div>
            <div class="flex justify-between text-slate-600" id="calc-uniform-row"><span>Joining Kit</span> <strong id="calc-kit"></strong></div>
            <div class="flex justify-between text-red-600"><span>Discount</span> <strong id="calc-disc"></strong></div>
            <div class="flex justify-between text-slate-900 font-extrabold text-sm border-t border-slate-100 pt-1"><span>Total Payable</span> <strong id="calc-final" class="text-red-600"></strong></div>
          </div>
        </div>

        <div class="p-4 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-3">
          <button type="button" onclick="document.getElementById('add-student-modal').classList.add('hidden')" class="px-5 py-2.5 bg-slate-200 text-slate-700 font-bold text-xs rounded-xl">Cancel</button>
          <button type="submit" class="px-6 py-2.5 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-full shadow flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">badge</span><span>Complete Enrollment</span></button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: RECORD PAYMENT -->
  <div id="record-payment-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-lg rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] modal-box">
      <div class="p-6 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-3.5">
          <div class="w-12 h-12 rounded-xl bg-emerald-50 border border-emerald-200 flex items-center justify-center text-emerald-600"><span class="material-symbols-outlined text-2xl">payments</span></div>
          <div><h3 class="font-extrabold text-lg text-slate-900">Record Fee Payment</h3><p class="text-xs text-slate-500">Issue Official Invoice & Post to Financial Ledger</p></div>
        </div>
        <button id="close-record-payment-modal" class="p-2 rounded-xl bg-slate-200/80 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="record-payment-form" class="p-6 overflow-y-auto space-y-4 text-xs flex-1">
        <div class="space-y-1.5 relative">
          <label class="font-semibold text-slate-700 block mb-1">Search & Select Member *</label>
          <input type="text" id="pay-student-search-input" placeholder="Search member name or ID..." class="w-full" />
          <input type="hidden" id="pay-student-selected-id" />
          <div id="pay-student-suggestions-dropdown" class="hidden absolute left-0 right-0 top-16 bg-white rounded-xl shadow-2xl border border-slate-200 py-2 z-50 max-h-56 overflow-y-auto text-xs space-y-1"></div>
          <select id="pay-student-select" required class="w-full font-bold mt-2"></select>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Fee Category *</label>
            <select id="pay-fee-type" class="w-full font-bold">
              <option value="tuition">Tuition Fee</option>
              <option value="admission" class="module-admissions-only">Admission Fee</option>
              <option value="membership_renewal">Membership Renewal (extends expiry)</option>
              <option value="exam" class="module-exams-only">Examination Fee</option>
              <option value="other">Other Income</option>
            </select>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Payment Method</label>
            <select id="pay-method" class="w-full font-bold">
              <option value="UPI / GPay">UPI / GPay / Paytm</option>
              <option value="Cash">Cash Receipt</option>
              <option value="Credit Card">Credit / Debit Card</option>
              <option value="Net Banking">Net Banking</option>
            </select>
          </div>
          <div><label class="font-semibold text-slate-700 block mb-1">Original Fee</label><input type="number" id="pay-orig-amount" min="0" step="0.01" placeholder="0.00" class="w-full font-bold" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Discount</label><input type="number" id="pay-discount-amount" value="0" min="0" class="w-full font-bold" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Coupon code <span class="font-normal text-slate-400">(optional, replaces the manual discount)</span></label><input type="text" id="pay-coupon-code" class="w-full font-mono uppercase" autocomplete="off" maxlength="40" /></div>
        </div>
        <div><label class="font-semibold text-slate-700 block mb-1">Transaction Reference (Optional)</label><input type="text" id="pay-txn-ref" placeholder="UTR / Cheque / Receipt Ref" class="w-full font-mono" /></div>
        <div class="p-3.5 bg-emerald-50 rounded-xl border border-emerald-200 flex justify-between items-center">
          <span class="font-bold text-emerald-900">Final Payment Amount:</span>
          <span id="pay-final-amount" class="text-lg font-extrabold text-emerald-700">—</span>
        </div>
        <div class="p-4 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-3">
          <button type="button" onclick="document.getElementById('record-payment-modal').classList.add('hidden')" class="px-5 py-2.5 bg-slate-200 text-slate-700 font-bold text-xs rounded-xl">Cancel</button>
          <button type="submit" class="px-6 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs rounded-lg shadow flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">receipt_long</span><span>Record & Generate Receipt</span></button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: PAYMENT RECEIPT -->
  <div id="payment-receipt-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-3xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[95vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-emerald-600 text-xl">receipt_long</span>
          <div><h3 class="font-semibold text-base text-slate-900">Payment Receipt</h3><p class="text-xs text-slate-500">Download, print or send this receipt to the member</p></div>
        </div>
        <button type="button" id="close-receipt-modal" aria-label="Close" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <div id="receipt-card-wrapper" class="p-5 overflow-y-auto min-h-0"></div>
      <div class="px-5 py-4 flex flex-wrap gap-2 border-t border-slate-100 text-xs font-medium shrink-0 [&>button]:flex-1 [&>button]:min-w-[120px]">
        <button id="btn-download-receipt-pdf" class="py-2.5 px-3 bg-slate-900 hover:bg-slate-800 text-white rounded-lg flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-sm">download</span><span>Download PDF</span></button>
        <button id="btn-print-receipt" class="py-2.5 px-3 bg-white hover:bg-slate-50 border border-slate-300 text-slate-800 rounded-lg flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-sm">print</span><span>Print</span></button>
        <button id="btn-send-whatsapp" class="py-2.5 px-3 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-sm">chat</span><span>WhatsApp</span></button>
        <button id="btn-send-email" class="py-2.5 px-3 bg-blue-600 hover:bg-blue-700 text-white rounded-lg flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-sm">mail</span><span>Email</span></button>
      </div>
    </div>
  </div>

  <!-- MODAL: PENDING ADMISSIONS REVIEW -->
  <div id="pending-admissions-modal" class="module-admissions-only hidden fixed inset-0 z-50 bg-slate-900/70 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-5xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col h-auto max-h-[90vh] md:h-[740px] modal-box">
      <div class="p-6 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-red-100 border border-red-200 flex items-center justify-center text-red-600"><span class="material-symbols-outlined text-2xl">how_to_reg</span></div>
          <div>
            <h3 class="font-extrabold text-lg text-slate-900 flex items-center gap-2">
              <span data-term="admission" data-term-tpl="Online Member {term}s">Online Member Admissions</span>
              <span id="adm-modal-count-badge" class="bg-red-600 text-white font-mono text-[10px] font-extrabold px-2 py-0.5 rounded-full">0 Pending</span>
            </h3>
            <p class="text-xs text-slate-500">Verification & Enrollment Approval Workflow</p>
          </div>
        </div>
        <button id="close-admissions-modal" class="p-2 rounded-xl bg-slate-200/80 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <div class="flex-1 flex flex-col md:flex-row overflow-hidden">
        <div class="w-full md:w-80 border-b md:border-b-0 md:border-r border-slate-200 bg-slate-50 flex flex-col shrink-0 max-h-60 md:max-h-none overflow-hidden">
          <div class="p-3 border-b border-slate-200 bg-slate-100 flex items-center justify-between text-xs font-bold text-slate-600">
            <span>Pending Applications</span>
            <button onclick="loadPendingAdmissions()" class="text-slate-500 hover:text-red-600"><span class="material-symbols-outlined text-base">refresh</span></button>
          </div>
          <div id="admissions-list-container" class="p-3 overflow-y-auto flex-1 space-y-2"></div>
        </div>
        <div class="flex-1 p-6 overflow-y-auto bg-white space-y-6" id="admission-detail-pane"></div>
      </div>
    </div>
  </div>

  <!-- MODAL: DOCUMENT PREVIEW -->
  <div id="doc-preview-modal" class="hidden fixed inset-0 z-50 bg-slate-900/80 backdrop-blur-md flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-4xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col h-[700px] max-h-[92vh] modal-box">
      <div class="p-4 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2"><span class="material-symbols-outlined text-red-600">description</span><span class="font-extrabold text-sm text-slate-900" id="doc-preview-title">Document Preview</span></div>
        <div class="flex items-center gap-2">
          <a id="doc-preview-download-btn" href="#" download="document" class="px-3 py-1.5 bg-red-600 text-white font-bold text-xs rounded-xl flex items-center gap-1"><span class="material-symbols-outlined text-sm">download</span><span>Download</span></a>
          <button id="close-doc-preview-modal" class="p-1.5 rounded-lg bg-slate-200/80 text-slate-700"><span class="material-symbols-outlined">close</span></button>
        </div>
      </div>
      <div class="flex-1 p-4 bg-slate-100 flex items-center justify-center overflow-auto" id="doc-preview-body"></div>
    </div>
  </div>

  <!-- MODAL: CSV IMPORT REVIEW -->
  <div id="csv-import-review-modal" class="hidden fixed inset-0 z-50 bg-slate-900/70 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-5xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col h-[720px] max-h-[92vh] modal-box">
      <div class="p-6 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-3">
          <div class="w-10 h-10 rounded-xl bg-blue-100 border border-blue-200 flex items-center justify-center text-blue-600"><span class="material-symbols-outlined text-2xl">table_view</span></div>
          <div><h3 class="font-extrabold text-lg text-slate-900">Bulk Member CSV Import Verification</h3><p class="text-xs text-slate-500">Validate records before committing to database</p></div>
        </div>
        <button id="close-csv-modal" class="p-2 rounded-xl bg-slate-200/80 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <div class="p-4 bg-slate-50 border-b border-slate-200 flex items-center gap-3 text-xs shrink-0 flex-wrap">
        <span class="px-3 py-1.5 rounded-xl bg-white border border-slate-200 font-bold">Total: <strong id="csv-total-count">0</strong></span>
        <span class="px-3 py-1.5 rounded-xl bg-emerald-50 border border-emerald-200 font-bold text-emerald-800">Valid: <strong id="csv-valid-count">0</strong></span>
        <span class="px-3 py-1.5 rounded-xl bg-red-50 border border-red-200 font-bold text-red-800">Errors: <strong id="csv-error-count">0</strong></span>
      </div>
      <div class="flex-1 p-6 overflow-y-auto">
        <div class="table-scroll-container border border-slate-200 rounded-2xl">
          <table class="w-full text-left text-xs">
            <thead class="bg-slate-100 text-slate-600 uppercase font-bold text-[10px]">
              <tr><th class="py-3 px-3">Status</th><th class="py-3 px-3">Full Name</th><th class="py-3 px-3" data-term="level">Level</th><th class="py-3 px-3">Phone</th><th class="py-3 px-3">Email</th><th class="py-3 px-3">Gender</th><th class="py-3 px-3">DOB</th><th class="py-3 px-3">Message</th></tr>
            </thead>
            <tbody id="csv-review-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
          </table>
        </div>
      </div>
      <div class="p-4 bg-slate-50 border-t border-slate-200 flex items-center justify-between shrink-0">
        <button id="btn-cancel-csv-import" class="px-5 py-2.5 bg-white text-slate-700 font-bold text-xs rounded-xl border border-slate-200">Cancel</button>
        <button id="btn-confirm-csv-import" class="px-6 py-2.5 bg-red-600 text-white font-extrabold text-xs rounded-xl shadow flex items-center gap-2"><span class="material-symbols-outlined text-base">cloud_upload</span><span id="btn-confirm-csv-label">Import Valid Members</span></button>
      </div>
    </div>
  </div>

  <!-- MODAL: SEND EMAIL -->
  <div id="send-email-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] modal-box">
      <div class="p-6 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-3.5">
          <div class="w-12 h-12 rounded-xl bg-blue-50 border border-blue-200 flex items-center justify-center text-blue-600"><span class="material-symbols-outlined text-2xl">forward_to_inbox</span></div>
          <div><h3 class="font-extrabold text-lg text-slate-900">Send Email Notification</h3><p class="text-xs text-slate-500">Dispatch email via configured SMTP profile</p></div>
        </div>
        <button onclick="closeSendEmailModal()" class="p-2 rounded-xl bg-slate-200/80 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="header-send-email-form" class="p-6 overflow-y-auto space-y-4 text-xs flex-1">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div><label class="font-bold text-slate-700 block mb-1">Recipient Member *</label><select id="send-email-student-select" class="w-full font-bold"></select></div>
          <div><label class="font-bold text-slate-700 block mb-1">Template / Category *</label><select id="send-email-category-select" class="w-full font-bold"></select></div>
          <div><label class="font-bold text-slate-700 block mb-1">Recipient Name *</label><input type="text" id="send-email-target-name" required class="w-full" /></div>
          <div><label class="font-bold text-slate-700 block mb-1">Recipient Email *</label><input type="email" id="send-email-target-email" required class="w-full font-mono" /></div>
        </div>
        <div><label class="font-bold text-slate-700 block mb-1">Subject *</label><input type="text" id="send-email-subject" required class="w-full font-bold" /></div>
        <div><label class="font-bold text-slate-700 block mb-1">Message *</label><textarea id="send-email-body" rows="5" required class="w-full"></textarea></div>
        <div class="p-4 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-3">
          <button type="button" onclick="closeSendEmailModal()" class="px-5 py-2.5 bg-slate-200 text-slate-700 font-bold text-xs rounded-xl">Cancel</button>
          <button type="submit" id="btn-dispatch-email-submit" class="px-6 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-extrabold text-xs rounded-xl shadow flex items-center gap-2"><span class="material-symbols-outlined text-sm">send</span><span id="btn-dispatch-email-label">Dispatch Email</span></button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: EMAIL PREVIEW -->
  <div id="email-preview-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div><h3 class="font-extrabold text-base text-slate-900">Email Preview</h3><p class="text-[11px] text-slate-500 font-mono" id="email-preview-subject-header"></p></div>
        <button onclick="closeEmailPreviewModal()" class="p-1.5 rounded-lg bg-slate-200/80 text-slate-700"><span class="material-symbols-outlined text-lg">close</span></button>
      </div>
      <div class="p-6 overflow-y-auto bg-slate-100 flex-1 flex justify-center" id="email-preview-container"></div>
      <div class="p-4 bg-white border-t border-slate-200 flex items-center justify-between text-xs shrink-0">
        <div class="text-slate-500 text-[11px]" id="email-preview-meta-info"></div>
        <button type="button" onclick="closeEmailPreviewModal()" class="px-5 py-2 bg-red-600 text-white font-bold rounded-xl">Close</button>
      </div>
    </div>
  </div>

  <!-- MODAL: HOLIDAY NOTICE -->
  <div id="holiday-notice-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-md rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-amber-600 text-xl">beach_access</span>
          <div><h3 class="font-semibold text-base text-slate-900">Send Holiday Notice</h3><p class="text-xs text-slate-500">Tell members about a closure by email and WhatsApp</p></div>
        </div>
        <button type="button" onclick="closeHolidayNoticeModal()" aria-label="Close" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="holiday-notice-form" class="p-5 overflow-y-auto space-y-3.5 text-xs">
        <div><label class="font-semibold text-slate-700 block mb-1">Holiday Title *</label><input type="text" id="holiday-name-input" required class="w-full" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Holiday Date *</label><input type="date" id="holiday-date-input" required class="w-full font-bold" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Notes</label><textarea id="holiday-notes-input" rows="2" class="w-full"></textarea></div>
        <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
          <button type="button" onclick="closeHolidayNoticeModal()" class="px-4 py-2 bg-slate-100 text-slate-700 font-bold rounded-xl">Cancel</button>
          <button type="submit" class="px-5 py-2 bg-amber-600 hover:bg-amber-700 text-white font-bold rounded-xl shadow">Dispatch Holiday Alert</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: STAFF SALARY INVOICE -->
  <div id="staff-invoice-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-md rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[92vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-xl">receipt_long</span>
          <div><h3 class="font-semibold text-base text-slate-900">Generate Salary Payslip</h3><p class="text-xs text-slate-500">Record a salary payment and create the payslip</p></div>
        </div>
        <button type="button" onclick="closeStaffInvoiceModal()" aria-label="Close" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="staff-invoice-form" class="p-5 overflow-y-auto space-y-3.5 text-xs">
        <input type="hidden" id="staff-invoice-user-id" />
        <div><label class="font-semibold text-slate-700 block mb-1">Staff Member</label><input type="text" id="staff-invoice-name" readonly class="w-full bg-slate-100 font-bold" /></div>
        <div><label class="font-semibold text-slate-700 block mb-1">Staff ID</label><input type="text" id="staff-invoice-id" readonly class="w-full bg-slate-100 font-mono font-bold text-blue-600" /></div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div><label class="font-semibold text-slate-700 block mb-1">Payroll Month *</label><input type="text" id="staff-invoice-month" required class="w-full" placeholder="e.g. December 2026" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Payment Date *</label><input type="date" id="staff-invoice-payment-date" required class="w-full" /></div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <div><label class="font-semibold text-slate-700 block mb-1">Base Salary *</label><input type="number" id="staff-invoice-amount" min="0" step="0.01" required class="w-full font-mono font-bold" oninput="updateStaffPayslipNet()" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Bonus / Incentive</label><input type="number" id="staff-invoice-bonus" min="0" step="0.01" value="0" class="w-full font-mono" oninput="updateStaffPayslipNet()" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Deductions</label><input type="number" id="staff-invoice-deductions" min="0" step="0.01" value="0" class="w-full font-mono" oninput="updateStaffPayslipNet()" /></div>
        </div>
        <div><label class="font-semibold text-slate-700 block mb-1">Payment Method</label><select id="staff-invoice-payment-method" class="w-full font-bold"><option value="Bank Direct Transfer">Bank Direct Transfer</option><option value="UPI / GPay">UPI / GPay / Paytm</option><option value="Cash">Cash</option><option value="Cheque">Cheque</option></select></div>
        <div class="p-3 bg-blue-50 rounded-xl border border-blue-200 flex items-center justify-between"><span class="font-bold text-blue-900">Net Pay</span><span id="staff-invoice-net" class="font-mono font-extrabold text-blue-700">₹0.00</span></div>
        <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
          <button type="button" onclick="closeStaffInvoiceModal()" class="px-4 py-2 bg-slate-100 text-slate-700 font-bold rounded-xl">Cancel</button>
          <button type="submit" class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white font-bold rounded-xl shadow">Generate Payslip &amp; Post Ledger</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: PAYSLIP PREVIEW -->
  <div id="payslip-preview-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-3xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[95vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-blue-600 text-xl">receipt_long</span>
          <div><h3 class="font-semibold text-base text-slate-900">Employee Payslip</h3><p class="text-xs text-slate-500">Download, print or email this payslip to the staff member</p></div>
        </div>
        <button type="button" onclick="closeSpecificModal('payslip-preview-modal')" aria-label="Close" class="p-1.5 rounded-lg bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <div id="payslip-card-wrapper" class="p-5 overflow-y-auto min-h-0"></div>
      <div class="px-5 py-4 flex flex-wrap gap-2 border-t border-slate-100 text-xs font-medium shrink-0 [&>button]:flex-1 [&>button]:min-w-[120px]">
        <button id="btn-download-payslip-pdf" class="py-2.5 px-3 bg-slate-900 hover:bg-slate-800 text-white rounded-lg flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-sm">download</span><span>Download PDF</span></button>
        <button id="btn-print-payslip" class="py-2.5 px-3 bg-white hover:bg-slate-50 border border-slate-300 text-slate-800 rounded-lg flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-sm">print</span><span>Print</span></button>
        <button id="btn-send-payslip-email" class="py-2.5 px-3 bg-blue-600 hover:bg-blue-700 text-white rounded-lg flex items-center justify-center gap-1.5"><span class="material-symbols-outlined text-sm">mail</span><span>Email Payslip</span></button>
      </div>
    </div>
  </div>

  <!-- MODAL: ADD STAFF ACCOUNT -->
  <div id="add-staff-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-2xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] modal-box">
      <div class="p-6 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-3.5">
          <div class="w-12 h-12 rounded-xl bg-blue-50 border border-blue-200 flex items-center justify-center text-blue-600"><span class="material-symbols-outlined text-2xl">person_add</span></div>
          <div><h3 class="font-extrabold text-lg text-slate-900">Create New Staff Account</h3><p class="text-xs text-slate-500">Register Staff & Branch Access Credentials</p></div>
        </div>
        <button onclick="closeAddStaffModal()" class="p-2 rounded-xl bg-slate-200/80 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="add-staff-form" class="p-6 overflow-y-auto space-y-4 text-xs flex-1">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div><label class="font-semibold text-slate-700 block mb-1">Full Name *</label><input type="text" id="new-staff-name" oninput="autoFillUsernameFromName(this, 'new-staff-username')" required class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Username *</label><input type="text" id="new-staff-username" oninput="this.dataset.manual='1'" required class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Email Address *</label><input type="email" id="new-staff-email" required class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Mobile Phone *</label><input type="text" id="new-staff-phone" required class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Password *</label><input type="password" id="new-staff-password" required placeholder="Minimum 6 characters" class="w-full" /></div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Operational Role *</label>
            <select id="new-staff-role" onchange="window.updateCreateUserRoleHints()" class="w-full font-bold">
              <option value="front_desk">Front Desk</option>
              <option value="branch_manager">Branch Manager</option>
              <option value="global_manager">Global Manager (Multi-Branch)</option>
              <option value="staff">Staff</option>
              <option value="member">Member</option>
            </select>
            <div id="new-staff-role-hint" class="mt-2 p-2.5 rounded-xl bg-slate-50 border border-slate-200 text-[11px] text-slate-600 leading-relaxed"></div>
          </div>
          <div><label class="font-semibold text-slate-700 block mb-1">Designation</label><input type="text" id="new-staff-designation" class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Department</label><input type="text" id="new-staff-department" class="w-full" /></div>
          <div><label class="font-semibold text-slate-700 block mb-1" data-term="branch">Branch</label><select id="new-staff-branch" class="w-full"></select></div>
          <div><label class="font-semibold text-slate-700 block mb-1">Joining Date</label><input type="date" id="new-staff-joining" class="w-full" /></div>
          <div class="sm:col-span-2"><label class="font-semibold text-slate-700 block mb-1">Monthly Salary</label><input type="number" id="new-staff-salary" min="0" step="0.01" placeholder="0.00" class="w-full font-bold" /></div>
        </div>
        <div class="p-4 bg-slate-50 border-t border-slate-200 flex items-center justify-end gap-3">
          <button type="button" onclick="closeAddStaffModal()" class="px-5 py-2.5 bg-slate-200 text-slate-700 font-bold text-xs rounded-xl">Cancel</button>
          <button type="submit" class="px-6 py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-extrabold text-xs rounded-xl shadow">Create Staff Account</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: STAFF MEMBER PROFILE -->
  <div id="staff-profile-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-4xl rounded-3xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col h-auto max-h-[90vh] md:h-[720px] modal-box">
      <div class="p-6 bg-slate-50 text-slate-900 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-4">
          <img id="sp-header-photo" src="assets/user.jpg" alt="Staff" class="w-14 h-14 rounded-full object-cover border-2 border-blue-500 shadow" />
          <div>
            <div class="flex items-center gap-2">
              <h3 class="font-extrabold text-lg text-slate-900" id="sp-header-name">Staff Name</h3>
              <span id="sp-header-role" class="role-badge role-global_manager">ROLE</span>
            </div>
            <div class="text-xs text-slate-600 font-mono flex items-center gap-2 mt-0.5">
              <span>Staff ID: <strong class="text-blue-600" id="sp-header-id">OxyFitSTF202601</strong></span>
              <span>•</span>
              <span>Tenure: <strong class="text-emerald-600" id="sp-header-tenure">0 Days</strong></span>
              <span>•</span>
              <span id="sp-header-status" class="status-badge status-active text-[9px]">Active</span>
            </div>
          </div>
        </div>
        <button id="close-sp-modal" class="p-2 rounded-xl bg-slate-200/80 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>

      <div class="flex border-b border-slate-200 bg-slate-100 text-xs font-bold px-6 gap-2 shrink-0 overflow-x-auto">
        <button data-sp-tab="overview" class="sp-tab-btn px-4 py-3 border-b-2 border-blue-600 text-blue-600 flex items-center gap-1.5 font-bold">Overview</button>
        <button data-sp-tab="salary" class="sp-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 flex items-center gap-1.5 font-bold">Salary Transactions</button>
        <button id="sp-tab-btn-payslips" data-sp-tab="payslips" class="sp-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 flex items-center gap-1.5 font-bold">Payslips</button>
        <button data-sp-tab="access" class="sp-tab-btn px-4 py-3 border-b-2 border-transparent text-slate-600 flex items-center gap-1.5 font-bold">Account & Access</button>
      </div>

      <div class="p-6 overflow-y-auto flex-1 text-xs space-y-6">
        <div id="sp-tab-content-overview" class="sp-tab-content hidden space-y-6">
          <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
              <span class="text-[10px] font-bold text-slate-400 uppercase block">Employment Details</span>
              <div class="space-y-1.5">
                <div><strong>Designation:</strong> <span id="sp-overview-designation"></span></div>
                <div><strong>Department:</strong> <span id="sp-overview-department"></span></div>
                <div><strong data-term="branch" data-term-tpl="{term}:">Branch:</strong> <span id="sp-overview-branch"></span></div>
                <div><strong>Joining Date:</strong> <span id="sp-overview-joining"></span></div>
                <div><strong>Tenure:</strong> <span id="sp-overview-tenure-full" class="font-bold text-emerald-700"></span></div>
              </div>
            </div>
            <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-2">
              <span class="text-[10px] font-bold text-slate-400 uppercase block">Contact Information</span>
              <div class="space-y-1.5">
                <div><strong>Username:</strong> <span id="sp-overview-username" class="font-mono"></span></div>
                <div><strong>Email:</strong> <span id="sp-overview-email"></span></div>
                <div><strong>Phone:</strong> <span id="sp-overview-phone"></span></div>
                <div><strong>Monthly Salary:</strong> <span id="sp-overview-salary" class="font-bold"></span></div>
              </div>
            </div>
          </div>
        </div>

        <div id="sp-tab-content-salary" class="sp-tab-content hidden space-y-4">
          <div class="flex items-center justify-between"><h4 class="font-extrabold text-sm text-slate-900">Salary Disbursement Ledger</h4><span class="text-xs font-bold text-emerald-700" id="sp-salary-total-paid"></span></div>
          <div class="border border-slate-200 rounded-xl overflow-x-auto table-scroll-container">
            <table class="w-full text-left text-xs">
              <thead class="bg-slate-100 text-slate-600 font-bold uppercase text-[10px] border-b border-slate-200"><tr><th class="py-2.5 px-4">Ref ID</th><th class="py-2.5 px-4">Month</th><th class="py-2.5 px-4">Paid</th><th class="py-2.5 px-4">Method</th><th class="py-2.5 px-4">Date</th><th class="py-2.5 px-4 text-right">Status</th></tr></thead>
              <tbody id="sp-salary-table-body" class="divide-y divide-slate-100 font-medium"></tbody>
            </table>
          </div>
        </div>

        <div id="sp-tab-content-payslips" class="sp-tab-content hidden space-y-4">
          <div class="flex items-center justify-between">
            <h4 class="font-extrabold text-sm text-slate-900">Computerized Payslips</h4>
            <button id="sp-btn-generate-payslip" onclick="openStaffInvoiceModal(window.currentStaffProfileId)" class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white font-bold text-xs rounded-xl shadow">Generate New Payslip</button>
          </div>
          <div id="sp-payslips-list-container" class="space-y-3"></div>
        </div>

        <div id="sp-tab-content-access" class="sp-tab-content hidden space-y-4">
          <div class="p-4 bg-slate-50 rounded-xl border border-slate-200 space-y-3">
            <h4 class="font-extrabold text-xs text-slate-900 uppercase">Account Control & Status</h4>
            <div class="flex items-center justify-between pt-2 border-t border-slate-200">
              <div><strong class="text-slate-900 block">Account Login Status</strong><p class="text-[11px] text-slate-500">Disabled staff cannot log in.</p></div>
              <button id="sp-btn-toggle-status" class="px-4 py-2 font-bold text-xs rounded-xl shadow"></button>
            </div>
            <div id="sp-admin-delete-container" class="pt-3 border-t border-slate-200 hidden">
              <div class="flex items-center justify-between">
                <div><strong class="text-red-700 block">Delete Staff Account</strong><p class="text-[11px] text-slate-500">Permanently delete staff record.</p></div>
                <button id="sp-btn-delete-staff" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-bold text-xs rounded-xl shadow">Delete Staff</button>
              </div>
            </div>
          </div>
        </div>
      </div>
      <div id="sp-actions-footer" class="oxy-profile-actions p-4 bg-slate-50 border-t border-slate-200 shrink-0"></div>
    </div>
  </div>

  <!-- MODAL: RAISE SUPPORT TICKET (SEARCHABLE CANDIDATE / STAFF PICKER REQUIRED) -->
  <div id="support-ticket-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-lg rounded-xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-xl">support_agent</span>
          <div>
            <h3 class="font-semibold text-base text-slate-900">Raise Support Ticket</h3>
            <p class="text-xs text-slate-500">Select a valid student/candidate or staff member to attach ticket</p>
          </div>
        </div>
        <button type="button" onclick="closeSpecificModal('support-ticket-modal')" class="p-1.5 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="support-ticket-create-form" class="p-5 overflow-y-auto space-y-3.5 text-xs">
        <input type="hidden" id="tkt-scope-hidden" value="ops" />
        <div class="space-y-1.5">
          <label class="font-semibold text-slate-700 block">Search &amp; Select Candidate / Staff Member *</label>
          <input type="text" id="tkt-person-search" oninput="filterSupportTicketPersonOptions()" placeholder="Type name, member ID, or staff username..." class="w-full" />
          <select id="tkt-person-select" required size="4" class="w-full font-medium"></select>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Category *</label>
            <select id="tkt-category" class="w-full font-medium">
              <option value="general">General</option>
              <option value="fees">Fees &amp; Billing</option>
              <option value="membership">Membership / Status</option>
              <option value="attendance">Attendance</option>
              <option value="technical">Technical</option>
            </select>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Priority</label>
            <select id="tkt-priority" class="w-full font-medium">
              <option value="low">Low</option>
              <option value="normal" selected>Normal</option>
              <option value="high">High</option>
              <option value="urgent">Urgent</option>
            </select>
          </div>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Subject *</label>
          <input type="text" id="tkt-subject" required placeholder="Brief summary of the request" class="w-full" />
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Details *</label>
          <textarea id="tkt-description" rows="3" required placeholder="Enter full query details..." class="w-full"></textarea>
        </div>
        <input type="hidden" id="tkt-form-token" value="" />
        <div class="hidden" aria-hidden="true"><input type="text" id="tkt-hp" name="website" tabindex="-1" autocomplete="off" /></div>
        <p class="hidden" id="tkt-form-token-error" role="alert"></p>
        <div class="flex justify-end gap-2 pt-2 border-t border-slate-100">
          <button type="button" onclick="closeSpecificModal('support-ticket-modal')" class="px-4 py-2 bg-slate-100 text-slate-700 font-medium rounded-xl">Cancel</button>
          <button type="submit" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl shadow">Submit Ticket</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: QUICK BUG REPORT (2-STEP WIZARD) -->
  <div id="bug-report-wizard" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-lg rounded-xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] modal-box">
      <div class="p-5 bg-red-50/60 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-xl">bug_report</span>
          <div>
            <h3 class="font-semibold text-base text-slate-900">Report a Bug</h3>
            <p class="text-xs text-slate-500">Quickly share a bug, glitch, or error — 2 quick steps</p>
          </div>
        </div>
        <button type="button" onclick="closeSpecificModal('bug-report-wizard')" class="p-1.5 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>

      <form id="bug-report-wizard-form" class="overflow-y-auto text-xs" onsubmit="return false;">
        <!-- WIZARD STEP 1: WHAT'S WRONG -->
        <div id="bug-wizard-step-1" class="p-5 space-y-3.5">
          <span class="inline-block px-2.5 py-1 bg-red-100 text-red-700 text-[11px] font-semibold rounded-xl">Step 1 of 2 — What's wrong</span>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label class="font-semibold text-slate-700 block mb-1">Bug Type *</label>
              <select id="bug-type" class="w-full font-medium">
                <option value="Bug">Bug</option>
                <option value="UI/UX Glitch">UI / UX Glitch</option>
                <option value="Error">Error / Crash</option>
                <option value="Other Issue">Other Issue</option>
              </select>
            </div>
            <div>
              <label class="font-semibold text-slate-700 block mb-1">Priority</label>
              <select id="bug-priority" class="w-full font-medium">
                <option value="low">Low</option>
                <option value="normal" selected>Normal</option>
                <option value="high">High</option>
                <option value="urgent">Urgent</option>
              </select>
            </div>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Where / What happened *</label>
            <input type="text" id="bug-subject" required placeholder="Short summary, e.g. 'Fees table misaligns on mobile'" class="w-full" />
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Details *</label>
            <textarea id="bug-description" rows="3" required placeholder="What did you expect vs. what happened?" class="w-full"></textarea>
          </div>
          <div class="flex justify-end pt-2 border-t border-slate-100">
            <button type="button" onclick="goToBugStep(2)" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Continue &rarr;</button>
          </div>
        </div>

        <!-- WIZARD STEP 2: SCREENSHOT + CONFIRM -->
        <div id="bug-wizard-step-2" class="hidden p-5 space-y-3.5">
          <span class="inline-block px-2.5 py-1 bg-red-100 text-red-700 text-[11px] font-semibold rounded-xl">Step 2 of 2 — Screenshot (optional)</span>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Attach Screenshot</label>
            <div class="flex flex-col sm:flex-row gap-2">
              <input type="file" id="bug-screenshot-file" accept="image/jpeg,image/png,image/webp" class="flex-1 text-xs" onchange="onBugScreenshotFile(this)" />
            </div>
            <div class="mt-2">
              <label class="font-medium text-slate-600 block mb-1">…or paste a screenshot URL</label>
              <input type="url" id="bug-screenshot-url" placeholder="https://…/screenshot.png" class="w-full" oninput="onBugScreenshotUrl(this)" />
            </div>
            <div id="bug-screenshot-preview" class="hidden mt-2">
              <img id="bug-screenshot-img" src="" alt="Bug report screenshot preview — open full-size viewer" role="button" tabindex="0" onclick="viewDraftBugScreenshot()" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();viewDraftBugScreenshot()}" class="max-h-40 rounded-lg border border-slate-200 shadow-sm object-contain bg-slate-50 cursor-zoom-in" />
              <button type="button" onclick="clearBugScreenshot()" class="mt-1.5 px-2.5 py-1 bg-slate-100 text-slate-600 rounded-xl font-medium text-[11px] hover:bg-slate-200">Remove</button>
            </div>
          </div>
          <div class="flex items-center justify-between pt-2 border-t border-slate-100">
            <button type="button" onclick="goToBugStep(1)" class="px-4 py-2 bg-slate-100 text-slate-700 font-medium rounded-xl">&larr; Back</button>
            <button type="button" id="bug-submit-btn" onclick="submitBugReport()" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl">Submit Bug Report</button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: BUG TICKET SCREENSHOT VIEWER -->
  <div id="ticket-screenshot-modal" class="hidden fixed inset-0 z-50 bg-slate-900/70 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-3xl rounded-xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh]">
      <div class="p-4 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-indigo-600">image</span>
          <div>
            <h3 class="font-semibold text-sm text-slate-900">Screenshot</h3>
            <p class="text-xs text-slate-500" id="ticket-screenshot-title">Ticket attached screenshot</p>
          </div>
        </div>
        <button type="button" onclick="closeSpecificModal('ticket-screenshot-modal')" aria-label="Close screenshot viewer" class="p-1.5 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined" aria-hidden="true">close</span></button>
      </div>
      <div class="overflow-auto bg-slate-50 p-4">
        <img id="ticket-screenshot-img" src="" alt="Ticket screenshot" class="max-w-full max-h-[70vh] rounded-xl border border-slate-200 shadow-sm object-contain bg-white" />
      </div>
    </div>
  </div>

  <!-- MODAL: TRAINING SCHEDULE EDITOR (ADMIN / MANAGER / BRANCH MANAGER / ROOT) -->
  <div id="schedule-editor-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-lg rounded-xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col max-h-[90vh] modal-box">
      <div class="p-5 bg-slate-50 flex items-center justify-between border-b border-slate-200 shrink-0">
        <div class="flex items-center gap-2.5">
          <span class="material-symbols-outlined text-red-600 text-xl">calendar_month</span>
          <div>
            <h3 class="font-semibold text-base text-slate-900" id="sched-modal-title">Edit Training Schedule</h3>
            <p class="text-xs text-slate-500">Configure training days, start/end timings, and program focus</p>
          </div>
        </div>
        <button type="button" onclick="closeSpecificModal('schedule-editor-modal')" class="p-1.5 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <form id="schedule-editor-form" class="p-5 overflow-y-auto space-y-3.5 text-xs">
        <input type="hidden" id="sched-id" />
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Day of Week *</label>
            <select id="sched-day" required class="w-full font-medium">
              <option value="Monday">Monday</option>
              <option value="Tuesday">Tuesday</option>
              <option value="Wednesday">Wednesday</option>
              <option value="Thursday">Thursday</option>
              <option value="Friday">Friday</option>
              <option value="Saturday">Saturday</option>
              <option value="Sunday">Sunday</option>
            </select>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Branch Scope</label>
            <select id="sched-branch" class="w-full font-medium"><option value="all">All Branches</option></select>
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Start Time *</label>
            <input type="time" id="sched-start" required value="17:30" class="w-full font-mono" />
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">End Time *</label>
            <input type="time" id="sched-end" required value="19:00" class="w-full font-mono" />
          </div>
        </div>
        <div>
          <label class="font-semibold text-slate-700 block mb-1">Session Title *</label>
          <input type="text" id="sched-title" required placeholder="e.g. Kata Training" class="w-full" />
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Program / Focus</label>
            <input type="text" id="sched-focus" placeholder="e.g. Strength &amp; Conditioning" class="w-full" />
          </div>
          <div>
            <label class="font-semibold text-slate-700 block mb-1">Instructor</label>
            <input type="text" id="sched-instructor" placeholder="e.g. Chief Sensei" class="w-full" />
          </div>
        </div>
        <div class="flex items-center justify-between pt-2 border-t border-slate-100">
          <label class="flex items-center gap-2 font-semibold text-slate-700"><input type="checkbox" id="sched-active" checked /><span>Session Active</span></label>
          <div class="flex gap-2">
            <button type="button" onclick="closeSpecificModal('schedule-editor-modal')" class="px-4 py-2 bg-slate-100 text-slate-700 font-medium rounded-xl">Cancel</button>
            <button type="submit" class="px-5 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-xl shadow">Save Schedule</button>
          </div>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL: DIGITAL ID CARD QUICK VIEW -->
  <div id="idcard-preview-modal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 modal-backdrop-container" data-dismissible="true" role="dialog" aria-modal="true">
    <div class="bg-white w-full max-w-md rounded-xl shadow-2xl border border-slate-200 overflow-hidden flex flex-col modal-box">
      <div class="p-4 bg-slate-50 flex items-center justify-between border-b border-slate-200">
        <div class="flex items-center gap-2">
          <span class="material-symbols-outlined text-red-600 text-xl">badge</span>
          <h3 class="font-semibold text-sm text-slate-900">Digital ID Card Preview</h3>
        </div>
        <button type="button" onclick="closeSpecificModal('idcard-preview-modal')" class="p-1.5 rounded-xl bg-slate-200/80 hover:bg-slate-300 text-slate-700"><span class="material-symbols-outlined">close</span></button>
      </div>
      <div id="idcard-preview-mount" class="p-5 flex justify-center bg-slate-50"></div>
    </div>
  </div>

  <!-- FLOATING UPDATE SNACKBAR WITH DYNAMIC CHANGELOG DROPDOWN -->
  <div id="update-notification-snackbar" class="hidden fixed bottom-6 right-6 z-[1300] max-w-md w-[calc(100%-2rem)] bg-slate-900 text-white rounded-xl p-4 shadow-2xl border border-slate-700 space-y-3">
    <div class="flex items-start gap-3">
      <div class="w-9 h-9 rounded-xl bg-red-600/20 border border-red-500/30 flex items-center justify-center text-red-400 shrink-0"><span class="material-symbols-outlined text-lg">system_update</span></div>
      <div class="flex-1 min-w-0 space-y-1">
        <div class="flex items-center justify-between gap-2">
          <div class="flex items-center gap-2 min-w-0">
            <h4 class="font-semibold text-sm text-white truncate">New Update Published</h4>
            <span id="update-snackbar-version" class="px-1.5 py-0.5 text-[10px] font-mono bg-emerald-600/25 text-emerald-300 border border-emerald-500/40 rounded-xl shrink-0"></span>
          </div>
          <button type="button" onclick="dismissUpdateSnackbar()" class="text-slate-400 hover:text-white p-1 shrink-0"><span class="material-symbols-outlined text-sm">close</span></button>
        </div>
        <p id="update-snackbar-title" class="text-xs text-slate-300"></p>
      </div>
    </div>

    <div class="border-t border-slate-800 pt-2">
      <button type="button" id="update-snackbar-toggle-btn" onclick="toggleUpdateChangelogDropdown()" class="w-full flex items-center justify-between text-xs text-indigo-300 hover:text-indigo-200 font-medium py-1">
        <span class="flex items-center gap-1.5"><span class="material-symbols-outlined text-sm">list_alt</span><span id="update-snackbar-toggle-label">What's new</span></span>
        <span id="update-snackbar-chevron" class="material-symbols-outlined text-sm transition-transform">expand_more</span>
      </button>
      <div id="update-snackbar-dropdown" class="hidden mt-1.5 p-2.5 bg-slate-800/80 border border-slate-700 rounded-xl max-h-40 overflow-y-auto">
        <ul id="update-snackbar-points" class="list-disc pl-4 space-y-1 text-[11px] text-slate-200"></ul>
      </div>
    </div>

    <div class="flex items-center justify-end gap-2 pt-1 border-t border-slate-800">
      <button type="button" onclick="dismissUpdateSnackbar()" class="px-3.5 py-1.5 bg-slate-800 text-slate-300 font-medium text-xs rounded-xl">Later</button>
      <button type="button" onclick="window.location.reload()" class="px-4 py-1.5 bg-red-600 hover:bg-red-700 text-white font-semibold text-xs rounded-xl">Refresh Now</button>
    </div>
  </div>
  <?php endif; // $serverAuthUser (authenticated modals + loading pill) ?>

  <script>
    // Server-rendered authentication state. The dashboard DOM only exists when this is true.
    window.OXYFIT_SERVER_AUTHENTICATED = <?= $serverAuthUser ? 'true' : 'false' ?>;
    window.OXYFIT_SERVER_USER_ID = <?= $serverAuthUser ? json_encode((string)($serverAuthUser['id'] ?? ''), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) : 'null' ?>;
  </script>
  <script src="app.js?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>"></script>
  <script src="assets/enterprise.js?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>"></script>
  <script src="assets/enterprise-modules.js?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>"></script>
  <script src="assets/enterprise-operations.js?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>"></script>
  <script src="assets/notifications-centre.js?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>"></script>
  <script src="assets/app-shell.js?v=<?= htmlspecialchars(APP_VERSION . '_' . SERVER_BUILD_ID) ?>"></script>
</body>
</html>
