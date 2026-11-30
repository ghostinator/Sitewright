<?php
declare(strict_types=1);

namespace Sitewright\Core;

/** Reads a site's XML sitemaps (robots.txt Sitemap: lines, then /sitemap.xml, /wp-sitemap.xml; an index is followed one level). */
final class SitemapReader
{
    private const MAX_FILE_BYTES = 2097152;
    private const MAX_CHILDREN = 50;

    /** @param list<string> $robotsSitemaps @return array{urls:list<string>, files:list<string>, error:?string} */
    public static function read(SafeHttpClient $c, string $origin, array $robotsSitemaps, float $deadline, int $maxUrls): array
    {
        $urls = []; $files = []; $error = null;
        $groups = [array_values(array_unique($robotsSitemaps)), [$origin . '/sitemap.xml'], [$origin . '/wp-sitemap.xml']];
        foreach ($groups as $group) {
            foreach ($group as $file) {
                self::file($c, $file, true, $deadline, $maxUrls, $urls, $files, $error);
            }
            if ($urls) { break; }
        }
        $urls = array_slice(array_keys($urls), 0, $maxUrls);
        return ['urls' => $urls, 'files' => $files, 'error' => $urls ? null : ($error ?? 'No sitemap found')];
    }

    private static function file(SafeHttpClient $c, string $url, bool $top, float $deadline, int $maxUrls, array &$urls, array &$files, ?string &$error): void
    {
        if (count($urls) >= $maxUrls || microtime(true) > $deadline) { return; }
        try {
            $r = $c->get($url, ['max_bytes' => self::MAX_FILE_BYTES, 'timeout' => 10, 'deadline' => $deadline, 'accept' => 'application/xml,text/xml,*/*;q=0.5']);
        } catch (FetchException) {
            return;
        }
        if ($r['status'] !== 200) { return; }
        if (str_starts_with($r['body'], "\x1f\x8b")) { $error ??= 'A compressed (.gz) sitemap was found but is not read'; return; }
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($r['body'], \SimpleXMLElement::class, LIBXML_NONET);   // no LIBXML_NOENT: entities are never expanded
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) { $error ??= 'A sitemap could not be parsed as XML'; return; }
        $locs = [];   // direct entries only (urlset/url/loc), never image:loc
        foreach ($xml->xpath('/*/*/*[local-name()="loc"]') ?: [] as $loc) { $locs[] = trim((string)$loc); }
        $files[] = $url;
        if ($xml->getName() === 'sitemapindex') {
            if (!$top) { return; }
            foreach (array_slice($locs, 0, self::MAX_CHILDREN) as $child) {
                self::file($c, $child, false, $deadline, $maxUrls, $urls, $files, $error);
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
