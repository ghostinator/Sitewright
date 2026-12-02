# Hosting access: cPanel, then SSH (design, draft for the owner's approval)

Status: APPROVED by the owner on 2026-12-02 (with one addition: several sites can share one cPanel account, so accounts are separate records that sites are tied to). Releases 1 and 2 are built (Spaceship works through its cPanel access token, with a sign-in flow that follows Spaceship's own page). Generic on purpose: the repository is public, so no host names, addresses, accounts or secrets appear here or in any commit.

## Intent
Sitewright already reads and changes what a site has at Cloudflare. The owner wants the same for the host behind the site: **read logs, publish files such as robots.txt, renew certificates, and more**, from one place, with the same safety habits (separate credential, preview, log with the old value, undo, read first).

## What the owner told us
- Most sites are on shared cPanel hosting at two providers, and the owner has cPanel API tokens for both.
- A few sites are on the owner's own server, with SSH access and no cPanel.
- First wishes: reading logs, renewing certificates, publishing robots.txt, "and more".

## Goals
- Per-site hosting access that works on both kinds of host.
- Publish robots.txt (later llms.txt, security.txt) to hosts with no plugin, with a preview and undo.
- Read access logs and turn them into numbers the site's pages can use (crawlers, status codes, 404s, slow or failing URLs). Never keep raw lines.
- Show certificate status on the host and renew where the host's own renewal is missing or failing.
- Reuse the Cloudflare console's safety model unchanged.

## Non-goals and anti-goals
- No free-form shell or file manager in the UI. Fixed operations only, each with its own checks.
- No new PHP libraries. The app stays dependency-free.
- No secrets, host names or addresses in the repository, logs or error messages.
- No automatic writes: every change is previewed and applied by an administrator pressing a button, except renewals the owner switches on.
- Not replacing the host's own AutoSSL or certbot where they work.

## Approaches considered
| | Approach | Trade-off |
|---|---|---|
| A | **cPanel API (UAPI) with a token** for files, logs, SSL and DNS | Plain HTTPS, no dependency, fits the Cloudflare pattern. Only on hosts that have cPanel. |
| B | **SSH/SFTP through the server's own `ssh` and `sftp` programs** (no PHP library) | Works on any host with key login. Needs the OpenSSH client on the Sitewright server, a pinned host key, and a tight path limit. |
| C | A small agent installed on each host | Most to install and maintain; the plugins already do this per CMS. Rejected. |

**Chosen (owner's answer to the question):** A first, because most sites are on cPanel; B second, for the owner's own server.

## Design

### Hosting accounts
A **hosting account** is one set of credentials (a cPanel account with its API token, or an SSH login with a key) that one or more sites use (a cPanel account serves several domains). Settings, Integrations gets a Hosting block: add an account, test it, link sites to it. Secrets are stored encrypted with the app key like the Cloudflare tokens and are never returned by the API. A site shows its hosting block on the Sites page beside Cloudflare.

### Stage 1: cPanel (token)
Read: the document root of the site's domain, files by path inside it, the list of access and error logs, SSL certificates and their expiry, whether AutoSSL is on, and the DNS zone.
Write: one file at a time inside the document root (robots.txt first). Each write shows a diff, is refused if the file changed since it was shown, keeps the old content in the change log, and can be undone while the file still says what Sitewright wrote.
Fixed path limit: only the document root of a domain linked to the site; never `..`, never dotfiles such as `.htaccess` unless a later release adds a checked editor for it.

### Logs
Logs are read in chunks on a schedule the owner sets, summarised in memory (counts by status class, by crawler family including AI crawlers, top 404 and 5xx URLs, requests per day) and discarded. Only the summaries are stored, for a retention the owner sets (default 90 days). Visitor addresses and full user agents are never stored. Logged in `docs/NETWORK_AND_PRIVACY.md`.
Uses: the existing Traffic and 404 pages, and reviewer rules (an AI crawler hitting a site that disallows it, a spike of 5xx, a URL set that 404s after a change).

### Certificates
First check what the host already does: if AutoSSL (or certbot) is healthy, Sitewright only shows status and warns before expiry. Sitewright's own renewal (ACME, proving control with a file at `/.well-known/acme-challenge/` written through the host access, or a DNS record where DNS is editable) is a later release for hosts where the host's renewal fails or is absent. Sites behind Cloudflare's proxy get their public certificate from Cloudflare; the host's certificate matters for the origin only (strict mode).

### Stage 2: SSH on the owner's own server
Sitewright calls the system `ssh` and `sftp` programs with an argument list (never a shell string), one key per hosting account, stored encrypted and written to a mode-0600 temporary file for the call. The server's host key is pinned: the first connection shows the fingerprint and an administrator confirms it; a later change refuses to connect. Operations are the same fixed set as stage 1 (read a file, write a file with diff and undo, list and read logs) plus certificate status through the server's own tools, all inside a path limit set per account. The key should be an unprivileged login with access only to the site folders.

### Safety model (same as Cloudflare)
Preview before apply; stale refusal; typed confirmation for anything that removes; every change in a `hosting_changes` log with before and after, plus the Audit log; undo from the Sites page; the credential for changes is separate from the read-only one where the host allows it; no live writes in tests (fakes only).

## Release order, owner approval between each
1. Hosting accounts, the cPanel connection test, and read-only status (document root, certificates, logs list).
2. Publish robots.txt through cPanel (diff, stale refusal, log, undo). llms.txt and security.txt follow the same path.
3. Log summaries, the Traffic and 404 views, and the first reviewer rules.
4. SSH accounts: host-key pinning, the same read and publish operations on the owner's own server.
5. Install the certificates Sitewright already issues (the Certificates page) into cPanel hosts, and read certificate status from the host (its `SSL::installed_hosts` call exists, but its result fields were not confirmed in release 1, so none are assumed).
6. DNS at the host (cPanel zone editor and similar) reusing the DNS editor's checks.

## Calls I made (the owner can overrule)
- Hosting accounts are separate from sites because one cPanel account serves several domains.
- Logs are summarised and discarded; raw lines and addresses are never stored.
- No `.htaccess` editing in the first releases: a bad rule takes a site offline.
- ACME comes late because most cPanel hosts renew certificates themselves.
- Namecheap-style DNS-only hosts are left out unless a site needs them (none of the owner's sites do).

## Left to the builder
Table layout for accounts and changes, exact UAPI calls and their permission names (to be confirmed against the provider's documentation per release; **no endpoint is assumed here**), the log parser, the Settings screens, and the tests (fakes only).
