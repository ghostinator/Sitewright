<?php
use Sitewright\Core\SiteSync;
use SitewrightPiwigo\{Api, Consents, NotFoundLog, Signature, Sitemap, Tags, Visibility};

// The Piwigo plugin's own classes (agent/piwigo/sitewright/include) are plain PHP with no Piwigo calls, so they run here; the parts that need a real Piwigo run in tests/docker/piwigo-e2e.sh.
foreach (glob(__DIR__ . '/../../agent/piwigo/sitewright/include/*.php') ?: [] as $f) { require_once $f; }

if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb();
$SECRET = str_repeat('ab', 32);
$sig = function (string $method = 'GET', string $route = '/sitewright/v1/status', string $body = '', ?int $t = null, string $n = 'aaaaaaaaaaaaaaaa', ?string $secret = null) use ($SECRET): string {
    $t ??= 1000000000; $secret ??= $SECRET;
    return 't=' . $t . ',n=' . $n . ',s=' . SiteSync::sign($secret, $method, $route, $t, $n, $body);
};
$never = fn (string $k): bool => false;

test('plugin signature: what Sitewright signs with SiteSync::sign verifies; wrong secret, other body, other route, stale time, bad header are each refused', function () use ($SECRET, $sig, $never) {
    $now = 1000000000;
    eq(null, Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $sig(), '', $now, $never));
    eq('Bad signature', Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $sig(secret: str_repeat('cd', 32)), '', $now, $never));
    eq('Bad signature', Signature::verify($SECRET, 'POST', '/sitewright/v1/status', $sig(body: '{"a":1}'), '{"a":2}', $now, $never));
    eq('Bad signature', Signature::verify($SECRET, 'GET', '/sitewright/v1/statuS', $sig(), '', $now, $never));
    eq('Stale signature', Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $sig(), '', $now + 301, $never));
    eq(null, Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $sig(), '', $now + 299, $never));
    foreach (['', 'garbage', 't=1,n=aa,s=bb', 't=1000000000,n=aaaaaaaaaaaaaaaa,s=' . str_repeat('z', 64)] as $bad) {
        eq('Bad signature', Signature::verify($SECRET, 'GET', '/sitewright/v1/status', $bad, '', $now, $never), $bad);
    }
    eq('Bad signature', Signature::verify('', 'GET', '/sitewright/v1/status', $sig(secret: ''), '', $now, $never), 'no secret set: nothing verifies');
});
test('plugin signature: the same signature twice is a replay; two different nonces in one second are both fine', function () use ($SECRET, $sig) {
    $used = []; $seen = function (string $k) use (&$used): bool { if (isset($used[$k])) { return true; } $used[$k] = 1; return false; };
    $now = 1000000000;
    eq(null, Signature::verify($SECRET, 'GET', '/r', $sig('GET', '/r'), '', $now, $seen));
    eq('Replay', Signature::verify($SECRET, 'GET', '/r', $sig('GET', '/r'), '', $now, $seen));
    eq(null, Signature::verify($SECRET, 'GET', '/r', $sig('GET', '/r', '', null, 'bbbbbbbbbbbbbbbb'), '', $now, $seen));
});
test('plugin consents: all three are off unless stored as a real boolean true; unknown keys are dropped; require() answers a 403 body for an off consent', function () {
    eq(['read' => false, 'sitemap' => false, 'seo_tags' => false], Consents::normalize(null));
    eq(['read' => false, 'sitemap' => false, 'seo_tags' => false], Consents::normalize('{bad json'));
    eq(['read' => false, 'sitemap' => true, 'seo_tags' => false], Consents::normalize(['read' => 1, 'sitemap' => true, 'x' => true]));
    eq(['read' => true, 'sitemap' => false, 'seo_tags' => false], Consents::normalize('{"read":true}'));
    eq(null, Consents::require(['read' => true, 'sitemap' => false, 'seo_tags' => false], 'read'));
    $e = Consents::require(['read' => false, 'sitemap' => false, 'seo_tags' => false], 'sitemap');
    eq('sitewright_consent', $e['code']); ok(str_contains($e['message'], 'sitemap'));
});

