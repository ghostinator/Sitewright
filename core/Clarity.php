<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Microsoft Clarity through its Data Export API (per-project token made by the project's administrator). Limits: 10 requests per project per day, only the last 1 to 3 days,
 * 3 dimensions at most, 1,000 rows and no paging. So Sitewright makes ONE fixed pull a day of three requests (totals, by page, by source) and keeps each cleaned answer under the
 * day it was made; a refusal for the day's limit is never retried that day. Clarity is a script on the pages, so an ad blocker can hide visitors from it: its value is how people
 * behave (scrolling, clicks that go nowhere, time spent), not unblockable counts. The token is encrypted at rest and never appears in a message.
 */
final class Clarity
{
    private const URL = 'https://www.clarity.ms/export-data/api/v1/project-live-insights';
    public const DIMS = ['' => 'totals', 'URL' => 'by page', 'Source' => 'by source'];   // the three requests of a daily pull
    private const MAX_ROWS = 1000; private const MAX_BYTES = 400000;

    /** @throws ResponseException */
    public static function connect(int $siteId, string $token): void
    {
        if (!Crypto::configured()) { Response::error('Set app_key first (php bin/gen-key.php); it encrypts the token', 409); }
        $token = trim($token);
        if (preg_match('/^[A-Za-z0-9._~+\/=-]{20,4000}$/', $token) !== 1) { Validator::fail('token', 'does not look like a Clarity API token (letters, digits and . _ - only, no spaces; in Clarity: Settings, Data Export, Generate new API token)'); }
        $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_clarity') . '` (site_id, token_enc) VALUES (:s, :t) ON DUPLICATE KEY UPDATE token_enc = VALUES(token_enc), last_status = \'new\', last_error = NULL, last_pull_at = NULL', ['s' => $siteId, 't' => Crypto::encrypt($token, 'clarity:' . $siteId)]);
    }

    public static function disconnect(int $siteId): void
    {
        $db = Database::getInstance();
        $db->delete('site_clarity', ['site_id' => $siteId]); $db->delete('clarity_pulls', ['site_id' => $siteId]);
    }

    private static function token(int $siteId): ?string
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT token_enc FROM `' . $db->t('site_clarity') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$r) { return null; }
        try { return Crypto::decrypt((string)$r['token_enc'], 'clarity:' . $siteId); } catch (\Throwable) { return null; }
    }

    /** One request. @return list<array<string,mixed>> the answer, cleaned @throws ClarityException */
    public static function fetch(string $token, string $dim): array
    {
        $q = ['numOfDays' => 1] + ($dim !== '' ? ['dimension1' => $dim] : []);
        try {
            $res = SafeHttpClient::default()->request('GET', self::URL . '?' . http_build_query($q), ['headers' => ['Accept: application/json', 'Authorization: Bearer ' . $token], 'follow' => false, 'max_bytes' => 4194304, 'timeout' => 30, 'accept' => 'application/json']);
        } catch (FetchException $e) { throw new ClarityException('Could not reach Clarity: ' . str_replace($token, '[hidden]', $e->getMessage()), false); }
        $s = (int)$res['status'];
        if ($s === 401 || $s === 403) { throw new ClarityException('Clarity did not accept the token. It may have been revoked or expired; make a new one in Clarity (Settings, Data Export) and enter it again.', true); }
        if ($s === 429) { throw new ClarityException('Clarity\'s limit of 10 requests a day for this project is used up; Sitewright tries again tomorrow.', true); }
        if ($s === 400) { throw new ClarityException('Clarity refused the request (HTTP 400).', false); }
        if ($s >= 500) { throw new ClarityException('Clarity answered HTTP ' . $s . '; Sitewright tries again later.', false); }
        $j = json_decode((string)$res['body'], true);
        if ($s !== 200 || !is_array($j)) { throw new ClarityException('Clarity answered something that is not its data (HTTP ' . $s . ').', false); }
        return self::clean($j);
    }

    /** Keep metric names and rows of plain values only: bounded text, numbers and booleans; nothing nested, nothing executable. @return list<array{metricName:string,information:list<array<string,mixed>>}> */
    public static function clean(array $j): array
    {
        $out = []; $rows = 0; $bytes = 0;
        foreach (array_slice(array_is_list($j) ? $j : [], 0, 60) as $m) {
            if (!is_array($m) || !is_string($m['metricName'] ?? null) || preg_match('/^[A-Za-z0-9 _.-]{1,60}$/', $m['metricName']) !== 1) { continue; }
            $info = [];
            foreach (is_array($m['information'] ?? null) && array_is_list($m['information']) ? $m['information'] : [] as $r) {
                if (!is_array($r) || $rows >= self::MAX_ROWS) { continue; }
                $row = [];
                foreach ($r as $k => $v) {
                    if (!is_string($k) || preg_match('/^[A-Za-z0-9_]{1,50}$/', $k) !== 1) { continue; }
                    if (is_int($v) || is_float($v)) { $row[$k] = is_finite((float)$v) ? $v : null; }
                    elseif (is_bool($v) || $v === null) { $row[$k] = $v; }
                    elseif (is_string($v)) { $row[$k] = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? ''), 0, 300); }
                }
                if ($row) { $bytes += strlen((string)json_encode($row)); if ($bytes > self::MAX_BYTES) { break 2; } $info[] = $row; $rows++; }
            }
            $out[] = ['metricName' => $m['metricName'], 'information' => $info];
        }
        return $out;
    }

    /** Job: payload {site_id, force?}. One pull of three requests, at most one a day unless forced. */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0); $db = Database::getInstance();
        $site = $db->fetchOne('SELECT id, name FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $id]);
        $token = self::token($id);
        if (!$site || $token === null) { return ['message' => 'Not connected', 'data' => ['skipped' => true]]; }
        $day = gmdate('Y-m-d'); $now = gmdate('Y-m-d H:i:s'); $t = $db->t('clarity_pulls');
        $have = array_column($db->fetchAll("SELECT dim FROM `$t` WHERE site_id = :s AND day = :d", ['s' => $id, 'd' => $day]), 'dim');
        if (count($have) >= count(self::DIMS) && empty($p['force'])) { return ['message' => 'Already pulled today', 'data' => ['skipped' => true]]; }
        $got = 0;
        try {
            foreach (array_keys(self::DIMS) as $dim) {
                $key = $dim === '' ? 'all' : $dim;
                if (in_array($key, $have, true) && empty($p['force'])) { continue; }   // never spend a request on something already kept today
                $rows = self::fetch($token, $dim);
                $db->query("INSERT INTO `$t` (site_id, day, dim, pulled_at, data) VALUES (:s, :d, :k, :p, :j) ON DUPLICATE KEY UPDATE pulled_at = VALUES(pulled_at), data = VALUES(data)", ['s' => $id, 'd' => $day, 'k' => $key, 'p' => $now, 'j' => (string)json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
                $got++;
            }
        } catch (ClarityException $e) {
            $db->update('site_clarity', ['last_pull_at' => $now, 'last_status' => 'error', 'last_error' => mb_substr($e->getMessage(), 0, 240)], ['site_id' => $id]);
            Alerts::notify('site_sync_failed', 'The Clarity read for ' . $site['name'] . ' failed: ' . $e->getMessage(), 'warning', 'clar' . $id . '-' . $day, $id);
            throw new JobFailedException(mb_substr($e->getMessage(), 0, 240), 502);
        }
        $db->update('site_clarity', ['last_pull_at' => $now, 'last_status' => 'ok', 'last_error' => null], ['site_id' => $id]);
        return ['message' => 'Read Clarity (' . $got . ' requests)', 'data' => ['requests' => $got]];
    }

    /** Worker tick: queue today's pull for each connected site that has none yet today, unless today's attempt already failed (no retry hammering). @return int queued */
    public static function scheduleDue(): int
    {
        $db = Database::getInstance(); $n = 0; $today = gmdate('Y-m-d');
        foreach ($db->fetchAll('SELECT site_id, last_pull_at, last_status FROM `' . $db->t('site_clarity') . '`') as $c) {
            $attempted = $c['last_pull_at'] !== null && substr((string)$c['last_pull_at'], 0, 10) === $today;
            if ($attempted && $c['last_status'] !== 'new') { continue; }
            if (self::queueUnlessOpen((int)$c['site_id'], null, false) > 0) { $n++; }
        }
        return $n;
    }

    public static function queueUnlessOpen(int $siteId, ?int $userId, bool $force): int
    {
        $db = Database::getInstance(); $payload = (string)json_encode(['site_id' => $siteId] + ($force ? ['force' => true] : []));
        if ($db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'clarity_pull' AND status IN ('queued','running') AND (payload = :a OR payload LIKE :b)", ['a' => '{"site_id":' . $siteId . '}', 'b' => '{"site_id":' . $siteId . ',%'])) { return 0; }   // exactly this site: not 8 and 80
        return Jobs::enqueue('clarity_pull', json_decode($payload, true), $userId, 0, 1);
    }

    /** @return array{connected:bool,status:?string,error:?string,last_pull_at:?string,day:?string,pulls:array<string,list<array<string,mixed>>>} what the page shows: the latest day's cleaned answers */
    public static function view(int $siteId): array
    {
        $db = Database::getInstance();
        $c = $db->fetchOne('SELECT last_status, last_error, last_pull_at FROM `' . $db->t('site_clarity') . '` WHERE site_id = :s', ['s' => $siteId]);
        if (!$c) { return ['connected' => false, 'status' => null, 'error' => null, 'last_pull_at' => null, 'day' => null, 'pulls' => []]; }
        $day = $db->fetchOne('SELECT MAX(day) d FROM `' . $db->t('clarity_pulls') . '` WHERE site_id = :s', ['s' => $siteId])['d'] ?? null; $pulls = [];
        if ($day !== null) { foreach ($db->fetchAll('SELECT dim, data FROM `' . $db->t('clarity_pulls') . '` WHERE site_id = :s AND day = :d', ['s' => $siteId, 'd' => $day]) as $r) { $pulls[(string)$r['dim']] = json_decode((string)$r['data'], true) ?: []; } }
        return ['connected' => true, 'status' => (string)$c['last_status'], 'error' => $c['last_error'], 'last_pull_at' => $c['last_pull_at'], 'day' => $day, 'pulls' => $pulls];
    }

    public static function purge(): int
    {
        $db = Database::getInstance();
        return $db->query('DELETE FROM `' . $db->t('clarity_pulls') . '` WHERE day < :c', ['c' => gmdate('Y-m-d', time() - 400 * 86400)])->rowCount();
    }
}

final class ClarityException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $final = false) { parent::__construct($message); }
}
