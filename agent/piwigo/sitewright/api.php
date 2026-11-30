<?php
// The one door Sitewright uses: signed GET requests, JSON answers. Piwigo's own web service (ws.php) needs a login or key; this needs the shared secret instead.
define('PHPWG_ROOT_PATH', '../../');
include_once(PHPWG_ROOT_PATH . 'include/common.inc.php');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!defined('SITEWRIGHT_PIWIGO_VERSION')) { http_response_code(404); echo '{"code":"sitewright_inactive","message":"The plugin is not active."}'; exit; }
// in a function: this file is Piwigo's global scope (a stray variable of ours must not replace one of Piwigo's)
(function () {

    global $conf;
    $secret = isset($conf['sitewright_secret']) ? (string)$conf['sitewright_secret'] : '';
    $p = $GLOBALS['prefixeTable'];
    $seen = function ($k) use ($p) {
        pwg_query('DELETE FROM `' . $p . 'sitewright_nonce` WHERE expires < ' . time());
        pwg_query('INSERT IGNORE INTO `' . $p . 'sitewright_nonce` (k, expires) VALUES (\'' . pwg_db_real_escape_string($k) . '\', ' . (time() + 2 * \SitewrightPiwigo\Signature::MAX_SKEW) . ')');
        return pwg_db_changes() === 0;
    };
    $deps = array(
        'secret' => $secret, 'consents' => sitewright_consents(), 'seen' => $seen, 'host' => (string)parse_url(get_absolute_root_url(), PHP_URL_HOST),
        'storeRedirects' => function ($rules) use ($p) {
            $e = 'pwg_db_real_escape_string';
            pwg_query('CREATE TABLE IF NOT EXISTS `' . $p . 'sitewright_redirect` (`key_hash` CHAR(40) NOT NULL, `source` VARCHAR(1000) NOT NULL, `target` VARCHAR(1000) NOT NULL, `type` SMALLINT UNSIGNED NOT NULL, PRIMARY KEY (`key_hash`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');   // a plugin copied over an older version never ran install
            pwg_query('DELETE FROM `' . $p . 'sitewright_redirect`');   // the pushed list replaces the old one
            foreach (array_chunk($rules, 100) as $chunk) {
                $v = array(); foreach ($chunk as $r) { $v[] = '(\'' . sha1($r['source']) . '\', \'' . $e($r['source']) . '\', \'' . $e($r['target']) . '\', ' . (int)$r['type'] . ')'; }
                pwg_query('INSERT IGNORE INTO `' . $p . 'sitewright_redirect` (key_hash, source, target, type) VALUES ' . implode(',', $v));
            }
        },
        'version' => SITEWRIGHT_PIWIGO_VERSION, 'piwigo_version' => PHPWG_VERSION, 'sitemap_url' => sitewright_sitemap_url(),
        'notFounds' => function ($since, $limit) use ($p) {
            $rows = query2array('SELECT seq, uri, referer, hits, last_seen FROM `' . $p . 'sitewright_404` WHERE seq > ' . (int)$since . ' ORDER BY seq ASC LIMIT ' . (int)$limit);
            $max = 0; foreach ($rows as &$r) { $r['seq'] = (int)$r['seq']; $r['hits'] = (int)$r['hits']; $max = max($max, $r['seq']); } unset($r);
            return array('items' => $rows, 'max_seq' => $max);
        },
        'inventory' => function () {
            $public = \SitewrightPiwigo\Visibility::publicPhotoCondition($GLOBALS['prefixeTable']);
            $one = function ($sql) { $r = query2array($sql); return (int)$r[0]['n']; };
            $photos = $one('SELECT COUNT(*) n FROM `' . $GLOBALS['prefixeTable'] . 'images`');
            $pub = $one('SELECT COUNT(*) n FROM `' . $GLOBALS['prefixeTable'] . 'images` i WHERE ' . $public);
            return array('albums' => $one('SELECT COUNT(*) n FROM `' . $GLOBALS['prefixeTable'] . 'categories`'), 'photos' => $photos, 'photos_public' => $pub, 'photos_private' => $photos - $pub,
                'photos_without_comment' => $one('SELECT COUNT(*) n FROM `' . $GLOBALS['prefixeTable'] . 'images` WHERE comment IS NULL OR comment = \'\''));
        },
    );
    $query = $_GET; unset($query['route'], $query['_sw']);
    $headers = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : array();
    $sig = isset($headers['x-sitewright-signature']) ? (string)$headers['x-sitewright-signature'] : (isset($_SERVER['HTTP_X_SITEWRIGHT_SIGNATURE']) ? (string)$_SERVER['HTTP_X_SITEWRIGHT_SIGNATURE'] : '');
    $r = \SitewrightPiwigo\Api::handle(array('method' => $_SERVER['REQUEST_METHOD'], 'route' => isset($_GET['route']) ? (string)$_GET['route'] : '', 'signature' => $sig, 'body' => (string)file_get_contents('php://input'), 'now' => time(), 'query' => $query), $deps);
    http_response_code($r['status']);
    echo json_encode($r['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
})();
