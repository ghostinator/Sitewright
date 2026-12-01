# Cloudflare console: DMARC, DNS, rules and cache, SSL and security, with a settings reviewer (design, draft for the owner's approval)

Status: APPROVED by the owner on 2026-12-01 (answers in "Decided by the owner"). Nothing here is built yet. The hosting-access work (SFTP, SSH, cPanel, certificates) is item 5 of the owner's list and gets its own design after this one ships.

## Intent
Sitewright already reads and fixes a few things at Cloudflare (traffic, DNS validation records, fixes from the audit, the robots.txt warning). The owner has now given the Cloudflare token almost every permission and wants Sitewright to become the one place for everything website-related: see every Cloudflare setting for a site, change what is needed, and have Sitewright review all of it, with the site's own data, for conflicts and settings that are not optimal. DMARC (email authentication) is part of it.

## Decided by the owner
- Build the Cloudflare features **per site, inside the existing page where each belongs, and also a new central Cloudflare section** that shows all of a site's settings in one place.
- View first, edit where it makes sense. Offer to make a change or fix, never just describe how (standing rule).
- DMARC: show Cloudflare's DMARC report data for domains where DMARC Management is on. Where it is off, do **not** pitch it, unless the domain has no DMARC record at all.
- Once the Cloudflare data is imported, Sitewright **reviews it by itself**, alone and together with the site's other data, for conflicts, problems and non-optimal choices.
- Order: Cloudflare first, then the hosting-access design (item 5).
- Snapshot refresh default 6 hours, **plus a manual "Refresh now" button** on the central Cloudflare page and on each per-area panel.
- The console may edit **settings** Sitewright did not create, as long as the old value is logged (rules written by others are still never edited).
- Reviewer alerts: **shown in the app and in the weekly summary by default; e-mail is an option in Settings** (off by default).
- Hold that still stands: no HSTS and no other live Cloudflare change without an explicit press by the owner; nothing is applied by Sitewright on its own.

