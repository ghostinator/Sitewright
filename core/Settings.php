<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * The single source of truth for settings that can be changed from the Settings page.
 *
 * Precedence: environment variable > saved setting (table `settings`) > config file > built-in default.
 * Defaults are NEVER repeated here: they are read from Config::defaults() by key path. Keys that cannot be edited from the UI
 * (they weaken the request guard, are needed to boot, or must be set on the server) are listed in readonlyKeys().
 * Secrets are stored encrypted (Crypto, context "setting:<key>") and are never returned by effective().
 */
final class Settings
{
    /** @var array<string,array>|null */
    private static ?array $registry = null;

    public const GROUPS = [
        'mail' => ['Mail & alerts', 'How Sitewright sends e-mail and who it alerts.'],
        'alerts' => ['Alert controls', 'How many alerts and e-mails you get: which events, where they go, how often, when to stay quiet, and one daily summary.'],
        'security' => ['Security', 'Sign-in limits, session lengths and rate limits.'],
        'integrations' => ['Integrations', 'Gemini, Google, geocoding and what the server may fetch.'],
        'crawl' => ['Crawling & jobs', 'How much a crawl or image batch may do, and how often sites sync.'],
        'data' => ['Data & logging', 'How long records are kept and how much is logged.'],
        'certificates' => ['Certificates', 'Certificates from Let\'s Encrypt: test or real, the contact address, and when to renew.'],
        'content' => ['Content AI', 'Which tones and content types are offered, and how the model is asked to write.'],
        'site' => ['Images, sitemaps & redirects', 'Defaults for new sitemap rows, redirect rules and the image size check, and which 404 paths to ignore.'],
        'dashboard' => ['Dashboard & analytics', 'The date window and the cards shown on the dashboard.'],
        'accounts' => ['Users & alerts', 'Defaults for new accounts and which events send an alert.'],
        'monitoring' => ['Monitoring', 'How often watched pages are checked, and when a change or an outage becomes an alert.'],
        'seo' => ['SEO scoring', 'What counts as a good title, description, speed and content, and how many points each check is worth. The score is the sum of the points, capped at 100.'],
    ];

    /** Keys shown read-only: file/environment only. */
    public static function readonlyKeys(): array
    {
        return ['db.host', 'db.port', 'db.name', 'db.user', 'db.pass', 'db.prefix', 'app_key', 'base_url', 'allowed_hosts', 'trusted_proxies', 'debug', 'hsts',
            'fetch.allow_ports', 'fetch.dev_allow_cidrs', 'gemini.endpoint', 'session.secure', 'session.name', 'limits.body_bytes', 'log.file', 'acme.directory'];
    }

