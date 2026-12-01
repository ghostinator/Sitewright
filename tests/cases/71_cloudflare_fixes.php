<?php
use Sitewright\Core\{CloudflareFixes, Config, Crypto, ResponseException};

// Changes at Cloudflare for a site: shown first, applied one at a time, logged with the old value, undoable. Cloudflare is faked with state (settings and rulesets).
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$Z = str_repeat('a', 32); $API = 'https://api.cloudflare.com/client/v4'; $TOKEN = 'cf_' . str_repeat('x', 40); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin'];
$st = [];   // the fake Cloudflare: settings, phases => ['id' => ..., 'rules' => [...]]
$reset = function (string $platform = 'WordPress', string $base = 'https://shop.example') use ($db, $TOKEN, &$st) {
    foreach (['sites', 'site_profile', 'site_piwigo_plugin', 'cloudflare_changes', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); } Config::set('cloudflare', ['write_token' => '', 'skip_ips' => '', 'hsts_months' => 6, 'hsts_subdomains' => false, 'min_tls' => '1.2', 'shield_extra_paths' => []]);
    Config::set('cloudflare.write_token', $TOKEN);
    $id = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => $base, 'secret_enc' => '', 'sync_enabled' => 0]);
    if ($platform !== '') { $db->insert('site_profile', ['site_id' => $id, 'field' => 'platform', 'found' => $platform, 'value' => null, 'state' => 'done', 'updated_at' => gmdate('Y-m-d H:i:s')]); }
    $st = ['settings' => ['security_header' => ['strict_transport_security' => ['enabled' => false, 'max_age' => 0, 'include_subdomains' => false, 'preload' => false, 'nosniff' => false]], 'always_use_https' => 'off', 'min_tls_version' => '1.0', 'early_hints' => 'off', 'brotli' => 'on', 'http3' => 'on'],
        'phases' => [], 'n' => 0, 'calls' => [], 'deny' => false];
    return $id;
};
$web = function () use ($API, $Z, &$st) {
    $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
    $pages = ["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']])];
    foreach (['security_header', 'always_use_https', 'min_tls_version', 'early_hints', 'brotli', 'http3'] as $sid) {
        $pages["$API/zones/$Z/settings/$sid"] = function ($r) use (&$st, $sid, $ok) {
            $st['calls'][] = $r['method'] . ' ' . $sid; if ($st['deny']) { return [403, [], '{"success":false}']; }
            if ($r['method'] === 'PATCH') { $st['settings'][$sid] = json_decode($r['body'], true)['value']; }
            return $ok(['id' => $sid, 'value' => $st['settings'][$sid]]);
        };
    }
    foreach (['http_request_firewall_custom', 'http_request_cache_settings'] as $ph) {
        $pages["$API/zones/$Z/rulesets/phases/$ph/entrypoint"] = function ($r) use (&$st, $ph, $ok) {
            $st['calls'][] = $r['method'] . ' ' . $ph; if ($st['deny']) { return [403, [], '{"success":false}']; }
            if ($r['method'] === 'PUT') { $st['phases'][$ph] = ['id' => md5($ph), 'rules' => []]; foreach (json_decode($r['body'], true)['rules'] as $x) { $x['id'] = md5('r' . ++$st['n']); $st['phases'][$ph]['rules'][] = $x; } return $ok($st['phases'][$ph]); }
            return isset($st['phases'][$ph]) ? $ok($st['phases'][$ph]) : [404, [], '{"success":false,"errors":[{"message":"could not find entrypoint"}]}'];
        };
        $pages["$API/zones/$Z/rulesets/" . md5($ph) . '/rules'] = function ($r) use (&$st, $ph, $ok) { $x = json_decode($r['body'], true); $x['id'] = md5('r' . ++$st['n']); $pos = $x['position']['index'] ?? null; unset($x['position']); if ($pos === 1) { array_unshift($st['phases'][$ph]['rules'], $x); } else { $st['phases'][$ph]['rules'][] = $x; } $st['calls'][] = 'POST rule ' . $ph; return $ok($st['phases'][$ph]); };
        for ($i = 1; $i <= 12; $i++) { $rid = md5('r' . $i); $pages["$API/zones/$Z/rulesets/" . md5($ph) . "/rules/$rid"] = function ($r) use (&$st, $ph, $rid, $ok) { $st['phases'][$ph]['rules'] = array_values(array_filter($st['phases'][$ph]['rules'], fn ($x) => $x['id'] !== $rid)); $st['calls'][] = 'DELETE rule'; return $ok(['id' => $rid]); }; }
    }
    fakeWeb($pages);
};
$fix = fn (array $p, string $id) => array_values(array_filter($p['fixes'], fn ($f) => $f['id'] === $id))[0] ?? null;
$skip = ['id' => md5('skip'), 'action' => 'skip', 'enabled' => true, 'description' => 'SkipSec for HQ', 'expression' => '(ip.src eq 192.0.2.1)'];

test('panel: without the token it says so and touches nothing; with it, the zone is found and each fix says todo, done or covered with the exact change', function () use ($db, $reset, $web, $fix, &$st) {
    $id = $reset(); Config::set('cloudflare.skip_ips', ''); Config::set('cloudflare.write_token', ''); $p = CloudflareFixes::panel($id); eq($p['configured'], false); ok($p['error'] !== null && $p['fixes'] === []);
    Config::set('cloudflare.write_token', 'cf_' . str_repeat('x', 40)); $web(); $p = CloudflareFixes::panel($id);
    eq([$p['zone']['name'], $p['platform']], ['shop.example', 'wordpress']); eq(array_column($p['fixes'], 'id'), ['skip_ips', 'shield', 'cache', 'hsts', 'dmarc_enable', 'dmarc_custom', 'dmarc_auth', 'spf_null', 'always_https', 'min_tls', 'early_hints', 'brotli', 'http3', 'cf_managed_robots', 'cf_ai_bots']);
    eq([$fix($p, 'shield')['status'], $fix($p, 'hsts')['status'], $fix($p, 'min_tls')['status'], $fix($p, 'brotli')['status']], ['todo', 'todo', 'todo', 'done']);
    eq($fix($p, 'min_tls')['change'], ['setting' => 'min_tls_version', 'from' => '1.0', 'to' => '1.2']); ok(str_contains($fix($p, 'shield')['change']['rules'][0]['expression'], '/wp-login.php'));
    ok(!array_filter($st['calls'], fn ($c) => str_starts_with($c, 'PATCH') || str_starts_with($c, 'POST') || str_starts_with($c, 'PUT') || str_starts_with($c, 'DELETE')), 'viewing changes nothing');
});
test('apply a setting: the old value is kept and logged, a second press is refused, undo puts the old value back, and undo refuses if the setting changed since', function () use ($db, $reset, $web, $fix, $ed, &$st) {
    $id = $reset(); $web(); $r = CloudflareFixes::apply($id, 'min_tls', false, $ed); ok(str_contains($r['message'], 'done')); eq($st['settings']['min_tls_version'], '1.2');
    $c = $db->fetchOne('SELECT * FROM sw_cloudflare_changes'); eq([$c['fix'], $c['target'], json_decode($c['before_json'], true), $c['username']], ['min_tls', 'min_tls_version', '1.0', 'adm']);
    ok(str_contains((string)$db->fetchOne("SELECT detail FROM sw_audit_log WHERE action = 'cloudflare_change'")['detail'], 'was'), 'logged with the previous value');
    throws(ResponseException::class, fn () => CloudflareFixes::apply($id, 'min_tls', false, $ed)); eq($fix(CloudflareFixes::panel($id), 'min_tls')['status'], 'done');
    CloudflareFixes::undo($id, (int)$c['id'], $ed); eq($st['settings']['min_tls_version'], '1.0'); throws(ResponseException::class, fn () => CloudflareFixes::undo($id, (int)$c['id'], $ed));
    CloudflareFixes::apply($id, 'min_tls', false, $ed); $c2 = $db->fetchOne('SELECT id FROM sw_cloudflare_changes ORDER BY id DESC LIMIT 1'); $st['settings']['min_tls_version'] = '1.3';   // changed by hand at Cloudflare
    throws(ResponseException::class, fn () => CloudflareFixes::undo($id, (int)$c2['id'], $ed)); eq($st['settings']['min_tls_version'], '1.3', 'a setting changed since is left alone');
});
test('HSTS needs a confirmation and an https site; nothing is sent without it', function () use ($db, $reset, $web, $ed, &$st) {
    $id = $reset(); $web(); try { CloudflareFixes::apply($id, 'hsts', false, $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'hard to undo')); }
    eq($st['settings']['security_header']['strict_transport_security']['enabled'], false);
    CloudflareFixes::apply($id, 'hsts', true, $ed); eq($st['settings']['security_header']['strict_transport_security'], ['enabled' => true, 'max_age' => 15552000, 'include_subdomains' => false, 'preload' => false, 'nosniff' => true]);
    $id = $reset('WordPress', 'http://shop.example'); $web(); try { CloudflareFixes::apply($id, 'hsts', true, $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'not served over https')); }
});
test('the login shield is appended AFTER the zone\'s existing rules (a skip stays first), is a challenge, and undo removes only that rule; a zone already protected by another rule is "covered"', function () use ($db, $reset, $web, $fix, $ed, $skip, &$st) {
    $id = $reset(); $st['phases']['http_request_firewall_custom'] = ['id' => md5('http_request_firewall_custom'), 'rules' => [$skip]]; $web();
    CloudflareFixes::apply($id, 'shield', false, $ed); $rules = $st['phases']['http_request_firewall_custom']['rules'];
    eq([$rules[0]['action'], $rules[1]['action'], $rules[1]['description']], ['skip', 'managed_challenge', 'Sitewright: login and admin shield']); ok(str_contains($rules[1]['expression'], 'admin-ajax.php'), 'the ajax path is carved out');
    $c = $db->fetchOne('SELECT id FROM sw_cloudflare_changes'); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq(array_column($st['phases']['http_request_firewall_custom']['rules'], 'action'), ['skip'], 'only our rule went');
    $id = $reset(); $st['phases']['http_request_firewall_custom'] = ['id' => md5('http_request_firewall_custom'), 'rules' => [$skip, ['id' => md5('own'), 'action' => 'managed_challenge', 'enabled' => true, 'description' => 'The WordPress Login & Admin Shield', 'expression' => '(http.request.uri.path contains "/wp-login.php") or (http.request.uri.path contains "/wp-admin/")']]]; $web();
    $f = $fix(CloudflareFixes::panel($id), 'shield'); eq($f['status'], 'covered'); ok(str_contains($f['note'], 'The WordPress Login & Admin Shield')); throws(ResponseException::class, fn () => CloudflareFixes::apply($id, 'shield', false, $ed));
    $st['phases']['http_request_firewall_custom']['rules'][1]['enabled'] = false; eq($fix(CloudflareFixes::panel($id), 'shield')['status'], 'todo', 'a disabled rule protects nothing');
});
test('a zone with no ruleset yet gets one created with the rule; the cache fix adds two rules (cache, then bypass), only on WordPress and only when the zone has no cache rule', function () use ($db, $reset, $web, $fix, $ed, &$st) {
    $id = $reset(); $web(); CloudflareFixes::apply($id, 'shield', false, $ed); eq(count($st['phases']['http_request_firewall_custom']['rules']), 1);
    CloudflareFixes::apply($id, 'cache', false, $ed); $r = $st['phases']['http_request_cache_settings']['rules']; eq([count($r), $r[0]['action_parameters']['cache'], $r[1]['action_parameters']['cache']], [2, true, false]); ok(str_contains($r[1]['expression'], 'wordpress_logged_in_') && str_contains($r[0]['expression'], '"GET" "HEAD"'));
    $c = $db->fetchOne("SELECT id FROM sw_cloudflare_changes WHERE fix = 'cache'"); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq($st['phases']['http_request_cache_settings']['rules'], []);
    $st['phases']['http_request_cache_settings']['rules'] = [['id' => md5('c'), 'action' => 'set_cache_settings', 'enabled' => true, 'description' => 'Cache everything', 'expression' => 'true', 'action_parameters' => ['cache' => true]]]; eq($fix(CloudflareFixes::panel($id), 'cache')['status'], 'covered');
    $pid = $reset('Piwigo', 'https://shop.example'); $web(); $p = CloudflareFixes::panel($pid); eq($p['platform'], 'piwigo'); ok($fix($p, 'cache') === null, 'cache is WordPress only'); ok(str_contains($fix($p, 'shield')['change']['rules'][0]['expression'], '/admin.php'));
    $pid = $reset(''); $db->insert('site_piwigo_plugin', ['site_id' => $pid, 'secret_enc' => 'x']); $web(); eq(CloudflareFixes::panel($pid)['platform'], 'piwigo', 'a gallery paired with the plugin is Piwigo even before the profile is read');
    $pid = $reset('Joomla'); $web(); ok($fix(CloudflareFixes::panel($pid), 'shield') === null, 'no shield template for a platform Sitewright does not know');
});
test('Cloudflare refusing the token is a sentence, nothing is recorded, and the token never appears in it', function () use ($db, $reset, $web, $ed, $TOKEN, &$st) {
    $id = $reset(); $web(); $st['deny'] = true; try { CloudflareFixes::apply($id, 'min_tls', false, $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'did not allow') && !str_contains($e->body, $TOKEN)); }
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_cloudflare_changes')['n'], 0); $p = CloudflareFixes::panel($id); ok(str_contains((string)$p['error'], 'did not allow'));
});
test('the Cloudflare routes are for administrators only, the sites list says whether the token is set, and deleting a site removes its change history', function () use ($db, $reset, $web) {
    $routes = require __DIR__ . '/../../config/routes.php'; $mine = array_values(array_filter($routes, fn ($r) => str_contains($r[1], '/cloudflare')));
    eq(count($mine), 13); foreach ($mine as $r) { eq($r[3]['role'], 'admin'); }
    $id = $reset(); $d = resp(fn () => (new Sitewright\Core\SiteController())->list([])); eq($d['json']['data']['cloudflare_ready'], true);
    $db->insert('cloudflare_changes', ['site_id' => $id, 'zone_id' => str_repeat('a', 32), 'zone_name' => 'z', 'fix' => 'brotli', 'kind' => 'setting', 'target' => 'brotli']);
    resp(fn () => (new Sitewright\Core\SiteController())->delete(['id' => (string)$id])); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_cloudflare_changes')['n'], 0);
});
test('deleting a site also deletes its saved Cloudflare copy', function () use ($db, $reset) {
    $id = $reset(); $db->insert('cloudflare_snapshot', ['site_id' => $id, 'area' => 'zone', 'data' => '{}', 'fetched_at' => gmdate('Y-m-d H:i:s')]);
    resp(fn () => (new Sitewright\Core\SiteController())->delete(['id' => (string)$id])); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_cloudflare_snapshot')['n'], 0);
});

