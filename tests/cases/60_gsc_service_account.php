<?php
use Sitewright\Core\{Config, Crypto, Gsc, GscException, GoogleAnalytics, PageSpeed};

// A Google service account (a robot identity with a key file) read instead of a signed-in person. The fake Google below checks the signed request for real
// (RS256 signature against the key's public half, issuer, scope, audience, expiry); it is still a fake: nothing here was accepted by the real Google.
if (!dbAvailable()) { test('database available', fn () => ok(false, 'MariaDB not reachable')); return; }
$db = freshDb(); Config::set('app_key', Crypto::generateKey());
Config::set('google', ['client_id' => 'cid-123456789.apps.googleusercontent.com', 'client_secret' => 'SECRET-abcdefghij', 'redirect_uri' => 'https://sitewright.example/api/gsc/callback']);
$TOKEN = 'https://oauth2.googleapis.com/token'; $SITES = 'https://www.googleapis.com/webmasters/v3/sites'; $REVOKE = 'https://oauth2.googleapis.com/revoke';
$pk = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); openssl_pkey_export($pk, $PEM); $PUB = openssl_pkey_get_details($pk)['key'];
$EMAIL = 'robot@example-project.iam.gserviceaccount.com';
$keyFile = fn (string $pem = '', string $email = '') => (string)json_encode(['type' => 'service_account', 'project_id' => 'x', 'private_key_id' => 'abc', 'private_key' => $pem !== '' ? $pem : $PEM, 'client_email' => $email !== '' ? $email : $EMAIL, 'client_id' => '1']);
$unb64 = fn (string $s) => (string)base64_decode(strtr($s, '-_', '+/'));
$claims = [];
$google = function (array $props = ['sc-domain:a.example'], bool $accept = true) use ($TOKEN, $SITES, $PUB, $unb64, &$claims) {
    fakeWeb([
        $TOKEN => function ($r) use ($PUB, $unb64, &$claims, $accept) {
            parse_str($r['body'], $b);
            if (($b['grant_type'] ?? '') !== 'urn:ietf:params:oauth:grant-type:jwt-bearer') { return [400, [], '{"error":"unsupported_grant_type"}']; }
            [$h, $c, $sig] = array_pad(explode('.', (string)$b['assertion']), 3, '');
            $ok = openssl_verify("$h.$c", $unb64($sig), $PUB, OPENSSL_ALGO_SHA256) === 1; $claims = json_decode($unb64($c), true) ?: [];
            return $ok && $accept ? [200, [], json_encode(['access_token' => 'tokSA', 'expires_in' => 3599])] : [400, [], '{"error":"invalid_grant","error_description":"Invalid JWT Signature."}'];
        },
        $SITES => fn ($r) => [200, ['Content-Type' => 'application/json'], json_encode(['siteEntry' => array_map(fn ($u) => ['siteUrl' => $u, 'permissionLevel' => 'siteOwner'], $props)])],
    ]);
};
$reset = function () use ($db) { foreach (['gsc_connections', 'ga_links', 'jobs', 'alert_log', 'rate_limits'] as $t) { $db->query("TRUNCATE sw_$t"); } };

test('adding a service account: Google must accept a correctly signed request first; it is kept encrypted, with its email, both read-only scopes and a marker no person has', function () use ($db, $google, $keyFile, $reset, $EMAIL, $PEM, &$claims, $TOKEN) {
    $reset(); $google(); $id = Gsc::addServiceAccount($keyFile(), 1);
    eq([$claims['iss'], $claims['scope'], $claims['aud']], [$EMAIL, Gsc::SCOPE . ' ' . Gsc::SCOPE_GA, $TOKEN]); ok($claims['exp'] > time() && $claims['exp'] - $claims['iat'] <= 3600, 'expires within an hour');
    $r = $db->fetchOne('SELECT * FROM sw_gsc_connections WHERE id = :i', ['i' => $id]); ok(str_starts_with((string)$r['google_sub'], 'sa:') && strlen((string)$r['google_sub']) <= 40, 'marker'); eq([$r['email'], $r['scopes']], [$EMAIL, Gsc::SCOPE . ' ' . Gsc::SCOPE_GA]);
    ok(!str_contains((string)$r['refresh_token_enc'], 'PRIVATE KEY') && !str_contains((string)$r['refresh_token_enc'], 'client_email'), 'the key is not stored in the clear'); ok(str_contains(Crypto::decrypt((string)$r['refresh_token_enc'], "gsc:$id"), 'BEGIN PRIVATE KEY'));
    $a = Gsc::accounts()[0]; eq([$a['service'], $a['analytics'], $a['email'], count($a['properties'])], [true, true, $EMAIL, 1]);
    eq(Gsc::addServiceAccount($keyFile(), 1), $id, 'the same service account again is the same row'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections')['n'], 1);
});

test('adding a service account refuses what is not one, and a key Google rejects leaves nothing behind (and raises no alert)', function () use ($db, $google, $keyFile, $reset, $PEM) {
    $reset(); $google();
    foreach (['', 'not json', '{"type":"authorized_user"}', $keyFile('not a key'), str_replace('service_account', 'service_account', $keyFile()) . str_repeat(' ', 9000)] as $bad) { throws(GscException::class, fn () => Gsc::addServiceAccount($bad, 1)); }
    $google(['sc-domain:a.example'], false); try { Gsc::addServiceAccount($keyFile(), 1); ok(false, 'must throw'); } catch (GscException $e) { ok(str_contains($e->getMessage(), 'did not accept that key'), $e->getMessage()); ok(!str_contains($e->getMessage(), 'PRIVATE'), 'the key is never echoed'); }
    eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections')['n'], 0, 'nothing kept'); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_alert_log')['n'], 0);
});

