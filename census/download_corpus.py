#!/usr/bin/env python3
"""Download each population row's source (latest release) into corpus/<slug>/, PHP/JS/PY files only.
Writes census/corpus-index.csv with status. Archives are untrusted data: only extracted, never executed."""
import csv, io, json, os, re, sys, tarfile, time, urllib.request, zipfile
from concurrent.futures import ThreadPoolExecutor
UA = {"User-Agent": "keap-xmlrpc-census/0.1"}
KEEP = (".php", ".inc", ".module", ".js", ".py", ".rb", ".ts")
MAXB = 60 * 1024 * 1024
root, pop, out = sys.argv[1], sys.argv[2], sys.argv[3]

def fetch(url):
    with urllib.request.urlopen(urllib.request.Request(url, headers=UA), timeout=120) as r:
        data = r.read(MAXB + 1)
    if len(data) > MAXB: raise ValueError("too big")
    return data

def slug(k): return re.sub(r"[^A-Za-z0-9._-]+", "__", k)

def extract(data, dest):
    n = 0
    if data[:2] == b"PK":
        z = zipfile.ZipFile(io.BytesIO(data))
        items = [(i.filename, lambda i=i: z.read(i)) for i in z.infolist() if not i.is_dir()]
    else:
        t = tarfile.open(fileobj=io.BytesIO(data), mode="r:*")
        items = [(m.name, lambda m=m: t.extractfile(m).read()) for m in t.getmembers() if m.isfile()]
    for name, rd in items:
        name = name.replace("\\", "/")
        if ".." in name.split("/") or name.startswith("/"): continue
        if not name.lower().endswith(KEEP): continue
        if "/vendor/" in "/" + name or "/node_modules/" in "/" + name: continue  # bundled deps are not the integration's own code
        p = os.path.join(dest, name)
        os.makedirs(os.path.dirname(p), exist_ok=True)
        with open(p, "wb") as f: f.write(rd())
        n += 1
    return n

def resolve(r):
    if r["source"] == "wordpress.org": return r["download"], ""
    if r["source"] == "github":
        return f"https://codeload.github.com/{r['id']}/tar.gz/refs/heads/{r['download']}", ""
    d = json.load(urllib.request.urlopen(urllib.request.Request(f"https://repo.packagist.org/p2/{r['id']}.json", headers=UA), timeout=60))
    vers = d["packages"].get(r["id"]) or []
    for v in vers:
        if v.get("dist") and v["dist"].get("url"): return v["dist"]["url"], v.get("version", "")
    raise ValueError("no dist")

def work(r):
    dest = os.path.join(root, slug(r["key"]))
    if os.path.isdir(dest) and os.listdir(dest): return {**r, "status": "cached", "files": len(sum([f for _, _, f in os.walk(dest)], [])), "version": ""}
    try:
        url, ver = resolve(r)
        n = extract(fetch(url), dest)
        return {**r, "status": "ok", "files": n, "version": ver}
    except Exception as e:
        return {**r, "status": "err:" + str(e)[:60], "files": 0, "version": ""}

rows = list(csv.DictReader(open(pop)))
with ThreadPoolExecutor(6) as ex: res = list(ex.map(work, rows))
with open(out, "w", newline="") as f:
    w = csv.DictWriter(f, fieldnames=list(res[0].keys())); w.writeheader(); w.writerows(res)
print({s: sum(1 for x in res if x["status"].split(":")[0] == s) for s in ["ok", "cached", "err"]})
