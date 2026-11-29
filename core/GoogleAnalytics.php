<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Google Analytics 4 (read only). A site is linked to one GA4 property of one Google sign-in (the same sign-ins Search Console uses, once they allowed Analytics). Each day the last
 * 28 days are read with three reports (per day, top pages, channels) and kept in our own tables; the newest days are overwritten each time because Google is still counting them.
 * The numbers are shown as Google Analytics's own: its tag runs in the browser, so ad blockers hide some visitors, and "users" cannot be added up across days.
 */
final class GoogleAnalytics
{
    private const ADMIN = 'https://analyticsadmin.googleapis.com/v1beta';
    private const DATA = 'https://analyticsdata.googleapis.com/v1beta';
    private const WINDOW = '28daysAgo';
    /** A property whose earlier week had fewer sessions than this is too small for a percentage to mean anything. */
    private const DROP_MIN_SESSIONS = 50;
    /** For tests: the clock the read's "yesterday" is worked out from. */
    public static ?int $now = null;

    // ------------------------------------------------------------------ properties and links

    /**
     * The sign-ins that allowed Analytics with the properties each can read (live from Google), and the sign-ins that have not allowed it yet.
     * @return array{accounts:list<array<string,mixed>>,missing:list<array{id:int,label:string}>}
     */
    public static function accounts(): array
    {
        $out = []; $missing = [];
        foreach (Gsc::accounts(false) as $a) {
            $label = $a['label'] . ($a['email'] !== '' ? ' (' . $a['email'] . ')' : '');
            if (!$a['analytics']) { $missing[] = ['id' => $a['id'], 'label' => $label]; continue; }
            $row = ['id' => $a['id'], 'label' => $a['label'], 'email' => $a['email'], 'properties' => [], 'error' => null];
            try { $row['properties'] = self::properties((int)$a['id']); } catch (GscException $e) { $row['error'] = mb_substr($e->getMessage(), 0, 250); }
            $out[] = $row;
        }
        return ['accounts' => $out, 'missing' => $missing];
    }

    /** @return list<array{id:string,name:string,account:string}> every property the sign-in can read, across its Google Analytics accounts @throws GscException */
    public static function properties(int $accountId): array
    {
        $token = Gsc::accessTokenFor($accountId); $out = []; $page = '';
        for ($i = 0; $i < 5; $i++) {
            $j = self::api('GET', self::ADMIN . '/accountSummaries?pageSize=200' . ($page !== '' ? '&pageToken=' . rawurlencode($page) : ''), $token);
            foreach ((array)($j['accountSummaries'] ?? []) as $a) {
                foreach ((array)($a['propertySummaries'] ?? []) as $p) {
                    if (is_array($p) && preg_match('#^properties/\d{1,20}$#D', (string)($p['property'] ?? '')) === 1) { $out[] = ['id' => (string)$p['property'], 'name' => self::text((string)($p['displayName'] ?? ''), 190), 'account' => self::text((string)($a['displayName'] ?? ''), 190)]; }
                }
            }
            $page = (string)($j['nextPageToken'] ?? ''); if ($page === '') { break; }
        }
        return $out;
    }

