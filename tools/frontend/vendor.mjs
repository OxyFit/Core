// Copies pinned browser libraries from node_modules into assets/vendor and records
// Subresource Integrity hashes in assets/vendor/manifest.json.
import { copyFileSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const out = join(here, '..', '..', 'assets', 'vendor');
const libs = [
  { pkg: 'jsqr', file: 'dist/jsQR.js', dest: 'jsQR.js', purpose: 'QR decoding for kiosk/attendance camera scans' },
  { pkg: 'html2canvas', file: 'dist/html2canvas.min.js', dest: 'html2canvas.min.js', purpose: 'DOM snapshot for bug-report screenshots and card images' },
  { pkg: 'html2pdf.js', file: 'dist/html2pdf.bundle.min.js', dest: 'html2pdf.bundle.min.js', purpose: 'Client-side PDF export of receipts and ID cards' },
];
const sri = (buf) => 'sha384-' + createHash('sha384').update(buf).digest('base64');

const manifest = { generatedBy: 'tools/frontend/vendor.mjs', files: {} };
for (const lib of libs) {
  const src = join(here, 'node_modules', lib.pkg, lib.file);
  if (!existsSync(src)) throw new Error(`Missing ${src}; run npm ci first.`);
  copyFileSync(src, join(out, lib.dest));
  const version = JSON.parse(readFileSync(join(here, 'node_modules', lib.pkg, 'package.json'), 'utf8')).version;
  manifest.files[lib.dest] = { package: lib.pkg, version, purpose: lib.purpose, integrity: sri(readFileSync(src)) };
}
for (const css of ['tailwind-app.css', 'tailwind-public.css']) {
  const p = join(out, css);
  if (existsSync(p)) manifest.files[css] = { package: 'tailwindcss', version: JSON.parse(readFileSync(join(here, 'node_modules', 'tailwindcss', 'package.json'), 'utf8')).version, purpose: 'Compiled utility CSS', integrity: sri(readFileSync(p)) };
}
writeFileSync(join(out, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n');
console.log(JSON.stringify(manifest, null, 2));
