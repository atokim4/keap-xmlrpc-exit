# keap-xmlrpc-exit

Tools for moving a PHP / WordPress Keap (Infusionsoft) integration off XML-RPC and onto REST v2:

- **keap-doctor**: scans a codebase and lists every XML-RPC call with `file:line`, what it maps to in REST v2 and a rough effort estimate.
- **A shim** with the same method signatures as the XML-RPC services of `infusionsoft/php-sdk` (`contacts('xml')`, `data()`, `emails('xml')`) that runs on REST v2 with a PAT, Service Account Key or OAuth token.
- **A method atlas**: all 126 XML-RPC methods of the two common PHP SDKs mapped to REST v2 operationIds, with the `swagger.yml` line for every row that names a REST v2 operation.
- **A census** of 249 public PHP projects that mention Keap or Infusionsoft, scored on a held-out sample labelled before the scanner existed.

Everything here is checked against Keap's **official** REST v2 spec (`infusionsoft/keap-sdk`, `sdks/v2/swagger.yml`) and Keap's official PHP SDK. None of it was run against a live Keap account. Keep that in mind when you read any number below.

![keap-doctor output on a public WordPress plugin](assets/keap-doctor.png)

## Why now

Keap's partner help center (articles 48456970764557 and 41277574163469, re-read 2026-12-20) says XML-RPC becomes "fully deprecated on March 15, 2027, without warranty or support". It is **not** being switched off: integrations keep running, but there will be no fixes, patches or support tickets for XML-RPC after that date. The earlier Dec 31 2026 sunset was replaced by this. Keap also says REST v2 "is a rebuild, not a simple update", and its own XML-RPC to REST v2 mapping spreadsheet sits on SharePoint behind a Microsoft sign-in, so there was no public, line-cited mapping to work from.

## Quickstart

Not on Packagist yet. Add the repo as a VCS source:

```bash
composer config repositories.keap-xmlrpc-exit vcs https://github.com/atokim4/keap-xmlrpc-exit
composer require --dev atokim4/keap-xmlrpc-exit:dev-main
vendor/bin/keap-doctor scan .
```

Or clone it and point it at any folder:

```bash
git clone https://github.com/atokim4/keap-xmlrpc-exit && cd keap-xmlrpc-exit
composer install
bin/keap-doctor scan /path/to/wp-content/plugins/my-keap-plugin --format markdown > keap-report.md
```

Options: `--format text|json|markdown`, `--no-sites`, `--include-vendor` (vendor/ is skipped by default), `--fail-on-xmlrpc` (exit 1 when any call is found, for CI). PHP 8.3+ (the suite runs on 8.4), `ext-curl`, `ext-json`, no runtime dependencies.

### What keap-doctor detects

It works on PHP tokens, not regexes, so comments and strings that just mention "xml" are ignored. It knows:

- `infusionsoft/php-sdk`: `$infusionsoft->contacts('xml')->add(...)`, `->data()->query(...)`, magic properties (`$infusionsoft->data->query`), Laravel facades, clients stored in `$this->props`.
- Keap's old PHP-iSDK (`$app->dsQuery(...)`, `$app->addCon(...)`, ...) including renamed forks bundled inside plugins. Generic names like `getFile` need proof that the receiver is an iSDK object before they count.
- `novaksolutions/infusionsoft-php-sdk` static helpers and table objects (`Infusionsoft_DataService::query(new Infusionsoft_Product(), ...)`, `new Infusionsoft_Job($id)`).
- Hand-built XML (`<methodName>DataService.query</methodName>`, also inside heredocs and interpolated strings) and raw `"Service.method"` literals.
- Auth evidence (legacy API key vs OAuth), and the DataService table behind each `query`/`load`/`add`, because the REST v2 answer depends on the table.

Bundled SDK copies are recognised by their declared classes and reported as "sdk-only" instead of flooding the report.

## The shim

