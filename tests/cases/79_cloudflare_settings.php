<?php
use Sitewright\Core\{CloudflareFixes, CloudflareSettings, Config, Crypto, ResponseException};

// SSL and security settings at Cloudflare: only listed settings and values, previewed, refused when changed since, logged, undoable. Cloudflare is faked with a map of settings.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$Z = str_repeat('a', 32); $API = 'https://api.cloudflare.com/client/v4'; $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin'];
$set = []; $calls = [];
$reset = function (string $url = 'https://shop.example') use ($db, &$set, &$calls) {
    foreach (['sites', 'cloudflare_changes', 'audit_log', 'cloudflare_snapshot'] as $t) { $db->query("TRUNCATE sw_$t"); }
    Config::set('cloudflare', ['write_token' => 'cf_' . str_repeat('x', 40), 'skip_ips' => '', 'dmarc_rua' => []]);
    $set = ['min_tls_version' => '1.0', 'ssl' => 'full', 'always_use_https' => 'off', 'browser_cache_ttl' => 14400, 'security_header' => ['strict_transport_security' => ['enabled' => false]], 'bot' => ['is_robots_txt_managed' => true, 'ai_bots_protection' => 'disabled', 'fight_mode' => false]]; $calls = [];
    return (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => $url, 'secret_enc' => '', 'sync_enabled' => 0]);
};
$web = function () use ($API, $Z, &$set, &$calls) {
    $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
    $pages = ["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']])];
    foreach (['min_tls_version', 'ssl', 'always_use_https', 'browser_cache_ttl', 'security_header', 'rocket_loader'] as $id) {
        $pages["$API/zones/$Z/settings/$id"] = function ($r) use (&$set, &$calls, $id, $ok) {
            if ($r['method'] === 'PATCH') { $calls[] = $id; $set[$id] = json_decode($r['body'], true)['value']; }
            return $ok(['id' => $id, 'value' => $set[$id] ?? 'off']);
        };
    }
    $pages["$API/zones/$Z/bot_management"] = function ($r) use (&$set, &$calls) {
        if ($r['method'] === 'PUT') { $b = json_decode($r['body'], true); $calls[] = 'bot ' . json_encode($b); $set['bot'] = $b + $set['bot']; }
        return [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $set['bot']])];
    };
    fakeWeb($pages);
};
$fail = function (callable $f): string { try { $f(); return ''; } catch (ResponseException $e) { return (string)$e->body; } };

