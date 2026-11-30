#!/bin/sh
# A real Piwigo (16.x) in Docker with the Sitewright plugin from agent/piwigo/sitewright, driven by Sitewright's own PiwigoPlugin code (tests/e2e/piwigo.php).
# Usage: tests/docker/piwigo-e2e.sh   (leaves nothing running)
cd "$(dirname "$0")/.." || exit 1; cd .. || exit 1
NET=swnet; W="$PWD/.superpowers/piwigo-e2e"; rm -rf "$W"; mkdir -p "$W"; chmod 777 "$W"   # under the repo: a Docker-shared, git-ignored folder (a /tmp folder is not shared on macOS)
docker network inspect $NET >/dev/null 2>&1 || docker network create $NET >/dev/null
cleanup() { docker rm -f sw-pwg sw-pwg-db >/dev/null 2>&1; rm -rf "$W"; }
[ -n "$KEEP" ] || trap cleanup EXIT   # KEEP=1 leaves the containers and $W for debugging
docker rm -f sw-pwg sw-pwg-db >/dev/null 2>&1
docker image inspect sw-piwigo:16.5.0 >/dev/null 2>&1 || docker build -q -f tests/docker/Dockerfile.piwigo -t sw-piwigo:16.5.0 tests/docker >/dev/null || exit 2
docker run -d --name sw-pwg-db --network $NET -e MARIADB_ROOT_PASSWORD=r -e MARIADB_DATABASE=pwg -e MARIADB_USER=pwg -e MARIADB_PASSWORD=pwg mariadb:10.11 >/dev/null
docker run -d --name sw-pwg --network $NET -v "$PWD/agent/piwigo/sitewright":/var/www/html/plugins/sitewright:ro -v "$PWD/tests/fixtures/piwigo-fakeog":/var/www/html/plugins/fakeog:ro sw-piwigo:16.5.0 >/dev/null
# Piwigo 16 still runs on PHP 7.4 and the plugin needs 8: on 7.4 it must load without a fatal and do nothing
got=$(docker run --rm -v "$PWD":/app -w /app php:7.4-cli php tests/e2e/piwigo-php74-stub.php 2>&1)
[ "$got" = skipped ] && echo "PASS on PHP 7.4 the plugin loads, does nothing and does not break the page" || { echo "FAIL PHP 7.4: $got" | head -c 600; exit 1; }
echo "waiting for the database and Piwigo... (files in $W)"
for i in $(seq 1 60); do docker exec sw-pwg-db mariadb -h127.0.0.1 -upwg -ppwg -e 'select 1' pwg >/dev/null 2>&1 && break; sleep 1; done
C() { docker run --rm --user root --network $NET -v "$W":/w curlimages/curl -s "$@"; }
J() { python3 -c "import sys,json; d=json.load(sys.stdin); print(d$1)"; }
for i in $(seq 1 30); do [ "$(C -o /dev/null -w '%{http_code}' http://sw-pwg/install.php)" = 200 ] && break; sleep 1; done
C -o /dev/null -X POST 'http://sw-pwg/install.php?language=en_UK' --data-urlencode install=1 -d prefix=piwigo_ -d dbhost=sw-pwg-db -d dbuser=pwg -d dbpasswd=pwg -d dbname=pwg -d admin_name=admin \
  --data-urlencode admin_pass1=e2e-admin-pass-123 --data-urlencode admin_pass2=e2e-admin-pass-123 -d admin_mail=a@example.test
