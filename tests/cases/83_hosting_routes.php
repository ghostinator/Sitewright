<?php
use Sitewright\Core\{HostingAccounts, HostingController, Config, Crypto};

// The Hosting routes are for administrators only, and no answer carries the token. cPanel is faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $TOK = 'abcdEFGH1234abcdEFGH1234';
foreach (['hosting_accounts', 'sites', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
foreach (['userChecked' => true, 'user' => ['id' => 5, 'username' => 'adm', 'role' => 'admin']] as $k => $v) { $p = new ReflectionProperty(Sitewright\Core\Auth::class, $k); $p->setValue(null, $v); }   // the signed-in administrator, without a session

test('every hosting route is administrators only', function () {
    $routes = require __DIR__ . '/../../config/routes.php'; $mine = array_values(array_filter($routes, fn ($r) => str_contains($r[1], '/hosting')));
    eq(count($mine), 18); foreach ($mine as $r) { eq($r[3]['role'], 'admin'); }
});
test('add, list, test, tie, status and delete through the controller never show the token', function () use ($db, $TOK) {
    $add = call(HostingController::class, 'save', ['body' => ['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK]]); $id = $add['json']['data']['id']; ok($id > 0);
    $s = (int)$db->insert('sites', ['name' => 'S', 'base_url' => 'https://main.example', 'secret_enc' => '', 'sync_enabled' => 0]);
    eq(call(HostingController::class, 'link', ['body' => ['account_id' => $id]], ['id' => (string)$s])['json']['message'], 'Tied');
    fakeWeb(['https://server.example:2083/execute/DomainInfo/domains_data' => [200, [], json_encode(['result' => ['status' => 1, 'data' => ['main_domain' => ['domain' => 'main.example', 'documentroot' => '/home/bob/public_html']], 'errors' => null]])]]);
    $t = call(HostingController::class, 'test', [], ['id' => (string)$id]); ok($t['json']['data']['ok']);
    $st = call(HostingController::class, 'status', [], ['id' => (string)$s]); eq($st['json']['data']['docroot'], '/home/bob/public_html');
    $all = json_encode([call(HostingController::class, 'index')['json'], $add['json'], $t['json'], $st['json']]); ok(!str_contains($all, $TOK) && !str_contains($all, 'secret_enc'));
    eq(call(HostingController::class, 'delete', [], ['id' => (string)$id])['status'], 409);
    call(HostingController::class, 'link', ['body' => ['account_id' => null]], ['id' => (string)$s]); eq(call(HostingController::class, 'delete', [], ['id' => (string)$id])['json']['message'], 'Account deleted');
});
