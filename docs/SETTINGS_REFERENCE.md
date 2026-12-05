# Settings reference

Generated from the settings registry by `php bin/settings-doc.php`; do not edit by hand. Everything here can be changed on the **Settings** page (admins only).
Precedence: environment variable > saved in Settings > `config/config.php` > built-in default. A setting with an environment variable is locked while that variable is set.

## Mail & alerts

How Sitewright sends e-mail and who it alerts.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Mail method | `mail.driver` | smtp | smtp / postal | `SW_MAIL_DRIVER` | Postal HTTP API, or a generic SMTP server. |
| Postal address | `mail.postal_url` | (empty) | url | `SW_MAIL_POSTAL_URL` | The https address of your Postal server. Changing it clears the stored API key. Needs confirmation: Clears the stored Postal API key; enter it again. |
| Postal API key | `mail.postal_key` | (secret) | secret | `SW_MAIL_POSTAL_KEY` | The server API key from Postal (Credentials, type API). Secret: write-only, stored encrypted. |
| SMTP server | `mail.host` | (empty) | string | `SW_MAIL_HOST` | Only used when the mail method is SMTP. Changing it clears the stored SMTP password. Needs confirmation: Clears the stored SMTP password; enter it again. |
| SMTP port | `mail.port` | 587 | 1 to 65535 | `SW_MAIL_PORT` | Usually 587 (STARTTLS) or 465 (TLS). Needs confirmation: Clears the stored SMTP password; enter it again. |
| SMTP encryption | `mail.encryption` | starttls | starttls / tls / none | `SW_MAIL_ENCRYPTION` | starttls, tls or none. Needs confirmation: Clears the stored SMTP password; enter it again. |
| SMTP username | `mail.username` | (empty) | string | `SW_MAIL_USERNAME` | Login for the SMTP server (blank if it needs none). |
| SMTP password | `mail.password` | (secret) | secret | `SW_MAIL_PASSWORD` | Stored encrypted; never shown again. Secret: write-only, stored encrypted. |
| Check the mail server certificate | `mail.verify_tls` | on | bool | `SW_MAIL_VERIFY_TLS` | Leave on unless your SMTP server uses a certificate you cannot install. |
| From address | `mail.from` | (empty) | email | `SW_MAIL_FROM` | Must be on a domain verified in Postal / allowed by your SMTP server. |
| From name | `mail.from_name` | Sitewright |  to 100 | `SW_MAIL_FROM_NAME` | The sender name recipients see. |
| Mail timeout | `mail.timeout` | 10 | 1 to 60 seconds |  | How long to wait for the mail server. |
| Send alerts to | `alerts.email_to` | (empty) | email_list | `SW_ALERT_EMAIL_TO` | E-mail addresses that receive alerts (needs mail set up). |
| Teams webhook | `alerts.teams_webhook` | (secret) | secret | `SW_ALERT_TEAMS_WEBHOOK` | Microsoft Teams Workflows webhook address (not tested yet). Secret: write-only, stored encrypted. |
| Telegram bot token | `alerts.telegram_token` | (secret) | secret | `SW_ALERT_TELEGRAM_TOKEN` | Not tested yet. Secret: write-only, stored encrypted. |
| Telegram chat id | `alerts.telegram_chat_id` | (empty) | string | `SW_ALERT_TELEGRAM_CHAT_ID` | Not tested yet. |
| Failed sign-ins before an alert | `alerts.login_failures` | 10 | 1 to 1000 |  | Alert when this many sign-ins fail within 10 minutes. |

## Alert controls

