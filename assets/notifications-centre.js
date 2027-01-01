/*
 * ROOT > System Operations > Notifications & Alerts: product and service health, incidents, SMTP,
 * recipients, monitored products, delivery queue, templates, preferences and audit trail.
 * Also provides the per-form response notification settings dialog and the
 * #forms/submission/{formId}/{submissionId} deep link used by response emails.
 * Every action calls a ROOT-only API; nothing here is trusted for authorisation.
 */
(function () {
  'use strict';

  var TABS = [['overview', 'Overview', 'monitor_heart'], ['incidents', 'Incidents', 'emergency_home'], ['smtp', 'SMTP', 'mail'], ['recipients', 'Recipients', 'group'], ['products', 'Products', 'hub'],
    ['queue', 'Delivery queue', 'outbox'], ['templates', 'Templates', 'draft'], ['preferences', 'Preferences', 'tune'], ['audit', 'Audit', 'history']];
  var SEVERITIES = ['critical', 'high', 'medium', 'low', 'info'];
  var STATUSES = ['new', 'acknowledged', 'investigating', 'in_progress', 'resolved', 'closed', 'suppressed'];
  var ENVS = ['production', 'staging', 'qa', 'demo', 'development'];
  var CATEGORIES = ['application', 'database', 'security', 'module', 'infrastructure', 'availability', 'notification', 'deployment', 'integration', 'forms'];
  var ACTIONS = {
    acknowledge: { label: 'Acknowledge', from: ['new'] },
    investigate: { label: 'Investigating', from: ['new', 'acknowledged', 'in_progress'] },
    start: { label: 'In progress', from: ['new', 'acknowledged', 'investigating'] },
    resolve: { label: 'Resolve', from: ['new', 'acknowledged', 'investigating', 'in_progress', 'suppressed'], primary: true },
    suppress: { label: 'Suppress', from: ['new', 'acknowledged', 'investigating', 'in_progress'] },
    close: { label: 'Close', from: ['resolved', 'suppressed'] },
    reopen: { label: 'Reopen', from: ['resolved', 'closed', 'suppressed'] }
  };
  var state = { tab: 'overview', incidentQuery: { status: 'open', severity: '', product: '', environment: '', category: '', q: '', sort: 'lastSeen', dir: 'desc', offset: 0, limit: 25 }, queueQuery: { status: '', page: 1 }, deliveryPage: 1, auditPage: 1, templateKey: null, previewed: null };

  function esc(v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function label(v) {
    var s = String(v || '');
    if (s === 'qa') return 'QA';
    return s.replace(/_/g, ' ').replace(/^./, function (c) { return c.toUpperCase(); });
  }
  function when(v) {
    if (!v) return '—';
    var d = new Date(v);
    return isNaN(d.getTime()) ? esc(v) : esc(d.toLocaleString(undefined, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZoneName: 'short' }));
  }
  function ago(seconds) {
    if (seconds == null) return 'never';
    if (seconds < 90) return seconds + ' s ago';
    if (seconds < 5400) return Math.round(seconds / 60) + ' min ago';
    if (seconds < 172800) return Math.round(seconds / 3600) + ' h ago';
    return Math.round(seconds / 86400) + ' days ago';
  }
  function toast(msg, type) { if (typeof window.showToast === 'function') window.showToast(msg, type || 'info'); }
  function root() { return document.getElementById('alerts-centre-root'); }
  function statusBadge(s) {
    var cls = { healthy: 'green', resolved: 'green', closed: 'green', sent: 'green', accepted: 'green', degraded: 'amber', warning: 'amber', acknowledged: 'amber', investigating: 'amber', in_progress: 'amber', pending: 'amber', deferred: 'amber', sending: 'amber', queued: 'amber',
      critical: 'red', offline: 'red', failed: 'red', new: 'red', expired: 'red', high: 'red', medium: 'amber', low: 'blue', info: 'blue', unknown: 'purple', suppressed: 'purple', cancelled: 'purple' }[s] || 'blue';
    return '<span class="oxy-badge oxy-badge-' + cls + '">' + esc(label(s)) + '</span>';
  }
  function btn(text, attrs, cls) { return '<button type="button" class="oxy-btn ' + (cls || 'oxy-btn-secondary') + ' oxy-btn-sm" ' + (attrs || '') + '>' + esc(text) + '</button>'; }
  function loading() { return '<div class="oxy-loading p-6 text-xs text-slate-500" role="status">Loading…</div>'; }
  function empty(msg) { return '<div class="oxy-state p-6 text-center text-xs text-slate-500">' + esc(msg) + '</div>'; }
  function errorBox(msg) { return '<div class="oxy-state oxy-state-error p-4 text-xs" role="alert">' + esc(msg) + '</div>'; }
  function table(head, rows, emptyMsg) {
    if (!rows.length) return empty(emptyMsg || 'Nothing to show.');
    return '<div class="oxy-table-wrap"><table class="oxy-table"><thead><tr>' + head.map(function (h) { return '<th scope="col">' + esc(h) + '</th>'; }).join('') + '</tr></thead><tbody>' +
      rows.map(function (r) { return '<tr>' + r.map(function (c) { return '<td>' + c + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table></div>';
  }
  function pager(total, page, limit, action) {
    var pages = Math.max(1, Math.ceil(total / limit));
    if (pages <= 1) return '<div class="text-[11px] text-slate-500 mt-2">' + total + ' item(s)</div>';
    return '<div class="oxy-pager flex items-center gap-2 mt-2 text-[11px] text-slate-600"><span>' + total + ' item(s) · page ' + page + ' of ' + pages + '</span>' +
      btn('Previous', 'data-al-page="' + action + '" data-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '')) + btn('Next', 'data-al-page="' + action + '" data-page="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '')) + '</div>';
  }
  function field(lbl, inner, hint) { return '<div class="oxy-field"><label>' + esc(lbl) + '</label>' + inner + (hint ? '<span class="text-[10px] text-slate-500">' + esc(hint) + '</span>' : '') + '</div>'; }
  function input(name, value, type, extra) { return '<input class="oxy-input" name="' + name + '" type="' + (type || 'text') + '" value="' + esc(value == null ? '' : value) + '" ' + (extra || '') + '>'; }
  function select(name, options, value, extra) {
    return '<select class="oxy-select" name="' + name + '" ' + (extra || '') + '>' + options.map(function (o) {
      var v = Array.isArray(o) ? o[0] : o, l = Array.isArray(o) ? o[1] : label(o);
      return '<option value="' + esc(v) + '"' + (String(v) === String(value) ? ' selected' : '') + '>' + esc(l) + '</option>';
    }).join('') + '</select>';
  }
  function check(name, on, text) { return '<label class="flex items-center gap-2 text-xs text-slate-700"><input type="checkbox" name="' + name + '"' + (on ? ' checked' : '') + '> ' + esc(text) + '</label>'; }

  async function api(method, url, body) {
    var opts = { method: method };
    if (body !== undefined) opts.body = body;
    if (typeof window.platformApi === 'function') return window.platformApi(url, opts);
    var res = await fetch(url, { method: method, credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: body !== undefined ? JSON.stringify(body) : undefined });
    var data = {};
    try { data = await res.json(); } catch (e) { data = {}; }
    return { res: res, data: data };
  }
  async function confirmBox(title, message, danger) {
    if (typeof window.showLightbox !== 'function') return window.confirm(message);
    return !!(await window.showLightbox({ title: title, message: message, type: 'confirm', confirmText: 'Continue', danger: !!danger }));
  }
  async function promptBox(title, message, fields) {
    if (typeof window.showLightbox !== 'function') return null;
    return window.showLightbox({ title: title, message: message, type: 'prompt', isPrompt: true, fields: fields, confirmText: 'Continue' });
  }
  /** Sends a request; if the server asks for step-up authentication, asks for the ROOT password once and retries. */
  async function apiWithStepUp(method, url, body) {
    var r = await api(method, url, body);
    if (r.res.status === 403 && /Additional authentication required/i.test(r.data.error || '')) {
      var v = await promptBox('Confirm your identity', 'This change affects credentials. Re-enter your ROOT password to continue.', [{ name: 'confirmPassword', label: 'ROOT password', type: 'password', required: true }]);
      if (!v) return null;
      r = await api(method, url, Object.assign({}, body || {}, { confirmPassword: v.confirmPassword }));
    }
    return r;
  }

  function shell() {
    var el = root();
    if (!el) return;
    el.innerHTML = '<div class="oxy-alert-tabs" role="tablist" aria-label="Notifications and alerts">' + TABS.map(function (t) {
      return '<button type="button" role="tab" class="oxy-alert-tab' + (state.tab === t[0] ? ' is-active' : '') + '" aria-selected="' + (state.tab === t[0]) + '" data-al-tab="' + t[0] + '"><span class="material-symbols-outlined" aria-hidden="true">' + t[2] + '</span>' + esc(t[1]) + '</button>';
    }).join('') + '</div><div id="alerts-centre-body" class="mt-3" role="tabpanel"></div>';
  }
  function body() { return document.getElementById('alerts-centre-body'); }

  async function show(tab, opts) {
    state.tab = tab;
    shell();
    var b = body();
    b.innerHTML = loading();
    try {
      if (tab === 'overview') await renderOverview(b);
      else if (tab === 'incidents') { if (opts && opts.incident) await renderIncident(b, opts.incident); else await renderIncidents(b); }
      else if (tab === 'smtp') await renderSmtp(b);
      else if (tab === 'recipients') await renderRecipients(b);
      else if (tab === 'products') await renderProducts(b);
      else if (tab === 'queue') await renderQueue(b);
      else if (tab === 'templates') await renderTemplates(b);
      else if (tab === 'preferences') await renderPreferences(b);
      else if (tab === 'audit') await renderAudit(b);
    } catch (e) {
      b.innerHTML = errorBox('This view could not be loaded. Check your connection and try again.');
    }
  }

  // ----- Overview -----
  function healthCard(c, isProduct) {
    return '<div class="oxy-alert-card oxy-alert-' + esc(c.status) + '">' +
      '<div class="flex items-start justify-between gap-2"><div><div class="text-xs font-bold text-slate-900">' + esc(c.name) + '</div>' + (isProduct ? '<div class="text-[10px] text-slate-500">' + esc(label(c.environment)) + '</div>' : '') + '</div>' + statusBadge(c.status) + '</div>' +
      (c.detail ? '<p class="text-[11px] text-slate-600 mt-2">' + esc(c.detail) + '</p>' : '') +
      '<dl class="oxy-alert-dl">' +
      '<dt>Last check</dt><dd>' + when(c.lastCheckAt) + '</dd>' +
      '<dt>Last heartbeat</dt><dd>' + (isProduct ? esc(ago(c.heartbeatAgeSeconds)) : when(c.lastHeartbeatAt)) + '</dd>' +
      '<dt>Last incident</dt><dd>' + when(c.lastIncidentAt) + '</dd>' +
      '<dt>Unresolved</dt><dd>' + esc(c.openIncidents || 0) + '</dd>' +
      '<dt>Last notification</dt><dd>' + when(c.lastNotificationAt) + '</dd>' +
      '<dt>Response time</dt><dd>' + (c.responseMs != null ? esc(c.responseMs) + ' ms' : 'Not measured') + '</dd>' +
      '</dl>' + (isProduct && !c.hasSecret && c.product !== 'core' ? '<p class="text-[10px] text-amber-700 mt-2">No signing secret issued yet. Issue one under Products to start reporting.</p>' : '') + '</div>';
  }
  async function renderOverview(b) {
    var r = await api('GET', '/api/alerts/overview');
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load overview.'); return; }
    var d = r.data, smtp = d.smtp || {}, q = d.queue || {}, by = d.openBySeverity || {};
    var banner = '';
    if (smtp.status === 'pending_configuration') banner = '<div class="oxy-inline-msg oxy-alert-banner">SMTP is not configured yet. Incidents are still recorded here and notifications are queued (they expire if SMTP stays unavailable). ' + btn('Configure SMTP', 'data-al-tab="smtp"', 'oxy-btn-primary') + '</div>';
    else if (smtp.status === 'failing') banner = '<div class="oxy-inline-msg oxy-alert-banner oxy-alert-banner-red">SMTP delivery is failing: ' + esc(smtp.lastError || 'see SMTP tab') + '. Messages are queued and retried with backoff.</div>';
    else if (smtp.status === 'disabled') banner = '<div class="oxy-inline-msg oxy-alert-banner">Alert email sending is disabled. Incidents are recorded; nothing is sent until you enable sending.</div>';
    var prodByEnv = {};
    (d.products || []).forEach(function (p) { (prodByEnv[p.environment] = prodByEnv[p.environment] || []).push(p); });
    b.innerHTML = banner +
      '<div class="flex items-center justify-between gap-2 flex-wrap mt-2"><div class="text-[11px] text-slate-500">This installation reports as <strong>' + esc(label(d.environment)) + '</strong>. Updated ' + when(d.generatedAt) + '.' + (d.scheduler && d.scheduler.at ? ' Alert scheduler last ran ' + when(d.scheduler.at) + '.' : ' The alert scheduler has not run yet; schedule api/cron.php every minute.') + '</div>' +
      '<div class="flex gap-2">' + btn('Refresh', 'data-al-tab="overview"') + btn('Run checks now', 'data-al-run-checks') + '</div></div>' +
      '<div class="oxy-metric-grid mt-3">' + SEVERITIES.map(function (s) { return '<button type="button" class="oxy-metric text-left" data-al-filter-sev="' + s + '"><div class="oxy-metric-label">Open ' + s + '</div><div class="oxy-metric-value">' + esc(by[s] || 0) + '</div></button>'; }).join('') +
      '<div class="oxy-metric"><div class="oxy-metric-label">Queued notifications</div><div class="oxy-metric-value">' + esc((q.byStatus || {}).pending || 0) + '</div></div>' +
      '<div class="oxy-metric"><div class="oxy-metric-label">Accepted by SMTP (24 h)</div><div class="oxy-metric-value">' + esc((q.last24h || {}).accepted || 0) + '</div></div>' +
      '<div class="oxy-metric"><div class="oxy-metric-label">Delivery failures (24 h)</div><div class="oxy-metric-value">' + esc((q.last24h || {}).failed || 0) + '</div></div></div>' +
      '<h4 class="oxy-section-title mt-4">Platform services</h4><div class="oxy-alert-grid">' + (d.services || []).map(function (c) { return healthCard(c, false); }).join('') + '</div>' +
      Object.keys(prodByEnv).map(function (env) { return '<h4 class="oxy-section-title mt-4">Products · ' + esc(label(env)) + '</h4><div class="oxy-alert-grid">' + prodByEnv[env].map(function (c) { return healthCard(c, true); }).join('') + '</div>'; }).join('');
  }

  // ----- Incidents -----
  async function renderIncidents(b) {
    var q = state.incidentQuery;
    var params = new URLSearchParams();
    Object.keys(q).forEach(function (k) { if (q[k] !== '' && q[k] != null) params.set(k, q[k]); });
    var r = await api('GET', '/api/alerts/incidents?' + params.toString());
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load incidents.'); return; }
    var list = r.data.incidents || [];
    b.innerHTML = '<form class="oxy-form-grid" data-al-form="incident-filter">' +
      field('Status', select('status', [['open', 'Open (all unresolved)'], ['', 'Any status']].concat(STATUSES.map(function (s) { return [s, label(s)]; })), q.status)) +
      field('Severity', select('severity', [['', 'Any']].concat(SEVERITIES), q.severity)) +
      field('Product', input('product', q.product, 'text', 'placeholder="core, www, docs…"')) +
      field('Environment', select('environment', [['', 'Any']].concat(ENVS), q.environment)) +
      field('Category', select('category', [['', 'Any']].concat(CATEGORIES), q.category)) +
      field('Search', input('q', q.q, 'search', 'placeholder="ID, title, module…"')) +
      field('Sort', select('sort', [['lastSeen', 'Last seen'], ['firstSeen', 'First seen'], ['severity', 'Severity'], ['occurrences', 'Occurrences']], q.sort)) +
      '<div class="flex gap-2"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button>' + btn('Reset', 'data-al-reset-filter') + '</div></form>' +
      '<div class="mt-3">' + table(['Incident', 'Severity', 'Title', 'Product', 'Status', 'Count', 'Last seen', 'Email'], list.map(function (i) {
        return ['<button type="button" class="font-semibold text-red-700 hover:underline" data-al-incident="' + esc(i.id) + '">' + esc(i.id) + '</button>', statusBadge(i.severity), esc(i.title), esc(i.productKey) + '<div class="text-[10px] text-slate-500">' + esc(i.environment) + '</div>', statusBadge(i.status), esc(i.occurrenceCount), when(i.lastSeenAt), esc(label(i.notificationStatus || '—'))];
      }), 'No incidents match these filters.') + '</div>' + pager(r.data.total || 0, Math.floor(q.offset / q.limit) + 1, q.limit, 'incidents');
  }
  async function renderIncident(b, id) {
    var r = await api('GET', '/api/alerts/incidents/' + encodeURIComponent(id));
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Incident not found.'); return; }
    var i = r.data.incident;
    var acts = Object.keys(ACTIONS).filter(function (a) { return ACTIONS[a].from.indexOf(i.status) >= 0; }).map(function (a) { return btn(ACTIONS[a].label, 'data-al-act="' + a + '" data-id="' + esc(i.id) + '"', ACTIONS[a].primary ? 'oxy-btn-primary' : 'oxy-btn-secondary'); });
    acts.push(btn('Assign', 'data-al-act="assign" data-id="' + esc(i.id) + '"'), btn('Escalate', 'data-al-act="escalate" data-id="' + esc(i.id) + '"'), btn('Add note', 'data-al-act="note" data-id="' + esc(i.id) + '"'));
    var rows = [['Incident ID', esc(i.id)], ['Product', esc(i.productKey)], ['Environment', esc(label(i.environment))], ['Severity', statusBadge(i.severity)], ['Category', esc(label(i.category))], ['Module / component', esc([i.module, i.component].filter(Boolean).join(' / ') || '—')],
      ['Status', statusBadge(i.status)], ['First seen', when(i.firstSeenAt)], ['Last seen', when(i.lastSeenAt)], ['Occurrences', esc(i.occurrenceCount)], ['Detected by', esc(i.detectionSource || '—')], ['Error reference', esc(i.errorRef || '—')],
      ['Assigned to', esc(i.assignedTo || 'Unassigned')], ['Acknowledged', when(i.acknowledgedAt)], ['Escalation level', esc(i.escalationLevel || 0)], ['Notification', esc(label(i.notificationStatus || '—'))], ['Resolved', when(i.resolvedAt)], ['Resolution', esc(i.resolutionDetails || '—')]];
    b.innerHTML = '<div class="flex items-center justify-between gap-2 flex-wrap">' + btn('Back to incidents', 'data-al-tab="incidents"') + '<div class="flex gap-2 flex-wrap">' + acts.join('') + '</div></div>' +
      '<div class="oxy-card mt-3"><div class="oxy-card-title">' + esc(i.title) + '</div>' + (i.description ? '<p class="text-xs text-slate-700 whitespace-pre-wrap">' + esc(i.description) + '</p>' : '') +
      '<dl class="oxy-alert-dl oxy-alert-dl-wide mt-3">' + rows.map(function (x) { return '<dt>' + esc(x[0]) + '</dt><dd>' + x[1] + '</dd>'; }).join('') + '</dl>' +
      ((r.data.related || []).length ? '<p class="text-[11px] mt-2">Related incidents: ' + r.data.related.map(function (x) { return '<button type="button" class="text-red-700 hover:underline" data-al-incident="' + esc(x) + '">' + esc(x) + '</button>'; }).join(', ') + '</p>' : '') + '</div>' +
      '<h4 class="oxy-section-title mt-4">History</h4>' + table(['When', 'Event', 'Details', 'By'], (r.data.history || []).map(function (h) { return [when(h.createdAt), esc(label(h.eventType)), esc(h.message), esc(h.actor || 'system')]; }), 'No history yet.') +
      '<h4 class="oxy-section-title mt-4">Notifications</h4>' + table(['Queued', 'Template', 'To', 'Status', 'Attempts', 'Last error'], (r.data.queue || []).map(function (m) { return [when(m.createdAt), esc(m.templateKey || '—'), esc(m.recipient), statusBadge(m.status), esc(m.attempts), esc(m.lastError || '—')]; }), 'No notification was queued for this incident (dashboard-only, below the confirmation threshold, suppressed, or outside the notified environments).');
  }
  async function incidentAction(action, id) {
    var data = {};
    if (action === 'resolve') { var v = await promptBox('Resolve incident', 'Describe the fix or the reason this is resolved.', [{ name: 'resolution', label: 'Resolution details', type: 'textarea', required: true }]); if (!v) return; data.resolution = v.resolution; }
    else if (action === 'suppress') { var s = await promptBox('Suppress notifications', 'Repeat occurrences are still counted but no email is sent.', [{ name: 'hours', label: 'Suppress for (hours)', type: 'number', value: '24', required: true }]); if (!s) return; data.hours = Number(s.hours); }
    else if (action === 'assign') { var a = await promptBox('Assign incident', '', [{ name: 'assignedTo', label: 'Owner (name or username)', required: true }]); if (!a) return; data.assignedTo = a.assignedTo; }
    else if (action === 'note') { var n = await promptBox('Add note', '', [{ name: 'note', label: 'Note', type: 'textarea', required: true }]); if (!n) return; data.note = n.note; }
    else if (action === 'escalate') { if (!(await confirmBox('Escalate incident', 'Escalation recipients will be notified now. Continue?'))) return; }
    else if (action === 'close') { if (!(await confirmBox('Close incident', 'Closing removes the incident from active views. Continue?'))) return; }
    var r = await api('POST', '/api/alerts/incidents/' + encodeURIComponent(id) + '/' + action, data);
    if (!r.res.ok) { toast(r.data.error || 'Action failed.', 'error'); return; }
    toast('Incident updated.', 'success');
    show('incidents', { incident: id });
  }

  // ----- SMTP -----
  async function renderSmtp(b) {
    var r = await api('GET', '/api/alerts/smtp');
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load SMTP settings.'); return; }
    var s = r.data.smtp, st = r.data.stats || {};
    b.innerHTML = '<div class="oxy-alert-two">' +
      '<form class="oxy-card" data-al-form="smtp" autocomplete="off"><div class="oxy-card-title">Alert mail server <span>' + statusBadge(s.status) + '</span></div>' +
      '<div class="oxy-form-grid">' +
      field('SMTP host', input('host', s.host, 'text', 'required')) + field('Port', input('port', s.port, 'number', 'min="1" max="65535" required')) +
      field('Encryption', select('encryption', [['ssl', 'SSL/TLS (implicit, usually 465)'], ['tls', 'STARTTLS (usually 587)'], ['none', 'None (not recommended)']], s.encryption)) +
      field('Authentication', check('authEnabled', !!Number(s.authEnabled), 'Server requires authentication')) +
      field('Username', input('username', s.username, 'text', 'autocomplete="off"')) +
      field('Password', '<input class="oxy-input" name="smtpPassword" type="password" autocomplete="new-password" placeholder="' + (s.hasPassword ? 'Stored securely. Type to replace.' : 'Not set') + '">', s.hasPassword ? 'The saved password is never shown. Leave blank to keep it.' : 'Stored encrypted; never displayed after saving.') +
      field('Sender name', input('fromName', s.fromName, 'text', 'required')) + field('Sender address', input('fromEmail', s.fromEmail, 'email', 'required')) + field('Reply-to', input('replyTo', s.replyTo, 'email', 'required')) +
      field('Timeout (s)', input('timeoutSeconds', s.timeoutSeconds, 'number', 'min="3" max="60"')) + field('Max attempts', input('maxAttempts', s.maxAttempts, 'number', 'min="1" max="10"')) +
      field('Retry base (s)', input('retryBaseSeconds', s.retryBaseSeconds, 'number', 'min="15" max="3600"')) + field('Keep queue history (days)', input('queueRetentionDays', s.queueRetentionDays, 'number', 'min="1" max="365"')) +
      '</div>' + (s.hasPassword ? '<div class="mt-2">' + check('clearPassword', false, 'Remove the stored password') + '</div>' : '') +
      '<div class="flex gap-2 flex-wrap mt-3"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save settings</button>' + btn('Test connection', 'data-al-smtp="test-connection"') + btn('Validate sender', 'data-al-smtp="validate-sender"') + btn('Send test email', 'data-al-smtp="test-email"') +
      btn(Number(s.sendingDisabled) ? 'Enable sending' : 'Disable sending', 'data-al-smtp-toggle="' + (Number(s.sendingDisabled) ? '1' : '0') + '"') + '</div>' +
      '<p class="text-[10px] text-slate-500 mt-2">The sender address must be an address the authenticated account is allowed to send as. Use “Validate sender” to check; OxyFit never substitutes the login username as the sender.</p></form>' +
      '<div class="oxy-card"><div class="oxy-card-title">Status</div><dl class="oxy-alert-dl oxy-alert-dl-wide">' +
      '<dt>State</dt><dd>' + statusBadge(s.status) + '</dd><dt>Ready to send</dt><dd>' + (s.ready ? 'Yes' : 'No') + '</dd><dt>Last connection check</dt><dd>' + when(s.lastVerifiedAt) + '</dd><dt>Sender verified</dt><dd>' + when(s.senderVerifiedAt) + '</dd>' +
      '<dt>Last success</dt><dd>' + when(s.lastOkAt) + '</dd><dt>Last failure</dt><dd>' + when(s.lastFailAt) + '</dd><dt>Last error</dt><dd>' + esc(s.lastError || '—') + '</dd>' +
      '<dt>Queued</dt><dd>' + esc((st.byStatus || {}).pending || 0) + '</dd><dt>Accepted (24 h)</dt><dd>' + esc((st.last24h || {}).accepted || 0) + '</dd><dt>Failed (24 h)</dt><dd>' + esc((st.last24h || {}).failed || 0) + '</dd><dt>Oldest queued</dt><dd>' + when(st.oldestPendingAt) + '</dd></dl>' +
      '<div id="al-smtp-result" class="mt-3" aria-live="polite"></div><p class="text-[10px] text-slate-500 mt-3">“Accepted” means the mail server took the message. Confirm arrival in the mailbox; acceptance is not proof of inbox delivery.</p></div></div>';
  }
  async function saveSmtp(form) {
    var f = form.elements, body = {};
    ['host', 'encryption', 'username', 'fromName', 'fromEmail', 'replyTo'].forEach(function (k) { body[k] = f[k].value.trim(); });
    ['port', 'timeoutSeconds', 'maxAttempts', 'retryBaseSeconds', 'queueRetentionDays'].forEach(function (k) { body[k] = Number(f[k].value); });
    body.authEnabled = f.authEnabled.checked;
    if (f.smtpPassword.value) body.smtpPassword = f.smtpPassword.value;
    if (f.clearPassword && f.clearPassword.checked) {
      if (!(await confirmBox('Remove password', 'Alert email will stop until a new password is saved. Continue?', true))) return;
      body.clearPassword = true;
    }
    var r = await apiWithStepUp('PUT', '/api/alerts/smtp', body);
    if (!r) return;
    f.smtpPassword.value = '';
    if (!r.res.ok) { toast(r.data.error || 'Could not save SMTP settings.', 'error'); return; }
    toast('SMTP settings saved. Run a connection test to verify.', 'success');
    show('smtp');
  }
  async function smtpAction(kind) {
    var payload = {};
    if (kind === 'test-email') {
      var v = await promptBox('Send test email', 'Leave blank to send to the configured global recipients.', [{ name: 'to', label: 'Recipient (optional)', type: 'email' }]);
      if (!v) return;
      if (v.to) payload.to = [v.to];
    }
    var out = document.getElementById('al-smtp-result');
    if (out) out.innerHTML = loading();
    var r = await api('POST', '/api/alerts/smtp/' + kind, payload);
    var d = r.data || {};
    var msg = d.ok ? (d.note || d.message || 'Success.') : ((d.kind ? label(d.kind) + ': ' : '') + (d.error || 'The check failed.') + (d.hint ? ' ' + d.hint : ''));
    toast(d.ok ? 'SMTP check passed.' : 'SMTP check failed.', d.ok ? 'success' : 'error');
    if (state.tab !== 'smtp') return;
    await renderSmtp(body());
    out = document.getElementById('al-smtp-result');
    if (out) out.innerHTML = '<div class="oxy-state ' + (d.ok ? 'oxy-state-success' : 'oxy-state-error') + ' p-3 text-xs" role="status">' + esc(msg) + '</div>';
  }

  // ----- Recipients -----
  async function renderRecipients(b) {
    var r = await api('GET', '/api/alerts/recipients');
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load recipients.'); return; }
    var list = r.data.recipients || [];
    b.innerHTML = '<form class="oxy-card" data-al-form="recipient"><div class="oxy-card-title">Add recipient</div><div class="oxy-form-grid">' +
      field('Email', input('email', '', 'email', 'required')) + field('Name', input('name', '')) + field('Type', select('recipientType', ['TO', 'CC', 'BCC'], 'TO')) +
      field('Applies to', select('scope', [['global', 'All alerts'], ['severity', 'A severity'], ['product', 'A product'], ['environment', 'An environment'], ['category', 'A category'], ['escalation', 'Escalations only'], ['group', 'A named group']], 'global')) +
      field('Scope value', input('scopeValue', '', 'text', 'placeholder="e.g. critical, www, production"'), 'Needed for severity, product, environment or category.') + field('Group name', input('groupName', '')) +
      '<div><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Add</button></div></div></form>' +
      '<div class="mt-3">' + table(['Email', 'Type', 'Applies to', 'Group', 'Enabled', 'Verified', ''], list.map(function (x) {
        return [esc(x.email) + (x.name ? '<div class="text-[10px] text-slate-500">' + esc(x.name) + '</div>' : ''), esc(x.recipientType), esc(label(x.scope)) + (x.scopeValue ? ': ' + esc(x.scopeValue) : ''), esc(x.groupName || '—'),
          Number(x.enabled) ? '<span class="oxy-badge oxy-badge-green">On</span>' : '<span class="oxy-badge oxy-badge-purple">Off</span>', x.verifiedAt ? when(x.verifiedAt) : 'Not verified',
          '<div class="oxy-row-actions flex gap-1 flex-wrap">' + btn(Number(x.enabled) ? 'Disable' : 'Enable', 'data-al-rcpt-toggle="' + esc(x.id) + '"') + btn('Edit', 'data-al-rcpt-edit="' + esc(x.id) + '"') + btn('Send verification', 'data-al-rcpt-verify="' + esc(x.id) + '"') + btn('Remove', 'data-al-rcpt-del="' + esc(x.id) + '"', 'oxy-btn-danger') + '</div>'];
      }), 'No recipients. Alerts are recorded but nobody will be emailed.') + '</div>';
    state.recipients = list;
  }
  function recipientPayload(x) { return { email: x.email, name: x.name || '', recipientType: x.recipientType, scope: x.scope, scopeValue: x.scopeValue || '', groupName: x.groupName || '', enabled: !!Number(x.enabled) }; }

  // ----- Products -----
  async function renderProducts(b) {
    var r = await api('GET', '/api/alerts/products');
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load products.'); return; }
    state.products = r.data.products || [];
    b.innerHTML = '<form class="oxy-card" data-al-form="product"><div class="oxy-card-title">Register a product or environment</div><div class="oxy-form-grid">' +
      field('Product key', input('productKey', '', 'text', 'required pattern="[a-z0-9_-]{2,40}" placeholder="www"')) + field('Name', input('name', '')) + field('Environment', select('environment', ENVS, 'production')) +
      field('Heartbeat every (s)', input('expectedHeartbeatSeconds', 600, 'number', 'min="60" max="86400"')) + '<div><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Register</button></div></div></form>' +
      '<div class="mt-3">' + table(['Product', 'Environment', 'Heartbeat', 'Last heartbeat', 'Status', 'Secret', ''], state.products.map(function (p) {
        return [esc(p.name) + '<div class="text-[10px] text-slate-500">' + esc(p.productKey) + '</div>', esc(label(p.environment)), 'every ' + esc(Math.round(p.expectedHeartbeatSeconds / 60)) + ' min', when(p.lastHeartbeatAt), statusBadge(p.lastStatus || 'unknown'), p.hasSecret ? 'Issued' : 'Not issued',
          '<div class="oxy-row-actions flex gap-1 flex-wrap">' + btn(Number(p.enabled) ? 'Disable' : 'Enable', 'data-al-prod-toggle="' + esc(p.id) + '"') + btn('Edit', 'data-al-prod-edit="' + esc(p.id) + '"') + btn(p.hasSecret ? 'Rotate secret' : 'Issue secret', 'data-al-prod-secret="' + esc(p.id) + '"') + '</div>'];
      }), 'No products registered.') + '</div>' +
      '<div class="oxy-card mt-3 text-[11px] text-slate-600"><div class="oxy-card-title">Connecting a product</div>Products report to <code>POST /api/alerts/ingest</code> with headers <code>X-OxyFit-Product</code>, <code>X-OxyFit-Environment</code>, <code>X-OxyFit-Timestamp</code> (Unix seconds), <code>X-OxyFit-Nonce</code> (16–64 characters, single use) and <code>X-OxyFit-Signature</code> = HMAC-SHA256(secret, timestamp + "\\n" + nonce + "\\n" + product + "\\n" + environment + "\\n" + SHA-256(body)). Requests older than 5 minutes, reused nonces and bodies over 64 KB are rejected. The WWW, Docs and Legal sites include a ready-made reporter (<code>_alert_client.php</code>); see docs/ALERTING_AND_NOTIFICATIONS.md.</div>';
  }
  async function rotateSecret(id) {
    var p = (state.products || []).find(function (x) { return x.id === id; });
    if (!p) return;
    if (p.hasSecret && !(await confirmBox('Rotate signing secret', 'The current secret stops working immediately. ' + p.name + ' (' + p.environment + ') will be rejected until it is updated with the new secret. Continue?', true))) return;
    var r = await apiWithStepUp('POST', '/api/alerts/products/' + encodeURIComponent(id) + '/rotate-secret', {});
    if (!r) return;
    if (!r.res.ok) { toast(r.data.error || 'Could not issue a secret.', 'error'); return; }
    var s = r.data.issued || {};
    if (typeof window.showLightbox === 'function') {
      await window.showLightbox({ title: 'Signing secret issued', type: 'warning', wide: true, html: '<p class="text-xs mb-2">Copy this secret into the product configuration for <strong>' + esc(s.productKey) + '</strong> (' + esc(s.environment) + '). It is shown only once and cannot be retrieved later.</p><input class="oxy-input font-mono" readonly value="' + esc(s.secret) + '" onclick="this.select()" aria-label="Signing secret">', confirmText: 'I have stored it' });
    }
    show('products');
  }

  // ----- Queue -----
  async function renderQueue(b) {
    var q = state.queueQuery;
    var r = await api('GET', '/api/alerts/queue?status=' + encodeURIComponent(q.status) + '&page=' + q.page + '&limit=25');
    var d = await api('GET', '/api/alerts/deliveries?page=' + state.deliveryPage + '&limit=25');
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load the queue.'); return; }
    var st = r.data.stats || {};
    b.innerHTML = '<div class="flex items-end justify-between gap-2 flex-wrap"><form class="oxy-form-grid" data-al-form="queue-filter" style="max-width:420px">' + field('Status', select('status', [['', 'Any']].concat(['pending', 'sending', 'sent', 'failed', 'expired', 'cancelled']), q.status)) + '<div><button type="submit" class="oxy-btn oxy-btn-secondary oxy-btn-sm">Filter</button></div></form>' +
      '<div class="flex gap-2">' + btn('Process queue now', 'data-al-process-queue', 'oxy-btn-primary') + '</div></div>' +
      '<div class="text-[11px] text-slate-500 mt-2">' + Object.keys(st.byStatus || {}).map(function (k) { return esc(label(k)) + ': ' + esc(st.byStatus[k]); }).join(' · ') + '</div>' +
      '<div class="mt-2">' + table(['Queued', 'Category', 'To', 'Subject', 'Status', 'Attempts', 'Next retry', 'Last error', ''], (r.data.items || []).map(function (m) {
        var acts = (m.status === 'pending' ? btn('Cancel', 'data-al-queue="cancel" data-id="' + esc(m.id) + '"') : '') + (['failed', 'expired', 'cancelled'].indexOf(m.status) >= 0 ? btn('Retry', 'data-al-queue="retry" data-id="' + esc(m.id) + '"') : '');
        return [when(m.createdAt), esc(label(m.category)), esc(m.recipient) + ((m.cc || []).length ? '<div class="text-[10px] text-slate-500">cc ' + esc(m.cc.join(', ')) + '</div>' : '') + ((m.bcc || []).length ? '<div class="text-[10px] text-slate-500">bcc ' + m.bcc.length + '</div>' : ''), esc(m.subject), statusBadge(m.status), esc(m.attempts + '/' + m.maxAttempts), when(m.nextRetryAt), esc(m.lastError || '—'), acts];
      }), 'The queue is empty.') + '</div>' + pager(r.data.total || 0, q.page, 25, 'queue') +
      '<h4 class="oxy-section-title mt-4">Delivery attempts</h4>' + (d.res.ok ? table(['When', 'Recipient', 'Result', 'SMTP code', 'Error'], (d.data.items || []).map(function (x) { return [when(x.attemptedAt), esc(x.recipient), statusBadge(x.status), esc(x.smtpCode || '—'), esc(x.error || '—')]; }), 'No delivery attempts yet.') + pager(d.data.total || 0, state.deliveryPage, 25, 'deliveries') : errorBox('Unable to load delivery attempts.'));
  }

  // ----- Templates -----
  async function renderTemplates(b) {
    var r = await api('GET', '/api/alerts/templates');
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load templates.'); return; }
    var list = r.data.templates || [];
    state.templates = list;
    var cur = list.find(function (t) { return t.key === state.templateKey; }) || list[0];
    state.templateKey = cur ? cur.key : null;
    state.previewed = null;
    b.innerHTML = '<div class="oxy-alert-two"><div class="oxy-card oxy-scroll-y" style="max-height:640px"><div class="oxy-card-title">Templates (' + list.length + ')</div><ul class="space-y-1">' + list.map(function (t) {
      return '<li><button type="button" class="oxy-alert-list-item' + (cur && t.key === cur.key ? ' is-active' : '') + '" data-al-template="' + esc(t.key) + '">' + esc(t.name) + (t.customised ? ' <span class="oxy-badge oxy-badge-purple">Customised</span>' : '') + '<div class="text-[10px] text-slate-500">' + esc(t.group === 'business' ? 'Business notification' : 'Operational alert') + '</div></button></li>';
    }).join('') + '</ul></div>' + (cur ? '<form class="oxy-card" data-al-form="template"><div class="oxy-card-title">' + esc(cur.name) + '</div>' +
      field('Subject', input('subject', cur.subject, 'text', 'maxlength="200" required'), 'Variables such as {{incidentId}}, {{productName}}, {{environment}}, {{severityLabel}}, {{title}} are filled in when sent. Do not put sensitive data in subjects.') +
      field('Introduction', '<textarea class="oxy-textarea" name="intro" maxlength="2000" required>' + esc(cur.intro) + '</textarea>', 'Plain text. Incident details, branding, the ROOT link and the plain-text version are added automatically.') +
      '<div class="flex gap-2 flex-wrap mt-3">' + btn('Preview', 'data-al-template-preview') + '<button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm" id="al-template-save" disabled>Save (preview first)</button>' + (cur.customised ? btn('Reset to default', 'data-al-template-reset', 'oxy-btn-danger') : '') + '</div>' +
      '<div id="al-template-preview" class="mt-3"></div></form>' : empty('No templates.')) + '</div>';
  }
  function templateDraft() {
    var f = document.querySelector('[data-al-form="template"]');
    return f ? { subject: f.elements.subject.value, intro: f.elements.intro.value } : null;
  }
  async function previewTemplate() {
    var draft = templateDraft();
    if (!draft) return;
    var out = document.getElementById('al-template-preview');
    out.innerHTML = loading();
    var r = await api('POST', '/api/alerts/templates/' + encodeURIComponent(state.templateKey) + '/preview', draft);
    if (!r.res.ok) { out.innerHTML = errorBox(r.data.error || 'Preview failed.'); return; }
    var p = r.data.preview;
    state.previewed = JSON.stringify(draft);
    out.innerHTML = '<div class="text-[11px] text-slate-600 mb-1"><strong>Subject:</strong> ' + esc(p.subject) + '</div><iframe title="Email preview" sandbox="" class="oxy-alert-preview"></iframe><details class="mt-2"><summary class="text-[11px] cursor-pointer">Plain-text version</summary><pre class="text-[10px] whitespace-pre-wrap bg-slate-50 p-2 rounded">' + esc(p.text) + '</pre></details>';
    out.querySelector('iframe').srcdoc = p.html;
    var save = document.getElementById('al-template-save');
    if (save) { save.disabled = false; save.textContent = 'Save template'; }
  }

  // ----- Preferences -----
  async function renderPreferences(b) {
    var r = await api('GET', '/api/alerts/preferences');
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load preferences.'); return; }
    var p = r.data.preferences, rules = r.data.rules || [];
    state.policy = p;
    var sevRows = SEVERITIES.map(function (s) {
      var c = p.severities[s] || {};
      var modes = s === 'critical' ? [['immediate', 'Immediately (always)']] : [['immediate', 'Immediately'], ['confirm', 'After repeated occurrences'], ['digest', 'Daily digest'], ['dashboard', 'Dashboard only']];
      return [statusBadge(s), select('sev_' + s + '_mode', modes, c.mode), input('sev_' + s + '_confirmCount', c.confirmCount, 'number', 'min="1" max="1000" aria-label="Occurrences before email"'), input('sev_' + s + '_cooldownMinutes', c.cooldownMinutes, 'number', 'min="0" max="10080" aria-label="Cooldown minutes"'), input('sev_' + s + '_escalateAfterMinutes', c.escalateAfterMinutes, 'number', 'min="0" max="10080" aria-label="Escalate after minutes"')];
    });
    var t = p.thresholds || {};
    b.innerHTML = '<form data-al-form="preferences" class="space-y-3">' +
      '<div class="oxy-card"><div class="oxy-card-title">General</div><div class="flex flex-wrap gap-4">' + check('globalEnabled', p.globalEnabled, 'Alert emails enabled') + check('recoveryNotifications', p.recoveryNotifications, 'Recovery notifications') + check('deploymentNotifications', p.deploymentNotifications, 'Deployment notifications') + check('formResponseNotifications', p.formResponseNotifications, 'Form response emails (platform-wide)') + '</div>' +
      '<div class="mt-3 text-[11px] font-semibold text-slate-700">Environments that send email</div><div class="flex flex-wrap gap-4 mt-1">' + ENVS.map(function (e) { return check('env_' + e, p.environments[e], label(e)); }).join('') + '</div><p class="text-[10px] text-slate-500 mt-1">Other environments still record incidents. Demo and QA alerts are never sent unless enabled here, and never to recipients scoped to another environment.</p>' +
      '<div class="mt-3 text-[11px] font-semibold text-slate-700">Categories that send email</div><div class="flex flex-wrap gap-4 mt-1">' + CATEGORIES.map(function (c) { return check('cat_' + c, p.categories[c], label(c)); }).join('') + '</div>' +
      '<div class="mt-3 text-[11px] font-semibold text-slate-700">Products that send email</div><div class="flex flex-wrap gap-4 mt-1">' + Object.keys(p.products || {}).map(function (k) { return check('prod_' + k, p.products[k], k); }).join('') + '</div></div>' +
      '<div class="oxy-card"><div class="oxy-card-title">Severity rules</div>' + table(['Severity', 'When to email', 'Occurrences before email', 'Cooldown (min)', 'Escalate after (min, 0 = never)'], sevRows) + '</div>' +
      '<div class="oxy-card"><div class="oxy-card-title">Escalation, digests and quiet hours</div><div class="oxy-form-grid">' +
      field('Escalation', check('escEnabled', p.escalation.enabled, 'Escalate unacknowledged incidents')) + field('Max escalation levels', input('escMax', p.escalation.maxLevels, 'number', 'min="1" max="10"')) +
      field('Daily digest', check('dailyEnabled', p.dailyDigest.enabled, 'Send daily summary')) + field('Daily at hour (0–23)', input('dailyHour', p.dailyDigest.hour, 'number', 'min="0" max="23"')) +
      field('Weekly summary', check('weeklyEnabled', p.weeklySummary.enabled, 'Send weekly summary')) + field('Weekly on', select('weeklyDay', [[1, 'Monday'], [2, 'Tuesday'], [3, 'Wednesday'], [4, 'Thursday'], [5, 'Friday'], [6, 'Saturday'], [7, 'Sunday']], p.weeklySummary.weekday)) + field('Weekly at hour', input('weeklyHour', p.weeklySummary.hour, 'number', 'min="0" max="23"')) +
      field('Quiet hours', check('quietEnabled', p.quietHours.enabled, 'Delay non-critical email')) + field('Quiet from', input('quietStart', p.quietHours.start, 'time')) + field('Quiet until', input('quietEnd', p.quietHours.end, 'time')) +
      '</div><p class="text-[10px] text-slate-500 mt-1">Critical incidents ignore quiet hours. Times use the server time zone.</p></div>' +
      '<div class="oxy-card"><div class="oxy-card-title">Detection thresholds</div><div class="oxy-form-grid">' +
      field('Disk warning %', input('th_diskWarnPercent', t.diskWarnPercent, 'number')) + field('Disk critical %', input('th_diskCriticalPercent', t.diskCriticalPercent, 'number')) + field('Queue backlog', input('th_queueBacklog', t.queueBacklog, 'number')) +
      field('Notification delay (min)', input('th_notificationDelayMinutes', t.notificationDelayMinutes, 'number')) + field('TLS warning (days)', input('th_tlsWarnDays', t.tlsWarnDays, 'number')) + field('Cron stale after (min)', input('th_cronStaleMinutes', t.cronStaleMinutes, 'number')) + field('Slow database (ms)', input('th_slowDbMs', t.slowDbMs, 'number')) + '</div></div>' +
      '<div class="oxy-card"><div class="oxy-card-title">Maintenance windows and suppression rules</div>' +
      field('Maintenance windows (one per line: start ISO time | end ISO time | products comma-separated or blank for all | note)', '<textarea class="oxy-textarea" name="maintenance">' + esc((p.maintenanceWindows || []).map(function (w) { return [w.start, w.end, (w.products || []).join(','), w.note || ''].join(' | '); }).join('\n')) + '</textarea>', 'Non-critical alerts for the listed products are recorded but not emailed during a window.') +
      field('Suppression rules (one per line: product | category | title contains | until ISO time or blank)', '<textarea class="oxy-textarea" name="suppression">' + esc((p.suppressionRules || []).map(function (s) { return [s.product, s.category, s.titleContains, s.until].join(' | '); }).join('\n')) + '</textarea>', 'Matching incidents are recorded and marked suppressed; no email is sent.') + '</div>' +
      '<div class="flex gap-2"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save preferences</button></div></form>' +
      '<div class="oxy-card mt-3"><div class="oxy-card-title">Detection rules</div>' + table(['Rule', 'Category', 'Severity', 'Threshold', 'Window (s)', 'Enabled', ''], rules.map(function (x) {
        return [esc(x.name) + '<div class="text-[10px] text-slate-500">' + esc(x.ruleKey) + '</div>', esc(label(x.category)), statusBadge(x.severity), esc(x.threshold), esc(x.window), x.enabled ? 'Yes' : 'No', btn('Edit', 'data-al-rule="' + esc(x.ruleKey) + '"')];
      })) + '</div>';
    state.rules = rules;
  }
  function parseLines(text, keys) {
    return String(text || '').split('\n').map(function (l) { return l.trim(); }).filter(Boolean).map(function (l) {
      var parts = l.split('|').map(function (x) { return x.trim(); }), o = {};
      keys.forEach(function (k, i) { o[k] = parts[i] || ''; });
      return o;
    });
  }
  async function savePreferences(form) {
    var f = form.elements, p = state.policy, body = { environments: {}, categories: {}, products: {}, severities: {}, thresholds: {} };
    ['globalEnabled', 'recoveryNotifications', 'deploymentNotifications', 'formResponseNotifications'].forEach(function (k) { body[k] = f[k].checked; });
    ENVS.forEach(function (e) { body.environments[e] = f['env_' + e].checked; });
    CATEGORIES.forEach(function (c) { body.categories[c] = f['cat_' + c].checked; });
    Object.keys(p.products || {}).forEach(function (k) { body.products[k] = f['prod_' + k].checked; });
    SEVERITIES.forEach(function (s) { body.severities[s] = { mode: f['sev_' + s + '_mode'].value, confirmCount: Number(f['sev_' + s + '_confirmCount'].value), cooldownMinutes: Number(f['sev_' + s + '_cooldownMinutes'].value), escalateAfterMinutes: Number(f['sev_' + s + '_escalateAfterMinutes'].value) }; });
    body.escalation = { enabled: f.escEnabled.checked, maxLevels: Number(f.escMax.value) };
    body.dailyDigest = { enabled: f.dailyEnabled.checked, hour: Number(f.dailyHour.value) };
    body.weeklySummary = { enabled: f.weeklyEnabled.checked, weekday: Number(f.weeklyDay.value), hour: Number(f.weeklyHour.value) };
    body.quietHours = { enabled: f.quietEnabled.checked, start: f.quietStart.value, end: f.quietEnd.value };
    Object.keys(p.thresholds || {}).forEach(function (k) { body.thresholds[k] = Number(f['th_' + k].value); });
    body.maintenanceWindows = parseLines(f.maintenance.value, ['start', 'end', 'products', 'note']).map(function (w) { w.products = w.products ? w.products.split(',').map(function (x) { return x.trim(); }).filter(Boolean) : []; return w; });
    body.suppressionRules = parseLines(f.suppression.value, ['product', 'category', 'titleContains', 'until']);
    if (!body.globalEnabled && p.globalEnabled && !(await confirmBox('Disable alert emails', 'No incident emails will be sent until you re-enable them. Incidents are still recorded. Continue?', true))) return;
    var r = await api('PUT', '/api/alerts/preferences', body);
    if (!r.res.ok) { toast(r.data.error || 'Could not save preferences.', 'error'); return; }
    toast('Preferences saved.', 'success');
    show('preferences');
  }

  // ----- Audit -----
  async function renderAudit(b) {
    var r = await api('GET', '/api/alerts/audit?page=' + state.auditPage + '&limit=25');
    if (!r.res.ok) { b.innerHTML = errorBox(r.data.error || 'Unable to load the audit trail.'); return; }
    b.innerHTML = table(['When', 'Who', 'Action', 'Summary', 'IP address'], (r.data.items || []).map(function (a) { return [when(a.createdAt), esc(a.actorName || 'system'), esc(label(a.action)), esc(a.summary), esc(a.ipAddress || '—')]; }), 'No configuration changes recorded yet.') + pager(r.data.total || 0, state.auditPage, 25, 'audit');
  }

  // ----- Events -----
  document.addEventListener('click', async function (ev) {
    var t = ev.target.closest('[data-al-tab],[data-al-incident],[data-al-act],[data-al-page],[data-al-filter-sev],[data-al-run-checks],[data-al-reset-filter],[data-al-smtp],[data-al-smtp-toggle],[data-al-rcpt-toggle],[data-al-rcpt-edit],[data-al-rcpt-verify],[data-al-rcpt-del],[data-al-prod-toggle],[data-al-prod-edit],[data-al-prod-secret],[data-al-queue],[data-al-process-queue],[data-al-template],[data-al-template-preview],[data-al-template-reset],[data-al-rule]');
    if (!t || !root() || !root().contains(t)) return;
    ev.preventDefault();
    var ds = t.dataset, r;
    if (ds.alTab) return show(ds.alTab);
    if (ds.alIncident) return show('incidents', { incident: ds.alIncident });
    if (ds.alAct) return incidentAction(ds.alAct, ds.id);
    if (ds.alFilterSev) { state.incidentQuery = Object.assign(state.incidentQuery, { status: 'open', severity: ds.alFilterSev, offset: 0 }); return show('incidents'); }
    if (ds.alPage) {
      var pg = Math.max(1, Number(ds.page));
      if (ds.alPage === 'incidents') { state.incidentQuery.offset = (pg - 1) * state.incidentQuery.limit; return show('incidents'); }
      if (ds.alPage === 'queue') { state.queueQuery.page = pg; return show('queue'); }
      if (ds.alPage === 'deliveries') { state.deliveryPage = pg; return show('queue'); }
      if (ds.alPage === 'audit') { state.auditPage = pg; return show('audit'); }
    }
    if (ds.alRunChecks !== undefined) { t.disabled = true; r = await api('POST', '/api/alerts/run-checks', {}); toast(r.res.ok ? (r.data.result && r.data.result.locked ? 'Checks are already running.' : 'Checks completed.') : (r.data.error || 'Checks failed.'), r.res.ok ? 'success' : 'error'); return show('overview'); }
    if (ds.alResetFilter !== undefined) { state.incidentQuery = { status: 'open', severity: '', product: '', environment: '', category: '', q: '', sort: 'lastSeen', dir: 'desc', offset: 0, limit: 25 }; return show('incidents'); }
    if (ds.alSmtp) { t.disabled = true; await smtpAction(ds.alSmtp); t.disabled = false; return; }
    if (ds.alSmtpToggle !== undefined) {
      var enable = ds.alSmtpToggle === '1';
      if (!enable && !(await confirmBox('Disable alert email', 'Incidents will still be recorded and queued, but nothing will be sent until you enable sending again. Continue?', true))) return;
      r = await api('POST', '/api/alerts/smtp/sending', { enabled: enable });
      toast(r.res.ok ? (enable ? 'Sending enabled.' : 'Sending disabled.') : (r.data.error || 'Failed.'), r.res.ok ? 'success' : 'error');
      return show('smtp');
    }
    var rc = (state.recipients || []).find(function (x) { return x.id === (ds.alRcptToggle || ds.alRcptEdit || ds.alRcptVerify || ds.alRcptDel); });
    if (ds.alRcptToggle && rc) { r = await api('PUT', '/api/alerts/recipients/' + encodeURIComponent(rc.id), Object.assign(recipientPayload(rc), { enabled: !Number(rc.enabled) })); if (!r.res.ok) toast(r.data.error || 'Failed.', 'error'); return show('recipients'); }
    if (ds.alRcptEdit && rc) {
      var v = await promptBox('Edit recipient', '', [{ name: 'email', label: 'Email', type: 'email', value: rc.email, required: true }, { name: 'name', label: 'Name', value: rc.name || '' }, { name: 'recipientType', label: 'Type', type: 'select', options: ['TO', 'CC', 'BCC'], value: rc.recipientType },
        { name: 'scope', label: 'Applies to', type: 'select', options: [{ value: 'global', label: 'All alerts' }, { value: 'severity', label: 'A severity' }, { value: 'product', label: 'A product' }, { value: 'environment', label: 'An environment' }, { value: 'category', label: 'A category' }, { value: 'escalation', label: 'Escalations only' }, { value: 'group', label: 'A named group' }], value: rc.scope },
        { name: 'scopeValue', label: 'Scope value', value: rc.scopeValue || '' }, { name: 'groupName', label: 'Group name', value: rc.groupName || '' }]);
      if (!v) return;
      r = await api('PUT', '/api/alerts/recipients/' + encodeURIComponent(rc.id), Object.assign(recipientPayload(rc), v));
      toast(r.res.ok ? 'Recipient updated.' : (r.data.error || 'Failed.'), r.res.ok ? 'success' : 'error');
      return show('recipients');
    }
    if (ds.alRcptVerify && rc) { t.disabled = true; r = await api('POST', '/api/alerts/recipients/' + encodeURIComponent(rc.id) + '/verify', {}); toast(r.data.ok ? 'Verification email accepted by the mail server. Ask the recipient to confirm it arrived.' : ((r.data.error || 'Verification failed.')), r.data.ok ? 'success' : 'error'); return show('recipients'); }
    if (ds.alRcptDel && rc) { if (!(await confirmBox('Remove recipient', 'Stop sending alerts to ' + rc.email + '?', true))) return; r = await api('DELETE', '/api/alerts/recipients/' + encodeURIComponent(rc.id)); toast(r.res.ok ? 'Recipient removed.' : (r.data.error || 'Failed.'), r.res.ok ? 'success' : 'error'); return show('recipients'); }
    var pr = (state.products || []).find(function (x) { return x.id === (ds.alProdToggle || ds.alProdEdit); });
    if (ds.alProdToggle && pr) { r = await api('PUT', '/api/alerts/products/' + encodeURIComponent(pr.id), { enabled: !Number(pr.enabled) }); if (!r.res.ok) toast(r.data.error || 'Failed.', 'error'); return show('products'); }
    if (ds.alProdEdit && pr) {
      var pv = await promptBox('Edit product', '', [{ name: 'name', label: 'Name', value: pr.name, required: true }, { name: 'expectedHeartbeatSeconds', label: 'Heartbeat interval (seconds)', type: 'number', value: String(pr.expectedHeartbeatSeconds), required: true }, { name: 'healthEndpoint', label: 'Public health URL (https, optional)', value: pr.healthEndpoint || '' }]);
      if (!pv) return;
      pv.expectedHeartbeatSeconds = Number(pv.expectedHeartbeatSeconds);
      r = await api('PUT', '/api/alerts/products/' + encodeURIComponent(pr.id), pv);
      toast(r.res.ok ? 'Product updated.' : (r.data.error || 'Failed.'), r.res.ok ? 'success' : 'error');
      return show('products');
    }
    if (ds.alProdSecret) return rotateSecret(ds.alProdSecret);
    if (ds.alQueue) { r = await api('POST', '/api/alerts/queue/' + encodeURIComponent(ds.id) + '/' + ds.alQueue, {}); toast(r.res.ok ? 'Updated.' : (r.data.error || 'Failed.'), r.res.ok ? 'success' : 'error'); return show('queue'); }
    if (ds.alProcessQueue !== undefined) { t.disabled = true; r = await api('POST', '/api/alerts/queue/process', {}); var res = (r.data && r.data.result) || {}; toast(r.res.ok ? (res.locked ? 'The queue is already being processed.' : 'Processed ' + (res.processed || 0) + ': ' + (res.sent || 0) + ' accepted, ' + (res.retrying || 0) + ' retrying, ' + (res.failed || 0) + ' failed.') : (r.data.error || 'Failed.'), r.res.ok ? 'success' : 'error'); return show('queue'); }
    if (ds.alTemplate) { state.templateKey = ds.alTemplate; return show('templates'); }
    if (ds.alTemplatePreview !== undefined) return previewTemplate();
    if (ds.alTemplateReset !== undefined) { if (!(await confirmBox('Reset template', 'Discard the customised subject and introduction for this template?', true))) return; r = await api('DELETE', '/api/alerts/templates/' + encodeURIComponent(state.templateKey)); toast(r.res.ok ? 'Template reset.' : (r.data.error || 'Failed.'), r.res.ok ? 'success' : 'error'); return show('templates'); }
    if (ds.alRule) {
      var rule = (state.rules || []).find(function (x) { return x.ruleKey === ds.alRule; });
      if (!rule) return;
      var rv = await promptBox('Edit detection rule', rule.name, [{ name: 'severity', label: 'Severity', type: 'select', options: SEVERITIES, value: rule.severity }, { name: 'threshold', label: 'Occurrences before alerting', type: 'number', value: String(rule.threshold), required: true }, { name: 'window', label: 'Within (seconds)', type: 'number', value: String(rule.window), required: true }, { name: 'enabled', label: 'Enabled', type: 'select', options: [{ value: '1', label: 'Yes' }, { value: '0', label: 'No' }], value: rule.enabled ? '1' : '0' }]);
      if (!rv) return;
      r = await api('PUT', '/api/alerts/rules/' + encodeURIComponent(rule.ruleKey), { severity: rv.severity, threshold: Number(rv.threshold), window: Number(rv.window), enabled: rv.enabled === '1' });
      toast(r.res.ok ? 'Rule updated.' : (r.data.error || 'Failed.'), r.res.ok ? 'success' : 'error');
      return show('preferences');
    }
  });

  document.addEventListener('input', function (ev) {
    var f = ev.target.closest('[data-al-form="template"]');
    if (!f) return;
    var save = document.getElementById('al-template-save');
    if (save && state.previewed !== JSON.stringify(templateDraft())) { save.disabled = true; save.textContent = 'Save (preview first)'; }
  });

  document.addEventListener('submit', async function (ev) {
    var f = ev.target.closest('[data-al-form]');
    if (!f || !root() || !root().contains(f)) return;
    ev.preventDefault();
    var kind = f.dataset.alForm, r;
    var submitBtn = f.querySelector('[type="submit"]');
    if (submitBtn) submitBtn.disabled = true;
    try {
      if (kind === 'incident-filter') {
        ['status', 'severity', 'product', 'environment', 'category', 'q', 'sort'].forEach(function (k) { state.incidentQuery[k] = f.elements[k].value.trim(); });
        state.incidentQuery.offset = 0;
        return show('incidents');
      }
      if (kind === 'queue-filter') { state.queueQuery = { status: f.elements.status.value, page: 1 }; return show('queue'); }
      if (kind === 'smtp') return await saveSmtp(f);
      if (kind === 'recipient') {
        var rb = {}; ['email', 'name', 'recipientType', 'scope', 'scopeValue', 'groupName'].forEach(function (k) { rb[k] = f.elements[k].value.trim(); });
        r = await api('POST', '/api/alerts/recipients', rb);
        toast(r.res.ok ? 'Recipient added.' : (r.data.error || 'Could not add recipient.'), r.res.ok ? 'success' : 'error');
        if (r.res.ok) return show('recipients');
        return;
      }
      if (kind === 'product') {
        var pb = { productKey: f.elements.productKey.value.trim(), name: f.elements.name.value.trim(), environment: f.elements.environment.value, expectedHeartbeatSeconds: Number(f.elements.expectedHeartbeatSeconds.value) };
        r = await api('POST', '/api/alerts/products', pb);
        toast(r.res.ok ? 'Product registered. Issue a signing secret to start reporting.' : (r.data.error || 'Could not register.'), r.res.ok ? 'success' : 'error');
        if (r.res.ok) return show('products');
        return;
      }
      if (kind === 'template') {
        var draft = templateDraft();
        if (state.previewed !== JSON.stringify(draft)) { toast('Preview your changes before saving.', 'error'); return; }
        r = await api('PUT', '/api/alerts/templates/' + encodeURIComponent(state.templateKey), draft);
        toast(r.res.ok ? 'Template saved.' : (r.data.error || 'Could not save.'), r.res.ok ? 'success' : 'error');
        if (r.res.ok) return show('templates');
        return;
      }
      if (kind === 'preferences') return await savePreferences(f);
    } finally {
      if (submitBtn && document.body.contains(submitBtn) && kind !== 'template') submitBtn.disabled = false;
    }
  });

  /** Entry point called by app.js when the ROOT section opens. Honors #admin-settings/alerts/incident/INC-… deep links. */
  var initialHash = window.location.hash || '';
  window.loadAlertsCentre = function () {
    var re = /^#admin-settings\/alerts\/incident\/(INC-[A-Z0-9]{6,16})$/;
    var m = (window.location.hash || '').match(re) || initialHash.match(re);
    initialHash = '';
    if (m) return show('incidents', { incident: m[1] });
    return show(state.tab || 'overview');
  };

  // ----- Form response notifications (form builder) -----
  window.openFormNotificationSettings = async function () {
    var formId = (typeof oxyForms !== 'undefined' && oxyForms.currentId) || null;
    if (!formId) { toast('Save the form before configuring notifications.', 'error'); return; }
    var r = await api('GET', '/api/forms/notification-settings?formId=' + encodeURIComponent(formId));
    if (!r.res.ok) { toast(r.data.error || 'Unable to load notification settings.', 'error'); return; }
    var s = r.data.settings;
    var v = await promptBox('Response notifications', 'Who is emailed when someone submits this form. Attachments are sent as secure links that require sign-in.', [
      { name: 'enabled', label: 'Send response notifications', type: 'select', options: [{ value: '1', label: 'Yes' }, { value: '0', label: 'No' }], value: s.enabled ? '1' : '0' },
      { name: 'to', label: 'To (comma-separated)', value: (s.to || []).join(', ') }, { name: 'cc', label: 'CC', value: (s.cc || []).join(', ') }, { name: 'bcc', label: 'BCC', value: (s.bcc || []).join(', ') },
      { name: 'attachLinks', label: 'Include secure attachment links', type: 'select', options: [{ value: '1', label: 'Yes' }, { value: '0', label: 'No' }], value: s.attachLinks ? '1' : '0' },
      { name: 'notifyRespondent', label: 'Email the respondent a receipt (if they consented)', type: 'select', options: [{ value: '1', label: 'Yes' }, { value: '0', label: 'No' }], value: s.notifyRespondent ? '1' : '0' }
    ]);
    if (!v) return;
    var out = await api('PUT', '/api/forms/notification-settings', { formId: formId, enabled: v.enabled === '1', to: v.to, cc: v.cc, bcc: v.bcc, attachLinks: v.attachLinks === '1', notifyRespondent: v.notifyRespondent === '1', useGlobalRecipients: !!s.useGlobalRecipients });
    toast(out.res.ok ? 'Notification settings saved.' : (out.data.error || 'Could not save settings.'), out.res.ok ? 'success' : 'error');
  };

  /** #forms/submission/{formId}/{submissionId}: open the submissions viewer filtered to one response (server enforces access). */
  function openSubmissionDeepLink() {
    var m = (window.location.hash || '').match(/^#forms\/submission\/([A-Za-z0-9_-]{3,80})\/([A-Za-z0-9_-]{3,80})$/);
    if (!m || typeof oxyForms === 'undefined' || typeof window.openCurrentFormSubmissions !== 'function') return;
    var tries = 0;
    var timer = setInterval(function () {
      tries++;
      if (!document.getElementById('forms-builder-root') && tries < 40 && !(oxyForms.forms || []).length) return;
      clearInterval(timer);
      oxyForms.currentId = m[1];
      oxyForms.subState = { q: m[2], status: '', from: '', to: '', limit: 50, offset: 0 };
      window.openCurrentFormSubmissions();
    }, 250);
  }
  window.addEventListener('hashchange', openSubmissionDeepLink);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', openSubmissionDeepLink); else openSubmissionDeepLink();
})();
