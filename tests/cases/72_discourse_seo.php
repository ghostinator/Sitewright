<?php
use Sitewright\Core\{Config, Crypto, Discourse, DiscourseReports, DiscourseSeo, JobFailedException, ResponseException};

// Discourse SEO tools through the admin API: settings, robots.txt, permalinks (each logged and undoable) and kept reports. The forum is a stateful fake.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$F = 'https://forum.example'; $KEY = 'abcdefghijklmnopqrstuvwxyz012345'; $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $st = [];
$reset = function () use ($db, $KEY, &$st) {
    foreach (['sites', 'site_discourse', 'discourse_changes', 'discourse_reports', 'jobs', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'Forum', 'base_url' => 'https://forum.example', 'secret_enc' => '']); Discourse::connect($id, 'system', $KEY);
    $st = ['settings' => ['title' => ['value' => 'Old title', 'default' => 'Discourse', 'type' => 'string', 'description' => 'The <b>name</b> of the site'], 'allow_index_in_robots_txt' => ['value' => true, 'default' => true, 'type' => 'bool', 'description' => 'Allow indexing'],
        'login_required' => ['value' => false, 'default' => false, 'type' => 'bool', 'description' => 'x'], 'discourse_connect_secret' => ['value' => 'SECRET', 'default' => '', 'type' => 'string', 'secret' => true, 'description' => 's'], 'unrelated_setting' => ['value' => 'x', 'default' => 'y', 'type' => 'string', 'description' => 'z']],
        'robots' => ['text' => "User-agent: *\nDisallow: /admin/\n", 'overridden' => false], 'perm' => [], 'next' => 1, 'calls' => [], 'readonly' => false, 'refuse_set' => false];
    return $id;
};
$web = function (array $extra = []) use ($F, &$st) {
    $j = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
    $deny = fn () => [403, ['Content-Type' => 'application/json'], '{"errors":["You are not permitted to view the requested resource."]}'];
    $pages = ["$F/admin/site_settings.json" => function () use (&$st, $j) { $st['calls'][] = 'GET settings'; return $j(['site_settings' => array_map(fn ($k, $v) => ['setting' => $k] + $v, array_keys($st['settings']), $st['settings'])]); },
        "$F/admin/customize/robots.json" => function ($r) use (&$st, $j, $deny) {
            $st['calls'][] = $r['method'] . ' robots'; if ($r['method'] !== 'GET' && $st['readonly']) { return $deny(); }
            if ($r['method'] === 'PUT') { parse_str($r['body'], $f); $st['robots'] = ['text' => $f['robots_txt'], 'overridden' => true]; } if ($r['method'] === 'DELETE') { $st['robots'] = ['text' => "User-agent: *\nDisallow: /admin/\n", 'overridden' => false]; }
            return $j(['robots_txt' => $st['robots']['text'], 'overridden' => $st['robots']['overridden']]); },
        "$F/admin/permalinks.json" => function ($r) use (&$st, $j, $deny) {
            if ($r['method'] === 'POST') { if ($st['readonly']) { return $deny(); } parse_str($r['body'], $f); $id = $st['next']++; $row = ['id' => $id, 'url' => $f['url']]; $row[$f['permalink_type']] = $f['permalink_type_value']; $st['perm'][$id] = $row; $st['calls'][] = 'POST permalink'; return $j(['permalink' => $row]); }
            return $j(array_values($st['perm'])); }];
    foreach (array_keys($st['settings']) as $k) { $pages["$F/admin/site_settings/$k.json"] = function ($r) use (&$st, $j, $deny, $k) { $st['calls'][] = 'PUT ' . $k; if ($st['readonly']) { return $deny(); } parse_str($r['body'], $f); if (!$st['refuse_set']) { $v = $f[$k]; $st['settings'][$k]['value'] = $st['settings'][$k]['type'] === 'bool' ? $v === 'true' : $v; } return $j(['success' => 'OK']); }; }
    for ($i = 1; $i <= 30; $i++) { $pages["$F/admin/permalinks/$i.json"] = function () use (&$st, $j, $i) { unset($st['perm'][$i]); $st['calls'][] = 'DELETE permalink ' . $i; return $j(['success' => 'OK']); }; }
    fakeWeb($extra + $pages); };