```php
// before
$infusionsoft = new \Infusionsoft\Infusionsoft([...]);
// after
$infusionsoft = \KeapExit\Shim\Infusionsoft::withToken(getenv('KEAP_PAT'));

$id = $infusionsoft->contacts('xml')->addWithDupCheck(['FirstName' => 'Ann', 'Email' => 'ann@example.com'], 'Email');
$infusionsoft->contacts('xml')->addToGroup($id, $groupId);   // groups are REST v2 tags
$rows = $infusionsoft->data()->query('Contact', 100, 0, ['Email' => 'ann%'], ['Id', 'FirstName', 'Email']);
$infusionsoft->emails('xml')->optIn('ann@example.com', 'Signed up on the site');
```

This exact snippet runs in the test suite (`tests/Shim/ReadmeExampleTest.php`).

Covered: `ContactService` add / addWithDupCheck / load / update / merge / findByEmail / addToGroup / removeFromGroup, `DataService` query / count / add / update / load / delete / findByField on the Contact, ContactGroup, ContactGroupAssign and Product tables (read and write) and Job, Invoice, Payment (read), `APIEmailService` optIn / optOut / getOptStatus.

How it behaves:

- **No silent field loss.** A field REST v2 has no place for (`Password`, `Username`, `Validated`, `ContactNotes`, ...) raises a `ShimFault` starting with `[NoRestEquivalent]`. A method that is in the atlas but not in the shim raises `[NotMapped]` with the REST v2 operations to use. Nothing is guessed.
- **XML-RPC query semantics are kept.** Every condition, including `%` anywhere in a value, is evaluated client-side. Only filters that return a superset of the right rows are pushed down to REST v2 (exact match, trailing-% prefix, id comparisons). A query that would have to read too much stops with `[QueryTooBroad]` (`maxScan` budget) instead of paging the whole account.
- **Pagination that survives a missing `next_page_token`.** Developers on Keap's forum report list endpoints that stop returning the token. Where the spec allows `order_by=id` plus an `id>` (or `contact_id>`) filter, the paginator resumes from the last id it saw. The paginator does this for 6 of the 60 paginated list operations. The spec allows it for 11: companies, tasks, two notes endpoints and product categories qualify too, but the paginator doesn't cover them yet. On the others it throws `PaginationGapException` instead of returning a short list as if it were complete. Repeated tokens and ignored filters are detected too.
- **Money.** The spec uses four representations for money (80 properties: plain doubles, `CurrencyValue` objects with int64 minor units, decimal strings, bare minor units). XML-RPC callers get the double major units they had before, scaled with exact decimal maths and ISO 4217 exponents.
- **Retries.** 429 is always retried and honours `Retry-After` (seconds, HTTP date, and `0`, which a falsy check would skip). 5xx is retried only for idempotent verbs, so a `POST` that half-worked is not sent twice.
- **Addresses.** REST v2 wants ISO 3166 codes for writes (`country_code` alpha-3, `region_code` like `US-AZ`); XML-RPC took free text. The shim converts what it can and reports the rest through `$infusionsoft->warnings()`.
- **Auth.** PATs, Service Account Keys and OAuth access tokens go as `Bearer`; `Credentials::serviceKey($key, true)` sends `X-Keap-API-Key` instead. A legacy 32-hex XML-RPC API key is refused with an explanation: Keap's migration guide lists legacy keys as the XML-RPC auth and OAuth 2.0 for REST v2, and the REST v2 docs use PATs and SAKs.

## The method atlas

`resources/atlas.csv` / `atlas.json`, built by `scripts/build-atlas.php` from `resources/atlas-map.json`. Every operationId is validated against the spec at build time.

| Verdict | Methods | Meaning |
|---|---:|---|
| exact | 53 | one REST v2 call does the same job |
| multi-call | 3 | possible, needs several calls |
| partial | 43 | possible, but fields or behaviour are lost |
| none | 27 | no REST v2 equivalent in the spec |

Plus 35 legacy DataService tables mapped to REST v2 resources. Some rows that tend to surprise people:

- Contact custom fields can be created and deleted in REST v2 but there is no update operation.
- XML-RPC `%` matched anywhere in a value; REST v2 filter wildcards are a trailing `*` only.
- `ContactService.runActionSequence` (legacy action sets) has no equivalent; it has to be rebuilt as an automation.
- `UpdateOrderRequest` has no `synced` field, and email templates cannot be created or updated.
- The spec lists `notes` as a selectable contact field, but neither the Contact schema nor the create/update request has a `notes` property.

