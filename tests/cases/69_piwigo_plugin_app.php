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
    eq([$s['paired'], $s['version'], $s['features']], [true, null, ['read' => false, 'sitemap' => false, 'seo_tags' => false, 'redirects' => false, 'media_write' => false, 'noindex' => false, 'robots' => false]]); ok(!str_contains(json_encode($s), $SECRET));
    $raw = (string)$db->fetchOne('SELECT secret_enc FROM sw_site_piwigo_plugin WHERE site_id = :s', ['s' => $id])['secret_enc']; ok(!str_contains($raw, $SECRET)); eq(Crypto::decrypt($raw, 'piwigo_plugin:' . $id), $SECRET);
    foreach ([substr($SECRET, 1), $SECRET . 'a', str_repeat('g', 64), ''] as $bad) { throws(ResponseException::class, fn () => PiwigoPlugin::pair($id, $bad)); }
    PiwigoPlugin::unpair($id); eq(PiwigoPlugin::status($id)['paired'], false); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_piwigo_plugin')['n'], 0);
});
test('sync: signs the request the way the plugin checks it, keeps version and only boolean consents, only a sitemap address on the gallery itself', function () use ($G, $SECRET, $url, $status, $reset) {
    $id = $reset(); $seen = null;
    fakeWeb([$url('/status') => function ($r) use (&$seen, $status, $G) { $seen = $r; return $status(['features' => ['read' => false, 'sitemap' => true, 'seo_tags' => 'yes', 'other' => true], 'sitemap_url' => "$G/plugins/sitewright/sitemap.php"]); }]);
    PiwigoPlugin::handleJob(['site_id' => $id]); $s = PiwigoPlugin::status($id);
    eq([$s['version'], $s['features'], $s['sitemap_url'], $s['last_status']], ['1.0.0', ['read' => false, 'sitemap' => true, 'seo_tags' => false, 'redirects' => false, 'media_write' => false, 'noindex' => false, 'robots' => false], "$G/plugins/sitewright/sitemap.php", 'ok']);
    $h = implode(' ', $seen['headers']); ok(preg_match('/X-Sitewright-Signature: t=(\d+),n=([a-f0-9]{24}),s=([a-f0-9]{64})/', $h, $m) === 1, $h);
    eq($m[3], \Sitewright\Core\SiteSync::sign($SECRET, 'GET', '/sitewright/v1/status', (int)$m[1], $m[2], ''), 'the signature covers method, route, time, nonce and body'); ok(!str_contains($seen['url'], $SECRET));
    fakeWeb([$url('/status') => $status(['sitemap_url' => 'https://evil.example/sitemap.xml'])]); PiwigoPlugin::handleJob(['site_id' => $id]); eq(PiwigoPlugin::status($id)['sitemap_url'], null, 'another host is dropped');
    fakeWeb([$url('/status') => $status(['sitemap_url' => 'http://gallery.example/plugins/sitewright/sitemap.php'])]); PiwigoPlugin::handleJob(['site_id' => $id]); eq(PiwigoPlugin::status($id)['sitemap_url'], null, 'http on an https site (a proxy hiding https) is dropped, not advertised');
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
    fakeWeb([$url('/status') => $status(['features' => ['read' => true, 'sitemap' => false, 'seo_tags' => false, 'redirects' => false, 'media_write' => false, 'noindex' => false, 'robots' => false]]),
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
    fakeWeb([$url('/status') => $status(['features' => ['read' => true, 'sitemap' => false, 'seo_tags' => false, 'redirects' => false, 'media_write' => false, 'noindex' => false, 'robots' => false]]), $url('/404s', '&since_seq=0&limit=500') => $json(['code' => 'sitewright_consent', 'message' => 'off'], 403), $url('/inventory') => $json(['code' => 'sitewright_consent', 'message' => 'off'], 403)]);
    PiwigoPlugin::handleJob(['site_id' => $id]); eq(PiwigoPlugin::status($id)['last_status'], 'ok');
    $db->query('UPDATE sw_site_piwigo_plugin SET fetched_at = NULL'); eq(PiwigoPlugin::scheduleDue(), 1); eq(PiwigoPlugin::scheduleDue(), 0);
    $db->query('TRUNCATE sw_jobs'); $db->query('UPDATE sw_site_piwigo_plugin SET fetched_at = UTC_TIMESTAMP()'); eq(PiwigoPlugin::scheduleDue(), 0, 'just checked: not due');
});

use Sitewright\Core\{PiwigoController, Remedies};
test('plugin routes are administrators only; pairing answers 202 with a job and never returns the secret; a short secret is 400; check without pairing is 409; unpair removes it', function () use ($db, $SECRET, $reset) {
    $routes = require __DIR__ . '/../../config/routes.php'; $want = ['POST /api/sites/{id}/piwigo/plugin', 'DELETE /api/sites/{id}/piwigo/plugin', 'POST /api/sites/{id}/piwigo/plugin/check'];
    foreach ($want as $w) { [$m, $p] = explode(' ', $w); $hit = array_values(array_filter($routes, fn ($r) => $r[0] === $m && $r[1] === $p)); eq(count($hit), 1, $w); eq($hit[0][3]['role'] ?? null, 'admin', $w); }
    $id = $reset(); PiwigoPlugin::unpair($id); $c = PiwigoController::class;
    eq(call($c, 'pluginCheck', [], ['id' => (string)$id])['status'], 409);
    eq(call($c, 'pluginPair', ['method' => 'POST', 'body' => ['secret' => substr($SECRET, 1)]], ['id' => (string)$id])['status'], 400);
    $r = call($c, 'pluginPair', ['method' => 'POST', 'body' => ['secret' => " $SECRET\n"]], ['id' => (string)$id]); eq($r['status'], 202); ok($r['json']['data']['job_id'] > 0); ok(!str_contains(json_encode($r), $SECRET));
    $s = call($c, 'show', [], ['id' => (string)$id]); eq($s['json']['data']['plugin']['paired'], true); ok(!str_contains(json_encode($s), $SECRET));
    eq(call($c, 'pluginCheck', [], ['id' => (string)$id])['json']['data']['job_id'], $r['json']['data']['job_id'], 'not queued twice');
    eq(call($c, 'pluginUnpair', ['method' => 'DELETE'], ['id' => (string)$id])['status'], 200); eq(PiwigoPlugin::status($id)['paired'], false);
});
test('fix steps: on a Piwigo site the three findings name the plugin and the consent to tick; other platforms keep their steps; there is no fix button for Piwigo', function () {
    foreach (['social_tags_missing' => 'seo_tags', 'sitemap_missing' => 'sitemap', 'robots_missing_sitemap' => 'sitemap'] as $code => $consent) {
        $r = Remedies::for($code, ['platform' => 'Piwigo']); ok(count($r['steps']) >= 2, $code); ok(str_contains(implode(' ', $r['steps']), $consent), $code . ' names ' . $consent); eq($r['fix'], null, $code . ': no WordPress fix on Piwigo');
        ok(Remedies::for($code, ['platform' => 'WordPress'])['steps'] !== $r['steps'], $code . ': WordPress unchanged');
        eq(Remedies::for($code, [])['steps'], Remedies::for($code, ['platform' => 'Drupal'])['steps'], $code . ': unknown platforms stay generic');
    }
});

test('deleting a site removes its plugin pairing; a pairing whose site is gone is never scheduled; an unreachable or failing gallery is not asked again before the interval (no job flood)', function () use ($db, $url, $status, $reset) {
    $id = $reset(); $del = resp(fn () => (new Sitewright\Core\SiteController())->delete(['id' => (string)$id]));
    eq($del['status'], 200); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_site_piwigo_plugin')['n'], 0, 'the pairing goes with the site');
    $id = $reset(); $db->query('DELETE FROM sw_sites'); $db->query('UPDATE sw_site_piwigo_plugin SET fetched_at = NULL'); eq(PiwigoPlugin::scheduleDue(), 0, 'orphan pairing: not scheduled');
    $id = $reset(); $db->query('UPDATE sw_site_piwigo_plugin SET fetched_at = NULL'); fakeWeb([$url('/status') => [503, [], 'busy']]);
    throws(JobRetryException::class, fn () => PiwigoPlugin::handleJob(['site_id' => $id])); $db->query('TRUNCATE sw_jobs');
    eq(PiwigoPlugin::scheduleDue(), 0, 'a gallery that is down is not queued again every minute');
    $db->query('DELETE FROM sw_site_piwigo_plugin'); eq(PiwigoPlugin::pair($id, str_repeat('ab', 32)), null);
    throws(JobFailedException::class, fn () => PiwigoPlugin::handleJob(['site_id' => 99999])); eq(PiwigoPlugin::scheduleDue(), 1, 'unrelated: the real pairing is still due');
});

use Sitewright\Core\{Jobs, SiteAudit};
test('the audit reads the sitemap the plugin publishes (when paired and its sitemap switch is on): no "no sitemap" finding, and the robots.txt line is still asked for', function () use ($db, $G, $url, $status, $reset) {
    Config::set('pagespeed.enabled', false); Config::set('sites.rdap_enabled', false); Config::set('limits.crawl_delay_ms', 0);
    $id = $reset(); $db->query('TRUNCATE sw_audits'); $db->query('TRUNCATE sw_audit_pages'); $db->query('TRUNCATE sw_audit_issues');
    $page = fn (string $t) => html("<h1>$t</h1><p>" . str_repeat('word ', 80) . '</p>', "<title>$t of the gallery site</title><meta name=\"description\" content=\"A page about $t that is long enough to count as a description for search results here.\">");
    $web = [$G . '/' => $page('Home'), $G . '/robots.txt' => [200, ['Content-Type' => 'text/plain'], "User-agent: *\nAllow: /\n"],
        $G . '/plugins/sitewright/sitemap.php' => [200, ['Content-Type' => 'application/xml'], '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . $G . '/</loc></url></urlset>']];
    $run = function () use ($db, $id, $G, $web) { fakeWeb($web); SiteAudit::start($id, $G . '/', null); while (Jobs::runNext()) {} return json_decode((string)$db->fetchOne('SELECT summary FROM sw_audits ORDER BY id DESC LIMIT 1')['summary'], true); };
    $before = $run(); ok(($before['by_code']['sitemap_missing'] ?? 0) === 1, 'without the plugin: no sitemap found ' . json_encode($before['by_code']));
    $db->query('UPDATE sw_site_piwigo_plugin SET features = :f, sitemap_url = :u', ['f' => json_encode(['read' => false, 'sitemap' => true, 'seo_tags' => false]), 'u' => $G . '/plugins/sitewright/sitemap.php']); $db->query('TRUNCATE sw_audits');
    $after = $run(); ok(!isset($after['by_code']['sitemap_missing']), 'with the plugin sitemap: found ' . json_encode($after['by_code'])); ok(($after['by_code']['robots_missing_sitemap'] ?? 0) === 1, 'robots.txt still has no Sitemap line: ' . json_encode($after['by_code']));
    $db->query('UPDATE sw_site_piwigo_plugin SET features = :f', ['f' => json_encode(['read' => true, 'sitemap' => false, 'seo_tags' => false])]); $db->query('TRUNCATE sw_audits');
    ok(($run()['by_code']['sitemap_missing'] ?? 0) === 1, 'sitemap switch off: not used');
});

test('a paired Piwigo site is listed with its plugin status (not "no plugin"); the overview counts it as having a plugin', function () use ($db, $reset) {
    $id = $reset(); $db->query("UPDATE sw_site_piwigo_plugin SET plugin_version = '1.0.0', last_status = 'ok'");
    $d = resp(fn () => (new Sitewright\Core\SiteController())->list([]));
    $row = array_values(array_filter($d['json']['data']['sites'], fn ($s) => (int)$s['id'] === $id))[0]; eq($row['piwigo_plugin'], ['version' => '1.0.0', 'status' => 'ok']);
    $db->query('TRUNCATE sw_site_piwigo_plugin'); $d = resp(fn () => (new Sitewright\Core\SiteController())->list([]));
    eq(array_values(array_filter($d['json']['data']['sites'], fn ($s) => (int)$s['id'] === $id))[0]['piwigo_plugin'], null);
});
test('a finished audit ends on its last step, and the history lists the progress text', function () use ($db, $G) {
    Config::set('pagespeed.enabled', false); Config::set('sites.rdap_enabled', false);
    $id = $db->fetchOne('SELECT id FROM sw_sites LIMIT 1')['id'] ?? 0; $db->query('TRUNCATE sw_audits');
    fakeWeb([$G . '/' => html('<h1>Home</h1><p>' . str_repeat('word ', 80) . '</p>', '<title>Home of the gallery site</title>'), $G . '/robots.txt' => [200, ['Content-Type' => 'text/plain'], "User-agent: *\nAllow: /\n"]]);
    SiteAudit::start((int)$id, $G . '/', null); while (Jobs::runNext()) {}
    eq((string)$db->fetchOne('SELECT progress FROM sw_audits ORDER BY id DESC LIMIT 1')['progress'], 'Step 7 of 7: Saving the results');
    $d = resp(fn () => (new Sitewright\Core\SiteAuditController())->list([])); ok(array_key_exists('progress', $d['json']['data']['audits'][0]));
});

test('redirects: a rule with the page in the query is allowed only on a gallery paired with the plugin, only in Piwigo\'s form; the WordPress push never carries one', function () use ($db, $reset) {
    $id = $reset(); $db->query('TRUNCATE sw_redirections');
    $add = fn (string $src, int $site) => call(Sitewright\Modules\Redirections\RedirectionsController::class, 'add', ['method' => 'POST', 'body' => ['source_url' => $src, 'target_url' => '/index.php?/category/new', 'redirect_type' => '301', 'project_id' => $site]]);
    eq($add('/index.php?/category/old', $id)['status'], 201); eq($add('/index.php?/category/old2', 9999)['status'], 400, 'a site without the plugin: still path only');
    eq($add('/a?x=1', $id)['status'], 400, 'not Piwigo\'s form'); eq($add('/index.php?', $id)['status'], 400); eq($add('/page#frag', $id)['status'], 400);
    $wp = (int)$db->insert('sites', ['name' => 'WP', 'base_url' => 'https://wp.example', 'secret_enc' => Crypto::encrypt('k', 'site:' . 1), 'sync_enabled' => 1]);
    $db->insert('redirections', ['project_id' => $wp, 'source_url' => '/p?x=1', 'target_url' => '/q', 'redirect_type' => '301', 'status' => 'active']); $db->insert('redirections', ['project_id' => $wp, 'source_url' => '/plain', 'target_url' => '/q', 'redirect_type' => '301', 'status' => 'active']);
    $sent = null; fakeWeb(['https://wp.example/?rest_route=/sitewright/v1/redirects' => function ($r) use (&$sent) { $sent = $r['body']; return [200, [], '{"accepted":1}']; }, 'https://wp.example/?rest_route=/sitewright/v1/status' => [200, [], '{}']]);
    $m = new ReflectionMethod(Sitewright\Core\SiteSync::class, 'push'); $m->setAccessible(true);
    $site = $db->fetchOne('SELECT * FROM sw_sites WHERE id = :i', ['i' => $wp]); $m->invoke(null, $site, 'k', true);
    $rules = json_decode((string)$sent, true)['rules']; eq(array_column($rules, 'source'), ['/plain'], 'a query rule never goes to a WordPress site');
});
test('redirects push: with the redirects switch on (plugin 1.1.0+) the active 301/308/410 rules go in one signed POST, only when the set changed; an old plugin or the switch off pushes nothing', function () use ($db, $G, $SECRET, $url, $status, $json, $reset) {
    $id = $reset(); $db->query('TRUNCATE sw_redirections'); $posts = [];
    $on = $status(['plugin_version' => '1.1.0', 'features' => ['read' => false, 'sitemap' => false, 'seo_tags' => false, 'redirects' => true]]);
    fakeWeb([$url('/status') => $on, $url('/redirects') => function ($r) use (&$posts, $json) { $posts[] = $r; return $json(['accepted' => 1]); }]);
    PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 1, 'an empty set is pushed once so the gallery is cleared');
    $db->insert('redirections', ['project_id' => $id, 'source_url' => '/index.php?/category/old', 'target_url' => '/index.php?/category/new', 'redirect_type' => '301', 'status' => 'active']);
    $db->insert('redirections', ['project_id' => $id, 'source_url' => '/tmp', 'target_url' => '/x', 'redirect_type' => '302', 'status' => 'active']); $db->insert('redirections', ['project_id' => $id, 'source_url' => '/off', 'target_url' => '/x', 'redirect_type' => '301', 'status' => 'inactive']);
    PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 2); $p = $posts[1]; $body = (string)$p['body']; $rules = json_decode($body, true)['rules']; eq(array_column($rules, 'source'), ['/index.php?/category/old']);
    $h = implode(' ', $p['headers']); ok(preg_match('/s=([a-f0-9]{64})/', $h, $m) === 1 && preg_match('/t=(\d+),n=([a-f0-9]{24})/', $h, $tn) === 1 && $m[1] === Sitewright\Core\SiteSync::sign($SECRET, 'POST', '/sitewright/v1/redirects', (int)$tn[1], $tn[2], $body), 'the signature covers the POST body');
    PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 2, 'unchanged: not pushed again');
    PiwigoPlugin::markDirty(); eq($db->fetchOne('SELECT fetched_at FROM sw_site_piwigo_plugin')['fetched_at'], null); ok(PiwigoPlugin::scheduleDue() >= 1, 'a rule change makes the next scheduler pass look');
    fakeWeb([$url('/status') => $status(['plugin_version' => '1.0.1', 'features' => ['read' => false, 'sitemap' => false, 'seo_tags' => false, 'redirects' => true]])]); $db->query('UPDATE sw_site_piwigo_plugin SET rules_hash = NULL'); PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 2, 'a plugin older than 1.1.0 is not sent rules');
    fakeWeb([$url('/status') => $status()]); PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 2, 'switch off: nothing sent');
});

