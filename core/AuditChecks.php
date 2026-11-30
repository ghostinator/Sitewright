<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Per-page audit checks: pure functions over the analysis array (SeoAnalyzer::analyseHtml), the fetch response and the DOM; no network. */
final class AuditChecks
{
    /** Required properties per schema.org type; "a|b" means at least one of them. */
    public const SCHEMA_REQUIRED = [
        'Organization' => ['name'],
        'LocalBusiness' => ['name', 'address'],
        'Article' => ['headline', 'image', 'datePublished', 'author'],
        'BlogPosting' => ['headline', 'image', 'datePublished', 'author'],
        'NewsArticle' => ['headline', 'image', 'datePublished', 'author'],
        'Product' => ['name', 'offers|review|aggregateRating'],
        'BreadcrumbList' => ['itemListElement'],
        'FAQPage' => ['mainEntity'],
        'Event' => ['name', 'startDate', 'location'],
    ];

    /** @return list<array{0:string,1:string}> [code, detail] */
    public static function page(array $a, array $res, \DOMDocument $dom): array   // $dom: part of the contract; today every fact is already in $a
    {
        $out = [];
        $final = (string)($res['final_url'] ?? '');
        $host = self::host($final);

        $o = $a['headings']['order'] ?? [];
        for ($i = 1; $i < count($o); $i++) {
            if ($o[$i] > $o[$i - 1] + 1) { $out[] = ['heading_skip', 'H' . $o[$i - 1] . ' then H' . $o[$i]]; break; }
        }

        $missing = array_keys(array_filter($a['social'] ?? [], static fn ($v) => !$v));
        if ($missing !== []) { $out[] = ['social_tags_missing', 'Missing: ' . implode(', ', $missing)]; }

        $mixed = $a['mixed'] ?? [];
        if ($mixed !== [] && str_starts_with($final, 'https://')) { $out[] = ['mixed_content', count($mixed) . ' insecure resource(s), e.g. ' . implode(', ', array_slice($mixed, 0, 3))]; }

        $can = $a['links_canonical'] ?? [];
        if (count($can) > 1) { $out[] = ['canonical_multiple', count($can) . ' canonical tags']; }
        foreach ($can as $c) {
            $abs = $c === '' ? null : Url::resolve($final, $c);
            if ($abs !== null && self::host($abs) !== $host) { $out[] = ['canonical_offsite', 'Points to ' . $abs]; break; }
        }

        $imgs = $a['images']['images'] ?? [];
        $noDims = count(array_filter($imgs, static fn ($i) => empty($i['has_dims'])));
        if ($noDims > 0) { $out[] = ['image_no_dimensions', $noDims . ' of ' . count($imgs) . ' images have no width and height']; }
        $notLazy = count(array_filter(array_slice($imgs, 2), static fn ($i) => empty($i['lazy'])));
        if ($notLazy >= (int)Config::get('audit.lazy_min_images')) { $out[] = ['image_not_lazy', $notLazy . ' images below the first two are not lazy-loaded']; }

        $bytes = (int)($res['bytes'] ?? 0);
        if ($bytes > (int)Config::get('audit.html_max_kb') * 1024) { $out[] = ['page_heavy', (int)round($bytes / 1024) . ' KB of HTML']; }

        $errs = (int)($a['schema_errors'] ?? 0);
        if ($errs > 0) { $out[] = ['schema_invalid', $errs . ' structured-data block(s) are not valid JSON']; }
        $miss = self::schemaMissing($a['structured_data']['schemas'] ?? []);
        if ($miss !== []) { $out[] = ['schema_missing_fields', implode('; ', $miss)]; }

        $hl = $a['hreflang'] ?? [];
        if ($hl !== []) {
            $bad = array_values(array_filter(array_column($hl, 'lang'), static fn ($l) => !preg_match('/^(x-default|[a-z]{2,3}(-[a-z]{4})?(-([a-z]{2}|\d{3}))?)$/i', (string)$l)));
            if ($bad !== []) { $out[] = ['hreflang_bad_code', 'Invalid: ' . implode(', ', array_slice($bad, 0, 5))]; }
            $key = static fn (string $u): string => self::host($u) . '|' . rtrim((string)parse_url($u, PHP_URL_PATH), '/') . '|' . (string)parse_url($u, PHP_URL_QUERY);
            if (!in_array($key($final), array_map(static fn ($h) => $key((string)$h['href']), $hl), true)) { $out[] = ['hreflang_no_self', 'This page is not in its own hreflang set']; }
            if (!in_array('x-default', array_map('strtolower', array_column($hl, 'lang')), true)) { $out[] = ['hreflang_no_x_default', 'No x-default entry']; }
        }
        return $out;
    }

    /** @param list<array> $schemas @return list<string> "Type: missing, fields" */
    private static function schemaMissing(array $schemas): array
    {
        $nodes = [];
        foreach ($schemas as $s) {
            foreach (isset($s['@graph']) && is_array($s['@graph']) ? $s['@graph'] : [$s] as $n) { if (is_array($n)) { $nodes[] = $n; } }
        }
        $out = [];
        foreach ($nodes as $n) {
            foreach ((array)($n['@type'] ?? []) as $t) {
                $t = is_string($t) ? preg_replace('~^.*[/#]~', '', $t) : '';
                $miss = [];
                foreach (self::SCHEMA_REQUIRED[$t] ?? [] as $f) {
                    foreach (explode('|', $f) as $alt) { $v = $n[$alt] ?? null; if ($v !== null && $v !== '' && $v !== []) { continue 2; } }
                    $miss[] = str_replace('|', ' or ', $f);
                }
                if ($miss !== []) { $out[] = $t . ': ' . implode(', ', $miss); }
            }
        }
        return array_slice(array_values(array_unique($out)), 0, 5);
    }

    private static function host(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string)parse_url($url, PHP_URL_HOST))) ?? '';
    }
}