How many alerts and e-mails you get: which events, where they go, how often, when to stay quiet, and one daily summary.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Weekly summary day | `digest.weekly_day` | mon | off / mon / tue / wed / thu / fri / sat / sun |  | One message a week with how every site is doing (watched pages, latest audit, missing pages, certificate and domain dates, updates waiting). "off" turns it off. It goes through the same channels and quiet hours as other alerts. |
| Weekly summary time | `digest.weekly_time` | 08:00 | string |  | Local time (see Time zone below), as HH:MM. |
| Send immediately | `alerts.events` | account_changed, account_deleted, gsc_sync_failed, job_failed, login_failures, mfa_disabled, mfa_reset, server_error, setting_changed, site_sync_failed, user_created, audit_new_issues, cert_expiring, cert_issue_failed, cert_problem, cert_target_stale, domain_expiring, forum_problem, traffic_drop, php_outdated, updates_waiting, health_down, health_recovered, watch_down, watch_recovered, watch_regression, weekly_summary | account_changed / account_deleted / audit_new_issues / cert_expiring / cert_issue_failed / cert_issued / cert_problem / cert_target_stale / cloudflare_review / domain_expiring / forum_problem / traffic_drop / gsc_sync_failed / health_down / health_recovered / host_problem / job_failed / login_failures / mfa_disabled / mfa_reset / php_outdated / server_error / setting_changed / site_sync_failed / updates_waiting / user_created / watch_down / watch_recovered / watch_regression / weekly_summary |  | Alerts for these events go out the moment they happen. An event that is in none of the three lists (immediately, batches, daily digest) is never sent, but it is still recorded under Alert history. |
| Send together in batches | `alerts.events_batch` | (empty) | account_changed / account_deleted / audit_new_issues / cert_expiring / cert_issue_failed / cert_issued / cert_problem / cert_target_stale / cloudflare_review / domain_expiring / forum_problem / traffic_drop / gsc_sync_failed / health_down / health_recovered / host_problem / job_failed / login_failures / mfa_disabled / mfa_reset / php_outdated / server_error / setting_changed / site_sync_failed / updates_waiting / user_created / watch_down / watch_recovered / watch_regression / weekly_summary |  | Events listed here are collected and sent as ONE message every "Batch window". Good for things that happen in bursts, such as failed jobs. |
| Send once a day (digest) | `alerts.events_digest` | (empty) | account_changed / account_deleted / audit_new_issues / cert_expiring / cert_issue_failed / cert_issued / cert_problem / cert_target_stale / cloudflare_review / domain_expiring / forum_problem / traffic_drop / gsc_sync_failed / health_down / health_recovered / host_problem / job_failed / login_failures / mfa_disabled / mfa_reset / php_outdated / server_error / setting_changed / site_sync_failed / updates_waiting / user_created / watch_down / watch_recovered / watch_regression / weekly_summary |  | Events listed here are collected and sent as one summary at the digest time. Good for things that are only nice to know. |
| Where errors go | `alerts.channels_error` | email, teams, telegram | email / teams / telegram |  | email, teams and/or telegram (each must be set up under Mail & alerts). Leave empty to send no error alerts anywhere. |
| Where warnings go | `alerts.channels_warning` | email, teams, telegram | email / teams / telegram |  | For example: only teams, so e-mail is kept for errors. |
| Where notices go | `alerts.channels_info` | email, teams, telegram | email / teams / telegram |  | Recoveries and other good-to-know messages. |
| At most this many alerts an hour, per channel | `alerts.max_per_hour` | 30 | 0 to 1000 alerts |  | Extra alerts are not lost: they wait and go out together in the next batch. 0 means no limit. |
| Batch window | `alerts.batch_minutes` | 15 | 1 to 1440 minutes |  | How long collected alerts wait before they are sent together. |
| Daily digest time | `alerts.digest_time` | 08:00 | string |  | Local time (see Time zone below), as HH:MM. Nothing is sent when there is nothing to say. |
| Quiet hours start | `alerts.quiet_start` | (empty) | string |  | HH:MM local time. Leave both quiet-hours fields empty for no quiet hours. In quiet hours only errors are sent (if allowed below); everything else waits and is sent together when quiet hours end. |
| Quiet hours end | `alerts.quiet_end` | (empty) | string |  | HH:MM local time. A start later than the end means overnight (22:00 to 07:00). |
| Let errors through in quiet hours | `alerts.quiet_breakthrough` | on | bool |  | On: an error (for example a site down) is still sent at night. Off: even errors wait. |
| Hold back repeats of the same alert for | `alerts.cooldown` | 300 | 0 to 86400 seconds |  | The same event about the same page or site is sent at most once in this time (86400 seconds = 24 hours). It does not limit DIFFERENT alerts: use the hourly limit, batches and quiet hours for that. Down/recovered alerts are never held back, because they only fire when something changes. |
| Different hold-back for some events | `alerts.cooldowns` | (empty) | list |  | One per line as event=seconds, for example job_failed=3600. 0 means that event is never held back. |
| Time zone for quiet hours and the digest | `display.timezone` | UTC | a long list (Africa/Abidjan / Africa/Accra / Africa/Addis_Ababa ...); it depends on the PHP build, so it is not printed here |  | The time zone of the times above. Stored times everywhere else stay in UTC. |

## Security

Sign-in limits, session lengths and rate limits.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Session length when idle | `session.idle_timeout` | 1800 | 300 to 86400 seconds |  | Sign out after this much inactivity. Needs confirmation: Changes how long everyone stays signed in. |
| Keep me signed in for | `session.remember_days` | 30 | 0 to 90 days | `SW_SESSION_REMEMBER_DAYS` | People who tick "Keep me signed in" on the sign-in page stay signed in on that browser this many days (the clock restarts each time they come back). 0 turns the option off. Changing it affects new sign-ins; existing remembered devices follow the new length at their next visit. Each person can forget their devices on My Account. |
| Longest session | `session.absolute_timeout` | 28800 | 900 to 2592000 seconds |  | Sign out after this long, however active. Needs confirmation: Changes how long everyone stays signed in. |
| Require two-step verification for administrators | `security.require_mfa` | off | bool | `SW_REQUIRE_MFA` | Administrators without it can only reach My Account until they set it up. You must have it on yourself first. Break-glass: SW_REQUIRE_MFA=false on the server. Needs confirmation: Other administrators without two-step verification are limited to My Account until they enrol. |
| Failed sign-ins per account | `limits.login_attempts` | 5 | 3 to 100 |  | Wrong passwords allowed per account in the window below. Needs confirmation: Strict sign-in limits apply to everyone and let anyone lock an account by guessing. |
| Failed sign-ins per address | `limits.login_ip_attempts` | 30 | 10 to 1000 |  | Wrong passwords allowed from one IP address in the window below. Needs confirmation: Strict sign-in limits apply to everyone behind the same address, including you. |
| Sign-in limit window | `limits.login_window` | 900 | 60 to 86400 seconds |  | How long failed sign-ins are counted. Needs confirmation: A long window keeps people locked out for longer. |
| Heavy actions per minute | `limits.expensive_per_min` | 10 | 1 to 600 |  | Analyses, crawls and AI requests allowed per user per minute. |

