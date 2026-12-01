<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** Pages Sitewright asks the gallery to mark "do not index" (a header the search engines honour). Rules are a path with its query where * stands for anything. Plain PHP, no Piwigo calls. */
final class Noindex
{
    public const MAX = 100;

    /** @return list<string> */
    public static function clean(mixed $rules): array
    {
        if (!is_array($rules)) { return []; }
        $out = [];
        foreach ($rules as $r) {
            if (count($out) >= self::MAX) { break; }
            $r = is_string($r) ? trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $r) ?? '') : '';
            if (preg_match('#^[/*][^\s]{0,299}$#D', $r) !== 1 || in_array($r, $out, true)) { continue; }
            $out[] = $r;
        }
        return $out;
    }

    /** True when the request address (path and query) matches a rule; a rule with no ? also matches the path alone. */
    public static function matches(string $uri, array $rules): bool
    {
        $p = (string)parse_url($uri, PHP_URL_PATH); $q = parse_url($uri, PHP_URL_QUERY); $pq = $p . ($q !== null && $q !== false ? '?' . $q : '');
        foreach ($rules as $rule) {
            if (!is_string($rule) || $rule === '') { continue; }
            $re = '#^' . str_replace('\*', '.*', preg_quote($rule, '#')) . '$#D';
            if (preg_match($re, $pq) === 1 || (!str_contains($rule, '?') && preg_match($re, $p) === 1)) { return true; }
        }
        return false;
    }
}
