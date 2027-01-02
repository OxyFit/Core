// Generates assets/oxyfit-dark.css: the Core dark theme.
//
// The application's light styles are spread over styles.css, enterprise.css, app-shell.css, the compiled
// Tailwind utilities and the glass layer, with colours written as literals. Rather than hand-maintaining
// a parallel dark copy, this script reads those sheets in load order and re-emits every rule that paints
// a light surface, dark text or a light border, with the colour mapped to its dark counterpart. Brand
// colours, saturated fills and white text are left alone. Hand-written dark tokens come first.
//
// The output applies when <html data-theme="dark">, or data-theme="system" with a dark OS preference.
//   node tools/frontend/dark-theme.mjs          (run again after changing any source sheet; part of npm run build:css)
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..', '..');
const require = createRequire(join(here, 'package.json'));
const postcss = require('postcss');

const SOURCES = ['styles.css', 'assets/enterprise.css', 'assets/app-shell.css', 'assets/vendor/tailwind-app.css', 'assets/oxyfit-glass.css'];
const DARK = 'html[data-theme="dark"]';
const SYSTEM = 'html[data-theme="system"]';

const TOKENS = `
  color-scheme: dark;
  --oxy-brand-soft: rgba(218, 9, 45, 0.14);
  --oxy-brand-line: rgba(244, 63, 94, 0.38);
  --oxy-ink: #F1F5F9;
  --oxy-ink-2: #CBD5E1;
  --oxy-muted: #94A3B8;
  --oxy-muted-2: #7B8BA3;
  --oxy-surface: #111A2E;
  --oxy-surface-2: #0D1526;
  --oxy-surface-3: #18223A;
  --oxy-line: #26324A;
  --oxy-line-strong: #334158;
  --oxy-bg: #0D1526;
  --surface: #0D1526;
  --oxy-success: #34D399;
  --oxy-success-bg: rgba(16, 185, 129, 0.14);
  --oxy-warning: #FBBF24;
  --oxy-warning-bg: rgba(245, 158, 11, 0.14);
  --oxy-danger: #F87171;
  --oxy-danger-bg: rgba(239, 68, 68, 0.14);
  --oxy-info: #60A5FA;
  --oxy-info-bg: rgba(59, 130, 246, 0.14);
  --oxy-shadow-xs: 0 1px 2px rgba(0, 0, 0, 0.3);
  --oxy-shadow-sm: 0 2px 8px rgba(0, 0, 0, 0.35);
  --oxy-shadow-md: 0 12px 30px -14px rgba(0, 0, 0, 0.6);
  --oxy-glass-bg: rgba(17, 26, 46, 0.72);
  --oxy-glass-bg-strong: rgba(17, 26, 46, 0.9);
  --oxy-glass-solid: #111A2E;
  --oxy-glass-border: rgba(148, 163, 184, 0.14);
  --oxy-glass-border-strong: rgba(148, 163, 184, 0.22);
  --oxy-glass-highlight: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  --oxy-elev-1: 0 1px 2px rgba(0, 0, 0, 0.3), 0 10px 24px -18px rgba(0, 0, 0, 0.7);
  --oxy-elev-2: 0 2px 6px rgba(0, 0, 0, 0.35), 0 24px 48px -28px rgba(0, 0, 0, 0.8);
  --oxy-elev-3: 0 30px 60px -30px rgba(0, 0, 0, 0.85);
  --oxy-gradient-hairline: linear-gradient(90deg, rgba(244, 63, 94, 0) 0%, rgba(244, 63, 94, 0.55) 50%, rgba(244, 63, 94, 0) 100%);
  --oxy-app-backdrop:
    radial-gradient(1100px 560px at 100% -8%, rgba(218, 9, 45, 0.12), rgba(218, 9, 45, 0) 62%),
    radial-gradient(900px 520px at -8% 108%, rgba(59, 130, 246, 0.08), rgba(59, 130, 246, 0) 60%),
    linear-gradient(180deg, #0B1222 0%, #0D1526 100%);
  --oxy-text-strong: #F1F5F9;
  --oxy-text: #CBD5E1;
  --oxy-text-muted: #94A3B8;
`;
const EXTRA = `
.oxy-skip-link, .skip-link { background: #DA092D; color: #fff; }
img, video { color-scheme: normal; }
::selection { background: rgba(218, 9, 45, 0.45); color: #fff; }
`;

