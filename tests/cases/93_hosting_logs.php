<?php
use Sitewright\Core\{HostingFacts, HostingLogs, HostingRaw, HostingAccounts, CpanelClient, Config, Crypto, JobFailedException};

// Access logs from a host: monthly .gz archives in ~/logs, downloaded with a signed-in session, parsed as the common "combined" log format.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $B = 'https://server.example:2083';
$ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
$L = function (string $ip, string $t, string $p, int $st, string $ua, string $extra = '') { return "$ip - - [$t] \"GET $p HTTP/1.1\" $st 512 \"https://ref.example/$extra\" \"$ua\"\n"; };
$ssl = $L('203.0.113.9', '02/Dec/2026:10:00:00 +0000', '/a?token=SECRET', 200, 'Mozilla/5.0') . $L('203.0.113.9', '02/Dec/2026:10:00:05 +0000', '/missing', 404, 'Mozilla/5.0', 'u=bob@example.com')
    . $L('198.51.100.1', '02/Dec/2026:11:00:00 +0000', '/missing', 404, 'Mozilla/5.0 (compatible; GPTBot/1.1)') . $L('198.51.100.2', '03/Dec/2026:09:00:00 +0000', '/b', 500, 'Googlebot/2.1');
$http = $L('192.0.2.7', '03/Dec/2026:12:00:00 +0000', '/c', 301, 'curl/8');
$gz2 = gzencode($ssl) . gzencode($http);   // two members joined, as one file
$client = function (array $auth) use ($B) { $r = new ReflectionClass(CpanelClient::class); $c = $r->newInstanceWithoutConstructor(); foreach (['prefix' => $B, 'port' => 2083, 'auth' => $auth, 'secret' => 'x'] as $k => $v) { $p = $r->getProperty($k); $p->setValue($c, $v); } return $c; };
$session = fn () => $client(['Cookie: cpsession=abc']);
$list = [['file' => 'h1.internal-ssl_log-Dec-2026.gz', 'type' => 'file', 'size' => strlen($gz2)], ['file' => 'h1.internal-Nov-2026.gz', 'type' => 'file', 'size' => 10], ['file' => 'other.example-Dec-2026.gz', 'type' => 'file', 'size' => 10]];
$web = function () use ($db, $ok, $B, &$list, $gz2) {
    foreach (['site_hosting_raw'] as $t) { $db->query("TRUNCATE sw_$t"); }
    fakeWeb(["$B/execute/SSL/installed_hosts" => $ok([['servername' => 'h1.internal', 'domains' => ['shop.example', 'www.shop.example']]]), "$B/execute/Fileman/list_files?dir=%2Fhome%2Fbob%2Flogs&include_mime=0" => function () use ($ok, &$list) { return $ok($list); },
        "$B/download?skipencode=1&file=" . rawurlencode('/home/bob/logs/h1.internal-ssl_log-Dec-2026.gz') => [200, ['content-type' => 'application/x-gzip'], $gz2]]);
};

