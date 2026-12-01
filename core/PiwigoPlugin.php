<?php
declare(strict_types=1);

namespace Sitewright\Core;

use Sitewright\Modules\Monitor\MonitorController;

/**
 * The Sitewright plugin installed in a Piwigo gallery (agent/piwigo/sitewright). Sitewright asks it signed questions (same signature as the WordPress plugin, SiteSync::sign)
 * at plugins/sitewright/api.php. The pairing has its own table because sites.secret_enc means "the WordPress plugin". Everything the plugin sends is untrusted: cleaned and shaped here.
 * The plain API connector (Piwigo) keeps working without the plugin. Consents are the gallery administrator's: Sitewright only reads which are on.
 */
final class PiwigoPlugin
{
    public const MIN_VERSION = '1.0.0';
    public const REDIRECTS_MIN_VERSION = '1.1.0';
    public const WRITE_MIN_VERSION = '1.2.0';
    public const NOINDEX_MIN_VERSION = '1.3.0';
    public const ROBOTS_MIN_VERSION = '1.4.0';
    /** A rule source in Piwigo's own form (a script, then the page in the query: /index.php?/category/old). Only this form may carry a query. */
    public const QUERY_RULE = '~^/[^?#\s]*\?/[^?#\s]*$~';
    public const ROUTE = '/sitewright/v1';
    private const FEATURES = ['read', 'sitemap', 'seo_tags', 'redirects', 'media_write', 'noindex', 'robots'];
    private const COUNTS = ['albums', 'photos', 'photos_public', 'photos_private', 'photos_without_comment'];