test('own addresses skip security: nothing without addresses; bad and wide ones are refused; the rule goes FIRST with the same skips the owner uses; a changed list replaces only our rule; a zone whose own skip rule already has them is covered', function () use ($db, $reset, $web, $fix, $ed, $skip, &$st) {
    [$ok, $bad] = CloudflareFixes::parseIps("203.0.113.5, 198.51.100.0/24\n2001:DB8::1  0.0.0.0/0 10.0.0.0/8 203.0.113.5 999.1.1.1 2001:db8::/16 1.2.3.4/abc"); eq($ok, ['203.0.113.5', '198.51.100.0/24', '2001:db8::1']); eq($bad, ['0.0.0.0/0', '10.0.0.0/8', '999.1.1.1', '2001:db8::/16', '1.2.3.4/abc']);
    eq(count(CloudflareFixes::parseIps(implode(' ', array_map(fn ($i) => "203.0.113.$i", range(1, 40))))[0]), 20, 'at most 20');
    $id = $reset(); Config::set('cloudflare.skip_ips', ''); $web(); $f = $fix(CloudflareFixes::panel($id), 'skip_ips'); eq($f['status'], 'setup'); throws(ResponseException::class, fn () => CloudflareFixes::apply($id, 'skip_ips', false, $ed));
    Config::set('cloudflare.skip_ips', '203.0.113.5 198.51.100.7'); $st['phases']['http_request_firewall_custom'] = ['id' => md5('http_request_firewall_custom'), 'rules' => [['id' => md5('c1'), 'action' => 'managed_challenge', 'enabled' => true, 'description' => 'Login', 'expression' => '(http.request.uri.path contains "/wp-login.php")']]]; $web();
    eq($fix(CloudflareFixes::panel($id), 'skip_ips')['status'], 'todo'); CloudflareFixes::apply($id, 'skip_ips', false, $ed); $r = $st['phases']['http_request_firewall_custom']['rules'];
    eq([$r[0]['action'], $r[0]['expression'], $r[0]['action_parameters']['ruleset'], $r[1]['action']], ['skip', '(ip.src in {203.0.113.5 198.51.100.7})', 'current', 'managed_challenge'], 'first, before the challenge'); ok(in_array('waf', $r[0]['action_parameters']['products'], true) && in_array('http_ratelimit', $r[0]['action_parameters']['phases'], true));
    eq($fix(CloudflareFixes::panel($id), 'skip_ips')['status'], 'done');
    Config::set('cloudflare.skip_ips', '203.0.113.5 198.51.100.7 192.0.2.9'); $f = $fix(CloudflareFixes::panel($id), 'skip_ips'); eq($f['status'], 'todo'); ok(str_contains($f['note'], 'changed'));
    CloudflareFixes::apply($id, 'skip_ips', false, $ed); $r = $st['phases']['http_request_firewall_custom']['rules']; eq(count($r), 2, 'the old rule of ours is gone, nothing else touched'); ok(str_contains($r[0]['expression'], '192.0.2.9') && $r[1]['description'] === 'Login');
    eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_cloudflare_changes WHERE fix = 'skip_ips' AND undone_at IS NULL")['n'], 1);
    $c = $db->fetchOne("SELECT id FROM sw_cloudflare_changes WHERE fix = 'skip_ips' AND undone_at IS NULL"); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq(array_column($st['phases']['http_request_firewall_custom']['rules'], 'description'), ['Login']);
    $id = $reset(); Config::set('cloudflare.skip_ips', '203.0.113.10 203.0.113.11'); $st['phases']['http_request_firewall_custom'] = ['id' => md5('http_request_firewall_custom'), 'rules' => [['id' => md5('s'), 'action' => 'skip', 'enabled' => true, 'description' => 'SkipSec for HQ', 'expression' => '(ip.src eq 203.0.113.10) or (ip.src eq 203.0.113.11) or (ip.src eq 203.0.113.12)']]]; $web();
    $f = $fix(CloudflareFixes::panel($id), 'skip_ips'); eq($f['status'], 'covered'); ok(str_contains($f['note'], 'SkipSec for HQ')); Config::set('cloudflare.skip_ips', '');
});

