<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * The web server's access logs from a host: cPanel keeps them as monthly .gz files in ~/logs (named after the site, "-ssl_log-" for https). Only a signed-in session can
 * download them (Spaceship accounts); a token account says so. A summary is kept in the facts; the raw lines (email addresses removed, newest 5 MB) go to HostingRaw.
 */
final class HostingLogs
{
    public const PLAIN_MAX = 26214400;
    private const GZ_MAX = 12582912;
    private const RE = '/^(\S+) \S+ \S+ \[([^\]]+)\] "([A-Z]+) (\S+) [^"]*" (\d{3}) (\d+|-) "([^"]*)" "([^"]*)"/';

    /** @return array<string,mixed> @throws JobFailedException */
    public static function read(CpanelClient $c, string $docroot, string $host, int $siteId, ?int $now = null): array
    {
        $bare = preg_replace('/^www\./', '', $host) ?? $host; $keys = [$host, $bare, 'www.' . $bare]; $home = '/' . implode('/', array_slice(explode('/', trim($docroot, '/')), 0, 2)) . '/logs';
        try {
            foreach ((array)($c->call('SSL', 'installed_hosts')['data'] ?? []) as $h) { if (array_intersect(array_map('strtolower', (array)($h['domains'] ?? [])), $keys) && !empty($h['servername'])) { $keys[] = strtolower((string)$h['servername']); } }
            $list = (array)($c->call('Fileman', 'list_files', ['dir' => $home, 'include_mime' => 0])['data'] ?? []);
        } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        $byMonth = [];
        foreach ($list as $f) {
            $n = (string)($f['file'] ?? ''); if (($f['type'] ?? '') === 'dir' || !preg_match('/^(.+?)-(?:(?:ssl_log)-)?([A-Z][a-z]{2})-(\d{4})\.gz$/', $n, $m) || !in_array(strtolower($m[1]), $keys, true)) { continue; }
            $byMonth[strtotime('1 ' . $m[2] . ' ' . $m[3] . ' UTC')][] = ['name' => $n, 'size' => (int)($f['size'] ?? 0)];
        }
        if (!$byMonth) { return ['found' => false, 'note' => 'No access log archives (' . $home . '/<site>-<month>.gz) were found for this site.']; }
        krsort($byMonth); $files = reset($byMonth); $text = ''; $skipped = 0; $cut = false;
        foreach ($files as $f) {
            if ($f['size'] > self::GZ_MAX) { $skipped++; continue; }
            try { $raw = $c->download($home . '/' . $f['name'], self::GZ_MAX + 1024); } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
            $plain = self::gunzip($raw, self::PLAIN_MAX - strlen($text), $trunc); $cut = $cut || $trunc; $text .= $plain;
        }
        $text = HostingRaw::redact($text); HostingRaw::store($siteId, 'logs', $text); [$e, $ex] = self::withoutOwn(self::parse($text));
        return ['found' => true, 'month' => gmdate('Y-m', (int)array_key_first($byMonth)), 'files' => count($files), 'skipped_big' => $skipped, 'cut' => $cut, 'bytes' => strlen($text), 'kept_bytes' => min(strlen($text), HostingRaw::MAX_BYTES)] + self::summary($e) + ['excluded' => $ex, 'to_404_log' => self::feed404($siteId, $e)];
    }

    /** Decompresses one or several joined gzip members, never producing more than $max bytes. */
    public static function gunzip(string $gz, int $max, ?bool &$truncated = null): string
    {
        $truncated = false; $out = ''; $pos = 0; $len = strlen($gz);
        while ($pos < $len && substr($gz, $pos, 2) === "\x1f\x8b") {
            $ctx = @inflate_init(ZLIB_ENCODING_GZIP); if ($ctx === false) { break; }
            $start = $pos;
            while ($pos < $len) {
                $chunk = substr($gz, $pos, 65536); $pos += strlen($chunk);
                $r = @inflate_add($ctx, $chunk); if ($r === false) { return $out; }
                $out .= $r; if (strlen($out) >= $max) { $truncated = true; return substr($out, 0, $max); }
                if (inflate_get_status($ctx) === ZLIB_STREAM_END) { $pos = $start + inflate_get_read_len($ctx); break; }
            }
        }
        return $out;
    }

