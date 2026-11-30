<?php
use Sitewright\Core\{Config, Crypto, JobFailedException, JobRetryException, PiwigoPlugin, ResponseException};

// Sitewright's side of the Piwigo plugin: pairing (its own table, not the WordPress secret), the signed call, what a sync keeps. The plugin itself is faked here.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); Config::set('limits.crawl_delay_ms', 0);
$G = 'https://gallery.example'; $SECRET = str_repeat('0123456789abcdef', 4);
$url = fn (string $route, string $q = '') => "$G/plugins/sitewright/api.php?route=" . rawurlencode('/sitewright/v1' . $route) . $q;
$json = fn (array $d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$status = fn (array $o = []) => $json($o + ['plugin_version' => '1.0.0', 'features' => ['read' => false, 'sitemap' => false, 'seo_tags' => false], 'sitemap_url' => null, 'piwigo_version' => '16.5.0', 'time' => time()]);
$reset = function () use ($db, $SECRET) {
    foreach (['sites', 'site_piwigo_plugin', '404_monitor', 'jobs', 'rate_limits', 'alert_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'Gallery', 'base_url' => 'https://gallery.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    PiwigoPlugin::pair($id, $SECRET); return $id;
};

test('pair: the secret is kept encrypted, status never shows it, a secret that is not 64 hex characters is refused, unpair removes everything', function () use ($db, $SECRET, $reset) {
    $id = $reset(); $s = PiwigoPlugin::status($id);
    eq([$s['paired'], $s['version'], $s['features']], [true, null, ['read' => false, 'sitemap' => false, 'seo_tags' => false]]); ok(!str_contains(json_encode($s), $SECRET));
    $raw = (string)$db->fetchOne('SELECT secret_enc FROM sw_site_piwigo_plugin WHERE site_id = :s', ['s' => $id])['secret_enc']; ok(!str_contains($raw, $SECRET)); eq(Crypto::decrypt($raw, 'piwigo_plugin:' . $id), $SECRET);
    foreach ([substr($SECRET, 1), $SECRET . 'a', str_repeat('g', 64), ''] as $bad) { throws(ResponseException::class, fn () => PiwigoPlugin::pair($id, $bad)); }
    PiwigoPlugin::unpair($id); eq(PiwigoPlugin::status($id)['paired'], false); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_piwigo_plugin')['n'], 0);
});
test('sync: signs the request the way the plugin checks it, keeps version and only boolean consents, only a sitemap address on the gallery itself', function () use ($G, $SECRET, $url, $status, $reset) {
    $id = $reset(); $seen = null;
    fakeWeb([$url('/status') => function ($r) use (&$seen, $status, $G) { $seen = $r; return $status(['features' => ['read' => false, 'sitemap' => true, 'seo_tags' => 'yes', 'other' => true], 'sitemap_url' => "$G/plugins/sitewright/sitemap.php"]); }]);
    PiwigoPlugin::handleJob(['site_id' => $id]); $s = PiwigoPlugin::status($id);
    eq([$s['version'], $s['features'], $s['sitemap_url'], $s['last_status']], ['1.0.0', ['read' => false, 'sitemap' => true, 'seo_tags' => false], "$G/plugins/sitewright/sitemap.php", 'ok']);
    $h = implode(' ', $seen['headers']); ok(preg_match('/X-Sitewright-Signature: t=(\d+),n=([a-f0-9]{24}),s=([a-f0-9]{64})/', $h, $m) === 1, $h);
    eq($m[3], \Sitewright\Core\SiteSync::sign($SECRET, 'GET', '/sitewright/v1/status', (int)$m[1], $m[2], ''), 'the signature covers method, route, time, nonce and body'); ok(!str_contains($seen['url'], $SECRET));
    fakeWeb([$url('/status') => $status(['sitemap_url' => 'https://evil.example/sitemap.xml'])]); PiwigoPlugin::handleJob(['site_id' => $id]); eq(PiwigoPlugin::status($id)['sitemap_url'], null, 'another host is dropped');
});
test('sync: a plugin older than 1.0.0 is told to update and nothing else is asked; a refused secret and a missing plugin each say what to check', function () use ($url, $status, $json, $reset) {
    $id = $reset(); fakeWeb([$url('/status') => $status(['plugin_version' => '0.9.0'])]); PiwigoPlugin::handleJob(['site_id' => $id]);
    $s = PiwigoPlugin::status($id); eq($s['last_status'], 'error'); ok(str_contains((string)$s['last_error'], '1.0.0'), (string)$s['last_error']); eq(count($GLOBALS['__calls']), 1);
    fakeWeb([$url('/status') => $json(['message' => 'Bad signature'], 401)]); $e = throws(JobFailedException::class, fn () => PiwigoPlugin::handleJob(['site_id' => $id])); ok(str_contains($e->getMessage(), 'secret'), $e->getMessage());
    fakeWeb([]); $e = throws(JobFailedException::class, fn () => PiwigoPlugin::handleJob(['site_id' => $id])); ok(str_contains($e->getMessage(), 'install'), $e->getMessage());
    fakeWeb([$url('/status') => [503, [], 'busy']]); throws(JobRetryException::class, fn () => PiwigoPlugin::handleJob(['site_id' => $id]));
});
test('sync with read on: 404s go to the 404 monitor for this site (ignored paths skipped), the cursor moves, the inventory is kept as clamped numbers; with read off neither is asked', function () use ($db, $url, $status, $json, $reset) {
    $id = $reset(); Config::set('monitor.ignore_patterns', ['/favicon.ico']);
    fakeWeb([$url('/status') => $status(['features' => ['read' => true, 'sitemap' => false, 'seo_tags' => false]]),
        $url('/404s', '&since_seq=0&limit=500') => $json(['items' => [['seq' => 4, 'uri' => '/picture.php?/9/gone', 'referer' => 'https://x.example/a', 'hits' => 3, 'last_seen' => '2026-11-30 10:00:00'], ['seq' => 5, 'uri' => 'no-slash', 'hits' => 1], ['seq' => 6, 'uri' => '/favicon.ico', 'hits' => 1]], 'max_seq' => 6]),
        $url('/inventory') => $json(['albums' => 5, 'photos' => 4000, 'photos_public' => 3900, 'photos_private' => 100, 'photos_without_comment' => 99999999999, 'junk' => 1])]);
    PiwigoPlugin::handleJob(['site_id' => $id]); $s = PiwigoPlugin::status($id);
    $rows = $db->fetchAll('SELECT project_id, uri, hits FROM sw_404_monitor'); eq(array_map(fn ($r) => [(int)$r['project_id'], $r['uri'], (int)$r['hits']], $rows), [[$id, '/picture.php?/9/gone', 3]]);
    eq($s['inventory']['photos_public'], 3900); eq($s['inventory']['photos_without_comment'], 2000000000); ok(!isset($s['inventory']['junk']));
    eq((int)$db->fetchOne('SELECT cursor_seq FROM sw_site_piwigo_plugin WHERE site_id = :s', ['s' => $id])['cursor_seq'], 6);
    fakeWeb([$url('/status') => $status()]); PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($GLOBALS['__calls']), 1, 'read off: only the status call');
});
test('sync: a 403 sitewright_consent on an optional route is not an error; scheduleDue queues one job for a paired site that is due and not twice', function () use ($db, $url, $status, $json, $reset) {
    $id = $reset();
    fakeWeb([$url('/status') => $status(['features' => ['read' => true, 'sitemap' => false, 'seo_tags' => false]]), $url('/404s', '&since_seq=0&limit=500') => $json(['code' => 'sitewright_consent', 'message' => 'off'], 403), $url('/inventory') => $json(['code' => 'sitewright_consent', 'message' => 'off'], 403)]);
    PiwigoPlugin::handleJob(['site_id' => $id]); eq(PiwigoPlugin::status($id)['last_status'], 'ok');
    $db->query('UPDATE sw_site_piwigo_plugin SET fetched_at = NULL'); eq(PiwigoPlugin::scheduleDue(), 1); eq(PiwigoPlugin::scheduleDue(), 0);
    $db->query('TRUNCATE sw_jobs'); $db->query('UPDATE sw_site_piwigo_plugin SET fetched_at = UTC_TIMESTAMP()'); eq(PiwigoPlugin::scheduleDue(), 0, 'just checked: not due');
});
