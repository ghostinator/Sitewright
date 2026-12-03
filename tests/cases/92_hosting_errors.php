<?php
use Sitewright\Core\{HostingAccounts, HostingFacts, HostingErrors, HostingRaw, Config, Crypto, HostingController};

// The PHP error log from a host: grouped summary, a raw copy kept (emails removed, expiring), a readable parsed view. Log lines follow what PHP writes to error_log.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234'; $B = 'https://server.example:2083/execute';
foreach (['userChecked' => true, 'user' => ['id' => 5, 'username' => 'adm', 'role' => 'admin']] as $k => $v) { $p = new ReflectionProperty(Sitewright\Core\Auth::class, $k); $p->setValue(null, $v); }
$ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
$LOG = "[02-Dec-2026 10:00:01 UTC] PHP Warning:  Undefined variable \$x in /h/a/wp-content/p.php on line 12\n[02-Dec-2026 10:05:00 UTC] PHP Warning:  Undefined variable \$x in /h/a/wp-content/p.php on line 12\n"
    . "[02-Dec-2026 11:00:00 UTC] PHP Fatal error:  Uncaught Exception: boom bob@example.com in /h/a/lib.php:7\nStack trace:\n#0 {main}\n  thrown in /h/a/lib.php on line 7\n[02-Dec-2026 12:00:00 UTC] WordPress database error Table missing\n";
