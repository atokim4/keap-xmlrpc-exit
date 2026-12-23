"""Apply the method atlas to the labelled methods of held-out integrations that call XML-RPC (labels only, deduped).
Usage: python3 -I census/atlas_cover.py"""
import json, collections
L = json.load(open('census/heldout-labels.json'))
A = json.load(open('resources/atlas.json'))
M = {m['method']: m for m in A['methods']}
T = {t['table']: t['status'] for t in A['tables']}
SHIM = {'Contact', 'ContactGroup', 'ContactGroupAssign', 'Product', 'Job', 'Invoice', 'Payment'}
DUP = {'gh:common-repository/infusionsoft-web-tracking-code', 'gh:common-repository/infusionsoft-one-click-upsell',
       'gh:common-repository/wp-infusionsoft', 'pkg:rieznyk/laravel-infusionsoft',
            # identical trees (diff -r), found 2026-12-23
            'gh:slh1973/https-github.com-infusionsoft-api-oauth-php-lumen'}
rank = {'exact': 0, 'multi-call': 1, 'partial': 2, 'none': 3, 'unknown': 3}
rows = [r for r in L if r['kind'] == 'integration' and r['calls_xmlrpc'] and r['key'] not in DUP]
with_methods = [r for r in rows if [m for m in r['xmlrpc_methods'] if '*' not in m]]
worst = collections.Counter(); shim_all = 0; per_method = collections.Counter(); unknown = set()
for r in with_methods:
    tables = r['datasvc_tables']
    w = 0; shim_ok = True
    for m in r['xmlrpc_methods']:
        row = M.get(m)
        st = row['status'] if row else 'unknown'
        if not row: unknown.add(m)
        if m.startswith('DataService.') and tables:
            for t in tables:
                if rank[T.get(t, 'none')] > rank[st]: st = T.get(t, 'none')
            if not set(tables) <= SHIM: shim_ok = False
        per_method[st] += 1
        w = max(w, rank[st])
        if not row or row['verified'] != 'parity': shim_ok = False
    worst[[k for k, v in rank.items() if v == w][0] if w < 3 else 'none'] += 1
    shim_all += shim_ok
print(json.dumps({'callers': len(rows), 'callers_with_labelled_methods': len(with_methods), 'worst_status_per_project': dict(worst),
                  'method_instances_by_status': dict(per_method), 'projects_fully_covered_by_shim_parity': shim_all,
                  'labelled_methods_not_in_catalog': sorted(unknown)}, indent=1))
