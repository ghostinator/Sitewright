# Certificates pushed to your own servers over SSH: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A certificate Sitewright issues or renews is installed on the owner's own SSH servers (nginx hosts and Docker hosts) by Sitewright, with no per-renewal manual step, through a key that can do nothing except install certificates.

**Architecture:** Each SSH server account gets a second, separate key whose `authorized_keys` line forces `sudo -n /usr/local/sbin/sitewright-cert`. That root-owned script accepts two verbs only (`install <target>`, `fingerprint <target>`) and reads where to write and how to reload from a root-owned file `/etc/sitewright-cert/targets/<target>.conf` that the server owner writes once. Sitewright chooses only the target's name and sends the PEM on stdin; it never chooses a path or a command. The existing read-only key and `sitewright-ro` are untouched. A "push" row in the existing `cert_targets` table (a new `account_id` column) ties a certificate to a server account and target name, so the per-server status, stale alert and Certificates UI already there are reused.

**Tech Stack:** POSIX sh + openssl on the server; PHP 8.1+ (`SshHost`, `Certificates`); vanilla JS; docker test image `sw-php:8.3`.

**Spec:** the conversation of 2026-12-08 (user: "Yes one-time setup per host is fine"; "limit the user of the key's access to literally only be able to write the commands needed to handle cert renewal"). Hosts: nginx (LLP, art.ghostinator.co) and Docker VPS servers. cPanel/Spaceship hosts already work through `HostingCerts`; leave them alone.

## Global Constraints

