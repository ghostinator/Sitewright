# Preparing a server for Sitewright's read-only SSH access

Sitewright reads a few facts from your own servers over SSH, through Tailscale only. It gets no shell: its key can run `facts`, `containers`, `logs <container>` and six fixed `discover` checks, and nothing else.

Do this on each server (as root):

1. **A user with no sudo and no docker group** (the commands Sitewright shows create it if it is missing)
   `adduser --disabled-password --gecos "" sitewright`
2. **The read-only wrapper**
   Copy `deploy/ssh-host/sitewright-ro` to `/usr/local/bin/sitewright-ro` (owner root, mode 0755).
3. **The container list (only if the server runs Docker)**
   Copy `sitewright-containers` to `/usr/local/bin/` (root-owned, mode 0755), and `sitewright-containers.service` and `sitewright-containers.timer` to `/etc/systemd/system/`, then `systemctl daemon-reload && systemctl enable --now sitewright-containers.timer`.
   A root timer writes each container's name, image, state and status (never labels, commands or mounts) to a file that the `sitewright` user can read, so the key never needs the docker group (which is root in all but name). It also writes the newest 300 lines of each container's log (and, for a Discourse container, the tail of its `shared/<name>/log/rails/production.log`) to `/var/lib/sitewright/logs/`, readable only by root and the `sitewright` group because logs hold e-mail addresses and IPs. The wrapper's `logs <name>` word accepts only a plain container name and reads only that file. After updating `sitewright-ro` and `sitewright-containers`, run `sudo systemctl start sitewright-containers.service` once.
4. **The key line (later)**
   When you add the server under Hosting (kind: SSH), Sitewright creates its key and shows a ready-made command with a Copy button. Paste that command into the server's terminal; it appends this line to `/home/sitewright/.ssh/authorized_keys` (the line itself is not a command, so do not run it on its own):
   `restrict,from="<the Tailscale address of the Sitewright server>",command="/usr/local/bin/sitewright-ro" ssh-ed25519 AAAA… sitewright`
5. **Look around this server (optional).** *Scan* on a server's card runs only the checks you tick: `services` (running service names), `web` (only the `server_name`, `listen`, `root` and `proxy_pass` lines of nginx and apache config), `sites` (folders under `/var/www` and `/srv`, and whether marker files exist), `php`, `db` (service state and package versions, no logins) and `ports` (listening addresses). It runs as the `sitewright` user, so anything that user cannot read is simply missing. The wrapper never prints service unit files, start-up commands, `wp-config.php`, `.env` or tunnel credentials. Each scan is saved (parsed results only; the newest 90 of each check are kept, and they go when the server is removed) and the next scan shows what was added or removed since the previous one; container logs are never saved. Once a day the worker runs all six checks on every connected server by itself (Settings, Data: *Scan my SSH servers once a day*), so the history builds up on its own. A site can then depend on services: on the server's card, tick the services it cannot run without (the list comes from the saved scans). If one is missing from the newest daily scan, the dashboard lists it as a problem for that site. Web names are matched to the sites Sitewright knows. Needs wrapper version 3 (the update command on the card).
6. **Keep sshd on Tailscale.** Sitewright refuses any address outside Tailscale's ranges.

The command Sitewright shows also prints the server's host key fingerprint (`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`). Paste that line into the card: Sitewright compares it with the key the server really presents and pins it only if they are the same. A pinned key that later changes is never re-pinned automatically. If Test connection says permission denied, use *Make a new key* and run the new command (it removes the old line first).

## Optional: let Sitewright install certificates on this server

A second key, separate from the read-only one, lets Sitewright push each issued or renewed certificate here. It can run **one script**, as root, through **one sudo rule**; the script installs a certificate into a folder you listed and runs the reload command you wrote, and does nothing else. The read-only key and user are untouched (still no sudo).

1. **The script and the sudo rule.** The card under Hosting has one command that downloads `deploy/ssh-host/sitewright-cert` and `sitewright-cert.sudoers`, checks the rule with `visudo -cf` and installs both (script to `/usr/local/sbin/`, root, 0755; rule to `/etc/sudoers.d/sitewright-cert`, root, 0440; the folder `/etc/sitewright-cert/targets`, root, 0755). The rule gives the user `sitewright-cert` `NOPASSWD` for that one path and keeps only `SSH_ORIGINAL_COMMAND`. `restrict` in the key line gives no terminal, so `requiretty` must stay off for this user (the rule turns it off for it).
2. **One target file per site**, written by you, root-owned, not writable by anyone else: `/etc/sitewright-cert/targets/<name>.conf` (see `deploy/ssh-host/targets.example.conf`). `DEST` is a folder that exists, owned by root and not a symlink; `RELOAD` runs after the new pair is in place.
   - nginx on the host: `DEST=/etc/ssl/sitewright/art`, `RELOAD="nginx -s reload"`, and in nginx `ssl_certificate /etc/ssl/sitewright/art/fullchain.pem; ssl_certificate_key /etc/ssl/sitewright/art/privkey.pem;`.
   - a Docker container: mount `DEST` into it (`-v /srv/certs/forum:/certs:ro`), point the container's nginx at `/certs/fullchain.pem` and `/certs/privkey.pem`, and use `RELOAD="docker kill -s HUP <container>"` (or `docker restart <container>`).
3. **The key.** Press *Make the certificate key* on the card and paste the command it shows on the server. It creates the user `sitewright-cert` if missing and writes `restrict,from="<Sitewright's Tailscale address>",command="/usr/bin/sudo -n /usr/local/sbin/sitewright-cert" ssh-ed25519 …` into its `authorized_keys`.
4. **Tie a certificate.** Certificates page, under the certificate, choose the server and type the target name (the file name without `.conf`). Sitewright pushes at once if the certificate is issued.

What this key can do: install a certificate and key into the folder named in a target file you wrote, then run the reload you wrote. What it cannot do: run any other command, choose a path or a command, read anything, or open a shell. To take it away, delete the `sitewright-cert` line (or user) and remove the sudo rule.

To take access away: delete the line from `authorized_keys` (or the user), and remove the account in Hosting.
