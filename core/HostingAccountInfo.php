<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Backups, scheduled jobs and mailboxes of a cPanel-family account, read only. Each part says "not offered by this host" when the host lacks it.
 * Privacy: cron commands keep the first word only (arguments can hold secrets); mailboxes are counted per domain, addresses are never kept.
 */
final class HostingAccountInfo
{
    /** @return array<string,mixed> */
    public static function read(CpanelClient $c, string $docroot, ?int $now = null): array
    {
        $now ??= time(); $home = self::home($docroot);
        return ['backups' => self::backups($c, $home, $now), 'cron' => self::cron($c), 'email' => self::email($c)];
    }

    private static function home(string $docroot): string { $p = array_values(array_filter(explode('/', $docroot), static fn ($x) => $x !== '')); return '/' . implode('/', array_slice($p, 0, 2)); }

    /** cPanel's own backup list, plus folders in the home named like backups (Softaculous and WordPress plugins keep theirs there): files, size, newest age. @return array<string,mixed> */
    public static function backups(CpanelClient $c, string $home, int $now): array
    {
        $out = ['full' => null, 'folders' => []];
        try { $out['full'] = count((array)($c->call('Backup', 'list_backups')['data'] ?? [])); } catch (CpanelException) { $out['full'] = null; }
        try { $top = (array)($c->call('Fileman', 'list_files', ['dir' => $home, 'include_mime' => 0])['data'] ?? []); } catch (CpanelException) { return $out + ['note' => 'The home folder could not be listed.']; }
        foreach ($top as $f) {
            if (($f['type'] ?? '') !== 'dir' || preg_match('/backup/i', (string)$f['file']) !== 1) { continue; }
            try { $in = (array)($c->call('Fileman', 'list_files', ['dir' => $home . '/' . $f['file'], 'include_mime' => 0])['data'] ?? []); } catch (CpanelException) { continue; }
            $files = array_values(array_filter($in, static fn ($x) => ($x['type'] ?? '') === 'file')); $new = $files ? max(array_map(static fn ($x) => (int)($x['mtime'] ?? 0), $files)) : 0;
            $out['folders'][] = ['name' => (string)$f['file'], 'files' => count($files), 'bytes' => array_sum(array_map(static fn ($x) => (int)($x['size'] ?? 0), $files)), 'newest_days' => $new > 0 ? max(0, intdiv($now - $new, 86400)) : null];
        }
        return $out;
    }

    /** Scheduled jobs through API 2 (UAPI has no Cron module on these hosts). @return array{offered:bool,jobs:list<array<string,mixed>>} */
    public static function cron(CpanelClient $c): array
    {
        try { $rows = (array)($c->api2('Cron', 'listcron')['data'] ?? []); } catch (CpanelException) { return ['offered' => false, 'jobs' => []]; }
        $jobs = [];
        foreach ($rows as $r) {
            if (!isset($r['command'])) { continue; }
            $first = preg_split('/\s+/', trim((string)$r['command']))[0] ?? ''; $jobs[] = ['when' => trim(implode(' ', array_map(static fn ($k) => (string)($r[$k] ?? '*'), ['minute', 'hour', 'day', 'month', 'weekday']))), 'runs' => mb_substr($first, 0, 120)];
        }
        return ['offered' => true, 'jobs' => $jobs];
    }

    /** Mailbox counts per domain; addresses are dropped. @return array{offered:bool,total:int,domains:array<string,int>} */
    public static function email(CpanelClient $c): array
    {
        try { $rows = (array)($c->call('Email', 'list_pops')['data'] ?? []); } catch (CpanelException) { return ['offered' => false, 'total' => 0, 'domains' => []]; }
        $d = [];
        foreach ($rows as $r) { $em = (string)($r['email'] ?? ''); $dom = str_contains($em, '@') ? strtolower(substr($em, (int)strrpos($em, '@') + 1)) : 'unknown'; $d[$dom] = ($d[$dom] ?? 0) + 1; }
        ksort($d);
        return ['offered' => true, 'total' => array_sum($d), 'domains' => $d];
    }
}