18 of the 126 rows are marked `verified: parity` (see below). The rest are `spec-read`: my reading of the spec, not a test result.

## The census

**Population.** 605 candidates on 2026-12-20: 82 WordPress.org plugins found by searching "infusionsoft" and "keap", 343 Packagist packages, 180 GitHub repos (forks excluded). 579 were downloaded; 249 mention Infusionsoft or Keap in their own source. Lists: `census/population.csv`, `census/relevant.csv`.

**Protocol.** 60 projects were drawn at random (seed 20261220). A separate AI agent read their code (these are not human labels) and recorded, per project, whether it calls XML-RPC, which services and methods, which auth, and whether it already uses REST. The labels were frozen with a sha256 before keap-doctor was written (`census/FROZEN.txt`). keap-doctor was then frozen and scored once. `census/DOCTOR-FROZEN.txt` records the sha256 of every scanner file at that point, and the frozen scanner's raw output is committed as `census/heldout-doctor.jsonl`, which is what `score.py` scores. The code in this repo is v0.2, so those hashes describe the earlier version, not the current files (this public repo is a squashed snapshot without the development history). 5 duplicate pairs (copies or near-copies) are removed, which leaves 55. All census numbers come from the labels, not from the scanner.

What the sample says (corrected 2026-12-23: a fifth duplicate pair was missed at first, and the earlier figures were 21 of 30):

- **20 of 29 integrations are labelled as calling XML-RPC** (69%, Wilson 95% CI 51-83%). One of the 20 is a test skeleton that loads iSDK without calling it yet; without it the figure is 19 of 29. None of those 20 uses REST v2; 2 also use REST v1.
- 13 of the 20 are written for a legacy API key, 6 for OAuth, 1 with a PAT/SAK.
- DataService, the generic table API, is used by 15 of the 20; ContactService by 10.
- Clients: 9 use the old iSDK, 5 `infusionsoft/php-sdk`, 4 novaksolutions, 2 hand-rolled XML.
- Of 80 method uses in those projects (each method counted once per project), 28 map 1:1 to REST v2, 40 lose fields or behaviour, 11 have no equivalent per the spec (1 is not in the catalog at all).
- 6 of the 19 projects with named methods use only methods and tables the shim covers with parity tests.

**keap-doctor vs Keap's own grep.** Keap's migration guide (article 41200239927821, step 1) suggests a Python grep for `data\(|DataService|xmlrpc|xml`. It is reproduced in `census/keap_grep_baseline.py`. On the 55 projects it reported 28,232 pattern matches on 16,631 distinct lines, 2,437 of those lines in projects labelled as making no XML-RPC call. keap-doctor reported 645 call sites.

| Repo-level "calls XML-RPC" (dedup 55) | Precision | Recall |
|---|---:|---:|
| keap-doctor v0.1 (frozen) | 0.92 | 0.71 |
| Keap's grep script | 0.69 | 0.87 |
| keap-doctor v0.1, on the 29 integrations | 0.89 | 0.85 |
| Keap's grep, on the 29 integrations | 0.71 | 0.85 |

Of v0.1's 9 misses, 6 were projects with no call of their own (SDK packages, a provider and the test skeleton) and 3 used call styles it did not know yet (php-sdk magic properties, `data('xml')` through a facade, hand-built `<methodName>` XML). v0.2 handles those and scores 0.90 / 0.95 on the integrations, **but that is post-hoc**: it was tuned after reading the errors on the same held-out set, so it is not an unbiased estimate. The held-out set is burned for tuning now; any future scanner change has to be judged on new data.

Reproduce the scores (from the repo root): `python3 -I census/score.py` and `python3 -I census/atlas_cover.py`. Check the frozen labels: `sha256sum -c <(head -2 census/FROZEN.txt)`. The downloaded source code is not in this repo; `census/download_corpus.py` fetches it again from the listed public sources.

## How it was verified

