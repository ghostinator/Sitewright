<?php
use Sitewright\Core\{HostingAccountInfo, CpanelClient};

// Backups, scheduled jobs and mailboxes: field names are the ones real cPanel hosts returned (Backup::list_backups, API 2 Cron::listcron, Email::list_pops, Fileman::list_files).
$B = 'https://server.example:2083'; $ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
$client = function () use ($B) { $r = new ReflectionClass(CpanelClient::class); $c = $r->newInstanceWithoutConstructor(); foreach (['prefix' => $B, 'port' => 2083, 'auth' => ['Cookie: s=1'], 'secret' => 'x'] as $k => $v) { $p = $r->getProperty($k); $p->setValue($c, $v); } return $c; };
$now = strtotime('2026-12-10 00:00:00 UTC'); $bad = [200, [], json_encode(['result' => ['status' => 0, 'errors' => ['not offered'], 'data' => null]])];
$cron = json_encode(['cpanelresult' => ['data' => [['minute' => '*/5', 'hour' => '*', 'day' => '*', 'month' => '*', 'weekday' => '*', 'command' => '/usr/bin/php /home/bob/run.php --token=SECRET'], ['count' => 2]]]]);
$api2 = fn ($m, $f) => "$B/json-api/cpanel?cpanel_jsonapi_apiversion=2&cpanel_jsonapi_module=$m&cpanel_jsonapi_func=$f";

test('backups: the host list plus backup-named folders in the home, with file count, size and age of the newest file', function () use ($B, $ok, $client, $now) {
    fakeWeb(["$B/execute/Backup/list_backups" => $ok([]), "$B/execute/Fileman/list_files?dir=%2Fhome%2Fbob&include_mime=0" => $ok([['file' => 'softaculous_backups', 'type' => 'dir'], ['file' => 'public_html', 'type' => 'dir']]),
        "$B/execute/Fileman/list_files?dir=%2Fhome%2Fbob%2Fsoftaculous_backups&include_mime=0" => $ok([['file' => 'a.tar.gz', 'type' => 'file', 'size' => 100, 'mtime' => $now - 3 * 86400], ['file' => 'b.tar.gz', 'type' => 'file', 'size' => 50, 'mtime' => $now - 9 * 86400]])]);
    $d = HostingAccountInfo::backups($client(), '/home/bob', $now); eq($d['full'], 0); eq($d['folders'], [['name' => 'softaculous_backups', 'files' => 2, 'bytes' => 150, 'newest_days' => 3]]);
});
test('cron keeps the schedule and the first word of the command only, never the arguments', function () use ($api2, $client, $cron) {
    fakeWeb([$api2('Cron', 'listcron') => [200, [], $cron]]);
    $d = HostingAccountInfo::cron($client()); eq($d['jobs'], [['when' => '*/5 * * * *', 'runs' => '/usr/bin/php']]); ok(!str_contains(json_encode($d), 'SECRET'));
});
test('mailboxes are counted per domain and the addresses are never kept', function () use ($B, $ok, $client) {
    fakeWeb(["$B/execute/Email/list_pops" => $ok([['email' => 'amy@shop.example'], ['email' => 'bo@shop.example'], ['email' => 'cy@blog.example'], ['email' => 'bob']])]);
    $d = HostingAccountInfo::email($client()); eq($d, ['offered' => true, 'total' => 4, 'domains' => ['blog.example' => 1, 'shop.example' => 2, 'unknown' => 1]]); ok(!str_contains(json_encode($d), 'amy'));
});
test('a function the host lacks says not offered instead of failing the whole read', function () use ($B, $api2, $bad, $client) {
    fakeWeb(["$B/execute/Email/list_pops" => $bad, $api2('Cron', 'listcron') => $bad]);
    eq(HostingAccountInfo::email($client())['offered'], false); eq(HostingAccountInfo::cron($client())['offered'], false);
});
