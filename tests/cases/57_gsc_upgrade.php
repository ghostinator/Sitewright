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
