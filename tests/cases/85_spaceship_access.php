<?php
use Sitewright\Core\{CpanelClient, HostingAccounts, HostingStatus, SpaceshipAccess, Config, Crypto};

// Spaceship shared hosting: the access token is exchanged for a one-time cPanel link, the link gives a session, and cPanel's API is called through that session. Spaceship is faked.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey()); $ed = ['id' => 5, 'username' => 'adm', 'role' => 'admin']; $TOK = 'eyJhbGciOiJSUzI1NiJ9.eyJmb28iOiJiYXIifQ.SIGNATUREsignature123';
$G = SpaceshipAccess::GATEWAY; $RET = SpaceshipAccess::RETRIEVE; $slept = []; SpaceshipAccess::$sleeper = function (int $ms) use (&$slept) { $slept[] = $ms; }; $polls = new stdClass(); $polls->n = 0; $H = 'https://server1.shared.spaceship.host:2083';
$setup = function () use ($db, $ed, $TOK) { foreach (['hosting_accounts', 'sites', 'audit_log'] as $t) { $db->query("TRUNCATE sw_$t"); } return HostingAccounts::save(['kind' => 'spaceship', 'name' => 'Space', 'token' => $TOK], null, $ed)['id']; };
$msg = function (callable $f): string { try { $f(); return ''; } catch (Sitewright\Core\CpanelException $e) { return $e->getMessage(); } };
$W1 = 'https://www.spaceship.com/gateway/api/v1/activitycollection-ui/ipHash/get'; $W2 = 'https://www.spaceship.com/gateway/api/v1/identitybff/LoginStatus';
$pages = fn (array $extra = []) => $extra + [
    $W1 => [200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'z-web-sessionid=SESS0; Path=/; HttpOnly'], '{"ipProvider":"x"}'],
    $W2 => [200, ['Content-Type' => 'application/json'], '{"status":"anonymous"}'],
    $G => [200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'z-web-sessionid=SESS1; Path=/; Expires=Fri, 01 Jan 2027 12:00:00 GMT; HttpOnly, z-web-sessionid-sig=SIG1; Path=/'], json_encode(['requestId' => 'req-1'])],
    $RET => function ($r) use ($H, $polls) { $polls->n++; return [200, ['Content-Type' => 'application/json'], json_encode(['url' => $polls->n < 2 ? null : $H . '/cpsess111/login/?session=one-time'])]; },
    $H . '/cpsess111/login/?session=one-time' => [302, ['Location' => '/cpsess111/frontend/jupiter/index.html', 'Set-Cookie' => 'cpsession=abc%3adef; path=/; HttpOnly, whostmgrsession=zz; Expires=Wed, 01 Jan 2031 00:00:00 GMT; path=/'], ''],
    $H . '/cpsess111/frontend/jupiter/index.html' => [200, [], '<html>cPanel</html>'],
    $H . '/cpsess111/execute/DomainInfo/domains_data' => [200, [], json_encode(['result' => ['status' => 1, 'data' => ['main_domain' => ['domain' => 'main.example', 'documentroot' => '/home/u/public_html']], 'errors' => null]])],
];

