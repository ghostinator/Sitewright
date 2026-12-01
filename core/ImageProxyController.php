<?php
declare(strict_types=1);

namespace Sitewright\Core;

/**
 * Shows a picture from one of your own sites inside Sitewright (thumbnails, previews) without loosening the page's security policy, which only lets the page load its own images.
 * Only an http(s) address on a host that belongs to a connected site is fetched, through the same safe client as every other fetch, and only a JPEG, PNG, WebP or GIF comes back.
 */
final class ImageProxyController
{
    public function show(array $params): never
    {
        $u = (string)Request::query('u', '');
        if ($u === '' || strlen($u) > 1000 || preg_match('#^https?://#i', $u) !== 1) { Response::error('Not an image address', 400); }
        $host = preg_replace('/^www\./', '', strtolower((string)parse_url($u, PHP_URL_HOST))) ?? '';
        $db = Database::getInstance(); $ok = false;
        foreach ($db->fetchAll('SELECT base_url FROM `' . $db->t('sites') . '`') as $s) { if ($host !== '' && preg_replace('/^www\./', '', strtolower((string)parse_url((string)$s['base_url'], PHP_URL_HOST))) === $host) { $ok = true; break; } }
        if (!$ok) { Response::error('That address is not on one of your sites', 403); }
        try { $r = SafeHttpClient::default()->request('GET', $u, ['follow' => true, 'max_bytes' => 6291456, 'timeout' => 25, 'accept' => 'image/jpeg,image/png,image/webp,image/gif']); }
        catch (FetchException) { Response::error('The site did not give the picture', 502); }
        $type = strtolower(trim(explode(';', (string)($r['content_type'] ?? ''))[0]));
        if ((int)$r['status'] !== 200 || $r['body'] === '') { Response::error('The site did not give the picture', 502); }
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) { Response::error('That is not a picture', 415); }
        Response::raw((string)$r['body'], $type, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'Content-Disposition' => 'inline']);
    }
}
