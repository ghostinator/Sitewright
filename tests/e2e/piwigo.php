<?php
// Runs inside the sw-php container (see tests/docker/piwigo-e2e.sh). Sitewright's own PiwigoPlugin code against a REAL Piwigo with the plugin installed.
// Usage: php tests/e2e/piwigo.php [main|fault]
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $str, string $file, int $line): bool { throw new ErrorException($str, 0, $no, $file, $line); });
require __DIR__ . '/../../core/autoload.php';
require __DIR__ . '/../lib.php';
use Sitewright\Core\{Config, Crypto, PiwigoPlugin, SafeHttpClient, SiteSync, JobFailedException};

putenv('SW_BASE_URL'); putenv('SW_ALLOWED_HOSTS');
Config::useFile('/nonexistent/config.php'); Config::set('log.file', '/dev/null');
$PW = rtrim((string)getenv('PWG_URL'), '/'); $COOKIE = (string)getenv('PWG_COOKIE'); $TOK = (string)getenv('PWG_ADMIN_TOKEN');
[$OPEN, $SECRETCAT, $P1, $P2, $P3] = [(int)getenv('PWG_OPEN'), (int)getenv('PWG_SECRET'), (int)getenv('PWG_P1'), (int)getenv('PWG_P2'), (int)getenv('PWG_P3')];
$phase = $argv[1] ?? 'main';
$db = freshDb();
Config::set('app_key', Crypto::generateKey());
Config::set('fetch.dev_allow_cidrs', ['172.16.0.0/12', '10.0.0.0/8', '192.168.0.0/16']);   // the Docker network; production never sets this
Config::set('limits.crawl_delay_ms', 0);
SafeHttpClient::setDefault(null);
$id = (int)$db->insert('sites', ['name' => 'e2e gallery', 'base_url' => $PW, 'secret_enc' => '', 'sync_enabled' => 0]);

$fail = 0;
$check = function (string $name, bool $ok, string $detail = '') use (&$fail) { echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "  -> $detail") . "\n"; if (!$ok) { $fail++; } };
$req = function (string $method, string $path, bool $auth = false, ?array $form = null) use ($PW, $COOKIE): array {
    $h = []; if ($auth) { $h[] = 'Cookie: pwg_id=' . $COOKIE; }
    $o = ['headers' => $h, 'follow' => false, 'max_bytes' => 4 << 20, 'timeout' => 30];
    if ($form !== null) { $o['body'] = http_build_query($form); $o['headers'][] = 'Content-Type: application/x-www-form-urlencoded'; }
    return SafeHttpClient::default()->request($method, $PW . $path, $o);
};
$page = fn (string $path, bool $auth = false): array => $req('GET', $path, $auth);
$count = fn (string $needle, string $hay): int => substr_count($hay, $needle);
$ws = fn (string $method, array $p) => json_decode((string)$req('POST', '/ws.php?format=json', true, ['method' => $method, 'pwg_token' => $TOK] + $p)['body'], true);
$admin = function () use ($page): array { $b = (string)$page('/admin.php?page=plugin-sitewright', true)['body']; preg_match('/name="pwg_token" value="([a-f0-9]+)"/', $b, $m); return [$b, $m[1] ?? '']; };
$consents = function (array $on) use ($admin, $req): void {
    [, $t] = $admin(); $form = ['pwg_token' => $t, 'save' => '1'];
    foreach ($on as $n) { $form['consent[' . $n . ']'] = '1'; }
    $req('POST', '/admin.php?page=plugin-sitewright', true, $form);
};
$signed = function (string $route, array $query = [], ?string $secret = null, ?int $t = null, ?string $n = null) use ($PW, &$SECRET): int {
    $secret ??= $SECRET; $t ??= time(); $n ??= bin2hex(random_bytes(12)); $full = '/sitewright/v1' . $route;
    $h = ['X-Sitewright-Signature: t=' . $t . ',n=' . $n . ',s=' . SiteSync::sign($secret, 'GET', $full, $t, $n, '')];
    return (int)SafeHttpClient::default()->request('GET', $PW . '/plugins/sitewright/api.php?route=' . rawurlencode($full) . ($query ? '&' . http_build_query($query) : ''), ['headers' => $h, 'follow' => false])['status'];
};
$photoUrl = fn (int $pid) => '/picture.php?/' . $pid;
$norm = fn (string $h): string => (string)preg_replace('#<dt>Visits</dt><dd>\d+</dd>#', '<dt>Visits</dt><dd>N</dd>', $h);   // Piwigo's own view counter moves with every request
$firstDiff = function (string $a, string $b): string { $n = min(strlen($a), strlen($b)); for ($i = 0; $i < $n && $a[$i] === $b[$i]; $i++) {} return $a === $b ? '' : 'differ at ' . $i . ': [' . substr($a, max(0, $i - 40), 120) . '] vs [' . substr($b, max(0, $i - 40), 120) . ']'; };

