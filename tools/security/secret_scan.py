#!/usr/bin/env python3
"""OxyFit secret scanner: working tree and full Git history.

Reports the rule, file, line (or commit) and a fingerprint of each finding. Matched values are
never printed: the fingerprint is the first 12 hex characters of SHA-256 of the value, so the same
secret can be tracked across files and commits without disclosing it.

Usage:
  python3 tools/security/secret_scan.py [--history] [--json out.json] [repo ...]
Exit status is 1 when a non-allowlisted finding exists, so it can gate CI.
"""
import hashlib
import json
import os
import re
import subprocess
import sys

RULES = [
    ('private-key', re.compile(r'-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP |ENCRYPTED )?PRIVATE KEY(?: BLOCK)?-----')),
    ('aws-access-key', re.compile(r'\b(?:AKIA|ASIA)[0-9A-Z]{16}\b')),
    ('github-token', re.compile(r'\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{36,}\b|\bgithub_pat_[A-Za-z0-9_]{60,}\b')),
    ('slack-token', re.compile(r'\bxox[baprs]-[A-Za-z0-9-]{10,}\b')),
    ('google-api-key', re.compile(r'\bAIza[0-9A-Za-z_\-]{35}\b')),
    ('google-oauth-secret', re.compile(r'\bGOCSPX-[A-Za-z0-9_\-]{20,}\b')),
    ('stripe-live-key', re.compile(r'\b(?:sk|rk)_live_[0-9A-Za-z]{16,}\b')),
    ('stripe-webhook-secret', re.compile(r'\bwhsec_[0-9A-Za-z]{20,}\b')),
    ('razorpay-live-key', re.compile(r'\brzp_live_[0-9A-Za-z]{10,}\b')),
    ('sendgrid-key', re.compile(r'\bSG\.[A-Za-z0-9_\-]{16,}\.[A-Za-z0-9_\-]{16,}\b')),
    ('twilio-key', re.compile(r'\bSK[0-9a-f]{32}\b')),
    ('jwt', re.compile(r'\beyJ[A-Za-z0-9_\-]{10,}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\b')),
    ('url-credentials', re.compile(r'\b[a-z][a-z0-9+.\-]{1,15}://[^\s:/@\'"]{1,64}:[^\s@/\'"]{3,128}@[A-Za-z0-9.\-]+')),
    # Assignments of literal values to secret-looking names (PHP, JS, ini, env, JSON).
    ('secret-assignment', re.compile(
        r'''(?ix)
        (?:^|[\s,{(\[])
        ["']?(?:[a-z0-9_]*?)(password|passwd|pwd|secret|api[_-]?key|apikey|access[_-]?token|auth[_-]?token|client[_-]?secret|private[_-]?key|app[_-]?key|signing[_-]?key|encryption[_-]?key)["']?
        \s*(?:=>|=|:)\s*
        ["']([^"'\s$]{8,})["']
        ''')),
]

# Values that are placeholders, examples or obviously synthetic.
PLACEHOLDER = re.compile(r'''(?ix)
    ^(?:x{4,}|\*{4,}|changeme|change[_-]?me.*|your.*|example.*|placeholder.*|secret|password|redacted.*|dummy.*|test.*|
    sample.*|<.*>|\{\{.*\}\}|\$\{.*\}|null|none|todo|fixme|not[_-]?set|\.\.\..*|[•·]+.*|sk_test_.*|rzp_test_.*|pk_test_.*|whsec_test.*|
    .*example\.com.*|.*_here|.*EXAMPLE.*|demo.*|fake.*|invalid.*|wrong.*|bad.*|old.*|new.*|correct.*|current.*|hunter2)$
''')
# Literal values that are code, not credentials (identifiers, expressions, function calls, constants).
CODE_LIKE = re.compile(r'^(?:[A-Z_]{3,}|[a-z]+(?:[A-Z][a-z0-9]+)+|[a-z_]+\(|.*::.*|[a-z]+_[a-z_]+|[a-z]+\.[a-z.]+|\w+\[\w+\])$')

SKIP_DIRS = {'.git', 'node_modules', 'vendor', '.agents'}
SKIP_EXT = {'.png', '.jpg', '.jpeg', '.gif', '.webp', '.ico', '.woff', '.woff2', '.ttf', '.otf', '.eot', '.pdf', '.zip',
            '.gz', '.sqlite', '.xlsx', '.xls', '.docx', '.mp4', '.mov', '.psd', '.ai', '.eps', '.min.js', '.map'}


