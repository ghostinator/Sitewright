<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** The signed JSON routes of api.php, with everything that touches Piwigo passed in, so this runs (and is tested) without Piwigo. */
final class Api
{
    /**
     * @param array{method:string,route:string,signature:string,body:string,now:int,query:array} $req
     * @param array<string,mixed> $d secret, consents, seen(callable), host, storeRedirects(callable), storeNoindex(callable), robots(callable text|null: set or remove -> {ok,error}), robotsState(callable), writePhotos(callable), undoPhotos(callable), version, piwigo_version, sitemap_url, notFounds(callable), inventory(callable)
     * @return array{status:int,body:array}
     */
    public static function handle(array $req, array $d): array
    {
        $err = Signature::verify((string)$d['secret'], $req['method'], $req['route'], $req['signature'], $req['body'], $req['now'], $d['seen']);
        if ($err !== null) { return ['status' => 401, 'body' => ['code' => 'sitewright_denied', 'message' => $err]]; }
        $post = in_array($req['route'], ['/sitewright/v1/redirects', '/sitewright/v1/noindex', '/sitewright/v1/photos', '/sitewright/v1/photos/undo'], true);
        $both = $req['route'] === '/sitewright/v1/robots';   // read it, or set / remove it
        if (!$both && $req['method'] !== ($post ? 'POST' : 'GET')) { return ['status' => 405, 'body' => ['code' => 'sitewright_method', 'message' => $post ? 'POST only' : 'GET only']]; }
        $c = $d['consents'];
        try {
            switch ($req['route']) {
                case '/sitewright/v1/status':
                    return ['status' => 200, 'body' => ['plugin_version' => $d['version'], 'features' => $c, 'sitemap_url' => $c['sitemap'] ? $d['sitemap_url'] : null, 'piwigo_version' => $d['piwigo_version'], 'time' => $req['now']]];
                case '/sitewright/v1/404s':
                    if (($no = Consents::require($c, 'read')) !== null) { return ['status' => 403, 'body' => $no]; }
                    $since = max(0, (int)($req['query']['since_seq'] ?? 0)); $limit = max(1, min(500, (int)($req['query']['limit'] ?? 500)));
                    return ['status' => 200, 'body' => ($d['notFounds'])($since, $limit)];
                case '/sitewright/v1/redirects':
                    if (($no = Consents::require($c, 'redirects')) !== null) { return ['status' => 403, 'body' => $no]; }
                    if (strlen($req['body']) > 1500000) { return ['status' => 413, 'body' => ['code' => 'sitewright_too_big', 'message' => 'Too many rules']]; }
                    $in = json_decode($req['body'], true);
                    if (!is_array($in) || !is_array($in['rules'] ?? null)) { return ['status' => 400, 'body' => ['code' => 'sitewright_bad_rules', 'message' => 'rules must be a list']]; }
                    $kept = Redirects::clean($in['rules'], (string)$d['host']);
                    ($d['storeRedirects'])($kept);
                    return ['status' => 200, 'body' => ['accepted' => count($kept), 'received' => count($in['rules']), 'version' => is_string($in['version'] ?? null) ? substr($in['version'], 0, 64) : '']];
                case '/sitewright/v1/noindex':
                    if (($no = Consents::require($c, 'noindex')) !== null) { return ['status' => 403, 'body' => $no]; }
                    if (strlen($req['body']) > 200000) { return ['status' => 413, 'body' => ['code' => 'sitewright_too_big', 'message' => 'Too many rules']]; }
                    $in = json_decode($req['body'], true);
                    if (!is_array($in) || !is_array($in['rules'] ?? null)) { return ['status' => 400, 'body' => ['code' => 'sitewright_bad_rules', 'message' => 'rules must be a list']]; }
                    $kept = Noindex::clean($in['rules']); ($d['storeNoindex'])($kept);
                    return ['status' => 200, 'body' => ['accepted' => count($kept), 'received' => count($in['rules']), 'version' => is_string($in['version'] ?? null) ? substr($in['version'], 0, 64) : '']];
                case '/sitewright/v1/robots':
                    if (($no = Consents::require($c, 'robots')) !== null) { return ['status' => 403, 'body' => $no]; }
                    if ($req['method'] === 'POST') {
                        $in = json_decode($req['body'], true);
                        if (!is_array($in) || !array_key_exists('text', $in) || !(is_string($in['text']) || $in['text'] === null)) { return ['status' => 400, 'body' => ['code' => 'sitewright_bad_robots', 'message' => 'text must be a string, or null to remove it']]; }
                        $text = $in['text'] === null ? null : RobotsFile::clean($in['text']);
                        if ($in['text'] !== null && $text === null) { return ['status' => 400, 'body' => ['code' => 'sitewright_bad_robots', 'message' => 'The text is empty or longer than ' . RobotsFile::MAX . ' characters']]; }
                        $r = ($d['robots'])($text); if (!$r['ok']) { return ['status' => 409, 'body' => ['code' => 'sitewright_robots_failed', 'message' => $r['error']]]; }
                    }
                    return ['status' => 200, 'body' => ($d['robotsState'])()];
                case '/sitewright/v1/photos':
                case '/sitewright/v1/photos/undo':
                    if (($no = Consents::require($c, 'media_write')) !== null) { return ['status' => 403, 'body' => $no]; }
                    if (strlen($req['body']) > 400000) { return ['status' => 413, 'body' => ['code' => 'sitewright_too_big', 'message' => 'Too many photos']]; }
                    $in = json_decode($req['body'], true);
                    if (!is_array($in) || !PhotoWrite::batchOk($in['batch'] ?? null)) { return ['status' => 400, 'body' => ['code' => 'sitewright_bad_batch', 'message' => 'A batch id (16 to 32 hex characters) is needed']]; }
                    if ($req['route'] === '/sitewright/v1/photos') {
                        $items = PhotoWrite::clean($in['items'] ?? null);
                        return ['status' => 200, 'body' => ['batch' => $in['batch'], 'results' => $items ? ($d['writePhotos'])($items, $in['batch']) : []]];
                    }
                    $ids = array_values(array_filter(is_array($in['ids'] ?? null) ? $in['ids'] : [], 'is_int'));
                    return ['status' => 200, 'body' => ['batch' => $in['batch'], 'results' => ($d['undoPhotos'])($in['batch'], array_slice($ids, 0, PhotoWrite::MAX_ITEMS))]];
                case '/sitewright/v1/inventory':
                    if (($no = Consents::require($c, 'read')) !== null) { return ['status' => 403, 'body' => $no]; }
                    return ['status' => 200, 'body' => ($d['inventory'])()];
            }
        } catch (\Throwable $e) {
            error_log('sitewright plugin: ' . $e->getMessage());
            return ['status' => 500, 'body' => ['code' => 'sitewright_error', 'message' => 'The plugin hit an error; see the gallery\'s PHP log.']];
        }
        return ['status' => 404, 'body' => ['code' => 'sitewright_not_found', 'message' => 'Unknown route']];
    }
}