test('settings: only the search settings the forum has are listed, secrets and other settings never; text is cleaned; changed from default is marked', function () use ($reset, $web) {
    $id = $reset(); $web(); $l = DiscourseSeo::settings($id); eq(array_column($l, 'name'), ['title', 'allow_index_in_robots_txt', 'login_required']); eq($l[0]['description'], 'The name of the site'); eq([$l[0]['changed'], $l[1]['value'], $l[1]['changed']], [true, 'true', false]);
});
test('changing a setting: validated, kept with the old value and in the Audit Log, verified at the forum, refused when it is already so, undone (and left alone if changed since)', function () use ($db, $reset, $web, $ed, &$st) {
    $id = $reset(); $web(); $r = DiscourseSeo::setSetting($id, 'title', 'New <i>title</i>', $ed); ok(str_contains($r['message'], 'New title')); eq($st['settings']['title']['value'], 'New title');
    $c = $db->fetchOne('SELECT * FROM sw_discourse_changes'); eq([$c['kind'], $c['target'], json_decode($c['before_json'], true), json_decode($c['after_json'], true), $c['username']], ['setting', 'title', 'Old title', 'New title', 'adm']); ok(str_contains((string)$db->fetchOne("SELECT detail FROM sw_audit_log WHERE action = 'discourse_change'")['detail'], 'was Old title'));
    throws(JobFailedException::class, fn () => DiscourseSeo::setSetting($id, 'title', 'New title', $ed)); throws(ResponseException::class, fn () => DiscourseSeo::setSetting($id, 'rm_everything', 'x', $ed)); throws(ResponseException::class, fn () => DiscourseSeo::setSetting($id, 'login_required', 'maybe', $ed));
    throws(JobFailedException::class, fn () => DiscourseSeo::setSetting($id, 'top_menu', 'x', $ed));   // the forum has no such setting
    DiscourseSeo::setSetting($id, 'allow_index_in_robots_txt', 'false', $ed); eq($st['settings']['allow_index_in_robots_txt']['value'], false);
    $first = (int)$db->fetchOne("SELECT id FROM sw_discourse_changes WHERE target = 'title'")['id']; DiscourseSeo::undo($id, $first, $ed); eq($st['settings']['title']['value'], 'Old title'); throws(JobFailedException::class, fn () => DiscourseSeo::undo($id, $first, $ed));
    DiscourseSeo::setSetting($id, 'title', 'Again', $ed); $second = (int)$db->fetchOne("SELECT id FROM sw_discourse_changes WHERE target = 'title' AND undone_at IS NULL")['id']; $st['settings']['title']['value'] = 'Edited by a person'; throws(JobFailedException::class, fn () => DiscourseSeo::undo($id, $second, $ed)); eq($st['settings']['title']['value'], 'Edited by a person');
    $st['refuse_set'] = true; $n = (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_discourse_changes')['n']; try { DiscourseSeo::setSetting($id, 'login_required', 'true', $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'did not keep')); } eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_discourse_changes')['n'], $n, 'nothing recorded when the forum did not keep it');
});
test('robots.txt: read, blocked-everything detected, saved only with confirmation when it blocks all, old text kept, undone to the forum\'s own, reset', function () use ($db, $reset, $web, $ed, &$st) {
    $id = $reset(); $web(); eq(DiscourseSeo::robots($id), ['text' => "User-agent: *\nDisallow: /admin/\n", 'overridden' => false]);
    ok(DiscourseSeo::blocksEverything("User-agent: *\nDisallow: /\n")); ok(DiscourseSeo::blocksEverything("# x\nUser-agent: *\n Disallow: / \n")); ok(!DiscourseSeo::blocksEverything("User-agent: *\nDisallow: /admin/\n")); ok(!DiscourseSeo::blocksEverything("User-agent: badbot\nDisallow: /\nUser-agent: *\nAllow: /\n"));
    try { DiscourseSeo::saveRobots($id, "User-agent: *\nDisallow: /\n", false, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'whole forum') && $e->httpStatus === 409); } eq($st['robots']['overridden'], false);
    throws(JobFailedException::class, fn () => DiscourseSeo::saveRobots($id, "  \n", false, $ed)); throws(JobFailedException::class, fn () => DiscourseSeo::saveRobots($id, "User-agent: *\x01\n", false, $ed));
    DiscourseSeo::saveRobots($id, "User-agent: *\nDisallow: /tag/*\n", false, $ed); eq([$st['robots']['overridden'], $st['robots']['text']], [true, "User-agent: *\nDisallow: /tag/*\n"]);
    $c = (int)$db->fetchOne("SELECT id FROM sw_discourse_changes WHERE kind = 'robots'")['id']; DiscourseSeo::undo($id, $c, $ed); eq($st['robots']['overridden'], false, 'undone: the forum\'s own again');
    DiscourseSeo::saveRobots($id, "User-agent: *\nDisallow: /a/\n", false, $ed); DiscourseSeo::saveRobots($id, "User-agent: *\nDisallow: /b/\n", false, $ed); $last = (int)$db->fetchOne("SELECT id FROM sw_discourse_changes WHERE kind = 'robots' AND undone_at IS NULL ORDER BY id DESC LIMIT 1")['id']; DiscourseSeo::undo($id, $last, $ed); eq($st['robots']['text'], "User-agent: *\nDisallow: /a/\n", 'undo puts the previous text back');
    DiscourseSeo::resetRobots($id, $ed); eq($st['robots']['overridden'], false); throws(JobFailedException::class, fn () => DiscourseSeo::resetRobots($id, $ed));
});
test('permalinks: listed and cleaned, added only when valid and new, removed, and each undone (a created one goes, a removed one comes back)', function () use ($db, $reset, $web, $ed, &$st) {
    $id = $reset(); $web(); eq(DiscourseSeo::permalinks($id), []);
    foreach ([['no-slash', 'topic_id', '5'], ['/a b', 'topic_id', '5'], ['/old', 'bogus', '5'], ['/old', 'topic_id', 'abc'], ['/old', 'external_url', 'javascript:alert(1)'], ['/old', 'tag_name', 'bad tag!']] as [$u, $t, $v]) { throws(ResponseException::class, fn () => DiscourseSeo::addPermalink($id, $u, $t, $v, $ed)); }
    $r = DiscourseSeo::addPermalink($id, '/old-page', 'topic_id', '42', $ed); ok(str_contains($r['message'], '/old-page')); eq(DiscourseSeo::permalinks($id), [['id' => 1, 'url' => '/old-page', 'kind' => 'topic', 'target' => '42']]);
    throws(JobFailedException::class, fn () => DiscourseSeo::addPermalink($id, '/OLD-PAGE/', 'topic_id', '7', $ed)); DiscourseSeo::addPermalink($id, '/elsewhere', 'external_url', 'https://other.example/x', $ed);
    $c = (int)$db->fetchOne("SELECT id FROM sw_discourse_changes WHERE target = '/old-page'")['id']; DiscourseSeo::undo($id, $c, $ed); eq(array_column(DiscourseSeo::permalinks($id), 'url'), ['/elsewhere'], 'a created one goes');
    DiscourseSeo::removePermalink($id, 2, $ed); eq(DiscourseSeo::permalinks($id), []); $rc = (int)$db->fetchOne("SELECT id FROM sw_discourse_changes WHERE target = '/elsewhere' AND after_json IS NULL")['id']; DiscourseSeo::undo($id, $rc, $ed); eq(array_column(DiscourseSeo::permalinks($id), 'url'), ['/elsewhere'], 'a removed one comes back');
    throws(JobFailedException::class, fn () => DiscourseSeo::removePermalink($id, 99, $ed));
});
test('a read-only key: changes say so in words (nothing recorded); an unconnected site is told to connect; the key is never in a message', function () use ($db, $reset, $web, $ed, $KEY, &$st) {
    $id = $reset(); $web(); $st['readonly'] = true;
    try { DiscourseSeo::saveRobots($id, "User-agent: *\nDisallow: /a/\n", false, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'read-only') && !str_contains($e->getMessage(), $KEY)); }
    try { DiscourseSeo::addPermalink($id, '/x', 'topic_id', '1', $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'read-only')); } eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_discourse_changes')['n'], 0);
    $other = (int)$db->insert('sites', ['name' => 'NoForum', 'base_url' => 'https://nothing.example', 'secret_enc' => '']); try { DiscourseSeo::settings($other); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'Connect the forum')); }
    fakeWeb(["https://forum.example/admin/site_settings.json" => [200, [], 'x']]);
});
test('reports: read once, kept as small cleaned tables (the page asks the forum nothing), one failing report keeps its last copy and says why, a refused key stops the read; timer, due and routes', function () use ($db, $reset, $F, $ed) {
    $id = $reset(); $from = gmdate('Y-m-d', time() - 30 * 86400); $to = gmdate('Y-m-d'); $q = "?start_date=$from&end_date=$to"; $n = 0;
    $rep = fn (array $labels, array $data) => [200, ['Content-Type' => 'application/json'], json_encode(['report' => ['title' => 'T<b>', 'labels' => $labels, 'data' => $data]])];
    fakeWeb(["$F/admin/reports/trending_search.json$q" => function () use (&$n, $rep) { $n++; return $rep([['type' => 'text', 'properties' => ['x' => 'term'], 'title' => 'Term'], ['type' => 'number', 'properties' => ['y' => 'searches'], 'title' => 'Searches'], ['properties' => ['y' => 'ctr'], 'title' => 'Click rate']], [['term' => 'sacred <script>x</script> plants', 'searches' => 12, 'ctr' => 0.0, 'extra' => 'no'], ['term' => 'peyote', 'searches' => 3, 'ctr' => 50]]); },
        "$F/admin/reports/web_crawlers.json$q" => $rep([], [['user_agent' => 'Googlebot', 'req_count' => 90]]), "$F/admin/reports/top_referred_topics.json$q" => [404, [], '{}']]);
    $r = DiscourseReports::handleJob(['site_id' => $id]); eq($r['data']['read'], 2); $v = DiscourseReports::view($id);
    eq($v['reports']['trending_search']['columns'], ['Term', 'Searches', 'Click rate']); eq($v['reports']['trending_search']['rows'][0], ['sacred x plants', 12, 0]); eq($v['reports']['web_crawlers']['columns'], ['user_agent', 'req_count']); eq($v['reports']['web_crawlers']['rows'], [['Googlebot', 90]]);
    ok(str_contains((string)$v['reports']['top_referred_topics']['error'], 'does not have the report')); eq([$v['refresh_hours'], $v['choices']], [24, [0, 6, 12, 24, 72, 168]]);
    fakeWeb(["$F/admin/reports/trending_search.json$q" => [500, [], 'boom'], "$F/admin/reports/web_crawlers.json$q" => $rep([], []), "$F/admin/reports/top_referred_topics.json$q" => $rep([], [])]); DiscourseReports::handleJob(['site_id' => $id]);
    $v = DiscourseReports::view($id); eq($v['reports']['trending_search']['rows'][0][0], 'sacred x plants', 'the last good copy stays'); ok(str_contains((string)$v['reports']['trending_search']['error'], 'HTTP 500'));
    fakeWeb(["$F/admin/reports/trending_search.json$q" => [403, [], '{}']]); throws(JobFailedException::class, fn () => DiscourseReports::handleJob(['site_id' => $id]));
    throws(ResponseException::class, fn () => DiscourseReports::setHours($id, 5)); throws(JobFailedException::class, fn () => DiscourseReports::setHours(99999, 6)); $db->query('TRUNCATE sw_jobs');
    DiscourseReports::setHours($id, 0); eq(DiscourseReports::scheduleDue(), 0, 'off'); DiscourseReports::setHours($id, 6); $db->query("UPDATE sw_discourse_reports SET fetched_at = UTC_TIMESTAMP() - INTERVAL 7 HOUR"); eq(DiscourseReports::scheduleDue(), 1, 'older than 6 hours: due'); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'discourse_reports'")['n'], 1);
    $db->query("UPDATE sw_discourse_reports SET fetched_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR"); $db->query('TRUNCATE sw_jobs'); eq(DiscourseReports::scheduleDue(), 0, 'recent: not due');
    $routes = require __DIR__ . '/../../config/routes.php'; $m = array_values(array_filter($routes, fn ($x) => str_contains($x[1], '/discourse/'))); ok(count($m) >= 13); foreach ($m as $x) { eq($x[3]['role'], 'admin'); }
    $d = resp(fn () => (new Sitewright\Core\DiscourseController())->reports(['id' => (string)$id])); eq(array_keys($d['json']['data']['reports']), ['trending_search', 'web_crawlers', 'top_referred_topics']);
});