test('an account of this kind needs only a name and a token; the host is fixed; the token is encrypted and never listed', function () use ($db, $setup, $ed, $TOK) {
    $id = $setup(); $row = $db->fetchOne('SELECT kind, host, port FROM sw_hosting_accounts'); eq([$row['kind'], $row['host'], (int)$row['port']], ['spaceship', 'www.spaceship.com', 443]);
    eq(HostingAccounts::token($id), $TOK); ok(!str_contains(json_encode(HostingAccounts::list()), $TOK));
    try { HostingAccounts::save(['kind' => 'spaceship', 'name' => 'x', 'token' => 'short'], null, $ed); ok(false); } catch (Sitewright\Core\ResponseException $e) { ok(true); }
});
test('the token is exchanged for a link, the link for a session, and cPanel answers through it with the session cookie', function () use ($setup, $pages, $G, $H, $TOK, $polls, $W1, $W2, &$slept) {
    $id = $setup(); $polls->n = 0; $slept = []; fakeWeb($pages()); $r = HostingStatus::test($id); ok($r['ok'], json_encode($r)); eq($r['domains'], 1);
    $calls = $GLOBALS['__calls']; eq([$calls[0]['url'], $calls[1]['url'], $calls[2]['url']], [$W1, $W2, $G], 'the page\'s load calls come first'); ok(str_contains(implode(' ', $calls[2]['headers']), 'z-web-sessionid=SESS0'), 'and their session cookie goes with the token step'); eq(json_decode($calls[2]['body'], true), ['token' => $TOK]); eq(json_decode($calls[3]['body'], true), ['requestId' => 'req-1']); eq($polls->n, 2, 'asked again while the link was not ready'); eq($slept, [3000, 3000], 'it waits before the first ask, as the page does'); ok(str_contains(implode(' ', $calls[3]['headers']), 'z-web-sessionid=SESS1') && str_contains(implode(' ', $calls[3]['headers']), 'z-web-sessionid-sig=SIG1'), 'the session cookies go with the second request'); ok(!str_contains(implode(' ', $calls[3]['headers']), 'Expires'));
    $api = end($calls); eq($api['url'], $H . '/cpsess111/execute/DomainInfo/domains_data'); ok(str_contains(implode(' ', $api['headers']), 'cpsession=abc%3adef'), 'the session cookie is sent'); ok(!str_contains(implode(' ', $api['headers']), 'Expires'), 'cookie attributes are not');
    ok(!str_contains(json_encode($r), 'one-time') && !str_contains(json_encode($r), $TOK));
});
test('an invalid token, a link to some other host, a missing link and a bot check are each a plain sentence', function () use ($setup, $pages, $G, $RET, $H, $msg, $TOK) {
    $id = $setup(); $a = ['id' => $id, 'kind' => 'spaceship'];
    fakeWeb($pages([$G => [200, [], json_encode(['code' => 'business.accessTokenInvalid', 'detail' => 'The access token is invalid.', 'data' => []])]])); ok(str_contains($msg(fn () => SpaceshipAccess::session($a)), 'invalid, expired or revoked'));
    fakeWeb($pages([$RET => [200, [], json_encode(['url' => 'https://evil.example/cpsess1/login'])]])); $m = $msg(fn () => SpaceshipAccess::session($a)); ok(str_contains($m, 'not a Spaceship hosting server') && count($GLOBALS['__calls']) === 4, $m);
    fakeWeb($pages([$RET => [200, [], json_encode(['data' => ['nothing' => 1]])]])); $m = $msg(fn () => SpaceshipAccess::session($a)); ok(str_contains($m, 'no sign-in link') && str_contains($m, 'nothing'), $m);
    fakeWeb($pages([$G => [200, [], json_encode(['data' => []])]])); ok(str_contains($msg(fn () => SpaceshipAccess::session($a)), 'no request id'));
    fakeWeb($pages([$G => [403, ['cf-mitigated' => 'challenge'], '<html>Just a moment</html>']])); ok(str_contains($msg(fn () => SpaceshipAccess::session($a)), 'bot check'));
    fakeWeb($pages([$G => new Sitewright\Core\FetchException('boom ' . $TOK)])); $m = $msg(fn () => SpaceshipAccess::session($a)); ok(str_contains($m, 'Could not reach') && !str_contains($m, $TOK));
});
test('a hosting-server link is preferred over another Spaceship address, and a chain that does not reach a session lists each hop without query strings', function () use ($setup, $pages, $RET, $H, $msg) {
    $id = $setup(); $a = ['id' => $id, 'kind' => 'spaceship'];
    fakeWeb($pages([$RET => [200, [], json_encode(['docs' => 'https://www.spaceship.com/help', 'link' => $H . '/cpsess111/login/?session=one-time'])]])); $x = SpaceshipAccess::session($a); eq($x['base'], $H . '/cpsess111');
    fakeWeb($pages([$H . '/cpsess111/login/?session=one-time' => [200, [], 'login page']])); $m = $msg(fn () => SpaceshipAccess::session($a)); ok($m === '' || str_contains($m, 'server1.shared.spaceship.host/cpsess111/login'), $m);
    fakeWeb($pages([$RET => [200, [], json_encode(['url' => $H . '/login/?session=secret-xyz'])], $H . '/login/?session=secret-xyz' => [200, [], 'no session here']])); $m = $msg(fn () => SpaceshipAccess::session($a));
    ok(str_contains($m, 'did not reach a cPanel session') && str_contains($m, 'server1.shared.spaceship.host/login/ 200') && !str_contains($m, 'secret-xyz'), $m);
});
test('a long signed token (about 800 characters) is stored whole', function () use ($setup, $ed) {
    $id = $setup(); $long = 'eyJ' . str_repeat('A1b2', 200) . '.sig'; $x = HostingAccounts::save(['kind' => 'spaceship', 'name' => 'Long', 'token' => $long], null, $ed)['id']; eq(HostingAccounts::token($x), $long); eq(strlen(HostingAccounts::token($x)), 807);
});
