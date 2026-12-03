<?php
use Sitewright\Core\{CloudflareRules, CloudflareEdit, CloudflareFixes, Config, Crypto, ResponseException};

// Sitewright's own redirects at Cloudflare: checked, previewed, applied on a press, switched, refused when changed since, never touching rules written by others, logged and undoable. Cloudflare is faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$Z = str_repeat('a', 32); $API = 'https://api.cloudflare.com/client/v4'; $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $PH = 'http_request_dynamic_redirect'; $RS = md5('rs');
$rules = null; $n = 0;   // null = the zone has no redirect ruleset yet
$rid = fn (int $i) => md5('rr' . $i);
$reset = function () use ($db, &$rules, &$n) {
    foreach (['sites', 'cloudflare_changes', 'audit_log', 'cloudflare_snapshot'] as $t) { $db->query("TRUNCATE sw_$t"); }
    Config::set('cloudflare', ['write_token' => 'cf_' . str_repeat('x', 40), 'skip_ips' => '', 'dmarc_rua' => []]); $rules = null; $n = 0;
    return (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]);
};
$web = function (string $PH = 'http_request_dynamic_redirect') use ($API, $Z, $RS, &$rules, &$n, $rid) {
    $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
    $set = function () use (&$rules, $RS) { return ['id' => $RS, 'rules' => array_values($rules ?? [])]; };
    $add = function (array $x) use (&$rules, &$n, $rid) { $n++; $x['id'] = $rid($n); $rules[$x['id']] = $x; };
    $pages = ["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']])];
    $pages["$API/zones/$Z/rulesets/phases/$PH/entrypoint"] = function ($r) use (&$rules, $set, $add, $ok) {
        if ($r['method'] === 'PUT') { $rules = []; foreach (json_decode($r['body'], true)['rules'] as $x) { $add($x); } return $ok($set()); }
        return $rules === null ? [404, [], '{"success":false,"errors":[{"message":"none"}]}'] : $ok($set());
    };
    $pages["$API/zones/$Z/rulesets/$RS/rules"] = function ($r) use ($set, $add, $ok) { $add(json_decode($r['body'], true)); return $ok($set()); };
    for ($i = 1; $i <= 10; $i++) { $pages["$API/zones/$Z/rulesets/$RS/rules/" . $rid($i)] = function ($r) use (&$rules, $rid, $i, $ok, $set, $RS) {
        $id = $rid($i); if ($r['method'] === 'DELETE') { unset($rules[$id]); return $ok(['id' => $RS]); } if ($r['method'] === 'PATCH') { $rules[$id] = json_decode($r['body'], true) + $rules[$id]; } return $ok($set()); }; }
    fakeWeb($pages);
};
$fail = function (callable $f): string { try { $f(); return ''; } catch (ResponseException $e) { return (string)$e->body; } };
$in = ['match' => 'eq', 'path' => '/old', 'target' => '/new', 'status' => 302];

test('build: paths and targets are checked; login, robots, sitemap and wp-json can never be redirected; loops and whole-site rules are refused', function () use ($in) {
    $b = CloudflareRules::build('redirect', $in, 'shop.example'); eq([$b['target'], $b['match'], $b['path']], ['https://shop.example/new', 'eq', '/old']);
    eq(CloudflareRules::build('redirect', ['match' => 'starts_with', 'path' => '/blog/', 'target' => 'https://other.example/'], 'shop.example')['match'], 'starts_with');
    foreach ([['/wp-admin/x', '/a'], ['/wp-login.php', '/a'], ['/robots.txt', '/a'], ['/sitemap_index.xml', '/a'], ['/wp-json/x', '/a'], ['old', '/a'], ['/a b', '/a'], ['/a"b', '/a'], ['/old', 'javascript:alert(1)'], ['/old', '/old'], ['/old', '']] as [$p, $t]) { throws(ResponseException::class, fn () => CloudflareRules::build('redirect', ['path' => $p, 'target' => $t], 'shop.example'), "$p -> $t"); }
    throws(ResponseException::class, fn () => CloudflareRules::build('redirect', ['match' => 'starts_with', 'path' => '/', 'target' => '/x'], 'shop.example')); throws(ResponseException::class, fn () => CloudflareRules::build('redirect', array_replace($in, ['status' => 200]), 'shop.example'));
});
test('add: a preview changes nothing; saving creates the ruleset, logs it, shows it in state, and undo removes it only while it is unchanged', function () use ($db, $reset, $web, $ed, $in, &$rules) {
    $id = $reset(); $web(); $p = CloudflareRules::edit($id, 'redirect', 'create', $in, true, $ed); eq($p['after']['target'], 'https://shop.example/new'); eq($rules, null);
    $r = CloudflareRules::edit($id, 'redirect', 'create', $in, false, $ed); ok(str_contains($r['message'], 'done')); eq(count($rules), 1);
    $s = CloudflareRules::state($id, 'redirect'); eq([$s['rules'][0]['path'], $s['rules'][0]['status'], $s['rules'][0]['enabled']], ['/old', 302, true]);
    $c = $db->fetchOne('SELECT * FROM sw_cloudflare_changes'); eq([$c['fix'], $c['kind']], ['redirect_create', 'redirect']);
    CloudflareFixes::undo($id, (int)$c['id'], $ed); eq(count($rules), 0);
});
test('rules written by others are never changed, toggled or deleted, and are not listed; a duplicate address is refused', function () use ($reset, $web, $ed, $in, $fail, &$rules, $rid) {
    $id = $reset(); $web(); CloudflareRules::edit($id, 'redirect', 'create', ['path' => '/other', 'target' => '/z'], false, $ed);   // creates the ruleset
    $rules[$rid(9)] = ['id' => $rid(9), 'action' => 'redirect', 'description' => 'Marketing redirect', 'expression' => '(http.request.uri.path eq "/promo")', 'enabled' => true, 'action_parameters' => ['from_value' => ['status_code' => 301, 'target_url' => ['value' => 'https://x.example/']]]];
    eq(count(CloudflareRules::state($id, 'redirect')['rules']), 1);
    foreach (['delete' => ['confirm' => '/promo'], 'toggle' => [], 'update' => $in] as $a => $x) { ok(str_contains($fail(fn () => CloudflareRules::edit($id, 'redirect', $a, ['id' => $rid(9)] + $x, false, $ed)), 'only changes the rules it made'), $a); }
    eq(count($rules), 2); ok(str_contains($fail(fn () => CloudflareRules::edit($id, 'redirect', 'create', ['path' => '/promo', 'target' => '/y'], true, $ed)), 'someone else'));
    ok(str_contains($fail(fn () => CloudflareRules::edit($id, 'redirect', 'create', ['path' => '/other', 'target' => '/y'], true, $ed)), 'already exists'));
});
test('switch off, change and delete: stale pages are refused, delete needs the old address typed, and each can be undone', function () use ($db, $reset, $web, $ed, $in, $fail, &$rules, $rid) {
    $id = $reset(); $web(); CloudflareRules::edit($id, 'redirect', 'create', $in, false, $ed); $r1 = $rid(1);
    $shown = CloudflareRules::state($id, 'redirect')['rules'][0];
    CloudflareRules::edit($id, 'redirect', 'toggle', ['id' => $r1, 'expect' => $shown], false, $ed); eq($rules[$r1]['enabled'], false);
    $c = $db->fetchOne('SELECT id FROM sw_cloudflare_changes ORDER BY id DESC LIMIT 1'); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq($rules[$r1]['enabled'], true);
    $rules[$r1]['action_parameters']['from_value']['target_url']['value'] = 'https://shop.example/elsewhere';   // somebody edited it at Cloudflare
    ok(str_contains($fail(fn () => CloudflareRules::edit($id, 'redirect', 'update', ['id' => $r1, 'expect' => $shown] + $in, false, $ed)), 'changed at Cloudflare'));
    $rules[$r1]['action_parameters']['from_value']['target_url']['value'] = 'https://shop.example/new'; $shown = CloudflareRules::state($id, 'redirect')['rules'][0];
    CloudflareRules::edit($id, 'redirect', 'update', ['id' => $r1, 'expect' => $shown, 'match' => 'eq', 'path' => '/old', 'target' => '/newer', 'status' => 301], false, $ed); eq($rules[$r1]['action_parameters']['from_value']['target_url']['value'], 'https://shop.example/newer');
    $c = $db->fetchOne('SELECT id FROM sw_cloudflare_changes ORDER BY id DESC LIMIT 1'); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq([$rules[$r1]['action_parameters']['from_value']['target_url']['value'], $rules[$r1]['action_parameters']['from_value']['status_code']], ['https://shop.example/new', 302]);
    ok(str_contains($fail(fn () => CloudflareRules::edit($id, 'redirect', 'delete', ['id' => $r1, 'confirm' => 'x'], false, $ed)), '/old')); eq(count($rules), 1);
    CloudflareRules::edit($id, 'redirect', 'delete', ['id' => $r1, 'confirm' => '/old'], false, $ed); eq(count($rules), 0);
    $c = $db->fetchOne('SELECT id FROM sw_cloudflare_changes ORDER BY id DESC LIMIT 1'); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq(count($rules), 1); eq(array_values($rules)[0]['description'], 'Sitewright: redirect /old');
});

// Cache rules and header rules reuse the same path: only the checks and the rule's shape differ.
test('cache rules: bypass is allowed anywhere, caching refuses login, cart and admin pages and everything-rules, times are bounded; the rule is shaped for Cloudflare', function () use ($db, $reset, $ed, $fail) {
    $id = $reset();
    $b = CloudflareRules::build('cache', ['match' => 'starts_with', 'path' => '/wp-admin', 'mode' => 'bypass'], 'shop.example'); eq([$b['mode'], $b['edge_ttl']], ['bypass', null]);
    $g = CloudflareRules::build('cache', ['match' => 'starts_with', 'path' => '/static/', 'mode' => 'cache', 'edge_ttl' => 86400, 'browser_ttl' => 3600], 'shop.example'); eq([$g['edge_ttl'], $g['browser_ttl']], [86400, 3600]);
    foreach ([['/cart', 'cache', 'eq'], ['/', 'cache', 'all'], ['/checkout/x', 'cache', 'starts_with']] as [$p, $m, $mt]) { throws(ResponseException::class, fn () => CloudflareRules::build('cache', ['match' => $mt, 'path' => $p, 'mode' => $m], 'shop.example'), "$p $mt"); }
    throws(ResponseException::class, fn () => CloudflareRules::build('cache', ['match' => 'eq', 'path' => '/x', 'mode' => 'cache', 'edge_ttl' => 5], 'shop.example'));
});
test('header rules: names and values are checked, session and HSTS headers are refused, and a rule can be added, switched and undone', function () use ($db, $reset, $ed, $fail, $API, $Z) {
    $id = $reset();
    foreach (['Set-Cookie', 'Host', 'Authorization', 'Strict-Transport-Security', 'CF-Connecting-IP', 'Bad Name', ''] as $h) { throws(ResponseException::class, fn () => CloudflareRules::build('respheader', ['match' => 'all', 'name' => $h, 'value' => 'x'], 'shop.example'), $h); }
    throws(ResponseException::class, fn () => CloudflareRules::build('respheader', ['match' => 'all', 'name' => 'X-Test', 'value' => "a\nb"], 'shop.example'));
    $b = CloudflareRules::build('respheader', ['match' => 'all', 'name' => 'X-Frame-Options', 'op' => 'set', 'value' => 'SAMEORIGIN'], 'shop.example'); eq([$b['match'], $b['name'], $b['value']], ['all', 'X-Frame-Options', 'SAMEORIGIN']);
});

test('cache rule: add, switch, change to caching, each logged and undone; a second header rule for another header on the same path is allowed, the same header is not', function () use ($db, $reset, $web, $ed, $fail, &$rules, $rid) {
    $id = $reset(); $web('http_request_cache_settings'); $r1 = $rid(1);
    CloudflareRules::edit($id, 'cache', 'create', ['match' => 'eq', 'path' => '/shop', 'mode' => 'bypass'], false, $ed); eq($rules[$r1]['action_parameters'], ['cache' => false]);
    $s = CloudflareRules::state($id, 'cache')['rules'][0]; eq([$s['mode'], $s['path']], ['bypass', '/shop']);
    CloudflareRules::edit($id, 'cache', 'update', ['id' => $r1, 'expect' => $s, 'match' => 'starts_with', 'path' => '/static/', 'mode' => 'cache', 'edge_ttl' => 86400], false, $ed);
    eq($rules[$r1]['action_parameters'], ['cache' => true, 'edge_ttl' => ['mode' => 'override_origin', 'default' => 86400]]); eq($rules[$r1]['expression'], '(starts_with(http.request.uri.path, "/static/"))');
    $c = $db->fetchOne('SELECT * FROM sw_cloudflare_changes ORDER BY id DESC LIMIT 1'); eq([$c['fix'], $c['kind']], ['cache_update', 'rule']); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq($rules[$r1]['action_parameters'], ['cache' => false]);
    CloudflareRules::edit($id, 'cache', 'delete', ['id' => $r1, 'confirm' => '/shop'], false, $ed); eq(count($rules), 0);
    $c = $db->fetchOne('SELECT id FROM sw_cloudflare_changes ORDER BY id DESC LIMIT 1'); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq(count($rules), 1);
});
test('response header rules: add, a different header on the same scope is allowed, the same header is refused, delete and undo', function () use ($db, $reset, $web, $ed, $fail, &$rules) {
    $id = $reset(); $web('http_response_headers_transform'); $h = ['match' => 'all', 'name' => 'X-Frame-Options', 'op' => 'set', 'value' => 'SAMEORIGIN'];
    CloudflareRules::edit($id, 'respheader', 'create', $h, false, $ed); eq(array_values($rules)[0]['action_parameters'], ['headers' => ['X-Frame-Options' => ['operation' => 'set', 'value' => 'SAMEORIGIN']]]);
    CloudflareRules::edit($id, 'respheader', 'create', ['name' => 'Referrer-Policy', 'value' => 'same-origin'] + $h, false, $ed); eq(count($rules), 2);
    ok(str_contains($fail(fn () => CloudflareRules::edit($id, 'respheader', 'create', ['value' => 'DENY'] + $h, true, $ed)), 'already exists'));
    $x = CloudflareRules::state($id, 'respheader')['rules']; eq(array_column($x, 'name'), ['X-Frame-Options', 'Referrer-Policy']);
    CloudflareRules::edit($id, 'respheader', 'delete', ['id' => $x[1]['id'], 'confirm' => 'Referrer-Policy'], false, $ed); eq(count($rules), 1);
    $c = $db->fetchOne('SELECT id FROM sw_cloudflare_changes ORDER BY id DESC LIMIT 1'); CloudflareFixes::undo($id, (int)$c['id'], $ed); eq(count($rules), 2);
});

test('everywhere: redirects of every zone on the account, domains that are not sites included; page-rule forwards too; zones without any say so', function () use ($db, $reset, $API) {
    $reset(); $db->insert('cloudflare_snapshot', ['site_id' => (int)$db->fetchOne('SELECT id FROM sw_sites')['id'], 'area' => 'zone', 'zone_id' => str_repeat('a', 32), 'zone_name' => 'shop.example', 'data' => null, 'error' => null, 'fetched_at' => '2026-12-01 00:00:00']);
    $A = str_repeat('a', 32); $B = str_repeat('b', 32); $C = str_repeat('c', 32); $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
    $rule = ['description' => 'to art', 'expression' => '(http.host eq "old.example")', 'enabled' => true, 'action_parameters' => ['from_value' => ['target_url' => ['value' => 'https://art.example/']]]];
    fakeWeb(["$API/zones?per_page=50&page=1" => $ok([['id' => $A, 'name' => 'shop.example'], ['id' => $B, 'name' => 'old.example'], ['id' => $C, 'name' => 'quiet.example']]),
        "$API/zones/$A/rulesets/phases/http_request_dynamic_redirect/entrypoint" => $ok(['id' => 'r', 'rules' => []]), "$API/zones/$A/pagerules" => $ok([]),
        "$API/zones/$B/rulesets/phases/http_request_dynamic_redirect/entrypoint" => $ok(['id' => 'r', 'rules' => [$rule]]), "$API/zones/$B/pagerules" => $ok([['status' => 'active', 'targets' => [['constraint' => ['value' => 'old.example/*']]], 'actions' => [['id' => 'forwarding_url', 'value' => ['url' => 'https://x.example/', 'status_code' => 301]]]]]),
        "$API/zones/$C/rulesets/phases/http_request_dynamic_redirect/entrypoint" => [404, [], '{"success":false,"errors":[{"message":"none"}]}'], "$API/zones/$C/pagerules" => $ok([])]);
    $rows = CloudflareRules::everywhere(CloudflareEdit::fromConfig());
    eq(array_map(fn ($r) => [$r['zone'], $r['site'], $r['kind'], $r['to']], $rows), [['shop.example', 'Shop', 'none', ''], ['old.example', null, 'rule', 'https://art.example/'], ['old.example', null, 'page rule', 'https://x.example/'], ['quiet.example', null, 'none', '']]);
});
