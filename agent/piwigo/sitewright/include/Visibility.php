<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** What counts as public in a Piwigo gallery. One rule, used by the sitemap, the page tags and the counts, so private photos cannot leak through any of them. */
final class Visibility
{
    /** SQL condition on an album row aliased $a: public, not locked, and no private or locked album above it. */
    public static function publicAlbumCondition(string $prefix, string $a = 'c'): string
    {
        return "({$a}.status = 'public' AND {$a}.visible = 'true' AND NOT EXISTS (SELECT 1 FROM `{$prefix}categories` up WHERE (up.status = 'private' OR up.visible = 'false') AND FIND_IN_SET(up.id, {$a}.uppercats)))";
    }

    /** SQL condition on `images i`: privacy level 0 and in at least one public album. */
    public static function publicPhotoCondition(string $prefix): string
    {
        return "i.level = 0 AND EXISTS (SELECT 1 FROM `{$prefix}image_category` ic JOIN `{$prefix}categories` c ON c.id = ic.category_id WHERE ic.image_id = i.id AND " . self::publicAlbumCondition($prefix, 'c') . ')';
    }
}
