"""Score keap-doctor (frozen, census/DOCTOR-FROZEN.txt) and Keap's grep baseline against the independent held-out
labels (census/heldout-labels.json, sha256 in census/FROZEN.txt). Census numbers come from the labels only.
Usage: python3 -I census/score.py [doctor-jsonl] [out-json]  (run from the repo root)"""
import json, math, collections, sys
DOC = sys.argv[1] if len(sys.argv) > 1 else 'census/heldout-doctor.jsonl'
OUT = sys.argv[2] if len(sys.argv) > 2 else 'census/score.json'

L = {r['key']: r for r in json.load(open('census/heldout-labels.json'))}
S = json.load(open('census/heldout-sample.json'))
dirkey = {r['dir'].split('/')[-1]: r['key'] for r in S}
D = {dirkey[j['dir']]: j for j in map(json.loads, open(DOC))}
G = {dirkey[j['dir']]: j for j in map(json.loads, open('census/heldout-grep.jsonl'))}
assert set(L) == set(D) == set(G) and len(L) == 60

# 5 duplicate pairs inside the held-out set (same plugin/package under two keys); keep the first of each pair.
DUP_DROP = {'gh:common-repository/infusionsoft-web-tracking-code', 'gh:common-repository/infusionsoft-one-click-upsell',
            'gh:common-repository/wp-infusionsoft', 'pkg:rieznyk/laravel-infusionsoft',
            # identical trees (diff -r), found 2026-12-23
            'gh:slh1973/https-github.com-infusionsoft-api-oauth-php-lumen'}
assert DUP_DROP <= set(L)

def wilson(k, n, z=1.96):
    if n == 0: return (0.0, 0.0)
    p = k / n; d = 1 + z * z / n
    c = (p + z * z / (2 * n)) / d; h = z * math.sqrt(p * (1 - p) / n + z * z / (4 * n * n)) / d
    return (round(c - h, 3), round(c + h, 3))

def confusion(keys, pred):
    tp = sum(1 for k in keys if L[k]['calls_xmlrpc'] and pred(k)); fp = sum(1 for k in keys if not L[k]['calls_xmlrpc'] and pred(k))
    fn = sum(1 for k in keys if L[k]['calls_xmlrpc'] and not pred(k)); tn = len(keys) - tp - fp - fn
    return {'n': len(keys), 'tp': tp, 'fp': fp, 'fn': fn, 'tn': tn,
            'precision': round(tp / (tp + fp), 3) if tp + fp else None, 'recall': round(tp / (tp + fn), 3) if tp + fn else None,
            'accuracy': round((tp + tn) / len(keys), 3),
            'fp_keys': sorted(k for k in keys if not L[k]['calls_xmlrpc'] and pred(k)),
            'fn_keys': sorted(k for k in keys if L[k]['calls_xmlrpc'] and not pred(k))}

