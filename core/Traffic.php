<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Website traffic from outside sources, kept in our own tables. Source 1: Cloudflare's edge analytics per zone (one token can serve many sites; each site is linked to the zone its host
 * belongs to). A background job per site and source reads the last 31 days the first time and the last 3 days after that (the recent days settle as Cloudflare finishes sampling),
 * and stores daily totals, the top pages of each day and the top referrers of each day. Source data is labelled and never added to another source's.
 */
final class Traffic
{
    public const CLOUDFLARE = 'cloudflare';
    /** What is read besides the daily totals. dim: Cloudflare's dimension; table/kind: where it is kept; keep: rows kept per day. */
    private const FACETS = [
        'paths' => ['dim' => 'clientRequestPath', 'filter' => ['edgeResponseContentTypeName' => 'html'], 'table' => 'traffic_paths', 'keep' => 50, 'label' => 'Top pages'],
        'countries' => ['dim' => 'clientCountryName', 'filter' => [], 'table' => 'traffic_breakdown', 'kind' => 'country', 'keep' => 25, 'label' => 'Countries'],
        'devices' => ['dim' => 'clientDeviceType', 'filter' => [], 'table' => 'traffic_breakdown', 'kind' => 'device', 'keep' => 10, 'label' => 'Device types'],
        'statuses' => ['dim' => 'edgeResponseStatus', 'filter' => [], 'table' => 'traffic_breakdown', 'kind' => 'status', 'keep' => 30, 'label' => 'Response codes'],
        'referrers' => ['dim' => 'clientRefererHost', 'filter' => [], 'table' => 'traffic_referrers', 'keep' => 30, 'label' => 'Referrers'],   // Cloudflare refuses this one on some plans
    ];