if ($phase === 'fault') {
    // a fault inside the tags code (set by the script through the web server's environment) must leave the page exactly as Piwigo made it
    $r = $page($photoUrl($P1)); $b = (string)$r['body'];
    $check('fault in the tags code: the page still renders (200, full HTML)', $r['status'] === 200 && str_contains($b, '</html>'), 'status ' . $r['status']);
    $check('fault in the tags code: nothing of ours is printed', !str_contains($b, 'og:title') && !str_contains($b, 'ld+json'));
    exit($fail ? 1 : 0);
}

// ---- the admin page: administrators only; generating the secret ---------------------------------------------------------------
$guest = (string)$page('/admin.php?page=plugin-sitewright')['body'];
$check('a guest cannot see the plugin settings page', !str_contains($guest, 'Generate secret') && !str_contains($guest, 'Sitewright</h2>'));
[$ab, $t] = $admin();
$check('the administrator sees the settings page with every consent unticked', str_contains($ab, 'Generate secret') && substr_count($ab, 'type="checkbox"') === 7 && !str_contains($ab, ' checked'), substr($ab, 0, 200));
$req('POST', '/admin.php?page=plugin-sitewright', true, ['pwg_token' => $t, 'generate' => '1']);
[$ab] = $admin(); preg_match('/<code[^>]*>([a-f0-9]{64})<\/code>/', $ab, $m); $SECRET = $m[1] ?? '';
$check('Generate secret makes a 64-character secret', strlen($SECRET) === 64);
$bad = (string)$req('POST', '/admin.php?page=plugin-sitewright', true, ['pwg_token' => 'wrong', 'generate' => '1'])['body'];
[$ab2] = $admin(); $check('a form posted with a wrong Piwigo token changes nothing', str_contains($ab2, $SECRET));

// ---- everything off: the public pages are byte-for-byte Piwigo's own ----------------------------------------------------------
$base = $page($photoUrl($P1)); $baseline = $norm((string)$base['body']);
$check('a photo page loads (200)', $base['status'] === 200 && str_contains($baseline, '</html>'), 'status ' . $base['status']);
$check('consents off: no sharing tags, no JSON-LD, and the sitemap answers 404', !str_contains($baseline, 'og:title') && !str_contains($baseline, 'twitter:card') && !str_contains($baseline, 'ld+json') && (int)$page('/plugins/sitewright/sitemap.php')['status'] === 404);
$check('a signed call with consents off: status works, 404s and inventory are 403', $signed('/status') === 200 && $signed('/404s') === 403 && $signed('/inventory') === 403);
$check('wrong secret 401, stale 401, replay 401', $signed('/status', [], str_repeat('a', 64)) === 401 && $signed('/status', [], null, time() - 900) === 401);
$t0 = time(); $n0 = bin2hex(random_bytes(8)); $first = $signed('/status', [], null, $t0, $n0); $again = $signed('/status', [], null, $t0, $n0);
$check('the same signature twice: first 200, second refused (replay)', $first === 200 && $again === 401, "$first $again");
$check('no signature at all is 401', (int)$page('/plugins/sitewright/api.php?route=' . rawurlencode('/sitewright/v1/status'))['status'] === 401);

PiwigoPlugin::pair($id, $SECRET); PiwigoPlugin::handleJob(['site_id' => $id]); $s = PiwigoPlugin::status($id);
$check('Sitewright pairs and reads the plugin: version 1.4.0, all consents off, no inventory', $s['last_status'] === 'ok' && $s['version'] === '1.4.0' && $s['features'] === ['read' => false, 'sitemap' => false, 'seo_tags' => false, 'redirects' => false, 'media_write' => false, 'noindex' => false, 'robots' => false] && $s['inventory'] === null && $s['sitemap_url'] === null, json_encode($s));