// ---------- colour maths ----------
const clamp = (v, a, b) => Math.min(b, Math.max(a, v));
function toHsl(r, g, b) {
  r /= 255; g /= 255; b /= 255;
  const max = Math.max(r, g, b), min = Math.min(r, g, b), l = (max + min) / 2, d = max - min;
  let h = 0, s = 0;
  if (d) {
    s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
    h = max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
    h *= 60;
  }
  return { h, s, l, chroma: d };
}
function fromHsl(h, s, l) {
  const k = (n) => (n + h / 30) % 12, a = s * Math.min(l, 1 - l);
  const f = (n) => l - a * Math.max(-1, Math.min(k(n) - 3, Math.min(9 - k(n), 1)));
  return [f(0), f(8), f(4)].map(v => Math.round(clamp(v, 0, 1) * 255));
}
const NEUTRAL_HUE = 222, NEUTRAL_SAT = 0.36;

function mapColor(rgb, kind) {
  const { h, s, l, chroma } = toHsl(...rgb);
  // Greys, including Tailwind's blue-tinted slate family (chroma up to about 0.15).
  const neutral = chroma < 0.08 || (h >= 200 && h <= 235 && chroma < 0.2);
  if (kind === 'bg') {
    if (neutral) {
      if (l >= 0.995) return fromHsl(NEUTRAL_HUE, NEUTRAL_SAT, 0.125);
      if (l >= 0.975) return fromHsl(NEUTRAL_HUE, NEUTRAL_SAT, 0.10);
      if (l >= 0.95) return fromHsl(NEUTRAL_HUE, NEUTRAL_SAT, 0.165);
      if (l >= 0.89) return fromHsl(NEUTRAL_HUE, NEUTRAL_SAT, 0.205);
      if (l >= 0.80) return fromHsl(NEUTRAL_HUE, NEUTRAL_SAT * 0.8, 0.26);
      // Near-black fills (primary "ink" buttons) would vanish on dark cards; lift them to a visible slate.
      if (l < 0.22) return fromHsl(NEUTRAL_HUE, 0.22, 0.27 + l * 0.2);
      return null;
    }
    if (l >= 0.85) return fromHsl(h, Math.min(s, 0.6), 0.16 + (1 - l) * 0.5);
    return null;
  }
  if (kind === 'text') {
    if (neutral) return l < 0.6 ? fromHsl(NEUTRAL_HUE, 0.25, 0.96 - l * 0.75) : null;
    return l < 0.55 ? fromHsl(h, Math.min(s, 0.9), Math.max(0.68, 1.05 - l)) : null;
  }
  if (kind === 'border') {
    if (neutral) return l > 0.75 ? fromHsl(NEUTRAL_HUE, 0.3, 0.18 + (1 - l) * 0.55) : null;
    return l > 0.75 ? fromHsl(h, Math.min(s, 0.5), 0.22 + (1 - l) * 0.5) : null;
  }
  return null;
}

const COLOR_RE = /#([0-9a-fA-F]{8}|[0-9a-fA-F]{6}|[0-9a-fA-F]{3,4})\b|rgba?\(\s*(\d+(?:\.\d+)?)[\s,]+(\d+(?:\.\d+)?)[\s,]+(\d+(?:\.\d+)?)\s*(?:[,/]\s*(var\([^)]*\)|[^)]+))?\)|\b(white)\b|hsla?\(\s*(\d+(?:\.\d+)?)(?:deg)?[\s,]+(\d+(?:\.\d+)?)%[\s,]+(\d+(?:\.\d+)?)%\s*(?:[,/]\s*(var\([^)]*\)|[^)]+))?\)/g;
function rewriteValue(value, kind) {
  let changed = false;
  const out = value.replace(COLOR_RE, (m, hex, r, g, b, alpha, word, hh, hs, hl, halpha) => {
    let rgb, a = null;
    if (word) rgb = [255, 255, 255];
    else if (hh !== undefined) { rgb = fromHsl(Number(hh), Number(hs) / 100, Number(hl) / 100); a = halpha ? halpha.trim() : null; }
    else if (hex) {
      let x = hex.length <= 4 ? hex.split('').map(c => c + c).join('') : hex;
      rgb = [0, 2, 4].map(i => parseInt(x.slice(i, i + 2), 16));
      if (x.length === 8) a = (parseInt(x.slice(6, 8), 16) / 255).toFixed(3);
    } else { rgb = [r, g, b].map(Number); a = alpha ? alpha.trim() : null; }
    // Faint white overlays tint coloured fills (e.g. an icon chip on a red button); keep them.
    if (kind === 'bg' && a !== null && parseFloat(a) < 0.35 && /^[\d.]+%?$/.test(a)) return m;
    const mapped = mapColor(rgb, kind);
    if (!mapped) return m;
    changed = true;
    return a === null ? `rgb(${mapped.join(' ')})` : `rgb(${mapped.join(' ')} / ${a})`;
  });
  return changed ? out : null;
}

