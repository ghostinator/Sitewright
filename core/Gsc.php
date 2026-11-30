<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Google Search Console, read-only. OAuth 2.0 authorization-code flow with PKCE (S256) and a session-bound, single-use `state`.
 * Scope: webmasters.readonly only. The refresh token is encrypted at rest (Crypto, context "gsc:<id>"); access tokens live only in memory.
 * All calls go through SafeHttpClient to fixed Google hosts. Nothing here ever logs a token, code or response body.
 */
final class Gsc
{
    private const AUTH = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const REVOKE = 'https://oauth2.googleapis.com/revoke';
    private const API = 'https://www.googleapis.com/webmasters/v3';
    public const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    public const SCOPE_GA = 'https://www.googleapis.com/auth/analytics.readonly';
    public const SCOPE_PSI = 'https://www.googleapis.com/auth/cloud-platform';   // ponytail: PageSpeed has no scope of its own; confirm Google accepts this live
    private const MAX_ROWS = 100000;

    public static function configured(): bool
    {
        $g = (array)Config::get('google');
        return $g['client_id'] !== '' && $g['client_secret'] !== '' && $g['redirect_uri'] !== '' && Crypto::configured();
    }

    private static function b64url(string $b): string
    {
        return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
    }

    /** Start the flow. $session is $_SESSION (by reference) so the pending state is bound to this browser session. */
    public static function authUrl(array &$session, int $upgradeAccount = 0): string
    {
        if (!self::configured()) { throw new GscException('Google Search Console is not configured (client id/secret, redirect URI and app_key are required)'); }
        $state = self::b64url(random_bytes(24));
        $verifier = self::b64url(random_bytes(48));
        $session['gsc_oauth'] = ['state' => $state, 'verifier' => $verifier, 'until' => time() + 600, 'upgrade' => max(0, $upgradeAccount)];   // upgrade: the account whose "allow Analytics" button started this
        $g = (array)Config::get('google');
        return self::AUTH . '?' . http_build_query([
            'client_id' => $g['client_id'], 'redirect_uri' => $g['redirect_uri'], 'response_type' => 'code', 'scope' => self::SCOPE . ' ' . self::SCOPE_GA . ' openid email',   // openid/email only so Google says which account this is; Analytics may be un-ticked on the consent screen
            'access_type' => 'offline', 'prompt' => 'select_account consent',   // always offer the account chooser: with several Google accounts, the browser's current one must not be reused by mistake
             'include_granted_scopes' => 'false', 'state' => $state,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Finish the flow. @return int the new connection id. @throws GscException */
    public static function handleCallback(array &$session, array $query, int $userId): int
    {
        $pending = $session['gsc_oauth'] ?? null;
        unset($session['gsc_oauth']);                                   // single use, whatever happens next
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        if (!is_array($pending) || time() > (int)$pending['until'] || $state === '' || !hash_equals((string)$pending['state'], $state)) {
            throw new GscException('The sign-in with Google expired or did not start here. Start again from Analytics.');
        }
        if (isset($query['error'])) { throw new GscException('Google did not grant access.'); }
        $code = is_string($query['code'] ?? null) ? $query['code'] : '';
        if ($code === '' || strlen($code) > 2048) { throw new GscException('Google returned no authorization code.'); }
        $g = (array)Config::get('google');
        $tok = self::tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $g['redirect_uri'],
            'client_id' => $g['client_id'], 'client_secret' => $g['client_secret'], 'code_verifier' => $pending['verifier'],
        ]);
        $refresh = $tok['refresh_token'] ?? null;
        if (!is_string($refresh) || $refresh === '') { throw new GscException('Google did not return a refresh token. Remove Sitewright under your Google account\'s third-party access and connect again.'); }
        if (!str_contains((string)($tok['scope'] ?? self::SCOPE), 'webmasters')) { throw new GscException('The Search Console permission was not granted.'); }
        $db = Database::getInstance(); $t = $db->t('gsc_connections');
        $scopes = mb_substr((string)($tok['scope'] ?? self::SCOPE), 0, 400); [$sub, $email] = self::claimsOf($tok);
        // the same Google account signing in again (to add a permission) updates its row in place: same id, so its links and its history stay
        $target = $sub !== '' ? (int)($db->fetchOne("SELECT id FROM `$t` WHERE account_id IS NULL AND google_sub = :s", ['s' => $sub])['id'] ?? 0) : 0;
        $up = (int)($pending['upgrade'] ?? 0);
        if ($target === 0 && $sub !== '') {   // accounts added before the id was recorded: it is one of them when it sees exactly the same properties (the one whose button was pressed wins a tie)
            try { $now = self::propertyUrls((string)$tok['access_token']); sort($now); } catch (GscException) { $now = []; }
            $hits = [];
            foreach ($now ? $db->fetchAll("SELECT id FROM `$t` WHERE account_id IS NULL AND (google_sub IS NULL OR google_sub = '') ORDER BY id") : [] as $c) {
                try { $was = array_column(self::properties((int)$c['id']), 'site_url'); sort($was); } catch (GscException) { continue; }
                if ($was === $now) { $hits[] = (int)$c['id']; }
            }
            $target = in_array($up, $hits, true) ? $up : (count($hits) === 1 ? $hits[0] : 0);   // two different old accounts with identical properties cannot be told apart: a new account, to be merged by hand
        }
        if ($target > 0) {
            $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($refresh, 'gsc:' . $target), 'google_sub' => $sub, 'email' => $email, 'scopes' => $scopes, 'last_status' => 'new', 'last_error' => null], ['id' => $target]);
            foreach ($db->fetchAll("SELECT id FROM `$t` WHERE account_id = :a", ['a' => $target]) as $l) { $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($refresh, 'gsc:' . $l['id'])], ['id' => (int)$l['id']]); }   // its links use the newest sign-in too
            self::clearReauth($target);
            Audit::log('gsc_account_updated', $userId, '', 'account ' . $target);
            return $target;
        }
        $n = (int)$db->fetchOne("SELECT COUNT(*) n FROM `$t` WHERE account_id IS NULL")['n'] + 1;
        $id = (int)$db->insert('gsc_connections', ['user_id' => $userId, 'refresh_token_enc' => 'pending', 'label' => 'Google account ' . $n, 'google_sub' => $sub !== '' ? $sub : null, 'email' => $email, 'scopes' => $scopes]);
        $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($refresh, 'gsc:' . $id)], ['id' => $id]);
        Audit::log('gsc_connected', $userId);
        return $id;
    }

    /** The Google account id and email from the id_token the token endpoint just returned over TLS (not a signature check: nothing here trusts it for access, only to tell accounts apart and label them). @return array{0:string,1:string} */
    private static function claimsOf(array $tok): array
    {
        $p = explode('.', (string)($tok['id_token'] ?? ''));
        if (count($p) !== 3) { return ['', '']; }
        $j = json_decode((string)base64_decode(strtr($p[1], '-_', '+/')), true);
        $s = is_array($j) ? (string)($j['sub'] ?? '') : ''; $e = is_array($j) ? (string)($j['email'] ?? '') : '';
        return [preg_match('/^\d{1,40}$/D', $s) === 1 ? $s : '', filter_var($e, FILTER_VALIDATE_EMAIL) !== false ? mb_substr($e, 0, 190) : ''];
    }

    /** Give an account a name you will recognise. */
    public static function rename(int $id, string $label): void
    {
        $label = mb_substr(trim(preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $label) ?? ''), 0, 80);
        if ($label === '') { throw new GscException('Give the account a name.'); }
        if (self::connection($id)['account_id'] !== null) { throw new GscException('That is not a Google account.'); }
        Database::getInstance()->update('gsc_connections', ['label' => $label], ['id' => $id]);
        Audit::log('gsc_account_renamed', null, '', "account $id");
    }

    /**
     * Two sign-ins that are really one Google account (they see exactly the same properties): fold the later one into the earlier. The earlier row keeps its id and its links; it takes
     * the newer sign-in's token, permissions and email. The later row is removed WITHOUT telling Google to revoke anything (revoking would end the grant both rows share).
     * @throws GscException
     */
    public static function merge(int $dupId, int $intoId): void
    {
        if ($dupId === $intoId) { throw new GscException('Choose two different accounts.'); }
        $db = Database::getInstance(); $dup = self::connection($dupId); $into = self::connection($intoId);
        if ($dup['account_id'] !== null || $into['account_id'] !== null) { throw new GscException('That is not a Google account.'); }
        if (self::isService($dup) || self::isService($into)) { throw new GscException('A service account cannot be merged with a signed-in Google account.'); }
        $a = array_column(self::properties($dupId), 'site_url'); $b = array_column(self::properties($intoId), 'site_url'); sort($a); sort($b);
        if (!$a || $a !== $b) { throw new GscException('These two do not see exactly the same properties, so they are not provably the same Google account.'); }
        $takeDup = str_contains((string)$dup['scopes'], 'analytics.readonly') || !str_contains((string)$into['scopes'], 'analytics.readonly');
        if ($takeDup) {
            $refresh = Crypto::decrypt((string)$dup['refresh_token_enc'], 'gsc:' . $dupId);
            $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($refresh, 'gsc:' . $intoId), 'google_sub' => $dup['google_sub'] ?: $into['google_sub'], 'scopes' => (string)$dup['scopes'], 'email' => (string)$dup['email'] ?: (string)$into['email'], 'last_status' => 'new', 'last_error' => null], ['id' => $intoId]);
        }
        $db->transaction(function (Database $db) use ($dupId, $intoId): void {
            $db->update('gsc_connections', ['account_id' => $intoId], ['account_id' => $dupId]);   // its links now belong to the account that stays
            $db->update('ga_links', ['account_id' => $intoId], ['account_id' => $dupId]);          // and so do its Google Analytics links
            $db->delete('gsc_connections', ['id' => $dupId]);
        });
        $keep = $takeDup ? $refresh : Crypto::decrypt((string)$into['refresh_token_enc'], 'gsc:' . $intoId);   // the moved links must run on the token that stays, so the folded-in sign-in can be revoked at Google later without breaking them
        { foreach ($db->fetchAll('SELECT id FROM `' . $db->t('gsc_connections') . '` WHERE account_id = :a', ['a' => $intoId]) as $l) { $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($keep, 'gsc:' . $l['id'])], ['id' => (int)$l['id']]); } }
        self::clearReauth($intoId);
        Audit::log('gsc_accounts_merged', null, '', "$dupId into $intoId");
    }

    /** The email of a sign-in that allowed it but whose row does not have it yet (read once from Google, then kept). */
    private static function learnEmail(int $id): string
    {
        try {
            $j = self::api('GET', 'https://openidconnect.googleapis.com/v1/userinfo', self::accessToken(self::connection($id)));
            $e = (string)($j['email'] ?? '');
            if (filter_var($e, FILTER_VALIDATE_EMAIL) === false) { return ''; }
            Database::getInstance()->update('gsc_connections', ['email' => mb_substr($e, 0, 190)], ['id' => $id]);
            return mb_substr($e, 0, 190);
        } catch (GscException) { return ''; }
    }

    /** @return array<string,mixed> @throws GscException */
    private static function tokenRequest(array $form): array
    {
        try {
            $res = SafeHttpClient::default()->request('POST', self::TOKEN, [
                'headers' => ['Content-Type: application/x-www-form-urlencoded'], 'body' => http_build_query($form), 'follow' => false, 'max_bytes' => 65536, 'timeout' => 20, 'accept' => 'application/json',
            ]);
        } catch (FetchException) {
            throw new GscException('Could not reach Google.');
        }
        $j = json_decode((string)$res['body'], true);
        if ($res['status'] !== 200 || !is_array($j) || empty($j['access_token'])) {
            $err = is_array($j) && is_string($j['error'] ?? null) ? $j['error'] : 'http_' . $res['status'];
            throw new GscException($err === 'invalid_grant' ? 'invalid_grant' : 'Google rejected the request (' . preg_replace('/[^a-z_0-9 ]/i', '', $err) . ').');
        }
        return $j;
    }

    private static function connection(int $id): array
    {
        $db = Database::getInstance();
        return $db->fetchOne('SELECT * FROM `' . $db->t('gsc_connections') . '` WHERE id = :i', ['i' => $id]) ?? throw new GscException('Connection not found');
    }

    /** A service account row: marked by a google_sub that no person's can be. */
    private static function isService(array $row): bool { return str_starts_with((string)($row['google_sub'] ?? ''), 'sa:'); }

    /**
     * Add a Google service account (a robot identity with its own key file): no consent screen, no expiry. The owner adds its email as a user of each Search Console property and
     * Analytics property. Checked before it is kept: it must be a real key, and Google must accept it. Adding the same one again replaces its key. @throws GscException
     */
    public static function addServiceAccount(string $keyJson, ?int $userId = null): int
    {
        $k = strlen($keyJson) <= 8192 ? json_decode($keyJson, true) : null;
        $email = is_array($k) ? (string)($k['client_email'] ?? '') : '';
        if (!is_array($k) || ($k['type'] ?? '') !== 'service_account' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || !is_string($k['private_key'] ?? null) || @openssl_pkey_get_private($k['private_key']) === false) {
            throw new GscException('That is not a Google service account key file (the JSON downloaded from Google Cloud, Service accounts, Keys).');
        }
        $clean = (string)json_encode(['type' => 'service_account', 'client_email' => $email, 'private_key' => $k['private_key']]);   // only what is needed
        try { self::propertiesWith(self::serviceToken(['client_email' => $email, 'private_key' => $k['private_key']])); }   // Google must accept the key before anything is kept
        catch (GscException $e) { throw new GscException($e->getMessage() === 'invalid_grant' ? 'Google did not accept that key (is it disabled or deleted in Google Cloud?).' : $e->getMessage()); }
        $db = Database::getInstance(); $t = $db->t('gsc_connections'); $sub = 'sa:' . substr(sha1(strtolower($email)), 0, 24);
        $old = $db->fetchOne("SELECT id FROM `$t` WHERE account_id IS NULL AND google_sub = :s", ['s' => $sub]);
        $id = $old ? (int)$old['id'] : (int)$db->insert('gsc_connections', ['user_id' => $userId ?? 1, 'refresh_token_enc' => 'pending', 'label' => 'Service account', 'google_sub' => $sub, 'scopes' => self::SCOPE . ' ' . self::SCOPE_GA, 'email' => mb_substr($email, 0, 190)]);
        $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($clean, 'gsc:' . $id), 'last_status' => 'new', 'last_error' => null], ['id' => $id]);
        foreach ($db->fetchAll("SELECT id FROM `$t` WHERE account_id = :a", ['a' => $id]) as $l) { $db->update('gsc_connections', ['refresh_token_enc' => Crypto::encrypt($clean, 'gsc:' . $l['id']), 'last_status' => 'new', 'last_error' => null], ['id' => (int)$l['id']]); }
        self::clearReauth($id);
        Audit::log($old ? 'gsc_service_replaced' : 'gsc_service_added', $userId, '', 'account ' . $id);
        return $id;
    }

    /** The access token a service account key earns: a signed request (RS256) that Google exchanges for a token. @throws GscException */
    private static function serviceToken(array $key, ?string $scope = null): string
    {
        $b64 = static fn (string $x): string => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
        $now = time();
        $in = $b64((string)json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64((string)json_encode(['iss' => $key['client_email'], 'scope' => $scope ?? self::SCOPE . ' ' . self::SCOPE_GA, 'aud' => self::TOKEN, 'iat' => $now, 'exp' => $now + 3000]));
        $pk = @openssl_pkey_get_private((string)$key['private_key']);
        if ($pk === false || !openssl_sign($in, $sig, $pk, OPENSSL_ALGO_SHA256)) { throw new GscException('The stored service account key cannot be used; add it again.'); }
        return (string)self::tokenRequest(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $in . '.' . $b64($sig)])['access_token'];
    }

    /** A bearer token for Google PageSpeed from the service account (its Google Cloud project supplies the quota), or null when none is added or Google refuses. */
    public static function pageSpeedToken(): ?string
    {
        static $cache = [0, 0, null];   // [expiry, connection id, token]: a token minted per hour, not per measurement
        $db = Database::getInstance();
        $row = $db->fetchOne('SELECT id, refresh_token_enc FROM `' . $db->t('gsc_connections') . "` WHERE account_id IS NULL AND google_sub LIKE 'sa:%' ORDER BY id LIMIT 1");
        if (!$row) { return null; }
        if ($cache[1] === (int)$row['id'] && $cache[0] > time()) { return $cache[2]; }
        try {
            $key = json_decode(Crypto::decrypt((string)$row['refresh_token_enc'], 'gsc:' . $row['id']), true);
            if (!is_array($key) || !isset($key['client_email'], $key['private_key'])) { return null; }
            $cache = [time() + 2700, (int)$row['id'], self::serviceToken($key, self::SCOPE_PSI)];
            return $cache[2];
        } catch (\Throwable $e) { Logger::error('pagespeed_service_token_failed', ['error' => $e->getMessage()]); return null; }
    }

    public const REAUTH = 'Google access was revoked or expired; connect again.';

    /** One Google grant is shared by a sign-in and all its site links, so when Google refuses it they all need signing in again: mark them, and tell the owner once, by name. */
    private static function markReauth(int $root): void
    {
        $db = Database::getInstance();
        foreach (['gsc_connections' => ['id = :r OR account_id = :r2', ['r' => $root, 'r2' => $root]], 'ga_links' => ['account_id = :r', ['r' => $root]]] as $t => [$where, $bind]) {
            $db->query('UPDATE `' . $db->t($t) . "` SET last_status = 'reauth', last_error = :e WHERE $where", ['e' => self::REAUTH] + $bind);
        }
        RateLimiter::hit('greauth-remind:' . $root, 1, 86400);   // this alert is the first reminder
        self::reauthAlert($root);
    }

    private static function reauthAlert(int $root): void
    {
        $db = Database::getInstance(); $r = $db->fetchOne('SELECT label, email, google_sub FROM `' . $db->t('gsc_connections') . '` WHERE id = :i AND account_id IS NULL', ['i' => $root]);
        if (!$r) { return; }
        $sites = (int)$db->fetchOne('SELECT COUNT(DISTINCT site_id) n FROM (SELECT site_id FROM `' . $db->t('gsc_connections') . '` WHERE account_id = :a AND site_id > 0 UNION SELECT site_id FROM `' . $db->t('ga_links') . '` WHERE account_id = :b) x', ['a' => $root, 'b' => $root])['n'];
        $who = ($r['label'] !== '' ? $r['label'] : 'Google account ' . $root) . ($r['email'] !== '' ? ' (' . $r['email'] . ')' : '');
        if (self::isService($r)) {
            Alerts::notify('gsc_sync_failed', "The service account \"$who\" was refused by Google (its key may have been disabled or deleted), so Search Console and Analytics for $sites site(s) are no longer updating. In Google Cloud create a new key for it, then in Sitewright open Search Console and add the service account again.", 'warning', 'greauth' . $root);
            return;
        }
        Alerts::notify('gsc_sync_failed', "The Google sign-in \"$who\" has stopped working (Google says access was revoked or expired), so Search Console and Analytics for $sites site(s) are no longer updating. In Sitewright, open Search Console and press Allow again on that account.", 'warning', 'greauth' . $root);
    }

    /** After the owner signs in again, links that were waiting for it may run again (the daily scheduler skips "reauth"). */
    private static function clearReauth(int $root): void
    {
        $db = Database::getInstance();
        foreach (['gsc_connections', 'ga_links'] as $t) { $db->query('UPDATE `' . $db->t($t) . "` SET last_status = 'new', last_error = NULL WHERE account_id = :r AND last_status = 'reauth'", ['r' => $root]); }
    }

    /** Fresh access token for a connection. A revoked/expired grant marks the connection "reauth". @throws GscException */
    private static function accessToken(array $conn): string
    {
        $g = (array)Config::get('google');
        try {
            $secret = Crypto::decrypt((string)$conn['refresh_token_enc'], 'gsc:' . $conn['id']);
            if (str_starts_with($secret, '{')) { $key = json_decode($secret, true); return self::serviceToken(is_array($key) && isset($key['client_email'], $key['private_key']) ? $key : throw new GscException('The stored service account key cannot be used; add it again.')); }
            $t = self::tokenRequest([
                'grant_type' => 'refresh_token', 'refresh_token' => $secret,
                'client_id' => $g['client_id'], 'client_secret' => $g['client_secret'],
            ]);
        } catch (GscException $e) {
            if ($e->getMessage() === 'invalid_grant') {
                self::markReauth((int)(($conn['account_id'] ?? null) ?: $conn['id']));
                throw new GscException(self::REAUTH);
            }
            throw $e;
        } catch (ConfigException) {
            throw new GscException('The stored token cannot be decrypted (app_key changed?); connect again.');
        }
        return (string)$t['access_token'];
    }

    /** A fresh access token for a Google sign-in (an account or a link), for the other Google readers. @throws GscException */
    public static function accessTokenFor(int $connId): string
    {
        return self::accessToken(self::connection($connId));
    }

    /** @return array<int,array{site_url:string,permission:string}> @throws GscException */
    public static function properties(int $connId): array
    {
        return self::propertiesWith(self::accessToken(self::connection($connId)));
    }

    /** @return list<string> */
    private static function propertyUrls(string $accessToken): array
    {
        return array_column(self::propertiesWith($accessToken), 'site_url');
    }

    /** @return array<int,array{site_url:string,permission:string}> @throws GscException */
    private static function propertiesWith(string $accessToken): array
    {
        $j = self::api('GET', self::API . '/sites', $accessToken);
        $out = [];
        foreach ((array)($j['siteEntry'] ?? []) as $e) {
            if (is_array($e) && is_string($e['siteUrl'] ?? null) && ($e['permissionLevel'] ?? '') !== 'siteUnverifiedUser') { $out[] = ['site_url' => $e['siteUrl'], 'permission' => (string)($e['permissionLevel'] ?? '')]; }
        }
        return $out;
    }

    public static function setProperty(int $connId, string $siteUrl): void
    {
        if (!in_array($siteUrl, array_column(self::properties($connId), 'site_url'), true)) { throw new GscException('That property is not available to this Google account.'); }
        Database::getInstance()->update('gsc_connections', ['property_url' => $siteUrl, 'last_status' => 'new', 'last_error' => null], ['id' => $connId]);
        Audit::log('gsc_property_set', null, '', $siteUrl);
    }

    /** Tie a connection to one of your sites (0 = none): its imported rows are then stored under that site. */
    public static function setSite(int $connId, int $siteId): void
    {
        self::connection($connId);
        Database::getInstance()->update('gsc_connections', ['site_id' => $siteId], ['id' => $connId]);
        Audit::log('gsc_site_set', null, '', "connection $connId -> site $siteId");
    }

    /**
     * Every Google sign-in with all the Search Console properties it can see (read live from Google; a sign-in that cannot be read says why instead of hiding).
     * @return list<array{id:int,label:string,created_at:string,status:string,error:?string,properties:list<array{site_url:string,permission:string}>,same_as?:string}> (same_as: the label of an earlier account that sees exactly the same properties)
     */
    public static function accounts(bool $withProperties = true): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT id, label, email, created_at, last_status, scopes, google_sub FROM `' . $db->t('gsc_connections') . '` WHERE account_id IS NULL ORDER BY id') as $a) {
            $svc = self::isService($a); $row = ['id' => (int)$a['id'], 'service' => $svc, 'analytics' => str_contains((string)$a['scopes'], 'analytics.readonly'), 'email' => (string)$a['email'] !== '' ? (string)$a['email'] : (!$svc && str_contains((string)$a['scopes'], 'userinfo.email') ? self::learnEmail((int)$a['id']) : ''), 'label' => $a['label'] !== '' ? (string)$a['label'] : 'Google account ' . $a['id'], 'created_at' => (string)$a['created_at'], 'status' => (string)$a['last_status'], 'error' => null, 'properties' => []];
            if (!$withProperties) { $out[] = $row; continue; }
            try { $row['properties'] = self::properties((int)$a['id']); } catch (GscException $e) { $row['error'] = mb_substr($e->getMessage(), 0, 200); }
            // two sign-ins that see exactly the same properties are almost certainly the same Google account added twice
            $sig = $row['properties'] ? implode('|', array_column($row['properties'], 'site_url')) : '';
            if ($sig !== '' && !$svc) { $sig = md5(implode('|', (function (array $u): array { sort($u); return $u; })(array_column($row['properties'], 'site_url')))); foreach ($out as $o) { if (($o['_sig'] ?? '') === $sig) { $row['same_as'] = $o['label']; $row['same_as_id'] = $o['id']; break; } } }
            $row['_sig'] = $sig;
            $out[] = $row;
        }
        return array_map(static function (array $r): array { unset($r['_sig']); return $r; }, $out);
    }

    /** @return list<array<string,mixed>> the site links: one per site that has a property, with how its last import went */
    public static function links(): array
    {
        $db = Database::getInstance();
        return $db->fetchAll('SELECT id AS connection_id, site_id, COALESCE(account_id, id) AS account_id, property_url, last_sync_at, last_status, last_error, rows_synced FROM `' . $db->t('gsc_connections') . "` WHERE site_id > 0 AND property_url <> '' ORDER BY site_id, id");
    }

    /**
     * Pair a site with one property of one Google account (replacing the site's previous pairing), or clear it with an empty property. The property must be one the account
     * can really see. Each link keeps its own encrypted copy of the account's sign-in, so removing a link never affects another.
     * @return int the connection id of the link (0 when cleared) @throws GscException
     */
    public static function link(int $siteId, int $accountId, string $propertyUrl): int
    {
        $db = Database::getInstance(); $t = $db->t('gsc_connections');
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId])) { throw new GscException('Site not found'); }
        $existing = $db->fetchAll("SELECT * FROM `$t` WHERE site_id = :s ORDER BY id", ['s' => $siteId]);
        if ($propertyUrl === '') {
            foreach ($existing as $c) { if ($c['account_id'] === null) { $db->update('gsc_connections', ['site_id' => 0, 'property_url' => '', 'last_status' => 'new', 'last_error' => null], ['id' => (int)$c['id']]); } else { $db->delete('gsc_connections', ['id' => (int)$c['id']]); } }
            Audit::log('gsc_unlinked', null, '', "site $siteId");
            return 0;
        }
        $root = self::connection($accountId);
        if ($root['account_id'] !== null) { throw new GscException('That is not a Google account.'); }
        if (!in_array($propertyUrl, array_column(self::properties($accountId), 'site_url'), true)) { throw new GscException('That property is not available to this Google account.'); }
        $keep = null;
        foreach ($existing as $c) {
            if ($keep === null && ($c['account_id'] !== null || (int)$c['id'] === $accountId)) { $keep = $c; continue; }   // reuse this site's own link (or the account itself when it is the one)
            if ($c['account_id'] === null) { $db->update('gsc_connections', ['site_id' => 0, 'property_url' => '', 'last_status' => 'new', 'last_error' => null], ['id' => (int)$c['id']]); } else { $db->delete('gsc_connections', ['id' => (int)$c['id']]); }
        }
        if ($keep === null) {
            $id = (int)$db->insert('gsc_connections', ['user_id' => (int)$root['user_id'], 'account_id' => $accountId, 'refresh_token_enc' => 'pending', 'label' => '']);
            $db->update('gsc_connections', ['refresh_token_enc' => self::copyToken($root, $id)], ['id' => $id]);
        } else {
            $id = (int)$keep['id'];
            if ($keep['account_id'] !== null && (int)$keep['account_id'] !== $accountId) { $db->update('gsc_connections', ['account_id' => $accountId, 'refresh_token_enc' => self::copyToken($root, $id)], ['id' => $id]); }
        }
        $db->update('gsc_connections', ['site_id' => $siteId, 'property_url' => $propertyUrl, 'last_status' => 'new', 'last_error' => null], ['id' => $id]);
        Audit::log('gsc_linked', null, '', "site $siteId -> $propertyUrl");
        return $id;
    }

    /** The account's refresh token, encrypted again for another connection row (each row has its own encryption context). */
    private static function copyToken(array $root, int $newId): string
    {
        try { return Crypto::encrypt(Crypto::decrypt((string)$root['refresh_token_enc'], 'gsc:' . $root['id']), 'gsc:' . $newId); }
        catch (ConfigException) { throw new GscException('The stored token cannot be decrypted (app_key changed?); connect again.'); }
    }

    public static function disconnect(int $connId): void
    {
        $conn = self::connection($connId);
        if ($conn['account_id'] === null) {   // removing an account removes the links made from it, Search Console and Google Analytics alike (with the Analytics numbers they kept)
            $db = Database::getInstance();
            foreach ($db->fetchAll('SELECT site_id FROM `' . $db->t('ga_links') . '` WHERE account_id = :a', ['a' => $connId]) as $g) { foreach (['ga_links', 'ga_daily', 'ga_rows'] as $t) { $db->delete($t, ['site_id' => (int)$g['site_id']]); } }
            $db->delete('gsc_connections', ['account_id' => $connId]);
        }
        if (self::isService($conn)) { Database::getInstance()->delete('gsc_connections', ['id' => $connId]); Audit::log('gsc_disconnected'); return; }   // its key is not a token: nothing to revoke, and it must never be sent anywhere but Google's token address
        try {   // best effort: tell Google to forget the grant
            SafeHttpClient::default()->request('POST', self::REVOKE, ['headers' => ['Content-Type: application/x-www-form-urlencoded'], 'body' => http_build_query(['token' => Crypto::decrypt((string)$conn['refresh_token_enc'], 'gsc:' . $connId)]), 'follow' => false, 'max_bytes' => 4096, 'timeout' => 10]);
        } catch (\Throwable) {
        }
        Database::getInstance()->delete('gsc_connections', ['id' => $connId]);
        Audit::log('gsc_disconnected');
    }

    /** @return array<string,mixed> */
    private static function api(string $method, string $url, string $token, ?array $json = null): array
    {
        try {
            $res = SafeHttpClient::default()->request($method, $url, [
                'headers' => array_merge(['Authorization: Bearer ' . $token, 'Accept: application/json'], $json !== null ? ['Content-Type: application/json'] : []),
                'body' => $json !== null ? (string)json_encode($json) : '', 'follow' => false, 'max_bytes' => 16777216, 'timeout' => 30, 'accept' => 'application/json',
            ]);
        } catch (FetchException) {
            throw new GscException('Could not reach Google.');
        }
        $j = json_decode((string)$res['body'], true);
        if ($res['status'] === 403) { throw new GscException('Google refused access to that property (is the account a verified owner/user of it?).'); }
        if ($res['status'] === 429 || $res['status'] >= 500) { throw new JobRetryException('Google answered HTTP ' . $res['status'], 600); }
        if ($res['status'] !== 200 || !is_array($j)) { throw new GscException('Google answered HTTP ' . $res['status'] . '.'); }
        return $j;
    }

    // ------------------------------------------------------------------ sync

    /** Job handler: payload {connection_id}. Imports the last 28 days (Search Console data lags about two days). */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['connection_id'] ?? 0);
        $db = Database::getInstance();
        try {
            $conn = self::connection($id);
            if ($conn['property_url'] === '') { throw new GscException('Choose a Search Console property first.'); }
            $token = self::accessToken($conn);
            $end = gmdate('Y-m-d', strtotime('-2 days')); $start = gmdate('Y-m-d', strtotime('-29 days'));
            $url = self::API . '/sites/' . rawurlencode((string)$conn['property_url']) . '/searchAnalytics/query';
            $rows = []; $total = 0;
            for ($offset = 0; $offset < self::MAX_ROWS; $offset += 25000) {
                $j = self::api('POST', $url, $token, ['startDate' => $start, 'endDate' => $end, 'dimensions' => ['date', 'query'], 'rowLimit' => 25000, 'startRow' => $offset]);
                $batch = (array)($j['rows'] ?? []);
                foreach ($batch as $r) {
                    $k = $r['keys'] ?? null;
                    if (!is_array($k) || count($k) < 2 || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string)$k[0])) { continue; }
                    $kw = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$k[1]) ?? ''), 0, 500);
                    if ($kw === '') { continue; }
                    $rows[] = [$kw, max(0, (int)($r['impressions'] ?? 0)), max(0, (int)($r['clicks'] ?? 0)), round(min(999.99, max(0.0, (float)($r['position'] ?? 0))), 2), round(min(999.99, max(0.0, (float)($r['ctr'] ?? 0) * 100)), 2), (string)$k[0]];
                }
                $total += count($batch);
                if (count($batch) < 25000) { break; }
            }
            self::store($rows, (int)$conn['site_id']);
            $pageRows = self::importPages($url, $token, $start, $end, $id, (int)$conn['site_id']);
            $db->update('gsc_connections', ['last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_status' => 'ok', 'last_error' => null, 'rows_synced' => count($rows)], ['id' => $id]);
            return ['message' => 'Search Console synced', 'data' => ['rows' => count($rows), 'page_rows' => $pageRows, 'from' => $start, 'to' => $end]];
        } catch (GscException $e) {
            $msg = mb_substr($e->getMessage(), 0, 250);
            $db->query('UPDATE `' . $db->t('gsc_connections') . "` SET last_sync_at = NOW(), last_status = IF(last_status = 'reauth', 'reauth', 'error'), last_error = :e WHERE id = :i", ['e' => $msg, 'i' => $id]);
            if ($msg !== self::REAUTH) { Alerts::notify('gsc_sync_failed', 'Search Console sync failed: ' . $msg, 'warning', 'gsc' . $id, (int)($conn['site_id'] ?? 0)); }   // a dead sign-in is one alert for the whole account
            throw new JobFailedException($msg, 502);
        }
    }

    /** Query+page rows for the whole window (no date), replacing this connection's previous ones. @return int rows stored */
    private static function importPages(string $url, string $token, string $start, string $end, int $connId, int $siteId): int
    {
        $rows = [];
        for ($offset = 0; $offset < self::MAX_ROWS; $offset += 25000) {
            $j = self::api('POST', $url, $token, ['startDate' => $start, 'endDate' => $end, 'dimensions' => ['query', 'page'], 'rowLimit' => 25000, 'startRow' => $offset]);
            $batch = (array)($j['rows'] ?? []);
            foreach ($batch as $r) {
                $k = $r['keys'] ?? null;
                if (!is_array($k) || count($k) < 2) { continue; }
                $q = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$k[0]) ?? ''), 0, 500);
                $page = (string)$k[1];
                if ($q === '' || strlen($page) > 1000 || !preg_match('#^https?://#i', $page)) { continue; }
                $rows[] = [$q, $page, max(0, (int)($r['impressions'] ?? 0)), max(0, (int)($r['clicks'] ?? 0)), round(min(999.99, max(0.0, (float)($r['ctr'] ?? 0) * 100)), 2), round(min(9999.99, max(0.0, (float)($r['position'] ?? 0))), 2)];
            }
            if (count($batch) < 25000) { break; }
        }
        $db = Database::getInstance();
        $t = $db->t('search_pages');
        $db->transaction(function (Database $db) use ($rows, $t, $connId, $siteId, $start, $end): void {
            $db->query("DELETE FROM `$t` WHERE connection_id = :c", ['c' => $connId]);
            foreach (array_chunk($rows, 500) as $chunk) {
                $ph = []; $bind = [];
                foreach ($chunk as $i => [$q, $page, $imp, $clk, $ctr, $pos]) {
                    $ph[] = "(:s$i, :c$i, :pg$i, :q$i, :i$i, :k$i, :r$i, :p$i, :ws$i, :we$i)";
                    $bind += ["s$i" => $siteId, "c$i" => $connId, "pg$i" => $page, "q$i" => $q, "i$i" => $imp, "k$i" => $clk, "r$i" => $ctr, "p$i" => $pos, "ws$i" => $start, "we$i" => $end];
                }
                $db->query("INSERT INTO `$t` (project_id, connection_id, page, query, impressions, clicks, ctr, position, window_start, window_end) VALUES " . implode(',', $ph)
                    . ' ON DUPLICATE KEY UPDATE impressions = VALUES(impressions), clicks = VALUES(clicks), ctr = VALUES(ctr), position = VALUES(position)', $bind);
            }
        });
        return count($rows);
    }

    /** @param array<int,array{0:string,1:int,2:int,3:float,4:float,5:string}> $rows */
    private static function store(array $rows, int $siteId): void
    {
        $db = Database::getInstance();
        $t = $db->t('analytics_keywords');
        $db->transaction(function (Database $db) use ($rows, $t, $siteId): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                $ph = []; $bind = [];
                foreach ($chunk as $i => [$kw, $imp, $clk, $pos, $ctr, $date]) {
                    $ph[] = "($siteId, :k$i, :i$i, :c$i, :p$i, :r$i, :d$i)";
                    $bind += ["k$i" => $kw, "i$i" => $imp, "c$i" => $clk, "p$i" => $pos, "r$i" => $ctr, "d$i" => $date];
                }
                $db->query("INSERT INTO `$t` (project_id, keyword, impressions, clicks, position, ctr, `date`) VALUES " . implode(',', $ph)
                    . ' ON DUPLICATE KEY UPDATE impressions = VALUES(impressions), clicks = VALUES(clicks), position = VALUES(position), ctr = VALUES(ctr), is_sample = 0', $bind);
            }
        });
    }

    /** Called by the worker: queue a daily sync for every connection that has a property chosen. */
    public static function scheduleDue(): int
    {
        $db = Database::getInstance();
        foreach ($db->fetchAll('SELECT id FROM `' . $db->t('gsc_connections') . "` WHERE account_id IS NULL AND last_status = 'reauth'") as $r) { if (RateLimiter::hit('greauth-remind:' . $r['id'], 1, 86400)['allowed']) { self::reauthAlert((int)$r['id']); } }   // a sign-in that stays broken is mentioned once a day
        $n = 0;
        foreach ($db->fetchAll('SELECT id FROM `' . $db->t('gsc_connections') . "` WHERE property_url <> '' AND last_status <> 'reauth' AND (last_sync_at IS NULL OR last_sync_at < NOW() - INTERVAL 1 DAY)") as $c) {
            $payload = (string)json_encode(['connection_id' => (int)$c['id']]);
            if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('jobs') . "` WHERE type = 'gsc_sync' AND status IN ('queued','running') AND payload = :p", ['p' => $payload])) { Jobs::enqueue('gsc_sync', ['connection_id' => (int)$c['id']], null, 0, 2); $n++; }
        }
        return $n;
    }
}