    /** @throws ResponseException */
    public static function pair(int $siteId, string $secret): void
    {
        if (!Crypto::configured()) { Response::error('Set app_key first (php bin/gen-key.php); it encrypts the secret', 409); }
        $secret = strtolower(trim($secret));
        if (preg_match('/^[a-f0-9]{64}$/', $secret) !== 1) { Validator::fail('secret', 'is the 64 characters (0-9, a-f) the plugin settings page shows after "Generate secret"'); }
        $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_piwigo_plugin') . '` (site_id, secret_enc) VALUES (:s, :k)
            ON DUPLICATE KEY UPDATE secret_enc = VALUES(secret_enc), plugin_version = NULL, features = NULL, inventory = NULL, sitemap_url = NULL, cursor_seq = 0, rules_hash = NULL, noindex_hash = NULL, last_status = NULL, last_error = NULL, fetched_at = NULL',
            ['s' => $siteId, 'k' => Crypto::encrypt($secret, 'piwigo_plugin:' . $siteId)]);
    }

    public static function paired(int $siteId): bool
    {
        $db = Database::getInstance();
        return $siteId > 0 && $db->fetchOne('SELECT 1 x FROM `' . $db->t('site_piwigo_plugin') . '` WHERE site_id = :s', ['s' => $siteId]) !== null;
    }

    /** Redirect rules changed: have the scheduler look at every paired gallery now (a push only happens where the rule set really differs). */
    public static function markDirty(): void
    {
        try { $db = Database::getInstance(); $db->query('UPDATE `' . $db->t('site_piwigo_plugin') . '` SET fetched_at = NULL'); }
        catch (\Throwable) { }   // an older schema must never break rule editing
    }

    /** The gallery's plugin can write photo text for us: paired, new enough, and its administrator turned `media_write` on (as last read). */
    public static function canWrite(int $siteId): bool
    {
        $st = self::status($siteId);
        return $st['paired'] && ($st['features']['media_write'] ?? false) === true && version_compare((string)($st['version'] ?: '0'), self::WRITE_MIN_VERSION, '>=');
    }

    /** One signed POST to a plugin route that writes (photos, photos/undo, robots). @return array<string,mixed> the plugin's answer @throws JobFailedException @throws JobRetryException */
    public static function post(int $siteId, string $route, array $body, string $consent = 'media_write'): array
    {
        return self::call($siteId, 'POST', $route, $body, $consent);
    }

    /** One signed call to any plugin route (a GET of /robots, say). @param string $consent the switch named in the message when the administrator has it off @return array<string,mixed> @throws JobFailedException @throws JobRetryException */
    public static function call(int $siteId, string $method, string $route, ?array $body, string $consent): array
    {
        $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]);
        $row = $db->fetchOne('SELECT secret_enc FROM `' . $db->t('site_piwigo_plugin') . '` WHERE site_id = :i', ['i' => $siteId]);
        if (!$site || !$row) { throw new JobFailedException('This site has no Sitewright plugin for Piwigo paired', 404); }
        try { $secret = Crypto::decrypt((string)$row['secret_enc'], 'piwigo_plugin:' . $siteId); }
        catch (ConfigException) { throw new JobFailedException('The stored plugin secret cannot be read (app_key changed?): pair the plugin again.', 409); }
        $r = self::request($site, $secret, $route, [], $method, $body);
        if ($r['status'] === 403 && ($r['data']['code'] ?? '') === 'sitewright_consent') { throw new JobFailedException('The gallery administrator has not turned on "' . $consent . '" in the Sitewright plugin settings.', 403); }
        if ($r['status'] === 409 && is_string($r['data']['message'] ?? null)) { throw new JobFailedException(self::clean($r['data']['message'], 300), 409); }
        if ($r['status'] !== 200) { self::fail($r['status'], $site); }
        return $r['data'];
    }

    public static function unpair(int $siteId): void
    {
        $db = Database::getInstance();
        $db->query('DELETE FROM `' . $db->t('site_piwigo_plugin') . '` WHERE site_id = :s', ['s' => $siteId]);
    }

    /** @return array{paired:bool,version:?string,features:array<string,bool>,inventory:?array,sitemap_url:?string,last_status:?string,last_error:?string,fetched_at:?string} never the secret */
    public static function status(int $siteId): array
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT plugin_version, features, inventory, sitemap_url, last_status, last_error, fetched_at FROM `' . $db->t('site_piwigo_plugin') . '` WHERE site_id = :s', ['s' => $siteId]);
        $off = array_fill_keys(self::FEATURES, false);
        if (!$r) { return ['paired' => false, 'version' => null, 'features' => $off, 'inventory' => null, 'sitemap_url' => null, 'last_status' => null, 'last_error' => null, 'fetched_at' => null]; }
        $f = $r['features'] !== null ? json_decode((string)$r['features'], true) : null; $inv = $r['inventory'] !== null ? json_decode((string)$r['inventory'], true) : null;
        return ['paired' => true, 'version' => $r['plugin_version'], 'features' => is_array($f) ? array_replace($off, $f) : $off, 'inventory' => is_array($inv) ? $inv : null,
            'sitemap_url' => $r['sitemap_url'], 'last_status' => $r['last_status'], 'last_error' => $r['last_error'], 'fetched_at' => $r['fetched_at']];
    }

    /** The sitemap the plugin publishes, when the gallery is paired and its `sitemap` switch is on: the audit reads it besides what robots.txt lists. @return list<string> */
    public static function sitemapsFor(int $siteId): array
    {
        $st = self::status($siteId);
        return $st['paired'] && ($st['features']['sitemap'] ?? false) === true && is_string($st['sitemap_url']) ? [$st['sitemap_url']] : [];
    }

    /** Job handler: payload {site_id}. */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0); $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]);
        $row = $db->fetchOne('SELECT secret_enc, cursor_seq, last_status, rules_hash, noindex_hash FROM `' . $db->t('site_piwigo_plugin') . '` WHERE site_id = :i', ['i' => $id]);
        if (!$site || !$row) { throw new JobFailedException('This site has no Sitewright plugin for Piwigo paired', 404); }
        self::save($id, ['fetched_at' => gmdate('Y-m-d H:i:s')]);   // the time of this attempt: a gallery that is down or failing is asked again after the interval, not every minute
        try {
            $secret = Crypto::decrypt((string)$row['secret_enc'], 'piwigo_plugin:' . $id);
            $st = self::request($site, $secret, '/status', []);
            if ($st['status'] !== 200) { self::fail($st['status'], $site); }
            $d = $st['data']; $version = mb_substr((string)($d['plugin_version'] ?? ''), 0, 20);
            if (version_compare($version ?: '0', self::MIN_VERSION, '<')) {
                self::save($id, ['plugin_version' => $version ?: null, 'last_status' => 'error', 'last_error' => 'Update the Sitewright plugin on the gallery to ' . self::MIN_VERSION . ' or newer first.', 'fetched_at' => gmdate('Y-m-d H:i:s')]);
                return ['message' => 'Plugin too old', 'data' => ['version' => $version]];
            }
            $features = []; foreach (self::FEATURES as $f) { $features[$f] = ($d['features'][$f] ?? false) === true; }
            $set = ['plugin_version' => $version, 'features' => json_encode($features), 'sitemap_url' => self::ownUrl($d['sitemap_url'] ?? null, (string)$site['base_url']), 'last_status' => 'ok', 'last_error' => null, 'fetched_at' => gmdate('Y-m-d H:i:s')];
            $stored = 0;
            if ($features['read']) {
                [$stored, $cursor] = self::pull404s($id, (int)$row['cursor_seq'], $site, $secret);
                $set['cursor_seq'] = $cursor;
                $inv = self::optional($site, $secret, '/inventory', []);
                if ($inv !== null) { $c = []; foreach (self::COUNTS as $k) { if (isset($inv[$k]) && is_numeric($inv[$k])) { $c[$k] = max(0, min(2000000000, (int)$inv[$k])); } } $set['inventory'] = json_encode($c); }
            }
            $pushed = false;
            if ($features['redirects'] && version_compare($version, self::REDIRECTS_MIN_VERSION, '>=')) { [$pushed, $set['rules_hash']] = self::pushRules($id, $site, $secret, (string)($row['rules_hash'] ?? '')); }
            elseif (!$features['redirects']) { $set['rules_hash'] = null; }   // switched off: when it is switched on again the rules go out again
            if ($features['noindex'] && version_compare($version, self::NOINDEX_MIN_VERSION, '>=')) { [, $set['noindex_hash']] = self::pushNoindex($id, $site, $secret, (string)($row['noindex_hash'] ?? '')); }
            elseif (!$features['noindex']) { $set['noindex_hash'] = null; }
            self::save($id, $set);
            return ['message' => 'Checked', 'data' => ['version' => $version, 'features' => $features, 'not_found' => $stored, 'rules_pushed' => $pushed]];
        } catch (JobFailedException $e) {
            self::save($id, ['last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 250), 'fetched_at' => gmdate('Y-m-d H:i:s')]);
            if ($row['last_status'] !== 'error') { Alerts::notify('site_sync_failed', "The Sitewright plugin on {$site['name']} could not be read: " . $e->getMessage(), 'warning', 'piwigoplugin' . $id, $id); }
            throw $e;
        }
    }

    /** Sends the site's active redirect rules when they differ from the last push. One signed call; the plugin refuses what is unsafe and says how many it kept. @return array{0:bool,1:string} pushed, hash */
    private static function pushRules(int $id, array $site, string $secret, string $lastHash): array
    {
        $db = Database::getInstance();
        $rules = array_map(static fn (array $r): array => ['source' => $r['source_url'], 'target' => $r['target_url'], 'type' => (int)$r['redirect_type']],
            $db->fetchAll('SELECT source_url, target_url, redirect_type FROM `' . $db->t('redirections') . "` WHERE project_id = :p AND status = 'active' AND redirect_type IN ('301','308','410') ORDER BY id LIMIT 1000", ['p' => $id]));
        $hash = hash('sha256', json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if ($hash === $lastHash) { return [false, $hash]; }
        $r = self::request($site, $secret, '/redirects', [], 'POST', ['rules' => $rules, 'version' => $hash]);
        if ($r['status'] !== 200) { self::fail($r['status'], $site); }
        return [true, $hash];
    }

    /** Sends the site's do-not-index rules when they differ from the last push. @return array{0:bool,1:string} pushed, hash */
    private static function pushNoindex(int $id, array $site, string $secret, string $lastHash): array
    {
        $rules = SiteRules::noindexFor($id); $hash = hash('sha256', json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if ($hash === $lastHash) { return [false, $hash]; }
        $r = self::request($site, $secret, '/noindex', [], 'POST', ['rules' => $rules, 'version' => $hash]);
        if ($r['status'] !== 200) { self::fail($r['status'], $site); }
        return [true, $hash];
    }

    /** @return array{0:int,1:int} rows stored, new cursor */
    private static function pull404s(int $id, int $cursor, array $site, string $secret): array
    {
        $db = Database::getInstance(); $t = $db->t('404_monitor'); $stored = 0;
        for ($page = 0; $page < 10; $page++) {
            $r = self::optional($site, $secret, '/404s', ['since_seq' => $cursor, 'limit' => 500]);
            if ($r === null) { break; }
            $items = is_array($r['items'] ?? null) ? $r['items'] : [];
            foreach ($items as $it) {
                if (!is_array($it)) { continue; }
                $cursor = max($cursor, (int)($it['seq'] ?? 0));
                $uri = self::clean($it['uri'] ?? '', 1000);
                if ($uri === '' || $uri[0] !== '/' || MonitorController::ignored($uri)) { continue; }   // plugin data is untrusted: only paths, minus ignored ones
                $ref = self::clean($it['referer'] ?? '', 1000); $ref = preg_match('#^https?://#i', $ref) ? $ref : null;
                $seen = strtotime((string)($it['last_seen'] ?? '')) ?: time();
                $db->query("INSERT INTO `$t` (project_id, uri, referer, hits, last_accessed) VALUES (:p, :u, :r, :h, :l)
                    ON DUPLICATE KEY UPDATE hits = VALUES(hits), last_accessed = VALUES(last_accessed), referer = COALESCE(VALUES(referer), referer)",
                    ['p' => $id, 'u' => $uri, 'r' => $ref, 'h' => max(1, min(2000000000, (int)($it['hits'] ?? 1))), 'l' => gmdate('Y-m-d H:i:s', $seen)]);
                $stored++;
            }
            $cursor = max($cursor, (int)($r['max_seq'] ?? 0));
            if (count($items) < 500) { break; }
        }
        return [$stored, $cursor];
    }

    /** An optional route: a consent that is off (403) is normal and gives null; anything else wrong is an error. */
    private static function optional(array $site, string $secret, string $route, array $query): ?array
    {
        $r = self::request($site, $secret, $route, $query);
        if ($r['status'] === 403 && ($r['data']['code'] ?? '') === 'sitewright_consent') { return null; }
        if ($r['status'] !== 200) { self::fail($r['status'], $site); }
        return $r['data'];
    }

    /** One signed GET. @return array{status:int,data:array} @throws JobRetryException when the gallery cannot be reached or is failing */
    private static function request(array $site, string $secret, string $route, array $query, string $method = 'GET', ?array $json = null): array
    {
        Jobs::touch(); $body = $json === null ? '' : (string)json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $route = self::ROUTE . $route; $t = time(); $n = bin2hex(random_bytes(12));
        $url = rtrim((string)$site['base_url'], '/') . '/plugins/sitewright/api.php?route=' . rawurlencode($route) . ($query ? '&' . http_build_query($query) : '') . '&_sw=' . bin2hex(random_bytes(6));   // the one-off parameter beats a cache in front of the gallery
        $headers = ['Accept: application/json', 'Cache-Control: no-cache, no-store', 'X-Sitewright-Signature: t=' . $t . ',n=' . $n . ',s=' . SiteSync::sign($secret, $method, $route, $t, $n, $body)];
        if ($method !== 'GET') { $headers[] = 'Content-Type: application/json'; }
        try { $res = SafeHttpClient::default()->request($method, $url, ['headers' => $headers, 'body' => $json === null ? null : $body, 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 25, 'accept' => 'application/json']); }
        catch (FetchException $e) { throw new JobRetryException('Could not reach the gallery: ' . $e->getMessage(), 300); }
        $s = (int)$res['status'];
        if ($s >= 500 || $s === 429) { throw new JobRetryException("The gallery answered HTTP $s", 300); }
        $data = json_decode((string)$res['body'], true);
        return ['status' => $s, 'data' => is_array($data) ? $data : []];
    }

    private static function fail(int $status, array $site): never
    {
        throw new JobFailedException(match (true) {
            $status === 401 => 'The plugin did not accept the secret: copy it again from the plugin settings in Piwigo (Generate secret makes a new one) and pair again.',
            $status === 404 => 'The Sitewright plugin was not found at ' . rtrim((string)$site['base_url'], '/') . '/plugins/sitewright/api.php: install it and activate it in Piwigo, and check the site address.',
            $status >= 300 && $status < 400 => 'The gallery redirected the plugin call (check the site address: http or https, www, a path).',
            default => "The gallery answered HTTP $status",
        }, 502);
    }

    private static function ownUrl(mixed $v, string $base): ?string
    {
        if (!is_string($v) || mb_strlen($v) > 500 || preg_match('#^https?://#i', $v) !== 1) { return null; }
        $same = static fn (string $part): bool => strtolower((string)parse_url($v, $part === 'host' ? PHP_URL_HOST : PHP_URL_SCHEME)) === strtolower((string)parse_url($base, $part === 'host' ? PHP_URL_HOST : PHP_URL_SCHEME));
        return $same('host') && $same('scheme') ? $v : null;   // the scheme too: a gallery behind a proxy that hides https would print http addresses
    }

    private static function clean(mixed $v, int $max): string
    {
        return is_string($v) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $v) ?? ''), 0, $max) : '';
    }

    private static function save(int $siteId, array $set): void
    {
        $db = Database::getInstance(); $cols = []; $bind = ['s' => $siteId];
        foreach ($set as $k => $v) { $cols[] = "`$k` = :$k"; $bind[$k] = $v; }
        $db->query('UPDATE `' . $db->t('site_piwigo_plugin') . '` SET ' . implode(', ', $cols) . ' WHERE site_id = :s', $bind);
    }

    public static function scheduleDue(): int
    {
        $db = Database::getInstance(); $every = max(10, (int)Config::get('sites.piwigo_minutes')); $n = 0;
        $due = $db->fetchAll('SELECT p.site_id FROM `' . $db->t('site_piwigo_plugin') . '` p JOIN `' . $db->t('sites') . "` s ON s.id = p.site_id WHERE p.fetched_at IS NULL OR p.fetched_at < UTC_TIMESTAMP() - INTERVAL $every MINUTE");
        foreach ($due as $row) { if (self::openJob((int)$row['site_id']) === null) { Jobs::enqueue('piwigo_plugin_sync', ['site_id' => (int)$row['site_id']], null, 0, 1); $n++; } }
        return $n;
    }

    private static function openJob(int $siteId): ?int
    {
        $db = Database::getInstance();
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'piwigo_plugin_sync' AND status IN ('queued','running') AND payload = :p", ['p' => (string)json_encode(['site_id' => $siteId])]);
        return $open ? (int)$open['id'] : null;
    }

    public static function queueUnlessOpen(int $siteId, ?int $userId): int
    {
        return self::openJob($siteId) ?? Jobs::enqueue('piwigo_plugin_sync', ['site_id' => $siteId], $userId, 0, 1);
    }
}
