# Hosting Access Releases 3–9 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (or subagent-driven-development). Steps use checkbox syntax. **One release at a time; the owner approves between releases.**

**Goal:** Use the cPanel access Sitewright already has (Namecheap cPanel token, Spaceship access token) to publish more files, read logs and status, and show host facts per site.

**Architecture:** Every release rides on the existing layer: `CpanelClient::forAccount($account)` (`call`=GET, `post`, `api2`), `HostingFiles::target($siteId)` (signs in, finds the docroot, saves the reads), and the saved-read columns on `sites` / `hosting_accounts`. Reads are summarised and stored as small JSON; writes use the preview, read-back, `hosting_changes` log and undo flow built for robots.txt.

**Tech Stack:** PHP 8.1+, no composer. Tests: `tests/docker/run.sh 8.3|8.1 [filter]`, `cd tests/js && node --test`.

**Spec:** `docs/superpowers/specs/2026-12-01-hosting-access-design.md`

## Global Constraints

- No secrets, host names, addresses, account names or paths of real accounts in git, logs or error messages (the repo is public).
- Summaries are the default and are what the pages show first. **Owner decision (2026-12-02):** a raw copy of a log is also kept so it can be read and downloaded: administrators only, size-capped, kept for a number of days the owner can change (default 30, then deleted), listed in docs/NETWORK_AND_PRIVACY.md. Email addresses are never stored (counts only).
- Anything that writes follows: preview, confirm, write, read back, log in `hosting_changes` + Audit, undo only while unchanged.
- Everything that reads saves a copy with a time (same pattern as `saveDomains` / `saveDocroot`).
- Unknown cPanel result fields are never assumed: each release starts with a live probe (scratch script, not committed) whose real field names go into the fixtures.
- Older cPanel versions lack some UAPI functions (no `trash_file`): each function used needs a fallback or a clear "this host does not offer it" message.
- One migration per release at most, numbered after 056.
- Short action-first copy; user-changeable settings.

## Review Focus

- Host lacks the function (older cPanel): message says so, nothing breaks.
- Result is empty, huge or binary: capped and summarised, never dumped into the page.
- Two sites share one account: reads are per site where the host allows, never mixed up.
- Spaceship session expires mid-release: one sign-in retry, then a plain message.
- A write that changes nothing (same content): no change-log row, no write.

## File map (all releases)

- `core/HostingFiles.php`: generalise `writeLogged` callers to any file name (release 3).
- `core/HostingFacts.php` (new): one reader per fact (logs, errors, SSL, usage, backups, cron, email); each returns a small array and saves it via `HostingAccounts::saveFact($siteId, $kind, $data)`.
- `core/HostingController.php`: one `facts` action.
- `config/routes.php`: `GET/POST /api/sites/{id}/hosting/facts/{kind}`.
- Migration 057 (release 4 or first to need it): `site_hosting_facts(site_id, kind, data_json, read_at, PRIMARY KEY(site_id, kind))`. Releases 4–9 share it, so no later migrations.
- `public/assets/js/app.js`, `style.css`: a "From your host" card on the site page, one block per fact.
- Tests: `tests/NN_hosting_*.php`, one file per release; fakes in the style of tests 81–86.

---

## Release 3: Publish llms.txt and security.txt

Smallest step: same path as robots.txt, new file names.

**Files:** Modify `core/RobotsManager.php` (or a new `core/HostedFiles.php` if that file is already large), `public/assets/js/app.js`, docs. Test: `tests/87_hosting_files_publish.php`.

**Interfaces:**
- Consumes: `HostingFiles::target(int $siteId): array`, `HostingFiles::writeLogged(int $siteId, array $t, string $file, array $before, string $text, array $user): void`, `HostingFiles::revert(int $siteId, string $file, array $user): string`.
- Produces: `HostedFiles::apply(int $siteId, string $file, array $user): array` and `HostedFiles::preview(int $siteId, string $file): array` where `$file` is one of `llms.txt`, `.well-known/security.txt`.

- [ ] **Step 1: Probe.** Scratch script: `Fileman::list_files` on the docroot for an existing `.well-known`; does `save_file_content` create a missing sub-folder? Expected: it does not. Note the answer.
- [ ] **Step 2: Failing tests.** `test_preview_llms_uses_site_generator`, `test_apply_writes_and_reads_back`, `test_security_txt_creates_well_known_folder_via_api2_mkdir` (if the probe says it is needed), `test_undo_trashes_file_it_created`, `test_apply_refuses_when_file_changed_since_preview`. Run: all FAIL.
- [ ] **Step 3: Implement `HostedFiles`** using the existing llms.txt text generator (grep `llms` in `core/`) and a security.txt template (Contact, Expires one year out, Canonical) from site settings; write through `writeLogged`.
- [ ] **Step 4: UI.** On the existing "Publish" area of each page, one button per file with the preview diff, same confirm text as robots.txt.
- [ ] **Step 5: Run the full suites (8.3 and 8.1) and JS tests. Expected: 0 fail.**
- [ ] **Step 6: Deploy, publish security.txt to one real site, read it back publicly, undo. Commit.**

