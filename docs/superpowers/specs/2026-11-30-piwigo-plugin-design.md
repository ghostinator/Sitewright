# Sitewright plugin for Piwigo: design

Date 2026-11-30. Status: draft for the owner's approval. Discourse is a separate project, brainstormed after this one (the forum is self-hosted, so a Discourse plugin is possible).

## Intent and why
Sitewright reaches a Piwigo gallery today only through Piwigo's web service with an administrator API key (`core/Piwigo.php`, `PiwigoSuggest.php`): version, counts, plugin list, a read-only photo worklist, and title suggestions written back with `pwg.images.setInfo`. The owner wants Sitewright to do more with Piwigo sites for SEO and for its other tools, in three ways the API cannot: **change what the public pages say**, **read data the API hides**, and **run work on a schedule**. A plugin installed in Piwigo does these, the same way the WordPress plugin (`agent/wordpress/sitewright-agent.php`) does for WordPress.

## Goals
- Piwigo plugin `sitewright` (PHP), released as a zip on GitHub (`piwigo-plugin-vX.Y.Z`), installable from Piwigo's admin, with a version Sitewright reads.
- Same trust model as the WordPress plugin: HMAC-SHA256 signed requests (`METHOD \n route \n t \n nonce \n sha256(body)`, time window, each signature usable once), a shared secret, and one **consent per capability, all off by default**, set by the gallery's administrator in the plugin's own admin page. Sitewright reads the consent map from the plugin's status call and only offers what is consented.
- Capabilities (each its own consent):
  1. `read`: 404 log (urls, counts, referrers, last seen), page-head data per photo/album as the public page prints it (title, description, canonical, og, JSON-LD present or missing), image and album counts per language of the gallery that the API does not give.
  2. `seo_tags`: print meta description, Open Graph and Twitter tags, canonical, and `ImageObject` / `CollectionPage` JSON-LD on public photo and album pages, built from the photo's or album's own title, comment and thumbnail; never overrides a tag another plugin already printed.
  3. `sitemap`: an image-aware XML sitemap (photos with `<image:image>`, albums) at a stable address, and a `Sitemap:` line served in robots.txt when Piwigo serves one (otherwise Sitewright reports "add this line").
  4. `redirects`: rules pushed by Sitewright (301/308 only, same site only), applied by the plugin before Piwigo answers 404; the redirect fix button from the audit works on Piwigo sites too.
  5. `media_write`: change a photo's title, description (comment) and alt text in bulk, from the Azure suggestions already built, through the plugin so a batch is one signed call and one undo record.
- **Scheduled work** has no scheduler inside Piwigo, so Sitewright's worker is the scheduler: it calls the plugin's batch endpoints on the existing job queue (`scheduleDue`, as `Piwigo::scheduleDue` does today). The plugin does bounded work per call (a page size, a time limit) and reports what remains. Jobs: scan the 404 log, refresh page-head data, apply the next batch of approved text.
- The plain connector keeps working when the plugin is not installed or a capability is not consented. A site with an older plugin gets the existing "update the plugin" (409) path.
- New audit findings for Piwigo sites use the existing audit catalog and how-to steps (`Remedies`), with a fix button where the plugin can do it.

## Non-goals
- No Piwigo core patching, no theme edits, no changes to Piwigo's own tables beyond the plugin's own (404 log, redirect rules, undo records, config).
- No automatic changes with consent off, no writing text nobody approved. Suggestions stay suggestions until a person approves a batch.
- Not a general Piwigo management tool (users, permissions, uploads, themes).

## Anti-goals (a failure even if it works)
- Printing duplicate or conflicting tags next to another SEO plugin.
- A shared secret or API key anywhere but encrypted storage; keys never in logs or URLs.
- A signed request that can be replayed, or a redirect rule that can send visitors to another site.

## Constraints
- Piwigo 16 in use (not the only one: the plugin declares a minimum Piwigo version and fails clearly below it). Plugin PHP must run on the PHP versions Piwigo 16 supports.
- Reuse, do not rebuild: Sitewright's signing client (`SiteRemote`, `AuditFix`, `MediaWriteback`), the consent and `sites.features` pattern from migration 036, `Piwigo::scheduleDue`/`queueUnlessOpen`, `PiwigoSuggest`, `Remedies`, the audit catalog, `bin/build-plugin-zip.sh` (extend or add a sibling script).
- Every new setting is in the registry (`core/Settings.php`) with a default (a test enforces it). Migrations numbered after 036; deploy order stays migration first, then code, then plugin release.
- Tests: Sitewright side against fakes as before, plus the plugin's own PHP tested without Piwigo through a thin shim for the few Piwigo functions it calls, and one real-Piwigo run in Docker (the repo already has a Docker WordPress end-to-end; add a Piwigo one).

## Approaches considered
- **A. Read and report only.** Safest; changes nothing on the site, so it misses the owner's reason (change pages, run work).
- **B. A plus changes to the public pages.** The WordPress parallel; no work running on the site.
- **C. B plus scheduled work (chosen by the owner).** Biggest; delivered in releases so each one is usable on its own.
- Endpoint: own signed PHP endpoint inside the plugin directory, not Piwigo's `ws.php`. `ws.php` authenticates by Piwigo session or API key, which is exactly what the plugin must not depend on, and it ties every call to an administrator account. (My call; the builder confirms it against Piwigo 16's plugin loading rules.)
- Scheduling: Sitewright drives it, not Piwigo. Piwigo has no cron; a visitor-triggered pseudo-cron would run work on public requests. (My call.)

## Delivery in releases (owner decided: nothing ships before `seo_tags` and `sitemap` exist)
1. **First release, the first thing installed:** plugin skeleton + signing + consent page + `/status` + `read` (404 log, head data) + `seo_tags` + `sitemap`, with the Sitewright side (status, 409 path, report rows, audit findings and fix buttons that depend on them).
2. `redirects` (reuses the WordPress redirect rule shape and the 50-per-press fix).
3. `media_write` and the scheduled batches (404 scan, head-data refresh, approved text batches, undo).

## Rollout (owner decided: there is no test gallery; the first install is the owner's main Piwigo site)
- The real-Piwigo Docker run is therefore the only place a plugin bug can show before the main site, so it must pass first, and it covers Piwigo 16 with another SEO plugin installed (no duplicate tags).
- Every consent is off after install; nothing on the public pages changes until the administrator turns one on. Turn on `read` first and look at what Sitewright reports, then `sitemap`, then `seo_tags`, one at a time.
- Deactivating the plugin must restore the site exactly (no leftover tags, sitemap or rules); the plugin's own admin page shows what each consent is printing right now.
- A fatal error in the plugin must not take the public gallery down: every hook is wrapped so a failure is logged and skipped.

## Left to the builder
Exact Piwigo hooks and file layout; plugin admin page design; DB schema of the plugin's tables; page sizes and time limits per call; how consent changes in Piwigo reach Sitewright (read on the next status call is enough); the Docker Piwigo fixture; names of the new audit codes.