test('apply to every site: only the own-addresses rule; each site on its own, a refusal does not stop the others, a second site in the same zone is "covered"', function () use ($db, $reset, $web, $ed, &$st) {
    $id = $reset(); $db->insert('sites', ['name' => 'Second', 'base_url' => 'https://www.shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); $db->insert('sites', ['name' => 'Elsewhere', 'base_url' => 'https://nowhere.test', 'secret_enc' => '', 'sync_enabled' => 0]);
    Config::set('cloudflare.skip_ips', '203.0.113.5'); $web(); throws(ResponseException::class, fn () => CloudflareFixes::applyAll('hsts', $ed));
    $r = CloudflareFixes::applyAll('skip_ips', $ed); eq(array_column($r, 'ok'), [true, false, false]); ok(str_contains($r[1]['message'], 'already skip security')); ok($r[2]['message'] !== '');
    eq(count($st['phases']['http_request_firewall_custom']['rules']), 1, 'one rule in the zone, not two'); Config::set('cloudflare.skip_ips', '');
});

test('addresses per site: the global list, only the site\'s own, both or none; the panel shows what is in use; saving is validated; the rule follows the site\'s choice', function () use ($db, $reset, $web, $fix, $ed, &$st) {
    $id = $reset(); Config::set('cloudflare.skip_ips', '203.0.113.5'); $web();
    eq(CloudflareFixes::addressesFor($id), [['203.0.113.5'], [], 'global']); $p = CloudflareFixes::panel($id); eq([$p['ips']['mode'], $p['ips']['effective'], $p['ips']['global']], ['global', ['203.0.113.5'], '203.0.113.5']);
    $r = CloudflareFixes::saveIps($id, 'site', "198.51.100.7\n0.0.0.0/0\nnope"); eq([$r['mode'], $r['saved'], $r['rejected']], ['site', 1, ['0.0.0.0/0', 'nope']]); eq(CloudflareFixes::addressesFor($id)[0], ['198.51.100.7'], 'only the site\'s own');
    CloudflareFixes::saveIps($id, 'both', '198.51.100.7'); eq(CloudflareFixes::addressesFor($id)[0], ['203.0.113.5', '198.51.100.7']);
    CloudflareFixes::saveIps($id, 'none', '198.51.100.7'); eq(CloudflareFixes::addressesFor($id)[0], []); $f = $fix(CloudflareFixes::panel($id), 'skip_ips'); eq($f['status'], 'setup'); ok(str_contains($f['note'], 'no addresses skip security'));
    throws(ResponseException::class, fn () => CloudflareFixes::saveIps($id, 'bogus', '')); throws(ResponseException::class, fn () => CloudflareFixes::saveIps(99999, 'global', ''));
    CloudflareFixes::saveIps($id, 'site', '198.51.100.7'); CloudflareFixes::apply($id, 'skip_ips', false, $ed); eq($st['phases']['http_request_firewall_custom']['rules'][0]['expression'], '(ip.src in {198.51.100.7})', 'the rule uses this site\'s own list, not the global one');
    $routes = require __DIR__ . '/../../config/routes.php'; $m = array_values(array_filter($routes, fn ($x) => str_contains($x[1], 'cloudflare/ips'))); eq(count($m), 1); eq($m[0][3]['role'], 'admin'); Config::set('cloudflare.skip_ips', '');
});
test('settings the owner can change: HSTS length and subdomains, the minimum TLS, extra login paths for the shield', function () use ($db, $reset, $web, $fix, $ed, &$st) {
    $id = $reset(); $web(); Config::set('cloudflare.hsts_months', 12); Config::set('cloudflare.hsts_subdomains', true); CloudflareFixes::apply($id, 'hsts', true, $ed);
    eq($st['settings']['security_header']['strict_transport_security'], ['enabled' => true, 'max_age' => 31104000, 'include_subdomains' => true, 'preload' => false, 'nosniff' => true]);
    $id = $reset(); $web(); Config::set('cloudflare.min_tls', '1.3'); eq($fix(CloudflareFixes::panel($id), 'min_tls')['change']['to'], '1.3'); CloudflareFixes::apply($id, 'min_tls', false, $ed); eq($st['settings']['min_tls_version'], '1.3');
    $st['settings']['min_tls_version'] = '1.2'; eq($fix(CloudflareFixes::panel($id), 'min_tls')['status'], 'todo', 'with 1.3 chosen, 1.2 is not enough'); Config::set('cloudflare.min_tls', '1.2'); eq($fix(CloudflareFixes::panel($id), 'min_tls')['status'], 'done');
    $id = $reset(); Config::set('cloudflare.shield_extra_paths', ['/members/login', 'bad path', '/shop/account']); $web(); $e = $fix(CloudflareFixes::panel($id), 'shield')['change']['rules'][0]['expression'];
    ok(str_contains($e, '(http.request.uri.path contains "/members/login")') && str_contains($e, '"/shop/account"') && !str_contains($e, 'bad path') && str_contains($e, '/wp-login.php'));
    Config::set('cloudflare.hsts_months', 6); Config::set('cloudflare.hsts_subdomains', false); Config::set('cloudflare.shield_extra_paths', []);
});
test('Cloudflare bot fixes: the managed robots.txt and AI bot blocking are shown with their state, changed with the same log and undo, and a zone that hides them says so instead of failing', function () use ($reset, $web, $ed, $API, $Z, &$st) {
    $id = $reset(); $web(); $p = CloudflareFixes::panel($id); $f = array_column($p['fixes'], null, 'id'); eq([$f['cf_managed_robots']['status'], $f['cf_ai_bots']['status']], ['setup', 'setup']);   // the fake Cloudflare has no bot settings
    $bot = ['is_robots_txt_managed' => true, 'ai_bots_protection' => 'block']; $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])]; $calls = [];
    $pages = ["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones/$Z/bot_management" => function ($r) use (&$bot, $ok, &$calls) { if ($r['method'] === 'PUT') { $calls[] = json_decode((string)$r['body'], true); $bot = array_merge($bot, json_decode((string)$r['body'], true)); } return $ok($bot); }];
    foreach (['security_header', 'always_use_https', 'min_tls_version', 'early_hints', 'brotli', 'http3'] as $sid) { $pages["$API/zones/$Z/settings/$sid"] = $ok(['value' => 'on']); }
    fakeWeb($pages); $p = CloudflareFixes::panel($id); $f = array_column($p['fixes'], null, 'id'); eq([$f['cf_managed_robots']['status'], $f['cf_ai_bots']['status']], ['todo', 'todo']);
    CloudflareFixes::apply($id, 'cf_managed_robots', false, $ed); CloudflareFixes::apply($id, 'cf_ai_bots', false, $ed); eq($calls, [['is_robots_txt_managed' => false], ['ai_bots_protection' => 'disabled']]);
    $ch = $p = CloudflareFixes::panel($id)['changes']; ok(count($ch) >= 2); CloudflareFixes::undo($id, (int)$ch[0]['id'], $ed); eq(end($calls), ['ai_bots_protection' => 'block'], 'undo puts the old value back');
});
test('DMARC text: extra addresses are added to the report list, every other tag is kept, a missing record starts in monitor mode, nothing is added twice', function () {
    $f = 'Sitewright\Core\CloudflareFixes';
    eq($f::dmarcContent('"v=DMARC1; p=quarantine; pct=50; rua=mailto:cf@dmarc-reports.cloudflare.net"', ['me@shop.example']), 'v=DMARC1; p=quarantine; pct=50; rua=mailto:cf@dmarc-reports.cloudflare.net,mailto:me@shop.example');
    eq($f::dmarcContent(null, ['me@shop.example']), 'v=DMARC1; p=none; rua=mailto:me@shop.example'); eq($f::dmarcContent('v=DMARC1; p=none; rua=mailto:ME@shop.example', ['me@shop.example']), 'v=DMARC1; p=none; rua=mailto:ME@shop.example');
    eq($f::dmarcRua('"v=DMARC1; p=none; rua=mailto:A@x.example, mailto:b@y.example"'), ['mailto:a@x.example', 'mailto:b@y.example']);
});
test('DMARC fixes: Cloudflare turns reports on, the extra address is added to or creates the _dmarc record, each is logged and undoable, and a record changed meanwhile is left alone', function () use ($reset, $ed, $API, $Z) {
    $id = $reset(); Config::set('cloudflare.dmarc_rua', ['me@shop.example']); $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
    $cfg = ['enabled' => false, 'status' => 'missing-dmarc-report']; $rec = null; $calls = [];
    $pages = ["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones/$Z" => $ok(['id' => $Z, 'name' => 'shop.example']),
        "$API/zones/$Z/email/auth/dmarc-reports" => function ($r) use (&$cfg, $ok, &$calls) { if ($r['method'] === 'PATCH') { $b = json_decode((string)$r['body'], true); $calls[] = ['dmarc', $b]; $cfg = ['enabled' => $b['enabled']] + (!empty($b['enabled']) ? [] : ['status' => 'missing-dmarc-report']); } return $ok($cfg); },
        "$API/zones/$Z/dns_records?type=TXT&name=_dmarc.shop.example" => function ($r) use (&$rec, $ok) { return $ok($rec ? [$rec] : []); },
        "$API/zones/$Z/dns_records" => function ($r) use (&$rec, $ok, &$calls) { $b = json_decode((string)$r['body'], true); $calls[] = ['create', $b['name'], $b['content']]; $rec = ['id' => 'rec1', 'content' => '"' . $b['content'] . '"']; return $ok($rec); },
        "$API/zones/$Z/dns_records/rec1" => function ($r) use (&$rec, $ok, &$calls) { if ($r['method'] === 'PATCH') { $b = json_decode((string)$r['body'], true); $calls[] = ['set', $b['content']]; $rec['content'] = $b['content']; } if ($r['method'] === 'DELETE') { $calls[] = ['delete']; $rec = null; } return $ok(['id' => 'rec1']); }];
    fakeWeb($pages);
    CloudflareFixes::apply($id, 'dmarc_enable', false, $ed); eq($calls[0], ['dmarc', ['enabled' => true]]);
    CloudflareFixes::apply($id, 'dmarc_custom', false, $ed); eq($calls[1], ['create', '_dmarc.shop.example', 'v=DMARC1; p=none; rua=mailto:me@shop.example']);
    $rec['content'] = '"v=DMARC1; p=none; rua=mailto:me@shop.example,mailto:cf@dmarc-reports.cloudflare.net"'; $chg = Sitewright\Core\Database::getInstance()->fetchAll('SELECT id, fix FROM sw_cloudflare_changes ORDER BY id'); eq(array_column($chg, 'fix'), ['dmarc_enable', 'dmarc_custom']);
    try { CloudflareFixes::undo($id, (int)$chg[1]['id'], $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'changed since')); }   // someone edited the record after Sitewright created it
    $rec['content'] = '"v=DMARC1; p=none; rua=mailto:me@shop.example"'; CloudflareFixes::undo($id, (int)$chg[1]['id'], $ed); eq(end($calls), ['delete'], 'a record Sitewright created is removed again');
    CloudflareFixes::undo($id, (int)$chg[0]['id'], $ed); eq($calls[count($calls) - 1], ['dmarc', ['enabled' => false]]);
    $rec = ['id' => 'rec1', 'content' => '"v=DMARC1; p=reject; pct=100"']; CloudflareFixes::apply($id, 'dmarc_custom', false, $ed); eq(end($calls), ['set', 'v=DMARC1; p=reject; pct=100; rua=mailto:me@shop.example']);
    $ch = Sitewright\Core\Database::getInstance()->fetchAll('SELECT id FROM sw_cloudflare_changes WHERE undone_at IS NULL ORDER BY id DESC LIMIT 1'); CloudflareFixes::undo($id, (int)$ch[0]['id'], $ed); eq(end($calls), ['set', '"v=DMARC1; p=reject; pct=100"']);
    Config::set('cloudflare.dmarc_rua', []);
});