## Release 4: Certificate status (read only)

**Files:** Create `core/HostingFacts.php` (`ssl` reader), migration `057_site_hosting_facts`, test `tests/88_hosting_facts_ssl.php`.

**Interfaces:**
- Produces: `HostingFacts::read(int $siteId, string $kind): array` returning `['kind','data','read_at']`; `kind` in `ssl|logs|errors|usage|backups|cron|email`. `HostingFacts::saved(int $siteId): array` keyed by kind.

- [ ] **Step 1: Probe** `SSL::installed_hosts` and `SSL::list_certs` live; record real field names (domains, issuer, not_after, self-signed).
- [ ] **Step 2: Failing tests** with a fixture built from the probe: `test_ssl_reports_days_left_per_domain`, `test_ssl_flags_expiring_under_21_days`, `test_ssl_missing_function_gives_plain_message`.
- [ ] **Step 3: Implement** reader and the migration; save through `saveFact`.
- [ ] **Step 4: UI** "Certificate: expires in N days (issuer)" with a red flag under 21 days; feeds the existing site health summary if one exists.
- [ ] **Step 5: Suites, deploy, press Read on one site. Commit.**

(Release 9 later adds installing the certificates Sitewright already issues; out of scope here.)

## Release 5: Disk and bandwidth use, and where it goes

**Owner decision:** not just how much, but where it is used (which site, which folder, which domain).

- [ ] **Step 1: Probe** `Quota::get_quota_info`; per-domain bandwidth (`Bandwidth::query`, API 2 `Stats`/`StatsBar`, whichever the host offers); per-folder disk use (cPanel's Disk Usage data, or sizes of each top-level folder in the account's home from `Fileman::list_files` with sizes, or API 2 `Fileman::getdiskinfo`). Record real fields and which hosts offer which.
- [ ] **Step 2: Failing tests** `test_usage_percent_of_limit`, `test_unlimited_reads_as_null_not_zero`, `test_disk_rows_are_matched_to_sites_by_saved_docroot`, `test_unmatched_folders_are_listed_as_other`, `test_bandwidth_rows_are_matched_to_sites_by_domain`, `test_account_totals_say_shared_across_n_sites`.
- [ ] **Step 3: Implement** `usage` reader: account totals (used, limit, percent, month) plus top 15 rows of disk by folder and bandwidth by domain, each row tied to a Sitewright site when its folder equals a saved docroot or its domain equals a site's; others labelled by folder or domain.
- [ ] **Step 4: UI** a table under From your host: Where | Disk | Bandwidth | Share of account; flag at 85% of the account limit, and a row over a third of the account's disk.
- [ ] **Step 5: Suites, deploy, commit.** Test `tests/91_hosting_facts_usage.php`.

## Release 6: PHP error log

**Owner decision:** summary by default; a raw copy is kept and can be shown in an easier-to-read form.

- [ ] **Step 1: Probe** `Fileman::get_file_content` on `error_log` in the docroot and in `~/logs`; size, encoding, range support. Cap the read (last 256 KB, or skip files over 5 MB and say so).
- [ ] **Step 2: Failing tests** `test_errors_grouped_by_message_with_counts`, `test_raw_copy_kept_capped_and_expired_after_retention_days`, `test_raw_copy_is_admin_only`, `test_readable_view_parses_time_level_file_line_message`, `test_no_log_file_says_none_found`.
- [ ] **Step 3: Implement** `errors` reader (summary: top 10 messages with count, level, last seen) and a raw-copy store (`site_hosting_raw(site_id, kind, body_gz, taken_at, bytes)`, migration 059, shared with release 7); a worker tick deletes copies older than the retention setting (Settings: default 30 days).
- [ ] **Step 4: UI** summary table; "Show the log" opens a readable table (time, level, file:line, message; filters by level and text); "Download raw" gives the copy as it was read.
- [ ] **Step 5: Suites, deploy, commit.** Test `tests/92_hosting_facts_errors.php`.

## Release 7: Access logs

**Owner decision:** same as release 6: summary first, raw copy kept and readable, download available.

Known blocker: the monthly archives are `.gz` and `get_file_content` rejects binary.

- [ ] **Step 1: Probe** for a way to read them: the cPanel file download endpoint (`/cpsessN/download?file=...`) through `CpanelClient` (new `download(string $path, int $maxBytes): string`) or the un-gzipped current domlog. Record which works on each host type.
- [ ] **Step 2: Failing tests** with a small gzip fixture: `test_gunzip_capped_at_5mb`, `test_counts_requests_status_classes_top_paths_bots`, `test_bot_user_agents_grouped_in_the_summary`, `test_404_paths_top_20`, `test_readable_view_parses_combined_log_format`, `test_raw_copy_expires`, `test_ungzippable_file_gives_plain_message`.
- [ ] **Step 3: Implement** `CpanelClient::download` and the `logs` reader: summary (requests per day, status classes, top 20 paths, top 20 404s, AI-crawler hits using the existing crawler list); the raw copy goes in `site_hosting_raw` (compressed, capped at 5 MB per site and kind).
- [ ] **Step 4: UI** summary, "404s worth redirecting" (links to Redirect Rules), "Show the log" readable table (time, status, method, path, address, crawler name; filters), "Download raw".
- [ ] **Step 5: Suites, deploy, commit.** Test `tests/93_hosting_facts_logs.php`. Add the raw-copy rows to NETWORK_AND_PRIVACY.md and ADMIN_GUIDE.md.