$wr = function () use ($db, $G, $url, $status, $json, $reset) {   // a paired gallery whose plugin (1.2.0) has media_write on, with three scanned photos and three suggestions
    $id = $reset(); foreach (['piwigo_photos', 'piwigo_suggestions'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $db->query('UPDATE sw_site_piwigo_plugin SET plugin_version = :v, features = :f', ['v' => '1.2.0', 'f' => json_encode(['read' => false, 'sitemap' => false, 'seo_tags' => false, 'redirects' => false, 'media_write' => true])]);
    foreach ([[1, 'IMG_0001', 'IMG_0001.jpg', 0, 0], [2, 'A real title', 'b.jpg', 0, 0], [3, 'IMG_0003', 'IMG_0003.jpg', 1, 2]] as [$p, $n, $f, $c, $t]) {
        $db->query('INSERT INTO sw_piwigo_photos (site_id, photo_id, name, file, has_comment, tag_count, issues, scanned_at) VALUES (:s, :p, :n, :f, :c, :t, :i, NOW())', ['s' => $id, 'p' => $p, 'n' => $n, 'f' => $f, 'c' => $c, 't' => $t, 'i' => 'title']);
        $db->query("INSERT INTO sw_piwigo_suggestions (site_id, photo_id, state, title, description, tags, created_at) VALUES (:s, :p, 'pending', :t, :d, :g, NOW())", ['s' => $id, 'p' => $p, 't' => "Title $p", 'd' => "Description $p", 'g' => json_encode(['tag' . $p])]);
    }
    return $id;
};
test('photo text through the plugin: one signed POST; the title only where it is still a file name, the description only where there is none, tags only where there are none; the undo batch is kept; undo goes through the plugin too', function () use ($db, $G, $SECRET, $url, $json, $wr) {
    $id = $wr(); $posts = [];
    fakeWeb([$url('/photos') => function ($r) use (&$posts, $json) { $b = json_decode($r['body'], true); $posts[] = $b; return $json(['batch' => $b['batch'], 'results' => array_map(fn ($i) => ['id' => $i['id'], 'set' => array_values(array_filter([isset($i['title']) ? 'title' : null, isset($i['description']) ? 'description' : null, isset($i['tags']) ? 'tags' : null])), 'error' => null], $b['items'])]); },
        $url('/photos/undo') => function ($r) use (&$posts, $json) { $b = json_decode($r['body'], true); $posts[] = $b; return $json(['batch' => $b['batch'], 'results' => [['id' => $b['ids'][0], 'undone' => ['title'], 'kept' => []]]]); }]);
    $ids = array_map('intval', array_column($db->fetchAll('SELECT id FROM sw_piwigo_suggestions ORDER BY photo_id'), 'id'));
    $res = Sitewright\Core\PiwigoSuggest::apply($id, $ids); eq(count($posts), 1, 'one call for the whole batch'); $items = $posts[0]['items']; eq(count($items), 3);
    eq([isset($items[0]['title']), isset($items[0]['description']), isset($items[0]['tags'])], [true, true, true], 'photo 1 lacks everything'); eq([isset($items[1]['title']), isset($items[1]['description'])], [false, true], 'photo 2 already has a real title'); eq([isset($items[2]['title']), isset($items[2]['description']), isset($items[2]['tags'])], [true, false, false], 'photo 3 has a text and tags');
    eq($items[0]['expect_name'], 'IMG_0001'); eq(array_column($res, 'ok'), [true, true, true]);
    $a = $db->fetchOne("SELECT state, previous FROM sw_piwigo_suggestions WHERE photo_id = 1"); eq($a['state'], 'applied'); $prev = json_decode($a['previous'], true); eq([$prev['plugin'], $prev['set']], [true, ['title', 'description', 'tags']]);
    Sitewright\Core\PiwigoSuggest::undo($id, $ids[0]); eq($posts[1]['batch'], $prev['batch']); eq($posts[1]['ids'], [1]); eq($db->fetchOne("SELECT state FROM sw_piwigo_suggestions WHERE photo_id = 1")['state'], 'pending');
});
test('photo text through the plugin: a plugin without media_write, or older than 1.2.0, is not used; a gallery that cannot be reached or refuses is a message per photo and nothing is marked applied', function () use ($db, $url, $json, $wr) {
    $id = $wr(); ok(Sitewright\Core\PiwigoPlugin::canWrite($id));
    $db->query("UPDATE sw_site_piwigo_plugin SET features = :f", ['f' => json_encode(['media_write' => false, 'noindex' => false, 'robots' => false])]); ok(!Sitewright\Core\PiwigoPlugin::canWrite($id));
    $db->query("UPDATE sw_site_piwigo_plugin SET features = :f, plugin_version = '1.1.0'", ['f' => json_encode(['media_write' => true])]); ok(!Sitewright\Core\PiwigoPlugin::canWrite($id));
    $db->query("UPDATE sw_site_piwigo_plugin SET plugin_version = '1.2.0'"); $ids = array_map('intval', array_column($db->fetchAll('SELECT id FROM sw_piwigo_suggestions ORDER BY photo_id'), 'id'));
    fakeWeb([$url('/photos') => $json(['code' => 'sitewright_consent', 'message' => 'x'], 403)]); $res = Sitewright\Core\PiwigoSuggest::apply($id, $ids);
    eq(array_unique(array_column($res, 'ok')), [false]); ok(str_contains($res[0]['error'], 'media_write')); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE state = 'applied'")['n'], 0);
    fakeWeb([$url('/photos') => [503, [], 'down']]); $res = Sitewright\Core\PiwigoSuggest::apply($id, $ids); eq(array_unique(array_column($res, 'ok')), [false]); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE state = 'applied'")['n'], 0);
});
test('scheduled batches: approve moves waiting suggestions to approved, a run writes only batch_size of them, one run per gallery per batch_minutes, stopping returns them to waiting; a refused photo is marked failed, not retried for ever', function () use ($db, $url, $json, $wr) {
    $id = $wr(); Config::set('piwigo.batch_size', 5); Config::set('piwigo.batch_minutes', 10); $db->query('TRUNCATE sw_jobs');
    for ($p = 10; $p < 18; $p++) { $db->query("INSERT INTO sw_piwigo_suggestions (site_id, photo_id, state, title, description, tags, created_at) VALUES (:s, :p, 'pending', :t, 'd', NULL, NOW())", ['s' => $id, 'p' => $p, 't' => "T$p"]); $db->query('INSERT INTO sw_piwigo_photos (site_id, photo_id, name, file, has_comment, tag_count, issues, scanned_at) VALUES (:s, :p, :n, :f, 0, 0, :i, NOW())', ['s' => $id, 'p' => $p, 'n' => "IMG_$p", 'f' => "IMG_$p.jpg", 'i' => 'title']); }
    eq(Sitewright\Core\PiwigoSuggest::approve($id, []), 11); eq(Sitewright\Core\PiwigoSuggest::scheduleDue(), 1); eq(Sitewright\Core\PiwigoSuggest::scheduleDue(), 0, 'one open job per gallery');
    $calls = 0; fakeWeb([$url('/photos') => function ($r) use (&$calls, $json) { $calls++; $b = json_decode($r['body'], true); return $json(['batch' => $b['batch'], 'results' => array_map(fn ($i) => $i['id'] === 11 ? ['id' => 11, 'set' => [], 'error' => 'No such photo'] : ['id' => $i['id'], 'set' => ['title'], 'error' => null], $b['items'])]); }]);
    $r = Sitewright\Core\PiwigoSuggest::handleApplyJob(['site_id' => $id]); eq($calls, 1); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE state = 'applied'")['n'], 4); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE state = 'approved'")['n'], 6);
    eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE state = 'failed'")['n'], 1); ok(str_contains($r['message'], '4'));
    eq(Sitewright\Core\PiwigoSuggest::unapprove($id), 6); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_piwigo_suggestions WHERE state = 'approved'")['n'], 0); eq(Sitewright\Core\PiwigoSuggest::handleApplyJob(['site_id' => $id])['data']['applied'], 0);
    $routes = require __DIR__ . '/../../config/routes.php'; $mine = array_values(array_filter($routes, fn ($x) => str_contains($x[1], 'suggestions/approve') || str_contains($x[1], 'suggestions/unapprove'))); eq(count($mine), 2); foreach ($mine as $x) { eq($x[3]['role'], 'admin'); }
});

