<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Shows a picture from one of your own sites inside Sitewright (thumbnails, previews) without loosening the page's security policy, which only lets the page load its own images.
 * Only an http(s) address on a host that belongs to a connected site is fetched, through the same safe client as every other fetch, and only a JPEG, PNG, WebP or GIF comes back.
 */
final class ImageProxyController
{
    private const KEEP_DAYS = 30;
    private const KEEP_BYTES = 1048576;

    public function show(array $params): never
    {
        $u = (string)Request::query('u', '');
        if ($u === '' || strlen($u) > 1000 || preg_match('#^https?://#i', $u) !== 1) { Response::error('Not an image address', 400); }
        $host = preg_replace('/^www\./', '', strtolower((string)parse_url($u, PHP_URL_HOST))) ?? '';
        $db = Database::getInstance(); $ok = false;
        foreach ($db->fetchAll('SELECT base_url FROM `' . $db->t('sites') . '`') as $s) { if ($host !== '' && preg_replace('/^www\./', '', strtolower((string)parse_url((string)$s['base_url'], PHP_URL_HOST))) === $host) { $ok = true; break; } }
        if (!$ok) { Response::error('That address is not on one of your sites', 403); }
        $t = $db->t('image_cache'); $k = hash('sha256', $u); $hdr = ['Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'Content-Disposition' => 'inline'];
        $c = $db->fetchOne("SELECT content_type, body FROM `$t` WHERE k = :k AND fetched_at > UTC_TIMESTAMP() - INTERVAL " . self::KEEP_DAYS . ' DAY', ['k' => $k]);
        if ($c !== null) { Response::raw((string)$c['body'], (string)$c['content_type'], $hdr); }   // kept: the site is not asked again
        try { $r = SafeHttpClient::default()->request('GET', $u, ['follow' => true, 'max_bytes' => 6291456, 'timeout' => 25, 'accept' => 'image/jpeg,image/png,image/webp,image/gif']); }
        catch (FetchException) { Response::error('The site did not give the picture', 502); }
        $type = strtolower(trim(explode(';', (string)($r['content_type'] ?? ''))[0]));
        if ((int)$r['status'] !== 200 || $r['body'] === '') { Response::error('The site did not give the picture', 502); }
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) { Response::error('That is not a picture', 415); }
        if (strlen((string)$r['body']) <= self::KEEP_BYTES) {   // small pictures (thumbnails) are kept; big ones are fetched when looked at
            $db->query("INSERT INTO `$t` (k, content_type, body, fetched_at) VALUES (:k, :c, :b, :f) ON DUPLICATE KEY UPDATE content_type = VALUES(content_type), body = VALUES(body), fetched_at = VALUES(fetched_at)", ['k' => $k, 'c' => $type, 'b' => (string)$r['body'], 'f' => gmdate('Y-m-d H:i:s')]);
            if (random_int(1, 50) === 1) { $db->query("DELETE FROM `$t` WHERE fetched_at < UTC_TIMESTAMP() - INTERVAL " . self::KEEP_DAYS . ' DAY'); }
        }
        Response::raw((string)$r['body'], $type, $hdr);
    }
}
