/*
 * OxyFit workspace modules: business analytics dashboard, CRM Kanban pipeline,
 * pipeline stage settings, coupons, and ROOT lead-code format.
 * Registers sections through window.oxyfitEnterpriseApi (assets/enterprise.js).
 */
(function () {
  'use strict';

  var API = null;
  var H = null;
  var CURRENCY = 'INR';

  /* =====================================================================
   * SVG charts (no external libraries)
   * ===================================================================== */
  var PALETTE = ['#DA092D', '#0F172B', '#0EA5E9', '#16A34A', '#F59E0B', '#8B5CF6', '#64748B'];

  function shortLabel(label, granularity) {
    if (granularity === 'month') {
      var d = new Date(label + '-01T00:00:00');
      return isNaN(d) ? label : d.toLocaleDateString(undefined, { month: 'short', year: '2-digit' });
    }
    var dd = new Date(label + 'T00:00:00');
    return isNaN(dd) ? label : dd.toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
  }

  function compactNumber(v) {
    var n = Number(v) || 0;
    var abs = Math.abs(n);
    if (abs >= 10000000) return (n / 10000000).toFixed(1).replace(/\.0$/, '') + 'Cr';
    if (abs >= 100000) return (n / 100000).toFixed(1).replace(/\.0$/, '') + 'L';
    if (abs >= 1000) return (n / 1000).toFixed(1).replace(/\.0$/, '') + 'k';
    return String(Math.round(n * 100) / 100);
  }

  function niceMax(v) {
    if (v <= 0) return 1;
    var p = Math.pow(10, Math.floor(Math.log10(v)));
    var m = v / p;
    var nice = m <= 1 ? 1 : m <= 2 ? 2 : m <= 5 ? 5 : 10;
    return nice * p;
  }

  /**
   * Grouped bar chart, optionally with line overlays.
   * cfg: { labels, granularity, bars: [{name, color, values}], lines: [{name, color, values}], money }
   */
  function chartSvg(cfg) {
    var labels = cfg.labels || [];
    var bars = (cfg.bars || []).filter(function (s) { return s.values && s.values.length; });
    var lines = (cfg.lines || []).filter(function (s) { return s.values && s.values.length; });
    if (!labels.length || (!bars.length && !lines.length)) return '<div class="oxy-chart-empty">No data for this period.</div>';
    var all = [];
    bars.concat(lines).forEach(function (s) { all = all.concat(s.values); });
    var max = niceMax(Math.max.apply(null, all.concat([0])));
    var total = all.reduce(function (a, b) { return a + (Number(b) || 0); }, 0);
    var W = 720, Hh = 220, padL = 44, padR = 10, padT = 12, padB = 28;
    var plotW = W - padL - padR, plotH = Hh - padT - padB;
    var slot = plotW / labels.length;
    var groupW = Math.max(2, slot * 0.72);
    var barW = bars.length ? groupW / bars.length : 0;
    var y = function (v) { return padT + plotH - (Math.max(0, Number(v) || 0) / max) * plotH; };
    var out = '<svg class="oxy-chart" viewBox="0 0 ' + W + ' ' + Hh + '" role="img" aria-label="' + H.esc(cfg.title || 'Chart') + '" preserveAspectRatio="xMidYMid meet">';
    for (var g = 0; g <= 4; g++) {
      var gv = max * g / 4, gy = y(gv);
      out += '<line x1="' + padL + '" x2="' + (W - padR) + '" y1="' + gy + '" y2="' + gy + '" class="oxy-chart-grid"/>';
      out += '<text x="' + (padL - 6) + '" y="' + (gy + 3) + '" class="oxy-chart-axis" text-anchor="end">' + compactNumber(gv) + '</text>';
    }
    var every = Math.max(1, Math.ceil(labels.length / 12));
    labels.forEach(function (lab, i) {
      var x0 = padL + i * slot + (slot - groupW) / 2;
      bars.forEach(function (s, si) {
        var v = Number(s.values[i]) || 0;
        var top = y(v);
        var h = Math.max(0, padT + plotH - top);
        out += '<rect x="' + (x0 + si * barW).toFixed(1) + '" y="' + top.toFixed(1) + '" width="' + Math.max(1, barW - 1).toFixed(1) + '" height="' + h.toFixed(1) + '" rx="2" fill="' + s.color + '"><title>' + H.esc(s.name + ' · ' + shortLabel(lab, cfg.granularity) + ': ' + (cfg.money ? H.fmtMoney(v, CURRENCY) : H.fmtNumber(v))) + '</title></rect>';
      });
      if (i % every === 0) {
        out += '<text x="' + (padL + i * slot + slot / 2).toFixed(1) + '" y="' + (Hh - 8) + '" class="oxy-chart-axis" text-anchor="middle">' + H.esc(shortLabel(lab, cfg.granularity)) + '</text>';
      }
    });
    lines.forEach(function (s) {
      var pts = s.values.map(function (v, i) { return (padL + i * slot + slot / 2).toFixed(1) + ',' + y(v).toFixed(1); });
      out += '<polyline points="' + pts.join(' ') + '" fill="none" stroke="' + s.color + '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
      s.values.forEach(function (v, i) {
        out += '<circle cx="' + (padL + i * slot + slot / 2).toFixed(1) + '" cy="' + y(v).toFixed(1) + '" r="2.5" fill="' + s.color + '"><title>' + H.esc(s.name + ' · ' + shortLabel(labels[i], cfg.granularity) + ': ' + (cfg.money ? H.fmtMoney(v, CURRENCY) : H.fmtNumber(v))) + '</title></circle>';
      });
    });
    out += '</svg>';
    var legend = '<div class="oxy-chart-legend">' + bars.concat(lines).map(function (s) {
      return '<span><i style="background:' + s.color + '"></i>' + H.esc(s.name) + '</span>';
    }).join('') + '</div>';
    if (total === 0) out = '<div class="oxy-chart-empty">No recorded activity in this period.</div>';
    return legend + out;
  }

  function hbars(items, opts) {
    opts = opts || {};
    if (!items || !items.length) return '<div class="oxy-chart-empty">' + H.esc(opts.empty || 'No data for this period.') + '</div>';
    var max = Math.max.apply(null, items.map(function (i) { return Number(i.value) || 0; }).concat([1]));
    return '<div class="oxy-hbars">' + items.map(function (it, idx) {
      var pct = Math.max(2, Math.round((Number(it.value) || 0) / max * 100));
      return '<div class="oxy-hbar"><div class="oxy-hbar-head"><span class="oxy-hbar-label">' + H.esc(it.label) + '</span><span class="oxy-hbar-value">' + H.esc(it.display !== undefined ? it.display : H.fmtNumber(it.value)) + '</span></div>' +
        '<div class="oxy-hbar-track"><div class="oxy-hbar-fill" style="width:' + pct + '%;background:' + (it.color || PALETTE[idx % PALETTE.length]) + '"></div></div>' +
        (it.sub ? '<div class="oxy-hbar-sub">' + H.esc(it.sub) + '</div>' : '') + '</div>';
    }).join('') + '</div>';
  }

  /* =====================================================================
   * Business analytics (classic dashboard panel + workspace section)
   * ===================================================================== */
  var RANGES = [
    { value: 'today', label: 'Today' },
    { value: 'this_week', label: 'This week' },
    { value: 'this_month', label: 'This month' },
    { value: 'last_month', label: 'Last month' },
    { value: 'quarter', label: 'This quarter' },
    { value: 'year', label: 'This year' },
    { value: 'last_12_months', label: 'Last 12 months' },
    { value: 'custom', label: 'Custom range' }
  ];
  var AN = { range: 'this_month', from: '', to: '', data: null, loadedAt: 0, loading: false, leads: { q: '', sort: 'createdAt', dir: 'desc', page: 1 }, timer: null };

  function currentBranch() {
    try { return (typeof appState !== 'undefined' && appState && appState.activeBranchId && appState.activeBranchId !== 'all') ? appState.activeBranchId : 'all'; } catch (e) { return 'all'; }
  }

  function deltaHtml(cur, prev, invert) {
    if (cur === null || cur === undefined || prev === null || prev === undefined) return '';
    var c = Number(cur) || 0, p = Number(prev) || 0;
    if (p === 0 && c === 0) return '<span class="oxy-delta">No change</span>';
    if (p === 0) return '<span class="oxy-delta is-up">New</span>';
    var pct = Math.round((c - p) / Math.abs(p) * 100);
    var good = invert ? pct <= 0 : pct >= 0;
    return '<span class="oxy-delta ' + (good ? 'is-up' : 'is-down') + '">' + (pct >= 0 ? '▲ ' : '▼ ') + Math.abs(pct) + '% vs previous</span>';
  }

  function kpiCard(label, value, icon, sub, tone) {
    if (value === null || value === undefined) return '';
    return '<div class="oxy-kpi' + (tone ? ' is-' + tone : '') + '"><div class="oxy-kpi-head"><span>' + H.esc(label) + '</span><span class="material-symbols-outlined" aria-hidden="true">' + icon + '</span></div>' +
      '<div class="oxy-kpi-value">' + H.esc(value) + '</div>' + (sub ? '<div class="oxy-kpi-sub">' + sub + '</div>' : '') + '</div>';
  }

  function analyticsFiltersHtml(scope) {
    var opts = RANGES.map(function (r) { return '<option value="' + r.value + '"' + (r.value === AN.range ? ' selected' : '') + '>' + r.label + '</option>'; }).join('');
    var stamp = AN.loadedAt ? new Date(AN.loadedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '';
    return '<form class="oxy-an-filters" data-an-filters="' + scope + '">' +
      '<label class="oxy-an-field"><span>Period</span><select name="range" class="oxy-select">' + opts + '</select></label>' +
      '<label class="oxy-an-field' + (AN.range === 'custom' ? '' : ' hidden') + '" data-an-custom><span>From</span><input type="date" name="from" class="oxy-input" value="' + H.esc(AN.from) + '"></label>' +
      '<label class="oxy-an-field' + (AN.range === 'custom' ? '' : ' hidden') + '" data-an-custom><span>To</span><input type="date" name="to" class="oxy-input" value="' + H.esc(AN.to) + '"></label>' +
      '<button type="submit" class="oxy-btn oxy-btn-secondary oxy-btn-sm"><span class="material-symbols-outlined">refresh</span>Update</button>' +
      '<span class="oxy-sync" data-an-sync>' + (AN.loading ? 'Syncing…' : (stamp ? 'Updated ' + stamp : '')) + '</span>' +
    '</form>';
  }

  function analyticsBodyHtml(d) {
    var k = d.kpis || {}, p = d.previous || {}, s = d.series || {}, perms = d.permissions || {};
    var money = function (v) { return v === null || v === undefined ? null : H.fmtMoney(v, CURRENCY); };
    var html = '<div class="oxy-kpi-grid">' +
      kpiCard('Revenue', money(k.revenue), 'payments', deltaHtml(k.revenue, p.revenue)) +
      kpiCard('Expenses', money(k.expenses), 'receipt_long', deltaHtml(k.expenses, p.expenses, true)) +
      kpiCard('Net Profit', money(k.profit), 'trending_up', deltaHtml(k.profit, p.profit), k.profit !== null && k.profit < 0 ? 'bad' : '') +
      kpiCard('New Members', H.fmtNumber(k.newMembers), 'person_add', deltaHtml(k.newMembers, p.newMembers)) +
      kpiCard('Active Members', H.fmtNumber(k.activeMembers), 'groups', H.esc((k.renewalsDue30 || 0) + ' renewals due in 30 days')) +
      kpiCard('New Enquiries', k.newLeads === null ? null : H.fmtNumber(k.newLeads), 'contact_phone', deltaHtml(k.newLeads, p.newLeads)) +
      kpiCard('Lead Conversion', k.conversionRate === null ? null : k.conversionRate + '%', 'conversion_path', k.convertedLeads === null ? '' : H.esc(k.convertedLeads + ' converted this period')) +
      kpiCard('Check-ins', H.fmtNumber(k.attendance), 'fact_check', deltaHtml(k.attendance, p.attendance)) +
      kpiCard('PT Sessions Completed', H.fmtNumber(k.ptSessionsCompleted), 'fitness_center', '') +
      kpiCard('Outstanding', money(k.outstanding), 'account_balance_wallet', k.outstanding === null ? '' : H.esc('Member dues ' + H.fmtMoney(k.memberDues, CURRENCY)), k.outstanding > 0 ? 'warn' : '') +
      kpiCard('Overdue Follow-ups', k.overdueFollowups === null ? null : H.fmtNumber(k.overdueFollowups), 'alarm', k.uncontactedLeads === null ? '' : H.esc(k.uncontactedLeads + ' uncontacted leads'), k.overdueFollowups > 0 ? 'warn' : '') +
      kpiCard('Expired Memberships', H.fmtNumber(k.membershipsExpired), 'event_busy', 'Active profiles past expiry', k.membershipsExpired > 0 ? 'warn' : '') +
    '</div>';

    var gran = (d.range || {}).granularity;
    var charts = '';
    if (perms.finance) {
      charts += H.card('Revenue vs Expenses', chartSvg({ title: 'Revenue vs expenses', labels: s.labels, granularity: gran, money: true,
        bars: [{ name: 'Revenue', color: PALETTE[0], values: s.totalRevenue }, { name: 'Expenses', color: PALETTE[1], values: s.expenses }] }), '', 'oxy-an-wide');
    }
    charts += H.card('Membership Growth & Attendance', chartSvg({ title: 'Membership growth', labels: s.labels, granularity: gran,
      bars: [{ name: 'New members', color: PALETTE[2], values: s.newMembers }], lines: [{ name: 'Check-ins', color: PALETTE[3], values: s.attendance }] }));
    if (perms.crm) {
      charts += H.card('Enquiries & Conversions', chartSvg({ title: 'Enquiries trend', labels: s.labels, granularity: gran,
        bars: [{ name: 'New enquiries', color: PALETTE[4], values: s.newLeads }, { name: 'Conversions', color: PALETTE[3], values: s.conversions }] }));
    }
    charts += H.card('PT Sessions', chartSvg({ title: 'PT sessions', labels: s.labels, granularity: gran,
      bars: [{ name: 'Completed sessions', color: PALETTE[5], values: s.ptSessions }] }));
    if (perms.crm) {
      charts += H.card('Sales Pipeline', hbars((d.pipeline || []).map(function (st) {
        return { label: st.stage, value: st.count, color: st.color, display: st.count + (st.value !== null && st.value !== undefined ? ' · ' + H.fmtMoney(st.value, CURRENCY) : '') };
      }), { empty: 'No pipeline stages yet.' }), '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-an-open="crm-board">Open board</button>');
      charts += H.card('Lead Sources', hbars((d.leadSources || []).map(function (ls) {
        return { label: H.prettyLabel(ls.source), value: ls.leads, sub: ls.converted + ' converted (' + (ls.leads ? Math.round(ls.converted / ls.leads * 100) : 0) + '%)' };
      }), { empty: 'No enquiries in this period.' }));
    }
    html += '<div class="oxy-an-charts">' + charts + '</div>';

    var bp = d.branchPerformance || [];
    var bpRows = bp.map(function (b) {
      return [H.esc(b.branch), b.revenue === null ? '—' : H.esc(H.fmtMoney(b.revenue, CURRENCY)), b.expenses === null ? '—' : H.esc(H.fmtMoney(b.expenses, CURRENCY)), H.esc(H.fmtNumber(b.newMembers)), b.leads === null ? '—' : H.esc(H.fmtNumber(b.leads)), b.conversions === null ? '—' : H.esc(H.fmtNumber(b.conversions)), H.esc(H.fmtNumber(b.attendance))];
    });
    var tables = H.card('Branch Performance', H.tableHtml(['Branch', 'Revenue', 'Expenses', 'New Members', 'Enquiries', 'Conversions', 'Check-ins'], bpRows, { empty: 'No branch activity in this period.' }));
    if (perms.crm) {
      tables += H.card('Sales Team Performance', H.tableHtml(['Salesperson', 'Leads', 'Converted', 'Conversion', 'Won Value'], (d.salesPerformance || []).map(function (sp) {
        return [H.esc(sp.name), H.esc(sp.leads), H.esc(sp.converted), H.esc((sp.leads ? Math.round(sp.converted / sp.leads * 100) : 0) + '%'), sp.value === null ? '—' : H.esc(H.fmtMoney(sp.value, CURRENCY))];
      }), { empty: 'No assigned enquiries in this period.' }));
    }
    tables += H.card('Trainer Performance', H.tableHtml(['Trainer', 'Scheduled', 'Completed', 'Missed / Cancelled', 'Completion'], (d.trainerPerformance || []).map(function (t) {
      return [H.esc(t.name), H.esc(t.scheduled), H.esc(t.completed), H.esc(t.missed), H.esc((t.scheduled ? Math.round(t.completed / t.scheduled * 100) : 0) + '%')];
    }), { empty: 'No PT sessions in this period.' }));
    html += '<div class="oxy-an-tables">' + tables + '</div>';
    if (perms.crm) html += '<div data-an-leads>' + H.loadingHtml('Loading recent enquiries…') + '</div>';
    return html;
  }

  function leadsTableHtml(res) {
    var L = AN.leads;
    var th = function (label, key) {
      var active = L.sort === key;
      return '<th><button type="button" class="oxy-sort' + (active ? ' is-active' : '') + '" data-an-sort="' + key + '">' + H.esc(label) + (active ? (L.dir === 'asc' ? ' ▲' : ' ▼') : '') + '</button></th>';
    };
    var leads = res.leads || [];
    var total = res.total || 0, page = res.page || 1, limit = res.limit || 10;
    var pages = Math.max(1, Math.ceil(total / limit));
    var rows = leads.map(function (l) {
      var overdue = l.nextFollowUpAt && new Date(l.nextFollowUpAt) < new Date();
      return '<tr>' +
        '<td class="font-mono text-[11px]">' + H.esc(l.leadCode || '—') + '</td>' +
        '<td><div class="font-semibold">' + H.esc(l.name) + '</div><div class="text-[10px] text-slate-500">' + H.esc([l.phone, l.email].filter(Boolean).join(' · ')) + '</div></td>' +
        '<td>' + H.esc(H.prettyLabel(l.source || '—')) + '</td>' +
        '<td>' + H.esc(l.branchId || '—') + '</td>' +
        '<td>' + H.statusBadge(l.stage || l.status) + '</td>' +
        '<td>' + H.esc(l.originalOwnerName || '—') + '</td>' +
        '<td>' + H.esc(l.currentAssignee || 'Unassigned') + '</td>' +
        '<td>' + H.esc(l.lastInteraction ? H.fmtDate(l.lastInteraction) : '—') + '</td>' +
        '<td' + (overdue ? ' class="text-red-600 font-semibold"' : '') + '>' + H.esc(l.nextFollowUpAt ? H.fmtDate(l.nextFollowUpAt) : '—') + '</td>' +
        '<td>' + H.esc(H.fmtDate(l.createdAt, false)) + '</td>' +
        '<td><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-an-lead="' + H.esc(l.id) + '">Open</button></td>' +
      '</tr>';
    }).join('');
    return H.card('Recent Enquiries & New Leads',
      '<form class="oxy-an-filters mb-2" data-an-leads-search><input type="search" name="q" class="oxy-input" placeholder="Search name, phone, email or lead code" value="' + H.esc(L.q) + '"><button type="submit" class="oxy-btn oxy-btn-secondary oxy-btn-sm">Search</button></form>' +
      (leads.length ? '<div class="oxy-table-wrap oxy-scroll-y"><table class="oxy-table oxy-table-nowrap"><thead><tr>' + th('Lead Code', 'leadCode') + th('Customer', 'name') + '<th>Source</th><th>Branch</th><th>Stage</th><th>Original Owner</th><th>Current Assignee</th>' + th('Last Interaction', 'lastActivityAt') + th('Next Follow-up', 'nextFollowUpAt') + th('Created', 'createdAt') + '<th></th></tr></thead><tbody>' + rows + '</tbody></table></div>' : H.emptyHtml('No enquiries match.')) +
      '<div class="oxy-pager"><span>' + total + ' enquiries</span><span class="oxy-row-actions"><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-an-page="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>Previous</button><span>Page ' + page + ' / ' + pages + '</span><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-an-page="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>Next</button></span></div>',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-an-open="crm-leads">All leads</button>');
  }

  async function loadRecentLeads(host) {
    var target = host.querySelector('[data-an-leads]');
    if (!target) return;
    var L = AN.leads;
    try {
      var res = await API.api('/enterprise/analytics/recent-leads' + H.qs({ q: L.q, sort: L.sort, dir: L.dir, page: L.page, limit: 10, branch: currentBranch() }));
      target.innerHTML = leadsTableHtml(res);
    } catch (err) {
      target.innerHTML = err.status === 403 ? '' : H.errorHtml(err.message);
    }
  }

  async function fetchAnalytics() {
    var q = { range: AN.range, branch: currentBranch() };
    if (AN.range === 'custom') { q.from = AN.from; q.to = AN.to; }
    var res = await API.api('/enterprise/analytics' + H.qs(q));
    AN.branch = q.branch;
    AN.data = res.analytics;
    AN.loadedAt = Date.now();
    return AN.data;
  }

  function wireAnalytics(host, scope) {
    if (host.dataset.anWired === '1') return;
    host.dataset.anWired = '1';
    host.addEventListener('change', function (ev) {
      var sel = ev.target.closest('select[name="range"]');
      if (!sel) return;
      host.querySelectorAll('[data-an-custom]').forEach(function (el) { el.classList.toggle('hidden', sel.value !== 'custom'); });
      if (sel.value !== 'custom') { AN.range = sel.value; renderAnalyticsInto(host, scope, true); }
    });
    host.addEventListener('submit', function (ev) {
      var f = ev.target.closest('[data-an-filters]');
      if (f) {
        ev.preventDefault();
        var v = H.formValues(f);
        if (v.range === 'custom' && (!v.from || !v.to)) { API.notify('Choose both a start and end date.', 'error'); return; }
        AN.range = v.range; AN.from = v.from || ''; AN.to = v.to || '';
        renderAnalyticsInto(host, scope, true);
        return;
      }
      var s = ev.target.closest('[data-an-leads-search]');
      if (s) {
        ev.preventDefault();
        AN.leads.q = H.formValues(s).q || '';
        AN.leads.page = 1;
        loadRecentLeads(host);
      }
    });
    host.addEventListener('click', function (ev) {
      var sortBtn = ev.target.closest('[data-an-sort]');
      if (sortBtn) {
        var key = sortBtn.getAttribute('data-an-sort');
        if (AN.leads.sort === key) AN.leads.dir = AN.leads.dir === 'asc' ? 'desc' : 'asc';
        else { AN.leads.sort = key; AN.leads.dir = 'desc'; }
        AN.leads.page = 1;
        loadRecentLeads(host);
        return;
      }
      var pageBtn = ev.target.closest('[data-an-page]');
      if (pageBtn && !pageBtn.disabled) { AN.leads.page = Math.max(1, parseInt(pageBtn.getAttribute('data-an-page'), 10) || 1); loadRecentLeads(host); return; }
      var leadBtn = ev.target.closest('[data-an-lead]');
      if (leadBtn) { API.state.selected.leadId = leadBtn.getAttribute('data-an-lead'); API.open('crm-leads'); return; }
      var openBtn = ev.target.closest('[data-an-open]');
      if (openBtn) { API.open(openBtn.getAttribute('data-an-open')); }
    });
  }

  async function renderAnalyticsInto(host, scope, force) {
    wireAnalytics(host, scope);
    var fresh = AN.data && AN.branch === currentBranch() && (Date.now() - AN.loadedAt) < 60000;
    if (!force && fresh && host.dataset.anRendered === '1') return;
    var filters = host.querySelector('[data-an-filter-host]');
    var body = host.querySelector('[data-an-body]');
    if (!filters || !body) return;
    AN.loading = true;
    filters.innerHTML = analyticsFiltersHtml(scope);
    if (!AN.data) body.innerHTML = H.loadingHtml('Loading analytics…');
    try {
      if (force || !fresh) await fetchAnalytics();
      AN.loading = false;
      filters.innerHTML = analyticsFiltersHtml(scope);
      body.innerHTML = analyticsBodyHtml(AN.data);
      host.dataset.anRendered = '1';
      loadRecentLeads(host);
    } catch (err) {
      AN.loading = false;
      filters.innerHTML = analyticsFiltersHtml(scope);
      body.innerHTML = err.status === 403 ? '' : H.errorHtml(err.message);
    }
  }

  function analyticsShell(title) {
    return '<section class="oxy-an" data-an-host>' +
      '<div class="oxy-an-head"><div><h2 class="oxy-page-title"><span class="material-symbols-outlined text-red-600" aria-hidden="true">insights</span><span>' + H.esc(title) + '</span></h2><p class="oxy-page-subtitle">Live figures from your organisation records, scoped to your role and branch access.</p></div><div data-an-filter-host></div></div>' +
      '<div data-an-body></div></section>';
  }

  function dashboardAnalyticsAllowed() {
    if (!API || API.isMember()) return false;
    var r = API.role();
    return API.isRoot() || API.isAdmin() || ['global_manager', 'branch_manager'].indexOf(r) !== -1 || API.hasModulePerm('reports', 'view') || API.hasModulePerm('financials', 'view');
  }

  var DASH_VIEWS = [['view-admin-dashboard', 'admin-kpi-grid'], ['view-dashboard', 'main-dash-stats-grid']];
  function visibleDashboard() {
    for (var i = 0; i < DASH_VIEWS.length; i++) {
      var v = document.getElementById(DASH_VIEWS[i][0]);
      if (v && !v.classList.contains('hidden')) return { view: v, anchor: document.getElementById(DASH_VIEWS[i][1]) };
    }
    return null;
  }

  window.oxyfitRenderDashboardAnalytics = function (force, retried) {
    if (!boot() || !dashboardAnalyticsAllowed()) return;
    if (typeof window.oxyfitRoleHomeActive === 'function' && window.oxyfitRoleHomeActive()) {
      var stale = document.getElementById('oxy-dash-analytics');
      if (stale) stale.remove();
      return;
    }
    if (force) AN.loadedAt = 0;
    var dash = visibleDashboard();
    if (!dash) {
      if (!retried) setTimeout(function () { window.oxyfitRenderDashboardAnalytics(force, true); }, 150);
      return;
    }
    var host = document.getElementById('oxy-dash-analytics');
    if (!host) {
      host = document.createElement('div');
      host.id = 'oxy-dash-analytics';
      host.innerHTML = analyticsShell('Business Analytics');
    }
    if (!dash.view.contains(host)) {
      if (dash.anchor && dash.anchor.parentNode) dash.anchor.parentNode.insertBefore(host, dash.anchor.nextSibling);
      else dash.view.appendChild(host);
    }
    renderAnalyticsInto(host.querySelector('[data-an-host]'), 'dashboard', !!force);
    // Background refresh while a dashboard stays open; no page reloads.
    if (!AN.timer) {
      AN.timer = setInterval(function () {
        if (!visibleDashboard() || document.hidden) return;
        var h = document.querySelector('#oxy-dash-analytics [data-an-host]');
        if (h && visibleDashboard().view.contains(h)) renderAnalyticsInto(h, 'dashboard', true);
      }, 300000);
    }
  };

  function renderAnalyticsSection() {
    return analyticsShell('Business Analytics');
  }

  function afterAnalyticsSection(content) {
    var host = content.querySelector('[data-an-host]');
    if (host) renderAnalyticsInto(host, 'workspace', false);
  }

  /* =====================================================================
   * CRM Kanban pipeline board
   * ===================================================================== */
  var KB = { pipeline: 'default', q: '', ownerId: '', priority: '', board: null, assignees: null };

  function canConfigureStages() {
    return API.isRoot() || API.isAdmin() || API.role() === 'global_manager' || API.hasModulePerm('enquiries', 'configure');
  }

  function kbCardHtml(l, stages) {
    var moveOpts = stages.map(function (s) { return '<option value="' + H.esc(s.stageKey) + '"' + (s.stageKey === l.stageKey ? ' selected' : '') + '>' + H.esc(s.label) + '</option>'; }).join('');
    var pri = String(l.priority || 'normal');
    return '<article class="oxy-kb-card" draggable="true" data-id="' + H.esc(l.id) + '" data-stage="' + H.esc(l.stageKey) + '" data-value="' + H.esc(Number(l.estimatedValue) || 0) + '" aria-label="Lead ' + H.esc(l.name) + '">' +
      '<div class="oxy-kb-card-top"><span class="oxy-kb-code">' + H.esc(l.leadCode || '') + '</span>' + (pri === 'high' || pri === 'urgent' ? H.badge(pri, 'red') : '') + '</div>' +
      '<button type="button" class="oxy-kb-name" data-kb-open="' + H.esc(l.id) + '">' + H.esc(l.name || 'Unnamed lead') + '</button>' +
      '<div class="oxy-kb-meta">' + H.esc([l.phone, H.prettyLabel(l.source || '')].filter(Boolean).join(' · ')) + '</div>' +
      '<div class="oxy-kb-meta"><span class="material-symbols-outlined">person</span>' + H.esc(l.currentOwnerName || l.assignedName || 'Unassigned') + (l.originalOwnerName && l.originalOwnerName !== (l.currentOwnerName || l.assignedName) ? ' <span class="text-slate-400">(orig. ' + H.esc(l.originalOwnerName) + ')</span>' : '') + '</div>' +
      '<div class="oxy-kb-meta"><span class="material-symbols-outlined">store</span>' + H.esc(l.branchId || 'HQ') +
        ' · <span class="material-symbols-outlined">history</span>' + H.esc(l.lastActivityAt ? 'Last activity ' + H.fmtDate(l.lastActivityAt) : 'No activity yet') + '</div>' +
      '<div class="oxy-kb-foot">' +
        '<span class="oxy-kb-fu' + (l.followupOverdue ? ' is-overdue' : '') + '"><span class="material-symbols-outlined">event</span>' + H.esc(l.nextFollowUpAt ? H.fmtDate(l.nextFollowUpAt) : 'No follow-up') + '</span>' +
        (Number(l.estimatedValue) ? '<span class="oxy-kb-value">' + H.esc(H.fmtMoney(l.estimatedValue, CURRENCY)) + '</span>' : '') +
      '</div>' +
      '<label class="oxy-kb-move"><span class="sr-only">Move to stage</span><select data-kb-move data-id="' + H.esc(l.id) + '" class="oxy-select">' + moveOpts + '</select></label>' +
    '</article>';
  }

  function kbColumnHtml(col, stages) {
    var s = col.stage;
    var more = col.count > col.leads.length ? '<div class="oxy-kb-more">Showing ' + col.leads.length + ' of ' + col.count + '. Use search to narrow.</div>' : '';
    return '<section class="oxy-kb-col" data-stage="' + H.esc(s.stageKey) + '" data-type="' + H.esc(s.stageType) + '">' +
      '<header class="oxy-kb-col-head" style="border-top-color:' + H.esc(s.color) + '">' +
        '<div class="oxy-kb-col-title"><i style="background:' + H.esc(s.color) + '"></i>' + H.esc(s.label) + '<span class="oxy-kb-count" data-kb-count>' + col.count + '</span></div>' +
        '<div class="oxy-kb-col-sub"><span data-kb-value>' + H.esc(H.fmtMoney(col.value, CURRENCY)) + '</span>' + (s.stageType === 'open' ? ' · ' + H.esc(s.probability) + '%' : '') + '</div>' +
      '</header>' +
      '<div class="oxy-kb-list" data-stage="' + H.esc(s.stageKey) + '">' + col.leads.map(function (l) { return kbCardHtml(l, stages); }).join('') + '</div>' + more +
    '</section>';
  }

  async function renderCrmBoard() {
    var results = await Promise.all([
      API.api('/enterprise/crm/board' + H.qs({ pipeline: KB.pipeline, q: KB.q, ownerId: KB.ownerId, priority: KB.priority, branch: currentBranch() })),
      KB.assignees ? Promise.resolve({ users: KB.assignees }) : API.api('/enterprise/crm/assignees').catch(function () { return { users: [] }; })
    ]);
    var board = results[0].board;
    KB.board = board;
    KB.assignees = results[1].users || [];
    var stages = board.columns.map(function (c) { return c.stage; });
    var ownerOpts = '<option value="">All owners</option>' + KB.assignees.map(function (u) { return '<option value="' + H.esc(u.id) + '"' + (u.id === KB.ownerId ? ' selected' : '') + '>' + H.esc(u.name) + '</option>'; }).join('');
    var priOpts = ['', 'low', 'normal', 'high', 'urgent'].map(function (p) { return '<option value="' + p + '"' + (p === KB.priority ? ' selected' : '') + '>' + (p ? H.prettyLabel(p) : 'Any priority') + '</option>'; }).join('');
    var html = H.pageHeader('Sales Pipeline', 'Drag leads between stages. Every move is validated, recorded in the lead timeline and runs your stage automations.',
      '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="crmLeadNew"><span class="material-symbols-outlined">add</span>New Lead</button>' +
      (canConfigureStages() ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="kbStages"><span class="material-symbols-outlined">view_column</span>Stages</button>' : '') +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refresh"><span class="material-symbols-outlined">refresh</span>Refresh</button>');
    html += '<form class="oxy-kb-toolbar" data-ent-form="kbFilter">' +
      '<input type="search" name="q" class="oxy-input" placeholder="Search name, phone, email or lead code" value="' + H.esc(KB.q) + '">' +
      '<select name="ownerId" class="oxy-select">' + ownerOpts + '</select>' +
      '<select name="priority" class="oxy-select">' + priOpts + '</select>' +
      '<button type="submit" class="oxy-btn oxy-btn-secondary oxy-btn-sm">Apply</button>' +
      '<span class="oxy-kb-totals">Open pipeline <strong>' + H.esc(H.fmtMoney(board.openValue, CURRENCY)) + '</strong> · Weighted <strong>' + H.esc(H.fmtMoney(board.weightedValue, CURRENCY)) + '</strong></span>' +
    '</form>';
    html += '<div class="oxy-kb" data-kb-board>' + board.columns.map(function (c) { return kbColumnHtml(c, stages); }).join('') + '</div>';
    return html;
  }

  function kbRecount(boardEl) {
    boardEl.querySelectorAll('.oxy-kb-col').forEach(function (col) {
      var cards = col.querySelectorAll('.oxy-kb-card');
      var sum = 0;
      cards.forEach(function (c) { sum += Number(c.getAttribute('data-value')) || 0; });
      var key = col.getAttribute('data-stage');
      var data = KB.board && KB.board.columns.filter(function (c) { return c.stage.stageKey === key; })[0];
      var hidden = data ? Math.max(0, data.count - data.leads.length) : 0;
      col.querySelector('[data-kb-count]').textContent = cards.length + hidden;
      col.querySelector('[data-kb-value]').textContent = H.fmtMoney(sum, CURRENCY);
    });
  }

  function kbAskLostReason() {
    return new Promise(function (resolve) {
      var settled = false;
      var wrap = API.openModal({
        title: 'Mark lead as lost',
        subtitle: 'The reason is stored on the lead and in the activity timeline.',
        html: H.field('Reason', H.textareaHtml('reason', '', { required: true, placeholder: 'e.g. Chose another gym, price, relocated' }), true),
        submitText: 'Mark as lost',
        onSubmit: function (vals) {
          var r = String(vals.reason || '').trim();
          if (!r) throw new Error('Enter a reason.');
          settled = true;
          resolve(r);
        }
      });
      var observer = new MutationObserver(function () {
        if (!document.body.contains(wrap)) { observer.disconnect(); if (!settled) resolve(''); }
      });
      observer.observe(wrap.parentNode, { childList: true });
    });
  }

  async function kbMove(boardEl, id, toStage) {
    var card = boardEl.querySelector('.oxy-kb-card[data-id="' + CSS.escape(id) + '"]');
    if (!card) return;
    var fromStage = card.getAttribute('data-stage');
    if (fromStage === toStage) return;
    var target = boardEl.querySelector('.oxy-kb-list[data-stage="' + CSS.escape(toStage) + '"]');
    var stage = KB.board.columns.map(function (c) { return c.stage; }).filter(function (s) { return s.stageKey === toStage; })[0];
    if (!target || !stage) return;
    var select = card.querySelector('select[data-kb-move]');
    var lostReason = '';
    if (stage.stageType === 'lost') {
      lostReason = await kbAskLostReason();
      if (!lostReason) { if (select) select.value = fromStage; return; }
    }
    var origList = card.parentNode;
    var origNext = card.nextSibling;
    target.insertBefore(card, target.firstChild);
    card.setAttribute('data-stage', toStage);
    card.classList.add('is-saving');
    if (select) { select.value = toStage; select.disabled = true; }
    kbRecount(boardEl);
    try {
      await API.api('/enterprise/crm/board/move', { method: 'POST', body: { enquiryId: id, toStage: toStage, fromStage: fromStage, lostReason: lostReason } });
      API.notify('Moved to ' + stage.label + '.');
      KB.board.columns.forEach(function (c) {
        if (c.stage.stageKey === fromStage) c.count = Math.max(0, c.count - 1);
        if (c.stage.stageKey === toStage) c.count += 1;
        c.leads = c.leads.filter(function (l) { return l.id !== id; });
      });
    } catch (err) {
      origList.insertBefore(card, origNext);
      card.setAttribute('data-stage', fromStage);
      if (select) select.value = fromStage;
      API.notify(err.message || 'Could not move the lead.', 'error');
      if (err.status === 409) return API.loadSection('crm-board');
    } finally {
      card.classList.remove('is-saving');
      if (select) select.disabled = false;
      kbRecount(boardEl);
    }
  }

  function wireBoard(content) {
    var boardEl = content.querySelector('[data-kb-board]');
    if (!boardEl) return;
    var dragId = null;
    boardEl.addEventListener('dragstart', function (ev) {
      var card = ev.target.closest('.oxy-kb-card');
      if (!card || card.classList.contains('is-saving')) { ev.preventDefault(); return; }
      dragId = card.getAttribute('data-id');
      ev.dataTransfer.effectAllowed = 'move';
      try { ev.dataTransfer.setData('text/plain', dragId); } catch (e) {}
      card.classList.add('is-dragging');
    });
    boardEl.addEventListener('dragend', function (ev) {
      var card = ev.target.closest('.oxy-kb-card');
      if (card) card.classList.remove('is-dragging');
      boardEl.querySelectorAll('.is-drop-target').forEach(function (el) { el.classList.remove('is-drop-target'); });
      dragId = null;
    });
    boardEl.addEventListener('dragover', function (ev) {
      var list = ev.target.closest('.oxy-kb-list');
      if (!list || !dragId) return;
      ev.preventDefault();
      ev.dataTransfer.dropEffect = 'move';
      if (!list.classList.contains('is-drop-target')) {
        boardEl.querySelectorAll('.is-drop-target').forEach(function (el) { el.classList.remove('is-drop-target'); });
        list.classList.add('is-drop-target');
      }
    });
    boardEl.addEventListener('drop', function (ev) {
      var list = ev.target.closest('.oxy-kb-list');
      if (!list || !dragId) return;
      ev.preventDefault();
      list.classList.remove('is-drop-target');
      var id = dragId;
      dragId = null;
      kbMove(boardEl, id, list.getAttribute('data-stage'));
    });
    boardEl.addEventListener('change', function (ev) {
      var sel = ev.target.closest('select[data-kb-move]');
      if (sel) kbMove(boardEl, sel.getAttribute('data-id'), sel.value);
    });
    boardEl.addEventListener('click', function (ev) {
      var open = ev.target.closest('[data-kb-open]');
      if (open) {
        API.state.selected.leadId = open.getAttribute('data-kb-open');
        API.loadSection('crm-leads');
      }
    });
  }

  function stageRowHtml(s) {
    return '<li class="oxy-stage-row" data-stage-id="' + H.esc(s.id) + '" draggable="true">' +
      '<span class="material-symbols-outlined oxy-stage-grip" aria-hidden="true">drag_indicator</span>' +
      '<i style="background:' + H.esc(s.color) + '"></i>' +
      '<span class="oxy-stage-label">' + H.esc(s.label) + '</span>' +
      H.badge(s.stageType, s.stageType === 'won' ? 'green' : s.stageType === 'lost' ? 'red' : 'blue') +
      '<span class="text-[11px] text-slate-500">' + H.esc(s.probability) + '%</span>' +
      '<span class="oxy-row-actions"><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-stage-edit="' + H.esc(s.id) + '">Edit</button>' +
      '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-stage-remove="' + H.esc(s.id) + '">Remove</button></span></li>';
  }

  function stageForm(s) {
    s = s || {};
    return '<div class="oxy-form-grid">' +
      H.field('Label', H.inputHtml('label', s.label || '', { required: true, placeholder: 'e.g. Trial booked' })) +
      H.field('Type', H.selectHtml('stageType', [{ value: 'open', label: 'Open' }, { value: 'won', label: 'Won (converts lead)' }, { value: 'lost', label: 'Lost (needs reason)' }], s.stageType || 'open')) +
      H.field('Win probability %', H.inputHtml('probability', s.probability !== undefined ? s.probability : 50, { type: 'number', min: 0, max: 100 })) +
      H.field('Colour', '<input type="color" name="color" class="oxy-input" value="' + H.esc(s.color || '#64748B') + '">') +
    '</div>';
  }

  API_ACTION('kbStages', async function () {
    var res = await API.api('/enterprise/crm/pipelines');
    var pipe = (res.pipelines || [])[0] || { stages: [] };
    var stages = pipe.stages || [];
    var wrap = API.openModal({
      title: 'Pipeline stages',
      subtitle: 'Drag to reorder. Removing a stage asks where its leads should go.',
      wide: true,
      html: '<ul class="oxy-stage-list" data-stage-list>' + stages.map(stageRowHtml).join('') + '</ul>' +
        '<div class="oxy-card mt-3"><div class="oxy-card-title">Add stage</div>' + stageForm() + '</div>',
      submitText: 'Add stage',
      onSubmit: function (vals) {
        return API.api('/enterprise/crm/stages', { method: 'POST', body: { pipelineKey: pipe.pipelineKey || 'default', label: vals.label, stageType: vals.stageType, probability: vals.probability, color: vals.color } })
          .then(function () { API.notify('Stage added.'); return API.loadSection('crm-board'); });
      }
    });
    var list = wrap.querySelector('[data-stage-list]');
    var dragRow = null;
    list.addEventListener('dragstart', function (ev) { dragRow = ev.target.closest('.oxy-stage-row'); if (dragRow) dragRow.classList.add('is-dragging'); });
    list.addEventListener('dragover', function (ev) {
      if (!dragRow) return;
      ev.preventDefault();
      var over = ev.target.closest('.oxy-stage-row');
      if (!over || over === dragRow) return;
      var rect = over.getBoundingClientRect();
      list.insertBefore(dragRow, (ev.clientY - rect.top) > rect.height / 2 ? over.nextSibling : over);
    });
    list.addEventListener('drop', function (ev) { ev.preventDefault(); });
    list.addEventListener('dragend', function () {
      if (!dragRow) return;
      dragRow.classList.remove('is-dragging');
      dragRow = null;
      var order = Array.prototype.map.call(list.querySelectorAll('.oxy-stage-row'), function (r) { return r.getAttribute('data-stage-id'); });
      API.api('/enterprise/crm/stages', { method: 'PUT', body: { pipelineKey: pipe.pipelineKey || 'default', order: order } })
        .then(function () { API.notify('Stage order saved.'); })
        .catch(function (err) { API.notify(err.message, 'error'); });
    });
    list.addEventListener('click', function (ev) {
      var edit = ev.target.closest('[data-stage-edit]');
      var rm = ev.target.closest('[data-stage-remove]');
      var id = (edit || rm) ? (edit || rm).getAttribute(edit ? 'data-stage-edit' : 'data-stage-remove') : null;
      if (!id) return;
      var s = stages.filter(function (x) { return x.id === id; })[0];
      if (!s) return;
      if (edit) {
        API.openModal({
          title: 'Edit stage', html: stageForm(s), submitText: 'Save stage',
          onSubmit: function (vals) {
            return API.api('/enterprise/crm/stages', { method: 'PUT', body: { id: s.id, label: vals.label, stageType: vals.stageType, probability: vals.probability, color: vals.color } })
              .then(function () { API.notify('Stage updated.'); return API.loadSection('crm-board'); });
          }
        });
        return;
      }
      var others = stages.filter(function (x) { return x.id !== id; }).map(function (x) { return { value: x.stageKey, label: x.label }; });
      API.openModal({
        title: 'Remove stage "' + s.label + '"',
        subtitle: 'Leads currently in this stage will move to the stage you choose. Their history is kept.',
        html: H.field('Move leads to', H.selectHtml('moveTo', others, others[0] ? others[0].value : '')),
        submitText: 'Remove stage',
        onSubmit: function (vals) {
          return API.api('/enterprise/crm/stages/' + encodeURIComponent(s.id) + H.qs({ moveTo: vals.moveTo }), { method: 'DELETE' })
            .then(function () { API.notify('Stage removed.'); return API.loadSection('crm-board'); });
        }
      });
    });
  });

  API_FORM('kbFilter', function (form) {
    var v = H.formValues(form);
    KB.q = v.q || ''; KB.ownerId = v.ownerId || ''; KB.priority = v.priority || '';
    return API.loadSection('crm-board');
  });

  /* =====================================================================
   * Coupons
   * ===================================================================== */
  var CP = { q: '', state: '', discountType: '', branchId: '', appliesTo: '', kind: '', page: 1, sort: 'createdAt', dir: 'desc' };
  var couponFilterParams = function () { return { q: CP.q, state: CP.state, discountType: CP.discountType, branchId: CP.branchId, appliesTo: CP.appliesTo, kind: CP.kind }; };
  var COUPON_SCOPES = [{ value: 'any', label: 'Any purchase' }, { value: 'membership', label: 'Memberships' }, { value: 'plan', label: 'A specific plan' }, { value: 'pt', label: 'Personal training' }, { value: 'product', label: 'Products' }];
  var COUPON_STATES = [
    { value: '', label: 'All (not archived)' }, { value: 'active', label: 'Active' }, { value: 'scheduled', label: 'Scheduled' },
    { value: 'expired', label: 'Expired' }, { value: 'exhausted', label: 'Fully used' }, { value: 'lifetime', label: 'Lifetime' },
    { value: 'inactive', label: 'Inactive' }, { value: 'archived', label: 'Archived' }
  ];

  function couponCan(action) {
    return API.isRoot() || API.isAdmin() || API.can('coupons', action) || API.hasModulePerm('financials', action);
  }

  function couponValueLabel(c) {
    return c.discountType === 'percent' ? (Number(c.discountValue) + '%' + (c.maxDiscount ? ' (max ' + H.fmtMoney(c.maxDiscount, CURRENCY) + ')' : '')) : H.fmtMoney(c.discountValue, CURRENCY);
  }

  async function renderCoupons() {
    var res = await API.api('/enterprise/coupons' + H.qs(Object.assign(couponFilterParams(), { page: CP.page, limit: 25, sort: CP.sort, dir: CP.dir })));
    var rows = res.coupons || [];
    var total = res.total || 0, pages = Math.max(1, Math.ceil(total / (res.limit || 25)));
    var sortTh = function (label, key) {
      return '<th><button type="button" class="oxy-sort' + (CP.sort === key ? ' is-active' : '') + '" data-ent-action="couponSort" data-key="' + key + '">' + H.esc(label) + (CP.sort === key ? (CP.dir === 'asc' ? ' ▲' : ' ▼') : '') + '</button></th>';
    };
    var html = H.pageHeader('Coupons & Offers', 'Generate unique promotional codes for memberships, PT and campaigns. Usage limits are enforced at redemption.',
      (couponCan('create') ? '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="couponNew"><span class="material-symbols-outlined">add</span>New Coupon</button>' +
        '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="couponBulk"><span class="material-symbols-outlined">library_add</span>Bulk Generate</button>' : '') +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="couponCheck"><span class="material-symbols-outlined">fact_check</span>Check Code</button>' +
      (couponCan('export') ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="couponExport"><span class="material-symbols-outlined">download</span>Export CSV</button>' : ''));
    html += H.card('', '<form data-ent-form="couponFilter" class="oxy-form-grid">' +
      H.field('Search', H.inputHtml('q', CP.q, { placeholder: 'Code, campaign or description' })) +
      H.field('Status', H.selectHtml('state', COUPON_STATES, CP.state)) +
      H.field('Type', H.selectHtml('discountType', [{ value: '', label: 'Any type' }, { value: 'percent', label: 'Percentage' }, { value: 'fixed', label: 'Fixed amount' }], CP.discountType)) +
      H.field('Applies to', H.selectHtml('appliesTo', [{ value: '', label: 'Anything' }].concat(COUPON_SCOPES.slice(1)), CP.appliesTo)) +
      H.field('Kind', H.selectHtml('kind', [{ value: '', label: 'All coupons' }, { value: 'referral', label: 'Referral' }, { value: 'campaign', label: 'Campaign' }], CP.kind)) +
      H.field('Branch', H.selectHtml('branchId', [{ value: '', label: 'Any branch' }, { value: 'all', label: 'All-branch coupons' }].concat(H.branchOptions('', { all: false })), CP.branchId)) +
      '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    var body = rows.length ? '<div class="oxy-table-wrap oxy-scroll-y"><table class="oxy-table oxy-table-nowrap"><thead><tr>' +
      sortTh('Code', 'code') + '<th>Type</th>' + sortTh('Value', 'discountValue') + '<th>Applies To</th>' + sortTh('Branch', 'branchId') + sortTh('Starts', 'startsAt') + sortTh('Expires', 'expiresAt') + '<th>Lifetime</th>' + sortTh('Limit', 'usageLimit') + sortTh('Used', 'usedCount') + '<th>Remaining</th><th>Status</th><th>Created By</th><th></th></tr></thead><tbody>' +
      rows.map(function (c) {
        return '<tr><td class="font-mono font-semibold">' + H.esc(c.code) + (Number(c.isReferral) ? ' ' + H.badge('Referral', 'blue') : '') + (c.campaign ? '<div class="text-[10px] text-slate-500 font-sans">' + H.esc(c.campaign) + '</div>' : '') + '</td>' +
          '<td>' + H.esc(c.discountType === 'percent' ? 'Percentage' : 'Fixed') + '</td>' +
          '<td>' + H.esc(couponValueLabel(c)) + (Number(c.minPurchase) ? '<div class="text-[10px] text-slate-500">Min ' + H.esc(H.fmtMoney(c.minPurchase, CURRENCY)) + '</div>' : '') + '</td>' +
          '<td>' + H.esc(H.prettyLabel(c.appliesTo)) + (c.planId ? ': ' + H.esc(c.planId) : '') + (c.audience !== 'any' ? '<div class="text-[10px] text-slate-500">' + H.esc(H.prettyLabel(c.audience)) + '</div>' : '') + '</td>' +
          '<td>' + H.esc(c.branchId === 'all' ? 'All branches' : c.branchId) + '</td>' +
          '<td>' + H.esc(c.startsAt ? H.fmtDate(c.startsAt, false) : 'Immediately') + '</td>' +
          '<td>' + H.esc(c.expiresAt ? H.fmtDate(c.expiresAt, false) : '—') + '</td>' +
          '<td>' + (c.expiresAt ? 'No' : H.badge('Lifetime', 'purple')) + '</td>' +
          '<td>' + H.esc(c.usageLimit === null ? 'Unlimited' : c.usageLimit) + '</td>' +
          '<td>' + H.esc(c.usedCount) + '</td>' +
          '<td>' + H.esc(c.remaining === null ? 'Unlimited' : c.remaining) + '</td>' +
          '<td>' + H.statusBadge(c.state) + '</td>' +
          '<td>' + H.esc(c.createdByName || '—') + '<div class="text-[10px] text-slate-500">' + H.esc(H.fmtDate(c.createdAt, false)) + '</div></td>' +
          '<td><div class="oxy-row-actions"><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="couponView" data-id="' + H.esc(c.id) + '">View</button>' +
          (couponCan('edit') && c.state !== 'archived' ? '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="couponToggle" data-id="' + H.esc(c.id) + '" data-status="' + (c.status === 'active' ? 'inactive' : 'active') + '">' + (c.status === 'active' ? 'Deactivate' : 'Activate') + '</button>' : '') +
          (couponCan('delete') && c.state !== 'archived' ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-ent-action="couponArchive" data-id="' + H.esc(c.id) + '">Archive</button>' : '') +
          '</div></td></tr>';
      }).join('') + '</tbody></table></div>' : H.emptyHtml('No coupons match. Create one or generate a batch.');
    body += '<div class="oxy-pager"><span>' + total + ' coupons</span><span class="oxy-row-actions"><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="couponPage" data-page="' + (CP.page - 1) + '"' + (CP.page <= 1 ? ' disabled' : '') + '>Previous</button><span>Page ' + CP.page + ' / ' + pages + '</span><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="couponPage" data-page="' + (CP.page + 1) + '"' + (CP.page >= pages ? ' disabled' : '') + '>Next</button></span></div>';
    html += H.card('Coupons (' + total + ')', body);
    return html;
  }

  function couponRulesForm(isBulk) {
    return '<div class="oxy-form-grid">' +
      (isBulk ? H.field('Quantity', H.inputHtml('quantity', 50, { type: 'number', min: 1, max: 5000, required: true })) : H.field('Code (optional)', H.inputHtml('code', '', { placeholder: 'Leave blank to generate' }))) +
      H.field('Prefix', H.inputHtml('prefix', '', { placeholder: 'e.g. NEWYEAR' })) +
      H.field('Code length', H.inputHtml('length', 8, { type: 'number', min: 6, max: 16 })) +
      H.field('Discount type', H.selectHtml('discountType', [{ value: 'percent', label: 'Percentage' }, { value: 'fixed', label: 'Fixed amount' }], 'percent')) +
      H.field('Discount value', H.inputHtml('discountValue', '', { type: 'number', min: 0, step: '0.01', required: true })) +
      H.field('Maximum discount', H.inputHtml('maxDiscount', '', { type: 'number', min: 0, step: '0.01', placeholder: 'No cap' })) +
      H.field('Minimum purchase', H.inputHtml('minPurchase', 0, { type: 'number', min: 0, step: '0.01' })) +
      H.field('Applies to', H.selectHtml('appliesTo', COUPON_SCOPES, 'any')) +
      H.field('Plan (when applying to a specific plan)', H.inputHtml('planId', '', { placeholder: 'e.g. Monthly, Quarterly, Yearly' })) +
      H.field('Customer type', H.selectHtml('audience', [{ value: 'any', label: 'Anyone' }, { value: 'new_member', label: 'New members' }, { value: 'renewal', label: 'Renewals' }, { value: 'referral', label: 'Referrals' }], 'any')) +
      H.field('Branch', H.selectHtml('branchId', H.branchOptions('all', { all: true }), (API.isAdmin() || API.isRoot() || API.role() === 'global_manager') ? 'all' : H.activeBranchFilter())) +
      H.field('Starts', H.inputHtml('startsAt', '', { type: 'date' })) +
      H.field('Expires', H.inputHtml('expiresAt', '', { type: 'date' })) +
      '<div class="flex items-end">' + H.checkboxHtml('lifetime', false, 'Lifetime (no expiry)') + '</div>' +
      H.field('Total usage limit', H.inputHtml('usageLimit', '', { type: 'number', min: 1, placeholder: 'Unlimited' })) +
      H.field('Uses per customer', H.inputHtml('perCustomerLimit', 1, { type: 'number', min: 0, placeholder: '0 = unlimited' })) +
      H.field('Campaign', H.inputHtml('campaign', '', { placeholder: 'Optional campaign name' })) +
      (isBulk ? '' : '<div class="flex items-end">' + H.checkboxHtml('isReferral', false, 'Referral coupon') + '</div>' +
        H.field('Referring member ID', H.inputHtml('referrerStudentId', '', { placeholder: 'Required for referral coupons; they cannot use it themselves' }))) +
    '</div>';
  }

  API_ACTION('couponNew', function () {
    API.openModal({
      title: 'New coupon', wide: true, html: couponRulesForm(false), submitText: 'Create coupon',
      onSubmit: function (vals) {
        return API.api('/enterprise/coupons', { method: 'POST', body: vals }).then(function (res) {
          API.notify('Coupon ' + res.coupon.code + ' created.');
          return API.loadSection('coupons');
        });
      }
    });
  });

  API_ACTION('couponBulk', function () {
    API.openModal({
      title: 'Bulk generate coupons', subtitle: 'Up to 5,000 unique codes per batch. Run more batches if you need more.', wide: true,
      html: couponRulesForm(true), submitText: 'Generate',
      onSubmit: function (vals) {
        return API.api('/enterprise/coupons/bulk', { method: 'POST', body: vals }).then(function (res) {
          API.notify(res.quantity + ' coupons generated.');
          return API.loadSection('coupons');
        });
      }
    });
  });

  API_ACTION('couponCheck', function () {
    API.openModal({
      title: 'Check a coupon', subtitle: 'Preview the discount without using the coupon.',
      html: '<div class="oxy-form-grid">' + H.field('Code', H.inputHtml('code', '', { required: true })) + H.field('Purchase amount', H.inputHtml('amount', '', { type: 'number', min: 0, step: '0.01', required: true })) +
        H.field('Applies to', H.selectHtml('appliesTo', [{ value: 'membership', label: 'Membership' }, { value: 'pt', label: 'Personal training' }, { value: 'product', label: 'Product' }], 'membership')) + '</div><div data-coupon-result></div>',
      submitText: 'Check',
      onSubmit: function (vals, form, wrap) {
        return API.api('/enterprise/coupons/validate', { method: 'POST', body: { code: vals.code, amount: vals.amount, appliesTo: vals.appliesTo, branchId: H.activeBranchFilter() } }).then(function (res) {
          wrap.querySelector('[data-coupon-result]').innerHTML = res.valid
            ? '<div class="oxy-state oxy-state-success">Valid. Discount ' + H.esc(H.fmtMoney(res.discountAmount, CURRENCY)) + ', payable ' + H.esc(H.fmtMoney(res.finalAmount, CURRENCY)) + '.</div>'
            : '<div class="oxy-state oxy-state-error">' + H.esc(res.reason) + '</div>';
          return false;
        });
      }
    });
  });

  API_ACTION('couponView', async function (ds) {
    var res = await API.api('/enterprise/coupons/' + encodeURIComponent(ds.id));
    var c = res.coupon;
    var reds = (res.redemptions || []).map(function (r) {
      return [H.esc(H.fmtDate(r.createdAt)), H.esc(r.customerName || r.customerId || '—'), H.esc((r.referenceType || '') + (r.referenceId ? ' ' + r.referenceId : '')), H.esc(H.fmtMoney(r.orderAmount, CURRENCY)), H.esc(H.fmtMoney(r.discountAmount, CURRENCY)), H.statusBadge(r.status),
        r.status === 'redeemed' && couponCan('edit') ? '<button type="button" class="oxy-btn oxy-btn-danger oxy-btn-sm" data-reverse="' + H.esc(r.id) + '">Reverse</button>' : ''];
    });
    var wrap = API.openModal({
      title: 'Coupon ' + c.code, wide: true, hideSubmit: true, cancelText: 'Close',
      html: H.detailList([
        ['Discount', couponValueLabel(c)], ['Applies to', H.prettyLabel(c.appliesTo)], ['Customer type', H.prettyLabel(c.audience)],
        ['Branch', c.branchId === 'all' ? 'All branches' : c.branchId], ['Valid from', c.startsAt ? H.fmtDate(c.startsAt) : 'Immediately'],
        ['Expires', c.expiresAt ? H.fmtDate(c.expiresAt) : 'Lifetime'], ['Usage', c.usedCount + ' of ' + (c.usageLimit === null ? 'unlimited' : c.usageLimit)],
        ['Per customer', c.perCustomerLimit === null ? 'Unlimited' : c.perCustomerLimit], ['Status', H.prettyLabel(c.state)], ['Created by', (c.createdByName || '—') + ' on ' + H.fmtDate(c.createdAt)]
      ]) + '<h4 class="oxy-card-title mt-3">Redemptions</h4>' + H.tableHtml(['When', 'Customer', 'Reference', 'Order', 'Discount', 'Status', ''], reds, { empty: 'Not used yet.' })
    });
    wrap.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-reverse]');
      if (!btn) return;
      var reason = window.prompt('Reason for reversing this redemption?');
      if (!reason) return;
      API.api('/enterprise/coupons/redemptions/' + encodeURIComponent(btn.getAttribute('data-reverse')) + '/reverse', { method: 'POST', body: { reason: reason } })
        .then(function () { API.notify('Redemption reversed.'); API.closeModal(); return API.loadSection('coupons'); })
        .catch(function (err) { API.notify(err.message, 'error'); });
    });
  });

  API_ACTION('couponToggle', function (ds) {
    return API.api('/enterprise/coupons/' + encodeURIComponent(ds.id), { method: 'PATCH', body: { status: ds.status } })
      .then(function () { API.notify(ds.status === 'active' ? 'Coupon activated.' : 'Coupon deactivated.'); return API.loadSection('coupons'); });
  });

  API_ACTION('couponArchive', function (ds) {
    return API.confirm('Archive this coupon? It can no longer be used, but its redemption history is kept.').then(function (ok) {
      if (!ok) return;
      return API.api('/enterprise/coupons/' + encodeURIComponent(ds.id), { method: 'DELETE' }).then(function () { API.notify('Coupon archived.'); return API.loadSection('coupons'); });
    });
  });

  API_ACTION('couponExport', function () {
    return API.download('/enterprise/coupons/export' + H.qs(couponFilterParams()), 'oxyfit_coupons.csv').then(function (name) { API.notify('Exported ' + name); });
  });

  API_ACTION('couponPage', function (ds) { CP.page = Math.max(1, parseInt(ds.page, 10) || 1); return API.loadSection('coupons'); });
  API_ACTION('couponSort', function (ds) {
    if (CP.sort === ds.key) CP.dir = CP.dir === 'asc' ? 'desc' : 'asc'; else { CP.sort = ds.key; CP.dir = 'desc'; }
    CP.page = 1;
    return API.loadSection('coupons');
  });
  API_FORM('couponFilter', function (form) {
    var v = H.formValues(form);
    CP.q = v.q || ''; CP.state = v.state || ''; CP.discountType = v.discountType || ''; CP.branchId = v.branchId || ''; CP.appliesTo = v.appliesTo || ''; CP.kind = v.kind || ''; CP.page = 1;
    return API.loadSection('coupons');
  });

  /* =====================================================================
   * ROOT: lead code format
   * ===================================================================== */
  async function renderLeadCodeFormat() {
    var res = await API.api('/enterprise/crm/lead-code-format');
    var c = res.config;
    return H.pageHeader('Lead Code Format', 'Platform-wide format for human-readable enquiry codes. Changes apply to new leads only; issued codes are never changed or reused.') +
      H.card('Format', '<form data-ent-form="leadCodeSave" class="space-y-3">' +
        '<div class="oxy-form-grid">' +
          H.field('Prefix', H.inputHtml('prefix', c.prefix, { required: true })) +
          H.field('Format', H.inputHtml('format', c.format, { required: true })) +
          H.field('Sequence digits', H.inputHtml('padding', c.padding, { type: 'number', min: 3, max: 10 })) +
          H.field('Uniqueness', H.selectHtml('scope', [{ value: 'global', label: 'Unique across the platform' }, { value: 'tenant', label: 'Separate sequence per organisation' }], c.scope)) +
          H.field('Sequence reset', H.selectHtml('resetPolicy', [{ value: 'yearly', label: 'Restart every year' }, { value: 'never', label: 'Never restart' }], c.resetPolicy)) +
        '</div>' +
        '<p class="text-[11px] text-slate-500">Tokens: <code>{PREFIX}</code> <code>{YYYY}</code> <code>{YY}</code> <code>{MM}</code> <code>{BRANCH}</code> <code>{SEQ}</code>. A yearly restart requires a year token.</p>' +
        '<div class="oxy-state">Next code preview: <strong class="font-mono" data-lc-preview>' + H.esc(res.preview) + '</strong></div>' +
        '<div class="oxy-row-actions"><button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="leadCodePreview">Preview</button><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Save format</button></div>' +
      '</form>');
  }

  API_ACTION('leadCodePreview', function () {
    var form = document.querySelector('#oxy-ent-content form[data-ent-form="leadCodeSave"]');
    var vals = H.formValues(form);
    vals.previewOnly = true;
    return API.api('/enterprise/crm/lead-code-format', { method: 'POST', body: vals }).then(function (res) {
      var el = document.querySelector('[data-lc-preview]');
      if (el) el.textContent = res.preview;
    });
  });
  API_FORM('leadCodeSave', function (form) {
    return API.api('/enterprise/crm/lead-code-format', { method: 'PUT', body: H.formValues(form) }).then(function (res) {
      API.notify(res.message || 'Saved.');
      return API.loadSection('lead-code-format');
    });
  });

  /* =====================================================================
   * Refunds and gateway reconciliation
   * ===================================================================== */
  var RF = { status: 'all', q: '' };
  function finCan(action) {
    return API.isRoot() || API.isAdmin() || API.hasModulePerm('financials', action);
  }
  function refundMethodLabel(r) {
    return r.method === 'gateway' ? H.prettyLabel(r.provider) + ' (automatic)' : 'Manual payout';
  }
  function refundActions(r) {
    var b = function (action, label, cls) {
      return '<button type="button" class="oxy-btn ' + (cls || 'oxy-btn-secondary') + ' oxy-btn-sm" data-ent-action="' + action + '" data-id="' + H.esc(r.id) + '">' + label + '</button>';
    };
    var out = '';
    if (r.status === 'requested' && finCan('approve')) out += b('refundApprove', 'Approve', 'oxy-btn-primary') + b('refundReject', 'Reject', 'oxy-btn-danger');
    if (r.status === 'approved' && r.method === 'manual' && finCan('refund')) out += b('refundComplete', 'Mark Paid Out', 'oxy-btn-primary');
    if (r.status === 'processing' && finCan('refund')) out += b('refundRefresh', 'Check Status');
    if (r.status === 'failed' && finCan('refund')) out += b('refundRetry', 'Retry');
    if ((r.status === 'failed' || (r.status === 'approved' && r.method === 'manual')) && finCan('approve')) out += b('refundCancel', 'Cancel', 'oxy-btn-danger');
    if (r.status === 'succeeded') out += b('refundVoucherPdf', 'Voucher PDF');
    return out;
  }

  async function renderRefunds() {
    var res = await API.api('/enterprise/refunds' + H.qs({ status: RF.status, q: RF.q, branchId: H.activeBranchFilter() }));
    var rows = res.refunds || [];
    var counts = res.counts || {};
    var stat = function (key, label) {
      var c = counts[key] || { count: 0, amount: 0 };
      return '<div class="oxy-card p-3"><div class="text-[11px] text-slate-500">' + label + '</div><div class="text-lg font-semibold">' + c.count + '</div><div class="text-[11px] text-slate-500">' + H.esc(H.fmtMoney(c.amount, CURRENCY)) + '</div></div>';
    };
    var html = H.pageHeader('Refunds', 'Request, approve and track refunds. Original payments and invoices are never changed; each completed refund posts its own ledger entry.',
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="refundFind"><span class="material-symbols-outlined">search</span>Refund a Payment</button>');
    html += '<div class="grid grid-cols-2 md:grid-cols-5 gap-3 mb-4">' + stat('requested', 'Awaiting approval') + stat('processing', 'Processing') + stat('approved', 'Approved, awaiting payout') + stat('succeeded', 'Refunded') + stat('failed', 'Failed') + '</div>';
    html += H.card('', '<form data-ent-form="refundFilter" class="oxy-form-grid">' +
      H.field('Search', H.inputHtml('q', RF.q, { placeholder: 'Member, payment, invoice or provider reference' })) +
      H.field('Status', H.selectHtml('status', ['all', 'requested', 'approved', 'processing', 'succeeded', 'failed', 'rejected', 'cancelled'].map(function (s) { return { value: s, label: s === 'all' ? 'All statuses' : H.prettyLabel(s) }; }), RF.status)) +
      '<div class="oxy-row-actions"><button type="submit" class="oxy-btn oxy-btn-primary oxy-btn-sm">Apply</button></div></form>');
    var body = rows.length ? '<div class="oxy-table-wrap oxy-scroll-y"><table class="oxy-table oxy-table-nowrap"><thead><tr><th>Requested</th><th>Member</th><th>Payment</th><th>Amount</th><th>Method</th><th>Status</th><th>Reason</th><th>Decision</th><th>Reference</th><th></th></tr></thead><tbody>' +
      rows.map(function (r) {
        var ref = r.providerRefundId || r.payoutReference || '';
        return '<tr><td>' + H.esc(H.fmtDate(r.createdAt)) + '<div class="text-[10px] text-slate-500">by ' + H.esc(r.requestedByName || '—') + '</div></td>' +
          '<td>' + H.esc(r.studentName || '—') + '</td>' +
          '<td class="font-mono text-[11px]">' + H.esc(r.paymentOrderId) + (r.invoiceId ? '<div class="text-[10px] text-slate-500">' + H.esc(r.invoiceId) + '</div>' : '') + '</td>' +
          '<td class="font-semibold">' + H.esc(H.fmtMoney(r.amount, r.currency || CURRENCY)) + '</td>' +
          '<td>' + H.esc(refundMethodLabel(r)) + '</td>' +
          '<td>' + H.statusBadge(r.status) + (r.failureReason ? '<div class="text-[10px] text-red-600 max-w-[220px] whitespace-normal">' + H.esc(r.failureReason) + '</div>' : '') + '</td>' +
          '<td class="max-w-[220px] whitespace-normal">' + H.esc(r.reason || '') + '</td>' +
          '<td>' + (r.decidedByName ? H.esc(r.decidedByName) + (Number(r.selfApproved) === 1 ? ' ' + H.badge('Self-approved', 'amber') : '') + '<div class="text-[10px] text-slate-500">' + H.esc(H.fmtDate(r.decidedAt)) + '</div>' : '—') + '</td>' +
          '<td class="font-mono text-[11px]">' + H.esc(ref || '—') + '</td>' +
          '<td><div class="oxy-row-actions">' + refundActions(r) + '</div></td></tr>';
      }).join('') + '</tbody></table></div>' : H.emptyHtml('No refunds yet. Start one from a completed payment in Payments, or use “Refund a Payment”.');
    return html + H.card('Refunds (' + rows.length + ')', body);
  }

  function refundRequestModal(orderId) {
    return API.api('/enterprise/refunds/payment/' + encodeURIComponent(orderId)).then(function (res) {
      var p = res.payment, s = res.summary;
      var cur = p.currency || CURRENCY;
      var history = (res.refunds || []).map(function (r) { return [H.esc(H.fmtDate(r.createdAt)), H.esc(H.fmtMoney(r.amount, cur)), H.statusBadge(r.status), H.esc(r.reason || '')]; });
      var canRequest = p.status === 'paid' && s.refundable > 0;
      API.openModal({
        title: 'Refund payment', subtitle: (p.studentName || 'Member') + ' · ' + p.id, wide: true,
        submitText: 'Request refund', hideSubmit: !canRequest,
        html: H.detailList([
          ['Paid', H.fmtMoney(s.paid, cur)], ['Already refunded', H.fmtMoney(s.refunded, cur)],
          ['Pending refunds', H.fmtMoney(Math.max(0, s.committed - s.refunded), cur)], ['Refundable now', H.fmtMoney(s.refundable, cur)],
          ['Method', res.gateway ? H.prettyLabel(p.provider) + ' will refund automatically after approval' : 'Manual payout after approval']
        ]) + (res.gatewayNote ? '<div class="oxy-state mt-2">' + H.esc(res.gatewayNote) + '</div>' : '') +
          (canRequest ? '<div class="oxy-form-grid mt-3">' +
            H.field('Refund amount', H.inputHtml('amount', s.refundable, { type: 'number', min: 0.01, max: s.refundable, step: '0.01', required: true })) +
            H.field('Reason', H.inputHtml('reason', '', { required: true, placeholder: 'Why is this being refunded?' })) + '</div>'
            : '<div class="oxy-state mt-3">Nothing left to refund on this payment.</div>') +
          '<h4 class="oxy-card-title mt-3">Refund history</h4>' + H.tableHtml(['When', 'Amount', 'Status', 'Reason'], history, { empty: 'No refunds on this payment.' }),
        onSubmit: function (vals) {
          return API.api('/enterprise/refunds', { method: 'POST', body: { paymentOrderId: p.id, amount: vals.amount, reason: vals.reason } }).then(function () {
            API.notify('Refund requested. It needs approval before any money is returned.');
            if (API.state && API.state.currentSection === 'refunds') return API.loadSection('refunds');
          });
        }
      });
    });
  }
  window.oxyfitOpenRefund = function (orderId) {
    if (!API) return;
    refundRequestModal(orderId).catch(function (err) { API.notify(err.message, 'error'); });
  };

  API_ACTION('refundFind', function () {
    API.openModal({
      title: 'Refund a payment', subtitle: 'Enter the payment ID shown in Payments.',
      html: '<div class="oxy-form-grid">' + H.field('Payment ID', H.inputHtml('orderId', '', { required: true })) + '</div>',
      submitText: 'Continue',
      onSubmit: function (vals) {
        return refundRequestModal(String(vals.orderId || '').trim()).then(function () { return false; });
      }
    });
  });
  var refundPost = function (id, op, body, message) {
    return API.api('/enterprise/refunds/' + encodeURIComponent(id) + '/' + op, { method: 'POST', body: body || {} }).then(function (res) {
      var r = res.refund || {};
      API.notify(r.status === 'failed' ? 'Refund failed: ' + (r.failureReason || 'see details') : message, r.status === 'failed' ? 'error' : undefined);
      return API.loadSection('refunds');
    });
  };
  API_ACTION('refundVoucherPdf', function (ds) {
    return API.download('/enterprise/refunds/' + encodeURIComponent(ds.id) + '/pdf', 'refund_voucher.pdf').then(function (name) { API.notify('Downloaded ' + name); });
  });
  API_ACTION('refundApprove', function (ds) {
    return API.confirm('Approve this refund? Automatic gateway refunds are sent to the provider immediately.').then(function (ok) {
      if (ok) return refundPost(ds.id, 'decision', { decision: 'approve' }, 'Refund approved.');
    });
  });
  API_ACTION('refundReject', function (ds) {
    var note = window.prompt('Reason for rejecting this refund?');
    if (note) return refundPost(ds.id, 'decision', { decision: 'reject', note: note }, 'Refund rejected.');
  });
  API_ACTION('refundComplete', function (ds) {
    API.openModal({
      title: 'Record refund payout', subtitle: 'Enter the reference of the bank transfer, UPI or cash payout you made.',
      html: '<div class="oxy-form-grid">' + H.field('Payout reference', H.inputHtml('payoutReference', '', { required: true, placeholder: 'UTR / transaction / cheque number' })) + '</div>',
      submitText: 'Mark paid out',
      onSubmit: function (vals) { return refundPost(ds.id, 'complete', { payoutReference: vals.payoutReference }, 'Refund recorded as paid out.'); }
    });
  });
  API_ACTION('refundRefresh', function (ds) { return refundPost(ds.id, 'refresh', {}, 'Status updated from the provider.'); });
  API_ACTION('refundRetry', function (ds) { return refundPost(ds.id, 'retry', {}, 'Refund sent to the provider again.'); });
  API_ACTION('refundCancel', function (ds) {
    var note = window.prompt('Reason for cancelling this refund?');
    if (note) return refundPost(ds.id, 'cancel', { note: note }, 'Refund cancelled.');
  });
  API_FORM('refundFilter', function (form) {
    var v = H.formValues(form);
    RF.q = v.q || ''; RF.status = v.status || 'all';
    return API.loadSection('refunds');
  });

  async function renderReconciliation() {
    var res = await API.api('/enterprise/reconciliation');
    var runs = (res.runs || []).map(function (r) {
      return [H.esc(H.fmtDate(r.startedAt)), H.esc(H.prettyLabel(r.triggerSource)), H.esc(r.checkedCount), H.esc(r.matchedCount), H.esc(r.fixedCount),
        Number(r.mismatchCount) ? H.badge(String(r.mismatchCount), 'amber') : '0', Number(r.errorCount) ? H.badge(String(r.errorCount), 'red') : '0'];
    });
    var ex = (res.exceptions || []).map(function (i) {
      return [H.esc(H.fmtDate(i.createdAt)), H.esc(H.prettyLabel(i.entityType)), '<span class="font-mono text-[11px]">' + H.esc(i.entityId) + '</span>', H.esc(H.prettyLabel(i.provider || '')),
        H.esc(i.localStatus || '—') + ' / ' + H.esc(i.providerStatus || '—'), H.statusBadge(i.outcome), '<span class="whitespace-normal">' + H.esc(i.note || '') + '</span>'];
    });
    return H.pageHeader('Payment Reconciliation', 'Compares gateway payments and refunds with the provider. Pending items the provider confirms are completed or failed automatically; anything recorded as paid that the provider does not confirm is listed for review and never changed automatically. Runs every 15 minutes from cron.',
      '<button type="button" class="oxy-btn oxy-btn-primary oxy-btn-sm" data-ent-action="reconRun" data-paid="0"><span class="material-symbols-outlined">sync</span>Check Pending</button>' +
      '<button type="button" class="oxy-btn oxy-btn-secondary oxy-btn-sm" data-ent-action="reconRun" data-paid="1"><span class="material-symbols-outlined">fact_check</span>Also Verify Paid (7 days)</button>') +
      H.card('Needs review', H.tableHtml(['When', 'Type', 'Record', 'Provider', 'Local / provider', 'Outcome', 'Note'], ex, { empty: 'No mismatches or errors.' })) +
      H.card('Recent runs', H.tableHtml(['Started', 'Trigger', 'Checked', 'Matched', 'Fixed', 'Mismatch', 'Errors'], runs, { empty: 'No reconciliation runs yet.' }));
  }
  API_ACTION('reconRun', function (ds) {
    return API.api('/enterprise/reconciliation/run', { method: 'POST', body: { includePaid: ds.paid === '1' } }).then(function (res) {
      var s = res.stats;
      API.notify(res.gatewayConfigured
        ? 'Checked ' + s.checked + ': ' + s.fixed + ' fixed, ' + s.mismatch + ' need review, ' + s.error + ' errors.'
        : 'No payment gateway is configured; only in-progress refunds were checked (' + s.checked + ').');
      return API.loadSection('reconciliation');
    });
  });

  /* =====================================================================
   * Registration
   * ===================================================================== */
  // Declared without initialisers: API_ACTION/API_FORM run earlier in this file than this line.
  var pendingActions, pendingForms;
  function API_ACTION(name, fn) { (pendingActions = pendingActions || []).push([name, fn]); }
  function API_FORM(name, fn) { (pendingForms = pendingForms || []).push([name, fn]); }

  function canSeeCrm() {
    if (!API || API.isMember()) return false;
    if (API.isRoot() || API.isAdmin()) return true;
    return ['global_manager', 'branch_manager', 'front_desk'].indexOf(API.role()) !== -1 || API.hasModulePerm('enquiries', 'view');
  }

  var FORM_PURPOSE_LABELS = { general: 'Form', enquiry: 'Enquiry', membership_registration: 'Membership registration', feedback: 'Feedback', pt_assessment: 'PT assessment', staff_onboarding: 'Staff onboarding', custom_workflow: 'Workflow' };

  async function renderMyForms() {
    var res = await API.api('/forms/available');
    var forms = res.forms || [];
    var html = H.pageHeader('My Forms', 'Forms your organisation has published for you. Responses are validated and saved securely.', '');
    if (!forms.length) return html + H.card('Available forms', H.emptyHtml('No forms are open for you right now.'));
    var rows = forms.map(function (f) {
      var status = f.canSubmit ? (f.mySubmissions ? H.badge('Submitted ' + f.mySubmissions + 'x', 'slate') : H.badge('Open', 'green')) : H.badge('Already submitted', 'slate');
      var open = f.canSubmit ? '<a class="oxy-btn oxy-btn-primary oxy-btn-sm" href="/form?slug=' + encodeURIComponent(f.slug) + '" target="_blank" rel="noopener">Open form</a>' : '';
      return [
        '<div class="font-semibold">' + H.esc(f.title) + '</div>' + (f.description ? '<div class="text-[11px] text-slate-500">' + H.esc(f.description) + '</div>' : ''),
        H.esc(FORM_PURPOSE_LABELS[f.purpose] || 'Form'),
        H.esc(f.endsAt ? H.fmtDate(f.endsAt) : 'No end date'),
        status,
        open
      ];
    });
    return html + H.card('Available forms', H.tableHtml(['Form', 'Type', 'Closes', 'Status', ''], rows));
  }

  function boot() {
    if (API) return true;
    if (!window.oxyfitEnterpriseApi) return false;
    API = window.oxyfitEnterpriseApi;
    H = API.h;
    (pendingActions || []).forEach(function (a) { API.actions[a[0]] = a[1]; });
    (pendingForms || []).forEach(function (f) { API.forms[f[0]] = f[1]; });
    API.registerSection({ key: 'analytics', label: 'Business Analytics', icon: 'insights', group: 'Overview', after: 'dashboard', allowed: dashboardAnalyticsAllowed, render: renderAnalyticsSection, afterRender: afterAnalyticsSection });
    API.registerSection({ key: 'crm-board', label: 'Sales Pipeline Board', icon: 'view_kanban', group: 'CRM', before: 'crm-leads', allowed: canSeeCrm, render: renderCrmBoard, afterRender: wireBoard });
    API.registerSection({ key: 'coupons', label: 'Coupons & Offers', icon: 'confirmation_number', group: 'Finance', after: 'invoices', allowed: function () { return !API.isMember() && couponCan('view'); }, render: renderCoupons });
    API.registerSection({ key: 'refunds', label: 'Refunds', icon: 'currency_exchange', group: 'Finance', after: 'coupons', allowed: function () { return !API.isMember() && finCan('view'); }, render: renderRefunds });
    API.registerSection({ key: 'reconciliation', label: 'Payment Reconciliation', icon: 'rule', group: 'Finance', after: 'refunds', allowed: function () { return !API.isMember() && finCan('reconcile'); }, render: renderReconciliation });
    API.registerSection({ key: 'my-forms', label: 'My Forms', icon: 'assignment', group: 'Overview', allowed: function () { return !API.isRoot(); }, render: renderMyForms });
    API.registerSection({ key: 'lead-code-format', label: 'Lead Code Format', icon: 'pin', group: 'Platform', allowed: function () { return API.isRoot(); }, render: renderLeadCodeFormat });
    return true;
  }

  if (!boot()) {
    var tries = 0;
    var t = setInterval(function () { if (boot() || ++tries > 40) clearInterval(t); }, 250);
  }
})();
