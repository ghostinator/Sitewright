<?php
use Sitewright\Core\{Config, Crypto, OverviewController, SiteController, SiteProfile};

// Which connector buttons a site gets: decided by what its home page says it is built with, or by an existing connection.
$page = fn (string $head, string $body = '') => "<!doctype html><html><head><title>T</title>$head</head><body>$body</body></html>";
$platform = fn (string $html) => SiteProfile::parse($html, 'text/html; charset=utf-8', 'https://x.example/', '')['platform'] ?? null;

test('Discourse and Piwigo are recognised from the home page (the generator tag, and Discourse\'s page shell as a fallback); look-alikes are not', function () use ($page, $platform) {
    eq($platform($page('<meta name="generator" content="Discourse 2026.5.0-latest.1 - https://github.com/discourse/discourse version abc">')), 'Discourse');
    eq($platform($page('<meta name="generator" content="Piwigo (aka PWG), see piwigo.org">')), 'Piwigo');
    eq($platform($page('<meta name=\'GENERATOR\' content=\'Piwigo (aka PWG)\'>')), 'Piwigo', 'any case');
    eq($platform($page('', '<discourse-assets></discourse-assets><div data-discourse-setup=\'{"x":1}\'></div>')), 'Discourse', 'no generator tag, but the page shell');
    eq($platform($page('<meta name="generator" content="WordPress 7.1">', '<p>We run a Discourse forum and a Piwigo gallery</p>')), 'WordPress', 'a mention in the text is not detection');
    eq($platform($page('', '<p>Photos by piwigo-fan</p>')), null);
    eq($platform($page('<meta name="generator" content="Ghost 5.0">')), 'Ghost');
    eq($platform($page('<meta name="generator" content="Hand written">')), 'Hand written', 'an unknown generator is still shown as is');
});

