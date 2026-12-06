# Sitewright user guide

Sitewright is an SEO toolkit you run yourself. You sign in, point it at websites, and it analyses them, crawls them, tracks 404s, manages redirects and keeps keyword data. This guide covers what each page does and what leaves your server when you use it. Server setup is in the [admin guide](ADMIN_GUIDE.md); every setting is listed in the [settings reference](SETTINGS_REFERENCE.md).

## Roles

| Role | Can |
|---|---|
| **Viewer** | Read pages and data. Cannot run analyses, change data, or see visitor IPs in the 404 log. |
| **Editor** | Everything a viewer can, plus run analyses, crawls and image checks, and add, change or delete data. |
| **Admin** | Everything an editor can, plus Sites, Users, Audit Log and Settings. |

## Signing in

1. Open the address you were given and enter your username and password.
2. If two-step verification is on for your account, a second box asks for a **6-digit code** from your authenticator app, or one of your **recovery codes** (each works once).
3. Tick **Keep me signed in on this device for 30 days** to stay signed in on that browser even after your normal session (30 minutes idle) ends. The 30 days restart each time you come back, up to a 180-day ceiling, after which you sign in again. If you use two-step verification you enter the code once, at that sign-in. Do not tick it on a shared computer. See and forget your remembered browsers under **My Account → Remembered devices**.
4. Too many wrong attempts lock the account for a while; wait and try again.
5. **Forgot your password?** on the sign-in page e-mails you a single-use link. The page gives the same answer for any address, so it never reveals who has an account.

If your administrator has required two-step verification for administrators, an admin without it can only reach **My Account** until it is set up.

## My Account

* **Change password** (at least 12 characters). Your other sessions are signed out.
* **Two-step verification**: enter your password, add the shown key to an authenticator app (choose "enter a setup key", time-based), type the 6-digit code, and **save the 8 recovery codes** shown once. Turning it off needs your password.

## Pages

### The site switcher
The left menu has six entries (Overview, Sites, Servers, Search & content, Alerts, Settings & admin); the pages inside an entry are the tabs under the page title, and every page keeps its own web address. The **Theme** menu in the top bar switches the colours (six themes, remembered in this browser). The **Site** menu in the top bar chooses which of your websites every page shows: *All sites*, or one. It is remembered in your browser. With *All sites* the dashboard starts with a table of every site: latest score, watched pages (and how many are down), search impressions and clicks over 28 days, and recent 404s. Click a site's name to switch to it. A site added without the WordPress plugin (see **Sites**) is analysed and monitored from here; it just has no 404 collection or redirect enforcement.

### Overview
The first screen lists what needs attention (worst first, each with an Open button), then your sites: the ones that need you first, the rest folded under "N sites are fine". The numbers, forums and galleries, and recent analyses are folded sections you open when you want them. The numbers are cards for your latest SEO score, tracked keywords, impressions and clicks over the configured window (default 30 days), and recent analyses. An admin can reorder or hide cards and change the window under Settings. Sample data, if any, is labelled.

### SEO Analysis
Enter a page address. Sitewright fetches the page **once** from the server and checks on-page basics: title and description length, headings, image alt text, links, speed of the fetch, HTTPS, mobile viewport tag, structured data and word count. The score is the sum of points for passed checks, capped at 100. It is a heuristic, not Lighthouse or Search Console. Admins see which ranges and weights are in force and can change them under Settings → SEO scoring.

### Watchlist
Pages that are re-checked on a schedule (every 6 hours up to weekly). Each check is a normal analysis, so the page builds a **score history** (a small trend line in the list, a table under *History*). You are alerted in Teams or e-mail when a page's score drops by the set number of points, it gains `noindex` or loses its title (**regression**), when it cannot be fetched several times in a row (**down**, sent once), and when it is back (**recovered**). The first check of a page never alerts. *Check now* runs one immediately; *Pause* stops the schedule. Press **Watch this page** on any analysis result to add it, or add an address at the top. If an administrator has turned on Core Web Vitals, a page can also be measured weekly (*Web Vitals: on*).

### Site Audit
Crawls a whole site politely (same site only, `robots.txt` respected, page and time limits from Settings → Monitoring), checks every page and lists what to fix, worst first: broken internal links, broken outside links (404/410 only), missing titles, descriptions and H1s, duplicates, thin pages, slow pages, pages nothing links to (found by also reading your sitemap list), `noindex` pages, missing mobile viewport tag, and more. Each problem type has advice and a *Show pages* button. Every audit is compared with the previous one of the same site: **new** and **fixed** counts, and an alert for new high-priority problems. One audit runs per site at a time, and an administrator can have every site audited automatically every N days. If the audit stops at its page or time limit it says so.
**Phone and address consistency:** the audit reads the phone numbers and addresses each page states in a machine-readable way (`tel:` links and the structured data many SEO plugins add; ordinary text is not guessed at). If you chose a phone and address in the site's Setup guide, any page that shows a different number, house number or postal code is listed (*Phone number differs from yours*, *Address differs from yours*). If you have not chosen yet, several different numbers across the site are reported once (*Several phone numbers across the site*) so you know to choose. A second line on purpose is fine: just ignore that row.