- The cert key's line is `restrict,from="<sitewright tailnet ip>",command="/usr/bin/sudo -n /usr/local/sbin/sitewright-cert" ssh-ed25519 …` and the account's existing pinned host key and tailnet-only check apply (`SshHost::remote` rules).
- The root script: verbs `install <target>` and `fingerprint <target>` only; target matches `^[A-Za-z0-9][A-Za-z0-9_.-]{0,60}$`; anything else exits 2 with no output. It never sources a file (parse `KEY=value`), never takes a path or command from the caller, never prints a private key.
- Install order: validate (leaf parses, key matches leaf, not expired, covers `NAMES` when the conf lists them) then write both files to a temp dir on the same filesystem, keep the previous pair, `mv` into place, run `RELOAD`, and restore the previous pair and reload again if `RELOAD` fails. Prints `ok <sha256 fingerprint of the leaf>` or `failed <one-line reason>`.
- The private key travels only on the ssh stdin, never in argv, a log, an audit row or an error message.
- Fingerprint = lowercase hex SHA-256 of the leaf's DER, exactly what `openssl_x509_fingerprint($pem,'sha256')` and `deploy/sw-cert-pull`'s `fingerprint_of` produce (`openssl x509 -noout -fingerprint -sha256 | sed 's/.*=//' | tr -d ':' | tr 'A-F' 'a-f'`). The script reuses that pipeline.
- The cert key logs in as the fixed user `sitewright-cert` (a constant in `SshHost`, not the account's `username`, which stays the read-only user). The account's host, port and pinned host key are shared.
- The root script trusts its conf only when: the conf dir and the target file are owned by root and not group- or world-writable; `DEST` is absolute, exists, is owned by root and is not a symlink; temp files are made inside `DEST` with `mktemp` and moved in. The test-only overrides (`SW_CERT_CONF_DIR`, `SW_CERT_NOROOT`) are honoured only when `id -u` is not 0, so they can never loosen the real thing.
- The validation block (fingerprint, `-checkend 86400`, key matches, keep previous, restore on failed reload) is lifted from `deploy/sw-cert-pull`, not rewritten.
- Test PEMs are generated at runtime and never committed (the secret scan).
- No new composer/npm dependency. Test suites stay green; counts go up.
- Deploy only after the final task. Gate on suite results, not on command order (a failing browser run must stop the deploy).

## Review Focus

- A hostile `SSH_ORIGINAL_COMMAND` (`install ../x`, `install a;id`, `install $(id)`, `install a b`, empty, extra verbs): exit 2, no output, nothing written.
- A conf with a `DEST` outside the owner's choice cannot be influenced by the caller: the caller supplies the name only.
- Reload fails: previous certificate and key are restored and the reload run again; the failure is reported.
- Key does not match the leaf, or the leaf is expired: nothing is written, the old pair is kept.
- Two renewals racing: serialised with a lock file under `/run`, the second waits or fails cleanly.
- A push target whose server is down: stays "behind", retried hourly, one stale alert per certificate version.
- Deleting a certificate or a target leaves no orphaned push rows.

---

### Task 1: The root-side script and its sudo rule

**Files:**
- Create: `deploy/ssh-host/sitewright-cert`, `deploy/ssh-host/sitewright-cert.sudoers`, `deploy/ssh-host/targets.example.conf`
- Test: `tests/cases/99_ssh_host.php`

**Interfaces:** Produces the wire contract Tasks 3 and 4 rely on: stdin = leaf-first full chain PEM followed by the private key PEM; stdout = `ok <64 hex>` | `failed <reason>`; exit 0 on ok, 1 on failed, 2 on a refused request. `fingerprint <target>` prints `<64 hex>` of the installed leaf, or `none`.

- [ ] **Step 1: Write the failing test** `the real sitewright-cert refuses hostile requests and installs only what its conf allows`. It runs the script under `sh` with env `SW_CERT_CONF_DIR` set to a temp dir (the script reads `${SW_CERT_CONF_DIR:-/etc/sitewright-cert/targets}`; only the test sets it) and `SW_CERT_NOROOT=1` so it skips chown. Cases: the nine hostile commands above (exit 2, empty stdout, no file created); unknown target (exit 2); a good pair installs and the output fingerprint equals `openssl x509 -fingerprint -sha256` of the leaf; a mismatched key, an expired leaf and a leaf not covering `NAMES` all give `failed` and leave the previous files byte-identical; `RELOAD=false` restores the old pair; a second install over the first keeps working; `fingerprint` prints the installed fingerprint and `none` before any install. Generate PEMs at runtime with `openssl req -x509` (the test image has `openssl` and `flock`). The "expires within a day" case is a cert made with `-days 1`, which fails `-checkend 86400` on the real clock, so no clock override exists. Extra cases: a conf or conf dir that is group- or world-writable, a `DEST` that is a symlink or relative, and `SW_CERT_CONF_DIR` set while running as root, are all refused. Compare the script's printed fingerprint with `Acme::describe($chain)['fingerprint']` for the same PEM.
- [ ] **Step 2:** Run it. Expected: FAIL, file missing.
- [ ] **Step 3:** Write `sitewright-cert` (sh, `set -eu`, `PATH` pinned, `umask 077`, `flock` on `/run/sitewright-cert.lock`). `targets.example.conf` documents `DEST`, `RELOAD`, `GROUP` (optional), `NAMES` (optional, space separated). The validation block comes from `deploy/sw-cert-pull`. `sitewright-cert.sudoers` holds exactly: `Defaults:sitewright-cert env_keep += "SSH_ORIGINAL_COMMAND"` and `sitewright-cert ALL=(root) NOPASSWD: /usr/local/sbin/sitewright-cert`.
- [ ] **Step 4:** Run the test. Expected: PASS. Run the whole PHP suite once at the end of the task.
- [ ] **Step 5:** Commit `feat: sitewright-cert, the only thing the certificate key may run on a server`.

### Task 2: Database

**Files:**
- Create: `database/migrations/069_ssh_cert_push.sql`

**Interfaces:** Produces `hosting_accounts.cert_pub TEXT NULL`, `hosting_accounts.cert_key_enc TEXT NULL`; `cert_targets.account_id BIGINT UNSIGNED NULL`, `cert_targets.push_name VARCHAR(60) NULL`, `cert_targets.push_attempt_at DATETIME NULL`.

- [ ] **Step 1:** Write the migration with `ADD COLUMN` only, following the style of `058`.
- [ ] **Step 2:** Run the PHP suite (the migration runner tests apply it). Expected: pass.
- [ ] **Step 3:** Commit with Task 3.

### Task 3: Sitewright side: the cert key and the push

**Files:**
- Modify: `core/SshHost.php`, `core/Certificates.php`, `core/HostingAccounts.php::delete` (refuse deleting an account while a push target uses it, like the "sites are still tied" check), `core/CertificateController.php`, `config/routes.php`, `bin/worker.php`
- Test: `tests/cases/99_ssh_host.php`, `tests/cases/` certificates test file (find the existing cert target tests and add beside them)

**Interfaces:**
- The cert path connects as the constant `SshHost::CERT_USER = 'sitewright-cert'`.
- Produces `SshHost::certKey(int $accountId, array $actor): array{authorized_keys:string,setup:string}` (creates or renews the second key; the returned line is the forced-sudo one; the private half is stored encrypted under context `hosting-cert:<id>`).
- Produces `SshHost::pushCert(int $accountId, string $target, string $chainPem, string $keyPem): string` returning the 64-hex fingerprint; throws `JobFailedException` with the script's `failed <reason>` text (reason cut to 200 characters, no PEM ever included).
- Produces `Certificates::createPushTarget(int $certificateId, int $accountId, string $target): int`, `Certificates::pushTarget(int $targetId): string` and `Certificates::pushDue(?int $now = null): int` (the hourly retry, like `HostingCerts::retryDue`).
- Consumes `Certificates::bundle(int): ?array{fingerprint,chain,key}`, `Certificates::reportInstalled`.

- [ ] **Step 1:** Write failing tests with `SshHost::$exec` stubbed (as the existing tests do): `certKey` returns a line starting `restrict,from="` and containing `command="/usr/bin/sudo -n /usr/local/sbin/sitewright-cert"`, differs from the read-only line, and calling it twice replaces the key; `pushCert` sends `install <target>` on the cert key with the chain and key on stdin and never puts PEM in argv; a `failed` answer becomes a `JobFailedException` whose message holds no PEM; a target name with a bad character is refused with 400 before any process starts; an unpinned host is refused with 409; `createPushTarget` refuses a non-SSH account and a bad name; after an issue, `Certificates::issue` calls the push for every push target, records `installed_fingerprint` and `install_status` through `reportInstalled`, and a failure stores the reason and does not throw; `pushDue` retries only rows behind the newest fingerprint and not tried within an hour; deleting the certificate removes its push rows.
- [ ] **Step 2:** Run them. Expected: FAIL.
- [ ] **Step 3:** Implement. `checkTargets` gets push wording ("the server X has not taken the newest certificate; is it on and does its target file exist?"). `SshHost::remote` gains optional `$keyKind` (`'ro'` default, `'cert'`) and `$stdin`; the cert variant reads `cert_key_enc`. `Certificates::issue` calls a new `Certificates::pushAll($id)` after `HostingCerts::autoPush`. Add `pushDue()` to the worker tick in `bin/worker.php`. `createPushTarget` stores a random unusable `token_hash` (`hash('sha256', random_bytes(32))`), so pull requests can never authenticate as a push row.
- [ ] **Step 4:** Routes (all `role admin`): `POST /api/hosting/{id}/cert-key` (calls `SshHost::certKey`), `POST /api/certificates/{id}/push-targets` (account id + target name), `POST /api/cert-targets/{id}/push` (push now). Add each to the route-table test (`83_hosting_routes.php` and `04_http_security.php` lists).
- [ ] **Step 5:** Run the PHP suite. Expected: all pass.
- [ ] **Step 6:** Commit `feat: push a certificate to an SSH server through its own locked key`.

### Task 4: UI

**Files:**
- Modify: `public/assets/js/app.js` (`renderCertificates`, the Hosting SSH account card, `cert-target-add` area, actions), `tests/js/render.test.js`

**Interfaces:** Consumes the routes from Task 3. The certificate `targets` list items already show `up_to_date` / `behind` / `failed`; push rows show their account and target name instead of "last contact … from …".

- [ ] **Step 1:** Write failing render tests: a certificate with one pull row and one push row draws both (the push row names the server and target, has a *Push now* button carrying only the id in `data-*`); the add row offers *Push to an SSH server* with a select of SSH accounts and a target-name input; a hostile server or target name is rendered as text; on the SSH account card, *Make the certificate key* shows the copyable one-line command and says what it can do in plain words.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement with `el()` only (the "no HTML-string sinks" test must stay green). Add the buttons to the delegated click table.
- [ ] **Step 4:** `cd tests/js && node --test` (expect all pass) and `tests/browser/run.sh` (expect 26 of 26).
- [ ] **Step 5:** Commit `feat: certificates page can push to an SSH server`.

### Task 5: Docs and the owner's one-time setup

**Files:**
- Modify: `docs/SSH_HOSTS.md`, `docs/ADMIN_GUIDE.md` (the SSH paragraph that says "Nothing can be written over SSH" and the certificates steps), `docs/USER_GUIDE.md`, `docs/NETWORK_AND_PRIVACY.md` (a new row: certificate and key sent to the owner's own server over SSH), `docs/SETTINGS_REFERENCE.md` if a setting is added (none planned)

- [ ] **Step 1:** Write the per-host setup, copy-paste ready: create the `sitewright-cert` user (no password, no group other than its own); copy the script to `/usr/local/sbin/` (root, 0755); drop the sudoers file into `/etc/sudoers.d/` (0440, check with `visudo -cf`); write the target conf; nginx example (`DEST=/etc/ssl/sitewright/art`, `RELOAD="nginx -s reload"`) and Docker example (`RELOAD="docker kill -s HUP <container>"` or `docker restart <container>`, with the files mounted into the container); paste the key line Sitewright shows into `/home/sitewright-cert/.ssh/authorized_keys`; point the web server at `DEST/fullchain.pem` and `DEST/privkey.pem`.
- [ ] **Step 2:** Note in `SSH_HOSTS.md` that `restrict` gives no terminal, so `requiretty` must stay off for `sitewright-cert`. State plainly what the key can and cannot do (installs a certificate into the folders the owner listed and reloads; nothing else) and what the owner must still do once per host.
- [ ] **Step 3:** Run the doc tests in the PHP suite (some check the guide against the routes). Commit `docs: certificates over SSH, one-time setup per server`.

### Task 6: Verify and ship

- [ ] **Step 1:** Run all three suites; stop if any fails. Expected: PHP, JS and browser green.
- [ ] **Step 2:** Push, deploy, confirm "workers restarted" once.
- [ ] **Step 3:** On prod through Playwright (never sign out): the SSH account card shows *Make the certificate key*; a certificate card shows *Push to an SSH server*. Do not press any push against a real server until the owner has done the one-time setup on it.
- [ ] **Step 4:** Update the memory note `project-sitewright-todo.md` with what is built and which hosts still need the owner's setup (LLP, art.ghostinator.co, the VPS servers).