    /** Link a site to a property of a sign-in (replacing its link), or remove the link with an empty property. @return bool whether a link now exists @throws GscException */
    public static function link(int $siteId, int $accountId, string $propertyId): bool
    {
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId])) { throw new GscException('Site not found'); }
        if ($propertyId === '') {
            foreach (['ga_links', 'ga_daily', 'ga_rows'] as $t) { $db->delete($t, ['site_id' => $siteId]); }
            Audit::log('ga_unlinked', null, '', "site $siteId");
            return false;
        }
        $root = $db->fetchOne('SELECT id, scopes FROM `' . $db->t('gsc_connections') . '` WHERE id = :i AND account_id IS NULL', ['i' => $accountId]);
        if (!$root || !str_contains((string)$root['scopes'], 'analytics.readonly')) { throw new GscException('That Google account has not allowed Google Analytics yet.'); }
        $hit = null; foreach (self::properties($accountId) as $p) { if ($p['id'] === $propertyId) { $hit = $p; break; } }
        if ($hit === null) { throw new GscException('That property is not available to this Google account.'); }
        $old = $db->fetchOne('SELECT property_id FROM `' . $db->t('ga_links') . '` WHERE site_id = :s', ['s' => $siteId]);
        if ($old && $old['property_id'] !== $propertyId) { foreach (['ga_daily', 'ga_rows'] as $t) { $db->delete($t, ['site_id' => $siteId]); } }   // another property's numbers must not stay under this site
        $db->query('INSERT INTO `' . $db->t('ga_links') . '` (site_id, account_id, property_id, property_name, last_status) VALUES (:s, :a, :p, :n, \'new\') ON DUPLICATE KEY UPDATE account_id = VALUES(account_id), property_id = VALUES(property_id), property_name = VALUES(property_name), time_zone = \'\', totals = NULL, last_sync_at = NULL, last_status = \'new\', last_error = NULL',
            ['s' => $siteId, 'a' => $accountId, 'p' => $propertyId, 'n' => $hit['name']]);
        Audit::log('ga_linked', null, '', "site $siteId -> $propertyId");
        return true;
    }

    // ------------------------------------------------------------------ the daily read

    /** Job handler: payload {site_id}. */
    public static function handleJob(array $p): array
    {
        $siteId = (int)($p['site_id'] ?? 0);
        $db = Database::getInstance();
        try {
            $l = $db->fetchOne('SELECT * FROM `' . $db->t('ga_links') . '` WHERE site_id = :s', ['s' => $siteId]);
            if (!$l) { throw new GscException('This site is not linked to a Google Analytics property.'); }
            $token = Gsc::accessTokenFor((int)$l['account_id']);
            $url = self::DATA . '/' . $l['property_id'] . ':runReport';
            $range = [['startDate' => self::WINDOW, 'endDate' => 'yesterday']];
            $daily = self::api('POST', $url, $token, ['dateRanges' => $range, 'dimensions' => [['name' => 'date']], 'metrics' => self::metrics(['sessions', 'totalUsers', 'screenPageViews', 'engagedSessions']), 'metricAggregations' => ['TOTAL'], 'orderBys' => [['dimension' => ['dimensionName' => 'date']]], 'limit' => 100]);
            $pages = self::api('POST', $url, $token, ['dateRanges' => $range, 'dimensions' => [['name' => 'pagePath']], 'metrics' => self::metrics(['screenPageViews', 'totalUsers', 'sessions']), 'orderBys' => [['metric' => ['metricName' => 'screenPageViews'], 'desc' => true]], 'limit' => 100]);
            $chan = self::api('POST', $url, $token, ['dateRanges' => $range, 'dimensions' => [['name' => 'sessionDefaultChannelGroup']], 'metrics' => self::metrics(['sessions', 'totalUsers', 'screenPageViews']), 'orderBys' => [['metric' => ['metricName' => 'sessions'], 'desc' => true]], 'limit' => 25]);
            $days = self::days($daily); $totals = self::totals($daily);
            $pageRows = self::rows($pages, 'page', [2, 1, 0]); $chanRows = self::rows($chan, 'channel', [0, 1, 2]);   // [sessions, users, views] positions in each report's metrics
            $db->transaction(function (Database $db) use ($siteId, $days, $pageRows, $chanRows): void {
                foreach (array_chunk($days, 200) as $chunk) {
                    $ph = []; $bind = [];
                    foreach ($chunk as $i => [$d, $s, $u, $v, $e]) { $ph[] = "(:s$i, :d$i, :a$i, :u$i, :v$i, :e$i)"; $bind += ["s$i" => $siteId, "d$i" => $d, "a$i" => $s, "u$i" => $u, "v$i" => $v, "e$i" => $e]; }
                    $db->query('INSERT INTO `' . $db->t('ga_daily') . '` (site_id, day, sessions, users, views, engaged) VALUES ' . implode(',', $ph) . ' ON DUPLICATE KEY UPDATE sessions = VALUES(sessions), users = VALUES(users), views = VALUES(views), engaged = VALUES(engaged)', $bind);
                }
                $db->query('DELETE FROM `' . $db->t('ga_rows') . '` WHERE site_id = :s', ['s' => $siteId]);
                foreach (array_chunk(array_merge($pageRows, $chanRows), 100) as $chunk) {
                    $ph = []; $bind = [];
                    foreach ($chunk as $i => [$k, $label, $s, $u, $v]) { $ph[] = "(:s$i, :k$i, :l$i, :a$i, :u$i, :v$i)"; $bind += ["s$i" => $siteId, "k$i" => $k, "l$i" => $label, "a$i" => $s, "u$i" => $u, "v$i" => $v]; }
                    $db->query('INSERT INTO `' . $db->t('ga_rows') . '` (site_id, kind, label, sessions, users, views) VALUES ' . implode(',', $ph), $bind);
                }
            });
            $tz = preg_match('#^[A-Za-z_]+(/[A-Za-z_+\-0-9]+){0,2}$#D', (string)($daily['metadata']['timeZone'] ?? '')) === 1 ? (string)$daily['metadata']['timeZone'] : '';
            try { $end = (new \DateTimeImmutable('@' . (self::$now ?? time())))->setTimezone(new \DateTimeZone($tz !== '' ? $tz : 'UTC'))->modify('-1 day')->format('Y-m-d'); } catch (\Throwable) { $end = gmdate('Y-m-d', strtotime('-1 day')); }
            $db->update('ga_links', ['time_zone' => $tz, 'end_day' => $end, 'totals' => (string)json_encode($totals), 'last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_status' => 'ok', 'last_error' => null], ['site_id' => $siteId]);
            self::checkDrop($siteId);
            return ['message' => 'Google Analytics read', 'data' => ['days' => count($days), 'pages' => count($pageRows), 'channels' => count($chanRows)]];
        } catch (GscException $e) {
            $msg = mb_substr($e->getMessage(), 0, 250);
            $reauth = $msg === Gsc::REAUTH;   // already announced once for the whole Google account
            $db->update('ga_links', ['last_sync_at' => gmdate('Y-m-d H:i:s'), 'last_status' => $reauth ? 'reauth' : 'error', 'last_error' => $msg], ['site_id' => $siteId]);
            if (!$reauth) { Alerts::notify('gsc_sync_failed', 'Google Analytics read failed: ' . $msg, 'warning', 'ga' . $siteId, $siteId); }
            throw new JobFailedException($msg, 502);
        }
    }

    /** @param list<string> $names @return list<array{name:string}> */
    private static function metrics(array $names): array { return array_map(static fn (string $n): array => ['name' => $n], $names); }

    private static function text(string $s, int $max): string { return mb_substr(trim(preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $s) ?? ''), 0, $max); }

    private static function num(mixed $v): int { return max(0, min(2147483647, (int)round((float)$v))); }

    /** @return list<array{0:string,1:int,2:int,3:int,4:int}> [date, sessions, users, views, engaged sessions] */
    private static function days(array $r): array
    {
        $out = [];
        foreach ((array)($r['rows'] ?? []) as $row) {
            $d = (string)($row['dimensionValues'][0]['value'] ?? ''); $m = (array)($row['metricValues'] ?? []);
            if (preg_match('/^(\d{4})(\d{2})(\d{2})$/D', $d, $x) !== 1 || count($m) < 4) { continue; }
            $out[] = ["$x[1]-$x[2]-$x[3]", self::num($m[0]['value'] ?? 0), self::num($m[1]['value'] ?? 0), self::num($m[2]['value'] ?? 0), self::num($m[3]['value'] ?? 0)];
        }
        return $out;
    }

    /** The whole window's figures as Google counts them (distinct users cannot be summed from the days). @return array{sessions:int,users:int,views:int,engaged:int} */
    private static function totals(array $r): array
    {
        $m = (array)($r['totals'][0]['metricValues'] ?? []);
        return ['sessions' => self::num($m[0]['value'] ?? 0), 'users' => self::num($m[1]['value'] ?? 0), 'views' => self::num($m[2]['value'] ?? 0), 'engaged' => self::num($m[3]['value'] ?? 0)];
    }

    /** @param array{0:int,1:int,2:int} $pos where sessions, users and views sit in this report's metrics @return list<array{0:string,1:string,2:int,3:int,4:int}> */
    private static function rows(array $r, string $kind, array $pos): array
    {
        $out = [];
        foreach ((array)($r['rows'] ?? []) as $row) {
            $label = self::text((string)($row['dimensionValues'][0]['value'] ?? ''), $kind === 'page' ? 500 : 100); $m = (array)($row['metricValues'] ?? []);
            if ($label === '' || count($m) < 3) { continue; }
            $out[] = [$kind, $label, self::num($m[$pos[0]]['value'] ?? 0), self::num($m[$pos[1]]['value'] ?? 0), self::num($m[$pos[2]]['value'] ?? 0)];
        }
        return $out;
    }

    /** @return array<string,mixed> @throws GscException|JobRetryException */
    private static function api(string $method, string $url, string $token, ?array $json = null): array
    {
        $name = str_contains($url, 'analyticsadmin') ? 'Google Analytics Admin API' : 'Google Analytics Data API';
        try {
            $res = SafeHttpClient::default()->request($method, $url, [
                'headers' => array_merge(['Authorization: Bearer ' . $token, 'Accept: application/json'], $json !== null ? ['Content-Type: application/json'] : []),
                'body' => $json !== null ? (string)json_encode($json) : '', 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 30, 'accept' => 'application/json',
            ]);
        } catch (FetchException) {
            throw new GscException('Could not reach Google.');
        }
        $j = json_decode((string)$res['body'], true); $st = (int)$res['status'];
        if ($st === 429 || $st >= 500) { throw new JobRetryException('Google answered HTTP ' . $st, 600); }
        if ($st === 401) { throw new GscException('Google no longer accepts this sign-in. Use Allow Google Analytics on the account again.'); }
        if ($st === 403) {
            $reason = (string)($j['error']['details'][0]['reason'] ?? '');
            if ($reason === 'SERVICE_DISABLED' || stripos((string)($j['error']['message'] ?? ''), 'has not been used') !== false) { throw new GscException("The $name is not switched on in your Google Cloud project. Enable it there (APIs & Services, Library), wait a minute, then try again."); }
            throw new GscException('Google refused access: this Google account cannot read that property, or it has not allowed Google Analytics.');
        }
        if ($st !== 200 || !is_array($j)) { throw new GscException('Google answered HTTP ' . $st . (is_array($j) && is_string($j['error']['message'] ?? null) ? ': ' . self::text($j['error']['message'], 150) : '.')); }
        return $j;
    }

    // ------------------------------------------------------------------ what the pages show

    /** One site's kept numbers. @return array<string,mixed> */
    public static function view(int $siteId): array
    {
        $db = Database::getInstance();
        $l = $db->fetchOne('SELECT * FROM `' . $db->t('ga_links') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$l) { return ['linked' => false]; }
        $days = $db->fetchAll('SELECT day, sessions, users, views, engaged FROM `' . $db->t('ga_daily') . '` WHERE site_id = :s ORDER BY day', ['s' => $siteId]);
        $rows = static fn (string $k): array => array_map(static fn (array $r): array => [(string)$r['label'], (int)$r['sessions'], (int)$r['users'], (int)$r['views']], $db->fetchAll('SELECT label, sessions, users, views FROM `' . $db->t('ga_rows') . '` WHERE site_id = :s AND kind = :k ORDER BY ' . ($k === 'page' ? 'views' : 'sessions') . ' DESC, id LIMIT ' . ($k === 'page' ? 25 : 10), ['s' => $siteId, 'k' => $k]));
        [$last, $prev] = self::weeks($days, $l['end_day']);
        $by = array_column($days, 'sessions', 'day'); $series = [];
        if ($l['end_day'] !== null) { for ($i = 27; $i >= 0; $i--) { $k = gmdate('Y-m-d', strtotime($l['end_day'] . " -$i days")); $series[] = [$k, (int)($by[$k] ?? 0)]; } }   // a day Google left out had no visits
        else { $series = array_map(static fn (array $d): array => [(string)$d['day'], (int)$d['sessions']], $days); }
        return ['linked' => true, 'property' => (string)$l['property_name'], 'property_id' => (string)$l['property_id'], 'time_zone' => (string)$l['time_zone'], 'status' => (string)$l['last_status'], 'error' => $l['last_error'], 'last_sync_at' => $l['last_sync_at'],
            'totals' => $l['totals'] !== null ? json_decode((string)$l['totals'], true) : null, 'last7' => $last, 'prev7' => $prev,
            'days' => $days ? $series : [], 'pages' => $rows('page'), 'channels' => $rows('channel')];
    }

    /** Every site: its last 7 days against the 7 before (sessions and page views; users are not summed). @return list<array<string,mixed>> */
    public static function overview(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT s.id, s.name, l.property_name, l.last_status, l.last_sync_at, l.end_day FROM `' . $db->t('sites') . '` s LEFT JOIN `' . $db->t('ga_links') . '` l ON l.site_id = s.id ORDER BY s.name') as $s) {
            $row = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'linked' => $s['property_name'] !== null, 'status' => $s['last_status'], 'last_sync_at' => $s['last_sync_at']];
            if ($row['linked']) { [$row['last7'], $row['prev7']] = self::weeks($db->fetchAll('SELECT day, sessions, views FROM `' . $db->t('ga_daily') . '` WHERE site_id = :s ORDER BY day', ['s' => (int)$s['id']]), $s['end_day']); }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * The 7 days up to the day the last read ended and the 7 before them, summed BY DATE (Google leaves out days with no visits, so a missing day is 0 and rows are never counted).
     * A read covers 28 days, so both weeks are always known once a read has happened. @return array{0:array{sessions:int,views:int}|null,1:array{sessions:int,views:int}|null}
     */
    private static function weeks(array $days, ?string $end): array
    {
        if (!$days) { return [null, null]; }
        $by = []; foreach ($days as $d) { $by[(string)$d['day']] = [(int)$d['sessions'], (int)$d['views']]; }
        $end ??= (string)max(array_keys($by));
        $sum = static function (int $from, int $to) use ($by, $end): array { $s = 0; $v = 0; for ($i = $from; $i <= $to; $i++) { $k = gmdate('Y-m-d', strtotime("$end -$i days")); if (isset($by[$k])) { $s += $by[$k][0]; $v += $by[$k][1]; } } return ['sessions' => $s, 'views' => $v]; };
        return [$sum(0, 6), $sum(7, 13)];
    }

    /** Sessions in the 7 days up to the last day read and in the 7 before (by date, Google leaves out empty days); null unless the last read succeeded. @return ?array{cur:int,prev:int} */
    public static function weekPair(int $siteId): ?array
    {
        $db = Database::getInstance();
        $l = $db->fetchOne('SELECT end_day, last_status FROM `' . $db->t('ga_links') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$l || $l['last_status'] !== 'ok' || $l['end_day'] === null) { return null; }   // a failed read looks like zero visits: never compare it
        [$cur, $prev] = self::weeks($db->fetchAll('SELECT day, sessions, views FROM `' . $db->t('ga_daily') . '` WHERE site_id = :s', ['s' => $siteId]), (string)$l['end_day']);
        return ['cur' => (int)$cur['sessions'], 'prev' => (int)$prev['sessions']];
    }

    /** Real visits (as Google counts them) fell by traffic.drop_percent or more against the week before: one alert a week per site, under the same event as the Cloudflare drop. @return bool whether an alert was raised */
    public static function checkDrop(int $siteId, ?int $now = null): bool
    {
        $pct = (int)Config::get('traffic.drop_percent'); if ($pct <= 0) { return false; }
        $w = self::weekPair($siteId); if ($w === null || $w['prev'] < self::DROP_MIN_SESSIONS || $w['cur'] >= $w['prev'] * (100 - $pct) / 100) { return false; }
        $db = Database::getInstance(); $now ??= time(); $week = gmdate('o-W', $now); $key = 'gadrop_' . $siteId; $kv = $db->t('kv');
        $last = $db->fetchOne("SELECT v FROM `$kv` WHERE k = :k", ['k' => $key]);
        if ($last && $last['v'] === $week) { return false; }
        $name = (string)($db->fetchOne('SELECT name FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId])['name'] ?? 'Site ' . $siteId);
        $fall = (int)round(($w['prev'] - $w['cur']) / $w['prev'] * 100);
        Alerts::notify('traffic_drop', $name . ': visits fell ' . $fall . '% in Google Analytics (' . number_format($w['cur']) . ' sessions in the last 7 days, ' . number_format($w['prev']) . ' in the 7 before). Check the Traffic page.', 'warning', 'gadrop' . $siteId . '-' . $week, $siteId, $now);
        $db->query("INSERT INTO `$kv` (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)", ['k' => $key, 'v' => $week]);
        return true;
    }

    /** Called by the worker: one read a day for every linked site. */
    public static function scheduleDue(): int
    {
        $db = Database::getInstance(); $n = 0;
        foreach ($db->fetchAll('SELECT site_id FROM `' . $db->t('ga_links') . "` WHERE last_status <> 'reauth' AND (last_sync_at IS NULL OR last_sync_at < NOW() - INTERVAL 1 DAY)") as $r) {
            $payload = (string)json_encode(['site_id' => (int)$r['site_id']]);
            if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('jobs') . "` WHERE type = 'ga_sync' AND status IN ('queued','running') AND payload = :p", ['p' => $payload])) { Jobs::enqueue('ga_sync', ['site_id' => (int)$r['site_id']], null, 0, 2); $n++; }
        }
        return $n;
    }
}
