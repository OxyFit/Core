/*
 * OxyFit Enterprise Workspace (classic script, loaded after app.js)
 * Covers: login system-info / live clock / geo consent prompt, geo-aware API wrapper,
 * role dashboards, CRM (ownership/handover, follow-ups, calendar, teams, automation,
 * reports, setup), PT confirmation workflow + PT finance, payroll & payslips,
 * customer invoices, geolocation administration, custom roles & RBAC and audit explorer.
 *
 * No module imports: relies on the global helpers provided by app.js.
 */
(function () {
  'use strict';

  /* =====================================================================
   * Core state & small utilities
   * ===================================================================== */
  var ENT = {
    ready: false,
    booted: false,
    currentSection: 'dashboard',
    renderSeq: 0,
    lastError: null,
    filters: {},
    selected: {
      leadId: null,
      sessionId: null,
      invoiceId: null,
      ptInvoiceId: null,
      settlementId: null,
      periodId: null,
      handoverLeadId: null
    },
    login: {
      sysInfoLoaded: false,
      sysInfoPromise: null,
      clockTimer: null,
      serverOffsetMs: 0,
      lastOffsetLabel: ''
    },
    cache: {
      users: null,
      assignments: null,
      branches: null
    }
  };

  window.OXYFIT_ENTERPRISE = ENT;

  function esc(v) {
    if (typeof escHtml === 'function') {
      try { return escHtml(v === null || v === undefined ? '' : String(v)); } catch (e) {}
    }
    return String(v === null || v === undefined ? '' : v)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }

  function n(v, fallback) {
    var x = Number(v);
    return isFinite(x) ? x : (fallback || 0);
  }

  function fmtNumber(v, decimals) {
    try {
      return new Intl.NumberFormat(undefined, {
        minimumFractionDigits: decimals === undefined ? 0 : decimals,
        maximumFractionDigits: decimals === undefined ? 2 : decimals
      }).format(n(v, 0));
    } catch (e) { return String(v === null || v === undefined ? '' : v); }
  }

  function fmtMoney(v, currency) {
    var cur = String(currency || 'INR').toUpperCase();
    try {
      return new Intl.NumberFormat(undefined, { style: 'currency', currency: cur, maximumFractionDigits: 2 }).format(n(v, 0));
    } catch (e) {
      return cur + ' ' + fmtNumber(v, 2);
    }
  }

  function fmtDate(v, withTime) {
    if (!v) return '—';
    var d = new Date(v);
    if (isNaN(d.getTime())) return esc(v);
    try {
      return d.toLocaleString(undefined, withTime === false
        ? { year: 'numeric', month: 'short', day: '2-digit' }
        : { year: 'numeric', month: 'short', day: '2-digit', hour: '2-digit', minute: '2-digit' });
    } catch (e) { return d.toLocaleString(); }
  }

  function fmtDateInput(v) {
    if (!v) return '';
    var d = new Date(v);
    if (isNaN(d.getTime())) return String(v).slice(0, 10);
    var mm = String(d.getMonth() + 1).padStart(2, '0');
    var dd = String(d.getDate()).padStart(2, '0');
    return d.getFullYear() + '-' + mm + '-' + dd;
  }

  function fmtDateTimeLocal(v) {
    if (!v) return '';
    var d = new Date(v);
    if (isNaN(d.getTime())) return '';
    var hh = String(d.getHours()).padStart(2, '0');
    var mi = String(d.getMinutes()).padStart(2, '0');
    return fmtDateInput(d) + 'T' + hh + ':' + mi;
  }

  function todayStr() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }

  function monthStr() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
  }

  function shiftDays(days) {
    var d = new Date();
    d.setDate(d.getDate() + days);
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }

  function fmtBytes(b) {
    var x = n(b, 0);
    if (x < 1024) return x + ' B';
    if (x < 1024 * 1024) return (x / 1024).toFixed(1) + ' KB';
    return (x / (1024 * 1024)).toFixed(2) + ' MB';
  }

  function prettyLabel(v) {
    return String(v === null || v === undefined ? '' : v)
      .replace(/_/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
  }

  function shortId(v) {
    var s = String(v || '');
    if (s.length <= 12) return s;
    return s.slice(0, 8) + '…';
  }

  function htmlToTextSafe(s) {
    return esc(s === null || s === undefined ? '' : s);
  }

  function notify(msg, type) {
    var t = type === 'error' || type === 'success' || type === 'info' || type === 'warning' ? type : 'success';
    if (typeof showToast === 'function') {
      try { showToast(String(msg || ''), t); return; } catch (e) {}
    }
    try { if (t === 'error') console.error(msg); else console.log(msg); } catch (e) {}
  }

  function confirmAction(message, title) {
    if (typeof window.showCustomConfirm === 'function') {
      try {
        return window.showCustomConfirm({ title: title || 'Please confirm', message: message, type: 'confirm', confirmText: 'Continue', cancelText: 'Cancel' })
          .then(function (r) { return !!r; });
      } catch (e) {}
    }
    return Promise.resolve(window.confirm(message));
  }

  /* =====================================================================
   * Role / permission helpers
   * ===================================================================== */
  function rawRole() {
    try {
      var u = (typeof appState !== 'undefined' && appState && appState.currentUser) ? appState.currentUser : null;
      if (u && u.role) return String(u.role).toLowerCase().trim();
      if (typeof appState !== 'undefined' && appState && appState.userRole) return String(appState.userRole).toLowerCase().trim();
    } catch (e) {}
    return '';
  }

  function normRole() {
    var r = rawRole();
    if (typeof normalizeRoleKey === 'function') { try { return normalizeRoleKey(r); } catch (e) {} }
    return r;
  }

  function isRootUserJs() {
    if (typeof isSuperAdminRole === 'function') { try { return !!isSuperAdminRole(rawRole() || (typeof appState !== 'undefined' ? appState.userRole : '')); } catch (e) {} }
    return rawRole() === 'root';
  }

  function isAdminUserJs() {
    if (typeof isTenantAdminRole === 'function') { try { return !!isTenantAdminRole(rawRole() || (typeof appState !== 'undefined' ? appState.userRole : '')); } catch (e) {} }
    return normRole() === 'admin';
  }

  function isMemberJs() {
    if (typeof isMemberPortalRole === 'function') { try { return !!isMemberPortalRole(rawRole() || (typeof appState !== 'undefined' ? appState.userRole : '')); } catch (e) {} }
    return normRole() === 'member';
  }

  function isManagerJs() {
    if (isRootUserJs() || isAdminUserJs()) return true;
    return ['global_manager', 'branch_manager'].indexOf(normRole()) !== -1;
  }

  function currentUser() {
    try { return (typeof appState !== 'undefined' && appState && appState.currentUser) ? appState.currentUser : {}; } catch (e) { return {}; }
  }

  function hasModulePerm(module, action) {
    if (typeof canUserAccessModule === 'function') {
      try { return !!canUserAccessModule(module, action || 'view'); } catch (e) {}
    }
    return false;
  }

  var PERM_ALIASES = {
    customer_invoices: ['financials'],
    crm_teams: ['enquiries'],
    crm_handover: ['enquiries'],
    crm_automation: ['enquiries'],
    crm_reports: ['enquiries'],
    enterprise_audit: ['audit_logs']
  };

  function entCan(module, action) {
    var act = action || 'view';
    if (isRootUserJs() || isAdminUserJs()) return true;
    if (hasModulePerm(module, act)) return true;
    var aliases = PERM_ALIASES[module] || [];
    for (var i = 0; i < aliases.length; i++) {
      if (hasModulePerm(aliases[i], act)) return true;
    }
    // Managerial defaults for modules whose backend grants blanket manager access.
    if (isManagerJs()) {
      if (module === 'pt' || module === 'enquiries') return true;
      if (module === 'geolocation') return true;
      if (module === 'customer_invoices' && act !== 'create' && act !== 'edit') return true;
      if (module === 'crm_handover' && ['view', 'create', 'approve'].indexOf(act) !== -1) return true;
      if ((module === 'crm_reports' || module === 'crm_teams' || module === 'crm_automation') && act === 'view') return true;
      if (module === 'payroll' || module === 'payslips') return true;
    }
    return false;
  }

  function accessKey() {
    var u = currentUser();
    return String(u.id || '') + '|' + rawRole();
  }

  // Server-evaluated section access; false entries hide sections the backend would refuse.
  function serverAccess(key) {
    var a = ENT.access;
    if (!a || a.key !== accessKey() || !a.map || !Object.prototype.hasOwnProperty.call(a.map, key)) return null;
    return !!a.map[key];
  }

  function loadServerAccess() {
    var key = accessKey();
    if (!currentUser().id) return Promise.resolve();
    if (ENT.access && ENT.access.key === key && (ENT.access.map || ENT.access.pending)) return ENT.access.pending || Promise.resolve();
    var pending = entApi('/enterprise/access').then(function (res) {
      if (accessKey() !== key) return;
      ENT.access = { key: key, map: (res && res.access) || {} };
      if (document.getElementById('oxy-ent-sidebar')) renderNav();
    }).catch(function () {
      if (ENT.access && ENT.access.key === key) ENT.access = null;
    });
    ENT.access = { key: key, map: null, pending: pending };
    return pending;
  }

  function sectionAllowed(sec) {
    if (typeof sec.allowed === 'function') {
      try { if (!sec.allowed()) return false; } catch (e) { return false; }
    }
    return serverAccess(sec.key) !== false;
  }

  /* =====================================================================
   * Login page: public system info, live bottom-right clock, geo consent
   * ===================================================================== */
  function loginShellPresent() {
    return !!document.getElementById('login-form') || !!document.getElementById('login-live-clock');
  }

  function isLoginVisible() {
    if (typeof hasServerDashboardShell === 'function' && hasServerDashboardShell()) {
      // Authenticated shell is rendered; the login overlay is hidden. Only run login
      // extras when the login form is actually displayed.
      var overlay = document.getElementById('login-screen') || document.getElementById('login-container');
      if (overlay) {
        try {
          var st = window.getComputedStyle(overlay);
          if (st.display === 'none' || st.visibility === 'hidden') return false;
        } catch (e) {}
      }
      var form = document.getElementById('login-form');
      if (form) {
        try {
          var rect = form.getBoundingClientRect();
          if (rect.width === 0 && rect.height === 0) return false;
        } catch (e) {}
      }
    }
    return loginShellPresent();
  }

  function loadLoginSystemInfo() {
    if (ENT.login.sysInfoLoaded || ENT.login.sysInfoPromise) return ENT.login.sysInfoPromise || Promise.resolve();
    if (!loginShellPresent()) return Promise.resolve();
    ENT.login.sysInfoPromise = (function () {
      var sentAt = Date.now();
      var ctrl = null;
      var timeoutId = null;
      try {
        if (typeof AbortController === 'function') {
          ctrl = new AbortController();
          timeoutId = setTimeout(function () { try { ctrl.abort(); } catch (e) {} }, 6000);
        }
      } catch (e) {}
      var url = typeof getApiUrl === 'function' ? getApiUrl('/api/public/system-info') : '/api/public/system-info';
      return fetch(url, { method: 'GET', credentials: 'same-origin', cache: 'no-store', signal: ctrl ? ctrl.signal : undefined })
        .then(function (res) {
          if (timeoutId) clearTimeout(timeoutId);
          if (!res.ok) throw new Error('HTTP ' + res.status);
          return res.json();
        })
        .then(function (data) {
          ENT.login.sysInfoLoaded = true;
          var serverMs = data && Number(data.serverTimestampMs || (data.serverTimestampUnix * 1000));
          if (serverMs) {
            // Anchor the clock to the server: offset corrected by half the round-trip time.
            var receivedAt = Date.now();
            ENT.login.serverOffsetMs = serverMs + (receivedAt - sentAt) / 2 - receivedAt;
            updateLiveClock();
          }
        })
        .catch(function () {
          if (timeoutId) clearTimeout(timeoutId);
          ENT.login.sysInfoLoaded = false;
          ENT.login.sysInfoPromise = null;
        });
    })();
    return ENT.login.sysInfoPromise;
  }

  function formatUtcStamp(date) {
    var p = function (v) { return String(v).padStart(2, '0'); };
    return 'UTC ' + date.getUTCFullYear() + '-' + p(date.getUTCMonth() + 1) + '-' + p(date.getUTCDate()) +
      ' ' + p(date.getUTCHours()) + ':' + p(date.getUTCMinutes()) + ':' + p(date.getUTCSeconds());
  }

  function updateLiveClock() {
    var tEl = document.getElementById('login-live-clock-time');
    if (!tEl) return;
    tEl.textContent = formatUtcStamp(new Date(Date.now() + (ENT.login.serverOffsetMs || 0)));
  }

  function startLiveClock() {
    if (!document.getElementById('login-live-clock')) return;
    updateLiveClock();
    if (ENT.login.clockTimer) clearInterval(ENT.login.clockTimer);
    ENT.login.clockTimer = setInterval(updateLiveClock, 1000);
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible') {
        updateLiveClock();
        if (loginShellPresent() && !ENT.login.sysInfoLoaded) loadLoginSystemInfo();
      }
    });
  }

  function wireLoginGeoConsent() {
    if (document.documentElement.dataset.oxyEntLoginGeoWired === '1') return;
    document.documentElement.dataset.oxyEntLoginGeoWired = '1';
    document.addEventListener('click', function (ev) {
      var btn = ev.target && ev.target.closest ? ev.target.closest('#btn-login-geo-consent') : null;
      if (!btn) return;
      ev.preventDefault();
      if (typeof window.oxyfitAcceptLoginGeoConsent === 'function') {
        btn.disabled = true;
        var txt = btn.querySelector('span:last-child');
        if (txt) txt.textContent = 'Allowing location…';
        Promise.resolve(window.oxyfitAcceptLoginGeoConsent()).catch(function () {}).then(function () {
          btn.disabled = false;
          if (txt) txt.textContent = 'Allow location & continue sign in';
        });
      } else {
        notify('Location consent is not available right now. Reload the page and try again.', 'error');
      }
    });
  }

  function initLoginEnhancements() {
    if (!loginShellPresent()) return;
    wireLoginGeoConsent();
    startLiveClock();
    loadLoginSystemInfo();
  }

  /* =====================================================================
   * Geo-aware API wrapper + downloads
   * ===================================================================== */
  function makeApiError(message, status, data) {
    var err = new Error(message || 'Request failed');
    err.status = status || 0;
    err.data = data || null;
    return err;
  }

  function isGeoError(data) {
    if (!data || typeof data !== 'object') return false;
    if (data.geoRequired === true) return true;
    var code = String(data.code || '');
    return code.indexOf('geo_') === 0;
  }

  function shouldRetryGeo(data) {
    var code = String((data && data.code) || '');
    if (code === 'geo_out_of_range' || code === 'geo_outside_radius' || code === 'geo_invalid') return false;
    if (code.indexOf('out_of_range') !== -1 || code.indexOf('outside') !== -1) return false;
    return true;
  }

  function askGeoConsent() {
    if (typeof window.showCustomConfirm === 'function') {
      return window.showCustomConfirm({
        title: 'Location processing consent',
        message: 'Your account is designated for geofenced sales access. OxyFit uses your browser location only at sign-in and for sensitive sales actions to confirm you are inside your authorised location radius. Continue and allow location?',
        type: 'confirm',
        confirmText: 'I consent & continue',
        cancelText: 'Cancel'
      }).then(function (r) { return !!r; });
    }
    return Promise.resolve(window.confirm('Allow location access for geofenced sales operations?'));
  }

  function acquireGeoPayload() {
    if (typeof oxyfitGeoAcquireOnce === 'function') {
      try { return Promise.resolve(oxyfitGeoAcquireOnce()); } catch (e) { return Promise.reject(e); }
    }
    return new Promise(function (resolve, reject) {
      if (!navigator.geolocation) { reject(new Error('This browser does not support location services.')); return; }
      navigator.geolocation.getCurrentPosition(function (pos) {
        resolve({
          latitude: pos.coords.latitude,
          longitude: pos.coords.longitude,
          accuracy: pos.coords.accuracy,
          timestamp: Date.now(),
          nonce: Math.random().toString(36).slice(2) + Date.now().toString(36),
          method: 'browser_geolocation'
        });
      }, function (err) {
        reject(new Error(err && err.code === 1 ? 'Location permission denied. Enable location for this site to continue.' : 'Unable to determine your location.'));
      }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 });
    });
  }

  function grantGeoConsent() {
    var headers = getAuthHeaders({ 'Content-Type': 'application/json' });
    return fetch(getApiUrl('/api/enterprise/geo/consent'), {
      method: 'POST',
      headers: headers,
      credentials: 'same-origin',
      cache: 'no-store',
      body: JSON.stringify({ version: '2026-12', purpose: 'Geofenced salesperson login and sales operations' })
    }).then(function (res) {
      if (!res.ok) {
        return res.json().catch(function () { return null; }).then(function (d) {
          throw makeApiError((d && d.error) || 'Could not record location consent.', res.status, d);
        });
      }
      return res.json().catch(function () { return { success: true }; });
    });
  }

  function normalizeEntPath(path) {
    var p = String(path || '');
    if (!p) return p;
    if (p.indexOf('/api/') === 0) return p;
    if (p.indexOf('/') !== 0) p = '/' + p;
    return '/api' + p;
  }

  async function entApi(path, opts) {
    opts = opts || {};
    path = normalizeEntPath(path);
    var method = String(opts.method || 'GET').toUpperCase();
    var retries = opts.geoRetry === false ? 0 : 2;
    var geoAttempts = 0;
    var geoHeader = null;
    var consentRequested = false;

    for (var attempt = 0; attempt < 6; attempt++) {
      var headers = getAuthHeaders(opts.headers || {});
      var hasBody = opts.body !== undefined && opts.body !== null && method !== 'GET' && method !== 'HEAD';
      var bodyStr = null;
      if (hasBody) {
        headers['Content-Type'] = headers['Content-Type'] || 'application/json';
        bodyStr = typeof opts.body === 'string' ? opts.body : JSON.stringify(opts.body);
      }
      if (geoHeader) headers['X-OxyFit-GEO'] = JSON.stringify(geoHeader);

      var res;
      try {
        res = await fetch(getApiUrl(path), {
          method: method,
          headers: headers,
          credentials: 'same-origin',
          cache: 'no-store',
          body: hasBody ? bodyStr : undefined
        });
      } catch (netErr) {
        throw makeApiError('Network error. Please check your connection and try again.', 0, null);
      }

      if (res.status === 401) {
        try { if (typeof handleSessionExpired === 'function') handleSessionExpired('expired'); } catch (e) {}
        throw makeApiError('Your session has expired. Please sign in again.', 401, null);
      }

      var ct = res.headers.get('content-type') || '';
      var data = null;
      if (ct.indexOf('application/json') !== -1) {
        data = await res.json().catch(function () { return null; });
      } else if (opts.responseType === 'text') {
        data = await res.text().catch(function () { return ''; });
      } else if (opts.responseType === 'blob') {
        data = await res.blob().catch(function () { return null; });
      } else {
        data = await res.json().catch(function () { return null; });
      }

      if (res.ok) {
        if (opts.raw) return { res: res, data: data };
        return data;
      }

      var errMsg = '';
      if (data && typeof data === 'object' && data.error) errMsg = String(data.error);
      else if (typeof data === 'string' && data) errMsg = data.slice(0, 300);
      else errMsg = 'Request failed (' + res.status + ')';

      if (res.status === 403 && isGeoError(data) && retries > 0) {
        var code = String((data && data.code) || '');
        if (code === 'geo_consent_required') {
          if (!consentRequested) {
            consentRequested = true;
            var accepted = await askGeoConsent();
            if (!accepted) throw makeApiError('Location processing consent is required for geofenced sales access.', 403, data);
            try { await grantGeoConsent(); } catch (ce) { throw ce; }
          }
        } else if (!shouldRetryGeo(data)) {
          throw makeApiError(errMsg, res.status, data);
        }
        if (geoAttempts < retries) {
          geoAttempts++;
          try {
            geoHeader = await acquireGeoPayload();
          } catch (geoErr) {
            throw makeApiError((geoErr && geoErr.message) || 'Location access is required for this action.', 403, data);
          }
          continue;
        }
      }

      throw makeApiError(errMsg.replace(/^403 Forbidden\.\s*/, ''), res.status, data);
    }
    throw makeApiError('Request could not be completed.', 0, null);
  }

  function filenameFromDisposition(headerVal, fallback) {
    if (!headerVal) return fallback;
    var m = /filename\*?=(?:UTF-8''|")?([^";]+)/i.exec(headerVal);
    if (m && m[1]) {
      try { return decodeURIComponent(m[1].replace(/"/g, '')); } catch (e) { return m[1].replace(/"/g, ''); }
    }
    return fallback;
  }

  async function entDownload(path, fallbackName, opts) {
    opts = opts || {};
    var out = await entApi(path, { raw: true, responseType: 'blob', geoRetry: opts.geoRetry === true });
    var res = out.res;
    var blob = out.data;
    if (!blob) throw makeApiError('Download failed.', 0, null);
    var name = filenameFromDisposition(res.headers.get('content-disposition'), fallbackName || 'download');
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = name;
    a.rel = 'noopener';
    document.body.appendChild(a);
    a.click();
    setTimeout(function () {
      try { a.remove(); } catch (e) {}
      try { URL.revokeObjectURL(url); } catch (e) {}
    }, 800);
    return name;
  }

  /* =====================================================================
   * Modal system (inside #view-enterprise)
   * ===================================================================== */
  // Modals mount on <body> so the global sidebar and header cannot paint over them; the
  // section's click/submit delegation is attached to each modal instead.
  function modalRoot() {
    return document.body;
  }

  function closeEntModal() {
    var el = document.getElementById('oxy-ent-modal');
    if (el) {
      try { el.remove(); } catch (e) {}
    }
    document.body.classList.remove('oxy-ent-modal-open');
    ENT.modalOpen = false;
  }

  function entOpenModal(cfg) {
    cfg = cfg || {};
    closeEntModal();
    var wrap = document.createElement('div');
    wrap.id = 'oxy-ent-modal';
    wrap.className = 'modal-backdrop-container fixed inset-0 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center';
    wrap.style.zIndex = '1000';
    var submitLabel = cfg.submitText || 'Save';
    wrap.innerHTML =
      '<div class="modal-box bg-white rounded-2xl shadow-2xl w-full ' + (cfg.wide ? 'max-w-3xl' : 'max-w-xl') + ' p-4" role="dialog" aria-modal="true" aria-labelledby="oxy-ent-modal-title">' +
        '<div class="flex items-start justify-between gap-3 pb-3 border-b border-slate-100">' +
          '<div class="min-w-0 text-left">' +
            '<h3 id="oxy-ent-modal-title" class="oxy-section-title text-sm font-bold text-slate-900">' + esc(cfg.title || 'Form') + '</h3>' +
            (cfg.subtitle ? '<p class="text-[11px] text-slate-500 mt-0.5">' + esc(cfg.subtitle) + '</p>' : '') +
          '</div>' +
          '<button type="button" data-ent-modal-close class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100" aria-label="Close">' +
            '<span class="material-symbols-outlined text-base block">close</span>' +
          '</button>' +
        '</div>' +
        '<form id="oxy-ent-modal-form" class="flex-1 overflow-y-auto space-y-3 py-3" novalidate onsubmit="return false;">' +
          '<div id="oxy-ent-modal-body" class="space-y-3 text-left">' + (cfg.html || '') + '</div>' +
          '<div id="oxy-ent-modal-err" class="oxy-inline-msg is-error hidden"></div>' +
          '<div class="modal-actions pt-2 border-t border-slate-100">' +
            '<button type="button" data-ent-modal-close class="oxy-btn oxy-btn-secondary">' + esc(cfg.cancelText || 'Cancel') + '</button>' +
            (cfg.hideSubmit ? '' : '<button type="submit" id="oxy-ent-modal-submit" class="oxy-btn oxy-btn-primary">' + esc(submitLabel) + '</button>') +
          '</div>' +
        '</form>' +
      '</div>';
    modalRoot().appendChild(wrap);
    wrap.addEventListener('click', entDelegatedClick);
    wrap.addEventListener('submit', entDelegatedSubmit);
    document.body.classList.add('oxy-ent-modal-open');
    ENT.modalOpen = true;

    var modalBody = wrap.querySelector('#oxy-ent-modal-body');
    var formEl = wrap.querySelector('#oxy-ent-modal-form');
    var errEl = wrap.querySelector('#oxy-ent-modal-err');
    var submitBtn = wrap.querySelector('#oxy-ent-modal-submit');

    function showModalError(msg) {
      if (!errEl) return;
      errEl.textContent = String(msg || 'Something went wrong.');
      errEl.classList.remove('hidden');
      try { errEl.scrollIntoView({ block: 'nearest' }); } catch (e) {}
    }

    wrap.addEventListener('click', function (ev) {
      if (ev.target === wrap) { closeEntModal(); return; }
      if (ev.target.closest('[data-ent-modal-close]')) { ev.preventDefault(); closeEntModal(); return; }
      var addLine = ev.target.closest('[data-ent-add-row]');
      if (addLine) {
        ev.preventDefault();
        var tplId = addLine.getAttribute('data-ent-add-row');
        var tpl = wrap.querySelector('#' + tplId);
        var host = wrap.querySelector(addLine.getAttribute('data-ent-row-target') || '[data-ent-rows]');
        if (tpl && host) {
          var frag = document.importNode(tpl.content || tpl, true);
          host.appendChild(frag);
        }
        return;
      }
      var rmLine = ev.target.closest('[data-ent-remove-row]');
      if (rmLine) {
        ev.preventDefault();
        var row = rmLine.closest('[data-ent-row]');
        if (row) row.remove();
      }
    });

    if (formEl && !cfg.hideSubmit) {
      formEl.addEventListener('submit', function (ev) {
        ev.preventDefault();
        if (errEl) { errEl.classList.add('hidden'); errEl.textContent = ''; }
        var vals = formValues(formEl);
        if (typeof cfg.onSubmit !== 'function') { closeEntModal(); return; }
        if (submitBtn) { submitBtn.disabled = true; }
        Promise.resolve()
          .then(function () { return cfg.onSubmit(vals, formEl, wrap, showModalError); })
          .then(function (result) {
            if (result === false) return;
            closeEntModal();
            if (cfg.onSuccess) cfg.onSuccess(result);
          })
          .catch(function (err) {
            if (submitBtn) submitBtn.disabled = false;
            showModalError((err && err.message) || 'Request failed.');
          });
      });
    }
    setTimeout(function () {
      try {
        var focusEl = wrap.querySelector('input:not([type=hidden]):not([disabled]), select, textarea');
        if (focusEl) focusEl.focus();
      } catch (e) {}
    }, 30);
    return wrap;
  }

  function formValues(form) {
    var vals = {};
    if (!form) return vals;
    var els = form.querySelectorAll('input[name], select[name], textarea[name]');
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      if (el.disabled) continue;
      var name = el.getAttribute('name');
      if (!name) continue;
      var type = String(el.type || '').toLowerCase();
      if (type === 'checkbox') {
        if (el.closest('[data-ent-row]') && !el.hasAttribute('data-global')) {
          // handled row-wise if needed
        }
        if (!(name in vals)) vals[name] = el.checked;
        else if (Array.isArray(vals[name])) { if (el.checked) vals[name].push(el.value); }
        else vals[name] = vals[name] || el.checked;
      } else if (type === 'radio') {
        if (el.checked) vals[name] = el.value;
      } else if (type === 'file') {
        vals[name + '__files'] = el.files;
      } else if (el.multiple) {
        vals[name] = Array.prototype.slice.call(el.selectedOptions || []).map(function (o) { return o.value; });
      } else {
        if (name in vals) {
          if (!Array.isArray(vals[name])) vals[name] = [vals[name]];
          vals[name].push(el.value);
        } else {
          vals[name] = el.value;
        }
      }
    }
    return vals;
  }

  function collectRowItems(form, rowSelector, fieldMap) {
    var out = [];
    var rows = form.querySelectorAll(rowSelector);
    for (var i = 0; i < rows.length; i++) {
      var row = rows[i];
      var item = {};
      var hasValue = false;
      for (var key in fieldMap) {
        if (!Object.prototype.hasOwnProperty.call(fieldMap, key)) continue;
        var el = row.querySelector('[name="' + fieldMap[key] + '"]');
        if (!el) continue;
        var v = el.type === 'checkbox' ? el.checked : el.value;
        if (typeof v === 'string') v = v.trim();
        item[key] = v;
        if (v !== '' && v !== null && v !== undefined) hasValue = true;
      }
      if (hasValue) out.push(item);
    }
    return out;
  }

  /* =====================================================================
   * Reusable HTML builders
   * ===================================================================== */
  function loadingHtml(text) {
    return '<div class="oxy-loading" role="status"><span class="material-symbols-outlined text-base">progress_activity</span><span>' + esc(text || 'Loading…') + '</span></div>';
  }

  function emptyHtml(text, actionHtml) {
    return '<div class="oxy-state">' + esc(text || 'No records found yet.') + (actionHtml ? '<div class="mt-2">' + actionHtml + '</div>' : '') + '</div>';
  }

  function errorHtml(message, retryAction) {
    return '<div class="oxy-state oxy-state-error"><strong>Could not load this section.</strong><div class="mt-1">' + esc(message || 'Request failed.') + '</div>' +
      (retryAction ? '<div class="mt-2"><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh">Retry</button></div>' : '') + '</div>';
  }

  function deniedHtml(message) {
    return '<div class="oxy-state oxy-state-denied"><strong>Access denied</strong><div class="mt-1">' + esc(message || 'You do not have permission to view this module.') + '</div></div>';
  }

  function badge(text, tone) {
    var t = tone || 'slate';
    var cls = {
      green: 'oxy-badge-green', amber: 'oxy-badge-amber', red: 'oxy-badge-red',
      blue: 'oxy-badge-blue', purple: 'oxy-badge-purple'
    }[t] || '';
    return '<span class="oxy-badge ' + cls + '">' + esc(text === null || text === undefined || text === '' ? '—' : text) + '</span>';
  }

  function statusTone(status) {
    var s = String(status || '').toLowerCase();
    if (['active', 'won', 'converted', 'completed', 'approved', 'paid', 'confirmed', 'online', 'success', 'resolved', 'present', 'issued', 'sent', 'exported', 'succeeded', 'matched', 'fixed'].indexOf(s) !== -1) return 'green';
    if (['pending', 'awaiting_client_confirmation', 'awaiting_completion_confirmation', 'scheduled', 'in_progress', 'partially_paid', 'partial', 'draft', 'requested', 'rescheduled', 'awaiting', 'submitted', 'locked', 'processing', 'mismatch'].indexOf(s) !== -1) return 'amber';
    if (['failed', 'denied', 'rejected', 'cancelled', 'canceled', 'lost', 'overdue', 'disputed', 'client_disputed', 'escalated', 'client_absent', 'trainer_absent', 'inactive', 'void', 'expired', 'archived', 'unqualified', 'error'].indexOf(s) !== -1) return 'red';
    if (['qualified', 'proposal', 'negotiation', 'contacted', 'follow_up', 'new', 'open', 'processing'].indexOf(s) !== -1) return 'blue';
    return 'slate';
  }

  function statusBadge(status) {
    var s = String(status || '').trim();
    if (!s) return badge('—');
    return badge(prettyLabel(s), statusTone(s));
  }

  function metricGrid(items) {
    if (!items || !items.length) return '';
    return '<div class="oxy-metric-grid">' + items.map(function (it) {
      var val = it.value === undefined || it.value === null || it.value === '' ? '—' : it.value;
      return '<div class="oxy-metric"><div class="oxy-metric-label">' + esc(it.label || '') + '</div>' +
        '<div class="oxy-metric-value">' + (it.raw ? val : esc(val)) + '</div>' +
        (it.sub ? '<div class="text-[10px] text-slate-500 mt-0.5">' + esc(it.sub) + '</div>' : '') + '</div>';
    }).join('') + '</div>';
  }

  function card(title, body, actionsHtml, extraClass) {
    return '<section class="oxy-card ' + (extraClass || '') + '">' +
      (title ? '<h2 class="oxy-card-title"><span>' + esc(title) + '</span>' + (actionsHtml ? '<span class="oxy-row-actions">' + actionsHtml + '</span>' : '') + '</h2>' : '') +
      body + '</section>';
  }

  function pageHeader(title, subtitle, actionsHtml, icon) {
    var sec = sectionByKey(ENT.currentSection);
    icon = icon || (sec && sec.icon) || 'workspaces';
    return '<div class="oxy-page-header">' +
      '<div class="min-w-0"><h1 class="oxy-page-title"><span class="material-symbols-outlined text-red-600" aria-hidden="true">' + esc(icon) + '</span><span>' + esc(title) + '</span></h1>' +
      (subtitle ? '<p class="oxy-page-subtitle">' + esc(subtitle) + '</p>' : '') + '</div>' +
      (actionsHtml ? '<div class="oxy-row-actions">' + actionsHtml + '</div>' : '') +
    '</div>';
  }

  function tableHtml(headers, rows, opts) {
    opts = opts || {};
    if (!rows || !rows.length) return emptyHtml(opts.empty || 'No records found.');
    var head = '<thead><tr>' + headers.map(function (h) { return '<th>' + esc(h) + '</th>'; }).join('') + '</tr></thead>';
    var body = '<tbody>' + rows.map(function (r) {
      return '<tr' + (r.attrs || '') + '>' + (r.cells || r).map(function (c) {
        return '<td>' + (c === null || c === undefined ? '—' : c) + '</td>';
      }).join('') + '</tr>';
    }).join('') + '</tbody>';
    return '<div class="oxy-table-wrap"><table class="oxy-table">' + head + body + '</table></div>';
  }

  function field(label, inputHtml, full) {
    return '<div class="oxy-field"' + (full ? ' style="grid-column:1/-1"' : '') + '><label>' + esc(label) + '</label>' + inputHtml + '</div>';
  }

  function inputHtml(name, value, opts) {
    opts = opts || {};
    return '<input class="oxy-input" type="' + esc(opts.type || 'text') + '" name="' + esc(name) + '" value="' + esc(value === undefined || value === null ? '' : value) + '"' +
      (opts.placeholder ? ' placeholder="' + esc(opts.placeholder) + '"' : '') +
      (opts.required ? ' required' : '') +
      (opts.min !== undefined ? ' min="' + esc(opts.min) + '"' : '') +
      (opts.max !== undefined ? ' max="' + esc(opts.max) + '"' : '') +
      (opts.step !== undefined ? ' step="' + esc(opts.step) + '"' : '') +
      (opts.id ? ' id="' + esc(opts.id) + '"' : '') +
      (opts.attrs || '') + '>';
  }

  function selectHtml(name, options, value, opts) {
    opts = opts || {};
    var html = '<select class="oxy-select" name="' + esc(name) + '"' + (opts.required ? ' required' : '') + (opts.id ? ' id="' + esc(opts.id) + '"' : '') + (opts.attrs || '') + '>';
    if (opts.placeholder) html += '<option value="">' + esc(opts.placeholder) + '</option>';
    (options || []).forEach(function (o) {
      var ov, ol;
      if (o && typeof o === 'object') { ov = o.value; ol = o.label; }
      else { ov = o; ol = o; }
      html += '<option value="' + esc(ov) + '"' + (String(ov) === String(value === undefined || value === null ? '' : value) ? ' selected' : '') + '>' + esc(ol) + '</option>';
    });
    return html + '</select>';
  }

  function textareaHtml(name, value, opts) {
    opts = opts || {};
    return '<textarea class="oxy-textarea" name="' + esc(name) + '"' + (opts.rows ? ' rows="' + esc(opts.rows) + '"' : '') +
      (opts.placeholder ? ' placeholder="' + esc(opts.placeholder) + '"' : '') + '>' + esc(value === undefined || value === null ? '' : value) + '</textarea>';
  }

  function checkboxHtml(name, checked, label, value) {
    return '<label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700">' +
      '<input type="checkbox" name="' + esc(name) + '"' + (value !== undefined ? ' value="' + esc(value) + '"' : '') + (checked ? ' checked' : '') + '>' +
      '<span>' + esc(label) + '</span></label>';
  }

  function detailList(pairs) {
    return '<dl class="oxy-detail-list">' + pairs.filter(Boolean).map(function (p) {
      var val = p[1] === null || p[1] === undefined || p[1] === '' ? '—' : p[1];
      return '<dt>' + esc(p[0]) + '</dt><dd>' + (p[2] ? val : esc(val)) + '</dd>';
    }).join('') + '</dl>';
  }

  function timelineHtml(items, renderFn) {
    if (!items || !items.length) return emptyHtml('No history recorded yet.');
    return '<div class="oxy-timeline">' + items.map(function (it) {
      var content = renderFn ? renderFn(it) : esc(it.summary || it.title || JSON.stringify(it));
      var time = it.createdAt || it.timestamp || it.dueAt || it.updatedAt || '';
      return '<div class="oxy-timeline-item"><time>' + esc(fmtDate(time)) + '</time><div class="mt-0.5">' + content + '</div></div>';
    }).join('') + '</div>';
  }

  function branchesList() {
    try {
      var list = (typeof appState !== 'undefined' && appState) ? (appState.allBranches || appState.branches || []) : [];
      return Array.isArray(list) ? list : [];
    } catch (e) { return []; }
  }

  function branchLabelJs(code) {
    var b = branchesList().filter(function (x) { return x && (x.code || x.branchId || x.id) === code; })[0];
    return b && b.name ? b.name + (b.name !== code ? ' (' + code + ')' : '') : String(code || '—');
  }

  function branchOptions(selectedVal, opts) {
    opts = opts || {};
    var list = branchesList();
    var out = [];
    if (opts.all !== false) out.push({ value: 'all', label: opts.allLabel || 'All Branches' });
    var seen = {};
    list.forEach(function (b) {
      var code = b && (b.code || b.branchId || b.id);
      if (!code || seen[code]) return;
      seen[code] = true;
      out.push({ value: code, label: (b.name || code) + (b.name && b.name !== code ? ' (' + code + ')' : '') });
    });
    if (!out.length && !opts.all) out.push({ value: 'HQ', label: 'HQ' });
    if (selectedVal && !seen[selectedVal] && selectedVal !== 'all') out.push({ value: selectedVal, label: selectedVal });
    return out;
  }

  function usersList() {
    try {
      var list = (typeof appState !== 'undefined' && appState && Array.isArray(appState.users)) ? appState.users : [];
      return list;
    } catch (e) { return []; }
  }

  function userOptions(selectedVal, opts) {
    opts = opts || {};
    var out = [];
    if (opts.placeholder !== false) out.push({ value: '', label: opts.placeholder || 'Select user…' });
    var seen = {};
    usersList().forEach(function (u) {
      if (!u || !u.id || seen[u.id]) return;
      seen[u.id] = true;
      var role = u.role ? String(u.role) : '';
      if (opts.crmOnly && ['member', 'root', 'super_admin', 'platform_admin', 'student', 'candidate'].indexOf(String(role).toLowerCase()) !== -1) return;
      if (opts.crmOnly && String(u.username || '').toLowerCase() === 'root') return;
      out.push({ value: u.id, label: (u.name || u.username || u.id) + (role ? ' — ' + role : '') });
    });
    if (selectedVal && !seen[selectedVal]) out.push({ value: selectedVal, label: selectedVal });
    return out;
  }

  function refreshPreservingFilters() {
    // Re-render the active section without losing filter inputs.
    return loadSection(ENT.currentSection);
  }

  /* =====================================================================
   * Workspace shell injection & navigation
   * ===================================================================== */
  var SECTIONS = [];

  function sectionByKey(key) {
    for (var i = 0; i < SECTIONS.length; i++) if (SECTIONS[i].key === key) return SECTIONS[i];
    return null;
  }

  function visibleSections() {
    return SECTIONS.filter(function (s) {
      if (s.hidden && s.hidden()) return false;
      return sectionAllowed(s);
    });
  }

  function ensureEnterpriseView() {
    if (document.getElementById('view-enterprise')) return true;
    var main = document.getElementById('app-main-scroll');
    if (!main) return false;
    var host = main.querySelector('.w-full.max-w-7xl') || main;
    var view = document.createElement('div');
    view.id = 'view-enterprise';
    view.className = 'tab-content hidden space-y-5';
    view.innerHTML =
      '<div class="oxy-ent-shell">' +
        '<div class="oxy-ent-layout">' +
          '<div class="oxy-ent-content" id="oxy-ent-content"><div class="oxy-loading"><span class="material-symbols-outlined text-base">progress_activity</span><span>Loading workspace…</span></div></div>' +
        '</div>' +
      '</div>';
    host.appendChild(view);
    wireEnterpriseView(view);
    return true;
  }

  // Workspace modules live in the global sidebar as collapsible groups (no in-page nav).
  function sidebarHost() {
    var target = null;
    if (isMemberJs()) target = document.getElementById('member-sidebar-nav');
    else if (isRootUserJs() || isAdminUserJs()) target = document.getElementById('administrative-sidebar-section');
    else target = document.getElementById('operational-sidebar-nav');
    return target || document.getElementById('administrative-sidebar-section') || document.getElementById('operational-sidebar-nav') || document.getElementById('member-sidebar-nav');
  }

  // Place (or move, once the role is known) the workspace groups after the host's first group.
  function placeSidebarBox() {
    var target = sidebarHost();
    if (!target) return null;
    var box = document.getElementById('oxy-ent-sidebar');
    if (!box) {
      box = document.createElement('div');
      box.id = 'oxy-ent-sidebar';
      box.className = 'space-y-0.5';
    }
    if (box.parentNode !== target) {
      var labels = target.querySelectorAll(':scope > .sidebar-section-label');
      if (labels.length > 1) target.insertBefore(box, labels[1]);
      else target.appendChild(box);
    }
    return box;
  }

  function injectSidebarLink() {
    var fresh = !document.getElementById('oxy-ent-sidebar');
    renderNav();
    if (!fresh) return;
    try { if (typeof applyRolePermissions === 'function') applyRolePermissions(); } catch (e) {}
    try { if (typeof refreshMobileMoreSheet === 'function') refreshMobileMoreSheet(); } catch (e) {}
  }

  function workspaceTabActive() {
    var view = document.getElementById('view-enterprise');
    return !!view && !view.classList.contains('hidden');
  }

  function renderNav() {
    var box;
    loadServerAccess();
    var visible = visibleSections();
    var currentOk = visible.some(function (s) { return s.key === ENT.currentSection; });
    if (!currentOk) ENT.currentSection = 'dashboard';
    box = placeSidebarBox();
    if (!box) return;
    var groups = [];
    var groupMap = {};
    visible.forEach(function (s) {
      var g = s.group || 'Modules';
      if (!groupMap[g]) { groupMap[g] = []; groups.push(g); }
      groupMap[g].push(s);
    });
    var active = workspaceTabActive();
    var html = '';
    groups.forEach(function (g) {
      html += '<div class="sidebar-section-label text-[10px] font-semibold text-slate-400 uppercase tracking-wider px-3 py-1 mt-2" data-group-key="workspace:' + esc(g) + '" data-default-collapsed="1">' + esc(g === 'Overview' ? (isMemberJs() ? 'My Training & Billing' : 'Workspace') : g) + '</div>';
      groupMap[g].forEach(function (s) {
        var on = active && s.key === ENT.currentSection;
        html += '<a href="#" data-tab="enterprise" data-ent-section="' + esc(s.key) + '"' + (s.key === 'dashboard' ? ' id="nav-enterprise-link"' : '') +
          ' class="sidebar-nav-item flex items-center gap-2.5 px-3 py-2 rounded-xl font-medium text-[13px] ' + (on ? 'sidebar-nav-active" aria-current="page"' : 'sidebar-nav-inactive"') + '>' +
          '<span class="material-symbols-outlined sidebar-nav-icon text-[18px] w-5 h-5 inline-flex items-center justify-center shrink-0 text-slate-500">' + esc(s.icon || 'circle') + '</span>' +
          '<span class="truncate">' + esc(s.label) + '</span></a>';
      });
    });
    box.innerHTML = html;
    if (typeof window.oxyfitApplySidebarGroups === 'function') window.oxyfitApplySidebarGroups();
  }

  function clearSelection() {
    Object.keys(ENT.selected).forEach(function (k) { ENT.selected[k] = null; });
  }

  // Runs before app.js's navigation handler, which then switches to the workspace tab and loads the section.
  document.addEventListener('click', function (ev) {
    var link = ev.target.closest && ev.target.closest('a[data-tab="enterprise"][data-ent-section]');
    if (!link) return;
    var key = link.getAttribute('data-ent-section');
    if (key && key !== ENT.currentSection) clearSelection();
    ENT.currentSection = key || 'dashboard';
  }, true);

  function wireEnterpriseView(view) {
    if (view.dataset.oxyEntWired === '1') return;
    view.dataset.oxyEntWired = '1';
    view.addEventListener('click', entDelegatedClick);
    view.addEventListener('submit', entDelegatedSubmit);
  }

  function entDelegatedClick(ev) {
    var navBtn = ev.target.closest('[data-ent-section]');
    if (navBtn) {
      ev.preventDefault();
      var key = navBtn.getAttribute('data-ent-section');
      if (key && key !== ENT.currentSection) {
        clearSelection();
        loadSection(key);
      }
      return;
    }
    var actionEl = ev.target.closest('[data-ent-action]');
    if (actionEl) {
      var act = actionEl.getAttribute('data-ent-action');
      var fn = ACTIONS[act];
      if (typeof fn === 'function') {
        ev.preventDefault();
        Promise.resolve()
          .then(function () { return fn(actionEl.dataset || {}, actionEl, ev); })
          .catch(function (err) { notify((err && err.message) || 'Action failed.', 'error'); });
      }
      return;
    }
  }

  function entDelegatedSubmit(ev) {
    var form = ev.target.closest('form[data-ent-form]');
    if (!form) return;
    ev.preventDefault();
    var name = form.getAttribute('data-ent-form');
    var fn = FORMS[name];
    if (typeof fn !== 'function') return;
    Promise.resolve()
      .then(function () { return fn(form, form.dataset || {}, ev); })
      .catch(function (err) {
        notify((err && err.message) || 'Request failed.', 'error');
      });
  }

  function sectionStateHeader(sec, key) {
    return pageHeader((sec && sec.label) || prettyLabel(key), '', '', (sec && sec.icon) || 'lock');
  }

  async function loadSection(key) {
    ensureEnterpriseView();
    try { await loadServerAccess(); } catch (e) {}
    var sec = sectionByKey(key);
    if (!sec || !sectionAllowed(sec)) {
      ENT.currentSection = key;
      renderNav();
      var content = document.getElementById('oxy-ent-content');
      if (content) content.innerHTML = sectionStateHeader(sec, key) + deniedHtml('You do not have permission to access this module.');
      return;
    }
    ENT.currentSection = key;
    renderNav();
    var content = document.getElementById('oxy-ent-content');
    if (!content) return;
    var seq = ++ENT.renderSeq;
    content.innerHTML = loadingHtml('Loading ' + (sec.label || key) + '…');
    try {
      var result = await sec.render(seq);
      if (seq !== ENT.renderSeq) return;
      if (typeof result === 'string') {
        content.innerHTML = result;
        if (typeof sec.afterRender === 'function') {
          try { sec.afterRender(content); } catch (e) { console.error(e); }
        }
      }
    } catch (err) {
      if (seq !== ENT.renderSeq) return;
      if (err && err.status === 403) content.innerHTML = sectionStateHeader(sec, key) + deniedHtml(err.message || 'You do not have permission to view this module.');
      else content.innerHTML = sectionStateHeader(sec, key) + errorHtml((err && err.message) || 'Unexpected error while loading data.', true);
    }
  }

  window.oxyfitLoadEnterpriseWorkspace = function () {
    ensureEnterpriseView();
    injectSidebarLink();
    return loadSection(ENT.currentSection || 'dashboard');
  };

  // Action & form registries populated by section modules below.
  var ACTIONS = {};
  var FORMS = {};

  /* =====================================================================
   * Query string / filter helpers
   * ===================================================================== */
  function qs(obj) {
    var parts = [];
    if (!obj) return '';
    Object.keys(obj).forEach(function (k) {
      var v = obj[k];
      if (v === undefined || v === null || v === '' || v === false) return;
      if (v === true) { parts.push(encodeURIComponent(k) + '=1'); return; }
      parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(String(v)));
    });
    return parts.length ? '?' + parts.join('&') : '';
  }

  function activeBranchFilter() {
    try {
      var b = (typeof appState !== 'undefined' && appState) ? appState.activeBranchId : 'all';
      return (b && b !== 'all') ? b : '';
    } catch (e) { return ''; }
  }

  function getFilter(key, defaults) {
    if (!ENT.filters[key]) ENT.filters[key] = Object.assign({}, defaults || {});
    if (defaults) {
      Object.keys(defaults).forEach(function (k) {
        if (ENT.filters[key][k] === undefined) ENT.filters[key][k] = defaults[k];
      });
    }
    return ENT.filters[key];
  }

  ACTIONS.goto = function (ds) {
    if (!ds || !ds.section) return;
    ENT.selected.leadId = null;
    ENT.selected.sessionId = null;
    ENT.selected.invoiceId = null;
    ENT.selected.ptInvoiceId = null;
    ENT.selected.settlementId = null;
    ENT.selected.periodId = null;
    return loadSection(ds.section);
  };

  ACTIONS.refresh = function () {
    closeEntModal();
    return loadSection(ENT.currentSection);
  };

  ACTIONS.sectionRefresh = function (ds) {
    if (ds && ds.section) return loadSection(ds.section);
    return loadSection(ENT.currentSection);
  };

  /* =====================================================================
   * 1. Role-specific Dashboard
   * ===================================================================== */
  function dashMetric(rawLabel, value, raw, cur) {
    return { label: rawLabel, value: raw ? value : (value === undefined || value === null ? '—' : value) };
  }

  function barListHtml(rows, labelFn, valueFn, fmt) {
    if (!rows || !rows.length) return emptyHtml('No data yet.');
    var max = Math.max.apply(null, rows.map(function (r) { return Number(valueFn(r)) || 0; }).concat([0]));
    return '<div class="space-y-2">' + rows.map(function (r) {
      var v = Number(valueFn(r)) || 0;
      var pct = max > 0 ? Math.max(2, Math.round(v * 100 / max)) : 0;
      return '<div><div class="flex justify-between text-[12px]"><span class="font-medium text-slate-700">' + esc(labelFn(r)) + '</span><span class="font-mono text-slate-600">' + esc(fmt ? fmt(v) : String(v)) + '</span></div>' +
        '<div class="h-2 rounded bg-slate-100 overflow-hidden" role="img" aria-label="' + esc(labelFn(r) + ': ' + (fmt ? fmt(v) : v)) + '"><div class="h-2 rounded bg-red-600" style="width:' + pct + '%"></div></div></div>';
    }).join('') + '</div>';
  }

  function salesDashHtml(sl) {
    if (!sl) return '';
    var t = sl.target;
    var html = card('My Sales', metricGrid([
      dashMetric('My Open Leads', sl.openLeads),
      dashMetric('New This Month', sl.newLeadsThisMonth),
      dashMetric('Won This Month', sl.wonThisMonth),
      dashMetric('Conversion Rate', sl.conversionRate === null ? '—' : sl.conversionRate + '%'),
      dashMetric('My Pipeline Value', fmtMoney(sl.pipelineValue, 'INR')),
      dashMetric('Follow-ups Due Today', sl.followupsDueToday),
      dashMetric('Overdue Follow-ups', sl.overdueFollowups),
      dashMetric('Commission This Month', fmtMoney(sl.commissionThisMonth, 'INR'))
    ]), '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="goto" data-section="crm-leads">My Leads</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="crm-followups">Follow-ups</button>');
    if (t) {
      var wonPct = t.targetWon > 0 ? Math.min(100, Math.round(t.myWon * 100 / t.targetWon)) : null;
      html += card('Team Target · ' + esc(t.teamName) + ' (' + esc(prettyLabel(t.period)) + ')', metricGrid([
        dashMetric('My Conversions', t.myWon + (t.targetWon ? ' of ' + t.targetWon + ' team target' : '')),
        dashMetric('My Won Value', fmtMoney(t.myWonValue, 'INR') + (t.targetValue ? ' of ' + fmtMoney(t.targetValue, 'INR') : '')),
        dashMetric('Progress to Team Target', wonPct === null ? 'No target set' : wonPct + '%')
      ]));
    }
    html += '<div class="grid gap-4 lg:grid-cols-2">' +
      card('My Pipeline by Stage', barListHtml(sl.pipeline, function (r) { return prettyLabel(r.stage); }, function (r) { return r.leads; })) +
      card('My Recent Leads', tableHtml(['Lead', 'Status', 'Source', 'Next Follow-up'], (sl.recentLeads || []).map(function (l) {
        return [esc(l.name) + '<div class="text-[10px] text-slate-500">' + esc(l.enquiryId || '') + '</div>', statusBadge(l.status || 'new'), esc(prettyLabel(l.source || '')), esc(l.nextFollowUpAt ? fmtDate(l.nextFollowUpAt) : '—')];
      }), { empty: 'No leads assigned to you yet.' })) + '</div>';
    return html;
  }

  async function renderDashboard() {
    var res = await entApi('/enterprise/dashboard');
    var d = res.dashboard || {};
    var role = d.role || normRole();
    var html = pageHeader(
      'Role Dashboard — ' + (d.roleLabel || prettyLabel(role)),
      'Generated ' + fmtDate(d.generatedAt) + ' from live organisation records scoped to your role and branch access.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh"><span class="material-symbols-outlined text-sm">refresh</span> Refresh</button>'
    );

    if (role === 'member') {
      var m = d.member || {};
      html += card('My Training Overview', metricGrid([
        dashMetric('Upcoming Sessions', m.upcomingSessions),
        dashMetric('Awaiting My Confirmation', m.sessionsAwaitingMyAction),
        dashMetric('Completed Sessions', m.completedSessions),
        dashMetric('My Trainer', m.activeTrainer || 'Not assigned'),
        dashMetric('PT Outstanding Balance', fmtMoney(m.ptOutstandingBalance, 'INR'))
      ]), '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="goto" data-section="pt-sessions">Open My Sessions</button>');
      var invRows = (m.recentInvoices || []).map(function (inv) {
        return [
          esc(inv.invoiceNo || shortId(inv.id)),
          esc(fmtDate(inv.issueDate, false)),
          esc(fmtMoney(inv.total, inv.currency)),
          esc(fmtMoney(inv.balance, inv.currency)),
          statusBadge(inv.status),
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="pt-invoice-view" data-id="' + esc(inv.id) + '">View</button>'
        ];
      });
      if (m.linked) {
        var ms = m.membership || {};
        var lp = m.latestProgress, pp = m.previousProgress;
        var delta = function (k, unit) {
          if (!lp || lp[k] === null || lp[k] === undefined) return '—';
          var v = Number(lp[k]).toFixed(1) + (unit || '');
          if (pp && pp[k] !== null && pp[k] !== undefined) { var d = Number(lp[k]) - Number(pp[k]); v += ' (' + (d >= 0 ? '+' : '') + d.toFixed(1) + ')'; }
          return v;
        };
        html += card('My Membership', metricGrid([
          dashMetric('Plan', ms.plan || '—'),
          dashMetric('Status', prettyLabel(ms.status || '')),
          dashMetric('Expires', ms.expiresAt ? fmtDate(ms.expiresAt, false) : 'No expiry recorded'),
          dashMetric('Days Left', ms.daysLeft === null || ms.daysLeft === undefined ? '—' : ms.daysLeft),
          dashMetric('Amount Due', fmtMoney(ms.dueAmount, 'INR')),
          dashMetric('Visits This Month', m.attendanceThisMonth)
        ]));
        if (ms.daysLeft !== null && ms.daysLeft !== undefined && ms.daysLeft <= 7) {
          html += '<div class="oxy-state ' + (ms.daysLeft < 0 ? 'oxy-state-error' : 'oxy-state-denied') + '">' + (ms.daysLeft < 0 ? 'Your membership has expired.' : 'Your membership expires in ' + ms.daysLeft + ' day' + (ms.daysLeft === 1 ? '' : 's') + '.') + ' Please renew at the front desk or contact your branch.</div>';
        }
        var wp = m.workoutPlan;
        html += '<div class="grid gap-4 lg:grid-cols-2">' +
          card('My Workout Plan', wp ? detailList([['Plan', wp.title], ['Goal', wp.goal || '—'], ['Trainer', wp.trainerName || '—'], ['Runs', (wp.startDate ? fmtDate(wp.startDate, false) : '—') + ' to ' + (wp.endDate ? fmtDate(wp.endDate, false) : 'ongoing')]]) : emptyHtml('No active workout plan yet. Ask your trainer to set one up.')) +
          card('My Progress', lp ? metricGrid([
            dashMetric('Last Measured', fmtDate(lp.measuredDate, false)),
            dashMetric('Weight (kg)', delta('weightKg')),
            dashMetric('BMI', delta('bmi')),
            dashMetric('Body Fat', delta('bodyFatPct', '%'))
          ]) : emptyHtml('No body measurements recorded yet.')) + '</div>';
        html += '<div class="grid gap-4 lg:grid-cols-2">' +
          card('Recent Payments', tableHtml(['Date', 'For', 'Amount', 'Method', 'Status'], (m.payments || []).map(function (p) {
            return [esc(fmtDate(p.date, false)), esc(p.category || ''), esc(fmtMoney(p.finalPaid, 'INR')), esc(p.paymentMethod || ''), statusBadge(String(p.status || '').toLowerCase())];
          }), { empty: 'No payments recorded.' })) +
          card('Recent Visits', tableHtml(['Date', 'Time', 'Status'], (m.recentAttendance || []).map(function (a) {
            return [esc(fmtDate(a.date, false)), esc(a.time || '—'), statusBadge(String(a.status || 'present').toLowerCase())];
          }), { empty: 'No visits recorded yet.' })) + '</div>';
      }
      html += card('Recent PT Invoices', tableHtml(['Invoice', 'Issued', 'Total', 'Balance', 'Status', ''], invRows, { empty: 'No PT invoices yet.' }),
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-invoices">All Invoices</button>');
      return html;
    }

    if (role === 'staff' && d.staff) {
      var s = d.staff;
      html += card('Trainer Workspace', metricGrid([
        dashMetric('Assigned Clients', s.assignedClients),
        dashMetric('Sessions Today', s.sessionsToday),
        dashMetric('Upcoming Sessions', s.sessionsUpcoming),
        dashMetric('Completed This Month', s.completedThisMonth),
        dashMetric('Pending Confirmations', s.pendingConfirmations),
        dashMetric('New Clients Blocked', s.blockedFromNewClients ? 'Yes' : 'No'),
        dashMetric('Assigned Follow-ups', s.assignedFollowups),
        dashMetric('Overdue Follow-ups', s.overdueFollowups),
        dashMetric('My Payslips', s.myPayslips)
      ]), '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="goto" data-section="pt-sessions">My Sessions</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="crm-followups">Follow-ups</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="payroll">My Payslips</button>');
      if (s.blockedFromNewClients) {
        html += '<div class="oxy-state oxy-state-denied">You have PT sessions awaiting confirmation or in dispute. Per business rules, new active client assignments are blocked until those confirmations are resolved or a manager records an approved override.</div>';
      }
      html += card('My Performance This Month', metricGrid([
        dashMetric('Sessions Scheduled', s.sessionsScheduledThisMonth),
        dashMetric('Sessions Completed', s.sessionsCompletedThisMonth),
        dashMetric('Completion Rate', s.completionRate === null || s.completionRate === undefined ? '—' : s.completionRate + '%'),
        dashMetric('Active Workout Plans', s.activeWorkoutPlans),
        dashMetric('Members Without a Plan', s.membersWithoutPlan),
        dashMetric('Progress Records Logged', s.progressRecordsThisMonth)
      ]));
      html += card('My Assigned Members', tableHtml(['Member', 'Since', 'Workout Plan', 'Last Session', 'Last Progress Check'], (s.assignedMembers || []).map(function (a) {
        return [esc(a.memberName || a.memberId), esc(a.startDate ? fmtDate(a.startDate, false) : '—'), Number(a.activePlans) ? badge('Active', 'green') : badge('No plan', 'amber'), esc(a.lastSession ? fmtDate(a.lastSession, false) : '—'), esc(a.lastProgress ? fmtDate(a.lastProgress, false) : '—')];
      }), { empty: 'No members are assigned to you yet.' }));
      html += salesDashHtml(d.sales);
      return html;
    }

    if (role === 'front_desk' && d.frontDesk) {
      var f = d.frontDesk;
      var fdMetrics = [
        dashMetric('New Leads Today', f.newLeadsToday),
        dashMetric('Open Leads', f.openLeads),
        dashMetric('Follow-ups Due Today', f.followupsDueToday),
        dashMetric('Overdue Follow-ups', f.overdueFollowups),
        dashMetric('Total Members', f.totalMembers),
        dashMetric('Sessions Today', f.sessionsToday),
        dashMetric('Pending Session Confirmations', f.pendingSessionConfirmations)
      ];
      if (f.pendingAdmissions !== null && f.pendingAdmissions !== undefined) {
        fdMetrics.push(dashMetric('Pending Admissions', f.pendingAdmissions));
      }
      html += card('Front Desk Overview', metricGrid(fdMetrics), '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="goto" data-section="crm-leads">Open CRM Leads</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="crm-followups">Follow-ups &amp; Calendar</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-sessions">PT Sessions</button>');
      html += salesDashHtml(d.sales);
      return html;
    }

    if (d.platform) {
      var pf = d.platform, tn = pf.tenants || {}, us = pf.usage || {}, jb = pf.jobs || {}, er = pf.errors24h || {}, sec = pf.security24h || {}, ig = pf.integrations || {}, ver = pf.version || {};
      html += card('Platform Health', metricGrid([
        dashMetric('Organisations', (tn.active || 0) + ' active / ' + (tn.total || 0)),
        dashMetric('Suspended', tn.suspended),
        dashMetric('Users', us.users),
        dashMetric('Members', us.members),
        dashMetric('Branches', us.branches),
        dashMetric('Check-ins (24h)', us.checkIns24h),
        dashMetric('Running Version', ver.running || '—'),
        dashMetric('Last Recorded Release', ver.latestRecorded ? ver.latestRecorded.version + ' · ' + fmtDate(ver.latestRecorded.releasedAt, false) : '—')
      ]), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="audit">Logs &amp; Activity</button>');
      html += '<div class="grid gap-4 lg:grid-cols-2">' +
        card('Background Jobs', metricGrid([
          dashMetric('Pending', jb.pending), dashMetric('Failed (all time)', jb.failed), dashMetric('Failed (24h)', jb.failed24h),
          dashMetric('Oldest Pending', jb.oldestPending ? fmtDate(jb.oldestPending) : 'None')
        ])) +
        card('Errors (24h)', metricGrid([
          dashMetric('Audit Failures', er.auditFailures), dashMetric('Email Failures', er.emailFailures),
          dashMetric('WhatsApp Failures', er.whatsappFailures), dashMetric('Workflow Failures', er.workflowFailures)
        ])) +
        card('Security (24h)', metricGrid([
          dashMetric('Failed Sign-ins', sec.failedLogins), dashMetric('Permission Denials', sec.permissionDenied), dashMetric('ROOT Actions', sec.rootActions)
        ])) +
        card('Backup, Demo & Integrations', metricGrid([
          dashMetric('Last Backup', pf.backup ? fmtDate(pf.backup.createdAt) + ' · ' + prettyLabel(pf.backup.status) : 'None recorded'),
          dashMetric('Organisations with Demo Data', (pf.demo || {}).tenantsWithDemoData),
          dashMetric('WhatsApp Configured', ig.whatsappConfigured), dashMetric('Email (SMTP) Configured', ig.smtpConfigured),
          dashMetric('Validated Payment Gateways', ig.paymentGatewaysValidated)
        ])) + '</div>';
    }

    var ov = d.overview || {};
    html += card('Organisation Overview', metricGrid([
      dashMetric('Total Members', ov.totalMembers),
      dashMetric('Active Staff', ov.activeStaff),
      dashMetric('Branches', ov.branchesCount),
      dashMetric('Active PT Assignments', ov.activeAssignments),
      dashMetric('Sessions Today', ov.sessionsToday)
    ]));

    if (d.admin) {
      var ad = d.admin, am = ad.memberships || {}, rv = ad.revenue || {};
      html += card('Memberships & Attendance', metricGrid([
        dashMetric('Active Memberships', am.active),
        dashMetric('Expiring in 7 Days', am.expiringIn7Days),
        dashMetric('Expired', am.expired),
        dashMetric('New Members This Month', am.newThisMonth),
        dashMetric('Check-ins Today', ad.attendanceToday),
        dashMetric('Check-ins This Month', ad.attendanceThisMonth)
      ]), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="memberships">Memberships</button>');
      html += card('Revenue & Profitability (this month)', metricGrid([
        dashMetric('Membership & Fee Collections', fmtMoney(rv.feesThisMonth, 'INR')),
        dashMetric('Retail Sales', fmtMoney(rv.retailThisMonth, 'INR')),
        dashMetric('Ledger Income', fmtMoney(rv.ledgerIncomeThisMonth, 'INR')),
        dashMetric('Ledger Outgoing', fmtMoney(rv.ledgerOutgoingThisMonth, 'INR')),
        dashMetric('Approved Expenses', fmtMoney(rv.expensesThisMonth, 'INR')),
        dashMetric('Net (Ledger)', fmtMoney(rv.netThisMonth, 'INR')),
        dashMetric('Outstanding Member Dues', fmtMoney(rv.outstandingFees, 'INR'))
      ]));
      var bp = ad.branchPerformance || [];
      html += '<div class="grid gap-4 lg:grid-cols-2">' +
        card('Branch Revenue This Month', barListHtml(bp, function (b) { return b.name; }, function (b) { return b.revenue; }, function (v) { return fmtMoney(v, 'INR'); })) +
        card('Branch Performance', tableHtml(['Branch', 'Members', 'New Leads', 'Conversions', 'Check-ins'], bp.map(function (b) {
          return [esc(b.name), esc(b.members), esc(b.newLeads), esc(b.conversions), esc(b.checkIns)];
        }), { empty: 'No branches in scope.' })) + '</div>';
      html += '<div class="grid gap-4 lg:grid-cols-2">' +
        card('Recent Leads', tableHtml(['Lead', 'Status', 'Owner', 'Created'], (ad.recentLeads || []).map(function (l) {
          return [esc(l.name) + '<div class="text-[10px] text-slate-500">' + esc(l.enquiryId || '') + ' · ' + esc(l.branchId || '') + '</div>', statusBadge(l.status || 'new'), esc(l.assignedName || '—'), esc(fmtDate(l.createdAt))];
        }), { empty: 'No leads yet.' })) +
        card('Recent Activity', tableHtml(['When', 'Who', 'What'], (ad.recentActivity || []).map(function (a) {
          return [esc(fmtDate(a.createdAt)), esc(a.actorName || a.actorUsername || 'system'), esc(a.summary || a.action)];
        }), { empty: 'No recent activity.' }), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="audit">All logs</button>') + '</div>';
    }
    if (d.sales) html += salesDashHtml(d.sales);

    if (d.crm) {
      var c = d.crm;
      html += card('CRM Pipeline', metricGrid([
        dashMetric('Total Leads', c.totalLeads),
        dashMetric('Open Leads', c.openLeads),
        dashMetric('Won Leads', c.wonLeads),
        dashMetric('Lost Leads', c.lostLeads),
        dashMetric('Pipeline Value', fmtMoney(c.pipelineValue, 'INR')),
        dashMetric('Pending Follow-ups', c.pendingFollowups),
        dashMetric('Overdue Follow-ups', c.overdueFollowups),
        dashMetric('Handovers Pending Approval', c.handoversPendingApproval)
      ]), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="crm-leads">Leads</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="crm-reports">CRM Reports</button>');
    }
    if (d.pt) {
      var p = d.pt;
      html += card('Personal Training Workflow', metricGrid([
        dashMetric('Active Assignments', p.activeAssignments),
        dashMetric('Sessions Today', p.sessionsToday),
        dashMetric('Pending Confirmations', p.pendingConfirmations),
        dashMetric('Disputed Sessions', p.disputedSessions),
        dashMetric('Escalated Sessions', p.escalatedSessions),
        dashMetric('Completed Sessions', p.completedSessions)
      ]), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-sessions">PT Sessions</button>');
    }
    if (d.finance) {
      var fin = d.finance;
      html += card('Customer Invoices', metricGrid([
        dashMetric('Invoiced Total', fmtMoney(fin.customerInvoicesTotal, 'INR')),
        dashMetric('Collected', fmtMoney(fin.customerInvoicesCollected, 'INR')),
        dashMetric('Outstanding', fmtMoney(fin.customerInvoicesOutstanding, 'INR')),
        dashMetric('Invoice Count', fin.customerInvoiceCount),
        dashMetric('Unpaid Invoices', fin.unpaidInvoiceCount)
      ]), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="invoices">Open Customer Invoices</button>');
    }
    if (d.ptFinance) {
      var ptf = d.ptFinance;
      html += card('PT Finance', metricGrid([
        dashMetric('PT Client Revenue', fmtMoney(ptf.clientInvoiceRevenue, 'INR')),
        dashMetric('Collected', fmtMoney(ptf.clientInvoiceCollected, 'INR')),
        dashMetric('Outstanding', fmtMoney(ptf.clientInvoiceOutstanding, 'INR')),
        dashMetric('Settlements Pending', fmtMoney(ptf.trainerSettlementsPending, 'INR')),
        dashMetric('Settlements Approved', fmtMoney(ptf.trainerSettlementsApproved, 'INR')),
        dashMetric('Settlements Paid', fmtMoney(ptf.trainerSettlementsPaid, 'INR'))
      ]), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-finance">PT Finance</button>');
    }
    if (d.payroll) {
      var pr = d.payroll;
      var lp = pr.latestPeriod;
      html += card('Payroll', metricGrid([
        dashMetric('Latest Period', lp ? (lp.month + ' · ' + prettyLabel(lp.status || '')) : 'None'),
        dashMetric('Approved/Paid Net', fmtMoney(pr.totalPayrollNetLastApproved, 'INR')),
        dashMetric('Payslips Generated', pr.payslipsGenerated),
        dashMetric('Profiles Configured', pr.profilesConfigured)
      ]), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="payroll">Payroll</button>');
    }
    if (d.audit) {
      var a = d.audit;
      html += card('Audit & Security', metricGrid([
        dashMetric('Events (24h)', a.recentEvents24h),
        dashMetric('Failed Logins (24h)', a.failedLogins24h),
        dashMetric('Total Events', a.totalEvents)
      ]), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="audit">Audit Explorer</button>');
    }
    if (d.customPermissions) {
      var mods = Object.keys(d.customPermissions || {});
      html += card('Custom Role Permissions', '<div class="text-xs text-slate-600">' + (mods.length
        ? mods.map(function (mod) {
            var acts = d.customPermissions[mod];
            return '<div class="mb-1"><span class="font-semibold text-slate-800">' + esc(prettyLabel(mod)) + ':</span> ' + esc(Array.isArray(acts) ? acts.join(', ') : String(acts)) + '</div>';
          }).join('')
        : 'No granular permissions granted to this custom role yet.') + '</div>');
    }
    return html;
  }

  /* =====================================================================
   * 2. CRM: Leads list, detail, ownership/handover, follow-ups, attachments
   * ===================================================================== */
  var LEAD_STATUSES = ['new', 'contacted', 'qualified', 'proposal', 'negotiation', 'follow_up', 'converted', 'won', 'lost', 'unqualified', 'archived'];
  var LEAD_STAGES = ['new', 'contacted', 'qualified', 'proposal', 'negotiation', 'follow_up', 'converted', 'won', 'lost', 'unqualified', 'archived'];
  var LEAD_PRIORITIES = ['low', 'normal', 'high', 'urgent'];
  var LEAD_QUAL = ['unqualified', 'cold', 'warm', 'hot', 'qualified', 'disqualified'];
  var HANDOVER_TYPES = [
    { value: 'manual', label: 'Manual reassignment' },
    { value: 'permanent', label: 'Permanent transfer' },
    { value: 'leave', label: 'Leave-based temporary' },
    { value: 'absence', label: 'Absence temporary' },
    { value: 'manager_approved', label: 'Manager approved' },
    { value: 'team', label: 'Team assignment' },
    { value: 'workload_auto', label: 'Workload / availability auto' },
    { value: 'auto_return', label: 'Auto-return' }
  ];

  function crmLeadQuery(filters) {
    return qs({
      q: filters.q,
      status: filters.status,
      priority: filters.priority,
      qualificationStatus: filters.qualificationStatus,
      archived: filters.archived,
      page: filters.page || 1,
      limit: 50,
      branch: activeBranchFilter() || 'all'
    });
  }

  async function renderCrmLeads() {
    if (ENT.selected.leadId) return renderLeadDetail(ENT.selected.leadId);
    var f = getFilter('crmLeads', { q: '', status: '', priority: '', qualificationStatus: '', page: 1 });
    var results = await Promise.all([
      entApi('/enterprise/crm/leads' + crmLeadQuery(f)),
      entApi('/enterprise/crm/saved-views').catch(function () { return { savedViews: [] }; })
    ]);
    var res = results[0];
    var views = (results[1] && results[1].savedViews) || [];
    var leads = res.leads || [];
    var total = n(res.total, leads.length);
    var page = n(res.page, 1);
    var limit = n(res.limit, 50);
    var totalPages = Math.max(1, Math.ceil(total / limit));
    var nextFollowupLabel = function (l) { return l.nextFollowUpAt ? fmtDate(l.nextFollowUpAt) : '—'; };

    var html = pageHeader('CRM Leads', 'Search, qualify, assign, hand over and follow up leads with full ownership history.',
      '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="crmLeadNew"><span class="material-symbols-outlined text-sm">add</span> New Lead</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmImport"><span class="material-symbols-outlined text-sm">upload</span> Import</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmLeadExport"><span class="material-symbols-outlined text-sm">download</span> Export CSV</button>');

    var statusOpts = [{ value: '', label: 'All statuses' }].concat(LEAD_STATUSES.map(function (s) { return { value: s, label: prettyLabel(s) }; }));
    var priOpts = [{ value: '', label: 'All priorities' }].concat(LEAD_PRIORITIES.map(function (p) { return { value: p, label: prettyLabel(p) }; }));
    var qualOpts = [{ value: '', label: 'Any qualification' }].concat(LEAD_QUAL.map(function (q) { return { value: q, label: prettyLabel(q) }; }));

    html += card('Filters & Saved Views', '' +
      '<form data-ent-form="crmLeadsFilter" class="oxy-form-grid">' +
        field('Search', inputHtml('q', f.q, { placeholder: 'Name, phone, email, lead ID' })) +
        field('Status', selectHtml('status', statusOpts, f.status)) +
        field('Priority', selectHtml('priority', priOpts, f.priority)) +
        field('Qualification', selectHtml('qualificationStatus', qualOpts, f.qualificationStatus)) +
        '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmLeadsClear">Clear</button></div>' +
      '</form>' +
      '<div class="oxy-form-grid mt-3">' +
        field('Saved view', selectHtml('savedViewId', [{ value: '', label: 'Select a saved view…' }].concat(views.map(function (v) { return { value: v.id, label: v.name + (v.isShared ? ' (shared)' : '') }; })), '')) +
        '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmApplySavedView">Apply View</button>' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmSaveView">Save Current View</button>' +
          '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmDeleteSavedView">Delete Selected View</button>' +
        '</div>' +
      '</div>');

    // Bulk action form wrapping table
    var canHandover = entCan('crm_handover', 'create');
    var bulkBar = '<div class="oxy-form-grid mb-3">' +
      field('Bulk action', selectHtml('action', [
        { value: 'stage', label: 'Change stage' },
        { value: 'priority', label: 'Change priority' },
        { value: 'tag', label: 'Add/remove tag' },
        { value: 'assign', label: 'Assign / handover' },
        { value: 'reassign', label: 'Reassign' },
        { value: 'transfer', label: 'Transfer' },
        { value: 'archive', label: 'Archive' }
      ], 'stage')) +
      field('New stage', selectHtml('stage', [{ value: '', label: '—' }].concat(LEAD_STAGES.map(function (s) { return { value: s, label: prettyLabel(s) }; })), '')) +
      field('Priority', selectHtml('priority', [{ value: '', label: '—' }].concat(LEAD_PRIORITIES.map(function (p) { return { value: p, label: prettyLabel(p) }; })), '')) +
      field('Tag', inputHtml('tag', '', { placeholder: 'Tag name' })) +
      field('Tag op', selectHtml('tagOp', [{ value: 'add', label: 'Add tag' }, { value: 'remove', label: 'Remove tag' }], 'add')) +
      field('To owner', selectHtml('toOwnerId', userOptions('', { crmOnly: true }), '')) +
      field('Handover type', selectHtml('handoverType', HANDOVER_TYPES, 'manual')) +
      field('Reason', inputHtml('reason', '', { placeholder: 'Reason for reassignment' })) +
      '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm"' + (canHandover ? '' : ' data-ent-bulk-any="1"') + '>Run Bulk Action</button></div>' +
    '</div>';

    var rowsHtml = '';
    if (!leads.length) {
      rowsHtml = '<div class="oxy-state">No leads match the current filters. Adjust the filters or create a new lead.</div>';
    } else {
      rowsHtml = '<div class="oxy-table-wrap"><table class="oxy-table"><thead><tr>' +
        '<th style="width:32px"><input type="checkbox" aria-label="Select all leads" id="oxy-crm-select-all"></th>' +
        '<th>Lead</th><th>Contact</th><th>Source / Interest</th><th>Status</th><th>Priority</th><th>Owner</th><th>Next Follow-up</th><th></th>' +
        '</tr></thead><tbody>' + leads.map(function (l) {
          var owner = l.currentOwnerName || l.assignedName || l.assignedTo || 'Unassigned';
          var tags = '';
          try {
            var t = l.tagsJson ? JSON.parse(l.tagsJson) : (Array.isArray(l.tags) ? l.tags : []);
            if (Array.isArray(t) && t.length) tags = '<div class="mt-1 flex flex-wrap gap-1">' + t.map(function (x) { return badge(x, 'purple'); }).join('') + '</div>';
          } catch (e) {}
          return '<tr>' +
            '<td><input type="checkbox" name="enquiryIds" value="' + esc(l.id) + '" aria-label="Select lead ' + esc(l.name || l.enquiryId) + '"></td>' +
            '<td><button type="button" class="font-semibold text-red-600 hover:underline text-left" data-ent-action="crmLeadOpen" data-id="' + esc(l.id) + '">' + esc(l.name || 'Unnamed lead') + '</button>' +
              '<div class="text-[10px] text-slate-500 font-mono">' + esc(l.enquiryId || shortId(l.id)) + '</div>' + tags + '</td>' +
            '<td>' + esc(l.phone || '—') + '<div class="text-[10px] text-slate-500">' + esc(l.email || '') + '</div></td>' +
            '<td>' + esc(l.source || '—') + '<div class="text-[10px] text-slate-500">' + esc(l.interest || '') + '</div></td>' +
            '<td>' + statusBadge(l.status || 'new') + '<div class="text-[10px] text-slate-500 mt-0.5">' + esc(prettyLabel(l.stage || l.status || '')) + '</div></td>' +
            '<td>' + statusBadge(l.priority || 'normal') + '<div class="text-[10px] text-slate-500 mt-0.5">Score ' + esc(l.score || 0) + '</div></td>' +
            '<td>' + esc(owner) + '<div class="text-[10px] text-slate-500">' + esc(fmtMoney(l.estimatedValue || 0, 'INR')) + '</div></td>' +
            '<td>' + esc(nextFollowupLabel(l)) + '</td>' +
            '<td><div class="oxy-row-actions"><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmLeadOpen" data-id="' + esc(l.id) + '">Open</button></div></td>' +
          '</tr>';
        }).join('') + '</tbody></table></div>';
    }

    var pager = '<div class="flex items-center justify-between gap-2 mt-3 flex-wrap text-xs text-slate-600">' +
      '<span>Showing ' + (leads.length ? ((page - 1) * limit + 1) : 0) + '–' + ((page - 1) * limit + leads.length) + ' of ' + total + ' leads</span>' +
      '<div class="oxy-row-actions">' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmLeadsPage" data-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>Previous</button>' +
        '<span class="px-2 py-1">Page ' + page + ' / ' + totalPages + '</span>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmLeadsPage" data-page="' + (page + 1) + '"' + (page >= totalPages ? ' disabled' : '') + '>Next</button>' +
      '</div></div>';

    html += card('Leads (' + total + ')',
      (canHandover ? '' : '<div class="text-[11px] text-amber-700 mb-2">Stage, priority, tag and archive bulk actions are available; reassignment requires CRM handover permission.</div>') +
      '<form data-ent-form="crmBulk" id="oxy-crm-bulk-form">' + bulkBar + rowsHtml + '</form>' + pager,
      '');

    if (typeof window.labelResponsiveTables === 'function') setTimeout(function () { try { window.labelResponsiveTables(document.getElementById('view-enterprise')); } catch (e) {} }, 30);
    // Wire select-all after render (section.afterRender or direct timeout)
    setTimeout(function () {
      var all = document.getElementById('oxy-crm-select-all');
      if (all) {
        all.addEventListener('change', function () {
          var form = document.getElementById('oxy-crm-bulk-form');
          if (!form) return;
          form.querySelectorAll('input[name="enquiryIds"]').forEach(function (cb) { cb.checked = all.checked; });
        });
      }
    }, 30);
    return html;
  }

  FORMS.crmLeadsFilter = function (form) {
    var v = formValues(form);
    var f = getFilter('crmLeads', {});
    f.q = v.q || '';
    f.status = v.status || '';
    f.priority = v.priority || '';
    f.qualificationStatus = v.qualificationStatus || '';
    f.page = 1;
    return loadSection('crm-leads');
  };

  ACTIONS.crmLeadsClear = function () {
    ENT.filters.crmLeads = { q: '', status: '', priority: '', qualificationStatus: '', page: 1 };
    return loadSection('crm-leads');
  };

  ACTIONS.crmLeadsPage = function (ds) {
    var f = getFilter('crmLeads', {});
    f.page = Math.max(1, parseInt(ds.page, 10) || 1);
    return loadSection('crm-leads');
  };

  ACTIONS.crmLeadOpen = function (ds) {
    if (!ds.id) return;
    ENT.selected.leadId = ds.id;
    return loadSection('crm-leads');
  };

  ACTIONS.crmLeadBack = function () {
    ENT.selected.leadId = null;
    return loadSection('crm-leads');
  };

  ACTIONS.crmApplySavedView = function () {
    var sel = document.querySelector('#oxy-ent-content select[name="savedViewId"]');
    var id = sel ? sel.value : '';
    if (!id) { notify('Select a saved view first.', 'error'); return; }
    return entApi('/enterprise/crm/saved-views').then(function (res) {
      var view = (res.savedViews || []).filter(function (v) { return String(v.id) === String(id); })[0];
      if (!view) throw new Error('Saved view not found.');
      var f = view.filters || {};
      ENT.filters.crmLeads = {
        q: f.q || '', status: f.status || '', priority: f.priority || '',
        qualificationStatus: f.qualificationStatus || '', page: 1
      };
      return loadSection('crm-leads');
    });
  };

  ACTIONS.crmSaveView = function () {
    var f = getFilter('crmLeads', {});
    entOpenModal({
      title: 'Save current view',
      html: '<div class="oxy-form-grid">' +
        field('View name', inputHtml('name', '', { placeholder: 'e.g. My hot leads', required: true })) +
        '<div class="flex items-end">' + checkboxHtml('isShared', false, 'Share with team') + '</div>' +
      '</div>' +
      '<div class="text-[11px] text-slate-500">Saves the active search, status, priority and qualification filters.</div>',
      submitText: 'Save view',
      onSubmit: function (vals) {
        return entApi('/enterprise/crm/saved-views', {
          method: 'POST',
          body: {
            name: vals.name,
            isShared: !!vals.isShared,
            filters: { q: f.q, status: f.status, priority: f.priority, qualificationStatus: f.qualificationStatus }
          }
        }).then(function () { notify('Saved view created.'); return loadSection('crm-leads'); });
      }
    });
  };

  ACTIONS.crmDeleteSavedView = function () {
    var sel = document.querySelector('#oxy-ent-content select[name="savedViewId"]');
    var id = sel ? sel.value : '';
    if (!id) { notify('Select a saved view first.', 'error'); return; }
    return confirmAction('Delete the selected saved view?').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/saved-views/' + encodeURIComponent(id), { method: 'DELETE' }).then(function () {
        notify('Saved view deleted.');
        return loadSection('crm-leads');
      });
    });
  };

  ACTIONS.crmLeadExport = function () {
    var f = getFilter('crmLeads', {});
    return entDownload('/enterprise/crm/leads/export' + qs({
      q: f.q, status: f.status, branch: activeBranchFilter() || 'all'
    }), 'oxyfit_crm_leads.csv').then(function (name) { notify('Exported ' + name); });
  };

  ACTIONS.crmLeadNew = function () {
    entOpenModal({
      title: 'New CRM Lead',
      subtitle: 'Duplicate detection runs automatically on phone and email.',
      wide: true,
      html: '<div class="oxy-form-grid">' +
        field('Full name *', inputHtml('name', '', { required: true })) +
        field('Phone', inputHtml('phone', '', { placeholder: '10-digit phone' })) +
        field('Email', inputHtml('email', '', { type: 'email' })) +
        field('Source', inputHtml('source', 'walk_in', { placeholder: 'walk_in / website / referral' })) +
        field('Interest', inputHtml('interest', '', { placeholder: 'e.g. Personal Training' })) +
        field('Priority', selectHtml('priority', LEAD_PRIORITIES, 'normal')) +
        field('Assigned owner', selectHtml('ownerUserId', userOptions('', { crmOnly: true, placeholder: 'Me (default)' }), '')) +
        field('Estimated value', inputHtml('estimatedValue', '', { type: 'number', min: 0, step: '0.01' })) +
        field('Stage', selectHtml('stage', LEAD_STAGES, 'new')) +
        field('Qualification', selectHtml('qualificationStatus', LEAD_QUAL, 'warm')) +
        field('Campaign', inputHtml('campaign', '')) +
        field('Tags (comma separated)', inputHtml('tags', '', { placeholder: 'hot, followup' })) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
        field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
        '<div class="flex items-end">' + checkboxHtml('confirmDuplicate', false, 'Create even if a duplicate is found') + '</div>' +
      '</div>',
      submitText: 'Create lead',
      onSubmit: function (vals) {
        var body = {
          name: (vals.name || '').trim(),
          phone: (vals.phone || '').trim(),
          email: (vals.email || '').trim(),
          source: (vals.source || '').trim(),
          interest: (vals.interest || '').trim(),
          priority: vals.priority || 'normal',
          stage: vals.stage || 'new',
          qualificationStatus: vals.qualificationStatus || '',
          estimatedValue: vals.estimatedValue ? n(vals.estimatedValue, 0) : 0,
          campaign: (vals.campaign || '').trim(),
          tags: (vals.tags || '').split(',').map(function (x) { return x.trim(); }).filter(Boolean),
          notes: (vals.notes || '').trim(),
          branchId: vals.branchId || undefined,
          ownerUserId: vals.ownerUserId || undefined,
          confirmDuplicate: !!vals.confirmDuplicate
        };
        if (!body.name) throw new Error('Lead name is required.');
        return entApi('/enterprise/crm/leads', { method: 'POST', body: body }).then(function (res) {
          notify('Lead created: ' + ((res.enquiry && (res.enquiry.enquiryId || res.enquiry.id)) || ''));
          ENT.selected.leadId = res.enquiry ? res.enquiry.id : null;
          return loadSection('crm-leads');
        }).catch(function (err) {
          if (err && err.data && err.data.duplicate) {
            var dups = err.data.duplicates || [];
            var info = dups.map(function (d) {
              return (d.name || '') + ' · ' + (d.phone || '') + ' · ' + (d.email || '') + (d.enquiryId ? ' (' + d.enquiryId + ')' : '');
            }).join('\n');
            throw new Error('Possible duplicate lead(s) found:\n' + info + '\nTick "Create even if a duplicate is found" to override.');
          }
          throw err;
        });
      }
    });
  };

  FORMS.crmBulk = function (form) {
    var vals = formValues(form);
    var ids = Array.prototype.slice.call(form.querySelectorAll('input[name="enquiryIds"]:checked')).map(function (cb) { return cb.value; });
    if (!ids.length) { notify('Select at least one lead.', 'error'); return; }
    var action = vals.action || '';
    var body = { action: action, enquiryIds: ids };
    if (action === 'stage') {
      if (!vals.stage) { notify('Select a target stage.', 'error'); return; }
      body.stage = vals.stage;
    } else if (action === 'priority') {
      if (!vals.priority) { notify('Select a priority.', 'error'); return; }
      body.priority = vals.priority;
    } else if (action === 'tag') {
      if (!vals.tag) { notify('Enter a tag.', 'error'); return; }
      body.tag = vals.tag; body.tagOp = vals.tagOp || 'add';
    } else if (['assign', 'reassign', 'transfer', 'owner'].indexOf(action) !== -1) {
      if (!vals.toOwnerId) { notify('Select the target owner.', 'error'); return; }
      if (!vals.reason || vals.reason.trim().length < 3) { notify('A handover reason is required.', 'error'); return; }
      body.toOwnerId = vals.toOwnerId;
      body.handoverType = vals.handoverType || 'manual';
      body.reason = vals.reason.trim();
    }
    return entApi('/enterprise/crm/bulk', { method: 'POST', body: body }).then(function (res) {
      var msg = 'Bulk ' + action + ': ' + (res.processed || 0) + ' processed';
      if (res.failed) msg += ', ' + res.failed + ' failed';
      notify(msg, res.failed ? 'warning' : 'success');
      if (res.failures && res.failures.length) {
        var first = res.failures.slice(0, 5).map(function (x) { return (x.id || '') + ': ' + (x.error || ''); }).join('\n');
        if (typeof window.showCustomAlert === 'function') window.showCustomAlert({ title: 'Bulk action failures', message: first, type: 'warning' });
      }
      return loadSection('crm-leads');
    });
  };

  ACTIONS.crmImport = function () {
    entOpenModal({
      title: 'Import CRM Leads',
      subtitle: 'Paste CSV rows with a header row (name, phone, email, source, interest, priority, notes, branch, assignedTo).',
      wide: true,
      html: '<div class="oxy-field"><label>CSV data</label>' + textareaHtml('csv', 'name,phone,email,source,interest,priority,notes\n', { rows: 8, placeholder: 'name,phone,email,source,interest' }) + '</div>' +
        '<div class="mt-2">' + checkboxHtml('allowDuplicates', false, 'Allow duplicate leads') + '</div>',
      submitText: 'Import leads',
      onSubmit: function (vals) {
        if (!vals.csv || !vals.csv.trim()) throw new Error('Paste CSV rows to import.');
        return entApi('/enterprise/crm/import', { method: 'POST', body: { csv: vals.csv, allowDuplicates: !!vals.allowDuplicates } }).then(function (res) {
          var msg = 'Import complete: ' + (res.created || 0) + ' created, ' + (res.skipped || 0) + ' skipped.';
          if (res.errors && res.errors.length) {
            msg += '\n' + res.errors.slice(0, 5).map(function (e) { return 'Row ' + e.row + ': ' + e.error; }).join('\n');
          }
          if (typeof window.showCustomAlert === 'function') window.showCustomAlert({ title: 'Import result', message: msg, type: (res.skipped ? 'warning' : 'success') });
          return loadSection('crm-leads');
        });
      }
    });
  };

  async function renderLeadDetail(leadId) {
    var res = await entApi('/enterprise/crm/leads/' + encodeURIComponent(leadId) + '/detail');
    var enq = res.enquiry || {};
    var own = res.ownership || {};
    var followups = res.followups || [];
    var activities = res.activities || [];
    var attachments = res.attachments || [];
    var handovers = res.handovers || [];
    var customFields = res.customFields || [];

    var html = pageHeader(enq.name || 'Lead detail',
      (enq.enquiryId || shortId(enq.id)) + ' · ' + prettyLabel(enq.status || 'new') + ' · Owner: ' + (own.currentOwnerName || enq.currentOwnerName || enq.assignedName || 'Unassigned'),
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmLeadBack"><span class="material-symbols-outlined text-sm">arrow_back</span> Back to leads</button>');

    html += '<div class="grid grid-cols-1 lg:grid-cols-2 gap-4">';
    html += card('Lead Details', detailList([
      ['Lead ID', enq.enquiryId],
      ['Name', enq.name],
      ['Phone', enq.phone],
      ['Email', enq.email],
      ['Source', enq.source],
      ['Interest', enq.interest],
      ['Status', statusBadge(enq.status), true],
      ['Stage', enq.stage || enq.status],
      ['Priority', statusBadge(enq.priority || 'normal'), true],
      ['Qualification', enq.qualificationStatus],
      ['Score', enq.score],
      ['Estimated Value', fmtMoney(enq.estimatedValue, 'INR')],
      ['Branch', enq.branchId],
      ['Next Follow-up', enq.nextFollowUpAt ? fmtDate(enq.nextFollowUpAt) : '—'],
      ['Created', fmtDate(enq.createdAt)],
      ['Lost / Closed reason', enq.lostReason || enq.closedReason || '']
    ]));

    html += card('Ownership', detailList([
      ['Original Owner', own.originalOwnerName || own.originalOwnerId || '—'],
      ['Current Responsible', own.currentOwnerName || own.currentOwnerId || '—'],
      ['Temporary Assignee', own.temporaryAssigneeName || own.temporaryAssigneeId || '—'],
      ['Actual Follower', own.actualFollowerName || own.actualFollowerId || '—'],
      ['Actual Closer', own.actualCloserName || own.actualCloserId || '—'],
      ['Team', own.teamName || own.teamId || '—'],
      ['Handover Type', prettyLabel(own.handoverType || 'permanent')],
      ['Started', own.startDate ? fmtDate(own.startDate, false) : '—'],
      ['Auto-return at', own.autoReturnAt ? fmtDate(own.autoReturnAt) : '—'],
      ['Approval', own.approvalStatus ? statusBadge(own.approvalStatus) : '—', true]
    ]) + '<div class="text-[11px] text-slate-500 mt-2">Ownership history is append-only. The actual closer is preserved for performance and commission reporting even after reassignment.</div>');
    html += '</div>';

    // Patch form
    var cfHtml = '';
    if (customFields.length) {
      cfHtml = '<div class="pt-2 border-t border-slate-100"><div class="text-[11px] font-bold text-slate-600 mb-1">Custom Fields</div><div class="oxy-form-grid">' +
        customFields.map(function (cf) {
          var stored = {};
          try { stored = typeof enq.customFields === 'object' && enq.customFields ? enq.customFields : (JSON.parse(enq.customFieldsJson || '{}') || {}); } catch (e) {}
          var val = stored && stored[cf.fieldKey] !== undefined ? stored[cf.fieldKey] : '';
          if (cf.fieldType === 'select' || cf.fieldType === 'dropdown') {
            var opts = [];
            try { opts = typeof cf.options === 'string' ? JSON.parse(cf.options || '[]') : (cf.options || []); } catch (e) { opts = []; }
            return '<div class="oxy-field"><label>' + esc(cf.label || cf.fieldKey) + '</label><select class="oxy-select" data-cf-key="' + esc(cf.fieldKey) + '" name="cf_' + esc(cf.fieldKey) + '"><option value="">—</option>' + (opts || []).map(function (o) { return '<option value="' + esc(o) + '"' + (String(o) === String(val) ? ' selected' : '') + '>' + esc(o) + '</option>'; }).join('') + '</select></div>';
          }
          return field(cf.label || cf.fieldKey, '<input class="oxy-input" data-cf-key="' + esc(cf.fieldKey) + '" name="cf_' + esc(cf.fieldKey) + '" value="' + esc(val) + '">');
        }).join('') + '</div></div>';
    }

    var patchForm = '<form data-ent-form="crmLeadPatch" class="space-y-3">' +
      '<input type="hidden" name="enquiryId" value="' + esc(enq.id) + '">' +
      '<div class="oxy-form-grid">' +
        field('Name', inputHtml('name', enq.name || '')) +
        field('Phone', inputHtml('phone', enq.phone || '')) +
        field('Email', inputHtml('email', enq.email || '', { type: 'email' })) +
        field('Source', inputHtml('source', enq.source || '')) +
        field('Interest', inputHtml('interest', enq.interest || '')) +
        field('Status', selectHtml('status', LEAD_STATUSES, enq.status || 'new')) +
        field('Stage', selectHtml('stage', LEAD_STAGES, enq.stage || enq.status || 'new')) +
        field('Priority', selectHtml('priority', LEAD_PRIORITIES, enq.priority || 'normal')) +
        field('Qualification', selectHtml('qualificationStatus', LEAD_QUAL, enq.qualificationStatus || '')) +
        field('Estimated value', inputHtml('estimatedValue', enq.estimatedValue || 0, { type: 'number', min: 0, step: '0.01' })) +
        field('Score (0-100)', inputHtml('score', enq.score || 0, { type: 'number', min: 0, max: 100 })) +
        field('Next follow-up', inputHtml('nextFollowUpAt', fmtDateTimeLocal(enq.nextFollowUpAt), { type: 'datetime-local' })) +
        field('Closed / lost reason', inputHtml('lostReason', enq.lostReason || enq.closedReason || '')) +
        field('Notes', textareaHtml('notes', enq.notes || '', { rows: 2 }), true) +
      '</div>' + cfHtml +
      '<div class="oxy-row-actions">' +
        '<button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save changes</button>' +
        '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmLeadArchive" data-id="' + esc(enq.id) + '">Archive lead</button>' +
      '</div>' +
    '</form>';
    html += card('Update Lead', patchForm);

    // Handover form
    var handoverForm = '<form data-ent-form="crmLeadHandover" class="space-y-3">' +
      '<input type="hidden" name="enquiryId" value="' + esc(enq.id) + '">' +
      '<div class="oxy-form-grid">' +
        field('To owner', selectHtml('toOwnerId', userOptions('', { crmOnly: true }), '')) +
        field('Handover type', selectHtml('handoverType', HANDOVER_TYPES, 'manual')) +
        field('Temporary assignee', selectHtml('temporaryAssigneeId', userOptions('', { crmOnly: true, placeholder: 'None' }), '')) +
        field('Team', inputHtml('teamId', own.teamId || '', { placeholder: 'Optional team ID' })) +
        field('Auto-return at', inputHtml('autoReturnAt', '', { type: 'datetime-local' })) +
        field('Reason *', inputHtml('reason', '', { placeholder: 'Why is this lead being reassigned?' })) +
        '<div class="flex items-end">' + checkboxHtml('requiresApproval', false, 'Requires manager approval') + '</div>' +
        '<div class="flex items-end">' + checkboxHtml('unassign', false, 'Unassign lead') + '</div>' +
      '</div>' +
      '<div class="text-[11px] text-slate-500">Follow-ups are realigned to the new owner automatically. Pending future work is preserved; history is never overwritten. Temporary handovers auto-return only to an available owner.</div>' +
      '<button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Submit handover</button>' +
    '</form>';
    html += card('Reassign / Handover', handoverForm);

    // Follow-ups
    var fuRows = followups.map(function (fu) {
      return [
        esc(fu.dueAt ? fmtDate(fu.dueAt) : '—'),
        esc(fu.channel || 'call') + '<div class="text-[10px] text-slate-500">' + esc(fu.notes || '') + '</div>',
        esc(fu.assignedName || fu.assignedTo || '—'),
        statusBadge(fu.status || 'pending'),
        fu.status === 'pending' || fu.status === 'rescheduled'
          ? '<button type="button" class="oxy-btn oxy-btn-success oxy-btn-sm" data-ent-action="crmFollowupComplete" data-id="' + esc(fu.id) + '" data-lead="' + esc(enq.id) + '">Complete</button>'
          : (fu.outcome ? esc(fu.outcome) : (fu.completedAt ? esc(fmtDate(fu.completedAt)) : '—'))
      ];
    });
    var addFollowupForm = '<form data-ent-form="crmLeadAddFollowup" class="oxy-form-grid mb-3">' +
      '<input type="hidden" name="enquiryId" value="' + esc(enq.id) + '">' +
      field('Due at *', inputHtml('dueAt', fmtDateTimeLocal(new Date(Date.now() + 3600000)), { type: 'datetime-local', required: true })) +
      field('Assign to', selectHtml('assignedTo', userOptions(own.currentOwnerId || '', { crmOnly: true, placeholder: 'Current owner' }), own.currentOwnerId || '')) +
      field('Priority', selectHtml('priority', LEAD_PRIORITIES, 'normal')) +
      field('Channel', selectHtml('channel', ['call', 'meeting', 'email', 'whatsapp', 'visit', 'task'], 'call')) +
      field('Notes', inputHtml('notes', '', { placeholder: 'Follow-up notes' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Add follow-up</button></div>' +
    '</form>';
    html += card('Follow-ups (' + followups.length + ')', addFollowupForm + tableHtml(['Due', 'Channel / Notes', 'Assigned', 'Status', 'Action'], fuRows, { empty: 'No follow-ups scheduled for this lead yet.' }));

    // Activities
    var actForm = '<form data-ent-form="crmLeadAddActivity" class="oxy-form-grid mb-3">' +
      '<input type="hidden" name="enquiryId" value="' + esc(enq.id) + '">' +
      field('Type', selectHtml('activityType', ['call', 'meeting', 'email', 'whatsapp', 'note', 'task', 'comment'], 'note')) +
      field('Subject', inputHtml('subject', '', { placeholder: 'Short summary' })) +
      field('Due at', inputHtml('dueAt', '', { type: 'datetime-local' })) +
      field('Visibility', selectHtml('visibility', ['team', 'private', 'managers'], 'team')) +
      '<div class="flex items-end">' + checkboxHtml('completed', true, 'Completed now') + '</div>' +
      field('Note', textareaHtml('note', '', { rows: 2 }), true) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Log activity</button></div>' +
    '</form>';
    var timeline = timelineHtml(activities, function (a) {
      return '<div class="font-semibold text-slate-800">' + esc(prettyLabel(a.activityType || a.type || 'activity')) + ' — ' + esc(a.subject || '') + ' ' + statusBadge(a.status || (a.completed ? 'completed' : 'pending')) + '</div>' +
        (a.note ? '<div class="text-slate-600 mt-0.5">' + esc(a.note) + '</div>' : '') +
        '<div class="text-[10px] text-slate-400">By ' + esc(a.actorName || a.performedByName || a.performedBy || a.actorId || '—') + (a.visibility ? ' · ' + esc(a.visibility) : '') + '</div>';
    });
    html += card('Activities & Timeline (' + activities.length + ')', actForm + timeline);

    // Attachments
    var attRows = attachments.map(function (a) {
      return [
        esc(a.fileName || shortId(a.id)),
        esc(a.mimeType || ''),
        esc(fmtBytes(a.sizeBytes)),
        esc(a.uploadedByName || a.uploadedBy || '—'),
        esc(fmtDate(a.createdAt)),
        '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmAttachmentDownload" data-id="' + esc(a.id) + '" data-name="' + esc(a.fileName || 'attachment') + '">Download</button>' +
          '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmAttachmentDelete" data-id="' + esc(a.id) + '" data-lead="' + esc(enq.id) + '">Delete</button>' +
        '</div>'
      ];
    });
    var uploadForm = '<form data-ent-form="crmLeadUpload" class="oxy-form-grid mb-3">' +
      '<input type="hidden" name="enquiryId" value="' + esc(enq.id) + '">' +
      field('Attach file (max 5 MB)', '<input class="oxy-input" type="file" name="file" required>') +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Upload attachment</button></div>' +
    '</form>';
    html += card('Attachments (' + attachments.length + ')', uploadForm + tableHtml(['File', 'Type', 'Size', 'Uploaded by', 'Uploaded', 'Action'], attRows, { empty: 'No attachments uploaded.' }));

    // Handover history
    var hRows = handovers.map(function (h) {
      return [
        esc(fmtDate(h.createdAt)),
        esc(h.fromOwnerName || h.fromOwnerId || '—') + ' → ' + esc(h.toOwnerName || h.toOwnerId || '—'),
        esc(prettyLabel(h.handoverType || '')),
        esc(h.reason || ''),
        statusBadge(h.approvalStatus || h.status || ''),
        esc(h.createdBy || '')
      ];
    });
    html += card('Ownership History (' + handovers.length + ')', tableHtml(['When', 'From → To', 'Type', 'Reason', 'Approval', 'By'], hRows, { empty: 'No handovers recorded yet.' }));

    return html;
  }

  FORMS.crmLeadPatch = function (form) {
    var vals = formValues(form);
    var id = vals.enquiryId;
    if (!id) throw new Error('Lead ID missing.');
    var body = {
      name: (vals.name || '').trim(),
      phone: (vals.phone || '').trim(),
      email: (vals.email || '').trim(),
      source: (vals.source || '').trim(),
      interest: (vals.interest || '').trim(),
      status: vals.status || undefined,
      stage: vals.stage || undefined,
      priority: vals.priority || undefined,
      qualificationStatus: vals.qualificationStatus || '',
      estimatedValue: vals.estimatedValue ? n(vals.estimatedValue, 0) : 0,
      score: vals.score !== undefined && vals.score !== '' ? Math.max(0, Math.min(100, parseInt(vals.score, 10) || 0)) : undefined,
      nextFollowUpAt: vals.nextFollowUpAt || null,
      lostReason: vals.lostReason || '',
      notes: vals.notes || ''
    };
    var cf = {};
    var cfEls = form.querySelectorAll('[data-cf-key]');
    var hasCf = cfEls.length > 0;
    for (var i = 0; i < cfEls.length; i++) {
      cf[cfEls[i].getAttribute('data-cf-key')] = cfEls[i].value;
    }
    if (hasCf) body.customFields = cf;
    return entApi('/enterprise/crm/leads/' + encodeURIComponent(id), { method: 'PATCH', body: body }).then(function () {
      notify('Lead updated.');
      return loadSection('crm-leads');
    });
  };

  ACTIONS.crmLeadArchive = function (ds) {
    if (!ds.id) return;
    return confirmAction('Archive this lead? It will be hidden from active pipelines but history is retained.').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/leads/' + encodeURIComponent(ds.id), { method: 'PATCH', body: { archive: true, status: 'archived' } }).then(function () {
        notify('Lead archived.');
        ENT.selected.leadId = null;
        return loadSection('crm-leads');
      });
    });
  };

  FORMS.crmLeadHandover = function (form) {
    var vals = formValues(form);
    var id = vals.enquiryId;
    if (!id) throw new Error('Lead ID missing.');
    if (!vals.reason || vals.reason.trim().length < 3) throw new Error('A handover reason (min 3 characters) is required.');
    var body = {
      enquiryId: id,
      toOwnerId: vals.toOwnerId || '',
      temporaryAssigneeId: vals.temporaryAssigneeId || undefined,
      handoverType: vals.handoverType || 'manual',
      teamId: vals.teamId || undefined,
      reason: vals.reason.trim(),
      autoReturnAt: vals.autoReturnAt || undefined,
      requiresApproval: !!vals.requiresApproval,
      unassign: !!vals.unassign
    };
    return entApi('/enterprise/crm/handover', { method: 'POST', body: body }).then(function (res) {
      notify(res.approvalStatus === 'pending' ? 'Handover submitted for approval.' : 'Handover completed.');
      return loadSection('crm-leads');
    });
  };

  FORMS.crmLeadAddFollowup = function (form) {
    var vals = formValues(form);
    var body = {
      enquiryId: vals.enquiryId,
      dueAt: vals.dueAt || '',
      assignedTo: vals.assignedTo || undefined,
      priority: vals.priority || 'normal',
      channel: vals.channel || 'call',
      notes: (vals.notes || '').trim()
    };
    if (!body.dueAt) throw new Error('Due date/time is required.');
    return entApi('/enterprise/crm/followups', { method: 'POST', body: body }).then(function () {
      notify('Follow-up created.');
      return loadSection('crm-leads');
    });
  };

  FORMS.crmLeadAddActivity = function (form) {
    var vals = formValues(form);
    var body = {
      enquiryId: vals.enquiryId,
      activityType: vals.activityType || 'note',
      subject: (vals.subject || '').trim(),
      note: (vals.note || '').trim(),
      dueAt: vals.dueAt || undefined,
      visibility: vals.visibility || 'team',
      completed: !!vals.completed
    };
    if (!body.subject && !body.note) throw new Error('Enter a subject or note for the activity.');
    return entApi('/enterprise/crm/activities', { method: 'POST', body: body }).then(function () {
      notify('Activity logged.');
      return loadSection('crm-leads');
    });
  };

  FORMS.crmLeadUpload = function (form) {
    var fileInput = form.querySelector('input[type="file"][name="file"]');
    var enquiryId = (form.querySelector('input[name="enquiryId"]') || {}).value || '';
    if (!fileInput || !fileInput.files || !fileInput.files[0]) throw new Error('Choose a file to upload.');
    var file = fileInput.files[0];
    if (file.size > 5 * 1024 * 1024) throw new Error('Attachment exceeds the 5 MB limit.');
    return new Promise(function (resolve, reject) {
      var reader = new FileReader();
      reader.onload = function () {
        var result = String(reader.result || '');
        var idx = result.indexOf(',');
        var b64 = idx !== -1 ? result.slice(idx + 1) : result;
        entApi('/enterprise/crm/attachments', {
          method: 'POST',
          body: { enquiryId: enquiryId, fileName: file.name, mimeType: file.type || 'application/octet-stream', contentBase64: b64 }
        }).then(function () { notify('Attachment uploaded.'); return loadSection('crm-leads'); }).then(resolve).catch(reject);
      };
      reader.onerror = function () { reject(new Error('Could not read the selected file.')); };
      reader.readAsDataURL(file);
    });
  };

  ACTIONS.crmAttachmentDownload = function (ds) {
    if (!ds.id) return;
    return entDownload('/enterprise/crm/attachments/' + encodeURIComponent(ds.id) + '/download', ds.name || 'attachment');
  };

  ACTIONS.crmAttachmentDelete = function (ds) {
    if (!ds.id) return;
    return confirmAction('Delete this attachment?').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/attachments/' + encodeURIComponent(ds.id), { method: 'DELETE' }).then(function () {
        notify('Attachment deleted.');
        return loadSection('crm-leads');
      });
    });
  };

  ACTIONS.crmFollowupComplete = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Update follow-up outcome',
      html: '<div class="oxy-form-grid">' +
        field('Result', selectHtml('status', [
          { value: 'completed', label: 'Completed' },
          { value: 'rescheduled', label: 'Rescheduled (needs new date)' },
          { value: 'no_response', label: 'No response' },
          { value: 'cancelled', label: 'Cancelled' }
        ], 'completed')) +
        field('Outcome summary', inputHtml('outcome', '', { placeholder: 'e.g. Connected — wants evening batch' })) +
        field('Reschedule to (only for rescheduled)', inputHtml('rescheduleAt', '', { type: 'datetime-local' })) +
        field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
      '</div>' +
      '<div class="text-[11px] text-slate-500">The outcome is saved against this follow-up and logged in the lead timeline. Rescheduling keeps the follow-up open with the new due date.</div>',
      submitText: 'Save outcome',
      onSubmit: function (vals) {
        var status = vals.status || 'completed';
        if (status === 'rescheduled' && !vals.rescheduleAt) throw new Error('Choose the new date/time for this rescheduled follow-up.');
        return entApi('/enterprise/crm/followups/' + encodeURIComponent(ds.id) + '/complete', {
          method: 'POST',
          body: {
            status: status,
            outcome: (vals.outcome || '').trim() || undefined,
            rescheduleAt: vals.rescheduleAt || undefined,
            notes: (vals.notes || '').trim() || undefined
          }
        }).then(function () {
          notify('Follow-up updated.');
          return loadSection(ENT.currentSection);
        });
      }
    });
  };

  /* =====================================================================
   * 3. CRM: Handovers, Follow-ups & calendar
   * ===================================================================== */
  async function renderCrmHandovers() {
    var f = getFilter('crmHandovers', { approvalStatus: 'pending', status: '', handoverType: '' });
    var res = await entApi('/enterprise/crm/handovers' + qs({
      approvalStatus: f.approvalStatus,
      status: f.status,
      handoverType: f.handoverType,
      branch: activeBranchFilter() || 'all'
    }));
    var handovers = res.handovers || [];
    var snapshots = res.ownershipSnapshots || [];
    var html = pageHeader('Lead Ownership & Handovers', 'Append-only ownership history, approval queue, temporary handover tracking and due auto-returns.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmProcessReturns"><span class="material-symbols-outlined text-sm">autorenew</span> Process due auto-returns</button>');

    html += card('Filters', '<form data-ent-form="crmHandoversFilter" class="oxy-form-grid">' +
      field('Approval status', selectHtml('approvalStatus', [
        { value: '', label: 'All approval states' }, { value: 'pending', label: 'Pending approval' },
        { value: 'approved', label: 'Approved' }, { value: 'rejected', label: 'Rejected' }
      ], f.approvalStatus)) +
      field('Handover status', selectHtml('status', [
        { value: '', label: 'All statuses' }, { value: 'active', label: 'Active' },
        { value: 'completed', label: 'Completed' }, { value: 'auto_returned', label: 'Auto-returned' }, { value: 'cancelled', label: 'Cancelled' }
      ], f.status)) +
      field('Handover type', selectHtml('handoverType', [{ value: '', label: 'All types' }].concat(HANDOVER_TYPES), f.handoverType)) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply filters</button></div>' +
      '</form>');

    var canApprove = entCan('crm_handover', 'approve');
    var rows = handovers.map(function (h) {
      var isPending = String(h.approvalStatus || '') === 'pending';
      var actions = '';
      if (isPending && canApprove) {
        actions = '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-success oxy-btn-sm" data-ent-action="crmHandoverApprove" data-id="' + esc(h.id) + '" data-decision="approve">Approve</button>' +
          '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmHandoverApprove" data-id="' + esc(h.id) + '" data-decision="reject">Reject</button>' +
        '</div>';
      } else if (h.enquiryId) {
        actions = '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmLeadOpenFromOther" data-id="' + esc(h.enquiryId) + '">Open lead</button>';
      }
      return [
        esc(fmtDate(h.createdAt)),
        '<div class="font-semibold">' + esc(h.leadName || h.enquiryId || '—') + '</div><div class="text-[10px] text-slate-500 font-mono">' + esc(h.leadCode || '') + '</div>',
        esc(h.fromOwnerName || h.fromOwnerId || '—') + ' → ' + esc(h.toOwnerName || h.toOwnerId || '—') +
          (h.temporaryAssigneeName ? '<div class="text-[10px] text-slate-500">Temp: ' + esc(h.temporaryAssigneeName) + '</div>' : ''),
        esc(prettyLabel(h.handoverType || '')),
        esc(h.reason || ''),
        statusBadge(h.approvalStatus || h.status || ''),
        esc(h.autoReturnAt ? fmtDate(h.autoReturnAt) : '—'),
        actions
      ];
    });
    html += card('Handover records (' + handovers.length + ')', tableHtml(['Created', 'Lead', 'From → To', 'Type', 'Reason', 'Approval', 'Auto-return', ''], rows, { empty: 'No handover records match the filters.' }));

    var ownRows = snapshots.map(function (o) {
      return [
        '<div class="font-semibold">' + esc(o.leadName || o.enquiryId || '—') + '</div><div class="text-[10px] text-slate-500 font-mono">' + esc(o.leadCode || '') + '</div>',
        esc(o.originalOwnerName || o.originalOwnerId || '—'),
        esc(o.currentOwnerName || o.currentOwnerId || '—'),
        esc(o.temporaryAssigneeId || '—'),
        esc(o.actualFollowerId || '—'),
        esc(o.actualCloserId || '—'),
        esc(prettyLabel(o.handoverType || 'permanent')),
        statusBadge(o.isActive ? 'active' : 'inactive'),
        esc(o.approvalStatus || '')
      ];
    });
    html += card('Ownership snapshots (' + snapshots.length + ')', tableHtml(['Lead', 'Original owner', 'Current responsible', 'Temp assignee', 'Actual follower', 'Actual closer', 'Mode', 'State', 'Approval'], ownRows, { empty: 'No ownership records yet.' }));
    return html;
  }

  FORMS.crmHandoversFilter = function (form) {
    var v = formValues(form);
    ENT.filters.crmHandovers = { approvalStatus: v.approvalStatus || '', status: v.status || '', handoverType: v.handoverType || '' };
    return loadSection('crm-handovers');
  };

  ACTIONS.crmHandoverApprove = function (ds) {
    if (!ds.id) return;
    var decision = ds.decision === 'reject' ? 'reject' : 'approve';
    return confirmAction(decision === 'approve' ? 'Approve this handover and apply the ownership change?' : 'Reject this handover request?').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/handovers/' + encodeURIComponent(ds.id) + '/approve', {
        method: 'POST', body: { decision: decision }
      }).then(function () {
        notify('Handover ' + (decision === 'approve' ? 'approved' : 'rejected') + '.');
        return loadSection('crm-handovers');
      });
    });
  };

  ACTIONS.crmProcessReturns = function () {
    return entApi('/enterprise/crm/returns/process', { method: 'POST', body: {} }).then(function (res) {
      notify('Processed auto-returns: ' + (res.processed || res.returned || res.count || 0) + '.');
      return loadSection('crm-handovers');
    });
  };

  ACTIONS.crmLeadOpenFromOther = function (ds) {
    if (!ds.id) return;
    ENT.selected.leadId = ds.id;
    return loadSection('crm-leads');
  };

  async function renderCrmFollowups() {
    var f = getFilter('crmFollowups', { mine: false, status: '', from: '', to: '' });
    var cf = getFilter('crmCalendar', { from: todayStr().slice(0, 8) + '01', to: shiftDays(30), mine: false });
    var results = await Promise.all([
      entApi('/enterprise/crm/followups' + qs({ mine: f.mine, status: f.status, from: f.from, to: f.to })),
      entApi('/enterprise/crm/calendar' + qs({ from: cf.from, to: cf.to, mine: cf.mine, branch: activeBranchFilter() || 'all' }))
    ]);
    var followups = results[0].followups || [];
    var cal = results[1];
    var calFollowups = cal.followups || [];
    var calTasks = cal.tasks || [];

    var html = pageHeader('Follow-ups & Sales Calendar', 'Follow-ups follow the lead when ownership changes. Future tasks realign to the new owner while history stays intact.',
      '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="crmFollowupNew"><span class="material-symbols-outlined text-sm">add</span> New Follow-up</button>');

    html += card('Follow-up filters', '<form data-ent-form="crmFollowupsFilter" class="oxy-form-grid">' +
      field('Scope', selectHtml('mine', [{ value: '', label: 'All permitted' }, { value: '1', label: 'Only mine' }], f.mine ? '1' : '')) +
      field('Status', selectHtml('status', [
        { value: '', label: 'All' }, { value: 'pending', label: 'Pending' }, { value: 'completed', label: 'Completed' },
        { value: 'rescheduled', label: 'Rescheduled' }, { value: 'cancelled', label: 'Cancelled' }
      ], f.status)) +
      field('From date', inputHtml('from', f.from, { type: 'date' })) +
      field('To date', inputHtml('to', f.to, { type: 'date' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div>' +
      '</form>');

    var rows = followups.map(function (fu) {
      var overdue = !!fu.overdue;
      var open = ['pending', 'rescheduled'].indexOf(String(fu.status || '').toLowerCase()) !== -1;
      return [
        '<div class="' + (overdue ? 'text-red-600 font-semibold' : '') + '">' + esc(fu.dueAt ? fmtDate(fu.dueAt) : '—') + (overdue ? ' ' + badge('Overdue', 'red') : '') + '</div>',
        '<div class="font-semibold">' + esc(fu.leadName || '—') + '</div><div class="text-[10px] text-slate-500 font-mono">' + esc(fu.leadCode || '') + '</div>',
        esc(prettyLabel(fu.channel || 'call')) + '<div class="text-[10px] text-slate-500">' + esc(fu.notes || '') + '</div>',
        esc(fu.assignedName || fu.assignedTo || fu.ownerUserId || '—'),
        statusBadge(fu.status || 'pending'),
        open ? '<button type="button" class="oxy-btn oxy-btn-success oxy-btn-sm" data-ent-action="crmFollowupComplete" data-id="' + esc(fu.id) + '">Complete</button>'
          : esc(fu.outcome || (fu.completedAt ? fmtDate(fu.completedAt) : '—')),
        fu.enquiryId ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmLeadOpenFromOther" data-id="' + esc(fu.enquiryId) + '">Open lead</button>' : ''
      ];
    });
    html += card('Follow-ups (' + followups.length + ')', tableHtml(['Due', 'Lead', 'Channel / Notes', 'Assigned', 'Status', 'Outcome / Action', ''], rows, { empty: 'No follow-ups scheduled.' }));

    // Unified calendar
    var calHtml = '<form data-ent-form="crmCalendarFilter" class="oxy-form-grid mb-3">' +
      field('From', inputHtml('from', cf.from, { type: 'date' })) +
      field('To', inputHtml('to', cf.to, { type: 'date' })) +
      field('Scope', selectHtml('mine', [{ value: '', label: 'All permitted' }, { value: '1', label: 'Only mine' }], cf.mine ? '1' : '')) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Update calendar</button></div>' +
      '</form>';
    var calItems = [];
    calFollowups.forEach(function (fu) { calItems.push({ kind: 'Follow-up', date: fu.dueAt, title: fu.leadName || fu.leadCode || 'Lead', sub: prettyLabel(fu.channel || 'call') + ' · ' + (fu.notes || ''), status: fu.status, id: fu.id, leadId: fu.enquiryId, isFollowup: true }); });
    calTasks.forEach(function (t) { calItems.push({ kind: prettyLabel(t.activityType || t.type || 'Task'), date: t.dueAt, title: t.subject || t.leadName || 'CRM task', sub: t.note || '', status: t.status || (t.completed ? 'completed' : 'pending'), id: t.id, leadId: t.enquiryId, isFollowup: false }); });
    calItems.sort(function (a, b) { return String(a.date || '').localeCompare(String(b.date || '')); });
    if (!calItems.length) {
      calHtml += emptyHtml('No follow-ups or tasks fall in the selected date range.');
    } else {
      calHtml += '<div class="oxy-timeline">' + calItems.map(function (it) {
        return '<div class="oxy-timeline-item"><time>' + esc(fmtDate(it.date)) + '</time>' +
          '<div class="mt-0.5"><span class="font-semibold text-slate-800">' + esc(it.kind) + ':</span> ' +
          (it.leadId ? '<button type="button" class="text-red-600 hover:underline font-semibold" data-ent-action="crmLeadOpenFromOther" data-id="' + esc(it.leadId) + '">' + esc(it.title) + '</button>' : esc(it.title)) +
          ' ' + statusBadge(it.status) +
          (it.sub ? '<div class="text-[11px] text-slate-500">' + esc(it.sub) + '</div>' : '') +
          (it.isFollowup && ['pending', 'rescheduled'].indexOf(String(it.status || '').toLowerCase()) !== -1
            ? '<div class="mt-1"><button type="button" class="oxy-btn oxy-btn-success oxy-btn-sm" data-ent-action="crmFollowupComplete" data-id="' + esc(it.id) + '">Complete</button></div>' : '') +
          '</div></div>';
      }).join('') + '</div>';
    }
    html += card('Unified Sales Calendar (' + cal.from + ' → ' + cal.to + ')', calHtml);
    return html;
  }

  FORMS.crmFollowupsFilter = function (form) {
    var v = formValues(form);
    ENT.filters.crmFollowups = { mine: !!v.mine, status: v.status || '', from: v.from || '', to: v.to || '' };
    return loadSection('crm-followups');
  };

  FORMS.crmCalendarFilter = function (form) {
    var v = formValues(form);
    ENT.filters.crmCalendar = { from: v.from || todayStr(), to: v.to || shiftDays(30), mine: !!v.mine };
    return loadSection('crm-followups');
  };

  ACTIONS.crmFollowupNew = function () {
    entOpenModal({
      title: 'New CRM Follow-up',
      wide: true,
      html: '<div class="oxy-form-grid">' +
        field('Lead ID or enquiry ID *', inputHtml('enquiryId', ENT.selected.leadId || '', { required: true, placeholder: 'Paste lead ID from the lead detail URL or list' })) +
        field('Due at *', inputHtml('dueAt', fmtDateTimeLocal(new Date(Date.now() + 3600000)), { type: 'datetime-local', required: true })) +
        field('Assign to', selectHtml('assignedTo', userOptions('', { crmOnly: true, placeholder: 'Current lead owner' }), '')) +
        field('Priority', selectHtml('priority', LEAD_PRIORITIES, 'normal')) +
        field('Channel', selectHtml('channel', ['call', 'meeting', 'email', 'whatsapp', 'visit', 'task'], 'call')) +
        field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
      '</div>',
      submitText: 'Create follow-up',
      onSubmit: function (vals) {
        if (!vals.enquiryId || !vals.dueAt) throw new Error('Lead and due date are required.');
        return entApi('/enterprise/crm/followups', {
          method: 'POST',
          body: {
            enquiryId: String(vals.enquiryId).trim(),
            dueAt: vals.dueAt,
            assignedTo: vals.assignedTo || undefined,
            priority: vals.priority || 'normal',
            channel: vals.channel || 'call',
            notes: (vals.notes || '').trim()
          }
        }).then(function () {
          notify('Follow-up created.');
          return loadSection('crm-followups');
        });
      }
    });
  };

  /* =====================================================================
   * 4. CRM: Teams, custom fields, campaigns (setup)
   * ===================================================================== */
  var TEAM_RULES = [{ value: 'manual', label: 'Manual (first active member)' }, { value: 'round_robin', label: 'Round robin' }, { value: 'least_loaded', label: 'Least loaded' }];
  function teamSettingsFields(t) {
    t = t || {};
    return field('Lead distribution', selectHtml('distributionRule', TEAM_RULES, t.distributionRule || 'manual')) +
      field('Target period', selectHtml('targetPeriod', [{ value: 'monthly', label: 'Monthly' }, { value: 'quarterly', label: 'Quarterly' }, { value: 'yearly', label: 'Yearly' }], t.targetPeriod || 'monthly')) +
      field('Lead target', inputHtml('targetLeads', t.targetLeads || 0, { type: 'number', min: 0 })) +
      field('Won target', inputHtml('targetWon', t.targetWon || 0, { type: 'number', min: 0 })) +
      field('Revenue target (INR)', inputHtml('targetValue', t.targetValue || 0, { type: 'number', min: 0, step: '0.01' }));
  }
  function teamSettingsBody(vals) {
    return {
      distributionRule: vals.distributionRule || 'manual', targetPeriod: vals.targetPeriod || 'monthly',
      targetLeads: Number(vals.targetLeads || 0), targetWon: Number(vals.targetWon || 0), targetValue: Number(vals.targetValue || 0)
    };
  }

  async function renderCrmTeams() {
    var res = await entApi('/enterprise/crm/teams' + qs({ branch: activeBranchFilter() || 'all' }));
    var teams = res.teams || [];
    var canCreate = entCan('crm_teams', 'create');
    var canManage = entCan('crm_teams', 'manage');
    var html = pageHeader('Sales Teams', 'Sales teams with branch scope, managers, member rosters, lead distribution rules and targets.',
      (canCreate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="crmTeamNew"><span class="material-symbols-outlined text-sm">add</span> New Team</button>' : ''));

    if (!teams.length) {
      html += card('Teams', emptyHtml('No sales teams configured yet.'));
      return html;
    }
    teams.forEach(function (t) {
      var memberRows = (t.members || []).map(function (m) {
        return [
          esc(m.userName || m.userId),
          esc(m.userRole || ''),
          esc(prettyLabel(m.roleInTeam || 'member')),
          statusBadge(m.status || 'active'),
          canManage && m.userId ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmTeamRemoveMember" data-team="' + esc(t.id) + '" data-user="' + esc(m.userId) + '" data-name="' + esc(m.userName || m.userId) + '">Remove</button>' : ''
        ];
      });
      var ruleLabel = (TEAM_RULES.filter(function (o) { return o.value === (t.distributionRule || 'manual'); })[0] || TEAM_RULES[0]).label;
      var targets = [];
      if (Number(t.targetLeads)) targets.push(esc(t.targetLeads) + ' leads');
      if (Number(t.targetWon)) targets.push(esc(t.targetWon) + ' won');
      if (Number(t.targetValue)) targets.push(esc(fmtMoney(t.targetValue, 'INR')));
      var membersHtml = '<div class="text-xs text-slate-500 mb-2">Distribution: <strong>' + esc(ruleLabel) + '</strong>' +
        (targets.length ? ' · ' + esc(prettyLabel(t.targetPeriod || 'monthly')) + ' target: ' + targets.join(', ') : ' · No targets set') + '</div>' +
        tableHtml(['Member', 'Role', 'Team role', 'Status', ''], memberRows, { empty: 'No members in this team yet.' });
      if (canManage) {
        membersHtml += '<form data-ent-form="crmTeamAddMember" class="oxy-form-grid mt-3">' +
          '<input type="hidden" name="teamId" value="' + esc(t.id) + '">' +
          field('Add member', selectHtml('userId', userOptions('', { crmOnly: true }), '')) +
          field('Team role', selectHtml('roleInTeam', [{ value: 'member', label: 'Member' }, { value: 'lead', label: 'Team lead' }, { value: 'manager', label: 'Manager' }], 'member')) +
          '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Add to team</button></div>' +
          '</form>';
      }
      var actions = '';
      if (entCan('crm_teams', 'edit')) actions += '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmTeamEdit" data-id="' + esc(t.id) + '">Edit</button>';
      if (entCan('crm_teams', 'delete')) actions += '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmTeamArchive" data-id="' + esc(t.id) + '" data-name="' + esc(t.name) + '">Archive</button>';
      html += card((t.name || 'Team') + (t.code ? ' · ' + t.code : '') + ' — ' + (t.branchId || ''), membersHtml,
        actions + ' ' + statusBadge(t.status || 'active'));
    });
    return html;
  }

  ACTIONS.crmTeamNew = function () {
    entOpenModal({
      title: 'New Sales Team',
      html: '<div class="oxy-form-grid">' +
        field('Team name *', inputHtml('name', '', { required: true })) +
        field('Code', inputHtml('code', '', { placeholder: 'e.g. NORTH-1' })) +
        field('Manager', selectHtml('managerUserId', userOptions('', { crmOnly: true, placeholder: 'Optional manager' }), '')) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
        teamSettingsFields({}) +
      '</div>',
      submitText: 'Create team',
      onSubmit: function (vals) {
        if (!vals.name || !vals.name.trim()) throw new Error('Team name is required.');
        return entApi('/enterprise/crm/teams', {
          method: 'POST',
          body: Object.assign({
            name: vals.name.trim(), code: (vals.code || '').trim(),
            managerUserId: vals.managerUserId || undefined, branchId: vals.branchId || undefined
          }, teamSettingsBody(vals))
        }).then(function () { notify('Team created.'); return loadSection('crm-teams'); });
      }
    });
  };

  ACTIONS.crmTeamEdit = function (ds) {
    var id = ds.id;
    if (!id) return;
    entApi('/enterprise/crm/teams' + qs({ branch: activeBranchFilter() || 'all' })).then(function (res) {
      var team = (res.teams || []).filter(function (t) { return String(t.id) === String(id); })[0];
      if (!team) throw new Error('Team not found.');
      entOpenModal({
        title: 'Edit Team',
        html: '<div class="oxy-form-grid">' +
          field('Team name *', inputHtml('name', team.name || '', { required: true })) +
          field('Code', inputHtml('code', team.code || '')) +
          field('Manager', selectHtml('managerUserId', userOptions(team.managerUserId || '', { crmOnly: true, placeholder: 'No manager' }), team.managerUserId || '')) +
          field('Status', selectHtml('status', ['active', 'inactive', 'archived'], team.status || 'active')) +
          teamSettingsFields(team) +
        '</div>',
        submitText: 'Save team',
        onSubmit: function (vals) {
          if (!vals.name || !vals.name.trim()) throw new Error('Team name is required.');
          return entApi('/enterprise/crm/teams/' + encodeURIComponent(id), {
            method: 'PATCH',
            body: Object.assign({ name: vals.name.trim(), code: (vals.code || '').trim(), managerUserId: vals.managerUserId || null, status: vals.status || 'active' }, teamSettingsBody(vals))
          }).then(function () { notify('Team updated.'); return loadSection('crm-teams'); });
        }
      });
    }).catch(function (err) { notify((err && err.message) || 'Could not load team.', 'error'); });
  };

  ACTIONS.crmTeamArchive = function (ds) {
    if (!ds.id) return;
    return confirmAction('Archive team "' + (ds.name || '') + '"? Members will be deactivated from the team; historical lead ownership is kept.').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/teams/' + encodeURIComponent(ds.id), { method: 'DELETE' }).then(function () {
        notify('Team archived.');
        return loadSection('crm-teams');
      });
    });
  };

  FORMS.crmTeamAddMember = function (form) {
    var v = formValues(form);
    if (!v.teamId || !v.userId) throw new Error('Select a member to add.');
    return entApi('/enterprise/crm/teams/members', {
      method: 'POST',
      body: { teamId: v.teamId, userId: v.userId, roleInTeam: v.roleInTeam || 'member' }
    }).then(function () { notify('Team member added.'); return loadSection('crm-teams'); });
  };

  ACTIONS.crmTeamRemoveMember = function (ds) {
    if (!ds.team || !ds.user) return;
    return confirmAction('Remove ' + (ds.name || 'this member') + ' from the team?').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/teams/' + encodeURIComponent(ds.team) + '/members/' + encodeURIComponent(ds.user), { method: 'DELETE' }).then(function () {
        notify('Team member removed.');
        return loadSection('crm-teams');
      });
    });
  };

  async function renderCrmSetup() {
    var results = await Promise.all([
      entApi('/enterprise/crm/custom-fields'),
      entApi('/enterprise/crm/campaigns')
    ]);
    var fields = results[0].customFields || [];
    var campaigns = results[1].campaigns || [];
    var canManage = entCan('enquiries', 'manage') || isManagerJs();

    var html = pageHeader('CRM Setup — Custom Fields & Campaigns', 'Configure lead custom fields, sources, campaigns and categories used across CRM workflows.');

    var fieldRows = fields.map(function (cf) {
      return [
        esc(cf.label || cf.fieldKey),
        '<span class="font-mono text-[11px]">' + esc(cf.fieldKey || '') + '</span>',
        esc(prettyLabel(cf.fieldType || 'text')),
        esc(Array.isArray(cf.options) ? cf.options.join(', ') : ''),
        cf.isRequired ? badge('Required', 'amber') : badge('Optional', 'slate'),
        statusBadge(cf.status || 'active'),
        canManage ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmFieldArchive" data-id="' + esc(cf.id) + '" data-name="' + esc(cf.label || cf.fieldKey) + '">Archive</button>' : ''
      ];
    });
    html += card('Custom Fields (' + fields.length + ')',
      tableHtml(['Label', 'Key', 'Type', 'Options', 'Requirement', 'Status', ''], fieldRows, { empty: 'No custom fields yet.' }),
      canManage ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="crmFieldNew"><span class="material-symbols-outlined text-sm">add</span> New Field</button>' : '');

    var campRows = campaigns.map(function (c) {
      return [
        esc(c.name || '—'),
        esc(c.source || '—'),
        esc(c.channel || '—'),
        esc(fmtMoney(c.budget || 0, 'INR')),
        esc(c.startDate || '—') + ' → ' + esc(c.endDate || '—'),
        statusBadge(c.status || 'active'),
        canManage ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmCampaignArchive" data-id="' + esc(c.id) + '" data-name="' + esc(c.name || '') + '">Archive</button>' : ''
      ];
    });
    html += card('Campaigns & Sources (' + campaigns.length + ')',
      tableHtml(['Campaign', 'Source', 'Channel', 'Budget', 'Window', 'Status', ''], campRows, { empty: 'No campaigns configured yet.' }),
      canManage ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="crmCampaignNew"><span class="material-symbols-outlined text-sm">add</span> New Campaign</button>' : '');
    return html;
  }

  ACTIONS.crmFieldNew = function () {
    entOpenModal({
      title: 'New Lead Custom Field',
      html: '<div class="oxy-form-grid">' +
        field('Field key *', inputHtml('fieldKey', '', { required: true, placeholder: 'lowercase_key (letters, digits, _)' })) +
        field('Label *', inputHtml('label', '', { required: true })) +
        field('Type', selectHtml('fieldType', ['text', 'number', 'date', 'select', 'multiselect', 'checkbox', 'textarea'], 'text')) +
        field('Options (comma separated)', inputHtml('options', '', { placeholder: 'Option A, Option B' })) +
        '<div class="flex items-end">' + checkboxHtml('isRequired', false, 'Required field') + '</div>' +
      '</div>',
      submitText: 'Create field',
      onSubmit: function (vals) {
        var key = String(vals.fieldKey || '').trim().toLowerCase();
        if (!/^[a-z][a-z0-9_]{1,60}$/.test(key)) throw new Error('Field key must start with a letter and contain lowercase letters, digits or underscores (2-61 chars).');
        if (!vals.label || !vals.label.trim()) throw new Error('Field label is required.');
        var opts = String(vals.options || '').split(',').map(function (x) { return x.trim(); }).filter(Boolean);
        return entApi('/enterprise/crm/custom-fields', {
          method: 'POST',
          body: { fieldKey: key, label: vals.label.trim(), fieldType: vals.fieldType || 'text', options: opts, isRequired: !!vals.isRequired, entityType: 'enquiry' }
        }).then(function () { notify('Custom field created.'); return loadSection('crm-setup'); });
      }
    });
  };

  ACTIONS.crmFieldArchive = function (ds) {
    if (!ds.id) return;
    return confirmAction('Archive custom field "' + (ds.name || '') + '"? Existing lead data is preserved.').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/custom-fields/' + encodeURIComponent(ds.id), { method: 'DELETE' }).then(function () {
        notify('Custom field archived.'); return loadSection('crm-setup');
      });
    });
  };

  ACTIONS.crmCampaignNew = function () {
    entOpenModal({
      title: 'New Campaign',
      html: '<div class="oxy-form-grid">' +
        field('Campaign name *', inputHtml('name', '', { required: true })) +
        field('Source', inputHtml('source', '', { placeholder: 'e.g. google_ads, referral' })) +
        field('Channel', inputHtml('channel', '', { placeholder: 'e.g. digital, walk-in' })) +
        field('Budget', inputHtml('budget', '', { type: 'number', min: 0, step: '0.01' })) +
        field('Start date', inputHtml('startDate', '', { type: 'date' })) +
        field('End date', inputHtml('endDate', '', { type: 'date' })) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
      '</div>',
      submitText: 'Create campaign',
      onSubmit: function (vals) {
        if (!vals.name || !vals.name.trim()) throw new Error('Campaign name is required.');
        return entApi('/enterprise/crm/campaigns', {
          method: 'POST',
          body: {
            name: vals.name.trim(), source: vals.source || '', channel: vals.channel || '',
            budget: n(vals.budget, 0), startDate: vals.startDate || '', endDate: vals.endDate || '',
            branchId: vals.branchId || undefined
          }
        }).then(function () { notify('Campaign created.'); return loadSection('crm-setup'); });
      }
    });
  };

  ACTIONS.crmCampaignArchive = function (ds) {
    if (!ds.id) return;
    return confirmAction('Archive campaign "' + (ds.name || '') + '" and campaign source tracking?').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/campaigns/' + encodeURIComponent(ds.id), { method: 'DELETE' }).then(function () {
        notify('Campaign archived.'); return loadSection('crm-setup');
      });
    });
  };

  /* =====================================================================
   * 5. CRM: Automation rules
   * ===================================================================== */
  var AUTO_TRIGGERS = ['lead_created', 'lead_updated', 'stage_changed', 'lead_won', 'lead_lost', 'first_response', 'no_contact', 'followup_created', 'followup_overdue', 'lead_inactive', 'activity_logged', 'handover_completed', 'owner_leave', 'membership_purchased', 'membership_renewed'];
  var AUTO_ACTIONS = ['assign_owner', 'assign_lead', 'set_priority', 'set_stage', 'add_tag', 'create_followup', 'update_score', 'notify'];

  function parseJsonSafe(str, fallback) {
    if (str && typeof str === 'object') return str;
    try { return JSON.parse(String(str || '')); } catch (e) { return fallback; }
  }

  async function renderCrmAutomation() {
    var results = await Promise.all([
      entApi('/enterprise/crm/automation' + qs({ branch: activeBranchFilter() || 'all' })),
      entApi('/enterprise/crm/automation/runs')
    ]);
    var rules = results[0].rules || [];
    var runs = results[1].runs || [];
    var canCreate = entCan('crm_automation', 'create');
    var canEdit = entCan('crm_automation', 'edit');
    var canManage = entCan('crm_automation', 'manage');

    var html = pageHeader('CRM Automation', 'Configurable trigger → condition → action rules with duplicate-execution guards, circular reassignment protection and full execution history.',
      (canCreate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="crmAutoNew"><span class="material-symbols-outlined text-sm">add</span> New Rule</button>' : '') +
      (canManage ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmAutoRunTest"><span class="material-symbols-outlined text-sm">play_arrow</span> Run on Lead</button>' : ''));

    var ruleRows = rules.map(function (r) {
      var actions = parseJsonSafe(r.actionsJson, []);
      var conds = parseJsonSafe(r.conditionsJson, []);
      var actionSummary = Array.isArray(actions) ? actions.map(function (a) { return prettyLabel(a.type || ''); }).join(', ') : '';
      var active = !!Number(r.isActive);
      return [
        '<div class="font-semibold">' + esc(r.name || '—') + '</div>' +
          (r.description ? '<div class="text-[10px] text-slate-500">' + esc(r.description) + '</div>' : '') +
          '<div class="text-[10px] text-slate-400 font-mono">' + esc(r.id || '') + '</div>',
        esc(prettyLabel(r.triggerEvent || '')),
        esc(actionSummary || '—') + '<div class="text-[10px] text-slate-500">' + esc(Array.isArray(conds) && conds.length ? conds.length + ' condition(s)' : 'No conditions (always)') + '</div>',
        esc(r.branchId || 'all'),
        active ? badge('Active', 'green') : badge('Disabled', 'slate'),
        esc(r.executionCount || 0),
        '<div class="oxy-row-actions">' +
          (canEdit ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmAutoEdit" data-id="' + esc(r.id) + '">Edit</button>' : '') +
          (canEdit ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmAutoToggle" data-id="' + esc(r.id) + '" data-active="' + (active ? '1' : '0') + '">' + (active ? 'Disable' : 'Enable') + '</button>' : '') +
          (canEdit ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="crmAutoDelete" data-id="' + esc(r.id) + '" data-name="' + esc(r.name || '') + '">Disable</button>' : '') +
        '</div>'
      ];
    });
    html += card('Automation Rules (' + rules.length + ')', tableHtml(['Rule', 'Trigger', 'Actions', 'Branch', 'State', 'Executions', ''], ruleRows, { empty: 'No automation rules configured yet.' }));

    var runRows = runs.slice(0, 100).map(function (r) {
      return [
        esc(fmtDate(r.createdAt)),
        esc(r.ruleName || r.ruleId || '—'),
        esc(prettyLabel(r.triggerEvent || '')),
        esc(r.entityId || '—'),
        statusBadge(r.status || (Number(r.skipped) > 0 ? 'skipped' : 'success')),
        esc(r.summary || r.result || '')
      ];
    });
    html += card('Recent Executions (' + runs.length + ')', tableHtml(['When', 'Rule', 'Trigger', 'Lead', 'Result', 'Details'], runRows, { empty: 'No automation executions recorded yet.' }));
    return html;
  }

  function autoRuleModal(rule) {
    var existingActions = rule ? parseJsonSafe(rule.actionsJson, []) : [{ type: 'set_priority', params: { priority: 'high' } }];
    var existingConds = rule ? parseJsonSafe(rule.conditionsJson, []) : [];
    entOpenModal({
      title: rule ? 'Edit Automation Rule' : 'New Automation Rule',
      subtitle: 'Conditions JSON array (optional) and actions JSON array. Supported actions: ' + AUTO_ACTIONS.join(', ') + '.',
      wide: true,
      html: '<input type="hidden" name="ruleId" value="' + esc(rule ? rule.id : '') + '">' +
        '<div class="oxy-form-grid">' +
          field('Rule name *', inputHtml('name', rule ? rule.name || '' : '', { required: true })) +
          field('Trigger event', selectHtml('triggerEvent', AUTO_TRIGGERS.map(function (t) { return { value: t, label: prettyLabel(t) }; }), rule ? rule.triggerEvent : 'lead_updated')) +
          field('Branch', selectHtml('branchId', branchOptions(rule && rule.branchId && rule.branchId !== 'all' ? rule.branchId : 'all', { all: true, allLabel: 'All branches' }), rule ? (rule.branchId || 'all') : 'all')) +
          field('Status', selectHtml('isActive', [{ value: '1', label: 'Active' }, { value: '0', label: 'Disabled' }], rule ? (Number(rule.isActive) ? '1' : '0') : '1')) +
          field('Description', inputHtml('description', rule ? rule.description || '' : ''), true) +
          field('Conditions JSON', textareaHtml('conditions', JSON.stringify(existingConds), { rows: 4, placeholder: '[{"field":"status","operator":"eq","value":"new"}]' }), true) +
          field('Actions JSON', textareaHtml('actions', JSON.stringify(existingActions, null, 1), { rows: 6, placeholder: '[{"type":"set_priority","params":{"priority":"high"}}]' }), true) +
        '</div>',
      submitText: rule ? 'Save rule' : 'Create rule',
      onSubmit: function (vals) {
        if (!vals.name || !vals.name.trim()) throw new Error('Rule name is required.');
        var conds = parseJsonSafe(vals.conditions || '[]', null);
        if (!Array.isArray(conds)) throw new Error('Conditions must be a valid JSON array.');
        var actions = parseJsonSafe(vals.actions || '[]', null);
        if (!Array.isArray(actions) || !actions.length) throw new Error('Actions must be a non-empty JSON array.');
        for (var i = 0; i < actions.length; i++) {
          if (!actions[i] || typeof actions[i] !== 'object' || !actions[i].type) throw new Error('Each action must be an object with a "type".');
          if (AUTO_ACTIONS.indexOf(String(actions[i].type).toLowerCase()) === -1) throw new Error('Unsupported action type: ' + actions[i].type);
          if (!actions[i].params || typeof actions[i].params !== 'object') actions[i].params = {};
        }
        var body = {
          name: vals.name.trim(),
          description: vals.description || '',
          triggerEvent: vals.triggerEvent || 'lead_updated',
          conditions: conds,
          actions: actions,
          isActive: vals.isActive === '1',
          branchId: vals.branchId || 'all'
        };
        var req = rule
          ? entApi('/enterprise/crm/automation/' + encodeURIComponent(rule.id), { method: 'PATCH', body: body })
          : entApi('/enterprise/crm/automation', { method: 'POST', body: body });
        return req.then(function () { notify(rule ? 'Automation rule updated.' : 'Automation rule created.'); return loadSection('crm-automation'); });
      }
    });
  }

  ACTIONS.crmAutoNew = function () { autoRuleModal(null); };

  ACTIONS.crmAutoEdit = function (ds) {
    if (!ds.id) return;
    entApi('/enterprise/crm/automation' + qs({ branch: activeBranchFilter() || 'all' })).then(function (res) {
      var rule = (res.rules || []).filter(function (r) { return String(r.id) === String(ds.id); })[0];
      if (!rule) throw new Error('Rule not found.');
      autoRuleModal(rule);
    }).catch(function (err) { notify((err && err.message) || 'Could not load rule.', 'error'); });
  };

  ACTIONS.crmAutoToggle = function (ds) {
    if (!ds.id) return;
    var makeActive = ds.active !== '1';
    return entApi('/enterprise/crm/automation/' + encodeURIComponent(ds.id), {
      method: 'PATCH', body: { isActive: makeActive }
    }).then(function () {
      notify('Rule ' + (makeActive ? 'enabled' : 'disabled') + '.');
      return loadSection('crm-automation');
    });
  };

  ACTIONS.crmAutoDelete = function (ds) {
    if (!ds.id) return;
    return confirmAction('Disable automation rule "' + (ds.name || '') + '"? It will no longer run on new triggers; execution history is kept.').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/crm/automation/' + encodeURIComponent(ds.id), { method: 'DELETE' }).then(function () {
        notify('Automation rule disabled.'); return loadSection('crm-automation');
      });
    });
  };

  ACTIONS.crmAutoRunTest = function () {
    entOpenModal({
      title: 'Run Automation Rules on a Lead',
      subtitle: 'Executes all active rules matching the trigger for the selected lead. Dedupe guards prevent duplicate side effects.',
      html: '<div class="oxy-form-grid">' +
        field('Trigger', selectHtml('trigger', AUTO_TRIGGERS.map(function (t) { return { value: t, label: prettyLabel(t) }; }), 'lead_updated')) +
        field('Lead ID *', inputHtml('enquiryId', ENT.selected.leadId || '', { required: true })) +
      '</div>',
      submitText: 'Run rules',
      onSubmit: function (vals) {
        if (!vals.enquiryId) throw new Error('Lead ID is required.');
        return entApi('/enterprise/crm/automation/run', {
          method: 'POST', body: { trigger: vals.trigger || 'lead_updated', enquiryId: String(vals.enquiryId).trim(), context: {} }
        }).then(function (res) {
          var ex = res.executed;
          var cnt = Array.isArray(ex) ? ex.length : (typeof ex === 'number' ? ex : (ex && (ex.executed || ex.count)) || 0);
          notify('Automation run complete: ' + cnt + ' rule execution(s).');
          return loadSection('crm-automation');
        });
      }
    });
  };

  /* =====================================================================
   * 6. CRM: Reports
   * ===================================================================== */
  async function renderCrmReports() {
    var f = getFilter('crmReports', { dateFrom: '', dateTo: '' });
    var both = await Promise.all([
      entApi('/enterprise/crm/reports' + qs({ branch: activeBranchFilter() || 'all', dateFrom: f.dateFrom, dateTo: f.dateTo })),
      entApi('/enterprise/crm/commission-policy').catch(function () { return { policies: [] }; })
    ]);
    var res = both[0];
    var policyRes = both[1] || {};
    var r = res.reports || {};
    var s = r.summary || {};
    var html = pageHeader('CRM Performance Reports', 'Leads by salesperson/team, original vs current ownership, follow-up completion and overdue, transfers, actual closers, source performance and workload.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="crmReportsExport"><span class="material-symbols-outlined text-sm">download</span> Export CSV</button>');

    html += card('Report filters', '<form data-ent-form="crmReportsFilter" class="oxy-form-grid">' +
      field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'all', { all: true }), activeBranchFilter() || 'all')) +
      field('From month/date', inputHtml('dateFrom', f.dateFrom, { type: 'date' })) +
      field('To date', inputHtml('dateTo', f.dateTo, { type: 'date' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div>' +
      '</form>');

    html += card('Summary', metricGrid([
      { label: 'Total Leads', value: s.totalLeads || 0 },
      { label: 'Won', value: s.won || 0 },
      { label: 'Converted', value: s.converted || 0 },
      { label: 'Lost', value: s.lost || 0 },
      { label: 'Unqualified', value: s.unqualified || 0 },
      { label: 'Conversion Rate', value: (s.conversionRate || 0) + '%' },
      { label: 'Pipeline Value', value: fmtMoney(s.pipelineValue || 0, 'INR') },
      { label: 'Won Value', value: fmtMoney(s.wonValue || 0, 'INR') }
    ]), '', 'mt-4');

    var fc = r.forecast || {};
    var fcRows = (fc.byStage || []).map(function (x) {
      return [esc(x.label || x.stage || '—'), esc((x.probability || 0) + '%'), esc(x.count || 0), esc(fmtMoney(x.value || 0, 'INR')), esc(fmtMoney(x.weightedValue || 0, 'INR'))];
    });
    html += card('Forecast (open value weighted by stage probability)', metricGrid([
      { label: 'Weighted Forecast', value: fmtMoney(fc.weightedValue || 0, 'INR') },
      { label: 'Open Pipeline', value: fmtMoney(fc.openValue || 0, 'INR') }
    ]) + tableHtml(['Stage', 'Probability', 'Leads', 'Value', 'Weighted'], fcRows, { empty: 'No open leads with value.' }));

    var policy = (policyRes.policies || []).filter(function (p) { return !p.teamId; })[0] || null;
    var policyText = policy
      ? esc(prettyLabel(policy.mode)) + ' · ' + esc(policy.ratePercent) + '% of the lead value' + (policy.mode === 'split' ? ' (owner ' + esc(policy.ownerSharePercent) + '%, closer ' + esc(policy.closerSharePercent) + '%, other contributors ' + esc(policy.contributorSharePercent) + '%)' : '')
      : 'No commission policy configured. Conversions are recorded without commission amounts.';
    var commRows = (r.commissionBySalesperson || []).map(function (x) {
      return [esc(x.userName || x.userId), esc(x.conversions || 0), esc(x.asCloser || 0), esc(x.asOriginalOwner || 0), esc(x.asContributor || 0), esc(fmtMoney(x.commission || 0, 'INR'))];
    });
    var policyForm = policyRes.canConfigure ? '<form data-ent-form="crmCommissionPolicy" class="oxy-form-grid mt-3">' +
      field('Attribution', selectHtml('mode', [{ value: 'closer', label: 'Closing salesperson' }, { value: 'original_owner', label: 'Original owner' }, { value: 'split', label: 'Split' }], policy ? policy.mode : 'closer')) +
      field('Rate (% of lead value)', inputHtml('ratePercent', policy ? policy.ratePercent : 0, { type: 'number', min: 0, max: 100, step: '0.01' })) +
      field('Owner share % (split)', inputHtml('ownerSharePercent', policy ? policy.ownerSharePercent : 0, { type: 'number', min: 0, max: 100, step: '0.01' })) +
      field('Closer share % (split)', inputHtml('closerSharePercent', policy ? policy.closerSharePercent : 100, { type: 'number', min: 0, max: 100, step: '0.01' })) +
      field('Contributors share % (split)', inputHtml('contributorSharePercent', policy ? policy.contributorSharePercent : 0, { type: 'number', min: 0, max: 100, step: '0.01' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save policy</button></div></form>' : '';
    html += card('Commission Attribution (' + esc(r.conversionCount || 0) + ' active conversions)', '<div class="text-xs text-slate-500 mb-2">' + policyText + '</div>' +
      tableHtml(['Salesperson', 'Credited conversions', 'As closer', 'As original owner', 'As contributor', 'Commission'], commRows, { empty: 'No commission recorded yet.' }) + policyForm);

    var tgtRows = (r.teamTargets || []).map(function (x) {
      return [esc(x.teamName || '—'), esc(prettyLabel(x.period || 'monthly')), esc(x.actualLeads + ' / ' + x.targetLeads), esc(x.actualWon + ' / ' + x.targetWon), esc(fmtMoney(x.actualValue || 0, 'INR') + ' / ' + fmtMoney(x.targetValue || 0, 'INR'))];
    });
    if (tgtRows.length) html += card('Team Targets (current period)', tableHtml(['Team', 'Period', 'Leads', 'Won', 'Won value'], tgtRows));

    var branchRows = (r.byBranch || []).map(function (x) {
      return [esc(branchLabelJs(x.branchId)), esc(x.total || 0), esc(x.won || 0), esc(x.lost || 0), esc((x.conversionRate || 0) + '%'), esc(fmtMoney(x.pipelineValue || 0, 'INR')), esc(fmtMoney(x.wonValue || 0, 'INR'))];
    });
    html += card('Leads by Branch', tableHtml(['Branch', 'Leads', 'Won', 'Lost', 'Win rate', 'Open Value', 'Won Value'], branchRows, { empty: 'No branch data.' }));

    var lostRows = (r.lostReasons || []).map(function (x) {
      return [esc(x.reason || '—'), esc(x.count || 0), esc(fmtMoney(x.value || 0, 'INR'))];
    });
    html += card('Lost Reasons', tableHtml(['Reason', 'Leads', 'Value lost'], lostRows, { empty: 'No lost leads.' }));

    var salesRows = (r.bySalesperson || []).map(function (x) {
      return [esc(x.ownerName || '—'), esc(x.total || 0), esc(x.won || 0), esc(x.lost || 0), esc(x.currentCount || 0), esc(fmtMoney(x.pipelineValue || 0, 'INR')), esc((x.conversionRate || 0) + '%')];
    });
    html += card('Leads by Salesperson', tableHtml(['Salesperson', 'Leads', 'Won', 'Lost', 'Current', 'Pipeline Value', 'Conversion'], salesRows, { empty: 'No salesperson data.' }));

    var teamRows = (r.byTeam || []).map(function (x) {
      return [esc(x.teamName || x.teamId || '—'), esc(x.total || 0), esc(x.won || 0), esc(x.lost || 0), esc(fmtMoney(x.pipelineValue || 0, 'INR'))];
    });
    html += card('Leads by Team', tableHtml(['Team', 'Leads', 'Won', 'Lost', 'Pipeline Value'], teamRows, { empty: 'No team data yet.' }));

    var ovcRows = (r.originalVsCurrent || []).map(function (x) {
      return [esc(x.ownerName || '—'), esc(x.originalCount || 0), esc(x.retained || 0), esc(x.moved || 0), esc(x.currentCount || 0)];
    });
    html += card('Original Owner vs Current Owner', tableHtml(['Owner', 'Original Leads', 'Retained', 'Moved Away', 'Current Leads'], ovcRows, { empty: 'No ownership data.' }));

    var fuRows = (r.followupsBySalesperson || []).map(function (x) {
      return [esc(x.userName || '—'), esc(x.total || 0), esc(x.pending || 0), esc(x.completed || 0), esc(x.overdue || 0), esc((x.completionRate || 0) + '%')];
    });
    html += card('Follow-ups by Salesperson', tableHtml(['Salesperson', 'Total', 'Pending', 'Completed', 'Overdue', 'Completion %'], fuRows, { empty: 'No follow-up data.' }));

    var closerRows = (r.actualClosers || []).map(function (x) {
      return [esc(x.closerName || '—'), esc(x.won || 0), esc(fmtMoney(x.wonValue || 0, 'INR'))];
    });
    html += card('Actual Closers (preserved through handovers)', tableHtml(['Closer', 'Won', 'Won Value'], closerRows, { empty: 'No closed leads yet.' }));

    var srcRows = (r.sourcePerformance || []).map(function (x) {
      return [esc(x.source || '—'), esc(x.total || 0), esc(x.won || 0), esc(x.lost || 0), esc((x.conversionRate || 0) + '%'), esc(fmtMoney(x.pipelineValue || 0, 'INR'))];
    });
    html += card('Source Performance', tableHtml(['Source', 'Leads', 'Won', 'Lost', 'Conversion', 'Pipeline Value'], srcRows, { empty: 'No source data.' }));

    var wlRows = (r.workload || []).map(function (x) {
      return [esc(x.currentOwnerName || x.currentOwnerId || 'Unassigned'), esc(x.activeLeads || 0)];
    });
    html += card('Salesperson Workload (active leads)', tableHtml(['Owner', 'Active Leads'], wlRows, { empty: 'No active workload.' }));

    var trRows = (r.transfers || []).map(function (h) {
      return [esc(fmtDate(h.createdAt)), esc(h.enquiryId || ''), esc(h.fromOwnerName || h.fromOwnerId || '—') + ' → ' + esc(h.toOwnerName || h.toOwnerId || '—'), esc(prettyLabel(h.handoverType || '')), statusBadge(h.status || ''), esc(h.reason || '')];
    });
    html += card('Transfers & Temporary Handovers', tableHtml(['When', 'Lead', 'From → To', 'Type', 'Status', 'Reason'], trRows, { empty: 'No transfers recorded.' }));

    html += '<div class="text-[11px] text-slate-500">Generated ' + esc(fmtDate(res.generatedAt)) + ' from live records.</div>';
    return html;
  }

  FORMS.crmReportsFilter = function (form) {
    var v = formValues(form);
    if (v.branchId && typeof appState !== 'undefined' && appState) {
      if (v.branchId === 'all') appState.activeBranchId = 'all';
      else { appState.activeBranchId = v.branchId; try { if (typeof updateBranchFilterUI === 'function') updateBranchFilterUI(); } catch (e) {} }
    }
    ENT.filters.crmReports = { dateFrom: v.dateFrom || '', dateTo: v.dateTo || '' };
    return loadSection('crm-reports');
  };

  FORMS.crmCommissionPolicy = function (form) {
    var v = formValues(form);
    return entApi('/enterprise/crm/commission-policy', {
      method: 'PUT',
      body: {
        mode: v.mode || 'closer', ratePercent: Number(v.ratePercent || 0),
        ownerSharePercent: Number(v.ownerSharePercent || 0), closerSharePercent: Number(v.closerSharePercent || 0), contributorSharePercent: Number(v.contributorSharePercent || 0)
      }
    }).then(function () { notify('Commission policy saved. It applies to leads won from now on.'); return loadSection('crm-reports'); });
  };

  ACTIONS.crmReportsExport = function () {
    return entDownload('/enterprise/crm/reports/export' + qs({ branch: activeBranchFilter() || 'all' }), 'oxyfit_crm_report.csv')
      .then(function (name) { notify('Exported ' + name); });
  };

  /* =====================================================================
   * 7. PT Confirmation Workflow — sessions, actions, disputes, settings
   * ===================================================================== */
  var PT_STATUSES = [
    'scheduled', 'awaiting_client_confirmation', 'trainer_arrived', 'confirmed', 'in_progress',
    'awaiting_completion_confirmation', 'completed', 'client_disputed',
    'client_absent', 'trainer_absent', 'cancelled', 'rescheduled', 'escalated'
  ];
  var PT_TERMINAL = ['completed', 'client_absent', 'trainer_absent', 'cancelled', 'rescheduled'];

  function ptRole() {
    var r = normRole();
    if (isMemberJs()) return 'member';
    if (isManagerJs()) return 'manager';
    if (r === 'staff') return 'staff';
    return r;
  }

  function ptSessionStatus(s) {
    return String((s && (s.confirmationStatus || s.status)) || 'scheduled').toLowerCase();
  }

  async function renderPtSessions() {
    if (ENT.selected.sessionId) return renderPtSessionDetail(ENT.selected.sessionId);
    var f = getFilter('ptSessions', { status: '', pending: false, from: '', to: '' });
    var res = await entApi('/enterprise/pt/sessions' + qs({
      status: f.status, pending: f.pending, from: f.from, to: f.to
    }));
    var sessions = res.sessions || [];
    var role = ptRole();
    var canSchedule = role === 'staff' || role === 'manager';
    var canManage = role === 'manager' || entCan('pt', 'manage');

    var html = pageHeader('PT Session Confirmation Workflow',
      'Trainer assigns client → schedules session → client confirms or disputes → trainer records outcome → client confirms completion. Every transition is audited.',
      (canSchedule ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptSessionSchedule"><span class="material-symbols-outlined text-sm">add</span> Schedule Session</button>' : '') +
      (canManage ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptProcessDeadlines"><span class="material-symbols-outlined text-sm">schedule</span> Process Deadlines</button>' : ''));

    if (role === 'manager') {
      var gateInfo = '';
      html += card('Trainer availability gate', '<div class="text-xs text-slate-600">Trainers with pending client confirmations cannot receive new active clients unless a manager records an approved override with reason. Check a trainer:</div>' +
        '<form data-ent-form="ptTrainerGate" class="oxy-form-grid mt-3">' +
        field('Trainer', selectHtml('trainerId', userOptions('', { placeholder: 'Select trainer…' }), '')) +
        '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-secondary oxy-btn-sm">Check gate</button></div>' +
        '</form><div id="oxy-pt-gate-result" class="mt-2"></div>' + gateInfo);
    }

    html += card('Session filters', '<form data-ent-form="ptSessionsFilter" class="oxy-form-grid">' +
      field('Status', selectHtml('status', [{ value: '', label: 'All statuses' }].concat(PT_STATUSES.map(function (s) { return { value: s, label: prettyLabel(s) }; })), f.status)) +
      field('From date', inputHtml('from', f.from, { type: 'date' })) +
      field('To date', inputHtml('to', f.to, { type: 'date' })) +
      '<div class="flex items-end">' + checkboxHtml('pending', f.pending, 'Only pending / disputed / escalated') + '</div>' +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div>' +
      '</form>');

    var rows = sessions.map(function (s) {
      var status = ptSessionStatus(s);
      return [
        esc(s.sessionDate || '—') + '<div class="text-[10px] text-slate-500">' + esc((s.startTime || '') + (s.endTime ? ' – ' + s.endTime : '')) + '</div>',
        '<div class="font-semibold">' + esc(s.clientName || s.memberId || '—') + '</div><div class="text-[10px] text-slate-500">Trainer: ' + esc(s.trainerName || s.trainerId || '—') + '</div>',
        esc(s.branchId || '—'),
        statusBadge(s.displayStatus || status) + (s.displayStatus && s.displayStatus !== status ? '<div class="text-[10px] text-slate-500">' + esc(prettyLabel(status)) + '</div>' : ''),
        '<div class="text-[10px] text-slate-500">' + (s.originalTrainerId ? 'Substitute trainer · ' : '') + (s.reminderCount ? s.reminderCount + ' reminder(s)' : '') + (s.releaseStatus ? ' · ' + esc(s.releaseStatus) : '') + '</div>',
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptSessionOpen" data-id="' + esc(s.id) + '">Open</button>'
      ];
    });
    html += card('Sessions (' + sessions.length + ')', tableHtml(['Date / Time', 'Client / Trainer', 'Branch', 'Status', 'Flags', ''], rows, { empty: 'No PT sessions found. Schedule a session from an active trainer assignment.' }));
    return html;
  }

  FORMS.ptSessionsFilter = function (form) {
    var v = formValues(form);
    ENT.filters.ptSessions = { status: v.status || '', pending: !!v.pending, from: v.from || '', to: v.to || '' };
    return loadSection('pt-sessions');
  };

  ACTIONS.ptSessionOpen = function (ds) {
    if (!ds.id) return;
    ENT.selected.sessionId = ds.id;
    return loadSection('pt-sessions');
  };

  ACTIONS.ptSessionBack = function () {
    ENT.selected.sessionId = null;
    return loadSection('pt-sessions');
  };

  FORMS.ptTrainerGate = function (form) {
    var v = formValues(form);
    if (!v.trainerId) throw new Error('Select a trainer first.');
    return entApi('/enterprise/pt/trainer-gate' + qs({ trainerId: v.trainerId })).then(function (res) {
      var g = res.gate || {};
      var host = document.getElementById('oxy-pt-gate-result');
      if (host) {
        host.innerHTML = g.blocked
          ? '<div class="oxy-inline-msg is-error"><strong>Blocked:</strong> ' + esc(g.message || 'Trainer has pending confirmations.') + ' (' + esc(g.pendingCount || 0) + ' pending)</div>'
          : '<div class="oxy-inline-msg is-success">Trainer is available for new active client assignments.</div>';
      }
      return false;
    });
  };

  ACTIONS.ptSessionSchedule = function () {
    entApi('/api/pt/assignments').then(function (res) {
      var all = res.assignments || [];
      var active = all.filter(function (a) { return String(a.status || '').toLowerCase() === 'active'; });
      if (!active.length) {
        notify('No active PT assignments found. Assign a trainer to a client first.', 'error');
        return;
      }
      var opts = active.map(function (a) {
        return { value: a.id, label: (a.memberName || a.memberId) + ' · Trainer: ' + (a.trainerName || a.trainerId) + ' (' + (a.branchId || '') + ')' };
      });
      entOpenModal({
        title: 'Schedule PT Session',
        subtitle: 'The client is immediately notified and the session enters Awaiting client confirmation.',
        html: '<div class="oxy-form-grid">' +
          field('Active assignment *', selectHtml('assignmentId', [{ value: '', label: 'Select assignment…' }].concat(opts), '', { required: true })) +
          field('Session date *', inputHtml('sessionDate', todayStr(), { type: 'date', required: true })) +
          field('Start time', inputHtml('startTime', '09:00', { type: 'time' })) +
          field('End time', inputHtml('endTime', '10:00', { type: 'time' })) +
          field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
        '</div>',
        submitText: 'Schedule & notify client',
        onSubmit: function (vals) {
          if (!vals.assignmentId) throw new Error('Select an active assignment.');
          if (!vals.sessionDate) throw new Error('Session date is required.');
          return entApi('/enterprise/pt/sessions/schedule', {
            method: 'POST',
            body: {
              assignmentId: vals.assignmentId, sessionDate: vals.sessionDate,
              startTime: vals.startTime || '', endTime: vals.endTime || '', notes: (vals.notes || '').trim()
            }
          }).then(function (res) {
            notify('Session scheduled; awaiting client confirmation.');
            if (res.session && res.session.id) ENT.selected.sessionId = res.session.id;
            return loadSection('pt-sessions');
          });
        }
      });
    }).catch(function (err) { notify((err && err.message) || 'Could not load assignments.', 'error'); });
  };

  ACTIONS.ptProcessDeadlines = function () {
    return entApi('/enterprise/pt/workflow/process-deadlines', { method: 'POST', body: {} }).then(function (res) {
      var r = res.result || {};
      notify('Deadlines processed: ' + (r.reminders || 0) + ' reminder(s), ' + (r.escalated || 0) + ' escalation(s).');
      return loadSection(ENT.currentSection);
    });
  };

  async function renderPtSessionDetail(sessionId) {
    var res = await entApi('/enterprise/pt/sessions/' + encodeURIComponent(sessionId));
    var s = res.session || {};
    var events = res.events || [];
    var disputes = res.disputes || [];
    var status = ptSessionStatus(s);
    var role = ptRole();
    var isTrainer = role === 'staff' || (currentUser().id && String(s.trainerId || '') === String(currentUser().id));
    var isTerminal = PT_TERMINAL.indexOf(status) !== -1;
    var active = !isTerminal;

    var html = pageHeader('PT Session — ' + prettyLabel(status),
      (s.clientName || s.memberId || 'Client') + ' · ' + (s.sessionDate || '') + ' ' + (s.startTime || '') + ' · Trainer: ' + (s.trainerName || s.trainerId || '—'),
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptSessionBack"><span class="material-symbols-outlined text-sm">arrow_back</span> Back to sessions</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh">Refresh</button>');

    html += '<div class="grid grid-cols-1 lg:grid-cols-2 gap-4">';
    html += card('Session', detailList([
      ['Session ID', s.id],
      ['Assignment', s.assignmentId],
      ['Client', s.clientName || s.memberId],
      ['Trainer', s.trainerName || s.trainerId],
      ['Branch', s.branchId],
      ['Date', s.sessionDate],
      ['Time', (s.startTime || '—') + (s.endTime ? ' – ' + s.endTime : '')],
      ['Status', statusBadge(s.displayStatus || status) + ' <span class="text-[10px] text-slate-500">' + esc(prettyLabel(status)) + '</span>', true],
      ['Trainer arrived', s.trainerArrivedAt ? fmtDate(s.trainerArrivedAt) : '—'],
      ['Member confirmed', s.clientConfirmedAt ? fmtDate(s.clientConfirmedAt) : '—'],
      ['Substituted for', s.originalTrainerId ? (s.originalTrainerId + (s.substitutionReason ? ' — ' + s.substitutionReason : '')) : '—'],
      ['PT invoice', s.clientInvoiceId || 'Not linked to a package'],
      ['Client notified', s.clientNotifiedAt ? fmtDate(s.clientNotifiedAt) : '—'],
      ['Confirmation deadline', s.confirmationDeadline ? fmtDate(s.confirmationDeadline) : '—'],
      ['Reminders sent', s.reminderCount || 0],
      ['Release status', s.releaseStatus || '—'],
      ['Trainer outcome', s.trainerOutcome || '—'],
      ['Outcome notes', s.outcomeNotes || '—'],
      ['Dispute reason', s.disputeReason || '—'],
      ['Notes', s.notes || '—']
    ]));
    html += card('Allowed next steps', buildPtActionPanel(s, status, role, isTrainer, active, isTerminal));
    html += '</div>';

    // State machine reference
    html += card('Workflow states', '<div class="text-[11px] text-slate-600 leading-relaxed">' +
      PT_STATUSES.map(function (st) { return '<span class="inline-block mr-1 mb-1">' + statusBadge(st) + '</span>'; }).join('') +
      '</div><div class="text-[11px] text-slate-500 mt-2">Transition guards are enforced server-side with row-level locking. Trainer availability is only released at terminal states or by authorised manager verification, depending on the configured release mode.</div>');

    var evHtml = timelineHtml(events, function (e) {
      return '<div class="font-semibold text-slate-800">' + esc(prettyLabel(e.action || '')) + ' ' +
        (e.fromStatus || e.toStatus ? '<span class="text-[10px] font-normal text-slate-500">' + esc(prettyLabel(e.fromStatus || '')) + ' → ' + esc(prettyLabel(e.toStatus || '')) + '</span>' : '') + '</div>' +
        (e.note ? '<div class="text-slate-600">' + esc(e.note) + '</div>' : '') +
        '<div class="text-[10px] text-slate-400">By ' + esc(e.actorName || e.actorId || 'system') + ' · ' + esc(prettyLabel(e.actorRole || '')) + '</div>';
    });
    html += card('Audit timeline (' + events.length + ')', evHtml);

    if (disputes.length) {
      var dRows = disputes.map(function (d) {
        return [
          esc(fmtDate(d.createdAt)), esc(d.raisedByName || d.raisedBy || '—'), esc(d.reason || ''),
          statusBadge(d.status || 'open'), esc(d.resolution || '—'), esc(d.resolvedAt ? fmtDate(d.resolvedAt) : '—')
        ];
      });
      html += card('Disputes (' + disputes.length + ')', tableHtml(['Raised', 'By', 'Reason', 'Status', 'Resolution', 'Resolved'], dRows));
    }
    return html;
  }

  function buildPtActionPanel(s, status, role, isTrainer, active, isTerminal) {
    var btns = [];
    function btn(action, label, cls) {
      btns.push('<button type="button" class="oxy-btn ' + (cls || 'oxy-btn-primary') + ' oxy-btn-sm" data-ent-action="ptSessionAction" data-id="' + esc(s.id) + '" data-act="' + esc(action) + '">' + esc(label) + '</button>');
    }
    if (role === 'member') {
      if (['awaiting_client_confirmation', 'scheduled', 'trainer_arrived'].indexOf(status) !== -1) {
        btn('client_confirm', 'Confirm session', 'oxy-btn-success');
        btn('client_dispute', 'Dispute session', 'oxy-btn-danger');
      }
      if (status === 'awaiting_completion_confirmation') {
        btn('client_confirm_completion', 'Confirm completion', 'oxy-btn-success');
        btn('client_dispute', 'Dispute completion', 'oxy-btn-danger');
      }
      if (!btns.length) return '<div class="text-xs text-slate-500">No actions are available to you for this session in its current state.</div>';
      return '<div class="oxy-row-actions">' + btns.join('') + '</div><div class="text-[11px] text-slate-500 mt-2">Your confirmation is recorded with timestamp and audit trail. Disputes are reviewed by a manager.</div>';
    }
    if (isTrainer) {
      if (['awaiting_client_confirmation', 'scheduled', 'confirmed'].indexOf(status) !== -1) btn('trainer_arrive', 'I have arrived', 'oxy-btn-secondary');
      if (status === 'confirmed' || (status === 'trainer_arrived' && s.clientConfirmedAt)) btn('trainer_start', 'Start session', 'oxy-btn-primary');
      if (['in_progress', 'confirmed'].indexOf(status) !== -1) btn('trainer_record_outcome', 'Record outcome', 'oxy-btn-success');
    }
    if (active) {
      btn('reschedule', 'Reschedule', 'oxy-btn-secondary');
      btn('cancel', 'Cancel session', 'oxy-btn-danger');
      if (['awaiting_client_confirmation', 'awaiting_completion_confirmation', 'client_disputed', 'scheduled'].indexOf(status) !== -1) btn('escalate', 'Escalate to manager', 'oxy-btn-secondary');
    }
    if (role === 'manager' && ['scheduled', 'awaiting_client_confirmation', 'confirmed', 'trainer_arrived', 'escalated'].indexOf(status) !== -1) {
      btn('substitute', 'Substitute trainer', 'oxy-btn-secondary');
    }
    if (role === 'manager' && !isTerminal) {
      btn('manager_complete', 'Manager verify complete', 'oxy-btn-success');
      btn('manager_verify', 'Manager verify', 'oxy-btn-secondary');
      btn('verify_no_show', 'Verify no-show', 'oxy-btn-secondary');
      btn('manual_complete', 'Manual completion', 'oxy-btn-secondary');
    }
    if (!btns.length) return '<div class="text-xs text-slate-500">No further actions are available in this state.</div>';
    return '<div class="oxy-row-actions flex-wrap">' + btns.join('') + '</div>' +
      '<div class="text-[11px] text-slate-500 mt-2">All actions are validated against the session state machine and recorded in the audit log with your identity and UTC timestamp.</div>';
  }

  ACTIONS.ptSessionAction = function (ds) {
    if (!ds.id || !ds.act) return;
    var action = ds.act;
    var needsOutcome = action === 'trainer_record_outcome' || action === 'manager_complete' || action === 'manager_verify' || action === 'verify_no_show' || action === 'manual_complete';
    var needsReschedule = action === 'reschedule';
    var needsSubstitute = action === 'substitute';
    var needsNote = ['substitute', 'client_dispute', 'trainer_record_outcome', 'cancel', 'reschedule', 'escalate', 'manager_complete', 'manager_verify', 'verify_no_show', 'manual_complete'].indexOf(action) !== -1;
    var titles = {
      client_confirm: 'Confirm PT session', client_dispute: 'Dispute PT session', client_confirm_completion: 'Confirm session completion',
      trainer_arrive: 'Record trainer arrival', substitute: 'Substitute trainer',
      trainer_start: 'Start PT session', trainer_record_outcome: 'Record session outcome', cancel: 'Cancel session',
      reschedule: 'Reschedule session', escalate: 'Escalate to manager', manager_complete: 'Manager complete session',
      manager_verify: 'Manager verify session', verify_no_show: 'Verify no-show', manual_complete: 'Manual completion'
    };
    var html = '<div class="oxy-form-grid">';
    if (needsOutcome) {
      html += field('Outcome', selectHtml('outcome', action === 'trainer_record_outcome'
        ? [{ value: 'completed', label: 'Completed — await client confirmation' }, { value: 'client_absent', label: 'Client absent (documented no-show)' }, { value: 'trainer_absent', label: 'Trainer absent' }, { value: 'client_disputed', label: 'Client disputed' }]
        : [{ value: 'completed', label: 'Completed' }, { value: 'client_absent', label: 'Client absent (no-show)' }, { value: 'trainer_absent', label: 'Trainer absent' }, { value: 'cancelled', label: 'Cancelled' }], 'completed'));
    }
    if (needsSubstitute) {
      html += field('Substitute trainer *', selectHtml('substituteTrainerId', userOptions('', { placeholder: 'Select trainer…', crmOnly: true }), ''));
    }
    if (needsReschedule) {
      html += field('New date *', inputHtml('sessionDate', todayStr(), { type: 'date', required: true }));
      html += field('New start time', inputHtml('startTime', '09:00', { type: 'time' }));
      html += field('New end time', inputHtml('endTime', '10:00', { type: 'time' }));
    }
    html += field(needsNote ? 'Reason / note *' : 'Note (optional)', textareaHtml('note', '', { rows: 3 }), true) + '</div>';
    entOpenModal({
      title: titles[action] || prettyLabel(action),
      subtitle: 'This action is audited. Ensure the details are accurate before submitting.',
      html: html,
      submitText: 'Submit action',
      onSubmit: function (vals) {
        var note = String(vals.note || '').trim();
        if (needsNote && !note) throw new Error('A reason / note is required for this action.');
        if (needsReschedule && !vals.sessionDate) throw new Error('A new session date is required to reschedule.');
        var body = { action: action, note: note };
        if (needsOutcome) body.outcome = vals.outcome || 'completed';
        if (needsSubstitute) {
          if (!vals.substituteTrainerId) throw new Error('Choose the substitute trainer.');
          body.substituteTrainerId = vals.substituteTrainerId;
        }
        if (needsReschedule) {
          body.sessionDate = vals.sessionDate;
          body.startTime = vals.startTime || '';
          body.endTime = vals.endTime || '';
        }
        return entApi('/enterprise/pt/sessions/' + encodeURIComponent(ds.id) + '/action', { method: 'POST', body: body }).then(function (res) {
          notify('Session updated: ' + prettyLabel((res && res.status) || 'updated') + '.');
          if (needsReschedule && res && res.session && res.session.id) {
            ENT.selected.sessionId = res.session.id;
          }
          return loadSection(ENT.currentSection);
        });
      }
    });
  };

  // ---------------- PT disputes ----------------
  async function renderPtDisputes() {
    var res = await entApi('/enterprise/pt/disputes');
    var disputes = res.disputes || [];
    var html = pageHeader('PT Disputes', 'Client-raised session and completion disputes requiring manager resolution and documented outcome.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh">Refresh</button>');
    var rows = disputes.map(function (d) {
      return [
        esc(fmtDate(d.createdAt)),
        esc(d.sessionDate || d.sessionId || '—'),
        esc(d.memberId || '—'),
        esc(d.raisedByName || d.raisedBy || '—'),
        esc(d.reason || ''),
        statusBadge(d.status || 'open'),
        esc(d.resolution || '—'),
        '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptSessionOpen" data-id="' + esc(d.sessionId) + '">Open session</button>' +
          (String(d.status || '') === 'open' ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptDisputeResolve" data-id="' + esc(d.id) + '">Resolve</button>' : '') +
        '</div>'
      ];
    });
    html += card('Disputes (' + disputes.length + ')', tableHtml(['Raised', 'Session date', 'Client', 'Raised by', 'Reason', 'Status', 'Resolution', ''], rows, { empty: 'No disputes recorded.' }));
    return html;
  }

  ACTIONS.ptDisputeResolve = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Resolve PT Dispute',
      subtitle: 'The resolution note and final outcome are recorded permanently against the session and dispute.',
      html: '<div class="oxy-form-grid">' +
        field('Final outcome', selectHtml('outcome', [
          { value: 'completed', label: 'Completed' }, { value: 'client_absent', label: 'Client absent' },
          { value: 'trainer_absent', label: 'Trainer absent' }, { value: 'cancelled', label: 'Cancelled' }
        ], 'completed')) +
        field('Resolution note *', textareaHtml('resolution', '', { rows: 4 }), true) +
      '</div>',
      submitText: 'Resolve dispute',
      onSubmit: function (vals) {
        if (!vals.resolution || vals.resolution.trim().length < 3) throw new Error('A resolution note is required.');
        return entApi('/enterprise/pt/disputes/' + encodeURIComponent(ds.id) + '/resolve', {
          method: 'POST', body: { resolution: vals.resolution.trim(), outcome: vals.outcome || 'completed' }
        }).then(function () {
          notify('Dispute resolved.');
          return loadSection('pt-disputes');
        });
      }
    });
  };

  // ---------------- PT workflow settings ----------------
  async function renderPtSettings() {
    var res = await entApi('/enterprise/pt/workflow/settings');
    var st = res.settings || {};
    var role = ptRole();
    var canEdit = role === 'manager' || entCan('pt', 'configure') || entCan('pt', 'manage');
    var html = pageHeader('PT Workflow Settings', 'Configure confirmation deadlines, reminder cadence, maximum reminders, auto-escalation and trainer availability release rules.');

    var formHtml = '<form data-ent-form="ptSettingsSave" class="oxy-form-grid">' +
      field('Confirmation deadline (hours)', inputHtml('confirmationDeadlineHours', st.confirmationDeadlineHours || 24, { type: 'number', min: 1, max: 720 })) +
      field('Reminder interval (hours)', inputHtml('reminderIntervalHours', st.reminderIntervalHours || 6, { type: 'number', min: 1, max: 168 })) +
      field('Max reminders', inputHtml('maxReminders', st.maxReminders !== undefined ? st.maxReminders : 2, { type: 'number', min: 0, max: 20 })) +
      field('Auto-escalate after (hours)', inputHtml('autoEscalateAfterHours', st.autoEscalateAfterHours || 48, { type: 'number', min: 1, max: 1440 })) +
      field('Trainer release mode', selectHtml('trainerReleaseMode', [
        { value: 'terminal_or_manager', label: 'Terminal state or manager verification' },
        { value: 'terminal_only', label: 'Terminal state only' },
        { value: 'manager_only', label: 'Manager verification only' }
      ], st.trainerReleaseMode || 'terminal_or_manager'), true) +
      (canEdit ? '<div class="oxy-row-actions" style="grid-column:1/-1"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save workflow settings</button></div>' : '<div class="text-[11px] text-slate-500" style="grid-column:1/-1">You do not have permission to modify workflow settings.</div>') +
      '</form>';
    html += card('Confirmation & release rules', formHtml);

    html += card('Deadline processor', '<div class="text-xs text-slate-600">Run the reminder/escalation processor on demand (scheduled tasks also invoke the same service automatically where configured).</div>' +
      (canEdit ? '<div class="mt-2"><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptProcessDeadlines">Process deadlines now</button></div>' : ''));
    return html;
  }

  FORMS.ptSettingsSave = function (form) {
    var v = formValues(form);
    var body = {
      confirmationDeadlineHours: n(v.confirmationDeadlineHours, 24),
      reminderIntervalHours: n(v.reminderIntervalHours, 6),
      maxReminders: n(v.maxReminders, 2),
      autoEscalateAfterHours: n(v.autoEscalateAfterHours, 48),
      trainerReleaseMode: v.trainerReleaseMode || 'terminal_or_manager'
    };
    if (!body.confirmationDeadlineHours || body.confirmationDeadlineHours < 1) throw new Error('Confirmation deadline must be at least 1 hour.');
    return entApi('/enterprise/pt/workflow/settings', { method: 'PUT', body: body }).then(function () {
      notify('PT workflow settings saved.');
      return loadSection('pt-settings');
    });
  };

  /* =====================================================================
   * 8. PT Finance — summary, client invoices, packages, trainer rates, settlements
   * ===================================================================== */
  function ptFinAllowed(action) {
    if (isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager') return true;
    return hasModulePerm('pt_finance', action || 'view') || hasModulePerm('financials', action || 'view');
  }

  function ptSettleAllowed(action) {
    if (isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager') return true;
    return hasModulePerm('pt_settlements', action || 'view');
  }

  async function renderPtFinanceSummary() {
    var res = await entApi('/enterprise/pt/finance/summary' + qs({ branch: activeBranchFilter() || 'all' }));
    var s = res.summary || {};
    var html = pageHeader('PT Finance Overview', 'Separate PT financial module: client packages/invoices, collections, trainer settlements and branch/trainer profitability.',
      '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="goto" data-section="pt-invoices">Client Invoices</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-settlements">Trainer Settlements</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh"><span class="material-symbols-outlined text-sm">refresh</span> Refresh</button>');

    var profitTone = n(s.profitability, 0) >= 0 ? 'text-emerald-700' : 'text-red-600';
    html += card('PT Financial Summary', metricGrid([
      { label: 'Client Invoice Revenue', value: fmtMoney(s.clientInvoiceRevenue, 'INR') },
      { label: 'Collected', value: fmtMoney(s.collected, 'INR') },
      { label: 'Outstanding', value: fmtMoney(s.outstanding, 'INR') },
      { label: 'Invoices', value: s.invoiceCount || 0, sub: (s.unpaidInvoices || 0) + ' unpaid' },
      { label: 'Completed / Total Sessions', value: s.completedSessions || 0, sub: (s.pendingConfirmations || 0) + ' pending confirmation' },
      { label: 'Escalated / Disputed', value: (s.escalatedSessions || 0) + ' / ' + (s.disputedSessions || 0) },
      { label: 'Settlements Pending', value: fmtMoney(s.trainerPayoutsPending, 'INR'), sub: (s.settlementCount || 0) + ' statements' },
      { label: 'Settlements Approved', value: fmtMoney(s.trainerPayoutsApproved, 'INR') },
      { label: 'Settlements Paid', value: fmtMoney(s.trainerPayoutsPaid, 'INR') },
      { label: 'Profitability (revenue − payouts)', value: '<span class="' + profitTone + '">' + fmtMoney(s.profitability, 'INR') + '</span>', raw: true }
    ]));

    var trRows = (s.byTrainer || []).map(function (t) {
      return [esc(t.trainerName || t.trainerId || '—'), esc(t.invoices || 0), esc(fmtMoney(t.revenue, 'INR')), esc(fmtMoney(t.collected, 'INR')), esc(fmtMoney(t.outstanding, 'INR'))];
    });
    html += card('Trainer-wise PT Revenue', tableHtml(['Trainer', 'Invoices', 'Revenue', 'Collected', 'Outstanding'], trRows, { empty: 'No trainer-linked PT invoices yet.' }));

    var brRows = (s.byBranch || []).map(function (b) {
      return [esc(b.branchId || '—'), esc(b.invoices || 0), esc(fmtMoney(b.revenue, 'INR')), esc(fmtMoney(b.collected, 'INR')), esc(fmtMoney(b.outstanding, 'INR'))];
    });
    html += card('Branch-wise PT Revenue', tableHtml(['Branch', 'Invoices', 'Revenue', 'Collected', 'Outstanding'], brRows, { empty: 'No branch PT revenue data.' }));

    html += card('Quick links', '<div class="oxy-row-actions">' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-packages">PT Packages</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-rates">Trainer Rates</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-settlements">Trainer Settlements</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="goto" data-section="pt-sessions">PT Confirmation Workflow</button>' +
      '</div>');
    return html;
  }

  // ---------------- PT Client Invoices ----------------
  async function renderPtInvoices() {
    if (ENT.selected.ptInvoiceId) return renderPtInvoiceDetail(ENT.selected.ptInvoiceId);
    var f = getFilter('ptInvoices', { status: '', q: '' });
    var res = await entApi('/enterprise/pt/client-invoices' + qs({ status: f.status, q: f.q, branch: activeBranchFilter() || 'all' }));
    var invoices = res.invoices || [];
    var isMember = isMemberJs();
    var canCreate = !isMember && ptFinAllowed('create');
    var canExport = !isMember && ptFinAllowed('export');

    var html = pageHeader(isMember ? 'My PT Invoices' : 'PT Client Invoices', 'PT packages, session/monthly/custom billing with discounts, taxes, partial payments, balances, refunds/adjustments and branded PDFs.',
      (canCreate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptInvNew"><span class="material-symbols-outlined text-sm">add</span> New PT Invoice</button>' : '') +
      (canExport ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptInvExport"><span class="material-symbols-outlined text-sm">download</span> Export CSV</button>' : ''));

    if (!isMember) {
      html += card('Filters', '<form data-ent-form="ptInvoicesFilter" class="oxy-form-grid">' +
        field('Search', inputHtml('q', f.q, { placeholder: 'Invoice no, client, email, phone' })) +
        field('Status', selectHtml('status', [
          { value: '', label: 'All statuses' }, { value: 'draft', label: 'Draft' }, { value: 'issued', label: 'Issued' },
          { value: 'partial', label: 'Partially paid' }, { value: 'paid', label: 'Paid' }, { value: 'cancelled', label: 'Cancelled' }
        ], f.status)) +
        '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div>' +
        '</form>');
    }

    var rows = invoices.map(function (inv) {
      return [
        '<div class="font-semibold">' + esc(inv.invoiceNo || shortId(inv.id)) + '</div><div class="text-[10px] text-slate-500">' + esc(prettyLabel(inv.invoiceType || 'package')) + '</div>',
        '<div>' + esc(inv.clientName || '—') + '</div><div class="text-[10px] text-slate-500">' + esc(inv.clientEmail || inv.clientPhone || '') + '</div>',
        esc(fmtDate(inv.issueDate, false)) + '<div class="text-[10px] text-slate-500">Due ' + esc(inv.dueDate || '—') + '</div>',
        esc(fmtMoney(inv.total, inv.currency)) + '<div class="text-[10px] text-slate-500">Paid ' + esc(fmtMoney(inv.paidAmount, inv.currency)) + '</div>',
        esc(fmtMoney(inv.balance, inv.currency)),
        statusBadge(inv.status || ''),
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptInvoiceOpen" data-id="' + esc(inv.id) + '">Open</button>'
      ];
    });
    html += card('PT Client Invoices (' + invoices.length + ')', tableHtml(['Invoice', 'Client', 'Issued / Due', 'Total / Paid', 'Balance', 'Status', ''], rows, { empty: 'No PT client invoices found.' }));
    return html;
  }

  FORMS.ptInvoicesFilter = function (form) {
    var v = formValues(form);
    ENT.filters.ptInvoices = { status: v.status || '', q: (v.q || '').trim() };
    return loadSection('pt-invoices');
  };

  ACTIONS.ptInvoiceOpen = function (ds) {
    if (!ds.id) return;
    ENT.selected.ptInvoiceId = ds.id;
    return loadSection('pt-invoices');
  };

  ACTIONS.ptInvoiceBack = function () {
    ENT.selected.ptInvoiceId = null;
    return loadSection('pt-invoices');
  };

  ACTIONS.ptInvExport = function () {
    return entDownload('/enterprise/pt/client-invoices/export' + qs({ branch: activeBranchFilter() || 'all' }), 'oxyfit_pt_invoices.csv')
      .then(function (name) { notify('Exported ' + name); });
  };

  function ptItemRowHtml() {
    return '<div data-ent-row class="oxy-form-grid py-2 border-b border-slate-100">' +
      '<div class="oxy-field" style="grid-column:span 2"><label>Description</label><input class="oxy-input" name="item_description" placeholder="e.g. 10-session PT package"></div>' +
      '<div class="oxy-field"><label>Qty</label><input class="oxy-input" type="number" name="item_quantity" min="1" step="1" value="1"></div>' +
      '<div class="oxy-field"><label>Unit rate</label><input class="oxy-input" type="number" name="item_unitRate" min="0" step="0.01" value="0"></div>' +
      '<div class="oxy-field"><label>Discount</label><input class="oxy-input" type="number" name="item_discount" min="0" step="0.01" value="0"></div>' +
      '<div class="oxy-field"><label>Tax %</label><input class="oxy-input" type="number" name="item_taxRate" min="0" max="100" step="0.01" value="0"></div>' +
      '<div class="oxy-field"><label>PT sessions</label><input class="oxy-input" type="number" name="item_sessionCount" min="1" step="1" value="1"></div>' +
    '</div>';
  }

  ACTIONS.ptInvNew = function () {
    entOpenModal({
      title: 'New PT Client Invoice',
      subtitle: 'Each line item supports quantity, unit rate, discount, tax % and session count. Invoice numbering is concurrency-safe per tenant.',
      wide: true,
      html: '<div class="oxy-form-grid">' +
        field('Client name *', inputHtml('clientName', '', { required: true })) +
        field('Client email', inputHtml('clientEmail', '', { type: 'email' })) +
        field('Client phone', inputHtml('clientPhone', '')) +
        field('Member ID', inputHtml('memberId', '', { placeholder: 'Linked member / student ID' })) +
        field('Trainer', selectHtml('trainerId', userOptions('', { placeholder: 'Optional trainer' }), '')) +
        field('Package', selectHtml('packageId', [{ value: '', label: 'None / custom' }], '')) +
        field('Invoice type', selectHtml('invoiceType', [
          { value: 'package', label: 'Package' }, { value: 'session', label: 'Per session' },
          { value: 'monthly', label: 'Monthly' }, { value: 'custom', label: 'Custom' }
        ], 'package')) +
        field('Issue date *', inputHtml('issueDate', todayStr(), { type: 'date', required: true })) +
        field('Due date', inputHtml('dueDate', shiftDays(15), { type: 'date' })) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
        field('Currency', selectHtml('currency', ['INR', 'USD', 'AED', 'GBP', 'EUR'], 'INR')) +
        field('Coupon code', inputHtml('couponCode', '', { placeholder: 'Optional PT coupon' })) +
        field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
      '</div>' +
      '<div class="mt-3"><div class="flex items-center justify-between"><div class="text-[11px] font-bold text-slate-600">Line items</div>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-add-row="pt-inv-row-tpl" data-ent-row-target="[data-ent-pt-rows]"><span class="material-symbols-outlined text-sm">add</span> Add line</button></div>' +
        '<div data-ent-pt-rows>' + ptItemRowHtml() + '</div>' +
        '<template id="pt-inv-row-tpl">' + ptItemRowHtml() + '</template></div>',
      submitText: 'Create PT invoice',
      onSubmit: function (vals, formEl) {
        if (!vals.clientName || !vals.clientName.trim()) throw new Error('Client name is required.');
        var rows = collectRowItems(formEl, '[data-ent-row]', {
          description: 'item_description', quantity: 'item_quantity', unitRate: 'item_unitRate',
          discount: 'item_discount', taxRate: 'item_taxRate', sessionCount: 'item_sessionCount'
        });
        var items = rows.filter(function (r) { return String(r.description || '').trim() !== ''; }).map(function (r) {
          return {
            description: String(r.description || '').trim(),
            quantity: n(r.quantity, 1) || 1,
            unitRate: n(r.unitRate, 0),
            discount: n(r.discount, 0),
            taxRate: n(r.taxRate, 0),
            sessionCount: Math.max(1, parseInt(r.sessionCount, 10) || 1)
          };
        });
        if (!items.length) throw new Error('Add at least one line item with a description.');
        return entApi('/enterprise/pt/client-invoices', {
          method: 'POST',
          body: {
            branchId: vals.branchId || undefined,
            clientName: vals.clientName.trim(),
            memberId: vals.memberId || undefined,
            clientEmail: (vals.clientEmail || '').trim(),
            clientPhone: (vals.clientPhone || '').trim(),
            trainerId: vals.trainerId || undefined,
            packageId: vals.packageId || undefined,
            invoiceType: vals.invoiceType || 'package',
            issueDate: vals.issueDate || todayStr(),
            dueDate: vals.dueDate || undefined,
            currency: vals.currency || 'INR',
            notes: (vals.notes || '').trim(),
            couponCode: (vals.couponCode || '').trim().toUpperCase() || undefined,
            items: items
          }
        }).then(function (res) {
          notify('PT invoice created: ' + ((res.invoice && res.invoice.invoiceNo) || ''));
          if (res.invoice && res.invoice.id) ENT.selected.ptInvoiceId = res.invoice.id;
          return loadSection('pt-invoices');
        });
      }
    });
  };

  async function renderPtInvoiceDetail(invoiceId) {
    var res = await entApi('/enterprise/pt/client-invoices/' + encodeURIComponent(invoiceId));
    var inv = res.invoice || {};
    var items = inv.items || [];
    var payments = inv.payments || [];
    var isMember = isMemberJs();
    var canEdit = !isMember && ptFinAllowed('edit');
    var canApprove = !isMember && ptFinAllowed('approve');
    var canPrint = isMember || ptFinAllowed('print') || ptFinAllowed('download') || ptFinAllowed('view');
    var isCancelled = String(inv.status || '') === 'cancelled';

    var html = pageHeader('PT Invoice ' + (inv.invoiceNo || ''),
      (inv.clientName || '') + ' · ' + prettyLabel(inv.invoiceType || 'package') + ' · ' + (inv.status || ''),
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptInvoiceBack"><span class="material-symbols-outlined text-sm">arrow_back</span> Back to invoices</button>' +
      (canPrint ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptInvPdf" data-id="' + esc(inv.id) + '"><span class="material-symbols-outlined text-sm">picture_as_pdf</span> Download PDF</button>' : '') +
      (canEdit ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptInvEmail" data-id="' + esc(inv.id) + '" data-email="' + esc(inv.clientEmail || '') + '"><span class="material-symbols-outlined text-sm">mail</span> Email</button>' : '') +
      (canEdit && !isCancelled && n(inv.balance, 0) > 0.009 ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptInvPayment" data-id="' + esc(inv.id) + '" data-balance="' + esc(inv.balance) + '"><span class="material-symbols-outlined text-sm">payments</span> Record Payment</button>' : '') +
      (canApprove && !isCancelled ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptInvAdjust" data-id="' + esc(inv.id) + '" data-type="adjustment">Adjust</button>' +
        '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="ptInvAdjust" data-id="' + esc(inv.id) + '" data-type="refund">Refund</button>' : '') +
      (canApprove && !isCancelled && n(inv.paidAmount, 0) <= 0.009 ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="ptInvCancel" data-id="' + esc(inv.id) + '">Cancel invoice</button>' : ''));
    var sb = inv.sessionBalance || null;

    html += card('Invoice details', detailList([
      ['Invoice no', inv.invoiceNo],
      ['Client', inv.clientName],
      ['Member ID', inv.memberId],
      ['Email / Phone', (inv.clientEmail || '—') + ' / ' + (inv.clientPhone || '—')],
      ['Trainer', inv.trainerId],
      ['Branch', inv.branchId],
      ['Type', prettyLabel(inv.invoiceType || 'package')],
      ['Issue date', inv.issueDate],
      ['Due date', inv.dueDate],
      ['Status', statusBadge(inv.status || ''), true],
      ['Subtotal', fmtMoney(inv.subtotal, inv.currency)],
      ['Discount', fmtMoney(inv.discount, inv.currency)],
      ['Tax', fmtMoney(inv.taxAmount, inv.currency)],
      ['Total', fmtMoney(inv.total, inv.currency)],
      ['Paid', fmtMoney(inv.paidAmount, inv.currency)],
      ['Balance', fmtMoney(inv.balance, inv.currency)],
      ['Sessions purchased / used / remaining', sb && sb.purchased ? (sb.purchased + ' / ' + sb.consumed + ' / ' + sb.remaining + (sb.scheduled ? ' (' + sb.scheduled + ' scheduled)' : '')) : '—'],
      ['Cancelled', isCancelled ? ((inv.cancelledAt ? fmtDate(inv.cancelledAt) : '') + (inv.cancelReason ? ' — ' + inv.cancelReason : '')) : '—'],
      ['Notes', inv.notes || '—']
    ]));

    var itemRows = items.map(function (it) {
      return [
        esc(it.description || '—'),
        esc(it.quantity || 1),
        esc(fmtMoney(it.unitRate, inv.currency)),
        esc(fmtMoney(it.discount || 0, inv.currency)),
        esc((it.taxRate || 0) + '%'),
        esc(it.sessionCount || 0),
        esc(fmtMoney(it.lineTotal, inv.currency))
      ];
    });
    html += card('Line items', tableHtml(['Description', 'Qty', 'Unit rate', 'Discount', 'Tax', 'Sessions', 'Line total'], itemRows, { empty: 'No line items.' }));

    var payRows = payments.map(function (p) {
      return [esc(fmtDate(p.paidAt)), esc(fmtMoney(p.amount, inv.currency)), esc(prettyLabel(p.method || '')), esc(p.reference || '—'), statusBadge(p.status || 'recorded'), esc(p.notes || '')];
    });
    html += card('Payment history (' + payments.length + ')', tableHtml(['Paid at', 'Amount', 'Method', 'Reference', 'Status', 'Notes'], payRows, { empty: 'No payments recorded yet.' }));
    return html;
  }

  ACTIONS.ptInvCancel = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Cancel PT Invoice',
      subtitle: 'Only invoices with no payments and no used sessions can be cancelled. The invoice and its number are kept, marked cancelled.',
      html: '<div class="oxy-form-grid">' + field('Reason *', textareaHtml('reason', '', { rows: 3 }), true) + '</div>',
      submitText: 'Cancel invoice',
      onSubmit: function (vals) {
        var reason = String(vals.reason || '').trim();
        if (reason.length < 3) throw new Error('A cancellation reason is required.');
        return entApi('/enterprise/pt/client-invoices/' + encodeURIComponent(ds.id) + '/cancel', { method: 'POST', body: { reason: reason } })
          .then(function () { notify('PT invoice cancelled.'); return loadSection('pt-invoices'); });
      }
    });
  };

  /* ---------------- Memberships and attendance reports ---------------- */
  async function renderMemberships() {
    var f = getFilter('memberships', { memberId: '' });
    var html = pageHeader('Memberships', 'Look up a member to see their membership status and history, and to renew, change plan, freeze, cancel or set branch access. Every change is recorded.');
    html += card('Find member', '<form data-ent-form="membershipLookup" class="oxy-form-grid">' +
      field('Member ID', inputHtml('memberId', f.memberId, { placeholder: 'e.g. OXY-0001' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Open</button></div></form>');
    if (!f.memberId) return html;
    var res = await entApi('/memberships/' + encodeURIComponent(f.memberId));
    var m = res.membership || {};
    var canEdit = entCan('students', 'edit');
    var id = esc(f.memberId);
    var acts = canEdit ? ['renew', 'change-plan', 'freeze', 'unfreeze', 'cancel', 'reactivate', 'branches'].map(function (a) {
      return '<button type="button" class="oxy-btn ' + (a === 'cancel' ? 'oxy-btn-danger' : 'oxy-btn-secondary') + ' oxy-btn-sm" data-ent-action="membershipAction" data-id="' + id + '" data-act="' + a + '">' + esc(prettyLabel(a.replace('-', '_'))) + '</button>';
    }).join('') : '';
    html += card('Membership', detailList([
      ['Status', statusBadge(m.state || 'no_expiry'), true],
      ['Plan', m.plan || '—'],
      ['Valid until', m.expiresAt || 'No expiry date set'],
      ['Frozen', m.freezeFrom ? (m.freezeFrom + ' → ' + m.freezeUntil) : '—'],
      ['Branch access', (res.accessBranches || []).join(', ') || '—']
    ]) + (acts ? '<div class="oxy-row-actions flex-wrap mt-3">' + acts + '</div>' : ''));
    var rows = (res.history || []).map(function (e) {
      return [esc(fmtDate(e.createdAt)), esc(prettyLabel(e.action)), esc((e.fromPlan || '') + (e.toPlan && e.toPlan !== e.fromPlan ? ' → ' + e.toPlan : '')),
        esc((e.fromExpiresAt || '') + (e.toExpiresAt ? ' → ' + e.toExpiresAt : '')), esc(e.freezeFrom ? e.freezeFrom + ' → ' + e.freezeUntil : ''), esc(e.reason || e.sourceRef || ''), esc(e.actorName || '')];
    });
    html += card('History', tableHtml(['When', 'Change', 'Plan', 'Expiry', 'Freeze', 'Reason / reference', 'By'], rows, { empty: 'No membership changes recorded yet.' }));
    return html;
  }

  FORMS.membershipLookup = function (form) {
    ENT.filters.memberships = { memberId: String(formValues(form).memberId || '').trim() };
    return loadSection('memberships');
  };

  ACTIONS.membershipAction = function (ds) {
    var act = ds.act;
    var fields = {
      renew: field('Plan', selectHtml('plan', ['Monthly', 'Quarterly', 'Half-Yearly', 'Yearly'], 'Monthly')) + field('Or months', inputHtml('months', '', { type: 'number', min: 1, max: 36 })) + field('Receipt / reference', inputHtml('sourceRef', '')),
      'change-plan': field('New plan *', selectHtml('plan', ['Monthly', 'Quarterly', 'Half-Yearly', 'Yearly'], 'Quarterly')) + field('Direction', selectHtml('direction', [{ value: 'upgraded', label: 'Upgrade' }, { value: 'downgraded', label: 'Downgrade' }], 'upgraded')) + field('New monthly fee', inputHtml('monthlyFee', '', { type: 'number', min: 0, step: '0.01' })) + field('New expiry (optional)', inputHtml('expiresAt', '', { type: 'date' })),
      freeze: field('From *', inputHtml('from', todayStr(), { type: 'date' })) + field('Until *', inputHtml('until', todayStr(), { type: 'date' })),
      unfreeze: '', cancel: '', reactivate: '',
      branches: field('Additional branch IDs (comma separated)', inputHtml('branchIds', ''))
    };
    entOpenModal({
      title: prettyLabel(act.replace('-', '_')) + ' membership',
      subtitle: act === 'change-plan' ? 'Takes effect now. No automatic proration: record any difference as a payment or refund.' : (act === 'freeze' ? 'The expiry date moves out by the frozen days.' : ''),
      html: '<div class="oxy-form-grid">' + (fields[act] || '') + (act === 'branches' ? '' : field('Reason' + (['renew', 'unfreeze'].indexOf(act) === -1 ? ' *' : ''), textareaHtml('reason', '', { rows: 2 }), true)) + '</div>',
      submitText: 'Save',
      onSubmit: function (vals) {
        var body = {};
        Object.keys(vals).forEach(function (k) { if (vals[k] !== '' && vals[k] !== undefined) body[k] = vals[k]; });
        if (act === 'branches') body.branchIds = String(vals.branchIds || '').split(',').map(function (x) { return x.trim(); }).filter(Boolean);
        if (act === 'renew' && body.months) { body.months = parseInt(body.months, 10); delete body.plan; }
        if (act === 'cancel' && !confirm('Cancel this membership? Check-in access stops immediately.')) return false;
        return entApi('/memberships/' + encodeURIComponent(ds.id) + '/' + act, { method: 'POST', body: body }).then(function () {
          notify('Membership updated.');
          return loadSection('memberships');
        });
      }
    });
  };

  async function renderAttendanceReports() {
    var f = getFilter('attReport', { period: 'daily', from: '', to: '' });
    var res = await entApi('/attendance/report' + qs({ period: f.period, from: f.from, to: f.to }));
    var r = res.report || {};
    var html = pageHeader('Attendance Reports', 'Check-ins by day, week or month, the busiest hours, check-in methods, and access exceptions.');
    html += card('Filters', '<form data-ent-form="attReportFilter" class="oxy-form-grid">' +
      field('Period', selectHtml('period', ['daily', 'weekly', 'monthly'], f.period)) +
      field('From', inputHtml('from', f.from || r.from, { type: 'date' })) + field('To', inputHtml('to', f.to || r.to, { type: 'date' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    var maxH = Math.max.apply(null, (r.byHour || [0]).concat([1]));
    var bars = (r.byHour || []).map(function (c, h) {
      return '<div class="flex flex-col items-center" style="width:4%"><div class="w-full bg-emerald-500 rounded-t" style="height:' + Math.round((c / maxH) * 80) + 'px" title="' + c + ' check-ins"></div><div class="text-[9px] text-slate-500">' + h + '</div></div>';
    }).join('');
    html += card('Check-ins by hour' + (r.peakHour ? ' — busiest ' + esc(r.peakHour) : ''), '<div class="flex items-end gap-px" style="height:100px">' + bars + '</div>');
    html += card('Summary', detailList([
      ['Average visit', r.averageVisitMinutes ? r.averageVisitMinutes + ' min (members who checked out)' : '—'],
      ['By weekday', Object.keys(r.byWeekday || {}).map(function (k) { return k + ' ' + r.byWeekday[k]; }).join(' · ')],
      ['By method', Object.keys(r.byMethod || {}).map(function (k) { return prettyLabel(k) + ' ' + r.byMethod[k]; }).join(' · ') || '—'],
      ['Entries allowed by override', r.overrides || 0],
      ['Entries refused', Object.keys(r.deniedByReason || {}).map(function (k) { return prettyLabel(k) + ' ' + r.deniedByReason[k]; }).join(' · ') || 'None']
    ]));
    html += card('By ' + (r.period === 'daily' ? 'day' : r.period === 'weekly' ? 'week' : 'month'), tableHtml(['Period', 'Present', 'Absent', 'Excused'], (r.buckets || []).map(function (b) { return [esc(b.period), esc(b.present), esc(b.absent), esc(b.excused)]; }), { empty: 'No attendance in this range.' }));
    if (isAdminUserJs() || isRootUserJs() || normRole() === 'global_manager') {
      var p = (await entApi('/attendance/policy')).policy || {};
      html += card('Check-in access policy', '<form data-ent-form="attPolicy" class="oxy-form-grid">' +
        checkboxHtml('blockExpired', !!p.blockExpired, 'Refuse expired memberships') + checkboxHtml('blockFrozen', !!p.blockFrozen, 'Refuse frozen memberships') +
        checkboxHtml('blockCancelled', !!p.blockCancelled, 'Refuse cancelled memberships') + checkboxHtml('blockInactive', !!p.blockInactive, 'Refuse inactive accounts') +
        field('Grace days after expiry', inputHtml('expiryGraceDays', p.expiryGraceDays || 0, { type: 'number', min: 0, max: 60 })) +
        field('Longest freeze (days)', inputHtml('maxFreezeDays', p.maxFreezeDays || 90, { type: 'number', min: 1, max: 365 })) +
        '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save policy</button></div></form>' +
        '<div class="text-[11px] text-slate-500 mt-2">Staff with attendance edit permission can let a refused member in by giving a reason; every exception is logged.</div>');
    }
    return html;
  }

  async function renderGstReport() {
    var f = getFilter('gstReport', { from: '', to: '' });
    var params = { from: f.from, to: f.to, branch: activeBranchFilter() || 'all' };
    var r = (await entApi('/enterprise/tax/gst-report' + qs(params))).report || {};
    var cur = function (v) { return esc(fmtMoney(v || 0, 'INR')); };
    var html = pageHeader('GST Report', 'Tax collected per branch GST registration: taxable value, CGST, SGST, IGST and credit notes, read from each issued document.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="gstReportCsv"><span class="material-symbols-outlined text-sm">download</span> Export CSV</button>');
    html += card('Period', '<form data-ent-form="gstReportFilter" class="oxy-form-grid">' +
      field('From', inputHtml('from', f.from || r.from, { type: 'date' })) + field('To', inputHtml('to', f.to || r.to, { type: 'date' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    var rows = (r.rows || []).map(function (x) {
      return [esc(x.branchId), '<span class="font-mono text-[11px]">' + esc(x.gstin || 'No GSTIN') + '</span><div class="text-[10px] text-slate-500">' + esc(x.state || '') + '</div>',
        esc(x.invoiceCount), cur(x.taxableValue), cur(x.cgst), cur(x.sgst), cur(x.igst),
        esc(x.creditNoteCount) + ' · ' + cur(x.creditNoteTax), '<strong>' + cur(x.netTax) + '</strong>', esc(x.receiptCount) + ' · ' + cur(x.receiptTax)];
    });
    var t = r.totals || {};
    if (rows.length) rows.push(['<strong>Total</strong>', '', esc(t.invoiceCount), cur(t.taxableValue), cur(t.cgst), cur(t.sgst), cur(t.igst), esc(t.creditNoteCount) + ' · ' + cur(t.creditNoteTax), '<strong>' + cur(t.netTax) + '</strong>', esc(t.receiptCount) + ' · ' + cur(t.receiptTax)]);
    html += card('By registration', tableHtml(['Branch', 'GSTIN', 'Invoices', 'Taxable value', 'CGST', 'SGST', 'IGST', 'Credit notes (tax)', 'Net invoice tax', 'Fee receipts (tax)'], rows, { empty: 'No taxed documents in this period.' }) +
      '<ul class="text-[11px] text-slate-500 mt-2 list-disc pl-4">' + (r.notes || []).map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul>');
    return html;
  }

  FORMS.gstReportFilter = function (form) {
    var v = formValues(form);
    ENT.filters.gstReport = { from: v.from || '', to: v.to || '' };
    return loadSection('gst-report');
  };

  ACTIONS.gstReportCsv = function () {
    var f = getFilter('gstReport', { from: '', to: '' });
    return entDownload('/enterprise/tax/gst-report' + qs({ from: f.from, to: f.to, branch: activeBranchFilter() || 'all', format: 'csv' }), 'gst_report.csv')
      .then(function (name) { notify('Exported ' + name); });
  };

  FORMS.attReportFilter = function (form) {
    var v = formValues(form);
    ENT.filters.attReport = { period: v.period || 'daily', from: v.from || '', to: v.to || '' };
    return loadSection('attendance-reports');
  };

  FORMS.attPolicy = function (form) {
    var v = formValues(form);
    return entApi('/attendance/policy', { method: 'PUT', body: {
      blockExpired: !!v.blockExpired, blockFrozen: !!v.blockFrozen, blockCancelled: !!v.blockCancelled, blockInactive: !!v.blockInactive,
      expiryGraceDays: parseInt(v.expiryGraceDays, 10) || 0, maxFreezeDays: parseInt(v.maxFreezeDays, 10) || 90
    } }).then(function () { notify('Check-in policy saved.'); return loadSection('attendance-reports'); });
  };

  async function renderPtLeave() {
    var res = await entApi('/enterprise/pt/leave');
    var rows = (res.leave || []).map(function (l) {
      var acts = '';
      if (l.status === 'pending' && isManagerJs() && String(l.trainerId) !== String(currentUser().id || '')) {
        acts += '<button type="button" class="oxy-btn oxy-btn-success oxy-btn-sm" data-ent-action="ptLeaveDecide" data-id="' + esc(l.id) + '" data-decision="approve">Approve</button>' +
          '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="ptLeaveDecide" data-id="' + esc(l.id) + '" data-decision="reject">Reject</button>';
      }
      if (l.status === 'pending' || l.status === 'approved') acts += '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptLeaveDecide" data-id="' + esc(l.id) + '" data-decision="cancel">Cancel</button>';
      return [esc(l.trainerName || l.trainerId), esc(l.startDate + (l.endDate !== l.startDate ? ' → ' + l.endDate : '')), esc(l.reason || ''), statusBadge(l.status), esc(l.decisionNote || '—'), '<div class="oxy-row-actions">' + acts + '</div>'];
    });
    var html = pageHeader('Trainer Leave', 'Trainers request leave; a manager approves it. Sessions cannot be booked with a trainer on approved leave — substitute the trainer on affected sessions instead.',
      '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptLeaveRequest"><span class="material-symbols-outlined text-sm">add</span> Request leave</button>');
    html += card('Leave requests', tableHtml(['Trainer', 'Dates', 'Reason', 'Status', 'Decision note', ''], rows, { empty: 'No leave requests yet.' }));
    return html;
  }

  ACTIONS.ptLeaveRequest = function () {
    var mgr = isManagerJs();
    entOpenModal({
      title: 'Request trainer leave',
      html: '<div class="oxy-form-grid">' +
        (mgr ? field('Trainer', selectHtml('trainerId', userOptions(currentUser().id || '', { placeholder: 'Myself', crmOnly: true }), currentUser().id || '')) : '') +
        field('From *', inputHtml('startDate', todayStr(), { type: 'date', required: true })) +
        field('To *', inputHtml('endDate', todayStr(), { type: 'date', required: true })) +
        field('Reason *', textareaHtml('reason', '', { rows: 2 }), true) + '</div>',
      submitText: 'Submit request',
      onSubmit: function (vals) {
        if (!String(vals.reason || '').trim()) throw new Error('A leave reason is required.');
        var body = { startDate: vals.startDate, endDate: vals.endDate, reason: String(vals.reason).trim() };
        if (mgr && vals.trainerId) body.trainerId = vals.trainerId;
        return entApi('/enterprise/pt/leave', { method: 'POST', body: body }).then(function (res) {
          var n2 = ((res.leave || {}).affectedSessions || []).length;
          notify('Leave requested.' + (n2 ? ' ' + n2 + ' scheduled session(s) fall in this period and will need a substitute.' : ''));
          return loadSection('pt-leave');
        });
      }
    });
  };

  ACTIONS.ptLeaveDecide = function (ds) {
    if (!ds.id) return;
    var decision = ds.decision;
    entOpenModal({
      title: prettyLabel(decision) + ' leave',
      html: '<div class="oxy-form-grid">' + field(decision === 'reject' ? 'Reason *' : 'Note', textareaHtml('note', '', { rows: 2 }), true) + '</div>',
      submitText: prettyLabel(decision),
      onSubmit: function (vals) {
        var note = String(vals.note || '').trim();
        if (decision === 'reject' && !note) throw new Error('A reason is required to reject leave.');
        return entApi('/enterprise/pt/leave/' + encodeURIComponent(ds.id) + '/' + decision, { method: 'POST', body: { note: note } }).then(function (res) {
          var n2 = ((res.leave || {}).affectedSessions || []).length;
          notify('Leave ' + prettyLabel((res.leave || {}).status || decision) + '.' + (decision === 'approve' && n2 ? ' Substitute the trainer on ' + n2 + ' affected session(s).' : ''));
          return loadSection('pt-leave');
        });
      }
    });
  };

  ACTIONS.ptInvPdf = function (ds) {
    if (!ds.id) return;
    return entDownload('/enterprise/pt/client-invoices/' + encodeURIComponent(ds.id) + '/pdf', 'pt_invoice.pdf')
      .then(function (name) { notify('Downloaded ' + name); });
  };

  ACTIONS.ptInvPayment = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Record PT Invoice Payment',
      subtitle: 'Outstanding balance: ' + fmtMoney(ds.balance, 'INR'),
      html: '<div class="oxy-form-grid">' +
        field('Amount *', inputHtml('amount', ds.balance || '', { type: 'number', min: 0.01, step: '0.01', required: true })) +
        field('Method', selectHtml('method', ['cash', 'upi', 'card', 'bank_transfer', 'cheque', 'other'], 'cash')) +
        field('Reference', inputHtml('reference', '')) +
        field('Paid at', inputHtml('paidAt', new Date().toISOString().slice(0, 16), { type: 'datetime-local' })) +
        field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
      '</div>',
      submitText: 'Record payment',
      onSubmit: function (vals) {
        var amount = n(vals.amount, 0);
        if (amount <= 0) throw new Error('Payment amount must be greater than zero.');
        return entApi('/enterprise/pt/client-invoices/' + encodeURIComponent(ds.id) + '/payments', {
          method: 'POST',
          body: { amount: amount, method: vals.method || 'cash', reference: vals.reference || '', paidAt: vals.paidAt || undefined, notes: vals.notes || '' }
        }).then(function () { notify('Payment recorded.'); return loadSection('pt-invoices'); });
      }
    });
  };

  ACTIONS.ptInvAdjust = function (ds) {
    if (!ds.id) return;
    var type = ds.type === 'refund' ? 'refund' : 'adjustment';
    entOpenModal({
      title: type === 'refund' ? 'Issue PT Invoice Refund' : 'Record PT Invoice Adjustment',
      subtitle: 'Refunds and adjustments are recorded as separate ledger entries; the issued invoice is never silently altered.',
      html: '<div class="oxy-form-grid">' +
        field('Amount *', inputHtml('amount', '', { type: 'number', min: 0.01, step: '0.01', required: true })) +
        field('Reference', inputHtml('reference', '')) +
        field('Reason *', textareaHtml('reason', '', { rows: 3 }), true) +
      '</div>',
      submitText: type === 'refund' ? 'Record refund' : 'Record adjustment',
      onSubmit: function (vals) {
        var amount = n(vals.amount, 0);
        if (amount <= 0) throw new Error('Amount must be greater than zero.');
        if (!vals.reason || vals.reason.trim().length < 3) throw new Error('A reason is required.');
        return entApi('/enterprise/pt/client-invoices/' + encodeURIComponent(ds.id) + '/' + (type === 'refund' ? 'refund' : 'adjust'), {
          method: 'POST',
          body: { amount: amount, type: type, reason: vals.reason.trim(), reference: (vals.reference || '').trim() }
        }).then(function () { notify(type === 'refund' ? 'Refund recorded.' : 'Adjustment recorded.'); return loadSection('pt-invoices'); });
      }
    });
  };

  ACTIONS.ptInvEmail = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Email PT Invoice',
      html: '<div class="oxy-form-grid">' + field('Recipient email', inputHtml('email', ds.email || '', { type: 'email', placeholder: 'Leave blank to use invoice email' }), true) + '</div>',
      submitText: 'Send email',
      onSubmit: function (vals) {
        return entApi('/enterprise/pt/client-invoices/' + encodeURIComponent(ds.id) + '/email', {
          method: 'POST', body: { email: (vals.email || '').trim() || undefined }
        }).then(function (res) {
          notify((res && res.message) || 'PT invoice emailed.');
          return loadSection('pt-invoices');
        });
      }
    });
  };

  // ---------------- PT Packages ----------------
  async function renderPtPackages() {
    var res = await entApi('/enterprise/pt/packages' + qs({ branch: activeBranchFilter() || 'all' }));
    var packages = res.packages || [];
    var canCreate = ptFinAllowed('create');
    var canEdit = ptFinAllowed('edit');
    var html = pageHeader('PT Packages', 'Session bundles with session count, price, validity and optional trainer/branch association.',
      canCreate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptPkgNew"><span class="material-symbols-outlined text-sm">add</span> New Package</button>' : '');
    var rows = packages.map(function (p) {
      return [
        esc(p.name || '—'),
        esc(p.sessionCount || 0),
        esc(fmtMoney(p.price, 'INR')),
        esc(fmtDate(p.createdAt, false)),
        esc(p.validityDays || 0) + ' days',
        esc(p.branchId || '—'),
        esc(p.trainerId || '—'),
        statusBadge(p.status || 'active'),
        canEdit ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="ptPkgArchive" data-id="' + esc(p.id) + '" data-name="' + esc(p.name || '') + '">Archive</button>' : ''
      ];
    });
    html += card('Package catalogue (' + packages.length + ')', tableHtml(['Name', 'Sessions', 'Price', 'Created', 'Validity', 'Branch', 'Trainer', 'Status', ''], rows, { empty: 'No PT packages configured yet.' }));
    return html;
  }

  ACTIONS.ptPkgNew = function () {
    entOpenModal({
      title: 'New PT Package',
      html: '<div class="oxy-form-grid">' +
        field('Package name *', inputHtml('name', '', { required: true })) +
        field('Session count', inputHtml('sessionCount', '10', { type: 'number', min: 1, step: 1 })) +
        field('Price *', inputHtml('price', '', { type: 'number', min: 0, step: '0.01', required: true })) +
        field('Validity (days)', inputHtml('validityDays', '90', { type: 'number', min: 1, step: 1 })) +
        field('Trainer (optional)', selectHtml('trainerId', userOptions('', { placeholder: 'Any trainer' }), '')) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
      '</div>',
      submitText: 'Create package',
      onSubmit: function (vals) {
        if (!vals.name || !vals.name.trim()) throw new Error('Package name is required.');
        return entApi('/enterprise/pt/packages', {
          method: 'POST',
          body: {
            name: vals.name.trim(), sessionCount: Math.max(1, parseInt(vals.sessionCount, 10) || 1),
            price: n(vals.price, 0), validityDays: Math.max(1, parseInt(vals.validityDays, 10) || 90),
            trainerId: vals.trainerId || undefined, branchId: vals.branchId || undefined
          }
        }).then(function () { notify('PT package created.'); return loadSection('pt-packages'); });
      }
    });
  };

  ACTIONS.ptPkgArchive = function (ds) {
    if (!ds.id) return;
    return confirmAction('Archive PT package "' + (ds.name || '') + '"? Existing invoices keep their package reference.').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/pt/packages/' + encodeURIComponent(ds.id), { method: 'DELETE' }).then(function () {
        notify('PT package archived.'); return loadSection('pt-packages');
      });
    });
  };

  // ---------------- Trainer Rates ----------------
  async function renderPtRates() {
    var res = await entApi('/enterprise/pt/trainer-rates');
    var rates = res.rates || [];
    var canCreate = ptSettleAllowed('create');
    var html = pageHeader('Trainer Compensation Rates', 'Trainer session rate, commission % and monthly retainer with effective date ranges, scoped per branch.',
      canCreate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptRateNew"><span class="material-symbols-outlined text-sm">add</span> New Rate</button>' : '');
    var rows = rates.map(function (r) {
      return [
        esc(r.trainerName || r.trainerId || '—'),
        esc(fmtMoney(r.sessionRate, 'INR')),
        esc((r.commissionPct || 0) + '%'),
        esc(fmtMoney(r.monthlyRetainer, 'INR')),
        esc(r.effectiveFrom || '—') + ' → ' + esc(r.effectiveTo || 'open'),
        esc(r.branchId || '—'),
        statusBadge(r.status || 'active')
      ];
    });
    html += card('Compensation rates (' + rates.length + ')', tableHtml(['Trainer', 'Session rate', 'Commission %', 'Monthly retainer', 'Effective', 'Branch', 'Status'], rows, { empty: 'No trainer compensation rates configured yet.' }));
    return html;
  }

  ACTIONS.ptRateNew = function () {
    entOpenModal({
      title: 'New Trainer Compensation Rate',
      html: '<div class="oxy-form-grid">' +
        field('Trainer *', selectHtml('trainerId', userOptions('', { placeholder: 'Select trainer…' }), '', { required: true })) +
        field('Session rate', inputHtml('sessionRate', '', { type: 'number', min: 0, step: '0.01' })) +
        field('Commission %', inputHtml('commissionPct', '', { type: 'number', min: 0, max: 100, step: '0.01' })) +
        field('Monthly retainer', inputHtml('monthlyRetainer', '', { type: 'number', min: 0, step: '0.01' })) +
        field('Effective from', inputHtml('effectiveFrom', todayStr(), { type: 'date' })) +
        field('Effective to', inputHtml('effectiveTo', '', { type: 'date' })) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
      '</div>',
      submitText: 'Create rate',
      onSubmit: function (vals) {
        if (!vals.trainerId) throw new Error('Select a trainer.');
        return entApi('/enterprise/pt/trainer-rates', {
          method: 'POST',
          body: {
            trainerId: vals.trainerId, sessionRate: n(vals.sessionRate, 0), commissionPct: n(vals.commissionPct, 0),
            monthlyRetainer: n(vals.monthlyRetainer, 0), effectiveFrom: vals.effectiveFrom || todayStr(),
            effectiveTo: vals.effectiveTo || undefined, branchId: vals.branchId || undefined
          }
        }).then(function () { notify('Trainer rate created.'); return loadSection('pt-rates'); });
      }
    });
  };

  // ---------------- Trainer Settlements ----------------
  async function renderPtSettlements() {
    if (ENT.selected.settlementId) return renderSettlementDetail(ENT.selected.settlementId);
    var f = getFilter('ptSettlements', { status: '' });
    var res = await entApi('/enterprise/pt/settlements' + qs({ status: f.status }));
    var settlements = res.settlements || [];
    var canCreate = ptSettleAllowed('create');
    var html = pageHeader('Trainer Settlements & Payout Statements',
      'Service records from approved/completed PT sessions: session/commission/retainer compensation, adjustments and deductions, approval workflow, payment tracking and PDF statements. Trainer payouts are settlement statements, not tax invoices.',
      (canCreate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptSettleNew"><span class="material-symbols-outlined text-sm">add</span> Generate Settlement</button>' : ''));

    html += card('Filters', '<form data-ent-form="ptSettlementsFilter" class="oxy-form-grid">' +
      field('Status', selectHtml('status', [
        { value: '', label: 'All statuses' }, { value: 'draft', label: 'Draft' }, { value: 'pending', label: 'Pending approval' },
        { value: 'approved', label: 'Approved' }, { value: 'paid', label: 'Paid' }, { value: 'rejected', label: 'Rejected' }
      ], f.status)) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div>' +
      '</form>');

    var rows = settlements.map(function (s) {
      return [
        '<div class="font-semibold">' + esc(s.settlementNo || shortId(s.id)) + '</div><div class="text-[10px] text-slate-500">' + esc(s.periodStart || '') + ' → ' + esc(s.periodEnd || '') + '</div>',
        esc(s.trainerName || s.trainerId || '—'),
        esc(s.branchId || '—'),
        esc(s.completedSessions || s.sessionCount || 0),
        esc(fmtMoney(s.grossAmount || s.gross || 0, 'INR')),
        esc(fmtMoney(s.netPayable || 0, 'INR')),
        statusBadge(s.status || 'draft'),
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptSettleOpen" data-id="' + esc(s.id) + '">Open</button>'
      ];
    });
    html += card('Settlements (' + settlements.length + ')', tableHtml(['Statement', 'Trainer', 'Branch', 'Sessions', 'Gross', 'Net payable', 'Status', ''], rows, { empty: 'No trainer settlements generated yet.' }));
    return html;
  }

  FORMS.ptSettlementsFilter = function (form) {
    var v = formValues(form);
    ENT.filters.ptSettlements = { status: v.status || '' };
    return loadSection('pt-settlements');
  };

  ACTIONS.ptSettleOpen = function (ds) {
    if (!ds.id) return;
    ENT.selected.settlementId = ds.id;
    return loadSection('pt-settlements');
  };

  ACTIONS.ptSettleBack = function () {
    ENT.selected.settlementId = null;
    return loadSection('pt-settlements');
  };

  ACTIONS.ptSettleNew = function () {
    entOpenModal({
      title: 'Generate Trainer Settlement',
      subtitle: 'Aggregates completed/approved PT sessions in the period using the trainer compensation rate, then applies adjustments and deductions. Empty periods are blocked unless explicitly allowed.',
      wide: true,
      html: '<div class="oxy-form-grid">' +
        field('Trainer *', selectHtml('trainerId', userOptions('', { placeholder: 'Select trainer…' }), '', { required: true })) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
        field('Period start *', inputHtml('periodStart', todayStr().slice(0, 8) + '01', { type: 'date', required: true })) +
        field('Period end *', inputHtml('periodEnd', todayStr(), { type: 'date', required: true })) +
        field('Session rate override', inputHtml('sessionRate', '', { type: 'number', min: 0, step: '0.01', placeholder: 'Uses rate card when blank' })) +
        field('Commission % override', inputHtml('commissionPct', '', { type: 'number', min: 0, max: 100, step: '0.01' })) +
        field('Monthly retainer override', inputHtml('monthlyRetainer', '', { type: 'number', min: 0, step: '0.01' })) +
        field('Adjustments (+/-)', inputHtml('adjustments', '0', { type: 'number', step: '0.01' })) +
        field('Deductions', inputHtml('deductions', '0', { type: 'number', min: 0, step: '0.01' })) +
        field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
        '<div class="flex items-end">' + checkboxHtml('allowEmpty', false, 'Allow settlement with no completed sessions') + '</div>' +
      '</div>',
      submitText: 'Generate settlement',
      onSubmit: function (vals) {
        if (!vals.trainerId) throw new Error('Select a trainer.');
        if (!vals.periodStart || !vals.periodEnd) throw new Error('Period start and end are required.');
        var body = {
          trainerId: vals.trainerId, branchId: vals.branchId || undefined,
          periodStart: vals.periodStart, periodEnd: vals.periodEnd,
          adjustments: n(vals.adjustments, 0), deductions: n(vals.deductions, 0),
          notes: vals.notes || '', allowEmpty: !!vals.allowEmpty
        };
        if (vals.sessionRate !== '' && vals.sessionRate !== undefined) body.sessionRate = n(vals.sessionRate, 0);
        if (vals.commissionPct !== '' && vals.commissionPct !== undefined) body.commissionPct = n(vals.commissionPct, 0);
        if (vals.monthlyRetainer !== '' && vals.monthlyRetainer !== undefined) body.monthlyRetainer = n(vals.monthlyRetainer, 0);
        return entApi('/enterprise/pt/settlements', { method: 'POST', body: body }).then(function (res) {
          notify('Settlement generated: ' + ((res.settlement && res.settlement.settlementNo) || ''));
          if (res.settlement && res.settlement.id) ENT.selected.settlementId = res.settlement.id;
          return loadSection('pt-settlements');
        });
      }
    });
  };

  async function renderSettlementDetail(settlementId) {
    var res = await entApi('/enterprise/pt/settlements/' + encodeURIComponent(settlementId));
    var s = res.settlement || {};
    var items = s.items || [];
    var status = String(s.status || 'draft').toLowerCase();
    var canApprove = ptSettleAllowed('approve');
    var canEdit = ptSettleAllowed('edit');
    var canManage = ptSettleAllowed('manage');
    var canPrint = ptSettleAllowed('print') || ptSettleAllowed('view');

    var actions = '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptSettleBack"><span class="material-symbols-outlined text-sm">arrow_back</span> Back</button>' +
      (canPrint ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptSettlePdf" data-id="' + esc(s.id) + '"><span class="material-symbols-outlined text-sm">picture_as_pdf</span> Statement PDF</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptSettleEmail" data-id="' + esc(s.id) + '"><span class="material-symbols-outlined text-sm">mail</span> Email to trainer</button>' : '');
    if (canApprove && ['draft', 'pending'].indexOf(status) !== -1) actions += '<button type="button" class="oxy-btn oxy-btn-success oxy-btn-sm" data-ent-action="ptSettleTransition" data-id="' + esc(s.id) + '" data-act="approve">Approve</button>';
    if (canApprove && ['draft', 'pending', 'approved'].indexOf(status) !== -1) actions += '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="ptSettleTransition" data-id="' + esc(s.id) + '" data-act="reject">Reject</button>';
    if (canEdit && status === 'approved') actions += '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="ptSettleTransition" data-id="' + esc(s.id) + '" data-act="mark_paid">Mark Paid</button>';
    if (canManage && ['approved', 'rejected'].indexOf(status) !== -1) actions += '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="ptSettleTransition" data-id="' + esc(s.id) + '" data-act="reopen">Reopen</button>';

    var html = pageHeader('Trainer Settlement ' + (s.settlementNo || ''), (s.trainerName || s.trainerId || '') + ' · ' + (s.periodStart || '') + ' → ' + (s.periodEnd || '') + ' · ' + prettyLabel(status), actions);

    html += '<div class="oxy-inline-msg" style="background:#fff7ed;border:1px solid #fed7aa;color:#9a3412">Payout statement — not a tax invoice. This document records trainer compensation and settlement status for internal accounting.</div>';

    html += card('Settlement details', detailList([
      ['Statement no', s.settlementNo],
      ['Trainer', s.trainerName || s.trainerId],
      ['Branch', s.branchId],
      ['Period', (s.periodStart || '') + ' → ' + (s.periodEnd || '')],
      ['Status', statusBadge(status), true],
      ['Completed sessions', s.completedSessions || s.sessionCount || 0],
      ['Session rate', fmtMoney(s.sessionRate, 'INR')],
      ['Commission %', (s.commissionPct || 0) + '%'],
      ['Monthly retainer', fmtMoney(s.monthlyRetainer, 'INR')],
      ['Gross payable', fmtMoney(s.grossAmount || s.gross || 0, 'INR')],
      ['Adjustments', fmtMoney(s.adjustments || 0, 'INR')],
      ['Deductions', fmtMoney(s.deductions || 0, 'INR')],
      ['Net payable', fmtMoney(s.netPayable || 0, 'INR')],
      ['Approved at', s.approvedAt ? fmtDate(s.approvedAt) : '—'],
      ['Paid at', s.paidAt ? fmtDate(s.paidAt) : '—'],
      ['Payment reference', s.paymentRef || '—'],
      ['Notes', s.notes || '—']
    ]));

    var itemRows = items.map(function (it) {
      return [
        esc(fmtDate(it.serviceDate || it.sessionDate, false)),
        esc(it.sessionId || it.description || '—'),
        esc(fmtMoney(it.sessionRate || it.rate || 0, 'INR')),
        esc((it.commissionPct || 0) + '%'),
        esc(fmtMoney(it.commissionAmount || it.amount || 0, 'INR')),
        esc(fmtMoney(it.lineTotal || it.total || 0, 'INR'))
      ];
    });
    html += card('Service records (' + items.length + ')', tableHtml(['Service date', 'Session', 'Session rate', 'Commission %', 'Commission', 'Line total'], itemRows, { empty: 'No service line items recorded for this settlement.' }));
    return html;
  }

  ACTIONS.ptSettlePdf = function (ds) {
    if (!ds.id) return;
    return entDownload('/enterprise/pt/settlements/' + encodeURIComponent(ds.id) + '/pdf', 'pt_settlement.pdf')
      .then(function (name) { notify('Downloaded ' + name); });
  };

  ACTIONS.ptSettleEmail = function (ds) {
    if (!ds.id) return;
    return entApi('/enterprise/pt/settlements/' + encodeURIComponent(ds.id) + '/email', { method: 'POST', body: {} })
      .then(function (res) { notify(res.message || 'Statement emailed.'); });
  };

  ACTIONS.ptSettleTransition = function (ds) {
    if (!ds.id || !ds.act) return;
    var act = ds.act;
    var needsRef = act === 'mark_paid';
    var needsReason = act === 'reject';
    entOpenModal({
      title: prettyLabel(act) + ' Settlement',
      subtitle: act === 'mark_paid' ? 'Approved settlements require a payment reference before being marked paid.' : 'This transition is audited against your user identity.',
      html: '<div class="oxy-form-grid">' +
        (needsRef ? field('Payment reference *', inputHtml('paymentRef', '', { required: true, placeholder: 'Bank UTR / cheque no.' })) : '') +
        (needsReason ? field('Rejection reason *', textareaHtml('reason', '', { rows: 3 }), true) : '') +
        (!needsRef && !needsReason ? '<div class="text-xs text-slate-600" style="grid-column:1/-1">Proceed with "' + esc(prettyLabel(act)) + '" for this settlement?</div>' : '') +
      '</div>',
      submitText: prettyLabel(act),
      onSubmit: function (vals) {
        var body = {};
        if (needsRef) {
          if (!vals.paymentRef || !vals.paymentRef.trim()) throw new Error('Payment reference is required.');
          body.paymentRef = vals.paymentRef.trim();
        }
        if (needsReason) {
          if (!vals.reason || !vals.reason.trim()) throw new Error('Rejection reason is required.');
          body.reason = vals.reason.trim();
        }
        return entApi('/enterprise/pt/settlements/' + encodeURIComponent(ds.id) + '/' + act, { method: 'POST', body: body }).then(function () {
          notify('Settlement ' + prettyLabel(act).toLowerCase() + '.');
          return loadSection('pt-settlements');
        });
      }
    });
  };

  /* =====================================================================
   * 9. Payroll & Payslips
   * ===================================================================== */
  function payrollCan(action) {
    if (isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager') return true;
    if (isMemberJs()) return false;
    if (action === 'payslip' || action === 'download' || action === 'print') {
      if (hasModulePerm('payslips', action === 'payslip' ? 'view' : action)) return true;
    }
    if (hasModulePerm('payroll', action || 'view')) return true;
    if (hasModulePerm('payslips', action === 'export' ? 'export' : (action || 'view'))) return true;
    return false;
  }

  async function renderPayrollMy() {
    var res = await entApi('/enterprise/payroll/me');
    var p = res.profile || null;
    var slips = res.payslips || [];
    var html = pageHeader('My Payroll & Payslips', 'Your payroll profile summary and issued payslips. Payslips are immutable snapshots generated from approved payroll periods.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh"><span class="material-symbols-outlined text-sm">refresh</span> Refresh</button>');
    if (!p) {
      html += card('Payroll Profile', emptyHtml('No payroll profile has been configured for your account yet. Contact your payroll administrator.'));
    } else {
      html += card('My Payroll Profile', detailList([
        ['Employee code', p.employeeCode || '—'],
        ['Designation', p.designation || '—'],
        ['Department', p.department || '—'],
        ['Branch', p.branchId || '—'],
        ['Employment type', prettyLabel(p.employmentType || '')],
        ['Pay type', prettyLabel(p.payType || '')],
        ['Base salary', fmtMoney(p.baseSalary, p.currency)],
        ['Bank', p.bankName ? p.bankName + (p.bankAccountLast4 ? ' ••••' + p.bankAccountLast4 : '') : '—'],
        ['PAN', p.pan || '—'],
        ['UAN', p.uan || '—'],
        ['PF / Professional tax', (p.pfEnabled ? 'PF enabled' : 'PF off') + ' · ' + (p.professionalTaxEnabled ? 'PT enabled' : 'PT off')],
        ['Attendance linked', p.attendanceLinked ? 'Yes' : 'No'],
        ['Effective from', p.effectiveFrom || '—'],
        ['Status', statusBadge(p.status || 'active'), true]
      ]));
    }
    var rows = slips.map(function (s) {
      var snap = s.snapshot || {};
      return [
        '<div class="font-semibold">' + esc(s.payslipNo || shortId(s.id)) + '</div>',
        esc((snap.month || s.issueDate || '—')),
        esc(fmtMoney(s.gross, s.currency)),
        esc(fmtMoney(s.deductions, s.currency)),
        esc(fmtMoney(s.net, s.currency)),
        statusBadge(s.status || 'issued'),
        '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollPayslipView" data-id="' + esc(s.id) + '">View</button>' +
          '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="payrollPayslipPdf" data-id="' + esc(s.id) + '">PDF</button>' +
        '</div>'
      ];
    });
    html += card('My Payslips (' + slips.length + ')', tableHtml(['Payslip No', 'Month', 'Gross', 'Deductions', 'Net Pay', 'Status', ''], rows, { empty: 'No payslips issued to you yet.' }));
    return html;
  }

  async function renderPayrollProfiles() {
    var f = getFilter('payrollProfiles', { q: '' });
    var res = await entApi('/enterprise/payroll/profiles' + qs({ q: f.q }));
    var profiles = res.profiles || [];
    var canEdit = payrollCan('edit') || payrollCan('create');
    var html = pageHeader('Employee Payroll Profiles', 'Salary structures, statutory identifiers, attendance linkage and payroll status per employee. No sample figures are ever assumed — validation runs before any final payslip.',
      canEdit ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="payrollProfileEdit"><span class="material-symbols-outlined text-sm">add</span> Configure Profile</button>' : '');
    html += card('Search', '<form data-ent-form="payrollProfilesFilter" class="oxy-form-grid">' +
      field('Search employee', inputHtml('q', f.q, { placeholder: 'Name, code, username, email' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Search</button></div></form>');
    var rows = profiles.map(function (u) {
      var p = u.profile || null;
      return [
        '<div class="font-semibold">' + esc(u.name || u.username || '—') + '</div><div class="text-[10px] text-slate-500">' + esc(u.role || '') + ' · ' + esc(u.email || '') + '</div>',
        esc(u.branchId || '—'),
        p ? esc(p.employeeCode || '—') : '<span class="text-slate-400">Not configured</span>',
        p ? esc(fmtMoney(p.baseSalary, p.currency)) : '—',
        p ? esc(prettyLabel(p.payType || 'monthly')) : '—',
        p ? statusBadge(p.status || 'active') : badge('No profile', 'slate'),
        p ? esc((p.structures || []).length + ' component(s)') : '—',
        canEdit ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollProfileEdit" data-user="' + esc(u.id) + '" data-name="' + esc(u.name || '') + '">' + (p ? 'Edit' : 'Configure') + '</button>' : ''
      ];
    });
    html += card('Employees (' + profiles.length + ')', tableHtml(['Employee', 'Branch', 'Code', 'Base salary', 'Pay type', 'Profile status', 'Structure', ''], rows, { empty: 'No employees found for payroll configuration.' }));
    return html;
  }

  FORMS.payrollProfilesFilter = function (form) {
    var v = formValues(form);
    ENT.filters.payrollProfiles = { q: (v.q || '').trim() };
    return loadSection('payroll-profiles');
  };

  function payrollStructureRowHtml(c) {
    c = c || {};
    function sel(v) {
      var opts = ['earning', 'allowance', 'incentive', 'bonus', 'deduction'];
      return opts.map(function (o) { return '<option value="' + o + '"' + (String(c.componentType || 'earning') === o ? ' selected' : '') + '>' + prettyLabel(o) + '</option>'; }).join('');
    }
    function calcSel() {
      var opts = [['fixed', 'Fixed amount'], ['percent_of_base', '% of base'], ['percent_of_gross', '% of gross']];
      return opts.map(function (o) { return '<option value="' + o[0] + '"' + (String(c.calcType || 'fixed') === o[0] ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('');
    }
    return '<div data-ent-row class="oxy-form-grid py-2 border-b border-slate-100">' +
      '<div class="oxy-field" style="grid-column:span 2"><label>Component name</label><input class="oxy-input" name="str_name" value="' + esc(c.componentName || '') + '" placeholder="e.g. HRA, Transport allowance"></div>' +
      '<div class="oxy-field"><label>Type</label><select class="oxy-input" name="str_type">' + sel() + '</select></div>' +
      '<div class="oxy-field"><label>Calculation</label><select class="oxy-input" name="str_calc">' + calcSel() + '</select></div>' +
      '<div class="oxy-field"><label>Amount / %</label><input class="oxy-input" type="number" min="0" step="0.01" name="str_amount" value="' + esc(c.amount !== undefined ? c.amount : 0) + '"></div>' +
    '</div>';
  }

  ACTIONS.payrollProfileEdit = function (ds) {
    var userId = ds.user || '';
    var load = userId ? entApi('/enterprise/payroll/profiles/' + encodeURIComponent(userId)).then(function (r) { return r.profile || null; }).catch(function () { return null; }) : Promise.resolve(null);
    load.then(function (p) {
      p = p || {};
      var structs = p.structures || [];
      var structHtml = (structs.length ? structs : [{}]).map(payrollStructureRowHtml).join('');
      var userSel = userOptions(userId || p.userId || '', { placeholder: 'Select employee…' });
      entOpenModal({
        title: userId || p.userId ? 'Edit Payroll Profile' : 'Configure Payroll Profile',
        subtitle: 'Base salary and structures are saved as authoritative records. Missing statutory details or invalid components produce validation errors before payslip approval.',
        wide: true,
        html: '<input type="hidden" name="existingUserId" value="' + esc(p.userId || userId || '') + '">' +
          '<div class="oxy-form-grid">' +
          field('Employee *', selectHtml('userId', userSel, userId || p.userId || '', { required: true })) +
          field('Branch', selectHtml('branchId', branchOptions(p.branchId || activeBranchFilter() || 'HQ', { all: false }), p.branchId || activeBranchFilter() || 'HQ')) +
          field('Employee code', inputHtml('employeeCode', p.employeeCode || '')) +
          field('Designation', inputHtml('designation', p.designation || '')) +
          field('Department', inputHtml('department', p.department || '')) +
          field('Employment type', selectHtml('employmentType', [['full_time', 'Full time'], ['part_time', 'Part time'], ['contract', 'Contract'], ['intern', 'Intern']].map(function (x) { return { value: x[0], label: x[1] }; }), p.employmentType || 'full_time')) +
          field('Pay type', selectHtml('payType', [['monthly', 'Monthly'], ['daily', 'Daily'], ['hourly', 'Hourly']].map(function (x) { return { value: x[0], label: x[1] }; }), p.payType || 'monthly')) +
          field('Base salary *', inputHtml('baseSalary', p.baseSalary !== undefined ? p.baseSalary : '', { type: 'number', min: 0, step: '0.01', required: true })) +
          field('Currency', selectHtml('currency', ['INR', 'USD', 'AED', 'GBP', 'EUR'], p.currency || 'INR')) +
          field('Bank name', inputHtml('bankName', p.bankName || '')) +
          field('Bank account number', inputHtml('bankAccountNumber', '', { placeholder: p.bankAccountLast4 ? 'Saved ••••' + p.bankAccountLast4 + ' — enter only to replace' : 'Digits only; only last 4 stored' })) +
          field('PAN', inputHtml('pan', p.pan || '', { placeholder: 'ABCDE1234F', maxlength: '10' })) +
          field('UAN', inputHtml('uan', p.uan || '')) +
          field('Effective from', inputHtml('effectiveFrom', p.effectiveFrom || todayStr(), { type: 'date' })) +
          field('Status', selectHtml('status', [{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }], p.status || 'active')) +
          '<div class="flex items-end">' + checkboxHtml('pfEnabled', !!p.pfEnabled, 'PF enabled') + '</div>' +
          '<div class="flex items-end">' + checkboxHtml('professionalTaxEnabled', !!p.professionalTaxEnabled, 'Professional tax enabled') + '</div>' +
          '<div class="flex items-end">' + checkboxHtml('attendanceLinked', !!p.attendanceLinked, 'Attendance / leave linked salary adjustments') + '</div>' +
          field('Notes', textareaHtml('notes', p.notes || '', { rows: 2 }), true) +
          '</div>' +
          '<div class="mt-3"><div class="flex items-center justify-between"><div class="text-[11px] font-bold text-slate-600">Salary structure components</div>' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-add-row="pay-str-tpl" data-ent-row-target="[data-ent-str-rows]"><span class="material-symbols-outlined text-sm">add</span> Add component</button></div>' +
          '<div data-ent-str-rows>' + structHtml + '</div><template id="pay-str-tpl">' + payrollStructureRowHtml({}) + '</template></div>',
        submitText: 'Save payroll profile',
        onSubmit: function (vals, formEl) {
          if (!vals.userId) throw new Error('Select an employee.');
          var rows = collectRowItems(formEl, '[data-ent-row]', {
            componentName: 'str_name', componentType: 'str_type', calcType: 'str_calc', amount: 'str_amount'
          }).filter(function (r) { return String(r.componentName || '').trim() !== ''; }).map(function (r) {
            return { componentName: String(r.componentName).trim(), componentType: r.componentType || 'earning', calcType: r.calcType || 'fixed', amount: n(r.amount, 0) };
          });
          var body = {
            userId: vals.userId, branchId: vals.branchId || undefined,
            baseSalary: n(vals.baseSalary, 0), payType: vals.payType || 'monthly',
            employmentType: vals.employmentType || 'full_time',
            employeeCode: (vals.employeeCode || '').trim(), designation: (vals.designation || '').trim(),
            department: (vals.department || '').trim(), currency: vals.currency || 'INR',
            bankName: (vals.bankName || '').trim(), pan: (vals.pan || '').trim(), uan: (vals.uan || '').trim(),
            pfEnabled: !!vals.pfEnabled, professionalTaxEnabled: !!vals.professionalTaxEnabled,
            attendanceLinked: !!vals.attendanceLinked, status: vals.status || 'active',
            effectiveFrom: vals.effectiveFrom || todayStr(), notes: (vals.notes || '').trim(), structures: rows
          };
          if (vals.bankAccountNumber && String(vals.bankAccountNumber).trim()) body.bankAccountNumber = String(vals.bankAccountNumber).trim();
          return entApi('/enterprise/payroll/profiles', { method: 'POST', body: body }).then(function () {
            notify('Payroll profile saved.');
            return loadSection(ENT.currentSection);
          });
        }
      });
    }).catch(function (err) { notify((err && err.message) || 'Could not load payroll profile.', 'error'); });
  };

  async function renderPayrollPeriods() {
    if (ENT.selected.periodId) return renderPayrollPeriodDetail(ENT.selected.periodId);
    var f = getFilter('payrollPeriods', { status: '', month: '' });
    var res = await entApi('/enterprise/payroll/periods' + qs({ status: f.status, month: f.month }));
    var periods = res.periods || [];
    var canCreate = payrollCan('create');
    var html = pageHeader('Payroll Periods', 'Monthly payroll processing: create period → calculate from profiles, attendance, leave and approved adjustments → approve → lock → generate payslips.',
      canCreate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="payrollPeriodNew"><span class="material-symbols-outlined text-sm">add</span> New Period</button>' : '');
    html += card('Filters', '<form data-ent-form="payrollPeriodsFilter" class="oxy-form-grid">' +
      field('Status', selectHtml('status', [{ value: '', label: 'All' }, { value: 'open', label: 'Open' }, { value: 'approved', label: 'Approved' }, { value: 'locked', label: 'Locked' }], f.status)) +
      field('Month', inputHtml('month', f.month, { type: 'month' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    var rows = periods.map(function (p) {
      return [
        '<div class="font-semibold">' + esc(p.month || '—') + '</div><div class="text-[10px] text-slate-500">' + esc(prettyLabel(p.branchId || 'all')) + '</div>',
        esc((p.startDate || '') + ' → ' + (p.endDate || '')),
        esc(p.itemCount || 0),
        statusBadge(p.status || 'open'),
        esc(p.approvedAt ? fmtDate(p.approvedAt) : '—'),
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollPeriodOpen" data-id="' + esc(p.id) + '">Open</button>'
      ];
    });
    html += card('Payroll periods (' + periods.length + ')', tableHtml(['Month', 'Scope', 'Dates', 'Employees', 'Status', 'Approved', ''], rows, { empty: 'No payroll periods created yet.' }));
    return html;
  }

  FORMS.payrollPeriodsFilter = function (form) {
    var v = formValues(form);
    ENT.filters.payrollPeriods = { status: v.status || '', month: v.month || '' };
    return loadSection('payroll');
  };

  ACTIONS.payrollPeriodNew = function () {
    entOpenModal({
      title: 'New Payroll Period',
      subtitle: 'Opening a period does not create figures. Run Calculate to snapshot salaries, structures, attendance/leave and approved adjustments.',
      html: '<div class="oxy-form-grid">' +
        field('Month *', inputHtml('month', monthStr(), { type: 'month', required: true })) +
        field('Branch scope', selectHtml('branchId', branchOptions('all', { all: true, allLabel: 'All branches' }), 'all')) +
        field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
        '</div>',
      submitText: 'Open period',
      onSubmit: function (vals) {
        if (!vals.month) throw new Error('Month is required.');
        return entApi('/enterprise/payroll/periods', { method: 'POST', body: { month: vals.month, branchId: vals.branchId || 'all', notes: (vals.notes || '').trim() } }).then(function (res) {
          notify('Payroll period opened.');
          if (res.period && res.period.id) ENT.selected.periodId = res.period.id;
          return loadSection('payroll');
        });
      }
    });
  };

  ACTIONS.payrollPeriodOpen = function (ds) {
    if (!ds.id) return;
    ENT.selected.periodId = ds.id;
    return loadSection('payroll');
  };

  ACTIONS.payrollPeriodBack = function () {
    ENT.selected.periodId = null;
    return loadSection('payroll');
  };

  async function renderPayrollPeriodDetail(periodId) {
    var res = await entApi('/enterprise/payroll/periods/' + encodeURIComponent(periodId));
    var p = res.period || {};
    var items = p.items || [];
    var status = String(p.status || 'open').toLowerCase();
    var canEdit = payrollCan('edit') && ['open'].indexOf(status) !== -1;
    var canApprove = payrollCan('approve') && ['open'].indexOf(status) !== -1;
    var canLock = (payrollCan('manage') || payrollCan('approve')) && status === 'approved';
    var canGenerate = payrollCan('create') && ['approved', 'locked'].indexOf(status) !== -1;

    var actions = '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollPeriodBack"><span class="material-symbols-outlined text-sm">arrow_back</span> Back</button>' +
      (canEdit ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="payrollPeriodAction" data-id="' + esc(p.id) + '" data-act="calculate"><span class="material-symbols-outlined text-sm">calculate</span> Calculate</button>' : '') +
      (canEdit ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollPeriodAdjust" data-id="' + esc(p.id) + '"><span class="material-symbols-outlined text-sm">tune</span> Add Adjustment</button>' : '') +
      (canApprove ? '<button type="button" class="oxy-btn oxy-btn-success oxy-btn-sm" data-ent-action="payrollPeriodAction" data-id="' + esc(p.id) + '" data-act="approve">Approve Period</button>' : '') +
      (canLock ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollPeriodAction" data-id="' + esc(p.id) + '" data-act="lock">Lock Period</button>' : '') +
      (canGenerate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="payrollPeriodPayslips" data-id="' + esc(p.id) + '">Generate All Payslips</button>' : '');

    var html = pageHeader('Payroll Period ' + (p.month || '') + ' — ' + prettyLabel(status),
      'Scope: ' + (p.branchId || 'all') + ' · ' + (p.startDate || '') + ' → ' + (p.endDate || '') + (p.notes ? ' · ' + p.notes : ''), actions);

    var errCount = 0;
    items.forEach(function (it) { if ((it.validationErrors || []).length) errCount++; });
    html += card('Period summary', metricGrid([
      { label: 'Employees', value: items.length },
      { label: 'With validation errors', value: errCount },
      { label: 'Gross earnings', value: fmtMoney(items.reduce(function (a, b) { return a + n(b.grossEarnings, 0); }, 0), 'INR') },
      { label: 'Total deductions', value: fmtMoney(items.reduce(function (a, b) { return a + n(b.totalDeductions, 0); }, 0), 'INR') },
      { label: 'Net payroll', value: fmtMoney(items.reduce(function (a, b) { return a + n(b.netPay, 0); }, 0), 'INR') },
      { label: 'Status', value: prettyLabel(status) }
    ]));

    var rows = items.map(function (it) {
      var errs = it.validationErrors || [];
      var canSlip = ['approved', 'locked'].indexOf(status) !== -1 && !errs.length && payrollCan('create');
      return [
        '<div class="font-semibold">' + esc(it.employeeName || it.userId || '—') + '</div><div class="text-[10px] text-slate-500">' + esc(it.employeeCode || '') + '</div>',
        esc(fmtMoney(it.baseSalary, 'INR')),
        esc(fmtMoney(n(it.allowances, 0) + n(it.incentives, 0) + n(it.bonuses, 0) + n(it.overtimeAmount, 0) + n(it.otherEarnings, 0), 'INR')),
        esc(fmtMoney(n(it.leaveDeduction, 0) + n(it.otherDeductions, 0), 'INR')),
        esc(fmtMoney(it.grossEarnings, 'INR')),
        esc(fmtMoney(it.totalDeductions, 'INR')),
        '<strong>' + esc(fmtMoney(it.netPay, 'INR')) + '</strong>',
        statusBadge(it.status || 'draft') + (errs.length ? '<div class="mt-1 text-[10px] text-red-600">' + esc(errs.join(' ')) + '</div>' : ''),
        (it.payslipNo ? '<div class="text-[10px] font-mono text-slate-500">' + esc(it.payslipNo) + '</div>' : '') +
          (canSlip ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollItemPayslip" data-id="' + esc(it.id) + '">Generate Payslip</button>' : '')
      ];
    });
    html += card('Payroll register (' + items.length + ')', tableHtml(['Employee', 'Base', 'Allowances / incentives', 'Deductions', 'Gross', 'Total deductions', 'Net pay', 'Status / validation', ''], rows, { empty: 'No payroll items yet. Configure employee payroll profiles and run Calculate.' }));
    return html;
  }

  ACTIONS.payrollPeriodAction = function (ds) {
    if (!ds.id || !ds.act) return;
    var act = ds.act;
    var labels = { calculate: 'Calculate payroll from saved profiles, attendance, leave and approved adjustments?', approve: 'Approve this payroll period? Draft items become approved and locked from recalculation.', lock: 'Lock this payroll period? Locked periods cannot be modified.' };
    return confirmAction(labels[act] || ('Proceed with ' + act + '?')).then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/payroll/periods/' + encodeURIComponent(ds.id) + '/' + act, { method: 'POST', body: {} }).then(function (res) {
        var result = res.result || {};
        var msg = prettyLabel(act) + ' complete';
        if (act === 'calculate') msg += ': ' + (result.items || result.count || 0) + ' employee(s), ' + (result.validationErrors || result.errors || 0) + ' validation issue(s).';
        notify(msg + '.');
        return loadSection('payroll');
      });
    });
  };

  ACTIONS.payrollPeriodAdjust = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Add Payroll Adjustment',
      subtitle: 'Adjustments are recorded as separate approved entries and applied on the next Calculate.',
      html: '<div class="oxy-form-grid">' +
        field('Employee *', selectHtml('userId', userOptions('', { crmOnly: true }), '', { required: true })) +
        field('Adjustment type', selectHtml('adjustmentType', [['bonus', 'Bonus'], ['incentive', 'Incentive'], ['allowance', 'Allowance'], ['deduction', 'Deduction'], ['overtime', 'Overtime']].map(function (x) { return { value: x[0], label: x[1] }; }), 'bonus')) +
        field('Amount *', inputHtml('amount', '', { type: 'number', min: 0.01, step: '0.01', required: true })) +
        field('Reason *', textareaHtml('reason', '', { rows: 2 }), true) +
        '</div>',
      submitText: 'Add adjustment',
      onSubmit: function (vals) {
        if (!vals.userId) throw new Error('Select an employee.');
        var amount = n(vals.amount, 0);
        if (amount <= 0) throw new Error('Amount must be greater than zero.');
        if (!vals.reason || !vals.reason.trim()) throw new Error('A reason is required.');
        return entApi('/enterprise/payroll/adjustments', {
          method: 'POST',
          body: { periodId: ds.id, userId: vals.userId, adjustmentType: vals.adjustmentType || 'bonus', amount: amount, reason: vals.reason.trim() }
        }).then(function () {
          notify('Adjustment recorded. Run Calculate to apply it to the register.');
          return loadSection('payroll');
        });
      }
    });
  };

  ACTIONS.payrollItemPayslip = function (ds) {
    if (!ds.id) return;
    return entApi('/enterprise/payroll/items/' + encodeURIComponent(ds.id) + '/payslip', { method: 'POST', body: {} }).then(function (res) {
      notify('Payslip generated: ' + ((res.payslip && res.payslip.payslipNo) || ''));
      return loadSection('payroll');
    });
  };

  ACTIONS.payrollPeriodPayslips = function (ds) {
    if (!ds.id) return;
    return confirmAction('Generate immutable payslips for all eligible employees in this period?').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/payroll/periods/' + encodeURIComponent(ds.id) + '/payslips', { method: 'POST', body: {} }).then(function (res) {
        var r = res.result || {};
        notify('Payslips generated: ' + (r.generated !== undefined ? r.generated : (r.count || 0)) + (r.skipped ? ', skipped ' + r.skipped : '') + '.');
        return loadSection('payroll');
      });
    });
  };

  async function renderPayrollPayslips() {
    var f = getFilter('payrollPayslips', { periodId: '', userId: '', q: '' });
    var res = await entApi('/enterprise/payroll/payslips' + qs({ periodId: f.periodId, userId: f.userId, q: f.q }));
    var slips = res.payslips || [];
    var canExport = payrollCan('export');
    var html = pageHeader('Payslips', 'Issued payslips are immutable snapshots. Download branded PDFs following the official OxyFit Payslip layout.',
      (canExport ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollPayslipsExport"><span class="material-symbols-outlined text-sm">download</span> Export CSV</button>' : ''));
    html += card('Filters', '<form data-ent-form="payrollPayslipsFilter" class="oxy-form-grid">' +
      field('Search payslip / user', inputHtml('q', f.q)) +
      field('User ID', inputHtml('userId', f.userId)) +
      field('Period ID', inputHtml('periodId', f.periodId)) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    var rows = slips.map(function (s) {
      var snap = s.snapshot || {};
      var emp = snap.employee || {};
      return [
        '<div class="font-semibold">' + esc(s.payslipNo || shortId(s.id)) + '</div>',
        esc(emp.name || s.userId || '—') + '<div class="text-[10px] text-slate-500">' + esc(emp.code || '') + '</div>',
        esc(snap.month || s.issueDate || '—'),
        esc(fmtMoney(s.gross, s.currency)),
        esc(fmtMoney(s.deductions, s.currency)),
        '<strong>' + esc(fmtMoney(s.net, s.currency)) + '</strong>',
        esc(fmtDate(s.createdAt)),
        '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollPayslipView" data-id="' + esc(s.id) + '">View</button>' +
          '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="payrollPayslipPdf" data-id="' + esc(s.id) + '">PDF</button>' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="payrollPayslipEmail" data-id="' + esc(s.id) + '">Email</button>' +
        '</div>'
      ];
    });
    html += card('Payslips (' + slips.length + ')', tableHtml(['Payslip No', 'Employee', 'Month', 'Gross', 'Deductions', 'Net pay', 'Generated', ''], rows, { empty: 'No payslips found.' }));
    return html;
  }

  FORMS.payrollPayslipsFilter = function (form) {
    var v = formValues(form);
    ENT.filters.payrollPayslips = { periodId: (v.periodId || '').trim(), userId: (v.userId || '').trim(), q: (v.q || '').trim() };
    return loadSection('payroll-payslips');
  };

  ACTIONS.payrollPayslipsExport = function () {
    var f = getFilter('payrollPayslips', { periodId: '', userId: '', q: '' });
    return entDownload('/enterprise/payroll/payslips/export' + qs({ periodId: f.periodId, userId: f.userId }), 'oxyfit_payslips.csv')
      .then(function (name) { notify('Exported ' + name); });
  };

  ACTIONS.payrollPayslipPdf = function (ds) {
    if (!ds.id) return;
    return entDownload('/enterprise/payroll/payslips/' + encodeURIComponent(ds.id) + '/pdf', 'payslip.pdf')
      .then(function (name) { notify('Downloaded ' + name); });
  };

  ACTIONS.payrollPayslipEmail = function (ds) {
    if (!ds.id) return;
    return entApi('/enterprise/payroll/payslips/' + encodeURIComponent(ds.id) + '/email', { method: 'POST', body: {} })
      .then(function (res) { notify(res.message || 'Payslip emailed.'); });
  };

  ACTIONS.payrollPayslipView = function (ds) {
    if (!ds.id) return;
    return entApi('/enterprise/payroll/payslips/' + encodeURIComponent(ds.id)).then(function (res) {
      var s = res.payslip || {};
      var snap = s.snapshot || {};
      var emp = snap.employee || {};
      var employer = snap.employer || {};
      var earnings = [];
      var deductions = [];
      var item = snap.item || {};
      earnings.push(['Base salary', fmtMoney(item.baseSalary || s.gross, s.currency)]);
      if (n(item.allowances, 0)) earnings.push(['Allowances', fmtMoney(item.allowances, s.currency)]);
      if (n(item.incentives, 0)) earnings.push(['Incentives', fmtMoney(item.incentives, s.currency)]);
      if (n(item.bonuses, 0)) earnings.push(['Bonuses', fmtMoney(item.bonuses, s.currency)]);
      if (n(item.overtimeAmount, 0)) earnings.push(['Overtime', fmtMoney(item.overtimeAmount, s.currency)]);
      if (n(item.otherEarnings, 0)) earnings.push(['Other earnings', fmtMoney(item.otherEarnings, s.currency)]);
      if (n(item.leaveDeduction, 0)) deductions.push(['Leave / attendance adjustment', fmtMoney(item.leaveDeduction, s.currency)]);
      if (n(item.otherDeductions, 0)) deductions.push(['Other deductions', fmtMoney(item.otherDeductions, s.currency)]);
      var html = '<div class="oxy-form-grid">' +
        '<div>' + detailList([
          ['Payslip No', s.payslipNo], ['Month', snap.month || s.issueDate], ['Employee', emp.name || s.userId],
          ['Employee code', emp.code || '—'], ['Designation', emp.designation || '—'], ['Department', emp.department || '—'],
          ['Branch', s.branchId || '—'], ['PAN', emp.pan || '—'], ['UAN', emp.uan || '—'],
          ['Bank', emp.bankName ? emp.bankName + (emp.bankAccountLast4 ? ' ••••' + emp.bankAccountLast4 : '') : '—'],
          ['Employer', employer.name || '—'], ['Generated', fmtDate(s.createdAt)]
        ]) + '</div>' +
        '<div>' +
          tableHtml(['Earnings', 'Amount'], earnings.map(function (e) { return [esc(e[0]), esc(e[1])]; })) +
          '<div class="mt-2">' + tableHtml(['Deductions', 'Amount'], deductions.map(function (d) { return [esc(d[0]), esc(d[1])]; }), { empty: 'No deductions' }) + '</div>' +
          '<div class="mt-3 p-3 rounded-lg bg-slate-50 border border-slate-200 flex items-center justify-between"><span class="text-xs font-semibold text-slate-600">Net Pay</span><strong class="text-base text-slate-900">' + esc(fmtMoney(s.net, s.currency)) + '</strong></div>' +
          '<div class="mt-2 text-[11px] text-slate-500">Gross ' + esc(fmtMoney(s.gross, s.currency)) + ' · Deductions ' + esc(fmtMoney(s.deductions, s.currency)) + '</div>' +
        '</div></div>';
      entOpenModal({
        title: 'Payslip ' + (s.payslipNo || ''),
        wide: true,
        hideSubmit: true,
        html: html,
        onSuccess: function () {}
      });
    }).catch(function (err) { notify((err && err.message) || 'Could not load payslip.', 'error'); });
  };

  /* =====================================================================
   * 10. Customer Invoices
   * ===================================================================== */
  function invoiceCan(action) {
    if (isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager') return true;
    if (hasModulePerm('customer_invoices', action || 'view')) return true;
    if (hasModulePerm('financials', action || 'view')) return true;
    return false;
  }

  async function renderInvoices() {
    if (ENT.selected.invoiceId) return renderInvoiceDetail(ENT.selected.invoiceId);
    var f = getFilter('invoices', { status: '', paymentStatus: '', dateFrom: '', dateTo: '', q: '' });
    var res = await entApi('/enterprise/invoices' + qs({
      branch: activeBranchFilter() || 'all', status: f.status, paymentStatus: f.paymentStatus,
      dateFrom: f.dateFrom, dateTo: f.dateTo, q: f.q
    }));
    var invoices = res.invoices || [];
    var canCreate = invoiceCan('create');
    var canExport = invoiceCan('export');
    var html = pageHeader('Customer Invoices', 'Branded GST-ready invoices with concurrency-safe numbering per tenant/legal entity, partial payments, credit notes/adjustments, cancellation with authorization and PDF download/email.',
      (canCreate ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="invNew"><span class="material-symbols-outlined text-sm">add</span> New Invoice</button>' : '') +
      (canExport ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="invExport"><span class="material-symbols-outlined text-sm">download</span> Export CSV</button>' : ''));

    html += card('Filters', '<form data-ent-form="invoicesFilter" class="oxy-form-grid">' +
      field('Search', inputHtml('q', f.q, { placeholder: 'Invoice no, customer, email, phone' })) +
      field('Status', selectHtml('status', [{ value: '', label: 'All' }, { value: 'issued', label: 'Issued' }, { value: 'cancelled', label: 'Cancelled' }], f.status)) +
      field('Payment status', selectHtml('paymentStatus', [{ value: '', label: 'All' }, { value: 'unpaid', label: 'Unpaid' }, { value: 'partial', label: 'Partially paid' }, { value: 'paid', label: 'Paid' }], f.paymentStatus)) +
      field('From date', inputHtml('dateFrom', f.dateFrom, { type: 'date' })) +
      field('To date', inputHtml('dateTo', f.dateTo, { type: 'date' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');

    var rows = invoices.map(function (inv) {
      return [
        '<div class="font-semibold">' + esc(inv.invoiceNo || shortId(inv.id)) + '</div><div class="text-[10px] text-slate-500">' + esc(inv.branchId || '') + '</div>',
        '<div>' + esc(inv.customerName || '—') + '</div><div class="text-[10px] text-slate-500">' + esc(inv.customerEmail || inv.customerPhone || '') + '</div>',
        esc(fmtDate(inv.invoiceDate, false)) + '<div class="text-[10px] text-slate-500">Due ' + esc(inv.dueDate || '—') + '</div>',
        esc(fmtMoney(inv.total, inv.currency)),
        esc(fmtMoney(inv.paidAmount, inv.currency)),
        esc(fmtMoney(inv.balance, inv.currency)),
        statusBadge(inv.status || '') + ' ' + statusBadge(inv.paymentStatus || inv.status || ''),
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="invOpen" data-id="' + esc(inv.id) + '">Open</button>'
      ];
    });
    html += card('Invoices (' + invoices.length + ')', tableHtml(['Invoice', 'Customer', 'Issued / Due', 'Total', 'Paid', 'Balance', 'Status', ''], rows, { empty: 'No customer invoices found.' }));
    return html;
  }

  FORMS.invoicesFilter = function (form) {
    var v = formValues(form);
    ENT.filters.invoices = { status: v.status || '', paymentStatus: v.paymentStatus || '', dateFrom: v.dateFrom || '', dateTo: v.dateTo || '', q: (v.q || '').trim() };
    return loadSection('invoices');
  };

  ACTIONS.invOpen = function (ds) {
    if (!ds.id) return;
    ENT.selected.invoiceId = ds.id;
    return loadSection('invoices');
  };

  ACTIONS.invBack = function () {
    ENT.selected.invoiceId = null;
    return loadSection('invoices');
  };

  ACTIONS.invExport = function () {
    var f = getFilter('invoices', { status: '', paymentStatus: '', dateFrom: '', dateTo: '', q: '' });
    return entDownload('/enterprise/invoices/export' + qs({
      branch: activeBranchFilter() || 'all', status: f.status, paymentStatus: f.paymentStatus, dateFrom: f.dateFrom, dateTo: f.dateTo
    }), 'oxyfit_customer_invoices.csv').then(function (name) { notify('Exported ' + name); });
  };

  function invItemRowHtml() {
    return '<div data-ent-row class="oxy-form-grid py-2 border-b border-slate-100">' +
      '<div class="oxy-field" style="grid-column:span 2"><label>Description *</label><input class="oxy-input" name="item_description" placeholder="Product or service description"></div>' +
      '<div class="oxy-field"><label>Type</label><select class="oxy-input" name="item_type"><option value="service">Service</option><option value="product">Product</option><option value="membership">Membership</option><option value="package">Package</option></select></div>' +
      '<div class="oxy-field"><label>HSN / SAC</label><input class="oxy-input" name="item_hsn" placeholder="Optional"></div>' +
      '<div class="oxy-field"><label>Qty *</label><input class="oxy-input" type="number" name="item_quantity" min="0.001" step="0.001" value="1"></div>' +
      '<div class="oxy-field"><label>Unit</label><input class="oxy-input" name="item_unit" placeholder="pcs / hrs"></div>' +
      '<div class="oxy-field"><label>Rate *</label><input class="oxy-input" type="number" name="item_rate" min="0" step="0.01" value="0"></div>' +
      '<div class="oxy-field"><label>Discount %</label><input class="oxy-input" type="number" name="item_discountPct" min="0" max="100" step="0.01" value="0"></div>' +
      '<div class="oxy-field"><label>Tax %</label><input class="oxy-input" type="number" name="item_taxRate" min="0" max="100" step="0.01" value="0"></div>' +
    '</div>';
  }

  ACTIONS.invNew = function () {
    entOpenModal({
      title: 'New Customer Invoice',
      subtitle: 'The invoice is issued immediately with a concurrency-safe number. Issued invoices are never silently modified; corrections use credit/debit notes or cancellation.',
      wide: true,
      html: '<div class="oxy-form-grid">' +
        field('Customer name *', inputHtml('customerName', '', { required: true })) +
        field('Customer / member ID', inputHtml('customerId', '', { placeholder: 'Optional linked student/member ID' })) +
        field('Email', inputHtml('customerEmail', '', { type: 'email' })) +
        field('Phone', inputHtml('customerPhone', '')) +
        field('GSTIN', inputHtml('customerGstin', '', { maxlength: '15' })) +
        field('Place of supply', selectHtml('placeOfSupply', (typeof GST_STATE_CODES !== 'undefined' ? GST_STATE_CODES : []).map(function (s) { return { value: s[0], label: s[0] + ' - ' + s[1] }; }), '', { placeholder: 'Automatic (customer GSTIN, else branch state)' })) +
        field('Invoice date *', inputHtml('invoiceDate', todayStr(), { type: 'date', required: true })) +
        field('Due date *', inputHtml('dueDate', shiftDays(7), { type: 'date', required: true })) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
        field('Legal entity', inputHtml('legalEntityId', 'default', { placeholder: 'Legal entity / company code' })) +
        field('Currency', selectHtml('currency', ['INR', 'USD', 'AED', 'GBP', 'EUR'], 'INR')) +
        field('Invoice prefix', inputHtml('prefix', 'INV')) +
        field('Prices entered', selectHtml('priceMode', [{ value: 'exclusive', label: 'Before tax (tax added on top)' }, { value: 'inclusive', label: 'Including tax (tax backed out)' }], 'exclusive')) +
        field('Default tax %', inputHtml('taxRate', '0', { type: 'number', min: 0, max: 100, step: '0.01' })) +
        field('Bill-level discount', inputHtml('discountAmount', '0', { type: 'number', min: 0, step: '0.01' })) +
        field('Coupon code', inputHtml('couponCode', '', { placeholder: 'Optional; applied before tax' })) +
        field('Billing address', textareaHtml('billingAddress', '', { rows: 2 }), true) +
        field('Notes', textareaHtml('notes', '', { rows: 2 })) +
        field('Terms', textareaHtml('terms', '', { rows: 2 })) +
        '</div>' +
        '<div class="mt-3"><div class="flex items-center justify-between"><div class="text-[11px] font-bold text-slate-600">Line items</div>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-add-row="inv-row-tpl" data-ent-row-target="[data-ent-inv-rows]"><span class="material-symbols-outlined text-sm">add</span> Add line</button></div>' +
        '<div data-ent-inv-rows>' + invItemRowHtml() + '</div><template id="inv-row-tpl">' + invItemRowHtml() + '</template></div>',
      submitText: 'Issue invoice',
      onSubmit: function (vals, formEl) {
        if (!vals.customerName || !vals.customerName.trim()) throw new Error('Customer name is required.');
        var rows = collectRowItems(formEl, '[data-ent-row]', {
          description: 'item_description', itemType: 'item_type', hsnSac: 'item_hsn',
          quantity: 'item_quantity', unit: 'item_unit', rate: 'item_rate',
          discountPct: 'item_discountPct', taxRate: 'item_taxRate'
        }).filter(function (r) { return String(r.description || '').trim() !== ''; });
        if (!rows.length) throw new Error('Add at least one line item with a description.');
        var items = rows.map(function (r) {
          return {
            description: String(r.description).trim(), itemType: r.itemType || 'service',
            hsnSac: (r.hsnSac || '').trim() || undefined, quantity: n(r.quantity, 1) || 1,
            unit: (r.unit || '').trim() || undefined, rate: n(r.rate, 0),
            discountPct: n(r.discountPct, 0), taxRate: n(r.taxRate, 0)
          };
        });
        return entApi('/enterprise/invoices', {
          method: 'POST',
          body: {
            customerName: vals.customerName.trim(), customerId: (vals.customerId || '').trim() || undefined,
            billingAddress: (vals.billingAddress || '').trim(), customerEmail: (vals.customerEmail || '').trim(),
            customerPhone: (vals.customerPhone || '').trim(), customerGstin: (vals.customerGstin || '').trim().toUpperCase(),
            placeOfSupply: (vals.placeOfSupply || '').trim() || undefined,
            branchId: vals.branchId || undefined, legalEntityId: (vals.legalEntityId || 'default').trim(),
            invoiceDate: vals.invoiceDate || todayStr(), dueDate: vals.dueDate || shiftDays(7),
            currency: vals.currency || 'INR', items: items, couponCode: (vals.couponCode || '').trim().toUpperCase() || undefined, priceMode: vals.priceMode === 'inclusive' ? 'inclusive' : 'exclusive',
            discountAmount: n(vals.discountAmount, 0), taxRate: n(vals.taxRate, 0),
            notes: (vals.notes || '').trim(), terms: (vals.terms || '').trim(),
            prefix: (vals.prefix || 'INV').trim() || 'INV'
          }
        }).then(function (res) {
          notify('Invoice issued: ' + ((res.invoice && res.invoice.invoiceNo) || ''));
          if (res.invoice && res.invoice.id) ENT.selected.invoiceId = res.invoice.id;
          return loadSection('invoices');
        });
      }
    });
  };

  async function renderInvoiceDetail(invoiceId) {
    var res = await entApi('/enterprise/invoices/' + encodeURIComponent(invoiceId));
    var inv = res.invoice || {};
    var items = inv.items || [];
    var payments = inv.payments || [];
    var adjustments = inv.adjustments || [];
    var status = String(inv.status || 'issued').toLowerCase();
    var isCancelled = status === 'cancelled';
    var canEdit = invoiceCan('edit') || invoiceCan('create');
    var canApprove = invoiceCan('approve');
    var canPrint = invoiceCan('download') || invoiceCan('print') || invoiceCan('view');

    var actions = '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="invBack"><span class="material-symbols-outlined text-sm">arrow_back</span> Back</button>' +
      (canPrint ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="invPdf" data-id="' + esc(inv.id) + '"><span class="material-symbols-outlined text-sm">picture_as_pdf</span> Download PDF</button>' : '') +
      (canEdit && !isCancelled ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="invEmail" data-id="' + esc(inv.id) + '" data-email="' + esc(inv.customerEmail || '') + '"><span class="material-symbols-outlined text-sm">mail</span> Email</button>' : '') +
      (canEdit && !isCancelled && n(inv.balance, 0) > 0.009 ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="invPayment" data-id="' + esc(inv.id) + '" data-balance="' + esc(inv.balance) + '" data-currency="' + esc(inv.currency || 'INR') + '"><span class="material-symbols-outlined text-sm">payments</span> Record Payment</button>' : '') +
      (canEdit && !isCancelled ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="invAdjust" data-id="' + esc(inv.id) + '" data-can-approve="' + (canApprove ? '1' : '0') + '">Add Credit / Debit Note</button>' : '') +
      (canApprove && !isCancelled ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="invCancel" data-id="' + esc(inv.id) + '" data-no="' + esc(inv.invoiceNo || '') + '">Cancel Invoice</button>' : '');

    var html = pageHeader('Invoice ' + (inv.invoiceNo || ''),
      (inv.customerName || '') + ' · ' + prettyLabel(status) + ' · ' + prettyLabel(inv.paymentStatus || '') + ' · ' + (inv.branchId || ''),
      actions);

    if (isCancelled) {
      html += '<div class="oxy-inline-msg is-error"><strong>Cancelled ' + esc(fmtDate(inv.cancelledAt)) + ':</strong> ' + esc(inv.cancelReason || 'No reason recorded') + '. Cancelled invoices are retained for audit and cannot accept payments.</div>';
    }

    html += '<div class="grid grid-cols-1 lg:grid-cols-2 gap-4">';
    html += card('Invoice details', detailList([
      ['Invoice no', inv.invoiceNo],
      ['Legal entity', inv.legalEntityId || 'default'],
      ['Customer', inv.customerName],
      ['GSTIN', inv.customerGstin || '—'],
      ['Email / Phone', (inv.customerEmail || '—') + ' / ' + (inv.customerPhone || '—')],
      ['Billing address', inv.billingAddress || '—'],
      ['Invoice date', inv.invoiceDate],
      ['Due date', inv.dueDate],
      ['Status', statusBadge(status) + ' ' + statusBadge(inv.paymentStatus || ''), true],
      ['Issued at', inv.issuedAt ? fmtDate(inv.issuedAt) : '—'],
      ['Notes', inv.notes || '—'],
      ['Terms', inv.terms || '—']
    ]));
    html += card('Totals', detailList([
      ['Subtotal', fmtMoney(inv.subtotal, inv.currency)],
      ['Discount', fmtMoney(inv.discountAmount, inv.currency)],
      ['Tax', fmtMoney(inv.taxAmount, inv.currency) + (inv.taxType === 'intra'
        ? ' (CGST ' + fmtMoney(inv.cgstAmount, inv.currency) + ' + SGST ' + fmtMoney(inv.sgstAmount, inv.currency) + ')'
        : inv.taxType === 'inter' ? ' (IGST ' + fmtMoney(inv.igstAmount, inv.currency) + ')' : '')],
      ['Supplier GSTIN', (inv.supplierGstin || '—') + (inv.placeOfSupply ? ' · Place of supply ' + inv.placeOfSupply : '')],
      ['Invoice total', fmtMoney(inv.total, inv.currency)],
      ['Approved adjustments total', fmtMoney(inv.effectiveTotal, inv.currency)],
      ['Paid', fmtMoney(inv.paidAmount, inv.currency)],
      ['Balance', '<strong>' + esc(fmtMoney(inv.balance, inv.currency)) + '</strong>', true]
    ]));
    html += '</div>';

    var itemRows = items.map(function (it) {
      return [
        esc(it.description || '—') + '<div class="text-[10px] text-slate-500">' + esc(prettyLabel(it.itemType || '')) + (it.hsnSac ? ' · HSN/SAC ' + esc(it.hsnSac) : '') + '</div>',
        esc(it.quantity || 0) + (it.unit ? ' ' + esc(it.unit) : ''),
        esc(fmtMoney(it.rate, inv.currency)),
        esc((it.discountPct || 0) + '% (' + fmtMoney(it.discountAmount, inv.currency) + ')'),
        esc((it.taxRate || 0) + '% (' + fmtMoney(it.taxAmount, inv.currency) + ')'),
        esc(fmtMoney(it.lineTotal, inv.currency))
      ];
    });
    html += card('Line items', tableHtml(['Description', 'Qty', 'Rate', 'Discount', 'Tax', 'Line total'], itemRows, { empty: 'No line items.' }));

    var payRows = payments.map(function (p) {
      var voided = String(p.status || '') === 'voided';
      return [
        esc(fmtDate(p.paidAt)), esc(fmtMoney(p.amount, inv.currency)), esc(prettyLabel(p.method || '')),
        esc(p.reference || '—'), statusBadge(p.status || 'recorded') + (voided && p.voidReason ? '<div class="text-[10px] text-red-600">' + esc(p.voidReason) + '</div>' : ''),
        esc(p.notes || ''),
        (!voided && canApprove) ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="invVoidPayment" data-inv="' + esc(inv.id) + '" data-id="' + esc(p.id) + '" data-amount="' + esc(p.amount) + '">Void</button>' : ''
      ];
    });
    html += card('Payments (' + payments.length + ')', tableHtml(['Paid at', 'Amount', 'Method', 'Reference', 'Status', 'Notes', ''], payRows, { empty: 'No payments recorded yet.' }));

    var adjRows = adjustments.map(function (a) {
      var st = String(a.status || 'pending');
      var acts = '';
      if (canApprove && st === 'pending') {
        acts = '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-success oxy-btn-sm" data-ent-action="invAdjDecision" data-inv="' + esc(inv.id) + '" data-id="' + esc(a.id) + '" data-decision="approve">Approve</button>' +
          '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="invAdjDecision" data-inv="' + esc(inv.id) + '" data-id="' + esc(a.id) + '" data-decision="reject">Reject</button></div>';
      }
      if (st === 'approved' && a.adjustmentType === 'credit_note' && canPrint) {
        acts = '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="invCreditNotePdf" data-inv="' + esc(inv.id) + '" data-id="' + esc(a.id) + '">Credit note PDF</button>';
      }
      return [
        esc(fmtDate(a.createdAt)), esc(prettyLabel(a.adjustmentType || '')) + (a.adjustmentNo ? '<div class="text-[10px] text-slate-500 font-mono">' + esc(a.adjustmentNo) + '</div>' : ''), esc(fmtMoney(a.amount, inv.currency)),
        esc(a.reason || '—'), statusBadge(st), acts
      ];
    });
    html += card('Credit / Debit Notes & Adjustments (' + adjustments.length + ')', tableHtml(['Created', 'Type', 'Amount', 'Reason', 'Status', ''], adjRows, { empty: 'No adjustments recorded. Issued invoice values are never edited directly.' }));
    return html;
  }

  ACTIONS.invCreditNotePdf = function (ds) {
    if (!ds.inv || !ds.id) return;
    return entDownload('/enterprise/invoices/' + encodeURIComponent(ds.inv) + '/credit-notes/' + encodeURIComponent(ds.id) + '/pdf', 'credit_note.pdf')
      .then(function (name) { notify('Downloaded ' + name); });
  };

  ACTIONS.invPdf = function (ds) {
    if (!ds.id) return;
    return entDownload('/enterprise/invoices/' + encodeURIComponent(ds.id) + '/pdf', 'invoice.pdf')
      .then(function (name) { notify('Downloaded ' + name); });
  };

  ACTIONS.invEmail = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Email Customer Invoice',
      html: '<div class="oxy-form-grid">' + field('Recipient email', inputHtml('email', ds.email || '', { type: 'email', placeholder: 'Leave blank to use invoice email' }), true) + '</div>',
      submitText: 'Send invoice',
      onSubmit: function (vals) {
        return entApi('/enterprise/invoices/' + encodeURIComponent(ds.id) + '/email', {
          method: 'POST', body: { email: (vals.email || '').trim() || undefined }
        }).then(function (res) {
          notify((res && res.message) || 'Invoice emailed.');
          return loadSection('invoices');
        });
      }
    });
  };

  ACTIONS.invPayment = function (ds) {
    if (!ds.id) return;
    var cur = ds.currency || 'INR';
    entOpenModal({
      title: 'Record Invoice Payment',
      subtitle: 'Outstanding balance: ' + fmtMoney(ds.balance, cur),
      html: '<div class="oxy-form-grid">' +
        field('Amount *', inputHtml('amount', ds.balance || '', { type: 'number', min: 0.01, step: '0.01', required: true })) +
        field('Method', selectHtml('method', ['cash', 'upi', 'card', 'bank_transfer', 'cheque', 'other'], 'cash')) +
        field('Reference', inputHtml('reference', '')) +
        field('Paid at', inputHtml('paidAt', new Date().toISOString().slice(0, 16), { type: 'datetime-local' })) +
        field('Notes', textareaHtml('notes', '', { rows: 2 }), true) +
        '</div>',
      submitText: 'Record payment',
      onSubmit: function (vals) {
        var amount = n(vals.amount, 0);
        if (amount <= 0) throw new Error('Payment amount must be greater than zero.');
        return entApi('/enterprise/invoices/' + encodeURIComponent(ds.id) + '/payments', {
          method: 'POST',
          body: { amount: amount, method: vals.method || 'cash', reference: vals.reference || '', paidAt: vals.paidAt || undefined, notes: vals.notes || '' }
        }).then(function () { notify('Payment recorded.'); return loadSection('invoices'); });
      }
    });
  };

  ACTIONS.invVoidPayment = function (ds) {
    if (!ds.inv || !ds.id) return;
    entOpenModal({
      title: 'Void Invoice Payment',
      subtitle: 'Voiding reverses ' + fmtMoney(ds.amount, 'INR') + ' from the invoice paid total. The payment entry is retained for audit.',
      html: '<div class="oxy-form-grid">' + field('Reason *', textareaHtml('reason', '', { rows: 3 }), true) + '</div>',
      submitText: 'Void payment',
      onSubmit: function (vals) {
        if (!vals.reason || vals.reason.trim().length < 3) throw new Error('A reason is required.');
        return entApi('/enterprise/invoices/' + encodeURIComponent(ds.inv) + '/payments/' + encodeURIComponent(ds.id) + '/void', {
          method: 'POST', body: { reason: vals.reason.trim() }
        }).then(function () { notify('Payment voided.'); return loadSection('invoices'); });
      }
    });
  };

  ACTIONS.invAdjust = function (ds) {
    if (!ds.id) return;
    var canApprove = ds.canApprove === '1';
    entOpenModal({
      title: 'Add Credit / Debit Note or Write-off',
      subtitle: 'Adjustments are recorded separately against the issued invoice and only affect the effective total once approved by an authorised approver.',
      html: '<div class="oxy-form-grid">' +
        field('Adjustment type', selectHtml('adjustmentType', [
          { value: 'credit_note', label: 'Credit note (reduces total)' },
          { value: 'debit_note', label: 'Debit note (increases total)' },
          { value: 'write_off', label: 'Write-off (reduces total)' }
        ], 'credit_note')) +
        field('Amount *', inputHtml('amount', '', { type: 'number', min: 0.01, step: '0.01', required: true })) +
        field('Reason *', textareaHtml('reason', '', { rows: 3 }), true) +
        (canApprove ? '<div class="flex items-end">' + checkboxHtml('approve', true, 'Approve immediately (approver authority)') + '</div>' : '') +
        '</div>',
      submitText: 'Record adjustment',
      onSubmit: function (vals) {
        var amount = n(vals.amount, 0);
        if (amount <= 0) throw new Error('Amount must be greater than zero.');
        if (!vals.reason || vals.reason.trim().length < 3) throw new Error('A reason is required.');
        return entApi('/enterprise/invoices/' + encodeURIComponent(ds.id) + '/adjustments', {
          method: 'POST',
          body: { adjustmentType: vals.adjustmentType || 'credit_note', amount: amount, reason: vals.reason.trim(), approve: canApprove && !!vals.approve }
        }).then(function () {
          notify(canApprove && vals.approve ? 'Adjustment recorded and approved.' : 'Adjustment recorded pending approval.');
          return loadSection('invoices');
        });
      }
    });
  };

  ACTIONS.invAdjDecision = function (ds) {
    if (!ds.inv || !ds.id || !ds.decision) return;
    var decision = ds.decision === 'reject' ? 'reject' : 'approve';
    return confirmAction(decision === 'approve' ? 'Approve this adjustment and update the effective invoice total?' : 'Reject this adjustment request?').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/invoices/' + encodeURIComponent(ds.inv) + '/adjustments/' + encodeURIComponent(ds.id) + '/' + decision, {
        method: 'POST', body: decision === 'reject' ? { reason: 'Rejected by approver' } : {}
      }).then(function () { notify('Adjustment ' + decision + 'd.'); return loadSection('invoices'); });
    });
  };

  ACTIONS.invCancel = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Cancel Customer Invoice ' + (ds.no || ''),
      subtitle: 'Cancellation requires approval authority and preserves the invoice record and number for audit. This cannot be undone.',
      html: '<div class="oxy-form-grid">' + field('Cancellation reason *', textareaHtml('reason', '', { rows: 3 }), true) + '</div>',
      submitText: 'Cancel invoice',
      onSubmit: function (vals) {
        if (!vals.reason || vals.reason.trim().length < 3) throw new Error('A cancellation reason is required.');
        return entApi('/enterprise/invoices/' + encodeURIComponent(ds.id) + '/cancel', { method: 'POST', body: { reason: vals.reason.trim() } })
          .then(function () { notify('Invoice cancelled.'); return loadSection('invoices'); });
      }
    });
  };

  /* =====================================================================
   * 11. Geolocation Administration & Personal Geo Status
   * ===================================================================== */
  function geoCan(action) {
    if (isRootUserJs() || isAdminUserJs()) return true;
    if (hasModulePerm('geolocation', action || 'view')) return true;
    if (normRole() === 'global_manager') return true;
    return false;
  }

  async function renderGeoAdmin() {
    var me = await entApi('/enterprise/geo/me');
    var restricted = !!me.restricted;
    var assignments = me.assignments || [];
    var consent = me.consent || null;
    var override = me.activeOverride || null;

    var html = pageHeader('Geolocation Access Control',
      'Designated salespersons may sign in and perform sensitive sales operations only within the configured 2 km maximum radius of an authorised location. Browser/device geolocation with explicit consent is required — IP address alone is never sufficient.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh"><span class="material-symbols-outlined text-sm">refresh</span> Refresh</button>');

    var statusTone = restricted ? (override ? 'amber' : 'emerald') : 'slate';
    var personalHtml = detailList([
      ['Geofence restriction', restricted ? badge('Applies to your account', statusTone) : badge('Not restricted', 'slate'), true],
      ['Active consent', consent ? (fmtDate(consent.grantedAt) + ' · v' + esc(consent.version || '')) : 'Not recorded'],
      ['Active temporary override', override ? (esc(prettyLabel(override.scope || '')) + ' until ' + fmtDate(override.expiresAt)) : 'None']
    ]);
    if (assignments.length) {
      personalHtml += tableHtml(['Location', 'Branch', 'Max radius', 'Login enforcement', 'Sales-op enforcement'], assignments.map(function (a) {
        return [esc(a.locationName || a.locationId), esc(a.branchId || 'HQ'), esc(a.maxRadiusMeters || 2000) + ' m', a.enforceLogin ? 'Yes' : 'No', a.enforceSalesOps ? 'Yes' : 'No'];
      }));
    }
    if (restricted && !consent) {
      personalHtml += '<div class="oxy-inline-msg is-warning mt-3">Location processing consent is required before geofenced login or sales actions can proceed.</div>' +
        '<div class="mt-2"><button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="geoGrantConsent">Record my location consent</button></div>';
    }
    html += card('My geolocation status', personalHtml);

    var canView = geoCan('view');
    if (!canView) {
      html += '<div class="oxy-state">Your role does not include geolocation administration. You can view your own geofence status here; contact an administrator for changes.</div>';
      return html;
    }

    var results = await Promise.all([
      entApi('/enterprise/geo/locations'),
      entApi('/enterprise/geo/assignments'),
      entApi('/enterprise/geo/overrides'),
      entApi('/enterprise/geo/validation-log'),
      entApi('/enterprise/geo/consents'),
      entApi('/enterprise/geo/exception-requests?status=all').catch(function () { return { requests: [] }; })
    ]);
    var locations = results[0].locations || [];
    var geoAssignments = results[1].assignments || [];
    var overrides = results[2].overrides || [];
    var logs = results[3].log || [];
    var consents = results[4].consents || [];
    var excRequests = results[5].requests || [];
    ENT.cache.geo = { locations: locations, assignments: geoAssignments, overrides: overrides };

    // Authorized locations
    var locRows = locations.map(function (l) {
      return [
        '<div class="font-semibold">' + esc(l.name || '—') + '</div><div class="text-[10px] text-slate-500">' + esc(l.address || '') + '</div>',
        esc(l.branchId || '—'),
        '<span class="font-mono text-[11px]">' + esc(Number(l.latitude).toFixed(6)) + ', ' + esc(Number(l.longitude).toFixed(6)) + '</span>',
        esc(l.radiusMeters || 2000) + ' m',
        statusBadge(l.status || 'active'),
        '<div class="oxy-row-actions">' +
          (geoCan('edit') ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="geoLocEdit" data-id="' + esc(l.id) + '">Edit</button>' : '') +
          (geoCan('delete') && String(l.status || '') === 'active' ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="geoLocDelete" data-id="' + esc(l.id) + '" data-name="' + esc(l.name || '') + '">Deactivate</button>' : '') +
        '</div>'
      ];
    });
    html += card('Authorised locations (' + locations.length + ')',
      tableHtml(['Location', 'Branch', 'Coordinates', 'Radius', 'Status', ''], locRows, { empty: 'No authorised locations configured yet.' }),
      geoCan('create') ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="geoLocNew"><span class="material-symbols-outlined text-sm">add</span> New Location</button>' : '');

    // Assignments
    var asgRows = geoAssignments.map(function (a) {
      return [
        '<div class="font-semibold">' + esc(a.userName || a.userId || '—') + '</div><div class="text-[10px] text-slate-500">' + esc(a.userRole || '') + '</div>',
        esc(a.locationName || a.locationId || '—') + '<div class="text-[10px] text-slate-500">' + (a.latitude ? Number(a.latitude).toFixed(5) + ', ' + Number(a.longitude).toFixed(5) : '') + '</div>',
        esc(a.branchId || '—'),
        esc(a.maxRadiusMeters || 2000) + ' m',
        (a.enforceLogin ? 'Login' : '') + (a.enforceLogin && a.enforceSalesOps ? ' · ' : '') + (a.enforceSalesOps ? 'Sales ops' : ''),
        statusBadge(a.status || 'active'),
        '<div class="oxy-row-actions">' +
          (geoCan('edit') || geoCan('manage') ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="geoAssignEdit" data-id="' + esc(a.id) + '">Edit</button>' : '') +
          ((geoCan('manage') || geoCan('delete') || geoCan('edit')) && String(a.status || '') === 'active' ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="geoAssignRevoke" data-id="' + esc(a.id) + '" data-name="' + esc(a.userName || a.userId || '') + '">Revoke</button>' : '') +
        '</div>'
      ];
    });
    html += card('Salesperson geo assignments (' + geoAssignments.length + ')',
      tableHtml(['User', 'Location', 'Branch', 'Max radius', 'Enforcement', 'Status', ''], asgRows, { empty: 'No geofence assignments. Non-sales roles are never restricted.' }),
      geoCan('create') || geoCan('manage') ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="geoAssignNew"><span class="material-symbols-outlined text-sm">add</span> Assign Restriction</button>' : '');

    // Exception requests raised from the sign-in page
    var canDecideExc = geoCan('override') || geoCan('manage') || geoCan('approve');
    var myId = String(currentUser().id || '');
    var excRows = excRequests.map(function (r) {
      var pending = String(r.status || '') === 'pending';
      var own = myId !== '' && String(r.userId) === myId;
      return [
        esc(fmtDate(r.requestedAt)),
        '<div class="font-semibold">' + esc(r.userName || r.username || r.userId || '—') + '</div>',
        esc(r.distanceMeters !== null && r.distanceMeters !== undefined ? Math.round(n(r.distanceMeters, 0)) + ' m' : '—'),
        esc(r.reason || ''),
        statusBadge(r.status || 'pending') + (r.overrideExpiresAt ? '<div class="text-[10px] text-slate-500">until ' + esc(fmtDate(r.overrideExpiresAt)) + '</div>' : '') +
          (r.decisionNote ? '<div class="text-[10px] text-slate-500">' + esc(r.decisionNote) + '</div>' : ''),
        pending && canDecideExc && !own ? '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="geoExcApprove" data-id="' + esc(r.id) + '" data-name="' + esc(r.userName || r.username || '') + '">Approve</button>' +
          '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="geoExcReject" data-id="' + esc(r.id) + '" data-name="' + esc(r.userName || r.username || '') + '">Reject</button>' +
          '</div>' : ''
      ];
    });
    var excPending = excRequests.filter(function (r) { return String(r.status || '') === 'pending'; }).length;
    html += card('Sign-in exception requests (' + excPending + ' pending)',
      tableHtml(['Requested', 'User', 'Distance', 'Reason', 'Status', ''], excRows, { empty: 'No exception requests. Salespeople refused at sign-in can request one from the login page.' }));

    // Overrides
    var ovrRows = overrides.map(function (o) {
      var active = String(o.status || '') === 'active' && (!o.expiresAt || new Date(o.expiresAt).getTime() > Date.now());
      return [
        esc(o.userName || o.userId || '—'),
        esc(prettyLabel(o.scope || '')),
        esc(o.reason || ''),
        esc(fmtDate(o.expiresAt)),
        esc(o.grantedByName || o.grantedBy || '—'),
        statusBadge(active ? 'active' : (o.status || 'expired')),
        active && (geoCan('override') || geoCan('manage')) ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="geoOverrideRevoke" data-id="' + esc(o.id) + '" data-name="' + esc(o.userName || o.userId || '') + '">Revoke</button>' : ''
      ];
    });
    html += card('Temporary override exceptions (' + overrides.length + ')',
      tableHtml(['User', 'Scope', 'Reason', 'Expires', 'Granted by', 'Status', ''], ovrRows, { empty: 'No temporary geo overrides recorded.' }),
      geoCan('override') || geoCan('manage') ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="geoOverrideNew">Grant Temporary Override</button>' : '');

    // Validation log
    var logRows = logs.slice(0, 200).map(function (v) {
      return [
        esc(fmtDate(v.createdAt)),
        esc(v.userName || v.userId || '—'),
        esc(prettyLabel(v.purpose || '')),
        statusBadge(v.result || ''),
        esc(v.distanceMeters !== null && v.distanceMeters !== undefined ? Math.round(n(v.distanceMeters, 0)) + ' m' : '—'),
        esc(v.accuracyMeters !== null && v.accuracyMeters !== undefined ? Math.round(n(v.accuracyMeters, 0)) + ' m' : '—'),
        esc(prettyLabel(v.method || '') + ' / ' + (v.confidence || '')),
        esc(v.reason || ''),
        esc(v.ipAddress || '')
      ];
    });
    html += card('Geo validation audit log (' + logs.length + ' shown of most recent 500)',
      tableHtml(['When', 'User', 'Purpose', 'Result', 'Distance', 'Accuracy', 'Method / confidence', 'Reason', 'IP'], logRows, { empty: 'No geo validation events recorded yet.' }));

    // Consent register
    var consRows = consents.slice(0, 200).map(function (c) {
      return [
        esc(fmtDate(c.grantedAt)),
        esc(c.userName || c.userId || '—'),
        esc(c.consentVersion || ''),
        esc(c.purpose || ''),
        esc(c.revokedAt ? fmtDate(c.revokedAt) : '—'),
        esc(c.ipAddress || '')
      ];
    });
    html += card('Employee location consent register (' + consents.length + ')',
      tableHtml(['Granted', 'User', 'Version', 'Purpose', 'Revoked', 'IP'], consRows, { empty: 'No location consents recorded yet.' }));
    return html;
  }

  ACTIONS.geoGrantConsent = function () {
    return entApi('/enterprise/geo/consent', {
      method: 'POST',
      body: { version: '2026-12', purpose: 'Geofenced salesperson login and sales operations' }
    }).then(function () {
      notify('Location processing consent recorded.');
      return loadSection('geo');
    });
  };

  ACTIONS.geoLocNew = function () {
    entOpenModal({
      title: 'New Authorised Location',
      subtitle: 'Radius must be between 50 and 2000 metres (the maximum permitted salesperson geofence is 2 km).',
      html: '<div class="oxy-form-grid">' +
        field('Location name *', inputHtml('name', '', { required: true, placeholder: 'e.g. OxyFit Koramangala' })) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
        field('Latitude *', inputHtml('latitude', '', { type: 'number', step: '0.000001', min: '-90', max: '90', required: true, placeholder: '12.935192' })) +
        field('Longitude *', inputHtml('longitude', '', { type: 'number', step: '0.000001', min: '-180', max: '180', required: true, placeholder: '77.624480' })) +
        field('Radius (metres)', inputHtml('radiusMeters', '2000', { type: 'number', min: 50, max: 2000, step: 1 })) +
        field('Address', inputHtml('address', ''), true) +
        '</div>',
      submitText: 'Create location',
      onSubmit: function (vals) {
        if (!vals.name || !vals.name.trim()) throw new Error('Location name is required.');
        var lat = n(vals.latitude, NaN), lon = n(vals.longitude, NaN);
        if (!isFinite(lat) || !isFinite(lon)) throw new Error('Valid latitude and longitude are required.');
        var radius = Math.round(n(vals.radiusMeters, 2000));
        if (radius < 50 || radius > 2000) throw new Error('Radius must be between 50 and 2000 metres.');
        return entApi('/enterprise/geo/locations', {
          method: 'POST',
          body: { name: vals.name.trim(), branchId: vals.branchId || undefined, latitude: lat, longitude: lon, radiusMeters: radius, address: (vals.address || '').trim() }
        }).then(function () { notify('Location created.'); return loadSection('geo'); });
      }
    });
  };

  ACTIONS.geoLocEdit = function (ds) {
    if (!ds.id) return;
    var loc = ((ENT.cache.geo && ENT.cache.geo.locations) || []).filter(function (l) { return String(l.id) === String(ds.id); })[0];
    if (!loc) { notify('Location not found in cache. Refresh and try again.', 'error'); return; }
    entOpenModal({
      title: 'Edit Authorised Location',
      html: '<div class="oxy-form-grid">' +
        field('Location name *', inputHtml('name', loc.name || '', { required: true })) +
        field('Latitude *', inputHtml('latitude', loc.latitude, { type: 'number', step: '0.000001', min: '-90', max: '90', required: true })) +
        field('Longitude *', inputHtml('longitude', loc.longitude, { type: 'number', step: '0.000001', min: '-180', max: '180', required: true })) +
        field('Radius (metres)', inputHtml('radiusMeters', loc.radiusMeters || 2000, { type: 'number', min: 50, max: 2000, step: 1 })) +
        field('Status', selectHtml('status', [{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }], loc.status || 'active')) +
        field('Address', inputHtml('address', loc.address || ''), true) +
        '</div>',
      submitText: 'Save location',
      onSubmit: function (vals) {
        if (!vals.name || !vals.name.trim()) throw new Error('Location name is required.');
        var radius = Math.round(n(vals.radiusMeters, 2000));
        if (radius < 50 || radius > 2000) throw new Error('Radius must be between 50 and 2000 metres.');
        return entApi('/enterprise/geo/locations/' + encodeURIComponent(ds.id), {
          method: 'PUT',
          body: {
            name: vals.name.trim(), latitude: n(vals.latitude, 0), longitude: n(vals.longitude, 0),
            radiusMeters: radius, status: vals.status || 'active', address: (vals.address || '').trim()
          }
        }).then(function () { notify('Location updated.'); return loadSection('geo'); });
      }
    });
  };

  ACTIONS.geoLocDelete = function (ds) {
    if (!ds.id) return;
    return confirmAction('Deactivate location "' + (ds.name || '') + '"? Active geo assignments for this location will also be revoked.').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/geo/locations/' + encodeURIComponent(ds.id), { method: 'DELETE' })
        .then(function () { notify('Location deactivated.'); return loadSection('geo'); });
    });
  };

  ACTIONS.geoAssignNew = function () {
    var locs = (ENT.cache.geo && ENT.cache.geo.locations) || [];
    var activeLocs = locs.filter(function (l) { return String(l.status || 'active') === 'active'; });
    if (!activeLocs.length) { notify('Create an authorised location first.', 'error'); return; }
    entOpenModal({
      title: 'Assign Geofence Restriction',
      subtitle: 'Apply only to designated salespersons/staff. Members and platform ROOT accounts can never be geo-restricted; non-sales roles remain unaffected.',
      html: '<div class="oxy-form-grid">' +
        field('User *', selectHtml('userId', userOptions('', { placeholder: 'Select staff/sales user…' }), '', { required: true })) +
        field('Authorised location *', selectHtml('locationId', activeLocs.map(function (l) { return { value: l.id, label: l.name + ' (' + l.branchId + ')' }; }), '', { required: true })) +
        field('Branch', selectHtml('branchId', branchOptions(activeBranchFilter() || 'HQ', { all: false }), activeBranchFilter() || 'HQ')) +
        field('Maximum radius (metres)', inputHtml('maxRadiusMeters', '2000', { type: 'number', min: 50, max: 2000, step: 1 })) +
        '<div class="flex items-end">' + checkboxHtml('enforceLogin', true, 'Enforce at login') + '</div>' +
        '<div class="flex items-end">' + checkboxHtml('enforceSalesOps', true, 'Enforce on sensitive sales operations') + '</div>' +
        '</div>',
      submitText: 'Assign restriction',
      onSubmit: function (vals) {
        if (!vals.userId || !vals.locationId) throw new Error('User and location are required.');
        var maxR = Math.round(n(vals.maxRadiusMeters, 2000));
        if (maxR < 50 || maxR > 2000) throw new Error('Maximum radius must be between 50 and 2000 metres.');
        return entApi('/enterprise/geo/assignments', {
          method: 'POST',
          body: {
            userId: vals.userId, locationId: vals.locationId, branchId: vals.branchId || undefined,
            maxRadiusMeters: maxR, enforceLogin: !!vals.enforceLogin, enforceSalesOps: !!vals.enforceSalesOps
          }
        }).then(function () { notify('Geo restriction assigned.'); return loadSection('geo'); });
      }
    });
  };

  ACTIONS.geoAssignEdit = function (ds) {
    if (!ds.id) return;
    var a = ((ENT.cache.geo && ENT.cache.geo.assignments) || []).filter(function (x) { return String(x.id) === String(ds.id); })[0];
    if (!a) { notify('Assignment not found. Refresh and try again.', 'error'); return; }
    entOpenModal({
      title: 'Edit Geo Assignment — ' + (a.userName || a.userId || ''),
      html: '<div class="oxy-form-grid">' +
        field('Maximum radius (metres)', inputHtml('maxRadiusMeters', a.maxRadiusMeters || 2000, { type: 'number', min: 50, max: 2000, step: 1 })) +
        field('Status', selectHtml('status', [{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }], a.status || 'active')) +
        '<div class="flex items-end">' + checkboxHtml('enforceLogin', !!Number(a.enforceLogin), 'Enforce at login') + '</div>' +
        '<div class="flex items-end">' + checkboxHtml('enforceSalesOps', !!Number(a.enforceSalesOps), 'Enforce on sensitive sales operations') + '</div>' +
        '</div>',
      submitText: 'Save assignment',
      onSubmit: function (vals) {
        var maxR = Math.round(n(vals.maxRadiusMeters, 2000));
        if (maxR < 50 || maxR > 2000) throw new Error('Maximum radius must be between 50 and 2000 metres.');
        return entApi('/enterprise/geo/assignments/' + encodeURIComponent(ds.id), {
          method: 'PATCH',
          body: { maxRadiusMeters: maxR, status: vals.status || 'active', enforceLogin: !!vals.enforceLogin, enforceSalesOps: !!vals.enforceSalesOps }
        }).then(function () { notify('Geo assignment updated.'); return loadSection('geo'); });
      }
    });
  };

  ACTIONS.geoAssignRevoke = function (ds) {
    if (!ds.id) return;
    return confirmAction('Revoke the geofence restriction for ' + (ds.name || 'this user') + '? They will no longer be geo-restricted.').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/geo/assignments/' + encodeURIComponent(ds.id), { method: 'DELETE' })
        .then(function () { notify('Geo assignment revoked.'); return loadSection('geo'); });
    });
  };

  ACTIONS.geoOverrideNew = function () {
    entOpenModal({
      title: 'Grant Temporary Geo Override',
      subtitle: 'Overrides are time-boxed (maximum 7 days), reason-documented and fully audited. Expired or revoked overrides are rejected automatically.',
      html: '<div class="oxy-form-grid">' +
        field('User *', selectHtml('userId', userOptions('', { placeholder: 'Select restricted user…' }), '', { required: true })) +
        field('Scope', selectHtml('scope', [
          { value: 'login_and_sales', label: 'Login and sales operations' },
          { value: 'login', label: 'Login only' },
          { value: 'sales_operation', label: 'Sales operations only' }
        ], 'login_and_sales')) +
        field('Expires at *', inputHtml('expiresAt', fmtDateTimeLocal(new Date(Date.now() + 86400000)), { type: 'datetime-local', required: true })) +
        field('Reason * (min 5 chars)', textareaHtml('reason', '', { rows: 3 }), true) +
        '</div>',
      submitText: 'Grant override',
      onSubmit: function (vals) {
        if (!vals.userId) throw new Error('Select a user.');
        if (!vals.expiresAt) throw new Error('Expiry date/time is required.');
        if (!vals.reason || vals.reason.trim().length < 5) throw new Error('A reason of at least 5 characters is required.');
        var exp = new Date(vals.expiresAt);
        if (isNaN(exp.getTime()) || exp.getTime() <= Date.now()) throw new Error('Expiry must be a future date/time.');
        if (exp.getTime() > Date.now() + 7 * 86400000) throw new Error('Temporary overrides may not exceed 7 days.');
        return entApi('/enterprise/geo/overrides', {
          method: 'POST',
          body: { userId: vals.userId, reason: vals.reason.trim(), expiresAt: exp.toISOString(), scope: vals.scope || 'login_and_sales' }
        }).then(function () { notify('Temporary geo override granted.'); return loadSection('geo'); });
      }
    });
  };

  ACTIONS.geoExcApprove = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Approve sign-in exception — ' + (ds.name || ''),
      subtitle: 'Creates a time-limited login override (1 to 72 hours). The decision is recorded in the audit log.',
      html: '<div class="oxy-form-grid">' +
        field('Duration (hours) *', inputHtml('hours', '8', { type: 'number', min: 1, max: 72, step: 1, required: true })) +
        field('Note', textareaHtml('note', '', { rows: 2 }), true) +
        '</div>',
      submitText: 'Approve',
      onSubmit: function (vals) {
        var hours = Math.round(n(vals.hours, 0));
        if (hours < 1 || hours > 72) throw new Error('Choose 1 to 72 hours.');
        return entApi('/enterprise/geo/exception-requests/' + encodeURIComponent(ds.id) + '/approve', { method: 'POST', body: { hours: hours, note: (vals.note || '').trim() } })
          .then(function () { notify('Exception approved.'); return loadSection('geo'); });
      }
    });
  };

  ACTIONS.geoExcReject = function (ds) {
    if (!ds.id) return;
    entOpenModal({
      title: 'Reject sign-in exception — ' + (ds.name || ''),
      html: '<div class="oxy-form-grid">' + field('Reason *', textareaHtml('note', '', { rows: 2 }), true) + '</div>',
      submitText: 'Reject',
      onSubmit: function (vals) {
        if (!vals.note || vals.note.trim().length < 3) throw new Error('Give a short reason.');
        return entApi('/enterprise/geo/exception-requests/' + encodeURIComponent(ds.id) + '/reject', { method: 'POST', body: { note: vals.note.trim() } })
          .then(function () { notify('Exception rejected.'); return loadSection('geo'); });
      }
    });
  };

  ACTIONS.geoOverrideRevoke = function (ds) {
    if (!ds.id) return;
    return confirmAction('Revoke the temporary geo override for ' + (ds.name || 'this user') + '?').then(function (ok) {
      if (!ok) return;
      return entApi('/enterprise/geo/overrides/' + encodeURIComponent(ds.id) + '/revoke', { method: 'POST', body: {} })
        .then(function () { notify('Override revoked.'); return loadSection('geo'); });
    });
  };

  /* =====================================================================
   * 12. Enterprise Audit Explorer
   * ===================================================================== */
  function auditCan(action) {
    if (isRootUserJs() || isAdminUserJs()) return true;
    if (hasModulePerm('enterprise_audit', action || 'view')) return true;
    if (hasModulePerm('audit_logs', action || 'view')) return true;
    return false;
  }

  var LOG_VIEWS = [
    { value: 'audit', label: 'Audit trail' },
    { value: 'auth_login', label: 'Sign-in & sessions' },
    { value: 'security_access', label: 'Security & access' },
    { value: 'user_activity', label: 'User activity' },
    { value: 'financial_transactions', label: 'Financial transactions' },
    { value: 'config_changes', label: 'Configuration changes' },
    { value: 'email_logs', label: 'Email delivery' },
    { value: 'whatsapp_logs', label: 'WhatsApp delivery' },
    { value: 'notification_logs', label: 'Notifications' },
    { value: 'background_jobs', label: 'Background jobs' },
    { value: 'system_events', label: 'System events' }
  ];
  var AUDIT_ROWS = [];
  var SYSLOG_ROWS = [];

  function logViewTabs(active) {
    return '<div class="oxy-row-actions flex-wrap mb-3" role="tablist">' + LOG_VIEWS.map(function (v) {
      return '<button type="button" role="tab" aria-selected="' + (v.value === active) + '" class="oxy-btn oxy-btn-sm ' + (v.value === active ? 'oxy-btn-primary' : 'oxy-btn-secondary') + '" data-ent-action="logView" data-view="' + v.value + '">' + esc(v.label) + '</button>';
    }).join('') + '</div>';
  }

  function utcStamp(iso) {
    if (!iso) return '';
    var d = new Date(iso);
    return isNaN(d) ? String(iso) : d.toISOString().replace('T', ' ').slice(0, 19) + ' UTC';
  }

  async function renderSystemLogView(view) {
    var f = getFilter('syslog', { q: '', status: 'all', dateFrom: '', dateTo: '' });
    var res = await entApi('/api/system-logs' + qs({ tab: view, q: f.q, status: f.status, dateFrom: f.dateFrom, dateTo: f.dateTo, branch: activeBranchFilter() || 'all' }));
    SYSLOG_ROWS = res.logs || [];
    var label = (LOG_VIEWS.filter(function (v) { return v.value === view; })[0] || {}).label || 'Logs';
    var html = pageHeader('Logs & Activity', isRootUserJs() ? 'Platform view: events across organisations you administer.' : 'Events within your organisation. Timestamps are shown in UTC.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh"><span class="material-symbols-outlined text-sm">refresh</span> Refresh</button>');
    html += logViewTabs(view);
    html += card('Filters', '<form data-ent-form="syslogFilter" class="oxy-form-grid">' +
      field('Search', inputHtml('q', f.q, { placeholder: 'Summary, user, recipient or reference' })) +
      field('Status', selectHtml('status', [{ value: 'all', label: 'All' }, { value: 'success', label: 'Success' }, { value: 'failed', label: 'Failed' }, { value: 'pending', label: 'Pending' }], f.status)) +
      field('From date', inputHtml('dateFrom', f.dateFrom, { type: 'date' })) +
      field('To date', inputHtml('dateTo', f.dateTo, { type: 'date' })) +
      '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply filters</button></div></form>');
    var rows = SYSLOG_ROWS.map(function (l, i) {
      return [
        '<span class="font-mono text-[11px] whitespace-nowrap">' + esc(l.timestamp || '') + '</span>',
        '<div>' + esc(l.actorName || l.actorUsername || l.actor || 'system') + '</div><div class="text-[10px] text-slate-500">' + esc(l.actorRole || '') + (l.branchId ? ' · ' + esc(l.branchId) : '') + '</div>',
        '<span class="font-mono text-[11px]">' + esc(l.category || '') + '</span>',
        esc(l.summary || '') + (l.entityId ? '<div class="text-[10px] text-slate-500">' + esc(l.entityType || 'record') + ' · ' + esc(shortId(l.entityId)) + '</div>' : ''),
        statusBadge(String(l.status || 'success').toLowerCase()),
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="syslogDetail" data-idx="' + i + '">Details</button>'
      ];
    });
    html += card(label + ' (' + SYSLOG_ROWS.length + ')', tableHtml(['Time', 'Actor', 'Category', 'Summary', 'Status', ''], rows, { empty: 'No entries match the selected filters.' }));
    return html;
  }

  async function renderAudit() {
    var view = getFilter('logView', { view: 'audit' }).view || 'audit';
    if (view !== 'audit') return renderSystemLogView(view);
    var f = getFilter('audit', {
      q: '', module: '', action: '', status: '', role: '', user: '', ip: '',
      dateFrom: '', dateTo: '', page: 1, limit: 100
    });
    var res = await entApi('/api/audit-logs' + qs({
      q: f.q, module: f.module, action: f.action, status: f.status, role: f.role,
      user: f.user, ip: f.ip, dateFrom: f.dateFrom, dateTo: f.dateTo,
      branch: activeBranchFilter() || 'all', page: f.page || 1, limit: f.limit || 100
    }));
    var logs = res.auditLogs || [];
    AUDIT_ROWS = logs;
    var total = n(res.total, logs.length);
    var page = n(res.page, f.page || 1);
    var limit = n(res.limit, f.limit || 100);
    var modules = res.modules || [];
    var totalPages = Math.max(1, Math.ceil(total / Math.max(1, limit)));
    var canExport = auditCan('export');
    var canConfigure = auditCan('configure');

    var policy = null;
    try { var pr = await entApi('/api/audit-logs/retention'); policy = pr.policy || null; } catch (e) {}

    var html = pageHeader('Logs & Activity',
      'One place for every log. The audit trail is tamper-resistant and UTC-timestamped: sign-ins, access, CRM, PT, invoices, payroll, approvals, role and permission changes, exports and overrides. Ordinary users cannot modify or delete entries.',
      (canExport ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="auditExport" data-format="csv">Export CSV</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="auditExport" data-format="json">Export JSON</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="auditExport" data-format="xlsx">Export XLSX</button>' : '') +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh"><span class="material-symbols-outlined text-sm">refresh</span> Refresh</button>');
    html += logViewTabs('audit');

    html += card('Search & filters', '<form data-ent-form="auditFilter" class="oxy-form-grid">' +
      field('Search', inputHtml('q', f.q, { placeholder: 'Summary, action, entity, user, IP, request ID' })) +
      field('Module', selectHtml('module', [{ value: '', label: 'All modules' }].concat(modules.map(function (m) { return { value: m, label: m }; })), f.module)) +
      field('Action', inputHtml('action', f.action, { placeholder: 'e.g. login_success' })) +
      field('Status', selectHtml('status', [{ value: '', label: 'All' }, { value: 'success', label: 'Success' }, { value: 'failure', label: 'Failure' }, { value: 'denied', label: 'Denied' }, { value: 'blocked', label: 'Blocked' }], f.status)) +
      field('Role', inputHtml('role', f.role, { placeholder: 'e.g. branch_manager' })) +
      field('User', inputHtml('user', f.user, { placeholder: 'Name, username or user ID' })) +
      field('IP address', inputHtml('ip', f.ip)) +
      field('From date', inputHtml('dateFrom', f.dateFrom, { type: 'date' })) +
      field('To date', inputHtml('dateTo', f.dateTo, { type: 'date' })) +
      field('Page size', selectHtml('limit', ['50', '100', '200', '500'].map(function (x) { return { value: x, label: x + ' rows' }; }), String(f.limit || 100))) +
      '<div class="flex items-end gap-2"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply filters</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="auditReset">Reset</button></div></form>');

    var rows = logs.map(function (r, i) {
      return [
        '<span class="font-mono text-[11px] whitespace-nowrap">' + esc(utcStamp(r.createdAt)) + '</span><div class="text-[10px] text-slate-400">' + esc(fmtDate(r.createdAt)) + ' local</div>',
        '<span class="font-semibold">' + esc(r.module || '') + '</span>',
        '<span class="font-mono text-[11px]">' + esc(r.action || '') + '</span>',
        '<div>' + esc(r.actorName || r.actorUsername || 'system') + '</div><div class="text-[10px] text-slate-500">' + esc(r.actorUsername || '') + ' · ' + esc(r.actorRole || '') + '</div>',
        esc(r.summary || ''),
        '<div class="text-[10px] text-slate-500">' + esc(r.entityType || '') + (r.entityId ? ' · ' + esc(shortId(r.entityId)) : '') + '</div>',
        '<span class="font-mono text-[11px]">' + esc(r.ipAddress || '—') + '</span>' + (r.authMethod ? '<div class="text-[10px] text-slate-500">' + esc(prettyLabel(r.authMethod)) + '</div>' : '') + (r.gpsVerified ? ' ' + badge('GPS verified', 'green') : '') + (r.ipLocation ? '<div class="text-[10px] text-slate-500">' + esc(r.ipLocation) + '</div>' : ''),
        statusBadge(r.status || 'success') + (r.branchId ? '<div class="text-[10px] text-slate-500">' + esc(r.branchId) + '</div>' : ''),
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="auditDetail" data-idx="' + i + '">Details</button>'
      ];
    });
    html += card('Audit events (' + logs.length + ' of ' + total + ' · page ' + page + ' / ' + totalPages + ')',
      tableHtml(['Timestamp (UTC)', 'Module', 'Action', 'Actor', 'Summary', 'Entity', 'IP / method / GPS', 'Outcome', ''], rows, { empty: 'No audit events match the selected filters.' }),
      '<div class="oxy-row-actions">' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm"' + (page <= 1 ? ' disabled' : '') + ' data-ent-action="auditPage" data-page="' + (page - 1) + '">Previous</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm"' + (page >= totalPages ? ' disabled' : '') + ' data-ent-action="auditPage" data-page="' + (page + 1) + '">Next</button>' +
      '</div>');

    if (policy) {
      html += card('Retention & immutability policy', '<form data-ent-form="auditRetention" class="oxy-form-grid">' +
        field('Retention period (days, 30–3650)', inputHtml('retentionDays', policy.retentionDays || 365, { type: 'number', min: 30, max: 3650, disabled: !canConfigure })) +
        '<div class="flex items-end">' + checkboxHtml('immutable', policy.immutable !== 0, 'Immutable audit log (pruning blocked)', '1') + '</div>' +
        '<div class="flex items-end">' + checkboxHtml('pruneNow', false, 'Prune entries older than retention when immutability is disabled (requires Administrator)', '1') + '</div>' +
        (canConfigure ? '<div class="flex items-end"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save retention policy</button></div>' : '<div class="text-[11px] text-slate-500" style="grid-column:1/-1">You have view-only access to audit retention policy.</div>') +
        '</form><div class="text-[11px] text-slate-500 mt-2">Audit rows are written by the server with UTC timestamps and secret redaction. ' +
        (policy.updatedAt ? 'Last updated ' + esc(fmtDate(policy.updatedAt)) + '.' : 'Using the default 365-day immutable policy.') + '</div>');
    }
    return html;
  }

  function parseJsonSafe(v) {
    if (!v) return null;
    if (typeof v === 'object') return v;
    try { return JSON.parse(v); } catch (e) { return null; }
  }

  function changeTableHtml(before, after) {
    var keys = {};
    Object.keys(before || {}).forEach(function (k) { keys[k] = 1; });
    Object.keys(after || {}).forEach(function (k) { keys[k] = 1; });
    var show = function (v) { return v === undefined || v === null || v === '' ? '—' : (typeof v === 'object' ? JSON.stringify(v) : String(v)); };
    var rows = Object.keys(keys).map(function (k) {
      var b = (before || {})[k], a = (after || {})[k];
      var changed = JSON.stringify(b) !== JSON.stringify(a);
      return ['<span class="font-mono text-[11px]">' + esc(k) + '</span>', esc(show(b)), (changed ? '<strong>' : '') + esc(show(a)) + (changed ? '</strong>' : '')];
    });
    return tableHtml(['Field', 'Before', 'After'], rows, { empty: 'No field changes were recorded for this event.' });
  }

  ACTIONS.logView = function (ds) {
    ENT.filters.logView = { view: ds.view || 'audit' };
    return loadSection('audit');
  };

  FORMS.syslogFilter = function (form) {
    var v = formValues(form);
    ENT.filters.syslog = { q: (v.q || '').trim(), status: v.status || 'all', dateFrom: v.dateFrom || '', dateTo: v.dateTo || '' };
    return loadSection('audit');
  };

  ACTIONS.auditDetail = function (ds) {
    var r = AUDIT_ROWS[parseInt(ds.idx, 10)];
    if (!r) return;
    var details = parseJsonSafe(r.detailsJson) || {};
    var before = parseJsonSafe(r.beforeJson) || details.before || null;
    var after = parseJsonSafe(r.afterJson) || details.after || null;
    entOpenModal({
      title: (r.module || '') + ' · ' + (r.action || ''), wide: true, hideSubmit: true, cancelText: 'Close',
      html: detailList([
        ['When (UTC)', utcStamp(r.createdAt)], ['Actor', (r.actorName || r.actorUsername || 'system') + (r.actorRole ? ' (' + r.actorRole + ')' : '')],
        ['Action', r.action || ''], ['Result', prettyLabel(r.status || 'success')], ['Organisation', r.institutionId || ''], ['Branch', r.branchId || '—'],
        ['Target', (r.entityType || '') + (r.entityId ? ' ' + r.entityId : '')], ['Request reference', r.requestId || '—'],
        ['IP address', r.ipAddress || '—'], ['Device', [r.browser, r.os, r.deviceClass].filter(Boolean).join(' · ') || '—'], ['Summary', r.summary || '']
      ]) + '<h4 class="oxy-card-title mt-3">Changes</h4>' + (before || after ? changeTableHtml(before, after) : emptyHtml('This event did not record before and after values.'))
    });
  };

  ACTIONS.syslogDetail = function (ds) {
    var l = SYSLOG_ROWS[parseInt(ds.idx, 10)];
    if (!l) return;
    var details = parseJsonSafe(l.details);
    entOpenModal({
      title: l.category || 'Log entry', wide: true, hideSubmit: true, cancelText: 'Close',
      html: detailList([
        ['When', (l.timestamp || '') + (l.timezone ? ' (' + l.timezone + ')' : '')], ['Actor', (l.actorName || l.actorUsername || l.actor || 'system') + (l.actorRole ? ' (' + l.actorRole + ')' : '')],
        ['Organisation', l.institutionId || ''], ['Branch', l.branchId || '—'], ['Status', prettyLabel(l.status || 'success')], ['IP address', l.ipAddress || '—'], ['Summary', l.summary || '']
      ]) + (details ? '<h4 class="oxy-card-title mt-3">Details</h4><pre class="oxy-pre text-[11px] whitespace-pre-wrap break-all">' + esc(JSON.stringify(details, null, 2)) + '</pre>' : '')
    });
  };

  FORMS.auditFilter = function (form) {
    var v = formValues(form);
    ENT.filters.audit = {
      q: (v.q || '').trim(), module: v.module || '', action: (v.action || '').trim(), status: v.status || '',
      role: (v.role || '').trim(), user: (v.user || '').trim(), ip: (v.ip || '').trim(),
      dateFrom: v.dateFrom || '', dateTo: v.dateTo || '', page: 1, limit: parseInt(v.limit, 10) || 100
    };
    return loadSection('audit');
  };

  ACTIONS.auditReset = function () {
    ENT.filters.audit = { q: '', module: '', action: '', status: '', role: '', user: '', ip: '', dateFrom: '', dateTo: '', page: 1, limit: 100 };
    return loadSection('audit');
  };

  ACTIONS.auditPage = function (ds) {
    var p = parseInt(ds.page, 10);
    if (!isFinite(p) || p < 1) return;
    var f = getFilter('audit', { q: '', module: '', action: '', status: '', role: '', user: '', ip: '', dateFrom: '', dateTo: '', page: 1, limit: 100 });
    f.page = p;
    return loadSection('audit');
  };

  ACTIONS.auditExport = function (ds) {
    var f = getFilter('audit', { q: '', module: '', action: '', status: '', role: '', user: '', ip: '', dateFrom: '', dateTo: '', page: 1, limit: 100 });
    var fmt = ds.format || 'csv';
    return entDownload('/api/audit-logs/export' + qs({
      format: fmt, q: f.q, module: f.module, action: f.action, status: f.status, role: f.role,
      user: f.user, ip: f.ip, dateFrom: f.dateFrom, dateTo: f.dateTo, branch: activeBranchFilter() || 'all'
    }), 'oxyfit_audit_logs.' + fmt).then(function (name) { notify('Exported ' + name); });
  };

  FORMS.auditRetention = function (form) {
    var v = formValues(form);
    var days = Math.round(n(v.retentionDays, 365));
    if (days < 30 || days > 3650) throw new Error('Retention must be between 30 and 3650 days.');
    return entApi('/api/audit-logs/retention', {
      method: 'PUT',
      body: { retentionDays: days, immutable: !!v.immutable, pruneNow: !!v.pruneNow }
    }).then(function (res) {
      notify('Audit retention policy saved.' + (res && res.pruned ? ' Pruned ' + res.pruned + ' old row(s).' : ''));
      return loadSection('audit');
    });
  };

  /* =====================================================================
   * 13. Custom Roles & RBAC
   * ===================================================================== */
  function rbacCanManage() {
    return isRootUserJs() || isAdminUserJs() || hasModulePerm('custom_roles', 'manage') || hasModulePerm('rbac', 'manage') || hasModulePerm('custom_roles', 'create');
  }

  function permissionGroupsFromMatrix(globalMatrix) {
    try {
      if (typeof RBAC_PERMISSION_GROUPS !== 'undefined' && Array.isArray(RBAC_PERMISSION_GROUPS) && RBAC_PERMISSION_GROUPS.length) {
        return RBAC_PERMISSION_GROUPS;
      }
    } catch (e) {}
    var groups = [];
    var roleNames = Object.keys(globalMatrix || {});
    var modMap = {};
    roleNames.forEach(function (r) {
      var mods = globalMatrix[r] || {};
      Object.keys(mods).forEach(function (mod) {
        if (!modMap[mod]) modMap[mod] = {};
        var acts = Array.isArray(mods[mod]) ? mods[mod] : [];
        acts.forEach(function (a) { if (a && a !== '*') modMap[mod][a] = true; });
      });
    });
    Object.keys(modMap).sort().forEach(function (mod) {
      var items = Object.keys(modMap[mod]).sort().map(function (act) {
        return { mod: mod, act: act, label: prettyLabel(act) + ' ' + prettyLabel(mod) };
      });
      groups.push({ group: prettyLabel(mod), icon: 'key', items: items });
    });
    return groups;
  }

  function customRoleHasPerm(role, mod, act) {
    if (!role || !role.permissions) return false;
    var acts = role.permissions[mod];
    if (!Array.isArray(acts)) return false;
    return acts.indexOf('*') !== -1 || acts.indexOf(act) !== -1;
  }

  function permsGridHtml(groups, role) {
    var html = '';
    groups.forEach(function (grp) {
      html += '<div class="oxy-perm-group"><div class="oxy-perm-group-title"><span class="material-symbols-outlined text-sm">' + esc(grp.icon || 'key') + '</span> ' + esc(grp.group || '') + '</div><div class="flex flex-wrap gap-2">';
      (grp.items || []).forEach(function (it) {
        var name = 'perm__' + it.mod + '__' + it.act;
        var checked = customRoleHasPerm(role, it.mod, it.act);
        html += '<label class="oxy-perm-check"><input type="checkbox" name="' + esc(name) + '" value="1"' + (checked ? ' checked' : '') + '> <span>' + esc(it.label || (it.act + ' ' + it.mod)) + '</span></label>';
      });
      html += '</div></div>';
    });
    return html;
  }

  function collectPermissionChecks(vals) {
    var perms = {};
    Object.keys(vals || {}).forEach(function (k) {
      if (k.indexOf('perm__') !== 0 || !vals[k]) return;
      var parts = k.split('__');
      if (parts.length < 3) return;
      var mod = parts[1];
      var act = parts.slice(2).join('__');
      if (!mod || !act) return;
      if (!perms[mod]) perms[mod] = [];
      if (perms[mod].indexOf(act) === -1) perms[mod].push(act);
    });
    return perms;
  }

  async function renderCustomRoles() {
    var res = await entApi('/api/rbac-policy');
    var customRoles = res.customRoles || [];
    var roleLabels = res.roleLabels || {};
    var users = res.userOverrides || [];
    var matrix = res.effectiveMatrix || {};
    var globalM = res.globalMatrix || {};
    var editableRoles = res.editableRoles || Object.keys(roleLabels);
    var canManage = rbacCanManage();
    var canAssign = canManage || hasModulePerm('custom_roles', 'assign') || hasModulePerm('rbac', 'assign');

    var html = pageHeader('Custom Roles & RBAC',
      'Six canonical roles (Administrator, Global Manager, Branch Manager, Staff, Member, Front Desk) plus tenant-scoped custom roles with defined module permissions, branch/tenant scope and data visibility. Permissions are clamped to the base role ceiling server-side — no silent elevation.',
      (canManage ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="rbNew"><span class="material-symbols-outlined text-sm">add</span> New Custom Role</button>' : '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh">Refresh</button>'));

    // Active custom roles
    var crRows = customRoles.map(function (cr) {
      var permCount = 0;
      Object.keys(cr.permissions || {}).forEach(function (m) { permCount += (cr.permissions[m] || []).length; });
      var scope = Array.isArray(cr.branchScope) && cr.branchScope.length ? cr.branchScope.join(', ') : 'Not restricted';
      return [
        '<div class="font-semibold">' + esc(cr.label || '') + '</div><div class="font-mono text-[10px] text-slate-500">' + esc(cr.roleKey || '') + '</div>',
        esc(roleLabels[cr.baseRole] || cr.baseRole || '—'),
        esc(permCount) + ' grants<div class="text-[10px] text-slate-500">' + esc(Object.keys(cr.permissions || {}).length) + ' modules</div>',
        esc(prettyLabel(cr.tenantScope || 'tenant')) + ' / ' + esc(prettyLabel(cr.dataVisibility || 'assigned')),
        esc(scope),
        statusBadge(cr.status || 'active') + '<div class="text-[10px] text-slate-500">v' + esc(cr.version || 1) + '</div>',
        '<div class="oxy-row-actions flex-wrap">' +
          (canManage ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="rbEdit" data-key="' + esc(cr.roleKey) + '">Edit</button>' : '') +
          (canManage ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="rbDuplicate" data-key="' + esc(cr.roleKey) + '">Duplicate</button>' : '') +
          (canManage ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="rbToggleStatus" data-key="' + esc(cr.roleKey) + '" data-status="' + (cr.status === 'active' ? 'inactive' : 'active') + '">' + (cr.status === 'active' ? 'Deactivate' : 'Activate') + '</button>' : '') +
          (canManage ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="rbDeactivate" data-key="' + esc(cr.roleKey) + '" data-label="' + esc(cr.label || '') + '">Remove</button>' : '') +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="rbHistory" data-key="' + esc(cr.roleKey) + '">History</button>' +
        '</div>'
      ];
    });
    html += card('Active custom roles (' + customRoles.length + ')',
      tableHtml(['Role', 'Base role', 'Permissions', 'Scope', 'Branch scope', 'Status', 'Actions'], crRows, { empty: 'No active custom roles configured. Use New Custom Role to create one.' }));

    // Role-to-user assignment
    var userRows = users.filter(function (u) { return String(u.role || '').toLowerCase() !== 'root'; }).map(function (u) {
      var roleKey = String(u.role || '');
      var isCustom = roleKey.indexOf('custom_') === 0;
      return [
        '<div class="font-semibold">' + esc(u.name || u.username || '') + '</div><div class="text-[10px] text-slate-500">' + esc(u.username || '') + ' · ' + esc(u.email || '') + '</div>',
        esc(u.branchId || '—'),
        '<span class="font-mono text-[11px]">' + esc(roleKey) + '</span><div class="text-[10px] text-slate-500">' + esc(roleLabels[roleKey] || (isCustom ? 'Custom role' : roleKey)) + '</div>',
        isCustom ? badge('Custom assignment', 'purple') : badge('Standard role', 'slate'),
        (canAssign ? '<div class="oxy-row-actions">' +
          '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="rbAssignPrompt" data-user="' + esc(u.id) + '" data-name="' + esc(u.name || u.username || '') + '" data-role="' + esc(roleKey) + '">Change role</button>' +
          (isCustom ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="rbRemovePrompt" data-user="' + esc(u.id) + '" data-name="' + esc(u.name || u.username || '') + '" data-role="' + esc(roleKey) + '">Remove custom role</button>' : '') +
        '</div>' : '')
      ];
    });
    html += card('User role assignments (' + userRows.length + ')',
      tableHtml(['User', 'Branch', 'Current role', 'Type', 'Actions'], userRows, { empty: 'No assignable users found.' }) +
      '<div class="text-[11px] text-slate-500 mt-2">Activating/deactivating a custom role or removing an assignment keeps existing data and logs the change in role history and the audit trail.</div>');

    // Effective role/permission matrix (read-only overview)
    var modulesUnion = {};
    editableRoles.forEach(function (rk) {
      Object.keys(matrix[rk] || {}).forEach(function (m) { modulesUnion[m] = true; });
    });
    var modList = Object.keys(modulesUnion).sort();
    if (modList.length) {
      var mtxRows = editableRoles.map(function (rk) {
        var rolePerms = matrix[rk] || {};
        var grants = 0;
        var cells = modList.map(function (mod) {
          var acts = Array.isArray(rolePerms[mod]) ? rolePerms[mod] : [];
          if (acts.length) grants += acts.length;
          return acts.length ? '<span class="text-[10px] font-mono" title="' + esc(acts.join(', ')) + '">' + esc(acts.length === 1 && acts[0] === '*' ? 'ALL' : acts.join(', ')) + '</span>' : '<span class="text-slate-300">—</span>';
        });
        return ['<div class="font-semibold">' + esc(roleLabels[rk] || rk) + '</div><div class="font-mono text-[10px] text-slate-500">' + esc(grants) + ' grants</div>'].concat(cells);
      });
      html += card('Effective permission matrix (' + modList.length + ' modules)',
        '<div class="oxy-table-scroll">' + tableHtml(['Role'].concat(modList), mtxRows) + '</div>' +
        '<div class="text-[11px] text-slate-500 mt-2">Showing effective permissions after tenant policy and base-role ceiling clamping. Standard role policy editing is available in the existing RBAC Policy screen; custom roles are managed above.</div>');
    }
    return html;
  }

  function customRoleModal(role, mode) {
    var isEdit = mode === 'edit' && role;
    entApi('/api/rbac-policy').then(function (res) {
      var groups = permissionGroupsFromMatrix(res.globalMatrix || {});
      var labels = res.roleLabels || {};
      var baseRoles = ['admin', 'global_manager', 'branch_manager', 'staff', 'front_desk', 'member'].filter(function (r) {
        if (isRootUserJs()) return true;
        if (!isAdminUserJs()) return ['admin', 'global_manager'].indexOf(r) === -1;
        return r !== 'admin' || true;
      });
      var baseOpts = baseRoles.map(function (r) { return { value: r, label: labels[r] || prettyLabel(r) }; });
      var selectedBase = (role && role.baseRole) || 'staff';
      var effective = role || { permissions: {}, branchScope: ['*'], tenantScope: 'tenant', dataVisibility: 'assigned', status: 'active' };
      var branchScopeVal = Array.isArray(effective.branchScope) ? effective.branchScope.join(', ') : '';
      if (!branchScopeVal) branchScopeVal = '';
      var html = (isEdit ? '<input type="hidden" name="roleKey" value="' + esc(role.roleKey) + '">' : '') +
        '<div class="oxy-form-grid">' +
        (isEdit ? '' : field('Role key (optional)', inputHtml('roleKey', '', { placeholder: 'auto-generated from label as custom_*' }))) +
        field('Role label *', inputHtml('label', role ? role.label || '' : '', { required: true })) +
        field('Base role (permission ceiling) *', selectHtml('baseRole', baseOpts, selectedBase)) +
        field('Status', selectHtml('status', [{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }], (role && role.status) || 'active')) +
        field('Tenant / branch scope', selectHtml('tenantScope', [{ value: 'tenant', label: 'Tenant' }, { value: 'branch', label: 'Branch' }], (role && role.tenantScope) || 'tenant')) +
        field('Data visibility', selectHtml('dataVisibility', [
          { value: 'assigned', label: 'Assigned records only' }, { value: 'team', label: 'Team' },
          { value: 'branch', label: 'Branch' }, { value: 'all', label: 'All tenant records' }
        ], (role && role.dataVisibility) || 'assigned')) +
        field('Branch scope (codes, comma separated; * = all branches)', inputHtml('branchScope', branchScopeVal, { placeholder: 'e.g. HQ, BRANCH-2 or *' }), true) +
        field('Description', textareaHtml('description', role ? role.description || '' : '', { rows: 2 }), true) +
        '</div>' +
        '<div class="mt-3"><div class="text-[11px] font-bold text-slate-600 mb-1">Module permissions (clamped to base role ceiling)' +
        (role && role.version ? ' · current version v' + esc(role.version) : '') + '</div>' +
        '<div class="oxy-perm-grid">' + permsGridHtml(groups, effective) + '</div></div>';
      entOpenModal({
        title: isEdit ? 'Edit Custom Role — ' + (role.label || role.roleKey) : 'New Custom Role',
        subtitle: 'Permissions outside the base role ceiling are rejected or clamped by the server. Changes are versioned, audited and recorded in role history.',
        wide: true,
        html: html,
        submitText: isEdit ? 'Save role' : 'Create role',
        onSubmit: function (vals) {
          if (!vals.label || !vals.label.trim()) throw new Error('Role label is required.');
          var perms = collectPermissionChecks(vals);
          if (!Object.keys(perms).length) throw new Error('Select at least one permission.');
          var scopeRaw = String(vals.branchScope || '').trim();
          var branchScope = scopeRaw === '' ? [] : scopeRaw.split(',').map(function (s) { return s.trim(); }).filter(Boolean);
          var body = {
            action: 'save',
            label: vals.label.trim(),
            description: (vals.description || '').trim(),
            baseRole: vals.baseRole || 'staff',
            permissions: perms,
            branchScope: branchScope,
            tenantScope: vals.tenantScope || 'tenant',
            dataVisibility: vals.dataVisibility || 'assigned',
            status: vals.status || 'active'
          };
          if (isEdit) body.roleKey = role.roleKey;
          else if (vals.roleKey && vals.roleKey.trim()) body.roleKey = vals.roleKey.trim();
          return entApi('/api/rbac-policy/custom-role', {
            method: isEdit ? 'PUT' : 'POST',
            body: body
          }).then(function (r) {
            notify((r && r.message) || (isEdit ? 'Custom role updated.' : 'Custom role created.'));
            return loadSection('custom-roles');
          });
        }
      });
    }).catch(function (err) { notify((err && err.message) || 'Could not load RBAC policy.', 'error'); });
  }

  ACTIONS.rbNew = function () { customRoleModal(null, 'create'); };

  ACTIONS.rbEdit = function (ds) {
    if (!ds.key) return;
    entApi('/api/rbac-policy').then(function (res) {
      var role = (res.customRoles || []).filter(function (r) { return String(r.roleKey) === String(ds.key); })[0];
      if (!role) throw new Error('Custom role not found.');
      customRoleModal(role, 'edit');
    }).catch(function (err) { notify((err && err.message) || 'Could not load custom role.', 'error'); });
  };

  ACTIONS.rbDuplicate = function (ds) {
    if (!ds.key) return;
    entApi('/api/rbac-policy').then(function (res) {
      var role = (res.customRoles || []).filter(function (r) { return String(r.roleKey) === String(ds.key); })[0];
      if (!role) throw new Error('Custom role not found.');
      entOpenModal({
        title: 'Duplicate Custom Role — ' + (role.label || role.roleKey),
        subtitle: 'Creates a new custom role using the same base role, permissions and scope. You can rename it after duplication.',
        html: '<div class="oxy-form-grid">' +
          field('New role label *', inputHtml('label', (role.label || 'Role') + ' Copy', { required: true })) +
          field('New role key (optional)', inputHtml('roleKey', '', { placeholder: 'auto-generated as custom_*' })) +
          field('Status', selectHtml('status', [{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }], 'active')) +
          '</div>',
        submitText: 'Duplicate role',
        onSubmit: function (vals) {
          if (!vals.label || !vals.label.trim()) throw new Error('New role label is required.');
          return entApi('/api/rbac-policy/custom-role', {
            method: 'POST',
            body: {
              action: 'duplicate', sourceRoleKey: role.roleKey, label: vals.label.trim(),
              roleKey: (vals.roleKey || '').trim() || undefined, status: vals.status || 'active'
            }
          }).then(function (r) { notify((r && r.message) || 'Custom role duplicated.'); return loadSection('custom-roles'); });
        }
      });
    }).catch(function (err) { notify((err && err.message) || 'Could not load custom role.', 'error'); });
  };

  ACTIONS.rbToggleStatus = function (ds) {
    if (!ds.key || !ds.status) return;
    var status = ds.status === 'active' ? 'active' : 'inactive';
    return entApi('/api/rbac-policy/custom-role', {
      method: 'POST', body: { action: status, roleKey: ds.key }
    }).then(function (r) {
      notify((r && r.message) || ('Role ' + status + '.'));
      return loadSection('custom-roles');
    });
  };

  ACTIONS.rbDeactivate = function (ds) {
    if (!ds.key) return;
    return confirmAction('Deactivate custom role "' + (ds.label || ds.key) + '"? Existing users assigned to this role remain visible for review and are not silently elevated; reassign them explicitly.').then(function (ok) {
      if (!ok) return;
      return entApi('/api/rbac-policy/custom-role', { method: 'DELETE', body: { roleKey: ds.key } }).then(function (r) {
        notify((r && r.message) || 'Custom role deactivated.');
        return loadSection('custom-roles');
      });
    });
  };

  ACTIONS.rbHistory = function (ds) {
    if (!ds.key) return;
    entApi('/api/rbac-policy/custom-role/history' + qs({ roleKey: ds.key })).then(function (res) {
      var rows = (res.history || []).map(function (h) {
        return [
          esc(fmtDate(h.createdAt)), esc(prettyLabel(h.action || '')),
          esc(h.changedByName || h.changedBy || '—'),
          esc(h.note || ''),
          '<span class="text-[10px] font-mono">' + esc((h.after && h.after.version) ? 'v' + h.after.version : '') + '</span>'
        ];
      });
      entOpenModal({
        title: 'Role Change History — ' + ds.key,
        wide: true,
        hideSubmit: true,
        html: tableHtml(['When', 'Action', 'Changed by', 'Note', 'Version'], rows, { empty: 'No history recorded for this role.' })
      });
    }).catch(function (err) { notify((err && err.message) || 'Could not load role history.', 'error'); });
  };

  ACTIONS.rbAssignPrompt = function (ds) {
    if (!ds.user) return;
    entApi('/api/rbac-policy').then(function (res) {
      var customs = res.customRoles || [];
      if (!customs.length) { notify('Create an active custom role first.', 'error'); return; }
      var opts = customs.map(function (c) { return { value: c.roleKey, label: c.label + ' (' + c.roleKey + ') — base ' + c.baseRole }; });
      entOpenModal({
        title: 'Assign Custom Role — ' + (ds.name || ''),
        subtitle: 'Assignment changes the user role and applies the custom role branch scope where defined. The change is recorded in user role history and audit logs.',
        html: '<div class="oxy-form-grid">' +
          field('Current role', inputHtml('currentRole', ds.role || '', { disabled: true })) +
          field('Assign custom role *', selectHtml('roleKey', [{ value: '', label: 'Select active custom role…' }].concat(opts), '', { required: true })) +
          field('Reason', inputHtml('reason', '', { placeholder: 'Optional but recommended' }), true) +
          '</div>',
        submitText: 'Assign role',
        onSubmit: function (vals) {
          if (!vals.roleKey) throw new Error('Select a custom role.');
          return entApi('/api/rbac-policy/custom-role/assign', {
            method: 'POST',
            body: { userId: ds.user, roleKey: vals.roleKey, action: 'assign', reason: (vals.reason || '').trim() || 'Assigned via enterprise console' }
          }).then(function (r) { notify((r && r.message) || 'User role updated.'); return loadSection('custom-roles'); });
        }
      });
    }).catch(function (err) { notify((err && err.message) || 'Could not load roles.', 'error'); });
  };

  ACTIONS.rbRemovePrompt = function (ds) {
    if (!ds.user) return;
    entOpenModal({
      title: 'Remove Custom Role — ' + (ds.name || ''),
      subtitle: 'The user will be moved to the selected standard fallback role. Custom role history and audit logs are preserved.',
      html: '<div class="oxy-form-grid">' +
        field('Current role', inputHtml('currentRole', ds.role || '', { disabled: true })) +
        field('Fallback standard role *', selectHtml('fallbackRole', [
          { value: 'staff', label: 'Staff' }, { value: 'front_desk', label: 'Front Desk' },
          { value: 'branch_manager', label: 'Branch Manager' }, { value: 'member', label: 'Member' }
        ], 'staff')) +
        field('Reason', inputHtml('reason', '', { placeholder: 'Optional' }), true) +
        '</div>',
      submitText: 'Remove custom role',
      onSubmit: function (vals) {
        return entApi('/api/rbac-policy/custom-role/assign', {
          method: 'POST',
          body: { userId: ds.user, action: 'remove', fallbackRole: vals.fallbackRole || 'staff', reason: (vals.reason || '').trim() || 'Custom role removed via enterprise console' }
        }).then(function (r) { notify((r && r.message) || 'Role removed.'); return loadSection('custom-roles'); });
      }
    });
  };

  /* =====================================================================
   * 14. Section registry, navigation & bootstrap
   * ===================================================================== */
  function canSeeCrm() {
    if (isMemberJs()) return false;
    if (isRootUserJs() || isAdminUserJs()) return true;
    if (['global_manager', 'branch_manager', 'front_desk'].indexOf(normRole()) !== -1) return true;
    return hasModulePerm('enquiries', 'view');
  }
  function canSeePtFinance() {
    if (isMemberJs()) return false;
    return isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager' || ptFinAllowed('view') || isManagerJs();
  }
  function canSeePtSettlements() {
    if (isMemberJs()) return false;
    return isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager' || ptSettleAllowed('view') || isManagerJs();
  }
  function canSeeInvoice() {
    if (isMemberJs()) return false;
    return isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager' || invoiceCan('view') || isManagerJs();
  }
  function canSeeCustomRoles() {
    if (isMemberJs()) return false;
    return isRootUserJs() || isAdminUserJs() || hasModulePerm('custom_roles', 'view') || hasModulePerm('rbac', 'view') || normRole() === 'global_manager';
  }
  function canSeeAudit() {
    if (isMemberJs()) return false;
    if (isRootUserJs() || isAdminUserJs()) return true;
    return auditCan('view');
  }
  function canSeeGeo() {
    return !isMemberJs();
  }
  function canSeePayrollManager() {
    if (isMemberJs()) return false;
    var server = serverAccess('payroll-manage');
    if (server !== null) return server;
    return isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager' || payrollCan('view');
  }

  function buildSections() {
    SECTIONS.length = 0;
    SECTIONS.push(
      { key: 'dashboard', label: 'Dashboard', icon: 'dashboard', group: 'Overview', render: renderDashboard },

      { key: 'crm-leads', label: 'Leads & Pipeline', icon: 'groups', group: 'CRM', allowed: canSeeCrm, render: renderCrmLeads },
      { key: 'crm-handovers', label: 'Ownership & Handovers', icon: 'swap_horiz', group: 'CRM', allowed: canSeeCrm, render: renderCrmHandovers },
      { key: 'crm-followups', label: 'Follow-ups & Calendar', icon: 'event_note', group: 'CRM', allowed: canSeeCrm, render: renderCrmFollowups },
      { key: 'crm-teams', label: 'Sales Teams', icon: 'diversity_3', group: 'CRM', allowed: canSeeCrm, render: renderCrmTeams },
      { key: 'crm-automation', label: 'Automation Rules', icon: 'bolt', group: 'CRM', allowed: function () { return canSeeCrm() && (isRootUserJs() || isAdminUserJs() || normRole() === 'global_manager' || entCan('crm_automation', 'view')); }, render: renderCrmAutomation },
      { key: 'crm-reports', label: 'CRM Reports', icon: 'bar_chart', group: 'CRM', allowed: canSeeCrm, render: renderCrmReports },
      { key: 'crm-setup', label: 'Custom Fields & Campaigns', icon: 'tune', group: 'CRM', allowed: canSeeCrm, render: renderCrmSetup },

      { key: 'pt-sessions', label: 'PT Confirmation Sessions', icon: 'fitness_center', group: 'Personal Training', render: renderPtSessions },
      { key: 'pt-leave', label: 'Trainer Leave', icon: 'event_busy', group: 'Personal Training', allowed: function () { return !isMemberJs(); }, render: renderPtLeave },
      { key: 'pt-disputes', label: 'PT Disputes', icon: 'gavel', group: 'Personal Training', allowed: function () { return !isMemberJs() && (isManagerJs() || hasModulePerm('pt', 'approve')); }, render: renderPtDisputes },
      { key: 'pt-settings', label: 'PT Workflow Settings', icon: 'rule', group: 'Personal Training', allowed: function () { return !isMemberJs() && (isManagerJs() || hasModulePerm('pt', 'configure') || hasModulePerm('pt', 'manage')); }, render: renderPtSettings },

      { key: 'pt-finance', label: 'PT Finance Overview', icon: 'monitoring', group: 'PT Finance', allowed: canSeePtFinance, render: renderPtFinanceSummary },
      { key: 'pt-invoices', label: 'PT Client Invoices', icon: 'receipt_long', group: 'PT Finance', allowed: function () { return isMemberJs() || canSeePtFinance(); }, render: renderPtInvoices },
      { key: 'pt-packages', label: 'PT Packages', icon: 'inventory_2', group: 'PT Finance', allowed: canSeePtFinance, render: renderPtPackages },
      { key: 'pt-rates', label: 'Trainer Rates', icon: 'price_change', group: 'PT Finance', allowed: canSeePtSettlements, render: renderPtRates },
      { key: 'pt-settlements', label: 'Trainer Settlements', icon: 'request_quote', group: 'PT Finance', allowed: canSeePtSettlements, render: renderPtSettlements },

      { key: 'payroll', label: 'Payroll', icon: 'payments', group: 'Payroll', allowed: function () { return !isMemberJs(); }, render: function () { return canSeePayrollManager() && (isManagerJs() || payrollCan('view')) && ENT.selected.periodId ? renderPayrollPeriods() : (canSeePayrollManager() ? renderPayrollPeriods() : renderPayrollMy()); } },
      { key: 'payroll-profiles', label: 'Payroll Profiles', icon: 'badge', group: 'Payroll', allowed: canSeePayrollManager, render: renderPayrollProfiles },
      { key: 'payroll-payslips', label: 'Payslips', icon: 'description', group: 'Payroll', allowed: function () { return !isMemberJs() && (canSeePayrollManager() || normRole() === 'staff' || normRole() === 'branch_manager' || normRole() === 'front_desk'); }, render: renderPayrollPayslips },

      { key: 'memberships', label: 'Memberships', icon: 'card_membership', group: 'Members', allowed: function () { return !isMemberJs() && entCan('students', 'view'); }, render: renderMemberships },
      { key: 'attendance-reports', label: 'Attendance Reports', icon: 'query_stats', group: 'Members', allowed: function () { return !isMemberJs() && entCan('attendance', 'view'); }, render: renderAttendanceReports },
      { key: 'invoices', label: 'Customer Invoices', icon: 'receipt', group: 'Finance', allowed: canSeeInvoice, render: renderInvoices },
      { key: 'gst-report', label: 'GST Report', icon: 'account_balance', group: 'Finance', allowed: function () { return !isMemberJs() && entCan('financials', 'view'); }, render: renderGstReport },

      { key: 'geo', label: 'Geolocation Access', icon: 'my_location', group: 'Access & Security', allowed: canSeeGeo, render: renderGeoAdmin },
      { key: 'custom-roles', label: 'Custom Roles & RBAC', icon: 'admin_panel_settings', group: 'Access & Security', allowed: canSeeCustomRoles, render: renderCustomRoles },
      { key: 'audit', label: 'Logs & Activity', icon: 'policy', group: 'Access & Security', allowed: canSeeAudit, render: renderAudit }
    );
    EXTRA_SECTIONS.forEach(function (s) {
      var idx = -1;
      if (s.after) SECTIONS.forEach(function (x, i) { if (x.key === s.after) idx = i; });
      if (s.before) SECTIONS.forEach(function (x, i) { if (x.key === s.before && idx < 0) idx = i - 1; });
      if (idx >= 0) SECTIONS.splice(idx + 1, 0, s); else SECTIONS.push(s);
    });
    return SECTIONS;
  }

  var EXTRA_SECTIONS = [];
  window.oxyfitEnterpriseApi = {
    registerSection: function (section) {
      EXTRA_SECTIONS = EXTRA_SECTIONS.filter(function (s) { return s.key !== section.key; });
      EXTRA_SECTIONS.push(section);
      if (ENT.booted) { buildSections(); renderNav(); }
    },
    actions: ACTIONS,
    forms: FORMS,
    state: ENT,
    api: entApi,
    download: entDownload,
    openModal: entOpenModal,
    closeModal: closeEntModal,
    loadSection: loadSection,
    refreshNav: function () { if (document.getElementById('oxy-ent-sidebar')) renderNav(); },
    open: function (key) {
      ENT.currentSection = key;
      if (typeof switchTab === 'function') switchTab('enterprise');
      else loadSection(key);
    },
    notify: notify,
    confirm: confirmAction,
    can: entCan,
    hasModulePerm: hasModulePerm,
    role: normRole,
    isRoot: isRootUserJs,
    isAdmin: isAdminUserJs,
    isMember: isMemberJs,
    isManager: isManagerJs,
    h: {
      esc: esc, n: n, fmtNumber: fmtNumber, fmtMoney: fmtMoney, fmtDate: fmtDate, fmtDateInput: fmtDateInput,
      prettyLabel: prettyLabel, shortId: shortId, qs: qs, activeBranchFilter: activeBranchFilter, getFilter: getFilter,
      pageHeader: pageHeader, card: card, metricGrid: metricGrid, tableHtml: tableHtml, field: field,
      inputHtml: inputHtml, selectHtml: selectHtml, textareaHtml: textareaHtml, checkboxHtml: checkboxHtml,
      badge: badge, statusBadge: statusBadge, emptyHtml: emptyHtml, errorHtml: errorHtml, loadingHtml: loadingHtml,
      formValues: formValues, branchOptions: branchOptions, userOptions: userOptions, detailList: detailList,
      timelineHtml: timelineHtml
    }
  };

  ACTIONS['pt-invoice-view'] = function (ds) {
    if (!ds || !ds.id) return;
    ENT.selected.ptInvoiceId = ds.id;
    return loadSection('pt-invoices');
  };

  function tryInitWorkspace() {
    if (!document.getElementById('app-wrapper')) return false;
    var role = rawRole();
    if (!role) return false;
    buildSections();
    if (!ensureEnterpriseView()) return false;
    injectSidebarLink();
    renderNav();
    try { if (typeof applyRolePermissions === 'function') applyRolePermissions(); } catch (e) {}
    try { if (typeof refreshMobileMoreSheet === 'function') refreshMobileMoreSheet(); } catch (e) {}
    ENT.booted = true;
    return true;
  }

  window.oxyfitInitEnterprise = function () {
    try {
      initLoginEnhancements();
      return tryInitWorkspace();
    } catch (e) {
      try { console.error('[Enterprise] init failed', e); } catch (e2) {}
      return false;
    }
  };

  function bootEnterprise() {
    try { initLoginEnhancements(); } catch (e) {}
    if (tryInitWorkspace()) return;
    // Wait for app.js to hydrate the authenticated shell (or for login to complete).
    var tries = 0;
    var timer = setInterval(function () {
      tries++;
      if (tryInitWorkspace()) {
        clearInterval(timer);
        return;
      }
      if (tries >= 40) clearInterval(timer);
    }, 500);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootEnterprise);
  } else {
    bootEnterprise();
  }
})();