test('a service account is never mistaken for a person: no merge, no revoke call, a person with the same properties does not overwrite its key, no "same account" hint', function () use ($db, $google, $keyFile, $reset, $TOKEN, $REVOKE, $EMAIL) {
    $reset(); $google(); $svc = Gsc::addServiceAccount($keyFile(), 1);
    $human = (int)$db->insert('gsc_connections', ['user_id' => 1, 'refresh_token_enc' => 'x', 'label' => 'Person']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt('1//H', "gsc:$human")], ['id' => $human]);
    fakeWeb([$TOKEN => fn ($r) => (str_contains($r['body'], 'jwt-bearer') ? [200, [], '{"access_token":"tokSA","expires_in":3599}'] : [200, [], '{"access_token":"tokH","expires_in":3599}']), 'https://www.googleapis.com/webmasters/v3/sites' => [200, [], '{"siteEntry":[{"siteUrl":"sc-domain:a.example","permissionLevel":"siteOwner"}]}']]);
    $b64 = fn (string $x) => rtrim(strtr(base64_encode($x), '+/', '-_'), '='); $idt = $b64('{"alg":"RS256"}') . '.' . $b64((string)json_encode(['sub' => '9001', 'email' => 'p@example.com'])) . '.sig';
    fakeWeb([$TOKEN => function ($r) use ($idt) { parse_str($r['body'], $b); return ($b['grant_type'] ?? '') === 'authorization_code' ? [200, [], json_encode(['access_token' => 'tokN', 'refresh_token' => '1//N', 'expires_in' => 3599, 'scope' => Gsc::SCOPE . ' ' . Gsc::SCOPE_GA . ' openid email', 'id_token' => $idt])] : (str_contains($r['body'], 'jwt-bearer') ? [200, [], '{"access_token":"tokSA","expires_in":3599}'] : [200, [], '{"access_token":"tokH","expires_in":3599}']); }, 'https://www.googleapis.com/webmasters/v3/sites' => [200, [], '{"siteEntry":[{"siteUrl":"sc-domain:a.example","permissionLevel":"siteOwner"}]}']]);
    $keyBefore = $db->fetchOne('SELECT refresh_token_enc k FROM sw_gsc_connections WHERE id = :i', ['i' => $svc])['k']; $sess = []; Gsc::authUrl($sess, 0); $new = Gsc::handleCallback($sess, ['code' => 'C', 'state' => $sess['gsc_oauth']['state']], 1);
    ok($new !== $svc && $new === $human, 'a person signing in who sees the same properties matches the earlier PERSON, never the robot'); eq($db->fetchOne('SELECT refresh_token_enc k FROM sw_gsc_connections WHERE id = :i', ['i' => $svc])['k'], $keyBefore, 'the robot key is untouched');
    fakeWeb([$TOKEN => fn ($r) => (str_contains($r['body'], 'jwt-bearer') ? [200, [], '{"access_token":"tokSA","expires_in":3599}'] : [200, [], '{"access_token":"tokH","expires_in":3599}']), 'https://www.googleapis.com/webmasters/v3/sites' => [200, [], '{"siteEntry":[{"siteUrl":"sc-domain:a.example","permissionLevel":"siteOwner"}]}']]);
    $accs = array_column(Gsc::accounts(), null, 'id'); ok(!isset($accs[$svc]['same_as']) && !isset($accs[$human]['same_as']), 'two readers of the same properties, but a robot and a person are not "the same account"');
    throws(GscException::class, fn () => Gsc::merge($human, $svc)); throws(GscException::class, fn () => Gsc::merge($svc, $human)); eq((int)$db->fetchOne('SELECT COUNT(*) n FROM sw_gsc_connections')['n'], 2);
    $GLOBALS['__calls'] = []; Gsc::disconnect($svc);
    foreach ($GLOBALS['__calls'] as $c) { ok(!str_contains($c['url'] ?? '', 'revoke'), 'nothing was sent to the revoke address'); }
    ok(!$db->fetchOne('SELECT 1 x FROM sw_gsc_connections WHERE id = :i', ['i' => $svc]), 'removed'); ok((bool)$db->fetchOne('SELECT 1 x FROM sw_gsc_connections WHERE id = :i', ['i' => $human]), 'the person is untouched');
});

