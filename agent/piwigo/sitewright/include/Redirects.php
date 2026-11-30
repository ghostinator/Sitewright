<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** Redirect rules Sitewright pushes, and the key a request is looked up by. Plain PHP, no Piwigo calls. */
final class Redirects
{
    public const MAX = 1000;
    public const TYPES = [301, 308, 410];

    /** The same key the 404 log files a miss under (NotFoundLog::clean), so a rule made from a logged 404 matches that very request. */
    public static function key(string $uri): string { return sha1(NotFoundLog::clean($uri)); }

    /**
     * What may be kept of a pushed list: a source that starts with one "/" (the page in the query is fine, that is Piwigo's form), type 301/308/410,
     * a target on this gallery's own host (root-relative, or absolute on $host) and not the page itself. Anything else is dropped, never an error.
     * @return list<array{source:string,target:string,type:int}>
     */
    public static function clean(mixed $rules, string $host): array
    {
        if (!is_array($rules)) { return []; }
        $host = self::bare($host); $out = []; $seen = [];
        foreach ($rules as $r) {
            if (count($out) >= self::MAX) { break; }
            if (!is_array($r) || !is_string($r['source'] ?? null) || !is_string($r['target'] ?? '')) { continue; }
            $src = NotFoundLog::clean(trim($r['source'])); $dst = trim((string)($r['target'] ?? '')); $type = (int)($r['type'] ?? 0);
            if ($src === '' || $src[0] !== '/' || str_starts_with($src, '//') || str_contains($src, '#') || preg_match('/[\s\\\\]/', $src) || !in_array($type, self::TYPES, true)) { continue; }
            if ($type === 410) { $dst = ''; }
            else {
                if ($dst === '' || strlen($dst) > 1000 || preg_match('/[\x00-\x20\x7F\\\\]/', $dst) || str_contains($dst, '#')) { continue; }
                $own = $dst[0] === '/' && !str_starts_with($dst, '//');
                if (!$own) {
                    if (preg_match('#^https?://([^/?\#]+)#i', $dst, $m) !== 1 || self::bare($m[1]) !== $host) { continue; }   // never another site
                }
                if ($dst === $src) { continue; }
            }
            $k = sha1($src); if (isset($seen[$k])) { continue; }
            $seen[$k] = true; $out[] = ['source' => $src, 'target' => $dst, 'type' => $type];
        }
        return $out;
    }

    private static function bare(string $h): string { return preg_replace('/^www\./', '', strtolower(preg_replace('/:\d+$/', '', trim($h)) ?? '')) ?? ''; }
}
