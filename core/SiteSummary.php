<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * "All sites" view of a page: one row per site with the few numbers that page is about (what the dashboard does for the whole app). Every cell is plain text computed here;
 * null means there is no data for that site (shown as a dash), never a made-up zero. Counts are zero only where "none" is a real answer.
 */
final class SiteSummary
{
    /** @var array<string,array{title:string,columns:list<string>}> */
    public const PAGES = [
        'seo-analysis' => ['title' => 'SEO analysis, by site', 'columns' => ['Latest score', 'Last analysed', 'Analyses in 30 days']],
        'competitor' => ['title' => 'Competitor analysis, by site', 'columns' => ['Competitor analyses', 'Latest competitor', 'Last analysed']],
        'watchlist' => ['title' => 'Watchlist, by site', 'columns' => ['Pages watched', 'Down now', 'Paused', 'Average score']],
        'site-audit' => ['title' => 'Site audits, by site', 'columns' => ['Latest audit', 'Issues (high / medium / low)', 'Average score', 'In progress']],
        'opportunities' => ['title' => 'Search opportunities, by site', 'columns' => ['Close to page one', 'Low click rate', 'Competing pages', 'Falling', 'Possible extra clicks']],
        'local-seo' => ['title' => 'Local SEO, by site', 'columns' => ['Locations', 'With opening hours', 'With coordinates']],
        'image-seo' => ['title' => 'Images, by site', 'columns' => ['Images in the library', 'Without alt text', 'Alt-text list: open', 'Alt-text list: done']],
        'sitemaps' => ['title' => 'Sitemaps, by site', 'columns' => ['Sitemap entries', 'Last crawl']],
        '404-monitor' => ['title' => 'Missing pages (404), by site', 'columns' => ['Missing pages in 30 days', 'Hits', 'Last seen']],
        'redirections' => ['title' => 'Redirect rules, by site', 'columns' => ['Active rules', 'Inactive', 'Times used']],
        'alerts' => ['title' => 'Alerts, by site', 'columns' => ['Alerts in 7 days', 'Sent', 'Not sent', 'Latest']],
    ];