docker exec sw-pwg test -f /var/www/html/local/config/database.inc.php || { echo "Piwigo did not install"; exit 2; }
WS='http://sw-pwg/ws.php?format=json'
COOKIE=$(C -c /w/jar -D - -o /dev/null -d method=pwg.session.login -d username=admin --data-urlencode password=e2e-admin-pass-123 "$WS" | grep -i "^set-cookie: pwg_id=" | tail -1 | sed "s/.*pwg_id=\([^;]*\).*/\1/")
TOK=$(C -b /w/jar "$WS&method=pwg.session.getStatus" | J "['result']['pwg_token']")
act() { C -b /w/jar -d method=pwg.plugins.performAction -d action=$1 -d plugin=$2 -d pwg_token=$TOK "$WS"; }
for a in install activate; do act $a sitewright | grep -q '"stat":"ok"' || { echo "FAIL plugin $a"; act $a sitewright | head -c 600; exit 1; }; done
echo "plugin installed and activated"
# content: a public album, a private album, three photos (one public, one with privacy level 1, one only in the private album)
OPEN=$(C -b /w/jar -d method=pwg.categories.add -d name=Open -d pwg_token=$TOK "$WS" | J "['result']['id']")
SECRETCAT=$(C -b /w/jar -d method=pwg.categories.add -d name=Secret -d status=private -d pwg_token=$TOK "$WS" | J "['result']['id']")
for n in 1 2 3; do docker exec sw-pwg php -r "\$i=imagecreatetruecolor(640,480); imagefill(\$i,0,0,imagecolorallocate(\$i,40*$n,90,160)); imagejpeg(\$i,'/tmp/p$n.jpg');" && docker cp sw-pwg:/tmp/p$n.jpg "$W/p$n.jpg"; done
upload() {
  r=$(C -b /w/jar -F "image=@/w/$1" -F "category=$2" -F "name=$3" -F "comment=$4" -F "pwg_token=$TOK" "$WS&method=pwg.images.addSimple")
  echo "$r" | J "['result']['image_id']" 2>/dev/null || { echo "upload failed: $(echo "$r" | head -c 600)" >&2; echo 0; }
}
P1=$(upload p1.jpg $OPEN 'Fish market' 'Early <b>morning</b> light'); P2=$(upload p2.jpg $OPEN 'Family' ''); P3=$(upload p3.jpg $SECRETCAT 'Hidden' '')
C -b /w/jar -d method=pwg.images.emptyLounge -d pwg_token=$TOK "$WS" >/dev/null   # Piwigo 14+ links uploads to their albums from a "lounge", later; this does it now
C -b /w/jar -d method=pwg.images.setPrivacyLevel -d image_id=$P2 -d level=1 -d pwg_token=$TOK "$WS" >/dev/null
echo "content: albums $OPEN/$SECRETCAT photos $P1 $P2 $P3"
[ "$P1" -gt 0 ] && [ "$P2" -gt 0 ] && [ "$P3" -gt 0 ] || exit 2
docker image inspect sw-php:8.3 >/dev/null 2>&1 || docker build -q -t sw-php:8.3 --build-arg PHP_VERSION=8.3 tests/docker >/dev/null
docker ps --format '{{.Names}}' | grep -qx sw-db-mariadb-10-11 || docker run -d --name sw-db-mariadb-10-11 --network $NET -e MARIADB_ROOT_PASSWORD=test-root-pw -e MARIADB_DATABASE=sw_test mariadb:10.11 >/dev/null
for i in $(seq 1 40); do docker exec sw-db-mariadb-10-11 mariadb -uroot -ptest-root-pw -e 'select 1' >/dev/null 2>&1 && break; sleep 1; done
[ -n "$COOKIE" ] || { echo "no Piwigo session cookie"; exit 2; }
drv() {
  docker run --rm --network $NET -v "$PWD":/app -w /app -e PWG_URL=http://sw-pwg -e PWG_COOKIE="$COOKIE" -e PWG_OPEN=$OPEN -e PWG_SECRET=$SECRETCAT -e PWG_P1=$P1 -e PWG_P2=$P2 -e PWG_P3=$P3 -e PWG_ADMIN_TOKEN=$TOK \
    -e SW_TEST_DB_HOST=sw-db-mariadb-10-11 -e SW_TEST_DB_USER=root -e SW_TEST_DB_PASS=test-root-pw sw-php:8.3 php tests/e2e/piwigo.php "$1"
}
drv main
rc=$?
if [ $rc -eq 0 ]; then
  echo "--- a fault inside the tags code"
  docker exec sw-pwg sh -c 'echo "SetEnv SITEWRIGHT_TEST_FAULT tags" > /etc/apache2/conf-enabled/sw-fault.conf && apachectl graceful' >/dev/null 2>&1; sleep 2
  drv fault; rc=$?
  docker exec sw-pwg sh -c 'rm -f /etc/apache2/conf-enabled/sw-fault.conf && apachectl graceful' >/dev/null 2>&1
fi
if [ $rc -eq 0 ]; then
  act deactivate sitewright >/dev/null; act uninstall sitewright >/dev/null
  left=$(docker exec sw-pwg-db mariadb -upwg -ppwg pwg -N -e "select (select count(*) from information_schema.tables where table_schema='pwg' and table_name like '%sitewright%') + (select count(*) from piwigo_config where param like 'sitewright%')")
  [ "$left" = 0 ] && echo "PASS uninstall removes the plugin's tables and settings" || { echo "FAIL uninstall left $left tables/settings"; rc=1; }
fi
[ $rc -ne 0 ] && { echo "--- Piwigo PHP log (tail)"; docker logs --tail 30 sw-pwg 2>&1 | grep -iE "fatal|warning|error|sitewright" | grep -v " 200 \| 302 \| 404 " | head -12; }
exit $rc