test('plugin consents from the settings form: only boxes that are ticked turn on; nothing posted means all off', function () {
    eq(['read' => false, 'sitemap' => false, 'seo_tags' => false], Consents::fromPost([]));
    eq(['read' => true, 'sitemap' => false, 'seo_tags' => true], Consents::fromPost(['consent' => ['read' => '1', 'seo_tags' => 'on', 'bogus' => '1']]));
    eq(['read' => false, 'sitemap' => false, 'seo_tags' => false], Consents::fromPost(['consent' => 'read']));
});
test('plugin 404 log: only a 404 on a public page is logged; the plugin, the web service and the admin are not; a long query is cut, never refused', function () {
    ok(NotFoundLog::shouldLog(404, '/picture.php?/12/category/3')); ok(NotFoundLog::shouldLog(404, '/gallery/index.php?/category/9999'));
    foreach ([[200, '/index.php'], [500, '/index.php'], [404, '/ws.php?format=json'], [404, '/plugins/sitewright/api.php?route=x'], [404, '/admin.php?page=plugins'], [404, '']] as [$st, $u]) { ok(!NotFoundLog::shouldLog($st, $u), "$st $u"); }
    eq(NotFoundLog::clean('/index.php?/category/' . str_repeat('a', 3000)), '/index.php?/category/' . str_repeat('a', 190)); eq(NotFoundLog::clean("/a\x00b\n"), '/ab');
});
$apiReq = function (string $route, string $method = 'GET', ?string $header = null, string $body = '') {
    $now = 1000000000; $t = $now; $n = 'cccccccccccccccc'; $secret = str_repeat('ab', 32);
    $h = $header ?? 't=' . $t . ',n=' . $n . ',s=' . SiteSync::sign($secret, $method, $route, $t, $n, $body);
    return ['method' => $method, 'route' => $route, 'signature' => $h, 'body' => $body, 'now' => $now, 'query' => []];
};
$apiDeps = function (array $consents = []) {
    return ['secret' => str_repeat('ab', 32), 'consents' => Consents::normalize($consents), 'seen' => fn (string $k): bool => false, 'version' => '1.0.0', 'piwigo_version' => '16.5.0', 'sitemap_url' => 'https://g.example/plugins/sitewright/sitemap.php',
        'notFounds' => fn (int $since, int $limit): array => ['items' => [['seq' => 7, 'uri' => '/x', 'referer' => '', 'hits' => 2, 'last_seen' => '2026-11-30 10:00:00']], 'max_seq' => 7],
        'inventory' => fn (): array => ['albums' => 2, 'photos' => 10, 'photos_public' => 8, 'photos_private' => 2, 'photos_without_comment' => 4]];
};
test('plugin api: a bad signature is 401 with only "Bad signature"; status needs no consent and shows consents and (only when sitemap is on) the sitemap address; other methods are 405', function () use ($apiReq, $apiDeps) {
    $r = Api::handle($apiReq('/sitewright/v1/status', 'GET', 'nonsense'), $apiDeps()); eq([$r['status'], $r['body']['message']], [401, 'Bad signature']); ok(!isset($r['body']['plugin_version']));
    $r = Api::handle($apiReq('/sitewright/v1/status'), $apiDeps()); eq($r['status'], 200); eq($r['body']['features'], ['read' => false, 'sitemap' => false, 'seo_tags' => false]); eq([$r['body']['plugin_version'], $r['body']['sitemap_url']], ['1.0.0', null]);
    $r = Api::handle($apiReq('/sitewright/v1/status'), $apiDeps(['sitemap' => true])); eq($r['body']['sitemap_url'], 'https://g.example/plugins/sitewright/sitemap.php');
    $r = Api::handle($apiReq('/sitewright/v1/status', 'POST', null, '{}'), $apiDeps()); eq($r['status'], 405);
    $r = Api::handle($apiReq('/sitewright/v1/nothing'), $apiDeps()); eq($r['status'], 404);
});
test('plugin api: 404s and inventory need the read consent (403 with the consent code and nothing else); with it they answer, the limit is clamped; a fault inside is a 500 with no detail', function () use ($apiReq, $apiDeps) {
    foreach (['/sitewright/v1/404s', '/sitewright/v1/inventory'] as $route) { $r = Api::handle($apiReq($route), $apiDeps()); eq([$r['status'], $r['body']['code']], [403, 'sitewright_consent']); eq(array_keys($r['body']), ['code', 'message']); }
    $r = Api::handle($apiReq('/sitewright/v1/404s'), $apiDeps(['read' => true])); eq([$r['status'], $r['body']['max_seq'], $r['body']['items'][0]['uri']], [200, 7, '/x']);
    $got = null; $d = $apiDeps(['read' => true]); $d['notFounds'] = function (int $s, int $l) use (&$got) { $got = [$s, $l]; return ['items' => [], 'max_seq' => 0]; };
    $req = $apiReq('/sitewright/v1/404s'); $req['query'] = ['since_seq' => '-5', 'limit' => '99999']; Api::handle($req, $d); eq($got, [0, 500]);
    $d['inventory'] = function () { throw new RuntimeException('secret path /var/x'); }; $r = Api::handle($apiReq('/sitewright/v1/inventory'), $d); eq($r['status'], 500); ok(!str_contains(json_encode($r['body']), '/var/x'));
});

