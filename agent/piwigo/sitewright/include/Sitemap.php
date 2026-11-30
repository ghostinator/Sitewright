<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** The image sitemap: XML text from plain arrays (no Piwigo calls), and the two queries that say what is public. */
final class Sitemap
{
    public const PER_FILE = 45000;   // the sitemap standard allows 50000 per file; this leaves room

    private static function x(string $s): string { return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    /** @param list<array{loc:string,lastmod?:?string,images?:list<array{loc:string,title?:?string}>}> $items */
    public static function urlset(array $items): string
    {
        $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        foreach ($items as $it) {
            $o .= '<url><loc>' . self::x($it['loc']) . '</loc>' . (!empty($it['lastmod']) ? '<lastmod>' . self::x((string)$it['lastmod']) . '</lastmod>' : '');
            foreach ($it['images'] ?? [] as $im) { $o .= '<image:image><image:loc>' . self::x($im['loc']) . '</image:loc>' . (!empty($im['title']) ? '<image:title>' . self::x((string)$im['title']) . '</image:title>' : '') . '</image:image>'; }
            $o .= "</url>\n";
        }
        return $o . '</urlset>' . "\n";
    }

    /** @param list<string> $files */
    public static function index(array $files, int $now): string
    {
        $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($files as $f) { $o .= '<sitemap><loc>' . self::x($f) . '</loc><lastmod>' . gmdate('Y-m-d', $now) . '</lastmod></sitemap>' . "\n"; }
        return $o . '</sitemapindex>' . "\n";
    }

    public static function pages(int $total): int { return max(1, (int)ceil($total / self::PER_FILE)); }

    public static function publicPhotoSql(string $prefix): string
    {
        return "SELECT i.id, i.name, i.file, i.path, i.date_available, i.width, i.height, i.rotation, i.representative_ext FROM `{$prefix}images` i WHERE " . Visibility::publicPhotoCondition($prefix) . ' ORDER BY i.id';
    }

    public static function publicAlbumSql(string $prefix): string
    {
        return "SELECT c.id, c.name, c.permalink FROM `{$prefix}categories` c WHERE " . Visibility::publicAlbumCondition($prefix, 'c') . ' ORDER BY c.id';
    }
}
