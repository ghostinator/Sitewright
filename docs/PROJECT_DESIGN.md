# PROJECT_DESIGN: Sitewright interface overhaul

## 1. Product context
- Product: Sitewright, a private portal for one owner's websites, servers, Cloudflare and SEO checks.
- Job to be done: show what needs attention first, then get out of the way.
- Success: a first screen that is short, a menu of 6 entries, details that open only on demand, and a theme the owner likes.
- Constraints: PHP, no composer, no external libraries or fonts (see NETWORK_AND_PRIVACY.md), one `style.css`, one vanilla `app.js`. Every existing URL and API keeps working. The site switcher stays.

## 2. Existing UI read
- Keep: the sidebar-plus-top-bar frame, the card vocabulary, the plain-language copy.
- Evolve: 23 flat links into 6; a dashboard that stacks everything into one that shows only problems and one row per site; long cards into folded sections.
- Remove: the SEO shortcut buttons on the dashboard, always-open how-to text, setup forms sitting beside daily tools.

## 3. Taste direction
- Identity: a calm operations console with one loud accent.
- Quiet: surfaces, borders, body text, status rows that are fine.
- Loud: the accent (active nav, primary button, a failing status) and nothing else.
- Avoid: glow, gradients, glass, decorative icons, a card around everything.
- Supporting references (used lightly): Linear for the restraint and the 1px low-contrast borders; Notion for the folded, text-first sections. Not copied: their colors, fonts or brand details.

## 4. Menu (6 entries)
1. **Overview**: needs-attention list, then one row per site.
2. **Sites**: list and import; per-site tabs for Robots, Sitemaps, 404 Log, Redirects, Local SEO, Image SEO.
3. **Servers**: tabs for Hosting, Cloudflare, Certificates.
4. **Search & content**: tabs for SEO Analysis, Competitor, Site Audit, Opportunities, Analytics, Traffic, Watchlist, Content AI.
5. **Alerts**.
6. **Settings & admin**: Settings (absorbs the setup forms moved out of other pages), Users, Audit Log, My Account.
Every page keeps its own address, so no redirects are needed; a tab is a link to that page. Admin-only entries stay hidden from non-admins.

## 5. Themes (a switcher, saved in this browser)
Every theme sets the same tokens: `--bg --surface --surface-2 --border --text --text-2 --muted --accent --accent-ink --accent-text --sidebar-bg --sidebar-text`.
| Theme | Mode | Accent | Notes |
|---|---|---|---|
| Volt (default) | dark | `#FF5A00` | near-black `#0E0F11` sidebar |
| Paper | light | `#FF5A00` fill, `#C23E00` as text | white surfaces |
| Slate | dark | `#3B82F6` | today's look, kept as an option |
| Mint | light | `#059669` | |
| Ink | dark | `#8B5CF6` | |
| Rose | light | `#E11D48` | |
- Text on an accent fill is `--accent-ink` (near-black on orange, white on the darker accents). Accent used as small text uses `--accent-text`, which meets 4.5:1 on that theme's surface.
- Status colors (green, amber, red) are the same in every theme, in a tuned shade per mode, and never the accent.
- The theme is set on `<html data-theme>` by a tiny inline script before the first paint, so there is no flash. The default is Volt until one is picked; the choice is kept in a `sw_theme` cookie (an allowlisted theme name) that the server prints into `<html data-theme>`, because the page allows no inline scripts.

## 6. Type, space, shape
- System UI stack only. 14px body, 13px labels, 20px page title; weight 500 and 600 only. Numbers use tabular figures.
- 4px spacing scale; rows 40px high; page gutter 24px (16px on a phone).
- Radius 8px on cards, 6px on controls; 1px borders; no shadows except on open menus.

## 7. Components
- **Nav:** 6 rows, active row has an accent bar and tint. Collapses to an icon-less drawer on a phone.
- **Tabs:** underline tabs inside a page; they scroll sideways on a phone.
- **Status row:** a dot, a short sentence, one action. Fine items collapse into "N sites are fine".
- **Folded section:** `<details>` with a one-line summary showing the state (for example "3 problems"); keyboard and screen-reader friendly with no JS.
- **Buttons:** one primary (accent) per view; the rest are quiet outlines.
- **Empty, loading and error states:** one line each, same place on every page.

## 8. Do and don't
- One accent per screen area. Never color a whole card with the accent.
- No new libraries. Keep `prefers-reduced-motion` honored; motion is limited to 120ms fades.
- Keyboard focus ring in the accent on every theme.

## 9. Delivery in releases (one per approval)
1. Tokens, the 6 themes and switcher, new sidebar and tabs frame, old URLs redirected.
2. Overview.
3. Sites hub with per-site tabs.
4. Servers, with server cards folded.
5. Settings absorbs the setup forms.
6. Search & content and Alerts tidy-up.
Each release: advisor review, desktop and phone screenshots, JS and PHP tests, then deploy.

## 10. Verification
- Contrast checked for every theme's text and accent pairs (script, 4.5:1 body and 3:1 large text and borders).
- Screenshots on desktop and phone for each theme on Overview, a Sites tab and Settings.
- Existing PHP and JS suites stay green; new tests cover the old-URL redirects and the nav for admin and non-admin users.