test('only listed settings and listed values are accepted; HSTS is not among them', function () use ($reset, $web, $ed, $fail) {
    $id = $reset(); $web();
    ok(str_contains($fail(fn () => CloudflareSettings::edit($id, ['setting' => 'security_header', 'value' => 'on'], true, $ed)), 'cannot be changed'));
    ok(str_contains($fail(fn () => CloudflareSettings::edit($id, ['setting' => 'ssl', 'value' => 'off'], true, $ed)), 'Choose one'));
    ok(str_contains($fail(fn () => CloudflareSettings::edit($id, ['setting' => 'min_tls_version', 'value' => '9'], true, $ed)), 'Choose one'));
    ok(!isset(CloudflareSettings::catalog()['security_header']) && isset(CloudflareSettings::catalog()['ssl']));
});
test('a preview changes nothing; saving changes it, logs the old value, and undo restores it only while unchanged', function () use ($db, $reset, $web, $ed, $fail, &$set, &$calls) {
    $id = $reset(); $web();
    $p = CloudflareSettings::edit($id, ['setting' => 'min_tls_version', 'value' => '1.2', 'expect' => '1.0'], true, $ed); eq([$p['before'], $p['after']], ['1.0', '1.2']); eq($calls, []);
    $p = CloudflareSettings::edit($id, ['setting' => 'min_tls_version', 'value' => '1.3'], true, $ed); ok(count($p['warnings']) > 0, 'TLS 1.3 warns');
    $r = CloudflareSettings::edit($id, ['setting' => 'min_tls_version', 'value' => '1.2', 'expect' => '1.0'], false, $ed); ok(str_contains($r['message'], 'done')); eq($set['min_tls_version'], '1.2');
    $c = $db->fetchOne('SELECT * FROM sw_cloudflare_changes'); eq([$c['kind'], $c['fix'], $c['target'], json_decode($c['before_json'], true)], ['setting', 'setting_min_tls_version', 'min_tls_version', '1.0']);
    ok(str_contains((string)$db->fetchOne("SELECT detail FROM sw_audit_log WHERE action = 'cloudflare_change'")['detail'], 'min_tls_version'));
    $set['min_tls_version'] = '1.3'; ok(str_contains($fail(fn () => CloudflareFixes::undo($id, (int)$c['id'], $ed)), 'left as it is'));
    $set['min_tls_version'] = '1.2'; CloudflareFixes::undo($id, (int)$c['id'], $ed); eq($set['min_tls_version'], '1.0');
    eq(CloudflareSettings::label('setting_min_tls_version'), 'Changed: Minimum TLS version');
});
test('refused when the setting changed since it was shown, when nothing would change, and for numbers it takes them as numbers', function () use ($reset, $web, $ed, $fail, &$set) {
    $id = $reset(); $web();
    ok(str_contains($fail(fn () => CloudflareSettings::edit($id, ['setting' => 'min_tls_version', 'value' => '1.2', 'expect' => '1.1'], false, $ed)), 'changed at Cloudflare')); eq($set['min_tls_version'], '1.0');
    ok(str_contains($fail(fn () => CloudflareSettings::edit($id, ['setting' => 'ssl', 'value' => 'full'], true, $ed)), 'Nothing to change'));
    CloudflareSettings::edit($id, ['setting' => 'browser_cache_ttl', 'value' => '86400', 'expect' => 14400], false, $ed); eq($set['browser_cache_ttl'], 86400);
});
test('always https is refused on a site that is not on https; strict mode warns about the origin certificate', function () use ($reset, $web, $ed, $fail) {
    $id = $reset('http://shop.example'); $web();
    ok(str_contains($fail(fn () => CloudflareSettings::edit($id, ['setting' => 'always_use_https', 'value' => 'on'], true, $ed)), 'not served over https'));
    $id = $reset(); $web(); $p = CloudflareSettings::edit($id, ['setting' => 'ssl', 'value' => 'strict'], true, $ed); ok(str_contains(implode(' ', $p['warnings']), '526'));
});
test('without the token for changes nothing is attempted', function () use ($reset, $ed, $fail) {
    $id = $reset(); Config::set('cloudflare.write_token', ''); ok(str_contains($fail(fn () => CloudflareSettings::edit($id, ['setting' => 'ssl', 'value' => 'strict'], false, $ed)), 'token'));
});
test('bot settings: AI blocking and the managed robots.txt change with the right types, warn, log, undo; a setting Cloudflare did not report is refused', function () use ($db, $reset, $web, $ed, $fail, &$set, &$calls) {
    $id = $reset(); $web();
    $p = CloudflareSettings::edit($id, ['setting' => 'bot:ai_bots_protection', 'value' => 'block', 'expect' => 'disabled'], true, $ed); ok(count($p['warnings']) > 0); eq($calls, []);
    CloudflareSettings::edit($id, ['setting' => 'bot:ai_bots_protection', 'value' => 'block', 'expect' => 'disabled'], false, $ed); eq($set['bot']['ai_bots_protection'], 'block'); eq($calls, ['bot {"ai_bots_protection":"block"}']);
    CloudflareSettings::edit($id, ['setting' => 'bot:is_robots_txt_managed', 'value' => 'false', 'expect' => true], false, $ed); ok($set['bot']['is_robots_txt_managed'] === false, 'a real boolean is sent');
    $c = $db->fetchOne("SELECT id FROM sw_cloudflare_changes WHERE target = 'bot:is_robots_txt_managed'"); CloudflareFixes::undo($id, (int)$c['id'], $ed); ok($set['bot']['is_robots_txt_managed'] === true);
    eq(CloudflareSettings::label('setting_bot:ai_bots_protection'), 'Changed: Block AI bots');
    unset($set['bot']['fight_mode']); ok(str_contains($fail(fn () => CloudflareSettings::edit($id, ['setting' => 'bot:fight_mode', 'value' => 'true'], true, $ed)), 'did not report'));
});
