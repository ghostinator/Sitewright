<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * A Discourse forum, read through its admin API (no plugin to install). The owner creates an API key in Discourse (Admin, API, New API key) with a
 * read-only scope and gives Sitewright the key and the user name it belongs to. Only GET requests are ever made. What is read: the installed and latest
 * Discourse version, plugins, themes and components that are behind their source, the problems Discourse lists on its admin dashboard, and the public
 * community counts from /about.json. Everything the forum sends is untrusted: it is cut to length, stripped of markup and control characters, and
 * checked for shape before it is stored. The key is encrypted at rest and never returned or logged.
 */
final class Discourse
{
    public const KIND = 'discourse';
    private const BUDGET_SECONDS = 60;

    // ------------------------------------------------------------------ connecting

    /** @throws ResponseException */
    public static function connect(int $siteId, string $user, string $key): void
    {
        if (!Crypto::configured()) { Response::error('Set app_key first (php bin/gen-key.php); it encrypts the key', 409); }
        $user = trim($user); $key = trim($key);
        if (preg_match('/^[A-Za-z0-9_.-]{1,60}$/', $user) !== 1) { Validator::fail('api_user', 'is the Discourse user name the key belongs to (letters, digits, _ . -)'); }
        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $key) !== 1) { Validator::fail('api_key', 'does not look like a Discourse API key (16 to 128 letters and digits, no spaces)'); }
        $db = Database::getInstance();
        $enc = Crypto::encrypt($key, 'discourse:' . $siteId);
        $db->query('INSERT INTO `' . $db->t('site_discourse') . '` (site_id, api_user, key_enc) VALUES (:s, :u, :k) ON DUPLICATE KEY UPDATE api_user = VALUES(api_user), key_enc = VALUES(key_enc)', ['s' => $siteId, 'u' => $user, 'k' => $enc]);
        $db->query('DELETE FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);   // a new key: forget what the old one read
    }

    public static function disconnect(int $siteId): void
    {
        $db = Database::getInstance();
        $db->query('DELETE FROM `' . $db->t('site_discourse') . '` WHERE site_id = :s', ['s' => $siteId]);
        $db->query('DELETE FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);
    }

    /** @return array{user:string,key:string}|null */
    private static function credentials(int $siteId): ?array
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT api_user, key_enc FROM `' . $db->t('site_discourse') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$r) { return null; }
        try { return ['user' => (string)$r['api_user'], 'key' => Crypto::decrypt((string)$r['key_enc'], 'discourse:' . $siteId)]; }
        catch (\Throwable) { return null; }
    }

    /** @return array{connected:bool,api_user:?string,state:?string,error:?string,fetched_at:?string,data:?array} what the page shows (never the key) */
    public static function status(int $siteId): array
    {
        $db = Database::getInstance();
        $c = $db->fetchOne('SELECT api_user FROM `' . $db->t('site_discourse') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$c) { return ['connected' => false, 'api_user' => null, 'state' => null, 'error' => null, 'fetched_at' => null, 'data' => null]; }
        $r = $db->fetchOne('SELECT state, data, error, fetched_at FROM `' . $db->t('site_remote') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => self::KIND]);
        $data = $r && $r['data'] !== null ? json_decode((string)$r['data'], true) : null;   // after a failed check this is still the last good picture
        return ['connected' => true, 'api_user' => (string)$c['api_user'], 'state' => $r['state'] ?? 'unknown', 'error' => $r['error'] ?? null, 'fetched_at' => $r['fetched_at'] ?? null, 'data' => is_array($data) ? $data : null];
    }

    // ------------------------------------------------------------------ reading

    /** Job: payload {site_id}. */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0);
        $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]);
        if (!$site) { throw new JobFailedException('Site no longer exists', 404); }
        $cred = self::credentials($id);
        if ($cred === null) { return ['message' => 'No Discourse key is stored for this site', 'data' => ['skipped' => true]]; }
        $before = self::status($id)['data'] ?? [];
        try {
            $data = self::read((string)$site['base_url'], $cred['user'], $cred['key']);
        } catch (JobFailedException $e) {
            $msg = mb_substr(str_replace($cred['key'], '[hidden]', $e->getMessage()), 0, 240);
            self::save($id, 'error', null, $msg);
            Alerts::notify('site_sync_failed', 'The Discourse check for ' . $site['name'] . ' failed: ' . $msg, 'warning', 'disc' . $id, $id);
            throw new JobFailedException($msg, $e->httpStatus);
        }
        self::save($id, 'ok', $data, null);
        self::warn($site, $before, $data);
        return ['message' => 'Read Discourse ' . ($data['installed'] ?? '?'), 'data' => ['installed' => $data['installed'] ?? null, 'behind' => $data['behind'] ?? 0]];
    }

    /**
     * @return array<string,mixed> the cleaned picture of the forum
     * @throws JobFailedException when the forum is unreachable, is not Discourse, or refuses the key
     */
    public static function read(string $baseUrl, string $user, string $key): array
    {
        $deadline = microtime(true) + self::BUDGET_SECONDS;
        $base = rtrim($baseUrl, '/');
        $get = static function (string $path, bool $required) use ($base, $user, $key, $deadline): ?array {
            if (microtime(true) > $deadline) { if ($required) { throw new JobFailedException('The forum took too long to answer', 504); } return null; }
            try {
                $res = SafeHttpClient::default()->request('GET', $base . $path, ['headers' => ['Accept: application/json', 'Api-Key: ' . $key, 'Api-Username: ' . $user], 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 25, 'accept' => 'application/json']);
            } catch (FetchException $e) {
                if ($required) { throw new JobFailedException('Could not reach the forum: ' . $e->getMessage(), 502); }
                return null;
            }
            $s = (int)$res['status'];
            if ($s >= 300 && $s < 400) { if ($required) { throw new JobFailedException('The forum redirected the API call (check the site address: http vs https, www)', 502); } return null; }
            if ($s === 401 || $s === 403) { if ($required) { throw new JobFailedException('The forum refused the key. Check that the key is current, belongs to the user name given, and that the user is an administrator (a read-only scope is enough).', 403); } return null; }
            if ($s === 404) {
                if (!$required) { return null; }
                // Discourse answers "not found" (not "forbidden") to anyone who is not an administrator, in its own JSON error shape
                $e = json_decode((string)$res['body'], true);
                if (is_array($e) && isset($e['error_type'])) { throw new JobFailedException('The forum did not accept the key for administrator access (Discourse answers "not found" to anyone who is not an administrator). Check that the key is current, that the user name is the one the key was created for, and that the user is an administrator.', 403); }
                throw new JobFailedException('This address does not look like a Discourse forum (its admin API answered "not found")', 502);
            }
            if ($s !== 200) { if ($required) { throw new JobFailedException('The forum answered HTTP ' . $s, 502); } return null; }
            $j = json_decode((string)$res['body'], true);
            if (!is_array($j)) { if ($required) { throw new JobFailedException('The forum returned something that is not JSON', 502); } return null; }
            return $j;
        };

        $v = $get('/admin/version_check.json', true);
        $installed = self::version($v['installed_version'] ?? null);
        if ($installed === null) { throw new JobFailedException('The forum answered, but not like Discourse\'s version check', 502); }
        $latest = self::version($v['latest_version'] ?? null);
        $behind = $latest !== null ? max(0, min(9999, (int)($v['missing_versions_count'] ?? 0))) : 0;
        $out = [
            'software' => 'Discourse', 'installed' => $installed, 'latest' => $latest, 'behind' => $behind,
            'version_pending' => ($v['version_check_pending'] ?? false) === true, 'stale' => ($v['stale_data'] ?? false) === true,
            'plugins' => [], 'themes_behind' => [], 'themes_total' => 0, 'problems' => [], 'stats' => [], 'title' => null,
        ];

        $pl = $get('/admin/plugins.json', false);
        foreach (is_array($pl['plugins'] ?? null) ? array_slice($pl['plugins'], 0, 200) : [] as $p) {
            if (!is_array($p)) { continue; }
            $name = SiteProfile::clean($p['name'] ?? $p['id'] ?? null, 80);
            if ($name !== null && $name !== '') { $out['plugins'][] = ['name' => $name, 'version' => SiteProfile::clean($p['version'] ?? null, 30), 'enabled' => ($p['enabled'] ?? false) === true]; }
        }

        $th = $get('/admin/themes.json', false);
        foreach (is_array($th['themes'] ?? null) ? array_slice($th['themes'], 0, 500) : [] as $t) {
            if (!is_array($t)) { continue; }
            $out['themes_total']++;
            $behindBy = is_array($t['remote_theme'] ?? null) ? (int)($t['remote_theme']['commits_behind'] ?? 0) : 0;
            $name = SiteProfile::clean($t['name'] ?? null, 80);
            if ($behindBy > 0 && $name !== null && count($out['themes_behind']) < 50) { $out['themes_behind'][] = ['name' => $name, 'component' => ($t['component'] ?? false) === true, 'commits_behind' => min(99999, $behindBy)]; }
        }

        $dash = $get('/admin/dashboard.json', false);
        foreach (is_array($dash['problems'] ?? null) ? array_slice($dash['problems'], 0, 30) : [] as $pr) {
            if (!is_array($pr)) { continue; }
            $msg = SiteProfile::clean(strip_tags((string)($pr['message'] ?? '')), 240);
            if ($msg !== null && $msg !== '') { $out['problems'][] = ['priority' => ($pr['priority'] ?? '') === 'high' ? 'high' : 'low', 'message' => $msg]; }
        }

        $about = $get('/about.json', false);
        $a = is_array($about['about'] ?? null) ? $about['about'] : [];
        $out['title'] = SiteProfile::clean($a['title'] ?? null, 100);
        foreach (is_array($a['stats'] ?? null) ? $a['stats'] : [] as $k => $n) {
            if (is_string($k) && preg_match('/^(topics|posts|users|active_users|likes|participating_users)_(count|last_day|7_days|30_days)$/', $k) === 1 && (is_int($n) || is_float($n))) { $out['stats'][$k] = max(0, min(2000000000, (int)$n)); }
        }
        return $out;
    }

    /** A version such as 3.4.0 or 3.5.0.beta2-dev: digits, letters, dots, dashes only; anything else is not a version. */
    private static function version(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[0-9][0-9A-Za-z.+-]{0,29}$/', $v) === 1 ? $v : null;
    }

    private static function save(int $siteId, string $state, ?array $data, ?string $error): void
    {
        $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_remote') . '` (site_id, kind, state, data, items, fetched_at, error) VALUES (:s, :k, :st, :d, :i, :f, :e)
            ON DUPLICATE KEY UPDATE state = VALUES(state), data = IF(VALUES(state) = \'ok\', VALUES(data), data), items = VALUES(items), fetched_at = VALUES(fetched_at), error = VALUES(error)',
            ['s' => $siteId, 'k' => self::KIND, 'st' => $state, 'd' => $data === null ? null : (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'i' => count($data['plugins'] ?? []), 'f' => gmdate('Y-m-d H:i:s'), 'e' => $error]);
    }

    /** Tell the owner when Discourse, or one of its themes or components, newly falls behind (not on every check). */
    private static function warn(array $site, array $before, array $now): void
    {
        $parts = [];
        if ((int)$now['behind'] > (int)($before['behind'] ?? 0)) { $parts[] = 'Discourse ' . $now['latest'] . ' is available (installed: ' . $now['installed'] . ')'; }
        $nb = count($now['themes_behind']); $bb = count($before['themes_behind'] ?? []);
        if ($nb > $bb) { $parts[] = $nb . ' theme or component update' . ($nb === 1 ? '' : 's'); }
        // a problem Discourse itself lists as high priority (e-mail not working, ...) that was not there at the previous check: one alert each, at most five per check
        $seen = array_flip(array_map(static fn (array $p): string => md5((string)$p['message']), array_filter((array)($before['problems'] ?? []), 'is_array')));
        $n = 0;
        foreach ((array)$now['problems'] as $p) {
            if (($p['priority'] ?? '') !== 'high' || isset($seen[md5((string)$p['message'])]) || $n >= 5) { continue; }
            $n++;
            Alerts::notify('forum_problem', $site['name'] . ': Discourse reports a high-priority problem: ' . $p['message'] . ' (see its admin dashboard).', 'error', 'dprob' . (int)$site['id'] . '-' . md5((string)$p['message']), (int)$site['id']);
        }
        if ($parts) { Alerts::notify('updates_waiting', $site['name'] . ': ' . implode(', ', $parts) . ' waiting. Updates fix security problems; update from your forum\'s /admin/upgrade page.', 'warning', 'upd' . (int)$site['id'], (int)$site['id']); }
    }

    // ------------------------------------------------------------------ scheduling

    /** Called by the worker every minute: queue a check for each connected forum that is due. */
    public static function scheduleDue(): int
    {
        $db = Database::getInstance();
        $every = max(10, (int)Config::get('sites.discourse_minutes'));
        $n = 0;
        $due = $db->fetchAll('SELECT d.site_id FROM `' . $db->t('site_discourse') . '` d LEFT JOIN `' . $db->t('site_remote') . "` r ON r.site_id = d.site_id AND r.kind = 'discourse'
            WHERE r.fetched_at IS NULL OR r.fetched_at < UTC_TIMESTAMP() - INTERVAL $every MINUTE");
        foreach ($due as $row) { if (self::openJob((int)$row['site_id']) === null) { Jobs::enqueue('discourse_sync', ['site_id' => (int)$row['site_id']], null, 0, 1); $n++; } }
        return $n;
    }

    private static function openJob(int $siteId): ?int
    {
        $db = Database::getInstance();
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'discourse_sync' AND status IN ('queued','running') AND payload = :p", ['p' => (string)json_encode(['site_id' => $siteId])]);
        return $open ? (int)$open['id'] : null;
    }

    public static function queueUnlessOpen(int $siteId, ?int $userId): int
    {
        return self::openJob($siteId) ?? Jobs::enqueue('discourse_sync', ['site_id' => $siteId], $userId, 0, 1);
    }
}
