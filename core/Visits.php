<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Page views the WordPress plugin counted on the site itself (plugin 1.4+, after the owner ticks "Visit counts"). First-party: no tag, no cookie, nothing leaves the site except the
 * daily totals this server reads. Browsers that block it (Do Not Track), signed-in users and known bots are not counted, so the number is lower than Cloudflare's and different from Google's.
 */
final class Visits
{
    public const KEEP_DAYS = 120;
    public const TOP_PAGES = 25;

    /** Reads what the plugin has counted since a few days before the last day we have, and stores it. @return array{0:int,1:array<string,mixed>} days stored and the data to keep */
    public static function fetch(array $site, string $secret, string $route): array
    {
        $db = Database::getInstance(); $id = (int)$site['id']; $tv = $db->t('site_visits'); $tp = $db->t('site_visit_pages');
        $last = $db->fetchOne("SELECT MAX(day) d FROM `$tv` WHERE site_id = :s", ['s' => $id])['d'] ?? null;
        $from = $last !== null ? gmdate('Y-m-d', strtotime((string)$last . ' UTC') - 2 * 86400) : gmdate('Y-m-d', time() - 35 * 86400);
        $r = SiteRemote::get($site, $secret, $route, ['from' => $from]);
        $rows = [];
        foreach (is_array($r['days'] ?? null) ? array_slice($r['days'], 0, self::KEEP_DAYS + 5) : [] as $d) {
            if (!is_array($d) || !is_string($d['day'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d['day']) !== 1 || $d['day'] > gmdate('Y-m-d', time() + 86400)) { continue; }
            $pages = [];
            foreach (is_array($d['pages'] ?? null) ? array_slice($d['pages'], 0, self::TOP_PAGES) : [] as $p) {
                $path = is_array($p) ? SiteRemote::cleanPath($p[0] ?? null) : null;
                if ($path !== null && mb_strlen($path) <= 300) { $pages[sha1($path)] = [$path, max(0, min(2000000000, (int)($p[1] ?? 0)))]; }
            }
            $rows[$d['day']] = [max(0, min(2000000000, (int)($d['views'] ?? 0))), $pages];
        }
        $db->transaction(function (Database $db) use ($id, $rows, $tv, $tp): void {
            foreach ($rows as $day => [$views, $pages]) {
                $db->query("INSERT INTO `$tv` (site_id, day, views) VALUES (:s, :d, :v) ON DUPLICATE KEY UPDATE views = VALUES(views)", ['s' => $id, 'd' => $day, 'v' => $views]);
                $db->query("DELETE FROM `$tp` WHERE site_id = :s AND day = :d", ['s' => $id, 'd' => $day]);
                foreach ($pages as $hash => [$path, $n]) { $db->query("INSERT INTO `$tp` (site_id, day, path_hash, path, views) VALUES (:s, :d, :h, :p, :v)", ['s' => $id, 'd' => $day, 'h' => $hash, 'p' => $path, 'v' => $n]); }
            }
            $cut = gmdate('Y-m-d', time() - self::KEEP_DAYS * 86400);
            $db->query("DELETE FROM `$tv` WHERE site_id = :s AND day < :c", ['s' => $id, 'c' => $cut]);
            $db->query("DELETE FROM `$tp` WHERE site_id = :s AND day < :c", ['s' => $id, 'c' => $cut]);
        });
        return [count($rows), ['days' => count($rows)]];
    }

    /** The owner took the choice back (or the plugin cannot offer it): nothing counted is kept. */
    public static function forget(int $siteId): void
    {
        $db = Database::getInstance();
        foreach (['site_visits', 'site_visit_pages'] as $t) { $db->query('DELETE FROM `' . $db->t($t) . '` WHERE site_id = :s', ['s' => $siteId]); }
    }

    /** @return array{cur:int,prev:int}|null views in the 7 days up to today and the 7 before; null when nothing has been counted for the site */
    public static function weekPair(int $siteId): ?array
    {
        $db = Database::getInstance(); $t = $db->t('site_visits');
        $has = $db->fetchOne("SELECT COUNT(*) n FROM `$t` WHERE site_id = :s", ['s' => $siteId]);
        if ((int)($has['n'] ?? 0) === 0) { return null; }
        $sum = static fn (string $a, string $b): int => (int)($db->fetchOne("SELECT COALESCE(SUM(views), 0) n FROM `$t` WHERE site_id = :s AND day BETWEEN :a AND :b", ['s' => $siteId, 'a' => $a, 'b' => $b])['n'] ?? 0);
        return ['cur' => $sum(gmdate('Y-m-d', time() - 6 * 86400), gmdate('Y-m-d')), 'prev' => $sum(gmdate('Y-m-d', time() - 13 * 86400), gmdate('Y-m-d', time() - 7 * 86400))];
    }

    /** One site: the last 28 days, this week against the one before, the most viewed pages. @return array<string,mixed> */
    public static function view(int $siteId): array
    {
        $db = Database::getInstance(); $tv = $db->t('site_visits'); $tp = $db->t('site_visit_pages');
        $state = $db->fetchOne('SELECT state, fetched_at, error FROM `' . $db->t('site_remote') . "` WHERE site_id = :s AND kind = 'visits'", ['s' => $siteId]) ?? [];
        $from = gmdate('Y-m-d', time() - 27 * 86400);
        $days = array_map(static fn (array $r): array => [(string)$r['day'], (int)$r['views']], $db->fetchAll("SELECT day, views FROM `$tv` WHERE site_id = :s AND day >= :f ORDER BY day", ['s' => $siteId, 'f' => $from]));
        $pages = array_map(static fn (array $r): array => [(string)$r['path'], (int)$r['n']], $db->fetchAll("SELECT path, SUM(views) n FROM `$tp` WHERE site_id = :s AND day >= :f GROUP BY path_hash, path ORDER BY n DESC LIMIT 15", ['s' => $siteId, 'f' => $from]));
        return ['site_id' => $siteId, 'state' => $state['state'] ?? 'unknown', 'fetched_at' => $state['fetched_at'] ?? null, 'error' => $state['error'] ?? null, 'days' => $days, 'week' => self::weekPair($siteId), 'pages' => $pages];
    }

    /** @return array<int,array{cur:int,prev:int}> the week pair for every site that has counts */
    public static function weeks(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT DISTINCT site_id FROM `' . $db->t('site_visits') . '`') as $r) { $w = self::weekPair((int)$r['site_id']); if ($w !== null) { $out[(int)$r['site_id']] = $w; } }
        return $out;
    }
}