// ---- read -----------------------------------------------------------------------------------------------------------------------
$consents(['read']);
$a = $page('/picture.php?/999999')['status']; $b = $page('/index.php?/category/999999')['status'];
$check('Piwigo answers 404 for a missing photo and album (what the log listens for)', $a === 404 && $b === 404, "$a $b");
PiwigoPlugin::handleJob(['site_id' => $id]); $s = PiwigoPlugin::status($id);
$uris = array_column($db->fetchAll('SELECT uri FROM sw_404_monitor WHERE project_id = ' . $id), 'uri');
$check('with read on the two missing pages are in the 404 monitor', in_array('/picture.php?/999999', $uris, true) && in_array('/index.php?/category/999999', $uris, true), json_encode($uris));
$check('the inventory counts photos, public photos (level 0 in a public album), albums and missing descriptions', ($s['inventory']['photos'] ?? null) === 3 && ($s['inventory']['photos_public'] ?? null) === 1 && ($s['inventory']['photos_private'] ?? null) === 2 && ($s['inventory']['albums'] ?? null) === 2 && ($s['inventory']['photos_without_comment'] ?? null) === 2, json_encode($s['inventory']));
$check('no 404 is logged for the plugin\'s own api, ws.php or admin pages', !array_filter($uris, fn ($u) => str_contains($u, '/plugins/') || str_contains($u, 'ws.php') || str_contains($u, 'admin.php')), json_encode($uris));

// ---- sitemap --------------------------------------------------------------------------------------------------------------------
$consents(['read', 'sitemap']);
$sm = $page('/plugins/sitewright/sitemap.php'); $x = (string)$sm['body'];
$check('sitemap on: 200 as XML', $sm['status'] === 200 && str_contains((string)($sm['headers']['content-type'] ?? ''), 'xml') && simplexml_load_string($x) !== false, 'status ' . $sm['status'] . ' ' . substr($x, 0, 120));
$check('the public photo and the public album are in it, with an image entry', str_contains($x, "<loc>$PW/picture.php?/$P1</loc>") && preg_match('#<loc>' . preg_quote($PW, '#') . '/index\.php\?/category/' . $OPEN . '(-[a-z0-9-]+)?</loc>#', $x) === 1 && str_contains($x, '<image:loc>'), substr($x, 0, 600));
$check('the level-1 photo, the photo in the private album and the private album are NOT in it', !str_contains($x, "picture.php?/$P2<") && !str_contains($x, "picture.php?/$P3<") && !preg_match('#category/' . $SECRETCAT . '[-<]#', $x), '');
PiwigoPlugin::handleJob(['site_id' => $id]); $check('Sitewright learns the sitemap address on the gallery itself', PiwigoPlugin::status($id)['sitemap_url'] === $PW . '/plugins/sitewright/sitemap.php', json_encode(PiwigoPlugin::status($id)));

// ---- seo_tags -------------------------------------------------------------------------------------------------------------------
$consents(['read', 'sitemap', 'seo_tags']);
$p = (string)$page($photoUrl($P1))['body'];
$check('photo page: exactly one og:title with the photo name, one og:image, twitter card, one ImageObject', $count('property="og:title"', $p) === 1 && str_contains($p, 'content="Fish market"') && $count('property="og:image"', $p) === 1 && $count('name="twitter:card"', $p) === 1 && $count('"@type":"ImageObject"', $p) === 1, substr($p, 0, 300));
preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $p, $jm); $j = json_decode($jm[1] ?? '', true);
$check('the JSON-LD is valid with the photo name, a clean description and an absolute image address', ($j['name'] ?? '') === 'Fish market' && ($j['description'] ?? '') === 'Early morning light' && str_starts_with((string)($j['contentUrl'] ?? ''), $PW . '/'), json_encode($j));
$check('Piwigo\'s own description and canonical are still printed once each, not by us', $count('name="description"', $p) === $count('name="description"', $baseline) && $count('rel="canonical"', $p) === $count('rel="canonical"', $baseline), '');
$medBase = fn (int $pid): string => basename((string)parse_url((string)(($ws('pwg.images.getInfo', ['image_id' => $pid])['result']['derivatives']['medium']['url'] ?? '')), PHP_URL_PATH));   // the file name of a photo's medium picture
$al = (string)$page('/index.php?/category/' . $OPEN)['body'];
$check('album page: one og:title "Open" and one CollectionPage', $count('property="og:title"', $al) === 1 && str_contains($al, 'content="Open"') && $count('"@type":"CollectionPage"', $al) === 1, substr($al, 0, 200));
$check('album page: has og:description (a sentence), og:image of a PUBLIC photo only (the first photo, not the level-1 one), twitter:image', str_contains($al, 'property="og:description"') && str_contains($al, 'content="Photos from the album Open') && $count('property="og:image"', $al) === 1 && $count('name="twitter:image"', $al) === 1 && str_contains($al, $medBase($P1)) && !str_contains($al, $medBase($P2)) && !str_contains($al, $medBase($P3)), implode(' | ', (array)(preg_match_all('#<meta[^>]+(?:og:|twitter:)[^>]*>#', $al, $mm) ? $mm[0] : [])));
$check('the home page gets none', !str_contains((string)$page('/index.php')['body'], 'og:title'));
$check('a logged-in administrator viewing the level-1 photo and the private-album photo gets no tags (never advertised)', !str_contains((string)$page($photoUrl($P2), true)['body'], 'og:title') && !str_contains((string)$page($photoUrl($P3), true)['body'], 'og:title'));
$check('an admin page is never touched', !str_contains((string)$page('/admin.php', true)['body'], 'og:title'));

