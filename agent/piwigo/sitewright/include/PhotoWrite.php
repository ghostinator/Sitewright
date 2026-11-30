<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** What Sitewright may ask the plugin to write to photos, cleaned before anything touches Piwigo. Plain PHP, no Piwigo calls. */
final class PhotoWrite
{
    public const MAX_ITEMS = 50;
    public const MAX_UNDO_ROWS = 20000;

    public static function batchOk(mixed $b): bool { return is_string($b) && preg_match('/^[a-f0-9]{16,32}$/D', $b) === 1; }

    /**
     * Each item: a photo id and any of title (120), description (600, plain text) and up to 10 tags (40 each, no commas); `expect_name` is the title Sitewright saw when it read the gallery:
     * the title is only replaced while the photo still has that title. Items with nothing to write are dropped.
     * @return list<array{id:int,title:?string,description:?string,tags:list<string>,expect_name:string}>
     */
    public static function clean(mixed $items): array
    {
        if (!is_array($items)) { return []; }
        $out = [];
        foreach ($items as $i) {
            if (count($out) >= self::MAX_ITEMS) { break; }
            if (!is_array($i) || !is_int($i['id'] ?? null) || $i['id'] < 1) { continue; }
            $title = is_string($i['title'] ?? null) ? trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($i['title'])) ?? '') : '';
            $desc = is_string($i['description'] ?? null) ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', strip_tags($i['description'])) ?? '') : '';
            $tags = [];
            foreach (is_array($i['tags'] ?? null) ? $i['tags'] : [] as $t) {
                $t = is_string($t) ? trim(preg_replace('/[\x00-\x1F\x7F,]+/u', ' ', strip_tags($t)) ?? '') : '';
                if ($t !== '' && count($tags) < 10) { $tags[] = mb_substr($t, 0, 40); }
            }
            if ($title === '' && $desc === '' && !$tags) { continue; }
            $out[] = ['id' => $i['id'], 'title' => $title === '' ? null : mb_substr($title, 0, 120), 'description' => $desc === '' ? null : mb_substr($desc, 0, 600), 'tags' => $tags, 'expect_name' => is_string($i['expect_name'] ?? null) ? mb_substr($i['expect_name'], 0, 255) : ''];
        }
        return $out;
    }
}
