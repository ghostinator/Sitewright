<?php
use Sitewright\Core\{Config, Crypto, Discourse, JobFailedException, WeeklySummary};

// A Discourse forum read through its admin API key: what is asked, what is kept, what happens when it fails, and who may do it.
$F = 'https://forum.example'; $KEY = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';
$json = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$forum = function (array $over = []) use ($F, $json) {
    $stats = ['topics_count' => 1200, 'topics_7_days' => 14, 'users_count' => 340, 'active_users_30_days' => 41, 'evil_key' => 5, 'posts_count' => '<script>', 'likes_count' => -4];
    return fakeWeb($over + [
        "$F/admin/version_check.json" => $json(['installed_version' => '3.4.1', 'latest_version' => '3.5.0', 'missing_versions_count' => 2, 'version_check_pending' => false, 'stale_data' => false]),
        "$F/admin/plugins.json" => $json(['plugins' => [['id' => 'discourse-solved', 'name' => 'discourse-solved', 'version' => '0.1', 'enabled' => true], ['name' => '<b>x</b>' . str_repeat('y', 200), 'version' => '1', 'enabled' => false], 'junk']]),
        "$F/admin/themes.json" => $json(['themes' => [['id' => 1, 'name' => 'Foundation', 'component' => false, 'remote_theme' => ['commits_behind' => 0]], ['id' => 2, 'name' => 'Tag Icons', 'component' => true, 'remote_theme' => ['commits_behind' => 12]], ['id' => 3, 'name' => 'Local only', 'remote_theme' => null]]]),
        "$F/admin/dashboard.json" => $json(['sections' => [['id' => 'x']], 'problems' => [['id' => 1, 'priority' => 'high', 'message' => 'Email is <a href="/admin/email">not working</a>', 'identifier' => 'email'], ['id' => 2, 'priority' => 'low', 'message' => "Slow\nupgrade"]]]),
        "$F/about.json" => $json(['about' => ['title' => "My <i>Forum</i>\n", 'stats' => $stats]]),
    ]);
};

test('read: the request is a GET with the key in headers only (never in the address); the picture is cleaned, capped and shaped', function () use ($F, $KEY, $forum, $json) {
    $seen = [];
    $forum(["$F/admin/version_check.json" => function ($r) use (&$seen, $json) { $seen[] = $r; return $json(['installed_version' => '3.4.1', 'latest_version' => '3.5.0', 'missing_versions_count' => 2]); }]);
    $d = Discourse::read($F, 'brandon_admin', $KEY);
    eq([$seen[0]['method'], $seen[0]['url']], ['GET', "$F/admin/version_check.json"]); ok(!str_contains($seen[0]['url'], $KEY), 'key not in address'); ok(in_array("Api-Key: $KEY", $seen[0]['headers'], true) && in_array('Api-Username: brandon_admin', $seen[0]['headers'], true));
    eq([$d['installed'], $d['latest'], $d['behind']], ['3.4.1', '3.5.0', 2]);
    eq(count($d['plugins']), 2); eq($d['plugins'][0], ['name' => 'discourse-solved', 'version' => '0.1', 'enabled' => true]); ok(mb_strlen($d['plugins'][1]['name']) <= 80 && !str_contains($d['plugins'][1]['name'], '<'), $d['plugins'][1]['name']);
    eq([$d['themes_total'], $d['themes_behind']], [3, [['name' => 'Tag Icons', 'component' => true, 'commits_behind' => 12]]]);
    eq($d['problems'], [['priority' => 'high', 'message' => 'Email is not working'], ['priority' => 'low', 'message' => 'Slow upgrade']]);
    eq($d['stats'], ['topics_count' => 1200, 'topics_7_days' => 14, 'users_count' => 340, 'active_users_30_days' => 41, 'likes_count' => 0], 'only the known counts, as numbers');
    ok(!str_contains((string)$d['title'], '<') && !str_contains((string)$d['title'], "\n"), (string)$d['title']);
    ok(!str_contains(json_encode($d), $KEY), 'the key is not in what is stored');
});