// ---- redirects ---------------------------------------------------------------------------------------------------------------------
$consents(['read', 'sitemap', 'seo_tags', 'redirects']);
$ins = fn (string $src, string $dst, string $type) => $db->insert('redirections', ['project_id' => $id, 'source_url' => $src, 'target_url' => $dst, 'redirect_type' => $type, 'status' => 'active']);
$ins('/index.php?/category/999999', '/index.php?/category/' . $OPEN, '301'); $ins('/picture.php?/888888', '', '410'); $ins('/zzz-offsite', 'https://evil.example/', '301'); $ins('/index.php?/category/777777', $PW . '/index.php?/category/' . $OPEN, '308');
PiwigoPlugin::handleJob(['site_id' => $id]); $s = PiwigoPlugin::status($id);
$check('Sitewright sees the redirects switch on and pushed the rules (one POST, hash kept)', ($s['features']['redirects'] ?? false) === true && $s['last_status'] === 'ok', json_encode($s));
$r = $page('/index.php?/category/999999');
$check('a rule with the page in the query: 301 to the new album', $r['status'] === 301 && ($r['headers']['location'] ?? '') === '/index.php?/category/' . $OPEN, $r['status'] . ' ' . ($r['headers']['location'] ?? ''));
$r = $req('HEAD', '/index.php?/category/999999'); $check('a HEAD request is redirected too', $r['status'] === 301, (string)$r['status']);
$r = $page('/index.php?/category/777777'); $check('308 to an absolute address on the gallery itself is kept', $r['status'] === 308 && ($r['headers']['location'] ?? '') === $PW . '/index.php?/category/' . $OPEN, $r['status'] . ' ' . ($r['headers']['location'] ?? ''));
$r = $page('/picture.php?/888888'); $check('a 410 rule answers gone', $r['status'] === 410, (string)$r['status']);
$r = $page('/zzz-offsite'); $check('a rule sending visitors to another site was refused by the plugin (no redirect)', $r['status'] !== 301 && !str_contains((string)($r['headers']['location'] ?? ''), 'evil'), (string)$r['status']);
$check('the other pages and the web service are untouched', $page('/index.php?/category/' . $OPEN)['status'] === 200 && (int)$page('/ws.php?format=json&method=pwg.getVersion')['status'] === 200);
$consents(['read', 'sitemap', 'seo_tags']);
$r = $page('/index.php?/category/999999'); $check('redirects switched off again: the old address is a 404 again (no redirect)', $r['status'] === 404, (string)$r['status']);
$consents(['read', 'sitemap', 'seo_tags']);