test('page rules: lines are cleaned and capped; the global list, the site\'s own and its do-not-index pages are all left out of an audit (not fetched, not reported, links to them not followed); other pages are still crawled', function () use ($db, $G, $reset) {
    Config::set('pagespeed.enabled', false); Config::set('sites.rdap_enabled', false); Config::set('limits.crawl_delay_ms', 0); Config::set('crawl.exclude_patterns', ['/secret/*']);
    $id = $reset(); $db->query('TRUNCATE sw_audits'); $db->query('TRUNCATE sw_audit_pages'); $db->query('TRUNCATE sw_audit_issues');
    [$ok, $bad] = Sitewright\Core\SiteRules::parse("*lang=*\n/index.php?/categories&lang=*\n no-slash\n/has space\n*lang=*\n/tags"); eq($ok, ['*lang=*', '/index.php?/categories&lang=*', '/tags']); eq($bad, ['no-slash', '/has space']);
    $r = Sitewright\Core\SiteRules::save($id, "/tags\n/zzz", "*lang=*\nbad"); eq([$r['audit'], $r['noindex'], $r['rejected']], [2, 1, ['bad']]);
    $page = fn (string $t, string $links = '') => html("<h1>$t</h1><p>" . str_repeat('word ', 80) . "</p>$links", "<title>$t of the gallery site</title><meta name=\"description\" content=\"A page about $t that is long enough to count as a description for search results here.\">");
    $web = [$G . '/' => $page('Home', '<a href="/index.php?/categories&lang=sl_SI">sl</a><a href="/tags">t</a><a href="/secret/x">s</a><a href="/ok">ok</a>'), $G . '/ok' => $page('Okpage'), $G . '/robots.txt' => [200, ['Content-Type' => 'text/plain'], "User-agent: *\nAllow: /\n"],
        $G . '/index.php?/categories&lang=sl_SI' => $page('Slovene'), $G . '/tags' => $page('Tags'), $G . '/secret/x' => $page('Secret')];
    fakeWeb($web); SiteAudit::start($id, $G . '/', null); while (Jobs::runNext()) {}
    $urls = array_column($db->fetchAll('SELECT url FROM sw_audit_pages'), 'url'); sort($urls); eq($urls, [$G . '/', $G . '/ok'], 'only the pages that are not left out');
    $asked = array_map(fn ($c) => $c['url'], $GLOBALS['__calls']); ok(!array_filter($asked, fn ($u) => str_contains($u, 'lang=') || str_contains($u, '/tags') || str_contains($u, '/secret')), 'never even fetched');
    eq(Sitewright\Core\SiteRules::excludedFor($id), ['/secret/*', '/tags', '/zzz', '*lang=*']); Config::set('crawl.exclude_patterns', []);
    $d = resp(fn () => (new Sitewright\Core\SiteRulesController())->show(['id' => (string)$id])); eq($d['json']['data']['audit'], "/tags\n/zzz"); eq($d['json']['data']['noindex'], '*lang=*');
});
test('noindex push: with the noindex switch on (plugin 1.3.0+) the rules go in one signed POST, only when they changed; saving rules makes the next scheduler pass look; an old plugin or the switch off pushes nothing', function () use ($db, $G, $SECRET, $url, $status, $json, $reset) {
    $id = $reset(); $posts = []; $on = $status(['plugin_version' => '1.3.0', 'features' => ['read' => false, 'sitemap' => false, 'seo_tags' => false, 'redirects' => false, 'media_write' => false, 'noindex' => true]]);
    fakeWeb([$url('/status') => $on, $url('/noindex') => function ($r) use (&$posts, $json) { $posts[] = $r; return $json(['accepted' => 1]); }]);
    PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 1, 'an empty list is pushed once so the gallery is cleared');
    Sitewright\Core\SiteRules::save($id, '', "*lang=*\n/tags"); eq($db->fetchOne('SELECT fetched_at FROM sw_site_piwigo_plugin')['fetched_at'], null, 'saving makes the next pass look');
    PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 2); $b = (string)$posts[1]['body']; eq(json_decode($b, true)['rules'], ['*lang=*', '/tags']);
    $h = implode(' ', $posts[1]['headers']); ok(preg_match('/s=([a-f0-9]{64})/', $h, $m) === 1 && preg_match('/t=(\d+),n=([a-f0-9]{24})/', $h, $tn) === 1 && $m[1] === Sitewright\Core\SiteSync::sign($SECRET, 'POST', '/sitewright/v1/noindex', (int)$tn[1], $tn[2], $b), 'the signature covers the body');
    PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 2, 'unchanged: not pushed again');
    fakeWeb([$url('/status') => $status(['plugin_version' => '1.2.0', 'features' => ['noindex' => true]])]); $db->query('UPDATE sw_site_piwigo_plugin SET noindex_hash = NULL'); PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 2, 'older than 1.3.0: nothing sent');
    fakeWeb([$url('/status') => $status()]); PiwigoPlugin::handleJob(['site_id' => $id]); eq(count($posts), 2, 'switch off: nothing sent');
    $routes = require __DIR__ . '/../../config/routes.php'; $m2 = array_values(array_filter($routes, fn ($x) => str_contains($x[1], 'page-rules'))); eq(count($m2), 2); foreach ($m2 as $x) { eq($x[3]['role'], 'admin'); }
});

