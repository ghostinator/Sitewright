<?php
declare(strict_types=1);

namespace SitewrightPiwigo;

/** The signed JSON routes of api.php, with everything that touches Piwigo passed in, so this runs (and is tested) without Piwigo. */
final class Api
{
    /**
     * @param array{method:string,route:string,signature:string,body:string,now:int,query:array} $req
     * @param array<string,mixed> $d secret, consents, seen(callable), version, piwigo_version, sitemap_url, notFounds(callable), inventory(callable)
     * @return array{status:int,body:array}
     */
    public static function handle(array $req, array $d): array
    {
        $err = Signature::verify((string)$d['secret'], $req['method'], $req['route'], $req['signature'], $req['body'], $req['now'], $d['seen']);
        if ($err !== null) { return ['status' => 401, 'body' => ['code' => 'sitewright_denied', 'message' => $err]]; }
        if ($req['method'] !== 'GET') { return ['status' => 405, 'body' => ['code' => 'sitewright_method', 'message' => 'GET only']]; }
        $c = $d['consents'];
        try {
            switch ($req['route']) {
                case '/sitewright/v1/status':
                    return ['status' => 200, 'body' => ['plugin_version' => $d['version'], 'features' => $c, 'sitemap_url' => $c['sitemap'] ? $d['sitemap_url'] : null, 'piwigo_version' => $d['piwigo_version'], 'time' => $req['now']]];
                case '/sitewright/v1/404s':
                    if (($no = Consents::require($c, 'read')) !== null) { return ['status' => 403, 'body' => $no]; }
                    $since = max(0, (int)($req['query']['since_seq'] ?? 0)); $limit = max(1, min(500, (int)($req['query']['limit'] ?? 500)));
                    return ['status' => 200, 'body' => ($d['notFounds'])($since, $limit)];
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
