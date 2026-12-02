# Hosting Access Releases 3–9 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (or subagent-driven-development). Steps use checkbox syntax. **One release at a time; the owner approves between releases.**

**Goal:** Use the cPanel access Sitewright already has (Namecheap cPanel token, Spaceship access token) to publish more files, read logs and status, and show host facts per site.

**Architecture:** Every release rides on the existing layer: `CpanelClient::forAccount($account)` (`call`=GET, `post`, `api2`), `HostingFiles::target($siteId)` (signs in, finds the docroot, saves the reads), and the saved-read columns on `sites` / `hosting_accounts`. Reads are summarised and stored as small JSON; writes use the preview, read-back, `hosting_changes` log and undo flow built for robots.txt.

**Tech Stack:** PHP 8.1+, no composer. Tests: `tests/docker/run.sh 8.3|8.1 [filter]`, `cd tests/js && node --test`.

**Spec:** `docs/superpowers/specs/2026-12-01-hosting-access-design.md`

## Global Constraints

- No secrets, host names, addresses, account names or paths of real accounts in git, logs or error messages (the repo is public).
- Never store raw log lines, visitor IPs or email addresses; store counts and summaries only.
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

## Release 5: Disk and bandwidth use

- [ ] **Step 1: Probe** `Quota::get_quota_info` (UAPI), `Bandwidth::query` / `StatsBar::get_stats` (display=diskusage|bandwidthusage); record fields.
- [ ] **Step 2: Failing tests** `test_usage_percent_of_limit`, `test_unlimited_reads_as_null_not_zero`, `test_usage_is_per_account_and_labelled_so` (shared by all sites on the account).
- [ ] **Step 3: Implement** `usage` reader in `HostingFacts`; store used, limit, percent, month.
- [ ] **Step 4: UI** one line per site with "shared across N sites" when the account has several. Flag at 85%.
- [ ] **Step 5: Suites, deploy, commit.** Test file `tests/89_hosting_facts_usage.php`.

## Release 6: PHP error log (summary only)

- [ ] **Step 1: Probe** `Fileman::get_file_content` on `error_log` in the docroot and in `~/logs`; size, encoding, and whether `Fileman::list_files` shows it. Cap read size (last 64 KB if the host offers a range, else skip files over 1 MB).
- [ ] **Step 2: Failing tests** `test_errors_grouped_by_message_with_counts`, `test_paths_and_ips_are_stripped_before_saving`, `test_huge_log_is_capped`, `test_no_log_file_says_none_found`.
- [ ] **Step 3: Implement** `errors` reader: group by normalised message (file paths reduced to the file name, numbers collapsed), keep the top 10 with count and last-seen time.
- [ ] **Step 4: UI** a short table, "Fatal / Warning / Notice" counts first.
- [ ] **Step 5: Suites, deploy, commit.** Test `tests/90_hosting_facts_errors.php`.

## Release 7: Access logs (summary only)

Known blocker: the monthly archives are `.gz` and `get_file_content` rejects binary.

- [ ] **Step 1: Probe** for a way to read them: `Fileman::get_file_content` on the current un-gzipped domlog if the host exposes one; otherwise the cPanel file download endpoint `/cpsessN/download?file=...` through `CpanelClient` (new `download(string $path, int $maxBytes): string`). Record which works on each host type.
- [ ] **Step 2: Failing tests** with a small gzip fixture: `test_gunzip_capped_at_5mb`, `test_counts_requests_status_classes_top_paths_bots`, `test_bot_user_agents_grouped_never_ips`, `test_404_paths_top_20`, `test_ungzippable_file_gives_plain_message`.
- [ ] **Step 3: Implement** `CpanelClient::download` (GET, size-capped stream) and the `logs` reader: requests per day, status class counts, top 20 paths, top 20 404 paths, AI-crawler hits using the existing crawler list (grep `GPTBot` in `core/`). Save only the aggregate.
- [ ] **Step 4: UI** a small table plus "404s worth redirecting" linking to the existing redirects feature.
- [ ] **Step 5: Suites, deploy, commit.** Test `tests/91_hosting_facts_logs.php`.

## Release 8: Backups list, cron jobs, email accounts (read only)

One release because each is one small reader and one table row.

- [ ] **Step 1: Probe** `Backup::list_backups`, `Cron::list_cron`, `Email::list_pops` (names only); record fields. If a function is missing, that block says "not offered by this host".
- [ ] **Step 2: Failing tests** `test_backups_newest_first_with_age`, `test_cron_lists_schedule_and_command_without_arguments_that_look_like_secrets`, `test_email_keeps_counts_per_domain_never_addresses`, one per block for the missing-function message.
- [ ] **Step 3: Implement** the three readers. Cron commands: keep schedule plus the first word only (arguments may hold secrets). Email: keep the address count and per-domain counts only, not the addresses (they are personal data).
- [ ] **Step 4: UI** three collapsed blocks under "From your host".
- [ ] **Step 5: Suites, deploy, commit.** Test `tests/92_hosting_facts_misc.php`.

## Release 9: Install Sitewright's certificates on cPanel hosts (BUILT early as release 4c: HostingCerts, migration 058)

Depends on release 4. Uses `SSL::install_ssl` with the existing `Certificates` output; follows the full preview/confirm/undo flow (undo = reinstall previous cert is not possible; so the preview states "no undo, the old certificate is kept in the log"). Detailed plan written after release 4 shows the real field names.

## Self-review

- Spec coverage: logs, certs, robots.txt and more (user's list) are covered by releases 3–9; DNS at the host and SSH for the private host stay in the design doc as later stages.
- Every release starts with a live probe because field names are unconfirmed; fixtures come from it.
- Interfaces: `HostingFacts::read/saved` are defined in release 4 and reused by 5–8; `HostedFiles` only in release 3.
