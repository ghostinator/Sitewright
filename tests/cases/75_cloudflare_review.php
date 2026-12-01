<?php
use Sitewright\Core\{CloudflareReview, Config, Crypto};

// The Cloudflare review: plain rules over the saved copy and Sitewright's own data; every finding has a rule id, a severity, a reason and, where one exists, a fix; hidden findings stay hidden with their reason.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$reset = function (array $areas) use ($db) {
    foreach (['sites', 'cloudflare_snapshot', 'cloudflare_review_silenced', 'redirections', 'site_robots'] as $t) { $db->query("TRUNCATE sw_$t"); } Config::set('cloudflare', ['write_token' => 'cf_' . str_repeat('x', 40), 'refresh_hours' => 6]);
    $id = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '']);
    $areas += ['zone' => ['name' => 'shop.example']]; foreach ($areas as $a => $data) { $db->insert('cloudflare_snapshot', ['site_id' => $id, 'area' => $a, 'zone_id' => str_repeat('c', 32), 'zone_name' => 'shop.example', 'data' => json_encode($data), 'fetched_at' => gmdate('Y-m-d H:i:s')]); }
    return $id;
};
$rules = fn (array $r) => array_column($r['findings'], 'severity', 'rule');
test('nothing is said about a site that has no saved copy; a healthy zone has no findings', function () use ($reset, $rules) {
    eq(CloudflareReview::review($reset([]))['findings'], []);
    $id = $reset(['settings' => ['ssl' => ['value' => 'strict'], 'min_tls_version' => ['value' => '1.2'], 'always_use_https' => ['value' => 'on'], 'brotli' => ['value' => 'on']], 'dns' => ['records' => [['type' => 'TXT', 'name' => 'shop.example', 'content' => 'v=spf1 -all'], ['type' => 'TXT', 'name' => '_dmarc.shop.example', 'content' => 'v=DMARC1; p=reject; rua=mailto:r@shop.example']], 'dnssec' => ['status' => 'active']], 'security' => ['bot' => ['ai_bots_protection' => 'disabled', 'is_robots_txt_managed' => false], 'ssl' => ['universal' => ['enabled' => true]]]]);
    eq($rules(CloudflareReview::review($id)), []);
});
test('SSL and security: off and Flexible, old TLS, no https redirect, a low security level, development mode, Rocket Loader and the free speed-ups are found, each with its severity and the existing fix', function () use ($reset, $rules) {
    $id = $reset(['settings' => ['ssl' => ['value' => 'flexible'], 'min_tls_version' => ['value' => '1.0'], 'always_use_https' => ['value' => 'off'], 'security_level' => ['value' => 'off'], 'development_mode' => ['value' => 'on'], 'rocket_loader' => ['value' => 'on'], 'brotli' => ['value' => 'off'], 'http3' => ['value' => 'off']], 'security' => ['ssl' => ['universal' => ['enabled' => false]]]]);
    $r = CloudflareReview::review($id); $s = $rules($r);
    eq([$s['ssl_flexible'], $s['universal_ssl_off'], $s['min_tls_old'], $s['https_not_forced'], $s['security_level_off'], $s['dev_mode'], $s['rocket_loader'], $s['perf_brotli'], $s['perf_http3']], ['medium', 'high', 'medium', 'low', 'medium', 'medium', 'low', 'low', 'low']);
    $fix = array_column($r['findings'], 'fix', 'rule'); eq([$fix['min_tls_old'], $fix['https_not_forced'], $fix['perf_brotli'], $fix['perf_http3']], ['min_tls', 'always_https', 'brotli', 'http3']);
    eq($r['findings'][0]['severity'], 'high', 'worst first'); ok(isset($r['findings'][0]['why']) && $r['findings'][0]['why'] !== '');
});
test('email: a missing DMARC record, DMARC reports that cannot arrive, a monitoring-only policy, a missing or doubled SPF are found; a domain with a record and DMARC Management on is left alone', function () use ($reset, $rules) {
    $mx = ['type' => 'MX', 'name' => 'shop.example', 'content' => 'mail.example'];
    $id = $reset(['dns' => ['records' => [$mx], 'dnssec' => null], 'email' => ['dmarc' => ['enabled' => false, 'status' => 'missing-dmarc-report']]]); $s = $rules(CloudflareReview::review($id)); eq([$s['dmarc_missing'], $s['spf_missing']], ['medium', 'medium']);
    $id = $reset(['dns' => ['records' => [$mx, ['type' => 'TXT', 'name' => 'shop.example', 'content' => '"v=spf1 -all"'], ['type' => 'TXT', 'name' => 'shop.example', 'content' => 'v=spf1 +all'], ['type' => 'TXT', 'name' => '_dmarc.shop.example', 'content' => '"v=DMARC1; p=none"']]], 'email' => ['dmarc' => ['enabled' => true, 'status' => 'missing-dmarc-rua']]]);
    $s = $rules(CloudflareReview::review($id)); eq([$s['spf_multiple'], $s['dmarc_p_none'], $s['dmarc_no_rua'], isset($s['dmarc_missing'])], ['high', 'low', 'medium', false]);
});
test('rules: a firewall rule that blocks robots.txt or the sitemap is high, one with an exception is not, a redirect that touches them is medium, a redirect also in Sitewright\'s own rules is medium, legacy page rules are low', function () use ($reset, $rules, $db) {
    $block = ['id' => 'a', 'description' => 'bots', 'enabled' => true, 'action' => 'managed_challenge', 'expression' => '(http.request.uri.path contains "/robots.txt")'];
    $id = $reset(['rules' => ['phases' => ['firewall' => ['rules' => [$block]], 'redirect' => ['count' => 2, 'rules' => [['id' => 'b', 'description' => 'map', 'enabled' => true, 'action' => 'redirect', 'expression' => '(http.request.uri.path eq "/sitemap.xml")'], ['id' => 'c', 'description' => 'old', 'enabled' => true, 'action' => 'redirect', 'expression' => '(http.request.uri.path eq "/old-page/")']]], 'cache' => ['count' => 1, 'rules' => []]], 'page_rules' => [['id' => 'p']]]]);
    $db->insert('redirections', ['project_id' => $id, 'source_url' => 'https://shop.example/old-page', 'target_url' => '/new', 'redirect_type' => '301', 'status' => 'active']);
    $s = $rules(CloudflareReview::review($id)); eq([$s['rule_blocks_crawl_files'], $s['rule_touches_crawl_files_redirect'], $s['redirect_both'], $s['page_rules_legacy']], ['high', 'medium', 'medium', 'low']);
    $ok = $block; $ok['expression'] = '(http.request.uri.path contains "/robots.txt" and not cf.client.bot)'; $db->query('TRUNCATE sw_cloudflare_snapshot');
    $db->insert('cloudflare_snapshot', ['site_id' => $id, 'area' => 'rules', 'data' => json_encode(['phases' => ['firewall' => ['rules' => [$ok]]], 'page_rules' => []]), 'fetched_at' => gmdate('Y-m-d H:i:s')]);
    ok(!isset($rules(CloudflareReview::review($id))['rule_blocks_crawl_files']));
});
test('AI crawlers: Cloudflare blocking while robots.txt allows (and the reverse) are found with the fix that makes them agree; the managed robots.txt is an info line', function () use ($reset, $rules, $db) {
    $id = $reset(['security' => ['bot' => ['ai_bots_protection' => 'block', 'is_robots_txt_managed' => true]]]); $r = CloudflareReview::review($id); $s = $rules($r);
    eq([$s['ai_blocked_but_allowed'], $s['managed_robots_on']], ['medium', 'info']); eq(array_column($r['findings'], 'fix', 'rule')['ai_blocked_but_allowed'], 'cf_ai_bots');
    \Sitewright\Core\RobotsManager::saveOptions($id, ['ai' => 'block']); $id2 = $id; $db->query('UPDATE sw_cloudflare_snapshot SET data = :d WHERE area = "security"', ['d' => json_encode(['bot' => ['ai_bots_protection' => 'disabled']])]);
    $s = $rules(CloudflareReview::review($id2)); eq([$s['ai_allowed_but_blocked'], isset($s['ai_blocked_but_allowed'])], ['low', false]);
});
test('a finding can be hidden with a reason and shown again; the weekly line counts high and medium only', function () use ($reset, $rules) {
    $id = $reset(['settings' => ['ssl' => ['value' => 'off'], 'brotli' => ['value' => 'off']]]); $u = ['id' => 1, 'username' => 'adm'];
    eq(CloudflareReview::summaryLine($id), 'Cloudflare review: 1 high finding(s) (see the Cloudflare page)');
    CloudflareReview::silence($id, 'ssl_off', 'origin is behind a tunnel', $u); $r = CloudflareReview::review($id); ok(!isset($rules($r)['ssl_off']) && isset($rules($r)['perf_brotli'])); eq($r['silenced'][0]['reason'], 'origin is behind a tunnel'); eq(CloudflareReview::summaryLine($id), '');
    CloudflareReview::unsilence($id, 'ssl_off'); ok(isset($rules(CloudflareReview::review($id))['ssl_off']));
});
test('DMARC with an extra report address: a record that already names any report address raises no "reports cannot arrive"; a missing record offers the custom fix when an address is set; an address outside the domain explains the authorization record', function () use ($reset, $rules) {
    $txt = fn ($c) => ['type' => 'TXT', 'name' => '_dmarc.shop.example', 'content' => $c]; $st = ['dmarc' => ['enabled' => true, 'status' => 'missing-dmarc-rua']];
    $id = $reset(['dns' => ['records' => [$txt('"v=DMARC1; p=none; rua=mailto:me@shop.example"')]], 'email' => $st]); Config::set('cloudflare.dmarc_rua', ['me@shop.example']); $s = $rules(CloudflareReview::review($id)); ok(!isset($s['dmarc_no_rua']) && !isset($s['dmarc_extra_missing']) && !isset($s['dmarc_external_auth']));
    $id = $reset(['dns' => ['records' => [$txt('v=DMARC1; p=none; rua=mailto:far@other.example')]], 'email' => $st]); $s = $rules(CloudflareReview::review($id)); ok(!isset($s['dmarc_no_rua'])); eq($s['dmarc_external_auth'], 'info');
    $id = $reset(['dns' => ['records' => [$txt('v=DMARC1; p=none')]], 'email' => $st]); Config::set('cloudflare.dmarc_rua', ['me@shop.example']); $r = CloudflareReview::review($id); $s = $rules($r); eq([$s['dmarc_no_rua'], $s['dmarc_extra_missing']], ['medium', 'info']); eq(array_column($r['findings'], 'fix', 'rule')['dmarc_extra_missing'], 'dmarc_custom');
    $id = $reset(['dns' => ['records' => []], 'email' => ['dmarc' => ['enabled' => false]]]); Config::set('cloudflare.dmarc_rua', []); eq(array_column(CloudflareReview::review($id)['findings'], 'fix', 'rule')['dmarc_missing'], 'dmarc_enable');
    Config::set('cloudflare.dmarc_rua', ['me@shop.example']); eq(array_column(CloudflareReview::review($id)['findings'], 'fix', 'rule')['dmarc_missing'], 'dmarc_custom'); Config::set('cloudflare.dmarc_rua', []);
});