## Integrations

Gemini, Google, geocoding and what the server may fetch.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Measure Core Web Vitals (Google PageSpeed) | `pagespeed.enabled` | off | bool | `SW_PAGESPEED_ENABLED` | Off by default. When on, the address of a page you measure is sent to Google PageSpeed Insights, which loads the page itself. Only public addresses are sent. |
| PageSpeed API key | `pagespeed.api_key` | (secret) | secret | `SW_PAGESPEED_KEY` | Not needed when a Google service account is added (Settings, Google): its Google Cloud project supplies the quota, so enable the PageSpeed Insights API there. Otherwise needed in practice: without a key Google answers from a shared free quota that is almost always used up (tested). Create a free key in the Google Cloud console (enable the PageSpeed Insights API). Stored encrypted and sent in a request header, never in the address. Secret: write-only, stored encrypted. |
| Measure as | `pagespeed.strategy` | mobile | mobile / desktop |  | Mobile is what Google ranks by; desktop is the other view. |
| Gemini API key | `gemini.api_key` | (secret) | secret | `SW_GEMINI_API_KEY` | Content AI uses templates when this is empty. Secret: write-only, stored encrypted. |
| Gemini model | `gemini.model` | gemini-3.6-flash | string | `SW_GEMINI_MODEL` | For example gemini-3.6-flash. |
| Azure OpenAI endpoint | `azure.endpoint` | (empty) | string | `SW_AZURE_ENDPOINT` | Used to write suggested photo titles, descriptions and tags for a Piwigo gallery. The photo and its album and tag names are sent to this Azure resource, only when you press "Suggest" on the Sites page. Copy it from the deployment page in Azure AI Foundry; it ends in openai.azure.com, cognitiveservices.azure.com or services.ai.azure.com; the path after the host name, such as /openai/v1/responses in Foundry sample code, is ignored |
| Azure deployment name | `azure.deployment` | (empty) | string | `SW_AZURE_DEPLOYMENT` | The name you gave the deployment in Azure, of a model that can look at pictures (for example gpt-4o). |
| Azure key | `azure.api_key` | (secret) | secret | `SW_AZURE_API_KEY` | One of the two keys on the Azure resource (Keys and Endpoint). Stored encrypted and sent in a request header; never shown again. Secret: write-only, stored encrypted. |
| Cloudflare: addresses that skip security | `cloudflare.skip_ips` | (empty) | string | `SW_CLOUDFLARE_SKIP_IPS` | Your own IP addresses (an office, a home line, your servers), separated by commas or spaces, IPv4 or IPv6, a range like 203.0.113.0/24 allowed (not a wide one). The Cloudflare panel can add a rule that lets these addresses skip Cloudflare's firewall, bot and rate-limit protections and the login challenge on a zone. Only addresses that are yours: anyone on them skips the protections. |
| Cloudflare: HSTS length | `cloudflare.hsts_months` | 6 | 1 to 24 months |  | How long browsers keep using https only after the HSTS fix is applied (the fix is only ever applied when you press it and confirm). |
| Cloudflare: HSTS covers subdomains | `cloudflare.hsts_subdomains` | off | bool |  | Off is the safe choice: only the site itself is forced to https. Turn on only when every subdomain works on https. |
| Cloudflare: minimum TLS version | `cloudflare.min_tls` | 1.2 | 1.2 / 1.3 |  | What the "Refuse old TLS" fix sets. 1.2 works for every browser still in use. |
| Cloudflare: more paths for the login shield | `cloudflare.shield_extra_paths` | (empty) | list |  | One per line, for every site: a path (for example /members/login) that the login and admin challenge also covers, on top of the platform's own login and admin addresses. Only used when the shield fix is applied or applied again. |
| Cloudflare: refresh a site's settings every | `cloudflare.refresh_hours` | 6 | 0 to 168 hours |  | Hours between reads of each site's Cloudflare settings (DNS, rules, security, email, AI crawlers). The Cloudflare page and the checks use this saved copy, so they load fast. 0 turns the timer off; the Refresh button always works. Needs the Cloudflare token for changes. |
| Cloudflare: extra DMARC report address | `cloudflare.dmarc_rua` | (empty) | list |  | One e-mail address per line that should also receive DMARC reports, besides Cloudflare's own. Sitewright adds them to the domain's DMARC record when you press the fix for it (never on its own). When a domain's record already names a report address, the "reports cannot arrive" finding is not shown. An address on another domain needs that domain to publish a small authorization record before receivers send reports. |
| Scheduled gallery text: photos per run | `piwigo.batch_size` | 25 | 5 to 50 | `SW_PIWIGO_BATCH_SIZE` | When you approve suggestions to be applied on a schedule, this many photos are written to the gallery each run (through the Sitewright plugin when it is paired, otherwise through the API key). |
| Scheduled gallery text: minutes between runs | `piwigo.batch_minutes` | 10 | 1 to 1440 minutes | `SW_PIWIGO_BATCH_MINUTES` | How long to wait between two runs of approved suggestions for the same gallery. |
| Azure API version | `azure.api_version` | v1 | string | `SW_AZURE_API_VERSION` | Leave as v1 (current Foundry and Azure OpenAI resources). Only if Azure refuses it, enter a dated version such as 2025-04-01-preview to use the older route. |
| Cloudflare token for changes | `cloudflare.write_token` | (secret) | secret | `SW_CLOUDFLARE_WRITE_TOKEN` | A separate Cloudflare API token that is allowed to change settings and rules (Zone Read, Zone Settings Edit, Zone WAF Edit, Cache Rules Edit, Cache Purge, and Bot Management Edit for the AI bot and managed robots.txt checks on the Robots.txt page), limited to the zones you choose. The read-only tokens for traffic and DNS are not used for changes. Sitewright only uses it when you press a Cloudflare fix on a finding, after showing exactly what it will change. Stored encrypted; never shown again. Secret: write-only, stored encrypted. |
| Voice for photo descriptions | `piwigo_ai.voice` | Describe plainly what the photo shows: the subject, the setting and the light. Be factual and neutral, in the third person. No jokes, opinions, drama or commentary, and no first person. |  to 600 |  | Tells the model how to write. The default asks for a plain, factual description of what is shown. Add what you like (words to avoid, places you shoot). It is told never to invent names, places or dates. |
| Look up places from photo GPS | `piwigo_ai.geocode` | off | off / osm | `SW_PIWIGO_AI_GEOCODE` | off: GPS positions are never sent anywhere. osm: for a photo with a GPS position, the position (rounded to about 100 m, nothing else) is sent to OpenStreetMap's free Nominatim service to get a place name such as "Lamar Valley, Park County, Wyoming", which is given to the model so each photo is worded for where it was really taken (more exact than the album's location). Answers are kept, at most one request a second. |
| Photo size sent to the model | `piwigo_ai.picture_size` | xlarge | medium / large / xlarge / xxlarge | `SW_PIWIGO_AI_PICTURE` | Which copy of the photo is sent to your Azure resource: medium (about 800 px), large, xlarge (about 1650 px, the default) or xxlarge. A bigger copy lets the model read a placard, label or number on the subject; it also costs more per photo. The gallery must have that size (Piwigo, Configuration, Photo sizes); if it does not, the next smaller one is used. |
| How closely the model looks | `piwigo_ai.detail` | high | high / auto / low | `SW_PIWIGO_AI_DETAIL` | high reads small text and fine detail (more tokens per photo), auto lets Azure choose, low is cheapest and cannot read text. |
| Photos per "Suggest" run | `piwigo_ai.batch` | 20 | 1 to 50 photos |  | How many photos get a suggestion each time you press Suggest. Each photo is one Azure request. |
| Look up coordinates for new locations | `enable_geocoding` | off | bool | `SW_ENABLE_GEOCODING` | Sends the address to OpenStreetMap Nominatim when a location has no coordinates. |
| Contact in the crawler User-Agent | `contact` | (empty) |  to 200 | `SW_CONTACT` | Shown to the sites Sitewright fetches (a URL or e-mail). |
| Google OAuth client id | `google.client_id` | (empty) | string | `SW_GOOGLE_CLIENT_ID` | For Search Console. |
| Google OAuth client secret | `google.client_secret` | (secret) | secret | `SW_GOOGLE_CLIENT_SECRET` | Stored encrypted; never shown again. Secret: write-only, stored encrypted. |
| Google redirect address | `google.redirect_uri` | (empty) | url | `SW_GOOGLE_REDIRECT_URI` | Must match the authorized redirect URI in Google Cloud. Changing it clears the client secret. Needs confirmation: Clears the stored Google client secret; enter it again. |
| Only fetch these sites | `fetch.allow_hosts` | (empty) | list | `SW_FETCH_ALLOW_HOSTS` | When not empty, Sitewright fetches only these host names. Narrows what is allowed; never widens it. |
| Never fetch these sites | `fetch.block_hosts` | (empty) | list | `SW_FETCH_BLOCK_HOSTS` | Host names Sitewright refuses to fetch. |
| Connect timeout | `fetch.connect_timeout` | 5 | 1 to 30 seconds |  | How long to wait to open a connection to a site. |
| Request timeout | `fetch.timeout` | 15 | 2 to 60 seconds |  | Total time for one fetch. |
| Name lookup timeout | `fetch.dns_timeout` | 2 | 1 to 10 seconds |  | How long to wait for a host name to resolve. |
| Largest page | `fetch.max_html_bytes` | 5242880 | 65536 to 33554432 bytes |  | Pages bigger than this are cut off. |
| Largest image | `fetch.max_image_bytes` | 10485760 | 65536 to 52428800 bytes |  | Images bigger than this are skipped. |
| Redirects followed | `fetch.max_redirects` | 5 | 0 to 10 |  | How many redirects to follow before giving up. |

