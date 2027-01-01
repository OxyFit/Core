#!/usr/bin/env python3
"""OxyFit PHP static security checks (CI gate; complements, does not replace, manual review).

Flags code-execution sinks, unsafe deserialisation, request data concatenated into SQL or output,
and weak password hashing in tracked PHP files. Exit 1 when any finding is not allowlisted.

Usage: python3 tools/security/static_checks.py [--root DIR]
Allowlist: tools/security/static_checks_allowlist.txt, lines of "path:rule  # reason".
"""
import argparse
import pathlib
import re
import subprocess
import sys

RULES = [
    ('code-exec', re.compile(r'(?<![\w>:$])(eval|assert|create_function)\s*\(')),
    ('preg-e-modifier', re.compile(r'preg_replace\s*\(\s*([\'"])(.).*\2[a-zA-Z]*e[a-zA-Z]*\1')),
    ('shell-exec', re.compile(r'(?<![\w>:$])(shell_exec|passthru|system|proc_open|popen|pcntl_exec|exec)\s*\(')),
    ('unserialize', re.compile(r'(?<![\w>:$])unserialize\s*\((?![^;]*allowed_classes)')),
    ('extract-superglobal', re.compile(r'extract\s*\(\s*\$_(GET|POST|REQUEST|COOKIE|SERVER)')),
    ('superglobal-in-sql', re.compile(r'(SELECT|INSERT|UPDATE|DELETE|WHERE|ORDER BY)[^;]*["\']\s*\.\s*\$_(GET|POST|REQUEST|COOKIE)|(SELECT|INSERT|UPDATE|DELETE|WHERE|ORDER BY)[^;]*\{\$_(GET|POST|REQUEST|COOKIE)', re.I)),
    ('superglobal-echo', re.compile(r'(echo|print)\s*\(?\s*\$_(GET|POST|REQUEST|COOKIE|SERVER)\b')),
    ('weak-password-hash', re.compile(r'(md5|sha1)\s*\([^)]*pass', re.I)),
    ('include-superglobal', re.compile(r'(?<![\w>:$])(include|require)(_once)?(?!\w)\s*\(?[^;]*\$_(GET|POST|REQUEST|COOKIE)')),
]


def tracked_php(root: pathlib.Path):
    out = subprocess.run(['git', 'ls-files', '-co', '--exclude-standard', '*.php'], cwd=root, capture_output=True, text=True, check=True).stdout
    return [p for p in out.splitlines() if p and not p.startswith(('tests/', 'vendor/', 'node_modules/'))]


def load_allowlist(path: pathlib.Path):
    allowed = set()
    if path.is_file():
        for line in path.read_text().splitlines():
            entry = line.split('#', 1)[0].strip()
            if entry:
                allowed.add(entry)
    return allowed


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--root', default='.')
    args = ap.parse_args()
    root = pathlib.Path(args.root).resolve()
    allowed = load_allowlist(root / 'tools/security/static_checks_allowlist.txt')
    findings, suppressed = [], 0
    for rel in tracked_php(root):
        try:
            lines = (root / rel).read_text(errors='ignore').splitlines()
        except OSError:
            continue
        for n, line in enumerate(lines, 1):
            stripped = line.lstrip()
            if stripped.startswith(('//', '*', '#', '/*')):
                continue
            for rule, rx in RULES:
                if rx.search(line):
                    if f'{rel}:{rule}' in allowed or any(a.endswith('*:' + rule) and rel.startswith(a[:-len(':' + rule) - 1]) for a in allowed):
                        suppressed += 1
                        continue
                    findings.append((rel, n, rule, stripped[:160]))
    for rel, n, rule, text in findings:
        print(f'{rel}:{n}: [{rule}] {text}')
    print(f'static checks: {len(findings)} open finding(s), {suppressed} allowlisted', file=sys.stderr)
    return 1 if findings else 0


if __name__ == '__main__':
    sys.exit(main())