test('another domain\'s authorization record is checked in that domain\'s saved DNS: missing is a finding with a fix, present (or a wildcard) is quiet, an unread domain is an info line; a mail-less domain is offered the null SPF', function () use ($reset, $rules, $db) {
    $txt = ['type' => 'TXT', 'name' => '_dmarc.shop.example', 'content' => '"v=DMARC1; p=none; rua=mailto:dmarc@hq.example"']; $mk = fn () => $reset(['dns' => ['records' => [$txt, ['type' => 'MX', 'name' => 'shop.example', 'content' => 'm']]], 'email' => ['dmarc' => ['enabled' => true]]]);
    $id = $mk(); $s = $rules(CloudflareReview::review($id)); eq([$s['dmarc_external_auth'], isset($s['dmarc_auth_missing'])], ['info', false]);
    $hq = fn (array $recs) => $db->insert('cloudflare_snapshot', ['site_id' => 99, 'area' => 'dns', 'zone_id' => str_repeat('e', 32), 'zone_name' => 'hq.example', 'data' => json_encode(['records' => $recs]), 'fetched_at' => gmdate('Y-m-d H:i:s')]);
    $hq([['type' => 'A', 'name' => 'hq.example', 'content' => '1.2.3.4']]); $r = CloudflareReview::review($id); $s = $rules($r); eq($s['dmarc_auth_missing'], 'medium'); eq(array_column($r['findings'], 'fix', 'rule')['dmarc_auth_missing'], 'dmarc_auth'); ok(!isset($s['dmarc_external_auth']));
    $db->query('TRUNCATE sw_cloudflare_snapshot'); $id = $mk(); $hq([['type' => 'TXT', 'name' => 'shop.example._report._dmarc.hq.example', 'content' => 'v=DMARC1']]); ok(!isset($rules(CloudflareReview::review($id))['dmarc_auth_missing']));
    $db->query('DELETE FROM sw_cloudflare_snapshot WHERE site_id = 99'); $hq([['type' => 'TXT', 'name' => '*._report._dmarc.hq.example', 'content' => '"v=DMARC1"']]); ok(!isset($rules(CloudflareReview::review($id))['dmarc_auth_missing']));
    $id = $reset(['dns' => ['records' => [['type' => 'A', 'name' => 'shop.example', 'content' => '1.2.3.4']]]]); $r = CloudflareReview::review($id); eq([$rules($r)['spf_null_missing'], array_column($r['findings'], 'fix', 'rule')['spf_null_missing']], ['low', 'spf_null']);
});
test('the all-sites overview lists every site with its zone, findings by severity and the email records that exist', function () use ($reset, $db) {
    $id = $reset(['settings' => ['ssl' => ['value' => 'off']], 'dns' => ['records' => [['type' => 'MX', 'name' => 'shop.example', 'content' => 'm'], ['type' => 'TXT', 'name' => 'shop.example', 'content' => 'v=spf1 -all'], ['type' => 'TXT', 'name' => '_dmarc.shop.example', 'content' => '"v=DMARC1; p=none; rua=mailto:dmarc@hq.example"']]], 'email' => ['dmarc' => ['enabled' => false]]]);
    $db->insert('sites', ['name' => 'Unread', 'base_url' => 'https://unread.example', 'secret_enc' => '']);
    $o = array_column(CloudflareReview::overview(), null, 'name'); eq([$o['Shop']['zone'], $o['Shop']['counts']['high'], $o['Shop']['mx'], $o['Shop']['spf'], $o['Shop']['dmarc'], $o['Shop']['rua'], $o['Shop']['cf_dmarc']], ['shop.example', 1, true, true, true, ['dmarc@hq.example'], false]); eq($o['Unread']['note'], 'Not read yet');
});
