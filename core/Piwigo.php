<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * A Piwigo gallery, read through its web service with a per-user API key (Piwigo 14 or newer; Profile, API keys) sent in the X-Piwigo-API header as "<key ID>:<secret>" (Piwigo shows the two parts separately).
 * Only read-only methods are called: pwg.getVersion, pwg.getInfos (counts), pwg.extensions.checkUpdates (does Piwigo or an extension need an update)
 * and pwg.plugins.getList. Piwigo itself refuses write methods that change users, plugins and themes to API keys, and Sitewright never calls one.
 * What the gallery sends is untrusted: cleaned, shortened and shape-checked before it is stored. The key is encrypted at rest and never returned.
 */
final class Piwigo
{
    public const KIND = 'piwigo';
    private const BUDGET_SECONDS = 60;
    private const COUNTS = ['nb_elements' => 'photos', 'nb_categories' => 'albums', 'nb_tags' => 'tags', 'nb_users' => 'users', 'nb_comments' => 'comments', 'nb_unvalidated_comments' => 'comments_waiting'];

    // ------------------------------------------------------------------ connecting

    /** @throws ResponseException */
    public static function connect(int $siteId, string $key): void
    {
        if (!Crypto::configured()) { Response::error('Set app_key first (php bin/gen-key.php); it encrypts the key', 409); }
        $key = trim($key);
        if (preg_match('/^pkid-\d{8}-[a-z0-9]{20}:[a-z0-9]{40}$/i', $key) !== 1) { Validator::fail('api_key', 'needs both parts Piwigo shows when it creates a key: the ID (pkid-, a date and 20 characters) and the secret (40 characters), joined with a colon, like pkid-20260101-aaaaaaaaaaaaaaaaaaaa:bbbb… The secret alone is not accepted by Piwigo'); }
        $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_piwigo') . '` (site_id, key_enc) VALUES (:s, :k) ON DUPLICATE KEY UPDATE key_enc = VALUES(key_enc)', ['s' => $siteId, 'k' => Crypto::encrypt($key, 'piwigo:' . $siteId)]);
        $db->query('DELETE FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);
    }

    public static function disconnect(int $siteId): void
    {
        $db = Database::getInstance();
        $db->query('DELETE FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId]);
        $db->query('DELETE FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);
    }

    private static function key(int $siteId): ?string
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT key_enc FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$r) { return null; }
        try { return Crypto::decrypt((string)$r['key_enc'], 'piwigo:' . $siteId); } catch (\Throwable) { return null; }
    }

    /** @return array{connected:bool,state:?string,error:?string,fetched_at:?string,data:?array} what the page shows (never the key) */
    public static function status(int $siteId): array
    {
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('site_piwigo') . '` WHERE site_id = :s', ['s' => $siteId])) { return ['connected' => false, 'state' => null, 'error' => null, 'fetched_at' => null, 'data' => null]; }
        $r = $db->fetchOne('SELECT state, data, error, fetched_at FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);
        $data = $r && $r['data'] !== null ? json_decode((string)$r['data'], true) : null;   // after a failed check this is still the last good picture
        return ['connected' => true, 'state' => $r['state'] ?? 'unknown', 'error' => $r['error'] ?? null, 'fetched_at' => $r['fetched_at'] ?? null, 'data' => is_array($data) ? $data : null];
    }

    // ------------------------------------------------------------------ reading

    /** Job: payload {site_id}. */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0);
        $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]);
        if (!$site) { throw new JobFailedException('Site no longer exists', 404); }
        $key = self::key($id);
        if ($key === null) { return ['message' => 'No Piwigo key is stored for this site', 'data' => ['skipped' => true]]; }
        $before = self::status($id)['data'] ?? [];
        try {
            $data = self::read((string)$site['base_url'], $key);
        } catch (JobFailedException $e) {
            $msg = mb_substr(str_replace($key, '[hidden]', $e->getMessage()), 0, 240);
            self::save($id, 'error', null, $msg);
            Alerts::notify('site_sync_failed', 'The Piwigo check for ' . $site['name'] . ' failed: ' . $msg, 'warning', 'pwg' . $id, $id);
            throw new JobFailedException($msg, $e->httpStatus);
        }
        self::save($id, 'ok', $data, null);
        self::warn($site, $before, $data);
        return ['message' => 'Read Piwigo ' . ($data['version'] ?? '?'), 'data' => ['version' => $data['version'] ?? null, 'need_update' => $data['need_update'] ?? null]];
    }

    /**
     * @return array<string,mixed> the cleaned picture of the gallery
     * @throws JobFailedException when the gallery is unreachable, is not Piwigo, or refuses the key
     */
    public static function read(string $baseUrl, string $key): array
    {
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $base = rtrim($baseUrl, '/');
        $call = static function (string $method, bool $required) use ($base, $key, $deadline): mixed {
            $fail = static function (string $m, int $s) use ($required, $key): mixed { if ($required) { throw new JobFailedException(str_replace($key, '[hidden]', $m), $s); } return null; };   // the gallery's own words can repeat the key
            if (microtime(true) > $deadline) { return $fail('The gallery took too long to answer', 504); }
            try {
                $res = SafeHttpClient::default()->request('GET', $base . '/ws.php?format=json&method=' . $method, ['headers' => ['Accept: application/json', 'X-Piwigo-API: ' . $key], 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 25, 'accept' => 'application/json']);
            } catch (FetchException $e) { return $fail('Could not reach the gallery: ' . $e->getMessage(), 502); }
            $s = (int)$res['status'];
            if ($s >= 300 && $s < 400) { return $fail('The gallery redirected the API call (check the site address: http vs https, www, a sub-folder)', 502); }
            $j = json_decode((string)$res['body'], true);
            if ($s === 404 || !is_array($j)) { return $fail($s === 404 ? 'This address does not look like a Piwigo gallery (ws.php was not found)' : 'The gallery returned something that is not Piwigo\'s JSON (HTTP ' . $s . ')', 502); }
            if (($j['stat'] ?? '') !== 'ok') {
                $code = (int)($j['err'] ?? 0);
                if ($code === 401 || $code === 403 || $s === 401 || $s === 403) { return $fail('The gallery did not accept the key for administrator access. Check that the key is current and belongs to an administrator (Piwigo: Profile, API keys), and that it has not expired.', 403); }
                return $fail('Piwigo said: ' . (SiteProfile::clean($j['message'] ?? null, 120) ?? 'an error') . ' (' . $method . ')', 502);
            }
            return $j['result'] ?? null;
        };

        $v = $call('pwg.getVersion', true);
        $version = is_string($v) && preg_match('/^[0-9][0-9A-Za-z.+-]{0,29}$/', $v) === 1 ? $v : null;
        if ($version === null) { throw new JobFailedException('The gallery answered, but not like Piwigo\'s version call', 502); }
        $infos = self::named($call('pwg.getInfos', true));   // needs an administrator: the first call that proves the key works
        $out = ['version' => $version, 'need_update' => null, 'extensions_need_update' => null, 'plugins' => [], 'counts' => [], 'first_date' => null];
        foreach (self::COUNTS as $from => $to) { if (isset($infos[$from]) && is_numeric($infos[$from])) { $out['counts'][$to] = max(0, min(2000000000, (int)$infos[$from])); } }
        $fd = $infos['first_date'] ?? null;
        $out['first_date'] = is_string($fd) && preg_match('/^\d{4}-\d{2}-\d{2}/', $fd) === 1 ? substr($fd, 0, 10) : null;

        $u = $call('pwg.extensions.checkUpdates', false);
        if (is_array($u)) {
            foreach (['piwigo_need_update' => 'need_update', 'ext_need_update' => 'extensions_need_update'] as $from => $to) { $out[$to] = is_bool($u[$from] ?? null) ? $u[$from] : null; }
        }
        $pl = $call('pwg.plugins.getList', false);
        foreach (is_array($pl) ? array_slice(array_is_list($pl) ? $pl : [], 0, 200) : [] as $p) {
            if (!is_array($p)) { continue; }
            $name = SiteProfile::clean($p['name'] ?? $p['id'] ?? null, 80);
            if ($name !== null && $name !== '') { $out['plugins'][] = ['name' => $name, 'version' => SiteProfile::clean($p['version'] ?? null, 30), 'state' => in_array($p['state'] ?? '', ['active', 'inactive', 'uninstalled'], true) ? $p['state'] : 'inactive']; }
        }
        return $out;
    }

    /** Piwigo's JSON for a named list is {"infos":[{"name":..,"value":..}]} (some versions nest it under "item"). @return array<string,mixed> */
    private static function named(mixed $result): array
    {
        $list = is_array($result) ? ($result['infos'] ?? $result) : [];
        if (is_array($list) && isset($list['item']) && is_array($list['item'])) { $list = $list['item']; }
        $out = [];
        foreach (is_array($list) ? $list : [] as $row) { if (is_array($row) && is_string($row['name'] ?? null) && array_key_exists('value', $row)) { $out[$row['name']] = $row['value']; } }
        return $out;
    }

    private static function save(int $siteId, string $state, ?array $data, ?string $error): void
    {
        $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_remote') . '` (site_id, kind, state, data, items, fetched_at, error) VALUES (:s, :k, :st, :d, :i, :f, :e)
            ON DUPLICATE KEY UPDATE state = VALUES(state), data = IF(VALUES(state) = \'ok\', VALUES(data), data), items = VALUES(items), fetched_at = VALUES(fetched_at), error = VALUES(error)',
            ['s' => $siteId, 'k' => self::KIND, 'st' => $state, 'd' => $data === null ? null : (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'i' => count($data['plugins'] ?? []), 'f' => gmdate('Y-m-d H:i:s'), 'e' => $error]);
    }

    /** Tell the owner when Piwigo or one of its extensions newly needs an update (not at every check). */
    private static function warn(array $site, array $before, array $now): void
    {
        $parts = [];
        if (($now['need_update'] ?? null) === true && ($before['need_update'] ?? null) !== true) { $parts[] = 'a Piwigo update (installed: ' . $now['version'] . ')'; }
        if (($now['extensions_need_update'] ?? null) === true && ($before['extensions_need_update'] ?? null) !== true) { $parts[] = 'plugin, theme or language updates'; }
        if ($parts) { Alerts::notify('updates_waiting', $site['name'] . ' has ' . implode(' and ', $parts) . ' waiting. Updates fix security problems; install them in Piwigo (Administration, Updates).', 'warning', 'upd' . (int)$site['id'], (int)$site['id']); }
    }

    // ------------------------------------------------------------------ scheduling

    public static function scheduleDue(): int
    {
        $db = Database::getInstance();
        $every = max(10, (int)Config::get('sites.piwigo_minutes'));
        $n = 0;
        $due = $db->fetchAll('SELECT d.site_id FROM `' . $db->t('site_piwigo') . '` d LEFT JOIN `' . $db->t('site_remote') . "` r ON r.site_id = d.site_id AND r.kind = 'piwigo'
            WHERE r.fetched_at IS NULL OR r.fetched_at < UTC_TIMESTAMP() - INTERVAL $every MINUTE");
        foreach ($due as $row) { if (self::openJob((int)$row['site_id']) === null) { Jobs::enqueue('piwigo_sync', ['site_id' => (int)$row['site_id']], null, 0, 1); $n++; } }
        return $n;
    }

    private static function openJob(int $siteId): ?int
    {
        $db = Database::getInstance();
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'piwigo_sync' AND status IN ('queued','running') AND payload = :p", ['p' => (string)json_encode(['site_id' => $siteId])]);
        return $open ? (int)$open['id'] : null;
    }

    public static function queueUnlessOpen(int $siteId, ?int $userId): int
    {
        return self::openJob($siteId) ?? Jobs::enqueue('piwigo_sync', ['site_id' => $siteId], $userId, 0, 1);
    }
}
