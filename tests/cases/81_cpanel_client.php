<?php
use Sitewright\Core\{CpanelClient, CpanelException, HostingAccounts, Config, Crypto};

// The cPanel client: the right URL and header, refusals in plain sentences, the token never in a message. cPanel is faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234';
foreach (['hosting_accounts', 'sites', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); }
$id = HostingAccounts::save(['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK], null, $ed)['id']; $acct = ['id' => $id, 'host' => 'server.example', 'port' => 2083, 'username' => 'bob'];
$U = 'https://server.example:2083/execute/DomainInfo/domains_data';
$msg = function (callable $f): string { try { $f(); return ''; } catch (CpanelException $e) { return $e->getMessage(); } };
$ok = fn ($d) => [200, ['Content-Type' => 'application/json'], json_encode(['result' => ['status' => 1, 'data' => $d, 'errors' => null]])];

test('sends a GET with the cpanel authorization header and returns the result', function () use ($acct, $U, $ok, $TOK) {
    fakeWeb([$U => $ok(['main_domain' => ['domain' => 'a.example']])]); $r = CpanelClient::forAccount($acct)->call('DomainInfo', 'domains_data');
    eq($r['data']['main_domain']['domain'], 'a.example'); $c = $GLOBALS['__calls'][0]; eq($c['method'], 'GET'); ok(in_array('Authorization: cpanel bob:' . $TOK, $c['headers'], true));
    fakeWeb([$U . '?format=hash' => $ok([])]); CpanelClient::forAccount($acct)->call('DomainInfo', 'domains_data', ['format' => 'hash']); eq(count($GLOBALS['__calls']), 1);
});
test('a refused token, a cPanel error, a login page and a dead host are sentences without the token', function () use ($acct, $U, $msg, $TOK) {
    fakeWeb([$U => [401, [], 'denied']]); ok(str_contains($msg(fn () => CpanelClient::forAccount($acct)->call('DomainInfo', 'domains_data')), 'did not accept the token'));
    fakeWeb([$U => [200, [], json_encode(['result' => ['status' => 0, 'errors' => ['Permission denied ' . 'abcdEFGH1234abcdEFGH1234']]])]]); $m = $msg(fn () => CpanelClient::forAccount($acct)->call('DomainInfo', 'domains_data')); ok(str_contains($m, 'refused it') && !str_contains($m, $TOK), $m);
    fakeWeb([$U => [200, ['Content-Type' => 'text/html'], '<html>Login</html>']]); ok(str_contains($msg(fn () => CpanelClient::forAccount($acct)->call('DomainInfo', 'domains_data')), 'did not look like'));
    fakeWeb([$U => new Sitewright\Core\FetchException('Connection refused')]); $m = $msg(fn () => CpanelClient::forAccount($acct)->call('DomainInfo', 'domains_data')); ok(str_contains($m, 'Could not reach'));
    ok(str_contains($msg(fn () => CpanelClient::forAccount($acct)->call('Bad/Module', 'x')), 'valid'));
});
test('a redirect says the host is probably a website, naming where it went', function () use ($acct, $U, $msg) {
    fakeWeb([$U => [301, ['Location' => 'https://www.company.example/'], '']]); $m = $msg(fn () => CpanelClient::forAccount($acct)->call('DomainInfo', 'domains_data')); ok(str_contains($m, 'www.company.example') && str_contains($m, 'not the cPanel server'), $m);
});
