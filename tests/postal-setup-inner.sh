#!/bin/bash
# Runs inside the container started by tests/postal-setup-test.sh (repo mounted at /app).
set -u
cd /app
T=$(mktemp -d); export POSTAL_STUB_LOG=$T/stub.log
php -S 127.0.0.1:18765 tests/fixtures/postal-stub.php >/dev/null 2>&1 & STUB=$!; sleep 1
URL=http://127.0.0.1:18765
printf '[art]\nuser = artweb\ngroup = artweb\nlisten = /run/x.sock\n' > $T/art.conf
cat > $T/config.inc.php <<'PHP'
<?php
$conf['mail_sender_name'] = '';
$conf['mail_sender_email'] = '';
$conf['smtp_host'] = '';
?>
PHP
export PS_BIN=/app/deploy/postal-sendmail PS_CONF=$T/postal.conf PS_NO_RELOAD=1
fail=0; ok() { echo "ok   $1"; }; bad() { echo "FAIL $1"; fail=1; }
check() { if "${@:2}"; then ok "$1"; else bad "$1"; fi; }
setup() { bash deploy/postal-sendmail-setup.sh $T/art.conf $T/config.inc.php "${1:-$URL}" > $T/out 2>&1; echo $?; }
has() { grep -qF -- "$1" "$2"; }
no() { ! grep -qF -- "$1" "$2"; }

# 1. a key Postal rejects: nothing may change
rc=$(printf 'wrongkeywrongkeywrongkey1\nnoreply@ghostinator.co\nme@example.org\nArt Gallery\n' | setup)
check "a rejected key stops the setup (exit 1)" [ "$rc" = 1 ]
check "...says why" has "rejected the API key" $T/out
check "...and never prints the key" no "wrongkeywrongkey" $T/out
check "...leaves the pool untouched" no sendmail_path $T/art.conf
check "...leaves Piwigo untouched" has "\$conf['mail_sender_email'] = '';" $T/config.inc.php
check "...removes the config file it wrote" [ ! -e $T/postal.conf ]

# 2. a sender Postal has not verified
rc=$(printf 'goodkeygoodkeygoodkey1234\na@unverified.example\nme@example.org\n\n' | setup)
check "an unverified sender stops the setup (exit 1) with the reason" [ "$rc" = 1 ]
check "...reason shown" has "not on a domain verified in Postal" $T/out
check "...pool untouched" no sendmail_path $T/art.conf

# 3. bad answers are refused before anything is written
rc=$(printf 'short\n' | setup); check "a key of the wrong shape is refused up front" [ "$rc" = 1 ]; check "...with the reason" has "does not look like a Postal API key" $T/out; check "...nothing written" [ ! -e $T/postal.conf ]
rc=$(printf 'goodkeygoodkeygoodkey1234\nnot-an-address\n' | setup); check "a bad From address is refused up front" [ "$rc" = 1 ]; check "...with the reason" has "not an e-mail address" $T/out; check "...nothing written" [ ! -e $T/postal.conf ]
rc=$(printf 'x\n' | setup http://evil.example); check "a non-https, non-loopback Postal address is refused" [ "$rc" = 1 ]; check "...with the reason" has "must look like https" $T/out

# 3b. the From address defaults to one on the Postal host's own domain (so DMARC lines up); the script says what it will use before sending anything
rc=$(printf 'goodkeygoodkeygoodkey1234\n\nme@example.org\n\n' | setup https://postal.invalid); check "a blank From takes the Postal host's domain" has "Mail will be sent from: <noreply@postal.invalid>" $T/out; check "...(that run could not reach the made-up Postal host, so it changed nothing)" [ ! -e $T/postal.conf ]
rc=$(printf 'goodkeygoodkeygoodkey1234\n\nme@example.org\nArt Gallery\n' | setup http://127.0.0.1:18765); check "no default when the host is not a domain name: a blank From is refused" [ "$rc" = 1 ]; check "...with the reason" has "not an e-mail address" $T/out
rc=$(printf 'goodkeygoodkeygoodkey1234\nnoreply@ghostinator.co\nme@example.org\nArt Gallery\n' | setup); check "the address in use is printed before anything is sent" has "Mail will be sent from: Art Gallery <noreply@ghostinator.co>" $T/out

# 4. the good path
rc=$(printf 'goodkeygoodkeygoodkey1234\nnoreply@ghostinator.co\nme@example.org\nArt Gallery\n' | setup)
check "the good path succeeds" [ "$rc" = 0 ]; check "...Postal accepted the test" has "Postal accepted the test message" $T/out; check "...finished" has "Done." $T/out
check "the test message reached Postal with the right sender" has '"mail_from":"noreply@ghostinator.co"' $T/stub.log
check "...and recipient" has 'me@example.org' $T/stub.log
check "...and key" has goodkeygoodkey1234 $T/stub.log
check "the pool got sendmail_path exactly once" [ "$(grep -c sendmail_path $T/art.conf)" = 1 ]
check "...pointing at the script" has "php_admin_value[sendmail_path] = /app/deploy/postal-sendmail -t -i" $T/art.conf
check "Piwigo has the sender address" has "\$conf['mail_sender_email'] = 'noreply@ghostinator.co';" $T/config.inc.php
check "...and the sender name" has "\$conf['mail_sender_name'] = 'Art Gallery';" $T/config.inc.php
check "...and still parses" php -l $T/config.inc.php
check "...other settings were not touched" has "\$conf['smtp_host'] = '';" $T/config.inc.php
check "the config file is mode 640" [ "$(stat -c %a $T/postal.conf)" = 640 ]
check "...holds the key" has "key=goodkeygoodkeygoodkey1234" $T/postal.conf
check "...and the From address mail is re-addressed to" has "from=noreply@ghostinator.co" $T/postal.conf
check "...and the key is not in the script's output" no goodkeygoodkey $T/out
check "backups of the pool and the Piwigo config exist" ls $T/art.conf.bak-* $T/config.inc.php.bak-*

# 4b. system mail address: asked for, validated, and written
rc=$(printf 'goodkeygoodkeygoodkey1234\nnoreply@ghostinator.co\nme@example.org\nArt Gallery\nnot-an-address\n' | setup); check "a bad system-mail address is refused" [ "$rc" = 1 ]; check "...with the reason" has "not an e-mail address" $T/out
rc=$(printf 'goodkeygoodkeygoodkey1234\nnoreply@ghostinator.co\nme@example.org\nArt Gallery\nboss@ghostinator.co\n' | setup); check "a system-mail address is accepted" [ "$rc" = 0 ]
check "...and written with its domain as the 'own domain'" has "to=boss@ghostinator.co" $T/postal.conf; check "...in system mode" has "redirect=system" $T/postal.conf; check "...for that domain" has "redirect_domains=ghostinator.co" $T/postal.conf; check "...still mode 640" [ "$(stat -c %a $T/postal.conf)" = 640 ]

# 5. running it again replaces, never duplicates
printf 'goodkeygoodkeygoodkey1234\nnoreply@ghostinator.co\nme@example.org\nArt Gallery\n' | setup > /dev/null
check "a second run does not duplicate the pool line" [ "$(grep -c sendmail_path $T/art.conf)" = 1 ]
check "...or the Piwigo settings" [ "$(grep -c mail_sender_email $T/config.inc.php)" = 1 ]

kill $STUB 2>/dev/null; rm -rf $T
[ $fail = 0 ] && echo "POSTAL SETUP: ALL PASSED" || echo "POSTAL SETUP: FAILED"; exit $fail
