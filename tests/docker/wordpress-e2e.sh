#!/bin/sh
# Real WordPress + MariaDB in Docker with the Sitewright agent installed as a mu-plugin, driven by Sitewright's own sync code.
# Usage: tests/docker/wordpress-e2e.sh   (leaves nothing running)
cd "$(dirname "$0")/../.." || exit 1
NET=swnet; SECRET=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef
docker network inspect $NET >/dev/null 2>&1 || docker network create $NET >/dev/null
trap 'docker rm -f sw-wp sw-wp-db >/dev/null 2>&1' EXIT
docker rm -f sw-wp sw-wp-db >/dev/null 2>&1
docker run -d --name sw-wp-db --network $NET -e MARIADB_ROOT_PASSWORD=r -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp mariadb:10.11 >/dev/null
docker run -d --name sw-wp --network $NET -e WORDPRESS_DB_HOST=sw-wp-db -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp \
  -e "WORDPRESS_CONFIG_EXTRA=define('WP_HOME','http://sw-wp'); define('WP_SITEURL','http://sw-wp'); define('SITEWRIGHT_SECRET','$SECRET'); define('WP_DEBUG', true); define('WPSEO_VERSION', 'e2e'); define('WP_DEBUG_DISPLAY', false);" \
  -v "$PWD/agent/wordpress/sitewright-agent.php":/var/www/html/wp-content/mu-plugins/sitewright-agent.php:ro wordpress:6-php8.3-apache >/dev/null
