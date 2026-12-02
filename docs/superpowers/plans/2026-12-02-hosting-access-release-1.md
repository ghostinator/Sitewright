# Hosting access, release 1: accounts, cPanel connection, read-only status

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (inline). Steps use checkbox syntax.

**Goal:** An administrator adds a cPanel account (host, user, token), tests it, ties any number of sites to it, and sees for each site its document root and certificate status read from cPanel. Read only: nothing is written to a host in this release.

**Architecture:** `HostingAccounts` (records, encrypted token, links), `CpanelClient` (one UAPI call over the existing SafeHttpClient), `HostingStatus` (what a site shows). A new "Hosting" page lists accounts and the sites tied to each. Same patterns as the Cloudflare classes (fakeWeb tests, admin-only routes, ResponseException for refusals).

**Tech Stack:** PHP 8.1+, MariaDB, vanilla JS, no new dependencies.

**Spec:** `docs/superpowers/specs/2026-12-01-hosting-access-design.md` (approved 2026-12-02, with the owner's note: several sites can share one cPanel account, so accounts are separate records and sites link to them).

## Global Constraints
- Public repo: no host names, addresses, accounts or secrets in code, tests, docs or commit messages. Tests use `host.example` and fake tokens.
- The token is stored with `Crypto::encrypt($token, 'hosting:' . $id)` and is never returned by any endpoint or written to a log or error message.
- Requests go through `SafeHttpClient` (no private addresses, no redirects). cPanel's port 2083 must be allowed for these calls only, not added to the global `fetch.allow_ports`.
- Authorization header format (cPanel docs, "How to Use cPanel API Tokens"): `Authorization: cpanel USERNAME:TOKEN`; calls are `https://HOST:2083/execute/Module/function?param=value`.
- Confirmed against api.docs.cpanel.net: `DomainInfo::domains_data` (every domain with its `documentroot`) and `DomainInfo::single_domain_data`. **Not yet confirmed: the certificate function and its fields** — Outcome: `SSL::installed_hosts` exists but its result fields could not be confirmed, so certificate status stays out of this release (Sitewright's own check already covers expiry).
- Admin-only routes. A refusal is a sentence. Tests use fakes only; no live host is contacted.
- Existing `Certificates` class already issues Let's Encrypt certificates (DNS-proven, pulled by a server script). Release 5 of the design therefore becomes "install those certificates into cPanel hosts", not a second ACME client. Nothing in this release touches certificates beyond status.

## Review Focus
- A token with a wrong shape, a host that is private or has a path, or a second account for the same host and user: refused with a sentence.
- Deleting an account that sites still use: refused until the sites are unlinked.
- cPanel answering `status: 0` with errors, or HTML (a login page): reported as "cPanel did not accept the token", never as success.
- A site whose domain is not on the linked account: shown as "this domain is not on that cPanel account", not as an error.
- The token never appears in any response, log line, audit entry or exception text.

---

### Task 1: Accounts and links
**Files:** Create `database/migrations/053_hosting_accounts.sql`, `core/HostingAccounts.php`, `tests/cases/80_hosting_accounts.php`.
**Interfaces:** Produces `HostingAccounts::save(array $in, ?int $id, array $user): array`, `list(): array` (each with `sites` = names and ids of linked sites, `has_token`), `delete(int $id, array $user)`, `link(int $siteId, ?int $accountId, array $user)`, `token(int $id): string` (internal use only), `forSite(int $siteId): ?array`.
- [ ] Migration: table `{{prefix}}hosting_accounts` (id, name VARCHAR(100), kind VARCHAR(10) DEFAULT 'cpanel', host VARCHAR(190), port SMALLINT UNSIGNED DEFAULT 2083, username VARCHAR(100), secret_enc TEXT, last_test_at DATETIME NULL, last_test_ok TINYINT NULL, last_test_note VARCHAR(255) NOT NULL DEFAULT '', created_at), unique key (host, username); `ALTER TABLE sites ADD COLUMN hosting_account_id BIGINT UNSIGNED NULL`.
- [ ] Test first (names, assertions): `save refuses a bad host (private address, path, scheme) and a short or spaced token`; `save keeps the old token when the field is empty on edit`; `list never contains the token or its ciphertext, only has_token`; `link ties several sites to one account and forSite returns it`; `delete is refused while sites are linked and works after unlinking`; `the same host and user cannot be added twice`. Run: expect FAIL.
- [ ] Implement. Host validated as a hostname or public IP literal (no scheme, path, port); port 2083 or 443 only; audit-log every add, change, delete and link (no secret in the detail).
- [ ] Run `tests/docker/run.sh 8.3 80_`: PASS. Commit.

### Task 2: The cPanel client
**Files:** Create `core/CpanelClient.php`, `tests/cases/81_cpanel_client.php`.
**Interfaces:** Produces `CpanelClient::forAccount(array $account): self`, `call(string $module, string $function, array $params = []): array` (the decoded `result.data`), throwing `CpanelException` with a sentence.
- [ ] Test first with `fakeWeb` (exact URLs): `sends the cpanel authorization header and a GET to /execute/Module/function`; `a 401 or 403 says the token was not accepted`; `status 0 with errors reports the first error, shortened`; `an HTML answer is reported as not a cPanel answer`; `a timeout or refused connection is a sentence, not a stack trace`; `the token never appears in an exception message`. Expect FAIL.
- [ ] Implement over SafeHttpClient with a per-call config allowing the account's port (443 or 2083); `follow` false; body limit 4 MB; timeout 25 s.
- [ ] Run: PASS. Commit.

### Task 3: Connection test and site status
**Files:** Create `core/HostingStatus.php`, `tests/cases/82_hosting_status.php`; modify `core/HostingAccounts.php` (a `test(int $id)` that stores the result).
**Interfaces:** Produces `HostingAccounts::test(int $id): array{ok:bool,note:string,domains:int}`, `HostingStatus::forSite(int $siteId): array{account:?string,domain_found:bool,docroot:?string,certificate:?array,note:string}`.
- [ ] Read the cPanel UAPI documentation page for listing installed certificates; record the function name and fields used in a code comment. If unconfirmed, omit `certificate` (null) and say so in the ledger and the final report.
- [ ] Test first: `the test calls DomainInfo::domains_data and stores ok and the domain count`; `a refused token stores ok 0 with the sentence`; `forSite finds the site's host among main, addon and sub domains and returns its document root`; `a domain not on the account gives domain_found false with a note`; `a site with no account returns account null`; `certificate expiry and issuer come back when the certificate call answers (fake)`. Expect FAIL.
- [ ] Implement; matching is on the site's host, with and without `www.`, case-insensitive.
- [ ] Run: PASS. Commit.

### Task 4: Routes, the Hosting page, the Sites block
**Files:** Create `core/HostingController.php`, `tests/cases/83_hosting_routes.php`; modify `config/routes.php`, `public/index.php` (menu label), `public/assets/js/app.js`, `public/assets/css/style.css`, `tests/js/render.test.js`, `tests/cases/71_cloudflare_fixes.php` only if the route-count test breaks.
**Interfaces:** Consumes Tasks 1 to 3. Routes (all admin): `GET /api/hosting`, `POST /api/hosting` (add or edit, `id` optional), `POST /api/hosting/{id}/test`, `POST /api/hosting/{id}/delete`, `POST /api/sites/{id}/hosting` (`account_id` or null), `GET /api/sites/{id}/hosting` (HostingStatus).
- [ ] Route test first: each route exists, is admin-only, and no response contains the token. Expect FAIL.
- [ ] Implement the controller; the Hosting page shows accounts as cards (name, host, last test, linked sites with a Remove-link button), an add and edit form (token is a password field, empty on edit means keep), Test and Delete buttons, and a "Tie a site to this account" selector. Each tied site has a *Where is it?* button (one call to the host on demand, so the page never calls cPanel for every site): its document root, or a note.
- [ ] JS test: the page renders the account card with linked sites, never renders a token value, escapes hostile names.
- [ ] Run the full PHP suite on 8.3 and 8.1 and the JS tests: all PASS. Commit.

### Task 5: Docs and deploy
**Files:** Modify `docs/ADMIN_GUIDE.md`, `docs/NETWORK_AND_PRIVACY.md`, `docs/superpowers/specs/2026-12-01-hosting-access-design.md`.
- [ ] Admin guide: how to create a cPanel API token (read-only is enough for this release), add the account, test it, tie sites. Network doc: a row for the cPanel calls (when: Test, page load of a site's hosting status; what is sent: the token to the host the owner entered, on port 2083; what is stored: test result only).
- [ ] Spec: release 5 reads "install the certificates Sitewright already issues into cPanel hosts"; release 1 status "built".
- [ ] Deploy with the scratchpad deploy script (a migration applies); healthcheck; push. Report with the caveats: nothing tried against a real host.
