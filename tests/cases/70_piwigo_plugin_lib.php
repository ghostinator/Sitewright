<?php
use Sitewright\Core\SiteSync;
use SitewrightPiwigo\{Api, Consents, NotFoundLog, Signature};

// The Piwigo plugin's own classes (agent/piwigo/sitewright/include) are plain PHP with no Piwigo calls, so they run here; the parts that need a real Piwigo run in tests/docker/piwigo-e2e.sh.
foreach (glob(__DIR__ . '/../../agent/piwigo/sitewright/include/*.php') ?: [] as $f) { require_once $f; }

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
