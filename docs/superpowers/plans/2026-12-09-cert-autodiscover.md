# Certificate auto-discovery Implementation Plan

> **For agentic workers:** execute task by task with TDD; steps use checkbox syntax.

**Goal:** Sitewright finds where each of your servers needs a certificate (nginx on the host, Docker containers) and sets up and pushes it, with no target file typed by hand.

**Architecture:** Two new verbs in the root script `sitewright-cert`: `discover` (read-only: prints what the server already uses) and `adopt <target> <kind> <ref>` (writes `/etc/sitewright-cert/targets/<target>.conf` from what the server's own root-owned config says, never from anything Sitewright sends). The existing `install` then runs unchanged, so every existing check still applies. Sitewright parses `discover`, matches the certificate's names to the candidates, adopts, creates the push target and pushes.

**Tech Stack:** POSIX sh + awk + openssl (script), PHP 8.1+ (`SshHost`, `Certificates`), plain JS (`app.js`).

**Spec:** the owner's request ("why doesn't Sitewright look and figure out what needs to go where"), decided 2026-12-09: start with nginx, then Docker; the key may write certificates only where the server already reads them.

## Global Constraints

- The key still cannot run anything but the script; the script never takes a path or a command from Sitewright. `ref` is only a lookup key (an nginx `server_name` word, or a container name) that must match what the server's own config/Docker lists.
- `adopt` refuses to overwrite an existing target file.
- A certificate is installed only if it covers every `NAMES` of the target (existing check).
- Never touch a certificate file that is a symlink (certbot's `live/` folders): report "managed by certbot", leave it.
- Names: wildcard, regex and `_` server names are not used for matching; a candidate with no usable names is listed but cannot be adopted.
- No host name or address of the owner's servers in the repo.

## Review Focus

- A server block that includes variables (`$host`) in its cert path, includes shared across many server blocks, or the same cert path used by several names: no wrong or duplicate target.
- nginx with no server blocks, docker not installed, `nginx -T` failing: `discover` prints nothing and exits 0 (not an error).
- A target name collision between two candidates; the same site adopted twice.
- A hostile `ref` (quotes, spaces, `..`, `;`) never reaches a shell; the script rejects it.
- `DEST` that is group/world-writable, not root-owned, or a symlink: listed as unusable with the reason, never adopted.
- A cert that covers only some of a server block's names: install refuses with the reason (existing check); the candidate is shown as "not covered".

### Task 1: Script verbs `discover` and `adopt`

**Files:** Modify `deploy/ssh-host/sitewright-cert`; Test `tests/cases/99_ssh_host.php`.

**Interfaces:** Produces `discover`: one tab-separated line per candidate, `kind<TAB>ref<TAB>names(comma)<TAB>dest<TAB>ok|why-not`. `kind` is `nginx` (ref = first usable server_name) or `docker` (ref = container name). Produces `adopt <target> <kind> <ref>`: prints `ok <target>` and writes the conf, or `failed <reason>` (exit 1); exit 2 for anything malformed. The conf may now also hold `CERTFILE` and `KEYFILE` (basenames, default `fullchain.pem` and `privkey.pem`); `install` honours them.

- [ ] Test (real script, fake `nginx` and `docker` on a test PATH): `discover` lists an nginx server with names, dest and files; skips a block with `$var` in the path; marks a symlinked certificate unusable; lists a docker container whose bind mount holds `fullchain.pem`+`privkey.pem` with names from the existing certificate; prints nothing with neither installed.
- [ ] Test: `adopt` writes the expected conf (nginx: `DEST`, `CERTFILE`, `KEYFILE`, `RELOAD="nginx -s reload"`, `NAMES`; docker: `RELOAD="docker kill -s HUP <name>"`), refuses an existing target, an unknown `ref`, a hostile `ref`, an unusable candidate; then `install` through that target works end to end.
- [ ] Implement in the script: awk tokeniser for `nginx -T`; `docker inspect` mounts; the verbs; `CERTFILE`/`KEYFILE` in `install`. Mutation check: weaken the symlink refusal and see the test fail.

### Task 2: Sitewright side: discover, match, adopt, push

**Files:** Modify `core/SshHost.php` (`discoverCert`, `adoptCert`), `core/Certificates.php` (`autoSetup`), `core/CertificateController.php`, `config/routes.php`; Test `tests/cases/101_cert_push.php`.

**Interfaces:** `SshHost::discoverCert(int $id): list<array{kind,ref,names:list<string>,dest,usable:bool,why:string}>` (output cleaned and bounded); `SshHost::adoptCert(int $id, string $target, string $kind, string $ref): void`; `Certificates::autoSetup(int $certId, ?int $accountId = null): array{adopted:int,pushed:int,notes:list<string>}` — for each cert-key server, each usable candidate whose names are all covered by the certificate (wildcards honoured) and that has no target for this certificate yet: adopt (target name `<kind>-<ref>` cleaned to the allowed set, with a numeric suffix on collision), `createPushTarget`, `pushTarget`. Route `POST /api/certificates/{id}/auto-setup` (admin, optional `account_id`). `issue()` calls `autoSetup` after `pushAll`, errors swallowed.

- [ ] Tests with the `SshHost::$exec` stub: parsing and cleaning of `discover`; matching (exact, wildcard cert covers `www`, partial coverage left out with a note); adoption then push creates one target per candidate and none twice on a second call; a failing adopt is a note, not an exception; collision suffix.
- [ ] Implement.

### Task 3: UI

**Files:** Modify `public/assets/js/app.js`; Test `tests/js/render.test.js`.

- [ ] Certificates page: on each issued certificate, a "Find where it goes and set it up" button (action `cert-auto-setup`, only when some server has a certificate key) with the result sentence and notes; the manual target form moves under a "Set a target by hand" fold. Test: button present only with a cert-key server; notes render inert.

### Task 4: Docs, verify, ship

- [ ] `docs/SSH_HOSTS.md` (step 2 becomes "nothing to do for nginx and simple Docker setups; manual target file only for unusual layouts"), `docs/ADMIN_GUIDE.md`, `docs/NETWORK_AND_PRIVACY.md`; the sudo/script install steps now say to re-run the install command to get the new script.
- [ ] PHP, JS, browser suites green, commit, push, deploy.
