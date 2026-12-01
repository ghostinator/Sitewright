<?php
use Sitewright\Core\{CloudflareDns, CloudflareFixes, Config, Crypto, ResponseException};

// DNS records at Cloudflare: checked, previewed, applied on a press, refused when changed since, logged, undoable. Cloudflare is faked with a list of records.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
$Z = str_repeat('a', 32); $API = 'https://api.cloudflare.com/client/v4'; $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin'];
$recs = []; $n = 0; $calls = [];
$rid = fn (int $i) => md5('rec' . $i);
$seed = function (array $r) use (&$recs, &$n, $rid) { $n++; $recs[$rid($n)] = ['id' => $rid($n), 'ttl' => 1, 'proxied' => false, 'comment' => ''] + $r; return $rid($n); };
$reset = function () use ($db, &$recs, &$n, &$calls) {
    foreach (['sites', 'cloudflare_changes', 'audit_log', 'cloudflare_snapshot'] as $t) { $db->query("TRUNCATE sw_$t"); }
    Config::set('cloudflare', ['write_token' => 'cf_' . str_repeat('x', 40), 'skip_ips' => '', 'dmarc_rua' => []]); $recs = []; $n = 0; $calls = [];
    return (int)$db->insert('sites', ['name' => 'Shop', 'base_url' => 'https://shop.example', 'secret_enc' => '', 'sync_enabled' => 0]);
};
$web = function () use ($API, $Z, &$recs, &$n, &$calls, $rid) {
    $ok = fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['success' => true, 'errors' => [], 'result' => $r])];
    $pages = ["$API/zones?per_page=1&name=shop.example" => $ok([['id' => $Z, 'name' => 'shop.example']])];
    foreach (['shop.example', 'www.shop.example', 'new.shop.example', 'mail.shop.example', '_dmarc.shop.example'] as $nm) {
        $pages["$API/zones/$Z/dns_records?per_page=100&name=" . rawurlencode($nm)] = fn ($r) => $ok(array_values(array_filter($recs, fn ($x) => $x['name'] === $nm)));
    }
    $pages["$API/zones/$Z/dns_records"] = function ($r) use (&$recs, &$n, &$calls, $rid, $ok) { $b = json_decode($r['body'], true); $calls[] = 'POST ' . $b['name']; $n++; $recs[$rid($n)] = $b + ['id' => $rid($n), 'ttl' => 1, 'proxied' => false, 'comment' => '']; return $ok($recs[$rid($n)]); };
    for ($i = 1; $i <= 12; $i++) {
        $pages["$API/zones/$Z/dns_records/" . $rid($i)] = function ($r) use (&$recs, &$calls, $rid, $i, $ok) {
            $id = $rid($i); if (!isset($recs[$id])) { return [404, [], '{"success":false,"errors":[{"message":"not found"}]}']; }
            if ($r['method'] === 'PATCH') { $calls[] = 'PATCH ' . $recs[$id]['name']; $recs[$id] = json_decode($r['body'], true) + $recs[$id]; }
            if ($r['method'] === 'DELETE') { $calls[] = 'DELETE ' . $recs[$id]['name']; $gone = $recs[$id]; unset($recs[$id]); return $ok(['id' => $id]); }
            return $ok($recs[$id]);
        };
    }
    fakeWeb($pages);
};
$fail = function (callable $f): string { try { $f(); return ''; } catch (ResponseException $e) { return (string)$e->body; } };