test('sitemap xml: values are escaped and the result parses; photos carry image entries; more than 45000 urls need an index', function () {
    $xml = Sitemap::urlset([['loc' => 'https://g.example/picture.php?/1&x=<a>', 'lastmod' => '2026-11-30', 'images' => [['loc' => 'https://g.example/i/1.jpg', 'title' => 'Fish & "chips" <b>']]], ['loc' => 'https://g.example/index.php?/category/2', 'lastmod' => null, 'images' => []], ['loc' => 'https://g.example/p/3']]);
    $d = simplexml_load_string($xml); ok($d !== false, 'parses'); eq(count($d->url), 3);
    $img = $d->url[0]->children('http://www.google.com/schemas/sitemap-image/1.1'); eq((string)$img->image->title, 'Fish & "chips" <b>'); eq((string)$d->url[0]->loc, 'https://g.example/picture.php?/1&x=<a>');
    ok(!isset($d->url[1]->lastmod) && !isset($d->url[2]->lastmod), 'no empty lastmod');
    $idx = simplexml_load_string(Sitemap::index(['https://g.example/s.php?page=1', 'https://g.example/s.php?page=2'], 1000000000)); eq(count($idx->sitemap), 2); eq(Sitemap::PER_FILE, 45000);
    eq(Sitemap::pages(45000), 1); eq(Sitemap::pages(45001), 2); eq(Sitemap::pages(0), 1);
});
test('public means level 0 and in a public album with no private parent: a private photo, a level-1 photo and one only in a private or hidden-parent album are in no list and no count', function () use ($db) {
    $p = 'swpw_'; foreach (['images', 'categories', 'image_category'] as $t) { $db->query("DROP TABLE IF EXISTS `$p$t`"); }
    $db->query("CREATE TABLE `{$p}images` (id INT PRIMARY KEY, level TINYINT NOT NULL DEFAULT 0, name VARCHAR(100), file VARCHAR(100), path VARCHAR(200), comment TEXT NULL, date_available DATETIME NULL, width INT NULL, height INT NULL, rotation TINYINT NULL, representative_ext VARCHAR(4) NULL)");
    $db->query("CREATE TABLE `{$p}categories` (id INT PRIMARY KEY, name VARCHAR(100), status VARCHAR(10) NOT NULL DEFAULT 'public', uppercats VARCHAR(200) NOT NULL, visible VARCHAR(5) NOT NULL DEFAULT 'true', permalink VARCHAR(64) NULL)");
    $db->query("CREATE TABLE `{$p}image_category` (image_id INT, category_id INT, PRIMARY KEY (image_id, category_id))");
    foreach ([[1, 'Open'], [2, 'Priv'], [3, 'Child of private']] as [$id, $n]) { $db->query("INSERT INTO `{$p}categories` VALUES ($id, '$n', " . ($id === 2 ? "'private'" : "'public'") . ", '" . ($id === 3 ? '2,3' : (string)$id) . "', 'true', NULL)"); }
    foreach ([[10, 0, 1], [11, 1, 1], [12, 0, 2], [13, 0, 3], [14, 0, null]] as [$id, $lvl, $cat]) { $db->query("INSERT INTO `{$p}images` VALUES ($id, $lvl, 'p$id', 'f$id.jpg', './g/f$id.jpg', NULL, NULL, NULL, NULL, NULL, NULL)"); if ($cat) { $db->query("INSERT INTO `{$p}image_category` VALUES ($id, $cat)"); } }
    $db->query("INSERT INTO `{$p}categories` VALUES (4, 'Locked', 'public', '4', 'false', NULL)"); $db->query("INSERT INTO `{$p}images` VALUES (15, 0, 'p15', 'f15.jpg', './g/f15.jpg', NULL, NULL, NULL, NULL, NULL, NULL)"); $db->query("INSERT INTO `{$p}image_category` VALUES (15, 4)");
    $db->query("INSERT INTO `{$p}image_category` VALUES (12, 1)");   // 12 is in a private album AND in a public one: public
    $ids = array_map(fn ($r) => (int)$r['id'], $db->fetchAll(Sitemap::publicPhotoSql($p)));
    eq($ids, [10, 12], 'level 1 (11), only-in-child-of-private (13), in no album (14) and only in a locked album (15) are out');
    eq(array_map(fn ($r) => (int)$r['id'], $db->fetchAll('SELECT i.id FROM `' . $p . 'images` i WHERE ' . Visibility::publicPhotoCondition($p) . ' ORDER BY i.id')), [10, 12]);
    eq(array_map(fn ($r) => (int)$r['id'], $db->fetchAll(Sitemap::publicAlbumSql($p))), [1], 'private album 2 and its child 3 are out');
    foreach (['images', 'categories', 'image_category'] as $t) { $db->query("DROP TABLE `$p$t`"); }
});

