<?php
use Sitewright\Core\{Config, Crypto, JobFailedException, Piwigo, WeeklySummary};

// A Piwigo gallery read through its web service with an API key: what is asked, what is kept, what happens when it fails, and who may do it.
$G = 'https://gallery.example'; $KEY = 'pkid-20260101-abcdef0123456789abcd:abcdef0123456789abcdef0123456789abcdef01';
$ws = fn (string $m) => "$G/ws.php?format=json&method=$m";
$ok = fn ($result) => [200, ['Content-Type' => 'application/json'], json_encode(['stat' => 'ok', 'result' => $result])];
$infos = fn () => ['infos' => [['name' => 'version', 'value' => '16.5.0'], ['name' => 'nb_elements', 'value' => '3200'], ['name' => 'nb_categories', 'value' => 41], ['name' => 'nb_tags', 'value' => 77], ['name' => 'nb_users', 'value' => 3], ['name' => 'nb_comments', 'value' => 9], ['name' => 'nb_unvalidated_comments', 'value' => 2], ['name' => 'first_date', 'value' => '2019-05-04 10:00:00'], ['name' => 'evil', 'value' => '<script>'], ['name' => 'nb_groups', 'value' => 4]]];
$gallery = function (array $over = []) use ($G, $ws, $ok, $infos) {
    return fakeWeb($over + [
        $ws('pwg.getVersion') => $ok('16.5.0'), $ws('pwg.getInfos') => $ok($infos()),
        $ws('pwg.extensions.checkUpdates') => $ok(['piwigo_need_update' => false, 'ext_need_update' => true]),
        $ws('pwg.plugins.getList') => $ok([['id' => 'GThumb', 'name' => 'GThumb+', 'version' => '2.0', 'state' => 'active', 'description' => 'x'], ['id' => 'x', 'name' => '<b>Odd</b>' . str_repeat('y', 200), 'version' => '1', 'state' => 'weird'], 'junk']),
    ]);
};

test('read: a GET with the key in a header only (never in the address); the picture is cleaned, capped and shaped', function () use ($G, $KEY, $ws, $ok, $infos, $gallery) {
    $seen = [];
    $gallery([$ws('pwg.getInfos') => function ($r) use (&$seen, $ok, $infos) { $seen[] = $r; return $ok($infos()); }]);
    $d = Piwigo::read($G, $KEY);
    eq([$seen[0]['method'], $seen[0]['url']], ['GET', "$G/ws.php?format=json&method=pwg.getInfos"]); ok(!str_contains($seen[0]['url'], $KEY)); ok(in_array("X-Piwigo-API: $KEY", $seen[0]['headers'], true));
    eq([$d['version'], $d['need_update'], $d['extensions_need_update'], $d['first_date']], ['16.5.0', false, true, '2019-05-04']);
    eq($d['counts'], ['photos' => 3200, 'albums' => 41, 'tags' => 77, 'users' => 3, 'comments' => 9, 'comments_waiting' => 2], 'only the known counts, as numbers');
    eq(count($d['plugins']), 2); eq($d['plugins'][0], ['name' => 'GThumb+', 'version' => '2.0', 'state' => 'active']); ok(mb_strlen($d['plugins'][1]['name']) <= 80 && !str_contains($d['plugins'][1]['name'], '<') && $d['plugins'][1]['state'] === 'inactive');
    ok(!str_contains(json_encode($d), $KEY) && !str_contains(json_encode($d), 'script'));
    $gallery([$ws('pwg.getInfos') => $ok(['infos' => ['item' => [['name' => 'nb_elements', 'value' => 5]]]])]); eq(Piwigo::read($G, $KEY)['counts'], ['photos' => 5], 'the nested "item" shape also works');
});

