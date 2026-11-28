<?php
use Sitewright\Core\{Config, Crypto, Gsc, GscController, GscException};

// Several Google accounts, and each site paired with a property of any of them.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
Config::set('google', ['client_id' => 'cid-123456789.apps.googleusercontent.com', 'client_secret' => 'SECRET-abcdefghij', 'redirect_uri' => 'https://sitewright.example/api/gsc/callback']);
$json = fn ($d, int $s = 200) => [$s, ['Content-Type' => 'application/json'], json_encode($d)];
$props = ['tokA' => [['siteUrl' => 'sc-domain:one.example', 'permissionLevel' => 'siteOwner'], ['siteUrl' => 'https://two.example/', 'permissionLevel' => 'siteFullUser'], ['siteUrl' => 'sc-domain:hidden.example', 'permissionLevel' => 'siteUnverifiedUser']],
    'tokB' => [['siteUrl' => 'sc-domain:three.example', 'permissionLevel' => 'siteOwner']]];
$google = function (array $over = []) use ($json, $props) {
    return fakeWeb($over + [
        'https://oauth2.googleapis.com/token' => function ($r) use ($json) { parse_str($r['body'], $b); $rt = $b['refresh_token'] ?? ''; return str_contains($rt, 'REVOKED') ? $json(['error' => 'invalid_grant'], 400) : $json(['access_token' => str_contains($rt, 'ACCOUNT-B') ? 'tokB' : 'tokA', 'expires_in' => 3599, 'scope' => Gsc::SCOPE]); },
        'https://www.googleapis.com/webmasters/v3/sites' => function ($r) use ($json, $props) { foreach ($r['headers'] as $h) { if (preg_match('/^Authorization: Bearer (\w+)/i', $h, $m)) { return $json(['siteEntry' => $props[$m[1]] ?? []]); } } return $json([], 401); },
    ]);
};
$reset = function () use ($db) {
    foreach (['sites', 'gsc_connections', 'jobs', 'rate_limits'] as $t) { $db->query("TRUNCATE sw_$t"); }
    $acct = function (string $refresh, string $label) use ($db) { $id = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => $label]); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($refresh, "gsc:$id")], ['id' => $id]); return $id; };
    $site = fn (string $n) => (int)$db->insert('sites', ['name' => $n, 'base_url' => "https://$n.example", 'secret_enc' => '', 'sync_enabled' => 0]);
    return [$acct, $site];
};

test('accounts: every Google sign-in is listed with ALL the properties it can see (unverified ones left out); a sign-in that stopped working says why instead of vanishing', function () use ($reset, $google) {
    [$acct] = $reset(); $a = $acct('1//ACCOUNT-A', 'Personal'); $b = $acct('1//ACCOUNT-B', 'Work'); $c = $acct('1//REVOKED', 'Old'); $google();
    $r = array_column(Gsc::accounts(), null, 'id');
    eq(array_column($r[$a]['properties'], 'site_url'), ['sc-domain:one.example', 'https://two.example/']); eq($r[$a]['label'], 'Personal'); eq(array_column($r[$b]['properties'], 'site_url'), ['sc-domain:three.example']);
    eq($r[$c]['properties'], []); ok(str_contains((string)$r[$c]['error'], 'revoked or expired'), (string)$r[$c]['error']);
});