def fp(value):
    return hashlib.sha256(value.encode('utf-8', 'replace')).hexdigest()[:12]


def scan_text(text):
    for lineno, line in enumerate(text.splitlines(), 1):
        if len(line) > 4000:
            line = line[:4000]
        for rule, rx in RULES:
            for m in rx.finditer(line):
                value = m.group(m.lastindex) if rule == 'secret-assignment' else m.group(0)
                if rule == 'secret-assignment':
                    if PLACEHOLDER.match(value) or CODE_LIKE.match(value):
                        continue
                    if re.fullmatch(r'[a-z ]+', value) or len(set(value)) < 5:
                        continue
                if rule == 'url-credentials' and re.search(r'://(?:user|username|[a-z]+):(?:pass|password|secret|\$|\{|<|\*+)', m.group(0), re.I):
                    continue
                yield rule, lineno, value


def load_allowlist(repo):
    path = os.path.join(repo, 'tools', 'security', 'secret_scan_allowlist.txt')
    allowed = set()
    if os.path.isfile(path):
        for line in open(path, encoding='utf-8'):
            line = line.split('#', 1)[0].strip()
            if line:
                allowed.add(line)
    return allowed


def scan_tree(repo):
    out = []
    files = subprocess.run(['git', '-C', repo, 'ls-files', '-co', '--exclude-standard'], capture_output=True, text=True).stdout.splitlines()
    for rel in files:
        parts = rel.split('/')
        if any(p in SKIP_DIRS for p in parts) or any(rel.endswith(e) for e in SKIP_EXT):
            continue
        path = os.path.join(repo, rel)
        try:
            if os.path.getsize(path) > 3_000_000:
                continue
            text = open(path, encoding='utf-8', errors='replace').read()
        except OSError:
            continue
        for rule, lineno, value in scan_text(text):
            out.append({'where': 'tree', 'file': rel, 'line': lineno, 'rule': rule, 'fingerprint': fp(value)})
    return out


def scan_history(repo):
    out = []
    proc = subprocess.Popen(['git', '-C', repo, 'log', '--all', '-p', '--no-color', '--format=@@COMMIT@@%H', '-U0', '--diff-filter=AM'],
                            stdout=subprocess.PIPE, text=True, errors='replace')
    commit, file = '', ''
    seen = set()
    for raw in proc.stdout:
        if raw.startswith('@@COMMIT@@'):
            commit = raw[10:].strip()
            continue
        if raw.startswith('+++ b/'):
            file = raw[6:].strip()
            continue
        if not raw.startswith('+') or raw.startswith('+++'):
            continue
        if any(file.endswith(e) for e in SKIP_EXT) or any(p in SKIP_DIRS for p in file.split('/')):
            continue
        for rule, _, value in scan_text(raw[1:]):
            key = (rule, file, fp(value))
            if key in seen:
                continue
            seen.add(key)
            out.append({'where': 'history', 'commit': commit[:10], 'file': file, 'rule': rule, 'fingerprint': fp(value)})
    proc.wait()
    return out


def main(argv):
    history = '--history' in argv
    json_out = None
    if '--json' in argv:
        json_out = argv[argv.index('--json') + 1]
    repos = [a for i, a in enumerate(argv) if not a.startswith('--') and (i == 0 or argv[i - 1] != '--json')] or ['.']
    report, failing = {}, 0
    for repo in repos:
        allowed = load_allowlist(repo)
        findings = scan_tree(repo) + (scan_history(repo) if history else [])
        for f in findings:
            f['allowlisted'] = f['fingerprint'] in allowed or f"{f['file']}:{f['rule']}" in allowed or any(
                a.endswith('*:' + f['rule']) and f['file'].startswith(a[:-len('*:' + f['rule'])]) for a in allowed)
        report[repo] = findings
        open_findings = [f for f in findings if not f['allowlisted']]
        failing += len(open_findings)
        print(f'== {repo}: {len(findings)} findings, {len(open_findings)} not allowlisted')
        for f in open_findings:
            loc = f"{f['file']}:{f.get('line', '')}" if f['where'] == 'tree' else f"{f['commit']} {f['file']}"
            print(f"  [{f['where']}] {f['rule']:<20} {loc}  fp={f['fingerprint']}")
    if json_out:
        with open(json_out, 'w') as fh:
            json.dump(report, fh, indent=1)
    return 1 if failing else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