test('the forum\'s permalinks are kept with the reports (the Redirect Rules page lists them without asking the forum); a failure to read them does not stop the reports', function () use ($db, $reset, $web, $ed, $F) {
    $id = $reset(); $from = gmdate('Y-m-d', time() - 30 * 86400); $to = gmdate('Y-m-d'); $q = "?start_date=$from&end_date=$to"; $rep = [200, ['Content-Type' => 'application/json'], json_encode(['report' => ['title' => 'T', 'labels' => [], 'data' => []]])];
    $web(["$F/admin/reports/trending_search.json$q" => $rep, "$F/admin/reports/web_crawlers.json$q" => $rep, "$F/admin/reports/top_referred_topics.json$q" => $rep]);
    DiscourseSeo::addPermalink($id, '/old-page', 'topic_id', '42', $ed); eq(DiscourseReports::view($id)['permalinks'], [], 'not read yet');
    DiscourseReports::handleJob(['site_id' => $id]); $v = DiscourseReports::view($id); eq($v['permalinks'], [['id' => 1, 'url' => '/old-page', 'kind' => 'topic', 'target' => '42']]); ok($v['permalinks_at'] !== null); eq(array_keys($v['reports']), ['trending_search', 'web_crawlers', 'top_referred_topics'], 'the list is not a report');
    fakeWeb(["$F/admin/reports/trending_search.json$q" => $rep, "$F/admin/reports/web_crawlers.json$q" => $rep, "$F/admin/reports/top_referred_topics.json$q" => $rep, "$F/admin/permalinks.json" => [500, [], 'x']]); $r = DiscourseReports::handleJob(['site_id' => $id]); eq($r['data']['read'], 3); eq(count(DiscourseReports::view($id)['permalinks']), 1, 'the last list stays');
});
