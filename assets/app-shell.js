/* OxyFit application shell: grouped sidebar, server-side global search, header context and role home dashboards.
 * Authorisation is enforced by the API (/api/search, /api/dashboard/home); this file only renders what the server returns
 * and links to screens the browser already allows for the signed-in role. */
(function () {
  'use strict';

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  function esc(v) {
    if (typeof escHtml === 'function') return escHtml(v);
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  function st() { return typeof appState !== 'undefined' ? appState : {}; }
  function role() { return st().userRole || ''; }
  function isRoot() { return typeof isSuperAdminRole === 'function' && isSuperAdminRole(role()); }
  function isAdmin() { return typeof isTenantAdminRole === 'function' && isTenantAdminRole(role()); }
  function isMember() { return typeof isMemberPortalRole === 'function' && isMemberPortalRole(role()); }
  function term(k, f) { return typeof tTerm === 'function' ? tTerm(k, f) : f; }
  function icon(name, cls) { return '<span class="material-symbols-outlined ' + (cls || '') + '" aria-hidden="true">' + esc(name) + '</span>'; }
  function userKey() { var u = st().currentUser || {}; return String(u.id || u.username || 'anon'); }
  function toast(msg, type) { if (typeof showToast === 'function') showToast(msg, type || 'info'); }

  async function api(path, signal) {
    var res = typeof apiFetch === 'function'
      ? await apiFetch(path, { signal: signal })
      : await fetch(path, { credentials: 'same-origin', signal: signal });
    var data = await res.json().catch(function () { return {}; });
    if (!res.ok || data.success === false) {
      var e = new Error(data.error || 'The request could not be completed.');
      e.status = res.status;
      throw e;
    }
    return data;
  }

  /* =====================================================================
   * Sidebar: fixed, always-expanded groups with icons
   * ===================================================================== */
  var GROUPS = {
    overview: ['Overview', 'space_dashboard'],
    members: [function () { return term('member_plural', 'Members') + ' & Membership'; }, 'groups'],
    classes: ['Classes & Attendance', 'event_available'],
    pt: ['Personal Training', 'fitness_center'],
    crm: ['CRM & Sales', 'handshake'],
    finance: ['Finance & Billing', 'account_balance_wallet'],
    gst: ['GST & Compliance', 'receipt_long'],
    comms: ['Communication', 'forum'],
    forms: ['Forms & Engagement', 'dynamic_form'],
    reports: ['Reports & Analytics', 'monitoring'],
    staff: ['Staff & Workforce', 'badge'],
    operations: ['Operations', 'inventory_2'],
    admin: ['Administration', 'admin_panel_settings'],
    support: ['Support', 'support_agent'],
    platform: ['Platform', 'dns'],
    other: ['More', 'apps'],
    m_home: ['My Membership', 'card_membership'],
    m_training: ['Training & Progress', 'exercise'],
    m_support: ['Help & Preferences', 'help']
  };
  var GROUP_ORDER = ['m_home', 'm_training', 'm_support', 'overview', 'members', 'classes', 'pt', 'crm', 'finance', 'gst', 'comms', 'forms', 'reports', 'staff', 'operations', 'admin', 'support', 'platform', 'other'];
  var TAB_GROUP = { dashboard: 'overview', 'admin-dashboard': 'overview', enquiries: 'crm', directory: 'members', 'belt-exam': 'members',
    attendance: 'classes', kiosk: 'classes', schedule: 'classes', 'staff-attendance': 'staff', financials: 'finance', expenses: 'finance',
    branches: 'admin', 'manager-users': 'staff', support: 'support', forms: 'forms', pt: 'pt', bmi: 'reports' };
  var ADMIN_GROUP = { branches: 'admin', branding: 'admin', oidc: 'platform', 'ecosystem-id': 'platform', rbac: 'admin', users: 'staff', approvals: 'members',
    smtp: 'comms', whatsapp: 'comms', templates: 'comms', notifications: 'comms', workflows: 'admin', plans: 'finance', pricing: 'finance',
    subscription: 'admin', payments: 'platform', tax: 'gst', referrals: 'crm', bank: 'finance', orders: 'finance', support: 'support',
    'bug-tracker': 'platform', alerts: 'platform', deployment: 'platform', exports: 'reports', logs: 'admin', 'demo-data': 'platform',
    security: 'platform', danger: 'platform' };
  var ENT_GROUP = { dashboard: 'reports', analytics: 'reports', memberships: 'members', 'attendance-reports': 'reports', invoices: 'finance',
    'gst-report': 'gst', coupons: 'finance', refunds: 'finance', reconciliation: 'finance', geo: 'staff', 'custom-roles': 'admin', audit: 'admin',
    consents: 'comms', inventory: 'operations', equipment: 'operations', 'export-centre': 'reports', 'my-forms': 'forms',
    'lead-code-format': 'platform', payroll: 'staff', 'payroll-profiles': 'staff', 'payroll-payslips': 'staff', 'my-communication': 'm_support' };
  var MEMBER_GROUP = { profile: 'm_home', fees: 'm_home', attendance: 'm_training', training: 'm_training', bmi: 'm_training', support: 'm_support' };
  var MEMBER_ENT_GROUP = { dashboard: 'm_home', memberships: 'm_home', invoices: 'm_home', 'my-forms': 'm_support', 'my-communication': 'm_support' };
  // Preferred order inside groups; anything not listed keeps its original order after these.
  var ITEM_ORDER = ['tab:dashboard', 'tab:admin-dashboard', 'member:profile', 'ent:dashboard', 'member:fees', 'tab:directory', 'ent:memberships',
    'admin:approvals', 'tab:belt-exam', 'tab:attendance', 'tab:kiosk', 'tab:schedule', 'member:attendance', 'member:training', 'tab:pt',
    'ent:pt-sessions', 'tab:enquiries', 'ent:crm-board', 'ent:crm-leads', 'ent:crm-followups', 'tab:financials', 'ent:invoices', 'admin:orders',
    'ent:reconciliation', 'ent:refunds', 'ent:coupons', 'admin:plans', 'ent:analytics', 'tab:bmi', 'ent:attendance-reports', 'tab:manager-users',
    'admin:users', 'tab:staff-attendance', 'ent:payroll', 'tab:branches', 'admin:branches', 'admin:rbac', 'ent:custom-roles', 'tab:support', 'admin:support'];
  var ENT_RELABEL = { dashboard: 'Workspace Insights' };

  function linkKey(a) {
    if (a.hasAttribute('data-ent-section')) return 'ent:' + a.getAttribute('data-ent-section');
    if (a.hasAttribute('data-admin-sec')) return 'admin:' + a.getAttribute('data-admin-sec');
    if (a.hasAttribute('data-member-sec')) return 'member:' + a.getAttribute('data-member-sec');
    return 'tab:' + a.getAttribute('data-tab');
  }

  function groupFor(a, memberHost) {
    var ent = a.getAttribute('data-ent-section');
    if (memberHost) {
      if (ent) return MEMBER_ENT_GROUP[ent] || (/^pt-/.test(ent) ? 'm_training' : 'm_home');
      return MEMBER_GROUP[a.getAttribute('data-member-sec')] || 'm_home';
    }
    if (ent) return ENT_GROUP[ent] || (/^crm-/.test(ent) ? 'crm' : /^pt-/.test(ent) ? 'pt' : /^payroll/.test(ent) ? 'staff' : 'other');
    var sec = a.getAttribute('data-admin-sec');
    if (sec) return ADMIN_GROUP[sec] || 'admin';
    return TAB_GROUP[a.getAttribute('data-tab')] || 'other';
  }

  function groupLabel(key) { var l = GROUPS[key][0]; return typeof l === 'function' ? l() : l; }

  function ensureGroup(wrap, key) {
    var g = wrap.querySelector(':scope > [data-oxy-group="' + key + '"]');
    if (g) return g;
    g = document.createElement('section');
    g.className = 'oxy-nav-group';
    g.setAttribute('data-oxy-group', key);
    g.setAttribute('role', 'group');
    g.innerHTML = '<div class="oxy-nav-group-head">' +
      icon(GROUPS[key][1], 'oxy-nav-group-icon') +
      '<span class="oxy-nav-group-text"></span>' +
      '</div>' +
      '<div class="oxy-nav-items"></div>';
    wrap.appendChild(g);
    return g;
  }

  function isShown(el) {
    if (!el || el.classList.contains('hidden')) return false;
    var cs = window.getComputedStyle(el);
    return cs.display !== 'none' && cs.visibility !== 'hidden';
  }

  var REDIRECTED = { 'nav-admin-logs-link': 'ent:audit', 'nav-admin-exports-link': 'ent:export-centre' };

  function unitShown(unit) {
    var a = unit.matches('a[data-tab]') ? unit : unit.querySelector('a[data-tab]');
    return isShown(unit) && isShown(a);
  }

  function organizeHost(host) {
    if (!host) return;
    var memberHost = host.id === 'member-sidebar-nav';
    var wrap = host.querySelector(':scope > .oxy-nav-groups');
    if (!wrap) { wrap = document.createElement('div'); wrap.className = 'oxy-nav-groups'; host.insertBefore(wrap, host.firstChild); }
    var legacy = host.querySelector(':scope > .oxy-nav-legacy');
    if (!legacy) { legacy = document.createElement('div'); legacy.className = 'oxy-nav-legacy'; legacy.hidden = true; host.appendChild(legacy); }
    var box = host.querySelector(':scope > #oxy-ent-sidebar');
    // enterprise.js rewrites its box on every render: drop the copies moved earlier so links never duplicate.
    if (box && box.querySelector('a[data-tab]')) $$('[data-oxy-ent="1"]', wrap).forEach(function (n) { n.remove(); });
    var units = [];
    Array.prototype.slice.call(host.children).forEach(function (ch) { if (ch !== wrap && ch !== legacy && ch !== box) units.push(ch); });
    if (box) Array.prototype.slice.call(box.children).forEach(function (ch) { units.push(ch); });
    units.forEach(function (u) {
      var fromBox = box && u.parentNode === box;
      if (u.classList.contains('sidebar-section-label')) { if (fromBox) u.remove(); else legacy.appendChild(u); return; }
      var a = u.matches('a[data-tab]') ? u : u.querySelector('a[data-tab]');
      if (!a) return;
      if (fromBox) u.setAttribute('data-oxy-ent', '1');
      var key = linkKey(a);
      a.setAttribute('data-oxy-key', key);
      var g = groupFor(a, memberHost);
      a.setAttribute('data-oxy-group', g);
      if (!u.hasAttribute('data-oxy-seq')) u.setAttribute('data-oxy-seq', String(organizeHost.seq++));
      ensureGroup(wrap, g).querySelector('.oxy-nav-items').appendChild(u);
    });
    if (box) box.classList.add('oxy-nav-box-empty');
    // Legacy admin links that enterprise-operations.js redirects to a consolidated section would otherwise appear twice.
    Object.keys(REDIRECTED).forEach(function (id) {
      var a = document.getElementById(id);
      if (!a || !host.contains(a)) return;
      var target = host.querySelector('a[data-oxy-key="' + REDIRECTED[id] + '"]');
      var unit = a.closest('.oxy-nav-items > *') || a;
      unit.classList.toggle('oxy-nav-redundant', !!(a.getAttribute('data-ops-redirect') && target && isShown(target)));
    });
    // Stable ordering of groups and items.
    var groups = $$(':scope > .oxy-nav-group', wrap);
    groups.sort(function (x, y) { return GROUP_ORDER.indexOf(x.getAttribute('data-oxy-group')) - GROUP_ORDER.indexOf(y.getAttribute('data-oxy-group')); })
      .forEach(function (g) { wrap.appendChild(g); });
    groups.forEach(function (g) {
      var items = g.querySelector('.oxy-nav-items');
      var kids = Array.prototype.slice.call(items.children);
      var rank = function (u) {
        var a = u.matches('a[data-tab]') ? u : u.querySelector('a[data-tab]');
        var i = a ? ITEM_ORDER.indexOf(a.getAttribute('data-oxy-key')) : -1;
        return (i < 0 ? 1000 : i) * 100000 + Number(u.getAttribute('data-oxy-seq') || 0);
      };
      kids.sort(function (x, y) { return rank(x) - rank(y); }).forEach(function (u) { items.appendChild(u); });
      var key = g.getAttribute('data-oxy-group');
      var labelText = groupLabel(key);
      var head = g.querySelector('.oxy-nav-group-head');
      g.querySelector('.oxy-nav-group-text').textContent = labelText;
      if (head) {
        head.title = labelText;
        var headIcon = head.querySelector('.material-symbols-outlined');
        if (headIcon) headIcon.textContent = GROUPS[key][1];
      }
      $$('a[data-tab]', items).forEach(function (a) {
        var ent = a.getAttribute('data-ent-section');
        var span = a.querySelector('span.truncate');
        if (ent && ENT_RELABEL[ent] && span && !memberHost) span.textContent = ENT_RELABEL[ent];
        var label = span ? span.textContent.trim() : a.textContent.trim();
        if (label) { a.title = label; if (!a.getAttribute('aria-label')) a.setAttribute('aria-label', label); }
        // Descriptions live only as hover tooltips in the expanded sidebar; no extra DOM rows.
        var oldDesc = a.querySelector(':scope > .oxy-nav-desc');
        if (oldDesc) oldDesc.remove();
      });
      var visibleCount = kids.filter(unitShown).length;
      g.hidden = visibleCount === 0;
    });
  }
  organizeHost.seq = 0;

  function organizeSidebar() {
    ['operational-sidebar-nav', 'member-sidebar-nav', 'administrative-sidebar-section'].forEach(function (id) {
      try { organizeHost(document.getElementById(id)); } catch (e) { console.error('[Sidebar]', e); }
    });
    try { localStorage.removeItem('oxyfit_sidebar_groups'); } catch (e) {}
    updatePageContext();
  }
  window.oxyfitOrganizeSidebar = organizeSidebar;

  /* Sidebar rail: pinned (expanded in the layout) or an icon rail whose panel expands over the
   * content on hover, keyboard focus or the menu button. The choice is remembered per user;
   * without one, the sidebar starts as a compact rail at every width. */
  var railTimer = null;
  var hoverQuery = window.matchMedia('(hover: hover) and (pointer: fine)');
  function sidebarEl() { return document.getElementById('desktop-sidebar'); }
  function pinKey() { return 'oxyfit_sidebar_pinned:' + userKey(); }
  function storedPin() {
    try { var v = localStorage.getItem(pinKey()); return v === null ? null : v === '1'; } catch (e) { return null; }
  }
  function isRail() { var sb = sidebarEl(); return !!sb && sb.getAttribute('data-rail') === '1'; }
  function syncPinButton() {
    var sb = sidebarEl(), btn = document.getElementById('oxy-sidebar-pin');
    if (!sb || !btn) return;
    var pinned = !isRail();
    var label = pinned ? 'Collapse navigation to icons' : 'Keep navigation expanded';
    btn.setAttribute('aria-pressed', pinned ? 'true' : 'false');
    btn.setAttribute('aria-expanded', pinned || sb.getAttribute('data-open') === '1' ? 'true' : 'false');
    btn.setAttribute('aria-label', label);
    btn.title = label;
  }
  function applyRail() {
    var sb = sidebarEl();
    if (!sb) return;
    var pref = storedPin();
    var pinned = pref === true;
    if (pinned) { sb.removeAttribute('data-rail'); sb.removeAttribute('data-open'); }
    else sb.setAttribute('data-rail', '1');
    syncPinButton();
  }
  function setRailOpen(open, delay) {
    clearTimeout(railTimer);
    var run = function () {
      var sb = sidebarEl();
      if (!sb || !isRail()) return;
      if (open) sb.setAttribute('data-open', '1'); else sb.removeAttribute('data-open');
      syncPinButton();
    };
    if (delay) railTimer = setTimeout(run, delay); else run();
  }
  function setupRail() {
    var sb = sidebarEl();
    if (!sb || sb.getAttribute('data-rail-ready') === '1') return;
    sb.setAttribute('data-rail-ready', '1');
    applyRail();
    var btn = document.getElementById('oxy-sidebar-pin');
    if (btn) btn.addEventListener('click', function (e) {
      e.preventDefault();
      var pinNow = isRail();
      try { localStorage.setItem(pinKey(), pinNow ? '1' : '0'); } catch (err) {}
      applyRail();
    });
    sb.addEventListener('mouseenter', function () { if (hoverQuery.matches && isRail()) setRailOpen(true, 140); });
    sb.addEventListener('mouseleave', function () { if (isRail() && !sb.contains(document.activeElement)) setRailOpen(false, 220); else clearTimeout(railTimer); });
    sb.addEventListener('focusin', function (e) { if (isRail() && e.target !== btn) setRailOpen(true); });
    sb.addEventListener('focusout', function () {
      setTimeout(function () { if (isRail() && !sb.contains(document.activeElement) && !sb.matches(':hover')) setRailOpen(false); }, 0);
    });
    sb.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && isRail() && sb.getAttribute('data-open') === '1') {
        setRailOpen(false);
        if (document.activeElement && sb.contains(document.activeElement)) document.activeElement.blur();
      }
    });
    sb.addEventListener('click', function (e) {
      if (isRail() && e.target.closest && e.target.closest('a[data-tab]')) {
        setRailOpen(false);
        if (document.activeElement && sb.contains(document.activeElement)) document.activeElement.blur();
      }
    });
    document.addEventListener('pointerdown', function (e) { if (isRail() && !sb.contains(e.target)) setRailOpen(false); });
  }

  /** Visible, authorised navigation entries of the active sidebar host (used by search and the mobile sheet). */
  function navEntries() {
    var hosts = ['operational-sidebar-nav', 'member-sidebar-nav', 'administrative-sidebar-section'].map(function (id) { return document.getElementById(id); })
      .filter(function (h) { return h && isShown(h); });
    var out = [], seen = {};
    hosts.forEach(function (h) {
      $$('.oxy-nav-group', h).forEach(function (g) {
        if (g.hidden) return;
        $$('a[data-tab]', g).forEach(function (a) {
          var unit = a.closest('.oxy-nav-items > *');
          if (!unitShown(unit || a)) return;
          var key = a.getAttribute('data-oxy-key') || linkKey(a);
          if (seen[key]) return;
          if (typeof isTabAllowedForRole === 'function' && a.getAttribute('data-tab') !== 'enterprise'
            && !isTabAllowedForRole(a.getAttribute('data-tab'), role(), a.getAttribute('data-admin-sec'))) return;
          seen[key] = 1;
          var span = a.querySelector('span.truncate');
          var ic = a.querySelector('.material-symbols-outlined');
          out.push({ key: key, label: span ? span.textContent.trim() : a.textContent.trim(), icon: ic ? ic.textContent.trim() : 'chat',
            group: g.getAttribute('data-oxy-group'), groupLabel: groupLabel(g.getAttribute('data-oxy-group')), link: a });
        });
      });
    });
    return out;
  }

  function findNavLink(key) {
    var hit = null;
    navEntries().some(function (e) { if (e.key === key) { hit = e; return true; } return false; });
    return hit;
  }

  /* Recently opened pages (page keys and labels only, no record data), per user. */
  function recentKey() { return 'oxyfit_recent_nav:' + userKey(); }
  function recents() { try { return JSON.parse(localStorage.getItem(recentKey()) || '[]') || []; } catch (e) { return []; } }
  function pushRecent(key) {
    if (!key) return;
    try {
      var list = recents().filter(function (k) { return k !== key; });
      list.unshift(key);
      localStorage.setItem(recentKey(), JSON.stringify(list.slice(0, 6)));
    } catch (e) {}
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('#desktop-sidebar a[data-tab], #mobile-more-list a[data-tab]');
    if (a) pushRecent(a.getAttribute('data-oxy-key') || linkKey(a));
  }, true);

  /* Grouped mobile "More" sheet. */
  function groupMobileSheet() {
    var list = document.getElementById('mobile-more-list');
    if (!list) return;
    var items = $$(':scope > a[data-tab]', list);
    if (!items.length) return;
    var tail = $$(':scope > :not(a)', list);
    var byGroup = {};
    items.forEach(function (a) {
      var g = a.getAttribute('data-oxy-group') || 'other';
      (byGroup[g] = byGroup[g] || []).push(a);
    });
    list.innerHTML = '';
    GROUP_ORDER.forEach(function (g) {
      if (!byGroup[g]) return;
      var h = document.createElement('div');
      h.className = 'oxy-more-group-label';
      h.innerHTML = icon(GROUPS[g][1], 'oxy-nav-group-icon') + '<span>' + esc(groupLabel(g)) + '</span>';
      list.appendChild(h);
      byGroup[g].forEach(function (a) { list.appendChild(a); });
    });
    tail.forEach(function (n) { list.appendChild(n); });
  }

  /* =====================================================================
   * Header: page context, help, notification centre, preferences
   * ===================================================================== */
  function activeNavLink() {
    var hosts = ['operational-sidebar-nav', 'member-sidebar-nav', 'administrative-sidebar-section'];
    for (var i = 0; i < hosts.length; i++) {
      var h = document.getElementById(hosts[i]);
      if (!h || !isShown(h)) continue;
      var a = h.querySelector('a.sidebar-nav-active');
      if (a) return a;
    }
    return null;
  }

  function syncRailActive() {
    $$('#desktop-sidebar .oxy-nav-group').forEach(function (g) {
      var active = !!g.querySelector('.oxy-nav-items a.sidebar-nav-active');
      g.classList.toggle('has-active', active);
      if (active) g.dataset.active = '1'; else delete g.dataset.active;
    });
  }

  /* The header intentionally carries no page title or breadcrumb; the sidebar
   * active item is the single orientation cue. Emit a product analytics event
   * when the active navigation entry changes (deduplicated per page key). */
  var lastPageKey = null;
  function updatePageContext() {
    syncRailActive();
    var a = activeNavLink();
    var key = a ? (a.getAttribute('data-oxy-key') || linkKey(a)) : '';
    if (key && key !== lastPageKey) {
      lastPageKey = key;
      var span = a.querySelector('span.truncate');
      if (window.oxyfitAnalytics && typeof window.oxyfitAnalytics.track === 'function') {
        window.oxyfitAnalytics.track('feature_navigation', { feature_key: key, feature_name: span ? span.textContent.trim() : key });
      }
      if (key === 'tab:dashboard' || key === 'tab:admin-dashboard') {
        if (window.oxyfitAnalytics && typeof window.oxyfitAnalytics.track === 'function') {
          window.oxyfitAnalytics.track('dashboard_view', { dashboard: isRoot() ? 'root' : (isAdmin() ? 'admin' : 'role') });
        }
      }
    }
  }

  function headerButton(id, ic, label) {
    var b = document.createElement('button');
    b.type = 'button';
    b.id = id;
    b.className = 'oxy-header-icon-btn';
    b.title = label;
    b.setAttribute('aria-label', label);
    b.innerHTML = icon(ic) + '<span class="oxy-header-badge" hidden></span>';
    return b;
  }

  function closePopovers(except) {
    $$('.oxy-popover').forEach(function (p) { if (p !== except) p.hidden = true; });
    $$('.oxy-header-icon-btn[aria-expanded="true"]').forEach(function (b) { if (!except || b.getAttribute('aria-controls') !== except.id) b.setAttribute('aria-expanded', 'false'); });
  }

  function popover(btn, id) {
    var p = document.getElementById(id);
    if (!p) {
      p = document.createElement('div');
      p.id = id;
      p.className = 'oxy-popover';
      p.hidden = true;
      p.setAttribute('role', 'dialog');
      btn.parentNode.insertBefore(p, btn.nextSibling);
    }
    btn.setAttribute('aria-controls', id);
    btn.setAttribute('aria-expanded', 'false');
    return p;
  }

  function togglePopover(btn, p, render) {
    var open = p.hidden;
    closePopovers(open ? p : null);
    if (open) { render(p); p.hidden = false; btn.setAttribute('aria-expanded', 'true'); var f = p.querySelector('button, a'); if (f) f.focus(); }
    else { p.hidden = true; btn.setAttribute('aria-expanded', 'false'); }
  }

  document.addEventListener('click', function (e) {
    if (e.target.closest && (e.target.closest('.oxy-popover') || e.target.closest('.oxy-header-icon-btn'))) return;
    closePopovers(null);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closePopovers(null);
    var t = e.target;
    var typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
    if (((e.key === 'k' || e.key === 'K') && (e.metaKey || e.ctrlKey)) || (e.key === '/' && !typing)) {
      var inp = document.getElementById(window.matchMedia('(max-width: 767px)').matches ? 'mobile-search-input' : 'global-search-input');
      if (inp && isShown(inp.closest('.modern-search-wrapper') || inp)) { e.preventDefault(); inp.focus(); inp.select(); }
    }
  });

  function attentionItems() {
    var items = [];
    var home = HOME.data;
    if (home && home.kpis) {
      home.kpis.forEach(function (k) {
        if ((k.tone === 'warning' || k.tone === 'danger') && Number(k.value) > 0) items.push({ icon: k.icon, label: k.label, value: fmtValue(k), tone: k.tone, link: canOpen(k.link) ? k.link : null });
      });
    }
    return items;
  }

  function renderNotifications(p) {
    var items = attentionItems();
    var html = '<div class="oxy-popover-head">' + icon('notifications') + '<strong>Notification centre</strong></div>';
    if (isRoot()) {
      html += '<p class="oxy-popover-note">Platform incidents, delivery failures and heartbeats are in Notifications &amp; Alerts.</p>' +
        '<button type="button" class="oxy-popover-link" data-oxy-go="admin:alerts">' + icon('notifications_active') + '<span>Open Notifications &amp; Alerts</span></button>';
    } else {
      if (!HOME.data) html += '<p class="oxy-popover-note">Open your dashboard to load the items that need attention.</p>';
      else if (!items.length) html += '<p class="oxy-popover-note">Nothing needs your attention right now.</p>';
      items.forEach(function (it, i) {
        var body = icon(it.icon) + '<span>' + esc(it.label) + '</span><b>' + esc(it.value) + '</b>';
        html += it.link ? '<button type="button" class="oxy-popover-link tone-' + esc(it.tone) + '" data-oxy-attn="' + i + '">' + body + '</button>'
          : '<div class="oxy-popover-link is-static tone-' + esc(it.tone) + '">' + body + '</div>';
      });
      if (typeof canUserAccessModule === 'function' && canUserAccessModule('communications', 'view') && typeof window.openGlobalNotificationsModal === 'function') {
        html += '<button type="button" class="oxy-popover-link" data-oxy-msglog="1">' + icon('outgoing_mail') + '<span>Message delivery log</span></button>';
      }
    }
    p.innerHTML = html;
    $$('[data-oxy-attn]', p).forEach(function (b) { b.addEventListener('click', function () { closePopovers(null); openTarget(items[Number(b.getAttribute('data-oxy-attn'))].link); }); });
    $$('[data-oxy-go]', p).forEach(function (b) { b.addEventListener('click', function () { closePopovers(null); openTarget({ kind: 'admin', sec: b.getAttribute('data-oxy-go').split(':')[1] }); }); });
    var log = p.querySelector('[data-oxy-msglog]');
    if (log) log.addEventListener('click', function () { closePopovers(null); window.openGlobalNotificationsModal('history'); });
  }

  function updateBellBadge() {
    var n = attentionItems().length;
    ['oxy-header-bell', 'oxy-mobile-bell'].forEach(function (id) {
      var b = document.getElementById(id);
      if (!b) return;
      var badge = b.querySelector('.oxy-header-badge');
      if (badge) { badge.hidden = n === 0; badge.textContent = String(n); }
      b.setAttribute('aria-label', n ? 'Notification centre, ' + n + ' item' + (n === 1 ? '' : 's') + ' need attention' : 'Notification centre');
    });
  }

  function renderHelp(p) {
    p.innerHTML = '<div class="oxy-popover-head">' + icon('help') + '<strong>Help</strong></div>' +
      '<a class="oxy-popover-link" href="https://docs.oxyfit.org/" target="_blank" rel="noopener">' + icon('menu_book') + '<span>Documentation</span>' + icon('open_in_new', 'oxy-ext') + '</a>' +
      (isRoot() ? '' : '<button type="button" class="oxy-popover-link" data-oxy-support="1">' + icon('support_agent') + '<span>Contact support</span></button>') +
      '<div class="oxy-popover-note"><b>Shortcuts</b><br><kbd>/</kbd> or <kbd>Ctrl</kbd>+<kbd>K</kbd> search &nbsp;·&nbsp; <kbd>↑</kbd><kbd>↓</kbd> move &nbsp;·&nbsp; <kbd>Enter</kbd> open &nbsp;·&nbsp; <kbd>Esc</kbd> close</div>';
    var s = p.querySelector('[data-oxy-support]');
    if (s) s.addEventListener('click', function () {
      closePopovers(null);
      if (isMember() && typeof window.switchMemberSection === 'function') window.switchMemberSection('support');
      else if (typeof window.openSupportSection === 'function') window.openSupportSection();
    });
  }

  function openPreferences() {
    var old = document.getElementById('oxy-prefs-modal');
    if (old) old.remove();
    var m = document.createElement('div');
    m.id = 'oxy-prefs-modal';
    m.className = 'oxy-modal-backdrop';
    m.innerHTML = '<div class="oxy-modal" role="dialog" aria-modal="true" aria-labelledby="oxy-prefs-title">' +
      '<div class="oxy-modal-head"><h3 id="oxy-prefs-title">' + icon('tune') + ' Preferences</h3><button type="button" class="oxy-header-icon-btn" data-close aria-label="Close preferences">' + icon('close') + '</button></div>' +
      '<div class="oxy-pref-row"><span><b>Navigation</b><small>The sidebar is always expanded with every authorised page visible.</small></span><span class="oxy-pref-note">Always on</span></div>' +
      '<div class="oxy-pref-row"><span><b>Recently opened pages</b><small>Stored only in this browser and shown in search.</small></span><button type="button" class="oxy-btn-ghost" id="oxy-pref-clear-recent">Clear</button></div>' +
      '<div class="oxy-pref-row"><span><b>Password</b><small>Change the password for this account.</small></span><button type="button" class="oxy-btn-ghost" id="oxy-pref-password">Change</button></div>' +
      '</div>';
    document.body.appendChild(m);
    var close = function () { m.remove(); };
    m.addEventListener('click', function (e) { if (e.target === m || e.target.closest('[data-close]')) close(); });
    m.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
    m.querySelector('#oxy-pref-clear-recent').addEventListener('click', function () { try { localStorage.removeItem(recentKey()); } catch (e) {} toast('Recent pages cleared.', 'success'); });
    m.querySelector('#oxy-pref-password').addEventListener('click', function () { close(); document.getElementById('menu-reset-password')?.click(); });
    m.querySelector('[data-close]')?.focus();
  }

  function setupMobileHeaderButtons() {
    var actions = document.getElementById('mobile-header-actions');
    var profile = document.getElementById('mobile-profile-btn');
    if (!actions || !profile || document.getElementById('oxy-mobile-bell')) return;
    var bell = headerButton('oxy-mobile-bell', 'notifications', 'Notification centre');
    bell.classList.add('oxy-mobile-icon-btn');
    var help = headerButton('oxy-mobile-help', 'help', 'Help and shortcuts');
    help.classList.add('oxy-mobile-icon-btn');
    actions.insertBefore(bell, profile);
    actions.insertBefore(help, profile);
    var bp = popover(bell, 'oxy-mobile-bell-popover');
    var hp = popover(help, 'oxy-mobile-help-popover');
    bell.addEventListener('click', function () { togglePopover(bell, bp, renderNotifications); });
    help.addEventListener('click', function () { togglePopover(help, hp, renderHelp); });
  }

  function setupHeader() {
    var right = document.getElementById('header-right-actions');
    var profile = document.getElementById('admin-profile-btn');
    if (right && profile && !document.getElementById('oxy-header-help')) {
      var help = headerButton('oxy-header-help', 'help', 'Help and shortcuts');
      var bell = headerButton('oxy-header-bell', 'notifications', 'Notification centre');
      right.insertBefore(bell, profile);
      right.insertBefore(help, profile);
      var hp = popover(help, 'oxy-help-popover');
      var bp = popover(bell, 'oxy-bell-popover');
      help.addEventListener('click', function () { togglePopover(help, hp, renderHelp); });
      bell.addEventListener('click', function () { togglePopover(bell, bp, renderNotifications); });
    }
    setupMobileHeaderButtons();
    var dd = document.getElementById('admin-profile-dropdown');
    var pw = document.getElementById('menu-reset-password');
    if (dd && pw && !document.getElementById('menu-preferences')) {
      var pref = document.createElement('a');
      pref.href = '#';
      pref.id = 'menu-preferences';
      pref.className = 'flex items-center gap-2.5 px-4 py-2.5 text-slate-700 hover:bg-slate-50 font-medium border-t border-slate-100';
      pref.innerHTML = '<span class="material-symbols-outlined text-slate-600 text-base" aria-hidden="true">tune</span><span>Preferences</span>';
      pref.addEventListener('click', function (e) { e.preventDefault(); dd.classList.add('hidden'); openPreferences(); });
      pw.parentNode.insertBefore(pref, pw.nextSibling);
    }
  }

  function syncHeaderForRole() {
    var bell = document.getElementById('oxy-header-bell');
    if (bell) bell.hidden = isMember();
    var mbell = document.getElementById('oxy-mobile-bell');
    if (mbell) mbell.hidden = isMember();
    updateBellBadge();
  }

  /* =====================================================================
   * Global search: records from /api/search plus a Features & Navigation area
   * ===================================================================== */
  var TYPE_ICON = { members: 'person', leads: 'contact_phone', staff: 'badge', branches: 'apartment', payments: 'payments', invoices: 'receipt_long',
    expenses: 'shopping_cart', refunds: 'currency_exchange', pt: 'fitness_center', classes: 'calendar_month', tickets: 'support_agent',
    forms: 'dynamic_form', organisations: 'domain' };
  var SEARCH = { seq: 0, ctrl: null, timer: null, items: [], active: -1, input: null, drop: null, lastQuery: '' };

  function hl(text, q) {
    var s = String(text == null ? '' : text);
    var needle = String(q || '').trim().toLowerCase();
    if (!needle) return esc(s);
    var low = s.toLowerCase(), out = '', i = 0, at;
    while ((at = low.indexOf(needle, i)) !== -1) {
      out += esc(s.slice(i, at)) + '<mark>' + esc(s.slice(at, at + needle.length)) + '</mark>';
      i = at + needle.length;
    }
    return out + esc(s.slice(i));
  }

  function featureMatches(q) {
    var n = q.trim().toLowerCase();
    var all = navEntries();
    if (!n) {
      var rec = recents().map(function (k) { return all.filter(function (e) { return e.key === k; })[0]; }).filter(Boolean);
      return { recent: rec, items: rec.length ? [] : all.slice(0, 6) };
    }
    var words = n.split(/\s+/);
    var hits = all.filter(function (e) {
      var hay = (e.label + ' ' + e.groupLabel).toLowerCase();
      return words.every(function (w) { return hay.indexOf(w) !== -1; });
    });
    hits.sort(function (a, b) { return (a.label.toLowerCase().indexOf(n) === 0 ? 0 : 1) - (b.label.toLowerCase().indexOf(n) === 0 ? 0 : 1); });
    return { recent: [], items: hits.slice(0, 6) };
  }

  function actionMatches(q) {
    var n = q.trim().toLowerCase();
    var acts = (HOME.data && HOME.data.actions) || [];
    if (!n) return [];
    return acts.filter(function (a) { return a.label.toLowerCase().indexOf(n) !== -1; }).slice(0, 3);
  }

  function optionHtml(id, iconName, titleHtml, sub, extra, cls) {
    return '<div class="oxy-sr-item ' + (cls || '') + '" role="option" id="' + id + '" tabindex="-1" aria-selected="false">' +
      '<span class="oxy-sr-icon">' + icon(iconName) + '</span>' +
      '<span class="oxy-sr-body"><span class="oxy-sr-title">' + titleHtml + '</span>' + (sub ? '<span class="oxy-sr-sub">' + sub + '</span>' : '') + '</span>' +
      (extra || '') + '</div>';
  }

  function featureSectionHtml(q, reg) {
    var f = featureMatches(q);
    var acts = actionMatches(q);
    var html = '';
    var list = f.recent.length ? f.recent : f.items;
    if (!list.length && !acts.length) return '';
    html += '<div class="oxy-sr-section oxy-sr-features" role="group" aria-label="Features and navigation"><div class="oxy-sr-head">' + icon(f.recent.length ? 'history' : 'explore') + '<span>' + (f.recent.length ? 'Recent pages' : 'Features & Navigation') + '</span></div>';
    list.forEach(function (e) {
      var id = 'oxy-sr-' + reg.length;
      reg.push({ type: 'nav', entry: e });
      html += optionHtml(id, e.icon, hl(e.label, q), esc(e.groupLabel), '<span class="oxy-sr-kind">Go to</span>', 'is-feature');
    });
    acts.forEach(function (a) {
      var id = 'oxy-sr-' + reg.length;
      reg.push({ type: 'action', action: a });
      html += optionHtml(id, a.icon, hl(a.label, q), 'Quick action', '<span class="oxy-sr-kind">Action</span>', 'is-feature');
    });
    return html + '</div>';
  }

  function recordItemHtml(g, it, q, reg) {
    var id = 'oxy-sr-' + reg.length;
    reg.push({ type: 'record', group: g.type, item: it });
    var sub = [it.identifier ? '<span class="oxy-sr-id">' + hl(it.identifier, q) + '</span>' : '', it.branch ? esc(it.branch) : '']
      .concat((it.meta || []).map(function (m) { return hl(m, q); })).filter(Boolean).join(' · ');
    var status = it.status ? '<span class="oxy-sr-status status-' + esc(String(it.status).toLowerCase().replace(/[^a-z]+/g, '-')) + '">' + esc(it.status) + '</span>' : '';
    return optionHtml(id, TYPE_ICON[g.type] || 'description', hl(it.title, q), sub, status, '');
  }

  function bindOptions(drop) {
    SEARCH.items = $$('.oxy-sr-item, .oxy-sr-more', drop);
    SEARCH.active = -1;
    SEARCH.items.forEach(function (el, i) {
      el.addEventListener('mousedown', function (e) { e.preventDefault(); });
      el.addEventListener('click', function () { activate(i); });
      el.addEventListener('mousemove', function () { setActive(i, false); });
    });
  }

  function setActive(i, scroll) {
    var n = SEARCH.items.length;
    if (!n) return;
    SEARCH.active = (i + n) % n;
    SEARCH.items.forEach(function (el, j) { el.setAttribute('aria-selected', j === SEARCH.active ? 'true' : 'false'); el.classList.toggle('is-active', j === SEARCH.active); });
    var el = SEARCH.items[SEARCH.active];
    if (SEARCH.input) SEARCH.input.setAttribute('aria-activedescendant', el.id || '');
    if (scroll !== false && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
  }

  function closeSearch() {
    if (SEARCH.ctrl) SEARCH.ctrl.abort();
    if (typeof clearGlobalSearch === 'function') clearGlobalSearch();
    if (SEARCH.input) { SEARCH.input.setAttribute('aria-expanded', 'false'); SEARCH.input.blur(); }
  }

  function activate(i) {
    var el = SEARCH.items[i];
    if (!el) return;
    if (el.classList.contains('oxy-sr-more')) { expandType(el.getAttribute('data-type'), Number(el.getAttribute('data-offset') || 0)); return; }
    if (el.classList.contains('oxy-sr-back')) { runSearch(SEARCH.lastQuery, SEARCH.drop); return; }
    var entry = SEARCH.reg[Number(String(el.id).replace('oxy-sr-', ''))];
    if (!entry) return;
    closeSearch();
    if (entry.type === 'nav') { pushRecent(entry.entry.key); entry.entry.link.click(); }
    else if (entry.type === 'action') runAction(entry.action.key);
    else openTarget(entry.item.open);
  }

  function showPanel(drop, html) {
    drop.classList.add('oxy-search-panel');
    drop.setAttribute('role', 'listbox');
    drop.innerHTML = html;
    drop.classList.remove('hidden');
    if (SEARCH.input) SEARCH.input.setAttribute('aria-expanded', 'true');
    bindOptions(drop);
  }

  function renderSearch(query, drop) {
    if (!drop) return;
    SEARCH.drop = drop;
    SEARCH.input = drop.id === 'mobile-search-dropdown' ? document.getElementById('mobile-search-input') : document.getElementById('global-search-input');
    clearTimeout(SEARCH.timer);
    var q = String(query || '').trim();
    SEARCH.timer = setTimeout(function () { runSearch(q, drop); }, 160);
    // Features respond instantly while records load.
    SEARCH.reg = [];
    var feat = featureSectionHtml(q, SEARCH.reg);
    var loading = q.length >= 2 && !isMember() ? '<div class="oxy-sr-state" role="status">' + icon('progress_activity', 'oxy-spin') + '<span>Searching records…</span></div>' : '';
    var hint = q.length < 2 && !isMember() ? '<div class="oxy-sr-state oxy-sr-hint">' + icon('keyboard') + '<span>Type at least 2 characters to search records by name, ID, phone or email.</span></div>' : '';
    showPanel(drop, feat + loading + hint || '<div class="oxy-sr-state">No matching pages.</div>');
  }

  async function runSearch(q, drop) {
    var seq = ++SEARCH.seq;
    SEARCH.lastQuery = q;
    SEARCH.reg = [];
    var feat = featureSectionHtml(q, SEARCH.reg);
    if (q.length < 2 || isMember()) {
      var hint = isMember() ? '' : '<div class="oxy-sr-state oxy-sr-hint">' + icon('keyboard') + '<span>Type at least 2 characters to search records by name, ID, phone or email.</span></div>';
      showPanel(drop, (feat + hint) || '<div class="oxy-sr-state">No matching pages.</div>');
      return;
    }
    if (SEARCH.ctrl) SEARCH.ctrl.abort();
    var ctrl = SEARCH.ctrl = (typeof AbortController === 'function' ? new AbortController() : null);
    try {
      var data = await api('/api/search?q=' + encodeURIComponent(q) + '&limit=5', ctrl && ctrl.signal);
      if (seq !== SEARCH.seq) return;
      var html = feat;
      var groups = (data.groups || []).filter(function (g) { return g.items && g.items.length; });
      if (!groups.length) {
        html += '<div class="oxy-sr-state oxy-sr-empty">' + icon('search_off') + '<span>No records match “' + esc(q) + '”' +
          (data.available && data.available.length ? ' in ' + esc(data.available.map(function (a) { return a.label.toLowerCase(); }).join(', ')) : '') + '.</span></div>';
      }
      groups.forEach(function (g) {
        html += '<div class="oxy-sr-section" role="group" aria-label="' + esc(g.label) + '"><div class="oxy-sr-head">' + icon(TYPE_ICON[g.type] || 'description') + '<span>' + esc(g.label) + '</span></div>';
        g.items.forEach(function (it) { html += recordItemHtml(g, it, q, SEARCH.reg); });
        if (g.more) html += '<div class="oxy-sr-more" role="option" tabindex="-1" id="oxy-sr-more-' + esc(g.type) + '" data-type="' + esc(g.type) + '" data-offset="0">' + icon('expand_more') + '<span>Show more ' + esc(g.label.toLowerCase()) + '</span></div>';
        html += '</div>';
      });
      showPanel(drop, html);
    } catch (e) {
      if (e.name === 'AbortError' || seq !== SEARCH.seq) return;
      showPanel(drop, feat + '<div class="oxy-sr-state oxy-sr-error" role="alert">' + icon('error') + '<span>' + esc(e.status === 429 ? 'Too many searches. Please wait a moment.' : 'Search is unavailable right now. Please try again.') + '</span></div>');
    }
  }

  async function expandType(type, offset) {
    var drop = SEARCH.drop, q = SEARCH.lastQuery;
    var seq = ++SEARCH.seq;
    if (SEARCH.ctrl) SEARCH.ctrl.abort();
    var ctrl = SEARCH.ctrl = (typeof AbortController === 'function' ? new AbortController() : null);
    try {
      var data = await api('/api/search?q=' + encodeURIComponent(q) + '&types=' + encodeURIComponent(type) + '&limit=20&offset=' + offset, ctrl && ctrl.signal);
      if (seq !== SEARCH.seq) return;
      var g = (data.groups || [])[0];
      SEARCH.reg = [];
      var html = '<div class="oxy-sr-more oxy-sr-back" role="option" tabindex="-1" id="oxy-sr-back">' + icon('arrow_back') + '<span>All results for “' + esc(q) + '”</span></div>';
      if (!g || !g.items.length) html += '<div class="oxy-sr-state">No more results.</div>';
      else {
        html += '<div class="oxy-sr-section" role="group" aria-label="' + esc(g.label) + '"><div class="oxy-sr-head">' + icon(TYPE_ICON[g.type] || 'description') + '<span>' + esc(g.label) + (offset ? ' · from ' + (offset + 1) : '') + '</span></div>';
        g.items.forEach(function (it) { html += recordItemHtml(g, it, q, SEARCH.reg); });
        if (g.more) html += '<div class="oxy-sr-more" role="option" tabindex="-1" id="oxy-sr-next" data-type="' + esc(g.type) + '" data-offset="' + (offset + 20) + '">' + icon('expand_more') + '<span>Next 20</span></div>';
        html += '</div>';
      }
      showPanel(drop, html);
      setActive(1, true);
    } catch (e) {
      if (e.name === 'AbortError' || seq !== SEARCH.seq) return;
      toast('Search is unavailable right now. Please try again.', 'error');
    }
  }

  function wireSearchInput(inputId, dropId) {
    var inp = document.getElementById(inputId);
    var drop = document.getElementById(dropId);
    if (!inp || !drop || inp.dataset.oxySearch) return;
    inp.dataset.oxySearch = '1';
    inp.setAttribute('role', 'combobox');
    inp.setAttribute('aria-autocomplete', 'list');
    inp.setAttribute('aria-controls', dropId);
    inp.setAttribute('aria-expanded', 'false');
    inp.setAttribute('aria-label', 'Search records and features');
    inp.setAttribute('autocomplete', 'off');
    inp.addEventListener('focus', function () { if (!inp.value.trim()) renderSearch('', drop); });
    inp.addEventListener('keydown', function (e) {
      if (drop.classList.contains('hidden') && e.key === 'ArrowDown') { renderSearch(inp.value, drop); return; }
      if (e.key === 'ArrowDown') { e.preventDefault(); setActive(SEARCH.active + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(SEARCH.active - 1); }
      else if (e.key === 'Enter') { e.preventDefault(); activate(SEARCH.active >= 0 ? SEARCH.active : 0); }
      else if (e.key === 'Escape') { e.preventDefault(); closeSearch(); }
    });
    inp.addEventListener('input', function () { if (!inp.value.trim()) renderSearch('', drop); });
    inp.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement !== inp) { drop.classList.add('hidden'); inp.setAttribute('aria-expanded', 'false'); } }, 150); });
  }

  window.oxyfitRenderSearch = renderSearch;

  /* =====================================================================
   * Opening records, screens and quick actions
   * ===================================================================== */
  function goTab(tab, sub) {
    if (tab === 'support' && typeof window.openSupportSection === 'function') return window.openSupportSection();
    if ((isAdmin() || isRoot()) && tab === 'branches') return goAdmin('branches');
    if ((isAdmin() || isRoot()) && tab === 'manager-users') return goAdmin('users');
    if (typeof switchTab !== 'function') return;
    switchTab(tab === 'financials' && sub === 'expenses' ? 'expenses' : tab, true, { allowPrivileged: true });
  }
  function goAdmin(sec) { if (typeof switchAdminSection === 'function') switchAdminSection(sec); }
  function goEnt(section, id) {
    var E = window.oxyfitEnterpriseApi;
    if (!E) return;
    if (id && section === 'invoices' && E.state && E.state.selected) E.state.selected.invoiceId = id;
    E.open(section);
  }

  var DRILLDOWN_TABS = ['dashboard', 'directory', 'financials', 'attendance', 'staff-attendance', 'kiosk', 'belt-exam', 'support', 'schedule', 'forms', 'pt', 'bmi', 'enquiries'];

  /** Whether the browser will actually open a link target for this role (avoids rendering dead KPI buttons). */
  function canOpen(o) {
    if (!o || !o.kind) return false;
    var allowed = function (tab, sec) { return typeof isTabAllowedForRole !== 'function' || isTabAllowedForRole(tab, role(), sec || null); };
    if (o.kind === 'tab') {
      var tab = o.tab === 'financials' && o.sub === 'expenses' ? 'expenses' : o.tab;
      if ((isAdmin() || isRoot()) && (DRILLDOWN_TABS.indexOf(o.tab) !== -1 || ['branches', 'manager-users'].indexOf(o.tab) !== -1)) return true;
      return allowed(tab) || (tab === 'expenses' && allowed('financials'));
    }
    if (o.kind === 'admin') return allowed('admin-settings', o.sec);
    if (o.kind === 'ent') return !!findNavLink('ent:' + o.section);
    return true;
  }

  function openTarget(o) {
    if (!o) return;
    try {
      switch (o.kind) {
        case 'member':
          if (typeof window.openStudentDetailsModal === 'function') window.openStudentDetailsModal(o.id, { member: Object.assign({ profileLoaded: false }, o) });
          break;
        case 'lead':
          goTab('enquiries');
          if (typeof openEnquiryDetail === 'function') openEnquiryDetail(o.id);
          break;
        case 'staff':
          if ((st().users || []).some(function (u) { return String(u.id) === String(o.id); }) && typeof window.openStaffProfileModal === 'function') window.openStaffProfileModal(o.id);
          else if (isAdmin() || isRoot()) goAdmin('users');
          else goTab('manager-users');
          break;
        case 'branch': goTab('branches'); break;
        case 'receipt': if (typeof window.openReceiptModal === 'function') window.openReceiptModal(o.id); break;
        case 'ent': goEnt(o.section, o.id); break;
        case 'tab': goTab(o.tab, o.sub); break;
        case 'admin': goAdmin(o.sec); break;
        case 'ticket': if (typeof window.viewSupportTicketModal === 'function') window.viewSupportTicketModal(o.id); break;
        case 'form':
          goTab('forms');
          if (typeof oxyForms !== 'undefined' && typeof window.openCurrentFormSubmissions === 'function') {
            setTimeout(function () { oxyForms.currentId = o.formId; oxyForms.subState = { q: o.id, status: '', from: '', to: '', limit: 50, offset: 0 }; window.openCurrentFormSubmissions(); }, 300);
          }
          break;
      }
    } catch (e) { console.error('[Open]', e); toast('That item could not be opened.', 'error'); }
  }

  function clickFirst(sel) {
    var el = document.querySelector(sel);
    if (el) { el.click(); return true; }
    return false;
  }

  function runAction(key) {
    switch (key) {
      case 'add_member': if (!clickFirst('.open-add-student-modal')) goTab('directory'); break;
      case 'register_attendance': goTab('attendance'); break;
      case 'scan_qr': goTab('kiosk'); break;
      case 'create_lead': goTab('enquiries'); if (typeof openEnquiryCreateModal === 'function') openEnquiryCreateModal(); break;
      case 'view_followups': goEnt('crm-followups'); break;
      case 'record_payment': if (!clickFirst('.open-record-payment-modal')) goTab('financials'); break;
      case 'create_invoice': goEnt('invoices'); break;
      case 'add_expense': if (typeof window.openAddExpenseModal === 'function') window.openAddExpenseModal(); else goTab('expenses'); break;
      case 'schedule_class': goTab('schedule'); if (typeof window.openScheduleEditorModal === 'function') window.openScheduleEditorModal(null); break;
      case 'pt_sessions': goTab('pt'); break;
      case 'create_ticket': if (typeof window.openCreateSupportTicketModal === 'function') window.openCreateSupportTicketModal('ops'); else goTab('support'); break;
      case 'open_tenants': goAdmin('subscription'); break;
      case 'open_deployment': goAdmin('deployment'); break;
      case 'open_alerts': goAdmin('alerts'); break;
      case 'open_security': goAdmin('security'); break;
      case 'open_bug_tracker': goAdmin('bug-tracker'); break;
    }
  }
  window.oxyfitOpenTarget = openTarget;

  /* =====================================================================
   * Role home dashboards
   * ===================================================================== */
  var HOME = { data: null, at: 0, branch: null, loading: false, error: null, seq: 0 };

  function fmtValue(k) {
    if (k.value === null || k.value === undefined) return '—';
    if (k.format === 'text') return String(k.value);
    if (k.format === 'money') return typeof formatMoney === 'function' ? formatMoney(k.value) : String(k.value);
    if (k.format === 'percent') return Math.round(Number(k.value) * 10) / 10 + '%';
    return Number(k.value).toLocaleString();
  }

  function homeView() {
    if (isMember()) return null;
    return (isAdmin() || isRoot()) ? document.getElementById('view-admin-dashboard') : document.getElementById('view-dashboard');
  }

  function homeHost() {
    var view = homeView();
    if (!view) return null;
    var host = document.getElementById('oxy-role-home');
    if (!host) {
      host = document.createElement('section');
      host.id = 'oxy-role-home';
      host.className = 'oxy-home';
      host.setAttribute('aria-labelledby', 'oxy-home-title');
    }
    if (host.parentNode !== view) view.insertBefore(host, view.firstChild);
    return host;
  }

  function greeting() {
    var h = new Date().getHours();
    return h < 12 ? 'Good morning' : h < 17 ? 'Good afternoon' : 'Good evening';
  }

  function setLegacyHidden(hidden) {
    var legacy = (isAdmin() || isRoot())
      ? [document.getElementById('admin-kpi-grid'), $('#view-admin-dashboard > .oxy-page-header')]
      : [document.getElementById('main-dash-stats-grid'), $('#view-dashboard > .flex.items-center.justify-end'), $('#view-dashboard > .oxy-page-header')];
    legacy.forEach(function (el) { if (el) el.classList.toggle('oxy-legacy-hidden', hidden); });
  }

  function trendHtml(t) {
    if (!t || !t.points || !t.points.length) return '';
    var max = Math.max.apply(null, t.points.map(function (p) { return Number(p.value) || 0; }).concat([0]));
    var total = t.points.reduce(function (s, p) { return s + (Number(p.value) || 0); }, 0);
    var fmt = function (v) { return fmtValue({ value: v, format: t.format }); };
    var bars = t.points.map(function (p) {
      var pct = max > 0 ? Math.max(4, Math.round((Number(p.value) || 0) / max * 100)) : 4;
      return '<div class="oxy-bar" title="' + esc(p.date + ': ' + fmt(p.value)) + '"><span class="oxy-bar-val">' + esc(fmt(p.value)) + '</span>' +
        '<span class="oxy-bar-fill' + (Number(p.value) ? '' : ' is-zero') + '" style="height:' + pct + '%"></span><span class="oxy-bar-label">' + esc(p.label) + '</span></div>';
    }).join('');
    var table = '<div class="oxy-sr-only"><table><caption>' + esc(t.title) + '</caption><tr><th>Date</th><th>Value</th></tr>' +
      t.points.map(function (p) { return '<tr><td>' + esc(p.date) + '</td><td>' + esc(fmt(p.value)) + '</td></tr>'; }).join('') + '</table></div>';
    return '<div class="oxy-card oxy-trend"><div class="oxy-card-head">' + icon('bar_chart') + '<h3>' + esc(t.title) + '</h3><span class="oxy-card-meta">Total ' + esc(fmt(total)) + '</span></div>' +
      '<div class="oxy-bars" aria-hidden="true">' + bars + '</div>' + table + '</div>';
  }

  function listsHtml(lists, reg) {
    return (lists || []).map(function (l) {
      var li = reg.lists.push(l) - 1;
      var rows = l.items.length ? l.items.map(function (it, i) {
        var key = li + ':' + i;
        var body = '<span class="oxy-list-title">' + esc(it.title) + '</span><span class="oxy-list-meta">' + esc(it.meta || '') + '</span>' +
          (it.status ? '<span class="oxy-sr-status status-' + esc(String(it.status).toLowerCase().replace(/[^a-z]+/g, '-')) + '">' + esc(it.status) + '</span>' : '');
        return it.open ? '<li><button type="button" class="oxy-list-row" data-oxy-item="' + key + '">' + body + '</button></li>' : '<li><div class="oxy-list-row">' + body + '</div></li>';
      }).join('') : '<li class="oxy-list-empty">' + icon('check_circle') + esc(l.empty) + '</li>';
      return '<div class="oxy-card"><div class="oxy-card-head">' + icon(l.icon) + '<h3>' + esc(l.title) + '</h3>' +
        (canOpen(l.link) ? '<button type="button" class="oxy-card-link" data-oxy-list="' + li + '">View all' + icon('chevron_right') + '</button>' : '') +
        '</div><ul class="oxy-list">' + rows + '</ul></div>';
    }).join('');
  }

  function branchesHtml(rows) {
    if (!rows || !rows.length) return '';
    var hasMoney = rows.some(function (r) { return r.collections !== null && r.collections !== undefined; });
    return '<div class="oxy-card oxy-branch-card"><div class="oxy-card-head">' + icon('apartment') + '<h3>Branch comparison</h3></div><div class="oxy-table-wrap"><table class="oxy-table">' +
      '<thead><tr><th scope="col">Branch</th><th scope="col">' + esc(term('member_plural', 'Members')) + '</th><th scope="col">Check-ins today</th>' + (hasMoney ? '<th scope="col">Collections this month</th>' : '') + '</tr></thead><tbody>' +
      rows.map(function (r) {
        return '<tr><th scope="row">' + esc(r.name) + ' <span class="oxy-muted">' + esc(r.code) + '</span></th><td>' + (r.members == null ? '—' : Number(r.members).toLocaleString()) + '</td><td>' +
          (r.checkins == null ? '—' : Number(r.checkins).toLocaleString()) + '</td>' + (hasMoney ? '<td>' + (r.collections == null ? '—' : esc(fmtValue({ value: r.collections, format: 'money' }))) + '</td>' : '') + '</tr>';
      }).join('') + '</tbody></table></div></div>';
  }

  function renderHome(host, d) {
    var reg = { lists: [] };
    var name = (d.user && d.user.name ? d.user.name.split(' ')[0] : '');
    var scope = d.scope && d.scope.label ? d.scope.label : d.scope && d.scope.branch && d.scope.branch !== 'all' ? 'Branch ' + d.scope.branch : 'All permitted branches';
    var when = new Date(d.generatedAt || Date.now());
    var alerts = [];
    var kpis = (d.kpis || []).map(function (k, i) {
      if (k.attention || ((k.tone === 'warning' || k.tone === 'danger') && k.format !== 'text' && k.value !== null && k.value !== undefined && Number(k.value) > 0)) {
        alerts.push({ k: k, i: i });
      }
      var inner = '<span class="oxy-kpi-top"><span class="oxy-kpi-label">' + esc(k.label) + '</span><span class="oxy-kpi-icon">' + icon(k.icon) + '</span></span>' +
        '<span class="oxy-kpi-value">' + esc(fmtValue(k)) + '</span><span class="oxy-kpi-hint">' + esc(k.hint || '') + '</span>';
      var label = esc(k.label + ': ' + fmtValue(k) + '. ' + (k.hint || ''));
      return canOpen(k.link)
        ? '<button type="button" class="oxy-kpi tone-' + esc(k.tone || 'default') + (k.format === 'text' ? ' is-text' : '') + '" data-oxy-kpi="' + i + '" aria-label="' + label + '">' + inner + '</button>'
        : '<div class="oxy-kpi is-static tone-' + esc(k.tone || 'default') + (k.format === 'text' ? ' is-text' : '') + '" role="group" aria-label="' + label + '">' + inner + '</div>';
    }).join('');
    var alertsHtml = alerts.length ? '<div class="oxy-home-alerts" role="region" aria-label="Needs attention">' +
      '<div class="oxy-home-alerts-head">' + icon('notification_important') + '<strong>Needs attention</strong><span>' + alerts.length + (alerts.length === 1 ? ' item' : ' items') + '</span></div>' +
      '<div class="oxy-home-alert-list">' + alerts.slice(0, 4).map(function (a) {
        var body = '<span class="oxy-alert-dot tone-' + esc(a.k.tone || 'warning') + '"></span>' + icon(a.k.icon) +
          '<span class="oxy-alert-text"><b>' + esc(a.k.label) + '</b><small>' + esc(fmtValue(a.k) + ' · ' + (a.k.hint || '')) + '</small></span>';
        return canOpen(a.k.link)
          ? '<button type="button" class="oxy-home-alert tone-' + esc(a.k.tone || 'warning') + '" data-oxy-alert="' + a.i + '">' + body + icon('chevron_right', 'oxy-alert-go') + '</button>'
          : '<div class="oxy-home-alert is-static tone-' + esc(a.k.tone || 'warning') + '">' + body + '</div>';
      }).join('') + '</div></div>' : '';
    var actions = (d.actions || []).map(function (a) {
      return '<button type="button" class="oxy-action" data-oxy-action="' + esc(a.key) + '">' + icon(a.icon) + '<span>' + esc(a.label) + '</span></button>';
    }).join('');
    host.innerHTML =
      '<div class="oxy-home-head"><div class="oxy-home-title-wrap"><span class="oxy-home-kicker">' + icon('space_dashboard') + 'Role workspace</span>' +
      '<h2 id="oxy-home-title">' + esc(greeting()) + (name ? ', ' + esc(name) : '') + '</h2>' +
      '<p><span class="oxy-role-chip">' + icon('verified_user') + esc(d.profile.label) + '</span> ' + esc(d.profile.description || '') + '</p></div>' +
      '<div class="oxy-home-meta"><span>' + icon('location_on') + esc(scope) + '</span><span>' + icon('schedule') + 'Updated ' + esc(when.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })) + '</span>' +
      '<button type="button" class="oxy-btn-ghost" data-oxy-refresh aria-label="Refresh dashboard">' + icon('refresh') + '<span>Refresh</span></button></div></div>' +
      alertsHtml +
      (actions ? '<div class="oxy-actions" role="toolbar" aria-label="Quick actions">' + actions + '</div>' : '') +
      (kpis ? '<div class="oxy-kpi-grid">' + kpis + '</div>' : '<div class="oxy-card oxy-list-empty">' + icon('info') + 'No dashboard figures are available for the permissions on your role. Ask an administrator if you expected to see data here.</div>') +
      '<div class="oxy-home-cols">' + trendHtml(d.trend) + listsHtml(d.lists, reg) + '</div>' + branchesHtml(d.branches);
    $$('[data-oxy-kpi]', host).forEach(function (b) { b.addEventListener('click', function () { openTarget(d.kpis[Number(b.getAttribute('data-oxy-kpi'))].link); }); });
    $$('[data-oxy-alert]', host).forEach(function (b) { b.addEventListener('click', function () { openTarget(d.kpis[Number(b.getAttribute('data-oxy-alert'))].link); }); });
    $$('[data-oxy-action]', host).forEach(function (b) { b.addEventListener('click', function () { runAction(b.getAttribute('data-oxy-action')); }); });
    $$('[data-oxy-list]', host).forEach(function (b) { b.addEventListener('click', function () { openTarget(reg.lists[Number(b.getAttribute('data-oxy-list'))].link); }); });
    $$('[data-oxy-item]', host).forEach(function (b) {
      b.addEventListener('click', function () { var p = b.getAttribute('data-oxy-item').split(':'); openTarget(reg.lists[Number(p[0])].items[Number(p[1])].open); });
    });
    var r = host.querySelector('[data-oxy-refresh]');
    if (r) r.addEventListener('click', function () { loadHome(true); });
  }

  function renderHomeState(host, kind, msg) {
    host.innerHTML = '<div class="oxy-card oxy-home-state' + (kind === 'error' ? ' is-error' : '') + '" role="' + (kind === 'error' ? 'alert' : 'status') + '">' +
      icon(kind === 'error' ? 'error' : 'progress_activity', kind === 'error' ? '' : 'oxy-spin') + '<span>' + esc(msg) + '</span>' +
      (kind === 'error' ? '<button type="button" class="oxy-btn-ghost" data-oxy-retry>' + icon('refresh') + '<span>Retry</span></button>' : '') + '</div>';
    var b = host.querySelector('[data-oxy-retry]');
    if (b) b.addEventListener('click', function () { loadHome(true); });
  }

  async function loadHome(force) {
    var host = homeHost();
    if (!host) return;
    var view = host.parentNode;
    if (!view || view.classList.contains('hidden')) return;
    var branch = st().activeBranchId || 'all';
    var fresh = HOME.data && HOME.branch === branch && Date.now() - HOME.at < 45000;
    if (!force && (fresh || HOME.loading)) {
      if (fresh) { if (!host.firstChild) renderHome(host, HOME.data); setLegacyHidden(true); }
      return;
    }
    var seq = ++HOME.seq;
    HOME.loading = true;
    if (!HOME.data || HOME.branch !== branch) renderHomeState(host, 'loading', 'Loading your dashboard…');
    try {
      var data = await api('/api/dashboard/home?branch=' + encodeURIComponent(branch));
      if (seq !== HOME.seq) return;
      HOME.data = data.home; HOME.at = Date.now(); HOME.branch = branch; HOME.error = null;
      renderHome(host, HOME.data);
      setLegacyHidden(true);
      removeDashboardAnalytics();
      updateBellBadge();
    } catch (e) {
      if (seq !== HOME.seq) return;
      HOME.error = e;
      if (e.status === 429) renderHomeState(host, 'error', 'The dashboard is refreshing too often. Please wait a moment and retry.');
      else renderHomeState(host, 'error', isRoot() ? 'The platform dashboard could not be loaded.' : 'Your dashboard could not be loaded. The figures below come from the last data sync.');
      if (!isRoot()) {
        setLegacyHidden(false);
        if (typeof window.oxyfitRenderDashboardAnalytics === 'function') window.oxyfitRenderDashboardAnalytics(false);
      }
    } finally {
      if (seq === HOME.seq) HOME.loading = false;
    }
  }
  window.oxyfitLoadRoleHome = loadHome;

  /* The role home is the single dashboard; Business Analytics stays available as its own page. */
  function removeDashboardAnalytics() {
    var a = document.getElementById('oxy-dash-analytics');
    if (a) a.remove();
  }
  window.oxyfitRoleHomeActive = function () { return !!homeView() && !HOME.error; };

  function resetForSession() {
    HOME.data = null; HOME.at = 0; HOME.branch = null;
    var host = document.getElementById('oxy-role-home');
    if (host) host.remove();
    setLegacyHidden(false);
  }

  /* =====================================================================
   * Hooks into app.js (global functions are wrapped, never replaced)
   * ===================================================================== */
  function wrap(name, after) {
    var orig = window[name];
    if (typeof orig !== 'function' || orig.__oxyShell) return;
    var fn = function () {
      var out = orig.apply(this, arguments);
      try { after.apply(this, arguments); } catch (e) { console.error('[Shell:' + name + ']', e); }
      return out;
    };
    fn.__oxyShell = true;
    window[name] = fn;
  }

  var lastUser = null;
  function onRoleChange() {
    var u = userKey();
    if (u !== lastUser) { lastUser = u; resetForSession(); applyRail(); }
    syncHeaderForRole();
    wireSearchInput('global-search-input', 'global-search-results-dropdown');
    wireSearchInput('mobile-search-input', 'mobile-search-dropdown');
    var inp = document.getElementById('global-search-input');
    if (inp) inp.setAttribute('placeholder', isMember() ? 'Search pages…' : 'Search records and pages…');
    var mob = document.getElementById('mobile-search-input');
    if (mob) mob.setAttribute('placeholder', 'Search…');
  }

  /* Appearance: light, dark or system. Stored in a cookie so the server renders <html data-theme> and the
   * page never flashes the other theme; the header button flips between light and dark. */
  var darkQuery = window.matchMedia('(prefers-color-scheme: dark)');
  function themeChoice() {
    var t = document.documentElement.getAttribute('data-theme');
    return t === 'dark' || t === 'system' ? t : 'light';
  }
  function themeIsDark() { var t = themeChoice(); return t === 'dark' || (t === 'system' && darkQuery.matches); }
  function syncThemeControls() {
    var dark = themeIsDark(), choice = themeChoice();
    var label = dark ? 'Switch to light theme' : 'Switch to dark theme';
    $$('[data-theme-toggle]').forEach(function (b) {
      b.setAttribute('aria-label', label);
      b.title = label;
      var ic = b.querySelector('.material-symbols-outlined');
      if (ic) ic.textContent = dark ? 'light_mode' : 'dark_mode';
    });
    $$('[data-theme-choice]').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-theme-choice') === choice ? 'true' : 'false'); });
  }
  function setTheme(choice) {
    document.documentElement.setAttribute('data-theme', choice);
    document.cookie = 'oxyfit_theme=' + choice + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
    syncThemeControls();
  }
  function setupTheme() {
    $$('[data-theme-toggle]').forEach(function (b) {
      b.addEventListener('click', function (e) { e.preventDefault(); setTheme(themeIsDark() ? 'light' : 'dark'); });
    });
    $$('[data-theme-choice]').forEach(function (b) {
      b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); setTheme(b.getAttribute('data-theme-choice')); });
    });
    if (darkQuery.addEventListener) darkQuery.addEventListener('change', syncThemeControls); else if (darkQuery.addListener) darkQuery.addListener(syncThemeControls);
    syncThemeControls();
  }

  function init() {
    if (!document.getElementById('app-wrapper')) return;
    setupTheme();
    setupHeader();
    setupRail();
    wrap('applyRolePermissions', function () { organizeSidebar(); onRoleChange(); });
    wrap('refreshMobileMoreSheet', groupMobileSheet);
    wrap('updateSidebarNavHighlight', updatePageContext);
    wrap('switchTab', function (tab) { if (tab === 'dashboard' || tab === 'admin-dashboard') loadHome(false); updatePageContext(); });
    wrap('renderDashboard', function () { loadHome(false); });
    wrap('renderAdminDashboard', function () { loadHome(false); });
    organizeSidebar();
    onRoleChange();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