test('read: refusals say what to check and never repeat the key; an optional part that fails does not fail the check; odd answers are refused', function () use ($F, $KEY, $forum, $json) {
    foreach ([[403, 'refused the key'], [401, 'refused the key'], [404, 'does not look like a Discourse forum'], [500, 'HTTP 500'], [302, 'redirected']] as [$code, $say]) {
        $forum(["$F/admin/version_check.json" => [$code, ['Content-Type' => 'application/json', 'Location' => "$F/x"], '{"errors":["' . $KEY . '"]}']]);
        $e = throws(JobFailedException::class, fn () => Discourse::read($F, 'u', $KEY)); ok(str_contains($e->getMessage(), $say) && !str_contains($e->getMessage(), $KEY), "$code: " . $e->getMessage());
    }
    $forum(["$F/admin/version_check.json" => [404, ['Content-Type' => 'application/json'], '{"errors":["The requested URL or resource could not be found."],"error_type":"not_found"}']]);
    $e = throws(JobFailedException::class, fn () => Discourse::read($F, 'u', $KEY)); ok(str_contains($e->getMessage(), 'did not accept the key for administrator access') && $e->httpStatus === 403, $e->getMessage());
    foreach ([[200, 'not json at all'], [200, json_encode(['installed_version' => '<script>'])], [200, json_encode(['hello' => 'world'])], [200, json_encode(['installed_version' => str_repeat('1', 60)])]] as [$code, $body]) {
        $forum(["$F/admin/version_check.json" => [$code, ['Content-Type' => 'application/json'], $body]]); throws(JobFailedException::class, fn () => Discourse::read($F, 'u', $KEY));
    }
    $forum(["$F/admin/plugins.json" => [403, [], 'no'], "$F/admin/themes.json" => [500, [], 'no'], "$F/admin/dashboard.json" => [200, [], 'not json'], "$F/about.json" => [404, [], 'no']]);
    $d = Discourse::read($F, 'u', $KEY); eq([$d['installed'], $d['plugins'], $d['themes_behind'], $d['problems'], $d['stats']], ['3.4.1', [], [], [], []]);
    $forum(["$F/admin/version_check.json" => $json(['installed_version' => '3.4.1'])]); $d = Discourse::read($F, 'u', $KEY); eq([$d['latest'], $d['behind']], [null, 0], 'a forum that has not done its version check yet is not "behind"');
});

if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); $appKey = Crypto::generateKey(); Config::set('app_key', $appKey);
Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['updates_waiting', 'site_sync_failed']]);
seedAdmin('root', 'root passphrase long here', 'admin'); seedAdmin('ed', 'editor passphrase long here', 'editor');
$srv = startServer(['SW_APP_KEY' => $appKey]); $base = $srv['base'];
$reset = function () use ($db) { foreach (['sites', 'site_discourse', 'site_remote', 'jobs', 'rate_limits', 'alert_log'] as $t) { $db->query("TRUNCATE sw_$t"); } return (int)$db->insert('sites', ['name' => 'Forum', 'base_url' => 'https://forum.example', 'secret_enc' => '', 'sync_enabled' => 0]); };
$msgs = fn () => array_map(fn ($r) => (($p = json_decode($r['payload'], true))['event']) . ': ' . $p['message'], $db->fetchAll("SELECT payload FROM sw_jobs WHERE type = 'alert' ORDER BY id"));

test('connect: the key is stored encrypted and never returned; bad shapes are refused; a new key forgets what the old one read; disconnect deletes both', function () use ($reset, $db, $KEY, $forum) {
    $id = $reset(); Discourse::connect($id, 'brandon_admin', $KEY);
    ok(!str_contains(json_encode($db->fetchAll('SELECT * FROM sw_site_discourse')), $KEY), 'encrypted at rest');
    $forum(); Discourse::handleJob(['site_id' => $id]); $s = Discourse::status($id); eq([$s['connected'], $s['api_user'], $s['state'], $s['data']['installed']], [true, 'brandon_admin', 'ok', '3.4.1']); ok(!str_contains(json_encode($s), $KEY));
    foreach ([['', $KEY], ['a b', $KEY], ['ok', 'short'], ['ok', str_repeat('a', 20) . ' x'], ['ok', str_repeat('a', 200)]] as [$u, $k]) { throws(Sitewright\Core\ResponseException::class, fn () => Discourse::connect($id, $u, $k), "$u / $k"); }
    Discourse::connect($id, 'someone', $KEY); eq(Discourse::status($id)['state'], 'unknown', 'a new key starts clean');
    Discourse::disconnect($id); eq(Discourse::status($id)['connected'], false); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_remote')['n'], 0);
});