## Crawling & jobs

How much a crawl or image batch may do, and how often sites sync.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Skip links that do something | `crawl.skip_action_links` | on | bool |  | Share buttons, add-to-cart and wishlist links, comment reply links, log-out and the WordPress sign-in, admin and cron addresses are not pages, so audits and sitemaps do not follow or report them. Turn off only to see exactly what such links do. |
| Pages every audit leaves out | `crawl.exclude_patterns` | (empty) | list |  | One per line, for every site. A path with its query, starting with / (or * for anything first), where * stands for anything: for example */lang=* leaves out every language variant of a Piwigo page. These pages are not crawled and not reported. Each site can add its own on the Site Audit page. |
| Skip checkout links | `crawl.skip_checkout_links` | on | bool |  | WooCommerce sends an empty-cart visitor from /checkout/ to /cart/, so a "Checkout" menu link looks like a redirected link on every page. On: audits and sitemaps do not follow or report /checkout/ (and anything under it). Turn off if you want checkout reviewed like any other page. |
| Most pages per crawl | `limits.max_pages` | 500 | 1 to 5000 |  | Upper limit; a crawl can ask for fewer. |
| Longest crawl | `limits.crawl_seconds` | 120 | 10 to 900 seconds |  | A crawl stops after this long and keeps what it found. |
| Pause between pages | `limits.crawl_delay_ms` | 200 | 0 to 5000 milliseconds |  | Be polite to the site you crawl. |
| Most images per analysis | `limits.bulk_images` | 50 | 1 to 200 |  | Images beyond this are not analysed. |
| Most rows per import | `limits.import_rows` | 5000 | 100 to 100000 |  | Larger CSV files are refused. |
| Background jobs per user | `limits.jobs_per_user` | 5 | 1 to 50 |  | Queued plus running jobs one user may have, for one-off actions such as a crawl or an image check. Work that is meant to wait in line (site audits, "run on all sites", reading a site) is not counted here. |
| Jobs waiting in line | `limits.waiting_jobs` | 1000 | 10 to 20000 |  | Site audits, bulk runs and site reads can be queued without a per-user limit, because only a few run at a time and the rest wait their turn. This is the most that may wait in total. |
| Declare a job stuck after | `limits.job_stale_seconds` | 600 | 60 to 7200 seconds |  | A job whose worker stopped reporting is re-queued after this long. |
| Discourse check interval | `sites.discourse_minutes` | 60 | 10 to 1440 minutes |  | How often connected Discourse forums are read (version, plugins, themes, problems). Each check makes a handful of read-only requests to the forum. |
| Piwigo check interval | `sites.piwigo_minutes` | 60 | 10 to 1440 minutes |  | How often connected Piwigo galleries are read (version, update flags, plugins, counts). Each check makes a handful of read-only requests to the gallery. |
| Site sync interval | `sites.sync_minutes` | 10 | 1 to 1440 minutes |  | How often connected WordPress sites are synced. |
| Re-read site details every | `sites.profile_days` | 7 | 0 to 90 days |  | How often each site's public pages (home page, robots.txt, sitemap) are read again for the setup guide. 0 turns the schedule off; you can still press "Read the site again". Choices you made are never overwritten. |
| Refresh approved site details every | `sites.remote_hours` | 6 | 1 to 168 hours |  | How often the details a WordPress site's owner has approved (page list, search titles, redirects, counts) are read again. Sync itself still runs on its own interval; this only limits the heavier reads. |
| Check certificates and domains every | `sites.expiry_hours` | 24 | 1 to 168 hours |  | How often each site's HTTPS certificate and domain registration date are read. Warnings go out at 30, 14, 7, 3 and 1 days before, and when it has run out. |
| Look up domain expiry dates | `sites.rdap_enabled` | on | bool |  | On: the domain name of each site is sent to the public registration service (RDAP) of its registry, and to IANA once a week for the list of registries, to read when the domain expires. Off: only certificates are checked. No page content or secrets are sent. |