test('replacing the key re-keys the site links made from it; a refused key marks the account and the alert says to add a new key, not to sign in', function () use ($db, $google, $keyFile, $reset, $TOKEN, $PEM) {
    $reset(); Config::set('alerts', ['email_to' => [], 'teams_webhook' => 'https://example.webhook.office.com/x', 'telegram_token' => '', 'telegram_chat_id' => '', 'cooldown' => 0, 'login_failures' => 3, 'events' => ['gsc_sync_failed']]);
    $google(); $svc = Gsc::addServiceAccount($keyFile(), 1);
    $link = (int)$db->insert('gsc_connections', ['user_id' => 1, 'account_id' => $svc, 'refresh_token_enc' => 'x', 'site_id' => 3, 'property_url' => 'sc-domain:a.example']); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt(Crypto::decrypt($db->fetchOne('SELECT refresh_token_enc FROM sw_gsc_connections WHERE id = :i', ['i' => $svc])['refresh_token_enc'], "gsc:$svc"), "gsc:$link")], ['id' => $link]);
    $k2 = openssl_pkey_new(['private_key_bits' => 2048]); openssl_pkey_export($k2, $PEM2); $pub2 = openssl_pkey_get_details($k2)['key'];
    fakeWeb([$TOKEN => function ($r) use ($pub2) { parse_str($r['body'], $b); [$h, $c, $s] = explode('.', $b['assertion']); return openssl_verify("$h.$c", base64_decode(strtr($s, '-_', '+/')), $pub2, OPENSSL_ALGO_SHA256) === 1 ? [200, [], '{"access_token":"tokNew","expires_in":3599}'] : [400, [], '{"error":"invalid_grant"}']; }, 'https://www.googleapis.com/webmasters/v3/sites' => [200, [], '{"siteEntry":[]}']]);
    eq(Gsc::addServiceAccount($keyFile($PEM2), 1), $svc); ok(str_contains(Crypto::decrypt($db->fetchOne('SELECT refresh_token_enc FROM sw_gsc_connections WHERE id = :i', ['i' => $link])['refresh_token_enc'], "gsc:$link"), 'BEGIN PRIVATE KEY'), 'the link has a key');
    eq(Gsc::accessTokenFor($link), 'tokNew', 'the link signs in with the NEW key');
    $old = $keyFile(); $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($old, "gsc:$link")], ['id' => $link]);   // a link still holding the old key: Google refuses it
    throws(GscException::class, fn () => Gsc::accessTokenFor($link));
    eq([$db->fetchOne('SELECT last_status s FROM sw_gsc_connections WHERE id = :i', ['i' => $svc])['s'], $db->fetchOne('SELECT last_status s FROM sw_gsc_connections WHERE id = :i', ['i' => $link])['s']], ['reauth', 'reauth']);
    $m = array_map(fn ($r) => json_decode($r['payload'], true)['message'], $db->fetchAll("SELECT payload FROM sw_jobs WHERE type = 'alert'")); eq(count($m), 1); ok(str_contains($m[0], 'service account') && str_contains($m[0], 'create a new key') && !str_contains($m[0], 'press Allow'), $m[0]);
});

test('PageSpeed uses the service account: a bearer token for the cloud-platform scope, no API key header; with no service account the key is used as before', function () use ($db, $google, $keyFile, $reset, &$claims) {
    $reset(); $google(); Config::set('pagespeed', ['enabled' => true, 'api_key' => 'KEY-1', 'strategy' => 'mobile', 'watch_days' => 7]);
    $API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?url=' . rawurlencode('https://a.example/') . '&strategy=mobile&category=performance';
    fakeWeb([$API => [200, [], json_encode(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.9]], 'audits' => []]])]]);
    PageSpeed::run('https://a.example/'); $h = end($GLOBALS['__calls'])['headers']; ok(in_array('X-Goog-Api-Key: KEY-1', $h, true), 'no service account: the key');
    $google(); Gsc::addServiceAccount($keyFile(), 1);
    fakeWeb(['https://oauth2.googleapis.com/token' => [200, [], '{"access_token":"tokSA","expires_in":3599}'], $API => [200, [], json_encode(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.9]], 'audits' => []]])]]);
    PageSpeed::run('https://a.example/'); $h = end($GLOBALS['__calls'])['headers'];
    ok(in_array('Authorization: Bearer tokSA', $h, true), json_encode($h)); ok(!in_array('X-Goog-Api-Key: KEY-1', $h, true), 'the key is not sent as well');
    fakeWeb(['https://oauth2.googleapis.com/token' => [200, [], '{"access_token":"tokSA","expires_in":3599}'], $API => function ($r) { return in_array('Authorization: Bearer tokSA', $r['headers'], true) ? [403, [], '{"error":{"message":"API not enabled"}}'] : [200, [], json_encode(['lighthouseResult' => ['categories' => ['performance' => ['score' => 0.9]], 'audits' => []]])]; }]);
    eq('ok', PageSpeed::run('https://a.example/')['status'], 'service account refused (403): the API key is tried once');
    Config::set('pagespeed.api_key', ''); $reset();
});
