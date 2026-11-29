<?php
use Sitewright\Core\{Config, Crypto, Gsc, GscException};

// Adding the Analytics permission to a Google account: the same account is updated in place (never a duplicate), granular consent is respected.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
Config::set('google', ['client_id' => 'cid-123456789.apps.googleusercontent.com', 'client_secret' => 'SECRET-abcdefghij', 'redirect_uri' => 'https://sitewright.example/api/gsc/callback']);
$TOKEN = 'https://oauth2.googleapis.com/token'; $SITES = 'https://www.googleapis.com/webmasters/v3/sites';
$b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$idt = fn (string $sub) => $b64('{"alg":"RS256"}') . '.' . $b64((string)json_encode(['sub' => $sub, 'email' => 'someone@example.com'])) . '.sig';
$ALL = Gsc::SCOPE . ' ' . Gsc::SCOPE_GA . ' openid email'; $NOGA = Gsc::SCOPE . ' openid email';
// one fake Google: a code exchange gives the NEW token, a refresh gives the OLD one; each token sees its own properties
$google = function (array $exchange, array $newSees, array $oldSees = []) use ($TOKEN, $SITES) {
    $site = fn (array $u) => [200, ['Content-Type' => 'application/json'], json_encode(['siteEntry' => array_map(fn ($x) => ['siteUrl' => $x, 'permissionLevel' => 'siteOwner'], $u)])];
    fakeWeb([
        $TOKEN => function ($r) use ($exchange) { parse_str($r['body'], $b); return ($b['grant_type'] ?? '') === 'authorization_code' ? [200, [], json_encode($exchange + ['access_token' => 'tokNEW', 'expires_in' => 3599, 'token_type' => 'Bearer'])] : [200, [], json_encode(['access_token' => 'tokOLD', 'expires_in' => 3599])]; },
        $SITES => function ($r) use ($site, $newSees, $oldSees) { foreach ($r['headers'] as $h) { if (preg_match('/^Authorization: Bearer (\w+)/i', $h, $m)) { return $site($m[1] === 'tokNEW' ? $newSees : $oldSees); } } return [401, [], '{}']; },
    ]);
};
$signin = function (int $upgrade = 0) { $s = []; Gsc::authUrl($s, $upgrade); return Gsc::handleCallback($s, ['code' => 'C', 'state' => $s['gsc_oauth']['state']], 1); };
$count = fn () => (int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections WHERE account_id IS NULL')['n'];
$reset = fn () => $db->query('TRUNCATE sw_gsc_connections');

test('consent URL remembers which account asked; a new sign-in stores who it is and what was allowed; Analytics may be un-ticked; Search Console may not', function () use ($db, $google, $signin, $count, $reset, $idt, $ALL, $NOGA) {
    $reset(); $s = []; Gsc::authUrl($s, 7); eq($s['gsc_oauth']['upgrade'], 7); $s2 = []; Gsc::authUrl($s2); eq($s2['gsc_oauth']['upgrade'], 0);
    $google(['refresh_token' => '1//R1', 'scope' => $ALL, 'id_token' => $idt('1001')], ['sc-domain:a.example']); $a = $signin();
    $row = $db->fetchOne('SELECT * FROM sw_gsc_connections WHERE id = :i', ['i' => $a]); eq([$row['google_sub'], $row['scopes']], ['1001', $ALL]);
    $google(['refresh_token' => '1//R2', 'scope' => $NOGA, 'id_token' => $idt('1002')], ['sc-domain:b.example']); $b = $signin();
    $acc = array_column(Gsc::accounts(), null, 'id'); eq([$acc[$a]['analytics'], $acc[$b]['analytics']], [true, false]);
    $google(['refresh_token' => '1//R3', 'scope' => 'openid email', 'id_token' => $idt('1003')], []); $n = $count();
    throws(GscException::class, fn () => $signin(), 'Search Console is still required'); eq($count(), $n);
});

test('signing in again as the same Google account updates it in place: same id, new token and scopes, its links get the new token, no duplicate', function () use ($db, $google, $signin, $count, $reset, $idt, $ALL, $NOGA) {
    $reset(); $google(['refresh_token' => '1//OLD', 'scope' => $NOGA, 'id_token' => $idt('2001')], ['sc-domain:a.example']); $a = $signin();
    $link = (int)$db->insert('gsc_connections', ['user_id' => 1, 'account_id' => $a, 'refresh_token_enc' => 'x', 'site_id' => 5, 'property_url' => 'sc-domain:a.example']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//OLD', "gsc:$link")], ['id' => $link]);
    $google(['refresh_token' => '1//NEW', 'scope' => $ALL, 'id_token' => $idt('2001')], ['sc-domain:a.example']);
    eq($signin($a), $a); eq($count(), 1, 'no duplicate');
    $row = $db->fetchOne('SELECT * FROM sw_gsc_connections WHERE id = :i', ['i' => $a]); eq(Crypto::decrypt($row['refresh_token_enc'], "gsc:$a"), '1//NEW'); eq($row['scopes'], $ALL);
    $l = $db->fetchOne('SELECT * FROM sw_gsc_connections WHERE id = :i', ['i' => $link]); eq(Crypto::decrypt($l['refresh_token_enc'], "gsc:$link"), '1//NEW'); eq([(int)$l['site_id'], $l['property_url']], [5, 'sc-domain:a.example'], 'the link itself is untouched');
    eq(array_column(Gsc::accounts(), 'analytics'), [true]);
});

test('an account added before ids were recorded is bound by "Allow Google Analytics" only when the new sign-in sees exactly the same properties; otherwise it is a new account and the old one is left alone', function () use ($db, $google, $signin, $count, $reset, $idt, $ALL) {
    $reset(); $old = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => 'Old']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//LEGACY', "gsc:$old")], ['id' => $old]);
    $google(['refresh_token' => '1//N', 'scope' => $ALL, 'id_token' => $idt('3001')], ['sc-domain:a.example', 'sc-domain:b.example'], ['sc-domain:b.example', 'sc-domain:a.example']);
    eq($signin($old), $old); eq($count(), 1); $r = $db->fetchOne('SELECT google_sub, scopes FROM sw_gsc_connections WHERE id = :i', ['i' => $old]); eq([$r['google_sub'], $r['scopes']], ['3001', $ALL]);
    $reset(); $old = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => 'Old']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//LEGACY', "gsc:$old")], ['id' => $old]);
    $google(['refresh_token' => '1//N', 'scope' => $ALL, 'id_token' => $idt('3002')], ['sc-domain:other.example'], ['sc-domain:a.example']);
    $new = $signin($old); ok($new !== $old); eq($count(), 2); $r = $db->fetchOne('SELECT google_sub FROM sw_gsc_connections WHERE id = :i', ['i' => $old]); eq($r['google_sub'], null, 'the old account is untouched');
    eq(Crypto::decrypt((string)$db->fetchOne('SELECT refresh_token_enc e FROM sw_gsc_connections WHERE id = :i', ['i' => $old])['e'], "gsc:$old"), '1//LEGACY');
    $reset(); $old = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => 'Old']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//LEGACY', "gsc:$old")], ['id' => $old]);
    $google(['refresh_token' => '1//N', 'scope' => $ALL, 'id_token' => $idt('3003')], [], []); $new = $signin($old); ok($new !== $old, 'two empty property lists prove nothing, so no binding');
});