### Competitor Analysis
The same checks for another site, stored separately so it never affects your own score.

### Search Opportunities
Built from your Search Console data (connect it under **Settings, Connections, Google** and tell each connection which site it belongs to). It lists, with a rough estimate of the extra clicks each could bring over 28 days: **Low click-through** (page-one results people see but rarely click: rewrite the title and description), **Within reach of page one** (rank 8-20 and enough impressions to matter), **Pages competing** (several of your pages show for the same query) and **Losing clicks** (a keyword whose clicks fell by 40% or more against the previous 28 days). The click estimates use average click-through by position; use them to rank, not to promise.

### Analytics
Keyword impressions, clicks and positions. Data arrives from Google Search Console (an admin connects it on this page: sign in with Google, choose the property, data imports daily) and from anything added or imported through the API. Nothing is invented: with no data, the page says so.

### Content AI
Generates paragraphs, titles, meta descriptions, headings and conclusions. With a Gemini key configured it uses Google Gemini and **your keyword is sent to Google**; without a key it uses fixed templates and says so. Which tones and content types are offered is a setting. Generated text is labelled with its source (Gemini, template, or template fallback when the AI call failed).

### Local SEO
Business locations with address, phone, e-mail, website, coordinates and **opening hours**. Use **Edit** to change a location and **JSON-LD** to get the LocalBusiness markup for your site's `<head>`. If geocoding is enabled in Settings, a new location without coordinates has its address looked up at OpenStreetMap (the address leaves your server); otherwise enter coordinates yourself.

### Image SEO
Enter a page address; Sitewright finds its images, downloads up to the configured limit and reports alt text, size and dimensions. It runs in the background: the page shows "waiting for a worker" then the result.

### Sitemaps
Add URLs by hand, or **crawl** a site (same-origin, respects `robots.txt`, limited by pages and time; runs in the background) and download the XML sitemap.

### 404 Log
Lists 404s with hit counts. Entries come from you (add by path) and from connected sites (see Sites). Pick a site in the selector to see only its entries. Admins can set paths to ignore (for example `/wp-json/*`). Editors and admins see visitor referrers and addresses; viewers do not.

### Suggested redirects (404 Log)
Below the 404 list, each address is matched against the live pages of its site (the newest finished site audit, then the sitemap list) and up to three pages are suggested with a match strength: 100% means the same address apart from capital letters, a trailing slash or a file extension; 85% the same page name in another folder; lower values are similar names; 40% is only the closest section page. One click creates a permanent (301) rule. Addresses that already have a rule are left out. Run a site audit first for the best matches.

### Redirect Rules
Create, list and delete redirect rules (301, 302, 307, 308, 410, 451). For a **connected site**, rules are pushed to the site's plugin and enforced there. For anything else, export the rules as Apache, nginx or CSV. Choose the site in the selector to scope rules to it.

### Sites (admin)
Each site row shows **Setup guide** (and **Sync now** for plugin sites); the rest (connectors, new secret, Cloudflare, Clarity, Delete) sit under **More**. **Import sites** is a folded section below the list. On **Servers**, each hosting account, server card and Cloudflare section is folded under its name; an account that is not working opens by itself.
A site that only redirects to another one (for example a spare domain) can be marked **Mark as alias** under **More**. Sitewright then stops checking it (health, certificate, audits, Cloudflare, plugin, alerts) and only watches when its domain registration expires. **Not an alias** turns every check back on. Add every website you want to analyse and monitor. Untick *WordPress with the Sitewright plugin* for a site that does not use it. For a WordPress site, connect it with the plugin: Sitewright calls the site; the site never calls Sitewright, so Sitewright can stay private. Steps: download the plugin, install it, add the site here, copy the one-time secret into `wp-config.php` (`define('SITEWRIGHT_SECRET', '…');`), then press **Sync now**. The plugin records 404s (path and referrer only, no visitor addresses) and enforces your redirect rules even if Sitewright is offline. **New secret** replaces the secret if it was exposed.

