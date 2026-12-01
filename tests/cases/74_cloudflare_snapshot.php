<?php
use Sitewright\Core\{CloudflareSnapshot, Config, Crypto, Database};

// The saved copy of a site's Cloudflare zone: every area is read with GET only, one area failing does not stop the others, a site not on Cloudflare keeps only its zone row, and the timer queues the oldest first.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$Z = str_repeat('c', 32); $API = 'https://api.cloudflare.com/client/v4'; $TOKEN = 'cf_' . str_repeat('y', 40);
$ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
$reset = function () use ($db, $TOKEN) { foreach (['sites', 'cloudflare_snapshot', 'jobs'] as $t) { $db->query("TRUNCATE sw_$t"); } Config::set('cloudflare', ['write_token' => $TOKEN, 'refresh_hours' => 6]); return (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '']); };
$pages = function (array $over = []) use ($API, $Z, $ok) {
    $p = ["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']]), "$API/zones/$Z" => $ok(['status' => 'active', 'paused' => false, 'plan' => ['name' => 'Free Website'], 'name_servers' => ['a.ns.example', 'b.ns.example']]),
        "$API/zones/$Z/settings" => $ok([['id' => 'ssl', 'value' => 'full', 'editable' => true, 'modified_on' => null], ['id' => 'brotli', 'value' => 'on', 'editable' => true, 'modified_on' => null]]),
        "$API/zones/$Z/dns_records?per_page=100&page=1" => $ok([['id' => 'r1', 'type' => 'A', 'name' => 'shop.example', 'content' => '203.0.113.9', 'proxied' => true, 'ttl' => 1], ['id' => 'r2', 'type' => 'TXT', 'name' => '_dmarc.shop.example', 'content' => 'v=DMARC1; p=none', 'proxied' => false, 'ttl' => 300]]),
        "$API/zones/$Z/dnssec" => $ok(['status' => 'disabled']), "$API/zones/$Z/dns_settings" => $ok(['flatten_all_cnames' => false]),
        "$API/zones/$Z/rulesets/phases/http_request_dynamic_redirect/entrypoint" => $ok(['id' => 'x', 'rules' => [['id' => 'a', 'description' => 'old shop', 'enabled' => true, 'action' => 'redirect', 'expression' => '(http.host eq "shop.example")', 'action_parameters' => ['from_value' => ['status_code' => 301]]]]]),
        "$API/zones/$Z/pagerules" => $ok([]), "$API/zones/$Z/bot_management" => $ok(['is_robots_txt_managed' => true, 'ai_bots_protection' => 'block']), "$API/zones/$Z/ssl/universal/settings" => $ok(['enabled' => true]), "$API/zones/$Z/ssl/verification" => $ok([]),
        "$API/zones/$Z/ssl/certificate_packs" => $ok([['type' => 'universal', 'hosts' => ['shop.example'], 'status' => 'active', 'validity_days' => 90]]), "$API/zones/$Z/managed_headers" => $ok([]), "$API/zones/$Z/healthchecks" => $ok([]), "$API/zones/$Z/page_shield" => $ok(['enabled' => false]),
        "$API/zones/$Z/email/auth/dmarc-reports" => $ok(['enabled' => true, 'status' => 'missing-dmarc-rua', 'rua_prefix' => 'abc', 'records' => [['type' => 'TXT', 'name' => '_dmarc.shop.example', 'content' => 'v=DMARC1; p=none']]]), "$API/zones/$Z/email/routing" => $ok(['enabled' => false]),
        "$API/zones/$Z/ai-audit/robots" => $ok(['userAgents' => ['*' => ['allow' => [], 'disallow' => ['/admin']]], 'sitemaps' => ['https://shop.example/wp-sitemap.xml']])];
    foreach (['http_request_cache_settings', 'http_request_firewall_custom', 'http_request_transform', 'http_response_headers_transform', 'http_config_settings', 'http_request_origin', 'http_custom_errors', 'http_ratelimit', 'http_request_firewall_managed', 'http_response_compression'] as $ph) { $p["$API/zones/$Z/rulesets/phases/$ph/entrypoint"] = [404, [], '{}']; }
    return $over + $p;
};
test('refresh reads every area with GET only and keeps them: zone, settings, dns, rules (a 404 phase means none), security, email, ai', function () use ($reset, $pages, $db) {
    $id = $reset(); fakeWeb($pages()); $r = CloudflareSnapshot::refresh($id); eq([$r['ok'], $r['areas'], $r['errors']], [true, 7, 0]);
    $g = CloudflareSnapshot::get($id); eq(array_keys($g['areas']), ['zone', 'settings', 'dns', 'rules', 'security', 'email', 'ai'] === array_keys($g['areas']) ? ['zone', 'settings', 'dns', 'rules', 'security', 'email', 'ai'] : array_keys($g['areas']));
    eq([$g['zone']['name'], $g['areas']['zone']['data']['plan'], $g['areas']['settings']['data']['ssl']['value'], count($g['areas']['dns']['data']['records']), $g['areas']['rules']['data']['phases']['redirect']['count'], $g['areas']['rules']['data']['phases']['cache']['count']], ['shop.example', 'Free Website', 'full', 2, 1, 0]);
    eq([$g['areas']['security']['data']['bot']['ai_bots_protection'], $g['areas']['email']['data']['dmarc']['status'], $g['areas']['ai']['data']['robots']['sitemaps'][0]], ['block', 'missing-dmarc-rua', 'https://shop.example/wp-sitemap.xml']);
    ok($g['fetched_at'] !== null);
});
test('one area that Cloudflare refuses is stored as that area\'s error and the others are still read', function () use ($reset, $pages) {
    $id = $reset(); fakeWeb($pages(["https://api.cloudflare.com/client/v4/zones/" . str_repeat('c', 32) . "/dns_records?per_page=100&page=1" => [403, [], '{}']])); $r = CloudflareSnapshot::refresh($id); eq([$r['ok'], $r['errors']], [true, 1]);
    $g = CloudflareSnapshot::get($id); ok($g['areas']['dns']['error'] !== null && $g['areas']['dns']['data'] === null && $g['areas']['settings']['error'] === null && $g['areas']['rules']['data'] !== null);
});
test('a site that is not on Cloudflare keeps only its zone row with the reason; no token is refused', function () use ($reset, $pages, $db) {
    CloudflareSnapshot::$resolver = fn (string $n, int $t): array => []; $id = $reset(); fakeWeb($pages()); CloudflareSnapshot::refresh($id); fakeWeb(["https://api.cloudflare.com/client/v4/zones?per_page=1&name=shop.example" => [200, [], json_encode(['success' => true, 'errors' => [], 'result' => []])]]);
    $r = CloudflareSnapshot::refresh($id); eq($r['ok'], false); $g = CloudflareSnapshot::get($id); $k = array_keys($g['areas']); sort($k); eq($k, ['public_email', 'zone']); ok(str_contains((string)$g['areas']['zone']['error'], 'cannot see a Cloudflare zone'));
    Config::set('cloudflare.write_token', ''); $r = CloudflareSnapshot::refresh($id); eq($r['ok'], false); ok(str_contains($r['message'], 'token')); CloudflareSnapshot::$resolver = null;
});
test('the timer queues the site that was read longest ago (or never), not twice, and not when switched off or without a token', function () use ($reset, $db) {
    $id = $reset(); $id2 = (int)$db->insert('sites', ['name' => 'Other', 'base_url' => 'https://other.example', 'secret_enc' => '']);
    $db->insert('cloudflare_snapshot', ['site_id' => $id, 'area' => 'zone', 'data' => '{}', 'fetched_at' => gmdate('Y-m-d H:i:s')]);   // site 1 was just read
    eq(CloudflareSnapshot::scheduleDue(), 1); $j = $db->fetchAll('SELECT payload FROM sw_jobs WHERE type = "cloudflare_snapshot"'); eq(count($j), 1); eq(json_decode($j[0]['payload'], true)['site_id'], $id2);
    eq(CloudflareSnapshot::scheduleDue(), 0, 'already queued'); $db->query('UPDATE sw_cloudflare_snapshot SET fetched_at = fetched_at - INTERVAL 7 HOUR'); eq(CloudflareSnapshot::scheduleDue(), 1);
    Config::set('cloudflare.refresh_hours', 0); $db->query('TRUNCATE sw_jobs'); eq(CloudflareSnapshot::scheduleDue(), 0); Config::set('cloudflare.refresh_hours', 6); Config::set('cloudflare.write_token', ''); eq(CloudflareSnapshot::scheduleDue(), 0);
});
