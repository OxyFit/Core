<?php
// OxyFit — Standalone published dynamic form page (unique public URL: /form?slug=...).
require_once __DIR__ . '/config/app.php';
$lockFile = __DIR__ . '/config/installed.lock';
$configFile = __DIR__ . '/config/database.php';
if (!file_exists($lockFile) || !file_exists($configFile)) {
    header('Location: /setup');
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
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
$csrfToken = getOrCreateCsrfToken();
$serverAuthUser = getCurrentUser();
$hostInstitutionId = resolveInstitutionIdByHost(getDB(), 'inst_default');
$brand = getSiteBrandingConfig(getDB(), $hostInstitutionId ?: 'inst_default', false);
$esc = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$slug = trim((string)($_GET['slug'] ?? ''));
if ($slug === '' && preg_match('#^/forms/([A-Za-z0-9_\-]+)/?$#', (string)(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: ''), $m)) {
    $slug = $m[1];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title id="html-title"><?= $esc($brand['appTitle']) ?> — Form</title>
  <meta name="theme-color" content="<?= $esc($brand['primaryColor']) ?>" />
  <meta name="robots" content="noindex, nofollow" />
  <link rel="icon" type="image/png" href="<?= $esc($brand['faviconUrl']) ?>" />
  <link rel="apple-touch-icon" href="<?= $esc($brand['appIcon']) ?>" />
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <style>
    :root { --brand: <?= $esc($brand['primaryColor']) ?>; --dark: #0F172B; --border: #e2e8f0; --muted: #64748b; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif; background: #f1f5f9; color: #0F172B; min-height: 100vh; }
    .wrap { max-width: 820px; margin: 0 auto; padding: 28px 16px 64px; }
    .topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 18px; }
    .brand img { height: 34px; width: auto; display: block; max-width: 220px; object-fit: contain; }
    .secure { font-size: 11px; color: var(--muted); }
    .card { background: #fff; border: 1px solid var(--border); border-radius: 10px; box-shadow: 0 10px 30px rgba(15,23,43,.06); overflow: hidden; }
    .card-head { padding: 24px 24px 18px; border-bottom: 1px solid var(--border); background: linear-gradient(135deg, rgba(218,9,45,.06), rgba(15,23,43,.03)); }
    .card-head h1 { margin: 0; font-size: 22px; line-height: 1.25; }
    .card-head p { margin: 8px 0 0; color: #475569; font-size: 13px; line-height: 1.55; white-space: pre-wrap; }
    .card-body { padding: 22px 24px 24px; }
    .progress { display: flex; align-items: center; gap: 10px; margin-bottom: 16px; font-size: 12px; color: var(--muted); }
    .progress-bar { height: 5px; flex: 1; background: #e2e8f0; border-radius: 10px; overflow: hidden; }
    .progress-bar > span { display: block; height: 100%; background: var(--brand); border-radius: 10px; transition: width .2s ease; }
    .grid { display: grid; grid-template-columns: 1fr; gap: 15px; }
    .field { display: flex; flex-direction: column; gap: 6px; }
    .field.half { grid-column: span 1; }
    .field.full { grid-column: 1 / -1; }
    @media (min-width: 680px) {
      .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .field.half { grid-column: span 1; }
      .field.third { grid-column: span 1; }
    }
    label.lbl { font-size: 12.5px; font-weight: 700; color: #334155; }
    label.lbl .req { color: var(--brand); }
    .desc { font-size: 11.5px; color: var(--muted); line-height: 1.45; }
    input[type=text], input[type=email], input[type=tel], input[type=number], input[type=date], input[type=time], input[type=url], select, textarea {
      width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 10px; font: inherit; font-size: 13.5px; color: #0F172B; background: #fff; outline: none;
    }
    input:focus, select:focus, textarea:focus { border-color: var(--brand); box-shadow: 0 0 0 3px rgba(218,9,45,.12); }
    input[type=checkbox], input[type=radio] { accent-color: var(--brand); width: 15px; height: 15px; }
    .choice { display: flex; align-items: flex-start; gap: 8px; font-size: 13px; color: #334155; padding: 4px 0; }
    .choices { display: flex; flex-direction: column; gap: 2px; }
    .section-head { grid-column: 1 / -1; padding: 8px 0 2px; border-bottom: 1px solid var(--border); }
    .section-head h3 { margin: 0 0 4px; font-size: 15px; }
    .description-block { grid-column: 1 / -1; font-size: 13px; color: #475569; line-height: 1.55; white-space: pre-wrap; }
    .field-error { display: none; font-size: 11.5px; color: #b91c1c; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 6px 8px; }
    .field-error.show { display: block; }
    .field.has-error input, .field.has-error select, .field.has-error textarea { border-color: #dc2626; }
    .btn-link { border: 0; background: transparent; color: var(--brand); font-weight: 700; font-size: 12px; cursor: pointer; padding: 4px; }
    .actions { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 22px; padding-top: 18px; border-top: 1px solid var(--border); }
    .btn { border: 0; border-radius: 10px; padding: 11px 20px; font: inherit; font-size: 13.5px; font-weight: 700; cursor: pointer; }
    .btn-primary { background: var(--brand); color: #fff; }
    .btn-primary:hover { filter: brightness(.93); }
    .btn-secondary { background: #f1f5f9; color: #334155; }
    .btn:disabled { opacity: .55; cursor: not-allowed; }
    .alert { border-radius: 10px; padding: 12px 14px; font-size: 13px; line-height: 1.5; margin-bottom: 16px; }
    .alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
    .alert-info { background: #f8fafc; border: 1px solid var(--border); color: #334155; }
    .alert-success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
    .repeat-wrap { grid-column: 1 / -1; }
    .repeat-row { display: flex; gap: 8px; align-items: flex-start; margin-bottom: 8px; }
    .repeat-row > :first-child { flex: 1; min-width: 0; }
    .repeat-remove { border: 1px solid var(--border); background: #fff; color: #b91c1c; border-radius: 9px; padding: 8px 10px; font: inherit; font-size: 12px; font-weight: 700; cursor: pointer; white-space: nowrap; }
    .repeat-add { border: 1px dashed #cbd5e1; background: #f8fafc; color: #334155; border-radius: 9px; padding: 8px 12px; font: inherit; font-size: 12px; font-weight: 700; cursor: pointer; }
    .repeat-note { font-size: 11px; color: var(--muted); margin-top: 2px; }
    .terms-box { border: 1px solid var(--border); background: #f8fafc; border-radius: 10px; padding: 12px; grid-column: 1 / -1; }
    .terms-box .choice { padding: 0; }
    .consent-text { font-size: 12px; color: #475569; white-space: pre-line; max-height: 180px; overflow: auto; margin-bottom: 8px; }
    .scale { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .scale-points { flex-direction: row; flex-wrap: wrap; gap: 6px; }
    .scale-point { flex-direction: column; align-items: center; gap: 2px; min-width: 32px; }
    .scale-label { font-size: 12px; color: #64748b; }
    .heading-block h2 { font-size: 18px; margin: 6px 0 2px; }
    .sig canvas { width: 100%; max-width: 520px; height: 150px; border: 1px dashed var(--border); border-radius: 10px; background: #fff; touch-action: none; display: block; }
    .sig-actions { display: flex; align-items: center; gap: 8px; margin: 6px 0; flex-wrap: wrap; }
    .cover-image { width: 100%; height: 150px; object-fit: cover; display: block; }
    body.layout-minimal { background: #fff; }
    body.layout-minimal .card { box-shadow: none; border-radius: 0; border-left: 0; border-right: 0; }
    .wrap.wide { max-width: 1020px; }
    @media (max-width: 520px) { .wrap { padding: 16px 10px 48px; } .card-head, .card-body { padding-left: 16px; padding-right: 16px; } .repeat-row { flex-direction: column; } .repeat-remove { align-self: flex-end; } }
    .success { text-align: center; padding: 34px 20px; }
    .success .icon { width: 58px; height: 58px; margin: 0 auto 14px; border-radius: 50%; background: #ecfdf5; color: #059669; display: flex; align-items: center; justify-content: center; font-size: 30px; font-weight: 800; }
    .success h2 { margin: 0 0 8px; font-size: 20px; }
    .success p { margin: 0; color: #475569; font-size: 13.5px; line-height: 1.55; }
    .ref { display: inline-block; margin-top: 12px; font-family: ui-monospace, monospace; font-size: 12px; background: #f1f5f9; border-radius: 8px; padding: 5px 10px; }
    .hidden { display: none !important; }
    .spinner { display: inline-block; width: 15px; height: 15px; border: 2px solid rgba(255,255,255,.5); border-top-color: #fff; border-radius: 50%; animation: spin .8s linear infinite; vertical-align: -2px; margin-right: 6px; }
    @keyframes spin { to { transform: rotate(360deg); } }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="topbar">
      <div class="brand"><img src="<?= $esc($brand['fullLogo'] ?? $brand['logoUrl'] ?? $brand['faviconUrl']) ?>" alt="<?= $esc($brand['appTitle']) ?>" /></div>
      <div class="secure"><?= $serverAuthUser ? 'Signed in as ' . $esc($serverAuthUser['name'] ?? $serverAuthUser['username'] ?? '') : 'Secure form' ?></div>
    </div>
    <div class="card">
      <div id="form-cover"></div>
      <div class="card-head">
        <h1 id="form-title">Loading form…</h1>
        <p id="form-description"></p>
      </div>
      <div class="card-body">
        <div id="form-alert" class="alert alert-info">Loading form details…</div>
        <div id="form-success" class="success hidden"></div>
        <form id="public-form" novalidate class="hidden">
          <div id="form-progress" class="progress hidden"><span id="form-progress-label"></span><div class="progress-bar"><span id="form-progress-fill" style="width:0%"></span></div></div>
          <div id="form-fields" class="grid"></div>
          <input type="hidden" id="form-token" value="" />
          <div class="hidden" aria-hidden="true"><input type="text" id="form-hp" name="website" tabindex="-1" autocomplete="off" /></div>
          <div class="actions">
            <button type="button" class="btn btn-secondary hidden" id="form-back">Back</button>
            <div style="margin-left:auto; display:flex; gap:8px; align-items:center;">
              <span class="secure hidden" id="form-page-indicator"></span>
              <button type="button" class="btn btn-primary" id="form-next">Next</button>
              <button type="submit" class="btn btn-primary" id="form-submit">Submit</button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>
  <script>
  (function () {
    'use strict';
    var API = '/api';
    var CSRF = <?= json_encode($csrfToken) ?>;
    var IS_AUTH = <?= $serverAuthUser ? 'true' : 'false' ?>;
    var slugFromServer = <?= json_encode($slug) ?>;
    var state = { form: null, currentPage: 1, formToken: '', busy: false };

    function $(sel) { return document.querySelector(sel); }
    function esc(v) { return String(v === null || v === undefined ? '' : v).replace(/[&<>"']/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]; }); }
    var DISPLAY_TYPES = ['section', 'heading', 'description', 'page_break'];
    function fieldId(f) { return 'pf_' + f.id; }
    function fieldById(id) { return (state.form.fields || []).find(function (x) { return x.id === id; }); }
    function fieldEl(f) { return document.querySelector('[data-field-id="' + (window.CSS && CSS.escape ? CSS.escape(f.id) : f.id) + '"]'); }

    function showAlert(msg, kind) {
      var el = $('#form-alert');
      el.className = 'alert alert-' + (kind || 'info');
      el.textContent = msg;
      el.classList.remove('hidden');
    }
    function hideAlert() { $('#form-alert').classList.add('hidden'); }

    function loadCaptcha() {
      if (IS_AUTH) return;
      var field = $('#form-token');
      if (field) field.value = '';
      fetch(API + '/public/form-token?scope=custom_form', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d || !d.formToken) throw new Error('bad');
          state.formToken = d.formToken;
          if (field) field.value = d.formToken;
        })
        .catch(function () { state.formToken = ''; });
    }

    function getValue(f) {
      var wrap = fieldEl(f);
      if (!wrap) return '';
      if (f.repeatable && f.type !== 'terms' && f.type !== 'consent') {
        var out = [];
        Array.prototype.slice.call(wrap.querySelectorAll('.repeat-row')).forEach(function (row) {
          var ctrl = row.querySelector('input, select, textarea');
          if (!ctrl) return;
          var val = ctrl.type === 'checkbox' ? (ctrl.checked ? ctrl.value || 'true' : '') : String(ctrl.value || '').trim();
          if (val !== '') out.push(val);
        });
        return out;
      }
      if (f.type === 'checkboxes' || f.type === 'multiselect') {
        return Array.prototype.slice.call(wrap.querySelectorAll('input:checked, select option:checked')).map(function (n) { return n.value; }).filter(function (v) { return v !== ''; });
      }
      if (f.type === 'consent' || f.type === 'terms') {
        var c = wrap.querySelector('input[type=checkbox]');
        return c && c.checked ? true : false;
      }
      if (f.type === 'radio' || f.type === 'scale') {
        var r = wrap.querySelector('input[type=radio]:checked');
        return r ? r.value : '';
      }
      if (f.type === 'signature') {
        var pad = wrap.querySelector('canvas[data-sig-pad]');
        if (pad && pad.getAttribute('data-drawn') === '1') return pad.toDataURL('image/png');
        var typed = wrap.querySelector('[name="' + f.id + '"]');
        return typed ? String(typed.value || '').trim() : '';
      }
      var el = wrap.querySelector('[name="' + f.id + '"]');
      if (!el) return '';
      if (el.type === 'checkbox') return el.checked ? true : false;
      return el.value;
    }

    function fieldVisible(f, data) {
      var c = f.conditional;
      if (!c || !c.fieldId) return true;
      var other = data[c.fieldId];
      if (Array.isArray(other)) other = other.join(',');
      other = other === undefined || other === null ? '' : String(other);
      var expected = c.value;
      if (expected !== null && typeof expected === 'object') expected = JSON.stringify(expected);
      expected = expected === undefined || expected === null ? '' : String(expected);
      switch (c.operator || 'equals') {
        case 'not_empty': return other.trim() !== '';
        case 'is_empty': return other.trim() === '';
        case 'not_equals': return other !== expected;
        case 'contains': return other.indexOf(expected) !== -1;
        case 'gt': return parseFloat(other) > parseFloat(expected);
        case 'lt': return parseFloat(other) < parseFloat(expected);
        default: return other === expected;
      }
    }

    function visibleIn(f, data) {
      if (!fieldVisible(f, data)) return false;
      var sec = f.sectionId ? fieldById(f.sectionId) : null;
      return !sec || fieldVisible(sec, data);
    }

    function pageVisible(pg, data) {
      var brk = (state.form.fields || []).find(function (x) { return x.type === 'page_break' && Number(x.page || 1) === pg; });
      return !brk || fieldVisible(brk, data || allData());
    }

    function allData() {
      var data = {};
      if (!state.form) return data;
      state.form.fields.forEach(function (f) { if (!DISPLAY_TYPES.includes(f.type)) data[f.id] = getValue(f); });
      return data;
    }

    function applyConditions() {
      var data = allData();
      state.form.fields.forEach(function (f) {
        var wrap = fieldEl(f);
        if (wrap) wrap.classList.toggle('hidden', !visibleIn(f, data));
      });
    }

    function fieldControlHtml(f, opts) {
      opts = opts || {};
      var type = f.type;
      var req = opts.noRequired ? '' : (f.required ? ' required' : '');
      var idAttr = opts.id ? ' id="' + esc(opts.id) + '"' : '';
      var nameAttr = opts.name ? ' name="' + esc(opts.name) + '"' : '';
      var aria = opts.ariaLabel ? ' aria-label="' + esc(opts.ariaLabel) + '"' : '';
      var v = opts.value !== undefined ? opts.value : (f.defaultValue || '');
      var optsList = f.options || [];
      var body = '';
      if (type === 'textarea' || type === 'address') {
        body = '<textarea' + idAttr + nameAttr + aria + ' rows="' + (type === 'address' ? 3 : 4) + '" maxlength="' + esc((f.validation && f.validation.maxLength) || (type === 'address' ? 500 : 5000)) + '"' + req + ' placeholder="' + esc(f.placeholder || '') + '">' + esc(v) + '</textarea>';
      } else if (type === 'dropdown') {
        body = '<select' + idAttr + nameAttr + aria + req + '><option value="">Select…</option>' + optsList.map(function (o) { return '<option value="' + esc(o.value) + '"' + (String(v) === String(o.value) ? ' selected' : '') + '>' + esc(o.label || o.value) + '</option>'; }).join('') + '</select>';
      } else if (type === 'multiselect') {
        body = '<select' + idAttr + nameAttr + aria + ' multiple size="' + Math.min(6, Math.max(2, optsList.length)) + '"' + req + '>' + optsList.map(function (o) { return '<option value="' + esc(o.value) + '">' + esc(o.label || o.value) + '</option>'; }).join('') + '</select>';
      } else if (type === 'radio') {
        body = '<div class="choices" role="radiogroup">' + optsList.map(function (o, i) { return '<label class="choice"><input type="radio" name="' + esc(opts.name || f.id) + '" value="' + esc(o.value) + '"' + (i === 0 && req ? ' required' : '') + ' /><span>' + esc(o.label || o.value) + '</span></label>'; }).join('') + '</div>';
      } else if (type === 'checkboxes') {
        body = '<div class="choices">' + optsList.map(function (o) { return '<label class="choice"><input type="checkbox" name="' + esc(opts.name || f.id) + '" value="' + esc(o.value) + '" /><span>' + esc(o.label || o.value) + '</span></label>'; }).join('') + '</div>';
      } else if (type === 'yes_no') {
        body = '<select' + idAttr + nameAttr + aria + req + '><option value="">Select…</option>' + (String(v) === 'true' ? '<option value="true" selected>Yes</option>' : '<option value="true">Yes</option>') + (String(v) === 'false' ? '<option value="false" selected>No</option>' : '<option value="false">No</option>') + '</select>';
      } else if (type === 'scale') {
        var smin = Number((f.validation && f.validation.min) || 0) === 0 ? 0 : 1;
        var smax = Number((f.validation && f.validation.max) || 5);
        var pts = [];
        for (var sv = smin; sv <= smax; sv++) pts.push('<label class="choice scale-point"><input type="radio" name="' + esc(opts.name || f.id) + '" value="' + sv + '"' + (sv === smin && req ? ' required' : '') + (String(v) === String(sv) ? ' checked' : '') + ' /><span>' + sv + '</span></label>');
        body = '<div class="scale" role="radiogroup">' + (f.minLabel ? '<span class="scale-label">' + esc(f.minLabel) + '</span>' : '') + '<div class="choices scale-points">' + pts.join('') + '</div>' + (f.maxLabel ? '<span class="scale-label">' + esc(f.maxLabel) + '</span>' : '') + '</div>';
      } else if (type === 'rating') {
        var max = Number((f.validation && f.validation.max) || 5);
        body = '<select' + idAttr + nameAttr + aria + req + '><option value="">Select rating…</option>' + Array.from({ length: max }, function (_, i) { return '<option value="' + (i + 1) + '"' + (String(v) === String(i + 1) ? ' selected' : '') + '>' + (i + 1) + ' / ' + max + '</option>'; }).join('') + '</select>';
      } else if (type === 'file' || type === 'image') {
        body = '<input' + idAttr + nameAttr + aria + ' type="file"' + (type === 'image' ? ' accept="image/jpeg,image/png,image/webp,image/gif"' : ' accept=".jpg,.jpeg,.png,.webp,.pdf,.txt,.csv,.doc,.docx"') + req + ' />';
      } else if (type === 'signature') {
        body = '<div class="sig"><canvas data-sig-pad width="520" height="150" aria-label="Draw your signature"></canvas>' +
          '<div class="sig-actions"><button type="button" class="btn btn-secondary" data-sig-clear>Clear drawing</button><span class="desc">Draw above, or type your full name below.</span></div>' +
          '<input' + idAttr + nameAttr + aria + ' type="text" maxlength="200" placeholder="Type your full name to sign" value="' + esc(v) + '" /></div>';
      } else {
        var inputType = type === 'phone' ? 'tel' : (type === 'datetime' ? 'datetime-local' : (['email', 'number', 'date', 'time', 'url'].includes(type) ? type : 'text'));
        var minA = (f.validation && f.validation.min !== undefined && f.validation.min !== '') ? ' min="' + esc(f.validation.min) + '"' : '';
        var maxA = (f.validation && f.validation.max !== undefined && f.validation.max !== '' && type === 'number') ? ' max="' + esc(f.validation.max) + '"' : '';
        var maxL = (f.validation && f.validation.maxLength) ? ' maxlength="' + esc(f.validation.maxLength) + '"' : '';
        body = '<input' + idAttr + nameAttr + aria + ' type="' + inputType + '" value="' + esc(v) + '" placeholder="' + esc(f.placeholder || '') + '"' + minA + maxA + maxL + req + ' />';
      }
      return body;
    }

    function renderRepeatableField(f) {
      var minR = Math.max(1, Number(f.minRepeats || 1));
      var maxR = Math.max(minR, Number(f.maxRepeats || 10));
      var rows = '';
      for (var i = 0; i < minR; i++) {
        rows += '<div class="repeat-row">' + fieldControlHtml(f, { name: f.id, ariaLabel: (f.label || 'Value') + ' entry ' + (i + 1) }) + '<button type="button" class="repeat-remove" data-repeat-remove="1" aria-label="Remove entry">Remove</button></div>';
      }
      var desc = f.description ? '<div class="desc">' + esc(f.description) + '</div>' : '';
      return '<div class="field full repeat-wrap" data-field-id="' + esc(f.id) + '" data-repeatable="1" data-min="' + minR + '" data-max="' + maxR + '">'
        + '<label class="lbl">' + esc(f.label || '') + (f.required ? ' <span class="req">*</span>' : '') + '</label>' + desc
        + '<div class="repeat-rows">' + rows + '</div>'
        + '<button type="button" class="repeat-add" data-repeat-add="1">+ Add another</button>'
        + '<div class="repeat-note">Add between ' + minR + ' and ' + maxR + ' entries.</div>'
        + '<div class="field-error" data-error-for="' + esc(f.id) + '"></div></div>';
    }

    function renderField(f) {
      var type = f.type;
      if (type === 'section') {
        return '<div class="section-head" data-field-id="' + esc(f.id) + '"><h3>' + esc(f.label || '') + '</h3>' + (f.description ? '<div class="desc">' + esc(f.description) + '</div>' : '') + '</div>';
      }
      if (type === 'description') {
        return '<div class="description-block" data-field-id="' + esc(f.id) + '">' + esc(f.description || f.label || '') + '</div>';
      }
      if (type === 'heading') {
        return '<div class="section-head heading-block" data-field-id="' + esc(f.id) + '"><h2>' + esc(f.label || '') + '</h2>' + (f.description ? '<div class="desc">' + esc(f.description) + '</div>' : '') + '</div>';
      }
      if (type === 'page_break') {
        return '<div class="section-head" data-field-id="' + esc(f.id) + '">' + (f.label && f.label !== 'Page break' ? '<h3>' + esc(f.label) + '</h3>' : '') + (f.description ? '<div class="desc">' + esc(f.description) + '</div>' : '') + '</div>';
      }
      if (f.repeatable) return renderRepeatableField(f);
      var req = f.required ? ' required' : '';
      var label = '<label class="lbl" for="' + esc(fieldId(f)) + '">' + esc(f.label || '') + (f.required ? ' <span class="req">*</span>' : '') + '</label>';
      var desc = f.description ? '<div class="desc">' + esc(f.description) + '</div>' : '';
      var body = '';
      if (type === 'consent') {
        body = '<div class="terms-box">' + (f.consentText ? '<div class="consent-text">' + esc(f.consentText) + '</div>' : '') + '<label class="choice"><input type="checkbox" id="' + esc(fieldId(f)) + '" name="' + esc(f.id) + '"' + req + ' /><span>' + esc(f.label || 'I consent') + '</span></label>' + desc + '</div>';
        label = '';
      } else if (type === 'terms') {
        body = '<div class="terms-box"><label class="choice"><input type="checkbox" id="' + esc(fieldId(f)) + '" name="' + esc(f.id) + '"' + req + ' /><span>' + esc(f.termsLabel || f.label || 'I accept the terms') + '</span></label>' + desc + '</div>';
        label = '';
      } else {
        body = fieldControlHtml(f, { id: fieldId(f), name: f.id });
        if (type === 'signature') body += '<div class="desc">Your signature is stored securely with this response.</div>';
        else if (type === 'file' || type === 'image') body += '<div class="desc">Max ' + esc((f.validation && f.validation.maxSizeMb) || 5) + ' MB. ' + esc(type === 'image' ? 'JPG, PNG, WebP or GIF.' : 'JPG, PNG, WebP, PDF, TXT, CSV, DOC or DOCX.') + '</div>';
      }
      var col = f.width === 'half' || f.width === 'third' ? 'half' : 'full';
      if (type === 'consent' || type === 'terms') col = 'full';
      return '<div class="field ' + col + '" data-field-id="' + esc(f.id) + '">' + label + desc + body + '<div class="field-error" data-error-for="' + esc(f.id) + '"></div></div>';
    }

    function render() {
      var form = state.form;
      var isMulti = (form.pageCount || 1) > 1;
      if (isMulti) {
        document.querySelectorAll('.form-page').forEach(function (p) { p.classList.add('hidden'); });
        var page = document.querySelector('.form-page[data-page="' + state.currentPage + '"]');
        if (page) page.classList.remove('hidden');
        $('#form-progress').classList.remove('hidden');
        $('#form-progress-label').textContent = 'Page ' + state.currentPage + ' of ' + form.pageCount;
        $('#form-progress-fill').style.width = Math.round(((state.currentPage - 1) / Math.max(1, form.pageCount - 1)) * 100) + '%';
        $('#form-back').classList.toggle('hidden', state.currentPage <= 1);
        var lastPage = lastVisiblePage();
        $('#form-next').classList.toggle('hidden', state.currentPage >= lastPage);
        $('#form-submit').classList.toggle('hidden', state.currentPage < lastPage);
      } else {
        $('#form-progress').classList.add('hidden');
        $('#form-back').classList.add('hidden');
        $('#form-next').classList.add('hidden');
        $('#form-submit').classList.remove('hidden');
      }
      applyConditions();
    }

    function showFieldError(id, msg) {
      var f = (state.form.fields || []).find(function (x) { return x.id === id; });
      var wrap = f ? fieldEl(f) : document.querySelector('[data-error-for="' + id + '"]')?.closest('[data-field-id]');
      var err = document.querySelector('[data-error-for="' + id + '"]');
      if (err) { err.textContent = msg || ''; err.classList.toggle('show', !!msg); }
      if (wrap) wrap.classList.toggle('has-error', !!msg);
    }
    function clearErrors() {
      document.querySelectorAll('[data-error-for]').forEach(function (e) { e.textContent = ''; e.classList.remove('show'); });
      document.querySelectorAll('.field.has-error').forEach(function (e) { e.classList.remove('has-error'); });
    }

    function validatePage(page) {
      var ok = true;
      var data = allData();
      (state.form.fields || []).forEach(function (f) {
        if (DISPLAY_TYPES.includes(f.type)) return;
        if (page && Number(f.page || 1) !== page) return;
        if (page && !pageVisible(page, data)) return;
        if (!visibleIn(f, data)) return;
        var val = data[f.id];
        var empty = val === '' || val === null || val === undefined || val === false || (Array.isArray(val) && val.length === 0);
        if (empty) {
          if (f.required) { showFieldError(f.id, (f.label || 'This field') + ' is required.'); ok = false; }
          return;
        }
        if (f.repeatable && Array.isArray(val)) {
          var minR = Math.max(1, Number(f.minRepeats || 1));
          var maxR = Math.max(minR, Number(f.maxRepeats || 10));
          if (val.length < minR) { showFieldError(f.id, (f.label || 'This field') + ' requires at least ' + minR + ' entries.'); ok = false; }
          if (val.length > maxR) { showFieldError(f.id, (f.label || 'This field') + ' allows at most ' + maxR + ' entries.'); ok = false; }
        }
      });
      return ok;
    }

    function readFileValue(input) {
      return new Promise(function (resolve, reject) {
        var file = input.files && input.files[0];
        if (!file) { resolve(''); return; }
        var reader = new FileReader();
        reader.onload = function () { resolve(String(reader.result || '')); };
        reader.onerror = function () { reject(new Error('Could not read the selected file.')); };
        reader.readAsDataURL(file);
      });
    }

    async function collectPayload() {
      var data = allData();
      var fileFields = (state.form.fields || []).filter(function (f) { return f.type === 'file' || f.type === 'image'; });
      for (var i = 0; i < fileFields.length; i++) {
        var f = fileFields[i];
        var wrap = fieldEl(f);
        var input = wrap ? wrap.querySelector('input[type=file]') : null;
        if (input && input.files && input.files[0]) {
          var maxMb = Number((f.validation && f.validation.maxSizeMb) || 5);
          if (input.files[0].size > maxMb * 1024 * 1024) throw new Error((f.label || 'File') + ' must be ' + maxMb + ' MB or smaller.');
          data[f.id] = await readFileValue(input);
        }
      }
      return data;
    }

    async function submitForm(ev) {
      ev.preventDefault();
      if (state.busy) return;
      clearErrors();
      var form = $('#public-form');
      var allPages = state.form.pageCount || 1;
      for (var p = 1; p <= allPages; p++) {
        if (!validatePage(p)) {
          state.currentPage = p;
          render();
          showAlert('Please complete the highlighted required fields.', 'error');
          return;
        }
      }
      if (!IS_AUTH) {
        if (!state.formToken) { await loadCaptcha(); }
        if (!state.formToken) { showAlert('Your form session expired. Please try submitting again.', 'info'); return; }
      }
      state.busy = true;
      var submitBtn = $('#form-submit');
      var originalLabel = submitBtn.textContent;
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<span class="spinner"></span>Submitting…';
      try {
        var data = await collectPayload();
        var payload = {
          formId: state.form.id,
          slug: state.form.slug,
          data: data,
          website: ($('#form-hp') && $('#form-hp').value) || ''
        };
        if (!IS_AUTH) {
          payload.formToken = state.formToken;
        }
        var headers = { 'Content-Type': 'application/json' };
        if (IS_AUTH) headers['X-CSRF-Token'] = CSRF;
        var res = await fetch(API + '/public/forms/submit', {
          method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: headers, body: JSON.stringify(payload)
        });
        var body = {};
        try { body = await res.json(); } catch (e) {}
        if (!res.ok || !body.success) {
          var msg = body.error || 'We could not submit your response. Please try again.';
          var fe = body.fieldErrors || {};
          var anyField = false;
          Object.keys(fe).forEach(function (k) {
            var m = Array.isArray(fe[k]) ? fe[k][0] : fe[k];
            if (k === 'formToken') {
              // Form session expired — quiet retry token fetch; message shown via alert.
            } else {
              showFieldError(k, String(m));
              anyField = true;
            }
          });
          showAlert(msg, 'error');
          if ((fe.formToken || /security|verification|form session/i.test(msg)) && !IS_AUTH) loadCaptcha();
          if (anyField) {
            var firstErr = document.querySelector('.field.has-error');
            if (firstErr) firstErr.scrollIntoView({ behavior: 'smooth', block: 'center' });
          }
          return;
        }
        form.classList.add('hidden');
        $('#form-alert').classList.add('hidden');
        var successEl = $('#form-success');
        successEl.innerHTML = '<div class="icon">✓</div><h2>Response received</h2><p>' + esc(body.message || 'Thank you. Your response has been received.') + '</p>' + (body.reference ? '<div class="ref">Reference: ' + esc(body.reference) + '</div>' : '');
        successEl.classList.remove('hidden');
      } catch (err) {
        showAlert(err && err.message ? err.message : 'Network error while submitting. Please try again.', 'error');
      } finally {
        state.busy = false;
        submitBtn.disabled = false;
        submitBtn.textContent = originalLabel;
      }
    }

    function goNext() {
      clearErrors();
      if (!validatePage(state.currentPage)) {
        showAlert('Please complete the highlighted required fields.', 'error');
        return;
      }
      hideAlert();
      var pages = state.form.pageCount || 1;
      var data = allData();
      var next = state.currentPage + 1;
      while (next <= pages && !pageVisible(next, data)) next++;
      if (next <= pages) { state.currentPage = next; render(); window.scrollTo({ top: 0, behavior: 'smooth' }); }
    }
    function goBack() {
      clearErrors(); hideAlert();
      var data = allData();
      var prev = state.currentPage - 1;
      while (prev > 1 && !pageVisible(prev, data)) prev--;
      if (prev >= 1) { state.currentPage = prev; render(); window.scrollTo({ top: 0, behavior: 'smooth' }); }
    }

    function lastVisiblePage() {
      var data = allData();
      var last = state.form.pageCount || 1;
      while (last > 1 && !pageVisible(last, data)) last--;
      return last;
    }

    function wireSignaturePads(root) {
      root.querySelectorAll('canvas[data-sig-pad]').forEach(function (cv) {
        var ctx = cv.getContext('2d');
        ctx.lineWidth = 2.2; ctx.lineCap = 'round'; ctx.strokeStyle = '#0f172a';
        var drawing = false;
        function pos(e) { var r = cv.getBoundingClientRect(); return { x: (e.clientX - r.left) * (cv.width / r.width), y: (e.clientY - r.top) * (cv.height / r.height) }; }
        cv.addEventListener('pointerdown', function (e) { drawing = true; cv.setPointerCapture(e.pointerId); var p = pos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); });
        cv.addEventListener('pointermove', function (e) { if (!drawing) return; var p = pos(e); ctx.lineTo(p.x, p.y); ctx.stroke(); cv.setAttribute('data-drawn', '1'); });
        cv.addEventListener('pointerup', function () { drawing = false; });
        cv.addEventListener('pointercancel', function () { drawing = false; });
        var clear = cv.parentNode.querySelector('[data-sig-clear]');
        if (clear) clear.addEventListener('click', function () { ctx.clearRect(0, 0, cv.width, cv.height); cv.removeAttribute('data-drawn'); });
      });
    }

    async function init() {
      var slug = slugFromServer || new URLSearchParams(window.location.search).get('slug') || '';
      if (!slug) { showAlert('Form not found. Please check the link and try again.', 'error'); $('#form-title').textContent = 'Form unavailable'; return; }
      try {
        var res = await fetch(API + '/public/forms?slug=' + encodeURIComponent(slug), { credentials: 'same-origin', cache: 'no-store' });
        var body = {};
        try { body = await res.json(); } catch (e) {}
        if (!res.ok || !body.success || !body.form) {
          showAlert(body.error || 'This form is unavailable or has not been published.', 'error');
          $('#form-title').textContent = 'Form unavailable';
          return;
        }
        state.form = body.form;
        var th = state.form.theme || {};
        if (th.primaryColor) document.documentElement.style.setProperty('--brand', th.primaryColor);
        if (th.backgroundColor) document.body.style.background = th.backgroundColor;
        if (th.textColor) document.body.style.color = th.textColor;
        if (th.fontFamily) document.body.style.fontFamily = "'" + String(th.fontFamily).replace(/[^A-Za-z0-9 _-]/g, '') + "', system-ui, -apple-system, sans-serif";
        if (th.layout === 'minimal') document.body.classList.add('layout-minimal');
        if (th.layout === 'wide') { var w = document.querySelector('.wrap'); if (w) w.classList.add('wide'); }
        if (th.logoUrl) { var logoImg = document.querySelector('.brand img'); if (logoImg) logoImg.src = th.logoUrl; }
        if (th.coverImageUrl) { var cover = $('#form-cover'); if (cover) cover.innerHTML = '<img class="cover-image" src="' + esc(th.coverImageUrl) + '" alt="" />'; }
        document.title = state.form.title + ' — ' + <?= json_encode((string)$brand['appTitle'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        $('#form-title').textContent = state.form.title;
        $('#form-description').textContent = state.form.description || '';
        $('#form-description').classList.toggle('hidden', !state.form.description);
        hideAlert();
        var fields = state.form.fields || [];
        var pages = state.form.pageCount || Math.max(1, ...fields.map(function (f) { return Number(f.page || 1); }));
        state.form.pageCount = pages;
        var container = $('#form-fields');
        if (pages > 1) {
          container.innerHTML = Array.from({ length: pages }, function (_, i) {
            var pg = i + 1;
            return '<div class="form-page grid" data-page="' + pg + '" style="grid-column:1/-1">' + fields.filter(function (f) { return Number(f.page || 1) === pg; }).map(renderField).join('') + '</div>';
          }).join('');
        } else {
          container.innerHTML = fields.map(renderField).join('');
        }
        container.addEventListener('input', function (e) {
          var wrap = e.target.closest('[data-field-id]');
          if (wrap) { wrap.classList.remove('has-error'); var fe = wrap.querySelector('.field-error'); if (fe) fe.classList.remove('show'); }
          applyConditions();
        });
        container.addEventListener('change', function () { applyConditions(); if ((state.form.pageCount || 1) > 1) render(); });
        wireSignaturePads(container);
        container.addEventListener('click', function (e) {
          var addBtn = e.target.closest('[data-repeat-add]');
          var remBtn = e.target.closest('[data-repeat-remove]');
          if (!addBtn && !remBtn) return;
          var wrap = e.target.closest('[data-repeatable]');
          if (!wrap) return;
          var fld = (state.form.fields || []).find(function (x) { return x.id === wrap.getAttribute('data-field-id'); });
          if (!fld) return;
          var rowsWrap = wrap.querySelector('.repeat-rows');
          var maxR = Math.max(1, Number(wrap.getAttribute('data-max') || 10));
          if (addBtn) {
            if (rowsWrap.querySelectorAll('.repeat-row').length >= maxR) { showAlert('You can add at most ' + maxR + ' entries for ' + (fld.label || 'this field') + '.', 'info'); return; }
            var row = document.createElement('div');
            row.className = 'repeat-row';
            row.innerHTML = fieldControlHtml(fld, { name: fld.id, ariaLabel: (fld.label || 'Value') + ' entry' }) + '<button type="button" class="repeat-remove" data-repeat-remove="1" aria-label="Remove entry">Remove</button>';
            rowsWrap.appendChild(row);
          } else {
            var rowEl = remBtn.closest('.repeat-row');
            var minR = Math.max(1, Number(wrap.getAttribute('data-min') || 1));
            if (rowsWrap.querySelectorAll('.repeat-row').length <= minR) { showAlert('At least ' + minR + ' entr' + (minR === 1 ? 'y is' : 'ies are') + ' required for ' + (fld.label || 'this field') + '.', 'info'); return; }
            if (rowEl) rowEl.remove();
          }
          applyConditions();
        });
        $('#form-back').addEventListener('click', goBack);
        $('#form-next').addEventListener('click', goNext);
        $('#public-form').addEventListener('submit', submitForm);
        $('#public-form').classList.remove('hidden');
        loadCaptcha();
        render();
      } catch (e) {
        showAlert('Network error while loading the form. Please refresh and try again.', 'error');
        $('#form-title').textContent = 'Form unavailable';
      }
    }
    init();
  })();
  </script>
</body>
</html>