test('read: refusals say what to check and never repeat the key; optional parts failing do not fail the check; odd answers are refused', function () use ($G, $KEY, $ws, $ok, $gallery) {
    $fail = fn (int $err, string $msg, int $http = 200) => [$http, ['Content-Type' => 'application/json'], json_encode(['stat' => 'fail', 'err' => $err, 'message' => $msg . ' ' . $KEY])];
    foreach ([[$fail(401, 'Access denied'), 'administrator access'], [$fail(401, 'Invalid api_key', 401), 'administrator access'], [$fail(403, 'Forbidden', 403), 'administrator access'], [$fail(500, 'Boom'), 'Piwigo said: Boom'], [[404, [], '<html>'], 'does not look like a Piwigo'], [[302, ['Location' => "$G/x"], ''], 'redirected'], [[200, [], 'not json'], 'not Piwigo']] as [$resp, $say]) {
        $gallery([$ws('pwg.getInfos') => $resp]); $e = throws(JobFailedException::class, fn () => Piwigo::read($G, $KEY)); ok(str_contains($e->getMessage(), $say) && !str_contains($e->getMessage(), $KEY), $e->getMessage());
    }
    foreach ([$ok('<script>'), $ok(null), $ok(str_repeat('1', 60)), [200, [], '{"stat":"ok"}']] as $r) { $gallery([$ws('pwg.getVersion') => $r]); throws(JobFailedException::class, fn () => Piwigo::read($G, $KEY)); }
    $gallery([$ws('pwg.extensions.checkUpdates') => [500, [], 'no'], $ws('pwg.plugins.getList') => [403, [], 'no']]); $d = Piwigo::read($G, $KEY); eq([$d['need_update'], $d['extensions_need_update'], $d['plugins']], [null, null, []], 'unknown, not "no update"');
    $gallery([$ws('pwg.extensions.checkUpdates') => $ok(['piwigo_need_update' => 'yes', 'ext_need_update' => null])]); $d = Piwigo::read($G, $KEY); eq([$d['need_update'], $d['extensions_need_update']], [null, null], 'only real booleans count');
});

if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); $appKey = Crypto::generateKey(); Config::set('app_key', $appKey);
Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['updates_waiting', 'site_sync_failed']]);
seedAdmin('root', 'root passphrase long here', 'admin'); seedAdmin('ed', 'editor passphrase long here', 'editor');
$srv = startServer(['SW_APP_KEY' => $appKey]); $base = $srv['base'];
$reset = function () use ($db) { foreach (['sites', 'site_piwigo', 'site_remote', 'jobs', 'rate_limits', 'alert_log'] as $t) { $db->query("TRUNCATE sw_$t"); } return (int)$db->insert('sites', ['name' => 'Gallery', 'base_url' => 'https://gallery.example', 'secret_enc' => '', 'sync_enabled' => 0]); };
$msgs = fn () => array_map(fn ($r) => (($p = json_decode($r['payload'], true))['event']) . ': ' . $p['message'], $db->fetchAll("SELECT payload FROM sw_jobs WHERE type = 'alert' ORDER BY id"));

test('connect: the key is stored encrypted and never returned; bad shapes are refused; a new key forgets what the old one read; disconnect deletes both', function () use ($reset, $db, $KEY, $gallery) {
    $id = $reset(); Piwigo::connect($id, $KEY);
    ok(!str_contains(json_encode($db->fetchAll('SELECT * FROM sw_site_piwigo')), $KEY), 'encrypted at rest');
    $gallery(); Piwigo::handleJob(['site_id' => $id]); $s = Piwigo::status($id); eq([$s['connected'], $s['state'], $s['data']['version']], [true, 'ok', '16.5.0']); ok(!str_contains(json_encode($s), $KEY));
    foreach (['', 'short', str_repeat('a', 40), 'abcdef0123456789abcdef0123456789abcdef01', 'pkid-20260101-abcdef0123456789ab', 'pkid-2026-abcdef0123456789abcd:abcdef0123456789abcdef0123456789abcdef01', 'pkid-20260101-abcdef0123456789abcd:short', $KEY . 'x', "pkid-20260101-abcdef0123456789abcd:abcdef0123456789abcdef0123456789abcdef0\n"] as $k) { throws(Sitewright\Core\ResponseException::class, fn () => Piwigo::connect($id, $k), $k); }
    Piwigo::connect($id, $KEY); eq(Piwigo::status($id)['state'], 'unknown', 'a new key starts clean');
    Piwigo::disconnect($id); eq(Piwigo::status($id)['connected'], false); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_remote')['n'], 0);
});

test('check: Piwigo or its extensions newly needing an update are announced once; a failing check says why, keeps the last good picture and never shows the key', function () use ($reset, $db, $KEY, $G, $ws, $ok, $gallery, $msgs) {
    $id = $reset(); Piwigo::connect($id, $KEY);
    $gallery([$ws('pwg.extensions.checkUpdates') => $ok(['piwigo_need_update' => false, 'ext_need_update' => false])]); Piwigo::handleJob(['site_id' => $id]); eq($msgs(), [], 'up to date: quiet');
    $gallery([$ws('pwg.extensions.checkUpdates') => $ok(['piwigo_need_update' => true, 'ext_need_update' => true])]); Piwigo::handleJob(['site_id' => $id]); eq(count($msgs()), 1);
    ok(str_contains($msgs()[0], 'updates_waiting: Gallery has a Piwigo update (installed: 16.5.0) and plugin, theme or language updates waiting'), $msgs()[0]);
    Piwigo::handleJob(['site_id' => $id]); eq(count($msgs()), 1, 'same state: quiet');
    $gallery([$ws('pwg.getInfos') => [200, [], json_encode(['stat' => 'fail', 'err' => 401, 'message' => 'Access denied ' . $KEY])]]); $e = throws(JobFailedException::class, fn () => Piwigo::handleJob(['site_id' => $id])); ok(!str_contains($e->getMessage(), $KEY));
    $s = Piwigo::status($id); eq($s['state'], 'error'); ok(str_contains((string)$s['error'], 'administrator access')); eq($s['data']['version'], '16.5.0', 'the last good picture is kept');
    $m = $msgs(); eq(count($m), 2); ok(str_contains($m[1], 'site_sync_failed: The Piwigo check for Gallery failed') && !str_contains($m[1], $KEY), $m[1]);
});

