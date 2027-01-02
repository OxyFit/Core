// Page-load benchmark for a running OxyFit Core server (local or staging, never production).
// Signs in through the real login form in headless Chrome and reports time to the role home,
// request count, bytes by type and the slowest requests, for a cold (empty browser cache, i.e. a
// first visit) and a warm (returning visitor) load.
//
//   OXYFIT_BENCH_PASSWORD_FILE=/path/to/file node tools/perf/page_load_bench.mjs http://127.0.0.1:8080 admin
//
// The password is read from the file and never printed.
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const base = (process.argv[2] || 'http://127.0.0.1:8080').replace(/\/$/, '');
const username = process.argv[3] || 'admin';
const password = readFileSync(process.env.OXYFIT_BENCH_PASSWORD_FILE || '', 'utf8').trim();
const runs = Number(process.env.OXYFIT_BENCH_RUNS || 3);
const sleep = (ms) => new Promise(r => setTimeout(r, ms));
const chromePath = process.env.CHROME_PATH || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const work = mkdtempSync(join(tmpdir(), 'oxyfit_bench_'));
const cdpPort = 45000 + Math.floor(Math.random() * 4000);
const chrome = spawn(chromePath, ['--headless=new', `--remote-debugging-port=${cdpPort}`, `--user-data-dir=${join(work, 'chrome')}`, '--no-first-run', '--window-size=1440,900', 'about:blank'], { stdio: 'ignore' });

const waitFor = async (fn, timeout = 30000, step = 50) => {
  const end = Date.now() + timeout;
  while (Date.now() < end) { try { const v = await fn(); if (v) return v; } catch (e) {} await sleep(step); }
  return null;
};
const targets = await waitFor(() => fetch(`http://127.0.0.1:${cdpPort}/json`).then(r => r.json()));
const ws = new WebSocket(targets.find(t => t.type === 'page').webSocketDebuggerUrl);
await new Promise(r => ws.addEventListener('open', r));
let seq = 0;
const pending = new Map();
let requests = new Map();
ws.addEventListener('message', (ev) => {
  const m = JSON.parse(ev.data);
  if (m.id && pending.has(m.id)) { const p = pending.get(m.id); pending.delete(m.id); m.error ? p.reject(new Error(m.error.message)) : p.resolve(m.result); }
  if (m.method === 'Network.requestWillBeSent' && !m.params.request.url.startsWith('data:')) requests.set(m.params.requestId, { url: m.params.request.url, start: m.params.timestamp, type: m.params.type, bytes: 0 });
  if (m.method === 'Network.loadingFinished' && requests.has(m.params.requestId)) { const r = requests.get(m.params.requestId); r.end = m.params.timestamp; r.bytes = m.params.encodedDataLength; }
  if (m.method === 'Network.loadingFailed' && requests.has(m.params.requestId)) { const r = requests.get(m.params.requestId); r.end = m.params.timestamp; r.failed = true; }
  if (m.method === 'Network.responseReceived' && requests.has(m.params.requestId)) { const r = requests.get(m.params.requestId); r.cached = m.params.response.fromDiskCache || m.params.response.fromMemoryCache; r.status = m.params.response.status; }
});
const send = (method, params = {}) => { const id = ++seq; ws.send(JSON.stringify({ id, method, params })); return new Promise((res, rej) => pending.set(id, { resolve: res, reject: rej })); };
const evaluate = async (expr) => { const r = await send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true }); return r.result?.value; };
await send('Network.enable');
await send('Page.enable');

async function networkIdle(quietMs = 600, timeout = 30000) {
  const end = Date.now() + timeout;
  let last = requests.size, since = Date.now();
  while (Date.now() < end) {
    await sleep(100);
    const open = [...requests.values()].some(r => !r.end);
    if (requests.size !== last || open) { last = requests.size; since = Date.now(); }
    else if (Date.now() - since >= quietMs) return true;
  }
  return false;
}

