<?php
use Sitewright\Core\{HostingAccounts, HostingFacts, HostingUsage, Config, Crypto};

// Disk and bandwidth from a host: field names are the ones real cPanel and Spaceship hosts returned (Quota::get_quota_info, Stats::get_bandwidth, Fileman::list_files).
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234'; $B = 'https://server.example:2083/execute';
$ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
$m = strtotime('2026-12-01 00:00:00 UTC'); $quota = []; $bw = []; $tree = []; $hosts = []; $dirCalls = 0;
$setup = function () use ($db, $ed, $TOK, $B, $ok, &$quota, &$bw, &$tree, &$hosts, &$dirCalls, $m) {
    foreach (['hosting_accounts', 'sites', 'site_hosting_facts', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    $a = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://www.shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($a, $acct, $ed);
    $b = (int)$db->insert('sites', ['name' => 'Blog', 'base_url' => 'https://blog.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($b, $acct, $ed);
    $quota = ['megabytes_used' => 900.5, 'megabyte_limit' => '1000.00', 'inodes_used' => 5000, 'inode_limit' => 700000];
    $bw = [['domain' => 'shop.example', 'protocol' => 'http', 'month_start' => $m, 'bytes' => 700], ['domain' => 'shop.example', 'protocol' => 'smtp', 'month_start' => $m, 'bytes' => 50],
        ['domain' => '0123456789abcdef0123456789abcdef.internal.example', 'protocol' => 'http', 'month_start' => $m, 'bytes' => 250], ['domain' => 'shop.example', 'protocol' => 'http', 'month_start' => $m - 2592000, 'bytes' => 99999]];
    $hosts = [['servername' => '0123456789abcdef0123456789abcdef.internal.example', 'domains' => ['blog.example']], ['servername' => 'shop.example', 'domains' => ['shop.example', 'www.shop.example']]];
    $tree = ['/h/a' => [['type' => 'dir', 'file' => 'uploads', 'size' => '4096'], ['type' => 'file', 'file' => 'index.php', 'size' => '100'], ['type' => 'link', 'file' => 'loop', 'size' => '9'], ['type' => 'dir', 'file' => 'cache', 'size' => '4096']],
        '/h/a/uploads' => [['type' => 'file', 'file' => 'a.jpg', 'size' => '5000'], ['type' => 'dir', 'file' => '2026', 'size' => '4096']], '/h/a/uploads/2026' => [['type' => 'file', 'file' => 'b.jpg', 'size' => '7000']],
        '/h/a/cache' => [['type' => 'file', 'file' => 'c', 'size' => '300']]];
    $dirCalls = 0;
    fakeWeb(["$B/DomainInfo/domains_data" => $ok(['main_domain' => ['domain' => 'shop.example', 'documentroot' => '/h/a']]), "$B/Quota/get_quota_info" => function () use ($ok, &$quota) { return $ok($quota); },
        "$B/Stats/get_bandwidth" => function () use ($ok, &$bw) { return $ok($bw); }, "$B/SSL/installed_hosts" => function () use ($ok, &$hosts) { return $ok($hosts); },
        "$B/Fileman/list_files?dir=%2Fh%2Fa&include_mime=0" => function () use ($ok, &$tree, &$dirCalls) { $dirCalls++; return $ok($tree['/h/a']); },
        "$B/Fileman/list_files?dir=%2Fh%2Fa%2Fuploads&include_mime=0" => function () use ($ok, &$tree, &$dirCalls) { $dirCalls++; return $ok($tree['/h/a/uploads']); },
        "$B/Fileman/list_files?dir=%2Fh%2Fa%2Fuploads%2F2026&include_mime=0" => function () use ($ok, &$tree, &$dirCalls) { $dirCalls++; return $ok($tree['/h/a/uploads/2026']); },
        "$B/Fileman/list_files?dir=%2Fh%2Fa%2Fcache&include_mime=0" => function () use ($ok, &$tree, &$dirCalls) { $dirCalls++; return $ok($tree['/h/a/cache']); }]);
    return $a;
};

test('account totals and this month\'s bandwidth by domain, matched to sites, with the older month left out', function () use ($setup) {
    $s = $setup(); $d = HostingFacts::read($s, 'usage')['data'];
    eq([$d['disk']['percent'], $d['disk']['files']], [90, 5000]); eq($d['bandwidth']['month'], '2026-12'); eq($d['bandwidth']['total'], 1000);
    $r = $d['bandwidth']['rows']; eq([$r[0]['domain'], $r[0]['site'], $r[0]['web'], $r[0]['mail'], $r[0]['share']], ['shop.example', 'Shop', 700, 50, 75]); eq([$r[1]['domain'], $r[1]['site']], ['blog.example', 'Blog'], 'an internal host name is shown as the real one');
});
test('flags: an account over 85% full and one domain using over a third of the bandwidth', function () use ($setup) {
    $s = $setup(); $f = HostingFacts::read($s, 'usage')['data']['flags']; eq(count($f), 2); ok(str_contains($f[0], '90%') && str_contains($f[1], 'Shop makes up 75%'));
});
test('no size limit means no percent and no full flag', function () use ($setup, &$quota) {
    $s = $setup(); $quota['megabyte_limit'] = '0.00'; $d = HostingFacts::read($s, 'usage')['data']; eq($d['disk']['percent'], null); eq(count($d['flags']), 1);
});
test('folders: file sizes are added up per top folder, links are skipped, and nothing is partial when the walk finishes', function () use ($setup) {
    $s = $setup(); $d = HostingFacts::read($s, 'folders')['data'];
    eq([$d['rows'][0]['folder'], $d['rows'][0]['bytes']], ['uploads', 12000]); eq($d['total'], 12400); eq([$d['partial'], $d['calls'], $d['files_counted']], [false, 4, 4]);
});
test('folders: the walk stops at the call budget and says it is partial', function () use ($setup, &$dirCalls) {
    $s = $setup(); HostingUsage::$maxCalls = 2; try { $d = HostingFacts::read($s, 'folders')['data']; } finally { HostingUsage::$maxCalls = 300; }
    eq([$d['partial'], $d['calls']], [true, 2]); ok($d['not_walked'] > 0);
});