    /** @return list<array{time:?string,ip:string,method:string,path:string,status:int,bytes:int,ref:string,ua:string,bot:?string}> oldest first as written */
    public static function parse(string $text): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $ln) {
            if (!preg_match(self::RE, $ln, $m)) { continue; }
            $d = \DateTime::createFromFormat('d/M/Y:H:i:s O', $m[2]);
            $out[] = ['time' => $d ? $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null, 'ip' => $m[1], 'method' => $m[3], 'path' => mb_substr($m[4], 0, 300), 'status' => (int)$m[5], 'bytes' => $m[6] === '-' ? 0 : (int)$m[6], 'ref' => mb_substr($m[7], 0, 200), 'ua' => mb_substr($m[8], 0, 200), 'bot' => self::bot($m[8])];
        }
        return $out;
    }

    public static function bot(string $ua): ?string
    {
        foreach (RobotsManager::AI_AGENTS as $a) { if (stripos($ua, $a) !== false) { return $a; } }
        return preg_match('/(Googlebot|bingbot|Baiduspider|YandexBot|DuckDuckBot|Slurp|AhrefsBot|SemrushBot|MJ12bot|facebookexternalhit|[A-Za-z]*bot|crawler|spider)/i', $ua, $m) ? $m[1] : null;
    }

    /** Drops the requests that came from the addresses in Settings (Sitewright's own). @param list<array<string,mixed>> $e @param ?list<string> $own @return array{0:list<array<string,mixed>>,1:int} rows kept, how many left out */
    public static function withoutOwn(array $e, ?array $own = null): array
    {
        $own ??= array_values(array_filter(array_map('strval', (array)Config::get('traffic.exclude_ips'))));
        if (!$own) { return [$e, 0]; }
        $keep = []; $bin = [];
        foreach ($e as $r) {
            $ip = (string)$r['ip']; $b = $bin[$ip] ??= (@inet_pton($ip) ?: '');
            if ($b !== '') { foreach ($own as $c) { if (SafeHttpClient::inCidr($b, $c)) { continue 2; } } }
            $keep[] = $r;
        }
        return [$keep, count($e) - count($keep)];
    }

    /**
     * Puts the real missing pages (not scanner probes, not the ignored patterns) into the 404 log page, so sites without a plugin show up there too.
     * Only the path and a count go in (no address, referrer or agent). The count is the month's total for that page; a later read never lowers it.
     * @param list<array<string,mixed>> $e @return int rows written
     */
    public static function feed404(int $siteId, array $e, int $max = 200): int
    {
        if ($siteId <= 0) { return 0; }
        $n = []; $last = [];
        foreach ($e as $r) {
            if ($r['status'] !== 404) { continue; } $p = (string)strtok($r['path'], '?');
            if ($p === '' || $p[0] !== '/' || strlen($p) > 1000 || self::probe($p) !== null || \Sitewright\Modules\Monitor\MonitorController::ignored($p)) { continue; }
            $n[$p] = ($n[$p] ?? 0) + 1; if ($r['time'] !== null && $r['time'] > ($last[$p] ?? '')) { $last[$p] = $r['time']; }
        }
        arsort($n); $db = Database::getInstance(); $t = $db->t('404_monitor'); $w = 0;
        foreach (array_slice($n, 0, $max, true) as $p => $c) {
            $db->query("INSERT INTO `$t` (project_id, uri, hits, last_accessed) VALUES (:p, :u, :h, :l) ON DUPLICATE KEY UPDATE hits = GREATEST(hits, VALUES(hits)), last_accessed = GREATEST(last_accessed, VALUES(last_accessed))",
                ['p' => $siteId, 'u' => $p, 'h' => $c, 'l' => gmdate('Y-m-d H:i:s', strtotime(($last[$p] ?? '') ?: 'now') ?: time())]);
            $w++;
        }
        return $w;
    }

    /** What a scanner looks for, by kind (a path matching one is a probe, not a missing page). */
    private const PROBES = ['Secrets and settings files' => '#(^|/)\.(env|git|svn|aws|ssh|htpasswd|docker|npmrc)|wp-config|config\.(json|ya?ml|php\.bak)|credentials|id_rsa|secrets?\.#i',
        'Backups and database dumps' => '#\.(sql|bak|old|orig|zip|tar|tgz|gz|7z|rar)$|(^|/)(backup|dump|db)[^/]*\.#i',
        'Admin and login panels' => '#phpmyadmin|^/(wp-login\\.php|wp-admin/(?!admin-ajax)|xmlrpc\\.php|administrator|admin|manager|console|adminer|cpanel|webmail)(/|$|\\.)#i',
        'Frameworks and cloud endpoints' => '#actuator|vendor/phpunit|eval-stdin|cgi-bin|(^|/)(server-status|\.well-known/security\.txt\.bak|solr|jenkins|boaform|HNAP1|owa|ecp)\b|/api/(v\d/)?(env|config|debug)#i',
        'Web shells and exploits' => '#(^|/)(shell|c99|r57|wso|cmd|alfa|b374k|up|uploader|wp-content/uploads/[^/]+)\.php$|\.(asp|aspx|jsp|cgi)$#i'];

    /** @return ?string the kind of scan this path belongs to */
    public static function probe(string $path): ?string { foreach (self::PROBES as $k => $re) { if (preg_match($re, $path) === 1) { return $k; } } return null; }

    /** @param list<array<string,mixed>> $e @return array<string,mixed> no addresses, no query strings */
    public static function summary(array $e): array
    {
        $days = []; $cls = ['2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0]; $paths = []; $nf = []; $pr = []; $prHit = []; $bots = []; $ai = 0; $times = [];
        $ais = array_map('strtolower', RobotsManager::AI_AGENTS);
        foreach ($e as $r) {
            $p = (string)strtok($r['path'], '?'); $k = intdiv($r['status'], 100) . 'xx'; if (isset($cls[$k])) { $cls[$k]++; }
            if ($r['time'] !== null) { $d = substr($r['time'], 0, 10); $days[$d] = ($days[$d] ?? 0) + 1; $times[] = $r['time']; }
            $paths[$p] = ($paths[$p] ?? 0) + 1; $pk = self::probe($p);
            if ($pk !== null) { $pr[$pk]['count'] = ($pr[$pk]['count'] ?? 0) + 1; $pr[$pk]['paths'][$p] = true; if ($r['status'] >= 200 && $r['status'] < 300 && $pk !== 'Admin and login panels') { $prHit[$p] = ($prHit[$p] ?? 0) + 1; } }
            elseif ($r['status'] === 404) { $nf[$p] = ($nf[$p] ?? 0) + 1; }
            if ($r['bot'] !== null) { $bots[$r['bot']] = ($bots[$r['bot']] ?? 0) + 1; if (in_array(strtolower($r['bot']), $ais, true)) { $ai++; } }
        }
        arsort($paths); arsort($nf); arsort($prHit); arsort($bots); ksort($days);
        $top = static fn (array $a, int $n): array => array_map(static fn ($k, $v) => ['path' => (string)$k, 'count' => $v], array_slice(array_keys($a), 0, $n), array_slice($a, 0, $n));
        return ['requests' => count($e), 'first' => $times ? min($times) : null, 'last' => $times ? max($times) : null, 'days' => array_slice($days, -31, null, true), 'status' => $cls,
            'top_paths' => $top($paths, 20), 'top_404' => $top($nf, 20),
            'probes' => array_map(static fn ($k, $v) => ['kind' => (string)$k, 'count' => $v['count'], 'examples' => array_slice(array_keys($v['paths']), 0, 3)], array_keys($pr), $pr), 'probe_answered' => $top($prHit, 10), 'bots' => array_map(static fn ($k, $v) => ['name' => (string)$k, 'count' => $v], array_slice(array_keys($bots), 0, 10), array_slice($bots, 0, 10)), 'ai_hits' => $ai];
    }

    /** Entries for the readable view, newest first. @return array{total:int,rows:list<array<string,mixed>>} */
    public static function view(string $text, string $status = '', string $q = '', bool $botsOnly = false, int $limit = 100, int $offset = 0): array
    {
        $rows = array_reverse(self::withoutOwn(self::parse($text))[0]); $q = mb_strtolower($q);
        if ($status !== '') { $rows = array_values(array_filter($rows, static fn ($r) => strlen($status) === 1 ? intdiv($r['status'], 100) === (int)$status : $r['status'] === (int)$status)); }
        if ($botsOnly) { $rows = array_values(array_filter($rows, static fn ($r) => $r['bot'] !== null)); }
        if ($q !== '') { $rows = array_values(array_filter($rows, static fn ($r) => str_contains(mb_strtolower($r['path'] . ' ' . $r['ua'] . ' ' . $r['ip'] . ' ' . $r['ref']), $q))); }
        return ['total' => count($rows), 'rows' => array_slice($rows, max(0, $offset), max(1, min(200, $limit)))];
    }
}