$photo = ['url' => 'https://g.example/picture.php?/12', 'title' => 'Fish "market"', 'description' => 'Early <b>morning</b> & busy', 'image' => 'https://g.example/_data/i/12-me.jpg', 'image_w' => 800, 'image_h' => 600, 'site_name' => 'Gallery'];
$ld = function (string $block): array { preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $block, $m); return array_map(fn ($j) => json_decode($j, true), $m[1]); };
test('seo tags for a photo: Open Graph, Twitter and one ImageObject with the exact keys; never a description or canonical (Piwigo prints those)', function () use ($photo, $ld) {
    $b = Tags::forPhoto($photo);
    foreach (['og:title', 'og:url', 'og:image', 'og:image:width', 'og:site_name', 'og:type', 'og:description', 'twitter:card', 'twitter:image'] as $k) { ok(str_contains($b, '"' . $k . '"'), $k); }
    ok(!str_contains($b, 'name="description"') && !str_contains($b, 'rel="canonical"') && !str_contains($b, 'name="keywords"'));
    $j = $ld($b); eq(count($j), 1); eq($j[0]['@type'], 'ImageObject'); eq($j[0]['contentUrl'], $photo['image']); eq($j[0]['url'], $photo['url']); eq($j[0]['name'], 'Fish "market"'); eq($j[0]['description'], 'Early morning & busy');
    ok(str_contains($b, 'content="Fish &quot;market&quot;"'), 'attribute values are escaped'); ok(!str_contains($b, '<b>'), 'tags in the description are stripped');
});
test('seo tags: a title that tries to close the script or a tag cannot; an empty description gets a plain sentence; an album is a CollectionPage', function () use ($photo, $ld) {
    $b = Tags::forPhoto(['title' => '</script><script>alert(1)</script>', 'description' => ''] + $photo);
    eq(substr_count(strtolower($b), '</script>'), 1, 'only our own closing tag'); eq($ld($b)[0]['name'], '</script><script>alert(1)</script>'); ok(str_contains($b, 'og:description'), 'an empty description gets a plain sentence, escaped');
    $e = Tags::forAlbum(['url' => 'https://g.example/x', 'title' => 'Museums', 'description' => '', 'site_name' => 'Art']); ok(str_contains($e, 'content="Photos from the album Museums on Art."') && str_contains($e, 'twitter:description'), 'an album without a description gets one');
    $a = Tags::forAlbum(['url' => 'https://g.example/index.php?/category/2', 'title' => 'Mountains', 'description' => 'Peaks', 'image' => 'https://g.example/_data/i/x.jpg', 'image_w' => 0, 'image_h' => 0, 'site_name' => 'Gallery']);
    eq($ld($a)[0]['@type'], 'CollectionPage'); eq($ld($a)[0]['name'], 'Mountains'); ok(!str_contains($a, 'og:image:width'), 'unknown size: no size tags');
});
test('seo tags: only the groups the page lacks are added, once; a page without a head is left alone', function () use ($photo, $ld) {
    $b = Tags::forPhoto($photo); $head = '<html><head><title>x</title></head><body></body></html>';
    $once = Tags::inject($head, Tags::missingOnly($head, $b)); eq(substr_count($once, 'property="og:title"'), 1); eq(count($ld($once)), 1);
    $twice = Tags::inject($once, Tags::missingOnly($once, $b)); eq($twice, $once, 'running it again adds nothing');
    $og = '<html><head><meta property="og:title" content="Theirs"></head></html>'; $r = Tags::inject($og, Tags::missingOnly($og, $b));
    eq(substr_count($r, 'og:title'), 1); eq(count($ld($r)), 1, 'their og group is kept, our JSON-LD still added'); ok(str_contains($r, 'name="twitter:card"'));
    $theirLd = '<head><script type="application/ld+json">{"@context":"https://schema.org", "@type" : "ImageObject","name":"T"}</script></head>'; $r = Tags::inject($theirLd, Tags::missingOnly($theirLd, $b)); eq(count($ld($r)), 1, 'their ImageObject is kept, ours skipped'); ok(str_contains($r, 'og:title'));
    $none = '<p>no head here</p>'; eq(Tags::inject($none, $b), $none);
    eq(Tags::missingOnly('<head><meta name="twitter:card" content="x"><meta property="og:title" content="y"><script type="application/ld+json">{"@type":"ImageObject"}</script></head>', $b), '', 'everything already there: nothing to add');
});
