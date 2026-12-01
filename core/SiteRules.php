<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Per-site page rules. A rule is a path with the query, starting with "/", where * stands for anything (for example the language variants of a Piwigo page; a rule with no ? also matches the path alone).
 * "Leave out of audits" pages are not crawled or reported; "do not index" pages are also told to search engines (by the Sitewright plugin where the site has one) and are left out of audits too.
 */
final class SiteRules
{
    public const ITEM = '#^[/*][^\s]{0,299}$#D';
    public const MAX = 100;

    /** @return array{0:list<string>,1:list<string>} the accepted rules (no duplicates), and the lines that were not */
    public static function parse(string $text): array
    {
        $ok = []; $bad = [];
        foreach (preg_split('/[\r\n]+/', $text) ?: [] as $line) {
            $line = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $line) ?? '');
            if ($line === '') { continue; }
            if (preg_match(self::ITEM, $line) !== 1 || count($ok) >= self::MAX) { $bad[] = mb_substr($line, 0, 80); continue; }
            if (!in_array($line, $ok, true)) { $ok[] = $line; }
        }
        return [$ok, $bad];
    }

    /** @return array{audit:string,noindex:string} */
    public static function get(int $siteId): array
    {
        $db = Database::getInstance();
        $r = $db->fetchOne('SELECT audit_exclude, noindex_rules FROM `' . $db->t('sites') . '` WHERE id = :i', ['i' => $siteId]) ?? [];
        return ['audit' => (string)($r['audit_exclude'] ?? ''), 'noindex' => (string)($r['noindex_rules'] ?? '')];
    }

    /** @return array{audit:int,noindex:int,rejected:list<string>} */
    public static function save(int $siteId, string $audit, string $noindex): array
    {
        [$a, $ba] = self::parse($audit); [$n, $bn] = self::parse($noindex); $db = Database::getInstance();
        $before = self::get($siteId);
        $db->query('UPDATE `' . $db->t('sites') . '` SET audit_exclude = :a, noindex_rules = :n WHERE id = :i', ['a' => $a ? implode("\n", $a) : null, 'n' => $n ? implode("\n", $n) : null, 'i' => $siteId]);
        if (trim($before['noindex']) !== implode("\n", $n)) { PiwigoPlugin::markDirty(); }   // a paired gallery is asked to take the new list at the next scheduler pass
        return ['audit' => count($a), 'noindex' => count($n), 'rejected' => array_merge($ba, $bn)];
    }

    /** @return list<string> the rules the plugin is told to enforce */
    public static function noindexFor(int $siteId): array { return self::parse(self::get($siteId)['noindex'])[0]; }

    /** @return list<string> everything an audit leaves out for this site: the global list, the site's own and its do-not-index pages */
    public static function excludedFor(int $siteId): array
    {
        $g = array_values(array_filter((array)Config::get('crawl.exclude_patterns'), static fn ($p): bool => is_string($p) && $p !== ''));
        $r = self::get($siteId);
        return array_values(array_unique(array_merge($g, self::parse($r['audit'])[0], self::parse($r['noindex'])[0])));
    }

    /** True when the address (a URL or a path with a query) matches any rule. */
    public static function matches(string $url, array $rules): bool
    {
        $p = (string)parse_url($url, PHP_URL_PATH); $q = parse_url($url, PHP_URL_QUERY); $pq = $p . ($q !== null && $q !== false ? '?' . $q : '');
        foreach ($rules as $rule) {
            if (!is_string($rule) || $rule === '') { continue; }
            $re = '#^' . str_replace('\*', '.*', preg_quote($rule, '#')) . '$#D';
            if (preg_match($re, $pq) === 1 || (!str_contains($rule, '?') && preg_match($re, $p) === 1)) { return true; }
        }
        return false;
    }
}
