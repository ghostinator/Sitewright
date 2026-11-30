<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** Which requests the 404 log keeps. Piwigo has no event for "page not found" (its page_not_found() sets the 404 status and ends the request), so main.inc.php checks the status at shutdown. */
final class NotFoundLog
{
    public const MAX_ROWS = 5000;

    public static function shouldLog(int $status, string $uri): bool
    {
        if ($status !== 404 || $uri === '' || $uri[0] !== '/') { return false; }
        $path = strtolower((string)parse_url($uri, PHP_URL_PATH));
        return !str_contains($path, '/plugins/') && !str_ends_with($path, '/ws.php') && !str_ends_with($path, '/admin.php') && !str_contains($path, '/admin/');
    }

    /** No control characters; the query (Piwigo puts its page in it) is cut to 200 characters, never refused. */
    public static function clean(string $uri): string
    {
        $uri = preg_replace('/[\x00-\x1F\x7F]+/', '', $uri) ?? '';
        $q = strpos($uri, '?');
        return $q === false ? mb_substr($uri, 0, 500) : mb_substr(substr($uri, 0, $q), 0, 300) . '?' . mb_substr(substr($uri, $q + 1), 0, 200);
    }
}