    /** @return array{page:string,title:string,columns:list<string>,rows:list<array{id:int,name:string,cells:list<?string>}>}|null */
    public static function forPage(string $page): ?array
    {
        if (!isset(self::PAGES[$page])) { return null; }
        $db = Database::getInstance();
        $by = match ($page) {
            'seo-analysis' => self::seo(), 'competitor' => self::competitor(), 'watchlist' => self::watchlist(), 'site-audit' => self::audits(), 'opportunities' => self::opportunities(),
            'local-seo' => self::locations(), 'image-seo' => self::images(), 'sitemaps' => self::sitemaps(), '404-monitor' => self::notFound(), 'redirections' => self::redirections(), default => self::alerts(),
        };
        $n = count(self::PAGES[$page]['columns']); $rows = [];
        foreach ($db->fetchAll('SELECT id, name FROM `' . $db->t('sites') . '` ORDER BY name') as $s) { $rows[] = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'cells' => $by[(int)$s['id']] ?? array_fill(0, $n, null)]; }
        return ['page' => $page, 'title' => self::PAGES[$page]['title'], 'columns' => self::PAGES[$page]['columns'], 'rows' => $rows];
    }

    private static function day(?string $dt): ?string { return $dt === null || $dt === '' ? null : substr($dt, 0, 10); }

    /** @return array<int,list<?string>> */
    private static function seo(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll("SELECT project_id, SUBSTRING_INDEX(GROUP_CONCAT(score ORDER BY analyzed_at DESC, id DESC), ',', 1) latest, MAX(analyzed_at) at, SUM(analyzed_at >= NOW() - INTERVAL 30 DAY) n30 FROM `{$db->t('seo_analysis')}` WHERE analysis_type = 'site' AND project_id > 0 GROUP BY project_id") as $r) {
            $out[(int)$r['project_id']] = [$r['latest'] === null || $r['latest'] === '' ? null : (string)(int)$r['latest'], self::day($r['at']), (string)(int)$r['n30']];
        }
        return $out;
    }

    private static function competitor(): array
    {
        $db = Database::getInstance(); $t = $db->t('seo_analysis'); $out = [];
        foreach ($db->fetchAll("SELECT project_id, COUNT(*) n, MAX(id) last_id, MAX(analyzed_at) at FROM `$t` WHERE analysis_type = 'competitor' AND project_id > 0 GROUP BY project_id") as $r) {
            $u = $db->fetchOne("SELECT url FROM `$t` WHERE id = :i", ['i' => (int)$r['last_id']]);
            $out[(int)$r['project_id']] = [(string)(int)$r['n'], $u ? preg_replace('#^https?://#', '', rtrim((string)$u['url'], '/')) : null, self::day($r['at'])];
        }
        return $out;
    }

    private static function watchlist(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll("SELECT project_id, COUNT(*) n, SUM(last_status = 'down') d, SUM(enabled = 0) p, AVG(last_score) s FROM `{$db->t('watch_items')}` WHERE project_id > 0 GROUP BY project_id") as $r) {
            $out[(int)$r['project_id']] = [(string)(int)$r['n'], (string)(int)$r['d'], (string)(int)$r['p'], $r['s'] === null ? null : (string)(int)round((float)$r['s'])];
        }
        return $out;
    }

    private static function audits(): array
    {
        $db = Database::getInstance(); $a = $db->t('audits'); $out = [];
        foreach ($db->fetchAll("SELECT a.project_id, a.finished_at, a.summary FROM `$a` a JOIN (SELECT project_id, MAX(id) mid FROM `$a` WHERE status = 'done' AND project_id > 0 GROUP BY project_id) m ON m.mid = a.id") as $r) {
            $s = json_decode((string)$r['summary'], true) ?: []; $sev = (array)($s['by_severity'] ?? []);
            $out[(int)$r['project_id']] = [self::day($r['finished_at']), $sev ? (int)($sev['high'] ?? 0) . ' / ' . (int)($sev['medium'] ?? 0) . ' / ' . (int)($sev['low'] ?? 0) : null, isset($s['avg_score']) ? (string)$s['avg_score'] : null, null];
        }
        foreach ($db->fetchAll("SELECT project_id, SUM(status = 'running') r, SUM(status = 'queued') q FROM `$a` WHERE status IN ('queued','running') AND project_id > 0 GROUP BY project_id") as $r) {
            $txt = trim(((int)$r['r'] > 0 ? 'running' : '') . ((int)$r['r'] > 0 && (int)$r['q'] > 0 ? ', ' : '') . ((int)$r['q'] > 0 ? 'waiting in line' : ''));
            $out[(int)$r['project_id']] ??= [null, null, null, null]; $out[(int)$r['project_id']][3] = $txt;
        }
        return $out;
    }

    private static function opportunities(): array
    {
        $db = Database::getInstance(); $out = []; $o = new Opportunities();
        foreach ($db->fetchAll('SELECT id FROM `' . $db->t('sites') . '`') as $s) {
            $r = $o->find((int)$s['id'], null, 1);
            if ($r['has_data']) { $m = $r['summary']; $out[(int)$s['id']] = [(string)$m['striking_distance'], (string)$m['ctr_gap'], (string)$m['cannibalisation'], (string)$m['falling'], (string)$m['potential_clicks']]; }
        }
        return $out;
    }

    private static function locations(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll("SELECT project_id, COUNT(*) n, SUM(business_hours IS NOT NULL AND business_hours <> '') h, SUM(latitude IS NOT NULL AND longitude IS NOT NULL) g FROM `{$db->t('local_locations')}` WHERE project_id > 0 GROUP BY project_id") as $r) {
            $out[(int)$r['project_id']] = [(string)(int)$r['n'], (string)(int)$r['h'], (string)(int)$r['g']];
        }
        return $out;
    }

    private static function images(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT site_id, data FROM `' . $db->t('site_remote') . "` WHERE kind = 'media' AND state = 'ok' AND data IS NOT NULL") as $r) {
            $d = json_decode((string)$r['data'], true) ?: [];
            $out[(int)$r['site_id']] = [isset($d['images']) ? (string)(int)$d['images'] : null, isset($d['images_without_alt']) ? (string)(int)$d['images_without_alt'] : null, null, null];
        }
        foreach ($db->fetchAll("SELECT site_id, SUM(status = 'open') o, SUM(status = 'applied') a FROM `{$db->t('media_missing')}` GROUP BY site_id") as $r) {
            $out[(int)$r['site_id']] ??= [null, null, null, null]; $out[(int)$r['site_id']][2] = (string)(int)$r['o']; $out[(int)$r['site_id']][3] = (string)(int)$r['a'];
        }
        return $out;
    }

    private static function sitemaps(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll("SELECT project_id, COUNT(*) n, MAX(created_at) at FROM `{$db->t('sitemaps')}` WHERE project_id > 0 GROUP BY project_id") as $r) { $out[(int)$r['project_id']] = [(string)(int)$r['n'], self::day($r['at'])]; }
        return $out;
    }

    private static function notFound(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll("SELECT project_id, COUNT(*) n, SUM(hits) h, MAX(last_accessed) at FROM `{$db->t('404_monitor')}` WHERE project_id > 0 AND last_accessed >= NOW() - INTERVAL 30 DAY GROUP BY project_id") as $r) { $out[(int)$r['project_id']] = [(string)(int)$r['n'], (string)(int)$r['h'], self::day($r['at'])]; }
        return $out;
    }

    private static function redirections(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll("SELECT project_id, SUM(status = 'active') a, SUM(status = 'inactive') i, SUM(hits) h FROM `{$db->t('redirections')}` WHERE project_id > 0 GROUP BY project_id") as $r) { $out[(int)$r['project_id']] = [(string)(int)$r['a'], (string)(int)$r['i'], (string)(int)$r['h']]; }
        return $out;
    }

    private static function alerts(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll("SELECT project_id, COUNT(*) n, SUM(outcome = 'sent') s, MAX(created_at) at FROM `{$db->t('alert_log')}` WHERE project_id > 0 AND created_at >= NOW() - INTERVAL 7 DAY GROUP BY project_id") as $r) { $out[(int)$r['project_id']] = [(string)(int)$r['n'], (string)(int)$r['s'], (string)((int)$r['n'] - (int)$r['s']), self::day($r['at'])]; }
        return $out;
    }
}
