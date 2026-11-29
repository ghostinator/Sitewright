<?php
use Sitewright\Core\{Config, Crypto, OverviewController, SiteSync, Visits};

// Page views the WordPress plugin (1.4+) counts on the site itself: what Sitewright reads, keeps, forgets and shows.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$B = 'https://p.example/?rest_route=/sitewright/v1';
$json = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$day = fn (int $ago) => gmdate('Y-m-d', time() - $ago * 86400);
$mk = function () use ($db) {
    foreach (['sites', 'site_remote', 'site_visits', 'site_visit_pages', 'jobs'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'P', 'base_url' => 'https://p.example', 'secret_enc' => 'x']);
    $db->update('sites', ['secret_enc' => Crypto::encrypt('s3cret', "site:$id")], ['id' => $id]); return $id;
};
$NONE = ['site' => false, 'content' => false, 'seo' => false, 'redirects' => false, 'store' => false, 'media' => false, 'versions' => false, 'visits' => false];
$plugin = function (array $features, array $extra = []) use ($B, $json) {
    fakeWeb(["$B/status" => $json(['plugin_version' => '1.4.0', 'features' => $features]), "$B/404s&since_seq=0&limit=500" => $json(['items' => [], 'max_seq' => 0]), "$B/redirects" => $json(['accepted' => 0])] + $extra);
};

test('visit counts: days and their most viewed pages are stored; made-up paths, bad days and huge numbers are dropped or clamped', function () use ($mk, $plugin, $NONE, $B, $json, $day, $db) {
    $id = $mk();
    $plugin(['visits' => true] + $NONE, ["$B/visits&from=" . $day(35) => $json(['today' => $day(0), 'days' => [
        ['day' => $day(2), 'views' => 40, 'pages' => [['/', 25], ['/about/', 15], ["/bad\x00/", 3], ['//evil.example/x', 2], ['no-slash', 1]]],
        ['day' => $day(1), 'views' => 99999999999, 'pages' => []],
        ['day' => 'not-a-day', 'views' => 5, 'pages' => []],
        ['day' => $day(0), 'views' => 7, 'pages' => [['/', 7]]],
    ]])]);
    SiteSync::handleJob(['site_id' => $id]);
    eq(array_column($db->fetchAll('SELECT day, views FROM sw_site_visits WHERE site_id = :s ORDER BY day', ['s' => $id]), 'views', 'day'), [$day(2) => 40, $day(1) => 2000000000, $day(0) => 7]);
    eq(array_column($db->fetchAll('SELECT path, views FROM sw_site_visit_pages WHERE site_id = :s AND day = :d ORDER BY views DESC', ['s' => $id, 'd' => $day(2)]), 'views', 'path'), ['/' => 25, '/about/' => 15], 'only real paths of this site');
    eq($db->fetchOne("SELECT state s, items i FROM sw_site_remote WHERE site_id = :s AND kind = 'visits'", ['s' => $id]), ['s' => 'ok', 'i' => 3]);
    $v = Visits::view($id); eq($v['state'], 'ok'); eq($v['pages'][0], ['/', 32]); eq(count($v['days']), 3);
});

test('visit counts: a second read starts two days before the last day kept and replaces those days; "not ticked" is not_allowed and nothing is requested', function () use ($mk, $plugin, $NONE, $B, $json, $day, $db) {
    $id = $mk();
    $db->query("INSERT INTO sw_site_visits (site_id, day, views) VALUES ($id, '{$day(3)}', 10), ($id, '{$day(1)}', 5)"); $db->query("INSERT INTO sw_site_visit_pages (site_id, day, path_hash, path, views) VALUES ($id, '{$day(1)}', '" . sha1('/old/') . "', '/old/', 5)");
    $plugin(['visits' => true] + $NONE, ["$B/visits&from=" . $day(3) => $json(['days' => [['day' => $day(1), 'views' => 8, 'pages' => [['/new/', 8]]]]])]);   // last day kept is day(1): from = day(3)
    SiteSync::handleJob(['site_id' => $id]);
    eq(array_column($db->fetchAll('SELECT day, views FROM sw_site_visits WHERE site_id = :s ORDER BY day', ['s' => $id]), 'views', 'day'), [$day(3) => 10, $day(1) => 8], 'the re-read day is replaced, the older one kept');
    eq(array_column($db->fetchAll('SELECT path, views FROM sw_site_visit_pages WHERE site_id = :s', ['s' => $id]), 'views', 'path'), ['/new/' => 8], 'its page list is replaced too');
    $plugin($NONE); $db->query("UPDATE sw_site_remote SET fetched_at = '2000-01-01 00:00:00'"); SiteSync::handleJob(['site_id' => $id]);
    eq($db->fetchOne('SELECT COUNT(*) n FROM sw_site_visits')['n'], 0, 'the owner took the choice back: everything counted is deleted'); eq($db->fetchOne('SELECT COUNT(*) n FROM sw_site_visit_pages')['n'], 0);
    eq($db->fetchOne("SELECT state s FROM sw_site_remote WHERE site_id = :s AND kind = 'visits'", ['s' => $id])['s'], 'not_allowed');
    ok(!array_filter(array_column($GLOBALS['__calls'], 'url'), fn ($u) => str_contains($u, '/visits')), 'the visits route was not called');
});

test('visit counts: the overview carries this week against the one before for sites that have counts, null for the rest', function () use ($mk, $day, $db) {
    $id = $mk(); $other = (int)$db->insert('sites', ['name' => 'Q', 'base_url' => 'https://q.example', 'secret_enc' => '']);
    foreach ([[1, 10], [3, 20], [8, 5], [20, 99]] as [$ago, $n]) { $db->query("INSERT INTO sw_site_visits (site_id, day, views) VALUES ($id, '{$day($ago)}', $n)"); }
    eq(Visits::weekPair($id), ['cur' => 30, 'prev' => 5]); eq(Visits::weekPair($other), null);
    $by = array_column(call(OverviewController::class, 'sites')['json']['data']['sites'], null, 'id');
    eq([$by[$id]['counted'], $by[$id]['counted_prev'], $by[$other]['counted']], [30, 5, null]);
});
