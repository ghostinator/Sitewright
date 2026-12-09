<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * What needs attention across the sites, and what each site runs on, from what Sitewright already keeps (no call to a host or to Cloudflare). Administrators only: it carries host and Cloudflare details.
 * A reading older than STALE_DAYS counts as "not read recently", never as fine.
 * Each item: site_id, name, level (bad|warn), kind, text, go (the page that fixes it).
 */
final class DashboardHealth
{
    public const STALE_DAYS = 7;
    public const DISK_WARN = 85;
    public const DISK_BAD = 95;
    public const BACKUP_DAYS = 7;
    private const RANK = ['bad' => 0, 'warn' => 1];

    /** @return array{items:list<array<string,mixed>>,sites:array<int,array<string,mixed>>} */
    public static function all(?int $now = null): array
    {
        $now ??= time(); $db = Database::getInstance(); $items = []; $sites = []; $silenced = [];
        $rows = $db->fetchAll('SELECT s.id, s.name, s.last_status, s.last_error, a.name AS host_account, s.ssh_container, s.ssh_service, a.id AS acct_id, a.kind AS acct_kind, a.ssh_facts, a.ssh_facts_at FROM `' . $db->t('sites') . '` s LEFT JOIN `' . $db->t('hosting_accounts') . '` a ON a.id = s.hosting_account_id WHERE s.is_alias = 0 ORDER BY s.name');
        $add = static function (array $s, string $level, string $kind, string $text, string $go, array $quiet = [], int $acct = 0) use (&$items): void { $items[] = ['site_id' => (int)$s['id'], 'name' => (string)$s['name'], 'level' => $level, 'kind' => $kind, 'text' => $text, 'go' => $go, 'account_id' => $acct, 'quiet' => $quiet]; };
        $facts = []; foreach ($db->fetchAll('SELECT site_id, kind, data_json, read_at FROM `' . $db->t('site_hosting_facts') . '`') as $f) { $facts[(int)$f['site_id']][(string)$f['kind']] = ['d' => (array)json_decode((string)$f['data_json'], true), 'at' => (string)$f['read_at']]; }
        $snap = []; foreach ($db->fetchAll('SELECT site_id, area, data, fetched_at FROM `' . $db->t('cloudflare_snapshot') . "` WHERE area IN ('zone', 'workers', 'dns')") as $r) { $snap[(int)$r['site_id']][(string)$r['area']] = ['d' => $r['data'] === null ? null : json_decode((string)$r['data'], true), 'at' => (string)$r['fetched_at']]; }
        $cf = array_column(CloudflareReview::overview(), null, 'site_id'); $upd = OverviewController::updates();
        $down = []; foreach ($db->fetchAll('SELECT project_id, COUNT(*) n FROM `' . $db->t('watch_items') . "` WHERE enabled = 1 AND last_status = 'down' AND project_id > 0 GROUP BY project_id") as $r) { $down[(int)$r['project_id']] = (int)$r['n']; }
        $old = static fn (?string $at): bool => $at === null || ($now - (int)strtotime($at . ' UTC')) > self::STALE_DAYS * 86400;
        $scans = []; foreach ($db->fetchAll('SELECT hosting_account_id a, scan_kind k, data_json, read_at FROM `' . $db->t('ssh_scans') . '` WHERE read_at > :c ORDER BY id DESC', ['c' => gmdate('Y-m-d H:i:s', $now - 8 * 86400)]) as $r) { $scans[(int)$r['a']][(string)$r['k']][] = ['d' => json_decode((string)$r['data_json'], true), 'at' => (string)$r['read_at']]; }
        $svc = []; foreach ($rows as $s) { foreach (SshHost::servicesOf((string)$s['ssh_service']) as $n) { $svc[(int)$s['acct_id']][$n] = true; } }
        $mapped = []; foreach ($rows as $s) { foreach (SshHost::containersOf((string)$s['ssh_container']) as $n) { $mapped[(int)$s['acct_id']][$n] = true; } }
        foreach ($rows as $s) {
            $id = (int)$s['id']; $n0 = count($items); $F = $facts[$id] ?? []; $C = $snap[$id] ?? [];
            if (($down[$id] ?? 0) > 0) { $add($s, 'bad', 'down', $down[$id] . ' watched page' . ($down[$id] === 1 ? ' is' : 's are') . ' down', 'watchlist'); }
            if (!empty($s['last_error']) || ($s['last_status'] ?? '') === 'error') { $add($s, 'warn', 'sync', 'The site could not be read: ' . mb_substr((string)$s['last_error'], 0, 120), 'sites'); }
            if (isset($F['ssl']) && !$old($F['ssl']['at'])) { $v = (array)($F['ssl']['d']['verdict'] ?? []); if (in_array($v['level'] ?? '', ['bad', 'warn'], true)) { $add($s, (string)$v['level'], 'certificate', mb_substr((string)$v['text'], 0, 160), 'certificates'); } }
            $disk = $F['usage']['d']['disk']['percent'] ?? null;
            if ($disk !== null && isset($F['usage']) && !$old($F['usage']['at']) && (int)$disk >= self::DISK_WARN) { $add($s, (int)$disk >= self::DISK_BAD ? 'bad' : 'warn', 'disk', 'The hosting account is ' . (int)$disk . '% full', 'hosting'); }
            if (isset($F['account']) && !$old($F['account']['at'])) {
                $b = (array)($F['account']['d']['backups'] ?? []); $days = array_filter(array_map(static fn ($x) => $x['newest_days'] ?? null, (array)($b['folders'] ?? [])), static fn ($x) => $x !== null);
                if ($days && min($days) > self::BACKUP_DAYS) { $add($s, 'warn', 'backup', 'The newest backup is ' . min($days) . ' days old', 'hosting'); }
            }
            $hi = (int)($cf[$id]['counts']['high'] ?? 0); if ($hi > 0) { $add($s, 'warn', 'cloudflare', $hi . ' high-priority Cloudflare finding' . ($hi === 1 ? '' : 's'), 'cloudflare'); }
            $u = $upd[$id] ?? []; if ($u) { $add($s, 'warn', 'updates', 'Updates waiting: ' . implode(', ', array_map('strval', $u)), 'sites'); }
            $box = null;   // ponytail: a site's containers are chosen by hand; nothing guesses a stack
            $want = SshHost::containersOf((string)$s['ssh_container']);
            if ($s['acct_kind'] === 'ssh' && $want && !$old((string)$s['ssh_facts_at'])) {
                $have = []; foreach ((array)(json_decode((string)$s['ssh_facts'], true)['containers'] ?? []) as $x) { $have[(string)($x['name'] ?? '')] = $x; }
                $box = []; $down = []; $gone = [];
                foreach ($want as $n) { if (!isset($have[$n])) { $gone[] = $n; continue; } $box[] = ['name' => $n, 'state' => (string)($have[$n]['state'] ?? ''), 'status' => (string)($have[$n]['status'] ?? '')]; if (($have[$n]['state'] ?? '') !== 'running') { $down[] = $n . ' (' . ($have[$n]['status'] ?? '?') . ')'; } }
                if ($down) { $add($s, 'bad', 'container', 'Not running: ' . implode(', ', array_slice($down, 0, 4)) . (count($down) > 4 ? ' and ' . (count($down) - 4) . ' more' : ''), 'hosting'); }
                if ($gone) { $add($s, 'warn', 'container', 'Not on the server any more: ' . implode(', ', array_slice($gone, 0, 4)), 'hosting'); }
            }
            $wantSvc = SshHost::servicesOf((string)$s['ssh_service']); $sc = $scans[(int)$s['acct_id']]['services'] ?? [];
            if ($s['acct_kind'] === 'ssh' && $wantSvc && $sc && $now - (int)strtotime($sc[0]['at'] . ' UTC') <= 2 * 86400) { $run = array_map('strval', (array)$sc[0]['d']); $off = array_values(array_diff($wantSvc, $run)); if ($off) { $add($s, 'bad', 'service', 'Service not running: ' . implode(', ', array_slice($off, 0, 4)) . (count($off) > 4 ? ' and ' . (count($off) - 4) . ' more' : '') . ' (scan of ' . substr($sc[0]['at'], 0, 10) . ')', 'hosting'); } }
            $z = $C['zone']['d'] ?? null; $w = $C['workers']['d'] ?? null;
            $sites[$id] = ['host' => $s['host_account'], 'container' => $box, 'cf_plan' => is_array($z) ? ($z['plan'] ?? null) : null, 'on_cloudflare' => is_array($z),
                'dns_records' => isset($C['dns']['d']['total']) ? (int)$C['dns']['d']['total'] : null,
                'cron' => isset($F['account']['d']['cron']['jobs']) && ($F['account']['d']['cron']['offered'] ?? false) ? count($F['account']['d']['cron']['jobs']) : null,
                'mailboxes' => ($F['account']['d']['email']['offered'] ?? false) ? (int)($F['account']['d']['email']['total'] ?? 0) : null,
                'runs' => $w ? array_map(static fn ($x) => (string)$x['name'], (array)($w['scripts'] ?? [])) : [], 'databases' => $w ? array_map(static fn ($x) => (string)$x['name'], (array)($w['databases'] ?? [])) : [],
                'cert_days' => isset($F['ssl']) && !$old($F['ssl']['at']) ? ($F['ssl']['d']['days_left'] ?? null) : null, 'problems' => count($items) - $n0,
                'read' => ['host' => $F ? max(array_map(static fn ($x) => $x['at'], $F)) : null, 'cloudflare' => $C ? max(array_map(static fn ($x) => $x['at'], $C)) : null]];
        }
        foreach ($db->fetchAll('SELECT a.id, a.name, a.ssh_facts, a.ssh_facts_at, a.scan_at, (SELECT s.id FROM `' . $db->t('sites') . '` s WHERE s.hosting_account_id = a.id ORDER BY s.name LIMIT 1) AS site_id, (SELECT s.name FROM `' . $db->t('sites') . '` s WHERE s.hosting_account_id = a.id ORDER BY s.name LIMIT 1) AS site_name FROM `' . $db->t('hosting_accounts') . "` a WHERE a.kind = 'ssh' AND a.ssh_facts IS NOT NULL") as $a) {
            if ($a['site_id'] === null || $old((string)$a['ssh_facts_at'])) { continue; }
            $f = (array)json_decode((string)$a['ssh_facts'], true); $s = ['id' => $a['site_id'], 'name' => $a['site_name']]; $pre = 'Server ' . $a['name'] . ': ';
            $mine = $scans[(int)$a['id']] ?? []; $last = $mine ? max(array_map(static fn ($l) => $l[0]['at'], $mine)) : null;
            if (Config::get('ssh.daily_scan') && $a['scan_at'] !== null && ($last === null || $now - (int)strtotime($last . ' UTC') > 2 * 86400)) { $add($s, 'warn', 'scan', $pre . 'the daily scan has not saved ' . ($last === null ? 'yet' : 'since ' . substr($last, 0, 10)) . ' (does the server have the current sitewright-ro?)', 'hosting'); }
            $q = SshHost::quiet((int)$a['id']); $silenced[(int)$a['id']] = ['name' => (string)$a['name'], 'names' => $q];
            foreach (SshHost::scanAlerts($mine, $now, array_keys($svc[(int)$a['id']] ?? []), $q) as $t) { $add($s, 'warn', 'scan', $pre . $t, 'hosting', str_starts_with($t, 'Not active:') ? array_column(SshHost::inactiveUnits($mine, $q), 'key') : [], (int)$a['id']); }
            foreach ((array)($f['disks'] ?? []) as $d) { if ((int)($d['percent'] ?? 0) >= self::DISK_WARN) { $add($s, (int)$d['percent'] >= self::DISK_BAD ? 'bad' : 'warn', 'disk', $pre . $d['mount'] . ' is ' . (int)$d['percent'] . '% full', 'hosting'); } }
            $cs = (array)($f['containers'] ?? []); $stopped = array_filter($cs, static fn ($c) => ($c['state'] ?? '') !== 'running' && !isset($mapped[(int)$a['id']][(string)($c['name'] ?? '')]) && !in_array('container:' . ($c['name'] ?? ''), $q, true));
            if ($stopped) { $add($s, 'warn', 'containers', $pre . count($stopped) . ' of ' . count($cs) . ' containers not running, not tied to a site (' . implode(', ', array_slice(array_map(static fn ($c) => (string)$c['name'], $stopped), 0, 4)) . ')', 'hosting', array_values(array_map(static fn ($c) => 'container:' . $c['name'], $stopped)), (int)$a['id']); }
        }
        usort($items, static fn ($a, $b) => [self::RANK[$a['level']], $a['name']] <=> [self::RANK[$b['level']], $b['name']]);
        return ['items' => $items, 'sites' => $sites, 'silenced' => array_values(array_filter(array_map(static fn (int $id, array $v): array => ['account_id' => $id, 'name' => $v['name'], 'names' => $v['names']], array_keys($silenced), $silenced), static fn (array $v): bool => $v['names'] !== []))];
    }

    /** Host kinds that go to the alert channels (the others already have their own event). */
    private const ALERT_KINDS = ['disk', 'backup', 'certificate', 'container', 'containers', 'service', 'scan'];

    /** About once an hour: sends each open host problem to the alert channels if the owner turned on the "host_problem" event (off by default). The same problem is held back for a day (see AlertPolicy). */
    public static function alertDue(?int $now = null): int
    {
        if (!RateLimiter::hit('hostalerts', 1, 3600)['allowed']) { return 0; }
        $n = 0;
        foreach (self::all($now)['items'] as $i) {
            if (!in_array($i['kind'], self::ALERT_KINDS, true)) { continue; }
            Alerts::notify('host_problem', $i['name'] . ': ' . $i['text'], $i['level'] === 'bad' ? 'error' : 'warning', $i['kind'] . md5($i['site_id'] . preg_replace('/\d+/', '#', $i['text'])), (int)$i['site_id'], $now); $n++;
        }
        return $n;
    }
}
