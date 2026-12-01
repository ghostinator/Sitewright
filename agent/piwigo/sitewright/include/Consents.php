<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** What the gallery's administrator allowed, one switch per capability, all off until turned on. Plain PHP, no Piwigo calls. */
final class Consents
{
    public const NAMES = ['read', 'sitemap', 'seo_tags', 'redirects', 'media_write', 'noindex', 'robots'];

    /** @return array<string,bool> every key; only a real boolean true counts */
    public static function normalize(mixed $stored): array
    {
        if (is_string($stored)) { $stored = json_decode($stored, true); }
        $out = [];
        foreach (self::NAMES as $n) { $out[$n] = is_array($stored) && ($stored[$n] ?? false) === true; }
        return $out;
    }

    /** The settings form: a box ticked is `consent[name]=1`; anything else is off. @return array<string,bool> */
    public static function fromPost(array $post): array
    {
        $c = is_array($post['consent'] ?? null) ? $post['consent'] : [];
        $out = []; foreach (self::NAMES as $n) { $out[$n] = isset($c[$n]) && $c[$n] !== '' && $c[$n] !== '0'; }
        return $out;
    }

    /** @param array<string,bool> $map @return ?array{code:string,message:string} null when on, else the body of the 403 */
    public static function require(array $map, string $name): ?array
    {
        return ($map[$name] ?? false) === true ? null : ['code' => 'sitewright_consent', 'message' => 'The gallery administrator has not turned on "' . $name . '" in the Sitewright plugin settings.'];
    }
}
