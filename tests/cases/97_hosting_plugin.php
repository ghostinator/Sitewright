<?php
use Sitewright\Core\{HostingAccounts, HostingPlugin, JobFailedException, Config, Crypto, SafeHttpClient};

// The plugin files put on a WordPress or Piwigo site through a hosting account: never over an existing plugin, every file read back and logged, a failed install taken away again, and a removal that refuses when anything changed.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234'; $R = '/home/bob/public_html';
HostingPlugin::$sessionKinds = ['cpanel'];
$fs = []; $failAfter = null; $writes = 0;   // $fs: path => file text, or null for a folder
/** One small fake host: folders and files in $fs, the cPanel calls Sitewright makes. */
$host = function () use (&$fs, &$failAfter, &$writes, $R) {
    $ok = fn ($d) => [200, [], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];
    $api2 = fn ($d) => [200, [], json_encode(['cpanelresult' => ['data' => [$d]]])];
    $transport = function (array $r) use (&$fs, &$failAfter, &$writes, $ok, $api2, $R): array {
        $u = parse_url($r['url']); parse_str($u['query'] ?? '', $q); $fn = basename($u['path']);
        if ($fn === 'domains_data') { return $ok(['main_domain' => ['domain' => 'shop.example', 'documentroot' => $R]]); }
        if ($fn === 'list_files') {
            $d = rtrim($q['dir'], '/'); if ($d !== $R && !array_key_exists($d, $fs)) { return [200, [], json_encode(['result' => ['status' => 0, 'data' => null, 'errors' => ['Directory does not exist']]])]; }
            $o = []; foreach ($fs as $p => $c) { if (dirname($p) === $d) { $o[] = ['file' => basename($p), 'type' => $c === null ? 'dir' : 'file']; } } return $ok($o);
        }
        if ($fn === 'get_file_content') { $p = $q['dir'] . '/' . $q['file']; return isset($fs[$p]) ? $ok(['content' => $fs[$p]]) : [200, [], json_encode(['result' => ['status' => 0, 'data' => null, 'errors' => ['The file does not exist']]])]; }
        if ($fn === 'save_file_content') { parse_str($r['body'], $b); if ($failAfter !== null && $writes >= $failAfter) { return [200, [], json_encode(['result' => ['status' => 0, 'data' => null, 'errors' => ['Disk quota exceeded']]])]; } $writes++; $fs[$b['dir'] . '/' . $b['file']] = $b['content']; return $ok(['filename' => $b['file']]); }
        if ($fn === 'cpanel') {
            if ($q['cpanel_jsonapi_func'] === 'mkdir') { $fs[$q['path'] . '/' . $q['name']] = null; return $api2(['result' => 1]); }
            if ($q['cpanel_jsonapi_func'] === 'fileop') { foreach (array_keys($fs) as $p) { if ($p === $q['sourcefiles'] || str_starts_with($p, $q['sourcefiles'] . '/')) { unset($fs[$p]); } } return $api2(['result' => 1]); }
        }
        return [404, [], 'not found'];
    };
    SafeHttpClient::setDefault(new SafeHttpClient(static fn (string $h): array => ['93.184.216.34'], static function (array $r) use ($transport): array { $p = $transport($r); return ['status' => $p[0], 'headers' => $p[1], 'body' => $p[2]]; }, Config::get('fetch')));
};
$setup = function (string $kind, bool $session = true) use ($db, $ed, $TOK, $host, &$fs, &$failAfter, &$writes, $R) {
    foreach (['hosting_accounts', 'hosting_changes', 'sites', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
    HostingPlugin::$sessionKinds = $session ? ['cpanel'] : ['none'];
    $acct = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id'];
    $site = (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]); HostingAccounts::link($site, $acct, $ed);
    $fs = $kind === 'WordPress' ? ["$R/wp-content" => null, "$R/wp-content/plugins" => null, "$R/wp-includes" => null, "$R/index.php" => '<?php', "$R/wp-config.php" => '<?php'] : ["$R/plugins" => null, "$R/identification.php" => '<?php', "$R/picture.php" => '<?php', "$R/index.php" => '<?php'];
    $failAfter = null; $writes = 0; $host();
    return $site;
};

test('a WordPress site gets its one plugin file, logged, and the answer says what is left for the owner', function () use ($setup, $db, $ed, &$fs, $R) {
    $s = $setup('WordPress'); $c = HostingPlugin::check($s); ok($c['can_install']); eq($c['kind'], 'WordPress'); eq($c['files'], 1);
    $r = HostingPlugin::install($s, $ed); eq($r['files'], 1); ok(str_contains($r['message'], 'activate')); ok(isset($fs["$R/wp-content/plugins/sitewright-agent/sitewright-agent.php"]));
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_hosting_changes')['n'], 1); $c = HostingPlugin::check($s); ok($c['installed'] && $c['can_remove'] && !$c['can_install']);
});
test('a Piwigo site gets the whole folder with its include folder', function () use ($setup, $ed, &$fs, $R) {
    $s = $setup('Piwigo'); $r = HostingPlugin::install($s, $ed); ok($r['files'] >= 15); ok(array_key_exists("$R/plugins/sitewright/include", $fs)); ok(isset($fs["$R/plugins/sitewright/main.inc.php"], $fs["$R/plugins/sitewright/include/Api.php"]));
});
test('nothing is written over an existing Sitewright plugin, even one named differently', function () use ($setup, $ed, &$fs, &$writes, $R) {
    $s = $setup('WordPress'); $fs["$R/wp-content/plugins/sitewright-agent-1.6.0"] = null;
    try { HostingPlugin::install($s, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'already')); } eq($writes, 0);
    $s = $setup('WordPress'); $fs["$R/wp-content/mu-plugins"] = null; $fs["$R/wp-content/mu-plugins/sitewright-agent.php"] = 'x';
    try { HostingPlugin::install($s, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'mu-plugins')); } eq($writes, 0);
});
test('a token account and a site that is not WordPress or Piwigo are not offered an install', function () use ($setup, $ed, &$fs, $R) {
    $s = $setup('WordPress', false); $c = HostingPlugin::check($s); ok(!$c['can_install'] && str_contains($c['reason'], 'taken back'));
    try { HostingPlugin::install($s, $ed); ok(false); } catch (JobFailedException $e) { ok(true); }
    $s = $setup('WordPress'); $fs = ["$R/index.html" => 'hi']; $c = HostingPlugin::check($s); ok(!$c['can_install'] && str_contains($c['reason'], 'not WordPress or Piwigo'));
});
test('a failed install takes the half-written folder away and clears the log', function () use ($setup, $db, $ed, &$fs, &$failAfter, $R) {
    $s = $setup('Piwigo'); $failAfter = 8;
    try { HostingPlugin::install($s, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'trash') && str_contains($e->getMessage(), 'Disk quota')); }
    ok(!array_key_exists("$R/plugins/sitewright", $fs)); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_hosting_changes WHERE undone_at IS NULL')['n'], 0);
});
test('removal trashes the folder; it is refused after a hand edit or an extra file', function () use ($setup, $db, $ed, &$fs, $R) {
    $s = $setup('Piwigo'); HostingPlugin::install($s, $ed); $fs["$R/plugins/sitewright/main.inc.php"] .= ' // edited';
    try { HostingPlugin::remove($s, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'changed on the host')); } ok(isset($fs["$R/plugins/sitewright/api.php"]));
    $s = $setup('Piwigo'); HostingPlugin::install($s, $ed); $fs["$R/plugins/sitewright/config.php"] = 'mine';
    try { HostingPlugin::remove($s, $ed); ok(false); } catch (JobFailedException $e) { ok(str_contains($e->getMessage(), 'did not put it there')); } ok(isset($fs["$R/plugins/sitewright/config.php"]));
    unset($fs["$R/plugins/sitewright/config.php"]); $r = HostingPlugin::remove($s, $ed); ok(str_contains($r['message'], 'trash')); ok(!array_key_exists("$R/plugins/sitewright", $fs));
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_hosting_changes WHERE undone_at IS NULL')['n'], 0); ok(HostingPlugin::check($s)['can_install']);
});
