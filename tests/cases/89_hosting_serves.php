<?php
use Sitewright\Core\{HostingAccounts, HostingServes, HostingStatus, HostingFacts, Config, Crypto};

// Is a site really served from the host it is tied to, and what do visitors get when Cloudflare is in front. cPanel, DNS and the Cloudflare copy are faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234'; $B = 'https://server.example:2083/execute';
$ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
$dns = []; HostingServes::$resolver = function (string $n) use (&$dns) { return $dns[$n] ?? []; };
$setup = function () use ($db, $ed, $TOK, $B, $ok) {
    foreach (['hosting_accounts', 'sites', 'cloudflare_snapshot', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    fakeWeb(["$B/DomainInfo/domains_data" => $ok(['main_domain' => ['domain' => 'here.example', 'documentroot' => '/h/a'], 'addon_domains' => [['domain' => 'away.example', 'documentroot' => '/h/b']]]),
        "$B/SSL/installed_hosts" => $ok([['servername' => 'here.example', 'ip' => '203.0.113.5', 'domains' => ['here.example'], 'certificate' => ['not_after' => time() - 86400, 'is_self_signed' => '0']]])]);
    return $acct;
};
$snap = function (int $site, array $records, string $mode) use ($db) {
    $now = gmdate('Y-m-d H:i:s'); $z = str_repeat('a', 32);
    $db->insert('cloudflare_snapshot', ['site_id' => $site, 'area' => 'dns', 'zone_id' => $z, 'zone_name' => 'x', 'data' => json_encode(['records' => $records]), 'fetched_at' => $now]);
    $db->insert('cloudflare_snapshot', ['site_id' => $site, 'area' => 'settings', 'zone_id' => $z, 'zone_name' => 'x', 'data' => json_encode(['ssl' => ['value' => $mode]]), 'fetched_at' => $now]);
    $db->insert('cloudflare_snapshot', ['site_id' => $site, 'area' => 'security', 'zone_id' => $z, 'zone_name' => 'x', 'data' => json_encode(['certificates' => [['status' => 'active', 'hosts' => ['x']]], 'ssl' => ['universal' => ['enabled' => true]]]), 'fetched_at' => $now]);
};

test('origin address: the Cloudflare copy when there is one (proxied records hold the real origin), public DNS otherwise, unknown when neither says', function () use ($setup, $db, $snap, &$dns) {
    $setup(); $a = (int)$db->insert('sites', ['name' => 'A', 'base_url' => 'https://here.example', 'secret_enc' => '', 'sync_enabled' => 0]); $snap($a, [['type' => 'A', 'name' => 'here.example', 'content' => '203.0.113.5', 'proxied' => true]], 'full');
    eq(HostingServes::check($a, 'here.example', ['203.0.113.5'])['state'], 'yes'); eq(HostingServes::check($a, 'here.example', ['198.51.100.9'])['state'], 'no'); eq(HostingServes::check($a, 'here.example', [])['state'], 'unknown');
    $b = (int)$db->insert('sites', ['name' => 'B', 'base_url' => 'https://www.plain.example', 'secret_enc' => '', 'sync_enabled' => 0]); eq(HostingServes::check($b, 'www.plain.example', ['203.0.113.5'])['state'], 'unknown');
    $dns['www.plain.example'] = ['198.51.100.7']; eq(HostingServes::check($b, 'www.plain.example', ['203.0.113.5'])['state'], 'no'); $dns['www.plain.example'] = ['203.0.113.5']; eq(HostingServes::check($b, 'www.plain.example', ['203.0.113.5'])['state'], 'yes');
    $c = (int)$db->insert('sites', ['name' => 'C', 'base_url' => 'https://cname.example', 'secret_enc' => '', 'sync_enabled' => 0]); $snap($c, [['type' => 'CNAME', 'name' => 'cname.example', 'content' => 'x.other.example', 'proxied' => true]], 'full'); eq(HostingServes::check($c, 'cname.example', ['203.0.113.5'])['state'], 'unknown');
});
test('a name that leads through CNAMEs to a Cloudflare Tunnel is not served from a shared host', function () use ($setup, $db, $snap) {
    $setup(); $a = (int)$db->insert('sites', ['name' => 'T', 'base_url' => 'https://www.tun.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    $snap($a, [['type' => 'CNAME', 'name' => 'tun.example', 'content' => 'abc.cfargotunnel.com', 'proxied' => true], ['type' => 'CNAME', 'name' => 'www.tun.example', 'content' => 'tun.example', 'proxied' => true]], 'strict');
    $r = HostingServes::check($a, 'www.tun.example', ['203.0.113.5']); eq([$r['state'], $r['tunnel']], ['no', true]);
    $b = (int)$db->insert('sites', ['name' => 'N', 'base_url' => 'https://plain.example', 'secret_enc' => '', 'sync_enabled' => 0]); $snap($b, [['type' => 'CNAME', 'name' => 'plain.example', 'content' => 'x.other.example', 'proxied' => true]], 'full'); ok(!HostingServes::viaTunnel($b, 'plain.example'));
});
test('Find my sites does not tie a site whose address points at another server', function () use ($setup, $db, $snap, $ed) {
    $acct = $setup(); $a = (int)$db->insert('sites', ['name' => 'here', 'base_url' => 'https://here.example', 'secret_enc' => '', 'sync_enabled' => 0]); $snap($a, [['type' => 'A', 'name' => 'here.example', 'content' => '203.0.113.5', 'proxied' => false]], 'full');
    $b = (int)$db->insert('sites', ['name' => 'away', 'base_url' => 'https://away.example', 'secret_enc' => '', 'sync_enabled' => 0]); $snap($b, [['type' => 'A', 'name' => 'away.example', 'content' => '198.51.100.9', 'proxied' => true]], 'full');
    $p = HostingStatus::find($acct, false, $ed); eq(array_column($p['matches'], 'state', 'name'), ['away' => 'elsewhere', 'here' => 'new']); eq(array_column($p['matches'], 'serves', 'name'), ['away' => 'no', 'here' => 'yes']);
    $r = HostingStatus::find($acct, true, $ed); eq($r['tied'], 1); eq($db->fetchOne('SELECT hosting_account_id FROM sw_sites WHERE id = ' . $b)['hosting_account_id'], null);
});
test('the certificate read says when the site is not served from the host', function () use ($setup, $db, $snap) {
    $acct = $setup(); $b = (int)$db->insert('sites', ['name' => 'away', 'base_url' => 'https://here.example', 'secret_enc' => '', 'sync_enabled' => 0, 'hosting_account_id' => $acct]); $snap($b, [['type' => 'A', 'name' => 'here.example', 'content' => '198.51.100.9', 'proxied' => true]], 'strict');
    $d = HostingFacts::read($b, 'ssl')['data']; eq($d['serves'], 'no'); eq($d['verdict']['level'], 'info'); ok(str_contains($d['verdict']['text'], 'untie'));
});
test('what visitors get: Cloudflare mode decides whether an expired host certificate matters', function () use ($setup, $db, $snap) {
    $acct = $setup(); $mk = function (string $mode, bool $proxied) use ($db, $snap, $acct) { $s = (int)$db->insert('sites', ['name' => $mode . (int)$proxied, 'base_url' => 'https://here.example/' . $mode . (int)$proxied, 'secret_enc' => '', 'sync_enabled' => 0, 'hosting_account_id' => $acct]); $snap($s, [['type' => 'A', 'name' => 'here.example', 'content' => '203.0.113.5', 'proxied' => $proxied]], $mode); return HostingFacts::read($s, 'ssl')['data']['verdict']; };
    $v = $mk('strict', true); eq($v['level'], 'bad'); ok(str_contains($v['text'], '526') && str_contains($v['text'], 'expired'));
    $v = $mk('full', true); eq($v['level'], 'warn'); ok(str_contains($v['text'], 'the site works'));
    $v = $mk('flexible', true); eq($v['level'], 'warn'); ok(str_contains($v['text'], 'Flexible'));
    $v = $mk('off', true); eq($v['level'], 'bad');
    $v = $mk('full', false); eq($v['level'], 'bad'); ok(str_contains($v['text'], 'directly'));
});
test('a valid certificate is ok, and close to ending is a warning', function () {
    eq(HostingFacts::verdict(['serves' => 'yes', 'found' => true, 'has_cert' => true, 'self_signed' => false, 'days_left' => 60, 'cloudflare' => null])['level'], 'ok');
    eq(HostingFacts::verdict(['serves' => 'yes', 'found' => true, 'has_cert' => true, 'self_signed' => false, 'days_left' => 5, 'cloudflare' => ['proxied' => true, 'mode' => 'strict', 'edge_active' => 1]])['level'], 'warn');
    eq(HostingFacts::verdict(['serves' => 'unknown', 'found' => false, 'cloudflare' => null])['level'], 'warn');
});