test('scheduling and summary: only galleries never read or past the interval are queued, once each; the weekly summary mentions updates and comments waiting', function () use ($reset, $db, $KEY, $gallery) {
    $id = $reset(); $id2 = (int)$db->insert('sites', ['name' => 'Second', 'base_url' => 'https://second.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    Piwigo::connect($id, $KEY); Piwigo::connect($id2, $KEY);
    eq(Piwigo::scheduleDue(), 2); eq(Piwigo::scheduleDue(), 0, 'already queued');
    $db->query("TRUNCATE sw_jobs"); $db->query("INSERT INTO sw_site_remote (site_id, kind, state, data, fetched_at) VALUES ($id, 'piwigo', 'ok', '{}', UTC_TIMESTAMP()), ($id2, 'piwigo', 'ok', '{}', UTC_TIMESTAMP() - INTERVAL 3 HOUR)");
    eq(Piwigo::scheduleDue(), 1, 'only the stale one'); eq(json_decode($db->fetchOne("SELECT payload FROM sw_jobs WHERE type = 'piwigo_sync'")['payload'], true)['site_id'], $id2);
    $gallery(); Piwigo::handleJob(['site_id' => $id]);
    $m = WeeklySummary::build(strtotime('2026-11-16 09:00:00 UTC')); ok(str_contains($m, 'Gallery updates waiting: plugins/themes') && str_contains($m, '2 gallery comment(s) waiting for approval'), $m);
});

test('API: administrators only; connecting queues a read and never echoes the key; the page shows the state; removing a site removes its key', function () use ($reset, $db, $KEY, $gallery, $base) {
    $id = $reset(); $ed = new TestHttp($base); eq($ed->login('ed', 'editor passphrase long here')['status'], 200);
    foreach ([['GET', ''], ['POST', ''], ['POST', '/check'], ['DELETE', '']] as [$m, $p]) { eq($ed->api($m, "/api/sites/$id/piwigo$p", $m === 'GET' || $m === 'DELETE' ? null : [])['status'], 403, "$m $p"); }
    $c = Sitewright\Core\PiwigoController::class;
    eq(call($c, 'check', [], ['id' => (string)$id])['status'], 409, 'nothing connected yet');
    $r = call($c, 'connect', ['method' => 'POST', 'body' => ['api_key' => $KEY]], ['id' => (string)$id]); eq($r['status'], 202); ok(!str_contains(json_encode($r), $KEY)); ok($r['json']['data']['job_id'] > 0);
    eq(call($c, 'connect', ['method' => 'POST', 'body' => ['api_key' => 'bad']], ['id' => (string)$id])['status'], 400);
    [$kid, $sec] = explode(':', $KEY); $two = call($c, 'connect', ['method' => 'POST', 'body' => ['key_id' => " $kid ", 'secret' => $sec . "\n"]], ['id' => (string)$id]); eq($two['status'], 202, json_encode($two['json'])); ok(!str_contains(json_encode($two), $sec));
    $only = call($c, 'connect', ['method' => 'POST', 'body' => ['key_id' => '', 'secret' => $sec]], ['id' => (string)$id]); eq($only['status'], 400, 'the secret alone is refused with the reason'); ok(str_contains(json_encode($only['json']), 'secret alone'), json_encode($only['json'])); eq(call($c, 'connect', ['method' => 'POST', 'body' => ['api_key' => $KEY]], ['id' => '99999'])['status'], 404);
    $s = call($c, 'show', [], ['id' => (string)$id]); eq($s['json']['data']['connected'], true); ok(!str_contains(json_encode($s), $KEY));
    $gallery(); Piwigo::handleJob(['site_id' => $id]);
    $del = resp(fn () => (new Sitewright\Core\SiteController())->delete(['id' => (string)$id])); eq($del['status'], 200); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_piwigo')['n'], 0); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_remote')['n'], 0);
});