// one fake Google where each stored sign-in sees its own properties: the access token is "tok" + the refresh token's letters
$world = function (array $exchange, array $newSees, array $by) use ($TOKEN, $SITES) {
    $site = fn (array $u) => [200, ['Content-Type' => 'application/json'], json_encode(['siteEntry' => array_map(fn ($x) => ['siteUrl' => $x, 'permissionLevel' => 'siteOwner'], $u)])];
    fakeWeb([
        $TOKEN => function ($r) use ($exchange) { parse_str($r['body'], $b); return ($b['grant_type'] ?? '') === 'authorization_code' ? [200, [], json_encode($exchange + ['access_token' => 'tokNEW', 'expires_in' => 3599, 'token_type' => 'Bearer'])] : [200, [], json_encode(['access_token' => 'tok' . preg_replace('/\W/', '', (string)$b['refresh_token']), 'expires_in' => 3599])]; },
        $SITES => function ($r) use ($site, $newSees, $by) { foreach ($r['headers'] as $h) { if (preg_match('/^Authorization: Bearer (\w+)/i', $h, $m)) { return $site($m[1] === 'tokNEW' ? $newSees : ($by[$m[1]] ?? [])); } } return [401, [], '{}']; },
    ]);
};
$legacy = function (string $refresh, string $label) use ($db) { $id = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => $label]); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($refresh, "gsc:$id")], ['id' => $id]); return $id; };

