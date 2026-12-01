# Discourse SEO tools through the admin API (release 1): design

Status: approved in conversation (owner: "build out the API part first, then the Ruby plugin"). The plugin is a later release (noindex by pattern, richer structured data, a 404 log, jobs inside the forum).

## Intent
Sitewright already connects to a self-hosted Discourse forum with an admin API key and only reads (version, plugins, themes, problems, stats). Discourse's admin API can do much more for SEO without installing anything on the forum. Same pattern as the Cloudflare panel: preview, apply only on a press, log the old value in the Audit Log, undo.

## What ships
1. **SEO settings**: a curated list of the forum's site settings that matter for search (title, descriptions, whether robots.txt allows indexing, login required, slug method, nofollow on user content, ...), shown only when the forum has them; edit one at a time, old value kept, undo.
2. **robots.txt**: view the forum's current robots.txt, edit it, reset to Discourse's own; refuses a file that blocks the whole site unless confirmed; old text kept, undo.
3. **Permalinks (redirects)**: list, add (old path to a topic, post, category, tag, user or an outside address), remove; each change kept and undoable.
4. **What members search for**: Discourse's search-terms, web-crawler and top-referred-topic reports for the last 30 days, kept in Sitewright (so opening the page asks the forum nothing) and refreshed on a timer the owner chooses (off, 6 hours, daily, 3 days, weekly).

## Decided
- API key: the existing connection. Reads work with any admin key; changes need a key that may write, and a refusal says so in words.
- Nothing is applied automatically. Every change by an administrator, logged with the previous value, undoable (a setting changed at the forum since is left alone on undo).
- Text from the forum is untrusted: cleaned and capped before it is stored or shown.
- Not in this release: bulk editing of topic/category titles, deleting content, user management, the Ruby plugin.