test('link: a site is paired with a property of any account; the link has its own encrypted copy of the sign-in; changing it re-points the same link; clearing removes it', function () use ($reset, $google, $db) {
    [$acct, $site] = $reset(); $a = $acct('1//ACCOUNT-A', 'Personal'); $b = $acct('1//ACCOUNT-B', 'Work'); $s1 = $site('one'); $s3 = $site('three'); $google();
    $l1 = Gsc::link($s1, $a, 'sc-domain:one.example'); $l3 = Gsc::link($s3, $b, 'sc-domain:three.example'); ok($l1 > 0 && $l3 > 0 && $l1 !== $l3 && $l1 !== $a);
    $row = $db->fetchOne('SELECT * FROM sw_gsc_connections WHERE id = :i', ['i' => $l1]); eq([(int)$row['account_id'], (int)$row['site_id'], $row['property_url'], $row['last_status']], [$a, $s1, 'sc-domain:one.example', 'new']);
    eq(Crypto::decrypt($row['refresh_token_enc'], "gsc:$l1"), '1//ACCOUNT-A'); $l3row = $db->fetchOne('SELECT refresh_token_enc FROM sw_gsc_connections WHERE id = :i', ['i' => $l3]); eq(Crypto::decrypt($l3row['refresh_token_enc'], "gsc:$l3"), '1//ACCOUNT-B', 'the other account\'s sign-in');
    eq(array_column(Gsc::links(), 'property_url', 'site_id'), [$s1 => 'sc-domain:one.example', $s3 => 'sc-domain:three.example']); eq(array_column(Gsc::links(), 'account_id', 'site_id'), [$s1 => $a, $s3 => $b]);
    eq(Gsc::link($s1, $a, 'https://two.example/'), $l1, 'changing the property re-points the same link'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections WHERE site_id = :s', ['s' => $s1])['n'], 1);
    eq(Gsc::link($s1, $b, 'sc-domain:three.example'), $l1, 'moving to another account re-points it too'); $moved = $db->fetchOne('SELECT * FROM sw_gsc_connections WHERE id = :i', ['i' => $l1]); eq((int)$moved['account_id'], $b); eq(Crypto::decrypt($moved['refresh_token_enc'], "gsc:$l1"), '1//ACCOUNT-B', 'with the new account\'s sign-in');
    eq(Gsc::link($s1, 0, ''), 0); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections WHERE site_id = :s', ['s' => $s1])['n'], 0, 'cleared'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections WHERE account_id IS NULL')['n'], 2, 'the accounts stay');
});

test('link: two sites can share one property; a property the account cannot see, an unknown site and a link used as an account are refused; nothing is changed by a refusal', function () use ($reset, $google, $db) {
    [$acct, $site] = $reset(); $a = $acct('1//ACCOUNT-A', 'Personal'); $s1 = $site('one'); $s2 = $site('two'); $google();
    Gsc::link($s1, $a, 'sc-domain:one.example'); Gsc::link($s2, $a, 'sc-domain:one.example'); eq(count(Gsc::links()), 2);
    foreach ([[$s1, $a, 'sc-domain:three.example', 'not available to this Google account'], [$s1, $a, 'sc-domain:hidden.example', 'not available'], [99999, $a, 'sc-domain:one.example', 'Site not found'], [$s1, 99999, 'sc-domain:one.example', 'Connection not found']] as [$s, $acc, $p, $say]) {
        $e = throws(GscException::class, fn () => Gsc::link($s, $acc, $p)); ok(str_contains($e->getMessage(), $say), $e->getMessage());
    }
    $linkId = (int)$db->fetchOne('SELECT id FROM sw_gsc_connections WHERE site_id = :s', ['s' => $s1])['id']; $e = throws(GscException::class, fn () => Gsc::link($s2, $linkId, 'sc-domain:one.example')); ok(str_contains($e->getMessage(), 'not a Google account'));
    eq(array_column(Gsc::links(), 'property_url', 'site_id'), [$s1 => 'sc-domain:one.example', $s2 => 'sc-domain:one.example'], 'still as before');
});