test('a new sign-in is matched to whichever old account sees exactly its properties (not only the one whose button was pressed); two identical old accounts cannot be told apart, so it stays separate; the email is kept', function () use ($db, $world, $signin, $count, $reset, $legacy, $idt, $ALL) {
    $reset(); $l1 = $legacy('1//L1', 'One'); $l2 = $legacy('1//L2', 'Two');
    $world(['refresh_token' => '1//N', 'scope' => $ALL, 'id_token' => $idt('4001')], ['sc-domain:y.example'], ['tok1L1' => ['sc-domain:x.example'], 'tok1L2' => ['sc-domain:y.example']]);
    eq($signin($l1), $l2, 'pressed the button on One, signed in as Two: it is Two'); eq($count(), 2); $r = $db->fetchOne('SELECT google_sub, email FROM sw_gsc_connections WHERE id = :i', ['i' => $l2]); eq([$r['google_sub'], $r['email']], ['4001', 'someone@example.com']);
    $reset(); $l1 = $legacy('1//L1', 'One'); $l2 = $legacy('1//L2', 'Two');
    $world(['refresh_token' => '1//N', 'scope' => $ALL, 'id_token' => $idt('4002')], ['sc-domain:x.example'], ['tok1L1' => ['sc-domain:x.example'], 'tok1L2' => ['sc-domain:x.example']]);
    $new = $signin(0); ok(!in_array($new, [$l1, $l2], true), 'a tie is not guessed'); eq($count(), 3);
    $reset(); $l1 = $legacy('1//L1', 'One'); $l2 = $legacy('1//L2', 'Two');
    $world(['refresh_token' => '1//N', 'scope' => $ALL, 'id_token' => $idt('4003')], ['sc-domain:x.example'], ['tok1L1' => ['sc-domain:x.example'], 'tok1L2' => ['sc-domain:x.example']]);
    eq($signin($l2), $l2, 'with a tie, the account whose button was pressed wins');
});

test('rename: any account can be given a name (trimmed, bounded, control characters removed); an empty name or a link row is refused', function () use ($db, $reset, $legacy) {
    $reset(); $a = $legacy('1//A', 'Google account 1'); Gsc::rename($a, "  Brandon\n personal  "); eq($db->fetchOne('SELECT label FROM sw_gsc_connections WHERE id = :i', ['i' => $a])['label'], 'Brandon personal');
    throws(GscException::class, fn () => Gsc::rename($a, '   ')); $link = (int)$db->insert('gsc_connections', ['user_id' => 1, 'account_id' => $a, 'refresh_token_enc' => 'x']); throws(GscException::class, fn () => Gsc::rename($link, 'x'));
    Gsc::rename($a, str_repeat('é', 200)); eq(mb_strlen($db->fetchOne('SELECT label FROM sw_gsc_connections WHERE id = :i', ['i' => $a])['label']), 80);
});