## Data & logging

How long records are kept and how much is logged.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Scan my SSH servers once a day | `ssh.daily_scan` | on | bool |  | On: once a day every connected server is scanned with all six checks (services, web sites, folders, PHP, databases, ports) and the result is saved, so the history builds up by itself and a manual Scan shows what changed. Needs the current sitewright-ro on the server. Off: only the Scan button saves. |
| Hide e-mail addresses in server container logs | `ssh.logs_hide_emails` | off | bool |  | Off by default: the log of a container on one of your own servers is shown as it is. On: anything that looks like an e-mail address is shown as [email]. The log is read when you press the button and is not stored. |
| Keep raw copies of host logs for | `hosting.raw_days` | 30 | 1 to 365 days |  | The last raw copy of a site's PHP error log and access log read from its host is kept so it can be shown and downloaded by administrators. Email addresses are removed first. Older copies are deleted automatically. |
| Keep 404 entries | `retention_days_404` | 90 | 1 to 3650 days |  | Older entries are deleted automatically. |
| Keep audit log entries | `retention_days_audit` | 365 | 1 to 3650 days |  | Older entries are deleted automatically. |
| Keep finished jobs | `limits.job_retention_days` | 14 | 1 to 365 days |  | Finished and failed jobs older than this are deleted. |
| Log detail | `log.level` | info | debug / info / warn / error | `SW_LOG_LEVEL` | debug, info, warn or error. |
| Log every request | `log.requests` | on | bool |  | One line per request (path without query string). |