test('an account that is itself linked (how it was before this change) keeps working: re-pointing its site uses it, moving the site to another account releases it as an account', function () use ($reset, $google, $db) {
    [$acct, $site] = $reset(); $a = $acct('1//ACCOUNT-A', 'Personal'); $b = $acct('1//ACCOUNT-B', 'Work'); $s1 = $site('one'); $google();
    $db->update('gsc_connections', ['site_id' => $s1, 'property_url' => 'sc-domain:one.example'], ['id' => $a]); eq(array_column(Gsc::links(), 'connection_id'), [$a]);
    eq(Gsc::link($s1, $a, 'https://two.example/'), $a, 'same account: the account row is the link'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections')['n'], 2);
    $new = Gsc::link($s1, $b, 'sc-domain:three.example'); ok($new !== $a && $new > 0); $old = $db->fetchOne('SELECT site_id, property_url, account_id FROM sw_gsc_connections WHERE id = :i', ['i' => $a]); eq([(int)$old['site_id'], $old['property_url'], $old['account_id']], [0, '', null], 'the first account stays as an account, no longer linked');
    eq(array_column(Gsc::links(), 'connection_id'), [$new]);
});

test('removing an account removes the links made from it and leaves other accounts alone', function () use ($reset, $google, $db) {
    [$acct, $site] = $reset(); $a = $acct('1//ACCOUNT-A', 'Personal'); $b = $acct('1//ACCOUNT-B', 'Work'); $s1 = $site('one'); $s3 = $site('three'); $google();
    Gsc::link($s1, $a, 'sc-domain:one.example'); Gsc::link($s3, $b, 'sc-domain:three.example'); fakeWeb(['https://oauth2.googleapis.com/revoke' => [200, [], '{}']]); Gsc::disconnect($a);
    eq(array_column(Gsc::links(), 'site_id'), [$s3]); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections')['n'], 2, 'account B and its link remain');
});

test('API: the account list and the link call; a link starts an import; a cleared link does not; bad input is refused', function () use ($reset, $google, $db) {
    [$acct, $site] = $reset(); $a = $acct('1//ACCOUNT-A', 'Personal'); $s1 = $site('one'); $google(); $c = GscController::class;
    $r = call($c, 'accounts'); eq($r['status'], 200); eq(count($r['json']['data']['accounts']), 1); eq(count($r['json']['data']['accounts'][0]['properties']), 2); eq($r['json']['data']['links'], []); ok(!str_contains(json_encode($r), 'ACCOUNT-A') && !str_contains(json_encode($r), 'refresh'), 'no token in the answer');
    $l = call($c, 'link', ['method' => 'POST', 'body' => ['site_id' => $s1, 'account_id' => $a, 'property_url' => 'sc-domain:one.example']]); eq($l['status'], 200); ok($l['json']['data']['connection_id'] > 0 && $l['json']['data']['job_id'] > 0);
    eq((int)$db->fetchOne("SELECT COUNT(*) n FROM sw_jobs WHERE type = 'gsc_sync'")['n'], 1); eq(count(call($c, 'accounts')['json']['data']['links']), 1);
    $x = call($c, 'link', ['method' => 'POST', 'body' => ['site_id' => $s1, 'account_id' => 0, 'property_url' => '']]); eq([$x['status'], $x['json']['data']['job_id']], [200, null]); eq(count(call($c, 'accounts')['json']['data']['links']), 0);
    foreach ([['site_id' => 0, 'account_id' => $a, 'property_url' => 'x'], ['site_id' => $s1, 'account_id' => 0, 'property_url' => 'sc-domain:one.example'], ['site_id' => $s1, 'account_id' => $a, 'property_url' => 'sc-domain:nope.example'], ['account_id' => $a, 'property_url' => 'x']] as $bad) { eq(call($c, 'link', ['method' => 'POST', 'body' => $bad])['status'], 400, json_encode($bad)); }
});

test('two sign-ins that see exactly the same properties are flagged as probably the same Google account; different ones are not; the sign-in always offers the account chooser; the daily scheduler ignores accounts without a property', function () use ($reset, $google, $db) {
    [$acct, $site] = $reset(); $a = $acct('1//ACCOUNT-A', 'Personal'); $a2 = $acct('1//ACCOUNT-A2', 'Personal again'); $b = $acct('1//ACCOUNT-B', 'Work'); $google();
    $r = array_column(Gsc::accounts(), null, 'id'); ok(!isset($r[$a]['same_as']), 'the first is not a duplicate of anything'); eq($r[$a2]['same_as'], 'Personal'); ok(!isset($r[$b]['same_as']), 'a different account is not flagged'); ok(!array_key_exists('_sig', $r[$a]), 'no internal fields leak');
    $s = []; parse_str((string)parse_url(Gsc::authUrl($s), PHP_URL_QUERY), $q); eq($q['prompt'], 'select_account consent');
    $s1 = $site('one'); $google(); Gsc::link($s1, $a, 'sc-domain:one.example'); $db->query("TRUNCATE sw_jobs"); $db->query("UPDATE sw_gsc_connections SET last_sync_at = NULL, last_status = 'new'");
    eq(Gsc::scheduleDue(), 1, 'only the link: the three accounts have no property'); $linkId = (int)$db->fetchOne('SELECT id FROM sw_gsc_connections WHERE site_id = :s', ['s' => $s1])['id']; eq(json_decode($db->fetchOne("SELECT payload FROM sw_jobs WHERE type = 'gsc_sync'")['payload'], true)['connection_id'], $linkId);
    $db->query("TRUNCATE sw_jobs"); $db->query("UPDATE sw_gsc_connections SET last_status = 'reauth' WHERE id = $linkId"); eq(Gsc::scheduleDue(), 0, 'a link that needs sign-in again is not retried every day');
});
