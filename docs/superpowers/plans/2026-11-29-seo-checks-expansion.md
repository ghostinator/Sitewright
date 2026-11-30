# SEO Checks Expansion Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add eight groups of SEO checks to the single-page analysis and the Site Audit, and give every finding (new and existing) both a one-click fix where one is safe and exact manual instructions.

**Architecture:** New checks are pure functions in `core/AuditChecks.php` fed by facts the crawler already sees (one fetch per page), plus a few site-level fetches done once per audit. A new `core/Remedies.php` catalog maps every issue code to platform-specific manual steps and an optional fix action; `core/AuditFix.php` carries fixes out (redirect rules through the existing redirections table, or signed calls to a new consent-gated `/site-fixes` route in the WordPress plugin 1.5.0). The UI shows steps and a fix button next to each problem type.

**Tech Stack:** PHP 8.1–8.4, MariaDB/MySQL, vanilla JS (strict CSP, DOM via `el()` and `textContent`), WordPress plugin `agent/wordpress/sitewright-agent.php`.

**Spec:** No separate spec file. The approved scope is the brainstorm in this conversation (2026-11-29): owner said "add all of these" and "results should offer to fix it if possible via plugin or such, or provide exact instructions… we need both options". Decisions in **Design decisions** below stand in for the spec.

## Global Constraints

- PHP 8.1 floor; strict types; no new Composer dependencies.
- Strict CSP: no inline scripts or styles; build DOM with `el()` and `textContent`, never `innerHTML` with data.
- Every config leaf is added to `core/Settings.php` registry AND given a default in `core/Config.php`; regenerate `docs/SETTINGS_REFERENCE.md` with `docker run ... php bin/settings-doc.php > docs/SETTINGS_REFERENCE.md` (a test requires it to match).
- Every new issue code is added to `SiteAudit::CATALOG` (`code => [severity, title, advice]`) AND to `Remedies::CATALOG`; a test fails when either is missing.
- `SeoAnalyzer::calculateScore` is NOT changed (watchlist score history stays comparable).
- An audit never fails its job because of a new check: every extra fetch is wrapped, bounded by the audit deadline, and a failure only omits that finding.
- The plugin only changes a site when (a) the owner ticked the consent in WordPress and (b) someone pressed a button in Sitewright. No change is made by a sync or an audit.
- Migrations are numbered from `036_`; none is needed unless a task says so.
- New outside requests (sitemap files, image HEAD checks, PageSpeed) go through `SafeHttpClient`; document them in `docs/NETWORK_AND_PRIVACY.md`.
- Plugin version becomes `1.5.0`. Publishing the GitHub release `plugin-v1.5.0` is outward-facing: do it only when the owner says so.
- Worker processes keep old code: after deploying core changes, restart workers only when zero jobs are running. Do deploy and restart as separate commands.
- Tests: `tests/cases/NN_name.php` style (`test('…', fn)`, `eq`, `ok`, `fakeWeb`, `html()`); run PHP in Docker on 8.1, 8.3, 8.4; JS tests in `tests/js/render.test.js`.

## Design decisions (rulings made while planning)

1. **New findings are not part of the 0–100 page score.** They appear as findings with severity.
2. **Manual steps are chosen by platform:** `Remedies::for()` returns the most specific steps available for `rank_math`, `yoast`, `wordpress`, then `generic`; `generic` is mandatory for every code.
3. **One-click fixes (this plan):** redirect rules (`redirect_chain`, `redirected_link`, broken links with a suggestion; reusing the existing rule table), and through plugin 1.5.0: security headers, upgrade-insecure-requests (mixed content), fallback social tags, a `Sitemap:` line in robots.txt, and turning "discourage search engines" off. Everything else is manual steps only.
4. **HSTS is separate and needs explicit confirmation** in the UI because it is hard to undo.
5. **Image size checks are sampled:** at most `audit.image_checks_max` image HEAD requests per audit.
6. **PageSpeed in an audit** runs only when `pagespeed.enabled` is on, for at most `audit.psi_pages` pages; a rate-limited answer is noted in the audit summary, never raised as an issue.

## Non-goals

