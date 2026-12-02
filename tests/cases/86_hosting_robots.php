<?php
use Sitewright\Core\{HostingAccounts, HostingFiles, RobotsManager, JobFailedException, Config, Crypto};

// Publishing robots.txt through a hosting account: written with a POST, read back, old file kept, undone only while unchanged. cPanel is faked with a map of files.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234';
$files = []; $writes = []; $ignoreWrites = false; $trashed = false; $B = 'https://server.example:2083/execute';
$setup = function () use ($db, $ed, $TOK, &$files, &$writes, &$ignoreWrites, &$trashed, $B) {
    foreach (['hosting_accounts', 'hosting_changes', 'sites', 'site_robots', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    $site = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($site, $acct, $ed);
    $files = []; $writes = []; $ignoreWrites = false; $trashed = false;
    $ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
    fakeWeb([
        "$B/DomainInfo/domains_data" => $ok(['main_domain' => ['domain' => 'shop.example', 'documentroot' => '/home/bob/public_html']]),
        "$B/Fileman/get_file_content?" . http_build_query(['dir' => '/home/bob/public_html', 'file' => 'robots.txt']) => function () use (&$files, $ok) { return isset($files['robots.txt']) ? $ok(['content' => $files['robots.txt']]) : [200, [], json_encode(['result' => ['status' => 0, 'errors' => ['The file “/home/bob/public_html/robots.txt” does not exist for the account.']]])]; },
        "$B/Fileman/save_file_content" => function ($r) use (&$files, &$writes, &$ignoreWrites, $ok) { parse_str($r['body'], $b); $writes[] = ['method' => $r['method'], 'url' => $r['url'], 'b' => $b]; if (!$ignoreWrites) { $files[$b['file']] = $b['content']; } return $ok(['filename' => $b['file']]); },
        'https://server.example:2083/json-api/cpanel?' . http_build_query(['cpanel_jsonapi_apiversion' => 2, 'cpanel_jsonapi_module' => 'Fileman', 'cpanel_jsonapi_func' => 'fileop', 'op' => 'trash', 'sourcefiles' => '/home/bob/public_html/robots.txt', 'doubledecode' => 0]) => function () use (&$files, &$trashed) { unset($files['robots.txt']); $trashed = true; return [200, [], json_encode(['cpanelresult' => ['apiversion' => 2, 'func' => 'fileop', 'data' => [['result' => 1, 'src' => '/home/bob/public_html/robots.txt']], 'event' => ['result' => 1]]])]; },
        'https://shop.example/robots.txt' => [200, [], 'User-agent: *'],
    ]);
    return [$site, $acct];
};

test('a site tied to a cPanel or Spaceship account can be written to; an untied site cannot', function () use ($setup, $db) {
    [$site] = $setup(); ok(in_array('hosting', RobotsManager::view($site)['can_apply'], true));
    $other = (int)$db->insert('sites', ['name' => 'Free', 'base_url' => 'https://free.example', 'secret_enc' => '', 'sync_enabled' => 0]); ok(!in_array('hosting', RobotsManager::view($other)['can_apply'], true));
    try { RobotsManager::apply($other, 'hosting', false, ['id' => 5, 'username' => 'adm']); ok(false); } catch (JobFailedException $e) { ok(true); }
});
test('publishing a new file: sent with a POST body, read back, logged, and the file is the generated text', function () use ($setup, $db, $ed, &$files, &$writes) {
    [$site] = $setup(); $r = RobotsManager::apply($site, 'hosting', false, $ed); ok(str_contains($r['message'], '/home/bob/public_html'));
    eq(count($writes), 1); eq($writes[0]['method'], 'POST'); ok(!str_contains($writes[0]['url'], 'content='), 'the content is not in the address'); eq([$writes[0]['b']['dir'], $writes[0]['b']['file']], ['/home/bob/public_html', 'robots.txt']);
    ok(str_contains($files['robots.txt'], 'User-agent: *') && str_contains($files['robots.txt'], 'managed with Sitewright'));
    $c = $db->fetchOne('SELECT * FROM sw_hosting_changes'); eq([(int)$c['before_existed'], $c['username'], $c['path']], [0, 'adm', '/home/bob/public_html/robots.txt']); ok(str_contains((string)$db->fetchOne("SELECT detail FROM sw_audit_log WHERE action = 'hosting_write'")['detail'], 'new file'));
    eq(RobotsManager::view($site)['applied']['method'], 'hosting');
});
test('undo puts the earlier file back, or moves the file to the trash when there was none, and is refused after the file changed', function () use ($setup, $ed, &$files, &$trashed) {
    [$site] = $setup(); $files['robots.txt'] = "User-agent: *\nDisallow: /old/\n"; RobotsManager::apply($site, 'hosting', false, $ed); ok($files['robots.txt'] !== "User-agent: *\nDisallow: /old/\n");
    $r = RobotsManager::revert($site, $ed); eq($files['robots.txt'], "User-agent: *\nDisallow: /old/\n"); ok(str_contains($r['message'], 'earlier'));
    [$site] = $setup(); RobotsManager::apply($site, 'hosting', false, $ed); $r = RobotsManager::revert($site, $ed); ok(!isset($files['robots.txt']) && $trashed, 'removed, not emptied'); ok(str_contains($r['message'], 'trash'));
    [$site] = $setup(); RobotsManager::apply($site, 'hosting', false, $ed); $files['robots.txt'] .= "# edited by hand\n";
    try { RobotsManager::revert($site, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'changed on the host')); } ok(str_contains($files['robots.txt'], 'edited by hand'), 'left alone');
});
test('block mode keeps the rest of the file on the host; a write the host does not keep is reported', function () use ($setup, $ed, &$files, &$ignoreWrites) {
    [$site] = $setup(); RobotsManager::saveOptions($site, ['mode' => 'block']); $files['robots.txt'] = "User-agent: Special\nDisallow: /secret/\n";
    RobotsManager::apply($site, 'hosting', false, $ed); ok(str_contains($files['robots.txt'], 'Disallow: /secret/') && str_contains($files['robots.txt'], '>>> Sitewright'), $files['robots.txt']);
    RobotsManager::saveOptions($site, ['mode' => 'block', 'block_paths' => ['/changed/']]); $ignoreWrites = true; try { RobotsManager::apply($site, 'hosting', false, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'does not say what was written')); }
});
