"""Keap's own 'find your XML-RPC calls' step (help-center article 41200239927821, Step 1), reproduced verbatim in
behaviour: same 4 patterns (case-insensitive, per line), same extensions, same ignored dirs, same 5 MB cap.
Prints one JSON line per project dir: matched lines and files. Usage: python3 -I keap_grep_baseline.py <dirs-file>"""
import json, os, re, sys
from pathlib import Path

PATTERNS = [r'data\(', r'DataService', r'xmlrpc', r'xml']
EXTENSIONS = {'.py', '.php', '.js', '.java', '.rb', '.go', '.ts', '.jsx', '.tsx'}
IGNORE_DIRS = {'node_modules', 'vendor', '__pycache__', '.git', 'dist', 'build', 'target', 'out', 'bin', '.venv', 'venv'}
MAX = 5 * 1024 * 1024

for d in open(sys.argv[1]).read().split():
    lines = 0; files = set(); per = {p: 0 for p in PATTERNS}
    for root, dirs, fs in os.walk(d):
        dirs[:] = [x for x in dirs if x not in IGNORE_DIRS]
        for f in fs:
            p = Path(root, f)
            if p.suffix.lower() not in EXTENSIONS:
                continue
            try:
                if p.stat().st_size > MAX:
                    continue
                with open(p, 'r', encoding='utf-8', errors='ignore') as fh:
                    for line in fh:
                        for pat in PATTERNS:
                            if re.search(pat, line, re.IGNORECASE):
                                lines += 1; files.add(str(p)); per[pat] += 1
            except OSError:
                pass
    print(json.dumps({'dir': os.path.basename(d.rstrip('/')), 'rows': lines, 'files': len(files), 'per_pattern': per}))
