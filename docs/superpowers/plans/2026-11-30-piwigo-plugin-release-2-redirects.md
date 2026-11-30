# Piwigo plugin release 2: redirects (plugin 1.1.0)

**Goal:** Sitewright's redirect rules (and the audit's redirect fix) work on a Piwigo gallery through the plugin, including galleries whose pages are `index.php?/category/x` (query-style), which the path-only rule shape cannot express.
**Spec:** docs/superpowers/specs/2026-11-30-piwigo-plugin-design.md (item 4, `redirects`). Release 3 (`media_write`, scheduled batches) is a separate plan.

## Decisions (mine, ledgered)
- A rule's source may carry a query ONLY in Piwigo's own form `/script.php?/segments` (regex `^/[^?#\s]*\?/[^?#\s]*$`), and only for a site paired with the Piwigo plugin. Target the same (path, or path plus that query form). Exact match on path+query (trailing slash on the path tolerated). Everything else stays path-only as today.
- Safety: the WordPress push drops any rule with a `?` (the WordPress plugin matches paths only and would redirect the whole script).
- Plugin refuses a target on another host (root-relative, or absolute on the gallery's own host), types 301/308/410 only, max 1000 rules, replaced wholesale per push (one signed call).
- Consent `redirects`, off after install. The plugin enforces locally at `init`, GET/HEAD only, never for admin/ws/plugin routes, one indexed lookup per request.
- Sitewright pushes from the worker when the rule set hash differs (`site_piwigo_plugin.rules_hash`, migration 039), same trigger as WordPress (markDirty also flags paired Piwigo plugins).

## Tasks
1. **Plugin: `Redirects` lib + table + route.** `include/Redirects.php` (`normalizeKey(uri)`, `clean(rules, host)`, `store`, `lookup`), table `sitewright_redirect` (key_hash CHAR(40) PK, source, target, type) in maintain, `redirects` consent in `Consents`, `POST /sitewright/v1/redirects` and a `redirects` count in `/status`. Tests: 70 (lib: cleaning drops foreign hosts, bad types, control characters, caps at 1000; key normalisation) and 70 (api: consent 403, bad signature, accepted count).
2. **Plugin: enforcement.** `init` hook in `main.inc.php` when consent on. Tests in the real-Piwigo e2e: a rule redirects `/index.php?/category/old` 301 to the new album, a HEAD works, a foreign-host rule is refused, consent off means no redirect, admin and `ws.php` are never touched, a fault in the lookup never breaks the page.
3. **Sitewright: rule shape.** `RedirectionsController::validated` accepts the Piwigo query form when the site has a plugin pairing (new arg), `AuditFix::sourcePath` and the target check accept it for such sites, `SiteSync::push` drops `?` rules. Tests in 69.
4. **Sitewright: push.** `PiwigoPlugin::handleJob` pushes rules when `features.redirects` is on and the hash changed (`rules_hash`, migration 039); `markDirty` flags paired plugins; panel shows "Redirects: n active" and the `redirects` switch badge; Remedies/docs mention it. Tests in 69.
5. **Release.** Bump plugin to 1.1.0, docs (ADMIN_GUIDE, NETWORK_AND_PRIVACY, HANDOFF), full suites, e2e, deploy, release `piwigo-plugin-v1.1.0`, update the download link.