- Writing page titles and descriptions into Rank Math or Yoast through the plugin (a separate project: same pattern as the Piwigo suggestions, with Azure drafts).
- Changing the 0–100 score; auto-resizing images; editing a physical `robots.txt`.
- Layout review of existing pages (a separate pass).

## Review Focus

1. A site whose `robots.txt` is missing, returns 5xx, or has `Allow:` lines overriding a `Disallow:` must not produce false "blocked" findings (Task 1, Task 4).
2. A sitemap index pointing at huge or unreachable child sitemaps must not stall the audit (Task 1).
3. A site behind a CDN that adds headers must not be told its own headers are missing when the crawler saw them (Task 5).
4. A fix button must never appear for a site without the plugin, without the owner's consent, or for a viewer-role user (Task 7).
5. Re-running an audit after a fix must show the finding as fixed, and a fix pressed twice must not duplicate a redirect rule or break (Task 7).
6. A page with several `<link rel=canonical>` or invalid JSON-LD must not crash the analyser (Task 3).

## File Structure

| File | Responsibility |
|---|---|
| `core/Robots.php` (new) | Parse robots.txt (Disallow, Allow, Sitemap lines); decide if a path is blocked |
| `core/SitemapReader.php` (new) | Fetch sitemap files (index depth 1), return URL list |
| `core/AuditChecks.php` (new) | Pure checks: per-page, cross-page, site-level; returns `[code, url, detail]` |
| `core/Remedies.php` (new) | Manual steps + fix action per issue code |
| `core/AuditFix.php` (new) | Carry out a fix: redirect rule or plugin call; log it |
| `core/SeoAnalyzer.php` | Extra facts in `analyseHtml` output (no score change) |
| `core/SiteAudit.php` | Wire the checks into the crawl; new catalog entries |
| `core/Crawler.php` | Use `Robots`; expose redirect chain and fetch errors to hooks |
| `core/SiteAuditController.php` | Issues endpoint returns remedies; new fix endpoint |
| `agent/wordpress/sitewright-agent.php` | 1.5.0: consent `site_fixes`, route `/site-fixes`, the behaviours |
| `public/assets/js/app.js`, `public/index.php`, `public/assets/css/style.css` | Show steps, fix buttons, extra findings |
| `tests/cases/63_*.php` … `66_*.php`, `tests/js/render.test.js`, `tests/e2e/wordpress.php` | Tests |

---

### Task 1: Robots and sitemap readers

**Files:**
- Create: `core/Robots.php`, `core/SitemapReader.php`, `tests/cases/63_robots_sitemap.php`
- Modify: `core/Crawler.php` (replace private `robots()`/`blocked()` with `Robots`), `core/Config.php`, `core/Settings.php` (`audit.sitemap_urls_max`, default 2000)

**Interfaces:**
- Produces:
  - `Robots::parse(string $body): array{disallow:list<string>, allow:list<string>, sitemaps:list<string>}` (rules of `User-agent: *` only; comments stripped; `Sitemap:` lines from anywhere)
  - `Robots::blocks(array $rules, string $pathAndQuery): bool` (longest matching rule wins; on a tie Allow wins; `*` and `$` wildcards supported)
  - `Robots::fetch(SafeHttpClient $c, string $origin, float $deadline): array{rules:array, status:int}` (status 0 when unreachable)
  - `SitemapReader::read(SafeHttpClient $c, string $origin, array $robotsSitemaps, float $deadline, int $maxUrls): array{urls:list<string>, files:list<string>, error:?string}` (tries robots `Sitemap:` lines, then `/sitemap.xml`, `/wp-sitemap.xml`; follows a sitemap index one level; each file capped at 2 MB; stops at `$maxUrls` or the deadline; gzip not supported, noted as `error`)