test('check: a forum falling behind is announced once (not at every check); a failing check says why, keeps the last good picture, and never shows the key', function () use ($reset, $db, $KEY, $forum, $msgs, $json, $F) {
    $id = $reset(); Discourse::connect($id, 'adm', $KEY);
    $forum(["$F/admin/version_check.json" => $json(['installed_version' => '3.5.0', 'latest_version' => '3.5.0', 'missing_versions_count' => 0]), "$F/admin/themes.json" => $json(['themes' => []])]); Discourse::handleJob(['site_id' => $id]); eq($msgs(), [], 'up to date: quiet');
    $forum(); Discourse::handleJob(['site_id' => $id]); eq(count($msgs()), 1); ok(str_contains($msgs()[0], 'updates_waiting: Forum: Discourse 3.5.0 is available (installed: 3.4.1), 1 theme or component update waiting'), $msgs()[0]);
    Discourse::handleJob(['site_id' => $id]); eq(count($msgs()), 1, 'same state: quiet');
    $forum(["$F/admin/version_check.json" => [403, [], '{"x":"' . $KEY . '"}']]); $e = throws(JobFailedException::class, fn () => Discourse::handleJob(['site_id' => $id])); ok(!str_contains($e->getMessage(), $KEY));
    $s = Discourse::status($id); eq($s['state'], 'error'); ok(str_contains((string)$s['error'], 'refused the key'), (string)$s['error']); eq($s['data']['installed'], '3.4.1', 'the last good picture is kept');
    $m = $msgs(); eq(count($m), 2); ok(str_contains($m[1], 'site_sync_failed: The Discourse check for Forum failed') && !str_contains($m[1], $KEY), $m[1]);
});

