<?php
use Sitewright\Core\{Config, Crypto, DiscoursePlugin, JobFailedException, JobRetryException, SiteSync};

// Sitewright's side of the Discourse plugin (github.com/ghostinator/sitewright-discourse): the secret Sitewright makes, the signed calls, what a sync keeps. The plugin itself is faked here.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); Config::set('limits.crawl_delay_ms', 0);
$F = 'https://forum.example';
$url = fn (string $route, string $q = '') => "$F/sitewright/v1$route$q";
$json = fn (array $d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$status = fn (array $o = []) => $json($o + ['plugin_version' => '1.0.0', 'discourse_version' => '2026.12.0-latest', 'features' => ['read' => false, 'noindex' => false]]);
$reset = function () use ($db) {
    foreach (['sites', 'site_discourse_plugin', '404_monitor', 'jobs', 'rate_limits', 'alert_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'Forum', 'base_url' => 'https://forum.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    return [$id, DiscoursePlugin::pair($id)];
};

test('pair: Sitewright makes a 64-hex secret, keeps it encrypted, shows it once; status never has it; a new one replaces the old; unpair removes everything', function () use ($db, $reset) {
    [$id, $secret] = $reset(); ok(preg_match('/^[a-f0-9]{64}$/', $secret) === 1); $s = DiscoursePlugin::status($id);
    eq([$s['paired'], $s['version'], $s['features']], [true, null, ['read' => false, 'noindex' => false]]); ok(!str_contains(json_encode($s), $secret));
    $raw = (string)$db->fetchOne('SELECT secret_enc FROM sw_site_discourse_plugin')['secret_enc']; ok(!str_contains($raw, $secret)); eq(Crypto::decrypt($raw, 'discourse_plugin:' . $id), $secret);
    $second = DiscoursePlugin::pair($id); ok($second !== $secret); eq(Crypto::decrypt((string)$db->fetchOne('SELECT secret_enc FROM sw_site_discourse_plugin')['secret_enc'], 'discourse_plugin:' . $id), $second);
    DiscoursePlugin::unpair($id); eq(DiscoursePlugin::status($id)['paired'], false); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_discourse_plugin')['n'], 0);
});
test('sync: signs the request the way the plugin checks it, keeps the versions and only boolean switches', function () use ($url, $status, $reset) {
    [$id, $secret] = $reset(); $seen = null;
    fakeWeb([$url('/status') => function ($r) use (&$seen, $status) { $seen = $r; return $status(['features' => ['read' => false, 'noindex' => 'yes', 'other' => true]]); }]);
    DiscoursePlugin::handleJob(['site_id' => $id]); $s = DiscoursePlugin::status($id);
    eq([$s['version'], $s['discourse_version'], $s['features'], $s['last_status']], ['1.0.0', '2026.12.0-latest', ['read' => false, 'noindex' => false], 'ok']);
    $h = implode(' ', $seen['headers']); ok(preg_match('/X-Sitewright-Signature: t=(\d+),n=([a-f0-9]{24}),s=([a-f0-9]{64})/', $h, $m) === 1, $h);
    eq($m[3], SiteSync::sign($secret, 'GET', '/sitewright/v1/status', (int)$m[1], $m[2], '')); ok(!str_contains($seen['url'], $secret));
});
test('sync: an old plugin is told to update; a refused secret, a stale clock, a missing plugin and a busy forum each say what to do', function () use ($url, $status, $json, $reset) {
    [$id] = $reset(); fakeWeb([$url('/status') => $status(['plugin_version' => '0.9.0'])]); DiscoursePlugin::handleJob(['site_id' => $id]);
    $s = DiscoursePlugin::status($id); eq($s['last_status'], 'error'); ok(str_contains((string)$s['last_error'], '1.0.0'), (string)$s['last_error']); eq(count($GLOBALS['__calls']), 1);
    fakeWeb([$url('/status') => $json(['message' => 'Bad signature'], 401)]); $e = throws(JobFailedException::class, fn () => DiscoursePlugin::handleJob(['site_id' => $id])); ok(str_contains($e->getMessage(), 'sitewright_secret'), $e->getMessage());
    fakeWeb([$url('/status') => $json(['message' => 'Stale signature'], 401)]); $e = throws(JobFailedException::class, fn () => DiscoursePlugin::handleJob(['site_id' => $id])); ok(str_contains($e->getMessage(), 'clocks'), $e->getMessage());
    fakeWeb([]); $e = throws(JobFailedException::class, fn () => DiscoursePlugin::handleJob(['site_id' => $id])); ok(str_contains($e->getMessage(), 'sitewright_enabled'), $e->getMessage());
    fakeWeb([$url('/status') => [503, [], 'busy']]); throws(JobRetryException::class, fn () => DiscoursePlugin::handleJob(['site_id' => $id]));
    fakeWeb([$url('/status') => $json(['message' => 'Replay'], 401)]); throws(JobRetryException::class, fn () => DiscoursePlugin::handleJob(['site_id' => $id]));
});
test('sync: not-found paths are pulled only when the forum allows it, paths only, ignored ones dropped, the cursor moves, and the do-not-index rules go out once per change', function () use ($db, $url, $status, $json, $reset) {
    [$id] = $reset(); Config::set('monitor', ['ignore_patterns' => ['/favicon.ico']] + (array)Config::get('monitor')); $db->query('UPDATE sw_sites SET noindex_rules = :n WHERE id = :i', ['n' => "*lang=*\n/tag/*", 'i' => $id]); $posts = [];
    $items = [['seq' => 4, 'uri' => '/old/page', 'hits' => 3, 'last_seen' => '2026-12-04 10:00:00'], ['seq' => 5, 'uri' => 'https://evil.example/x', 'hits' => 1, 'last_seen' => '2026-12-04 10:00:00'], ['seq' => 6, 'uri' => '/favicon.ico', 'hits' => 9, 'last_seen' => '2026-12-04 10:00:00']];
    fakeWeb([$url('/status') => $status(['features' => ['read' => true, 'noindex' => true]]), $url('/404s', '?since_seq=0&limit=500') => $json(['items' => $items, 'max_seq' => 6]),
        $url('/noindex') => function ($r) use (&$posts) { $posts[] = json_decode($r['body'], true); return [200, ['Content-Type' => 'application/json'], '{"count":2}']; }]);
    DiscoursePlugin::handleJob(['site_id' => $id]);
    $rows = $db->fetchAll('SELECT uri, hits, referer FROM sw_404_monitor WHERE project_id = ' . $id); eq(array_column($rows, 'uri'), ['/old/page']); eq((int)$rows[0]['hits'], 3); eq($rows[0]['referer'], null);
    eq((int)$db->fetchOne('SELECT cursor_seq FROM sw_site_discourse_plugin')['cursor_seq'], 6); eq(count($posts), 1); eq($posts[0]['rules'], ['*lang=*', '/tag/*']);
    fakeWeb([$url('/status') => $status(['features' => ['read' => true, 'noindex' => true]]), $url('/404s', '?since_seq=6&limit=500') => $json(['items' => [], 'max_seq' => 6])]);
    DiscoursePlugin::handleJob(['site_id' => $id]); eq(count($GLOBALS['__calls']), 2, 'unchanged rules are not sent again');
    fakeWeb([$url('/status') => $status(['features' => ['read' => true, 'noindex' => false]]), $url('/404s', '?since_seq=6&limit=500') => $json(['message' => 'off', 'code' => 'sitewright_consent'], 403)]);
    DiscoursePlugin::handleJob(['site_id' => $id]); eq(DiscoursePlugin::status($id)['last_status'], 'ok');
});
test('the scheduler asks a paired forum once an hour, never twice at the same time', function () use ($db, $reset) {
    [$id] = $reset(); eq(DiscoursePlugin::scheduleDue(), 1); eq(DiscoursePlugin::scheduleDue(), 0, 'a job is already waiting');
    $db->query("UPDATE sw_jobs SET status = 'done'"); $db->query("UPDATE sw_site_discourse_plugin SET fetched_at = UTC_TIMESTAMP()"); eq(DiscoursePlugin::scheduleDue(), 0, 'asked a moment ago');
});
