<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Reads a site's XML sitemaps (robots.txt Sitemap: lines, then /sitemap.xml, /wp-sitemap.xml; an index is followed one level). */
final class SitemapReader
{
    private const MAX_FILE_BYTES = 2097152;
    private const MAX_CHILDREN = 50;

    /** @param list<string> $robotsSitemaps @return array{urls:list<string>, files:list<string>, error:?string, partial:bool} partial = some listed or child sitemap failed, timed out, was .gz or unparsable, or the url cap or deadline cut the read short */
    public static function read(SafeHttpClient $c, string $origin, array $robotsSitemaps, float $deadline, int $maxUrls): array
    {
        $urls = []; $files = []; $error = null; $partial = false;
        $groups = [array_values(array_unique($robotsSitemaps)), [$origin . '/sitemap.xml'], [$origin . '/wp-sitemap.xml']];
        foreach ($groups as $g => $group) {
            foreach ($group as $file) {
                self::file($c, $file, true, $g === 0, $deadline, $maxUrls, $urls, $files, $error, $partial);   // a guessed address (/sitemap.xml) that is absent is normal, a listed one that fails is not
            }
            if ($urls) { break; }
        }
        $urls = array_slice(array_keys($urls), 0, $maxUrls);
        return ['urls' => $urls, 'files' => $files, 'error' => $urls ? null : ($error ?? 'No sitemap found'), 'partial' => $partial || count($urls) >= $maxUrls];
    }

    private static function file(SafeHttpClient $c, string $url, bool $top, bool $listed, float $deadline, int $maxUrls, array &$urls, array &$files, ?string &$error, bool &$partial): void
    {
        if (count($urls) >= $maxUrls) { return; }
        if (microtime(true) > $deadline) { $partial = true; return; }
        $must = $listed || !$top;   // failures of a listed file or a child make the read incomplete
        try {
            $r = $c->get($url, ['max_bytes' => self::MAX_FILE_BYTES, 'timeout' => 10, 'deadline' => $deadline, 'accept' => 'application/xml,text/xml,*/*;q=0.5']);
        } catch (FetchException) {
            $partial = true; return;   // too large, timed out or unreachable: a sitemap may be there, so the read is incomplete, never "no sitemap"
        }
        if ($r['status'] !== 200) { $partial = $partial || $must || $r['status'] >= 500; return; }   // a guessed address that answers 404 is simply absent
        if ($r['bytes'] >= self::MAX_FILE_BYTES) { $partial = true; }
        if (str_starts_with($r['body'], "\x1f\x8b")) { $error ??= 'A compressed (.gz) sitemap was found but is not read'; $partial = true; return; }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($r['body'], \SimpleXMLElement::class, LIBXML_NONET);   // no LIBXML_NOENT: entities are never expanded
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) { $error ??= 'A sitemap could not be parsed as XML'; $partial = true; return; }
        $locs = [];   // direct entries only (urlset/url/loc), never image:loc
        foreach ($xml->xpath('/*/*/*[local-name()="loc"]') ?: [] as $loc) { $locs[] = trim((string)$loc); }
        $files[] = $url;
        if ($xml->getName() === 'sitemapindex') {
            if (!$top) { return; }
            if (count($locs) > self::MAX_CHILDREN) { $partial = true; }
            foreach (array_slice($locs, 0, self::MAX_CHILDREN) as $child) {
                self::file($c, $child, false, false, $deadline, $maxUrls, $urls, $files, $error, $partial);
            }
            return;
        }
        foreach ($locs as $loc) {
            if ($loc === '') { continue; }
            $urls[$loc] = true;
            if (count($urls) >= $maxUrls) { return; }
        }
    }
}