    /** @return array<string,array> key => definition */
    public static function registry(): array
    {
        if (self::$registry !== null) { return self::$registry; }
        $r = [];
        $add = static function (string $key, string $group, string $label, string $help, string $type, array $o = []) use (&$r): void {
            $r[$key] = $o + ['group' => $group, 'label' => $label, 'help' => $help, 'type' => $type, 'default' => self::defaultOf($key),
                'min' => null, 'max' => null, 'enum' => null, 'pattern' => null, 'unit' => '', 'secret' => $type === 'secret', 'env' => null, 'apply' => 'live', 'danger' => false, 'danger_effects' => [], 'show_when' => null];
        };
        // ---- Mail & alerts
        $add('mail.driver', 'mail', 'Mail method', 'Postal HTTP API, or a generic SMTP server.', 'enum', ['enum' => ['smtp', 'postal'], 'env' => 'SW_MAIL_DRIVER']);
        $add('mail.postal_url', 'mail', 'Postal address', 'The https address of your Postal server. Changing it clears the stored API key.', 'url', ['env' => 'SW_MAIL_POSTAL_URL', 'danger' => true, 'danger_effects' => ['Clears the stored Postal API key; enter it again.'], 'show_when' => ['mail.driver', 'postal']]);
        $add('mail.postal_key', 'mail', 'Postal API key', 'The server API key from Postal (Credentials, type API).', 'secret', ['env' => 'SW_MAIL_POSTAL_KEY', 'show_when' => ['mail.driver', 'postal']]);
        $add('mail.host', 'mail', 'SMTP server', 'Only used when the mail method is SMTP. Changing it clears the stored SMTP password.', 'string', ['pattern' => '/^[A-Za-z0-9.-]{0,253}$/D', 'env' => 'SW_MAIL_HOST', 'danger' => true, 'danger_effects' => ['Clears the stored SMTP password; enter it again.'], 'show_when' => ['mail.driver', 'smtp']]);
        $add('mail.port', 'mail', 'SMTP port', 'Usually 587 (STARTTLS) or 465 (TLS).', 'int', ['min' => 1, 'max' => 65535, 'env' => 'SW_MAIL_PORT', 'danger' => true, 'danger_effects' => ['Clears the stored SMTP password; enter it again.'], 'show_when' => ['mail.driver', 'smtp']]);
        $add('mail.encryption', 'mail', 'SMTP encryption', 'starttls, tls or none.', 'enum', ['enum' => ['starttls', 'tls', 'none'], 'env' => 'SW_MAIL_ENCRYPTION', 'danger' => true, 'danger_effects' => ['Clears the stored SMTP password; enter it again.'], 'show_when' => ['mail.driver', 'smtp']]);
        $add('mail.username', 'mail', 'SMTP username', 'Login for the SMTP server (blank if it needs none).', 'string', ['env' => 'SW_MAIL_USERNAME', 'show_when' => ['mail.driver', 'smtp']]);
        $add('mail.password', 'mail', 'SMTP password', 'Stored encrypted; never shown again.', 'secret', ['env' => 'SW_MAIL_PASSWORD', 'show_when' => ['mail.driver', 'smtp']]);
        $add('mail.verify_tls', 'mail', 'Check the mail server certificate', 'Leave on unless your SMTP server uses a certificate you cannot install.', 'bool', ['env' => 'SW_MAIL_VERIFY_TLS', 'show_when' => ['mail.driver', 'smtp']]);
        $add('mail.from', 'mail', 'From address', 'Must be on a domain verified in Postal / allowed by your SMTP server.', 'email', ['env' => 'SW_MAIL_FROM']);
        $add('mail.from_name', 'mail', 'From name', 'The sender name recipients see.', 'string', ['max' => 100, 'env' => 'SW_MAIL_FROM_NAME']);
        $add('mail.timeout', 'mail', 'Mail timeout', 'How long to wait for the mail server.', 'int', ['min' => 1, 'max' => 60, 'unit' => 'seconds']);
        $add('alerts.email_to', 'mail', 'Send alerts to', 'E-mail addresses that receive alerts (needs mail set up).', 'email_list', ['env' => 'SW_ALERT_EMAIL_TO']);
        $add('alerts.teams_webhook', 'mail', 'Teams webhook', 'Microsoft Teams Workflows webhook address (not tested yet).', 'secret', ['env' => 'SW_ALERT_TEAMS_WEBHOOK']);
        $add('alerts.telegram_token', 'mail', 'Telegram bot token', 'Not tested yet.', 'secret', ['env' => 'SW_ALERT_TELEGRAM_TOKEN']);
        $add('alerts.telegram_chat_id', 'mail', 'Telegram chat id', 'Not tested yet.', 'string', ['pattern' => '/^-?\d{0,20}$/D', 'env' => 'SW_ALERT_TELEGRAM_CHAT_ID']);
        $add('alerts.login_failures', 'mail', 'Failed sign-ins before an alert', 'Alert when this many sign-ins fail within 10 minutes.', 'int', ['min' => 1, 'max' => 1000]);
        // ---- Security
        $add('session.idle_timeout', 'security', 'Session length when idle', 'Sign out after this much inactivity.', 'int', ['min' => 300, 'max' => 86400, 'unit' => 'seconds', 'danger' => true, 'danger_effects' => ['Changes how long everyone stays signed in.']]);
        $add('session.remember_days', 'security', 'Keep me signed in for', 'People who tick "Keep me signed in" on the sign-in page stay signed in on that browser this many days (the clock restarts each time they come back). 0 turns the option off. Changing it affects new sign-ins; existing remembered devices follow the new length at their next visit. Each person can forget their devices on My Account.', 'int', ['min' => 0, 'max' => 90, 'unit' => 'days', 'env' => 'SW_SESSION_REMEMBER_DAYS']);
        $add('session.absolute_timeout', 'security', 'Longest session', 'Sign out after this long, however active.', 'int', ['min' => 900, 'max' => 2592000, 'unit' => 'seconds', 'danger' => true, 'danger_effects' => ['Changes how long everyone stays signed in.']]);
        $add('security.require_mfa', 'security', 'Require two-step verification for administrators', 'Administrators without it can only reach My Account until they set it up. You must have it on yourself first. Break-glass: SW_REQUIRE_MFA=false on the server.', 'bool', ['env' => 'SW_REQUIRE_MFA', 'danger' => true, 'danger_effects' => ['Other administrators without two-step verification are limited to My Account until they enrol.']]);
        $add('limits.login_attempts', 'security', 'Failed sign-ins per account', 'Wrong passwords allowed per account in the window below.', 'int', ['min' => 3, 'max' => 100, 'danger' => true, 'danger_effects' => ['Strict sign-in limits apply to everyone and let anyone lock an account by guessing.']]);
        $add('limits.login_ip_attempts', 'security', 'Failed sign-ins per address', 'Wrong passwords allowed from one IP address in the window below.', 'int', ['min' => 10, 'max' => 1000, 'danger' => true, 'danger_effects' => ['Strict sign-in limits apply to everyone behind the same address, including you.']]);
        $add('limits.login_window', 'security', 'Sign-in limit window', 'How long failed sign-ins are counted.', 'int', ['min' => 60, 'max' => 86400, 'unit' => 'seconds', 'danger' => true, 'danger_effects' => ['A long window keeps people locked out for longer.']]);
        $add('limits.expensive_per_min', 'security', 'Heavy actions per minute', 'Analyses, crawls and AI requests allowed per user per minute.', 'int', ['min' => 1, 'max' => 600]);
        // ---- Monitoring
        $add('watch.max_items', 'monitoring', 'Most watched pages', 'Pages that can be on the watchlist at once.', 'int', ['min' => 1, 'max' => 1000]);
        $add('watch.max_per_tick', 'monitoring', 'Checks started per minute', 'Scheduled checks begin at most this many per minute, and never two at once on the same site, so a long list is spread out.', 'int', ['min' => 1, 'max' => 50]);
        $add('watch.score_drop', 'monitoring', 'Score drop that raises an alert', 'Alert when a watched page scores at least this many points lower than at its previous check.', 'int', ['min' => 1, 'max' => 100, 'unit' => 'points']);
        $add('watch.down_after', 'monitoring', 'Failed checks before a page is "down"', 'A page that cannot be fetched this many times in a row is reported down (once), and again when it recovers.', 'int', ['min' => 1, 'max' => 10]);
        $add('watch.retry_minutes', 'monitoring', 'Recheck a failing page after', 'A page that failed is checked again after this long instead of waiting for its normal interval.', 'int', ['min' => 5, 'max' => 1440, 'unit' => 'minutes']);
        $add('watch.retention_days', 'monitoring', 'Keep watch history for', 'Scheduled analyses older than this are deleted. Manual analyses are kept.', 'int', ['min' => 7, 'max' => 3650, 'unit' => 'days']);
        $add('traffic.sync_minutes', 'monitoring', 'Read traffic every', 'How often each linked site\'s traffic is read from Cloudflare (a few requests per site). The newest days are re-read each time because Cloudflare is still finishing them.', 'int', ['min' => 15, 'max' => 1440, 'unit' => 'minutes']);
        $add('traffic.drop_percent', 'monitoring', 'Alert when traffic falls by', 'Alert when the last 7 full days have this many percent fewer requests than the 7 days before (once a week per site). 0 turns it off. Needs at least 14 days of history.', 'int', ['min' => 0, 'max' => 100, 'unit' => 'percent']);
        $add('traffic.drop_min_requests', 'monitoring', 'Ignore traffic drops below', 'A site whose earlier week had fewer requests than this is too small for a percentage to mean anything, so no alert is sent for it.', 'int', ['min' => 0, 'max' => 100000000, 'unit' => 'requests']);
        $add('traffic.error_percent', 'monitoring', 'Alert when server errors reach', 'Alert when this many percent of a site\'s requests yesterday were answered with a server error (5xx), once a day per site, from Cloudflare. The same check also alerts when "not found" (404) answers suddenly triple. 0 turns both off. Days with fewer than 200 requests are ignored.', 'int', ['min' => 0, 'max' => 100, 'unit' => 'percent']);
        $add('traffic.keep_days', 'monitoring', 'Keep top pages and referrers for', 'Daily totals are kept for ever (they are tiny); the day-by-day lists of top pages and referrers older than this are deleted.', 'int', ['min' => 30, 'max' => 3650, 'unit' => 'days']);
        $add('audit.max_concurrent', 'monitoring', 'Site audits at once', 'At most this many site audits run at the same time; the rest wait their turn in the order they were started, and the audit page shows each one\'s place in line. Running that many needs that many workers (see the Administrator guide: extra workers); with one worker, audits run one after another regardless.', 'int', ['min' => 1, 'max' => 20]);
        $add('audit.max_pages', 'monitoring', 'Pages per site audit', 'An audit stops after this many pages (and never exceeds the crawl page limit).', 'int', ['min' => 1, 'max' => 500]);
        $add('audit.max_seconds', 'monitoring', 'Longest site audit', 'The crawl of the pages stops after this long and reports what it found. The checks that follow it (pages asked again, canonical targets, images, PageSpeed, outside links) can add up to about 13 more minutes.', 'int', ['min' => 60, 'max' => 1800, 'unit' => 'seconds']);
        $add('audit.thin_words', 'monitoring', 'Thin page below', 'Pages with fewer words than this are reported as thin content.', 'int', ['min' => 20, 'max' => 2000, 'unit' => 'words']);
        $add('audit.external_links_max', 'monitoring', 'External links to check', 'How many different outside links an audit tests for 404/410 (one request each). 0 turns the check off.', 'int', ['min' => 0, 'max' => 500]);
        $add('audit.sitemap_urls_max', 'monitoring', 'Sitemap URLs to check', 'How many addresses from the site\'s XML sitemap an audit reads and compares with the pages it crawled. 0 turns the sitemap check off.', 'int', ['min' => 0, 'max' => 50000]);
        $add('audit.repeat_days', 'monitoring', 'Repeat audits every', 'Audit every site automatically this often, one site per minute at most. 0 means only when you start one.', 'int', ['min' => 0, 'max' => 90, 'unit' => 'days']);
        $add('audit.html_max_kb', 'monitoring', 'Heavy page above', 'A page whose HTML is larger than this is reported as heavy (slow to download and parse).', 'int', ['min' => 50, 'max' => 5000, 'unit' => 'KB']);
        $add('audit.lazy_min_images', 'monitoring', 'Lazy-loading check from', 'Report a page when at least this many images after the first two do not use loading="lazy".', 'int', ['min' => 1, 'max' => 100, 'unit' => 'images']);
        $add('audit.image_max_kb', 'monitoring', 'Large image above', 'An image file bigger than this is reported as too large (slow to load). Only images an audit samples are checked.', 'int', ['min' => 20, 'max' => 10000, 'unit' => 'KB']);
        $add('audit.image_checks_max', 'monitoring', 'Images to check per audit', 'How many different images an audit asks the server about (one small request each) to find oversized files. 0 turns the check off.', 'int', ['min' => 0, 'max' => 500]);
        $add('audit.psi_pages', 'monitoring', 'Pages measured for Core Web Vitals', 'When PageSpeed measurements are on (Settings, Integrations), an audit measures the start page and the weakest pages up to this number. 0 leaves Core Web Vitals out of audits.', 'int', ['min' => 0, 'max' => 10]);
        $add('audit.keep', 'monitoring', 'Audits kept per site', 'Older audits (with their pages and issues) are deleted.', 'int', ['min' => 1, 'max' => 100]);
        $add('search.min_impressions', 'dashboard', 'Smallest search opportunity', 'Queries with fewer impressions than this over the last 28 days are not listed as opportunities.', 'int', ['min' => 1, 'max' => 100000, 'unit' => 'impressions']);
        $add('search.striking_from', 'dashboard', '"Striking distance" starts at position', 'A query ranking from this position down to the next setting is listed as within reach of page one.', 'int', ['min' => 2, 'max' => 50]);
        $add('search.striking_to', 'dashboard', '"Striking distance" ends at position', 'See above.', 'int', ['min' => 3, 'max' => 100]);
        // ---- Integrations
        $add('pagespeed.enabled', 'integrations', 'Measure Core Web Vitals (Google PageSpeed)', 'Off by default. When on, the address of a page you measure is sent to Google PageSpeed Insights, which loads the page itself. Only public addresses are sent.', 'bool', ['env' => 'SW_PAGESPEED_ENABLED']);
        $add('pagespeed.api_key', 'integrations', 'PageSpeed API key', 'Not needed when a Google service account is added (Settings, Google): its Google Cloud project supplies the quota, so enable the PageSpeed Insights API there. Otherwise needed in practice: without a key Google answers from a shared free quota that is almost always used up (tested). Create a free key in the Google Cloud console (enable the PageSpeed Insights API). Stored encrypted and sent in a request header, never in the address.', 'secret', ['env' => 'SW_PAGESPEED_KEY', 'show_when' => ['pagespeed.enabled', true]]);
        $add('pagespeed.strategy', 'integrations', 'Measure as', 'Mobile is what Google ranks by; desktop is the other view.', 'enum', ['enum' => ['mobile', 'desktop'], 'show_when' => ['pagespeed.enabled', true]]);
        $add('pagespeed.watch_days', 'monitoring', 'Web Vitals on watched pages every', 'Watched pages that have Web Vitals switched on are measured this often (one measurement per page per period).', 'int', ['min' => 1, 'max' => 90, 'unit' => 'days']);
        $add('gemini.api_key', 'integrations', 'Gemini API key', 'Content AI uses templates when this is empty.', 'secret', ['env' => 'SW_GEMINI_API_KEY']);
        $add('gemini.model', 'integrations', 'Gemini model', 'For example gemini-3.6-flash.', 'string', ['pattern' => '/^[A-Za-z0-9._\-]{1,80}$/D', 'env' => 'SW_GEMINI_MODEL']);
        $add('azure.endpoint', 'integrations', 'Azure OpenAI endpoint', 'Used to write suggested photo titles, descriptions and tags for a Piwigo gallery. The photo and its album and tag names are sent to this Azure resource, only when you press "Suggest" on the Sites page. Copy it from the deployment page in Azure AI Foundry; it ends in openai.azure.com, cognitiveservices.azure.com or services.ai.azure.com; the path after the host name, such as /openai/v1/responses in Foundry sample code, is ignored', 'string', ['pattern' => '#^(https://[a-z0-9-]{1,63}\.(openai|cognitiveservices|services\.ai)\.azure\.com(/[A-Za-z0-9/_.-]{0,100})?)?$#D', 'env' => 'SW_AZURE_ENDPOINT']);
        $add('azure.deployment', 'integrations', 'Azure deployment name', 'The name you gave the deployment in Azure, of a model that can look at pictures (for example gpt-4o).', 'string', ['pattern' => '/^[A-Za-z0-9._\-]{0,64}$/D', 'env' => 'SW_AZURE_DEPLOYMENT']);
        $add('azure.api_key', 'integrations', 'Azure key', 'One of the two keys on the Azure resource (Keys and Endpoint). Stored encrypted and sent in a request header; never shown again.', 'secret', ['env' => 'SW_AZURE_API_KEY']);
        $add('cloudflare.skip_ips', 'integrations', 'Cloudflare: addresses that skip security', 'Your own IP addresses (an office, a home line, your servers), separated by commas or spaces, IPv4 or IPv6, a range like 203.0.113.0/24 allowed (not a wide one). The Cloudflare panel can add a rule that lets these addresses skip Cloudflare\'s firewall, bot and rate-limit protections and the login challenge on a zone. Only addresses that are yours: anyone on them skips the protections.', 'string', ['pattern' => '/^[0-9a-fA-F:.\/, \n]{0,500}$/D', 'env' => 'SW_CLOUDFLARE_SKIP_IPS']);
        $add('cloudflare.hsts_months', 'integrations', 'Cloudflare: HSTS length', 'How long browsers keep using https only after the HSTS fix is applied (the fix is only ever applied when you press it and confirm).', 'int', ['min' => 1, 'max' => 24, 'unit' => 'months']);
        $add('cloudflare.hsts_subdomains', 'integrations', 'Cloudflare: HSTS covers subdomains', 'Off is the safe choice: only the site itself is forced to https. Turn on only when every subdomain works on https.', 'bool');
        $add('cloudflare.min_tls', 'integrations', 'Cloudflare: minimum TLS version', 'What the "Refuse old TLS" fix sets. 1.2 works for every browser still in use.', 'enum', ['enum' => ['1.2', '1.3']]);
        $add('cloudflare.shield_extra_paths', 'integrations', 'Cloudflare: more paths for the login shield', 'One per line, for every site: a path (for example /members/login) that the login and admin challenge also covers, on top of the platform\'s own login and admin addresses. Only used when the shield fix is applied or applied again.', 'list', ['item_pattern' => '#^/[A-Za-z0-9._~\-/]{1,120}$#D', 'max_items' => 20]);
        $add('cloudflare.refresh_hours', 'integrations', 'Cloudflare: refresh a site\'s settings every', 'Hours between reads of each site\'s Cloudflare settings (DNS, rules, security, email, AI crawlers). The Cloudflare page and the checks use this saved copy, so they load fast. 0 turns the timer off; the Refresh button always works. Needs the Cloudflare token for changes.', 'int', ['min' => 0, 'max' => 168, 'unit' => 'hours']);
        $add('cloudflare.dmarc_rua', 'integrations', 'Cloudflare: extra DMARC report address', 'One e-mail address per line that should also receive DMARC reports, besides Cloudflare\'s own. Sitewright adds them to the domain\'s DMARC record when you press the fix for it (never on its own). When a domain\'s record already names a report address, the "reports cannot arrive" finding is not shown. An address on another domain needs that domain to publish a small authorization record before receivers send reports.', 'list', ['item_pattern' => '#^[A-Za-z0-9._%+-]{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,}$#D', 'max_items' => 5]);
        $add('piwigo.batch_size', 'integrations', 'Scheduled gallery text: photos per run', 'When you approve suggestions to be applied on a schedule, this many photos are written to the gallery each run (through the Sitewright plugin when it is paired, otherwise through the API key).', 'int', ['min' => 5, 'max' => 50, 'env' => 'SW_PIWIGO_BATCH_SIZE']);
        $add('piwigo.batch_minutes', 'integrations', 'Scheduled gallery text: minutes between runs', 'How long to wait between two runs of approved suggestions for the same gallery.', 'int', ['min' => 1, 'max' => 1440, 'unit' => 'minutes', 'env' => 'SW_PIWIGO_BATCH_MINUTES']);
        $add('azure.api_version', 'integrations', 'Azure API version', 'Leave as v1 (current Foundry and Azure OpenAI resources). Only if Azure refuses it, enter a dated version such as 2025-04-01-preview to use the older route.', 'string', ['pattern' => '/^(v1|[0-9]{4}-[0-9]{2}-[0-9]{2}(-preview)?)$/D', 'env' => 'SW_AZURE_API_VERSION']);
        $add('cloudflare.write_token', 'integrations', 'Cloudflare token for changes', 'A separate Cloudflare API token that is allowed to change settings and rules (Zone Read, Zone Settings Edit, Zone WAF Edit, Cache Rules Edit, Cache Purge, and Bot Management Edit for the AI bot and managed robots.txt checks on the Robots.txt page), limited to the zones you choose. The read-only tokens for traffic and DNS are not used for changes. Sitewright only uses it when you press a Cloudflare fix on a finding, after showing exactly what it will change. Stored encrypted; never shown again.', 'secret', ['env' => 'SW_CLOUDFLARE_WRITE_TOKEN']);
        $add('piwigo_ai.voice', 'integrations', 'Voice for photo descriptions', 'Tells the model how to write. The default asks for a plain, factual description of what is shown. Add what you like (words to avoid, places you shoot). It is told never to invent names, places or dates.', 'string', ['max' => 600]);
        $add('piwigo_ai.geocode', 'integrations', 'Look up places from photo GPS', 'off: GPS positions are never sent anywhere. osm: for a photo with a GPS position, the position (rounded to about 100 m, nothing else) is sent to OpenStreetMap\'s free Nominatim service to get a place name such as "Lamar Valley, Park County, Wyoming", which is given to the model so each photo is worded for where it was really taken (more exact than the album\'s location). Answers are kept, at most one request a second.', 'enum', ['enum' => ['off', 'osm'], 'env' => 'SW_PIWIGO_AI_GEOCODE']);
        $add('piwigo_ai.picture_size', 'integrations', 'Photo size sent to the model', 'Which copy of the photo is sent to your Azure resource: medium (about 800 px), large, xlarge (about 1650 px, the default) or xxlarge. A bigger copy lets the model read a placard, label or number on the subject; it also costs more per photo. The gallery must have that size (Piwigo, Configuration, Photo sizes); if it does not, the next smaller one is used.', 'enum', ['enum' => ['medium', 'large', 'xlarge', 'xxlarge'], 'env' => 'SW_PIWIGO_AI_PICTURE']);
        $add('piwigo_ai.detail', 'integrations', 'How closely the model looks', 'high reads small text and fine detail (more tokens per photo), auto lets Azure choose, low is cheapest and cannot read text.', 'enum', ['enum' => ['high', 'auto', 'low'], 'env' => 'SW_PIWIGO_AI_DETAIL']);
        $add('piwigo_ai.batch', 'integrations', 'Photos per "Suggest" run', 'How many photos get a suggestion each time you press Suggest. Each photo is one Azure request.', 'int', ['min' => 1, 'max' => 50, 'unit' => 'photos']);
        $add('enable_geocoding', 'integrations', 'Look up coordinates for new locations', 'Sends the address to OpenStreetMap Nominatim when a location has no coordinates.', 'bool', ['env' => 'SW_ENABLE_GEOCODING']);
        $add('contact', 'integrations', 'Contact in the crawler User-Agent', 'Shown to the sites Sitewright fetches (a URL or e-mail).', 'string', ['max' => 200, 'env' => 'SW_CONTACT']);
        $add('google.client_id', 'integrations', 'Google OAuth client id', 'For Search Console.', 'string', ['pattern' => '/^[A-Za-z0-9._\-]{0,200}$/D', 'env' => 'SW_GOOGLE_CLIENT_ID']);
        $add('google.client_secret', 'integrations', 'Google OAuth client secret', 'Stored encrypted; never shown again.', 'secret', ['env' => 'SW_GOOGLE_CLIENT_SECRET']);
        $add('google.redirect_uri', 'integrations', 'Google redirect address', 'Must match the authorized redirect URI in Google Cloud. Changing it clears the client secret.', 'url', ['env' => 'SW_GOOGLE_REDIRECT_URI', 'danger' => true, 'danger_effects' => ['Clears the stored Google client secret; enter it again.']]);
        $add('fetch.allow_hosts', 'integrations', 'Only fetch these sites', 'When not empty, Sitewright fetches only these host names. Narrows what is allowed; never widens it.', 'list', ['env' => 'SW_FETCH_ALLOW_HOSTS']);
        $add('fetch.block_hosts', 'integrations', 'Never fetch these sites', 'Host names Sitewright refuses to fetch.', 'list', ['env' => 'SW_FETCH_BLOCK_HOSTS']);
        $add('fetch.connect_timeout', 'integrations', 'Connect timeout', 'How long to wait to open a connection to a site.', 'int', ['min' => 1, 'max' => 30, 'unit' => 'seconds']);
        $add('fetch.timeout', 'integrations', 'Request timeout', 'Total time for one fetch.', 'int', ['min' => 2, 'max' => 60, 'unit' => 'seconds']);
        $add('fetch.dns_timeout', 'integrations', 'Name lookup timeout', 'How long to wait for a host name to resolve.', 'int', ['min' => 1, 'max' => 10, 'unit' => 'seconds']);
        $add('fetch.max_html_bytes', 'integrations', 'Largest page', 'Pages bigger than this are cut off.', 'int', ['min' => 65536, 'max' => 33554432, 'unit' => 'bytes']);
        $add('fetch.max_image_bytes', 'integrations', 'Largest image', 'Images bigger than this are skipped.', 'int', ['min' => 65536, 'max' => 52428800, 'unit' => 'bytes']);
        $add('fetch.max_redirects', 'integrations', 'Redirects followed', 'How many redirects to follow before giving up.', 'int', ['min' => 0, 'max' => 10]);
        // ---- Crawling & jobs
        $add('ssh.daily_scan', 'data', 'Scan my SSH servers once a day', 'On: once a day every connected server is scanned with all six checks (services, web sites, folders, PHP, databases, ports) and the result is saved, so the history builds up by itself and a manual Scan shows what changed. Needs the current sitewright-ro on the server. Off: only the Scan button saves.', 'bool');
        $add('ssh.logs_hide_emails', 'data', 'Hide e-mail addresses in server container logs', 'Off by default: the log of a container on one of your own servers is shown as it is. On: anything that looks like an e-mail address is shown as [email]. The log is read when you press the button and is not stored.', 'bool');
        $add('crawl.skip_action_links', 'crawl', 'Skip links that do something', 'Share buttons, add-to-cart and wishlist links, comment reply links, log-out and the WordPress sign-in, admin and cron addresses are not pages, so audits and sitemaps do not follow or report them. Turn off only to see exactly what such links do.', 'bool');
        $add('crawl.exclude_patterns', 'crawl', 'Pages every audit leaves out', 'One per line, for every site. A path with its query, starting with / (or * for anything first), where * stands for anything: for example */lang=* leaves out every language variant of a Piwigo page. These pages are not crawled and not reported. Each site can add its own on the Site Audit page.', 'list', ['item_pattern' => \Sitewright\Core\SiteRules::ITEM, 'max_items' => 100]);
        $add('crawl.skip_checkout_links', 'crawl', 'Skip checkout links', 'WooCommerce sends an empty-cart visitor from /checkout/ to /cart/, so a "Checkout" menu link looks like a redirected link on every page. On: audits and sitemaps do not follow or report /checkout/ (and anything under it). Turn off if you want checkout reviewed like any other page.', 'bool');
        $add('limits.max_pages', 'crawl', 'Most pages per crawl', 'Upper limit; a crawl can ask for fewer.', 'int', ['min' => 1, 'max' => 5000]);
        $add('limits.crawl_seconds', 'crawl', 'Longest crawl', 'A crawl stops after this long and keeps what it found.', 'int', ['min' => 10, 'max' => 900, 'unit' => 'seconds']);
        $add('limits.crawl_delay_ms', 'crawl', 'Pause between pages', 'Be polite to the site you crawl.', 'int', ['min' => 0, 'max' => 5000, 'unit' => 'milliseconds']);
        $add('limits.bulk_images', 'crawl', 'Most images per analysis', 'Images beyond this are not analysed.', 'int', ['min' => 1, 'max' => 200]);
        $add('limits.import_rows', 'crawl', 'Most rows per import', 'Larger CSV files are refused.', 'int', ['min' => 100, 'max' => 100000]);
        $add('limits.jobs_per_user', 'crawl', 'Background jobs per user', 'Queued plus running jobs one user may have, for one-off actions such as a crawl or an image check. Work that is meant to wait in line (site audits, "run on all sites", reading a site) is not counted here.', 'int', ['min' => 1, 'max' => 50]);
        $add('limits.waiting_jobs', 'crawl', 'Jobs waiting in line', 'Site audits, bulk runs and site reads can be queued without a per-user limit, because only a few run at a time and the rest wait their turn. This is the most that may wait in total.', 'int', ['min' => 10, 'max' => 20000]);
        $add('limits.job_stale_seconds', 'crawl', 'Declare a job stuck after', 'A job whose worker stopped reporting is re-queued after this long.', 'int', ['min' => 60, 'max' => 7200, 'unit' => 'seconds']);
        $add('sites.discourse_minutes', 'crawl', 'Discourse check interval', 'How often connected Discourse forums are read (version, plugins, themes, problems). Each check makes a handful of read-only requests to the forum.', 'int', ['min' => 10, 'max' => 1440, 'unit' => 'minutes']);
        $add('sites.piwigo_minutes', 'crawl', 'Piwigo check interval', 'How often connected Piwigo galleries are read (version, update flags, plugins, counts). Each check makes a handful of read-only requests to the gallery.', 'int', ['min' => 10, 'max' => 1440, 'unit' => 'minutes']);
        $add('sites.sync_minutes', 'crawl', 'Site sync interval', 'How often connected WordPress sites are synced.', 'int', ['min' => 1, 'max' => 1440, 'unit' => 'minutes']);
        $add('sites.profile_days', 'crawl', 'Re-read site details every', 'How often each site\'s public pages (home page, robots.txt, sitemap) are read again for the setup guide. 0 turns the schedule off; you can still press "Read the site again". Choices you made are never overwritten.', 'int', ['min' => 0, 'max' => 90, 'unit' => 'days']);
        $add('sites.remote_hours', 'crawl', 'Refresh approved site details every', 'How often the details a WordPress site\'s owner has approved (page list, search titles, redirects, counts) are read again. Sync itself still runs on its own interval; this only limits the heavier reads.', 'int', ['min' => 1, 'max' => 168, 'unit' => 'hours']);
        $add('sites.expiry_hours', 'crawl', 'Check certificates and domains every', 'How often each site\'s HTTPS certificate and domain registration date are read. Warnings go out at 30, 14, 7, 3 and 1 days before, and when it has run out.', 'int', ['min' => 1, 'max' => 168, 'unit' => 'hours']);
        $add('sites.rdap_enabled', 'crawl', 'Look up domain expiry dates', 'On: the domain name of each site is sent to the public registration service (RDAP) of its registry, and to IANA once a week for the list of registries, to read when the domain expires. Off: only certificates are checked. No page content or secrets are sent.', 'bool');
        $add('digest.weekly_day', 'alerts', 'Weekly summary day', 'One message a week with how every site is doing (watched pages, latest audit, missing pages, certificate and domain dates, updates waiting). "off" turns it off. It goes through the same channels and quiet hours as other alerts.', 'enum', ['enum' => ['off', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']]);
        $add('digest.weekly_time', 'alerts', 'Weekly summary time', 'Local time (see Time zone below), as HH:MM.', 'string', ['pattern' => '/^([01]\d|2[0-3]):[0-5]\d$/D']);
        $add('acme.environment', 'certificates', 'Certificate service', '"staging" makes test certificates that browsers do not trust, so you can try everything without limits. "production" makes real ones. When you switch to production, every certificate is made again with the real service.', 'enum', ['enum' => ['staging', 'production'], 'danger' => true, 'danger_effects' => ['Every managed certificate is issued again with the real service. Servers that fetch them pick up the new ones.']]);
        $add('acme.email', 'certificates', 'Contact address', 'Let\'s Encrypt may write here if a certificate is about to expire without renewing. Used when the account is first created; leave empty to give none.', 'string', ['pattern' => '/^([^@\s]+@[^@\s]+\.[^@\s]+)?$/D']);
        $add('acme.renew_days', 'certificates', 'Renew this many days before expiry', 'Let\'s Encrypt certificates last 90 days; 30 leaves time to retry if something goes wrong.', 'int', ['min' => 7, 'max' => 60, 'unit' => 'days']);
        $add('acme.dns_wait_seconds', 'certificates', 'Wait after adding the DNS record', 'How long to wait before asking the certificate service to look for the record. Cloudflare is usually ready within seconds.', 'int', ['min' => 0, 'max' => 300, 'unit' => 'seconds']);
        // ---- Data & logging
        $add('hosting.raw_days', 'data', 'Keep raw copies of host logs for', 'The last raw copy of a site\'s PHP error log and access log read from its host is kept so it can be shown and downloaded by administrators. Email addresses are removed first. Older copies are deleted automatically.', 'int', ['min' => 1, 'max' => 365, 'unit' => 'days']);
        $add('retention_days_404', 'data', 'Keep 404 entries', 'Older entries are deleted automatically.', 'int', ['min' => 1, 'max' => 3650, 'unit' => 'days']);
        $add('retention_days_audit', 'data', 'Keep audit log entries', 'Older entries are deleted automatically.', 'int', ['min' => 1, 'max' => 3650, 'unit' => 'days']);
        $add('limits.job_retention_days', 'data', 'Keep finished jobs', 'Finished and failed jobs older than this are deleted.', 'int', ['min' => 1, 'max' => 365, 'unit' => 'days']);
        $add('log.level', 'data', 'Log detail', 'debug, info, warn or error.', 'enum', ['enum' => ['debug', 'info', 'warn', 'error'], 'env' => 'SW_LOG_LEVEL']);
        $add('log.requests', 'data', 'Log every request', 'One line per request (path without query string).', 'bool');
        // ---- Content AI, images, sitemaps, redirects, 404 log (Phase 2)
        $add('content_ai.default_tone', 'content', 'Default tone', 'Used when a request does not name a tone. Must be one of the enabled tones.', 'enum', ['enum' => ['professional', 'casual', 'friendly', 'formal']]);
        $add('content_ai.tones_enabled', 'content', 'Tones offered', 'One per line: professional, casual, friendly, formal. At least one.', 'list', ['enum' => ['professional', 'casual', 'friendly', 'formal'], 'min' => 1]);
        $add('content_ai.types_enabled', 'content', 'Content types offered', 'One per line: paragraph, title, meta_description, heading, conclusion. At least one.', 'list', ['enum' => ['paragraph', 'title', 'meta_description', 'heading', 'conclusion'], 'min' => 1]);
        $add('content_ai.temperature', 'content', 'Creativity (temperature)', 'Higher is more varied, lower is more predictable. 0 to 2.', 'float', ['min' => 0, 'max' => 2]);
        $add('content_ai.max_tokens', 'content', 'Longest answer', 'Upper limit on the length of a generated text.', 'int', ['min' => 256, 'max' => 8192, 'unit' => 'tokens']);
        $add('image.optimal_bytes', 'site', 'Image size that counts as optimized', 'Images smaller than this are marked optimized.', 'int', ['min' => 10000, 'max' => 10000000, 'unit' => 'bytes']);
        $add('image.alt_max_length', 'site', 'Longest good alt text', 'Shown in the image tips.', 'int', ['min' => 20, 'max' => 500, 'unit' => 'characters']);
        $add('sitemap.default_priority', 'site', 'Default sitemap priority', 'For rows added without one (0 to 1).', 'float', ['min' => 0, 'max' => 1]);
        $add('sitemap.default_changefreq', 'site', 'Default sitemap change frequency', 'For rows added without one.', 'enum', ['enum' => ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never']]);
        $add('sitemap.default_max_pages', 'site', 'Pages per crawl by default', 'A crawl can ask for fewer or more; the server limit under Crawling & jobs still applies.', 'int', ['min' => 1, 'max' => 5000]);
        $add('redirects.default_type', 'site', 'Default redirect type', 'For rules added without one.', 'enum', ['enum' => ['301', '302', '307', '308', '410', '451']]);
        $add('updates.ignore_plugins', 'site', 'Ignore updates for these plugins', 'One plugin folder name per line, for example backuply-pro (the folder under wp-content/plugins). A waiting update for a plugin listed here is not counted, shown or alerted about, which suits a plugin whose update is stuck or that you maintain by hand. Needs the Sitewright plugin 1.3.1 or newer on the site (older versions only send a count, so nothing can be ignored).', 'list', ['item_pattern' => '#^[a-z0-9][a-z0-9._-]{0,99}$#D', 'max_items' => 100]);
        $add('traffic.exclude_ips', 'site', 'Leave these addresses out of traffic numbers', 'One address or range per line (for example 203.0.113.7 or 203.0.113.0/24): the address Sitewright\'s own requests come from (your office or home address). Requests from them are left out of the access-log summaries, the missing pages added to the 404 Log and the Cloudflare numbers on the Traffic page (single addresses only for Cloudflare; a range works for the logs). When you change the list the last 30 days are read again. Google Analytics and the WordPress plugin keep their own counts, which Sitewright cannot filter.', 'list', ['item_pattern' => '#^[0-9a-fA-F:.]{2,45}(/\d{1,3})?$#D', 'max_items' => 20]);
        $add('monitor.ignore_patterns', 'site', 'Ignore these 404 paths', 'One per line. Start with / and use * as a wildcard (for example /wp-json/*). Matching 404s are not recorded, whether added by hand or pulled from a site.', 'list', ['item_pattern' => '#^/[^\s]{0,199}$#D', 'max_items' => 100]);

        // ---- Dashboard, users, alert events (Phase 2)
        $add('dashboard.window_days', 'dashboard', 'Dashboard date window', 'The dashboard and analytics look back this many days.', 'int', ['min' => 7, 'max' => 365, 'unit' => 'days']);
        $add('dashboard.cards', 'dashboard', 'Cards shown, in order', 'One per line: seo, keywords, impressions, clicks. At least one.', 'list', ['enum' => ['seo', 'keywords', 'impressions', 'clicks'], 'min' => 1]);
        $add('users.default_role', 'accounts', 'Default role for new users', 'Used when an administrator creates a user without choosing a role.', 'enum', ['enum' => ['viewer', 'editor', 'admin']]);
        $add('users.invite_days', 'accounts', 'Invitation link lifetime', 'How long an invitation e-mail link works.', 'int', ['min' => 1, 'max' => 30, 'unit' => 'days']);
        $add('users.reset_minutes', 'accounts', 'Password reset link lifetime', 'How long a reset e-mail link works.', 'int', ['min' => 5, 'max' => 1440, 'unit' => 'minutes']);
        $add('alerts.events', 'alerts', 'Send immediately', 'Alerts for these events go out the moment they happen. An event that is in none of the three lists (immediately, batches, daily digest) is never sent, but it is still recorded under Alert history.', 'list', ['enum' => Alerts::EVENTS]);
        $add('alerts.events_batch', 'alerts', 'Send together in batches', 'Events listed here are collected and sent as ONE message every "Batch window". Good for things that happen in bursts, such as failed jobs.', 'list', ['enum' => Alerts::EVENTS]);
        $add('alerts.events_digest', 'alerts', 'Send once a day (digest)', 'Events listed here are collected and sent as one summary at the digest time. Good for things that are only nice to know.', 'list', ['enum' => Alerts::EVENTS]);
        $add('alerts.channels_error', 'alerts', 'Where errors go', 'email, teams and/or telegram (each must be set up under Mail & alerts). Leave empty to send no error alerts anywhere.', 'list', ['enum' => ['email', 'teams', 'telegram'], 'max_items' => 3]);
        $add('alerts.channels_warning', 'alerts', 'Where warnings go', 'For example: only teams, so e-mail is kept for errors.', 'list', ['enum' => ['email', 'teams', 'telegram'], 'max_items' => 3]);
        $add('alerts.channels_info', 'alerts', 'Where notices go', 'Recoveries and other good-to-know messages.', 'list', ['enum' => ['email', 'teams', 'telegram'], 'max_items' => 3]);
        $add('alerts.max_per_hour', 'alerts', 'At most this many alerts an hour, per channel', 'Extra alerts are not lost: they wait and go out together in the next batch. 0 means no limit.', 'int', ['min' => 0, 'max' => 1000, 'unit' => 'alerts']);
        $add('alerts.batch_minutes', 'alerts', 'Batch window', 'How long collected alerts wait before they are sent together.', 'int', ['min' => 1, 'max' => 1440, 'unit' => 'minutes']);
        $add('alerts.digest_time', 'alerts', 'Daily digest time', 'Local time (see Time zone below), as HH:MM. Nothing is sent when there is nothing to say.', 'string', ['pattern' => '/^([01]\d|2[0-3]):[0-5]\d$/D']);
        $add('alerts.quiet_start', 'alerts', 'Quiet hours start', 'HH:MM local time. Leave both quiet-hours fields empty for no quiet hours. In quiet hours only errors are sent (if allowed below); everything else waits and is sent together when quiet hours end.', 'string', ['pattern' => '/^(([01]\d|2[0-3]):[0-5]\d)?$/D']);
        $add('alerts.quiet_end', 'alerts', 'Quiet hours end', 'HH:MM local time. A start later than the end means overnight (22:00 to 07:00).', 'string', ['pattern' => '/^(([01]\d|2[0-3]):[0-5]\d)?$/D']);
        $add('alerts.quiet_breakthrough', 'alerts', 'Let errors through in quiet hours', 'On: an error (for example a site down) is still sent at night. Off: even errors wait.', 'bool');
        $add('alerts.cooldown', 'alerts', 'Hold back repeats of the same alert for', 'The same event about the same page or site is sent at most once in this time (86400 seconds = 24 hours). It does not limit DIFFERENT alerts: use the hourly limit, batches and quiet hours for that. Down/recovered alerts are never held back, because they only fire when something changes.', 'int', ['min' => 0, 'max' => 86400, 'unit' => 'seconds']);
        $add('alerts.cooldowns', 'alerts', 'Different hold-back for some events', 'One per line as event=seconds, for example job_failed=3600. 0 means that event is never held back.', 'list', ['item_pattern' => '/^[a-z_]{1,60}=\d{1,6}$/D']);
        $add('display.timezone', 'alerts', 'Time zone for quiet hours and the digest', 'The time zone of the times above. Stored times everywhere else stay in UTC.', 'enum', ['enum' => \DateTimeZone::listIdentifiers()]);
        $add('health.bad_checks', 'monitoring', 'Failed health checks in a row before "down"', 'The health check runs every minute. It reports a problem only after this many bad minutes in a row, so a restart or a blip does not alert.', 'int', ['min' => 1, 'max' => 10]);

        // ---- SEO scoring (Phase 2)
        $seo = [
            'title_min' => ['Shortest good title', 'characters', 1, 200, 'A title shorter than this is not judged optimal.'], 'title_max' => ['Longest good title', 'characters', 1, 300, 'A title longer than this is not judged optimal.'],
            'meta_min' => ['Shortest good description', 'characters', 1, 400, 'Meta description lower bound.'], 'meta_max' => ['Longest good description', 'characters', 1, 600, 'Meta description upper bound.'],
            'words_good' => ['Words for a "good" page', 'words', 1, 20000, 'Pages with at least this many words earn the first content points.'], 'words_great' => ['Words for a "great" page', 'words', 1, 50000, 'Pages with at least this many words earn the second content points.'],
            'alt_high' => ['Images with alt text: high', 'percent', 1, 100, 'At or above this share of images with alt text earns the most image points.'], 'alt_mid' => ['Images with alt text: medium', 'percent', 1, 100, 'At or above this share earns the middle image points.'],
            'load_fast' => ['Fast page fetch', 'seconds', 0, 60, 'Faster than this earns the most speed points.'], 'load_ok' => ['Acceptable page fetch', 'seconds', 0, 120, 'Faster than this earns the middle speed points.'],
            'internal_min' => ['Internal links needed', 'links', 0, 1000, 'A page needs MORE than this many internal links to earn the link points.'],
        ];
        foreach ($seo as $k => [$label, $unit, $min, $max, $help]) {
            $r["seo.$k"] = ['group' => 'seo', 'label' => $label, 'help' => $help, 'type' => in_array($k, ['load_fast', 'load_ok'], true) ? 'float' : 'int', 'default' => self::defaultOf("seo.$k"),
                'min' => $min, 'max' => $max, 'enum' => null, 'pattern' => null, 'unit' => $unit, 'secret' => false, 'env' => null, 'apply' => 'live', 'danger' => false, 'danger_effects' => []];
        }
        $weights = ['title_present' => 'Title present', 'title_ok' => 'Title length good', 'meta_present' => 'Description present', 'meta_ok' => 'Description length good', 'h1' => 'Exactly one main heading',
            'alt_high' => 'Alt text on most images', 'alt_mid' => 'Alt text on many images', 'alt_low' => 'Alt text on some images', 'load_fast' => 'Fast page fetch', 'load_ok' => 'Acceptable page fetch',
            'load_slow' => 'Slow page fetch', 'viewport' => 'Mobile viewport tag', 'https' => 'Served over HTTPS', 'schema' => 'Structured data present', 'internal' => 'Enough internal links',
            'external' => 'Has external links', 'words_good' => 'Enough words', 'words_great' => 'Plenty of words'];
        foreach ($weights as $k => $label) {
            $r["seo.w.$k"] = ['group' => 'seo', 'label' => 'Points: ' . $label, 'help' => 'Points added to the score when this check passes.', 'type' => 'int', 'default' => self::defaultOf("seo.w.$k"),
                'min' => 0, 'max' => 100, 'enum' => null, 'pattern' => null, 'unit' => 'points', 'secret' => false, 'env' => null, 'apply' => 'live', 'danger' => false, 'danger_effects' => []];
        }
        return self::$registry = $r;
    }

    /** Extra definitions (Phase 2 and later features) register themselves here before first use. */
    public static function define(string $key, array $def): void
    {
        self::registry();
        self::$registry[$key] = $def;
    }

    public static function def(string $key): ?array
    {
        return self::registry()[$key] ?? null;
    }

    private static function defaultOf(string $key): mixed
    {
        $n = Config::defaults();
        foreach (explode('.', $key) as $p) { if (!is_array($n) || !array_key_exists($p, $n)) { return null; } $n = $n[$p]; }
        return $n;
    }

    /** Validate and normalise one value exactly as its registry type says. @throws \InvalidArgumentException with a message fit for the form */
    public static function coerce(string $key, mixed $raw): mixed
    {
        $d = self::def($key) ?? throw new \InvalidArgumentException("Unknown setting $key");
        $label = $d['label'];
        $bad = static fn (string $why): \InvalidArgumentException => new \InvalidArgumentException("$label: $why");
        $text = static function (mixed $v, int $max) use ($bad): string {
            if (!is_string($v)) { throw $bad('must be text'); }
            if (preg_match('/[\x00-\x1F\x7F]/', $v)) { throw $bad('must not contain control characters'); }
            if (mb_strlen($v) > $max) { throw $bad("must be at most $max characters"); }
            return $v;
        };
        switch ($d['type']) {
            case 'bool':
                if (!is_bool($raw)) { throw $bad('must be on or off'); }
                return $raw;
            case 'int':
                if (!is_int($raw)) { throw $bad('must be a whole number'); }
                break;
            case 'float':
                if (!is_int($raw) && !is_float($raw)) { throw $bad('must be a number'); }
                $raw = (float)$raw;
                break;
            case 'enum':
                if (!is_string($raw) || !in_array($raw, $d['enum'], true)) { throw $bad('must be one of ' . implode(', ', $d['enum'])); }
                return $raw;
            case 'string':
                $v = $text($raw, (int)($d['max'] ?? 500));
                if ($d['pattern'] !== null && !preg_match($d['pattern'], $v)) { throw $bad('has an unexpected format'); }
                return trim($v);
            case 'secret':
                $v = $text($raw, 1000);
                if ($v === '') { throw $bad('cannot be empty (use Remove to clear it)'); }
                return $v;
            case 'email':
                $v = $text($raw, 100);
                if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) { throw $bad('must be an e-mail address'); }
                return $v;
            case 'url':
                $v = rtrim($text($raw, 255), '/');
                if ($v !== '' && !preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/%-]*)?$#D', $v)) { throw $bad('must be an https:// address'); }
                return $v;
            case 'list':
            case 'email_list':
                $cap = (int)($d['max_items'] ?? 200);
                if (!is_array($raw) || ($raw !== [] && array_keys($raw) !== range(0, count($raw) - 1)) || count($raw) > $cap) { throw $bad("must be a list (at most $cap entries)"); }
                $out = [];
                foreach ($raw as $item) {
                    $v = trim($text($item, 200));
                    if ($d['type'] === 'email_list' && !filter_var($v, FILTER_VALIDATE_EMAIL)) { throw $bad("“{$v}” is not an e-mail address"); }
                    if ($v !== '' && ($d['enum'] ?? null) !== null && !in_array($v, $d['enum'], true)) { throw $bad("“{$v}” is not one of " . implode(', ', $d['enum'])); }
                    if ($v !== '' && ($d['item_pattern'] ?? null) !== null && !preg_match($d['item_pattern'], $v)) { throw $bad("“{$v}” has an unexpected format"); }
                    if ($v !== '') { $out[] = $v; }
                }
                $out = array_values(array_unique($out));
                if ($d['min'] !== null && count($out) < $d['min']) { throw $bad('needs at least ' . $d['min'] . ' entr' . ($d['min'] === 1 ? 'y' : 'ies')); }
                return $out;
            default:
                throw $bad('has an unsupported type');
        }
        if ($d['min'] !== null && $raw < $d['min'] || $d['max'] !== null && $raw > $d['max']) {
            throw $bad("must be between {$d['min']} and {$d['max']}" . ($d['unit'] !== '' ? " {$d['unit']}" : ''));
        }
        return $raw;
    }

    public static function envLocked(string $key): bool
    {
        $e = self::def($key)['env'] ?? null;
        return $e !== null && ($v = getenv($e)) !== false && $v !== '';
    }

    /**
     * Saved values, validated. Anything invalid, unknown, read-only or undecryptable is skipped with a warning, so a bad row can never stop the app.
     * @return array<string,mixed>
     */
    public static function saved(): array
    {
        $db = Database::getInstance();
        $out = [];
        foreach ($db->fetchAll('SELECT skey, svalue, is_secret FROM `' . $db->t('settings') . '`') as $row) {
            $key = (string)$row['skey'];
            try {
                if (self::def($key) === null) { throw new \InvalidArgumentException('unknown or read-only key'); }
                if ((int)$row['is_secret'] === 1 && (string)$row['svalue'] === '' && self::def($key)['secret']) { $out[$key] = ''; continue; }   // "cleared" marker: the secret is deliberately empty
                $raw = (int)$row['is_secret'] === 1 ? Crypto::decrypt((string)$row['svalue'], "setting:$key") : json_decode((string)$row['svalue'], true, 16, JSON_THROW_ON_ERROR);
                $out[$key] = self::coerce($key, $raw);
            } catch (\Throwable $e) {
                Logger::warn('setting_ignored', ['setting' => $key, 'reason' => get_class($e)]);
            }
        }
        return $out;
    }

    /** @return array{value:mixed,source:string,locked:bool,fallback:string} the secret's value is never returned: value is ['set'=>bool] */
    public static function effective(string $key): array
    {
        $d = self::def($key) ?? throw new \InvalidArgumentException("Unknown setting $key");
        $locked = self::envLocked($key);
        $savedKeys = Config::savedKeys();
        $fileVal = Config::fileValue($key);
        $fromFile = Config::fileHas($key) && $fileVal !== '' && $fileVal !== null;   // an empty value in the file means "not provided"
        $source = $locked ? 'env' : (in_array($key, $savedKeys, true) ? 'saved' : ($fromFile ? 'file' : 'default'));
        $value = Config::get($key);
        if ($d['secret']) { $value = ['set' => $value !== null && $value !== '']; }
        $fallback = $fromFile
            ? 'config file value ' . ($d['secret'] ? '(set)' : json_encode(Config::fileValue($key), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            : 'built-in default ' . ($d['secret'] ? '(none)' : json_encode($d['default'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return ['value' => $value, 'source' => $source, 'locked' => $locked, 'fallback' => $fallback];
    }

    // ------------------------------------------------------------------ saving

    /** Saving these changes also removes the stored secret(s) of the same integration (unless a new one arrives together). */
    private const DANGER_CLEARS = [
        'mail.postal_url' => ['mail.postal_key'], 'mail.host' => ['mail.password'], 'mail.port' => ['mail.password'],
        'mail.encryption' => ['mail.password'], 'google.redirect_uri' => ['google.client_secret'],
    ];

    /**
     * Validate a batch without writing anything.
     * @param array<string,mixed> $changes
     * @return array{status:int,message:string,errors:array<string,mixed>,values:array<string,mixed>,effects:string[],clears:string[],secrets:string[]}
     *         status 200 means "ready to commit"
     */
    public static function prepare(array $changes, bool $confirm): array
    {
        $fail = static fn (int $status, string $message, array $errors = []): array => ['status' => $status, 'message' => $message, 'errors' => $errors, 'values' => [], 'effects' => [], 'clears' => [], 'secrets' => []];
        if ($changes === []) { return $fail(400, 'Nothing to save'); }
        $errors = []; $locked = []; $values = [];
        foreach ($changes as $key => $raw) {
            $key = (string)$key;
            if (self::def($key) === null) { $errors[$key] = 'Unknown or read-only setting'; continue; }
            if (self::envLocked($key)) { $locked[] = $key . ' (set by ' . self::def($key)['env'] . ' on the server)'; continue; }
            try { $values[$key] = self::coerce($key, $raw); } catch (\InvalidArgumentException $e) { $errors[$key] = $e->getMessage(); }
        }
        if ($errors) { return $fail(400, 'Some values are not valid; nothing was saved.', $errors); }
        if ($locked) { return $fail(409, 'These settings are locked by the server: ' . implode(', ', $locked) . '. Change them there.'); }
        $secrets = array_keys(array_filter($values, static fn ($v, $k) => self::def($k)['secret'], ARRAY_FILTER_USE_BOTH));
        if ($secrets && !Crypto::configured()) { return $fail(409, 'Secrets can only be saved after app_key is set (php bin/gen-key.php, then app_key in the config file).'); }
        // drop no-ops (non-secrets equal to the current value) so they are neither written nor audited
        foreach ($values as $k => $v) { if (!self::def($k)['secret'] && Config::get($k) === $v) { unset($values[$k]); } }
        // cross-field rules, evaluated on the values that WOULD be in effect
        $now = static fn (string $k): mixed => array_key_exists($k, $values) ? $values[$k] : Config::get($k);
        $xerr = [];
        if ($now('session.idle_timeout') > $now('session.absolute_timeout')) { $xerr[array_key_exists('session.absolute_timeout', $values) ? 'session.absolute_timeout' : 'session.idle_timeout'] = 'The idle timeout cannot be longer than the longest session.'; }
        if ($now('fetch.connect_timeout') > $now('fetch.timeout')) { $xerr[array_key_exists('fetch.timeout', $values) ? 'fetch.timeout' : 'fetch.connect_timeout'] = 'The connect timeout cannot be longer than the request timeout.'; }
        if ($now('alerts.email_to') !== [] && !self::mailReady($now)) { $xerr['alerts.email_to'] = 'Set up mail first: alert e-mails need a working mail method and a From address.'; }
        foreach ([['seo.title_min', 'seo.title_max', 'The shortest good title cannot be longer than the longest.'], ['seo.meta_min', 'seo.meta_max', 'The shortest good description cannot be longer than the longest.'],
                  ['seo.words_good', 'seo.words_great', 'The "good" word count cannot be above the "great" one.'], ['seo.alt_mid', 'seo.alt_high', 'The medium alt-text share cannot be above the high one.'],
                  ['seo.load_fast', 'seo.load_ok', 'The fast limit cannot be slower than the acceptable limit.']] as [$lo, $hi, $why]) {
            if ($now($lo) > $now($hi)) { $xerr[array_key_exists($hi, $values) ? $hi : $lo] = $why; }
        }
        if (!in_array($now('content_ai.default_tone'), (array)$now('content_ai.tones_enabled'), true)) { $xerr[array_key_exists('content_ai.tones_enabled', $values) ? 'content_ai.tones_enabled' : 'content_ai.default_tone'] = 'The default tone must be one of the enabled tones.'; }
        if ($xerr) { return $fail(400, 'Some values conflict; nothing was saved.', $xerr); }
        $effects = []; $clears = [];
        foreach (array_keys($values) as $k) {
            if (!self::def($k)['danger']) { continue; }
            foreach (self::def($k)['danger_effects'] as $e) { $effects[] = $e; }
            foreach (self::DANGER_CLEARS[$k] ?? [] as $c) {
                if (array_key_exists($c, $values)) { continue; }            // a new secret arrives together with the new address: keep it
                if (self::envLocked($c)) { return $fail(409, self::def($c)['label'] . ' is set by ' . self::def($c)['env'] . ' on the server and would stay attached to the new address. Change or remove that variable together with this address.'); }
                if ((string)Config::get($c) !== '') { $clears[] = $c; }      // from Settings OR the config file: either way it must stop applying
            }
        }
        $effects = array_values(array_unique($effects)); $clears = array_values(array_unique($clears));
        if ($effects && !$confirm) { return $fail(409, 'This change has side effects and needs confirmation.', ['code' => 'confirm_required', 'effects' => $effects]); }
        return ['status' => 200, 'message' => 'ok', 'errors' => [], 'values' => $values, 'effects' => $effects, 'clears' => $clears, 'secrets' => $secrets];
    }

    private static function mailReady(callable $now): bool
    {
        if ((string)$now('mail.from') === '') { return false; }
        return $now('mail.driver') === 'postal' ? ((string)$now('mail.postal_url') !== '' && (string)$now('mail.postal_key') !== '') : (string)$now('mail.host') !== '';
    }

    /** Write a prepared batch in one transaction, audit it, and make it effective. @return array{changed:string[],cleared:string[]} */
    public static function commit(array $prepared, int $userId): array
    {
        $db = Database::getInstance(); $t = $db->t('settings');
        $old = []; foreach ($prepared['values'] as $k => $_) { $old[$k] = Config::get($k); }
        $cleared = [];
        $db->transaction(function (Database $db) use ($prepared, $userId, $t, &$cleared): void {
            foreach ($prepared['values'] as $k => $v) {
                $secret = self::def($k)['secret'];
                $db->query("INSERT INTO `$t` (skey, svalue, is_secret, updated_by) VALUES (:k, :v, :s, :u) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), is_secret = VALUES(is_secret), updated_by = VALUES(updated_by)",
                    ['k' => $k, 'v' => $secret ? Crypto::encrypt((string)$v, "setting:$k") : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 's' => $secret ? 1 : 0, 'u' => $userId]);
            }
            // An explicit "cleared" marker (empty secret row), not a delete: a copy of the secret in the config file must stop applying too.
            foreach ($prepared['clears'] as $c) {
                $db->query("INSERT INTO `$t` (skey, svalue, is_secret, updated_by) VALUES (:k, '', 1, :u) ON DUPLICATE KEY UPDATE svalue = '', is_secret = 1, updated_by = VALUES(updated_by)", ['k' => $c, 'u' => $userId]);
                $cleared[] = $c;
            }
        });
        Config::refreshSettings();
        $fmt = static fn (mixed $v): string => mb_substr(is_string($v) ? $v : (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 120);
        foreach ($prepared['values'] as $k => $v) {
            Audit::log('setting_changed', $userId, '', self::def($k)['secret'] ? "$k: changed" : "$k: " . $fmt($old[$k]) . ' -> ' . $fmt($v));
            if (self::def($k)['danger'] || self::def($k)['group'] === 'security') { Alerts::notify('setting_changed', "Setting $k was changed by an administrator.", 'warning', $k); }
        }
        foreach ($cleared as $c) { Audit::log('setting_cleared', $userId, '', "$c: removed (integration address changed)"); }
        return ['changed' => array_keys($prepared['values']), 'cleared' => $cleared];
    }

    /** Remove a saved value (the setting falls back to the config file, then the built-in default). */
    public static function reset(string $key, int $userId): bool
    {
        if (self::def($key) === null) { return false; }
        $db = Database::getInstance();
        $n = $db->query('DELETE FROM `' . $db->t('settings') . '` WHERE skey = :k', ['k' => $key])->rowCount();
        Config::refreshSettings();
        if ($n > 0) { Audit::log('setting_reset', $userId, '', $key); }
        return true;
    }

    /** Copy the config-file value of $key into saved (encrypted if secret) storage. @throws \RuntimeException when there is nothing to copy */
    public static function promote(string $key, int $userId): void
    {
        $d = self::def($key) ?? throw new \RuntimeException('Unknown setting');
        $fv = Config::fileValue($key);
        if (!Config::fileHas($key) || $fv === '' || $fv === null || in_array($key, Config::savedKeys(), true)) { throw new \RuntimeException('There is no config-file value to move.'); }
        if ($d['secret'] && !Crypto::configured()) { throw new \RuntimeException('Set app_key first.'); }
        $p = ['status' => 200, 'message' => 'ok', 'errors' => [], 'values' => [$key => self::coerce($key, Config::fileValue($key))], 'effects' => [], 'clears' => [], 'secrets' => []];
        self::commit($p, $userId);
    }
}