$_pl = null;
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
test('the sites list says what each site is built with and which connectors apply: detected, or already connected; nothing else', function () use ($db) {
    foreach (['sites', 'site_profile', 'site_discourse', 'site_piwigo'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $mk = fn (string $n, ?string $built) => (function () use ($db, $n, $built) { $id = (int)$db->insert('sites', ['name' => $n, 'base_url' => "https://$n.example", 'secret_enc' => '', 'sync_enabled' => 0]); if ($built !== null) { $db->query("INSERT INTO sw_site_profile (site_id, field, found, state, found_at, updated_at) VALUES ($id, 'platform', :f, 'pending', NOW(), NOW())", ['f' => $built]); } return $id; })();
    $forum = $mk('forum', 'Discourse'); $gal = $mk('gallery', 'Piwigo'); $wp = $mk('blog', 'WordPress'); $none = $mk('plain', null); $old = $mk('old', 'Ghost');
    $db->query("INSERT INTO sw_site_piwigo (site_id, key_enc) VALUES ($old, 'x')");   // connected by hand before detection knew
    $r = call(SiteController::class, 'list', [], []); $by = array_column($r['json']['data']['sites'], null, 'id');
    eq([$by[$forum]['platform'], $by[$forum]['discourse'], $by[$forum]['piwigo']], ['Discourse', true, false]);
    eq([$by[$gal]['platform'], $by[$gal]['discourse'], $by[$gal]['piwigo']], ['Piwigo', false, true]);
    eq([$by[$wp]['discourse'], $by[$wp]['piwigo']], [false, false]); eq([$by[$none]['platform'], $by[$none]['discourse'], $by[$none]['piwigo']], [null, false, false]);
    eq([$by[$old]['platform'], $by[$old]['discourse'], $by[$old]['piwigo']], ['Ghost', false, true], 'an existing connection keeps its button');
    $db->query("INSERT INTO sw_site_discourse (site_id, api_user, key_enc) VALUES ($wp, 'a', 'x')"); $by = array_column(call(SiteController::class, 'list', [], [])['json']['data']['sites'], null, 'id'); eq($by[$wp]['discourse'], true);
});

test('Connect plugin: a site added without the plugin gets a secret (shown once, stored encrypted) and starts syncing; one that already has the plugin is refused; the key must exist', function () use ($db) {
    foreach (['sites'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'blog', 'base_url' => 'https://blog.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    $r = call(SiteController::class, 'enablePlugin', ['method' => 'POST'], ['id' => (string)$id]); eq($r['status'], 200); $secret = $r['json']['data']['secret']; ok(preg_match('/^[0-9a-f]{64}$/', $secret) === 1);
    $row = $db->fetchOne('SELECT secret_enc, sync_enabled, last_status FROM sw_sites WHERE id = :i', ['i' => $id]); eq([(int)$row['sync_enabled'], $row['last_status']], [1, 'never']); ok(!str_contains($row['secret_enc'], $secret) && Crypto::decrypt($row['secret_enc'], "site:$id") === $secret, 'encrypted, and it is the one shown');
    $again = call(SiteController::class, 'enablePlugin', ['method' => 'POST'], ['id' => (string)$id]); eq($again['status'], 409); ok(!str_contains(json_encode($again), $secret));
    eq(call(SiteController::class, 'enablePlugin', ['method' => 'POST'], ['id' => '99999'])['status'], 404);
    $id2 = (int)$db->insert('sites', ['name' => 'b2', 'base_url' => 'https://b2.example', 'secret_enc' => '', 'sync_enabled' => 0]); Config::set('app_key', '');
    eq(call(SiteController::class, 'enablePlugin', ['method' => 'POST'], ['id' => (string)$id2])['status'], 409, 'no key to encrypt with'); eq((int)$db->fetchOne('SELECT sync_enabled FROM sw_sites WHERE id = :i', ['i' => $id2])['sync_enabled'], 0);
});

test('overview: updates waiting are gathered from what each site reports (WordPress counts, Discourse, Piwigo); "reports and none waiting" is told apart from "reports nothing"', function () use ($db) {
    foreach (['sites', 'site_remote'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $mk = fn (string $n) => (int)$db->insert('sites', ['name' => $n, 'base_url' => "https://$n.example", 'secret_enc' => '', 'sync_enabled' => 0]);
    $wp = $mk('wp'); $wpOk = $mk('wpok'); $forum = $mk('forum'); $gal = $mk('gallery'); $silent = $mk('silent'); $broken = $mk('broken'); $both = $mk('both');
    $put = fn (int $id, string $kind, array $d, string $state = 'ok') => $db->query('INSERT INTO sw_site_remote (site_id, kind, state, data, items) VALUES (:s, :k, :st, :d, 1)', ['s' => $id, 'k' => $kind, 'st' => $state, 'd' => json_encode($d)]);
    $put($wp, 'versions', ['core_update' => true, 'plugin_updates' => 2, 'theme_updates' => 1]); $put($wpOk, 'versions', ['core_update' => false, 'plugin_updates' => 0, 'theme_updates' => 0]);
    $put($forum, 'discourse', ['behind' => 2, 'latest' => '3.5.0', 'themes_behind' => [['name' => 'a'], ['name' => 'b']]]); $put($gal, 'piwigo', ['need_update' => true, 'extensions_need_update' => true]);
    $put($broken, 'versions', ['plugin_updates' => 9], 'error'); $put($both, 'versions', ['plugin_updates' => 1]); $put($both, 'piwigo', ['need_update' => false, 'extensions_need_update' => null]);
    $u = OverviewController::updates();
    eq($u[$wp], ['WordPress', '2 plugins', '1 theme']); eq($u[$wpOk], [], 'reports, none waiting'); eq($u[$forum], ['Discourse 3.5.0', '2 theme/components']); eq($u[$gal], ['Piwigo', 'plugins/themes']);
    ok(!isset($u[$silent]) && !isset($u[$broken]), 'a site that reports nothing, or whose last read failed, is not "none"'); eq($u[$both], ['1 plugin'], 'unknown (null) is not an update');
    $by = array_column(call(OverviewController::class, 'sites')['json']['data']['sites'], null, 'id'); eq($by[$silent]['updates'], null); eq($by[$wpOk]['updates'], []); eq($by[$forum]['updates'], ['Discourse 3.5.0', '2 theme/components']);
});

test('overview: each site also carries its Google Analytics and Cloudflare weeks, and the numbers its connected forum and gallery last reported (null when not connected or the last read failed)', function () use ($db) {
    foreach (['sites', 'site_remote', 'ga_links', 'ga_daily', 'piwigo_photos'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $mk = fn (string $n) => (int)$db->insert('sites', ['name' => $n, 'base_url' => "https://$n.example", 'secret_enc' => '', 'sync_enabled' => 0]);
    $f = $mk('forum'); $g = $mk('gallery'); $none = $mk('none'); $bad = $mk('bad');
    $put = fn (int $id, string $kind, array $d, string $state = 'ok') => $db->query('INSERT INTO sw_site_remote (site_id, kind, state, data, items) VALUES (:s, :k, :st, :d, 1)', ['s' => $id, 'k' => $kind, 'st' => $state, 'd' => json_encode($d)]);
    $put($f, 'discourse', ['installed' => '3.4.0', 'behind' => 1, 'problems' => [['priority' => 'low', 'message' => 'x'], ['priority' => 'high', 'message' => 'y']], 'stats' => ['users_count' => 50, 'topics_count' => 9, 'topics_7_days' => 3, 'posts_7_days' => 8, 'active_users_30_days' => 5]]);
    $put($g, 'piwigo', ['version' => '15.0.0', 'need_update' => false, 'extensions_need_update' => true, 'counts' => ['photos' => 400, 'albums' => 12]]);
    $put($bad, 'discourse', ['installed' => '1.0'], 'error');
    $db->query("INSERT INTO sw_piwigo_photos (site_id, photo_id, name, file, has_comment, tag_count, issues, scanned_at) VALUES ($g, 1, 'IMG_1', 'IMG_1.jpg', 0, 0, 'title,description,tags', NOW()), ($g, 2, 'Sunrise', 's.jpg', 1, 2, '', NOW())");
    $end = gmdate('Y-m-d', time() - 86400);
    $db->query("INSERT INTO sw_ga_links (site_id, account_id, property_id, property_name, last_status, end_day) VALUES ($f, 1, 'properties/1', 'P', 'ok', '$end')");
    foreach (range(1, 7) as $i) { $db->query("INSERT INTO sw_ga_daily (site_id, day, sessions, users, views, engaged) VALUES ($f, '" . gmdate('Y-m-d', time() - $i * 86400) . "', 10, 1, 1, 1)"); }
    foreach (range(8, 14) as $i) { $db->query("INSERT INTO sw_ga_daily (site_id, day, sessions, users, views, engaged) VALUES ($f, '" . gmdate('Y-m-d', time() - $i * 86400) . "', 5, 1, 1, 1)"); }
    $by = array_column(call(OverviewController::class, 'sites')['json']['data']['sites'], null, 'id');
    eq([$by[$f]['sessions'], $by[$f]['sessions_prev']], [70, 35]); eq([$by[$none]['sessions'], $by[$none]['visits'], $by[$none]['forum'], $by[$none]['gallery']], [null, null, null, null]);
    eq($by[$f]['forum'], ['version' => '3.4.0', 'behind' => 1, 'problems' => 2, 'members' => 50, 'topics' => 9, 'new_topics' => 3, 'new_posts' => 8, 'active' => 5]);
    eq($by[$g]['gallery'], ['version' => '15.0.0', 'update' => true, 'photos' => 400, 'albums' => 12, 'scanned' => true, 'no_title' => 1, 'no_description' => 1, 'no_tags' => 1]);
    eq($by[$bad]['forum'], null, 'a failed read is not shown as a picture of the forum'); eq($by[$g]['forum'], null);
});