test('picture proxy: shows a picture from a connected site\'s own host only (any size of it), only a real picture comes back, nothing else is fetched, and it is for editors and up', function () use ($db, $reset) {
    $id = $reset(); $png = base64_decode(PNG_1X1); $calls = 0;
    fakeWeb(['https://gallery.example/_data/i/1-sm.jpg' => function () use (&$calls, $png) { $calls++; return [200, ['Content-Type' => 'image/png'], $png]; }, 'https://gallery.example/page.html' => [200, ['Content-Type' => 'text/html'], '<b>x</b>'], 'https://evil.example/a.png' => function () use (&$calls, $png) { $calls++; return [200, ['Content-Type' => 'image/png'], $png]; }]);
    $q = fn (string $u) => call(Sitewright\Core\ImageProxyController::class, 'show', ['query' => ['u' => $u]]);
    $r = $q('https://gallery.example/_data/i/1-sm.jpg'); eq($r['status'], 200); eq($r['body'], $png); eq($r['headers']['Content-Type'], 'image/png'); ok(str_contains($r['headers']['Content-Security-Policy'], "default-src 'none'"));
    eq($q('https://www.gallery.example/_data/i/1-sm.jpg')['status'], 502, 'the www form of a site host is allowed by name (this fake has no such page)');
    eq([$q('https://evil.example/a.png')['status'], $calls], [403, 1], 'another host is refused before anything is fetched'); eq($q('javascript:alert(1)')['status'], 400); eq($q('')['status'], 400); eq($q('https://gallery.example/page.html')['status'], 415, 'not a picture');
    $routes = require __DIR__ . '/../../config/routes.php'; $m = array_values(array_filter($routes, fn ($x) => str_contains($x[1], 'image-proxy'))); eq(count($m), 1); eq($m[0][3]['role'], 'editor');
});

