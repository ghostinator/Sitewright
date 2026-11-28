<?php
use Sitewright\Core\{Config, SiteSummary, SiteSummaryController};

// The "All sites" table of each page: a row per site with that page's numbers; "no data" is null (a dash), not zero.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); seedAdmin('root', 'root passphrase long here', 'admin'); seedAdmin('vera', 'viewer passphrase long here', 'viewer');
$srv = startServer([]); $base = $srv['base'];
foreach (['sites', 'seo_analysis', 'watch_items', 'audits', 'jobs', 'search_pages', 'analytics_keywords', 'local_locations', 'site_remote', 'media_missing', 'sitemaps', '404_monitor', 'redirections', 'alert_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
$mk = fn (string $n) => (int)$db->insert('sites', ['name' => $n, 'base_url' => "https://$n.example", 'secret_enc' => '', 'sync_enabled' => 0]);
$a = $mk('alpha'); $b = $mk('beta'); $c = $mk('empty');
$q = fn (string $sql, array $p = []) => $db->query($sql, $p);
$ago = fn (int $days) => gmdate('Y-m-d H:i:s', time() - $days * 86400); $L = fn (int $days) => "'" . gmdate('Y-m-d H:i:s', time() - $days * 86400) . "'";   // dates are generated here, so they can be written into the SQL
// seo
$q("INSERT INTO sw_seo_analysis (project_id, url, analysis_type, score, analyzed_at) VALUES ($a, 'https://alpha.example', 'site', 60, {$L(40)}), ($a, 'https://alpha.example', 'site', 80, {$L(2)}), ($a, 'https://rival.example/x/', 'competitor', 50, {$L(2)}), ($b, 'https://beta.example', 'site', 70, {$L(1)}), (0, 'https://loose.example', 'site', 10, {$L(2)})");
// watchlist
$q("INSERT INTO sw_watch_items (project_id, url, last_status, last_score, enabled) VALUES ($a, 'https://alpha.example/1', 'ok', 70, 1), ($a, 'https://alpha.example/2', 'down', 50, 1), ($a, 'https://alpha.example/3', 'ok', NULL, 0)");
// audits: latest done one counts, a newer failed one does not; one running, one waiting
$q("INSERT INTO sw_audits (project_id, base_url, status, summary, finished_at) VALUES ($a, 'https://alpha.example', 'done', :old, {$L(9)}), ($a, 'https://alpha.example', 'done', :new, {$L(3)}), ($a, 'https://alpha.example', 'failed', NULL, {$L(3)}), ($b, 'https://beta.example', 'running', NULL, NULL), ($b, 'https://beta.example', 'queued', NULL, NULL)",
    ['old' => json_encode(['by_severity' => ['high' => 9, 'medium' => 9, 'low' => 9], 'avg_score' => 10]), 'new' => json_encode(['by_severity' => ['high' => 2, 'medium' => 5, 'low' => 11], 'avg_score' => 78])]);
// opportunities (one query at position 12 with plenty of impressions = close to page one)
$q("INSERT INTO sw_search_pages (project_id, connection_id, page, query, impressions, clicks, ctr, position, window_start, window_end) VALUES ($a, 1, 'https://alpha.example/p', 'close query', 500, 5, 1.00, 12.0, {$L(30)}, {$L(2)})");
// local, images, sitemaps, 404, redirects, alerts
$q("INSERT INTO sw_local_locations (project_id, name, business_hours, latitude, longitude) VALUES ($a, 'Main', '{\"mon\":\"9-5\"}', 38.2, -104.6), ($a, 'Annex', NULL, NULL, NULL)");
$q("INSERT INTO sw_site_remote (site_id, kind, state, data, items) VALUES ($a, 'media', 'ok', :d, 1)", ['d' => json_encode(['images' => 120, 'images_without_alt' => 30])]);
$q("INSERT INTO sw_media_missing (site_id, attachment_id, url, status, scanned_at) VALUES ($a, 1, 'https://alpha.example/1.jpg', 'open', NOW()), ($a, 2, 'https://alpha.example/2.jpg', 'open', NOW()), ($a, 3, 'https://alpha.example/3.jpg', 'applied', NOW())");
$q("INSERT INTO sw_sitemaps (project_id, type, url, created_at) VALUES ($a, 'general', 'https://alpha.example/', {$L(4)}), ($a, 'general', 'https://alpha.example/x', {$L(4)})");
$q("INSERT INTO sw_404_monitor (project_id, uri, hits, last_accessed) VALUES ($a, '/gone', 7, {$L(1)}), ($a, '/old', 3, {$L(1)}), ($a, '/ancient', 99, {$L(60)})");
$q("INSERT INTO sw_redirections (project_id, source_url, target_url, status, hits) VALUES ($a, '/a', '/b', 'active', 5), ($a, '/c', '/d', 'inactive', 2)");
$q("INSERT INTO sw_alert_log (event, project_id, outcome, created_at) VALUES ('watch_down', $a, 'sent', {$L(1)}), ('watch_down', $a, 'muted', {$L(1)}), ('watch_down', $a, 'sent', {$L(20)})");
$row = fn (string $page, int $id) => array_column(SiteSummary::forPage($page)['rows'], null, 'id')[$id]['cells'];
$day = fn (int $days) => substr($ago($days), 0, 10);

test('every page has its own columns, a row per site (including sites with nothing yet), and no row for anything that is not a site', function () use ($a, $b, $c) {
    foreach (SiteSummary::PAGES as $page => $def) {
        $s = SiteSummary::forPage($page); eq($s['columns'], $def['columns'], $page); eq(array_column($s['rows'], 'name'), ['alpha', 'beta', 'empty'], $page . ': a row per site, sorted by name');
        foreach ($s['rows'] as $r) { eq(count($r['cells']), count($def['columns']), "$page: one cell per column"); }
    }
    eq(SiteSummary::forPage('dashboard'), null); eq(SiteSummary::forPage('../../etc'), null);
});

test('SEO and competitor analysis: latest score, when, how many in 30 days (a site analysis only counts as the site\'s, the unattached one counts for nobody); competitor shows the latest rival', function () use ($row, $a, $b, $c, $day) {
    eq($row('seo-analysis', $a), ['80', $day(2), '1']); eq($row('seo-analysis', $b), ['70', $day(1), '1']); eq($row('seo-analysis', $c), [null, null, null]);
    eq($row('competitor', $a), ['1', 'rival.example/x', $day(2)]); eq($row('competitor', $b), [null, null, null]);
});

test('watchlist and audits: counts, the latest finished audit (not an older one, not a failed one), and what is running or waiting', function () use ($row, $a, $b, $c, $day) {
    eq($row('watchlist', $a), ['3', '1', '1', '60'], 'average of the scores that exist'); eq($row('watchlist', $c), [null, null, null, null]);
    eq($row('site-audit', $a), [$day(3), '2 / 5 / 11', '78', null]); eq($row('site-audit', $b), [null, null, null, 'running, waiting in line']); eq($row('site-audit', $c), [null, null, null, null]);
});

test('search opportunities, local SEO, images, sitemaps, 404s, redirects and alerts', function () use ($row, $a, $b, $c, $day) {
    eq(array_slice($row('opportunities', $a), 0, 1), ['1']); ok((int)$row('opportunities', $a)[4] > 0, 'possible extra clicks'); eq($row('opportunities', $b), [null, null, null, null, null], 'no search data: dashes, not zeros');
    eq($row('local-seo', $a), ['2', '1', '1']); eq($row('local-seo', $b), [null, null, null]);
    eq($row('image-seo', $a), ['120', '30', '2', '1']); eq($row('image-seo', $b), [null, null, null, null]);
    eq($row('sitemaps', $a), ['2', $day(4)]); eq($row('404-monitor', $a), ['2', '10', $day(1)], 'the 60-day-old one is outside the 30 days'); eq($row('404-monitor', $b), [null, null, null]);
    eq($row('redirections', $a), ['1', '1', '7']); eq($row('alerts', $a), ['2', '1', '1', $day(1)], 'alerts of the last 7 days only');
});

test('API: every signed-in role may read it; an unknown page is a 404 in plain words; nothing from outside a site leaks into a row', function () use ($base, $a) {
    $v = new TestHttp($base); eq($v->login('vera', 'viewer passphrase long here')['status'], 200);
    $r = $v->api('GET', '/api/site-summary?page=watchlist'); eq($r['status'], 200); eq($r['json']['data']['title'], 'Watchlist, by site'); eq($r['json']['data']['rows'][0]['cells'][0], '3');
    eq($v->api('GET', '/api/site-summary?page=nope')['status'], 404); eq($v->api('GET', '/api/site-summary')['status'], 404);
    $anon = new TestHttp($base); ok(in_array($anon->api('GET', '/api/site-summary?page=watchlist')['status'], [401, 403], true), 'signed out: refused');
    $s = json_encode($r['json']); ok(!str_contains($s, 'loose.example') && !str_contains($s, 'secret'), 'no unattached data and no secrets');
});