// ---- media_write ----------------------------------------------------------------------------------------------------------------
$info = fn (int $pid) => (array)($ws('pwg.images.getInfo', ['image_id' => $pid])['result'] ?? []);
$tagNames = fn (array $i) => array_values(array_map(fn ($t) => $t['name'], (array)($i['tags'] ?? [])));
$consents(['read', 'sitemap', 'seo_tags', 'redirects']);
try { PiwigoPlugin::post($id, '/photos', ['batch' => str_repeat('a', 24), 'items' => [['id' => $P1, 'title' => 'x']]]); $refused = false; } catch (JobFailedException $e) { $refused = str_contains($e->getMessage(), 'media_write'); }
$check('media_write off: the plugin refuses a write (403, nothing changes)', $refused && ($info($P1)['name'] ?? '') === 'Fish market');
$consents(['read', 'sitemap', 'seo_tags', 'redirects', 'media_write']);
$b = bin2hex(random_bytes(12)); $before1 = $info($P1); $before2 = $info($P2);
$r = PiwigoPlugin::post($id, '/photos', ['batch' => $b, 'items' => [['id' => $P1, 'title' => 'The fish market', 'description' => 'Not written: it has one', 'expect_name' => 'Fish market'], ['id' => $P2, 'title' => 'Never written', 'description' => 'A family at the market', 'tags' => ['market', 'family'], 'expect_name' => 'not the current name'], ['id' => 999999, 'title' => 'x']]]);
$res = array_column($r['results'], null, 'id');
$check('a photo whose title still matches gets the new title; its description is NOT replaced because it already has one', ($res[$P1]['set'] ?? []) === ['title'], json_encode($res[$P1] ?? null));
$check('a photo whose title changed since the scan keeps its title; the empty description and the missing tags are written', ($res[$P2]['set'] ?? []) === ['description', 'tags'], json_encode($res[$P2] ?? null));
$check('a photo that does not exist is reported, not an error for the batch', ($res[999999]['error'] ?? '') === 'No such photo', json_encode($res[999999] ?? null));
$i1 = $info($P1); $i2 = $info($P2); $t2 = $tagNames($i2); sort($t2);
$check('Piwigo shows the new title and the untouched comment, the other title untouched, the description and the tags', ($i1['name'] ?? '') === 'The fish market' && ($i1['comment'] ?? '') === ($before1['comment'] ?? '?') && ($i2['name'] ?? '') === ($before2['name'] ?? '?') && ($i2['comment'] ?? '') === 'A family at the market' && $t2 === ['family', 'market'], json_encode([$i1['name'] ?? null, $i1['comment'] ?? null, $i2['comment'] ?? null, $t2]));
$u = PiwigoPlugin::post($id, '/photos/undo', ['batch' => $b]); $i1 = $info($P1); $i2 = $info($P2);
$check('undo puts the old title back and removes the description and tags it added', ($i1['name'] ?? '') === ($before1['name'] ?? '?') && ($i2['comment'] ?? 'x') === (string)($before2['comment'] ?? '') && $tagNames($i2) === [], json_encode([$i1['name'] ?? null, $i2['comment'] ?? null, $tagNames($i2), $u]));
$u2 = PiwigoPlugin::post($id, '/photos/undo', ['batch' => $b]); $check('a second undo of the same batch does nothing', ($u2['results'] ?? null) === []);
$b2 = bin2hex(random_bytes(12)); PiwigoPlugin::post($id, '/photos', ['batch' => $b2, 'items' => [['id' => $P1, 'title' => 'Second try', 'expect_name' => 'Fish market']]]);
$ws('pwg.images.setInfo', ['image_id' => $P1, 'name' => 'Edited by a person', 'single_value_mode' => 'replace']);   // someone edits the title after Sitewright wrote it
$u3 = PiwigoPlugin::post($id, '/photos/undo', ['batch' => $b2]);
$check('undo leaves a title a person changed since (reports it as kept)', ($info($P1)['name'] ?? '') === 'Edited by a person' && ($u3['results'][0]['kept'] ?? []) === ['title'], json_encode($u3['results'] ?? null));
$ws('pwg.images.setInfo', ['image_id' => $P1, 'name' => (string)($before1['name'] ?? 'Fish market'), 'single_value_mode' => 'replace']);
$check('the gallery is back to how it was before these checks', ($info($P1)['name'] ?? '') === ($before1['name'] ?? '?') && ($info($P1)['comment'] ?? '') === ($before1['comment'] ?? '?'));
$consents(['read', 'sitemap', 'seo_tags', 'redirects']);

// ---- noindex ------------------------------------------------------------------------------------------------------------------
$all = ['read', 'sitemap', 'seo_tags', 'redirects'];
$consents(array_merge($all, ['noindex']));
$r = PiwigoPlugin::post($id, '/noindex', ['rules' => ['*lang=*', '/index.php?/tag*', 'bad line'], 'version' => 'e2e']);
$check('Sitewright pushes the do-not-index rules; the plugin keeps the clean ones', ($r['accepted'] ?? null) === 2 && ($r['received'] ?? null) === 3, json_encode($r));
$h = fn (string $path) => (string)($page($path)['headers']['x-robots-tag'] ?? '');
$check('a language variant gets X-Robots-Tag: noindex, the same page without it does not', str_contains($h('/index.php?/categories&lang=sl_SI'), 'noindex') && $h('/index.php?/categories') === '', $h('/index.php?/categories&lang=sl_SI') . ' | ' . $h('/index.php?/categories'));
$check('a path rule with a wildcard works, the page itself is still shown (200)', str_contains($h('/index.php?/tags'), 'noindex') && (int)$page('/index.php?/categories&lang=sl_SI')['status'] === 200);
$check('the web service and the admin are never touched', $h('/ws.php?format=json&method=pwg.getVersion&lang=x') === '' && $h('/admin.php?lang=x') === '');
$consents($all);
$check('noindex switched off: no header any more', $h('/index.php?/categories&lang=sl_SI') === '');

