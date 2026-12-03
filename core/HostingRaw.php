<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * The last raw copy of a host log per site and kind: compressed, size-capped, shown to administrators only and deleted after hosting.raw_days.
 * Email addresses are removed before anything is stored; nothing else is changed so the log reads as it was.
 */
final class HostingRaw
{
    public const MAX_BYTES = 5242880;

    public static function redact(string $text): string
    {
        return (string)preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email removed]', $text);
    }

    /** Keeps this copy in place of the older one for the site and kind. */
    public static function store(int $siteId, string $kind, string $text): void
    {
        if (strlen($text) > self::MAX_BYTES) { $text = substr($text, -self::MAX_BYTES); $nl = strpos($text, "\n"); $text = $nl === false ? $text : substr($text, $nl + 1); }   // the newest part, from a whole line
        $text = self::redact($text); $db = Database::getInstance();
        $db->query('INSERT INTO `' . $db->t('site_hosting_raw') . '` (site_id, kind, body_gz, bytes, taken_at) VALUES (:s, :k, :b, :n, :a) ON DUPLICATE KEY UPDATE body_gz = VALUES(body_gz), bytes = VALUES(bytes), taken_at = VALUES(taken_at)',
            ['s' => $siteId, 'k' => $kind, 'b' => gzencode($text, 6), 'n' => strlen($text), 'a' => gmdate('Y-m-d H:i:s')]);
    }

    /** @return ?array{text:string,bytes:int,taken_at:string} */
    public static function get(int $siteId, string $kind): ?array
    {
        $db = Database::getInstance(); $r = $db->fetchOne('SELECT body_gz, bytes, taken_at FROM `' . $db->t('site_hosting_raw') . '` WHERE site_id = :s AND kind = :k', ['s' => $siteId, 'k' => $kind]);
        if ($r === null) { return null; }
        $t = @gzdecode((string)$r['body_gz']); return $t === false ? null : ['text' => $t, 'bytes' => (int)$r['bytes'], 'taken_at' => (string)$r['taken_at']];
    }

    /** Deletes copies older than the retention setting. @return int copies deleted */
    public static function purge(?int $now = null): int
    {
        $db = Database::getInstance(); $days = max(1, (int)Config::get('hosting.raw_days') ?: 30);
        return $db->query('DELETE FROM `' . $db->t('site_hosting_raw') . '` WHERE taken_at < :c', ['c' => gmdate('Y-m-d H:i:s', ($now ?? time()) - $days * 86400)])->rowCount();
    }
}
