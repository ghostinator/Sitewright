<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * One row per connected site for the dashboard's "All sites" view: latest score, 28-day search numbers and recent 404s.
 * A value is null when there is no data (never 0 for "unknown"). Later features add their own columns here.
 */
final class OverviewController
{
    public function sites(array $params): never
    {
        Response::success('Overview', ['sites' => self::rows()]);
    }

    /** @return array<int,array<string,mixed>> */
    public static function rows(): array
    {
        $db = Database::getInstance();
        $sites = $db->fetchAll('SELECT id, name, base_url, sync_enabled FROM `' . $db->t('sites') . '` ORDER BY name');
        $score = self::byProject("SELECT project_id, SUBSTRING_INDEX(GROUP_CONCAT(score ORDER BY analyzed_at DESC, id DESC), ',', 1) v, MAX(analyzed_at) at FROM `{$db->t('seo_analysis')}` WHERE analysis_type = 'site' AND project_id > 0 AND score IS NOT NULL GROUP BY project_id");
        $search = self::byProject("SELECT project_id, SUM(impressions) imp, SUM(clicks) clk FROM `{$db->t('analytics_keywords')}` WHERE project_id > 0 AND `date` >= CURDATE() - INTERVAL 28 DAY GROUP BY project_id");
        $nf = self::byProject("SELECT project_id, COUNT(*) n FROM `{$db->t('404_monitor')}` WHERE project_id > 0 AND last_accessed >= NOW() - INTERVAL 30 DAY GROUP BY project_id");
        $watch = self::byProject("SELECT project_id, COUNT(*) n, SUM(last_status = 'down') d FROM `{$db->t('watch_items')}` WHERE enabled = 1 AND project_id > 0 GROUP BY project_id");
        $upd = self::updates();
        $out = [];
        foreach ($sites as $s) {
            $id = (int)$s['id'];
            $out[] = [
                'id' => $id, 'name' => $s['name'], 'base_url' => $s['base_url'], 'plugin' => (bool)(int)$s['sync_enabled'],
                'last_score' => isset($score[$id]) ? (int)$score[$id]['v'] : null, 'last_analyzed_at' => $score[$id]['at'] ?? null,
                'impressions' => isset($search[$id]) ? (int)$search[$id]['imp'] : null, 'clicks' => isset($search[$id]) ? (int)$search[$id]['clk'] : null,
                'not_found' => (int)($nf[$id]['n'] ?? 0), 'watched' => (int)($watch[$id]['n'] ?? 0), 'down' => (int)($watch[$id]['d'] ?? 0),
                'updates' => $upd[$id] ?? null,   // null: nothing reports updates for this site; []: it reports and none are waiting
            ];
        }
        return $out;
    }

    /**
     * What is waiting to be updated, per site, from whatever the site reports: the WordPress plugin's version counts, a connected Discourse forum, a connected Piwigo gallery.
     * @return array<int,list<string>> site id => short phrases ("WordPress", "2 plugins", "Discourse 3.5.0"); an empty list means it reports and nothing is waiting
     */
    public static function updates(): array
    {
        $db = Database::getInstance(); $out = [];
        foreach ($db->fetchAll('SELECT site_id, kind, data FROM `' . $db->t('site_remote') . "` WHERE kind IN ('versions','discourse','piwigo') AND state = 'ok' AND data IS NOT NULL") as $r) {
            $d = json_decode((string)$r['data'], true); if (!is_array($d)) { continue; }
            $id = (int)$r['site_id']; $out[$id] ??= []; $n = static fn (string $k): int => max(0, (int)($d[$k] ?? 0));
            $plural = static fn (int $c, string $w): string => $c . ' ' . $w . ($c === 1 ? '' : 's');
            if ($r['kind'] === 'versions') {
                if (!empty($d['core_update'])) { $out[$id][] = 'WordPress'; }
                if ($n('plugin_updates') > 0) { $out[$id][] = $plural($n('plugin_updates'), 'plugin'); }
                if ($n('theme_updates') > 0) { $out[$id][] = $plural($n('theme_updates'), 'theme'); }
            } elseif ($r['kind'] === 'discourse') {
                if ($n('behind') > 0) { $out[$id][] = 'Discourse ' . (string)($d['latest'] ?? ''); }
                $tb = count((array)($d['themes_behind'] ?? [])); if ($tb > 0) { $out[$id][] = $plural($tb, 'theme/component'); }
            } else {
                if (($d['need_update'] ?? null) === true) { $out[$id][] = 'Piwigo'; }
                if (($d['extensions_need_update'] ?? null) === true) { $out[$id][] = 'plugins/themes'; }
            }
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> rows keyed by project_id */
    private static function byProject(string $sql): array
    {
        $by = [];
        foreach (Database::getInstance()->fetchAll($sql) as $r) { $by[(int)$r['project_id']] = $r; }
        return $by;
    }
}