test('scheduling: only forums that were never read or are past the interval are queued, once each; the weekly summary mentions waiting updates and high-priority problems', function () use ($reset, $db, $KEY, $forum) {
    $id = $reset(); $id2 = (int)$db->insert('sites', ['name' => 'Second', 'base_url' => 'https://second.example', 'secret_enc' => '', 'sync_enabled' => 0]); $id3 = (int)$db->insert('sites', ['name' => 'Plain', 'base_url' => 'https://plain.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    Discourse::connect($id, 'a', $KEY); Discourse::connect($id2, 'b', $KEY);
    eq(Discourse::scheduleDue(), 2); eq(Discourse::scheduleDue(), 0, 'already queued');
    $db->query("TRUNCATE sw_jobs"); $db->query("INSERT INTO sw_site_remote (site_id, kind, state, data, fetched_at) VALUES ($id, 'discourse', 'ok', '{}', UTC_TIMESTAMP()), ($id2, 'discourse', 'ok', '{}', UTC_TIMESTAMP() - INTERVAL 3 HOUR)");
    eq(Discourse::scheduleDue(), 1, 'only the stale one'); eq(json_decode($db->fetchOne("SELECT payload FROM sw_jobs WHERE type = 'discourse_sync'")['payload'], true)['site_id'], $id2);
    $forum(); Discourse::handleJob(['site_id' => $id]);
    $m = WeeklySummary::build(strtotime('2026-11-16 09:00:00 UTC')); ok(str_contains($m, 'Forum updates waiting: Discourse 3.5.0, 1 theme/component') && str_contains($m, 'Discourse lists 1 high-priority problem on its admin dashboard'), $m);
});

test('API: administrators only; connecting queues a read and never echoes the key; the page shows the state; removing a site removes its key', function () use ($reset, $db, $KEY, $forum, $base) {
    $id = $reset(); $ed = new TestHttp($base); eq($ed->login('ed', 'editor passphrase long here')['status'], 200);
    foreach ([['GET', ''], ['POST', ''], ['POST', '/check'], ['DELETE', '']] as [$m, $p]) { eq($ed->api($m, "/api/sites/$id/discourse$p", $m === 'GET' || $m === 'DELETE' ? null : [])['status'], 403, "$m $p"); }
    $c = Sitewright\Core\DiscourseController::class;
    eq(call($c, 'check', [], ['id' => (string)$id])['status'], 409, 'nothing connected yet');
    $r = call($c, 'connect', ['method' => 'POST', 'body' => ['api_user' => 'adm', 'api_key' => $KEY]], ['id' => (string)$id]); eq($r['status'], 202); ok(!str_contains(json_encode($r), $KEY)); ok($r['json']['data']['job_id'] > 0);
    eq(call($c, 'connect', ['method' => 'POST', 'body' => ['api_user' => 'adm', 'api_key' => 'bad']], ['id' => (string)$id])['status'], 400);
    eq(call($c, 'connect', ['method' => 'POST', 'body' => ['api_user' => 'adm', 'api_key' => $KEY]], ['id' => '99999'])['status'], 404);
    $s = call($c, 'show', [], ['id' => (string)$id]); eq([$s['json']['data']['connected'], $s['json']['data']['api_user']], [true, 'adm']); ok(!str_contains(json_encode($s), $KEY));
    $forum(); Discourse::handleJob(['site_id' => $id]);
    $sc = new Sitewright\Core\SiteController(); $del = resp(fn () => $sc->delete(['id' => (string)$id])); eq($del['status'], 200); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_discourse')['n'], 0); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_remote')['n'], 0);
});

test('forum_problem: each new high-priority problem Discourse lists alerts once (never again while it stays, never for a low one), at most five per check, and a fixed one that returns alerts again', function () use ($reset, $db, $KEY, $json, $F, $forum) {
    $id = $reset(); Discourse::connect($id, 'adm', $KEY);
    Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['forum_problem']]);
    $probs = fn (array $list) => ["$F/admin/dashboard.json" => $json(['problems' => array_map(fn ($p) => ['id' => 1, 'priority' => $p[0], 'message' => $p[1]], $list)])];
    $n = fn () => (int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'alert'")['n'];
    $forum($probs([['high', 'Email is not working'], ['low', 'A minor thing']])); Discourse::handleJob(['site_id' => $id]); eq($n(), 1, 'one high problem, one alert; the low one is quiet');
    $m = json_decode($db->fetchOne("SELECT payload FROM sw_jobs WHERE type = 'alert' ORDER BY id")['payload'], true); eq($m['event'], 'forum_problem'); ok(str_contains($m['message'], 'Forum: Discourse reports a high-priority problem: Email is not working'), $m['message']);
    Discourse::handleJob(['site_id' => $id]); eq($n(), 1, 'the same problem again: quiet');
    $forum($probs([['high', 'Email is not working'], ['high', 'Sidekiq is not running']])); Discourse::handleJob(['site_id' => $id]); eq($n(), 2, 'only the new one');
    $forum($probs([])); Discourse::handleJob(['site_id' => $id]); eq($n(), 2, 'fixed: nothing');
    $forum($probs([['high', 'Email is not working']])); Discourse::handleJob(['site_id' => $id]); eq($n(), 3, 'it comes back: alert again');
    $many = array_map(fn ($i) => ['high', "Problem number $i"], range(1, 9)); $forum($probs($many)); Discourse::handleJob(['site_id' => $id]); eq($n(), 3 + 5, 'at most five per check');
    ok(in_array('forum_problem', Sitewright\Core\Alerts::EVENTS, true) && in_array('forum_problem', (array)Sitewright\Core\Config::defaults()['alerts']['events'], true), 'registered, and on by default');
});
