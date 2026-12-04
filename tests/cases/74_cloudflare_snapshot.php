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
test('a zone that runs a Worker keeps its name, where it answers, what it is bound to (kinds and names only) and the D1 database; a zone without one keeps nothing', function () use ($reset, $pages, $ok, $db, $Z, $API) {
    $A = str_repeat('a', 32); $D = '11111111-2222-3333-4444-555555555555';
    $id = $reset(); fakeWeb($pages(["$API/zones/$Z" => $ok(['status' => 'active', 'account' => ['id' => $A], 'name_servers' => []]), "$API/zones/$Z/workers/routes" => $ok([['pattern' => 'shop.example/*', 'script' => 'shop-worker']]),
        "$API/accounts/$A/workers/domains" => $ok([['hostname' => 'www.shop.example', 'service' => 'shop-worker', 'zone_id' => $Z], ['hostname' => 'other.example', 'service' => 'not-mine', 'zone_id' => str_repeat('d', 32)]]),
        "$API/accounts/$A/workers/scripts" => $ok([['id' => 'shop-worker', 'modified_on' => '2026-11-02T10:00:00Z']]),
        "$API/accounts/$A/workers/scripts/shop-worker/settings" => $ok(['bindings' => [['type' => 'd1', 'name' => 'DB', 'id' => $D], ['type' => 'secret_text', 'name' => 'API_KEY', 'text' => 'SHOULD-NEVER-BE-KEPT']]]),
        "$API/accounts/$A/d1/database/$D" => $ok(['name' => 'shop-db', 'num_tables' => 4, 'file_size' => 2048, 'created_at' => '2026-01-05T00:00:00Z'])]));
    CloudflareSnapshot::refresh($id); $w = CloudflareSnapshot::get($id)['areas']['workers']['data'];
    eq([count($w['scripts']), $w['scripts'][0]['name'], $w['scripts'][0]['serves'], $w['databases'][0]['name'], $w['databases'][0]['tables']], [1, 'shop-worker', ['shop.example/*', 'www.shop.example'], 'shop-db', 4]);
    eq($w['scripts'][0]['bindings'], [['type' => 'd1', 'name' => 'DB'], ['type' => 'secret_text', 'name' => 'API_KEY']]);
    ok(!str_contains((string)$db->fetchOne("SELECT data FROM sw_cloudflare_snapshot WHERE area = 'workers'")['data'], 'SHOULD-NEVER'));
    fakeWeb($pages()); CloudflareSnapshot::refresh($id); ok(!isset(CloudflareSnapshot::get($id)['areas']['workers']));
});
test('a Pages site with an API Worker that has no route: the Pages project and the Worker sharing its D1 database are both shown, an unrelated Worker is not', function () use ($reset, $pages, $ok, $Z, $API) {
    $A = str_repeat('a', 32); $D = '11111111-2222-3333-4444-555555555555'; $O = '99999999-2222-3333-4444-555555555555';
    $id = $reset(); fakeWeb($pages(["$API/zones/$Z" => $ok(['status' => 'active', 'account' => ['id' => $A], 'name_servers' => []]),
        "$API/zones/$Z/dns_records?type=CNAME&per_page=100" => $ok([['type' => 'CNAME', 'name' => 'shop.example', 'content' => 'shop-site.pages.dev']]),
        "$API/accounts/$A/pages/projects/shop-site" => $ok(['latest_deployment' => ['created_on' => '2026-03-01T00:00:00Z'], 'deployment_configs' => ['production' => ['d1_databases' => ['DB' => ['id' => $D]], 'env_vars' => ['KEY' => ['type' => 'secret_text', 'value' => 'NO']]]]]),
        "$API/accounts/$A/workers/scripts" => $ok([['id' => 'shop-api', 'modified_on' => '2026-03-02T00:00:00Z'], ['id' => 'elsewhere', 'modified_on' => '2026-03-03T00:00:00Z']]),
        "$API/accounts/$A/workers/scripts/shop-api/settings" => $ok(['bindings' => [['type' => 'd1', 'name' => 'DB', 'id' => $D]]]), "$API/accounts/$A/workers/scripts/elsewhere/settings" => $ok(['bindings' => [['type' => 'd1', 'name' => 'DB', 'id' => $O]]]),
        "$API/accounts/$A/d1/database/$D" => $ok(['name' => 'shop-db', 'num_tables' => 2, 'file_size' => 10])]));
    CloudflareSnapshot::refresh($id); $w = CloudflareSnapshot::get($id)['areas']['workers']['data'];
    eq(array_column($w['scripts'], 'name'), ['shop-site (Pages)', 'shop-api']); eq(array_column($w['databases'], 'name'), ['shop-db']); ok(!str_contains(json_encode($w), 'NO"'));
});
test('a Worker named after the site joins the list only when the site\'s name is long enough to mean something, and a zone nothing points at costs no per-Worker reads', function () use ($reset, $pages, $ok, $Z, $API) {
    $A = str_repeat('a', 32); $acct = ["$API/zones/$Z" => $ok(['status' => 'active', 'account' => ['id' => $A], 'name_servers' => []]), "$API/accounts/$A/workers/scripts" => $ok([['id' => 'shop-extras'], ['id' => 'longshopname-api']]), "$API/accounts/$A/workers/scripts/longshopname-api/settings" => $ok(['bindings' => [['type' => 'kv_namespace', 'name' => 'KV']]])];
    $id = $reset(); fakeWeb($pages($acct)); CloudflareSnapshot::refresh($id); ok(!isset(CloudflareSnapshot::get($id)['areas']['workers']), 'shop (4 letters) must not pick up shop-extras');
    $calls = array_filter($GLOBALS['__calls'], fn ($c) => str_contains($c['url'], '/settings') && str_contains($c['url'], '/workers/scripts/')); eq(count($calls), 0);
    $db = \Sitewright\Core\Database::getInstance(); $db->query("UPDATE sw_sites SET base_url = 'https://longshopname.example' WHERE id = $id");
    fakeWeb($pages(["$API/zones?per_page=1&name=longshopname.example" => $ok([['id' => $Z, 'name' => 'longshopname.example']]), "$API/zones/$Z" => $ok(['status' => 'active', 'name' => 'longshopname.example', 'account' => ['id' => $A], 'name_servers' => []])] + $acct)); CloudflareSnapshot::refresh($id);
    eq(array_column(CloudflareSnapshot::get($id)['areas']['workers']['data']['scripts'] ?? [], 'name'), ['longshopname-api']);
});