## Release 8: Backups list, cron jobs, email accounts (read only)

One release because each is one small reader and one table row.

- [ ] **Step 1: Probe** `Backup::list_backups`, `Cron::list_cron`, `Email::list_pops` (names only); record fields. If a function is missing, that block says "not offered by this host".
- [ ] **Step 2: Failing tests** `test_backups_newest_first_with_age`, `test_cron_lists_schedule_and_command_without_arguments_that_look_like_secrets`, `test_email_keeps_counts_per_domain_never_addresses`, one per block for the missing-function message.
- [ ] **Step 3: Implement** the three readers. Cron commands: keep schedule plus the first word only (arguments may hold secrets). Email: keep the address count and per-domain counts only, not the addresses (they are personal data).
- [ ] **Step 4: UI** three collapsed blocks under "From your host".
- [ ] **Step 5: Suites, deploy, commit.** Test `tests/94_hosting_facts_misc.php`.

## Release 9: Install Sitewright's certificates on cPanel hosts (BUILT early as release 4c: HostingCerts, migration 058)

Depends on release 4. Uses `SSL::install_ssl` with the existing `Certificates` output; follows the full preview/confirm/undo flow (undo = reinstall previous cert is not possible; so the preview states "no undo, the old certificate is kept in the log"). Detailed plan written after release 4 shows the real field names.

## Self-review

- Spec coverage: logs, certs, robots.txt and more (user's list) are covered by releases 3–9; DNS at the host and SSH for the private host stay in the design doc as later stages.
- Every release starts with a live probe because field names are unconfirmed; fixtures come from it.
- Interfaces: `HostingFacts::read/saved` are defined in release 4 and reused by 5–8; `HostedFiles` only in release 3.

## Added after release 4c

- **Strict switch** (next): a button on the certificate card, shown when the host certificate is valid and on the host and Cloudflare is in Full, that previews and, only on an explicit confirm, sets the zone's SSL mode to Full (strict) through the existing Cloudflare setting editor (preview, stale-edit refusal, log, undo).
- **SSH for the private server** (LLP, ghostinator.co): host key pinned, system `ssh`/`sftp`; then the same file publishing, certificate install and log reading there.

## Release 5 probe results (2026-12-03, both cPanel-family hosts)

- Account totals: `Quota::get_quota_info` (megabytes_used, limit 0 = unlimited, inodes used/limit) and `Fileman::getdiskinfo` (spaceused, spacelimit) work on both. `ResourceUsage::get_usages` also works (adds database disk use).
- Bandwidth by domain: `Stats::get_bandwidth` works on both: rows of domain, protocol (http, smtp, ftp, imap, pop3), month_start, bytes, about 130 to 330 rows. On Spaceship the domain is an internal hash name, so it needs the same mapping through `DomainInfo::domains_data` / `SSL::installed_hosts` domains as the certificate work. `Bandwidth::query` fails on the host's own SQLite file; do not use it.
- Disk by folder: no UAPI call gives a folder total (`DiskUsage` does not exist, `Fileman::list_files` shows 4096 for a directory). It needs a bounded walk with `list_files` summing file sizes, so it must have a call budget and say "partial" when cut off. Site 1 has 282,000 files, so a full walk is not acceptable.
- `Stats::list_sites` and the web stats need webalizer or analog, which these hosts lack; `LogManager::list_logs` does not exist (releases 6 and 7 need their own probe).

## Release 7 probe results (2026-12-03)

- `~/access-logs` is a dead link on both host types. The monthly archives are `~/logs/<site>-<Mon>-<YYYY>.gz` (http) and `<site>-ssl_log-<Mon>-<YYYY>.gz`; Spaceship names them after the internal host name. Only the ssl_log files are Combined Log Format with real traffic (the others are ftp logs).
- `Fileman::viewfile` and `get_file_content` cannot return a gzip file (they send JSON/HTML).
- The control panel download address (`/download?skipencode=1&file=<full path>`) returns the gzip on Spaceship (session cookie). On a cPanel account that uses an API token it answers 403: no read-only route exists there. `Fileman::fileop` extract would write temp files on the host, so it is not used.
- Archives can be several members joined; the reader decodes all of them with a cap.

## Release 8 probe results (2026-12-03)

- `Backup::list_backups` and API 2 `Backups::listfullbackups` answer empty on both hosts; real backups sit in home folders such as `softaculous_backups`, so those are listed instead.
- UAPI `Cron` module fails to load on both hosts; API 2 `Cron::listcron` works (fields minute, hour, day, month, weekday, command).
- `Email::list_pops` works (field `email`); `list_domains` does not exist. Built as one reader and one button, fact kind `account`, test `94_hosting_account_info.php` (no new sections, per the owner's rule).