test('merge: the later sign-in of the same Google account is folded into the earlier: it keeps its id and links, takes the newer token and permissions, and Google is never asked to revoke; two different accounts are refused', function () use ($db, $world, $reset, $legacy, $ALL, $idt) {
    $reset(); $early = $legacy('1//EARLY', 'Early'); $late = $legacy('1//LATE', 'Late');
    $db->update('gsc_connections', ['scopes' => $ALL, 'google_sub' => '5001', 'email' => 'me@example.com'], ['id' => $late]);
    $link = (int)$db->insert('gsc_connections', ['user_id' => 1, 'account_id' => $late, 'refresh_token_enc' => 'x', 'site_id' => 3, 'property_url' => 'sc-domain:x.example']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//LATE', "gsc:$link")], ['id' => $link]);
    $world(['refresh_token' => 'unused'], [], ['tok1EARLY' => ['sc-domain:x.example'], 'tok1LATE' => ['sc-domain:x.example']]);
    Gsc::merge($late, $early);
    $row = $db->fetchOne('SELECT * FROM sw_gsc_connections WHERE id = :i', ['i' => $early]); eq(Crypto::decrypt($row['refresh_token_enc'], "gsc:$early"), '1//LATE'); eq([$row['google_sub'], $row['email'], $row['scopes']], ['5001', 'me@example.com', $ALL]);
    ok(!$db->fetchOne('SELECT 1 x FROM sw_gsc_connections WHERE id = :i', ['i' => $late]), 'the later row is gone');
    $l = $db->fetchOne('SELECT * FROM sw_gsc_connections WHERE id = :i', ['i' => $link]); eq((int)$l['account_id'], $early); eq(Crypto::decrypt($l['refresh_token_enc'], "gsc:$link"), '1//LATE'); eq((int)$l['site_id'], 3);
    foreach ($GLOBALS['__calls'] as $c) { ok(!str_contains($c['url'] ?? '', 'revoke'), 'nothing was revoked'); }
    // the account that stays already has Analytics: its token stays, and the moved link is re-keyed to it (so the old sign-in can be revoked later)
    $reset(); $keepId = $legacy('1//KEEP', 'Keep'); $dupId = $legacy('1//DUP', 'Dup'); $db->update('gsc_connections', ['scopes' => $ALL], ['id' => $keepId]);
    $lk = (int)$db->insert('gsc_connections', ['user_id' => 1, 'account_id' => $dupId, 'refresh_token_enc' => 'x', 'site_id' => 4, 'property_url' => 'sc-domain:x.example']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//DUP', "gsc:$lk")], ['id' => $lk]);
    $world(['refresh_token' => 'unused'], [], ['tok1KEEP' => ['sc-domain:x.example'], 'tok1DUP' => ['sc-domain:x.example']]);
    Gsc::merge($dupId, $keepId);
    eq(Crypto::decrypt($db->fetchOne('SELECT refresh_token_enc FROM sw_gsc_connections WHERE id = :i', ['i' => $keepId])['refresh_token_enc'], "gsc:$keepId"), '1//KEEP'); eq(Crypto::decrypt($db->fetchOne('SELECT refresh_token_enc FROM sw_gsc_connections WHERE id = :i', ['i' => $lk])['refresh_token_enc'], "gsc:$lk"), '1//KEEP', 'moved link now uses the surviving token');
    $reset(); $a = $legacy('1//A', 'A'); $b = $legacy('1//B', 'B'); $world(['refresh_token' => 'unused'], [], ['tok1A' => ['sc-domain:x.example'], 'tok1B' => ['sc-domain:other.example']]);
    throws(GscException::class, fn () => Gsc::merge($b, $a)); throws(GscException::class, fn () => Gsc::merge($a, $a)); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections')['n'], 2, 'nothing was merged');
});

test('a Google sign-in that Google refuses marks the whole account (its sign-in, Search Console links and Analytics links) as needing sign-in again; signing in again lets them run again', function () use ($db, $reset, $legacy, $google, $signin, $idt, $ALL, $TOKEN) {
    $reset(); $db->query('TRUNCATE sw_ga_links'); $root = $legacy('1//DEAD', 'Main'); $db->update('gsc_connections', ['google_sub' => '7001', 'scopes' => $ALL, 'email' => 'me@example.com'], ['id' => $root]);
    $link = (int)$db->insert('gsc_connections', ['user_id' => 1, 'account_id' => $root, 'refresh_token_enc' => 'x', 'site_id' => 3, 'property_url' => 'sc-domain:x.example']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//DEAD', "gsc:$link")], ['id' => $link]);
    $other = $legacy('1//OK', 'Other'); $olink = (int)$db->insert('gsc_connections', ['user_id' => 1, 'account_id' => $other, 'refresh_token_enc' => 'x', 'site_id' => 4, 'property_url' => 'sc-domain:y.example']);
    $db->query("INSERT INTO sw_ga_links (site_id, account_id, property_id, property_name, last_status) VALUES (3, $root, 'properties/1', 'P', 'ok')");
    fakeWeb([$TOKEN => [400, [], '{"error":"invalid_grant"}']]);
    throws(GscException::class, fn () => Gsc::accessTokenFor($link));
    $st = fn (string $sql) => $db->fetchOne($sql)['last_status'];
    eq([$st("SELECT last_status FROM sw_gsc_connections WHERE id = $root"), $st("SELECT last_status FROM sw_gsc_connections WHERE id = $link"), $st('SELECT last_status FROM sw_ga_links WHERE site_id = 3')], ['reauth', 'reauth', 'reauth'], 'the whole account');
    ok($st("SELECT last_status FROM sw_gsc_connections WHERE id = $olink") !== 'reauth', 'another Google account is not touched');
    Gsc::scheduleDue();   // the daily reminder path runs without error
    $google(['refresh_token' => '1//NEW', 'scope' => $ALL, 'id_token' => $idt('7001')], ['sc-domain:x.example']);
    eq($signin($root), $root, 'same account, updated in place');
    eq([$st("SELECT last_status FROM sw_gsc_connections WHERE id = $root"), $st("SELECT last_status FROM sw_gsc_connections WHERE id = $link"), $st('SELECT last_status FROM sw_ga_links WHERE site_id = 3')], ['new', 'new', 'new'], 'ready to run again');
});