$listing = [['file' => 'error_log', 'type' => 'file', 'size' => '999'], ['file' => 'index.php', 'type' => 'file', 'size' => '5']]; $content = $LOG;
$setup = function () use ($db, $ed, $TOK, $B, $ok, &$listing, &$content, $LOG) {
    $listing = [['file' => 'error_log', 'type' => 'file', 'size' => '999'], ['file' => 'index.php', 'type' => 'file', 'size' => '5']]; $content = $LOG;
    foreach (['hosting_accounts', 'sites', 'site_hosting_facts', 'site_hosting_raw', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    $s = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($s, $acct, $ed);
    fakeWeb(["$B/DomainInfo/domains_data" => $ok(['main_domain' => ['domain' => 'shop.example', 'documentroot' => '/h/a']]), "$B/Fileman/list_files?dir=%2Fh%2Fa&include_mime=0" => function () use ($ok, &$listing) { return $ok($listing); },
        "$B/Fileman/get_file_content?dir=%2Fh%2Fa&file=error_log" => function () use ($ok, &$content) { return $ok(['content' => $content]); },
        'https://server.example:2083/json-api/cpanel?' . http_build_query(['cpanel_jsonapi_apiversion' => 2, 'cpanel_jsonapi_module' => 'Fileman', 'cpanel_jsonapi_func' => 'viewfile', 'dir' => '/h/a', 'file' => 'error_log']) => function () use (&$content) { return [200, [], json_encode(['cpanelresult' => ['data' => [['contents' => $content]]]])]; }]);
    return $s;
};

test('grouped summary: repeats counted, levels, relative file, last seen, and the log read is kept', function () use ($setup) {
    $s = $setup(); $d = HostingFacts::read($s, 'errors')['data'];
    eq([$d['found'], $d['entries'], $d['levels']['Warning'], $d['levels']['Fatal error'], $d['levels']['Other']], [true, 4, 2, 1, 1]);
    eq([$d['top'][0]['count'], $d['top'][0]['file'], $d['top'][0]['line'], $d['top'][0]['last']], [2, 'wp-content/p.php', 12, '2026-12-02 10:05:00']); eq($d['first'], '2026-12-02 10:00:01');
});
test('the raw copy is kept without email addresses, and a stack trace belongs to its entry', function () use ($setup) {
    $s = $setup(); HostingFacts::read($s, 'errors'); $r = HostingRaw::get($s, 'errors'); ok($r !== null && !str_contains($r['text'], 'bob@example.com') && str_contains($r['text'], '[email removed]'));
    $e = HostingErrors::parse($r['text']); eq(count($e), 4); ok(str_contains($e[2]['detail'], 'Stack trace')); eq([$e[2]['file'], $e[2]['line']], ['/h/a/lib.php', 7]);
});
test('the readable view is newest first and filters by level and text', function () use ($setup) {
    $s = $setup(); HostingFacts::read($s, 'errors'); $t = HostingRaw::get($s, 'errors')['text'];
    $v = HostingErrors::view($t); eq([$v['total'], $v['rows'][0]['level']], [4, 'Other']);
    eq(HostingErrors::view($t, 'warning')['total'], 2); eq(HostingErrors::view($t, '', 'boom')['total'], 1); eq(HostingErrors::view($t, '', 'nothing like this')['total'], 0);
});
test('no error_log means none found, and a log over 25 MB is not read and says so', function () use ($setup, &$listing) {
    $s = $setup(); $listing = [['file' => 'index.php', 'type' => 'file', 'size' => '5']]; $d = HostingFacts::read($s, 'errors')['data']; eq($d['found'], false); eq(HostingRaw::get($s, 'errors'), null);
    $listing = [['file' => 'error_log', 'type' => 'file', 'size' => (string)(30 * 1048576)]]; $d = HostingFacts::read($s, 'errors')['data']; eq([$d['found'], $d['too_big']], [true, true]); eq(HostingRaw::get($s, 'errors'), null);
});
test('raw copies older than the retention setting are deleted, newer ones stay', function () use ($setup, $db) {
    $s = $setup(); HostingFacts::read($s, 'errors'); Config::set('hosting.raw_days', 30);
    $db->query("UPDATE sw_site_hosting_raw SET taken_at = :t", ['t' => gmdate('Y-m-d H:i:s', time() - 29 * 86400)]); eq(HostingRaw::purge(), 0);
    $db->query("UPDATE sw_site_hosting_raw SET taken_at = :t", ['t' => gmdate('Y-m-d H:i:s', time() - 31 * 86400)]); eq(HostingRaw::purge(), 1); eq(HostingRaw::get($s, 'errors'), null);
});
test('the view and the download refuse when nothing has been read, and the download is audited', function () use ($setup, $db) {
    $s = $setup(); $r = call(HostingController::class, 'rawView', [], ['id' => (string)$s, 'kind' => 'errors']); eq($r['status'], 404);
    HostingFacts::read($s, 'errors'); $r = call(HostingController::class, 'rawDownload', [], ['id' => (string)$s, 'kind' => 'errors']); eq($r['status'], 200); ok(str_contains($r['body'], 'Undefined variable'));
    eq((int)$db->fetchOne("SELECT COUNT(*) c FROM sw_audit_log WHERE action = 'hosting_raw_download'")['c'], 1);
    $r = call(HostingController::class, 'rawDownload', [], ['id' => (string)$s, 'kind' => 'logs']); eq($r['status'], 404);
});

test('a log over 5 MB is summarised whole and its raw copy keeps the newest part from a whole line', function () use ($setup, &$content, &$listing) {
    $s = $setup(); $line = "[02-Dec-2026 10:00:01 UTC] PHP Warning:  Undefined variable \$x in /h/a/p.php on line 12\n"; $content = str_repeat($line, (int)(6 * 1048576 / strlen($line)));
    $listing = [['file' => 'error_log', 'type' => 'file', 'size' => (string)strlen($content)]]; $d = HostingFacts::read($s, 'errors')['data'];
    ok($d['found'] && empty($d['too_big'])); eq($d['entries'], (int)(6 * 1048576 / strlen($line))); eq($d['kept_bytes'], \Sitewright\Core\HostingRaw::MAX_BYTES);
    $r = HostingRaw::get($s, 'errors'); ok($r['bytes'] <= \Sitewright\Core\HostingRaw::MAX_BYTES && str_starts_with($r['text'], '[02-Dec-2026'));
});
