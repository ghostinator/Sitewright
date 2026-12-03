<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * The PHP error log (error_log in the site's folder) from a cPanel-family host: a summary of what repeats, and the entries parsed for a readable view.
 * The raw text is kept by HostingRaw (admin only, email addresses removed); the summary keeps no raw lines beyond the grouped message text.
 */
final class HostingErrors
{
    private const TOP = 10;
    /** the most the host is asked to send (the whole file comes in one answer); the raw copy keeps the newest HostingRaw::MAX_BYTES of it */
    private const READ_MAX = 26214400;

    /** Reads the log, keeps a raw copy and returns the summary. @return array<string,mixed> @throws JobFailedException */
    public static function read(CpanelClient $c, string $docroot, int $siteId, ?int $now = null): array
    {
        $size = null;
        try {
            foreach ((array)($c->call('Fileman', 'list_files', ['dir' => $docroot, 'include_mime' => 0])['data'] ?? []) as $f) { if (($f['file'] ?? '') === 'error_log' && ($f['type'] ?? '') !== 'dir') { $size = (int)($f['size'] ?? 0); } }
            if ($size === null) { return ['found' => false, 'note' => 'There is no PHP error log (error_log) in this site\'s folder. That usually means no PHP errors were recorded.']; }
            if ($size > self::READ_MAX) { return ['found' => true, 'too_big' => true, 'bytes' => $size, 'note' => 'The error log is ' . round($size / 1048576, 1) . ' MB, over the 25 MB Sitewright reads. Empty or rotate it on the host.']; }
            // get_file_content refuses over 1 MB; API 2 viewfile sends bigger files (the answer is JSON text, so allow for its escaping)
            $text = $size <= 1000000 ? (string)($c->call('Fileman', 'get_file_content', ['dir' => $docroot, 'file' => 'error_log'])['data']['content'] ?? '')
                : (string)($c->api2('Fileman', 'viewfile', ['dir' => $docroot, 'file' => 'error_log'], (int)($size * 1.6) + 65536)['data'][0]['contents'] ?? '');
        } catch (CpanelException $e) { throw new JobFailedException($e->getMessage(), 502); }
        $text = HostingRaw::redact($text); HostingRaw::store($siteId, 'errors', $text);
        return ['found' => true, 'bytes' => strlen($text), 'kept_bytes' => min(strlen($text), HostingRaw::MAX_BYTES)] + self::summary(self::parse($text), $docroot);
    }

    /** @return list<array{time:?string,at:string,level:string,file:?string,line:?int,message:string,detail:string}> oldest first */
    public static function parse(string $text): array
    {
        $out = []; $cur = null;
        foreach (preg_split('/\r?\n/', $text) ?: [] as $ln) {
            if (preg_match('/^\[(\d{1,2}-\w{3}-\d{4} \d{2}:\d{2}:\d{2}[^\]]*)\] (.*)$/', $ln, $m)) {
                if ($cur) { $out[] = $cur; }
                $level = 'Other'; $msg = $m[2];
                if (preg_match('/^PHP ([A-Za-z ]+?):\s+(.*)$/', $msg, $p)) { $level = ucfirst(strtolower(trim($p[1]))); $msg = $p[2]; }
                $file = null; $line = null;
                if (preg_match('/^(.*?) in (\/\S+?)(?: on line |:)(\d+)\s*$/', $msg, $f)) { $msg = $f[1]; $file = $f[2]; $line = (int)$f[3]; }
                $t = strtotime($m[1]); $cur = ['time' => $t ? gmdate('Y-m-d H:i:s', $t) : null, 'at' => $m[1], 'level' => $level, 'file' => $file, 'line' => $line, 'message' => mb_substr(trim($msg), 0, 500), 'detail' => ''];
            } elseif ($cur !== null && trim($ln) !== '' && strlen($cur['detail']) < 2000) { $cur['detail'] .= ($cur['detail'] === '' ? '' : "\n") . $ln; }
        }
        if ($cur) { $out[] = $cur; }
        return $out;
    }

    /** @param list<array<string,mixed>> $entries @return array<string,mixed> */
    public static function summary(array $entries, string $docroot): array
    {
        $levels = []; $groups = []; $root = rtrim($docroot, '/') . '/';
        foreach ($entries as $e) {
            $levels[$e['level']] = ($levels[$e['level']] ?? 0) + 1;
            $rel = $e['file'] === null ? null : (str_starts_with($e['file'], $root) ? substr($e['file'], strlen($root)) : $e['file']);
            $k = $e['level'] . '|' . $e['message'] . '|' . $rel . ':' . $e['line'];
            $groups[$k] ??= ['level' => $e['level'], 'message' => mb_substr($e['message'], 0, 200), 'file' => $rel, 'line' => $e['line'], 'count' => 0, 'last' => null];
            $groups[$k]['count']++; if ($e['time'] !== null && ($groups[$k]['last'] === null || $e['time'] > $groups[$k]['last'])) { $groups[$k]['last'] = $e['time']; }
        }
        uasort($groups, static fn ($a, $b) => $b['count'] <=> $a['count']); arsort($levels);
        $times = array_values(array_filter(array_column($entries, 'time')));
        return ['entries' => count($entries), 'levels' => $levels, 'first' => $times ? min($times) : null, 'last' => $times ? max($times) : null, 'top' => array_slice(array_values($groups), 0, self::TOP)];
    }

    /** Entries for the readable view, newest first, filtered by level and text. @return array{total:int,rows:list<array<string,mixed>>} */
    public static function view(string $text, string $level = '', string $q = '', int $limit = 100, int $offset = 0): array
    {
        $rows = array_reverse(self::parse($text)); $q = mb_strtolower($q);
        if ($level !== '') { $rows = array_values(array_filter($rows, static fn ($r) => strcasecmp($r['level'], $level) === 0)); }
        if ($q !== '') { $rows = array_values(array_filter($rows, static fn ($r) => str_contains(mb_strtolower($r['message'] . ' ' . ($r['file'] ?? '') . ' ' . $r['detail']), $q))); }
        return ['total' => count($rows), 'rows' => array_slice($rows, max(0, $offset), max(1, min(200, $limit)))];
    }
}