- **REST v2 stub from the spec.** `tests/Stub` routes every path in `swagger.yml`, validates every request body and query parameter (400 on violation) and every response it sends (it fails the test if its own response breaks the schema). 30 operations have handlers; the rest answer 501.
- **The stub is checked with Keap's official PHP SDK, unmodified** (`keap/keap-sdk` 2.0.29, `OfficialSdkConformanceTest`). One thing learned on the way: when the stub served `Tag.id` as an integer instead of the string the spec declares, the official SDK deserialised it without complaint. So "the SDK accepts it" alone proves little, and the stub also validates its own responses.
- **XML-RPC baseline.** A separate XML-RPC stub with its own legacy tables, driven by unmodified `infusionsoft/php-sdk` 1.6.8 through `->setUrl()`.
- **Parity.** 31 scenarios (21 round-trips, 3 reads of seeded data, 7 faults) run the same PHP code twice: legacy SDK against the XML-RPC stub, shim against the REST v2 stub. A row counts only if the legacy run succeeded first. Result: 31/31, 0 spec-invalid requests (`resources/parity.json`, `scripts/run-parity.php`). A mutation check showed round-trips hide symmetric mapping bugs (Phone1 written to the PHONE2 slot was caught by 1 of 31 scenarios), so there are also tests that assert the exact REST body the shim sends.
- 313 PHPUnit tests, PHPStan at level max.

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse --memory-limit=1G
php scripts/run-parity.php      # rewrites resources/parity.json
```

### A trap in infusionsoft/php-sdk 1.6.8

In a fresh project, `composer require infusionsoft/php-sdk:1.6.8` installs fine, then the first XML-RPC call throws `LogicException: You cannot use "Http\Message\MessageFactory\DiactorosMessageFactory" as the "php-http/message-factory" package is not installed`. 1.6.8 dropped `php-http/message-factory` from its requirements while the XML-RPC path still uses it. If you hit this, `composer require php-http/message-factory:^1.1` fixes it. It only shows up when no other package pulls that dependency in, so an install that still has it from 1.6.7 or another dependency won't show the problem.

## Limits

- **No live Keap account.** Self-serve sandbox signup was down in December 2026, so everything is "against the official spec and SDK". Behaviour the spec does not define (default page size, the result strings for applying a tag twice, whether a token comes back on a full last page) is the stub's choice.
- Legacy XML-RPC behaviour (fault strings, `getOptStatus` 0/1, `optIn` returning false after an opt-out) is modelled from the SDK docblocks and the iSDK comments, because Keap's XML-RPC reference is offline.
- Pushdown assumes REST `==` filters are case-insensitive like XML-RPC. If live Keap is case-sensitive, an exact pushdown could miss rows that the client-side check cannot add back.
- Updates to list fields (emails, phones, addresses) are GET then PATCH, so they are not atomic against a concurrent writer.
- The shim does not refresh OAuth tokens; pass it a valid token, PAT or SAK.
- On tables without a keyset listing, `query` reads up to `maxScan` rows per call.
- Money conversion follows `resources/money-fields.json`, a classification of 80 money properties found in the spec by name (at least a few more exist). It is only as good as that classification.
- keap-doctor cannot tell dead code from live code: a plugin that moved to REST v2 but kept an unused XML-RPC helper is still flagged (2 of its false positives in the census).
- The effort estimate is a planning number from a documented per-call-site model (`src/Doctor/EffortModel.php`), not a quote.

## Layout

```
bin/keap-doctor        CLI
src/Doctor             scanner, method index, effort model, renderers
src/Shim               infusionsoft/php-sdk compatible facade, table adapters, legacy query engine
src/Rest  src/Http     REST v2 client, paginator, credentials, retry policy, curl transport
src/Money src/Spec     money normaliser, OpenAPI 3.1 subset validator
src/XmlRpc             XML-RPC codec used by the baseline stub
resources/             official swagger.yml (Apache-2.0, unmodified) + generated atlas, catalog, tables, pagination, money, parity
scripts/               generators for everything in resources/
census/                population, frozen held-out labels, scorer, Keap grep baseline
tests/                 unit tests, REST v2 + XML-RPC stubs, official SDK conformance, parity
```

## License

MIT. `resources/keap-rest-v2.swagger.yml` is Keap's spec, Apache-2.0 per its `info.license`, included unmodified. Keap and Infusionsoft are trademarks of their owners; this project is not affiliated with them.

Built by Sunnatulla ([atokim4](https://github.com/atokim4)). If you need help moving an integration, I take these jobs on [Upwork](https://www.upwork.com/freelancers/~01863728f2ee7efc87).
