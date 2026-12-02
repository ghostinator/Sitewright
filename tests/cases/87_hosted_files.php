<?php
use Sitewright\Core\{HostingAccounts, HostedFiles, JobFailedException, Config, Crypto};

// llms.txt and security.txt through a hosting account: same safety as robots.txt (stale-edit refusal, read-back, change log, undo); security.txt goes in a .well-known folder that is made when missing.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234';
$files = []; $writes = []; $made = false; $B = 'https://server.example:2083/execute'; $R = '/home/bob/public_html';
$setup = function () use ($db, $ed, $TOK, &$files, &$writes, &$made, $B, $R) {
    foreach (['hosting_accounts', 'hosting_changes', 'sites', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    $site = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($site, $acct, $ed);
    $files = []; $writes = []; $made = false;
    $ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
    $get = function (string $dir, string $file, string $key) use (&$files, $ok, $B) { return ["$B/Fileman/get_file_content?" . http_build_query(['dir' => $dir, 'file' => $file]) => function () use (&$files, $ok, $key) { return isset($files[$key]) ? $ok(['content' => $files[$key]]) : [200, [], json_encode(['result' => ['status' => 0, 'data' => null, 'errors' => ['The file does not exist for the account.']]])]; }]; };
    $trash = function (string $path, string $key) use (&$files) { return ['https://server.example:2083/json-api/cpanel?' . http_build_query(['cpanel_jsonapi_apiversion' => 2, 'cpanel_jsonapi_module' => 'Fileman', 'cpanel_jsonapi_func' => 'fileop', 'op' => 'trash', 'sourcefiles' => $path, 'doubledecode' => 0]) => function () use (&$files, $key) { unset($files[$key]); return [200, [], json_encode(['cpanelresult' => ['apiversion' => 2, 'func' => 'fileop', 'data' => [['result' => 1]], 'event' => ['result' => 1]]])]; }]; };
    fakeWeb(array_merge([
        "$B/DomainInfo/domains_data" => $ok(['main_domain' => ['domain' => 'shop.example', 'documentroot' => $R]]),
        "$B/Fileman/list_files?" . http_build_query(['dir' => $R, 'types' => 'dir']) => function () use (&$made, $ok) { return $ok($made ? [['file' => '.well-known']] : [['file' => 'wp-content']]); },
        "$B/Fileman/save_file_content" => function ($r) use (&$files, &$writes, $ok) { parse_str($r['body'], $b); $writes[] = $b; $files[$b['dir'] === '/home/bob/public_html' ? $b['file'] : '.well-known/' . $b['file']] = $b['content']; return $ok(['filename' => $b['file']]); },
        'https://server.example:2083/json-api/cpanel?' . http_build_query(['cpanel_jsonapi_apiversion' => 2, 'cpanel_jsonapi_module' => 'Fileman', 'cpanel_jsonapi_func' => 'mkdir', 'path' => $R, 'name' => '.well-known', 'permissions' => '0755']) => function () use (&$made) { $made = true; return [200, [], json_encode(['cpanelresult' => ['apiversion' => 2, 'func' => 'mkdir', 'data' => [['result' => 1]], 'event' => ['result' => 1]]])]; },
    ], $get($R, 'llms.txt', 'llms.txt'), $get("$R/.well-known", 'security.txt', '.well-known/security.txt'), $trash("$R/llms.txt", 'llms.txt'), $trash("$R/.well-known/security.txt", '.well-known/security.txt')));
    return $site;
};

test('view offers a starting text with the site name and its own address', function () use ($setup) {
    $s = $setup(); $v = HostedFiles::view($s, 'llms'); eq($v['exists'], false); ok(str_contains($v['suggested'], '# Shop') && str_contains($v['suggested'], 'https://shop.example/sitemap.xml'));
    $v = HostedFiles::view($s, 'security'); ok(str_contains($v['suggested'], 'Contact: mailto:security@shop.example') && str_contains($v['suggested'], 'Expires: '));
    try { HostedFiles::view($s, 'nope'); ok(false); } catch (JobFailedException $e) { ok(true); }
});
test('llms.txt is written with a POST, read back and logged; same text again writes nothing', function () use ($setup, $db, $ed, &$files, &$writes) {
    $s = $setup(); $r = HostedFiles::save($s, 'llms', "# Shop\n\n> A shop.\n", null, $ed); ok($r['written']); eq(count($writes), 1); eq($files['llms.txt'], "# Shop\n\n> A shop.\n");
    eq($db->fetchOne('SELECT path FROM sw_hosting_changes')['path'], '/home/bob/public_html/llms.txt');
    $r = HostedFiles::save($s, 'llms', "# Shop\n\n> A shop.\n", "# Shop\n\n> A shop.\n", $ed); ok(!$r['written']); eq(count($writes), 1);
});
test('a file changed since the page showed it is refused', function () use ($setup, $ed, &$files) {
    $s = $setup(); $files['llms.txt'] = 'edited on the host';
    try { HostedFiles::save($s, 'llms', 'new text', null, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'changed on the host')); } eq($files['llms.txt'], 'edited on the host');
    ok(HostedFiles::save($s, 'llms', 'new text', 'edited on the host', $ed)['written']);
});
test('security.txt needs a Contact line, makes the .well-known folder, and goes in it', function () use ($setup, $ed, &$files, &$writes, &$made) {
    $s = $setup(); try { HostedFiles::save($s, 'security', "Expires: 2030-01-01T00:00:00Z\n", null, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'Contact')); } ok(!$made);
    $r = HostedFiles::save($s, 'security', "Contact: mailto:a@shop.example\n", null, $ed); ok($r['written'] && $made); eq($writes[0]['dir'], '/home/bob/public_html/.well-known'); ok(isset($files['.well-known/security.txt']));
});
test('undo moves a file Sitewright created to the trash, and is refused after a hand edit', function () use ($setup, $ed, &$files) {
    $s = $setup(); HostedFiles::save($s, 'security', "Contact: mailto:a@shop.example\n", null, $ed); ok(HostedFiles::view($s, 'security')['can_undo']);
    ok(str_contains(HostedFiles::undo($s, 'security', $ed), 'trash')); ok(!isset($files['.well-known/security.txt']));
    $s = $setup(); HostedFiles::save($s, 'llms', 'v1', null, $ed); $files['llms.txt'] .= ' by hand';
    try { HostedFiles::undo($s, 'llms', $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'changed on the host')); }
});