#### Site audit: fix once, fixes many
At the top of an audit report, repeated link problems are listed once ("this link is on 87 pages") with what to do: change the link to its final address, or redirect a missing page to the closest live page with one click. Share buttons and add-to-cart links are not pages and are left out. A page that failed once while the crawl was busy is checked again before it is called broken.

#### Image SEO: editing alt text
After analysing a page with a site chosen in the header, each image has boxes for alt text and title. *Save* keeps them in Sitewright; *Apply to the site* sends them to WordPress if the site owner allowed it in the plugin (Settings, Sitewright, *Change image text*). Changes are listed under the results and each one can be undone. Lazy-loaded images (a blank placeholder in `src` and the real picture in `data-src`) are now found.

#### Checklist, certificates and the weekly summary
The top of each site's Setup guide is a **checklist**: site details read, choices made, HTTPS, search engines allowed in, a sitemap, the plugin up to date, certificate and domain checked, the home page watched, an audit run, Search Console connected and business details chosen. Each open step says what to do; where Sitewright can do it for you there is a button.
**Certificate and domain** shows when the HTTPS certificate and the domain registration run out. You are warned 30, 14, 7, 3 and 1 days before, and when one has expired, once per step. A certificate browsers would not trust (self-signed, incomplete, wrong name) is flagged. A site behind a CDN such as Cloudflare shows the CDN's certificate, which renews itself. If the site's registry does not publish dates, the row says so.
Once a week (Monday 08:00 in your time zone by default) one **weekly summary** goes out through your alert channels: per site the watched pages, the latest audit, missing pages seen, certificate and domain dates that are close, and updates waiting. Change or turn it off under Settings, Alerts.