test('build: names, types and values are checked; a proxied record is automatic; unknown types are refused', function () {
    $b = CloudflareDns::build(['type' => 'a', 'name' => 'new', 'content' => '192.0.2.5', 'proxied' => true, 'ttl' => 300], 'shop.example');
    eq([$b['type'], $b['name'], $b['ttl'], $b['proxied']], ['A', 'new.shop.example', 1, true]);
    eq(CloudflareDns::build(['type' => 'TXT', 'name' => '@', 'content' => 'hello'], 'shop.example')['name'], 'shop.example');
    eq(CloudflareDns::build(['type' => 'MX', 'name' => 'mail.shop.example.', 'content' => 'Mx.Host.Example.', 'priority' => 10], 'shop.example')['content'], 'mx.host.example');
    foreach ([['A', '999.1.1.1'], ['AAAA', '192.0.2.1'], ['CNAME', 'not a host'], ['TXT', ''], ['SRV', 'x'], ['MX', 'a.example']] as [$t, $c]) { throws(ResponseException::class, fn () => CloudflareDns::build(['type' => $t, 'name' => 'x', 'content' => $c], 'shop.example'), "$t $c"); }
    throws(ResponseException::class, fn () => CloudflareDns::build(['type' => 'CNAME', 'name' => '@', 'content' => 'other.example'], 'shop.example'));
    throws(ResponseException::class, fn () => CloudflareDns::build(['type' => 'A', 'name' => 'x', 'content' => '192.0.2.1', 'ttl' => 5], 'shop.example'));
    throws(ResponseException::class, fn () => CloudflareDns::build(['type' => 'A', 'name' => 'a b', 'content' => '192.0.2.1'], 'shop.example'));
});
test('add: a preview changes nothing; saving creates it, logs it, and undo removes it only while it is unchanged', function () use ($db, $reset, $web, $ed, &$recs, &$calls) {
    $id = $reset(); $web(); $in = ['type' => 'A', 'name' => 'new', 'content' => '192.0.2.5'];
    $p = CloudflareDns::edit($id, 'create', $in, true, $ed); eq($p['after']['name'], 'new.shop.example'); eq($recs, []); eq($calls, []);
    $r = CloudflareDns::edit($id, 'create', $in, false, $ed); ok(str_contains($r['message'], 'done')); eq(count($recs), 1); eq(array_values($recs)[0]['content'], '192.0.2.5');
    $c = $db->fetchOne('SELECT * FROM sw_cloudflare_changes'); eq([$c['fix'], $c['kind'], $c['username']], ['dns_create', 'dns', 'adm']); ok(str_contains((string)$db->fetchOne("SELECT detail FROM sw_audit_log WHERE action = 'cloudflare_change'")['detail'], 'new.shop.example'));
    $reply = CloudflareFixes::undo($id, (int)$c['id'], $ed); eq($recs, []); ok(str_contains($reply['message'], 'Undone'));
});
test('add: an exact duplicate, a CNAME clash and a second SPF record are refused', function () use ($reset, $web, $ed, $seed, $fail) {
    $id = $reset(); $seed(['type' => 'A', 'name' => 'new.shop.example', 'content' => '192.0.2.5']); $seed(['type' => 'TXT', 'name' => 'shop.example', 'content' => '"v=spf1 -all"']); $seed(['type' => 'A', 'name' => 'mail.shop.example', 'content' => '192.0.2.9']); $web();
    ok(str_contains($fail(fn () => CloudflareDns::edit($id, 'create', ['type' => 'A', 'name' => 'new', 'content' => '192.0.2.5'], true, $ed)), 'already exists'));
    ok(str_contains($fail(fn () => CloudflareDns::edit($id, 'create', ['type' => 'CNAME', 'name' => 'mail', 'content' => 'x.example'], true, $ed)), 'CNAME'));
    ok(str_contains($fail(fn () => CloudflareDns::edit($id, 'create', ['type' => 'TXT', 'name' => '@', 'content' => 'v=spf1 include:x.example -all'], true, $ed)), 'SPF'));
});
test('change: shows before and after, is refused when the record changed since it was shown, and undo goes back only while it still says what Sitewright wrote', function () use ($db, $reset, $web, $ed, $seed, $fail, &$recs) {
    $id = $reset(); $r1 = $seed(['type' => 'A', 'name' => 'www.shop.example', 'content' => '192.0.2.1']); $web();
    $shown = ['type' => 'A', 'name' => 'www.shop.example', 'content' => '192.0.2.1', 'ttl' => 1, 'proxied' => false, 'priority' => null, 'comment' => ''];
    $p = CloudflareDns::edit($id, 'update', ['id' => $r1, 'name' => 'www', 'content' => '192.0.2.2', 'proxied' => true, 'expect' => $shown], true, $ed);
    eq([$p['before']['content'], $p['after']['content'], $p['after']['proxied']], ['192.0.2.1', '192.0.2.2', true]); ok(count(array_filter($p['warnings'], fn ($w) => str_contains($w, 'proxy'))) > 0, 'proxy change is flagged');
    $recs[$r1]['content'] = '192.0.2.77';   // somebody changed it at Cloudflare
    ok(str_contains($fail(fn () => CloudflareDns::edit($id, 'update', ['id' => $r1, 'name' => 'www', 'content' => '192.0.2.2', 'expect' => $shown], false, $ed)), 'changed at Cloudflare'));
    eq($recs[$r1]['content'], '192.0.2.77', 'nothing was written');
    $recs[$r1]['content'] = '192.0.2.1';
    CloudflareDns::edit($id, 'update', ['id' => $r1, 'name' => 'www', 'content' => '192.0.2.2', 'expect' => $shown], false, $ed); eq($recs[$r1]['content'], '192.0.2.2');
    ok(str_contains($fail(fn () => CloudflareDns::edit($id, 'update', ['id' => $r1, 'name' => 'www', 'content' => '192.0.2.2'], false, $ed)), 'Nothing to change'));
    $c = $db->fetchOne('SELECT id FROM sw_cloudflare_changes ORDER BY id DESC LIMIT 1');
    $recs[$r1]['content'] = '192.0.2.99'; ok(str_contains($fail(fn () => CloudflareFixes::undo($id, (int)$c['id'], $ed)), 'changed at Cloudflare'));
    $recs[$r1]['content'] = '192.0.2.2'; CloudflareFixes::undo($id, (int)$c['id'], $ed); eq($recs[$r1]['content'], '192.0.2.1');
});
test('delete: the name must be typed back, the old record is kept, undo brings it back; other types are never touched', function () use ($db, $reset, $web, $ed, $seed, $fail, &$recs) {
    $id = $reset(); $r1 = $seed(['type' => 'MX', 'name' => 'shop.example', 'content' => 'mx.host.example', 'priority' => 10]); $r2 = $seed(['type' => 'NS', 'name' => 'sub.shop.example', 'content' => 'ns.example']); $web();
    $p = CloudflareDns::edit($id, 'delete', ['id' => $r1], true, $ed); ok(count(array_filter($p['warnings'], fn ($w) => str_contains($w, 'offline'))) > 0);
    ok(str_contains($fail(fn () => CloudflareDns::edit($id, 'delete', ['id' => $r1, 'confirm' => 'nope'], false, $ed)), 'type the record name')); eq(count($recs), 2);
    CloudflareDns::edit($id, 'delete', ['id' => $r1, 'confirm' => 'SHOP.example'], false, $ed); ok(!isset($recs[$r1]));
    $c = $db->fetchOne('SELECT * FROM sw_cloudflare_changes'); eq(json_decode($c['before_json'], true)['content'], 'mx.host.example');
    CloudflareFixes::undo($id, (int)$c['id'], $ed); $back = array_values(array_filter($recs, fn ($x) => $x['type'] === 'MX')); eq([count($back), $back[0]['priority']], [1, 10]);
    ok(str_contains($fail(fn () => CloudflareDns::edit($id, 'delete', ['id' => $r2, 'confirm' => 'sub.shop.example'], false, $ed)), 'does not change NS')); ok(isset($recs[$r2]));
});
test('without the token for changes nothing is attempted', function () use ($reset, $ed, $fail) {
    $id = $reset(); Config::set('cloudflare.write_token', ''); ok(str_contains($fail(fn () => CloudflareDns::edit($id, 'create', ['type' => 'A', 'name' => 'x', 'content' => '192.0.2.1'], false, $ed)), 'token'));
});