    /** One value from Cloudflare made safe to store, or null when it is not usable. */
    private static function clean(string $what, string $v): ?string
    {
        $v = match ($what) {
            'paths' => mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $v) ?? ''), 0, 300),
            'referrers' => mb_substr(strtolower(trim(preg_replace('/[^A-Za-z0-9.\-:]/', '', $v) ?? '')), 0, 190),
            'countries' => preg_match('/^[A-Za-z0-9]{2,3}$/', $v) === 1 ? strtoupper($v) : '',
            'devices' => preg_match('/^[A-Za-z]{3,20}$/', $v) === 1 ? strtolower($v) : '',
            default => preg_match('/^[1-5]\d\d$/', $v) === 1 ? $v : '',
        };
        return $v === '' || ($what === 'paths' && $v[0] !== '/') ? null : $v;
    }

    // ------------------------------------------------------------------ sources

    /** @throws TrafficException */
    public static function addCloudflare(string $name, string $token): int
    {
        if (!Crypto::configured()) { throw new TrafficException('Set app_key first (php bin/gen-key.php); it encrypts the token.'); }
        $name = trim($name); if ($name === '' || mb_strlen($name) > 100) { throw new TrafficException('Give the account a short name (up to 100 characters).'); }
        $zones = (new TrafficCloudflare(trim($token)))->zones();   // proves the token works before anything is stored
        $db = Database::getInstance();
        $id = (int)$db->insert('traffic_sources', ['kind' => self::CLOUDFLARE, 'name' => $name, 'secret_enc' => 'pending']);
        $db->update('traffic_sources', ['secret_enc' => Crypto::encrypt(trim($token), 'traffic:' . $id), 'checked_at' => gmdate('Y-m-d H:i:s'), 'check_ok' => 1, 'check_msg' => 'Sees ' . count($zones) . ' zone' . (count($zones) === 1 ? '' : 's')], ['id' => $id]);
        Audit::log('traffic_source_added', null, '', $name);
        self::autoLink($id, $zones);
        return $id;
    }

    public static function removeSource(int $id): void
    {
        $db = Database::getInstance();
        $db->delete('traffic_links', ['source_id' => $id]); $db->delete('traffic_sources', ['id' => $id]);
        Audit::log('traffic_source_removed', null, '', "source $id");
    }

    private static function client(int $sourceId): TrafficCloudflare
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT secret_enc FROM `' . $db->t('traffic_sources') . '` WHERE id = :i', ['i' => $sourceId]) ?? throw new TrafficException('That account no longer exists.');
        try { return new TrafficCloudflare(Crypto::decrypt((string)$r['secret_enc'], 'traffic:' . $sourceId)); }
        catch (ConfigException) { throw new TrafficException('The stored token cannot be decrypted (app_key changed?); add the account again.'); }
    }

    /** @return array{ok:bool,message:string} and records the answer */
    public static function test(int $id): array
    {
        $db = Database::getInstance();
        try { $z = self::client($id)->zones(); $ok = true; $msg = 'Sees ' . count($z) . ' zone' . (count($z) === 1 ? '' : 's'); }
        catch (TrafficException $e) { $ok = false; $msg = mb_substr($e->getMessage(), 0, 240); }
        $db->update('traffic_sources', ['checked_at' => gmdate('Y-m-d H:i:s'), 'check_ok' => $ok ? 1 : 0, 'check_msg' => $msg], ['id' => $id]);
        return ['ok' => $ok, 'message' => $msg];
    }

    /** @return list<array{id:int,kind:string,name:string,created_at:string,checked_at:?string,check_ok:?bool,check_msg:?string}> */
    public static function sources(): array
    {
        $db = Database::getInstance();
        return array_map(static fn (array $r): array => ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'name' => (string)$r['name'], 'created_at' => (string)$r['created_at'], 'checked_at' => $r['checked_at'], 'check_ok' => $r['check_ok'] === null ? null : (bool)(int)$r['check_ok'], 'check_msg' => $r['check_msg']],
            $db->fetchAll('SELECT id, kind, name, created_at, checked_at, check_ok, check_msg FROM `' . $db->t('traffic_sources') . '` ORDER BY id'));
    }

    /** @return list<array{id:string,name:string}> the zones of one account, read live @throws TrafficException */
    public static function zones(int $sourceId): array { return self::client($sourceId)->zones(); }

    // ------------------------------------------------------------------ links

    private static function bareHost(string $baseUrl): string
    {
        return preg_replace('/^www\./', '', strtolower((string)parse_url($baseUrl, PHP_URL_HOST))) ?? '';
    }

    /** Link every site that has no link to this account yet to the zone its host belongs to. @param list<array{id:string,name:string}>|null $zones @return int links made */
    public static function autoLink(int $sourceId, ?array $zones = null): int
    {
        $db = Database::getInstance(); $zones ??= self::zones($sourceId); $n = 0;
        foreach ($db->fetchAll('SELECT id, base_url FROM `' . $db->t('sites') . '`') as $s) {
            $host = self::bareHost((string)$s['base_url']); $z = $host === '' ? null : TrafficCloudflare::zoneFor($host, $zones);
            if ($z === null || $db->fetchOne('SELECT 1 x FROM `' . $db->t('traffic_links') . '` WHERE site_id = :s AND source_id = :c', ['s' => (int)$s['id'], 'c' => $sourceId])) { continue; }
            $db->insert('traffic_links', ['site_id' => (int)$s['id'], 'source_id' => $sourceId, 'zone_id' => $z['id'], 'zone_name' => $z['name'], 'host' => $host]); $n++;
        }
        return $n;
    }

    /** Pair a site with one zone of an account, or clear it with an empty zone. @throws TrafficException */
    public static function link(int $siteId, int $sourceId, string $zoneId): void
    {
        $db = Database::getInstance();
        $site = $db->fetchOne('SELECT base_url FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? throw new TrafficException('Site not found');
        if ($zoneId === '') { $db->delete('traffic_links', ['site_id' => $siteId, 'source_id' => $sourceId]); return; }
        $zone = null; foreach (self::zones($sourceId) as $z) { if ($z['id'] === $zoneId) { $zone = $z; } }
        if ($zone === null) { throw new TrafficException('That zone is not available to this Cloudflare account.'); }
        $db->query('INSERT INTO `' . $db->t('traffic_links') . '` (site_id, source_id, zone_id, zone_name, host) VALUES (:s, :c, :z, :n, :h) ON DUPLICATE KEY UPDATE zone_id = VALUES(zone_id), zone_name = VALUES(zone_name), host = VALUES(host), last_status = \'new\', last_error = NULL, note = NULL',
            ['s' => $siteId, 'c' => $sourceId, 'z' => $zone['id'], 'n' => $zone['name'], 'h' => self::bareHost((string)$site['base_url'])]);
    }

    /** @return list<array<string,mixed>> */
    public static function links(): array
    {
        $db = Database::getInstance();
        return $db->fetchAll('SELECT site_id, source_id, zone_id, zone_name, host, last_sync_at, last_status, last_error, note FROM `' . $db->t('traffic_links') . '` ORDER BY site_id, source_id');
    }

    // ------------------------------------------------------------------ reading from Cloudflare

    /** Job: payload {site_id, source_id}. */
    public static function handleJob(array $p): array
    {
        $siteId = (int)($p['site_id'] ?? 0); $sourceId = (int)($p['source_id'] ?? 0);
        $db = Database::getInstance();
        $link = $db->fetchOne('SELECT l.*, s.name AS site FROM `' . $db->t('traffic_links') . '` l JOIN `' . $db->t('sites') . '` s ON s.id = l.site_id WHERE l.site_id = :s AND l.source_id = :c', ['s' => $siteId, 'c' => $sourceId]);
        if (!$link) { return ['message' => 'No longer linked', 'data' => ['skipped' => true]]; }
        try { return self::sync($link); }
        catch (TrafficException $e) {
        $db->update('traffic_links', ['last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 240)], ['site_id' => $siteId, 'source_id' => $sourceId]);
            Alerts::notify('site_sync_failed', 'Reading traffic for ' . $link['site'] . ' from Cloudflare failed: ' . $e->getMessage(), 'warning', 'traf' . $siteId . '-' . $sourceId, $siteId);
            throw new JobFailedException(mb_substr($e->getMessage(), 0, 240), 502);
        }
    }

    /** @param array<string,mixed> $link @return array{message:string,data:array<string,mixed>} @throws TrafficException */
    private static function sync(array $link): array
    {
        $db = Database::getInstance(); $siteId = (int)$link['site_id']; $sourceId = (int)$link['source_id']; $src = self::CLOUDFLARE;
        $client = self::client($sourceId); $zone = (string)$link['zone_id']; $host = (string)$link['host']; $hosts = [$host, 'www.' . $host];
        $had = (int)$db->fetchOne('SELECT COUNT(*) n FROM `' . $db->t('traffic_daily') . '` WHERE site_id = :s AND source = :k', ['s' => $siteId, 'k' => $src])['n'] > 0;
        // when the list of own addresses changes, the whole stored window is read again so old days lose those requests too
        $kv = $db->t('kv'); $ipKey = 'tips_' . $siteId; $ipHash = sha1(implode(',', TrafficCloudflare::ownIps()));
        $oldHash = $db->fetchOne("SELECT v FROM `$kv` WHERE k = :k", ['k' => $ipKey])['v'] ?? sha1('');
        if ($oldHash !== $ipHash) { $had = false; }
        $from = gmdate('Y-m-d', time() - ($had ? 2 : 30) * 86400); $to = gmdate('Y-m-d', time() + 86400);
        $lim = $client->limits($zone);   // what this plan allows: the longest window, how far back, rows per query
        $notes = []; $days = 0;
        $valid = static fn (mixed $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1 && $d >= '2015-01-01' && $d <= gmdate('Y-m-d', time() + 86400);
        $n = static fn (mixed $v): int => max(0, min(9000000000000, (int)$v));

        $rows = $client->range($zone, $hosts, $from, $to, ['date'], $lim);
        $db->transaction(function (Database $db) use ($rows, $siteId, $src, $valid, $n, &$days): void {
            foreach ($rows as $r) {
                $d = $r['dimensions']['date'] ?? null; if (!is_array($r) || !$valid($d)) { continue; }
                $db->query('INSERT INTO `' . $db->t('traffic_daily') . '` (site_id, source, day, requests, visits, bytes) VALUES (:s, :k, :d, :r, :v, :b) ON DUPLICATE KEY UPDATE requests = VALUES(requests), visits = VALUES(visits), bytes = VALUES(bytes)',
                    ['s' => $siteId, 'k' => $src, 'd' => $d, 'r' => $n($r['count'] ?? 0), 'v' => $n($r['sum']['visits'] ?? 0), 'b' => $n($r['sum']['edgeResponseBytes'] ?? 0)]); $days++;
            }
        });

        // what Cloudflare refused for this zone's plan, and until when we do not ask again
        $gone = json_decode((string)($link['unavailable'] ?? ''), true); $gone = is_array($gone) ? array_filter($gone, static fn ($until): bool => is_string($until) && $until > gmdate('Y-m-d')) : [];
        foreach (self::FACETS as $what => $f) {
            if (isset($gone[$what])) { continue; }
            try {
                $rs = $client->range($zone, $hosts, $from, $to, ['date', $f['dim']], $lim, $f['filter'], 'count_DESC');
                $perDay = [];
                foreach ($rs as $r) {
                    $d = $r['dimensions']['date'] ?? null; $v = $r['dimensions'][$f['dim']] ?? null;
                    if (!is_array($r) || !$valid($d) || !(is_string($v) || is_int($v))) { continue; }
                    $v = self::clean($what, (string)$v);
                    if ($v === null) { continue; }
                    if (count($perDay[$d] ?? []) < $f['keep']) { $perDay[$d][$v] = ($perDay[$d][$v] ?? 0) + $n($r['count'] ?? 0); }
                }
                $db->transaction(function (Database $db) use ($perDay, $siteId, $src, $what, $f, $from): void {
                    $t = $db->t($f['table']); $kind = $f['kind'] ?? null; $kw = $kind !== null ? ' AND kind = :kd' : ''; $kb = $kind !== null ? ['kd' => $kind] : [];
                    $db->query("DELETE FROM `$t` WHERE site_id = :s AND source = :k AND day >= :f$kw", ['s' => $siteId, 'k' => $src, 'f' => $from] + $kb);   // the window is re-read whole, so a row that dropped out of a day's top list goes
                    foreach ($perDay as $d => $items) { foreach ($items as $v => $c) {
                        $v = (string)$v;
                        if ($what === 'paths') { $db->query("INSERT INTO `$t` (site_id, source, day, path_hash, path, requests) VALUES (:s, :k, :d, :h, :v, :c)", ['s' => $siteId, 'k' => $src, 'd' => $d, 'h' => sha1($v), 'v' => $v, 'c' => $c]); }
                        elseif ($what === 'referrers') { $db->query("INSERT INTO `$t` (site_id, source, day, host, requests) VALUES (:s, :k, :d, :v, :c)", ['s' => $siteId, 'k' => $src, 'd' => $d, 'v' => $v, 'c' => $c]); }
                        else { $db->query("INSERT INTO `$t` (site_id, source, day, kind, k, requests) VALUES (:s, :k, :d, :kd, :v, :c)", ['s' => $siteId, 'k' => $src, 'd' => $d, 'kd' => $kind, 'v' => $v, 'c' => $c]); }
                    } }
                });
            } catch (TrafficException $e) {
                if (str_contains($e->getMessage(), 'does not have access to the field')) { $gone[$what] = gmdate('Y-m-d', time() + 7 * 86400); }   // the zone's plan does not include it: a fact, not a fault; ask again in a week
                else { $notes[] = $f['label'] . ' could not be read this time (' . mb_substr($e->getMessage(), 0, 90) . ').'; }
            }
        }
        if ($client->ipFilterRefused) { $notes[] = 'Cloudflare would not leave your own addresses out, so these numbers include them.'; }
        else { $db->query("INSERT INTO `$kv` (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)", ['k' => $ipKey, 'v' => $ipHash]); }
        $db->update('traffic_links', ['last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_status' => 'ok', 'last_error' => null, 'note' => $notes ? mb_substr(implode(' ', $notes), 0, 240) : null, 'unavailable' => $gone ? (string)json_encode($gone) : null], ['site_id' => $siteId, 'source_id' => $sourceId]);
        self::checkDrop($siteId, (string)$link['site']);
        self::checkErrors($siteId, (string)$link['site']);
        return ['message' => 'Read ' . $days . ' days of traffic', 'data' => ['days' => $days, 'notes' => $notes]];
    }

    /** The last 7 full days against the 7 before: a fall of traffic.drop_percent or more, on a site big enough for that to mean something, is one alert a week. @return bool whether an alert was raised */
    public static function checkDrop(int $siteId, string $name, ?int $now = null): bool
    {
        $pct = (int)Config::get('traffic.drop_percent'); if ($pct <= 0) { return false; }
        $now ??= time(); $db = Database::getInstance();
        $first = $db->fetchOne('SELECT MIN(day) d FROM `' . $db->t('traffic_daily') . '` WHERE site_id = :s AND source = :k', ['s' => $siteId, 'k' => self::CLOUDFLARE])['d'] ?? null;
        $d = static fn (int $n): string => gmdate('Y-m-d', $now - $n * 86400);
        if ($first === null || $first > $d(14)) { return false; }   // not enough history to compare two whole weeks
        $cur = self::sum($siteId, $d(7), $d(1))['requests']; $prev = self::sum($siteId, $d(14), $d(8))['requests'];   // today is excluded: it is still incomplete
        if ($prev < max(1, (int)Config::get('traffic.drop_min_requests')) || $cur >= $prev * (100 - $pct) / 100) { return false; }
        $week = gmdate('o-W', $now); $key = 'tdrop_' . $siteId; $kv = $db->t('kv');
        $last = $db->fetchOne("SELECT v FROM `$kv` WHERE k = :k", ['k' => $key]);
        if ($last && $last['v'] === $week) { return false; }   // already told this week, whatever the alert cooldown is
        $fall = (int)round(($prev - $cur) / $prev * 100);
        Alerts::notify('traffic_drop', $name . ': traffic fell ' . $fall . '% (' . number_format($cur) . ' requests in the last 7 full days, ' . number_format($prev) . ' in the 7 before). Cloudflare counts bots too, so check whether it is a real drop (Traffic page).', 'warning', 'tdrop' . $siteId . '-' . $week, $siteId, $now);
        $db->query("INSERT INTO `$kv` (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)", ['k' => $key, 'v' => $week]);
        return true;
    }

    /** Worker tick: queue a read for each link not read within traffic.sync_minutes (a few per minute, one per link at a time). @return int queued */
    public static function scheduleDue(): int
    {
        $db = Database::getInstance(); $every = max(15, (int)Config::get('traffic.sync_minutes')); $n = 0;
        $due = $db->fetchAll('SELECT site_id, source_id FROM `' . $db->t('traffic_links') . "` WHERE last_sync_at IS NULL OR last_sync_at < UTC_TIMESTAMP() - INTERVAL $every MINUTE ORDER BY last_sync_at, site_id LIMIT 200");
        foreach ($due as $l) { if ($n >= 5) { break; } if (self::queueUnlessOpen((int)$l['site_id'], (int)$l['source_id'], null) > 0) { $n++; } }   // links that already have a job waiting are passed over, so the rest are not starved
        return $n;
    }

    public static function queueUnlessOpen(int $siteId, int $sourceId, ?int $userId): int
    {
        $db = Database::getInstance(); $payload = (string)json_encode(['site_id' => $siteId, 'source_id' => $sourceId]);
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'traffic_sync' AND status IN ('queued','running') AND payload = :p", ['p' => $payload]);
        return $open ? 0 : Jobs::enqueue('traffic_sync', ['site_id' => $siteId, 'source_id' => $sourceId], $userId, 0, 1);
    }

    public static function purge(): int
    {
        $db = Database::getInstance(); $cut = gmdate('Y-m-d', time() - max(30, (int)Config::get('traffic.keep_days')) * 86400); $n = 0;
        foreach (['traffic_paths', 'traffic_referrers', 'traffic_breakdown'] as $t) { $n += $db->query('DELETE FROM `' . $db->t($t) . '` WHERE day < :c', ['c' => $cut])->rowCount(); }
        return $n;   // the daily totals are small and kept
    }

    // ------------------------------------------------------------------ reading what we keep

    /** @return array{requests:int,visits:int} the sum over [$from, $to] (inclusive) */
    /**
     * Yesterday (the last full UTC day) from the response codes Cloudflare counted: a server-error (5xx) share at or above traffic.error_percent, or a sudden jump
     * of "not found" (404) against the 7 days before (bots always scan WordPress sites, so only a jump means something), is one alert a day per kind, under the same event as the drop.
     * @return list<string> the kinds raised
     */
    public static function checkErrors(int $siteId, string $name, ?int $now = null): array
    {
        $pct = (int)Config::get('traffic.error_percent'); if ($pct <= 0) { return []; }
        $now ??= time(); $db = Database::getInstance(); $day = gmdate('Y-m-d', $now - 86400); $from = gmdate('Y-m-d', $now - 8 * 86400); $to = gmdate('Y-m-d', $now - 2 * 86400);
        $count = static function (string $a, string $b, string $cond) use ($db, $siteId): int {
            return (int)($db->fetchOne('SELECT COALESCE(SUM(requests), 0) n FROM `' . $db->t('traffic_breakdown') . "` WHERE site_id = :s AND source = :c AND kind = 'status' AND day BETWEEN :a AND :b" . $cond, ['s' => $siteId, 'c' => self::CLOUDFLARE, 'a' => $a, 'b' => $b])['n'] ?? 0);
        };
        $total = $count($day, $day, ''); if ($total < 200) { return []; }   // too few requests for a share to mean anything (or the codes are not available on this plan)
        $found = [];
        $e5 = $count($day, $day, ' AND k BETWEEN 500 AND 599');
        if ($e5 * 100 >= $pct * $total) { $found['5xx'] = 'server errors (5xx) were ' . round($e5 / $total * 100, 1) . '% of requests yesterday (' . number_format($e5) . ' of ' . number_format($total) . ')'; }
        $n4 = $count($day, $day, ' AND k = 404'); $bt = $count($from, $to, ''); $b4 = $count($from, $to, ' AND k = 404');
        if ($n4 >= 100 && $bt > 0 && $n4 / $total >= max(0.10, 3 * $b4 / $bt)) { $found['404'] = '"not found" (404) answers jumped to ' . round($n4 / $total * 100) . '% of requests yesterday (' . number_format($n4) . '), against ' . round($b4 / $bt * 100) . '% the 7 days before'; }
        $raised = []; $kv = $db->t('kv');
        foreach ($found as $kind => $what) {
            $key = 'terr_' . $siteId . '_' . $kind; $last = $db->fetchOne("SELECT v FROM `$kv` WHERE k = :k", ['k' => $key]);
            if ($last && $last['v'] === $day) { continue; }
            Alerts::notify('traffic_drop', $name . ': ' . $what . '. Cloudflare counts bots too; see the response codes on the Traffic page.', 'warning', 'terr' . $siteId . $kind . '-' . $day, $siteId, $now);
            $db->query("INSERT INTO `$kv` (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)", ['k' => $key, 'v' => $day]); $raised[] = (string)$kind;
        }
        return $raised;
    }

    private static function sum(int $siteId, string $from, string $to): array
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT COALESCE(SUM(requests), 0) r, COALESCE(SUM(visits), 0) v FROM `' . $db->t('traffic_daily') . '` WHERE site_id = :s AND source = :k AND day BETWEEN :f AND :t', ['s' => $siteId, 'k' => self::CLOUDFLARE, 'f' => $from, 't' => $to]) ?? [];
        return ['requests' => (int)($r['r'] ?? 0), 'visits' => (int)($r['v'] ?? 0)];
    }

    /** @return list<array{0:string,1:int}> the biggest values of one kind (countries, device types, response codes) over a span */
    private static function breakdown(int $siteId, string $kind, string $from, string $to): array
    {
        $db = Database::getInstance();
        return array_map(static fn (array $r): array => [(string)$r['k'], (int)$r['n']], $db->fetchAll('SELECT k, SUM(requests) n FROM `' . $db->t('traffic_breakdown') . '` WHERE site_id = :s AND source = :c AND kind = :kd AND day BETWEEN :f AND :t GROUP BY k ORDER BY n DESC LIMIT 10', ['s' => $siteId, 'c' => self::CLOUDFLARE, 'kd' => $kind, 'f' => $from, 't' => $to]));
    }

    /** One site's traffic from each linked source: the days, this week against the one before, the top pages and the top referrers. @return array<string,mixed> */
    public static function siteView(int $siteId, int $days = 28): array
    {
        $db = Database::getInstance(); $days = max(7, min(365, $days));
        $today = gmdate('Y-m-d'); $from = gmdate('Y-m-d', time() - ($days - 1) * 86400);
        $l = $db->fetchOne('SELECT l.*, s.name AS source_name FROM `' . $db->t('traffic_links') . '` l JOIN `' . $db->t('traffic_sources') . '` s ON s.id = l.source_id WHERE l.site_id = :s ORDER BY l.source_id LIMIT 1', ['s' => $siteId]);
        if (!$l) { return ['site_id' => $siteId, 'sources' => []]; }
        $series = array_map(static fn (array $r): array => [(string)$r['day'], (int)$r['requests'], $r['visits'] === null ? null : (int)$r['visits']],
            $db->fetchAll('SELECT day, requests, visits FROM `' . $db->t('traffic_daily') . '` WHERE site_id = :s AND source = :k AND day BETWEEN :f AND :t ORDER BY day', ['s' => $siteId, 'k' => self::CLOUDFLARE, 'f' => $from, 't' => $today]));
        $first = $db->fetchOne('SELECT MIN(day) d FROM `' . $db->t('traffic_daily') . '` WHERE site_id = :s AND source = :k', ['s' => $siteId, 'k' => self::CLOUDFLARE])['d'] ?? null;
        $w1 = gmdate('Y-m-d', time() - 6 * 86400); $p0 = gmdate('Y-m-d', time() - 13 * 86400); $p1 = gmdate('Y-m-d', time() - 7 * 86400);
        $top = static fn (string $t, string $col): array => array_map(static fn (array $r): array => [(string)$r['k'], (int)$r['n']], Database::getInstance()->fetchAll("SELECT $col k, SUM(requests) n FROM `" . Database::getInstance()->t($t) . '` WHERE site_id = :s AND source = :c AND day BETWEEN :f AND :t GROUP BY ' . $col . ' ORDER BY n DESC LIMIT 15', ['s' => $siteId, 'c' => self::CLOUDFLARE, 'f' => $from, 't' => $today]));
        return ['site_id' => $siteId, 'sources' => [[
            'source' => self::CLOUDFLARE, 'label' => 'Cloudflare', 'account' => (string)$l['source_name'], 'zone' => (string)$l['zone_name'], 'host' => (string)$l['host'],
            'last_sync_at' => $l['last_sync_at'], 'status' => (string)$l['last_status'], 'error' => $l['last_error'], 'note' => $l['note'], 'since' => $first,
            'days' => $series, 'last7' => self::sum($siteId, $w1, $today), 'prev7' => $first !== null && $first <= $p0 ? self::sum($siteId, $p0, $p1) : null,
            'paths' => $top('traffic_paths', 'path'), 'referrers' => $top('traffic_referrers', 'host'),
            'countries' => self::breakdown($siteId, 'country', $from, $today), 'devices' => self::breakdown($siteId, 'device', $from, $today), 'statuses' => self::breakdown($siteId, 'status', $from, $today),
            'unavailable' => array_keys(array_filter((array)(json_decode((string)($l['unavailable'] ?? ''), true) ?: []), static fn ($u): bool => is_string($u) && $u > gmdate('Y-m-d'))),
        ]]];
    }

    /** One row per site: this week's traffic against the week before, from the linked source. @return list<array<string,mixed>> */
    public static function overview(): array
    {
        $db = Database::getInstance(); $w1 = gmdate('Y-m-d', time() - 6 * 86400); $p0 = gmdate('Y-m-d', time() - 13 * 86400); $p1 = gmdate('Y-m-d', time() - 7 * 86400); $today = gmdate('Y-m-d'); $out = [];
        $links = array_column($db->fetchAll('SELECT site_id, last_sync_at, last_status FROM `' . $db->t('traffic_links') . '` ORDER BY source_id'), null, 'site_id');
        foreach ($db->fetchAll('SELECT id, name FROM `' . $db->t('sites') . '` ORDER BY name') as $s) {
            $id = (int)$s['id']; $l = $links[$id] ?? null;
            if ($l === null) { $out[] = ['id' => $id, 'name' => (string)$s['name'], 'linked' => false, 'status' => null, 'last_sync_at' => null, 'requests' => null, 'visits' => null, 'prev_requests' => null, 'prev_visits' => null]; continue; }
            $first = $db->fetchOne('SELECT MIN(day) d FROM `' . $db->t('traffic_daily') . '` WHERE site_id = :s AND source = :k', ['s' => $id, 'k' => self::CLOUDFLARE])['d'] ?? null;
            $cur = $first !== null ? self::sum($id, $w1, $today) : null; $prev = $first !== null && $first <= $p0 ? self::sum($id, $p0, $p1) : null;
            $out[] = ['id' => $id, 'name' => (string)$s['name'], 'linked' => true, 'status' => (string)$l['last_status'], 'last_sync_at' => $l['last_sync_at'], 'requests' => $cur['requests'] ?? null, 'visits' => $cur['visits'] ?? null, 'prev_requests' => $prev['requests'] ?? null, 'prev_visits' => $prev['visits'] ?? null];
        }
        return $out;
    }
}
