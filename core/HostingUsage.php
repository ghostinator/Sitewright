<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Disk and bandwidth from a cPanel-family host, read-only. Account totals come from Quota::get_quota_info; bandwidth by domain, month and service
 * from Stats::get_bandwidth (on Spaceship the domain is an internal name, mapped to the real one through SSL::installed_hosts); disk by folder has no
 * host call, so folders() walks the site's own folder with Fileman::list_files under a call and time budget and says so when it was cut short.
 */
final class HostingUsage
{
    public static int $maxCalls = 300;
    public static int $maxSeconds = 40;
    private const TOP = 15;

    /** @return array<string,mixed> */
    public static function usage(CpanelClient $c, int $accountId, ?int $now = null): array
    {
        try {
            $q = (array)($c->call('Quota', 'get_quota_info')['data'] ?? []); $rows = (array)($c->call('Stats', 'get_bandwidth')['data'] ?? []);
        } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        $used = (float)($q['megabytes_used'] ?? 0) * 1048576; $limit = (float)($q['megabyte_limit'] ?? 0) * 1048576;
        $disk = ['used' => (int)$used, 'limit' => $limit > 0 ? (int)$limit : null, 'percent' => $limit > 0 ? (int)round($used / $limit * 100) : null,
            'files' => isset($q['inodes_used']) ? (int)$q['inodes_used'] : null, 'files_limit' => !empty($q['inode_limit']) ? (int)$q['inode_limit'] : null];
        $alias = []; try { foreach ((array)($c->call('SSL', 'installed_hosts')['data'] ?? []) as $h) { $sn = strtolower((string)($h['servername'] ?? '')); $d = preg_match('/^[0-9a-f]{32}\./', $sn) ? array_values(array_filter(array_map('strval', (array)($h['domains'] ?? [])), static fn ($x) => $x !== '' && strtolower($x) !== $sn)) : []; if ($d && !empty($h['servername'])) { $alias[strtolower((string)$h['servername'])] = strtolower($d[0]); } } } catch (CpanelException) { /* names stay as the host gives them */ }
        $db = Database::getInstance(); $sites = [];
        foreach ($db->fetchAll('SELECT id, name, base_url FROM `' . $db->t('sites') . '` WHERE hosting_account_id = :a', ['a' => $accountId]) as $s) { $sites[preg_replace('/^www\./', '', strtolower((string)parse_url((string)$s['base_url'], PHP_URL_HOST))) ?? ''] = $s; }
        $month = $rows ? (int)max(array_map(static fn ($r) => (int)($r['month_start'] ?? 0), $rows)) : 0; $by = []; $all = 0;
        foreach ($rows as $r) {
            if ((int)($r['month_start'] ?? 0) !== $month) { continue; }
            $raw = strtolower((string)($r['domain'] ?? '')); $name = $alias[$raw] ?? $raw; $b = (int)($r['bytes'] ?? 0); $p = (string)($r['protocol'] ?? '');
            $k = in_array($p, ['http', 'https'], true) ? 'web' : (in_array($p, ['smtp', 'imap', 'pop3'], true) ? 'mail' : 'other');
            $by[$name] ??= ['domain' => $name, 'web' => 0, 'mail' => 0, 'other' => 0, 'total' => 0]; $by[$name][$k] += $b; $by[$name]['total'] += $b; $all += $b;
        }
        uasort($by, static fn ($a, $b) => $b['total'] <=> $a['total']); $out = [];
        foreach (array_slice(array_values($by), 0, self::TOP) as $r) {
            $s = $sites[preg_replace('/^www\./', '', $r['domain'])] ?? null; $r['site_id'] = $s ? (int)$s['id'] : null; $r['site'] = $s ? (string)$s['name'] : null;
            $r['share'] = $all > 0 ? (int)round($r['total'] / $all * 100) : 0; $out[] = $r;
        }
        $flags = [];
        if ($disk['percent'] !== null && $disk['percent'] >= 85) { $flags[] = 'The account is ' . $disk['percent'] . '% full.'; }
        if (count($by) > 1) { foreach ($out as $r) { if ($r['share'] >= 34) { $flags[] = ($r['site'] ?? $r['domain']) . ' makes up ' . $r['share'] . '% of all the bandwidth used on this account so far this month (a share of the total, not of a limit).'; } } }
        return ['disk' => $disk, 'bandwidth' => ['month' => $month ? gmdate('Y-m', $month) : null, 'total' => $all, 'rows' => $out], 'flags' => $flags];
    }

    /** Sizes of the folders inside one site folder, by walking it. @return array<string,mixed> */
    public static function folders(CpanelClient $c, string $root, ?int $site = null): array
    {
        $root = rtrim($root, '/'); $start = microtime(true); $calls = 0; $queue = [$root]; $sizes = ['' => 0]; $files = 0; $partial = false;
        while ($queue) {
            if ($calls >= self::$maxCalls || microtime(true) - $start > self::$maxSeconds) { $partial = true; break; }
            $dir = array_shift($queue); $calls++;
            try { $list = (array)($c->call('Fileman', 'list_files', ['dir' => $dir, 'include_mime' => 0])['data'] ?? []); } catch (CpanelException) { $partial = true; continue; }
            $rel = ltrim(substr($dir, strlen($root)), '/'); $top = $rel === '' ? '' : explode('/', $rel)[0];
            foreach ($list as $f) {
                $type = (string)($f['type'] ?? ''); $name = (string)($f['file'] ?? '');
                if ($name === '' || $name === '.' || $name === '..' || $type === 'link') { continue; }
                if ($type === 'dir') { $queue[] = $dir . '/' . $name; $sizes[$rel === '' ? $name : $top] ??= 0; continue; }
                $sizes[$top] = ($sizes[$top] ?? 0) + (int)($f['size'] ?? 0); $files++;
            }
        }
        $rows = []; foreach ($sizes as $k => $b) { $rows[] = ['folder' => $k === '' ? '(files directly in the site folder)' : $k, 'bytes' => $b]; }
        usort($rows, static fn ($a, $b) => $b['bytes'] <=> $a['bytes']);
        return ['rows' => array_slice($rows, 0, self::TOP), 'total' => array_sum($sizes), 'files_counted' => $files, 'calls' => $calls, 'partial' => $partial || $queue !== [], 'not_walked' => count($queue), 'site_id' => $site];
    }
}