async function oneRun(cold) {
  if (cold) await send('Network.clearBrowserCache');
  await send('Network.clearBrowserCookies');
  await send('Storage.clearDataForOrigin', { origin: base, storageTypes: 'local_storage,session_storage,cookies' });
  await send('Page.navigate', { url: 'about:blank' });
  await sleep(200);
  requests = new Map();
  const t0 = Date.now();
  await send('Page.navigate', { url: base + '/' });
  const formReady = await waitFor(() => evaluate(`!!document.getElementById('login-form') && document.readyState === 'complete'`));
  const tForm = Date.now() - t0;
  if (!formReady) throw new Error('login form did not appear');
  await networkIdle(300);
  const loginRequests = requests.size;
  const t1 = Date.now();
  await evaluate(`(() => { const u = document.getElementById('login-username'), p = document.getElementById('login-password');
    u.value = ${JSON.stringify(username)}; p.value = ${JSON.stringify(password)};
    u.dispatchEvent(new Event('input', { bubbles: true })); p.dispatchEvent(new Event('input', { bubbles: true }));
    document.getElementById('login-form').requestSubmit(); })()`);
  const ready = await waitFor(() => evaluate(`typeof appState !== 'undefined' && !!appState.currentUser && !document.getElementById('app-wrapper').classList.contains('hidden') && !!document.querySelector('#oxy-role-home [data-kpi], #oxy-role-home .oxy-kpi, #oxy-role-home .oxy-card')`), 60000);
  const tShell = Date.now() - t1;
  if (!ready) {
    const login = [...requests.values()].find(r => r.url.endsWith('/api/login'));
    const shown = await evaluate(`(document.querySelector('#login-error:not(.hidden), [role="alert"]:not(.hidden)')?.textContent || '').trim().slice(0, 160)`).catch(() => '');
    console.error(`run failed: /api/login status ${login?.status ?? 'not sent'}; page message: ${shown || '(none)'}; url ${await evaluate('location.pathname')}`);
  }
  const idle = await networkIdle(600);
  const tIdle = Date.now() - t1;
  const stillOpen = idle ? [] : [...requests.values()].filter(r => !r.end).map(r => r.url.replace(base, '').slice(0, 80));
  const all = [...requests.values()];
  const by = (pred) => all.filter(pred).reduce((s, r) => s + (r.bytes || 0), 0);
  const slow = all.filter(r => r.end).map(r => ({ url: r.url.replace(base, ''), ms: Math.round((r.end - r.start) * 1000) })).sort((a, b) => b.ms - a.ms).slice(0, 5);
  return { cold, ready: !!ready, loginFormMs: tForm, signInToHomeMs: tShell, signInToIdleMs: tIdle, requests: all.length, loginPageRequests: loginRequests, apiRequests: all.filter(r => r.url.includes('/api/')).length,
    kb: Math.round(by(() => true) / 1024), jsKb: Math.round(by(r => r.type === 'Script') / 1024), cssKb: Math.round(by(r => r.type === 'Stylesheet') / 1024), imgKb: Math.round(by(r => r.type === 'Image') / 1024), slowest: slow, stillOpen };
}

const results = [];
for (let i = 0; i < runs; i++) results.push(await oneRun(true));
await oneRun(false);
for (let i = 0; i < runs; i++) results.push(await oneRun(false));
const median = (xs) => { const s = [...xs].sort((a, b) => a - b); return s[Math.floor(s.length / 2)]; };
for (const cold of [true, false]) {
  const rs = results.filter(r => r.cold === cold);
  console.log(`${cold ? 'cold' : 'warm'}: ready ${rs.every(r => r.ready)} | login form ${median(rs.map(r => r.loginFormMs))} ms | sign-in to role home ${median(rs.map(r => r.signInToHomeMs))} ms | sign-in to network idle ${median(rs.map(r => r.signInToIdleMs))} ms | requests ${median(rs.map(r => r.requests))} (api ${median(rs.map(r => r.apiRequests))}) | transferred ${median(rs.map(r => r.kb))} KB (js ${median(rs.map(r => r.jsKb))}, css ${median(rs.map(r => r.cssKb))}, img ${median(rs.map(r => r.imgKb))})`);
  const open = [...new Set(rs.flatMap(r => r.stillOpen))];
  if (open.length) console.log('  never finished (network never idle): ' + open.join(' | '));
  console.log('  slowest: ' + rs[rs.length - 1].slowest.map(s => `${s.url.slice(0, 60)} ${s.ms}ms`).join(' | '));
}
ws.close(); chrome.kill(); await sleep(300); rmSync(work, { recursive: true, force: true });
process.exit(0);
