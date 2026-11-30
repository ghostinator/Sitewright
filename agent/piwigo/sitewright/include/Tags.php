<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/**
 * The Open Graph, Twitter and JSON-LD block for a photo or album page, from plain arrays (no Piwigo calls). Piwigo already prints the description, keywords and canonical itself, so they are never here.
 * missingOnly() drops each group (og, twitter, JSON-LD of the same type) that the page already has from another plugin or theme, so nothing is ever printed twice.
 */
final class Tags
{
    /** @param array{url:string,title:string,description?:string,image?:string,image_w?:int,image_h?:int,site_name?:string} $p */
    public static function forPhoto(array $p): string { return self::build($p, 'ImageObject'); }

    /** @param array{url:string,title:string,description?:string,image?:string,image_w?:int,image_h?:int,site_name?:string} $p */
    public static function forAlbum(array $p): string { return self::build($p, 'CollectionPage'); }

    private static function attr(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    private static function build(array $p, string $type): string
    {
        $title = trim(html_entity_decode((string)$p['title'], ENT_QUOTES, 'UTF-8'));   // a photo's name is plain text in Piwigo; it is escaped where it is printed
        $desc = trim(html_entity_decode(strip_tags((string)($p['description'] ?? '')), ENT_QUOTES, 'UTF-8'));
        if ($desc === '') { $desc = $type === 'CollectionPage' ? 'Photos from the album ' . $title . (trim((string)($p['site_name'] ?? '')) !== '' ? ' on ' . trim((string)$p['site_name']) : '') . '.' : $title . (trim((string)($p['site_name'] ?? '')) !== '' ? ' - ' . trim((string)$p['site_name']) : ''); }   // sharing previews want a description; an album or photo without one gets a plain sentence
        $img = (string)($p['image'] ?? ''); $url = (string)$p['url']; $site = (string)($p['site_name'] ?? '');
        $m = static fn (string $attr, string $k, string $v): string => '<meta ' . $attr . '="' . $k . '" content="' . self::attr($v) . '">';
        $og = [];
        if ($site !== '') { $og[] = $m('property', 'og:site_name', $site); }
        $og[] = $m('property', 'og:type', 'website'); $og[] = $m('property', 'og:title', $title); $og[] = $m('property', 'og:url', $url);
        if ($desc !== '') { $og[] = $m('property', 'og:description', $desc); }
        if ($img !== '') {
            $og[] = $m('property', 'og:image', $img);
            if ((int)($p['image_w'] ?? 0) > 0 && (int)($p['image_h'] ?? 0) > 0) { $og[] = $m('property', 'og:image:width', (string)(int)$p['image_w']); $og[] = $m('property', 'og:image:height', (string)(int)$p['image_h']); }
        }
        $tw = [$m('name', 'twitter:card', $img !== '' ? 'summary_large_image' : 'summary'), $m('name', 'twitter:title', $title)];
        if ($desc !== '') { $tw[] = $m('name', 'twitter:description', $desc); }
        if ($img !== '') { $tw[] = $m('name', 'twitter:image', $img); }
        $ld = ['@context' => 'https://schema.org', '@type' => $type, 'name' => $title, 'url' => $url];
        if ($type === 'ImageObject') { $ld['contentUrl'] = $img; } elseif ($img !== '') { $ld['image'] = $img; }
        if ($desc !== '') { $ld['description'] = $desc; }
        $json = json_encode($ld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);   // HEX_TAG: a title cannot close the script element
        return implode("\n", $og) . "\n" . implode("\n", $tw) . "\n" . '<script type="application/ld+json">' . $json . '</script>' . "\n";
    }

    /** Drops from $block each group that $html already has. @return string what is still to add (may be empty) */
    public static function missingOnly(string $html, string $block): string
    {
        $hasOg = preg_match('/<meta\b[^>]*\b(?:property|name)\s*=\s*["\']og:/i', $html) === 1;
        $hasTw = preg_match('/<meta\b[^>]*\b(?:property|name)\s*=\s*["\']twitter:/i', $html) === 1;
        $out = [];
        foreach (preg_split('/\R/', trim($block)) ?: [] as $line) {
            if (str_starts_with($line, '<meta property="og:')) { if (!$hasOg) { $out[] = $line; } }
            elseif (str_starts_with($line, '<meta name="twitter:')) { if (!$hasTw) { $out[] = $line; } }
            elseif (str_starts_with($line, '<script type="application/ld+json">')) {
                preg_match('/"@type":"(\w+)"/', $line, $t);
                if (!(isset($t[1]) && self::hasLd($html, $t[1]))) { $out[] = $line; }
            }
        }
        return $out ? implode("\n", $out) . "\n" : '';
    }

    private static function hasLd(string $html, string $type): bool
    {
        if (preg_match_all('#<script[^>]+application/ld\+json[^>]*>(.*?)</script>#is', $html, $m) < 1) { return false; }
        foreach ($m[1] as $j) { if (preg_match('/"@type"\s*:\s*"' . preg_quote($type, '/') . '"/', $j) === 1) { return true; } }
        return false;
    }

    /** Puts $block before the first </head>; a page with no head is returned unchanged. */
    public static function inject(string $html, string $block): string
    {
        if ($block === '' || ($at = stripos($html, '</head>')) === false) { return $html; }
        return substr($html, 0, $at) . $block . substr($html, $at);
    }
}