test('DMARC authorization and null SPF: the record is created where it belongs (the receiving zone, or this zone), logged against that zone, refused when nothing is missing, and undone only while it still says what Sitewright wrote', function () use ($reset, $ed, $API, $Z) {
    $id = $reset(); $O = str_repeat('e', 32); $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])]; $calls = []; $auth = null; $spf = null;
    $dm = ['id' => 'dm1', 'content' => '"v=DMARC1; p=none; rua=mailto:dmarc@hq.example"'];
    $pages = ["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones?per_page=1&name=hq.example" => $ok([['id' => $O, 'name' => 'hq.example']]), "$API/zones/$Z" => $ok(['id' => $Z, 'name' => 'shop.example']),
        "$API/zones/$Z/dns_records?type=TXT&name=_dmarc.shop.example" => $ok([$dm]), "$API/zones/$Z/dns_records?type=MX&name=shop.example" => $ok([]),
        "$API/zones/$O/dns_records?type=TXT&name=shop.example._report._dmarc.hq.example" => function () use (&$auth, $ok) { return $ok($auth ? [$auth] : []); },
        "$API/zones/$O/dns_records" => function ($r) use (&$auth, $ok, &$calls) { $b = json_decode((string)$r['body'], true); $calls[] = ['auth', $b['name'], $b['content']]; $auth = ['id' => 'au1', 'content' => $b['content']]; return $ok($auth); },
        "$API/zones/$O/dns_records/au1" => function ($r) use (&$auth, $ok, &$calls) { if ($r['method'] === 'DELETE') { $calls[] = ['auth-delete']; $auth = null; } return $ok($auth ?? ['id' => 'au1']); },
        "$API/zones/$Z/dns_records?type=TXT&name=shop.example" => function () use (&$spf, $ok) { return $ok($spf ? [$spf] : []); },
        "$API/zones/$Z/dns_records" => function ($r) use (&$spf, $ok, &$calls) { $b = json_decode((string)$r['body'], true); $calls[] = ['spf', $b['name'], $b['content']]; $spf = ['id' => 'sp1', 'content' => $b['content']]; return $ok($spf); },
        "$API/zones/$Z/dns_records/sp1" => function ($r) use (&$spf, $ok, &$calls) { if ($r['method'] === 'DELETE') { $calls[] = ['spf-delete']; $spf = null; } return $ok($spf ?? ['id' => 'sp1']); }];
    fakeWeb($pages);
    CloudflareFixes::apply($id, 'dmarc_auth', false, $ed); eq($calls[0], ['auth', 'shop.example._report._dmarc.hq.example', 'v=DMARC1']);
    try { CloudflareFixes::apply($id, 'dmarc_auth', false, $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'authorized')); }
    $chg = Sitewright\Core\Database::getInstance()->fetchOne('SELECT zone_id, zone_name FROM sw_cloudflare_changes WHERE fix = "dmarc_auth"'); eq([$chg['zone_id'], $chg['zone_name']], [$O, 'hq.example']);
    CloudflareFixes::apply($id, 'spf_null', false, $ed); eq($calls[1], ['spf', 'shop.example', 'v=spf1 -all']);
    $all = Sitewright\Core\Database::getInstance()->fetchAll('SELECT id, fix FROM sw_cloudflare_changes ORDER BY id'); $spf['content'] = '"v=spf1 include:x -all"';
    try { CloudflareFixes::undo($id, (int)$all[1]['id'], $ed); ok(false); } catch (ResponseException $e) { ok(str_contains($e->body, 'changed since')); }
    $spf['content'] = '"v=spf1 -all"'; CloudflareFixes::undo($id, (int)$all[1]['id'], $ed); eq(end($calls), ['spf-delete']); CloudflareFixes::undo($id, (int)$all[0]['id'], $ed); eq(end($calls), ['auth-delete']);
});
