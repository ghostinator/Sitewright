<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * A place name for a GPS position, from OpenStreetMap's Nominatim, only when the owner chose it (Settings, piwigo_ai.geocode = osm): the position (rounded to about 100 m) is the only thing sent. Answers are kept
 * in geocode_cache, and Nominatim's rule of at most one request a second is kept. A failure gives null and the photo is simply described without a place.
 */
final class Geocode
{
    private static float $last = 0.0;

    public static function enabled(): bool { return Config::get('piwigo_ai.geocode') === 'osm'; }

    /** @return ?string e.g. "Lamar Valley, Park County, Wyoming, United States" */
    public static function reverse(float $lat, float $lon): ?string
    {
        if (!self::enabled() || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180 || ($lat == 0.0 && $lon == 0.0)) { return null; }
        $lat = round($lat, 3); $lon = round($lon, 3); $k = $lat . ',' . $lon; $db = Database::getInstance(); $t = $db->t('geocode_cache');
        $c = $db->fetchOne("SELECT place FROM `$t` WHERE k = :k", ['k' => $k]);
        if ($c !== null) { return (string)$c['place'] !== '' ? (string)$c['place'] : null; }
        $wait = 1.1 - (microtime(true) - self::$last); if ($wait > 0 && self::$last > 0) { usleep((int)($wait * 1000000)); }
        self::$last = microtime(true);
        try { $res = SafeHttpClient::default()->get('https://nominatim.openstreetmap.org/reverse?format=jsonv2&addressdetails=1&zoom=16&accept-language=en&lat=' . $lat . '&lon=' . $lon, ['max_bytes' => 65536, 'timeout' => 15, 'accept' => 'application/json']); }
        catch (FetchException) { return null; }
        if ($res['status'] === 429 || $res['status'] >= 500) { return null; }   // not kept: asked again later
        $j = json_decode((string)$res['body'], true); $place = is_array($j) && $res['status'] === 200 ? self::compose($j) : '';
        $db->query("INSERT INTO `$t` (k, place, fetched_at) VALUES (:k, :p, :t) ON DUPLICATE KEY UPDATE place = VALUES(place), fetched_at = VALUES(fetched_at)", ['k' => $k, 'p' => $place, 't' => gmdate('Y-m-d H:i:s')]);
        return $place !== '' ? $place : null;
    }

    /** The most specific named place, then county, state and country. @param array<string,mixed> $j */
    public static function compose(array $j): string
    {
        $a = is_array($j['address'] ?? null) ? $j['address'] : []; $parts = [];
        foreach (['tourism', 'natural', 'leisure', 'historic', 'amenity', 'neighbourhood', 'suburb', 'hamlet', 'village', 'town', 'city'] as $f) { if (is_string($a[$f] ?? null) && trim($a[$f]) !== '') { $parts[] = trim(strip_tags($a[$f])); break; } }
        foreach (['county', 'state', 'country'] as $f) { if (is_string($a[$f] ?? null) && trim($a[$f]) !== '') { $parts[] = trim(strip_tags($a[$f])); } }
        $parts = array_values(array_unique($parts));
        return mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', implode(', ', $parts))), 0, 200);
    }
}