## Not in scope
- Rebuilding Cloudflare's dashboard: no free-form WAF expression editor, no Zaraz tool builder, no Workers or Snippets code editor, no Zero Trust. Sitewright shows these and links to Cloudflare for the heavy editing.
- Payments or pay-per-crawl money settings (the token's `payments_gateway` items are not used).
- Anything from the owner's token list that Cloudflare's API does not expose to us (see "What the token's permissions map to").

## Other robots.txt and llms.txt controls at Cloudflare (answer to the owner's question)
Known and buildable now or soon:
1. **Managed robots.txt** (done) and **AI bot blocking** (done).
2. **Purge Cloudflare's cached copy** of `/robots.txt`, `/llms.txt` and the sitemap after Sitewright applies a new file, so crawlers see the change at once (permission: Cache Purge, already granted). Cheap, high value: build in phase 1.
3. **Rules that touch those files:** a WAF, bot or rate rule that blocks or challenges `/robots.txt`, `/llms.txt` or the sitemap; a Transform, Redirect or Origin rule that rewrites them; a cache rule with a long TTL on them; a Snippet or Worker route that serves them. The reviewer flags these (below).
4. **AI Crawl Control:** per-crawler allow or block, and its robots.txt compliance report. To be confirmed in discovery, then shown and editable.
5. **Content signals** (the search, AI input and AI training answers Cloudflare writes into its managed block). Shown now; whether they can be edited by API is to be confirmed in discovery.
6. **llms.txt:** Cloudflare has no setting for it that we know of. It is a file the site serves, so it is built through the plugins (the same path as robots.txt), and Cloudflare's part is the cache purge and the reviewer checks above. A Cloudflare Snippet could serve one for a site with no plugin; that is an option for later, not part of this design.

## Approaches
- **A. Only a central Cloudflare page.** Simple, but the owner works from pages like Redirect Rules and Site Audit, and the advice would sit apart from them.
- **B. Only per-area placement.** Matches how Sitewright is organised, but nothing shows a site's whole Cloudflare setup, and the reviewer has no home.
- **C. Both, over one shared data layer (chosen, as the owner asked).** One snapshot of each site's Cloudflare state feeds the central page, the per-area panels and the reviewer, so they never disagree and Cloudflare is called once.

## Architecture
- **Snapshot store.** A table `cloudflare_snapshot` (site, zone, area, JSON, fetched_at, content hash), one row per site and area, refreshed on a timer the owner can change (Settings, Integrations, *Refresh Cloudflare data every*, default 6 hours) and on *Refresh now*. Cloudflare allows 1,200 calls per 5 minutes per token, so refresh runs as a background job, one site at a time, with backoff. Pages read the snapshot, never Cloudflare directly, so they load fast and show *as of* times. Nothing in a snapshot is a secret; DMARC data is covered below.
- **Reading and writing.** The existing `CloudflareEdit` stays the only class that talks to Cloudflare with the token for changes. Each area gets its own small class (`CfDns`, `CfRules`, `CfSecurity`, `CfDmarc`) that fetches its area into the snapshot and, later, makes its changes through `CloudflareEdit`. Reads for traffic and DNS validation keep their read-only tokens.
- **Edits keep the existing safety model** (`CloudflareFixes`): shown first with the exact setting and old value, applied only by an administrator's press, logged in the audit log with the previous value, undoable, and refused when Cloudflare changed it since. Sitewright edits **only rules whose description starts with "Sitewright: "** (it created them). Settings can be changed from the console; rules written by others are shown and linked to Cloudflare, not edited. Dangerous changes need a typed confirmation: deleting a DNS record, changing SSL mode, any block action, and anything on the owner's hold list (HSTS).
- **The reviewer.** `CloudflareReview` reads a site's snapshots plus Sitewright's own data (site profile, audit results, robots.txt state, plugin consents, certificate checks, redirects) and returns findings with severity, a plain reason, and, when a fix exists, a button that uses the edit path above. It runs after every refresh and shows on the central page, on the matching per-area panel, on the site's setup guide and in alerts for high severity. It is deterministic rules, not a model, so every finding can be explained and tested.

## Where each area appears
| Area | Existing page that gets it | Also on the central Cloudflare page |
|---|---|---|
| robots.txt, AI Crawl Control, managed robots.txt, bot and AI blocking, purge | Robots.txt (extended) | AI and crawlers |
| DNS records, DNSSEC, CAA | Sites (the site's panel), with the DNS validation already there | DNS |
| Redirects (single and bulk), page rules, cache rules, transform, config and origin rules, custom error rules, snippets (listed) | Redirect Rules (Cloudflare rules shown next to the plugin's and Sitewright's own) and Site Audit (caching findings) | Rules and cache |
| SSL/TLS mode, certificates, min TLS, HSTS (on hold), Always HTTPS, WAF, firewall, DDoS, bot fight, rate limits, security headers, client-side security, health checks | Site Audit findings (already fixable) and Sites panel | SSL and security |
| DMARC reports and email DNS (SPF, DKIM, DMARC) | Sites panel (a small Email block) | Email |
| Reviewer findings | The page the finding is about | Top of the page, all areas |

The central page is one new menu entry, **Cloudflare**, with a site chooser like the other pages, the areas above as sections, a last-refreshed time and a *Refresh now* button. A user who opens a per-area page never has to visit it.

## DMARC and email
- **Source:** Cloudflare's DMARC Management (permission *Dmarc Management*, read and edit). For a domain where it is **on**, Sitewright shows the report data: who sends mail as the domain, pass and fail rates for SPF, DKIM and DMARC alignment, volume over time, unknown or failing senders, and the current policy (none, quarantine or reject). Report data can include sender addresses of third parties, so it is stored only in the database, kept for a number of days the owner sets (Settings, default 90), never written to the repository or logs, and listed in `docs/NETWORK_AND_PRIVACY.md`.
- **When it is off:** Sitewright checks the domain's `_dmarc` TXT record once (it reads DNS already). If a record exists, it says nothing about DMARC Management. If **no record exists at all**, it shows one finding, "This domain has no DMARC record, so anyone can send mail as it", with a button that turns on DMARC Management for the zone (or, if that is not allowed by the API, adds a `p=none` record with a reporting address), logged and undoable. It never pitches again for a domain that already has a record.
- **Reviewer rules for email:** MX without SPF, more than one SPF record, SPF over the ten-lookup limit, DMARC `p=none` for a long time with clean reports (suggest moving to quarantine), failing legitimate senders, missing `rua`, mail subdomains without their own record, a domain that sends no mail but has no "null" SPF and `p=reject`.

## What the token's permissions map to
| Permission group (owner's list) | Used for | Phase |
|---|---|---|
| Zone, Zone Settings, Zone Versioning | Zone details and every simple setting on the SSL and security section | 1, 4 |
| DNS, DNS Settings | DNS records, DNSSEC, zone-wide DNS settings | 1, 4 |
| Dmarc Management | DMARC reports and enabling it | 3 |
| Cache Rules, Cache Purge, Page Rules, Single Redirect, Transform Rules, Config Rules, Origin Rules, Custom Error Rules, Custom Pages, Managed Headers, Response Compression, Snippets | Rules and cache section; purge after robots.txt, llms.txt and sitemap changes | 1, 4 |
| SSL and Certificates | Mode, edge certificates, minimum TLS (HSTS stays on hold) | 4 |
| Zone WAF, Firewall Services, HTTP DDoS Managed Ruleset, Bot Management, AI Crawl Control, AI Security for Apps, API Gateway, Fraud Detection, Client-side security, Zone Security Center Insights, Health Checks | Security section and the reviewer; the Security Center insights list is shown as Cloudflare's own findings | 1, 4 |
| Analytics, Logs, Zone Observability | Already used for traffic; later, error rates in the reviewer | later |
| Zaraz | Listed read-only (so the reviewer can see a tracker duplicated by a site tag); publishing stays in Cloudflare | 1 |
| Sanitize, Precursor, Bot Management Feedback, Zone Security Insights Partner Assets, `payments_gateway` | Not used until we know what they expose; discovery decides | 0 |

Several of these groups are new and their exact API paths are not documented in anything we have checked, so **no endpoint is assumed**.

## Phases
0. **Discovery (read only, no repository change).** Run read-only requests against the owner's own zones with the new token, record which endpoints answer, their shapes and which plan each needs, and keep the notes in the working scratch area, not in git (they describe the owner's zones). Outcome: a short list of what is really available. Anything unavailable is dropped from the table above.
1. **Snapshot and the central page, read only.** Snapshot table, refresh job and timer setting, the Cloudflare menu entry, per-area read panels in their pages, and the cache purge after a robots.txt apply. No new edits.
2. **The reviewer.** Rules over the snapshot and the site's own data, findings on every page above, high severity into alerts. Fix buttons only for fixes that already exist.
3. **DMARC.** Reports view, the "no record at all" finding and its fix.
4. **Edits, one area per release:** DNS, then redirects, rules and cache, then SSL and security, then AI and crawlers. Each follows the existing apply, log and undo path, adds its tests and gets its owner approval before the next starts.
5. **Hosting access** (SFTP, SSH, cPanel API tokens, certificates): separate design afterwards.

## Reviewer: what it checks (first set, each with a test)
- **Conflicts:** a Cloudflare redirect and a plugin redirect for the same path; a page rule and a redirect rule that disagree; the managed robots.txt and the site's robots.txt contradicting each other (blocked at Cloudflare but allowed in the file, or the reverse); a custom rule that blocks or challenges `/robots.txt`, `/llms.txt`, the sitemap, or the verified search bots; a rule that blocks Sitewright's own addresses; Always HTTPS together with an origin redirect that loops (Flexible SSL mode with an https redirect at the site); Always HTTPS on while the site has mixed content.
- **Risky:** SSL mode Off or Flexible, an old minimum TLS, HSTS without https everywhere, DNS records pointing at unproxied origin addresses that expose the site behind a proxied name, dangling CNAMEs, a wildcard record that hides mistakes, DNSSEC half-set.
- **Not optimal:** caching HTML for logged-in users, no cache rule for static files, Brotli, HTTP/3 or Early Hints off, a browser cache TTL shorter than the site's own headers, Rocket Loader or minify on a site where the audit saw script errors, a Zaraz tool and an on-page tag both sending the same analytics.
- **Email:** the rules under DMARC above.
- **Against the audit:** an audit finding that Cloudflare could fix (headers, redirects, caching) shown with the Cloudflare change that fixes it.
Each rule carries severity, the one-sentence why, the evidence, and a button when Sitewright can fix it.

## Risks and safeguards
- The token can now change almost anything on every zone in every account. All writes stay administrator-only, previewed, logged with the old value, undoable and rate limited; there is no bulk "apply to all zones" except the existing own-addresses rule, and nothing runs without a person pressing a button.
- Cloudflare's rate limit and plan differences: snapshots are spread out, plan-limited areas show "not available on this plan", not an error.
- Report data and zone details are sensitive: stored locally, retention setting, not in the repository, not in logs, deleted with the site.
- A wrong "fix" at Cloudflare can take a site down. Each edit shows the effect first, and rules that could lock out visitors (blocks, redirects site-wide, SSL mode) need the typed confirmation.

## Settings the owner can change
Refresh interval, DMARC report retention in days, which reviewer rules are on (each can be silenced per site with a reason), minimum severity that sends an alert, and the existing Cloudflare settings (own addresses, HSTS, minimum TLS, login paths).

## Phase 0 results (2026-12-01, read only, one zone on the free plan; no zone data recorded here)
Answered with the owner's token (all paths below start with `/zones/{id}` unless noted):
- **Work and shape known:** `dns_records`, `dnssec`, `dns_settings`, `settings` (56 settings, each `id, value, modified_on, editable`), `rulesets` (list), `rulesets/phases/{phase}/entrypoint` for `http_request_dynamic_redirect`, `http_request_cache_settings` and `http_request_firewall_custom` (the other phases answer 404 on a zone that has no ruleset in them: treat 404 as "none"), `pagerules`, `healthchecks`, `bot_management`, `ssl/universal/settings`, `ssl/certificate_packs`, `ssl/verification`, `custom_pages`, `managed_headers`, `settings/zaraz/config`, `page_shield`, `logpush/jobs`, `email/routing`, `snippets`, `cache/tiered_cache_smart_topology_enable`, `ai-audit/robots` (Cloudflare's parsed view of the live robots.txt: user agents and sitemaps).
- **DMARC:** `GET/PATCH /zones/{id}/email/auth/dmarc-reports` gives status, `enabled`, `rua_prefix` and the DNS `records`; `status` can be `missing-dmarc-rua`, `missing-dmarc-report`, `multiple-dmarc-reports` or `cname-on-dmarc-record`. **The aggregated report data (who sends, pass and fail rates) is not in the API we found**; the console shows status and records and links to Cloudflare for the report charts unless a later check finds a data endpoint. This changes "DMARC reports view" in the design to "DMARC status, records and what is wrong with them".
- **Bot and AI settings** live in `bot_management`: `ai_bots_protection`, `content_bots_protection`, `crawler_protection`, `ai_training`, `ai_search`, `ai_user`, `ai_agents` (per agent), `is_robots_txt_managed`, `cf_robots_variant`, `fight_mode`, `enable_js`. These are the controls behind AI Crawl Control and the content signals; there is no separate AI Crawl Control endpoint.
- **Not available or different:** `rate_limits` (410, rate limits are rulesets in `http_ratelimit`), `firewall/access_rules` (error), `api_gateway` and `load_balancers` (403: missing permission group or plan), `security-center/insights` (needs `per_page` as a multiple of 5, otherwise to retry), `zone_versioning` (no such setting), no AI Crawl Control, content signals or DMARC report-data endpoints under the paths we tried, `snippets` answers empty.
- **Consequence for the plan:** read each area through the paths above, treat 404 on a phase entrypoint as "no rules", show "not available on this plan or token" for 403, and keep `bot_management` the single source for the robots and AI controls.