function kindOf(prop) {
  if (/^(background|background-color|background-image|--tw-gradient-(from|to|stops)|--tw-ring-offset-color)$/.test(prop)) return 'bg';
  if (/^(color|-webkit-text-fill-color|caret-color|text-decoration-color|fill|stroke)$/.test(prop)) return 'text';
  if (/^(border|border-(top|right|bottom|left|block|inline)(-color)?|border-color|outline|outline-color|column-rule-color)$/.test(prop)) return 'border';
  return null;
}

function prefixSelector(sel, scope) {
  const s = sel.trim();
  if (s === ':root' || s === 'html') return scope;
  if (/^html[\s.#:[>]/.test(s)) return scope + s.slice(4);
  if (/^:root[\s.#:[>]/.test(s)) return scope + s.slice(5);
  return `${scope} ${s}`;
}

// ---------- build ----------
const dark = postcss.root();
let rules = 0;
for (const file of SOURCES) {
  const css = postcss.parse(readFileSync(join(root, file), 'utf8'), { from: file });
  css.walkRules((rule) => {
    if (rule.parent && rule.parent.type === 'atrule' && /keyframes$/i.test(rule.parent.name)) return;
    const decls = [];
    rule.each((node) => {
      if (node.type !== 'decl') return;
      const kind = kindOf(node.prop);
      if (!kind) return;
      const v = rewriteValue(node.value, kind);
      if (v) decls.push({ prop: node.prop, value: v, important: node.important });
    });
    if (!decls.length) return;
    const wrappers = [];
    for (let p = rule.parent; p && p.type === 'atrule'; p = p.parent) wrappers.unshift({ name: p.name, params: p.params });
    const make = (scope) => {
      const r = postcss.rule({ selectors: rule.selectors.map(s => prefixSelector(s, scope)) });
      decls.forEach(d => r.append(postcss.decl(d)));
      return r;
    };
    const wrap = (node, list) => list.reduceRight((inner, w) => postcss.atRule({ name: w.name, params: w.params }).append(inner), node);
    dark.append(wrap(make(DARK), wrappers));
    dark.append(wrap(make(SYSTEM), [{ name: 'media', params: '(prefers-color-scheme: dark)' }, ...wrappers]));
    rules++;
  });
}

const header = `/* GENERATED by tools/frontend/dark-theme.mjs — do not edit by hand; edit the source sheets and re-run.
 * OxyFit Core dark theme: active for <html data-theme="dark">, or data-theme="system" with a dark OS preference. */\n`;
const tokenBlock = `${DARK} {${TOKENS}}\n@media (prefers-color-scheme: dark) {\n  ${SYSTEM} {${TOKENS}}\n}\n`;
const extra = EXTRA.trim().split('\n').map(l => {
  const [sel, body] = l.split(' {');
  const sels = sel.split(',').map(s => s.trim());
  return `${sels.map(s => prefixSelector(s, DARK)).join(', ')} {${body}\n@media (prefers-color-scheme: dark) { ${sels.map(s => prefixSelector(s, SYSTEM)).join(', ')} {${body} }`;
}).join('\n');
const compact = (css) => css.replace(/\s*\n\s*/g, '').replace(/\}/g, '}\n');
const out = header + compact(tokenBlock + extra + dark.toString());
const target = process.env.OXYFIT_DARK_OUT || join(root, 'assets/oxyfit-dark.css');
writeFileSync(target, out);
console.log(`${target}: ${rules} rules mapped, ${Math.round(out.length / 1024)} KB`);
