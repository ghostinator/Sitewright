<?php
declare(strict_types=1);

namespace Sitewright\Core;

use Sitewright\Modules\Monitor\MonitorController;

/**
 * The Sitewright plugin installed in a Discourse forum (github.com/ghostinator/sitewright-discourse). Sitewright asks it signed questions (same signature as the WordPress and Piwigo
 * plugins, SiteSync::sign) at /sitewright/v1/...; it never calls out. Sitewright makes the secret (shown once, pasted into the forum's settings). Everything the plugin sends is
 * untrusted: cleaned and shaped here. The admin API connector (Discourse) works without the plugin.
 */
final class DiscoursePlugin
{
    public const MIN_VERSION = '1.0.0';
    public const ROUTE = '/sitewright/v1';
    private const FEATURES = ['read', 'noindex'];
    private const EVERY_MINUTES = 60;

    /** Makes (or replaces) the secret and returns it: it is shown once. @throws ResponseException */
    public static function pair(int $siteId): string
    {
        if (!Crypto::configured()) { Response::error('Set app_key first (php bin/gen-key.php); it encrypts the secret', 409); }
        $secret = bin2hex(random_bytes(32)); $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_discourse_plugin') . '` (site_id, secret_enc) VALUES (:s, :k)
            ON DUPLICATE KEY UPDATE secret_enc = VALUES(secret_enc), plugin_version = NULL, discourse_version = NULL, features = NULL, cursor_seq = 0, noindex_hash = NULL, last_status = NULL, last_error = NULL, fetched_at = NULL',
            ['s' => $siteId, 'k' => Crypto::encrypt($secret, 'discourse_plugin:' . $siteId)]);
        return $secret;
    }

    public static function unpair(int $siteId): void
    {
        $db = Database::getInstance();
        $db->query('DELETE FROM `' . $db->t('site_discourse_plugin') . '` WHERE site_id = :s', ['s' => $siteId]);
    }

    /** @return array{paired:bool,version:?string,discourse_version:?string,features:array<string,bool>,last_status:?string,last_error:?string,fetched_at:?string} never the secret */
    public static function status(int $siteId): array
    {
        $db = Database::getInstance(); $off = array_fill_keys(self::FEATURES, false);
        $r = $db->fetchOne('SELECT plugin_version, discourse_version, features, last_status, last_error, fetched_at FROM `' . $db->t('site_discourse_plugin') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$r) { return ['paired' => false, 'version' => null, 'discourse_version' => null, 'features' => $off, 'last_status' => null, 'last_error' => null, 'fetched_at' => null]; }
        $f = $r['features'] !== null ? json_decode((string)$r['features'], true) : null;
        return ['paired' => true, 'version' => $r['plugin_version'], 'discourse_version' => $r['discourse_version'], 'features' => is_array($f) ? array_replace($off, $f) : $off,
            'last_status' => $r['last_status'], 'last_error' => $r['last_error'], 'fetched_at' => $r['fetched_at']];
    }

