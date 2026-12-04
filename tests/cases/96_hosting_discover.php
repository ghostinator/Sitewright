<?php
use Sitewright\Core\{HostingAccounts, HostingDiscover, HostingServes, HostingStatus, Config, Crypto, CpanelClient};

// Websites on a hosting account that are not sites yet: what each folder holds, adding the chosen ones, and tying only those whose address points at the host. cPanel is faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); Config::set('cloudflare', []); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $B = 'https://server.example:2083';
$ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
$dom = fn ($d) => ['domain' => $d, 'documentroot' => '/home/bob/' . $d];
$ls = fn ($d) => "$B/execute/Fileman/list_files?dir=" . rawurlencode('/home/bob/' . $d) . '&include_mime=0';
$f = fn (string ...$n) => array_map(fn ($x) => ['file' => $x, 'type' => 'file'], $n); $dr = fn (string ...$n) => array_map(fn ($x) => ['file' => $x, 'type' => 'dir'], $n);
$setup = function () use ($db, $ed, $ok, $dom, $ls, $f, $dr, $B) {
    foreach (['hosting_accounts', 'sites', 'audit_log', 'jobs'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => 'abcdEFGH1234abcdEFGH1234'], null, $ed)['id'];
    $db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://www.shop.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    HostingServes::$resolver = fn (string $n) => ['new.example' => ['203.0.113.9'], 'plain.example' => ['198.51.100.1']][$n] ?? [];
    fakeWeb(["$B/execute/DomainInfo/domains_data" => $ok(['main_domain' => $dom('shop.example'), 'addon_domains' => [$dom('new.example'), $dom('plain.example'), $dom('empty.example')], 'sub_domains' => [$dom('api.new.example'), $dom('xxxxxxxxxxxx.internalonly.site')]]),
        "$B/execute/SSL/installed_hosts" => $ok([['ip' => '203.0.113.9', 'servername' => 'x']]),
        $ls('new.example') => $ok(array_merge($f('index.php', 'wp-config.php'), $dr('wp-content', 'wp-includes'))), $ls('plain.example') => $ok($f('index.html')), $ls('empty.example') => $ok([]), $ls('api.new.example') => $ok($f('index.php'))]);
    return $id;
};

test('classify: WordPress whole or partial, Piwigo, PHP, static, and an empty folder', function () {
    eq(HostingDiscover::classify(['index.php', 'wp-config.php'], ['wp-content', 'wp-includes'])['ready'], true); eq(HostingDiscover::classify(['wp-config.php'], [])['ready'], false); eq(HostingDiscover::classify(['wp-config.php'], [])['kind'], 'WordPress');
    eq(HostingDiscover::classify(['index.php', 'identification.php', 'picture.php'], [])['kind'], 'Piwigo'); eq(HostingDiscover::classify(['Index.PHP'], [])['kind'], 'PHP site'); eq(HostingDiscover::classify(['index.html'], [])['kind'], 'Static site');
    $e = HostingDiscover::classify([], []); eq([$e['kind'], $e['ready']], ['Unknown', false]); eq(HostingDiscover::classify(['notes.txt'], ['img'])['ready'], false);
});
test('find lists domains that are not sites, with what the folder holds; sites and the internal placeholder are left out', function () use ($setup, $ed) {
    $id = $setup(); $r = HostingStatus::find($id, false, $ed);
    $k = array_column($r['unlisted'], 'kind', 'domain'); ksort($k); eq($k, ['api.new.example' => 'PHP site', 'empty.example' => 'Unknown', 'new.example' => 'WordPress', 'plain.example' => 'Static site']); eq($r['capped'], false);
    eq(array_column($r['unlisted'], 'sub', 'domain')['api.new.example'], true); eq(array_column($r['unlisted'], 'ready', 'domain')['empty.example'], false);
});
test('add: only domains on the account that are not sites become sites; tied only when the address points at this host', function () use ($setup, $db, $ed) {
    $id = $setup(); $r = HostingDiscover::add($id, ['new.example', 'plain.example', 'empty.example', 'shop.example', 'elsewhere.example', 'bad_name', 'NEW.example'], $ed);
    eq($r['names'], ['new.example', 'plain.example', 'empty.example']); eq($r['tied'], 1);
    $rows = array_column($db->fetchAll('SELECT base_url, hosting_account_id h, hosting_docroot d FROM sw_sites'), null, 'base_url');
    eq((int)$rows['https://new.example']['h'], $id); eq($rows['https://new.example']['d'], '/home/bob/new.example'); eq($rows['https://plain.example']['h'], null, 'points at another server: not tied'); eq($rows['https://empty.example']['h'], null, 'unknown: not tied');
    ok(!isset($rows['https://shop.example']) && !isset($rows['https://elsewhere.example']) && !isset($rows['https://bad_name']), 'a site already there, a domain not on the account and a bad name add nothing');
    eq(HostingDiscover::add($id, ['new.example'], $ed)['added'], 0, 'adding twice adds nothing');
});
test('a site already there under http or another www form is not added again, and applying does not list folders again', function () use ($setup, $db, $ed) {
    $id = $setup(); $db->insert('sites', ['name' => 'Old', 'base_url' => 'http://plain.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    eq(HostingDiscover::add($id, ['plain.example'], $ed)['added'], 0); eq(HostingStatus::find($id, true, $ed)['unlisted'], []);
});
