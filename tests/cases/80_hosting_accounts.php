<?php
use Sitewright\Core\{HostingAccounts, Config, Crypto, ResponseException};

// Hosting accounts: validated, token encrypted and never listed, several sites can share one, deletion needs them untied.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'abcdEFGH1234abcdEFGH1234';
$reset = function () use ($db) { foreach (['hosting_accounts', 'sites', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); } };
$site = fn (string $n) => (int)$db->insert('sites', ['name' => $n, 'base_url' => 'https://' . $n . '.example', 'secret_enc' => '', 'sync_enabled' => 0]);
$fail = function (callable $f): string { try { $f(); return ''; } catch (ResponseException $e) { return (string)$e->body; } };
$good = ['name' => 'Main', 'host' => 'server.example', 'username' => 'bob', 'token' => $TOK];

test('save refuses a bad host, a bad token and a bad port; a token is needed on add', function () use ($reset, $ed, $fail, $good, $TOK) {
    $reset();
    foreach ([['host', 'ftp://server.example'], ['host', 'server.example/path'], ['host', '10.0.0.5'], ['host', 'localhost'], ['token', 'short'], ['token', 'has space has space 1234'], ['port', 22], ['username', 'a b']] as [$k, $v]) { ok($fail(fn () => HostingAccounts::save([$k => $v] + $good, null, $ed)) !== '', "$k $v refused"); }
    ok($fail(fn () => HostingAccounts::save(['token' => ''] + $good, null, $ed)) !== '');
    ok(HostingAccounts::save($good, null, $ed)['id'] > 0);
});
test('the token is stored encrypted, never listed, and an edit with no token keeps it', function () use ($db, $reset, $ed, $good, $TOK) {
    $reset(); $id = HostingAccounts::save($good, null, $ed)['id'];
    $raw = $db->fetchOne('SELECT secret_enc FROM sw_hosting_accounts')['secret_enc']; ok($raw !== '' && !str_contains($raw, $TOK)); eq(HostingAccounts::token($id), $TOK);
    $json = json_encode(HostingAccounts::list()); ok(!str_contains($json, $TOK) && !str_contains($json, $raw) && !str_contains($json, 'secret')); ok(str_contains($json, 'has_token')); eq(HostingAccounts::list()[0]['token_hint'], '24 characters, ends …1234');
    HostingAccounts::save(['name' => 'Renamed', 'token' => ''] + $good, $id, $ed); eq(HostingAccounts::token($id), $TOK); eq(HostingAccounts::list()[0]['name'], 'Renamed');
    HostingAccounts::save(['token' => 'NEWtoken1234567890XYZ'] + $good, $id, $ed); eq(HostingAccounts::token($id), 'NEWtoken1234567890XYZ');
    ok(!str_contains((string)json_encode($db->fetchAll('SELECT detail FROM sw_audit_log')), $TOK), 'no secret in the audit log');
});
test('the same host and user cannot be added twice', function () use ($reset, $ed, $fail, $good) {
    $reset(); HostingAccounts::save($good, null, $ed); ok(str_contains($fail(fn () => HostingAccounts::save($good, null, $ed)), 'already added'));
    ok(HostingAccounts::save(['username' => 'other'] + $good, null, $ed)['id'] > 0);
});
test('several sites can be tied to one account; delete is refused until they are untied', function () use ($reset, $ed, $fail, $good, $site) {
    $reset(); $id = HostingAccounts::save($good, null, $ed)['id']; $a = $site('one'); $b = $site('two');
    HostingAccounts::link($a, $id, $ed); HostingAccounts::link($b, $id, $ed);
    eq(array_column(HostingAccounts::list()[0]['sites'], 'name'), ['one', 'two']); eq(HostingAccounts::forSite($b)['id'], $id); ok(!array_key_exists('secret_enc', HostingAccounts::forSite($b)));
    ok(str_contains($fail(fn () => HostingAccounts::delete($id, $ed)), 'Untie'));
    HostingAccounts::link($a, null, $ed); HostingAccounts::link($b, null, $ed); eq(HostingAccounts::forSite($a), null); HostingAccounts::delete($id, $ed); eq(HostingAccounts::list(), []);
});
test('a pasted address is reduced to its host and port', function () use ($db, $reset, $ed, $good) {
    $reset(); HostingAccounts::save(['host' => 'https://Server.example:2083/cpsess1/frontend'] + $good, null, $ed); $r = $db->fetchOne('SELECT host, port FROM sw_hosting_accounts'); eq([$r['host'], (int)$r['port']], ['server.example', 2083]);
});