- [ ] **Step 1: Write failing tests** in `63_robots_sitemap.php`: `Robots::parse` returns allow/disallow/sitemaps and ignores other agents; `Robots::blocks(['disallow'=>['/private'],'allow'=>['/private/ok']], '/private/ok/x')` is false and `'/private/y'` is true; `Disallow: /*.pdf$` blocks `/a.pdf` not `/a.pdf?x`; empty `Disallow:` blocks nothing; `SitemapReader::read` with `fakeWeb` returning an index → two child files returns the union, honours `$maxUrls`, returns `error` set when nothing is found; a 500 child is skipped without failing the rest.
- [ ] **Step 2: Run** `docker run … php tests/run.php 63` — Expected: FAIL (classes not found).
- [ ] **Step 3: Implement** `Robots` and `SitemapReader` per the signatures; XML read with `Html`-safe `simplexml_load_string` flags `LIBXML_NONET|LIBXML_NOENT` off (no entity expansion).
- [ ] **Step 4: Change `Crawler`** to call `Robots::fetch`/`Robots::blocks`; existing crawler tests must still pass unchanged.
- [ ] **Step 5: Run** the 8.1/8.3/8.4 matrix — Expected: all PASS.
- [ ] **Step 6: Commit** `feat: robots.txt and sitemap readers (Allow rules, wildcards, sitemap index)`.

---

### Task 2: Remedies catalog and plumbing (all existing codes covered)

**Files:**
- Create: `core/Remedies.php`, `tests/cases/64_remedies.php`
- Modify: `core/SiteAuditController.php` (`issues` and `show` responses), `core/ExportController.php` (audit CSV gets a "How to fix" column)

**Interfaces:**
- Produces:
  - `Remedies::CATALOG`: `code => ['steps' => ['generic'=>list<string>, 'wordpress'?=>list<string>, 'rank_math'?=>list<string>, 'yoast'?=>list<string>], 'fix' => ?array{action:string,label:string,needs:string}]`. `needs` is one of `redirect`, `site_fixes`.
  - `Remedies::for(string $code, array $ctx): array{steps:list<string>, fix:?array{action:string,label:string,available:bool,why_not:?string}}` with `$ctx = ['platform'=>?string,'seo_plugin'=>?string('rank_math'|'yoast'|'none'),'connected'=>bool,'features'=>array<string,bool>,'role'=>string]`. `steps` = the most specific list for the context, else `generic`. `fix.available` is false with a plain-words `why_not` when: no plugin connected, owner has not ticked the consent, or role is viewer.
- Existing codes that need steps now (all 21 in `SiteAudit::CATALOG`), each with exact click paths: e.g. `missing_description`: generic = "Add `<meta name=\"description\" content=\"…\">` inside `<head>`"; rank_math = "Edit the page → Rank Math panel → Edit Snippet → Description"; yoast = "Edit the page → Yoast SEO box → Meta description". Fix actions for existing codes: `broken_link` and `redirected_link` use `action:'redirect'`, `needs:'redirect'`; all others `fix:null` for now.

- [ ] **Step 1: Failing test** `every SiteAudit::CATALOG code has a Remedies entry with a non-empty generic step list`; `for()` picks `rank_math` steps when `seo_plugin='rank_math'`, falls back to `generic` for an unknown platform; a viewer role or `connected=false` gives `fix.available=false` with a non-empty `why_not`.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement** `Remedies` with the 21 existing entries.
- [ ] **Step 4: Controller:** `SiteAuditController::issues` adds `remedy` (output of `for()`) to each type group; context built from `SiteProfile` platform, the `site_remote` kind `seo` plugin value, the site's `features` consent, and the request user's role.
- [ ] **Step 5: CSV:** audit issues export gains a "How to fix" column (generic steps joined by " ").
- [ ] **Step 6: Run** the matrix — Expected: PASS.
- [ ] **Step 7: Commit** `feat: how-to-fix steps and fix availability for every audit finding`.

---

### Task 3: Per-page facts and checks (headings, social, mixed content, canonical tag, images, weight, schema, hreflang)

**Files:**
- Create: `core/AuditChecks.php`, `tests/cases/65_page_checks.php`
- Modify: `core/SeoAnalyzer.php` (extra keys only), `core/SiteAudit.php` (`CATALOG`, call `AuditChecks::page` inside `on_page`), `core/Remedies.php`, `core/Config.php`, `core/Settings.php` (`audit.html_max_kb`=500, `audit.lazy_min_images`=6)

