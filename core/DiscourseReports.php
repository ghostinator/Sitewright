<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Discourse's own reports (what members search for, which crawlers visit, which topics get referred traffic), read through the admin API and kept in Sitewright: opening the page asks the forum nothing.
 * They refresh when asked or on a timer the owner chooses per forum. Everything the forum sends is cleaned and capped.
 */
final class DiscourseReports
{
    public const TYPES = ['trending_search' => 'What members search for (most popular terms and how often they are clicked)', 'web_crawlers' => 'Crawlers that visit the forum', 'top_referred_topics' => 'Topics that bring the most visitors'];
    public const CHOICES = [0, 6, 12, 24, 72, 168];
    private const DAYS = 30;

    private static function cell(mixed $v): string|int|float|null
    {
        if (is_int($v) || is_float($v)) { return $v; }
        if (is_bool($v)) { return $v ? 1 : 0; }
        return is_string($v) ? mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($v))), 0, 200) : null;
    }

    /** One report as a plain table: column titles and rows (at most 100 rows, 8 columns). @return array{title:string,columns:list<string>,rows:list<list<string|int|float|null>>} */
    public static function table(array $report): array
    {
        $labels = is_array($report['labels'] ?? null) ? $report['labels'] : []; $data = is_array($report['data'] ?? null) ? array_slice($report['data'], 0, 100) : [];
        $keys = []; $titles = [];
        foreach (array_slice($labels, 0, 8) as $l) {
            if (!is_array($l)) { continue; }
            $p = is_array($l['properties'] ?? null) ? $l['properties'] : []; $k = (string)($p['x'] ?? $p['title'] ?? $p['y'] ?? $l['property'] ?? ''); if ($k === '') { continue; }
            $keys[] = $k; $titles[] = (string)self::cell($l['title'] ?? $k);
        }
        if (!$keys && $data && is_array($data[0])) { $keys = array_slice(array_keys($data[0]), 0, 8); $titles = array_map(static fn ($k): string => (string)$k, $keys); }
        $rows = [];
        foreach ($data as $r) { if (is_array($r)) { $rows[] = array_map(static fn ($k) => self::cell($r[$k] ?? null), $keys); } }
        return ['title' => (string)self::cell($report['title'] ?? ''), 'columns' => array_map(static fn ($t): string => (string)$t, $titles), 'rows' => $rows];
    }

    /** Job: payload {site_id}. Reads each report; one that fails keeps its last good copy and records why. */
    public static function handleJob(array $p): array
    {
        $id = (int)($p['site_id'] ?? 0); $db = Database::getInstance(); $t = $db->t('discourse_reports'); $ok = 0;
        $from = gmdate('Y-m-d', time() - self::DAYS * 86400); $to = gmdate('Y-m-d');
        foreach (array_keys(self::TYPES) as $type) {
            Jobs::touch();
            try {
                $r = DiscourseApi::call($id, 'GET', '/admin/reports/' . $type . '.json?start_date=' . $from . '&end_date=' . $to, null, true);
                if ($r['status'] === 404) { throw new JobFailedException('This forum does not have the report "' . $type . '".', 404); }
                $report = is_array($r['data']['report'] ?? null) ? $r['data']['report'] : [];
                $db->query("INSERT INTO `$t` (site_id, type, data, error, fetched_at) VALUES (:s, :k, :d, NULL, :f) ON DUPLICATE KEY UPDATE data = VALUES(data), error = NULL, fetched_at = VALUES(fetched_at)", ['s' => $id, 'k' => $type, 'd' => json_encode(self::table($report), JSON_UNESCAPED_UNICODE), 'f' => gmdate('Y-m-d H:i:s')]);
                $ok++;
            } catch (JobFailedException $e) {
                if ($e->httpStatus === 401 || $e->httpStatus === 403 || $e->httpStatus === 409) { throw $e; }   // the key itself is the problem: stop, the owner must fix it
                $db->query("INSERT INTO `$t` (site_id, type, data, error, fetched_at) VALUES (:s, :k, NULL, :e, :f) ON DUPLICATE KEY UPDATE error = VALUES(error), fetched_at = VALUES(fetched_at)", ['s' => $id, 'k' => $type, 'e' => mb_substr($e->getMessage(), 0, 240), 'f' => gmdate('Y-m-d H:i:s')]);
            }
        }
        try {   // the forum's own redirects, kept so the Redirect Rules page can list them without asking the forum
            $rows = DiscourseSeo::permalinks($id);
            $db->query("INSERT INTO `$t` (site_id, type, data, error, fetched_at) VALUES (:s, 'permalinks', :d, NULL, :f) ON DUPLICATE KEY UPDATE data = VALUES(data), error = NULL, fetched_at = VALUES(fetched_at)", ['s' => $id, 'd' => json_encode(['rows' => $rows], JSON_UNESCAPED_UNICODE), 'f' => gmdate('Y-m-d H:i:s')]);
        } catch (JobFailedException) { /* the reports above are what matter; the list is read again next time */ }
        return ['message' => "Read $ok of " . count(self::TYPES) . ' reports', 'data' => ['read' => $ok]];
    }

    /** @return array{reports:array<string,array<string,mixed>>,refresh_hours:int,choices:list<int>} */
    public static function view(int $siteId): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT type, data, error, fetched_at FROM `' . $db->t('discourse_reports') . '` WHERE site_id = :s', ['s' => $siteId]) as $r) {
            $d = $r['data'] !== null ? json_decode((string)$r['data'], true) : null;
            if (isset(self::TYPES[$r['type']])) { $out[$r['type']] = ['label' => self::TYPES[$r['type']], 'fetched_at' => $r['fetched_at'], 'error' => $r['error'], 'columns' => is_array($d) ? (array)($d['columns'] ?? []) : [], 'rows' => is_array($d) ? (array)($d['rows'] ?? []) : []]; }
        }
        foreach (self::TYPES as $k => $label) { $out[$k] ??= ['label' => $label, 'fetched_at' => null, 'error' => null, 'columns' => [], 'rows' => []]; }
        $out = array_replace(array_fill_keys(array_keys(self::TYPES), null), $out);   // always in the same order
        $pl = $db->fetchOne('SELECT data, fetched_at FROM `' . $db->t('discourse_reports') . "` WHERE site_id = :s AND type = 'permalinks'", ['s' => $siteId]); $pd = $pl && $pl['data'] !== null ? json_decode((string)$pl['data'], true) : null;
        return ['permalinks' => is_array($pd) ? (array)($pd['rows'] ?? []) : [], 'permalinks_at' => $pl['fetched_at'] ?? null, 'reports' => $out, 'refresh_hours' => self::hours($siteId), 'choices' => self::CHOICES];
    }

    public static function hours(int $siteId): int
    {
        $db = Database::getInstance();
        return (int)($db->fetchOne('SELECT refresh_hours FROM `' . $db->t('site_discourse') . '` WHERE site_id = :s', ['s' => $siteId])['refresh_hours'] ?? 24);
    }

    public static function setHours(int $siteId, int $hours): void
    {
        if (!in_array($hours, self::CHOICES, true)) { Validator::fail('hours', 'must be one of ' . implode(', ', self::CHOICES)); }
        $db = Database::getInstance();
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('site_discourse') . '` WHERE site_id = :s', ['s' => $siteId])) { throw new JobFailedException('Connect the forum first (an admin API key).', 409); }
        $db->query('UPDATE `' . $db->t('site_discourse') . '` SET refresh_hours = :h WHERE site_id = :s', ['h' => $hours, 's' => $siteId]);
    }

    public static function queueUnlessOpen(int $siteId, ?int $userId): int
    {
        $db = Database::getInstance(); $p = (string)json_encode(['site_id' => $siteId]);
        $open = $db->fetchOne('SELECT id FROM `' . $db->t('jobs') . "` WHERE type = 'discourse_reports' AND status IN ('queued','running') AND payload = :p", ['p' => $p]);
        return $open ? (int)$open['id'] : Jobs::enqueue('discourse_reports', ['site_id' => $siteId], $userId, 0, 1);
    }

    /** Queue a refresh for each forum whose timer says it is due (never read yet, or older than its hours). */
    public static function scheduleDue(): int
    {
        $db = Database::getInstance(); $n = 0;
        foreach ($db->fetchAll('SELECT d.site_id, d.refresh_hours, (SELECT MAX(r.fetched_at) FROM `' . $db->t('discourse_reports') . '` r WHERE r.site_id = d.site_id) last FROM `' . $db->t('site_discourse') . '` d WHERE d.refresh_hours > 0') as $r) {
            if (($r['last'] === null || strtotime((string)$r['last'] . ' UTC') < time() - (int)$r['refresh_hours'] * 3600) && self::queueUnlessOpen((int)$r['site_id'], null) > 0) { $n++; }
        }
        return $n;
    }
}
