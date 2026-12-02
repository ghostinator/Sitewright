<?php
use Sitewright\Core\{HostingAccounts, HostingStatus, Config, Crypto};

// Hosting status: the connection test and the document root of a site on an account. cPanel is faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234';
$U = 'https://server.example:2083/execute/DomainInfo/domains_data';
$data = ['main_domain' => ['domain' => 'main.example', 'documentroot' => '/home/bob/public_html'], 'addon_domains' => [['domain' => 'shop.example', 'documentroot' => '/home/bob/shop.example']], 'sub_domains' => [['domain' => 'blog.main.example', 'documentroot' => '/home/bob/blog']], 'parked_domains' => ['alias.example']];
$ok = fn () => [200, [], json_encode(['result' => ['status' => 1, 'data' => $data, 'errors' => null]])];
$setup = function () use ($db, $ed, $TOK) {
    foreach (['hosting_accounts', 'sites', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $id = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    $mk = fn (string $u) => (int)$db->insert('sites', ['name' => $u, 'base_url' => 'https://' . $u, 'secret_enc' => '', 'sync_enabled' => 0]);
    return [$id, $mk];
};

test('the connection test counts the domains and stores the result; a refused token stores the sentence', function () use ($setup, $db, $U, $ok) {
    [$id] = $setup(); fakeWeb([$U => $ok()]); $r = HostingStatus::test($id); ok($r['ok']); eq($r['domains'], 3);
    $row = $db->fetchOne('SELECT last_test_ok, last_test_note FROM sw_hosting_accounts'); eq((int)$row['last_test_ok'], 1); ok(str_contains($row['last_test_note'], '3 domains'));
    fakeWeb([$U => [403, [], 'no']]); $r = HostingStatus::test($id); ok(!$r['ok'] && str_contains($r['note'], 'did not accept')); eq((int)$db->fetchOne('SELECT last_test_ok FROM sw_hosting_accounts')['last_test_ok'], 0);
});
test('a site finds its document root among main, addon and sub domains, with or without www', function () use ($setup, $U, $ok, $ed) {
    [$id, $mk] = $setup(); fakeWeb([$U => $ok()]);
    foreach ([['main.example', '/home/bob/public_html'], ['www.shop.example', '/home/bob/shop.example'], ['blog.main.example', '/home/bob/blog']] as [$h, $root]) { $s = $mk($h); HostingAccounts::link($s, $id, $ed); $r = HostingStatus::forSite($s); ok($r['domain_found']); eq($r['docroot'], $root); eq($r['account'], 'Main'); }
});
test('a domain that is not on the account, a site with no account, and a failing host are each said plainly', function () use ($setup, $U, $ok, $ed) {
    [$id, $mk] = $setup(); fakeWeb([$U => $ok()]); $s = $mk('other.example'); eq(HostingStatus::forSite($s)['account'], null);
    HostingAccounts::link($s, $id, $ed); $r = HostingStatus::forSite($s); ok(!$r['domain_found'] && str_contains($r['note'], 'not on that cPanel account')); eq($r['docroot'], null);
    fakeWeb([$U => [401, [], '']]); $r = HostingStatus::forSite($s); ok(str_contains($r['note'], 'did not accept'));
});
test('finding sites: a preview lists the sites on the account, apply ties only the untied ones, a site tied to another account is left alone', function () use ($setup, $U, $ok, $ed, $db) {
    [$id, $mk] = $setup(); fakeWeb([$U => $ok()]);
    $a = $mk('main.example'); $b = $mk('www.shop.example'); $c = $mk('blog.main.example'); $mk('unrelated.example');
    $other = HostingAccounts::save(['name' => 'Other', 'host' => 'other.example', 'username' => 'amy', 'token' => 'abcdEFGH1234abcdEFGH1234'], null, $ed)['id']; HostingAccounts::link($c, $other, $ed);
    $p = HostingStatus::find($id, false, $ed); eq($p['domains'], 3); eq(array_column($p['matches'], 'state', 'name'), ['blog.main.example' => 'other', 'main.example' => 'new', 'www.shop.example' => 'new']); eq(HostingAccounts::forSite($a), null);
    $r = HostingStatus::find($id, true, $ed); eq($r['tied'], 2); eq(HostingAccounts::forSite($a)['id'], $id); eq(HostingAccounts::forSite($b)['id'], $id); eq(HostingAccounts::forSite($c)['id'], $other);
    eq(array_column(HostingStatus::find($id, true, $ed)['matches'], 'state', 'name')['main.example'], 'already');
});
test('what is read from a host is kept: the account\'s domains, and each site\'s document root; untying clears the root', function () use ($setup, $U, $ok, $ed) {
    [$id, $mk] = $setup(); fakeWeb([$U => $ok()]); $s = $mk('www.shop.example'); HostingAccounts::link($s, $id, $ed);
    eq(HostingAccounts::list()[0]['domains'] == (object)[], true, 'nothing read yet'); HostingStatus::test($id);
    $l = HostingAccounts::list()[0]; eq($l['domains']['shop.example'], '/home/bob/shop.example'); ok($l['domains_at'] !== null); eq($l['sites'][0]['docroot'], null);
    HostingStatus::forSite($s); $l = HostingAccounts::list()[0]; eq([$l['sites'][0]['docroot'], $l['sites'][0]['docroot_at'] !== null], ['/home/bob/shop.example', true]);
    HostingAccounts::link($s, null, $ed); HostingAccounts::link($s, $id, $ed); eq(HostingAccounts::list()[0]['sites'][0]['docroot'], null, 'a new tie starts without the old reading');
    HostingStatus::find($id, true, $ed); eq(HostingAccounts::list()[0]['sites'][0]['docroot'], '/home/bob/shop.example', 'finding sites keeps each root too');
});
