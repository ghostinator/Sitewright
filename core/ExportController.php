<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * CSV downloads for the monitoring data. UTF-8 with a byte-order mark (so Excel reads accented titles), one fixed file name per export
 * (no user input in headers), every text cell neutralised against spreadsheet formulas. None of these contain visitor IP addresses.
 * "PDF" is the browser's own Save as PDF from the print-styled report, not a server-side renderer.
 */
final class ExportController
{
    private const OPP_LABELS = ['ctr_gap' => 'Low click-through', 'striking_distance' => 'Within reach of page one', 'cannibalisation' => 'Pages competing', 'falling' => 'Losing clicks'];

    public function audit(array $params): never
    {
        $db = Database::getInstance();
        $id = Validator::id($params['id'] ?? null);
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('audits') . '` WHERE id = :i', ['i' => $id])) { Response::notFound('Audit not found'); }
        $part = Validator::enum(['p' => Request::query('part')], 'p', ['issues', 'pages'], 'issues');
        if ($part === 'pages') {
            $rows = array_map(static fn (array $r): array => [$r['url'], $r['title'], $r['score'], $r['word_count'], $r['load_ms'], $r['inbound'], $r['noindex'] ? 'Yes' : 'No'],
                $db->fetchAll('SELECT url, title, score, word_count, load_ms, inbound, noindex FROM `' . $db->t('audit_pages') . '` WHERE audit_id = :a ORDER BY score IS NULL, score, url LIMIT 100000', ['a' => $id]));
            $this->send('audit-pages', ['Page', 'Title', 'Score', 'Words', 'Fetch time (ms)', 'Linked from', 'Noindex'], $rows);
        }
        $rows = array_map(static fn (array $r): array => [ucfirst($r['severity']), SiteAudit::CATALOG[$r['code']][1] ?? $r['code'], $r['url'], $r['detail'], implode(' ', Remedies::for($r['code'], [])['steps'])],
            $db->fetchAll('SELECT code, severity, url, detail FROM `' . $db->t('audit_issues') . "` WHERE audit_id = :a ORDER BY FIELD(severity, 'high', 'medium', 'low'), code, url LIMIT 100000", ['a' => $id]));
        $this->send('audit-issues', ['Priority', 'Problem', 'Page', 'Detail', 'How to fix'], $rows);
    }

    public function watch(array $params): never
    {
        $db = Database::getInstance();
        $project = Request::queryInt('project_id', 0, 0, PHP_INT_MAX);
        $rows = array_map(static fn (array $r): array => [$r['site'], $r['url'], $r['label'], $r['last_status'], $r['last_score'], $r['interval_hours'], $r['last_run_at'], $r['last_error']],
            $db->fetchAll('SELECT s.name AS site, w.url, w.label, w.last_status, w.last_score, w.interval_hours, w.last_run_at, w.last_error FROM `' . $db->t('watch_items') . '` w LEFT JOIN `' . $db->t('sites') . '` s ON s.id = w.project_id'
                . ($project > 0 ? ' WHERE w.project_id = :p' : '') . ' ORDER BY s.name, w.url LIMIT 100000', $project > 0 ? ['p' => $project] : []));
        $this->send('watchlist', ['Site', 'Page', 'Name', 'Status', 'Score', 'Checked every (hours)', 'Last check', 'Last error'], $rows);
    }

    public function watchHistory(array $params): never
    {
        $db = Database::getInstance();
        $id = Validator::id($params['id'] ?? null);
        if (!$db->fetchOne('SELECT 1 x FROM `' . $db->t('watch_items') . '` WHERE id = :i', ['i' => $id])) { Response::notFound('Not on the watchlist'); }
        $rows = [];
        foreach ($db->fetchAll('SELECT analyzed_at, score, results FROM `' . $db->t('seo_analysis') . '` WHERE watch_id = :i ORDER BY analyzed_at DESC, id DESC LIMIT 20000', ['i' => $id]) as $r) {
            $x = json_decode((string)$r['results'], true) ?: [];
            $rows[] = [$r['analyzed_at'], $r['score'], $x['performance']['load_time'] ?? '', $x['basic']['word_count'] ?? '', !empty($x['basic']['noindex']) ? 'Yes' : 'No'];
        }
        $this->send('watch-history', ['Checked', 'Score', 'Fetch time (s)', 'Words', 'Noindex'], $rows);
    }

    public function overview(array $params): never
    {
        $rows = array_map(static fn (array $r): array => [$r['name'], $r['base_url'], $r['last_score'], $r['watched'], $r['down'], $r['impressions'], $r['clicks'], $r['not_found'], $r['updates'] === null ? '' : ($r['updates'] ? implode(', ', $r['updates']) : 'none')], OverviewController::rows());
        $this->send('sites-overview', ['Site', 'Address', 'Latest score', 'Watched pages', 'Pages down', 'Impressions (28d)', 'Clicks (28d)', '404s (30d)', 'Updates waiting'], $rows);
    }

    public function opportunities(array $params): never
    {
        $type = Validator::enum(['t' => Request::query('type')], 't', Opportunities::TYPES, null);
        $found = (new Opportunities())->find(Request::queryInt('project_id', 0, 0, PHP_INT_MAX), $type, 500);
        $db = Database::getInstance();
        $names = array_column($db->fetchAll('SELECT id, name FROM `' . $db->t('sites') . '`'), 'name', 'id');
        $rows = array_map(static fn (array $i): array => [self::OPP_LABELS[$i['type']] ?? $i['type'], $names[$i['project_id']] ?? '', $i['query'], $i['page'], $i['impressions'], $i['clicks'], $i['ctr'], $i['position'], $i['potential_clicks'], $i['advice']], $found['items']);
        $this->send('search-opportunities', ['Type', 'Site', 'Query', 'Page', 'Views', 'Clicks', 'Click-through %', 'Position', 'Could gain (clicks)', 'What to do'], $rows);
    }

    public function analyses(array $params): never
    {
        $db = Database::getInstance();
        $type = Validator::enum(['t' => Request::query('type')], 't', ['site', 'competitor'], 'site');
        $project = Request::queryInt('project_id', 0, 0, PHP_INT_MAX);
        $rows = [];
        foreach ($db->fetchAll('SELECT url, analysis_type, score, results, watch_id, analyzed_at FROM `' . $db->t('seo_analysis') . '` WHERE analysis_type = :t' . ($project > 0 ? ' AND project_id = :p' : '')
            . ' ORDER BY analyzed_at DESC, id DESC LIMIT 5000', ['t' => $type] + ($project > 0 ? ['p' => $project] : [])) as $r) {
            $x = json_decode((string)$r['results'], true) ?: [];
            $rows[] = [$r['analyzed_at'], $r['url'], $r['analysis_type'], $r['score'], $x['basic']['title_length'] ?? '', $x['meta']['description_length'] ?? '', $x['headings']['h1_count'] ?? '', $x['basic']['word_count'] ?? '',
                $x['performance']['load_time'] ?? '', isset($x['security']['uses_https']) ? ($x['security']['uses_https'] ? 'Yes' : 'No') : '', !empty($x['basic']['noindex']) ? 'Yes' : 'No', $r['watch_id'] ? 'Yes' : 'No'];
        }
        $this->send('seo-analyses', ['Analysed', 'Page', 'Type', 'Score', 'Title length', 'Description length', 'H1 count', 'Words', 'Fetch time (s)', 'HTTPS', 'Noindex', 'From the watchlist'], $rows);
    }

    public function keywords(array $params): never
    {
        $db = Database::getInstance();
        $project = Request::queryInt('project_id', 0, 0, PHP_INT_MAX);
        $days = Request::queryInt('days', 28, 1, 365);
        $rows = array_map(static fn (array $r): array => [$r['keyword'], $r['imp'], $r['clk'], $r['pos'] === null ? '' : round((float)$r['pos'], 1), (int)$r['imp'] > 0 ? round((int)$r['clk'] / (int)$r['imp'] * 100, 2) : ''],
            $db->fetchAll('SELECT keyword, SUM(impressions) imp, SUM(clicks) clk, AVG(position) pos FROM `' . $db->t('analytics_keywords') . '` WHERE `date` >= CURDATE() - INTERVAL ' . $days . ' DAY' . ($project > 0 ? ' AND project_id = :p' : '')
                . ' GROUP BY keyword_hash, keyword ORDER BY imp DESC LIMIT 50000', $project > 0 ? ['p' => $project] : []));
        $this->send('keywords', ['Keyword', 'Views', 'Clicks', 'Average position', 'Click-through %'], $rows);
    }

    public function redirectSuggestions(array $params): never
    {
        $rows = [];
        foreach (SuggestionController::compute(Request::queryInt('project_id', 0, 0, PHP_INT_MAX))['items'] as $i) {
            foreach ($i['suggestions'] as $s) { $rows[] = [$i['uri'], $i['hits'], $s['target'], $s['score'], $s['reason']]; }
        }
        $this->send('redirect-suggestions', ['404 address', 'Hits', 'Suggested page', 'Match %', 'Why'], $rows);
    }

    /** @param string[] $header @param iterable<array<int,mixed>> $rows */
    /** Every site with its host, Cloudflare, jobs, mailboxes and expiry dates (administrators: it comes from host and Cloudflare reads). */
    public function sites(array $params): never
    {
        $db = Database::getInstance(); $facts = DashboardHealth::all()['sites'];
        $exp = []; foreach ($db->fetchAll('SELECT site_id, kind, expires_at FROM `' . $db->t('site_expiry') . '`') as $e) { $exp[(int)$e['site_id']][(string)$e['kind']] = $e['expires_at']; }
        $rows = [];
        foreach ($db->fetchAll('SELECT id, name, base_url, is_alias, sync_enabled, plugin_version, last_status, last_sync_at FROM `' . $db->t('sites') . '` ORDER BY name') as $x) {
            $f = $facts[(int)$x['id']] ?? []; $id = (int)$x['id'];
            $rows[] = [$x['name'], $x['base_url'], (int)$x['is_alias'] ? 'Yes' : 'No', (int)$x['sync_enabled'] ? 'WordPress plugin ' . $x['plugin_version'] : 'No plugin', $x['last_status'], $x['last_sync_at'], $f['host'] ?? '', isset($f['on_cloudflare']) ? ($f['on_cloudflare'] ? 'Yes' : 'No') : '', $f['cf_plan'] ?? '', $f['dns_records'] ?? '', $f['cron'] ?? '', $f['mailboxes'] ?? '', $f['cert_days'] ?? '', $exp[$id]['cert'] ?? '', $exp[$id]['domain'] ?? ''];
        }
        $this->send('sites', ['Site', 'Address', 'Alias', 'Plugin', 'Sync status', 'Last sync', 'Host account', 'On Cloudflare', 'Cloudflare plan', 'DNS records', 'Scheduled jobs', 'Mailboxes', 'Host certificate days left', 'Certificate expires', 'Domain expires'], $rows);
    }

    /** One row per site tied to a hosting account: what Sitewright last read from that host. */
    public function hosting(array $params): never
    {
        $db = Database::getInstance(); $facts = DashboardHealth::all()['sites']; $usage = []; $bk = [];
        foreach ($db->fetchAll('SELECT site_id, kind, data_json FROM `' . $db->t('site_hosting_facts') . "` WHERE kind IN ('usage', 'account')") as $f) {
            $d = (array)json_decode((string)$f['data_json'], true);
            if ($f['kind'] === 'usage') { $usage[(int)$f['site_id']] = $d['disk']['percent'] ?? ''; } else { $days = array_filter(array_map(static fn ($x) => $x['newest_days'] ?? null, (array)($d['backups']['folders'] ?? [])), static fn ($v) => $v !== null); $bk[(int)$f['site_id']] = $days ? min($days) : ''; }
        }
        $rows = [];
        foreach ($db->fetchAll('SELECT a.name an, a.kind, a.last_test_ok, a.last_test_at, s.id, s.name, s.hosting_docroot, s.is_alias FROM `' . $db->t('hosting_accounts') . '` a LEFT JOIN `' . $db->t('sites') . '` s ON s.hosting_account_id = a.id ORDER BY a.name, s.name') as $r) {
            $id = (int)($r['id'] ?? 0); $f = $facts[$id] ?? [];
            $rows[] = [$r['an'], $r['kind'], $r['last_test_at'] === null ? 'Not tested' : ((int)$r['last_test_ok'] === 1 ? 'Connected' : 'Not working'), $r['last_test_at'], $r['name'] ?? '', (int)($r['is_alias'] ?? 0) ? 'Yes' : '', $r['hosting_docroot'] ?? '', $usage[$id] ?? '', $bk[$id] ?? '', $f['cert_days'] ?? '', $f['cron'] ?? '', $f['mailboxes'] ?? ''];
        }
        $this->send('hosting', ['Account', 'Kind', 'Connection', 'Tested at (UTC)', 'Site', 'Alias', 'Folder on the host', 'Disk used (%)', 'Newest backup (days old)', 'Certificate days left', 'Scheduled jobs', 'Mailboxes'], $rows);
    }

    /** Everything that needs attention now (administrators), as the Overview and Alerts pages list it. */
    public function problems(array $params): never
    {
        $this->send('open-problems', ['Site', 'Level', 'Kind', 'What', 'Where to fix it'], array_map(static fn (array $i): array => [$i['name'], $i['level'], $i['kind'], $i['text'], $i['go']], DashboardHealth::all()['items']));
    }

    /** Certificate and domain expiry dates of every site, soonest first. Aliases are included: their domain expiry is still watched. */
    public function expiry(array $params): never
    {
        $this->send('expiry-dates', ['Site', 'Alias', 'What', 'Ends (UTC)', 'Days left', 'State', 'Detail', 'Checked at (UTC)'], array_map(static fn (array $r): array => [$r['site'], $r['alias'] ? 'Yes' : '', $r['kind'], $r['ends'], $r['days'] ?? '', $r['state'], $r['detail'], $r['checked']], SiteExpiry::rows()));
    }

    /** The audit log (administrators), filtered the way the page is: action, search text, sort. No addresses. */
    public function auditLog(array $params): never
    {
        $db = Database::getInstance(); $action = Request::query('action'); [$w, $b] = AuditController::filter(is_string($action) ? $action : '', (string)Request::query('q', ''));
        $by = in_array(Request::query('sort'), ['id', 'created_at', 'username', 'action'], true) ? Request::query('sort') : 'id'; $dir = strtolower((string)Request::query('dir', 'desc')) === 'asc' ? 'ASC' : 'DESC';
        $rows = array_map(static fn (array $r): array => [$r['created_at'], $r['username'], $r['action'], $r['detail']], $db->fetchAll('SELECT created_at, username, action, detail FROM `' . $db->t('audit_log') . '`' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . " ORDER BY `$by` $dir, id DESC LIMIT 100000", $b));
        $this->send('audit-log', ['Time (UTC)', 'User', 'Action', 'Detail'], $rows);
    }

    private function send(string $name, array $header, iterable $rows): never
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header, ',', '"', '');
        foreach ($rows as $row) { fputcsv($out, array_map(static fn (mixed $v): string|int|float => is_int($v) || is_float($v) ? $v : Validator::csvCell($v), $row), ',', '"', ''); }
        rewind($out);
        Response::raw((string)stream_get_contents($out), 'text/csv; charset=utf-8', ['Content-Disposition' => 'attachment; filename="' . $name . '-' . gmdate('Y-m-d') . '.csv"', 'X-Content-Type-Options' => 'nosniff']);
    }
}