PRED = {
    'doctor_strict': lambda k: D[k]['verdict'] in ('xmlrpc', 'xmlrpc-dynamic'),
    'doctor_loose': lambda k: D[k]['verdict'] in ('xmlrpc', 'xmlrpc-dynamic', 'sdk-only'),
    'keap_grep': lambda k: G[k]['rows'] > 0,
}
out = {'n_raw': 60, 'n_dedup': 60 - len(DUP_DROP)}
for split, keys in {'raw': sorted(L), 'dedup': sorted(set(L) - DUP_DROP)}.items():
    integ = [k for k in keys if L[k]['kind'] == 'integration']
    out[split] = {
        'all': {name: confusion(keys, p) for name, p in PRED.items()},
        'integrations': {name: confusion(integ, p) for name, p in PRED.items()},
        'kinds': dict(collections.Counter(L[k]['kind'] for k in keys)),
        'calls_xmlrpc': sum(L[k]['calls_xmlrpc'] for k in keys),
        'calls_xmlrpc_ci95': wilson(sum(L[k]['calls_xmlrpc'] for k in keys), len(keys)),
        'integrations_calling_xmlrpc': sum(L[k]['calls_xmlrpc'] for k in integ), 'integrations_n': len(integ),
        'integrations_calling_xmlrpc_ci95': wilson(sum(L[k]['calls_xmlrpc'] for k in integ), len(integ)),
        'grep_rows_total': sum(G[k]['rows'] for k in keys),
        'grep_rows_on_non_xmlrpc_projects': sum(G[k]['rows'] for k in keys if not L[k]['calls_xmlrpc']),
        'doctor_call_sites_total': sum(D[k]['call_sites'] for k in keys),
    }
    # census facts from labels, integrations that call XML-RPC
    callers = [k for k in integ if L[k]['calls_xmlrpc']]
    out[split]['callers_auth'] = dict(collections.Counter(a for k in callers for a in L[k]['auth']))
    out[split]['callers_via'] = dict(collections.Counter(v for k in callers for v in L[k]['xmlrpc_via']))
    out[split]['callers_services'] = dict(collections.Counter(s for k in callers for s in sorted({m.split('.')[0] for m in L[k]['xmlrpc_methods']})).most_common())
    out[split]['callers_methods'] = dict(collections.Counter(m for k in callers for m in L[k]['xmlrpc_methods']).most_common())
    out[split]['callers_also_rest'] = dict(collections.Counter(L[k]['uses_rest'] for k in callers))
    # method level on labelled integrations with methods
    rows = []
    for k in callers:
        lab = {m for m in L[k]['xmlrpc_methods'] if '*' not in m}
        if not lab: continue
        got = set(D[k]['methods'])
        app = set(D[k].get('methods_outside_tests', D[k]['methods']))
        rows.append({'key': k, 'labelled': sorted(lab), 'doctor': sorted(got), 'missed': sorted(lab - got), 'extra': sorted(got - lab),
                     'extra_outside_tests': sorted(app - lab)})
    lab_n = sum(len(r['labelled']) for r in rows); hit = sum(len(r['labelled']) - len(r['missed']) for r in rows)
    out[split]['methods'] = {'projects': len(rows), 'labelled_methods': lab_n, 'found': hit,
                             'recall': round(hit / lab_n, 3) if lab_n else None,
                             'doctor_extra_methods': sum(len(r['extra']) for r in rows),
                             'doctor_extra_methods_outside_tests': sum(len(r['extra_outside_tests']) for r in rows), 'rows': rows}
    # auth agreement on XML-RPC callers
    agree = collections.Counter()
    for k in [k for k in keys if L[k]['calls_xmlrpc']]:
        la = set(L[k]['auth']); da = set(D[k]['auth'])
        agree['api_key_label'] += 'api_key' in la; agree['api_key_both'] += 'api_key' in la and 'api_key' in da
        agree['api_key_doctor_only'] += 'api_key' in da and 'api_key' not in la
        agree['oauth_label'] += 'oauth2' in la; agree['oauth_both'] += 'oauth2' in la and 'oauth' in da
        agree['oauth_doctor_only'] += 'oauth' in da and 'oauth2' not in la
    out[split]['auth_agreement'] = dict(agree)

json.dump(out, open(OUT, 'w'), indent=1)
for split in ('raw', 'dedup'):
    o = out[split]
    print(f"== {split}: n={sum(o['kinds'].values())} kinds={o['kinds']} calls_xmlrpc={o['calls_xmlrpc']} ci={o['calls_xmlrpc_ci95']}")
    for scope in ('all', 'integrations'):
        for name, c in o[scope].items():
            print(f"  {scope:12} {name:14} tp={c['tp']} fp={c['fp']} fn={c['fn']} tn={c['tn']} P={c['precision']} R={c['recall']} acc={c['accuracy']}")
    print('  grep rows total', o['grep_rows_total'], 'on non-xmlrpc', o['grep_rows_on_non_xmlrpc_projects'], '| doctor sites', o['doctor_call_sites_total'])
    print('  methods', {k: v for k, v in o['methods'].items() if k != 'rows'})
    print('  auth', o['auth_agreement'], '| callers auth', o['callers_auth'], 'via', o['callers_via'], 'rest', o['callers_also_rest'])
    print('  services', o['callers_services'])