// ---- robots.txt -----------------------------------------------------------------------------------------------------------------
$consents($all);
try { PiwigoPlugin::post($id, '/robots', ['text' => "User-agent: *\nDisallow: /nope/\n"], 'robots'); $refused = false; } catch (JobFailedException $e) { $refused = str_contains($e->getMessage(), '"robots"'); }
$check('robots off: the plugin refuses to write robots.txt and no file appears', $refused && (int)$page('/robots.txt')['status'] === 404);
$consents(array_merge($all, ['robots']));
$st = PiwigoPlugin::call($id, 'GET', '/robots', null, 'robots'); $check('robots on: the plugin reports the gallery is at the top of the website and writable', ($st['at_root'] ?? null) === true && ($st['writable'] ?? null) === true && ($st['managed'] ?? null) === false, json_encode($st));
$text = "# robots.txt, managed with Sitewright\nUser-agent: *\nDisallow: /admin.php\n\nSitemap: https://g.example/s.xml\n";
PiwigoPlugin::post($id, '/robots', ['text' => $text], 'robots'); $got = $page('/robots.txt');
$check('the file is served at /robots.txt exactly as sent, and the plugin says it is managed', (int)$got['status'] === 200 && trim((string)$got['body']) === trim($text) && (PiwigoPlugin::call($id, 'GET', '/robots', null, 'robots')['managed'] ?? null) === true, substr((string)$got['body'], 0, 120));
PiwigoPlugin::post($id, '/robots', ['text' => null], 'robots');
$check('removing it takes the file away again (there was none before)', (int)$page('/robots.txt')['status'] === 404);
$consents($all);

// ---- another plugin that already prints Open Graph and an ImageObject ------------------------------------------------------------
foreach (['install', 'activate'] as $act) { $r = $ws('pwg.plugins.performAction', ['action' => $act, 'plugin' => 'fakeog']); }
$p = (string)$page($photoUrl($P1))['body'];
$check('with another plugin printing og:title and an ImageObject: still exactly one of each (theirs), and our twitter tags are added', $count('property="og:title"', $p) === 1 && str_contains($p, 'content="THEIRS"') && $count('"@type":"ImageObject"', $p) === 1 && $count('name="twitter:card"', $p) === 1, substr($p, 0, 300));
$ws('pwg.plugins.performAction', ['action' => 'deactivate', 'plugin' => 'fakeog']);

// ---- consents back off ------------------------------------------------------------------------------------------------------------
$consents([]);
$now = $norm((string)$page($photoUrl($P1))['body']);
$check('turning every consent off again removes its effect on the next page load (page identical to the beginning, sitemap 404, 404s refused)', $now === $baseline && (int)$page('/plugins/sitewright/sitemap.php')['status'] === 404 && $signed('/404s') === 403, $firstDiff($now, $baseline));

// ---- deactivating the plugin -------------------------------------------------------------------------------------------------------
$consents(['read', 'sitemap', 'seo_tags']);
$ws('pwg.plugins.performAction', ['action' => 'deactivate', 'plugin' => 'sitewright']);
$now = $norm((string)$page($photoUrl($P1))['body']);
$check('deactivated with every consent on: the page is Piwigo\'s own again, the sitemap and the api answer nothing', $now === $baseline && (int)$page('/plugins/sitewright/sitemap.php')['status'] === 404 && $signed('/status') !== 200, $firstDiff($now, $baseline) . ' sitemap=' . $page('/plugins/sitewright/sitemap.php')['status'] . ' status=' . $signed('/status'));
$ws('pwg.plugins.performAction', ['action' => 'activate', 'plugin' => 'sitewright']);
$check('activated again: the saved consents are still there and work', str_contains((string)$page($photoUrl($P1))['body'], 'og:title'));

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
