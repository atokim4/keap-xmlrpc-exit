#!/usr/bin/env python3
"""Build the census population list (no source download yet).
Sources: WordPress.org plugin search, Packagist dependents + search, GitHub repo search (unauthenticated)."""
import csv, json, time, urllib.parse, urllib.request, sys

UA = {"User-Agent": "keap-xmlrpc-census/0.1"}
def get(url):
    for i in range(4):
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers=UA), timeout=60) as r:
                return json.load(r)
        except Exception as e:
            print("retry", url, e, file=sys.stderr); time.sleep(8 * (i + 1))
    raise SystemExit("failed " + url)

rows = {}
def add(key, **kw):
    if key not in rows: rows[key] = kw

# 1. WordPress.org
for term in ["infusionsoft", "keap"]:
    page = 1
    while True:
        q = urllib.parse.urlencode({"action": "query_plugins", "request[search]": term, "request[per_page]": 100, "request[page]": page})
        d = get("https://api.wordpress.org/plugins/info/1.2/?" + q)
        for p in d["plugins"]:
            add("wp:" + p["slug"], source="wordpress.org", id=p["slug"], name=p["name"][:80], installs=p["active_installs"],
                updated=p.get("last_updated", "")[:10], download=p["download_link"], query=term)
        if page >= d["info"]["pages"]: break
        page += 1

# 2. Packagist dependents + search
for pkg in ["infusionsoft/php-sdk", "novaksolutions/infusionsoft-php-sdk", "keap/keap-sdk"]:
    d = get(f"https://packagist.org/packages/{pkg}/dependents.json")
    for p in d["packages"]:
        add("pkg:" + p["name"], source="packagist", id=p["name"], name=(p.get("description") or "")[:80], installs=p["downloads"],
            updated="", download="", query="dependent:" + pkg)
for term in ["infusionsoft", "keap"]:
    url = "https://packagist.org/search.json?per_page=100&q=" + term
    while url:
        d = get(url)
        for p in d["results"]:
            add("pkg:" + p["name"], source="packagist", id=p["name"], name=(p.get("description") or "")[:80], installs=p["downloads"],
                updated="", download="", query="search:" + term)
        url = d.get("next")

# 3. GitHub repo search (unauthenticated: 10 req/min)
for term in ["infusionsoft language:PHP", "keap language:PHP", "isdk infusionsoft"]:
    for page in range(1, 4):
        q = urllib.parse.urlencode({"q": term, "per_page": 100, "page": page, "sort": "updated"})
        d = get("https://api.github.com/search/repositories?" + q)
        for r in d.get("items", []):
            if r.get("fork"): continue
            add("gh:" + r["full_name"], source="github", id=r["full_name"], name=(r.get("description") or "")[:80],
                installs=r["stargazers_count"], updated=r["pushed_at"][:10], download=r["default_branch"], query=term)
        time.sleep(7)
        if len(d.get("items", [])) < 100: break

with open(sys.argv[1], "w", newline="") as f:
    w = csv.DictWriter(f, fieldnames=["key", "source", "id", "name", "installs", "updated", "download", "query"])
    w.writeheader()
    for k in sorted(rows): w.writerow({"key": k, **rows[k]})
print(len(rows), "rows", {s: sum(1 for r in rows.values() if r["source"] == s) for s in ["wordpress.org", "packagist", "github"]})
