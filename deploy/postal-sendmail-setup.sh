#!/bin/bash
# Make ONE PHP-FPM pool (and so one site, e.g. a Piwigo gallery) send its mail through a Postal server's HTTP API.
#
#   sudo bash postal-sendmail-setup.sh <pool.conf> [<piwigo local/config/config.inc.php>] [<postal https url>]
#   e.g. sudo bash postal-sendmail-setup.sh /etc/php/8.3/fpm/pool.d/art.conf /var/www/example/public_html/local/config/config.inc.php https://postal.example
#
# It asks for the Postal server API key (typed hidden, never put on a command line) and the From address, sends a REAL test message through the script as the
# pool's user, and only if that works: backs up and edits the pool (sendmail_path, for this pool only) and, if given, Piwigo's sender settings, checks both,
# and reloads PHP-FPM. Any failure restores what it changed. Nothing else on the server (Exim, other pools) is touched.
# Test seams: PS_BIN, PS_CONF, PS_NO_RELOAD=1.
set -euo pipefail
umask 077
POOL="${1:-}"; PIWIGO="${2:-}"; URL="${3:-https://app.ghosties.email}"
BIN="${PS_BIN:-/usr/local/bin/postal-sendmail}"; CONF="${PS_CONF:-/etc/postal-sendmail.conf}"
die() { echo "ERROR: $*" >&2; exit 1; }
[ "$(id -u)" = 0 ] || [ -n "${PS_CONF:-}" ] || die "run as root (sudo)"
[ -f "$POOL" ] || die "usage: postal-sendmail-setup.sh <pool.conf> [<piwigo config.inc.php>] [<postal https url>]"
[ -x "$BIN" ] || die "$BIN is missing or not executable (copy deploy/postal-sendmail there first)"
[[ "$URL" =~ ^https://[A-Za-z0-9.-]+(:[0-9]+)?$ ]] || { [ -n "${PS_CONF:-}" ] && [[ "$URL" =~ ^http://127\.0\.0\.1(:[0-9]+)?$ ]]; } || die "the Postal address must look like https://postal.example"
POOL_USER=$(sed -n 's/^user *= *//p' "$POOL" | head -1); POOL_GROUP=$(sed -n 's/^group *= *//p' "$POOL" | head -1)
[ -n "$POOL_USER" ] && [ -n "$POOL_GROUP" ] || die "could not read user/group from $POOL"
FPM_VER=$(echo "$POOL" | sed -n 's#.*/php/\([0-9.]*\)/fpm/.*#\1#p')
echo "Pool: $POOL (runs as $POOL_USER)   Postal: $URL"
read -rsp "Postal server API key (hidden; Postal: your server, Credentials, type API): " KEY; echo
[[ "$KEY" =~ ^[A-Za-z0-9_-]{16,128}$ ]] || die "that does not look like a Postal API key (16-128 letters, digits, - and _)"
# The From address should be on the Postal host's own domain (verified there, covered by its SPF and DKIM), so DMARC passes and the mail is not blocked.
HOSTPART="${URL#*://}"; HOSTPART="${HOSTPART%%:*}"; DEFAULT_FROM=""
[[ "$HOSTPART" =~ ^[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$ ]] && DEFAULT_FROM="noreply@$HOSTPART"
read -rp "Send mail FROM which address${DEFAULT_FROM:+ [$DEFAULT_FROM]} (on a domain verified in Postal): " FROM
FROM="${FROM:-$DEFAULT_FROM}"
[[ "$FROM" =~ ^[^[:space:]@\<\>\"]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || die "that is not an e-mail address"
read -rp "Send the test message TO which address: " TO
[[ "$TO" =~ ^[^[:space:]@\<\>\"]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || die "that is not an e-mail address"
read -rp "Sender name shown to recipients (blank for none): " NAME
[[ "$NAME" =~ ^[A-Za-z0-9\ ._\'-]{0,60}$ ]] || die "the sender name may use letters, digits, spaces and . _ ' -"
CATCH=""; read -rp "Deliver SYSTEM mail (to your own domain's addresses such as webmaster@, or local ones such as root@localhost) to which address? (blank: leave as it is): " CATCH || true
if [ -n "$CATCH" ]; then [[ "$CATCH" =~ ^[^[:space:]@\<\>\"]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || die "that is not an e-mail address"; fi
echo "Mail will be sent from: ${NAME:+$NAME }<$FROM>   (test message to: $TO)"

TS=$(date +%Y%m%d-%H%M%S); NEW_CONF=0; [ -e "$CONF" ] && cp -p "$CONF" "$CONF.bak-$TS" || NEW_CONF=1
restore() { echo "Restoring what was changed..."; if [ "$NEW_CONF" = 1 ]; then rm -f "$CONF"; elif [ -e "$CONF.bak-$TS" ]; then cp -p "$CONF.bak-$TS" "$CONF"; fi
  [ -e "$POOL.bak-$TS" ] && cp -p "$POOL.bak-$TS" "$POOL" || true; [ -n "$PIWIGO" ] && [ -e "$PIWIGO.bak-$TS" ] && cp -p "$PIWIGO.bak-$TS" "$PIWIGO" || true; }
# from=: mail from any other domain is re-addressed to this one, with the original From noted in the body
{ printf 'url=%s\nkey=%s\nfrom=%s\n' "$URL" "$KEY" "$FROM"; [ -n "$CATCH" ] && printf 'to=%s\nredirect=system\nredirect_domains=%s\n' "$CATCH" "${CATCH#*@}"; true; } > "$CONF"; chown "root:$POOL_GROUP" "$CONF" 2>/dev/null || true; chmod 640 "$CONF"
unset KEY

echo "Sending a test message through the script as $POOL_USER ..."
MSG=$(mktemp); trap 'rm -f "$MSG"' EXIT
printf 'From: %s <%s>\nTo: %s\nSubject: Postal API test from this web server\nMIME-Version: 1.0\nContent-Type: text/plain; charset=UTF-8\n\nIf you can read this, mail from this PHP pool now goes out through Postal.\n' "${NAME:-Web server}" "$FROM" "$TO" > "$MSG"
chmod 644 "$MSG"
if [ "$(id -u)" = 0 ] && [ -z "${PS_CONF:-}" ]; then RUN=(sudo -u "$POOL_USER" env POSTAL_SENDMAIL_CONF="$CONF" "$BIN" -t -i); else RUN=(env POSTAL_SENDMAIL_CONF="$CONF" "$BIN" -t -i); fi
if ! "${RUN[@]}" < "$MSG"; then restore; die "the test message was NOT accepted (reason above). Nothing was changed."; fi
echo "Postal accepted the test message. Check the inbox of $TO."

cp -p "$POOL" "$POOL.bak-$TS"
if grep -q '^php_admin_value\[sendmail_path\]' "$POOL"; then sed -i "s#^php_admin_value\[sendmail_path\].*#php_admin_value[sendmail_path] = $BIN -t -i#" "$POOL"; else printf '\nphp_admin_value[sendmail_path] = %s -t -i\n' "$BIN" >> "$POOL"; fi
if [ -n "$FPM_VER" ] && command -v "php-fpm$FPM_VER" >/dev/null && ! "php-fpm$FPM_VER" -t >/dev/null 2>&1; then restore; die "PHP-FPM rejected the new pool configuration; restored the old one"; fi

if [ -n "$PIWIGO" ]; then
  [ -f "$PIWIGO" ] || { restore; die "Piwigo config not found: $PIWIGO"; }
  cp -p "$PIWIGO" "$PIWIGO.bak-$TS"
  FROM="$FROM" NAME="$NAME" CFG="$PIWIGO" php -r '
    $f = getenv("CFG"); $s = file_get_contents($f);
    foreach (["mail_sender_email" => getenv("FROM"), "mail_sender_name" => getenv("NAME")] as $k => $v) {
      $line = "\$conf[\x27$k\x27] = " . var_export($v, true) . ";";
      $s = preg_match("/^\\\$conf\\[\x27$k\x27\\]\s*=.*;\s*$/m", $s) ? preg_replace("/^\\\$conf\\[\x27$k\x27\\]\s*=.*;\s*$/m", addcslashes($line, "\\\\$"), $s, 1) : preg_replace("/\?>\s*$/", $line . "\n?>\n", $s);
    }
    file_put_contents($f, $s);' || { restore; die "could not edit the Piwigo config"; }
  php -l "$PIWIGO" >/dev/null || { restore; die "the edited Piwigo config has a syntax error; restored the old one"; }
  chown --reference="$PIWIGO.bak-$TS" "$PIWIGO" 2>/dev/null || true; chmod --reference="$PIWIGO.bak-$TS" "$PIWIGO" 2>/dev/null || true
fi
if [ -z "${PS_NO_RELOAD:-}" ]; then [ -n "$FPM_VER" ] || die "could not tell the PHP version from the pool path; reload PHP-FPM yourself"; systemctl reload "php$FPM_VER-fpm"; fi
echo
echo "Done. Mail from the $POOL_USER PHP pool now goes out through Postal ($URL)."
echo "Backups (timestamp $TS): $POOL.bak-$TS${PIWIGO:+, $PIWIGO.bak-$TS}"
echo "To undo: restore those backups, reload PHP-FPM, and delete $CONF."
