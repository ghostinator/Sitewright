<?php
use Sitewright\Core\{AuditController, ExportController, Validator};
use Sitewright\Modules\Monitor\MonitorController as Mon;

// Search, sort and export of the windowed lists (404 log, audit log) and the new whole-app exports.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb();
$rows = function (string $body): array { $f = fopen('php://memory', 'w+'); fwrite($f, substr($body, str_starts_with($body, "\xEF\xBB\xBF") ? 3 : 0)); rewind($f); $o = []; while (($r = fgetcsv($f, 0, ',', '"', '')) !== false) { $o[] = $r; } return $o; };

test('a search text finds % and _ as plain characters', function () {
    eq(Validator::like('50%_off\\'), '%50\\%\\_off\\\\%');
});
test('Validator::search builds one clause with unique parameters, escapes, cuts at 200, and is empty for blank text', function () {
    eq(Validator::search(['a', 'b'], '  '), ['', []]);
    eq(Validator::search(['a', 'b'], '50%'), ['(a LIKE :t1 OR b LIKE :t2)', ['t1' => '%50\\%%', 't2' => '%50\\%%']]);
    eq(strlen(Validator::search(['a'], str_repeat('x', 300))[1]['t1']), 202);
});
test('the bulk action list in app.js matches SiteBulk::ACTIONS', function () {
    preg_match('/const BULK_ACTIONS = \[(.*?)\];/s', file_get_contents(__DIR__ . '/../../public/assets/js/app.js'), $m);
    preg_match_all("/\['(\w+)', '([^']+)'\]/", $m[1], $p);
    eq(array_combine($p[1], $p[2]), \Sitewright\Core\SiteBulk::ACTIONS);
});
test('404 log: search covers every row, sort comes from a whitelist, the total counts matches, and export follows the same filter', function () use ($db, $rows) {
    $db->query('TRUNCATE sw_404_monitor');
    foreach ([['/a-page', 5], ['/b_page', 9], ['/100%-sure', 1], ['/other', 3]] as [$u, $h]) { $db->insert('404_monitor', ['uri' => $u, 'hits' => $h, 'last_accessed' => '2026-12-01 10:00:00', 'project_id' => 1]); }
    $r = call(Mon::class, 'getLogs', ['query' => ['q' => 'page', 'order_by' => 'hits', 'order' => 'asc', 'per_page' => 100]]);
    eq(array_column($r['json']['data']['logs'], 'uri'), ['/a-page', '/b_page']); eq($r['json']['data']['pagination']['total'], 2);
    eq(array_column(call(Mon::class, 'getLogs', ['query' => ['q' => '_']])['json']['data']['logs'], 'uri'), ['/b_page'], '_ is not a wildcard');
    eq(array_column(call(Mon::class, 'getLogs', ['query' => ['q' => '%']])['json']['data']['logs'], 'uri'), ['/100%-sure'], '% is not a wildcard');
    $r = call(Mon::class, 'getLogs', ['query' => ['order_by' => 'uri; DROP TABLE x', 'order' => 'DESC']]); eq($r['status'], 200, 'an unknown sort column falls back, it is never put in the query');
    $x = call(Mon::class, 'exportCSV', ['query' => ['q' => 'page', 'order_by' => 'hits', 'order' => 'asc']]); $o = $rows($x['body']); eq(array_column(array_slice($o, 1), 1), ['/a-page', '/b_page']);
});
test('audit log: search, sort, offset and a total; export is for the same filter and carries no address', function () use ($db, $rows) {
    $db->query('TRUNCATE sw_audit_log');
    foreach ([['ann', 'login', 'ok'], ['bob', 'site_added', 'shop.example'], ['ann', 'site_alias_on', 'shop.example'], ['cy', 'login_failed', '=cmd']] as [$u, $a, $d]) { $db->insert('audit_log', ['username' => $u, 'action' => $a, 'ip' => '203.0.113.9', 'detail' => $d]); }
    $r = call(AuditController::class, 'list', ['query' => ['q' => 'shop', 'sort' => 'username', 'dir' => 'asc']])['json']['data'];
    eq(array_column($r['rows'], 'username'), ['ann', 'bob']); eq($r['total'], 2);
    $r = call(AuditController::class, 'list', ['query' => ['limit' => 2, 'offset' => 2]])['json']['data']; eq(count($r['rows']), 2); eq($r['total'], 4); eq($r['next_offset'], null);
    $r = call(AuditController::class, 'list', ['query' => ['limit' => 2]])['json']['data']; eq($r['next_offset'], 2);
    $r = call(AuditController::class, 'list', ['query' => ['action' => 'login', 'q' => 'a']])['json']['data']; eq(array_column($r['rows'], 'action'), ['login']);
    $x = call(ExportController::class, 'auditLog', ['query' => ['q' => 'cmd']]); $o = $rows($x['body']); eq($o[0], ['Time (UTC)', 'User', 'Action', 'Detail']); eq(count($o), 2); eq($o[1][3], "'=cmd"); ok(!str_contains($x['body'], '203.0.113.9'));
    $x = call(ExportController::class, 'auditLog', ['query' => ['sort' => 'bogus; DROP']]); eq($x['status'] ?? 200, 200, 'an unknown export sort falls back to id');
});
test('the whole-app exports: sites, hosting, open problems and expiry dates are CSV, with the alias flag, and are limited to the right roles', function () use ($db, $rows) {
    foreach (['sites', 'hosting_accounts', 'site_expiry', 'site_hosting_facts', 'cloudflare_snapshot', 'watch_items', 'site_remote', 'ssh_scans'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'shop.example', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); $al = (int)$db->insert('sites', ['name' => 'old.example', 'base_url' => 'https://old.example', 'secret_enc' => '', 'sync_enabled' => 0, 'is_alias' => 1]);
    $db->insert('site_expiry', ['site_id' => $al, 'kind' => 'domain', 'state' => 'ok', 'expires_at' => '2027-03-01 00:00:00', 'checked_at' => '2026-12-01 00:00:00']);
    $db->insert('site_hosting_facts', ['site_id' => $id, 'kind' => 'usage', 'data_json' => json_encode(['disk' => ['percent' => 91]]), 'read_at' => gmdate('Y-m-d H:i:s')]);
    $s = $rows(call(ExportController::class, 'sites', [])['body']); eq($s[0][0], 'Site'); eq(array_column(array_slice($s, 1), 0), ['old.example', 'shop.example']); eq(array_column(array_slice($s, 1), 2), ['Yes', 'No']); eq($s[1][14], '2027-03-01 00:00:00');
    $a = (int)$db->insert('hosting_accounts', ['name' => 'Main', 'kind' => 'cpanel', 'host' => 'h.example', 'port' => 2083, 'username' => 'u', 'secret_enc' => '']); $db->query("UPDATE sw_sites SET hosting_account_id = $a WHERE id = $id");
    $h = $rows(call(ExportController::class, 'hosting', [])['body']); eq($h[0][0], 'Account'); eq([$h[1][0], $h[1][4], $h[1][7]], ['Main', 'shop.example', '91']);
    $e = $rows(call(ExportController::class, 'expiry', [])['body']); eq($e[1][0], 'old.example'); eq($e[1][1], 'Yes'); eq($e[1][2], 'Domain registration');
    $p = $rows(call(ExportController::class, 'problems', [])['body']); eq($p[0], ['Site', 'Level', 'Kind', 'What', 'Where to fix it']); ok(count($p) >= 2, 'the nearly full disk is listed'); ok(!in_array('old.example', array_column($p, 0), true), 'an alias has no problems listed');
    $routes = require __DIR__ . '/../../config/routes.php'; $role = fn (string $path) => array_values(array_filter($routes, fn ($r) => $r[1] === $path))[0][3]['role'];
    eq([$role('/api/export/sites'), $role('/api/export/hosting'), $role('/api/export/problems'), $role('/api/export/audit-log')], ['admin', 'admin', 'admin', 'admin']);
});

test('bulk: mark as alias and back, tie to a hosting account (needs one that exists) and untie, read Cloudflare (needs the token)', function () use ($db) {
    foreach (['sites', 'hosting_accounts', 'jobs'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $a = (int)$db->insert('sites', ['name' => 'a.example', 'base_url' => 'https://a.example', 'secret_enc' => '', 'sync_enabled' => 0]); $b = (int)$db->insert('sites', ['name' => 'b.example', 'base_url' => 'https://b.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    $r = Sitewright\Core\SiteBulk::run('alias_on', [$a, $b], null); eq($r['queued'], 2); eq(array_map('intval', array_column($db->fetchAll('SELECT is_alias FROM sw_sites ORDER BY id'), 'is_alias')), [1, 1]);
    Sitewright\Core\SiteBulk::run('alias_off', [$b], null); eq((int)$db->fetchOne("SELECT is_alias FROM sw_sites WHERE id = $b")['is_alias'], 0);
    throws(Sitewright\Core\ResponseException::class, fn () => Sitewright\Core\SiteBulk::run('tie_host', [$a], null, null)); throws(Sitewright\Core\ResponseException::class, fn () => Sitewright\Core\SiteBulk::run('tie_host', [$a], null, 999));
    $h = (int)$db->insert('hosting_accounts', ['name' => 'Main', 'kind' => 'cpanel', 'host' => 'h.example', 'port' => 2083, 'username' => 'u', 'secret_enc' => '']);
    $r = Sitewright\Core\SiteBulk::run('tie_host', [$a, $b], null, $h); eq($r['queued'], 2); eq(array_map('intval', array_column($db->fetchAll('SELECT hosting_account_id h FROM sw_sites ORDER BY id'), 'h')), [$h, $h]);
    Sitewright\Core\SiteBulk::run('untie_host', [$a], null); eq($db->fetchOne("SELECT hosting_account_id h FROM sw_sites WHERE id = $a")['h'], null);
    $r = Sitewright\Core\SiteBulk::run('cloudflare', [$a], null); eq($r['queued'], 0); ok(str_contains($r['skipped'][0]['reason'], 'token'));
});

test('saved views: saved by name for one table, replaced on the same name, listed, deleted, capped, and the state must be small', function () use ($db) {
    $db->query('TRUNCATE sw_saved_views'); $V = Sitewright\Core\ViewController::class;
    eq(call($V, 'save', ['method' => 'POST', 'body' => ['key' => 'sites', 'name' => 'Aliases', 'state' => ['alias' => 'yes']]])['status'], 200);
    call($V, 'save', ['method' => 'POST', 'body' => ['key' => 'sites', 'name' => 'Aliases', 'state' => ['alias' => 'no']]]);
    $l = call($V, 'list', ['query' => ['key' => 'sites']])['json']['data']['views']; eq(count($l), 1); eq($l[0]['state'], ['alias' => 'no']);
    eq(call($V, 'list', ['query' => ['key' => 'other']])['json']['data']['views'], []);
    for ($i = 0; $i < 19; $i++) { call($V, 'save', ['method' => 'POST', 'body' => ['key' => 'sites', 'name' => "v$i", 'state' => ['x' => $i]]]); }
    eq(call($V, 'save', ['method' => 'POST', 'body' => ['key' => 'sites', 'name' => 'one too many', 'state' => ['x' => 1]]])['status'], 400);
    eq(call($V, 'save', ['method' => 'POST', 'body' => ['key' => 'big', 'name' => 'x', 'state' => ['t' => str_repeat('a', 2000)]]])['status'], 400);
    eq(call($V, 'save', ['method' => 'POST', 'body' => ['key' => 'k', 'name' => '', 'state' => ['a' => 1]]])['status'], 400);
    call($V, 'delete', ['method' => 'POST', 'body' => ['key' => 'sites', 'name' => 'Aliases']]); eq(count(call($V, 'list', ['query' => ['key' => 'sites']])['json']['data']['views']), 19);
    $long = str_repeat('header,', 60); call($V, 'save', ['method' => 'POST', 'body' => ['key' => $long, 'name' => 'long', 'state' => ['a' => 1]]]); eq(count(call($V, 'list', ['query' => ['key' => $long]])['json']['data']['views']), 1, 'a long key is shortened the same way both times');
});

test('expiry dates: every certificate and domain date soonest first, with days left, over the API and as CSV', function () use ($db) {
    foreach (['sites', 'site_expiry'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $a = (int)$db->insert('sites', ['name' => 'a.example', 'base_url' => 'https://a.example', 'secret_enc' => '']); $b = (int)$db->insert('sites', ['name' => 'b.example', 'base_url' => 'https://b.example', 'secret_enc' => '', 'is_alias' => 1]);
    $db->insert('site_expiry', ['site_id' => $a, 'kind' => 'cert', 'state' => 'ok', 'expires_at' => '2027-02-01 00:00:00', 'checked_at' => '2026-12-01 00:00:00']); $db->insert('site_expiry', ['site_id' => $b, 'kind' => 'domain', 'state' => 'ok', 'expires_at' => '2027-01-01 00:00:00', 'checked_at' => '2026-12-01 00:00:00']);
    $r = Sitewright\Core\SiteExpiry::rows(strtotime('2026-12-31 00:00:00 UTC')); eq(array_column($r, 'site'), ['b.example', 'a.example']); eq(array_column($r, 'days'), [1, 32]); eq($r[0]['alias'], true);
    eq(count(call(Sitewright\Core\SiteController::class, 'expiry', [])['json']['data']['rows']), 2);
});

test('image and photo worklists: search covers every row, sort comes from a whitelist, and the match count is given for paging', function () use ($db) {
    foreach (['sites', 'media_missing', 'piwigo_photos', 'piwigo_suggestions'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $s = (int)$db->insert('sites', ['name' => 'g.example', 'base_url' => 'https://g.example', 'secret_enc' => '']); $now = gmdate('Y-m-d H:i:s');
    foreach ([[1, '/up/sunset.jpg', 'Sunset', 'good'], [2, '/up/50%_off.jpg', 'Sale', 'none'], [3, '/up/barn.jpg', 'Barn', 'fair']] as [$id, $u, $t, $c]) { $db->insert('media_missing', ['site_id' => $s, 'attachment_id' => $id, 'url' => $u, 'title' => $t, 'confidence' => $c, 'status' => 'open', 'scanned_at' => $now]); }
    eq(array_column(Sitewright\Core\MediaFill::items($s, 'all', 50, 0), 'id'), [1, 3, 2], 'default order: best match first');
    eq(array_column(Sitewright\Core\MediaFill::items($s, 'all', 50, 0, 'up/', 'title', 'asc'), 'id'), [3, 2, 1]); eq(array_column(Sitewright\Core\MediaFill::items($s, 'all', 50, 0, '', 'title; DROP', 'desc'), 'id'), [1, 3, 2], 'an unknown sort column is ignored');
    eq(array_column(Sitewright\Core\MediaFill::items($s, 'all', 50, 0, '%_'), 'id'), [2]); eq(Sitewright\Core\MediaFill::matched($s, 'all', 'barn'), 1); eq(Sitewright\Core\MediaFill::matched($s, 'none', ''), 1);
    foreach ([[1, 'Sunset', 'IMG_1.jpg', 'title'], [2, 'Barn', 'IMG_2.jpg', 'tags'], [3, 'Hall', 'barn_3.jpg', 'title']] as [$id, $n, $f, $i]) { $db->insert('piwigo_photos', ['site_id' => $s, 'photo_id' => $id, 'name' => $n, 'file' => $f, 'issues' => $i, 'scanned_at' => $now]); }
    eq(array_column(Sitewright\Core\Piwigo::photos($s, 'any', 50, 0, 0, 'barn'), 'id'), [2, 3]); eq(Sitewright\Core\Piwigo::photosMatched($s, 'any', 0, 'barn'), 2); eq(array_column(Sitewright\Core\Piwigo::photos($s, 'any', 50, 0, 0, '', 'name', 'asc'), 'id'), [2, 3, 1]);
    eq(array_column(Sitewright\Core\Piwigo::photos($s, 'title', 50, 0, 0, 'barn'), 'id'), [3], 'the issue filter and the search work together');
    foreach ([[1, 'Golden sunset over the barn'], [2, 'Hall of mirrors']] as [$id, $t]) { $db->insert('piwigo_suggestions', ['site_id' => $s, 'photo_id' => $id, 'state' => 'pending', 'title' => $t, 'created_at' => $now]); }
    $v = Sitewright\Core\PiwigoSuggest::view($s, 'pending', 25, 0, 0, 'barn'); eq(array_column($v['items'], 'photo_id'), [1, 2], 'matches the photo name or the suggested title'); eq($v['matched'], 2);
    $v = Sitewright\Core\PiwigoSuggest::view($s, 'pending', 25, 0, 0, 'mirrors', 'name', 'desc'); eq(array_column($v['items'], 'photo_id'), [2]); eq($v['matched'], 1);
});