## Certificates

Certificates from Let's Encrypt: test or real, the contact address, and when to renew.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Certificate service | `acme.environment` | staging | staging / production |  | "staging" makes test certificates that browsers do not trust, so you can try everything without limits. "production" makes real ones. When you switch to production, every certificate is made again with the real service. Needs confirmation: Every managed certificate is issued again with the real service. Servers that fetch them pick up the new ones. |
| Contact address | `acme.email` | (empty) | string |  | Let's Encrypt may write here if a certificate is about to expire without renewing. Used when the account is first created; leave empty to give none. |
| Renew this many days before expiry | `acme.renew_days` | 30 | 7 to 60 days |  | Let's Encrypt certificates last 90 days; 30 leaves time to retry if something goes wrong. |
| Wait after adding the DNS record | `acme.dns_wait_seconds` | 30 | 0 to 300 seconds |  | How long to wait before asking the certificate service to look for the record. Cloudflare is usually ready within seconds. |

## Content AI

Which tones and content types are offered, and how the model is asked to write.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Default tone | `content_ai.default_tone` | professional | professional / casual / friendly / formal |  | Used when a request does not name a tone. Must be one of the enabled tones. |
| Tones offered | `content_ai.tones_enabled` | professional, casual, friendly, formal | professional / casual / friendly / formal |  | One per line: professional, casual, friendly, formal. At least one. |
| Content types offered | `content_ai.types_enabled` | paragraph, title, meta_description, heading, conclusion | paragraph / title / meta_description / heading / conclusion |  | One per line: paragraph, title, meta_description, heading, conclusion. At least one. |
| Creativity (temperature) | `content_ai.temperature` | 0.7 | 0 to 2 |  | Higher is more varied, lower is more predictable. 0 to 2. |
| Longest answer | `content_ai.max_tokens` | 2048 | 256 to 8192 tokens |  | Upper limit on the length of a generated text. |

## Images, sitemaps & redirects

