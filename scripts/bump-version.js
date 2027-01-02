#!/usr/bin/env node
// Bump the application version and record the release.
//   node scripts/bump-version.js --minor --title="..." --notes="change one|change two" [--ecosystem=2027.01.02] [--dry-run]
// Updates, together: version.txt, config/release_notes.json (current release),
// config/release_history.json (append-only) and config/release_metadata.json.

const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const files = {
  version: path.join(root, 'version.txt'),
  notes: path.join(root, 'config', 'release_notes.json'),
  history: path.join(root, 'config', 'release_history.json'),
  metadata: path.join(root, 'config', 'release_metadata.json'),
};
const SEMVER = /^(\d+)\.(\d+)\.(\d+)$/;

function bumpVersion(currentVersion, bumpType = 'patch') {
  const m = SEMVER.exec(String(currentVersion).trim().replace(/^v/i, ''));
  if (!m) throw new Error(`version.txt is not a semantic version: "${currentVersion}"`);
  const [x, y, z] = m.slice(1).map(Number);
  if (bumpType === 'major') return `${x + 1}.0.0`;
  if (bumpType === 'minor') return `${x}.${y + 1}.0`;
  return `${x}.${y}.${z + 1}`;
}

function readJson(file, fallback) {
  try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch (e) { return fallback; }
}

function main() {
  const args = process.argv.slice(2);
  const arg = (name) => { const a = args.find(s => s.startsWith(`--${name}=`)); return a ? a.slice(name.length + 3).trim() : ''; };
  const bumpType = args.includes('--major') ? 'major' : (args.includes('--minor') ? 'minor' : 'patch');
  const dryRun = args.includes('--dry-run');
  const title = arg('title');
  const updates = arg('notes').split(/[|\n]+/).map(s => s.trim()).filter(Boolean);
  if (!title || updates.length === 0) {
    throw new Error('Release title (--title=) and at least one note (--notes="a|b") are required.');
  }

  const currentVersion = fs.readFileSync(files.version, 'utf8').trim();
  const newVersion = bumpVersion(currentVersion, bumpType);
  const now = new Date();
  const releasedAt = now.toISOString().replace(/\.\d{3}Z$/, 'Z');
  const releaseDate = releasedAt.slice(0, 10);
  const ecosystem = arg('ecosystem') || releaseDate.replace(/-/g, '.');

  const history = readJson(files.history, { schema: 1, releases: [] });
  if ((history.releases || []).some(r => r.version === newVersion)) {
    throw new Error(`Release ${newVersion} already exists in release_history.json.`);
  }
  const entry = { version: newVersion, releasedAt, title, updates };
  history.releases = [entry, ...(history.releases || [])];

  const meta = readJson(files.metadata, {});
  const previous = { version: meta.version || currentVersion, ecosystemRelease: meta.ecosystemRelease || '', releaseDate: meta.releaseDate || '' };
  meta.version = newVersion;
  meta.ecosystemRelease = ecosystem;
  meta.releaseDate = releaseDate;
  meta.compatibility = Object.assign({}, meta.compatibility || {}, { core: newVersion });
  meta.previousRelease = previous;

  if (dryRun) {
    console.log(JSON.stringify({ from: currentVersion, to: newVersion, ecosystem, entry }, null, 2));
    return;
  }
  fs.writeFileSync(files.version, `${newVersion}\n`, 'utf8');
  fs.writeFileSync(files.notes, JSON.stringify(entry, null, 2) + '\n', 'utf8');
  fs.writeFileSync(files.history, JSON.stringify(history, null, 2) + '\n', 'utf8');
  fs.writeFileSync(files.metadata, JSON.stringify(meta, null, 2) + '\n', 'utf8');
  console.log(`Version bumped (${bumpType}): ${currentVersion} -> ${newVersion} (ecosystem ${ecosystem})`);
}

if (require.main === module) {
  try { main(); } catch (error) { console.error(`bump-version: ${error.message}`); process.exit(1); }
}
module.exports = { bumpVersion };