test('photo list timer: only the offered hours are accepted; a gallery whose last scan is older than its hours is queued once, one that is off, recent or not connected is not; the photo data on screen is read from Sitewright, not from the gallery', function () use ($db, $reset) {
    $id = $reset(); foreach (['site_piwigo', 'piwigo_photos', 'jobs'] as $t) { $db->query("TRUNCATE sw_$t"); } $db->query('INSERT INTO sw_site_piwigo (site_id, key_enc) VALUES (:s, :k)', ['s' => $id, 'k' => 'x']);
    eq(Sitewright\Core\Piwigo::scanHours($id), 0); eq(Sitewright\Core\Piwigo::scheduleScans(), 0, 'off by default');
    throws(Sitewright\Core\ResponseException::class, fn () => Sitewright\Core\Piwigo::setScanHours($id, 5)); throws(JobFailedException::class, fn () => Sitewright\Core\Piwigo::setScanHours(99999, 6));
    Sitewright\Core\Piwigo::setScanHours($id, 6); eq(Sitewright\Core\Piwigo::scanHours($id), 6); eq(Sitewright\Core\Piwigo::scheduleScans(), 1, 'never scanned: due'); eq(Sitewright\Core\Piwigo::scheduleScans(), 1, 'a scan already open is not queued twice'); eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'piwigo_scan'")['n'], 1);
    $db->query('TRUNCATE sw_jobs'); $db->query("INSERT INTO sw_piwigo_photos (site_id, photo_id, name, file, has_comment, issues, scanned_at) VALUES (:s, 1, 'a', 'a.jpg', 0, '', UTC_TIMESTAMP() - INTERVAL 2 HOUR)", ['s' => $id]);
    eq(Sitewright\Core\Piwigo::scheduleScans(), 0, 'scanned 2 hours ago, every 6: not due'); $db->query("UPDATE sw_piwigo_photos SET scanned_at = UTC_TIMESTAMP() - INTERVAL 7 HOUR"); eq(Sitewright\Core\Piwigo::scheduleScans(), 1, '7 hours ago: due');
    $calls = 0; fakeWeb([]); $d = resp(fn () => (new Sitewright\Core\PiwigoController())->photos(['id' => (string)$id])); eq([$d['json']['data']['scan_hours'], $d['json']['data']['scan_choices']], [6, [0, 6, 12, 24, 72, 168]]); eq(count($GLOBALS['__calls'] ?? []), 0, 'no request to the gallery to show the list');
    $routes = require __DIR__ . '/../../config/routes.php'; $m = array_values(array_filter($routes, fn ($x) => str_contains($x[1], 'scan-timer'))); eq(count($m), 1); eq($m[0][3]['role'], 'admin');
});
test('picture proxy keeps small pictures: the second look does not ask the site again; a stale one is asked for again; a big one is not kept', function () use ($db, $reset) {
    $id = $reset(); $db->query('TRUNCATE sw_image_cache'); $png = base64_decode(PNG_1X1); $n = 0; $big = str_repeat('x', 1100000);
    fakeWeb(['https://gallery.example/_data/i/s.png' => function () use (&$n, $png) { $n++; return [200, ['Content-Type' => 'image/png'], $png]; }, 'https://gallery.example/big.png' => function () use (&$n, $big) { $n++; return [200, ['Content-Type' => 'image/png'], $big]; }]);
    $q = fn (string $u) => call(Sitewright\Core\ImageProxyController::class, 'show', ['query' => ['u' => $u]]);
    $q('https://gallery.example/_data/i/s.png'); $r = $q('https://gallery.example/_data/i/s.png'); eq([$n, $r['status'], $r['body'], $r['headers']['Content-Type']], [1, 200, $png, 'image/png'], 'asked once');
    $db->query("UPDATE sw_image_cache SET fetched_at = UTC_TIMESTAMP() - INTERVAL 31 DAY"); $q('https://gallery.example/_data/i/s.png'); eq($n, 2, 'older than 30 days: asked again');
    $q('https://gallery.example/big.png'); $q('https://gallery.example/big.png'); eq($n, 4, 'over 1 MB is not kept'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_image_cache')['n'], 1);
});