    /** Job handler: payload {site_id}. Asks the plugin who it is, pulls the not-found paths when the forum's owner allowed it, and sends the do-not-index rules when they changed. */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0); $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]);
        $row = $db->fetchOne('SELECT secret_enc, cursor_seq, last_status, noindex_hash FROM `' . $db->t('site_discourse_plugin') . '` WHERE site_id = :i', ['i' => $id]);
        if (!$site || !$row) { throw new JobFailedException('This forum has no Sitewright plugin paired', 404); }
        self::save($id, ['fetched_at' => gmdate('Y-m-d H:i:s')]);   // the time of this attempt: a forum that is down or failing is asked again after the interval, not every minute
        try {
            $secret = Crypto::decrypt((string)$row['secret_enc'], 'discourse_plugin:' . $id);
            $st = self::request($site, $secret, '/status');
            if ($st['status'] !== 200) { self::fail($st, $site); }
            $d = $st['data']; $version = self::clean($d['plugin_version'] ?? '', 20);
            if (version_compare($version ?: '0', self::MIN_VERSION, '<')) {
                self::save($id, ['plugin_version' => $version ?: null, 'last_status' => 'error', 'last_error' => 'Update the Sitewright plugin in the forum to ' . self::MIN_VERSION . ' or newer first.']);
                return ['message' => 'Plugin too old', 'data' => ['version' => $version]];
            }
            $features = []; foreach (self::FEATURES as $f) { $features[$f] = ($d['features'][$f] ?? false) === true; }
            $set = ['plugin_version' => $version, 'discourse_version' => self::clean($d['discourse_version'] ?? '', 40) ?: null, 'features' => json_encode($features), 'last_status' => 'ok', 'last_error' => null];
            $stored = 0;
            if ($features['read']) { [$stored, $set['cursor_seq']] = self::pull404s($id, (int)$row['cursor_seq'], $site, $secret); }
            if ($features['noindex']) {
                $rules = SiteRules::noindexFor($id); $hash = hash('sha256', json_encode($rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                if ($hash !== (string)($row['noindex_hash'] ?? '')) {
                    $r = self::request($site, $secret, '/noindex', [], 'POST', ['rules' => $rules, 'version' => $hash]);
                    if ($r['status'] !== 200) { self::fail($r, $site); }
                }
                $set['noindex_hash'] = $hash;
            } else { $set['noindex_hash'] = null; }   // switched off: when it is switched on again the rules go out again
            self::save($id, $set);
            return ['message' => 'Checked', 'data' => ['version' => $version, 'features' => $features, 'not_found' => $stored]];
        } catch (JobFailedException $e) {
            self::save($id, ['last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 250)]);
            if ($row['last_status'] !== 'error') { Alerts::notify('site_sync_failed', "The Sitewright plugin in {$site['name']} could not be read: " . $e->getMessage(), 'warning', 'discourseplugin' . $id, $id); }
            throw $e;
        }
    }

    /** @return array{0:int,1:int} rows stored, new cursor */
    private static function pull404s(int $id, int $cursor, array $site, string $secret): array
    {
        $db = Database::getInstance(); $t = $db->t('404_monitor'); $stored = 0;
        for ($page = 0; $page < 10; $page++) {
            $r = self::request($site, $secret, '/404s', ['since_seq' => $cursor, 'limit' => 500]);
            if ($r['status'] === 403 && ($r['data']['code'] ?? '') === 'sitewright_consent') { break; }
            if ($r['status'] !== 200) { self::fail($r, $site); }
            $items = is_array($r['data']['items'] ?? null) ? $r['data']['items'] : [];
            foreach ($items as $it) {
                if (!is_array($it)) { continue; }
                $cursor = max($cursor, (int)($it['seq'] ?? 0));
                $uri = self::clean($it['uri'] ?? '', 1000);
                if ($uri === '' || $uri[0] !== '/' || MonitorController::ignored($uri)) { continue; }   // plugin data is untrusted: only paths, minus ignored ones
                $seen = strtotime((string)($it['last_seen'] ?? '')) ?: time();
                $db->query("INSERT INTO `$t` (project_id, uri, referer, hits, last_accessed) VALUES (:p, :u, NULL, :h, :l)
                    ON DUPLICATE KEY UPDATE hits = VALUES(hits), last_accessed = VALUES(last_accessed)",
                    ['p' => $id, 'u' => $uri, 'h' => max(1, min(2000000000, (int)($it['hits'] ?? 1))), 'l' => gmdate('Y-m-d H:i:s', $seen)]);
                $stored++;
            }
            $cursor = max($cursor, (int)($r['data']['max_seq'] ?? 0));
            if (count($items) < 500) { break; }
        }
        return [$stored, $cursor];
    }

    /** One signed call. @return array{status:int,data:array} @throws JobRetryException when the forum cannot be reached, is failing or has seen this signature before */
    private static function request(array $site, string $secret, string $route, array $query = [], string $method = 'GET', ?array $json = null): array
    {
        Jobs::touch(); $body = $json === null ? '' : (string)json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $route = self::ROUTE . $route; $t = time(); $n = bin2hex(random_bytes(12));
        $url = rtrim((string)$site['base_url'], '/') . $route . '?' . http_build_query($query + ['_sw' => bin2hex(random_bytes(6))]);   // the one-off parameter beats a cache in front of the forum; the signature does not cover it
        $headers = ['Accept: application/json', 'Cache-Control: no-cache, no-store', 'X-Sitewright-Signature: t=' . $t . ',n=' . $n . ',s=' . SiteSync::sign($secret, $method, $route, $t, $n, $body)];
        if ($method !== 'GET') { $headers[] = 'Content-Type: application/json'; }
        try { $res = SafeHttpClient::default()->request($method, $url, ['headers' => $headers, 'body' => $json === null ? null : $body, 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 25, 'accept' => 'application/json']); }
        catch (FetchException $e) { throw new JobRetryException('Could not reach the forum: ' . $e->getMessage(), 300); }
        $s = (int)$res['status']; $data = json_decode((string)$res['body'], true); $data = is_array($data) ? $data : [];
        if ($s >= 500 || $s === 429 || ($s === 401 && ($data['message'] ?? '') === 'Replay')) { throw new JobRetryException("The forum answered HTTP $s", 300); }
        return ['status' => $s, 'data' => $data];
    }

    private static function fail(array $r, array $site): never
    {
        $status = $r['status']; $m = (string)($r['data']['message'] ?? '');
        throw new JobFailedException(match (true) {
            $status === 401 && $m === 'Stale signature' => 'The clocks differ by more than 5 minutes. Sitewright\'s clock says ' . gmdate('H:i:s') . ' UTC; check the date and time of the forum\'s server.',
            $status === 401 => 'The plugin did not accept the secret: paste the one Sitewright showed into the forum\'s sitewright_secret setting (no spaces), or press Connect again for a new one.',
            $status === 404 => 'The Sitewright plugin did not answer at ' . rtrim((string)$site['base_url'], '/') . '/sitewright/v1: install it, then turn on sitewright_enabled in the forum\'s settings.',
            $status >= 300 && $status < 400 => 'The forum redirected the plugin call (check the site address: http or https, www, a path).',
            default => "The forum answered HTTP $status",
        }, 502);
    }

    private static function clean(mixed $v, int $max): string
    {
        return is_string($v) ? mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $v) ?? ''), 0, $max) : '';
    }

    private static function save(int $siteId, array $set): void
    {
        $db = Database::getInstance(); $cols = []; $bind = ['s' => $siteId];
        foreach ($set as $k => $v) { $cols[] = "`$k` = :$k"; $bind[$k] = $v; }
        $db->query('UPDATE `' . $db->t('site_discourse_plugin') . '` SET ' . implode(', ', $cols) . ' WHERE site_id = :s', $bind);
    }

    public static function scheduleDue(): int
    {
        $db = Database::getInstance(); $n = 0;
        $due = $db->fetchAll('SELECT p.site_id FROM `' . $db->t('site_discourse_plugin') . '` p JOIN `' . $db->t('sites') . '` s ON s.id = p.site_id WHERE p.fetched_at IS NULL OR p.fetched_at < UTC_TIMESTAMP() - INTERVAL ' . self::EVERY_MINUTES . ' MINUTE');
        foreach ($due as $row) { if (self::openJob((int)$row['site_id']) === null) { Jobs::enqueue('discourse_plugin_sync', ['site_id' => (int)$row['site_id']], null, 0, 1); $n++; } }
        return $n;
    }

    private static function openJob(int $siteId): ?int
    {
        $db = Database::getInstance();
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'discourse_plugin_sync' AND status IN ('queued','running') AND payload = :p", ['p' => (string)json_encode(['site_id' => $siteId])]);
        return $open ? (int)$open['id'] : null;
    }

    public static function queueUnlessOpen(int $siteId, ?int $userId): int
    {
        return self::openJob($siteId) ?? Jobs::enqueue('discourse_plugin_sync', ['site_id' => $siteId], $userId, 0, 1);
    }
}
