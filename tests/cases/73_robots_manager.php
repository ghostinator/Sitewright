<?php
use Sitewright\Core\{Config, Crypto, Discourse, DiscourseSeo, JobFailedException, PiwigoPlugin, RobotsManager};

// The robots.txt manager: the choices become a file, the site's live file is read and compared, Discourse can be changed through its API.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin'];
$reset = function (string $platform = 'WordPress', string $base = 'https://shop.example') use ($db) {
    foreach (['sites', 'site_profile', 'site_robots', 'sitemaps', 'site_piwigo_plugin', 'site_discourse', 'discourse_changes', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => $base, 'secret_enc' => '']);
    if ($platform !== '') { $db->insert('site_profile', ['site_id' => $id, 'field' => 'platform', 'found' => $platform, 'value' => null, 'state' => 'done', 'updated_at' => gmdate('Y-m-d H:i:s')]); }
    return $id;
};

test('clean: paths, agents, sitemaps, delay and extra text are validated and capped; the defaults fill what is missing', function () {
    $o = RobotsManager::clean(['block_paths' => "/private/\nno-slash\n/a b\n/ok/*\n/private/", 'allow_paths' => ['/x'], 'ai' => 'block', 'block_agents' => 'AhrefsBot, bad agent!, *', 'crawl_delay' => 99, 'sitemaps' => "https://s.example/sitemap.xml\njavascript:x\nhttps://s.example/sitemap.xml", 'extra' => "Noindex: /x\x01\r\n", 'mode' => 'weird']);
    eq([$o['block_paths'], $o['allow_paths'], $o['ai'], $o['block_agents'], $o['crawl_delay'], $o['sitemaps'], $o['extra'], $o['mode']], [['/private/', '/ok/*'], ['/x'], 'block', ['AhrefsBot', 'bad'], 30, ['https://s.example/sitemap.xml'], 'Noindex: /x', 'full']);
    $d = RobotsManager::clean([]); eq([$d['ai'], count($d['ai_agents']) > 10, $d['platform_rules'], $d['crawl_delay']], ['allow', true, true, 0]);
});
test('build: WordPress rules with the admin-ajax exception, own paths, AI crawlers turned away only when chosen, a crawl delay, extra lines and the sitemaps last', function () {
    $o = RobotsManager::clean(['block_paths' => ['/*?lang=*'], 'ai' => 'block', 'ai_agents' => ['GPTBot', 'CCBot'], 'block_agents' => ['AhrefsBot'], 'crawl_delay' => 5, 'extra' => 'Host: x']);
    $t = RobotsManager::build($o, 'wordpress', ['https://shop.example/wp-sitemap.xml']);
    ok(str_starts_with($t, "# robots.txt, managed with Sitewright\nUser-agent: *\nAllow: /wp-admin/admin-ajax.php\nDisallow: /wp-admin/\n")); ok(str_contains($t, "Disallow: /*?lang=*\nCrawl-delay: 5\n")); ok(str_contains($t, "User-agent: GPTBot\nDisallow: /\n") && str_contains($t, "User-agent: CCBot\nDisallow: /\n") && str_contains($t, "User-agent: AhrefsBot\nDisallow: /\n")); ok(str_ends_with($t, "Host: x\n\nSitemap: https://shop.example/wp-sitemap.xml\n"));
    $allow = RobotsManager::build(RobotsManager::clean(['platform_rules' => false]), 'wordpress', []); eq($allow, "# robots.txt, managed with Sitewright\nUser-agent: *\nDisallow:\n", 'nothing blocked: an explicit "everything is allowed"'); ok(!str_contains($allow, 'GPTBot'));
    ok(str_contains(RobotsManager::build(RobotsManager::clean([]), 'piwigo', []), 'Disallow: /admin.php'));
});
test('block mode keeps the rest of the live file: the Sitewright block is added once and replaced, never duplicated', function () {
    $o = RobotsManager::clean(['mode' => 'block', 'platform_rules' => false, 'block_paths' => ['/tag/*']]); $b = RobotsManager::build($o, 'discourse', ['https://f.example/sitemap.xml']);
    ok(str_starts_with($b, "# >>> Sitewright (managed block)\n") && str_ends_with($b, "# <<< Sitewright\n")); $live = "User-agent: *\nDisallow: /admin/\n";
    $m = RobotsManager::merge($live, $b); ok(str_starts_with($m, $live) && substr_count($m, '>>> Sitewright') === 1 && str_contains($m, 'Disallow: /tag/*'));
    $b2 = RobotsManager::build(RobotsManager::clean(['mode' => 'block', 'platform_rules' => false, 'block_paths' => ['/other/*']]), 'discourse', []); $m2 = RobotsManager::merge($m, $b2); eq(substr_count($m2, '>>> Sitewright'), 1); ok(str_contains($m2, '/other/*') && !str_contains($m2, '/tag/*') && str_starts_with($m2, $live));
    eq(RobotsManager::normalize("User-agent:  *  # all\r\n\r\nDisallow: /a/\n"), "User-agent: *\nDisallow: /a/");
});
test('view: the platform is known, sitemaps named from what Sitewright knows, the live file read and kept, and "in sync" says whether it already matches; a read that fails is kept as a status', function () use ($db, $reset) {
    $id = $reset(); $db->insert('site_profile', ['site_id' => $id, 'field' => 'sitemap_url', 'found' => 'https://shop.example/sitemap_index.xml', 'value' => null, 'state' => 'pending', 'updated_at' => gmdate('Y-m-d H:i:s')]); $o = RobotsManager::saveOptions($id, ['block_paths' => ['/private/']]); eq($o['block_paths'], ['/private/']);
    fakeWeb(['https://shop.example/robots.txt' => [200, ['Content-Type' => 'text/plain'], "User-agent: *\r\nDisallow: /nope/\r\n"]]); $l = RobotsManager::readLive($id); eq([$l['status'], $l['text']], [200, "User-agent: *\nDisallow: /nope/\n"]);
    $v = RobotsManager::view($id); eq([$v['platform'], $v['sitemaps'], $v['in_sync'], $v['live']], ['wordpress', ['https://shop.example/sitemap_index.xml'], false, "User-agent: *\nDisallow: /nope/\n"]); ok(str_contains($v['result'], 'Disallow: /private/'));
    fakeWeb(['https://shop.example/robots.txt' => [200, ['Content-Type' => 'text/plain'], $v['generated']]]); RobotsManager::readLive($id); eq(RobotsManager::view($id)['in_sync'], true, 'the live file matches what Sitewright would write');
    fakeWeb(['https://shop.example/robots.txt' => [404, [], 'no']]); $l = RobotsManager::readLive($id); eq([$l['status'], $l['text']], [404, null]); eq(RobotsManager::view($id)['in_sync'], false);
    $pid = $reset('Piwigo', 'https://art.example'); eq(RobotsManager::view($pid)['platform'], 'piwigo'); $uid = $reset(''); $db->insert('site_piwigo_plugin', ['site_id' => $uid, 'secret_enc' => 'x']); eq(RobotsManager::view($uid)['platform'], 'piwigo');
});
test('a Discourse forum: its own file is kept and a block added by default; applying changes the forum through its API (logged, undoable), using the forum\'s text as the base; other sites cannot be applied to yet', function () use ($db, $reset, $ed) {
    $id = $reset('', 'https://forum.example'); Discourse::connect($id, 'system', 'abcdefghijklmnopqrstuvwxyz012345'); $robots = ['text' => "User-agent: *\nDisallow: /admin/\n", 'overridden' => false];
    $web = function () use (&$robots) { fakeWeb(['https://forum.example/admin/customize/robots.json' => function ($r) use (&$robots) { if ($r['method'] === 'PUT') { parse_str($r['body'], $f); $robots = ['text' => $f['robots_txt'], 'overridden' => true]; } if ($r['method'] === 'DELETE') { $robots = ['text' => "User-agent: *\nDisallow: /admin/\n", 'overridden' => false]; }
        return [200, ['Content-Type' => 'application/json'], json_encode(['robots_txt' => $robots['text'], 'overridden' => $robots['overridden']])]; }, 'https://forum.example/robots.txt' => function () use (&$robots) { return [200, ['Content-Type' => 'text/plain'], $robots['text']]; }]); }; $web();
    $v = RobotsManager::view($id); eq([$v['platform'], $v['options']['mode'], $v['options']['platform_rules'], $v['can_apply']], ['discourse', 'block', false, ['discourse']]); RobotsManager::saveOptions($id, ['mode' => 'block', 'platform_rules' => false, 'block_paths' => ['/tag/*']]);
    $r = RobotsManager::apply($id, 'discourse', false, $ed); ok(str_contains($r['message'], 'robots.txt saved')); ok(str_starts_with($robots['text'], "User-agent: *\nDisallow: /admin/\n") && str_contains($robots['text'], 'Disallow: /tag/*') && substr_count($robots['text'], '>>> Sitewright') === 1);
    RobotsManager::apply($id, 'discourse', false, $ed); eq(substr_count($robots['text'], '>>> Sitewright'), 1, 'applying again does not stack blocks'); eq(RobotsManager::view($id)['in_sync'], true);
    $c = (int)$db->fetchOne("SELECT id FROM sw_discourse_changes WHERE kind = 'robots' ORDER BY id DESC LIMIT 1")['id']; ok($c > 0);
    RobotsManager::saveOptions($id, ['mode' => 'block', 'platform_rules' => false, 'block_paths' => ['/']]); try { RobotsManager::apply($id, 'discourse', false, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'whole forum')); }
    $wp = $reset(); throws(JobFailedException::class, fn () => RobotsManager::apply($wp, 'discourse', false, $ed)); eq(RobotsManager::view($wp)['can_apply'], []);
    $routes = require __DIR__ . '/../../config/routes.php'; $m = array_values(array_filter($routes, fn ($x) => preg_match('#/api/sites/\{id\}/robots#', $x[1]))); eq(count($m), 5); foreach ($m as $x) { eq($x[3]['role'], 'admin'); }
});
test('a WordPress or Piwigo site: Apply goes through the plugin only when it is new enough and its owner ticked the box (else the sentence says what to do); a real file blocks WordPress; it is logged and can be removed', function () use ($db, $reset, $ed) {
    $text = null; $phys = false; $json = fn (array $d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
    $web = function (string $url) use (&$text, &$phys, $json, $db) { fakeWeb([$url => function ($r) use (&$text, &$phys, $json) { if ($r['method'] === 'POST') { $b = json_decode($r['body'], true); $text = $b['text']; } return $json(['managed' => $text !== null, 'text' => $text, 'physical_file' => $phys]); }, 'https://shop.example/robots.txt' => function () use (&$text) { return [$text === null ? 404 : 200, ['Content-Type' => 'text/plain'], (string)$text]; }, 'https://art.example/robots.txt' => function () use (&$text) { return [$text === null ? 404 : 200, ['Content-Type' => 'text/plain'], (string)$text]; }]); };
    $wp = function (string $v, array $f) use ($db, $reset) { $id = $reset(); $db->query('UPDATE sw_sites SET sync_enabled = 1, secret_enc = :s, plugin_version = :v, features = :f WHERE id = :i', ['s' => Crypto::encrypt(str_repeat('ab', 32), 'site:' . $id), 'v' => $v, 'f' => json_encode($f), 'i' => $id]); return $id; };
    $id = $wp('1.5.0', ['robots' => true]); $v = RobotsManager::view($id); eq($v['can_apply'], []); ok(str_contains($v['apply_hint'], '1.6.0'));
    $id = $wp('1.6.0', ['robots' => false]); $v = RobotsManager::view($id); eq($v['can_apply'], []); ok(str_contains($v['apply_hint'], 'Control robots.txt')); throws(JobFailedException::class, fn () => RobotsManager::apply($id, 'wordpress', false, $ed));
    $id = $wp('1.6.0', ['robots' => true]); $web('https://shop.example/?rest_route=/sitewright/v1/robots'); $v = RobotsManager::view($id); eq([$v['can_apply'], $v['applied']], [['wordpress'], null]);
    RobotsManager::saveOptions($id, ['block_paths' => ['/private/']]); $phys = true;
    try { RobotsManager::apply($id, 'wordpress', false, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'real robots.txt file')); } eq($text, null, 'nothing was sent while a real file sits there');
    $phys = false; $r = RobotsManager::apply($id, 'wordpress', false, $ed); ok(str_contains((string)$text, 'Disallow: /private/') && str_starts_with((string)$text, '# robots.txt, managed with Sitewright'));
    $v = RobotsManager::view($id); eq([$v['applied']['method'], $v['in_sync']], ['wordpress', true]); ok((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_audit_log WHERE action = 'robots_apply'")['n'] === 1);
    RobotsManager::saveOptions($id, ['block_paths' => ['/']]); try { RobotsManager::apply($id, 'wordpress', false, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'whole site')); }
    RobotsManager::revert($id, $ed); eq($text, null); eq(RobotsManager::view($id)['applied'], null); throws(JobFailedException::class, fn () => RobotsManager::revert($id, $ed));
    // Piwigo: the plugin's own pairing, its own table
    $pid = $reset('Piwigo', 'https://art.example'); PiwigoPlugin::pair($pid, str_repeat('0123456789abcdef', 4)); $set = fn (string $v, array $f) => $db->query('UPDATE sw_site_piwigo_plugin SET plugin_version = :v, features = :f', ['v' => $v, 'f' => json_encode($f)]);
    $set('1.3.0', ['robots' => true]); ok(str_contains(RobotsManager::view($pid)['apply_hint'], '1.4.0')); $set('1.4.0', ['robots' => false]); $v = RobotsManager::view($pid); eq($v['can_apply'], []); ok(str_contains($v['apply_hint'], '"robots"'));
    $set('1.4.0', ['robots' => true]); $web('https://art.example/plugins/sitewright/api.php?route=' . rawurlencode('/sitewright/v1/robots')); eq(RobotsManager::view($pid)['can_apply'], ['piwigo']);
    RobotsManager::apply($pid, 'piwigo', false, $ed); ok(str_contains((string)$text, 'Disallow: /admin.php')); eq(RobotsManager::view($pid)['applied']['method'], 'piwigo'); RobotsManager::revert($pid, $ed); eq($text, null);
    fakeWeb(['https://art.example/plugins/sitewright/api.php?route=' . rawurlencode('/sitewright/v1/robots') => $json(['code' => 'sitewright_consent', 'message' => 'off'], 403)]); try { RobotsManager::apply($pid, 'piwigo', false, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), '"robots"')); }
    fakeWeb(['https://art.example/plugins/sitewright/api.php?route=' . rawurlencode('/sitewright/v1/robots') => $json(['code' => 'sitewright_robots_failed', 'message' => 'not writable'], 409)]); try { RobotsManager::apply($pid, 'piwigo', false, $ed); ok(false); } catch (JobFailedException $e) { eq($e->getMessage(), 'not writable'); }
});
test('sitemap advice: a page is not a sitemap (remove, with why), the platform sitemap is suggested, and the old pages table is no longer named', function () use ($reset, $db) {
    $id = $reset(); $db->insert('sitemaps', ['project_id' => $id, 'type' => 'general', 'url' => 'https://shop.example/about']);
    eq(RobotsManager::sitemapsFor($id, 'WordPress', RobotsManager::options($id)), ['https://shop.example/wp-sitemap.xml']);
    $a = RobotsManager::advice($id, 'wordpress', [], "User-agent: *\nSitemap: https://shop.example/\nSitemap: https://other.example/sitemap.xml\n");
    eq(array_map(fn ($x) => $x['action'] . ' ' . $x['url'], $a), ['remove https://shop.example/', 'check https://other.example/sitemap.xml', 'add https://shop.example/wp-sitemap.xml']);
    ok(str_contains($a[0]['why'], 'not a sitemap'));
    eq(RobotsManager::advice($id, 'wordpress', ['https://shop.example/wp-sitemap.xml'], null), []);
});
test('Cloudflare: its block above the file is recognised, does not break "in sync", and its bot settings (read only) become notes', function () use ($db, $reset) {
    $cfb = "# BEGIN Cloudflare Managed content\nUser-agent: GPTBot\nDisallow: /\n# END Cloudflare Managed Content\n\n";
    ok(RobotsManager::cloudflareInText($cfb)); ok(RobotsManager::cloudflareInText("User-agent: *\nContent-Signal: ai-train=no\n")); ok(!RobotsManager::cloudflareInText("User-agent: *\nDisallow: /x\n"));
    $id = $reset(); Config::set('cloudflare.write_token', '');
    $v = RobotsManager::view($id); $final = $v['result'];
    fakeWeb(['https://shop.example/robots.txt' => [200, ['Content-Type' => 'text/plain'], $cfb . $final]]); RobotsManager::readLive($id);
    $v = RobotsManager::view($id); eq($v['in_sync'], true, 'the file behind Cloudflare\'s block still matches'); ok(count($v['cloudflare']['notes']) === 1 && str_contains($v['cloudflare']['notes'][0]['text'], 'above this file') && $v['cloudflare']['notes'][0]['fix'] === null);
    $API = 'https://api.cloudflare.com/client/v4'; $Z = str_repeat('b', 32); Config::set('cloudflare.write_token', 'cf_' . str_repeat('x', 40));
    $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
    fakeWeb(['https://shop.example/robots.txt' => [200, [], $final], "$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones/$Z/bot_management" => $ok(['is_robots_txt_managed' => true, 'ai_bots_protection' => 'block'])]); RobotsManager::readLive($id);
    $c = RobotsManager::view($id)['cloudflare']; eq([$c['managed'], $c['ai_bots'], count($c['notes'])], [true, 'block', 2]); eq([$c['notes'][0]['fix'], $c['notes'][1]['fix']], ['cf_managed_robots', 'cf_ai_bots']); ok(str_contains($c['notes'][1]['text'], 'even though your choice here is to let AI crawlers'));
    fakeWeb(['https://shop.example/robots.txt' => [200, [], $final], "$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones/$Z/bot_management" => [403, [], '{}']]);
    $c = RobotsManager::view($id)['cloudflare']; ok($c['error'] !== null && $c['notes'] === []); Config::set('cloudflare.write_token', '');
});
test('after robots.txt changes on the site, Cloudflare is asked to forget its cached copy; a refusal is told, never fatal; no token means nothing', function () use ($db, $reset) {
    $id = $reset(); $m = new ReflectionMethod(RobotsManager::class, 'purge'); $m->setAccessible(true); $API = 'https://api.cloudflare.com/client/v4'; $Z = str_repeat('d', 32); $sent = null;
    eq($m->invoke(null, $id), '', 'no token');
    Config::set('cloudflare.write_token', 'cf_' . str_repeat('z', 40)); $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
    fakeWeb(["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones/$Z/purge_cache" => function ($r) use (&$sent, $ok) { $sent = json_decode((string)$r['body'], true); return $ok(['id' => $Z ?? 'x']); }]);
    ok(str_contains($m->invoke(null, $id), 'was cleared')); eq($sent, ['files' => ['https://shop.example/robots.txt']]);
    fakeWeb(["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones/$Z/purge_cache" => [403, [], '{}']]); ok(str_contains($m->invoke(null, $id), 'could not be cleared'));
    Config::set('cloudflare.write_token', '');
});