test('summary: newest month, status classes, 404 list without query strings, bots, AI crawler hits; no addresses', function () use ($web, $session) {
    $web(); $d = HostingLogs::read($session(), '/home/bob/site', 'www.shop.example', 1);
    eq([$d['found'], $d['month'], $d['files'], $d['requests']], [true, '2026-12', 1, 5]); eq($d['status'], ['2xx' => 1, '3xx' => 1, '4xx' => 2, '5xx' => 1]);
    eq($d['top_404'][0], ['path' => '/missing', 'count' => 2]); ok(in_array('/a', array_column($d['top_paths'], 'path'), true)); eq($d['ai_hits'], 1); ok(in_array('Googlebot', array_column($d['bots'], 'name'), true));
    ok(!str_contains(json_encode($d), '203.0.113') && !str_contains(json_encode($d), 'SECRET'), 'the summary keeps no addresses or query strings');
});
test('real missing pages go into the 404 log page (path and count only), never probes, and a re-read does not lower the count', function () use ($web, $session, $db) {
    $db->query('TRUNCATE sw_404_monitor'); $web(); $d = HostingLogs::read($session(), '/home/bob/site', 'shop.example', 7); eq($d['to_404_log'], 1);
    $r = $db->fetchAll('SELECT project_id, uri, hits, referer, ip_address, user_agent FROM sw_404_monitor'); eq($r, [['project_id' => 7, 'uri' => '/missing', 'hits' => 2, 'referer' => null, 'ip_address' => null, 'user_agent' => null]]);
    eq(HostingLogs::feed404(7, [['path' => '/missing', 'status' => 404, 'time' => null], ['path' => '/.env', 'status' => 404, 'time' => null]]), 1); eq((int)$db->fetchOne('SELECT hits FROM sw_404_monitor')['hits'], 2);
});
test('requests from the addresses in Settings (Sitewright itself) are left out of the summary, the 404 log feed and the readable view, but the raw copy keeps them', function () use ($web, $session, $db) {
    Config::set('traffic.exclude_ips', ['203.0.113.0/24']); $db->query('TRUNCATE sw_404_monitor'); $web(); $d = HostingLogs::read($session(), '/home/bob/site', 'shop.example', 7);
    eq([$d['requests'], $d['excluded']], [3, 2]); eq($db->fetchAll('SELECT hits FROM sw_404_monitor'), [['hits' => 1]]);
    $t = HostingRaw::get(7, 'logs')['text']; ok(str_contains($t, '203.0.113.9')); eq(HostingLogs::view($t)['total'], 3);
    Config::set('traffic.exclude_ips', []); eq(HostingLogs::withoutOwn([['ip' => '203.0.113.9']])[1], 0); Config::set('traffic.exclude_ips', ['203.0.113.9', 'not an ip']); eq(HostingLogs::withoutOwn([['ip' => '203.0.113.9'], ['ip' => '198.51.100.1']])[1], 1);
    Config::set('traffic.exclude_ips', []);
});
test('scanner probes are kept out of the 404 list and reported by kind; a probe that answered 200 is flagged', function () {
    $mk = fn ($p, $st) => ['path' => $p, 'status' => $st, 'time' => null, 'bot' => null];
    $d = HostingLogs::summary([$mk('/.env', 404), $mk('/.git-credentials', 404), $mk('/wp-login.php', 200), $mk('/actuator/env', 404), $mk('/old-page', 404), $mk('/db.sql', 404), $mk('/ok', 200), $mk('/.gitmodules', 200), $mk('/wp-admin/admin-ajax.php', 200), $mk('/author/admin-x/', 200)]);
    eq(array_column($d['top_404'], 'path'), ['/old-page']); eq(array_column($d['probe_answered'], 'path'), ['/.gitmodules']);
    $k = array_column($d['probes'], 'count', 'kind'); eq([$k['Secrets and settings files'], $k['Admin and login panels'], $k['Backups and database dumps']], [3, 1, 1]); ok(HostingLogs::probe('/about') === null && HostingLogs::probe('/wp-admin/admin-ajax.php') === null && HostingLogs::probe('/author/admin-x/') === null && HostingLogs::probe('/wp-login.php') === 'Admin and login panels');
});
test('the raw copy keeps the lines (with addresses) but not email addresses, and the readable view filters', function () use ($web, $session) {
    $web(); HostingLogs::read($session(), '/home/bob/site', 'shop.example', 1); $t = HostingRaw::get(1, 'logs')['text'];
    ok(str_contains($t, '203.0.113.9') && !str_contains($t, 'bob@example.com') && str_contains($t, '[email removed]'));
    $v = HostingLogs::view($t); eq([$v['total'], $v['rows'][0]['path']], [5, '/c'], 'newest first');
    eq(HostingLogs::view($t, '4')['total'], 2); eq(HostingLogs::view($t, '404')['total'], 2); eq(HostingLogs::view($t, '', '', true)['total'], 2); eq(HostingLogs::view($t, '', 'gptbot')['total'], 1);
});
test('joined gzip members are all read and the output is capped', function () {
    eq(HostingLogs::gunzip(gzencode('aaa') . gzencode('bbb'), 100), 'aaabbb'); $s = HostingLogs::gunzip(gzencode(str_repeat('x', 1000)), 10, $cut); eq([strlen($s), $cut], [10, true]); eq(HostingLogs::gunzip('not gzip', 10), '');
});
test('a token account cannot download and says why; a site with no archives says none found', function () use ($web, $client, &$list) {
    $web(); try { HostingLogs::read($client(['Authorization: cpanel bob:tok']), '/home/bob/site', 'shop.example', 1); ok(false, 'should refuse'); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'API token')); }
    $list = [['file' => 'zzz.example-Dec-2026.gz', 'type' => 'file', 'size' => 5]]; $web(); $d = HostingLogs::read($client(['Cookie: c=1']), '/home/bob/site', 'shop.example', 1); eq($d['found'], false);
});