#### Setup guide (per site)
Adding a site reads its public pages (home page, `robots.txt`, sitemap) and opens the **Setup guide**: what the site says about itself, listed so you decide what Sitewright uses. It works for every site, with or without the plugin. Per item you choose **Use this** (follows the site when it changes), **Type my own** (yours, never overwritten; if the site later says something different it is shown next to your text), **Skip**, or **Start over**. Items: home page title and description, language, what it is built with, sitemap address, business name, phone and address (from the site's structured data), plus two checks: HTTPS, and whether `robots.txt` shuts every search engine out (a site that does is flagged **Look at this**). Only items you use or type are used elsewhere:
* choosing a site in the header fills the address on the analysis, watch, image and sitemap forms (anything you typed is kept);
* **Fill empty fields from this site's details** on the Local SEO form copies the business name, phone and address;
* the Search Console property that matches the site's address is preselected;
* **Watch the home page** and **Run a first audit** are one click at the bottom of the guide.
For a WordPress site with plugin 1.1 or newer the guide has a second part, **Shared by the WordPress plugin**: the site owner decides in WordPress which extra details Sitewright may read (nothing is shared until they tick it). The site title, tagline, language and shop address, once approved, appear in the table above as items you can use, type over or skip.
Sitewright reads each site again every 7 days (Settings, Crawling and jobs, *Re-read site details every*; 0 turns it off) and on **Read the site again**. Whatever a site says is treated as untrusted text: markup is removed, lengths are capped, and a phone number or sitemap address that is the wrong shape is ignored.

**Piwigo gallery with the Sitewright plugin (administrators).** In the Piwigo panel of a site, *Sitewright plugin for Piwigo* shows whether the plugin is paired, its version, which of its three switches (`read`, `sitemap`, `seo_tags`) the gallery's administrator turned on, and counts of photos and albums. The switches are turned on inside Piwigo, never from here. When `sitemap` is on, the panel links to the image sitemap; add that address to Google Search Console. The audit's fix steps for missing sharing tags, a missing sitemap and a robots.txt without a Sitemap line name the plugin and the switch to turn on.

### Alerts (admin)
The top of the page, **Open now**, lists what needs attention at this moment (a disk 85% full or more, a certificate close to expiring, a backup over a week old, a stopped container, a missed daily scan), each with an Open button to the page that fixes it; the same problems are sent to your alert channels, at most once a day each, when the host problems event is on. Below it, see every alert Sitewright raised and what happened to it: *Sent*, *Held back* (with the reason: cooldown, hourly limit, event not enabled), *Batched*, *Daily digest* or *Paused*. **Pause alerts** for one site or everything for 1, 4 or 24 hours while you work on something; active pauses and the pause buttons sit at the top. The rules in effect (channels, limits, quiet hours, what is waiting) and the two presets are folded sections below them. The presets: **Calm** (only real problems arrive at once, the rest is batched or in one daily digest, and nights are quiet) and **Everything**. Every rule is under Settings → Alert controls.

### Users (admin)
Add people (with a password, or leave it empty to e-mail an invitation), change roles, disable or delete accounts, remove someone's two-step verification, or send a password-reset link. The last enabled administrator cannot be removed, and you cannot demote or disable yourself.

### Audit Log (admin)
Sign-ins and failures, MFA events, imports, deletions, account and settings changes, newest first. Passwords and keys are never recorded.

### Settings (admin)
One place to change how Sitewright behaves. Each setting shows where its current value comes from:

* **Built-in default**, **Config file**, **Saved here**, or **Locked by server** (an environment variable controls it; change it on the server).
* Unsaved changes collect in a bar at the bottom; **Review** shows old → new values, and changes with side effects (for example changing the Postal address clears its API key) need an explicit confirmation.
* **Reset** removes your saved value and says what the setting falls back to.
* Secrets are write-only: they show "Set" and can be replaced or removed, never read back.
* **Send test mail to me** checks that e-mail works.
* Search matches the name, the key and the environment variable. "Only changed from default" shows what you have customised.

## Exports and PDF reports
Reports and tables have **Download CSV** buttons (watchlist, history of one page, site audit issues and pages, search opportunities, all-sites overview, redirect suggestions; past analyses and keywords from their pages; 404 log and redirect rules as before). CSV files are UTF-8 (Excel shows accented text correctly) and text that could run as a spreadsheet formula is defused. **Print or save as PDF** opens your browser's print dialog on the report you are looking at (choose *Save as PDF* there); the menu and buttons are left out of the printout.

### Sort, filter, save views and export on every page
- **Tables:** click a column heading to sort (click again to reverse; empty cells always stay last; sizes, dates, percents and yes/no sort by their real value). The box above a table filters its rows, and **Export CSV** saves the rows shown.
- **Lists** (sites, alerts, hosting cards and similar): the same filter box, a sort by name, and **Export CSV** (name and details).
- **The 404 Log and Audit log** hold more rows than the page shows, so their search, sort and export ask the server and cover every row. **Show more** or **Load older entries** adds the next 100.
- **Image SEO (images without alt text) and the Piwigo photo and suggestion lists** also ask the server: the search box and sort above them cover every image or photo, not only the ones on screen, and the next and previous buttons follow the matches.
- **Saved views:** **Save this view** keeps the sort and filter choices on screen under a name, for you only, on any browser you sign in from. Choose it later from **Saved views**; **Delete view** removes it.
- **Whole-app exports (administrators):** Sites page, **Export all sites (CSV)** (host, Cloudflare, DNS records, jobs, mailboxes, alias, expiry dates); Hosting page, **Export hosting overview (CSV)**; Alerts, **Export open problems (CSV)**. Certificates has **Export certificate and domain expiry dates (CSV)** and a table of the same dates under **Certificate and domain expiry dates**.
- **Bulk actions** on the Sites page now also include Read Cloudflare again, Mark as alias, Not an alias, Tie to a hosting account and Untie. Each asks first and is written to the Audit log.
- **Site history:** **More, History** on a Sites row opens the Audit log searched for that site's name.

## Core Web Vitals
If an administrator has turned it on, **Measure Core Web Vitals** appears under an analysis result. Google PageSpeed Insights loads the page itself, so the address is sent to Google (only public addresses). You get a performance score, the lab measurements (Largest Contentful Paint, layout shift, total blocking time, First Contentful Paint, server response) rated Good / Needs work / Poor, and real-user data from Chrome when the page has enough visits. Google needs an API key in practice (see Settings → Integrations).

## Background jobs
Crawls, image checks, e-mail, alerts, site syncs and Search Console imports run in a worker, not while you wait. If a page says "waiting for a worker" for more than a minute, tell your administrator: the worker may be stopped.

## What leaves the server
Only these, and only when you use the feature: the websites you analyse or crawl; Google Gemini (your Content AI prompt, if a key is set); OpenStreetMap Nominatim (a location's address, if geocoding is on); your connected WordPress sites; your mail provider; Google (Search Console, once connected). Details: [network and privacy](NETWORK_AND_PRIVACY.md).

## Troubleshooting

| You see | What it means |
|---|---|
| "Invalid host" | You opened the app on an address the server does not allow. Use the address you were given. |
| "Too many attempts" | Wait for the time shown, then try again. |
| "You do not have permission" | Your role cannot do that; ask an administrator. |
| "Two-step verification is required" | Set it up under My Account. |
| A job stays "waiting for a worker" | The background worker is not running; tell your administrator. |
| Analysis says "URL resolves to a network address that is not allowed" | Sitewright refuses private and internal addresses on purpose. |
| Search Console says "revoked or expired" | Connect Google again on the Analytics page. |