echo "waiting for the database and WordPress..."
for i in $(seq 1 60); do docker exec sw-wp-db mariadb -h127.0.0.1 -uwp -pwp -e 'select 1' wp >/dev/null 2>&1 && break; sleep 1; done
for i in $(seq 1 60); do docker exec sw-wp test -f /var/www/html/wp-config.php && break; sleep 1; done
CLI="docker run --rm --volumes-from sw-wp --network $NET -e WORDPRESS_DB_HOST=sw-wp-db -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp -u 33:33 wordpress:cli"
for i in 1 2 3 4 5 6; do
  out=$($CLI wp core install --url=http://sw-wp --title=E2E --admin_user=admin --admin_password='e2e-admin-pass-123' --admin_email=a@example.test --skip-email 2>&1) && break
  [ $i = 6 ] && { echo "wp core install failed: $out"; exit 2; }; sleep 5
done
$CLI wp rewrite structure '/%postname%/' --hard >/dev/null 2>&1
$CLI wp post create --post_type=page --post_title='New page' --post_name=new-page --post_status=publish >/dev/null 2>&1
$CLI wp post create --post_type=page --post_title='Ok' --post_name=ok --post_status=publish >/dev/null 2>&1
# content the optional routes will be asked about (the consent switches are flipped by the PHP driver)
HELLO=$($CLI wp post create --post_title='Hello <em>world</em>' --post_name=hello --post_status=publish --porcelain 2>&1)
$CLI wp post meta update "$HELLO" _yoast_wpseo_title 'Hello | E2E' >/dev/null 2>&1
$CLI wp post meta update "$HELLO" _yoast_wpseo_metadesc 'Say hello' >/dev/null 2>&1
TPL=$($CLI wp post create --post_title='Templated' --post_name=templated --post_status=publish --porcelain 2>&1)
$CLI wp post meta update "$TPL" _yoast_wpseo_title '%%title%% %%sep%% %%sitename%%' >/dev/null 2>&1
HID=$($CLI wp post create --post_title='Hidden' --post_name=hidden --post_status=publish --porcelain 2>&1)
$CLI wp post meta update "$HID" _yoast_wpseo_meta-robots-noindex 1 >/dev/null 2>&1
$CLI wp post create --post_title='Locked' --post_name=locked --post_status=publish --post_password=pw >/dev/null 2>&1
$CLI wp post create --post_title='Draft only' --post_name=draft-only --post_status=draft >/dev/null 2>&1
$CLI wp option update woocommerce_store_address '1 Test St' >/dev/null 2>&1
$CLI wp option update woocommerce_store_city Pueblo >/dev/null 2>&1
$CLI wp option update woocommerce_store_postcode 81008 >/dev/null 2>&1
$CLI wp option update woocommerce_default_country US:CO >/dev/null 2>&1
$CLI wp eval 'global $wpdb; $wpdb->query("CREATE TABLE wp_redirection_items (id INT AUTO_INCREMENT PRIMARY KEY, url VARCHAR(2000), match_url VARCHAR(2000), regex TINYINT, action_type VARCHAR(20), action_code INT, action_data LONGTEXT, match_type VARCHAR(20), status VARCHAR(20))"); $wpdb->query("INSERT INTO wp_redirection_items (url, regex, action_type, action_code, action_data, match_type, status) VALUES (\"/old-r/\", 0, \"url\", 301, \"/new-r/\", \"url\", \"enabled\"), (\"/rx/(.*)\", 1, \"url\", 301, \"/y/\", \"url\", \"enabled\"), (\"/off/\", 0, \"url\", 301, \"/z/\", \"url\", \"disabled\")"); echo $wpdb->last_error;' 2>&1 | grep -v '^$' | head -3
# an image in the media library, with an alt text and a title that Sitewright may change (only if the owner allows it)
IMG_URL=$($CLI wp eval 'require_once ABSPATH . "wp-admin/includes/image.php"; $f = wp_upload_dir()["path"] . "/e2e-picture.png"; file_put_contents($f, base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==")); $id = wp_insert_attachment(["post_mime_type" => "image/png", "post_title" => "Old title", "post_status" => "inherit"], $f); wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $f)); update_post_meta($id, "_wp_attachment_image_alt", "old alt"); echo wp_get_attachment_url($id);' 2>&1 | tail -1)
echo "e2e image: $IMG_URL"
# five plugins with an update waiting (two folder names are malformed on purpose), for the versions route
$CLI wp eval 'set_site_transient("update_plugins", (object)["last_checked" => time(), "response" => ["Backuply-Pro/backuply-pro.php" => (object)["slug" => "backuply-pro"], "akismet/akismet.php" => (object)["slug" => "akismet"], "hello.php" => (object)["slug" => "hello-dolly"], "bad name/x.php" => (object)["slug" => "x"], "x y/z.php" => (object)["slug" => "z"]]]);' >/dev/null 2>&1
# images WITHOUT alt text (one attached to the "hello" post, one loose) and a PDF, for the image-list route
$CLI wp eval 'require_once ABSPATH . "wp-admin/includes/image.php"; $png = base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=="); $d = wp_upload_dir()["path"];
foreach ([["e2e-noalt-a.png", "Noalt A", (int)get_page_by_path("hello", OBJECT, "post")->ID], ["e2e-noalt-b.png", "Noalt B", 0]] as [$f, $t, $parent]) { file_put_contents("$d/$f", $png); $id = wp_insert_attachment(["post_mime_type" => "image/png", "post_title" => $t, "post_status" => "inherit"], "$d/$f", $parent); wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, "$d/$f")); }
file_put_contents("$d/e2e-doc.pdf", "%PDF-1.4 test"); wp_insert_attachment(["post_mime_type" => "application/pdf", "post_title" => "A document", "post_status" => "inherit"], "$d/e2e-doc.pdf");' >/dev/null 2>&1
# a stale object cache must never decide consent: with the cache holding the opposite of the database (a change made by WP-CLI, a restore, a database tool), the plugin follows the DATABASE, both ways
got=$($CLI wp eval 'global $wpdb; update_option("sitewright_consent", ["site" => false], false); get_option("sitewright_consent"); $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", serialize(["site" => true]), "sitewright_consent")); $a = [get_option("sitewright_consent")["site"], Sitewright_Agent::consent()["site"]]; wp_cache_flush(); update_option("sitewright_consent", ["site" => true], false); get_option("sitewright_consent"); $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", serialize(["site" => false]), "sitewright_consent")); $b = [get_option("sitewright_consent")["site"], Sitewright_Agent::consent()["site"]]; echo json_encode([$a, $b]);' 2>&1 | tail -1)
[ "$got" = '[[false,true],[true,false]]' ] || { echo "FAIL consent must follow the database, not the cache: $got"; exit 1; }
echo "consent follows the database, not a stale cache: ok"
$CLI wp option delete sitewright_consent >/dev/null 2>&1
# the consent form's own handler (real WordPress, as an administrator): a bogus type is ignored, only what is ticked turns on
got=$($CLI wp --user=admin eval '$_POST = $_REQUEST = ["sitewright_consent_form" => "1", "sitewright_consent" => ["media", "bogus", "versions"], "_wpnonce" => wp_create_nonce("sitewright_consent_save")]; ob_start(); Sitewright_Agent::settings_page(); $o = ob_get_clean(); echo json_encode(array_keys(array_filter(Sitewright_Agent::consent()))) . (strpos($o, "Saved") !== false ? " saved" : " NOT-saved");' 2>&1)
[ "$got" = '["media","versions"] saved' ] || { echo "FAIL consent form: $got"; exit 1; }
$CLI wp option delete sitewright_consent >/dev/null 2>&1
echo "consent form: ok"
for i in $(seq 1 30); do docker run --rm --network $NET curlimages/curl -s -o /dev/null -w '%{http_code}' http://sw-wp/ 2>/dev/null | grep -q 200 && break; sleep 1; done
docker image inspect sw-php:8.3 >/dev/null 2>&1 || docker build -q -t sw-php:8.3 --build-arg PHP_VERSION=8.3 tests/docker >/dev/null
docker ps --format '{{.Names}}' | grep -qx sw-db-mariadb-10-11 || docker run -d --name sw-db-mariadb-10-11 --network $NET -e MARIADB_ROOT_PASSWORD=test-root-pw -e MARIADB_DATABASE=sw_test mariadb:10.11 >/dev/null
for i in $(seq 1 40); do docker exec sw-db-mariadb-10-11 mariadb -uroot -ptest-root-pw -e 'select 1' >/dev/null 2>&1 && break; sleep 1; done
# a pasted secret must be exactly 64 hex characters: tidy quotes/spaces are accepted, anything else is refused instead of being silently shortened
got=$($CLI wp eval 'echo json_encode([Sitewright_Agent::normalise_secret(" \"" . strtoupper(str_repeat("ab", 32)) . "\" "), Sitewright_Agent::normalise_secret("not a secret"), Sitewright_Agent::normalise_secret(str_repeat("a", 63)), Sitewright_Agent::normalise_secret(str_repeat("a", 65)), Sitewright_Agent::normalise_secret("")]);' 2>&1)
want='["abababababababababababababababababababababababababababababababab",null,null,null,null]'
[ "$got" = "$want" ] || { echo "FAIL plugin secret validation: $got"; exit 1; }
echo "plugin secret validation: ok"
# plugin updates from GitHub: only the newest plugin-vX.Y.Z release with the right zip on github.com counts; off by default; a must-use copy never gets one
got=$($CLI wp eval '$r = [["tag_name"=>"plugin-v1.4.2","assets"=>[["name"=>"sitewright-agent.zip","browser_download_url"=>"https://github.com/ghostinator/Sitewright/releases/download/plugin-v1.4.2/sitewright-agent.zip"]]],["tag_name"=>"plugin-v1.10.0","assets"=>[["name"=>"sitewright-agent.zip","browser_download_url"=>"https://github.com/ghostinator/Sitewright/releases/download/plugin-v1.10.0/sitewright-agent.zip"]]],["tag_name"=>"plugin-v9.0.0","assets"=>[["name"=>"sitewright-agent.zip","browser_download_url"=>"https://evil.example/x.zip"]]],["tag_name"=>"v2.0.0","assets"=>[["name"=>"sitewright-agent.zip","browser_download_url"=>"https://github.com/ghostinator/Sitewright/releases/download/v2.0.0/sitewright-agent.zip"]]],["tag_name"=>"plugin-v3.0.0","draft"=>true,"assets"=>[["name"=>"sitewright-agent.zip","browser_download_url"=>"https://github.com/ghostinator/Sitewright/releases/download/plugin-v3.0.0/sitewright-agent.zip"]]]]; $p = Sitewright_Agent::pick_release($r); $t = (object)["response"=>[]]; $off = Sitewright_Agent::inject_update($t); update_option("sitewright_updates","1"); $mu = Sitewright_Agent::inject_update((object)["response"=>[]]); echo json_encode([$p["version"], count($off->response), count($mu->response)]);' 2>&1 | tail -1)
[ "$got" = '["1.10.0",0,0]' ] || { echo "FAIL plugin update check: $got"; exit 1; }
$CLI wp option delete sitewright_updates >/dev/null 2>&1
echo "plugin update check (newest by version, github.com only, off by default, never for a must-use copy): ok"
# test helper (mu-plugin): lets the e2e force "no SEO plugin", strip core's Sitemap line, or pre-send X-Frame-Options, each switched by an option
docker exec -i sw-wp sh -c 'cat > /var/www/html/wp-content/mu-plugins/e2e-helper.php' <<'PHP'
<?php
add_filter('sitewright_seo_plugin_active', fn ($b) => get_option('e2e_no_seo') === '1' ? false : $b);
add_filter('robots_txt', fn ($o) => get_option('e2e_strip_sitemap') === '1' ? preg_replace('/^Sitemap:.*$/mi', '', $o) : $o, 5);
add_action('send_headers', function () { if (get_option('e2e_xfo') === '1') { header('X-Frame-Options: DENY'); } }, 5);
add_filter('the_content', fn ($c) => get_option('e2e_mark_content') === '1' ? $c . ' E2EFILTERED' : $c);
PHP
# HSTS goes out only on https: asked as if the request were https, with the owner's tick and the fix on
got=$($CLI wp eval 'update_option("sitewright_consent", ["site_fixes" => true], false); update_option("sitewright_fix_hsts", "1", true); update_option("sitewright_fix_nosniff", "1", true); update_option("sitewright_fix_upgrade_insecure", "1", true); $a = Sitewright_Agent::wanted_headers(); $_SERVER["HTTPS"] = "on"; $b = Sitewright_Agent::wanted_headers(); delete_option("sitewright_fix_hsts"); delete_option("sitewright_fix_nosniff"); delete_option("sitewright_fix_upgrade_insecure"); delete_option("sitewright_consent"); echo json_encode([$a, $b]);' 2>&1 | tail -1)
[ "$got" = '[{"X-Content-Type-Options":"nosniff"},{"X-Content-Type-Options":"nosniff","Strict-Transport-Security":"max-age=31536000","Content-Security-Policy":"upgrade-insecure-requests"}]' ] || { echo "FAIL site fixes HSTS/CSP only on https: $got"; exit 1; }
echo "site fixes: HSTS and upgrade-insecure-requests only on https: ok"
got=$($CLI wp eval 'try { update_option("sitewright_consent", ["robots" => true], false); $q = function ($m, $b = null) { $r = new WP_REST_Request($m, "/sitewright/v1/robots"); if ($b !== null) { $r->set_body(json_encode($b)); } return Sitewright_Agent::route_robots($r); }; $a = $q("POST", ["text" => "User-agent: *\r\nDisallow: /zz/"]); $served = apply_filters("robots_txt", "WP default", true); $bad = $q("POST", ["text" => ""]); delete_option("sitewright_consent"); $off = apply_filters("robots_txt", "WP default", true); update_option("sitewright_consent", ["robots" => true], false); $q("POST", ["text" => null]); $back = apply_filters("robots_txt", "WP default", true); delete_option("sitewright_consent"); if (is_wp_error($a)) { echo "EXC " . $a->get_error_code() . " " . $a->get_error_message(); return; } echo json_encode([$a["managed"], $served === "User-agent: *\nDisallow: /zz/\n", is_wp_error($bad), strpos($off, "/zz/") === false, strpos($back, "/zz/") === false]); } catch (Throwable $e) { echo "EXC " . $e->getMessage() . " @" . $e->getLine(); }' 2>&1 | tail -1)
[ "$got" = '[true,true,true,true,true]' ] || { printf "FAIL robots.txt override: %s\n" "$got"; exit 1; }
echo "robots.txt override: served while ticked, gone when unticked or removed: ok"
docker run --rm --network $NET -v "$PWD":/app -w /app -e WP_URL=http://sw-wp -e WP_SECRET=$SECRET -e WP_DB_HOST=sw-wp-db -e WP_IMAGE_URL="$IMG_URL" \
  -e SW_TEST_DB_HOST=sw-db-mariadb-10-11 -e SW_TEST_DB_USER=root -e SW_TEST_DB_PASS=test-root-pw sw-php:8.3 php tests/e2e/wordpress.php
rc=$?
[ $rc -ne 0 ] && { echo "--- WordPress PHP log (tail)"; docker logs --tail 15 sw-wp 2>&1 | grep -iE "fatal|warning|error|sitewright" | head -10; }
exit $rc
