<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** What counts as public in a Piwigo gallery. One rule, used by the sitemap, the page tags and the counts, so private photos cannot leak through any of them. */
final class Visibility
{
    /** SQL condition on `images i`: privacy level 0 and in at least one album that is public and has no private ancestor. */
    public static function publicPhotoCondition(string $prefix): string
    {
        return "i.level = 0 AND EXISTS (SELECT 1 FROM `{$prefix}image_category` ic JOIN `{$prefix}categories` c ON c.id = ic.category_id WHERE ic.image_id = i.id AND c.status = 'public'"
            . " AND NOT EXISTS (SELECT 1 FROM `{$prefix}categories` a WHERE a.status = 'private' AND FIND_IN_SET(a.id, c.uppercats)))";
    }
}
