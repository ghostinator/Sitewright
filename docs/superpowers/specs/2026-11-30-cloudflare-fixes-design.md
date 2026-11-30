# Cloudflare fixes from the site audit: design (draft for the owner's approval)

## Intent
A site audit finding on a site that sits behind Cloudflare can often be fixed at Cloudflare. Sitewright already knows which sites are on Cloudflare (traffic source links, DNS accounts) and what platform each site runs (site profile). Offer the matching Cloudflare change as a button on the finding, the way WordPress fixes work today: preview, apply, logged, undoable.

## Decided by the owner
- Reads keep using the existing read-only tokens (traffic: Zone Read + Analytics Read; DNS: DNS Edit). Changes use a NEW, separate "Cloudflare changes" token: Zone: Zone Settings Edit, Zone WAF Edit, Cache Rules Edit (Config Rules Edit if used), Zone: Zone Read. (This turn: the read tokens get 403 on rulesets; the owner's example rules on livelaughpueblo.co, themissingcanvasschool.com and themissingcanvas.foundation cannot be read until the write token exists.)
- Security: every change is previewed (exact expression/setting, the zone, what it does), applied only by an editor/admin pressing the button, written to the Audit Log with the previous value, and undoable with one click. Challenge, never block. Nothing is applied automatically.
- Scope: both the security rules and the settings/cache changes ship in the first version (redirects to Cloudflare as Bulk Redirects later).
- The owner's example (WordPress): `(http.request.uri.path contains "/wp-login.php") or (http.request.uri.path contains "/xmlrpc.php") or (http.request.uri.path contains "/wp-admin/" and not (http.request.uri.path contains "/wp-admin/admin-ajax.php"))`, action Managed Challenge. livelaughpueblo.co also has carve-outs for API users: the carve-outs are copied from that zone's real rule, not guessed.

## Fixes offered (each tied to a finding)
| Finding | Cloudflare change |
|---|---|
| (new) admin/login exposed | Custom rule, Managed Challenge, expression per platform: WordPress (above), Piwigo (`/admin.php`, `/identification.php`), Discourse (`/admin`, `/session` carve-outs for API keys) |
| hsts_missing | Zone setting `security_header` (HSTS), only when the site works on https |
| http not redirected / mixed content | `always_use_https`, `automatic_https_rewrites` |
| slow pages / large assets | `brotli`, `early_hints`, `http3`; Cache Rule: cache static extensions with an edge TTL; `browser_cache_ttl` |
| old TLS | `min_tls_version` 1.2 |

## Safety rules
- One change = one rule or setting with a stable description prefix `Sitewright: …`, so Sitewright only ever edits or removes what it created.
- Before applying: read the zone's current value/ruleset; store it as the undo record. Refuse when the zone already has an equivalent rule (idempotent) or a rule with our prefix that was edited by hand.
- A rule never covers the whole site, never blocks, and never matches paths listed as API paths on the site (the owner's carve-outs).
- The token never reaches the browser or the logs; Cloudflare errors are shown as sentences.

## Approaches
A. Settings only (smallest). B. Settings + rules (chosen: the owner said "why not both"). C. Full ruleset editor (too big; Cloudflare's dashboard already does this).

## Open until the write token exists
Real zone rulesets to copy the carve-outs from; the exact permission group names Cloudflare shows (they rename them); which of the three zones also has cache rules.
