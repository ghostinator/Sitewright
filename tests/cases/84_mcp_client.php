<?php
use Sitewright\Core\{HostingAccounts, HostingStatus, McpClient, CpanelException, Config, Crypto};

// A host's MCP service (Spaceship shared hosting): connect with the access token, list the tools it offers, never leak the token. The host is faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'tok-ABCDEFGH-1234567890-xyz';
$reset = function () use ($db) { foreach (['hosting_accounts', 'sites', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); } };
$URL = 'https://mcp.host.example/shared/abc';
$add = fn () => HostingAccounts::save(['kind' => 'mcp', 'name' => 'Space', 'endpoint' => $URL, 'token' => $TOK], null, $ed)['id'];
$json = fn ($x, array $h = []) => [200, ['Content-Type' => 'application/json'] + $h, json_encode($x)];
$server = function (bool $sse = false, ?array $tools = null) use ($URL, $json, &$seen) {
    $seen = [];
    $tools ??= [['name' => 'file_read', 'description' => 'Read a file'], ['name' => 'error_log', 'description' => 'Read the error log']];
    fakeWeb([$URL => function ($r) use ($json, $sse, $tools, &$seen) {
        $b = json_decode($r['body'], true); $seen[] = [$b['method'], $r['headers']];
        if ($b['method'] === 'initialize') { return $json(['jsonrpc' => '2.0', 'id' => $b['id'], 'result' => ['protocolVersion' => '2025-03-26', 'capabilities' => []]], ['Mcp-Session-Id' => 'sess-1']); }
        if ($b['method'] === 'notifications/initialized') { return [202, [], '']; }
        $res = ['jsonrpc' => '2.0', 'id' => $b['id'], 'result' => ['tools' => $tools]];
        return $sse ? [200, ['Content-Type' => 'text/event-stream'], "event: message\ndata: " . json_encode($res) . "\n\n"] : $json($res);
    }]);
};

test('an MCP account is saved with its address, the token encrypted and not listed; the address must be https and public', function () use ($db, $reset, $ed, $add, $TOK, $URL) {
    $reset(); $id = $add(); $row = $db->fetchOne('SELECT kind, endpoint, host, port FROM sw_hosting_accounts'); eq([$row['kind'], $row['endpoint'], $row['host'], (int)$row['port']], ['mcp', $URL, 'mcp.host.example', 443]);
    eq(HostingAccounts::token($id), $TOK); ok(!str_contains(json_encode(HostingAccounts::list()), $TOK));
    foreach (['http://mcp.host.example/x', 'https://10.0.0.1/x', 'https://user:p@mcp.host.example/x', 'mcp.host.example', 'https://mcp.host.example:22/x'] as $bad) {
        try { HostingAccounts::save(['kind' => 'mcp', 'name' => 'x', 'endpoint' => $bad, 'token' => $TOK], null, $ed); ok(false, $bad); } catch (Sitewright\Core\ResponseException $e) { ok(true); }
    }
});
test('the test connects, starts a session, lists the tools and stores them; plain JSON and event-stream answers both work', function () use ($db, $reset, $add, $server, $TOK, &$seen) {
    foreach ([false, true] as $sse) {
        $reset(); $id = $add(); $server($sse); $r = HostingStatus::test($id); ok($r['ok'], json_encode($r)); ok(str_contains($r['note'], '2 tools') && str_contains($r['note'], 'file_read'));
        eq(array_column($seen, 0), ['initialize', 'notifications/initialized', 'tools/list']); ok(in_array('Authorization: Bearer ' . $TOK, $seen[0][1], true)); ok(in_array('Mcp-Session-Id: sess-1', $seen[2][1], true), 'the session id is sent back');
        eq(array_column(HostingAccounts::list()[0]['tools'], 'name'), ['file_read', 'error_log']);
    }
});
test('a refused token, a web page and a dead host give sentences without the token', function () use ($reset, $add, $URL, $TOK, $db) {
    $reset(); $id = $add();
    fakeWeb([$URL => [401, [], '{"jsonrpc":"2.0","id":null,"error":{"code":-32001,"message":"unauthorized"}}']]); $r = HostingStatus::test($id); ok(!$r['ok'] && str_contains($r['note'], 'did not accept the access token (HTTP 401)') && str_contains($r['note'], 'unauthorized'), $r['note']);
    fakeWeb([$URL => [200, ['Content-Type' => 'text/html'], '<html>hi</html>']]); $r = HostingStatus::test($id); ok(str_contains($r['note'], 'did not look like an MCP'));
    fakeWeb([$URL => new Sitewright\Core\FetchException('boom ' . $TOK)]); $r = HostingStatus::test($id); ok(str_contains($r['note'], 'Could not reach') && !str_contains($r['note'], $TOK));
    fakeWeb([$URL => [301, [], '']]); $r = HostingStatus::test($id); ok(str_contains($r['note'], 'not the MCP address'));
    eq((int)$db->fetchOne('SELECT last_test_ok FROM sw_hosting_accounts')['last_test_ok'], 0);
});