**Interfaces:**
- Produces: `AuditChecks::page(array $analysis, array $res, \DOMDocument $dom): list<array{0:string,1:string}>` returning `[code, detail]`. `SeoAnalyzer::analyseHtml` gains keys: `headings.order` (list of levels 1–6 in document order, max 300), `links_canonical` (`list<string>` of every canonical href), `mixed` (`list<string>` http:// subresources on an https page, max 20), `social` (`og:title`, `og:description`, `og:image`, `twitter:card` presence), `images_detail` additions (`has_dims`, `lazy`), `schema_errors` (count of unparseable ld+json blocks), `hreflang` (`list<array{lang:string,href:string}>`).
- New codes (severity): `heading_skip` (low), `social_tags_missing` (low), `mixed_content` (high), `canonical_multiple` (medium), `canonical_offsite` (low), `image_no_dimensions` (low), `image_not_lazy` (low), `page_heavy` (medium), `schema_invalid` (medium), `schema_missing_fields` (low), `hreflang_bad_code` (medium), `hreflang_no_self` (medium), `hreflang_no_x_default` (low).
- Schema required fields (in `AuditChecks::SCHEMA_REQUIRED`): `Organization`/`LocalBusiness` → `name`; `LocalBusiness` also `address`; `Article`/`BlogPosting`/`NewsArticle` → `headline`, `image`, `datePublished`, `author`; `Product` → `name` and one of `offers`/`review`/`aggregateRating`; `BreadcrumbList` → `itemListElement`; `FAQPage` → `mainEntity`; `Event` → `name`, `startDate`, `location`. `@graph` arrays are flattened first; `@type` may be a list.
- Remedies: `mixed_content` fix `{action:'plugin_upgrade_insecure', needs:'site_fixes'}`; `social_tags_missing` fix `{action:'plugin_social', needs:'site_fixes'}` only when `seo_plugin='none'`; the rest manual (with rank_math/yoast paths: schema → Rank Math "Schema" tab / Yoast "Schema" tab).

- [ ] **Step 1: Failing tests** `65_page_checks.php` using `html()` fixtures: H2→H4 gives `heading_skip` with detail "H2 then H4"; page with no `og:image` lists it in `social_tags_missing`; https page with `<img src="http://x/a.jpg">` gives `mixed_content` naming the URL; two canonical tags gives `canonical_multiple`; canonical to another host gives `canonical_offsite`; `<img>` without width/height gives `image_no_dimensions` with a count; 8 images with no `loading=lazy` gives `image_not_lazy`, 3 does not; 600 KB body gives `page_heavy`; broken JSON-LD gives `schema_invalid` and does NOT throw; `Product` with only `name` gives `schema_missing_fields` listing `offers`; `@graph` with a valid `LocalBusiness` gives none; hreflang `en-XX-bad` gives `hreflang_bad_code`, a set lacking the page's own URL gives `hreflang_no_self`, no `x-default` gives `hreflang_no_x_default`; a page with no hreflang gives none of the three.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Extend `SeoAnalyzer::analyseHtml`** with the new keys (existing keys and the score untouched). Existing analyser tests must still pass.
- [ ] **Step 4: Implement `AuditChecks::page`**; wire into `SiteAudit::crawl` `on_page` (`foreach (AuditChecks::page($r,$res,$dom) as [$c,$d]) $add($c,$d)`); add CATALOG entries and Remedies entries (every new code, with exact steps).
- [ ] **Step 5: Run** the matrix — Expected: PASS including the Task 2 "every code has a remedy" test.
- [ ] **Step 6: Commit** `feat: audit checks for headings, social tags, mixed content, canonical tags, images, page weight, schema and hreflang`.

---

### Task 4: Crawl-level checks (redirect chains/loops, canonical targets, hreflang return links, indexing consistency)

**Files:**
- Modify: `core/Crawler.php` (`on_fetch` receives the redirect list), `core/SiteAudit.php`, `core/AuditChecks.php`, `core/Remedies.php`, `core/Config.php`/`Settings.php` (none new)
- Create: `tests/cases/66_crawl_checks.php`

**Interfaces:**
- Consumes: `Robots::fetch/blocks/parse`, `SitemapReader::read` (Task 1); `AuditChecks` (Task 3).
- Changes: `on_fetch(string $requestedUrl, ?array $res, ?string $err)` — unchanged signature; `SiteAudit::crawl`'s `$fetches[$url]` gains `'hops' => list<string>` (the `$res['redirects']` list) and `'loop' => bool` (true when `$err` is "Too many redirects").
- Produces: `AuditChecks::crossPage(array $pages, array $fetches, array $sitemap, array $robots, string $base): list<array{0:string,1:string,2:string}>` returning `[code, url, detail]`.
- New codes: `redirect_chain` (medium; 2+ hops; detail "a → b → c"), `redirect_loop` (high), `canonical_broken` (high: target 4xx/5xx), `canonical_redirects` (medium), `canonical_noindex` (medium), `hreflang_no_return` (high: target page is crawled and does not list this page), `sitemap_missing` (medium: none found), `sitemap_error` (high: sitemap URL answers 4xx/5xx), `sitemap_redirects` (medium), `sitemap_noindex` (medium), `sitemap_blocked` (high: URL in sitemap but disallowed by robots.txt), `indexable_not_in_sitemap` (low; reported only when a sitemap exists; detail lists at most 20 per audit as one finding per page), `robots_blocks_all` (high: `Disallow: /` for `*`), `robots_missing_sitemap` (low: robots.txt has no `Sitemap:` line).
- Seeds: the sitemap URLs (up to `audit.sitemap_urls_max`) are added to the crawl seeds in addition to the existing ones.
- Remedies: `redirect_chain` fix `{action:'redirect', needs:'redirect'}` (flatten to final target); `robots_missing_sitemap` fix `{action:'plugin_robots_sitemap', needs:'site_fixes'}` (WordPress only); `robots_blocks_all` fix `{action:'plugin_search_visibility', needs:'site_fixes'}` (WordPress only); the rest manual. `sitemap_missing` steps for WordPress: "WordPress creates `/wp-sitemap.xml` by itself; if it is missing a plugin or the setting 'Discourage search engines' turned it off…"; Rank Math: "Rank Math → Sitemap Settings → turn on"; Yoast: "Yoast SEO → Settings → Site features → XML sitemaps".

- [ ] **Step 1: Failing tests** with `fakeWeb`: A→B→C redirect produces one `redirect_chain` on the source with detail "A → B → C"; a loop produces `redirect_loop`; page whose canonical is a 404 gives `canonical_broken`; canonical to a redirecting URL gives `canonical_redirects`; two pages with hreflang where only one links back gives `hreflang_no_return` on the one that is not returned; sitemap listing a noindex page, a 404, a redirected URL and a robots-blocked URL gives the four sitemap codes; a crawled indexable page missing from the sitemap gives `indexable_not_in_sitemap`; no sitemap at all gives exactly one `sitemap_missing` and NO `indexable_not_in_sitemap`; robots 500 or missing gives none of the robots codes and does not fail the audit; `Disallow: /` gives `robots_blocks_all`.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement** `crossPage`; in `SiteAudit::crawl` read robots and sitemap once before the crawl (bounded by `$deadline`), pass the sitemap URLs as seeds, store `hops/loop` in `$fetches`, call `crossPage` after the existing cross-page checks.
- [ ] **Step 4: Add CATALOG and Remedies entries** for every new code above.
- [ ] **Step 5: Run** the matrix; the existing audit tests (e.g. in `tests/cases/*audit*`) must pass unchanged — Expected: PASS.
- [ ] **Step 6: Commit** `feat: audit checks for redirect chains and loops, canonical targets, hreflang return links and indexing consistency`.

---

### Task 5: Site-level checks (security headers, certificate, image sizes, PageSpeed)

**Files:**
- Modify: `core/AuditChecks.php`, `core/SiteAudit.php`, `core/Remedies.php`, `core/Config.php`, `core/Settings.php` (`audit.image_max_kb`=300, `audit.image_checks_max`=60, `audit.psi_pages`=3)
- Create: `tests/cases/67_site_checks.php`

**Interfaces:**
- Consumes: `SiteExpiry::view(int $siteId, ?int $now = null): array` and `SiteExpiry::check(int $siteId, ?int $now = null): array` for the certificate (read the latest stored result; run `check` only when none exists and a site id is known); `PageSpeed::run(string $url, int $projectId = 0, ?int $watchId = null): array` and `PageSpeed::enabled()`.
- Produces: `AuditChecks::headers(array $responseHeaders, string $finalUrl): list<array{0:string,1:string}>` for the start page's headers; `AuditChecks::imageSizes(SafeHttpClient $c, array $imageUrls, int $maxKb, int $maxChecks, float $deadline): list<array{0:string,1:string,2:string}>` (HEAD, reads `Content-Length`; unknown length is skipped).
- New codes: `hdr_hsts` (medium; https sites only), `hdr_nosniff` (low), `hdr_frame` (low; satisfied by `X-Frame-Options` OR a CSP `frame-ancestors`), `hdr_referrer` (low), `cert_expiring` (high at ≤14 days, medium at ≤30), `cert_invalid` (high), `image_too_large` (medium; detail "name.jpg, 1.4 MB"), `og_image_broken` (medium), `cwv_lcp` (medium >2500 ms, high >4000 ms), `cwv_cls` (medium >0.1, high >0.25), `cwv_inp` (medium >200 ms, high >500 ms).
- Remedies: `hdr_*` fix `{action:'plugin_headers', needs:'site_fixes'}` on WordPress; `hdr_hsts` carries `confirm:true` (UI asks first); `cert_*` manual (hosting panel / Let's Encrypt / Cloudflare steps); `image_too_large` manual (compress, convert to WebP; WordPress: plugin-free path = "Media → edit image → scale", plus named options); `cwv_*` manual.
- PageSpeed pages: the start page plus the `audit.psi_pages - 1` lowest-scoring crawled pages; only when `PageSpeed::enabled()`; a `rate_limited`/`error` row writes `summary['psi_note']` (string) and no issue.

- [ ] **Step 1: Failing tests:** `headers()` with none of the four gives four codes on https and no `hdr_hsts` on an http site; `X-Frame-Options: DENY` OR `Content-Security-Policy: frame-ancestors 'self'` satisfies `hdr_frame`; `imageSizes` flags a 1.4 MB image at `maxKb=300`, skips one with no `Content-Length`, never exceeds `maxChecks` requests (assert via `$GLOBALS['__calls']`); certificate expiring in 10 days gives `cert_expiring` high, in 25 days medium, in 60 none; PageSpeed with a stubbed `PageSpeed` result (LCP 5200) gives `cwv_lcp` high; `pagespeed.enabled` off makes zero PageSpeed calls; a rate-limited result sets `psi_note` and no issue.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement**; wire into `crawl` after the cross-page checks, each in `try/catch (\Throwable)` that only skips the finding.
- [ ] **Step 4: Add CATALOG and Remedies entries.**
- [ ] **Step 5: Run** the matrix — Expected: PASS.
- [ ] **Step 6: Commit** `feat: audit checks for security headers, certificate expiry, image sizes and Core Web Vitals`.

---

### Task 6: WordPress plugin 1.5.0 — site fixes

**Files:**
- Modify: `agent/wordpress/sitewright-agent.php` (version `1.5.0`), `tests/e2e/wordpress.php`, `tests/docker/wordpress-e2e.sh`

**Interfaces:**
- Produces: consent type `site_fixes` (label "Site fixes", description spelling out each change, default off). Routes (signed, consent-gated, no-store like the others): `GET /sitewright/v1/site-fixes` → `{headers:{nosniff:bool,frame:bool,referrer:bool,hsts:bool}, upgrade_insecure:bool, social:bool, robots_sitemap:bool, search_visible:bool, seo_plugin:string}`; `POST /sitewright/v1/site-fixes` with a JSON body of any of those keys → sets the matching options (`sitewright_fix_*`, autoloaded) and returns the new state. `search_visible: true` sets WordPress option `blog_public` to `1`.
- Behaviours (only when the option is on): `send_headers` action sends `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, and (only if `hsts` AND the request is HTTPS) `Strict-Transport-Security: max-age=31536000`; `upgrade_insecure` adds `Content-Security-Policy: upgrade-insecure-requests`; `social` prints missing `og:title`, `og:description`, `og:image`, `twitter:card` in `wp_head` ONLY when no Rank Math/Yoast/AIOSEO/SEOPress is active (detected by constant or class); `robots_sitemap` appends `Sitemap: <wp-sitemap or active SEO plugin sitemap url>` through the `robots_txt` filter when absent.
- `/status` `features` list includes `site_fixes`.

- [ ] **Step 1: Failing e2e checks** in `tests/e2e/wordpress.php` (real WordPress in Docker): without consent `POST /site-fixes` is refused 403; with consent a POST enabling `nosniff` makes a front-page request carry the header; `upgrade_insecure` adds the CSP header; with no SEO plugin `social` prints `og:title` once; `robots_sitemap` adds exactly one `Sitemap:` line to `/robots.txt` and not a second on a repeat; POST `search_visible:true` flips `blog_public` to 1; an unsigned call is refused; version reports `1.5.0`.
- [ ] **Step 2: Run** `tests/docker/wordpress-e2e.sh` — Expected: FAIL.
- [ ] **Step 3: Implement** the consent entry, the two routes, the five behaviours, and the admin-screen text for the new consent.
- [ ] **Step 4: Run** the e2e — Expected: ALL PASSED.
- [ ] **Step 5: Commit** `feat(plugin): 1.5.0 site fixes (security headers, upgrade-insecure-requests, social fallback, robots sitemap line, search visibility)`.

---

### Task 7: AuditFix (Sitewright side) and the fix endpoint

**Files:**
- Create: `core/AuditFix.php`, `tests/cases/68_audit_fix.php`
- Modify: `core/SiteAuditController.php` (`fix`), `config/routes.php`, `core/SiteSync.php`/`core/SiteRemote.php` (use `call`/`get` wrappers; no new transport), `core/Remedies.php` (final action names)

**Interfaces:**
- Produces: `AuditFix::run(int $auditId, string $action, array $params, array $user): array{done:int,skipped:int,message:string}`. Actions: `redirect` (params `urls: list<string>` the source URLs from the issues; creates a rule per source to the final target from that issue, skipping any source that already has a rule, using the same validated insert as `RedirectionsController::add` so it appears in Redirections and is pushed by `SiteSync::markDirty`), `plugin_headers` (params `hsts: bool`), `plugin_upgrade_insecure`, `plugin_social`, `plugin_robots_sitemap`, `plugin_search_visibility`. Plugin actions POST to `/site-fixes` through the existing signed `SiteSync::call`, then re-GET to confirm the value took; the message says what changed or why it did not.
- Route: `POST /api/site-audits/{id}/fix` body `{action, params}`; role `editor`; rate-limited like other fetch routes; writes an audit-log entry (`audit_fix`, detail "site, action, count"). Refuses (409 with a plain sentence) when the site has no plugin secret, the plugin reports `site_fixes` not ticked (403 from the plugin is turned into "The site owner has not ticked 'Site fixes' in WordPress → Settings → Sitewright"), or `hsts` is requested without `params.confirm_hsts === true`.

- [ ] **Step 1: Failing tests:** `redirect` for two chain issues inserts two rules with the right targets and calls `markDirty`; pressing it twice inserts none the second time and reports `skipped=2`; a viewer is refused (403); a site without a plugin is refused 409; a plugin 403 is translated to the sentence above; `plugin_headers` without `confirm_hsts` never sends `hsts:true`; the audit log has an entry per success; no request body or secret appears in the response or the log.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement** `AuditFix` and the controller action and route.
- [ ] **Step 4: Run** the matrix — Expected: PASS.
- [ ] **Step 5: Commit** `feat: fix audit findings from Sitewright (redirect rules and plugin site fixes)`.

---

### Task 8: UI — steps, fix buttons, extra findings, single-page analysis

**Files:**
- Modify: `public/assets/js/app.js` (`renderSiteAuditReport` type rows, `renderSiteAuditIssues`, new `data-action="audit-fix"` handler, `renderSeoResults` extra findings), `public/assets/css/style.css`, `public/index.php` (help text), `tests/js/render.test.js`, `core/SeoAnalyzer.php`/`core/SeoAnalysis` controller (add `findings` = `AuditChecks::page(...)` mapped through `Remedies::for` to the single-page response)

**Interfaces:**
- Consumes: `remedy` objects from Task 2 (`steps`, `fix.{action,label,available,why_not,confirm}`), `POST /api/site-audits/{id}/fix` from Task 7.
- Behaviour: each problem-type row gets a `<details class="how-to"><summary>How to fix</summary><ol>` of steps (text only); if `fix` exists: an enabled button (label from `fix.label`) with `data-action="audit-fix"`, `data-audit`, `data-fix`, `data-codes`; when not available: muted `why_not` text. A `confirm:true` fix opens the existing confirm dialog with a plain warning before sending. After success the row shows the returned message and a note "Run the audit again to confirm."
- Single-page analysis shows a "More findings" list (same row style) for the new per-page codes.

- [ ] **Step 1: Failing JS tests** (`render.test.js`): a type row with 3 steps renders an `<ol>` with 3 `<li>`s and the text via `textContent` (a step containing `<script>` renders as text); a fix button is present and enabled when `fix.available`, absent with the `why_not` text when not; the shared inertness helper still passes (no inline handlers, no `<input>` beyond the allowed checkbox).
- [ ] **Step 2: Run** `node tests/js/render.test.js` — Expected: FAIL.
- [ ] **Step 3: Implement** the renderers, the click handler (calls the route, shows message, disables the button while sending), and the single-page findings.
- [ ] **Step 4: Run** JS tests, then the browser suite (`tests/e2e` Playwright, 26 tests must still pass) — Expected: PASS.
- [ ] **Step 5: Screenshot check** in a real browser: audit report with one fixable and one manual-only finding at desktop and phone width; no horizontal scroll.
- [ ] **Step 6: Commit** `feat: how-to steps and fix buttons in the audit report and single-page analysis`.

---

### Task 9: Docs, full verification, deploy

**Files:**
- Modify: `docs/ADMIN_GUIDE.md` (new checks and fix buttons), `docs/NETWORK_AND_PRIVACY.md` (sitemap files, image HEAD requests, PageSpeed during audits, the new plugin consent), `docs/SETTINGS_REFERENCE.md` (regenerated), `docs/HANDOFF.md`
- Scripts: `bin/build-plugin-zip.sh` (unchanged; run it)

- [ ] **Step 1:** Regenerate `docs/SETTINGS_REFERENCE.md`; update the other docs.
- [ ] **Step 2: Run everything:** PHP matrix 8.1/8.3/8.4, MariaDB 11.8, MySQL 8.4, `node tests/js/render.test.js`, browser suite, WordPress e2e, ACME e2e and mail-setup — Expected: all PASS. Report any failure verbatim.
- [ ] **Step 3: Deploy** with `sh $S/rsyncvm`; run migrations (none expected); confirm zero running jobs; restart workers as a separate command.
- [ ] **Step 4: Live check:** run an audit on one real site, read the new findings and the fix buttons, confirm nothing noisy (e.g. a Cloudflare site not told its headers are missing when the crawler saw them).
- [ ] **Step 5: Ask the owner** before building the release zip and publishing `plugin-v1.5.0` (outward-facing).
- [ ] **Step 6: Commit** `docs: SEO checks expansion` and push.

---

## Self-Review

1. **Spec coverage:** (1) indexing consistency → Task 1 + 4; (2) redirect chains/loops + mixed content → Task 4 + 3; (3) canonical → Task 3 (tag) + Task 4 (targets); (4) structured data quality → Task 3; (5) heading order + social tags → Task 3; (6) page weight/images + PageSpeed in audit → Task 3 (weight, dims, lazy) + Task 5 (sizes, PSI); (7) security headers + certificate → Task 5; (8) hreflang → Task 3 + 4; fix-or-instructions for every finding → Tasks 2, 6, 7, 8.
2. **Step scan:** each step names its file, signature or test assertions. Test fixtures are described, not transcribed.
3. **Type consistency:** `Remedies::for` context keys (`platform`, `seo_plugin`, `connected`, `features`, `role`) are the same in Tasks 2, 7, 8; fix action names (`redirect`, `plugin_headers`, `plugin_upgrade_insecure`, `plugin_social`, `plugin_robots_sitemap`, `plugin_search_visibility`) match between Tasks 3–7; the `$fetches[$url]` shape gains `hops` and `loop` in Task 4 and nothing else reads it differently.
4. **Review Focus:** each of the six lines has a test in the owning task (Tasks 1, 3, 4, 5, 7).
5. **Proportion:** the plan states decisions, signatures and assertions only; bodies are left to the implementer.