Defaults for new sitemap rows, redirect rules and the image size check, and which 404 paths to ignore.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Image size that counts as optimized | `image.optimal_bytes` | 200000 | 10000 to 10000000 bytes |  | Images smaller than this are marked optimized. |
| Longest good alt text | `image.alt_max_length` | 125 | 20 to 500 characters |  | Shown in the image tips. |
| Default sitemap priority | `sitemap.default_priority` | 0.5 | 0 to 1 |  | For rows added without one (0 to 1). |
| Default sitemap change frequency | `sitemap.default_changefreq` | weekly | always / hourly / daily / weekly / monthly / yearly / never |  | For rows added without one. |
| Pages per crawl by default | `sitemap.default_max_pages` | 100 | 1 to 5000 |  | A crawl can ask for fewer or more; the server limit under Crawling & jobs still applies. |
| Default redirect type | `redirects.default_type` | 301 | 301 / 302 / 307 / 308 / 410 / 451 |  | For rules added without one. |
| Ignore updates for these plugins | `updates.ignore_plugins` | (empty) | list |  | One plugin folder name per line, for example backuply-pro (the folder under wp-content/plugins). A waiting update for a plugin listed here is not counted, shown or alerted about, which suits a plugin whose update is stuck or that you maintain by hand. Needs the Sitewright plugin 1.3.1 or newer on the site (older versions only send a count, so nothing can be ignored). |
| Leave these addresses out of traffic numbers | `traffic.exclude_ips` | (empty) | list |  | One address or range per line (for example 203.0.113.7 or 203.0.113.0/24): the address Sitewright's own requests come from (your office or home address). Requests from them are left out of the access-log summaries, the missing pages added to the 404 Log and the Cloudflare numbers on the Traffic page (single addresses only for Cloudflare; a range works for the logs). When you change the list the last 30 days are read again. Google Analytics and the WordPress plugin keep their own counts, which Sitewright cannot filter. |
| Ignore these 404 paths | `monitor.ignore_patterns` | (empty) | list |  | One per line. Start with / and use * as a wildcard (for example /wp-json/*). Matching 404s are not recorded, whether added by hand or pulled from a site. |

## Dashboard & analytics

The date window and the cards shown on the dashboard.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Smallest search opportunity | `search.min_impressions` | 100 | 1 to 100000 impressions |  | Queries with fewer impressions than this over the last 28 days are not listed as opportunities. |
| "Striking distance" starts at position | `search.striking_from` | 8 | 2 to 50 |  | A query ranking from this position down to the next setting is listed as within reach of page one. |
| "Striking distance" ends at position | `search.striking_to` | 20 | 3 to 100 |  | See above. |
| Dashboard date window | `dashboard.window_days` | 30 | 7 to 365 days |  | The dashboard and analytics look back this many days. |
| Cards shown, in order | `dashboard.cards` | seo, keywords, impressions, clicks | seo / keywords / impressions / clicks |  | One per line: seo, keywords, impressions, clicks. At least one. |

## Users & alerts

Defaults for new accounts and which events send an alert.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Default role for new users | `users.default_role` | viewer | viewer / editor / admin |  | Used when an administrator creates a user without choosing a role. |
| Invitation link lifetime | `users.invite_days` | 7 | 1 to 30 days |  | How long an invitation e-mail link works. |
| Password reset link lifetime | `users.reset_minutes` | 60 | 5 to 1440 minutes |  | How long a reset e-mail link works. |

## Monitoring

How often watched pages are checked, and when a change or an outage becomes an alert.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Most watched pages | `watch.max_items` | 100 | 1 to 1000 |  | Pages that can be on the watchlist at once. |
| Checks started per minute | `watch.max_per_tick` | 5 | 1 to 50 |  | Scheduled checks begin at most this many per minute, and never two at once on the same site, so a long list is spread out. |
| Score drop that raises an alert | `watch.score_drop` | 10 | 1 to 100 points |  | Alert when a watched page scores at least this many points lower than at its previous check. |
| Failed checks before a page is "down" | `watch.down_after` | 2 | 1 to 10 |  | A page that cannot be fetched this many times in a row is reported down (once), and again when it recovers. |
| Recheck a failing page after | `watch.retry_minutes` | 15 | 5 to 1440 minutes |  | A page that failed is checked again after this long instead of waiting for its normal interval. |
| Keep watch history for | `watch.retention_days` | 365 | 7 to 3650 days |  | Scheduled analyses older than this are deleted. Manual analyses are kept. |
| Read traffic every | `traffic.sync_minutes` | 60 | 15 to 1440 minutes |  | How often each linked site's traffic is read from Cloudflare (a few requests per site). The newest days are re-read each time because Cloudflare is still finishing them. |
| Alert when traffic falls by | `traffic.drop_percent` | 50 | 0 to 100 percent |  | Alert when the last 7 full days have this many percent fewer requests than the 7 days before (once a week per site). 0 turns it off. Needs at least 14 days of history. |
| Ignore traffic drops below | `traffic.drop_min_requests` | 700 | 0 to 100000000 requests |  | A site whose earlier week had fewer requests than this is too small for a percentage to mean anything, so no alert is sent for it. |
| Alert when server errors reach | `traffic.error_percent` | 2 | 0 to 100 percent |  | Alert when this many percent of a site's requests yesterday were answered with a server error (5xx), once a day per site, from Cloudflare. The same check also alerts when "not found" (404) answers suddenly triple. 0 turns both off. Days with fewer than 200 requests are ignored. |
| Keep top pages and referrers for | `traffic.keep_days` | 400 | 30 to 3650 days |  | Daily totals are kept for ever (they are tiny); the day-by-day lists of top pages and referrers older than this are deleted. |
| Site audits at once | `audit.max_concurrent` | 5 | 1 to 20 |  | At most this many site audits run at the same time; the rest wait their turn in the order they were started, and the audit page shows each one's place in line. Running that many needs that many workers (see the Administrator guide: extra workers); with one worker, audits run one after another regardless. |
| Pages per site audit | `audit.max_pages` | 200 | 1 to 500 |  | An audit stops after this many pages (and never exceeds the crawl page limit). |
| Longest site audit | `audit.max_seconds` | 600 | 60 to 1800 seconds |  | The crawl of the pages stops after this long and reports what it found. The checks that follow it (pages asked again, canonical targets, images, PageSpeed, outside links) can add up to about 13 more minutes. |
| Thin page below | `audit.thin_words` | 200 | 20 to 2000 words |  | Pages with fewer words than this are reported as thin content. |
| External links to check | `audit.external_links_max` | 50 | 0 to 500 |  | How many different outside links an audit tests for 404/410 (one request each). 0 turns the check off. |
| Sitemap URLs to check | `audit.sitemap_urls_max` | 2000 | 0 to 50000 |  | How many addresses from the site's XML sitemap an audit reads and compares with the pages it crawled. 0 turns the sitemap check off. |
| Repeat audits every | `audit.repeat_days` | 0 | 0 to 90 days |  | Audit every site automatically this often, one site per minute at most. 0 means only when you start one. |
| Heavy page above | `audit.html_max_kb` | 500 | 50 to 5000 KB |  | A page whose HTML is larger than this is reported as heavy (slow to download and parse). |
| Lazy-loading check from | `audit.lazy_min_images` | 6 | 1 to 100 images |  | Report a page when at least this many images after the first two do not use loading="lazy". |
| Large image above | `audit.image_max_kb` | 300 | 20 to 10000 KB |  | An image file bigger than this is reported as too large (slow to load). Only images an audit samples are checked. |
| Images to check per audit | `audit.image_checks_max` | 60 | 0 to 500 |  | How many different images an audit asks the server about (one small request each) to find oversized files. 0 turns the check off. |
| Pages measured for Core Web Vitals | `audit.psi_pages` | 3 | 0 to 10 |  | When PageSpeed measurements are on (Settings, Integrations), an audit measures the start page and the weakest pages up to this number. 0 leaves Core Web Vitals out of audits. |
| Audits kept per site | `audit.keep` | 10 | 1 to 100 |  | Older audits (with their pages and issues) are deleted. |
| Web Vitals on watched pages every | `pagespeed.watch_days` | 7 | 1 to 90 days |  | Watched pages that have Web Vitals switched on are measured this often (one measurement per page per period). |
| Failed health checks in a row before "down" | `health.bad_checks` | 3 | 1 to 10 |  | The health check runs every minute. It reports a problem only after this many bad minutes in a row, so a restart or a blip does not alert. |

## SEO scoring

What counts as a good title, description, speed and content, and how many points each check is worth. The score is the sum of the points, capped at 100.

| Setting | Key | Default | Allowed | Environment variable | Notes |
|---|---|---|---|---|---|
| Shortest good title | `seo.title_min` | 30 | 1 to 200 characters |  | A title shorter than this is not judged optimal. |
| Longest good title | `seo.title_max` | 60 | 1 to 300 characters |  | A title longer than this is not judged optimal. |
| Shortest good description | `seo.meta_min` | 120 | 1 to 400 characters |  | Meta description lower bound. |
| Longest good description | `seo.meta_max` | 160 | 1 to 600 characters |  | Meta description upper bound. |
| Words for a "good" page | `seo.words_good` | 300 | 1 to 20000 words |  | Pages with at least this many words earn the first content points. |
| Words for a "great" page | `seo.words_great` | 1000 | 1 to 50000 words |  | Pages with at least this many words earn the second content points. |
| Images with alt text: high | `seo.alt_high` | 90 | 1 to 100 percent |  | At or above this share of images with alt text earns the most image points. |
| Images with alt text: medium | `seo.alt_mid` | 50 | 1 to 100 percent |  | At or above this share earns the middle image points. |
| Fast page fetch | `seo.load_fast` | 3 | 0 to 60 seconds |  | Faster than this earns the most speed points. |
| Acceptable page fetch | `seo.load_ok` | 5 | 0 to 120 seconds |  | Faster than this earns the middle speed points. |
| Internal links needed | `seo.internal_min` | 5 | 0 to 1000 links |  | A page needs MORE than this many internal links to earn the link points. |
| Points: Title present | `seo.w.title_present` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Title length good | `seo.w.title_ok` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Description present | `seo.w.meta_present` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Description length good | `seo.w.meta_ok` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Exactly one main heading | `seo.w.h1` | 10 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Alt text on most images | `seo.w.alt_high` | 15 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Alt text on many images | `seo.w.alt_mid` | 10 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Alt text on some images | `seo.w.alt_low` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Fast page fetch | `seo.w.load_fast` | 15 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Acceptable page fetch | `seo.w.load_ok` | 10 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Slow page fetch | `seo.w.load_slow` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Mobile viewport tag | `seo.w.viewport` | 10 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Served over HTTPS | `seo.w.https` | 10 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Structured data present | `seo.w.schema` | 10 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Enough internal links | `seo.w.internal` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Has external links | `seo.w.external` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Enough words | `seo.w.words_good` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |
| Points: Plenty of words | `seo.w.words_great` | 5 | 0 to 100 points |  | Points added to the score when this check passes. |

## Set on the server only (read-only in the app)

These cannot be changed from the Settings page: they are needed to start the app, or they control the request guard.

* `db.host`
* `db.port`
* `db.name`
* `db.user`
* `db.pass`
* `db.prefix`
* `app_key`
* `base_url`
* `allowed_hosts`
* `trusted_proxies`
* `debug`
* `hsts`
* `fetch.allow_ports`
* `fetch.dev_allow_cidrs`
* `gemini.endpoint`
* `session.secure`
* `session.name`
* `limits.body_bytes`
* `log.file`
* `acme.directory`
